<?php

namespace App\Services\Payments\Refunds;

/**
 * THE ONLY CONVERSATION THIS PLATFORM HAS WITH MOLLIE ABOUT A REFUND — an interface, so a test can
 * drive every branch of {@see MollieRefundDriver} without a packet leaving the container.
 * =================================================================================================
 *
 * THE REASON IS A MEASURED INCIDENT, NOT TIDINESS. CLAUDE.md §3: *"THIS CONTAINER HAS OUTBOUND
 * EGRESS, AND A DOCUMENT SAYING OTHERWISE SENT A FABRICATED BEARER TOKEN TO A LIVE PAYMENT
 * PROVIDER."* `https_proxy` is set and provider hosts are not in `no_proxy`, so a test that
 * constructs `\Mollie\Api\MollieApiClient` and calls it really reaches `api.mollie.com` — with
 * whatever credential the fixture invented. With the conversation behind this interface, the only
 * class that names the SDK is {@see MollieSdkRefundApi}, it is bound in `AppServiceProvider`, and no
 * test binds it. `MollieGatewayRefundTest` asserts that over comment-stripped source, so an SDK call
 * written into the driver later fails a test instead of reaching the internet.
 *
 * CREDENTIALS ARE A PARAMETER, NEVER AMBIENT. Mollie is configured per store
 * (`settings.mollie_api_key`), and the store is the CAPTURE's store, read by the driver from
 * `order_gateway_references`. Passing them in makes a refund against the wrong tenant's account
 * unexpressible: there is no call shape in which the implementation can go looking for a key.
 *
 * ONE CREDENTIAL, UNLIKE THE OTHER TWO RAILS. Stripe takes a secret key, Braintree takes four
 * values including a mode; Mollie takes a single API key whose own prefix carries the mode
 * (`test_…` / `live_…`). So there is no mode parameter to get wrong, and no way for this platform
 * to point a live key at a sandbox or the reverse.
 *
 * EVERY METHOD ANSWERS A FLAT ARRAY and throws only for a transport or API failure. The driver maps
 * the array; `RefundOutcome` holds the four honest answers.
 */
interface MollieRefundApi
{
    /**
     * Read the capture Mollie knows as `$paymentId`.
     *
     * `refundable` is Mollie's own `amountRemaining !== null`, which is the provider saying whether
     * this payment can be refunded AT ALL — a payment method such as a non-reversible bank transfer
     * answers null. It is NOT a ceiling: see {@see MollieRefundDriver::capturedMinorUnits()} for the
     * documented case where Mollie allows MORE than the capture.
     *
     * `amount` and `refunded` are major-unit decimal strings exactly as Mollie wrote them, because
     * the driver reads their SCALE as well as their value — Mollie's own formatting of the currency
     * is more reliable than this platform guessing how many decimals Mollie wants back.
     *
     * @param  array{api_key: string}  $credentials
     * @return array{found: bool, status: ?string, amount: ?string, refunded: ?string, remaining: ?string, currency: ?string, refundable: bool}
     */
    public function capture(array $credentials, string $paymentId): array;

    /**
     * Create a refund of `$amount` (a major-unit decimal string) against `$paymentId`.
     *
     * `$idempotencyKey` is sent as Mollie's own `Idempotency-Key` header — the SDK's
     * `setIdempotencyKey()` — so a repeated call with the same key returns the FIRST refund rather
     * than creating a second. That is `RefundDriver` rule 2 met by the provider itself and not
     * simulated here.
     *
     * The answer's `status` is one of Mollie's refund statuses (`queued`, `pending`, `processing`,
     * `refunded`, `failed`, `canceled`) and is normally NOT `refunded` yet; a Mollie refund is
     * asynchronous. The driver turns that into `PENDING` rather than `SETTLED`.
     *
     * @param  array{api_key: string}  $credentials
     * @return array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}
     */
    public function refund(
        array $credentials,
        string $paymentId,
        string $amount,
        string $currencyCode,
        string $idempotencyKey
    ): array;

    /**
     * Cancel a payment Mollie has not captured yet.
     *
     * Mollie's `payments->cancel()`, which applies to a payment that `isCancelable` — in practice an
     * `open` or `authorized` one. ALL-OR-NOTHING, like Braintree's void: there is no partial cancel,
     * which is why the driver refuses a partial pre-capture request rather than rounding it up.
     *
     * @param  array{api_key: string}  $credentials
     * @return array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}
     */
    public function cancel(array $credentials, string $paymentId): array;
}
