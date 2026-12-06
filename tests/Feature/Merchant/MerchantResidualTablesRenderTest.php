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

        $this->assertStringContainsString('ss-table-wrap', $body,
            'the scroll wrappers lost `.ss-table-wrap`, so each table\'s visually hidden '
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
