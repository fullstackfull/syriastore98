<?php

namespace App\Services\Payments\Refunds;

use Midtrans\Config;
use Midtrans\Transaction;

/**
 * THE REAL MIDTRANS CONVERSATION — the ONE class in this rail that names Midtrans's SDK.
 * =================================================================================================
 *
 * Bound to {@see MidtransRefundApi} in `AppServiceProvider` and never bound in a test.
 * `MidtransGatewayRefundTest` asserts, over comment-stripped source, that `Midtrans\` appears in
 * this file and in NO other file of the rail — the same census the first five rails carry, for the
 * reason CLAUDE.md §3 records: a provider call written into the driver would reach
 * `api.sandbox.midtrans.com` from a test run, and on this rail the call it would reach is a
 * `refund`.
 *
 * **EVERY FIELD BELOW COMES FROM THIS REPOSITORY, NOT FROM MEMORY.** `Transaction::status()` and
 * `Transaction::refund($id, $params)` are the installed `Midtrans/Transaction.php`; the static
 * `Config::$serverKey` and `Config::$isProduction` are `Midtrans/Config.php`; the Basic-auth header
 * and the throw-on-`4xx` behaviour are `Midtrans/ApiRequestor.php`; and the sandbox environment is
 * the one `PaymentService::processMidtrans()` already charges in, with that handler as the authority
 * for why.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE CONFIG IS WHOLLY STATIC, SO THE KEY IS SET PER CALL — THE TENANCY CONTROL OF THIS RAIL
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Xendit let its rail build a FRESH `Configuration` per call and touch no static. Midtrans gives no
 * such option: `Config::$serverKey` and `Config::$isProduction` are plain public statics
 * (`private static` is not even used — measured in `Midtrans/Config.php`), and `Transaction`'s
 * methods read them directly. So the only control available — and the one the charge path uses — is
 * to set them IMMEDIATELY before each provider call, from the credential passed in, and never from
 * anything ambient. There is no `singleton` to avoid here because there is no object to hold a key;
 * the hazard is instead a key left set from a previous call, which is why {@see configure()} writes
 * the key on every call rather than assuming a prior one. The tenancy guarantee is that the key
 * comes from the capture's own store, resolved by {@see MidtransRefundDriver} from
 * `order_gateway_references`, and is written here with nothing read from `getCurrentStore()` or any
 * session.
 *
 * `isProduction = false` on every call, to MATCH THE CHARGE. `PaymentService::processMidtrans()`
 * sets it `false` unconditionally, so the capture was taken on the sandbox server; a refund that
 * defaulted or chose production would be accepted by the server that never took the money. See
 * {@see MidtransRefundApi} on why the environment is not a separate credential here.
 *
 * NOTHING HERE DECIDES ANYTHING. Every method flattens Midtrans's answer and returns; which answers
 * mean what is {@see MidtransRefundDriver}'s, where it can be tested.
 */
class MidtransSdkRefundApi implements MidtransRefundApi
{
    /**
     * The one `reason` this rail sends with a refund.
     *
     * Midtrans accepts a free-text `reason`; a merchant refund through `OrderRefundController` is a
     * customer asking for their money back, so this is the true one — and the merchant's own
     * free-text reason on `order_refunds` is deliberately NOT forwarded, because it is
     * merchant-authored text going to a third party.
     */
    public const REASON = 'Customer refund';

    /** @param  array{server_key: string}  $credentials */
    public function capture(array $credentials, string $orderId): array
    {
        $this->configure($credentials);

        /* THROWS FOR AN UNKNOWN TRANSACTION. `ApiRequestor` raises on any `4xx`, so a `404` for an
           order id Midtrans does not know arrives as an exception and {@see MidtransRefundDriver}
           reports it `UNAVAILABLE` through its own try/catch. `found` is still computed from the
           answer rather than hard-coded true, the same shape the other rails' seams use, so a future
           client that returned null instead of throwing would walk into the `found` refusal rather
           than past every amount check. */
        $response = Transaction::status($orderId);

        return [
            'found' => ! empty($response),
            'status' => $this->text($response, 'transaction_status'),
            'amount' => $this->money($response, 'gross_amount'),
            'currency' => $this->text($response, 'currency'),
            /* `refund_amount` is present only once a refund exists; its absence is read as "nothing
               refunded yet" by the driver for a non-refund status, and as "could not be established"
               for a `partial_refund` — see {@see MidtransRefundApi} and the driver. */
            'refunded' => $this->money($response, 'refund_amount'),
        ];
    }

