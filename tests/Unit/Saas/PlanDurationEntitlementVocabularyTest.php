<?php

namespace Tests\Unit\Saas;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * THE ENTITLEMENT WRITER AND THE APPROVED DURATION VOCABULARY MUST NOT DRIFT APART (`GAP-441`).
 * =================================================================================================
 *
 * `User::assignPlan()` is the single funnel every plan activation goes through — `SAAS-003`,
 * `SAAS-005` and `SAAS-006` all rest on that, and `ReactivationFunnelTest` enumerates the 71 routed
 * handlers that reach it. It turns a plan's `duration` WORD into `users.plan_expire_date`, with one
 * branch per word:
 *
 *   `Month`     -> now + 1 month
 *   `Year`      -> now + 1 year
 *   `Unlimited` -> null, deliberately (or now + trial_days for a free trial plan)
 *
 * AND THERE IS NO `else`. A plan whose `duration` is any OTHER string falls through all three
 * branches, `plan_expire_date` KEEPS WHATEVER IT HELD, and the method still answers
 * `['is_success' => true]`.
 *
 * WHY THAT IS A MONEY DEFECT AND NOT A TIDINESS POINT — MEASURED, see
 * `tests/Feature/Saas/LegacyPlanDurationLosesTheEntitlementTest`. The three auth sites guard on
 * `$plan->duration != 'Unlimited'` and then ask `SubscriptionLifecycle::recurring
 * SubscriptionNeedsDowngrade()`, which is TRUE for an empty expiry — a behaviour that class
 * deliberately preserves and documents. An unrecognised duration satisfies BOTH: it is not
 * `Unlimited`, so the guard lets it through, and it has no expiry, so the downgrade fires. **So a
 * merchant who pays for such a plan is activated, gets a `plan_orders` row, and is put back on plan
 * 1 at their very next login.**
 *
 * WHY THIS CAN REALLY HAPPEN, WHICH IS THE PART A READER WILL DOUBT. Owner decision `H1` enforces
 * the three words on creation and update — `PlanController::durationRulesForCreate()` and
 * `::durationRulesForUpdate()`, pinned by `PlanDurationValidationTest` — so no NEW plan can carry a
 * fourth word. But `H1` has a second clause: *do not silently rewrite historical values*. So
 * `durationRulesForUpdate()` deliberately re-admits a row's OWN legacy word, and
 * `PlanController::legacyDurationOf()` exists precisely because such rows do. This repository's own
 * artefacts carry them: `PlatformRevenueFiguresTest` fixtures a plan as `Yearly`,
 * `verify-saas-subscription-buckets-on-mysql.php` seeds `Yearly` as *"not one of the three —
 * unreadable"*, `verify-dashboard-rankings-on-mysql.php` seeds `Lifetime`, and
 * `ThemeAnalyticVisitPredicateTest` uses lowercase `month`. `SaasRevenueFigures` has a whole named
 * `Duration not recognised` bucket for the population. **The legacy rows are a decided, preserved
 * fact; the entitlement writer does not know about them.**
 *
 * WHAT THIS FILE PINS, AND WHY IT IS THE VOCABULARY RATHER THAN THE DEFECT. The defect's
 * consequence is driven in the Feature test above. This case guards the thing that would make it
 * WORSE and that nothing watched: `Plan::$arrDuration` is the single definition of an approved
 * duration — `PlanDurationValidationTest` asserts that, and asserts `PlanController` derives its
 * rules from it rather than spelling the words out — but **nothing tied `assignPlan()` to it**. Add
 * a fourth approved word there (`Week`, say, which is an ordinary billing period) and the form, the
 * validator and the revenue screen would all accept it while every merchant who bought it silently
 * lost their subscription at next login. That is a one-line change with no red test anywhere.
 *
 * ONE CASE WAS DRAFTED HERE AND MOVED, AND THE REASON IS THIS PROJECT'S OWN RULE. It asserted the
 * property that makes the drift SILENT — that the duration chain has no default arm — by scanning
 * the chain for `else {`. It failed on its first run against correct source: the `Unlimited` branch
 * contains a NESTED `else` for the free-trial case, so the scan was a dangerous-spellings proxy for
 * a structural fact and it got the structural fact wrong. The property is now asserted where it can
 * be MEASURED instead of parsed — `LegacyPlanDurationLosesTheEntitlementTest::test_MEASURED_assign
 * _plan_reports_success_and_writes_no_expiry_for_a_legacy_duration` drives it and reads
 * `is_success` and the column — which is the same correction this repository recorded when a text
 * pin on `$order->price = $getAmount;` stayed green across a change that repaired fifteen handlers.
 *
 * READ FROM SOURCE, COMMENT-STRIPPED, AND THAT MATTERS HERE MORE THAN USUAL: `User::assignPlan()`'s
 * own comments discuss `trial_plan`, `plan_expire_date` and the `custom_plan` merge, and the three
 * duration words appear in prose in several nearby docblocks. A census that read comments would be
 * satisfied by the explanation rather than by the branches.
 */
