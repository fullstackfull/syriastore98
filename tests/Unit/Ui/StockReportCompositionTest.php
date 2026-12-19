<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P2.5-F-02` — THE STOCK REPORT'S COMPOSITION, AND THE 102 PIXELS IT USED TO HIDE.
 * =================================================================================================
 *
 * `reports/stock_report.blade.php` renders TWO of the sixty-one merchant surfaces, `/stock-report`
 * and `/stock-reports`. Its layout was a sticky quarter-page rail of three stacked pills beside
 * the tables, and the cost was not cosmetic. MEASURED on the rendered page at the 1440px viewport
 * the phase sweep uses, with `APP_DEBUG` off, in light-LTR and dark-RTL alike:
 *
 *                                        before        after
 *     rail                            268 x 183     1145 x 54
 *     table scroll container              803px        1143px
 *     table natural width                 905px        1143px
 *     CLIPPED HORIZONTALLY                102px            0px
 *     host card shells inside panes            3             0
 *     design-system cards inside panes         0             3
 *     stray grid row inside a card             1             0
 *
 * So the last of the five columns — the pinned ACTION column, the one a merchant reaches for —
 * was cut off on every view of this screen, in both themes and both directions, and a status
 * code, a contrast sweep, a control census and an accessible-name census all read straight
 * through it. The rail is now a horizontal segmented control and every pane gets the full width.
 *
 * FOUR FURTHER COMPOSITION FACTS ARE ASSERTED BELOW:
 *
 *   1. THE THREE PANES ARE ONE LOOP. They had drifted: pane one carried an extra full-width
 *      column wrapper AND a stray grid row around its table body that the other two lacked, so
 *      the first tab's table was inset differently from the other two. Three copies of a
 *      structure are three things to edit; one loop cannot drift.
 *   2. EACH PANE STATES THE RULE IT APPLIES. The three predicates are genuinely subtle — the
 *      handler comments in `ReportController` record a measured defect in which one product read
 *      LOW on the catalogue, was ABSENT from this report and read OUT in the next tab. The
 *      sentences are read from the row builders, so a merchant can see why a product is listed.
 *   3. THE ACTIVE TAB IS RESOLVED ONCE, above both loops. Before, the rail defaulted to the
 *      low-stock tab when the session key was absent and the PANES defaulted to nothing, so in
 *      that state the first tab announced itself selected and no table showed at all. The handler
 *      always writes the key, so the state was unreachable through the product and the pairing
 *      test could not see it — which is exactly why it survived.
 *   4. `Stock Quntity` is corrected in all three headers. Measured: every one of the sixteen
 *      locale files already carries BOTH keys, so no locale falls back to an English literal.
 *
 * WHAT IS NOT HERE, AND WHY IT IS A DEFERRAL RATHER THAN AN OVERSIGHT: a count on each tab. The
 * only figure that would AGREE with the table comes from calling the same row builder, and each of
 * the three loads the store's whole catalogue into PHP, issues a variant query per variant product
 * and resolves a category per row. Restating the predicate cheaply in SQL is how the
 * three-answers-for-one-row defect above was born. Expensive-and-true or cheap-and-wrong; a report
 * screen does not get the second, so the row carries the deferral with that blocker.
 *
 * `StockReportTabsTest` already pins the exactly-one-selected invariant and the tab/pane pairing
 * over the rendered HTML, and it is deliberately not duplicated here.
 */
final class StockReportCompositionTest extends TestCase
{
    private const VIEW = 'resources/views/reports/stock_report.blade.php';

    private function markup(): string
    {
        $path = base_path(self::VIEW);

        $this->assertFileExists($path);

        $markup = (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents($path)
        );

        $this->assertStringContainsString('pills-low-stock-tab', $markup, 'Premise: no tabs.');

        return $markup;
    }

    #[Test]
    public function test_the_rail_is_a_horizontal_segmented_control_not_a_quarter_page_column(): void
    {
        $markup = $this->markup();

        $this->assertStringContainsString('<ul class="ssp-segmented"', $markup,
            'The tab rail is no longer the horizontal segmented control.');

        $this->assertStringNotContainsString('nav-pills flex-column', $markup,
            'The vertical pill rail is back. It occupied a sticky quarter of the page for three '
            . 'mutually-exclusive views of one table, and it cost the tables 340px of width — '
            . 'enough that the pinned action column was clipped by 102px, measured.');

        $this->assertStringNotContainsString('col-xl-3', $markup,
            'The quarter-page column is back, so the panes no longer have the full content width.');

        $this->assertStringNotContainsString('sticky-top', $markup,
            'The rail is sticky again. A 183px-tall sticky element is a lot of permanent '
            . 'furniture for three labels.');
    }

    #[Test]
    public function test_the_three_panes_are_one_loop_and_cannot_drift_apart(): void
    {
        $markup = $this->markup();

        /* One card shell, one table element, one header row of five cells — written once. */
        foreach ([
            '<article class="ss-card">' => 'design-system card shell',
            '<table class="table" id="{{ $ssTab[\'table\'] }}"' => 'parameterised table',
            '<h2 class="ss-card__title h6 mb-1">{{ $ssTab[\'heading\'] }}</h2>' => 'pane heading',
        ] as $needle => $what) {
            $this->assertSame(
                1,
                substr_count($markup, $needle),
                'The ' . $what . ' is written ' . substr_count($markup, $needle) . ' times rather '
                . 'than once. The three panes are produced by one loop precisely so they cannot '
                . 'drift apart again: before this change pane one carried an extra column wrapper '
                . 'and a stray grid row that the other two did not.'
            );
        }

        $this->assertSame(0, substr_count($markup, '<div class="row mt-3 g-0">'),
            'The stray grid row inside the first pane\'s card is back. It wrapped only pane one, '
            . 'so that tab\'s table body was inset differently from the other two.');

        $this->assertSame(0, substr_count($markup, '<div class="card mb-3">'),
            'A host Bootstrap card shell is back inside a pane. One design-system card per pane.');
    }

    #[Test]
    public function test_every_pane_states_the_rule_that_puts_a_product_in_it(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            1,
            substr_count($markup, '<p class="ss-card__meta mb-0">{{ $ssTab[\'rule\'] }}</p>'),
            'The pane no longer states its own rule. The three predicates differ in ways that '
            . 'have produced a measured defect — one product reading LOW on the catalogue, absent '
            . 'here and OUT in the next tab — so "why is this product listed" is the question this '
            . 'screen exists to answer.'
        );

        foreach ([
            'low-stock threshold',
            'quantity has reached zero',
            'Ranked by quantity',
        ] as $fragment) {
            $this->assertStringContainsString(
                $fragment,
                $markup,
                'A rule sentence has lost the part that distinguishes it: "' . $fragment . '". '
                . 'The three sentences are read from lowStockRows(), outOfStockRows() and '
                . 'mostStockedRows(); a vaguer wording would be the three-answers defect in prose.'
            );
        }
    }

    #[Test]
    public function test_the_active_tab_is_resolved_once_for_both_the_rail_and_the_panes(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            1,
            substr_count($markup, "\$ssActiveTab = \$stock_active_tab ?? 'pills-low-stock-tab';"),
            'The active tab is no longer resolved once above both loops. When the two halves '
            . 'default differently — the rail to the low-stock tab and the panes to nothing — the '
            . 'first tab announces itself selected and NO table shows. The handler always writes '
            . 'the session key, so that state is unreachable through the product and the pairing '
            . 'test cannot see it.'
        );

        $this->assertSame(
            2,
            substr_count($markup, '$ssActive = $ssActiveTab === $ssTabId;'),
            'The rail and the panes no longer read the same resolved value.'
        );

        /* The painted state and the announced state come from one comparison. */
        $this->assertSame(
            1,
            preg_match_all('/aria-selected="\{\{ \$ssActive \? \'true\' : \'false\' \}\}"/', $markup),
            'A tab\'s aria-selected is no longer driven by the same variable as its active class. '
            . 'All three tabs once hard-coded true, so a screen reader announced three current '
            . 'tabs.'
        );
    }

    #[Test]
    public function test_the_quantity_column_is_spelled_correctly_in_all_three_headers(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            0,
            substr_count($markup, 'Stock Quntity'),
            'The misspelt column header is back. Every one of the sixteen locale files carries '
            . 'BOTH keys, measured, so the correction costs no translation anywhere — which is '
            . 'why it was made rather than merely reported.'
        );

        $this->assertSame(
            1,
            substr_count($markup, "__('Stock Quantity')"),
            'The quantity header is written more than once, which is how the misspelling survived '
            . 'in three places; or it is gone.'
        );
    }

    #[Test]
    public function test_the_three_exports_keep_their_own_accessible_names_and_their_routes(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            1,
            substr_count($markup, "route('reports.stock_report.export', ['tab' => \$ssTab['export']])"),
            'The per-tab export route is no longer parameterised from the one loop.'
        );

        $this->assertStringContainsString(
            "__('Export :report to CSV', ['report' => \$ssTab['heading']])",
            $markup,
            'The three exports no longer name which report they download, so three controls on '
            . 'one page announce the identical "Export to CSV" for three different files.'
        );

        foreach (['low-stock', 'out-of-stock', 'most-stocked'] as $tab) {
            $this->assertStringContainsString(
                "'export' => '" . $tab . "'",
                $markup,
                'The ' . $tab . ' export target is gone from the pane table, so that tab '
                . 'downloads another tab\'s rows.'
            );
        }
    }
}
