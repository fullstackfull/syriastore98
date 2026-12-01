<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\User;
use App\Support\Saas\SubscriptionLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\PlanPaymentTestCase;

/**
 * A PAID PLAN WHOSE `duration` IS A LEGACY WORD GRANTS NO EXPIRY, AND THE NEXT LOGIN TAKES IT AWAY.
 * =================================================================================================
 *
 * `GAP-441`. Measured 2026-12-01 while building `P01-D2`'s missing plan-side verification.
 *
 * THE CHAIN, each link measured rather than reasoned:
 *
 *   1. `User::assignPlan()` branches on exactly three duration words — `Month`, `Year`,
 *      `Unlimited` — **with no default arm**. Any other word falls through all three,
 *      `plan_expire_date` keeps whatever it held, and the method answers `is_success => true`.
 *      Pinned structurally by `Tests\Unit\Saas\PlanDurationEntitlementVocabularyTest`.
 *   2. The three auth sites (`Auth\AuthenticatedSessionController::store()`,
 *      `Auth\RegisteredUserController::store()` at two sites, and `Http\Middleware\SetLocate`)
 *      guard on `$plan->duration != 'Unlimited'` and then ask
 *      `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()`.
 *   3. That predicate is TRUE for an empty expiry, deliberately and with its own docblock:
 *      *"`new \DateTime('')` is NOW, so those sites' `$days <= 0` was true for such a row and they
 *      downgraded it to plan 1. That is a broken row rather than a lapse, and whether the login
 *      should repair it is a separate question."*
 *
 * A LEGACY DURATION SATISFIES BOTH CONDITIONS AT ONCE. It is not `Unlimited`, so the caller's guard
 * lets it through; and it has no expiry, because step 1 never wrote one. **So the merchant pays, the
 * purchase succeeds, a `plan_orders` row is written, `plan_id` is set — and the very next login puts
 * them back on plan 1.** Money in, entitlement out.
 *
 * WHAT IS NEW HERE, BECAUSE MOST OF THIS GROUND IS ALREADY COVERED AND IT MATTERS NOT TO
 * OVERCLAIM. The `plans.duration` free-text problem has a long record: `GAP-192` closed the READ
 * side (`SaasRevenueFigures` has a named `Duration not recognised` bucket rather than counting such
 * a plan at its whole monthly price) and owner decision `H1` closed the WRITE side
 * (`PlanController::durationRulesForCreate()` / `::durationRulesForUpdate()` enforce the three
 * words). `SAAS-002`'s own gap bullet records the downgrade-on-empty-expiry behaviour as
 * *"deliberately preserved and unexamined"*, adding *"repairing such a row is a separate question"*.
 *
 * **THE ENTITLEMENT SIDE IS IN NONE OF THAT, AND IT REVERSES ONE OF THOSE SENTENCES.** No document
 * ties `assignPlan()` to the duration vocabulary, and `SAAS-002`'s wording treats the empty-expiry
 * row as a historical accident to be repaired. It is not: **`assignPlan()` MANUFACTURES one, today,
 * on a legitimate paid purchase of a legacy-duration plan.** That is the finding.
 *
 * AND LEGACY ROWS ARE A DECIDED, PRESERVED FACT — which is what stops this being hypothetical.
 * `H1`'s second clause is *do not silently rewrite historical values*, so
 * `durationRulesForUpdate()` deliberately re-admits a row's OWN legacy word and
 * `PlanController::legacyDurationOf()` exists for exactly that population. This repository's
 * artefacts carry such rows: `PlatformRevenueFiguresTest` fixtures `Yearly`,
 * `verify-saas-subscription-buckets-on-mysql.php` seeds `Yearly` as *"not one of the three —
 * unreadable"*, `verify-dashboard-rankings-on-mysql.php` seeds `Lifetime`, and
 * `ThemeAnalyticVisitPredicateTest` uses lowercase `month` — which fails too, since the comparison
 * is `==` against `'Month'` and PHP string comparison is case-SENSITIVE.
 *
 * **NOTHING IS FIXED HERE, AND THE REASON IS NOT EFFORT.** Every remedy is a business rule on a
 * money path: treat an unknown word as monthly (inventing a billing period), refuse the activation
 * (a merchant's payment succeeding and their plan not starting), or repair the row at login (which
 * `SubscriptionLifecycle` names as a separate question and declines). `J111`.
 *
 * **THESE CASES PIN WHAT IS, NOT WHAT SHOULD BE. INVERT THEM ON A RULING; DO NOT DELETE THEM.**
 */
