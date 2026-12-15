<?php

namespace Tests\Unit\Ui;

use Tests\Support\Ui\MatchesDeclaredOperatorSurfaces;
use Tests\TestCase;

/**
 * `ADM-002` / `SUPPORT-004` — THE OPERATOR SCREENS THIS LANE MEASURED STAY ON THE HARNESS'S LIST.
 * =================================================================================================
 *
 * WHY THIS EXISTS, AND IT IS NOT A STYLE RULE. `ADM-002`'s only open verification residual was that
 * the four-combination contrast harness **had never been run** against its two screens. It has now
 * been run — `/platform/stores` and `/platform/stores/1`, light-en, dark-en, light-ar, dark-ar,
 * 8 of 8 measured, 0 premise failures, 0 contrast findings, eight distinct captures, with
 * `APP_DEBUG=false` and `DEBUGBAR_ENABLED=false` per CLAUDE.md.
 *
 * A LIVE HARNESS RUN IS EVIDENCE, NOT A RATCHET: it needs a dev server and a browser, so nothing in
 * CI can re-run it. What CI *can* assert is that the evidence still describes the product — i.e.
 * that the two paths are still on the harness's surface list and still point at the views that were
 * measured. If either entry were dropped, a later run would pass while measuring neither screen,
 * and this row's evidence would quietly become a statement about nothing. That is the vacuity shape
 * this repository keeps paying for, and the cheapest guard against it is this file.
 *
 * THE RUN WAS FALSIFIED BEFORE IT WAS BELIEVED, which is why 0 findings is reported as a fact
 * rather than a hope: a `#b9bcc2`-on-white span injected into `store_360.blade.php` was reported by
 * the same harness, same surface, same combination, at **1.9:1** with an overall FAIL, and the probe
 * was then reverted (`view:clear` either side, per CLAUDE.md's compiled-Blade mtime trap). So the
 * harness really walks these screens' text; it is not answering 0 because it sees nothing.
 *
 * Comments are stripped before the search: CLAUDE.md records eight occasions on which a census was
 * satisfied by prose *about* the thing it measures, and this file's own docblock names both paths.
 * `StripsSourceComments` is deliberately NOT used — it is the PHP tokenizer, and the harness is a
 * `.cjs` file, so the comment syntaxes are stripped the way `ProductActionOverlayTest` strips CSS.
 */
class OperatorContrastSurfacesStayMeasuredTest extends TestCase
{
    /*
     * THE MATCHER IS SHARED WITH `OperatorContrastSurfaceCensusTest` AS OF 2026-12-13, AND THIS
     * FILE IS THE REASON IT HAD TO BE.
     *
     * `test_every_operator_page_route_is_on_the_harnesss_surface_list` below normalised a declared
     * surface with `preg_replace('#/\d+$#', '/{x}', …)` -- a TRAILING NUMERIC segment and nothing
     * else -- while the Feature census compared segment by segment, pinned by four mutation cases.
     * The crude half could not see two real pairs: `/platform/site-content/home` against
     * `/platform/site-content/{page}` (declared `NOT_A_PAGE` below with a true sentence that was
     * standing in for a matcher limitation), and `SUPPORT-004`'s
     * `/platform/support-console/{grant}/{slice}`, whose four surfaces ARE on the harness's list
     * and which read as undeclared here. A normaliser keyed on one spelling of a parameter is a
     * dangerous-spellings list where a safe set belongs, which is CLAUDE.md's rule, and a second
     * copy of a comparison is its other one.
     */
    use MatchesDeclaredOperatorSurfaces;

    private const HARNESS = 'tests/Support/bin/measure-superadmin-premium-live.cjs';

