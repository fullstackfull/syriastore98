<?php

namespace Tests\Support\Marketing;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * THE `J41` DELIVERED ORDER THAT HAS ALREADY PAID BOTH REWARDS — one fixture, two test files.
 * =================================================================================================
 *
 * Extracted from `ExchangeRewardNeutralityTest` when `GAP-964` gave it a second reader
 * (`ExchangeDifferenceLoyaltyReversalTest`). It is a FIXTURE, so a second copy would be the hazard
 * this project keeps recording about a second copy of a figure: the two files assert opposite things
 * about the same shape — that recording an exchange moves nothing, and that SETTLING its refund
 * direction moves exactly one thing — and a drift between two copies of the shape would make one of
 * those claims quietly meaningless rather than red.
 *
 * EVERY PREMISE IS ASSERTED INSIDE THE FIXTURE, which is the point of it: "the commission did not
 * move" and "the points did not move" are both satisfied by a fixture that never granted either, so
 * the grants are asserted here, once, where neither file can forget them.
 *
 * REQUIRES `Tests\Feature\Security\SecurityTestCase` (for `makeTenant()` and `grantPermission()`)
 * and `RefreshDatabase`.
 */
trait BuildsARewardedDeliveredOrder
{
    /**
     * A DELIVERED, PAID order with one line returned, whose shopper has EARNED POINTS and whose
     * referrer has been PAID A COMMISSION.
     *
     * The order shape is `J41OrderExchangeTest::delivered()`'s, because that is the shape the
     * exchange engine is known to accept and a fixture of my own would be a second answer to
     * "what does a recordable exchange look like": two lines so the return stays PARTIAL (a
     * one-line view is a whole-order return and the engine then adds shipping and tax), 200.00
     * returned, 50.00 untouched, 20.00 delivery, 10.00 tax, `final_price` 280.00 and a
     * `store_order_financials` row carrying the paid-amount bound.
     *
     * @return array{merchant: User, store: mixed, store_id: int, order: Order, returned: Product, replacement: Product, shopper: Customer, referrer: Customer}
     */
    private function deliveredOrderThatPaidBothRewards(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = User::find($merchant->id);
        $this->grantPermission($merchant, 'Manage Order');

        $storeId = (int) $store->id;

        $returned = $this->product($storeId, (int) $merchant->id, 'Returned scarf', 100, 7);
        $replacement = $this->product($storeId, (int) $merchant->id, 'Replacement scarf', 130, 5);
        $other = $this->product($storeId, (int) $merchant->id, 'Untouched hat', 50, 7);

        $referrerCode = random_int(100000, 999999);
        $referrer = $this->customer($storeId, $referrerCode, 0);
        $shopper = $this->customer($storeId, random_int(100000, 999999), $referrerCode);

        $order = new Order();
        $order->store_id = $storeId;
        $order->customer_id = $shopper->id;
        $order->delivered_status = 1;
        $order->payment_type = 'stripe';
        $order->payment_status = 'Paid';
        $order->delivery_price = 20;
        $order->tax_price = 10;
        $order->final_price = 280;
        $order->product_json = json_encode([
            [
                'product_id' => $returned->id, 'variant_id' => 0, 'qty' => 2,
                'final_price' => 200, 'name' => 'Returned scarf', 'return' => 1,
            ],
            [
                'product_id' => $other->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 50, 'name' => 'Untouched hat',
            ],
        ]);
        $order->save();

        $this->assertTrue(
            Schema::hasTable('store_order_financials'),
            'PREMISE FAILED: the GATE F ledger table is missing, so the entitlement bound falls '
            . 'back to `orders.final_price` and the exchange credit measures a different arm.'
        );

        DB::table('store_order_financials')->updateOrInsert(['order_id' => $order->id], [
            'paid_amount' => 280,
            'customer_total' => 280,
            'currency_code' => 'USD',
            'payment_status' => 'paid',
            'updated_at' => now(),
        ]);

        /* THE TWO REWARDS, GRANTED THROUGH THE REAL SERVICES so that "it did not move" is a
           statement about a reward that exists. */
        DB::table('affiliate_settings')->insertOrIgnore([
            'percentage' => 10, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
            'store_id' => $storeId, 'created_by' => $merchant->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(
            28.0,
            ReferralRewards::grantFor(
                DB::table('orders')->where('id', $order->id)->first(),
                $shopper
            ),
            'PREMISE FAILED: no commission was granted, so every "the commission did not move" '
            . 'assertion is satisfied by a balance that was always zero.'
        );

        LoyaltyProgramme::saveFor($storeId, (int) $merchant->id, true, 1.0, 0.01, 100, 50, 90);

        $this->assertSame(
            280.0,
            LoyaltyProgramme::earnForOrder($storeId, (int) $shopper->id, (int) $order->id, 280.0),
            'PREMISE FAILED: the order earned no points.'
        );

        /*
         * THE MERCHANT IS SIGNED IN ON THE `web` GUARD. `OrderPolicy::allow()` falls through to
         * `sameStore()`, which reads `getCurrentStore()` — the DEFAULT guard — so a direct-call
         * test with nobody signed in has every exchange refused as `not_authorised`.
         * `J41OrderExchangeTest`'s own fixture records measuring exactly that.
         */
        $merchant->current_store = $storeId;
        $merchant->save();
        $this->actingAs($merchant->fresh());

        return [
            'merchant' => $merchant->fresh(),
            'store' => $store,
            'store_id' => $storeId,
            'order' => $order,
            'returned' => $returned,
            'replacement' => $replacement,
            'shopper' => $shopper,
            'referrer' => $referrer,
        ];
    }

    /**
     * RECORD AN EXCHANGE **AND LET THE REFUND RAIL GENUINELY SETTLE IT**.
     *
     * `SETTLEMENT_SETTLED` in the refund direction cannot be written by hand: it is reached only
     * through `RefundDriverRegistry`, against a CONFIRMED capture reference the service reads for
     * itself, and `RefundOutcome::settled()` throws without the provider's own reference. So this
     * helper installs both halves — the reference row and a driver through the registry's own
     * binding seam, the one `GatewayRefundRailTest` and `J41OrderExchangeTest` use.
     *
     * **NO OUTBOUND CALL AND NO CREDENTIAL.** The driver is local and answers from
     * {@see FakeExchangeRefundDriver::$answer}. This container has real egress through a proxy, so a
     * provider host and a credential-shaped placeholder in a test would genuinely leave the machine
     * — `CLAUDE.md` records a fabricated bearer token reaching a live payment provider that way.
     *
     * @param  string  $answer  `settled` for a provider confirmation, `pending` for merely accepted
     * @return array{0: string, 1: mixed, 2: string|null} the `record()` triple
     */
    private function settleTheRefundDifference(array $f, string $replacementPrice, string $answer = 'settled'): array
    {
        DB::table(\App\Services\GatewayReference::TABLE)->insert([
            'store_id' => $f['store_id'],
            'gateway' => 'stripe',
            'reference' => 'ch_PROVIDER_CAPTURE_' . $f['order']->id,
            'order_id' => $f['order']->id,
            'capture_state' => \App\Services\GatewayReference::CONFIRMED,
            'bound_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app->bind(
            \App\Services\Payments\Refunds\RefundDriverRegistry::class,
            fn () => new class extends \App\Services\Payments\Refunds\RefundDriverRegistry
            {
                protected function drivers(): array
                {
                    return ['stripe' => FakeExchangeRefundDriver::class];
                }
            }
        );

        FakeExchangeRefundDriver::$answer = $answer;
        FakeExchangeRefundDriver::$seen = [];

        return $this->recordExchange($f, $replacementPrice);
    }

    /** The exchange row this fixture's order produced. @return object|null */
    private function exchangeRowFor(int $orderId)
    {
        return DB::table(OrderExchange::TABLE)->where('original_order_id', $orderId)->first();
    }

    /** @return array<int, object> every adjusting ledger row for one order, oldest first */
    private function adjustmentsOn(int $storeId, int $orderId): array
    {
        return DB::table('loyalty_point_transactions')
            ->where('store_id', $storeId)
            ->where('order_id', $orderId)
            ->where('kind', \App\Support\Loyalty\LoyaltyLedger::ADJUST)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** @return array{0: string, 1: mixed, 2: string|null} */
    private function recordExchange(array $f, string $replacementPrice): array
    {
        return OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => $replacementPrice,
            'units' => 2,
        ], $f['merchant']);
    }

    private function customer(int $storeId, int $code, int $usedCode): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'exch-' . uniqid('', true) . '@example.test',
            'password' => 'x',
            'store_id' => $storeId,
            'created_by' => 1,
            'status' => 1,
            'affiliate_code' => $code,
            'used_affiliate_code' => $usedCode,
            'commission_amount' => 0,
        ]);
    }

    private function product(int $storeId, int $createdBy, string $name, $price, int $stock): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => $price,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => $stock,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => \App\Support\Commerce\BackorderPolicy::NOT_ALLOW,
            'store_id' => $storeId,
            'created_by' => $createdBy,
        ]);
    }

    private function commissionOf(Customer $customer): float
    {
        return (float) DB::table('customers')->where('id', $customer->id)->value('commission_amount');
    }

    /** The whole row, so a column this file does not know about is compared too. */
    private function rawOrder(int $orderId): array
    {
        return (array) DB::table('orders')->where('id', $orderId)->first();
    }
}
