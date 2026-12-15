<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\User;
use App\Support\Saas\GrantedPeriodLedger;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\PlanPaymentTestCase;

/**
 * ONE PURCHASE GRANTS ONE PERIOD — the regression owner ruling `J28` opened at the DOUBLE CALLERS.
 * =================================================================================================
 *
 * **THE DEFECT, AND WHY NO ATTACKER IS REQUIRED.** Ten methods call `User::assignPlan()` TWICE in
 * one basic block, on the same subject and the same plan, for ONE purchase — `assignPlan()`, then
 * `PlanOrder::create(...)`, then `assignPlan()` again. Before `J28` both calls wrote
 * `now() + 1 period`, so the second was a harmless no-op and the shape was invisible. After `J28`
 * the second call finds a SAME-PLAN assignment whose expiry is now in the future — the one the
 * first call just wrote — and anchors on it. **One legitimate activation granted two periods.**
 *
 * It is not a replay and it needs no hostile input: a merchant completing a first, ordinary
 * activation received the wrong amount of entitlement.
 *
 * **MEASURED, on two real HTTP doors, before the fix.** `TODAY` frozen at 2026-11-26, a monthly
 * plan, a merchant holding no plan at all: both doors stored `2027-01-26` where one period is
 * `2026-12-26`. Not inferred from the mechanism — driven.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `J28`'s OWN TESTS COULD NOT SEE IT, WHICH IS WHAT THIS FILE IS SHAPED AGAINST
 * -------------------------------------------------------------------------------------------------
 *
 * `RenewalAnchorPremiseTest::test_no_caller_writes_the_subjects_plan_id_before_assigning` asks
 * *"can a caller FORGE the same-plan test?"* — it looks for a `->plan_id =` write BEFORE the call.
 * A second call needs no such write: the first call does it, legitimately, as `assignPlan()`'s own
 * first statement. The review asked whether a caller could lie about the held plan and never asked
 * whether a caller could call twice. So that premise census and this file ask different questions,
 * and `AssignPlanCallSiteCensusTest` is the structural half of this one.
 *
 * **THE FIRST ACTIVATION IS THE SHARPEST CASE, and it is the one that reads as impossible.** The
 * subject need not already hold the plan: the FIRST call is what makes the same-plan test true.
 *
 *   - before call 1: `plan_id` is null (or another plan) → anchor is `now()` → expiry `now + 1M`,
 *     and `plan_id` is now this plan;
 *   - call 2: same plan, expiry `now + 1M` is in the future → anchor is that expiry → `now + 2M`.
 *
 * So the merchant with no subscription at all, buying one period, was given two.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO DOORS THIS DRIVES, AND WHY IT IS THESE TWO
 * -------------------------------------------------------------------------------------------------
 *
 * **`SSLCommerzPaymentController::planGetSSLCommerzStatus()`** is the only one of the ten whose
 * double call is not downstream of the `$user->plan = $plan->id` write — the stray assignment to a
 * column no migration creates, pinned repo-wide by
 * `PlanPaymentFailClosedTest::test_the_free_plan_shortcut_writes_a_users_column_that_no_migration_creates`.
 * So it is the door that needs no schema surgery to reach. Its activation is fail-closed
 * (`config/payments.php` defaults `sslcommerz` to false), and `enableProvider()` opens it in memory
 * exactly as the owner would with an env key — which is what that helper exists for, so that the
 * ACTIVATION path can be exercised at all rather than the refusal being asserted twice over.
 *
 * **`MolliePaymentController::planPayWithMollie()`** is the instance the owner verified by hand, so
 * it is driven too. It is one of the eight with no `config/payments.php` entry at all — nothing
 * fail-closes it — and its free branch dies at that stray `users.plan` write on a schema without
 * the column. `PlanPaymentFailClosedTest`'s pin already records that the production schema cannot
 * be inspected from here and may well have it, so this case adds the column for the duration of
 * the test and measures what such an install does. **That is the honest shape: the column's
 * presence is the reachability condition, and it is stated in the fixture rather than assumed in
 * either direction.**
 *
 * The other eight share one mechanism and are covered structurally by
 * `AssignPlanCallSiteCensusTest`, which is the right instrument for them: driving eight gateway
 * doors would be eight fixtures of provider plumbing asserting one fact, and CLAUDE.md's own rule
 * is that the funnel is the evidence.
 *
 * -------------------------------------------------------------------------------------------------
 * `Carbon` AND `CarbonImmutable` KEEP SEPARATE `setTestNow` STORES
 * -------------------------------------------------------------------------------------------------
 *
 * Measured, and the mistake was made and caught once already on 2026-12-02: Laravel's `travelTo()`
 * sets only `Carbon`'s, so a `CarbonImmutable::now()` assertion silently compares against the wall
 * clock and passes under behaviour it claims to exclude. `assignPlan()` reads `Carbon::now()`.
 * Both are set here and both are cleared in a `finally`.
 */
final class OnePurchaseGrantsOnePeriodTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-26 12:00:00';

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::TODAY);
    }

    private function freezeClock(): void
    {
        CarbonImmutable::setTestNow($this->now());
        Carbon::setTestNow($this->now());
    }

    private function thawClock(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
    }

    /** A plan whose `duration` is one of the three `assignPlan()` actually recognises. */
    private function monthlyPlan(array $attributes = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Plan ' . $this->uniqueFixtureRef(),
            'price' => 0,
            'duration' => 'Month',
            'themes' => '[]',
            'max_stores' => '5',
            'max_products' => '50',
            'max_users' => '5',
            'storage_limit' => '100',
            'enable_domain' => 'off',
            'enable_subdomain' => 'off',
            'enable_chatgpt' => 'off',
            'pwa_store' => 'off',
            'trial' => 0,
            'trial_days' => 0,
        ], $attributes));
    }

    private function storedExpiry(User $merchant): ?string
    {
        return User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date;
    }

    /** One period from today, and two — spelled the way `assignPlan()` spells them. */
    private function onePeriod(): string
    {
        return $this->now()->addMonths(1)->isoFormat('YYYY-MM-DD');
    }

    private function twoPeriods(): string
    {
        return $this->now()->addMonths(2)->isoFormat('YYYY-MM-DD');
    }

    /**
     * THE LIVE REGRESSION, THROUGH THE DOOR THAT NEEDS NO SCHEMA SURGERY. One activation, one
     * month — not two.
     *
     * The merchant holds NO plan, so nothing here is a renewal and `J28` has nothing to preserve:
     * the correct answer under the ruling and under the behaviour that preceded it is the SAME
     * date, which is what makes this case a clean statement of the double grant on its own.
     *
     * THE SUCCESS MESSAGE AND THE ORDER'S STATUS ARE ASSERTED TOO, and that is not decoration.
     * Both of this handler's `assignPlan()` calls sit inside a `try` whose `catch` answers
     * *"Transaction has been failed."* with a 302 — the same status as the success path — so a
     * refusal anywhere leaves the expiry untouched and `null !== two months` would read as a PASS.
     * CLAUDE.md's rule is to key a refusal assertion on the REASON; the same rule applied to a
     * POSITIVE case means keying it on the landed outcome, not on the status code.
     */
    #[Test]
    public function test_one_activation_through_the_sslcommerz_door_grants_exactly_one_period(): void
    {
        $this->freezeClock();

        try {
            $this->seedSuperAdminCurrency();
            $this->enableProvider('sslcommerz');

            $plan = $this->monthlyPlan();
            $merchant = $this->makeMerchant(['plan_id' => null, 'plan_expire_date' => null]);

            $this->assertNull($merchant->plan_id, 'premise: this is a FIRST activation, not a renewal');

            $reference = 'TRAN-' . $this->uniqueFixtureRef();
            $order = $this->pendingPlanOrder($merchant, $plan, $reference);

            $this->actingAs($merchant)->get(
                route('plan.get.sslcommerz.status', ['plan_id' => $plan->id])
                . '?success=1&tran_id=' . $reference
            );

            $this->assertSame(
                'succeeded',
                PlanOrder::withoutGlobalScopes()->find($order->id)->payment_status,
                'premise: the purchase did not complete -- the handler refused or raised inside its '
                . 'own try/catch -- so the date below would measure an early exit rather than the '
                . 'grant. Without this a refused request reads as a pass.'
            );

            $this->assertSame(
                $this->onePeriod(),
                $this->storedExpiry($merchant),
                'ONE purchase granted more than ONE period. This handler calls assignPlan() twice '
                . 'in one try block, and since J28 the second call anchors on the expiry the first '
                . 'one just wrote, so a first legitimate activation hands the merchant two months.'
            );

            $this->assertNotSame(
                $this->twoPeriods(),
                $this->storedExpiry($merchant),
                'and the expiry is NOT two periods out, which is the double-grant answer measured '
                . 'before the fix (2027-01-26 against a correct 2026-12-26)'
            );
        } finally {
            $this->thawClock();
        }
    }

    /**
     * THE OWNER'S OWN INSTANCE, driven: `MolliePaymentController::planPayWithMollie()`'s
     * `if ($price <= 0)` branch, on an install whose `users` table HAS the `plan` column.
     *
     * THE COLUMN IS THE REACHABILITY CONDITION AND IT IS IN THE FIXTURE RATHER THAN IN A CLAIM.
     * `$authuser->plan = $plan->id; $authuser->save();` stands three lines above the first
     * `assignPlan()` and writes a column no migration under `database/` or `packages/` creates, so
     * on this schema the branch raises *"no such column: plan"* before any entitlement is granted —
     * which is why the eight ungated free-branch doors are not reachable in the suite as it ships.
     * `PlanPaymentFailClosedTest::test_the_free_plan_shortcut_writes_a_users_column_that_no_migration_creates`
     * owns that fact, names the fifteen sites, and records that a customised production copy may
     * have the column and that resolving it is an owner decision. This case therefore does not
     * guess: it builds the install where the branch runs and measures it.
     *
     * NOTHING HERE PROPOSES THE COLUMN. `Schema::table()` lives inside this test and `RefreshDatabase`
     * discards it; no migration is added, and the stray assignment is left exactly as it is.
     */
    #[Test]
    public function test_one_activation_through_the_mollie_door_grants_exactly_one_period(): void
    {
        $this->freezeClock();

        try {
            /* The install the eight free-branch doors are live on. See this method's docblock. */
            Schema::table('users', fn ($table) => $table->string('plan')->nullable());

            $this->seedSuperAdminCurrency();

            $plan = $this->monthlyPlan();
            $merchant = $this->makeMerchant(['plan_id' => null, 'plan_expire_date' => null]);

            $this->actingAs($merchant)->post(route('plan.pay.with.mollie'), [
                'plan_id' => Crypt::encrypt($plan->id),
            ]);

            $this->assertSame(
                1,
                PlanOrder::withoutGlobalScopes()->where('user_id', $merchant->id)->count(),
                'premise: the purchase did not complete, so the date below measures an early exit'
            );

            $this->assertSame(
                $this->onePeriod(),
                $this->storedExpiry($merchant),
                'the owner-verified instance: planPayWithMollie() grants assignPlan() twice for one '
                . 'free activation, so since J28 the merchant receives two months for one purchase'
            );

            $this->assertNotSame(
                $this->twoPeriods(),
                $this->storedExpiry($merchant),
                'and NOT the measured-before-the-fix 2027-01-26'
            );
        } finally {
            $this->thawClock();
        }
    }

    /**
     * AND `J28` IS STILL APPLIED — ONCE. A same-plan renewal with 20 days left adds ONE month to
     * the EXISTING expiry, which is the ruling, and not two, which was the regression.
     *
     * This case is the reason the fix cannot be "stop preserving unused time": it asserts the
     * ruling's own answer from a real door, so a repair that reversed `J28` fails here. Owner
     * ruling `J28` is approved and is not being undone — only its DOUBLE application is.
     */
    #[Test]
    public function test_a_same_plan_renewal_through_the_sslcommerz_door_adds_exactly_one_period(): void
    {
        $this->freezeClock();

        try {
            $this->seedSuperAdminCurrency();
            $this->enableProvider('sslcommerz');

            $plan = $this->monthlyPlan();
            $held = $this->now()->addDays(20)->isoFormat('YYYY-MM-DD');
            $merchant = $this->makeMerchant([
                'plan_id' => $plan->id,
                'plan_expire_date' => $held,
            ]);

            $this->assertSame($held, $this->storedExpiry($merchant), 'premise: the unused days are there');

            $reference = 'TRAN-' . $this->uniqueFixtureRef();
            $order = $this->pendingPlanOrder($merchant, $plan, $reference);

            $this->actingAs($merchant)->get(
                route('plan.get.sslcommerz.status', ['plan_id' => $plan->id])
                . '?success=1&tran_id=' . $reference
            );

            $this->assertSame(
                'succeeded',
                PlanOrder::withoutGlobalScopes()->find($order->id)->payment_status,
                'premise: the renewal did not complete, so the date below measures an early exit'
            );

            $this->assertSame(
                CarbonImmutable::parse($held)->addMonths(1)->isoFormat('YYYY-MM-DD'),
                $this->storedExpiry($merchant),
                'J28 must be applied EXACTLY ONCE: one month on top of the existing paid expiry'
            );

            $this->assertNotSame(
                CarbonImmutable::parse($held)->addMonths(2)->isoFormat('YYYY-MM-DD'),
                $this->storedExpiry($merchant),
                'and NOT twice, which is what the second assignPlan() call in this handler did'
            );

            $this->assertNotSame(
                $this->onePeriod(),
                $this->storedExpiry($merchant),
                'and the unused days are still preserved -- the repair must not reverse J28, which '
                . 'is owner-approved. Recomputing from now() discards the 20 days again.'
            );
        } finally {
            $this->thawClock();
        }
    }

    /**
     * HALF 2, AT THE ANCHOR: the single-point defence, asked of the engine directly.
     *
     * The call-site deletions fix the ten sites the census found. This asks the question the next
     * double-caller will ask, and it is the half that protects a site a census misses: having
     * granted a period for a (subject, plan) pair in this scope, does `assignPlan()` refuse to
     * accumulate onto the expiry IT wrote?
     *
     * TWO CALLS, NO HTTP, so the case is about the engine rather than about one gateway. The first
     * call is a legitimate renewal and must preserve the held days; the second is the double grant
     * and must fall back to `now()`, minting nothing.
     */
    #[Test]
    public function test_a_second_grant_in_one_scope_does_not_accumulate_onto_the_first(): void
    {
        $this->freezeClock();

        try {
            $plan = $this->monthlyPlan(['price' => 100]);
            $held = $this->now()->addDays(20)->isoFormat('YYYY-MM-DD');
            $merchant = $this->makeMerchant([
                'plan_id' => $plan->id,
                'plan_expire_date' => $held,
            ]);

            $merchant->assignPlan($plan->id);

            $this->assertSame(
                CarbonImmutable::parse($held)->addMonths(1)->isoFormat('YYYY-MM-DD'),
                $this->storedExpiry($merchant),
                'premise: the first grant is a J28 renewal and preserves the unused days'
            );

            $merchant->assignPlan($plan->id);

            $this->assertSame(
                $this->onePeriod(),
                $this->storedExpiry($merchant),
                'a SECOND grant in the same scope accumulated onto the expiry the first one wrote. '
                . 'RenewalAnchor must refuse to preserve an expiry this scope itself produced, so '
                . 'the second call falls back to now() and no entitlement is minted. Measured '
                . 'before the fix: 2027-02-16 against a correct 2026-12-26.'
            );
        } finally {
            $this->thawClock();
        }
    }

    /**
     * AND THE GUARD IS NARROW: a renewal whose held expiry this scope did NOT write still
     * accumulates. Without this case the fix could be "never accumulate twice in a process", which
     * would silently reverse `J28` for a worker handling two of a merchant's renewals.
     *
     * The second call is handed an expiry the ledger has no record of — one an external writer
     * moved — so `J28` applies in full and the period is measured from it.
     */
    #[Test]
    public function test_a_grant_onto_an_expiry_this_scope_did_not_write_still_accumulates(): void
    {
        $this->freezeClock();

        try {
            $plan = $this->monthlyPlan(['price' => 100]);
            $merchant = $this->makeMerchant([
                'plan_id' => $plan->id,
                'plan_expire_date' => $this->now()->addDays(20)->isoFormat('YYYY-MM-DD'),
            ]);

            $merchant->assignPlan($plan->id);

            /* Somebody else moves the expiry: the operator by hand, another process, a repair.
               Eloquent, not `DB::table()` -- a builder write leaves the Cachable read stale, which
               CLAUDE.md records as three measured false readings. */
            $elsewhere = $this->now()->addDays(40)->isoFormat('YYYY-MM-DD');
            $merchant->plan_expire_date = $elsewhere;
            $merchant->save();

            $merchant->assignPlan($plan->id);

            $this->assertSame(
                CarbonImmutable::parse($elsewhere)->addMonths(1)->isoFormat('YYYY-MM-DD'),
                $this->storedExpiry($merchant),
                'the guard refused an accumulation it was not meant to refuse. It keys on the '
                . 'expiry value this scope WROTE, so an expiry somebody else wrote is still '
                . 'preserved under J28 -- otherwise the fix reverses an owner-approved ruling.'
            );
        } finally {
            $this->thawClock();
        }
    }

    /**
     * THE PREMISE HALF 2 RESTS ON, asserted rather than assumed: the ledger is forgotten at the
     * boundaries where a new purchase really begins.
     *
     * WHY THIS MATTERS IN BOTH DIRECTIONS, and why it is not a `static`:
     *
     *   - a `static` array would survive between requests in Octane, between queued jobs, and
     *     between TESTS in one PHPUnit process — CLAUDE.md records three measured false readings
     *     from exactly that shape under `CACHE_STORE=array`. A merchant's genuine renewal next
     *     month would then be refused its accumulation, which is the same money defect inverted;
     *   - the cache is wrong for the same reason plus one more: it is shared across processes;
     *   - `$app->scoped()` is forgotten by `Illuminate\Queue\QueueServiceProvider`'s `resetScope`
     *     callback (`$app->forgetScopedInstances()`) between jobs, by Octane between requests, and
     *     by every test, which builds a fresh application.
     *
     * So this asserts the EFFECT, driven through the very call the queue worker makes, rather than
     * reading the container's protected `$scopedInstances`. A Feature test cannot show it by
     * posting twice: Laravel's HTTP kernel does not forget scoped instances between two requests of
     * one test method — only Octane and the worker do — so a two-request case would be theatre.
     */
    #[Test]
    public function test_the_granted_period_ledger_is_forgotten_at_a_scope_boundary(): void
    {
        $this->assertTrue(
            app()->bound(GrantedPeriodLedger::class),
            'nothing binds GrantedPeriodLedger, so RenewalAnchor\'s single-point defence resolves '
            . 'a throwaway instance and silently guards nothing.'
        );

        $this->assertSame(
            app(GrantedPeriodLedger::class),
            app(GrantedPeriodLedger::class),
            'premise: the binding is a singleton within the scope, or two resolutions in one '
            . 'request would each start with an empty ledger and the guard would never fire.'
        );

        app(GrantedPeriodLedger::class)->record(41, 7, '2026-12-16');

        $this->assertTrue(
            app(GrantedPeriodLedger::class)->wroteExpiry(41, 7, '2026-12-16'),
            'premise: the ledger does not remember a grant inside one scope, so the guard cannot '
            . 'fire at all'
        );

        /* The exact call `Illuminate\Queue\QueueServiceProvider`'s `resetScope` callback makes
           between jobs, and Octane's between requests. */
        app()->forgetScopedInstances();

        $this->assertFalse(
            app(GrantedPeriodLedger::class)->wroteExpiry(41, 7, '2026-12-16'),
            'the ledger SURVIVED a scope boundary, so it is not bound with `scoped()`. A '
            . 'long-running worker would carry it from job to job and refuse a merchant\'s genuine '
            . 'later renewal its preserved days -- the same money defect inverted.'
        );
    }

    /**
     * The `plan_orders` row `planGetSSLCommerzStatus()` looks up by `$request['tran_id']` and flips
     * to `succeeded`. Its absence is a `catch`ed null-property raise, not a visible refusal, which
     * is why the positive cases assert the flip rather than the response status.
     */
    private function pendingPlanOrder(User $merchant, Plan $plan, string $reference): PlanOrder
    {
        return PlanOrder::create([
            'order_id' => $reference,
            'plan_name' => $plan->name,
            'plan_id' => $plan->id,
            'price' => 0,
            'price_currency' => 'USD',
            'txn_id' => $reference,
            'payment_type' => 'SSLCommerz',
            'payment_status' => 'pending',
            'user_id' => $merchant->id,
        ]);
    }
}
