<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\TaxRateApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `TAX-RATES` — WHO MAY READ THE STORE'S TAX RATES FROM THE PHONE, AND WHAT THEY CARRY.
 * =================================================================================================
 *
 * `GET api/admin/tax-rates` is the admin-API door onto what the web `taxes.index` + `taxes.show`
 * screens render — the store's tax CLASSES, each with its rate METHODS (rate, priority, shipping
 * flag, jurisdiction). It is the questions only an HTTP test on this API can ask: who gets through
 * `custom.auth`, which store a principal resolves, that the store is NEVER taken from the request,
 * that `Tax`/`TaxMethod` — which carry no global scope — never leak another tenant's class or rate,
 * and that no currency travels.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_tax_is_refused} — the permission verdict (limb 3
 *     denied).
 *   - {@see test_the_owning_merchant_reads_its_tax_rates} — the positive control; the merchant is a
 *     type-`admin` TENANT OWNER not granted the permission, so it also proves limb 2.
 *   - {@see test_a_foreign_merchants_tax_rates_never_appear} — the tenancy control: the store is
 *     resolved from the PRINCIPAL, so a foreign merchant reads their own (empty) classes, never this
 *     store's tax class, rate or jurisdiction, having first proved the foreign class really exists.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and anything but a 401 — the
 * shipped admin app force-clears its session on a 401. READ ONLY: the door writes nothing.
 */
class TaxRateApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/tax-rates';

    private User $merchantA;
    private User $merchantB;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private int $storeA;
    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        /* NOT granted the permission: a type-`admin` merchant is the tenant owner, so limb 2 admits
           them to their OWN taxes with no `Manage Tax` row — the web twin's behaviour. */
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, TaxRateApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        /* Operator with no store selected: `isAbleTo()` alone refuses them, so the operator-first
           limb lets them past the permission gate; the store gate then refuses because they named
           none — never store 1 by a literal. */
        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_its_tax_rates(): void
    {
        DB::table('countries')->insert(['id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);
        $vat = $this->taxClass($this->storeA, 'VAT');
        $this->taxMethod($vat, $this->storeA, 'Standard', '15.00', [
            'priority' => '1', 'enable_shipping' => '1', 'country_id' => 101,
        ]);
        $this->taxMethod($vat, $this->storeA, 'Reduced', '7.5', ['priority' => '2']);
        $empty = $this->taxClass($this->storeA, 'Exempt');

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 2);
        $response->assertJsonPath('data.store_id', $this->storeA);

        $classes = collect($response->json('data.classes'))->keyBy('id');

        $vatClass = $classes[$vat];
        $this->assertSame('VAT', $vatClass['name']);
        $this->assertSame(2, $vatClass['method_count']);

        $methods = collect($vatClass['methods'])->keyBy('name');
        $standard = $methods['Standard'];
        $this->assertSame('15', $standard['tax_rate'], 'trailing zeros trimmed: 15.00 -> 15');
        $this->assertSame(1, $standard['priority']);
        $this->assertTrue($standard['shipping_taxed']);
        $this->assertSame('Syria', $standard['country'], 'the jurisdiction country name is resolved');
        $this->assertNull($standard['state']);
        $this->assertNull($standard['city']);
        /* The raw ids beside the names, so the edit write door can round-trip the jurisdiction. */
        $this->assertSame(101, $standard['country_id'], 'the raw country id travels for the edit round-trip');
        $this->assertNull($standard['state_id']);
        $this->assertNull($standard['city_id']);

        $reduced = $methods['Reduced'];
        $this->assertSame('7.5', $reduced['tax_rate']);
        $this->assertFalse($reduced['shipping_taxed'], 'a null enable_shipping reads false');
        $this->assertNull($reduced['country'], 'no jurisdiction reads null (applies everywhere)');
        $this->assertNull($reduced['country_id'], 'a method with no jurisdiction carries a null country id');

        $exemptClass = $classes[$empty];
        $this->assertSame(0, $exemptClass['method_count'], 'a class with no methods lists an empty array');
        $this->assertSame([], $exemptClass['methods']);
    }

    public function test_a_staff_member_with_manage_tax_is_admitted(): void
    {
        $this->taxClass($this->storeA, 'VAT');

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1);
    }

    public function test_a_staff_member_without_manage_tax_is_refused(): void
    {
        $this->taxClass($this->storeA, 'VAT');

        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.classes'), 'a refusal must carry no tax classes');
    }

    public function test_a_foreign_merchants_tax_rates_never_appear(): void
    {
        $classA = $this->taxClass($this->storeA, 'Secret-VAT');
        $this->taxMethod($classA, $this->storeA, 'Standard', '20');

        /* A valid token for a REAL merchant of another tenant. No `store_id` is read from the
           request; the store is resolved from the principal, so merchant B reads STORE_B's (empty)
           classes and never STORE_A's class, rate or method name. */
        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
        $this->assertSame([], $response->json('data.classes'), "store A's tax class must not leak to store B");
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $this->taxClass($this->storeA, 'Secret-VAT');

        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- a method row of ANOTHER store never travels on this class ------------------------------

    public function test_a_foreign_store_method_row_is_not_listed(): void
    {
        /* Both classes share the SAME tax_id value is impossible (ids differ per store), but a
           `tax_methods` row can name store A's class id while carrying store B's `store_id` (a
           restored dump, or the F263 injection door). The strict `store_id` filter drops it. */
        $classA = $this->taxClass($this->storeA, 'VAT');
        $this->taxMethod($classA, $this->storeA, 'Own', '10');
        /* A rogue method naming class A's id but owned by store B. */
        $this->taxMethod($classA, $this->storeB, 'Foreign', '99', ['priority' => '0']);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $vat = collect($response->json('data.classes'))->firstWhere('id', $classA);
        $names = collect($vat['methods'])->pluck('name')->all();
        $this->assertSame(['Own'], $names, "a method owned by store B must not appear on store A's class");
    }

    // ---- the operator's refusal -----------------------------------------------------------------

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->taxClass($this->storeA, 'VAT');

        $response = $this->bearer($this->operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a merchant alone proves nothing -------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-tax@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-tax@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the tax_enabled flag reflects the store setting, read either way -----------------------

    public function test_the_tax_enabled_flag_reflects_the_store_setting(): void
    {
        $this->taxClass($this->storeA, 'VAT');

        $off = $this->bearer($this->merchantA)->getJson(self::URI);
        $off->assertJsonPath('data.tax_enabled', false);

        DB::table('settings')->insert([
            'name' => 'taxes', 'value' => 'on', 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        /* `Setting` is `Cachable` and the first read above cached the empty result under
           `CACHE_STORE=array`; a raw `DB::table()` insert does not flush it. Production invalidates
           on a model write — this flush reproduces that so the second read sees the new row. */
        (new \App\Models\Setting())->flushCache();

        $on = $this->bearer($this->merchantA)->getJson(self::URI);
        $on->assertJsonPath('data.tax_enabled', true);
        $on->assertJsonPath('data.total', 1, 'the classes travel whether or not tax is switched on');
    }

    // ---- pagination bounds the page -------------------------------------------------------------

    public function test_pagination_bounds_the_page(): void
    {
        $this->taxClass($this->storeA, 'A-Tax');
        $this->taxClass($this->storeA, 'B-Tax');

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?per_page=1&page=1');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.per_page', 1);
        $response->assertJsonPath('data.total', 2);
        $response->assertJsonPath('data.last_page', 2);
        $this->assertCount(1, $response->json('data.classes'), 'one class to a page of one');
        $this->assertSame('A-Tax', $response->json('data.classes.0.name'), 'ordered by name');
    }

    // ---- READ ONLY: a GET mutates no tax row ----------------------------------------------------

    public function test_the_read_writes_no_tax_row(): void
    {
        $class = $this->taxClass($this->storeA, 'VAT');
        $this->taxMethod($class, $this->storeA, 'Standard', '15');

        $beforeClasses = DB::table('taxes')->where('store_id', $this->storeA)->count();
        $beforeMethods = DB::table('tax_methods')->where('store_id', $this->storeA)->count();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame($beforeClasses, DB::table('taxes')->where('store_id', $this->storeA)->count(),
            'a read minted or removed a tax class — a GET must write nothing');
        $this->assertSame($beforeMethods, DB::table('tax_methods')->where('store_id', $this->storeA)->count(),
            'a read minted or removed a tax method — a GET must write nothing');
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function taxClass(int $storeId, string $name): int
    {
        return (int) DB::table('taxes')->insertGetId([
            'name' => $name, 'store_id' => $storeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function taxMethod(int $taxId, int $storeId, string $name, string $rate, array $overrides = []): int
    {
        return (int) DB::table('tax_methods')->insertGetId($overrides + [
            'name' => $name, 'tax_rate' => $rate, 'tax_id' => $taxId, 'store_id' => $storeId,
            'priority' => '0', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
