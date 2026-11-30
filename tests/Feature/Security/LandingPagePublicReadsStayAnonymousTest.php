<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

/**
 * GAP-391 — THE THREE PUBLIC READS THE FIX MUST NOT HAVE CLOSED.
 * =================================================================================================
 *
 * GAP-391 put 258 `operator` keys in `App\Support\ModuleRouteManifest::ADMINISTRATIVE` for the
 * `LandingPage` module. Three of that module's routes are PUBLIC BY DESIGN and were deliberately
 * left out. `LandingPageModuleRoutesAreClassifiedTest` asserts that structurally — each is in
 * `ANONYMOUS_BY_DESIGN` and not in `ADMINISTRATIVE`, and `RouteCensusGateTest` refuses a key that is
 * in both tables. **This file asserts it the other way: an anonymous visitor really does reach the
 * page.**
 *
 * Both halves are needed, and the structural half is the weaker one. A key could be absent from the
 * administrative table and the route still be closed by a guard the manifest does not drive — and a
 * fix that silently made the platform's own public pages refuse visitors would be a worse outcome
 * than the finding it closed. The costly direction of this change is over-refusal, so over-refusal
 * is what gets the behavioural test.
 *
 * THE TWO ROUTES ARE NOT EQUALLY AT RISK, AND A MUTATION MEASURED THE DIFFERENCE RATHER THAN THIS
 * FILE ASSUMING IT. Taken from the route census:
 *
 *   `GET landing-pages/{slug}`  resolves with an **EMPTY middleware list**. The module declares it
 *       outside every group, so it carries no `web`, no session, no CSRF and NOT
 *       `ModuleAdministrativeRouteGuard`. **No manifest key could gate this route**, which is a
 *       stronger guarantee than any test here — and it means the case below proves that the page
 *       RENDERS, not that the manifest left it alone. A mutation that added an `operator` key for
 *       it SURVIVED, correctly, and that is how this was found rather than assumed.
 *   `POST join_us/store`        declares `['web', 'xss']`, so it DOES carry the guard and a manifest
 *       key really would refuse an anonymous visitor. That is where over-refusal is possible, and it
 *       is the route mutation 8 of `tests/Support/bin/mutate-gap391-gap392.py` now targets.
 *
 * TWO ASSERTIONS FOR THE CUSTOM PAGE, AND THE SPLIT IS THE POINT. The first asks only whether the
 * route was REACHED — not redirected and not absent. The second renders the page end to end. They
 * are separate because the second one depends on things that have nothing to do with authorization,
 * which the first version of this file discovered the hard way:
 *
 * **`GET landing-pages/{slug}` ANSWERS HTTP 500 ON ANY INSTALL WHOSE SUPER-ADMIN SETTINGS HAVE NO
 * `SITE_RTL` ROW.** Measured 2026-11-30: `layouts/custompage.blade.php` reads the cookie into
 * `$SITE_RTL` at its top and then, at the `<html>` tag, prints `$setting['SITE_RTL']` — the
 * SETTINGS BAG, a different thing — with no `isset()` and no `??`, and Laravel turns the resulting
 * warning into an `ErrorException`. `getSuperAdminAllSetting()` returns only the rows that exist, so
 * on a bare install the platform's own public custom page is a 500. That is a module defect of its
 * own, reported and not fixed here (the view is vendored); it is the same family as the two
 * `landing_page_settings` keys `LandingPageWriteRoutesAreOperatorOnlyTest` has to seed. It matters
 * to this file only because a 500 would otherwise hide inside a status-only assertion — so the
 * fixture seeds the row and says why.
 *
 * `GET /` IS NOT TESTED HERE AND THAT IS NOT AN OVERSIGHT. It is a HOST route
 * (`App\Http\Controllers\HomeController::Landing()`, `Route::any('/')` in `routes/web.php`), not a
 * module route, so no manifest key could ever have reached it; and `AnonymousLandingCacheFlushTest`
 * already drives it anonymously. What this file covers is the routes whose HANDLER is one of the
 * controllers GAP-391 gated, which is where a mistake in the key list would land.
 */
final class LandingPagePublicReadsStayAnonymousTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SLUG = 'terms_and_conditions';

    private const BODY = 'GAP-391 public page body';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['landing_page_settings', 'join_us'] as $table) {
            $this->assertTrue(Schema::hasTable($table),
                "PREMISE: {$table} is absent, so the public page below could not render for anybody.");
        }

        /*
         * The custom page the public route serves. `CustomPageController::customPage()` reads
         * `menubar_page`, walks it for a matching `page_slug` and renders the layout; with no
         * matching row it falls off the end and returns null, and the route answers an EMPTY 200 --
         * which a status-only assertion cannot tell from a rendered page. So the row is seeded and
         * the BODY is asserted.
         */
        DB::table('landing_page_settings')->insert([
            'name' => 'menubar_page',
            'value' => json_encode([[
                'menubar_page_name' => 'Terms and conditions',
                'menubar_page_contant' => self::BODY,
                'page_slug' => self::SLUG,
                'template_name' => '',
                'page_url' => '',
                'login' => 'off',
                'header' => 'on',
                'footer' => 'on',
            ]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The settings row the vendored layout dereferences without a guard, written the way
     * `getSuperAdminAllSetting()` reads it: the operator's own `created_by` and `current_store`.
     *
     * `Cache::forget('super_admin_details')` is not optional -- that helper memoises the operator
     * for an hour, so without it the lookup can answer with a pre-fixture `User` (or none) and the
     * settings bag comes back empty however many rows were inserted. CLAUDE.md records the same
     * trap for `admin_details`.
     */
    private function seedOperatorSettings(): User
    {
        $operator = $this->makePlatformAdmin();
        $store = $this->makeStore($operator);
        $operator->current_store = $store->id;
        $operator->save();

        Cache::forget('super_admin_details');

        /*
         * EVERY KEY THE LAYOUT NAMES, not just the first one that broke. Extracted from the view
         * (`$setting['...']`): `SITE_RTL`, `color`, `color_flag`, `cust_darklayout`,
         * `cust_theme_bg`, `enable_cookie`, `favicon`, `footer_text`. Seeding them one at a time as
         * each 500 appeared would have made this fixture a record of the order I found them in
         * rather than of what the page needs.
         */
        foreach ([
            'SITE_RTL' => 'off', 'color' => 'theme-3', 'color_flag' => 'false',
            'cust_darklayout' => 'off', 'cust_theme_bg' => 'off', 'enable_cookie' => 'off',
            'favicon' => '', 'footer_text' => 'Store Syria', 'title_text' => 'Store Syria',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $operator->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $operator->fresh();
    }

    /**
     * THE GATING QUESTION, and the only one this change can affect: was the route REACHED?
     *
     * A 302 is what `ModuleAdministrativeRouteGuard` and `auth` produce, and a 404 is what a
     * withdrawn route produces. Anything else means the handler ran, whatever it then did. This case
     * seeds no settings on purpose, so it holds whether or not the vendored layout's own missing-row
     * 500 is ever fixed.
     */
    #[Test]
    public function test_an_anonymous_visitor_is_not_turned_away_from_the_public_custom_page(): void
    {
        $response = $this->get('landing-pages/' . self::SLUG);

        $this->assertNotSame(302, $response->status(),
            'The PUBLIC custom page redirected an anonymous visitor. GAP-391 gated 258 of this '
            . "module's routes `operator`; `GET landing-pages/{slug}` is NOT one of them and must "
            . 'stay in ANONYMOUS_BY_DESIGN. Redirected to: ' . (string) $response->headers->get('Location'));

        $this->assertNotSame(404, $response->status(), 'The public custom page route is gone.');
        $this->assertNull(auth('web')->user(), 'premise: this request carried a panel session.');
    }

    /** And it renders, end to end, once the row the vendored layout needs exists. */
    #[Test]
    public function test_an_anonymous_visitor_gets_the_public_custom_page_body(): void
    {
        $this->seedOperatorSettings();

        $response = $this->get('landing-pages/' . self::SLUG);

        $response->assertOk();
        $response->assertSee(self::BODY, false);
    }

    /**
     * The public newsletter form still accepts a visitor's address. This is `POST join_us/store`
     * (three segments, `JoinUsController::joinUsUserStore()`), which is NOT the resource's
     * two-segment `POST join_us` that P1-SEC-90 made `operator` — the manifest's own docblock
     * records that conflating the two left the dangerous one open, so the distinction gets a test
     * from this side as well.
     */
    #[Test]
    public function test_an_anonymous_visitor_can_still_post_the_public_newsletter_form(): void
    {
        $this->post('join_us/store', ['email' => 'visitor' . $this->uniqueFixtureRef() . '@example.test']);

        $this->assertSame(1, (int) DB::table('join_us')->count(),
            'An anonymous visitor could not subscribe. GAP-391 must not have gated '
            . '`POST join_us/store`: it is the public form, classified `storefront`.');
    }

    /**
     * And the two-segment sibling IS refused, so the case above is not passing because this module
     * simply has no gate.
     */
    #[Test]
    public function test_the_resource_sibling_of_that_form_is_still_refused(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs(User::find($merchant->id), 'web')
            ->post('join_us', ['joinus_heading' => 'GAP-391 written by a tenant'])
            ->assertRedirect(route('dashboard'));

        $this->assertNull(DB::table('landing_page_settings')->where('name', 'joinus_heading')->value('value'),
            "A merchant wrote the platform's join-us heading through the RESOURCE route.");
    }
}
