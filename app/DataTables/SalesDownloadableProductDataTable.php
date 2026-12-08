<?php

namespace App\DataTables;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Button;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Html\Editor\Editor;
use Yajra\DataTables\Html\Editor\Fields;
use Yajra\DataTables\Services\DataTable;

class SalesDownloadableProductDataTable extends DataTable
{
    /**
     * THE ONE STORE THIS REPORT MAY READ — P05-19.
     * =============================================================================================
     *
     * `OperatorStoreSelection::reportStoreId()` and NOT `getCurrentStore()`, which is what both
     * halves of this class used to read. Two things follow from that difference, and both were
     * measurable defects:
     *
     *   1. `getCurrentStore()` (`app/Helper/helper.php`) ends in a HARD-CODED LITERAL 1 for a user
     *      whose `type` is `'super admin'` and whose `current_store` is empty, and store 1 is an
     *      ordinary merchant's tenant. The owner's direction of 2026-11-21 (GAP-223(b)) is that a
     *      storeless operator must NEVER default to it, and every report handler in
     *      `ReportController` already calls this helper. This report's predicate is not in that
     *      file, so the sweep that introduced the helper did not reach it.
     *   2. For any principal who resolves NO store the helper returns null, and
     *      `where('store_id', null)` compiles to `store_id IS NULL`. This database really holds
     *      rows with a null `store_id` — `tests/Support/Security/bin/report-null-store-orders.php`
     *      exists for exactly those orders — so the null was not "no rows", it was a different set
     *      of rows belonging to nobody. `NO_STORE = 0` is unreachable by any real `stores.id` and
     *      provably selects nothing; `OperatorStoreSelection`'s own docblock records why.
     *
     * ASKED ONCE, USED THREE TIMES. `query()`, the `products` join inside it, and the two cell
     * formatters all read this one method, so the row set and the cells cannot disagree about whose
     * report this is. A second spelling is how the two halves of one screen come to answer for two
     * different tenants.
     *
     * AND THE REFUSAL IS AN EMPTY TABLE, NOT A REDIRECT, which is the second of the two shapes
     * `OperatorStoreSelection`'s docblock sets out and the right one here. A yajra draw cannot
     * redirect: the client is a DataTables AJAX call expecting its own JSON envelope, so narrowing
     * the SCOPE gives a correctly-shaped empty result where inventing a status would break the
     * table. The sibling VIEW handlers in `ReportController` take the other shape — a redirect
     * carrying `session('error')` — because they can.
     */
    /**
     * MEMOISED PER DRAW, AND THAT IS A PERFORMANCE REPAIR RATHER THAN A STYLE CHOICE.
     *
     * The predicate used to be resolved ONCE, in `query()`. It is now also read by both cell
     * formatters, i.e. twice per `product_json` line per row. `getCurrentStore()` is free for a
     * merchant whose `current_store` is set, but for one whose column is empty it runs
     * `Store::where('created_by', $user->id)->first()` -- so an unmemoised helper would have turned
     * a single lookup into an N+1 over the page, on exactly the principal whose empty column this
     * slice is about. The value cannot change inside one request, because the principal cannot.
     */
    private ?int $reportStoreId = null;

    private function reportStoreId(): int
    {
        return $this->reportStoreId ??= \App\Support\Tenancy\OperatorStoreSelection::reportStoreId();
    }

