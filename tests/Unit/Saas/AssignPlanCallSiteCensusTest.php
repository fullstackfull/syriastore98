<?php

namespace Tests\Unit\Saas;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScansPhpMethods;

/**
 * EVERY METHOD THAT CALLS `User::assignPlan()` MORE THAN ONCE, AND WHY EACH ONE IS SAFE.
 * =================================================================================================
 *
 * **THE DEFECT THIS EXISTS FOR.** Owner ruling `J28` (2026-12-02) made `assignPlan()` measure a
 * SAME-PLAN renewal from the expiry already stored when that expiry is still in the future. The
 * ruling is correct and owner-approved. What it exposed is a shape that had been harmless for as
 * long as it existed: ten methods called `assignPlan()` **twice in one basic block, on the same
 * subject and the same plan, for one purchase** — `assignPlan()`, then `PlanOrder::create(...)`,
 * then `assignPlan()` again. Before `J28` both calls wrote `now() + 1 period` and the second was a
 * no-op. After it, the second call sees a same-plan assignment with a future expiry — the one the
 * first call just wrote — and anchors on it. **One legitimate purchase granted two periods**, with
 * no attacker and no replay: a merchant completing a first, ordinary activation received the wrong
 * amount of entitlement. Measured on two real HTTP doors by
 * `tests\Feature\Saas\OnePurchaseGrantsOnePeriodTest`.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY A PER-FILE COUNT IS THE WRONG QUESTION, AND IT WAS ASKED FIRST
 * -------------------------------------------------------------------------------------------------
 *
 * `->assignPlan(` counted PER FILE reports **23 files** and tells you nothing: most gateways have
 * one call in the checkout initiator and one in the browser-return handler, which are two different
 * requests and entirely correct. The question is **two calls that both execute in ONE request on
 * the same subject and plan**, so every call is resolved to its enclosing method and only methods
 * holding two or more are asked about.
 *
 * **AND A RAW GREP OVER-COUNTS BY 18 PER CENT.** Measured 2026-12-02 across `app/`, `packages/`,
 * `routes/`, `database/` and `config/`: **68** files contain the string `assignPlan` and **12** hold
 * no invocation at all — eleven are prose (this codebase discusses `assignPlan(1)` at length in
 * docblocks, route comments and a `config/operator_approvals.php` description) and the twelfth is
 * `app/Models/User.php`, which holds the DECLARATION. `ScansPhpMethods` drops `T_COMMENT` and
 * `T_DOC_COMMENT` by token type, so this census reads code. CLAUDE.md §3 records a census being
 * satisfied — or broken — by prose about the thing it measures **eight times**.
 *
 * **THE SCANNER IS THE SHARED ONE ON PURPOSE.** A second copy of that brace walk was already wrong
 * and passing here: `"a{$x}b"` tokenises as `T_CURLY_OPEN`, an ARRAY token whose text is `{`, which
 * closes with a plain `}`, so a walk counting `$token === '{'` ends a method inside the string
 * literal and windows every method after it from the wrong place — 85 methods truncated and 157,827
 * characters of `app/` never scanned.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE THREE DISPOSITIONS, AND THE MIDDLE ONE IS NOT A DEFECT
 * -------------------------------------------------------------------------------------------------
 *
 * A method holding two or more calls is one of:
 *
 *   - **`BOTH_EXECUTE`** — the double grant. Two calls on one path, same subject, same plan. There
 *     are now ZERO: the redundant second call was deleted at all ten sites, and `REPAIRED` below
 *     pins each of them at exactly one call so a re-introduction fails here.
 *   - **`MUTUALLY_EXCLUSIVE`** — two or more calls that cannot both run in one request, because
 *     they are the arms of an `if`/`else`, or because the earlier one `return`s, or because the
 *     earlier one destroys the state the later one's guard tests. **These are correct code and are
 *     declared, not deleted.** Each row says which of those three it is.
 *   - **`UNREACHABLE`** — statically dead. One was: `FlutterwaveController::addpayment()`'s second
 *     call sat after an unconditional `return redirect()`. Dead, so deleted — a `return` moved by
 *     the next change would have woken a double grant with no other symptom.
 *
 * -------------------------------------------------------------------------------------------------
 *  BOTH DIRECTIONS, AND THE REMOVAL DIRECTION IS THE ONE NOBODY EXPECTS
 * -------------------------------------------------------------------------------------------------
 *
 * An undeclared multi-call method fails. A declared one that no longer holds two calls **also**
 * fails, and so does a `REPAIRED` site whose single call becomes two. CLAUDE.md records a removal
 * reddening three censuses because it read as a tidy-up: `e0133187d` took six statements out of
 * `Utility.php` and nobody noticed it was a census edit. A declaration that outlives its site is a
 * note about code that is gone, which sends the next reader to the wrong place.
 *
 * **NO LINE NUMBERS.** Every key is `path::method()`. CLAUDE.md's measured case is decisive: a
 * `\Log::warning` moved from `AccountProfileController.php:2014` to `:2096` — same file, same
 * message, same call — and the ratchet reported it as undocumented. The entry did not rot; the KEY
 * rotted. `SSLCommerzPaymentController`'s own docblock said *"assignPlan() is also called TWICE
 * (:157 and :175)"* against real lines 188 and 206, which is this hazard in the very file the
 * defect lives in.
 */
