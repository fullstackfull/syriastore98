<?php

namespace App\Services;

use App\Support\Commerce\SingleTaxApplication;
use Illuminate\Support\Facades\DB;

/**
 * `GAP-143` (a) — THE READ-ONLY IMPACT ASSESSMENT FOR ORDERS ALREADY WRITTEN AT THE INFLATED TOTAL.
 * =================================================================================================
 *
 * AUTHORITY AND ITS HARD LIMIT. Owner ruling `docs/development/OWNER-RULINGS-2026-12-03.md` §1, the
 * historical-orders boundary, quoted in full because it is the whole contract of this class:
 *
 *   > *"Do not rewrite historical financial records, captured amounts, VAT disclosures or refunds
 *   > automatically. Prepare a read-only impact assessment and a separately authorized remediation
 *   > proposal. No retrospective refunds or production data changes are authorized."*
 *
 * **THIS CLASS CONTAINS NO WRITE OF ANY KIND.** It issues `select` statements through
 * `DB::table(...)` and returns arrays. It performs no `update`, `insert`, `delete`, `upsert`,
 * `increment`, `decrement`, `save` or `delete()`; it dispatches no event, queues no job, sends no
 * mail and touches no gateway. `HistoricalTaxOverchargeReportTest` asserts the absence by source
 * census in both directions, and asserts it behaviourally by counting the connection's write
 * statements across a full run.
 *
 * IT ALSO WRITES NOTHING THROUGH ELOQUENT ON PURPOSE, which is a second reason rather than a style
 * preference: `Order` is `Cachable`, so an Eloquent read here would warm a cache that a later
 * request in the same process serves, and `CLAUDE.md` records three measured false readings from
 * exactly that. A raw read cannot.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MEASURED IDENTITY, AND WHY IT IS AN IDENTITY RATHER THAN AN ESTIMATE
 * -------------------------------------------------------------------------------------------------
 * The pre-correction derivation added the band a second time and nothing else:
 *
 *     stored    final_price = gross_goods + delivery + tax_added
 *     corrected final_price = gross_goods + delivery          (the band is INSIDE gross_goods)
 *     =>  excess = tax_added = the value stored in `orders.tax_price`
 *
 * MEASURED on both shipped configurations of the reference fixture, 2 x 100.00 with 25.00 of
 * carriage:
 *
 *                       product_price  tax_price  delivery  final_price   corrected   excess
 *   exclusive, 10%            220.00      22.00     25.00       267.00      245.00     22.00
 *   inclusive, 10%            200.00      18.18     25.00       243.18      225.00     18.18
 *   the till, 10% (no ship)   220.00      22.00      0.00       242.00      220.00     22.00
 *
 * So for a clean row **the excess is the figure the row already carries in `tax_price`**, and this
 * class does not have to re-price a historical basket to state it — which matters, because a
 * historical basket CANNOT be re-priced: the product's price, its tax class, the band's rate and the
 * merchant's jurisdiction may all have changed since, and `Product::ProductPrice()` answers for
 * TODAY. Any report that re-derived a 2026-06 order's tax from today's tables would be fiction.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ROWS WHERE THAT IDENTITY DOES NOT HOLD ARE FLAGGED, NOT ESTIMATED
 * -------------------------------------------------------------------------------------------------
 * Owner ruling §1 Q2: *"Do not assume existing historical rows already follow this
 * representation."* They do not, and the honest answer to a row whose components cannot carry the
 * identity is to name it for individual review rather than to produce a number. Each disposition
 * below is a reason, and every row gets exactly one:
 *
 *   `excess_is_recorded_tax`   the identity holds: the row reconciles, `tax_price > 0`, no
 *                              discount, no return, and the writer was one the correction moved.
 *   `no_tax_recorded`          `tax_price` is 0 or null. Nothing was added, so nothing was
 *                              overcharged. The overwhelming majority: a store with no
 *                              `tax_methods` row.
 *   `guest_inclusive_already_correct`  `is_guest` and the store prices inclusively.
 *                              `Cart::cart_list_cookie()` carried `($is_inclusive_tax ? 0 : …)`,
 *                              so the GUEST reader already charged correctly under inclusive
 *                              pricing while the signed-in reader did not (`GAP-1392`). The excess
 *                              is 0 for this population and stating `tax_price` would be a false
 *                              claim of an overcharge.
 *   `discount_present`         a coupon or reward figure is recorded. The allocation changes the
 *                              taxable base, so the excess is bounded by `tax_price` but is not
 *                              equal to it.
 *   `return_present`           `return_price` is non-zero: part of the order has already been
 *                              refunded, so what the shopper actually paid is not `final_price`.
 *   `does_not_reconcile`       the components do not add up to the total, so they cannot be used to
 *                              state anything about it. `GAP-1394` and `GAP-1395` are the two known
 *                              causes (a reward redemption and a partial-payment deposit, neither
 *                              recorded in any component).
 *
 * `excess` IS REPORTED ONLY FOR `excess_is_recorded_tax`. Every other disposition carries
 * `excess => null`, and the totals sum only the rows that have one. A report that silently
 * contributed an estimate for a flagged row would be the thing this class exists not to be.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT DOES NOT DECIDE
 * -------------------------------------------------------------------------------------------------
 * Nothing here says a refund is owed. Whether an overcharge is refundable, to whom, in what
 * currency, net of what gateway fee, and with what VAT disclosure, is the owner's — and
 * `docs/development/phase-4/PHASE-04-GAP-143-HISTORICAL-IMPACT.md` carries the proposal as a
 * separately authorizable document. This class answers one question: *which rows, and how much,
 * stated only where the row's own components can state it.*
 */
