<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Services\GatewayReference;
use App\Services\Payments\Refunds\GatewayRefundExecutor;
use App\Services\Payments\Refunds\MollieCaptureHandoff;
use App\Services\Payments\Refunds\MollieRefundApi;
use App\Services\Payments\Refunds\MollieRefundDriver;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P6-05` — THE THIRD GATEWAY REFUND RAIL, AND THE FIRST WHOSE SUCCESSFUL ANSWER IS NOT A
 * SETTLEMENT.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02: *"Implement supported refund rails through the existing financial
 * architecture. Respect provider capabilities, original captured payments, currency, partial
 * refunds, idempotency, authorization and confirmed provider settlement. **Never label an approved
 * request as refunded before genuine settlement evidence exists.** Missing credentials or provider
 * capabilities are genuine dependencies, not authorization to fabricate functionality."*
 *
 * WHAT MAKES MOLLIE DIFFERENT FROM THE TWO RAILS BEFORE IT, and why each half is driven here:
 *
 *  1. **THE IDENTIFIER WAS ALREADY PERSISTED AND NOBODY READ IT.** Stripe's had to be kept and
 *     Braintree's had to be caught on the other leg; `PaymentService::processMollie()` has always
 *     ended `session()->put('mollie_payment_id', $payment->id)`. The only READER of that key is
 *     `MolliePaymentController::getPaymentStatus()`, the PLAN purchase path. So
 *     `RefundDriverRegistry`'s *"no provider capture reference is recorded"* could read true for a
 *     third distinct reason — an identifier written on one path and unread on the other — and §A
 *     asserts that premise rather than asserting it in prose.
 *
 *  2. **A MOLLIE REFUND IS ASYNCHRONOUS, SO THE HAPPY PATH IS `PENDING`.** Mollie answers
 *     `queued`, then `pending`, `processing`, and only later `refunded`. §B drives all of them, and
 *     the `queued` case is the one that would be a money defect if it were mapped to `SETTLED`:
 *     that is *"an approved request labelled refunded before settlement evidence exists"*, in the
 *     ruling's own words.
 *
 *  3. **MOLLIE WILL DELIBERATELY PERMIT AN OVER-REFUND.** The SDK documents `amountRemaining` as
 *     possibly HIGHER than the payment, for reimbursing return postage. §B asserts that the driver
 *     does NOT use it as the `I6` ceiling: the ceiling is `amount − refunded`, and `amountRemaining`
 *     only ever lowers it.
 *
 *  4. **THE PROVIDER'S IDEMPOTENCY KEY IS REAL HERE** (unlike Braintree's, which has none), so §B
 *     asserts the executor's derived key reaches the provider — `RefundDriver` rule 2 met by the
 *     provider rather than simulated.
 *
 * NO EGRESS, AND §E ASSERTS IT FROM THE SOURCE. CLAUDE.md §3: this container has outbound egress
 * and a lane has already sent a fabricated credential to a live payment provider from here. The
 * provider conversation is an interface ({@see MollieRefundApi}), the only class that names
 * `MollieApiClient` is `MollieSdkRefundApi`, and no test binds it.
 */
class MollieGatewayRefundTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private FakeMollieRefundApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeMollieRefundApi();
        $this->app->instance(MollieRefundApi::class, $this->provider);
    }

    /*
    |--------------------------------------------------------------------------
    | §A — the handoff: how Mollie's payment id reaches the order
    |--------------------------------------------------------------------------
    */

    /** PREMISE: three gateways have a rail, and the rest still do not. */
    public function test_premise_mollie_is_the_third_gateway_with_a_refund_rail(): void
    {
        $registry = app(RefundDriverRegistry::class);

        $this->assertSame(['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'], $registry->paymentTypes());
        $this->assertInstanceOf(MollieRefundDriver::class, $registry->for('mollie'));
        $this->assertNull($registry->for('paypal'),
            'the negative half: a gateway with no driver must still resolve to none.');
    }

    /**
     * PREMISE: the identifier really was being written at initiation, and the storefront return
     * really had no reader for it.
     *
     * The whole measurement that lets this rail exist. Asserted over comment-stripped source
     * because a `grep` for the provider's id finds a WRITTEN line that looks like a rail.
     */
    public function test_premise_the_identifier_was_already_persisted_and_only_the_plan_path_read_it(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString("session()->put('mollie_payment_id', \$payment->id)", $initiation,
            'PREMISE: `processMollie()` keeps Mollie\'s own payment id at initiation. If this line '
            . 'has gone, this rail has lost the value it is built on.');

        $return = $this->sourceWithoutComments(base_path('app/Http/Controllers/PaymentController.php'));

        $this->assertStringNotContainsString('mollie_payment_id', $return,
            'PREMISE: the STOREFRONT return reads that key nowhere, which is why the identifier '
            . 'was unusable for a refund. If a reader appears here, this rail\'s own reasoning '
            . 'needs re-reading rather than extending.');

        $planPath = $this->sourceWithoutComments(base_path('app/Http/Controllers/MolliePaymentController.php'));

        $this->assertStringContainsString('mollie_payment_id', $planPath,
            'PREMISE: the PLAN path is the one reader, which is why this rail uses its own session '
            . 'key — the plan path `forget()`s that one.');
    }

    /** The handoff uses its own key, not the one two other features share. */
    public function test_the_rail_does_not_reuse_the_shared_session_key(): void
    {
        $this->assertNotSame('mollie_payment_id', MollieCaptureHandoff::SESSION_KEY);
        $this->assertSame('ss_mollie_capture_reference', MollieCaptureHandoff::SESSION_KEY);

        $handoff = app(MollieCaptureHandoff::class);
        $handoff->remember('tr_handoff', 11, 'nonce-key');

        $this->assertNull(session('mollie_payment_id'),
            'the handoff must not write the key the plan purchase path depends on.');
        $this->assertIsArray(session(MollieCaptureHandoff::SESSION_KEY));
    }

    /** The payment-type spelling really is what `orders.payment_type` stores. */
    public function test_premise_the_gateway_spelling_matches_the_column(): void
    {
        $this->assertSame('mollie', MollieCaptureHandoff::GATEWAY);

        $controller = $this->sourceWithoutComments(base_path('app/Http/Controllers/PaymentController.php'));

        $this->assertStringContainsString("'mollie'", $controller,
            'PREMISE: `getValidPaymentTypes()` lists the lower-case spelling, so no normalisation '
            . 'trap of the kind Braintree\'s capital `case` label created applies here.');
    }

    public function test_the_identifier_kept_at_initiation_is_bound_to_the_order(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->mollieOrder($store);

        $handoff = app(MollieCaptureHandoff::class);

        $this->assertTrue($handoff->remember('tr_capture_alpha', $store->id, 'nonce-alpha'));
        $this->assertTrue($handoff->bindToOrder($order, 'nonce-alpha'));

        $this->assertSame('tr_capture_alpha', $handoff->referenceFor($order));
        $this->assertSame(
            'tr_capture_alpha',
            (string) DB::table(GatewayReference::TABLE)
                ->where('store_id', $store->id)->where('gateway', 'mollie')->value('reference'),
            'the row must be written store-scoped under this gateway\'s own label.'
        );
    }

    public function test_a_reference_minted_for_another_checkout_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->mollieOrder($store);

        $handoff = app(MollieCaptureHandoff::class);
        $handoff->remember('tr_other_checkout', $store->id, 'nonce-one');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-two'),
            'a reference minted for an abandoned checkout must not be bound to a later order — a '
            . 'refund would then name a payment that is not this order\'s.');
        $this->assertNull($handoff->referenceFor($order));
    }

    public function test_an_order_paid_another_way_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $cash = $this->mollieOrder($store, ['payment_type' => 'cod']);

        $handoff = app(MollieCaptureHandoff::class);
        $handoff->remember('tr_not_this_order', $store->id, 'nonce-same');

        $this->assertFalse($handoff->bindToOrder($cash, 'nonce-same'),
            'a cod order carrying a gateway capture reference would offer a gateway refund for '
            . 'cash the merchant is holding in a bag.');
    }

    public function test_a_reference_minted_for_another_store_is_refused(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $order = $this->mollieOrder($storeB);

        $handoff = app(MollieCaptureHandoff::class);
        $handoff->remember('tr_other_store', $storeA->id, 'nonce-x');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-x'));
        $this->assertNull($handoff->referenceFor($order));
    }

    public function test_the_remembered_reference_is_used_once(): void
    {
        [, $store] = $this->makeTenant();
        $first = $this->mollieOrder($store);
        $second = $this->mollieOrder($store);

        $handoff = app(MollieCaptureHandoff::class);
        $handoff->remember('tr_single_use', $store->id, 'nonce-once');

        $this->assertTrue($handoff->bindToOrder($first, 'nonce-once'));
        $this->assertFalse($handoff->bindToOrder($second, 'nonce-once'),
            'the record describes one checkout\'s return and must not reach the next order.');
        $this->assertNull($handoff->referenceFor($second));
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the driver, and the two provider facts that decide its answers
    |--------------------------------------------------------------------------
    */

    /**
     * THE ORDINARY SUCCESSFUL REFUND IS `PENDING`, NOT `SETTLED` — rule 1, and the money assertion
     * of this whole file.
     */
    public function test_a_queued_refund_is_pending_and_is_not_labelled_refunded(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->refund = $this->providerAnswer('re_queued', 'queued');

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 10000, 'EUR', 'idem-queued');

        $this->assertSame(RefundOutcome::PENDING, $outcome->state,
            'Mollie has NOT paid this out yet. `I6`: never label an approved request as refunded '
            . 'before genuine settlement evidence exists.');
        $this->assertFalse($outcome->isGenuineSettlement());
        $this->assertSame('re_queued', $outcome->providerReference,
            'and the refund id is still carried, so the settlement can be confirmed later.');
        $this->assertStringContainsString('queued', $outcome->reason);
    }

    /** `pending` and `processing` are the same answer for the same reason. */
    public function test_the_other_two_in_flight_statuses_are_also_pending(): void
    {
        [$store, $order] = $this->orderWithACapture();

        foreach (['pending', 'processing'] as $status) {
            $this->provider->refund = $this->providerAnswer('re_' . $status, $status);

            $outcome = app(RefundDriverRegistry::class)->for('mollie')
                ->refund('tr_capture', 5000, 'EUR', 'idem-' . $status);

            $this->assertSame(RefundOutcome::PENDING, $outcome->state, $status);
        }
    }

    /** Only Mollie's own `refunded` is a settlement. */
    public function test_a_refund_mollie_reports_as_refunded_is_a_settlement(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->refund = $this->providerAnswer('re_done', 'refunded');

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 10000, 'EUR', 'idem-done');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state);
        $this->assertTrue($outcome->isGenuineSettlement());
        $this->assertSame(10000, $outcome->settledMinorUnits);
        $this->assertSame('EUR', $outcome->currencyCode);
    }

    /** A created refund that comes back already dead is a rejection, not a settlement. */
    public function test_a_refund_that_returns_failed_or_canceled_is_rejected(): void
    {
        [$store, $order] = $this->orderWithACapture();

        foreach (['failed', 'canceled'] as $status) {
            $this->provider->refund = $this->providerAnswer('re_' . $status, $status);

            $outcome = app(RefundDriverRegistry::class)->for('mollie')
                ->refund('tr_capture', 5000, 'EUR', 'idem-' . $status);

            $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $status);
            $this->assertStringContainsString($status, $outcome->reason);
            $this->assertSame('re_' . $status, $outcome->providerReference,
                'the id is carried even on a rejection, so an operator can find it at Mollie.');
        }
    }

    /** THE PROVIDER'S OWN IDEMPOTENCY KEY IS SENT — rule 2, met by Mollie and not simulated. */
    public function test_the_derived_idempotency_key_reaches_the_provider(): void
    {
        [$store, $order] = $this->orderWithACapture();

        app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 2500, 'EUR', 'idem-key-xyz');

        $this->assertSame('idem-key-xyz', $this->provider->refundCalls[0]['idempotency_key'],
            'Mollie accepts an Idempotency-Key header, so a repeated create returns the FIRST '
            . 'refund instead of making a second. A driver that dropped the key would turn a '
            . 'double press into two payouts.');
    }

    /**
     * THE `I6` CEILING IS `amount − refunded`, AND NOT `amountRemaining`.
     *
     * Mollie documents `amountRemaining` as possibly HIGHER than the payment, so using it as the
     * ceiling would let this platform refund more than was actually paid — on a capture that has
     * already had a refund taken from it, which is the double-refund case.
     */
    public function test_the_ceiling_is_what_was_paid_less_what_was_refunded(): void
    {
        [$store, $order] = $this->orderWithACapture();

        /* Mollie says: 540.00 paid, 500.00 already given back, and it will ALLOW 600.00 more
           (return postage). What was actually paid and not yet returned is 40.00. */
        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => '540.00', 'refunded' => '500.00',
            'remaining' => '600.00', 'currency' => 'EUR', 'refundable' => true,
        ];

        $driver = app(RefundDriverRegistry::class)->for('mollie');

        $refused = $driver->refund('tr_capture', 4001, 'EUR', 'idem-over');

        $this->assertSame(RefundOutcome::REJECTED, $refused->state,
            'Mollie would have accepted 40.01; `I6` says never refund more than was actually paid.');
        $this->assertSame([], $this->provider->refundCalls,
            'and nothing is sent to the provider when the ceiling refuses it.');

        $allowed = $driver->refund('tr_capture', 4000, 'EUR', 'idem-at-ceiling');

        $this->assertSame(RefundOutcome::PENDING, $allowed->state,
            'exactly the remaining 40.00 must still be refundable, or the cap would be a freeze.');
    }

    /** And `amountRemaining` still LOWERS the ceiling when it is the smaller of the two. */
    public function test_a_lower_provider_permission_lowers_the_ceiling(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => '540.00', 'refunded' => '0.00',
            'remaining' => '100.00', 'currency' => 'EUR', 'refundable' => true,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 10001, 'EUR', 'idem-low');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state,
            'a chargeback can leave Mollie permitting less than the arithmetic allows; the lower '
            . 'of the two binds.');
    }

    /**
     * A FULLY-REFUNDED CAPTURE HAS A CEILING OF ZERO, AND ZERO IS NOT "UNKNOWN".
     *
     * The lesson the Braintree rail learned by mutation, carried here deliberately: collapsing a
     * zero ceiling into null would skip the provider ceiling on exactly the capture that most needs
     * it — the one a refund has already been taken from. This is a `P04-P6-04` guard as much as a
     * `P04-P6-05` one.
     */
    public function test_a_fully_refunded_capture_refuses_everything_and_is_not_read_as_unknown(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => '540.00', 'refunded' => '540.00',
            'remaining' => '0.00', 'currency' => 'EUR', 'refundable' => true,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1, 'EUR', 'idem-zero');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state,
            'every unit of this capture has already been given back; one more cent is a second '
            . 'payout of money the customer already has.');
        $this->assertSame([], $this->provider->refundCalls);
    }

    /** Mollie reporting more refunded than paid cannot produce a negative ceiling. */
    public function test_more_refunded_than_paid_still_refuses(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => '100.00', 'refunded' => '150.00',
            'remaining' => '50.00', 'currency' => 'EUR', 'refundable' => true,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1, 'EUR', 'idem-negative');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
    }

    /** A capture whose amount Mollie did not name applies no provider ceiling, and says so. */
    public function test_a_capture_with_no_amount_does_not_refuse_the_refund(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => null, 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => true,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 10000, 'EUR', 'idem-unknown');

        $this->assertSame(RefundOutcome::PENDING, $outcome->state,
            'NULL is "ceiling unknown": the platform\'s own entitlement cap binds, which is the '
            . 'honest degradation and does not refuse every refund on a payment Mollie described '
            . 'incompletely.');
    }

    /** THE PROVIDER'S OWN "this cannot be refunded at all" is a rejection, not a retry. */
    public function test_a_payment_mollie_says_cannot_be_refunded_is_rejected(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => '540.00', 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => false,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-nonrefundable');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state,
            '`amountRemaining === null` is Mollie saying this payment method cannot be reversed. A '
            . 'retry will not change it, so the merchant is told to refund another way.');
        $this->assertSame([], $this->provider->refundCalls);
    }

    /*
    | the pre-capture path: a cancel, all or nothing
    */

    public function test_a_whole_refund_before_capture_is_a_cancellation(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'open', 'amount' => '540.00', 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => false,
        ];
        $this->provider->cancel = $this->providerAnswer('tr_capture', 'canceled');

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 54000, 'EUR', 'idem-cancel');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state,
            'a cancelled payment is synchronously final: the customer is simply never charged.');
        $this->assertSame(['tr_capture'], $this->provider->cancelCalls);
        $this->assertSame([], $this->provider->refundCalls,
            'Mollie cannot refund a payment it has not collected; the instrument is the cancel.');
        $this->assertStringContainsString('cancelled', $outcome->reason);
    }

    public function test_an_authorized_payment_is_cancelled_by_the_same_path(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'authorized', 'amount' => '540.00', 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => false,
        ];
        $this->provider->cancel = $this->providerAnswer('tr_capture', 'canceled');

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 54000, 'EUR', 'idem-cancel-auth');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state);
        $this->assertSame(['tr_capture'], $this->provider->cancelCalls);
    }

    /**
     * THE OTHER DIRECTION OF THE SAME BRANCH, AND THE REASON THE BRANCH EXISTS.
     *
     * `canceled` is the SUCCESS word on the cancellation path and the FAILURE word on the refund
     * path, so the two cannot share a branch — the first draft of this driver put the dead-status
     * check first and reported a cancellation that WORKED as *"no money was returned"*. This case
     * is the half that would still pass if the fix were simply "a cancellation is always settled":
     * Mollie answering `paid`, having collected the payment in the moment between the read and the
     * cancel, is not a settlement and must not be recorded as one.
     */
    public function test_a_cancellation_that_did_not_take_is_not_a_settlement(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'open', 'amount' => '540.00', 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => false,
        ];
        /* The payment raced the cancellation and won. */
        $this->provider->cancel = $this->providerAnswer('tr_capture', 'paid');

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 54000, 'EUR', 'idem-cancel-raced');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state,
            'nothing was returned, so this is not SETTLED; and the money is now refundable by the '
            . 'ordinary path on a retry, so it is not REJECTED either.');
        $this->assertStringContainsString('paid', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'and the driver does not then take a second instrument to the same payment inside one '
            . 'request.');
    }

    /**
     * A PARTIAL REQUEST BEFORE CAPTURE IS REFUSED AND NOT ROUNDED UP.
     *
     * Cancelling to satisfy a request for part of the payment would release the WHOLE
     * authorisation — more than the merchant approved — and leave the order's entitlement
     * arithmetic describing something that did not happen.
     */
    public function test_a_partial_refund_before_capture_is_refused_and_nothing_is_called(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'authorized', 'amount' => '540.00', 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => false,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 10000, 'EUR', 'idem-partial-pre');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertSame([], $this->provider->cancelCalls,
            'NOTHING may be sent: a cancel here would refund 540.00 for a 100.00 request.');
        $this->assertSame([], $this->provider->refundCalls);
        $this->assertStringContainsString('cancelled in full', $outcome->reason);
        $this->assertStringContainsString('wait', $outcome->reason,
            'the merchant must be told both of their real options, not just refused.');
    }

    /**
     * `pending` ACCEPTS NEITHER INSTRUMENT, so it is UNAVAILABLE and not REJECTED — AND THE
     * ASSERTION IS ON THE REASON, WHICH A MUTATION PROVED NECESSARY.
     *
     * Deleting the `pending` branch from `captureRefusal()` left this case GREEN while asserting
     * only the state: `pending` then falls through to the *"this platform does not know how to
     * refund"* arm, which is also UNAVAILABLE. Same status, opposite fact — the merchant would be
     * told their payment is in a state this platform cannot handle, when in truth it is a state
     * Mollie documents and the right action is to wait. CLAUDE.md's rule, met: key a refusal
     * assertion on the REASON, because two refusals of the same status can be two different
     * claims.
     */
    public function test_a_payment_still_being_collected_is_unavailable(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'pending', 'amount' => '540.00', 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => false,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 54000, 'EUR', 'idem-midflight');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state,
            'nothing authoritative can be done now and a retry later is the right action, which '
            . 'is UNAVAILABLE\'s meaning and not REJECTED\'s.');
        $this->assertStringContainsString('still collecting this payment', $outcome->reason,
            'and the merchant is told THIS, not that the platform does not recognise the state: '
            . 'the two refusals share a status and make opposite claims.');
        $this->assertStringContainsString('once Mollie reports it as paid', $outcome->reason,
            'with the action that actually resolves it.');
        $this->assertSame([], $this->provider->cancelCalls);
        $this->assertSame([], $this->provider->refundCalls);
    }

    /** A payment that never took money is a definite refusal with its own status named. */
    public function test_a_payment_that_never_completed_is_rejected_with_its_status(): void
    {
        [$store, $order] = $this->orderWithACapture();

        foreach (['canceled', 'expired', 'failed'] as $status) {
            $this->provider->capture = [
                'found' => true, 'status' => $status, 'amount' => '540.00', 'refunded' => null,
                'remaining' => null, 'currency' => 'EUR', 'refundable' => false,
            ];

            $outcome = app(RefundDriverRegistry::class)->for('mollie')
                ->refund('tr_capture', 1000, 'EUR', 'idem-' . $status);

            $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $status);
            $this->assertStringContainsString($status, $outcome->reason);
        }
    }

    /** A status this rail does not know is UNAVAILABLE — acting on it would be acting on a guess. */
    public function test_an_unrecognised_status_is_unavailable_and_names_itself(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'some_future_mollie_state', 'amount' => '540.00',
            'refunded' => null, 'remaining' => null, 'currency' => 'EUR', 'refundable' => true,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-future');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('some_future_mollie_state', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls);
    }

    public function test_a_payment_mollie_does_not_return_is_unavailable(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => false, 'status' => null, 'amount' => null, 'refunded' => null,
            'remaining' => null, 'currency' => null, 'refundable' => false,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-missing');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
    }

    public function test_a_payment_with_no_state_is_unavailable(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => null, 'amount' => '540.00', 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => true,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-nostate');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
    }

    /** RULE 4: a currency disagreement is a refusal, never a conversion. */
    public function test_a_currency_disagreement_is_refused_and_nothing_is_converted(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => '540.00', 'refunded' => null,
            'remaining' => '540.00', 'currency' => 'EUR', 'refundable' => true,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'USD', 'idem-currency');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('EUR', $outcome->reason);
        $this->assertStringContainsString('USD', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'this platform holds no rate it may move a customer\'s money at.');
    }

    public function test_a_success_that_names_nothing_is_pending(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->refund = [
            'success' => true, 'id' => null, 'status' => 'queued', 'amount' => null,
            'currency' => 'EUR', 'error_code' => null, 'message' => null,
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-nameless');

        $this->assertSame(RefundOutcome::PENDING, $outcome->state,
            '`RefundOutcome::settled()` would throw rather than construct without a reference.');
    }

    public function test_a_refused_refund_is_rejected_with_the_providers_message(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->refund = [
            'success' => false, 'id' => null, 'status' => null, 'amount' => null,
            'currency' => 'EUR', 'error_code' => '422', 'message' => 'The amount is higher than the remaining',
        ];

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-refused');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('higher than the remaining', $outcome->reason);
        $this->assertStringContainsString('422', $outcome->reason);
    }

    /** RULE 6: a throw from either half is UNAVAILABLE, and the provider's words stay in the log. */
    public function test_a_provider_failure_is_unavailable_in_both_halves(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->throwOnCapture = new \RuntimeException('mollie read failed: request id 42');
        $read = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-throw-read');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $read->state);
        $this->assertStringNotContainsString('request id 42', $read->reason,
            'a provider exception message can carry request ids and fragments of what was sent; '
            . 'the outcome reason reaches a merchant\'s screen.');

        $this->provider->throwOnCapture = null;
        $this->provider->throwOnRefund = new \RuntimeException('mollie create failed');
        $created = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-throw-create');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $created->state);
    }

    public function test_a_cancellation_failure_is_unavailable(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = [
            'found' => true, 'status' => 'open', 'amount' => '540.00', 'refunded' => null,
            'remaining' => null, 'currency' => 'EUR', 'refundable' => false,
        ];
        $this->provider->throwOnCancel = new \RuntimeException('mollie cancel failed');

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 54000, 'EUR', 'idem-throw-cancel');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
    }

    /** THE TENANT COMES FROM THE CAPTURE'S OWN ROW, so a wrong-tenant refund is unexpressible. */
    public function test_the_credential_comes_from_the_captures_own_store(): void
    {
        [$storeA, $orderA] = $this->orderWithACapture();
        [, $storeB] = $this->makeTenant();
        $this->settingFor($storeB, 'mollie_api_key', 'test_OTHER_TENANTS_KEY');

        app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_capture', 1000, 'EUR', 'idem-tenant');

        $this->assertSame(
            ['api_key' => 'test_CAPTURE_STORE_KEY'],
            $this->provider->credentialsUsed,
            'the refund must be drawn from the account the charge was made to, read from '
            . '`order_gateway_references` and never from a caller parameter.'
        );
    }

    public function test_an_unrecorded_capture_is_unavailable_and_asks_nobody(): void
    {
        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_never_recorded', 1000, 'EUR', 'idem-unknown-ref');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertNull($this->provider->credentialsUsed,
            'the provider must not be contacted for a capture this platform has no record of.');
    }

    public function test_a_store_with_no_mollie_key_is_unavailable(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->mollieOrder($store);

        GatewayReference::recordBoundCapture(
            $store->id, 'mollie', 'tr_no_key', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        $outcome = app(RefundDriverRegistry::class)->for('mollie')
            ->refund('tr_no_key', 1000, 'EUR', 'idem-nokey');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('API key', $outcome->reason);
        $this->assertNull($this->provider->credentialsUsed);
    }

    public function test_an_empty_reference_or_amount_or_currency_is_unavailable(): void
    {
        $driver = app(RefundDriverRegistry::class)->for('mollie');

        foreach ([
            ['', 1000, 'EUR'],
            ['tr_capture', 0, 'EUR'],
            ['tr_capture', -1, 'EUR'],
            ['tr_capture', 1000, ''],
        ] as [$reference, $minor, $currency]) {
            $this->assertSame(
                RefundOutcome::UNAVAILABLE,
                $driver->refund($reference, $minor, $currency, 'idem-empty')->state,
                json_encode([$reference, $minor, $currency])
            );
        }

        $this->assertNull($this->provider->credentialsUsed);
    }

    /**
     * THE AMOUNT IS WRITTEN IN MOLLIE'S OWN SCALE, READ FROM THE CAPTURE.
     *
     * Mollie's `amount.value` must carry the number of decimals the currency has, and this platform
     * holds no table of that. The capture Mollie just described is written in Mollie's convention,
     * so the refund is written to the same scale. The DIVISOR is the ISO fact and comes from
     * `StripeMoney::isZeroDecimal()`.
     */
    public function test_the_amount_is_written_in_the_scale_mollie_itself_used(): void
    {
        [$store, $order] = $this->orderWithACapture();
        $driver = app(RefundDriverRegistry::class)->for('mollie');

        /* TWO DECIMALS, the ordinary case: 1070 minor units of EUR is "10.70", never "1,070.00". */
        $driver->refund('tr_capture', 1070, 'EUR', 'idem-eur');
        $this->assertSame('10.70', $this->provider->refundCalls[0]['amount']);
        $this->assertSame('EUR', $this->provider->refundCalls[0]['currency']);

        /* A ZERO-DECIMAL CURRENCY whose capture Mollie wrote with two decimals: the divisor is 1
           (1000 minor units IS 1000 yen) and the scale is Mollie's own 2. */
        $this->provider->refundCalls = [];
        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => '5000.00', 'refunded' => null,
            'remaining' => '5000.00', 'currency' => 'JPY', 'refundable' => true,
        ];
        $driver->refund('tr_capture', 1000, 'JPY', 'idem-jpy');
        $this->assertSame('1000.00', $this->provider->refundCalls[0]['amount'],
            'the VALUE follows ISO (no division by 100 for JPY) and the SCALE follows Mollie.');

        /* The same currency, with Mollie writing no decimals: the scale follows it there too. */
        $this->provider->refundCalls = [];
        $this->provider->capture = [
            'found' => true, 'status' => 'paid', 'amount' => '5000', 'refunded' => null,
            'remaining' => '5000', 'currency' => 'JPY', 'refundable' => true,
        ];
        $driver->refund('tr_capture', 1000, 'JPY', 'idem-jpy-bare');
        $this->assertSame('1000', $this->provider->refundCalls[0]['amount']);
    }

    /*
    |--------------------------------------------------------------------------
    | §C — the executor: one conversion, and a label per gateway
    |--------------------------------------------------------------------------
    */

    /** The refund is recorded under MOLLIE's own gateway label, not Stripe's. */
    public function test_a_settled_mollie_refund_is_recorded_under_its_own_gateway_label(): void
    {
        $this->assertSame('mollie-refund',
            app(GatewayRefundExecutor::class)->refundGatewayLabelFor('mollie'),
            'a constant `stripe-refund` would record a Mollie refund id under Stripe\'s label — a '
            . 'false financial record the unique index cannot object to, because the tuple is '
            . 'genuinely unused.');
    }

    /** ONE conversion, and it is the ISO one. */
    public function test_the_executor_converts_a_mollie_amount_by_the_currency(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame(1070, $executor->minorUnitsFor('mollie', 10.70, 'EUR'));
        $this->assertSame(1000, $executor->minorUnitsFor('mollie', 1000.0, 'JPY'),
            'JPY has no minor unit, so 1000 yen is 1000 minor units and not 100000.');
        $this->assertSame(100000, $executor->minorUnitsFor('paypal', 1000.0, 'JPY'),
            'and the inherited premise is unchanged for a gateway with no rail.');
    }

    /*
    |--------------------------------------------------------------------------
    | §D — the live refund door
    |--------------------------------------------------------------------------
    */

    /**
     * THE DOOR LEAVES AN ASYNCHRONOUS REFUND APPROVED AND UNSETTLED, which is the honest state and
     * is what distinguishes this rail from the other two at the merchant's screen.
     *
     * Mollie's ORDINARY successful answer is `queued`, so this is not an edge case: it is what the
     * merchant sees on nearly every Mollie refund. The two rails before this one could only reach
     * `Accept` by a provider REFUSAL; here it is the success path, and the refund finishes its life
     * in that state until somebody confirms it at Mollie — this platform has no refund webhook.
     */
    public function test_the_door_does_not_mark_a_queued_mollie_refund_settled(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAMollieOrder();

        $this->provider->refund = $this->providerAnswer('re_door_queued', 'queued');

        $body = $this->settle($merchant, $order, $refundId, '100.00');

        $this->assertSame(OrderRefundController::STATE_ACCEPT, (string) ($body['status'] ?? ''),
            'the door answered: ' . json_encode($body));
        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'Mollie accepted it and has not paid it. Recording REFUNDED here is exactly what `I6` '
            . 'forbids: labelling an approved request as refunded before settlement evidence.'
        );
        $this->assertStringContainsString('without confirming it yet', (string) ($body['message'] ?? ''),
            'and the merchant is told which of the four things happened, not merely that the '
            . 'refund was approved.');
        $this->assertNotEmpty($this->provider->refundCalls,
            'PREMISE: the provider really was asked — otherwise this would pass against a rail '
            . 'that does nothing.');
    }

    /** The durable record says PENDING, which is where an operator finishes the story. */
    public function test_the_audit_row_records_that_mollie_has_not_confirmed_it(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAMollieOrder();

        $this->provider->refund = $this->providerAnswer('re_door_audit', 'queued');

        $this->settle($merchant, $order, $refundId, '100.00');

        $row = DB::table('audit_logs')->orderByDesc('id')->first();

        $this->assertNotNull($row, 'PREMISE: the refund wrote an audit row');
        $this->assertStringContainsString('"gateway_refund_state":"pending"', (string) $row->new_values,
            'five facts reach this slot and `pending` is the one that sends an operator to Mollie '
            . 'to finish the story, because this platform has no refund webhook.');
    }

    /** And when Mollie does confirm it synchronously, the door records the settlement. */
    public function test_the_door_settles_a_refund_mollie_confirmed(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAMollieOrder();

        $this->provider->refund = $this->providerAnswer('re_door_done', 'refunded');

        $body = $this->settle($merchant, $order, $refundId, '100.00');

        $this->assertSame(OrderRefundController::STATE_REFUNDED, (string) ($body['status'] ?? ''),
            'the door answered: ' . json_encode($body));
        $this->assertSame(
            OrderRefundController::STATE_REFUNDED,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status')
        );
        $this->assertSame(
            're_door_done',
            (string) DB::table(GatewayReference::TABLE)
                ->where('store_id', $store->id)->where('gateway', 'mollie-refund')->value('reference'),
            'the refund id is this platform\'s one durable record of what the gateway said, and it '
            . 'is written under MOLLIE\'s refund label rather than another gateway\'s.'
        );
    }

    /** THE PROVIDER IS ASKED FOR THE CAPPED FIGURE, never the posted one. */
    public function test_the_provider_is_asked_for_the_capped_figure_and_not_the_posted_one(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAMollieOrder();

        $this->settle($merchant, $order, $refundId, '999.00');

        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('100.00', $this->provider->refundCalls[0]['amount'],
            'the entitlement limit is the returned goods (100.00); a posted 999.00 must not reach '
            . 'the provider.');
    }

    /*
    |--------------------------------------------------------------------------
    | §E — the SDK lives in exactly one class
    |--------------------------------------------------------------------------
    */

    /**
     * NO CLASS IN THIS RAIL BUT THE API IMPLEMENTATION KNOWS MOLLIE'S SDK.
     *
     * Comment-stripped, because CLAUDE.md §3 records eight occasions on which a census was
     * satisfied — or broken — by prose about the thing it measures, and this file's own driver
     * docblock names `MollieApiClient` while explaining that it must not appear there.
     */
    public function test_only_the_api_implementation_knows_about_the_mollie_sdk(): void
    {
        $rail = [
            'MollieCaptureHandoff.php', 'MollieRefundApi.php', 'MollieRefundDriver.php',
            'CaptureHandoff.php', 'CaptureHandoffRegistry.php', 'RefundDriverRegistry.php',
            'GatewayRefundExecutor.php', 'RefundOutcome.php', 'RefundDriver.php',
        ];

        foreach ($rail as $file) {
            $source = $this->sourceWithoutComments(
                base_path('app/Services/Payments/Refunds/' . $file)
            );

            foreach (['Mollie\\Api', 'MollieApiClient'] as $sdk) {
                $this->assertStringNotContainsString($sdk, $source,
                    $file . ' names Mollie\'s SDK. This container has outbound egress and '
                    . 'api.mollie.com is not in no_proxy, so a provider call written here would '
                    . 'leave the container from a test run.');
            }
        }

        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/MollieSdkRefundApi.php')
        );

        $this->assertStringContainsString('MollieApiClient', $implementation,
            'and the one class that IS allowed to must really hold the conversation, or this '
            . 'census would pass against a rail that talks to nobody.');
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
        $order = $this->mollieOrder($store);

        $this->settingFor($store, 'mollie_api_key', 'test_CAPTURE_STORE_KEY');

        GatewayReference::recordBoundCapture(
            $store->id, 'mollie', 'tr_capture', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        return [$store, $order];
    }

    private function mollieOrder(Store $store, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'payment_type' => 'mollie',
            'payment_status' => 'Paid',
            'currency_code' => 'EUR',
            'delivered_status' => 1,
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 701, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200,
                 'refunded_qty' => 1, 'refunded_value' => 100],
                ['product_id' => 702, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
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
    private function acceptedRefundOnAMollieOrder(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->mollieOrder($store);
        $this->settingFor($store, 'mollie_api_key', 'test_CAPTURE_STORE_KEY');

        GatewayReference::recordBoundCapture(
            $store->id, 'mollie', 'tr_capture', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        $refundId = DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'store_id' => $store->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'product_refund_id' => json_encode([701]),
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

    /** @return array{success: bool, id: string, status: string, amount: ?string, currency: string, error_code: null, message: null} */
    private function providerAnswer(string $id, string $status): array
    {
        return [
            'success' => true, 'id' => $id, 'status' => $status, 'amount' => null,
            'currency' => 'EUR', 'error_code' => null, 'message' => null,
        ];
    }
}

/**
 * THE PROVIDER, AS A RECORDING FAKE. It answers the three documented shapes
 * {@see MollieRefundApi} declares and nothing else, so every branch of the driver is exercised with
 * no socket opened.
 */
class FakeMollieRefundApi implements MollieRefundApi
{
    /** @var array{found: bool, status: ?string, amount: ?string, refunded: ?string, remaining: ?string, currency: ?string, refundable: bool} */
    public array $capture = [
        'found' => true, 'status' => 'paid', 'amount' => '540.00', 'refunded' => '0.00',
        'remaining' => '540.00', 'currency' => 'EUR', 'refundable' => true,
    ];

    /** @var array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string} */
    public array $refund = [
        'success' => true, 'id' => 're_default', 'status' => 'queued', 'amount' => null,
        'currency' => 'EUR', 'error_code' => null, 'message' => null,
    ];

    /** @var array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string} */
    public array $cancel = [
        'success' => true, 'id' => 'tr_default', 'status' => 'canceled', 'amount' => null,
        'currency' => 'EUR', 'error_code' => null, 'message' => null,
    ];

    public ?\Throwable $throwOnCapture = null;
    public ?\Throwable $throwOnRefund = null;
    public ?\Throwable $throwOnCancel = null;

    /** @var array<string, string>|null */
    public ?array $credentialsUsed = null;

    public ?string $captureAskedFor = null;

    /** @var list<array{payment: string, amount: string, currency: string, idempotency_key: string}> */
    public array $refundCalls = [];

    /** @var list<string> */
    public array $cancelCalls = [];

    public function capture(array $credentials, string $paymentId): array
    {
        $this->credentialsUsed = $credentials;
        $this->captureAskedFor = $paymentId;

        if ($this->throwOnCapture !== null) {
            throw $this->throwOnCapture;
        }

        return $this->capture;
    }

    public function refund(
        array $credentials,
        string $paymentId,
        string $amount,
        string $currencyCode,
        string $idempotencyKey
    ): array {
        $this->credentialsUsed = $credentials;
        $this->refundCalls[] = [
            'payment' => $paymentId, 'amount' => $amount,
            'currency' => $currencyCode, 'idempotency_key' => $idempotencyKey,
        ];

        if ($this->throwOnRefund !== null) {
            throw $this->throwOnRefund;
        }

        return $this->refund;
    }

    public function cancel(array $credentials, string $paymentId): array
    {
        $this->credentialsUsed = $credentials;
        $this->cancelCalls[] = $paymentId;

        if ($this->throwOnCancel !== null) {
            throw $this->throwOnCancel;
        }

        return $this->cancel;
    }
}
