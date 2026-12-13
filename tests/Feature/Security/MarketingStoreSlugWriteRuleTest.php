<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Security\EnablesWorkdoModules;

/**
 * P1-SEC-99 (writer limb) -- A FOURTH WRITER OF `stores.slug`, AND IT CONSULTS NOTHING.
 * =================================================================================================
 *
 * THE CENSUS WAS WRONG A THIRD TIME, IN THE SAME DIRECTION. `User::slugs()` once carried a comment
 * calling itself *"the ONE place store slugs are minted"*; an independent review of Phase 03 M5
 * found two more and moved the reserved list onto the model that owns the column. The corrected
 * census then stated, in three places and in a test's own title, that there are exactly THREE
 * writers:
 *
 *   `User::slugs()`                     mint -- SUFFIXES a reserved slug (`platform-1`)
 *   `AppSettingController::ThemeSettings()`     rename -- REFUSES a reserved slug, and is the only writer
 *                                       with a character rule: `regex:/^[a-z0-9-]+$/`
 *   `Api\DashboardController`           rename from Flutter -- REFUSES a reserved slug, and passes
 *                                       the value through `Str::slug()`
 *
 * There is a FOURTH, measured here: `Workdo\Marketing\app\Http\Controllers\StoreController::updatedata()`,
 * the business-card screen's own save. It writes `$store->slug = $request->slug` after a uniqueness
 * count and nothing else -- no reserved check, no character rule, and no guard against the value
 * being absent. `Store::slugIsReserved()` has exactly three callers in the application and this is
 * not one of them.
 *
 * WHAT THAT COSTS, and it is a bypass of a shipped control rather than a latent hazard:
 *
 *   (a) `Store::RESERVED_SLUGS` exists because `routes/web.php` declares the platform's own pages
 *       under `/platform/...` BEFORE `routes/customer.php`'s `{storeSlug?}/...`, so a store slugged
 *       `platform` is shadowed on the paths the platform owns and STILL ANSWERS on the ones it does
 *       not: `{storeSlug?}/login` and `{storeSlug?}/register` would serve that merchant's CUSTOMER
 *       sign-in and registration forms at `/platform/login` and `/platform/register`. Brand
 *       impersonation, reachable by an ordinary merchant -- and refused at the other three writers.
 *   (b) The slug is the storefront's public identity and is interpolated into a filesystem path by
 *       `cardCookieConsent()` (P1-SEC-97). That sink is closed by `tenant-store-slug:slug`, which
 *       also judges the STORED value of every matched row -- so a traversing slug written here does
 *       not escape the directory; it makes the owner's own consent door refuse instead. The route
 *       space is the other half: `cards/{slug}` and `api/{slug}/...` cannot match a segment holding
 *       `/`, so such a store's card is simply unreachable.
 *   (c) The handler writes the column whether or not the request carries the key, so a request with
 *       no `slug` BLANKS the storefront identity. The screen's own form always sends it
 *       (`Form::text('slug', $store->slug, ...)`), so only a crafted request reaches that.
 *
 * WHERE THE FIX IS, and why not in the handler. `packages/workdo/` is vendored and this controller
 * is explicitly "vendored, not edited" in `ModuleRouteManifest`: P1-SEC-95 closed the OWNERSHIP half
 * of this same route host-side, through the manifest and `ModuleAdministrativeRouteGuard`. The same
 * vehicle carries this, as `ModuleRouteManifest::STORE_SLUG_WRITERS`, judged BEFORE the operator
 * bypass for the reason the ticket-segment and consent-slug shape limbs are: a shape question must
 * be settled before a whose question, or an operator session drives the value untested.
 *
 * WHAT IS DELIBERATELY NOT DONE HERE. The character rule is not imposed. `AppSettingController`'s
 * `[a-z0-9-]+` is the narrowest alphabet of the four writers and adopting it at this door would
 * refuse values the OTHER doors would have accepted -- i.e. it would decide the storefront's public
 * identity space, which `P1-SEC-99` records as an owner-facing question and which this guard's own
 * docblock declines ("not the place to decide what a slug may spell"). The divergence between the
 * four doors stays in the queue entry as the open limb.
 *
 * THE REFUSAL IS THE GUARD'S "Permission denied", not a field message, because that is the only
 * refusal this vehicle has. MEASURED (see `MarketingStoreScreenOwnershipTest`): the plan gate's
 * flash and the guard's are byte-identical after translation, so no flash assertion can name the
 * middleware -- every case below therefore ends with a POSITIVE CONTROL, the same principal, route
 * and verb succeeding with a good slug. A plan-gate refusal is per route and per principal and
 * cannot refuse one and admit the other.
 */
