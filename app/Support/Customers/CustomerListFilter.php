<?php

namespace App\Support\Customers;

use Illuminate\Database\Eloquent\Builder;

/**
 * P2.5-R-06 — ONE SET OF FILTER SEMANTICS for the customer screens, because there were two and
 * they disagreed in three places.
 * =================================================================================================
 *
 * WHAT WAS HERE INSTEAD. `CustomerDataTable::query()` and `CustomerController::CustomFilterData()`
 * each carried their own ~100-line copy of the same five filters. The copies were not merely
 * duplicated, they had drifted: `CustomFilterData()`'s three numeric branches threw away the query
 * they had been handed and started again from a fresh `Customer::where('store_id', ...)` through
 * throwaway variables named `$queryyy`, `$queryss` and `$queryes`.
 *
 * AND ALL THREE NUMERIC FAULTS EXISTED IN BOTH COPIES — six instances of three defects:
 *
 *   1. `'Equal' && $AOV = $text_field_float` — one `=`. An ASSIGNMENT. PHP evaluates it to the
 *      assigned value, truthy for every non-zero input, so "AOV Equal 150" matched every customer
 *      who had any computable average at all. It also clobbered `$AOV` mid-loop.
 *
 *   2. `'No. of Orders'` and `'Total Spend'` each had TWO branches keyed on `'Less Than'`, the
 *      second testing `>`. As `else if` chains that made "Less Than 3" match `< 3` OR `> 3`:
 *      everything except the exact matches. A filter inverted, with its boundary punched out.
 *
 *   3. Neither of those two fields had a `'More Than'` branch at all, though
 *      `Customer::$fields_status2` offers the operator and `CustomFilter()` renders it. The
 *      candidate list stayed empty, `whereIn('id', [])` matched nothing, and the merchant read an
 *      empty screen as "you have no such customers".
 *
 *   4. A FOURTH FAULT, found while bite-testing the first three and recorded nowhere before:
 *      every branch was guarded by `!empty($text_field)`, and `empty("0")` is TRUE in PHP. A
 *      threshold of zero was therefore thrown away and NO filter was applied, so "Total Spend
 *      Equal 0" and "No. of Orders Equal 0" -- "who has never spent / never ordered" -- each
 *      answered with the ENTIRE customer list. See the guard below.
 *
 * So this class exists for a measured reason, not for tidiness: a reader who repaired one copy had
 * not repaired the screen, and that is precisely how fault 3 survived a previous round of work on
 * this very filter (`P2.5-R-02`, whose own test file documents faults 1 and 3 as deferred).
 *
 * WHAT THIS CLASS DOES NOT DO, DELIBERATELY
 * -------------------------------------------------------------------------------------------------
 *
 * IT DOES NOT ESTABLISH TENANCY AND MUST NEVER BE ASKED TO. It receives a Builder that the caller
 * has ALREADY scoped, and it only ever narrows it. There is no `$storeId` parameter and no read of
 * the request: a tenant predicate built from caller-supplied input is not a tenant check, and
 * `CLAUDE.md` records four separate defects from exactly that. The three values it does take are
 * the field name, the operator and the threshold — none of which can name a store.
 *
 * IT DOES NOT CHANGE THE MONEY, AND THAT CLAIM NOW MEANS SOMETHING SLIGHTLY DIFFERENT (`P05-04`,
 * 2026-12-06). It used to read *"`total_spend()` and `Ordercount()` are called exactly as before …
 * and the AOV expression keeps its `number_format(..., 2)` then strip-commas round trip
 * verbatim"*, under owner decision D-40, which forbids changing financial calculations to repair a
 * filter. That is still the rule this class follows: **it owns no arithmetic.** What changed is
 * that the arithmetic it used to COPY is now a method -- `Customer::aov()` -- so this axis and the
 * column a merchant reads it in cannot disagree, which was the one thing the copy could not
 * guarantee. The round trip is gone because `CustomerOrderValue::averageOrderValue()` rounds to two
 * decimals itself; the figure a comparison sees is unchanged for every customer the old expression
 * produced one for.
 *
 * IT STILL DOES NOT DECIDE WHICH CUSTOMERS PARTICIPATE IN AN AVERAGE, but the rule is now stated
 * where the figure is. A customer with no average is skipped by every AOV operator, in BOTH
 * directions, because an unknown figure must not be compared either way. `P05-04` widened what
 * counts as "no average" and narrowed it in one place each, deliberately and with the reasons at
 * `figureFor()`: a customer who trades only in another currency now has none, and a customer whose
 * orders really come to exactly `0.00` now has one. Both were previously `0`, which is the single
 * value the old truthiness guard could not tell three facts apart with.
 *
 * IT DOES NOT RENAME THE REQUEST KEYS. The list sends `field_name` and the grid sends
 * `customer_field`; both spellings are live in bookmarks and in the shipped markup. Each caller
 * reads its own key and passes the resolved value in, which keeps both contracts working — D-40
 * asks for backward-compatible repairs.
 *
 * THE TWO INPUT-PARSING CORRECTIONS, NAMED BECAUSE EACH IS A BEHAVIOUR CHANGE
 * -------------------------------------------------------------------------------------------------
 *
 * (This section said "THE ONE" until the tenant-authz review of this change pointed out that
 * fault 4 above is a second one. A docblock that undercounts its own behaviour changes is how the
 * next reader "restores" one of them, so both are listed.)
 *
 * **1.** `'Total Spend'` cast its threshold with `(int)`, so "Total Spend Equal 300.50" silently
 * became "Equal 300" and answered a question the merchant did not ask. A spend is money and its
 * threshold is read as money here. `'No. of Orders'` keeps `(int)`, because an order count
 * genuinely is a whole number. This changes no stored or computed amount — only how the typed
 * threshold is read.
 *
 * **2.** A threshold of `"0"` is a value rather than an absence — fault 4, whose guard is
 * commented in place below.
 *
 * Both are reported to the owner as sub-findings rather than folded into the four faults.
 *
 * THE QUERY SHAPE IS UNCHANGED FOR THE LIST — BUT NOT FOR THE GRID, and the first draft of this
 * paragraph got that wrong. The numeric operators materialise the candidate set and call two
 * aggregate methods per row, each routing through `Customer::ownStoreOrders()`, which itself runs
 * an `exists()` probe plus the count or sum: up to three `orders` queries per customer, plus an
 * `order_billing_details` pluck on the guest branch.
 *
 * For `CustomerDataTable` that cost is genuinely unchanged — the list always did this. For
 * `customer_grid_view()` it is NEW: that method was `->paginate(12)` and now, when a NUMERIC filter
 * is in force, it hydrates every customer in the store and pays ~3N queries before paginating
 * twelve of them. An unfiltered grid, and a grid filtered on name / e-mail / last-active, still
 * paginate as before.
 *
 * Raised by the tenant-authz review of this change. Replacing it with SQL aggregates would change
 * HOW THE FIGURES ARE COMPUTED, which is the thing D-40 reserves, so it is recorded in the ledger
 * as an open item — against the grid as well as the list — rather than optimised here.
 *
 * A second-order limit, at scale only: `whereIn('id', $matched)` past roughly 65k matched ids
 * exceeds PDO's placeholder limit and the query fails outright.
 */
