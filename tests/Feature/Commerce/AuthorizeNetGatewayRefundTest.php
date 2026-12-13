<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Services\GatewayReference;
use App\Services\Payments\Refunds\AuthorizeNetCaptureHandoff;
use App\Services\Payments\Refunds\AuthorizeNetRefundApi;
use App\Services\Payments\Refunds\AuthorizeNetRefundDriver;
use App\Services\Payments\Refunds\AuthorizeNetSdkRefundApi;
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
 * `P04-P6-05` — THE FIFTH GATEWAY REFUND RAIL, AND THE ONE WITH NO PROVIDER IDEMPOTENCY AND NO
 * REFUNDED-SO-FAR TOTAL.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02: *"Implement supported refund rails through the existing financial
 * architecture. Respect provider capabilities, original captured payments, currency, partial
 * refunds, idempotency, authorization and confirmed provider settlement. **Never label an approved
 * request as refunded before genuine settlement evidence exists.** Missing credentials or provider
 * capabilities are genuine dependencies, not authorization to fabricate functionality."*
 *
 * WHAT MAKES AUTHORIZE.NET DIFFERENT FROM THE FOUR RAILS BEFORE IT, and why each half is driven
 * here:
 *
 *  1. **TWO INSTRUMENTS, CHOSEN BY THE PROVIDER'S OWN STATUS.** A settled capture takes a
 *     `refundTransaction`; one that has not settled takes a `voidTransaction`, which carries no
 *     amount and therefore has no partial form. §B drives both, and drives the partial-before-
 *     settlement request being REFUSED rather than rounded up to the whole capture.
 *  2. **A SETTLEMENT EXISTS, AND ONLY FROM THE PROVIDER'S OWN WORD FOR IT.**
 *     `transactionStatusEnum` holds BOTH `refundPendingSettlement` and `refundSettledSuccessfully`,
 *     so this rail reads the refund back by its own id and upgrades to `SETTLED` only on the
 *     second. §B drives the upgrade, the ordinary pending answer, and — the half that matters —
 *     that a failed or contradictory read-back can never turn an accepted refund into a refusal.
 *  3. **NO PROVIDER IDEMPOTENCY, MEASURED IN BOTH DIRECTIONS.** `createTransaction` takes no
 *     idempotency argument; the schema's `duplicateWindow` setting is named and its semantics are
 *     not established in this repository. §E asserts both, so that nobody later reads the 20-
 *     character marker this rail sends and concludes the provider is enforcing it.
 *  4. **NO REFUNDED-SO-FAR TOTAL AND NO CURRENCY, ALSO MEASURED.** `TransactionDetailsType`
 *     reports neither, and `TransactionSummaryType` carries no `refTransId` to tie a refund to its
 *     capture. §E asserts all three absences against the installed SDK, because they are the
 *     premises the driver's ceiling and its rule-3 argument rest on — and an absence nothing
 *     asserts is the one a dependency bump removes silently.
 *  5. **THE MODE IS A THIRD CREDENTIAL.** Authorize.Net's login id does not say which environment
 *     it belongs to, so a defaulted one sends a sandbox refund for a live capture. §B drives the
 *     refusal.
 *
 * NO EGRESS, AND §E ASSERTS IT FROM THE SOURCE. CLAUDE.md §3: this container has outbound egress
 * and a lane has already sent a fabricated credential to a live payment provider from here. The
 * provider conversation is an interface ({@see AuthorizeNetRefundApi}), the only class that names
 * the SDK is {@see AuthorizeNetSdkRefundApi}, and no test binds it — which on this rail matters
 * more than on the others, because what a test would otherwise reach is a `refundTransaction`.
 */
class AuthorizeNetGatewayRefundTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private FakeAuthorizeNetRefundApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeAuthorizeNetRefundApi();
        $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
    }

    /*
    |--------------------------------------------------------------------------
    | §A — the handoff: how Authorize.Net's transaction id reaches the order
    |--------------------------------------------------------------------------
    */

    /** PREMISE: five gateways have a rail, and the rest still do not. */
    public function test_premise_authorizenet_is_the_fifth_gateway_with_a_refund_rail(): void
    {
        $registry = app(RefundDriverRegistry::class);

        $this->assertSame(
            ['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'],
            $registry->paymentTypes()
        );
        $this->assertInstanceOf(AuthorizeNetRefundDriver::class, $registry->for('authorizenet'));
        $this->assertInstanceOf(AuthorizeNetRefundDriver::class, $registry->for('AuthorizeNet'),
            'the column stores the capital spelling, so the registry must resolve it.');
        $this->assertNull($registry->for('paypal'),
            'the negative half: a gateway with no driver must still resolve to none. (This was '
            . 'midtrans until P04-P6-05 2026-12-12 gave it the sixth rail; paypal is now the '
            . 'contract-bearing gateway that still has none.)');
    }

    /**
     * PREMISE: the transaction id really was in this server's hands — and is now BOUND.
     *
     * **THIS CASE EXISTS BECAUSE OF A COVERAGE HOLE MUTATION FOUND IN THE XENDIT SLICE.** Every
     * case in §A drives `remember()` and `bindToOrder()` directly, so the whole capture-side half
     * of the rail could be missing from the controller and all of them would still pass. The
     * assertions below are the only thing that says the handoff is actually CALLED where the money
     * is taken.
     */
    public function test_premise_the_transaction_id_was_in_hand_and_is_now_bound(): void
    {
        $capture = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/AuthorizeNetPaymnetController.php')
        );

        $this->assertStringContainsString('$tresponse->getTransId()', $capture,
            'PREMISE: Authorize.Net\'s own id for money it has just taken is in this handler. If '
            . 'this has gone, the rail has lost the value it is built on.');

        $this->assertStringContainsString('AuthorizeNetCaptureHandoff::class', $capture,
            'the handler must hand that id to this rail, or no Authorize.Net order ever gets a '
            . 'capture reference and every refund refuses for want of evidence.');

        $this->assertStringContainsString('->remember(', $capture);
        $this->assertStringContainsString('->bindToOrder($order', $capture,
            'remember() without bindToOrder() writes a session record nothing ever spends; '
            . 'bindToOrder() is the call that applies the payment-type and store agreements.');

        /* AND IT IS AFTER THE ORDER EXISTS. `CaptureHandoff` is total, but a reader must be able to
           see that the binding cannot cost a paid order. */
        $this->assertTrue(
            strpos($capture, '$ssOrderWritten = true;') < strpos($capture, '->bindToOrder($order'),
            'the bind must come after the order is written, so that nothing about recording a '
            . 'refund reference can be reached before the order it belongs to exists.'
        );
    }

    /** The column's spelling and the rail's are different, and both resolve. */
    public function test_premise_the_column_stores_the_capital_spelling_and_the_rail_normalises(): void
    {
        $this->assertStringContainsString("case 'AuthorizeNet':",
            $this->sourceWithoutComments(base_path('app/Services/PaymentService.php')),
            'PREMISE: the capital spelling is what reaches orders.payment_type.');

        $this->assertSame('authorizenet', AuthorizeNetCaptureHandoff::GATEWAY,
            'and order_gateway_references.gateway and the registry key are lower-case.');
    }

    /** The handoff has a key of its own. */
    public function test_the_rail_has_its_own_session_key(): void
    {
        $this->assertSame('ss_authorizenet_capture_reference', AuthorizeNetCaptureHandoff::SESSION_KEY);
    }

    /** The transaction id is bound to the order, store-scoped. */
    public function test_the_transaction_id_is_bound_to_the_order(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->authorizeNetOrder($store);
        $handoff = app(AuthorizeNetCaptureHandoff::class);

        $this->assertTrue($handoff->remember('40012345678', $store->id, 'nonce-1'));
        $this->assertTrue($handoff->bindToOrder($order, 'nonce-1'));

        $this->assertSame('40012345678',
            GatewayReference::referenceFor($store->id, 'authorizenet', $order->id));
    }

    /** An order paid another way must not carry this gateway's capture reference. */
    public function test_an_order_paid_another_way_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->authorizeNetOrder($store, ['payment_type' => 'cod']);
        $handoff = app(AuthorizeNetCaptureHandoff::class);

        $handoff->remember('40012345678', $store->id, 'nonce-1');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-1'),
            'a cod order carrying a card capture reference would offer a card refund for cash the '
            . 'merchant is holding.');
        $this->assertNull(GatewayReference::referenceFor($store->id, 'authorizenet', $order->id));
    }

    /** And a reference minted for another store is refused. */
    public function test_a_reference_minted_for_another_store_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        [, $other] = $this->makeTenant();
        $order = $this->authorizeNetOrder($store);
        $handoff = app(AuthorizeNetCaptureHandoff::class);

        $handoff->remember('40012345678', $other->id, 'nonce-1');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-1'),
            'the credential a refund is made with is the capture\'s own store\'s, so a reference '
            . 'recorded against the wrong store is a refund drawn from the wrong tenant\'s '
            . 'Authorize.Net account.');
    }

    /** Single use, whatever the verdict. */
    public function test_the_remembered_reference_is_used_once(): void
    {
        [, $store] = $this->makeTenant();
        $first = $this->authorizeNetOrder($store);
        $second = $this->authorizeNetOrder($store);
        $handoff = app(AuthorizeNetCaptureHandoff::class);

        $handoff->remember('40012345678', $store->id, 'nonce-1');
        $this->assertTrue($handoff->bindToOrder($first, 'nonce-1'));
        $this->assertFalse($handoff->bindToOrder($second, 'nonce-1'),
            'a second order in the same session must not inherit the first order\'s capture.');

        $this->assertNull(GatewayReference::referenceFor($store->id, 'authorizenet', $second->id));
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the driver, and the provider facts that decide its answers
    |--------------------------------------------------------------------------
    */

    /** A settled capture is refunded, and the refund is PENDING until the provider settles it. */
    public function test_a_settled_capture_is_refunded_and_is_pending(): void
    {
        [$store] = $this->orderWithACapture();

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::PENDING, $outcome->state, $outcome->reason);
        $this->assertSame('txn_refund', $outcome->providerReference);
        $this->assertCount(1, $this->provider->refundCalls);
        $this->assertSame([], $this->provider->voidCalls,
            'a settled capture is refunded, never voided.');
        $this->assertSame('540.00', $this->provider->refundCalls[0]['amount']);
        $this->assertSame('40012345678', $this->provider->refundCalls[0]['capture']);
    }

    /**
     * THE ONLY SETTLEMENT ON THIS RAIL — and it comes from Authorize.Net's own word for it.
     */
    public function test_a_refund_the_provider_reports_as_settled_is_a_settlement(): void
    {
        $this->orderWithACapture();
        $this->provider->transactions['txn_refund'] = $this->provider->transactionRow(
            AuthorizeNetRefundDriver::STATUS_REFUND_SETTLED
        );

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state, $outcome->reason);
        $this->assertSame('txn_refund', $outcome->providerReference);
        $this->assertSame(54000, $outcome->settledMinorUnits);
        $this->assertSame('USD', $outcome->currencyCode);
        $this->assertStringContainsString(
            AuthorizeNetRefundDriver::STATUS_REFUND_SETTLED, $outcome->reason
        );
    }

    /**
     * AND THE READ-BACK CAN NEVER WORSEN AN ACCEPTED REFUND — the half that protects a merchant
     * from being told a refund did not happen when it may have.
     */
    public function test_a_failed_or_contradictory_read_back_leaves_the_refund_pending(): void
    {
        /* (a) the read-back throws. */
        $this->orderWithACapture();
        $this->provider->throwOnReadBack = new \RuntimeException('gateway timeout');

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::PENDING, $outcome->state, $outcome->reason);
        $this->assertSame('txn_refund', $outcome->providerReference);

        /* (b) the read-back answers something else entirely. */
        $this->provider = new FakeAuthorizeNetRefundApi();
        $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
        $this->provider->transactions['txn_refund'] = $this->provider->transactionRow('declined');

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::PENDING, $outcome->state,
            'downgrading to REJECTED on a status this rail cannot establish would tell the '
            . 'merchant a refund did not happen when it may have — the worse of the two errors. '
            . 'Got: ' . $outcome->reason);
    }

    /** A refusal carries the provider's own words AND the transaction it refused. */
    public function test_a_declined_refund_is_rejected_in_the_providers_own_words(): void
    {
        $this->orderWithACapture();
        $this->provider->refund = [
            'approved' => false, 'id' => 'txn_declined', 'code' => '54',
            'message' => 'The referenced transaction does not meet the criteria for issuing a credit.',
        ];

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('does not meet the criteria', $outcome->reason);
        $this->assertStringContainsString('(54)', $outcome->reason);
        $this->assertSame('txn_declined', $outcome->providerReference,
            'an operator reconciling a refusal needs the transaction Authorize.Net refused.');
    }

    /** Approved and naming nothing is UNAVAILABLE, never pending. */
    public function test_an_approved_refund_with_no_transaction_id_is_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->refund = ['approved' => true, 'id' => null, 'code' => '1', 'message' => 'ok'];

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('without naming a transaction', $outcome->reason);
    }

    /** The marker is the TAIL of the executor's key and fits the schema's 20 characters. */
    public function test_the_marker_is_the_tail_of_the_key_and_fits_the_schema(): void
    {
        $this->orderWithACapture();
        $key = 'ss-refund-' . str_repeat('a', 54) . 'DISTINGUISHING1234567';

        $this->refund(54000, 'USD', $key);

        $marker = $this->provider->refundCalls[0]['reference'];

        $this->assertSame(AuthorizeNetRefundDriver::MARKER_LENGTH, strlen($marker),
            'the schema puts maxLength 20 on both refId and order.invoiceNumber.');
        $this->assertSame(substr($key, -20), $marker);
        $this->assertStringNotContainsString('ss-refund-', $marker,
            'cutting the FRONT would keep the constant prefix and throw the distinguishing part '
            . 'of the digest away, which is the opposite of what the marker is for.');
    }

    /** A capture that has not settled is CANCELLED in full, and that is a settlement. */
    public function test_a_pre_settlement_capture_is_cancelled_in_full(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->provider->transactionRow(
            AuthorizeNetRefundDriver::STATUS_CAPTURED_PENDING_SETTLEMENT
        );

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state, $outcome->reason);
        $this->assertSame('txn_void', $outcome->providerReference);
        $this->assertCount(1, $this->provider->voidCalls);
        $this->assertSame([], $this->provider->refundCalls,
            'before settlement Authorize.Net\'s instrument is a void, not a refund.');
        $this->assertStringContainsString('no refund line will appear', $outcome->reason,
            'the customer is never charged, so telling the merchant to wait for a refund line '
            . 'would be false in the other direction.');
    }

    /** An authorization that has not been captured takes the same path. */
    public function test_an_authorized_pending_capture_takes_the_void_path(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->provider->transactionRow(
            AuthorizeNetRefundDriver::STATUS_AUTHORIZED_PENDING_CAPTURE
        );

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state, $outcome->reason);
        $this->assertCount(1, $this->provider->voidCalls);
    }

    /** A PARTIAL request before settlement is refused rather than voiding the whole capture. */
    public function test_a_partial_refund_before_settlement_is_refused_not_voided(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->provider->transactionRow(
            AuthorizeNetRefundDriver::STATUS_CAPTURED_PENDING_SETTLEMENT
        );

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('only be cancelled in full', $outcome->reason);
        $this->assertSame([], $this->provider->voidCalls,
            'voiding to satisfy a request for PART of a capture hands the customer more than the '
            . 'merchant approved.');
        $this->assertSame([], $this->provider->refundCalls);
    }

    /** The ceiling is the capture's own figure, on the provider's authority. */
    public function test_the_ceiling_is_the_captures_own_figure(): void
    {
        $this->orderWithACapture();

        $this->assertSame(RefundOutcome::REJECTED, $this->refund(54001)->state,
            'one cent more than Authorize.Net says it took must be refused.');
        $this->assertSame([], $this->provider->refundCalls,
            'and refused HERE, without asking the provider to refuse it.');

        $this->assertSame(RefundOutcome::PENDING, $this->refund(54000)->state,
            'and the whole capture is allowed, or the boundary is off by one.');
    }

    /** A capture with no amount is UNAVAILABLE; a ZERO capture is a real ceiling. */
    public function test_an_unfigured_capture_is_unavailable_and_a_zero_one_refuses(): void
    {
        $this->orderWithACapture();
        $this->provider->capture['amount'] = null;

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('did not report an amount', $outcome->reason);

        $this->provider->capture['amount'] = '0.00';

        $this->assertSame(RefundOutcome::REJECTED, $this->refund(54000)->state,
            'a numeric zero is a real ceiling and "larger than the payment" is the CORRECT '
            . 'refusal for it — collapsing it into "unknown" would skip the provider ceiling.');
    }

    /**
     * A SETTLED CAPTURE WITH NO SETTLED AMOUNT IS REFUSED — and the void path still is not.
     *
     * The seam answers `getSettleAmount()` when the provider names one and `getAuthAmount()`
     * otherwise, and an authorization can be captured for LESS than it was taken for. So measuring
     * a settled refund against the authorized figure could let through a refund bigger than the
     * money that moved, while on the void path the authorized figure is the only one there is.
     */
    public function test_a_settled_capture_with_no_settled_amount_is_refused(): void
    {
        $this->orderWithACapture();
        $this->provider->capture['amount_is_settled'] = false;

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('named no settled amount', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls);

        /* AND THE VOID PATH IS UNAFFECTED, which is the half that would break if the guard were
           written one step earlier: a capture that has not settled HAS no settled amount. */
        $this->provider = new FakeAuthorizeNetRefundApi();
        $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
        $this->provider->capture = $this->provider->transactionRow(
            AuthorizeNetRefundDriver::STATUS_CAPTURED_PENDING_SETTLEMENT
        );

        $this->assertFalse($this->provider->capture['amount_is_settled'],
            'PREMISE: a pre-settlement capture reports no settled amount, so this case is really '
            . 'driving the exception and not a second copy of the arm above.');
        $this->assertSame(RefundOutcome::SETTLED, $this->refund(54000)->state);
        $this->assertCount(1, $this->provider->voidCalls);
    }

    /** A cancelled capture is REJECTED: the customer was never charged. */
    public function test_a_cancelled_capture_is_rejected(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->provider->transactionRow(
            AuthorizeNetRefundDriver::STATUS_VOIDED
        );

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('never charged', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls);
    }

    /** A chargeback is REJECTED, because refunding it pays the customer twice. */
    public function test_a_payment_the_bank_has_already_reclaimed_is_rejected(): void
    {
        foreach (AuthorizeNetRefundDriver::ALREADY_RECLAIMED as $status) {
            $this->provider = new FakeAuthorizeNetRefundApi();
            $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
            $this->orderWithACapture();
            $this->provider->capture = $this->provider->transactionRow($status);

            $outcome = $this->refund(54000);

            $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $status);
            $this->assertStringContainsString('pay them a second time', $outcome->reason, $status);
            $this->assertStringContainsString($status, $outcome->reason,
                'the provider\'s own word belongs in the refusal, or an operator cannot look it up.');
            $this->assertSame([], $this->provider->refundCalls, $status);
        }
    }

    /** A payment that was never completed is REJECTED with its status. */
    public function test_a_payment_that_was_never_completed_is_rejected_with_its_status(): void
    {
        foreach (AuthorizeNetRefundDriver::NOTHING_TO_REFUND as $status) {
            $this->provider = new FakeAuthorizeNetRefundApi();
            $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
            $this->orderWithACapture();
            $this->provider->capture = $this->provider->transactionRow($status);

            $outcome = $this->refund(54000);

            $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $status);
            $this->assertStringContainsString($status, $outcome->reason, $status);
            $this->assertSame([], $this->provider->refundCalls, $status);
        }
    }

    /** A reference that names a REFUND is a platform-side recording fault, and says so. */
    public function test_a_reference_that_names_a_refund_is_unavailable(): void
    {
        foreach (AuthorizeNetRefundDriver::IS_ITSELF_A_REFUND as $status) {
            $this->provider = new FakeAuthorizeNetRefundApi();
            $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
            $this->orderWithACapture();
            $this->provider->capture = $this->provider->transactionRow($status);

            $outcome = $this->refund(54000);

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $status);
            $this->assertStringContainsString('is itself a refund', $outcome->reason, $status);
            $this->assertSame([], $this->provider->refundCalls, $status);
        }
    }

    /** Anything else is UNAVAILABLE and names the provider's own word. */
    public function test_a_status_this_rail_does_not_read_is_unavailable_and_names_it(): void
    {
        foreach (['underReview', 'pendingSettlement', 'chargebackReversal', 'couldNotVoid'] as $status) {
            $this->provider = new FakeAuthorizeNetRefundApi();
            $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
            $this->orderWithACapture();
            $this->provider->capture = $this->provider->transactionRow($status);

            $outcome = $this->refund(54000);

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $status);
            $this->assertStringContainsString($status, $outcome->reason, $status);
            $this->assertSame([], $this->provider->refundCalls, $status);
            $this->assertSame([], $this->provider->voidCalls,
                $status . ': guessing a void here would cancel a capture that may already be '
                . 'settling.');
        }
    }

    /** A transaction the provider will not return, and one with no state, are UNAVAILABLE. */
    public function test_a_missing_transaction_and_a_stateless_one_are_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = [
            'found' => false, 'status' => null, 'amount' => null, 'amount_is_settled' => false,
            'card_number' => null, 'card_expiry' => null,
        ];

        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(54000)->state);

        $this->provider->capture = $this->provider->transactionRow(null);

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('named no state', $outcome->reason);
    }

    /** A settled capture whose card the provider did not report is UNAVAILABLE, not attempted. */
    public function test_a_settled_capture_with_no_masked_card_is_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->capture['card_number'] = null;

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('did not report the card', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'the refund carries a payment element built from the provider\'s own masked card, and '
            . 'this platform stores no card data of its own. Sending the request without it would '
            . 'be a guess about what Authorize.Net needs.');

        /* AND THE OTHER HALF: an expiry with no number is the same refusal. */
        $this->provider->capture = $this->provider->transactionRow(
            AuthorizeNetRefundDriver::STATUS_SETTLED
        );
        $this->provider->capture['card_expiry'] = null;

        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(54000)->state);
    }

    /** Every half of the provider conversation answers UNAVAILABLE when it throws. */
    public function test_a_provider_failure_is_unavailable_in_every_half(): void
    {
        $this->orderWithACapture();
        $this->provider->throwOnTransaction = new \RuntimeException('connection refused');

        $outcome = $this->refund(54000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringNotContainsString('connection refused', $outcome->reason,
            'a provider exception message can carry request ids and fragments of what was sent — '
            . 'on this rail a masked card number among them. It is logged, not shown.');

        $this->provider = new FakeAuthorizeNetRefundApi();
        $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
        $this->provider->throwOnRefund = new \RuntimeException('boom');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(54000)->state);

        $this->provider = new FakeAuthorizeNetRefundApi();
        $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
        $this->provider->capture = $this->provider->transactionRow(
            AuthorizeNetRefundDriver::STATUS_CAPTURED_PENDING_SETTLEMENT
        );
        $this->provider->throwOnVoid = new \RuntimeException('boom');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(54000)->state);
    }

    /** The credential comes from the CAPTURE's own store, not from anywhere ambient. */
    public function test_the_credential_comes_from_the_captures_own_store(): void
    {
        [$store] = $this->orderWithACapture();

        /* A SECOND STORE WITH ITS OWN AUTHORIZE.NET ACCOUNT. If the rail read the wrong one, this
           merchant's refund would be drawn from that merchant's account. */
        [, $other] = $this->makeTenant();
        $this->settingFor($other, 'authorizenet_login_id', 'OTHER_LOGIN');
        $this->settingFor($other, 'authorizenet_transaction_key', 'OTHER_KEY');
        $this->settingFor($other, 'authorizenet_mode', 'live');

        $this->refund(54000);

        $this->assertSame([
            'login_id' => 'CAPTURE_STORE_LOGIN',
            'transaction_key' => 'CAPTURE_STORE_KEY',
            'mode' => 'sandbox',
        ], $this->provider->credentialsUsed);
    }

    /** ALL THREE credentials are required — the mode included. */
    public function test_all_three_credentials_are_required_including_the_mode(): void
    {
        foreach (['authorizenet_login_id', 'authorizenet_transaction_key', 'authorizenet_mode'] as $missing) {
            $this->provider = new FakeAuthorizeNetRefundApi();
            $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);

            [$store] = $this->orderWithACapture();
            Setting::where('store_id', $store->id)->where('name', $missing)->delete();
            app(RefundIntegrityService::class);

            $outcome = $this->refund(54000);

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $missing);
            $this->assertStringContainsString('incomplete', $outcome->reason, $missing);
            $this->assertNull($this->provider->credentialsUsed,
                $missing . ': nobody is asked. A defaulted MODE in particular would send a '
                . 'sandbox refund for a live capture, which is reported as made and pays nobody.');
        }
    }

    /** A capture this platform never recorded is UNAVAILABLE and asks nobody. */
    public function test_an_unrecorded_capture_is_unavailable_and_asks_nobody(): void
    {
        $outcome = $this->refund(54000, 'USD', 'ss-refund-key', 'nothing-recorded');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertStringContainsString('holds no record', $outcome->reason);
        $this->assertNull($this->provider->credentialsUsed);
    }

    /** The three input guards. */
    public function test_an_empty_reference_or_amount_or_currency_is_unavailable(): void
    {
        $driver = app(AuthorizeNetRefundDriver::class);

        $this->assertSame(RefundOutcome::UNAVAILABLE,
            $driver->refund('   ', 54000, 'USD', 'k')->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE,
            $driver->refund('40012345678', 0, 'USD', 'k')->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE,
            $driver->refund('40012345678', -1, 'USD', 'k')->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE,
            $driver->refund('40012345678', 54000, '  ', 'k')->state,
            'the currency is NOT sent to Authorize.Net (rule 3) and is still required: it is what '
            . 'the minor-unit figure is denominated in.');
        $this->assertNull($this->provider->credentialsUsed);
    }

    /** The amount is written in major units for the currency, in both shapes. */
    public function test_the_amount_is_written_in_major_units_for_the_currency(): void
    {
        $this->orderWithACapture();

        $this->refund(54000);
        $this->assertSame('540.00', $this->provider->refundCalls[0]['amount']);

        $this->provider = new FakeAuthorizeNetRefundApi();
        $this->app->instance(AuthorizeNetRefundApi::class, $this->provider);
        $this->provider->capture['amount'] = '1000.00';

        $this->refund(1000, 'VND');
        $this->assertSame('1000', $this->provider->refundCalls[0]['amount'],
            'VND has no minor unit, so 1000 minor units is 1000 dong and not 10.00.');
    }

    /** Partial refunds are reported as supported, which is a settled capture's capability. */
    public function test_the_driver_reports_partial_refunds_as_supported(): void
    {
        $this->assertTrue(app(AuthorizeNetRefundDriver::class)->supportsPartialRefund(),
            'answering false would refuse every partial Authorize.Net refund at the executor door, '
            . 'including the ordinary next-day one. The pre-settlement case is refused by the '
            . 'driver, which is the only place that knows the capture\'s state.');
    }

    /*
    |--------------------------------------------------------------------------
    | §C — the executor: one conversion, and a label per gateway
    |--------------------------------------------------------------------------
    */

    public function test_an_authorizenet_refund_is_recorded_under_its_own_gateway_label(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame('authorizenet-refund', $executor->refundGatewayLabelFor('authorizenet'));
        $this->assertSame('authorizenet-refund', $executor->refundGatewayLabelFor('AuthorizeNet'),
            'the column\'s capital spelling must normalise, or one order\'s two rows split across '
            . 'two gateway labels.');
    }

    /** ONE conversion, and it is the ISO one — in both directions. */
    public function test_the_executor_converts_an_authorizenet_amount_by_the_currency(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame(1070, $executor->minorUnitsFor('AuthorizeNet', 10.70, 'USD'));
        $this->assertSame(1000, $executor->minorUnitsFor('AuthorizeNet', 1000.0, 'VND'),
            'VND has no minor unit, so 1000 dong is 1000 minor units and not 100000.');
        $this->assertSame(100000, $executor->minorUnitsFor('paypal', 1000.0, 'VND'),
            'and the inherited premise is unchanged for a gateway with no rail.');

        $this->assertSame(10.70, $executor->majorUnitsFor('AuthorizeNet', 1070, 'USD'));
        $this->assertSame(1000.0, $executor->majorUnitsFor('AuthorizeNet', 1000, 'VND'),
            'the inverse must hold for the zero-decimal case too, or the over-refund guard reads '
            . 'a figure a hundred times out.');
    }

    /*
    |--------------------------------------------------------------------------
    | §D — the live refund door
    |--------------------------------------------------------------------------
    */

    /** The door leaves an accepted refund approved and unsettled until the provider says so. */
    public function test_the_door_leaves_an_accepted_refund_approved_and_unsettled(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnAnAuthorizeNetOrder();

        $body = $this->settle($merchant, $order, $refundId, '100.00');

        $this->assertSame(OrderRefundController::STATE_ACCEPT, (string) ($body['status'] ?? ''),
            'the door answered: ' . json_encode($body));
        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'Authorize.Net accepted it and reports a refund as pending settlement until the batch '
            . 'closes. Recording REFUNDED here is exactly what I6 forbids.'
        );
        $this->assertNotEmpty($this->provider->refundCalls,
            'PREMISE: the provider really was asked — otherwise this would pass against a rail '
            . 'that does nothing.');
    }

    /** THE PROVIDER IS ASKED FOR THE CAPPED FIGURE, never the posted one. */
    public function test_the_provider_is_asked_for_the_capped_figure_and_not_the_posted_one(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnAnAuthorizeNetOrder();

        $this->settle($merchant, $order, $refundId, '999.00');

        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('100.00', $this->provider->refundCalls[0]['amount'],
            'the entitlement limit is the returned goods (100.00); a posted 999.00 must not reach '
            . 'the provider. This cap is also the ONLY guard against a second payout on this rail '
            . '— see §E on what Authorize.Net does not offer.');
    }

    /*
    |--------------------------------------------------------------------------
    | §E — the SDK lives in one class, and the measurements the rail rests on
    |--------------------------------------------------------------------------
    */

    /**
     * NO CLASS IN THIS RAIL BUT THE API IMPLEMENTATION KNOWS AUTHORIZE.NET'S SDK.
     *
     * Comment-stripped, because CLAUDE.md §3 records eight occasions on which a census was
     * satisfied — or broken — by prose about the thing it measures, and this rail's own docblocks
     * name the SDK's classes while explaining that they must not appear there.
     */
    public function test_only_the_api_implementation_knows_about_the_authorizenet_sdk(): void
    {
        $rail = [
            'AuthorizeNetCaptureHandoff.php', 'AuthorizeNetRefundApi.php',
            'AuthorizeNetRefundDriver.php', 'CaptureHandoff.php', 'CaptureHandoffRegistry.php',
            'RefundDriverRegistry.php', 'GatewayRefundExecutor.php', 'RefundOutcome.php',
            'RefundDriver.php',
        ];

        foreach ($rail as $file) {
            $source = $this->sourceWithoutComments(
                base_path('app/Services/Payments/Refunds/' . $file)
            );

            $this->assertStringNotContainsString('net\\authorize', $source,
                $file . ' names Authorize.Net\'s SDK. This container has outbound egress, so a '
                . 'provider call written here would leave the container from a test run — and on '
                . 'this rail the call is a refundTransaction.');
        }

        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/AuthorizeNetSdkRefundApi.php')
        );

        foreach ([
            'net\\authorize\\api\\contract\\v1',
            'net\\authorize\\api\\controller',
            'net\\authorize\\api\\constants\\ANetEnvironment',
        ] as $sdk) {
            $this->assertStringContainsString($sdk, $implementation,
                'and the one class that IS allowed to must really hold the conversation, or this '
                . 'census would pass against a rail that talks to nobody.');
        }
    }

    /**
     * THE CREDENTIAL AND THE ENVIRONMENT TRAVEL PER CALL — no static, and no defaulted endpoint.
     *
     * The other four rails need this because their clients hold the key on a static. This one does
     * not, and the assertion that matters here is the ENDPOINT: `executeWithApiResponse()` defaults
     * to `ANetEnvironment::CUSTOM`, so a call that omitted the argument would go nowhere useful,
     * and one that hard-coded either environment would send half of all stores' refunds to the
     * server that did not take the money.
     */
    public function test_the_rail_passes_its_credentials_and_environment_per_call(): void
    {
        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/AuthorizeNetSdkRefundApi.php')
        );

        $this->assertSame(
            substr_count($implementation, 'executeWithApiResponse('),
            substr_count($implementation, 'executeWithApiResponse($this->endpoint('),
            'every provider call must take the endpoint from the capture\'s own store\'s mode. A '
            . 'hard-coded or defaulted environment is a refund sent to the wrong server.'
        );

        $this->assertStringContainsString('ANetEnvironment::PRODUCTION', $implementation);
        $this->assertStringContainsString('ANetEnvironment::SANDBOX', $implementation);
        $this->assertSame(1, substr_count($implementation, 'private function endpoint('),
            'one place decides which server a call goes to.');
    }

    /**
     * THE THREE ABSENCES THIS RAIL'S DESIGN RESTS ON, MEASURED AGAINST THE INSTALLED SDK.
     *
     * Each is load-bearing and each would be removed silently by a dependency bump:
     *
     *   - **no idempotency argument on a transaction request**, which is why the 20-character
     *     marker is documented as reconciliation and the platform's entitlement cap is named as
     *     the actual guard;
     *   - **no refunded-so-far total on a transaction's details, and no `refTransId` on the row
     *     shape either list returns**, which is why the ceiling is the capture's own figure rather
     *     than `capture − refunds so far` as on the Mollie and Xendit rails;
     *   - **no currency anywhere on a transaction's details**, which is why rule 3 is met by
     *     sending no currency on either leg rather than by comparing two.
     *
     * **AND THE POSITIVE HALF IS ASSERTED TOO**: `duplicateWindow` IS in the schema, so this rail's
     * claim is *"the provider has a duplicate-window setting whose semantics are not established
     * here"* and not *"the provider offers nothing"*. If a future reader establishes what it
     * compares, that is the change that would let this rail claim idempotency.
     */
    public function test_the_providers_measured_absences_are_still_absent(): void
    {
        $idempotent = array_filter(
            get_class_methods(\net\authorize\api\contract\v1\TransactionRequestType::class),
            static fn (string $method): bool => str_contains(strtolower($method), 'idempot')
        );

        $this->assertSame([], array_values($idempotent),
            'a transaction request now has an idempotency setter. RefundDriver rule 2 can be met '
            . 'by the provider after all — use it, and rewrite the driver\'s rule 2 note.');

        $details = get_class_methods(\net\authorize\api\contract\v1\TransactionDetailsType::class);

        $this->assertSame([], array_values(array_filter(
            $details,
            static fn (string $method): bool => str_contains(strtolower($method), 'currency')
        )), 'the details now report a currency, so rule 3 can be met by COMPARING rather than by '
            . 'construction. The driver\'s rule 3 note must be rewritten.');

        $this->assertSame([], array_values(array_filter(
            $details,
            static fn (string $method): bool => str_contains(strtolower($method), 'refundedamount')
                || str_contains(strtolower($method), 'totalrefund')
        )), 'the details now report a refunded total, so the ceiling can be capture − refunded as '
            . 'on the Mollie and Xendit rails.');

        $this->assertFalse(
            method_exists(\net\authorize\api\contract\v1\TransactionSummaryType::class, 'getRefTransId'),
            'a transaction summary now names the transaction it refunds, so refunds CAN be tied to '
            . 'their capture from a list and the refunded-so-far total becomes establishable.'
        );

        /* THE POSITIVE CONTROL, so the paragraph above is a measurement and not a shrug. */
        $this->assertStringContainsString('duplicateWindow',
            file_get_contents(base_path('vendor/authorizenet/authorizenet/AnetApiSchema.xsd')),
            'PREMISE: the provider does have a duplicate-window setting. The rail\'s claim is '
            . 'about its unestablished semantics, not about its absence.');
    }

    /**
     * EVERY STATUS AND TRANSACTION TYPE THIS RAIL NAMES IS IN THE PROVIDER'S OWN ENUM.
     *
     * **A TYPO HERE IS SILENT AND EXPENSIVE.** A misspelt status simply never matches, so the
     * capture falls through to the UNAVAILABLE arm and the rail refuses every refund of that kind
     * while looking like it works — and a misspelt `transactionType` would be a request
     * Authorize.Net rejects. The schema is the authority, so it is read.
     */
    public function test_every_status_and_type_this_rail_names_is_in_the_providers_schema(): void
    {
        $schema = file_get_contents(base_path('vendor/authorizenet/authorizenet/AnetApiSchema.xsd'));

        $statuses = $this->enumValues($schema, 'transactionStatusEnum');
        $types = $this->enumValues($schema, 'transactionTypeEnum');

        $this->assertNotEmpty($statuses, 'PREMISE: the status enum was found in the schema.');
        $this->assertNotEmpty($types, 'PREMISE: the type enum was found in the schema.');

        $named = array_merge(
            [
                AuthorizeNetRefundDriver::STATUS_SETTLED,
                AuthorizeNetRefundDriver::STATUS_CAPTURED_PENDING_SETTLEMENT,
                AuthorizeNetRefundDriver::STATUS_AUTHORIZED_PENDING_CAPTURE,
                AuthorizeNetRefundDriver::STATUS_VOIDED,
                AuthorizeNetRefundDriver::STATUS_REFUND_PENDING_SETTLEMENT,
                AuthorizeNetRefundDriver::STATUS_REFUND_SETTLED,
            ],
            AuthorizeNetRefundDriver::VOIDABLE,
            AuthorizeNetRefundDriver::NOTHING_TO_REFUND,
            AuthorizeNetRefundDriver::ALREADY_RECLAIMED,
            AuthorizeNetRefundDriver::IS_ITSELF_A_REFUND
        );

        foreach ($named as $status) {
            $this->assertContains($status, $statuses,
                $status . ' is not a transactionStatusEnum value in the installed schema, so it '
                . 'can never match and the rail silently refuses every capture in that state.');
        }

        foreach ([AuthorizeNetSdkRefundApi::TYPE_REFUND, AuthorizeNetSdkRefundApi::TYPE_VOID] as $type) {
            $this->assertContains($type, $types,
                $type . ' is not a transactionTypeEnum value, so the provider would reject the '
                . 'request outright.');
        }

        /* THE NEGATIVE CONTROL: this census must be able to FAIL. */
        $this->assertNotContains('refundedPerfectlyWell', $statuses,
            'if an invented status reads as present, the extraction is matching the whole file '
            . 'rather than the enum and every assertion above is vacuous.');
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /**
     * The `<xs:enumeration value="…">` values of ONE named simple type.
     *
     * SCOPED TO THE TYPE'S OWN BLOCK, which CLAUDE.md §3 is explicit about: *"an assertion over a
     * whole 7,000-line stylesheet answers 'does this string exist anywhere'"*. `settlementStateEnum`
     * repeats three of `transactionStatusEnum`'s values a few lines below it, so a whole-file
     * search would credit the wrong enum.
     *
     * @return list<string>
     */
    private function enumValues(string $schema, string $type): array
    {
        $start = strpos($schema, 'name="' . $type . '"');

        if ($start === false) {
            return [];
        }

        $end = strpos($schema, '</xs:simpleType>', $start);
        $block = substr($schema, $start, $end === false ? null : $end - $start);

        preg_match_all('/<xs:enumeration value="([^"]+)"/', $block, $matches);

        return $matches[1];
    }

    /** @return array{0: Store, 1: Order} */
    private function orderWithACapture(): array
    {
        [, $store] = $this->makeTenant();
        $order = $this->authorizeNetOrder($store);

        $this->settingFor($store, 'authorizenet_login_id', 'CAPTURE_STORE_LOGIN');
        $this->settingFor($store, 'authorizenet_transaction_key', 'CAPTURE_STORE_KEY');
        $this->settingFor($store, 'authorizenet_mode', 'sandbox');

        GatewayReference::recordBoundCapture(
            $store->id, 'authorizenet', '40012345678', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        return [$store, $order];
    }

    private function authorizeNetOrder(Store $store, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            /* THE CAPITAL SPELLING, which is what the column really stores. */
            'payment_type' => 'AuthorizeNet',
            'payment_status' => 'Paid',
            'currency_code' => 'USD',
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
        string $currency = 'USD',
        string $key = 'ss-refund-abcdef0123456789abcdef0123456789',
        string $reference = '40012345678'
    ): RefundOutcome {
        return app(AuthorizeNetRefundDriver::class)->refund($reference, $minorUnits, $currency, $key);
    }

    /** @return array{0: \App\Models\User, 1: Store, 2: Order, 3: int} */
    private function acceptedRefundOnAnAuthorizeNetOrder(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->authorizeNetOrder($store);
        $this->settingFor($store, 'authorizenet_login_id', 'CAPTURE_STORE_LOGIN');
        $this->settingFor($store, 'authorizenet_transaction_key', 'CAPTURE_STORE_KEY');
        $this->settingFor($store, 'authorizenet_mode', 'sandbox');

        GatewayReference::recordBoundCapture(
            $store->id, 'authorizenet', '40012345678', $order->id, '540.00', GatewayReference::UNKNOWN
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
 * {@see AuthorizeNetRefundApi} declares and nothing else, so every branch of the driver is
 * exercised with no socket opened.
 *
 * `transaction()` IS ASKED TWICE ON THE HAPPY PATH — once for the capture and once to read the
 * refund back — so the fake keeps an id-keyed map that wins over the default capture row. Without
 * that, the read-back would answer the CAPTURE's status and the settlement case could not be driven
 * at all.
 */
class FakeAuthorizeNetRefundApi implements AuthorizeNetRefundApi
{
    /** @var array{found: bool, status: ?string, amount: ?string, amount_is_settled: bool, card_number: ?string, card_expiry: ?string} */
    public array $capture;

    /** @var array<string, array<string, mixed>> transaction id => answer, consulted first */
    public array $transactions = [];

    /** @var array{approved: bool, id: ?string, code: ?string, message: ?string} */
    public array $refund = [
        'approved' => true, 'id' => 'txn_refund', 'code' => '1',
        'message' => 'This transaction has been approved.',
    ];

    /** @var array{approved: bool, id: ?string, code: ?string, message: ?string} */
    public array $void = [
        'approved' => true, 'id' => 'txn_void', 'code' => '1',
        'message' => 'This transaction has been approved.',
    ];

    public ?\Throwable $throwOnTransaction = null;
    public ?\Throwable $throwOnReadBack = null;
    public ?\Throwable $throwOnRefund = null;
    public ?\Throwable $throwOnVoid = null;

    /** @var array<string, string>|null */
    public ?array $credentialsUsed = null;

    /** @var list<string> */
    public array $transactionsAskedFor = [];

    /** @var list<array{capture: string, amount: string, card: string, expiry: string, reference: string}> */
    public array $refundCalls = [];

    /** @var list<array{capture: string, reference: string}> */
    public array $voidCalls = [];

    public function __construct()
    {
        $this->capture = $this->transactionRow(AuthorizeNetRefundDriver::STATUS_SETTLED);
    }

    /**
     * One transaction answer, with the status swapped — so a case states the status it is about and
     * nothing else.
     *
     * @return array{found: bool, status: ?string, amount: ?string, amount_is_settled: bool, card_number: ?string, card_expiry: ?string}
     */
    public function transactionRow(?string $status): array
    {
        return [
            'found' => true,
            'status' => $status,
            'amount' => '540.00',
            'amount_is_settled' => $status === AuthorizeNetRefundDriver::STATUS_SETTLED,
            /* AUTHORIZE.NET'S OWN MASKED FORM, which is what `CreditCardMaskedType` reports. */
            'card_number' => 'XXXX1111',
            'card_expiry' => 'XXXX',
        ];
    }

    public function transaction(array $credentials, string $transactionId): array
    {
        $this->credentialsUsed = $credentials;
        $this->transactionsAskedFor[] = $transactionId;

        if (count($this->transactionsAskedFor) === 1 && $this->throwOnTransaction !== null) {
            throw $this->throwOnTransaction;
        }

        if (count($this->transactionsAskedFor) > 1 && $this->throwOnReadBack !== null) {
            throw $this->throwOnReadBack;
        }

        return $this->transactions[$transactionId] ?? $this->capture;
    }

    public function refund(
        array $credentials,
        string $captureTransactionId,
        string $amount,
        string $maskedCardNumber,
        string $maskedCardExpiry,
        string $reference
    ): array {
        $this->credentialsUsed = $credentials;
        $this->refundCalls[] = [
            'capture' => $captureTransactionId, 'amount' => $amount,
            'card' => $maskedCardNumber, 'expiry' => $maskedCardExpiry, 'reference' => $reference,
        ];

        if ($this->throwOnRefund !== null) {
            throw $this->throwOnRefund;
        }

        return $this->refund;
    }

    public function void(array $credentials, string $captureTransactionId, string $reference): array
    {
        $this->credentialsUsed = $credentials;
        $this->voidCalls[] = ['capture' => $captureTransactionId, 'reference' => $reference];

        if ($this->throwOnVoid !== null) {
            throw $this->throwOnVoid;
        }

        return $this->void;
    }
}
