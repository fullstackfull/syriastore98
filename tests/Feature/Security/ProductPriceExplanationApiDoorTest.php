<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * `PRICE-006` — WHO MAY READ A PRODUCT'S PRICE BREAKDOWN FROM THE PHONE, AND WHOSE.
 * =================================================================================================
 *
 * `GET api/admin/product-price-explanation` is the admin-API door onto
 * {@see \App\Services\Commerce\PriceExplanation}, the engine the web panel's price preview has
 * rendered since `PRICE-006`. The engine's own arithmetic and reconciliation are tested by its unit
 * suite and the web door by {@see ProductPriceExplanationAuthorizationTest}; this file asks the
 * questions only an HTTP test on the ADMIN API can — *who gets through `custom.auth`, which store a
 * principal resolves, and that another tenant's commercial configuration never travels* — because a
 * `Customer`'s and a `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so {@see AdminApiCensusVerdictCoverageGateTest} can cite them:
 *   - {@see test_a_staff_member_without_manage_products_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_breakdown} — the positive control, so "nobody got in"
 *     cannot pass for a working gate.
 *   - {@see test_a_foreign_merchant_cannot_read_this_stores_breakdown} — the tenancy control: the
 *     store is resolved from the PRINCIPAL, so a foreign merchant reads a not-found refusal, never
 *     this store's price breakdown.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401 — the shipped admin app force-clears its session on a 401. Each refusal also asserts the
 * victim's sensitive figures are ABSENT from the body: a status-only assertion would pass on a
 * handler that refused and leaked the breakdown anyway.
 */
class ProductPriceExplanationApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const STAFF_A = 10;
    private const OPERATOR = 9;

    private const PRODUCT_A = 501;
    private const PRODUCT_B = 601;

    /** STORE_A's product list and sale prices — the figures no other tenant may read. */
    private const A_LIST = 200.00;
    private const A_SALE = 150.00;

    /** STORE_B's figures — the ones a foreign reader must not be shown. */
    private const B_LIST = 8888.88;
    private const B_SALE = 7777.77;

    private const URI = '/api/admin/product-price-explanation';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedCatalogue();
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_breakdown(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.product.id', self::PRODUCT_A);

        /* The feature IS the money: the breakdown explains the charge and reconciles to it. The
           sale price overrides the list price, which is the thing PRICE-006 asks to be explained. */
        $this->assertSame(self::A_SALE, (float) $response->json('data.explanation.unit_charged'));
        $this->assertTrue($response->json('data.explanation.reconciled'));
        $this->assertIsArray($response->json('data.explanation.components'));
        $this->assertIsArray($response->json('data.notes'));
    }

    public function test_a_staff_member_without_manage_products_is_refused(): void
    {
        $response = $this->bearer(User::find(self::STAFF_A))
            ->getJson(self::URI . '?id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());

        /* The gate is the permission, not the tenancy: this staff member is of STORE_A, so a leak
           here would be their own tenant's figures — and still must not travel on a refusal. */
        $this->assertBreakdownAbsent($response, self::A_LIST, self::A_SALE);
    }

    public function test_a_foreign_merchant_cannot_read_this_stores_breakdown(): void
    {
        /* A valid token for a REAL merchant of another tenant, holding `Manage Products`. No
           `store_id` is read from the request; the store is resolved from the principal, so merchant
           B resolves STORE_B and STORE_A's product is NOT FOUND — never STORE_A's breakdown. */
        $response = $this->bearer(User::find(self::MERCHANT_B))
            ->getJson(self::URI . '?id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'product_not_found');
        $this->assertNotSame(401, $response->status());
        $this->assertBreakdownAbsent($response, self::A_LIST, self::A_SALE);
    }

    // ---- the operator ---------------------------------------------------------------------------

    public function test_an_operator_who_named_a_store_reads_that_stores_breakdown(): void
    {
        /* The platform operator holds NO `Manage Products` permission — `isAbleTo()` alone refuses
           them — so this admission is through the operator-first limb. They must NAME a store, and
           the product must belong to it. */
        $operator = User::find(self::OPERATOR);
        $this->assertFalse($operator->isAbleTo(self::managePermission()),
            'premise, and the reason the gate is ordered the way it is: isAbleTo() refuses the operator.');

        $response = $this->bearer($operator)
            ->getJson(self::URI . '?store_id=' . self::STORE_A . '&id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertSame(self::A_SALE, (float) $response->json('data.explanation.unit_charged'),
            'the operator reads ANOTHER store\'s breakdown through the operator limb, which is the '
            . 'capability that limb exists for.');
    }

    public function test_an_operator_who_named_no_store_is_refused_no_store(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))
            ->getJson(self::URI . '?id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
        $this->assertBreakdownAbsent($response, self::A_LIST, self::A_SALE);
    }

    // ---- the token-boundary trap: a merchant alone proves nothing -------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI . '?id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertBreakdownAbsent($response, self::A_LIST, self::A_SALE);
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
            'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI . '?id=' . self::PRODUCT_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertBreakdownAbsent($response, self::A_LIST, self::A_SALE);
    }

    // ---- the id, and the variant id -------------------------------------------------------------

    public function test_a_non_integer_id_is_refused_rather_than_coerced(): void
    {
        /* `5abc` — MySQL coerces that to row 5 in a `WHERE id = ?` comparison, which is why the
           door uses filter_var and not is_numeric. It is refused, not read as product 5. */
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?id=5abc');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_id');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_variant_of_another_product_is_refused(): void
    {
        /* A variant that belongs to STORE_B's product, named against STORE_A's authorised product.
           `ProductVariant` carries no store scope and the id is caller input, so the door checks the
           variant belongs to the product it already authorised. */
        $foreignVariant = ProductVariant::forceCreate([
            'product_id' => self::PRODUCT_B, 'variant' => 'secret', 'price' => self::B_SALE,
            'sku' => 'PX-' . uniqid(), 'stock' => 1, 'store_id' => self::STORE_B,
        ]);

        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?id=' . self::PRODUCT_A . '&variant_id=' . $foreignVariant->id);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'variant_not_on_product');
        $this->assertNotSame(401, $response->status());
        $this->assertBreakdownAbsent($response, self::B_LIST, self::B_SALE);
    }

    public function test_a_missing_product_is_product_not_found(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?id=999999');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'product_not_found');
        $this->assertNotSame(401, $response->status());
    }

    // =============================================================================================

    /**
     * Neither the raw figure nor its two-decimal rendering may appear anywhere in the response.
     */
    private function assertBreakdownAbsent($response, float $list, float $sale): void
    {
        $body = $response->getContent();

        foreach ([$list, $sale] as $figure) {
            $this->assertStringNotContainsString(number_format($figure, 2, '.', ''), $body,
                'a refusal must not carry the store\'s price configuration.');
        }
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* Staff of store A, created_by the merchant, holding NO role — so `Manage Products`
                   is a question that can be asked of them and the answer is no. */
                'id' => self::STAFF_A, 'name' => 'Staff A', 'email' => 'staff@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* The platform operator. `isAbleTo()` alone refuses them, so the operator-first limb
                   lets them past the permission gate; they must name a store to resolve one. */
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => null,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => self::managePermission(), 'display_name' => self::managePermission(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            ['role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 3, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
        ]);

        DB::table('stores')->insert([
            [
                'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
                'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::STORE_B, 'name' => 'Store B', 'email' => 'store-b@example.test',
                'theme_id' => '1', 'slug' => 'store-b', 'created_by' => self::MERCHANT_B,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        (new User())->flushCache();
    }

    private function seedCatalogue(): void
    {
        $this->makeProduct(self::PRODUCT_A, self::STORE_A, self::MERCHANT_A, self::A_LIST, self::A_SALE);
        $this->makeProduct(self::PRODUCT_B, self::STORE_B, self::MERCHANT_B, self::B_LIST, self::B_SALE);
    }

    private function makeProduct(int $id, int $storeId, int $createdBy, float $price, float $salePrice): Product
    {
        return Product::forceCreate([
            'id' => $id,
            'name' => 'PX-' . $id,
            'slug' => 'px-' . $id . '-' . uniqid(),
            'description' => 'x',
            'price' => $price,
            'sale_price' => $salePrice,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 5,
            'low_stock_threshold' => 2,
            'status' => 1,
            'variant_product' => 0,
            'store_id' => $storeId,
            'created_by' => $createdBy,
        ]);
    }

    private static function managePermission(): string
    {
        return \App\Http\Controllers\Api\ProductPriceExplanationApiController::PERMISSION;
    }
}