final class CustomerListFilter
{
    /**
     * GAP-156. THE TWO LEDGER FIELDS, which a merchant can now segment on.
     *
     * `Total Spend` stays exactly as it is and keeps selecting exactly the customers it always
     * did. THAT IS DELIBERATE AND IT IS THE WHOLE REASON THESE ARE SEPARATE FIELDS. Repointing
     * `Total Spend` at the ledger would have changed, silently, which customers a live saved
     * segment returns -- and a merchant cannot see an absence. Adding fields changes nothing that
     * exists and lets the two questions be asked apart, which is what they are.
     */
    public const LEDGER_FIELDS = ['Payments Collected', 'Net Retained'];

    /**
     * The fields whose operators are numeric, and which therefore have to be evaluated in
     * PHP because their figures come from methods rather than columns.
     */
    public const NUMERIC_FIELDS = ['AOV', 'No. of Orders', 'Total Spend', ...self::LEDGER_FIELDS];

    /**
     * Both spellings of the last-active field. `Customer::customer_field()` offers the option value
     * 'Last active' (lower-case a); the original code tested 'Last Active' and so never matched.
     * That was P2.5-R-03, and matching both keeps any bookmark carrying the old spelling working.
     * The comparison is EXACT on purpose: a loose match would pull unrelated field names into the
     * date branch.
     */
    public const LAST_ACTIVE_FIELDS = ['Last active', 'Last Active'];

