<?php

namespace App\Services\Payments\Refunds;

/**
 * THE ONLY CONVERSATION THIS PLATFORM HAS WITH IYZICO ABOUT A REFUND — an interface, so a test can
 * drive every branch of {@see IyzipayRefundDriver} without a packet leaving the container.
 * =================================================================================================
 *
 * THE REASON IS A MEASURED INCIDENT, NOT TIDINESS. CLAUDE.md §3: *"THIS CONTAINER HAS OUTBOUND
 * EGRESS, AND A DOCUMENT SAYING OTHERWISE SENT A FABRICATED BEARER TOKEN TO A LIVE PAYMENT
 * PROVIDER."* `https_proxy` is set and provider hosts are not in `no_proxy`, so a test that called
 * `\Iyzipay\Model\Refund::create()` would really reach `sandbox-api.iyzipay.com` — with whatever
 * key the fixture invented, and on a REFUND. With the conversation behind this interface the only
 * class that names the SDK is {@see IyzipaySdkRefundApi}, it is bound in `AppServiceProvider`, and
 * no test binds it. `IyzipayGatewayRefundTest` asserts that over comment-stripped source.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THREE CREDENTIALS, AND THE THIRD IS THE ENVIRONMENT — AUTHORIZE.NET'S SITUATION, NOT MIDTRANS'S
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentService::processIyziPay()` builds `\Iyzipay\Options` from three store settings, measured:
 * `iyzipay_private_key` → `setApiKey()`, `iyzipay_secret_key` → `setSecretKey()`, and
 * `iyzipay_mode` → the base URL, `https://sandbox-api.iyzipay.com` for `sandbox` and
 * `https://api.iyzipay.com` otherwise. **THE KEY NAMES ARE CROSSED RELATIVE TO WHAT THEY SOUND
 * LIKE** — the setting called `private_key` is iyzico's `apiKey` and the one called `secret_key` is
 * its `secretKey` — and a refund that swapped them would authenticate with the wrong half of the
 * pair and be refused for a reason naming neither. This rail reads the same three settings the
 * charge reads, by the same names, into the same three slots.
 *
 * THE MODE IS A REAL CREDENTIAL HERE AND MUST NOT BE DEFAULTED. Unlike midtrans — whose charge path
 * pins `isProduction = false` unconditionally, so its rail can match the charge without a setting —
 * iyzico's mode is a per-store setting the charge genuinely reads, so a capture may be live or
 * sandbox depending on the store. A refund sent to the wrong base URL would be accepted by the
 * server that never took the money, which is the failure Authorize.Net's environment credential
 * exists to prevent. {@see IyzipayRefundDriver} therefore refuses when the mode resolves to nothing
 * rather than assuming either side.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * IYZICO ANSWERS WITH A STATUS FIELD, NOT A THROW — THE OPPOSITE OF MIDTRANS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `IyzipayResource` carries `status`, `errorCode`, `errorMessage` and `errorGroup`, and
 * `\Iyzipay\Model\Status` declares `SUCCESS = "success"` and `FAILURE = "failure"` (both measured in
 * the installed library). A refused refund therefore RETURNS, carrying `failure` and an error code;
 * nothing throws. So the shapes below are status-keyed, and an exception from either method means a
 * transport failure, which {@see IyzipayRefundDriver} turns into `UNAVAILABLE` — the money may or
 * may not have moved, which is exactly what that state means.
 *
 * EVERY METHOD ANSWERS A FLAT ARRAY and decides nothing. The driver maps the arrays; `RefundOutcome`
 * holds the four honest answers.
 */
interface IyzipayRefundApi
{
    /**
     * Resolve the checkout form `$checkoutToken` names (`POST /payment/iyzipos/checkoutform/auth/ecom/detail/`).
     *
     * THE HOP THAT MAKES THIS RAIL POSSIBLE. {@see IyzipayCaptureHandoff} keeps the token because
     * iyzico's refund endpoint cannot use one; this call turns it into the
     * `paymentTransactionId` a refund names, and at the same time supplies the only authoritative
     * statement about what was captured.
     *
     * `status` is the API-call status (`success` / `failure`), and `error_code` is iyzico's own code
     * when it is `failure`.
     *
     * `payment_status` is iyzico's `paymentStatus` for the payment itself. **The installed library
     * declares NO constants for it** — it is a raw string from the API — so the driver names only
     * the two values the library does declare and refuses safely on anything else, quoting the
     * provider's own word.
     *
     * `transaction_id` is the single payment item's `paymentTransactionId` and `transaction_count`
     * is how many items iyzico returned. The count is reported rather than hidden because a refund
     * is made against ONE transaction: `PaymentService::processIyziPay()` sends exactly one basket
     * item (`BI101`, priced at the order total — measured), so more than one transaction means this
     * order was not written by that handler and the driver must refuse rather than pick.
     *
     * `amount` is the item's `paidPrice` as a major-unit decimal string — what iyzico says was
     * actually charged — falling back to the payment's own `paidPrice`. `currency` is the payment's
     * currency, so the driver can refuse a currency disagreement rather than convert
     * (`RefundDriver` rule 3).
     *
     * @param  array{api_key: string, secret_key: string, base_url: string}  $credentials
     * @return array{
     *     found: bool, status: ?string, payment_status: ?string, error_code: ?string,
     *     transaction_id: ?string, transaction_count: int, amount: ?string, currency: ?string
     * }
     */
    public function capture(array $credentials, string $checkoutToken): array;

    /**
     * Refund `$amount` (a major-unit decimal string) of the transaction
     * `$paymentTransactionId` names (`POST /payment/refund`).
     *
     * **IYZICO OFFERS NO IDEMPOTENCY ARGUMENT ON THIS ENDPOINT** — `\Iyzipay\Request\CreateRefundRequest`
     * declares `paymentTransactionId`, `price`, `ip`, `currency`, `reason` and `description`, and its
     * parent `\Iyzipay\Request` adds `locale` and `conversationId`; none of those is documented by
     * the library as a replay key. So `RefundDriver` rule 2 is met on this rail by the PLATFORM's own
     * guard — `RefundIntegrityService`'s entitlement cap, computed from `order_refunds` before any
     * provider call and proved against a real MariaDB by
     * `tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php` — and **not** by the
     * provider. `$idempotencyKey` is therefore accepted here and deliberately NOT sent as a
     * conversation id: a value with no documented uniqueness semantics at the provider would look
     * like a replay guard in the payload while guaranteeing nothing. It is used only for the log
     * line that ties a provider call to the refund row that caused it.
     *
     * The answer is one of three shapes the driver maps:
     *   - `accepted` true with a `reference` → iyzico recorded the refund (`status` `success`);
     *   - `refused` true with an `error_code` → a DEFINITE provider no (`status` `failure`);
     *   - neither → `success` naming nothing, which the driver reads as `PENDING` with no reference.
     *
     * `reference` is iyzico's `authCode` for the refund. **NOT the `paymentTransactionId`**, which
     * names the CAPTURE and is identical for every partial refund of it: `order_gateway_references`
     * is `UNIQUE (store_id, gateway, reference)`, so recording the capture's id as a refund's
     * reference would collide on the second partial and silently record only the first.
     *
     * @param  array{api_key: string, secret_key: string, base_url: string}  $credentials
     * @return array{accepted: bool, refused: bool, error_code: ?string, reference: ?string}
     */
    public function refund(
        array $credentials,
        string $paymentTransactionId,
        string $amount,
        string $currencyCode,
        string $idempotencyKey
    ): array;
}
