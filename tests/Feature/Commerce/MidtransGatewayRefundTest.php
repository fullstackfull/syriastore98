<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Services\GatewayReference;
use App\Services\Payments\Refunds\GatewayRefundExecutor;
use App\Services\Payments\Refunds\MidtransCaptureHandoff;
use App\Services\Payments\Refunds\MidtransRefundApi;
use App\Services\Payments\Refunds\MidtransRefundDriver;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P6-05` — THE SIXTH GATEWAY REFUND RAIL, AND THE ONE WHOSE CAPTURE REFERENCE THIS SERVER MINTS.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02: *"Implement supported refund rails through the existing financial
 * architecture. Respect provider capabilities, original captured payments, currency, partial
 * refunds, idempotency, authorization and confirmed provider settlement. **Never label an approved
 * request as refunded before genuine settlement evidence exists.** Missing credentials or provider
 * capabilities are genuine dependencies, not authorization to fabricate functionality."*
 *
 * WHAT MAKES MIDTRANS DIFFERENT FROM THE FIVE RAILS BEFORE IT, and why each half is driven here:
 *
 *  1. **THE CAPTURE REFERENCE IS A VALUE THIS SERVER MINTS, SO NOTHING IS CAUGHT FROM A PROVIDER.**
 *     `Midtrans\Transaction::refund()` documents its id as *"Order ID or transaction ID"*, so the
 *     `$orderID` `processMidtrans()` already mints and sends IS the reference. §A drives the handoff
 *     remembering it at initiation and binding it at the return, and the three agreements that keep
 *     a partly caller-derived reference bound to the right order.
 *  2. **AN ACCEPTED REFUND IS `PENDING`, AND `SETTLED` IS UNREACHABLE — like Xendit, for a different
 *     measured reason.** Midtrans reports an accepted refund as processed but gives this platform no
 *     asynchronous confirmation and there is no Midtrans refund webhook in `routes/`. §B drives the
 *     accepted case and §E asserts from source that the driver never calls `RefundOutcome::settled()`.
 *  3. **A PROVIDER REFUSAL ARRIVES AS A THROW AND BECOMES A DEFINITE `REJECTED`.** `ApiRequestor`
 *     raises on any `4xx`, and Midtrans's refund-refusal codes (`412`, `414`) are in that range. §B
 *     drives a `4xx` refusal to `REJECTED` and a transport throw to `UNAVAILABLE`, which is the
 *     distinction `RefundOutcome` exists to keep.
 *  4. **THE ENVIRONMENT IS NOT A CREDENTIAL; THE REFUND MATCHES THE CHARGE.** There is no
 *     `midtrans_mode` setting — `processMidtrans()` hardcodes sandbox — so the refund uses sandbox
 *     too. §E asserts the SDK class sets `isProduction = false` and sets the key per call, because
 *     `Midtrans\Config` is wholly static.
 *
 * NO EGRESS, AND §E ASSERTS IT FROM THE SOURCE. CLAUDE.md §3: this container has outbound egress and
 * a lane has already sent a fabricated credential to a live payment provider from here. The provider
 * conversation is an interface ({@see MidtransRefundApi}), the only class that names the SDK is
 * `MidtransSdkRefundApi`, and no test binds it.
 */
class MidtransGatewayRefundTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private FakeMidtransRefundApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeMidtransRefundApi();
        $this->app->instance(MidtransRefundApi::class, $this->provider);
    }

    /*
    |--------------------------------------------------------------------------
    | §A — the handoff: how the minted order id reaches the order
    |--------------------------------------------------------------------------
    */

    /** PREMISE: six gateways have a rail, and the contract-bearing rest still do not. */
    public function test_premise_midtrans_is_the_sixth_gateway_with_a_refund_rail(): void
    {
        $registry = app(RefundDriverRegistry::class);

        $this->assertSame(
            ['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'],
            $registry->paymentTypes()
        );
        $this->assertInstanceOf(MidtransRefundDriver::class, $registry->for('midtrans'));
        $this->assertInstanceOf(MidtransRefundDriver::class, $registry->for('Midtrans'),
            'the registry normalises, so even though the column stores the lower-case spelling a '
            . 'capital one must still resolve.');
        $this->assertNull($registry->for('paypal'),
            'the negative half: a gateway with a contract here but no driver must still resolve to '
            . 'none.');
    }

    /**
     * PREMISE: the minted order id really is sent to Midtrans at initiation AND handed to this rail.
     *
     * Asserted over comment-stripped source because §A drives `remember()` directly, so the whole
     * storefront half of the rail could be missing from `processMidtrans()` and every other case
     * here would still pass — the shape CLAUDE.md calls a test that passes for the wrong reason.
     */
    public function test_premise_the_minted_order_id_is_sent_and_handed_to_the_rail(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString("'order_id' => \$orderID", $initiation,
            'PREMISE: `processMidtrans()` sends Midtrans the order id this server mints. If this '
            . 'has gone, the rail has lost the value it is built on.');

        $this->assertStringContainsString('MidtransCaptureHandoff::class)->remember(', $initiation,
            'PREMISE: `processMidtrans()` must hand that order id to this rail, or no midtrans order '
            . 'ever gets a capture reference and every refund refuses for want of evidence.');

        /* AND THE RAIL IS BOUND AT THE SHARED STOREFRONT DOOR, through the registry — not by a
           per-rail block in `processMidtrans()`, which is a redirect gateway whose order is written
           on the return. */
        $door = $this->sourceWithoutComments(base_path('app/Http/Controllers/PaymentController.php'));

        $this->assertStringContainsString('CaptureHandoffRegistry::class)->bindToOrder(', $door,
            'PREMISE: the storefront return binds every handoff through the registry, which is where '
            . 'a midtrans order finally exists.');
    }

    /** The column stores the LOWER-CASE spelling, and the rail normalises regardless. */
    public function test_premise_the_column_stores_the_lower_case_spelling(): void
    {
        $this->assertSame('midtrans', MidtransCaptureHandoff::GATEWAY);

        $service = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString("case 'midtrans':", $service,
            'PREMISE: the dispatcher\'s own case label is the lower-case one, so unlike Braintree '
            . 'and Xendit there is no capital reaching orders.payment_type here.');
    }

    /** The handoff has a key of its own, not one any other feature writes. */
    public function test_the_rail_has_its_own_session_key(): void
    {
        $this->assertSame('ss_midtrans_capture_reference', MidtransCaptureHandoff::SESSION_KEY);
    }

    /** The minted order id is bound to the order, store-scoped under the normalised label. */
    public function test_the_minted_order_id_is_bound_to_the_order(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->midtransOrder($store);
        $handoff = app(MidtransCaptureHandoff::class);

        $this->assertTrue($handoff->remember('42-20261212090000', $store->id, 'nonce-1'));
        $this->assertTrue($handoff->bindToOrder($order, 'nonce-1'));

        $this->assertSame('42-20261212090000', $handoff->referenceFor($order));
        $this->assertSame('42-20261212090000',
            GatewayReference::referenceFor($store->id, 'midtrans', $order->id));
    }

    /** An order paid another way must not carry this gateway's capture reference. */
    public function test_an_order_paid_another_way_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $cash = $this->midtransOrder($store, ['payment_type' => 'cod']);
        $handoff = app(MidtransCaptureHandoff::class);

        $handoff->remember('42-20261212090000', $store->id, 'nonce-1');

        $this->assertFalse($handoff->bindToOrder($cash, 'nonce-1'),
            'a cod order carrying a gateway capture reference would offer a gateway refund for cash '
            . 'the merchant is holding in a bag.');
        $this->assertNull(GatewayReference::referenceFor($store->id, 'midtrans', $cash->id));
    }

    /** A reference minted for another checkout is refused. */
    public function test_a_reference_minted_for_another_checkout_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->midtransOrder($store);
        $handoff = app(MidtransCaptureHandoff::class);

        $handoff->remember('42-20261212090000', $store->id, 'nonce-one');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-two'));
        $this->assertNull($handoff->referenceFor($order));
    }

    /** And a reference minted for another store is refused. */
    public function test_a_reference_minted_for_another_store_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        [, $other] = $this->makeTenant();
        $order = $this->midtransOrder($store);
        $handoff = app(MidtransCaptureHandoff::class);

        $handoff->remember('42-20261212090000', $other->id, 'nonce-x');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-x'),
            'the credential a refund is made with is the capture\'s own store\'s, so a reference '
            . 'recorded against the wrong store is a refund drawn from the wrong tenant\'s midtrans '
            . 'account.');
    }

    /** Single use, whatever the verdict. */
    public function test_the_remembered_reference_is_used_once(): void
    {
        [, $store] = $this->makeTenant();
        $first = $this->midtransOrder($store);
        $second = $this->midtransOrder($store);
        $handoff = app(MidtransCaptureHandoff::class);

        $handoff->remember('42-20261212090000', $store->id, 'nonce-once');
        $this->assertTrue($handoff->bindToOrder($first, 'nonce-once'));
        $this->assertFalse($handoff->bindToOrder($second, 'nonce-once'),
            'a second order in the same session must not inherit the first order\'s capture.');

        $this->assertNull(GatewayReference::referenceFor($store->id, 'midtrans', $second->id));
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the driver, and the provider facts that decide its answers
    |--------------------------------------------------------------------------
    */

    /**
     * AN ACCEPTED MIDTRANS REFUND IS `PENDING`, AND THERE IS NO PATH TO `SETTLED` — the money
     * assertion of this file.
     */
    public function test_an_accepted_refund_is_pending_and_can_never_become_a_settlement(): void
    {
        $this->orderWithACapture();

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::PENDING, $outcome->state,
            'Midtrans gives this platform no asynchronous confirmation and there is no refund '
            . 'webhook, so settlement cannot be established and `I6` forbids claiming it. Reason: '
            . $outcome->reason);
        $this->assertSame('rfd_default', $outcome->providerReference);
        $this->assertFalse($outcome->isGenuineSettlement());
        $this->assertStringContainsString('does not report a refund\'s completion', $outcome->reason,
            'and the merchant is told WHY it is not settled, not merely that it is not.');
    }

    /** A `4xx` from Midtrans is a DEFINITE refusal, named with its code and never a retry. */
    public function test_a_provider_refusal_is_rejected_with_its_status_code(): void
    {
        $this->orderWithACapture();
        $this->provider->refund = [
            'accepted' => false, 'refused' => true, 'status_code' => '412', 'reference' => null,
        ];

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('412', $outcome->reason,
            'Midtrans 412 is "cannot modify the status of the transaction"; an operator looks the '
            . 'code up, so it belongs in the refusal.');
    }

    /** Accepted but naming nothing is `UNAVAILABLE` and not `PENDING`. */
    public function test_an_accepted_refund_that_names_nothing_is_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->refund = [
            'accepted' => true, 'refused' => false, 'status_code' => '200', 'reference' => null,
        ];

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertNull($outcome->providerReference,
            'a refund nothing can point at cannot be reconciled, and there is no webhook to supply '
            . 'the identifier later.');
    }

    /** The derived idempotency key reaches Midtrans as its `refund_key`, where rule 2 is met. */
    public function test_the_derived_idempotency_key_reaches_the_provider(): void
    {
        $this->orderWithACapture();

        $this->refund(10000, 'IDR', 'ss-refund-abc123');

        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('ss-refund-abc123', $this->provider->refundCalls[0]['refund_key'],
            'Midtrans keys idempotency on refund_key — "the same refund id cannot be reused again" '
            . '— and a platform-side guard cannot undo a call the provider already accepted.');
        $this->assertSame('42-20261212090000', $this->provider->refundCalls[0]['order_id'],
            'and the refund names the minted order id directly — no hop.');
    }

    /** THE CEILING IS THE CAPTURE LESS THE CUMULATIVE REFUNDED TOTAL, IN ONE CALL. */
    public function test_the_ceiling_is_the_capture_less_what_midtrans_reports_refunded(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = [
            'found' => true, 'status' => 'partial_refund', 'amount' => '540.00',
            'currency' => 'IDR', 'refunded' => '500.00',
        ];

        $driver = app(MidtransRefundDriver::class);

        $tooMuch = $driver->refund('42-20261212090000', 4001, 'IDR', 'idem-over');
        $this->assertSame(RefundOutcome::REJECTED, $tooMuch->state, $tooMuch->reason);
        $this->assertStringContainsString('has not already been given back', $tooMuch->reason);
        $this->assertEmpty($this->provider->refundCalls,
            'and nothing was sent to the provider: the ceiling is checked before the call.');

        $exactly = $driver->refund('42-20261212090000', 4000, 'IDR', 'idem-exact');
        $this->assertSame(RefundOutcome::PENDING, $exactly->state, $exactly->reason);
    }

    /** A FULLY REFUNDED TRANSACTION IS REJECTED outright, with its own status named. */
    public function test_a_fully_refunded_transaction_is_rejected(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = [
            'found' => true, 'status' => 'refund', 'amount' => '540.00',
            'currency' => 'IDR', 'refunded' => '540.00',
        ];

        $outcome = $this->refund(1);

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('already fully refunded', $outcome->reason);
        $this->assertEmpty($this->provider->refundCalls);
    }

    /** A partial_refund that names no refunded total is UNAVAILABLE, not an assumed zero. */
    public function test_a_partial_refund_with_no_refunded_total_is_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = [
            'found' => true, 'status' => 'partial_refund', 'amount' => '540.00',
            'currency' => 'IDR', 'refunded' => null,
        ];

        $outcome = $this->refund(100);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertEmpty($this->provider->refundCalls,
            'an understated already-refunded total is how a second refund over-pays, so an '
            . 'unestablished one refuses rather than assuming zero.');
    }

    /** A settlement with no refunds yet has the whole capture as its ceiling. */
    public function test_a_settlement_with_no_prior_refund_allows_the_whole_capture(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = [
            'found' => true, 'status' => 'settlement', 'amount' => '540.00',
            'currency' => 'IDR', 'refunded' => null,
        ];

        $this->assertSame(RefundOutcome::PENDING, $this->refund(54000)->state,
            'an absent refunded figure on an ordinary paid status is a true zero — Midtrans reports '
            . 'it only once a refund exists — so the whole 540.00 is refundable.');
        $this->assertSame(RefundOutcome::REJECTED, $this->refund(54001)->state,
            'and one minor unit more than the capture is refused.');
    }

    /** An invoice with no amount cannot be a ceiling. */
    public function test_a_transaction_with_no_amount_is_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = [
            'found' => true, 'status' => 'settlement', 'amount' => null,
            'currency' => 'IDR', 'refunded' => null,
        ];

        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(100)->state);
    }

    /** `settlement` and `capture` are both refundable money-received states. */
    public function test_settlement_and_capture_are_both_refundable(): void
    {
        foreach ([MidtransRefundDriver::STATUS_SETTLEMENT, MidtransRefundDriver::STATUS_CAPTURE] as $status) {
            $this->provider = new FakeMidtransRefundApi();
            $this->app->instance(MidtransRefundApi::class, $this->provider);
            $this->orderWithACapture();
            $this->provider->capture = [
                'found' => true, 'status' => $status, 'amount' => '540.00',
                'currency' => 'IDR', 'refunded' => null,
            ];

            $this->assertSame(RefundOutcome::PENDING, $this->refund(100)->state,
                $status . ' is a money-received state and must be refundable.');
        }
    }

    /** A payment that was never completed is REJECTED, with its status named. */
    public function test_a_payment_that_was_never_completed_is_rejected_with_its_status(): void
    {
        foreach (MidtransRefundDriver::NEVER_PAID as $status) {
            $this->provider = new FakeMidtransRefundApi();
            $this->app->instance(MidtransRefundApi::class, $this->provider);
            $this->orderWithACapture();
            $this->provider->capture = [
                'found' => true, 'status' => $status, 'amount' => '540.00',
                'currency' => 'IDR', 'refunded' => null,
            ];

            $outcome = $this->refund(100);

            $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $status);
            $this->assertStringContainsString($status, $outcome->reason, $status);
            $this->assertEmpty($this->provider->refundCalls, $status);
        }
    }

    /** A chargeback is REJECTED, because refunding it pays the customer twice. */
    public function test_a_payment_the_bank_has_already_reclaimed_is_rejected(): void
    {
        foreach (MidtransRefundDriver::ALREADY_RECLAIMED as $status) {
            $this->provider = new FakeMidtransRefundApi();
            $this->app->instance(MidtransRefundApi::class, $this->provider);
            $this->orderWithACapture();
            $this->provider->capture = [
                'found' => true, 'status' => $status, 'amount' => '540.00',
                'currency' => 'IDR', 'refunded' => null,
            ];

            $outcome = $this->refund(100);

            $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $status);
            $this->assertStringContainsString('pay them a second time', $outcome->reason, $status);
            $this->assertStringContainsString($status, $outcome->reason, $status);
            $this->assertEmpty($this->provider->refundCalls, $status);
        }
    }

    /** A status this rail's lifecycle does not contain is UNAVAILABLE and names the provider's word. */
    public function test_an_unknown_status_is_unavailable_and_names_it(): void
    {
        foreach (['authorize', 'a-state-midtrans-adds-next-year'] as $status) {
            $this->provider = new FakeMidtransRefundApi();
            $this->app->instance(MidtransRefundApi::class, $this->provider);
            $this->orderWithACapture();
            $this->provider->capture = [
                'found' => true, 'status' => $status, 'amount' => '540.00',
                'currency' => 'IDR', 'refunded' => null,
            ];

            $outcome = $this->refund(100);

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $status);
            $this->assertStringContainsString($status, $outcome->reason,
                $status . ': the provider\'s own word belongs in the refusal, or an operator cannot '
                . 'look it up. Guessing a refund or a refusal for a state this rail does not know is '
                . 'the thing the UNAVAILABLE arm exists to prevent.');
            $this->assertEmpty($this->provider->refundCalls, $status);
        }
    }

    /** A transaction Midtrans will not return, and one with no status, are both UNAVAILABLE. */
    public function test_a_missing_transaction_and_a_stateless_one_are_unavailable(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = ['found' => false, 'status' => null, 'amount' => null, 'currency' => null, 'refunded' => null];
        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(100)->state);

        $this->provider->capture = ['found' => true, 'status' => null, 'amount' => '540.00', 'currency' => 'IDR', 'refunded' => null];
        $outcome = $this->refund(100);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('named no state', $outcome->reason);

        $this->assertEmpty($this->provider->refundCalls);
    }

    /** A CURRENCY DISAGREEMENT IS REFUSED AND NOTHING IS CONVERTED. */
    public function test_a_currency_disagreement_is_refused_and_nothing_is_converted(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = [
            'found' => true, 'status' => 'settlement', 'amount' => '540.00',
            'currency' => 'USD', 'refunded' => null,
        ];

        $outcome = $this->refund(100, 'IDR');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('USD', $outcome->reason);
        $this->assertStringContainsString('IDR', $outcome->reason);
        $this->assertEmpty($this->provider->refundCalls);
    }

    /** A TRANSPORT throw in either half is UNAVAILABLE, and both halves are driven. */
    public function test_a_provider_failure_is_unavailable_in_every_half(): void
    {
        $this->orderWithACapture();

        $this->provider->throwOnCapture = new \RuntimeException('capture half');
        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(100)->state);
        $this->provider->throwOnCapture = null;

        $this->provider->throwOnRefund = new \RuntimeException('refund half');
        $outcome = $this->refund(100);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringNotContainsString('refund half', $outcome->reason,
            'a provider exception message can carry request fragments and must not reach a '
            . 'merchant\'s screen.');
    }

    /** THE CREDENTIAL COMES FROM THE CAPTURE'S OWN STORE, never from the caller or a session. */
    public function test_the_credential_comes_from_the_captures_own_store(): void
    {
        $this->orderWithACapture();

        /* A SECOND store with its own key, which must not be the one used. */
        [, $other] = $this->makeTenant();
        $this->settingFor($other, 'midtrans_secret_key', 'SB-Mid-server-WRONG_TENANT');

        $this->refund(100);

        $this->assertSame(['server_key' => 'SB-Mid-server-CAPTURE_STORE'], $this->provider->credentialsUsed,
            'the refund must be drawn from the midtrans account that took the money, which is the '
            . 'store named on the capture row — not whichever store a session happens to resolve.');
    }

    /** A capture this platform never recorded is UNAVAILABLE and asks nobody. */
    public function test_an_unrecorded_capture_is_unavailable_and_asks_nobody(): void
    {
        $this->orderWithACapture();

        $outcome = app(MidtransRefundDriver::class)->refund('never-recorded', 100, 'IDR', 'idem-unk');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertNull($this->provider->credentialsUsed,
            'no provider call was made: this platform has no record of that capture, so it has no '
            . 'business taking money back from it.');
    }

    /** A store with no midtrans server key is UNAVAILABLE. */
    public function test_a_store_with_no_server_key_is_unavailable(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->midtransOrder($store);

        GatewayReference::recordBoundCapture(
            $store->id, 'midtrans', 'ord-nokey', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        $outcome = app(MidtransRefundDriver::class)->refund('ord-nokey', 100, 'IDR', 'idem-nokey');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('No Midtrans server key', $outcome->reason);
        $this->assertNull($this->provider->credentialsUsed);
    }

    /** The three input guards. */
    public function test_an_empty_reference_or_amount_or_currency_is_unavailable(): void
    {
        $driver = app(MidtransRefundDriver::class);

        foreach ([['  ', 100, 'IDR'], ['ord', 0, 'IDR'], ['ord', -5, 'IDR'], ['ord', 100, '  ']] as $case) {
            [$reference, $amount, $currency] = $case;

            $this->assertSame(
                RefundOutcome::UNAVAILABLE,
                $driver->refund($reference, $amount, $currency, 'idem-guard')->state,
                'guard case: ' . json_encode($case)
            );
        }

        $this->assertNull($this->provider->credentialsUsed);
    }

    /** The amount sent is in major units, and a zero-decimal currency is not divided. */
    public function test_the_amount_is_written_in_major_units_for_the_currency(): void
    {
        $this->orderWithACapture();

        $driver = app(MidtransRefundDriver::class);

        $driver->refund('42-20261212090000', 1070, 'IDR', 'idem-idr');
        $this->assertSame('10.70', $this->provider->refundCalls[0]['amount'],
            'IDR is not on the ISO zero-decimal list, so the platform holds it in hundredths and '
            . 'the provider figure is the exact inverse.');

        $this->provider->capture = [
            'found' => true, 'status' => 'settlement', 'amount' => '5000.00', 'currency' => 'VND', 'refunded' => null,
        ];
        $driver->refund('42-20261212090000', 1000, 'VND', 'idem-vnd');
        $this->assertSame('1000', $this->provider->refundCalls[1]['amount'],
            'VND has no minor unit, so 1000 dong is 1000 and not 10.00.');
    }

    /** Partial refunds are reported as supported. */
    public function test_the_driver_reports_partial_refunds_as_supported(): void
    {
        $this->assertTrue(app(MidtransRefundDriver::class)->supportsPartialRefund());
    }

    /*
    |--------------------------------------------------------------------------
    | §C — the executor: one conversion, and a label per gateway
    |--------------------------------------------------------------------------
    */

    public function test_a_midtrans_refund_is_recorded_under_its_own_gateway_label(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame('midtrans-refund', $executor->refundGatewayLabelFor('midtrans'));
        $this->assertSame('midtrans-refund', $executor->refundGatewayLabelFor('Midtrans'),
            'a capital spelling must normalise, or one order\'s two rows split across two labels.');
    }

    /** ONE conversion, and it is the ISO one — in both directions. */
    public function test_the_executor_converts_a_midtrans_amount_by_the_currency(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame(1070, $executor->minorUnitsFor('midtrans', 10.70, 'IDR'));
        $this->assertSame(1000, $executor->minorUnitsFor('midtrans', 1000.0, 'VND'),
            'VND has no minor unit, so 1000 dong is 1000 minor units and not 100000.');
        $this->assertSame(100000, $executor->minorUnitsFor('paypal', 1000.0, 'VND'),
            'and the inherited premise is unchanged for a gateway with no rail.');

        $this->assertSame(10.70, $executor->majorUnitsFor('midtrans', 1070, 'IDR'));
        $this->assertSame(1000.0, $executor->majorUnitsFor('midtrans', 1000, 'VND'),
            'the inverse must hold for the zero-decimal case too, or the over-refund guard reads a '
            . 'figure a hundred times out.');
    }

    /*
    |--------------------------------------------------------------------------
    | §D — the live refund door
    |--------------------------------------------------------------------------
    */

    /** The door leaves an accepted midtrans refund approved and unsettled — every refund on this rail. */
    public function test_the_door_does_not_mark_an_accepted_midtrans_refund_settled(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnAMidtransOrder();

        $body = $this->settle($merchant, $order, $refundId, '100.00');

        $this->assertSame(OrderRefundController::STATE_ACCEPT, (string) ($body['status'] ?? ''),
            'the door answered: ' . json_encode($body));
        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'Midtrans accepted it and this platform cannot see it complete. Recording REFUNDED here '
            . 'is exactly what `I6` forbids.'
        );
        $this->assertNotEmpty($this->provider->refundCalls,
            'PREMISE: the provider really was asked — otherwise this would pass against a rail that '
            . 'does nothing.');
    }

    /** THE PROVIDER IS ASKED FOR THE CAPPED FIGURE, never the posted one. */
    public function test_the_provider_is_asked_for_the_capped_figure_and_not_the_posted_one(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnAMidtransOrder();

        $this->settle($merchant, $order, $refundId, '999.00');

        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('100.00', $this->provider->refundCalls[0]['amount'],
            'the entitlement limit is the returned goods (100.00); a posted 999.00 must not reach '
            . 'the provider.');
    }

    /** THE IN-FLIGHT PAYOUT IS RECORDED, so a second press at a different figure is held back. */
    public function test_an_accepted_refund_records_the_money_in_flight(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAMidtransOrder();

        $this->settle($merchant, $order, $refundId, '100.00');

        $row = DB::table(GatewayReference::TABLE)
            ->where('store_id', $store->id)
            ->where('order_id', $order->id)
            ->where('gateway', 'midtrans-refund')
            ->first();

        $this->assertNotNull($row,
            'a PENDING refund records an in-flight row under the refund label, which is the '
            . 'P04-P6-04 guard: with no settlement to count, this is the only thing the entitlement '
            . 'cap can subtract so a second press does not over-pay.');
        $this->assertSame(GatewayReference::UNKNOWN, (string) $row->capture_state,
            'the money is in flight, not confirmed — the row does not claim it arrived.');
        $this->assertSame('10000', (string) $row->amount,
            'the asked figure is recorded in minor units (100.00 IDR, held in hundredths).');
    }

    /*
    |--------------------------------------------------------------------------
    | §E — the SDK lives in one class, and that class is tenant-safe
    |--------------------------------------------------------------------------
    */

    /**
     * NO CLASS IN THIS RAIL BUT THE API IMPLEMENTATION KNOWS MIDTRANS'S SDK.
     *
     * Comment-stripped, because CLAUDE.md §3 records eight occasions on which a census was satisfied
     * — or broken — by prose about the thing it measures, and this rail's own docblocks name the
     * SDK's classes while explaining that they must not appear in code there.
     */
    public function test_only_the_api_implementation_knows_about_the_midtrans_sdk(): void
    {
        $rail = [
            'MidtransCaptureHandoff.php', 'MidtransRefundApi.php', 'MidtransRefundDriver.php',
            'CaptureHandoff.php', 'CaptureHandoffRegistry.php', 'RefundDriverRegistry.php',
            'GatewayRefundExecutor.php', 'RefundOutcome.php', 'RefundDriver.php',
        ];

        foreach ($rail as $file) {
            $source = $this->sourceWithoutComments(
                base_path('app/Services/Payments/Refunds/' . $file)
            );

            $this->assertStringNotContainsString('Midtrans\\', $source,
                $file . ' names Midtrans\'s SDK namespace. This container has outbound egress and '
                . 'api.sandbox.midtrans.com is not in no_proxy, so a provider call written here '
                . 'would leave the container from a test run — and on this rail the call is a refund.');
        }

        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/MidtransSdkRefundApi.php')
        );

        foreach (['Midtrans\\Transaction', 'Midtrans\\Config'] as $sdk) {
            $this->assertStringContainsString($sdk, $implementation,
                'and the one class that IS allowed to must really hold the conversation, or this '
                . 'census would pass against a rail that talks to nobody.');
        }
    }

    /**
     * THE RAIL SETS THE KEY PER CALL AND PINS SANDBOX — measured, because `Midtrans\Config` is a
     * bare static with no per-object configuration to build.
     */
    public function test_the_rail_sets_the_key_per_call_and_matches_the_charge_environment(): void
    {
        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/MidtransSdkRefundApi.php')
        );

        $this->assertStringContainsString('Config::$serverKey =', $implementation,
            'the key is set from the credential passed in, immediately before the provider call — '
            . 'the only tenancy control available when the config is wholly static.');
        $this->assertStringContainsString('Config::$isProduction = false', $implementation,
            'the refund must use the SAME environment the charge did, and processMidtrans() hardcodes '
            . 'sandbox. A production refund would be accepted by the server that never took the money.');
        $this->assertStringNotContainsString('Config::$isProduction = true', $implementation,
            'there is no path to the production server on this rail while the charge is sandbox-only.');
    }

    /**
     * THE DRIVER CANNOT REACH A SETTLEMENT AT ALL — the source half of this file's money claim.
     *
     * Asserted from source as well as from behaviour because the behavioural cases above each drive
     * ONE provider answer, and "no answer produces SETTLED" is a statement about all of them.
     * `RefundOutcome::settled()` is the only way to a settled outcome (it throws without a provider
     * reference), so its absence from this driver is the whole proof.
     */
    public function test_the_driver_never_constructs_a_settled_outcome(): void
    {
        $driver = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/MidtransRefundDriver.php')
        );

        $this->assertStringNotContainsString('RefundOutcome::settled', $driver,
            'Midtrans gives this platform no asynchronous refund confirmation and there is no '
            . 'Midtrans refund webhook, so no settlement evidence exists for this rail to cite. If '
            . 'this line has been added, the evidence must have arrived — say where, in the '
            . 'driver\'s own note.');

        /* THE NEGATIVE CONTROL: a rail that CAN settle really does say so, or this assertion would
           pass against a codebase where nothing ever settles. */
        $stripe = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/StripeRefundDriver.php')
        );

        $this->assertStringContainsString('RefundOutcome::settled', $stripe,
            'premise broken: if no driver constructs a settled outcome, the assertion above is '
            . 'measuring nothing.');
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: Store, 1: Order} */
    private function orderWithACapture(): array
    {
        [, $store] = $this->makeTenant();
        $order = $this->midtransOrder($store);

        $this->settingFor($store, 'midtrans_secret_key', 'SB-Mid-server-CAPTURE_STORE');

        GatewayReference::recordBoundCapture(
            $store->id, 'midtrans', '42-20261212090000', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        return [$store, $order];
    }

    private function midtransOrder(Store $store, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            /* THE LOWER-CASE SPELLING, which is what the dispatcher's own case label stores. */
            'payment_type' => 'midtrans',
            'payment_status' => 'Paid',
            'currency_code' => 'IDR',
            'delivered_status' => 1,
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 801, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200,
                 'refunded_qty' => 1, 'refunded_value' => 100],
                ['product_id' => 802, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ], $overrides));
    }

    private function settingFor(Store $store, string $name, string $value): void
    {
        Setting::forceCreate([
            'name' => $name, 'value' => $value,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function refund(
        int $minorUnits,
        string $currency = 'IDR',
        string $key = 'ss-refund-abcdef0123456789abcdef0123456789',
        string $reference = '42-20261212090000'
    ): RefundOutcome {
        return app(MidtransRefundDriver::class)->refund($reference, $minorUnits, $currency, $key);
    }

    /** @return array{0: \App\Models\User, 1: Store, 2: Order, 3: int} */
    private function acceptedRefundOnAMidtransOrder(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->midtransOrder($store);
        $this->settingFor($store, 'midtrans_secret_key', 'SB-Mid-server-CAPTURE_STORE');

        GatewayReference::recordBoundCapture(
            $store->id, 'midtrans', '42-20261212090000', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        $refundId = DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'store_id' => $store->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'product_refund_id' => json_encode([801]),
            'product_refund_price' => 100,
            'refund_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* PREMISE: the ceiling really is the returned goods, so the capped figure is 100.00 and not
           the order total. Without this the cap case could pass for the wrong reason. */
        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit($order->fresh(), __METHOD__);

        $this->assertSame(100.0, round((float) $entitlement['limit'], 2),
            'PREMISE: one unit of Alpha worth 100.00 has come back, so the entitlement is 100.00. '
            . 'Basis: ' . (string) $entitlement['basis']);

        return [$merchant->fresh(), $store, $order->fresh(), (int) $refundId];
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

/**
 * THE PROVIDER, AS A RECORDING FAKE. It answers the two documented shapes {@see MidtransRefundApi}
 * declares and nothing else, so every branch of the driver is exercised with no socket opened.
 */
class FakeMidtransRefundApi implements MidtransRefundApi
{
    /** @var array{found: bool, status: ?string, amount: ?string, currency: ?string, refunded: ?string} */
    public array $capture = [
        'found' => true, 'status' => 'settlement', 'amount' => '540.00', 'currency' => 'IDR', 'refunded' => null,
    ];

    /** @var array{accepted: bool, refused: bool, status_code: ?string, reference: ?string} */
    public array $refund = [
        'accepted' => true, 'refused' => false, 'status_code' => '200', 'reference' => 'rfd_default',
    ];

    public ?\Throwable $throwOnCapture = null;
    public ?\Throwable $throwOnRefund = null;

    /** @var array{server_key: string}|null */
    public ?array $credentialsUsed = null;

    public ?string $captureAskedFor = null;

    /** @var list<array{order_id: string, amount: string, refund_key: string}> */
    public array $refundCalls = [];

    public function capture(array $credentials, string $orderId): array
    {
        $this->credentialsUsed = $credentials;
        $this->captureAskedFor = $orderId;

        if ($this->throwOnCapture !== null) {
            throw $this->throwOnCapture;
        }

        return $this->capture;
    }

    public function refund(array $credentials, string $orderId, string $amount, string $refundKey): array
    {
        $this->credentialsUsed = $credentials;
        $this->refundCalls[] = [
            'order_id' => $orderId, 'amount' => $amount, 'refund_key' => $refundKey,
        ];

        if ($this->throwOnRefund !== null) {
            throw $this->throwOnRefund;
        }

        return $this->refund;
    }
}