    /**
     * Narrow an ALREADY TENANT-SCOPED customer query by one field/operator/value triple.
     *
     * @param Builder     $query    scoped to the caller's store before it gets here
     * @param string|null $field    the chosen customer field, as `Customer::customer_field()` spells it
     * @param string|null $operator the chosen operator, as `Customer::$fields_status*` spells it
     * @param mixed       $value    the merchant's typed threshold, raw off the request
     */
    public static function apply(Builder $query, $field, $operator, $value): Builder
    {
        /*
         * F2, RAISED BY THE TENANT-AUTHZ REVIEW OF THIS VERY CHANGE, and it was a regression I
         * introduced rather than one I inherited.
         *
         * The first draft typed all three as `?string`. `$request->query('field_name')` returns an
         * ARRAY for `?field_name[]=Name`, and array is not coercible to string in either weak or
         * strict mode -- so `GET /customer-grid?field_name[]=Name` was a **TypeError, HTTP 500**,
         * reachable by any authenticated principal holding `Manage Customer`. `?text_field[]=x`
         * reached the `(string) $value` casts instead and raised "Array to string conversion",
         * which Laravel's error handler promotes to an ErrorException: 500 again.
         *
         * MEASURED: `take(["Name"])` against a `?string` parameter -> "must be of type ?string,
         * array given"; `(string) ["x"]` -> warning, and the value "Array".
         *
         * THAT IS A BEHAVIOUR REGRESSION, NOT A HOLE -- read-only, authenticated, no disclosure,
         * no state change. But it is worse than what it replaced: before this slice the grid read
         * no parameters at all and answered 200, and the two inline copies compared the array
         * against string literals, matched no branch, and degraded to an unfiltered list.
         *
         * So the parameters are `mixed` and a non-scalar means "no filter", which restores exactly
         * the old degradation. The XSS middleware cannot be relied on to flatten these: it uses
         * `array_walk_recursive` and `$request->merge()`, both of which preserve array shape.
         */
        if (($field !== null && ! is_scalar($field))
            || ($operator !== null && ! is_scalar($operator))
            || ($value !== null && ! is_scalar($value))) {
            return $query;
        }

        $field = $field === null ? null : (string) $field;
        $operator = $operator === null ? null : (string) $operator;

        if ($field === null || $field === '') {
            return $query;
        }

        /*
         * FAULT 4 -- `empty("0") === true`, AND THAT IS NOT A STYLE POINT.
         *
         * Both original copies guarded every branch with
         * `!empty($requestData['selected_name']) && !empty($requestData['text_field'])`. PHP's
         * `empty()` is true for the STRING "0", so a threshold of zero was DISCARDED and no filter
         * was applied at all -- which means the merchant got THE WHOLE CUSTOMER LIST back.
         *
         * "No. of Orders Equal 0" and "Total Spend Equal 0" -- "which of my customers have never
         * ordered / never spent anything" -- are ordinary merchant questions, and both answered
         * with every customer in the store. MEASURED on the original code: 'AOV More Than 0'
         * returned all five fixture customers, including the one with no orders at all.
         *
         * This is the same defect class as the missing 'More Than' branch: an operator the screen
         * offers, which silently does nothing, and whose "nothing" reads as an answer. So the test
         * is strict emptiness -- a MISSING or BLANK value means "no filter"; "0" is a value.
         *
         * IT IS A BEHAVIOUR CHANGE and it is named as one. A merchant who typed 0 yesterday saw
         * the full list; today they see the customers who actually match. It is reported to the
         * owner as a fourth fault rather than folded into the three.
         */
        if ($operator === null || $operator === '' || $value === null || $value === '') {
            return $query;
        }

        if ($field === 'Name' || $field === 'Email') {
            return self::applyText($query, $operator, (string) $value);
        }

        if (in_array($field, self::LAST_ACTIVE_FIELDS, true)) {
            return self::applyLastActive($query, $operator, (string) $value);
        }

        if (in_array($field, self::NUMERIC_FIELDS, true)) {
            return self::applyNumeric($query, $field, $operator, $value);
        }

        return $query;
    }