final class PlanDurationEntitlementVocabularyTest extends TestCase
{
    use StripsSourceComments;

    /** The approved vocabulary, read from the model rather than restated. */
    private function approved(): array
    {
        $source = $this->sourceWithoutComments('app/Models/Plan.php');

        $this->assertSame(
            1,
            preg_match('/\$arrDuration\s*=\s*\[(.*?)\];/s', $source, $m),
            'Plan::$arrDuration is no longer a literal array, so this file cannot read the approved '
            . 'vocabulary from it. PlanDurationValidationTest asserts the same property and should '
            . 'have reddened too — re-point both rather than hard-coding the three words here.'
        );

        preg_match_all("/'([^']+)'\s*=>/", $m[1], $keys);

        sort($keys[1]);

        return $keys[1];
    }

    /** The words `User::assignPlan()` actually branches on. */
    private function recognised(): array
    {
        $source = $this->sourceWithoutComments('app/Models/User.php');

        /*
         * THE PREMISE IS THE DECLARATION, NOT ITS ARITY — re-pointed 2026-12-02 for `J28`.
         *
         * This read `assignPlan\(\$planID\)\s*\{` and went red the moment owner ruling `J28` gave
         * the method its optional renewal anchor (`assignPlan($planID, $measureFrom = null)`). The
         * failure was correct and its message said what to do, so it was re-pointed rather than
         * relaxed — but it is re-pointed to the CLAIM this file actually depends on instead of to
         * the signature's exact text, which is the same correction CLAUDE.md §3 records as "cite
         * the METHOD, not the line": what matters here is that the method exists, still takes the
         * plan as its FIRST parameter, and is therefore the slice whose `$plan->duration ==`
         * branches are read below. A second parameter cannot change that, and pinning the arity
         * made an unrelated change red in a file about the duration vocabulary.
         *
         * `\(\s*\$planID\b` — the word boundary matters: without it `$planIDSomething` would also
         * match, and a renamed first parameter is exactly the drift this premise is for.
         */
        $this->assertSame(
            1,
            preg_match('/public function assignPlan\(\s*\$planID\b/', $source),
            'User::assignPlan() is no longer declared taking $planID first. If it was renamed, '
            . 're-point this file AND ReactivationFunnelTest, which enumerates the routed handlers '
            . 'that reach it.'
        );

        preg_match_all("/\\\$plan->duration\s*==\s*'([^']+)'/", $source, $m);

        $words = array_values(array_unique($m[1]));
        sort($words);

        return $words;
    }

    #[Test]
    public function test_the_entitlement_writer_branches_on_exactly_the_approved_durations(): void
    {
        $approved = $this->approved();
        $recognised = $this->recognised();

        $this->assertSame(
            ['Month', 'Unlimited', 'Year'],
            $approved,
            'premise: the approved vocabulary has changed. PlanDurationValidationTest owns that '
            . 'fact and should have reddened first; this file only asserts that the entitlement '
            . 'writer agrees with it.'
        );

        $this->assertSame(
            $approved,
            $recognised,
            "User::assignPlan() does not branch on exactly the approved durations.\n"
            . '  approved by Plan::$arrDuration : ' . implode(', ', $approved) . "\n"
            . '  branched on by assignPlan()    : ' . implode(', ', $recognised) . "\n"
            . "A word that is APPROVED but not branched on is the dangerous direction: the form, "
            . "the validator and the revenue screen all accept it, assignPlan() writes NO "
            . "plan_expire_date, answers is_success = true, and the three auth sites then downgrade "
            . "the merchant to plan 1 at their next login — measured in "
            . "tests/Feature/Saas/LegacyPlanDurationLosesTheEntitlementTest. Add the branch in the "
            . "same change as the word. A word branched on but NOT approved is the harmless "
            . "direction and still wants reading: it is probably a legacy value being special-cased, "
            . "which GAP-441 says belongs in one place rather than two."
        );
    }

}
