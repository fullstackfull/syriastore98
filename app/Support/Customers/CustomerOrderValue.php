<?php

namespace App\Support\Customers;

use App\Models\Order;
use App\Support\Reports\ReportCurrencyNarrowing;

/**
 * `P05-04` — ONE CUSTOMER'S ORDER VALUE, THEIR ORDER COUNT AND THE AVERAGE OF THE TWO, COMPUTED
 * ONCE AND DENOMINATED.
 * =================================================================================================
 *
 * WHY THIS CLASS EXISTS: THE QUOTIENT WAS NOWHERE. `PHASE-05-METRIC-DEFINITIONS.md` §15.4 opened
 * with *"**There is no class**, and saying so is the point"* -- the average order value was
 * `total_spend ÷ orders` written out FIVE times, in `CustomerDataTable`'s `aov` closure,
 * `customer/filter.blade.php`, `CustomerListFilter::figureFor()` and twice inline in
 * `Api\DashboardController`. Each copy carried its own guard, its own rounding and its own idea of
 * what "no average" looks like, and two of them were reached by a shipped phone app while the other
 * three were on the merchant's desk. That is the duplication-of-a-figure hazard CLAUDE.md records
 * for model-caching docblocks, applied to arithmetic a merchant segments on.
 *
 * THREE DECISIONS ARE TAKEN HERE AND STATED IN §15.4 (`D-L-AOV-1`..`3`). Each replaces a question
 * that §15.4 previously recorded as open.
 *
 * ---------------------------------------------------------------------------------------------
 * 1. ATTRIBUTION IS `Customer::ownStoreOrders()`, ON EVERY SURFACE.
 * ---------------------------------------------------------------------------------------------
 *
 * This class never decides which orders are a customer's; it is HANDED the query, so there is
 * exactly one answer to that question in the product and it is the one `ownStoreOrders()` already
 * gave the web. The admin API used to sum and count on `customer_id` + `store_id` with no e-mail
 * fallback, so a customer whose orders carry no `customer_id` -- the ordinary state of someone who
 * checked out as a guest before registering -- read a real figure on the panel and `0` on the
 * phone. Worse, the API's own `ledger` block followed `ownStoreOrders()` already (GAP-156), so one
 * response reported money collected from orders its `orders` key said did not exist.
 *
 * WHICH RULE IS RIGHT was left open by GAP-156 as *"a real product question"*. It is decided here,
 * on the merchant's reading: the rule that FINDS the orders. A registered shopper's earlier guest
 * orders are genuinely theirs, the fallback only runs when nothing is directly attributed, and
 * `ownStoreOrders()` is already guarded against the blank-e-mail trap that would otherwise hand one
 * customer the store's whole guest book.
 *
 * WHAT IT EXCLUDES, stated because a merchant can only argue with a figure whose edges are
 * written down:
 *   - a guest order whose billing record carries NO e-mail is attributed to nobody, by design;
 *   - matching is EXACT e-mail equality -- no case folding beyond the database's own collation, no
 *     alias handling, no phone-number match;
 *   - the fallback is all-or-nothing: a customer with one directly-attributed order gets that one
 *     and no e-mail matches at all;
 *   - a reissue is never counted (`Order::withoutReissues()`, `DATA-007`), because
 *     `OrderReplacement::cancelAndReplace()` copies the original's `final_price` into a second row;
 *   - imported historical orders ARE counted: a merchant imports their history precisely so a
 *     customer's record is complete.
 *
 * ---------------------------------------------------------------------------------------------
 * 2. AN UNDEFINED AVERAGE IS `null`, NEVER `0`.
 * ---------------------------------------------------------------------------------------------
 *
 * `averageOrderValue()` answers `null` when there is no denominated order to average, and every
 * surface renders that as "Not available". The old guard was `if ($customer->total_spend() &&
 * $customer->Ordercount())` -- TRUTHINESS -- so `0` meant three different things on one screen: no
 * orders, orders worth exactly 0.00, and (once denomination arrived) orders in a currency this
 * figure cannot add. §15's ledger figures already send `null` for an unknown amount and the grid
 * already prints "Not available" beside this very cell, so this makes one row self-consistent
 * rather than inventing a convention.
 *
 * ---------------------------------------------------------------------------------------------
 * 3. THE MONEY IS DENOMINATED; THE COUNT IS NOT.
 * ---------------------------------------------------------------------------------------------
 *
 * `ReportCurrencyNarrowing` IS REUSED RATHER THAN RE-DECIDED, and the sentences come with it, so
 * the customer list and the sales report cannot drift about what a mixed-currency store is told.
 * It is fed one row per CURRENCY rather than one per order, which its own `accepts()` contract
 * permits -- that method is a predicate over an (amount, code) pair with a tally behind it, and
 * "call it once per order" is the caller's obligation not to count the same money twice, which a
 * grouped sum satisfies by construction.
 *
 * `A COUNT IS NOT DENOMINATED.` `orders()` holds every attributed order whatever currency it
 * recorded, because narrowing it would hide an order the merchant really received and leave them no
 * way to see that it existed. The AVERAGE divides by `valuedOrders()` -- the orders whose money is
 * in the numerator -- so the quotient's two halves carry one predicate. Dividing denominated money
 * by every order would under-state the average by exactly the proportion of foreign trade, which is
 * a wrong answer that looks plausible.
 *
 * ONE GROUPED QUERY, which is also why this is a value object rather than three methods. The
 * shipped code ran `ownStoreOrders()` -- itself a probe plus a query -- once per figure, three times
 * per grid row. This resolves all three figures from a single `GROUP BY currency_code`, and
 * `Customer::orderValue()` memoises it per model instance.
 *
 * `toBase()` IS DELIBERATE. `Order` is `Cachable`, and a `CachedBuilder` over a raw grouped
 * projection is a cache key nobody wants; dropping to the base query means these reads are always
 * live, which is the half that matters for a figure a merchant reconciles. It costs nothing: this
 * class only reads.
 */
