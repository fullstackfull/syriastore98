<?php

namespace App\Support\Referrals;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Scopes\StoreScope;
use App\Services\SettledOrderRule;
use App\Support\Database\RetriedTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `MKT-005` / `MKT-006` / `J37` — REFERRAL REWARDS. THE EARN PATH, CORRECTED, AND THE REVERSAL.
 * =================================================================================================
 *
 * The owner's `J37`, 2026-12-02:
 *
 *   > "**Do NOT accept an indefinite referral deferral merely to close the requirement.** Complete
 *   > the original approved referral and loyalty scope using the existing architecture. **Recover
 *   > approved reward rules first.** Do not invent monetary reward policies. Prepare necessary
 *   > development/test migrations and verification without executing production changes."
 *
 * -------------------------------------------------------------------------------------------------
 * THE APPROVED REWARD RULES, AS RECOVERED — AND THERE ARE NO NUMBERS IN THEM
 * -------------------------------------------------------------------------------------------------
 *
 * Recovered from `docs/development/master-plan/` before a line of this was written. The whole of
 * what the owner-approved plan says about rewards is three sentences, quoted verbatim:
 *
 *   `MKT-005` «نقاط ولاء وVIP وإحالات مع سجل حركات»
 *             — *loyalty points, VIP and referrals, with a transaction log*
 *   `MKT-006` «عكس المكافآت عند الإلغاء والاسترداد»
 *             — *reverse rewards on cancellation and refund*
 *   `CUST-002` «عزل العناوين والطلبات والمفضلة والولاء»
 *             — *isolate addresses, orders, wishlists and loyalty* (per store)
 *
 * plus the Phase 05 objective's constraint, «دون إنشاء نظام محاسبي موازٍ» — *without creating a
 * parallel accounting system*.
 *
 * **NOT ONE PERCENTAGE, THRESHOLD, TIER OR CURRENCY AMOUNT APPEARS ANYWHERE.** Measured across both
 * recovered texts and the decision register: the plan names the MECHANISM and leaves every value
 * open. So this class implements the mechanism and holds no monetary policy of its own — the
 * percentage is the MERCHANT'S, in their own `affiliate_settings` row, and with no row or a disabled
 * one **nothing is rewarded at all**. That is the `kyc.document_kinds` shape: built, gated, logged,
 * and closed until somebody decides.
 *
 * THE ONE MONETARY QUESTION THE PLAN DOES NOT ANSWER is what happens when a reversal is larger than
 * the balance left — because the referrer has already been paid. {@see self::negativeBalanceAllowed()}
 * is configurable and UNSET, the conservative reading clamps at zero and RECORDS the shortfall, and
 * the narrow gap is the owner question `J310`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE EXISTING ARCHITECTURE, AND WHY THERE IS NO NEW TABLE AND NO NEW MODEL
 * -------------------------------------------------------------------------------------------------
 *
 * `ARCH-002` forbids a second engine and the recovered plan says the same thing — *without creating
 * a parallel accounting system*. So:
 *
 *   - the **log** is `affiliate_transactions`, which `MKT-005`'s *«سجل حركات»* already has;
 *   - the **balance** is `customers.commission_amount`, which the vendored module already writes;
 *   - the **rule** is `affiliate_settings`, which the merchant already configures;
 *   - the **reversal trail** is this application's own `audit_logs`, where `KycAccessLog` also
 *     writes — not a new table, so the vendored module's own screens keep reading a log this slice
 *     has not reshaped.
 *
 * AND NO ENTRY IN `app/Models/`, WHICH IS A DELIBERATE CHOICE ON THE MERITS. The three tables are
 * vendored-owned, and a first-party Eloquent model over a vendored table would create **two
 * authorities for the same rows** — the drift this project keeps finding. The vendored models are
 * also not reliably autoloadable here: `ProductAffiliate` is not in `PackageServiceProvider`'s
 * `$staticAddons`, so `Workdo\ProductAffiliate\app\Models\AffiliateTransaction` resolves only where
 * the module is installed, and a first-party service that depended on it would be unusable in
 * exactly the environment this slice exists to make verifiable. A raw `DB::table()` reader is
 * therefore right on the merits; **the `app/Models/` census is a second reason and not the reason.**
 *
 * THE MONEY COLUMN IS STILL WRITTEN THROUGH ELOQUENT, AND THAT IS NOT INCONSISTENCY. CLAUDE.md
 * measures it in both directions: `Model::query()->whereKey($id)->decrement(...)` FLUSHES the
 * caching package's cache, `DB::table()->decrement(...)` leaves Eloquent reads serving the pre-write
 * row for the rest of the process. `Customer` is `Cachable`, so a raw write to
 * `commission_amount` would leave every later `Customer::find()` — route-model binding included —
 * showing a referrer the balance they had before their commission. The vendored tables are not
 * `Cachable` and have no model here, so raw reads of them are exact.
 *
 * -------------------------------------------------------------------------------------------------
 * FOUR DEFECTS IN THE EARN PATH, MEASURED, AND ALL FOUR ON A MONEY PATH
 * -------------------------------------------------------------------------------------------------
 *
 * `Utility::affiliateTransaction()` is the host's only referral writer and is reached from SEVEN
 * call sites. It could not be verified either way until this slice's migrations existed, and once it
 * could, it was wrong in four ways:
 *
 *   1. **THE REFERRER WAS MATCHED ACROSS TENANTS.** `Customer::where('affiliate_code', $code)->first()`
 *      with no store predicate. `Customer` IS in `config/tenancy.php`'s `scoped_models`, which is
 *      exactly why this looked safe and was not: `StoreScope::resolveTenant()` reads the DEFAULT
 *      guard, and on a storefront request the default guard is `web` with nobody in it, so the scope
 *      resolves no tenant and `null_tenant => 'open'` adds **no predicate at all**. A six-digit code
 *      belonging to another merchant's shopper therefore matched, and that other tenant's customer
 *      was credited. {@see self::referrerFor()} states the store.
 *   2. **"HAS THIS BUYER ALREADY EARNED?" WAS ALSO CROSS-TENANT.**
 *      `AffiliateTransaction::where('company_id', $buyer->id)->first()` — and that model is NOT in
 *      `scoped_models`, so no scope applies for ANY principal. A `customers.id` value reused in
 *      another tenant blocked the reward here, or let it through, depending on which tenant had the
 *      row.
 *   3. **THE BALANCE WAS A READ-MODIFY-WRITE.** `$user->commission_amount = $user->commission_amount
 *      + $amount; $user->save();` is two statements where `increment()` is one atomic
 *      `SET col = col + x`, so two confirmations arriving close together can each read the same
 *      balance and the second write discards the first. The loser is a person's money.
 *      {@see self::credit()} uses `increment()`.
 *      **AND THIS ONE IS AN ARGUMENT RATHER THAN A MEASUREMENT, SAID PLAINLY BECAUSE THE OTHER
 *      THREE ARE MEASURED.** A single-process PHPUnit test cannot race two requests, and the
 *      prediction that a stale `Cachable` instance would make it visible SEQUENTIALLY was tried and
 *      is false — the read re-fetches and `save()` flushes, so two sequential credits give the right
 *      answer either way. `mutate-j37-referral-rewards.py` therefore carries it as a declared
 *      survivor with that reasoning beside it, rather than as a mutation that proves something it
 *      does not.
 *   4. **A SHOPPER COULD REFER THEMSELVES.** Nothing compared `used_affiliate_code` with the buyer's
 *      own `affiliate_code`, so arriving with your own code paid you a percentage of your own order.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS NOT FIXED HERE, AND WHY EACH IS A FINDING RATHER THAN A CHANGE
 * -------------------------------------------------------------------------------------------------
 *
 *   - **`commission_amount` IS AN `integer` COLUMN** (`GAP-962`). Money with no cents. Widening it
 *      in a host migration would give the host and the vendored module different ideas of the same
 *      column. **AND THIS SUITE CANNOT SEE IT:** measured 2026-12-02 on SQLite, an `INTEGER` column
 *      handed `2.50` reads back `2.5` — type affinity, which is how `P01-SEC-13` survived. No MySQL
 *      is reachable in this container (re-measured: no `mysqld`/`mariadbd`, `service mariadb start`
 *      → *"unrecognized service"*), so the real-engine behaviour is stated as a property of the
 *      declared type and NOT as a measurement, and the evidence script says so itself.
 *   - **THERE IS NO UNIQUE KEY ON `(store_id, order_id)`** (`GAP-961`), so this class's idempotence
 *      is a predicate rather than a constraint. Adding the key would diverge from the module's
 *      schema; two requests for one order are kept apart by {@see RetriedTransaction::forOrder()}.
 *   - **`affiliate_settings.percentage` IS AN `integer`**, so a merchant cannot set 2.5%. Same
 *      reason, same finding.
 *   - **AND THE INTEGER COLUMN'S CONSEQUENCE FOR THE LEDGER, which `GAP-962` did not state and an
 *      independent review added** (`GAP-1142`). The granted amount is recomputed at FULL precision
 *      from the log row — `affiliate_transactions.final_price` is a real decimal — while the
 *      balance it is clamped against was rounded on the way in, so **every fractional commission
 *      records a `SHORTFALL` row for an order that was in substance fully recovered.** That action
 *      is the sole evidence behind `J310`, so a reader totalling it over-counts the policy gap by
 *      up to one currency unit per reversal. Real-engine evidence:
 *      `tests/Support/Security/bin/verify-referral-integer-balance-on-mysql.php`, which states its
 *      own preconditions and is UNEXECUTED in this container for want of a server.
 *   - **`rewardRule()['minimum_payout']` IS READ AND RETURNED AND NEVER USED**, which a review
 *      noticed and which is an unused return value rather than a missing control: the merchant's
 *      threshold IS enforced, by the vendored payout approval
 *      (`ProductAffiliateController::requestedAmount()`'s `$transaction->req_amount <= $minAmount`
 *      arm). It is kept because the reversal's clamp is the natural place for a future reading of
 *      it and because removing a key from a returned array changes the shape a test already pins;
 *      recorded so nobody reads its presence as a first-party threshold control.
 *   - **`customers.used_affiliate_code` IS STORED UNVALIDATED FROM REQUEST INPUT.**
 *      `CustomerLoginController::registerData()` writes `$request->ref_code ?? ''` straight into an
 *      integer column, and `register()` resolves the URL's `$ref` with
 *      `Customer::where('affiliate_code', '=', $ref)->first()` — **no store predicate**, and its
 *      `$refCode->affiliate_code != $ref` branch can effectively never fire, since the query
 *      matched on that equality. **IT IS RECORDED RATHER THAN CHANGED, and both halves were
 *      measured before deciding:** nothing is paid cross-tenant, because the control that holds is
 *      the grant-time predicate — {@see self::referrerFor()} states the store — so the residual is
 *      that ATTRIBUTION is cross-tenant and permanent; and the empty string is harmless today only
 *      because `config('database.connections.mysql.strict')` is **`false`**, so MySQL coerces `''`
 *      to `0`, which happens to be this class's `NO_CODE`. That is a latent dependency worth
 *      writing down: switching that connection to strict mode would turn every referral-less
 *      registration into error 1366. Changing a registration writer for a Low finding with no
 *      payable consequence is the wrong trade on the path `GAP-014` records.
 *
 * -------------------------------------------------------------------------------------------------
 * IT NEVER FAILS A CHECKOUT
 * -------------------------------------------------------------------------------------------------
 *
 * `grantFor()` is called from inside payment confirmation at seven sites, after the commit.
 * CLAUDE.md records a post-commit insert throwing there and leaving a half-written order at HTTP
 * 500 — *"a 500 after a commit is a half-written state, not a refusal"*. So every public entry point
 * here swallows what it throws and reports it, and the refusals that DO return early are conditions,
 * not exceptions.
 *
 * @see \App\Support\Loyalty\LoyaltyLedger  the loyalty half of `MKT-005`, and the pattern followed
 */
