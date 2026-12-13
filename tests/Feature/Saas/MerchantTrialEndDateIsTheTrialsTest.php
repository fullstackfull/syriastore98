<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\User;
use App\Support\Saas\SubscriptionLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SAAS-001` / `SAAS-002` — A MERCHANT ON A FREE TRIAL IS TOLD WHEN THE TRIAL ENDS.
 * =================================================================================================
 *
 * `GET subscription` is the merchant's own billing screen: the lifecycle state, the end date, the
 * days remaining, the grace length, the quotas and the invoices. For a merchant inside a free trial
 * it printed the **Trial** badge and then, beside it, the end date and day count of the PLAN PERIOD.
 *
 * MEASURED 2026-12-13, by driving `plan-trial/{id}` on three plans and reading the raw row:
 *
 *      plan duration   trial_days   trial_expire_date   plan_expire_date
 *      Month           14           2026-12-27          2027-01-13
 *      Year            14           2026-12-27          2027-12-13
 *      Unlimited       14           2026-12-27          NULL
 *
 * `PlanController::planTrial()` writes `trial_expire_date` from `trial_days`, then `assignPlan()`
 * writes `plan_expire_date` from the plan's own `duration` — so the two dates are genuinely
 * different facts and the screen was showing the wrong one. A merchant on a fourteen-day trial of a
 * Year plan read *"Paid up to 2027-12-13 — 365 days left"*, and on an Unlimited plan read *"No end
 * date"*, with the Trial badge beside both.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TRIAL REALLY DOES END, WHICH IS WHY THE WRONG DATE IS A DEFECT AND NOT A HARMLESS LABEL
 * -------------------------------------------------------------------------------------------------
 *
 * A first reading of this was that nothing enforced `trial_expire_date` and the merchant therefore
 * held the plan for its full period. **Measured and REFUTED**, which is recorded because the wrong
 * conclusion would have made this a money finding instead of a surface one: four first-party sites
 * enforce it — `SetLocate::handle()`, which runs on the whole `web` group, plus the two registration
 * paths and `AuthenticatedSessionController::store()` — and each calls `assignPlan(1)` once the
 * trial date has passed, dropping the account to the free plan. So the trial ends on
 * `trial_expire_date` whatever `plan_expire_date` says.
 *
 * That is exactly what makes the old rendering wrong rather than merely imprecise: the screen was
 * naming the one date that does NOT govern, so a merchant planning around "365 days left" would be
 * downgraded on day fifteen.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS DELIBERATELY DOES NOT TOUCH
 * -------------------------------------------------------------------------------------------------
 *
 * Nothing about what the trial GRANTS. `plan_expire_date` is still written by `assignPlan()` from
 * the plan's duration and no entitlement, price or quota moves here — only the sentence the merchant
 * reads. The question of whether a trial should set `plan_expire_date` to the trial's own end is a
 * business rule and is not engineering's; the `D-30` precedent on this same requirement is that the
 * shipped allowance stays and the product states which basis it is on, which is what this does.
 *
 * And `PlanController::planTrial()`'s uncaught `Crypt::decrypt()` over the path segment is NOT fixed
 * here: it is named by owner escalation `J60`, which reserves the whole 53-file set and says in
 * terms that *"no lane may narrow your reservation on its own"*. It stays as the owner left it.
 */
final class MerchantTrialEndDateIsTheTrialsTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    private function plan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Trialable ' . $this->uniqueFixtureRef(),
            'price' => 20,
            'duration' => 'Year',
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 0,
            'storage_limit' => 10,
            'themes' => 'stylique',
            'trial' => 1,
            'trial_days' => 14,
        ], $overrides));
    }

    /**
     * A merchant inside a trial: the trial ends in 14 days, the plan period runs for a year.
     *
     * @return array{0: User, 1: Plan, 2: string, 3: string}
     */
    private function trialling(array $planOverrides = []): array
    {
        $plan = $this->plan($planOverrides);

        $trialEnds = now()->addDays(14)->format('Y-m-d');
        $planEnds = now()->addYear()->format('Y-m-d');

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->trial_plan = $plan->id;
        $merchant->trial_expire_date = $trialEnds;
        $merchant->plan_expire_date = $planEnds;
        $merchant->save();

        $this->grantPermission($merchant, 'Manage Plan');

        return [$merchant->fresh(), $plan, $trialEnds, $planEnds];
    }

    private function body(User $actor, string $language = 'en'): string
    {
        $actor->language = $language;
        $actor->save();
        (new User)->flushCache();

        $response = $this->actingAs(User::find($actor->id))->get(route('subscription.index'));

        $this->assertSame(200, $response->getStatusCode(),
            'the subscription screen did not render (HTTP ' . $response->getStatusCode() . '). '
            . 'This screen needs `Manage Plan` and its gate answers a REDIRECT, so anything that '
            . 'misses the permission silently measures /dashboard instead.');

        return (string) preg_replace('/\s+/u', ' ', (string) $response->getContent());
    }

    #[Test]
    public function test_premise_the_fixture_really_is_inside_a_trial(): void
    {
        [$merchant, $plan] = $this->trialling();

        $this->assertSame(SubscriptionLifecycle::TRIALLING,
            SubscriptionLifecycle::stateFor(User::find($merchant->id), $plan),
            'the fixture does not resolve as TRIALLING, so every assertion below is about some '
            . 'other state and passes for the wrong reason.');
    }

    #[Test]
    public function test_premise_the_two_dates_really_differ(): void
    {
        [, , $trialEnds, $planEnds] = $this->trialling();

        $this->assertNotSame($planEnds, $trialEnds,
            'the trial end and the plan period end are the same date in this fixture, so the '
            . 'screen cannot be shown to be naming the right one.');
    }

    #[Test]
    public function test_the_screen_names_the_trials_own_end_date_and_not_the_plan_periods(): void
    {
        [$merchant, , $trialEnds, $planEnds] = $this->trialling();

        $body = $this->body($merchant);

        $this->assertStringContainsString($trialEnds, $body,
            'the merchant is inside a free trial and the screen never states the date the trial '
            . 'ends. That is the date that governs: SetLocate drops the account to the free plan '
            . 'the day after it.');

        $this->assertStringNotContainsString($planEnds, $body,
            'the screen states the PLAN PERIOD end date to a merchant inside a trial, which is the '
            . 'one date that does not govern — the trial ends first and the account is downgraded. '
            . 'A merchant planning around it is planning around a year they do not have.');
    }

    #[Test]
    public function test_the_day_count_beside_the_date_counts_the_trial(): void
    {
        /*
         * THE DATE AND THE COUNT ARE TWO READINGS AND EITHER CAN BE THE PERIOD'S. A row that names
         * the trial's date and then counts the plan period beside it reads "2026-12-27 — 365 days
         * left", which is worse than the defect it replaced because it looks checked.
         *
         * THE EXPECTED FIGURE IS READ FROM THE AUTHORITY, not written here: `SubscriptionLifecycle`
         * is the only implementation of this count in the product (the shipped Flutter app asks it
         * too, after the two disagreed by a day), so a hard-coded 15 in this test would be the
         * seventh spelling the class exists to prevent.
         */
        [$merchant, , $trialEnds] = $this->trialling();

        $days = SubscriptionLifecycle::daysRemaining(
            SubscriptionLifecycle::readableExpiryDate($trialEnds)
        );

        $this->assertNotNull($days, 'the authority cannot count the fixture\'s own trial date, so '
            . 'this case cannot say anything about the screen.');

        $body = $this->body($merchant);

        $this->assertStringContainsString($days . ' days of the trial left', $body,
            'the count beside the trial end date is not the trial\'s. It is the plan period\'s, '
            . 'which on a Year plan reads as a year of trial.');
    }

    #[Test]
    public function test_the_screen_says_what_happens_when_the_trial_ends(): void
    {
        [$merchant] = $this->trialling();

        $body = $this->body($merchant);

        $this->assertStringContainsString('Trial ends', $body,
            'the date is printed under a label that does not say it is the trial\'s. "Paid up to" '
            . 'is false for a trial: nothing has been paid.');

        $this->assertStringContainsString('free plan', $body,
            'the screen does not say what happens on that day. The account is moved to the free '
            . 'plan, which is a consequence the merchant has to plan for and cannot infer.');
    }

    #[Test]
    public function test_an_arabic_merchant_reads_it_in_arabic(): void
    {
        [$merchant, , $trialEnds] = $this->trialling();

        $body = $this->body($merchant, 'ar');

        $this->assertStringContainsString($trialEnds, $body,
            'the trial end date is absent for an Arabic merchant, so the row is rendering in one '
            . 'language only.');

        $this->assertStringContainsString('تنتهي التجربة', $body,
            'the trial row reaches an Arabic merchant in English, which means the `__()` lookup '
            . 'missed rather than that the string is absent from the view.');

        /*
         * THE PLURAL STRING IS THE HALF THAT GETS LEFT BEHIND. A `trans_choice` key is one long
         * sentence with pipes in it, so it is the entry a translator skips -- and when it is missing
         * Laravel renders the KEY's own English, beside an Arabic label, with no error anywhere.
         * `ar.json`'s existing day-count entry carries six ranges for exactly this reason.
         */
        $this->assertStringNotContainsString('of the trial left', $body,
            'the day count beside the Arabic trial date is rendering its English source string, so '
            . 'the row is half-translated: an Arabic label over an English sentence.');

        $this->assertStringContainsString('الخطة المجانية', $body,
            'the consequence — that the account moves to the free plan on that day — does not '
            . 'reach an Arabic merchant in Arabic. It is the half of this row that cannot be '
            . 'inferred from a date, so an untranslated sentence loses the whole point of it.');

        $this->assertStringNotContainsString('moves to the free plan', $body,
            'the English consequence sentence is rendering beside the Arabic label.');
    }

    #[Test]
    public function test_a_merchant_who_is_not_trialling_still_reads_the_paid_up_to_date(): void
    {
        /*
         * THE OTHER DIRECTION, because a change that simply renamed the row for everybody would
         * pass every case above. A paying merchant's own end date is the plan period's and must
         * stay exactly where it was.
         */
        $plan = $this->plan(['trial' => 0, 'trial_days' => 0]);

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = now()->addDays(20)->format('Y-m-d');
        $merchant->save();
        $this->grantPermission($merchant, 'Manage Plan');

        $paidUpTo = now()->addDays(20)->format('Y-m-d');
        $body = $this->body($merchant->fresh());

        $this->assertStringContainsString('Paid up to', $body,
            'a merchant who is NOT on a trial lost the "Paid up to" row, so the trial wording was '
            . 'applied to everybody rather than to the trial state.');
        $this->assertStringContainsString($paidUpTo, $body,
            "a paying merchant's own end date is no longer on their billing screen.");
        $this->assertStringNotContainsString('Trial ends', $body,
            'a merchant with no trial is told when their trial ends.');
    }

    #[Test]
    public function test_a_merchant_whose_trial_has_passed_is_not_told_when_their_trial_ends(): void
    {
        /*
         * THE DAY AFTER. A merchant whose `trial_expire_date` has passed must not keep reading a
         * trial row — and what happens to them is worth recording because it surprised this test:
         * `SetLocate::handle()` runs `assignPlan(1)` on their FIRST panel request, which nulls
         * `trial_expire_date` and REWRITES `plan_expire_date` from plan 1's duration. Measured
         * 2026-12-13: a fixture written with a 40-day period came back from the screen reading a
         * year and 40 days, because `assignPlan()` anchors on the stored date rather than on today.
         *
         * SO THIS CASE ASSERTS THE ROW AND NOT THE DATE. The date on that screen is the
         * middleware's arithmetic, not the fixture's, and `GAP-353` is the register entry for
         * anybody who wants to pursue that; asserting it here would be asserting `assignPlan()`'s
         * anchor from a test about a label, and it would fail for a reason that has nothing to do
         * with this row.
         */
        $plan = $this->plan();

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->trial_plan = $plan->id;
        $merchant->trial_expire_date = now()->subMonths(3)->format('Y-m-d');
        $merchant->plan_expire_date = now()->addDays(40)->format('Y-m-d');
        $merchant->save();
        $this->grantPermission($merchant, 'Manage Plan');

        $this->assertNotSame(SubscriptionLifecycle::TRIALLING,
            SubscriptionLifecycle::stateFor(User::find($merchant->id), $plan),
            'a merchant whose trial date has passed still resolves as TRIALLING, so this case '
            . 'cannot say anything about the row being keyed on the state.');

        $body = $this->body($merchant->fresh());

        $this->assertStringContainsString('Paid up to', $body,
            'a merchant whose trial has passed lost the "Paid up to" row.');
        $this->assertStringNotContainsString('Trial ends', $body,
            'a merchant whose trial ended three months ago is still told when their trial ends.');
    }

    #[Test]
    public function test_the_operator_reading_their_own_row_is_not_told_their_trial_ends(): void
    {
        /*
         * WHY THE ROW IS KEYED ON THE LIFECYCLE STATE AND NOT ON THE COLUMN, which is otherwise a
         * distinction without a difference — and this is the case that makes it one.
         *
         * MEASURED 2026-12-13: `SetLocate::handle()`'s trial enforcement is inside
         * `if ($user->type == 'admin')`, so it clears a lapsed `trial_expire_date` for merchants
         * ONLY. A platform operator's row keeps whatever that column holds for ever, and
         * `stateFor()` answers `NOT_A_MERCHANT` for them whatever it holds. A condition reading
         * `$trialExpiry !== null` would therefore put a trial countdown on the operator's own
         * billing screen — the one surface whose banner exists to say this is not a merchant's
         * subscription — and no merchant fixture can detect it, because for a merchant the
         * middleware has already nulled the column by the time the handler runs.
         */
        $operator = $this->makePlatformAdmin();

        $this->assertSame('super admin', strtolower(trim((string) $operator->type)),
            'the fixture is not a platform operator, so this case is not measuring one.');

        /*
         * THE OPERATOR IS GIVEN A PLAN ROW DELIBERATELY. Without `plan_id` the card renders the
         * "No subscription" empty state and the whole definition list — this row included — is
         * never reached, so the case would pass by measuring a screen that cannot contain the
         * defect. Measured: that is exactly how the column-keyed mutant SURVIVED its first run.
         */
        $operator->plan_id = $this->plan()->id;
        $operator->trial_expire_date = now()->addDays(14)->format('Y-m-d');
        $operator->plan_expire_date = now()->addYear()->format('Y-m-d');
        $operator->save();
        (new User)->flushCache();

        $this->assertNotSame(SubscriptionLifecycle::TRIALLING,
            SubscriptionLifecycle::stateFor(User::find($operator->id), null),
            'the operator resolves as TRIALLING, which would make this case pass for the wrong '
            . 'reason: the point is that they are not a merchant whatever the column holds.');

        $body = $this->body(User::find($operator->id));

        $this->assertStringContainsString('Paid up to', $body,
            'the operator\'s screen is not showing the plan card at all, so a trial row could not '
            . 'appear there whatever the condition reads — this case would pass for the wrong '
            . 'reason.');

        $this->assertStringNotContainsString('Trial ends', $body,
            'the platform operator is told when their own trial ends, on the screen whose banner '
            . 'says this is not a merchant\'s subscription. The row is keyed on the trial COLUMN '
            . 'rather than on the lifecycle state.');
    }
}
