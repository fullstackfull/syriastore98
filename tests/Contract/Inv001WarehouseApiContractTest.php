<?php

namespace Tests\Contract;

use App\Http\Controllers\WarehouseController;
use App\Models\DeliveryBoy;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\WarehouseInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-001` / `INV-002` — THE SHAPE REPO B WILL PARSE FOR A WAREHOUSE, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/warehouses` and `GET api/admin/warehouses/stock` are new, so nothing is installed
 * against them yet — and that is exactly when the contract is worth writing down. The admin app reads
 * keys through helpers that do not throw on a missing one: a server-side rename yields a FALSE, a
 * ZERO or a NULL rather than an error, so a merchant is shown a warehouse holding nothing when it
 * holds forty and nobody is told anything.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS PINNED, AND WHY EACH ONE WOULD BE INVISIBLE WITHOUT THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **`installed` IS PART OF THE CONTRACT, NOT AN EXTRA, AND IT TRAVELS ON THE REFUSAL TOO.** The
 *      warehouse migration is development-and-test only until an owner runs it, so the dimension is
 *      ABSENT on a production installation and both doors then refuse with the installation's own
 *      sentence. An app that received a bare `status: 0` could not tell "you may not see this" from
 *      "this server has no warehouses", and an app that received an empty list would tell a merchant
 *      they have configured none. Three facts, one envelope — pinned on all three.
 *
 *   2. **`quantity` AND `available` ARE TWO FIELDS BECAUSE THEY ARE TWO NUMBERS.** They differ
 *      EXACTLY when a warehouse is over-committed: the service clamps availability at zero and keeps
 *      the negative recorded figure. An app given one key for both would either hide a deficit or
 *      claim the units are sellable. Pinned on a row where the two DISAGREE, so the case cannot pass
 *      on a healthy warehouse.
 *
 *   3. **`total` IS INT-OR-NULL AND NULL IS A REAL ANSWER.** `totalFor()` returns null for a row the
 *      engine can neither allocate to nor source from. `0` would be a count where there is none, and
 *      a client casting null to 0 would print "nothing in stock" for a product whose figure the
 *      server declined to give.
 *
 *   4. **THE TYPES.** `is_default`, `is_active` and `variant_product` are JSON BOOLEANS; `id`,
 *      `priority`, `quantity`, `available`, `stock`, `page`, `per_page`, `total` and `last_page` are
 *      JSON INTEGERS; `code`, `address` and `sku` are STRING-OR-NULL. `result.dart` records the
 *      measurement behind this: 132 of 353 rows red across 25 of 32 response models from a server
 *      sending a type the model did not expect — and `"0"` is TRUTHY in both languages.
 *
 *   5. **`warehouses`, `products`, `breakdown` AND `variants` ARE JSON ARRAYS AND NEVER OBJECTS.**
 *      `ShipmentPayload::forOrder()` measured that hazard: a PHP array keyed `'0','2'` emits an
 *      OBJECT and one keyed `'0','1'` emits an array, so one endpoint handed a client two different
 *      JSON types and the Dart `as List` cast threw on the second.
 *
 *   6. **THE REFUSAL IS A 200 WITH `status: 0` AND NEVER A 401.** CLAUDE.md: the shipped app FORCES A
 *      LOGOUT on any 401, so *"the refusal is not a 401"* is a contract property and not an
 *      implementation detail. Driven with a driver's token, which passes `custom.auth` because the
 *      middleware matches the TOKENABLE CLASS.
 *
 *   7. **NO MONEY TRAVELS IN EITHER DOOR'S `data`**, pinned as an ABSENCE. These answer *where is
 *      it*, and a price arriving beside a stock figure is a second place a client could read a price
 *      from. **THIS CLAIM READ *"ON EITHER DOOR"* UNTIL AN INDEPENDENT REVIEW MEASURED THE RAW BODY
 *      AND FOUND `max_price`.** It is not this door's: `ApiResponser::success()` defaults the
 *      parameter to `0` and then tests it with `isset()`, which is true for `0`, so **every success
 *      envelope on this whole API carries `"max_price":0`** — the door cannot omit it without
 *      changing a trait 100+ handlers share. The value is a constant zero and discloses nothing, and
 *      the assertion was always scoped to `data`, so what was wrong was the SENTENCE and not the
 *      test. Both are now asserted: the five money spellings are absent from the whole raw body, and
 *      the platform's own `max_price` is pinned AT the envelope with its constant, so a day when it
 *      starts carrying a real figure is a red test rather than a silent second price source.
 *
 * @see \App\Http\Controllers\Api\WarehouseApiController
 * @see \App\Services\WarehouseInventory
 */
