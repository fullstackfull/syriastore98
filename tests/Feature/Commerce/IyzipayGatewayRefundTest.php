<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Services\GatewayReference;
use App\Services\Payments\Refunds\GatewayRefundExecutor;
use App\Services\Payments\Refunds\IyzipayCaptureHandoff;
use App\Services\Payments\Refunds\IyzipayRefundApi;
use App\Services\Payments\Refunds\IyzipayRefundDriver;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P6-05` — THE SEVENTH GATEWAY REFUND RAIL, AND THE ONE THAT MUST ASK THE PROVIDER WHICH
 * TRANSACTION TO REFUND.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02: *"Implement supported refund rails through the existing financial
 * architecture. Respect provider capabilities, original captured payments, currency, partial
 * refunds, idempotency, authorization and confirmed provider settlement. **Never label an approved
 * request as refunded before genuine settlement evidence exists.** Missing credentials or provider
 * capabilities are genuine dependencies, not authorization to fabricate functionality."*
 *
 * WHAT MAKES IYZICO DIFFERENT FROM THE SIX RAILS BEFORE IT, and why each half is driven here:
 *
 *  1. **THE REMEMBERED REFERENCE IS NOT A CAPTURE — IT IS THE HANDLE THAT RESOLVES ONE.** Every
 *     earlier rail keeps an identifier the provider's own refund endpoint accepts. iyzico's takes a
 *     `paymentTransactionId`, which exists only inside the payment, so this rail keeps the
 *     checkout-form token `CheckoutFormInitialize::getToken()` hands back at initiation and spends
 *     one `CheckoutForm::retrieve` at refund time. §A drives the handoff; §B drives the hop,
 *     including the case the hop exists to refuse — a payment holding more than one transaction.
 *  2. **A `remember()` CALL THAT HAS TO READ THE NONCE BEFORE `$request` IS REPLACED.**
 *     `processIyziPay()` reassigns `$request` to iyzico's own request object half-way through, so
 *     the nonce is captured into a local first. Getting that wrong does not fail: it silently
 *     degrades `CaptureHandoff`'s first agreement to *"no nonce present"*. §A asserts the ORDERING
 *     from source, which is the only place it is visible.
 *  3. **AN ACCEPTED REFUND IS `PENDING`, AND `SETTLED` IS UNREACHABLE — for a reason unlike every
 *     other rail's.** The installed library carries NO refund-status field; the `status` it does
 *     carry is the API-CALL status every call in it shares. §B drives the accepted case and §E
 *     asserts from source that the driver never calls `RefundOutcome::settled()`.
 *  4. **THE ENVIRONMENT IS A REAL PER-STORE CREDENTIAL AND IS REFUSED WHEN ABSENT.** Unlike
 *     midtrans, whose charge path pins sandbox, `iyzipay_mode` is a store setting the charge reads
 *     — so a refund sent to the wrong base URL would be accepted by the server that never took the
 *     money. §B drives both modes and the unset case.
 *  5. **NO PROVIDER IDEMPOTENCY AND NO REFUNDED-SO-FAR TOTAL**, both measured as absences. §B drives
 *     the ceiling that remains (the capture's own figure) and §E asserts that the executor's key is
 *     NOT smuggled into the payload as a conversation id.
 *
 * NO EGRESS, AND §E ASSERTS IT FROM THE SOURCE. CLAUDE.md §3: this container has outbound egress and
 * a lane has already sent a fabricated credential to a live payment provider from here. The provider
 * conversation is an interface ({@see IyzipayRefundApi}), the only class that names the SDK is
 * `IyzipaySdkRefundApi`, and no test binds it.
 */
class IyzipayGatewayRefundTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const TOKEN = 'cf-token-9d41b0c7e5a24f';

    private FakeIyzipayRefundApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeIyzipayRefundApi();
        $this->app->instance(IyzipayRefundApi::class, $this->provider);
    }

    /*
    |--------------------------------------------------------------------------
    | §A — the handoff: how the checkout-form token reaches the order
    |--------------------------------------------------------------------------
    */

    /** PREMISE: seven gateways have a rail, and the contract-bearing rest still do not. */
    public function test_premise_iyzipay_is_the_seventh_gateway_with_a_refund_rail(): void
    {
        $registry = app(RefundDriverRegistry::class);

        $this->assertSame(
            ['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'],
            $registry->paymentTypes()
        );
        $this->assertInstanceOf(IyzipayRefundDriver::class, $registry->for('iyzipay'));
        $this->assertInstanceOf(IyzipayRefundDriver::class, $registry->for('IyziPay'),
            'the registry normalises, so the mixed-case spelling the handler\'s own method name uses '
            . 'must still resolve.');
        $this->assertNull($registry->for('paypal'),
            'the negative half: a gateway with a contract here but no driver must still resolve to '
            . 'none.');
        $this->assertNull($registry->unsupportedReason('iyzipay'),
            'and iyzipay has left every unsupported cause — a gateway with a rail AND a refusal '
            . 'would print "unsupported" over a refund that works.');
    }

    /**
     * PREMISE: the token really is handed to this rail, AND the nonce is read BEFORE `$request` is
     * replaced.
     *
     * Asserted over comment-stripped source because §A drives `remember()` directly, so the whole
     * storefront half of the rail could be missing from `processIyziPay()` and every other case here
     * would still pass — the shape CLAUDE.md calls a test that passes for the wrong reason. The
     * ORDERING is asserted for a sharper reason: getting it wrong throws no error and fails no
     * assertion anywhere else, it merely stops the nonce agreement protecting anything.
     */
    public function test_premise_the_token_is_handed_to_the_rail_before_the_request_is_replaced(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString('IyzipayCaptureHandoff::class)->remember(', $initiation,
            'PREMISE: `processIyziPay()` must hand the checkout token to this rail, or no iyzipay '
            . 'order ever gets a capture reference and every refund refuses for want of evidence.');

        $this->assertStringContainsString('$checkoutFormInitialize->getToken()', $initiation,
            'PREMISE: and it must hand over the TOKEN — the value the handler used to drop in favour '
            . 'of getpaymentPageUrl().');

        $nonceRead = strpos($initiation, '$checkoutNonceForTheCaptureHandoff = is_array($request)');
        $reassignment = strpos($initiation, '$request = new \\Iyzipay\\Request\\CreateCheckoutFormInitializeRequest();');
        $remember = strpos($initiation, 'IyzipayCaptureHandoff::class)->remember(');

        $this->assertNotFalse($nonceRead, 'the local that carries the checkout nonce has been renamed or removed.');
        $this->assertNotFalse($reassignment, 'PREMISE: `processIyziPay()` still reassigns $request to iyzico\'s own request object.');
        $this->assertNotFalse($remember);

        $this->assertLessThan($reassignment, $nonceRead,
            'THE ORDERING IS THE WHOLE POINT: once $request is iyzico\'s request object it has no '
            . 'input() and no checkout nonce, so reading the nonce after this line degrades '
            . 'CaptureHandoff\'s first agreement to "no nonce present" — which does not refuse, it '
            . 'just stops protecting against the abandoned-checkout case, silently.');
        $this->assertLessThan($remember, $reassignment,
            'and the remember() call necessarily sits after the provider call, which is why the '
            . 'nonce had to be captured into a local at all.');
    }

    /** The column stores the LOWER-CASE spelling, and the rail normalises regardless. */
    public function test_premise_the_column_stores_the_lower_case_spelling(): void
    {
        $this->assertSame('iyzipay', IyzipayCaptureHandoff::GATEWAY);

        $service = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString("case 'iyzipay':", $service,
            'PREMISE: the dispatcher\'s own case label is the lower-case one, so unlike Braintree '
            . 'and Xendit there is no capital reaching orders.payment_type here — even though the '
            . 'handler it dispatches to is spelled processIyziPay().');
    }

    /** The handoff has a key of its own, not one any other feature writes. */
    public function test_the_rail_has_its_own_session_key(): void
    {
        $this->assertSame('ss_iyzipay_capture_reference', IyzipayCaptureHandoff::SESSION_KEY);
    }

    /** The token is bound to the order, store-scoped under the normalised label. */
    public function test_the_token_is_bound_to_the_order(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->iyzipayOrder($store);
        $handoff = app(IyzipayCaptureHandoff::class);

        $this->assertTrue($handoff->remember(self::TOKEN, $store->id, 'nonce-1'));
        $this->assertTrue($handoff->bindToOrder($order, 'nonce-1'));

        $this->assertSame(self::TOKEN, $handoff->referenceFor($order));
        $this->assertSame(self::TOKEN,
            GatewayReference::referenceFor($store->id, 'iyzipay', $order->id));
    }

    /** An order paid another way must not carry this gateway's capture reference. */
    public function test_an_order_paid_another_way_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $cash = $this->iyzipayOrder($store, ['payment_type' => 'cod']);
        $handoff = app(IyzipayCaptureHandoff::class);

        $handoff->remember(self::TOKEN, $store->id, 'nonce-1');

        $this->assertFalse($handoff->bindToOrder($cash, 'nonce-1'),
            'a cod order carrying a gateway capture reference would offer a gateway refund for cash '
            . 'the merchant is holding in a bag.');
        $this->assertNull(GatewayReference::referenceFor($store->id, 'iyzipay', $cash->id));
    }

    /** A token minted for another checkout is refused. */
    public function test_a_token_minted_for_another_checkout_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->iyzipayOrder($store);
        $handoff = app(IyzipayCaptureHandoff::class);

        $handoff->remember(self::TOKEN, $store->id, 'nonce-one');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-two'));
        $this->assertNull($handoff->referenceFor($order));
    }

    /** And a token minted for another store is refused. */
    public function test_a_token_minted_for_another_store_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        [, $other] = $this->makeTenant();
        $order = $this->iyzipayOrder($store);
        $handoff = app(IyzipayCaptureHandoff::class);

        $handoff->remember(self::TOKEN, $other->id, 'nonce-x');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-x'),
            'the credentials a refund is made with are the capture\'s own store\'s, so a token '
            . 'recorded against the wrong store is a refund drawn from the wrong tenant\'s iyzico '
            . 'account.');
    }

    /** Single use, whatever the verdict. */
    public function test_the_remembered_token_is_used_once(): void
    {
        [, $store] = $this->makeTenant();
        $first = $this->iyzipayOrder($store);
        $second = $this->iyzipayOrder($store);
        $handoff = app(IyzipayCaptureHandoff::class);

        $handoff->remember(self::TOKEN, $store->id, 'nonce-once');
        $this->assertTrue($handoff->bindToOrder($first, 'nonce-once'));
        $this->assertFalse($handoff->bindToOrder($second, 'nonce-once'),
            'a second order in the same session must not inherit the first order\'s capture.');

        $this->assertNull(GatewayReference::referenceFor($store->id, 'iyzipay', $second->id));
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the driver, and the provider facts that decide its answers
    |--------------------------------------------------------------------------
    */

    /**
     * AN ACCEPTED IYZICO REFUND IS `PENDING`, AND THERE IS NO PATH TO `SETTLED` — the money
     * assertion of this file.
     */
    public function test_an_accepted_refund_is_pending_and_can_never_become_a_settlement(): void
    {
        $this->orderWithACapture();

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::PENDING, $outcome->state,
            'the installed iyzico library carries no refund-status field at all — only the API-CALL '
            . 'status every call in it shares — so a settlement cannot be established and `I6` '
            . 'forbids claiming it. Reason: ' . $outcome->reason);
        $this->assertSame('AUTH-77421', $outcome->providerReference,
            'and the reference is iyzico\'s authCode for the REFUND, not the paymentTransactionId, '
            . 'which names the capture and would collide on a second partial under '
            . 'order_gateway_references\' unique key.');
        $this->assertFalse($outcome->isGenuineSettlement());
        $this->assertStringContainsString('does not report a refund\'s completion', $outcome->reason,
            'and the merchant is told WHY it is not settled, not merely that it is not.');
    }

    /** THE HOP: the refund names the transaction the retrieve resolved, never the token. */
    public function test_the_refund_names_the_transaction_the_retrieve_resolved(): void
    {
        $this->orderWithACapture();

        $this->refund(10000);

        $this->assertSame(self::TOKEN, $this->provider->captureAskedFor,
            'the retrieve is asked for the TOKEN this platform kept.');
        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('PT-55001', $this->provider->refundCalls[0]['payment_transaction_id'],
            'and the refund names the paymentTransactionId that came back — passing the token here '
            . 'would be refused by iyzico, and passing an order id would refund nothing.');
    }

    /** A `failure` answer from iyzico is a DEFINITE refusal, named with its code, never a retry. */
    public function test_a_provider_refusal_is_rejected_with_its_error_code(): void
    {
        $this->orderWithACapture();
        $this->provider->refund = [
            'accepted' => false, 'refused' => true, 'error_code' => '5088', 'reference' => null,
        ];

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('5088', $outcome->reason,
            'iyzico returns its refusals with an errorCode rather than throwing; an operator looks '
            . 'the code up, so it belongs in the refusal.');
    }

    /**
     * ACCEPTED BUT NAMING NOTHING IS STILL `PENDING` — AND THIS IS WHERE THIS RAIL DIFFERS FROM
     * MIDTRANS ON PURPOSE.
     *
     * Midtrans answers `UNAVAILABLE` there because its `refund_key` IS the provider's handle on the
     * refund, so an answer without one means the provider recorded nothing this platform can point
     * at. iyzico's `authCode` is a label it issues, not a key this platform sent, and
     * `RefundOutcome::pending()` takes a null reference precisely because some providers issue one
     * later. Telling a merchant "nothing happened" about a refund iyzico has accepted would be the
     * wrong error in the direction that loses money twice.
     */
    public function test_an_accepted_refund_that_names_nothing_is_still_pending(): void
    {
        $this->orderWithACapture();
        $this->provider->refund = [
            'accepted' => true, 'refused' => false, 'error_code' => null, 'reference' => null,
        ];

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::PENDING, $outcome->state, $outcome->reason);
        $this->assertNull($outcome->providerReference);
        $this->assertFalse($outcome->isGenuineSettlement(),
            'and it is still not a settlement — a pending outcome with no reference cannot become '
            . 'one.');
    }

    /** Neither accepted nor a definite refusal is `UNAVAILABLE`: nothing authoritative was learned. */
    public function test_an_answer_that_is_neither_accepted_nor_refused_is_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->refund = [
            'accepted' => false, 'refused' => false, 'error_code' => null, 'reference' => null,
        ];

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('merchant panel', $outcome->reason,
            'the merchant is sent to look rather than told the refund failed, because the money may '
            . 'or may not have moved — which is what UNAVAILABLE means.');
    }

    /**
     * THE CEILING IS THE CAPTURE'S OWN PAID FIGURE, because iyzico reports no refunded total.
     *
     * Measured as an ABSENCE in §E. The guard against a second payout is the platform's entitlement
     * cap, and the residual — a refund made by hand in the iyzico panel — is stated on the driver.
     */
    public function test_the_ceiling_is_the_captures_own_paid_figure(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->captureAnswer(['amount' => '540.00']);

        $this->assertSame(RefundOutcome::PENDING, $this->refund(54000)->state,
            'the whole capture may be refunded.');

        $this->provider->refundCalls = [];
        $outcome = $this->refund(54001);

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'and one minor unit over the capture is refused BEFORE the provider is asked — the '
            . 'refusal is the platform\'s, so no refund call is made at all.');
    }

    /** A capture iyzico puts no figure on cannot be compared with, so nothing is sent. */
    public function test_a_capture_with_no_amount_is_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->captureAnswer(['amount' => null]);

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'the comparison is the only provider-side ceiling this rail has, so an unmeasurable '
            . 'capture refuses rather than passing the amount through.');
    }

    /** A payment iyzico reports as failed is `REJECTED`: there is no capture to refund. */
    public function test_a_failed_payment_is_rejected(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->captureAnswer(['payment_status' => 'FAILURE']);

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('failed', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'refunding a payment that never completed pays the customer money the merchant never '
            . 'received.');
    }

    /**
     * A `paymentStatus` THIS RAIL DOES NOT KNOW IS `UNAVAILABLE` AND NAMES THE PROVIDER'S OWN WORD.
     *
     * The installed library declares NO `paymentStatus` vocabulary, so this is the fail-safe the
     * driver's shape provides: a lifecycle that gains a state refuses safely and an operator can
     * look the word up, rather than the rail guessing a refund or a refusal for a state it does not
     * know.
     */
    public function test_an_unknown_payment_status_is_unavailable_and_names_it(): void
    {
        $this->orderWithACapture();

        foreach (['INIT_THREEDS', 'CALLBACK_THREEDS', 'PENDING_CREDIT', 'SOMETHING_NEW'] as $status) {
            $this->provider->refundCalls = [];
            $this->provider->capture = $this->captureAnswer(['payment_status' => $status]);

            $outcome = $this->refund(10000);

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state,
                $status . ' must refuse safely: ' . $outcome->reason);
            $this->assertStringContainsString(strtolower($status), strtolower($outcome->reason),
                'and the provider\'s own word must be in the message, because that is the only thing '
                . 'an operator can look up.');
            $this->assertSame([], $this->provider->refundCalls);
        }
    }

    /** A retrieve iyzico refuses is `UNAVAILABLE` with its code — not a statement about the payment. */
    public function test_a_refused_retrieve_is_unavailable_with_its_code(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->captureAnswer(['status' => 'failure', 'error_code' => '1001']);

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('1001', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'a wrong key or an unknown token says nothing about whether the payment exists, so this '
            . 'is UNAVAILABLE rather than REJECTED and nothing is sent.');
    }

    /** A payment with no transaction inside it cannot be refunded: a refund has to name one. */
    public function test_a_payment_with_no_transaction_is_unavailable(): void
    {
        $this->orderWithACapture();

        foreach ([
            ['transaction_id' => null, 'transaction_count' => 0],
            ['transaction_id' => null, 'transaction_count' => 1],
            ['transaction_id' => 'PT-55001', 'transaction_count' => 0],
        ] as $shape) {
            $this->provider->refundCalls = [];
            $this->provider->capture = $this->captureAnswer($shape);

            $outcome = $this->refund(10000);

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state,
                json_encode($shape) . ' => ' . $outcome->reason);
            $this->assertSame([], $this->provider->refundCalls);
        }
    }

    /**
     * A PAYMENT HOLDING MORE THAN ONE TRANSACTION IS REFUSED RATHER THAN GUESSED AT.
     *
     * iyzico refunds ONE transaction at a time and `processIyziPay()` sends exactly one basket item,
     * so a payment with several was not written by that handler. Picking one would refund part of
     * the money and record the whole amount.
     */
    public function test_a_payment_with_several_transactions_is_unavailable(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->captureAnswer(['transaction_count' => 3]);

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('more than one transaction', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            'and nothing is sent: a partial refund of the wrong transaction is money out of the '
            . 'wrong payment.');
    }

    /** PREMISE for the case above: the storefront really does send exactly one basket item. */
    public function test_premise_the_storefront_checkout_sends_one_basket_item(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString('$basketItems[0] = $firstBasketItem;', $initiation,
            'PREMISE: `processIyziPay()` builds a single-element basket priced at the order total, '
            . 'which is why a payment with several transactions is treated as not this handler\'s. '
            . 'If the checkout ever itemises the cart, the several-transactions refusal becomes a '
            . 'real limitation rather than a safety net and must be re-read.');
        $this->assertStringContainsString("\$firstBasketItem->setId(\"BI101\");", $initiation);
    }

    /** A currency disagreement is refused and nothing is converted. */
    public function test_a_currency_disagreement_is_refused_and_nothing_is_converted(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->captureAnswer(['currency' => 'EUR']);

        $outcome = $this->refund(10000, 'TRY');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state, $outcome->reason);
        $this->assertStringContainsString('EUR', $outcome->reason);
        $this->assertStringContainsString('TRY', $outcome->reason);
        $this->assertSame([], $this->provider->refundCalls,
            '`StoreCurrencyConversionService` really does leave two records of one payment in '
            . 'different denominations, so a driver that converted would turn a recorded hazard '
            . 'into money in the wrong unit.');
    }

    /** A transport throw in either half is `UNAVAILABLE`: the money may or may not have moved. */
    public function test_a_provider_failure_is_unavailable_in_every_half(): void
    {
        $this->orderWithACapture();
        $this->provider->throwOnCapture = new \RuntimeException('connection reset');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(10000)->state);

        $this->provider->throwOnCapture = null;
        $this->provider->throwOnRefund = new \RuntimeException('connection reset');

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertStringNotContainsString('connection reset', $outcome->reason,
            'the provider\'s exception message is logged, not shown: it can carry request ids and '
            . 'fragments of what was sent, and this reason reaches a merchant\'s screen.');
    }

    /*
    |--------------------------------------------------------------------------
    | §B2 — the credential, which on this rail includes the environment
    |--------------------------------------------------------------------------
    */

    /** The three credentials come from the CAPTURE's own store, and the names are the charge's. */
    public function test_the_credentials_come_from_the_captures_own_store(): void
    {
        [$store] = $this->orderWithACapture();
        [, $other] = $this->makeTenant();
        $this->settingFor($other, 'iyzipay_private_key', 'OTHER-TENANT-API');
        $this->settingFor($other, 'iyzipay_secret_key', 'OTHER-TENANT-SECRET');
        $this->settingFor($other, 'iyzipay_mode', 'sandbox');

        $this->refund(10000);

        $this->assertSame([
            'api_key' => 'sandbox-API-KEY-OF-' . $store->id,
            'secret_key' => 'sandbox-SECRET-OF-' . $store->id,
            'base_url' => IyzipayRefundDriver::SANDBOX_BASE_URL,
        ], $this->provider->credentialsUsed,
            'the refund is made from the account that took the money, resolved from '
            . 'order_gateway_references — never from getCurrentStore(), which on a queue run is '
            . 'nobody and on a merchant request is their panel session.');
    }

    /**
     * THE MODE DECIDES THE HOST, AND AN UNSET MODE IS REFUSED RATHER THAN DEFAULTED.
     *
     * The charge treats anything but `sandbox` as live, which is right for a CHARGE — a misconfigured
     * store fails loudly at its own checkout. For a REFUND the same default would send a live refund
     * for a sandbox capture, so this rail refuses instead.
     */
    public function test_the_mode_decides_the_host_and_an_unset_mode_refuses(): void
    {
        [$store] = $this->orderWithACapture();

        $this->refund(10000);
        $this->assertSame(IyzipayRefundDriver::SANDBOX_BASE_URL,
            $this->provider->credentialsUsed['base_url'] ?? null);

        $this->changeSetting($store, 'iyzipay_mode', 'live');
        $this->provider->credentialsUsed = null;

        $this->refund(10000);
        $this->assertSame(IyzipayRefundDriver::LIVE_BASE_URL,
            $this->provider->credentialsUsed['base_url'] ?? null,
            'any value but `sandbox` is the live host, exactly as the charge path decides it.');

        $this->changeSetting($store, 'iyzipay_mode', '');
        $this->provider->credentialsUsed = null;

        $outcome = $this->refund(10000);

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertNull($this->provider->credentialsUsed,
            'an unset mode is refused before any call, because a defaulted environment would send a '
            . 'live refund for a capture the sandbox server took — the failure AuthorizeNet carries '
            . 'its environment credential to prevent.');
    }

    /** PREMISE: the two hosts and the mode value are the charge path's own. */
    public function test_premise_the_hosts_match_the_charge_path(): void
    {
        $initiation = $this->sourceWithoutComments(base_path('app/Services/PaymentService.php'));

        $this->assertStringContainsString(
            "(\$iyzipay_mode == '" . IyzipayRefundDriver::SANDBOX_MODE . "') ? '"
            . IyzipayRefundDriver::SANDBOX_BASE_URL . "' : '" . IyzipayRefundDriver::LIVE_BASE_URL . "'",
            $initiation,
            'the refund must go to the host the charge used. This asserts the driver\'s constants '
            . 'against the charge\'s own ternary, because a drift between the two sites is invisible '
            . 'at either one alone and the symptom is a refund accepted by a server holding no such '
            . 'payment.'
        );
    }

    /** Any one missing credential refuses, and nobody is asked. */
    public function test_an_incomplete_credential_is_unavailable(): void
    {
        foreach (['iyzipay_private_key', 'iyzipay_secret_key', 'iyzipay_mode'] as $missing) {
            $this->provider = new FakeIyzipayRefundApi();
            $this->app->instance(IyzipayRefundApi::class, $this->provider);

            [$store] = $this->orderWithACapture();
            $this->removeSetting($store, $missing);

            $outcome = $this->refund(10000);

            $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state,
                $missing . ' is missing: ' . $outcome->reason);
            $this->assertNull($this->provider->credentialsUsed,
                'and the provider is not asked with two of the three — ' . $missing . ' missing.');
        }
    }

    /** An unrecorded capture is `UNAVAILABLE` and asks nobody. */
    public function test_an_unrecorded_capture_is_unavailable_and_asks_nobody(): void
    {
        $this->makeTenant();

        $outcome = $this->refund(10000, 'TRY', 'ss-key', 'cf-token-never-recorded');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state, $outcome->reason);
        $this->assertNull($this->provider->captureAskedFor,
            'with no row naming the store, there is no account to ask — and guessing one is a '
            . 'cross-tenant refund.');
    }

    /** An empty reference, amount or currency is `UNAVAILABLE` before anything is asked. */
    public function test_an_empty_reference_or_amount_or_currency_is_unavailable(): void
    {
        $this->orderWithACapture();

        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(10000, 'TRY', 'k', '')->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(0)->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(-1)->state);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $this->refund(10000, '')->state);

        $this->assertNull($this->provider->captureAskedFor,
            'none of those reaches the provider.');
    }

    /** The amount is written in major units for the currency, both directions. */
    public function test_the_amount_is_written_in_major_units_for_the_currency(): void
    {
        $this->orderWithACapture();

        $this->refund(10750);
        $this->assertSame('107.50', $this->provider->refundCalls[0]['amount']);
        $this->assertSame('TRY', $this->provider->refundCalls[0]['currency']);

        $this->provider->refundCalls = [];
        $this->provider->capture = $this->captureAnswer(['currency' => 'JPY', 'amount' => '540.00']);
        $this->refund(107, 'JPY');

        $this->assertSame('107', $this->provider->refundCalls[0]['amount'],
            'JPY has no minor unit, so 107 minor units is 107 yen and not 1.07 — the exact inverse '
            . 'of GatewayRefundExecutor::minorUnitsFor(), or a correct refund becomes a recorded '
            . 'disagreement.');
    }

    /** The driver reports partial refunds as supported, because iyzico takes the figure. */
    public function test_the_driver_reports_partial_refunds_as_supported(): void
    {
        $this->assertTrue(app(IyzipayRefundDriver::class)->supportsPartialRefund(),
            'CreateRefundRequest::setPrice() takes the amount, so a partial refund is the '
            . 'provider\'s own capability and the door must not refuse one.');
        $this->assertSame('iyzipay', app(IyzipayRefundDriver::class)->paymentType());
    }

    /*
    |--------------------------------------------------------------------------
    | §C — the executor: one conversion, and a label per gateway
    |--------------------------------------------------------------------------
    */

    public function test_an_iyzipay_refund_is_recorded_under_its_own_gateway_label(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame('iyzipay-refund', $executor->refundGatewayLabelFor('iyzipay'));
        $this->assertSame('iyzipay-refund', $executor->refundGatewayLabelFor('IyziPay'),
            'a mixed-case spelling must normalise, or one order\'s two rows split across two labels.');
    }

    /** ONE conversion, and it is the ISO one — in both directions. */
    public function test_the_executor_converts_an_iyzipay_amount_by_the_currency(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame(1070, $executor->minorUnitsFor('iyzipay', 10.70, 'TRY'));
        $this->assertSame(1000, $executor->minorUnitsFor('iyzipay', 1000.0, 'JPY'),
            'JPY has no minor unit, so 1000 yen is 1000 minor units and not 100000.');
        $this->assertSame(100000, $executor->minorUnitsFor('paypal', 1000.0, 'JPY'),
            'and the inherited premise is unchanged for a gateway with no rail.');

        $this->assertSame(10.70, $executor->majorUnitsFor('iyzipay', 1070, 'TRY'));
        $this->assertSame(1000.0, $executor->majorUnitsFor('iyzipay', 1000, 'JPY'),
            'the inverse must hold for the zero-decimal case too, or the over-refund guard reads a '
            . 'figure a hundred times out.');
    }

    /*
    |--------------------------------------------------------------------------
    | §D — the live refund door
    |--------------------------------------------------------------------------
    */

    /** The door leaves an accepted iyzico refund approved and unsettled — every refund on this rail. */
    public function test_the_door_does_not_mark_an_accepted_iyzipay_refund_settled(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnAnIyzipayOrder();

        $body = $this->settle($merchant, $order, $refundId, '100.00');

        $this->assertSame(OrderRefundController::STATE_ACCEPT, (string) ($body['status'] ?? ''),
            'the door answered: ' . json_encode($body));
        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'iyzico accepted it and this platform cannot see it complete. Recording REFUNDED here is '
            . 'exactly what `I6` forbids.'
        );
        $this->assertNotEmpty($this->provider->refundCalls,
            'PREMISE: the provider really was asked — otherwise this would pass against a rail that '
            . 'does nothing.');
    }

    /** THE PROVIDER IS ASKED FOR THE CAPPED FIGURE, never the posted one. */
    public function test_the_provider_is_asked_for_the_capped_figure_and_not_the_posted_one(): void
    {
        [$merchant, , $order, $refundId] = $this->acceptedRefundOnAnIyzipayOrder();

        $this->settle($merchant, $order, $refundId, '999.00');

        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('100.00', $this->provider->refundCalls[0]['amount'],
            'the entitlement limit is the returned goods (100.00); a posted 999.00 must not reach '
            . 'the provider.');
    }

    /** THE IN-FLIGHT PAYOUT IS RECORDED, so a second press at a different figure is held back. */
    public function test_an_accepted_refund_records_the_money_in_flight(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAnIyzipayOrder();

        $this->settle($merchant, $order, $refundId, '100.00');

        $row = DB::table(GatewayReference::TABLE)
            ->where('store_id', $store->id)
            ->where('order_id', $order->id)
            ->where('gateway', 'iyzipay-refund')
            ->first();

        $this->assertNotNull($row,
            'a PENDING refund records an in-flight row under the refund label, which is the '
            . 'P04-P6-04 guard: with no settlement to count, this is the only thing the entitlement '
            . 'cap can subtract so a second press does not over-pay. On this rail it matters more '
            . 'than on most, iyzico reporting no refunded total of its own.');
        $this->assertSame(GatewayReference::UNKNOWN, (string) $row->capture_state,
            'the money is in flight, not confirmed — the row does not claim it arrived.');
        $this->assertSame('10000', (string) $row->amount,
            'the asked figure is recorded in minor units (100.00 TRY, held in kuruş).');
    }

    /*
    |--------------------------------------------------------------------------
    | §E — the SDK lives in one class, and the absences this rail rests on
    |--------------------------------------------------------------------------
    */

    /**
     * NO CLASS IN THIS RAIL BUT THE API IMPLEMENTATION KNOWS IYZICO'S SDK.
     *
     * Comment-stripped, because CLAUDE.md §3 records eight occasions on which a census was satisfied
     * — or broken — by prose about the thing it measures, and this rail's own docblocks name the
     * SDK's classes while explaining that they must not appear in code there.
     */
    public function test_only_the_api_implementation_knows_about_the_iyzipay_sdk(): void
    {
        $rail = [
            'IyzipayCaptureHandoff.php', 'IyzipayRefundApi.php', 'IyzipayRefundDriver.php',
            'CaptureHandoff.php', 'CaptureHandoffRegistry.php', 'RefundDriverRegistry.php',
            'GatewayRefundExecutor.php', 'RefundOutcome.php', 'RefundDriver.php',
        ];

        foreach ($rail as $file) {
            $source = $this->sourceWithoutComments(
                base_path('app/Services/Payments/Refunds/' . $file)
            );

            $this->assertStringNotContainsString('Iyzipay\\', $source,
                $file . ' names iyzico\'s SDK namespace. This container has outbound egress and '
                . 'sandbox-api.iyzipay.com is not in no_proxy, so a provider call written here would '
                . 'leave the container from a test run — and on this rail the call is a refund.');
        }

        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/IyzipaySdkRefundApi.php')
        );

        foreach (['Iyzipay\\Model\\CheckoutForm', 'Iyzipay\\Model\\Refund', 'Iyzipay\\Options'] as $sdk) {
            $this->assertStringContainsString($sdk, $implementation,
                'and the one class that IS allowed to must really hold the conversation, or this '
                . 'census would pass against a rail that talks to nobody.');
        }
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
            base_path('app/Services/Payments/Refunds/IyzipayRefundDriver.php')
        );

        $this->assertStringNotContainsString('RefundOutcome::settled', $driver,
            'the installed iyzico library carries no refund-status field, so no settlement evidence '
            . 'exists for this rail to cite. If this line has been added, the evidence must have '
            . 'arrived — say where, in the driver\'s own note.');

        /* THE NEGATIVE CONTROL: a rail that CAN settle really does say so, or this assertion would
           pass against a codebase where nothing ever settles. */
        $stripe = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/StripeRefundDriver.php')
        );

        $this->assertStringContainsString('RefundOutcome::settled', $stripe,
            'premise broken: if no driver constructs a settled outcome, the assertion above is '
            . 'measuring nothing.');
    }

    /**
     * PREMISE, AND IT IS AN ABSENCE: the installed library reports no refunded total and no
     * refund status, which is what the ceiling and the never-settled rule rest on.
     *
     * Measured over the whole library rather than asserted in prose, in both directions — the
     * positive control is the field iyzico DOES report, so a search that matched nothing at all
     * would fail here rather than confirm the absence.
     */
    public function test_premise_the_installed_library_reports_no_refunded_total_and_no_refund_status(): void
    {
        $sdk = base_path('vendor/iyzico/iyzipay-php/src');

        foreach (['refundedAmount', 'refundAmount', 'refundedPrice', 'totalRefund', 'refundStatus'] as $absent) {
            $this->assertSame([], $this->libraryFilesNaming($sdk, $absent),
                $absent . ' is present in the installed iyzico library. This rail\'s ceiling is the '
                . 'capture\'s own paid figure precisely because no refunded total can be read, and '
                . 'its never-settled rule rests on there being no refund status. If one has '
                . 'appeared, both must be re-derived — the ceiling could then subtract it and an '
                . 'accepted refund could become a settlement.');
        }

        $this->assertNotSame([], $this->libraryFilesNaming($sdk, 'paidPrice'),
            'premise broken: if nothing in the library matches a field iyzico certainly reports, '
            . 'the absences above are being measured by a search that finds nothing at all.');
    }

    /** PREMISE: iyzico's refund request really declares no replay key, so rule 2 is the platform's. */
    public function test_premise_the_refund_request_offers_no_idempotency_argument(): void
    {
        $request = $this->sourceWithoutComments(
            base_path('vendor/iyzico/iyzipay-php/src/Iyzipay/Request/CreateRefundRequest.php')
        );

        foreach (['idempotency', 'Idempotency', 'refundKey', 'refund_key'] as $absent) {
            $this->assertStringNotContainsString($absent, $request,
                'CreateRefundRequest has gained ' . $absent . '. The guard against a second payout '
                . 'on this rail is the platform\'s entitlement cap BECAUSE the provider offers no '
                . 'replay key; if it now does, the driver must send it.');
        }

        /* AND THE EXECUTOR'S KEY IS NOT SMUGGLED IN AS A CONVERSATION ID. A value with no documented
           uniqueness semantics at the provider would look like a replay guard in the payload while
           guaranteeing nothing. */
        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/IyzipaySdkRefundApi.php')
        );

        $this->assertStringNotContainsString('setConversationId', $implementation,
            'the idempotency key must not be sent as a conversationId: iyzico documents no '
            . 'uniqueness for it, so it would read as a provider-side replay guard that does not '
            . 'exist. Reconciliation is served by the recorded authCode instead.');
    }

    /** The idempotency key still reaches the port, so a future provider key has somewhere to go. */
    public function test_the_derived_idempotency_key_reaches_the_port(): void
    {
        $this->orderWithACapture();

        $this->refund(10000, 'TRY', 'ss-refund-abc123');

        $this->assertNotEmpty($this->provider->refundCalls);
        $this->assertSame('ss-refund-abc123', $this->provider->refundCalls[0]['idempotency_key'],
            'the key is derived from order_refunds.id, the order id and the minor-unit amount, with '
            . 'nothing from request input — and it ties this provider call to the refund row that '
            . 'caused it in the log.');
    }

    /** The one place a provider call could leak the shopper's or merchant's address: it does not. */
    public function test_no_caller_supplied_address_is_forwarded_to_the_provider(): void
    {
        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/IyzipaySdkRefundApi.php')
        );

        foreach (['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR', 'request()->ip('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $implementation,
                $forbidden . ' is caller-supplied or personal. CreateRefundRequest declares an `ip`, '
                . 'and the true value for a server-initiated refund is the address the call is sent '
                . 'FROM — forwarding an attacker-chosen header, or a merchant\'s own address, to a '
                . 'payment provider is the shape this repository keeps re-finding.');
        }

        $this->assertStringContainsString('SERVER_ADDR', $implementation,
            'and the true value IS sent when one exists, validated as an IP — otherwise the field is '
            . 'omitted rather than invented.');
        $this->assertStringContainsString('FILTER_VALIDATE_IP', $implementation);
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return list<string> files of the installed library whose source names `$needle` */
    private function libraryFilesNaming(string $root, string $needle): array
    {
        $found = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), $needle)) {
                $found[] = $file->getFilename();
            }
        }

        sort($found);

        return $found;
    }

    /**
     * One shape of iyzico's checkout answer, with the parts a case cares about overridden.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function captureAnswer(array $overrides = []): array
    {
        return array_merge([
            'found' => true,
            'status' => 'success',
            'payment_status' => 'SUCCESS',
            'error_code' => null,
            'transaction_id' => 'PT-55001',
            'transaction_count' => 1,
            'amount' => '540.00',
            'currency' => 'TRY',
        ], $overrides);
    }

    /** @return array{0: Store, 1: Order} */
    private function orderWithACapture(): array
    {
        [, $store] = $this->makeTenant();
        $order = $this->iyzipayOrder($store);

        /* THE VALUES CARRY THE STORE ID, so the credential case can prove WHICH store's keys were
           used rather than merely that some were. */
        $this->settingFor($store, 'iyzipay_private_key', 'sandbox-API-KEY-OF-' . $store->id);
        $this->settingFor($store, 'iyzipay_secret_key', 'sandbox-SECRET-OF-' . $store->id);
        $this->settingFor($store, 'iyzipay_mode', 'sandbox');

        GatewayReference::recordBoundCapture(
            $store->id, 'iyzipay', self::TOKEN, $order->id, '540.00', GatewayReference::UNKNOWN
        );

        return [$store, $order];
    }

    private function iyzipayOrder(Store $store, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            /* THE LOWER-CASE SPELLING, which is what the dispatcher's own case label stores. */
            'payment_type' => 'iyzipay',
            'payment_status' => 'Paid',
            'currency_code' => 'TRY',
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

    /**
     * CHANGE A SETTING AND FLUSH THE MODEL CACHE, which is not optional here.
     *
     * `Setting` is `Cachable` and `Utility::GetValueByName()` reads it through `Setting::query()`,
     * so a raw `DB::table('settings')->update()` leaves every later Eloquent read serving the
     * pre-write row — and under `CACHE_STORE=array` it lives for the rest of the test. CLAUDE.md
     * records three measured false readings of exactly this shape. The write is kept raw (it must
     * be able to set an EMPTY value, which `forceCreate` on a unique pair cannot) and the cache is
     * flushed explicitly, which is the documented escape hatch.
     */
    private function changeSetting(Store $store, string $name, string $value): void
    {
        DB::table('settings')->where('store_id', $store->id)
            ->where('name', $name)->update(['value' => $value]);

        (new Setting())->flushCache();
    }

    /** Same hazard, same remedy — see {@see changeSetting()}. */
    private function removeSetting(Store $store, string $name): void
    {
        DB::table('settings')->where('store_id', $store->id)
            ->where('name', $name)->delete();

        (new Setting())->flushCache();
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
        string $currency = 'TRY',
        string $key = 'ss-refund-abcdef0123456789abcdef0123456789',
        string $reference = self::TOKEN
    ): RefundOutcome {
        return app(IyzipayRefundDriver::class)->refund($reference, $minorUnits, $currency, $key);
    }

    /** @return array{0: \App\Models\User, 1: Store, 2: Order, 3: int} */
    private function acceptedRefundOnAnIyzipayOrder(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->iyzipayOrder($store);
        $this->settingFor($store, 'iyzipay_private_key', 'sandbox-API-KEY-OF-' . $store->id);
        $this->settingFor($store, 'iyzipay_secret_key', 'sandbox-SECRET-OF-' . $store->id);
        $this->settingFor($store, 'iyzipay_mode', 'sandbox');

        GatewayReference::recordBoundCapture(
            $store->id, 'iyzipay', self::TOKEN, $order->id, '540.00', GatewayReference::UNKNOWN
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
 * THE PROVIDER, AS A RECORDING FAKE. It answers the two documented shapes {@see IyzipayRefundApi}
 * declares and nothing else, so every branch of the driver is exercised with no socket opened.
 */
class FakeIyzipayRefundApi implements IyzipayRefundApi
{
    /** @var array<string, mixed> */
    public array $capture = [
        'found' => true,
        'status' => 'success',
        'payment_status' => 'SUCCESS',
        'error_code' => null,
        'transaction_id' => 'PT-55001',
        'transaction_count' => 1,
        'amount' => '540.00',
        'currency' => 'TRY',
    ];

    /** @var array{accepted: bool, refused: bool, error_code: ?string, reference: ?string} */
    public array $refund = [
        'accepted' => true, 'refused' => false, 'error_code' => null, 'reference' => 'AUTH-77421',
    ];

    public ?\Throwable $throwOnCapture = null;
    public ?\Throwable $throwOnRefund = null;

    /** @var array{api_key: string, secret_key: string, base_url: string}|null */
    public ?array $credentialsUsed = null;

    public ?string $captureAskedFor = null;

    /** @var list<array{payment_transaction_id: string, amount: string, currency: string, idempotency_key: string}> */
    public array $refundCalls = [];

    public function capture(array $credentials, string $checkoutToken): array
    {
        $this->credentialsUsed = $credentials;
        $this->captureAskedFor = $checkoutToken;

        if ($this->throwOnCapture !== null) {
            throw $this->throwOnCapture;
        }

        return $this->capture;
    }

    public function refund(
        array $credentials,
        string $paymentTransactionId,
        string $amount,
        string $currencyCode,
        string $idempotencyKey
    ): array {
        $this->credentialsUsed = $credentials;
        $this->refundCalls[] = [
            'payment_transaction_id' => $paymentTransactionId,
            'amount' => $amount,
            'currency' => $currencyCode,
            'idempotency_key' => $idempotencyKey,
        ];

        if ($this->throwOnRefund !== null) {
            throw $this->throwOnRefund;
        }

        return $this->refund;
    }
}
