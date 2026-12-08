<?php

namespace App\Services\Payments\Refunds;

/**
 * THE ONLY CONVERSATION THIS PLATFORM HAS WITH XENDIT ABOUT A REFUND — an interface, so a test can
 * drive every branch of {@see XenditRefundDriver} without a packet leaving the container.
 * =================================================================================================
 *
 * THE REASON IS A MEASURED INCIDENT, NOT TIDINESS. CLAUDE.md §3: *"THIS CONTAINER HAS OUTBOUND
 * EGRESS, AND A DOCUMENT SAYING OTHERWISE SENT A FABRICATED BEARER TOKEN TO A LIVE PAYMENT
 * PROVIDER."* `https_proxy` is set and provider hosts are not in `no_proxy`, so a test that
 * constructs `Xendit\Refund\RefundApi` and calls it really reaches `api.xendit.co` — with whatever
 * credential the fixture invented. With the conversation behind this interface, the only class that
 * names the SDK is {@see XenditSdkRefundApi}, it is bound in `AppServiceProvider`, and no test
 * binds it. `XenditGatewayRefundTest` asserts that over comment-stripped source.
 *
 * CREDENTIALS ARE A PARAMETER, NEVER AMBIENT — AND FOR XENDIT THAT IS A TENANCY CONTROL WITH A
 * MEASURED BASIS. `Xendit\Configuration::getDefaultConfiguration()` is a **process-global
 * singleton** (`private static $defaultConfiguration`), `RefundApi::setApiKey()` writes to
 * `$this->config`, and `$this->config` DEFAULTS to that singleton — so one store's key set on one
 * API object is the key every later Xendit object in the process uses. The in-app legacy client has
 * the same shape (`App\Xendit\Xendit::setApiKey()` is static). Passing the credential in makes a
 * refund drawn from the wrong tenant's Xendit account unexpressible, and
 * {@see XenditSdkRefundApi} builds a FRESH `Configuration` per call rather than touching the
 * default.
 *
 * ONE CREDENTIAL. Xendit authenticates with a single secret API key, sent as HTTP Basic with an
 * empty password (`'Basic ' . base64_encode($key . ':')`, measured in `RefundApi`), and the key's
 * own environment is a property of the key. So there is no mode parameter to get wrong. The setting
 * is `Xendit_api_key`, which is the one `PaymentService::processXendit()` charges with.
 *
 * EVERY METHOD ANSWERS A FLAT ARRAY and throws only for a transport or API failure. The driver maps
 * the array; `RefundOutcome` holds the four honest answers.
 *
 * **AMOUNTS CROSS THIS SEAM AS MAJOR-UNIT DECIMAL STRINGS, AND THAT IS NOT MOLLIE'S REASON.**
 * Mollie writes its amounts as strings and the driver reads their SCALE back. Xendit's installed
 * client types **every** amount as `float` (`Invoice\Invoice::$openAPITypes['amount'] => 'float'`,
 * `Refund\CreateRefund` the same), so there is no provider-written scale to read and none to send:
 * the cast to float happens at the SDK boundary and nowhere else. The string is used here anyway
 * because a float crossing a seam is a float compared for equality somewhere downstream, and the
 * driver's ceiling arithmetic is done in integer minor units.
 */
interface XenditRefundApi
{
    /**
     * Read the invoice Xendit knows as `$invoiceId`.
     *
     * `status` is one of Xendit's own `InvoiceStatus` values — `PENDING`, `PAID`, `SETTLED`,
     * `EXPIRED` (and the client's `UNKNOWN_ENUM_VALUE` fallback) — measured from
     * `vendor/xendit/xendit-php/lib/Invoice/InvoiceStatus.php`. `PAID` and `SETTLED` are both money
     * Xendit took; the difference is whether it has reached the merchant's balance, which is not a
     * question about whether a refund may be made.
     *
     * `amount` is the invoice's own figure as a major-unit decimal string. **There is no
     * `paid_amount` in the installed model**, so the invoice amount is the only figure Xendit gives
     * this platform for what was captured, and the driver uses it as the ceiling's basis.
     *
     * @param  array{api_key: string}  $credentials
     * @return array{found: bool, status: ?string, amount: ?string, currency: ?string}
     */
    public function capture(array $credentials, string $invoiceId): array;

    /**
     * What has ALREADY been refunded against this invoice, in major units.
     *
     * `RefundApi::getAllRefunds()` takes an `$invoice_id` filter and answers a `RefundList`, whose
     * `data` is `Refund[]`. Each `Refund` declares `amount` and a nullable `failure_code` and — see
     * {@see XenditRefundDriver} — **no status**, so the honest sum is of the refunds Xendit does
     * not report as failed.
     *
     * `complete` is false when the list was truncated (`has_more`), which the driver treats as *"the
     * ceiling cannot be established"* rather than as zero: a partial sum understates what has
     * already gone back, and understating it is how a second refund over-pays.
     *
     * @param  array{api_key: string}  $credentials
     * @return array{refunded: ?string, count: int, complete: bool}
     */
    public function refundsSoFar(array $credentials, string $invoiceId): array;

    /**
     * Create a refund of `$amount` (a major-unit decimal string) against the invoice.
     *
     * `$idempotencyKey` is `createRefund()`'s FIRST parameter and reaches Xendit as its own
     * `Idempotency-key` header, so a repeated call with the same key returns the first refund
     * rather than creating a second — `RefundDriver` rule 2 met by the provider.
     *
     * `$reason` must be one of `CreateRefund`'s allowable values — `FRAUDULENT`, `DUPLICATE`,
     * `REQUESTED_BY_CUSTOMER`, `CANCELLATION`, `OTHERS` — and the driver sends exactly one of them;
     * the merchant's own free-text reason on `order_refunds` is NOT forwarded, because it is
     * merchant-authored text going to a third party and Xendit would reject anything off the list.
     *
     * The answer carries no status, DELIBERATELY: the installed `Xendit\Refund\Refund` model
     * declares none. `failure_code` is Xendit's own refusal code and is the only negative signal
     * available here.
     *
     * @param  array{api_key: string}  $credentials
     * @return array{success: bool, id: ?string, amount: ?string, currency: ?string, failure_code: ?string}
     */
    public function refund(
        array $credentials,
        string $invoiceId,
        string $amount,
        string $currencyCode,
        string $reason,
        string $idempotencyKey
    ): array;
}