final class MarketingStoreSlugWriteRuleTest extends SecurityTestCase
{
    use RefreshDatabase;
    use EnablesWorkdoModules;

    /**
     * Merchant A, entitled to Marketing, holding `Update Store Data`, whose own store's id is
     * neither 1 nor their user id -- `MarketingStoreScreenOwnershipTest::aStoreWhoseIdIsNobodyElses()`
     * records why (under RefreshDatabase the caller is user 1 and the store is store 1, so "the
     * caller's store" and "the caller's user id" are one number and two wrong guards pass).
     *
     * @return array{0: User, 1: Store}
     */
    private function arrange(): array
    {
        $failed = $this->enableWorkdoModules(['Marketing']);

        $this->assertSame([], $failed, 'PREMISE: a Marketing migration threw, so the module screen is not really here.');
        $this->assertTrue(Schema::hasTable('contact_infos'),
            'PREMISE: the module tables are absent, so every assertion below would pass for the wrong reason.');

        $this->makeTenant();                        // store 1, owned by user 1
        $this->makeMerchant();                      // user 2 owns nothing
        [$a, $storeA] = $this->makeTenant();        // store 2, owned by user 3

        $this->grantPermission($a, 'Update Store Data');

        DB::table('user_active_modules')->insert([
            'user_id' => $a->id, 'module' => 'Marketing',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->app->forgetInstance('lynomia.activated_modules.owner.' . $a->id);

        $this->assertContains('Marketing', ActivatedModule($a->id),
            'PREMISE: without the entitlement PlanModuleCheck refuses every request below.');

        $a = User::find($a->id);

        $this->assertSame((int) $storeA->id, (int) getCurrentStore($a->id),
            'PREMISE: the caller must resolve to its OWN store, or the guard is not being measured.');
        $this->assertGreaterThan(1, (int) $storeA->id, 'PREMISE: the store under test must not be store 1.');
        $this->assertNotSame((int) $storeA->id, (int) $a->id,
            "PREMISE: the store id and the caller's user id must differ.");

        $response = $this->actingAs($a)->get('marketing/store');
        $this->assertNotSame(404, $response->status(), 'PREMISE: the module route is not registered.');
        $this->assertFalse(
            $response->isRedirect(route('dashboard')) && session('error') === __('Permission denied'),
            'PREMISE: PlanModuleCheck refuses this principal on Marketing routes, so every refusal '
            . 'below would be the plan gate\'s.'
        );

        return [$a, $storeA];
    }

    /** The column as the database holds it, never through Eloquent: a cached read can serve the pre-write row. */
    private function storedSlug(Store $store): string
    {
        return (string) DB::table('stores')->where('id', $store->id)->value('slug');
    }

    /**
     * The screen's own form is `Form::open([... 'method' => 'put' ...])`, so PUT is the live verb --
     * and `Route::any` sends every other method to the same handler, which is why the fix is keyed
     * on all of them and the POST leg below exists.
     *
     * @param array<string, mixed> $payload
     */
    private function save(User $a, Store $store, array $payload, string $verb = 'put')
    {
        return $this->actingAs($a)->{$verb}('marketing/Store/update/' . $store->id, $payload + [
            'title' => 'Card Name',
            'sub_title' => 'x',
            'description' => 'x',
            'designation' => 'x',
        ]);
    }

    /** The positive control every case needs: a good slug still saves, so the refusals are about the value. */
    private function assertAGoodSlugStillSaves(User $a, Store $store, string $slug = 'a-good-card-slug'): void
    {
        $this->save($a, $store, ['slug' => $slug]);

        $this->assertSame($slug, $this->storedSlug($store),
            'The merchant can no longer rename their OWN card at all, so the refusals above are not about the slug.');
    }

    public function test_the_card_screen_cannot_take_the_platforms_reserved_slug(): void
    {
        [$a, $store] = $this->arrange();

        $this->assertNotEmpty(Store::RESERVED_SLUGS, 'PREMISE: an empty reserved list makes this vacuous.');
        $this->assertContains('platform', Store::RESERVED_SLUGS);

        $before = $this->storedSlug($store);

        $this->save($a, $store, ['slug' => 'platform']);

        $this->assertSame($before, $this->storedSlug($store),
            'A merchant took the platform\'s own slug through marketing/Store/update/{id}. '
            . 'routes/customer.php then serves THEIR customer login and registration forms at '
            . '/platform/login and /platform/register. The other three writers refuse or suffix it; '
            . 'this one consults nothing.');

        $this->assertAGoodSlugStillSaves($a, $store);
    }

    public function test_the_reserved_slug_is_refused_on_every_verb_the_route_answers(): void
    {
        [$a, $store] = $this->arrange();

        $before = $this->storedSlug($store);

        /* Route::any: POST and GET reach `updatedata` too, and `$request->input()` reads the query
           string, so a rule keyed on one verb is not a rule. */
        $this->save($a, $store, ['slug' => 'platform'], 'post');
        $this->assertSame($before, $this->storedSlug($store), 'POST reached the write with a reserved slug.');

        $this->actingAs($a)->get('marketing/Store/update/' . $store->id . '?slug=platform');
        $this->assertSame($before, $this->storedSlug($store), 'A GET query parameter reached the write with a reserved slug.');

        $this->assertAGoodSlugStillSaves($a, $store);
    }

    public function test_the_card_screen_cannot_write_a_slug_that_is_not_a_single_path_segment(): void
    {
        [$a, $store] = $this->arrange();

        $before = $this->storedSlug($store);

        foreach (['../../etc/passwd', 'shop/../other', 'back\\slash', "null\x00byte"] as $slug) {
            $this->save($a, $store, ['slug' => $slug]);

            $this->assertSame($before, $this->storedSlug($store),
                'A slug that is not a single path segment was written to the storefront identity: ' . var_export($slug, true));
        }

        $this->assertAGoodSlugStillSaves($a, $store);
    }

    public function test_a_request_with_no_slug_cannot_blank_the_storefront_identity(): void
    {
        [$a, $store] = $this->arrange();

        $before = $this->storedSlug($store);

        $this->assertNotSame('', $before, 'PREMISE: the store starts with a slug, or blanking it is invisible.');

        /* THE ROW BEING UNCHANGED IS NOT THE QUESTION HERE, AND MEASURING IT FIRST IS WHY THIS CASE
           SAYS WHAT IT SAYS. Before the fix this request answered HTTP 500: `$store->slug = null`
           against a NOT NULL column, which SQLite refuses -- so "the slug is unchanged" was already
           true, for the wrong reason, and an assertion on the row alone passed on the broken tree.
           The `mysql` connection in config/database.php sets `strict => false`, under which the same
           UPDATE coerces NULL to `''`: the engine the suite cannot reach is the one that blanks the
           storefront identity -- MEASURED on MariaDB 10.11.14, 8 checks / 0 failed, by
           tests/Support/Security/bin/verify-store-slug-nullability-on-mysql.php, which also measured
           the asymmetry that refuted its own first draft (a single-row INSERT of the same NULL
           RAISES). So the assertion is on the REASON -- a clean refusal, not a fatal. */
        foreach ([[], ['slug' => '']] as $payload) {
            $response = $this->save($a, $store, $payload);

            $this->assertNotSame(500, $response->status(),
                'A request with no usable slug reached the write and fataled on the NOT NULL column. '
                . 'On the production connection (strict => false) the same UPDATE coerces NULL to the '
                . 'empty string instead, blanking the storefront identity. Payload: ' . var_export($payload, true));

            $this->assertSame($before, $this->storedSlug($store),
                'A request with no usable slug changed the storefront identity: ' . var_export($payload, true));
        }

        $this->assertAGoodSlugStillSaves($a, $store);
    }
}
