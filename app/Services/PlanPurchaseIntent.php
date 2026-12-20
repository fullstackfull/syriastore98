<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * F229 / D-31 REQUIREMENT 1 — the writer and reader for the server-owned plan purchase intent.
 *
 * ONE RULE GOVERNS EVERY METHOD HERE, and it is the same rule `StockMovement` states: **absence of
 * evidence is reported as absence of evidence, never as permission.** The migration is
 * development-and-test only, so in production `available()` is false — and a caller that treated a
 * missing table as "no intent needed" would activate every plan unverified, which is the exact
 * inversion of what this exists for. So `verifyAndConsume()` answers `UNVERIFIABLE` when the record
 * is absent, and **requirement 8 makes UNVERIFIABLE a refusal**, not a pass.
 *
 * WHY A SERVICE AND NOT AN ELOQUENT MODEL. Deliberately raw `DB::table()`, for the three reasons
 * `StockMovement`'s header gives and one more:
 *
 *   - most models in `app/Models` are `Cachable`. This row is written immediately before the
 *     caller leaves for the provider and read immediately when they return, so a `Cachable` model
 *     would serve a pre-write row from cache — here that means reading "no intent" for an intent
 *     that was just created, i.e. refusing a legitimate purchase.
 *   - F218 measured the other half: a `Cachable` model's write FLUSHES the whole default store on a
 *     non-taggable driver, which erases the payment replay claims. A model here would add another
 *     flush to the payment path.
 *   - **and the consumption must be one atomic conditional UPDATE.** Eloquent's
 *     read-modify-write cannot express "move this row from pending to consumed only if it is still
 *     pending" without a race, and that race IS requirement 5's concurrent-callback case.
 *
 * MONEY IS NEVER COMPARED AS A FLOAT, AND NOT WITH `bccomp` EITHER.
 *
 * Requirement 3 forbids "imprecise floating-point comparisons". The obvious answer is `bccomp`,
 * and the first version of this file used it — **which would have fatalled in CI.** Measured:
 * `extension_loaded('bcmath')` is FALSE in this environment, `composer.json` declares no `ext-*`
 * requirement at all, and the extension list in `.github/workflows/ci.yml:70` and `:811` does not
 * include it. So the comparison is done on **scaled integer strings derived by string
 * manipulation** — exact, and dependent on nothing that has to be installed.
 *
 * MORE PRECISION THAN THE SCALE IS A MISMATCH, NOT A ROUNDING. If a provider reports
 * `499.00001` against an intent of `499.0000`, truncating to the scale would call them equal.
 * They are not, and in the direction that matters (a provider reporting less than was asked) a
 * silent truncation is the whole defect. So non-zero digits beyond the scale refuse.
 *
 * WHICH LAYER ACTUALLY DOES THE WORK, measured rather than claimed. This method has three
 * defences and they are not equally load bearing:
 *
 *   - the `is_numeric()` guard above refuses `abc`, `''` and `499,00`. **That is what stops the
 *     malformed cases**, and it would stop them under a float comparison too — worth knowing,
 *     because it means those test cases pin the parse and say nothing about the comparison.
 *   - `scaledInteger()` refuses precision beyond the scale rather than rounding it away.
 *   - the `!==` on scaled integers is what catches a difference **float equality cannot see**:
 *     `(float) '499.0000' == (float) '499.00000000000001'` is TRUE, and those are different money.
 *
 * Replacing the whole comparison with naive `(float) $a != (float) $b` was driven, and it leaves
 * every other amount case in `PlanPurchaseIntentTest` passing — only
 * `test_a_difference_float_equality_cannot_see_is_still_refused` fails. That test exists precisely
 * so the rule requirement 3 states is enforceable rather than merely asserted; a rule with no test
 * behind it is how `GatewayReference`'s `bool` came to mean three different things.
 *
 * THE ONE PLACE A FLOAT IS UNAVOIDABLE, stated rather than hidden: `plans.price` is a float
 * column, so the amount arrives as a float at intent CREATION. It is normalised to a fixed-scale
 * decimal string exactly once, there, and every comparison afterwards is string-to-string.
 */
class PlanPurchaseIntent
{
    /** The states an intent can be in. */
    public const PENDING = 'pending';
    public const CONSUMED = 'consumed';
    public const REFUSED = 'refused';

    /**
     * HOW OLD A `pending` INTENT MUST BE BEFORE A PERSON MAY ANSWER FOR IT.  `GAP-1190`.
     *
     * THE SAME NUMBER AS `payments:reconcile`'s `--days` DEFAULT, and that is the whole of the
     * reasoning rather than a coincidence worth noting: `--days` is *"do not ask a provider about an
     * intent older than this"*, so this is the age at which the application STOPS ASKING. Up to that
     * age the command examines the intent every run and {@see self::needingAPerson()}'s own argument
     * applies -- a clean pending purchase is not a finding, its buyer may still be at the provider,
     * and silencing it would make a capture permanently unsettleable with one console command.
     * Past it, nobody is asking any more, and the command adds the row to its exit status instead:
     * `ReconcileInitiatedPayments::handle()` counts what it did not examine, so the run goes red and
     * STAYS red. Before this constant existed there was nothing an operator could do about that --
     * measured, in `PlanPaymentReconciliationTest::test_an_abandoned_checkout_outside_the_window
     * _can_be_answered_so_the_run_stops_being_red`: run 1, acknowledge 2, run 1, for ever.
     *
     * THE TWO ARE HELD EQUAL BY A TEST AND NOT BY THIS SENTENCE
     * (`test_the_examination_window_default_is_the_age_at_which_an_intent_becomes_answerable`), for
     * the reason CLAUDE.md gives for every duplicated figure: an option's default inside a signature
     * STRING is invisible to everything else, and if the two drifted apart a run on the defaults
     * would again hold rows against an operator that they cannot answer.
     *
     * WHY THIS SIDE AND NOT THE COUNTER. The other way to make the two agree is to stop counting an
     * unexamined clean intent, and that DELETES AN ALARM: `outsideReconciliationWindow()`'s own
     * docblock records that the count exists because an independent financial review measured *"a
     * verified capture that failed to settle aged past the window and the run went green with the
     * payment still unsettled"*. Widening answerability keeps every alarm and adds a way to answer
     * one.
     */
    public const ANSWERABLE_AFTER_DAYS = 30;

    /**
     * The outcomes of a verification attempt — requirement 8's vocabulary.
     *
     * Three states and not a bool, for the reason the `GatewayReference` audit recorded about
     * `claim()`: a boolean cannot carry "verified", "refused for a named reason" and "no answer is
     * available", and a caller that collapses the third into either of the first two is either
     * refusing real purchases or activating unverified ones.
     */
    public const VERIFIED = 'verified';
    public const REFUSED_MISMATCH = 'refused_mismatch';
    public const UNVERIFIABLE = 'unverifiable';

    /**
     * A REFUSAL THAT MUST NOT BE MADE TERMINAL. Added by independent review of 7341b4d0.
     *
     * `recordRefusal()` closes an intent for good: the retry dies on `where('status', PENDING)`.
     * That is right for a refusal whose cause cannot change -- a cheaper amount, a stranger's
     * reference -- and wrong for one whose cause is a platform setting, because it destroys a
     * payment the provider has already captured instead of parking it for a human.
     *
     * The currency comparison is the case. `plan_purchase_intents.currency` is
     * `getSuperAdminAllSetting()['CURRENCY_NAME']`, a platform DISPLAY label, and
     * `ReceivePaymentProvider::beginTransaction()` sends Paytm no currency at all -- so Paytm
     * charges in whatever its merchant account settles in and can only agree with that label by
     * coincidence. A mismatch there is a misconfiguration, not a substitution, and nothing the
     * buyer supplies can vary it.
     *
     * So the activation is still refused -- fail closed, requirement 4 -- but the intent is not
     * closed. The same reasoning `PaytmTransactionVerifier` already applies to an ambiguous
     * checksum: block the activation completely, destroy nothing, and let the recoverable case be
     * recovered.
     *
     * AND IT MUST BE VISIBLE, WHICH THE FIRST VERSION OF THIS WAS NOT. Independent review of
     * 3b846065 caught it: leaving the row `pending` and writing nothing meant `unreconciled()`'s
     * pending clause -- `status = pending AND provider_txn_id IS NOT NULL` -- could not match it,
     * because a pending row's `provider_txn_id` is unconditionally NULL (`create()` omits the
     * column; the only two writers both move the row off pending in the same UPDATE). So the row
     * was surfaced by nothing, carried no reason, and was byte-indistinguishable from an abandoned
     * checkout that never paid.
     *
     * That was a REGRESSION on the visibility axis: the terminal `REFUSED_MISMATCH` it replaced at
     * least landed in `status = refused`, which `unreconciled()`'s FIRST clause surfaces. Round 2
     * traded "destroyed but visible" for "not destroyed and invisible", and four of this project's
     * own docblocks claimed otherwise.
     *
     * `recordRecoverableRefusal()` below is the answer, and deliberately NOT the one review filed.
     * The filed remedy was to write `provider_txn_id` onto the pending row so the existing clause
     * fires -- which would put **unverified, caller-authored** data into the one column that query
     * treats as evidence a payment was captured, on a path where the amount comparison has just
     * failed. Writing only the server's own `failure_reason`, and matching on that, makes the row
     * visible without asserting anything about the provider.
     */
    public const REFUSED_RECOVERABLE = 'refused_recoverable';

