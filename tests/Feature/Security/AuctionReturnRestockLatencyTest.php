<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Workdo\AuctionProduct\app\Models\AuctionProductOrder;

/**
 * S39-3 / P1-INV-16 (#61) — THE AUCTION RESTOCK IS LATENT FOR THREE MEASURED REASONS, AND THIS FILE
 * TURNS EACH OF THEM FROM A SENTENCE IN A WORK QUEUE INTO AN ASSERTION.
 * ==================================================================================================
 *
 * `docs/security/P01-SECURITY-WORK-QUEUE.md` §S39-3 lists four defects in
 * `packages/workdo/AuctionProduct/src/app/Models/AuctionProductOrder::product_return()` and says the
 * first two sit behind a loop that never runs. That is a claim about vendored code this repository
 * may not edit, which means the ONLY thing that can keep it true is a test that reddens when it stops
 * being true. `tests/Feature/Commerce/BuilderWriteCacheFlushTest` is the shape being copied: assert
 * the negative so it cannot decay, and let a change in somebody else's code say so instead of
 * passing.
 *
 * Every figure below was executed on this tree before it was written down.
 *
 * ------------------------------------------------------------------------------------------------
 * WHAT `product_json` REALLY HOLDS, WHICH IS THE QUESTION #61 NAMES FIRST.
 *
 * `AuctionProductOrder`'s only writer is the `auction:order` console command
 * (`AuctionOrderDormancyTest` asserts that over `app/`, `packages/workdo/`, `routes/` and
 * `bootstrap/`, with a mutant per assertion; this file does not repeat it). That command stores
 *
 *     $order->product_json = json_encode($item);        // $item is ONE App\Models\Product model
 *     $order->store_id     = $item->store_id;           // the order's store IS the product's store
 *
 * having selected `$item` with `Product::where('product_type','auction')->where('store_id',
 * $setting->store_id)`. Measured here: the resulting value decodes to a 47-key OBJECT of the model's
 * serialised attributes, whose first value is the integer `id`, which carries `store_id` and (through
 * `Product::$appends`) `final_price` — and which has NO `product_id`, `variant_id`, `qty` or `return`
 * key at all. Those four are exactly the keys `product_return()` reads off each element.
 *
 * TWO CONSEQUENCES, and the second is the one the work queue asks for:
 *   (a) `foreach ($product_json as $key => $product)` iterates the ATTRIBUTES, so `$product` is a
 *       scalar and `$product['product_id']` is an offset read on one. `HandleExceptions::handleError`
 *       turns the warning into an `ErrorException` on the FIRST element — a 500 before any write.
 *   (b) no writer in this application can put a FOREIGN product id in `product_json`, because the
 *       stored product and the order's own `store_id` come from the same row. The residual is a row
 *       inserted outside the application, which is an operator question and not an engineering one.
 *
 * ------------------------------------------------------------------------------------------------
 * A SECOND, INDEPENDENT BOUND NOBODY HAD TRIAGED: THE MONEY COLUMNS DO NOT EXIST.
 *
 * `auction_product_orders` is created by one migration and no later migration touches it. It has
 * `tax_price` and has NO `final_price`, `return_price`, `return_status_message` or `return_date` —
 * measured from `Schema::getColumnListing()` after running the module's own migrations. So
 * `product_return()`'s tail (`$Order->return_price = …; $Order->final_price = …; $Order->save();`)
 * cannot complete for ANY principal and ANY `product_json` shape: it raises a `QueryException`.
 * `docs/security/P1-INV-14-17-COMPLETENESS-REVIEW-RAW.md` §F3 recorded this as UNTRIAGED INPUT; it is
 * true, and it is asserted here so that a module update adding the columns says so.
 *
 * ------------------------------------------------------------------------------------------------
 * AND F3's CONCLUSION FROM IT IS WRONG, WHICH IS WHY THIS FILE EXISTS RATHER THAN A DOC EDIT.
 *
 * F3 reasons that because the columns are missing, *"fixing #61's `product_json` shape would **not**
 * revive the route or produce the live cross-tenant stock drain the guard docblock anticipates — the
 * handler still dies on four missing columns"*. MEASURED, BOTH WAYS, and it does not follow:
 * `product_return()` wraps nothing in a transaction, and the stock write happens EARLIER in the
 * method than the money save. Given a list-shaped `product_json` naming another store's product and
 * variant, the variant restock lands and **commits** — `product_variants.stock` 4 → 9 — and the line
 * flag is written to `product_json` by the first `save()`; only then does the second `save()` throw.
 * The request answers 500, and a 500 after a write is a half-written state, not a refusal.
 *
 * So the answer to the work queue's question — *does fixing the loop shape arm the unscoped restock?*
 * — is **YES on the variant path**, and the schema does not save it. The non-variant path stays inert
 * for a different reason (defect 3, below), which is why a reproduction driving only `variant_id = 0`
 * reports "no cross-tenant write" and is wrong.
 *
 * ------------------------------------------------------------------------------------------------
 * WHAT IS NOT DRIVEN HERE, SAID PLAINLY.
 *
 * The `auction:order` command is NOT executed. Its gate compares `Carbon::now()` against the
 * setting's end date to the MINUTE under a hard-coded `Asia/Kolkata`, and its tail calls
 * `Utility::sendEmailTemplate()` — a date-dependent harness and a possible outbound mail attempt,
 * two hazards CLAUDE.md records separately. Instead the writer's own expression is pinned by a
 * source assertion and the value it produces is rebuilt by the same expression. That is faithful to
 * what the column holds and deterministic; it is not a claim that the command ran.
 *
 * `lockForUpdate()`, MySQL's string-to-integer coercion and `ONLY_FULL_GROUP_BY` are all invisible on
 * SQLite. Nothing in this file depends on any of them.
 */
class AuctionReturnRestockLatencyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const MODULE_MODEL = 'packages/workdo/AuctionProduct/src/app/Models/AuctionProductOrder.php';

    private const MODULE_WRITER = 'packages/workdo/AuctionProduct/src/app/Console/Auction.php';

    /** Exactly what production does: the row, then the provider's own loader. */
    private function enableModule(): void
    {
        AddOnManager::create([
            'module' => 'AuctionProduct',
            'name' => 'Auction Product',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => 'auction-product',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['AuctionProduct']);
    }

    /**
     * The module's tables, which `RefreshDatabase` does not create.
     *
     * `Artisan::call('migrate', ['--path' => ...])` does NOT work here and the reason is silent:
     * `SecurityTestCase::satisfyUpdaterGate()` records every on-disk migration name as already run,
     * so the migrator creates nothing and exits 0. The migration objects are invoked directly, which
     * also means the SCHEMA UNDER TEST IS THE MODULE'S OWN -- a column added upstream shows up here
     * as a changed fixture rather than as a silently different table, which is exactly what the
     * missing-money-column assertion below depends on.
     */
    private function migrateModuleTables(): void
    {
        $files = glob(base_path('packages/workdo/AuctionProduct/src/database/migrations/*.php')) ?: [];

        $this->assertNotEmpty($files,
            'No migration files for AuctionProduct; the module layout changed and this fixture '
            . 'would build nothing while reporting success.');

        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('auction_product_orders'),
            'The module migration did not run, so every assertion in this file would be measuring '
            . 'an absent table rather than the handler.');
    }

    /**
     * A `products` row, inserted raw and read back through Eloquent.
     *
     * RAW INSERT because `products.created_by` is NOT NULL and is absent from `Product::$fillable`,
     * so `Product::create()` cannot set it. Read back through `Product::find()` because the value
     * under test is `json_encode($item)` where `$item` is the MODEL -- `$appends` contributes
     * `final_price`, `in_cart`, `in_whishlist` and `category_name`, none of which exist on the row.
     * Nothing has read this row before, so the `Cachable` trait has nothing stale to serve.
     */
    private function makeProduct(Store $store, int $stock, string $name): Product
    {
        $id = (int) DB::table('products')->insertGetId([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $this->uniqueFixtureRef(),
            'price' => 100,
            'sale_price' => 0,
            'status' => 1,
            'product_stock' => $stock,
            'track_stock' => 1,
            'stock_order_status' => 'not_allow',
            'low_stock_threshold' => 0,
            'variant_product' => 0,
            'product_type' => 'auction',
            'store_id' => $store->id,
            'created_by' => (int) $store->created_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Product::find($id);
    }

    private function makeVariant(Store $store, Product $product, int $stock): int
    {
        return (int) DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'variant' => 'S-Red',
            'sku' => 'SKU-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'stock' => $stock,
            'variation_price' => 10,
            'low_stock_threshold' => 0,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A delivered auction order of `$store`, holding exactly `$productJson`. */
    private function deliveredAuctionOrder(Store $store, Product $product, string $productJson): int
    {
        return (int) DB::table('auction_product_orders')->insertGetId([
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_json' => $productJson,
            // `product_return()` refuses anything but 1 on its first statement, so this is the
            // premise that gets the test past the handler's own precondition.
            'delivered_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** ALWAYS through `DB::table()`: `Product` is `Cachable` and an Eloquent read can serve a mutated instance. */
    private function stockOf(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('product_stock');
    }

    private function variantStockOf(int $variantId): int
    {
        return (int) DB::table('product_variants')->where('id', $variantId)->value('stock');
    }

    /** @return array<string,mixed> */
    private function orderRow(int $id): array
    {
        $row = DB::table('auction_product_orders')->where('id', $id)->first();
        $this->assertNotNull($row, "The auction order row {$id} vanished.");

        return (array) $row;
    }

    // =============================================================================================
    //  PREMISES -- what the column can hold, and what the handler reads off it
    // =============================================================================================

    /**
     * THE WRITER STILL STORES ONE OWN-STORE PRODUCT OBJECT, AND THE ORDER'S STORE COMES FROM IT.
     *
     * This is the bound on what `product_json` can reference, which is the open question #61 names
     * first, and it is the half a loop-shape fix cannot change on its own. Pinned on the STATEMENTS
     * rather than on line numbers, because a line citation goes stale on any insertion above it and
     * only the ones a test covers ever say so.
     */
    public function test_the_only_writer_stores_a_single_own_store_product_object(): void
    {
        $writer = (string) file_get_contents(base_path(self::MODULE_WRITER));

        $this->assertStringContainsString('$order->product_json = json_encode($item);', $writer,
            'The auction order writer no longer encodes a single product model into product_json. '
            . 'Everything in this file about the stored shape is derived from that statement, so '
            . 're-measure the shape before trusting any assertion here.');

        $this->assertStringContainsString('$order->store_id = $item->store_id;', $writer,
            'The auction order no longer takes its store_id from the product it stores. That is the '
            . 'reason a command-written product_json cannot name a FOREIGN product -- the order and '
            . 'the product are the same row\'s store by construction. If this changed, S39-3 defect '
            . '1 may now be armable from a genuine order and must be re-triaged.');

        $this->assertMatchesRegularExpression(
            "/Product::where\('product_type', 'auction'\)\s*->where\('store_id', \\\$setting->store_id\)/",
            $writer,
            'The writer no longer selects the auction product with a store_id predicate, so the '
            . 'product it stores need not belong to the setting\'s store. Re-triage S39-3 defect 1.'
        );

        // AND THE READER'S OWN NORMALISATION AGREES: order_detail() maps `id` -> `product_id`, which
        // is the module's own evidence that the column holds one product object and not a line list.
        $model = (string) file_get_contents(base_path(self::MODULE_MODEL));

        $this->assertStringContainsString('"product_id" => $products[\'id\'],', $model,
            'AuctionProductOrder::order_detail() no longer maps the stored object\'s `id` to '
            . '`product_id`. That mapping is the module\'s own statement that product_json is one '
            . 'product object, which is the premise of this whole file.');
    }

    /**
     * THE STORED VALUE IS AN OBJECT OF ATTRIBUTES AND CARRIES NONE OF THE FOUR KEYS THE RETURN PATH
     * READS. Built by the writer's own expression, asserted key by key.
     */
    public function test_a_command_written_product_json_carries_none_of_the_keys_the_return_path_reads(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [, $store] = $this->makeTenant();
        $product = $this->makeProduct($store, 7, 'Auction Chair');

        $decoded = json_decode(json_encode($product), true);

        $this->assertIsArray($decoded);
        $this->assertFalse(array_is_list($decoded),
            'product_json decoded to a LIST. The handler iterates it as a list of order lines, so '
            . 'that is the loop-shape fix arriving -- S39-3 defects 1 and 2 are no longer behind a '
            . 'loop that never runs.');

        foreach (['product_id', 'variant_id', 'qty', 'return'] as $key) {
            $this->assertArrayNotHasKey($key, $decoded,
                "The stored product object now carries `{$key}`, one of the four keys "
                . 'AuctionProductOrder::product_return() reads off each element. Re-measure the '
                . 'latency: the comparison it gates the restock on may now be satisfiable.');
        }

        // The keys it DOES carry, so the premise is asserted in both directions and the test cannot
        // pass by decoding nothing.
        foreach (['id', 'store_id', 'product_stock', 'final_price'] as $key) {
            $this->assertArrayHasKey($key, $decoded,
                "The stored product object no longer carries `{$key}`, so this fixture is not the "
                . 'serialised Product model the writer stores.');
        }

        $this->assertSame((int) $product->id, (int) $decoded['id']);
        $this->assertSame((int) $store->id, (int) $decoded['store_id'],
            'The stored object names a store other than the order\'s. See the writer premise test.');

        $this->assertSame('id', array_key_first($decoded),
            'The first serialised attribute is no longer `id`. The latency below is measured on the '
            . 'FIRST loop iteration faulting, and which attribute comes first decides the message it '
            . 'faults with.');
        $this->assertIsInt($decoded['id'],
            'The first attribute is no longer an integer. PHP 8.3 answers an offset read on an int '
            . 'with a warning and on a STRING with a TypeError, so the fault message changes.');
    }

    // =============================================================================================
    //  THE LATENCY ITSELF
    // =============================================================================================

    /**
     * ON A REAL AUCTION ORDER THE RESTOCK LOOP FAULTS BEFORE ANY WRITE, AND NOTHING MOVES ANYWHERE.
     *
     * Driven as a DIRECT CALL rather than over HTTP, deliberately: a route answers 403 from
     * `ModuleOrderMutationGuard` and 500 from this fault, and CLAUDE.md records that a status shared
     * by a gate and a handler is the same number and opposite facts. The direct call measures the
     * handler and nothing else.
     *
     * The hostile premise is maximal: the caller names ANOTHER STORE'S product id, which is what
     * defect 1 would restock if the loop ran.
     */
    public function test_the_restock_loop_faults_before_any_write_on_a_real_auction_order(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $own = $this->makeProduct($storeA, 7, 'Own Chair');
        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $victimVariant = $this->makeVariant($storeB, $victim, 4);

        $orderId = $this->deliveredAuctionOrder($storeA, $own, (string) json_encode($own));
        $before = $this->orderRow($orderId);

        $thrown = null;

        try {
            AuctionProductOrder::product_return([
                'product_id' => $victim->id,
                'variant_id' => 0,
                'order_id' => $orderId,
            ]);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown,
            'AuctionProductOrder::product_return() completed on a command-shaped product_json. The '
            . 'loop that never runs now runs, so S39-3 defects 1 and 2 are ARMED: the restock '
            . 'resolves Product::find($request->product_id) with no store predicate and the money '
            . 'tail recomputes from the already-reduced total. Read S39-3 before touching anything.');

        // THE REASON, NOT JUST THE THROW. A QueryException from the missing money columns is also a
        // throw, and it happens AFTER the stock write -- so asserting "it threw" would pass on the
        // armed state this test exists to detect.
        $this->assertStringContainsString('Trying to access array offset on int', $thrown->getMessage(),
            'product_return() still fails, but no longer on the offset read that is the loop-shape '
            . 'latency. Fault was ' . get_class($thrown) . ': ' . $thrown->getMessage());

        $this->assertSame(3, $this->stockOf($victim->id),
            'Another store\'s product_stock moved. This is S39-3 defect 1 as a live cross-tenant '
            . 'write.');
        $this->assertSame(4, $this->variantStockOf($victimVariant),
            'Another store\'s product_variants.stock moved. This is S39-3 defect 1 as a live '
            . 'cross-tenant write on the path that does a real stock update.');
        $this->assertSame(7, $this->stockOf($own->id),
            'The caller\'s own stock moved, so the loop reached a restock branch.');
        $this->assertSame($before, $this->orderRow($orderId),
            'The auction order row changed, so the fault is no longer BEFORE every write -- a 500 '
            . 'after a write is a half-written state, not a refusal.');
    }

    /**
     * THE NON-VARIANT RESTOCK MOVES NOTHING EVEN WITH THE LOOP SHAPE FIXED, AND THAT MASKS DEFECT 1.
     *
     * S39-3 defect 3: `$product = Product::find($product_id)` SHADOWS the loop variable, so
     * `$product['qty']` then reads a `qty` attribute off the Product model. There is no `products.qty`
     * column, so the addition is `+= null` and the column does not move while the row is still saved.
     *
     * WHY THIS CASE IS HERE RATHER THAN IMPLIED: a reproduction that drives only `variant_id = 0`
     * sees no cross-tenant write and concludes there is none. The next case shows that conclusion is
     * false. Both are needed, and the work queue says so in those words.
     */
    public function test_the_non_variant_restock_moves_no_stock_even_with_the_loop_shape_fixed(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $own = $this->makeProduct($storeA, 7, 'Own Chair');
        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');

        // WHAT A LOOP-SHAPE FIX PRODUCES: the stored object wrapped as one line, with the key names
        // the handler reads -- which are also the ones `order_detail()` normalises to. The foreign
        // product id is the hostile premise this application's own writer cannot produce (see the
        // writer premise test); it is placed here by hand so the question can be asked at all.
        $line = ['product_id' => $victim->id, 'variant_id' => 0, 'qty' => 2, 'final_price' => 100, 'return' => ''];

        $orderId = $this->deliveredAuctionOrder($storeA, $own, (string) json_encode([$line]));

        try {
            AuctionProductOrder::product_return([
                'product_id' => $victim->id,
                'variant_id' => 0,
                'order_id' => $orderId,
            ]);
        } catch (\Throwable $e) {
            // Expected: the money tail. Asserted by name in its own test below.
        }

        $this->assertSame(3, $this->stockOf($victim->id),
            'The non-variant restock moved another store\'s product_stock. Defect 3 (the shadowed '
            . '$product reading a nonexistent `qty` column) no longer masks defect 1 on this path, '
            . 'so the unscoped Product::find() is now a live cross-tenant stock write.');

        // THE HALF-WRITTEN STATE, asserted because it is the thing a status code cannot see: the
        // line flag lands on its own `save()` before the money tail throws.
        $this->assertStringContainsString('"return":1', (string) $this->orderRow($orderId)['product_json'],
            'Premise: the loop DID reach the line and flag it. Without this the case above would '
            . 'be measuring a comparison that never matched rather than defect 3.');
    }

    /**
     * THE DECISIVE ONE: A LOOP-SHAPE FIX ALONE ARMS THE CROSS-TENANT VARIANT RESTOCK, AND THE MISSING
     * MONEY COLUMNS DO NOT SAVE IT.
     *
     * This is the answer to the work queue's question -- *does fixing the loop shape arm the unscoped
     * restock?* -- and it REFUTES `P1-INV-14-17-COMPLETENESS-REVIEW-RAW.md` §F3's conclusion that the
     * route cannot produce a stock drain because it dies on four missing columns. It dies on them
     * AFTER the stock write and outside any transaction, so the write commits and the caller gets a
     * 500.
     *
     * THE TEST WRITES ANOTHER TENANT'S STOCK ON PURPOSE. It drives the vendored method directly,
     * below every host control, because the hazard being measured is the vendored method's. The
     * containment over HTTP is `AuctionReturnProductOwnershipTest`'s subject, and that file's hostile
     * case is this same request refused at the door.
     */
    public function test_a_loop_shape_fix_alone_arms_the_cross_tenant_variant_restock(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $own = $this->makeProduct($storeA, 7, 'Own Chair');
        $victim = $this->makeProduct($storeB, 3, 'Victim Chair');
        $victimVariant = $this->makeVariant($storeB, $victim, 4);

        $line = [
            'product_id' => $victim->id,
            'variant_id' => $victimVariant,
            'qty' => 5,
            'final_price' => 10,
            'return' => '',
        ];

        $orderId = $this->deliveredAuctionOrder($storeA, $own, (string) json_encode([$line]));

        $thrown = null;

        try {
            AuctionProductOrder::product_return([
                'product_id' => $victim->id,
                'variant_id' => $victimVariant,
                'order_id' => $orderId,
            ]);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertSame(9, $this->variantStockOf($victimVariant),
            'The cross-tenant variant restock did NOT land. That is the good direction, but it '
            . 'means this file is no longer measuring what it claims: re-read '
            . 'AuctionProductOrder::product_return() and work out what now stops it, because the '
            . 'host guard was written on the strength of this write being possible.');

        $this->assertNotNull($thrown,
            'Premise: the money tail still throws. If it does not, `auction_product_orders` has '
            . 'gained its money columns and S39-3 defect 2 (no replay guard) is live too.');
        $this->assertStringContainsString('return_price', $thrown->getMessage(),
            'The money tail no longer fails on the missing `return_price` column. Fault was '
            . get_class($thrown) . ': ' . $thrown->getMessage());
    }

    // =============================================================================================
    //  THE SECOND BOUND: THE MONEY COLUMNS
    // =============================================================================================

    /**
     * `auction_product_orders` HAS NONE OF THE MONEY COLUMNS THE RETURN TAIL WRITES OR READS.
     *
     * Both halves are asserted, because either one moving changes the finding: the handler still
     * names the columns, and the module's own schema still lacks them. `P1-INV-14-17-COMPLETENESS-
     * REVIEW-RAW.md` §F3 raised this as untriaged input; this is its triage.
     *
     * `tax_price` is asserted PRESENT as the control -- without it, a typo in the table name would
     * make every `hasColumn` answer false and the test would pass for the wrong reason.
     */
    public function test_the_auction_order_table_lacks_the_money_columns_the_return_tail_writes(): void
    {
        $this->enableModule();
        $this->migrateModuleTables();

        $model = (string) file_get_contents(base_path(self::MODULE_MODEL));

        foreach (['$Order->return_price = SetNumber($return_price);', '$Order->final_price = SetNumber($final_price);'] as $statement) {
            $this->assertStringContainsString($statement, $model,
                'AuctionProductOrder::product_return() no longer writes ' . $statement . ' -- the '
                . 'tail changed upstream, so re-measure which columns it needs.');
        }

        $this->assertTrue(Schema::hasColumn('auction_product_orders', 'tax_price'),
            'Control: `tax_price` IS declared by the module migration. If this is false the table '
            . 'name or the fixture is wrong and every assertion below passes vacuously.');

        foreach (['final_price', 'return_price', 'return_status_message', 'return_date'] as $column) {
            $this->assertFalse(
                Schema::hasColumn('auction_product_orders', $column),
                "`auction_product_orders.{$column}` now exists. That removes one of the three "
                . 'independent reasons S39-3 is latent: with the money columns present, '
                . 'product_return()\'s tail completes and defect 2 -- no replay guard, each call '
                . 'recomputing final_price from the already-reduced total -- becomes live money '
                . 'arithmetic. P1-INV-02 measured that defect driving an order to -80.00 on the '
                . 'host model. Re-triage #61 before shipping this column.'
            );
        }
    }

    /**
     * THE RESTOCK TARGET IS NAMED BY THE REQUEST, WHICH IS WHY THE HOST GUARD CHECKS THE REQUEST.
     *
     * Asserted on the handler's own statements. `AuctionReturnProductOwnershipGuard` authorises
     * `$request->product_id`; if the handler ever starts resolving the product from the STORED line
     * instead, that guard stops covering the row that moves and this test says so. A guard whose
     * target and whose handler's target have drifted apart is the defect P1-ORD-04 shipped for one
     * commit.
     */
    public function test_the_handler_still_resolves_the_restock_target_from_the_request(): void
    {
        $model = (string) file_get_contents(base_path(self::MODULE_MODEL));

        $this->assertStringContainsString('$product = Product::find($product_id);', $model,
            'The non-variant restock no longer resolves Product::find($product_id) -- the request\'s '
            . 'own value. AuctionReturnProductOwnershipGuard authorises exactly that value, so if the '
            . 'handler now reads the id from the stored line the guard covers the wrong row.');

        $this->assertStringContainsString(
            "ProductVariant::where('product_id', \$product_id)->where('id', \$variant_id)->first();",
            $model,
            'The variant restock no longer keys on BOTH request values. The guard adds no '
            . '`product_variants` limb precisely because this query binds the variant to the product '
            . 'it has already proven own-store; if that changed, the variant path is unguarded.'
        );

        $this->assertStringContainsString('$product_id = $date[\'product_id\'];', $model,
            'product_return() no longer takes product_id from its argument array, which is what '
            . 'AuctionOrdersController::order_return() fills from $request->product_id.');
    }
}
