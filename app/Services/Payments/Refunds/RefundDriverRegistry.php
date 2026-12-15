<?php

namespace App\Services\Payments\Refunds;

/**
 * WHICH PAYMENT TYPES HAVE A REFUND RAIL — one list, and it is EMPTY, with the measurement that
 * made it empty rather than a shrug.
 * =================================================================================================
 *
 * The owner's `I6` ruling refused a blanket deferral and asked for *"supported refund rails ...
 * Respect provider capabilities ... Missing credentials or provider capabilities are genuine
 * dependencies, not authorization to fabricate functionality."* So this file answers the two
 * questions a rail actually needs answered, for every gateway in the platform, and a gateway is
 * either implemented or **explicitly unsupported with the provider reason**. Nothing is half.
 *
 * A payment type joins `DRIVERS` only when a {@see RefundDriver} meets that interface's whole
 * contract WITH EVIDENCE — the same rule, in the same words, that
 * `App\Services\Payments\Reconciliation\CaptureVerifierRegistry` states for the other direction of
 * the same money.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TWO AXES, AND THE MEASUREMENT THAT **USED TO** MAKE THEIR INTERSECTION EMPTY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **READ THIS FIRST: THE INTERSECTION IS NO LONGER EMPTY, AND STRIPE IS IN IT** (`P04-P6-05`,
 * 2026-12-06). The measurement below is kept VERBATIM because it is the reasoning that decided
 * which gateway could have a rail at all, and because it is still true of the other fifty-six
 * arms of `PaymentService::process()`. What changed is one half of axis B, and it changed by
 * KEEPING A VALUE THE PLATFORM WAS ALREADY GIVEN rather than by asking a provider anything new:
 * `processStripe()` calls `\Stripe\Checkout\Session::create()` and had `cs_...` -- Stripe's own
 * identifier -- in hand at initiation, used it for the redirect, and dropped it.
 * `App\Services\Payments\Refunds\StripeCaptureHandoff` now carries it to the order the return
 * writes, `StripeRefundDriver` resolves it to a payment intent through Stripe's own API and
 * refunds against that, and `GatewayRefundExecutor` is the one place that asks. So the sentence
 * *"A driver for Stripe could be written today and would have nothing to pass as `payment_intent`
 * or `charge`"* is the thing this change made false, and it was made false in the only way `I6`
 * allows: by supplying the missing identifier, not by inventing one.
 *
 * **AND BRAINTREE IS IN IT TOO, LATER THE SAME DAY, WHICH CORRECTED THE MEASUREMENT BELOW RATHER
 * THAN EXTENDING IT.** The sentence this paragraph used to carry was *"the other NINE gateways on
 * axis A are unchanged and still have no rail ... none of them has one today"*. That was measured
 * on each gateway's INITIATION leg, and for Braintree the capture is not taken there: the browser
 * gets a `clientToken`, and the money is taken on the RETURN leg by
 * `BraintreeController::storeGetBraintreeStatus()`, which held `$result->transaction->id` -- the
 * provider's own identifier for the capture -- and dropped it one line later. So the axis-B
 * measurement was not wrong about Braintree's initiation; it was asking the wrong leg.
 * {@see BraintreeCaptureHandoff} records that, and the practical lesson for the gateways that
 * remain is that each must be measured on BOTH legs before anyone concludes it has no identifier.
 * That has not been done for all of them, and this file does not claim it has.
 *
 * **THE GATEWAYS ON AXIS A THAT STILL HAVE NO RAIL** are named by {@see DRIVERS} by their absence
 * from it rather than by a count here (a count drifts every time a rail lands — six have now, and
 * this sentence has carried "eight" through three of them); `unsupportedReason()` still answers for
 * each of them gateway by gateway, and `J261` is where the owner question about contractually-live
 * gateways sits.
 *
 * THE ORIGINAL MEASUREMENT, KEPT:
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **AXIS A — is the provider's refund contract available IN THIS REPOSITORY?** For ten gateways it
 * is, because the provider's own SDK is a composer dependency and installed: `stripe/stripe-php`,
 * `mollie/laravel-mollie`, `braintree/braintree_php`, `midtrans/midtrans-php`, `xendit/xendit-php`,
 * `iyzico/iyzipay-php`, `authorizenet/authorizenet`, `yoomoney/yookassa-sdk-php`,
 * `srmklive/paypal`, `coingate/coingate-php`. An SDK shipped by the provider IS the provider's own
 * documented contract, so writing a driver against one invents nothing. For every other arm of
 * `PaymentService::process()` there is no contract here at all, and `gatewayRequirements()` says so
 * gateway by gateway.
 *
 * **AXIS B — is the ORIGINAL CAPTURED PAYMENT identifiable?** This is the axis that decides, and it
 * is the one nobody had measured. A refund names the capture in the PROVIDER's identifier, and the
 * platform's only durable record of a capture is `order_gateway_references`. Measured by reading
 * `GuardsGatewayReturn::gatewayTransactionIdentity()`, which is the single producer of that
 * column's value: it reads a provider reference for **exactly three** labels —
 *
 *     khalti              `payload.token`
 *     cinetpay            `cpm_trans_id`
 *     storefront-return   `tap_id`   (supplied by the Tap and benefit rails only)
 *
 * — and every other label takes the method's `return $absent` branch. There are **eight** claim
 * labels in the whole application (`authorizenet`, `cinetpay`, `easebuzz`, `khalti`, `nmi`,
 * `paiementpro`, `payu`, `storefront-return`), and `storefront-return` is shared by **28 distinct
 * `PaymentService::process*` methods** of which **26 send no reference** — a figure that file pins
 * itself. What those rails record instead is `checkout:<nonce>`: **the platform's own nonce**,
 * minted by this server, which names no payment at any provider. `orders` carries no gateway
 * reference of any kind either — not `payment_id`, not `transaction_id`, not `txn_id`, measured and
 * recorded in `2026_10_30_000100_create_order_gateway_references_table.php`.
 *
 * **SO: A ∩ B = ∅** — as measured on 2026-12-02, and the sentence that followed was *"a driver for
 * Stripe could be written today and would have nothing to pass as `payment_intent` or `charge`"*.
 * Not one of the ten gateways whose refund contract is in this repository recorded the provider's
 * own capture identifier, and not one of the three that recorded an identifier had a refund
 * contract here; a driver for Tap has a capture id and no contract to use it with, which is still
 * true. That was the *"original captured payments"* clause of `I6` as a measurement, and it was a
 * **genuine dependency** in the ruling's own words — not a licence to fabricate, and not a reason
 * to defer the rail, which is why the rail existed and was empty. `P04-P6-05` closed it for Stripe
 * by persisting the identifier Stripe already gave this server; see the note at the top.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THE WIRING BOUGHT BEFORE A DRIVER EXISTED — kept, because it is why one row was enough
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundIntegrityService::hasGatewayRefundDriver()` was a hardcoded `return false` and is now a
 * lookup here. While `DRIVERS` was EMPTY it answered `false` for every type, so every caller that
 * depended on that falseness being honest behaved exactly as before — which is what made it safe
 * to land the rail before any driver existed. (The caller list that sentence used to give named
 * four and was wrong about two; `RefundIntegrityService::hasGatewayRefundDriver()`'s own docblock
 * carries the correction, and the live callers are enumerated by
 * `GatewayRefundRailTest::test_the_lookup_answers_false_for_every_payment_type_without_a_rail`
 * rather than remembered here.) **THOSE CASES' NAMES ARE THE RECORD OF WHAT CHANGED, AND THEY HAVE
 * EACH BEEN RENAMED TWICE — ONCE PER RAIL.** The first names were
 * `…_for_every_payment_type_in_the_product` and `test_no_gateway_refund_driver_exists`; the second
 * pair said "the one with a rail" and "exactly one gateway"; both are now the TWO form. Each was
 * INVERTED rather than resynced, because a premise whose NAME asserts the opposite of the tree is
 * worse than no premise, and each still asserts the negative half — every OTHER payment type has no
 * rail — so that half cannot decay silently. **THE SECOND RENAME IS THE ONE TO LEARN FROM:
 * `RefundIntegrityTest`'s case WENT ON PASSING when the second driver landed**, because its body
 * asserted that four named types have no rail and that stripe has one, and all five statements
 * stayed true. Only the name was false, and nothing failed. The count is asserted in the body now.
 * The live pair is `GatewayRefundRailTest::test_the_lookup_answers_false_for_every_payment_type_without_a_rail`
 * and `RefundIntegrityTest::test_the_registry_holds_exactly_the_rails_this_platform_has_built`.
 * Neither name carries the rail COUNT any more, deliberately: while they did, three citations
 * rotted per rail -- a stale key for the same reason a line number is one.
 * What the wiring bought is that the answer is DERIVED: a driver lands by adding one row here, and
 * `OrderReplacement`'s docblock already promises it *"widens on its own with no edit"*.
 *
 * **CLOSING THE GAP WAS READ AS *"ONE DECISION AND IT IS NOT ENGINEERING'S"*, AND FOR STRIPE THAT
 * WAS WRONG.** This paragraph said it *"needs the provider's capture identifier persisted at the
 * return — which means either the owner confirming which gateways are contractually in use ... or a
 * schema decision"*. Neither was needed: the identifier was already in this server's hands at
 * INITIATION, the table to persist it in (`order_gateway_references`) already existed with a
 * migration, and no owner question is answered by keeping a value Stripe returned. The reading was
 * honest and it cost the feature a week. `J261` asks the question for the gateways where it IS the
 * question — the nine on axis A whose rails send no reference this server ever sees, and the three
 * on axis B with no refund contract here. For those, this file still states the truth plainly
 * instead of leaving callers to assume, which is the reason `hasGatewayRefundDriver()` was a method
 * and not a constant.
 */
