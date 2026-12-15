<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\BarcodeImage;
use App\Support\Orders\PickList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-008` — THE WAVE PICK LIST SERVICE.
 *
 * ===============================================================================================
 *  WHAT WAS ACTUALLY MISSING FROM THIS ROW, MEASURED BEFORE ANYTHING WAS BUILT.
 * ===============================================================================================
 *
 * `ORD-008` asks for «Picking وPacking والباركود والملصقات والفواتير». **Four of the five nouns
 * were already built** and this class touches none of them — `FulfilmentStage` / `OrderFulfilment`
 * carry picked and packed as recorded stages with a merchant surface, `PackingSlip` +
 * `order-packing-list/{id}` is the per-order document, the vendored `ProductBarCode` module owns
 * `products.product_code`, and `OrderController::shippinglabel()` / `::order_receipt()` are the
 * label and the invoice. This row has already misdirected two assignments (`PROJECT-STATE.md`
 * calls one of its lines *"the most expensive stale line in this document"*, which first told a
 * lane a feature was impossible and then sent one to build a screen that existed), so the premise
 * case below asserts that those surfaces are present rather than taking it from a document.
 *
 * WHAT WAS GENUINELY ABSENT: every one of them is PER ORDER. A warehouse picks a wave, and a
 * picker fetching nine orders got nine slips and had to add the same SKU up nine times. Measured
 * absent before this change: no `pick-list`, `picklist`, `pick_list` or batch-picking surface
 * anywhere in `app/`, `resources/views/` or `routes/`.
 */
class Ord008PickListTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        /* Burn store id 1: `getCurrentStore()` answers the literal 1 for an operator with an empty
           `current_store`, so a store under test that IS store 1 collapses two distinct numbers. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->grantPermission(User::find($this->merchant->id), 'Show Order');
        $this->merchant = User::find($this->merchant->id);
    }

    private function product(string $name, ?string $code = null): Product
    {
        $product = Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => 10,
            'trending' => 0,
            'status' => 1,
            'variant_product' => 0,
            'track_stock' => 1,
            'product_stock' => 50,
            'stock_status' => 'in_stock',
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ]);

        if ($code !== null && Schema::hasColumn('products', 'product_code')) {
            DB::table('products')->where('id', $product->id)->update(['product_code' => $code]);
        }

        (new Product)->flushCache();

        return $product;
    }

    /** A variant of `$parent` carrying `$sku`, through the raw table: `product_variants` requires
     *  `product_id` and a `store_id`, and a guessed fixture would fail inside an ordering
     *  assertion and read as an ordering result. */
    private function variant(Product $parent, string $sku): int
    {
        return (int) DB::table('product_variants')->insertGetId([
            'product_id' => $parent->id,
            'sku' => $sku,
            // `variant`, `price` and `stock` are NOT NULL on this schema; a guess at the column
            // set fails inside an ordering assertion and reads as an ordering result. `price` is
            // here only to satisfy the constraint -- the pick list carries no money and
            // test_the_wave_carries_no_money_key_at_all is what holds that.
            'variant' => $sku,
            'price' => 0,
            'stock' => 0,
            'store_id' => $this->store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * An order of `$store` carrying the given lines.
     *
     * `qty` AND `quantity` are both written because `Order::order_detail()` keeps only one of them
     * depending on `payment_type`, and a fixture that guessed would fail inside an aggregation
     * assertion and read as an aggregation result.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function orderWith(Store $store, array $lines, string $tag): \App\Models\Order
    {
        $json = [];

        foreach ($lines as $line) {
            $json[] = array_merge([
                'name' => 'unnamed',
                'qty' => 1,
                'quantity' => 1,
                'price' => 10,
                'orignal_price' => 10,
                'final_price' => 10,
                'variant_id' => null,
                'variant_name' => null,
            ], $line);
        }

        /*
         * THE REFERENCE IS NOT THE FIXTURE'S TO CHOOSE, and discovering that is what caught a real
         * defect in `PickList`. `makeOrder()` generates `orders.product_order_id`, and
         * `orders.order_id` DOES NOT EXIST on this schema at all (measured:
         * `Schema::hasColumn('orders', 'order_id')` is false) -- so `$tag` is only a readable name
         * for the fixture and every assertion below reads the reference back from the service.
         */
        return $this->makeOrder($store, [
            'product_id' => (string) ($json[0]['product_id'] ?? 0),
            'delivered_status' => 4,
            'payment_status' => 'Paid',
            'product_json' => json_encode($json),
        ]);
    }

    /**
     * PREMISE, AND IT IS THE ONE THAT KEEPS THIS SLICE HONEST ABOUT ITS OWN ROW: the four nouns
     * this class does NOT implement are present. If any of them has gone, the row's disposition
     * changes and this class is no longer the whole of what `ORD-008` needs.
     */
    public function test_premise_the_four_other_ord008_surfaces_already_exist(): void
    {
        $this->assertTrue(class_exists(\App\Support\Orders\PackingSlip::class), 'the per-order picking/packing document has gone');
        $this->assertTrue(class_exists(\App\Support\Orders\FulfilmentStage::class), 'the picked/packed stage vocabulary has gone');
        $this->assertTrue(class_exists(\App\Services\OrderFulfilment::class), 'the stage writer has gone');
        $this->assertTrue(
            method_exists(\App\Http\Controllers\OrderController::class, 'shippinglabel'),
            'the shipping label handler has gone'
        );
        $this->assertTrue(
            method_exists(\App\Http\Controllers\OrderController::class, 'order_receipt'),
            'the invoice handler has gone'
        );
        $this->assertFileExists(
            dirname(__DIR__, 3) . '/packages/workdo/ProductBarCode/composer.json',
            'the vendored barcode module has gone, so ORD-008 needs barcode GENERATION as well'
        );
    }

    /**
     * THE WHOLE POINT: ONE ROW PER SKU, SUMMED ACROSS ORDERS, with the orders named.
     *
     * The arithmetic, stated so it cannot drift: order A holds 3 scarves and 4 wraps, order B holds
     * 2 scarves. The wave is 3 SKU-rows? No — scarf and wrap are two SKUs, so `distinct` is 2, the
     * scarf row carries 3 + 2 = 5 and names both orders, and `units` is 5 + 4 = 9.
     */
    public function test_one_row_per_sku_summed_across_the_wave(): void
    {
        $scarf = $this->product('Woollen scarf', 'SKU-SCARF');
        $wrap = $this->product('Linen wrap', 'SKU-WRAP');

        $a = $this->orderWith($this->store, [
            ['product_id' => $scarf->id, 'name' => 'Woollen scarf', 'qty' => 3, 'quantity' => 3],
            ['product_id' => $wrap->id, 'name' => 'Linen wrap', 'qty' => 4, 'quantity' => 4],
        ], 'WAVE-A');

        $b = $this->orderWith($this->store, [
            ['product_id' => $scarf->id, 'name' => 'Woollen scarf', 'qty' => 2, 'quantity' => 2],
        ], 'WAVE-B');

        $wave = PickList::forOrders([$a->id, $b->id], $this->store->id);

        $this->assertSame(2, $wave['distinct'], 'two SKUs across the wave');
        $this->assertSame(9, $wave['units'], '3 + 4 + 2');
        $this->assertSame(0, $wave['refused']);

        $refA = '#' . $a->product_order_id;
        $refB = '#' . $b->product_order_id;
        $this->assertSame([$refA, $refB], array_column($wave['orders'], 'reference'));

        $byName = [];
        foreach ($wave['skus'] as $sku) {
            $byName[$sku['name']] = $sku;
        }

        $this->assertSame(5, $byName['Woollen scarf']['quantity'], '3 from WAVE-A plus 2 from WAVE-B');
        $this->assertSame([$refA, $refB], $byName['Woollen scarf']['orders'],
            'the scarf row must name both orders it is for, or a picker cannot split the pile');
        $this->assertSame(4, $byName['Linen wrap']['quantity']);
        $this->assertSame([$refA], $byName['Linen wrap']['orders']);
    }

    /**
     * TENANCY. The order ids come from a query string, so this predicate is the whole of the
     * isolation: `Order` is in no `scoped_models` list, `StoreScope` adds nothing for any
     * principal, and `null_tenant => 'open'` means an unresolved tenant widens rather than narrows.
     */
    public function test_another_stores_order_contributes_nothing_and_is_counted_as_refused(): void
    {
        $mine = $this->orderWith($this->store, [
            ['product_id' => $this->product('Mine')->id, 'name' => 'Mine', 'qty' => 1, 'quantity' => 1],
        ], 'MINE-1');

        [$otherMerchant, $otherStore] = $this->makeTenant();
        $theirs = $this->orderWith($otherStore, [
            ['product_id' => 7777, 'name' => 'THEIR SECRET PRODUCT', 'qty' => 9, 'quantity' => 9],
        ], 'THEIRS-1');

        $wave = PickList::forOrders([$mine->id, $theirs->id], $this->store->id);

        $this->assertSame(['#' . $mine->product_order_id], array_column($wave['orders'], 'reference'),
            'ANOTHER STORE\'S ORDER IS IN THIS MERCHANT\'S PICK LIST.');
        $this->assertSame(1, $wave['units'], 'the foreign order\'s 9 units reached the total');
        $this->assertSame(1, $wave['refused'], 'the foreign id must be COUNTED so a short wave is visible');

        $json = json_encode($wave);
        $this->assertStringNotContainsString('THEIR SECRET PRODUCT', (string) $json);
        $this->assertStringNotContainsString((string) $theirs->product_order_id, (string) $json,
            'the refused id\'s reference leaked; the count is deliberately all the merchant gets');
    }

    /**
     * AND A STORELESS OR JUNK STORE RESOLVES NOTHING rather than matching every order, because
     * `null_tenant => 'open'` means "no tenant resolved" must not widen what is readable.
     */
    public function test_no_store_resolves_no_wave(): void
    {
        $order = $this->orderWith($this->store, [
            ['product_id' => $this->product('Anything')->id, 'name' => 'Anything', 'qty' => 1, 'quantity' => 1],
        ], 'NOSTORE-1');

        foreach ([null, 0, -1, '', 'nonsense', '0'] as $storeId) {
            $wave = PickList::forOrders([$order->id], $storeId);

            $this->assertSame([], $wave['orders'], 'store id ' . var_export($storeId, true) . ' resolved a wave');
            $this->assertSame(0, $wave['units']);
        }
    }

    /**
     * A RETURNED LINE IS NOT ON THE SHELF TO BE FETCHED. It is excluded from the units and counted
     * separately — a different question about the same row from the one a packing slip asks, which
     * prints it with a marker because a slip describes what the parcel held.
     */
    public function test_a_returned_line_is_excluded_from_the_units_and_counted(): void
    {
        $product = $this->product('Returned thing');

        $order = $this->orderWith($this->store, [
            ['product_id' => $product->id, 'name' => 'Kept', 'qty' => 2, 'quantity' => 2],
            ['product_id' => $product->id, 'name' => 'Sent back', 'qty' => 5, 'quantity' => 5, 'return' => 1],
        ], 'RET-1');

        $wave = PickList::forOrders([$order->id], $this->store->id);

        $this->assertSame(2, $wave['units'], 'the returned 5 units were counted as pickable');
        $this->assertSame(1, $wave['distinct']);
        $this->assertSame(1, $wave['returned']);
        $this->assertSame(['Kept'], array_column($wave['skus'], 'name'));
    }

    /**
     * THE ORDERING IS BY CODE THEN NAME, AND CODELESS ROWS GO LAST.
     *
     * Not a walking route, and the document says so in words: nothing in this schema records a bin,
     * shelf or aisle (measured — `products` has no such column, `warehouses` carries only
     * name/code/priority/address, and no table ties an order LINE to a warehouse), so a shortest
     * path cannot be computed from this data and is not claimed. Codeless last because a blank
     * sorts before every code and would put the rows a picker cannot find by label at the top.
     */
    public function test_rows_are_ordered_by_code_then_name_with_codeless_last(): void
    {
        /*
         * DRIVEN THROUGH `product_variants.sku` AND NOT `products.product_code`, DELIBERATELY, AND
         * THE REASON IS A TEST-SUITE ONE RATHER THAN A PREFERENCE. `product_code` is added by the
         * vendored `packages/workdo/ProductBarCode` module, whose migration does not run here, so
         * a case keyed on it can only skip -- and CLAUDE.md records that
         * `.github/known-test-outcomes.json` asserts the skip SET in both directions, so a second
         * conditional skip fails the Feature gate as surely as a failure does. `sku` is declared by
         * the core schema, feeds the SAME `code` field of the SAME line builder
         * (`PackingSlip::variantSkus()` takes precedence over `productCodes()`), and therefore
         * exercises the ordering with no skip and no schema mutation.
         */
        $this->assertTrue(
            Schema::hasColumn('product_variants', 'sku'),
            'product_variants.sku is absent, so this case cannot drive the code ordering at all'
        );

        $parent = $this->product('Ordering parent');

        $zed = $this->variant($parent, 'SKU-Z');
        $alpha = $this->variant($parent, 'SKU-A');

        $order = $this->orderWith($this->store, [
            ['product_id' => $parent->id, 'name' => 'Middle by name, no code', 'qty' => 1, 'quantity' => 1],
            ['product_id' => $parent->id, 'variant_id' => $zed, 'variant_name' => 'Z', 'name' => 'Aaa first by name', 'qty' => 1, 'quantity' => 1],
            ['product_id' => $parent->id, 'variant_id' => $alpha, 'variant_name' => 'A', 'name' => 'Zzz last by name', 'qty' => 1, 'quantity' => 1],
        ], 'ORDERING-1');

        $wave = PickList::forOrders([$order->id], $this->store->id);

        $this->assertSame(
            ['SKU-A', 'SKU-Z', null],
            array_column($wave['skus'], 'code'),
            'the wave is not ordered by code with codeless rows last. Codeless last is the point: '
            . 'a blank sorts BEFORE every code, so a naive sort puts the rows a picker cannot find '
            . 'by label at the top of the walk.'
        );
        /*
         * AND THIS IS WHAT PROVES THE CODE WINS OVER THE NAME, by naming the rows against the
         * grain on purpose: `SKU-A` is on the line called *"Zzz last by name"* and `SKU-Z` on the
         * one called *"Aaa first by name"*, so a name-ordered list and a code-ordered list are in
         * OPPOSITE orders here and only one of them can pass. A fixture whose names and codes
         * agreed would have been satisfied by either rule.
         */
        $this->assertSame(
            ['Zzz last by name', 'Aaa first by name', 'Middle by name, no code'],
            array_column($wave['skus'], 'name'),
            'the rows came out in NAME order, so the code is not the primary key of the walk'
        );
    }

    /**
     * THE CAP, AND IT IS ENFORCED ON THE REQUEST AND NOT ON THE ANSWER: a hand-edited query string
     * naming ten thousand ids must not become a ten-thousand-id `whereIn`.
     */
    public function test_the_wave_is_capped_and_ids_are_parsed_before_the_query(): void
    {
        $ids = range(1, PickList::MAX_ORDERS + 25);

        DB::enableQueryLog();
        DB::flushQueryLog();
        PickList::forOrders($ids, $this->store->id);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotEmpty($log, 'no query ran, so this case cannot see the cap');
        $this->assertLessThanOrEqual(
            PickList::MAX_ORDERS,
            count($log[0]['bindings']) - 1,   // the store id is the other binding
            'the whereIn carried more ids than MAX_ORDERS'
        );
    }

    /** Junk ids are dropped before the query, not coerced by MySQL. */
    public function test_junk_and_duplicate_ids_never_reach_the_query(): void
    {
        $order = $this->orderWith($this->store, [
            ['product_id' => $this->product('Junk test')->id, 'name' => 'Junk test', 'qty' => 1, 'quantity' => 1],
        ], 'JUNK-1');

        $wave = PickList::forOrders(
            [$order->id, $order->id, '  ', 'nonsense', '5abc', -4, 0, null, ['nested'], (object) []],
            $this->store->id
        );

        $this->assertSame(['#' . $order->product_order_id], array_column($wave['orders'], 'reference'));
        $this->assertSame(
            0,
            $wave['refused'],
            'a junk id was counted as a refused ORDER, which would tell a merchant an order of '
            . 'theirs was left out when no such order was ever named'
        );
    }

    /**
     * THE REFERENCE IS THE ONE EVERY OTHER ORDER SURFACE SHOWS, and this case exists because the
     * first draft of `PickList` got it wrong in a way no other assertion could see.
     *
     * `orders` has a `product_order_id`, and `Order::order_detail()` builds the merchant-facing
     * reference as `'#' . $order->product_order_id`. The draft read a column called `order_id`,
     * which does not exist on this schema — so the pick list printed the row's primary key where
     * the packing slip for the same order printed `#ORD-…`, and a picker matching one document
     * against the other would have seen two references for one order. Pinned against
     * `order_detail()`'s own output rather than against a literal, so the two cannot drift apart.
     */
    public function test_the_reference_is_the_one_every_other_order_surface_shows(): void
    {
        $order = $this->orderWith($this->store, [
            ['product_id' => $this->product('Reference test')->id, 'name' => 'Reference test', 'qty' => 1, 'quantity' => 1],
        ], 'REF-1');

        $detail = \App\Models\Order::order_detail($order->id);
        $wave = PickList::forOrders([$order->id], $this->store->id);

        $this->assertSame(
            $detail['order_id'],
            $wave['orders'][0]['reference'],
            'THE PICK LIST NAMES AN ORDER DIFFERENTLY FROM EVERY OTHER ORDER DOCUMENT. '
            . 'Order::order_detail() builds the reference as "#" . product_order_id; a wave '
            . 'document that disagrees cannot be matched against a packing slip by hand.'
        );
        $this->assertSame(
            [$detail['order_id']],
            $wave['skus'][0]['orders'],
            'the SKU row names the order differently from the wave header'
        );
    }

    /**
     * IT CARRIES NO MONEY, by the same definition as `PackingSlip`: the priced document for an
     * order is the receipt. Asserted on the SHAPE and not by eye, so a later convenience key
     * cannot slip a price onto a document a picker carries round a warehouse.
     */
    public function test_the_wave_carries_no_money_key_at_all(): void
    {
        $order = $this->orderWith($this->store, [
            ['product_id' => $this->product('Priced')->id, 'name' => 'Priced', 'qty' => 2, 'quantity' => 2, 'price' => 999],
        ], 'MONEY-1');

        $wave = PickList::forOrders([$order->id], $this->store->id);

        $this->assertSame(
            ['product_id', 'variant_id', 'name', 'variant_name', 'code', 'quantity', 'backorder', 'orders'],
            array_keys($wave['skus'][0]),
            'the SKU row\'s key list changed; a pick list must carry no price, tax, discount or total'
        );

        $json = (string) json_encode($wave);
        foreach (['price', 'total', 'tax', 'discount', '999'] as $money) {
            $this->assertStringNotContainsString($money, $json, "a money key or figure reached the pick list: {$money}");
        }
    }

    /** An id naming no row is refused, and an empty request answers the typed empty shape. */
    public function test_a_missing_order_and_an_empty_request_are_both_honest(): void
    {
        $missing = (int) DB::table('orders')->max('id') + 5000;

        $wave = PickList::forOrders([$missing], $this->store->id);
        $this->assertSame([], $wave['orders']);
        $this->assertSame(1, $wave['refused']);

        $empty = PickList::forOrders([], $this->store->id);
        $this->assertSame([], $empty['orders']);
        $this->assertSame([], $empty['skus']);
        $this->assertSame(0, $empty['units']);
        $this->assertSame(0, $empty['distinct']);
        $this->assertSame(0, $empty['refused'], 'an empty request refused nothing; nobody asked for anything');
    }

    /**
     * THE BARCODE RENDERER, both directions. No package was added — `milon/barcode` was already in
     * `composer.json` — and it must never throw into a document, because `gd` is not guaranteed on
     * every host and `Code128` cannot encode every byte a `product_code` column may hold.
     */
    public function test_the_barcode_renders_a_png_and_refuses_junk_without_throwing(): void
    {
        $png = BarcodeImage::base64For('SKU-SCARF');

        $this->assertIsString($png);
        $this->assertNotSame('', $png);
        $this->assertStringStartsWith(
            'iVBORw0KGgo',
            (string) $png,
            'the barcode is not a base64 PNG, so the document\'s escaped <img src> is wrong'
        );

        foreach ([null, '', '   ', [], (object) [], true, 1.5] as $junk) {
            $this->assertNull(BarcodeImage::base64For($junk), 'junk input produced a barcode: ' . var_export($junk, true));
        }
    }

    /**
     * AND THE PACKAGE REALLY IS A PRE-EXISTING DEPENDENCY. Without this the slice could have added
     * one and nothing would say so — the brief asked for a dependency already in `composer.json`,
     * or a hand-rolled SVG, and which one was done.
     */
    public function test_premise_the_barcode_package_was_already_a_dependency(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true);

        $this->assertArrayHasKey(
            'milon/barcode',
            $composer['require'] ?? [],
            'milon/barcode is not in composer.json require, so this slice either added a package '
            . 'or BarcodeImage is about to fail in production'
        );
    }
}
