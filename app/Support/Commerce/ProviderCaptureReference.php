<?php

namespace App\Support\Commerce;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

/**
 * `P04-PAY-01` — THE PROVIDER'S CAPTURE REFERENCE, CARRIED FROM WHERE IT IS PARSED TO WHERE IT IS
 * PERSISTED.
 * =================================================================================================
 *
 * `order_gateway_references` already stores a capture reference and `StoreFinanceController` already
 * shows it to the merchant, so an operator can reconcile a capture against the gateway's own
 * dashboard. `GuardsGatewayReturn::gatewayTransactionIdentity()` fills it for the three labels whose
 * reference arrives ON THE RETURN REQUEST -- khalti's `payload.token`, cinetpay's `cpm_trans_id` and
 * the shared rail's `tap_id`.
 *
 * THIS CLASS EXISTS FOR THE RAILS WHOSE REFERENCE IS PARSED IN A *DIFFERENT* REQUEST. Two were
 * measured, and in both the reference is read by code already in this repository and then dropped:
 *
 *   powertranz  `PowertranzPaymentController::storeGetPowertranzStatus()` reads `$request->SpiToken`
 *               and POSTs it to Powertranz's own payment endpoint, so the value is the identity that
 *               gateway settles against. On approval the handler
 *               `redirect()->route('store.payment.status', $slug)` -- and the reference goes no
 *               further. The order is written by the NEXT request, which claims under the checkout
 *               nonce alone.
 *
 *   senangpay   `SenangPayController::paymentCallback()` reads `$request->transaction_id`. The PLAN
 *               branch of that same method stores it in `plan_orders.txn_id` -- "Upstream recorded
 *               time(), which identifies nothing" -- while the storefront `slug` branch redirected
 *               to `store.payment.status` and dropped the field. (That method's docblock used to
 *               say the storefront branch was "deliberately untouched by all of this"; `P04-PAY-03`
 *               has since applied the return-hash check to it, and the sentence is corrected
 *               there.)
 *
 * WHY THE SESSION AND NOT A ROW. A row written at the parse site would have `order_id` NULL, and
 * `GatewayReference::unreconciled()` IS THE OPERATOR'S REVIEW QUEUE FOR "a capture with no order".
 * `PendingGatewayClaim` is the thing that carries a claim to its order, and it is REQUEST-SCOPED by
 * construction -- deliberately, so a worker cannot leak one unit of work into the next -- so it
 * cannot reach across a redirect. Writing the row early and leaving nothing to bind it would put a
 * successful payment in a queue that means "money moved and no order exists", which is a false
 * entry in the one place an operator looks for real ones. Carrying the value in the checkout state
 * the next request already reads means the existing claim records it AND
 * `OrderObserver::created()` binds it, with no new row shape and no migration.
 *
 * THE VALUE IS NOT BOUNDED HERE, AND THAT IS DELIBERATE RATHER THAN AN OMISSION.
 * `GuardsGatewayReturn::boundedDurableReference()` is the single home of the `varchar(191)` rule --
 * `F9`: truncation collides two distinct references and refuses a legitimate payment, while an
 * over-length insert raises a non-`23000` `QueryException` that classifies as
 * `CLAIM_UNPROTECTED_STORE_FAULT` and FAILS OPEN -- and it is applied where this value becomes a
 * claim candidate. A second copy of that rule here is the duplicated-decision hazard this project
 * records repeatedly, and the first copy is covered by a source-keyed mutation harness, so copying
 * it would also create a second thing to keep in step.
 *
 * NOTHING HERE DECIDES WHETHER A PAYMENT IS ACCEPTED. It writes one string into the checkout state
 * the server already owns. A rail that does not call it behaves exactly as before.
 */
final class ProviderCaptureReference
{
    /**
     * The key the reference travels under inside the stored checkout state.
     *
     * Prefixed `ss_` like the rest of this project's own additions to that array, so it cannot
     * collide with a field the storefront checkout form posts.
     */
    public const STATE_KEY = 'ss_provider_capture_reference';

    /** The session key the storefront checkout state lives under; see `storedCheckoutState()`. */
    public const DEFAULT_SESSION_KEY = 'request_data';

    /**
     * Put the provider's reference into the stored checkout state, for the next request to claim.
     *
     * RETURNS WHETHER IT WAS STORED, so a caller can be tested without reading the session, and so
     * a silent no-op is distinguishable from a store.
     *
     * IT NEVER CREATES A CHECKOUT STATE. If the session holds none, there is nothing to attach the
     * reference to and the next request will refuse anyway (`storedCheckoutState()` returning null
     * is the "the checkout state is the server's, or there is no order" refusal) -- so inventing a
     * one-key state here could only produce an array that looks like a checkout and is not one.
     */
    public static function rememberInCheckoutState(
        $reference,
        string $gateway,
        string $sessionKey = self::DEFAULT_SESSION_KEY
    ): bool {
        $usable = self::usable($reference);

        if ($usable === null) {
            return false;
        }

        $state = Session::get($sessionKey);

        if (! is_array($state) || $state === []) {
            /*
             * Logged, not silent: a parse site that stores nothing is indistinguishable from one
             * that was never reached, and the whole point of this class is that the reference used
             * to vanish without a word.
             */
            Log::warning('Provider capture reference not carried: no checkout state to attach it to.', [
                'gateway' => $gateway,
                'session_key' => $sessionKey,
                'reason' => 'P04-PAY-01. The reference is parsed in this request and the order is '
                    . 'written by the next one, which reads this state. With no state the next '
                    . 'request refuses the return anyway, so nothing is lost by not storing it.',
            ]);

            return false;
        }

        $state[self::STATE_KEY] = $usable;

        Session::put($sessionKey, $state);

        return true;
    }

    /**
     * The reference a previous request left in the checkout state, or null.
     *
     * READS THE STATE, NEVER THE REQUEST. The whole class is about a value the SERVER parsed from a
     * provider in an earlier request; a caller-supplied key of the same name would be a reference
     * the shopper chose, which is the shape `GuardsGatewayReturn` exists to refuse.
     *
     * @param  array<string, mixed>  $state
     */
    public static function fromCheckoutState(array $state): ?string
    {
        return self::usable($state[self::STATE_KEY] ?? null);
    }

    /**
     * The value as a non-empty scalar string, or null.
     *
     * `is_string`/`is_int` for the same reason `gatewayTransactionIdentity()` tests them: an array
     * is a delivery no gateway makes, and `(string) []` is a warning plus `"Array"` -- a value that
     * would then key a claim for every such payment at once.
     */
    private static function usable($reference): ?string
    {
        if (! is_string($reference) && ! is_int($reference)) {
            return null;
        }

        $reference = trim((string) $reference);

        return $reference === '' ? null : $reference;
    }
}
