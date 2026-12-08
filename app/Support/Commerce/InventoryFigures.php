<?php

namespace App\Support\Commerce;

use App\Services\StockHolds;

/**
 * `INV-002` — THE NINE FIGURES AS A DOOR SERVES THEM, WITH THE TWO AGREEMENT CHECKS ATTACHED.
 * =================================================================================================
 *
 * {@see InventoryQuantities::forProduct()} is the ENGINE and this is not a second one: every figure
 * here comes back from that one call, unaltered, and nothing in this file adds, subtracts or clamps
 * anything. What it adds is the pair of checks the merchant's stock screen already carried, moved
 * here on 2026-12-06 when the admin API read door became the SECOND reader of the nine figures.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY IT MOVED OUT OF THE CONTROLLER
 * -------------------------------------------------------------------------------------------------
 *
 * `InventoryController::figures()` was private, so the API door had exactly two options: a second
 * copy of the two checks, or no checks at all on the payload a merchant's phone renders. Both are
 * the drift CLAUDE.md records eleven measured instances of — and the copy on the API side would
 * have been the one nobody reviews, because it is read through a Dart `fromJson` rather than on a
 * screen somebody looks at. One function, two doors: the phone and the browser cannot report
 * different figures for the same line without this file being wrong for both.
 *
 * `InventoryController::figures()` now delegates here and keeps its own signature, so the web
 * screen's behaviour is unchanged — `InventoryQuantityTripleTest`, `InventoryDoorTest` and
 * `StockHoldScreenTest` are the check on that, not this sentence. (An earlier draft of this line
 * cited an `Inv002StockFigureScreenTest`, which does not exist: a citation to a file nobody has
 * written sends a reader to verify a true claim and find nothing, which is the stale-citation
 * failure CLAUDE.md records in its worse form.)
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO CHECKS, AND WHAT EACH ONE CAN ACTUALLY CATCH
 * -------------------------------------------------------------------------------------------------
 *
 *     reserved_agrees  the batch pass ({@see InventoryQuantities::reservedAcross()}) against the
 *                      figure the engine returned. They are the SAME function called twice, so this
 *                      asserts that a caller fed the right map — a per-line lookup under a key
 *                      built from the wrong product or variant is what it catches, and that is a
 *                      real mistake a door makes rather than a theoretical one.
 *     held_agrees      the single `SUM` ({@see StockHolds::heldFor()}) against the engine's figure,
 *                      which for a batching caller came from a GROUPED `SUM`
 *                      ({@see StockHolds::heldAcross()}). **Two genuinely different queries**, so
 *                      this is the place a disagreement between the aggregate and the line would
 *                      surface. A held figure the merchant acts on must not have two values.
 *
 * NEITHER IS A SECOND SOURCE AND NEITHER REPAIRS ANYTHING. A door reports the booleans and prints
 * the engine's figure regardless: a screen that silently preferred whichever number looked right
 * would be the reservation ledger disagreeing with itself, quietly.
 *
 * @see \App\Http\Controllers\InventoryController::figures()
 * @see \App\Http\Controllers\Api\StockHoldApiController
 */
final class InventoryFigures
{
    /**
     * One line's figures, taking the reserved half out of a single pass.
     *
     * @param  array<string, array{reserved: int, undetermined_orders: int}>  $reserved  what
     *         {@see InventoryQuantities::reservedAcross()} returned for this store
     * @param  array<string, int>  $held  what {@see StockHolds::heldAcross()} returned, or `[]` to
     *         make the engine ask the ledger for this one line
     * @return array<string, mixed>  the engine's nine keys plus `reserved_agrees`, `held_agrees`
     */
    public static function forLine(
        int $storeId,
        int $productId,
        int $variantId,
        array $reserved,
        array $held = []
    ): array {
        $figures = InventoryQuantities::forProduct($storeId, $productId, $variantId, $held);

        /*
         * ASSERTED RATHER THAN ASSUMED, in the one place both numbers exist at once: the batch pass
         * and the single read must agree, or the door is a second source of truth for a figure the
         * merchant will act on. This is cheap and it is the difference between "they cannot
         * disagree" being a claim and being a check.
         */
        $fromBatch = $reserved[InventoryQuantities::key($productId, $variantId)]['reserved'] ?? 0;

        $figures['reserved_agrees'] = (int) $fromBatch === (int) $figures['reserved'];

        /*
         * THE SAME CHECK FOR `INV-002`'s HELD FIGURE, and it asks a sharper question than the one
         * above: the batch map and the per-line read are DIFFERENT queries (a grouped `SUM` and a
         * single `SUM`), where `reserved` is the same function called twice.
         */
        $figures['held_agrees'] = (int) StockHolds::heldFor($storeId, $productId, $variantId)
            === (int) $figures['held'];

        return $figures;
    }
}
