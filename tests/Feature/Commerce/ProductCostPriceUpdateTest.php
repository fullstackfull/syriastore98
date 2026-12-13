<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-228 — THE EDIT FORM DEMANDS A COST PRICE, ACCEPTS IT, AND THROWS IT AWAY.
 * =============================================================================================
 *
 * MEASURED 2026-11-22 by direct read, while re-measuring `ANA-006`.
 * `ProductController::update()` (`:1714`) validates `cost_price` as
 * `required|numeric|min:0|lte:price` at `:1869`, with its own custom messages at `:1892-1893` —
 * and **never assigns it**. The only `cost_price` write in the whole 5,000-line file is `:837`,
 * inside `store()`. `cost_price` is not in `Product::$fillable`, so mass assignment does not save
 * it either.
 *
 * WHAT A MERCHANT EXPERIENCES. They open the edit form. The form REFUSES TO SUBMIT without a cost
 * price — the field is `required` and has a bespoke error message telling them so. They type one.
 * The save succeeds and reports success. The value is discarded in silence. There is no error, no
 * warning and no second place to enter it.
 *
 * WHY THIS IS A MONEY DEFECT AND NOT A FORM BUG. Every profit figure in the product subtracts
 * `products.cost_price`, and four merchant surfaces disclose how many paid orders have no cost on
 * record (`/finance`, `/analytics`, `/finance-reports`, and the analytics CSV). Because the only
 * write is on the create path, **that count can never be reduced by any action available to a
 * merchant**: a product that was created without a cost — imported, created before the column, or
 * created through any path but the simple branch of `store()` — carries no cost for ever, and the
 * disclosure that names it is permanent by construction.
 *
 * `ANA-006` is satisfied by DISCLOSING the omission, and that disclosure is correct. This is the
 * separate fact that the omission cannot be repaired, which no amount of honest labelling fixes.
 *
 * NOT A POLICY QUESTION. No threshold, rate or business rule is involved: the form already demands
 * the value, the column already exists, and the validation already states the rule
 * (`min:0|lte:price`). The only question was whether anyone had noticed, and the answer was no —
 * no test in the suite drove a cost change through the editor.
 */
class ProductCostPriceUpdateTest extends SecurityTestCase
{
    use RefreshDatabase;

    private $categoryId;

    private function arrange(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $store->id;
        $merchant->save();
        $merchant = User::find($merchant->id);

        $this->grantPermission($merchant, 'Edit Products');
        $this->grantPermission($merchant, 'Manage Products');

        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'cost-plan-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'max_products' => 1000, 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->save();

        $this->categoryId = $this->makeCategory($store->id);

        return [User::find($merchant->id), $store];
    }

    private function makeCategory(int $storeId): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => 'Textiles', 'slug' => 'textiles-' . $this->uniqueFixtureRef(),
            'trending' => 0, 'status' => 1, 'store_id' => $storeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function productIn(Store $store, User $merchant, $cost = 40): Product
    {
        return Product::forceCreate([
            'name' => 'Cost ' . $this->uniqueFixtureRef(),
            'slug' => 'cost-' . $this->uniqueFixtureRef(),
            'description' => 'x', 'price' => 100, 'cost_price' => $cost,
            'track_stock' => 1, 'trending' => 0, 'stock_status' => 'in_stock',
            'product_stock' => 25, 'status' => 1, 'variant_product' => 0,
            'category_id' => $this->categoryId,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);
    }

    /** The payload the edit form really posts, with the cost the merchant typed. */
    private function savePayload($cost, int $price = 150): array
    {
        return [
            'name' => 'Cost edited',
            'category_id' => $this->categoryId,
            'status' => 1,
            'variant_product' => 0,
            'price' => $price,
            'sale_price' => '',
            'cost_price' => $cost,
            'product_weight' => '',
            'product_stock' => 25,
            'track_stock' => 1,
            'stock_status' => 'in_stock',
            'trending' => 0,
            'description' => 'x',
        ];
    }

    /** Read WITHOUT the global scope — `Product` adds no predicate for anybody, but the habit is the rule. */
    private function freshCost($id)
    {
        $row = Product::withoutGlobalScopes()->disableCache()->find($id);

        return $row === null ? null : (float) $row->cost_price;
    }

    public function test_a_merchant_can_change_a_product_cost_price(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->productIn($store, $merchant, 40);

        $this->assertSame(40.0, $this->freshCost($product->id),
            'Premise: the fixture cost was not stored, so nothing below is about the editor.');

        $response = $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->savePayload(75)
        );

        $this->assertStringContainsString('"flag":"success"', (string) $response->getContent(),
            'Premise: the save was refused, so the cost below did not fail to persist — it was never attempted. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(75.0, $this->freshCost($product->id),
            'The edit form demanded a cost price, accepted it, reported success and discarded it. '
            . 'ProductController::update() validates cost_price at :1869 and never assigns it.');
    }