final class HistoricalTaxOverchargeReport
{
    public const EXCESS_IS_RECORDED_TAX = 'excess_is_recorded_tax';

    public const NO_TAX_RECORDED = 'no_tax_recorded';

    public const GUEST_INCLUSIVE_ALREADY_CORRECT = 'guest_inclusive_already_correct';

    public const DISCOUNT_PRESENT = 'discount_present';

    public const RETURN_PRESENT = 'return_present';

    public const DOES_NOT_RECONCILE = 'does_not_reconcile';

    /** @var array<int, bool> store id => whether that store prices inclusively */
    private array $inclusiveByStore = [];

    public function __construct(private readonly OrderTotalReconciler $reconciler = new OrderTotalReconciler()) {}

    /**
     * One store's assessment.
     *
     * @param  int|string  $storeId  THE CALLER'S OWN STORE. This class authorises nothing: it reads
     *                               whichever store it is handed, exactly as
     *                               `SingleTaxApplication::forBasket()` does, so every caller must
     *                               derive the id from the authenticated principal and never from
     *                               request input. `Order` carries no global scope (`CLAUDE.md`'s
     *                               scoped-models table), so the predicate below is the ONLY tenant
     *                               check there is.
     * @return array<string, mixed>
     */
    public function forStore($storeId): array
    {
        $rows = DB::table('orders')
            ->select([
                'id', 'product_order_id', 'order_date', 'is_guest', 'store_id', 'order_source',
                'product_price', 'tax_price', 'delivery_price', 'coupon_price', 'return_price',
                'final_price', 'currency_code',
            ])
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->get();

        $assessed = [];
        $byDisposition = [];
        $excessTotal = 0.0;
        $excessRows = 0;

        foreach ($rows as $row) {
            $assessment = $this->assess($row);
            $assessed[] = $assessment;

            $byDisposition[$assessment['disposition']] =
                ($byDisposition[$assessment['disposition']] ?? 0) + 1;

            if ($assessment['excess'] !== null) {
                $excessTotal += $assessment['excess'];
                $excessRows++;
            }
        }

        ksort($byDisposition);

        return [
            'store_id' => (int) $storeId,
            'prices_inclusively' => $this->storePricesInclusively($storeId),
            'orders_read' => count($assessed),
            'by_disposition' => $byDisposition,
            'rows_with_a_stated_excess' => $excessRows,
            'stated_excess_total' => round($excessTotal, 2),
            /*
             * THE CURRENCIES THE TOTAL SPANS, because a sum across currencies is not money.
             * `orders.currency_code` is stamped per order, so a store that changed currency has a
             * total that cannot be added up — and saying so is the point of this key.
             */
            'currencies' => array_values(array_unique(array_map(
                static fn (array $a): string => (string) $a['currency_code'],
                array_filter($assessed, static fn (array $a): bool => $a['excess'] !== null)
            ))),
            'orders' => $assessed,
        ];
    }

