<?php

namespace App\Services\Payments\Refunds;

/**
 * THE ONLY CONVERSATION THIS PLATFORM HAS WITH MIDTRANS ABOUT A REFUND — an interface, so a test can
 * drive every branch of {@see MidtransRefundDriver} without a packet leaving the container.
 * =================================================================================================
 *
 * THE REASON IS A MEASURED INCIDENT, NOT TIDINESS. CLAUDE.md §3: *"THIS CONTAINER HAS OUTBOUND
 * EGRESS, AND A DOCUMENT SAYING OTHERWISE SENT A FABRICATED BEARER TOKEN TO A LIVE PAYMENT
 * PROVIDER."* `https_proxy` is set and provider hosts are not in `no_proxy`, so a test that calls
 * `\Midtrans\Transaction::refund()` really reaches `api.sandbox.midtrans.com` — with whatever
 * server key the fixture invented, and on a `refund`. With the conversation behind this interface
 * the only class that names the SDK is {@see MidtransSdkRefundApi}, it is bound in
 * `AppServiceProvider`, and no test binds it. `MidtransGatewayRefundTest` asserts that over
 * comment-stripped source.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * ONE CREDENTIAL, AND THE ENVIRONMENT IS NOT ONE OF THEM — UNLIKE AUTHORIZE.NET, AND MEASURED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Midtrans authenticates with a single `server_key`, sent as HTTP Basic with an empty password
 * (`'Basic ' . base64_encode($server_key . ':')`, measured in
 * `vendor/midtrans/midtrans-php/Midtrans/ApiRequestor.php`). The setting is `midtrans_secret_key`,
 * which is the one `PaymentService::processMidtrans()` charges with.
 *
 * **THERE IS NO MODE SETTING, AND THE REFUND MUST MATCH THE CHARGE RATHER THAN CHOOSE.** Authorize.Net
 * needs the environment carried as a third credential because its login id does not say which server
 * it belongs to and a defaulted environment would send a sandbox refund for a live capture. Midtrans
 * is the opposite case: `PaymentService::processMidtrans()` sets `\Midtrans\Config::$isProduction`
 * to `false` UNCONDITIONALLY (measured — there is no `midtrans_mode` setting anywhere this platform
 * reads), so every midtrans capture here is taken on the SANDBOX server. The refund therefore also
 * uses sandbox: {@see MidtransSdkRefundApi} sets `isProduction = false` to match the charge, because
 * a production refund would be accepted by the server that never took the money — the same failure
 * Authorize.Net's mode credential exists to prevent, reached here by matching the charge rather than
 * by reading a setting that does not exist. If a `midtrans_mode` setting is ever added to the charge
 * path, this rail must read the SAME one, and this note is where that is recorded.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * A PROVIDER REFUSAL ARRIVES AS A THROW, AND THE IMPLEMENTATION TURNS IT BACK INTO AN ANSWER
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `ApiRequestor::remoteCall()` THROWS an `Exception` whenever the response body's `status_code` is
 * `>= 401` (and `!= 407`) or the HTTP code is `>= 400` — measured. Midtrans's own refund-refusal
 * codes are in that range: `412` *"Merchant cannot modify the status of the transaction"* and `414`
 * *"refund request is rejected"*. So a DEFINITE provider refusal does not return, it throws, with
 * the status code as the exception's own code. {@see refund()} catches that and flattens it to a
 * `refused` answer carrying the code, so {@see MidtransRefundDriver} can report `REJECTED` — a
 * definite no, where a retry is wrong — rather than the `UNAVAILABLE` a bare re-throw would become.
 * A transport failure (a curl error, a `5xx`) is re-thrown, and the driver catches it as
 * `UNAVAILABLE`: the money may or may not have moved, which is exactly what that state means.
 *
 * EVERY METHOD ANSWERS A FLAT ARRAY and throws only for a transport or `5xx` failure. The driver
 * maps the array; `RefundOutcome` holds the four honest answers.
 */
interface MidtransRefundApi
{
    /**
     * Read the transaction Midtrans knows as `$orderId` (`GET /v2/{id}/status`).
     *
     * `status` is Midtrans's own `transaction_status` — `settlement`, `capture`, `pending`, `deny`,
     * `cancel`, `expire`, `failure`, `refund`, `partial_refund`, `authorize`, `chargeback` and the
     * rest. The driver's whole decision rests on it, which is why it is read from the provider's own
     * answer and not inferred from an amount.
     *
     * `amount` is the captured figure (`gross_amount`) as a major-unit decimal string.
     *
     * `refunded` is `refund_amount` — the cumulative figure Midtrans reports as already given back,
     * present only once a refund exists. The driver subtracts it to get the ceiling IN ONE CALL
     * (unlike Xendit, whose invoice model carries no refunded total and needs a second list call),
     * and treats its ABSENCE as zero only for a status that is not itself a refund state; a
     * `partial_refund` with no figure is `UNAVAILABLE`, because an understated already-refunded
     * total is how a second refund over-pays.
     *
     * `currency` is the transaction's own currency when Midtrans names one, so the driver can refuse
     * a currency disagreement rather than convert (`RefundDriver` rule 3).
     *
     * @param  array{server_key: string}  $credentials
     * @return array{found: bool, status: ?string, amount: ?string, currency: ?string, refunded: ?string}
     */
    public function capture(array $credentials, string $orderId): array;

    /**
     * Refund `$amount` (a major-unit decimal string) of the transaction (`POST /v2/{id}/refund`).
     *
     * `$refundKey` is sent as Midtrans's `refund_key`, which IS the provider's idempotency
     * mechanism: the SDK's own docblock for `refund()` reads *"The same refund id cannot be reused
     * again."* So a replayed call with the same key returns the first refund rather than making a
     * second — `RefundDriver` rule 2 met by the provider. The key is {@see GatewayRefundExecutor}'s,
     * derived from `order_refunds.id`, the order id and the minor-unit amount; nothing in it comes
     * from request input. **Whether Midtrans enforces a shorter maximum on `refund_key` than the
     * executor's full key length is not established in this repository** (the SDK is a thin HTTP
     * client with no schema), and it is named as the one residual on this rail for the mandatory
     * human/sandbox review — the same shape as Authorize.Net's masked-card residual, and the reason
     * the rail ships inert.
     *
     * The answer is one of three shapes the driver maps:
     *   - `accepted` true with a `reference` → Midtrans recorded the refund (`status_code 200`);
     *   - `refused` true with a `status_code` → a DEFINITE provider no (a `4xx`, caught from the
     *     throw {@see MidtransRefundApi} describes);
     *   - neither → accepted but naming nothing, which the driver reads as `UNAVAILABLE`.
     *
     * @param  array{server_key: string}  $credentials
     * @return array{accepted: bool, refused: bool, status_code: ?string, reference: ?string}
     */
    public function refund(
        array $credentials,
        string $orderId,
        string $amount,
        string $refundKey
    ): array;
}