/*
 * NOT `final`, AND THE REASON IS A GUARD THAT WOULD OTHERWISE BE UNTESTABLE. The key/name
 * agreement check in `for()` is the one thing here that stands between a mis-registered driver and
 * a refund sent to the WRONG PROVIDER'S API -- money moved to the wrong place, unrecoverable from
 * this server. With the map a private constant and the class sealed, no test can register a driver
 * to drive it, and `CaptureVerifierRegistry` has exactly the same guard with exactly nothing
 * driving it. {@see drivers()} is the seam, and `GatewayRefundRailTest` uses it in both directions.
 */
class RefundDriverRegistry
{
    /**
     * @var array<string, class-string<RefundDriver>> payment type => driver.
     *
     * KEYED LOWER-CASE, which {@see normalise()} is what makes safe: `orders.payment_type` stores
     * `PaymentService::process()`'s own `case` labels and seven of those carry a capital.
     *
     * A gateway joins this map only when a driver meets {@see RefundDriver}'s whole contract WITH
     * EVIDENCE, and the evidence is `tests/Feature/Commerce/StripeGatewayRefundTest`,
     * `BraintreeGatewayRefundTest`, `MollieGatewayRefundTest` and `XenditGatewayRefundTest` driving
     * every branch of each against a fake provider — no egress, because this container has it and
     * a lane has already sent a fabricated credential to a live payment provider from here. (THE
     * COUNT IS DELIBERATELY NOT WRITTEN HERE. This sentence read *"THREE ENTRIES"* and went stale
     * the moment a fourth landed; the array below is the statement, and `CaptureHandoffCoverageTest`
     * is what asserts which rails exist.)
     *
     * NO TWO OF THEM ARE THE SAME SHAPE, AND READING THIS MAP AS "ONE SHAPE, THRICE" IS THE MISTAKE
     * IT IS WRITTEN TO PREVENT:
     *
     *   - **stripe** records its reference at INITIATION and resolves it through a provider hop to
     *     a payment intent; the refund is confirmed synchronously.
     *   - **Braintree**'s capture is made by this server on the RETURN leg, so the recorded
     *     reference is the transaction itself — and Braintree cannot refund a transaction before it
     *     settles, which makes a same-day refund a VOID and a same-day PARTIAL refund genuinely
     *     impossible. There is no provider idempotency key at all.
     *   - **mollie** was persisting its own identifier at initiation ALREADY, into a session key
     *     only the plan-purchase path read; the refund is ASYNCHRONOUS, so the ordinary successful
     *     outcome is `PENDING` and not `SETTLED`; and Mollie will deliberately permit a refund
     *     LARGER than the capture, so its `amountRemaining` is a permission that must not be used
     *     as the `I6` ceiling. {@see MollieRefundDriver} states each of those.
     *   - **xendit** is Mollie's handoff shape and nobody else's refund shape: the invoice id was
     *     persisted at initiation under a key only the PLAN path read, the refund names that
     *     invoice with no provider hop at all — and **the installed client declares no refund
     *     status**, so `RefundOutcome::SETTLED` is UNREACHABLE on this rail and every accepted
     *     refund is `PENDING`. Its ceiling also takes TWO calls, because the invoice model carries
     *     no refunded or remaining figure. {@see XenditRefundDriver} states each of those, and
     *     measuring it is what found `GAP-449`.
     *   - **midtrans** is a shape none of the other five share: the capture reference is a value
     *     THIS SERVER MINTS (`$orderID`, accepted by `Midtrans\Transaction::refund()`), so nothing
     *     is caught from or persisted by a provider — it is only REMEMBERED at initiation and bound
     *     at the return. Its environment is not a credential: there is no `midtrans_mode` setting,
     *     the charge is hardcoded sandbox, and the refund matches it rather than choosing. Its
     *     `Config` is wholly static, so the key is set per call rather than carried on a fresh
     *     client as Xendit's is. Like Xendit it can never report `SETTLED` — Midtrans gives no
     *     async confirmation this platform can read and there is no refund webhook — so every
     *     accepted refund is `PENDING`; its ceiling is ONE call, Midtrans reporting the cumulative
     *     refunded total on the transaction. {@see MidtransRefundDriver} and
     *     {@see MidtransCaptureHandoff} state each of those.
     *
     * Each driver's own class note is where its provider's capabilities are recorded, because that
     * is the file a reader is in when it matters.
     */
    private const DRIVERS = [
        'stripe' => StripeRefundDriver::class,
        'braintree' => BraintreeRefundDriver::class,
        'mollie' => MollieRefundDriver::class,
        'xendit' => XenditRefundDriver::class,
        'authorizenet' => AuthorizeNetRefundDriver::class,
        'midtrans' => MidtransRefundDriver::class,
        'iyzipay' => IyzipayRefundDriver::class,
    ];