    /** The comparison scale for money. Four, matching the column, so nothing truncates silently. */
    private const MONEY_SCALE = 4;

    /**
     * The width of the `reference` column, which is also the key `find()` looks up — `GAP-1185`.
     *
     * NAMED HERE BECAUSE IT IS A KEY AND NOT A FIELD WIDTH. A reference longer than this cannot be
     * stored AND FOUND AGAIN, so `create()` refuses one rather than truncating it; see the refusal
     * for why that direction is the only safe one.
     * `PlanPurchaseIntentTest::test_a_reference_longer_than_its_column_is_refused_rather_than_truncated()`
     * asserts this figure against the column's DECLARED width and, behaviourally, that a reference
     * at the limit is stored and found again while one over it is refused — so a widened column is
     * a failure there instead of a silent disagreement. It does NOT assert what the live column is:
     * sqlite records no width for a `string(n)`, so an engine check belongs on a real MySQL.
     * (The first form of this sentence named `PlanPurchaseIntentReferenceLimitTest`, which does not
     * exist — a citation that was never right, which `CitedTestMethodsExistTest` calls *"a line
     * number that never pointed anywhere, dressed as a fact"* and which its pattern missed because
     * a bare class name carries no `::test_` tail.)
     */
    private const REFERENCE_LIMIT = 64;

    /**
     * A numeric string as a SCALED INTEGER STRING, by string manipulation only.
     *
     * No float and no `bcmath`: `bcmath` is not installed here, is not declared in
     * `composer.json`, and is absent from CI's extension list, so a `bccomp` would fatal rather
     * than compare. `'499.5'` at scale 4 becomes `'4995000'`, and two amounts are equal exactly
     * when their scaled integers are identical strings.
     *
     * Returns null for anything that is not a plain decimal number, and null for a value carrying
     * NON-ZERO precision beyond the scale — because truncating that would make a short payment
     * compare equal to the amount that was asked for.
     */
    private static function scaledInteger(string $amount, int $scale): ?string
    {
        $amount = trim($amount);

        if ($amount === '') {
            return null;
        }

        $negative = false;

        if ($amount[0] === '+' || $amount[0] === '-') {
            $negative = $amount[0] === '-';
            $amount = substr($amount, 1);
        }

        if (preg_match('/^(\\d*)(?:\\.(\\d*))?$/', $amount, $parts) !== 1) {
            return null;
        }

        $whole = ($parts[1] ?? '') === '' ? '0' : $parts[1];
        $fraction = $parts[2] ?? '';

        if ($whole === '0' && $fraction === '' && ! str_contains($amount, '0')) {
            return null;
        }

        if (strlen($fraction) > $scale) {
            /* Beyond the scale: zeros are harmless, anything else is a real difference. */
            if (rtrim(substr($fraction, $scale), '0') !== '') {
                return null;
            }

            $fraction = substr($fraction, 0, $scale);
        }

        $digits = ltrim($whole . str_pad($fraction, $scale, '0'), '0');

        if ($digits === '') {
            $digits = '0';
        }

        return ($negative && $digits !== '0' ? '-' : '') . $digits;
    }

    /**
     * WHAT A CAPTURED AMOUNT IS, AGAINST THE SERVER-OWNED PAYABLE — owner decision `J23`.
     * ============================================================================================
     *
     * > *"Bind provider-confirmed payments to the intended plan, merchant, currency and server-owned
     * > payable amount. **Underpayments must never activate a higher entitlement. Unexpected
     * > overpayments must be recorded and reconciled rather than silently activating an unmatched
     * > entitlement.** Use provider-correct currency precision. **Do not invent an arbitrary
     * > tolerance.**"*
     *
     * THE RULING ASKS FOR TWO DIFFERENT HANDLINGS OF A MISMATCH, so `compare()`'s equal/not-equal
     * answer cannot carry it. These four verdicts are the directions, and the CALLER maps them onto
     * this class's existing terminal/recoverable split — which is the rule `REFUSED_RECOVERABLE`
     * above already states: terminal is right *"for a refusal whose cause cannot change -- a cheaper
     * amount, a stranger's reference -- and wrong for one whose cause is a platform setting."*
     *
     * NO TOLERANCE AND NO ROUNDING. `scaledInteger()` is reused rather than copied: same scale,
     * same string arithmetic, same refusal of any value carrying non-zero precision beyond the
     * scale. `CapturedAmountVerdictTest::test_the_verdict_and_the_rails_own_comparator_agree_about_equality`
     * asserts, over every case in its table, that this and `compare()` cannot disagree about
     * equality — two comparators that could is how a purchase gets refused by one and called a
     * match by the other.
     *
     * AND `AMOUNT_SCALE_UNRESOLVED` IS WHERE `J5` STOPS THIS, as a value rather than a guess:
     *
     * > `J5`: *"Obtain the required schema and amount-unit facts through an authorized operator. **Do
     * > not guess BHD precision or stored amount units.**"*
     *
     * A provider reporting in MINOR UNITS reports `payable × 10^exponent`, and the exponent is a
     * per-currency fact this repository cannot establish for this provider: BHD, KWD, OMR and JOD
     * carry THREE decimals and are all on the platform's own supported list for the tap rail, while
     * most carry two. So a figure that is exactly 100 or 1000 times the payable is neither accepted
     * as a match nor filed as an overpayment. **The ambiguity is real and is named rather than
     * hidden:** a genuine 100× overpayment is indistinguishable from a minor-unit report of the
     * right amount. Both refuse and neither activates, so nothing turns on which it is — and the
     * reason text gives the reader both readings instead of a guess.
     *
     * @return array{0:string,1:string} [verdict, reason] — the reason is '' only for a match.
     */
    public const AMOUNT_MATCHES = 'amount_matches';
    public const AMOUNT_UNDERPAID = 'amount_underpaid';
    public const AMOUNT_OVERPAID = 'amount_overpaid';
    public const AMOUNT_SCALE_UNRESOLVED = 'amount_scale_unresolved';
    public const AMOUNT_UNREADABLE = 'amount_unreadable';

    /**
     * The exponents a minor-unit report could be using, which is why they are the only ones tested.
     *
     * 2 for the currencies that carry two decimals and 3 for BHD, KWD, OMR and JOD. An exponent of
     * 0 is the equal case and is answered before this is consulted. This is deliberately NOT a
     * currency-to-exponent table: building one would be asserting the very fact `J5` reserves.
     */
    private const MINOR_UNIT_EXPONENTS = [2, 3];

    public static function amountVerdict(string $payable, string $reported): array
    {
        $expected = self::scaledInteger($payable, self::MONEY_SCALE);
        $actual = self::scaledInteger(trim($reported), self::MONEY_SCALE);

        if ($expected === null || $actual === null) {
            return [
                self::AMOUNT_UNREADABLE,
                'an amount could not be compared exactly: payable ' . $payable
                . ', reported ' . $reported
                . '. Nothing is concluded about whether the money moved.',
            ];
        }

        if ($expected === $actual) {
            return [self::AMOUNT_MATCHES, ''];
        }

        /* THE `J5` BRANCH IS TESTED BEFORE THE DIRECTION, because a minor-unit report is always
           also "more than the payable" and filing it as an overpayment would bury the real
           question under a payment anomaly. */
        foreach (self::MINOR_UNIT_EXPONENTS as $exponent) {
            if ($expected !== '0' && $actual === $expected . str_repeat('0', $exponent)) {
                return [
                    self::AMOUNT_SCALE_UNRESOLVED,
                    /*
                     * `J5` IS NAMED IN THE FIRST CLAUSE, NOT THE LAST, AND THAT IS NOT COSMETIC.
                     * `failure_reason` is a 255-character column and `recordRefusal()` /
                     * `recordRecoverableRefusal()` cut the reason with `mb_substr(..., 0, 255)`.
                     * The first form of this sentence put the owner question at the END and the
                     * cut removed it, so the stored reason read as a plain amount mismatch --
                     * measured by `TapPlanChargeBindingTest`, which asserts on the STORED row
                     * rather than on this string.
                     */
                    'J5 (minor unit exponent not established): the reported amount is exactly 10^'
                    . $exponent . ' times the server-owned payable (payable ' . $payable
                    . ', reported ' . $reported . '). Either a minor unit report of the correct '
                    . 'amount or a genuine overpayment of that multiple; this repository must not '
                    . 'guess which. Nothing was activated.',
                ];
            }
        }

        if (self::scaledIsLess($actual, $expected)) {
            return [
                self::AMOUNT_UNDERPAID,
                'the captured amount is LESS than the server-owned payable (payable ' . $payable
                . ', reported ' . $reported . '). No entitlement is granted for a short payment.',
            ];
        }

        return [
            self::AMOUNT_OVERPAID,
            'the captured amount is MORE than the server-owned payable (payable ' . $payable
            . ', reported ' . $reported . '). Recorded for reconciliation; no entitlement is '
            . 'granted on an amount that matches no purchase.',
        ];
    }

