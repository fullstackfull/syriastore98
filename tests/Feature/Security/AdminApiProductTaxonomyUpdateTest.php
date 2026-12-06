<?php

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * LANE N LEAD 2 — `Api\DashboardController::UpdateProduct()` LEARNS `brand_id` AND `label_id`,
 * WITHOUT BLANKING THE BRAND OF EVERY PRODUCT EVERY SHIPPED CLIENT SAVES.
 * =================================================================================================
 *
 * MEASURED BEFORE THE CHANGE: `AddProduct()` was taught the two keys earlier in this lane, so the
 * admin app could give a product a brand at creation and then had NO way to change or remove it —
 * this handler neither validated nor wrote either column.
 *
 * -------------------------------------------------------------------------------------------------
 * THE OMISSION CASE IS THE POINT OF THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 * Every other column on this handler is written unconditionally from the request
 * (`$product->name = $request->name`, the four money columns, `product_stock`). Adding these two
 * keys in that shape would have **blanked the brand of every product saved by every shipped
 * client**, because no shipped build posts either key: a merchant editing a price in the app would
 * silently have lost the brand, and the response would still have said
 * *"Product Updated Successfully!"*.
 *
 * So the first case asserts the omission in terms — a client that sends no `brand_id` leaves the
 * stored one EXACTLY as it was — and it carries a premise assertion that the save really happened
 * (a changed `name`), because "the brand did not move" is also what a refused or a crashed request
 * produces. `BackorderPolicy::forUpdate()` and `ShippingClassOwnership::keepOwned()` on this same
 * handler are the same hazard answered the same way.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE CROSS-TENANT QUESTION, BECAUSE NOTHING DOWNSTREAM FILTERS
 * -------------------------------------------------------------------------------------------------
 *
 * Neither `ProductBrand` nor `ProductLabel` is in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and adds no predicate for ANY principal, and neither
 * column carries a foreign key. A posted id is therefore vouched here or nowhere.
 *
 * THE CONTROL IS THE STORED COLUMN, read through `DB::table('products')`: `ApiResponser::error()`
 * answers HTTP **200** with `{status: 0}`, so a status code cannot tell admission from refusal on
 * this door, and `Product` is `Cachable`, so the question "what is in the table" must be asked of
 * the table. Every refusal case also asserts `assertNotSame(401, …)`: the shipped app force-clears
 * its session on any 401, so a refusal that answered 401 would sign a merchant out mid-edit.
 */
class AdminApiProductTaxonomyUpdateTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const UPDATE = '/api/admin/updateproduct';

    public function test_the_update_route_is_the_handler_this_file_drives(): void
    {
        /*
         * READ FROM THE BOOTED ROUTER, not from the route file as text: a later declaration of the
         * same method+URI replaces the earlier one, so the file and the dispatcher's table can
         * disagree about both the handler and the middleware. Without this, a 404 would satisfy
         * every "nothing was written" assertion below.
         */
        $route = collect(RouteFacade::getRoutes()->getRoutes())
            ->first(fn ($candidate) => $candidate->uri() === 'api/admin/updateproduct'
                && in_array('POST', $candidate->methods(), true));

        $this->assertNotNull($route);
        $this->assertSame(
            \App\Http\Controllers\Api\DashboardController::class . '@UpdateProduct',
            $route->getActionName()
        );
        $this->assertContains('custom.auth', $route->gatherMiddleware());
    }

    /*
    |--------------------------------------------------------------------------
    | THE OMISSION CASE — the whole point of the slice
    |--------------------------------------------------------------------------
    */

    public function test_a_client_that_posts_no_brand_key_leaves_the_stored_brand_exactly_as_it_was(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanEditProducts();
        $brand = $this->brandIn($store, 'KeptBrand');
        $label = $this->labelIn($store, 'KeptLabel');
        $product = $this->productIn($store, $category, 'Before', [
            'brand_id' => $brand->id,
            'label_id' => $label->id,
        ]);

        /* NO `brand_id` AND NO `label_id` — exactly what every shipped build sends. */
        $response = $this->asUser($merchant)->postJson(self::UPDATE, $this->payload($store, $category, $product, [
            'name' => 'After',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->json('status'),
            'the save itself was refused, so the brand assertion below would hold for the wrong '
            . 'reason: ' . (string) $response->json('data.message'));

        $row = DB::table('products')->where('id', $product->id)->first();

        /* THE PREMISE: the write really happened. Without this, "the brand did not move" is also
           what a refusal and a 500 produce. */
        $this->assertSame('After', $row->name, 'the handler did not write at all');

        $this->assertSame((int) $brand->id, (int) $row->brand_id,
            'a client that posts no brand_id had its stored brand blanked — the regression this '
            . 'slice exists to prevent');
        $this->assertSame((int) $label->id, (int) $row->label_id,
            'a client that posts no label_id had its stored label blanked');
    }

    /*
    |--------------------------------------------------------------------------
    | What the app can now do that it could not
    |--------------------------------------------------------------------------
    */

    public function test_a_merchant_may_change_the_brand_and_the_label_of_their_own_product(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanEditProducts();
        $first = $this->brandIn($store, 'FirstBrand');
        $second = $this->brandIn($store, 'SecondBrand');
        $label = $this->labelIn($store, 'NewLabel');
        $product = $this->productIn($store, $category, 'Shoe', ['brand_id' => $first->id]);

        $response = $this->asUser($merchant)->postJson(self::UPDATE, $this->payload($store, $category, $product, [
            'brand_id' => $second->id,
            'label_id' => $label->id,
        ]));

        $this->assertSame(1, $response->json('status'), (string) $response->json('data.message'));

        $row = DB::table('products')->where('id', $product->id)->first();
        $this->assertSame((int) $second->id, (int) $row->brand_id);
        $this->assertSame((int) $label->id, (int) $row->label_id);
    }

    public function test_an_explicitly_empty_brand_key_removes_the_brand(): void
    {
        /*
         * PRESENT-AND-EMPTY IS A REAL USER ACTION and must not read as "absent". The two cases are
         * the SAME VALUE by the time a handler sees them — `TrimStrings` then
         * `ConvertEmptyStringsToNull` turn `''` into `null` before any controller runs — which is
         * why the rule is keyed on `Request::has()` and not on the value.
         *
         * `'null'` is the second spelling and is here because the shipped client posts a multipart
         * body of `Map<String, String>`: a null Dart `int?` interpolated into a string arrives as
         * those four characters, and reading it as the id 0 or refusing the product would both be
         * wrong answers to "no brand".
         */
        foreach (['' => 'empty string', 'null' => "Dart's four characters"] as $posted => $why) {
            [$merchant, $store, $category] = $this->tenantThatCanEditProducts();
            $brand = $this->brandIn($store, 'Doomed');
            $product = $this->productIn($store, $category, 'Shoe', ['brand_id' => $brand->id]);

            $response = $this->asUser($merchant)->postJson(self::UPDATE, $this->payload($store, $category, $product, [
                'brand_id' => $posted,
            ]));

            $this->assertSame(1, $response->json('status'), $why . ': ' . (string) $response->json('data.message'));

            $row = DB::table('products')->where('id', $product->id)->first();
            $this->assertNull($row->brand_id, $why . ' did not clear the brand');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The cross-tenant refusals
    |--------------------------------------------------------------------------
    */

    public function test_another_tenants_brand_is_refused_and_the_product_is_not_touched(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanEditProducts();
        $own = $this->brandIn($store, 'OwnBrand');
        $product = $this->productIn($store, $category, 'Before', ['brand_id' => $own->id]);

        [, $otherStore] = $this->makeTenant();
        $foreign = $this->brandIn($otherStore, 'ForeignBrand');

        /* THE PREMISE: the foreign brand really exists, so the refusal is about ownership and not
           about a missing row — the two must be indistinguishable in the RESPONSE, but not in the
           test's own reasoning. */
        $this->assertNotNull(ProductBrand::withoutGlobalScopes()->find($foreign->id));

        $response = $this->asUser($merchant)->postJson(self::UPDATE, $this->payload($store, $category, $product, [
            'name' => 'After',
            'brand_id' => $foreign->id,
        ]));

        $this->assertNotSame(401, $response->getStatusCode(),
            'a 401 here force-clears the shipped app session mid-edit');
        $this->assertSame(0, $response->json('status'));

        $row = DB::table('products')->where('id', $product->id)->first();

        $this->assertSame((int) $own->id, (int) $row->brand_id, 'a foreign brand was stored');
        $this->assertSame($product->name, $row->name,
            'the refusal happened AFTER the handler had already written — it must refuse before '
            . 'anything is saved');
    }

    public function test_another_tenants_label_is_refused_and_the_product_is_not_touched(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanEditProducts();
        $own = $this->labelIn($store, 'OwnLabel');
        $product = $this->productIn($store, $category, 'Before', ['label_id' => $own->id]);

        [, $otherStore] = $this->makeTenant();
        $foreign = $this->labelIn($otherStore, 'ForeignLabel');
        $this->assertNotNull(ProductLabel::withoutGlobalScopes()->find($foreign->id));

        $response = $this->asUser($merchant)->postJson(self::UPDATE, $this->payload($store, $category, $product, [
            'name' => 'After',
            'label_id' => $foreign->id,
        ]));

        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertSame(0, $response->json('status'));

        $row = DB::table('products')->where('id', $product->id)->first();
        $this->assertSame((int) $own->id, (int) $row->label_id);
        $this->assertSame($product->name, $row->name);
    }

    public function test_a_brand_of_the_merchants_other_store_is_accepted(): void
    {
        /*
         * NOT A TENANCY VIOLATION, and this case is why the guard takes a tenant's id SET rather
         * than one store id: `AddProductBrand()` stamps `store_id = getCurrentStore()`, the
         * CALLER's own current store, which is not required to equal the `store_id` the request
         * names. A merchant with two stores legitimately holds brands stamped with either.
         */
        [$merchant, $store, $category] = $this->tenantThatCanEditProducts();
        $secondStore = $this->makeStore($merchant);
        $brand = $this->brandIn($secondStore, 'OtherStoreBrand');
        $product = $this->productIn($store, $category, 'Shoe', []);

        $response = $this->asUser($merchant)->postJson(self::UPDATE, $this->payload($store, $category, $product, [
            'brand_id' => $brand->id,
        ]));

        $this->assertSame(1, $response->json('status'), (string) $response->json('data.message'));

        $row = DB::table('products')->where('id', $product->id)->first();
        $this->assertSame((int) $brand->id, (int) $row->brand_id);
    }

    public function test_hostile_brand_values_are_refused_without_moving_the_stored_brand(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanEditProducts();
        $own = $this->brandIn($store, 'OwnBrand');

        foreach ([
            '5abc',                 // MySQL coerces this to row 5 in `WHERE id = ?`
            '0',
            '-1',
            '1 OR 1=1',
            '1.5',
            ['1'],
        ] as $index => $posted) {
            $product = $this->productIn($store, $category, 'Shoe' . $index, ['brand_id' => $own->id]);

            $response = $this->asUser($merchant)->postJson(self::UPDATE, $this->payload($store, $category, $product, [
                'brand_id' => $posted,
            ]));

            $this->assertNotSame(401, $response->getStatusCode());
            $this->assertSame(0, $response->json('status'),
                json_encode($posted) . ' was admitted');

            $row = DB::table('products')->where('id', $product->id)->first();
            $this->assertSame((int) $own->id, (int) $row->brand_id,
                json_encode($posted) . ' moved the stored brand');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store, 2: int} */
    private function tenantThatCanEditProducts(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* Laratrust, not spatie: `permissions_as_gates` is false, so a Gate grant is invisible to
           `isAbleTo()`. `Edit Products` is the PLURAL seeded name the handler checks. */
        $this->grantPermission(User::findOrFail($merchant->id), 'Edit Products');

        return [User::findOrFail($merchant->id), $store, $this->makeCategory($store->id)];
    }

    private function payload(Store $store, int $category, Product $product, array $extra): array
    {
        return array_merge([
            'store_id' => $store->id,
            'product_id' => $product->id,
            'name' => $product->name,
            'category_id' => $category,
            'description' => 'a description',
            'price' => 10,
            'product_stock' => 7,
            'trending' => 0,
            'variant_product' => 0,
            'status' => 1,
        ], $extra);
    }

    private function productIn(Store $store, int $category, string $name, array $extra): Product
    {
        return Product::forceCreate(array_merge([
            'name' => $name . '-' . $this->uniqueFixtureRef(),
            'slug' => strtolower($name) . '-' . $this->uniqueFixtureRef(),
            'category_id' => $category,
            'price' => 10,
            'product_stock' => 7,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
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