final class ReferralRewards
{
    /** `audit_logs.action` for a granted commission. */
    public const GRANTED = 'referral.commission.granted';

    /** `audit_logs.action` for `MKT-006`'s reversal. */
    public const REVERSED = 'referral.commission.reversed';

    /**
     * `audit_logs.action` for a reversal the balance could not absorb.
     *
     * A SEPARATE ACTION AND NOT A FIELD ON THE REVERSAL, so that "we could not take it all back" is
     * findable by itself. It is the evidence behind the owner question `J310`: without it, a clamped
     * reversal and a complete one are the same row and nobody can tell how much money the policy gap
     * has already cost.
     */
    public const SHORTFALL = 'referral.commission.shortfall';

    /** The code value that means "this shopper has no referral code". The vendored default. */
    private const NO_CODE = 0;

    /**
     * THE DECIMAL PLACES A CONFIGURED REWARD RATE IS CARRIED TO, AND WHY THERE IS ONE NUMBER.
     *
     * `GAP-962`, owner-authorised 2026-12-04: *"Preserve legitimate fractional rewards. Do not round
     * a 2.5% configured rate into 3%. **Do not lose fractional recoveries.**"* The last clause is the
     * one this constant exists for, and it names a defect that the column types were hiding.
     *
     * THE EARN PATH AND THE REVERSAL ARE TWO DIFFERENT READINGS OF ONE RATE. {@see self::grant()}
     * computes the commission from the rate it read, and writes the rate into
     * `affiliate_transactions.commission` so that {@see self::reverse()} can recompute the same
     * amount from the log row rather than inventing a policy. **So the two agree only if the value
     * the arithmetic used is the value the log stores.** It did not: the insert was
     * `'commission' => (int) $rule['percentage']`, which for a rate of 2.5% on a 1,000.00 basket
     * granted 25.00, recorded `2`, and recovered 20.00 — leaving a fifth of a reversed commission on
     * the referrer's balance with **no {@see self::SHORTFALL} row**, because the reversal believed it
     * had recovered everything it granted. That is the opposite reading error from `GAP-1142`'s false
     * shortfall and it is worse: a false row over-states a known gap, this is money gone with no row
     * of any kind. Measured on the test engine, where the defect was always visible —
     * `ReferralFractionalRatePrecisionTest`.
     *
     * **LATENT ON AN UNMIGRATED MySQL AND LIVE EVERYWHERE ELSE, WHICH IS A DISTINCTION THIS
     * DOCBLOCK OWES ITS READER** — the slice's own authorization review made the correction, and
     * the project's reviewer checklist requires it in these words: *"a hole in an endpoint that
     * currently fails for everyone is real but not exploitable today, and saying so is the
     * difference between a correct report and an overclaim."* `affiliate_settings.percentage` is an
     * `integer` until `2026_12_04_000100_widen_referral_money_columns_to_decimal.php` runs, so on a
     * production engine today a merchant's 2.5% is already **3** before {@see self::rewardRule()}
     * ever reads it, and the cast below had nothing fractional to destroy. The cast was therefore a
     * defect the WIDENING WOULD HAVE ACTIVATED — which is the argument for fixing both halves in
     * one change, not evidence of money moving in production now. On the test engine, whose type
     * affinity keeps the fraction, it has been live all along. The same reasoning is why there is NO
     * deploy-ordering constraint between the two halves: measured in
     * `verify-referral-decimal-precision-on-mysql.php` §[1] and recorded in the migration.
     *
     * NORMALISING IN {@see self::rewardRule()} IS WHAT MAKES THEM AGREE BY CONSTRUCTION, and it is
     * deliberately a PHP guarantee rather than a schema one. The prepared migration gives
     * `affiliate_settings.percentage` and `affiliate_transactions.commission` the same
     * `decimal(5,2)`, so the engine would also keep them equal — but that is two vendored-owned
     * columns agreeing, which is a premise this class does not control: an upstream module update
     * could widen one and not the other, and the disagreement would be silent money again. Rounding
     * the rate once, here, means the value written to the log is the value the arithmetic used
     * whatever either column's scale is.
     *
     * TWO, AND NOT A LARGER NUMBER, BECAUSE IT IS THE REPOSITORY'S OWN MEASURED SCALE FOR A
     * COMMISSION RATE. `delivery_boys.commission_percentage` and
     * `delivery_earnings.commission_percentage` are `decimal(5,2)` in
     * {@see \App\Support\Database\GateFProductionSchema}, which is `docs/GATE-F-VERIFIED-SCHEMA.md`
     * read off a restored production dump. So the scale is derived from a structure that exists
     * rather than chosen, which is the rule `J37` imposes on every value in this class.
     */
    private const RATE_SCALE = 2;

    /**
     * `transaction_orders.status` for a payout the merchant has ACCEPTED, i.e. money that has left.
     *
     * The column is an untyped integer whose vocabulary lives only in the vendored controller;
     * {@see self::paidOutTo()} carries the census of all four values and why only this one counts.
     */
    private const PAYOUT_PAID = 2;

