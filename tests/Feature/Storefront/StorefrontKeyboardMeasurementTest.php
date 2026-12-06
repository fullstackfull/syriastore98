<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GAP-095 (P03-A-04) — THE MEASUREMENT HALF: tab order, focus visibility, operable controls.
 * =================================================================================================
 *
 * THE ROW HAS TWO HALVES AND ONLY ONE WAS DONE. `StorefrontKeyboardOperabilityTest` closed three
 * measured WCAG failures across all four layout copies — no skip link, no `<main>`, and themes
 * deleting the focus indicator. That is the ENGINEERING half. The row's first clause asks for
 * something else: *"Measure keyboard operability of the storefront (tab order, focus visibility,
 * operable controls) and record it"*. A skip link that exists is not a measured tab order, and a
 * focus ring that is declared is not a focus ring that is VISIBLE against the thing it is drawn on.
 *
 * This file is the capture stage of that measurement, and it is a TEST THAT ALWAYS RUNS rather than
 * a conditionally skipped one, because a skip would break the declared outcome set (CLAUDE.md §3).
 * What it asserts on every run is the PREMISE every browser reading downstream depends on; what it
 * additionally does, when `SS_STOREFRONT_HTML_DIR` is set, is write those documents out for
 * `tests/Support/bin/check-storefront-keyboard-live.cjs` to drive.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY A CAPTURE NEEDS THREE PREMISES HERE AND NOT ONE
 * ------------------------------------------------------------------------------------------------
 *
 *  1. THE LANDED PATH. A redirect that has been followed is also a page, and another workstream
 *     found four committed evidence images that are photographs of the DASHBOARD rather than the
 *     screen they were captioned with. So each case asserts HTTP 200 (never a 3xx) and a marker
 *     that only that surface carries.
 *
 *  2. THE THEME. `Theme::set()` → `prependLocation()` means the active theme's own
 *     `front_end/layouts/app.blade.php` wins over the `resources/views` copy, and there are FOUR
 *     copies. A case that believes it is driving techzonix while stylique rendered is measuring
 *     the wrong file, so the theme's own stylesheet path must be in the document.
 *
 *  3. THE DIRECTION. Tab order in RTL is a real question and not a mirror: a sequence that reads
 *     correctly left-to-right can tab in an order that makes no sense right-to-left. An Arabic case
 *     that silently rendered LTR would report the LTR answer twice, so `dir` is asserted per case.
 *
 * ------------------------------------------------------------------------------------------------
 *  AND THE SCRIPTS ARE KEPT, WHICH IS THE OPPOSITE OF THE SETTINGS CAPTURE
 * ------------------------------------------------------------------------------------------------
 *
 * The merchant-panel harness strips `<script>` because the settings page's own AJAX deletes the
 * panel on failure. Doing that here would invalidate the measurement instead of enabling it: every
 * storefront layout loads `themes/<theme>/assets/js/tailwind.js`, the runtime JIT CDN, and
 * CLAUDE.md §6 records that 270–294 rules are injected INLINE AT RUNTIME on a rendered page. A
 * utility beats the theme stylesheet on source order at equal specificity, so a focus ring measured
 * without Tailwind is measured against a cascade no shopper ever sees. The browser harness
 * therefore keeps every script, serves `themes/` and `public/` locally, and asserts that Tailwind
 * really did inject before it reads a single colour.
 */
final class StorefrontKeyboardMeasurementTest extends TestCase
{
    use RefreshDatabase;

    /** The three themes that ship. `config('theme.active')` is stylique, so a themeless store gets that one. */
    private const THEMES = ['stylique', 'greentic', 'techzonix'];

    /**
     * EACH THEME'S OWN BRAND COLOUR, read from its `--primary-color` declaration in
     * `themes/<theme>/assets/css/main-style.css`. These are the "three brand-coloured bars" the
     * 104 weak-indicator findings are about, and the reason a single ring colour cannot be chosen
     * well enough: #4f77c0 measures 1.04:1, 1.68:1 and 1.02:1 against them.
     */
    private const BRAND_COLOURS = [
        'greentic' => '#39843c',
        'stylique' => '#f8796c',
        'techzonix' => '#9952e0',
    ];

    /**
     * The shopper's core path, and a marker only that surface carries.
     *
     * CHOSEN BY MEASUREMENT, NOT BY PREFERENCE. Fourteen storefront GETs were probed across the
     * three themes and both directions; `search-product` answers 62 bytes (a fragment endpoint, not
     * a screen) and is excluded for that reason. The other thirteen all render 200. These five are
     * the ones a shopper cannot avoid — arrive, browse, filter, basket, sign in — so a keyboard
     * failure on any of them blocks the whole funnel.
     *
     * @var array<string, string>
     */
    private const SURFACES = [
        'home' => ['path' => 'home', 'marker' => 'ss-skip-link'],
        'product-list' => ['path' => 'product-list', 'marker' => 'ss-skip-link'],
        'collections' => ['path' => 'collections', 'marker' => 'ss-skip-link'],
        'cart' => ['path' => 'cart', 'marker' => 'ss-skip-link'],
        'login' => ['path' => 'login', 'marker' => 'ss-skip-link'],

        /*
         * THE TWO `P03-A-03` NAMES AND NOTHING READ THEM UNTIL NOW. The label is the capture's
         * filename and the path is the URL, which is why this map carries both: `page.product` is
         * `{storeSlug}/product/{product_slug}` and a `/` cannot go in a filename.
         *
         * `PRODUCT_SLUG` is deliberately the SAME string in all six stores. `product_detail()`
         * resolves `where('slug', ...)->where('store_id', ...)`, so one slug per store is both
         * legitimate and the only shape that keeps this path constant across the matrix -- and
         * CLAUDE.md records that `Product` is NOT tenant-scoped, so the store predicate in that
         * handler is doing the whole job and six products sharing a slug is the case worth having
         * under measurement rather than avoiding.
         */
        'product' => ['path' => 'product/' . self::PRODUCT_SLUG, 'marker' => 'ss-skip-link'],
        'checkout' => ['path' => 'checkout', 'marker' => 'ss-skip-link'],
    ];

    /** One slug for every store's probe product. See `SURFACES`. */
    private const PRODUCT_SLUG = 'keyboard-probe-laurel-soap';

    /** @var array<string, Store> */
    private array $stores = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $merchant = User::forceCreate([
            'name' => 'Keyboard Measurement Merchant',
            'email' => 'keyboard-measurement@example.test',
            'password' => bcrypt('x'), 'type' => 'admin',
            'created_by' => 1, 'email_verified_at' => now(),
        ]);