    /**
     * The product named by one `product_json` line, resolved WITHIN this report's store.
     *
     * `Product` registers `App\Scopes\StoreScope` and carries `BelongsToStore`, but it is absent
     * from `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits
     * and the scope adds NO predicate for ANY principal — `getGlobalScopes()` answering
     * `[StoreScope]` is why checking that asks the wrong question. So `Product::find($id)` reached
     * every tenant's catalogue, and the two formatters below printed the resolved row's `name` and
     * its stored `downloadable_product` path. Same shape, same remedy and same reasoning as
     * `ReportController::reportSelectionWithinCurrentStore()`: resolve in SQL against `store_id`,
     * so a foreign id does not come back and there is nothing to print.
     *
     * A STORE ID OF 0 RESOLVES NOTHING, which is the fail-closed direction: `stores.id` is a
     * positive auto-increment, so no product can carry it.
     */
    private function productWithinReportStore($productId): ?Product
    {
        $id = filter_var($productId, FILTER_VALIDATE_INT);

        if ($id === false) {
            /* FILTER_VALIDATE_INT, not is_numeric: is_numeric accepts '5.9' and rejects '5abc',
               while MySQL coerces '5abc' to row 5 in a `WHERE id = ?` comparison. */
            return null;
        }

        return Product::where('id', $id)
            ->where('store_id', $this->reportStoreId())
            ->first();
    }

    /**
     * The variant named by one `product_json` line, bound to a product this store really owns.
     *
     * BOUND BY `product_id`, NOT BY `store_id`, and that is not a shortcut:
     * `product_variants.store_id` is NULLABLE (the 2024-01-01 migration), so a `store_id`
     * predicate would silently drop every legitimate variant whose column was never filled. The
     * product predicate above settles the tenancy, which is the same choice
     * `Api\DashboardController::createOrderViaApi()` records for the same pair of tables.
     *
     * `ProductVariant` registers no global scope at all, so without this the variant read was
     * strictly more open than the product one.
     *
     * AND REQUIRING THE PRODUCT FIRST COSTS A LEGITIMATE ROW NOTHING, which is the objection worth
     * answering because the `attachment` column used to print a variant's file whether or not the
     * product resolved. `product_variants.product_id` carries
     * `->onDelete('cascade')` (the 2024-01-01 migration), so a variant cannot outlive its product:
     * there is no row for which "the product is gone but the variant is mine". The `product_name`
     * column already behaved this way -- its variant name only ever printed inside
     * `if ($productModel)` -- so the two columns now agree instead of differing.
     */
    private function variantWithinProduct(?Product $product, $variantId): ?ProductVariant
    {
        $id = filter_var($variantId, FILTER_VALIDATE_INT);

        if ($product === null || $id === false || $id <= 0) {
            return null;
        }

        return ProductVariant::where('id', $id)
            ->where('product_id', $product->id)
            ->first();
    }