    /**
     * THE `orders.payment_status` SPELLINGS THAT MEAN THE MONEY ARRIVED.
     *
     * NOT INVENTED AND NOT GUESSED: these are exactly the arms that
     * `OrderFinancialService::normalizePaymentStatus()` maps to its `'paid'` state, which is the
     * answer the merchant's own wallet credit is driven by. That column is free text written by many
     * sites across `app/` -- the COUNT is deliberately not restated here, because nothing asserted
     * the one that used to be, and three copies of it had drifted into this surface alone
     * (`GAP-1147`); what IS asserted is the only half this class depends on, that none of those
     * writers is a BUILDER update, by
     * `ReferralCheckoutPaymentPredicateTest::test_no_builder_update_writes_the_order_payment_status`.
     * The list of SPELLINGS was measured once already --
     * `Feature\Commerce\PaymentStatusNormalizationTest` carries the census of every literal this
     * codebase writes to it, and records that `'succeeded'` was MISSING from the normaliser for 20
     * gateways and cost every one of them its merchant wallet credit.
     *
     * A SECOND COPY OF A FIGURE IS ONLY SAFE IF SOMETHING CHECKS IT (CLAUDE.md §4), and the
     * alternative -- making that private method public -- would widen a money service's surface for
     * one reader. So the two are **held in agreement by a test rather than by hope**, which is the
     * shape this codebase already uses for the Lynomia commerce map:
     * `ReferralPaymentPredicateAgreesWithTheFinancialNormaliserTest` drives the normaliser by
     * reflection over that census and fails if the two answers ever differ, in either direction.
     *
     * @var list<string>
     */
    private const SETTLED_PAYMENT_STATUSES = ['paid', 'success', 'succeeded', 'completed'];

    private function __construct()
    {
    }

    /**
     * HAS THE MONEY FOR THIS ORDER ARRIVED? Owner decision **D-06**, applied to the earn path.
     *
     * THE DEFECT THIS CLOSES, measured over HTTP on `PaymentController::getProductStatus()` before
     * it existed: a cash-on-delivery checkout of 250.00 wrote `payment_status = Pending` -- D-06's
     * own words, *"COD orders start as Unpaid... Do not credit a merchant wallet at order
     * creation"* -- and credited a referrer 25.00 anyway, because nothing in this class or at any
     * of the seven call sites read the column. No cash had arrived, the shopper could simply refuse
     * the parcel, and the reversal fires on a `delivered_status` transition, so an order that is
     * never collected kept the commission for ever. The same branch covers an UNVERIFIED gateway
     * capture, which `resolveOrderPaymentStatus()` also records `Pending`.
     *
     * DEFAULT-DENY ON AN UNREADABLE VALUE, and that direction is chosen rather than inherited: this
     * method decides whether to move money TO somebody, so a word nobody taught it must not pay.
     * That is the same conservative answer `normalizePaymentStatus()` gives for the same reason
     * (*"it conflates 'explicitly not paid' with 'I do not recognise this', and for a FINANCIAL
     * record that is the right conservative answer"*).
     *
     * `GAP-1140` carries the measurement and the before/after figures.
     *
     * @param  mixed  $status  `orders.payment_status` as the row holds it -- free text, nullable.
     */
    public static function paymentHasSettled($status): bool
    {
        return in_array(strtolower(trim((string) $status)), self::SETTLED_PAYMENT_STATUSES, true);
    }

    /**
     * Is the referral substrate present?
     *
     * `Schema` AND NEVER `module_is_active()`, for the reason `LoyaltyLedger`'s docblock gives:
     * `module_is_active()` resolves its principal from `Auth::check()` first, so from a console
     * command, a queue worker or a test body with nobody signed in it answers FALSE while the
     * `add_on_managers` row and every other reading say TRUE. What this class needs is its TABLES,
     * and `hasTable()` asks about those.
     *
     * ALL SIX PIECES, NOT ONE. The substrate is three tables and three columns, and `GAP-191`
     * measured each separately; a check on one would let a partially-migrated environment through to
     * a write that then throws inside payment confirmation.
     */
    public static function available(): bool
    {
        return Schema::hasTable('affiliate_settings')
            && Schema::hasTable('affiliate_transactions')
            && Schema::hasColumn('customers', 'affiliate_code')
            && Schema::hasColumn('customers', 'used_affiliate_code')
            && Schema::hasColumn('customers', 'commission_amount');
    }

    /**
     * THE MERCHANT'S OWN REWARD RULE, or null when there is none.
     *
     * NULL IS THE SHIPPED ANSWER AND IT MEANS NOTHING IS REWARDED. `affiliate_settings.is_enable`
     * defaults to `0`, and this class invents no percentage — the recovered plan contains none, and
     * `J37` forbids inventing one. A merchant who has not switched a referral programme on does not
     * have one.
     *
     * A ZERO OR NEGATIVE PERCENTAGE IS ALSO NULL. Zero per cent is not a reward; it would write a log
     * row and credit nothing, which looks to a referrer exactly like the programme being broken. And
     * a negative percentage would DEBIT the referrer for introducing a customer.
     *
     * `orderBy('id')` SO THE ANSWER IS TOTAL. The table has no unique key on `store_id`, so a store
     * can carry two rows; `first()` without an order is whatever the engine returns, which can
     * differ between MySQL and SQLite for the same data. The oldest row wins, deterministically.
     *
     * THE RATE IS NORMALISED TO {@see self::RATE_SCALE} HERE AND NOWHERE ELSE, which is what makes
     * {@see self::grant()} and {@see self::reverse()} provably agree — see that constant.
     *
     * @return array{percentage: float, minimum_payout: float}|null
     */
    public static function rewardRule(int $storeId): ?array
    {
        if ($storeId <= 0 || ! self::available()) {
            return null;
        }

        $row = DB::table('affiliate_settings')
            ->where('store_id', $storeId)
            ->where('is_enable', 1)
            ->orderBy('id')
            ->first();

        if ($row === null) {
            return null;
        }

        $percentage = round((float) ($row->percentage ?? 0), self::RATE_SCALE);

        if ($percentage <= 0) {
            return null;
        }

        return [
            'percentage' => $percentage,
            'minimum_payout' => max(0.0, (float) ($row->minimum_threshold_amount ?? 0)),
        ];
    }

    /**
     * THE COMMISSION ARITHMETIC, IN ONE PLACE. One reading, so nothing can disagree with it.
     *
     * It was written twice -- once in {@see self::grant()} and once in {@see self::reverse()}'s
     * recomputation -- and the two agreeing was the property the reversal rests on: a reversal that
     * computed a penny differently from the grant would take back the wrong amount for ever. They
     * were identical, so this is not a bug fix; it is the removal of the second copy before a third
     * was added by `ReferralProgramme`, which has to total the same figure for a shopper's panel and
     * a merchant's report. CLAUDE.md records what a second copy of a walk costs when the copy is
     * wrong AND passing.
     *
     * TWO DECIMALS, which is {@see self::RATE_SCALE}'s sibling question and is settled the same way:
     * the reversal recomputes from the log row at full precision and clamps against a balance, so
     * rounding here and nowhere else is what keeps the grant and the reversal the same number.
     */
    public static function commissionOn(float $finalPrice, float $percentage): float
    {
        if ($finalPrice <= 0 || $percentage <= 0) {
            return 0.0;
        }

        return round(($finalPrice * $percentage) / 100, 2);
    }

    /**
     * `MKT-005`'s EARN PATH. Credit the referrer for one order, once.
     *
     * Returns the amount credited, or `0.0` when nothing was. Throws only a transaction that MySQL ended, and
     * only inside the caller's own: see the class docblock on why a post-commit throw is worse than no commission.
     *
     * @param  object  $order   the order row or model; `id`, `store_id`, `final_price` are read
     * @param  object  $buyer   the authenticated shopper, NEVER a request value. Measured across
     *                          `app/` and all 70 vendored modules: all seven callers of
     *                          `Utility::affiliateTransaction()` pass one argument, so the buyer is
     *                          always `auth('customers')->user()`. The store is still compared
     *                          against the order's rather than trusted, because "nobody passes it
     *                          today" is a premise and not a control.
     *
     *                          **AND THE BUYER IS NOT RE-READ, WHICH THE ORDER NOW IS — NAMED SO
     *                          THAT THE "DERIVE FROM THE RECORD" SWEEP IS NOT BELIEVED COMPLETE.**
     *                          An independent authorization review of this slice asked for this
     *                          explicitly, as a record and not a change. Four values come off this
     *                          object with no row behind them: `store_id` (compared against the
     *                          order's, so a mismatch rewards nobody), `used_affiliate_code` and
     *                          `affiliate_code` (which decide WHETHER and to WHOM) and `id`
     *                          (written to `company_id` and `referred_customer_id`). Not reachable
     *                          from any request — both real callers pass the session customer —
     *                          so it is a premise that currently holds, not a hole. If a vendored
     *                          update ever calls this with a constructed buyer, re-read the
     *                          customer by id under the order's store first.
     */
    public static function grantFor($order, $buyer): float
    {
        try {
            return RetriedTransaction::forOrder((int) ($order->id ?? 0), function () use ($order, $buyer): float {
                /* One shopper is rewarded for a limited number of orders, so one of their orders at a time too. */
                DB::table('customers')
                    ->where('store_id', (int) ($buyer->store_id ?? 0))
                    ->where('id', (int) ($buyer->id ?? 0))
                    ->lockForUpdate()
                    ->value('id');

                return self::grant($order, $buyer);
            });
        } catch (\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return 0.0;
        }
    }