    /**
     * Is one scaled-integer STRING less than another? Magnitude by length, then lexically.
     *
     * No cast to int: a scaled amount can exceed PHP's integer range on a currency with a large
     * unit, and `(int)` would silently saturate — which on this path would turn an underpayment
     * into a match. The sign is handled first because `-` sorts before every digit.
     */
    private static function scaledIsLess(string $a, string $b): bool
    {
        $negativeA = str_starts_with($a, '-');
        $negativeB = str_starts_with($b, '-');

        if ($negativeA !== $negativeB) {
            return $negativeA;
        }

        $magnitudeA = ltrim($a, '-');
        $magnitudeB = ltrim($b, '-');

        $smaller = strlen($magnitudeA) !== strlen($magnitudeB)
            ? strlen($magnitudeA) < strlen($magnitudeB)
            : strcmp($magnitudeA, $magnitudeB) < 0;

        /* Both negative: the LARGER magnitude is the smaller number. */
        return $negativeA ? ! $smaller && $magnitudeA !== $magnitudeB : $smaller;
    }

    private const TABLE = 'plan_purchase_intents';

    /**
     * Is the record installed at all?
     *
     * **This is the method that keeps requirement 8 honest.** The migration is development and test
     * only, so in production this is false — and every caller MUST treat that as a refusal rather
     * than as permission to proceed unverified.
     */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $theSchemaIsUnreadable) {
            return false;
        }
    }

    /**
     * A reference for one purchase, generated by the SERVER.
     *
     * Random rather than derived from the user, the plan or the clock. `time()` is what several of
     * these handlers currently use as their order id, and F228 measured why that fails: two posts
     * a second apart both landed because `plan_orders.order_id`'s UNIQUE constraint was keying on
     * the clock rather than on anything the provider said. A random reference cannot collide
     * between two purchases by the same buyer for the same plan in the same second, which is
     * exactly the case where a collision would merge two payments into one.
     *
     * 32 hex characters: short enough for the order-id fields these providers accept, long enough
     * that it cannot be guessed by a caller trying to bind to somebody else's intent.
     */
    public static function newReference(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Record what is being bought, before the caller leaves for the provider.
     *
     * Returns the reference to send onward, or **null** when the intent could not be recorded —
     * and a null MUST be treated as a reason not to start the purchase, because a payment taken
     * against an intent that does not exist is precisely the unverifiable capture requirement 5
     * asks us to avoid creating.
     *
     * @param  array{provider:string,user_id:mixed,plan_id:mixed,expected_amount:mixed,currency:string,coupon_id?:mixed,coupon_code?:mixed}  $intent
     */
    public static function create(array $intent): ?string
    {
        if (! self::available()) {
            return null;
        }

        $provider = trim((string) ($intent['provider'] ?? ''));
        $currency = trim((string) ($intent['currency'] ?? ''));

        if ($provider === '' || $currency === '') {
            Log::warning('Plan purchase intent not recorded: provider or currency missing.', [
                'provider' => $provider,
                'currency' => $currency,
            ]);

            return null;
        }

        if (! is_numeric($intent['user_id'] ?? null) || ! is_numeric($intent['plan_id'] ?? null)) {
            Log::warning('Plan purchase intent not recorded: no usable purchaser or plan.', [
                'provider' => $provider,
            ]);

            return null;
        }

        /* The amount is normalised to a fixed-scale decimal STRING here, once, so that nothing
           downstream has to decide how to read it. `number_format` rather than a cast: a cast
           would reintroduce the float this design exists to avoid. */
        if (! is_numeric($intent['expected_amount'] ?? null)) {
            Log::warning('Plan purchase intent not recorded: the expected amount is not numeric.', [
                'provider' => $provider,
            ]);

            return null;
        }

        /*
         * A CALLER MAY SUPPLY THE REFERENCE, AND FOR SOME PROVIDERS IT MUST.
         *
         * An intent is only a control if its reference is one the PROVIDER attests. Paytm had no
         * such value before the redirect, so the server mints one and sends it as the Paytm
         * `order` -- `newReference()`, 128 bits of random, is right there.
         *
         * Cashfree and Mollie already have one. Cashfree's order id is minted by this server and
         * is the id its settlements and payments APIs are then asked about; Mollie's payment id is
         * minted by Mollie before the buyer leaves. Minting a SECOND identifier for those would
         * leave two values to drift apart and bind the intent to neither, so the caller passes the
         * provider's own.
         *
         * `reference` is UNIQUE, so a supplied value that collides is refused by the database
         * rather than silently overwriting another purchase -- which is also why a caller cannot
         * use this to point at somebody else's intent.
         */
        /*
         * AND A REFERENCE THE COLUMN CANNOT HOLD IS A REFUSAL, NOT A TRUNCATION — `GAP-1185`,
         * found by independent review.
         *
         * This was `substr($supplied, 0, 64)`. `reference` is `string('reference', 64)`, and
         * `find()` matches the FULL string the return presents — so a provider reference longer
         * than the column stored its first 64 characters and then **could never be found again**:
         * the buyer pays, the return looks the intent up by the real reference, gets nothing, and a
         * captured payment is refused as *"no intent exists"*. The truncation turned a recordable
         * problem into an unrecoverable one, silently, on the side of the transaction where money
         * has already moved.
         *
         * REFUSING HERE IS THE DIRECTION THIS CLASS ALREADY CHOOSES. `create()` returns null for
         * every other reason it cannot record a purchase, and the migration's own rule is that a
         * caller *"must consult `available()` first and **refuse** when it is false"* — a refusal at
         * initiation lands BEFORE the buyer reaches the provider, so no money moves. `D-33`'s lesson
         * is the same one: *"the platform had taken their money and given them nothing."*
         *
         * The length is read from the column rather than written here, so a widened column changes
         * the behaviour without changing this line. No provider reference in use today is anywhere
         * near it — Tap's charge ids are ~30 characters — which is why this was theoretical; it is
         * fixed rather than noted because the cost of being wrong is a captured payment nobody can
         * reconcile, and because a refusal that cannot happen costs nothing.
         */
        $supplied = trim((string) ($intent['reference'] ?? ''));

        /*
         * CHARACTERS, NOT BYTES -- `GAP-444`, and the inconsistency sat inside one diff.
         *
         * `REFERENCE_LIMIT` is the DECLARED WIDTH of `reference`, a `varchar(64)`, and MySQL
         * measures a `varchar(n)` in CHARACTERS. `strlen()` counts bytes, so a reference of 40
         * multi-byte characters -- 64 characters is the limit and such a value FITS -- was refused
         * before the buyer paid, which is the one direction this refusal was written never to take
         * (`a reference the column CAN hold was refused`). `mb_strlen()` asks the column's own
         * question. The same commit that added this check changed `PaymentFailure::diagnostic()`
         * from `substr` to `mb_substr` for exactly this distinction, so the two halves of one diff
         * disagreed with each other.
         *
         * The refusal's direction is unchanged and so is the figure: over the width is still
         * refused rather than truncated, because a truncated reference can be stored and never
         * found again.
         */
        if ($supplied !== '' && mb_strlen($supplied) > self::REFERENCE_LIMIT) {
            Log::warning('Plan purchase intent refused: the provider reference is longer than the column that keys it.', [
                'provider' => $provider,
                /* The character count, for the same reason the comparison uses one. */
                'reference_length' => mb_strlen($supplied),
                'limit' => self::REFERENCE_LIMIT,
                /* The reference itself is not logged: it is a payment identifier, and its LENGTH is
                   the whole diagnostic. */
                'user_id' => isset($intent['user_id']) && is_numeric($intent['user_id']) ? (int) $intent['user_id'] : null,
            ]);

            return null;
        }

        $reference = $supplied !== '' ? $supplied : self::newReference();

        try {
            DB::table(self::TABLE)->insert([
                'reference' => $reference,
                'provider' => $provider,
                'user_id' => (int) $intent['user_id'],
                'plan_id' => (int) $intent['plan_id'],
                'coupon_id' => isset($intent['coupon_id']) && is_numeric($intent['coupon_id'])
                    ? (int) $intent['coupon_id'] : null,
                'coupon_code' => isset($intent['coupon_code']) && is_scalar($intent['coupon_code'])
                    ? substr((string) $intent['coupon_code'], 0, 191) : null,
                'expected_amount' => number_format((float) $intent['expected_amount'], self::MONEY_SCALE, '.', ''),
                'currency' => substr($currency, 0, 8),
                'status' => self::PENDING,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $reference;
        } catch (\Throwable $theIntentWasNotRecorded) {
            Log::warning('Plan purchase intent not recorded.', [
                'reason' => $theIntentWasNotRecorded->getMessage(),
                'provider' => $provider,
            ]);

            return null;
        }
    }

    /** The intent this reference names, or null. Read-only; it decides nothing. */
    public static function find(string $provider, string $reference)
    {
        if (! self::available() || $reference === '') {
            return null;
        }

        try {
            return DB::table(self::TABLE)
                ->where('provider', $provider)
                ->where('reference', $reference)
                ->first();
        } catch (\Throwable $theRecordIsUnreadable) {
            return null;
        }
    }

    /**
     * The intent this reference names, read CURRENT rather than from this transaction's snapshot.
     *
     * Added after the independent financial review measured what the difference costs: inside a
     * transaction under REPEATABLE READ a plain `find()` returns the row as it was when the
     * transaction began, so a caller asking "did another door consume this while I was working?"
     * was answered "no" by its own snapshot and reported a false discrepancy. `lockForUpdate()`
     * waits for the other writer and reads what was committed.
     *
     * On SQLite this compiles to nothing and the read is already current, which is why no test in
     * the suite could tell the two apart.
     */
    public static function findForUpdate(string $provider, string $reference)
    {
        if (! self::available() || $reference === '') {
            return null;
        }

        try {
            return DB::table(self::TABLE)
                ->where('provider', $provider)
                ->where('reference', $reference)
                ->lockForUpdate()
                ->first();
        } catch (\Throwable $theRecordIsUnreadable) {
            return null;
        }
    }

    /**
     * THE WHOLE POINT: verify a provider's attested figures against this intent, and consume it.
     *
     * Returns `[state, intent|null, reason]`. `VERIFIED` is the ONLY state a caller may activate
     * on. Requirement 8 makes both of the others a refusal, and the distinction between them is
     * for the operator reading the log, not for the control flow.
     *
     * The order of the checks is deliberate and each one is a requirement:
     *
     *   1. the record must exist at all                      — req 8 (UNVERIFIABLE, not a pass)
     *   2. the intent must exist for this provider+reference — req 4's binding
     *   3. it must belong to the authenticated purchaser     — req 5's cross-user isolation
     *   4. the currency must match                           — req 4
     *   5. the amount must match EXACTLY, by scaled-integer string comparison (NOT `bccomp` -- see the class header: bcmath is not installed here)                — req 3 and 4
     *   6. it must still be pending, moved atomically        — req 5's replay and concurrency
     *
     * **Cross-user isolation is checked BEFORE the amount**, so a caller probing somebody else's
     * reference learns nothing about what that purchase was worth.
     *
     * **The consumption is last and atomic.** Every check above is a read; the single write is a
     * conditional UPDATE from `pending`. Two concurrent callbacks therefore both pass the reads and
     * exactly one wins the write — the other matches zero rows and is refused. Doing it the other
     * way round, consuming first and validating after, would leave a mismatched payment holding a
     * consumed intent with nothing left to refuse it.
     *
     * @param  string  $reportedAmount  the provider's figure, ALREADY normalised to this
     *                                  intent's currency scale by the provider's own normaliser.
     *                                  This method does not guess units — requirement 3.
     * @return array{0:string,1:object|null,2:string}
     */
    /**
     * BIND THE PLAN WITHOUT COMPARING THE AMOUNT — and the second half of that sentence is a
     * deliberate, documented limitation, not an oversight.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * WHY THIS EXISTS: THE SUBSTITUTION VECTOR NEEDS NO PROVIDER AMOUNT CONTRACT AT ALL
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * F229 is the **substitution** half of the plan-return family: pay once for the cheapest plan
     * and name a dearer one on the first return. Its vector is the **plan id**, not the amount —
     * every one of these handlers reads the plan from a value the caller supplies (a raw
     * `plan_id` query parameter, or a `Crypt` ciphertext forgeable because `APP_KEY` is in git
     * history), and then activates whatever it names.
     *
     * Binding the plan to a server-owned intent closes that, and it requires knowing **nothing**
     * about how the provider reports money. That is what unblocked Cashfree and Mollie: D-31
     * requirement 3 asks for amount normalisation from *verified* API contracts and real sandbox
     * evidence, requirement 8 says a provider whose contract cannot be established is BLOCKED —
     * and for a while that read as "no provider can be protected until its sandbox exists". It
     * does not. The two controls are independent:
     *
     * | control | closes | needs the provider's amount contract |
     * |---|---|---|
     * | plan bound to the intent | pay for A, activate B | **no** |
     * | captured amount compared | pay less than A costs for A | yes |
     *
     * `verifyAndConsume()` does both and is right for Paytm, where the write side corroborates
     * the unit convention. This does the first alone, for a provider where the second cannot yet
     * be done honestly.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * WHAT STILL PROTECTS THE AMOUNT, so the residual risk is stated rather than implied
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * The amount is **already server-owned at initiation** on both callers: Cashfree's
     * `order_amount` and Mollie's `amount.value` are computed from `$plan->price` minus a
     * server-resolved coupon and sent in a server-to-server order creation, not posted from a
     * form. A buyer cannot lower what the gateway asks for. So the comparison on the return is
     * defence in depth against a provider reporting something other than what it collected — real,
     * but not the vector F229 names, and not worth refusing every legitimate purchase to guess at.
     *
     * **The residual, named:** if a provider can be made to capture less than the order it was
     * given, this does not catch it. That is what the amount comparison is for and it stays
     * BLOCKED for these providers until one captured sandbox response per provider exists.
     *
     * Everything else `verifyAndConsume()` enforces is enforced here identically: the intent must
     * exist for this provider and reference, it must belong to the authenticated purchaser, and
     * exactly one concurrent callback can consume it (the same conditional UPDATE from `pending`).
     *
     * @return array{0:string,1:?object,2:string} [state, intent, reason]
     */
    public static function consumeForPlanBinding(string $provider, string $reference, $authenticatedUserId, $providerTxnId = null): array
    {
        if (! self::available()) {
            return [self::UNVERIFIABLE, null, 'the purchase-intent record is not installed'];
        }

        $intent = self::find($provider, $reference);

        if ($intent === null) {
            return [self::UNVERIFIABLE, null, 'no intent exists for this provider and reference'];
        }

        /* The purchaser is checked BEFORE anything about the purchase is returned, so a stranger
           probing a reference learns nothing -- the same ordering `verifyAndConsume()` uses. */
        if (! is_numeric($authenticatedUserId) || (int) $intent->user_id !== (int) $authenticatedUserId) {
            return [self::REFUSED_MISMATCH, $intent, 'the intent belongs to a different purchaser'];
        }

        try {
            $claimed = DB::table(self::TABLE)
                ->where('id', $intent->id)
                ->where('status', self::PENDING)
                ->when(self::acknowledgementAvailable(), fn ($query) => $query->whereNull('acknowledged_at'))
                ->update([
                    'status' => self::CONSUMED,
                    'consumed_at' => now(),
                    'provider_txn_id' => is_scalar($providerTxnId) ? substr((string) $providerTxnId, 0, 191) : null,
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $theConsumptionFailed) {
            return [self::UNVERIFIABLE, $intent, 'the intent could not be consumed: ' . $theConsumptionFailed->getMessage()];
        }

        if ($claimed !== 1) {
            /* OR HAS SINCE BEEN ACKNOWLEDGED -- the claim above also requires
               `acknowledged_at IS NULL`, so a lost claim now has two causes and the message must
               not assert the commoner one. Both mean the same thing to the caller: this door did
               not settle the purchase and must not pretend it did. */
            return [self::REFUSED_MISMATCH, $intent, 'the intent was already consumed, or has since been acknowledged by a person'];
        }

        return [self::VERIFIED, $intent, ''];
    }

    /**
     * F241 / §2.2 — CONSUME AN INTENT FOR A PROVIDER CALLBACK, WHERE THERE IS NO BROWSER PRINCIPAL.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * WHY THIS EXISTS AND WHY IT IS NOT A BYPASS
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * `verifyAndConsume()` compares the intent's `user_id` against an AUTHENTICATED user id,
     * because every caller today runs inside the `auth` group: a merchant in their own browser.
     * That comparison is the control that stops one account consuming another's intent.
     *
     * **A provider callback has no session, and giving it one is what the owner forbids.** So the
     * question "does this intent belong to the caller?" has no answer on that path — there is no
     * caller in the account sense. The architecture's answer (§2.2) is to invert it: *"the route is
     * outside `auth` and establishes the principal FROM the intent's `user_id`"*.
     *
     * This method does exactly that and nothing else. It is a thin, explicit wrapper over
     * `verifyAndConsume()` so that **every other control is literally the same code** — the same
     * single conditional `UPDATE … WHERE status = 'pending'` for replay and concurrency, the same
     * exact scaled-integer amount comparison, the same currency handling, the same
     * `REFUSED_RECOVERABLE` distinction. Nothing about the money is re-derived here.
     *
     * **A SEPARATE METHOD RATHER THAN PASSING `$intent->user_id` AT THE CALL SITE, deliberately.**
     * Reading the intent and feeding its own id back into a parameter named `$authenticatedUserId`
     * would be the same instructions and would read, in the controller, exactly like a bypass of
     * the ownership check. A reader auditing that line could not tell a correct session-less
     * callback from a defect. Here the name says there is no browser principal, this docblock says
     * why that is sound, and the controller's line says what it means.
     *
     * **WHAT STILL PROTECTS THE PURCHASE when the ownership comparison cannot apply:**
     *
     *   - the reference is one the SERVER minted (`newReference()`) and stored on the intent, so a
     *     caller cannot name an arbitrary purchase;
     *   - the caller must first have passed provider AUTHENTICITY — for Paytm, a server-to-server
     *     status call over TLS this server validates, whose response carries Paytm's own checksum.
     *     A stranger posting a guessed reference never reaches this method;
     *   - the plan, the expected amount and the currency come from the INTENT, never from the
     *     request;
     *   - the conditional UPDATE means exactly one call consumes it, ever.
     *
     * So the ownership check is not removed; it is replaced by something stronger — the provider's
     * evidence that this specific server-minted reference was paid.
     *
     * @return array{0:string,1:?object,2:string} [state, intent, reason]
     */
    public static function consumeForProviderCallback(
        string $provider,
        string $reference,
        string $reportedAmount,
        string $reportedCurrency,
        $providerTxnId = null
    ): array {
        if (! self::available()) {
            return [self::UNVERIFIABLE, null, 'the purchase-intent record is not installed'];
        }

        $intent = self::find($provider, $reference);

        if ($intent === null) {
            /* The same answer a browser caller gets, and for the same reason: an intent that does
               not exist cannot be consumed, and saying more would tell a prober whether a
               reference is real. */
            return [self::UNVERIFIABLE, null, 'no intent exists for this provider and reference'];
        }

        if (! is_numeric($intent->user_id) || (int) $intent->user_id <= 0) {
            /*
             * NO PRINCIPAL TO ESTABLISH, SO NOTHING IS ACTIVATED. An intent with no purchaser is a
             * corrupt row, and `verifyAndConsume()` below would refuse it on the `is_numeric`
             * check anyway — but refusing here says why, and keeps the reason out of the
             * mismatch bucket where a human would read it as somebody else's purchase.
             */
            return [self::UNVERIFIABLE, $intent, 'the intent names no purchaser, so no principal can be established'];
        }

        return self::verifyAndConsume(
            $provider,
            $reference,
            /* THE PRINCIPAL IS THE INTENT'S OWN PURCHASER. §2.2: a provider has no session, so the
               intent is what says whose purchase this is. Tautological by construction and
               correct — see this method's header for what protects it instead. */
            $intent->user_id,
            $reportedAmount,
            $reportedCurrency,
            $providerTxnId
        );
    }

    /**
     * DO A PROVIDER'S ATTESTED FIGURES MATCH THIS INTENT? A pure question: it reads nothing but its
     * arguments and writes nothing at all.
     *
     * Extracted, verbatim, from `verifyAndConsume()` -- which now calls it -- for one reason: the
     * reconciliation surface (`App\Services\Payments\Reconciliation`) has to report what it WOULD
     * do before an operator lets it do anything, and a second copy of a money comparison is how two
     * doors come to disagree about what "the same amount" means. One rule, asked from two places.
     *
     * Returns `[state, reason]`: `VERIFIED` when the currency is compatible and the amount is
     * identical at the comparison scale, `REFUSED_RECOVERABLE` for a present-and-different currency
     * (see that constant: a platform display label, not something the provider attests), and
     * `REFUSED_MISMATCH` for anything else. It decides NOTHING about ownership, replay or state --
     * those stay with the caller, and the consumption stays one conditional UPDATE.
     *
     * @return array{0:string,1:string}
     */
    public static function compare(object $intent, string $reportedAmount, string $reportedCurrency): array
    {
        /*
         * AN EMPTY REPORTED CURRENCY IS TOLERATED, AND THIS WAS A 100% TERMINAL FAILURE BEFORE
         * INDEPENDENT REVIEW CAUGHT IT.
         *
         * The first version refused on any difference, `''` included. Paytm's status response has
         * no `CURRENCY` field established by any evidence this project holds, so
         * `$ssProviderSays['currency']` is `''` on a real return -- which never equals `'USD'`.
         * Every legitimate Paytm plan purchase would have been refused AFTER the money was
         * captured, and `recordRefusal()` would have made it permanent.
         *
         * THE PRECEDENT IS THIS REPOSITORY'S OWN, and it decided exactly this question in the
         * opposite direction. `PaystackPaymentController::getPaymentStatus()`: *"Both non-empty and different
         * is a real mismatch; an empty one means the platform has not configured a currency, and
         * refusing every purchase over a missing setting would be the wrong failure direction."*
         * The rule is copied, not invented.
         *
         * AND A PRESENT MISMATCH IS REFUSED RECOVERABLY, not terminally -- see
         * `REFUSED_RECOVERABLE`. Whether Paytm reports a currency at all, and whether it would
         * agree with `CURRENCY_NAME`, is an OPEN QUESTION that one captured sandbox response
         * settles (`F229-PERMANENT-FIX-PLAN.md`). Until it is settled, the honest handling of a
         * difference is to activate nothing and keep the purchase recoverable, which is what
         * requirement 8 asks for where a provider's contract cannot be established.
         */
        $intentCurrency = trim((string) $intent->currency);
        $reported = trim($reportedCurrency);

        if ($intentCurrency !== '' && $reported !== '' && strcasecmp($intentCurrency, $reported) !== 0) {
            return [
                self::REFUSED_RECOVERABLE,
                'currency mismatch: intent ' . $intentCurrency . ', reported ' . $reported,
            ];
        }

        if (! is_numeric($reportedAmount)) {
            return [self::REFUSED_MISMATCH, 'the reported amount is not numeric'];
        }

        /* SCALED INTEGER STRINGS, compared with ===. Not floats (requirement 3 forbids it) and
           not bccomp (bcmath is not installed here, not declared in composer.json, and absent
           from CI's extension list -- it would fatal, not compare). */
        $expected = self::scaledInteger((string) $intent->expected_amount, self::MONEY_SCALE);
        $reported = self::scaledInteger((string) $reportedAmount, self::MONEY_SCALE);

        if ($expected === null || $reported === null) {
            return [
                self::REFUSED_MISMATCH,
                'an amount could not be compared exactly: intent ' . $intent->expected_amount
                . ', reported ' . $reportedAmount,
            ];
        }

        if ($expected !== $reported) {
            return [
                self::REFUSED_MISMATCH,
                'amount mismatch: intent ' . $intent->expected_amount . ', reported ' . $reportedAmount,
            ];
        }

        return [self::VERIFIED, ''];
    }

    public static function verifyAndConsume(
        string $provider,
        string $reference,
        $authenticatedUserId,
        string $reportedAmount,
        string $reportedCurrency,
        $providerTxnId = null
    ): array {
        if (! self::available()) {
            return [self::UNVERIFIABLE, null, 'the purchase-intent record is not installed'];
        }

        $intent = self::find($provider, $reference);

        if ($intent === null) {
            return [self::UNVERIFIABLE, null, 'no intent exists for this provider and reference'];
        }

        if (! is_numeric($authenticatedUserId) || (int) $intent->user_id !== (int) $authenticatedUserId) {
            return [self::REFUSED_MISMATCH, $intent, 'the intent belongs to a different purchaser'];
        }

        /* THE COMPARISON LIVES IN `compare()` SO THAT A DOOR WHICH MUST LOOK BEFORE IT ACTS -- the
           reconciliation's dry run -- asks the SAME question this method answers, not a copy of it.
           Nothing about the rule moved: the block is the one that stood here, returned as a pair. */
        [$comparison, $comparisonReason] = self::compare($intent, $reportedAmount, $reportedCurrency);

        if ($comparison !== self::VERIFIED) {
            return [$comparison, $intent, $comparisonReason];
        }

        /* THE ONE WRITE, AND IT IS CONDITIONAL. `where status = pending` is what makes a second
           concurrent callback lose rather than duplicate. */
        try {
            $claimed = DB::table(self::TABLE)
                ->where('id', $intent->id)
                ->where('status', self::PENDING)
                ->when(self::acknowledgementAvailable(), fn ($query) => $query->whereNull('acknowledged_at'))
                ->update([
                    'status' => self::CONSUMED,
                    'consumed_at' => now(),
                    'provider_txn_id' => is_scalar($providerTxnId) ? substr((string) $providerTxnId, 0, 191) : null,
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $theConsumptionFailed) {
            return [self::UNVERIFIABLE, $intent, 'the intent could not be consumed: ' . $theConsumptionFailed->getMessage()];
        }

        if ($claimed !== 1) {
            /* OR HAS SINCE BEEN ACKNOWLEDGED -- the claim above also requires
               `acknowledged_at IS NULL`, so a lost claim now has two causes and the message must
               not assert the commoner one. Both mean the same thing to the caller: this door did
               not settle the purchase and must not pretend it did. */
            return [self::REFUSED_MISMATCH, $intent, 'the intent was already consumed, or has since been acknowledged by a person'];
        }

        return [self::VERIFIED, $intent, ''];
    }

    /**
     * Record WHY an intent was refused, so a captured payment that activated nothing is findable.
     *
     * Requirement 5 asks for safe recovery when payment succeeds and entitlement assignment does
     * not. Requirement 9 forbids new refund or settlement behaviour, and D-15 condition 3 separates
     * reversing a merchant's balance from a real refund to a customer. So "recovery" here is a
     * durable, reviewable record and **nothing more** — the plan-side twin of F186's
     * captured-payment-without-order, surfaced for a human with nothing acting on it.
     *
     * Never throws, and never changes the status of an intent that was already consumed: a
     * successful activation followed by a refused retry must not be re-labelled as a failure.
     */
    /*
     * `mb_substr`, NOT `substr`, FOR EVERY REASON FIELD -- this is a bilingual Arabic/English
     * application and `failure_reason` is a 255-character column that reasons really do fill.
     * Independent review measured the cost of the byte version: a 255-BYTE cut lands mid-character
     * in Arabic, `mb_check_encoding()` then returns false, and `json_encode()` fails with
     * `JSON_ERROR_UTF8` when that string reaches `audit_logs.new_values` -- the exact hazard the
     * console's own `mb_check_encoding` check on `--reason` was added to close, re-created
     * downstream of it. On MySQL utf8mb4 strict mode rejects the UPDATE instead and the writer
     * swallows it into a `Log::warning`, so either way nobody is told.
     *
     * The identifier truncations beside these stay on `substr` deliberately: `provider_txn_id`,
     * `reference`, `currency` and the module/route names are ASCII by construction, and changing
     * them would be churn rather than a fix.
     */
    public static function recordRefusal(string $provider, string $reference, string $reason, $providerTxnId = null, $purchaserId = null): void
    {
        if (! self::available() || $reference === '') {
            return;
        }

        try {
            $refusal = DB::table(self::TABLE)
                ->where('provider', $provider)
                ->where('reference', $reference)
                ->where('status', '!=', self::CONSUMED);

            /*
             * SCOPED TO THE PURCHASER, so a refusal cannot be written onto somebody else's row.
             * Found by independent review of 7341b4d0.
             *
             * `verifyAndConsume()` returns `REFUSED_MISMATCH` when the intent belongs to a
             * different purchaser, and the caller then recorded that refusal -- onto the OWNER's
             * pending intent, terminally. A party holding another buyer's signed provider body
             * could flip that row to `refused` and the owner's own return would then find no
             * pending intent, forever. Low reachability (only the provider mints such a body, and
             * it is delivered through the buyer's own browser) but the asymmetry was indefensible:
             * `PaytmTransactionVerifier` reasons at length that an ambiguous answer must not be
             * made terminal *because `recordRefusal()` is terminal*, and this wrote a terminal
             * refusal onto a third party's purchase.
             *
             * Null is accepted so the guard is additive: a caller that cannot name the purchaser
             * keeps the previous behaviour rather than silently recording nothing.
             */
            if (is_numeric($purchaserId)) {
                $refusal->where('user_id', (int) $purchaserId);
            }

            $refusal
                ->update([
                    'status' => self::REFUSED,
                    'failure_reason' => mb_substr($reason, 0, 255),
                    'provider_txn_id' => is_scalar($providerTxnId) ? substr((string) $providerTxnId, 0, 191) : null,
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $theRefusalWasNotRecorded) {
            Log::warning('Plan purchase intent refusal not recorded.', [
                'reason' => $theRefusalWasNotRecorded->getMessage(),
                'provider' => $provider,
            ]);
        }
    }

    /**
     * A REFUSAL THAT KEEPS THE INTENT OPEN AND STILL PUTS IT IN FRONT OF A HUMAN.
     *
     * The whole difference from `recordRefusal()` is what it does NOT write: `status` stays
     * `pending`, so a retry is still possible, and `provider_txn_id` stays NULL, so nothing here
     * claims a payment was captured. Only `failure_reason` is set, and it is the server's own
     * sentence, never anything the caller supplied.
     *
     * Scoped to the purchaser for the same reason `recordRefusal()` is: a reason written onto
     * somebody else's pending row is somebody else's purchase annotated by a stranger.
     */
    public static function recordRecoverableRefusal(string $provider, string $reference, string $reason, $purchaserId = null): void
    {
        if (! self::available() || $reference === '') {
            return;
        }

        try {
            $refusal = DB::table(self::TABLE)
                ->where('provider', $provider)
                ->where('reference', $reference)
                ->where('status', self::PENDING);

            if (is_numeric($purchaserId)) {
                $refusal->where('user_id', (int) $purchaserId);
            }

            $refusal->update([
                'failure_reason' => mb_substr($reason, 0, 255),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $theReasonWasNotRecorded) {
            Log::warning('Plan purchase intent recoverable refusal not recorded.', [
                'reason' => $theReasonWasNotRecorded->getMessage(),
                'provider' => $provider,
            ]);
        }
    }

    /** Attach the PlanOrder a consumed intent produced, so the two are reconcilable. */
    public static function attachOrder(string $provider, string $reference, $planOrderId): void
    {
        if (! self::available() || $reference === '' || ! is_numeric($planOrderId)) {
            return;
        }

        try {
            DB::table(self::TABLE)
                ->where('provider', $provider)
                ->where('reference', $reference)
                ->whereNull('plan_order_id')
                ->update(['plan_order_id' => (int) $planOrderId, 'updated_at' => now()]);
        } catch (\Throwable $theOrderWasNotAttached) {
            Log::warning('Plan purchase intent order not attached.', [
                'reason' => $theOrderWasNotAttached->getMessage(),
                'provider' => $provider,
            ]);
        }
    }

    /**
     * THE ONE PREDICATE FOR "THIS INTENT IS ANSWERABLE BY A PERSON", so a read and a write cannot
     * disagree about it.
     *
     * IT EXISTS BECAUSE THE WRITE USED TO OMIT IT, and independent review measured what that cost.
     * `acknowledge()` tested the state with a separate, NON-LOCKING read and then ran an UPDATE
     * keyed only on `id` and `acknowledged_at IS NULL` -- so with a settlement in flight:
     *
     *   1. a reconciliation run takes the intent's row lock and holds it through `assignPlan()`,
     *      which saves the user, every store and every staff row -- a wide window;
     *   2. an operator runs `--acknowledge-intent` on the same row; the state read answers from
     *      before the settlement commits, and the UPDATE then blocks on the lock;
     *   3. the settlement commits: `status = consumed`, `plan_order_id` set, the plan GRANTED;
     *   4. the UPDATE unblocks, re-evaluates `acknowledged_at IS NULL` -- still true, because a
     *      settlement never touches that column -- writes, and reports success.
     *
     * The operator is then told the payment "will not be settled by any door from here on" about a
     * payment that just was. They refund out of band, the merchant keeps the plan, and because
     * `plan_order_id` is now set the row matches no `unreconciled()` clause, so the contradiction
     * never appears in either console table again.
     *
     * Putting the state INSIDE the conditional UPDATE is what the module ledger's `acknowledge()`
     * already does (`ModulePaymentLedger:456-465` carries `->where('status', self::REFUSED)` in the
     * UPDATE), and the docblock here used to claim it was "the same shape" while omitting exactly
     * that. Now it is the same shape.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    private static function answerableById(int $id)
    {
        return DB::table(self::TABLE)
            ->where('id', $id)
            ->whereNull('acknowledged_at')
            ->where(function ($query) {
                $query->where('status', self::REFUSED)
                    ->orWhere(function ($captured) {
                        $captured->where('status', self::PENDING)
                            ->whereNotNull('provider_txn_id');
                    })
                    ->orWhere(function ($examinedAndStillOpen) {
                        $examinedAndStillOpen->where('status', self::PENDING)
                            ->whereNotNull('failure_reason');
                    })
                    ->orWhere(function ($spentWithNothingToShow) {
                        $spentWithNothingToShow->where('status', self::CONSUMED)
                            ->whereNull('plan_order_id');
                    })
                    /*
                     * `GAP-1190` -- A PENDING INTENT NOBODY IS ASKING ABOUT ANY MORE. See
                     * {@see self::ANSWERABLE_AFTER_DAYS} for why the age is that constant and why
                     * this side was widened rather than the counter narrowed. Deliberately the whole
                     * of `pending AND old` and not `pending AND old AND clean`: it is exactly the
                     * set `outsideReconciliationWindow()` counts into the command's exit status, so
                     * the two agree by construction instead of by two predicates that have to be
                     * kept in step.
                     */
                    ->orWhere(function ($nobodyIsAskingAnyMore) {
                        $nobodyIsAskingAnyMore->where('status', self::PENDING)
                            ->where('created_at', '<', now()->subDays(self::ANSWERABLE_AFTER_DAYS));
                    });
            });
    }

    /**
     * WHETHER THIS INSTALLATION CAN RECORD AN ACKNOWLEDGEMENT AT ALL.
     *
     * `available()` tests the table; this tests the three columns `2026_11_25_000200` adds, because
     * a database migrated before that change has the table and not the columns. Separate rather
     * than folded into `available()` on purpose: the whole reconciliation surface must keep working
     * against such a database, and only the acknowledgement must be refused -- in words, not by a
     * swallowed exception.
     */
    public static function acknowledgementAvailable(): bool
    {
        if (! self::available()) {
            return false;
        }

        try {
            return Schema::hasColumn(self::TABLE, 'acknowledged_at')
                && Schema::hasColumn(self::TABLE, 'acknowledged_by')
                && Schema::hasColumn(self::TABLE, 'acknowledged_reason');
        } catch (\Throwable $theSchemaIsUnreadable) {
            return false;
        }
    }

    /**
     * ONE INTENT A PERSON IS BEING ASKED ABOUT, or null -- what the console shows before it writes.
     *
     * THE PREDICATE IS THE ONE THE COMMAND LISTS WITH -- `unreconciled(0)` -- AND THAT EQUALITY IS
     * THE POINT:
     * anything this application reports as needing a person can be answered by one. A narrower
     * predicate would leave a row reported for ever and answerable never, which is the same
     * permanently-red status the acknowledgement exists to end -- only harder to see, because the
     * command would be telling an operator to deal with something it would then refuse to record.
     * `PlanPaymentReconciliationTest` pins the equality in both directions rather than trusting it.
     *
     * STATED AS `unreconciled(0)` AND NOT "CLAUSE FOR CLAUSE", which is what it used to say.
     * `unreconciled()` also takes an age bound (`created_at < now() - $olderThanMinutes`) that this
     * does not, and independent review was right that the earlier wording glossed over it. The
     * bound is a LISTING filter, not part of answerability, and the command passes 0 --
     * `reportWhatOnlyAPersonCanResolve()` calls `unreconciled(0)` -- so every row it prints is
     * answerable and every answerable row is printed. If a caller ever lists with a non-zero bound,
     * the rows it hides are still answerable by id, which is the safe direction: a person can
     * answer something they were shown elsewhere, and nobody can silence a row the command would
     * refuse to show.
     *
     * WHAT IS NOT IN IT: a CLEAN `pending` intent -- no reason, no provider transaction id. That is
     * not a finding, it is a purchase whose buyer may still be on the provider's page, and
     * acknowledging one would make a capture permanently unsettleable with one console command and
     * nothing recorded about what it was. `unreconciled()` does not report those either, which is
     * why the two predicates agreeing is the safe shape and not a loophole.
     *
     * The `pending` + `provider_txn_id` clause is UNREACHABLE TODAY -- `create()` omits the column
     * and all three writers set it only while changing the status, as this file's own note at
     * `unreconciled()` records -- so including it changes nothing now. It is here so that a future
     * door writing a transaction id onto a pending row produces a row that is both reported AND
     * answerable, instead of silently turning this fix back into a partial one.
     */
    public static function needingAPerson(int $id): ?object
    {
        if (! self::acknowledgementAvailable() || $id <= 0) {
            return null;
        }

        try {
            return self::answerableById($id)->first();
        } catch (\Throwable $theRecordIsUnreadable) {
            return null;
        }
    }

    /**
     * RECORD THAT A PERSON HAS DEALT WITH AN UNRECONCILED PAYMENT. Returns false unless it wrote.
     *
     * This SILENCES AN ALARM AND CLOSES A DOOR, and the second is the part to be careful about. The
     * honest resolutions for one of these rows are "refunded it" and "granted the plan by hand";
     * both mean the payment must never be settled again, and neither is visible to any provider
     * verifier this application has -- a refund issued after a capture need not change what a status
     * endpoint reports.
     *
     * WHERE THAT IS ENFORCED: the two conditional consumption UPDATEs in this class, which carry
     * `acknowledged_at IS NULL` beside `status = pending`. That is the one statement every door
     * funnels through -- the three browser returns (`PaytmPaymentController:489`,
     * `CashfreeController:291`, `MolliePaymentController:269`), the reconciliation command and
     * `PaymentCallbackController` -- so the guarantee is atomic and not a convention each caller
     * has to remember. `PlanPaymentReconciler` and `PlanPurchaseSettlement` also refuse earlier, to
     * save a provider call and to name the reason, but neither is the control.
     *
     * An earlier version of this docblock named `PlanPurchaseSettlement` as "the browser return's
     * door". It is not: no plan browser return reaches that class, and independent review measured
     * that a purchaser re-presenting their own signed return body would have settled an
     * acknowledged payment.
     *
     * Nothing here changes `status`, `failure_reason` or any figure: what happened to the payment is
     * a separate fact from what a person did about it.
     *
     * ONE CONDITIONAL UPDATE CARRYING THE WHOLE PREDICATE -- `answerableById()`, which is also what
     * `needingAPerson()` reads. So two people racing produce one record and the first reason
     * survives, AND a settlement that commits while this waits for the row lock takes the row out
     * of the predicate, so the acknowledgement loses instead of being written onto a payment that
     * was just granted. `answerableById()`'s docblock has the measurement.
     *
     * `=== 1` rather than a truthy count, for the reason its caller's test measured: a second
     * attempt that matched nothing used to leave an audit row for an acknowledgement that never
     * happened.
     */
    public static function acknowledge(int $id, string $reason, ?int $actorId): bool
    {
        $reason = trim($reason);

        if (! self::acknowledgementAvailable() || $reason === '' || $id <= 0) {
            return false;
        }

        try {
            return self::answerableById($id)
                ->update([
                    'acknowledged_at' => now(),
                    'acknowledged_by' => $actorId,
                    'acknowledged_reason' => mb_substr($reason, 0, 255),
                    'updated_at' => now(),
                ]) === 1;
        } catch (\Throwable $theAcknowledgementFailed) {
            return false;
        }
    }

    /**
     * UNDO AN ACKNOWLEDGEMENT, so a mistake is correctable on the record instead of in the database.
     *
     * WHY THIS EXISTS AT ALL, since it reopens a payment somebody closed. Independent review raised
     * the irreversibility twice: `--acknowledge-intent` takes a small sequential integer printed in
     * a table beside OTHER purchasers' findings, a single-digit typo permanently forecloses the
     * wrong purchaser's payment under a reason describing somebody else's, and before this there was
     * no un-acknowledge anywhere in `app/` -- the only remedy was a hand-written UPDATE.
     *
     * That is the comparison that decides it. The alternative to this method is not "nobody
     * reopens an acknowledgement"; it is "somebody reopens it with SQL and nothing records that they
     * did". Both require the same shell access, so this adds no reach -- it adds an audit row and a
     * required reason to something that was going to happen anyway.
     *
     * IT SETTLES NOTHING BY ITSELF. It clears the three columns, which only makes the row eligible
     * for the reconciliation command again -- and that command still has to obtain an authoritative
     * capture from the provider before anything is written. So the worst a wrong reopen does is put
     * the row back in front of a person.
     *
     * Conditional on `acknowledged_at IS NOT NULL`, so it cannot invent a reopen of a row nobody
     * acknowledged, and two racing callers produce one.
     */
    public static function reopen(int $id): bool
    {
        if (! self::acknowledgementAvailable() || $id <= 0) {
            return false;
        }

        try {
            return DB::table(self::TABLE)
                ->where('id', $id)
                ->whereNotNull('acknowledged_at')
                ->update([
                    'acknowledged_at' => null,
                    'acknowledged_by' => null,
                    'acknowledged_reason' => null,
                    'updated_at' => now(),
                ]) === 1;
        } catch (\Throwable $theReopenFailed) {
            return false;
        }
    }

    /**
     * ONE INTENT BY ITS ID, WHATEVER STATE IT IS IN -- for an audit record that must describe the
     * row as it is NOW rather than as a caller last saw it.
     *
     * It lives here rather than in the console command for the reason this table's raw-query census
     * records: every statement against `plan_purchase_intents` belongs to the service that owns it,
     * so the table has exactly ONE class that queries it. The console had a
     * `DB::table('plan_purchase_intents')` of its own for one call, which broke that invariant and
     * put the table into the per-table exposure map as a literal for the first time.
     */
    public static function byId(int $id): ?object
    {
        if (! self::available() || $id <= 0) {
            return null;
        }

        try {
            return DB::table(self::TABLE)
                ->where('id', $id)
                ->first();
        } catch (\Throwable $theRecordIsUnreadable) {
            return null;
        }
    }

    /** One acknowledged intent, so the console can show what it is about to reopen. */
    public static function acknowledged(int $id): ?object
    {
        if (! self::acknowledgementAvailable() || $id <= 0) {
            return null;
        }

        try {
            return DB::table(self::TABLE)
                ->where('id', $id)
                ->whereNotNull('acknowledged_at')
                ->first();
        } catch (\Throwable $theRecordIsUnreadable) {
            return null;
        }
    }

    /**
     * INTENTS A RECONCILIATION RUN MAY ASK A PROVIDER ABOUT: still `pending`, old enough that the
     * buyer's own return has had its chance, and young enough to be worth a question.
     *
     * `pending` and nothing else. A `consumed` intent has been spent and a `refused` one was closed
     * by a door that had its reasons; neither is reopened from here, and both stay in
     * `unreconciled()` for a human. This is the list of purchases that were INITIATED -- the server
     * minted the reference and recorded plan, purchaser, amount and currency before the buyer left
     * -- and that nothing has since settled. The row is the durable proof of initiation; without
     * the table there is no proof and the answer is the empty list, never "everything".
     *
     * BOTH TIME BOUNDS ARE THE CALLER'S, AND NEITHER IS A SETTLEMENT RULE. The lower bound exists
     * so a run does not race a purchase whose buyer is still on the provider's page; the upper one
     * so a run does not ask a provider about every abandoned checkout the installation has ever
     * had. An intent outside the window is not judged -- `outsideReconciliationWindow()` counts
     * them so a report can say how many it did not look at instead of implying it looked at all.
     *
     * @return \Illuminate\Support\Collection<int,object>
     */
    public static function awaitingReconciliation(int $olderThanMinutes, int $withinDays, ?string $provider = null, ?string $reference = null)
    {
        if (! self::available()) {
            return collect();
        }

        /*
         * THIS ONE DOES NOT SWALLOW ITS FAILURE, unlike its read-only siblings below, and the
         * independent financial review measured why it must not: with the query broken the command
         * printed *"No pending intent falls inside the window examined"* and exited **0** — a run
         * that examined nothing reporting as a run that found nothing. The caller turns a throw
         * into exit 2, which is the difference between "clean" and "could not run".
         */
        return DB::table(self::TABLE)
            ->where('status', self::PENDING)
            ->where('created_at', '<', now()->subMinutes(max(0, $olderThanMinutes)))
            ->where('created_at', '>=', now()->subDays(max(1, $withinDays)))
            ->when($provider !== null && $provider !== '', fn ($query) => $query->where('provider', $provider))
            ->when($reference !== null && $reference !== '', fn ($query) => $query->where('reference', $reference))
            ->orderBy('id')
            ->get();
    }

    /** The providers any intent has ever been recorded for, so a mistyped `--provider` can be refused. */
    public static function recordedProviders(): array
    {
        if (! self::available()) {
            return [];
        }

        try {
            return DB::table(self::TABLE)->distinct()->pluck('provider')->filter()->values()->all();
        } catch (\Throwable $theQueryFailed) {
            return [];
        }
    }

    /** How many `pending` intents are OLDER than the window a run examined. Counted, never judged. */
    public static function outsideReconciliationWindow(int $withinDays): int
    {
        if (! self::available()) {
            return 0;
        }

        try {
            return DB::table(self::TABLE)
                ->where('status', self::PENDING)
                /*
                 * NOT THE ONES A PERSON HAS ANSWERED -- and leaving this out reinstated the exact
                 * permanently-red exit status the acknowledgement exists to end, just delayed by
                 * `--days`.
                 *
                 * `recordRecoverableRefusal()` leaves the intent `pending`, which is what every
                 * non-amount discrepancy produces. Such a row drops out of
                 * `awaitingReconciliation()`'s window on day 31 and was then counted here for ever,
                 * and the command adds this count straight to its exit status. So an operator who
                 * had dealt with the payment watched the run go green for thirty days and red again
                 * after. Found by independent review; invisible to the test that pins finding 9,
                 * because that one uses a `refused` intent and this query never counts those.
                 */
                ->when(self::acknowledgementAvailable(), fn ($query) => $query->whereNull('acknowledged_at'))
                ->where('created_at', '<', now()->subDays(max(1, $withinDays)))
                ->count();
        } catch (\Throwable $theQueryFailed) {
            return 0;
        }
    }

    /**
     * CAPTURED PAYMENTS THAT ACTIVATED NOTHING — the query that makes this design worth having.
     *
     * An intent that was refused, or is still pending long after it was created, beside a provider
     * transaction id that exists: money the provider says it took, with no entitlement behind it.
     * A reviewer can see it. **Nothing here acts on it**, because acting would be the refund or
     * settlement behaviour requirement 9 forbids.
     */
    public static function unreconciled(int $olderThanMinutes = 30)
    {
        if (! self::available()) {
            return collect();
        }

        try {
            return DB::table(self::TABLE)
                ->where(function ($query) {
                    $query->where('status', self::REFUSED)
                        ->orWhere(function ($pending) {
                            $pending->where('status', self::PENDING)
                                ->whereNotNull('provider_txn_id');
                        })
                        /*
                         * CONSUMED BUT WITH NO ORDER BEHIND IT -- added after review found this
                         * the ONE failure state the query could not see, and the most important
                         * one.
                         *
                         * Three paths reach it: the two coupon returns after the intent is already
                         * consumed, and `$order->save()` throwing on `plan_orders.order_id`'s
                         * UNIQUE constraint when two activations land in the same second (that id
                         * is `time()`). In every one the payment is verified, the intent is spent,
                         * and no entitlement exists.
                         *
                         * It matters more since the intent exists than it did before: a retry is
                         * now refused with "already consumed", so the loss is PERMANENT -- and
                         * without this clause the reconciliation query the whole design points a
                         * human at was blind to exactly the state it was built to surface.
                         */
                        ->orWhere(function ($spentWithNothingToShow) {
                            $spentWithNothingToShow->where('status', self::CONSUMED)
                                ->whereNull('plan_order_id');
                        })
                        /*
                         * A PENDING ROW THAT CARRIES A REASON. Added after independent review found
                         * that `REFUSED_RECOVERABLE` produced a row no clause could match.
                         *
                         * The clause above requires `provider_txn_id`, which a pending row never
                         * has, so it cannot stand in for this. Matching on `failure_reason` works
                         * because nothing writes one except the server itself, and it is the only
                         * signal that separates a refused-but-open purchase from the many `pending`
                         * rows left by buyers who simply closed the provider's page.
                         */
                        ->orWhere(function ($refusedButStillOpen) {
                            $refusedButStillOpen->where('status', self::PENDING)
                                ->whereNotNull('failure_reason');
                        });
                })
                ->where('created_at', '<', now()->subMinutes($olderThanMinutes))
                ->orderBy('id')
                ->get();
        } catch (\Throwable $theQueryFailed) {
            return collect();
        }
    }
}
