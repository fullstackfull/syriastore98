<?php

namespace Tests\Feature\Merchant;

use App\Models\Product;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P2.5-TBL-RESIDUAL — the same slice, DRIVEN, in all four combinations.
 * =================================================================================================
 *
 * `MerchantResidualTablesUseDesignSystemTest` reads source. This renders. The difference is not
 * ceremonial: a class on a wrapper is only worth anything if the wrapper is still an ANCESTOR of
 * the table once Blade, `@include`s and the layout have had their way, and a source parse of one
 * file cannot see that. This asserts it against the real response body's parsed tree.
 *
 * THE FOUR COMBINATIONS ARE REAL ONES, and each leg carries its own premise so a combination that
 * silently collapses into the default says so instead of passing:
 *
 *   direction + language  `layouts/app.blade.php` derives `SITE_RTL` from the SIGNED-IN USER'S
 *                         `language`, not from `app()->getLocale()` — so the Arabic leg sets
 *                         `users.language = 'ar'`, and `dir="rtl"` plus `lang="ar"` are asserted
 *                         rather than assumed. A test that set only the locale would get
 *                         `dir="ltr"` from correct code and read it as a defect.
 *   theme                 `cust_darklayout` is a `Setting` row read through
 *                         `Utility::GetValueByName`, and the layout writes `data-ss-theme="dark"`
 *                         from it. The dark leg asserts the attribute is there and the light leg
 *                         asserts it is NOT, because `data-ss-theme` is set only in dark mode —
 *                         a fact this repository has already had to record twice, since
 *                         `[data-ss-theme="light"]` is inert.
 *
 * WHAT THE FOUR LEGS CAN AND CANNOT ESTABLISH, stated so nothing is over-claimed. They establish
 * that the markup, the classes and the ancestry are right in every combination, that the design
 * system's stylesheet is actually loaded on the page, and that no physical-direction literal
 * survives in the region. They do NOT measure composited colour: that needs a browser, and the
 * contrast of `.ss-table`/`.ss-dt-card-body` in both themes is already measured by
 * `DarkPageSurfaceTest` and the Wave-1/Wave-6 harnesses against the tokens these tables now use.
 * Human visual and linguistic acceptance is a separate state again and is not claimed anywhere.
 */
class MerchantResidualTablesRenderTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return list<array{0:string,1:bool,2:bool}> name, Arabic, dark */
    public static function combinations(): array
    {
        return [
            'en / ltr / light' => ['en', false, false],
            'en / ltr / dark' => ['en', false, true],
            'ar / rtl / light' => ['ar', true, false],
            'ar / rtl / dark' => ['ar', true, true],
        ];
    }

    /** @dataProvider combinations */
    public function test_the_dashboard_grid_is_in_the_datatable_system(string $language, bool $rtl, bool $dark): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Products');

        $merchant->language = $language;
        $merchant->save();

        if ($dark) {
            $this->darkMode($merchant);
        }

        Product::forceCreate([
            'name' => 'Residual Table Scarf',
            'slug' => 'residual-table-scarf-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'price' => 1234.5,
            'track_stock' => 0,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 5,
            'product_type' => null,
            'status' => 1,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        $body = $this->renderAsMerchant($merchant, '/dashboard', $rtl, $dark);

        // PREMISE: the block this slice changed is on the page at all. Without it every
        // assertion below would be about a page that does not contain the table.
        $this->assertStringContainsString('Residual Table Scarf', $body,
            'the Latest Products block is not rendering its row, so the assertions below would '
            . 'be measuring a page with no table in it');

        $this->assertTrue(
            $this->tableHasAncestorWithClass($body, 'ss-dt-card-body'),
            'the dashboard grid has no `.ss-dt-card-body` ancestor in the RENDERED tree, so '
            . 'P2.5-WAVE-1\'s rules do not reach it and `observeStackedTables()` does not select '
            . 'it — no phone stacking, no stated roles, no dark-mode row rule'
        );

        $this->assertStringContainsString('ss-dt-num', $body,
            'the price column lost its end-aligned tabular treatment');

        $this->assertStringNotContainsString('class="sort text-right"', $body,
            'the dashboard price heading is pinned to the physical right, so in Arabic it sits '
            . 'on the opposite edge from its own figures');
    }

    /** @dataProvider combinations */
    public function test_the_analytics_tables_are_in_the_design_systems_own_system(string $language, bool $rtl, bool $dark): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Reports');

        $merchant->language = $language;
        $merchant->save();

        if ($dark) {
            $this->darkMode($merchant);
        }

        /*
         * SEEDED, because every table on this screen sits behind an `@if` on having rows: a
         * merchant with no standing export and no traffic sees three absences, and an assertion
         * over that page passes for free. `forCurrentPrincipal()` keys on `getCurrentStore()` AND
         * `Auth::id()` together, and `recipient_email`/`store_id`/`created_by` are deliberately
         * NOT fillable (a fillable recipient would make the screen an authenticated mail relay),
         * so the row is forced rather than created.
         */
        \App\Models\AnalyticsReportSchedule::forceCreate([
            'name' => 'Weekly figures',
            'period_key' => 'this-month',
            'frequency' => 'weekly',
            'recipient_email' => $merchant->email,
            'is_active' => true,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'next_due_at' => now()->addDay(),
        ]);

        $body = $this->renderAsMerchant($merchant, '/analytics', $rtl, $dark);

        // PREMISE: at least one of this screen's three tables is rendered. Each is behind an
        // `@if` on having rows, so a screen with nothing to show has no table and would satisfy
        // an absence assertion for free.
        $this->assertStringContainsString('<table', $body,
            'the analytics screen rendered no table at all, so nothing below is being measured');

        foreach ($this->tableOpeningTags($body) as $tag) {
            $tokens = $this->classTokens($tag);

            $this->assertContains('ss-table', $tokens,
                'an analytics table is outside `.ss-table`, so it takes the vendored admin '
                . 'theme alone: an uppercase header in both languages and no dark-safe row rule');
            $this->assertContains('ss-table--stack', $tokens,
                'an analytics table is not stacked below 768px, so a merchant on a phone scrolls '
                . 'sideways through it — and it is outside observeStackedTables(), so the ARIA '
                . 'roles are never stated');
        }

        /*
         * EVERY table, not "the page holds the string somewhere". This screen renders up to three
         * tables and `resources/views/analytics/index.blade.php` has carried 2-3 live
         * `.ss-table-wrap` sites since the roster was written, so a whole-page
         * `assertStringContainsString` is satisfied by any ONE survivor: measured 2026-12-16,
         * `mutate-p25-tbl-residual.py` arm 9 strips the class from the `Scheduled exports`
         * wrapper and the old form of this assertion PASSED (4 passed, 50 assertions). The arm's
         * anchor had been dead since `premium-cards` re-indented the block, so the roster printed
         * "anchor occurs 0 times" rather than SURVIVED and the hole was never scored. Keyed on the
         * table's ANCESTRY, which is where the containing block actually comes from.
         */
        $this->assertSame([], $this->tablesWithoutAncestorClass($body, 'ss-table-wrap'),
            'a scroll wrapper lost `.ss-table-wrap`, so that table\'s visually hidden '
            . '`<caption>` resolves against a containing block OUTSIDE the scroller — the '
            . 'GAP-378 mechanism that pushed /platform/approvals sideways by 484px at 390px');
    }

    /**
     * P02-I3 residual — THE EMPTY STATE, DRIVEN, AND IN ARABIC.
     *
     * The same screen with NO schedule seeded. `P02-I3` is `VERIFIED COMPLETE` through
     * `dataTableEmptyState()`, which is wired into `buildDataTable()` and therefore reaches only
     * tables that go through `<x-datatable>` — so this screen, whose tables are hand-written, got
     * none of it and said `You have no scheduled exports.` and nothing about what to do, directly
     * above the form that does it.
     *
     * THE ARABIC LEG IS THE ONE THAT MATTERS HERE, and it is why this is a render test rather than
     * a source test: the new sentence has to reach the page TRANSLATED. A literal, or a key
     * missing from `ar.json`, renders English under `lang="ar"` while every source assertion
     * passes — which is exactly how nine strings on `/delivery-syria` survived.
     *
     * @dataProvider combinations
     */
    public function test_the_analytics_empty_state_says_what_to_do_next(string $language, bool $rtl, bool $dark): void
    {
        [$merchant] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Reports');

        $merchant->language = $language;
        $merchant->save();

        if ($dark) {
            $this->darkMode($merchant);
        }

        $body = $this->renderAsMerchant($merchant, '/analytics', $rtl, $dark);

        $this->assertStringContainsString('ss-empty', $body,
            'the scheduled-exports panel has no `<x-ss.empty>` on a screen with no schedules, so '
            . 'its empty branch is hand-written markup again');

        // The NEXT STEP, in the language of the leg. `__()` is re-resolved here against the locale
        // `renderAsMerchant()` has just set, so this asserts the rendered string and not a
        // hard-coded English one.
        $this->assertStringContainsString(
            e(__('Use the form below to have this report e-mailed to you on a schedule.')),
            $body,
            'the empty state does not say what to do next in this language. In the Arabic leg '
            . 'that means the key is missing from `ar.json` and the page is showing English'
        );

        if ($rtl) {
            // PREMISE FOR THE ARABIC LEG: the sentence really is Arabic rather than the key
            // falling back. A key present in `ar.json` whose VALUE is the English string passes
            // every existence check and renders English.
            $this->assertNotSame(
                'Use the form below to have this report e-mailed to you on a schedule.',
                __('Use the form below to have this report e-mailed to you on a schedule.'),
                'premise: the Arabic value for this key is the English string'
            );
        }
    }

    /**
     * `P05-16`. THE STOCK SCREEN'S OWN EXPLANATORY COPY, IN THE LANGUAGE OF THE LEG.
     *
     * This is the render-level evidence for the find that `PanelSurfaceTranslationCensusTest`
     * was built on: SIXTEEN of `inventory/index.blade.php`'s twenty `__()` strings had no
     * `ar.json` entry, so the whole explanation of what the three stock figures mean -- on the
     * screen a merchant uses to decide what to reorder -- rendered in English under `lang="ar"`.
     * No glob in `ArabicUiCoverageTest::SURFACES` matched the directory, so nothing could say so.
     *
     * A source census proves the KEY is present. Only a render proves the merchant sees Arabic,
     * which is why the Arabic legs additionally refuse the identity translation: a key whose value
     * is its own English string satisfies every existence check and puts English on the page.
     *
     * @dataProvider combinations
     */
    public function test_the_stock_screen_explains_itself_in_the_language_of_the_leg(string $language, bool $rtl, bool $dark): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Products');

        $merchant->language = $language;
        $merchant->save();

        if ($dark) {
            $this->darkMode($merchant);
        }

        /*
         * A PRODUCT IS SEEDED, AND THE FIRST DRAFT OF THIS CASE DID NOT SEED ONE -- which is worth
         * recording, because it failed in the direction that teaches something. Two of the three
         * sentences render whatever the catalogue holds; the table's `<caption>` and the footnote
         * about when stock is taken are inside `@if (count($products) > 0)`, so with an empty
         * catalogue the screen renders its empty state and those two keys are simply not on the
         * page. Measured: `ABSENT` for both, `PRESENT` for the other two, on a 200 with 63,968
         * bytes of real screen. An assertion written against the empty state would have passed
         * for the wrong reason on the half of the copy that only a merchant with stock ever reads.
         */
        Product::forceCreate([
            'name' => 'Inventory Copy Probe',
            'slug' => 'inventory-copy-probe-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'price' => 10.0,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 7,
            'product_type' => null,
            'status' => 1,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        $body = $this->renderAsMerchant($merchant, '/inventory', $rtl, $dark);

        $this->assertStringContainsString('Inventory Copy Probe', $body,
            'premise: the seeded product is not on the screen, so the table branch did not render '
            . 'and two of the sentences below cannot be there whatever the language files say');

        /*
         * FOUR STRINGS, ONE FROM EACH PLACE THE COPY LIVES: the lead paragraph, the warehouse
         * pointer, the table's visually-hidden caption and the footnote under it.
         */
        $sentences = [
            'What you hold, what is already promised to orders, and what is actually left to sell. Nothing on this screen changes a stock figure.',
            'This screen answers how many units you have. For where those units sit, see your warehouses.',
            'Stock is taken from your recorded figure when an order is confirmed, not when a shopper adds something to their basket. So "on hand" is your recorded stock plus whatever is still waiting to go out.',
            'Stock levels, product by product',
        ];

        foreach ($sentences as $sentence) {
            $this->assertStringContainsString(e(__($sentence)), $body, sprintf(
                'the stock screen does not carry this sentence in %s. In the Arabic leg that '
                . "means the key is absent from `ar.json` and the merchant is reading English on "
                . 'a screen about their own stock: %s',
                $language,
                $this->firstWords($sentence)
            ));

            if ($rtl) {
                $this->assertNotSame($sentence, __($sentence), sprintf(
                    'premise: the Arabic value for this key IS the English string, so the page '
                    . 'renders English while every existence check passes: %s',
                    $this->firstWords($sentence)
                ));
            }
        }
    }

    private function firstWords(string $sentence): string
    {
        return mb_substr($sentence, 0, 48) . '...';
    }

    // =============================================================================================
    //  THE LEGS
    // =============================================================================================

    private function darkMode(\App\Models\User $merchant): void
    {
        /*
         * BOTH KEYS, because the layout asks TWO different questions and they read two different
         * columns. `Utility::GetValueByName('cust_darklayout')` filters on `store_id`; the
         * `$setting` array the layout then reads comes from `getAdminAllSetting()`, which plucks
         * by `created_by`. A row carrying only one of the two makes the layout take its
         * "unset, so off" branch and the dark leg renders light — which is what the first run of
         * this file measured.
         */
        Setting::forceCreate([
            'name' => 'cust_darklayout',
            'value' => 'on',
            'created_by' => $merchant->creatorId(),
            'store_id' => $merchant->current_store,
        ]);

        // `Setting` is one of the Cachable models, and `getAdminAllSetting()` additionally caches
        // the operator row under `admin_details`. A fixture written after a warm read is invisible
        // to the request otherwise, which is three measured false readings in this repository.
        \Illuminate\Support\Facades\Cache::forget('admin_details');
        (new Setting)->flushCache();
    }

    private function renderAsMerchant(\App\Models\User $merchant, string $path, bool $rtl, bool $dark): string
    {
        $locale = $rtl ? 'ar' : 'en';

        // `SetLocate` re-reads the language from the session each request, so the session value is
        // what decides the render; the second `setLocale` is for the assertions that follow.
        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => $locale])
            ->get($path);

        app()->setLocale($locale);

        $this->assertSame(200, $response->getStatusCode(),
            "premise: {$path} answered " . $response->getStatusCode() . ' rather than 200, so '
            . 'this combination measures an error page');

        $body = (string) $response->getContent();

        // PREMISE PER LEG — a combination that collapsed into the default must say so.
        if ($rtl) {
            $this->assertStringContainsString('dir="rtl"', $body,
                'premise: the Arabic leg rendered LTR. `SITE_RTL` comes from the signed-in '
                . "user's `language`, so this leg is not actually the Arabic one");
            $this->assertStringContainsString('lang="ar"', $body, 'premise: the Arabic leg is not Arabic');
        } else {
            $this->assertStringContainsString('dir="ltr"', $body, 'premise: the English leg is not LTR');
        }

        if ($dark) {
            $this->assertStringContainsString('data-ss-theme="dark"', $body,
                'premise: the dark leg rendered light, so the `cust_darklayout` fixture did not '
                . 'reach the request — check the model cache rather than the markup');
        } else {
            $this->assertStringNotContainsString('data-ss-theme="dark"', $body,
                'premise: the light leg rendered dark, so the two legs are the same render');
        }

        // PREMISE: the sheet that owns every class this slice relies on is actually loaded. All of
        // it is scoped, so an unloaded stylesheet makes every class above a no-op.
        $this->assertStringContainsString('store-syria-ds.css', $body,
            'premise: the design system stylesheet is not linked on this page, so `.ss-table` and '
            . '`.ss-dt-card-body` resolve to nothing and the classes are decoration');

        return $body;
    }

    // =============================================================================================
    //  HELPERS
    // =============================================================================================

    /** @return list<string> */
    private function tableOpeningTags(string $html): array
    {
        preg_match_all('/<table\b[^>]*>/i', $html, $m);

        return $m[0];
    }

    /** @return list<string> */
    private function classTokens(string $tag): array
    {
        if (! preg_match('/\bclass="([^"]*)"/i', $tag, $m)) {
            return [];
        }

        return preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Every table whose ANCESTRY does not carry $class, named by its caption.
     *
     * The sibling above answers "does SOME table have it", which is the right question for a
     * screen with one table and the wrong one for a screen with three — see the call site.
     *
     * @return list<string>
     */
    private function tablesWithoutAncestorClass(string $html, string $class): array
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        // The encoding hint keeps an Arabic caption legible in the failure message; without it
        // `loadHTML()` assumes ISO-8859-1 and the offender arrives as mojibake.
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        $offenders = [];

        foreach (iterator_to_array($dom->getElementsByTagName('table')) as $table) {
            $wrapped = false;

            for ($node = $table->parentNode; $node !== null; $node = $node->parentNode) {
                if ($node instanceof \DOMElement
                    && in_array($class, preg_split('/\s+/', trim((string) $node->getAttribute('class'))) ?: [], true)) {
                    $wrapped = true;
                    break;
                }
            }

            if ($wrapped) {
                continue;
            }

            $caption = $table->getElementsByTagName('caption')->item(0);
            $named = $caption === null ? '' : trim((string) $caption->textContent);

            $offenders[] = $named !== ''
                ? $named
                : '<table class="' . $table->getAttribute('class') . '">';
        }

        return $offenders;
    }

    private function tableHasAncestorWithClass(string $html, string $class): bool
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();

        foreach (iterator_to_array($dom->getElementsByTagName('table')) as $table) {
            for ($node = $table->parentNode; $node !== null; $node = $node->parentNode) {
                if ($node instanceof \DOMElement
                    && in_array($class, preg_split('/\s+/', trim((string) $node->getAttribute('class'))) ?: [], true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