    /** @param  array{server_key: string}  $credentials */
    public function refund(
        array $credentials,
        string $orderId,
        string $amount,
        string $refundKey
    ): array {
        $this->configure($credentials);

        try {
            $response = Transaction::refund($orderId, [
                /* MIDTRANS'S IDEMPOTENCY MECHANISM. The SDK's own docblock: "The same refund id
                   cannot be reused again." The key is the executor's, derived from the refund row
                   and its order — nothing from request input. */
                'refund_key' => $refundKey,
                /* MIDTRANS AMOUNTS ARE INTEGERS (the charge sends `ceil($cartlist_final_price)`), so
                   the major-unit figure the driver computed is cast here. For IDR — the currency the
                   midtrans charge path uses — this is lossless, IDR having no sub-unit. */
                'amount' => (int) round((float) $amount),
                'reason' => self::REASON,
            ]);
        } catch (\Throwable $midtransRefused) {
            /*
             * A `4xx` IS A DEFINITE PROVIDER REFUSAL, NOT A TRANSPORT FAILURE. `ApiRequestor` throws
             * with the status code as the exception's own code, and Midtrans's refund-refusal codes
             * are `412` ("cannot modify the status of the transaction") and `414` ("refund request
             * is rejected"). Flattening these to a `refused` answer lets the driver report REJECTED —
             * a definite no — rather than the UNAVAILABLE a re-throw becomes. A `5xx` or a transport
             * error is re-thrown, because then the money may or may not have moved and only the
             * driver's try/catch can turn that into the honest UNAVAILABLE.
             *
             * THE EXCEPTION MESSAGE IS NOT CARRIED OUT. It embeds the raw API response, which can
             * hold request fragments; only the status code — the actionable part — is returned, and
             * {@see MidtransRefundDriver} keeps even that out of a reason it does not need.
             */
            $code = $midtransRefused->getCode();

            if (is_int($code) && $code >= 400 && $code < 500) {
                return [
                    'accepted' => false,
                    'refused' => true,
                    'status_code' => (string) $code,
                    'reference' => null,
                ];
            }

            throw $midtransRefused;
        }

        $statusCode = $this->text($response, 'status_code');

        return [
            /* `200` IS MIDTRANS'S OWN "REFUND REQUEST PROCESSED". Anything else that still returned
               (did not throw) is not an acceptance, so `accepted` is keyed on it rather than on the
               mere absence of an exception. */
            'accepted' => $statusCode === '200',
            'refused' => false,
            'status_code' => $statusCode,
            /* THE REFUND'S OWN IDENTITY AT MIDTRANS. Midtrans echoes the `refund_key` and keys the
               refund by it, so it is both the provider's handle on this refund and unique per
               distinct refund instruction (the executor's key includes the amount) — which is what
               the in-flight entitlement guard needs to tell two partial refunds apart. It falls back
               to the key this rail sent, which is the same value, and then to the transaction id. */
            'reference' => $this->text($response, 'refund_key')
                ?? ($refundKey !== '' ? $refundKey : $this->text($response, 'transaction_id')),
        ];
    }

    /**
     * Set the per-call credential and the sandbox environment on Midtrans's static config.
     *
     * WRITTEN ON EVERY CALL, never assumed from a previous one — see the class note on why the
     * static config is the whole tenancy surface of this rail.
     *
     * @param  array{server_key: string}  $credentials
     */
    private function configure(array $credentials): void
    {
        Config::$serverKey = (string) ($credentials['server_key'] ?? '');
        /* SANDBOX, TO MATCH THE CHARGE. `PaymentService::processMidtrans()` sets this false
           unconditionally, so the capture is on the sandbox server and the refund must be too. */
        Config::$isProduction = false;
    }

    /**
     * A string property of Midtrans's raw answer, or null — never `''`, so the driver's "named
     * nothing" branches are reachable.
     *
     * Midtrans returns a decoded `stdClass`, not a typed model, so this reads a PROPERTY rather than
     * calling an accessor. Defensive because this is the boundary between a thin generated client
     * and this platform: a field that disappears must produce a null the driver refuses on, not a
     * fatal error inside a refund.
     *
     * @param  mixed  $model
     */
    private function text($model, string $property): ?string
    {
        if (! is_object($model) || ! isset($model->{$property})) {
            return null;
        }

        $value = $model->{$property};

        if ($value === null || ! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        return (string) $value;
    }

    /**
     * A numeric property as a major-unit decimal string, or null.
     *
     * `number_format` with an explicit `.` and no thousands separator: `"1,070.00"` is not a number
     * to any payment API, and this value is compared and sent.
     *
     * @param  mixed  $model
     */
    private function money($model, string $property): ?string
    {
        if (! is_object($model) || ! isset($model->{$property})) {
            return null;
        }

        $value = $model->{$property};

        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }
}
