<?php

namespace App\DataTables;

use App\Services\TableFilterMemory;
use App\Models\Coupon;
use App\Support\DsBadge;
use App\Models\Utility;
use App\Support\Metrics\CouponRedemptionsByCoupon;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Button;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Html\Editor\Editor;
use Yajra\DataTables\Html\Editor\Fields;
use Yajra\DataTables\Services\DataTable;

class CouponDataTable extends DataTable
{
    /**
     * Build the DataTable class.
     *
     * @param QueryBuilder $query Results from query() method.
     */
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
        ->addIndexColumn()
        ->editColumn('discount_amount', function (Coupon $coupon) {
            if ($coupon->coupon_type == 'flat' || $coupon->coupon_type == 'fixed product discount') {
                $icon = 'ti ti-currency-dollar';
            } else {
                $icon = 'ti ti-percentage';
            }
            return e($coupon->discount_amount) . '<i class="'.$icon.'"></i> '. __('Discount');
        })
        ->editColumn('coupon_expiry_date', function (Coupon $coupon) {
            return isset($coupon->coupon_expiry_date) ? Utility::dateFormat($coupon->coupon_expiry_date) : '';
        })
        /*
         * P4-F061's REMAINING MERCHANT-FACING HALF. `coupons.status` is written by four
         * merchant-facing editors and, since GAP-132, READ by the discount gate -- but this list
         * never showed it, so a merchant could not tell a live coupon from one they had switched
         * off without opening each edit modal in turn. `applyFilters()` above already honours
         * `ss_status`, so the screen was offering a filter on a value the same screen withheld.
         *
         * Through `DsBadge` and not hand-built markup, for the reason `CategoryDataTable` records:
         * the vendored theme's `bg-success`/`bg-danger` family was measured below AA in 44 of 56
         * readings across LTR/RTL x light/dark, and the helper is where the `ss-badge__dot` --
         * the second channel that keeps the badge from carrying its meaning in colour alone
         * (WCAG 1.4.1) -- is guaranteed. `DsBadge::render()` escapes the label, which matters
         * because this column is in `rawColumns()` and is therefore the last escaping layer.
         *
         * `In-Active` is the spelling the rest of this product uses for this state, and both
         * labels already exist in `ar.json` and `en.json`. Pinned by
         * `CouponListShowsItsStatusTest`, which drives the translator rather than a literal.
         */
        ->editColumn('status', function (Coupon $coupon) {
            return $coupon->status
                ? DsBadge::render('success', __('Active'))
                : DsBadge::render('danger', __('In-Active'));
        })
        /*
         * `MKT-001` (d) -- HOW MANY ORDERS ACTUALLY USED THIS COUPON.
         *
         * The traceability row: *"(d) PARTIALLY IMPLEMENTED -- marketing PERFORMANCE figures. No
         * per-coupon redemption count or revenue... The per-coupon redemption COUNT is buildable
         * now."* Before this the list showed what a coupon IS -- name, code, discount, limit,
         * expiry, status -- and nothing about whether anybody had taken it: a merchant could read
         * `coupon_limit` of 50 and had no way to learn that 3 had gone.
         *
         * `null` RENDERS AS "Not available", NEVER AS 0 -- `CustomerDataTable`'s rule for the
         * ledger money columns, and the reason is the same one in a different table. A 0 here is a
         * claim ("this coupon has never been used"), and for a store with no countable redemption
         * records it would be false for every row at once. {@see
         * \App\Support\Metrics\CouponRedemptionsByCoupon} decides which of the two this is, from
         * the store's own coverage, and `coupon/_redemption_coverage.blade.php` states it on the
         * screen beside the column.
         *
         * NO RATE. `coupon_limit` is one cell away and the division is NOT made: a redemption rate
         * needs a denominator nobody has defined, and the row records it as a decision rather than
         * work. `CouponListShowsRedemptionsTest::test_the_list_states_no_rate()` pins that.
         *
         * ONE QUERY PER DRAW, not one per row: the tally is resolved once for the page and read by
         * key. A per-row lookup would be the N+1 `CustomerDataTable`'s money columns could not
         * avoid and this one can, because the figure is a whole-store aggregate rather than a
         * per-model resolve.
         *
         * NOT IN `rawColumns()` -- it is a formatted integer or a translated phrase and yajra
         * escapes it, which is the right answer when nothing in the cell is ever markup.
         */
        ->addColumn('redemptions', function (Coupon $coupon) {
            $count = $this->redemptions()->countFor((int) $coupon->id);

            return $count === null ? __('Not available') : number_format($count);
        })
        ->addColumn('action', function (Coupon $coupon) {
            return view('coupon.action', compact('coupon'));
        })
        // P1-SEC-80. The coupon's name and code are plain text a staff member types, and the limit and the expiry are plain text: yajra escapes them. `discount_amount` is built here around an icon
        // and escapes the number. `status` is a DS badge built here, so it is raw AND has a
        // closure -- the shape DataTableRawColumnsTest requires -- and DsBadge escapes its label.
        ->rawColumns(['discount_amount','status','action']);
    }

    /** `MKT-001` (d). Memoised per draw; see {@see self::redemptions()}. */
    private ?CouponRedemptionsByCoupon $redemptions = null;

    /**
     * `MKT-001` (d). The per-coupon redemption counts for THIS draw, resolved once.
     *
     * THE STORE COMES FROM THE AUTHENTICATED PRINCIPAL, exactly as `query()` below takes its tenant
     * predicate: `getCurrentStore()`, never a request value. A non-positive id yields no counts
     * rather than every tenant's -- the class fails closed and says so.
     *
     * AND IT IS THE SAME CALL `query()` MAKES, WHICH IS THE POINT RATHER THAN A COINCIDENCE.
     * `getCurrentStore()` answers 1 for a platform operator with no `current_store` (measured in
     * `app/Helper/helper.php`), so the list this operator is served and the counts in it are about
     * the SAME store. A figure resolved from a different store than the rows beside it would be
     * worse than no figure: it would be a true number against the wrong list. That operator read
     * access is an existing owner decision (`CouponOperatorRightsTest`: read and export only) and
     * nothing here widens it.
     */
    private function redemptions(): CouponRedemptionsByCoupon
    {
        return $this->redemptions ??= CouponRedemptionsByCoupon::forStore((int) getCurrentStore());
    }

    /**
     * Get the query source of dataTable.
     */
    public function query(Coupon $model): QueryBuilder
    {
        return $this->applyFilters($model->newQuery()->where('store_id', getCurrentStore()));
    }

    /**
     * MKT-002's coupon filters. Called AFTER the tenant predicate and only ever ADDS predicates, so
     * this narrows a set already confined to the caller's own store and is not standing in for a
     * tenant check. Every value is checked against the vocabulary `TableFilterMemory` words, so the
     * list and its receipt cannot disagree about what is in force.
     */
    private function applyFilters(QueryBuilder $query): QueryBuilder
    {
        $request = request();

        /*
         * `is_string` on every read, the shape `ProductDataTable::applyFilters()` established and
         * states the reason for: `?ss_x[]=v` makes these arrays, and the next filter added here may
         * compare directly, which is where an array becomes an "Array to string conversion" and a
         * 500 from a query string. One guard per read makes the safe shape the default.
         *
         * AN UNRECOGNISED VALUE DECLINES RATHER THAN NARROWING TO NOTHING. A merchant whose url has
         * a typo sees the unfiltered list, not an empty one -- and the receipt stays silent for the
         * same value, so the screen and its wording agree.
         */

        $status = $request->query('ss_status');

        if (is_string($status) && in_array($status, ['0', '1'], true)) {
            $query->where('coupons.status', (int) $status);
        }

        $type = $request->query('ss_type');

        /* The three literals `coupons.coupon_type` actually stores, read off CouponController's own
           comparisons (`:60`, `:71`, `:102`). Not a guess and not a new vocabulary. */
        if (is_string($type) && in_array($type, ['percentage', 'fixed product discount', 'flat'], true)) {
            $query->where('coupons.coupon_type', $type);
        }

        $expiry = $request->query('ss_expiry');

        if (is_string($expiry) && in_array($expiry, ['expired', 'current'], true)) {
            /* `coupon_expiry_date` is a DATE, so a plain date comparison is exact here -- no
               endOfDay() needed, and adding one would be cargo-culted from the datetime columns.
               `current` is `>=` today: a coupon expiring TODAY has not expired yet. */
            $query->whereDate(
                'coupons.coupon_expiry_date',
                $expiry === 'expired' ? '<' : '>=',
                \Carbon\Carbon::now()->toDateString()
            );
        }

        $from = TableFilterMemory::parseDate($request->query('ss_from'));

        if ($from !== null) {
            $query->where('coupons.created_at', '>=', $from->copy()->startOfDay());
        }

        $to = TableFilterMemory::parseDate($request->query('ss_to'));

        if ($to !== null) {
            /* `endOfDay()`, because `created_at` is a DATETIME: a bare `<= '2026-03-17'` compares
               against midnight and drops everything recorded on the day the merchant typed. */
            $query->where('coupons.created_at', '<=', $to->copy()->endOfDay());
        }

        return $query;
    }

    /**
     * Optional method if you want to use the html builder.
     */
    public function html(): HtmlBuilder
    {
        return buildDataTable('coupon-table', $this->builder(), $this->getColumns());
    }

    /**
     * Get the dataTable columns definition.
     */
    public function getColumns(): array
    {
        return buildDataTableColumn([
            'coupon_name' => ['title' => __('Name'), 'addClass' => 'ss-dt-ident'],
            'coupon_code' => ['title' => __('Code')],
            'discount_amount' => ['title' => __('Discount'), 'addClass' => 'ss-dt-num'],
            'coupon_limit' => ['title' => __('Limit')],
            /* `MKT-001` (d). NOT ORDERABLE AND NOT SEARCHABLE, because the value is not in the
               query: it is a whole-store aggregate joined in afterwards, so yajra has no column to
               sort or filter on and offering either would be a control that silently does nothing. */
            'redemptions' => ['title' => __('Redemptions'), 'orderable' => false, 'searchable' => false, 'addClass' => 'ss-dt-num'],
            'coupon_expiry_date' => ['title' => __('Expiry Date')],
            'status' => ['title' => __('Status')],
        ]);
    }

    /**
     * Get the filename for export.
     */
    protected function filename(): string
    {
        return 'Coupon_' . date('YmdHis');
    }
}
