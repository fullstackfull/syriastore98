#!/usr/bin/env python3
"""
`P05-14` -- MUTATIONS OVER THE FIVE CROSS-TENANT COUNTERPARTS THAT CLOSE THE PARITY.

Fourteen mutations over `channels`, `deviceChannels`, `campaigns`, `conversion` and `redemptions`,
each of which must redden `tests/Feature/Platform/PlatformCrossTenantBreakdownTest.php`. A green
suite says the five figures work; this says each property the slice CLAIMS is held by an assertion
of its own rather than by one case that happens to cover several.

WHY THESE FOURTEEN. They are the properties that a happy-path cross-tenant test cannot see, and
this screen has a measured history of exactly that:

  - THE STORE PREDICATE (M1). Against any ordinary fixture `$storeIds` IS every store, so deleting
    the `whereIn` changes nothing a normal case can observe. It earns its place only for a visit row
    pointing at a store that no longer exists, which `StoreController::destroy()` leaves behind --
    the same property the `devices` slice found SURVIVING deletion against the whole suite.

  - THE FOLD AND THE ONE ORDERER (M2, M5, M6, M8). SQL groups NULL and the empty string apart and
    cannot reduce a URL to a host at all on SQLite, so the fold is in PHP -- and because the buckets
    are formed AFTER the read, the engine's `order by total` ranks the UNFOLDED groups. A mutation
    that drops `arsort()` therefore still produces a plausible ranking, which is why one case has to
    assert the ORDER on counts that only the fold makes unequal.

  - THE `D-N41` DECISION (M3, M4). The decision is not "cap the list" -- every version of it does
    that. It is that the tail is carried in a ROW so the column still adds up to the page-view tile.
    M3 drops the row; M4 is the off-by-one that reads MAX instead of MAX + 1, which loses the 501st
    view AND silently reports a full list as truncated.

  - THE `D-N42` DECISION (M9, M10). Aggregating by label is half the decision; the store count
    beside it is the half that makes the merge visible. M9 removes it from the figure, M10 from the
    FILE only -- the omission this screen's export has already made three times, and the one
    `FigureCsv` had no column for until this slice added `detail`.

  - WHAT `D-N32` DOES *NOT* COVER (M11, M12). The basis is the merchant screen's own and is not in
    question here. The cross-tenant problem is the denominator's coverage: M11 counts every store's
    orders against only some stores' page views, which is the unbounded overstatement the
    restriction exists to refuse, and M12 prints a confident 0% where there is no ratio at all.

  - THE REFUTED DATA GATE, AND WHAT IS REALLY TRUE (M13, M14). The missing `store_id` column was
    never the gate; the coverage rule is the real constraint. M13 shows a figure the records cannot
    vouch for, and M14 drops the metric's own caveat sentences from a rows block that has no carrier
    to derive them from.

M7 IS THE ONE THAT WOULD SHIP RED RATHER THAN WRONG: the no-store branch. `MetricScope`'s
constructor throws on an empty store list and `FigureCsv` reads a `rows` key that a thrown figure
never produces, so a platform with no store is an HTTP 500 without it.

EVERY MUTANT IS A PLAUSIBLE WRONG ANSWER, not an exception. M1 is the predicate a reader would
forget, M11 is the expression a reader would write first, and M9 keeps a valid column of ones. A
mutant that throws is caught by every case and proves nothing about which case holds the property.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

FIGURES = 'app/Support/Metrics/PlatformAnalyticsFigures.php'
CSV = 'app/Support/Metrics/FigureCsv.php'
TEST = 'tests/Feature/Platform/PlatformCrossTenantBreakdownTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the shared visit reader loses its store predicate',
        path=FIGURES,
        old="""        $query = Visit::query()
            ->whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$from, $to])""",
        new="""        $query = Visit::query()
            ->whereBetween('created_at', [$from, $to])""",
        test_file=TEST,
        filter='test_a_visit_belonging_to_no_existing_store_is_in_no_breakdown',
    ),
    Mutation(
        name='M2 the referring-page ranking is left to the engine',
        path=FIGURES,
        old="""        arsort($hosts);""",
        new="""        // arsort($hosts);""",
        test_file=TEST,
        filter='test_two_pages_on_one_host_are_one_row_ranked_by_their_combined_count',
    ),
    Mutation(
        name='M3 the tail beyond the cap is dropped instead of carried in a row',
        path=FIGURES,
        old="""        if ($remainder > 0) {
            $rows[] = [
                'label' => __('All other referring pages'),
                'count' => self::ltr(number_format($remainder)),
            ];
        }""",
        new="""        if (false) {
            $rows[] = [
                'label' => __('All other referring pages'),
                'count' => self::ltr(number_format($remainder)),
            ];
        }""",
        test_file=TEST,
        filter='test_the_tail_beyond_the_cap_is_one_row_and_the_column_still_adds_up',
    ),
    Mutation(
        name='M4 the cap reads MAX rather than MAX + 1, so the tail is lost silently',
        path=FIGURES,
        old="""        $raw = self::groupedVisits($storeIds, $from, $to, 'referer', self::MAX_REFERER_ROWS + 1);""",
        new="""        $raw = self::groupedVisits($storeIds, $from, $to, 'referer', self::MAX_REFERER_ROWS);""",
        test_file=TEST,
        filter='test_the_tail_beyond_the_cap_is_one_row_and_the_column_still_adds_up',
    ),
    Mutation(
        name='M5 an unparseable referer is printed as a host',
        path=FIGURES,
        old="""        return is_string($host) && $host !== '' ? strtolower($host) : '?';""",
        new="""        return is_string($host) && $host !== '' ? strtolower($host) : $referer;""",
        test_file=TEST,
        filter='test_an_absent_referer_and_an_unreadable_one_are_different_rows',
    ),
    Mutation(
        name='M6 an absent referer and an unreadable one share one label',
        path=FIGURES,
        old="""            '' => __('No referring page recorded'),
            '?' => __('Referring page could not be read'),""",
        new="""            '' => __('No referring page recorded'),
            '?' => __('No referring page recorded'),""",
        test_file=TEST,
        filter='test_an_absent_referer_and_an_unreadable_one_are_different_rows',
    ),
    Mutation(
        name='M7 the referring-page panel loses its no-store branch',
        path=FIGURES,
        old="""        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is nothing to count.'),
            ];
        }

        [$from, $to] = self::recentBounds($now);

        /*
         * MAX + 1, SO \"EXACTLY FULL\" IS DISTINGUISHABLE FROM \"MORE THAN FITS\".""",
        new="""        [$from, $to] = self::recentBounds($now);

        /*
         * MAX + 1, SO \"EXACTLY FULL\" IS DISTINGUISHABLE FROM \"MORE THAN FITS\".""",
        test_file=TEST,
        filter='test_a_platform_with_no_store_answers_in_shape_with_a_reason',
    ),
    Mutation(
        name='M8 the cross-tab folds on the device alone',
        path=FIGURES,
        old="""            $key = self::deviceKey($row->bucket0 ?? null)."\\x00".self::refererHostKey($row->bucket1 ?? null);""",
        new="""            $key = self::deviceKey($row->bucket0 ?? null)."\\x00".'';""",
        test_file=TEST,
        filter='test_the_cross_tab_pairs_each_device_with_each_host_across_stores',
    ),
    Mutation(
        name='M9 the campaign row no longer counts the stores behind the label',
        path=FIGURES,
        old="""            $buckets[$label] = ($buckets[$label] ?? 0) + (int) $row->total;
            $storesPerLabel[$label][(int) ($row->bucket0 ?? 0)] = true;""",
        new="""            $buckets[$label] = ($buckets[$label] ?? 0) + (int) $row->total;
            $storesPerLabel[$label] = [1 => true];""",
        test_file=TEST,
        filter='test_one_tag_used_by_two_stores_is_one_row_that_says_how_many_stores',
    ),
    Mutation(
        name='M10 the store count reaches the screen and not the file',
        path=CSV,
        old="""            $detail = trim((string) ($row['detail'] ?? ''));""",
        new="""            $detail = '';""",
        test_file=TEST,
        filter='test_the_download_carries_the_campaign_store_count',
    ),
    Mutation(
        name="M11 the rate divides every store's orders by some stores' page views",
        path=FIGURES,
        old="""        $orders = $attribution['storeIds'] === [] ? 0 : (int) \\App\\Models\\Order::query()
            ->whereIn('store_id', $attribution['storeIds'])""",
        new="""        $orders = $attribution['storeIds'] === [] ? 0 : (int) \\App\\Models\\Order::query()
            ->whereIn('store_id', $storeIds)""",
        test_file=TEST,
        filter='test_a_store_with_no_page_views_is_in_neither_half_of_the_rate',
    ),
    Mutation(
        name='M12 no page views reads as nought per cent rather than no ratio',
        path=FIGURES,
        old="""        if ($attribution['visits'] <= 0) {
            return CaveatedFigure::of(null, self::recentPeriod(), [], array_merge($meaning, [""",
        new="""        if ($attribution['visits'] <= 0) {
            return CaveatedFigure::of(self::ltr('0.00%'), self::recentPeriod(), [], array_merge($meaning, [""",
        test_file=TEST,
        filter='test_a_platform_with_no_page_views_gets_a_reason_rather_than_a_zero',
    ),
    Mutation(
        name='M13 a redemption total the records cannot vouch for is shown anyway',
        path=FIGURES,
        old="""        if (! $result->isAuthoritative()) {""",
        new="""        if (false) {""",
        test_file=TEST,
        filter='test_one_store_with_unrecorded_redemptions_withholds_the_total_and_is_counted',
    ),
    Mutation(
        name="M14 the shown redemption figure drops the metric's own caveat sentences",
        path=FIGURES,
        old="""        return [
            'rows' => $rows,
            'period' => self::recentPeriod(),
            'hint' => implode(' ', array_merge($notes, $result->caveatMessages())),
        ];
    }""",
        new="""        return [
            'rows' => $rows,
            'period' => self::recentPeriod(),
            'hint' => implode(' ', $notes),
        ];
    }""",
        test_file=TEST,
        filter='test_the_shown_figure_still_carries_the_metrics_precision_caveat',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
