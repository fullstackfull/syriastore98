<?php

namespace Tests\Unit\Catalogue;

use App\Services\ProductCollectionResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `PRD-006` — THE ONE CALL A STOREFRONT VIEW MAKES, AND THE THEME RULE BEHIND IT.
 * =================================================================================================
 *
 *     PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
 *              Manual and smart product collections, linked to themes
 *
 * `tests/Feature/Storefront/ProductCollectionStorefrontSlotTest` drives the real pages. This file
 * is the pure half, and it exists for two properties that a page render cannot show:
 *
 * 1. **A PAGE WITH NO `$store` ASKS FOR NOTHING AT ALL.** The partial is included by five
 *    templates and reads `$store ?? null`. Every production path has the row
 *    `ViewServiceProvider`'s composer resolved — but a console render, a cached fragment or a view
 *    name matching those patterns from an unexpected route does not, which is the exact hazard
 *    that composer's own guard records answering 500 on four pages. {@see test_a_page_with_no_store_asks_for_nothing()}
 *    measures it with the QUERY LOG, because "it returned `[]`" is also what a query that found
 *    nothing returns: a placement lookup with a null store would not be a wrong answer, it would
 *    be an unscoped read on a public page.
 *
 * 2. **THE THEME RULE IS A FOURTH COPY OF SOMETHING AND THEREFORE HAS TO BE CHECKED.** `theme_id`
 *    or else `config('theme.active')` is already written out in `ViewServiceProvider`'s composer,
 *    in the theme middleware and in `getThemeSetting()`. `CLAUDE.md`'s standing lesson is that a
 *    duplicated rule is only safe if something checks it, so the copy behind
 *    {@see ProductCollectionResolver::renderedTheme()} is asserted here against the rendered
 *    pages' own behaviour, in both directions.
 */
class ProductCollectionStorefrontEntryTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    // =============================================================================================
    // a page with no store
    // =============================================================================================

    #[Test]
    public function test_a_page_with_no_store_asks_for_nothing(): void
    {
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        foreach ([null, '', 'cs-shop', 7, (object) [], (object) ['id' => 0], (object) ['id' => null]] as $notAStore) {
            $this->assertSame([],
                ProductCollectionResolver::slotContentFor($notAStore, 'home_featured'),
                var_export($notAStore, true) . ' was accepted as a store.');
        }

        $queries = DB::connection()->getQueryLog();

        DB::connection()->disableQueryLog();

        $this->assertSame([], array_column($queries, 'query'),
            'a page with no resolved store ran a placement query anyway. `ProductCollection` and '
            . '`ProductCollectionPlacement` add NO scope predicate for any principal, so a lookup '
            . 'with no store is an unscoped read on an anonymous public page — and "it returned '
            . 'an empty list" is what such a read returns too.');
    }

    // =============================================================================================
    // the theme rule — the fourth copy
    // =============================================================================================

    #[Test]
    public function test_a_store_with_a_theme_resolves_that_theme(): void
    {
        foreach (['stylique', 'greentic', 'techzonix'] as $theme) {
            $this->assertSame($theme,
                ProductCollectionResolver::renderedTheme((object) ['theme_id' => $theme]),
                'a merchant\'s stored choice was overridden by the default, so a placement made '
                . 'for their theme would never be found.');
        }
    }

    #[Test]
    public function test_a_store_with_no_theme_resolves_the_configured_default(): void
    {
        $default = (string) config('theme.active', 'stylique');

        $this->assertNotSame('', $default,
            'premise: there is no configured default, so this case cannot separate the two '
            . 'readings');

        foreach ([
            'the empty string, which is what the NOT NULL column holds' => (object) ['theme_id' => ''],
            'whitespace' => (object) ['theme_id' => '   '],
            'no column at all' => (object) [],
            'not a store' => null,
        ] as $case => $store) {
            $this->assertSame($default, ProductCollectionResolver::renderedTheme($store), $case
                . ': the theme resolved to something other than the configured default, so a '
                . 'placement lookup would disagree with the page that renders its products.');
        }
    }

    #[Test]
    public function test_the_rule_matches_the_one_the_page_renderer_uses(): void
    {
        /*
         * THE SAME EXPRESSION, READ OUT OF `ViewServiceProvider` RATHER THAN RESTATED. The composer
         * is the renderer: whatever it sets `$currentTheme` to is the theme whose `main_file` and
         * whose asset URLs the page uses, so that is the theme a placement must be keyed on. A
         * census over its source is the only instrument that notices the two drifting apart,
         * because nothing else compares them.
         *
         * Comments stripped: this slice added prose naming `config('theme.active')` to that file's
         * neighbourhood, and `CLAUDE.md` records eight censuses satisfied or broken by prose about
         * the thing they measure.
         */
        $source = $this->sourceWithoutComments(
            dirname(__DIR__, 3) . '/app/Providers/ViewServiceProvider.php'
        );

        $this->assertStringContainsString("config('theme.active')", $source,
            'the page renderer no longer falls back to the configured default, so '
            . '`renderedTheme()` is now a rule of its own rather than a copy of the renderer\'s. '
            . 'Re-read both before changing either.');
        $this->assertStringContainsString('$store->theme_id', $source,
            'the page renderer no longer reads the merchant\'s stored choice.');
    }
}
