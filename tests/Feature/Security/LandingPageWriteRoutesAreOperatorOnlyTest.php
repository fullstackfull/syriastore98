<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Support\ModuleRouteManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * GAP-391 — THE WHOLE LANDING-PAGE CMS WAS WRITABLE BY ANY SIGNED-IN USER, NOT ONLY ITS HOME PAGE.
 * =================================================================================================
 *
 * P1-SEC-85 closed `Route::resource('homesection', ...)` — eight keys, one controller — after
 * measuring that `Workdo\LandingPage\...\HomeController::index()` is the only authorization
 * reference in that file, so the READ was gated and the WRITES were not. **The same shape is in
 * every other controller of the same module.** Measured 2026-11-30 by
 * `tests/Support/Security/bin/census-landing-page-authorization.php` — comment-stripped through
 * `token_get_all()`, because this module `//`-es out three real permission checks and a census that
 * read comments would invert the finding. Over nineteen controllers and 225 methods: **13 gate on
 * the operator** (twelve `index()` methods plus `LandingPageController::seoView()`), **13 gate on a
 * permission** (five `index()` methods plus `MarketPlaceController`'s eight `*index()` readers),
 * **2 read the principal and decide nothing** (`OwnerMenuController::store()` and
 * `::manageOwnermenu()` stamp `created_by`; counted apart, because folding them into the gates
 * would overstate the coverage), and **197 carry no authorization reference at all** — no
 * `isAbleTo`, no `'super admin'`, no `authorize`, no `Gate::`, no `can(`. So 18 of the 19
 * controllers gate their LISTING method and nothing else, and `PixelController` gates nothing and
 * is the one controller with no routed method, which is why it needs nothing.
 *
 * WHY `operator` IS COMPELLED BY THE SCHEMA RATHER THAN CHOSEN, exactly as it was for `homesection`
 * and `join_us`. Every table the module writes is GLOBAL:
 *
 *     landing_page_settings      id, name (unique), value, timestamps
 *     marketplace_page_settings  id, name, value, module, timestamps
 *     join_us                    id, email (unique), timestamps
 *     owner_menus                id, name, content, created_by, timestamps
 *     owner_menu_items           id, menu_id, title, slug, type, icon, target, timestamps
 *     owner_menu_settings        id, menus_id, enable_*, created_by, timestamps
 *
 * Not one carries `store_id`, so `store-row:<table>:<param>` is not merely the wrong rule here — it
 * is impossible: `ComparesRowOwnership::readRowStore()` has no column to read. And the module's own
 * `PermissionTableSeeder` grants all fifteen of its permissions to the `super admin` ROLE alone,
 * while `RolePolicy::grantableNames()` lets a tenant grant only names its own tenant owner holds —
 * so no merchant can come to hold `Manage LandingPage` or `Manage Marketplace` through the product.
 * The module itself says this content is the platform's; nothing is taken from a merchant who had a
 * claim to it.
 *
 * WHAT THE ROWS REACH. `App\Http\Controllers\HomeController::Landing()` renders
 * `landing-page::layouts.landingpage` for an ANONYMOUS visitor whenever `display_landing` is `on`,
 * which is the seeded default, and that layout prints `topbar_notification_msg`, `plan_heading`,
 * `plan_description`, `site_description`, `joinus_heading` and `joinus_description` through `{!! !!}`.
 * `layouts.custompage` does the same for `menubar_page_name`, `menubar_page_contant` and the three
 * testimonial fields, and `HomeController::Pricing()` renders `layouts.pricing` and
 * `layouts.marketplace` for a visitor who is not signed in. The platform's login screen
 * (`resources/views/layouts/guest.blade.php`) reads `owner_menu_settings` for `created_by = 1` and
 * renders the `owner_menus` row it names — escaped there, so that limb is an integrity defect
 * rather than a script one, and it is still the operator's navigation being rewritten.
 *
 * NO VENDORED FILE IS EDITED. The control is the host-side manifest
 * `App\Support\ModuleRouteManifest::ADMINISTRATIVE`, read by `ModuleAdministrativeRouteGuard`,
 * which is registered on the `web` group and was already on every one of these requests with no
 * rule to apply.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS FILE CAN MEASURE A MODULE AT ALL, which is not true of most of them.
 *
 * CLAUDE.md: a WorkDo module loads only if a test inserts an `add_on_managers` row, so the suite is
 * structurally blind to module code. `LandingPage` is one of the two exceptions —
 * `PackageServiceProvider::register()` carries `$staticAddons = ['LandingPage', 'LynomiaChat']` —
 * and that exception is the whole reason GAP-391 is reachable on every install rather than only
 * where somebody enabled something. It is asserted here as a PREMISE, in both directions, rather
 * than taken from the instruction file: with the table empty this module's provider, routes and
 * views resolve and a non-static module's do not.
 *
 * AND THE REFUSAL IS KEYED ON ITS REASON, NOT ON A STATUS. With `add_on_managers` empty every
 * module gate answers `redirect()->route('dashboard')`, and so does this guard — but with the flash
 * `Permission denied`, which the module's own handlers (`Permission Denied.`, `Permission Denied!`)
 * and `PlanModuleCheck` (`Permission denied ` — trailing space) do not produce. Asserting the
 * landed path AND that string is what separates "the guard refused this" from "something else did".
 */
final class LandingPageWriteRoutesAreOperatorOnlyTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * The guard's refusal for a signed-in principal, as the TRANSLATOR renders it.
     *
     * NOT A LITERAL, AND NOT `'Permission denied'` EITHER — MEASURED, BECAUSE THE FIRST VERSION OF
     * THIS FILE GOT IT WRONG AND THE WRONG ANSWER WAS INTERESTING. `ModuleAdministrativeRouteGuard::deny()`
     * flashes `__('Permission denied')`, and `resources/lang/en.json` maps that key to
     * **`'Permission denied '` with a TRAILING SPACE**. So:
     *
     *     __('Permission denied')   -> 'Permission denied '      (this guard)
     *     __('Permission denied ')  -> 'Permission denied '      (PlanModuleCheck, key not in en.json)
     *
     * ONE DOCUMENT IN THIS REPOSITORY SAYS OTHERWISE, AND THIS FILE NAMED THE WRONG ONE FIRST.
     * `.claude/skills/store-syria-laravel-tenancy/SKILL.md` §6 item 16 says this guard's flash
     * *"differs from the plan gate's `Permission denied `"*. **In English it does not: the two are
     * byte-identical**, because the translator maps the guard's key onto the plan gate's literal.
     * An earlier version of this docblock attributed that claim to CLAUDE.md and to
     * `HelpdeskTicketOwnershipTest`, and an independent check refuted BOTH halves — CLAUDE.md has
     * zero occurrences of it, and `HelpdeskTicketOwnershipTest::refusedByTheGuard()` simply asserts
     * `__('Permission denied')`, which is correct and claims nothing about the plan gate. Corrected
     * here rather than left standing: a citation that names the wrong document is the defect
     * CLAUDE.md's cite-the-method rule exists to stop, and I committed one.
     *
     * The flash still separates this guard from `DisabledModuleRouteGuard` (`This add-on is not
     * available.`) and from the module's own handlers (`Permission Denied.` / `Permission Denied!`),
     * which are the controls actually on these routes — and the premise test below asserts
     * `PlanModuleCheck` is not in the expanded stack, so the attribution does not rest on a string
     * that cannot carry it.
     */
    private const GUARD_REFUSAL_KEY = 'Permission denied';

    /**
     * The module's own tables, which the suite already has — and that is itself a consequence of
     * the premise this file asserts. `LandingPageServiceProvider` is registered through
     * `$staticAddons`, so its `loadMigrationsFrom()` is registered too and RefreshDatabase's
     * `migrate` creates these without any `add_on_managers` row. An earlier draft of this setUp
     * required the migration files itself and failed on "table already exists", which is a cleaner
     * demonstration of the premise than anything this file asserts deliberately.
     */
    private const TABLES = ['landing_page_settings', 'marketplace_page_settings', 'owner_menus', 'owner_menu_settings'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table),
                "PREMISE: {$table} is absent, so every write below would fail for a reason that has "
                . 'nothing to do with authorization.');
        }

        /*
         * TWO ROWS ARE SEEDED, AND NOT FOR CONVENIENCE. `FooterController::footer_section_store()`
         * and `ReviewController::review_store()` read `$settings['footer_sections_details']` and
         * `$settings['reviews']` before writing them, and `LandingPageSetting::settings()` does NOT
         * declare either among its defaults -- so on a fresh install both answer **HTTP 500** for
         * EVERYBODY, the operator included (measured: 500, no flash, no row). That is a module
         * defect of its own, reported and not fixed here.
         *
         * It matters to this file because of the first way CLAUDE.md says these tests pass for the
         * wrong reason: a door that is broken for everyone satisfies "the row did not change". The
         * merchant cases below are keyed on the GUARD's own flash, which a 500 does not produce, so
         * they were never vacuous -- but the operator CONTROL for those two rows would have failed
         * and taken the attribution with it. Seeding the row the handler reads removes the unrelated
         * 500 and leaves authorization as the only variable.
         */
        foreach (['footer_sections_details', 'reviews'] as $name) {
            DB::table('landing_page_settings')->insert([
                'name' => $name, 'value' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** The stored value, read raw: `LandingPageSetting` is `Cachable`, so an Eloquent read can serve a stale row. */
    private function setting(string $name): ?string
    {
        $value = DB::table('landing_page_settings')->where('name', $name)->value('value');

        return $value === null ? null : (string) $value;
    }

    /* ================================================================================== premises */

    /**
     * THE PREMISE THIS WHOLE FILE RESTS ON, MEASURED HERE RATHER THAN QUOTED.
     *
     * Both directions in one test on purpose: "LandingPage resolves" is only interesting beside
     * "a module that is not in the static list does not", and a test that asserted only the first
     * would stay green if `loadDynamicAddons()` had quietly started loading everything.
     */
    #[Test]
    public function test_premise_landing_page_resolves_with_the_add_on_managers_table_empty(): void
    {
        $this->assertSame(0, (int) DB::table('add_on_managers')->count(),
            'PREMISE: a row exists, so this test would be measuring the ordinary dynamic loader and '
            . 'not the static exception GAP-391 depends on.');

        $loaded = array_keys(app()->getLoadedProviders());

        $this->assertContains(\Workdo\LandingPage\Providers\LandingPageServiceProvider::class, $loaded,
            'LandingPage\'s provider is NOT registered with add_on_managers empty. GAP-391 claims '
            . 'these routes exist on every install because the module is in '
            . '`PackageServiceProvider::register()`\'s $staticAddons; if that is no longer true the '
            . 'finding\'s reach is different and this file must be re-read, not deleted.');

        $this->assertNotNull(app('router')->getRoutes()->getByName('landingpage.store'),
            '`POST landingpage` is not registered, so the behavioural cases below would pass on a 404.');

        $this->assertTrue(view()->exists('landing-page::layouts.landingpage'),
            'the module\'s anonymous landing layout does not resolve, so the sink this finding is '
            . 'about is not reachable from this installation.');

        /* THE OTHER DIRECTION: a module that is NOT in the static list is absent with the table empty. */
        $this->assertNotContains(\Workdo\Helpdesk\app\Providers\HelpdeskServiceProvider::class, $loaded,
            'A module outside $staticAddons loaded with add_on_managers empty. Then "LandingPage '
            . 'loads unconditionally" says nothing special about LandingPage, and the premise above '
            . 'is measuring the loader rather than the static list.');

        $this->assertNull(app('router')->getRoutes()->getByName('helpdesk.ticket.create'),
            'A non-static module\'s route is registered with add_on_managers empty.');
    }

    /**
     * THE SECOND PREMISE: the control really is the manifest plus the guard, so a refusal below can
     * be attributed. Without this, a refusal from some unrelated middleware would read as proof.
     */
    #[Test]
    #[DataProvider('writerProvider')]
    public function test_premise_each_writer_is_classified_operator_and_carries_the_guard(string $path, array $payload, string $name, bool $exact): void
    {
        $this->assertSame('operator', ModuleRouteManifest::administrativeRule('POST', $path),
            "POST {$path} is not classified `operator` in App\\Support\\ModuleRouteManifest, so the "
            . 'guard has no rule for it and the refusal below comes from somewhere else.');

        $route = collect(app('router')->getRoutes())->first(
            fn ($r) => $r->uri() === $path && in_array('POST', $r->methods(), true)
        );

        $this->assertNotNull($route, "POST {$path} is not registered.");

        /*
         * `gatherRouteMiddleware()`, NOT `Route::gatherMiddleware()`. The latter returns the names
         * as DECLARED -- here `auth`, `web`, `xss`, `setlocate`, `verified` -- and this guard is
         * appended to the `web` GROUP, so it only appears once the groups are expanded. The first
         * version of this assertion used the wrong one and failed against a route that does carry
         * the guard, which is the same confusion the manifest's own "is the guard really on it"
         * gate avoids by expanding first.
         */
        $expanded = app('router')->gatherRouteMiddleware($route);

        $this->assertContains(\App\Http\Middleware\ModuleAdministrativeRouteGuard::class, $expanded,
            "POST {$path} does not carry the guard, so its classification protects nothing.");

        /*
         * AND THE ONE CONTROL WHOSE FLASH IS INDISTINGUISHABLE FROM THE GUARD'S IS NOT ON THE ROUTE.
         * `__('Permission denied')` and `__('Permission denied ')` are the same string in English
         * (see GUARD_REFUSAL_KEY), so the flash alone cannot separate this guard from
         * `PlanModuleCheck`. It does not have to: that middleware is not in this stack, and this
         * asserts it rather than assuming it. If a module update puts `PlanModuleCheck` on these
         * routes, this premise fails and says which assertion downstream stopped being attributable.
         */
        $this->assertNotContains(\App\Http\Middleware\PlanModuleCheck::class, $expanded,
            "POST {$path} now carries PlanModuleCheck, whose refusal is byte-identical to the "
            . "guard's in English, so the flash assertions below can no longer attribute a refusal.");
    }

    /* ============================================================================ the refusal */

    /**
     * A merchant — the most ordinary signed-in principal there is, since registration is open —
     * must not write any of the platform's landing-page content.
     */
    #[Test]
    #[DataProvider('writerProvider')]
    public function test_a_merchant_cannot_write_the_platforms_landing_page(string $path, array $payload, string $name, bool $exact): void
    {
        [$merchant] = $this->makeTenant();
        $before = $this->setting($name);
        $marker = 'GAP-391 written by a tenant';

        $response = $this->actingAs(User::find($merchant->id), 'web')
            ->post($path, $this->withMarker($payload, $marker));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame(__(self::GUARD_REFUSAL_KEY), session('error'),
            "POST {$path} did not land on the GUARD's refusal. The module's own handlers flash "
            . '`Permission Denied.` / `Permission Denied!` and `DisabledModuleRouteGuard` flashes '
            . '`This add-on is not available.`; all three are the same 302 to a different place or '
            . 'for the opposite reason. Flash seen: ' . var_export(session('error'), true));

        $this->assertSame($before, $this->setting($name),
            "A merchant rewrote the PLATFORM's `{$name}` through POST {$path}. The module's own "
            . 'index() refuses everyone but the operator; this writer refuses nobody.');
    }

    /**
     * THE POSITIVE CONTROL, AND THIS FILE IS WORTHLESS WITHOUT IT. "The row did not change" is also
     * what a 404, a 500, a validator and a lockout look like. Laratrust has no super-admin bypass,
     * so a rule applied in the wrong order would refuse the operator too and every refusal above
     * would be satisfied by a door that works for nobody.
     */
    #[Test]
    #[DataProvider('writerProvider')]
    public function test_the_platform_operator_can_still_write_every_one_of_them(string $path, array $payload, string $name, bool $exact): void
    {
        $operator = $this->makePlatformAdmin();
        $marker = 'GAP-391 set by the operator';

        $this->actingAs($operator, 'web')->post($path, $this->withMarker($payload, $marker));

        $stored = (string) $this->setting($name);

        if ($exact) {
            $this->assertSame($marker, $stored,
                "The platform operator can no longer write `{$name}` through POST {$path}, so the "
                . 'merchant refusal for this row proves nothing.');
        } else {
            $this->assertStringContainsString($marker, $stored,
                "The platform operator's value is not in `{$name}` after POST {$path}, so the "
                . 'merchant refusal for this row proves nothing.');
        }
    }

    /**
     * Staff inside a merchant's tenant are the principal a "merchants cannot, but their people can"
     * mistake would admit, and `creatorId()` answers differently for them.
     */
    #[Test]
    public function test_staff_inside_a_tenant_cannot_write_it_either(): void
    {
        [$owner, $store] = $this->makeTenant();
        $staff = $this->makeStaff($owner);
        $staff->current_store = $store->id;
        $staff->email_verified_at = now();
        $staff->save();

        $before = $this->setting('topbar_notification_msg');

        $this->actingAs($staff->fresh(), 'web')->post('landingpage', [
            'topbar_status' => 'on',
            'topbar_notification_msg' => 'GAP-391 written by staff',
        ])->assertRedirect(route('dashboard'));

        $this->assertSame(__(self::GUARD_REFUSAL_KEY), session('error'));
        $this->assertSame($before, $this->setting('topbar_notification_msg'));
    }

    /**
     * An anonymous caller is refused before the handler as well — and this names WHICH control,
     * because "the row did not change" on its own is also what a 404 or a 500 looks like.
     *
     * It is NOT this guard: Laravel pulls `Authenticate` forward by middleware priority, so the
     * group's own `auth` answers first and sends the caller to the login screen. The guard's own
     * anonymous arm (`deny($request, true)`, also a redirect to `login`) is therefore unreachable
     * on these particular routes, and saying so is the difference between a correct note and an
     * overclaim: nothing here is evidence that the manifest closed an anonymous door.
     */
    #[Test]
    public function test_an_anonymous_caller_cannot_write_it(): void
    {
        $before = $this->setting('topbar_notification_msg');

        $this->post('landingpage', ['topbar_notification_msg' => 'GAP-391 written anonymously'])
            ->assertRedirect(route('login'));

        $this->assertSame($before, $this->setting('topbar_notification_msg'),
            'An anonymous caller wrote the platform landing page.');
    }

    /* ======================================================= the two tables that are not settings */

    /**
     * The marketplace pages are a second global key-value table, written by a second controller
     * whose `*index()` methods gate on `Manage Marketplace` and whose writers gate on nothing.
     */
    #[Test]
    public function test_a_merchant_cannot_write_the_platforms_marketplace_pages(): void
    {
        [$merchant] = $this->makeTenant();
        $operator = $this->makePlatformAdmin();
        $path = 'marketplace/Account/whychoose/store';

        $this->actingAs(User::find($merchant->id), 'web')
            ->post($path, ['whychoose_heading' => 'GAP-391 written by a tenant'])
            ->assertRedirect(route('dashboard'));

        $this->assertSame(__(self::GUARD_REFUSAL_KEY), session('error'));
        $this->assertNull(DB::table('marketplace_page_settings')->where('name', 'whychoose_heading')->value('value'),
            'A merchant wrote the platform\'s marketplace page.');

        /* the control: the operator still can, so the refusal is authorization and not a broken door */
        $this->actingAs($operator, 'web')->post($path, ['whychoose_heading' => 'GAP-391 set by the operator']);

        $this->assertSame('GAP-391 set by the operator',
            (string) DB::table('marketplace_page_settings')->where('name', 'whychoose_heading')->value('value'),
            'The operator can no longer write the marketplace page either, so the refusal above is vacuous.');
    }

    /**
     * `OwnerMenuController::updateMenu()` rewrites the `owner_menus` row named by a request key with
     * no ownership predicate and with its permission check commented out in the vendored source.
     * That row is the navigation the platform's own LOGIN screen renders
     * (`resources/views/layouts/guest.blade.php` reads `owner_menu_settings` for `created_by = 1`).
     */
    #[Test]
    public function test_a_merchant_cannot_rewrite_the_operators_owner_menu(): void
    {
        [$merchant] = $this->makeTenant();
        $operator = $this->makePlatformAdmin();

        $menuId = DB::table('owner_menus')->insertGetId([
            'name' => 'Platform navigation',
            'content' => '[[{"title":"Pricing"}]]',
            'created_by' => $operator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs(User::find($merchant->id), 'web')
            ->get('update-ownermenu?menuid=' . $menuId . '&name=GAP-391+defaced')
            ->assertRedirect(route('dashboard'));

        $this->assertSame(__(self::GUARD_REFUSAL_KEY), session('error'));

        $row = DB::table('owner_menus')->where('id', $menuId)->first();
        $this->assertSame('Platform navigation', $row->name,
            "A merchant renamed the operator's menu, which the login screen renders.");
        $this->assertSame('[[{"title":"Pricing"}]]', $row->content,
            "A merchant rewrote the operator's menu content.");
    }

    /* ================================================================= the gated READ screens */

    /**
     * The read screens are classified too, for the reason P1-SEC-85 gave when it listed
     * `GET homesection` beside the seven write verbs: the operator passes the guard and then the
     * handler's own check, a non-operator is refused by the guard instead of by the handler — the
     * same outcome, earlier — and the read and the write cannot drift apart again.
     *
     * `GET faq/create` is here because it is one of the thirty-nine LandingPage screens
     * `LandingPageEditorIsNotReachableWithoutPermissionTest` measured as reachable with no
     * permission check at all, refused today only by an HTTP 500 from a view the module ships under
     * another name. That file asserts the property ("not 200"); this asserts the control.
     */
    #[Test]
    public function test_a_merchant_is_refused_the_landing_page_read_screens_by_the_guard(): void
    {
        [$merchant] = $this->makeTenant();
        $user = User::find($merchant->id);

        foreach (['landingpage', 'custom_page', 'testimonials', 'pricing_plan', 'faq/create', 'join_us', 'seo-data'] as $path) {
            $this->flushSession();

            $this->actingAs($user, 'web')->get($path)->assertRedirect(route('dashboard'));

            $this->assertSame(__(self::GUARD_REFUSAL_KEY), session('error'),
                "GET {$path} did not land on the guard's refusal. Flash: " . var_export(session('error'), true));
        }
    }

    /**
     * And the operator still reaches one of them, so the loop above is not satisfied by a door shut
     * for everybody. `GET landingpage` is used rather than one of the 500-ing screens, for the
     * reason that file records: thirty-nine of these views are shipped under a `details.`/`custom.`
     * infix their own controllers do not use, so most of them answer 500 for the operator too — and
     * a 500 is not evidence either way about authorization.
     */
    #[Test]
    public function test_the_operator_still_reaches_the_landing_page_screen(): void
    {
        $this->actingAs($this->makePlatformAdmin(), 'web')->get('landingpage')->assertOk();
    }

    /* =================================================================================== data */

    /**
     * One writer per controller that has a routed one, with the `landing_page_settings` row each
     * writes. Fifteen rows across fourteen controllers; the remaining keys of the change are covered
     * structurally by `LandingPageModuleRoutesAreClassifiedTest`, which judges the whole route table
     * rather than a sample — a sample alone would be the census failure CLAUDE.md §7 describes.
     *
     * `exact` is false where the handler writes a JSON blob (a repeater) rather than a scalar row.
     * The marker avoids the four substrings `App\Http\Middleware\XSS` deletes from every request
     * value, so a disappeared marker cannot be mistaken for a refusal.
     *
     * @return array<string, array{0: string, 1: array<string, string>, 2: string, 3: bool}>
     */
    public static function writerProvider(): array
    {
        return [
            'topbar (LandingPageController::store)'              => ['landingpage', ['topbar_status' => 'on', 'topbar_notification_msg' => '{marker}'], 'topbar_notification_msg', true],
            'site description (CustomPageController::customStore)' => ['custom_store', ['site_description' => '{marker}'], 'site_description', true],
            'seo (LandingPageController::seoStore)'              => ['seo-data/store', ['metatitle' => '{marker}'], 'metatitle', true],
            'menu page (CustomPageController::store)'            => ['custom_page', ['menubar_page_name' => 'Terms', 'menubar_page_contant' => '{marker}'], 'menubar_page', false],
            'menu pages (MenuPagesController::store)'            => ['menu-pages', ['menubar_page_name' => 'About', 'menubar_page_contant' => '{marker}'], 'menubar_page', false],
            'plan (PricingPlanController::store)'                => ['pricing_plan', ['plan_heading' => '{marker}'], 'plan_heading', true],
            'faq (FaqController::faq_store)'                     => ['faq/store', ['faq_questions' => '{marker}', 'faq_answer' => 'yes'], 'faqs', false],
            'testimonial (TestimonialsController::testimonials_store)' => ['testimonials/store', ['testimonials_title' => '{marker}', 'testimonials_user' => 'A'], 'testimonials', false],
            'feature (FeaturesController::features_store)'       => ['features/store', ['other_features_heading' => '{marker}'], 'other_features', false],
            'discover (DiscoverController::discover_store)'      => ['discover/store', ['discover_heading' => '{marker}'], 'discover_of_features', false],
            'screenshot (ScreenshotsController::screenshots_store)' => ['screenshots/store', ['screenshots_heading' => '{marker}'], 'screenshots', false],
            'footer (FooterController::footer_section_store)'    => ['footer/store', ['footer_section_heading' => '{marker}'], 'footer_sections_details', false],
            'review (ReviewController::review_store)'            => ['review/store', ['review_heading' => '{marker}'], 'reviews', false],
            'dedicated (DedicatedSectionController::dedicated_store)' => ['dedicated/store', ['dedicated_heading' => '{marker}'], 'dedicated_heading', true],
            'buildtech (BuiltTechSectionController::buildtech_store)' => ['buildtech/store', ['buildtech_heading' => '{marker}'], 'buildtech_heading', true],
            'package (PackageDetailsController::packagedetails_store)' => ['packagedetails/store', ['packagedetails_heading' => '{marker}'], 'packagedetails_heading', true],
        ];
    }

    /** @param  array<string, string>  $payload */
    private function withMarker(array $payload, string $marker): array
    {
        return array_map(fn (string $v) => str_replace('{marker}', $marker, $v), $payload);
    }
}