final class AssignPlanCallSiteCensusTest extends TestCase
{
    use ScansPhpMethods;

    private const BOTH_EXECUTE = 'BOTH_EXECUTE';
    private const MUTUALLY_EXCLUSIVE = 'MUTUALLY_EXCLUSIVE';

    /**
     * Every method in `app/` or `packages/` holding two or more `->assignPlan(` calls, with its
     * call count and the disposition established BY READING the control flow between them.
     *
     * @var array<string, array{calls: int, disposition: string, why: string}>
     */
    private const MULTI_CALL_METHODS = [
        'app/Http/Controllers/Auth/AuthenticatedSessionController.php::store()' => [
            'calls' => 3,
            'disposition' => self::MUTUALLY_EXCLUSIVE,
            'why' => 'THREE CALLS, ALL `assignPlan(1)`, NONE REACHABLE TOGETHER. The first two sit '
                . 'inside `if ($plan)` and each is followed immediately by a `return redirect()`, '
                . 'so neither can fall through to the other; the third is in the `elseif '
                . '(empty($plan))` arm and cannot run when `$plan` was found. Doubly safe: the '
                . 'first call also nulls `trial_expire_date`, which is exactly the column the '
                . 'second call\'s guard reads.',
        ],
        'app/Http/Controllers/Auth/RegisteredUserController.php::store()' => [
            'calls' => 6,
            'disposition' => self::MUTUALLY_EXCLUSIVE,
            'why' => 'TWO SYMMETRIC TRIOS IN OPPOSITE ARMS OF AN OUTER `if`/`else` (email '
                . 'verification on, or off), and each trio has the same shape as '
                . 'AuthenticatedSessionController::store() above: two guarded calls that each '
                . '`return redirect()` and a third in the `elseif (empty($plan) && isset($planId))` '
                . 'arm. Mutually exclusive on three nested axes, and every call passes plan 1.',
        ],
        'app/Http/Controllers/PaymentWallPaymentController.php::planPayWithPaymentWall()' => [
            'calls' => 2,
            'disposition' => self::MUTUALLY_EXCLUSIVE,
            'why' => 'THE TWO ARMS OF ONE `if ($price <= 0) { ... } else { ... }`. The free branch '
                . 'activates and returns `$res`; the paid branch charges through the Paymentwall '
                . 'SDK and activates there. Nothing can take both. (Latent anyway: '
                . '`assertPlanActivationEnabled(\'paymentwall\')` defaults to false and no '
                . 'Paymentwall SDK is in composer.json -- but the shape is safe on its own.)',
        ],
        'app/Http/Controllers/StripePaymentController.php::addpayment()' => [
            'calls' => 2,
            'disposition' => self::MUTUALLY_EXCLUSIVE,
            'why' => 'THE FREE BRANCH RETURNS. `if ($price <= 0)` hands its call to '
                . '`activatePlanWithoutPayment()` and both outcomes return, so the second call, '
                . 'after a successful charge, is reached only by a purchase that costs money.',
        ],
        /*
         * `PaystackPaymentController.php::getPaymentStatus()` WAS DECLARED HERE AND IS NOT ANY MORE.
         *
         * Its row described a replay-repair branch -- `if ($paystackExistingOrder !== null)` ->
         * `if ($paystackSameBuyer && $paystackSamePlan)` -> an unconditional `assignPlan` -> a
         * `return redirect()` either way -- and said "NOT TOUCHED BY THIS WORK: a concurrent lane
         * owns this file for a separate free-renewal hole." That lane landed. `GAP-442` replaced the
         * whole inline branch with a delegation to `GuardsPlanActivation::refusePlanActivationReplay()`
         * via `paystackReplayAnswer()`, which REFUSES a replayed reference instead of re-granting on
         * it, so the second call is gone and the method holds exactly one.
         *
         * The row therefore outlived its site, which this census's own failure message says to
         * delete -- a declaration about code that is gone sends the next reader to the wrong place.
         * It is NOT simply dropped, though: a bare deletion leaves the set comparison guarding only
         * the direction where a call comes BACK, and says nothing if the last grant disappears. The
         * site moves to `REPAIRED` instead, which pins it at exactly one call in both directions.
         */
        'app/Http/Middleware/SetLocate.php::handle()' => [
            'calls' => 2,
            'disposition' => self::MUTUALLY_EXCLUSIVE,
            'why' => 'TWO SIBLING `if` BLOCKS, AND THE FIRST DESTROYS THE SECOND\'S CONDITION. The '
                . 'first grants the first `Unlimited` plan to a lapsed merchant holding no '
                . '`plan_id`; the second downgrades a merchant whose `trial_expire_date` has '
                . 'passed, to plan 1. `assignPlan()` NULLS `trial_expire_date` and saves, and the '
                . 'second guard reads that very column on the same in-memory `$user`, so it cannot '
                . 'be true after the first call ran. The arguments also differ (`$plan->id` vs 1), '
                . 'so the same-plan test would fail even if both ran. THE ONLY CALLER NO ROUTED-DOOR '
                . 'CENSUS CAN SEE: this is middleware on the whole `web` group, so '
                . '`ReactivationFunnelTest::ASSIGN_PLAN_DOORS` correctly does not list it.',
        ],
    ];

