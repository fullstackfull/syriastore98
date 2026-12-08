<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\Setting;
use App\Services\Commerce\ProductBundleDefinitions;
use App\Support\Commerce\ProductBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER DECISION `J62` (`PRD-005`, `GAP-184`) — A BUNDLE DEFINITION IS STORED PER TENANT, AND
 * NEITHER ITS PRODUCTS NOR ITS PRICING RULE MAY BELONG TO ANOTHER MERCHANT.
 * ==================================================================================================
 *
 * {@see \Tests\Unit\Commerce\FlexibleBundleThroughTheExistingEngineTest} holds the definition, the
 * selection limits and the engine-condition shape. This file holds the part that needs a database:
 * storage, and the two ownership questions.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THESE ARE REAL QUESTIONS AND NOT BELT-AND-BRACES. Both measured, not assumed.
 *
 *   * `Product` carries `StoreScope` through `BelongsToStore` and is **NOT** in
 *     `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the
 *     scope adds **no predicate for any principal** — not a merchant, not a customer, not the
 *     operator. `getGlobalScopes()` answers `[StoreScope]` for it, so checking THAT asks the wrong
 *     question. `Product::find($id)` reaching every tenant's catalogue is the S19 stock drain.
 *   * `Setting` carries no scope at all, so the `settings` read and write carry the only predicate
 *     there is.
 *
 * So a bundle that named products by id with no ownership question would let store A publish store
 * B's catalogue on its own product page, and a bundle naming a `product_pricing_rules` row by id
 * would let store A borrow store B's discount. Each has its own case, driven with real rows.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE OWNERSHIP QUESTION IS ASKED ABOUT THE **ROWS**, NOT THE VALUES — the skill's §4 rule. The
 * lookup runs WITHOUT a store filter and refuses if any matched row is foreign, so a foreign
 * product is refused as foreign rather than reported as missing. `test_a_product_that_does_not_
 * exist_is_refused_differently_from_a_foreign_one` is what separates the two.
 */
class ProductBundleDefinitionTenancyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function definitions(): ProductBundleDefinitions
    {
        return new ProductBundleDefinitions();
    }

    private function productIn($store, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => 100.00,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 20,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** `product_pricing_rules` belongs to a module whose migration does not run in this suite. */
    private function makePricingRulesTable(): void
    {
        if (Schema::hasTable('product_pricing_rules')) {
            return;
        }

        Schema::create('product_pricing_rules', function ($table) {
            $table->id();
            $table->string('pricing_method')->nullable();
            $table->string('quantity_type')->nullable();
            $table->text('field_json')->nullable();
            $table->text('product_json')->nullable();
            $table->text('product_get_json')->nullable();
            $table->text('conditions')->nullable();
            $table->string('rule_status')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('store_id')->nullable()->index();
            $table->timestamps();
        });
    }

    private function makeRuleFor($store, array $conditions = []): int
    {
        $this->makePricingRulesTable();

        return (int) DB::table('product_pricing_rules')->insertGetId([
            'pricing_method' => 'simple_pricing',
            'quantity_type' => 'product',
            'field_json' => json_encode([['discount_type' => 'percentage_discount', 'discount_value' => 10]]),
            'product_json' => json_encode([]),
            'conditions' => json_encode($conditions),
            'rule_status' => 'apply_with_other_rules',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A fixed definition naming the given members. */
    private function fixedOf(array $memberIds): array
    {
        return [
            'kind' => 'fixed',
            'members' => array_map(
                static fn ($id) => ['product_id' => $id, 'quantity' => 1],
                $memberIds
            ),
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════════════ STORAGE

    /** A definition round-trips through the store's own `settings` row. */
    public function test_a_definition_round_trips_for_its_own_store(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $bundleProduct = $this->productIn($store, 'J62 Bundle');
        $a = $this->productIn($store, 'J62 Member A');
        $b = $this->productIn($store, 'J62 Member B');

        $definitions = $this->definitions();

        $reason = $definitions->remember($store->id, $bundleProduct->id, [
            'kind' => 'fixed',
            'members' => [
                ['product_id' => $a->id, 'quantity' => 2],
                ['product_id' => $b->id, 'quantity' => 1],
            ],
        ], $merchant->id);

        $this->assertSame('', $reason, 'a definition naming only this store\'s products was refused');

        $stored = $definitions->forProduct($store->id, $bundleProduct->id);

        $this->assertInstanceOf(ProductBundle::class, $stored,
            'the definition did not come back, so nothing was actually stored');

        $this->assertTrue($stored->isFixed());
        $this->assertSame(2, $stored->requiredQuantityOf((int) $a->id),
            'the per-member quantity — the thing `bundle_products` cannot hold — did not survive '
            . 'the round trip');

        /* READ RAW: `Setting` is `Cachable`, so an Eloquent read can serve a pre-write instance. */
        $row = DB::table('settings')
            ->where('store_id', $store->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->first();

        $this->assertNotNull($row, 'no `settings` row was written');
        $this->assertSame((int) $store->id, (int) $row->store_id);
        $this->assertSame((int) $merchant->id, (int) $row->created_by,
            'the row is not owned by the merchant who wrote it, so `SettingOwnership::keep()` '
            . 'would hand it to somebody else');
    }

    /** The `settings` saving hooks accept the document — a premise, since they refuse several shapes. */
    public function test_the_settings_write_hooks_do_not_refuse_the_document(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->productIn($store, 'J62 Hooked');

        $this->assertSame('', $this->definitions()->remember(
            $store->id,
            $product->id,
            $this->fixedOf([$product->id]),
            $merchant->id
        ), 'the write was refused — `Setting::booted()` applies HostClaims, StoredPathPolicy and '
          . 'SettingOwnership to every Eloquent write, and one of them rejected this name or value');

        $this->assertSame(1, Setting::query()
            ->where('store_id', $store->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->count());
    }

    /** Forgetting one definition leaves the store's others alone. */
    public function test_forgetting_one_definition_leaves_the_others(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $first = $this->productIn($store, 'J62 First');
        $second = $this->productIn($store, 'J62 Second');

        $definitions = $this->definitions();
        $definitions->remember($store->id, $first->id, $this->fixedOf([$first->id]), $merchant->id);
        $definitions->remember($store->id, $second->id, $this->fixedOf([$second->id]), $merchant->id);

        $this->assertCount(2, $definitions->forStore($store->id),
            'premise: both definitions were not stored');

        $this->assertSame('', $definitions->forget($store->id, $first->id));

        $remaining = $definitions->forStore($store->id);

        $this->assertCount(1, $remaining);
        $this->assertArrayHasKey((int) $second->id, $remaining,
            'forgetting one definition removed the other');
    }

    /** A stored entry that no longer parses is dropped, not thrown — a product page must not 500. */
    public function test_a_stale_stored_entry_is_dropped_rather_than_thrown(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $good = $this->productIn($store, 'J62 Good');

        $definitions = $this->definitions();
        $definitions->remember($store->id, $good->id, $this->fixedOf([$good->id]), $merchant->id);

        $setting = Setting::query()
            ->where('store_id', $store->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->first();

        $setting->value = (string) json_encode([
            (string) $good->id => json_decode((string) $setting->value, true)[(string) $good->id],
            '999' => ['kind' => 'semi', 'members' => 'nonsense'],
            'not-an-id' => ['kind' => 'fixed', 'members' => [['product_id' => 1, 'quantity' => 1]]],
        ]);
        $setting->save();
        (new Setting())->flushCache();

        $read = $definitions->forStore($store->id);

        $this->assertCount(1, $read,
            'a stale or malformed stored entry survived the read, so it would reach the engine as '
            . 'a rule whose conditions say something nobody meant');

        $this->assertArrayHasKey((int) $good->id, $read);
    }

    // ═══════════════════════════════════════════════════════════════════════════════ TENANCY

    /**
     * A MEMBER FROM ANOTHER STORE IS REFUSED, and this is the case that matters: `Product` adds no
     * predicate for anybody, so without this check store A could publish store B's catalogue.
     */
    public function test_a_member_from_another_store_is_refused(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $mine = $this->productIn($storeA, 'J62 Mine');
        $theirs = $this->productIn($storeB, 'J62 Theirs');

        $this->assertSame((int) $storeB->id,
            (int) DB::table('products')->where('id', $theirs->id)->value('store_id'),
            'premise: the decoy product is not store B\'s');

        $this->assertNotNull(Product::withoutGlobalScopes()->find($theirs->id),
            'premise: an unscoped lookup cannot see the foreign product, so the refusal below '
            . 'would hold whether or not the check exists');

        $reason = $this->definitions()->remember($storeA->id, $mine->id, [
            'kind' => 'fixed',
            'members' => [
                ['product_id' => $mine->id, 'quantity' => 1],
                ['product_id' => $theirs->id, 'quantity' => 1],
            ],
        ], $merchantA->id);

        $this->assertSame(ProductBundleDefinitions::FOREIGN_PRODUCT, $reason,
            'another store\'s product was accepted into this store\'s bundle');

        $this->assertSame(0, DB::table('settings')
            ->where('store_id', $storeA->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->count(), 'the refused definition was written anyway');
    }

    /** The BUNDLE'S OWN product must be this store's too, not only its members. */
    public function test_a_foreign_bundle_product_is_refused(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $mine = $this->productIn($storeA, 'J62 Member');
        $theirBundle = $this->productIn($storeB, 'J62 Their Bundle');

        $this->assertSame(
            ProductBundleDefinitions::FOREIGN_PRODUCT,
            $this->definitions()->remember($storeA->id, $theirBundle->id, $this->fixedOf([$mine->id]), $merchantA->id),
            'a definition was attached to another store\'s product, so store A would decide what '
            . 'store B\'s product page offers'
        );
    }

    /**
     * A PRODUCT THAT DOES NOT EXIST IS REFUSED DIFFERENTLY FROM A FOREIGN ONE, and those are
     * opposite facts a merchant should be told apart.
     *
     * This is also what proves the ownership question is asked about the ROWS rather than the
     * values: a store-filtered lookup would report a foreign product as simply missing, and the
     * two reasons would collapse into one.
     */
    public function test_a_product_that_does_not_exist_is_refused_differently_from_a_foreign_one(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $mine = $this->productIn($store, 'J62 Real');

        $missingId = ((int) DB::table('products')->max('id')) + 500;

        $this->assertNull(DB::table('products')->where('id', $missingId)->first(),
            'premise: the id is not actually free');

        $this->assertSame(
            ProductBundleDefinitions::UNKNOWN_PRODUCT,
            $this->definitions()->remember($store->id, $mine->id, [
                'kind' => 'fixed',
                'members' => [
                    ['product_id' => $mine->id, 'quantity' => 1],
                    ['product_id' => $missingId, 'quantity' => 1],
                ],
            ], $merchant->id),
            'a product that does not exist was reported as belonging to another store'
        );
    }

    /** A store-less product is refused, which is STRICTER than the cart writer's rule. */
    public function test_a_store_less_product_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $mine = $this->productIn($store, 'J62 Owned');
        $orphan = $this->productIn($store, 'J62 Orphan');

        DB::table('products')->where('id', $orphan->id)->update(['store_id' => null]);
        (new Product())->flushCache();

        $this->assertNull(DB::table('products')->where('id', $orphan->id)->value('store_id'),
            'premise: the product still has a store');

        $this->assertSame(
            ProductBundleDefinitions::FOREIGN_PRODUCT,
            $this->definitions()->remember($store->id, $mine->id, [
                'kind' => 'fixed',
                'members' => [
                    ['product_id' => $mine->id, 'quantity' => 1],
                    ['product_id' => $orphan->id, 'quantity' => 1],
                ],
            ], $merchant->id),
            'a product belonging to no store was admitted into a store\'s bundle. The storefront '
            . 'cart writer tolerates a NULL `store_id` for a recorded reason; a new definition does '
            . 'not have to inherit that, and deliberately does not.'
        );
    }

    /** One store's definitions are invisible to another, through the reader. */
    public function test_one_stores_definitions_are_invisible_to_another(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $product = $this->productIn($storeA, 'J62 Scoped');

        $this->definitions()->remember($storeA->id, $product->id, $this->fixedOf([$product->id]), $merchantA->id);

        $this->assertNotEmpty($this->definitions()->forStore($storeA->id),
            'premise: store A holds no definition');

        $this->assertSame([], $this->definitions()->forStore($storeB->id),
            'store B can read store A\'s bundle definitions. `Setting` carries no global scope at '
            . 'all, so the read\'s own `store_id` predicate is the whole of it.');

        $this->assertNull($this->definitions()->forProduct($storeB->id, $product->id),
            'store B resolved a definition for store A\'s product by its id');
    }

    // ══════════════════════════════════════════════════════════════════ THE ENGINE'S PRICING RULE

    /** The named rule resolves in its own store. */
    public function test_a_pricing_rule_resolves_for_its_own_store(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->productIn($store, 'J62 Priced');

        $ruleId = $this->makeRuleFor($store);

        $definition = $this->fixedOf([$product->id]);
        $definition['pricing_rule_id'] = $ruleId;

        $this->assertSame('', $this->definitions()->remember($store->id, $product->id, $definition, $merchant->id),
            'a definition naming this store\'s own pricing rule was refused');

        $rule = $this->definitions()->pricingRuleFor($store->id, $ruleId);

        $this->assertNotNull($rule, 'the rule did not resolve for its own store');
        $this->assertSame('simple_pricing', $rule->pricing_method,
            'the resolved row is not the engine\'s rule row');
    }

    /**
     * ANOTHER STORE'S PRICING RULE IS REFUSED — otherwise store A borrows store B's discount, which
     * is a money defect and not a confidentiality one.
     */
    public function test_another_stores_pricing_rule_is_refused(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $mine = $this->productIn($storeA, 'J62 My Product');
        $theirRule = $this->makeRuleFor($storeB);

        $this->assertSame((int) $storeB->id,
            (int) DB::table('product_pricing_rules')->where('id', $theirRule)->value('store_id'),
            'premise: the decoy rule is not store B\'s');

        $definition = $this->fixedOf([$mine->id]);
        $definition['pricing_rule_id'] = $theirRule;

        $this->assertSame(
            ProductBundleDefinitions::FOREIGN_PRICING_RULE,
            $this->definitions()->remember($storeA->id, $mine->id, $definition, $merchantA->id),
            'store A stored a bundle priced by store B\'s discount rule'
        );

        $this->assertNull($this->definitions()->pricingRuleFor($storeA->id, $theirRule),
            'the resolver handed over another store\'s rule');

        $this->assertSame(0, DB::table('settings')
            ->where('store_id', $storeA->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->count(), 'the refused definition was written anyway');
    }

    /** A rule id that names no row is refused too, and the definition is not stored. */
    public function test_a_pricing_rule_that_does_not_exist_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->productIn($store, 'J62 Unpriced');

        $this->makePricingRulesTable();

        $definition = $this->fixedOf([$product->id]);
        $definition['pricing_rule_id'] = 99999;

        $this->assertSame(
            ProductBundleDefinitions::FOREIGN_PRICING_RULE,
            $this->definitions()->remember($store->id, $product->id, $definition, $merchant->id),
            'a definition naming a rule that does not exist was stored, so the bundle has a price '
            . 'nobody can state — the opposite of the "transparent pricing" the ruling asks for'
        );
    }

    /**
     * WITH THE MODULE'S TABLE ABSENT — the shipped state of this suite, and of any installation
     * that never installed `ProductPricing` — NOTHING THROWS.
     *
     * A definition with no rule is still storable, because a bundle may legitimately have no
     * discount; a definition that NAMES a rule is refused, because the reference cannot be honoured.
     */
    public function test_nothing_throws_when_the_pricing_module_is_absent(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->productIn($store, 'J62 No Module');

        Schema::dropIfExists('product_pricing_rules');

        $this->assertFalse(Schema::hasTable('product_pricing_rules'),
            'premise: the module table is present, so this case measures the opposite state');

        $this->assertNull($this->definitions()->pricingRuleFor($store->id, 1),
            'the resolver answered with something although the module table is absent');

        $this->assertSame('', $this->definitions()->remember(
            $store->id,
            $product->id,
            $this->fixedOf([$product->id]),
            $merchant->id
        ), 'a bundle with NO pricing rule was refused because the module is absent — a bundle may '
          . 'legitimately carry no discount');

        $named = $this->fixedOf([$product->id]);
        $named['pricing_rule_id'] = 1;

        $this->assertSame(
            ProductBundleDefinitions::FOREIGN_PRICING_RULE,
            $this->definitions()->remember($store->id, $product->id, $named, $merchant->id),
            'a definition naming a rule was stored although no rule can be resolved at all'
        );
    }

    /**
     * AND THE CONDITIONS THE DEFINITION IMPLIES CAN BE WRITTEN ONTO THE ENGINE'S OWN ROW AND READ
     * BACK BY THE ENGINE'S OWN DECODER.
     *
     * The engine reads `json_decode($rule->conditions)` and then `$condition_value->condition_type`
     * — OBJECTS, not arrays. So this asserts the round trip through `json_encode`/`json_decode`
     * without the associative flag, which is exactly what the engine does. A shape that only works
     * when decoded associatively would reach the engine as a set of nulls and the rule would apply
     * unconditionally.
     */
    public function test_the_emitted_conditions_survive_the_engines_own_decoder(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $a = $this->productIn($store, 'J62 Cond A');
        $b = $this->productIn($store, 'J62 Cond B');
        $bundleProduct = $this->productIn($store, 'J62 Cond Bundle');

        $bundle = ProductBundle::fromArray([
            'kind' => 'flexible',
            'eligible' => [
                ['product_id' => $a->id, 'min' => 0, 'max' => 2],
                ['product_id' => $b->id, 'min' => 1, 'max' => 2],
            ],
            'select_min' => 1,
            'select_max' => 2,
        ]);

        $this->assertNotNull($bundle, 'premise: the definition did not build');

        $ruleId = $this->makeRuleFor($store, $bundle->engineConditions());

        $stored = DB::table('product_pricing_rules')->where('id', $ruleId)->value('conditions');

        /* THE ENGINE'S OWN DECODE: `json_decode($rule->conditions)`, no associative flag. */
        $decoded = json_decode((string) $stored);

        $this->assertIsArray($decoded,
            'the engine iterates `json_decode($rule->conditions)` with `foreach`; a non-array '
            . 'would make it skip every condition and apply the rule unconditionally');

        $this->assertSame('cart_items_products', $decoded[0]->condition_type,
            'the set-membership condition is not first after the round trip, so the engine\'s '
            . 'assigning arm would overwrite a later refusal');

        foreach ($decoded as $condition) {
            $this->assertIsObject($condition,
                'a condition decoded as something other than an object, so every '
                . '`$condition_value->condition_type` read would be a null');

            $this->assertObjectHasProperty('condition_type', $condition);
            $this->assertObjectHasProperty('type', $condition);
        }

        /* And the definition itself stores and reads back beside it. */
        $definition = [
            'kind' => 'flexible',
            'eligible' => [
                ['product_id' => $a->id, 'min' => 0, 'max' => 2],
                ['product_id' => $b->id, 'min' => 1, 'max' => 2],
            ],
            'select_min' => 1,
            'select_max' => 2,
            'pricing_rule_id' => $ruleId,
        ];

        $this->assertSame('',
            $this->definitions()->remember($store->id, $bundleProduct->id, $definition, $merchant->id));

        $read = $this->definitions()->forProduct($store->id, $bundleProduct->id);

        $this->assertNotNull($read);
        $this->assertSame($ruleId, $read->pricingRuleId(),
            'the definition came back naming a different pricing rule');
        $this->assertSame('', $read->refusalForSelection([(int) $b->id => 1]),
            'the stored flexible bundle no longer accepts a selection its own limits permit');
    }

    /**
     * A FIRST WRITE WITH NO NAMED OWNER STILL STAMPS ONE — `settings.created_by` IS NOT NULLABLE.
     *
     * `settings.created_by` is `$table->string()` with no `nullable()` and no default
     * (`2023_12_11_100148_create_settings_table.php`; no later migration alters it), and
     * `SettingOwnership::keep()` returns early for a NEW row whose writer did not stamp itself — so
     * a `writeDocument()` that resolves no owner does not record "no owner", it omits the column
     * and the INSERT fails: *"NOT NULL constraint failed: settings.created_by"*, 1364 on MySQL in
     * strict mode. **Measured, on `forget()`, which passed `null` on every call.**
     *
     * Every other case in both suites names `$merchant->id`, which is why nothing saw it. This one
     * deliberately does not, and asserts the ROW rather than the return value: `remember()` answers
     * `''` on success and an exception is not a return value, so a case that only read the string
     * would have died rather than failed, with no statement of what was wrong.
     */
    public function test_a_first_write_with_no_named_owner_still_stamps_one(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->productIn($store, 'Parent');
        $member = $this->productIn($store, 'Member');

        $this->assertSame(0, (int) DB::table('settings')
            ->where('store_id', $store->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->count(), 'premise: no definitions row for this store yet');

        $this->actingAs($merchant);

        $this->assertSame('', $this->definitions()->remember($store->id, $product->id, [
            'kind' => ProductBundle::FIXED,
            'members' => [['product_id' => $member->id, 'quantity' => 1]],
        ]), 'a first write with no named owner was refused');

        $row = DB::table('settings')
            ->where('store_id', $store->id)
            ->where('name', ProductBundleDefinitions::SETTING_NAME)
            ->first();

        $this->assertNotNull($row, 'the definitions row was not written at all');
        $this->assertNotSame('', (string) $row->created_by,
            'the row was written with an empty `created_by`, which on a NOT NULL string column is '
            . 'what the INSERT failure looked like before the fallback existed');
        $this->assertGreaterThan(0, (int) $row->created_by,
            'the owner stamped on the row is not a user id');
    }
}
