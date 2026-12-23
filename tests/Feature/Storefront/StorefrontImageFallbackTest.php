<?php

namespace Tests\Feature\Storefront;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PHASE 03 M0 — the storefront must never hand the browser `<img src="">`.
 *
 * MEASURED on `damascus-textiles/home` before this change: 83 `<img>` elements, 60 broken, and
 * every one of those sixty had an EMPTY src. Not a wrong path, not a 404 — an empty string, which
 * every browser draws as a broken-image icon.
 *
 * The dev fixture explains the COUNT (30 of 32 products had no uploaded picture); it does not
 * explain the BEHAVIOUR. `get_file()` takes a stored path and returns a URL, and given nothing it
 * correctly returns nothing — its own `catch` returns `''` too. Callers that care already guard
 * the INPUT; the storefront's product, category and brand images never got that guard. A real
 * merchant mid-upload saw the same page.
 *
 * After: 0 broken, 0 empty, on both tenants.
 *
 * THE FIX IS NOT A CHANGE TO `get_file()`, and that was checked rather than assumed: no caller
 * anywhere tests its RESULT for emptiness, so returning a placeholder from it would have broken
 * nothing — and would still have been wrong, because it serves avatars, invoices, logos and
 * e-mail attachments, and a product placeholder is the right answer for one of those.
 */
class StorefrontImageFallbackTest extends TestCase
{
    use RefreshDatabase;

    /* =================================================================================
     * The helper
     * ================================================================================= */

    /** @return array<string, array{0: mixed}> */
    public static function emptyish(): array
    {
        return [
            'empty string' => [''],
            'null' => [null],
            'whitespace' => ['   '],
            'not a string' => [[]],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('emptyish')]
    public function test_storefront_image_never_returns_an_empty_url(mixed $path): void
    {
        $url = storefront_image($path);

        $this->assertNotSame('', trim($url),
            'storefront_image() returned an empty string, which reaches the browser as src="".');
        $this->assertStringContainsString('product-placeholder', $url);
    }

    /**
     * `get_file()` returns '' from its own `catch` as well as for an empty argument, so the helper
     * re-checks the RESULT. A stored path that exists but cannot be resolved must still not reach
     * the browser as an empty src.
     */
    #[Test]
    public function test_a_path_that_cannot_be_resolved_still_yields_a_placeholder(): void
    {
        $url = storefront_image('uploads/definitely/not/here-p3.png');

        $this->assertNotSame('', trim($url));
    }

    #[Test]
    public function test_a_real_path_is_passed_through_unchanged(): void
    {
        $url = storefront_image('uploads/1/p2dev/swatch-a.png');

        $this->assertStringContainsString('uploads/1/p2dev/swatch-a.png', $url);
        $this->assertStringNotContainsString('placeholder', $url,
            'A product WITH a picture must show its own picture, not the placeholder.');
    }

    /** An avatar takes the avatar placeholder. A person is not a product. */
    #[Test]
    public function test_the_fallback_is_choosable_so_an_avatar_is_not_a_product(): void
    {
        $this->assertStringContainsString(
            'avatar-placeholder',
            storefront_image('', 'images/avatar-placeholder.svg')
        );
    }

    /* =================================================================================
     * The assets, because a fallback that cannot resolve is not a fallback
     * ================================================================================= */

    /**
     * Both placeholders are committed under `public/` on purpose. `.gitignore` carries
     * `/storage/*`, and `public/storage` is a TRACKED REGULAR FILE holding the vendor's build path
     * rather than a symlink — so anything under `/storage/…` is unreachable from a clone. The
     * Phase 2.5 avatar placeholder exists for the same reason.
     */
    #[Test]
    public function test_both_placeholder_assets_exist_and_are_not_under_storage(): void
    {
        foreach (['images/product-placeholder.png', 'images/avatar-placeholder.svg'] as $asset) {
            $this->assertFileExists(public_path($asset),
                "{$asset} is gone, so the fallback it backs resolves to nothing.");
            $this->assertStringNotContainsString('storage/', $asset,
                'A placeholder under /storage/ cannot resolve from a clone.');
        }
    }

    /* =================================================================================
     * The call sites
     * ================================================================================= */

    /**
     * Every MERCHANT-OWNED picture on the storefront — a product cover, a category image or icon,
     * a brand logo, a blog cover, a cart line, a wishlist line, a customer avatar — goes through
     * the helper. Theme-setting images (logo, favicon, offer banners) are deliberately NOT
     * converted: they carry their own configured defaults, and replacing those with a product
     * placeholder would override a merchant's branding.
     *
     * THE LIST IS DERIVED, NOT WRITTEN.  `P03-A-03`, 2026-12-13.
     * =============================================================================================
     *
     * It used to name ELEVEN views by hand. The four storefront view trees carry an `<img>` in
     * forty-odd, and everything off the list was unmeasured — so the defect this census exists to
     * prevent was still live on four surfaces when the census was green:
     *
     *     cart-list / cart-list-sidebar / checkout-cart-list   get_file($product->image)
     *     order_list_filter                                    get_file($product['image'])
     *     common/wish_list                                     get_file($wishlist->ProductData->…)
     *     partials/complement-rail                             get_file($ssSuggestedProduct->…)
     *     components/product-card                              get_file($product->cover_image_path)
     *
     * The last of those is the FOURTH copy of the product card. Its three theme siblings were on
     * the hand-written list and all three were converted; this copy carried a literal entry of the
     * `$bare` array below and was invisible because the provider named the theme copies by path.
     * CLAUDE.md §3: *"a list of dangerous spellings is always short by the one nobody thought
     * of"* — and one level out, so is a hand-written list of the places you look for them.
     *
     * Walking the trees means a NEW storefront view is measured the day it is added, which is the
     * only property that makes a census of this shape worth having.
     *
     * @return array<string, array{0: string}>
     */
    public static function storefrontViews(): array
    {
        $views = [];

        foreach (self::storefrontViewTrees() as $tree) {
            $directory = self::repositoryRoot() . '/' . $tree;
            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                $relative = str_replace(self::repositoryRoot() . DIRECTORY_SEPARATOR, '', $file->getPathname());
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);

                if (! str_contains((string) file_get_contents($file->getPathname()), '<img')) {
                    continue;
                }

                $views[$relative] = [$relative];
            }
        }

