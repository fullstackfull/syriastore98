<?php

namespace App\Services\Payments\Refunds;

use Xendit\Configuration;
use Xendit\Invoice\InvoiceApi;
use Xendit\Refund\CreateRefund;
use Xendit\Refund\RefundApi;

/**
 * THE REAL XENDIT CONVERSATION — the ONE class in this rail that names Xendit's SDK.
 * =================================================================================================
 *
 * Bound to {@see XenditRefundApi} in `AppServiceProvider` and never bound in a test.
 * `XenditGatewayRefundTest` asserts, over comment-stripped source, that `Xendit\` appears in this
 * file and in NO other file of the rail — the same census the first three rails carry, for the
 * reason CLAUDE.md §3 records: a provider call written into the driver would reach `api.xendit.co`
 * from a test run.
 *
 * **A FRESH `Configuration` PER CALL, AND THAT IS THE TENANCY CONTROL OF THIS WHOLE RAIL.**
 * `Configuration::getDefaultConfiguration()` is a process-global singleton
 * (`private static $defaultConfiguration`, measured in `vendor/xendit/xendit-php/lib/Configuration.php`)
 * and every API object's constructor FALLS BACK to it. `RefundApi::setApiKey()` then writes the key
 * into whatever configuration the object holds — so `(new RefundApi())->setApiKey($storeAKey)`
 * silently sets store A's key for every later Xendit object in the process that took the default,
 * and a refund would go out on another tenant's account. `Configuration::setXenditKey()` is that
 * mistake as a one-liner: it writes straight into the singleton. This class constructs a
 * `Configuration`, sets the passed key on it, hands it to the API object, and never calls either of
 * those two statics.
 *
 * NOTHING HERE DECIDES ANYTHING. Every method flattens Xendit's answer and returns; which answers
 * mean what is {@see XenditRefundDriver}'s, where it can be tested.
 *
 * EVERY AMOUNT IS CAST AT THIS BOUNDARY AND NOWHERE ELSE. The installed client types every amount
 * as `float`, so the driver's major-unit decimal string becomes a float here and the provider's
 * floats become strings here. `number_format(..., '.', '')` rather than `(string)`, because
 * `(string) 10000.0` is `"10000"` on some scales and `"1.0E+25"` on others, and a float cast into a
 * locale-aware formatter is how a thousands separator reaches a payment API.
 */
class XenditSdkRefundApi implements XenditRefundApi
{
    /**
     * How many refunds of one invoice this rail will read before it declares the ceiling
     * unestablished. Far above any real invoice's refund count; it exists so that a runaway list
     * cannot be summed silently. See {@see XenditRefundApi::refundsSoFar()} on `complete`.
     */
    public const REFUND_PAGE = 100;

    /** @param  array{api_key: string}  $credentials */
    public function capture(array $credentials, string $invoiceId): array
    {
        $invoice = $this->invoices($credentials)->getInvoiceById($invoiceId);

        return [
            /* `! empty()` AND NOT A LITERAL `true`, the same shape as the other three rails' seams:
               the SDK throws `XenditSdkException` for an unknown invoice, so the driver's `found`
               refusal is reached through the throw branch in practice — but a seam that hard-codes
               its own success makes that refusal untestable against the REAL implementation as well
               as the fake, and a future client that returned null instead of throwing would walk
               past every amount check with an empty capture. */
            'found' => ! empty($invoice),
            'status' => $this->text($invoice, 'getStatus'),
            'amount' => $this->money($invoice, 'getAmount'),
            'currency' => $this->text($invoice, 'getCurrency'),
        ];
    }

