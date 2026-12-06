<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\Support\Storefront\ThemeViewFinderMemo;
use Tests\TestCase;

/**
 * THE RATCHET FOR THE VIEW FINDER MEMO: A TEST THAT RENDERS TWO THEMES MUST NOT MEASURE ONE.
 * =================================================================================================
 *
 * WHAT WENT WRONG, AND WHY A HELPER WAS NOT ENOUGH. A mutation that removed greentic's collection
 * slot from greentic's own `main_file.blade.php` SURVIVED: the greentic store's home page still
 * rendered the slot, because the page was rendering **stylique's** `main_file.blade.php`.
 * `Qirolab\Theme\Theme::set()` prepends `themes/<theme>/views` with
 * `Illuminate\View\FileViewFinder::prependLocation()`, and that finder memoises every resolved
 * view name without clearing the memo when its paths change. One PHPUnit test METHOD serves every
 * request from one application instance, so the first theme to resolve a name owns it for the rest
 * of the method. `ProductCollectionStorefrontSlotTest::page()` now flushes the memo — but a helper
 * in one file protects one file, and the finding is a claim about every storefront test in the
 * repository. This file is the part that cannot be forgotten by the next author.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GUARD IS IN `Tests\TestCase`, NOT IN A TRAIT A TEST HAS TO REMEMBER TO USE
 * -------------------------------------------------------------------------------------------------
 *
 * `setUp()` installs a wildcard view composer that records, for every theme-overridable view
 * rendered, the file it resolved to and the theme that was active at the time; `tearDown()` fails
 * the test when those disagree. The shape and the position are `StrayOutboundCall`'s, which is the
 * precedent in this file for a global teardown guard that fails loudly: a test cannot opt out, and
 * a test that never renders a storefront page never notices it is there.
 *
 * WHY THE TRIGGER IS THE MISMATCH AND NOT "TWO THEMES RENDERED". Rendering two themes is the
 * cause; serving theme A's file while theme B is active is the effect, and only the effect is a
 * defect. Keying on the effect means a method that flushes between renders passes without having
 * to declare that it did, and a method that renders two themes which share no view name is not
 * accused of anything. The trigger is not weaker here: all three themes carry their own
 * `front_end/layouts/app.blade.php`, so any method that genuinely renders two themes' storefront
 * pages without flushing trips it. {@see test_two_themes_without_a_flush_render_the_wrong_one()}
 * measures exactly that, through real page requests.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **THE DEFECT IS PROVED FROM THE RENDERED HTML, NOT FROM THE DETECTOR'S OPINION.** Each theme's
 *    layout carries a string the other two do not, and the second theme's page is asserted to
 *    carry the FIRST theme's marker and not its own. A detector asserted only against itself would
 *    pass with the mechanism imagined.
 * 2. **THE MARKERS ARE PROVED TO DISCRIMINATE.** {@see test_premise_each_layout_marker_is_unique()}
 *    reads the three layout sources, so a later edit that gives two themes the same marker fails
 *    here rather than making case 1 vacuous.
 * 3. **BOTH DIRECTIONS.** The same two renders with `flush()` between them are asserted to render
 *    each theme's own layout AND to leave the guard silent. Without that half, a detector that
 *    always complains would pass.
 * 4. **THE PAGE DOES NOT LOOK WRONG, AND THAT IS ASSERTED.** The layouts build their stylesheet
 *    URLs from `$currentTheme`, which the view composer sets from the route's store — so the
 *    mis-rendered page still links `themes/techzonix/assets/...` while rendering greentic's
 *    layout file. {@see test_the_mis_rendered_page_still_names_the_right_theme_in_its_assets()}
 *    pins the reason this went unnoticed for as long as it did.
 * 5. **THE ESCAPE HATCH IS CENSUSED.** `ThemeViewFinderMemo::forget()` exists because this file
 *    must trip the guard on purpose. A second caller anywhere in `tests/` would be a test turning
 *    the guard off for itself, so {@see test_the_escape_hatch_has_exactly_one_caller()} counts them.
 */
final class ThemeViewFinderMemoGuardTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * A STRING EACH THEME'S LAYOUT HAS AND THE OTHER TWO DO NOT.
     *
     * Chosen by differencing the three `front_end/layouts/app.blade.php` sources and checked by
     * {@see test_premise_each_layout_marker_is_unique()}. All three are real markup rather than
     * Blade comments, so they reach the response body.
     */
    private const LAYOUT_MARKER = [
        'greentic' => '<!-- Then load Select2 -->',
        'stylique' => '<style id="store-custom-css">',
        'techzonix' => "'accordion-down': 'accordion-down 0.2s ease-out'",
    ];

    // =============================================================================================
    // the premise: the markers really discriminate between the three layouts
    // =============================================================================================

    #[Test]
    public function test_premise_each_layout_marker_is_unique(): void
    {
        foreach (self::LAYOUT_MARKER as $theme => $marker) {
            foreach (array_keys(self::LAYOUT_MARKER) as $other) {
                $source = file_get_contents(base_path("themes/{$other}/views/front_end/layouts/app.blade.php"));

                $this->assertSame(
                    $theme === $other,
                    str_contains((string) $source, $marker),
                    "`{$marker}` should appear in {$theme}'s layout and in no other; {$other}'s "
                    . 'layout disagrees. The markers no longer discriminate, which would make the '
                    . 'wrong-theme cases in this file vacuous.'
                );
            }
        }
    }

    // =============================================================================================
    // the defect, measured from the rendered page
    // =============================================================================================

    #[Test]
    public function test_two_themes_without_a_flush_render_the_wrong_one(): void
    {
        [$greentic, $techzonix] = $this->twoStores();

        $first = $this->home($greentic);
        $second = $this->home($techzonix);

        $this->assertStringContainsString(self::LAYOUT_MARKER['greentic'], $first,
            'premise: the greentic store rendered greentic`s layout.');

        $this->assertStringContainsString(
            self::LAYOUT_MARKER['greentic'],
            $second,
            'THE DEFECT: the techzonix store`s home page rendered greentic`s layout file, because '
            . 'the view finder memo still answers `front_end.layouts.app` with the first theme that '
            . 'resolved it in this process.'
        );
        $this->assertStringNotContainsString(self::LAYOUT_MARKER['techzonix'], $second,
            'the techzonix layout did not render at all, which is the other half of the same fact.');

        // AND THE GUARD SAYS SO. Read before `forget()`, which is what keeps this method from
        // failing its own teardown.
        $reported = ThemeViewFinderMemo::describeMismatches(__METHOD__);

        $this->assertNotNull($reported, 'the guard did not notice a mismatch it should have reported.');
        $this->assertStringContainsString('front_end.layouts.app', (string) $reported);
        $this->assertStringContainsString('techzonix', (string) $reported);
        $this->assertStringContainsString('getFinder()->flush()', (string) $reported,
            'the failure text must say how to fix the test, or the next author only learns that '
            . 'something is wrong.');

        ThemeViewFinderMemo::forget();
    }

    #[Test]
    public function test_the_mis_rendered_page_still_names_the_right_theme_in_its_assets(): void
    {
        [$greentic, $techzonix] = $this->twoStores();

        $this->home($greentic);
        $second = $this->home($techzonix);

        // WHY NOBODY SAW THIS. The layout builds its own stylesheet URLs from `$currentTheme`,
        // which `ViewServiceProvider`'s composer sets from the ROUTE's store -- not from the file
        // that is rendering. So the mis-rendered page names the right theme in every asset URL
        // while every line of markup around them comes from another theme's file.
        $this->assertStringContainsString('themes/techzonix/assets/css/main-style.css', $second,
            'the page claims techzonix in its assets...');
        $this->assertStringContainsString(self::LAYOUT_MARKER['greentic'], $second,
            '...while rendering greentic`s layout. A test keyed on the asset URL would read clean.');

        ThemeViewFinderMemo::forget();
    }

    // =============================================================================================
    // the remedy, and the guard's silence when it is applied
    // =============================================================================================

    #[Test]
    public function test_a_flush_between_the_renders_gives_each_theme_its_own_layout(): void
    {
        [$greentic, $techzonix] = $this->twoStores();

        $first = $this->home($greentic);
        $this->app['view']->getFinder()->flush();
        $second = $this->home($techzonix);

        $this->assertStringContainsString(self::LAYOUT_MARKER['greentic'], $first);
        $this->assertStringContainsString(self::LAYOUT_MARKER['techzonix'], $second);
        $this->assertStringNotContainsString(self::LAYOUT_MARKER['greentic'], $second);

        $this->assertNull(ThemeViewFinderMemo::describeMismatches(__METHOD__),
            'the guard complained about a test that flushed the memo, which would make it a '
            . 'nuisance rather than a ratchet.');

        $this->assertSame(['greentic', 'techzonix'], ThemeViewFinderMemo::themesThatRendered(),
            'premise: this method really did render two themes, so the silence above is silence '
            . 'about two renders and not about one.');
    }

    #[Test]
    public function test_one_theme_rendered_twice_is_never_reported(): void
    {
        [$greentic] = $this->twoStores();

        $this->home($greentic);
        $this->home($greentic);

        $this->assertNull(ThemeViewFinderMemo::describeMismatches(__METHOD__));
        $this->assertSame(['greentic'], ThemeViewFinderMemo::themesThatRendered());
    }

    // =============================================================================================
    // the guard is wired into the base test case, and its escape hatch has one caller
    // =============================================================================================

    #[Test]
    public function test_the_base_test_case_installs_the_guard_and_fails_on_a_mismatch(): void
    {
        $code = $this->sourceWithoutComments('tests/TestCase.php');

        $this->assertStringContainsString('ThemeViewFinderMemo::watch($this->app)', $code,
            'nothing records the resolutions, so no test can be failed for a mismatch.');
        $this->assertStringContainsString('ThemeViewFinderMemo::describeMismatches(', $code,
            'nothing reads the recording.');
        $this->assertMatchesRegularExpression('/\$wrongTheme !== null[^;]*\)\s*\{\s*self::fail\(\$wrongTheme\);/s', $code,
            'the recording is read and not acted on: a guard that returns a string nobody fails on '
            . 'is a helper again. Comments are stripped before this assertion, so prose about the '
            . 'guard cannot satisfy it.');
    }

    #[Test]
    public function test_the_escape_hatch_has_exactly_one_caller(): void
    {
        $callers = [];

        foreach ($this->testTreeFiles() as $path) {
            $code = $this->sourceWithoutComments($path);
            $count = preg_match_all('/ThemeViewFinderMemo::forget\(|self::forget\(/', $code);

            /* THE DECLARATION IS NOT A CALLER, and reading this before running it is the reason the
               expectation below is one entry rather than two: `public static function forget()`
               matches neither spelling, so `ThemeViewFinderMemo.php` contributes 0 -- and its
               docblock mention of `ThemeViewFinderMemo::forget()` is stripped with the comments. */

            if ($count > 0) {
                $callers[$path] = $count;
            }
        }

        $this->assertSame(
            ['tests/Feature/Storefront/ThemeViewFinderMemoGuardTest.php' => 2],
            $callers,
            'The escape hatch discards what the guard recorded, so a new caller is a '
            . 'test switching the guard off for itself. The two expected calls are the two cases '
            . 'in this file that trip the guard on purpose. If a new test '
            . 'legitimately needs to render two themes, it flushes the memo -- it does not discard '
            . 'the evidence. (This message deliberately does not spell the call: comments are '
            . 'stripped before the count above, but STRING LITERALS ARE NOT, so prose naming the '
            . 'thing being counted would be counted -- the census-reads-its-own-text trap one step '
            . 'along from the comment one.)'
        );
    }

    // =============================================================================================
    // fixtures
    // =============================================================================================

    /**
     * TWO STORES, TWO THEMES, each one a theme that really exists on disk.
     *
     * @return array{0: Store, 1: Store}
     */
    private function twoStores(): array
    {
        return [
            $this->storeOn('greentic', 'memo-greentic'),
            $this->storeOn('techzonix', 'memo-techzonix'),
        ];
    }

    private function storeOn(string $theme, string $slug): Store
    {
        $owner = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => $theme,
            'created_by' => $owner->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        /* A PRODUCT, BECAUSE THE PRODUCT CARD IS PART OF THE BLAST RADIUS. All three themes carry
           their own `components/product-card.blade.php`, so a store with an empty catalogue would
           exercise the layout and the header and leave the card -- the view a listing page renders
           most of -- out of the measurement. */
        $category = Category::forceCreate([
            'name' => 'Memo Category ' . $slug,
            'slug' => 'memo-category-' . $slug,
            'store_id' => $store->id,
            'status' => 1,
        ]);

        Product::forceCreate([
            'name' => 'Memo Laurel Soap',
            'slug' => 'memo-laurel-soap-' . $slug,
            'price' => 40.00,
            'product_stock' => 5,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $owner->id,
        ]);

        return $store;
    }

    /** The store's home page, deliberately WITHOUT a flush: each case says what it wants. */
    private function home(Store $store): string
    {
        $response = $this->get('/' . $store->slug . '/home');

        $this->assertSame(200, $response->getStatusCode(),
            $store->slug . '/home did not render (HTTP ' . $response->getStatusCode() . ').');

        return (string) $response->getContent();
    }

    /** @return list<string> */
    private function testTreeFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/tests'));

        foreach ($walk as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        sort($files);

        return $files;
    }
}
