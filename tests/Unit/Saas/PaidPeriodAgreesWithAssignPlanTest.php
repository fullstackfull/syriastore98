<?php

namespace Tests\Unit\Saas;

use App\Models\Plan;
use App\Models\User;
use App\Support\Saas\PaidPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * THE TWO EXPRESSIONS THAT SAY HOW LONG A PLAN LASTS MUST AGREE — `GAP-1180`.
 * =================================================================================================
 *
 * `App\Support\Saas\PaidPeriod::endsAt()` is a SECOND COPY of `User::assignPlan()`'s date
 * arithmetic, written because the replay guard has to ask what a payment bought *measured from when
 * it was made*, and `assignPlan()` can only answer *measured from now*. This codebase's own record
 * is unambiguous about what happens next if nothing checks the copy: eleven `app/` docblocks carried
 * one stale model-caching figure, and `CLAUDE.md` §4's per-phase requirement counts drifted by 22
 * before anything asserted them. **A duplicated figure is only safe if something checks it.**
 *
 * SO THE CHECK IS AN EXECUTION, NOT A READING. Each case drives the real `User::assignPlan()`
 * against a real `plans` row, reads the column it writes, and requires `endsAt()` to produce the
 * same text from the same anchor. Reading `User.php` and asserting on the reading is the habit this
 * project keeps getting caught by.
 *
 * WHAT A FAILURE HERE MEANS. Not that this test is stale — that the two have diverged on a money
 * path, and the replay guard's cap is now computing a period `assignPlan()` does not grant.
 * `J28`'s renewal policy, when it is implemented, WILL change `assignPlan()`'s arithmetic; this is
 * the test that will say so instead of letting the guard disagree silently.
 *
 * THE THREE KINDS ARE ASSERTED IN BOTH DIRECTIONS, because the two that are NOT dated are the ones
 * a careless caller would misread. `OPEN_ENDED` and `UNDETERMINED` are opposite facts —
 * `assignPlan()` writes NULL for the first and LEAVES THE COLUMN ALONE for the second — and the
 * guard must treat neither as "the period has ended".
 */
final class PaidPeriodAgreesWithAssignPlanTest extends TestCase
{
    use RefreshDatabase;

    private const ANCHOR = '2026-05-17 09:41:00';

    private function makePlan(array $attributes = []): Plan
    {
        return Plan::create(array_merge([
            'name'             => 'Plan ' . uniqid(),
            'price'            => '499',
            'duration'         => 'Month',
            'themes'           => '[]',
            'max_stores'       => '5',
            'max_products'     => '50',
            'max_users'        => '5',
            'storage_limit'    => '100',
            'enable_domain'    => 'off',
            'enable_subdomain' => 'off',
            'enable_chatgpt'   => 'off',
            'pwa_store'        => 'off',
        ], $attributes));
    }

