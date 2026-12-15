<?php

namespace Tests\Contract;

use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * LANE N ITEM 3 — THE BRAND AND LABEL CONTRACT THE ADMIN APP CAN NOW BUILD A PRODUCT FORM FROM.
 * =================================================================================================
 *
 * Three additions, all of them new surface rather than a change to an existing one:
 *
 *     GET  api/admin/productbrandlist   NEW ROUTE  — `data` is a list of brand rows
 *     GET  api/admin/productlabellist   NEW ROUTE  — `data` is a list of label rows
 *     POST api/admin/addproduct         `brand_id` and `label_id` are now READ and STORED
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A CONTRACT TEST AND NOT A SOURCE CENSUS
 * -------------------------------------------------------------------------------------------------
 *
 * Every assertion below goes through a real authenticated request and reads the decoded JSON. A
 * grep for `brand_id` in the controller is satisfied by the docblock that explains the change —
 * the census-reads-prose trap CLAUDE.md records eight instances of — and says nothing about
 * whether the value survives the writer, the model's casts and serialisation. The round trip here
 * is the contract: a brand posted to `addproduct` has to come back from `productlist`, because that
 * is the response the shipped client's `ProductModel.fromJson()` parses `brand_id` out of.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE SHIPPED CLIENT ALREADY DOES, MEASURED IN ITS OWN SOURCE
 * -------------------------------------------------------------------------------------------------
 *
 * `lib/core/model/product_model.dart` already declares `brandId`/`labelId`, already reads
 * `json['brand_id'] as int?` and `json['label_id'] as int?`, and already writes both back in
 * `toJson()`. So the client has been sending a brand the server discarded, and parsing a key the
 * server never populated from the app's own writes. Nothing in the client needs to change for this
 * to start working, which is why the keys are named exactly as it spells them.
 *
 * `ProductRepository.addProduct()` takes `Map<String, String> fields` and sends a MULTIPART
 * request, so on that door an id can only arrive as a string — which is why the ids below are
 * posted as the client would send them and not as JSON integers.
 */
class ProductTaxonomyContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const BRANDS = '/api/admin/productbrandlist';

    private const LABELS = '/api/admin/productlabellist';

    #[Test]
    public function the_brand_list_serves_one_row_per_brand_with_the_keys_a_picker_needs(): void
    {
        [$merchant, $store] = $this->tenant();

        $first = $this->brandIn($store, 'Zed Brand');
        $second = $this->brandIn($store, 'Alpha Brand');

        $response = $this->asUser($merchant)->getJson(self::BRANDS . '?store_id=' . $store->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'),
            'refused: ' . (string) $response->json('data.message'));

        $rows = (array) $response->json('data');

        $this->assertCount(2, $rows);

        /* ORDERED BY NAME, not by id: a picker is read by a person, and the insertion order of two
           brands is not an order a merchant can predict. */
        $this->assertSame(['Alpha Brand', 'Zed Brand'], array_column($rows, 'name'));
        $this->assertSame([$second->id, $first->id], array_map('intval', array_column($rows, 'id')));

        foreach ($rows as $row) {
            $this->assertSame(['id', 'name', 'slug', 'logo', 'status', 'is_popular'], array_keys($row),
                'the brand row changed shape, which a client that reads these keys would feel');
        }

        /* `created_by` is a `users` row id and `store_id` answers a question the caller already
           asked, so neither is served. */
        $this->assertArrayNotHasKey('created_by', $rows[0]);
        $this->assertArrayNotHasKey('store_id', $rows[0]);
    }

    #[Test]
    public function the_label_list_serves_the_three_keys_that_table_really_has(): void
    {
        [$merchant, $store] = $this->tenant();
        $label = $this->labelIn($store, 'Clearance');

        $rows = (array) $this->asUser($merchant)
            ->getJson(self::LABELS . '?store_id=' . $store->id)
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame(['id', 'name', 'slug', 'status'], array_keys($rows[0]));
        $this->assertSame((int) $label->id, (int) $rows[0]['id']);
        $this->assertSame('Clearance', $rows[0]['name']);

        /* MEASURED AGAINST THE TABLE rather than inferred from the brand model: these two columns
           exist on `product_brands` and not on `product_labels`, so a copy-paste of the brand row
           would have been a 500 on a missing column. */
        $this->assertFalse(\Schema::hasColumn('product_labels', 'logo'));
        $this->assertFalse(\Schema::hasColumn('product_labels', 'is_popular'));
    }

    /**
     * A DISABLED BRAND IS STILL LISTED, AND THAT IS A DELIBERATE DIFFERENCE FROM THE WEB PICKER.
     *
     * `ProductController::create()` filters the product form's dropdown to `status = 1`. This door
     * is the API's brand MANAGEMENT list as well as its picker — `product-brand-status` exists to
     * toggle that column — so a client that could not see a disabled brand could not re-enable it.
     * `status` is on every row, so a client building a picker can filter it the way the web does.
     */
    #[Test]
    public function a_disabled_brand_is_listed_with_its_status_rather_than_hidden(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->brandIn($store, 'Live Brand');
        $off = $this->brandIn($store, 'Disabled Brand', ['status' => 0]);

        $rows = (array) $this->asUser($merchant)
            ->getJson(self::BRANDS . '?store_id=' . $store->id)
            ->json('data');

        $byId = collect($rows)->keyBy('id');

        $this->assertTrue($byId->has($off->id),
            'a disabled brand was hidden, so a client cannot re-enable it');
        $this->assertSame(0, (int) $byId[$off->id]['status']);
        $this->assertSame(1, (int) collect($rows)->firstWhere('name', 'Live Brand')['status']);
    }

    /**
     * THE ROUND TRIP, WHICH IS THE WHOLE CONTRACT.
     *
     * The ids are posted as STRINGS because the shipped client's multipart body cannot carry
     * anything else, and they come back from `productlist` as the integers
     * `ProductModel.fromJson()` reads with `as int?` — a string there would be a client-side cast
     * error, not a wrong value.
     */
    #[Test]
    public function a_brand_and_label_posted_to_the_create_door_come_back_from_the_product_list(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanCreateProducts();

        $brand = $this->brandIn($store, 'RoundTrip Brand');
        $label = $this->labelIn($store, 'RoundTrip Label');

        Storage::fake('public');

        $created = $this->asUser($merchant)->post('/api/admin/addproduct', [
            'store_id' => $store->id,
            'name' => 'RoundTripScarf',
            'category_id' => $category,
            'description' => 'a description',
            'price' => 10,
            'product_stock' => 7,
            'trending' => 0,
            'variant_product' => 0,
            'status' => 1,
            'brand_id' => (string) $brand->id,
            'label_id' => (string) $label->id,
            'cover_image' => UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [UploadedFile::fake()->image('one.jpg')],
        ]);

        $this->assertSame(1, (int) $created->json('status'),
            'the create was refused: ' . (string) $created->json('data.message'));

        /* `ProductList` reads `cost_price`, so it asks `Manage Products` through a helper with NO
           owner limb — the grant is part of the fixture rather than implied by ownership. */
        $listed = $this->asUser($merchant)->getJson('/api/admin/productlist?store_id=' . $store->id);

        $row = collect((array) $listed->json('data.data'))->firstWhere('name', 'RoundTripScarf');

        $this->assertNotNull($row, 'the product the create door reported is not in the list: '
            . substr((string) $listed->getContent(), 0, 300));

        $this->assertArrayHasKey('brand_id', $row,
            'the key the shipped client parses is absent from the response it parses');
        $this->assertArrayHasKey('label_id', $row);

        $this->assertSame((int) $brand->id, $row['brand_id'],
            'the brand did not survive the round trip as an integer');
        $this->assertSame((int) $label->id, $row['label_id']);
    }

    /**
     * THE ADDITIVE HALF: AN OLD CLIENT THAT POSTS NEITHER KEY IS UNCHANGED.
     *
     * Every client shipped before this slice posts neither id, so the product must still be created
     * and the two columns must still be null. A refusal — or a default brand — would be a
     * regression for every installed copy of the app.
     */
    #[Test]
    public function a_create_with_no_brand_or_label_is_unchanged(): void
    {
        [$merchant, $store, $category] = $this->tenantThatCanCreateProducts();

        Storage::fake('public');

        $response = $this->asUser($merchant)->post('/api/admin/addproduct', [
            'store_id' => $store->id,
            'name' => 'OldClientScarf',
            'category_id' => $category,
            'description' => 'a description',
            'price' => 10,
            'product_stock' => 7,
            'trending' => 0,
            'variant_product' => 0,
            'status' => 1,
            'cover_image' => UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [UploadedFile::fake()->image('one.jpg')],
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'a create with no taxonomy keys was refused: ' . (string) $response->json('data.message'));
        $this->assertSame(
            ['status', 'message', 'data'],
            array_values(array_diff(array_keys((array) $response->json()), ['max_price'])),
            'the create response changed shape for a client that sent nothing new'
        );

        $row = DB::table('products')->where('name', 'OldClientScarf')->first();

        $this->assertNotNull($row);
        $this->assertNull($row->brand_id);
        $this->assertNull($row->label_id);
    }

    /**
     * NO NEW PATH ANSWERS 401 TO AN AUTHENTICATED PRINCIPAL.
     *
     * The shipped app force-clears its session on any 401 (`network.dart`'s `case 401:`), so a 401
     * on a path it calls signs the merchant out of the whole app. Every principal `custom.auth`
     * admits is driven here, including the two that pass the middleware with no `User` on the `web`
     * guard at all.
     */
    #[Test]
    public function no_new_path_answers_401_to_an_authenticated_principal(): void
    {
        [$merchant, $store] = $this->tenant();
        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);

        $customer = \App\Models\Customer::forceCreate([
            'first_name' => 'Contract', 'last_name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
        ]);

        $driver = \App\Models\DeliveryBoy::forceCreate([
            'name' => 'Driver',
            'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $tokens = [
            'merchant' => $merchant->createToken('contract')->plainTextToken,
            'staff' => User::findOrFail($staff->id)->createToken('contract')->plainTextToken,
            'shopper' => $customer->createToken('contract')->plainTextToken,
            'driver' => $driver->createToken('contract')->plainTextToken,
        ];

        foreach ([self::BRANDS, self::LABELS] as $path) {
            foreach ($tokens as $who => $token) {
                $status = $this->withHeader('Authorization', 'Bearer ' . $token)
                    ->getJson($path . '?store_id=' . $store->id)
                    ->getStatusCode();

                $this->assertNotSame(401, $status,
                    $path . ' answered 401 to a ' . $who . ' token, which force-logs-out the shipped app');
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Product Brand');
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Product Label');

        return [User::findOrFail($merchant->id), $store];
    }

    /** @return array{0: User, 1: Store, 2: int} */
    private function tenantThatCanCreateProducts(): array
    {
        [$merchant, $store] = $this->tenant();

        foreach (['Create Product', 'Manage Products'] as $name) {
            $this->grantPermission(User::findOrFail($merchant->id), $name);
        }

        $merchant = User::findOrFail($merchant->id);

        /* A PLAN, or `AddProduct` answers HTTP 500 for every principal on
           `Attempt to read property "max_products" on null`. */
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'lane-n-contract-plan-' . $this->uniqueFixtureRef(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->save();

        $category = (int) DB::table('categories')->insertGetId([
            'name' => 'Cat ' . $this->uniqueFixtureRef(),
            'slug' => 'cat-' . $this->uniqueFixtureRef(),
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [User::findOrFail($merchant->id), $store, $category];
    }

    private function brandIn(Store $store, string $name, array $extra = []): ProductBrand
    {
        return ProductBrand::forceCreate(array_merge([
            'name' => $name,
            'slug' => str_replace(' ', '-', strtolower($name)) . '-' . $this->uniqueFixtureRef(),
            'logo' => 'uploads/' . $store->id . '/brand.png',
            'status' => 1,
            'is_popular' => 0,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ], $extra));
    }

    private function labelIn(Store $store, string $name, array $extra = []): ProductLabel
    {
        return ProductLabel::forceCreate(array_merge([
            'name' => $name,
            'slug' => str_replace(' ', '-', strtolower($name)) . '-' . $this->uniqueFixtureRef(),
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ], $extra));
    }

    private function asUser(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $user->createToken('contract')->plainTextToken
        );
    }
}
