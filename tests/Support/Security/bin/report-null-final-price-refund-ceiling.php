<?php

/**
 * `J7` / `GAP-294` / `P04-P6-04` -- THE ONE AGGREGATE THAT SETTLES WHAT A NULL `orders.final_price`
 * SHOULD ENTITLE A MERCHANT TO REFUND. **READ ONLY. IT CHANGES NOTHING AND DECIDES NOTHING.**
 * =================================================================================================
 *
 * THE OWNER'S RULING, 2026-12-02, verbatim: *"A missing `final_price` is **unknown, not zero and
 * not an unlimited refund entitlement**. Do not automatically settle an amount that cannot be
 * justified by authoritative payment evidence. **Obtain the required production aggregate through
 * an authorized operator.**"*
 *
 * This script is that last sentence, executable. It exists because the aggregate is the whole cost
 * of settling the row and **nothing in a development container can produce it**: the population is
 * not "orders created before the column existed" -- `2024_01_23_061635_create_orders_table.php:26`
 * declares `$table->float('final_price')->nullable()->default(0)`, so a NULL is never produced by
 * omitting the column and requires an explicit NULL write. It may therefore be **empty**, in which
 * case the ruling is free and affects no live order.
 *
 * WHAT THE SHIPPED BEHAVIOUR ALREADY IS, so this is an input to a decision and not a blocker for
 * one. The platform **fails closed and says why** for an order it holds no authoritative payment
 * figure for: `RefundIntegrityService::refundEntitlementLimit()` coerces an unreadable total to
 * 0.00, `taxActuallyPaid()` withholds the tax arm with `TAX_WITHHELD_NO_RECORDED_TOTAL`,
 * `Order::originalRecordedTotalFor()` reconstructs nothing for a non-numeric total, and
 * `OrderRefundController::RefundAmonut()` answers HTTP 422 with *"This order has no recorded total,
 * so a refund cannot be checked against it. The order total has to be recorded before a refund
 * amount can be entered."* -- a sentence that is deliberately DIFFERENT from the one a
 * genuinely-zero order gets. All four are pinned (`RefundRefusalNamesTheCauseTest`,
 * `ReturnFlagWholeOrderEntitlementTest`).
 *
 * **AND WHERE IT DOES HOLD ONE, THE REFUND IS NOW PAYABLE -- `GAP-294`, which is the ruling's own
 * second sentence read the other way round.** *"Do not automatically settle an amount that cannot
 * be justified by authoritative payment evidence"* leaves an amount that CAN be so justified
 * settleable, and the platform already settled one: on an order with a NULL total whose lines
 * record what came back, the COMPUTED ceiling is the returned goods bounded by
 * `store_order_financials.paid_amount`. The null-permissive FALLBACK arm -- for an order whose
 * lines record nothing -- was the one that did not, because its stand-in is the order's own total
 * and there is none; measured at 0.00 / HTTP 422 beside the computed arm's 520.00 / HTTP 200 **on
 * identical payment evidence**. It now stands that same `paid_amount` in, net of refunds already
 * settled, and nothing without such a figure became payable. `NullRecordedTotalRefundCeilingTest`
 * pins the arm and the five guards on it; the ceiling is not reconstructed from the order's
 * components, which is what `PRICE-007` and the ruling's first clause refuse.
 *
 * So no order is over-refunded today. What the count decides is whether any merchant is sitting on
 * a **silent dead end**, and how many -- and column 3 below is now the column that says which of
 * them are NOT, because the ceiling resolves for exactly those rows.
 *
 * WHY A SCRIPT AND NOT A TEST. A conditionally-skipped test would break the declared outcome set in
 * `.github/known-test-outcomes.json`, which is CLAUDE.md's standing rule for evidence that cannot
 * live in the suite. And the figure this prints is **production data**: it must be taken by somebody
 * authorised to read it, on a machine that can, which is why the instruction is the owner's and the
 * script merely does the arithmetic.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * PRECONDITIONS, STATED RATHER THAN ASSUMED
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   * Run it where the application's own `.env` points at the database to be read:
 *         php tests/Support/Security/bin/report-null-final-price-refund-ceiling.php
 *   * It is safe on the test database, where it prints zeros.
 *   * It issues SELECT statements only, through `Tests\Support\Security\ReadOnlyPdoConnection`,
 *     which REFUSES anything outside an enumerated safe set of read verbs -- so "this instrument
 *     writes nothing" is enforced by the handle rather than promised by this comment. CLAUDE.md
 *     records a prose claim satisfying its own census eight times; a docblock is not a control.
 *   * **No production access is implied or required by this lane.** Nobody here ran it against
 *     production and nobody here may.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT IT PRINTS, and why each column is one the decision actually needs
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   1. the count of `orders` with a NULL `final_price`, against the table's total -- the aggregate
 *      the ruling names;
 *   2. how many of those are **refundable at all**: `delivered_status = 1`, which is the gate
 *      `Order::product_return()` and the refund doors require, so an undelivered NULL order is not
 *      a dead end for anybody;
 *   3. how many have a `store_order_financials` row with a positive `paid_amount` -- i.e. how many
 *      have **authoritative payment evidence** that could justify a ceiling without the order's own
 *      total. **These rows are no longer a dead end** (`GAP-294`): the entitlement stands that
 *      figure in for the absent total on both of its arms, so their refunds resolve and are
 *      bounded by it. The count is still worth having -- it says how much of the population the
 *      remaining refusal does NOT apply to, which is the first thing to subtract before weighing
 *      anything.
 *   4. how many already carry a refund request, which is the population that has actually met the
 *      dead end rather than merely being able to;
 *   5. the breakdown by `payment_type`, because an offline type settles by hand and a gateway type
 *      does not, and the `created_at` range, because a bounded old window and an ongoing trickle
 *      are different problems with different answers.
 *
 * NO ROW CONTENT IS PRINTED -- no customer, no address, no amount from any individual order. Counts
 * and one date range only.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Security\ReadOnlyPdoConnection;

/*
 * THE PRECONDITION IS CHECKED INSIDE A `try`, AND THE FIRST FORM OF THIS SCRIPT WAS WRONG ABOUT IT
 * IN THE DANGEROUS DIRECTION. `Schema::hasTable()` on a connection whose database does not exist
 * THROWS a `QueryException`, and an uncaught throw from a script run as
 * `php tests/Support/.../report-...php` printed a Laravel error page and **exited 0** -- so a run
 * that measured nothing was indistinguishable from a run that found an empty population, which is
 * the answer that would let this row be settled for free. Measured in this container, where
 * `database/database.sqlite` does not exist.
 */