    /**
     * The map, as one overridable read.
     *
     * Production never overrides it. A test does, to drive the agreement guard below; see the note
     * on the class.
     *
     * @return array<string, class-string<RefundDriver>>
     */
    protected function drivers(): array
    {
        return self::DRIVERS;
    }

    /*
     * ══════════════════════════════════════════════════════════════════════════════════════════════
     * WHY EACH GATEWAY IS UNSUPPORTED — the reason a MERCHANT is given, per gateway.
     * ══════════════════════════════════════════════════════════════════════════════════════════════
     *
     * KEYED ON THE CAUSE RATHER THAN ON A LIST OF GATEWAY NAMES, which is this repository's own
     * census rule: a list of names is always short by the one nobody thought of, and
     * `PaymentService::process()` has 57 arms. So the DEFAULT is `NO_CONTRACT` and a gateway is
     * named only when its cause is something MORE SPECIFIC than that — which is the safe-set
     * inversion, with "no refund contract is available here" as the safe default answer for an
     * unthought-of spelling.
     */

    /** The provider's refund contract is in this repository; the capture it would name is not. */
    public const NO_CAPTURE_REFERENCE = 'no_provider_capture_reference_is_recorded';

    /** A capture reference exists; no refund contract for this provider exists here. */
    public const NO_REFUND_CONTRACT = 'no_provider_refund_contract_is_available_here';

    /** Neither. The ordinary case. */
    public const NO_CONTRACT_AND_NO_REFERENCE = 'neither_a_refund_contract_nor_a_capture_reference';

    /** The merchant hands the money back themselves; there is nothing to call. */
    public const NO_GATEWAY_NEEDED = 'the_merchant_returns_the_money_by_hand';

