#!/usr/bin/env python3
"""
GAP-192 / SAAS-007 -- PROVE EVERY NEW ASSERTION BITES.

This project's TDD rule is stricter than the vendored skill's: after a fix, revert it and confirm
the test fails again. The skill's rule catches a test that never ran; ours catches a test that
passes for the wrong reason, which is the failure mode that has actually bitten here.

THIRTEEN MUTATIONS, over the things this slice changed in the platform-revenue producer, the one
thing it changed on the merchant-sales screen, and the ANA-008 source statements.

    group                                                     mutations
    the recent window's LOWER bound (31 calendar days)           1
    the recent window's UPPER bound                              2
    the period label built from the constant                     3
    the grace limb, removed from the SQL                         4
    the grace limb, removed from the PHP classification          5
    the grace floor's no-grace sentinel                          6
    the configuration-aware bucket reasons                       7
    the merchant-sales screen's separation sentence              8, 9
    the ANA-007 "reads no payment record" omission              10
    the source sentence reaching the screen at all              11
    the document and the screen naming the same records         12
    the source claiming a record the figure does NOT read       13

10-13 ARE THE ANA-008 HALF, AND 13 IS THE ONE WORTH READING. A source statement has a failure
mode a definition does not: it can be WRONG rather than merely absent, and a wrong one is worse
than none because it is the half a reader checks the product against. 13 makes the MRR source
claim it reads `plan_orders` -- which is the COLLECTED figure's table, not the contracted
figure's -- so the sentence would undo the separation it exists to make checkable while still
reading like a perfectly good disclosure. The assertion that catches it is a
`assertStringNotContainsString`, i.e. the one direction a "does the sentence mention the records"
test would otherwise never look in.

TWO OF THESE ARE THE SAME BEHAVIOUR FROM OPPOSITE ENDS, deliberately. 4 removes the `when ... then
'grace'` limb so the engine never labels a row; 5 leaves the label and removes the PHP branch that
reads it. A single mutation at either end would leave the other end untested, and the pair is what
shows the classification is carried by both halves rather than by a coincidence of ordering.

6 IS THE ONE WORTH READING. With no grace period configured the floor is TODAY, which can match no
row that reached the grace limb -- every row there has already failed `expiry >= today`. The
mutation replaces it with a date far in the past, which makes EVERY lapsed subscription read as
inside a grace period that does not exist. That is the inversion the unconfigured case exists for:
with the value unset nothing is restricted, so reporting merchants as "inside grace" would be the
opposite of the truth on a money screen.

Run from the repository root:

    python3 tests/Support/bin/mutate-saas007-boundaries.py

`mutate.py` asserts each anchor occurs exactly once, rejects a run whose `--filter` matched no
test, and restores each file's mtime plus `view:clear` after a Blade change -- a stale compiled
view serves the MUTATION after the revert, measured 2026-11-21 in both directions.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

FIGURES = 'app/Services/SaasRevenueFigures.php'
ANALYTICS_VIEW = 'resources/views/platform/analytics.blade.php'
REVENUE_VIEW = 'resources/views/superadmin/platform_revenue.blade.php'
DEFINITIONS_DOC = 'docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md'

FIGURES_TEST = 'tests/Feature/Saas/PlatformRevenueFiguresTest.php'
RENEWAL_TEST = 'tests/Feature/Saas/SubscriptionRenewalTest.php'
SEPARATION_TEST = 'tests/Feature/Saas/PlatformRevenueSeparationIsTwoSidedTest.php'
SOURCE_TEST = 'tests/Feature/Saas/PlatformRevenueFiguresStateTheirSourceTest.php'

MUTATIONS = [
    # ------------------------------------------------------------------ the recent window
    Mutation(
        name='1 the lower bound goes back to a rolling instant (31 calendar days)',
        path=FIGURES,
        old="            $now->subDays(self::RECENT_DAYS - 1)->startOfDay(),",
        new="            $now->subDays(self::RECENT_DAYS),",
        test_file=FIGURES_TEST,
        filter='test_the_recent_window_is_thirty_calendar_days_and_not_a_rolling_instant',
    ),
    Mutation(
        name='2 the upper bound is dropped, so "the last 30 days" runs into the future',
        path=FIGURES,
        old="""            $query->where('created_at', '>=', $bounds[0])
                ->where('created_at', '<=', $bounds[1]);""",
        new="""            $query->where('created_at', '>=', $bounds[0]);""",
        test_file=FIGURES_TEST,
        filter='test_the_recent_window_ends_with_today_and_not_in_the_future',
    ),
    Mutation(
        name='3 the period label is typed out again instead of built from the constant',
        path=FIGURES,
        old="                'period' => __('last :count days', ['count' => number_format(self::RECENT_DAYS)]),",
        new="                'period' => __('the last 30 days'),",
        test_file=FIGURES_TEST,
        filter='test_the_recent_window_label_is_derived_from_the_window_length',
    ),

    # ------------------------------------------------------------------ the grace population
    Mutation(
        name='4 the grace limb is removed from the SQL, so the engine never labels a row',
        path=FIGURES,
        old="""                . ' when users.plan_expire_date >= ? then \\'live\\''
                . ' when users.plan_expire_date >= ? then \\'grace\\' else \\'past\\' end as expiry,'""",
        new="""                . ' when users.plan_expire_date >= ? then \\'live\\''
                . ' when ? is null then \\'past\\' else \\'past\\' end as expiry,'""",
        test_file=FIGURES_TEST,
        filter='test_a_lapsed_subscription_inside_the_grace_period_is_counted_apart_from_one_past_it',
    ),
    Mutation(
        name='5 the grace branch is removed from the PHP, so a labelled row falls through to lapsed',
        path=FIGURES,
        old="""            if ($row->expiry === 'grace') {
                $counts['in_grace'] += $subscribers;

                continue;
            }""",
        new="""            if ($row->expiry === 'grace-never-written') {
                $counts['in_grace'] += $subscribers;

                continue;
            }""",
        test_file=RENEWAL_TEST,
        filter='test_the_figures_and_the_lifecycle_agree_under_the_shipped_grace_period',
    ),
    Mutation(
        name='6 the no-grace sentinel becomes an ancient date, inventing a grace period',
        path=FIGURES,
        old="        $graceFloor = $graceDays === null ? $today : $now->subDays($graceDays)->format('Y-m-d');",
        new="        $graceFloor = $graceDays === null ? '1900-01-01' : $now->subDays($graceDays)->format('Y-m-d');",
        test_file=FIGURES_TEST,
        filter='test_with_no_grace_period_configured_nothing_is_reported_inside_one',
    ),
    Mutation(
        name='7 the bucket reasons stop depending on the configuration',
        path=FIGURES,
        old="""                $graceDays === null
                    ? __('No grace period is configured, so no subscription can be inside one and this row is always zero. Every expired subscription is counted in the next row instead.')
                    : __('The paid period has ended, but the platform still lets these merchants sell: the grace period is :count days.""",
        new="""                $graceDays !== null
                    ? __('No grace period is configured, so no subscription can be inside one and this row is always zero. Every expired subscription is counted in the next row instead.')
                    : __('The paid period has ended, but the platform still lets these merchants sell: the grace period is :count days.""",
        test_file=FIGURES_TEST,
        filter='test_with_no_grace_period_configured_nothing_is_reported_inside_one',
    ),

    # ------------------------------------------------------------------ the other side of the separation
    # REWRITTEN AFTER IT SURVIVED ITS FIRST FORM, and the first form is a harness defect worth
    # recording rather than a test defect. It prefixed the sentence with "REMOVED BY MUTATION."
    # and added `d-none` -- so every marker the test looks for was STILL ON THE PAGE and the run
    # reported SURVIVED against a test that is in fact watching. That is CLAUDE.md's seventh way a
    # test passes for the wrong reason, in its mutation-side form: a mutation that reached the file
    # and did not change the behaviour under test proves exactly nothing. The sentence is REPLACED.
    Mutation(
        name='8 the merchant-sales screen stops saying it is not the platform\'s own revenue',
        path=ANALYTICS_VIEW,
        old="{{ __('These are MERCHANT sales: what shoppers pay the stores on this platform, in each store\\'s own currency. They are NOT Store Syria\\'s own revenue",
        new="{{ __('Mutation: a paragraph that says nothing about the other kind of money",
        test_file=SEPARATION_TEST,
        filter='test_the_merchant_sales_screen_says_it_is_not_the_platforms_own_revenue',
    ),
    # ALSO REWRITTEN, for the same reason. The first form prefixed the Arabic VALUE and hyphenated
    # its opening words, leaving the marker the test reads -- which occurs later in the same
    # sentence -- untouched. It now replaces the Arabic value with ENGLISH text, which is exactly
    # what an undeclared key produces: `Translator` falls back and the Arabic page reads English.
    Mutation(
        name='9 the Arabic arm: the key falls back to English, as an undeclared key does',
        path='resources/lang/ar.json',
        old='"هذه مبيعات التجار: ما يدفعه المشترون لمتاجر هذه المنصة، بعملة كل متجر. وهي ليست إيراد Store Syria نفسها',
        new='"These are MERCHANT sales: what shoppers pay the stores on this platform. Untranslated',
        test_file=SEPARATION_TEST,
        filter='test_both_separations_are_stated_in_arabic',
    ),

    # ------------------------------------------------------------------ ANA-008: the source statements
    Mutation(
        name='10 the MRR source stops disclosing that it reads no payment record (ANA-007)',
        path=FIGURES,
        old="No payment record is read, so this is the monthly value of the subscriptions on file and not money received",
        new="Every payment record is read, so this is money received",
        test_file=SOURCE_TEST,
        filter='test_the_recurring_figures_disclose_that_they_are_contracted_and_not_collected',
    ),
    # THE SENTENCE IS BUILT AND NEVER RENDERED -- which is P5-11's defect exactly: ten call sites
    # passed a hint into a slot clipped to 1x1 and the disclosure work shipped where nobody could
    # read it. The mutation prints the figure's HINT in the source slot instead of its SOURCE, so
    # the block still renders, still has a heading, and still has five rows: only the thing under
    # test is gone. A mutation that blanked the block would also trip the heading assertion and
    # would not show that the per-figure rendering is what the test is holding.
    Mutation(
        name='11 the screen prints the MRR hint where its source belongs, so the source reaches nobody',
        path=REVENUE_VIEW,
        old="            <dd class=\"mb-2\">{{ $figures['recurring']['mrr']['source'] }}</dd>",
        new="            <dd class=\"mb-2\">{{ $figures['recurring']['mrr']['hint'] }}</dd>",
        test_file=SOURCE_TEST,
        filter='test_the_screen_renders_every_source_in_english',
    ),
    # §20's Source line, on the ONE record that occurs exactly once in that section -- measured,
    # not assumed: `plans.price`, `plans.duration`, `users.plan_id` and `plan_orders` all occur
    # two or more times in §20, so mutating any of those would leave the test's scoped search
    # satisfied by the other occurrence and report SURVIVED against a test that is in fact
    # watching. That is this file's own recorded lesson (see 8 and 9) in its census form.
    Mutation(
        name='12 the document stops naming a record the screen tells the operator it reads',
        path=DEFINITIONS_DOC,
        old="`users.plan_id`, and `users.plan_expire_date` for whether it is live. Platform revenue, not merchant",
        new="`users.plan_id`, and the subscription's end date for whether it is live. Platform revenue, not merchant",
        test_file=SOURCE_TEST,
        filter='test_the_document_and_the_screen_name_the_same_records',
    ),
    Mutation(
        name='13 the MRR source claims `plan_orders`, a table the contracted figure never reads',
        path=FIGURES,
        old="what was actually collected is the plan receipts further down this screen.",
        new="what was actually collected is the `plan_orders` receipts further down this screen.",
        test_file=SOURCE_TEST,
        filter='test_the_recurring_source_names_the_plan_and_the_merchants_own_subscription_record',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