try {
    $hasOrders = Schema::hasTable('orders');
} catch (\Throwable $theConnectionFailed) {
    fwrite(STDERR, "PRECONDITION NOT MET: the configured database could not be read on connection '"
        . config('database.default') . "'.\n  " . $theConnectionFailed->getMessage()
        . "\nNO FIGURE WAS PRODUCED. Point .env at the database to be read and run it again.\n");
    exit(2);
}

if (! $hasOrders) {
    fwrite(STDERR, 'The orders table does not exist on this connection ('
        . config('database.default') . ").\n");
    exit(2);
}

/*
 * A THROW MUST NOT EXIT 0, AND LARAVEL'S OWN HANDLER DOES. Measured twice while writing this:
 * an uncaught `QueryException` and then an `ErrorException` each printed a rendered error page and
 * the shell read `exit=0`. For an instrument whose whole output is a COUNT, "it printed something
 * and succeeded" is the reading that gets a partial figure believed -- the empty-population run
 * exited 0 and looked perfect while two of the five columns below were broken, which is how the
 * bug was found. So the handler is replaced after the framework installs its own.
 */
set_exception_handler(static function (\Throwable $e): void {
    fwrite(STDERR, "FAILED: " . get_class($e) . ': ' . $e->getMessage()
        . "\n  at " . $e->getFile() . ':' . $e->getLine()
        . "\nTHE FIGURE ABOVE, IF ANY, IS INCOMPLETE. Do not quote it.\n");
    exit(3);
});

$read = new ReadOnlyPdoConnection(DB::connection()->getPdo());

fwrite(STDERR, 'read-only latch: ' . $read->latch() . "\n");

