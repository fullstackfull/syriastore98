<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Services\GatewayReference;
use App\Services\Payments\Refunds\BraintreeCaptureHandoff;
use App\Services\Payments\Refunds\BraintreeRefundApi;
use App\Services\Payments\Refunds\BraintreeRefundDriver;
use App\Services\Payments\Refunds\GatewayRefundExecutor;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P6-05` — THE SECOND GATEWAY REFUND RAIL, AND THE ONE WHERE THE PROVIDER WILL NOT DO WHAT
 * THE MERCHANT ASKED.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02: *"Implement supported refund rails through the existing financial
 * architecture. **Respect provider capabilities**, original captured payments, currency, partial
 * refunds, idempotency, authorization and confirmed provider settlement. **Never label an approved
 * request as refunded before genuine settlement evidence exists.** Missing credentials or provider
 * capabilities are genuine dependencies, not authorization to fabricate functionality."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * NOT ONE BYTE LEAVES THIS CONTAINER, AND THAT IS A CONTROL RATHER THAN A CONVENIENCE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md records it as a property of THIS MACHINE: `https_proxy` is set, a payment provider's
 * host is not in `no_proxy`, and a lane that believed a document saying otherwise *"really sent a
 * probe and a fake credential"* to a live provider. The call under test here MOVES MONEY, so the
 * provider conversation is an interface ({@see BraintreeRefundApi}), the only class that touches
 * the network is the thin `BraintreeSdkRefundApi`, and every case binds {@see FakeBraintreeRefundApi}.
 * §E asserts that separation from the source itself.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS RAIL ESTABLISHES THAT THE FIRST ONE DID NOT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *  1. **THE AXIS-B MEASUREMENT WAS TAKEN ON THE WRONG LEG FOR THIS GATEWAY.**
 *     `RefundDriverRegistry` listed `Braintree` as having no provider capture reference, and that
 *     was read off `PaymentService::processBraintree()`, which mints a browser `clientToken` and
 *     nothing else. But Braintree's capture is taken on the RETURN leg, by this server:
 *     `BraintreeController::storeGetBraintreeStatus()` calls `transaction()->sale()` and had
 *     `$result->transaction->id` in hand — the provider's own identifier for the money it had just
 *     taken — and used nothing from the answer but its success. §A drives that handoff.
 *
 *  2. **A PROVIDER CAPABILITY THAT REALLY BITES.** A Braintree transaction cannot be refunded
 *     before it settles (`Braintree\Error\Codes::TRANSACTION_CANNOT_REFUND_UNLESS_SETTLED`,
 *     `91506`), and this platform's own capture leaves it `submitted_for_settlement`. So a refund
 *     on the DAY of the order is a **void**, which is all-or-nothing — and a PARTIAL refund of an
 *     unsettled payment is therefore impossible at the provider. §B drives both halves: the whole
 *     refund becomes a cancellation, and the partial one is REFUSED with that reason rather than
 *     being rounded up to the whole capture, which would hand the customer more than the merchant
 *     approved.
 *
 *  3. **TWO DRIVERS MEAN THE LABEL CANNOT BE A CONSTANT.** `GatewayRefundExecutor::REFUND_GATEWAY`
 *     was `'stripe-refund'`, true by coincidence while one driver existed. §C asserts a Braintree
 *     refund is recorded under `braintree-refund` and that no `stripe-refund` row appears — the
 *     row that would otherwise say money went back through Stripe when it went back through
 *     Braintree, in the one table this platform has for saying what a gateway did.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE CAPITALISATION IS A REAL HAZARD AND IS ASSERTED, NOT ASSUMED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentService::process()`'s own `case` label is `Braintree`, so `orders.payment_type` holds the
 * capital form on every Braintree order, while the registry key, the capture row's `gateway` and
 * the driver's `paymentType()` are all lower-case. Every layer normalises; a case here drives the
 * capital form end to end so that a lost `strtolower` fails a test rather than silently sending
 * every Braintree refund down the no-rail path with the registry still looking correct.
 */
class BraintreeGatewayRefundTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private FakeBraintreeRefundApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeBraintreeRefundApi();
        $this->app->instance(BraintreeRefundApi::class, $this->provider);
    }

    /*
    |--------------------------------------------------------------------------
    | §A — the handoff: how Braintree's transaction id reaches the order
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE: the platform has a rail per gateway named here, and braintree is the second of them.
     *
     * The NAME is still true with a third rail — braintree is the second whatever lands after it —
     * so only the SET moved on 2026-12-06 when Mollie's rail landed. That is the difference between
     * a name stating an ordinal and a name stating a count: the sibling premises in
     * `StripeGatewayRefundTest` and `RefundIntegrityTest` both had to be renamed, this one did not.
     */
    public function test_premise_braintree_is_the_second_gateway_with_a_refund_rail(): void
    {
        $this->assertSame(
            ['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'],
            app(RefundDriverRegistry::class)->paymentTypes(),
            'asserted as the whole SET and not as a count: which gateway has a rail decides whose '
            . 'refunds can be made at all.'
        );

        $this->assertNull(app(RefundDriverRegistry::class)->unsupportedReason('Braintree'),
            'and it has no refusal cause, in the capitalisation orders.payment_type really stores.');
    }

    /**
     * PREMISE FOR THE WHOLE RAIL: the capture really is taken on the RETURN leg for this gateway,
     * and the identifier really was being discarded.
     *
     * READ FROM SOURCE RATHER THAN ASSERTED IN PROSE, because this is the measurement that
     * contradicted `RefundDriverRegistry`'s own list and the correction is only as good as the
     * reading behind it. The initiation leg mints a `clientToken`; the return leg calls `sale()`.
     */
    public function test_premise_the_capture_is_taken_on_the_return_leg_and_its_id_is_now_kept(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString('clientToken()', $initiation,
            'processBraintree() mints a browser client token at initiation -- which names no '
            . 'payment, and is why the axis-B measurement read true for this gateway');

        $return = $this->sourceWithoutComments(base_path('app/Http/Controllers/BraintreeController.php'));

        $this->assertStringContainsString('transaction()->sale(', $return,
            'and the RETURN leg is where the money is actually taken');
        $this->assertStringContainsString('BraintreeCaptureHandoff', $return,
            'so the return leg is where the provider identifier has to be kept, and it is');
    }

    public function test_the_identifier_kept_at_the_capture_is_bound_to_the_order(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->braintreeOrder($store);

        $handoff = app(BraintreeCaptureHandoff::class);

        $this->assertTrue($handoff->remember('bt_txn_alpha', $store->id, 'nonce-alpha'));
        $this->assertTrue($handoff->bindToOrder($order, 'nonce-alpha'));

        $this->assertSame('bt_txn_alpha', $handoff->referenceFor($order),
            'the reference a refund will name is the transaction Braintree minted, read back from '
            . 'order_gateway_references rather than from the session that carried it');

        $row = DB::table(GatewayReference::TABLE)
            ->where('store_id', $store->id)->where('gateway', 'braintree')->first();

        $this->assertSame((int) $order->id, (int) $row->order_id,
            'bound in the one insert, so it can never sit unbound in the merchant\'s "a capture '
            . 'produced no order" queue');
        $this->assertSame(GatewayReference::UNKNOWN, (string) $row->capture_state,
            'and the capture state is UNKNOWN: nothing has asked Braintree whether the money '
            . 'arrived. The driver asks, contemporaneously with the refund.');
    }

    /**
     * THE CAPITALISATION, DRIVEN. `orders.payment_type` is `Braintree`; the gateway label is
     * `braintree`. A lost normalisation anywhere in this chain refuses the bind with *"the order
     * was not paid through this gateway"* — a refusal that reads like a security finding and is a
     * typo.
     */
    public function test_the_capital_payment_type_the_column_really_stores_still_binds(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->braintreeOrder($store);

        $this->assertSame('Braintree', (string) $order->payment_type,
            'premise: the fixture holds the same spelling PaymentService::process()\'s case label '
            . 'produces, which is what makes this case worth anything');

        $handoff = app(BraintreeCaptureHandoff::class);
        $handoff->remember('bt_txn_capital', $store->id, null);

        $this->assertTrue($handoff->bindToOrder($order, null));
        $this->assertSame('bt_txn_capital', $handoff->referenceFor($order));
    }

    /** The abandoned-checkout trap: the first checkout's reference must not reach the second order. */
    public function test_a_reference_minted_for_another_checkout_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->braintreeOrder($store);

        $handoff = app(BraintreeCaptureHandoff::class);
        $handoff->remember('bt_txn_abandoned', $store->id, 'nonce-first');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-second'));
        $this->assertNull($handoff->referenceFor($order),
            'and nothing is recorded: a refund on this order refuses for want of a reference, '
            . 'which is true, rather than taking money back from a payment that is not its own');
    }

    /** A cash-on-delivery order must never carry a card capture reference. */
    public function test_an_order_paid_another_way_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->braintreeOrder($store, ['payment_type' => 'cod']);

        $handoff = app(BraintreeCaptureHandoff::class);
        $handoff->remember('bt_txn_cod', $store->id, 'n');

        $this->assertFalse($handoff->bindToOrder($order, 'n'),
            'a cod order carrying a Braintree reference would offer a gateway refund for cash the '
            . 'merchant is holding in a bag');
        $this->assertNull($handoff->referenceFor($order));
    }

    public function test_a_reference_minted_for_another_store_is_refused(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $order = $this->braintreeOrder($storeB);

        $handoff = app(BraintreeCaptureHandoff::class);
        $handoff->remember('bt_txn_other_store', $storeA->id, 'n');

        $this->assertFalse($handoff->bindToOrder($order, 'n'),
            'the credential a refund is made with is the capture store\'s own, so a cross-store '
            . 'bind would make a refund from the wrong merchant\'s Braintree account');
        $this->assertNull($handoff->referenceFor($order));
    }

    /** SINGLE USE, WHATEVER THE VERDICT — including after a refusal. */
    public function test_the_remembered_reference_is_used_once(): void
    {
        [, $store] = $this->makeTenant();
        $first = $this->braintreeOrder($store);
        $second = $this->braintreeOrder($store);

        $handoff = app(BraintreeCaptureHandoff::class);
        $handoff->remember('bt_txn_single', $store->id, 'n');

        $this->assertTrue($handoff->bindToOrder($first, 'n'));
        $this->assertFalse($handoff->bindToOrder($second, 'n'),
            'the record described one checkout\'s return and is gone; leaving it would hand a '
            . 'stale transaction id to the NEXT order written in the same session');
        $this->assertNull($handoff->referenceFor($second));
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the driver, and the capability that decides which instrument is used
    |--------------------------------------------------------------------------
    */

    /** A SETTLED transaction is refunded, part or whole, and the confirmation is a settlement. */
    public function test_a_settled_transaction_is_refunded_and_the_answer_is_a_settlement(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '540.00', 'USD');
        $this->provider->refund = $this->providerSuccess('bt_refund_1', 'submitted_for_settlement', 'USD');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'idem-1');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state);
        $this->assertSame('bt_refund_1', $outcome->providerReference);
        $this->assertSame(10000, $outcome->settledMinorUnits);
        $this->assertSame('USD', $outcome->currencyCode);
        $this->assertTrue($outcome->isGenuineSettlement());
        $this->assertStringContainsString('confirmed the refund', $outcome->reason);

        $this->assertSame([['transaction' => 'bt_txn_capture', 'amount' => '100.00']], $this->provider->refundCalls,
            'the amount reaches Braintree as its own major-unit decimal string, rendered from the '
            . 'minor units the executor computed -- so there is still exactly one conversion');
        $this->assertSame([], $this->provider->voidCalls,
            'and a settled transaction is NOT voided: a void is all-or-nothing and would refund '
            . 'the whole capture');
        $this->assertSame('bt_priv_capture_store', $this->provider->credentialsUsed['private_key'] ?? null,
            'the credential is the CAPTURE store\'s own, read from the reference and not passed in');
    }

    /**
     * THE CAPABILITY CASE: A WHOLE REFUND BEFORE SETTLEMENT IS A **CANCELLATION**, AND THE MERCHANT
     * IS TOLD SO.
     *
     * This is the ordinary same-day refund, because this platform's own capture passes
     * `submitForSettlement` and Braintree settles in its own batch hours later. The money comes
     * back; it comes back by a different instrument, and the reason says so because no refund line
     * will appear on the customer's statement — a merchant reconciling one needs that.
     */
    public function test_a_whole_refund_before_settlement_is_a_cancellation_and_not_a_refund_call(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(
            BraintreeRefundDriver::STATUS_SUBMITTED_FOR_SETTLEMENT, '540.00', 'USD'
        );
        $this->provider->void = $this->providerSuccess('bt_txn_capture', 'voided', 'USD');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 54000, 'USD', 'idem-2');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state,
            'a void Braintree confirmed IS genuine evidence the money is not taken, which is what '
            . 'I6 guards -- and RefundOutcome::settled() refuses to construct without a reference');
        $this->assertSame('bt_txn_capture', $outcome->providerReference);
        $this->assertSame(54000, $outcome->settledMinorUnits);
        $this->assertStringContainsString('cancelled the payment before it settled', $outcome->reason);
        $this->assertStringContainsString('no refund line will appear', $outcome->reason);

        $this->assertSame(['bt_txn_capture'], $this->provider->voidCalls);
        $this->assertSame([], $this->provider->refundCalls,
            'and refund() is never called: Braintree would refuse it with 91506, and asking is how '
            . 'a merchant gets an error code instead of their money back');
    }

    /** `authorized` is voidable too, and takes the same path. */
    public function test_an_authorized_capture_is_cancelled_by_the_same_path(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(
            BraintreeRefundDriver::STATUS_AUTHORIZED, '540.00', 'USD'
        );
        $this->provider->void = $this->providerSuccess('bt_txn_capture', 'voided', 'USD');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 54000, 'USD', 'k');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state);
        $this->assertSame(['bt_txn_capture'], $this->provider->voidCalls);
    }

    /**
     * AND THE HALF THAT MATTERS MOST: A **PARTIAL** REFUND BEFORE SETTLEMENT IS REFUSED, NOT
     * ROUNDED UP.
     *
     * Braintree offers no partial void. Voiding to satisfy a request for part of the payment would
     * hand the customer the WHOLE capture — more than the merchant approved — and leave the order's
     * entitlement arithmetic describing something that did not happen. The refusal names the two
     * things the merchant can actually do.
     */
    public function test_a_partial_refund_before_settlement_is_refused_and_nothing_is_called(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(
            BraintreeRefundDriver::STATUS_SUBMITTED_FOR_SETTLEMENT, '540.00', 'USD'
        );

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state,
            'the provider was reachable and this is a definite answer about what it will do');
        $this->assertStringContainsString('has not settled', $outcome->reason);
        $this->assertStringContainsString('cancelled in full', $outcome->reason);
        $this->assertStringContainsString('wait until it has settled', $outcome->reason,
            'the merchant is told both of their options, which is what makes this a refusal they '
            . 'can act on rather than one more "something went wrong"');

        $this->assertSame([], $this->provider->voidCalls,
            'NOTHING is voided. This is the assertion that stands between a 100.00 refund request '
            . 'and a 540.00 cancellation.');
        $this->assertSame([], $this->provider->refundCalls);
    }

    /**
     * MID-SETTLEMENT IS `UNAVAILABLE`, NOT `REJECTED`, because a retry later is the right action.
     *
     * Braintree accepts neither instrument while a transaction is settling. `RefundOutcome`'s own
     * note draws this line: `REJECTED` means a retry is wrong.
     */
    public function test_a_transaction_mid_settlement_is_unavailable_and_asks_for_nothing(): void
    {
        foreach ([BraintreeRefundDriver::STATUS_SETTLING, BraintreeRefundDriver::STATUS_SETTLEMENT_PENDING] as $status) {
            $this->provider->refundCalls = [];
            $this->provider->voidCalls = [];
            $this->orderWithACapture();

            $this->provider->capture = $this->captureInState($status, '540.00', 'USD');

            $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 54000, 'USD', 'k');

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $status);
            $this->assertStringContainsString('middle of settling', $outcome->reason);
            $this->assertStringContainsString('Try again once it has settled', $outcome->reason);
            $this->assertSame([], $this->provider->refundCalls, $status);
            $this->assertSame([], $this->provider->voidCalls, $status);
        }
    }

    /** An already-voided capture: the customer was never charged, so there is nothing to give back. */
    public function test_an_already_cancelled_capture_is_rejected(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_VOIDED, '540.00', 'USD');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 54000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('already cancelled', $outcome->reason);
        $this->assertSame([], $this->provider->voidCalls);
    }

    /** A capture that never completed: declined, failed, gateway-rejected, expired. */
    public function test_a_capture_that_never_completed_is_rejected_with_its_own_status(): void
    {
        foreach (['processor_declined', 'gateway_rejected', 'failed', 'authorization_expired'] as $status) {
            $this->provider->refundCalls = [];
            $this->provider->voidCalls = [];
            $this->orderWithACapture();

            $this->provider->capture = $this->captureInState($status, '540.00', 'USD');

            $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

            $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $status);
            $this->assertStringContainsString('never completed', $outcome->reason, $status);
            $this->assertStringContainsString($status, $outcome->reason,
                'the raw status is given because the merchant\'s next step differs between them');
            $this->assertSame([], $this->provider->refundCalls, $status);
            $this->assertSame([], $this->provider->voidCalls, $status);
        }
    }

    /** A reference Braintree does not know: nothing authoritative, so UNAVAILABLE. */
    public function test_a_transaction_braintree_does_not_return_is_unavailable(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = ['found' => false, 'status' => null, 'amount' => null, 'currency' => null];

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('does not return a payment', $outcome->reason);
    }

    /** Found, and with no state named: that is not a licence to try an instrument. */
    public function test_a_transaction_with_no_state_is_unavailable(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = ['found' => true, 'status' => '', 'amount' => '540.00', 'currency' => 'USD'];

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('did not say what state', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls);
    }

    /** RULE 3: a currency disagreement is a refusal and nothing is converted. */
    public function test_a_currency_disagreement_is_refused_and_nothing_is_converted(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '540.00', 'EUR');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('taken in EUR', $outcome->reason);
        $this->assertStringContainsString('asked in USD', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'StoreCurrencyConversionService really does leave two records of one payment in '
            . 'different denominations, so a driver that converted would turn a recorded hazard '
            . 'into money moving in the wrong unit');
    }

    /** The provider's own ceiling, beneath the merchant's. */
    public function test_a_refund_larger_than_the_capture_is_refused(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '400.00', 'USD');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 54000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('larger than the payment Braintree took', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls);
    }

    /**
     * AN UNKNOWN CAPTURE AMOUNT IS NOT ZERO.
     *
     * Braintree naming no amount must not make every refund look larger than the capture and
     * refuse everything; the driver simply does not apply the provider ceiling, and the merchant's
     * own entitlement cap still binds.
     */
    public function test_a_capture_with_no_amount_does_not_refuse_the_refund(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = ['found' => true, 'status' => 'settled', 'amount' => null, 'currency' => 'USD'];
        $this->provider->refund = $this->providerSuccess('bt_refund_unknown', 'settled', 'USD');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state,
            'an unknown ceiling is unknown, not zero: treating it as zero would refuse every '
            . 'refund on a transaction whose amount Braintree did not echo');
    }

    /**
     * A ZERO CAPTURE AMOUNT IS A REAL CEILING AND NOT "UNKNOWN" — AND THIS CASE EXISTS BECAUSE A
     * MUTATION SURVIVED.
     *
     * `capturedMinorUnits()` ended `return $minorUnits > 0 ? $minorUnits : null;`, and the mutant
     * `return $minorUnits;` passed all 35 cases. It survived because nothing drove a numerically
     * zero capture — and the mutant was the BETTER code: Braintree really can hold a zero-amount
     * transaction (a card verification is one), and reading that as "ceiling unknown" skips the
     * provider ceiling, leaving a refund possible against a payment that took nothing. The driver
     * was changed to the mutant and these two cases now hold the two answers apart, so neither can
     * collapse into the other again.
     */
    public function test_a_zero_amount_capture_is_refused_and_is_not_read_as_unknown(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '0.00', 'USD');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state,
            'a capture that took nothing can be refunded for nothing; "0.00" is an ANSWER about '
            . 'the ceiling and not the absence of one');
        $this->assertStringContainsString('larger than the payment Braintree took', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls);
    }

    /** A Braintree validation error is an ANSWER: the provider was reached and said no. */
    public function test_a_refused_refund_is_rejected_with_the_providers_own_code(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '540.00', 'USD');
        $this->provider->refund = [
            'success' => false, 'id' => null, 'status' => null, 'amount' => null, 'currency' => null,
            'error_code' => '91521', 'message' => 'Refund amount is too large.',
        ];

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('Refund amount is too large.', $outcome->reason);
        $this->assertStringContainsString('91521', $outcome->reason,
            'the code is given: 91521 is the refundable-balance refusal, which is the provider-side '
            . 'guard against a second refund of an exhausted transaction, and an operator reading '
            . 'the merchant\'s report needs to be able to tell it from a declined card');
        $this->assertFalse($outcome->isGenuineSettlement());
    }

    /** A refused CANCELLATION says cancellation, because the merchant's next step differs. */
    public function test_a_refused_cancellation_says_so(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(
            BraintreeRefundDriver::STATUS_SUBMITTED_FOR_SETTLEMENT, '540.00', 'USD'
        );
        $this->provider->void = [
            'success' => false, 'id' => null, 'status' => null, 'amount' => null, 'currency' => null,
            'error_code' => '91504', 'message' => 'Transaction can only be voided if status is authorized.',
        ];

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 54000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('did not cancel this payment', $outcome->reason);
    }

    /** Success with no identifier is not settlement evidence. */
    public function test_a_success_that_names_nothing_is_pending(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '540.00', 'USD');
        $this->provider->refund = [
            'success' => true, 'id' => null, 'status' => 'settled', 'amount' => '100.00',
            'currency' => 'USD', 'error_code' => null, 'message' => null,
        ];

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::PENDING, $outcome->state,
            'RefundOutcome::settled() would THROW rather than construct without a reference, so '
            . 'pending is the honest state: Braintree said it worked and named nothing');
        $this->assertFalse($outcome->isGenuineSettlement());
    }

    /** RULE 6: a throw in any of the three halves is UNAVAILABLE, never an assumed outcome. */
    public function test_a_provider_failure_is_unavailable_in_all_three_halves(): void
    {
        foreach (['capture', 'refund', 'void'] as $half) {
            $this->orderWithACapture();

            $this->provider = new FakeBraintreeRefundApi();
            $this->app->instance(BraintreeRefundApi::class, $this->provider);

            $this->provider->capture = $this->captureInState(
                $half === 'void'
                    ? BraintreeRefundDriver::STATUS_SUBMITTED_FOR_SETTLEMENT
                    : BraintreeRefundDriver::STATUS_SETTLED,
                '540.00',
                'USD'
            );

            $this->provider->{'throwOn' . ucfirst($half)} = new \RuntimeException('braintree is down');

            $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 54000, 'USD', 'k');

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $half);
            $this->assertStringContainsString('could not be reached', $outcome->reason, $half);
            $this->assertStringNotContainsString('braintree is down', $outcome->reason,
                'the provider\'s own message is LOGGED and is not put on a merchant\'s screen: it '
                . 'can carry request ids and fragments of what was sent');
        }
    }

    /** A capture this platform never recorded: nobody is asked. */
    public function test_an_unrecorded_capture_is_unavailable_and_asks_nobody(): void
    {
        $this->makeTenant();

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_never_seen', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('holds no record of that capture', $outcome->reason);
        $this->assertNull($this->provider->credentialsUsed,
            'the store is resolved from the reference, so an unknown reference resolves no store '
            . 'and no credential is read at all');
    }

    /** A missing credential is a genuine dependency, per `I6`, and each of the three is required. */
    public function test_a_store_missing_any_braintree_credential_is_unavailable(): void
    {
        foreach (['braintree_pay_merchant_id', 'braintree_pay_public_key', 'braintree_pay_private_key'] as $missing) {
            [, $store] = $this->makeTenant();
            $order = $this->braintreeOrder($store);

            foreach ([
                'braintree_pay_merchant_id' => 'bt_merchant',
                'braintree_pay_public_key' => 'bt_pub',
                'braintree_pay_private_key' => 'bt_priv',
            ] as $name => $value) {
                if ($name === $missing) {
                    continue;
                }

                $this->settingFor($store, $name, $value);
            }

            $reference = 'bt_txn_' . $missing;

            GatewayReference::recordBoundCapture(
                $store->id, 'braintree', $reference, $order->id, '540.00', GatewayReference::UNKNOWN
            );

            $outcome = app(BraintreeRefundDriver::class)->refund($reference, 10000, 'USD', 'k');

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $missing);
            $this->assertStringContainsString('No Braintree credentials are configured', $outcome->reason, $missing);
        }
    }

    /** The MODE is a configuration default and not a secret, so its absence does not refuse. */
    public function test_an_absent_mode_falls_back_to_sandbox_the_way_the_charging_path_does(): void
    {
        $this->orderWithACapture(['braintree_mode' => null]);

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '540.00', 'USD');
        $this->provider->refund = $this->providerSuccess('bt_refund_mode', 'settled', 'USD');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state);
        $this->assertSame('sandbox', $this->provider->credentialsUsed['environment'] ?? null,
            'the charging path\'s own `?? \'sandbox\'` default, matched rather than re-decided');
    }

    /** The two input guards that need no provider at all. */
    public function test_an_empty_reference_or_amount_or_currency_is_unavailable(): void
    {
        $driver = app(BraintreeRefundDriver::class);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $driver->refund('  ', 10000, 'USD', 'k')->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $driver->refund('bt_x', 0, 'USD', 'k')->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $driver->refund('bt_x', -100, 'USD', 'k')->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $driver->refund('bt_x', 10000, ' ', 'k')->state);
        $this->assertNull($this->provider->credentialsUsed);
    }

    /**
     * THE AMOUNT RENDERING, IN BOTH DIRECTIONS AND FOR A ZERO-DECIMAL CURRENCY.
     *
     * Braintree speaks major-unit decimal strings and the executor computes minor units, so the
     * driver renders one from the other — and a JPY amount written `"1000.00"` would be rejected by
     * Braintree, whose amount carries at most as many decimals as the currency. Pinned here so a
     * later rename of `StripeMoney` (whose name in that driver is provenance, not layering) cannot
     * change an amount silently.
     */
    public function test_the_amount_is_rendered_by_the_currency_and_not_by_a_hundred(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->braintreeOrder($store, ['currency_code' => 'JPY']);
        $this->credentialsFor($store);

        GatewayReference::recordBoundCapture(
            $store->id, 'braintree', 'bt_txn_jpy', $order->id, '54000', GatewayReference::UNKNOWN
        );

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '54000', 'JPY');
        $this->provider->refund = $this->providerSuccess('bt_refund_jpy', 'settled', 'JPY');

        $outcome = app(BraintreeRefundDriver::class)->refund('bt_txn_jpy', 1000, 'JPY', 'k');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state);
        $this->assertSame('1000', $this->provider->refundCalls[0]['amount'],
            'JPY has no minor unit: 1000 minor units IS 1000 yen, and "1000.00" would be refused');

        /* AND THE CEILING WAS READ IN THE SAME UNITS. A 54000-yen capture against a 1000-yen
           refund must not look like an over-refund, which it would if the capture string were
           multiplied by a hundred. */
        $this->assertSame([], array_filter([$outcome->reason], fn ($r) => str_contains($r, 'larger than')));
    }

    /*
    |--------------------------------------------------------------------------
    | §C — the executor: one conversion, and a label per gateway
    |--------------------------------------------------------------------------
    */

    /**
     * THE LABEL IS THE GATEWAY'S OWN, WHICH IS WHAT THE SECOND DRIVER MADE NECESSARY.
     *
     * `GatewayRefundExecutor::REFUND_GATEWAY` was the constant `'stripe-refund'`. With a Braintree
     * driver registered and that constant still in the insert, a Braintree refund transaction id
     * would be recorded under `stripe-refund` — a row stating money went back through Stripe when
     * it went back through Braintree, in the one table this platform has for saying what a gateway
     * did, and the unique `(store_id, gateway, reference)` would not object because the references
     * differ.
     */
    public function test_a_settled_braintree_refund_is_recorded_under_its_own_gateway_label(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '540.00', 'USD');
        $this->provider->refund = $this->providerSuccess('bt_refund_label', 'settled', 'USD');

        $answer = app(GatewayRefundExecutor::class)->settle(
            $order, (object) ['id' => 4242], 100.00, __METHOD__
        );

        $this->assertSame(RefundOutcome::SETTLED, $answer['outcome']->state);

        $this->assertSame(
            1,
            DB::table(GatewayReference::TABLE)
                ->where('store_id', $store->id)->where('gateway', 'braintree-refund')
                ->where('reference', 'bt_refund_label')->count(),
            'recorded under braintree-refund, with capture_state confirmed -- the one place in this '
            . 'rail where "confirmed" is a true statement, because the provider named the refund'
        );

        $this->assertSame(
            0,
            DB::table(GatewayReference::TABLE)
                ->where('gateway', GatewayRefundExecutor::REFUND_GATEWAY)->count(),
            'and NOT under stripe-refund, which is what a constant label would have written'
        );

        $this->assertSame('braintree-refund',
            app(GatewayRefundExecutor::class)->refundGatewayLabelFor('Braintree'),
            'and the label normalises the capital form orders.payment_type really stores, so one '
            . 'order\'s capture and refund rows are not split across two spellings');
    }

    /** ONE conversion for the provider and for the caller's expectation. */
    public function test_the_executor_converts_a_braintree_amount_by_the_currency(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame(10770, $executor->minorUnitsFor('Braintree', 107.70, 'USD'));
        $this->assertSame(1500, $executor->minorUnitsFor('braintree', 1499.60, 'JPY'),
            'a zero-decimal currency is rounded to whole units, not multiplied by a hundred');
        $this->assertSame(10770, $executor->minorUnitsFor('cod', 107.70, 'JPY'),
            'and a payment type with no driver keeps the inherited * 100 premise exactly');
    }

    /*
    |--------------------------------------------------------------------------
    | §D — the live refund door
    |--------------------------------------------------------------------------
    */

    /** END TO END: the merchant's own door settles a Braintree refund the provider confirmed. */
    public function test_the_door_settles_a_refund_braintree_confirmed(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnABraintreeOrder();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '540.00', 'USD');
        $this->provider->refund = $this->providerSuccess('bt_refund_door', 'settled', 'USD');

        $body = $this->settle($merchant, $order, $refundId, '100');

        $this->assertSame(OrderRefundController::STATE_REFUNDED, (string) ($body['status'] ?? ''),
            'the door answered: ' . json_encode($body));
        $this->assertSame(
            OrderRefundController::STATE_REFUNDED,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'a refund the provider confirmed and named IS a settlement, and this is the only way '
            . 'an online refund can reach that label'
        );
        $this->assertSame('100.00', $this->provider->refundCalls[0]['amount'] ?? null);
    }

    /**
     * THE ENTITLEMENT CAP REACHES BRAINTREE, which is the half only an end-to-end case shows.
     *
     * The merchant posts 9999.00 on an order whose ceiling is the returned goods. `I6`: *"Never
     * refund more than the eligible amount actually paid"* — holding at the provider, not only in
     * this platform's columns.
     */
    public function test_the_provider_is_asked_for_the_capped_figure_and_not_the_posted_one(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnABraintreeOrder();

        $this->provider->capture = $this->captureInState(BraintreeRefundDriver::STATUS_SETTLED, '540.00', 'USD');
        $this->provider->refund = $this->providerSuccess('bt_refund_cap', 'settled', 'USD');

        $this->settle($merchant, $order, $refundId, '9999');

        $this->assertSame('100.00', $this->provider->refundCalls[0]['amount'] ?? null,
            'the ceiling is the returned goods (100.00) and that is what Braintree is asked for, '
            . 'however much the merchant typed');
    }

    /**
     * AND THE PRE-SETTLEMENT PARTIAL REFUSAL AT THE DOOR: the refund stays `Accept` and the
     * merchant is told why, rather than the whole payment being cancelled.
     */
    public function test_the_door_leaves_a_pre_settlement_partial_refund_approved_and_unsettled(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnABraintreeOrder();

        $this->provider->capture = $this->captureInState(
            BraintreeRefundDriver::STATUS_SUBMITTED_FOR_SETTLEMENT, '540.00', 'USD'
        );

        $this->settle($merchant, $order, $refundId, '100');

        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'the provider refused, so the refund is approved and NOT settled -- I6: never label an '
            . 'approved request as refunded before genuine settlement evidence exists'
        );
        $this->assertSame([], $this->provider->voidCalls,
            'and the whole 540.00 capture is not cancelled to satisfy a 100.00 request');
    }

    /*
    |--------------------------------------------------------------------------
    | §E — the SDK lives in exactly one class
    |--------------------------------------------------------------------------
    */

    /**
     * THE EGRESS BOUNDARY, ASSERTED FROM SOURCE.
     *
     * A later change that reaches for `\Braintree\Gateway` inside the driver, the handoff or the
     * executor would make this rail untestable without egress — in a container that really reaches
     * the internet, on the one code path that moves money. Comments are stripped first, because
     * this file's own prose names the SDK repeatedly and a census that reads comments is satisfied
     * (or broken) by prose about the thing it measures.
     */
    public function test_only_the_api_implementation_knows_about_the_braintree_sdk(): void
    {
        foreach ([
            'app/Services/Payments/Refunds/BraintreeRefundDriver.php',
            'app/Services/Payments/Refunds/BraintreeCaptureHandoff.php',
            'app/Services/Payments/Refunds/CaptureHandoff.php',
            'app/Services/Payments/Refunds/GatewayRefundExecutor.php',
            'app/Services/Payments/Refunds/RefundDriverRegistry.php',
        ] as $file) {
            $code = $this->sourceWithoutComments(base_path($file));

            foreach (['Braintree\\Gateway', 'Braintree\\Configuration', 'Braintree\\Transaction'] as $sdk) {
                $this->assertStringNotContainsString($sdk, $code,
                    $file . ' must not talk to the Braintree SDK: the policy classes are driven in '
                    . 'tests against a fake, and this container reaches the real internet.');
            }
        }

        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/BraintreeSdkRefundApi.php')
        );

        $this->assertStringContainsString('Braintree\\Gateway', $implementation,
            'and the implementation really is the one that holds the gateway -- without this the '
            . 'assertions above are satisfied by a rail that talks to nobody');
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: Store, 1: Order} a store with credentials, and an order with a capture. */
    private function orderWithACapture(array $credentialOverrides = []): array
    {
        [, $store] = $this->makeTenant();
        $order = $this->braintreeOrder($store);

        $this->credentialsFor($store, $credentialOverrides);

        GatewayReference::recordBoundCapture(
            $store->id, 'braintree', 'bt_txn_capture', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        return [$store, $order];
    }

    private function braintreeOrder(Store $store, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            /* THE CAPITAL FORM, which is what `PaymentService::process()`'s own `case` label
               produces and therefore what the column holds in production. */
            'payment_type' => 'Braintree',
            'payment_status' => 'Paid',
            'currency_code' => 'USD',
            'delivered_status' => 1,
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 601, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200,
                 'refunded_qty' => 1, 'refunded_value' => 100],
                ['product_id' => 602, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ], $overrides));
    }

    /** @param array<string, string|null> $overrides a null value means "do not write this setting" */
    private function credentialsFor(Store $store, array $overrides = []): void
    {
        $values = array_merge([
            'braintree_mode' => 'sandbox',
            'braintree_pay_merchant_id' => 'bt_merchant_capture_store',
            'braintree_pay_public_key' => 'bt_pub_capture_store',
            'braintree_pay_private_key' => 'bt_priv_capture_store',
        ], $overrides);

        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }

            $this->settingFor($store, $name, (string) $value);
        }
    }

    private function settingFor(Store $store, string $name, string $value): void
    {
        Setting::forceCreate([
            'name' => $name,
            'value' => $value,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** An `Accept`ed refund row, written directly: the approval path is not the subject. */
    private function refundRow(Order $order): object
    {
        $id = DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'store_id' => $order->store_id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'product_refund_id' => json_encode([601]),
            'product_refund_price' => 100,
            'refund_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('order_refunds')->where('id', $id)->first();
    }

    /** @return array{0: \App\Models\User, 1: Store, 2: Order, 3: int} */
    private function acceptedRefundOnABraintreeOrder(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->braintreeOrder($store);

        $this->credentialsFor($store);

        GatewayReference::recordBoundCapture(
            $store->id, 'braintree', 'bt_txn_capture', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        $refund = $this->refundRow($order);

        /* PREMISE: the ceiling really is the returned goods, so the capped figure is 100.00 and not
           the order total. Without this the cap case could pass for the wrong reason. */
        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit($order->fresh(), __METHOD__);

        $this->assertSame(100.0, round((float) $entitlement['limit'], 2),
            'PREMISE: one unit of Alpha worth 100.00 has come back, so the entitlement is 100.00. '
            . 'Basis: ' . (string) $entitlement['basis']);

        return [$merchant->fresh(), $store, $order->fresh(), (int) $refund->id];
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

    /** @return array{found: bool, status: string, amount: string, currency: string} */
    private function captureInState(string $status, string $amount, string $currency): array
    {
        return ['found' => true, 'status' => $status, 'amount' => $amount, 'currency' => $currency];
    }

    /** @return array{success: bool, id: string, status: string, amount: ?string, currency: string, error_code: null, message: null} */
    private function providerSuccess(string $id, string $status, string $currency): array
    {
        return [
            'success' => true, 'id' => $id, 'status' => $status, 'amount' => null,
            'currency' => $currency, 'error_code' => null, 'message' => null,
        ];
    }
}

/**
 * THE PROVIDER, AS A RECORDING FAKE. It answers the three documented shapes
 * {@see BraintreeRefundApi} declares and nothing else, so the driver's logic is exercised in full
 * with no socket opened.
 */
class FakeBraintreeRefundApi implements BraintreeRefundApi
{
    /** @var array{found: bool, status: ?string, amount: ?string, currency: ?string} */
    public array $capture = [
        'found' => true, 'status' => 'settled', 'amount' => '540.00', 'currency' => 'USD',
    ];

    /** @var array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string} */
    public array $refund = [
        'success' => true, 'id' => 'bt_refund_default', 'status' => 'settled', 'amount' => null,
        'currency' => 'USD', 'error_code' => null, 'message' => null,
    ];

    /** @var array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string} */
    public array $void = [
        'success' => true, 'id' => 'bt_void_default', 'status' => 'voided', 'amount' => null,
        'currency' => 'USD', 'error_code' => null, 'message' => null,
    ];

    public ?\Throwable $throwOnCapture = null;
    public ?\Throwable $throwOnRefund = null;
    public ?\Throwable $throwOnVoid = null;

    /** @var array<string, string>|null */
    public ?array $credentialsUsed = null;

    public ?string $captureAskedFor = null;

    /** @var list<array{transaction: string, amount: string}> */
    public array $refundCalls = [];

    /** @var list<string> */
    public array $voidCalls = [];

    public function capture(array $credentials, string $transactionId): array
    {
        $this->credentialsUsed = $credentials;
        $this->captureAskedFor = $transactionId;

        if ($this->throwOnCapture !== null) {
            throw $this->throwOnCapture;
        }

        return $this->capture;
    }

    public function refund(array $credentials, string $transactionId, string $amount): array
    {
        $this->credentialsUsed = $credentials;
        $this->refundCalls[] = ['transaction' => $transactionId, 'amount' => $amount];

        if ($this->throwOnRefund !== null) {
            throw $this->throwOnRefund;
        }

        return $this->refund;
    }

    public function void(array $credentials, string $transactionId): array
    {
        $this->credentialsUsed = $credentials;
        $this->voidCalls[] = $transactionId;

        if ($this->throwOnVoid !== null) {
            throw $this->throwOnVoid;
        }

        return $this->void;
    }
}
