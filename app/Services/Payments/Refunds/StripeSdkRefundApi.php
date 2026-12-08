<?php

namespace App\Services\Payments\Refunds;

use Stripe\StripeClient;

/**
 * {@see StripeRefundApi} against the installed `stripe/stripe-php` — and nothing else.
 *
 * THIS CLASS CONTAINS NO POLICY. Every decision about whether to refund, how much, in which
 * currency and what to make of the answer belongs to {@see StripeRefundDriver}; this is the only
 * place in the rail that touches the network, and keeping it this thin is what makes the policy
 * testable without egress.
 *
 * A CLIENT PER CALL, KEYED ON THE SECRET THE CALLER PASSED. Multi-tenant: every store has its own
 * Stripe account, and `\Stripe\Stripe::setApiKey()` — which is what the charging path uses — sets a
 * PROCESS-GLOBAL key. On a queue worker or an Octane process that outlives one request, a global
 * key is the shape in which one merchant's refund goes out on another merchant's account.
 * `StripeClient` takes the key per instance, so the credential cannot leak across tenants here.
 *
 * `payment_intent` IS READ AS A STRING AND AS AN OBJECT. Stripe returns the id by default and an
 * expanded object when asked; the field is not expanded here, but a future expansion elsewhere
 * must not silently produce the string `"Stripe\\PaymentIntent"` as a refund target.
 */
class StripeSdkRefundApi implements StripeRefundApi
{
    public function capture(string $secretKey, string $checkoutSessionId): array
    {
        $session = $this->client($secretKey)->checkout->sessions->retrieve($checkoutSessionId, []);

        $paymentIntent = $session->payment_intent ?? null;

        if (is_object($paymentIntent)) {
            $paymentIntent = $paymentIntent->id ?? null;
        }

        return [
            'payment_intent' => is_string($paymentIntent) ? $paymentIntent : null,
            'payment_status' => isset($session->payment_status) ? (string) $session->payment_status : null,
            'amount_total' => isset($session->amount_total) ? (int) $session->amount_total : null,
            'currency' => isset($session->currency) ? (string) $session->currency : null,
        ];
    }

    public function refund(
        string $secretKey,
        string $paymentIntentId,
        int $amountInMinorUnits,
        string $idempotencyKey
    ): array {
        $refund = $this->client($secretKey)->refunds->create(
            [
                'payment_intent' => $paymentIntentId,
                'amount' => $amountInMinorUnits,
            ],
            /* Stripe's own idempotency, per `RefundDriver` rule 2. The key is derived from the
               refund row and its order, so a retry, a double click and a replayed POST are ONE
               refund at the provider rather than one guarded by this server's own memory. */
            ['idempotency_key' => $idempotencyKey]
        );

        return [
            'id' => isset($refund->id) ? (string) $refund->id : null,
            'status' => isset($refund->status) ? (string) $refund->status : null,
            'amount' => isset($refund->amount) ? (int) $refund->amount : null,
            'currency' => isset($refund->currency) ? (string) $refund->currency : null,
        ];
    }

    private function client(string $secretKey): StripeClient
    {
        return new StripeClient($secretKey);
    }
}