    /**
     * Build the DataTable class.
     *
     * @param QueryBuilder $query Results from query() method.
     */
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
        ->addColumn('order_id', function ($order) {
            return '<a href="' . route('order.view', \Illuminate\Support\Facades\Crypt::encrypt($order->id)) . '" class="btn btn-primary btn-sm text-sm" data-bs-toggle="tooltip" title="' . __('Invoice ID') . '"><span class="btn-inner--text">#' . e($order->product_order_id) . '</span></a>';
        })
        ->editColumn('product_name', function ($order) {
            /*
             * `orders.product_json` IS NULLABLE, and `json_decode(null, true)` is null, so this
             * `foreach` was handed null and threw. yajra formats INSIDE the draw and catches at
             * the top, so the blast radius was the WHOLE TABLE: every row replaced by
             * `{"recordsFiltered":0,"data":[],"error":"foreach() argument must be of type
             * array|object, null given"}`. One malformed order hid all the healthy ones behind a
             * raw PHP message. The neighbouring case was already anticipated -- the
             * `if (! is_array($product)) continue;` below guards a malformed ELEMENT -- what was
             * missing is the guard on the array itself. An order with nothing to list formats as
             * empty rather than being dropped: it exists and the merchant should see it.
             */
            $products = json_decode($order->product_json, true);
            $products = is_array($products) ? $products : [];
            $productNames = [];

            foreach ($products as $product) {
                if (!is_array($product)) continue;
                /* P05-19: resolved WITHIN this report's store. `Product::find()` /
                   `ProductVariant::find()` reached every tenant's catalogue — see
                   productWithinReportStore(). */
                $productModel = $this->productWithinReportStore($product['product_id'] ?? null);
                $variantModel = $this->variantWithinProduct($productModel, $product['variant_id'] ?? null);

                if ($productModel) {
                    $productNames[] = e($productModel->name) .  ($variantModel ? (' (' . e($variantModel->variant) . ')') : '') ;
                }
            }

            return implode('<br>', $productNames);
        })
        ->editColumn('created_at', function ($order) {
            return $order->created_at->toDateTimeString();
        })
        ->addColumn('customer', function ($order) {
            if ($order->is_guest == 1) {
                return __('Guest');
            } elseif ($order->customer_id != 0) {
                return !empty($order->CustomerData) ? ($order->CustomerData->first_name .' '. $order->CustomerData->last_name) : '';
            } else {
                return __('Walk-in-customer');
            }
        })
        ->addColumn('attachment', function ($order) {
            $output = '';
            // The same null `foreach` as `product_name` above, and the same whole-table blast
            // radius; see that formatter for why the guard belongs on the array, not the element.
            $products = json_decode($order->product_json, true);
            $products = is_array($products) ? $products : [];
            foreach ($products as $product) {
                if (!is_array($product)) continue;
                /* P05-19, the `attachment` twin of the `product_name` repair above. This column is
                   the sharper half: it printed the stored `downloadable_product` PATH of whatever
                   row the id named, as an <img src> the reader's browser then fetches. */
                $d_product = $this->productWithinReportStore($product['product_id'] ?? null);
                $variant = $this->variantWithinProduct($d_product, $product['variant_id'] ?? null);
                if (!empty($variant->downloadable_product)) {
                    $output .= '<img src="' . e(get_file($variant->downloadable_product)) . '" >';
                }
                if (!empty($d_product->downloadable_product)) {
                    $output .= '<img src="' . e(get_file($d_product->downloadable_product)) . '" >';
                }
            }
            return $output;
        })
        ->filterColumn('order_id', function ($query, $keyword) {
            $query->where('product_order_id', 'like', "%$keyword%");
        })
        ->filterColumn('customer', function ($query, $keyword) {
            if (stripos('Guest', $keyword) !== false) {
                // Filter for guest customers
                $query->where('is_guest', 1);
            } elseif (stripos('Walk-in-customer', $keyword) !== false) {
                // Filter for walk-in customers
                $query->where('customer_id', 0);
            } else {
                // Filter for registered customers (searching by name)
                $query->whereHas('CustomerData', function ($subQuery) use ($keyword) {
                    $subQuery->where('first_name', 'like', "%$keyword%")
                             ->orWhere('last_name', 'like', "%$keyword%");
                });
            }
        })
        ->filterColumn('product_name', function ($query, $keyword) {
            $query->whereRaw('
                EXISTS (
                    SELECT 1
                    FROM JSON_TABLE(product_json, "$[*]" COLUMNS (name VARCHAR(255) PATH "$.product_name")) AS jt
                    WHERE jt.name LIKE ?
                )
            ', ["%$keyword%"]);
        })
        // P1-SEC-80. The SHOPPER's name (`customer`, registration validates it as `required|string|max:255` and nothing more) and the timestamp are plain text: yajra escapes them. The three
        // cells that are markup (the order link, the product names joined with <br>, the attachment images) escape every value they interpolate.
        ->rawColumns(['order_id','product_name','attachment']);
    }

    /**
     * Get the query source of dataTable.
     */
    /**
     * ANA-002 / GAP-221. The period the merchant chose, or null for the unfiltered report.
     *
     * Set by `ReportController::OrderDownlodableReport()` on BOTH legs -- the page render and
     * yajra's AJAX draw go through the same route and the same handler, so the controller sets
     * this twice and the two legs cannot disagree about the window.
     */
    private ?\App\Support\Analytics\AnalyticsPeriod $period = null;

