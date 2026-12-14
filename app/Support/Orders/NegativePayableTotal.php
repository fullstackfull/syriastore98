<?php

namespace App\Support\Orders;

use RuntimeException;

/**
 * THE INVARIANT `Order::product_return()` REFUSES ON: a return may never leave a negative amount
 * owed.
 * =================================================================================================
 *
 * OWNER DECISION, 2026-12-14: *"Refunds and returns must never produce negative payable totals."*
 *
 * WHY THIS IS A THROW AND NOT A CLAMP. `GAP-261`'s register row rules flooring out in its own
 * words -- *"flooring hides it"* -- because `orders.final_price` going negative is a SYMPTOM of the
 * order's recorded figures disagreeing with each other, and writing `max(0.0, ...)` there records a
 * plausible number over a disagreement nobody then sees. `App\Support\Commerce\ProratedReturnDiscount`
 * is the fix; this is the assertion that it worked, in the one place where being wrong costs money.
 * On every order whose applied discount the server recorded, the proration keeps this unreachable --
 * `ProratedReturnDiscountTest` proves that for the measured fixture in both the partial and the
 * whole-order case.
 *
 * WHY IT ROLLS BACK RATHER THAN RETURNING AN ERROR IN PLACE. By the time the money is computed the
 * line flag has been saved and the goods restocked, so a bare `return` would leave exactly the
 * half-applied state `performProductReturn()`'s own docblock calls *"goods recorded as returned,
 * customer never credited"*, with the replay guard then refusing every retry. Thrown from inside
 * `product_return()`'s transaction, the restock, the flag and the money are all rolled back and the
 * order is left byte-for-byte as it was; `product_return()` catches it, logs the figures at ERROR
 * and answers its callers with the ordinary refusal shape, so no client sees a 500 and no Flutter
 * contract moves.
 */
final class NegativePayableTotal extends RuntimeException
{
    public function __construct(
        public readonly int $orderId,
        public readonly float $originalTotal,
        public readonly float $returnedValue,
        public readonly float $wouldBeTotal
    ) {
        parent::__construct(sprintf(
            'order %d: a return of %.2f against an original total of %.2f would leave %.2f owed',
            $orderId,
            $returnedValue,
            $originalTotal,
            $wouldBeTotal
        ));
    }
}
