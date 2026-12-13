<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-TBL-RESIDUAL — the merchant tables NEITHER table system had reached.
 * =================================================================================================
 *
 * This admin has exactly two table systems, and `TableSystemsAgreeTest` is the record of making
 * them agree:
 *
 *   `.ss-dt-card-body table.dataTable …`   P2.5-WAVE-1's 51 rules, scoped to the class that
 *                                          `resources/views/components/datatable.blade.php`
 *                                          emits. A table rendered by hand gets NONE of them.
 *   `.ss-table` / `.ss-table--stack`       the design system's own ruleset for a static table:
 *                                          `text-align: start` (so it mirrors with no RTL arm),
 *                                          a sticky muted header, a dark-safe row rule, and —
 *                                          below 767.98px — one labelled block per row.
 *
 * `PHASE-2.5-REMAINING-AREAS-WORKLIST.md` §2 and `PHASE-2.5-TABLES-WAVE-1-DID-NOT-REACH.md` both
 * enumerate the tables outside BOTH. **Both documents are now partly stale in the direction that
 * wastes a lane's time**, and this test exists because the figures had to be re-measured rather
 * than inherited:
 *
 *   - the work-list's row #7 (`customer/view`) and the store three were wrapped by P2.5-WAVE-6;
 *   - **the "finance three are the next slice" recommendation is DISCHARGED** — `finance/index`,
 *     `finance/withdrawals` and `finance/unreconciled-captures` are all on
 *     `.ss-table ss-table--stack` already, by the OTHER system, which is why a census keyed only
 *     on `.ss-dt-card-body` still reports them as misses. A census of ONE system's class is not a
 *     census of the design system.
 *   - the work-list's rows #5/#6 (`roles/{create,edit}`) are declared out of the pattern by
 *     `PHASE-2.5-TABLES-WAVE-1-DID-NOT-REACH.md` ("a permission matrix — a checkbox grid, not a
 *     list") and `RolePermissionTableUsesDesignSystemTest` owns them.
 *
 * WHAT THIS SLICE BRINGS IN — fifteen merchant views, eighteen tables, by the vehicle each table's
 * own ENGINE requires. That distinction is the whole reason this is not one sweep:
 *
 *   `.ss-dt-card-body` on the wrapper, for a table a library really initialises, because every
 *   Wave-1 rule is keyed `table.dataTable` and the class only exists at run time:
 *       dashboard (Latest Products), email_templates/index, shopify×5 (simple-datatables, via
 *       `public/js/custom.js`'s `$(".dataTable")` pass), woocommerce×4 (jQuery DataTables, which
 *       adds `dataTable` itself at `.DataTable()`).
 *
 *   `.ss-table ss-table--stack` on the table, for markup no library touches, because
 *   `table.dataTable` would never match it and the class would be inert:
 *       delivery-syria/index ×2, theme_analytic, kyc/access-log, analytics/index ×2
 *       (×3 until `D-N35` turned the third into `<x-ss.breakdown>`).
 *
 * AND THE STACKED FAMILY IS WHY THIS IS A PHONE FIX AND NOT ONLY A COLOUR ONE.
 * `public/js/store-syria-ds.js`'s `observeStackedTables()` selects
 * `.ss-dt-card-body table, .ss-table--stack` — so a table in NEITHER scope gets no
 * `data-ss-label`, and, more importantly, **no `role="table"`/`"row"`/`"cell"`**. That matters in
 * both directions: outside the scopes the table is never set to `display: block`, so it keeps its
 * implicit semantics and loses nothing; the moment it joins a scope it is stacked AND given the
 * roles in the same pass. Joining one scope and not the other is the only unsafe combination, and
 * `test_no_target_joins_the_stacked_css_without_joining_the_labeller` asserts it cannot happen.
 */
class MerchantResidualTablesUseDesignSystemTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../';

    /** Tables a library initialises: the vehicle is `.ss-dt-card-body` on an ancestor. */
    private const DATATABLE_VEHICLE = [
        'resources/views/dashboard.blade.php',
        'resources/views/email_templates/index.blade.php',
        'resources/views/shopify/product.blade.php',
        'resources/views/shopify/category.blade.php',
        'resources/views/shopify/sub_category.blade.php',
        'resources/views/shopify/coupon.blade.php',
        'resources/views/shopify/customer.blade.php',
        'resources/views/woocommerce/product.blade.php',
        'resources/views/woocommerce/category.blade.php',
        'resources/views/woocommerce/coupon.blade.php',
        'resources/views/woocommerce/customer.blade.php',
    ];

    /** Static markup: the vehicle is `.ss-table ss-table--stack` on the table itself. */
    private const STATIC_VEHICLE = [
        'resources/views/delivery-syria/index.blade.php' => 2,
        'resources/views/theme_analytic.blade.php' => 1,
        'resources/views/kyc/access-log.blade.php' => 1,
        /* 3 -> 2 on 2026-12-13, RE-READ RATHER THAN MOVED, and the direction is this census's
           own goal reached from the other side: `c5455e88d` (`D-N35` / `P05-02`) replaced one of
           the three hand-written tables with `<x-ss.breakdown>`, so the markup this file exists
           to chase stopped being residual markup. The remaining two still carry the vehicle and
           are still asserted per table below. The component's own table is the component's to
           pin, not this view's. The expectation was stale from that commit, not from a lane this
           week: the view has had two tables since `995855ab8`. */
        'resources/views/analytics/index.blade.php' => 2,
    ];

    private function read(string $relative): string
    {
        $path = self::ROOT . $relative;
        $this->assertFileExists($path, "premise: {$relative} exists");

        return (string) file_get_contents($path);
    }

    /** Blade comments are not markup, and a census that reads them is satisfied by prose. */
    private function source(string $relative): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->read($relative));
    }

    // =============================================================================================
    //  PREMISES — each names the mechanism this slice rides on, so a change to it says which half
    // =============================================================================================

    public function test_premise_both_vehicles_are_live_css(): void
    {
        $live = self::withoutCssComments($this->read('public/css/store-syria-ds.css'));

        $this->assertStringContainsString('.ss-dt-card-body table.dataTable', $live,
            'P2.5-WAVE-1 no longer scopes its rules to `.ss-dt-card-body`, so adding that class to '
            . 'a wrapper no longer brings a table into the system');

        $this->assertMatchesRegularExpression('/\.ss-table\s+thead\s+th\s*\{/', $live,
            '`.ss-table thead th` is gone from the live css, so the static vehicle is inert');

        $this->assertStringContainsString('.ss-table.ss-table--stack', $live,
            'the `.ss-table--stack` block is gone, so the phone half of this slice does nothing');
    }

    public function test_premise_the_labeller_selects_exactly_the_two_vehicles(): void
    {
        $js = $this->read('public/js/store-syria-ds.js');

        $this->assertStringContainsString(
            "querySelectorAll('.ss-dt-card-body table, .ss-table--stack')",
            $js,
            'observeStackedTables() no longer selects both families, so a table that joins one of '
            . 'the two vehicles may now be stacked by CSS while keeping a table\'s implicit '
            . 'semantics destroyed by `display: block` and no roles stated in their place'
        );

        $this->assertStringContainsString("setAttribute('role', 'table')", $js,
            'the ARIA roles are gone from labelTableCells(), which is the part of the stacked '
            . 'pattern that is easy to drop and is why the pattern has a bad reputation');
    }

    public function test_premise_the_vendored_uppercase_still_reaches_an_unwrapped_table(): void
    {
        foreach (['style.css', 'style-rtl.css'] as $sheet) {
            $this->assertMatchesRegularExpression(
                '/\.table\s+thead\s+th\s*\{[^}]*text-transform:\s*uppercase/s',
                $this->read('public/assets/css/' . $sheet),
                "{$sheet} no longer uppercases table headers, so the Arabic case asymmetry this "
                . 'slice closes as a side effect no longer exists and the reason should be re-read'
            );
        }
    }

    // =============================================================================================
    //  THE SLICE
    // =============================================================================================

    /** @dataProvider dataTableVehicleViews */
    public function test_a_library_initialised_table_is_inside_the_datatable_scope(string $view): void
    {
        $source = $this->source($view);

        $this->assertStringContainsString('<table', $source,
            "{$view} no longer renders a table, so this row is stale");

        $this->assertStringContainsString('ss-dt-card-body', $source,
            "{$view} renders a table a library initialises and it is NOT inside "
            . '`.ss-dt-card-body`: no 13px semibold sentence-case header, no dark-mode row rule, '
            . 'no row hover, no tabular figures, no themed empty state — and no phone stacking, '
            . 'since observeStackedTables() selects on exactly that class');

        $this->assertTrue(
            self::classIsAnAncestorOfATable($source, 'ss-dt-card-body'),
            "{$view}: `ss-dt-card-body` is in the file but is NOT on an ancestor of a table in "
            . 'the parsed tree, so the selector never matches and the table looks wrapped to a '
            . 'grep while rendering exactly as before'
        );
    }

    public static function dataTableVehicleViews(): array
    {
        return array_map(fn ($v) => [$v], self::DATATABLE_VEHICLE);
    }

    /** @dataProvider staticVehicleViews */
    public function test_a_static_table_carries_the_design_systems_own_table_classes(string $view, int $tables): void
    {
        $source = $this->source($view);
        $opens = self::tableOpeningTags($source);

        $this->assertCount($tables, $opens,
            "{$view} renders " . count($opens) . " tables, not {$tables}: the count in this test "
            . 'is the premise for the per-table assertion below, so re-read the view rather than '
            . 'moving the number');

        foreach ($opens as $i => $tag) {
            /*
             * A CLASS TOKEN, NOT A SUBSTRING -- and this is the mutation harness earning its keep.
             * The first version asked `assertStringContainsString('ss-table', $tag)` and a regex
             * `/\bss-table\b/`. BOTH are satisfied by `class="table ss-table--stack"`: a hyphen is
             * a non-word character, so `\b` closes the match inside the longer name. Mutation 5 of
             * `tests/Support/bin/mutate-p25-tbl-residual.py` -- dropping the `ss-table` base and
             * keeping `--stack` -- SURVIVED both, which is precisely the combination the class
             * below this loop exists to forbid: the stacked CSS keys on `.ss-table.ss-table--stack`
             * and so goes inert, while `observeStackedTables()` still matches `.ss-table--stack`
             * and applies the roles and labels to a table that was never set to `display: block`.
             */
            $this->assertContains('ss-table', self::classTokens($tag),
                "{$view} table #" . ($i + 1) . ' is static markup outside `.ss-table`, so it is '
                . 'styled by the vendored admin theme alone: an uppercase header in both '
                . 'languages, no dark-safe row rule, and physical alignment that does not mirror');

            $this->assertContains('ss-table--stack', self::classTokens($tag),
                "{$view} table #" . ($i + 1) . ' is on `.ss-table` but not `.ss-table--stack`, so '
                . 'on a phone the merchant scrolls sideways through it instead of reading one '
                . 'labelled block per row — and it is also outside observeStackedTables()');
        }
    }

    public static function staticVehicleViews(): array
    {
        $out = [];
        foreach (self::STATIC_VEHICLE as $view => $tables) {
            $out[$view] = [$view, $tables];
        }

        return $out;
    }

    /**
     * THE ONLY UNSAFE COMBINATION, asserted rather than assumed. The stacked CSS keys on
     * `.ss-table.ss-table--stack` and the labeller on `.ss-table--stack`; they cannot disagree
     * today, but a future `--stack` variant on a different base class would be stacked with its
     * table semantics destroyed and nothing stating the roles back.
     */
    public function test_no_target_joins_the_stacked_css_without_joining_the_labeller(): void
    {
        foreach (array_keys(self::STATIC_VEHICLE) as $view) {
            foreach (self::tableOpeningTags($this->source($view)) as $tag) {
                if (! str_contains($tag, 'ss-table--stack')) {
                    continue;
                }
                $this->assertContains('ss-table', self::classTokens($tag),
                    "{$view}: a table carries `ss-table--stack` without the `ss-table` base, so "
                    . 'the `.ss-table.ss-table--stack` rules do not apply while the labeller\'s '
                    . 'selector still matches it');
            }
        }
    }

    /**
     * THE DASHBOARD'S PRICE COLUMN HELD A PHYSICAL DIRECTION LITERAL, and it is the one defect
     * here that a colour harness cannot see. `<th class="sort text-right">` put the heading on the
     * physical right in BOTH languages, while the money below it is aligned by the design system
     * with `text-align: end` — so in Arabic the heading and its own figures sat on opposite edges
     * of the column. `ss-dt-num` is the project's own answer (end alignment plus tabular figures)
     * and it is applied to the heading and to BOTH value branches, so the column is coherent
     * whether the row shows a price or `In Variant`.
     */
    public function test_the_dashboards_price_column_mirrors(): void
    {
        $source = $this->source('resources/views/dashboard.blade.php');

        $this->assertStringNotContainsString('text-right', $source,
            'resources/views/dashboard.blade.php carries a `text-right` physical-direction '
            . 'literal: it does not mirror, so an Arabic merchant reads a column whose heading '
            . 'and whose figures are on opposite edges');

        $this->assertSame(3, substr_count($source, 'ss-dt-num'),
            'the dashboard\'s price column needs `ss-dt-num` on its heading and on BOTH value '
            . 'branches (a price and the `In Variant` note), so the column aligns the same way '
            . 'whichever branch a row takes');
    }

    // =============================================================================================
    //  THE CENSUS — the safe set is enumerated, so an unthought-of table is a residual BY DEFAULT
    // =============================================================================================

    /**
     * CLAUDE.md: "WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD."
     * So this does not list the tables that are wrong. It walks every merchant Blade file that
     * renders a table and requires each to be in one of the two systems or on this list with a
     * reason — which means a merchant table added tomorrow by any lane is a finding by default.
     *
     * `resources/views/front_end/**` (the storefront, Phase 03), `resources/views/platform/**` and
     * `resources/views/superadmin/**` (the operator, Phase 06) are not merchant surfaces and are
     * out of this census's subject, not exceptions inside it.
     */
    private const DECLARED_EXCEPTIONS = [
        // Email layout: a table used for structure in a mail client, which must NOT follow the app
        // theme. `PHASE-2.5-TABLES-WAVE-1-DID-NOT-REACH.md` declares both.
        'resources/views/email/productMail.blade.php',
        'resources/views/email/test_mail.blade.php',
        // [p-k-premium integration 2026-12-06] the campaign email's role="presentation" layout
        // tables; a mail client does not load the design system stylesheet.
        'resources/views/emails/marketing-campaign.blade.php',

        // Printed documents — correctly always-light, like the Flutter app's invoice.
        'resources/views/order/receipt.blade.php',
        'resources/views/order/shippinglabel.blade.php',
        'resources/views/order/packing-list.blade.php',
        // [p-k-premium integration 2026-12-06] standalone print document (<!DOCTYPE> + @media print).
        'resources/views/order/pick-list.blade.php',
        'resources/views/pos/printview.blade.php',

        // A permission matrix, not a list. Owned by RolePermissionTableUsesDesignSystemTest.
        'resources/views/roles/create.blade.php',
        'resources/views/roles/edit.blade.php',

        /*
          * TWO ENTRIES LEFT THIS LIST ON 2026-12-06 (`P05-17`, lane K) BY BEING FIXED, and the
          * entry's own prose is what said how. It read: *"`order/show` is the bank-transfer
          * approval modal behind PlatformOperatorOnly (and is a key/value table with no thead, so
          * `.ss-deflist` is its shape, not `.ss-table`); `module/review` is gated
          * `can:manage-platform-addons`"* -- i.e. an exception that already carried its own
          * remediation, which is the opposite of a rubber stamp and the reason it was cheap to
          * close.
          *
          *   `order/show` holds NO TABLE at all now. It is a `<dl class="ss-deflist">`, exactly as
          *   the note above prescribed: a key/value table with no `<thead>` is a description list
          *   wearing table markup, and `.ss-deflist` collapses to one column below the breakpoint
          *   with no JavaScript -- which matters because the view is fetched into a MODAL after
          *   page load, where `observeStackedTables()` has already run and `--stack` would strip
          *   the table semantics without relabelling anything.
          *
          *   `module/review` is on `ss-table ss-table--stack`. It is a COLUMN table on a full page
          *   (`@extends('layouts.app')`), so the stacking treatment is simply correct, and
          *   "operator-only, therefore Phase 06" never justified a 1,200px sideways scroll for an
          *   operator reading six columns on a phone.
          *
          * Both also carried `class="table datatable"`, LOWER-CASE `t`, which NO selector in
          * `public/` matches -- so they were on neither table system while reading as though they
          * were on the datatable one. Those were the only two occurrences in the tree.
          */
        'resources/views/country/index.blade.php',

        // Fragments included by a screen that is itself wrapped, so the ancestor is in the host.
        'resources/views/country/tab.blade.php',
        'resources/views/country/filter.blade.php',
        'resources/views/state/filter.blade.php',

        // The live POS cart: a scrolling interactive widget with its own `.pos-table` rules and
        // its own height contract, not a data list. Deliberately left for a POS slice.
        'resources/views/pos/index.blade.php',
        'resources/views/pos/create.blade.php',

        // Dead view: `grep -rn sku_combinations_edit` outside vendor/ returns zero, and it uses
        // `<td>` for header cells, so it needs markup repair before styling could help it.
        'resources/views/product/sku_combinations_edit.blade.php',
    ];

    public function test_every_merchant_table_is_in_one_of_the_two_systems_or_declared(): void
    {
        $residual = [];
        $seen = 0;

        foreach ($this->merchantBladeFiles() as $relative) {
            $source = $this->source($relative);
            $opens = self::tableOpeningTags($source);

            if ($opens === []) {
                continue;
            }

            $seen++;

            if (in_array($relative, self::DECLARED_EXCEPTIONS, true)) {
                continue;
            }

            $inDataTableScope = self::classIsAnAncestorOfATable($source, 'ss-dt-card-body');

            foreach ($opens as $tag) {
                // A TOKEN, for the reason given above: `ss-table--stack` alone is not
                // `.ss-table`, and reading it as such would credit the half-vehicle as safe.
                if (in_array('ss-table', self::classTokens($tag), true)) {
                    continue;   // the design system's own table, including `.ss-table` by itself
                }
                if ($inDataTableScope) {
                    continue;
                }
                $residual[] = $relative;
                break;
            }
        }

        $this->assertGreaterThan(50, $seen,
            'premise: this census found only ' . $seen . ' merchant Blade files rendering a table. '
            . 'It read 56 when it was written; a collapse means the walk is looking in the wrong '
            . 'place and the empty result below would be vacuous');

        $this->assertSame([], array_values(array_unique($residual)),
            "these merchant views render a table in NEITHER table system and are on no declared "
            . 'exception list, so they receive the vendored admin theme alone: an uppercase header '
            . 'in both languages, no dark-safe row rule, no phone stacking and no stated roles. '
            . 'Either bring the table into a system or add it here WITH ITS REASON');
    }

    /** Every declared exception must still exist and still render a table. */
    public function test_the_exception_list_does_not_rot(): void
    {
        foreach (self::DECLARED_EXCEPTIONS as $relative) {
            $this->assertFileExists(self::ROOT . $relative,
                "{$relative} is a declared census exception and no longer exists: delete the entry "
                . 'rather than leaving the list asserting something about a missing file');

            $this->assertNotSame([], self::tableOpeningTags($this->source($relative)),
                "{$relative} is a declared census exception and no longer renders a table, so the "
                . 'exception is now excusing nothing');
        }
    }

    // =============================================================================================
    //  HELPERS
    // =============================================================================================

    /** @return list<string> */
    private function merchantBladeFiles(): array
    {
        $base = self::ROOT . 'resources/views';
        $out = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $relative = 'resources/views' . str_replace($base, '', $file->getPathname());
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);

            if (str_starts_with($relative, 'resources/views/front_end/')
                || str_starts_with($relative, 'resources/views/platform/')
                || str_starts_with($relative, 'resources/views/superadmin/')) {
                continue;
            }
            $out[] = $relative;
        }

        sort($out);

        return $out;
    }

    /**
     * The class attribute's tokens, so a longer class that merely CONTAINS a shorter one is not
     * read as it. `ss-table--stack` is not `ss-table`.
     *
     * @return list<string>
     */
    private static function classTokens(string $tag): array
    {
        if (! preg_match('/\bclass="([^"]*)"/i', $tag, $m)) {
            return [];
        }

        return preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return list<string> every `<table …>` opening tag, comments already stripped. */
    private static function tableOpeningTags(string $source): array
    {
        preg_match_all('/<table\b[^>]*>/i', $source, $m);

        return $m[0];
    }

    private static function classIsAnAncestorOfATable(string $source, string $class): bool
    {
        if (! str_contains($source, $class)) {
            return false;
        }

        // Blade directives are not HTML; strip them so DOMDocument sees markup it can parse.
        $html = (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}|@[a-zA-Z]+(\(.*?\))?/s', '', $source);

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
        libxml_clear_errors();

        foreach (iterator_to_array($dom->getElementsByTagName('table')) as $table) {
            for ($node = $table->parentNode; $node !== null; $node = $node->parentNode) {
                if ($node instanceof \DOMElement
                    && str_contains((string) $node->getAttribute('class'), $class)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Blanks CSS comments, preserving line structure, so commentary is never read as a rule. */
    private static function withoutCssComments(string $css): string
    {
        $out = '';
        $n = strlen($css);

        for ($i = 0; $i < $n;) {
            if ($css[$i] === '/' && $i + 1 < $n && $css[$i + 1] === '*') {
                $end = strpos($css, '*/', $i + 2);
                $end = $end === false ? $n : $end + 2;
                for ($k = $i; $k < $end; $k++) {
                    $out .= $css[$k] === "\n" ? "\n" : ' ';
                }
                $i = $end;
                continue;
            }
            $out .= $css[$i];
            $i++;
        }

        return $out;
    }
}
