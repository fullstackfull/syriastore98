<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\User;
use App\Services\SaasRevenueFigures;
use App\Support\Saas\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * SAAS-002 — RENEWAL PRESERVES UNUSED PAID TIME (`J28`), AND SAAS-007's CLASSIFIER AGREES WITH THE
 * PREDICATE.
 * =================================================================================================
 *
 * TWO MEASUREMENTS. THE FIRST WAS AN OWNER QUESTION AND IS NOW AN OWNER RULING.
 *
 * -------------------------------------------------------------------------------------------------
 * 1. A SAME-PLAN RENEWAL ADDS THE NEW PERIOD TO THE EXISTING EXPIRY. `J28`, ruled 2026-12-02.
 * -------------------------------------------------------------------------------------------------
 *
 * THE RULING, VERBATIM: *"The owner has already approved preserving unused paid subscription time.
 * Implement renewal against the valid existing paid expiry when it remains in the future, rather
 * than discarding the remaining entitlement. Preserve the approved financial safeguards."*
 *
 * So `User::assignPlan()` now measures the new period from `App\Support\Saas\RenewalAnchor`, which
 * answers the stored `plan_expire_date` when — and only when — the plan being assigned is the one
 * the subject already holds and that expiry is readable and has not passed. Otherwise it answers
 * `now()`, exactly as before.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THESE CASES USED TO ASSERT, KEPT VERBATIM SO THE REVISION CANNOT BE READ AS A WEAKENED GATE
 * -------------------------------------------------------------------------------------------------
 *
 * Three of the cases below are REVISIONS of pins that recorded the opposite behaviour. They were
 * not wrong: they were an accurate measurement of what shipped, written so that a change would be
 * deliberate and visible. This is that change. The reasoning they carried is kept here word for
 * word, because a reader who finds a renamed test and an inverted expectation must be able to see
 * that the gate was turned round by a decision and not loosened by a convenience:
 *
 *   > *"1. RENEWAL RESETS THE EXPIRY FROM NOW. IT DOES NOT ADD TO WHAT IS LEFT.*
 *   >
 *   > *`User::assignPlan()` writes `plan_expire_date = Carbon::now()->addMonths(1)` (or
 *   > `addYears(1)`) unconditionally, with no reference to the value already stored. So a merchant
 *   > with 20 days left who renews early gets 1 month from TODAY and the 20 days are discarded —
 *   > they have paid for two months and received one month and ten days.*
 *   >
 *   > *THIS IS MEASURED AND IT IS NOT NEW: `Services\Payments\Reconciliation\ReconciliationOutcome`
 *   > already records it in prose — "`assignPlan()` SETS the plan and recomputes the expiry from
 *   > NOW -- it does not accumulate -- so 'apply the payment late' and 'give them what they paid
 *   > for' are not the same operation" — and `PlanPurchaseSettlement` repeats it. Both use it as a
 *   > reason to REFUSE a late settlement. Neither treats it as a renewal defect, and nothing
 *   > anywhere asserts it.*
 *   >
 *   > *WHY THIS FILE PINS IT RATHER THAN CHANGING IT. Whether renewal accumulates is a BUSINESS
 *   > RULE. `SAAS-002` lists "التجديد" (renewal) among the approved decisions and says nothing
 *   > about what a renewal does to unused time, and CLAUDE.md §2 reserves "material changes to
 *   > prices/payments/stock/business rules" to the owner. Making it accumulate would also change
 *   > what a gateway callback grants for a given payment, which is a money path.*
 *   >
 *   > *THE QUESTION FOR THE OWNER, in one line: when a merchant renews before their current period
 *   > ends, does the new period start TODAY (today's behaviour, discarding the unused days) or at
 *   > the END of the current period (accumulating)?*
 *   >
 *   > *So these cases record today's answer exactly, in both directions, so that whichever way the
 *   > owner decides, the change is deliberate and visible rather than a silent drift in a money
 *   > path."*
 *
 * The three renames are: `test_an_early_renewal_discards_the_unused_days` ->
 * `test_an_early_renewal_preserves_the_unused_days`,
 * `test_a_months_payment_extends_service_by_only_the_days_not_already_held` ->
 * `test_a_months_payment_extends_service_by_the_whole_period`, and
 * `test_an_early_renewal_of_a_yearly_plan_also_discards_the_remainder` ->
 * `test_an_early_renewal_of_a_yearly_plan_preserves_the_remainder`. Each one's old expectation is
 * now the REFUSED answer in the same case, asserted with `assertNotSame`, so neither direction is
 * untested.
 *
 * `test_a_renewal_after_the_period_ended_starts_from_today` is NOT revised. It was already correct
 * under both rules and is the control that says the ruling did not turn into "always accumulate".
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE RULING DOES NOT DECIDE, AND IS THEREFORE NOT IMPLEMENTED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Whether a merchant moving to a DIFFERENT plan keeps the remainder of the old one. Accumulating
 * there would hand them a period of the new plan they did not buy, and the instruction speaks of
 * *renewal*. So the conservative half ships: a different plan recomputes from `now()` exactly as
 * before, pinned by `test_a_change_to_a_different_plan_still_recomputes_from_today`, and the
 * question is escalated rather than invented.
 *
 * -------------------------------------------------------------------------------------------------
 * 2. THE REVENUE CLASSIFIER AND THE LIFECYCLE PREDICATE PLACE EVERY ROW ON THE SAME SIDE.
 * -------------------------------------------------------------------------------------------------
 *
 * `SubscriptionLifecycleTest` asserts the boundary against `SaasRevenueFigures`' SQL expression
 * reproduced in PHP. That is one step removed from the figure. The last case here closes the gap by
 * driving `SaasRevenueFigures::forPlatform()` itself over the same fixtures and requiring its
 * `lapsed` bucket to hold exactly the merchants `SubscriptionLifecycle::hasLapsed()` says have
 * lapsed — the equivalence that the three auth sites used to break.
 */
final class SubscriptionRenewalTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-26 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        config(['saas.grace_period_days' => null]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::TODAY);
    }

    private function makePlan(array $attributes = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Plan ' . $this->uniqueFixtureRef(),
            'price' => 100,
            'duration' => 'Month',
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 2,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ], $attributes));
    }

    private function subscriber(Plan $plan, ?string $expires, array $attributes = []): User
    {
        return $this->makeMerchant(array_merge([
            'plan_id' => $plan->id,
            'plan_expire_date' => $expires,
        ], $attributes))->fresh();
    }

    // ------------------------------------------------- renewal, revised by owner ruling `J28`

    /**
     * THE RULING. 20 days left, renew the SAME monthly plan, and the stored expiry is one month
     * after the OLD EXPIRY. The unused days are preserved rather than discarded.
     *
     * THIS CASE WAS `test_an_early_renewal_discards_the_unused_days` AND ASSERTED THE EXACT
     * OPPOSITE. Its docblock read, verbatim:
     *
     *   > *"THE MEASUREMENT. 20 days left, renew the same monthly plan, and the stored expiry is
     *   > one month from TODAY — not one month from the old expiry."*
     *
     * and its two assertions were this case's two assertions with the arguments exchanged: an
     * `assertSame` on `now()->addMonths(1)` carrying the message *"renewal resets the period from
     * today -- OWNER QUESTION, see this file's docblock"*, and an `assertNotSame` on
     * `parse($remaining)->addMonths(1)` carrying *"and it is NOT the accumulating answer"*. Both
     * were true of the code that shipped. Owner ruling `J28` (2026-12-02) changed the rule, so the
     * two expectations are SWAPPED rather than relaxed — the accumulating answer is now REQUIRED
     * and the recompute-from-now answer is now REFUSED. See this file's docblock for the ruling's
     * own words and for what it deliberately does not decide.
     *
     * `Carbon::setTestNow()` because `assignPlan()` reads `Carbon::now()` directly; the assertion
     * is against a date computed the same way rather than a literal, so the case does not go stale
     * on 1 December. `CarbonImmutable::setTestNow()` is a SEPARATE store — measured 2026-12-02,
     * setting one leaves the other reading the wall clock — which is why both are set here and why
     * `assignPlan()` takes its `now` from `Carbon`, the class it already used.
     */
    #[Test]
    public function test_an_early_renewal_preserves_the_unused_days(): void
    {
        CarbonImmutable::setTestNow($this->now());
        \Carbon\Carbon::setTestNow($this->now());

        try {
            $plan = $this->makePlan(['duration' => 'Month']);
            $remaining = $this->now()->addDays(20)->format('Y-m-d');
            $merchant = $this->subscriber($plan, $remaining);

            $this->assertSame($remaining, $merchant->plan_expire_date, 'premise: the days really are there');

            $merchant->assignPlan($plan->id);

            $after = User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date;

            $this->assertSame(
                CarbonImmutable::parse($remaining)->addMonths(1)->format('Y-m-d'),
                $after,
                'J28: a same-plan renewal must measure the new period from the existing paid '
                . 'expiry, so the unused days survive it'
            );
            $this->assertNotSame(
                $this->now()->addMonths(1)->format('Y-m-d'),
                $after,
                'and it is NOT the recompute-from-now answer, which discarded 20 paid days'
            );
        } finally {
            CarbonImmutable::setTestNow();
            \Carbon\Carbon::setTestNow();
        }
    }

    /**
     * THE SAME FACT AS A QUANTITY: what one month's payment actually bought.
     *
     * THIS CASE WAS `test_a_months_payment_extends_service_by_only_the_days_not_already_held`, and
     * its docblock read, verbatim:
     *
     *   > *"The merchant had 20 days left and paid for a month. Service was extended from the old
     *   > expiry to the new one — ten days — so twenty of the thirty they paid for were already
     *   > theirs and are gone. Stated as a subtraction rather than as a date so that the size of
     *   > the loss is the assertion, which is the part an owner needs to decide on."*
     *
     * It asserted `20 === $wholePeriod - $extension`. The subtraction is kept because it is the
     * right shape for this question — the SIZE of what a payment buys is the thing a merchant and
     * an owner care about — and under `J28` the required value is ZERO: no day the merchant already
     * held is consumed by the payment. Asserting `0` rather than deleting the case means a partial
     * regression (some days still swallowed) fails here with the number it lost.
     *
     * A MONTH IS NOT A FIXED NUMBER OF DAYS, AND THE FIRST FORM OF THIS REVISION GOT THAT WRONG.
     * It compared the extension against a month measured from TODAY and read `-1 is identical to 0`
     * against correct code: with `TODAY` in November, `now() -> now()+1 month` is 30 days while the
     * granted period `2026-12-16 -> 2027-01-16` is 31. The quantity `J28` is about is the days of
     * ALREADY-HELD service the payment swallows, so the whole period is measured from the same
     * anchor the grant is — the old expiry — and the calendar length cancels out of the
     * subtraction instead of leaking into it.
     *
     * AND THE SIZE OF WHAT THE RULING FIXED IS ASSERTED TOO, from the same fixture: under the old
     * rule the merchant lost the 20 days between today and their old expiry. Keeping that number
     * live means the case still states the cost the owner was shown when they ruled, rather than
     * only the post-ruling answer.
     */
    #[Test]
    public function test_a_months_payment_extends_service_by_the_whole_period(): void
    {
        CarbonImmutable::setTestNow($this->now());
        \Carbon\Carbon::setTestNow($this->now());

        try {
            $plan = $this->makePlan(['duration' => 'Month']);
            $oldExpiry = $this->now()->addDays(20)->startOfDay();
            $merchant = $this->subscriber($plan, $oldExpiry->format('Y-m-d'));

            $merchant->assignPlan($plan->id);

            $newExpiry = CarbonImmutable::parse(
                User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date
            )->startOfDay();

            // (int) casts: Carbon 3's diffInDays() returns a float, and these expiry dates are all
            // startOfDay()-aligned so every diff is a whole number of days. The domain here is whole
            // days of service, so the comparison is integer — not a weakening: a wrong-period grant
            // still produces a different whole number and still trips the assertion below.
            $wholePeriod = (int) $oldExpiry->diffInDays($oldExpiry->addMonths(1));
            $extension = (int) $oldExpiry->diffInDays($newExpiry);

            $this->assertSame(
                0,
                $wholePeriod - $extension,
                'a month was paid for and only ' . $extension . ' days of new service were granted; '
                . 'the other ' . ($wholePeriod - $extension) . ' were days the merchant already '
                . 'held, which J28 forbids'
            );
            $this->assertGreaterThan(0, $extension, 'premise: the renewal did extend the period');

            $this->assertSame(
                20,
                (int) $this->now()->startOfDay()->diffInDays($oldExpiry),
                'premise: the fixture is the 20-days-left case the owner ruled on, so the 0 above '
                . 'is a statement about 20 real days of paid service and not about an empty window'
            );
        } finally {
            CarbonImmutable::setTestNow();
            \Carbon\Carbon::setTestNow();
        }
    }

    /**
     * A renewal AFTER the period ended behaves the same way, which is the uncontroversial case.
     *
     * NOT REVISED, AND THAT IS THE POINT. This case was correct before `J28` and is correct after
     * it: an expiry that has passed is not "unused paid time", so there is nothing to preserve and
     * the period runs from today. It is the control that says the ruling did not become "always
     * accumulate" — which would have handed a lapsed merchant their lapsed days back.
     */
    #[Test]
    public function test_a_renewal_after_the_period_ended_starts_from_today(): void
    {
        CarbonImmutable::setTestNow($this->now());
        \Carbon\Carbon::setTestNow($this->now());

        try {
            $plan = $this->makePlan(['duration' => 'Month']);
            $merchant = $this->subscriber($plan, $this->now()->subDays(5)->format('Y-m-d'));

            $this->assertTrue(
                SubscriptionLifecycle::hasLapsed($merchant, $this->now()),
                'premise: this subscription really had lapsed'
            );

            $merchant->assignPlan($plan->id);

            $this->assertSame(
                $this->now()->addMonths(1)->format('Y-m-d'),
                User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date
            );
        } finally {
            CarbonImmutable::setTestNow();
            \Carbon\Carbon::setTestNow();
        }
    }

    /**
     * A yearly plan is the same rule with a different period, and is where the preserved time is
     * largest.
     *
     * THIS CASE WAS `test_an_early_renewal_of_a_yearly_plan_also_discards_the_remainder` and
     * asserted `now()->addYears(1)` with the message *"five months of paid service were
     * discarded"*. Under `J28` the five months are not discarded, so the expectation is the old
     * expiry plus a year, and the old answer is now the refused one.
     */
    #[Test]
    public function test_an_early_renewal_of_a_yearly_plan_preserves_the_remainder(): void
    {
        CarbonImmutable::setTestNow($this->now());
        \Carbon\Carbon::setTestNow($this->now());

        try {
            $plan = $this->makePlan(['duration' => 'Year', 'price' => 1200]);
            $remaining = $this->now()->addMonths(5)->format('Y-m-d');
            $merchant = $this->subscriber($plan, $remaining);

            $merchant->assignPlan($plan->id);

            $after = User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date;

            $this->assertSame(
                CarbonImmutable::parse($remaining)->addYears(1)->format('Y-m-d'),
                $after,
                'five months of paid service must survive a yearly renewal'
            );
            $this->assertNotSame(
                $this->now()->addYears(1)->format('Y-m-d'),
                $after,
                'and it is NOT the recompute-from-now answer, which discarded five paid months'
            );
        } finally {
            CarbonImmutable::setTestNow();
            \Carbon\Carbon::setTestNow();
        }
    }

    // ------------------------------------------- the conservative half, and the owner's question

    /**
     * A CHANGE TO A DIFFERENT PLAN STILL RECOMPUTES FROM TODAY — THE HALF `J28` DOES NOT DECIDE.
     * =============================================================================================
     *
     * The ruling is about *renewal*: "the valid existing paid expiry" is the expiry of the plan
     * being renewed. Carrying it onto a DIFFERENT plan is a different question, because the
     * remainder was bought at the old plan's price and the period it would extend is the new plan's.
     * On an upgrade that hands the merchant time at the cheaper rate; on a downgrade it would stop
     * an operator shortening a subscription at all.
     *
     * So this case pins the conservative behaviour — unchanged from before `J28` — and the question
     * goes to the owner rather than being invented here. If the answer is "carry it over", this is
     * the case that must be revised, in the same shape as the three above.
     */
    #[Test]
    public function test_a_change_to_a_different_plan_still_recomputes_from_today(): void
    {
        CarbonImmutable::setTestNow($this->now());
        \Carbon\Carbon::setTestNow($this->now());

        try {
            $held = $this->makePlan(['duration' => 'Month']);
            $bought = $this->makePlan(['duration' => 'Month', 'price' => 500]);
            $remaining = $this->now()->addDays(20)->format('Y-m-d');
            $merchant = $this->subscriber($held, $remaining);

            $this->assertNotSame($held->id, $bought->id, 'premise: two distinct plans');

            $merchant->assignPlan($bought->id);

            $after = User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date;

            $this->assertSame(
                $this->now()->addMonths(1)->format('Y-m-d'),
                $after,
                'moving to a DIFFERENT plan must not carry the old plan\'s remainder onto the new '
                . 'plan\'s period: that is entitlement the merchant did not buy, and it is an OWNER '
                . 'question rather than an engineering one'
            );
            $this->assertNotSame(
                CarbonImmutable::parse($remaining)->addMonths(1)->format('Y-m-d'),
                $after,
                'and it is NOT the accumulating answer'
            );
        } finally {
            CarbonImmutable::setTestNow();
            \Carbon\Carbon::setTestNow();
        }
    }

    // -------------------------------------------------------------- the explicit anchor, `GAP-1193`

    /**
     * AN EXPLICIT ANCHOR MEASURES THE PERIOD FROM THAT MOMENT — `GAP-1193`'s mechanism.
     * =============================================================================================
     *
     * `GAP-1193`'s remediation column asks for exactly one thing: *"giving `User::assignPlan()` an
     * optional anchor, so the ONE writer can be told which moment to measure from"*. The replay
     * guard needs it to repair a stranded activation with the period the payment actually bought
     * rather than a fresh one, and it must do that WITHOUT writing the column itself —
     * `ReactivationFunnelTest::test_the_subscription_expiry_column_is_written_only_inside_assign_plan`
     * refused the previous attempt by name.
     *
     * Driven here on the model rather than through a gateway so that the parameter's own contract
     * is measured; `PlanActivationReplayGuardTest::test_a_repair_inside_the_paid_period_grants_only_the_period_that_was_paid_for`
     * drives it over the real routes.
     */
    #[Test]
    public function test_an_explicit_anchor_measures_the_period_from_that_moment(): void
    {
        CarbonImmutable::setTestNow($this->now());
        \Carbon\Carbon::setTestNow($this->now());

        try {
            $plan = $this->makePlan(['duration' => 'Month']);
            $merchant = $this->subscriber($plan, null);

            $purchasedAt = $this->now()->subDays(20);

            $merchant->assignPlan($plan->id, \Carbon\Carbon::instance($purchasedAt->toDateTime()));

            $this->assertSame(
                $purchasedAt->addMonths(1)->format('Y-m-d'),
                User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date,
                'an explicit anchor must be the moment the period is measured from'
            );
        } finally {
            CarbonImmutable::setTestNow();
            \Carbon\Carbon::setTestNow();
        }
    }

    /**
     * AN EXPLICIT ANCHOR CAN NEVER GRANT MORE THAN `now()` WOULD. The safeguard property, asserted
     * as an inequality rather than as a date.
     *
     * The anchor exists so a REPLAY is bounded by what the payment bought. If a caller could hand
     * `assignPlan()` a FUTURE moment, the parameter would be a way to mint entitlement — the
     * opposite of the defect it was added to close. A past anchor yields an expiry at or before the
     * recompute-from-now answer, and that is the direction this case nails down.
     */
    #[Test]
    public function test_an_anchor_in_the_past_never_grants_more_than_today_would(): void
    {
        CarbonImmutable::setTestNow($this->now());
        \Carbon\Carbon::setTestNow($this->now());

        try {
            $plan = $this->makePlan(['duration' => 'Month']);
            $merchant = $this->subscriber($plan, null);

            $merchant->assignPlan($plan->id, \Carbon\Carbon::instance($this->now()->subDays(20)->toDateTime()));
            $anchored = User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date;

            $this->assertLessThan(
                $this->now()->addMonths(1)->format('Y-m-d'),
                $anchored,
                'an anchor in the past must bound the grant below what recompute-from-now gives'
            );
        } finally {
            CarbonImmutable::setTestNow();
            \Carbon\Carbon::setTestNow();
        }
    }

    /**
     * A LEGACY POSITIONAL SECOND ARGUMENT IS NOT AN ANCHOR — THE TRAP THIS PARAMETER WALKED INTO.
     * =============================================================================================
     *
     * **TWELVE CALL SITES ALREADY PASS A SECOND ARGUMENT TO `assignPlan()`, AND PHP IGNORES IT.**
     * Measured 2026-12-02 over `app/` and `packages/`: `BankTransferController` and
     * `PlanRequestController` pass a plan `duration`; `Mercado`, `Skrill`, `Paytm`, `Flutterwave`,
     * `NMIPay`, `Easebuzz`, `Razorpay` and `Xendit` pass `$request->payment_frequency`;
     * `PaymentWall` passes `$request->paymentwall_payment_frequency`; and `SSLCommerz` passes FOUR
     * arguments (`$request->duration, $request->user_module, $request->counter`). A user-defined
     * PHP function accepts extra arguments silently, so all twelve have always been no-ops.
     *
     * **SO A PLAIN `?CarbonImmutable $anchor` IN THE SECOND SLOT WOULD HAVE TAKEN REQUEST INPUT AS
     * THE MOMENT A PAID PERIOD IS MEASURED FROM.** Nine of the twelve pass a value straight off the
     * request, which CLAUDE.md §1 names as a defect class in its own right. A typed parameter would
     * have fataled those paths instead; an untyped one would have accepted `'2030-01-01'` from a
     * query string and minted four years of entitlement.
     *
     * The parameter is therefore honoured ONLY for a real `CarbonInterface` instance, which HTTP
     * input can never be. This case drives every legacy shape that is actually passed today, plus
     * the attacker-shaped date string, and requires all of them to leave the period measured from
     * `now()`.
     */
    #[Test]
    public function test_a_legacy_positional_second_argument_cannot_become_the_anchor(): void
    {
        CarbonImmutable::setTestNow($this->now());
        \Carbon\Carbon::setTestNow($this->now());

        try {
            $plan = $this->makePlan(['duration' => 'Month']);

            $shapes = [
                'a plan duration, as BankTransferController passes'   => 'Month',
                'a payment_frequency, as nine gateway returns pass'   => 'monthly',
                'an empty request key'                               => null,
                'an attacker-supplied future date string'            => '2099-01-01',
                'an attacker-supplied past date string'              => '1970-01-01',
                'an array, which a request key can also be'          => ['2099-01-01'],
                'an integer timestamp'                               => 4070908800,
            ];

            foreach ($shapes as $label => $value) {
                $merchant = $this->subscriber($plan, null);

                $merchant->assignPlan($plan->id, $value);

                $this->assertSame(
                    $this->now()->addMonths(1)->format('Y-m-d'),
                    User::withoutGlobalScopes()->find($merchant->id)->plan_expire_date,
                    $label . ' was read as the anchor. Only a CarbonInterface instance may be, '
                    . 'because twelve live call sites already pass something else in that slot and '
                    . 'nine of them take it from the request.'
                );
            }
        } finally {
            CarbonImmutable::setTestNow();
            \Carbon\Carbon::setTestNow();
        }
    }

    // ------------------------------------------------- the classifier and the predicate agree

    /**
     * SAAS-007 MEETS SAAS-002. The figure's `lapsed` bucket and the lifecycle predicate must hold
     * the same merchants, including on the boundary day itself — which is the exact disagreement
     * that cost a merchant a paid day at login.
     *
     * Five subscriptions either side of the boundary, driven through the real figure.
     *
     * THIS CASE DRIVES THE CONFIGURATION WITH NO GRACE PERIOD, because `setUp()` nulls it — which
     * was the shipped value when this case was written and is no longer (`J27`, 14 days,
     * 2026-11-30). With none configured the product cannot separate a lapsed merchant who may
     * still sell from one who may not, so `lapsed` is the whole of the expired population and this
     * equivalence is exact. The SHIPPED configuration splits that population in two and is driven
     * by the case below; keeping both is deliberate, because the unconfigured path is still
     * reachable through `SAAS_GRACE_PERIOD_DAYS` and is where a typo lands.
     */
    #[Test]
    public function test_the_revenue_figures_lapsed_bucket_holds_exactly_the_lapsed_subscriptions(): void
    {
        $plan = $this->makePlan(['price' => 100, 'duration' => 'Month']);

        $expiries = [
            $this->now()->subDays(30)->format('Y-m-d'),
            $this->now()->subDays(1)->format('Y-m-d'),
            $this->now()->format('Y-m-d'),
            $this->now()->addDays(1)->format('Y-m-d'),
            $this->now()->addDays(30)->format('Y-m-d'),
        ];

        $expectedLapsed = 0;
        foreach ($expiries as $expiry) {
            $merchant = $this->subscriber($plan, $expiry);

            if (SubscriptionLifecycle::hasLapsed($merchant, $this->now())) {
                $expectedLapsed++;
            }
        }

        $this->assertSame(2, $expectedLapsed, 'premise: the fixture really straddles the boundary');

        $figures = SaasRevenueFigures::forPlatform($this->now());

        $buckets = [];
        foreach ($figures['buckets'] as $bucket) {
            $buckets[$bucket['key']] = $bucket['count'];
        }

        $this->assertSame(
            $expectedLapsed,
            $buckets['lapsed'] ?? -1,
            'SaasRevenueFigures and SubscriptionLifecycle must place every subscription on the same '
            . 'side of the boundary; three auth sites used to disagree with both of them'
        );
        $this->assertSame(
            300.0,
            $figures['recurring']['mrr']['raw'],
            'and the three live ones -- including the one expiring today -- are the MRR'
        );
    }

    /**
     * AND UNDER THE SHIPPED GRACE PERIOD, WHICH NOTHING MEASURED UNTIL NOW.
     *
     * The case above sets the grace period to null in `setUp()`, so it measured the equivalence in
     * the one configuration where the figure has a single expired row. `J27` made the shipped value
     * 14 days, and `LapsedSubscriptionSellingGuard` now treats the two halves of that population
     * OPPOSITELY — inside grace sells, past it cannot — so the figure splits them and the
     * equivalence has to be restated per state rather than against one bucket.
     *
     * FIVE ROWS, ONE ON EACH SIDE OF BOTH BOUNDARIES: past grace, the last day of grace, inside
     * grace, the expiry day itself (still live), and live. Every expectation is read back off
     * `SubscriptionLifecycle::stateFor()` rather than typed out, so this asserts the AGREEMENT and
     * cannot drift into asserting one side's arithmetic twice.
     */
    #[Test]
    public function test_the_figures_and_the_lifecycle_agree_under_the_shipped_grace_period(): void
    {
        /* The value a deployment that sets nothing would get, taken from the file rather than
           named here -- the pattern SubscriptionLifecycleTest established for exactly this. */
        config(['saas.grace_period_days' => (require base_path('config/saas.php'))['grace_period_days']]);

        $shipped = SubscriptionLifecycle::graceDays();

        $this->assertNotNull($shipped,
            'PREMISE: the container is not serving the shipped grace period, so this case measures '
            . 'nothing a deployment would do. Check for a test-environment override.');

        $plan = $this->makePlan(['price' => 100, 'duration' => 'Month']);

        $expiries = [
            $this->now()->subDays($shipped + 1)->format('Y-m-d'),
            $this->now()->subDays($shipped)->format('Y-m-d'),
            $this->now()->subDays(1)->format('Y-m-d'),
            $this->now()->format('Y-m-d'),
            $this->now()->addDays(1)->format('Y-m-d'),
        ];

        $expected = [
            SubscriptionLifecycle::PAST_GRACE => 0,
            SubscriptionLifecycle::IN_GRACE => 0,
            SubscriptionLifecycle::ACTIVE => 0,
        ];

        foreach ($expiries as $expiry) {
            $merchant = $this->subscriber($plan, $expiry);
            $state = SubscriptionLifecycle::stateFor($merchant, $plan, $this->now());

            $this->assertArrayHasKey($state, $expected,
                'the fixture produced the unexpected lifecycle state ' . $state
                . ', so the mapping below does not cover it');

            $expected[$state]++;
        }

        $this->assertSame(
            [
                SubscriptionLifecycle::PAST_GRACE => 1,
                SubscriptionLifecycle::IN_GRACE => 2,
                SubscriptionLifecycle::ACTIVE => 2,
            ],
            $expected,
            'premise: the five fixtures straddle BOTH boundaries'
        );

        $buckets = [];
        foreach (SaasRevenueFigures::forPlatform($this->now())['buckets'] as $bucket) {
            $buckets[$bucket['key']] = $bucket['count'];
        }

        $this->assertSame(
            $expected[SubscriptionLifecycle::IN_GRACE],
            $buckets['in_grace'] ?? -1,
            'the figures and the selling guard disagree about which lapsed merchants may still '
            . 'sell. One of them is wrong on the boundary day, which is the shape of the '
            . 'disagreement that cost a merchant a paid day at login.'
        );

        $this->assertSame(
            $expected[SubscriptionLifecycle::PAST_GRACE],
            $buckets['lapsed'] ?? -1,
            'the `lapsed` row no longer holds exactly the merchants the platform has stopped'
        );

        $this->assertSame(
            $expected[SubscriptionLifecycle::ACTIVE],
            $buckets['monthly'] ?? -1,
            'and the live ones must be unaffected by the split: a subscription expiring TODAY is '
            . 'live today, on both sides'
        );
    }
}