/** One aggregate through the read-only handle. */
$scalar = static fn (string $sql): int => (int) $read->column($sql);

printf("connection: %s\n\n", config('database.default'));

$total = $scalar('SELECT count(*) AS n FROM orders');
$null = $scalar('SELECT count(*) AS n FROM orders WHERE final_price IS NULL');

printf("1. orders with a NULL final_price      : %d of %d\n", $null, $total);

if ($null === 0) {
    echo "\nTHE POPULATION IS EMPTY, so J7 is free: ruling \"treat a NULL as unknown and refuse\" --\n"
       . "which is the shipped behaviour -- affects no live order, and the decision can be taken\n"
       . "without weighing anything. Nothing was modified.\n";
    exit(0);
}

printf(
    "2. of those, delivered (refundable)    : %d\n",
    $scalar('SELECT count(*) AS n FROM orders WHERE final_price IS NULL AND delivered_status = 1')
);

/*
 * THE SERVER IS ASKED, NOT THE SCHEMA, AND THAT IS A RULE RATHER THAN A STYLE CHOICE.
 * `GateFCoverageLedgerTest` forbids `Schema::hasTable()` on a GATE F money table anywhere under
 * `tests/` outside an assertion, because GATE F closed on 2026-11-02 and in a TEST the condition
 * can no longer be false -- so a branch on it is dead code that reads as coverage being skipped.
 * This file is not a test (it is an operator instrument run against a real server, where the
 * condition genuinely CAN be false, since GATE F promotion is a no-op against production by
 * design), but the census cannot tell the difference and should not have to. Attempting the read
 * and reporting what the server said is both permitted and more honest: it prints the server's own
 * refusal instead of this script's guess about why. Caught in CI on 2026-12-02 as the only offender
 * in the whole tree.
 */
try {
    printf(
        "3. with authoritative paid_amount > 0  : %d\n",
        $scalar(
            'SELECT count(*) AS n FROM orders o JOIN store_order_financials f ON f.order_id = o.id '
            . 'WHERE o.final_price IS NULL AND f.paid_amount > 0'
        )
    );
} catch (\Throwable $e) {
    printf("3. with authoritative paid_amount > 0  : the server refused this read -- %s\n", $e->getMessage());
}

if (Schema::hasTable('order_refunds')) {
    printf(
        "4. already carrying a refund request   : %d\n",
        $scalar(
            'SELECT count(DISTINCT o.id) AS n FROM orders o JOIN order_refunds r ON r.order_id = o.id '
            . 'WHERE o.final_price IS NULL'
        )
    );
}

echo "\n5. by payment_type:\n";

foreach ($read->rows(
    'SELECT payment_type, count(*) AS n FROM orders WHERE final_price IS NULL '
    . 'GROUP BY payment_type ORDER BY n DESC'
) as $row) {
    printf("     %-24s %d\n", (string) ($row['payment_type'] ?? '(null)'), (int) ($row['n'] ?? 0));
}

$range = $read->rows(
    'SELECT min(created_at) AS first_seen, max(created_at) AS last_seen FROM orders '
    . 'WHERE final_price IS NULL'
);

printf(
    "\n   created_at range: %s .. %s\n",
    (string) ($range[0]['first_seen'] ?? '?'),
    (string) ($range[0]['last_seen'] ?? '?')
);

echo "\nNothing was modified. WHAT A NULL MEANS, AND WHAT CEILING SUCH AN ORDER SHOULD HAVE, IS THE\n"
   . "OWNER'S: engineering choosing would invent refund policy, and the two obvious defaults are\n"
   . "wrong in opposite directions -- zero refuses a legitimate refund, unbounded uncaps one.\n"
   . "Column 3 is the one to read first, and SUBTRACT it from column 2: those rows carry the\n"
   . "authoritative payment evidence J7 names, so since GAP-294 their ceiling resolves from it and\n"
   . "their refunds are payable, bounded by it. What is left -- delivered rows with NO positive\n"
   . "paid_amount -- is the population still refused, and what to do about THOSE orders (reconcile\n"
   . "each one's real total, or rule that something else may stand in) is the owner's decision.\n";
