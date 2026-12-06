<?php

namespace App\Support\Commerce;

use App\Services\StockHolds;

/**
 * `INV-002` / `INV-004` — DOES A RESERVATION BIND THE SALE GATE? THE VOCABULARY, AND THE DEFAULT
 * PER HOLDER TYPE.
 * ==================================================================================================
 *
 * Plan text: `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` section 04-B — `INV-004`
 * «منع البيع فوق المتاح افتراضياً.» / *prevent selling above available by default* — read with
 * `INV-002`'s reservation clause. The ledger shipped on 2026-12-06 WITHOUT this: holds were
 * recorded, shown and released, and the sale gate did not consult them, so a shopper could buy a
 * unit the merchant had already promised to somebody else.
 *
 * -------------------------------------------------------------------------------------------------
 * WHOSE DECISION THIS IS, AND WHY THIS FILE EXISTS RATHER THAN A QUESTION IN A LEDGER ROW.
 *
 * It was the owner's, and `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s row said so for nine days.
 * It is now DECIDED, twice and consistently:
 *
 *   * `docs/development/AUTONOMOUS-DECISIONS-2026-12-06.md` `D-05` — *"Yes, as a per-store policy.
 *     Default decided by holder type: a hold representing a real customer commitment binds; a
 *     speculative hold does not. Expiry-on-read, where a hold with no expiry reads as expired, is
 *     load-bearing for this decision and must not be weakened."*
 *   * the Phase 04 lane coordinator, 2026-12-06 — *"a hold DOES bind the sale gate, and it must be
 *     configurable per merchant … Default it to binding, because the alternative silently oversells
 *     stock a merchant has already promised."*
 *
 * **THE TWO AGREE ON EVERY HOLDER TYPE A HOLD CAN CARRY TODAY and differ on one that cannot be
 * placed at all**, which is worth stating because a reader meeting both will look for the conflict.
 * `StockHolds::place()` is reached from exactly two doors, `StockHoldController::store()` and
 * `Api\StockHoldApiController::place()`, both merchant-authenticated, and both offer only
 * {@see StockHolds::MERCHANT_HOLDER_TYPES} — `merchant_commitment` and `order_fulfilment`. Both are
 * real customer commitments, so `D-05` and the coordinator's blanket default land on BINDS for
 * both. `cart_line` is where they differ, and it is DECLARED-NOT-PLACED: no code path creates one.
 * So the difference is a statement about a future feature, and this file follows `D-05` because it
 * is the more specific of the two instructions and because the coordinator's own stated ground —
 * *"oversell is a customer-facing failure where the configurable alternative is only a merchant
 * preference"* — does not hold for a basket, which nobody has promised anything.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT BINDING MEANS, EXACTLY, SO THE NEXT READER DOES NOT WIDEN IT.
 *
 * A binding hold is subtracted from the units the SALE GATE will accept — the conditional
 * `UPDATE … WHERE product_stock >= ?` in {@see \App\Services\ProductStockService} — and nowhere
 * else. It does not:
 *
 *   1. **change what the stock column says.** The column remains the recorded figure. A hold is a
 *      claim against it, not a withdrawal from it, which is the whole reason `stock_corrections` has
 *      no `quantity` column and `InventoryQuantities` computes `available` rather than storing it.
 *   2. **apply to a product whose merchant permits backorders.** The binding predicate is added
 *      INSIDE the gate's existing condition, so a product carrying `allow` or `notify_customer`
 *      has no gate to bind: a merchant who has said *"sell past zero"* has already said the larger
 *      thing. Tying binding to a product that refuses oversell keeps one decision in one place.
 *   3. **apply to a post-capture writer.** `$allowOversell` is set by callers that have already
 *      taken the money, and `ProductStockService`'s own docblock records why refusing there would
 *      abandon a paid order rather than protect anything.
 *
 * -------------------------------------------------------------------------------------------------
 * EXPIRY-ON-READ IS PART OF THE DECISION AND NOT AN IMPLEMENTATION DETAIL.
 *
 * `D-05` names it. `StockHolds::activeFor()` requires `released_at IS NULL`, `expires_at IS NOT
 * NULL` and `expires_at > now()`, so a hold with no expiry reads as EXPIRED rather than as
 * eternal. Once a hold can refuse a sale, that posture is what keeps a forgotten hold from making a
 * product permanently unsellable — the failure mode a reservation ledger is otherwise famous for.
 * Relaxing it would turn a bookkeeping slip into lost revenue with no screen that explains it.
 */
final class HoldBindingPolicy
{
    /** The hold is subtracted from what the sale gate will accept. */
    public const BINDS = 'binds';

    /** The hold is recorded and shown, and the gate ignores it. The pre-2026-12-06 behaviour. */
    public const DOES_NOT_BIND = 'does_not_bind';

    /** @var list<string> */
    public const CHOICES = [self::BINDS, self::DOES_NOT_BIND];

    /**
     * THE DEFAULT FOR A HOLDER TYPE, per `D-05`: a real customer commitment binds, a speculative
     * hold does not.
     *
     * An UNRECOGNISED type answers {@see DOES_NOT_BIND}, and that direction is deliberate even
     * though it is the permissive one. A holder type this vocabulary does not know is a row no
     * release path recognises either (`StockHolds::UNKNOWN_HOLDER_TYPE` refuses one at the door, so
     * only a hand-written row can carry one) — and a hold nothing will ever release, subtracted
     * from the gate, makes a product unsellable forever with no screen that explains it. The strict
     * reading is the safer one for the SHOPPER; this one is the safer one for the MERCHANT, and a
     * row that should not exist must not be able to stop their business.
     */
    public static function defaultFor(string $holderType): string
    {
        return match ($holderType) {
            /* A promise to a named customer. The case the coordinator's instruction is about. */
            StockHolds::HOLDER_MERCHANT_COMMITMENT => self::BINDS,
            /* Units on an order the merchant has taken and not yet shipped. */
            StockHolds::HOLDER_ORDER_FULFILMENT => self::BINDS,
            /* An order placed and not paid for. A commitment by the shopper, so it binds — and the
               expiry is what keeps an abandoned one from holding stock, which is `D-05`'s clause. */
            StockHolds::HOLDER_UNPAID_ORDER => self::BINDS,
            /* A basket. `D-05`'s "speculative hold", and the one type where the decision and the
               coordinator's blanket default differ; neither is placeable today. */
            StockHolds::HOLDER_CART_LINE => self::DOES_NOT_BIND,
            default => self::DOES_NOT_BIND,
        };
    }

    /** @return string the recognised choice, or the holder type's default */
    public static function recognised(mixed $posted, string $holderType): string
    {
        return is_string($posted) && in_array($posted, self::CHOICES, true)
            ? $posted
            : self::defaultFor($holderType);
    }

    /**
     * THE MERCHANT-FACING PHRASE — the translation KEY, never the translation.
     *
     * One vocabulary for the screen and for any later payload, which is the rule
     * {@see StockHolds::holderPhrase()} already follows on this surface and for the measured reason
     * recorded there: a phrase spelled out in a Blade and again in a JSON payload is how a
     * merchant's phone and their browser come to describe the same setting differently.
     */
    public static function phrase(string $choice): string
    {
        return match ($choice) {
            self::BINDS => 'Reserved units cannot be sold to anyone else',
            self::DOES_NOT_BIND => 'Reserved units can still be sold',
            default => 'Reserved units can still be sold',
        };
    }
}
