<?php

namespace App\Rules;

use App\Support\Commerce\OfferedPaymentRail;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A `payment_type` NAMING A REFUND RAIL THE STORE DOES NOT OFFER IS NOT A PAYABLE CHECKOUT.
 * =================================================================================================
 * `GAP-1116` / `P04-RET-005`. The twin of {@see StoreOffersRelayChannel}, one axis further out: that
 * rule judges the two relay spellings against the store, this one judges the payment types
 * `App\Services\Payments\Refunds\RefundDriverRegistry` can actually serve.
 *
 * WHY IT MATTERS AT A WRITE AND NOT AT A READ. `RefundDriverRegistry::for()` keys on
 * `orders.payment_type`, so that column selects WHICH PROVIDER'S API a refund is sent to. Both
 * storefront API order writers assigned it straight from the request body
 * (`$order->payment_type = $request->payment_type;`), so the selection was the shopper's. Measured
 * on this tree before the fix: `POST api/{slug}/place-order` with `payment_type=stripe` stored
 * `'stripe'` and `RefundDriverRegistry::for()` then answered `StripeRefundDriver`; `MoLLiE`
 * answered `MollieRefundDriver`, the registry lower-casing its key.
 *
 * WHAT IT REFUSES, AND WHAT IT DELIBERATELY LEAVES ALONE, is {@see OfferedPaymentRail}'s subject
 * and is not restated here — including the three measurements that establish these two writers
 * cannot know which rail ran, and therefore that this is a CONSTRAINT rather than a derivation.
 *
 * THE REFUSAL IS THE HANDLER'S OWN ENVELOPE. The message reaches the client through
 * `$messages->first()` and `ApiResponser::error()`, i.e. HTTP **200** with `{status: 0}` — never a
 * 401 and never a 403. The shipped admin Flutter app force-logs-out on any 401, so a new 401 on a
 * path a client calls is a user-visible regression; this rule cannot produce one.
 *
 * IT SITS ON THE VALIDATOR, WHICH ON BOTH WRITERS RUNS ABOVE THE STOCK MOVEMENT — the same
 * position, and the same reason, as `GAP-389`'s door 4.
 *
 * @see \App\Support\Commerce\OfferedPaymentRail
 * @see \App\Http\Controllers\Api\ApiController::place_order()
 * @see \App\Http\Controllers\Api\ApiController::ordersave()
 */
class StoreOffersRefundRail implements ValidationRule
{
    /**
     * @param  mixed  $storeId  the id of the store the ROUTE resolved, never the body's. A tenant
     *                          predicate built from caller-supplied input is not a tenant check —
     *                          it compares the caller's own two values.
     */
    public function __construct(private $storeId)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $refusal = OfferedPaymentRail::refusalFor($value, $this->storeId);

        if ($refusal !== null) {
            $fail($refusal);
        }
    }
}
