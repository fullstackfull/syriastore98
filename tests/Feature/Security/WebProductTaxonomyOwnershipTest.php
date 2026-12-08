<?php

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * LANE N LEAD 1 — THE WEB PRODUCT WRITERS STORED ANOTHER TENANT'S BRAND AND LABEL.
 * =================================================================================================
 *
 * MEASURED BEFORE THE FIX, and this is a LIVE cross-tenant reference rather than a theoretical one:
 * `ProductController::store()` and `::update()` validated `brand_id` and `label_id` as `'nullable'`
 * and then assigned them straight from the request, so a merchant who posted another tenant's brand
 * id had it stored — and the STOREFRONT then renders that tenant's brand name and LOGO on this
 * merchant's product.
 *
 * NOTHING DOWNSTREAM FILTERED IT, and `getGlobalScopes()` would have said otherwise. Neither
 * `ProductBrand` nor `ProductLabel` is in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and adds no predicate for ANY principal; both columns
 * carry no foreign key either (`2024_03_21_071117`, `2024_03_26_102706`), so the database refused
 * nothing. `test_neither_taxonomy_model_filters` measures that premise against the booted container
 * instead of trusting this paragraph.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SECOND DEFECT, WHICH THE OWNERSHIP FIX WOULD HAVE PRESERVED
 * -------------------------------------------------------------------------------------------------
 *
 * `update()`'s two writes were guarded by `if ($request->brand_id)`. `product/edit.blade.php`
 * renders the brand select inside `Form::model($product, ...)`, so this form ALWAYS posts
 * `brand_id` — the stored value when one is set, and the empty option's `''` when the merchant
 * picks *Select Brand* to take the brand OFF. Global middleware (`TrimStrings`, then
 * `ConvertEmptyStringsToNull`) turns that `''` into `null`, the truth test is false, the write is
 * skipped — and the merchant was told the product saved while the brand was still on it. So the old
 * guard refused the one thing a merchant would come to that control to do.
 *
 * `test_choosing_the_empty_option_really_removes_the_brand` is that case, and
 * `test_a_save_that_does_not_carry_the_field_keeps_the_stored_brand` is the other half of the rule —
 * the hazard the admin API's `UpdateProduct()` meets head-on, where no shipped client posts either
 * key.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REFUSAL SHAPE IS THE EDITOR'S, NOT `{status: 0}` AND NOT A REDIRECT
 * -------------------------------------------------------------------------------------------------
 *
 * Both forms post by AJAX and the `success` handler reads `data.flag` and `data.msg`; a
 * `redirect()->back()` hands jQuery the page's HTML and raises a BLANK toast (F70's measurement).
 * `errors` is the key that OPENS the collapsed `<x-ss.advanced-fields>` section both selects live
 * in, so a refusal without it tells the merchant the brand is wrong and never shows them the
 * control. Both sentences are asserted to exist in BOTH language files, because a refusal a
 * merchant cannot read is not a refusal.
 */
class WebProductTaxonomyOwnershipTest extends SecurityTestCase
{
    use RefreshDatabase;

    /*
    |--------------------------------------------------------------------------
    | Premises
    |--------------------------------------------------------------------------
    */

    public function test_neither_taxonomy_model_filters(): void
    {
        foreach ([ProductBrand::class, ProductLabel::class] as $model) {
            $this->assertNotContains($model, config('tenancy.scoped_models'),
                $model . ' has joined scoped_models. If that is deliberate, re-measure this file '
                . 'before trusting it — null_tenant => "open" still means no predicate when no '
                . 'tenant resolves.');

            $this->assertStringNotContainsString('store_id', $model::query()->toSql(),
                $model . '::query() now carries a store_id predicate. getGlobalScopes() answers '
                . '[StoreScope] either way, which is why this asserts the compiled SQL.');
        }
    }

