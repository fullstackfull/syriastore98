<?php

namespace Tests\Contract;

use App\Http\Controllers\Api\OrderPickListApiController;
use App\Http\Controllers\OrderPickListController;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\PickList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-008` — THE SHAPE REPO B WILL PARSE FOR A WAVE PICK LIST, FIELD BY FIELD AND TYPE BY TYPE.
 * =================================================================================================
 *
 * `GET api/admin/orders/pick-list` is new, so nothing is installed against it yet — which is exactly
 * when the contract is worth writing down. The admin app reads keys through helpers that do not
 * throw on a missing one, so a server-side rename yields a ZERO or an empty list rather than an
 * error: a picker is handed a blank sheet and nobody is told anything.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS PINNED, AND WHY EACH ONE WOULD BE INVISIBLE WITHOUT THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **`refused` IS PART OF THE CONTRACT, NOT AN EXTRA.** An order id that is not this store's is
 *      absent from the wave, and a picker handed a list silently missing two orders packs the wave
 *      short and finds out at dispatch. It is a COUNT and never the ids: echoing back an id that
 *      belongs to another tenant confirms its existence. Pinned on a response where it has actually
 *      fired, so the case cannot pass on a clean wave — AND pinned as present-with-zero on a clean
 *      one, so it cannot be satisfied by a handler that only sends it when it is non-zero.
 *
 *   2. **`orders` AND `skus` ARE JSON ARRAYS, NEVER OBJECTS.** `ShipmentPayload::forOrder()` measured
 *      the hazard: `json_encode` of a PHP array keyed `'0','1'` emits an ARRAY and one keyed
 *      `'0','2'` emits an OBJECT, so a client would receive two different JSON types from one
 *      endpoint depending on which rows happened to be present. `PickList` re-indexes with
 *      `array_values()` and this pins the result.
 *
 *   3. **THE TYPES.** `units`, `distinct`, `returned`, `refused`, `store_id`, `max_orders` and each
 *      line's `quantity` are JSON INTEGERS; `rtl` and each line's `backorder` are JSON BOOLEANS;
 *      `code` and `variant_name` are STRING-OR-NULL. `result.dart` records 132 of 353 rows red
 *      across 25 of 32 response models from a server sending a type a model did not expect.
 *
 *   4. **NO MONEY IS ON THIS DOCUMENT, AND THAT IS A CONTRACT PROPERTY.** `PickList`'s own
 *      definition: no price, no total, no payment state — the priced document for an order is the
 *      receipt, so no figure here can disagree with the order's own totals. Asserted as the ABSENCE
 *      of those keys, because an additive change that "helpfully" added a price would make this the
 *      second place a merchant reads a total.
 *
 *   5. **THE ENVELOPE IS `status: 1`, AND EVERY REFUSAL IS A 200 WITH `status: 0`.** CLAUDE.md: the
 *      shipped app **forces a logout on any 401**. Driven with a driver's token, which passes
 *      `custom.auth` because the middleware matches the TOKENABLE CLASS.
 *
 * @see \App\Http\Controllers\Api\OrderPickListApiController
 * @see \App\Support\Orders\PickList
 */
class Ord008PickListApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PATH = 'api/admin/orders/pick-list';

    /** The envelope keys, exactly. */
    private const ENVELOPE = [
        'store_id', 'locale', 'rtl', 'logo',
        'orders', 'skus', 'units', 'distinct', 'returned', 'refused', 'max_orders',
    ];

    /** One listed order's keys, exactly. */
    private const ORDER = ['id', 'reference'];

    /** One sku line's keys, exactly — `PickList::forOrders()`'s own, unrenamed. */
    private const LINE = [
        'product_id', 'variant_id', 'name', 'variant_name', 'code', 'quantity', 'backorder', 'orders',
    ];

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $store->default_language = 'en';
        $store->save();

        $this->grantPermission(User::find($merchant->id), OrderPickListApiController::PERMISSION);
        Cache::forget('admin_details');

        return [User::find($merchant->id), $store->fresh()];
    }

    /** See `Ord008PickListApiDoorTest::orderOf()` for why no `product_code` is written. */
    private function orderOf(Store $store, string $name, int $qty, ?int $productId = null): Order
    {
        if ($productId === null) {
            $product = Product::forceCreate([
                'name' => $name,
                'slug' => \Illuminate\Support\Str::slug($name) . '-' . $this->uniqueFixtureRef(),
                'description' => 'x',
                'price' => 10,
                'trending' => 0,
                'status' => 1,
                'variant_product' => 0,
                'track_stock' => 1,
                'product_stock' => 50,
                'stock_status' => 'in_stock',
                'store_id' => $store->id,
                'created_by' => (int) $store->created_by,
            ]);
            (new Product)->flushCache();
            $productId = (int) $product->id;
        }

        return $this->makeOrder($store, [
            'product_id' => (string) $productId,
            'delivered_status' => 4,
            'payment_status' => 'Paid',
            'product_json' => json_encode([[
                'product_id' => $productId,
                'name' => $name,
                'qty' => $qty,
                'quantity' => $qty,
                'price' => 10,
                'orignal_price' => 10,
                'final_price' => 10,
                'variant_id' => null,
                'variant_name' => null,
            ]]),
        ]);
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    /** @param list<int> $ids */
    private function wave(array $ids): string
    {
        return self::PATH . '?' . http_build_query(['orders' => $ids]);
    }

    // =============================================================================================

    public function test_the_envelope_carries_exactly_these_keys(): void
    {
        [$merchant, $store] = $this->tenant();
        $a = $this->orderOf($store, 'Woollen scarf', 3);
        $b = $this->orderOf($store, 'Woollen scarf', 2, (int) $a->product_id);

        $response = $this->bearer($merchant)->getJson($this->wave([(int) $a->id, (int) $b->id]));

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        /* THE TOP LEVEL IS MEASURED TOO. `ApiResponser::success()` merges a meaningless top-level
           `max_price` into EVERY envelope it builds, so it is present here as on every other
           `api/admin/*` success response — asserted so the contract document can say it is not part
           of this contract and be right about what is on the wire. */
        $this->assertEqualsCanonicalizing(
            ['max_price', 'status', 'message', 'data'],
            array_keys($response->json())
        );

        $payload = $response->json('data');

        $this->assertSame(self::ENVELOPE, array_keys($payload));
        $this->assertSame(self::ORDER, array_keys($payload['orders'][0]));
        $this->assertSame(self::LINE, array_keys($payload['skus'][0]));
    }

    public function test_every_field_carries_the_type_the_client_will_parse(): void
    {
        [$merchant, $store] = $this->tenant();
        $order = $this->orderOf($store, 'Woollen scarf', 3);

        $payload = $this->bearer($merchant)->getJson($this->wave([(int) $order->id]))->json('data');

        $this->assertIsInt($payload['store_id']);
        $this->assertIsString($payload['locale']);
        $this->assertIsBool($payload['rtl']);
        $this->assertIsString($payload['logo']);
        $this->assertIsArray($payload['orders']);
        $this->assertIsArray($payload['skus']);
        $this->assertIsInt($payload['units']);
        $this->assertIsInt($payload['distinct']);
        $this->assertIsInt($payload['returned']);
        $this->assertIsInt($payload['refused']);
        $this->assertIsInt($payload['max_orders']);

        $this->assertIsInt($payload['orders'][0]['id']);
        $this->assertIsString($payload['orders'][0]['reference']);

        $line = $payload['skus'][0];
        $this->assertIsInt($line['product_id']);
        $this->assertIsString($line['name']);
        $this->assertIsInt($line['quantity']);
        $this->assertIsBool($line['backorder']);
        $this->assertIsArray($line['orders']);
        /* `code` and `variant_name` are STRING-OR-NULL, and on this schema they are null:
           `products.product_code` is a VENDORED module's column that no migration here declares. */
        $this->assertNull($line['code']);
        $this->assertNull($line['variant_name']);
        $this->assertNull($line['variant_id']);
    }

    /**
     * `orders` AND `skus` ARRIVE AS JSON ARRAYS EVEN WITH ONE ENTRY, never as an object keyed `"0"`.
     *
     * Asserted on the RAW BODY rather than on `json()`, because `json_decode(..., true)` turns a JSON
     * object into a PHP array too and would read clean through exactly the defect this pins.
     */
    public function test_the_two_lists_are_json_arrays_and_not_objects(): void
    {
        [$merchant, $store] = $this->tenant();
        $order = $this->orderOf($store, 'Woollen scarf', 3);

        $body = $this->bearer($merchant)
            ->getJson($this->wave([(int) $order->id]))
            ->getContent();

        $decoded = json_decode((string) $body, false, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded->data->orders, 'orders arrived as a JSON object');
        $this->assertIsArray($decoded->data->skus, 'skus arrived as a JSON object');
    }

    /**
     * `refused` IS PRESENT WITH A ZERO ON A CLEAN WAVE **AND** CARRIES THE MAGNITUDE WHEN IT FIRES.
     *
     * Both directions in one case, so neither half can be satisfied by the other: a handler that
     * only sent the key when it was non-zero would pass the second assertion and fail the first.
     */
    public function test_refused_is_always_present_and_counts_what_was_dropped(): void
    {
        [$merchant, $store] = $this->tenant();
        $mine = $this->orderOf($store, 'Woollen scarf', 3);

        $clean = $this->bearer($merchant)->getJson($this->wave([(int) $mine->id]))->json('data');

        $this->assertArrayHasKey('refused', $clean);
        $this->assertSame(0, $clean['refused']);

        [$other, $otherStore] = $this->makeTenant();
        $otherStore->default_language = 'en';
        $otherStore->save();
        $theirs = $this->orderOf($otherStore->fresh(), 'Their kettle', 7);

        $dirty = $this->bearer(User::find($merchant->id))
            ->getJson($this->wave([(int) $mine->id, (int) $theirs->id]))
            ->json('data');

        $this->assertSame(1, $dirty['refused']);
        $this->assertCount(1, $dirty['orders']);
    }

    /**
     * NO MONEY ON THIS DOCUMENT, ASSERTED AS AN ABSENCE.
     *
     * The priced document for an order is the receipt. A later "helpful" addition of a price here
     * would make this the second place a merchant reads a total, and two documents that can disagree
     * about money is the one failure a picking sheet must not have.
     */
    public function test_no_money_travels_on_the_wave(): void
    {
        [$merchant, $store] = $this->tenant();
        $order = $this->orderOf($store, 'Woollen scarf', 3);

        $payload = $this->bearer($merchant)->getJson($this->wave([(int) $order->id]))->json('data');

        foreach (['price', 'total', 'subtotal', 'payment_status', 'currency', 'amount'] as $money) {
            $this->assertArrayNotHasKey($money, $payload, $money . ' reached the pick list');
            $this->assertArrayNotHasKey($money, $payload['skus'][0], $money . ' reached a sku line');
            $this->assertArrayNotHasKey($money, $payload['orders'][0], $money . ' reached an order');
        }
    }

    /**
     * THE ORDER REFERENCE IS THE ONE EVERY OTHER MERCHANT SURFACE SHOWS.
     *
     * `orders` carries BOTH `order_id` (a plain per-store counter) and `product_order_id` (the
     * reference `Order::order_detail()` prints as `#…`). `PickList` had the wrong one until its own
     * test caught it: the pick list printed `1` where the packing slip for the same order printed
     * `#ORD-7Q2`, so a picker matching one document against the other saw two references for one
     * order. Pinned on the wire as well as in the builder, because a client that re-derived a
     * reference would reintroduce it.
     */
    public function test_the_reference_is_the_one_every_other_order_surface_shows(): void
    {
        [$merchant, $store] = $this->tenant();
        $order = $this->orderOf($store, 'Woollen scarf', 3);

        $printed = (string) Order::withoutGlobalScopes()
            ->where('id', $order->id)
            ->value('product_order_id');

        $this->assertNotSame('', trim($printed), 'the fixture recorded no printed reference');

        $listed = $this->bearer($merchant)
            ->getJson($this->wave([(int) $order->id]))
            ->json('data.orders.0.reference');

        $this->assertSame('#' . $printed, $listed);
    }

    /** `max_orders` IS THE BUILDER'S OWN CAP, so a client can say when a wave was truncated. */
    public function test_the_cap_on_the_wire_is_the_builders_own(): void
    {
        [$merchant, $store] = $this->tenant();
        $order = $this->orderOf($store, 'Woollen scarf', 3);

        $this->assertSame(
            PickList::MAX_ORDERS,
            $this->bearer($merchant)->getJson($this->wave([(int) $order->id]))->json('data.max_orders')
        );
    }

    /**
     * EVERY REFUSAL IS A 200 WITH `status: 0`, AND NEVER A 401 — driven with a DRIVER's token, which
     * passes `custom.auth` because the middleware matches the TOKENABLE CLASS.
     */
    public function test_a_refusal_is_a_200_carrying_status_zero(): void
    {
        [$merchant, $store] = $this->tenant();
        $order = $this->orderOf($store, 'Woollen scarf', 3);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver ' . $this->uniqueFixtureRef(),
            'email' => 'wavecontractdriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);

        $response = $this->bearer($driver)
            ->getJson($this->wave([(int) $order->id]) . '&store_id=' . $store->id);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'));
        $this->assertSame(OrderPickListController::REFUSED_NOT_AUTHORISED, $response->json('message'));
    }

    /**
     * AN EMPTY WAVE IS A REFUSAL WHOSE `data` STILL CARRIES `refused`, so the app can say WHY the
     * sheet is blank rather than drawing an empty one.
     */
    public function test_an_empty_wave_refuses_and_still_reports_the_count(): void
    {
        [$merchant, $store] = $this->tenant();

        [$other, $otherStore] = $this->makeTenant();
        $otherStore->default_language = 'en';
        $otherStore->save();
        $theirs = $this->orderOf($otherStore->fresh(), 'Their kettle', 7);

        $response = $this->bearer(User::find($merchant->id))
            ->getJson($this->wave([(int) $theirs->id]));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(OrderPickListController::REFUSED_NO_ORDERS, $response->json('message'));
        $this->assertSame(['refused'], array_keys($response->json('data')));
        $this->assertSame(1, $response->json('data.refused'));
    }

    /** A MISSING TOKEN IS STILL `custom.auth`'s 401 — the family contract every sibling route has. */
    public function test_a_missing_token_is_the_familys_own_401_and_nothing_else(): void
    {
        $this->getJson(self::PATH . '?orders[]=1')->assertStatus(401);
    }
}