    /**
     * EVERY METHOD THAT ONCE HELD TWO CALLS AND NOW HOLDS EXACTLY ONE, pinned at that one.
     *
     * The map is the enumeration, so no total is restated here: this docblock said "the ten
     * methods" while the array held eleven, which is the duplicated-figure hazard CLAUDE.md §4
     * records, in a file whose whole subject is a census.
     *
     * ENTRIES ARRIVE FROM TWO DIFFERENT REPAIRS AND THE DISTINCTION MATTERS WHEN READING ONE.
     *
     *   - The 2026-12-02 `J28` sweep: ten `BOTH_EXECUTE` sites whose redundant second call was
     *     deleted, plus `FlutterwaveController::addpayment()`, whose second call was `UNREACHABLE`
     *     (dead after an unconditional `return`) and was deleted for the same reason — a `return`
     *     moved by the next change would have woken a double grant with no other symptom. Those
     *     eleven all had the shape described below.
     *   - `GAP-442`: `PaystackPaymentController::getPaymentStatus()`, whose second call was NOT a
     *     same-path duplicate but a mutually-exclusive replay-repair branch that re-granted on a
     *     spent reference. It was not deleted — the branch was REPLACED by a delegation to the
     *     shared `GuardsPlanActivation::refusePlanActivationReplay()`, which refuses. So the
     *     shape paragraph below does not describe it; what it shares with the others, and the only
     *     thing this map asserts, is that the method holds exactly one call and must keep holding
     *     exactly one.
     *
     * The eleven sweep sites each had the same shape: `$u->assignPlan($plan->id)` → `if ($assignPlan['is_success'])`
     * → a `PlanOrder` row → `$u->assignPlan($plan->id)` again, identical receiver and identical
     * argument, on one path, for one purchase. Nothing between the two calls changed what the
     * second would do: the only `plan_id` written between them is `'plan_id' => $plan->id` inside
     * the `PlanOrder::create()` array — the **PlanOrder's** column, which is the census trap
     * `RenewalAnchor`'s own docblock records (a scan keyed on `->plan_id\s*=` reports 37 where
     * there is 1). `$u->cancel_subscription(...)` appears between them at four sites and is a
     * method that **does not exist** anywhere in `app/` or `packages/`, inside a `try` that logs
     * the `BadMethodCallException`: it cannot change plan state either.
     *
     * @var array<string, string>
     */
    private const REPAIRED = [
        'app/Http/Controllers/AamarpayController.php::paywithaamarpay()' => 'free branch of the coupon path',
        'app/Http/Controllers/BenefitPaymentController.php::initiatePayment()' => 'free branch of the coupon path',
        'app/Http/Controllers/CashfreeController.php::cashfreePayment()' => 'free branch of the coupon path',
        'app/Http/Controllers/CoingateController.php::coingatePaymentPrepare()' => 'if ($price <= 0) branch',
        'app/Http/Controllers/FlutterwaveController.php::addpayment()' => 'if ($price <= 0) branch; this one was UNREACHABLE, dead after a return',
        'app/Http/Controllers/MolliePaymentController.php::planPayWithMollie()' => 'if ($price <= 0) branch; the instance the owner verified by hand',
        'app/Http/Controllers/PaystackPaymentController.php::getPaymentStatus()' => 'GAP-442, not the J28 sweep: the replay-repair branch that re-granted on a spent reference was replaced by the shared refusal, so the one remaining call is the first-purchase grant',
        'app/Http/Controllers/PaytabsController.php::PaytabsPaymentPrepare()' => 'if ($price <= 0) branch',
        'app/Http/Controllers/PaytrController.php::PlanpayWithPaytr()' => 'free branch of the coupon path',
        'app/Http/Controllers/SkrillPaymentController.php::planPayWithSkrill()' => 'if ($price <= 0) branch',
        'app/Http/Controllers/SSLCommerzPaymentController.php::planGetSSLCommerzStatus()' => 'both calls in one try block; the first passed three further arguments PHP ignores',
        'app/Http/Controllers/YookassaController.php::paywithyookassa()' => 'free branch of the coupon path',
    ];