    /**
     * BOTH AXES ARE SATISFIED AND THE DRIVER STILL DID NOT RESOLVE — the fifth cause, added with
     * the first driver (`P04-P6-05`) because the first driver is what made it possible.
     *
     * While `DRIVERS` was empty, a gateway could only be unsupported for a reason ABOUT THE
     * GATEWAY: no contract here, no capture reference, or neither. Stripe now has both, so when
     * `for()` answers null for it the cause is about the PLATFORM — a driver registered under a key
     * its own `paymentType()` disagrees with (the guard that stands between a stripe refund and
     * paypal's API), or one whose constructor threw and was logged `critical`.
     *
     * MEASURED, AND IT IS WHY THIS CONSTANT EXISTS RATHER THAN A REUSED ONE: with stripe removed
     * from `CONTRACT_WITHOUT_A_CAPTURE_REFERENCE` and no fifth cause, a misregistered stripe driver
     * fell through to `NO_CONTRACT_AND_NO_REFERENCE` — *"neither a refund contract nor a capture
     * reference"* — which is false twice over and sends a reader to look for a missing SDK that is
     * installed. `GatewayRefundRailTest`'s misregistration case caught exactly that.
     */
    public const NO_USABLE_DRIVER = 'the_refund_driver_for_this_gateway_did_not_resolve';

    /**
     * THE SEVENTH CAUSE, AND THE FIRST ONE THAT IS NOT ABOUT A REFERENCE AT ALL — `P04-P6-05`,
     * measured 2026-12-13 while taking the last two gateways of the three-shape question.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * THE THREE-SHAPE QUESTION HAS A FOURTH ANSWER: **THERE IS NO CAPTURE TO NAME**
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * `P04-P6-05` asks, of every gateway whose refund contract is installed here, whether its
     * capture is taken at INITIATION, at the RETURN, or whether a provider identifier is already
     * PERSISTED somewhere nothing reads. All three presuppose that a capture happens. For `paypal`
     * on the storefront it does not, and that makes every answer to the three-shape question
     * vacuous for it.
     *
     * MEASURED IN THIS REPOSITORY, comment-stripped, 2026-12-13:
     *
     *   - `PaymentService::processPayPal()` calls `createOrder(['intent' => 'CAPTURE', ...])` and
     *     returns the provider's `approve` link. PayPal's Orders v2 `intent: CAPTURE` states what
     *     the order is FOR; the money moves only on `POST /v2/checkout/orders/{id}/capture`.
     *   - `capturePaymentOrder(` occurs **once** in the whole of `app/`, in
     *     `PaypalPaymentController::planGetPaymentStatus()` — the SaaS **plan** purchase path, and
     *     the only two `paypal` routes in `routes/` are that controller's two plan routes.
     *   - The storefront return is the generic `store.payment.status`
     *     (`PaymentController::getProductStatus()`), which holds no `paypal` branch and makes no
     *     provider call for it.
     *   - The installed `srmklive/paypal`'s refund contract is
     *     `PaymentCaptures::refundCapturedPayment(string $capture_id, ...)` and
     *     `::refundCapturedPaymentInFull(string $capture_id, ...)`. **Both are keyed on a CAPTURE
     *     id**, and the capture call is the only thing that mints one.
     *
     * SO REMEMBERING PAYPAL'S ORDER ID WOULD RECORD AN IDENTIFIER ITS OWN REFUND CONTRACT CANNOT
     * ACCEPT. That is why this is a distinct cause and not `NO_CAPTURE_REFERENCE`: that cause says
     * *"the contract is here and the capture it would name is not recorded"*, which tells a reader
     * the remedy is to record it. Here the remedy is not a reading task at all — and a rail built
     * on the order id would fail at PayPal on every refund, or, far worse, a future reader would
     * "fix" it by adding the capture call as a side effect of building a refund rail.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * THE CONSEQUENCE WAS LARGER THAN REFUNDS, AND THAT HALF IS NOW FIXED — IN SANDBOX — `GAP-483`
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * An approved-and-uncaptured PayPal order is one on which **the shopper was never charged**.
     * That was true of every storefront PayPal checkout until 2026-12-14, and it was invisible
     * because `PaymentVerificationService` held no `paypal` arm, so the order was written `Pending`
     * — the owner's approved no-unverified-`Paid` default — and nothing false was recorded anywhere.
     *
     * **THE CAPTURE NOW EXISTS, SANDBOX ONLY**, under the owner's ruling: *"Complete PayPal capture
     * safely in sandbox; keep unverified production payment functionality disabled."*
     * `PaymentController::getProductStatus()`'s `paypal` arm reads the store's own `paypal_mode`
     * setting, captures through `PaymentController::capturePaypalOrder()` when and only when it is
     * `sandbox`, and refuses every other configuration naming
     * `App\Support\Payments\PayPalOrderCapture::CAPTURE_DISABLED_OUTSIDE_SANDBOX`.
     *
     * **THIS CAUSE IS UNCHANGED ALL THE SAME, AND THAT IS THE READING TO GET RIGHT**, because the
     * obvious inference from *"the leg now captures"* is that it should be re-caused — which would
     * publish a refund rail that does not exist. Two independent reasons:
     *
     *   1. **A merchant taking real money is in `live`, and in `live` no capture is taken at all.**
     *      So this sentence is literally true of every store a refund could ever matter for.
     *   2. **The capture id is still not recorded.** The arm LOGS PayPal's capture id and persists
     *      nothing: `GuardsGatewayReturn::recordProviderCaptureReference()` is written to run after
     *      `claimGatewayReturn()` and the arm deliberately sits above it. So both refund calls above
     *      still have nothing to be keyed on.
     *
     * Re-causing `paypal` therefore needs the capture id PERSISTED, not merely taken — and that
     * belongs with the refund rail it unblocks. Both halves are asserted by `GatewayRefundRailTest`
     * (`::test_the_storefront_paypal_leg_captures_only_where_the_owner_authorised_it()` and
     * `::test_the_paypal_refund_cause_is_unchanged_by_the_sandbox_capture()`).
     */
    public const NO_CAPTURE_IS_TAKEN = 'the_storefront_leg_never_captures_this_payment';