class Inv001WarehouseApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_URI = '/api/admin/warehouses';

    private const STOCK_URI = '/api/admin/warehouses/stock';

    /** The list envelope's keys, exactly. A new one is additive; a RENAMED one empties a screen. */
    private const LIST_ENVELOPE = ['store_id', 'installed', 'warehouses', 'default_warehouse_id'];

    /** One warehouse's keys, exactly. */
    private const WAREHOUSE = ['id', 'name', 'code', 'is_default', 'is_active', 'priority', 'address'];

    /** The stock envelope's keys, exactly. */
    private const STOCK_ENVELOPE = [
        'store_id', 'installed', 'warehouses', 'products', 'page', 'per_page', 'total', 'last_page',
    ];

    /** One product's keys, exactly. */
    private const PRODUCT = ['id', 'name', 'sku', 'variant_product', 'total', 'breakdown', 'variants'];

    /** One breakdown row's keys, exactly. */
    private const ALLOCATION = ['warehouse_id', 'name', 'is_default', 'is_active', 'quantity', 'available'];

    /** One variant's keys, exactly. */
    private const VARIANT = ['id', 'label', 'stock', 'breakdown'];

    /** `INV-001`/`INV-003`, 2026-12-15: the two WRITE doors. `{product}` is a path segment. */
    private const ALLOCATE_URI = '/api/admin/warehouses/stock/';

    private const TRANSFER_URI = '/api/admin/warehouses/transfer/';

    /** `INV-001` PLACE CRUD, 2026-12-18: create is the bare path; rename/remove take `{warehouse}`. */
    private const CREATE_URI = '/api/admin/warehouses';

    private const PLACE_URI = '/api/admin/warehouses/';

    /**
     * THE WRITE SUCCESS ENVELOPE'S KEYS, EXACTLY, AND IT IS ONE SHAPE FOR BOTH DOORS.
     *
     * A phone has nowhere to be redirected, so where the web twin sends the merchant back to a
     * screen that re-renders, these doors hand back the post-write state and the app repaints from
     * it. One shape rather than two because the app has one repaint path: a SET and a MOVE both
     * answer "here is where the units are now", and a client that had to branch on which door it
     * called would be reading the envelope's shape instead of its fields.
     */
    private const WRITE_ENVELOPE = [
        'store_id', 'installed', 'product_id', 'variant_id', 'total', 'breakdown', 'warehouses',
        'default_warehouse_id',
    ];

    /** A refusal from either write door carries the service's own constant beside the sentence. */
    private const REFUSAL_ENVELOPE = ['outcome'];

    /** @return array{merchant: User, store: Store, default: int, named: int} */
    private function scenario(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), WarehouseController::PERMISSION);
        Cache::forget('admin_details');

        /* The FIRST warehouse a store creates becomes its DEFAULT, and the default's figure is the
           derived remainder, so a figure can only be saved against the second. */
        $default = WarehouseInventory::createWarehouse((int) $store->id, ['name' => 'Main store']);
        $named = WarehouseInventory::createWarehouse((int) $store->id, [
            'name' => 'Aleppo depot',
            'code' => 'ALP',
            'address' => 'Aleppo, Syria',
        ]);

        return [
            'merchant' => User::find($merchant->id),
            'store' => $store,
            'default' => (int) $default,
            'named' => (int) $named,
        ];
    }

    public function test_the_list_envelope_carries_exactly_these_keys(): void
    {
        $f = $this->scenario();

        $response = $this->bearer($f['merchant'])
            ->getJson(self::LIST_URI . '?store_id=' . $f['store']->id);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame(self::LIST_ENVELOPE, array_keys($payload));
        $this->assertSame(self::WAREHOUSE, array_keys($payload['warehouses'][0]));
    }

    public function test_the_list_types_are_the_ones_the_app_casts(): void
    {
        $f = $this->scenario();

        $payload = $this->bearer($f['merchant'])
            ->getJson(self::LIST_URI . '?store_id=' . $f['store']->id)
            ->json('data');

        $this->assertIsInt($payload['store_id']);
        $this->assertIsBool($payload['installed']);
        $this->assertIsInt($payload['default_warehouse_id']);

        $rows = collect($payload['warehouses'])->keyBy('id');

        $this->assertIsInt($rows[$f['named']]['id']);
        $this->assertIsString($rows[$f['named']]['name']);
        $this->assertIsString($rows[$f['named']]['code']);
        $this->assertIsBool($rows[$f['named']]['is_default']);
        $this->assertIsBool($rows[$f['named']]['is_active']);
        $this->assertIsInt($rows[$f['named']]['priority']);
        $this->assertIsString($rows[$f['named']]['address']);

        /* THE DEFAULT IS THE ONE WHOSE FLAG IS TRUE, and exactly one is. A client offering an
           allocation against it would be offering a refusal. */
        $this->assertTrue($rows[$f['default']]['is_default']);
        $this->assertFalse($rows[$f['named']]['is_default']);
        $this->assertSame($f['default'], $payload['default_warehouse_id']);
    }

    public function test_a_warehouse_with_no_code_or_address_sends_null_and_not_an_empty_string(): void
    {
        $f = $this->scenario();

        $bare = WarehouseInventory::createWarehouse((int) $f['store']->id, ['name' => 'Bare']);

        $rows = collect(
            $this->bearer($f['merchant'])
                ->getJson(self::LIST_URI . '?store_id=' . $f['store']->id)
                ->json('data.warehouses')
        )->keyBy('id');

        /* NULL AND NOT `''`. A Dart model that prints `code ?? '—'` shows the dash for null and an
           invisible blank for the empty string, so the two render differently on a phone. */
        $this->assertNull($rows[(int) $bare]['code']);
        $this->assertNull($rows[(int) $bare]['address']);
    }

    public function test_the_stock_envelope_carries_exactly_these_keys(): void
    {
        $f = $this->scenario();
        $this->makeProduct($f['store'], 'Aleppo Soap', 10);

        $response = $this->bearer($f['merchant'])
            ->getJson(self::STOCK_URI . '?store_id=' . $f['store']->id);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame(self::STOCK_ENVELOPE, array_keys($payload));
        $this->assertSame(self::PRODUCT, array_keys($payload['products'][0]));
        $this->assertSame(self::ALLOCATION, array_keys($payload['products'][0]['breakdown'][0]));

        /* THE WAREHOUSE BLOCK IS THE *SAME* SHAPE AS THE LIST DOOR'S, asserted against that door's
           own constant rather than a second list: one client model parses both responses, and a
           second list is a second thing to keep in step. */
        $this->assertSame(self::WAREHOUSE, array_keys($payload['warehouses'][0]));
    }

    public function test_the_stock_types_and_the_pagination_figures(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Aleppo Soap', 10);
        WarehouseInventory::allocate(
            (int) $f['store']->id, $f['named'], (int) $product->id, WarehouseInventory::NO_VARIANT, 6
        );

        $payload = $this->bearer($f['merchant'])
            ->getJson(self::STOCK_URI . '?store_id=' . $f['store']->id)
            ->json('data');

        $this->assertIsInt($payload['page']);
        $this->assertIsInt($payload['per_page']);
        $this->assertIsInt($payload['total']);
        $this->assertIsInt($payload['last_page']);
        $this->assertSame(1, $payload['page']);
        $this->assertSame(1, $payload['total']);

        $row = $payload['products'][0];

        $this->assertIsInt($row['id']);
        $this->assertIsString($row['name']);
        $this->assertIsBool($row['variant_product']);
        $this->assertIsInt($row['total']);

        $cells = collect($row['breakdown'])->keyBy('warehouse_id');

        $this->assertIsInt($cells[$f['named']]['warehouse_id']);
        $this->assertIsString($cells[$f['named']]['name']);
        $this->assertIsBool($cells[$f['named']]['is_default']);
        $this->assertIsBool($cells[$f['named']]['is_active']);
        $this->assertIsInt($cells[$f['named']]['quantity']);
        $this->assertIsInt($cells[$f['named']]['available']);
        $this->assertSame(6, $cells[$f['named']]['quantity']);
    }

    public function test_recorded_and_sellable_are_two_fields_because_they_are_two_numbers(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Aleppo Soap', 10);

        /*
         * AN OVER-COMMITTED WAREHOUSE, written raw because the service refuses to SAVE a negative —
         * which is correct for the write door and is exactly why this row has to be crafted to test
         * the READ. A negative figure is a state a real installation reaches through sourcing, not
         * through the form.
         */
        DB::table(WarehouseInventory::ALLOCATIONS)->insert([
            'store_id' => $f['store']->id,
            'warehouse_id' => $f['named'],
            'product_id' => $product->id,
            'variant_id' => WarehouseInventory::NO_VARIANT,
            'quantity' => -2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cells = collect(
            $this->bearer($f['merchant'])
                ->getJson(self::STOCK_URI . '?store_id=' . $f['store']->id)
                ->json('data.products.0.breakdown')
        )->keyBy('warehouse_id');

        /* THE TWO DISAGREE HERE, which is the whole point: a client with one key for both either
           hides the deficit or claims the units are sellable. */
        $this->assertSame(-2, $cells[$f['named']]['quantity']);
        $this->assertSame(0, $cells[$f['named']]['available']);
    }

    /**
     * `total` IS AN INTEGER ON EVERY ROW THIS DOOR CAN PRODUCE — MEASURED, NOT ASSUMED.
     *
     * This case was first written to prove `total` could arrive NULL, and the attempt FAILED at the
     * fixture: `products.product_stock` is **NOT NULL** under the suite's schema, so the row the
     * claim needed cannot exist. Reading {@see WarehouseInventory::totalFor()} then settles it —
     * it answers null in exactly three situations, and this door reaches none of them:
     *
     *   * `$storeId <= 0` or `$productId <= 0` — the door has resolved a store and is iterating real
     *     rows, so neither can happen;
     *   * `products.product_stock` is NULL — forbidden by the column;
     *   * the product is not this store's — removed by the handler's own `where('store_id', ...)`,
     *     which is the whole tenancy control for this list.
     *
     * So the honest contract is the ONE THE SERVER CAN KEEP: an integer, always. The client still
     * parses null without crashing ({@see \App\Http\Controllers\Api\WarehouseApiController}'s
     * Dart twin keeps `int?`), because defending against a server that changes is not the same claim
     * as a server that sends it — and this is the better place for that distinction to be recorded
     * than a case that would have had to drop its own premise to pass.
     *
     * IT IS NOT UNCONDITIONAL. The column's nullability is the load-bearing half, and CLAUDE.md's own
     * warning applies: the migrations are not the schema, and SQLite's affinity hides real MySQL
     * defects. If `product_stock` ever becomes nullable, this case goes red and says so, which is the
     * outcome to want.
     */
    public function test_every_listed_product_carries_an_integer_total(): void
    {
        $f = $this->scenario();
        $this->makeProduct($f['store'], 'Aleppo Soap', 10);
        $this->makeProduct($f['store'], 'Damascus Rose', 0);

        $rows = $this->bearer($f['merchant'])
            ->getJson(self::STOCK_URI . '?store_id=' . $f['store']->id)
            ->json('data.products');

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $this->assertIsInt($row['total'], $row['name'] . "'s total is not an integer.");
        }

        /* AND THE PREMISE THE PARAGRAPH ABOVE RESTS ON, asserted rather than believed. */
        $column = collect(\Illuminate\Support\Facades\DB::select('pragma table_info(products)'))
            ->firstWhere('name', 'product_stock');

        $this->assertNotNull($column, 'PREMISE: `products` has a `product_stock` column at all.');
        $this->assertSame(
            1,
            (int) $column->notnull,
            'PREMISE: `products.product_stock` is NOT NULL, which is why `total` cannot arrive null '
            . 'on this door. If that column became nullable, the contract above is no longer the one '
            . 'the server keeps.'
        );
    }

    public function test_a_variant_block_carries_exactly_these_keys(): void
    {
        $f = $this->scenario();

        $product = $this->makeProduct($f['store'], 'Aleppo Soap', 10);
        $product->variant_product = 1;
        $product->save();

        $variantId = DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'store_id' => $f['store']->id,
            'variant' => 'Large / Olive',
            'sku' => 'SKU-LO',
            'price' => 10,
            'stock' => 4,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        WarehouseInventory::allocate((int) $f['store']->id, $f['named'], (int) $product->id, (int) $variantId, 3);

        $row = $this->bearer($f['merchant'])
            ->getJson(self::STOCK_URI . '?store_id=' . $f['store']->id)
            ->json('data.products.0');

        $this->assertSame(self::VARIANT, array_keys($row['variants'][0]));
        $this->assertIsInt($row['variants'][0]['id']);
        $this->assertIsString($row['variants'][0]['label']);
        $this->assertIsInt($row['variants'][0]['stock']);
        $this->assertSame(self::ALLOCATION, array_keys($row['variants'][0]['breakdown'][0]));

        /* A VARIANT ROW WITH NEITHER A LABEL NOR A SKU IS STILL A THING THAT SELLS, so the label
           falls back to `#id` rather than arriving blank. */
        $bare = DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'store_id' => $f['store']->id,
            'variant' => '',
            /* `''` AND NOT NULL: `product_variants.sku` is NOT NULL under the suite's schema, so the
               real shape of "this row names nothing" is two empty strings, which is exactly the row
               the service's `#id` fallback exists for. */
            'sku' => '',
            'price' => 10,
            'stock' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $labels = collect(
            $this->bearer($f['merchant'])
                ->getJson(self::STOCK_URI . '?store_id=' . $f['store']->id)
                ->json('data.products.0.variants')
        )->pluck('label')->all();

        $this->assertContains('#' . $bare, $labels);
    }

    public function test_a_simple_product_sends_an_empty_variant_list_and_not_a_null(): void
    {
        $f = $this->scenario();
        $this->makeProduct($f['store'], 'Aleppo Soap', 10);

        $row = $this->bearer($f['merchant'])
            ->getJson(self::STOCK_URI . '?store_id=' . $f['store']->id)
            ->json('data.products.0');

        $this->assertFalse($row['variant_product']);
        $this->assertSame([], $row['variants']);
    }

    public function test_every_list_is_a_json_array_and_never_a_json_object(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Aleppo Soap', 10);
        $this->makeProduct($f['store'], 'Damascus Rose', 4);
        WarehouseInventory::allocate(
            (int) $f['store']->id, $f['named'], (int) $product->id, WarehouseInventory::NO_VARIANT, 6
        );

        $raw = $this->bearer($f['merchant'])
            ->getJson(self::STOCK_URI . '?store_id=' . $f['store']->id)
            ->getContent();

        /*
         * ASSERTED ON THE RAW JSON, because `json()` decodes an object and an array to the same PHP
         * array and the distinction this guards is invisible after decoding. A PHP array keyed
         * `'0','2'` emits an OBJECT and one keyed `'0','1'` emits an array — one endpoint handed a
         * client two different JSON types, and the Dart `as List` cast throws on the second.
         */
        $this->assertStringContainsString('"products":[', $raw);
        $this->assertStringContainsString('"warehouses":[', $raw);
        $this->assertStringContainsString('"breakdown":[', $raw);
        $this->assertStringContainsString('"variants":[', $raw);

        $list = $this->bearer($f['merchant'])
            ->getJson(self::LIST_URI . '?store_id=' . $f['store']->id)
            ->getContent();

        $this->assertStringContainsString('"warehouses":[', $list);
    }

    public function test_no_money_travels_on_either_door(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Aleppo Soap', 10);
        WarehouseInventory::allocate(
            (int) $f['store']->id, $f['named'], (int) $product->id, WarehouseInventory::NO_VARIANT, 6
        );

        foreach ([self::LIST_URI, self::STOCK_URI] as $uri) {
            $payload = $this->bearer($f['merchant'])
                ->getJson($uri . '?store_id=' . $f['store']->id)
                ->json('data');

            $flat = json_encode($payload);

            /* PINNED AS AN ABSENCE. These doors answer *where is it*; a price beside a stock figure
               is a second place a client could read a price from, and the priced document for a
               product is the product itself. */
            foreach (['"price"', '"sale_price"', '"cost_price"', '"total_price"', '"currency"'] as $money) {
                $this->assertStringNotContainsString($money, (string) $flat, $uri . ' carries ' . $money);
            }

            /*
             * AND THE SAME ABSENCE OVER THE WHOLE RAW BODY, not only `data` — the scope this case
             * carried alone until a review pointed out that the docblock claimed the wider one. A
             * money key added to the ENVELOPE by a handler would have been invisible above.
             */
            $raw = (string) $this->bearer($f['merchant'])
                ->getJson($uri . '?store_id=' . $f['store']->id)
                ->getContent();

            foreach (['"price"', '"sale_price"', '"cost_price"', '"total_price"', '"currency"'] as $money) {
                $this->assertStringNotContainsString(
                    $money,
                    $raw,
                    $uri . ' carries ' . $money . ' somewhere outside data'
                );
            }

            /*
             * THE ONE MONEY-SHAPED KEY THAT IS THERE, PINNED WITH ITS CONSTANT RATHER THAN HIDDEN.
             * `ApiResponser::success()` defaults `$max_price` to `0` and gates it on `isset()`, which
             * `0` satisfies, so every success envelope on this API carries it — a platform property,
             * not this door's. Asserting the VALUE is what makes it safe to leave: the day a handler
             * starts putting a real figure there, a client would have a second place to read a price
             * from, and this goes red instead.
             */
            $envelope = $this->bearer($f['merchant'])
                ->getJson($uri . '?store_id=' . $f['store']->id)
                ->json();

            $this->assertSame(
                0,
                $envelope['max_price'] ?? null,
                $uri . ': max_price is the trait\'s constant zero, or this door has acquired a price'
            );
        }
    }

    public function test_a_refusal_is_a_two_hundred_with_status_zero_and_never_a_four_oh_one(): void
    {
        $f = $this->scenario();

        /* A DRIVER'S TOKEN PASSES `custom.auth` — the middleware matches the TOKENABLE CLASS — and is
           then refused by the gate. The shipped app FORCES A LOGOUT on any 401, so a new 401 on a
           path a client calls is a user-visible regression. */
        $driver = DeliveryBoy::withoutGlobalScopes()->create([
            'name' => 'Warehouse Driver',
            'email' => 'warehousecontract' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $f['store']->id,
            'created_by' => $f['merchant']->id,
        ]);

        foreach ([self::LIST_URI, self::STOCK_URI] as $uri) {
            $response = $this->bearer($driver)->getJson($uri . '?store_id=' . $f['store']->id);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri);
            $this->assertIsString($response->json('message'), $uri);
            $this->assertNotSame('', trim((string) $response->json('message')), $uri
                . ': a refusal with no sentence is a screen with nothing to show.');
        }
    }

    public function test_the_not_installed_refusal_carries_the_flag_so_the_app_can_tell_it_apart(): void
    {
        $f = $this->scenario();

        /*
         * THE DIMENSION'S OWN TABLES DROPPED, which is what a production installation looks like
         * until an owner runs the migration. The whole point of the flag: `status: 0` with
         * `installed: false` is "this server has no warehouses", `status: 1` with an empty list is
         * "you have configured none", and a bare `status: 0` is "you may not see this". Three facts,
         * one envelope.
         */
        \Illuminate\Support\Facades\Schema::drop(WarehouseInventory::ALLOCATIONS);
        \Illuminate\Support\Facades\Schema::drop(WarehouseInventory::WAREHOUSES);

        $this->assertFalse(WarehouseInventory::available(), 'PREMISE: the tables are really gone.');

        foreach ([self::LIST_URI, self::STOCK_URI] as $uri) {
            $response = $this->bearer($f['merchant'])->getJson($uri . '?store_id=' . $f['store']->id);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri);
            $this->assertFalse($response->json('data.installed'), $uri);
            $this->assertSame(
                WarehouseController::REFUSED_NOT_INSTALLED,
                $response->json('message'),
                $uri . ': the sentence must be the installation\'s own, the same one both web screens '
                . 'print, so the browser and the phone describe one server the same way.'
            );
        }
    }

    // ---- the write doors -----------------------------------------------------------------

    /**
     * BOTH WRITE DOORS ANSWER ONE ENVELOPE, AND THESE ARE ITS KEYS.
     *
     * Asserted as a SET EQUALITY in both directions, which is the only form that catches the two
     * failures that matter: a key the app reads disappearing, and a key arriving that nobody
     * declared. An added key is additive and safe; a RENAMED one empties a screen.
     */
    public function test_both_write_doors_answer_the_same_envelope_keys(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Olive soap', 100);
        $second = WarehouseInventory::createWarehouse((int) $f['store']->id, ['name' => 'Homs depot']);

        $allocate = $this->bearer($f['merchant'])->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $f['store']->id,
            ['warehouse_id' => $f['named'], 'quantity' => 30]
        );

        $transfer = $this->bearer($f['merchant'])->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $f['store']->id,
            ['from_warehouse_id' => $f['named'], 'to_warehouse_id' => $second, 'quantity' => 5]
        );

        foreach (['allocate' => $allocate, 'transfer' => $transfer] as $door => $response) {
            $response->assertStatus(200);
            $this->assertSame(1, $response->json('status'), $door . ' refused the scenario');

            $keys = array_keys((array) $response->json('data'));
            sort($keys);
            $expected = self::WRITE_ENVELOPE;
            sort($expected);

            $this->assertSame($expected, $keys, $door . "'s envelope is not the declared shape");
        }
    }

    /**
     * THE TYPES THE APP CASTS, ON THE WRITE ENVELOPE.
     *
     * `total` is the one nullable field and it is nullable on purpose: `totalFor()` answers null for
     * a product it has no figure for, and `0` would be a count where there is none. Everything else
     * is a definite type, because a client that has to test for null before every repaint will stop
     * testing somewhere.
     */
    public function test_the_write_types_are_the_ones_the_app_casts(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Olive soap', 100);

        $response = $this->bearer($f['merchant'])->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $f['store']->id,
            ['warehouse_id' => $f['named'], 'quantity' => 30]
        );

        $response->assertStatus(200);

        $this->assertIsInt($response->json('data.store_id'));
        $this->assertTrue($response->json('data.installed'));
        $this->assertIsInt($response->json('data.product_id'));
        $this->assertIsInt($response->json('data.variant_id'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.default_warehouse_id'));
        $this->assertIsArray($response->json('data.breakdown'));
        $this->assertIsArray($response->json('data.warehouses'));

        /* The two lists are the SAME shapes the read doors send, so one model class serves both and
           the app cannot come to parse a warehouse two ways. */
        foreach ((array) $response->json('data.warehouses') as $warehouse) {
            $this->assertSame(self::WAREHOUSE, array_keys((array) $warehouse));
        }

        foreach ((array) $response->json('data.breakdown') as $row) {
            $this->assertSame(self::ALLOCATION, array_keys((array) $row));
        }
    }

    /**
     * THE BREAKDOWN IN A WRITE'S ANSWER SUMS TO THE TOTAL, which is the invariant the app repaints.
     *
     * The default's figure is DERIVED (`total − Σ explicit`), so this is the one arithmetic a client
     * could get wrong by adding the figures itself — and the reason the server sends the derived row
     * rather than leaving the app to compute it.
     */
    public function test_a_write_answers_a_breakdown_that_sums_to_the_total(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Olive soap', 100);

        $response = $this->bearer($f['merchant'])->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $f['store']->id,
            ['warehouse_id' => $f['named'], 'quantity' => 30]
        );

        $response->assertStatus(200);

        $rows = (array) $response->json('data.breakdown');
        $this->assertNotSame([], $rows, 'a store with warehouses answered no breakdown');
        $this->assertSame(
            (int) $response->json('data.total'),
            array_sum(array_column($rows, 'quantity')),
            'the figures the app is about to print do not add up to the total beside them'
        );

        $derived = collect($rows)->firstWhere('is_default', true);
        $this->assertNotNull($derived, 'the derived row is absent, so the app must invent it');
        $this->assertSame(70, $derived['quantity']);
    }

    /**
     * A WRITE REFUSAL CARRIES THE SERVICE'S CONSTANT AS WELL AS THE SENTENCE, AND IS NEVER A 401.
     *
     * **THE CONSTANT IS THE PROTOCOL AND THE SENTENCE IS FOR THE MERCHANT.** The segment tier door
     * paid for this lesson: its first Flutter half wrote the sentence into a field no view read, so
     * five different refusals all printed one generic *"could not save"*. A client branching on
     * translated prose breaks the first time it is read in Arabic.
     */
    public function test_a_write_refusal_names_its_reason_in_a_field_and_in_a_sentence(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Olive soap', 10);

        foreach ([
            /* The DEFAULT holds the derived remainder, so a figure cannot be set against it. */
            WarehouseInventory::REFUSED_DEFAULT_WAREHOUSE => [
                'warehouse_id' => $f['default'], 'quantity' => 1,
            ],
            WarehouseInventory::REFUSED_BEYOND_TOTAL => [
                'warehouse_id' => $f['named'], 'quantity' => 11,
            ],
            WarehouseInventory::REFUSED_NEGATIVE => [
                'warehouse_id' => $f['named'], 'quantity' => -1,
            ],
            WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE => [
                'warehouse_id' => 999999, 'quantity' => 1,
            ],
        ] as $outcome => $body) {
            $response = $this->bearer($f['merchant'])->postJson(
                self::ALLOCATE_URI . $product->id . '?store_id=' . $f['store']->id,
                $body
            );

            $response->assertStatus(200, $outcome . ' answered something other than 200');
            $this->assertSame(0, $response->json('status'), $outcome);
            $this->assertSame(
                self::REFUSAL_ENVELOPE,
                array_keys((array) $response->json('data')),
                $outcome . ': the refusal payload is not the declared shape'
            );
            $this->assertSame($outcome, $response->json('data.outcome'), $outcome);
            $this->assertIsString($response->json('message'), $outcome);
            $this->assertNotSame(
                '',
                trim((string) $response->json('message')),
                $outcome . ': a refusal with no sentence is a screen with nothing to show'
            );
        }
    }

    /**
     * EVERY REFUSAL SENTENCE ON THESE DOORS IS DIFFERENT FROM EVERY OTHER.
     *
     * Four facts — your shelf is full, that is not a warehouse of yours, the default is derived, a
     * figure cannot be negative — reaching the merchant as one sentence is the collapse CLAUDE.md
     * warns about: a refusal asserted without its reason is satisfied by any refusal, including a
     * crash. Measured as a set so that two of them merging cannot pass.
     */
    /**
     * THE REFUSAL REACHES AN ARABIC MERCHANT IN ARABIC, AND THE MACHINE VALUE DOES NOT MOVE WITH IT.
     *
     * THE PREMISE IS ASSERTED AND NOT ASSUMED, because the whole fix is a no-op without it: api
     * routes run the `api` middleware group and `SetLocate` is appended to `web` only, so `__()` on
     * this API resolves against `config('app.locale')`. That is `en` here, so an English sentence
     * out of `WarehouseController` IS the translation key -- which is what lets the API translate
     * it per caller without touching the web twin. If a deployment ever sets `APP_LOCALE=ar` this
     * case says so rather than passing for the wrong reason.
     *
     * BOTH SOURCES ARE DRIVEN, in the resolver's own order: `?lang=` is a DEVICE choice the server
     * cannot know (a merchant whose phone is Arabic while `users.language` still says `en`), and
     * `users.language` is the stored preference. `INV-002`'s stock-hold door makes the same two
     * assertions for the same reason, and both now call ONE resolver.
     *
     * AND THE HALF A CLIENT DEPENDS ON: `data.outcome` is unchanged in both languages. A localised
     * enum would be a release the app could not read -- it switches on that value -- so the pair
     * "sentence moved, outcome did not" is the contract, not either half alone.
     */
    public function test_a_write_refusal_answers_in_the_merchants_own_language(): void
    {
        $this->assertSame(
            'en',
            config('app.locale'),
            'the application locale is not English, so the English sentences are no longer the keys'
        );

        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Olive soap', 10);

        $english = $this->bearer($f['merchant'])->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $f['store']->id,
            ['warehouse_id' => 999999, 'quantity' => 1]
        );

        /* THE DEVICE'S CHOICE, which the merchant's column knows nothing about. */
        $byQuery = $this->bearer($f['merchant'])->postJson(
            self::ALLOCATE_URI . $product->id . '?store_id=' . $f['store']->id . '&lang=ar',
            ['warehouse_id' => 999999, 'quantity' => 1]
        );

        /* THE STORED PREFERENCE, with no `lang` on the request at all. */
        User::where('id', $f['merchant']->id)->update(['language' => 'ar']);
        Cache::forget('admin_details');
        (new User)->flushCache();

        $byColumn = $this->bearer($f['merchant'])->postJson(
            self::TRANSFER_URI . $product->id . '?store_id=' . $f['store']->id,
            ['from_warehouse_id' => 999999, 'to_warehouse_id' => $f['named'], 'quantity' => 1]
        );

        foreach (['lang query' => $byQuery, 'users.language' => $byColumn] as $label => $arabic) {
            $arabic->assertStatus(200, $label);
            $this->assertSame(0, $arabic->json('status'), $label);
            $this->assertSame(
                WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE,
                $arabic->json('data.outcome'),
                $label . ': the machine value moved with the language, so the app cannot read it'
            );
            $this->assertNotSame(
                $english->json('message'),
                $arabic->json('message'),
                $label . ': the sentence came back in English, so an Arabic merchant reads English'
            );
            $this->assertSame(
                trans('Warehouse not found.', [], 'ar'),
                $arabic->json('message'),
                $label . ': the sentence is not the Arabic this installation ships for it'
            );
        }
    }

    public function test_the_write_refusal_sentences_are_all_distinct(): void
    {
        $sentences = [];

        foreach ([
            WarehouseInventory::REFUSED_BEYOND_TOTAL,
            WarehouseInventory::REFUSED_DEFAULT_WAREHOUSE,
            WarehouseInventory::REFUSED_NEGATIVE,
            WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE,
            WarehouseInventory::REFUSED_FOREIGN_PRODUCT,
            WarehouseInventory::REFUSED_UNAVAILABLE,
        ] as $outcome) {
            $sentences[$outcome] = WarehouseController::allocationRefusal($outcome);
        }

        foreach ([
            WarehouseInventory::REFUSED_SAME_WAREHOUSE,
            WarehouseInventory::REFUSED_BEYOND_HELD,
        ] as $outcome) {
            $sentences[$outcome] = WarehouseController::transferRefusal($outcome);
        }

        $this->assertCount(
            count($sentences),
            array_unique($sentences),
            'two warehouse refusals print the same sentence, so the merchant cannot tell them apart: '
            . json_encode($sentences)
        );

        foreach ($sentences as $outcome => $sentence) {
            $this->assertNotSame('', trim($sentence), $outcome . ' has no sentence');
        }
    }

    /**
     * NO MONEY TRAVELS IN EITHER WRITE DOOR'S `data` EITHER.
     *
     * The same claim the read doors carry, and scoped the same way for the same measured reason:
     * `ApiResponser::success()` defaults `$max_price = 0` and gates it on `isset()`, which `0`
     * satisfies, so EVERY success envelope on this API carries `max_price: 0`. The claim is about
     * `data`, and the envelope's own constant is pinned rather than asserted absent.
     */
    public function test_no_money_travels_in_either_write_doors_data(): void
    {
        $f = $this->scenario();
        $product = $this->makeProduct($f['store'], 'Olive soap', 100);
        $second = WarehouseInventory::createWarehouse((int) $f['store']->id, ['name' => 'Homs depot']);

        foreach ([
            self::ALLOCATE_URI . $product->id => ['warehouse_id' => $f['named'], 'quantity' => 30],
            self::TRANSFER_URI . $product->id => [
                'from_warehouse_id' => $f['named'], 'to_warehouse_id' => $second, 'quantity' => 5,
            ],
        ] as $uri => $body) {
            $response = $this->bearer($f['merchant'])
                ->postJson($uri . '?store_id=' . $f['store']->id, $body);

            $response->assertStatus(200);
            $this->assertSame(1, $response->json('status'), $uri);

            $data = json_encode($response->json('data'));

            foreach (['price', 'sale_price', 'cost_price', 'currency', 'amount'] as $money) {
                $this->assertStringNotContainsString(
                    $money,
                    (string) $data,
                    $uri . ": a stock door is answering with money (`{$money}`), and merchant cost is "
                    . 'confidential under PRICE-006'
                );
            }

            $envelope = (array) $response->json();
            $this->assertSame(
                0,
                $envelope['max_price'] ?? null,
                $uri . ': `ApiResponser::success()` no longer puts a constant 0 here, so this claim '
                . 'needs re-measuring rather than re-asserting'
            );
        }
    }

    // ---- the place-CRUD write doors -------------------------------------------------------

    /**
     * CREATE / RENAME / REMOVE A WAREHOUSE ALL ANSWER THE *LIST* ENVELOPE, AND THESE ARE ITS KEYS.
     *
     * A phone has nowhere to be redirected, so each place write hands back the post-write warehouse
     * LIST — the SAME shape the GET list door sends ({@see LIST_ENVELOPE}, {@see WAREHOUSE}), so one
     * client model parses the read and all three writes and a RENAMED key empties the screen on every
     * one of them at once. Asserted as a set equality so a key arriving that nobody declared fails too.
     */
    public function test_the_place_write_doors_answer_the_list_envelope(): void
    {
        $f = $this->scenario();

        $create = $this->bearer($f['merchant'])->postJson(
            self::CREATE_URI . '?store_id=' . $f['store']->id,
            ['name' => 'Homs depot', 'code' => 'HMS', 'address' => 'Homs, Syria', 'priority' => 2]
        );
        $create->assertStatus(200);
        $this->assertSame(1, $create->json('status'), 'the create was refused');

        $newId = collect($create->json('data.warehouses'))->firstWhere('name', 'Homs depot')['id'];

        $rename = $this->bearer($f['merchant'])->postJson(
            self::PLACE_URI . $newId . '?store_id=' . $f['store']->id,
            ['name' => 'Homs main', 'is_active' => true]
        );
        $rename->assertStatus(200);
        $this->assertSame(1, $rename->json('status'), 'the rename was refused');

        $remove = $this->bearer($f['merchant'])->deleteJson(
            self::PLACE_URI . $newId . '?store_id=' . $f['store']->id
        );
        $remove->assertStatus(200);
        $this->assertSame(1, $remove->json('status'), 'the remove was refused');

        foreach (['create' => $create, 'rename' => $rename, 'remove' => $remove] as $door => $response) {
            $payload = (array) $response->json('data');
            $this->assertSame(self::LIST_ENVELOPE, array_keys($payload), $door . "'s envelope drifted");
            $this->assertIsInt($payload['store_id'], $door);
            $this->assertIsBool($payload['installed'], $door);
            $this->assertIsArray($payload['warehouses'], $door);

            foreach ($payload['warehouses'] as $warehouse) {
                $this->assertSame(self::WAREHOUSE, array_keys((array) $warehouse), $door . ' warehouse row');
            }
        }
    }

    /**
     * A PLACE-WRITE REFUSAL IS A 200 WITH `status: 0`, NEVER A 401, AND CARRIES A SENTENCE TO SHOW.
     *
     * Each place refusal is a translatable sentence (the field rules, the locked default, "not
     * found"); there is no machine `outcome` field, because unlike the stock doors the app shows the
     * sentence and does not branch on the reason. A blank name is the reach-the-validator case; a
     * driver's token is the gate case, and it must not be a 401 — the shipped app force-logs-out on
     * one.
     */
    public function test_a_place_write_refusal_is_a_two_hundred_with_a_sentence_and_never_a_four_oh_one(): void
    {
        $f = $this->scenario();

        /*
         * THE DRIVER (GATE) CASE RUNS FIRST, AND THE GUARDS ARE RESET BETWEEN THE TWO — the CLAUDE.md
         * `web`-guard trap, which bites a CONTRACT test precisely because it drives two principals in
         * one method. `auth()->login()` on a session guard PERSISTS across requests within a single
         * test, so a merchant (`web`) request left `auth('web')` holding that merchant, and the
         * driver's own request — which logs into `deliveryboy` and never touches `web` — then read the
         * stale merchant and was admitted. In production each request is its own process, so `web` is
         * null for a driver; the door is safe and this ordering makes the test measure that rather
         * than a leak. `forgetGuards()` after each request makes the isolation explicit, not merely
         * ordering-dependent.
         */
        $driver = DeliveryBoy::withoutGlobalScopes()->create([
            'name' => 'Warehouse Driver',
            'email' => 'warehouseplace' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $f['store']->id,
            'created_by' => $f['merchant']->id,
        ]);

        $this->app['auth']->forgetGuards();

        $byDriver = $this->bearer($driver)->postJson(
            self::CREATE_URI . '?store_id=' . $f['store']->id,
            ['name' => 'Planted']
        );
        $byDriver->assertStatus(200);
        $this->assertSame(0, $byDriver->json('status'), 'a driver token created a warehouse');
        $this->assertIsString($byDriver->json('message'));
        $this->assertNotSame('', trim((string) $byDriver->json('message')),
            'a refusal with no sentence is a screen with nothing to show');

        $this->app['auth']->forgetGuards();

        $blankName = $this->bearer($f['merchant'])->postJson(
            self::CREATE_URI . '?store_id=' . $f['store']->id,
            ['name' => '   ']
        );
        $blankName->assertStatus(200);
        $this->assertSame(0, $blankName->json('status'), 'a blank name was accepted');
        $this->assertSame(
            WarehouseController::REFUSED_WAREHOUSE_NAME_REQUIRED,
            $blankName->json('message'),
            'a blank name did not get the name-required sentence'
        );
    }

    /**
     * NO MONEY TRAVELS IN A PLACE WRITE'S `data`, AND THE ENVELOPE'S `max_price` IS THE TRAIT'S ZERO.
     *
     * The same claim and the same scoping the read and stock-write doors carry:
     * `ApiResponser::success()` defaults `$max_price = 0` and gates it on `isset()`, so every success
     * envelope on this API carries `max_price: 0`. A warehouse-place answer is about WHERE a place is,
     * not what anything costs.
     */
    public function test_no_money_travels_on_a_place_write(): void
    {
        $f = $this->scenario();

        $response = $this->bearer($f['merchant'])->postJson(
            self::CREATE_URI . '?store_id=' . $f['store']->id,
            ['name' => 'Latakia depot', 'code' => 'LTK']
        );
        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $data = (string) json_encode($response->json('data'));

        foreach (['"price"', '"sale_price"', '"cost_price"', '"total_price"', '"currency"'] as $money) {
            $this->assertStringNotContainsString($money, $data, 'a place write carries ' . $money);
        }

        $envelope = (array) $response->json();
        $this->assertSame(
            0,
            $envelope['max_price'] ?? null,
            'max_price is the trait\'s constant zero, or a place door has acquired a price'
        );
    }

    private function makeProduct(Store $store, string $name, ?int $stock): Product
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

        return $product;
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
