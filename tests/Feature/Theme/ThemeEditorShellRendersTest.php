<?php

namespace Tests\Feature\Theme;

use App\Models\Addon;
use App\Models\AddOnManager;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-E-03` — THE EDITOR REALLY RENDERS, AND THE PREMISE THE BROWSER CAPTURE RESTS ON.
 * =================================================================================================
 *
 * The four-combination capture of this surface lives in
 * `docs/development/phase-3/evidence/p03-b02-theme-editor-shell/` and is driven by
 * `tests/Support/bin/measure-lynomia-merchant-live.cjs`, which asserts the LANDED PATH and the
 * `h1` for every cell. That harness needs a dev server and a seeded fixture, so it cannot run in
 * CI. THIS FILE IS WHAT CI HOLDS INSTEAD: the same question — did the request land on the screen it
 * asked for, as a merchant holding `Manage Themes` — asked against the real routes.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY "ASSERT THE LANDED PATH, NOT THE STATUS" MEANS SOMETHING DIFFERENT HERE, AND BOTH ARE NEEDED
 * ------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` records the trap: with `add_on_managers` empty, `ActivatedModule()` resolves nothing
 * and a module gate answers `redirect()->route('dashboard')` — **HTTP 200 on the dashboard, which a
 * status-code assertion photographs as the screen.** That 200 is what a BROWSER sees, because a
 * browser follows the redirect. Laravel's test client does NOT follow redirects by default, so the
 * same refusal arrives here as a 302 — and `assertOk()` would catch it.
 *
 * SO THE TRAP IS NOT ABSENT, IT IS RESHAPED, and two of its three forms still reach this file:
 *
 *   1. `->followingRedirects()` restores the browser's behaviour exactly, 200 and all. Every
 *      positive case below is driven BOTH ways, and the dashboard's own heading is forbidden, so a
 *      refusal cannot pass as the screen in either shape.
 *   2. A LAYOUT THAT `@yield`s NEVER PRINTS A `$slot`. A view in the `<x-…-layout>` shape renders
 *      perfect chrome, HTTP 200 and an EMPTY CONTENT AREA — measured in this repository in all four
 *      combinations. No status assertion can see that, and neither can a heading assertion: the
 *      heading is in the chrome. Each case therefore names content that only the view itself can
 *      produce.
 *
 * AND THE PREMISE IS ASSERTED IN BOTH DIRECTIONS. `test_premise_the_editor_routes_are_not_module
 * _gated` shows these routes open with `add_on_managers` EMPTY — the state the whole suite runs in
 * — so the positives below are not quietly measuring a fixture; and
 * `test_a_refusal_is_a_redirect_whose_followed_page_is_the_dashboard` drives a principal the gate
 * refuses and shows the dashboard really does arrive as a 200 with its own heading, so the
 * `forbid` half of every positive assertion is known to bite.
 */
class ThemeEditorShellRendersTest extends TestCase
{
    use RefreshDatabase;

    /** The five views `P03-E-03` names, as the routes that render them. */
    private const SURFACES = [
        'index' => '/theme-customize',
        'pages' => '/theme-customize/stylique/pages',
        'section editor (+ version panel)' => '/theme-customize/stylique/page/header',
        'order screen' => '/theme-customize/stylique/pages/order/home',
    ];

    private User $merchant;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = User::forceCreate([
            'name' => 'Shell Owner', 'email' => 'shell-o@example.test', 'password' => bcrypt('x'),
            'type' => 'admin', 'created_by' => 1, 'email_verified_at' => now(), 'language' => 'en',
        ]);
        $this->store = Store::create([
            'name' => 'Shell Shop', 'email' => 'shell-s@example.test', 'slug' => 'shell-shop',
            'theme_id' => 'stylique', 'created_by' => $this->merchant->id,
            'is_active' => 1, 'default_language' => 'en',
        ]);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        /*
         * `Manage Themes`, BECAUSE THE REQUIREMENT NAMES IT — and it is worth being clear that it
         * is not what lets this principal in. `ThemeEditorGate` admits the verified tenant OWNER
         * with no permission row at all, which `ThemeEditorAuthorizationMatrixTest::test_the_owner
         * _can_open_the_editor_without_holding_the_permission` pins. Granting it here makes the
         * capture's principal and this test's principal the same person.
         */
        $role = Role::create([
            'name' => 'shell-owner', 'display_name' => 'Shell Owner', 'description' => '',
            'created_by' => $this->merchant->id,
        ]);
        $permission = Permission::firstOrCreate(
            ['name' => 'Manage Themes'],
            ['display_name' => 'Manage Themes', 'guard_name' => 'web']
        );