    /**
     * THE SIXTH CAUSE, AND THE ONE THE FIRST THREE RAILS EARNED THE RIGHT TO STATE — `P04-P6-05`,
     * 2026-12-06.
     *
     * **IT IS NOW ABOUT ZERO GATEWAYS, AND ALL THREE MEASUREMENTS ARE KEPT BELOW ON PURPOSE.**
     * `Xendit` and `AuthorizeNet` left this cause on 2026-12-06, and `midtrans` on 2026-12-12 —
     * each because a RAIL WAS BUILT, not because the cause was wrong about them. Their entries are
     * the evidence that this cause was actionable, which is the whole claim the cause ever made.
     * Deleting them now that the list it keyed ({@see REFERENCE_IS_REACHABLE}) is empty would leave
     * a constant asserting a property with no example at all; a cause with no history is the thing
     * nobody can check, so the three are kept as the record that each was a reading task with no
     * provider dependency and each took exactly one slice.
     *
     * `NO_CAPTURE_REFERENCE` says *"the capture it would name is not recorded"*, which is a
     * statement about `order_gateway_references`. For these gateways that sentence is TRUE of the
     * table and MISLEADING about the gateway, because the provider's identifier — or an identifier
     * the provider accepts — is demonstrably in this server's hands and is dropped. A merchant
     * reading the first cause concludes the provider gave this platform nothing; the truth is that
     * this platform threw it away, which is a different problem with a different owner and no
     * provider dependency at all.
     *
     * Each of the three was MEASURED, and the measurements are three different shapes — the first
     * two now as HISTORY, each marked with the rail that retired it:
     *
     *  - `AuthorizeNet` — **LEFT THIS CAUSE ON 2026-12-06, FIFTH RAIL.**
     *    `AuthorizeNetPaymnetController` held `$tresponse->getTransId()`,
     *    Authorize.Net's own id for money it has just taken, and interpolates it into a
     *    verification MESSAGE STRING, so the strongest reference any gateway here produces is
     *    discarded into prose. Its refund contract is fully present and is the same one the capture
     *    already drives (`transactionType` `refundTransaction` with `refTransId`, through
     *    `CreateTransactionController`). **THE LAST SENTENCE OF THIS ENTRY WAS HALF RIGHT AND IS
     *    WORTH CORRECTING RATHER THAN DELETING:** it said the rail *"needs no session handoff
     *    either: the capture and the order write are in ONE method"*, which is true of the
     *    MECHANISM and wrong about the CONCLUSION. {@see AuthorizeNetCaptureHandoff} uses the
     *    handoff anyway, because `CaptureHandoff` is the single writer of
     *    `order_gateway_references` for every rail and two of its three agreements are live checks
     *    even inside one request.
     *  - `Xendit` — **LEFT THIS CAUSE ON 2026-12-06, FOURTH RAIL.**
     *    `PaymentService::processXendit()` ends `Session()->put('invoice', $invoice)`,
     *    so Xendit's own invoice id is already persisted at initiation and merely unread; the
     *    installed refund contract takes `invoice_id` (`Xendit\Refund\CreateRefund`). Mollie's
     *    shape exactly.
     *  - `midtrans` — **LEFT THIS CAUSE ON 2026-12-12, SIXTH RAIL.** A FOURTH shape, and the only
     *    one where nothing has to be caught from the
     *    provider at all: `Midtrans\Transaction::refund()` documents its `$id` as *"Order ID or
     *    transaction ID"*, so the usable reference was the `$orderID` THIS SERVER MINTS
     *    (`$request->customer_id . date('YmdHis')`), passed to Midtrans at initiation and then
     *    dropped. The reading task was exactly to remember that value: {@see MidtransCaptureHandoff}
     *    now keeps it at initiation and binds it at the storefront return, and
     *    {@see MidtransRefundDriver} refunds against it — no provider asked anything, which is what
     *    this cause always claimed.
     *
     * SO THIS CAUSE IS ACTIONABLE WITHOUT ASKING ANY PROVIDER ANYTHING, which is exactly what
     * distinguishes it from the cause it was taken out of, and it is why it is worth a sixth
     * constant rather than a footnote. **THIS SENTENCE SAID `iyzipay` AND `paypal` KEEP
     * `NO_CAPTURE_REFERENCE` "BECAUSE THEY HAVE NOT BEEN RE-MEASURED", AND BOTH HALVES WENT STALE
     * WITHIN A DAY OF EACH OTHER** — which is the hazard of naming a gateway in prose beside a list
     * that is also keyed on gateway names. Both were measured on 2026-12-13: `paypal` takes no
     * capture at all ({@see NO_CAPTURE_IS_TAKEN}, `GAP-483`) and `iyzipay` became the seventh rail.
     * The remaining unmeasured set is **empty**, and the lists below are where that is stated,
     * because they are what {@see unsupportedReason()} actually reads.
     */
    public const REFERENCE_REACHABLE_BUT_UNRECORDED = 'the_capture_reference_is_reachable_and_is_not_recorded';

