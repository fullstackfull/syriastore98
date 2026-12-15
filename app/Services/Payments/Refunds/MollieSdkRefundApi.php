<?php

namespace App\Services\Payments\Refunds;

use Mollie\Api\MollieApiClient;

/**
 * THE REAL MOLLIE CONVERSATION — the ONE class in this rail that names Mollie's SDK.
 * =================================================================================================
 *
 * Bound to {@see MollieRefundApi} in `AppServiceProvider` and never bound in a test.
 * `MollieGatewayRefundTest` asserts, over comment-stripped source, that `MollieApiClient` appears in
 * this file and in NO other file of the rail — the same census the Stripe and Braintree rails carry,
 * for the reason CLAUDE.md §3 records: a provider name written into the driver would reach
 * `api.mollie.com` from a test run.
 *
 * A CLIENT PER CALL, BUILT FROM THE PASSED CREDENTIALS. `MollieApiClient` holds its API key on the
 * instance, so a shared or container-resolved client would carry whichever store's key was set
 * last — a refund drawn from another tenant's Mollie account. Constructing one here from the
 * argument makes that unexpressible, and the cost is one object per refund.
 *
 * THE IDEMPOTENCY KEY IS SET AND THEN RESET. `MollieApiClient::performHttpCall()` calls
 * `resetIdempotencyKey()` after each request, so the key is per-call by the SDK's own design; it is
 * set immediately before the create and nothing else is sent on that client.
 *
 * NOTHING HERE DECIDES ANYTHING. Every method flattens Mollie's answer and returns; which answers
 * mean what is {@see MollieRefundDriver}'s, where it can be tested.
 */
class MollieSdkRefundApi implements MollieRefundApi
{
    /** @param  array{api_key: string}  $credentials */
    public function capture(array $credentials, string $paymentId): array
    {
        $payment = $this->client($credentials)->payments->get($paymentId);

        /* MOLLIE'S OWN FORMATTING IS KEPT AS A STRING. `amount->value` is a decimal string whose
           scale is the currency's; casting it to float and back would invent a scale. */
        /* `! empty()` AND NOT A LITERAL `true`, the same shape as the other two rails' seams: the
           SDK throws `ApiException` for an unknown payment, so the driver's `found` refusal is
           reached through the throw branch in practice -- but a seam that hard-codes its own
           success makes the refusal untestable against the REAL implementation as well as the
           fake, and a future SDK that returns null instead of throwing would walk straight past
           every amount check with an empty capture. */
        return [
            'found' => ! empty($payment),
            'status' => isset($payment->status) ? (string) $payment->status : null,
            'amount' => isset($payment->amount->value) ? (string) $payment->amount->value : null,
            'refunded' => isset($payment->amountRefunded->value)
                ? (string) $payment->amountRefunded->value
                : null,
            'remaining' => isset($payment->amountRemaining->value)
                ? (string) $payment->amountRemaining->value
                : null,
            'currency' => isset($payment->amount->currency) ? (string) $payment->amount->currency : null,
            /* THE PROVIDER'S OWN "can this be refunded at all" -- `amountRemaining !== null`, which
               is exactly what `Payment::canBeRefunded()` tests. Read through the property rather
               than the helper so the fake and the real implementation answer the same shape. */
            'refundable' => isset($payment->amountRemaining),
        ];
    }

    public function refund(
        array $credentials,
        string $paymentId,
        string $amount,
        string $currencyCode,
        string $idempotencyKey
    ): array {
        $client = $this->client($credentials);

        if (trim($idempotencyKey) !== '') {
            $client->setIdempotencyKey(trim($idempotencyKey));
        }

        $refund = $client->paymentRefunds->createForId($paymentId, [
            'amount' => [
                'currency' => strtoupper(trim($currencyCode)),
                'value' => $amount,
            ],
        ]);

        return $this->answer($refund);
    }

    public function cancel(array $credentials, string $paymentId): array
    {
        $payment = $this->client($credentials)->payments->cancel($paymentId);

        return $this->answer($payment);
    }

    /** @param  array{api_key: string}  $credentials */
    private function client(array $credentials): MollieApiClient
    {
        $client = new MollieApiClient();
        $client->setApiKey((string) ($credentials['api_key'] ?? ''));

        return $client;
    }

    /**
     * A Mollie resource flattened to the driver's shape.
     *
     * SUCCESS IS "MOLLIE RETURNED A RESOURCE". The SDK throws `ApiException` for every refusal, so
     * there is no error body to read here: a non-throwing call produced a refund (or a cancelled
     * payment), and `error_code` / `message` stay null. The driver's throw branch is where a
     * refusal is turned into an outcome, and it logs the exception rather than putting its message
     * on a merchant's screen.
     *
     * @param  mixed  $resource
     * @return array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}
     */
    private function answer($resource): array
    {
        return [
            'success' => ! empty($resource) && ! empty($resource->id),
            'id' => isset($resource->id) ? (string) $resource->id : null,
            'status' => isset($resource->status) ? (string) $resource->status : null,
            'amount' => isset($resource->amount->value) ? (string) $resource->amount->value : null,
            'currency' => isset($resource->amount->currency) ? (string) $resource->amount->currency : null,
            'error_code' => null,
            'message' => null,
        ];
    }
}
