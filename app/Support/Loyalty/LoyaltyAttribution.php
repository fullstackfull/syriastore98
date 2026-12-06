<?php

namespace App\Support\Loyalty;

/**
 * `MKT-005` — WHAT CAUSED THE NEXT BALANCE MOVEMENT. A ONE-SHOT, CUSTOMER-KEYED NOTE.
 * =================================================================================================
 *
 * {@see \App\Observers\CustomerLoyaltyPointObserver} is handed a `Customer` and nothing else. It can
 * see with certainty *that* a balance moved and *by how much* — but not *why*. For a dispute ("my
 * points went from 500 to 10") the cause is most of the answer, so {@see \App\Listeners\RecordLoyaltyPointAttribution}
 * leaves a note here when an order is about to move a balance, and the observer claims it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE NOTE AND NOT A WIDER EVENT
 * -------------------------------------------------------------------------------------------------
 *
 * The write is inside a VENDORED listener this project may not edit, and a first-party listener on
 * the same event runs STRICTLY EARLIER (module providers are brought in from `app->booted()`; see
 * `NormaliseRewardRedemptionFlag`'s docblock, where that ordering is measured). So "before" is the
 * only place first-party code can stand, and a note left for the write that follows is the only
 * shape available. The alternative — re-deriving the award figure from the order and the settings —
 * is the *"second copy of a decision the host already makes elsewhere"* the project skill forbids,
 * and it would drift the first time upstream changed a rounding.
 *
 * -------------------------------------------------------------------------------------------------
 * ITS TWO SAFETY PROPERTIES, BOTH DRIVEN BY TESTS
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **KEYED ON THE CUSTOMER.** A note left for customer A can never be applied to customer B's
 *    movement. Mis-naming the cause of a money-adjacent movement is worse than naming none, and a
 *    single "current attribution" slot would do exactly that the moment two customers were written
 *    in one request.
 * 2. **CLAIMED ONCE.** {@see self::claimFor()} returns and FORGETS, so one order's note cannot stick
 *    to every later movement in the request. A note nobody claims — the ordinary case when the
 *    vendored module is not installed, so no balance moves at all — simply dies with the request.
 *
 * REQUEST-SCOPED BY BEING A CONTAINER SINGLETON, bound in `AppServiceProvider::register()`. Not
 * static state: a static would persist across tests in one process and across queued jobs in one
 * worker, which is the memoised-binding pollution `systematic-debugging`'s root-cause notes name for
 * this codebase.
 *
 * @see \App\Listeners\RecordLoyaltyPointAttribution
 */
final class LoyaltyAttribution
{
    /** @var array<int, array{order_id: int|null, redemption_claimed: bool, source: string, reason: string|null, kind: string|null}> */
    private array $notes = [];

    /**
     * Note that something is about to move this customer's balance.
     *
     * IDEMPOTENT. `NormaliseRewardRedemptionFlag` records that its own listener is registered twice
     * — once explicitly and once by Laravel's event discovery over `app/Listeners`, which CLAUDE.md
     * names as a measured source of double registration. Writing the same note twice must therefore
     * be indistinguishable from writing it once, and it is: the second write replaces the first with
     * identical content.
     */
    public function attribute(
        int $customerId,
        ?int $orderId,
        bool $redemptionClaimed,
        string $source,
        ?string $reason = null,
        ?string $kind = null,
    ): void {
        if ($customerId <= 0) {
            return;
        }

        $this->notes[$customerId] = [
            'order_id' => ($orderId !== null && $orderId > 0) ? $orderId : null,
            'redemption_claimed' => $redemptionClaimed,
            'source' => $source,
            /*
             * `MKT-006` — WHY THE BALANCE MOVED, IN WORDS, AND OPTIONAL SO NOTHING ELSE CHANGES.
             *
             * `reward_club_points` records what was awarded and `audit_logs` records a reversal's
             * figures, but the ledger row itself said only that a balance fell. A reversal and a
             * redemption are both a negative movement attributed to an order, and a merchant
             * reading one row could not tell them apart.
             *
             * `null` for every caller that does not pass one -- the earn and redeem path
             * (`RecordLoyaltyPointAttribution`) leaves it unset and its ledger rows are unchanged,
             * which is what keeps this additive rather than a reshaping of an existing log.
             */
            'reason' => ($reason === null || trim($reason) === '') ? null : $reason,
            /*
             * `MKT-006` — A KIND HINT, WHICH THE OBSERVER MAY REFUSE, AND THAT IS THE WHOLE DESIGN.
             *
             * The ledger's standing invariant is that the kind comes from the DELTA the observer
             * actually saw, never from what a writer claims — which is why `redemption_claimed`
             * exists as a separate column rather than as a kind. This does not weaken that: it is a
             * hint the observer accepts only when its SIGN agrees with the movement it observed, so
             * a writer can say *which kind of decrease this is* and cannot say that a decrease was
             * an increase.
             *
             * It exists because `reverse` and `redeem` are indistinguishable from the delta alone:
             * both are a negative movement attributed to an order. No other caller passes one, and
             * `null` means "read the kind from the delta" exactly as before.
             */
            'kind' => (is_string($kind) && in_array($kind, LoyaltyLedger::KINDS, true)) ? $kind : null,
        ];
    }

    /**
     * Take this customer's note, if there is one, and forget it.
     *
     * @return array{order_id: int|null, redemption_claimed: bool, source: string, reason: string|null, kind: string|null}|null
     */
    public function claimFor(int $customerId): ?array
    {
        $note = $this->notes[$customerId] ?? null;

        unset($this->notes[$customerId]);

        return $note;
    }

    /**
     * Look without taking.
     *
     * Exists for PREMISE ASSERTIONS. A test that drives the event and then asserts on the ledger row
     * cannot tell "the listener ran and the attribution was applied" from "the listener never ran and
     * the unattributed path was measured" — both give a row. CLAUDE.md records that family of false
     * reading repeatedly, so the observer suite asserts the note exists *before* provoking the
     * movement.
     *
     * @return array{order_id: int|null, redemption_claimed: bool, source: string, reason: string|null, kind: string|null}|null
     */
    public function peekFor(int $customerId): ?array
    {
        return $this->notes[$customerId] ?? null;
    }
}
