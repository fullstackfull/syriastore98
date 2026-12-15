<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Support\Commerce\InventoryQuantities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-002` + `INV-009` — THE THREE QUANTITIES, FROM ONE SOURCE, WITH THE NEGATIVE CLAMPED.
 * =================================================================================================
 *
 * The approved decisions, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`
 * §04-B:
 *
 *     INV-002  مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.
 *              A single source for actual, reserved and available quantities
 *
 *     INV-009  عدم اعتبار المخزون السالب متاحاً للبيع الفوري.
 *              Negative stock is not available for immediate sale
 *
 * `Tests\Unit\Commerce\InventoryQuantitySourceAndWarehouseTest` measured `INV-002` as **one third
 * built**: the ACTUAL quantity has a single owner (`products.product_stock`), and RESERVED and
 * AVAILABLE had *"no representation, under any spelling"*. That file's own closing paragraph asks
 * that the first commit which starts one of them fail there and update the disposition. This is
 * that commit, and the disposition is updated rather than relaxed.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A READ MODEL AND NOT A RESERVATION LEDGER — the whole reason it needs no decision
 * -------------------------------------------------------------------------------------------------
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` reserves *"`INV-002`'s reserved/available split"* to the
 * owner, with the reason stated: *"a reservation changes **when** stock becomes unbuyable, i.e.
 * oversell behaviour"*. That reason is exact, and it is why nothing here reserves anything.
 *
 * Stock on this platform is already decremented at ORDER CONFIRMATION — `INV-005`, asserted in both
 * directions by `Tests\Unit\Commerce\Inv005ReservationPointTest`. So the committed units are
 * **already out of** `products.product_stock`, and the three quantities the decision asks for are
 * arithmetic over data that exists:
 *
 *     recorded   products.product_stock, exactly as stored (CAN be negative)
 *     available  max(0, recorded)                    <- INV-009's clamp, at product level
 *     reserved   units on orders that took stock and whose goods provably have not left
 *     on hand    recorded + reserved                 <- the physical units still in the store
 *
 * **NOTHING IS STORED AND NOTHING RECONCILES ANYTHING**, which is the same argument that let the
 * warehouse dimension be built without a decision: `products.product_stock` remains the single
 * authoritative sellable total, `ProductStockService`'s conditional `UPDATE ... WHERE product_stock
 * >= ?` remains the only sale gate, and no number here can disagree with it because every number
 * here is derived from it. {@see test_the_reader_moves_no_stock_column_and_accepts_no_order} drives
 * that directly. A reservation LEDGER — a second column that the sale gate had to consult — is the
 * thing the owner reserved, and it is not built.
 *
 * -------------------------------------------------------------------------------------------------
 * RESERVED IS DELIBERATELY AN UNDERCOUNT, AND THE UNCOUNTED ORDERS ARE REPORTED RATHER THAN GUESSED
 * -------------------------------------------------------------------------------------------------
 *
 * `on_hand = recorded + reserved` means **overcounting reserved overstates what the merchant
 * physically holds**, which is the harmful direction: a merchant would believe units are on the
 * shelf that have already gone out of the door. So an order's units are counted only where
 * `App\Support\Orders\OrderStateDimensions` reports the SHIPPING dimension as `NOT_REACHED` — its
 * own *"knowable negative"*, the two states it documents as PROVABLY preceding any shipping event.
 *
 * `delivered_status = 7` (a payment state that overwrote the order state) and `8` (an order TYPE)
 * give `UNKNOWN`, and `UNKNOWN` is not silently read as either answer: those orders are counted in
 * `undetermined_orders` and excluded from `reserved`, so the screen can say that a figure is a
 * floor instead of printing a guess. That is the same discipline `OrderStateDimensions`' own header
 * sets out, reused rather than re-decided.
 *
 * A RETURNED LINE IS NOT RESERVED. `Order::LINE_STOCK_RESTORED` / the line's `return` flag mean the
 * units went back INTO `products.product_stock`, so counting them again would double them.
 */
final class InventoryQuantityTripleTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * PREMISE: the decrement really is at confirmation, so `recorded` really is net of commitments.
     *
     * Without this the whole arithmetic above is a guess about the schema. Asserted against the
     * column rather than against `Inv005ReservationPointTest`, which reads source.
     */
    public function test_the_premise_that_a_confirmed_order_has_already_left_the_stock_column(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Premise kettle', 10);

        $this->assertSame(
            10,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'PREMISE: the fixture must write the stock column it claims to.'
        );

        app(\App\Services\ProductStockService::class)->decrementProductStock($product, 3);

        $this->assertSame(
            7,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'PREMISE: `products.product_stock` is decremented when an order takes units, so it is '
            . 'already NET of committed units and `recorded + reserved` is the physical figure. '
            . 'If this is ever 10 the arithmetic in this file is inverted.'
        );
    }

    /** A store with no orders: reserved is zero and on hand equals the column. */
    public function test_a_product_with_no_orders_reports_the_column_three_times_over(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Quiet kettle', 12);

        $q = InventoryQuantities::forProduct((int) $store->id, (int) $product->id);

        $this->assertSame(12, $q['recorded']);
        $this->assertSame(12, $q['available']);
        $this->assertSame(0, $q['reserved']);
        $this->assertSame(12, $q['on_hand']);
        $this->assertSame(0, $q['undetermined_orders']);
        $this->assertTrue($q['tracked']);
    }

    /**
     * `INV-009` AT PRODUCT LEVEL — A NEGATIVE COLUMN IS NOT AVAILABLE, AND IS STILL SHOWN AS IT IS.
     *
     * Both halves matter and they pull apart. `available` must be 0, because the decision says a
     * negative stock is not available for immediate sale. `recorded` must still read −4, because
     * that is the merchant's only signal that the shop oversold — the same reasoning the warehouse
     * breakdown screen already carries for its derived remainder.
     *
     * The clamp existed ONLY inside the warehouse dimension before this
     * (`WarehouseInventory::availableUnits()`), which is a no-op for every store with no
     * warehouses — i.e. for every store on the platform as it stands.
     */
    public function test_a_negative_column_reports_zero_available_and_still_reports_the_negative(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Oversold kettle', -4);

        $q = InventoryQuantities::forProduct((int) $store->id, (int) $product->id);

        $this->assertSame(-4, $q['recorded'],
            'the negative must survive: it is the merchant\'s only signal that the shop oversold.');
        $this->assertSame(0, $q['available'],
            'INV-009: «عدم اعتبار المخزون السالب متاحاً للبيع الفوري» — a negative column was '
            . 'reported as an available quantity.');
        $this->assertSame(-4, $q['on_hand'],
            'with no open order there is nothing reserved, so on hand is the column.');
    }

    /** An order that provably has not shipped reserves its units, and they show up as on hand. */
    public function test_an_unshipped_order_reserves_its_units(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Committed kettle', 7);

        $this->orderFor($store, $product, 3, 0);     // pending
        $this->orderFor($store, $product, 2, 4);     // confirmed

        $q = InventoryQuantities::forProduct((int) $store->id, (int) $product->id);

        $this->assertSame(5, $q['reserved'],
            'both a pending and a confirmed order provably precede shipping, so their units are '
            . 'still in the store and are committed.');
        $this->assertSame(7, $q['recorded']);
        $this->assertSame(7, $q['available']);
        $this->assertSame(12, $q['on_hand'],
            'the merchant physically holds the 7 unsold units plus the 5 committed to orders that '
            . 'have not left.');
    }

    /** Shipped, picked up and delivered goods have left, so they are not reserved. */
    public function test_goods_that_have_left_are_not_reserved(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Gone kettle', 7);

        foreach ([1, 5, 6] as $gone) {               // delivered, picked_up, shipped
            $this->orderFor($store, $product, 4, $gone);
        }

        $q = InventoryQuantities::forProduct((int) $store->id, (int) $product->id);

        $this->assertSame(0, $q['reserved'],
            'a shipped, collected or delivered order\'s units are no longer in the store, so '
            . 'counting them as on hand would tell the merchant they have stock they posted.');
        $this->assertSame(7, $q['on_hand']);
    }

    /** Cancelled and returned orders gave their stock back, so counting them would double it. */
    public function test_a_cancelled_or_returned_order_is_not_reserved(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Undone kettle', 7);

        $this->orderFor($store, $product, 4, 2);     // cancelled
        $this->orderFor($store, $product, 4, 3);     // returned

        $this->assertSame(
            0,
            InventoryQuantities::forProduct((int) $store->id, (int) $product->id)['reserved'],
            'the restore paths put those units back INTO products.product_stock, so reserving '
            . 'them again would count the same unit twice.'
        );
    }

    /**
     * AND A DEAD ORDER IS NOT `undetermined` EITHER — the half the first version of this got wrong.
     *
     * Routing cancelled and returned orders through the shipping projection puts them in `UNKNOWN`,
     * because `OrderStateDimensions` is deliberately silent about whether they ever shipped. That is
     * correct for the SHIPPING question and wrong for this one: no unit is committed to an order
     * that is over, so the reserved figure is EXACT and saying it is unreliable would be a worse
     * answer than the one it replaced. Measured as a real inflation before it was separated out.
     */
    public function test_a_cancelled_or_returned_order_is_not_counted_as_undetermined_either(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Dead order kettle', 7);

        $this->orderFor($store, $product, 4, 2);     // cancelled
        $this->orderFor($store, $product, 4, 3);     // returned

        $q = InventoryQuantities::forProduct((int) $store->id, (int) $product->id);

        $this->assertSame(0, $q['reserved']);
        $this->assertSame(0, $q['undetermined_orders'],
            'a cancelled or returned order inflated the "cannot tell" count, which tells the '
            . 'merchant the reserved figure is a floor when it is exact.');
        $this->assertSame(7, $q['on_hand']);
    }

    /**
     * A LINE STAMPED AS RESTORED IS NOT RESERVED EITHER, even on an order that has not shipped.
     *
     * This is the half a status-only test cannot see: a partial return leaves the ORDER pending and
     * stamps the LINE, and the units are back in the column.
     */
    public function test_a_line_whose_stock_was_restored_is_not_reserved(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Partly returned kettle', 7);

        $this->makeOrder($store, [
            'delivered_status' => 0,
            'product_json' => json_encode([[
                'product_id' => $product->id,
                'variant_id' => 0,
                'qty' => 4,
                \App\Models\Order::LINE_STOCK_RESTORED => 1,
            ]]),
        ]);

        $this->assertSame(
            0,
            InventoryQuantities::forProduct((int) $store->id, (int) $product->id)['reserved'],
            'Order::LINE_STOCK_RESTORED means those units are already back in the column.'
        );
    }

    /**
     * `delivered_status` 7 AND 8 ARE `UNKNOWN`, AND AN UNKNOWN IS REPORTED, NEVER GUESSED.
     *
     * `OrderStateDimensions` documents 7 as a payment state that overwrote the order state and 8 as
     * an order TYPE, so neither says whether the goods are still here. Counting them as reserved
     * would overstate what the merchant holds; dropping them silently would understate it with no
     * notice. They are excluded from `reserved` AND counted, so a screen can say the figure is a
     * floor.
     */
    public function test_an_order_whose_state_cannot_say_is_counted_separately_and_not_reserved(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Ambiguous kettle', 7);

        $this->orderFor($store, $product, 3, 7);     // partially_paid — a PAYMENT state
        $this->orderFor($store, $product, 2, 8);     // pre_order — an order TYPE

        $q = InventoryQuantities::forProduct((int) $store->id, (int) $product->id);

        $this->assertSame(0, $q['reserved'],
            'neither value says whether the goods left, so neither may be read as "still here".');
        $this->assertSame(2, $q['undetermined_orders'],
            'both orders carry units for this product and neither state can be read, so the '
            . 'caller must be told the reserved figure is a floor rather than shown a guess.');
    }

    /**
     * ANOTHER TENANT'S ORDER CANNOT RESERVE THIS TENANT'S UNITS, AND ANOTHER TENANT'S PRODUCT
     * CANNOT BE READ AT ALL.
     *
     * `Product` carries a `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the
     * scope adds NO predicate for any principal and `Product::find($id)` reaches every store's
     * catalogue — the S19 stock drain. So the store id is a parameter and every read names it.
     */
    public function test_a_foreign_order_and_a_foreign_product_are_both_out_of_reach(): void
    {
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $myProduct = $this->product($mine, 'My kettle', 7);
        $theirProduct = $this->product($theirs, 'Their kettle', 99);

        /* Their order, for MY product id -- the cart really can carry a foreign product id, which
           is why this is the hostile case and not a contrived one. */
        $this->orderFor($theirs, $myProduct, 5, 0);

        $this->assertSame(
            0,
            InventoryQuantities::forProduct((int) $mine->id, (int) $myProduct->id)['reserved'],
            'another store\'s order reserved units in my shop.'
        );

        $this->assertSame(
            0,
            InventoryQuantities::forProduct((int) $mine->id, (int) $theirProduct->id)['recorded'],
            'their product was read through my store id and answered with their stock figure. '
            . '`Product` is in no scoped_models list, so this `where` is the whole control.'
        );
    }

    /**
     * AN UNTRACKED PRODUCT SAYS SO RATHER THAN PRINTING A FIGURE IT DOES NOT MAINTAIN.
     *
     * `products.track_stock = 0` is the merchant saying *do not count this product's units*, and
     * `J74`'s reader-side guard exists precisely because treating those rows as counted would stop
     * every sale of them. A screen that printed `0 available` for one would be making the same
     * mistake in the display layer.
     */
    public function test_an_untracked_product_is_reported_as_untracked(): void
    {
        [, $store] = $this->makeTenant();

        $product = $this->product($store, 'Uncounted service', 0);
        $product->track_stock = 0;
        $product->save();

        $q = InventoryQuantities::forProduct((int) $store->id, (int) $product->id);

        $this->assertFalse($q['tracked'],
            'track_stock = 0 means the column is not maintained, so its value is not an answer.');
    }

    /** A variant's figures come off `product_variants.stock` and its own lines, not the product's. */
    public function test_a_variant_is_counted_on_its_own_row_and_its_own_lines(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Variant kettle', 50);

        $variant = new \App\Models\ProductVariant();
        $variant->product_id = $product->id;
        $variant->store_id = $store->id;
        $variant->variant = 'Red';
        $variant->sku = 'SKU-' . $this->uniqueFixtureRef();
        $variant->stock = 6;
        $variant->price = 10;
        $variant->save();

        $this->makeOrder($store, [
            'delivered_status' => 0,
            'product_json' => json_encode([
                ['product_id' => $product->id, 'variant_id' => $variant->id, 'qty' => 2],
                ['product_id' => $product->id, 'variant_id' => 0, 'qty' => 9],
            ]),
        ]);

        $q = InventoryQuantities::forProduct((int) $store->id, (int) $product->id, (int) $variant->id);

        $this->assertSame(6, $q['recorded'], 'the variant\'s own stock column, not the product\'s.');
        $this->assertSame(2, $q['reserved'],
            'only the line naming this variant; the simple-product line on the same order belongs '
            . 'to a different key.');
        $this->assertSame(8, $q['on_hand']);

        $this->assertSame(
            9,
            InventoryQuantities::forProduct((int) $store->id, (int) $product->id)['reserved'],
            'and the product-level key takes the variant_id = 0 line only.'
        );
    }

    /** A POS line writes `quantity`; a storefront line writes `qty`. Both must be read. */
    public function test_both_quantity_keys_are_read(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Till kettle', 20);

        $this->makeOrder($store, [
            'delivered_status' => 0,
            'payment_type' => 'POS',
            'product_json' => json_encode([
                ['product_id' => $product->id, 'variant_id' => 0, 'quantity' => 3],
            ]),
        ]);

        $this->assertSame(
            3,
            InventoryQuantities::forProduct((int) $store->id, (int) $product->id)['reserved'],
            'a POS order\'s line carries `quantity` and not `qty`; reading one key alone would '
            . 'report every till order as reserving nothing.'
        );
    }

    /**
     * THE READER MOVES NOTHING. Not the stock column, not an order, not a warehouse allocation.
     *
     * The whole claim that this needs no owner decision rests on it being a projection, so it is
     * asserted rather than argued: every mutable figure is photographed before and after.
     */
    public function test_the_reader_moves_no_stock_column_and_accepts_no_order(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Untouched kettle', 9);
        $this->orderFor($store, $product, 4, 0);

        $before = [
            'stock' => DB::table('products')->where('id', $product->id)->value('product_stock'),
            'orders' => DB::table('orders')->where('store_id', $store->id)->count(),
            'allocations' => DB::table('product_warehouse_stock')->count(),
        ];

        InventoryQuantities::forProduct((int) $store->id, (int) $product->id);
        InventoryQuantities::reservedAcross((int) $store->id);

        $this->assertSame($before['stock'],
            DB::table('products')->where('id', $product->id)->value('product_stock'),
            'the reader moved products.product_stock, which is the only column the oversell '
            . 'predicate names.');
        $this->assertSame($before['orders'],
            DB::table('orders')->where('store_id', $store->id)->count());
        $this->assertSame($before['allocations'],
            DB::table('product_warehouse_stock')->count());
    }

    /** The batch reader and the single reader must not be able to disagree. */
    public function test_the_batch_and_the_single_reader_agree(): void
    {
        [, $store] = $this->makeTenant();
        $a = $this->product($store, 'Batch kettle A', 5);
        $b = $this->product($store, 'Batch kettle B', 5);

        $this->orderFor($store, $a, 2, 0);
        $this->orderFor($store, $b, 3, 4);
        $this->orderFor($store, $a, 7, 6);           // shipped, so not reserved

        $map = InventoryQuantities::reservedAcross((int) $store->id);

        foreach ([$a, $b] as $product) {
            $key = InventoryQuantities::key((int) $product->id, 0);

            $this->assertSame(
                InventoryQuantities::forProduct((int) $store->id, (int) $product->id)['reserved'],
                $map[$key]['reserved'] ?? 0,
                'two readers of the same question answered differently for product ' . $product->id
                . ', so one of them is a second source of truth.'
            );
        }
    }

    // ---------------------------------------------------------------------------------------------

    /** One order carrying one line for one product, in a given `delivered_status`. */
    private function orderFor($store, Product $product, int $qty, int $status): void
    {
        $this->makeOrder($store, [
            'delivered_status' => $status,
            'product_json' => json_encode([[
                'product_id' => $product->id,
                'variant_id' => 0,
                'qty' => $qty,
            ]]),
        ]);
    }

    /**
     * A SIMPLE PRODUCT, WRITTEN THROUGH ELOQUENT.
     *
     * `Product` is `Cachable`: a raw `DB::table('products')->insert()` would leave a later Eloquent
     * read serving nothing, and CLAUDE.md records three measured false readings from that shape
     * under `CACHE_STORE=array`.
     */
    private function product($store, string $name, int $stock): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = \Illuminate\Support\Str::slug($name) . '-' . $store->id;
        $product->track_stock = 1;
        $product->stock_order_status = 'not_allow';
        $product->product_stock = $stock;
        $product->low_stock_threshold = 0;
        $product->price = 10;
        $product->sale_price = 0;
        $product->variant_product = 0;
        $product->status = 1;
        $product->store_id = $store->id;
        $product->created_by = $store->created_by;
        $product->save();

        return $product->fresh();
    }
}
