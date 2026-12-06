<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\DashboardController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Storage;

/**
 * LANE N ITEM 3 — THE BRAND AND LABEL LISTS, AND THE TWO IDS `AddProduct` USED TO DISCARD.
 * =================================================================================================
 *
 * Measured before any of this was written: `routes/api.php` declared NINE brand/label routes inside
 * the admin group and not one of them READ the set, so the shipped admin app could create, rename,
 * delete and toggle a brand it could never list; and `Api\DashboardController::AddProduct()` had no
 * rule and no assignment for `brand_id` or `label_id`, while the app's `ProductModel.fromJson()`
 * already parses both and `toJson()` already posts them. Every brand the app sent was discarded in
 * silence.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THESE CASES ARE ABOUT
 * -------------------------------------------------------------------------------------------------
 *
 * Two different questions, and they fail in different directions:
 *
 *   THE LISTS are reads, so the control is WHAT CAME BACK. A refusal that still carried the brand
 *   names would be a disclosure with a 403 painted on it, so every refusal case asserts the body
 *   does not contain the fixture's names as well as asserting the status.
 *
 *   `AddProduct` IS A WRITE, so the control is THE STORED COLUMN, read through `DB::table()`.
 *   `ProductBrand` and `ProductLabel` are `Cachable` and `products` is written through Eloquent
 *   here, but the question is about the table and not about an instance.
 *
 * NEITHER MODEL IS SCOPED. `ProductBrand`, `ProductLabel` and `Store` are all absent from
 * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and adds no
 * predicate for ANY principal — which is why the cross-tenant cases below can be written at all,
 * and why they are the ones that matter.
 *
 * -------------------------------------------------------------------------------------------------
 * NEVER 401 FOR AN AUTHENTICATED PRINCIPAL
 * -------------------------------------------------------------------------------------------------
 *
 * The shipped app force-clears its session on any 401, so a 401 for a merchant who lacks a
 * permission would sign them out of the whole app mid-task. Every refusal case asserts
 * `assertNotSame(401, …)`. The one correct 401 is `custom.auth`'s own, for a request carrying no
 * token at all.
 *
 * AND BECAUSE `ApiResponser::error()` ANSWERS HTTP 200 WITH `{status: 0}`, a status code cannot tell
 * admission from refusal on the write door. Those cases key on `status` and on the row.
 */
class ProductTaxonomyApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const BRANDS = '/api/admin/productbrandlist';

    private const LABELS = '/api/admin/productlabellist';

    private const ADD_PRODUCT = '/api/admin/addproduct';

    /*
    |--------------------------------------------------------------------------
    | The routes are really there, with the middleware every sibling carries
    |--------------------------------------------------------------------------
    */

    public function test_both_list_routes_exist_under_the_admin_prefix_and_carry_the_api_middleware(): void
    {
        foreach ([
            'api/admin/productbrandlist' => 'ProductBrandList',
            'api/admin/productlabellist' => 'ProductLabelList',
        ] as $uri => $method) {
            /*
             * READ FROM THE BOOTED ROUTER AND KEYED ON THE ACTION, not on the route file as text: a
             * later declaration of the same method+URI REPLACES the earlier one, so the file and
             * the dispatcher's table can disagree about both the handler and the middleware.
             */
            $route = collect(RouteFacade::getRoutes()->getRoutes())
                ->first(fn ($candidate) => $candidate->uri() === $uri && in_array('GET', $candidate->methods(), true));

            $this->assertNotNull($route, $uri . ' is not a GET route, so every assertion below '
                . 'would be satisfied by a 404');

            $this->assertSame(DashboardController::class . '@' . $method, $route->getActionName());

            foreach (['custom.auth', 'AdminApiLog'] as $expected) {
                $this->assertContains($expected, $route->gatherMiddleware(),
                    $uri . ' lost `' . $expected . '`, which every sibling admin API route carries');
            }
        }
    }

    public function test_an_anonymous_call_is_refused_by_the_middleware_and_discloses_nothing(): void
    {
        [, $store] = $this->permittedTenant();
        $this->brandIn($store, 'AnonBrand');

        foreach ([self::BRANDS, self::LABELS] as $path) {
            $response = $this->getJson($path . '?store_id=' . $store->id);

            /* 401 is correct HERE AND ONLY HERE: `custom.auth`'s answer for a token that is not
               there, unchanged by this slice. */
            $this->assertSame(401, $response->getStatusCode());
            $this->assertStringNotContainsString('AnonBrand', (string) $response->getContent());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The positive control, and the cross-tenant question in the same case
    |--------------------------------------------------------------------------
    */

    public function test_the_owning_merchant_reads_their_own_brands_and_not_another_tenants(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        [, $otherStore] = $this->permittedTenant();

        $mine = $this->brandIn($store, 'MineBrand');
        $theirs = $this->brandIn($otherStore, 'TheirsBrand');

        $response = $this->asUser($merchant)->getJson(self::BRANDS . '?store_id=' . $store->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'),
            'the owning merchant was refused their own brand list: ' . (string) $response->json('data.message'));

        $ids = array_map('intval', array_column((array) $response->json('data'), 'id'));

        $this->assertSame([$mine->id], $ids,
            'the brand list was not exactly this tenant\'s one brand: ' . json_encode($response->json('data')));
        $this->assertStringNotContainsString('TheirsBrand', (string) $response->getContent(),
            'another tenant\'s brand was served — neither model is in `scoped_models`, so the '
            . 'explicit predicate is the only control');
        $this->assertNotContains((int) $theirs->id, $ids);

        /* THE ROW IS THE SHAPE THE CLIENT NEEDS: a picker cannot be built from an id alone, and a
           management screen cannot render a toggle without `status`. */
        $row = ((array) $response->json('data'))[0];
        $this->assertSame(
            ['id', 'name', 'slug', 'logo', 'status', 'is_popular'],
            array_keys($row),
            'the brand row changed shape'
        );
        $this->assertSame('MineBrand', $row['name']);
    }

    public function test_the_owning_merchant_reads_their_own_labels_and_not_another_tenants(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        [, $otherStore] = $this->permittedTenant();

        $mine = $this->labelIn($store, 'MineLabel');
        $this->labelIn($otherStore, 'TheirsLabel');

        $response = $this->asUser($merchant)->getJson(self::LABELS . '?store_id=' . $store->id);

        $this->assertSame(1, (int) $response->json('status'),
            'the owning merchant was refused their own label list: ' . (string) $response->json('data.message'));

        $this->assertSame(
            [$mine->id],
            array_map('intval', array_column((array) $response->json('data'), 'id'))
        );
        $this->assertStringNotContainsString('TheirsLabel', (string) $response->getContent());

        $this->assertSame(
            ['id', 'name', 'slug', 'status'],
            array_keys(((array) $response->json('data'))[0]),
            '`product_labels` carries no logo and no is_popular column, so the row is three keys'
        );
    }

    /**
     * AN EMPTY SET IS A SUCCESS WITH AN EMPTY LIST, NOT A REFUSAL.
     *
     * This is where these two doors depart from `CategoryList()`, which answers
     * `error(['message' => 'Category Data not found.'])` for an empty catalogue — HTTP 200 with
     * `{status: 0}`. The client decides "was this refused" from `status`, so a merchant who has
     * created no brands yet would see an error screen instead of an empty picker.
     */
    public function test_a_merchant_with_no_brands_is_answered_with_an_empty_list_and_not_a_refusal(): void
    {
        [$merchant, $store] = $this->permittedTenant();

        foreach ([self::BRANDS, self::LABELS] as $path) {
            $response = $this->asUser($merchant)->getJson($path . '?store_id=' . $store->id);

            $this->assertSame(1, (int) $response->json('status'),
                $path . ' answered an empty set as a refusal');
            $this->assertSame([], $response->json('data'));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The verdict: an unpermissioned staff member of the owning store
    |--------------------------------------------------------------------------
    */

    public function test_a_staff_member_without_the_management_permission_is_refused_both_lists(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $this->brandIn($store, 'StaffBrand');
        $this->labelIn($store, 'StaffLabel');

        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);

        foreach (['Manage Product Brand', 'Manage Product Label'] as $name) {
            $this->assertFalse(
                User::withoutGlobalScopes()->find($staff->id)->isAbleTo($name),
                'the premise: this principal holds NOTHING, so the refusal is the permission limb'
            );
        }

        foreach ([self::BRANDS => 'StaffBrand', self::LABELS => 'StaffLabel'] as $path => $name) {
            $response = $this->asUser(User::findOrFail($staff->id))->getJson($path . '?store_id=' . $store->id);

            $this->assertSame(403, $response->getStatusCode(),
                $path . ' admitted a staff member granted nothing');
            $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
            $this->assertStringNotContainsString($name, (string) $response->getContent(),
                'the refusal still carried the rows');
        }
    }

    /**
     * THE PERMISSION IS THE ONE THE WEB INDEX ASKS, AND THE TWO NAMES ARE NOT INTERCHANGEABLE.
     *
     * A holder of `Manage Product Brand` alone reads the brand list and is refused the label list.
     * Without this case a single grant would satisfy both doors, and a gate naming one name for
     * both — or the wrong name — would pass.
     *
     * DRIVEN AS STAFF, AND THE FIRST DRAFT OF THIS CASE WAS VACUOUS BECAUSE IT WAS NOT.
     * `callerMayActInStore()`'s FIRST limb is `callerIsStoreOwner()`, so the store's own owner is
     * admitted to both doors whatever they hold and this case measured nothing: it read 200 on the
     * label list for a merchant granted only the brand name, which is the owner limb working as
     * designed. A permission name is only observable through a principal who is not the owner.
     */
    public function test_the_brand_permission_does_not_open_the_label_list(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);
        $this->grantPermission(User::findOrFail($staff->id), 'Manage Product Brand');
        $staff = User::findOrFail($staff->id);

        $this->assertFalse($staff->isAbleTo('Manage Product Label'),
            'the premise: this principal holds the brand name and NOT the label name');

        $this->brandIn($store, 'GatedBrand');
        $this->labelIn($store, 'GatedLabel');

        $brands = $this->asUser($staff)->getJson(self::BRANDS . '?store_id=' . $store->id);
        $labels = $this->asUser($staff)->getJson(self::LABELS . '?store_id=' . $store->id);

        /* THE CONTROL that makes the refusal about the NAME and not about the principal. */
        $this->assertSame(1, (int) $brands->json('status'),
            'a `Manage Product Brand` holder was refused the brand list: ' . (string) $brands->json('data.message'));
        $this->assertStringContainsString('GatedBrand', (string) $brands->getContent());

        $this->assertSame(403, $labels->getStatusCode(),
            'the brand permission opened the LABEL list, so one of the two gates names the wrong permission');
        $this->assertStringNotContainsString('GatedLabel', (string) $labels->getContent());
    }

    /*
    |--------------------------------------------------------------------------
    | Tenancy: another tenant's merchant, who really does hold the permission
    |--------------------------------------------------------------------------
    */

    public function test_another_tenants_merchant_is_refused_and_reads_nothing(): void
    {
        [, $storeA] = $this->permittedTenant();
        [$merchantB] = $this->permittedTenant();

        $this->brandIn($storeA, 'TenantABrand');

        /* THE PREMISE that makes this case about the STORE and not about the permission. */
        $this->assertTrue(
            User::withoutGlobalScopes()->find($merchantB->id)->isAbleTo('Manage Product Brand'),
            'merchant B does not hold the permission, so a refusal would prove nothing about tenancy'
        );

        $response = $this->asUser($merchantB)->getJson(self::BRANDS . '?store_id=' . $storeA->id);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertStringNotContainsString('TenantABrand', (string) $response->getContent(),
            'a merchant read another tenant\'s brands by naming their store id');

        /* THE REASON, not just the status: `storeAccessDenied()`'s own words. Both refusals on this
           door are 403, so the message is what separates "not your store" from "not your right" —
           and a handler whose store lookup simply found nothing would also answer 403. */
        $this->assertStringContainsString('access this store', (string) $response->json('data.message'));
    }

    /*
    |--------------------------------------------------------------------------
    | The two other principals `custom.auth` admits
    |--------------------------------------------------------------------------
    */

    public function test_a_shopper_token_passes_the_middleware_and_is_still_refused(): void
    {
        [, $store] = $this->permittedTenant();
        $this->brandIn($store, 'ShopperBrand');

        $customer = Customer::forceCreate([
            'first_name' => 'Taxonomy', 'last_name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
        ]);

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $customer->createToken('auth_token')->plainTextToken
        )->getJson(self::BRANDS . '?store_id=' . $store->id);

        $this->assertSame(403, $response->getStatusCode(),
            'a shopper\'s token read a merchant\'s brand list');
        $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertStringNotContainsString('ShopperBrand', (string) $response->getContent());
    }

    public function test_a_delivery_driver_token_passes_the_middleware_and_is_still_refused(): void
    {
        /* CLAUDE.md is explicit that *a customer-token probe cannot test the trap* on its own: a
           `DeliveryBoy` lands in the `deliveryboy` guard, and these handlers read `\Auth::user()`
           — the `web` guard — so the refusal has to come from there being no `User` at all. */
        [, $store] = $this->permittedTenant();
        $this->labelIn($store, 'DriverLabel');

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver',
            'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            /* `delivery_boys.created_by` is NOT NULL with no model default. */
            'created_by' => $store->created_by,
        ]);

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $driver->createToken('auth_token')->plainTextToken
        )->getJson(self::LABELS . '?store_id=' . $store->id);

        $this->assertSame(403, $response->getStatusCode(),
            'a driver\'s token read a merchant\'s label list');
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertStringNotContainsString('DriverLabel', (string) $response->getContent());
    }

    /**
     * THE PLATFORM OPERATOR IS ADMITTED — AND IS ANSWERED ABOUT THE STORE THEY NAMED.
     *
     * `isAbleTo()` alone REFUSES the operator (no super-admin bypass; operator status is a string on
     * `users.type`), which is why these gates go through `callerMayActInStore()`, whose
     * `MerchantPermissions` limb answers them the wildcard. F206 records that catalogue TAXONOMY is
     * outside the operator catalogue-write block, so reading it is their established capability.
     *
     * THE SECOND HALF IS THE ONE THAT DECIDED THE PREDICATE. `ownedStoreIds()` drops its
     * `created_by` predicate for a `super admin` and answers EVERY STORE ON THE PLATFORM, so a list
     * built on it would have handed the operator every tenant's brands mixed into one answer to a
     * question about one store. The predicate is the named store's own tenant instead, and this case
     * fails if that is reverted.
     */
    public function test_the_platform_operator_reads_the_named_stores_tenant_and_not_the_platform(): void
    {
        [, $storeA] = $this->permittedTenant();
        [, $storeB] = $this->permittedTenant();

        $mine = $this->brandIn($storeA, 'OperatorAskedForThis');
        $other = $this->brandIn($storeB, 'OperatorDidNotAskForThis');

        $mineLabel = $this->labelIn($storeA, 'OperatorAskedForThisLabel');
        $this->labelIn($storeB, 'OperatorDidNotAskForThisLabel');

        $operator = $this->makePlatformAdmin(['current_store' => $storeA->id]);

        $response = $this->asUser(User::findOrFail($operator->id))
            ->getJson(self::BRANDS . '?store_id=' . $storeA->id);

        $this->assertSame(1, (int) $response->json('status'),
            'the platform operator was refused a read: ' . (string) $response->json('data.message'));

        $ids = array_map('intval', array_column((array) $response->json('data'), 'id'));

        $this->assertSame([$mine->id], $ids,
            'the operator was answered with more than the tenant they named: '
            . json_encode($response->json('data')));
        $this->assertNotContains((int) $other->id, $ids);
        $this->assertStringNotContainsString('OperatorDidNotAskForThis', (string) $response->getContent());

        /* BOTH HANDLERS, because they share one `tenantStoreIdsOf()` predicate and a mutation of
           either call site alone would otherwise survive. */
        $labels = $this->asUser(User::findOrFail($operator->id))
            ->getJson(self::LABELS . '?store_id=' . $storeA->id);

        $this->assertSame(1, (int) $labels->json('status'));
        $this->assertSame(
            [$mineLabel->id],
            array_map('intval', array_column((array) $labels->json('data'), 'id')),
            'the operator was answered with more than the tenant they named on the LABEL door'
        );
        $this->assertStringNotContainsString('OperatorDidNotAskForThisLabel', (string) $labels->getContent());
    }

    /**
     * A MERCHANT'S SECOND STORE IS NOT A TENANCY BOUNDARY, AND THIS IS WHY THE PREDICATE IS A SET.
     *
     * `AddProductBrand()` stamps `store_id = getCurrentStore()` — the CALLER's `users.current_store`,
     * which is NOT required to equal the `store_id` the request names — so a merchant with two
     * stores legitimately holds brands stamped with either. A per-store predicate would have shown
     * such a merchant an EMPTY list of brands they own, which is the lockout shape
     * `ownedStoreIds()`'s docblock records this phase hitting twice.
     */
    public function test_a_merchants_other_store_brand_is_still_listed(): void
    {
        [$merchant, $first] = $this->permittedTenant();
        $second = $this->makeStore(User::findOrFail($merchant->id));

        $stampedOnTheOther = $this->brandIn($second, 'SecondStoreBrand');

        $response = $this->asUser($merchant)->getJson(self::BRANDS . '?store_id=' . $first->id);

        $this->assertSame(1, (int) $response->json('status'));
        $this->assertContains(
            (int) $stampedOnTheOther->id,
            array_map('intval', array_column((array) $response->json('data'), 'id')),
            'a brand of the merchant\'s own second store was hidden from them'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | `AddProduct`: the two ids, vouched against the tenant
    |--------------------------------------------------------------------------
    */

    public function test_the_create_door_stores_the_tenants_own_brand_and_label(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanCreateProducts();

        $brand = $this->brandIn($store, 'OwnBrand');
        $label = $this->labelIn($store, 'OwnLabel');

        $response = $this->createProduct($merchant, $store, $category, 'TaxonomyScarf', [
            'brand_id' => $brand->id,
            'label_id' => $label->id,
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'the create was refused: ' . (string) $response->json('data.message'));

        $row = DB::table('products')->where('name', 'TaxonomyScarf')->first();

        $this->assertNotNull($row, 'premise: no product was created, so nothing was measured');
        $this->assertSame((int) $brand->id, (int) $row->brand_id,
            'the brand the client sent was discarded, which is the defect this slice closes');
        $this->assertSame((int) $label->id, (int) $row->label_id);
    }

    /**
     * A FOREIGN TENANT'S BRAND IS REFUSED, AND NO PRODUCT IS CREATED.
     *
     * The web twin stores it: `ProductController::store()` validates `'brand_id' => 'nullable'` and
     * assigns `$request->brand_id` onto the row, so the storefront then renders another tenant's
     * brand name and logo on this product. That pre-existing reference is NOT reproduced here.
     */
    public function test_the_create_door_refuses_another_tenants_brand_and_writes_nothing(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanCreateProducts();
        [, $otherStore] = $this->permittedTenant();

        $foreign = $this->brandIn($otherStore, 'ForeignBrand');

        $response = $this->createProduct($merchant, $store, $category, 'ForeignBrandScarf', [
            'brand_id' => $foreign->id,
        ]);

        $this->assertSame(0, (int) $response->json('status'),
            'another tenant\'s brand id was accepted');
        $this->assertNotSame(401, $response->getStatusCode(), 'a 401 force-logs-out the shipped app');
        $this->assertSame(200, $response->getStatusCode(),
            '`error()` is HTTP 200 with `{status: 0}` on this surface, which is this API\'s convention');
        $this->assertStringContainsString('Brand not found', (string) $response->json('data.message'));

        $this->assertNull(DB::table('products')->where('name', 'ForeignBrandScarf')->first(),
            'a product was created by a request that was refused, so the brand was merely dropped');

        /* THE CONTROL: the same caller, the same route, their OWN brand — so the refusal above is
           about ownership and not about a door that refuses every brand. */
        $own = $this->brandIn($store, 'ControlBrand');

        $this->assertSame(1, (int) $this->createProduct($merchant, $store, $category, 'ControlScarf', [
            'brand_id' => $own->id,
        ])->json('status'));

        $this->assertSame(
            (int) $own->id,
            (int) DB::table('products')->where('name', 'ControlScarf')->value('brand_id')
        );
    }

    public function test_the_create_door_refuses_another_tenants_label_and_writes_nothing(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanCreateProducts();
        [, $otherStore] = $this->permittedTenant();

        $foreign = $this->labelIn($otherStore, 'ForeignLabel');

        $response = $this->createProduct($merchant, $store, $category, 'ForeignLabelScarf', [
            'label_id' => $foreign->id,
        ]);

        $this->assertSame(0, (int) $response->json('status'), 'another tenant\'s label id was accepted');
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertStringContainsString('Label not found', (string) $response->json('data.message'));
        $this->assertNull(DB::table('products')->where('name', 'ForeignLabelScarf')->first());
    }

    /**
     * THE PARSE IS STRICT, AND THE REFUSAL HAPPENS BEFORE ANYTHING IS STORED OR CHARGED.
     *
     * `is_numeric` accepts `'5.9'` and rejects `'5abc'`, while MySQL coerces `'5abc'` to row 5 in a
     * `WHERE id = ?` comparison — so a value a lax guard could not parse might still be an id by
     * the time the database sees it. The owned brand is created FIRST so a coercion would have
     * something to hit; a case with no such row passes whether the parse is strict or not.
     */
    public function test_a_brand_id_that_is_not_an_integer_is_refused_and_coerces_nothing(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanCreateProducts();
        $own = $this->brandIn($store, 'CoercionTarget');

        /*
         * `' '` IS NOT IN THIS LIST, AND THE MEASUREMENT IS WHY. Laravel's global `TrimStrings`
         * runs before any handler and `ConvertEmptyStringsToNull` after it, so a whitespace-only
         * field arrives as NULL — "no brand" — and the product is created with a null column. That
         * is correct, and it is asserted in the additive case below rather than expected to refuse
         * here; this case had it as hostile input and failed against correct behaviour.
         */
        $hostile = [$own->id . 'abc', '1.9', 0, -1, ['a'], 99999];

        foreach ($hostile as $index => $value) {
            $name = 'Hostile' . $index . 'Scarf';

            $response = $this->createProduct($merchant, $store, $category, $name, [
                'brand_id' => $value,
            ]);

            $this->assertSame(0, (int) $response->json('status'),
                'a brand_id of ' . var_export($value, true) . ' was accepted');
            $this->assertNotSame(401, $response->getStatusCode());
            $this->assertNull(DB::table('products')->where('name', $name)->first(),
                'a product was created from a brand_id of ' . var_export($value, true));
        }

        $this->assertSame(
            0,
            (int) DB::table('products')->where('brand_id', $own->id)->count(),
            'a non-integer brand_id was coerced onto a real row'
        );
    }

    /**
     * THE CHANGE IS ADDITIVE: A CLIENT THAT POSTS NEITHER KEY IS UNAFFECTED.
     *
     * Four spellings of "no brand" — the key absent entirely, the empty string
     * `ConvertEmptyStringsToNull` turns into null, a whitespace-only field `TrimStrings` reduces to
     * that same empty string, and the four characters Dart's `toString()` produces for a null
     * `int?` on a multipart field. All four must create the product with a null column, because a
     * refusal here would be a NEW refusal for every existing caller.
     */
    public function test_a_client_that_posts_no_brand_still_creates_the_product(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanCreateProducts();

        $cases = [
            'AbsentKeyScarf' => [],
            'EmptyStringScarf' => ['brand_id' => '', 'label_id' => ''],
            'WhitespaceScarf' => ['brand_id' => ' ', 'label_id' => ' '],
            'LiteralNullScarf' => ['brand_id' => 'null', 'label_id' => 'null'],
        ];

        foreach ($cases as $name => $extra) {
            $response = $this->createProduct($merchant, $store, $category, $name, $extra);

            $this->assertSame(1, (int) $response->json('status'),
                $name . ' was refused, which is a new refusal for an existing client: '
                . (string) $response->json('data.message'));

            $row = DB::table('products')->where('name', $name)->first();

            $this->assertNotNull($row, $name . ' was not created');
            $this->assertNull($row->brand_id, $name . ' stored something for a brand nobody sent');
            $this->assertNull($row->label_id);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} a merchant holding both management names, and their store */
    private function permittedTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* Laratrust, not spatie: `permissions_as_gates` is false, so a Gate grant is invisible to
           `isAbleTo()` and `grantPermission()` makes the real row, role and assignment. */
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Product Brand');
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Product Label');

        return [User::findOrFail($merchant->id), $store];
    }

    /** @return array{0: User, 1: Store, 2: int} a merchant who can really reach `AddProduct` */
    private function tenantThatCanCreateProducts(): array
    {
        [$merchant, $store] = $this->permittedTenant();
        $this->grantPermission(User::findOrFail($merchant->id), 'Create Product');

        $merchant = User::findOrFail($merchant->id);

        /*
         * A PLAN, or the create path answers HTTP 500 for EVERY principal with `Attempt to read
         * property "max_products" on null` — the trap `ProductShippingClassOwnershipTest` records:
         * the endpoint fails for everyone, so a "nothing was written" assertion holds either way.
         * The premise assertions in the cases above are what would report it.
         */
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'lane-n-plan-' . $this->uniqueFixtureRef(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->save();

        return [User::findOrFail($merchant->id), $store, $this->makeCategory($store->id)];
    }

    private function createProduct(User $merchant, Store $store, int $category, string $name, array $extra)
    {
        /* `cover_image` is `required|image`, so this posts multipart rather than JSON — which is
           also what the shipped client does: `ProductRepository.addProduct()` takes
           `Map<String, String> fields` and sends a multipart request. */
        Storage::fake('public');

        return $this->asUser($merchant)->post(self::ADD_PRODUCT, array_merge([
            'store_id' => $store->id,
            'name' => $name,
            'category_id' => $category,
            'description' => 'a description',
            'price' => 10,
            'product_stock' => 7,
            'trending' => 0,
            'variant_product' => 0,
            'status' => 1,
            'cover_image' => UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [UploadedFile::fake()->image('one.jpg')],
        ], $extra));
    }

    private function makeCategory($storeId): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => 'Cat ' . $this->uniqueFixtureRef(),
            'slug' => 'cat-' . $this->uniqueFixtureRef(),
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function brandIn(Store $store, string $name): ProductBrand
    {
        return ProductBrand::forceCreate([
            'name' => $name,
            'slug' => strtolower($name) . '-' . $this->uniqueFixtureRef(),
            'logo' => 'uploads/' . $store->id . '/' . strtolower($name) . '.png',
            'status' => 1,
            'is_popular' => 0,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function labelIn(Store $store, string $name): ProductLabel
    {
        return ProductLabel::forceCreate([
            'name' => $name,
            'slug' => strtolower($name) . '-' . $this->uniqueFixtureRef(),
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function asUser(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $user->createToken('auth_token')->plainTextToken
        );
    }
}