        if (! DB::table('permission_role')
            ->where('permission_id', $permission->id)->where('role_id', $role->id)->exists()) {
            $role->givePermission($permission);
        }

        $this->merchant->addRole($role);
        $role->flushCache();
        $this->merchant->flushCache();

        /*
         * `addons` IS WHAT THE INDEX FILTERS ON, and it is a different table from
         * `add_on_managers` despite the name. `ThemeCustomizeController::index()` renders a card
         * only `@if (in_array($folder, $addons))`, where `$addons = Addon::where('status','1')`.
         * `AddonSeeder` creates these three and `DatabaseSeeder` calls it, so a real install has
         * them — but `RefreshDatabase` runs migrations only. MEASURED on a fixture without them:
         * `/theme-customize` renders an empty card, HTTP 200, heading "Themes", in all four
         * combinations, which is a screen that satisfies every premise and shows nothing.
         */
        foreach (['stylique', 'greentic', 'techzonix'] as $theme) {
            Addon::create(['theme_id' => $theme, 'status' => 1]);
        }
        (new Addon())->flushCache();
    }

    /**
     * Follow a redirect chain by hand, with a cap, and FAIL on a loop rather than hanging.
     *
     * `->followingRedirects()` is unbounded: `while ($response->isRedirect())`. That is not a
     * theoretical objection -- it hung this very file for ten minutes, and the cause is worth
     * recording because it is a property of the product and not of the test client.
     *
     * `ThemeEditorAccess` refuses with `redirect()->back()`, and `StartSession::storeCurrentUrl()`
     * stores the previous URL for EVERY GET that resolves a route, with NO redirect check
     * (verified in `vendor/laravel/framework/.../StartSession.php`). So a refused GET sets the
     * session's previous URL to the URL that was just refused, and a SECOND GET to the same URL,
     * with no other GET in between, sends the caller back to it for ever.
     *
     * A browser normally breaks that by following the first redirect, which is itself a GET and
     * overwrites the previous URL -- so this is a narrow door (a reload that is not followed, an
     * XHR, a prefetch), and it is reported as a hazard rather than claimed as a user-facing
     * defect. What matters here is that a test must not meet it as a hang.
     */
    private function follow(\Illuminate\Testing\TestResponse $response, string $from): \Illuminate\Testing\TestResponse
    {
        $seen = [$from];

        for ($hop = 0; $hop < 8 && $response->isRedirect(); $hop++) {
            $location = (string) $response->headers->get('Location');
            $path = parse_url($location, PHP_URL_PATH) ?: '/';

            $this->assertNotContains(
                $path,
                $seen,
                'the refusal chain loops: ' . implode(' -> ', $seen) . ' -> ' . $path
            );

            $seen[] = $path;
            $response = $this->get($location);
        }

        $this->assertFalse(
            $response->isRedirect(),
            'still redirecting after 8 hops: ' . implode(' -> ', $seen)
        );

        return $response;
    }

    /** The page's own `<h1>`, which `layouts/app.blade.php` fills from `@section('page-title')`. */
    private function heading(string $html): string
    {
        $this->assertSame(
            1,
            preg_match('/<h1[^>]*ss-page-title[^>]*>(.*?)<\/h1>/s', $html, $m),
            'the layout no longer renders exactly one page title; re-read this helper.'
        );

        return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5));
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    #[Test]
    public function test_premise_the_editor_routes_are_not_module_gated(): void
    {
        /*
         * THE HALF THIS FILE DEPENDS ON, ASSERTED RATHER THAN ASSUMED. `CLAUDE.md`: a WorkDo module
         * page is REACHABLE only when an `add_on_managers` row exists, because `ActivatedModule()`
         * intersects the owner's activations with `Module::getByStatus(1)`, which IS
         * `AddOnManager::where('is_enable', …)`. The theme editor is declared in `routes/web.php`
         * behind `theme.editor` and is NOT a module, so it must open with that table empty — and
         * the whole suite runs with it empty, so if that were wrong every positive below would be
         * measuring a dashboard.
         */
        $this->assertSame(
            0,
            AddOnManager::query()->count(),
            'PREMISE: this suite is supposed to run with add_on_managers empty.'
        );

        foreach (self::SURFACES as $name => $uri) {
            $response = $this->actingAs($this->merchant)->get($uri);

            $this->assertSame(
                200,
                $response->getStatusCode(),
                $name . ' (' . $uri . ') did not open with add_on_managers empty, so these routes '
                . 'ARE module-gated and every other assertion in this file is about the dashboard.'
            );
        }
    }

    #[Test]
    public function test_a_refusal_is_a_redirect_whose_followed_page_is_the_dashboard(): void
    {
        /*
         * THE NEGATIVE CONTROL FOR EVERY `forbid the dashboard` ASSERTION BELOW. Without it,
         * "the heading is not Dashboard" is a sentence that could be true because the dashboard's
         * heading is something else entirely.
         *
         * THE FIRST PRINCIPAL CHOSEN FOR THIS WAS WRONG AND THE TEST SAID SO, which is worth
         * recording because it is the gate behaving CORRECTLY. Another tenant's OWNER, asking for
         * this store by `?store_id=`, lands on `Theme Customize` — their own. The gate resolves
         * the store from the PRINCIPAL (`storeIdForSelfService`) and never from request input, so
         * a caller-supplied `store_id` changes nothing and there is no refusal to observe. A
         * predicate built from request input is not a tenant check, and this is the other side of
         * that rule: it is not a refusal either.
         *
         * So the principal is a `staff` member of this tenant holding no permission — the row
         * `ThemeEditorAuthorizationMatrixTest` drives as `zero-permission staff`.
         */
        $staff = User::forceCreate([
            'name' => 'Shell Staff', 'email' => 'shell-st@example.test', 'password' => bcrypt('x'),
            'type' => 'staff', 'created_by' => $this->merchant->id,
            'email_verified_at' => now(), 'language' => 'en',
        ]);
        $staff->current_store = $this->store->id;
        $staff->save();

        $this->actingAs($staff);

        $refused = $this->get('/theme-customize/stylique/page/header');

        $this->assertSame(
            302,
            $refused->getStatusCode(),
            'PREMISE: zero-permission staff are supposed to be refused by `theme.editor`.'
        );

        $followed = $this->follow($refused, '/theme-customize/stylique/page/header');

        $this->assertSame(
            200,
            $followed->getStatusCode(),
            'PREMISE: a refusal that is followed is supposed to arrive as a 200 — that is the trap.'
        );

        $this->assertSame(
            'Dashboard',
            $this->heading($followed->getContent()),
            'PREMISE: a refused request is supposed to land on the dashboard, which is why every '
            . 'positive case below forbids that heading. If this changed, those assertions no '
            . 'longer bite and must be re-pointed rather than left.'
        );
    }

    // =============================================================================================
    //  THE FOUR SCREENS
    // =============================================================================================

    #[Test]
    public function test_every_editor_screen_lands_on_itself_for_a_merchant_holding_manage_themes(): void
    {
        foreach (self::SURFACES as $name => $uri) {
            foreach ([false, true] as $follow) {
                $this->actingAs($this->merchant);
                $response = $this->get($uri);

                if ($follow) {
                    $response = $this->follow($response, $uri);
                }

                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    $name . ' (' . $uri . ') answered ' . $response->getStatusCode()
                    . ($follow ? ' after following redirects' : ' without following redirects')
                );

                $heading = $this->heading($response->getContent());

                $this->assertNotSame(
                    'Dashboard',
                    $heading,
                    $name . ' (' . $uri . ') landed on the dashboard. That is HTTP 200 with a fully '
                    . 'rendered page, and a status assertion reads it as a pass.'
                );
                $this->assertContains(
                    $heading,
                    ['Themes', 'Theme Customize'],
                    $name . ' (' . $uri . ') rendered the heading "' . $heading . '".'
                );
            }
        }
    }

    #[Test]
    public function test_every_editor_screen_renders_its_own_content_and_not_only_chrome(): void
    {
        /*
         * THE `$slot` TRAP, WHICH NO STATUS AND NO HEADING CAN SEE. The heading comes from the
         * layout, so a view that produced nothing at all would satisfy the test above completely.
         * Each string below can only come from the view named beside it.
         */
        foreach ([
            '/theme-customize' => ['index.blade.php', ['ss-theme-card', 'Live on your storefront', 'Make Active']],
            '/theme-customize/stylique/pages' => ['pages.blade.php', ['Header settings such as', 'ss-card__footer']],
            '/theme-customize/stylique/page/header' => ['customize.blade.php', ['Jump To Page', 'Jump To Settings', 'ss-navlist', 'data-ss-version-panel']],
            '/theme-customize/stylique/pages/order/home' => ['order.blade.php', ['ss-sort-list', 'data-ss-order-item', 'Save Changes']],
        ] as $uri => [$view, $needles]) {
            $html = $this->actingAs($this->merchant)->get($uri)->getContent();

            foreach ($needles as $needle) {
                $this->assertStringContainsString(
                    $needle,
                    $html,
                    $uri . ' rendered chrome but not ' . $view . "'s own content (missing: "
                    . $needle . '). A layout that @yields never prints a $slot it was handed.'
                );
            }
        }
    }

    #[Test]
    public function test_every_editor_screen_links_the_editor_stylesheet_it_is_styled_by(): void
    {
        /*
         * THE SHEET IS PUSHED BY THE VIEW, NOT LINKED BY THE LAYOUT — the layout is shared chrome
         * on every merchant screen and all 70 vendored modules, which is `D-25` and the owner's.
         * A push that lands in the wrong stack, or a view that is refactored and loses it, leaves
         * a screen with the right markup and no theme-editor rules at all: the design-system
         * classes still paint, but the theme card's media box, the navigation rail and the four
         * rules that were a `<style>` block do not. Asserted in the RESPONSE rather than in the
         * source, so a broken stack name fails.
         */
        foreach (self::SURFACES as $name => $uri) {
            $this->assertStringContainsString(
                'css/store-syria-theme-editor.css',
                $this->actingAs($this->merchant)->get($uri)->getContent(),
                $name . ' (' . $uri . ') does not link the editor stylesheet.'
            );
        }
    }

    #[Test]
    public function test_the_index_shows_an_empty_state_rather_than_an_empty_card(): void
    {
        /*
         * MEASURED, AND IT IS WHY THE FIRST REAL CAPTURE OF THIS SCREEN WAS OF NOTHING. With no
         * enabled `addons` row the loop renders no card and the view had no `@else`, so the
         * merchant got a blank white bar under a correct heading. Every premise a capture can
         * assert — landed path, `h1`, HTTP status — holds on that screen.
         */
        Addon::query()->delete();
        (new Addon())->flushCache();

        $html = $this->actingAs($this->merchant)->get('/theme-customize')->getContent();

        $this->assertSame('Themes', $this->heading($html), 'the premise: the heading is still right');
        $this->assertStringNotContainsString('ss-theme-card', $html, 'a theme card rendered anyway');
        $this->assertStringContainsString('No themes available', $html, 'no empty state rendered');
        $this->assertStringContainsString('ss-empty', $html);
    }

    #[Test]
    public function test_the_section_editor_offers_exactly_one_save_control(): void
    {
        /*
         * The settings card used to carry a submit labelled `Save` in its header AND an identical
         * one in its footer, both posting `#setting-form`. Asserted on the RENDERED page rather
         * than on the source, because the source assertion
         * (`ThemeEditorShellDesignSystemTest::test_the_section_editor_offers_one_save_and_not_two`)
         * cannot see a second one arriving from a partial or a component.
         */
        $html = $this->actingAs($this->merchant)->get('/theme-customize/stylique/page/header')->getContent();

        preg_match_all('/<(?:button|input)\b[^>]*type="submit"[^>]*>(?:\s*([^<]*))?/s', $html, $m);

        $saves = 0;

        foreach ($m[0] as $index => $tag) {
            $label = trim($m[1][$index] ?? '');

            if ($label === 'Save' || str_contains($tag, 'value="Save"')) {
                $saves++;
            }
        }

        $this->assertSame(
            1,
            $saves,
            'the section editor rendered ' . $saves . ' controls labelled Save.'
        );
    }
}
