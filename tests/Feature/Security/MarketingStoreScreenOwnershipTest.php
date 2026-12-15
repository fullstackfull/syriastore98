<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P1-SEC-95 -- THE MARKETING BUSINESS-CARD SCREENS: FIVE WRITERS THAT TAKE THE STORE FROM THE
 * REQUEST.
 *
 * Found by finishing the authenticated-route inventory of the three vendored marketing modules
 * (`P05-09`'s residual). The existing route census classifies only module routes with NO
 * authentication, so Marketing's 62 authenticated routes had never been read; 32 of its 76 appear
 * in neither manifest table, and five of those are writers whose target store is a route
 * parameter or a POST body key rather than anything derived from the signed-in principal.
 *
 * `StoreController` (vendored, not edited):
 *
 *   updatedata($request, $id)          writes the HOST `stores` row named by {id} -- name, slug,
 *                                      industry, description, Company, logo, banner. Its own
 *                                      "ownership" test is `Store::where('id', $store->id)
 *                                      ->count() == 0`, which asks whether the row it has just
 *                                      read exists: it can never be false, so the refusal
 *                                      "This store number is not yours." is unreachable. `slug` is
 *                                      the storefront's public identity.
 *   blocksetting($id, $request)        creates or updates NINE card-block rows keyed on
 *                                      `store_id = {id}` (contact_infos, store_hours, appoinments,
 *                                      services, marketingTestimonial, socials, galleries,
 *                                      card_products, card_payments), each with `created_by` taken
 *                                      from the FOREIGN store's own `created_by`.
 *   savePWA($request, $id)             writes storage/uploads/theme_app/store_{id}/manifest.json --
 *                                      the other tenant's PWA name, colours and start URL.
 *   saveCustomQrsetting($request, $id) `Storeqr::updateOrCreate(['store_id' => {id}], ...)`.
 *   destroyGallery($request)           `Gallery::where('store_id', $request->store_id)` and then
 *                                      removes the image named by the body key `id`.
 *
 * Each takes its id as a METHOD ARGUMENT, so the value is the route parameter and a body key of
 * the same name cannot move it (the exception is destroyGallery, which has no route parameter and
 * reads the body). Nothing else supplies the predicate: the host `Store` model is absent from
 * `config/tenancy.php` `scoped_models`, and so is every `Workdo\Marketing\*` model.
 *
 * Three sibling handlers on the same screen are NOT here, and that is a measurement rather than an
 * omission: `storedata`, `saveseo`, `saveCookiesetting` and `domainsetting` ignore the parameter
 * and write through `getCurrentStore()`.
 *
 * The control is host-side (packages/workdo/ is not edited): `App\Support\ModuleRouteManifest`
 * rules enforced by `App\Http\Middleware\ModuleAdministrativeRouteGuard`, the same vehicle
 * P1-SEC-68, P1-SEC-84 and P1-SEC-87 used.
 */
final class MarketingStoreScreenOwnershipTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function enableMarketing(): void
    {
        AddOnManager::create([
            'module' => 'Marketing', 'name' => 'Marketing',
            'monthly_price' => 0, 'yearly_price' => 0,
            'is_enable' => 1, 'package_name' => 'marketing',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['Marketing']);

        foreach (glob(base_path('packages/workdo/Marketing/src/database/migrations/*.php')) ?: [] as $file) {
            (require $file)->up();
        }

        $this->assertTrue(Schema::hasTable('contact_infos'),
            'PREMISE: the module tables are absent, so every assertion below would pass for the wrong reason.');
    }

    private function entitle(User $owner): void
    {
        DB::table('user_active_modules')->insert([
            'user_id' => $owner->id, 'module' => 'Marketing',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->app->forgetInstance('lynomia.activated_modules.owner.' . $owner->id);

        $this->assertContains('Marketing', ActivatedModule($owner->id),
            'PREMISE: without the entitlement PlanModuleCheck refuses every request below.');
    }

    /**
     * A store whose id is neither 1 nor its owner's user id.
     *
     * THE FIRST FORM OF THIS FILE CLAIMED THIS IN ITS DOCBLOCK AND ARRANGED NOTHING, and an
     * independent review caught it. `makeTenant()` under `RefreshDatabase` creates the caller as
     * `users.id = 1` and the store as `stores.id = 1` -- the same fact this change's own harness fix
     * to `ModuleAdministrativeRouteGuardTest` asserts -- so "the caller's store", "store 1" and "the
     * caller's user id" were ONE number and two ways of choosing the wrong value passed every case:
     * mutating `ComparesRowOwnership::storeMatches()`'s `getCurrentStore($user->id)` to `$user->id`,
     * or to the literal `1`, left the whole file green (the negative legs name store 2 and still
     * refuse; the positive legs name store 1 and still admit). Both are executed as mutants below
     * and both now die.
     *
     * The shape is `PlatformUploaderDoorsTest::aStoreWhoseIdIsNobodyElses()`'s, which exists for
     * exactly this (TST-01): burn a tenant, then a merchant who owns nothing, so the store counter
     * and the user counter are out of step.
     *
     * @return array{0: User, 1: Store}
     */
    private function aStoreWhoseIdIsNobodyElses(): array
    {
        $this->makeTenant();                        // store 1, owned by user 1
        $this->makeMerchant();                      // user 2 owns nothing
        [$merchant, $store] = $this->makeTenant();  // store 2, owned by user 3

        $this->assertGreaterThan(1, (int) $store->id, 'PREMISE: the store under test must not be store 1.');
        $this->assertNotSame((int) $store->id, (int) $merchant->id,
            "PREMISE: the store under test must not share its id with its owner's user id, or a guard that "
            . 'compared the caller\'s USER id instead of their store would pass every case here.');

        return [$merchant, $store];
    }

    /**
     * Merchant A (signed in, entitled, holding every permission these handlers ask for) and a
     * SECOND tenant's store.
     *
     * @return array{0: User, 1: Store, 2: Store}
     */
    private function arrange(): array
    {
        $this->enableMarketing();

        [$a, $storeA] = $this->aStoreWhoseIdIsNobodyElses();
        [, $storeB] = $this->makeTenant();

        foreach (['Update Store Data', 'Update Block Setting', 'Update PWA Setting', 'Update QR Setting'] as $p) {
            $this->grantPermission($a, $p);
        }

        $this->entitle($a);

        $a = User::find($a->id);

        $this->assertSame((int) $storeA->id, (int) getCurrentStore($a->id),
            'PREMISE: the caller must resolve to its OWN store, or "the store from the request" and '
            . '"the store from the principal" are the same number and no mutation of the guard is visible.');
        $this->assertNotSame((int) $storeA->id, (int) $storeB->id, 'PREMISE: two distinct stores.');
        $this->assertNotSame((int) $storeA->id, (int) $a->id,
            "PREMISE, re-asserted at the point of use: the caller's store id and the caller's user id must "
            . 'differ, or the two mutants this file exists to kill survive it.');

        $this->assertTheEntitlementAdmitsThisPrincipal($a);

        return [$a, $storeA, $storeB];
    }

    /**
     * The guard's refusal, not merely "nothing happened": a 500 inside the handler, a validator and
     * a missing fixture row all leave a row unchanged too (skill §6.1/§6.14).
     *
     * THE FLASH ALONE CANNOT NAME THE GUARD HERE, and the first version of this helper assumed it
     * could. `PlanModuleCheck` refuses with the literal `__('Permission denied ')` while the guard
     * uses `__('Permission denied')` -- the Helpdesk suite tells them apart by that trailing space
     * -- but MEASURED IN THIS APPLICATION `__('Permission denied')` already RESOLVES to
     * `'Permission denied '`, so after translation the two messages are byte-identical and a flash
     * assertion cannot say which middleware answered. (A literal `'Permission denied'` therefore
     * fails against the guard's own refusal, which is how this was found.)
     *
     * What distinguishes them is the POSITIVE CONTROL every case below ends with: the same
     * principal, the same route and the same verb succeed for the caller's OWN store. A plan-gate
     * refusal is per route and per principal, so it cannot refuse one request and admit the other;
     * only an ownership rule can. `assertTheEntitlementAdmitsThisPrincipal()` pins the same premise
     * ahead of time, so a case whose control is accidentally dropped still cannot pass vacuously.
     */
    private function assertRefusedByTheGuard($response, string $because): void
    {
        $response->assertRedirect(route('dashboard'));
        $this->assertSame(__('Permission denied'), session('error'), $because);
    }

    /**
     * PREMISE: this principal is NOT refused by PlanModuleCheck on a Marketing route, so every
     * refusal below is the ownership rule's and not the plan gate's.
     *
     * `marketing/store` is the module's own screen behind the same `auth` + `PlanModuleCheck:Marketing`
     * group and carries no ownership rule, so the plan gate is the only thing that could redirect it.
     */
    private function assertTheEntitlementAdmitsThisPrincipal(User $a): void
    {
        $response = $this->actingAs($a)->get('marketing/store');

        $this->assertNotSame(404, $response->status(), 'PREMISE: the module route is not registered.');
        $this->assertFalse(
            $response->isRedirect(route('dashboard')) && session('error') === __('Permission denied'),
            'PREMISE: PlanModuleCheck refuses this principal on Marketing routes, so every refusal '
            . 'below would be the plan gate\'s and no ownership rule would be measured.'
        );
    }

    public function test_a_merchant_cannot_rewrite_another_tenants_store_row(): void
    {
        [$a, $storeA, $storeB] = $this->arrange();

        $before = DB::table('stores')->where('id', $storeB->id)->first();

        $response = $this->actingAs($a)->post('marketing/Store/update/' . $storeB->id, [
            'slug' => 'hijacked-slug',
            'title' => 'Hijacked Name',
            'sub_title' => 'x',
            'description' => 'x',
            'designation' => 'x',
        ]);

        $after = DB::table('stores')->where('id', $storeB->id)->first();

        $this->assertSame($before->slug, $after->slug,
            "A merchant rewrote ANOTHER TENANT's store SLUG -- the storefront's public identity -- "
            . 'through marketing/Store/update/{id}. The handler\'s own check is Store::where(\'id\', '
            . '$store->id)->count(), which can never be zero.');
        $this->assertSame($before->name, $after->name,
            "A merchant rewrote ANOTHER TENANT's store name.");

        $this->assertRefusedByTheGuard($response,
            'The row was unchanged but not because the guard refused: a 500 or a validator leaves it unchanged too.');

        // POSITIVE CONTROL: their OWN store must still be writable, or the refusal says nothing.
        $this->actingAs($a)->post('marketing/Store/update/' . $storeA->id, [
            'slug' => 'my-own-new-slug',
            'title' => 'My Own New Name',
            'sub_title' => 'x',
            'description' => 'x',
            'designation' => 'x',
        ]);

        $this->assertSame('my-own-new-slug',
            (string) DB::table('stores')->where('id', $storeA->id)->value('slug'),
            'A merchant can no longer edit their OWN business card, so the refusal above is not about ownership.');
    }

    public function test_a_merchant_cannot_write_card_block_rows_into_another_tenants_store(): void
    {
        [$a, $storeA, $storeB] = $this->arrange();

        $response = $this->actingAs($a)->post('marketing/store/block-setting/' . $storeB->id, [
            'theme_name' => 'theme1',
            'order' => 'contact_info,services',
            'is_contact_info_enabled' => 'on',
            'is_bussiness_hour_enabled' => 'on',
        ]);

        $this->assertFalse(DB::table('contact_infos')->where('store_id', $storeB->id)->exists(),
            "A merchant created a card-block row inside ANOTHER TENANT's store through "
            . 'marketing/store/block-setting/{id}; the handler keys nine tables on the route parameter.');
        $this->assertFalse(DB::table('store_hours')->where('store_id', $storeB->id)->exists(),
            "A merchant created a business-hours row inside ANOTHER TENANT's store.");

        $this->assertRefusedByTheGuard($response, 'No row was created, but not because the guard refused.');

        // POSITIVE CONTROL
        $this->actingAs($a)->post('marketing/store/block-setting/' . $storeA->id, [
            'theme_name' => 'theme1',
            'order' => 'contact_info,services',
            'is_contact_info_enabled' => 'on',
            'is_bussiness_hour_enabled' => 'on',
        ]);

        $this->assertTrue(DB::table('contact_infos')->where('store_id', $storeA->id)->exists(),
            'A merchant can no longer configure their OWN card blocks, so the refusal above is not about ownership.');
    }

    public function test_a_merchant_cannot_write_another_tenants_qr_settings(): void
    {
        [$a, $storeA, $storeB] = $this->arrange();

        $response = $this->actingAs($a)->post('marketing/store/custom_qrcode/' . $storeB->id, [
            'foreground_color' => '#123456',
            'qr_text' => 'planted',
        ]);

        $this->assertFalse(DB::table('store_qrs')->where('store_id', $storeB->id)->exists(),
            "A merchant wrote ANOTHER TENANT's QR-code settings through marketing/store/custom_qrcode/{id}: "
            . "Storeqr::updateOrCreate(['store_id' => \$id], ...) takes the store from the route.");

        $this->assertRefusedByTheGuard($response, 'No row was written, but not because the guard refused.');

        // POSITIVE CONTROL
        $this->actingAs($a)->post('marketing/store/custom_qrcode/' . $storeA->id, [
            'foreground_color' => '#123456',
            'qr_text' => 'mine',
        ]);

        $this->assertTrue(DB::table('store_qrs')->where('store_id', $storeA->id)->exists(),
            'A merchant can no longer write their OWN QR settings, so the refusal above is not about ownership.');
    }

    /**
     * The handler writes with a RELATIVE path (`storage/uploads/...`, resolved against the process's
     * cwd) after creating the directory with an ABSOLUTE one (`storage_path('uploads/...')`), so
     * both candidates are checked: asserting on only one of them would read "not written" from a
     * path mismatch rather than from the guard.
     *
     * @return list<string>
     */
    private function manifestPaths(int $storeId): array
    {
        return array_values(array_unique([
            storage_path('uploads/theme_app/store_' . $storeId . '/manifest.json'),
            base_path('storage/uploads/theme_app/store_' . $storeId . '/manifest.json'),
        ]));
    }

    private function manifestExists(int $storeId): bool
    {
        foreach ($this->manifestPaths($storeId) as $path) {
            if (is_file($path)) {
                return true;
            }
        }

        return false;
    }

    private function removeManifest(int $storeId): void
    {
        foreach ($this->manifestPaths($storeId) as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_a_merchant_cannot_overwrite_another_tenants_pwa_manifest(): void
    {
        [$a, $storeA, $storeB] = $this->arrange();

        // PREMISE: savePWA() reads $company_setting['enable_businesslink'] to build start_url, and an
        // absent key is an ErrorException BEFORE the manifest is written -- the handler would then
        // write nothing for anybody and "no file" would say nothing about the guard (skill §6.1).
        DB::table('settings')->insert([
            'name' => 'enable_businesslink', 'value' => 'on',
            'created_by' => $a->id, 'store_id' => $storeA->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Cache::flush();

        $payload = [
            'pwa_business' => 'on',
            'pwa_app_title' => 'Planted Title',
            'pwa_app_name' => 'Planted',
            'pwa_app_background_color' => '#ffffff',
            'pwa_app_theme_color' => '#000000',
        ];

        $this->removeManifest((int) $storeB->id);
        $this->removeManifest((int) $storeA->id);

        $response = $this->actingAs($a)->post('marketing/store/pwa/' . $storeB->id, $payload);

        $wroteTheirs = $this->manifestExists((int) $storeB->id);
        $this->removeManifest((int) $storeB->id);

        $this->assertFalse($wroteTheirs,
            "A merchant wrote ANOTHER TENANT's PWA manifest.json through marketing/store/pwa/{id}: the "
            . 'handler interpolates the route parameter straight into the path.');

        $this->assertRefusedByTheGuard($response, 'No file was written, but not because the guard refused.');

        // POSITIVE CONTROL: the write really happens for the caller's OWN store, so the absence above means something.
        $this->actingAs($a)->post('marketing/store/pwa/' . $storeA->id, $payload);

        $wroteMine = $this->manifestExists((int) $storeA->id);
        $this->removeManifest((int) $storeA->id);

        $this->assertTrue($wroteMine,
            'The handler did not write the manifest even for the caller\'s OWN store, so the absence above '
            . 'proves nothing about the guard.');
    }

    public function test_a_merchant_cannot_delete_an_image_from_another_tenants_gallery(): void
    {
        [$a, $storeA, $storeB] = $this->arrange();

        $content = json_encode([['id' => 1, 'image' => 'a.png'], ['id' => 2, 'image' => 'b.png']]);

        foreach ([$storeA, $storeB] as $store) {
            DB::table('galleries')->insert([
                'store_id' => $store->id,
                'content' => $content,
                'created_by' => (int) $store->created_by,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (class_exists(\Workdo\Marketing\app\Models\Gallery::class)) {
            (new \Workdo\Marketing\app\Models\Gallery)->flushCache();
        }

        $response = $this->actingAs($a)->post('marketing/Store/destroy', [
            'store_id' => $storeB->id,
            'id' => 2,
        ]);

        $this->assertSame($content,
            (string) DB::table('galleries')->where('store_id', $storeB->id)->value('content'),
            "A merchant removed an image from ANOTHER TENANT's business-card gallery: destroyGallery() "
            . "reads Gallery::where('store_id', \$request->store_id) straight from the POST body.");

        $this->assertRefusedByTheGuard($response, 'The gallery was unchanged, but not because the guard refused.');

        // POSITIVE CONTROL
        $this->actingAs($a)->post('marketing/Store/destroy', [
            'store_id' => $storeA->id,
            'id' => 2,
        ]);

        $this->assertNotSame($content,
            (string) DB::table('galleries')->where('store_id', $storeA->id)->value('content'),
            'A merchant can no longer manage their OWN gallery, so the refusal above is not about ownership.');
    }

    /**
     * THE MULTIPART DIVERGENCE, driven because `tenant-store:` reads `input('store_id')` while
     * `destroyGallery()` reads `$request->store_id`.
     *
     * `Request::__get` reads `all()`, which is
     * `array_replace_recursive($this->input(), $this->allFiles())`, so a FILE part named like the
     * key the guard judged REPLACES it for every reader of `$request->store_id`. That is a measured
     * bypass in this codebase: `CampaignIntentOwnershipGuard` read `return_type` with `input()`
     * while its handler read `$request->return_type`, and one multipart request skipped the whole
     * ownership check (P1-SEC-69 c, review finding 2).
     *
     * What this case measures, rather than argues: whether the same shape moves the gallery write
     * onto another tenant's row. It cannot carry a foreign store id -- `allFiles()` values are
     * `UploadedFile` objects, not strings -- so the handler cannot be pointed at store B this way;
     * the guard is now asked about the ambiguity itself and refuses it, which is also what keeps
     * the two readers from ever disagreeing here.
     */
    public function test_a_file_part_named_like_the_judged_key_cannot_move_the_gallery_write(): void
    {
        [$a, $storeA, $storeB] = $this->arrange();

        $content = json_encode([['id' => 1, 'image' => 'a.png'], ['id' => 2, 'image' => 'b.png']]);

        foreach ([$storeA, $storeB] as $store) {
            DB::table('galleries')->insert([
                'store_id' => $store->id,
                'content' => $content,
                'created_by' => (int) $store->created_by,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (class_exists(\Workdo\Marketing\app\Models\Gallery::class)) {
            (new \Workdo\Marketing\app\Models\Gallery)->flushCache();
        }

        $response = $this->actingAs($a)->call('POST', 'marketing/Store/destroy',
            ['store_id' => $storeA->id, 'id' => 2],
            [],
            ['store_id' => \Illuminate\Http\UploadedFile::fake()->create('store_id.txt', 1)]
        );

        $this->assertSame($content,
            (string) DB::table('galleries')->where('store_id', $storeB->id)->value('content'),
            "A file part named like the key the guard judged moved the gallery write onto ANOTHER TENANT's row.");
        $this->assertSame($content,
            (string) DB::table('galleries')->where('store_id', $storeA->id)->value('content'),
            'The request was authorised on the caller\'s own store and then wrote with a value the guard '
            . 'never saw, so the guard and the handler disagree about which row is being touched.');

        $this->assertRefusedByTheGuard($response,
            'The request was not refused, so the guard accepted a key it cannot have read the same way '
            . 'the handler does.');
    }

    /**
     * THE EMPTY FILE PART IS NOT A SECOND BYPASS, AND THIS CASE RECORDS THE REFUTATION.
     *
     * An independent review raised it as one: `hasFile()` tests a VALID upload, while what would
     * cause a guard/handler divergence is the key being PRESENT in `allFiles()`. On a `Request`
     * built directly that is true, and measured below. **Through the kernel it is not**: the empty
     * part is normalised away before any middleware runs, so the guard and the handler read the
     * same value and there is nothing to disagree about.
     *
     * The guard keys on key presence anyway, as a superset that costs nothing -- but the claim in
     * its docblock is hardening, not a closed hole, and this case is what keeps it honest. If a
     * framework change ever lets the shape through, the second half of this test fails and the
     * guard's predicate is already right.
     */
    public function test_an_empty_file_part_does_not_reach_the_guard_through_the_kernel(): void
    {
        [$a, $storeA] = $this->arrange();

        $files = ['store_id' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]];

        // (1) On a Request built DIRECTLY the key is present in allFiles() -- which is what the guard
        // keys on, so the shape is refused on this path too. Laravel 12 made the handler's naive
        // reader SAFER here: all() no longer merges an EMPTY (UPLOAD_ERR_NO_FILE) part over the
        // posted scalar, so `$direct->store_id` is the posted id, not null. (Under Laravel 11 all()
        // returned null here -- the divergence the independent review raised. It no longer exists
        // even on a directly built Request, which strengthens the no-bypass conclusion.)
        $direct = \Illuminate\Http\Request::create('/probe', 'POST', ['store_id' => (string) $storeA->id], [], $files);

        $this->assertFalse($direct->hasFile('store_id'), 'hasFile() must be blind to this shape.');
        $this->assertTrue(array_key_exists('store_id', $direct->allFiles()),
            'On a directly built Request the key must be present in allFiles() -- this is what the guard keys on.');
        $this->assertSame((string) $storeA->id, (string) $direct->store_id,
            'Laravel 12: all() keeps the posted scalar and does not merge an empty file part over it.');
        $this->assertSame((string) $storeA->id, $direct->input('store_id'), 'input() must still see the posted id.');

        // (2) THROUGH THE KERNEL it does not survive, so no guard can be bypassed by it.
        $seen = [];
        \Illuminate\Support\Facades\Route::middleware('web')->post('w8-files-probe', function (\Illuminate\Http\Request $r) use (&$seen) {
            $seen = [
                'hasFile' => $r->hasFile('store_id'),
                'keyInAllFiles' => array_key_exists('store_id', $r->allFiles()),
                'input' => $r->input('store_id'),
                'get' => $r->store_id,
            ];

            return response('ok');
        });

        $this->actingAs($a)->call('POST', 'w8-files-probe', ['store_id' => (string) $storeA->id], [], $files);

        $this->assertNotSame([], $seen, 'PREMISE: the probe route was not reached, so nothing was measured.');
        $this->assertFalse($seen['keyInAllFiles'],
            'The empty file part now SURVIVES into middleware. The guard already refuses on key presence, so '
            . 'nothing is open -- but the docblock in ModuleAdministrativeRouteGuard calls this unreachable and '
            . 'must be corrected.');
        $this->assertSame($seen['input'], $seen['get'],
            'input() and $request->store_id diverged through the kernel, which is the bypass this case says '
            . 'does not happen.');
    }
}
