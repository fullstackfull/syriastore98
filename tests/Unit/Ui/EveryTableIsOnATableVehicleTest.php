<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P05-17` — EVERY TABLE IN THE VIEW TREE IS ON A TABLE VEHICLE, OR DECLARED WITH ITS REASON.
 * ===========================================================================================
 *
 * This admin has TWO table systems and `docs/design-system/README.md` now says which to pick:
 *
 *   - `.ss-dt-card-body table.dataTable` -- 51 rules, applied by `public/js/custom.js` at run
 *     time to anything carrying `dataTable`, so the class only exists in the browser;
 *   - `.ss-table` / `.ss-table--stack` -- the design system's own ruleset for static markup, with
 *     `observeStackedTables()` + `labelTableCells()` turning rows into labelled cards below the
 *     breakpoint, because `display: block` destroys a table's implicit semantics.
 *
 * A table on NEITHER is a bare vendored-Bootstrap grid: at 390px it is a sideways scroll of a
 * 1,200px table inside a 316px wrapper, where its equivalent on `/finance` becomes a readable
 * stack of labelled cards. That is the whole of what "responsive" means for a figure table, and
 * it is the half of `P05-17` a PHPUnit run can hold.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE POPULATION IS THE WHOLE TREE, AND NOT A LIST OF SCREENS
 * -------------------------------------------------------------------------------------------------
 *
 * `P2.5-TBL-RESIDUAL` fixed fifteen screens and pinned them with
 * `MerchantResidualTablesUseDesignSystemTest`, whose population is those fifteen FILE NAMES. That
 * is the same shape `P05-16` had just inverted on the bilingual axis: a list of places to look is
 * short by the one nobody added, and the proof is in this slice -- the operator's Phase 05 and 06
 * dashboards carried **twenty** tables on neither vehicle, on screens that list was never going
 * to name, including `/platform/analytics`, which is one of the two dashboards `P05-17` is about.
 *
 * So the population here is `resources/views/**\/*.blade.php` -- every Blade file there is -- and
 * compliance is the default-deny: a table is fine if it is on a vehicle, and otherwise its FILE
 * must be in `EXEMPT` with a written reason. A new screen with a bare table fails without anybody
 * remembering this test exists.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO TABLE SHAPES, AND STACKING THE SECOND ONE WOULD BE A DEFECT
 * -------------------------------------------------------------------------------------------------
 *
 * `labelTableCells()` writes `data-ss-label` on each cell FROM ITS COLUMN HEADING. So:
 *
 *   - a COLUMN table (a `<th scope="col">` header row, then data rows) stacks correctly: every
 *     cell gets the name of its column;
 *   - a DEFINITION table (`<th scope="row">` label, one value beside it, no header row) has no
 *     column headings to read, so stacking it produces cards of unlabelled values. Those tables
 *     get `.ss-table` for the typography and deliberately NOT `--stack`; they are already two
 *     columns wide and fit a phone.
 *
 * Both of `store_360`'s first table and `platform_incidents/show`'s first table are that shape.
 * This test asserts the distinction rather than assuming it, so "add `--stack` everywhere" cannot
 * be done later by someone reading only the failure message.
 *
 * A `colspan` row is NOT treated as a defect here, and that is a deliberate difference from
 * `P02-I3`'s empty-state work: a `colspan` cell gets an EMPTY `data-ss-label`, which is wrong for
 * a VALUE and right for the full-width hint sentences these dashboards put under their figures --
 * prose does not want a column name in front of it.
 */
class EveryTableIsOnATableVehicleTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Files whose tables are deliberately on neither vehicle, each with the reason.
     *
     * @var array<string,string>
     */
    private const EXEMPT = [
        // HTML EMAIL. A `<table>` is the layout mechanism in a mail client, not a data grid, and
        // `store-syria-ds.css` is not loaded in one -- so every class here would be inert and the
        // stacked treatment has nothing to mean.
        'resources/views/email/productMail.blade.php' => 'HTML email layout tables; the design system stylesheet is not loaded in a mail client',
        'resources/views/email/test_mail.blade.php' => 'HTML email layout tables; same reason',
        'resources/views/emails/marketing-campaign.blade.php' => 'HTML email layout tables (role="presentation"); the design system stylesheet is not loaded in a mail client',

        // PRINT DOCUMENTS. These go to paper or to a thermal printer at a fixed width. A card
        // stack at 390px is wrong for a document whose layout is the point.
        'resources/views/order/receipt.blade.php' => 'printed customer receipt; fixed document layout',
        'resources/views/order/packing-list.blade.php' => 'printed packing list; fixed document layout',
        'resources/views/order/pick-list.blade.php' => 'printed wave pick list; standalone print document (<!DOCTYPE> + @media print), fixed layout',
        'resources/views/order/shippinglabel.blade.php' => 'printed shipping label; fixed document layout',
        'resources/views/pos/printview.blade.php' => 'printed till receipt; fixed document layout',

        // THE STOREFRONT, which is Phase 03 and a different stylesheet. Each of the four themes
        // overrides these views and loads the Tailwind runtime JIT; the admin design system is
        // not on the page at all.
        'resources/views/front_end/common/wish_list.blade.php' => 'storefront (Phase 03); theme stylesheet, not the admin design system',
        'resources/views/front_end/pages/account.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/pages/auction_order_detail.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/pages/cart-list.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/pages/order-detail.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/pages/refund_order.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/pages/support_ticket.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/sections/addressbook.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/sections/order_detail.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/sections/order_return_list.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/sections/order_shipments.blade.php' => 'storefront (Phase 03); the shopper\'s parcels on the order (INV-008), rendered by the theme stylesheet, not the admin design system',
        'resources/views/front_end/sections/order_view.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',
        'resources/views/front_end/sections/reward_list.blade.php' => 'storefront (Phase 03); the theme stylesheet renders it, not the admin design system',

        // AJAX FRAGMENTS returned into an existing page -- AND THE REASON FIRST WRITTEN HERE WAS
        // FALSE, which `order/show` below is how I found out. It said these "carry no layout, no
        // `<head>` and no stylesheet link of their own", so the classes would be inert. They are
        // injected into an admin page that HAS the design system stylesheet, so `.ss-table` would
        // in fact apply. The real reason is the JAVASCRIPT half: `observeStackedTables()` runs once
        // from `init()` on `DOMContentLoaded`, queries `.ss-table--stack` at that moment and
        // observes only the subtrees of the tables it then finds. There is no document-level
        // observer, so a table injected afterwards is never labelled and never gets its `role`
        // attributes -- and `--stack` on an injected table is WORSE than leaving it alone, because
        // `display: block` destroys the implicit table semantics with nothing to restore them.
        // `.ss-table` alone (typography, no JS) WOULD be safe on these three; they stay exempt
        // because they are operator reference data rather than a dashboard figure, which is the
        // half of the original reason that survives.
        'resources/views/country/filter.blade.php' => 'AJAX fragment returned into an existing page',
        'resources/views/country/tab.blade.php' => 'AJAX fragment returned into an existing page',
        'resources/views/state/filter.blade.php' => 'AJAX fragment returned into an existing page',

        // THE LIVE TILL. A touch surface with its own fixed two-pane layout; the cart is not a
        // figure table and a card stack would break the pane.
        'resources/views/pos/create.blade.php' => 'live POS cart; fixed two-pane touch layout',
        'resources/views/pos/index.blade.php' => 'live POS cart; same reason',

        /*
         * TWO ENTRIES LEFT THIS LIST ON 2026-12-06, AND ONE OF THEM WAS MY OWN FALSE EXEMPTION.
         *
         * `resources/views/order/show.blade.php` was exempted here as *"dead view: no route
         * renders it (GAP-523)"*. BOTH HALVES WERE WRONG. It is rendered --
         * `BankTransferController::show()` returns `view('order.show', ...)` behind the
         * `plan.order.show` route, and `plans/action.blade.php` fetches it into a modal -- and
         * `GAP-523` is about `order/create` and `order/edit`, so the citation was for a different
         * pair of views. Two errors in one line, in a census whose whole value is that an
         * exemption carries a reason somebody can check. Nothing in the suite would have caught
         * it: an exemption only has to name a file that still holds a table, which this one did.
         * It holds NO TABLE AT ALL now, so it needs neither an exemption nor a vehicle. The
         * fix went further than `.ss-table` because `.ss-table` could not have fixed it: the view
         * is fetched into a MODAL after page load, and `observeStackedTables()` runs once on
         * `DOMContentLoaded` and observes only the tables present then -- so `--stack` on an
         * injected table strips the implicit semantics and relabels nothing, and `.ss-table`
         * alone is typography on a two-column grid that still does not reflow at 390px. It is a
         * `<dl class="ss-deflist">` now, which is what the content is and what
         * `MerchantResidualTablesUseDesignSystemTest`'s exception entry had already prescribed.
         *
         * `resources/views/module/review.blade.php` left as a plain FIX: a COLUMN table on a full
         * page, so `--stack` is simply correct, and "not a dashboard" never justified a 1,200px
         * sideways scroll for an operator reading six columns on a phone.
         *
         * WHAT CHECKING THEM TURNED UP, and it is the same defect on both: each carried
         * `class="table datatable"`, LOWER-CASE `t`. `public/js/custom.js` selects `.dataTable`,
         * and no selector anywhere in `public/` matches `.datatable` -- verified, both
         * directions -- so those two tables were on neither vehicle while reading, to anyone
         * skimming, as though they were on the datatable one. Those were the only two occurrences
         * in the tree. In both cases the token is REMOVED rather than case-corrected, because
         * correcting the case would hand simple-datatables a table it should not rebuild.
         */

        // DEAD VIEW. No route renders it; `P2.5-TBL-RESIDUAL` recorded it. Styling a view nobody
        // can reach is waste.
        'resources/views/product/sku_combinations_edit.blade.php' => 'dead view: no route renders it, recorded by `P2.5-TBL-RESIDUAL`',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> every Blade file under resources/views, repository-relative */
    private static function viewFiles(): array
    {
        $out = [];
        $directory = new \RecursiveDirectoryIterator(self::root() . '/resources/views');

        foreach (new \RecursiveIteratorIterator($directory) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $out[] = str_replace(self::root() . '/', '', $file->getPathname());
            }
        }

        sort($out);

        return $out;
    }

    /**
     * The class attribute's TOKENS. `ss-table--stack` is not `ss-table`, and both `str_contains`
     * and `/\bss-table\b/` say it is -- a hyphen is a non-word character, so the word boundary
     * sits inside the longer token. That mutation survived once in
     * `MerchantResidualTablesUseDesignSystemTest` and the fix is carried here rather than
     * rediscovered.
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

    /**
     * @return list<array{file: string, tag: string, line: int, shape: string, tokens: list<string>, datatableVehicle: bool}>
     */
    private function tables(): array
    {
        $out = [];

        foreach (self::viewFiles() as $file) {
            /*
             * A FILE THAT IS NOTHING BUT A COMMENT HAS TO BE SKIPPED BEFORE THE SHARED STRIPPER
             * SEES IT, and finding that out is worth the four lines.
             *
             * `StripsSourceComments::sourceWithoutComments()` asserts that stripping did not
             * remove the WHOLE file -- a deliberate guard, because a stripper that eats everything
             * turns every `assertDoesNotContain` into a free pass. Walking the entire view tree
             * hits eight files where that is the honest answer: three are 0 bytes
             * (`front_end/hooks/cart_sidebar`, `header_button`, `header_nav_link`) and five are
             * one `{{-- --}}` comment and nothing else. So the guard fired on all four cases of
             * this file at once, which reads like a broken census and is a correct assertion
             * about a file that cannot hold a table.
             *
             * The Blade strip is repeated here rather than the guard being weakened. It is the
             * same one-line regex, and the alternative -- relaxing an assertion that exists to
             * catch an over-eager stripper -- would trade a real control for a convenience.
             */
            $raw = (string) file_get_contents(self::root() . '/' . $file);

            if (trim((string) preg_replace('/\{\{--.*?--\}\}/s', '', $raw)) === '') {
                continue;
            }

            $source = $this->sourceWithoutComments(self::root() . '/' . $file);

            if (! str_contains($source, '<table')) {
                continue;
            }

            // The datatable vehicle is a property of the CARD BODY, not of the table -- the
            // `dataTable` class is added by `custom.js` in the browser, so it is never in source.
            $datatableVehicle = str_contains($source, 'ss-dt-card-body');

            preg_match_all('/<table\b[^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE);

            $index = 0;

            foreach ($matches[0] as [$tag, $offset]) {
                /*
                 * THE SHAPE TEST IS `<thead><tr>`, AND THE FIRST VERSION ASKED FOR `scope="col"`
                 * INSTEAD -- WHICH REPORTED SIX FALSE POSITIVES, two of them tables this lane had
                 * just put on the design system.
                 *
                 * The question is not "is this table marked up well", it is "can
                 * `labelTableCells()` find a label for each cell". Read what that function does:
                 * `table.querySelector('thead tr')` and then `head.children`. It never looks at
                 * `scope`. So a `<thead><tr><th>` with no `scope="col"` stacks perfectly well --
                 * `/finance`'s ledger, `/delivery-syria`'s parcels table and `theme_analytic` are
                 * all that shape -- and keying on `scope` called all six DEFINITION tables and
                 * demanded `--stack` be taken off a treatment that works.
                 *
                 * (A missing `scope="col"` is a real, separate accessibility nit. It is not this
                 * census's subject and is not quietly folded in here.)
                 */
                $ahead = substr($source, $offset + strlen($tag), 1200);
                $head = (string) (preg_split('/<\/table/i', $ahead, 2)[0] ?? '');

                $out[] = [
                    'file' => $file,
                    'tag' => $tag,
                    /*
                     * THE NTH TABLE IN THE FILE, NOT A LINE NUMBER. The source these offsets are
                     * measured in has had its comments REMOVED, so a line computed here is off by
                     * every comment line above it -- `finance/index`'s second table reported as
                     * `:319` sits at a different line in the file, which sends a reader to
                     * unrelated markup to verify a correct finding. That is CLAUDE.md's stale
                     * citation hazard manufactured by the instrument itself, so the citation is a
                     * stable ordinal plus the tag.
                     */
                    'nth' => ++$index,
                    'shape' => preg_match('/<thead\b[^>]*>\s*<tr\b/i', $head) === 1 ? 'column' : 'definition',
                    'tokens' => self::classTokens($tag),
                    'datatableVehicle' => $datatableVehicle,
                ];
            }
        }

        return $out;
    }

    /**
     * PREMISE. The population is derived by walking a directory, so if the walk, the extension
     * filter or the `<table>` match breaks, this file finds nothing and every case passes.
     * Measured when written: 685 Blade files under `resources/views`, 59 of them holding at least
     * one `<table>`, 117 tables in total.
     */
    #[Test]
    public function the_population_is_the_whole_view_tree(): void
    {
        $files = self::viewFiles();

        $this->assertGreaterThan(500, count($files),
            'premise: only ' . count($files) . ' Blade files were found under resources/views, so '
            . 'the recursive walk has stopped working and this census covers almost nothing.');

        $tables = $this->tables();

        $this->assertGreaterThan(80, count($tables),
            'premise: only ' . count($tables) . ' tables were found, so the `<table>` match or the '
            . 'comment stripping has changed and the census is near-empty.');

        $shapes = array_count_values(array_column($tables, 'shape'));

        $this->assertGreaterThan(2, $shapes['definition'] ?? 0,
            'premise: the column/definition split found almost no definition tables, so the '
            . 'distinction this file asserts has collapsed into one bucket.');
    }

    /** Every exemption names a file that exists and holds a table, so the list cannot rot. */
    #[Test]
    public function every_exemption_still_names_a_file_with_a_table(): void
    {
        $withTables = array_unique(array_column($this->tables(), 'file'));

        foreach (self::EXEMPT as $file => $reason) {
            $this->assertFileExists(self::root() . '/' . $file,
                "exempt file `{$file}` no longer exists; delete the exemption.");

            $this->assertContains($file, $withTables,
                "exempt file `{$file}` no longer contains a table; delete the exemption.");

            $this->assertGreaterThan(25, strlen($reason),
                "the exemption for `{$file}` has no real reason written against it.");
        }
    }

    /** THE GATE. */
    #[Test]
    public function every_table_is_on_a_vehicle_or_declared(): void
    {
        $offenders = [];

        foreach ($this->tables() as $table) {
            if (array_key_exists($table['file'], self::EXEMPT)) {
                continue;
            }

            if ($table['datatableVehicle'] || in_array('ss-table', $table['tokens'], true)) {
                continue;
            }

            $offenders[] = sprintf('%s  (table #%d)  %s', $table['file'], $table['nth'], $table['tag']);
        }

        sort($offenders);

        $this->assertSame([], $offenders, count($offenders)
            . " table(s) are on NEITHER table system, so at 390px each is a sideways scroll where "
            . "its equivalent elsewhere in the product stacks into labelled cards. Put the card "
            . "body on `ss-dt-card-body` (datatable screens) or the table on `ss-table "
            . "ss-table--stack` (static markup), or declare the file in EXEMPT with a reason:\n  "
            . implode("\n  ", $offenders));
    }

    /**
     * A COLUMN table on `.ss-table` carries `--stack`, and a DEFINITION table does not.
     *
     * The second half is the one that needs a test: `labelTableCells()` reads a cell's label from
     * its COLUMN heading, so stacking a `<th scope="row">` label/value table produces cards of
     * unlabelled values. "Add `--stack` everywhere" is the obvious wrong fix and this refuses it.
     */
    #[Test]
    public function a_column_table_stacks_and_a_definition_table_does_not(): void
    {
        $wrongWay = [];

        foreach ($this->tables() as $table) {
            if (! in_array('ss-table', $table['tokens'], true)) {
                continue;
            }

            $stacks = in_array('ss-table--stack', $table['tokens'], true);

            if ($table['shape'] === 'definition' && $stacks) {
                $wrongWay[] = sprintf(
                    '%s  (table #%d)  a DEFINITION table -- no `<thead><tr>` for '
                    . '`labelTableCells()` to read -- carries `ss-table--stack`, so every stacked '
                    . 'cell would be an unlabelled value',
                    $table['file'],
                    $table['nth']
                );
            }
        }

        sort($wrongWay);

        $this->assertSame([], $wrongWay, implode("\n  ", $wrongWay));
    }
}
