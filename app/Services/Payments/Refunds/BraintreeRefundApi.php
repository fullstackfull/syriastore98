<?php

namespace App\Services\Payments\Refunds;

/**
 * THE THREE QUESTIONS A BRAINTREE REFUND NEEDS ASKED, AS A SEAM — so that
 * {@see BraintreeRefundDriver} can be driven in a test WITHOUT A SINGLE BYTE LEAVING THIS SERVER.
 * =================================================================================================
 *
 * THE REASON IS THE ONE {@see StripeRefundApi} GIVES AND IT IS A PROPERTY OF THIS MACHINE, not of
 * one review: `https_proxy` is set in this container, a payment provider's host is not in
 * `no_proxy`, and CLAUDE.md records that *"a lane acting on it drove a gateway route with a valid
 * plan id, so every run really sent a probe and a fake credential to"* a live provider. A driver
 * that reached for `\Braintree\Gateway` directly could not be tested without either that egress or
 * a fabricated response, and `I6` forbids the second in its own words.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY **THREE** METHODS WHERE STRIPE NEEDED TWO — a real provider capability, read out of the
 * installed SDK rather than remembered
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **A BRAINTREE TRANSACTION CANNOT BE REFUNDED UNTIL IT HAS SETTLED.** The installed
 * `braintree/braintree_php` names the refusals itself:
 * `Braintree\Error\Codes::TRANSACTION_CANNOT_REFUND_UNLESS_SETTLED` (`91506`) and
 * `TRANSACTION_CANNOT_REFUND_SETTLING_TRANSACTION` (`91574`). And this platform's own capture
 * leaves a transaction in exactly that pre-settlement state:
 * `BraintreeController::storeGetBraintreeStatus()` passes
 * `'options' => ['submitForSettlement' => True]`, which sends the transaction to
 * `Braintree\Transaction::SUBMITTED_FOR_SETTLEMENT` — settlement happens in Braintree's own batch,
 * hours later.
 *
 * So the money a merchant takes back **on the day of the order** cannot go back as a refund. It
 * goes back as a **void**, which is Braintree's own documented instrument for cancelling a capture
 * before it settles, and {@see void()} is why this interface has a third method. Voiding is
 * ALL-OR-NOTHING — there is no partial void — so a PARTIAL refund of an unsettled transaction is
 * genuinely impossible at the provider, and the driver refuses it with that reason rather than
 * voiding the whole payment or claiming a settlement. *"Respect provider capabilities"* is `I6`'s
 * own clause and this is what respecting one looks like when it is inconvenient.
 *
 * {@see capture()} IS THEREFORE NOT OPTIONAL. The driver cannot know which instrument to use
 * without asking Braintree what state the transaction is in, and asking is the only honest way to
 * find out: the platform's own `order_gateway_references.capture_state` is `unknown` by design (see
 * {@see CaptureHandoff}), and the time at which settlement happens is Braintree's business.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * IDEMPOTENCY: BRAINTREE OFFERS NO KEY, AND THAT IS STATED RATHER THAN SIMULATED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundDriver` rule 2 requires the provider's own idempotency header *"where the provider offers
 * one"*. Braintree does not: there is no idempotency argument anywhere in
 * `Braintree\TransactionGateway::refund()` or `::void()`, which take an id and an optional amount.
 * The honest consequences, both of them:
 *
 *   * The driver takes the key and does **not** send it, because there is nowhere to send it. It is
 *     not smuggled into a custom field — a provider field this platform invents a meaning for is
 *     not idempotency, it is a note.
 *   * What DOES protect a double refund at the provider is the **refundable balance**:
 *     `Braintree\Error\Codes::TRANSACTION_REFUND_AMOUNT_IS_TOO_LARGE` (`91521`) is the refusal a
 *     second refund of an exhausted transaction receives. That is a real provider-side guard, it is
 *     verifiable in the vendored SDK, and it is NOT a substitute for the platform-side one: a
 *     second refund for a smaller amount, within the remaining balance, is a legitimate partial
 *     refund that Braintree will accept, so the platform's own entitlement cap is what stops a
 *     double payout. `P04-P6-04` is where that cap is pinned.
 *
 * PLAIN ARRAYS RATHER THAN SDK OBJECTS, for the reason `StripeRefundApi` gives: a fake returning
 * `Braintree\Result\Successful` would assert the SDK's internals rather than the field set this
 * rail depends on. The keys below ARE the contract.
 *
 * EVERY FAILURE TO *ASK* IS AN EXCEPTION; A PROVIDER'S *"NO"* IS A RETURN VALUE. An unreachable
 * endpoint or a rejected credential throws and the driver answers `UNAVAILABLE` (rule 6, the state
 * whose meaning is *"the money may or may not have moved"*). A Braintree validation error is an
 * answer — the provider was reached and said no — and comes back as `success => false` with its
 * code, so the driver can answer `REJECTED`, which is a definite refusal a retry must not follow.
 */
interface BraintreeRefundApi
{
    /**
     * What Braintree says about the transaction this platform recorded as the capture.
     *
     * @param  array{environment: string, merchant_id: string, public_key: string, private_key: string}  $credentials
     *         the CAPTURE's own store's Braintree settings — never the caller's; see
     *         {@see BraintreeRefundDriver::storeOfCapture()}
     * @param  string  $transactionId  Braintree's own id, recorded by {@see BraintreeCaptureHandoff}
     * @return array{found: bool, status: ?string, amount: ?string, currency: ?string}
     *         `amount` is Braintree's decimal STRING (`"107.70"`), which is what its API speaks;
     *         converting it is the driver's business, not this seam's.
     *
     * @throws \Throwable when Braintree cannot be asked or does not answer
     */
    public function capture(array $credentials, string $transactionId): array;

    /**
     * Refund part or all of a SETTLED transaction.
     *
     * @param  array{environment: string, merchant_id: string, public_key: string, private_key: string}  $credentials
     * @param  string  $amount  Braintree's decimal string, e.g. `"107.70"` — its API's own
     *                          convention. The driver renders it from the minor units the executor
     *                          computed, so there is still exactly one conversion of one amount.
     * @return array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}
     *
     * @throws \Throwable when Braintree cannot be asked or does not answer
     */
    public function refund(array $credentials, string $transactionId, string $amount): array;

    /**
     * Cancel a transaction that has NOT settled, which is the only way money goes back on the day
     * it was taken. See the class note.
     *
     * @param  array{environment: string, merchant_id: string, public_key: string, private_key: string}  $credentials
     * @return array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}
     *
     * @throws \Throwable when Braintree cannot be asked or does not answer
     */
    public function void(array $credentials, string $transactionId): array;
}