final class CustomerOrderValue
{
    private function __construct(
        private readonly int $orders,
        private readonly int $valuedOrders,
        private readonly float $spend,
        private readonly ReportCurrencyNarrowing $money,
    ) {
    }

    /**
     * The figures for one attributed order set, denominated in $storeId's own currency.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $attributedOrders  the customer's orders, already attributed
     */
    public static function forOrders($attributedOrders, int $storeId): self
    {
        $money = ReportCurrencyNarrowing::forStore($storeId);

        /*
         * `withoutReissues()` HERE AND NOT IN THE CALLER, so that no future caller can ask this
         * class for a figure that double-counts a replacement. `ownStoreOrders()` returns the set
         * UNNARROWED on purpose -- its own docblock says so -- and both of its previous callers
         * applied this predicate themselves, which is one copy too many of a rule about money.
         */
        $rows = Order::withoutReissues($attributedOrders)
            ->toBase()
            ->selectRaw('currency_code as currency_code, COUNT(*) as order_count, COALESCE(SUM(final_price), 0) as amount')
            ->groupBy('currency_code')
            ->get();

        $orders = 0;
        $valuedOrders = 0;
        $spend = 0.0;

        foreach ($rows as $row) {
            $count = (int) ($row->order_count ?? 0);
            $amount = (float) ($row->amount ?? 0);

            $orders += $count;

            /* ONE `accepts()` CALL PER GROUP, and the answer is read from a local -- the same
               discipline the chart handlers follow per order, for the same reason: a second call
               would tally the same money twice in the disclosure. */
            if ($money->accepts(['currency_code' => $row->currency_code, 'final_price' => $amount])) {
                $valuedOrders += $count;
                $spend += $amount;
            }
        }

        return new self($orders, $valuedOrders, round($spend, 2), $money);
    }

    /** Every order attributed to this customer in this store, whatever currency it recorded. */
    public function orders(): int
    {
        return $this->orders;
    }

    /**
     * The orders whose money is in `spend()` -- the store's own currency, plus those that recorded
     * none. The AVERAGE's denominator, and never shown as "orders" to a merchant.
     */
    public function valuedOrders(): int
    {
        return $this->valuedOrders;
    }

    /** The value of those orders, in the store's own currency, before any payment is considered. */
    public function spend(): float
    {
        return $this->spend;
    }

    /**
     * The mean value of the orders `spend()` came from, or null when there are none to average.
     *
     * Rounded to two decimals, which is load-bearing rather than formatting: the list's `AOV Equal`
     * filter compares this figure, and an unrounded quotient is equal to almost nothing a merchant
     * can type.
     */
    public function averageOrderValue(): ?float
    {
        return $this->valuedOrders > 0
            ? round($this->spend / $this->valuedOrders, 2)
            : null;
    }

