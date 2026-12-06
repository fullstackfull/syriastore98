<?php

namespace App\Services\Payments\Refunds;

use Braintree\Configuration;
use Braintree\Gateway;

/**
 * {@see BraintreeRefundApi} against the installed `braintree/braintree_php` — and nothing else.
 *
 * THIS CLASS CONTAINS NO POLICY. Which instrument to use, how much, in which currency and what to
 * make of the answer all belong to {@see BraintreeRefundDriver}; this is the only place in the
 * Braintree rail that touches the network, and keeping it this thin is what makes the policy
 * testable without egress. `BraintreeGatewayRefundTest` asserts by a comment-stripped source
 * census that this is the ONLY class in the rail that names the SDK.
 *
 * A GATEWAY PER CALL, BUILT FROM THE CREDENTIALS THE CALLER PASSED. Multi-tenant: every store has
 * its own Braintree merchant account. `Braintree\Configuration` also has static setters that the
 * SDK's own `Transaction::refund()` facade reads from a PROCESS-GLOBAL configuration — on a queue
 * worker or an Octane process that outlives one request, that is the shape in which one merchant's
 * refund goes out on another merchant's account. A `Gateway` instance takes its configuration by
 * constructor, so the credential cannot leak across tenants here; the existing payment handlers
 * already use this form and this follows them.
 *
 * THE ANSWER IS FLATTENED INTO THE SEAM'S ARRAYS AND READ DEFENSIVELY. `Braintree\Transaction` is
 * an attribute-bag object whose fields come from the API response, so a field this rail does not
 * find is reported ABSENT rather than defaulted — the driver then refuses rather than acting on a
 * zero it invented.
 */
class BraintreeSdkRefundApi implements BraintreeRefundApi
{
    public function capture(array $credentials, string $transactionId): array
    {
        $transaction = $this->gateway($credentials)->transaction()->find($transactionId);

        return [
            'found' => ! empty($transaction),
            'status' => isset($transaction->status) ? (string) $transaction->status : null,
            'amount' => isset($transaction->amount) ? (string) $transaction->amount : null,
            'currency' => isset($transaction->currencyIsoCode)
                ? (string) $transaction->currencyIsoCode
                : null,
        ];
    }

    public function refund(array $credentials, string $transactionId, string $amount): array
    {
        return $this->answer(
            $this->gateway($credentials)->transaction()->refund($transactionId, $amount)
        );
    }

    public function void(array $credentials, string $transactionId): array
    {
        return $this->answer(
            $this->gateway($credentials)->transaction()->void($transactionId)
        );
    }

    /**
     * One shape for both instruments, because the driver's decision does not depend on which one
     * produced it — only on what the provider said.
     *
     * `Braintree\Result\Successful` carries `->transaction`; `Braintree\Result\Error` carries
     * `->errors` (a collection whose `deepAll()` yields `Braintree\Error\Validation` objects with
     * `code` and `message`) and a top-level `->message`. The FIRST validation code is taken because
     * the driver's branch on `91506`/`91574` needs one code, and the message is kept whole for the
     * log.
     *
     * @param  mixed  $result
     * @return array{success: bool, id: ?string, status: ?string, amount: ?string, currency: ?string, error_code: ?string, message: ?string}
     */
    private function answer($result): array
    {
        $success = ! empty($result->success);
        $transaction = $result->transaction ?? null;

        $errorCode = null;

        if (! $success && isset($result->errors) && is_object($result->errors)
            && method_exists($result->errors, 'deepAll')
        ) {
            foreach ($result->errors->deepAll() as $validation) {
                $code = $validation->code ?? null;

                if ($code !== null && (string) $code !== '') {
                    $errorCode = (string) $code;

                    break;
                }
            }
        }

        return [
            'success' => $success,
            'id' => isset($transaction->id) ? (string) $transaction->id : null,
            'status' => isset($transaction->status) ? (string) $transaction->status : null,
            'amount' => isset($transaction->amount) ? (string) $transaction->amount : null,
            'currency' => isset($transaction->currencyIsoCode)
                ? (string) $transaction->currencyIsoCode
                : null,
            'error_code' => $errorCode,
            'message' => isset($result->message) ? (string) $result->message : null,
        ];
    }

    /**
     * @param  array{environment: string, merchant_id: string, public_key: string, private_key: string}  $credentials
     */
    private function gateway(array $credentials): Gateway
    {
        return new Gateway(new Configuration([
            'environment' => $credentials['environment'] ?? 'sandbox',
            'merchantId' => $credentials['merchant_id'] ?? '',
            'publicKey' => $credentials['public_key'] ?? '',
            'privateKey' => $credentials['private_key'] ?? '',
        ]));
    }
}