    /**
     * `relative/path.php::method()` => number of `->assignPlan(` calls in its body, for every
     * method in `app/` or `packages/` that makes at least one.
     *
     * PRE-FILTERED ON THE RAW BYTES, as `RenewalAnchorPremiseTest` is and for the same reason: a
     * raw `str_contains` is a SUPERSET of the comment-stripped population, so a file whose only
     * mention is prose is still opened and then correctly found to hold no invocation, while
     * `packages/`' seventy modules are not tokenised to answer a question about fifty-six files.
     *
     * @return array<string, int>
     */
    private function callsPerMethod(): array
    {
        $root = $this->repositoryRoot();
        $counts = [];

        foreach (['app', 'packages'] as $tree) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $tree, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                if (! str_contains((string) file_get_contents($file->getPathname()), '->assignPlan(')) {
                    continue;
                }

                $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');

                foreach ($this->methodsIn($relative) as $method) {
                    $calls = preg_match_all('/->\s*assignPlan\s*\(/', $method['body']);

                    if ($calls > 0) {
                        $counts[$relative . '::' . $method['name'] . '()'] = $calls;
                    }
                }
            }
        }

        ksort($counts);

        return $counts;
    }

    /** @return array<string, int> only the methods holding two or more */
    private function multiCallMethods(): array
    {
        return array_filter($this->callsPerMethod(), static fn (int $calls): bool => $calls >= 2);
    }

    #[Test]
    public function test_every_method_that_assigns_a_plan_twice_is_declared_and_safe(): void
    {
        $found = $this->multiCallMethods();

        $this->assertSame(
            array_keys(self::MULTI_CALL_METHODS),
            array_keys($found),
            "THE SET OF METHODS CALLING assignPlan() MORE THAN ONCE HAS CHANGED.\n"
            . "Since owner ruling J28, two calls on one path for one purchase grant TWO periods:\n"
            . "the second call sees a same-plan assignment whose expiry the first call just wrote,\n"
            . "and anchors on it. A merchant completing one legitimate activation is then given\n"
            . "entitlement nobody bought, with no attacker and no other symptom.\n"
            . "A NEW name here: read the control flow between the two calls. If both can execute,\n"
            . "delete the redundant one -- assignPlan() sets, saves and cascades on its own, so a\n"
            . "second call for one purchase was always wrong. If they cannot (two arms of an\n"
            . "if/else, or the first returns), declare it in MULTI_CALL_METHODS saying which.\n"
            . "A name MISSING here: a declaration that outlived its site. Delete the row.\n"
            . 'Declared: ' . json_encode(array_keys(self::MULTI_CALL_METHODS)) . "\n"
            . 'Found: ' . json_encode(array_keys($found))
        );

        foreach (self::MULTI_CALL_METHODS as $site => $declared) {
            $this->assertSame(
                $declared['calls'],
                $found[$site],
                $site . ' holds ' . $found[$site] . ' calls, not the ' . $declared['calls']
                . " this census declares.\nA call was added or removed in a method whose safety "
                . "rests on reading all of them, so the stated reason no longer covers the code.\n"
                . 'Declared reason: ' . $declared['why']
            );

            $this->assertSame(
                self::MUTUALLY_EXCLUSIVE,
                $declared['disposition'],
                $site . ' is declared ' . $declared['disposition'] . '. Nothing may be declared '
                . self::BOTH_EXECUTE . ' and left in the tree: that IS the double grant.'
            );
        }
    }

    /**
     * EVERY REPAIRED SITE HOLDS EXACTLY ONE CALL.
     *
     * Separate from the census above because it is a different claim: that census says "no NEW
     * double caller", this one says "the ones that had it have not got it back". A re-introduction
     * at one of these sites would otherwise only be caught by the set comparison, whose failure
     * message would not say that this exact site had already been fixed once.
     *
     * AND IT IS THE ONLY GUARD ON THE OPPOSITE DIRECTION, which is why a site that stops being a
     * multi-caller is moved here rather than merely struck off above. The set comparison can only
     * notice a call arriving; `assertArrayHasKey` below is what notices the LAST grant leaving, and
     * a plan purchase that activates nothing is the opposite defect rather than a safer one.
     */
    #[Test]
    public function test_every_repaired_site_still_assigns_the_plan_exactly_once(): void
    {
        $counts = $this->callsPerMethod();

        foreach (self::REPAIRED as $site => $where) {
            $this->assertArrayHasKey(
                $site,
                $counts,
                $site . ' no longer calls assignPlan() at all. The redundant SECOND call was '
                . 'deleted there (' . $where . '); the remaining one is the grant itself, and a '
                . 'purchase that activates nothing is the opposite defect.'
            );

            $this->assertSame(
                1,
                $counts[$site],
                $site . ' calls assignPlan() ' . $counts[$site] . ' times again. It was repaired '
                . 'on 2026-12-02 (' . $where . '): a second call for one purchase grants a second '
                . 'period since owner ruling J28. One call grants, saves and cascades on its own.'
            );
        }
    }

    /**
     * The reachability half: a census over an empty population passes forever.
     *
     * Keyed on a FLOOR plus two named anchors rather than on an exact total, because the exact
     * total is a figure nothing can hold still — this repository carries about 37 plan-payment
     * gateways and a lane adding one moves it. 95 invocations were measured on 2026-12-02 before
     * the eleven deletions and 84 after; a collapse toward zero means `assignPlan()` was renamed or
     * the trees moved, not that the codebase got safer.
     */
    #[Test]
    public function test_the_scan_really_read_the_assign_plan_call_sites(): void
    {
        $counts = $this->callsPerMethod();

        $this->assertGreaterThan(
            70,
            array_sum($counts),
            'PREMISE: the scan found almost no `->assignPlan(` calls, so both censuses above '
            . 'passed over an empty set.'
        );

        $this->assertArrayHasKey(
            'app/Http/Controllers/MolliePaymentController.php::planPayWithMollie()',
            $counts,
            'PREMISE: the door the owner verified by hand is no longer in the scanned population, '
            . 'so this census can no longer see the shape it exists for.'
        );

        $this->assertArrayHasKey(
            'app/Http/Middleware/SetLocate.php::handle()',
            $counts,
            'PREMISE: `packages/` and the middleware tree are no longer reached. SetLocate is the '
            . 'one multi-call caller that is not a routed controller action, so losing it would '
            . 'narrow this census to exactly what ReactivationFunnelTest::ASSIGN_PLAN_DOORS '
            . 'already covers and the blind spot would be silent.'
        );
    }

    /**
     * AND THE STRING `assignPlan` HAS EXACTLY TWO CODE SPELLINGS, so the scan above cannot be
     * short by the one nobody thought of.
     *
     * CLAUDE.md §3: *"when a census hunts for something dangerous, enumerate the SAFE set
     * instead"* — a list of dangerous spellings is always short by one. So rather than trusting
     * that `->assignPlan(` is the only way to call it, every `T_STRING` token spelled `assignPlan`
     * in `app/`, `packages/`, `routes/`, `database/` and `config/` is classified by its preceding
     * significant token: `T_OBJECT_OPERATOR`/`T_NULLSAFE_OBJECT_OPERATOR` is an invocation,
     * `T_FUNCTION` is the one declaration, and **anything else at all** is reported. A
     * `call_user_func`, a `$method = 'assignPlan'`, a static call or a shape nobody has thought of
     * is caught by DEFAULT rather than by having been listed.
     *
     * Measured 2026-12-02: 95 invocations, 1 declaration, 0 unclassified. The local variable
     * `$assignPlan` (which holds the return value at most sites) is a `T_VARIABLE` and the log
     * messages naming `assignPlan` are `T_CONSTANT_ENCAPSED_STRING`, so neither can be mistaken
     * for a call — which is also why counting the raw string reports far more than there are.
     */
    #[Test]
    public function test_a_call_to_assign_plan_has_no_other_code_spelling(): void
    {
        $root = $this->repositoryRoot();
        $unclassified = [];
        $invocations = 0;
        $declarations = 0;

        foreach (['app', 'packages', 'routes', 'database', 'config'] as $tree) {
            if (! is_dir($root . '/' . $tree)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $tree, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $raw = (string) file_get_contents($file->getPathname());

                if (! str_contains($raw, 'assignPlan')) {
                    continue;
                }

                $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');
                $tokens = token_get_all($raw);

                foreach ($tokens as $index => $token) {
                    if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'assignPlan') {
                        continue;
                    }

                    $previous = null;

                    for ($back = $index - 1; $back >= 0; $back--) {
                        $candidate = $tokens[$back];

                        if (is_array($candidate) && in_array(
                            $candidate[0],
                            [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT],
                            true
                        )) {
                            continue;
                        }

                        $previous = $candidate;
                        break;
                    }

                    if (is_array($previous) && in_array(
                        $previous[0],
                        [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR],
                        true
                    )) {
                        $invocations++;

                        continue;
                    }

                    if (is_array($previous) && $previous[0] === T_FUNCTION) {
                        $declarations++;

                        continue;
                    }

                    $unclassified[] = $relative . ':' . $token[2] . ' preceded by '
                        . (is_array($previous) ? token_name($previous[0]) : var_export($previous, true));
                }
            }
        }

        $this->assertSame(
            [],
            $unclassified,
            "A CODE OCCURRENCE OF `assignPlan` IS NEITHER `->assignPlan(` NOR THE DECLARATION.\n"
            . "The two censuses in this file resolve calls by the `->assignPlan(` spelling, so any\n"
            . "other way of reaching the method is invisible to them -- including a second call on\n"
            . "a path that already granted a period, which is the defect they exist for.\n"
            . 'Found: ' . json_encode($unclassified)
        );

        $this->assertSame(
            1,
            $declarations,
            'PREMISE: `User::assignPlan()` is not declared exactly once, so "the ONE writer" that '
            . 'ReactivationFunnelTest and RenewalAnchor both rest on is no longer true.'
        );

        $this->assertGreaterThan(
            70,
            $invocations,
            'PREMISE: almost no invocations were classified, so the safe-set check above was '
            . 'satisfied by an empty population.'
        );
    }
}
