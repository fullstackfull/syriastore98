<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\StockCorrections;
use App\Support\Audit\CatalogueAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * `INV-003` — EVERY PATH THAT CHANGES SELLABLE STOCK LEAVES A READABLE ROW.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md` §04-B:
 *
 *     INV-003  سجل حركات المخزون.   A record of stock movements
 *
 * The lane coordinator's instruction of 2026-12-06, which is the specification:
 *
 *     "So the buildable half is the audit trail, not the arithmetic. If a merchant cannot answer
 *      'why is this 7 and not 9', the record is not doing its job. Make every path that changes
 *      sellable stock leave a readable row -- including the absolute writes, recorded AS absolute
 *      corrections and distinguishable from movements, so the event log stays honest and nothing
 *      becomes summable by accident."
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED BEFORE ANY CODE WAS WRITTEN, because the instruction also said to stop if the
 * trail was already complete.
 * -------------------------------------------------------------------------------------------------
 *
 * Three mechanisms already existed and they covered two thirds of the population:
 *
 *   1. **ORDER PATHS: COMPLETE.** {@see \App\Services\StockMovement} is called from all four
 *      mutation methods of {@see \App\Services\ProductStockService}, every order writer routes
 *      through it, and `StockAttributionTest::test_the_uninstrumented_order_writers_are_exactly_these`
 *      asserts an EMPTY exception set. Nothing to build.
 *   2. **THE TWO PANEL DOORS' PRODUCT COLUMN: COMPLETE, by a different mechanism.**
 *      {@see CatalogueAudit} (Phase 06 `IAM-004`) records `product_stock` before and after into
 *      `audit_logs`, with the operator named when the session is impersonated.
 *   3. **THE TWO CATALOGUE IMPORTERS: NOTHING AT ALL.** Measured 2026-12-06 on this tree:
 *      `grep -c StockMovement` answered **0** in `ShopifyProductController` and
 *      `WoocomProductController`, and `grep -rn 'CatalogueAudit::' app/` lists call sites in the
 *      two panel doors and NONE in either importer. So a Shopify or WooCommerce resync that
 *      overwrote a merchant's counted shelf left no trace anywhere in this application.
 *   4. **VARIANT STOCK: NOTHING AT ALL, ON ANY DOOR.** `CatalogueAudit::RECORDED_FIELDS` is the
 *      PRODUCT's columns; `product_variants.stock` is a different column on a different table and
 *      appears in no record. Six write sites across three files set it.
 *
 * So the answer to *"is the audit trail already complete"* is **no**, and the two holes are exactly
 * the cases a merchant finds hardest to explain: an import overwrote my count, and a variant's
 * figure changed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE OVERLAP WITH `audit_logs` IS DELIBERATE AND IS TURNED INTO A CROSS-CHECK
 * -------------------------------------------------------------------------------------------------
 *
 * For the product column at the two panel doors, both records now exist. That is not a second
 * source of truth: neither is authoritative (the column is), nothing compares them to decide
 * anything, and they answer different questions for different readers. But two independent
 * witnesses to one event are worth more than one, so
 * {@see test_the_audit_log_and_the_correction_record_agree_about_the_same_edit} asserts they AGREE
 * -- which is this project's own repeated lesson applied deliberately: *a row that records the
 * right number for the wrong reason reads correct forever*, and the cheapest defence against it is
 * a second instrument that must match.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS NOT DRIVEN HERE, AND WHY — EGRESS
 * -------------------------------------------------------------------------------------------------
 *
 * The two importers' PRODUCT-level doors are not driven as HTTP requests. CLAUDE.md records that
 * this container has outbound egress and that a lane acting on a document which said otherwise
 * really sent a fabricated credential to a live payment provider. `ShopifyProductController::show()`
 * and `WoocomProductController::show()` call the merchant's external store, so driving them would
 * need either a credential-shaped placeholder or a live host, and neither is acceptable. They are
 * covered three other ways instead, each of which measures something:
 * {@see test_every_absolute_stock_writer_records_a_correction} asserts the call exists in each
 * importer's own body (not merely in the file), the WooCommerce VARIANT writer is driven for real
 * through {@see test_the_woocommerce_variant_writer_records_each_rows_own_figure} because it makes
 * no outbound call, and the service's own refusals are driven directly.
 */
class Inv003StockCorrectionRecordTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    private int $categoryId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(Schema::hasTable('stock_corrections'),
            'PREMISE: `stock_corrections` is missing, so nothing below measures anything. The '
            . 'migration is development-and-test only and must have run.');

        $this->assertTrue(Schema::hasTable('audit_logs'),
            'PREMISE: `audit_logs` is missing, so the cross-witness case cannot compare anything.');

        $this->assertTrue(Schema::hasTable('currency_rates'),
            'PREMISE: `currency_rates` is missing, so every Admin API catalogue door answers HTTP '
            . '500 and the API cases would compare two crashes.');

        config()->set('support_access.enforce', false);
    }

    // =============================================================================================
    // fixtures
    // =============================================================================================

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $store->id;

        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'inv003-plan-' . uniqid(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->save();
        (new User)->flushCache();
        $merchant = User::find($merchant->id);

        foreach (['Create Product', 'Edit Products', 'Manage Products', 'Delete Products'] as $p) {
            $this->grantPermission($merchant, $p);
        }

        $this->categoryId = (int) DB::table('categories')->insertGetId([
            'name' => 'Textiles',
            'slug' => 'textiles-' . uniqid(),
            'trending' => 0,
            'status' => 1,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$merchant, $store];
    }

    private function product(Store $store, User $merchant, array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'name' => 'INV-003 Scarf',
            'slug' => 'inv003-' . uniqid(),
            'description' => 'x',
            'price' => 100,
            'cost_price' => 40,
            'sale_price' => 0,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 25,
            'status' => 1,
            'variant_product' => 0,
            'category_id' => $this->categoryId,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ], $overrides))->fresh();
    }

    /** @return array<string, mixed> */
    private function savePayload(string $name, int $price = 150, int $stock = 25): array
    {
        return [
            'name' => $name,
            'category_id' => $this->categoryId,
            'status' => 1,
            'variant_product' => 0,
            'price' => $price,
            'sale_price' => '',
            'cost_price' => min(40, $price),
            'product_weight' => '',
            'product_stock' => $stock,
            'track_stock' => 1,
            'stock_status' => 'in_stock',
            'trending' => 0,
            'description' => 'x',
        ];
    }

    /** Every correction row, raw and unscoped — `stock_corrections` has no model and no scope. */
    private function corrections(): array
    {
        return DB::table('stock_corrections')->orderBy('id')->get()->all();
    }

    // =============================================================================================
    // the merchant's own form
    // =============================================================================================

    /**
     * A PRODUCT CREATED THROUGH THE WEB EDITOR LEAVES A CORRECTION ROW, and its prior figure is
     * NULL rather than 0 — *"there was no prior figure"* is a real state and writing 0 would assert
     * an empty shelf that was never observed.
     */
    public function test_a_product_created_through_the_web_editor_records_an_absolute_correction(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)->call('POST', route('product.store'),
            $this->savePayload('INV-003 Created', 120, 7), [], [
                'cover_image' => UploadedFile::fake()->image('cover.png'),
                'product_image' => [UploadedFile::fake()->image('g1.png')],
            ]);

        $this->assertStringContainsString('"flag":"success"', (string) $response->getContent(),
            'PREMISE: the create door did not succeed, so nothing below measures the record. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $rows = $this->corrections();

        $this->assertCount(1, $rows,
            'a merchant created a product with a stock figure and the correction record holds '
            . (string) count($rows) . ' rows instead of one');

        $row = $rows[0];

        $this->assertSame((int) $store->id, (int) $row->store_id, 'the row names the wrong store');
        $this->assertNull($row->variant_id, 'a simple product recorded a variant id');
        $this->assertNull($row->quantity_before,
            'the prior figure is 0 and not NULL. The product did not exist a moment earlier, so 0 '
            . 'asserts an empty shelf that was never observed — the inference D-15 forbids.');
        $this->assertSame(7, (int) $row->quantity_after, 'the resulting figure is not what was posted');
        $this->assertSame(StockCorrections::SOURCE_MERCHANT_FORM, (string) $row->source);
        $this->assertSame(StockCorrections::EVENT_PRODUCT_CREATE, (string) $row->event);
        $this->assertSame((int) $merchant->id, (int) $row->actor_id,
            'the row does not name the merchant who typed the figure');
    }

    /** AN EDIT RECORDS WHAT IT WAS AND WHAT IT BECAME — the question *why is this 7 and not 9*. */
    public function test_a_stock_edit_records_what_it_was_and_what_it_became(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $response = $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->savePayload('INV-003 Scarf', 55, 3)
        );

        $this->assertStringContainsString('"flag":"success"', (string) $response->getContent(),
            'PREMISE: the save door did not succeed. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $rows = $this->corrections();

        $this->assertCount(1, $rows, 'one edit produced ' . (string) count($rows) . ' rows');
        $this->assertSame(25, (int) $rows[0]->quantity_before,
            'the row does not say what the figure was before the save');
        $this->assertSame(3, (int) $rows[0]->quantity_after,
            'the row does not say what the figure became');
        $this->assertSame(StockCorrections::EVENT_PRODUCT_UPDATE, (string) $rows[0]->event);
    }

    /**
     * A SAVE THAT DID NOT MOVE THE FIGURE RECORDS NOTHING, and this is a deliberate choice with a
     * stated reason rather than an accident: a history in which every unrelated edit appends
     * *"25 → 25"* is unreadable, and unreadable is the failure the record exists to prevent. It is
     * the same rule `CatalogueAudit::updated()` applies to its own rows.
     */
    public function test_a_save_that_did_not_move_the_figure_records_nothing(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $response = $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->savePayload('INV-003 Renamed', 55, 25)   // the same 25 it already held
        );

        $this->assertStringContainsString('"flag":"success"', (string) $response->getContent(),
            'PREMISE: the save door did not succeed. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertSame([], $this->corrections(),
            'a save that changed the name and the price recorded a stock correction. The figure '
            . 'did not move, so there is nothing to explain.');
    }

    /**
     * THE TWO WITNESSES AGREE. See the class docblock: the overlap with `audit_logs` is turned into
     * a cross-check rather than left as a second source of truth, because a record that holds the
     * right number for the wrong reason reads correct forever.
     */
    public function test_the_audit_log_and_the_correction_record_agree_about_the_same_edit(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);

        $this->actingAs($merchant)->put(
            route('product.update', $product->id),
            $this->savePayload('INV-003 Scarf', 55, 11)
        );

        $audit = \App\Models\AuditLog::query()->withoutGlobalScopes()
            ->where('action', CatalogueAudit::ACTION_UPDATED)->first();

        $this->assertNotNull($audit, 'PREMISE: the IAM-004 audit row is missing, so there is '
            . 'nothing to compare the correction against.');

        $rows = $this->corrections();
        $this->assertCount(1, $rows, 'PREMISE: no correction row to compare.');

        $this->assertSame(
            (string) ($audit->old_values['product_stock'] ?? ''),
            (string) $rows[0]->quantity_before,
            'the audit log and the correction record disagree about what the figure WAS'
        );
        $this->assertSame(
            (string) ($audit->new_values['product_stock'] ?? ''),
            (string) $rows[0]->quantity_after,
            'the audit log and the correction record disagree about what the figure BECAME'
        );
        $this->assertSame((int) $audit->store_id, (int) $rows[0]->store_id,
            'the two witnesses attribute the same edit to different stores');
    }

    // =============================================================================================
    // the admin API — the door the shipped Flutter app calls
    // =============================================================================================

    /**
     * THE ADMIN API NAMES ITS OWN SOURCE. A merchant asking *why is this 7* needs to know whether
     * it was typed in the panel or on the phone: different people, different remedies.
     */
    public function test_the_admin_api_stock_write_records_its_own_source(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant);
        $token = $merchant->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/admin/updateproduct', [
                'store_id' => $store->id,
                'product_id' => $product->id,
                'name' => 'INV-003 Scarf',
                'category_id' => $this->categoryId,
                'description' => 'x',
                'price' => 70,
                'product_stock' => 4,
                'trending' => 0,
                'variant_product' => 0,
                'status' => 1,
            ]);

        $this->assertSame(1, (int) $response->json('status'),
            'PREMISE: the API save was refused, so this case measures a refusal rather than the '
            . 'record. Body: ' . substr((string) $response->getContent(), 0, 300));

        $rows = $this->corrections();

        $this->assertCount(1, $rows,
            'the admin API moved a stock figure and the record holds ' . (string) count($rows)
            . ' rows. Response: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(StockCorrections::SOURCE_ADMIN_API, (string) $rows[0]->source,
            'the row does not say the figure came from the admin API');
        $this->assertSame(25, (int) $rows[0]->quantity_before);
        $this->assertSame(4, (int) $rows[0]->quantity_after);
    }

    // =============================================================================================
    // variants — the dimension nothing recorded at all
    // =============================================================================================

    /**
     * THE WOOCOMMERCE VARIANT WRITER, DRIVEN FOR REAL.
     *
     * `createProductVariant()` is private and makes NO outbound call -- it only writes rows -- so
     * it is reachable through reflection without the egress hazard the class docblock records for
     * the importers' HTTP doors. It is also the only MASS-ASSIGNMENT stock writer in `app/`
     * (`create()` / `update()` with a `'stock' =>` key), which is a different shape from the
     * attribute-by-attribute writers and therefore a different thing to get wrong.
     */
    public function test_the_woocommerce_variant_writer_records_each_rows_own_figure(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $this->actingAs($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();

        $product = $this->product($store, $merchant, ['variant_product' => 1]);

        $controller = new \App\Http\Controllers\WoocomProductController();
        $method = new \ReflectionMethod($controller, 'createProductVariant');
        $method->setAccessible(true);

        $method->invoke($controller, $product, [[
            'sku' => 'INV003-SKU',
            'downloadable' => null,
            'regular_price' => 10,
            'weight' => null,
            'stock_status' => 'instock',
            'price' => 10,
            'low_stock_amount' => null,
            'description' => null,
            'stock_quantity' => 6,
        ]], 'Large');

        $rows = array_values(array_filter($this->corrections(), fn ($r) => $r->variant_id !== null));

        $this->assertCount(1, $rows,
            'a WooCommerce import wrote a variant stock figure and the record holds '
            . (string) count($rows) . ' variant rows. Before this slice `product_variants.stock` '
            . 'was recorded by nothing at all, on any door.');

        $this->assertSame(StockCorrections::SOURCE_WOOCOMMERCE_IMPORT, (string) $rows[0]->source);
        $this->assertSame(StockCorrections::EVENT_VARIANT_CREATE, (string) $rows[0]->event);
        $this->assertNull($rows[0]->quantity_before, 'a newly created variant claimed a prior figure');
        $this->assertSame(6, (int) $rows[0]->quantity_after);
        $this->assertSame((int) $store->id, (int) $rows[0]->store_id,
            'the variant row is not attributed to the parent product\'s store');
        $this->assertSame((int) $product->id, (int) $rows[0]->product_id);
    }

    /**
     * A SECOND IMPORT OF THE SAME VARIANT RECORDS THE PAIR, which is the case the merchant actually
     * meets: the figure they counted replaced by the channel's.
     */
    public function test_a_second_import_of_the_same_variant_records_the_prior_figure(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $this->actingAs($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();

        $product = $this->product($store, $merchant, ['variant_product' => 1]);

        $controller = new \App\Http\Controllers\WoocomProductController();
        $method = new \ReflectionMethod($controller, 'createProductVariant');
        $method->setAccessible(true);

        $payload = fn (int $qty) => [[
            'sku' => 'INV003-SKU',
            'downloadable' => null,
            'regular_price' => 10,
            'weight' => null,
            'stock_status' => 'instock',
            'price' => 10,
            'low_stock_amount' => null,
            'description' => null,
            'stock_quantity' => $qty,
        ]];

        $method->invoke($controller, $product, $payload(6), 'Large');
        $method->invoke($controller, $product, $payload(2), 'Large');

        $rows = array_values(array_filter($this->corrections(), fn ($r) => $r->variant_id !== null));

        $this->assertCount(2, $rows, 'two imports of one variant produced ' . (string) count($rows) . ' rows');

        $this->assertSame(StockCorrections::EVENT_VARIANT_CREATE, (string) $rows[0]->event);
        $this->assertSame(StockCorrections::EVENT_VARIANT_UPDATE, (string) $rows[1]->event,
            'the second import recorded a CREATE, so a merchant cannot tell a new line from an '
            . 'overwritten one');
        $this->assertSame(6, (int) $rows[1]->quantity_before,
            'the overwrite does not say what the merchant\'s own figure was — which is the whole '
            . 'question an import raises');
        $this->assertSame(2, (int) $rows[1]->quantity_after);
    }

    /**
     * A VARIANT WHOSE OWN `store_id` IS NULL IS STILL RECORDED, UNDER THE PARENT'S STORE.
     *
     * `product_variants.store_id` is `->nullable()` and only the merchant form fills it, so a
     * legacy or imported row can carry NULL -- and a record keyed on that column would file the row
     * under store NULL, where {@see StockCorrections::record()} refuses it and the merchant's
     * history loses exactly the rows an import produced. The coordinator settled the same question
     * for `INV-002`'s figures on 2026-12-06: *"confine through the parent product, which is both
     * the safer predicate and the one your own holds path already uses"*.
     */
    public function test_a_variant_with_no_store_of_its_own_is_recorded_under_the_parent_products_store(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $product = $this->product($store, $merchant, ['variant_product' => 1]);

        $variantId = (int) DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'variant' => 'Legacy',
            'sku' => 'INV003-LEGACY',
            'price' => 10,
            'stock' => 9,
            'store_id' => null,          // the row that reads as nobody's
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $variant = \App\Models\ProductVariant::withoutGlobalScopes()->find($variantId);

        $this->assertNull($variant->store_id, 'PREMISE: the fixture variant carries a store after all.');

        StockCorrections::noteVariantFigure(
            $variant,
            $product,
            StockCorrections::SOURCE_MERCHANT_FORM,
            StockCorrections::EVENT_VARIANT_UPDATE,
            9
        );

        $rows = $this->corrections();

        $this->assertCount(1, $rows,
            'a NULL-store variant recorded nothing, so the rows an import produces are exactly the '
            . 'rows the history loses');
        $this->assertSame((int) $store->id, (int) $rows[0]->store_id,
            'the row was not filed under the parent product\'s store');
        $this->assertSame($variantId, (int) $rows[0]->variant_id);
    }

    // =============================================================================================
    // the service's own refusals
    // =============================================================================================

    /** A correction with no store, no product or no resulting figure is refused, not coerced. */
    public function test_a_correction_without_a_store_a_product_or_a_figure_is_refused(): void
    {
        StockCorrections::record([
            'product_id' => 1, 'quantity_after' => 5,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);
        StockCorrections::record([
            'store_id' => 1, 'quantity_after' => 5,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);
        StockCorrections::record([
            'store_id' => 1, 'product_id' => 1,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);

        $this->assertSame([], $this->corrections(),
            'a correction naming no store, no product or no resulting figure was stored. A row '
            . 'without a figure is a timestamp with nothing in it, and a history full of those is '
            . 'worse than an empty one because a merchant will scroll through it believing it.');
    }

    /** AN UNKNOWN SOURCE OR EVENT IS REFUSED — default denial on the vocabulary, not coercion. */
    public function test_an_unknown_source_or_event_is_refused_rather_than_coerced(): void
    {
        StockCorrections::record([
            'store_id' => 1, 'product_id' => 1, 'quantity_after' => 5,
            'source' => 'some_new_door', 'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);
        StockCorrections::record([
            'store_id' => 1, 'product_id' => 1, 'quantity_after' => 5,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM, 'event' => 'adjusted',
        ]);

        $this->assertSame([], $this->corrections(),
            'an unknown source or event was stored. A coerced word reads as a fact on the '
            . 'merchant\'s screen.');
    }

    /** A NEGATIVE PRIOR FIGURE SURVIVES, because `INV-009` is about exactly those rows. */
    public function test_a_negative_figure_is_recorded_as_negative(): void
    {
        StockCorrections::record([
            'store_id' => 7, 'product_id' => 9,
            'quantity_before' => -4, 'quantity_after' => 0,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);

        $rows = $this->corrections();

        $this->assertCount(1, $rows, 'PREMISE: the row was not written.');
        $this->assertSame(-4, (int) $rows[0]->quantity_before,
            'a negative prior figure was stored as ' . (string) $rows[0]->quantity_before
            . '. `products.product_stock` CAN be negative — that is `INV-009`\'s whole subject and '
            . '`ProductStockService` logs `Log::critical` rather than refusing — so an unsigned '
            . 'column here would turn the one record that explains an oversold shelf into a record '
            . 'that hides it.');
    }

    /** ONE STORE'S CORRECTIONS ARE INVISIBLE TO ANOTHER. */
    public function test_one_stores_corrections_are_invisible_to_another(): void
    {
        StockCorrections::record([
            'store_id' => 11, 'product_id' => 3, 'quantity_after' => 5,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);

        $this->assertCount(1, StockCorrections::forLine(11, 3)->all(),
            'PREMISE: the owner cannot read its own row.');
        $this->assertSame([], StockCorrections::forLine(12, 3)->all(),
            'another store read this store\'s correction history');
        $this->assertSame([], StockCorrections::forProduct(12, 3)->all(),
            'another store read this store\'s correction history through forProduct()');
    }

    /** A PRODUCT'S OWN LINE AND ITS VARIANT'S LINE ARE DIFFERENT LINES. */
    public function test_a_products_own_line_is_not_its_variants_line(): void
    {
        StockCorrections::record([
            'store_id' => 5, 'product_id' => 2, 'quantity_after' => 5,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);
        StockCorrections::record([
            'store_id' => 5, 'product_id' => 2, 'variant_id' => 44, 'quantity_after' => 3,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_VARIANT_UPDATE,
        ]);

        $this->assertCount(1, StockCorrections::forLine(5, 2)->all(),
            'the product\'s own line returned its variant\'s row too');
        $this->assertCount(1, StockCorrections::forLine(5, 2, 44)->all(),
            'the variant\'s line did not return its own row');
        $this->assertCount(2, StockCorrections::forProduct(5, 2)->all(),
            'the product-wide read did not return both lines');
    }

    // =============================================================================================
    // the structural guarantees
    // =============================================================================================

    /**
     * NOTHING BECOMES SUMMABLE BY ACCIDENT, AND THE PROTECTION IS STRUCTURAL.
     *
     * The table has no `direction` and no `quantity` column at all, so there is nothing for a
     * future reader to `SUM()` into a balance -- the inference D-15 forbids and the reason
     * `stock_movements` is `direction` + `quantity` rather than a signed number. A convention would
     * have relied on the next reader being told; a missing column does not.
     */
    public function test_the_record_cannot_be_summed_into_a_balance(): void
    {
        $this->assertFalse(Schema::hasColumn('stock_corrections', 'direction'),
            'a `direction` column appeared, which is the first half of a summable ledger');
        $this->assertFalse(Schema::hasColumn('stock_corrections', 'quantity'),
            'a `quantity` column appeared. A correction states what the shelf HOLDS; a delta '
            . 'column is something somebody will add up.');

        foreach (['store_id', 'product_id', 'variant_id', 'quantity_before', 'quantity_after',
                  'source', 'event', 'actor_id', 'note'] as $column) {
            $this->assertTrue(Schema::hasColumn('stock_corrections', $column),
                'the record is missing `' . $column . '`, so it cannot make the statement it exists for');
        }
    }

    /**
     * NOTHING IN THE AVAILABILITY PATH READS THIS RECORD. It is not authoritative, and the one way
     * that claim could quietly become false is a reader appearing in a figure or a gate.
     */
    public function test_no_availability_figure_or_sale_gate_reads_the_correction_record(): void
    {
        $mustNotRead = [
            'app/Support/Commerce/InventoryQuantities.php',
            'app/Services/StockHolds.php',
            'app/Services/ProductStockService.php',
            'app/Support/Commerce/BackorderPolicy.php',
            'app/Support/Commerce/SaleAvailability.php',
        ];

        foreach ($mustNotRead as $file) {
            $this->assertFileExists(base_path($file));

            $this->assertStringNotContainsString('StockCorrections', $this->sourceWithoutComments($file),
                $file . ' reads the correction record. It is a RECORD and not a source of truth: '
                . '`products.product_stock` decides availability and this table decides nothing.');
        }
    }

    /**
     * EVERY ABSOLUTE STOCK WRITER RECORDS A CORRECTION — the completeness census, and it enumerates
     * the SAFE set rather than hunting for an unrecorded door.
     *
     * The population is `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS`, which is itself a
     * ratcheted census of every file in `app/` that mutates a stock column -- so a sixth writer
     * fails that test, and a fifth absolute writer fails this one. `ProductStockService` is
     * excluded by name and for a reason: it records MOVEMENTS, through `StockMovement`, which is a
     * different table and a different question.
     *
     * **THE CALL MUST BE INSIDE THE FILE'S OWN BODY AND NOT MERELY IN THE FILE**, and the stronger
     * check is the per-door one below it: a `use` line or a docblock mentioning the class would
     * satisfy a bare `str_contains`, which is CLAUDE.md's comment-census trap. Comments are
     * stripped with the tokenizer before anything is asked.
     */
    public function test_every_absolute_stock_writer_records_a_correction(): void
    {
        $declared = (new \ReflectionClass(\Tests\Unit\Commerce\Inv005ReservationPointTest::class))
            ->getConstant('DECLARED_STOCK_MUTATORS');

        $this->assertIsArray($declared, 'PREMISE: the stock-mutator census is not readable, so '
            . 'this test cannot know what the population is.');

        $absolute = array_values(array_diff(
            array_keys($declared),
            ['Services/ProductStockService.php']
        ));

        sort($absolute);

        $this->assertSame([
            'Http/Controllers/Api/DashboardController.php',
            'Http/Controllers/ProductController.php',
            'Http/Controllers/ShopifyProductController.php',
            'Http/Controllers/WoocomProductController.php',
        ], $absolute,
            'the set of ABSOLUTE stock writers has changed. A new one must record a correction and '
            . 'be named here; `Inv005ReservationPointTest` is the census that found it.');

        foreach ($absolute as $relative) {
            $code = $this->sourceWithoutComments('app/' . $relative);

            $this->assertStringContainsString('StockCorrections::note', $code,
                'app/' . $relative . ' writes a stock figure absolutely and records nothing. '
                . 'Before this slice that was true of all four of these files for variants, and of '
                . 'the two importers for everything — so an import could overwrite a merchant\'s '
                . 'counted shelf with no trace anywhere in the application.');
        }
    }

    /**
     * EACH IMPORTER'S RECORDING CALL IS IN THE SAME METHOD AS ITS WRITE.
     *
     * The census above asks a file-level question, and CLAUDE.md records what a file-level
     * assertion costs on a 4,000-line controller: *"an assertion over a whole 7,000-line stylesheet
     * answered 'does this string exist anywhere'"*. These are the two files whose HTTP doors cannot
     * be driven here (egress -- see the class docblock), so they are the two where a call in the
     * wrong method would go unmeasured. `ScansPhpMethods` is the shared brace walk; a second copy
     * of one was measured wrong AND passing.
     */
    public function test_each_importers_recording_call_sits_in_the_method_that_writes_the_figure(): void
    {
        $expected = [
            'app/Http/Controllers/ShopifyProductController.php' => ['show', 'edit'],
            'app/Http/Controllers/WoocomProductController.php' => ['show', 'edit', 'createProductVariant'],
        ];

        foreach ($expected as $file => $methods) {
            $bodies = [];

            foreach ($this->methodsIn($file) as $method) {
                $bodies[$method['name']] = $method['body'];
            }

            foreach ($methods as $method) {
                $this->assertArrayHasKey($method, $bodies,
                    $file . ' no longer declares ' . $method . '(), so this assertion would be a '
                    . 'tautology rather than a check.');

                $this->assertStringContainsString('StockCorrections::note', $bodies[$method],
                    $file . '::' . $method . '() writes a stock figure and records no correction. '
                    . 'The file-level census cannot see this, because another method in the same '
                    . 'file does record one.');
            }
        }
    }

    /**
     * EACH WRITER NAMES **ITS OWN** CHANNEL, AND NOTHING ASSERTED THIS UNTIL THE ROSTER SAID SO.
     *
     * The mutation *"WHICH CHANNEL overwrote the figure"* — `SOURCE_SHOPIFY_IMPORT` rewritten to
     * `SOURCE_MERCHANT_FORM` in `ShopifyProductController` — **SURVIVED EVERY TEST IN THIS SLICE**,
     * and that is the worst survival of the sixteen, because the figure recorded would still be
     * right. A correction reading *"you typed this"* where a Shopify import overwrote the count
     * sends the merchant to fix their own habits instead of their channel settings: **the right
     * number for the wrong reason, which is the standing lesson this slice was handed.** The
     * behaviour tests could not catch it — the importers' HTTP doors are not driven (see this
     * class's docblock on egress) and the screen tests write their own corrections — so the claim
     * is asserted where it is visible: in the source, per writer, in BOTH directions.
     *
     * The negative half is what makes it a real check. Asserting only that the file CONTAINS
     * `SOURCE_SHOPIFY_IMPORT` would be satisfied by a file that also, somewhere, recorded a
     * merchant-form correction — which is exactly the mutation.
     */
    public function test_each_absolute_writer_names_its_own_channel_and_no_other(): void
    {
        $vocabulary = [
            StockCorrections::SOURCE_MERCHANT_FORM => 'SOURCE_MERCHANT_FORM',
            StockCorrections::SOURCE_ADMIN_API => 'SOURCE_ADMIN_API',
            StockCorrections::SOURCE_SHOPIFY_IMPORT => 'SOURCE_SHOPIFY_IMPORT',
            StockCorrections::SOURCE_WOOCOMMERCE_IMPORT => 'SOURCE_WOOCOMMERCE_IMPORT',
            /* THE FIFTH SOURCE, AND THIS CASE'S OWN GUARD IS WHAT ASKED FOR THIS LINE. The count
               assertion below fired on the day `SOURCE_STOCKTAKE` was added, which is the ratchet
               working: without the entry the negative half would have stopped being exhaustive and
               a writer filing its corrections under another door's name would have passed. */
            StockCorrections::SOURCE_STOCKTAKE => 'SOURCE_STOCKTAKE',
        ];

        $this->assertCount(count(StockCorrections::SOURCES), $vocabulary,
            'a source was added to the vocabulary and this case does not know about it, so the '
            . 'negative half below would stop being exhaustive');

        $owns = [
            'app/Http/Controllers/ProductController.php' => 'SOURCE_MERCHANT_FORM',
            'app/Http/Controllers/Api/DashboardController.php' => 'SOURCE_ADMIN_API',
            'app/Http/Controllers/ShopifyProductController.php' => 'SOURCE_SHOPIFY_IMPORT',
            'app/Http/Controllers/WoocomProductController.php' => 'SOURCE_WOOCOMMERCE_IMPORT',
            /*
             * `INV-003`'s OWN DOOR, AND THE ONLY ONE OF THE FIVE THAT IS NOT ALSO A STOCK MUTATOR.
             * The four above write the columns themselves; this one calls
             * `ProductStockService::applyCountedStock()` / `adjustStock()`, so it appears here as a
             * correction WRITER without appearing in
             * `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS` -- which is the separation this
             * door was built to keep rather than an omission.
             */
            'app/Http/Controllers/StocktakeController.php' => 'SOURCE_STOCKTAKE',
        ];

        foreach ($owns as $file => $constant) {
            $source = $this->sourceWithoutComments(base_path($file));

            $this->assertStringContainsString('StockCorrections::' . $constant, $source,
                $file . ' no longer names ' . $constant . ', so the corrections it writes do not '
                . 'say which door set the figure. That is the one fact a merchant needs: typing it '
                . 'themselves and an import overwriting it have completely different remedies.');

            foreach ($vocabulary as $other) {
                if ($other === $constant) {
                    continue;
                }

                $this->assertStringNotContainsString('StockCorrections::' . $other, $source,
                    $file . ' names ' . $other . ' as well as its own ' . $constant . '. A writer '
                    . 'that files its corrections under another door\'s name records the right '
                    . 'figure for the wrong reason, and the screen will read correct for ever.');
            }
        }
    }
}
