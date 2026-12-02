<?php

namespace Tests\Feature\Ui;

use App\Http\Controllers\PowertranzPaymentController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * GAP-663 — THE PLAN-PAYMENT VIEW READ TWO SETTINGS ITS OWN CONTROLLER NEVER PASSED.
 * =================================================================================================
 *
 * `plans/Powertranz-planpayment.blade.php` chooses between four stylesheets on
 * `$setting['cust_darklayout']` and `$setting['SITE_RTL']`, and
 * `PowertranzPaymentController::create()` passed `compact('response')` — nothing else. EVERY read
 * is `isset`-guarded, so nothing errored and nothing logged: every merchant, on every render, in
 * every language, silently got the fourth branch. An Arabic merchant with dark mode on paid for
 * their plan on a light, left-to-right page.
 *
 * WHY THE SETTINGS ARE PASSED RATHER THAN THE BRANCH DELETED. The row offered both and asked for a
 * decision on the evidence. The evidence, measured rather than assumed:
 *
 *   1. THIS IS AN ADMIN-PANEL SURFACE AND THE PANEL HAS BOTH APPEARANCES. `layouts/app.blade.php`
 *      sets `dir` and `data-ss-theme="dark"` on `<html>` for every other merchant screen, from the
 *      same two settings, and derives right-to-left from the merchant's OWN `language` as well.
 *      Deleting the branch would not have been neutral — it would have made "LTR and light for
 *      everyone" the design of a bilingual product's payment page, which §4.1 forbids doing
 *      silently.
 *   2. THE BRANCH IS NOT COPIED BOILERPLATE THAT THE SIBLINGS SHARE. Measured across
 *      `resources/views/`: this is the ONLY view under `plans/` that reads either key. Its own
 *      direct sibling `plans/Powertranz-payment.blade.php` — same controller, same method —
 *      chooses its stylesheet from `$currantLang`, and `plans/cybersourcerequest.blade.php`
 *      hardcodes `style.css`. The pair's other readers are all LAYOUTS. So the view was severed
 *      from a layout's `@php` block, not given a convention.
 *   3. THE ARABIC + DARK BRANCH POINTED AT A STYLESHEET THAT DOES NOT EXIST, and that is the half
 *      that makes "just pass the settings" insufficient on its own. `asset('public/assets/css/
 *      rtl-style-dark.css')` resolves to `/public/...` and the docroot already IS `public/`.
 *      `layouts/app.blade.php` carries the identical branch and had this exact defect fixed in it
 *      (P2-A-01), with its own note recording that the ~100 other `asset('public/...')` sites were
 *      NOT swept. This view is one of them, and it is a payment page: passing the settings without
 *      fixing the path would have shipped a stylesheet-less payment form to the one principal the
 *      branch exists for.
 *
 * WHAT IS DELIBERATELY NOT CHANGED. Nothing the form posts: no field `name`, no `value`, no route,
 * no handler on the receiving side. And no `dir` attribute is added — this document has no `<html>`
 * element at all, which is `GAP-662`, and the row records that adding `dir="rtl"` to a payment page
 * is an owner decision (`J197`). This change selects the stylesheet the view already asked for; it
 * does not answer the direction question.
 */
final class PaymentHandoffAppearanceTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const VIEW = 'resources/views/plans/Powertranz-planpayment.blade.php';

    /**
     * PREMISE. The view still decides from these two keys, so the assertions below are about a
     * decision it is still making. Keyed on the EXPRESSIONS, never on a line — `CLAUDE.md` §3.
     *
     * Blade comments are stripped first. A census that reads comments can be satisfied by prose
     * about its own subject, and the sibling layout's copy of this branch is wrapped in a long
     * `{{-- --}}` note that names the very stylesheets this test looks for.
     */
    public function test_premise_the_view_still_chooses_its_stylesheet_from_these_two_settings(): void
    {
        $source = $this->sourceWithoutComments(self::VIEW);

        foreach (["\$setting['cust_darklayout']", "\$setting['SITE_RTL']"] as $expression) {
            $this->assertStringContainsString($expression, $source,
                self::VIEW . ' no longer reads ' . $expression . ', so this file is asserting '
                . 'against a decision the view has stopped making. Re-read the view.');
        }
    }

    /**
     * NO REGRESSION FOR THE MERCHANT WHO HAS CHOSEN NOTHING, which is every merchant today. This
     * is the one case that passed before the fix as well, and it is here so the fix cannot be
     * mistaken for a change of default.
     */
    public function test_a_merchant_who_has_chosen_nothing_still_gets_the_light_left_to_right_sheet(): void
    {
        $this->assertSame('/assets/css/style.css', $this->mainStylesheetFor([]));
    }

    public function test_a_merchant_with_dark_mode_on_gets_the_dark_stylesheet(): void
    {
        $this->assertSame('/assets/css/style-dark.css',
            $this->mainStylesheetFor(['cust_darklayout' => 'on']),
            'The merchant has dark mode on in their panel and the plan-payment page ignored it.');
    }

    public function test_a_merchant_whose_panel_is_right_to_left_gets_the_rtl_stylesheet(): void
    {
        $this->assertSame('/assets/css/style-rtl.css',
            $this->mainStylesheetFor(['SITE_RTL' => 'on']));
    }

    /**
     * THE LANGUAGE DERIVATION, which is the half a `SITE_RTL` row cannot express. The panel layout
     * forces right-to-left for `ar` and `he` whatever the setting says, because the merchant's own
     * `language` column is the stronger signal. An Arabic merchant with no `SITE_RTL` row is the
     * ordinary case, not an edge one.
     */
    public function test_an_arabic_merchant_gets_the_rtl_sheet_with_no_site_rtl_row_at_all(): void
    {
        $this->assertSame('/assets/css/style-rtl.css',
            $this->mainStylesheetFor([], 'ar'));
    }

    /**
     * BOTH ON. The branch that existed, was never reached, and pointed at nothing.
     *
     * Asserted as a FILE ON DISK and not merely as a string, because the string that was there
     * looked right: `/public/assets/css/rtl-style-dark.css` differs from the real path by one
     * segment and answers 404. A test that pinned the href would have passed on the broken value.
     */
    public function test_the_arabic_dark_branch_links_a_stylesheet_that_is_really_on_disk(): void
    {
        $href = $this->mainStylesheetFor(['cust_darklayout' => 'on', 'SITE_RTL' => 'on']);

        $this->assertSame('/assets/css/rtl-style-dark.css', $href);

        $this->assertFileExists(public_path(ltrim($href, '/')), sprintf(
            'The Arabic + dark branch links %s, which is not a file under public/. This is '
            . '`#main-style-link` — THE layout stylesheet — so the merchant gets a payment form '
            . 'with no layout CSS at all. P2-A-01 is the same defect in layouts/app.blade.php.',
            $href));
    }

    /** Every branch links a real file, so none of the four can rot unnoticed. */
    public function test_every_one_of_the_four_branches_links_files_that_exist(): void
    {
        $missing = [];

        foreach ([
            'light LTR'  => [[], 'en'],
            'dark LTR'   => [['cust_darklayout' => 'on'], 'en'],
            'light RTL'  => [['SITE_RTL' => 'on'], 'en'],
            'dark RTL'   => [['cust_darklayout' => 'on', 'SITE_RTL' => 'on'], 'en'],
        ] as $label => [$settings, $language]) {
            foreach ($this->stylesheetsFor($settings, $language) as $href) {
                $relative = ltrim((string) parse_url($href, PHP_URL_PATH), '/');

                if (! is_file(public_path($relative))) {
                    $missing[] = $label . ' -> ' . $href;
                }
            }
        }

        $this->assertSame([], $missing,
            "A branch of the plan-payment page links a stylesheet that is not on disk:\n  "
            . implode("\n  ", $missing));
    }

    /**
     * THE RESOLVER IS A COPY OF THE PANEL LAYOUT'S DERIVATION, AND THIS IS THE CONTROL ON THAT.
     *
     * `CLAUDE.md` records the cost of a decision written twice: "a test that drives one copy of a
     * print that is written twice leaves the other open", and eleven docblocks carrying a stale
     * model-caching figure that nothing asserted. `PanelAppearance::forHandoffPage()` mirrors
     * three facts out of `layouts/app.blade.php`, so if the layout changes its mind the copy must
     * be told. Each fact is keyed on the EXPRESSION — a line number would rot on the next
     * insertion above it, and this layout is 900 lines that grow.
     *
     * Blade comments are stripped first, and that is load-bearing rather than tidy here: this
     * layout's own `{{-- --}}` notes quote `rtl-style-dark.css`, `style-dark.css` and
     * `cust_darklayout` while explaining what they are for, so a census over the raw file is
     * satisfied by prose about its own subject.
     */
    public function test_the_panel_layout_still_states_the_three_facts_the_resolver_copies(): void
    {
        $layout = $this->sourceWithoutComments('resources/views/layouts/app.blade.php');

        $facts = [
            "\App\Models\Utility::GetValueByName('cust_darklayout')"
                => 'the dark-mode key is read through the host setting reader',
            "\App\Models\Utility::GetValueByName('SITE_RTL')"
                => 'the right-to-left key is read through the host setting reader',
            "\$setting['currantLang'] == 'ar' || \$setting['currantLang'] == 'he'"
                => 'right-to-left is forced for ar and he whatever the setting says',
        ];

        $moved = [];

        foreach ($facts as $expression => $what) {
            if (! str_contains($layout, $expression)) {
                $moved[] = $what . '  (looked for: ' . $expression . ')';
            }
        }

        $this->assertSame([], $moved, sprintf(
            "layouts/app.blade.php no longer states %d of the three facts that\n"
            . "App\\Support\\Appearance\\PanelAppearance::forHandoffPage() copies out of it:\n  %s\n"
            . 'The resolver is a COPY of the layout\'s derivation, not a second opinion about it. '
            . 'Re-read the layout and bring the copy with it, or the payment hand-off pages will '
            . 'drift away from the panel they belong to.',
            count($moved),
            implode("\n  ", $moved)));
    }

    /**
     * And the layout really does pick the merchant's own bag for a merchant — the branch that
     * decides WHOSE settings these are. A string comparison on `type`, because this codebase has
     * no super-admin gate.
     */
    public function test_the_panel_layout_still_reads_the_merchants_own_settings_bag(): void
    {
        $layout = $this->sourceWithoutComments('resources/views/layouts/app.blade.php');

        $this->assertStringContainsString("auth()->user()->type == 'admin'", $layout);
        $this->assertStringContainsString('getAdminAllSetting()', $layout);
        $this->assertStringContainsString('getSuperAdminAllSetting()', $layout);
    }

    /* ======================================================= the drive and the measurement ===== */

    /** @return list<string> every stylesheet href the rendered page links, in order */
    private function stylesheetsFor(array $settings, string $language = 'en'): array
    {
        $html = $this->renderFor($settings, $language);

        preg_match_all('/<link[^>]+rel="stylesheet"[^>]*>/i', $html, $tags);

        $hrefs = [];

        foreach ($tags[0] as $tag) {
            if (preg_match('/href="([^"]+)"/i', $tag, $m)) {
                $hrefs[] = str_replace(config('app.url'), '', $m[1]);
            }
        }

        $this->assertNotSame([], $hrefs,
            'The page linked no stylesheet at all, so this test would pass against nothing.');

        return $hrefs;
    }

    /** The `#main-style-link` href — the one the four-way branch chooses. */
    private function mainStylesheetFor(array $settings, string $language = 'en'): string
    {
        $html = $this->renderFor($settings, $language);

        $this->assertMatchesRegularExpression('/id="main-style-link"/', $html,
            'The page has no #main-style-link, so there is no layout stylesheet to measure.');

        preg_match('/<link[^>]+id="main-style-link"[^>]*>/i', $html, $tag);
        preg_match('/href="([^"]+)"/i', $tag[0], $m);

        return str_replace(config('app.url'), '', $m[1]);
    }

    /**
     * THE HANDLER IS CALLED DIRECTLY, not over HTTP. `CLAUDE.md` §1: a handler-level check behind
     * an `abort()`ing middleware is invisible to an HTTP test, and `plan.pay.with.Powertranz`'s
     * entry point is reached only after a gateway has answered. Driving `create()` itself measures
     * the thing this change touches — what the controller hands the view — and nothing else.
     */
    private function renderFor(array $settings, string $language = 'en'): string
    {
        [$merchant, $store] = $this->makeTenant();

        $merchant->language = $language;
        $merchant->save();

        foreach ($settings as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name,
                'value' => $value,
                'created_by' => $merchant->id,
                'store_id' => $store->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /* `getAdminAllSetting()` memoises the principal under `user_<id>`, and the appearance keys
           are read through it. A row inserted after a warm read changes nothing anything reads --
           CLAUDE.md's third cache. */
        \Illuminate\Support\Facades\Cache::flush();

        Auth::login($merchant->fresh());

        $this->assertSame('admin', Auth::user()->type,
            'The fixture principal is not a merchant, so the layout branch under test is not the '
            . 'one a merchant takes.');

        $plan = DB::table('plans')->insertGetId([
            'name' => 'Appearance Harness Plan ' . $this->uniqueFixtureRef(),
            'price' => 10,
            'themes' => '[]',
            'storage_limit' => '100',
            'shipping_method' => 'on',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $request = Request::create('/plan/powertranz', 'POST', [
            'plan_id' => Crypt::encrypt($plan),
            'coupon' => '',
        ]);

        $response = (new PowertranzPaymentController)->create($request);

        $html = $response->render();

        /* PREMISE: the page really rendered the payment form. An error page or a stub would give
           every assertion above a clean run over nothing. */
        $this->assertStringContainsString('PowerTranz_card_number', $html,
            'The rendered page is not the PowerTranz payment form.');

        return $html;
    }
}