    /**
     * Payment types whose refund CONTRACT is available here (the provider's own SDK is installed)
     * and whose capture reference is not recorded. Spelled as `orders.payment_type` stores them —
     * including the capitalisation `PaymentService::process()`'s own `case` labels use, because
     * that is what reaches the column.
     *
     * @var list<string>
     */
    private const CONTRACT_WITHOUT_A_CAPTURE_REFERENCE = [
        /* `stripe` LEFT THIS LIST ON 2026-12-06 (`P04-P6-05`): it now records the provider's own
           capture identifier and has a driver, so it is not unsupported and has no cause to name.
           It is spelled out here rather than deleted silently because the list is a MEASUREMENT of
           which rails still lack a reference, and a reader comparing it with the ten gateways named
           in the docblock above would otherwise find nine and no explanation.

           `Braintree` LEFT IT THE SAME DAY, and for a reason the first departure did not establish:
           its capture identifier was never missing at all. `PaymentService::processBraintree()`
           mints only a browser `clientToken`, which is what made the list read true — but the
           CAPTURE is made on the return leg by `BraintreeController::storeGetBraintreeStatus()`,
           which had `$result->transaction->id` in hand and discarded it one line later. So this
           list was measured on the INITIATION leg of every gateway, and for any rail whose capture
           is taken on the return leg that is the wrong leg to measure.

           `mollie` LEFT IT LATER THE SAME DAY, AND ITS REASON IS A THIRD ONE — the leg was right
           and the identifier was never missing. `PaymentService::processMollie()` has always ended
           `session()->put('mollie_payment_id', $payment->id)`: Mollie's own `tr_…`, at initiation,
           in the server session. What was missing was a READER on the storefront return; the only
           reader of that key is `MolliePaymentController::getPaymentStatus()`, the PLAN purchase
           path. So a list like this one can read true for three different reasons — no identifier,
           the wrong leg measured, or an identifier nobody reads — and only the first is what the
           list's own name says. {@see MollieCaptureHandoff} carries the measurement.

           `AuthorizeNet`, `Xendit` and `midtrans` LEFT IT ON 2026-12-06 TOO, AND NOT BECAUSE A
           RAIL WAS BUILT — none of the three has one. The cause was simply measurably WRONG about
           them: for each, the reference is in this server's own hands and is dropped, which is a
           different problem with a different owner. {@see REFERENCE_REACHABLE_BUT_UNRECORDED}
           carries the three measurements, which are three further distinct shapes.

           `coingate` LEFT IT ON 2026-12-06 FOR THE OPPOSITE REASON, AND THIS LIST WAS WRONG ABOUT
           IT ON BOTH AXES. The list's premise is *"the provider's refund contract is in this
           repository"*, and for coingate it is NOT: the installed `coingate/coingate-php` offers
           `create`, `checkout`, `get` and `list` on `OrderService` and **no refund method
           anywhere** — the only occurrence of the word in the whole library is
           `@property bool $is_refundable` on `Resources/Order.php`. Its capture reference is also
           reachable (the created order's `id` is in hand at initiation and unpersisted), so it is
           the mirror image of what it was filed as. With no contract and no recorded reference it
           now takes {@see unsupportedReason()}'s DEFAULT answer, which is the safe-set inversion
           this docblock describes working as designed: the gateway is not named, and the default
           is true of it.

           `paypal` LEFT IT ON 2026-12-13, AND IT IS THE ONLY DEPARTURE SO FAR THAT MAKES THE
           GATEWAY'S POSITION **WORSE** RATHER THAN BETTER. Every other departure was a reference
           that turned out to be reachable; this one is a capture that never happens at all. The
           list's premise -- "the capture it would name is not recorded" -- reads as an accounting
           omission, and for paypal the truth is that the storefront leg takes no money.
           {@see NO_CAPTURE_IS_TAKEN} carries the measurement and `GAP-483` the escalation.

           `iyzipay` LEFT IT ON 2026-12-13 AS THE SEVENTH RAIL, and its departure is a SEVENTH
           distinct reason: the reference was reachable at initiation (the checkout-form token,
           dropped by `PaymentService::processIyziPay()` in favour of `getpaymentPageUrl()`) but it
           is NOT a reference iyzico's refund endpoint accepts -- `\Iyzipay\Request\CreateRefundRequest`
           takes a `paymentTransactionId`, which exists only inside the payment. So this list read
           half-true of it in a way none of the six earlier departures did: the identifier was there
           and it was the wrong KIND. {@see IyzipayCaptureHandoff} carries that measurement and
           {@see IyzipayRefundDriver} the hop that resolves one into the other.

           ONE REMAINS, AND IT IS NOT A GAP. `yookassa` is RETIRED BY THE OWNER
           (`App\Payments\RetiredGateways`, *"its callback cannot be verified"*), so a customer
           cannot select it and a refund rail for it would be engineering for a provider this
           platform no longer offers. That is a finding about the list, not a gap in it. */
        'yookassa',
    ];

    /**
     * Payment types whose refund contract is installed here and **whose storefront leg takes no
     * capture any refund could act on**.
     *
     * **NARROWED FROM "no capture at all" ON 2026-12-14 — `GAP-483`, and the prose above and below
     * this list still says the old thing in several places, which is why the correction lives on
     * the constant they all point at.** The storefront leg DOES capture now, in
     * `PaymentController::getProductStatus()`'s `paypal` arm — but only when the store's own
     * `paypal_mode` setting is `sandbox`, and the capture id is logged rather than persisted. So
     * for a merchant taking real money (`live`) no capture is taken at all, and in sandbox there is
     * still no recorded capture id for `PaymentCaptures::refundCapturedPayment(string $capture_id,
     * …)` to be keyed on. Membership here is therefore unchanged, and re-causing `paypal` needs the
     * id PERSISTED rather than merely taken.
     *
     * {@see NO_CAPTURE_IS_TAKEN} holds the whole measurement. Asked BEFORE
     * `CONTRACT_WITHOUT_A_CAPTURE_REFERENCE` in {@see unsupportedReason()}, because it is the more
     * specific statement about the same gateway and the less specific one is misleading rather than
     * merely incomplete.
     *
     * @var list<string>
     */
    private const CAPTURE_IS_NEVER_TAKEN = ['paypal'];