    /**
     * OPERATOR-GATED GETs THAT ARE NOT PAGES TO LOOK AT, each with the reason it is not measured.
     *
     * The harness's list docblock says the export and action endpoints are excluded because *"there
     * is nothing to look at"*. That was prose; here it is a map, so an exclusion carries a reason
     * and a route that stops existing fails `test_every_declared_exclusion_still_exists`.
     *
     * @var array<string,string>
     */
    private const NOT_A_PAGE = [
        '/order_approve/{id}' => 'An action GET that approves a bank transfer and redirects; no screen.',
        '/order_reject/{id}' => 'An action GET that rejects a bank transfer and redirects; no screen.',
        '/refund/{id}/{user_id}' => 'An action GET that refunds a plan order and redirects; no screen.',
        '/platform/analytics/export' => 'A file download, not a rendered page.',
        '/plan-coupon/create' => 'A create FORM; the list and the detail screen are measured and carry the same chrome.',
        '/plan-coupon/{plan_coupon}/edit' => 'An edit FORM, as above.',
        '/platform/site-content/{page}' => 'The same editor as the measured `/platform/site-content/home`, parameterised.',
        '/super-admin/lynomia-integration/links/{link}/remote-health' => 'A JSON health probe, not a page.',
        '/zid/{storeId}/orders' => 'A declared residual family (`OperatorAreas::RESIDUAL_PREFIXES`), vendored Zid channel.',
        '/zid/{storeId}/webhooks' => 'A declared residual family, as above.',
    ];

    /**
     * Every screen measured is still declared, each beside the view that was measured.
     *
     * `/platform/support-access` is `SUPPORT-004`/`SUPPORT-005`'s operator queue and was added on
     * 2026-12-06 for a reason worth keeping: the 2026-12-01 control-views contrast run covered
     * `/platform/feature-control` and `/platform/maintenance` only, and this screen shipped on
     * 2026-12-05 — so it was the one operator control surface with no appearance measurement at
     * all, and no row said so.
     */
    public function test_the_operator_contrast_harness_still_names_every_measured_screen(): void
    {
        $source = $this->harnessWithoutComments();

        foreach ([
            "['/platform/stores', 'resources/views/superadmin/store_360_index.blade.php']",
            "['/platform/stores/1', 'resources/views/superadmin/store_360.blade.php']",
            "['/platform/support-access', 'resources/views/superadmin/support_access_queue.blade.php']",
            "['/platform/feature-control', 'resources/views/platform/feature_control.blade.php']",
            "['/platform/maintenance', 'resources/views/platform/maintenance.blade.php']",
        ] as $entry) {
            $this->assertStringContainsString(
                $entry,
                $source,
                'the operator contrast harness no longer measures this screen, so a clean run would '
                . 'say nothing about it: ' . $entry
            );
        }
    }

    /** The views the harness names are the views that exist, so the pairing is not aspirational. */
    public function test_the_named_views_exist(): void
    {
        foreach ([
            'resources/views/superadmin/store_360_index.blade.php',
            'resources/views/superadmin/store_360.blade.php',
            'resources/views/superadmin/support_access_queue.blade.php',
            'resources/views/platform/feature_control.blade.php',
            'resources/views/platform/maintenance.blade.php',
        ] as $view) {
            $this->assertFileExists(base_path($view));
        }
    }

    /**
     * THE FOUR COMBINATIONS ARE THE HARNESS'S DEFAULT, so a run with no `--combos` measures all
     * four. `ADM-002`'s residual named the four-combination capture specifically; if the default
     * narrowed, a future reader following the row's own *Next action* would capture fewer.
     */
    public function test_the_four_combinations_are_still_the_default(): void
    {
        $source = $this->harnessWithoutComments();

        $this->assertStringContainsString(
            "arg('combos', 'light-en,dark-en,light-ar,dark-ar')",
            $source,
            'the harness no longer defaults to the four combinations these rows were verified in'
        );
    }

    /**
     * THE MISSING DIRECTION, AND IT CLOSES A HAZARD THE HARNESS'S OWN NOTE NAMED AND LEFT OPEN.
     *
     * That note records FIVE operator screens accumulating on the list unmeasured on 2026-12-01,
     * FOUR before that, says the hand-typed list is the cause, and stops: *"it is a `.cjs` script
     * that needs a browser and a dev server, so it cannot be a PHPUnit ratchet without inverting
     * the dependency. Naming it is the honest stopping point."*
     *
     * **That is true of RUNNING the harness and false of CHECKING ITS LIST.** Comparing the list
     * with the booted route table needs no browser and no server — only this file as text. So the
     * direction that matters is ratcheted here: a new operator page route must be declared, or
     * declared NOT a page with a reason. Nothing can be dropped silently either, because the
     * exclusions are a map and a route that stops existing fails the backward case below.
     *
     * The first run named `platform/operator-access` — `IAM-001`'s own screen, from the slice that
     * built it, which is the honest demonstration that this is not a hazard other people have.
     */
    public function test_every_operator_page_route_is_on_the_harnesss_surface_list(): void
    {
        /* THE LIST SPELLS ITS PARAMETERS FILLED IN (`/platform/stores/1`) because the harness
           drives a browser; the router spells them as placeholders. `surfaceCoversRouteUri()` is
           the one matcher both censuses use -- see the note on the trait at the top of the class
           for the two pairs the normalisation that used to be here could not see. */
        $listed = $this->harnessSurfaces();

        $undeclared = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (! in_array(\App\Http\Middleware\PlatformOperatorOnly::class, (array) $route->getAction('middleware'), true)) {
                continue;
            }

            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $uri = '/'.$route->uri();

            if (array_key_exists($uri, self::NOT_A_PAGE)) {
                continue;
            }

            if ($this->surfaceCoversRouteUri($uri, $listed)) {
                continue;
            }

            $undeclared[] = $uri;
        }

