<?php

namespace App\Services;

use App\Http\Controllers\HomeController;

/**
 * IS THIS ORDER SETTLED — i.e. have its goods been cancelled or returned?
 * =================================================================================================
 *
 * ONE COPY OF ONE RULE, WITH THREE READERS, AND THE SHAPE IS THE WHOLE POINT.
 *
 * The owner's `J20` ruling of 2026-11-29 — verbatim **"Terminal for credit, pay what it is now
 * worth"** — asks for the settled-order audit predicate to be widened to
 * `delivered_status = 3 OR return_price > 0` **in BOTH copies**, because *"editing one copy of a
 * two-copy rule is this codebase's own recorded defect class."* Two copies edited in step are still
 * two copies, and the next edit is the one that drifts. So the literal list that lived twice —
 * `in_array((int) $order->delivered_status, [2, 3], true)` in `OrderController::order_payment_status`
 * and again in `Api\DashboardController` — is here, once, and three things read it:
 *
 *     OrderController::order_payment_status()          the panel door's audit line
 *     Api\DashboardController                          the admin API door's audit line
 *     OrderFinancialService::markFinancialAsPaid()     the credit refusal itself
 *
 * `SettledOrderCreditRuleTest::test_both_audit_copies_read_the_shared_predicate` asserts all three
 * still read it AND that neither door has grown a literal list of its own again.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY `return_price > 0` IS NOT A WIDENING FOR TIDINESS
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * **TWO DIFFERENT THINGS ARE CALLED A RETURN, and only one of them is `delivered_status = 3`.**
 *
 *   `Order::product_return()` — the LINE-level return. It flags the line, restocks the goods and
 *   writes `orders.return_price` and `orders.final_price` DOWN. It does **not** move
 *   `delivered_status`, which stays 1 (Delivered). Measured: a 90.00 line out of a 100.00 order
 *   leaves `final_price` 10.00, `return_price` 90.00.
 *
 *   `Order::order_status_change()`'s `return` arm — the ORDER-level return. It sets
 *   `delivered_status = 3` and `return_status = 1` and leaves `final_price` alone.
 *
 * So the old `[2, 3]` predicate covered the one that does NOT touch the money and missed the one
 * that does — the shape that credited the wrong figure. `delivered_status = 3 OR return_price > 0`
 * is the platform's own wider test, already used by `Api\ApiController`'s returned-orders query.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT THIS DOES NOT DECIDE
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * It answers one question and holds no state, no query and no permission. It does not say what to
 * DO about a settled order: the audit sites log, the credit guard refuses the wallet movement, and
 * neither refuses the request. `markFinancialAsUnpaid()` deliberately does not read this at all —
 * taking a credit BACK off a settled order is the safe direction and must stay open.
 */
class SettledOrderRule
{
    /**
     * The `orders.delivered_status` values that settle an order for the credit direction.
     *
     * From `HomeController`'s own constants rather than from literals, because that class is where
     * the nine values of this column are declared and a second spelling of `2` and `3` is exactly
     * the duplication this class exists to remove.
     */
    public const SETTLED_DELIVERED_STATUSES = [
        HomeController::ORDER_STATUS_CANCEL,
        HomeController::ORDER_STATUS_RETURN,
    ];

    /**
     * Have this order's goods been cancelled or returned?
     *
     * BOTH ARGUMENTS ARE READ AS DATA, NOT AS NUMBERS, because both reach this method from a RAW
     * `DB::table('orders')` read where an engine may hand back strings, and because both columns are
     * nullable.
     *
     * `(int)` ON `$deliveredStatus` IS SAFE **ONLY BECAUSE 0 IS NOT A SETTLED STATUS**, and that is
     * written here because it is a premise rather than an obvious fact. `(int) null` and `(int) ''`
     * are both `0`, so an unreadable status is read as Pending; add `ORDER_STATUS_PENDING` to
     * `SETTLED_DELIVERED_STATUSES` and every order whose status cannot be read becomes settled at a
     * stroke, silently. `SettledOrderCreditRuleTest::test_the_premise_that_makes_the_integer_cast_
     * safe_is_asserted` fails on exactly that, so the premise cannot be removed without being read.
     *
     * AN `is_numeric()` GUARD STOOD HERE AND WAS REMOVED AS UNPINNABLE, which is worth recording
     * because deleting a defensive check normally goes the other way. It changed the answer for
     * exactly one class of input — a non-numeric string whose integer prefix is 2 or 3, such as
     * `'3abc'` — and an integer column cannot hold one: this engine coerces it to `3` on write under
     * `strict => false`. So no test could distinguish the two forms (a mutation removing it left all
     * nineteen cases green), and a branch nothing can pin is a branch nobody can trust. The real
     * protection is the asserted premise above, which holds whatever the list contains.
     *
     * TWO COERCIONS ON `$returnPrice` ARE NOT redundant and each has its own case:
     *
     *   - a non-numeric `return_price` is not a positive one;
     *   - a NEGATIVE `return_price` is not a return. `GAP-261` records that such rows exist, and
     *     reading one as a return would settle an order on the strength of a defect.
     *
     * AND A ROW THAT SAYS NOTHING ABOUT EITHER IS NOT SETTLED. That direction is chosen rather than
     * inherited: this predicate withholds a merchant's wallet credit, so failing CLOSED on an
     * unreadable order would refuse a legitimate credit on the strength of missing data. The caller
     * that cannot read the order logs it.
     *
     * @param  mixed $deliveredStatus  `orders.delivered_status`
     * @param  mixed $returnPrice      `orders.return_price`
     */
    public static function isSettled($deliveredStatus, $returnPrice): bool
    {
        if (in_array((int) $deliveredStatus, self::SETTLED_DELIVERED_STATUSES, true)) {
            return true;
        }

        return is_numeric($returnPrice) && (float) $returnPrice > 0;
    }
}