    /**
     * Name / e-mail. Unchanged in behaviour: `Includes` and `Excludes` both search first_name OR
     * email, and the nesting is kept so the OR cannot leak out of the surrounding AND.
     */
    private static function applyText(Builder $query, string $operator, string $value): Builder
    {
        if ($operator === 'Includes') {
            $query->where(function ($subQuery) use ($value) {
                $subQuery->where('first_name', 'like', '%' . $value . '%')
                    ->orWhere('email', 'like', '%' . $value . '%');
            });
        } elseif ($operator === 'Excludes') {
            $query->where(function ($subQuery) use ($value) {
                $subQuery->where(function ($sQuery) use ($value) {
                    $sQuery->where('first_name', 'not like', '%' . $value . '%')
                        ->orWhere('email', 'not like', '%' . $value . '%');
                });
            });
        }

        return $query;
    }

    /**
     * Last active. `Before`/`After` are strict; anything else falls through to an exact date match,
     * which is what both original copies did for the `Equal` option.
     */
    private static function applyLastActive(Builder $query, string $operator, string $value): Builder
    {
        if ($operator === 'Before') {
            $query->whereDate('last_active', '<', $value);
        } elseif ($operator === 'After') {
            $query->whereDate('last_active', '>', $value);
        } else {
            $query->whereDate('last_active', $value);
        }

        return $query;
    }

    /**
     * AOV / order count / total spend.
     *
     * Each figure comes from a method on the model, so the candidate set is materialised and
     * filtered in PHP, then fed back as a `whereIn` — exactly as before, so the DataTable's later
     * ordering, searching and pagination still act on a Builder rather than a Collection.
     *
     * THE OPERATOR IS DISPATCHED ONCE, through a single comparison helper, rather than as three
     * hand-written `if` chains per field. That is the whole point: the duplicated `'Less Than'`
     * branch and the missing `'More Than'` branch were both only possible because the chain was
     * written out nine separate times.
     */
    private static function applyNumeric(Builder $query, string $field, string $operator, $value): Builder
    {
        // 'No. of Orders' is a count, so its threshold is a whole number. The two money fields
        // read theirs as money — see the class docblock for why that is a named correction.
        $threshold = $field === 'No. of Orders' ? (int) $value : (float) $value;

        $matched = [];
        $customers = $query->get();

        /*
         * GAP-156. THE LEDGER FIELDS RESOLVE IN BULK, and this is the one place in the product
         * where that is both possible and necessary.
         *
         * Possible, because this method already holds the WHOLE filtered collection -- it has to,
         * since these figures come from methods rather than columns and cannot be expressed as
         * SQL. Necessary, because the alternative is `forCustomer()` per row over an unbounded
         * set: a store with 5,000 customers would issue four queries each. `forCustomers()` still
         * costs one `exists()` per customer to choose the attribution limb -- so it is N + a
         * handful, NOT a flat constant, and the first version of this comment overstated it. What
         * it does remove is the per-customer AGGREGATION: the two money reads and the coverage
         * count become one grouped query each per store, which is where the cost actually was.
         *
         * The display column cannot do this -- a DataTable row callback never sees its own page --
         * and that asymmetry is exactly why both go through `CustomerMoneyFigures`. Two code paths
         * for performance reasons, ONE definition of the figure, so the list cannot select on a
         * number different from the one it prints.
         */
        $ledger = in_array($field, self::LEDGER_FIELDS, true)
            ? CustomerMoneyFigures::forCustomers($customers)
            : [];

        foreach ($customers as $customer) {
            $figure = self::figureFor($customer, $field, $ledger);

            // AOV returns null for a customer with no orders: no orders means no average, not an
            // average of zero. Preserved from the original, pinned by test. A LEDGER field returns
            // null for a different reason -- orders the financial record cannot see -- and the
            // same skip is right for it: an unknown figure must not be compared in EITHER
            // direction. `CustomerMoneyFigures::filterValue()` carries that distinction and the
            // reason it is not simply zero.
            if ($figure === null) {
                continue;
            }

            if (self::compare($figure, $operator, $threshold)) {
                $matched[] = $customer->id;
            }
        }

        return $query->whereIn('id', $matched);
    }