    public function test_both_refusal_sentences_are_declared_in_both_languages(): void
    {
        $en = json_decode((string) file_get_contents(resource_path('lang/en.json')), true);
        $ar = json_decode((string) file_get_contents(resource_path('lang/ar.json')), true);

        foreach (['Brand not found.', 'Label not found.'] as $sentence) {
            $this->assertArrayHasKey($sentence, $en, $sentence . ' is not declared in en.json');
            $this->assertArrayHasKey($sentence, $ar, $sentence . ' is not declared in ar.json, so '
                . 'an Arabic merchant is refused in English');
            $this->assertNotSame($sentence, $ar[$sentence],
                $sentence . ' is declared in ar.json but not translated');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | store() — the create writer
    |--------------------------------------------------------------------------
    */

    public function test_a_create_cannot_store_another_tenants_brand(): void
    {
        $f = $this->tenant();
        [, $otherStore] = $this->makeTenant();
        $foreign = $this->brandIn($otherStore, 'ForeignBrand');

        /* The premise: the hostile row really exists and really belongs to somebody else. */
        $this->assertNotSame((int) $f['store']->id, (int) $foreign->store_id);

        $before = DB::table('users')->where('id', $f['merchant']->id)->value('storage_limit');

        $response = $this->actingAs($f['merchant'])
            ->post(route('product.store'), $this->createPayload($f, ['brand_id' => $foreign->id]));

        $this->assertNotSame(404, $response->status(), 'the route is gone, so every assertion '
            . 'below would be satisfied by a 404');

        $this->assertSame('error', $response->json('flag'), 'body: '
            . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(__('Brand not found.'), $response->json('msg'));
        $this->assertNotEmpty($response->json('errors.brand_id'),
            'without the F70 `errors` key the editor cannot open the collapsed section the brand '
            . 'select lives in, so the merchant is told the brand is wrong and never sees it');

        $this->assertNull(DB::table('products')->where('name', $f['newName'])->first(),
            'A PRODUCT WAS CREATED HOLDING ANOTHER TENANT\'S BRAND.');

        $this->assertSame($before, DB::table('users')->where('id', $f['merchant']->id)->value('storage_limit'),
            'the refusal landed BELOW Utility::updateStorageLimit(), so the merchant was charged '
            . 'quota for a file no product ever kept');
    }

    public function test_a_create_cannot_store_another_tenants_label(): void
    {
        $f = $this->tenant();
        [, $otherStore] = $this->makeTenant();
        $foreign = $this->labelIn($otherStore, 'ForeignLabel');

        $response = $this->actingAs($f['merchant'])
            ->post(route('product.store'), $this->createPayload($f, ['label_id' => $foreign->id]));

        $this->assertSame('error', $response->json('flag'));
        $this->assertSame(__('Label not found.'), $response->json('msg'));
        $this->assertNotEmpty($response->json('errors.label_id'));
        $this->assertNull(DB::table('products')->where('name', $f['newName'])->first());
    }

    public function test_a_create_stores_the_merchants_own_brand_and_label(): void
    {
        /* THE POSITIVE CONTROL. Without it every refusal above is also satisfied by a create path
           that refuses everyone — which is what a missing plan or a missing image field does. */
        $f = $this->tenant();
        $brand = $this->brandIn($f['store'], 'OwnBrand');
        $label = $this->labelIn($f['store'], 'OwnLabel');

        $response = $this->actingAs($f['merchant'])->post(route('product.store'), $this->createPayload($f, [
            'brand_id' => $brand->id,
            'label_id' => $label->id,
        ]));

        $created = DB::table('products')->where('name', $f['newName'])->first();

        $this->assertNotNull($created, 'premise: no product was created, so nothing was measured. '
            . 'Body: ' . substr((string) $response->getContent(), 0, 300));
        $this->assertSame((int) $brand->id, (int) $created->brand_id);
        $this->assertSame((int) $label->id, (int) $created->label_id);
    }

    /*
    |--------------------------------------------------------------------------
    | update() — the edit writer
    |--------------------------------------------------------------------------
    */

    public function test_an_edit_cannot_move_a_product_onto_another_tenants_brand(): void
    {
        $f = $this->tenant();
        $own = $this->brandIn($f['store'], 'OwnBrand');
        $product = $this->productIn($f, ['brand_id' => $own->id]);

        [, $otherStore] = $this->makeTenant();
        $foreign = $this->brandIn($otherStore, 'ForeignBrand');

        $response = $this->actingAs($f['merchant'])->put(
            route('product.update', $product->id),
            $this->updatePayload($f, ['name' => 'Renamed', 'brand_id' => $foreign->id])
        );

        $this->assertNotSame(404, $response->status());
        $this->assertSame('error', $response->json('flag'), 'body: '
            . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(__('Brand not found.'), $response->json('msg'));

        $row = DB::table('products')->where('id', $product->id)->first();

        $this->assertSame((int) $own->id, (int) $row->brand_id, 'another tenant\'s brand was stored');
        $this->assertSame($product->name, $row->name,
            'the refusal landed after the handler had already written — it must refuse before any '
            . 'save, any upload and the storage reservation');
    }

    public function test_an_edit_cannot_move_a_product_onto_another_tenants_label(): void
    {
        $f = $this->tenant();
        $own = $this->labelIn($f['store'], 'OwnLabel');
        $product = $this->productIn($f, ['label_id' => $own->id]);

        [, $otherStore] = $this->makeTenant();
        $foreign = $this->labelIn($otherStore, 'ForeignLabel');

        $response = $this->actingAs($f['merchant'])->put(
            route('product.update', $product->id),
            $this->updatePayload($f, ['label_id' => $foreign->id])
        );

        $this->assertSame('error', $response->json('flag'));
        $this->assertSame(__('Label not found.'), $response->json('msg'));

        $row = DB::table('products')->where('id', $product->id)->first();
        $this->assertSame((int) $own->id, (int) $row->label_id);
    }

    public function test_an_edit_stores_the_merchants_own_brand(): void
    {
        $f = $this->tenant();
        $first = $this->brandIn($f['store'], 'FirstBrand');
        $second = $this->brandIn($f['store'], 'SecondBrand');
        $product = $this->productIn($f, ['brand_id' => $first->id]);

        $this->actingAs($f['merchant'])->put(
            route('product.update', $product->id),
            $this->updatePayload($f, ['brand_id' => $second->id])
        );

        $this->assertSame((int) $second->id,
            (int) DB::table('products')->where('id', $product->id)->value('brand_id'));
    }

    public function test_choosing_the_empty_option_really_removes_the_brand(): void
    {
        /*
         * THE SECOND DEFECT, in its own case. `Form::select('brand_id', $brands, null)` renders a
         * `prepend('Select Brand', '')` option, so this is exactly what the edit page posts when a
         * merchant takes the brand off — and `''` is `null` by the time the handler runs, which is
         * why the old `if ($request->brand_id)` dropped it in silence.
         */
        $f = $this->tenant();
        $brand = $this->brandIn($f['store'], 'Doomed');
        $product = $this->productIn($f, ['brand_id' => $brand->id]);

        $this->assertSame((int) $brand->id,
            (int) DB::table('products')->where('id', $product->id)->value('brand_id'),
            'premise: the fixture product has no brand, so a cleared brand proves nothing');

        $response = $this->actingAs($f['merchant'])->put(
            route('product.update', $product->id),
            $this->updatePayload($f, ['brand_id' => '', 'label_id' => ''])
        );

        $this->assertNotSame('error', $response->json('flag'),
            'clearing the brand was refused: ' . (string) $response->json('msg'));

        $this->assertNull(DB::table('products')->where('id', $product->id)->value('brand_id'),
            'the merchant chose the empty option and the brand is still on the product — the '
            . 'removal the old truth test dropped in silence');
    }

    public function test_a_save_that_does_not_carry_the_field_keeps_the_stored_brand(): void
    {
        /*
         * THE OTHER HALF OF THE RULE: absent is NOT the same as cleared. The web edit form always
         * posts the key, but a caller that does not — an older template, a partial save, the admin
         * API's own clients on the sibling handler — must leave the merchant's brand alone.
         */
        $f = $this->tenant();
        $brand = $this->brandIn($f['store'], 'KeptBrand');
        $label = $this->labelIn($f['store'], 'KeptLabel');
        $product = $this->productIn($f, ['brand_id' => $brand->id, 'label_id' => $label->id]);

        $payload = $this->updatePayload($f, ['name' => 'Renamed']);
        $this->assertArrayNotHasKey('brand_id', $payload, 'fixture: the key is being posted');

        $response = $this->actingAs($f['merchant'])->put(route('product.update', $product->id), $payload);

        $this->assertNotSame('error', $response->json('flag'), (string) $response->json('msg'));

        $row = DB::table('products')->where('id', $product->id)->first();

        /* The premise: the save really happened. "The brand did not move" is also what a refusal
           and a 500 produce. */
        $this->assertSame('Renamed', $row->name, 'the handler did not write at all');

        $this->assertSame((int) $brand->id, (int) $row->brand_id,
            'a save that carried no brand_id blanked the stored brand');
        $this->assertSame((int) $label->id, (int) $row->label_id);
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{merchant:User,store:Store,category:int,newName:string} */
    private function tenant(): array
    {
        /*
         * BURN STORE ID 1 FIRST. `getCurrentStore()` returns the literal 1 for a `super admin`
         * with an empty `current_store`, so a store under test whose id IS 1 collapses "the
         * product's store" and "the caller's fallback" into one number — the collision
         * `ProductShippingClassOwnershipTest` records costing four surviving mutants.
         */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        /* Laratrust, not spatie: `permissions_as_gates` is false, so a Gate grant is invisible to
           `isAbleTo()`. `Edit Products` is the PLURAL seeded name; `Create Product` is singular. */
        $this->grantPermission(User::findOrFail($merchant->id), 'Create Product');
        $this->grantPermission(User::findOrFail($merchant->id), 'Edit Products');

        $merchant = User::findOrFail($merchant->id);

        /* A PLAN, or the create path answers HTTP 500 for every principal with `Attempt to read
           property "max_products" on null` — and then "nothing was created" holds either way. */
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'lane-n-web-plan-' . $this->uniqueFixtureRef(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->save();

        return [
            'merchant' => User::findOrFail($merchant->id),
            'store' => $store,
            'category' => $this->makeCategory($store->id),
            'newName' => 'NewProduct-' . $this->uniqueFixtureRef(),
        ];
    }

    private function createPayload(array $f, array $extra): array
    {
        /* Both image fields are `required` on the create path: the first version of a sibling case
           omitted them and measured the validator's refusal instead of the guard's. */
        Storage::fake('public');

        return array_merge([
            'name' => $f['newName'],
            'category_id' => $f['category'],
            'status' => 1,
            'variant_product' => 0,
            'price' => 10,
            'sale_price' => 0,
            'cost_price' => 5,
            'trending' => 0,
            'track_stock' => 1,
            'product_stock' => 7,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
            'cover_image' => UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [UploadedFile::fake()->image('one.jpg')],
        ], $extra);
    }

    private function updatePayload(array $f, array $extra): array
    {
        return array_merge([
            'name' => 'Scarf',
            'category_id' => $f['category'],
            'status' => 1,
            'variant_product' => 0,
            'price' => 10,
            'sale_price' => 0,
            'cost_price' => 5,
            'trending' => 0,
            'track_stock' => 1,
            'product_stock' => 7,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
        ], $extra);
    }

    private function productIn(array $f, array $extra): Product
    {
        return Product::forceCreate(array_merge([
            'name' => 'Scarf-' . $this->uniqueFixtureRef(),
            'slug' => 'scarf-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 7,
            'status' => 1,
            'variant_product' => 0,
            'category_id' => $f['category'],
            'store_id' => $f['store']->id,
            'created_by' => $f['merchant']->id,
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
}