class LegacyPlanDurationLosesTheEntitlementTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    /**
     * Words this repository has really stored or fixtured outside the approved three, with where.
     * Not a guess at what a database might hold.
     */
    public static function legacyDurations(): array
    {
        return [
            'Yearly — PlatformRevenueFiguresTest and verify-saas-subscription-buckets-on-mysql' => ['Yearly'],
            'Lifetime — verify-dashboard-rankings-on-mysql' => ['Lifetime'],
            'month (lowercase) — ThemeAnalyticVisitPredicateTest' => ['month'],
            'Monthly — PlanPaymentTestCase::makePlan\'s own default' => ['Monthly'],
        ];
    }

    private function planWithDuration(string $duration): Plan
    {
        $plan = $this->makePlan('499');

        /*
         * Written through the model rather than the query builder on purpose: `Plan` is one of the
         * cached models, and a raw write would leave an Eloquent read — `assignPlan()`'s own
         * `Plan::find($planID)` included — serving the pre-write row, which under
         * CACHE_STORE=array would last for the rest of the test. CLAUDE.md records three measured
         * false readings of exactly that shape.
         */
        $plan->duration = $duration;
        $plan->save();

        $this->assertSame(
            $duration,
            (string) Plan::find($plan->id)->duration,
            'premise: the duration must really be stored, through the path assignPlan() reads.'
        );

        return $plan;
    }

    /**
     * A merchant on the free plan with no expiry — set AT CREATION, not by a raw update afterwards.
     *
     * A draft did `DB::table('users')->update([...])` and then `$merchant->fresh()`, which is the
     * raw-write-then-Eloquent-read hazard CLAUDE.md records three measured false readings of:
     * `User` is one of the cached models, `fresh()` goes through Eloquent, and under
     * `CACHE_STORE=array` a stale answer would last the rest of the test. It did not bite — the
     * assertions below all read the table raw — but `assignPlan()` operates on the MODEL, so a
     * stale `plan_expire_date` in memory is exactly the value under examination. Found by
     * hand-reviewing this file against shape 3 of this repository's own review checklist.
     */
    private function merchantOnTheFreePlan(): User
    {
        return $this->makeMerchant(['plan_id' => 1, 'plan_expire_date' => null]);
    }

    /**
     * THE PREMISE, AND WITHOUT IT EVERY CASE BELOW IS CONSISTENT WITH A METHOD THAT NEVER WRITES AN
     * EXPIRY FOR ANYBODY.
     *
     * The two recurring approved words must produce a real future expiry, and `Unlimited` must
     * produce NULL — which it does deliberately, and which is why the caller's
     * `duration != 'Unlimited'` guard exists.
     */
    #[Test]
    public function test_premise_the_approved_durations_do_write_an_expiry(): void
    {
        foreach (['Month' => true, 'Year' => true, 'Unlimited' => false] as $duration => $expectsDate) {
            $merchant = $this->merchantOnTheFreePlan();
            $plan = $this->planWithDuration($duration);

            $merchant->assignPlan($plan->id);

            $expiry = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');

            if ($expectsDate) {
                $this->assertNotNull(
                    $expiry,
                    $duration . ': an approved recurring duration wrote no expiry, so this file '
                    . 'cannot distinguish the legacy-duration defect from a broken assignPlan().'
                );

                $this->assertTrue(
                    strtotime((string) $expiry) > time(),
                    $duration . ': the expiry written is not in the future.'
                );
            } else {
                $this->assertNull(
                    $expiry,
                    'Unlimited is expected to write NULL deliberately. If it now writes a date, '
                    . 'the callers\' `duration != \'Unlimited\'` guard may no longer be needed and '
                    . 'GAP-441 should be re-read.'
                );
            }
        }
    }

    /**
     * MEASURED: THE PURCHASE SUCCEEDS AND NO EXPIRY IS WRITTEN.
     *
     * This is also where the no-default-arm property is asserted, because `is_success => true` with
     * the column untouched IS that property, measured rather than parsed. A draft asserted it by
     * scanning the method for `else {` and failed against correct source — the `Unlimited` branch
     * has a nested `else` for its free-trial case — which is the proxy-versus-property mistake this
     * repository records elsewhere.
     *
     */
    #[Test]
    #[DataProvider('legacyDurations')]
    public function test_MEASURED_assign_plan_reports_success_and_writes_no_expiry_for_a_legacy_duration(
        string $duration
    ): void {
        $merchant = $this->merchantOnTheFreePlan();
        $plan = $this->planWithDuration($duration);

        $result = $merchant->assignPlan($plan->id);

        $this->assertTrue(
            (bool) ($result['is_success'] ?? false),
            $duration . ': assignPlan() now REFUSES an unrecognised duration. That would be one of '
            . 'the three remedies GAP-441 lists and it is the owner\'s to choose (`J111`) — if it '
            . 'has been chosen, invert this case to assert the refusal and say so in GAP-441 '
            . 'rather than deleting it. Check what the merchant\'s payment does in that case: a '
            . 'settled plan_orders row with no entitlement is a different defect.'
        );

        $this->assertNull(
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $duration . ': assignPlan() now writes an expiry for a duration outside '
            . 'Plan::$arrDuration. That is the fix GAP-441 asks for — invert this case, and check '
            . 'PlanDurationEntitlementVocabularyTest, which should also have reddened if a branch '
            . 'was added.'
        );

        $this->assertSame(
            $plan->id,
            (int) $merchant->fresh()->plan_id,
            $duration . ': premise — the plan must have been assigned, or the row below is not the '
            . 'row a paying merchant holds.'
        );
    }

    /**
     * MEASURED: AND THE LOGIN PATH THEN TAKES THE PLAN AWAY.
     *
     * Asserted through the predicate the three auth sites really call, plus their own guard,
     * because that pair IS the condition — asserting the predicate alone would be true of
     * `Unlimited` too, which the guard correctly excludes. Driving the three HTTP doors is not what
     * makes this decisive: the predicate and the guard are what they consult, and
     * `SubscriptionLifecycleTest` already owns the door-by-door coverage.
     *
     */
    #[Test]
    #[DataProvider('legacyDurations')]
    public function test_MEASURED_the_login_predicate_then_downgrades_the_paying_merchant(
        string $duration
    ): void {
        $merchant = $this->merchantOnTheFreePlan();
        $plan = $this->planWithDuration($duration);

        $merchant->assignPlan($plan->id);
        $merchant = $merchant->fresh();

        $this->assertNotSame(
            'Unlimited',
            (string) $plan->duration,
            'premise: the caller\'s own guard excludes Unlimited, so a legacy word must not be it.'
        );

        $this->assertTrue(
            SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade($merchant),
            $duration . ': the login predicate no longer calls for a downgrade on this row. If '
            . 'SubscriptionLifecycle has been taught to leave an empty expiry alone — which is the '
            . 'third remedy GAP-441 lists, and the one its own docblock calls "a separate '
            . 'question" — invert this case and record the ruling. Do not delete it: the pairing of '
            . '"no expiry written" with "login downgrades" is the whole defect, and either half '
            . 'alone is harmless.'
        );

        /*
         * AND THE CONTROL, in the same case rather than a separate one, because the two readings
         * must come from the same fixture to mean anything: the SAME merchant on an approved
         * recurring plan is NOT downgraded. Without this, the assertion above is satisfied by a
         * predicate that answers true for everybody.
         */
        $approved = $this->planWithDuration('Month');
        $merchant->assignPlan($approved->id);

        $this->assertFalse(
            SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade($merchant->fresh()),
            'control: a merchant on an approved `Month` plan is being called for downgrade too, so '
            . 'the assertion above is not measuring the legacy duration at all.'
        );
    }
}
