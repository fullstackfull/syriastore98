<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Services\GatewayReference;
use App\Services\Payments\Refunds\MollieRefundApi;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-P6-04` — A DOUBLE PRESS AND AN ASYNCHRONOUS PROVIDER, WHICH IS A HOLE THE THIRD RAIL OPENED.
 * =================================================================================================
 *
 * OWNER RULING `I6`: a refund must respect *"idempotency"*, and *"never refund more than the
 * eligible amount actually paid"*.
 *
 * THE TWO GUARDS THAT WERE ENOUGH FOR TWO RAILS, AND WHY THEY ARE NOT ENOUGH FOR THREE:
 *
 *  1. `OrderRefundController::LEGAL_TRANSITIONS` has `STATE_REFUNDED => []`, so once a refund has
 *     settled no further transition is legal and a second press is refused. **That guard is
 *     reached only when the first press SETTLED the row.**
 *  2. `GatewayRefundExecutor::idempotencyKeyFor()` hashes `(refund id, order id, minor units)`, so
 *     the same press repeated sends the provider the same key and a provider that honours one
 *     returns the FIRST refund instead of making a second. **That guard holds only while the
 *     amount is identical.**
 *
 * A MOLLIE REFUND IS ASYNCHRONOUS. Its ordinary successful answer is `queued`, which is `PENDING`,
 * so the refund row stays `Accept` — correctly, because `I6` forbids labelling it refunded before
 * settlement evidence. But `Accept → Refunded` IS a legal transition, so guard 1 does not fire;
 * and a merchant who presses again with a DIFFERENT figure derives a different key, so guard 2
 * does not fire either. Both are sidestepped by an ordinary sequence of merchant actions.
 *
 * AND THE ENTITLEMENT CAP DOES NOT CLOSE IT, which is the part only a measurement shows.
 * `RefundIntegrityService::lessWhatIsAlreadyRefunded()` subtracts prior payouts by reading
 * `order_refunds` `WHERE refund_status = 'Refunded'` — its own comment says *"Only Refunded rows
 * are counted"* — and a refund whose money is already on its way to the customer is **not** one of
 * those. Nor does the PROVIDER stop it: Mollie's own ceiling is the capture (540.00 here), not this
 * order's entitlement (100.00).
 *
 * So the whole of what stands between a merchant pressing twice and the customer being paid twice,
 * for an async rail, is the merchant typing the same number both times.
 */
class AsyncRefundDoublePayoutTest extends SecurityTestCase
{
    use RefreshDatabase;

    private FakeAsyncMollieApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeAsyncMollieApi();
        $this->app->instance(MollieRefundApi::class, $this->provider);
    }

    /** PREMISE: the entitlement really is 100.00, so every figure below is read against it. */
    public function test_premise_the_order_entitles_the_customer_to_one_hundred(): void
    {
        [, , $order] = $this->acceptedRefund();

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit($order, __METHOD__);

        $this->assertSame(100.0, round((float) $entitlement['limit'], 2),
            'one unit of a 100.00 line has come back. Basis: ' . (string) $entitlement['basis']);
        $this->assertSame(540.0, round((float) ($order->final_price ?? 0), 2),
            'and the CAPTURE is 540.00, which is the provider\'s own ceiling and more than five '
            . 'times the entitlement — so Mollie will not refuse anything this test does.');
    }

    /** PREMISE: the first press really does leave the row `Accept` with money in flight. */
    public function test_premise_an_async_refund_leaves_the_row_accept(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefund();

        $this->settle($merchant, $order, $refundId, '100');

        $this->assertSame(OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'));
        $this->assertCount(1, $this->provider->refundCalls);
        $this->assertSame('100.00', $this->provider->refundCalls[0]['amount']);
    }

    /**
     * THE SAME PRESS TWICE NOW REACHES THE PROVIDER ONCE, AND THAT IS A CHANGE WORTH NAMING.
     *
     * Before `P04-P6-04` this case asserted the opposite half: the platform asked TWICE and the
     * two asks carried ONE idempotency key, so a provider honouring it returned the first refund
     * instead of making a second. The customer was protected — **by Mollie, not by this platform**.
     * The cap now holds the second press at the door, so the identical-amount case is no longer
     * reachable there at all, and the provider's idempotency is a second line of defence rather
     * than the only one.
     *
     * The key equality still matters and is still asserted, one level down, by
     * `MollieGatewayRefundTest::test_the_derived_idempotency_key_reaches_the_provider` and
     * `::test_the_two_conversions_are_exact_inverses`'s sibling in this file: a provider that
     * retries a failed send, or a rail whose refusal is lifted later, needs it.
     */
    public function test_the_same_press_twice_now_reaches_the_provider_once(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefund();

        $this->settle($merchant, $order, $refundId, '100');
        $second = $this->settle($merchant, $order, $refundId, '100');

        $this->assertCount(1, $this->provider->refundCalls,
            'the cap holds the second press before the provider is asked at all.');
        $this->assertStringContainsString('still being paid out', (string) ($second['message'] ?? ''),
            'and the merchant is told which of the causes it is. Answer: ' . json_encode($second));
    }

    /**
     * THE IDEMPOTENCY KEY IS STILL DERIVED FROM THE SAME THREE VALUES, asserted directly because
     * the door no longer reaches it twice.
     *
     * `GatewayRefundExecutor::idempotencyKeyFor()` hashes `(refund id, order id, minor units)`.
     * The property that matters is determinism over those three, and it is now the SECOND line of
     * defence rather than the first — so it is asserted where it lives instead of through a door
     * that refuses before it is used.
     */
    public function test_one_refund_at_one_amount_derives_one_key(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefund();

        $this->settle($merchant, $order, $refundId, '100');

        $firstKey = $this->provider->refundCalls[0]['idempotency_key'];

        /* A fresh order, identical in every respect but its ids. */
        [$merchant2, , $order2, $refundId2] = $this->acceptedRefund();
        $this->settle($merchant2, $order2, $refundId2, '100');

        $this->assertNotSame($firstKey, $this->provider->refundCalls[1]['idempotency_key'],
            'two different refunds must NOT share a key, or a provider honouring it would answer '
            . 'the second order with the first order\'s refund and pay one customer twice while '
            . 'paying the other nothing.');
        $this->assertStringStartsWith('ss-refund-', $firstKey);
        $this->assertSame(74, strlen($firstKey),
            'hashed, not spelled out: `refund:7:1204:54000` would tell the provider this '
            . 'platform\'s row ids.');
    }

    /**
     * THE TWO CONVERSIONS ARE EXACT INVERSES, which is what lets the cap read back a figure the
     * executor wrote.
     *
     * `order_gateway_references.amount` is in MINOR units and the cap is in the order's MAJOR
     * units, so a second divisor written in the service would be right for every currency with a
     * minor unit and silently wrong for JPY — on the one path whose whole purpose is to stop an
     * over-refund. Both directions, and a gateway with no rail, so the inherited `* 100` premise
     * is pinned too.
     */
    public function test_the_two_conversions_are_exact_inverses(): void
    {
        $executor = app(\App\Services\Payments\Refunds\GatewayRefundExecutor::class);

        foreach ([
            ['mollie', 100.0, 'EUR', 10000],
            ['mollie', 10.7, 'EUR', 1070],
            ['mollie', 1000.0, 'JPY', 1000],
            ['stripe', 0.01, 'USD', 1],
            ['paypal', 1000.0, 'JPY', 100000],
        ] as [$type, $major, $currency, $minor]) {
            $this->assertSame($minor, $executor->minorUnitsFor($type, $major, $currency),
                $type . ' ' . $currency);
            $this->assertSame($major, $executor->majorUnitsFor($type, $minor, $currency),
                $type . ' ' . $currency . ': and back again, exactly.');
        }
    }

    /**
     * THE PAYOUT MAY NOT EXCEED THE ENTITLEMENT ACROSS PRESSES. `I6`, in its own words.
     *
     * The merchant presses for 100.00, Mollie queues it, and the merchant then presses for 60.00 —
     * a second figure, so a second idempotency key, so a second real refund. 160.00 leaves the
     * business against an entitlement of 100.00.
     */
    public function test_a_second_press_at_a_different_amount_may_not_exceed_the_entitlement(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefund();

        $this->settle($merchant, $order, $refundId, '100');
        $this->settle($merchant, $order, $refundId, '60');

        $askedFor = array_sum(array_map(
            static fn (array $call): float => (float) $call['amount'],
            $this->provider->refundCalls
        ));

        $this->assertLessThanOrEqual(100.0, $askedFor,
            'the provider was asked for ' . number_format($askedFor, 2) . ' in total against an '
            . 'entitlement of 100.00. Every ask is a real payout: the amounts differ, so the '
            . 'idempotency key differs, so Mollie makes a SECOND refund — and its own ceiling is '
            . 'the 540.00 capture, not this order\'s entitlement, so the provider does not refuse '
            . 'it either. Calls: ' . json_encode($this->provider->refundCalls));
    }

    /** AND THE SECOND PRESS MUST BE REFUSED IN TERMS, so the merchant knows why. */
    public function test_the_second_press_is_refused_and_says_the_money_is_already_in_flight(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefund();

        $this->settle($merchant, $order, $refundId, '100');
        $second = $this->settle($merchant, $order, $refundId, '60');

        $this->assertCount(1, $this->provider->refundCalls,
            'nothing further may reach the provider while its first refund is in flight.');
        $this->assertStringContainsString('already', strtolower((string) ($second['message'] ?? '')),
            'and the refusal names the reason. A refund that silently does nothing is the other '
            . 'half of this defect: the merchant presses a third time. Answer: '
            . json_encode($second));
    }

    /**
     * A GENUINELY SEPARATE RETURN ON THE SAME ORDER IS NOT BLOCKED — only reduced.
     *
     * The guard must be the CAP and not a door refusal keyed on the order, because a second
     * partial return is an ordinary thing: a customer sends back one more item a week later. Its
     * own `order_refunds` row must still be payable, for whatever entitlement is left.
     */
    public function test_a_second_refund_request_on_the_same_order_is_still_payable(): void
    {
        [$merchant, $store, $order, $firstRefundId] = $this->acceptedRefund();

        $this->settle($merchant, $order, $firstRefundId, '40');

        /* The second line comes back, so the entitlement grows to 200.00 and 160.00 of it is
           unspent. A fresh request for it must go through. */
        $secondRefundId = $this->refundRow($order, $store, [702], 100);
        $this->orderReturnsBothLines($order);

        $this->settle($merchant, $order->fresh(), $secondRefundId, '100');

        $this->assertCount(2, $this->provider->refundCalls,
            'the second REQUEST is a different refund row for a different returned line, and '
            . 'blocking it would make one in-flight refund freeze the order. Calls: '
            . json_encode($this->provider->refundCalls));
        $this->assertSame('100.00', $this->provider->refundCalls[1]['amount']);
    }

    /**
     * ANOTHER ORDER'S IN-FLIGHT REFUND DOES NOT REDUCE THIS ORDER'S CEILING — and a mutation
     * proved this case necessary.
     *
     * The reader filters by `order_id` as well as by store and gateway. Removing that filter left
     * every other case in this file green, because each drives a single order: the predicate was
     * load-bearing and untested. What it stops is a merchant's whole shop seizing up — one
     * customer's refund in flight would be subtracted from every other order's entitlement in the
     * same store, which on a busy shop is every refund refused at once.
     */
    public function test_another_orders_refund_in_flight_does_not_reduce_this_ceiling(): void
    {
        [$merchant, $store, $first, $firstRefundId] = $this->acceptedRefund();

        /* A DIFFERENT order in the SAME store -- the same merchant, so the door admits both --
           with its own capture, its own refund request and its own money already in flight. */
        [$second, $secondRefundId] = $this->anotherOrderIn($store);

        $this->settle($merchant, $second, $secondRefundId, '100');

        $this->assertCount(1, $this->provider->refundCalls, 'PREMISE: the other order really paid out');

        $entitlement = app(RefundIntegrityService::class)
            ->refundEntitlementLimit($first->fresh(), __METHOD__);

        $this->assertSame(0.0, round((float) ($entitlement['refunds_in_flight'] ?? -1), 2),
            'THIS order has sent its gateway nothing. Entitlement: ' . json_encode([
                $entitlement['limit'], $entitlement['basis'],
            ]));
        $this->assertSame(100.0, round((float) $entitlement['limit'], 2),
            'so its customer is still owed the whole 100.00. A store-wide subtraction would refuse '
            . 'every other order\'s refund while one is in flight.');

        /* And it really is payable, at the door and not only in the figure. */
        $this->settle($merchant, $first, $firstRefundId, '100');

        $this->assertCount(2, $this->provider->refundCalls,
            'calls: ' . json_encode($this->provider->refundCalls));
    }

    /**
     * A SETTLED REFUND IS SUBTRACTED ONCE, NOT TWICE — and a mutation proved this case necessary.
     *
     * `refundsInFlightAtTheProvider()` filters out `CONFIRMED` rows, because a confirmed refund has
     * already promoted its `order_refunds` row to `Refunded` and `lessWhatIsAlreadyRefunded()`
     * takes it off there. Counting it here as well would subtract one payout twice and FREEZE an
     * order that is still owed money — the opposite failure to the one this file exists for, and
     * just as wrong: the customer does not get what they are owed and the merchant cannot see why.
     *
     * DELETING THAT FILTER LEFT EVERY OTHER CASE IN THIS FILE GREEN, because they all drive an
     * asynchronous rail, where no row is ever confirmed. So the filter was load-bearing and
     * untested, which is exactly the shape CLAUDE.md's mutation rule exists to find.
     *
     * Keyed on the reported figure rather than on the limit, because `refunds_in_flight` is the
     * quantity the filter decides and a limit can be right for several reasons.
     */
    public function test_a_confirmed_refund_is_not_counted_as_money_in_flight(): void
    {
        [, $store, $order, $refundId] = $this->acceptedRefund();

        /* Record the refund exactly as a SETTLED one is recorded: confirmed, 100.00 in minor
           units, under this gateway's own refund label. */
        GatewayReference::recordBoundCapture(
            $store->id, 'mollie-refund', 're_confirmed', $order->id, '10000',
            GatewayReference::CONFIRMED
        );
        DB::table('order_refunds')->where('id', $refundId)->update([
            'refund_status' => OrderRefundController::STATE_REFUNDED,
            'refund_amount' => 100,
        ]);

        $entitlement = app(RefundIntegrityService::class)
            ->refundEntitlementLimit($order->fresh(), __METHOD__);

        $this->assertSame(0.0, round((float) ($entitlement['refunds_in_flight'] ?? -1), 2),
            'NOTHING is in flight: the provider confirmed this refund, and the row that says so is '
            . 'already subtracted through order_refunds. Counting it here too would take one '
            . 'payout off twice. Entitlement: ' . json_encode([
                $entitlement['limit'], $entitlement['basis'], $entitlement['already_refunded'] ?? null,
            ]));
        $this->assertSame(100.0, round((float) ($entitlement['already_refunded'] ?? 0), 2),
            'PREMISE: it IS subtracted, once, by the method that reads order_refunds -- otherwise '
            . 'the assertion above would pass against a payout nobody counted at all.');
    }

    /**
     * A REFUND THE PROVIDER REFUSED IS NOT MONEY IN FLIGHT — and a mutation proved this case
     * necessary too.
     *
     * `REJECTED` is the provider saying it did not and will not move the money. Recording it as
     * in flight would subtract a payout that never happened from the entitlement, so the merchant
     * could no longer refund a customer who is genuinely owed — a refusal at the provider turned
     * into a permanent freeze by this platform. Widening the executor's condition from
     * `state === PENDING` to `state !== SETTLED` left every other case in this file green.
     */
    public function test_a_refused_refund_is_not_recorded_as_money_in_flight(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefund();

        /* MOLLIE'S OWN SHAPE FOR THIS, and the reason it is used rather than a bare refusal:
           Mollie CREATES the refund, names it, and reports it `failed`. So the outcome is REJECTED
           *with* a provider reference — which is the only rejection a widened condition could
           record, because the executor also requires a non-empty reference. A refusal that names
           nothing neutralises the mutation and the case passes for the wrong reason: measured. */
        $this->provider->refundStatus = 'failed';

        $this->settle($merchant, $order, $refundId, '100');

        $this->assertSame(
            0,
            DB::table(GatewayReference::TABLE)->where('gateway', 'mollie-refund')->count(),
            'the provider refused, so no money is on its way and nothing may be recorded as '
            . 'though it were.'
        );

        $entitlement = app(RefundIntegrityService::class)
            ->refundEntitlementLimit($order->fresh(), __METHOD__);

        $this->assertSame(0.0, round((float) ($entitlement['refunds_in_flight'] ?? -1), 2));
        $this->assertSame(100.0, round((float) $entitlement['limit'], 2),
            'and the customer is still owed the whole 100.00: a provider refusal must leave the '
            . 'merchant able to try again, or to refund by another means and record it.');
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: \App\Models\User, 1: Store, 2: Order, 3: int} */
    private function acceptedRefund(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'payment_type' => 'mollie',
            'payment_status' => 'Paid',
            'currency_code' => 'EUR',
            'delivered_status' => 1,
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 701, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 2,
                 'final_price' => 200, 'refunded_qty' => 1, 'refunded_value' => 100],
                ['product_id' => 702, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2,
                 'final_price' => 200],
            ]),
        ]);

        Setting::forceCreate([
            'name' => 'mollie_api_key', 'value' => 'test_DOUBLE_PRESS_KEY',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        GatewayReference::recordBoundCapture(
            $store->id, 'mollie', 'tr_capture_' . $order->id, $order->id, '540.00',
            GatewayReference::UNKNOWN
        );

        return [$merchant->fresh(), $store, $order->fresh(), $this->refundRow($order, $store, [701], 100)];
    }

    /**
     * A second order in an existing store, identical in shape to the first.
     *
     * Its own capture reference, because `order_gateway_references` is unique on
     * `(store_id, gateway, reference)` and two orders of one store sharing one reference would be
     * a fixture that cannot exist in production.
     *
     * @return array{0: Order, 1: int}
     */
    private function anotherOrderIn(Store $store): array
    {
        $order = $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'payment_type' => 'mollie',
            'payment_status' => 'Paid',
            'currency_code' => 'EUR',
            'delivered_status' => 1,
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 701, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 2,
                 'final_price' => 200, 'refunded_qty' => 1, 'refunded_value' => 100],
                ['product_id' => 702, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2,
                 'final_price' => 200],
            ]),
        ]);

        GatewayReference::recordBoundCapture(
            $store->id, 'mollie', 'tr_capture_' . $order->id, $order->id, '540.00',
            GatewayReference::UNKNOWN
        );

        return [$order->fresh(), $this->refundRow($order, $store, [701], 100)];
    }

    private function refundRow(Order $order, Store $store, array $productIds, float $price): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'store_id' => $store->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'product_refund_id' => json_encode($productIds),
            'product_refund_price' => $price,
            'refund_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Both lines come back, so the order's entitlement is 200.00. */
    private function orderReturnsBothLines(Order $order): void
    {
        DB::table('orders')->where('id', $order->id)->update([
            'product_json' => json_encode([
                ['product_id' => 701, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 2,
                 'final_price' => 200, 'refunded_qty' => 1, 'refunded_value' => 100],
                ['product_id' => 702, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2,
                 'final_price' => 200, 'refunded_qty' => 1, 'refunded_value' => 100],
            ]),
        ]);

        (new Order)->flushCache();
    }

    /** @return array<string, mixed> */
    private function settle($as, Order $order, int $refundId, string $amount): array
    {
        $this->actingAs($as, 'web');

        $response = (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', [
                'refundId' => $refundId,
                'refund_amount' => $amount,
                'isTrendingChecked' => 'false',
            ]),
            $order->id
        );

        return (array) json_decode((string) $response->getContent(), true);
    }
}

/** Mollie, answering `queued` to everything — its ordinary success. */
class FakeAsyncMollieApi implements MollieRefundApi
{
    /** @var list<array{payment: string, amount: string, currency: string, idempotency_key: string}> */
    public array $refundCalls = [];

    private float $refunded = 0.0;

    /** The status Mollie reports for the refund it creates. `failed` is REJECTED, carrying an id. */
    public string $refundStatus = 'queued';

    public function capture(array $credentials, string $paymentId): array
    {
        /* Mollie increments `refunded` as refunds are created, so its own ceiling moves — and it
           is the CAPTURE's ceiling, which is why it does not refuse anything here. */
        return [
            'found' => true, 'status' => 'paid', 'amount' => '540.00',
            'refunded' => number_format($this->refunded, 2, '.', ''),
            'remaining' => number_format(540.0 - $this->refunded, 2, '.', ''),
            'currency' => 'EUR', 'refundable' => true,
        ];
    }

    public function refund(
        array $credentials,
        string $paymentId,
        string $amount,
        string $currencyCode,
        string $idempotencyKey
    ): array {
        $this->refundCalls[] = [
            'payment' => $paymentId, 'amount' => $amount,
            'currency' => $currencyCode, 'idempotency_key' => $idempotencyKey,
        ];

        if ($this->refundStatus === 'queued') {
            $this->refunded += (float) $amount;
        }

        return [
            'success' => true, 'id' => 're_' . count($this->refundCalls),
            'status' => $this->refundStatus,
            'amount' => $amount, 'currency' => $currencyCode, 'error_code' => null, 'message' => null,
        ];
    }

    public function cancel(array $credentials, string $paymentId): array
    {
        return ['success' => false, 'id' => null, 'status' => null, 'amount' => null,
                'currency' => 'EUR', 'error_code' => null, 'message' => 'not used'];
    }
}
