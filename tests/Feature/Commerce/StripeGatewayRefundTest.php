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
use App\Services\Payments\Refunds\StripeCaptureHandoff;
use App\Services\Payments\Refunds\StripeRefundApi;
use App\Services\Payments\Refunds\StripeRefundDriver;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P6-05` — A REAL GATEWAY REFUND, AND NOT ONE BYTE LEAVES THIS CONTAINER.
 * =================================================================================================
 *
 * OWNER RULING `I6`, 2026-12-02, verbatim: *"Gateway refunds remain part of the product completion
 * objective. **Do NOT record blanket owner-approved deferral.** Implement supported refund rails
 * through the existing financial architecture. Respect provider capabilities, original captured
 * payments, currency, partial refunds, idempotency, authorization and confirmed provider
 * settlement. **Never label an approved request as refunded before genuine settlement evidence
 * exists.** Missing credentials or provider capabilities are genuine dependencies, not
 * authorization to fabricate functionality."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS FILE DRIVES A FAKE PROVIDER, AND WHY THAT IS A SAFETY CONTROL RATHER THAN A SHORTCUT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md records it as a property of THIS MACHINE: *"`https_proxy`/`HTTPS_PROXY` are set to a
 * local agent proxy and `api.paystack.co` is not in `no_proxy`, so a PHP `curl_exec()` from a test
 * reaches the internet"* — and a lane that believed a document saying otherwise *"really sent a
 * probe and a fake credential"* to a live payment provider. A refund test is the worst possible
 * place to learn that twice: the call under test MOVES MONEY.
 *
 * So the provider conversation is an interface (`StripeRefundApi`), the only class that touches the
 * network is the thin `StripeSdkRefundApi`, and every case here binds {@see FakeStripeRefundApi}.
 * §E asserts that separation from the source itself, so a later change that reaches for
 * `\Stripe\StripeClient` inside the driver fails a test rather than a credit card.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IS ACTUALLY NEW, BECAUSE THE RAIL WAS NINE-TENTHS BUILT
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriver`, `RefundDriverRegistry`, `RefundOutcome` and
 * `RefundIntegrityService::settlementStatusFor()` already existed, and the registry carried the
 * measurement of why it was EMPTY: *"A ∩ B = ∅ ... not one of the ten gateways whose refund
 * contract is in this repository records the provider's own capture identifier"*. The missing piece
 * was never the SDK. It was that `PaymentService::processStripe()` held Stripe's own `cs_...` at
 * initiation, used it for the redirect and dropped it.
 *
 * Three new classes and two call sites close that: {@see StripeCaptureHandoff} carries the
 * identifier to the order (§A), {@see StripeRefundDriver} resolves it to a payment intent through
 * Stripe's own API and refunds against it (§B), {@see GatewayRefundExecutor} is the one place that
 * asks (§C), and the live refund door passes the answer to the gate that was already wired to
 * nothing (§D).
 *
 * THE CAP IS NOT RE-IMPLEMENTED AND §D PROVES IT. `RefundIntegrityService::refundEntitlementLimit()`
 * and `settlementAmount()` decide the figure exactly as they did; the provider is asked for THEIR
 * output. The case that matters is the one where a merchant posts more than the entitlement: the
 * smaller figure is what reaches Stripe, which is `I6`'s *"Never refund more than the eligible
 * amount actually paid"* holding at the provider and not only in this platform's columns.
 */
class StripeGatewayRefundTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private FakeStripeRefundApi $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakeStripeRefundApi();
        $this->app->instance(StripeRefundApi::class, $this->provider);
    }

    /*
    |--------------------------------------------------------------------------
    | §A — the handoff: how Stripe's identifier reaches the order
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE FOR EVERYTHING ELSE: which gateways have a rail at all.
     *
     * Asserted as the whole SET rather than as a count, because which gateway has the rail decides
     * whose refunds can be made at all.
     *
     * [2026-12-06] RENAMED TWICE IN ONE DAY, AND THE SECOND RENAME IS WHY THE NAME NO LONGER
     * CARRIES A COUNT.
     *
     * It began as `test_premise_stripe_is_the_one_gateway_with_a_refund_rail` asserting
     * `['stripe']`; Braintree's rail turned it red and it became
     * `test_premise_two_gateways_have_a_refund_rail_and_the_rest_do_not`; Mollie's rail turned it
     * red again hours later. Each time the body's set assertion was the thing that failed and each
     * time the NAME had to move with it, because a name saying "the one gateway" over a two-element
     * assertion is the hazard this project keeps finding: a reader greps for the claim, finds the
     * name, and stops. The live name states the invariant instead, so the fourth rail reddens the
     * body (as it should) and leaves the name true.
     *
     * The cautionary case is `RefundIntegrityTest`'s, which was called
     * test_exactly_one_gateway_has_a_refund_driver — written apart from its class, because the name
     * is gone and `CitedTestMethodsExistTest` rightly refuses a citation of a dead one — and went
     * on PASSING under a now-false name, every assertion in its body still being true. Its live
     * name is `RefundIntegrityTest::test_the_registry_holds_exactly_the_rails_this_platform_has_built`
     * and the SET is asserted in its body.
     */
    public function test_premise_the_registry_holds_every_rail_and_the_rest_have_none(): void
    {
        $this->assertSame(['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'], app(RefundDriverRegistry::class)->paymentTypes());

        $this->assertInstanceOf(
            StripeRefundDriver::class,
            app(RefundDriverRegistry::class)->for('stripe'),
            'and the registry really resolves it: the key/name agreement guard treats a '
            . 'misregistered driver as none, so this is not implied by the key being present'
        );
    }

    /** The identifier kept at initiation is readable against the order after the return. */
    public function test_the_identifier_kept_at_checkout_is_bound_to_the_order(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->stripeOrder($store);

        $handoff = app(StripeCaptureHandoff::class);

        $this->assertTrue($handoff->remember('cs_test_alpha', $store->id, 'nonce-alpha'));
        $this->assertTrue($handoff->bindToOrder($order, 'nonce-alpha'));

        $this->assertSame('cs_test_alpha', $handoff->referenceFor($order),
            'the reference a refund will name is the one Stripe minted, read back from '
            . 'order_gateway_references rather than from the session that carried it');

        $row = DB::table(GatewayReference::TABLE)
            ->where('store_id', $store->id)->where('gateway', 'stripe')->first();

        $this->assertSame((int) $order->id, (int) $row->order_id,
            'bound in the one insert, so it can never sit unbound in the merchant\'s '
            . '"a capture produced no order" queue');
        $this->assertSame(GatewayReference::UNKNOWN, (string) $row->capture_state,
            'and the capture state is UNKNOWN, because nothing has asked Stripe whether the money '
            . 'arrived -- there is no stripe capture verifier in this platform. Writing "confirmed" '
            . 'here would be the fabrication I6 forbids.');
    }

    /**
     * THE ABANDONED-CHECKOUT TRAP, WHICH IS THE WHOLE REASON THE NONCE IS CHECKED.
     *
     * A shopper starts a Stripe checkout, changes their mind, and completes a different one in the
     * same browser session. Without this check the FIRST checkout's `cs_` would be bound to the
     * SECOND order, and a later refund would take money back from a payment that is not this
     * order's.
     */
    public function test_a_reference_minted_for_another_checkout_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->stripeOrder($store);

        $handoff = app(StripeCaptureHandoff::class);
        $handoff->remember('cs_test_abandoned', $store->id, 'nonce-one');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-two'),
            'a different checkout\'s reference must not be bound to this order');

        $this->assertNull($handoff->referenceFor($order));
        $this->assertSame(0, DB::table(GatewayReference::TABLE)->count(),
            'and nothing at all is recorded: a refusal writes no row');
    }

    /**
     * THE SAME TRAP, WORSE: the second order is paid by cash on delivery.
     *
     * A `cod` order carrying a Stripe capture reference would offer a gateway refund for money the
     * merchant is holding in a bag.
     */
    public function test_an_order_paid_another_way_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $cashOrder = $this->stripeOrder($store, ['payment_type' => 'cod']);

        $handoff = app(StripeCaptureHandoff::class);
        $handoff->remember('cs_test_cash', $store->id, 'nonce-same');

        $this->assertFalse($handoff->bindToOrder($cashOrder, 'nonce-same'));
        $this->assertNull($handoff->referenceFor($cashOrder));
    }

    /** A reference minted for one store is never bound to another store's order. */
    public function test_a_reference_minted_for_another_store_is_refused(): void
    {
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();
        $order = $this->stripeOrder($theirs);

        $handoff = app(StripeCaptureHandoff::class);
        $handoff->remember('cs_test_crosstenant', $mine->id, 'nonce-x');

        $this->assertFalse($handoff->bindToOrder($order, 'nonce-x'),
            'the credential a refund is made with is the capture\'s own store\'s, so a reference '
            . 'crossing stores would refund from the wrong merchant\'s Stripe account');
        $this->assertSame(0, DB::table(GatewayReference::TABLE)->count());
    }

    /**
     * SINGLE USE, WHATEVER THE VERDICT — the abandoned-checkout trap with the sequence reversed.
     *
     * A record left in the session would be bound to the NEXT order written in it.
     */
    public function test_the_remembered_reference_is_used_once(): void
    {
        [, $store] = $this->makeTenant();
        $first = $this->stripeOrder($store);
        $second = $this->stripeOrder($store);

        $handoff = app(StripeCaptureHandoff::class);
        $handoff->remember('cs_test_once', $store->id, 'nonce-once');

        $this->assertTrue($handoff->bindToOrder($first, 'nonce-once'));
        $this->assertFalse($handoff->bindToOrder($second, 'nonce-once'),
            'the record describes ONE checkout\'s return and is forgotten when that return has '
            . 'been judged');

        $this->assertNull($handoff->referenceFor($second));
    }

    /*
    |--------------------------------------------------------------------------
    | §B — the driver, against a fake provider
    |--------------------------------------------------------------------------
    */

    /** THE HAPPY PATH, and what the provider was actually asked for. */
    public function test_a_confirmed_refund_is_a_settlement_naming_the_provider_reference(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        /*
         * THE PROVIDER'S FIGURE IS DELIBERATELY NOT THE ASKED ONE (9500 against 10000), AND A
         * FIRST VERSION OF THIS CASE HAD THEM EQUAL AND MEASURED NOTHING. Mutating the driver to
         * echo `$amountInMinorUnits` back instead of reading Stripe's `amount` left all 31 cases
         * green -- the "passes for the wrong reason" shape, on the one field
         * `settlementStatusFor()`'s condition 2 compares. A provider settling something other than
         * what it was asked for is exactly what that condition exists to catch, so the fake must
         * be able to do it.
         *
         * THE DOOR CASES IN §D KEEP THE FIGURES EQUAL on purpose: there the gate IS in the path and
         * a disagreement would (correctly) refuse the settlement, which is a different assertion
         * and has its own case in `GatewayRefundRailTest`.
         */
        $this->provider->refund = ['id' => 're_test_1', 'status' => 'succeeded', 'amount' => 9500, 'currency' => 'usd'];

        $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'idem-key-1');

        $this->assertSame(RefundOutcome::SETTLED, $outcome->state);
        $this->assertSame('re_test_1', $outcome->providerReference);
        $this->assertSame(9500, $outcome->settledMinorUnits,
            'the PROVIDER\'s figure, not the asked one: settlementStatusFor() compares the two, and '
            . 'echoing the expectation back would make that comparison vacuous -- measured, by '
            . 'mutating exactly that line');
        $this->assertSame('usd', $outcome->currencyCode);
        $this->assertTrue($outcome->isGenuineSettlement());

        $this->assertSame('cs_test_capture', $this->provider->captureAskedFor);
        $this->assertSame('pi_test_1', $this->provider->refundCalls[0]['payment_intent'],
            'the refund names the PAYMENT INTENT Stripe resolved from the session, not the session '
            . 'id: Stripe\'s refund API takes a payment intent or a charge');
        $this->assertSame(10000, $this->provider->refundCalls[0]['amount']);
        $this->assertSame('idem-key-1', $this->provider->refundCalls[0]['idempotency_key'],
            'RefundDriver rule 2: the key goes to the provider, because a platform-side guard '
            . 'cannot undo a call the provider has already accepted');
        $this->assertSame('sk_test_capture_store', $this->provider->secretUsed,
            'and the credential is the CAPTURE\'s store\'s own key');
    }

    /** Stripe says the checkout was never paid: a definite answer, so a retry is wrong. */
    public function test_a_checkout_that_was_never_paid_is_rejected_without_a_refund_call(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = ['payment_intent' => 'pi_test_1', 'payment_status' => 'unpaid', 'amount_total' => 54000, 'currency' => 'usd'];

        $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state,
            'the provider was reachable and said there is no capture, which is a definite answer '
            . 'and not the "nothing was learned" that UNAVAILABLE means');
        $this->assertSame([], $this->provider->refundCalls,
            'and nothing was asked of the refund API at all');
    }

    /** A session Stripe names no payment for: nothing to act on, so nothing is assumed. */
    public function test_a_capture_with_no_payment_intent_is_unavailable(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = ['payment_intent' => null, 'payment_status' => 'paid', 'amount_total' => 54000, 'currency' => 'usd'];

        $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertSame([], $this->provider->refundCalls);
    }

    /**
     * RULE 3: A CURRENCY DISAGREEMENT IS A REFUSAL, NEVER A CONVERSION.
     *
     * `StoreCurrencyConversionService` genuinely leaves two records of one payment in different
     * denominations — `RefundIntegrityService::amountActuallyPaid()` logs `critical` for exactly
     * that — so a driver that converted would turn a recorded hazard into money in the wrong unit.
     */
    public function test_a_currency_disagreement_is_refused_and_nothing_is_converted(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->paidCapture(54000, 'eur');

        $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertStringContainsString('EUR', $outcome->reason);
        $this->assertStringContainsString('USD', $outcome->reason,
            'the refusal names both denominations, because "a currency disagreement" without them '
            . 'is a refusal nobody can act on');
        $this->assertSame([], $this->provider->refundCalls);
    }

    /** The provider's own ceiling, beneath the merchant's: never more than was captured. */
    public function test_a_refund_larger_than_the_capture_is_refused(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->paidCapture(9000, 'usd');

        $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
        $this->assertSame([], $this->provider->refundCalls,
            'I6: "Never refund more than the eligible amount actually paid" -- and the authority on '
            . 'what was paid is the provider, not this platform\'s columns');
    }

    /** Stripe refused it. A definite answer. */
    public function test_a_failed_refund_is_rejected(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => 're_test_2', 'status' => 'failed', 'amount' => 10000, 'currency' => 'usd'];

        $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::REJECTED, $outcome->state);
    }

    /**
     * ACCEPTED AND NOT CONFIRMED IS NOT SETTLEMENT, and an UNRECOGNISED status is not either.
     *
     * `I6`: *"Never label an approved request as refunded before genuine settlement evidence
     * exists."* A status this driver has never heard of is not evidence of settlement, and it is
     * not a definite refusal — so it is `PENDING`, with the raw status in the reason.
     */
    public function test_an_accepted_or_unrecognised_answer_is_pending_and_not_settled(): void
    {
        $this->orderWithACapture();
        $this->provider->capture = $this->paidCapture(54000, 'usd');

        foreach (['pending', 'requires_action', 'something_new', ''] as $status) {
            $this->provider->refund = ['id' => 're_test_3', 'status' => $status, 'amount' => 10000, 'currency' => 'usd'];

            $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

            $this->assertSame(RefundOutcome::PENDING, $outcome->state,
                var_export($status, true) . ' must not be read as a settlement');
            $this->assertFalse($outcome->isGenuineSettlement(),
                'and the predicate the settlement door reads says so on its own account');
        }
    }

    /**
     * `succeeded` WITH NO IDENTIFIER IS NOT SETTLEMENT EVIDENCE EITHER.
     *
     * `RefundOutcome::settled()` would throw rather than construct, so the honest answer is
     * `PENDING`: Stripe said it worked and named nothing, so the money may well have moved and this
     * platform cannot cite it.
     */
    public function test_a_confirmation_that_names_nothing_is_pending(): void
    {
        $this->orderWithACapture();

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => '', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'usd'];

        $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::PENDING, $outcome->state);
    }

    /** RULE 6: a throw from either half of the conversation is UNAVAILABLE, never a guess. */
    public function test_a_provider_failure_is_unavailable_in_both_halves(): void
    {
        $this->orderWithACapture();

        $this->provider->throwOnCapture = new \RuntimeException('connection reset');

        $first = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $first->state);
        $this->assertSame([], $this->provider->refundCalls);
        $this->assertStringNotContainsString('connection reset', $first->reason,
            'the provider\'s own message is logged and not put in the merchant\'s sentence: it can '
            . 'carry request detail, and it cannot be translated as one key');

        $this->provider->throwOnCapture = null;
        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->throwOnRefund = new \RuntimeException('timeout');

        $second = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $second->state,
            'and after the refund call has been made, "nothing authoritative was learned" is the '
            . 'only honest answer: the money may or may not have moved, which is exactly why this '
            . 'is not REJECTED');
    }

    /**
     * THE CREDENTIAL FOLLOWS THE CAPTURE, WHICH IS WHAT MAKES A WRONG-TENANT REFUND
     * UNEXPRESSIBLE.
     *
     * `RefundDriver::refund()` takes no store. The driver resolves one from the capture's own row,
     * so the account a refund is made from is the account the money went to — not whichever store
     * the signed-in merchant happens to be in.
     */
    public function test_the_credential_is_the_capture_stores_and_not_the_callers(): void
    {
        [$captureStore] = $this->orderWithACapture();
        [, $otherStore] = $this->makeTenant();
        $this->secretFor($otherStore, 'sk_test_someone_else');

        /* The caller's own panel store is the OTHER one, which used to be the obvious place to
           read a credential from. */
        $this->makeMerchant(['current_store' => $otherStore->id]);

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => 're_test_4', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'usd'];

        app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame('sk_test_capture_store', $this->provider->secretUsed);
        $this->assertNotSame($captureStore->id, $otherStore->id, 'PREMISE: two different stores');
    }

    /** A capture this platform never recorded is not one it may take money back from. */
    public function test_an_unrecorded_capture_is_unavailable_and_asks_nobody(): void
    {
        $outcome = app(StripeRefundDriver::class)->refund('cs_not_recorded_here', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertNull($this->provider->captureAskedFor,
            'no store could be resolved, so no credential could be chosen, so nobody was asked');
    }

    /** A missing credential is a dependency, not a licence to guess. */
    public function test_a_store_with_no_stripe_secret_is_unavailable(): void
    {
        [$store, $order] = $this->orderWithACapture();
        Setting::where('store_id', $store->id)->where('name', 'stripe_secret_key')->delete();

        $outcome = app(StripeRefundDriver::class)->refund('cs_test_capture', 10000, 'USD', 'k');

        $this->assertSame(RefundOutcome::UNAVAILABLE, $outcome->state);
        $this->assertNull($this->provider->captureAskedFor);
    }

    /*
    |--------------------------------------------------------------------------
    | §C — the executor
    |--------------------------------------------------------------------------
    */

    /** A gateway with no rail answers `null`, which is the pre-rail behaviour every one keeps. */
    public function test_a_gateway_with_no_rail_produces_no_outcome_and_asks_nobody(): void
    {
        [, $store] = $this->makeTenant();

        foreach (['cod', 'paypal', 'bank_transfer', ''] as $type) {
            $order = $this->stripeOrder($store, ['payment_type' => $type]);

            $answer = app(GatewayRefundExecutor::class)->settle($order, $this->refundRow($order), 100.00, __METHOD__);

            $this->assertNull($answer['outcome'], $type . ': no driver, so no provider answer exists');
            $this->assertFalse($answer['has_driver']);
        }

        $this->assertNull($this->provider->captureAskedFor);
    }

    /** A stripe order with no capture reference: refused above the provider, with no call. */
    public function test_a_stripe_order_with_no_capture_reference_is_unavailable(): void
    {
        [, $store] = $this->makeTenant();
        $order = $this->stripeOrder($store);

        $answer = app(GatewayRefundExecutor::class)->settle($order, $this->refundRow($order), 100.00, __METHOD__);

        $this->assertTrue($answer['has_driver']);
        $this->assertFalse($answer['capture_reference_present']);
        $this->assertSame(RefundOutcome::UNAVAILABLE, $answer['outcome']->state);
        $this->assertNull($this->provider->captureAskedFor,
            'every order paid before the reference was being recorded lands here, and it must land '
            . 'without a provider call');
    }

    /**
     * `GAP-1116` — MINOR UNITS ARE STRIPE'S RULE AND THE OLD `* 100` WAS WRONG FOR THREE OF THEM.
     *
     * The caller's expected figure was `(int) round($amount * 100)`, inert while no driver existed.
     * With a provider answering it is compared against what Stripe settled, so on a JPY order a
     * CORRECT refund would have been recorded as a disagreement and left at `Accept`.
     */
    public function test_the_amount_is_converted_by_the_currency_and_not_by_a_hundred(): void
    {
        $executor = app(GatewayRefundExecutor::class);

        $this->assertSame(10000, $executor->minorUnitsFor('stripe', 100.00, 'USD'),
            'a two-decimal currency is unchanged');
        $this->assertSame(100, $executor->minorUnitsFor('stripe', 100.00, 'JPY'),
            'JPY has no minor unit, so 100.00 is 100 -- not 10000, which would have refunded a '
            . 'hundred times the amount');
        $this->assertSame(100, $executor->minorUnitsFor('stripe', 100.00, 'krw'),
            'and the list is read case-insensitively, as StripeMoney does for the charge');

        $this->assertSame(10000, $executor->minorUnitsFor('paypal', 100.00, 'JPY'),
            'while a gateway with no driver keeps the inherited premise EXACTLY as it was: '
            . 'changing an untested assumption for a rail nobody can call would be a change '
            . 'nothing can verify');
    }

    /**
     * RULE 2: THE IDEMPOTENCY KEY IS THE REFUND, THE ORDER AND THE AMOUNT — and nothing else.
     *
     * The amount is IN the key on purpose, which is the half a reader wants removed: two refunds of
     * different amounts against one row are two instructions and must both reach the provider,
     * while the same instruction twice must be one refund.
     */
    public function test_the_idempotency_key_is_stable_for_one_instruction_and_differs_for_another(): void
    {
        [, $order] = $this->orderWithACapture();
        $refund = $this->refundRow($order);

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => 're_k', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'usd'];

        $executor = app(GatewayRefundExecutor::class);
        $executor->settle($order, $refund, 100.00, __METHOD__);
        $executor->settle($order, $refund, 100.00, __METHOD__);
        $executor->settle($order, $refund, 120.00, __METHOD__);

        $this->assertCount(3, $this->provider->refundCalls, 'PREMISE: three calls were made');

        $keys = array_column($this->provider->refundCalls, 'idempotency_key');

        $this->assertSame($keys[0], $keys[1],
            'the same refund row, order and amount is ONE refund at the provider, whether it '
            . 'arrives from a double click, a replayed POST or a retry after a timeout');
        $this->assertNotSame($keys[0], $keys[2],
            'and a different amount is a different instruction, which must not be answered with '
            . 'the first one\'s result');

        foreach ($keys as $key) {
            /*
             * HASHED, ASSERTED ON THE SHAPE RATHER THAN ON THE ABSENCE OF A DIGIT. A first version
             * of this assertion was `assertStringNotContainsString((string) $refund->id, $key)` and
             * it FAILED on a correct key: the refund's id was `1` and a 64-character hex digest
             * contains the character `1` with probability near one. An assertion that a random
             * string omits a digit is not an assertion about secrecy -- it is a coin toss that
             * reddens a green rail, which is this project's "a test that passes (or fails) for the
             * wrong reason" in its most embarrassing form.
             */
            $this->assertMatchesRegularExpression('/^ss-refund-[0-9a-f]{64}$/', $key,
                'the key goes to the provider in a header, so it is a digest and not '
                . '"refund:7:1204:54000", which would tell Stripe this platform\'s row ids');
            $this->assertStringNotContainsString($refund->id . ':' . $order->id, $key,
                'and specifically not the identity spelled out');
        }
    }

    /** A settled refund's own provider reference becomes durable evidence. */
    public function test_a_settled_refund_records_its_provider_reference_against_the_order(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => 're_test_recorded', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'usd'];

        app(GatewayRefundExecutor::class)->settle($order, $this->refundRow($order), 100.00, __METHOD__);

        $row = DB::table(GatewayReference::TABLE)
            ->where('store_id', $store->id)
            ->where('gateway', GatewayRefundExecutor::REFUND_GATEWAY)
            ->first();

        $this->assertNotNull($row, 'order_refunds has no column for a provider reference, and '
            . 'order_gateway_references is the platform\'s one durable record of what a gateway said');
        $this->assertSame('re_test_recorded', (string) $row->reference);
        $this->assertSame((int) $order->id, (int) $row->order_id);
        $this->assertSame(GatewayReference::CONFIRMED, (string) $row->capture_state,
            'and here "confirmed" is a TRUE statement, unlike on the capture row: Stripe confirmed '
            . 'this refund and named it');
    }

    /**
     * A REFUND THE PROVIDER ACCEPTED AND HAS NOT CONFIRMED IS RECORDED, AND IS NOT RECORDED AS
     * CONFIRMED.
     *
     * [2026-12-06, `P04-P6-04`] THIS CASE SAID *"records no reference"* AND IT IS INVERTED RATHER
     * THAN RESYNCED, because half of its reasoning was right and half of it stopped being true.
     * The old message was: *"a reference without a settlement is not evidence that money went
     * back, and a row saying 'confirmed' for one would be the fabrication I6 forbids."*
     *
     *  - THE SECOND CLAUSE IS STILL EXACTLY RIGHT and is now the thing this case asserts: the
     *    state must be `UNKNOWN`. A row claiming `confirmed` for an unsettled refund is the
     *    fabrication `I6` forbids, and nothing here has made that acceptable.
     *  - THE FIRST CLAUSE WAS TRUE OF TWO SYNCHRONOUS RAILS AND IS FALSE OF AN ASYNCHRONOUS ONE.
     *    A `PENDING` outcome means the provider has CREATED a refund and is paying it out. Money
     *    in flight is not "no evidence" — it is the most important thing this platform can know
     *    about the order, and recording nothing for it cost a MEASURED double payout
     *    (`AsyncRefundDoublePayoutTest`: 160.00 asked for against a 100.00 entitlement, by two
     *    ordinary presses, because the entitlement cap had nothing to subtract).
     *
     * So the row exists and says `unknown`, which is the honest word for a payout in flight, and
     * the cap reads it.
     */
    public function test_an_unconfirmed_refund_is_recorded_and_is_not_recorded_as_confirmed(): void
    {
        [$store, $order] = $this->orderWithACapture();

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => 're_test_pending', 'status' => 'pending', 'amount' => 10000, 'currency' => 'usd'];

        app(GatewayRefundExecutor::class)->settle($order, $this->refundRow($order), 100.00, __METHOD__);

        $row = DB::table(GatewayReference::TABLE)
            ->where('gateway', GatewayRefundExecutor::REFUND_GATEWAY)->first();

        $this->assertNotNull($row,
            'the provider has created a refund and is paying it out; recording nothing left the '
            . 'entitlement cap blind to money already gone.');
        $this->assertSame('re_test_pending', (string) $row->reference);
        $this->assertSame(GatewayReference::UNKNOWN, (string) $row->capture_state,
            'and NOT confirmed. Stripe has not said the money arrived, so this row must not say '
            . 'it either -- that half of the original reasoning is untouched.');
        $this->assertSame('10000', (string) $row->amount,
            'the figure recorded is what the provider was ASKED for, in minor units, because a '
            . 'pending outcome carries no settled figure and what is in flight is what was asked.');
    }

    /*
    |--------------------------------------------------------------------------
    | §D — the live door
    |--------------------------------------------------------------------------
    */

    /**
     * END TO END: a merchant settles a Stripe refund and the money really is asked for.
     *
     * This is the door `GAP-1109` wired to the evidence gate and then handed `null`, with a comment
     * saying *"the day a driver lands, THIS line refuses rather than settles"*. The day is here, and
     * what it settles on is the provider's own confirmation.
     */
    public function test_the_door_settles_a_refund_the_gateway_confirmed(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAStripeOrder();

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => 're_door_1', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'usd'];

        $body = $this->settle($merchant, $order, $refundId, '100');

        /* The door's JSON `status` is the refund STATUS it stored, not a 1/0 flag -- measured from
           its own answer, which is also the shape `refund_details.blade.php`'s handler reads. */
        $this->assertSame(OrderRefundController::STATE_REFUNDED, (string) ($body['status'] ?? ''),
            'the door answered: ' . json_encode($body));
        $this->assertSame(
            OrderRefundController::STATE_REFUNDED,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'a refund the provider confirmed and named IS a settlement, and this is the only way '
            . 'an online refund can reach that label'
        );
        $this->assertSame(10000, $this->provider->refundCalls[0]['amount'] ?? null);
    }

    /**
     * THE ENTITLEMENT CAP REACHES THE PROVIDER, which is the half that only an end-to-end case can
     * show.
     *
     * The merchant posts 9999.00 on an order whose ceiling is the returned goods. `J39` already
     * capped what is STORED; what matters now is that the capped figure is also what Stripe is
     * asked for — otherwise the platform would record 100.00 and refund 9999.00.
     */
    public function test_the_provider_is_asked_for_the_capped_figure_and_not_the_posted_one(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAStripeOrder();

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => 're_door_2', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'usd'];

        $this->settle($merchant, $order, $refundId, '9999');

        $this->assertSame(10000, $this->provider->refundCalls[0]['amount'] ?? null,
            'I6: "Never refund more than the eligible amount actually paid" -- the ceiling is the '
            . 'returned goods (100.00 = 10000 minor units), and that is what the gateway is asked '
            . 'for however much the merchant typed');
    }

    /**
     * AN UNCONFIRMED ANSWER LEAVES THE REFUND APPROVED, AND THE MERCHANT IS TOLD WHICH OF THE THREE
     * THINGS HAPPENED.
     *
     * The flash used to have one arm — *"No gateway refund was issued"* — which is still exactly
     * true for a gateway with no rail and false for all three of these.
     */
    public function test_an_unconfirmed_answer_leaves_the_refund_approved_with_its_own_sentence(): void
    {
        foreach ([
            ['status' => 'pending', 'says' => 'accepted it without confirming'],
            ['status' => 'failed', 'says' => 'refused to return the money'],
        ] as $case) {
            [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAStripeOrder();

            $this->provider->refundCalls = [];
            $this->provider->capture = $this->paidCapture(54000, 'usd');
            $this->provider->refund = ['id' => 're_door_3', 'status' => $case['status'], 'amount' => 10000, 'currency' => 'usd'];

            $body = $this->settle($merchant, $order, $refundId, '100');

            $this->assertSame(
                OrderRefundController::STATE_ACCEPT,
                (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
                $case['status'] . ': approved, not settled -- I6\'s own sentence'
            );
            $this->assertStringContainsString($case['says'], (string) ($body['message'] ?? ''),
                $case['status'] . ': the merchant is told which of the three unconfirmed outcomes '
                . 'this was. "No gateway refund was issued" would be false for all of them.');
        }
    }

    /** An unreachable provider is the one a merchant must not read as "nothing happened". */
    public function test_an_unreachable_provider_says_so_and_settles_nothing(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAStripeOrder();

        $this->provider->throwOnCapture = new \RuntimeException('connection reset by peer');

        $body = $this->settle($merchant, $order, $refundId, '100');

        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status')
        );
        $this->assertStringContainsString('could not be asked', (string) ($body['message'] ?? ''));
    }

    /** The durable record says what the gateway said, for an operator reconstructing a payout. */
    public function test_the_audit_row_records_what_the_gateway_said(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAStripeOrder();

        $this->provider->capture = $this->paidCapture(54000, 'usd');
        $this->provider->refund = ['id' => 're_door_4', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'usd'];

        $this->settle($merchant, $order, $refundId, '100');

        $row = DB::table('audit_logs')->where('action', 'refund.settled')->orderByDesc('id')->first();

        $this->assertNotNull($row, 'PREMISE: the settled audit row exists');
        $this->assertStringContainsString('"gateway_refund_state":"settled"', (string) $row->new_values,
            'five facts can reach this slot and they send a reader to five different places; '
            . '"settled" is the one that says the money went back');
    }

    /** A gateway with no rail keeps the exact sentence and the exact status it always had. */
    public function test_a_gateway_with_no_rail_is_unchanged_at_the_door(): void
    {
        [$merchant, $store, $order, $refundId] = $this->acceptedRefundOnAStripeOrder(['payment_type' => 'paypal']);

        $body = $this->settle($merchant, $order, $refundId, '100');

        $this->assertSame(
            OrderRefundController::STATE_ACCEPT,
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status')
        );
        $this->assertStringContainsString('No gateway refund was issued', (string) ($body['message'] ?? ''),
            'the original sentence, unchanged, for the fifty-six gateways it is still true of');
        $this->assertNull($this->provider->captureAskedFor);
    }

    /*
    |--------------------------------------------------------------------------
    | §E — no egress, asserted from the source
    |--------------------------------------------------------------------------
    */

    /**
     * ONE CLASS IN THE RAIL TOUCHES THE NETWORK, AND IT IS NOT THE ONE WITH THE POLICY IN IT.
     *
     * A later change that reaches for `\Stripe\StripeClient` inside the driver or the executor would
     * make this rail untestable without either real egress — which this container has — or a
     * fabricated provider response, which `I6` forbids in its own words. So the separation is
     * asserted rather than trusted, over comment-stripped source, because a docblock explaining why
     * the SDK is NOT used here names it.
     */
    public function test_only_the_api_implementation_knows_about_the_stripe_sdk(): void
    {
        $policyClasses = [
            'app/Services/Payments/Refunds/StripeRefundDriver.php',
            'app/Services/Payments/Refunds/GatewayRefundExecutor.php',
            'app/Services/Payments/Refunds/StripeCaptureHandoff.php',
        ];

        foreach ($policyClasses as $file) {
            $code = $this->sourceWithoutComments(base_path($file));

            foreach (['StripeClient', 'Stripe\\Checkout', 'Stripe\\Refund', 'setApiKey'] as $sdk) {
                $this->assertStringNotContainsString($sdk, $code,
                    $file . ' must not talk to the Stripe SDK: the policy classes are driven in '
                    . 'tests against a fake, and this container reaches the real internet.');
            }
        }

        $implementation = $this->sourceWithoutComments(
            base_path('app/Services/Payments/Refunds/StripeSdkRefundApi.php')
        );

        $this->assertStringContainsString('StripeClient', $implementation,
            'and the implementation really is the one that holds the client -- without this the '
            . 'assertions above are satisfied by a rail that talks to nobody');
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: Store, 1: Order} a store with a secret, and an order with a capture. */
    private function orderWithACapture(): array
    {
        [, $store] = $this->makeTenant();
        $order = $this->stripeOrder($store);

        $this->secretFor($store, 'sk_test_capture_store');

        GatewayReference::recordBoundCapture(
            $store->id, 'stripe', 'cs_test_capture', $order->id, '540.00', GatewayReference::UNKNOWN
        );

        return [$store, $order];
    }

    private function stripeOrder(Store $store, array $overrides = []): Order
    {
        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'payment_type' => 'stripe',
            'payment_status' => 'Paid',
            'currency_code' => 'USD',
            'delivered_status' => 1,
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200,
                 'refunded_qty' => 1, 'refunded_value' => 100],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ], $overrides));
    }

    private function secretFor(Store $store, string $secret): void
    {
        Setting::forceCreate([
            'name' => 'stripe_secret_key',
            'value' => $secret,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** An `Accept`ed refund row for an order, written directly: the approval path is not the subject. */
    private function refundRow(Order $order): object
    {
        $id = DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'store_id' => $order->store_id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'product_refund_id' => json_encode([501]),
            'product_refund_price' => 100,
            'refund_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('order_refunds')->where('id', $id)->first();
    }

    /** @return array{0: \App\Models\User, 1: Store, 2: Order, 3: int} */
    private function acceptedRefundOnAStripeOrder(array $orderOverrides = []): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->stripeOrder($store, $orderOverrides);

        $this->secretFor($store, 'sk_test_capture_store');

        GatewayReference::recordBoundCapture(
            $store->id, 'stripe', 'cs_door_' . $this->uniqueFixtureRef(), $order->id, '540.00',
            GatewayReference::UNKNOWN
        );

        $refund = $this->refundRow($order);

        /* PREMISE: the ceiling really is the returned goods, so the capped figure below is 100.00
           and not the order total. Without this the cap case could pass for the wrong reason. */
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

    /** @return array{payment_intent: string, payment_status: string, amount_total: int, currency: string} */
    private function paidCapture(int $amountTotal, string $currency): array
    {
        return [
            'payment_intent' => 'pi_test_1',
            'payment_status' => 'paid',
            'amount_total' => $amountTotal,
            'currency' => $currency,
        ];
    }
}

/**
 * THE PROVIDER, AS A RECORDING FAKE. It answers the two documented shapes `StripeRefundApi`
 * declares and nothing else, so the driver's logic is exercised in full with no socket opened.
 */
class FakeStripeRefundApi implements StripeRefundApi
{
    /** @var array{payment_intent: ?string, payment_status: ?string, amount_total: ?int, currency: ?string} */
    public array $capture = [
        'payment_intent' => 'pi_test_1', 'payment_status' => 'paid',
        'amount_total' => 54000, 'currency' => 'usd',
    ];

    /** @var array{id: ?string, status: ?string, amount: ?int, currency: ?string} */
    public array $refund = ['id' => 're_test_default', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'usd'];

    public ?\Throwable $throwOnCapture = null;
    public ?\Throwable $throwOnRefund = null;

    public ?string $captureAskedFor = null;
    public ?string $secretUsed = null;

    /** @var list<array<string, mixed>> */
    public array $refundCalls = [];

    public function capture(string $secretKey, string $checkoutSessionId): array
    {
        $this->secretUsed = $secretKey;
        $this->captureAskedFor = $checkoutSessionId;

        if ($this->throwOnCapture !== null) {
            throw $this->throwOnCapture;
        }

        return $this->capture;
    }

    public function refund(
        string $secretKey,
        string $paymentIntentId,
        int $amountInMinorUnits,
        string $idempotencyKey
    ): array {
        $this->secretUsed = $secretKey;

        $this->refundCalls[] = [
            'payment_intent' => $paymentIntentId,
            'amount' => $amountInMinorUnits,
            'idempotency_key' => $idempotencyKey,
        ];

        if ($this->throwOnRefund !== null) {
            throw $this->throwOnRefund;
        }

        return $this->refund;
    }
}