        foreach (self::THEMES as $theme) {
            foreach (['en', 'ar'] as $lang) {
                $slug = $theme . '-' . $lang;

                $this->stores[$slug] = Store::create([
                    'name' => ucfirst($theme) . ' ' . strtoupper($lang),
                    'email' => $slug . '@example.test',
                    'slug' => $slug,
                    'theme_id' => $theme,
                    'created_by' => $merchant->id,
                    'is_active' => 1,
                    'default_language' => $lang,
                ]);

                $this->seedProbeProduct($this->stores[$slug], $merchant);
            }
        }
    }

    /**
     * THE PRODUCT `/product/{slug}` NEEDS, AND THE REASON THIS SURFACE WAS NEVER CAPTURED.
     *
     * `PHASE-03-M1-THREE-THEME-BASELINE.md` §5.4 said it in as many words -- *"`/product/{slug}`
     * needs a per-store product slug the harness does not yet thread through"* -- so the two
     * highest-value shopper surfaces were left to an HTTP status sweep, which is not UX
     * validation. This is that thread, and it is six products rather than one because
     * `product_detail()` filters on `store_id` and a single shared row would be measured through
     * five stores it does not belong to.
     *
     * NOT A VARIANT PRODUCT, deliberately. `front_end/hooks/product_price.blade.php`'s
     * `variant_product != 0` arm renders a literal ZERO and the real figure arrives by AJAX, so a
     * variant product would put a price of 0 under a contrast reading and invite a finding about
     * a number no shopper is shown. `variant_product => 0` is the first-paint case.
     *
     * `track_stock => 0` and `stock_status => 'in_stock'` keep the add-to-cart control ENABLED: a
     * disabled button is exempt from WCAG 1.4.3 contrast, so an out-of-stock fixture would quietly
     * excuse the one control this surface exists to measure.
     */
    private function seedProbeProduct(Store $store, User $merchant): void
    {
        $category = Category::forceCreate([
            'name' => 'Probe Category ' . $store->slug,
            'slug' => 'probe-category-' . $store->slug,
            'store_id' => $store->id,
            'status' => 1,
        ]);

        Product::forceCreate([
            'name' => 'Laurel Soap Bar',
            'slug' => self::PRODUCT_SLUG,
            'price' => 120.00,
            'sale_price' => 90.00,
            'product_stock' => 7,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function storefronts(): array
    {
        $out = [];

        foreach (self::THEMES as $theme) {
            foreach (['en', 'ar'] as $lang) {
                $out["{$theme} {$lang}"] = [$theme, $lang];
            }
        }

        return $out;
    }

    /**
     * EVERY SURFACE THIS MEASUREMENT CLAIMS TO COVER REALLY IS THAT SURFACE, in both directions and
     * on the theme named — and the documents are written out for the browser stage.
     *
     * @dataProvider storefronts
     */
    #[Test]
    #[DataProvider('storefronts')]
    public function test_every_measured_surface_is_the_surface_the_theme_and_the_direction_it_claims(
        string $theme,
        string $lang
    ): void {
        $dir = getenv('SS_STOREFRONT_HTML_DIR') ?: null;

        if ($dir !== null && ! is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        $slug = $theme . '-' . $lang;

        foreach (self::SURFACES as $surface => $spec) {
            $marker = $spec['marker'];

            /* THE DIAGNOSTIC MUST NAME THE URL THAT WAS REALLY FETCHED. The label and the path
               differ for `product`, and a first run of this change reported "/stylique-en/product
               answered 302" for a request actually made to
               `/stylique-en/product/keyboard-probe-laurel-soap` -- a message that sends the reader
               to a route that does not exist. */
            $url = "/{$slug}/{$spec['path']}";
            $response = $this->get($url);

            /* 1. THE LANDED PATH. Asserted as "exactly 200", not "not an error": a 302 to the
                  dashboard is a successful HTTP exchange and renders a real page somewhere else. */
            $this->assertSame(200, $response->getStatusCode(), sprintf(
                '%s answered %d, so whatever a browser would photograph here is not this '
                . 'surface. A redirect that has been followed is also a page.',
                $url, $response->getStatusCode()
            ));

            $html = (string) $response->getContent();

            $this->assertStringContainsString($marker, $html, sprintf(
                '%s rendered without the storefront layout marker "%s", so it is not a '
                . 'storefront page at all.',
                $url, $marker
            ));

            /* 2. THE THEME. Four copies of the layout exist and the theme's own wins. */
            $this->assertStringContainsString("themes/{$theme}/assets/css/main-style.css", $html,
                "{$url} did not load {$theme}'s own stylesheet, so this capture is of "
                . 'some other theme and a layout-level finding from it would be misattributed.');

            /* 3. THE DIRECTION. */
            $this->assertMatchesRegularExpression(
                '/<html[^>]*\bdir="' . ($lang === 'ar' ? 'rtl' : 'ltr') . '"/',
                $html,
                "{$url} did not render dir=\"" . ($lang === 'ar' ? 'rtl' : 'ltr')
                . '", so an RTL reading from it would be an LTR reading in disguise.'
            );

            /* The runtime JIT is what paints colour on this surface, so its absence would make
               every contrast reading downstream a reading of the theme sheet alone. */
            $this->assertStringContainsString("themes/{$theme}/assets/js/tailwind.js", $html,
                "{$url} does not load the theme's Tailwind runtime bundle. CLAUDE.md "
                . '§6 records that 270-294 rules are injected at runtime on a rendered page, so a '
                . 'colour measured without it is measured against a cascade no shopper sees.');

            if ($dir !== null) {
                file_put_contents(
                    rtrim($dir, '/') . "/storefront-{$surface}-{$theme}-{$lang}.html",
                    $html
                );
            }
        }
    }

    /**
     * THE CLOSED OFF-CANVAS MENU IS OUT OF THE TAB ORDER — the one defect this slice fixed.
     *
     * MEASURED BEFORE: the last three tab stops of every one of the 30 pages were `#mobile-menu`'s
     * logo link, Close button and language button, at x=1456..1744 in a 1440px viewport. 90 stops,
     * 3 per page, every surface, every theme, both directions. `translate-x-full` moves the panel
     * off-screen and leaves it RENDERED, and a rendered element stays tabbable — so a sighted
     * keyboard user tabbed past the footer and focus left the visible page. WCAG 2.4.3 and 2.4.7.
     *
     * MEASURED AFTER: offscreen-focus 90 -> 0, and the tabbable count per page fell by EXACTLY 3
     * (19->16, 20->17, 31->28), which is the differential that says the fix removed those three
     * controls and nothing else. Every other category was unchanged.
     *
     * THE FIX IS THE THEMES' OWN CONVENTION. All three `custom.js` open the panel with
     * `classList.remove('hidden')` and close it with `classList.add('hidden')`, so `hidden` is the
     * closed state and the server-rendered markup simply never declared it. Both halves are
     * asserted here: the class in the rendered document, and the removal in each theme's script —
     * because adding a class the open handler does not remove would make the menu unopenable, which
     * is a worse bug than the one being fixed.
     *
     * @dataProvider storefronts
     */
    #[Test]
    #[DataProvider('storefronts')]
    public function test_the_closed_off_canvas_menu_is_out_of_the_tab_order(
        string $theme,
        string $lang
    ): void {
        $html = (string) $this->get("/{$theme}-{$lang}/home")->getContent();

        $this->assertMatchesRegularExpression('/<div id="mobile-menu" class="[^"]*"/', $html,
            'the off-canvas panel is not on the page, so this assertion would be vacuous');

        preg_match('/<div id="mobile-menu" class="([^"]*)"/', $html, $m);
        $classes = preg_split('/\s+/', trim($m[1] ?? '')) ?: [];

        $this->assertContains('hidden', $classes, sprintf(
            'the closed off-canvas menu does not carry `hidden`, so it is RENDERED off-screen and '
            . 'its three controls are back in the tab order of every page — focus leaves the '
            . 'visible viewport after the footer. Classes: %s',
            implode(' ', $classes)
        ));

        /* It must still be translated off-screen as well: `hidden` alone would make the open
           handler's `remove('hidden')` reveal a panel that was never positioned. */
        $this->assertContains('translate-x-full', $classes,
            'the panel lost its off-screen transform, so removing `hidden` on open would no longer '
            . 'slide it in from the edge');
    }

    /**
     * AND THE OPEN HANDLER REALLY REMOVES THAT CLASS, in every theme that ships.
     *
     * This is the half that makes the fix above safe rather than merely correct: a class the open
     * handler does not remove would leave the menu permanently unopenable.
     */
    #[Test]
    public function test_every_theme_opens_the_off_canvas_menu_by_removing_that_class(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (self::THEMES as $theme) {
            $path = $root . "/themes/{$theme}/assets/js/custom.js";

            $this->assertFileExists($path, "{$theme} has no custom.js");

            $js = (string) file_get_contents($path);

            $this->assertStringContainsString("mobileMenu.classList.remove('hidden')", $js, sprintf(
                "%s's menu toggle does not open the panel by removing `hidden`, so adding that "
                . 'class to the markup would make the menu unopenable in this theme. If the script '
                . 'changed, the markup has to change with it.',
                $theme
            ));

            $this->assertStringContainsString("mobileMenu.classList.add('hidden')", $js,
                "{$theme}'s close handler does not restore `hidden`, so `hidden` is not this "
                . "theme's closed state and the markup should not assume it is.");
        }
    }

    /**
     * THE REMAINING FINDINGS, DECLARED WITH THEIR MEASURED COUNTS AND A DISPOSITION EACH.
     *
     * The measurement found seven categories. Two were clean, one was fixed, three were INSTRUMENT
     * ARTEFACTS that were corrected rather than reported, and three remain. Reporting the artefacts
     * as defects would have been the easy and wrong outcome, so they are recorded here too:
     *
     *   CLEAN      no-indicator  0/884   every tab stop's appearance changes on focus. The engineering
     *                                    half of GAP-095 works.
     *              click-only    0/30 pages  no element responds to a click without being focusable.
     *                                    Measured, not assumed: the storefront views contain ZERO
     *                                    inline `onclick` on a div/span/i/img, and the delegated
     *                                    jQuery click selectors all resolve to <button> or <input>.
     *
     *   FIXED      offscreen-focus 90 -> 0   the closed off-canvas menu, above.
     *
     *   ARTEFACT   unreached 180 -> 2    the enumeration included elements that are not RENDERED,
     *                                    so the closed language dropdown's six links were reported
     *                                    as "tabbable but never reached" on every page. Tab was
     *                                    right; the instrument was wrong.
     *              nameless 18 -> 0      the name extraction ignored `<label for>`, the PRIMARY
     *                                    naming mechanism for a form control. login.blade.php:35,
     *                                    :42 and :53 all carry one.
     *              weak-indicator 66 -> 32  half the readings were against the element's own fill
     *                                    when the ring is drawn on its PARENT: `outline-offset` is
     *                                    +2px for the general rule, so the ring sits outside the
     *                                    border box. Same class of error as measuring a modal's
     *                                    label against the page.
     *
     * WHAT REMAINS IS BELOW. None is a labelling problem and none is fixed on this slice's
     * authority: one needs a visual-design decision, one is a layout decision, and one is in
     * vendored library behaviour.
     */
    /**
     * THE DECLARATION BELOW MUST EQUAL THE TRANSCRIPT, CATEGORY BY CATEGORY.
     * =============================================================================================
     *
     * {@see test_the_remaining_keyboard_findings_are_declared_with_their_measured_counts()} asserts
     * that the declared counts SUM to a number written three lines above them. That is
     * self-consistency, not truth: the declaration read `32 + 26 + 2 = 60` and passed for weeks
     * against a harness whose own output said `144 + 80 + 4` over a page set that had grown from 60
     * pages to 84. `CLAUDE.md` §4 states the rule a duplicated figure lives under -- it is only safe
     * if something checks it -- and nothing checked this one.
     *
     * So this case reads the COMMITTED TRANSCRIPT of the published run and compares each category.
     * The transcript is the harness's own output, so a declaration that drifts from the measurement
     * reddens here instead of being discovered by a reader.
     *
     * WHY A FILE AND NOT A RE-RUN. The harness needs Playwright, a built fixture and about ten
     * minutes; it is `tests/Support/bin/`, manual by design, and `J78` asks the owner whether the
     * Phase 03 harnesses become CI gates. What CAN be asserted without any of that is that the
     * numbers in this file are the numbers in the evidence, which is the half that kept going stale.
     */
    #[Test]
    public function test_the_declared_remainder_matches_the_committed_harness_transcript(): void
    {
        $transcript = dirname(__DIR__, 3)
            . '/docs/development/phase-3/evidence/p03-a04-instrument-truth-2026-12-01'
            . '/4-AFTER-every-rule-on.txt';

        $this->assertFileExists($transcript, 'premise: the published keyboard transcript is missing, '
            . 'so the declared remainder below is compared against nothing.');

        $text = (string) file_get_contents($transcript);

        $this->assertSame(1, preg_match(
            '/^FINDINGS\s+no-indicator=(\d+)\s+weak-indicator=(\d+)\s+offscreen-focus=(\d+)\s+'
            . 'nameless=(\d+)\s+order-inversions=(\d+)\s+click-only=(\d+)\s+unreached=(\d+)/m',
            $text,
            $m
        ), 'premise: the transcript has no FINDINGS summary line in the expected shape, so nothing '
            . 'was read out of it. If the harness changed that line, update this pattern '
            . 'deliberately rather than deleting the case.');

        $measured = [
            'no-indicator' => (int) $m[1],
            'weak-indicator' => (int) $m[2],
            'offscreen-focus' => (int) $m[3],
            'nameless' => (int) $m[4],
            'order-inversions' => (int) $m[5],
            'click-only' => (int) $m[6],
            'unreached' => (int) $m[7],
        ];

        /* EVERY CATEGORY, INCLUDING THE ZEROES. A declaration that lists only the non-zero
           categories cannot say whether a category went to zero or was dropped from the list, and
           "it is not in the declaration" is how `order-inversions` sat at 26 while the harness
           reported 80. */
        $declared = $this->declaredRemainder();

        $this->assertSame($measured, $declared, sprintf(
            "the declared keyboard remainder is not what the committed transcript reports.\n"
            . "  transcript %s\n  declared   %s\n"
            . "The transcript is the harness's own output. Re-run "
            . 'tests/Support/bin/check-storefront-keyboard-live.cjs, commit the run, and update '
            . 'BOTH -- never one.',
            json_encode($measured),
            json_encode($declared)
        ));
    }

    /**
     * The remainder as this file declares it, category by category.
     *
     * @return array<string,int>
     */
    private function declaredRemainder(): array
    {
        return [
            'no-indicator' => 0,
            /* `J15` / `GAP-300`: one ring colour against three brand colours. See the long comment
               in the case below for the per-surface split. */
            'weak-indicator' => 104,
            'offscreen-focus' => 0,
            'nameless' => 0,
            'order-inversions' => 0,
            'click-only' => 0,
            'unreached' => 0,
        ];
    }

    #[Test]
    public function test_the_remaining_keyboard_findings_are_declared_with_their_measured_counts(): void
    {
        $findings = [
            /*
             * 1. THE FOCUS RING IS ONE FIXED COLOUR AND THE STOREFRONT HAS BRAND-COLOURED BARS.
             *
             * `public/css/storefront-keyboard.css` draws `--ss-focus-ring` (#4f77c0) at
             * `outline-offset: 2px`, so the ring lands on the PARENT's background. Measured:
             *   techzonix's purple utility bar  rgb(153,82,224)  ->  1.02:1   (Shop now, EN/AR)
             *   greentic's green search bar     rgb(57,132,60)   ->  1.04:1   (search input)
             *   stylique's coral swiper arrow   on white         ->  2.64:1
             * WCAG 1.4.11 asks 3:1. The file's own comment claims 4.44:1 light and 8.27:1 dark,
             * which is TRUE against the page background and is the only surface that was measured
             * when it was written — it is not true of a ring drawn on a brand-coloured bar, and a
             * single ring colour cannot clear 3:1 against every brand colour at once.
             *
             * THE REMEDY IS NOW AUTHORISED AND BUILT — OWNER RULING, 2026-12-06. It was withheld
             * from engineering until then, and this file's own ratchet is what held it: the
             * assertion below used to require that the focus layer declare NO `box-shadow`,
             * precisely so a two-tone ring could not be built on an engineering slice's
             * authority. The owner has now made the decision, `public/css/storefront-keyboard.css`
             * carries the two-tone indicator, and the assertion is REPLACED by the two-tone
             * contract rather than deleted.
             *
             * THE COUNT STAYS 104 AND THAT IS DELIBERATE: it is a REAL-BROWSER figure, and the
             * remedy has not been captured in a browser yet — the capture is held for the
             * consolidated stage with everybody else's. Changing the number here from the
             * arithmetic would be exactly the "fill the row in from memory" failure this
             * declaration exists to prevent. What HAS been measured is the arithmetic, in
             * {@see test_the_focus_layer_declares_the_authorised_two_tone_indicator()}: the pair
             * is 18.72:1 apart and its worst `max(inner, outer)` over a 64-cubed sweep of the RGB
             * cube is 4.33:1, so no background — a merchant's own configured colour included — can
             * leave the indicator below 3:1. When the consolidated capture runs, re-run
             * tests/Support/bin/check-storefront-keyboard-live.cjs and replace this count with
             * what it reports.
             */
            'weak-indicator' => [
                'count' => 104,
                'disposition' => 'remedy authorised and built 2026-12-06 (J15 / GAP-300): two-tone '
                    . 'indicator in storefront-keyboard.css, arithmetic measured, real-browser '
                    . 'capture held for the consolidated stage',
            ],

            /*
             * 2. TAB ORDER: ZERO. THE 80 WAS 68 GRID COLUMN ADVANCES AND 12 VIEWPORT-FIXED ENDS.
             *
             * This entry read `26`, with the disposition *"layout decision: the footer column
             * order, greentic and techzonix"*, and it would have sent somebody to re-order a
             * CORRECT footer. The footer is `grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4`, so at
             * the 1440px viewport the harness drives it is four columns:
             *
             *   a "Social media" -> a "(555) 123-4567"   y 701 -> 648   x 184..200 -> 1080..1189
             *
             * The boxes do not overlap horizontally by one pixel and the move is forward on the
             * reading axis. Finishing a grid column and starting the next at its top IS reading
             * order; the instrument had only a vertical axis, so it called every multi-column
             * layout broken.
             *
             * The last 12 are the floating WhatsApp panel's close control at x 1412..1428 on a
             * 1440px viewport -- `position: fixed`, pinned to the viewport. The same jump read as a
             * column advance in LTR and an inversion in RTL purely because the reading axis flips
             * while the widget does not move, and a figure that changes sign with the page
             * direction while the markup is identical is the instrument.
             */
            'order-inversions' => [
                'count' => 0,
                'disposition' => 'closed: 68 grid column advances + 12 viewport-fixed ends, measured',
            ],

            /*
             * 3. TABBABLE-NEVER-REACHED: ZERO, AND THE PREVIOUS HYPOTHESIS IS REFUTED.
             *
             * This entry read `2`, *"vendored Swiper dynamic DOM; may be an instrument timing
             * artefact"* -- the right doubt, and the wrong mechanism. A later pass reasoned from
             * one lost stamp plus one unstamped stop that the node was being RE-CREATED and sized a
             * WeakMap identity scheme. Measured: `document.contains(originalNode)` is TRUE for all
             * four (`replaced-nodes 0`), and at the end of the walk the node reads
             * `tabindex="-1" class="swiper-button-next swiper-button-disabled"`. Swiper's
             * `updateNavigation()` takes the arrow out of the tab order when there is no next
             * slide, and the enumeration ran before that pass. A WeakMap could never have helped:
             * a re-created node is a different node.
             */
            'unreached' => [
                'count' => 0,
                'disposition' => 'closed: the arrow left the tab order during the walk, end state measured',
            ],
        ];

        $this->assertSame(104, array_sum(array_column($findings, 'count')), sprintf(
            'the declared storefront keyboard remainder changed size. It is 104 + 0 + 0 = 104, '
            . 'measured over 7 surfaces x 3 themes x 2 languages x 2 appearances at 1440px -- '
            . 'ALL of it the one open owner decision J15. It read 32 + 26 + 2 = 60 against a page '
            . 'set of 60 that has since grown to 84, which is why '
            . '{@see test_the_declared_remainder_matches_the_committed_harness_transcript()} now '
            . 'compares this declaration with the harness transcript category by category rather '
            . 'than only with its own sum. If a finding was closed, say so here and re-run '
            . 'tests/Support/bin/check-storefront-keyboard-live.cjs; if one was added, say why it '
            . 'is open. Counts: %s',
            json_encode(array_map(static fn ($f) => $f['count'], $findings))
        ));

        /*
         * WHAT THIS BLOCK USED TO ASSERT, AND WHY IT NO LONGER DOES.
         *
         * Until 2026-12-06 it asserted that the focus layer declared **no `box-shadow`** — the
         * one mechanism a two-tone ring is built with — so that finding 1's remedy could not be
         * taken on an engineering slice's own authority while `J15` was open. The owner ruled on
         * 2026-12-06 that a two-tone indicator IS authorised across the storefront. The assertion
         * is therefore replaced by one that holds the NEW contract
         * ({@see test_the_focus_layer_declares_the_authorised_two_tone_indicator()}), not removed:
         * a reader in three months must not be able to conclude that a slice weakened a guard.
         *
         * The offset assertion below is untouched and still matters for the same reason it always
         * did — and it matters more now, because the offset is also the inner tone's spread.
         */
        $layer = (string) file_get_contents(
            dirname(__DIR__, 3) . '/public/css/storefront-keyboard.css'
        );
        $rules = preg_replace('#/\*.*?\*/#s', '', $layer) ?? $layer;

        $this->assertStringContainsString('outline-offset: var(--ss-focus-offset, 2px)', $rules,
            'the general focus rule no longer uses a POSITIVE outline-offset. The offset is what '
            . 'decides whether the ring is drawn on the parent background or the element own fill, '
            . 'and the 32 readings above are against the parent. Re-measure before trusting them.');
    }

    /**
     * THE BROWSER HARNESS'S IN-PAGE INSTRUMENT MUST CONTAIN NO BACKTICK — asserted here because it
     * has broken the file THREE TIMES, twice in this harness and once in the settings one.
     *
     * The instrument is a JavaScript template literal, so a single backtick inside it terminates
     * the string early and the rest of the file becomes syntax. Every time it has happened the
     * cause was a COMMENT: prose quoting a CSS property or a filename in backticks, which is the
     * house style everywhere else in this repository and is exactly wrong here. The failure is a
     * parse error naming a random identifier from the middle of a sentence
     * (`Unexpected identifier 'cursor'`, `Unexpected identifier 'login'`), which says nothing
     * about backticks or comments — the same shape as the Blade-comment trap CLAUDE.md §3 records,
     * where none of the three 500s mentioned a comment either.
     *
     * PURE PHP, DELIBERATELY. Shelling out to `node --check` would be a stronger check and would
     * make this test depend on node being installed, which would break the declared outcome set on
     * a machine without it. The structural assertion needs nothing and catches the whole class.
     */
    #[Test]
    public function test_the_live_harnesses_in_page_instrument_has_no_backtick_in_it(): void
    {
        $path = dirname(__DIR__, 2) . '/Support/bin/check-storefront-keyboard-live.cjs';

        $this->assertFileExists($path, 'the storefront keyboard harness is missing');

        $source = (string) file_get_contents($path);
        $open = 'const INSTRUMENT = String.raw`';
        $at = strpos($source, $open);

        $this->assertNotFalse($at,
            'the harness no longer declares INSTRUMENT as a String.raw template literal, so this '
            . 'guard is looking for something that is not there and proves nothing');

        $body = substr($source, $at + strlen($open));
        $close = strpos($body, "\n`;");

        $this->assertNotFalse($close, 'the INSTRUMENT literal is not terminated as expected');

        $instrument = substr($body, 0, $close);

        $this->assertStringNotContainsString('`', $instrument, sprintf(
            'The in-page instrument contains a backtick, which terminates its template literal '
            . 'early and makes the harness a syntax error. Quote identifiers in that block without '
            . 'backticks. (%d characters scanned, so the extraction really found the block.)',
            strlen($instrument)
        ));

        $this->assertGreaterThan(2000, strlen($instrument),
            'the extracted instrument is too short to be the real one, so the assertion above '
            . 'passed against the wrong text');
    }

    /**
     * AND THE SIX CAPTURES OF A SURFACE ARE SIX DIFFERENT DOCUMENTS.
     *
     * The same premise the settings capture needed: a harness that measured one document six times
     * would report a clean sweep across three themes and two directions and prove nothing. Byte
     * equality is the cheapest way to say so and it is enough — two themes whose layouts differ at
     * all cannot produce identical bytes.
     *
     * MEASURED WHILE WRITING THIS, AND IT CHANGED THE CLAIM THIS FILE MAKES: `product-list`,
     * `collections` and `cart` are byte-IDENTICAL between stylique and greentic (68120, 57142 and
     * 56224 bytes), because those CONTENT views are not theme-specific — only the layout and a few
     * screens are. So the six captures of a surface differ by LANGUAGE always, and by theme only
     * where the theme really ships that view. The assertion is written to that measurement rather
     * than to the assumption that three themes means three documents.
     */
    #[Test]
    public function test_the_captures_of_a_surface_are_not_all_the_same_document(): void
    {
        foreach (array_keys(self::SURFACES) as $surface) {
            $byLanguage = [];
            $hashes = [];

            foreach (self::THEMES as $theme) {
                foreach (['en', 'ar'] as $lang) {
                    $html = (string) $this->get(
                        "/{$theme}-{$lang}/" . self::SURFACES[$surface]['path']
                    )->getContent();
                    $hashes["{$theme}-{$lang}"] = md5($html);
                    $byLanguage[$lang][] = md5($html);
                }
            }

            /* The LANGUAGE split must be real for every theme: no Arabic capture may equal any
               English one. This is the half that cannot be explained by a shared content view. */
            $this->assertSame(
                [],
                array_values(array_intersect($byLanguage['en'] ?? [], $byLanguage['ar'] ?? [])),
                "a {$surface} capture is byte-identical across the two languages, so the RTL "
                . 'reading would be the LTR reading under another name'
            );

            $this->assertGreaterThanOrEqual(2, count(array_unique($hashes)), sprintf(
                'all six %s captures are one document (%s), so this surface cannot support a '
                . 'per-theme or per-direction finding at all.',
                $surface, implode(', ', array_keys($hashes))
            ));
        }
    }

    // =============================================================================================
    //  THE AUTHORISED TWO-TONE INDICATOR — `J15` / `GAP-300`, owner ruling 2026-12-06
    // =============================================================================================

    /**
     * THE TWO-TONE CONTRACT, AND THE ARITHMETIC THAT MAKES IT SUFFICIENT.
     *
     * THIS CASE REPLACES A RATCHET, and that is the first thing to know about it. Until 2026-12-06
     * {@see test_the_declared_remainder_is_the_one_open_owner_decision()} asserted that
     * `public/css/storefront-keyboard.css` declared **no `box-shadow`** — the one mechanism a
     * two-tone ring is built with — so that finding 1's remedy could not be taken on an
     * engineering slice's own authority while `J15` was open. The owner then ruled that a two-tone
     * indicator IS authorised across the storefront. **Nothing was weakened**: the old assertion
     * is replaced by this one, which is strictly harder to satisfy — it asks for both layers AND
     * for the pair's contrast, where the old one asked only that the feature be absent.
     *
     * WHY A PAIR AND NOT A BETTER SINGLE COLOUR. The three themes paint brand bars and controls sit
     * on them. Measured, light appearance, `--ss-focus-ring` = `--ss-blue-500` #4f77c0:
     *
     *     vs greentic  #39843c  1.04:1      vs stylique #f8796c  1.68:1
     *     vs techzonix #9952e0  1.02:1      vs white    #ffffff  4.44:1
     *
     * 1.02:1 is invisible, and a merchant can configure a fourth colour this repository will never
     * see — so no choice of ONE colour is sufficient. A fixed pair is, and this case measures the
     * property that makes it so: for every colour in a 64-cubed sweep of the RGB cube, at least
     * one of the two tones clears 3:1. The worst `max(inner, outer)` is 4.33:1.
     *
     * THE SWEEP IS COMPUTED, NOT CAPTURED, AND SAYS SO. It is the arithmetic of the pair, which a
     * browser cannot make truer. The 104 findings are a real-browser figure and remain declared at
     * 104 until the consolidated capture re-runs
     * `tests/Support/bin/check-storefront-keyboard-live.cjs`; this case does not touch that number
     * and must not be read as closing it.
     */
    #[Test]
    public function test_the_focus_layer_declares_the_authorised_two_tone_indicator(): void
    {
        $layer = (string) file_get_contents(
            dirname(__DIR__, 3) . '/public/css/storefront-keyboard.css'
        );

        $this->assertNotSame('', $layer, 'the storefront focus layer is missing');

        /* COMMENTS STRIPPED. This file's own header explains the two-tone construction in prose
           and names every property it uses, so a census over the raw text would be satisfied by
           the explanation of the thing it is looking for -- the trap `CLAUDE.md` §3 records eight
           instances of, arriving in the file that documents the remedy. */
        $rules = preg_replace('#/\*.*?\*/#s', '', $layer) ?? $layer;

        /* ---- 1. BOTH LAYERS ARE THERE, in the focus block and not merely in the file ---- */
        $at = strpos($rules, 'a:focus-visible');
        $this->assertNotFalse($at, 'the focus block is gone');

        $block = substr($rules, $at, (int) strpos(substr($rules, $at), '}') + 1);

        $this->assertStringContainsString('box-shadow', $block,
            'the focus block declares no box-shadow, so the authorised two-tone indicator is not '
            . 'built. A single ring colour measures 1.02:1 against techzonix brand purple.');
        $this->assertStringContainsString('--ss-focus-ring-inner', $block,
            'the inner tone is not read from a token');
        $this->assertStringContainsString('--ss-focus-ring-outer', $block,
            'the outer tone is not read from a token');
        $this->assertMatchesRegularExpression('/box-shadow:[^;]*!important\s*;/s', $block,
            'the shadow carries no !important, so a Tailwind `shadow-*` utility injected by the '
            . 'runtime CDN after this sheet wins and one of the two tones disappears');
        $this->assertStringContainsString('--ss-focus-ring,', $block,
            'the design-system ring token is no longer painted between the two tones, so the '
            . 'indicator has stopped re-theming');

        /* ---- 2. THE TONES ARE DECLARED, and are the pair the arithmetic below is about ---- */
        $tones = [];

        foreach (['inner', 'outer'] as $which) {
            $found = [];
            preg_match('/--ss-focus-ring-' . $which . ':\s*(#[0-9a-fA-F]{6})\s*;/', $rules, $found);

            $this->assertNotSame([], $found, sprintf(
                'the %s tone is not declared as a hex colour in this layer, so its contrast '
                . 'cannot be measured here. It is declared HERE rather than in store-syria-ds.css '
                . 'because that file belongs to the merchant admin premium-UI work.', $which
            ));

            $tones[$which] = strtolower($found[1]);
        }

        /* ---- 3. THE PAIR CONTRASTS WITH ITSELF ---- */
        $this->assertGreaterThanOrEqual(3.0, $this->contrast($tones['inner'], $tones['outer']), sprintf(
            'the two tones (%s, %s) are less than 3:1 apart, so they read as ONE band and the '
            . 'indicator is single-tone again under another name',
            $tones['inner'], $tones['outer']
        ));

        /* ---- 4. AND WITH THE THREE THEMES REAL BRAND COLOURS ---- */
        foreach (self::BRAND_COLOURS as $theme => $brand) {
            $best = max(
                $this->contrast($tones['inner'], $brand),
                $this->contrast($tones['outer'], $brand)
            );

            $this->assertGreaterThanOrEqual(3.0, $best, sprintf(
                'neither tone clears 3:1 against %s brand colour %s (best %.2f:1), so a control '
                . 'on that brand bar still has no visible focus indicator -- which is the whole '
                . 'of the 104 findings',
                $theme, $brand, $best
            ));
        }

        /* ---- 5. THE PROPERTY A SINGLE COLOUR CANNOT HAVE: every background, not three ---- */
        $worst = [11.0, '#ffffff'];

        for ($r = 0; $r < 256; $r += 4) {
            for ($g = 0; $g < 256; $g += 4) {
                for ($b = 0; $b < 256; $b += 4) {
                    $colour = sprintf('#%02x%02x%02x', $r, $g, $b);
                    $best = max(
                        $this->contrast($tones['inner'], $colour),
                        $this->contrast($tones['outer'], $colour)
                    );

                    if ($best < $worst[0]) {
                        $worst = [$best, $colour];
                    }
                }
            }
        }

        $this->assertGreaterThanOrEqual(3.0, $worst[0], sprintf(
            'there is a background (%s) against which NEITHER tone clears 3:1, best %.2f:1. A '
            . 'merchant can configure that colour, so the pair is not sufficient and the choice '
            . 'of tones has to change -- not this assertion.',
            $worst[1], $worst[0]
        ));

        /* The figure the CSS header and the findings table both quote. Asserted so the three
           cannot drift apart, which is the duplicated-figure hazard `CLAUDE.md` §4 records. */
        $this->assertSame('4.33', number_format($worst[0], 2), sprintf(
            'the worst-case figure moved to %s:1 at %s. It is quoted in the findings table above '
            . 'and in storefront-keyboard.css own header -- update all three together.',
            number_format($worst[0], 2), $worst[1]
        ));
    }

    /**
     * WCAG 2.x relative-luminance contrast between two hex colours.
     *
     * Written here rather than imported because this case is the only PHP-side consumer in this
     * file; the browser harness does the same arithmetic in its own instrument, and the two are
     * checked against each other by the sweep figure both report.
     */
    private function contrast(string $one, string $two): float
    {
        $luminance = static function (string $hex): float {
            $hex = ltrim($hex, '#');
            $channels = [];

            foreach ([0, 2, 4] as $offset) {
                $value = hexdec(substr($hex, $offset, 2)) / 255;
                $channels[] = $value <= 0.03928
                    ? $value / 12.92
                    : (($value + 0.055) / 1.055) ** 2.4;
            }

            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };

        $a = $luminance($one);
        $b = $luminance($two);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /**
     * A FOCUS RULE'S SELECTOR LIST IS AS LIKELY TO BE THE DEFECT AS ITS COLOUR.
     * =============================================================================================
     *
     * MEASURED ON THE PLATFORM SITE BY ANOTHER LANE, 2026-12-06, and it is the reason this case
     * exists: the site-wide `:focus-visible` rule there covered `a`, `button`, `summary` and
     * `[tabindex]` — **every interactive element except `<input>`, `<select>` and `<textarea>`,
     * none of which carries a `tabindex`**. The search field drew the USER AGENT's own ring,
     * **1.15:1 in dark mode**, with a `<button>` one element away at 7.60:1. Six findings, and the
     * remedy was three element names rather than a colour.
     *
     * THREE PROPERTIES OF THAT DEFECT, EACH OF WHICH THIS CASE IS SHAPED AGAINST:
     *
     *  1. **Light mode passed by luck.** A near-black UA ring on a near-white surface happens to
     *     reach about 10:1, so the hole showed only in dark. Coverage here is appearance-INDEPENDENT
     *     by construction — one selector list serves both — so this case does not need to be run
     *     twice; what it must not do is conclude "fine" from one appearance of a rule that HAD
     *     per-appearance selectors. If that ever changes, this docblock is wrong and the case is too.
     *  2. **The rule's own comment claimed completeness**, which is what made the hole invisible to
     *     every reader who checked the rule against its own documentation. The storefront layer's
     *     comment carried the same sentence and no longer does; the claim is HERE, as a comparison
     *     against what the product really renders, and the layer's comment points at this method.
     *  3. **A ring that does not paint is worse than a ring with poor contrast.** This case is
     *     therefore a PREMISE for the two-tone arithmetic in
     *     {@see test_the_focus_layer_declares_the_authorised_two_tone_indicator()}, not a nicety
     *     beside it: 4.33:1 on an element the rule never matches is worth nothing.
     *
     * HOW IT WORKS, AND WHY IT ENUMERATES THE SAFE SET RATHER THAN HUNTING THE DANGEROUS ONE
     * (`CLAUDE.md` §3). The focusable definition is the live harness's own string, so the two
     * instruments cannot disagree about what a keyboard stop is. The selector list is READ OUT OF
     * `public/css/storefront-keyboard.css` rather than restated here — a second copy of a list is
     * the same hazard as a second copy of a figure, and it is the copy that would have agreed with
     * the comment. Anything the list does not match is a finding BY DEFAULT, which is how a
     * `role="switch"` added next month is caught by a list nobody updated.
     *
     * MEASURED 2026-12-06: 36 pages, 2.4 MB of markup, 1,546 anchors, 516 buttons, 282 inputs, 42
     * selects, 6 textareas, 84 labels, and **zero uncovered stops of any kind** — no `<iframe>`,
     * `<video>`, `<area>`, `[contenteditable]` or ARIA widget role anywhere in the matrix. The
     * storefront has no hole of the platform site's shape today. The enumeration totals are
     * asserted too, because a selector census that enumerated NOTHING would report a clean sweep.
     */
    #[Test]
    public function test_every_keyboard_stop_the_storefront_renders_matches_this_focus_rule(): void
    {
        $selectors = $this->focusRuleSelectors();

        $this->assertGreaterThan(10, count($selectors), 'premise: only ' . count($selectors)
            . ' selectors were read out of public/css/storefront-keyboard.css, so the comparison '
            . 'below is against a list this case invented rather than the one that ships');

        $uncovered = [];
        $counted = [];
        $pages = 0;

        foreach (self::THEMES as $theme) {
            foreach (['en', 'ar'] as $lang) {
                foreach (self::SURFACES as $surface => $spec) {
                    $response = $this->get("/{$theme}-{$lang}/{$spec['path']}");

                    if ($response->getStatusCode() !== 200) {
                        /* The surface premise is a case of its own
                           ({@see test_every_measured_surface_is_the_surface_the_theme_and_the_direction_it_claims()});
                           this one must not fail twice for the same reason, but it must not credit
                           an unrendered page either, so the page count below is what it credits. */
                        continue;
                    }

                    $pages++;

                    foreach ($this->keyboardStops((string) $response->getContent()) as $stop) {
                        $counted[$stop['tag']] = ($counted[$stop['tag']] ?? 0) + 1;

                        if (! $this->matchesAny($stop, $selectors)) {
                            $key = $stop['tag'] . ' ' . $stop['signature'];
                            $uncovered[$key] = ($uncovered[$key] ?? 0) + 1;
                        }
                    }
                }
            }
        }

        $this->assertSame(count(self::THEMES) * 2 * count(self::SURFACES), $pages,
            'premise: not every surface in the matrix rendered, so this census covered fewer pages '
            . 'than it claims');
        $this->assertGreaterThan(500, array_sum($counted), 'premise: only '
            . array_sum($counted) . ' keyboard stops were enumerated across the matrix. A census '
            . 'that enumerates nothing reports a clean sweep; the measured figure is over 2,000.');

        foreach (['a', 'button', 'input'] as $tag) {
            $this->assertGreaterThan(0, $counted[$tag] ?? 0, sprintf(
                'premise: not one <%s> was enumerated anywhere in the matrix, which cannot be '
                . 'true of a storefront and means the enumeration is broken.',
                $tag
            ));
        }

        $this->assertSame([], $uncovered, sprintf(
            "These keyboard stops match NO selector in the storefront focus rule, so they draw the "
            . "USER AGENT's ring instead of ours:
  %s
"
            . 'That is the platform-site defect (a `<input>`-shaped hole measured at 1.15:1 in dark '
            . 'mode) arriving here. The remedy is usually an element name in '
            . "public/css/storefront-keyboard.css's `:focus-visible` list, NOT a colour. Enumerated "
            . '%d stops over %d pages: %s',
            implode("
  ", array_map(
                static fn ($k, $n) => $k . ' x' . $n,
                array_keys($uncovered),
                $uncovered
            )),
            array_sum($counted),
            $pages,
            json_encode($counted)
        ));
    }

    /**
     * AND THE FORCED-COLORS ARM MUST SUPPRESS THE TONES WHEREVER THEY ARE PAINTED.
     *
     * Windows High Contrast throws away author colours, and a `box-shadow` is the one part of this
     * indicator that would survive — painting a band the system did not choose, for exactly the
     * users most likely to be running that mode. The arm therefore sets `box-shadow: none`, and
     * that only helps the selectors it lists.
     *
     * UNTIL THE TONES EXISTED THE MISMATCH WAS HARMLESS, WHICH IS WHY IT WAS THERE: an element
     * matching the paint rule and not the arm kept an outline whose colour forced-colors overrides
     * anyway. The arm carried EIGHT selectors against the paint rule's twenty-one, so adding the
     * pair turned a tidy subset into a real defect — the same shape as the parse defect in the
     * harness, a latent inconsistency that waits for the change that makes it matter.
     *
     * Both lists are read out of the file; neither is restated here.
     */
    #[Test]
    public function test_the_forced_colors_arm_covers_every_selector_that_paints_a_tone(): void
    {
        $painting = $this->focusRuleSelectors();
        $suppressing = $this->forcedColorsSelectors();

        $this->assertGreaterThan(10, count($suppressing), 'premise: only ' . count($suppressing)
            . ' selectors were read out of the forced-colors arm');

        $missing = array_values(array_diff($painting, $suppressing));

        $this->assertSame([], $missing, sprintf(
            "These selectors paint a two-tone band but are NOT in the forced-colors arm, so in "
            . "Windows High Contrast they keep a shadow the system did not choose:\n  %s\n"
            . 'Add them to the `@media (forced-colors: active)` block in '
            . 'public/css/storefront-keyboard.css. (%d painting, %d suppressing.)',
            implode("\n  ", $missing),
            count($painting),
            count($suppressing)
        ));
    }

    /**
     * The forced-colors arm's selector list, read out of the stylesheet.
     *
     * @return list<string>
     */
    private function forcedColorsSelectors(): array
    {
        $css = (string) file_get_contents(base_path('public/css/storefront-keyboard.css'));
        $css = preg_replace('~/\\*.*?\\*/~s', '', $css) ?? '';

        $arm = [];
        preg_match('~@media\s*\(forced-colors:\s*active\)\s*\{(.*?)\n\}~s', $css, $arm);

        $this->assertNotSame([], $arm, 'premise: public/css/storefront-keyboard.css has no '
            . 'forced-colors arm in the shape this reader expects, so the comparison above would '
            . 'be against nothing. If the arm was reshaped, re-point this reader deliberately.');

        $rule = [];
        preg_match('~([^{}]+)\{~s', $arm[1], $rule);

        $this->assertNotSame([], $rule, 'premise: the forced-colors arm holds no rule');

        return array_values(array_filter(array_map(
            static fn (string $one): string => trim($one),
            explode(',', $rule[1])
        )));
    }

    /**
     * The general focus rule's selector list, read out of the stylesheet.
     *
     * Keyed on the DECLARATION it carries rather than on a line: the rule is the one that sets the
     * two-tone `box-shadow`, so a selector moved into or out of it is seen, while an insertion
     * above it is not a change to this list.
     *
     * @return list<string>
     */
    private function focusRuleSelectors(): array
    {
        $css = (string) file_get_contents(base_path('public/css/storefront-keyboard.css'));

        /* COMMENTS STRIPPED FIRST. This file's own prose names selectors while explaining them --
           `<input>`, `<select>` and `<textarea>` all appear in the header paragraph about the
           platform-site defect -- and a census that reads comments is satisfied by prose about the
           thing it measures (`CLAUDE.md` §3, eight instances). */
        $css = preg_replace('~/\*.*?\*/~s', '', $css) ?? '';

        $blocks = [];
        preg_match_all('~([^{}]+)\{([^{}]*)\}~s', $css, $blocks, PREG_SET_ORDER);

        foreach ($blocks as $block) {
            /* THE RULE THAT USES THE TONE, NOT THE ONE THAT DECLARES IT. Keyed on `var(` because
               `:root` declares `--ss-focus-ring-inner` and would otherwise match first, giving a
               one-selector list that passes nothing — which is what the premise assertion above
               caught on the first run of this case. */
            if (! str_contains($block[2], 'var(--ss-focus-ring-inner')) {
                continue;
            }

            return array_values(array_filter(array_map(
                static fn (string $s): string => trim($s),
                explode(',', $block[1])
            )));
        }

        $this->fail('premise: no rule in public/css/storefront-keyboard.css paints with the inner '
            . 'focus tone, so the selector list could not be found. If the two-tone indicator was '
            . 'reshaped, re-point this reader deliberately.');
    }

    /**
     * Every element on a page that is a keyboard stop, by the LIVE HARNESS's own definition.
     *
     * The focusable string is `check-storefront-keyboard-live.cjs`'s, copied with its own name so
     * the two instruments cannot drift into disagreeing about what a stop is. Disabled controls,
     * `type="hidden"` inputs and `tabindex="-1"` are excluded: none of them is a Tab stop, so a
     * ring that never paints on them is not a defect.
     *
     * @return list<array{tag: string, attrs: array<string,string>, classes: list<string>, signature: string}>
     */
    private function keyboardStops(string $html): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($dom);

        /* a[href],area[href],button,input,select,textarea,summary,iframe,object,embed,
           audio[controls],video[controls],[contenteditable]  -- plus anything with a tabindex. */
        $query = '//a[@href] | //area[@href] | //button | //input | //select | //textarea'
            . ' | //summary | //iframe | //object | //embed | //audio[@controls]'
            . ' | //video[@controls] | //*[@contenteditable] | //*[@tabindex]';

        $stops = [];

        foreach ($xpath->query($query) as $node) {
            $attrs = [];

            foreach ($node->attributes ?? [] as $attribute) {
                $attrs[$attribute->name] = $attribute->value;
            }

            if (isset($attrs['disabled'])) {
                continue;
            }
            if (($attrs['type'] ?? '') === 'hidden') {
                continue;
            }
            if (trim($attrs['tabindex'] ?? '') === '-1') {
                continue;
            }
            if (isset($attrs['aria-hidden']) && $attrs['aria-hidden'] === 'true') {
                continue;
            }

            $signature = ($attrs['role'] ?? '') !== ''
                ? 'role="' . $attrs['role'] . '"'
                : (($attrs['type'] ?? '') !== '' ? 'type="' . $attrs['type'] . '"' : '');

            $stops[] = [
                'tag' => $node->nodeName,
                'attrs' => $attrs,
                'classes' => preg_split('/\s+/', trim($attrs['class'] ?? '')) ?: [],
                'signature' => $signature,
            ];
        }

        return $stops;
    }

    /**
     * Does this element match any selector in the rule?
     *
     * Only the LAST compound of a descendant selector is matched, which is the honest reading for
     * this question: the select2 entries are `.a .b .c__field:focus`, and an element that is that
     * field is covered when it is inside that container — which it is, by construction, since
     * select2 builds both. Matching the ancestry too would need a selector engine and would answer
     * a question nobody is asking here.
     */
    private function matchesAny(array $stop, array $selectors): bool
    {
        foreach ($selectors as $selector) {
            $selector = preg_replace('/:(focus-visible|focus|hover|active)\b/', '', $selector) ?? '';
            $parts = preg_split('/\s+/', trim($selector)) ?: [];
            $compound = (string) end($parts);

            if ($compound === '') {
                continue;
            }

            if ($this->compoundMatches($compound, $stop)) {
                return true;
            }
        }

        return false;
    }

    private function compoundMatches(string $compound, array $stop): bool
    {
        $tokens = [];
        preg_match_all('/^[a-zA-Z][a-zA-Z0-9-]*|\.[^.\[\]]+|\[[^\]]+\]/', $compound, $tokens);

        $simple = $tokens[0] ?? [];

        if ($simple === []) {
            return false;
        }

        foreach ($simple as $token) {
            if ($token[0] === '.') {
                if (! in_array(substr($token, 1), $stop['classes'], true)) {
                    return false;
                }

                continue;
            }

            if ($token[0] === '[') {
                $inner = trim($token, '[]');

                if (str_contains($inner, '=')) {
                    [$name, $value] = explode('=', $inner, 2);

                    if (($stop['attrs'][trim($name)] ?? null) !== trim($value, '"\'')) {
                        return false;
                    }

                    continue;
                }

                if (! array_key_exists(trim($inner), $stop['attrs'])) {
                    return false;
                }

                continue;
            }

            if (strtolower($token) !== strtolower($stop['tag'])) {
                return false;
            }
        }

        return true;
    }
}