    /**
     * One order row's disposition and, where its own components can state it, its excess.
     *
     * @param  object  $row  a raw `orders` row as `forStore()` selected it
     * @return array<string, mixed>
     */
    public function assess(object $row): array
    {
        $taxPrice = (float) ($row->tax_price ?? 0);
        $couponPrice = (float) ($row->coupon_price ?? 0);
        $returnPrice = (float) ($row->return_price ?? 0);

        $reconciled = $this->reconciler->reconcile([
            'product_price' => $row->product_price,
            'tax_price' => $row->tax_price,
            'delivery_price' => $row->delivery_price,
            'coupon_price' => $row->coupon_price,
        ], $row->final_price);

        $disposition = $this->dispositionFor($row, $taxPrice, $couponPrice, $returnPrice, $reconciled);

        return [
            'order_id' => (int) $row->id,
            'product_order_id' => $row->product_order_id,
            'order_date' => $row->order_date,
            'order_source' => $row->order_source,
            'is_guest' => (int) ($row->is_guest ?? 0),
            'currency_code' => $row->currency_code,
            'final_price' => round((float) $row->final_price, 2),
            'recorded_tax' => round($taxPrice, 2),
            'reconciles' => (bool) $reconciled['matches'],
            'disposition' => $disposition,
            'excess' => $disposition === self::EXCESS_IS_RECORDED_TAX ? round($taxPrice, 2) : null,
            /*
             * THE CORRECTED TOTAL IS STATED ONLY WHERE THE EXCESS IS. Elsewhere it would be a
             * number with no basis, and a reader of a spreadsheet does not see the disposition
             * column as clearly as they see a figure in a money column.
             */
            'total_if_corrected' => $disposition === self::EXCESS_IS_RECORDED_TAX
                ? round((float) $row->final_price - $taxPrice, 2)
                : null,
        ];
    }

    /**
     * THE ORDER OF THESE TESTS IS LOAD-BEARING and each one is ahead of the next for a reason.
     *
     * `no_tax_recorded` first: it is the majority and it is unambiguous — nothing was added.
     * `return_present` and `discount_present` next, because a row can both fail to reconcile AND
     * carry a discount, and "a discount changes the base" is the more useful thing to tell a human
     * than "the components do not add up". `does_not_reconcile` last of the exclusions, so it
     * reports only rows with no better explanation, which is what makes it a useful signal for
     * `GAP-1394`/`GAP-1395`.
     */
    private function dispositionFor(
        object $row,
        float $taxPrice,
        float $couponPrice,
        float $returnPrice,
        array $reconciled
    ): string {
        if ($taxPrice <= 0.0) {
            return self::NO_TAX_RECORDED;
        }

        if ((int) ($row->is_guest ?? 0) === 1 && $this->storePricesInclusively($row->store_id)) {
            return self::GUEST_INCLUSIVE_ALREADY_CORRECT;
        }

        if (abs($returnPrice) > 0.0) {
            return self::RETURN_PRESENT;
        }

        if (abs($couponPrice) > 0.0) {
            return self::DISCOUNT_PRESENT;
        }

        if (! $reconciled['matches']) {
            return self::DOES_NOT_RECONCILE;
        }

        return self::EXCESS_IS_RECORDED_TAX;
    }

    /**
     * Whether the store prices inclusively, memoised per store for the life of the report.
     *
     * READ FROM TODAY'S `tax_options`, AND THAT IS A STATED LIMIT RATHER THAN AN ASSUMPTION: a
     * merchant who switched this setting after an order was written is assessed under the setting
     * they hold now. The report cannot know otherwise — nothing records the setting per order — and
     * the alternative is to omit the only distinction that separates the already-correct guest
     * population from the overcharged one. It is named in the proposal document as the one input a
     * human has to confirm per store before any remediation.
     */
    private function storePricesInclusively($storeId): bool
    {
        $key = (int) $storeId;

        return $this->inclusiveByStore[$key]
            ??= SingleTaxApplication::pricingIsInclusive($storeId);
    }
}