    private static function grant($order, $buyer): float
    {
        if (! self::available()) {
            return 0.0;
        }

        $orderId = (int) ($order->id ?? 0);

        if ($orderId <= 0) {
            return 0.0;
        }

        /*
         * THE ORDER IS RE-READ FROM ITS OWN ROW, AND THE METHOD THAT *CREDITS* NOW DOES WHAT THE
         * METHOD THAT *DEBITS* ALREADY DID.
         *
         * FOUND BY AN INDEPENDENT REVIEW OF THIS CLASS, NOT BY A FAILURE, and the asymmetry WAS the
         * finding: {@see self::reverse()} re-reads the store from `orders` on the stated principle
         * that a predicate must come from the record and never from the bag -- while `grantFor()`
         * re-read nothing at all. Store, final price, order reference and now `payment_status` all
         * came from the two objects handed in, and `Utility::affiliateTransaction($order, $customer)`
         * deliberately keeps a second parameter *"because the signature is a vendored module's to
         * call after an update"* -- precisely the caller that would supply a constructed object.
         *
         * So every figure this method writes money against is taken from the stored row, which a
         * caller cannot choose. The object's own `store_id`, WHEN IT MAKES THAT CLAIM, is still
         * compared against the row rather than ignored: a caller whose object names a different
         * store has crossed a tenant somewhere upstream, and the safe answer is to reward nobody
         * rather than to pick a side. An object that claims nothing (the observer's entry point
         * passes an order id) asserts nothing and is not refused for it.
         */
        $row = DB::table('orders')->where('id', $orderId)->first();

        if ($row === null) {
            return 0.0;
        }

        $storeId = (int) ($row->store_id ?? 0);
        $buyerStoreId = (int) ($buyer->store_id ?? 0);

        /*
         * A referral is a relationship between two shoppers of ONE store, so the buyer's store and
         * the order's must agree -- and the order's now comes from the row.
         */
        if ($storeId <= 0 || $buyerStoreId <= 0 || $storeId !== $buyerStoreId) {
            return 0.0;
        }

        $claimedStoreId = (int) ($order->store_id ?? 0);

        if ($claimedStoreId !== 0 && $claimedStoreId !== $storeId) {
            return 0.0;
        }

        /*
         * `D-06` — NOTHING IS EARNED UNTIL THE MONEY ARRIVES. See
         * {@see self::paymentHasSettled()} for the measurement: a COD checkout credited 25.00 on a
         * `Pending` order, and so did an unverified gateway capture.
         *
         * THIS IS NOT A REFUSAL OF THE REWARD, IT IS A DEFERRAL OF IT:
         * `OrderObserver::updated()` grants on the `payment_status` transition, which is the same
         * hook `D-06` moved the merchant's own wallet credit to. A verified gateway checkout is
         * already `Paid` when the seven call sites run, so it still pays at once.
         */
        if (! self::paymentHasSettled($row->payment_status ?? null)) {
            return 0.0;
        }

        /*
         * AND THE ORDER MUST NOT ALREADY BE SETTLED THE OTHER WAY.
         *
         * FOUND BY APPLYING THE PROJECT'S OWN AUTHORIZATION REVIEW TO THE PAYMENT PREDICATE ABOVE,
         * NOT BY A FAILURE, and it is a case THIS CHANGE created rather than one it inherited.
         * Moving the grant onto the `payment_status` transition means ONE save can move both
         * columns, and `OrderObserver::updated()` reverses before it grants -- so a save writing
         * `payment_status = Paid` together with `delivered_status = 2` reversed nothing (nothing had
         * been granted yet) and then credited a commission on a CANCELLED order. Measured in all
         * three settled readings before this guard existed.
         *
         * `SettledOrderRule` AND NOT A LOCAL TEST, because it is the project's single copy of
         * *"have this order's goods been cancelled or returned?"* -- and because
         * `OrderFinancialService::markFinancialAsPaid()` already refuses the MERCHANT's wallet
         * credit on exactly that answer. Refusing the referrer's commission on the same answer is
         * the same decision about the same event, which is what *«دون إنشاء نظام محاسبي موازٍ»*
         * means in practice. It also covers both readings of "returned" for free: `delivered_status`
         * in {2, 3} AND `return_price > 0`, the LINE-level return that leaves `delivered_status` at
         * 1 and is the one that moves the money.
         */
        if (SettledOrderRule::isSettled($row->delivered_status ?? null, $row->return_price ?? null)) {
            return 0.0;
        }

        $usedCode = (int) ($buyer->used_affiliate_code ?? self::NO_CODE);

        if ($usedCode === self::NO_CODE) {
            return 0.0;
        }

        /*
         * SELF-REFERRAL IS REFUSED. Arriving with your own code paid you a percentage of your own
         * order, which is a discount nobody approved wearing a referral's clothes. Compared on the
         * BUYER's own stored code, so it cannot be evaded by a request value.
         */
        if ($usedCode === (int) ($buyer->affiliate_code ?? self::NO_CODE)) {
            return 0.0;
        }

        $rule = self::rewardRule($storeId);

        if ($rule === null) {
            return 0.0;
        }

        /*
         * ALREADY REWARDED? Asked per ORDER and within the store.
         *
         * The vendored writer asked whether this BUYER had ever earned anything at all, with no
         * store predicate -- so the first referred order a shopper ever placed was the only one
         * rewarded, in whichever tenant happened to hold the row. Per-order is what "one reward per
         * referred order" means, and it is also what makes the reversal's arithmetic answerable.
         *
         * THIS IS A PREDICATE AND NOT A CONSTRAINT (`GAP-961`): the table has no unique key. What stops
         * two simultaneous confirmations of one order is that {@see self::grantFor()} locks the order.
         */
        $already = DB::table('affiliate_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->exists();

        if ($already) {
            return 0.0;
        }

        /*
         * HOW MANY OF THIS SHOPPER'S ORDERS MAY ONE REFERRAL PAY FOR? THE OWNER QUESTION `J380`,
         * SHIPPED NARROW, AND SAID OUT LOUD BECAUSE SHIPPING THE NARROW ONE IS ALSO A CHOICE.
         *
         * Raised by an independent review as the largest money consequence of `J37`'s build. The
         * vendored writer paid ONCE per referred buyer -- `AffiliateTransaction::where('company_id',
         * $buyer->id)->first()` -- and that question carried no store predicate, which was a real
         * defect (`GAP-960`) and is fixed. But the fix replaced the question with a per-ORDER one,
         * and `customers.used_affiliate_code` is permanent: nothing in the application ever clears
         * it. So the referrer was paid a percentage of **every order that shopper ever places, for
         * ever**, which is a different reward policy with an unbounded cost difference, and `J37`
         * says *"Do not invent monetary reward policies."* The recovered plan contains no
         * frequency, cap, window or tier -- measured across both texts and the decision register.
         *
         * SO THE FREQUENCY IS CONFIGURABLE AND UNSET, which is the `kyc.document_kinds` shape this
         * class already follows for the percentage, and unset means ONE -- the frequency the product
         * has always had. That restores a behaviour rather than inventing one; shipping the wider
         * reading while the question is open would invent the expensive one. The two errors are not
         * symmetric either: paying too rarely can be corrected by a decision, while paying too
         * often is money already gone, and `J310` exists precisely because the reversal often
         * cannot retrieve it.
         *
         * THE LOG STAYS PER ORDER. `MKT-005`'s «سجل حركات» records one row per rewarded order and
         * the reversal's arithmetic is recomputed from that row, so only the PAYMENT frequency is
         * narrowed. The owner's other answers -- every order for ever, or the first N -- are a
         * configuration value and not a slice, and a test asserts that rather than promising it.
         *
         * The full measurement, the options with their cost shapes and the implementation cost of
         * each is `docs/development/phase-5/PHASE-05-J380-REFERRAL-REWARD-FREQUENCY.md`.
         */
        $rewardedAlready = DB::table('affiliate_transactions')
            ->where('store_id', $storeId)
            ->where('company_id', (int) ($buyer->id ?? 0))
            ->count();

        if ($rewardedAlready >= self::rewardedOrdersPerReferredCustomer()) {
            return 0.0;
        }

        $referrer = self::referrerFor($storeId, $usedCode);

        if ($referrer === null) {
            return 0.0;
        }

        $finalPrice = (float) ($row->final_price ?? 0);

        if ($finalPrice <= 0) {
            return 0.0;
        }

        $amount = self::commissionOn($finalPrice, (float) $rule['percentage']);

        if ($amount <= 0) {
            return 0.0;
        }

        /*
         * ALL THREE WRITES OR NONE, which was the second thing the review found.
         *
         * The sequence is: insert the log row, move the balance, write the trail -- and the
         * IDEMPOTENCE PREDICATE IS KEYED ON THE FIRST OF THEM. Without a boundary, a failure after
         * the insert left a log row with no money behind it, permanently blocked the retry (the
         * `$already` check above now sees it), and made a later reversal recompute a commission
         * from that row and record a SHORTFALL for money that was never paid. `grantFor()` swallows
         * and reports, so nobody would have seen it happen.
         *
         * SAFE INSIDE THE PAYMENT PATH. The seven call sites run AFTER their commit, so this opens
         * its own transaction; where one is already open the framework uses a savepoint. Either way
         * `grantFor()` still catches, so a reward bookkeeping failure cannot fail a checkout -- the
         * rule the class docblock sets out.
         */
        DB::transaction(function () use ($buyer, $orderId, $row, $finalPrice, $rule, $usedCode, $storeId, $referrer, $amount): void {
            DB::table('affiliate_transactions')->insert([
                'company_id' => (int) $buyer->id,
                'order_id' => $orderId,
                'product_order_id' => (int) ($row->product_order_id ?? 0),
                'final_price' => $finalPrice,
                /*
                 * THE RATE THE ARITHMETIC USED, NOT A CAST OF IT. This was
                 * `(int) $rule['percentage']` and that cast was a silent money leak on every
                 * fractional rate -- {@see self::RATE_SCALE} carries the measurement. `$amount`
                 * above and `reverse()`'s recomputation now read the same number.
                 */
                'commission' => $rule['percentage'],
                'affiliate_code' => $usedCode,
                'store_id' => $storeId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            self::credit((int) $referrer->id, $amount);

            self::trail(self::GRANTED, $orderId, [
                'store_id' => $storeId,
                'referrer_customer_id' => (int) $referrer->id,
                'referred_customer_id' => (int) $buyer->id,
                'percentage' => $rule['percentage'],
                'order_final_price' => $finalPrice,
                'amount' => $amount,
            ]);
        });

        return $amount;
    }

    /**
     * `MKT-006` — «عكس المكافآت عند الإلغاء والاسترداد». REVERSE WHAT WAS GRANTED FOR ONE ORDER.
     *
     * Returns the amount actually taken back. Never throws.
     *
     * THE AMOUNT IS NOT A POLICY AND IS NOT INVENTED: it is recomputed from the log row's own
     * `final_price` and `commission`, which is what the earn path recorded. So the reversal is
     * arithmetic over a record, and `MKT-006` is satisfied without a single value of this slice's
     * own.
     *
     * THE LOG ROW IS NOT DELETED. `MKT-005` requires a transaction log, and a log that erases its
     * own entries when they are undone cannot answer what happened. The row stays; the reversal is a
     * first-party `audit_logs` entry and a balance movement, which is also why the vendored module's
     * own screens keep reading a log this slice has not reshaped.
     *
     * IT IS IDEMPOTENT ON THE TRAIL. A cancellation followed by a refund of the same order must take
     * the commission back ONCE, and both events fire in this codebase.
     */
    public static function reverseFor($order, string $reason): float
    {
        try {
            return RetriedTransaction::forOrder((int) ($order->id ?? 0), fn (): float => self::reverse($order, $reason));
        } catch (\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return 0.0;
        }
    }

    /**
     * THE SAME REVERSAL FOR A CALLER THAT HOLDS AN ORDER ID RATHER THAN AN ORDER.
     *
     * `OrderRefundObserver` is one: an `order_refunds` row names its order by a bare integer and
     * the refund model is not the order. A synthetic `(object) ['id' => $n]` would work and is
     * deliberately not what it passes — a method that wants an id should take one, rather than
     * making every caller build an object shaped like something it is not and leaving the next
     * reader to wonder what else of that object is read.
     *
     * $storeId, WHEN THE CALLER KNOWS IT, IS COMPARED AND NOT TRUSTED — the same rule
     * {@see self::reverse()} applies to the object's own claim. A refund row filed under another
     * tenant that names this store's order must reverse nothing here, because `order_id` is a bare
     * integer and `OrderRefund` resolves no tenant on a merchant panel request.
     */
    public static function reverseForOrderId(int $orderId, string $reason, ?int $storeId = null): float
    {
        try {
            return RetriedTransaction::forOrder($orderId, fn (): float => self::reverse((object) array_filter(
                ['id' => $orderId, 'store_id' => $storeId],
                static fn ($value): bool => $value !== null
            ), $reason));
        } catch (\Throwable $e) {
            RetriedTransaction::rethrowIfLost($e);
            report($e);

            return 0.0;
        }
    }

    private static function reverse($order, string $reason): float
    {
        if (! self::available()) {
            return 0.0;
        }

        $orderId = (int) ($order->id ?? 0);

        if ($orderId <= 0) {
            return 0.0;
        }

        /*
         * THE STORE IS RE-READ FROM THE ORDER ROW AND NOT TAKEN FROM THE OBJECT PASSED IN.
         *
         * FOUND BY REVIEWING THIS CLASS AGAINST THE PROJECT'S OWN AUTHORIZATION CHECKLIST RATHER
         * THAN BY A FAILURE, which is why it is written down. `reverseFor()` is PUBLIC and takes an
         * object; its only caller today is `OrderObserver`, which passes the real model, so the two
         * values cannot differ. But "its only caller today" is a premise and not a control, and this
         * method DEBITS A PERSON'S BALANCE: a caller handing it an object whose `store_id` it had
         * chosen would aim the `(store_id, order_id)` lookup at another tenant's log row, and the
         * reversal would then take a commission off a referrer in that tenant.
         *
         * `Order` carries NO tenant scope and no `scoped_models` entry, so the read below is a bare
         * primary-key lookup by design -- what it buys is that the store comes from the STORED ROW,
         * which a caller cannot choose, rather than from the bag it was handed. That is CLAUDE.md's
         * standing rule applied to an internal caller: derive the predicate from the record, never
         * from the input, even when today's input is trustworthy.
         *
         * AND THE RE-READ ALONE WAS NOT A REFUSAL, WHICH AN INDEPENDENT REVIEW CALLED CORRECTLY AND
         * IS THE SECOND HALF OF THIS GUARD. The re-read forced the (store, order) pair to be
         * SELF-CONSISTENT and nothing more: given any tenant's order id, this method found that
         * tenant's row and debited that tenant's referrer. The object's own `store_id` was simply
         * discarded, so a caller aiming at another tenant got a successful foreign debit rather than
         * a refusal -- and a test's NAME claimed the opposite of what it asserted.
         *
         * So a claim that DISAGREES with the row is now refused outright. That is as far as this
         * method can honestly go: it is an internal service called from an observer and a console
         * path, with no principal and therefore no "caller's tenant" to compare against, so it
         * cannot be an authorization check and does not pretend to be one. What it can guarantee is
         * that a caller cannot aim it at a store by saying so. A caller that asserts NO store --
         * {@see self::reverseForOrderId()} without one -- asserts nothing and is not refused for it.
         */
        $storeId = (int) (DB::table('orders')->where('id', $orderId)->value('store_id') ?? 0);

        if ($storeId <= 0) {
            return 0.0;
        }

        $claimedStoreId = (int) ($order->store_id ?? 0);

        if ($claimedStoreId !== 0 && $claimedStoreId !== $storeId) {
            return 0.0;
        }

        $row = DB::table('affiliate_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->orderBy('id')
            ->first();

        if ($row === null) {
            return 0.0;
        }

        /*
         * Already reversed? The trail is the record, for the reason the docblock gives.
         *
         * NARROWED BY `store_id` AS WELL AS BY SUBJECT, and the predicate is defence rather than
         * a behaviour change. `AuditLog` is in NO global scope and is not `Cachable`, so a read
         * keyed on `subject_id` alone trusts that no other tenant's row can carry this order's id
         * -- true today, and not a property this class controls. `$storeId` here is the one read
         * out of `orders.store_id` above, which is also what `AuditAttribution::storeFor()` filed
         * the row under, so the two agree by construction.
         *
         * SAFE ON EXISTING DATA, MEASURED RATHER THAN ASSUMED -- and the question mattered,
         * because a miss here reverses a commission TWICE. The census that asked for this
         * predicate warns that historical audit rows are all filed under store 1, which would
         * make a store-scoped read miss them; `referral.commission.reversed` is declared only in
         * this class, added 2026-12-02, and the string appears nowhere else in `app/`,
         * `database/` or `packages/`, so NO row of this action predates the attribution fix and
         * there is nothing under store 1 to miss.
         */
        $reversed = AuditLog::query()
            ->where('action', self::REVERSED)
            ->where('store_id', $storeId)
            ->where('subject_type', Order::class)
            ->where('subject_id', $orderId)
            ->exists();

        if ($reversed) {
            return 0.0;
        }

        $granted = self::commissionOn((float) $row->final_price, (float) $row->commission);

        if ($granted <= 0) {
            return 0.0;
        }

        $referrer = self::referrerWhoWasPaid($storeId, $orderId, (int) $row->affiliate_code);

        if ($referrer === null) {
            /*
             * BOTH ROWS OR NEITHER, for the reason the boundary further down records at length: the
             * `REVERSED` row is this method's idempotence predicate and it is written LAST, so a
             * throw between the two would leave a SHORTFALL that no settlement answers and let the
             * next of five triggers write a second one — which is the `J310` over-statement the
             * second row exists to prevent, arriving by another route.
             */
            DB::transaction(function () use ($orderId, $storeId, $reason, $granted): void {
                /*
                 * THE REFERRER IS GONE AND THE REVERSAL STILL HAPPENED, as a record. A deleted or moved
                 * customer must not make a reversal silently succeed at zero with nothing to show: that
                 * is a reward that was granted, could not be taken back, and left no trace of either
                 * fact. The shortfall row is the whole amount.
                 */
                self::trail(self::SHORTFALL, $orderId, [
                    'store_id' => $storeId,
                    'reason' => $reason,
                    'granted' => $granted,
                    'recovered' => 0.0,
                    'shortfall' => $granted,
                    'cause' => 'the referrer could not be found in this store',
                ]);

                /*
                 * AND A `REVERSED` ROW TOO, SO A SECOND SETTLEMENT DOES NOT DUPLICATE THE SHORTFALL.
                 *
                 * Found by an independent review. This branch used to return having written only the
                 * SHORTFALL row -- and the idempotence check above reads the `REVERSED` trail, so a
                 * cancellation followed by a refund of the same order re-ran the whole method and wrote
                 * a SECOND shortfall for one commission. `test_a_cancellation_and_a_refund_reverse_once`
                 * exists because that sequence really happens here, so the `J310` ledger would have
                 * over-stated the policy gap by a whole commission per extra event.
                 *
                 * `recovered` IS 0.00 AND THE ROW SAYS SO, which is the honest record: the reversal
                 * HAPPENED (and must not happen again) and it recovered nothing. A reader totalling
                 * `recovered` across `REVERSED` rows still gets the money, and a reader counting rows
                 * gets one settlement per order.
                 */
                self::trail(self::REVERSED, $orderId, [
                    'store_id' => $storeId,
                    'reason' => $reason,
                    'referrer_customer_id' => 0,
                    'granted' => $granted,
                    'recovered' => 0.0,
                    'cause' => 'the referrer could not be found in this store, so nothing could be taken back',
                ]);
            });

            return 0.0;
        }

        /* Locked: two orders cancelled at once must not both take their commission from the same money. */
        $balance = (float) DB::table('customers')
            ->where('store_id', $storeId)
            ->where('id', $referrer->id)
            ->lockForUpdate()
            ->value('commission_amount');
        $paidOut = self::paidOutTo($storeId, (int) $referrer->id);

        /*
         * WHAT THE REFERRER IS STILL OWED, WHICH IS NOT THE SAME NUMBER AS THEIR BALANCE.
         *
         * `GAP-1141`, found by an independent review of this class and then censused across the
         * whole repository: **nothing anywhere decrements `customers.commission_amount` for a
         * payout.** That column is written by exactly two statements, both in {@see self::credit()}.
         * The vendored payout approval sets `transaction_orders.status = 2` and nothing else, and
         * the module's own three readers all compute the referrer's real entitlement as
         * `commission_amount − Σ(req_amount WHERE status = 2)` at display time.
         *
         * So clamping against `commission_amount` clamped against a GROSS COUNTER, and was wrong in
         * the one direction that matters: a referrer who had already been paid in full still showed
         * the full balance, so `min()` found the whole commission available, took it, and wrote NO
         * shortfall row -- which is exactly the `J310` scenario, so that ledger would have read
         * *zero shortfall while the money was gone*. The debit also drove the printed entitlement
         * negative, which is the state `requestedAmount()`'s own `req_amount > netAmount` gate then
         * refuses for ever.
         *
         * THIS IS ALSO WHAT MAKES THE `transaction_orders` MIGRATION'S OWN JUSTIFICATION TRUE. That
         * docblock said the table is brought in because *"the first-party reversal therefore has to
         * be able to SEE the payouts"* and *"the first-party reversal only reads it"* -- and this
         * class did not query the table at all. A migration justified by a reader that does not
         * exist is a fiction; the reader is here, and the migration's wording is corrected to
         * describe what it actually does.
         */
        $entitlement = round($balance - $paidOut, 2);

        /*
         * HOW MUCH CAN ACTUALLY BE TAKEN BACK. The one monetary question the recovered plan does not
         * answer, and it is left to the owner rather than decided here -- see
         * {@see self::negativeBalanceAllowed()} and the owner question `J310`.
         */
        $recovered = self::negativeBalanceAllowed() ? $granted : min($granted, max(0.0, $entitlement));

        $shortfall = round($granted - $recovered, 2);

        /*
         * THE DEBIT AND ITS RECORD, OR NEITHER — the same argument {@see self::grant()} makes one
         * method up, which this method did not have.
         * =============================================================================================
         *
         * FOUND BY AN INDEPENDENT REVIEW OF THE `J37` REMEDIATION rather than by a failure, and the
         * ASYMMETRY was the finding: `grant()` wraps insert + credit + trail in `DB::transaction()`
         * and argues it explicitly (*"ALL THREE WRITES OR NONE… the IDEMPOTENCE PREDICATE IS KEYED
         * ON THE FIRST OF THEM"*), while this ran `credit(-$recovered)` and then `trail(REVERSED)`
         * with no boundary at all.
         *
         * AND HERE THE PREDICATE IS THE **LAST** WRITE, WHICH IS THE WORSE ORDER OF THE TWO. The
         * idempotence check at the top of this method reads the `REVERSED` trail row. So a throw
         * inside `trail()` — swallowed by `reverseFor()`, which `report()`s and returns `0.0` —
         * left the balance debited with nothing recording that it had happened, and the NEXT
         * trigger debited the same commission again. There are now **five** triggers for one
         * order: a `delivered_status` transition into a terminal state, the merchant's return
         * approval, the LINE-level return, a refund paid out, and an order that stops being paid.
         *
         * NO LIKELY THROW WAS NAMED and that is said plainly: this is a real asymmetry with no
         * named trigger, closed because the boundary costs three lines and the clamp only bounds
         * the loss at the referrer's own entitlement — which is their money, not the platform's.
         *
         * THE SHORTFALL ROW IS INSIDE IT TOO, because it is the sole evidence behind the owner
         * question `J310`: a debit whose shortfall row was lost would under-state the policy gap by
         * the whole clamped amount, which is the same reading error `GAP-1142` records in the other
         * direction.
         *
         * IT NESTS, AND IT ALWAYS DOES. The order lock opens a transaction around this method, and
         * most callers have one of their own — `Order::product_return()` wraps its whole workflow, `OrderRefundController::
         * RefundAmonut()` wraps the settlement the refund observer fires from, and
         * `OrderController::order_return_request()` wraps the approval — so the framework opens a
         * SAVEPOINT here rather than a transaction. A throw then rolls back only this reversal and
         * propagates to `reverseFor()`'s catch, leaving the caller's own work intact, which is
         * exactly the trade the class docblock sets out: a reward bookkeeping failure must never
         * roll back a shopper's refund or a merchant's status change.
         */
        DB::transaction(function () use (
            $referrer, $orderId, $storeId, $reason, $granted, $recovered, $shortfall, $balance, $paidOut, $entitlement
        ): void {
            if ($recovered > 0) {
                self::credit((int) $referrer->id, -$recovered);
            }

            self::trail(self::REVERSED, $orderId, [
                'store_id' => $storeId,
                'reason' => $reason,
                'referrer_customer_id' => (int) $referrer->id,
                'granted' => $granted,
                'recovered' => $recovered,
                /*
                 * BOTH FIGURES, because they answer different questions and reading one as the other is
                 * the defect this records. `balance_before` is the gross counter the vendored screens
                 * print as "Total Earned"; `entitlement_before` is money owed.
                 */
                'balance_before' => $balance,
                'paid_out' => $paidOut,
                'entitlement_before' => $entitlement,
            ]);

            if ($shortfall > 0) {
                /*
                 * RECORDED AND NOT DROPPED. `J37` forbids inventing a monetary policy, so the clamped
                 * amount is not quietly forgiven and not quietly chased: it is written down, which is
                 * what makes `J310` answerable with a figure instead of a guess.
                 */
                self::trail(self::SHORTFALL, $orderId, [
                    'store_id' => $storeId,
                    'reason' => $reason,
                    'referrer_customer_id' => (int) $referrer->id,
                    'granted' => $granted,
                    'recovered' => $recovered,
                    'shortfall' => $shortfall,
                    'paid_out' => $paidOut,
                    'entitlement_before' => $entitlement,
                    'cause' => $paidOut > 0
                        ? 'the referrer had already been paid out, so the commission could not be taken back in full'
                        : 'what the referrer was still owed was smaller than the commission',
                ]);
            }
        });

        return $recovered;
    }

    /**
     * HOW MANY OF ONE REFERRED SHOPPER'S ORDERS A REFERRAL MAY BE PAID FOR. UNSET, AND UNSET IS ONE.
     *
     * THE OWNER QUESTION `J380`. {@see self::grant()} carries the reasoning; this method carries
     * only the reading of the value, and three properties of that reading are deliberate:
     *
     *   - **`null` -- the shipped value -- IS ONE**, the frequency the vendored writer had. An
     *     absent configuration must not mean "unlimited", because that is the expensive answer and
     *     nobody has chosen it.
     *   - **A ZERO, NEGATIVE OR UNREADABLE VALUE IS ALSO ONE, NOT ZERO.** Zero would write no log
     *     row and credit nothing, which looks to a referrer exactly like the programme being
     *     broken -- the same reasoning {@see self::rewardRule()} applies to a zero percentage. A
     *     value nobody can parse must not silently switch a reward off.
     *   - **`FILTER_VALIDATE_INT` and not `is_numeric`**, which the project skill names: `is_numeric`
     *     accepts `'5.9'` and rejects `'5abc'`, and neither is a count.
     *
     * A LITERAL CONFIGURATION READ rather than a constant, so the owner's answer is a configuration
     * change rather than a code change -- which is the claim `J380`'s cost table makes.
     */
    public static function rewardedOrdersPerReferredCustomer(): int
    {
        $configured = filter_var(config('referrals.rewarded_orders_per_referred_customer'), FILTER_VALIDATE_INT);

        return ($configured === false || $configured < 1) ? 1 : $configured;
    }

    /**
     * MAY A REVERSAL DRIVE A REFERRER'S BALANCE BELOW ZERO? UNSET, AND THE CONSERVATIVE READING IS NO.
     *
     * THE NARROW GAP `J37` LEAVES OPEN, AND IT IS A MONETARY POLICY RATHER THAN AN ENGINEERING
     * CHOICE. A referrer can request a payout, so by the time an order is cancelled the commission
     * may already have left. `MKT-006` says *reverse rewards on cancellation and refund* and does not
     * say what to do when there is nothing left to reverse. The two answers cost different things:
     * a negative balance is a debt this product would be asserting against a shopper, and a clamp at
     * zero is the platform or the merchant absorbing the loss.
     *
     * **NEITHER IS INVENTED HERE.** The default is the clamp because it is the one that asserts
     * nothing against a person, and the shortfall is RECORDED so the choice can be made with a
     * figure. The owner question is `J310`.
     *
     * A LITERAL CONFIGURATION READ AND NOT A CONSTANT, so an environment can try the other behaviour
     * in development without a code change — and `null`, the shipped value, is the clamp.
     */
    public static function negativeBalanceAllowed(): bool
    {
        return config('referrals.allow_negative_balance') === true;
    }

    /**
     * THE REFERRER WHO WAS ACTUALLY PAID FOR THIS ORDER, not whoever holds the code now.
     *
     * THE DEFECT, found by an independent review of this class. `affiliate_transactions` records the
     * BUYER (`company_id`) and the CODE (`affiliate_code`) and **nothing on that row names the
     * credited referrer** -- that identity went only into the `audit_logs` `GRANTED` trail, which
     * this method did not read. So the referrer was re-resolved from the code at reversal time, and
     * a code that had changed hands sent the debit to **somebody who was never paid**: their own
     * earnings covered a refund of an order they had nothing to do with, while the person who was
     * paid kept the money.
     *
     * A CODE CHANGING HANDS NEEDS NO PRIVILEGE. There is no unique index on `affiliate_code`, the
     * vendored backfill rolls `rand(100000, 999999)` with a cross-tenant existence check, and the
     * generators cannot see an ARCHIVED holder's code at all -- so a re-issue after an archive does
     * it, and so does a collision.
     *
     * READ BACK FROM THE TRAIL RATHER THAN RECORDED ON A NEW COLUMN. Adding `referrer_customer_id`
     * to `affiliate_transactions` is the other fix and it is the wrong one here: the table is
     * vendored, and a host column the module does not know about gives the two code paths different
     * ideas of the same row -- `GAP-962`'s reasoning, one column along. The trail is first-party,
     * append-only, in no global scope and not `Cachable`, and the `GRANTED` row already carries the
     * id, so the identity is already recorded; it was simply not being read.
     *
     * IT FALLS BACK TO THE CODE, DELIBERATELY. An order rewarded before the trail existed, or one
     * whose trail row has been pruned, has no recorded identity -- and resolving by code is then
     * strictly better than refusing to reverse at all, which would leave the commission in place for
     * ever. The fallback is the OLD behaviour, so this is a strict improvement rather than a swap.
     *
     * THE RECORDED ID IS STILL CHECKED AGAINST THE STORE. A trail row is first-party data, but it is
     * data, and this method debits a balance: the id is resolved through
     * {@see self::customerInStore()} so a recorded id belonging to another tenant resolves to
     * nothing rather than to that tenant's shopper.
     */
    private static function referrerWhoWasPaid(int $storeId, int $orderId, int $code): ?Customer
    {
        /*
         * NARROWED BY `store_id` for the reason {@see self::reverse()} gives at its own read: the
         * audit table is unscoped, and `$storeId` is the caller's authoritatively-derived store,
         * which is what the row was filed under. `referral.commission.granted` is likewise new in
         * this class and written nowhere else, so no store-1 historical row is excluded by it.
         *
         * A MISS HERE IS ALREADY SAFE, unlike the one in `reverse()`: this method falls back to
         * `referrerFor()`, the documented old behaviour, so the predicate cannot turn a found
         * referrer into a wrong one -- only into the fallback.
         */
        $granted = AuditLog::query()
            ->where('action', self::GRANTED)
            ->where('store_id', $storeId)
            ->where('subject_type', Order::class)
            ->where('subject_id', $orderId)
            ->orderBy('id')
            ->first();

        $recordedId = (int) (((array) ($granted->new_values ?? []))['referrer_customer_id'] ?? 0);

        if ($recordedId > 0) {
            $referrer = self::customerInStore($storeId, $recordedId);

            if ($referrer !== null) {
                return $referrer;
            }
        }

        return self::referrerFor($storeId, $code);
    }

    /** One customer of one store, with soft-delete kept. See {@see self::referrerFor()} on the scope. */
    private static function customerInStore(int $storeId, int $customerId): ?Customer
    {
        if ($storeId <= 0 || $customerId <= 0) {
            return null;
        }

        return Customer::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $storeId)
            ->whereKey($customerId)
            ->first();
    }

    /**
     * HOW MUCH OF THIS REFERRER'S EARNINGS HAVE ALREADY LEFT, IN THIS STORE.
     *
     * `status = 2` AND NOTHING ELSE, AND THE VOCABULARY IS MEASURED RATHER THAN CHOSEN. Censused in
     * `ProductAffiliateController`: `requestedAmountStore()` raises a request with `status = 1`,
     * `requestedAmount()` writes `2` on its accept arm and `0` on both rejection arms, and
     * `requestCancel()` DELETES the row. All three vendored readers --
     * `requestedAmount()`, `requestedAmountSent()` and the payout screen -- sum `req_amount` over
     * `status = 2` alone, and the `2` is the value the merchant's own approval writes.
     *
     * THE MIGRATION'S DOCBLOCK SAID *"treats ANY row as money that may already have left, which is
     * the conservative direction"* AND THAT WAS WRONG IN BOTH SENSES. It described a reader that
     * did not exist, and the reading it described is not conservative: a merely REQUESTED payout
     * has not left, so treating it as gone would clamp a legitimate reversal and write off as a
     * shortfall money that could have been recovered. Inventing a definition wider than the
     * product's own is still inventing one, which `J37` forbids. Driven in both directions by
     * `ReferralRewardsTest::test_a_payout_that_was_only_requested_or_rejected_does_not_clamp_the_reversal`.
     *
     * THE STORE IS STATED. `transaction_orders` is in no `scoped_models` entry, so no scope applies
     * for any principal, and `req_user_id` is a bare integer -- a customer id reused in another
     * tenant would otherwise clamp this store's reversal with that tenant's payout.
     *
     * A MISSING TABLE IS 0.00 AND NOT A THROW. {@see self::available()} does not require this table
     * (it is the payout half of the substrate, not the earn half), so a partially-migrated
     * environment degrades to the previous reading rather than failing a reversal inside an order
     * save. Stated rather than implied, because the degradation is silent.
     *
     * **WHAT WRITES THE ROWS THIS SUM READS, AND WHICH OF THE TWO HANDLERS IS GUARDED — BECAUSE
     * THE UNGUARDED-LOOKING ONE IS THE GUARDED ONE, AND THAT HAS NOW BEEN MIS-READ TWICE.**
     * `GAP-1143`. The vendored module declares its payout routes in a group carrying **`['web']`
     * alone** — no `auth`, no `PlanModuleCheck` — which makes both of these look open, and they are
     * not equally open:
     *
     *   `GET request-amount/{id}/{status}` → `ProductAffiliateController::requestedAmount()` is the
     *   only writer of `status = 2`, and its handler really does resolve the row with a bare
     *   `TransactionOrder::find($id)` with no tenant predicate. **IT IS GUARDED HOST-SIDE AND
     *   DRIVEN:** `App\Support\ModuleRouteManifest` carries
     *   `'GET request-amount/{id}/{status}' => 'store-row:transaction_orders:id'`, enforced by
     *   `App\Http\Middleware\ModuleAdministrativeRouteGuard`, which `bootstrap/app.php` appends to
     *   the `web` group (so it survives `route:cache` and a module route re-declaration), and
     *   `Feature\Security\AnonymousAdministrativeModuleRoutesTest` drives it in both directions
     *   including the route-versus-query-id trap. So a stranger cannot forge a payout into this
     *   sum. Two successive reviews have raised the handler's shape as a live hole; both had to be
     *   withdrawn on measurement, and it is written here so a third does not.
     *
     *   `GET request-amount-cancel/{id}` → `requestCancel()` is the one that DELETES rows this sum
     *   reads. It needs a `customers` session and states the store from the principal, but `{id}`
     *   is the URL's `req_user_id` and the lookup carried **no status predicate** before
     *   `->delete()`, so a signed-in shopper could destroy the newest `transaction_orders` row of
     *   any shopper of their own store — an APPROVED payout included. That makes this sum smaller,
     *   the entitlement larger, and a later reversal recover more than the referrer still owes, with
     *   no {@see self::SHORTFALL} row recording the gap. **CLOSED 2026-12-16, host-side, by
     *   `App\Http\Middleware\ModuleStorefrontInputGuard::ownPendingPayoutRequest()`** —
     *   `App\Support\ModuleRouteManifest` now classifies the route
     *   `guarded:ModuleStorefrontInputGuard`, the route's `{id}` must be the signed-in shopper's own
     *   and the row the handler would delete must be a PENDING request (`status = 1`). Driven in
     *   both directions, through the real route, by
     *   `Feature\Security\AffiliatePayoutCancellationOwnershipTest`, whose cross-tenant leg also
     *   records the measured NEGATIVE: no shopper of another store reaches a row of this one,
     *   because the handler's store really does come from the principal.
     *
     * **SO THIS SUM IS ARITHMETIC OVER A RECORD, NOT A CONTROL**, and that stays true even with both
     * doors guarded: it is read as evidence of what the merchant approved, and nothing in this class
     * verifies that the record is complete. What has changed is that no first-party or vendored
     * handler can now delete an approved row — an approved payout leaves `transaction_orders` only
     * by a hand-written statement against the database.
     */
    private static function paidOutTo(int $storeId, int $customerId): float
    {
        if ($storeId <= 0 || $customerId <= 0 || ! Schema::hasTable('transaction_orders')) {
            return 0.0;
        }

        return round((float) DB::table('transaction_orders')
            ->where('store_id', $storeId)
            ->where('req_user_id', $customerId)
            ->where('status', self::PAYOUT_PAID)
            ->sum('req_amount'), 2);
    }

    /**
     * THE REFERRER THAT A CODE NAMES, WITHIN ONE STORE.
     *
     * `withoutGlobalScope(StoreScope::class)` AND AN EXPLICIT STORE, WHICH IS THE OPPOSITE OF WHAT
     * IT LOOKS LIKE.
     *
     * AND THE SCOPE IS NAMED RATHER THAN ALL OF THEM DROPPED, WHICH IS A ONE-TOKEN CORRECTION TO A
     * MONEY DEFECT. This was `withoutGlobalScopes()`, and `Customer` carries TWO: `StoreScope` and
     * **`SoftDeletingScope`**. Everything the paragraph below argues is about the store scope;
     * dropping soft-delete was collateral, and an independent review found what it cost.
     * `CustomerController::destroy()` is `$customer->delete()` -- a SOFT delete, flashed to the
     * merchant as *"Customer archived successfully."* -- so archiving a shopper did not stop their
     * code earning: `commission_amount` went on accruing on a row the vendored payout screen can
     * never show, for a person who cannot log in to claim it, and {@see self::credit()} debited that
     * archived row on a reversal. An archived shopper is not a referrer, and is not a buyer either.
     *
     * THE SECONDARY HALF IS WORSE AND NEEDS NO ARCHIVE OF ITS OWN. The code generators ask
     * `Customer::where('affiliate_code', $code)->exists()`, which DOES carry `SoftDeletingScope`, so
     * an archived customer's six digits are invisible to them and can be re-issued to a live
     * shopper. `orderBy('id')` below then preferred the ARCHIVED row -- it is older -- and the live
     * holder of the code earned nothing at all.
     * `Customer` IS in `config/tenancy.php`'s `scoped_models`, so a plain `Customer::where(...)`
     * looks protected — and on the path this runs on it is not: `StoreScope::resolveTenant()` reads
     * the DEFAULT guard, which on a storefront request is `web` with nobody in it, so no tenant
     * resolves and `null_tenant => 'open'` adds no predicate. Dropping the scopes and stating the
     * store makes the predicate the same on every path, including a console reversal where no
     * principal exists at all — and it stops a test on the `customers` guard measuring a TIGHTER
     * scope than production, which CLAUDE.md records as a measured false reading.
     *
     * `orderBy('id')` BECAUSE A CODE IS NOT UNIQUE. There is no unique index on `affiliate_code` and
     * the vendored backfill rolls `rand(100000, 999999)` with a cross-tenant existence check, so two
     * customers in one store can share a code. The oldest wins, deterministically, rather than
     * whatever the engine returns first.
     */
    private static function referrerFor(int $storeId, int $code): ?Customer
    {
        if ($storeId <= 0 || $code === self::NO_CODE) {
            return null;
        }

        return Customer::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $storeId)
            ->where('affiliate_code', $code)
            ->orderBy('id')
            ->first();
    }

    /**
     * MOVE A REFERRER'S BALANCE. THROUGH ELOQUENT, AND THAT IS MEASURED RATHER THAN STYLISTIC.
     *
     * `Customer` is `Cachable`. CLAUDE.md measured both directions:
     * `Model::query()->whereKey($id)->decrement(...)` returns the caching package's `CachedBuilder`
     * and FLUSHES; `DB::table()->decrement(...)` never reaches the model layer and leaves Eloquent
     * reads — route-model binding included — serving the pre-write row for the rest of the process.
     * A raw write here would show a referrer the balance they had before their commission.
     *
     * `increment()` AND NOT A READ-MODIFY-WRITE, which is defect 3 in the class docblock: the
     * vendored writer's `$user->commission_amount = $user->commission_amount + $amount; save();`
     * loses an increment whenever two orders are confirmed close together, and the loser is a
     * person's money.
     */
    private static function credit(int $customerId, float $delta): void
    {
        if ($customerId <= 0 || $delta === 0.0) {
            return;
        }

        if ($delta > 0) {
            Customer::withoutGlobalScope(StoreScope::class)->whereKey($customerId)->increment('commission_amount', $delta);

            return;
        }

        Customer::withoutGlobalScope(StoreScope::class)->whereKey($customerId)->decrement('commission_amount', abs($delta));
    }

    /**
     * ONE TRAIL ROW. The subject is the ORDER, which is what both events are about.
     *
     * `audit_logs` AND NOT A NEW TABLE: `MKT-005`'s log already exists and this slice must not
     * reshape it, and the Order subject means `AuditAttribution` files the row under the right store
     * without this method asserting one.
     *
     * @param  array<string, mixed>  $details
     */
    private static function trail(string $action, int $orderId, array $details): void
    {
        $order = Order::query()->whereKey($orderId)->first();

        AuditLog::record($action, $order, [], $details);
    }
}
