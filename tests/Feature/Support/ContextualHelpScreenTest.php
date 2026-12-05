<?php

namespace Tests\Feature\Support;

use App\Http\Controllers\ContextualHelpController;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Support\Help\ContextualHelp;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Feature\Security\SecurityTestCase;

/**
 * PHASE 06 `SUPPORT-002` — THE WEB HALF OF «مساعدة سياقية»: THE HELP SCREEN AND ITS HEADER CONTROL.
 * =================================================================================================
 *
 * The header's help control resolves the merchant's CURRENT route name to a surface key server-side
 * and links here with it, so a screen gains contextual help by one line in
 * `ContextualHelp::routeSegments()` and no view is edited. `test_the_header_help_control_carries_
 * the_surface_of_the_screen_it_is_on` is the case that proves the resolution really happens on the
 * page rather than only in the unit test.
 *
 * THE REFUSAL IS DRIVEN BY CALLING THE HANDLER DIRECTLY, for the reason CLAUDE.md records twice: a
 * handler-level check behind an `abort()`ing middleware is invisible to an HTTP test.
 *
 * THE SURFACE-LABEL CENSUS STRIPS BLADE COMMENTS FIRST, AND SAYS SO. CLAUDE.md records eight
 * occasions on which a census was satisfied — or broken — by prose ABOUT the thing it measures, one
 * of them a Blade comment containing the very literal being hunted. `Tests\Support\
 * StripsSourceComments` handles PHP and `/* * /`-style comments and deliberately does NOT touch
 * `{{-- --}}`, so this file strips those itself and asserts that the strip removed something.
 */
class ContextualHelpScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const VIEW = 'resources/views/help/index.blade.php';

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(string $language = 'en'): array
    {
        $merchant = $this->makeMerchant(['language' => $language]);
        $store    = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [User::find($merchant->id), $store];
    }

    /** The view source with every `{{-- --}}` block removed. See the class docblock. */
    private function viewWithoutComments(): string
    {
        $path = base_path(self::VIEW);

        $this->assertFileExists($path);

        $raw = (string) file_get_contents($path);

        $stripped = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $raw);

        $this->assertLessThan(
            strlen($raw),
            strlen($stripped),
            'The Blade comment strip removed nothing, so either this view has lost its '
            . 'documentation or the pattern has stopped matching. Either way the census below is '
            . 'now reading prose as if it were markup, which is the failure CLAUDE.md records eight '
            . 'times.'
        );

        return $stripped;
    }

    // =============================================================================================
    // the screen
    // =============================================================================================

    public function test_a_merchant_asking_for_a_surface_is_given_that_screens_guides(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)
            ->get(route('merchant.help', ['surface' => 'products']));

        $response->assertStatus(200);
        $response->assertSee('ss-help-context-end', false);
        $response->assertSee('ss-help-screen-end', false);

        /* The real article titles, from `resources/docs/en/03-products/`. */
        $body = (string) $response->getContent();

        foreach (ContextualHelp::articlesForSurface('products', 'en') as $article) {
            $this->assertStringContainsString(
                e($article['title']),
                $body,
                'The help screen did not print the article `' . $article['id'] . '`.'
            );
        }
    }

    public function test_an_arabic_merchant_reads_arabic_guides_in_a_right_to_left_document(): void
    {
        [$merchant] = $this->merchantWithStore('ar');

        $response = $this->actingAs($merchant)
            ->get(route('merchant.help', ['surface' => 'products']));

        $response->assertStatus(200);

        $body = (string) $response->getContent();

        $this->assertStringContainsString('dir="rtl"', $body);
        $this->assertStringContainsString('مساعدة هذه الشاشة', $body);

        $arabic = ContextualHelp::articlesForSurface('products', 'ar');

        $this->assertNotSame([], $arabic);
        $this->assertStringContainsString(e($arabic[0]['title']), $body);

        /* AND THE ENGLISH TITLE OF THE SAME ARTICLE IS ABSENT, which is what distinguishes "the
           Arabic corpus was served" from "the page happens to contain some Arabic chrome". */
        $english = ContextualHelp::articlesForSurface('products', 'en');

        $this->assertStringNotContainsString(e($english[0]['title']), $body);
    }

    public function test_an_english_merchant_reads_a_left_to_right_document(): void
    {
        [$merchant] = $this->merchantWithStore('en');

        $body = (string) $this->actingAs($merchant)
            ->get(route('merchant.help', ['surface' => 'products']))->getContent();

        $this->assertStringContainsString('dir="ltr"', $body);
        $this->assertStringNotContainsString('dir="rtl"', $body);
    }

    /**
     * SAID OUT LOUD, because a server that quietly showed the full map would hide a drift between
     * the shipped app's surface keys and this build's.
     */
    public function test_a_surface_this_build_does_not_know_is_said_out_loud(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)
            ->get(route('merchant.help', ['surface' => 'wallet']));

        $response->assertStatus(200);
        $response->assertSee('There is no help for that screen yet', false);
        $response->assertDontSee('ss-help-context-end', false);
        /* And the full map is still there, so the merchant is not left on an empty screen. */
        $response->assertSee('All guides', false);
    }

    public function test_no_surface_at_all_lands_on_the_full_map(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)->get(route('merchant.help'));

        $response->assertStatus(200);
        $response->assertSee('All guides', false);
        $response->assertDontSee('There is no help for that screen yet', false);
    }

    public function test_a_hostile_surface_neither_resolves_nor_500s(): void
    {
        [$merchant] = $this->merchantWithStore();

        foreach (['../../etc/passwd', 'products/../orders', '../en/products/add-a-product'] as $hostile) {
            $response = $this->actingAs($merchant)
                ->get(route('merchant.help', ['surface' => $hostile]));

            $response->assertStatus(200);
            $response->assertSee('There is no help for that screen yet', false);
            $response->assertDontSee('ss-help-context-end', false);
        }
    }

    // =============================================================================================
    // the header control
    // =============================================================================================

    /**
     * THE RESOLUTION, ON A REAL PAGE. The merchant opens the product list and the header's help
     * link already carries `surface=products`.
     */
    public function test_the_header_help_control_carries_the_surface_of_the_screen_it_is_on(): void
    {
        [$merchant] = $this->merchantWithStore();

        /*
         * TWO SCREENS, AND NOT THE PRODUCT LIST, FOR A MEASURED REASON.
         *
         * `product.index` was the obvious choice and it answers **302** for a freshly made merchant
         * in this suite -- to `/`, before any view renders -- as do `order.index` (to `dashboard`),
         * `plan.index` and `users.index`. CLAUDE.md records this shape: a merchant with no
         * `add_on_managers` row resolves no activated module and every gate redirects, and a
         * status-code assertion photographs the dashboard as the screen. Measured here: of the
         * mapped segments, `dashboard`, `theme.index` and `profile` answer 200.
         *
         * So the two that render are driven, and they are driven with DIFFERENT surfaces -- a test
         * against one surface cannot tell "the route name was resolved" from "the first entry of
         * the map was printed".
         */
        foreach (['dashboard' => 'overview', 'theme.index' => 'storefront'] as $route => $surface) {
            $body = (string) $this->actingAs($merchant)->get(route($route))->getContent();

            $this->assertStringContainsString(
                e(route('merchant.help', ['surface' => $surface])),
                $body,
                $route . '\'s header help control does not carry `surface=' . $surface . '`. The '
                . 'resolution is server-side from the route name, so these are the only cases that '
                . 'prove it happens on a page rather than only in ContextualHelpTest.'
            );
        }
    }

    /**
     * THE CONTROL IS STILL PRESENT WHERE NOTHING IS MAPPED, and this case had to change shape when
     * the coverage slice landed — which is worth recording rather than quietly rewriting.
     *
     * It used to drive `merchant.announcements` as its unmapped example. `SUPPORT-002`'s coverage
     * work mapped the whole `merchant` segment to the `support` surface, so that route resolves
     * now, and re-measuring the panel found NO merchant-reachable screen left that renders the
     * header and resolves nothing: every remaining unmapped segment is an operator screen, a
     * gateway callback, a data endpoint or sign-in plumbing, and a merchant is refused or
     * redirected before any of them render a header.
     *
     * That is the slice succeeding, and it would have been the wrong reason to delete the case —
     * the branch is still reachable in production, because `Request::route()` can name a route
     * this build does not map (a bookmark, or a route added later). So the control is rendered on
     * a route registered here whose name is asserted to resolve no surface, which tests the
     * component's own contract instead of borrowing a page that happens to be uncovered.
     */
    public function test_the_header_help_control_carries_no_surface_on_an_unmapped_screen(): void
    {
        [$merchant] = $this->merchantWithStore();

        /* THE PREMISE, ASSERTED. Without this the case passes when the name is wrong, when the
           component stops rendering, and when the whole map is empty — three different facts that
           all produce a page with no `surface=` in it. */
        $this->assertNull(
            ContextualHelp::surfaceForRoute(self::UNMAPPED_PROBE_ROUTE),
            'This case needs a route name that resolves NO surface. `' . self::UNMAPPED_PROBE_ROUTE
            . '` resolves one, so it no longer tests the branch it is named for.'
        );

        Route::middleware('web')
            ->get('/' . self::UNMAPPED_PROBE_ROUTE, static fn (): string => Blade::render(
                '<ul><x-ss.contextual-help-link /></ul>'
            ))
            ->name(self::UNMAPPED_PROBE_ROUTE);

        $body = (string) $this->actingAs($merchant)
            ->get('/' . self::UNMAPPED_PROBE_ROUTE)->getContent();

        /* THE CONTROL IS THERE -- its own docblock's rule, that a help affordance must not appear
           and disappear as a merchant moves around the panel. */
        $this->assertStringContainsString('ti ti-help', $body);
        $this->assertStringContainsString(e(route('merchant.help')), $body);

        /* AND IT CARRIES NO SURFACE, so the help screen shows the whole map. */
        $this->assertStringNotContainsString('surface=', $body);
    }

    /**
     * A route name no segment of `ContextualHelp::routeSegments()` claims. Prefixed so it cannot
     * collide with a real first segment, and asserted to resolve nothing before it is relied on.
     */
    private const UNMAPPED_PROBE_ROUTE = 'lane-c-unmapped-help-probe';

    // =============================================================================================
    // the handler's own clause, and the label census
    // =============================================================================================

    public function test_the_handler_itself_refuses_a_customer(): void
    {
        [, $store] = $this->merchantWithStore();

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'Probe',
            'email' => 'helpshopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);

        auth('customers')->login($customer);

        $response = app(ContextualHelpController::class)->index(Request::create('/merchant-help'));

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
        $this->assertSame(route('login'), $response->getTargetUrl());
    }

    public function test_the_same_handler_call_serves_a_merchant_a_view(): void
    {
        [$merchant] = $this->merchantWithStore();
        $this->actingAs($merchant);

        $response = app(ContextualHelpController::class)->index(Request::create('/merchant-help'));

        $this->assertInstanceOf(\Illuminate\Contracts\View\View::class, $response);
        $this->assertSame('help.index', $response->name());
    }

    /**
     * EVERY SURFACE HAS A HEADING, so adding one to `ContextualHelp::SURFACES` cannot leave the
     * screen printing a raw key like `storefront` at a merchant.
     *
     * Reading the VIEW rather than the rendered page, because the fallback `?? $entry['surface']`
     * means a missing label renders as the key and the page still looks fine.
     */
    public function test_every_surface_has_a_heading_on_the_screen(): void
    {
        $source = $this->viewWithoutComments();

        foreach (array_keys(ContextualHelp::SURFACES) as $surface) {
            $this->assertStringContainsString(
                "'" . $surface . "' => __(",
                $source,
                'The surface `' . $surface . '` has no heading in ' . self::VIEW . ', so the screen '
                . 'falls back to printing the raw key at a merchant. Add a LITERAL `__()` entry: a '
                . 'concatenated key is invisible to the translation census and renders as the key '
                . 'itself when it is missing from ar.json.'
            );
        }
    }

    /**
     * AND THE LABELS REALLY REACH THE PAGE, in both languages — the other half of the case above,
     * because reading the source alone cannot tell a declared label from a printed one.
     */
    public function test_the_headings_are_printed_in_both_languages(): void
    {
        [$english] = $this->merchantWithStore('en');
        [$arabic] = $this->merchantWithStore('ar');

        $this->actingAs($english)->get(route('merchant.help'))
            ->assertSee('Staff and permissions', false);

        $this->actingAs($arabic)->get(route('merchant.help'))
            ->assertSee('الموظّفون والصلاحيات', false);
    }

    /**
     * EVERY SURFACE'S HEADING REACHES THE PAGE IN BOTH LANGUAGES, not just the one above.
     *
     * The case above drives a single label, which was enough while there were seven surfaces and
     * is not enough at seventeen: `test_every_surface_has_a_heading_on_the_screen` reads the VIEW
     * and would pass on a label whose `ar.json` row is missing, because Laravel then renders the
     * ENGLISH KEY — a page that looks finished, in the wrong language, with no error anywhere.
     * That is the failure mode the coverage slice made ten times more likely, so it is asserted
     * per surface and in both directions.
     *
     * KEYED ON `ContextualHelp::SURFACES` RATHER THAN ON A LIST OF LABELS, so a surface added
     * later is covered by this case the day it is added rather than the day somebody remembers.
     * The expected strings are the two language files' own rows for the view's literal keys, read
     * at run time: hard-coding seventeen Arabic strings here would be a second copy of `ar.json`
     * to keep in step, which is CLAUDE.md's duplicated-figure rule applied to translations.
     */
    public function test_every_surfaces_heading_reaches_the_page_in_both_languages(): void
    {
        $labels = $this->surfaceLabelKeysFromTheView();

        $this->assertSame(
            array_keys(ContextualHelp::SURFACES),
            array_keys($labels),
            'The view declares a heading for a different set of surfaces than `SURFACES` holds, so '
            . 'this case would silently stop covering one. Compared as an ORDERED set: the help '
            . 'screen prints the map in declaration order.'
        );

        foreach (['en', 'ar'] as $locale) {
            $rows = json_decode(
                (string) file_get_contents(base_path('resources/lang/' . $locale . '.json')),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            [$merchant] = $this->merchantWithStore($locale);
            $body = (string) $this->actingAs($merchant)->get(route('merchant.help'))->getContent();

            foreach ($labels as $surface => $key) {
                $this->assertArrayHasKey(
                    $key,
                    $rows,
                    'The surface `' . $surface . '` uses the label key "' . $key . '", which has no '
                    . 'row in ' . $locale . '.json. Laravel falls back to the KEY, so the heading '
                    . 'renders as English text on an Arabic page with no error raised.'
                );

                $this->assertStringContainsString(
                    e((string) $rows[$key]),
                    $body,
                    'The surface `' . $surface . '` does not print its ' . $locale . ' heading "'
                    . $rows[$key] . '" on the help screen.'
                );

                if ($locale !== 'ar') {
                    continue;
                }

                /*
                 * AND THE ARABIC ROW IS REALLY ARABIC. A MUTATION SURVIVED WITHOUT THIS, which is
                 * why it is here rather than argued: setting `"Your content": "Your content"` in
                 * `ar.json` leaves the assertion above TRUE -- the page contains the row's value,
                 * because the value is the English key -- and an Arabic merchant reads an English
                 * heading with no error anywhere.
                 *
                 * `ArabicInventoryRatchetTest` does hold that degradation repository-wide, by an
                 * exact dispositioned set. This case does not lean on it: that suite is red on
                 * this tree for an unrelated reason (an undispositioned row from another slice),
                 * and a guard that only works while another suite is green is not a guard. Scoped
                 * to these seventeen labels the rule is also simply stronger -- none of them is a
                 * brand name, so none has any business being untranslated.
                 */
                $this->assertMatchesRegularExpression(
                    '/[\x{0600}-\x{06FF}\x{0750}-\x{077F}]/u',
                    (string) $rows[$key],
                    'The surface `' . $surface . '` has an `ar.json` row carrying no Arabic script '
                    . '("' . $rows[$key] . '"). A row left as its English key renders English text '
                    . 'on an Arabic page and raises nothing.'
                );

                $this->assertNotSame(
                    $key,
                    (string) $rows[$key],
                    'The surface `' . $surface . '`\'s Arabic heading is identical to its English '
                    . 'key. None of these seventeen labels is a brand name, so none of them is a '
                    . 'row that should be left untranslated.'
                );
            }
        }
    }

    /**
     * surface key => the LITERAL translation key the view hands `__()`, read out of the view.
     *
     * Comments are stripped first: CLAUDE.md's standing trap is that a census reading comments can
     * be satisfied by prose about the thing it measures, and this file's own header explains the
     * `'<surface>' => __('...')` convention it is scanning for.
     *
     * @return array<string, string>
     */
    private function surfaceLabelKeysFromTheView(): array
    {
        preg_match_all(
            "/'([a-z][a-z0-9-]*)' => __\('((?:[^'\\\\]|\\\\.)*)'\)/",
            $this->viewWithoutComments(),
            $matches,
            PREG_SET_ORDER
        );

        $out = [];

        foreach ($matches as $match) {
            $out[$match[1]] = str_replace("\\'", "'", $match[2]);
        }

        return $out;
    }
}