    private function merchant(): User
    {
        return User::factory()->create([
            'type' => 'admin',
            'created_by' => 1,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);
    }

    /**
     * `assignPlan()` anchored at a frozen now, and `endsAt()` anchored at the same instant, write
     * the same date — for every duration that grants one.
     *
     * @return array<string, array{array<string,mixed>}>
     */
    public static function datedPlans(): array
    {
        return [
            'a monthly plan' => [['duration' => 'Month']],
            'a yearly plan'  => [['duration' => 'Year']],
            'a free unlimited plan with trial days' => [
                ['duration' => 'Unlimited', 'price' => '0', 'trial_days' => 14],
            ],
        ];
    }

    /** @dataProvider datedPlans */
    public function test_endsAt_writes_what_assignPlan_writes(array $attributes): void
    {
        $anchor = CarbonImmutable::parse(self::ANCHOR);
        $this->travelTo($anchor);

        $plan = $this->makePlan($attributes);
        $user = $this->merchant();

        $this->assertSame(
            PaidPeriod::DATED,
            PaidPeriod::kindOf($plan),
            'premise broken: this plan shape is not the dated kind, so the comparison below would '
            . 'be between two nulls'
        );

        $assigned = $user->assignPlan($plan->id);
        $this->assertNotEmpty($assigned['is_success'] ?? null, 'premise broken: assignPlan did not take');

        $written = DB::table('users')->where('id', $user->id)->value('plan_expire_date');

        $this->assertNotNull($written, 'premise broken: assignPlan wrote no expiry for a dated plan');

        $this->assertSame(
            $written,
            PaidPeriod::endsAt($plan, $anchor),
            'PaidPeriod::endsAt() and User::assignPlan() disagree about how long this plan lasts. '
            . 'The replay guard caps a repaired entitlement with endsAt(), so a divergence here is '
            . 'a divergence on a money path.'
        );
    }

    /**
     * AN `Unlimited` PLAN THAT IS NOT A FREE TRIAL GRANTS NO EXPIRY, and `endsAt()` must answer
     * null rather than a date — otherwise the guard would cap an entitlement that has no end.
     */
    public function test_an_unlimited_plan_is_open_ended_and_assignPlan_writes_no_expiry(): void
    {
        $anchor = CarbonImmutable::parse(self::ANCHOR);
        $this->travelTo($anchor);

        $plan = $this->makePlan(['duration' => 'Unlimited', 'price' => '499', 'trial_days' => null]);
        $user = $this->merchant();

        $this->assertSame(PaidPeriod::OPEN_ENDED, PaidPeriod::kindOf($plan));
        $this->assertNull(PaidPeriod::endsAt($plan, $anchor));

        $user->assignPlan($plan->id);

        $this->assertNull(
            DB::table('users')->where('id', $user->id)->value('plan_expire_date'),
            'assignPlan() wrote an expiry for an unlimited plan, so OPEN_ENDED is the wrong reading'
        );
    }

    /**
     * A DURATION `assignPlan()` DOES NOT RECOGNISE LEAVES THE COLUMN AS IT STANDS, which is a
     * third answer and not a spelling of either of the others.
     *
     * `'Monthly'` is the value the shared security fixture writes and
     * `tests/Feature/Saas/LegacyPlanDurationLosesTheEntitlementTest` exists because such a row
     * loses the entitlement. The premise here is asserted by DRIVING it: a pre-existing expiry is
     * written first, and it must still be there afterwards.
     */
    public function test_an_unrecognised_duration_is_undetermined_and_assignPlan_leaves_the_column(): void
    {
        $anchor = CarbonImmutable::parse(self::ANCHOR);
        $this->travelTo($anchor);

        $plan = $this->makePlan(['duration' => 'Monthly']);
        $user = $this->merchant();

        $this->assertSame(PaidPeriod::UNDETERMINED, PaidPeriod::kindOf($plan));
        $this->assertNull(PaidPeriod::endsAt($plan, $anchor));

        $user->plan_expire_date = '2030-01-01';
        $user->save();

        $user->assignPlan($plan->id);

        $this->assertSame(
            '2030-01-01',
            DB::table('users')->where('id', $user->id)->value('plan_expire_date'),
            'assignPlan() changed the expiry for an unrecognised duration, so UNDETERMINED no '
            . 'longer describes what it does'
        );
    }

    /**
     * A ROW WITH NO USABLE TIMESTAMP IS NOT "BOUGHT NOW". `anchorFrom()` answers null rather than
     * falling back to the clock, because the clock is the direction that grants a period.
     *
     * `'0000-00-00 00:00:00'` is in here because it is MySQL's zero-date sentinel and production is
     * MySQL: `CarbonImmutable::parse()` turns it into a date in 2 BC rather than failing, which is
     * the shape `SubscriptionLifecycle::startOfDay()` was already written to reject.
     */
    public function test_an_unusable_recorded_timestamp_yields_no_anchor(): void
    {
        foreach ([null, '', 'not-a-date', '1999-99-99', '0000-00-00 00:00:00'] as $value) {
            $this->assertNull(
                PaidPeriod::anchorFrom($value),
                var_export($value, true) . ' was accepted as the moment a payment was recorded'
            );
        }

        $this->assertNotNull(
            PaidPeriod::anchorFrom('2026-05-17 09:41:00'),
            'a real timestamp was rejected, so every replay repair would decline to be capped and '
            . 'this test would be asserting a dead branch'
        );
    }
}
