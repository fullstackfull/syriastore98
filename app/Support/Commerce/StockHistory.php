<?php

namespace App\Support\Commerce;

use App\Services\StockCorrections;
use App\Services\StockMovement;

/**
 * `INV-003` — ONE TIME-ORDERED ANSWER TO *"WHY IS THIS 7 AND NOT 9"*.
 * =================================================================================================
 *
 * Two records answer halves of that question and a merchant must not have to read both:
 * {@see StockMovement} holds what orders TOOK and GAVE BACK, {@see StockCorrections} holds what a
 * person or an import SET. This class interleaves them by time and normalises them into one row
 * shape so a Blade template can print them in one list.
 *
 * -------------------------------------------------------------------------------------------------
 *  FOUR RULES, AND EACH ONE IS A THING THIS PROJECT HAS GOT WRONG BEFORE
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **IT COMPUTES NO BALANCE AND NO TOTAL.** Not a running figure, not a sum, not a "should be".
 *    D-15 forbids inferring stock from anything but `products.product_stock`, and a column of
 *    running totals on a screen is that inference wearing a merchant-friendly costume -- a merchant
 *    would then reconcile the column against the total and raise a support ticket about whichever
 *    disagreed. `Inv003StockHistoryScreenTest` asserts there is no arithmetic here, in terms.
 *
 * 2. **ABSENCE OF EVIDENCE IS REPORTED AS ABSENCE OF EVIDENCE.** The two tables are
 *    development-and-test only, so in production they do not exist. {@see available()} answers
 *    which halves can speak, and the screen says *"no history is available"* rather than
 *    *"nothing has changed"* -- the distinction `StockMovement`'s own three-state reader exists to
 *    keep.
 *
 * 3. **THE TWO KINDS STAY DISTINGUISHABLE.** Every row carries `kind`, and a movement has a
 *    `direction` and a `quantity` while a correction has a `before` and an `after`. They are not
 *    flattened into one signed number, because that number is the thing somebody would add up.
 *
 * 4. **THE STORE IS A PARAMETER AND EVERY READ NAMES IT.** `Product` is in no `scoped_models` list,
 *    so nothing supplies a tenant predicate for free; both services take the store id and this
 *    class never resolves one of its own, so a caller cannot forget to.
 */
final class StockHistory
{
    public const KIND_MOVEMENT = 'movement';
    public const KIND_CORRECTION = 'correction';

    /**
     * Which halves of the history can answer at all.
     *
     * @return array{movements: bool, corrections: bool}
     */
    public static function available(): array
    {
        return [
            'movements' => StockMovement::available(),
            'corrections' => StockCorrections::available(),
        ];
    }

    /**
     * One product's whole history, newest first, both records interleaved.
     *
     * @param  list<int>  $variantIds  the product's variant ids — see
     *                                 {@see StockMovement::forProductLines()} for why they must be
     *                                 passed rather than derived from `product_id`
     * @return list<array<string, mixed>>
     */
    public static function forProduct(int $storeId, int $productId, array $variantIds = [], int $limit = 100): array
    {
        $rows = [];

        foreach (StockMovement::forProductLines($storeId, $productId, $variantIds, $limit) as $movement) {
            $rows[] = [
                'kind' => self::KIND_MOVEMENT,
                'id' => (int) $movement->id,
                'at' => $movement->created_at,
                'variant_id' => $movement->variant_id !== null ? (int) $movement->variant_id : null,
                /* A MOVEMENT'S OWN FIELDS. `before`/`after` stay null: this record never knew them,
                   and filling them in would be an invention. */
                'direction' => (string) $movement->direction,
                'quantity' => (int) $movement->quantity,
                'applied' => (bool) $movement->applied,
                'order_id' => $movement->order_id !== null ? (int) $movement->order_id : null,
                'reason' => $movement->reason !== null ? (string) $movement->reason : null,
                'outcome' => $movement->outcome !== null ? (string) $movement->outcome : null,
                'before' => null,
                'after' => null,
                'source' => null,
                'event' => null,
                'actor_id' => null,
                'note' => null,
            ];
        }

        foreach (StockCorrections::forProduct($storeId, $productId, $limit) as $correction) {
            $rows[] = [
                'kind' => self::KIND_CORRECTION,
                'id' => (int) $correction->id,
                'at' => $correction->created_at,
                'variant_id' => $correction->variant_id !== null ? (int) $correction->variant_id : null,
                /* A CORRECTION'S OWN FIELDS. `direction`/`quantity` stay null: an absolute write has
                   no delta, which is why the table has neither column. */
                'direction' => null,
                'quantity' => null,
                'applied' => true,
                'order_id' => null,
                'reason' => null,
                'outcome' => null,
                'before' => $correction->quantity_before !== null ? (int) $correction->quantity_before : null,
                'after' => (int) $correction->quantity_after,
                'source' => (string) $correction->source,
                'event' => (string) $correction->event,
                'actor_id' => $correction->actor_id !== null ? (int) $correction->actor_id : null,
                'note' => $correction->note !== null ? (string) $correction->note : null,
            ];
        }

        /*
         * NEWEST FIRST, AND THE TIE-BREAK IS DELIBERATE RATHER THAN INCIDENTAL. Two rows written in
         * the same second -- an import that sets a figure and an order that takes from it -- carry
         * the same timestamp, and `usort` is not stable in a way this may rely on. So the id breaks
         * the tie WITHIN a kind; ACROSS kinds the two ids come from different sequences and cannot
         * be compared, which is why the timestamp is asked first and the screen does not claim an
         * order between two rows of different kinds in the same second.
         */
        usort($rows, function (array $a, array $b) {
            $at = strcmp((string) $b['at'], (string) $a['at']);

            if ($at !== 0) {
                return $at;
            }

            if ($a['kind'] !== $b['kind']) {
                return 0;
            }

            return $b['id'] <=> $a['id'];
        });

        return array_slice($rows, 0, max(1, $limit));
    }
}
