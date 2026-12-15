<?php

namespace App\Rules;

use App\Support\Commerce\RelayChannel;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A `payment_type` NAMING A RELAY CHANNEL THE STORE DOES NOT OFFER IS NOT A PAYABLE CHECKOUT.
 * =================================================================================================
 * `GAP-389` / `P04-FIN`, **doors 2 AND 4**. Owner-authorised 2026-11-30.
 *
 * THIS RULE GATES TWO ORDER WRITERS, and the second one is the storefront API's own STOCK path.
 * It was written for `ordersave()` alone and the narrative below is still in those terms; door 4
 * (`place_order()`) was closed on 2026-12-01 by putting this same object on that handler's
 * existing `payment_type` line. An independent review asked for this correction, because a
 * reader changing this rule would otherwise not learn from it that `place_order()` depends on
 * it -- and door 4 refuses ABOVE `decrementStockOrFail()`, so weakening this rule reopens a
 * stock loss and not only a money one.
 *
 * WHERE THIS GOES AND WHY IT IS A RULE OBJECT RATHER THAN A REFUSAL BLOCK.
 * `Api\ApiController::ordersave()`'s rule for this field is a bare `required` with no `in:`, and the
 * handler gates on `resolveStoreCustomer($store)` — so a GENUINE signed-in shopper of that store
 * could name `whatsapp`, which `PaymentVerificationService::OFFLINE_PAYMENT_TYPES` settles at once,
 * and obtain a `Paid` order that credited the merchant's wallet for a channel nobody had switched
 * on. Same root cause as the relay writer's: `payment_type` was never checked against the store.
 *
 * It is attached to the existing rule array as ONE expression on ONE line, and that is deliberate
 * rather than stylistic. `app/Http/Controllers/Api/ApiController.php` is named by two of the four
 * `file:line` inventories in this repository and its own source cites `:10743` and `:10792` in a
 * comment kept to a single line for exactly this reason; an inserted refusal block would have moved
 * six observability rows and three citations for no behavioural gain. The decision is one line in
 * the handler and the reasoning is here.
 *
 * NOT IMPLICIT, AND IT DOES NOT NEED TO BE. An absent or empty `payment_type` is already refused by
 * the `required` beside it, so this rule is only reached for a value the caller actually sent.
 *
 * SCOPED TO THE TWO RELAY SPELLINGS, AND NOTHING ELSE. `RelayChannel::canonicalise()` answers null
 * for every other value and the rule then passes — so `cod`, `bank_transfer` and every gateway
 * spelling in `PaymentController::getValidPaymentTypes()` behave precisely as before. Widening this
 * into a general allowlist would refuse live payment methods on stores that have them switched on,
 * which is a far larger business change than the one authorised.
 * `RelayChannelOrderGateTest` pins the narrowness in the direction that matters, by driving an
 * ordinary `cod` checkout on a store with no settings rows at all.
 *
 * THE REFUSAL IS THE HANDLER'S OWN ENVELOPE. The message reaches the client through
 * `$messages->first()` and `ApiResponser::error()`, i.e. HTTP **200** with `{status: 0}` — never a
 * 401 and never a 403. The shipped admin Flutter app force-logs-out on any 401, so a new 401 on a
 * path a client calls is a user-visible regression; this rule cannot produce one.
 *
 * @see \App\Support\Commerce\RelayChannel
 * @see \App\Http\Controllers\Api\ApiController::ordersave()
 * @see \App\Http\Controllers\Api\ApiController::place_order()
 */
class StoreOffersRelayChannel implements ValidationRule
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
        $channel = RelayChannel::canonicalise($value);

        if ($channel === null) {
            return;
        }

        if (! RelayChannel::isEnabledFor($channel, $this->storeId)) {
            $fail(RelayChannel::DISABLED_REFUSAL);
        }
    }
}