    /**
     * The figure a given field is asking about, or null when the customer has none.
     *
     * The AOV expression is the original one, character for character: `number_format(..., 2)`
     * produces a grouped string and the comma strip turns it back into a float. It rounds to two
     * decimals, which is what makes an `Equal` comparison meaningful at all, so it is load-bearing
     * rather than incidental formatting.
     */
    private static function figureFor($customer, string $field, array $ledger = []): int|float|null
    {
        if ($field === 'Payments Collected') {
            return self::ledgerFigure($ledger, (int) $customer->id, 'collected');
        }

        if ($field === 'Net Retained') {
            return self::ledgerFigure($ledger, (int) $customer->id, 'retained');
        }

        if ($field === 'No. of Orders') {
            return $customer->Ordercount();
        }

        if ($field === 'Total Spend') {
            return (float) $customer->total_spend();
        }

        /*
         * AOV -- `P05-04` (`D-L-AOV-2`). THE THIRD COPY OF THE QUOTIENT, AND THE SHARPEST: this
         * one SELECTS PEOPLE. `Customer::aov()` now owns the arithmetic, so the axis a merchant
         * segments on and the column they read it in cannot disagree.
         *
         * `null` STILL MEANS "DO NOT COMPARE", and the caller above still skips it in BOTH
         * directions -- which is why this is a repoint and not a behaviour change for the two
         * cases the old expression refused. The old guard was `$spend == 0 || $orders == 0`; the
         * new one is "no order whose money this figure can count", which adds the
         * foreign-currency-only customer to the refusal and removes the customer whose orders
         * really come to 0.00 from it. The first was previously selected into "less than" as if
         * their average were zero; the second was excluded from "equal 0" although it is true of
         * them.
         *
         * THE ROUNDING IS KEPT AND IS STILL LOAD-BEARING: `averageOrderValue()` rounds to two
         * decimals, which is what makes an `Equal` comparison against a figure a merchant types
         * meaningful at all. The `number_format`/comma-strip round trip is gone because it was
         * doing the rounding by accident -- and on a figure above 999 it also produced a grouped
         * string whose comma strip was the only thing keeping the cast honest.
         */
        return $customer->aov();
    }

    /**
     * One customer's ledger figure out of the bulk-resolved set, or null when it has none.
     *
     * A MISSING ENTRY IS null, NOT ZERO, and the distinction is not theoretical: if the resolver
     * ever returns a shorter map than the collection it was handed, treating the gap as 0.0 would
     * quietly select every absent customer into "less than" and quietly drop them from "more
     * than". A figure nobody computed is not a figure of zero.
     */
    private static function ledgerFigure(array $ledger, int $customerId, string $which): ?float
    {
        $figures = $ledger[$customerId] ?? null;

        return $figures === null
            ? null
            : CustomerMoneyFigures::filterValue($figures, $which);
    }

    /**
     * ONE comparison, for every numeric field and every numeric operator.
     *
     * An unrecognised operator matches nothing, which is the same answer the original chains gave
     * for one — but now it is the stated default rather than the consequence of a branch somebody
     * forgot to write.
     */
    private static function compare(int|float $figure, string $operator, int|float $threshold): bool
    {
        return match ($operator) {
            'Less Than' => $figure < $threshold,
            'More Than' => $figure > $threshold,
            'Equal' => $figure == $threshold,
            default => false,
        };
    }
}
