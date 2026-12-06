<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\User;
use App\Support\Saas\PaidThroughEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * SAAS-002 (c) — A BLANK `users.plan_expire_date` COST A PAYING MERCHANT THEIR WHOLE SUBSCRIPTION.
 * ================================================================================================
 *
 * THE DEFECT, AND IT WAS A RECORDED OPEN CLAUSE RATHER THAN AN UNKNOWN. `SAAS-002`'s traceability
 * row said *"one behaviour is deliberately preserved and unexamined — a recurring plan with an
 * **empty** `plan_expire_date` still downgrades at login, because `new \DateTime('')` is now;
 * repairing such a row is a separate question"*. That is this file, and the cost of leaving it open
 * is not a flag: `assignPlan(1)` nulls the expiry, cuts `active_module` to plan 1's, and
 * deactivates every storefront and staff seat past plan 1's allowance. A merchant who had paid for
 * a year lost all of it at their next login, because of a column — and afterwards the row no longer
 * held the date that would have explained it.
 *
 * THE DECISION, under the Phase 06 lane's delegated authority over subscription behaviour: a blank
 * expiry is RECONSTRUCTED from the account's own settled `plan_orders` row, and the entitlement
 * decision stays exactly where it was. `PaidThroughEvidence` states a fact — which period the
 * payment bought — and `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()` still
 * decides, on the same boundary, applying it to that date exactly as to a stored one.
 *
 * AND THE EVIDENCE IS NOT PERSISTED, WHICH A CENSUS DECIDED RATHER THAN A PREFERENCE. The first
 * version of this slice wrote the reconstructed date into `users.plan_expire_date` and
 * `ReactivationFunnelTest::test_the_subscription_expiry_column_is_written_only_inside_assign_plan`
 * refused it: the four writers of that column are all inside `User::assignPlan()` because
 * `SAAS-005` holds only while every path that can restore or extend a subscription goes through
 * that one method. The census was not given an exception — the persistence was dropped, because
 * NOT BEING DOWNGRADED was the whole of what the merchant needed, and a pure derivation delivers
 * it with no new writer, no second restoration path and nothing to bound.
 * `test_the_evidence_class_writes_nothing_at_all` pins the half that matters locally, and the
 * residual is stated rather than hidden: the column stays blank, so every other reader of it still
 * says "no expiry recorded". That is a display question and this slice is about the money one.
 *
 * WHY THIS IS NOT "KEEP THE PLAN WHEN IN DOUBT". Six refusals are driven below, each measured
 * rather than argued: no payment, an unsettled payment, a payment for a DIFFERENT plan, ANOTHER
 * ACCOUNT's payment, a plan whose duration grants no dated period, and a payment row with no usable
 * timestamp. Every one of them downgrades exactly as before. **AND THE RECONSTRUCTED DATE MAY BE IN
 * THE PAST, IN WHICH CASE THE MERCHANT IS STILL DOWNGRADED** — the repair cannot grant time nobody
 * bought, which is the case a "repair" could so easily have got wrong that it is driven twice, once
 * through the live login and once through the predicate.
 *
 * WHY THE ASSERTIONS ARE ON THE STORED ROW. Both login outcomes are a 302 to the same URL, as
 * `LoginExpiryBoundaryTest`'s docblock records: the control is `plan_id`, `plan_expire_date` and the
 * flash, never the status code.
 */
final class BlankExpiryIsReconstructedTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const PASSWORD = 'reconstructed-password-1';

    // ------------------------------------------------------------------ the preserved half

    /**
     * THE PREMISE OF EVERYTHING BELOW, AND THE BEHAVIOUR THAT IS DELIBERATELY UNCHANGED.
     *
     * A blank expiry with no settled payment behind it is not evidence of a period, so it is still
     * a downgrade. `LoginExpiryBoundaryTest::test_a_recurring_plan_with_no_expiry_recorded_still_
     * downgrades_at_login` drives the same case over HTTP and is why that test still passes.
     */
    #[Test]
    public function test_a_blank_expiry_with_no_payment_behind_it_still_downgrades(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $merchant = $this->subscriber($paid, null);

        $this->assertNull(PaidThroughEvidence::forAccount($merchant),
            'with no purchase row there is nothing to reconstruct from.');

        [, $after] = $this->logIn($merchant);

        $this->assertSame(1, (int) $after->plan_id);
        $this->assertSame('Your Plan is expired.', session('error'));
    }

    // ------------------------------------------------------------------ the repair

    #[Test]
    public function test_a_merchant_whose_expiry_column_is_blank_keeps_the_month_they_paid_for(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $merchant = $this->subscriber($paid, null);

        /* Paid ten days ago on a `Month` plan: twenty days of the period remain. */
        $this->settledPurchase($merchant, $paid, CarbonImmutable::now()->subDays(10));

        [, $after] = $this->logIn($merchant);

        $this->assertSame($paid->id, (int) $after->plan_id,
            'the merchant paid for this month and must still hold the plan after logging in. '
            . 'This is the defect: the blank column used to cost them the plan, its modules and '
            . 'every storefront past the free plan\'s allowance.');

        $this->assertSame(
            CarbonImmutable::now()->subDays(10)->addMonths(1)->isoFormat('YYYY-MM-DD'),
            PaidThroughEvidence::forAccount($after),
            'premise: the date consulted really is the one that payment bought.'
        );

        /* AND THE COLUMN IS STILL BLANK, WHICH IS THE DESIGN AND NOT AN OVERSIGHT. The evidence is
           derived on each decision and never persisted, because a writer of this column outside
           `User::assignPlan()` is a restoration path nothing guards -- the census that refused the
           first version of this slice is named in this file's docblock. Asserted so that a later
           change which starts persisting has to come back here and read that argument. */
        $this->assertNull($after->plan_expire_date,
            'nothing in this path writes the subscription expiry column.');

        $this->assertNotSame('Your Plan is expired.', session('error'));
    }

    /**
     * THE CASE A REPAIR GETS WRONG BY BEING GENEROUS. The payment is real and settled, and the
     * period it bought ended two months ago, so the outcome is a downgrade — reached through the
     * evidence rather than through a blank column, which is the whole difference.
     */
    #[Test]
    public function test_a_reconstructed_period_that_has_already_ended_still_downgrades(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $merchant = $this->subscriber($paid, null);

        $this->settledPurchase($merchant, $paid, CarbonImmutable::now()->subMonths(3));

        $derived = PaidThroughEvidence::forAccount($merchant);

        $this->assertSame(
            CarbonImmutable::now()->subMonths(3)->addMonths(1)->isoFormat('YYYY-MM-DD'),
            $derived,
            'premise: the date reconstructed really is the one that payment bought, in the past.'
        );

        [, $after] = $this->logIn($merchant);

        $this->assertSame(1, (int) $after->plan_id,
            'the repair must not grant time nobody bought.');
        $this->assertSame('Your Plan is expired.', session('error'));
    }

    // ------------------------------------------------------------------ the six refusals

    #[Test]
    public function test_an_unsettled_payment_is_not_evidence_of_a_period(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $merchant = $this->subscriber($paid, null);

        $this->settledPurchase($merchant, $paid, CarbonImmutable::now()->subDays(3), 'Pending');

        $this->assertNull(PaidThroughEvidence::forAccount($merchant),
            '`Pending` is not paid. `SubscriptionInvoices::isSettled()` is the single authority on '
            . 'which of this application\'s eight `payment_status` spellings mean settled, and this '
            . 'class must not carry a second copy of that list.');
    }

    #[Test]
    public function test_a_payment_for_a_different_plan_is_not_evidence_for_this_one(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $other = $this->paidMonthlyPlan();
        $merchant = $this->subscriber($paid, null);

        $this->settledPurchase($merchant, $other, CarbonImmutable::now()->subDays(3));

        $this->assertNull(PaidThroughEvidence::forAccount($merchant),
            'a purchase of another plan says nothing about the period of the one the row sits on.');
    }

    /**
     * TENANCY, AND IT IS THE ACCOUNT DIMENSION RATHER THAN THE STOREFRONT ONE. A subscription is
     * bought by a `users` row; the predicate is `plan_orders.user_id` taken from the `User` object,
     * never from request input and never from `plan_orders.store_id`, which is a nullable column
     * the WorkDo plan checkout does not always write.
     */
    #[Test]
    public function test_another_accounts_payment_cannot_reconstruct_this_accounts_expiry(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $merchant = $this->subscriber($paid, null);
        $stranger = $this->subscriber($paid, null);

        $this->settledPurchase($stranger, $paid, CarbonImmutable::now()->subDays(3));

        $this->assertNull(PaidThroughEvidence::forAccount($merchant),
            'another account paying for the same plan must not grant this one a period.');

        $this->assertNotNull(PaidThroughEvidence::forAccount($stranger),
            'PREMISE, and it is what makes the assertion above mean anything: the same fixture DOES '
            . 'reconstruct for the account that actually paid, so the null above is the predicate '
            . 'and not a broken fixture.');
    }

    /**
     * THE `GAP-1193` BOUNDARY, AND THIS SLICE STAYS OUTSIDE IT.
     *
     * `'Monthly'` is a real value in this schema and is none of the three `assignPlan()` recognises,
     * so `PaidPeriod::kindOf()` answers `UNDETERMINED` and `endsAt()` yields no date. The repair
     * therefore refuses — which is also why no unbounded re-grant is possible here: the finding
     * `GAP-1193` records exists precisely because such a plan writes no expiry and so stays
     * repairable at every login. This repair's precondition is the ABSENCE of the value it writes,
     * so a plan it can repair is repaired once and never again.
     */
    #[Test]
    public function test_a_plan_whose_duration_grants_no_dated_period_is_refused(): void
    {
        $this->freePlan();
        $legacy = $this->paidMonthlyPlan();
        $legacy->duration = 'Monthly';
        $legacy->save();
        (new Plan)->flushCache();

        $merchant = $this->subscriber($legacy, null);
        $this->settledPurchase($merchant, $legacy, CarbonImmutable::now()->subDays(3));

        $this->assertNull(PaidThroughEvidence::forAccount($merchant->fresh()),
            'an unrecognised duration grants no dated period, so there is no date to write.');
    }

    #[Test]
    public function test_a_purchase_with_no_usable_timestamp_is_refused(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $merchant = $this->subscriber($paid, null);

        $purchase = $this->settledPurchase($merchant, $paid, CarbonImmutable::now()->subDays(3));
        $purchase->timestamps = false;
        $purchase->created_at = null;
        $purchase->save();
        (new PlanOrder)->flushCache();

        $this->assertNull(PaidThroughEvidence::forAccount($merchant->fresh()),
            'a row with no recorded moment cannot anchor a period. `PaidPeriod::anchorFrom()` '
            . 'answers null rather than `now()` for exactly this reason: falling back to now would '
            . 'silently treat an imported row as bought this instant, which GRANTS a period.');
    }

    /**
     * A STORED VALUE THAT IS UNREADABLE IS NOT THE SAME FACT AS A BLANK ONE, and overwriting it
     * would destroy the evidence of whatever wrote it. `SubscriptionLifecycle::EXPIRY_UNREADABLE`
     * exists to keep the two apart.
     */
    #[Test]
    public function test_an_unreadable_but_present_expiry_is_left_exactly_as_it_stands(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $merchant = $this->subscriber($paid, '1999-99-99');

        $this->settledPurchase($merchant, $paid, CarbonImmutable::now()->subDays(3));

        $this->assertNull(PaidThroughEvidence::forAccount($merchant),
            'the evidence is consulted for an ABSENT value, never for a wrong one -- a stored '
            . '`1999-99-99` is something somebody wrote, and `EXPIRY_UNREADABLE` is the state that '
            . 'says so. Answering here would hide that writer.');

        $this->assertSame('1999-99-99', (string) $merchant->fresh()->plan_expire_date,
            'and nothing in this path touches the stored value.');
    }

    #[Test]
    public function test_only_a_merchant_row_is_repaired(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $paid->id;
        $merchant->plan_expire_date = null;
        $merchant->type = 'super admin';
        $merchant->save();
        (new User)->flushCache();

        $this->settledPurchase($merchant->fresh(), $paid, CarbonImmutable::now()->subDays(3));

        $this->assertNull(PaidThroughEvidence::forAccount($merchant->fresh()),
            'the platform operator holds no subscription -- `SubscriptionLifecycle` makes the same '
            . 'distinction with `NOT_A_MERCHANT`, and a tenant root must be a type-`admin` row.');
    }

    // ------------------------------------------------------------------ the ordinary path writes nothing

    #[Test]
    public function test_an_ordinary_login_performs_no_write_at_all(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();
        $future = CarbonImmutable::now()->addDays(12)->isoFormat('YYYY-MM-DD');
        $merchant = $this->subscriber($paid, $future);

        $this->settledPurchase($merchant, $paid, CarbonImmutable::now()->subDays(3));

        $this->assertNull(PaidThroughEvidence::forAccount($merchant),
            'a column that records a date is nobody\'s business here, even when a settled payment '
            . 'would have reconstructed a different one -- the stored value is the agreement.');

        [, $after] = $this->logIn($merchant);

        $this->assertSame($future, (string) $after->plan_expire_date,
            'and the repair must not re-date a live subscription from an older purchase.');
    }

    /**
     * BOUND 0, AND THE UNIT SUITE IS WHAT FOUND IT. An account with no persisted row has no
     * purchase history, and reading anyway would make the decider require a database it has never
     * required: `tests/Unit/Saas/SubscriptionLifecycleTest` drives that predicate over in-memory
     * `User` objects with no connection, and the first version of this class threw `no such table:
     * plans` there. The bound is a BOUND rather than a `try`/`catch` precisely so that a real
     * database failure is never reported as "no evidence".
     */
    #[Test]
    public function test_an_account_with_no_row_of_its_own_is_not_asked_about(): void
    {
        $this->freePlan();
        $paid = $this->paidMonthlyPlan();

        $unsaved = new User();
        $unsaved->forceFill(['type' => 'admin', 'plan_id' => $paid->id, 'plan_expire_date' => null]);

        $this->assertFalse($unsaved->exists, 'premise: the fixture really is an unsaved row.');

        $this->assertNull(PaidThroughEvidence::forAccount($unsaved),
            'an account with no row cannot have bought anything.');
    }

    // ------------------------------------------------------------------ one decision point, no writer

    /**
     * THE CLAIM THE CENSUS MADE THIS DESIGN KEEP, asserted locally so the reason survives with it.
     *
     * `ReactivationFunnelTest` asserts that `users.plan_expire_date` is written only inside
     * `User::assignPlan()`, over the whole of `app/`. This case asserts the narrower thing that
     * makes this slice compatible with it: the evidence class writes NOTHING — no assignment to the
     * column, no `save()`, no `update()`. Both are needed. The wide census would catch a write here
     * too, but it reports "a second place now writes the subscription expiry" about a file it does
     * not name in its own message, and a reader meeting that would not know which of the two rules
     * had been broken or why this file was ever pure.
     */
    #[Test]
    public function test_the_evidence_class_writes_nothing_at_all(): void
    {
        $source = $this->sourceWithoutComments(base_path('app/Support/Saas/PaidThroughEvidence.php'));

        $this->assertStringContainsString('forAccount', $source, 'premise: the class was read.');

        foreach (['plan_expire_date =', '->save(', '->update(', '->insert(', 'DB::'] as $write) {
            $this->assertStringNotContainsString($write, $source,
                'PaidThroughEvidence must stay pure. A write here is a path that can preserve a '
                . 'subscription outside `User::assignPlan()`, which is the funnel `SAAS-005` rests '
                . 'on -- see this file\'s docblock for the census that refused exactly that.');
        }
    }

    /**
     * THE INVISIBLE ONE, DRIVEN AS A PREMISE: that the DECISION really consults the evidence.
     *
     * Every behavioural case above goes through either the predicate or the live login, so a
     * predicate that stopped asking would redden them — but it would redden them as "the merchant
     * was downgraded", which reads like a policy change rather than a disconnected wire. This case
     * names the connection, so the next reader knows where to look.
     */
    #[Test]
    public function test_the_downgrade_decision_is_the_caller_of_the_evidence(): void
    {
        $source = $this->sourceWithoutComments(base_path('app/Support/Saas/SubscriptionLifecycle.php'));

        $this->assertStringContainsString('PaidThroughEvidence::forAccount($user)', $source,
            'the predicate the three auth sites call must consult the evidence, or a blank column '
            . 'is a lapse again and this whole file passes against a feature nothing reaches.');

        $decision = strpos($source, 'public static function recurringSubscriptionNeedsDowngrade(');
        $this->assertNotFalse($decision, 'premise: the predicate is spelled this way.');

        $consultation = strpos($source, 'PaidThroughEvidence::forAccount($user)');

        $this->assertGreaterThan($decision, $consultation,
            'the consultation must be INSIDE the predicate the auth sites call, not in some other '
            . 'method of this class that nothing on the login path asks.');
    }

    // ------------------------------------------------------------------ the roster

    #[Test]
    public function test_the_mutation_roster_for_this_repair_still_measures_something(): void
    {
        $script = base_path('tests/Support/bin/mutate-saas002c-blank-expiry.py');

        $this->assertFileExists($script);

        $output = [];
        $status = 0;
        exec('python3 ' . escapeshellarg($script) . ' --check 2>&1', $output, $status);
        $printed = implode("\n", $output);

        $this->assertSame(0, $status,
            "the blank-expiry roster no longer measures what it says it measures:\n" . $printed);

        $this->assertStringContainsString('roster=7', $printed,
            'the roster changed size: read it rather than editing this number.');
    }

    // ------------------------------------------------------------------ fixtures

    private function freePlan(): Plan
    {
        return Plan::create([
            'id' => 1,
            'name' => 'Free ' . $this->uniqueFixtureRef(),
            'price' => 0,
            'duration' => 'Unlimited',
            'max_stores' => 1,
            'max_products' => 5,
            'max_users' => 1,
            'storage_limit' => 10,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ]);
    }

    private function paidMonthlyPlan(): Plan
    {
        return Plan::create([
            'name' => 'Paid ' . $this->uniqueFixtureRef(),
            'price' => 1200,
            'duration' => 'Month',
            'max_stores' => 3,
            'max_products' => 100,
            'max_users' => 5,
            'storage_limit' => 500,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ]);
    }

    private function subscriber(Plan $plan, ?string $expiry): User
    {
        [$merchant] = $this->makeTenant();

        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = $expiry;
        $merchant->password = bcrypt(self::PASSWORD);
        $merchant->save();
        (new User)->flushCache();

        return $merchant->fresh();
    }

    /**
     * A recorded purchase, with its moment set explicitly.
     *
     * `timestamps = false` around the `created_at` write is how this repository keeps an explicit
     * past timestamp -- `save()` would otherwise overwrite it with now, and every case in this file
     * depends on the recorded moment being the one it asked for.
     */
    private function settledPurchase(
        User $merchant,
        Plan $plan,
        CarbonImmutable $when,
        string $status = 'Paid'
    ): PlanOrder {
        $order = PlanOrder::create([
            'order_id' => 'SS-TEST-' . $this->uniqueFixtureRef(),
            'plan_name' => (string) $plan->name,
            'plan_id' => $plan->id,
            'price' => $plan->price,
            'price_currency' => 'USD',
            'txn_id' => 'txn-' . $this->uniqueFixtureRef(),
            'payment_status' => $status,
            'payment_type' => 'Stripe',
            'user_id' => $merchant->getKey(),
        ]);

        $order->timestamps = false;
        $order->created_at = $when->format('Y-m-d H:i:s');
        $order->save();
        (new PlanOrder)->flushCache();

        return $order->fresh();
    }

    /** @return array{0: \Illuminate\Testing\TestResponse, 1: User} */
    private function logIn(User $merchant): array
    {
        $response = $this->post('/login', [
            'email' => $merchant->email,
            'password' => self::PASSWORD,
        ]);

        // withoutGlobalScopes: `User` carries no StoreScope today, but an assertion about what the
        // table holds must not depend on that staying true.
        return [$response, User::withoutGlobalScopes()->find($merchant->id)];
    }
}