    /** @param  array{api_key: string}  $credentials */
    public function refundsSoFar(array $credentials, string $invoiceId): array
    {
        $list = $this->refunds($credentials)->getAllRefunds(
            null,
            null,
            $invoiceId,
            null,
            null,
            self::REFUND_PAGE
        );

        $rows = is_object($list) && method_exists($list, 'getData') ? $list->getData() : null;
        $rows = is_array($rows) ? $rows : [];

        $sum = 0.0;
        $counted = 0;

        foreach ($rows as $row) {
            /* XENDIT REPORTS NO STATUS ON THIS MODEL (see the interface), so a refund is counted
               unless Xendit names a failure code for it. Counting a failed refund would understate
               the ceiling, which refuses a legitimate refund; NOT counting a pending one would
               overstate it, which over-pays — so the direction of the unknown is chosen on which
               error moves money. */
            if ($this->text($row, 'getFailureCode') !== null) {
                continue;
            }

            $amount = $this->money($row, 'getAmount');

            if ($amount === null) {
                /* A refund Xendit will not put a figure on cannot be subtracted, and guessing zero
                   for it is the over-payment above. The list is reported INCOMPLETE. */
                return ['refunded' => null, 'count' => $counted, 'complete' => false];
            }

            $sum += (float) $amount;
            $counted++;
        }

        $hasMore = is_object($list) && method_exists($list, 'getHasMore') ? $list->getHasMore() : false;

        return [
            'refunded' => number_format($sum, 2, '.', ''),
            'count' => $counted,
            'complete' => $hasMore !== true,
        ];
    }

    /** @param  array{api_key: string}  $credentials */
    public function refund(
        array $credentials,
        string $invoiceId,
        string $amount,
        string $currencyCode,
        string $reason,
        string $idempotencyKey
    ): array {
        $body = new CreateRefund([
            'invoice_id' => $invoiceId,
            'amount' => (float) $amount,
            'currency' => strtoupper(trim($currencyCode)),
            'reason' => $reason,
        ]);

        $refund = $this->refunds($credentials)->createRefund(
            trim($idempotencyKey) === '' ? null : trim($idempotencyKey),
            null,
            $body
        );

        return [
            'success' => ! empty($refund) && $this->text($refund, 'getId') !== null,
            'id' => $this->text($refund, 'getId'),
            'amount' => $this->money($refund, 'getAmount'),
            'currency' => $this->text($refund, 'getCurrency'),
            'failure_code' => $this->text($refund, 'getFailureCode'),
        ];
    }

    /** @param  array{api_key: string}  $credentials */
    private function refunds(array $credentials): RefundApi
    {
        return new RefundApi(null, $this->configuration($credentials));
    }

    /** @param  array{api_key: string}  $credentials */
    private function invoices(array $credentials): InvoiceApi
    {
        return new InvoiceApi(null, $this->configuration($credentials));
    }

    /**
     * A configuration of this rail's own, never the process-global default. See the class note —
     * this is the whole reason a Xendit refund cannot go out on another tenant's account.
     *
     * @param  array{api_key: string}  $credentials
     */
    private function configuration(array $credentials): Configuration
    {
        $configuration = new Configuration();
        $configuration->setApiKey((string) ($credentials['api_key'] ?? ''));

        return $configuration;
    }

    /**
     * A string property of an SDK model, or null — never `''`, so the driver's "named nothing"
     * branches are reachable.
     *
     * `method_exists()` rather than a blind call, because this is the seam between a generated
     * client and this platform: a model that loses an accessor must produce a null the driver
     * refuses on, not a fatal error inside a refund.
     *
     * @param  mixed  $model
     */
    private function text($model, string $accessor): ?string
    {
        if (empty($model) || ! is_object($model) || ! method_exists($model, $accessor)) {
            return null;
        }

        $value = $model->{$accessor}();

        /* AN ENUM MODEL ARRIVES AS A PLAIN STRING, MEASURED: `ObjectSerializer::deserialize()`
           returns `$data` unchanged for any class with `getAllowableEnumValues()`, so
           `Invoice::getStatus()` answers `"PAID"` and not an `InvoiceStatus` object. The
           `__toString()` arm is for the day that changes -- `InvoiceStatus` HAS one -- because a
           status silently read as null would send the driver's own "named no status" refusal to a
           merchant whose invoice is perfectly good. */
        if (is_object($value) && method_exists($value, '__toString')) {
            $value = (string) $value;
        }

        if ($value === null || (is_scalar($value) && trim((string) $value) === '')) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * A numeric property as a major-unit decimal string, or null.
     *
     * `number_format` with an explicit `.` and no thousands separator: `"1,070.00"` is not a number
     * to any payment API, and this value is compared, summed and sent.
     *
     * @param  mixed  $model
     */
    private function money($model, string $accessor): ?string
    {
        if (empty($model) || ! is_object($model) || ! method_exists($model, $accessor)) {
            return null;
        }

        $value = $model->{$accessor}();

        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }
}