        sort($undeclared);

        $this->assertSame([], $undeclared,
            'these operator-gated GET routes are neither on the contrast harness\'s surface list nor '
            . 'declared not-a-page, so a run can report PASS while never looking at them: '
            . implode(', ', $undeclared));
    }

    /** BACKWARD: every declared exclusion still names a real route, so the map cannot rot. */
    public function test_every_declared_exclusion_still_exists(): void
    {
        $operatorGets = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (in_array(\App\Http\Middleware\PlatformOperatorOnly::class, (array) $route->getAction('middleware'), true)
                && in_array('GET', $route->methods(), true)) {
                $operatorGets['/'.$route->uri()] = true;
            }
        }

        foreach (self::NOT_A_PAGE as $uri => $reason) {
            $this->assertArrayHasKey($uri, $operatorGets,
                $uri.' is declared not-a-page but is no longer an operator-gated GET route; remove the entry');
            $this->assertNotSame('', trim($reason), $uri.' is excluded with no reason');
        }
    }

    /**
     * THE ONE DEFECT THE COMPARISON FOUND, PINNED SO IT CANNOT COME BACK QUIETLY.
     *
     * `/platform/decisions` had never been measured. Its action column — SIX `Open` links, one per
     * queued decision — measured **3.03:1 in dark mode in both languages**, `rgb(108,117,125)` on
     * `rgb(38,43,51)`, against a 4.5 floor: `6/6` controls failing, i.e. the entire column. The ink
     * is Bootstrap's `btn-outline-secondary`, a FIXED grey that is legible on a light card and not
     * on a dark one, which is why a light-only reading would have called the screen clean.
     *
     * `.ss-btn--secondary` takes `var(--ss-fg)` and flips with the theme; it is what
     * `platform/feature_control.blade.php` uses on the equivalent control, and that surface measured
     * clean. `btn` and `btn-sm` are kept — only the pure colour utility was replaced, the one
     * exception this project's add-don't-substitute rule names.
     *
     * The same shape is already pinned for `btn-outline-primary` at 3.07:1 by
     * `PlanCouponScreenLegibilityTest`, so this is the second member of a family rather than a
     * one-off, and the utility should be treated as known-bad on any dark operator surface.
     *
     * COMMENTS ARE STRIPPED, and here that is not a formality: the fix's own Blade comment in that
     * view names `btn-outline-secondary` while explaining why it was removed, so a naive census
     * would read the defect it is recording as still present. CLAUDE.md records eight occasions of
     * exactly this.
     */
    public function test_the_decisions_queue_action_does_not_use_the_fixed_outline_ink(): void
    {
        $view = base_path('resources/views/superadmin/decisions.blade.php');

        $this->assertFileExists($view);

        $source = (string) preg_replace('#\{\{--.*?--\}\}#s', '', (string) file_get_contents($view));

        $this->assertStringNotContainsString('btn-outline-secondary', $source,
            'the decisions queue action is back on Bootstrap\'s fixed outline ink, measured 3.03:1 '
            . 'on rgb(38,43,51) in dark mode on all six rows and in both languages');

        $this->assertStringContainsString('ss-btn--secondary', $source,
            'the decisions queue action no longer declares the design system\'s secondary button, so '
            . 'its ink does not flip with the theme');
    }

    /**
     * THE SECOND DEFECT OF THE SAME FAMILY, AND THE MERCHANT ONE IS THE WORSE OF THE TWO.
     *
     * `subscription/index.blade.php`'s footer carries the two controls a merchant uses to act on
     * their own billing — *Change plan* and *Ask for a custom plan*. Measured 2026-12-06, both
     * labels, both languages, **8 of 8 below the floor**, and unlike the operator instance it fails
     * in LIGHT mode too:
     *
     *     light  4.08:1  rgb(108,117,125) on rgb(238,239,241)
     *     dark   3.36:1  rgb(108,117,125) on rgb(31,35,42)
     *
     * After conversion: 16.88:1 light, 11.81:1 dark, measured on the same chrome.
     *
     * WHY NO INSTRUMENT HAD SEEN IT, which is the part worth keeping: the screen needs the
     * `Manage Plan` permission, the dev fixture merchant did not hold it, and
     * `SubscriptionController::index()` answers a REDIRECT — so anything pointed at
     * `/subscription` rendered `/dashboard` with HTTP 200 and reported it clean. The dashboard even
     * carries four `.ss-btn--secondary` controls of its own at 11.81:1, so the substituted reading
     * looked like a healthy measurement of a healthy screen. Only printing the FINAL URL exposed it,
     * which is the same control the operator harness applies for `redirect()->back()`.
     *
     * `subscription/invoice.blade.php` is converted with it and is deliberately NOT claimed as
     * measured: reaching it needs an issued `plan_invoices` row, and the operator read passes
     * `$issueMissing = false` so no instrument creates a financial document by looking.
     */
    public function test_the_merchant_subscription_controls_do_not_use_the_fixed_outline_ink(): void
    {
        foreach ([
            'resources/views/subscription/index.blade.php',
            'resources/views/subscription/invoice.blade.php',
        ] as $view) {
            $path = base_path($view);

            $this->assertFileExists($path);

            $source = (string) preg_replace('#\{\{--.*?--\}\}#s', '', (string) file_get_contents($path));

            $this->assertStringNotContainsString('btn-outline-secondary', $source,
                $view.' is back on Bootstrap\'s fixed outline ink, measured 4.08:1 LIGHT and 3.36:1 '
                . 'dark on the merchant billing screen');

            $this->assertStringContainsString('ss-btn--secondary', $source,
                $view.' no longer declares the design system\'s secondary button, so its ink does not '
                . 'flip with the theme');
        }
    }

    /**
     * THE CLAIM I OVERSTATED THIS MORNING, PINNED AS THE NARROWER TRUTH IT TURNED OUT TO BE.
     *
     * I wrote that `btn-outline-*` is a known-bad family on any dark operator surface. It is not.
     * `btn-outline-primary` has carried a dark-mode override since an earlier slice measured it
     * failing — `html[data-ss-theme="dark"] body .btn-outline-primary` in `public/css/custom.css`,
     * one of four selectors that arm names as *"the ones that measured failing, not a sweep"* — and
     * `btn-outline-secondary` has no such arm. THAT asymmetry, not the prefix, is why
     * `/platform/decisions` and the subscription footer failed while the three views still carrying
     * `btn-outline-primary` (`platform/analytics`, `/stores`, `/modules/list`) measure clean with
     * their controls really rendered: 1, 5 and 73 controls, 0 failing, four combinations each.
     *
     * And the right fix for `-secondary` is NOT to add it to that arm: the arm paints BRAND ink,
     * which is correct for a primary control and wrong for a neutral one. Per-site conversion to
     * `.ss-btn--secondary` is the fix, which is what both defects got.
     *
     * This test pins the override's existence, so if it is ever removed the three clean readings
     * above stop being explained and somebody re-measures instead of trusting them.
     */
    public function test_premise_the_primary_outline_utility_has_a_dark_override_and_the_secondary_does_not(): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(base_path('public/css/custom.css')));

        $this->assertStringContainsString('html[data-ss-theme="dark"] body .btn-outline-primary', $css,
            'the dark override for btn-outline-primary is gone, so the clean readings on '
            . 'platform/analytics, /stores and /modules/list are no longer explained');

        $this->assertStringNotContainsString('body .btn-outline-secondary', $css,
            'btn-outline-secondary has gained a global arm; the per-site conversions may now be '
            . 'redundant and the reasoning above needs re-reading');
    }

    /**
     * THE THIRD DEFECT OF THE SAME SHAPE — A FIXED INK ON AN OPERATOR CARD — AND THIS ONE FAILS IN
     * LIGHT RATHER THAN IN DARK, WHICH IS WHY NO DARK-FIRST READING FOUND IT.
     *
     * `store/index.blade.php` painted the merchant's NAME and EMAIL with `.text-primary`. In dark
     * mode that is safe: `custom.css` re-points `.text-primary` to the lifted
     * `--ss-brand-ontext-dark`. In LIGHT mode the re-point is scoped to `.dash-header`, so on a
     * card `custom-color.css`'s `body.custom-color .text-primary { color: var(--color-customColor)
     * !important }` wins and the RAW brand paints itself as text on white.
     *
     * AND `body.custom-color` IS NOT THE EXOTIC CASE. The layout sets that class both for a store
     * that typed a colour and for a store that has never chosen one, so it is the default state and
     * the operator's own.
     *
     * MEASURED 2026-12-13, brand as text over a white card: the platform default `#335da8` is
     * 6.42:1 and fine — which is why every rendered reading of this screen passed — four of the ten
     * presets are 2.19:1, 2.49:1, 2.59:1 and 3.66:1, and **63.6% of the colour space
     * `<input type="color">` can emit is below AA**, worst 1.00:1 for a white brand.
     *
     * REPAIRED PER SITE WITH NO STYLESHEET CHANGE, by REMOVING the colour class rather than
     * overriding it — this project's established move for a host utility a later sheet owns, stated
     * in `store-syria-ds.css` beside `.ss-rank__name`. The name takes the normal foreground, the
     * same decision the staff-roster card title made, and the bare `<small>` takes the design
     * system's own `:where(small)` muted foreground, measured 12.93:1 light and 6.18:1 dark.
     *
     * THE GENERAL RULE IS DELIBERATELY NOT CHANGED: a light-mode arm for `.text-primary` outside
     * `.dash-header` would repaint every merchant screen across all 70 modules, which is the class
     * of change `D-25` reserves to the owner. This case covers the operator surface only.
     */
    public function test_the_operator_store_card_does_not_paint_the_merchant_name_in_the_raw_brand(): void
    {
        $view = base_path('resources/views/store/index.blade.php');

        $this->assertFileExists($view);

        $source = (string) preg_replace('#\{\{--.*?--\}\}#s', '', (string) file_get_contents($view));

        /* The premise first: the two elements are still there to be measured. */
        $this->assertMatchesRegularExpression(
            '/<h4[^>]*>\s*\{\{\s*\$user->name\s*\}\}\s*<\/h4>/',
            $source,
            'the operator store card no longer prints the merchant name in an h4, so this case is '
            . 'measuring a screen that has changed shape — re-read it before relaxing anything.'
        );
        $this->assertMatchesRegularExpression(
            '/<small[^>]*>\s*\{\{\s*\$user->email\s*\}\}\s*<\/small>/',
            $source,
            'the operator store card no longer prints the merchant email in a <small>, which is '
            . 'what takes the design system\'s muted foreground.'
        );

        /* THE RATCHET, both elements by name rather than a count of the class in the file. */
        $this->assertDoesNotMatchRegularExpression(
            '/<h4[^>]*\btext-primary\b[^>]*>\s*\{\{\s*\$user->name\s*\}\}/',
            $source,
            'the merchant name is painted in the brand colour again. In light mode that is the RAW '
            . 'brand on a white card: 2.19:1 on theme-2 and below AA for 63.6% of the colours the '
            . 'picker can emit.'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<small[^>]*\btext-primary\b/',
            $source,
            'the merchant email is painted in the brand colour again, and a bare <small> is exactly '
            . 'what the design system\'s muted foreground rule was written for.'
        );
    }

    /** @return list<string> */
    private function harnessSurfaces(): array
    {
        preg_match_all("/\['(\/[^']+)',/", $this->harnessWithoutComments(), $m);

        return $m[1];
    }

    private function harnessWithoutComments(): string
    {
        $path = base_path(self::HARNESS);

        $this->assertFileExists($path, 'the operator contrast harness has moved or been removed');

        // A `.cjs` file, so the PHP tokenizer is the wrong tool: strip `/* */` and `//` the way
        // `ProductActionOverlayTest` strips CSS and Blade comments.
        $source = (string) file_get_contents($path);
        $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);

        return (string) preg_replace('#^\s*//.*$#m', '', $source);
    }
}
