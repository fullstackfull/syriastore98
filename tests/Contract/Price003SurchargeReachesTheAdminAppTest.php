<?php

namespace Tests\Contract;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\Catalogue\CustomisationOrderLine;
use App\Support\Catalogue\CustomisationSurcharge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-003` — WHAT A PERSONALISATION COST REACHES THE SHIPPED ADMIN APP, AND AN ORDINARY LINE
 * DOES NOT CHANGE SHAPE.
 * ==============================================================================================
 *
 * `GET api/admin/vieworder` -> `Api\DashboardController::ViewOrder()` -> `Order::order_detail()`
 * is the one door the Flutter admin app opens for a single order, and
 * `lib/view/screen/order_screen/order_detail_screen.dart` now prints the surcharge beside each
 * answer. This file is the contract between those two halves.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THIS NEEDED A CONTRACT CASE AT ALL, which is a finding and not a formality
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Before this file, **no Contract test mentioned `customisation` in any spelling.** The key has
 * been on this payload since `PRD-003`, the merchant web screen reads it, and the Contract suite —
 * which IS the Flutter admin API contract — said nothing about it. So the shape the app decodes was
 * pinned by the app's own Dart tests and by nothing on the server side: exactly the arrangement
 * where a server change that drops a key passes every gate and breaks a client that cannot be
 * redeployed alongside it.
 *
 * `Order::order_detail()` makes that risk concrete rather than theoretical. Both of its branches
 * REPLACE each line with a fixed list of keys, so anything `orders.product_json` carries and that
 * list does not name is dropped silently — which is how `availability` was shipped, read by two
 * merchant surfaces, and carried by none of them for the whole life of the feature (the method's
 * own docblock records it). `customisation` survives only because a `foreach` names it. A future
 * rebuild of that method would drop the surcharge the same way, and the failure would be
 * invisible: a line with no charge renders identically to a line whose charge was lost.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THE TWO DIRECTIONS, because only the pair is a contract
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * (1) A line that RECORDED a charge carries it, under the exact key the app reads, as the exact
 *     2-decimal string the basket charged. Not a float: `CustomisationSurcharge` sums in integer
 *     cents and publishes a string, and a client that parses `7.5` and prints `7.5` on a receipt
 *     has already lost.
 *
 * (2) A line that recorded NO personalisation comes back with NO `customisation` key — byte for
 *     byte what it was before this feature, which is every order on any live installation. The
 *     app's `OrderCustomisationLine.on()` treats absence and an empty list alike, so this is not
 *     about crashing the client; it is about the payload not growing a key for every line of every
 *     order ever placed. `order_detail()`'s `isset()` guard is what makes that true and this case
 *     is what stops it being "simplified" to an unconditional `=> null`.
 *
 * AND A THIRD THAT IS NOT A DIRECTION BUT A DATE: a personalisation recorded BEFORE the column
 * existed carries no `surcharge` key inside its entry, and the door still answers 200. Nothing
 * backfills `orders.product_json`, and nothing should — a historical order's bill is what the
 * customer paid. The reader defaults the absence to `'0.00'`, which is asserted here against the
 * real wire bytes rather than against a hand-built array.
 */
class Price003SurchargeReachesTheAdminAppTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * One order whose single line carries exactly the `customisation` entries given.
     *
     * `$entries` is written onto `product_json` directly rather than driven through the cart,
     * because this file is about the WIRE and not about the recording — `CartCustomisationLine`
     * and `ProductCustomisations::put()` are covered by their own unit cases and by
     * `PersonalisedPurchaseJourneyTest`, which drives a real purchase end to end. Passing `null`
     * omits the key entirely, which is the pre-feature shape.
     */
    private function orderCarrying($store, ?array $entries): Order
    {
        $product = Product::forceCreate([
            'name' => 'p003-' . uniqid(), 'slug' => 'p003-' . uniqid(),
            'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        $line = [
            'product_id' => $product->id,
            'name' => $product->name,
            'quantity' => 1,
            'price' => 100,
            'variant_id' => 0,
        ];

        if ($entries !== null) {
            $line[CustomisationOrderLine::KEY] = $entries;
        }

        return Order::create([
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'order_date' => now(),
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => json_encode([$line]),
            'product_id' => (string) $product->id,
            'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 107.5,
            'payment_type' => 'cod', 'payment_status' => 'paid', 'delivered_status' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function viewOrder($merchant, $store, Order $order)
    {
        $token = User::find($merchant->id)->createToken('auth_token')->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id);
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenantThatMayReadOrders(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        return [$merchant, $store];
    }

    /** The payload's line array, with the premise that it really is the order detail. */
    private function lineOf($response): array
    {
        $this->assertSame(200, $response->getStatusCode(),
            'vieworder answered ' . $response->getStatusCode() . '. The shipped Flutter admin app '
            . 'force-logs-out on any 401, so a new refusal here is a user-visible regression. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(1, $response->json('status'),
            'vieworder answered {status: 0}: ' . json_encode($response->json('message')));

        $payload = (array) $response->json('data');

        $this->assertArrayHasKey('order_id', $payload,
            'the payload does not carry the order reference, so what is asserted below may not be '
            . 'the order detail at all.');
        $this->assertArrayHasKey('product', $payload,
            'the payload carries no line array, so there is nothing to read a personalisation off.');

        $lines = (array) $payload['product'];

        $this->assertCount(1, $lines, 'the fixture writes exactly one line.');

        return (array) $lines[0];
    }

    // =============================================================================================
    //  (1) THE AMOUNT TRAVELS
    // =============================================================================================

    public function test_a_personalised_line_carries_the_amount_the_basket_charged(): void
    {
        [$merchant, $store] = $this->tenantThatMayReadOrders();

        $order = $this->orderCarrying($store, [[
            'label' => 'Engraving',
            'type' => 'text',
            'value' => 'For Dad',
            'file_path' => '',
            CustomisationSurcharge::KEY => '7.50',
        ]]);

        $line = $this->lineOf($this->viewOrder($merchant, $store, $order));

        $this->assertArrayHasKey(CustomisationOrderLine::KEY, $line,
            'the personalisation did not reach the admin app at all. `Order::order_detail()` '
            . 'replaces each line with a fixed key list; `customisation` survives only because a '
            . '`foreach` names it, and `availability` is the key that did not.');

        $entries = (array) $line[CustomisationOrderLine::KEY];

        $this->assertCount(1, $entries);
        $this->assertSame('Engraving', $entries[0]['label']);
        $this->assertSame('For Dad', $entries[0]['value']);

        $this->assertArrayHasKey(CustomisationSurcharge::KEY, $entries[0],
            'the entry reached the app without its charge, so the merchant is told what to engrave '
            . 'and not what the customer paid for it.');

        /*
         * A STRING, AND THE EXACT ONE. `assertSame` and not `assertEquals`: `'7.50' == 7.5` is
         * true in PHP and false in Dart, and the app's `OrderCustomisationLine` reads this value
         * as a `String`. A server that started publishing `7.5` would pass a loose comparison here
         * and print `+7.5` on the merchant's screen.
         */
        $this->assertSame('7.50', $entries[0][CustomisationSurcharge::KEY],
            'the charge is not the 2-decimal string the basket recorded. `CustomisationSurcharge` '
            . 'sums in integer cents and publishes a string precisely so that no float reaches a '
            . 'client. WHAT THIS CAN CATCH IS THE PASS-THROUGH CHANGING SHAPE, and the claim that '
            . 'it catches a re-derivation was corrected after the independent review of this slice '
            . 'said so: `Order::order_detail()` copies this key VERBATIM, so there is no derivation '
            . 'on this path to catch. A reformatter, a decode/encode round trip that casts, or a '
            . 'second writer of the key are what it guards.');

        /* And the reader the merchant web screen uses agrees with the wire, read off the wire. */
        $this->assertSame('7.50', CustomisationOrderLine::surchargeOn($line),
            'the shared reader disagrees with the payload it was handed, so the web screen and the '
            . 'app would print different amounts for one order.');
    }

    // =============================================================================================
    //  (2) AN ORDINARY LINE DOES NOT CHANGE SHAPE
    // =============================================================================================

    public function test_a_line_with_no_personalisation_carries_no_customisation_key(): void
    {
        [$merchant, $store] = $this->tenantThatMayReadOrders();

        $line = $this->lineOf($this->viewOrder(
            $merchant,
            $store,
            $this->orderCarrying($store, null)
        ));

        $this->assertArrayNotHasKey(CustomisationOrderLine::KEY, $line,
            'an un-personalised line grew a `customisation` key. That is every line of every order '
            . 'on a live installation: `order_detail()` sets it only when the stored line has it, '
            . 'and an unconditional default here would change the payload for all of them.');

        $this->assertArrayNotHasKey(CustomisationSurcharge::KEY, $line,
            'the surcharge leaked onto the LINE rather than staying inside its entries. The amount '
            . 'is per answer, not per line; a line-level key would be a second place to read money '
            . 'from and the two would drift.');

        /* The reader answers the absence without being handed a default. */
        $this->assertSame(
            CustomisationSurcharge::NONE,
            CustomisationOrderLine::surchargeOn($line),
            'an un-personalised line did not read as no charge.'
        );
    }

    // =============================================================================================
    //  (3) AND AN ORDER PLACED BEFORE THE COLUMN EXISTED
    // =============================================================================================

    public function test_a_personalisation_recorded_before_the_charge_existed_still_answers(): void
    {
        [$merchant, $store] = $this->tenantThatMayReadOrders();

        /* Exactly the four keys `CartCustomisationLine` wrote before `PRICE-003`. */
        $order = $this->orderCarrying($store, [[
            'label' => 'Engraving',
            'type' => 'text',
            'value' => 'For Mum',
            'file_path' => '',
        ]]);

        $line = $this->lineOf($this->viewOrder($merchant, $store, $order));
        $entries = (array) $line[CustomisationOrderLine::KEY];

        $this->assertArrayNotHasKey(CustomisationSurcharge::KEY, $entries[0],
            'a historical entry grew a charge key on the wire. Nothing backfills '
            . '`orders.product_json` and nothing should: a past order\'s bill is what the customer '
            . 'actually paid, so the absence is the record and not a gap to fill.');

        $this->assertSame('For Mum', $entries[0]['value'],
            'the historical entry did not survive the trip, which is the regression this whole '
            . 'file exists to catch.');

        $this->assertSame(
            CustomisationSurcharge::NONE,
            CustomisationOrderLine::surchargeOn($line),
            'a historical personalisation read as something other than no charge, so an old order '
            . 'would show a surcharge nobody was billed.'
        );
    }
}
