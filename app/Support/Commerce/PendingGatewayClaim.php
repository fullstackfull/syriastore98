<?php

namespace App\Support\Commerce;

/**
 * `P01-D2` — THE DURABLE GATEWAY-RETURN CLAIM TAKEN BY THIS REQUEST, WAITING FOR ITS ORDER.
 * =================================================================================================
 *
 * `GatewayReference::claim()` has to run BEFORE the order is written — a claim taken afterwards
 * protects nothing, because the replay it exists to refuse has already moved the stock and written
 * the row. `GatewayReference::bind()` has to run AFTER, because only then does an order id exist.
 * So the triple the claim was keyed on has to survive from one to the other, and this is the only
 * thing that carries it.
 *
 * WHY A CONTAINER SINGLETON AND NOT A RETURN VALUE THREADED THROUGH THE HANDLERS
 * -------------------------------------------------------------------------------------------------
 * The alternative is a `bind(...)` call after every order write in all seven gateway-return
 * handlers. Two of those methods are over 1,300 lines with several write branches each, and the
 * census's own history is a record of what that costs: the previous replay census reported a
 * writer as guarded *because its sibling method in the same file claimed*, and a reference import
 * in `PayUPaymentController` protects nothing because the method never calls the trait. A control
 * that must be remembered at every branch is a control that will be missed at one.
 *
 * `OrderObserver::created()` is the one place EVERY order write passes through — storefront,
 * gateway return, merchant form, till and both API writers. Binding there cannot miss a branch.
 *
 * IT IS SCOPED TO THE REQUEST, WHICH IS WHAT MAKES IT SAFE TO READ FROM A GLOBAL OBSERVER. The
 * binding is registered only by `GuardsGatewayReturn::claimGatewayReturn()`, so in a merchant-form
 * or till request there is nothing here and the observer does nothing. A worker process is the one
 * place a singleton could leak between units of work, and `take()` is single-use for exactly that
 * reason: once a claim has been bound it is gone, so a second order in the same request — or a
 * later job on the same worker — cannot inherit it.
 *
 * WHAT IT DELIBERATELY DOES NOT HOLD. No amount, no capture state, no payment status, no order
 * totals. Owner decision **D-29.4** reserves all of those, and a holder that carried them would
 * invite a future edit to act on them. It holds the three columns of the unique key and nothing
 * else.
 */
final class PendingGatewayClaim
{
    /** @var array{store_id: int, gateway: string, references: array<int, string>}|null */
    private ?array $claim = null;

    /**
     * Remember the durable claim this request took, so the order write can bind it.
     *
     * Called ONLY with the identities `GatewayReference::claimState()` answered `CLAIM_RECORDED`
     * for — i.e. rows that really exist. The three `UNPROTECTED_*` outcomes wrote no row, so there
     * is nothing to bind and registering them would have the observer bind a reference that is not
     * there.
     *
     * A LIST, since `B2`: every identity a return can be known by is claimed, because no single
     * row covers all three replay shapes (the call site in `GuardsGatewayReturn` measures why).
     * `order_id` carries only a plain index, so several references may point at one order.
     */
    public function remember(int $storeId, string $gateway, array $references): void
    {
        if ($references === []) {
            return;
        }

        $this->claim = [
            'store_id' => $storeId,
            'gateway' => $gateway,
            'references' => array_values(array_unique($references)),
        ];
    }

    /**
     * Add identities to the claim this request already took, without replacing it.
     *
     * `P04-PAY-01`. `remember()` REPLACES, which is right for the one call site it has -- the claim
     * is taken once, at the top of a return handler, with every identity it has. But one rail parses
     * the provider's reference AFTER that point: `AuthorizeNetPaymnetController::`
     * `getOrderPaymentStatus()` builds and sends the authCaptureTransaction itself, so
     * `$tresponse->getTransId()` does not exist until roughly a thousand lines below the claim.
     * Until this method existed, recording it meant calling `remember()` again and DROPPING the
     * nonce identity's binding -- a silent regression in the control, in the act of strengthening
     * it.
     *
     * SAME STORE AND SAME GATEWAY ONLY. A claim for a different pair is not this payment, and
     * merging across either would bind one capture's reference to another's order. With no claim
     * waiting it starts one, which is the case where the durable layer recorded nothing (the three
     * `UNPROTECTED_*` outcomes) and a later-parsed reference is the only identity there is.
     *
     * STILL ONLY IDENTITIES THAT REALLY EXIST, per `remember()`: call it with the references
     * `GatewayReference::claimState()` answered `CLAIM_RECORDED` for and no others, or the observer
     * binds a row that is not there.
     */
    public function alsoRemember(int $storeId, string $gateway, array $references): void
    {
        if ($references === []) {
            return;
        }

        if ($this->claim === null) {
            $this->remember($storeId, $gateway, $references);

            return;
        }

        if ($this->claim['store_id'] !== $storeId || $this->claim['gateway'] !== $gateway) {
            return;
        }

        $this->claim['references'] = array_values(array_unique(
            array_merge($this->claim['references'], $references)
        ));
    }

    /**
     * The claim, once, or null.
     *
     * SINGLE-USE BY CONSTRUCTION. A gateway return that wrote two orders — a basket split across
     * stores would be the shape — binds the capture to the FIRST, which is a choice and is stated
     * here rather than left to be discovered: the unique key allows exactly one `order_id` per
     * reference, so binding "all of them" is not available, and binding the LAST would make the
     * answer depend on write order. The remaining orders are reachable from the first by their own
     * records; the capture points at one of them, which is what the column can say.
     *
     * @return array{store_id: int, gateway: string, references: array<int, string>}|null
     */
    public function take(): ?array
    {
        $claim = $this->claim;
        $this->claim = null;

        return $claim;
    }

    /** Is a claim waiting? A read that does not consume, for tests and for diagnostics. */
    public function pending(): bool
    {
        return $this->claim !== null;
    }
}