    /**
     * Payment types whose refund contract is here AND whose capture reference is **reachable in
     * this server's own hands and not recorded** — {@see REFERENCE_REACHABLE_BUT_UNRECORDED} holds
     * the per-gateway measurement for each.
     *
     * These three LEFT `CONTRACT_WITHOUT_A_CAPTURE_REFERENCE` on 2026-12-06 because that cause was
     * measurably wrong about them, not because a rail was built: none of the three has one yet.
     *
     * @var list<string>
     */
    private const REFERENCE_IS_REACHABLE = [
        /* `Xendit` LEFT THIS LIST ON 2026-12-06, and unlike the departures above it left because a
           RAIL WAS BUILT: the invoice id is recorded by {@see XenditCaptureHandoff} and
           {@see XenditRefundDriver} refunds against it. So this cause is now about two gateways,
           and both remain a reading task with no provider dependency. */
        /* `AuthorizeNet` LEFT THIS LIST ON 2026-12-06, the same way `Xendit` did: a RAIL WAS
           BUILT. The transaction id is recorded by {@see AuthorizeNetCaptureHandoff} -- caught
           where it was being interpolated into a verification message string -- and
           {@see AuthorizeNetRefundDriver} refunds or voids against it. So this cause is now about
           ONE gateway, and it remains a reading task with no provider dependency. */
        /* `midtrans` LEFT THIS LIST ON 2026-12-12 (`P04-P6-05`), THE SAME WAY — a RAIL WAS BUILT.
           The reading task this cause described was exactly what it took: the `$orderID` this
           server mints is now remembered by {@see MidtransCaptureHandoff} at initiation and bound
           at the storefront return, and {@see MidtransRefundDriver} refunds against it with no
           provider dependency at all. It was the LAST member of this list, so the list is now
           empty and {@see REFERENCE_REACHABLE_BUT_UNRECORDED} names zero gateways — kept, with its
           three historical measurements, for the reason that constant's own docblock gives: a cause
           deleted the moment its last example is retired leaves a reader unable to check that the
           cause was ever actionable, and all three examples are the evidence that it was. */
    ];

    /**
     * Payment types that DO record the provider's own capture reference at the gateway return, and
     * for which no refund contract exists in this repository.
     *
     * Measured from `GuardsGatewayReturn::gatewayTransactionIdentity()`: khalti's nested
     * `payload.token`, cinetpay's `cpm_trans_id`, and `tap_id`, which only the Tap and benefit
     * rails supply.
     *
     * @var list<string>
     */
    private const CAPTURE_REFERENCE_WITHOUT_A_CONTRACT = ['khalti', 'cinetpay', 'Tap', 'benefit'];

    /**
     * Payment types that have BOTH the provider's refund contract here and the provider's own
     * capture reference recorded — the intersection `RefundDriverRegistry`'s docblock measured as
     * empty on 2026-12-02 and which `P04-P6-05` is not.
     *
     * A type here is normally SUPPORTED, so `unsupportedReason()` answers null for it and
     * `unsupportedMatrix()` leaves it out. It is named so that the one case where it is NOT
     * supported — a driver that did not resolve — has a true cause rather than the default's.
     *
     * @var list<string>
     */
    private const CONTRACT_AND_CAPTURE_REFERENCE = ['stripe', 'Braintree', 'mollie', 'Xendit', 'AuthorizeNet', 'midtrans'];

    /**
     * MEMOISED PER INSTANCE, because `supports()` is asked up to three times in one
     * `RefundIntegrityService::settlementStatusFor()` call (the gate, the log's `has_driver`, and
     * `unsupportedReason()`) and each one used to construct a driver through the container.
     *
     * Keyed on the NORMALISED type, and `false` is a distinct cached value from "not yet asked", so
     * a type with no driver is not re-resolved either. The registry is resolved fresh per request,
     * so nothing here outlives one.
     *
     * @var array<string, RefundDriver|false>
     */
    private array $resolved = [];

    public function for(?string $paymentType): ?RefundDriver
    {
        $type = $this->normalise($paymentType);

        if ($type === '') {
            return null;
        }

        if (array_key_exists($type, $this->resolved)) {
            return $this->resolved[$type] === false ? null : $this->resolved[$type];
        }

        $class = $this->drivers()[$type] ?? null;

        if ($class === null) {
            $this->resolved[$type] = false;

            return null;
        }

        /*
         * A DRIVER THAT CANNOT BE BUILT IS "NO DRIVER", NOT AN HTTP 500 OVER A REFUND.
         *
         * `app($class)` had no catch, so a driver whose constructor threw -- a missing credential
         * read eagerly, a container binding that is not there -- turned a merchant's refund into a
         * 500 instead of the refusal this whole file exists to produce. `I6`'s own sentence is
         * *"Missing credentials or provider capabilities are genuine dependencies, not authorization
         * to fabricate functionality"*, and the fail-closed direction for a dependency that is
         * absent is the refusal, not a crash: `settlementStatusFor()` then records "approved, not
         * settled", which is the true statement.
         *
         * `critical` RATHER THAN `warning`: a registered driver that cannot be constructed means a
         * rail the platform believes it has is not there, and every refund on that type is silently
         * taking the no-driver path. That is a reconciliation fact somebody has to see.
         */
        try {
            $driver = app($class);
        } catch (\Throwable $theDriverCouldNotBeBuilt) {
            \Illuminate\Support\Facades\Log::critical('A registered refund driver could not be constructed; the payment type is treated as having none', [
                'payment_type' => $type,
                'driver' => $class,
                'reason' => $theDriverCouldNotBeBuilt->getMessage(),
                'effect' => 'Refunds on this type record "approved, not settled" rather than '
                    . 'claiming a settlement, and the merchant is shown the no-rail refusal. I6: '
                    . 'a missing capability is a dependency, not a licence to fabricate one.',
            ]);

            $this->resolved[$type] = false;

            return null;
        }

        /*
         * THE KEY AND THE DRIVER'S OWN NAME MUST AGREE, or a refund for one provider could be sent
         * to another's API — a mistake that moves money to the wrong place and is unrecoverable
         * from here. A mismatch is a programming error and is treated as "no driver" rather than
         * trusted. The same guard, verbatim in substance, as `CaptureVerifierRegistry::for()`.
         */
        $agrees = $driver instanceof RefundDriver
            && $this->normalise($driver->paymentType()) === $type;

        $this->resolved[$type] = $agrees ? $driver : false;

        return $agrees ? $driver : null;
    }

