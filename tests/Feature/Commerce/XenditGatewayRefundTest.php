<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Services\GatewayReference;
use App\Services\Payments\Refunds\GatewayRefundExecutor;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Services\Payments\Refunds\XenditCaptureHandoff;
use App\Services\Payments\Refunds\XenditRefundApi;
use App\Services\Payments\Refunds\XenditRefundDriver;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P6-05` — THE FOURTH GATEWAY REFUND RAIL, AND THE FIRST THAT CAN NEVER REPORT A SETTLEMENT.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02: *"Implement supported refund rails through the existing financial
 * architecture. Respect provider capabilities, original captured payments, currency, partial
 * refunds, idempotency, authorization and confirmed provider settlement. **Never label an approved
 * request as refunded before genuine settlement evidence exists.** Missing credentials or provider
 * capabilities are genuine dependencies, not authorization to fabricate functionality."*
 *
 * WHAT MAKES XENDIT DIFFERENT FROM THE THREE RAILS BEFORE IT, and why each half is driven here:
 *
 *  1. **THE INSTALLED CLIENT CANNOT SEE A REFUND'S STATUS, SO `SETTLED` IS UNREACHABLE.**
 *     `Xendit\Refund\Refund` — the model `createRefund()` and `getRefund()` both return — declares
 *     no `status`; only the WEBHOOK model `RefundCallbackData` does, and `routes/` has no Xendit
 *     refund webhook. §B drives the accepted case and §E asserts from source that the driver never
 *     calls `RefundOutcome::settled()`. Mollie's ordinary answer is PENDING; Xendit's ONLY answer
 *     is.
 *  2. **THE CEILING TAKES TWO CALLS**, because the invoice model carries no refunded or remaining
 *     figure — not even a `paid_amount`. §B drives the sum, the truncated list and the
 *     unfigured refund, and the last two are `UNAVAILABLE` rather than zero: an understated
 *     already-refunded total is how the second refund over-pays (`P04-P6-04`).
 *  3. **THE CREDENTIAL IS PROCESS-GLOBAL IN BOTH OF THIS REPOSITORY'S XENDIT CLIENTS.**
 *     `Xendit\Configuration::getDefaultConfiguration()` is a static singleton and every API
 *     object's constructor falls back to it; `App\Xendit\Xendit::setApiKey()` is static too. §E
 *     asserts that the rail's one SDK class builds its own `Configuration` and calls neither
 *     static — the control that stops a refund going out on another tenant's Xendit account.
 *  4. **THE GATEWAY SPELLING IS A TRAP**, as it was for Braintree: `orders.payment_type` stores
 *     `Xendit` with a capital. §A asserts the column's spelling and the rail's normalised one
 *     against the real list.
 *
 * NO EGRESS, AND §E ASSERTS IT FROM THE SOURCE. CLAUDE.md §3: this container has outbound egress
 * and a lane has already sent a fabricated credential to a live payment provider from here. The
 * provider conversation is an interface ({@see XenditRefundApi}), the only class that names the SDK
 * is `XenditSdkRefundApi`, and no test binds it.
 */
class XenditGatewayRefundTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private FakeXenditRefundApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeXenditRefundApi();
        $this->app->instance(XenditRefundApi::class, $this->provider);
    }

    /*
    |--------------------------------------------------------------------------
    | §A — the handoff: how Xendit's invoice id reaches the order
    |--------------------------------------------------------------------------
    */

    /** PREMISE: four gateways have a rail, and the rest still do not. */
    public function test_premise_xendit_is_the_fourth_gateway_with_a_refund_rail(): void
    {
        $registry = app(RefundDriverRegistry::class);

        $this->assertSame(['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'], $registry->paymentTypes());
        $this->assertInstanceOf(XenditRefundDriver::class, $registry->for('xendit'));
        $this->assertInstanceOf(XenditRefundDriver::class, $registry->for('Xendit'),
            'the column stores the capital spelling, so the registry must resolve it.');
        $this->assertNull($registry->for('paypal'),
            'the negative half: a gateway with no driver must still resolve to none.');
    }

    /**
     * PREMISE: the identifier really was being written at initiation, under a key the storefront
     * and the plan path share, and the storefront return really had no reader for it.
     *
     * Asserted over comment-stripped source because a `grep` for the provider's id finds a WRITTEN
     * line that looks like a rail — the trap `MollieCaptureHandoff` records.
     */
    public function test_premise_the_invoice_was_already_persisted_under_a_shared_key(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString("Session()->put('invoice', \$invoice)", $initiation,
            'PREMISE: `processXendit()` keeps the invoice Xendit minted. If this line has gone, '
            . 'this rail has lost the value it is built on.');

        /* AND THE HANDOFF REALLY IS CALLED THERE. Without this the whole storefront half of the
           rail could be missing and every case in this file would still pass, because §A drives
           `remember()` directly -- the shape CLAUDE.md calls a test that passes for the wrong
           reason. */
        $this->assertStringContainsString('XenditCaptureHandoff::class)->remember(', $initiation,
            'PREMISE: `processXendit()` must hand the invoice id to this rail, or no storefront '
            . 'Xendit order ever gets a capture reference and every refund refuses for want of '
            . 'evidence.');

        $plan = $this->sourceWithoutComments(base_path('app/Http/Controllers/XenditPaymentController.php'));

        $this->assertStringContainsString("Session()->get('invoice')", $plan,
            'PREMISE: the PLAN path is the one reader of that key, which is why this rail uses its '
            . 'own — CaptureHandoff forgets its record on every return, and forgetting that key '
            . 'would break a merchant\'s plan purchase.');
    }

    /** The handoff uses its own key, not the one two other features share. */
    public function test_the_rail_does_not_reuse_the_shared_session_key(): void
    {
        $this->assertNotSame('invoice', XenditCaptureHandoff::SESSION_KEY);
        $this->assertSame('ss_xendit_capture_reference', XenditCaptureHandoff::SESSION_KEY);

        $handoff = app(XenditCaptureHandoff::class);
        $handoff->remember('inv_handoff', 11, 'nonce-key');

        $this->assertNull(session('invoice'),
            'the handoff must not write the key the plan purchase path depends on.');
        $this->assertIsArray(session(XenditCaptureHandoff::SESSION_KEY));
    }

    /**
     * THE SPELLING TRAP, BOTH HALVES. The column stores the capital; the rail normalises.
     */
    public function test_premise_the_column_stores_the_capital_spelling_and_the_rail_normalises(): void
    {
        $this->assertSame('xendit', XenditCaptureHandoff::GATEWAY);

        $controller = $this->sourceWithoutComments(base_path('app/Http/Controllers/PaymentController.php'));

        $this->assertStringContainsString("'Xendit'", $controller,
            'PREMISE: `getValidPaymentTypes()` accepts the CAPITAL spelling, so that is what '
            . 'reaches `orders.payment_type` and what every comparison in the rail must normalise.');

        $service = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString("case 'Xendit':", $service,
            'PREMISE: and the dispatcher\'s own case label is the capital one.');
    }

    public function test_the_invoice_kept_at_initiation_is_bound_to_the_order(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->xenditOrder($store);

        $handoff = app(XenditCaptureHandoff::class);

        $this->assertTrue($handoff->remember('inv_capture_alpha', $store->id, 'nonce-alpha'));
        $this->assertTrue($handoff->bindToOrder($order, 'nonce-alpha'),
            'the order\'s payment_type is the CAPITAL `Xendit`; a handoff that compared it raw '
            . 'would refuse every real order.');

        $this->assertSame('inv_capture_alpha', $handoff->referenceFor($order));
        $this->assertSame(
            'inv_capture_alpha',
            (string) DB::table(GatewayReference::TABLE)
                ->where('store_id', $store->id)->where('gateway', 'xendit')->value('reference'),
            'the row must be written store-scoped under this gateway\'s normalised label.'
        );
    }

    public function test_a_reference_minted_for_another_checkout_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->xenditOrder($store);

        $handoff = app(XenditCaptureHandoff::class);
        $handoff->remember('inv_other_checkout', $store->id, 'nonce-one');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-two'));
        $this->assertNull($handoff->referenceFor($order));
    }

    public function test_an_order_paid_another_way_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $cash = $this->xenditOrder($store, ['payment_type' => 'cod']);

        $handoff = app(XenditCaptureHandoff::class);
        $handoff->remember('inv_not_this_order', $store->id, 'nonce-same');

        $this->assertFalse($handoff->bindToOrder($cash, 'nonce-same'),
            'a cod order carrying a gateway capture reference would offer a gateway refund for '
            . 'cash the merchant is holding in a bag.');
    }

    public function test_a_reference_minted_for_another_store_is_refused(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $order = $this->xenditOrder($storeB);

        $handoff = app(XenditCaptureHandoff::class);
        $handoff->remember('inv_other_store', $storeA->id, 'nonce-x');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-x'));
        $this->assertNull($handoff->referenceFor($order));
    }

    public function test_the_remembered_reference_is_used_once(): void
    {
        [, $store] = $this->makeTenant();
        $first = $this->xenditOrder($store);
        $second = $this->xenditOrder($store);

        $handoff = app(XenditCaptureHandoff::class);
        $handoff->remember('inv_single_use', $store->id, 'nonce-once');

        $this->assertTrue($handoff->bindToOrder($first, 'nonce-once'));
        $this->assertFalse($handoff->bindToOrder($second, 'nonce-once'));
        $this->assertNull($handoff->referenceFor($second));
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the driver, and the provider facts that decide its answers
    |--------------------------------------------------------------------------
    */

    /**
     * AN ACCEPTED XENDIT REFUND IS `PENDING`, AND THERE IS NO PATH TO `SETTLED` — the money
     * assertion of this whole file.
     */
    public function test_an_accepted_refund_is_pending_and_can_never_become_a_settlement(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 10000, 'IDR', 'idem-accept');

        $this->assertSame(RefundOutcome::PENDING, $outcome->state,
            'the installed Xendit client declares no refund status, so settlement cannot be '
            . 'established and `I6` forbids claiming it. Reason: ' . $outcome->reason);
        $this->assertSame('rfd_default', $outcome->providerReference);
        $this->assertFalse($outcome->isGenuineSettlement());
        $this->assertStringContainsString('does not report a refund\'s status', $outcome->reason,
            'and the merchant is told WHY it is not settled, not merely that it is not.');
    }

    /** Xendit's own refusal code is a definite no. */
    public function test_a_refund_xendit_names_a_failure_code_for_is_rejected(): void
    {
        $this->orderWithACapture();

        $this->provider->refund = [
            'success' => true, 'id' => 'rfd_failed', 'amount' => '100.00',
            'currency' => 'IDR', 'failure_code' => 'INSUFFICIENT_BALANCE',
        ];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 10000, 'IDR', 'idem-fail');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('INSUFFICIENT_BALANCE', $outcome->reason);
    }

    /**
     * ACCEPTED WITHOUT AN IDENTIFIER IS `UNAVAILABLE` AND NOT `PENDING`.
     *
     * A refund nothing can point at cannot be reconciled, and this platform has no webhook that
     * would later supply the identifier — so "in flight" would be a claim with no subject.
     */
    public function test_an_answer_that_names_no_refund_is_unavailable(): void
    {
        $this->orderWithACapture();

        $this->provider->refund = [
            'success' => true, 'id' => null, 'amount' => '100.00',
            'currency' => 'IDR', 'failure_code' => null,
        ];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 10000, 'IDR', 'idem-nameless');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertNull($outcome->providerReference);
    }

    /** The derived idempotency key reaches Xendit, which is where rule 2 is actually met. */
    public function test_the_derived_idempotency_key_reaches_the_provider(): void
    {
        $this->orderWithACapture();

        app(XenditRefundDriver::class)->refund('inv_capture', 10000, 'IDR', 'ss-refund-abc123');

        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('ss-refund-abc123', $this->provider->refundCalls[0]['idempotency_key'],
            'a platform-side guard cannot undo a call the provider already accepted, so the key '
            . 'must be the provider\'s own.');
        $this->assertSame('inv_capture', $this->provider->refundCalls[0]['invoice'],
            'and the refund names the invoice directly — no hop, unlike Stripe\'s session.');
        $this->assertSame(XenditRefundDriver::REASON, $this->provider->refundCalls[0]['reason'],
            'Xendit only accepts a reason from its own list, and the merchant\'s free text is not '
            . 'forwarded to a third party.');
    }

    /** THE CEILING IS THE CAPTURE LESS WHAT XENDIT LISTS AS ALREADY REFUNDED. */
    public function test_the_ceiling_is_the_invoice_less_the_refunds_xendit_lists(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'PAID', 'amount' => '540.00', 'currency' => 'IDR',
        ];
        $this->provider->refundsSoFar = ['refunded' => '500.00', 'count' => 2, 'complete' => true];

        $driver = app(XenditRefundDriver::class);

        $tooMuch = $driver->refund('inv_capture', 4001, 'IDR', 'idem-over');
        $this->assertSame(RefundOutcome::REJECTED, $tooMuch->state, $tooMuch->reason);
        $this->assertStringContainsString('has not already been given back', $tooMuch->reason);
        $this->assertEmpty($this->provider->refundCalls,
            'and nothing was sent to the provider: the ceiling is checked before the call.');

        $exactly = $driver->refund('inv_capture', 4000, 'IDR', 'idem-exact');
        $this->assertSame(RefundOutcome::PENDING, $exactly->state, $exactly->reason);
    }

    /** A FULLY REFUNDED INVOICE REFUSES EVERYTHING, and zero is a ceiling rather than an unknown. */
    public function test_a_fully_refunded_invoice_refuses_everything(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'SETTLED', 'amount' => '540.00', 'currency' => 'IDR',
        ];
        $this->provider->refundsSoFar = ['refunded' => '540.00', 'count' => 1, 'complete' => true];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 1, 'IDR', 'idem-full');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertEmpty($this->provider->refundCalls);
    }

    /** More refunded than captured still refuses, and does not wrap into a positive ceiling. */
    public function test_more_refunded_than_captured_still_refuses(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'PAID', 'amount' => '100.00', 'currency' => 'IDR',
        ];
        $this->provider->refundsSoFar = ['refunded' => '150.00', 'count' => 2, 'complete' => true];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 1, 'IDR', 'idem-neg');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
    }

    /**
     * A TRUNCATED REFUND LIST IS `UNAVAILABLE`, NOT ZERO — the over-payment guard.
     *
     * The direction of the unknown is chosen on which error moves money: an understated
     * already-refunded total lets the second refund over-pay.
     */
    public function test_a_truncated_refund_list_refuses_rather_than_understating_the_total(): void
    {
        $this->orderWithACapture();

        $this->provider->refundsSoFar = ['refunded' => '10.00', 'count' => 100, 'complete' => false];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-trunc');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('already been refunded', $outcome->reason);
        $this->assertEmpty($this->provider->refundCalls,
            'nothing may be sent while the ceiling is unknown.');
    }

    /** And a refunded total Xendit puts no figure on is the same refusal. */
    public function test_an_unfigured_refunded_total_is_unavailable(): void
    {
        $this->orderWithACapture();

        $this->provider->refundsSoFar = ['refunded' => null, 'count' => 1, 'complete' => true];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-nofig');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
    }

    /** An invoice with no amount cannot be a ceiling either. */
    public function test_an_invoice_with_no_amount_is_unavailable(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'PAID', 'amount' => null, 'currency' => 'IDR',
        ];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-noamt');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
    }

    /** BOTH PAID AND SETTLED ARE REFUNDABLE; the difference is a treasury fact. */
    public function test_a_paid_invoice_and_a_settled_one_are_both_refundable(): void
    {
        $this->orderWithACapture();

        foreach ([XenditRefundDriver::INVOICE_PAID, XenditRefundDriver::INVOICE_SETTLED] as $status) {
            $this->provider->capture = [
                'found' => true, 'status' => $status, 'amount' => '540.00', 'currency' => 'IDR',
            ];

            $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-' . $status);

            $this->assertSame(RefundOutcome::PENDING, $outcome->state,
                $status . ' must be refundable — refusing PAID would refuse every same-day refund. '
                . 'Reason: ' . $outcome->reason);
        }
    }

    /** An unpaid or expired invoice is REJECTED, with its own status named. */
    public function test_an_unpaid_or_expired_invoice_is_rejected_with_its_status(): void
    {
        $this->orderWithACapture();

        foreach ([XenditRefundDriver::INVOICE_PENDING, XenditRefundDriver::INVOICE_EXPIRED] as $status) {
            $this->provider->capture = [
                'found' => true, 'status' => $status, 'amount' => '540.00', 'currency' => 'IDR',
            ];

            $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-' . $status);

            $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
            $this->assertStringContainsString($status, $outcome->reason);
            $this->assertEmpty($this->provider->refundCalls);
        }
    }

    /**
     * THE CLIENT'S ENUM FALLBACK IS `UNAVAILABLE` AND DOES NOT PRINT ITSELF AT A MERCHANT.
     *
     * `ObjectSerializer::deserialize()` maps any value outside an enum's allowable list to
     * `end(getAllowableEnumValues())`, which for `InvoiceStatus` is the literal
     * `UNKNOWN_ENUM_VALUE`. So this rail's unrecognised-status refusal CANNOT quote Xendit's own
     * word, unlike Stripe's and Mollie's.
     */
    public function test_the_clients_unknown_enum_fallback_is_unavailable_and_is_not_shown(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => XenditRefundDriver::INVOICE_UNKNOWN,
            'amount' => '540.00', 'currency' => 'IDR',
        ];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-unknown');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertStringNotContainsString('UNKNOWN_ENUM_VALUE', $outcome->reason,
            'the client\'s own placeholder is not a provider state and must not be printed at a '
            . 'merchant as though it were.');
        $this->assertEmpty($this->provider->refundCalls);
    }

    /** An invoice Xendit does not return, and one with no status, are both UNAVAILABLE. */
    public function test_a_missing_invoice_and_a_stateless_one_are_unavailable(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = ['found' => false, 'status' => null, 'amount' => null, 'currency' => null];
        $this->assertSame(RefundOutcome::UNAVAILABLE,
            app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-missing')->state);

        $this->provider->capture = ['found' => true, 'status' => null, 'amount' => '540.00', 'currency' => 'IDR'];
        $this->assertSame(RefundOutcome::UNAVAILABLE,
            app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-nostatus')->state);

        $this->assertEmpty($this->provider->refundCalls);
    }

    /** A CURRENCY DISAGREEMENT IS REFUSED AND NOTHING IS CONVERTED. */
    public function test_a_currency_disagreement_is_refused_and_nothing_is_converted(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'PAID', 'amount' => '540.00', 'currency' => 'USD',
        ];

        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-fx');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('USD', $outcome->reason);
        $this->assertStringContainsString('IDR', $outcome->reason);
        $this->assertEmpty($this->provider->refundCalls);
    }

    /** A throw in EITHER half of the conversation is UNAVAILABLE, and both halves are driven. */
    public function test_a_provider_failure_is_unavailable_in_every_half(): void
    {
        $this->orderWithACapture();

        $this->provider->throwOnCapture = new \RuntimeException('capture half');
        $this->assertSame(RefundOutcome::UNAVAILABLE,
            app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-t1')->state);
        $this->provider->throwOnCapture = null;

        $this->provider->throwOnRefundsSoFar = new \RuntimeException('list half');
        $this->assertSame(RefundOutcome::UNAVAILABLE,
            app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-t2')->state);
        $this->provider->throwOnRefundsSoFar = null;

        $this->provider->throwOnRefund = new \RuntimeException('refund half');
        $outcome = app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-t3');
        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringNotContainsString('refund half', $outcome->reason,
            'a provider exception message can carry request fragments and must not reach a '
            . 'merchant\'s screen.');
    }

    /** THE CREDENTIAL COMES FROM THE CAPTURE'S OWN STORE, never from the caller or the session. */
    public function test_the_credential_comes_from_the_captures_own_store(): void
    {
        [$store] = $this->orderWithACapture();

        /* A SECOND store with its own key, which must not be the one used. */
        [, $other] = $this->makeTenant();
        $this->settingFor($other, 'Xendit_api_key', 'xnd_WRONG_TENANT');

        app(XenditRefundDriver::class)->refund('inv_capture', 100, 'IDR', 'idem-cred');

        $this->assertSame(['api_key' => 'xnd_CAPTURE_STORE_KEY'], $this->provider->credentialsUsed,
            'the refund must be drawn from the Xendit account that took the money, which is the '
            . 'store named on the capture row — not whichever store a session happens to resolve.');
    }

    public function test_an_unrecorded_capture_is_unavailable_and_asks_nobody(): void
    {
        $this->orderWithACapture();

        $outcome = app(XenditRefundDriver::class)->refund('inv_never_recorded', 100, 'IDR', 'idem-unk');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertNull($this->provider->credentialsUsed,
            'and no provider call was made: this platform has no record of that capture, so it has '
            . 'no business taking money back from it.');
    }

    public function test_a_store_with_no_xendit_key_is_unavailable(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->xenditOrder($store);

        GatewayReference::recordBoundCapture(
            $store->id, 'xendit', 'inv_nokey', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        $outcome = app(XenditRefundDriver::class)->refund('inv_nokey', 100, 'IDR', 'idem-nokey');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('No Xendit API key', $outcome->reason);
        $this->assertNull($this->provider->credentialsUsed);
    }

    public function test_an_empty_reference_or_amount_or_currency_is_unavailable(): void
    {
        $driver = app(XenditRefundDriver::class);

        foreach ([['', 100, 'IDR'], ['inv_x', 0, 'IDR'], ['inv_x', -5, 'IDR'], ['inv_x', 100, '  ']] as $case) {
            [$reference, $amount, $currency] = $case;

            $this->assertSame(
                RefundOutcome::UNAVAILABLE,
                $driver->refund($reference, $amount, $currency, 'idem-guard')->state,
                'guard case: ' . json_encode($case)
            );
        }

        $this->assertNull($this->provider->credentialsUsed);
    }

    /**
     * THE AMOUNT SENT TO XENDIT IS IN MAJOR UNITS, AND A ZERO-DECIMAL CURRENCY IS NOT DIVIDED.
     */
    public function test_the_amount_is_written_in_major_units_for_the_currency(): void
    {
        $this->orderWithACapture();

        $driver = app(XenditRefundDriver::class);

        $driver->refund('inv_capture', 1070, 'IDR', 'idem-idr');
        $this->assertSame('10.70', $this->provider->refundCalls[0]['amount'],
            'IDR is not on the ISO zero-decimal list, so the platform holds it in hundredths and '
            . 'the provider figure is the exact inverse.');

        $this->provider->capture = [
            'found' => true, 'status' => 'PAID', 'amount' => '5000.00', 'currency' => 'VND',
        ];
        $driver->refund('inv_capture', 1000, 'VND', 'idem-vnd');
        $this->assertSame('1000', $this->provider->refundCalls[1]['amount'],
            'VND has no minor unit, so 1000 dong is 1000 and not 10.00.');
    }

    /*
    |--------------------------------------------------------------------------
    | §C — the executor: one conversion, and a label per gateway
    |--------------------------------------------------------------------------
    */

    public function test_a_xendit_refund_is_recorded_under_its_own_gateway_label(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame('xendit-refund', $executor->refundGatewayLabelFor('xendit'));
        $this->assertSame('xendit-refund', $executor->refundGatewayLabelFor('Xendit'),
            'the column\'s capital spelling must normalise, or one order\'s two rows split across '
            . 'two gateway labels.');
    }

    /** ONE conversion, and it is the ISO one — in both directions. */
    public function test_the_executor_converts_a_xendit_amount_by_the_currency(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame(1070, $executor->minorUnitsFor('Xendit', 10.70, 'IDR'));
        $this->assertSame(1000, $executor->minorUnitsFor('Xendit', 1000.0, 'VND'),
            'VND has no minor unit, so 1000 dong is 1000 minor units and not 100000.');
        $this->assertSame(100000, $executor->minorUnitsFor('paypal', 1000.0, 'VND'),
            'and the inherited premise is unchanged for a gateway with no rail.');

        $this->assertSame(10.70, $executor->majorUnitsFor('Xendit', 1070, 'IDR'));
        $this->assertSame(1000.0, $executor->majorUnitsFor('Xendit', 1000, 'VND'),
            'the inverse must hold for the zero-decimal case too, or the over-refund guard reads '
            . 'a figure a hundred times out.');
    }

    /*
    |--------------------------------------------------------------------------
    | §D — the live refund door
    |--------------------------------------------------------------------------
    */

    /**
     * THE DOOR LEAVES AN ACCEPTED XENDIT REFUND APPROVED AND UNSETTLED — which on this rail is
     * every refund, not an edge case.
     */
    public function test_the_door_does_not_mark_an_accepted_xendit_refund_settled(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAXenditOrder();

        $body = $this->settle($merchant, $order, $refundId, '100.00');

        $this->assertSame(OrderRefundController::STATE_ACCEPT, (string) ($body['status'] ?? ''),
            'the door answered: ' . json_encode($body));
        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'Xendit accepted it and this platform cannot see it complete. Recording REFUNDED here '
            . 'is exactly what `I6` forbids.'
        );
        $this->assertNotEmpty($this->provider->refundCalls,
            'PREMISE: the provider really was asked — otherwise this would pass against a rail '
            . 'that does nothing.');
    }

    /** The durable record says PENDING, which is where an operator finishes the story. */
    public function test_the_audit_row_records_that_xendit_has_not_confirmed_it(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAXenditOrder();

        $this->settle($merchant, $order, $refundId, '100.00');

        $row = DB::table('audit_logs')->orderByDesc('id')->first();

        $this->assertNotNull($row, 'PREMISE: the refund wrote an audit row');
        $this->assertStringContainsString('"gateway_refund_state":"pending"', (string) $row->new_values);
    }

    /** THE PROVIDER IS ASKED FOR THE CAPPED FIGURE, never the posted one. */
    public function test_the_provider_is_asked_for_the_capped_figure_and_not_the_posted_one(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAXenditOrder();

        $this->settle($merchant, $order, $refundId, '999.00');

        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('100.00', $this->provider->refundCalls[0]['amount'],
            'the entitlement limit is the returned goods (100.00); a posted 999.00 must not reach '
            . 'the provider.');
    }

    /*
    |--------------------------------------------------------------------------
    | §E — the SDK lives in exactly one class, and that class is tenant-safe
    |--------------------------------------------------------------------------
    */

    /**
     * NO CLASS IN THIS RAIL BUT THE API IMPLEMENTATION KNOWS XENDIT'S SDK.
     *
     * Comment-stripped, because CLAUDE.md §3 records eight occasions on which a census was
     * satisfied — or broken — by prose about the thing it measures, and this rail's own docblocks
     * name every SDK class while explaining that they must not appear there.
     */
    public function test_only_the_api_implementation_knows_about_the_xendit_sdk(): void
    {
        $rail = [
            'XenditCaptureHandoff.php', 'XenditRefundApi.php', 'XenditRefundDriver.php',
            'CaptureHandoff.php', 'CaptureHandoffRegistry.php', 'RefundDriverRegistry.php',
            'GatewayRefundExecutor.php', 'RefundOutcome.php', 'RefundDriver.php',
        ];

        foreach ($rail as $file) {
            $source = $this->sourceWithoutComments(
                base_path('app/Services/Payments/Refunds/' . $file)
            );

            foreach (['Xendit\\Refund', 'Xendit\\Invoice', 'Xendit\\Configuration', 'App\\Xendit'] as $sdk) {
                $this->assertStringNotContainsString($sdk, $source,
                    $file . ' names a Xendit client. This container has outbound egress and '
                    . 'api.xendit.co is not in no_proxy, so a provider call written here would '
                    . 'leave the container from a test run.');
            }
        }

        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/XenditSdkRefundApi.php')
        );

        foreach (['Xendit\\Refund\\RefundApi', 'Xendit\\Invoice\\InvoiceApi'] as $sdk) {
            $this->assertStringContainsString($sdk, $implementation,
                'and the one class that IS allowed to must really hold the conversation, or this '
                . 'census would pass against a rail that talks to nobody.');
        }
    }

    /**
     * THE RAIL NEVER SETS A PROCESS-GLOBAL XENDIT KEY — measured, because both clients in this
     * repository offer one.
     *
     * `Xendit\Configuration::getDefaultConfiguration()` is a static singleton and every API
     * object's constructor falls back to it, so `setXenditKey()` or a bare `new RefundApi()`
     * followed by `setApiKey()` would set one store's key for the whole process.
     */
    public function test_the_rail_builds_its_own_configuration_and_sets_no_global_key(): void
    {
        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/XenditSdkRefundApi.php')
        );

        $this->assertStringContainsString('new Configuration()', $implementation,
            'a configuration of the rail\'s own is the control that keeps one store\'s key out of '
            . 'another store\'s refund.');

        foreach (['setXenditKey', 'getDefaultConfiguration'] as $global) {
            $this->assertStringNotContainsString($global, $implementation,
                'the rail must not touch the process-global Xendit configuration: a refund would '
                . 'then be drawn from whichever store\'s key was set last.');
        }
    }

    /**
     * AND THE DRIVER CANNOT REACH A SETTLEMENT AT ALL — the source half of this file's money claim.
     *
     * Asserted from source as well as from behaviour because the behavioural cases above each
     * drive ONE provider answer, and "no answer produces SETTLED" is a statement about all of
     * them. `RefundOutcome::settled()` is the only way to a settled outcome (it throws without a
     * provider reference), so its absence from this driver is the whole proof.
     */
    public function test_the_driver_never_constructs_a_settled_outcome(): void
    {
        $driver = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/XenditRefundDriver.php')
        );

        $this->assertStringNotContainsString('RefundOutcome::settled', $driver,
            'the installed Xendit client declares no refund status and there is no Xendit refund '
            . 'webhook, so no settlement evidence exists for this rail to cite. If this line has '
            . 'been added, the evidence must have arrived — say where, in the driver\'s own note.');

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
        $order = $this->xenditOrder($store);

        $this->settingFor($store, 'Xendit_api_key', 'xnd_CAPTURE_STORE_KEY');

        GatewayReference::recordBoundCapture(
            $store->id, 'xendit', 'inv_capture', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        return [$store, $order];
    }

    private function xenditOrder(Store $store, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            /* THE CAPITAL SPELLING, which is what the column really stores. */
            'payment_type' => 'Xendit',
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

    /** @return array{0: \App\Models\User, 1: Store, 2: Order, 3: int} */
    private function acceptedRefundOnAXenditOrder(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->xenditOrder($store);
        $this->settingFor($store, 'Xendit_api_key', 'xnd_CAPTURE_STORE_KEY');

        GatewayReference::recordBoundCapture(
            $store->id, 'xendit', 'inv_capture', $order->id, '540.00', GatewayReference::UNKNOWN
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
 * THE PROVIDER, AS A RECORDING FAKE. It answers the three documented shapes
 * {@see XenditRefundApi} declares and nothing else, so every branch of the driver is exercised with
 * no socket opened.
 */
class FakeXenditRefundApi implements XenditRefundApi
{
    /** @var array{found: bool, status: ?string, amount: ?string, currency: ?string} */
    public array $capture = [
        'found' => true, 'status' => 'PAID', 'amount' => '540.00', 'currency' => 'IDR',
    ];

    /** @var array{refunded: ?string, count: int, complete: bool} */
    public array $refundsSoFar = ['refunded' => '0.00', 'count' => 0, 'complete' => true];

    /** @var array{success: bool, id: ?string, amount: ?string, currency: ?string, failure_code: ?string} */
    public array $refund = [
        'success' => true, 'id' => 'rfd_default', 'amount' => null,
        'currency' => 'IDR', 'failure_code' => null,
    ];

    public ?\Throwable $throwOnCapture = null;
    public ?\Throwable $throwOnRefundsSoFar = null;
    public ?\Throwable $throwOnRefund = null;

    /** @var array<string, string>|null */
    public ?array $credentialsUsed = null;

    public ?string $captureAskedFor = null;

    /** @var list<array{invoice: string, amount: string, currency: string, reason: string, idempotency_key: string}> */
    public array $refundCalls = [];

    public function capture(array $credentials, string $invoiceId): array
    {
        $this->credentialsUsed = $credentials;
        $this->captureAskedFor = $invoiceId;

        if ($this->throwOnCapture !== null) {
            throw $this->throwOnCapture;
        }

        return $this->capture;
    }

    public function refundsSoFar(array $credentials, string $invoiceId): array
    {
        $this->credentialsUsed = $credentials;

        if ($this->throwOnRefundsSoFar !== null) {
            throw $this->throwOnRefundsSoFar;
        }

        return $this->refundsSoFar;
    }

    public function refund(
        array $credentials,
        string $invoiceId,
        string $amount,
        string $currencyCode,
        string $reason,
        string $idempotencyKey
    ): array {
        $this->credentialsUsed = $credentials;
        $this->refundCalls[] = [
            'invoice' => $invoiceId, 'amount' => $amount, 'currency' => $currencyCode,
            'reason' => $reason, 'idempotency_key' => $idempotencyKey,
        ];

        if ($this->throwOnRefund !== null) {
            throw $this->throwOnRefund;
        }

        return $this->refund;
    }
}