    public function forPeriod(?\App\Support\Analytics\AnalyticsPeriod $period): self
    {
        $this->period = $period;

        return $this;
    }

    public function query(Order $model): QueryBuilder
    {
        $storeId = $this->reportStoreId();

        return $model->newQuery()
        ->select('orders.*', 'products.name as product_name')
        /*
         * P05-19. THE JOIN CARRIES THE PREDICATE TOO, INSIDE THE `ON` CLAUSE.
         *
         * `orders.product_id` is a comma-joined STRING of ids, and it matched a `products.id` in ANY
         * tenant. The joined `products.name as product_name` is what the table SORTS and would
         * search on, so a foreign product's name was an ordering key here even though
         * `editColumn('product_name')` overwrites the displayed value.
         *
         * WHAT MATCHES IS ENGINE-DEPENDENT, and an earlier draft of this comment stated the SQLite
         * answer as universal. The independent review of this slice measured it: `product_id` is a
         * `string` column, so on **MySQL** `varchar = int` coerces and `'5,7'` becomes `5` — a
         * multi-line order DOES join, to its first product. On **SQLite**, the engine the suite
         * runs on, NUMERIC affinity cannot convert `'5,7'` and it never matches. So "this join
         * matches only a single-line order" was true of the test environment and false of
         * production.
         *
         * IN THE `ON` CLAUSE AND NOT AS A `WHERE`, deliberately, and the conclusion survives the
         * correction above: a `where('products.store_id', …)` on a LEFT JOIN is false for every
         * unmatched row and would silently turn this into an inner join. The blast radius is
         * narrower than the old comment claimed — on MySQL it drops every order whose FIRST product
         * id does not resolve inside this store, not every multi-line order — but it is still a
         * regression, and here a foreign match simply becomes NULL, which is what an unmatched join
         * already produced.
         */
        ->leftJoin('products', function ($join) use ($storeId) {
            $join->on('orders.product_id', '=', 'products.id')
                ->where('products.store_id', '=', $storeId);
        })
        ->where('orders.store_id', $storeId)
        /*
         * THE WINDOW JOINS THE STORE PREDICATE, it does not replace it: `Order` is not in
         * `config/tenancy.php`'s `scoped_models`, so nothing else would confine this.
         *
         * IT WINDOWS `order_date`, NOT THE `created_at` THIS TABLE DISPLAYS. Every other screen
         * in the reports centre windows `order_date`, and the merchant's own order list shows it
         * under the title "Date" -- a period meaning a different thing on one screen of one
         * centre is the defect this workstream exists to remove. The two coincide in practice
         * (every write site sets `order_date` to `now()` in the request that inserts the row, and
         * nothing edits it afterwards), so no row changes membership today; that the column on
         * display is still `created_at` is recorded on GAP-221 rather than changed here.
         */
        ->when($this->period !== null, fn ($query) => $query->whereBetween(
            'orders.order_date',
            [$this->period->from(), $this->period->to()]
        ));

    }

    /**
     * Optional method if you want to use the html builder.
     */
        public function html(): HtmlBuilder
    {
        return buildDataTable('sales-downloadable-product-table', $this->builder(), $this->getColumns());
    }

    /**
     * Get the dataTable columns definition.
     */
        public function getColumns(): array
    {
        return buildDataTableColumn([
            'order_id' => ['title' => __('Order Id')],
            'product_name' => ['title' => __('Product Name'), 'name' => 'product_name', 'addClass' => 'text-capitalize'],
            'customer' => ['title' => __('Customer'), 'addClass' => 'text-capitalize'],
            'attachment' => ['title' => __('Attachment')],
            'created_at' => ['title' => __('Timestamp')]
        ], false);
    }

    /**
     * Get the filename for export.
     */
    protected function filename(): string
    {
        return 'SalesDownloadableProduct_' . date('YmdHis');
    }
}