    public function supports(?string $paymentType): bool
    {
        return $this->for($paymentType) !== null;
    }

    /** @return list<string> */
    public function paymentTypes(): array
    {
        return array_keys($this->drivers());
    }

    /**
     * WHY this payment type has no rail, as one of the four causes above.
     *
     * `null` when a driver DOES exist, so a caller cannot print a refusal reason for a supported
     * rail — the shape that produces a screen saying "unsupported" over a refund that worked.
     */
    public function unsupportedReason(?string $paymentType): ?string
    {
        if ($this->supports($paymentType)) {
            return null;
        }

        $type = $this->normalise($paymentType);

        if (in_array($type, $this->normaliseAll(
            \App\Services\RefundIntegrityService::OFFLINE_PAYMENT_TYPES
        ), true)) {
            return self::NO_GATEWAY_NEEDED;
        }

        if (in_array($type, $this->normaliseAll(self::REFERENCE_IS_REACHABLE), true)) {
            /* More specific than the next branch, so it is asked first. See the constant. */
            return self::REFERENCE_REACHABLE_BUT_UNRECORDED;
        }

        if (in_array($type, $this->normaliseAll(self::CAPTURE_IS_NEVER_TAKEN), true)) {
            /* More specific than the next branch and about the same gateway. See the constant:
               "the capture it would name is not recorded" tells a reader to go and record it, which
               is the wrong remedy when no capture is taken. */
            return self::NO_CAPTURE_IS_TAKEN;
        }

        if (in_array($type, $this->normaliseAll(self::CONTRACT_WITHOUT_A_CAPTURE_REFERENCE), true)) {
            return self::NO_CAPTURE_REFERENCE;
        }

        if (in_array($type, $this->normaliseAll(self::CAPTURE_REFERENCE_WITHOUT_A_CONTRACT), true)) {
            return self::NO_REFUND_CONTRACT;
        }

        if (in_array($type, $this->normaliseAll(self::CONTRACT_AND_CAPTURE_REFERENCE), true)) {
            /* Both axes are satisfied and `for()` still answered null. See the constant. */
            return self::NO_USABLE_DRIVER;
        }

        return self::NO_CONTRACT_AND_NO_REFERENCE;
    }

    /**
     * The whole matrix, for a reviewer and for `gatewayRequirements()`.
     *
     * @return array<string, string> payment type => cause
     */
    public function unsupportedMatrix(): array
    {
        $matrix = [];

        foreach (array_merge(
            self::CONTRACT_WITHOUT_A_CAPTURE_REFERENCE,
            /* WITHOUT THIS LINE PAYPAL LEAVES THE MATRIX ALTOGETHER, which is the failure mode a
               cause-keyed census has: moving a gateway to a new cause and forgetting the merge
               reads to every caller as "this gateway is fine". `GatewayRefundRailTest` asserts the
               matrix names it. */
            self::CAPTURE_IS_NEVER_TAKEN,
            self::CAPTURE_REFERENCE_WITHOUT_A_CONTRACT,
            self::CONTRACT_AND_CAPTURE_REFERENCE,
            \App\Services\RefundIntegrityService::OFFLINE_PAYMENT_TYPES
        ) as $type) {
            $reason = $this->unsupportedReason($type);

            /*
             * A SUPPORTED TYPE IS NOT IN THE **UNSUPPORTED** MATRIX, and before the first driver
             * existed that distinction could not arise. `unsupportedReason()` answers null for a
             * gateway with a rail, and `(string) null` is `''` — an empty cause, which reads as "no
             * reason was recorded" rather than as "this one works". Skipping it keeps the matrix a
             * list of things that do not work, which is what every caller reads it as.
             */
            if ($reason === null) {
                continue;
            }

            $matrix[$type] = $reason;
        }

        return $matrix;
    }

    /**
     * Lower-cased and trimmed, so a driver cannot be missed by the capitalisation a `case` label
     * happens to use — `PaymentService::process()` spells seven of its arms with a capital
     * (`Razorpay`, `Sspay`, `Paytabs`, `Xendit`, `Tap`, `PhonePe`, `AuthorizeNet` among them) and
     * `RefundIntegrityService::resolveRefundStatus()` already lower-cases before comparing.
     * Matching it exactly is what keeps the two from disagreeing about one order.
     */
    private function normalise(?string $paymentType): string
    {
        return strtolower(trim((string) $paymentType));
    }

    /**
     * @param  list<string>  $types
     * @return list<string>
     */
    private function normaliseAll(array $types): array
    {
        return array_map(fn ($type) => $this->normalise($type), $types);
    }
}
