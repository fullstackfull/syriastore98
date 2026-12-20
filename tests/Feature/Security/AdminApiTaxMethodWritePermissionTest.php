<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TAX-RATES(b) — THE ADMIN-API TAX-METHOD (RATE) WRITERS, the WRITE twin of the web
 * `TaxMethodController::store/update/destroy`.
 * =================================================================================================
 *
 * The admin app could READ a store's tax classes and their rates (`TaxRateApiController`,
 * TAX-RATES(a)) and could create/rename/delete the CLASSES (`AddTax`/`UpdateTax`/`DeleteTax`,
 * pinned by `AdminApiTaxShippingWritePermissionTest`), but had no door for the RATES themselves. A
 * merchant on a phone saw "VAT charges 15%" and could not change it. `AddTaxMethod`,
 * `UpdateTaxMethod` and `DeleteTaxMethod` close that, reusing the web controller's own business
 * rules rather than a second engine.
 *
 * A TAX RATE IS A MONEY INPUT. `TaxMethod::tax_rate` feeds the cart's tax calculation
 * (`Cart::getProductTaxAmount()` → `Product::ProductPrice()`), so these writers reproduce the web
 * controller's F263 controls, each of which closed a measured cross-tenant money defect:
 *
 *   - TENANCY: `TaxMethod` registers no `StoreScope` and is absent from `scoped_models`, so a bare
 *     id reaches every tenant. The store is resolved through the CALLER (`resolveOwnedStore`, which
 *     validates ownership, never a raw request store_id), and the row lookup carries
 *     `where('store_id', $store->id)`, so a foreign id resolves to null and refuses.
 *   - `tax_id` THROUGH THE STORE on create: the class is found by the caller's store before it is
 *     assigned, so a `tax_id` naming another tenant's class cannot be written — the F263
 *     "create that was a cross-tenant write" is closed here the same way.
 *   - `store_id`/`tax_id` ARE NEVER REASSIGNED on update: the row is found BY this store's id, so
 *     writing them back is the F258/F263 row theft.
 *   - JURISDICTION (AUD-4): a state needs a country and a city needs a state, or the row is charged
 *     to nobody.
 *
 * AUTHORIZATION mirrors the sibling tax-class doors (`callerMayActInStore`, which is the store
 * owner OR a holder of a store-scoped permission), never a 401. `ApiResponser::error()` is HTTP 200
 * `{status:0}` for a not-found/validation refusal; `storePermissionDenied()` is a 403 for a
 * permission refusal (never 401 — the shipped app force-logs-out on 401). The seeded names are the
 * web controller's own `Create/Edit/Delete Tax Method`.
 *
 * THE OPERATOR IS ADMITTED, AS ON THE TAX-CLASS SIBLING — RECORDED, NOT RESOLVED. `callerMayActInStore`
 * routes through `MerchantPermissions::allowsAny`, which returns the wildcard for the platform
 * operator, so the operator writes here even though the web `TaxMethodController` refuses them by
 * name. That is the same divergence `AdminApiTaxShippingWritePermissionTest` records as a pending
 * owner decision (F157/F263 reaching the API is a product change, not a side effect of a parity
 * door), kept CONSISTENT across the tax writers rather than diverging per door. Pinned by
 * `test_the_platform_operator_still_writes_PENDING_AN_OWNER_DECISION`.
 */
class AdminApiTaxMethodWritePermissionTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** A rate a basket would actually be taxed at, distinctive enough not to collide. */
    private const ORIGINAL_RATE = '13.75';

    private const NEW_RATE = '9.50';

    private const ORIGINAL_METHOD_NAME = 'TAXMETHOD-ORIGINAL-RATE';

    private const ATTACKER_NAME = 'RENAMED-BY-UNPERMITTED-STAFF';

    /** @return array{0:User,1:Store,2:int,3:int} merchant, store, taxClassId, taxMethodId */
    private function tenantWithTaxMethod(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $taxId = (int) DB::table('taxes')->insertGetId([
            'name' => 'TAXMETHOD-CLASS',
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $taxMethodId = (int) DB::table('tax_methods')->insertGetId([
            'name' => self::ORIGINAL_METHOD_NAME,
            'tax_rate' => self::ORIGINAL_RATE,
            'tax_id' => $taxId,
            'priority' => 1,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [User::find($merchant->id), $store, $taxId, $taxMethodId];
    }

    private function staffIn(User $owner, Store $store, ?string $permission = null): User
    {
        $staff = $this->makeStaff($owner);
        $staff->current_store = $store->id;
        $staff->save();

        if ($permission !== null) {
            $this->grantPermission(User::find($staff->id), $permission);
        }

        return User::find($staff->id);
    }

    private function as(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $user->createToken('auth_token')->plainTextToken
        );
    }

    // ───────────────────────────────────────────────────────────────────── the three calls

    private function addMethod(User $u, Store $s, int $taxId, array $over = [])
    {
        return $this->as($u)->postJson('/api/admin/addtaxmethod', array_merge([
            'store_id' => $s->id,
            'tax_id' => $taxId,
            'name' => 'MINTED-RATE',
            'tax_rate' => self::NEW_RATE,
            'priority' => 1,
        ], $over));
    }

    private function updateMethod(User $u, Store $s, int $methodId, array $over = [])
    {
        return $this->as($u)->postJson('/api/admin/updatetaxmethod', array_merge([
            'store_id' => $s->id,
            'tax_method_id' => $methodId,
            'name' => self::ATTACKER_NAME,
            'tax_rate' => self::NEW_RATE,
            'priority' => 1,
        ], $over));
    }

    private function deleteMethod(User $u, Store $s, int $methodId)
    {
        return $this->as($u)->deleteJson('/api/admin/deletetaxmethod', [
            'store_id' => $s->id,
            'tax_method_id' => $methodId,
        ]);
    }

    // ───────────────────────────────────────────────────────── reads, through the table

    /**
     * `TaxMethod` is `Cachable` and absent from `scoped_models`, so a plain `TaxMethod::find()`
     * would serve a pre-write row from the array cache for the rest of the test. The query builder
     * is the only read that is a statement about the table.
     */
    private function methodRow(int $methodId): ?object
    {
        return DB::table('tax_methods')->where('id', $methodId)->first();
    }

    private function rate(int $methodId): ?float
    {
        $row = $this->methodRow($methodId);

        return $row === null ? null : (float) $row->tax_rate;
    }

    private function methodName(int $methodId): ?string
    {
        $row = $this->methodRow($methodId);

        return $row === null ? null : (string) $row->name;
    }

    // ═══════════════════════════════════════════════════════════════════════════════ THE PREMISE

    public function test_premise_the_tax_method_fixture_is_real(): void
    {
        foreach (['taxes', 'tax_methods'] as $table) {
            $this->assertTrue(Schema::hasTable($table),
                $table . ' is absent from the test schema, so every assertion about it is vacuous');
        }

        [, , , $methodId] = $this->tenantWithTaxMethod();

        $this->assertEqualsWithDelta((float) self::ORIGINAL_RATE, $this->rate($methodId), 0.001,
            'fixture: the rate row was not written, so nothing below is about money');
    }

    // ════════════════════════════════════════════════════════════════════════════════ THE DEFECT

    public function test_a_staff_member_without_a_tax_method_permission_cannot_mint_a_rate(): void
    {
        [$merchant, $store, $taxId] = $this->tenantWithTaxMethod();
        $staff = $this->staffIn($merchant, $store);

        $this->assertSame(403, $this->addMethod($staff, $store, $taxId)->status(),
            'AddTaxMethod: a staff member holding no tax-method permission minted a rate');
        $this->assertSame(0, DB::table('tax_methods')->where('name', 'MINTED-RATE')->count(),
            'the refused call still inserted the rate');
    }

    public function test_a_staff_member_without_a_tax_method_permission_cannot_change_a_rate(): void
    {
        [$merchant, $store, , $methodId] = $this->tenantWithTaxMethod();
        $staff = $this->staffIn($merchant, $store);

        $this->assertSame(403, $this->updateMethod($staff, $store, $methodId)->status(),
            'UpdateTaxMethod: a staff member holding no tax-method permission changed a rate');
        $this->assertEqualsWithDelta((float) self::ORIGINAL_RATE, $this->rate($methodId), 0.001,
            'THE REFUSED CALL STILL REWROTE THE TAX RATE — the figure a basket is taxed at');
        $this->assertSame(self::ORIGINAL_METHOD_NAME, $this->methodName($methodId),
            'the refused call still wrote tax_methods.name');
    }

    public function test_a_staff_member_without_a_tax_method_permission_cannot_delete_a_rate(): void
    {
        [$merchant, $store, , $methodId] = $this->tenantWithTaxMethod();
        $staff = $this->staffIn($merchant, $store);

        $this->assertSame(403, $this->deleteMethod($staff, $store, $methodId)->status(),
            'DeleteTaxMethod: a staff member holding no tax-method permission deleted a rate');
        $this->assertNotNull($this->methodRow($methodId), 'the refused call still deleted the rate');
    }

    /** 403, NEVER 401, on all three. */
    public function test_none_of_the_three_refusals_is_a_401(): void
    {
        [$merchant, $store, $taxId, $methodId] = $this->tenantWithTaxMethod();
        $staff = $this->staffIn($merchant, $store);

        foreach ([
            'addtaxmethod' => $this->addMethod($staff, $store, $taxId),
            'updatetaxmethod' => $this->updateMethod($staff, $store, $methodId),
            'deletetaxmethod' => $this->deleteMethod($staff, $store, $methodId),
        ] as $route => $response) {
            $this->assertNotSame(401, $response->status(),
                $route . ': a 401 logs the merchant out of the whole app');
            $this->assertSame(403, $response->status(),
                $route . ': the refusal is not an explicit 403. ApiResponser::error() answers HTTP '
                . '200 with {status: 0}, which no client distinguishes from success');
        }
    }

    // ═══════════════════════════════════════════════════════════════════════════════ THE CONTROLS

    public function test_the_store_owner_mints_a_rate(): void
    {
        [$merchant, $store, $taxId] = $this->tenantWithTaxMethod();

        $this->assertSame(200, $this->addMethod($merchant, $store, $taxId)->status(),
            'addtaxmethod refused the store owner');
        $this->assertSame(1, DB::table('tax_methods')->where('name', 'MINTED-RATE')->count(),
            'the owner got a 200 and no rate was minted, so the gate short-circuits the handler');
    }

    public function test_the_store_owner_changes_a_rate(): void
    {
        [$merchant, $store, , $methodId] = $this->tenantWithTaxMethod();

        $this->assertSame(200, $this->updateMethod($merchant, $store, $methodId)->status(),
            'updatetaxmethod refused the store owner');
        $this->assertEqualsWithDelta((float) self::NEW_RATE, $this->rate($methodId), 0.001,
            'the owner got a 200 and the rate did not change, so the gate short-circuits the handler');
        $this->assertSame(self::ATTACKER_NAME, $this->methodName($methodId));
    }

    public function test_the_store_owner_deletes_a_rate(): void
    {
        [$merchant, $store, , $methodId] = $this->tenantWithTaxMethod();

        $this->assertSame(200, $this->deleteMethod($merchant, $store, $methodId)->status(),
            'deletetaxmethod refused the store owner');
        $this->assertNull($this->methodRow($methodId),
            'the owner got a 200 and the rate survived, so the gate short-circuits the handler');
    }

    /** Staff holding the web twin's own names still write the matching route. */
    public function test_staff_holding_the_web_twins_name_still_write(): void
    {
        [$merchant, $store, $taxId, $methodId] = $this->tenantWithTaxMethod();

        $this->assertSame(200, $this->addMethod($this->staffIn($merchant, $store, 'Create Tax Method'), $store, $taxId)->status(),
            '`Create Tax Method` is what TaxMethodController::store() names, and it was refused on addtaxmethod');

        $this->assertSame(200, $this->updateMethod($this->staffIn($merchant, $store, 'Edit Tax Method'), $store, $methodId)->status(),
            '`Edit Tax Method` is what TaxMethodController::update() names, and it was refused on updatetaxmethod');
        $this->assertEqualsWithDelta((float) self::NEW_RATE, $this->rate($methodId), 0.001,
            'the permitted editor got a 200 but the rate did not change, so the gate is short-circuiting');

        $this->assertSame(200, $this->deleteMethod($this->staffIn($merchant, $store, 'Delete Tax Method'), $store, $methodId)->status(),
            '`Delete Tax Method` is what TaxMethodController::destroy() names, and it was refused on deletetaxmethod');
    }

    /** And `Manage Tax` — the wider grant the tax-class sibling also admits (`callerMayActInStore`). */
    public function test_staff_holding_manage_tax_still_write(): void
    {
        [$merchant, $store, $taxId, $methodId] = $this->tenantWithTaxMethod();
        $staff = $this->staffIn($merchant, $store, 'Manage Tax');

        $this->assertSame(200, $this->addMethod($staff, $store, $taxId)->status());
        $this->assertSame(1, DB::table('tax_methods')->where('name', 'MINTED-RATE')->count(),
            'the holder of `Manage Tax` got a 200 and no rate was minted');

        $this->assertSame(200, $this->updateMethod($staff, $store, $methodId)->status());
        $this->assertEqualsWithDelta((float) self::NEW_RATE, $this->rate($methodId), 0.001,
            'the holder of `Manage Tax` got a 200 and the rate did not change');

        $this->assertSame(200, $this->deleteMethod($staff, $store, $methodId)->status());
        $this->assertNull($this->methodRow($methodId),
            'the holder of `Manage Tax` got a 200 and the rate survived');
    }

    /**
     * The platform operator still writes. RECORDED DIVERGENCE from the web, which refuses them by
     * name — see the class docblock and the tax-class sibling's pending-owner case.
     */
    public function test_the_platform_operator_still_writes_PENDING_AN_OWNER_DECISION(): void
    {
        [, $store, , $methodId] = $this->tenantWithTaxMethod();

        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);

        $this->assertSame(200, $this->updateMethod($operator, $store, $methodId)->status(),
            'the platform operator was refused on updatetaxmethod. callerMayActInStore routes '
            . 'through MerchantPermissions::allowsAny, which returns the wildcard for the operator. '
            . 'If that admission is wrong it is the owner\'s F157/F263 decision reaching the API, '
            . 'which is a product change and not a side effect of a parity door.');
        $this->assertEqualsWithDelta((float) self::NEW_RATE, $this->rate($methodId), 0.001);
    }

    // ══════════════════════════════════════════════════════════════════════ TENANCY IS THE CONTROL

    /**
     * A member of another tenant holding `Edit Tax Method` and `Delete Tax Method` in their OWN
     * store is still refused, by `resolveOwnedStore()`, and changes no rate of this store.
     *
     * ASSERTED ON `status` IN THE ENVELOPE: a foreign store answers
     * `$this->error(['message' => 'Store not found!'])`, which is HTTP 200 with `{status: 0}`, so an
     * `assertNotSame(200, ...)` would fail against a working control.
     */
    public function test_another_tenants_member_is_refused_and_changes_no_rate(): void
    {
        [, $store, , $methodId] = $this->tenantWithTaxMethod();

        $outsiderMerchant = $this->makeMerchant();
        $outsiderStore = $this->makeStore($outsiderMerchant);
        $outsiderMerchant->current_store = $outsiderStore->id;
        $outsiderMerchant->save();
        $outsider = $this->staffIn(User::find($outsiderMerchant->id), $outsiderStore, 'Edit Tax Method');
        $this->grantPermission($outsider, 'Delete Tax Method');
        $outsider = User::find($outsider->id);

        $update = $this->updateMethod($outsider, $store, $methodId);
        $this->assertSame(0, $update->json('status'),
            'a member of another tenant was answered with a success envelope for this store\'s rate '
            . 'while holding `Edit Tax Method` in their OWN store');
        $this->assertEqualsWithDelta((float) self::ORIGINAL_RATE, $this->rate($methodId), 0.001,
            'the cross-tenant call rewrote another tenant\'s tax RATE');

        $delete = $this->deleteMethod($outsider, $store, $methodId);
        $this->assertSame(0, $delete->json('status'));
        $this->assertNotNull($this->methodRow($methodId),
            'the cross-tenant call deleted another tenant\'s tax rate');
    }

    /**
     * THE F263 CREATE-INJECTION CONTROL: a `tax_id` naming another tenant's tax class is refused on
     * create, so a holder of `Create Tax Method` cannot hang a rate off a foreign class (which the
     * storefront's tax calculation would then read through `Tax::tax_methods()`).
     */
    public function test_a_foreign_tax_id_cannot_be_targeted_on_create(): void
    {
        [$merchant, $store] = $this->tenantWithTaxMethod();

        // Another tenant's tax class.
        $otherMerchant = $this->makeMerchant();
        $otherStore = $this->makeStore($otherMerchant);
        $foreignTaxId = (int) DB::table('taxes')->insertGetId([
            'name' => 'OTHER-TENANT-CLASS',
            'store_id' => $otherStore->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The caller owns their store and holds `Create Tax Method`, but names the foreign class.
        $staff = $this->staffIn($merchant, $store, 'Create Tax Method');

        $response = $this->addMethod($staff, $store, $foreignTaxId, ['name' => 'INJECTED-RATE']);

        $this->assertSame(0, $response->json('status'),
            'a rate was minted against another tenant\'s tax class — the F263 create-injection');
        $this->assertSame(0, DB::table('tax_methods')->where('name', 'INJECTED-RATE')->count(),
            'the foreign-class create still inserted a rate');
        $this->assertSame(0, DB::table('tax_methods')->where('tax_id', $foreignTaxId)->count(),
            'a rate now hangs off the foreign tax class');
    }

    /** AUD-4: a city without a state matches no shopper and is refused on create and update. */
    public function test_a_jurisdiction_with_a_city_and_no_state_is_refused(): void
    {
        [$merchant, $store, $taxId, $methodId] = $this->tenantWithTaxMethod();

        $create = $this->addMethod($merchant, $store, $taxId, [
            'name' => 'BAD-JURISDICTION', 'city_id' => 99, 'state_id' => 0, 'country_id' => 0,
        ]);
        $this->assertSame(0, $create->json('status'),
            'a rate with a city and no state was created — it is charged to nobody (AUD-4)');
        $this->assertSame(0, DB::table('tax_methods')->where('name', 'BAD-JURISDICTION')->count());

        $update = $this->updateMethod($merchant, $store, $methodId, [
            'city_id' => 99, 'state_id' => 0, 'country_id' => 0,
        ]);
        $this->assertSame(0, $update->json('status'),
            'a rate was updated to a city with no state');
        $this->assertEqualsWithDelta((float) self::ORIGINAL_RATE, $this->rate($methodId), 0.001,
            'the refused jurisdiction update still rewrote the rate');
    }
}