        ksort($views);

        return $views;
    }

    /**
     * THE REPOSITORY ROOT WITHOUT THE CONTAINER.
     *
     * A static data provider runs BEFORE the application is booted, so `base_path()` there is
     * `Container::basePath()` and fatals. `dirname(__DIR__, 3)` is also the pattern this project
     * uses wherever a test must not depend on `Application::inferBasePath()`, which follows a
     * worktree's `vendor` symlink and answers the WRONG checkout.
     */
    private static function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** The four trees that render a storefront page: the three themes and the shared fallback. */
    private static function storefrontViewTrees(): array
    {
        return [
            'resources/views/front_end',
            'resources/views/components',
            'themes/stylique/views',
            'themes/techzonix/views',
            'themes/greentic/views',
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('storefrontViews')]
    public function test_no_merchant_owned_picture_is_rendered_with_a_bare_get_file(string $view): void
    {
        $path = self::repositoryRoot() . '/' . $view;
        $this->assertFileExists($path);
        $blade = file_get_contents($path);

        // The expressions that are empty in real data. A bare get_file() on any of them is the
        // defect coming back.
        $bare = [
            'get_file($product->cover_image_path)',
            'get_file($products->cover_image_path)',
            'get_file($item->cover_image_path)',
            // The product page's own gallery: a picture row whose file could not be found [R06, 2026-12-22].
            'get_file($item->image_path)',
            'get_file($blog->cover_image_path)',
            'get_file($category->image_path)',
            'get_file($category->icon_path)',
            'get_file($brand->logo)',
            'get_file($review->avatar)',
            // P03-A-03, 2026-12-13 — the five the hand-written view list hid. The cart's own
            // spelling is the one worth reading twice: `ApiController::cart_list()` falls back to
            // a SINGLE SPACE, not an empty string, so `get_file()` skips its `empty($path)` early
            // return and builds a URL for the path `' '`. Not a blank src — a real request for a
            // file that is not there, on every line of every basket holding a product whose
            // picture the merchant has not uploaded.
            'get_file($product->image)',
            "get_file(\$product['image'])",
            'get_file($wishlist->ProductData->cover_image_path',
            'get_file($ssSuggestedProduct->cover_image_path',
            'asset($product->cover_image_path',
        ];

        foreach ($bare as $expr) {
            $this->assertStringNotContainsString($expr, $blade,
                "{$view} renders a merchant-owned picture with a bare {$expr}. When the merchant "
                . 'has not uploaded one that emits src="", which every browser draws as a broken '
                . 'image. Use storefront_image().');
        }
    }

    /**
     * THE TESTIMONIAL AVATARS, which were three different kinds of broken in three themes and are
     * worth pinning as a set: stylique had no fallback at all, techzonix fell back to `avatar.png`
     * — measured 404 — and greentic to a theme image. All three now take the avatar placeholder.
     */
    #[Test]
    public function test_every_theme_testimonial_avatar_has_a_resolvable_fallback(): void
    {
        foreach (['stylique', 'techzonix', 'greentic'] as $theme) {
            $blade = file_get_contents(base_path("themes/{$theme}/views/main_file.blade.php"));

            $this->assertStringContainsString(
                "storefront_image(\$review->avatar, 'images/avatar-placeholder.svg')",
                str_replace('$testimonial', '$review', $blade),
                "{$theme}'s testimonial avatar does not use a resolvable fallback."
            );
            $this->assertStringNotContainsString("get_file(\$testimonial->avatar ?? 'avatar.png')", $blade,
                "{$theme} is back to the /avatar.png fallback, which 404s.");
        }
    }

    /* =================================================================================
     * The literals — a fallback that names a file nobody shipped
     * ================================================================================= */

    /**
     * EVERY LITERAL IMAGE PATH A STOREFRONT VIEW NAMES HAS A FILE BEHIND IT.  `P03-A-03`, 2026-12-13.
     *
     * The sibling cases above ask whether a merchant-owned path is GUARDED. This one asks whether
     * the guard's destination EXISTS, which is a different question and was answered "no" five
     * times: `avatar.png` (resolvable, as it happens), `assets/images/article-1.png`,
     * `assets/images/article-banner-1.png`, `assets/images/blog-image1.png`,
     * `assets/images/default-category.png` and `assets/images/partner-logo-1.png` — the last four
     * sitting behind a `??` that could never fire, because neither `get_file()` nor
     * `storefront_image()` ever answers null. A reader checking the fallback would have found a
     * plausible-looking path and stopped.
     *
     * RESOLUTION HAS TWO ARMS, AND THAT IS THE MEASUREMENT THIS CASE RESTS ON. The deployed
     * document root is the REPOSITORY root — `index.php` and `.htaccess` sit beside
     * `composer.json`, and `DocumentRootDenyRulesAreArmedTest` pins that file — and that
     * `.htaccess` rewrites only `css|assets|market_assets|images|landing|uploads|storage|installer|
     * js|vendor` into `public/`. So `/avatar.png` and `/themes/<t>/assets/images/x.png` are served
     * from the repository root while `/images/product-placeholder.png` is served from `public/`.
     * A census that checked one root would have been wrong about six paths in one direction or
     * five in the other.
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('storefrontViews')]
    public function test_every_literal_image_path_a_storefront_view_names_exists(string $view): void
    {
        $blade = (string) file_get_contents(self::repositoryRoot() . '/' . $view);

        // A census that reads comments can be satisfied — or broken — by prose about the thing it
        // measures. CLAUDE.md §3, hit eight times.
        $blade = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $blade);

        $missing = [];

        foreach ($this->imageTags($blade) as $tag) {
            /*
             * EVERY QUOTED IMAGE PATH IN THE TAG, not only the ones inside `asset()` or `url()`.
             *
             * The first version of this case keyed on `(?:asset|url)\('…'\)` and a mutation
             * reverting the related-article image to
             * `get_file($blog->cover_image_path ?? 'assets/images/article-1.png')` SURVIVED it:
             * that default is a bare string argument, not an `asset()` call, and it is the shape
             * four of the five findings actually had. CLAUDE.md §3 -- a list of dangerous spellings
             * is always short by the one nobody thought of -- arriving inside the instrument
             * written to answer it. Keyed on the EXTENSION instead, so any spelling is caught.
             */
            preg_match_all(
                '/([\'"])([A-Za-z0-9_@\/.\-]+\.(?:png|jpe?g|svg|webp|gif|ico))\1/i',
                $tag,
                $literals
            );

            foreach (($literals[2] ?? []) as $path) {
                if (str_starts_with($path, 'http')) {
                    continue;
                }

                if (file_exists(self::repositoryRoot() . '/' . $path)
                    || file_exists(self::repositoryRoot() . '/public/' . $path)) {
                    continue;
                }

                $missing[] = $path;
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), sprintf(
            '%s points an <img> at a literal path with no file behind it, at either document root: %s',
            $view,
            implode(', ', array_unique($missing))
        ));
    }

    /**
     * Every `<img …>` tag in a Blade source, quote-aware.
     *
     * A naive `/<img.*?>/` truncates at the first `->` of a Blade expression — measured in
     * GAP-274's own census, where it reported product-detail as carrying no `fetchpriority` when it
     * plainly does.
     *
     * @return array<int, string>
     */
    private function imageTags(string $blade): array
    {
        $tags = [];
        $offset = 0;

        while (($start = stripos($blade, '<img', $offset)) !== false) {
            $quote = null;
            $i = $start;

            for ($length = strlen($blade); $i < $length; $i++) {
                $character = $blade[$i];

                if ($quote !== null) {
                    if ($character === $quote) {
                        $quote = null;
                    }

                    continue;
                }

                if ($character === '"' || $character === "'") {
                    $quote = $character;

                    continue;
                }

                if ($character === '>') {
                    break;
                }
            }

            $tags[] = substr($blade, $start, $i - $start + 1);
            $offset = $i + 1;
        }

        return $tags;
    }
}