    /**
     * THE CASE THE DEFECT IS REALLY ABOUT: a product sitting at a cost of ZERO can be given a real
     * one.
     *
     * `products.cost_price` is NOT NULL, so "no cost on record" means 0 rather than NULL — checked
     * rather than assumed, after a first draft of this test tried to write NULL and SQLite refused
     * it with a NOT NULL constraint violation.
     *
     * WHAT THIS DOES NOT CLAIM. `store_order_financials.product_cost` is a SNAPSHOT taken at order
     * time, so fixing the product does not change orders already placed, and must not: those are
     * historical financial records. What it changes is that the product is no longer stuck at 0
     * for ever, so orders placed AFTER the correction snapshot a real cost instead of joining the
     * uncosted count. The first draft of this file asserted the stronger claim and was wrong.
     */
    public function test_a_product_sitting_at_zero_cost_can_be_given_a_real_one(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->productIn($store, $merchant, 0);

        $this->assertSame(0.0, $this->freshCost($product->id),
            'Premise: the fixture did not start at zero cost, so this is not the uncosted case.');

        $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->savePayload(60)
        );

        $this->assertSame(60.0, $this->freshCost($product->id),
            'A product sitting at a cost of 0 cannot be given a real one through the only form that offers the field, '
            . 'so every future order of it snapshots product_cost = 0 and is counted as uncosted for ever.');
    }

    /** A cost of zero is a real answer — "this costs me nothing" — and must not be read as absent. */
    public function test_a_cost_of_zero_is_saved_rather_than_ignored(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->productIn($store, $merchant, 40);

        $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->savePayload(0)
        );

        $this->assertSame(0.0, $this->freshCost($product->id),
            'A cost of 0 was treated as "no value supplied" and the old cost was left in place. '
            . 'The validation says min:0, so zero is valid input and means something.');
    }

    /**
     * THE GUARD THAT KEEPS THE FIX HONEST. `cost_price` is validated `lte:price`, so a cost above
     * the price must be refused — and refused means the STORED value is untouched, not that a
     * larger value is silently clamped.
     */
    public function test_a_cost_above_the_price_is_refused_and_changes_nothing(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->productIn($store, $merchant, 40);

        $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->savePayload(999, 150)
        );

        $this->assertSame(40.0, $this->freshCost($product->id),
            'A cost greater than the price was stored. The rule lte:price exists so a product cannot record a negative margin by typo.');
    }

    /**
     * A VARIANT PRODUCT, as the edit form posts one: `variant_product = 1`, no `price` on the
     * parent row (the money lives per variant), and the cost the merchant typed.
     */
    private function variantSavePayload($cost): array
    {
        $payload = $this->savePayload($cost);

        $payload['variant_product'] = 1;
        unset($payload['price'], $payload['sale_price'], $payload['product_stock'], $payload['track_stock']);

        return $payload;
    }

    private function variantProductIn(Store $store, User $merchant, $cost = 0): Product
    {
        $product = Product::forceCreate([
            'name' => 'Variant ' . $this->uniqueFixtureRef(),
            'slug' => 'variant-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            /* The parent row of a variant product carries no price: each variant has its own. */
            'price' => 0, 'cost_price' => $cost,
            'track_stock' => 1, 'trending' => 0, 'stock_status' => 'in_stock',
            'product_stock' => 0, 'status' => 1, 'variant_product' => 1,
            'category_id' => $this->categoryId,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        DB::table('product_variants')->insert([
            'product_id' => $product->id, 'variant' => 'Red', 'sku' => 'v-' . $this->uniqueFixtureRef(),
            'price' => 120, 'stock' => 7, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $product;
    }

    /**
     * ANA-006 — A VARIANT PRODUCT'S COST WAS UNREACHABLE FROM THE FORM, WHICH IS THE RESIDUAL THE
     * GAP-228 FIX NAMED FOR ITSELF.
     *
     * The simple-product half above is closed. Its own docblock in `ProductController::update()`
     * then said: *"THE VARIANT BRANCH IS DELIBERATELY NOT TOUCHED. `cost_price` appears in neither
     * the variant rule set nor `store()`'s variant path; a variant product's parent row carries
     * `price = 0` because the money lives per variant. Giving the parent a cost there would invent
     * a figure."*
     *
     * **THE FIRST HALF OF THAT IS A FACT AND THE SECOND HALF IS WRONG, AND THE EVIDENCE IS IN THE
     * READER, NOT IN THE WRITER.** `App\Support\Metrics\StoreInventoryValuation` values a variant
     * product's stock by joining `product_variants` to `products` and reading
     * **`products.cost_price`** as the unit cost of every variant — its own docblock says so in
     * terms ("the variant leg, rooted on `ProductVariant`, reads `products.cost_price`"). So the
     * system ALREADY models one cost per product, shared by its variants, and asks the parent row
     * for it. Writing it from the variant branch does not invent a figure; it supplies the figure
     * the reader already consumes and today always finds at 0.
     *
     * The conflation was PRICE with COST. Price really does live per variant — `product_variants`
     * has its own `price` column and the parent's is 0. There is no `product_variants.cost_price`
     * at all, measured: the table declares `product_id, variant, sku, price, stock,
     * variation_price, weight, stock_order_status, low_stock_threshold, downloadable_product,
     * variation_option, description, stock_status, shipping, store_id` and nothing else. So the
     * parent row is not merely A place to put the cost, it is the ONLY place, and the valuation
     * already reads it from there.
     *
     * CONSEQUENCE FOR EVERY VARIANT PRODUCT IN THE PRODUCT TODAY: its inventory valuation subtracts
     * a cost of zero, so its WHOLE retail value reads as potential profit, and
     * `MetricCaveat::COST_UNKNOWN` fires for it for ever because no merchant action can change the
     * value.
     */
    public function test_a_merchant_can_record_the_cost_of_a_variant_product(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->variantProductIn($store, $merchant, 0);

        $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->variantSavePayload(55)
        );

        $this->assertSame(55.0, $this->freshCost($product->id),
            'A variant product\'s cost price was not saved. `StoreInventoryValuation` reads '
            . '`products.cost_price` as the unit cost of every variant, so leaving it at 0 makes the '
            . 'whole retail value of every variant product read as potential profit — and no action '
            . 'available to a merchant can correct it.');
    }

    /**
     * THE RULE ON THE VARIANT BRANCH MUST NOT BE `lte:price`, AND THIS IS THE CASE THAT SAYS WHY.
     *
     * A variant product's parent `price` is 0 — that is the one part of the old docblock's
     * reasoning that is simply true. So copying the simple branch's
     * `required|numeric|min:0|lte:price` onto the variant branch would refuse every cost above
     * zero, which is the defect wearing a validation rule's costume: the form would demand a cost,
     * refuse any real one, and a merchant would conclude the field is broken rather than that the
     * comparison is against the wrong number.
     *
     * There is nothing on the parent row to compare a cost against for a variant product, and the
     * per-variant prices are posted as an array this branch does not validate, so the rule is
     * `nullable|numeric|min:0` and the margin check is deliberately absent HERE. Stated rather than
     * silently omitted, because an absent rule reads like an oversight.
     *
     * `nullable` RATHER THAN `required`, AND THAT HALF WAS MEASURED BEFORE IT WAS CHOSEN. Four
     * harnesses already drive this route with `variant_product = 1` and no cost at all —
     * `VariantDeleteReferenceGuardTest`, `VariantDataPermissionTest`,
     * `CatalogueEndpointIntegrityTest` and `OperatorCatalogueWriteTest` — because they are about
     * variant removal, permissions and ownership, not about money. `required` would have turned
     * every one of them into a validation refusal, and the only ways out would have been to edit
     * four security harnesses or to weaken them. It is also the right product behaviour: a
     * merchant who does not track cost must still be able to edit a variant product's attributes,
     * and an absent field means "not submitted", never "the cost is zero".
     */
    public function test_a_variant_products_cost_above_the_parent_rows_zero_price_is_still_accepted(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->variantProductIn($store, $merchant, 0);

        $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->variantSavePayload(80)
        );

        $this->assertSame(80.0, $this->freshCost($product->id),
            'A variant product\'s cost was refused for exceeding its parent row\'s price, which is 0 '
            . 'for every variant product by construction. `lte:price` must not be on this branch.');
    }

    /** A cost of zero on the variant branch is SAVED, which is what distinguishes an assignment from a truthy guard. */
    public function test_a_variant_products_cost_of_zero_is_saved_rather_than_ignored(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->variantProductIn($store, $merchant, 40);

        $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->variantSavePayload(0)
        );

        $this->assertSame(0.0, $this->freshCost($product->id),
            'A variant product\'s cost of 0 was ignored. 0 is a MEANINGFUL cost ("this costs me '
            . 'nothing") and a truthy guard would silently keep the old value.');
    }

    /** A non-numeric cost is refused on the variant branch and changes nothing. */
    public function test_a_variant_products_non_numeric_cost_is_refused_and_changes_nothing(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->variantProductIn($store, $merchant, 40);

        $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->variantSavePayload('abc')
        );

        $this->assertSame(40.0, $this->freshCost($product->id),
            'A non-numeric cost reached the column on the variant branch.');
    }

    /**
     * THE OTHER HALF OF `nullable`, AND THE CASE THAT STOPS THE GUARD BEING "SIMPLIFIED" AWAY.
     *
     * The write is `if ($request->cost_price !== null && $request->cost_price !== '')`. An
     * unconditional `$product->cost_price = $request->cost_price;` would read as tidier and would
     * pass every case above — and it would write 0 over a recorded cost on every save that posts
     * no cost field, which is four harnesses in this suite and any client that sends a partial
     * form. That is a silent money loss: the figure `StoreInventoryValuation` and the four finance
     * surfaces read would be destroyed by a save about something else entirely.
     *
     * `$request->filled()` is the other wrong answer, from the opposite direction: it is false for
     * '0', so it would skip the save of a real zero cost that the case above requires.
     */
    public function test_an_absent_cost_leaves_a_variant_products_recorded_cost_alone(): void
    {
        [$merchant, $store] = $this->arrange();
        $product = $this->variantProductIn($store, $merchant, 40);

        $payload = $this->variantSavePayload(0);
        unset($payload['cost_price']);

        $response = $this->actingAs($merchant)->put(route('product.update', $product->id), $payload);

        /*
         * THE SAVE MUST HAVE SUCCEEDED, AND THIS ASSERTION IS THE WHOLE CASE RATHER THAN A
         * FORMALITY. Measured 2026-12-13: with the presence guard replaced by an unconditional
         * `$product->cost_price = $request->cost_price;`, this request answers **HTTP 500** -- the
         * NOT NULL constraint on `cost_price` rejects the null -- and because nothing is written
         * at all, the stored cost is STILL 40. So the cost assertion below passed against the
         * mutation, and the case proved nothing until the save itself was asserted. That is the
         * "passes for the wrong reason" shape this project's TDD rule exists to catch, and it was
         * found by reverting the guard rather than by reading the code.
         */
        $this->assertSame(200, $response->status(),
            'The save did not succeed, so the unchanged cost below means "nothing was written" '
            . 'rather than "the cost was left alone". An unconditional write of an absent cost '
            . 'answers 500 here: `cost_price` is NOT NULL.');
        $this->assertSame('Cost edited', (string) DB::table('products')->where('id', $product->id)->value('name'),
            'The rest of the save did not land either, so this case is not measuring the cost.');

        $this->assertSame(40.0, $this->freshCost($product->id),
            'A save that posted no cost field overwrote a recorded cost. An absent field means '
            . '"not submitted", not "zero" — and four harnesses in this suite post exactly that '
            . 'shape while testing variant removal, permissions and ownership.');
    }

    /**
     * THE CREATE PATH, WHICH IS A SEPARATE RULE SET AND A SEPARATE WRITE.
     *
     * `store()` has its own two rule sets, and its variant one carried no cost rule either. Its
     * single creation write serves BOTH branches, so before this change an empty variant cost
     * reached a `decimal(15,2) NOT NULL` column: coerced on a lax sql_mode, refused with
     * ER_TRUNCATED_WRONG_VALUE on a strict one, and on SQLite — where this suite runs — a NOT NULL
     * constraint violation. Driving it needs both image fields; the first version of the
     * neighbouring shipping-class case omitted them and got *"The cover image field is required"*,
     * so the row-exists assertion below is the premise rather than a formality.
     */
    public function test_a_variant_product_can_be_created_with_no_cost_at_all(): void
    {
        [$merchant, $store] = $this->arrange();
        /* `store()` reads `Create Product`, NOT the `Edit Products` the update cases need. Without
         * it the handler answers a 302 carrying *"Permission denied."* and creates nothing — which
         * is what the premise assertion below reported on the first run of this case. */
        $this->grantPermission($merchant, 'Create Product');
        $merchant = User::find($merchant->id);
        \Illuminate\Support\Facades\Storage::fake('public');

        $name = 'VariantNoCost' . $this->uniqueFixtureRef();

        $this->actingAs($merchant)->post(route('product.store'), [
            'name' => $name,
            'category_id' => $this->categoryId,
            'status' => 1,
            'variant_product' => 1,
            'trending' => 0,
            'description' => 'x',
            'stock_status' => 'in_stock',
            'cover_image' => \Illuminate\Http\UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [\Illuminate\Http\UploadedFile::fake()->image('one.jpg')],
        ]);

        $created = DB::table('products')->where('name', $name)->first();

        $this->assertNotNull($created,
            'Premise: the variant product was not created at all, so nothing below is about its '
            . 'cost. Check the image fields and the plan row before reading this as the cost rule.');
        $this->assertSame(0.0, (float) $created->cost_price,
            'A variant product created with no cost did not take the column default of 0.');
    }

    /** And a real cost IS recorded on create, above the parent row's price, for the same reason as on update. */
    public function test_a_variant_product_can_be_created_with_a_cost_above_the_parent_price(): void
    {
        [$merchant, $store] = $this->arrange();
        /* `store()` reads `Create Product`, NOT the `Edit Products` the update cases need. Without
         * it the handler answers a 302 carrying *"Permission denied."* and creates nothing — which
         * is what the premise assertion below reported on the first run of this case. */
        $this->grantPermission($merchant, 'Create Product');
        $merchant = User::find($merchant->id);
        \Illuminate\Support\Facades\Storage::fake('public');

        $name = 'VariantWithCost' . $this->uniqueFixtureRef();

        $this->actingAs($merchant)->post(route('product.store'), [
            'name' => $name,
            'category_id' => $this->categoryId,
            'status' => 1,
            'variant_product' => 1,
            'trending' => 0,
            'description' => 'x',
            'stock_status' => 'in_stock',
            'cost_price' => 70,
            'cover_image' => \Illuminate\Http\UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [\Illuminate\Http\UploadedFile::fake()->image('one.jpg')],
        ]);

        $created = DB::table('products')->where('name', $name)->first();

        $this->assertNotNull($created, 'Premise: the variant product was not created at all.');
        $this->assertSame(0.0, (float) $created->price,
            'Premise: this branch is supposed to leave the parent price at 0. If it does not, the '
            . 'assertion below stops being about `lte:price` being absent.');
        $this->assertSame(70.0, (float) $created->cost_price,
            'A variant product\'s cost was not recorded on create, or was refused for exceeding a '
            . 'parent price of 0.');
    }

    /**
     * THE PREMISE THIS WHOLE GROUP RESTS ON: there is no per-variant cost column, so the parent row
     * is the only place a variant product's cost can live — and the valuation reads it from there.
     *
     * If a `product_variants.cost_price` is ever added, these cases describe the wrong model and
     * must be re-argued rather than re-pointed.
     */
    public function test_premise_there_is_no_per_variant_cost_column(): void
    {
        $this->assertTrue(\Schema::hasColumn('products', 'cost_price'));
        $this->assertFalse(\Schema::hasColumn('product_variants', 'cost_price'),
            'A per-variant cost column now exists. The cases above model a variant product\'s cost '
            . 'as living on the parent row, because that is where `StoreInventoryValuation` reads '
            . 'it; re-argue them against the new column rather than re-pointing them.');
    }
}