    /**
     * EVERYTHING A SURFACE MUST SAY BESIDE THE AVERAGE, as one line.
     *
     * WHY THE ABSENCE GETS A SENTENCE OF ITS OWN. "Not available" on its own is a state, not a
     * reason, and the two reasons an average is unavailable are different facts a merchant can act
     * on: nobody has ordered, or the orders are all in a currency this figure does not add. The
     * second is invisible without the shared disclosure that follows it, so a merchant with a
     * month of EUR trade would otherwise read a blank cell and conclude the data is broken.
     *
     * ONE SENTENCE FOR BOTH CASES, deliberately, rather than two: the second clause ("in the
     * currency this figure counts") is the honest statement of both, and the currency disclosure
     * that follows names the foreign trade whenever there is any. Two sentences would mean one of
     * them was wrong in half the cases, which is the guarded-disclosure rule
     * `ReportCurrencyNarrowing::note()` already applies within itself.
     */
    public function averageNote(): string
    {
        $note = $this->note();

        if ($this->averageOrderValue() !== null) {
            return $note;
        }

        return trim(
            __('No average yet: this customer has no order whose value is counted in the currency this figure uses.')
            . ' ' . $note
        );
    }

    /**
     * THE DENOMINATION RULE FOR ONE STORE, WITH NO CUSTOMER IN IT — the sentence the customer LIST
     * needs, because the list has one footer and many customers.
     *
     * The per-customer disclosures (`note()`, `averageNote()`) name AMOUNTS, which a table footer
     * cannot: every row has its own. What is shared by the whole table is the RULE, so that is what
     * this returns -- `ReportCurrencyNarrowing::note()` with nothing accumulated, which by its own
     * construction leaves the denomination sentence alone and drops the two sentences that would be
     * claims about trade this method knows nothing about. The sentence itself is not quoted in this
     * docblock, deliberately: `ReportFigureNoteIsTheOnlySourceTest` reads raw file bytes, comments
     * included, so prose about a single-homed sentence is a second home as far as that census is
     * concerned -- the census-reads-comments trap, in the file explaining the census.
     *
     * WHICH SENTENCE DEPENDS ON THE STORE, AND SINCE `D-L-CUR-1` NEITHER CASE IS SILENCE. A store
     * that configured a code is told its amounts are counted in it. A store that configured none is
     * told that its currency is NOT set and that the code shown came from what its orders recorded
     * -- which is `F4`'s rule kept rather than relaxed: the forbidden thing was ever stating an
     * inferred code as the merchant's choice, and that sentence states the opposite. '' is now
     * reached only when no store resolves at all, where there is no store to make a claim about.
     */
    public static function storeDenominationNote(int $storeId): string
    {
        return ReportCurrencyNarrowing::forStore($storeId)->note();
    }

    /**
     * `D-L-CUR-1`. WHETHER THIS STORE HAS CHOSEN THE CURRENCY ITS MONEY COLUMNS ARE IN.
     *
     * The customer list asks so that it can offer a LINK to the setting, which
     * {@see storeDenominationNote()} deliberately cannot carry: that sentence reaches CSV export
     * cells, and an `<a href>` inside one puts markup in a spreadsheet. So the sentence names the
     * screen in words and the screen -- which is not an export -- carries the anchor.
     *
     * A NON-POSITIVE STORE ID ANSWERS `true`, WHICH READS BACKWARDS AND IS RIGHT. The caller uses
     * this only to decide whether to OFFER THE FIX, and there is no store to fix: answering
     * `false` would put "set your store currency" in front of a principal who has no store. The
     * note is `''` in that case too, so the whole block is skipped and the two agree.
     */
    public static function storeCurrencyIsSet(int $storeId): bool
    {
        return $storeId <= 0 || ReportCurrencyNarrowing::forStore($storeId)->isConfigured();
    }

    /** The code `spend()` and `averageOrderValue()` are in. */
    public function code(): string
    {
        return $this->money->code();
    }

    /**
     * THE DISCLOSURE THESE FIGURES NEED, as one line, or '' when there is nothing to say.
     *
     * `ReportCurrencyNarrowing::note()`'s own sentences, so a merchant reads the same words about
     * the same limitation on the customer list and on the sales report, and nothing new is
     * translated. Each sentence is guarded on the fact it claims: a single-currency store is not
     * told about trade that never happened.
     */
    public function note(): string
    {
        return $this->money->note();
    }
}
