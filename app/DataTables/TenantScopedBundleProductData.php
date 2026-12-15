<?php

namespace App\DataTables;

use App\Models\Product;
use App\Support\Commerce\BundleProductMemberIds;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Workdo\BundleProduct\app\Models\BundleProduct;
use Workdo\BundleProduct\DataTables\BundleProductData;
use Yajra\DataTables\EloquentDataTable;

/**
 * MASTER PLAN `PRD-005` (`GAP-184`) — THE HISTORICAL BUNDLE **READ** ON THE MERCHANT'S OWN LIST
 * SCREEN, NARROWED TO THE STORE THAT OWNS THE ROW.
 * =================================================================================================
 *
 * Plan text: `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:258`, 04-A —
 * «باقات ثابتة ومرنة ومنتجات مكملة.»
 *
 * The last of the four parts of this slice. `ModuleResourceOwnershipGuard`'s ten `bundleproduct`
 * entries closed the ROW question; `App\Http\Middleware\BundleProductMemberOwnershipGuard` closed
 * the WRITE side of the REFERENCE question; `App\View\Composers\BundleProductStorefrontScope`
 * closed the PUBLIC read. Each of those recorded the same residual in writing, and
 * `BundleProductStorefrontReadTest::test_the_merchant_list_screens_member_names_are_contained_in_both_directions`
 * named this vehicle and the trap in it. This class is that residual closed.
 *
 * `PRD-005`'s flexible-bundle and pricing halves are owner questions. Nothing here reads, writes or
 * computes a price, a quantity or a bundle kind.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT LEAKED, AND WHY THE VENDORED `query()` BEING SCOPED WAS NOT ENOUGH
 *
 * `Workdo\BundleProduct\DataTables\BundleProductData::query()` IS store-scoped —
 * `$model->where('store_id', getCurrentStore())` — so a merchant lists only their OWN
 * `bundle_products` rows, and that is kept (see below). It answers the wrong question: **a row of
 * the caller's own store may NAME another tenant's product.** That is precisely what a write
 * before `BundleProductMemberOwnershipGuard` existed could do — the controller took
 * `$request->product_id` and `$request->bundle_products` with no ownership check while setting
 * `store_id` to `getCurrentStore()`, so the row landed in the caller's own tenant naming whatever
 * it liked. Both of the vendored cell builders then resolved those names with a BARE id:
 *
 *     ->editColumn('product_id', function ($product) {
 *         $pro = \App\Models\Product::find($product->product_id);          // (1) THE PARENT
 *         return $pro ? $pro->name : '';
 *     })
 *     ->editColumn('bundle_products', function ($product) {
 *         foreach (json_decode($product->bundle_products) as $productId) {
 *             $bundleProduct = \App\Models\Product::find($productId);      // (2) EACH MEMBER
 *             ...htmlspecialchars($bundleProduct->name)...
 *         }
 *     })
 *
 * `Product` is absent from `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()`
 * short-circuits and the scope adds NO predicate for any principal — `getGlobalScopes()` answering
 * `[StoreScope]` is the wrong question — and `null_tenant => 'open'` means an unresolved tenant
 * adds nothing either. So each `find()` reached every tenant's catalogue and printed the foreign
 * product's NAME in the caller's list. The reader is a signed-in merchant holding
 * `Manage Bundle Product` in their own store, so this is a merchant-to-merchant disclosure of a
 * catalogue entry's name, not the public one the storefront half was about.
 *
 * TWO MORE DEFECTS IN THE SAME TWO LINES, fixed here because the method had to be rebuilt anyway:
 *
 *   * **THE PARENT CELL WAS AN UNESCAPED RAW COLUMN.** `product_id` is named in
 *     `rawColumns(['action','product_id','bundle_products'])` and the vendored closure returned
 *     `$pro->name` as stored. A yajra DataTable escapes every cell that is NOT raw, so that one
 *     printed a merchant-written product name as markup — the shape of P1-SEC-80. The MEMBER cell
 *     already called `htmlspecialchars()`; the parent cell never did.
 *   * **A MALFORMED STORED LIST WAS A 500 FOR THE WHOLE SCREEN.** `bundle_products` is a nullable
 *     `string` with no shape constraint and the module `json_encode`s whatever the form posted, so
 *     `'not json'`, a bare `'7'` and `'"7"'` are states the column reaches. `foreach
 *     (json_decode(...))` over any of them is a `foreach` on a non-iterable, which Laravel's
 *     handler promotes to a 500 — and one such row took the list down for everybody in that store,
 *     the row's own owner included.
 *
 * =================================================================================================
 *  THE VEHICLE: A BINDING, AND THE TRAP IN IT
 * =================================================================================================
 *
 * `packages/workdo/` is vendored and is not edited. `BundleProductController::index()` takes the
 * module's DataTable by INJECTION, so `$this->app->bind(BundleProductData::class, self::class)` in
 * `App\Providers\AppServiceProvider` hands the controller this subclass — the mechanism P1-SEC-75
 * already uses for three Helpdesk lists and P1-SEC-69 for the Campaigns list. Bound by NAME:
 * nothing in the host loads either class, so it costs nothing while the module is off.
 *
 * **THE METHOD IS REBUILT AND `parent::dataTable()` IS NEVER CALLED, AND THAT IS THE WHOLE POINT.**
 * The tenancy skill's rule 2 records this as a measured mistake: *"a subclass that calls
 * `parent::dataTable()` and adds `editColumn()`s still RUNS every vendored closure first (yajra
 * keeps them all): a null-safe `?->` in the new closure was dead code and the vendored
 * `$ticket->createdBy->name` took the operator's list down."*
 *
 * **WHAT DELEGATING WOULD ACTUALLY COST, CORRECTED 2026-12-03 AGAINST VENDOR SOURCE.** This
 * paragraph used to say a scoped `editColumn` added after the vendored one "would be dead code
 * while the vendored unscoped `find()` printed the foreign name". That is BACKWARDS, and an
 * independent review of this very diff caught it. `DataTableAbstract::editColumn()` APPENDS to
 * `columnDef['edit'][]` without keying on the column name, and `DataProcessor::editColumns()`
 * compiles and `Arr::set`s EVERY registered closure in order -- so both closures run and the
 * LATER definition wins the printed value. Delegating would therefore not have leaked the name.
 * It would still have been wrong, for the reason the skill's own example is about: the vendored
 * closure RUNS, so its unscoped `Product::find()` queries execute for nothing and its
 * `foreach (json_decode(...))` over a malformed stored list still raises the warning
 * `HandleExceptions` promotes -- a 500 for the whole screen. The crash path alone justifies the
 * rebuild; the value-precedence story never did.
 * `BundleProductMerchantListReadTest::test_the_rebuilt_method_does_not_run_the_vendored_closures`
 * asserts that in both directions, and `tests/Unit/Packages/BundleProductRawSinksTest` pins the
 * vendored file by hash so an upstream change prompts a re-diff rather than silently leaving this
 * copy behind.
 *
 * **ONLY `dataTable()` IS REPLACED.** `query()` — the `store_id` predicate that lists the caller's
 * own rows and nobody else's — the HTML builder, the columns and the filename stay the vendored
 * ones, and a test pins `query()` as absent from this file so that replacing it later has to be a
 * decision rather than a side effect.
 *
 * =================================================================================================
 *  WHERE THE TENANT COMES FROM
 * =================================================================================================
 *
 * **FROM THE ROW, WHICH IS NEITHER REQUEST INPUT NOR A SECOND GUESS AT THE PRINCIPAL.** Each cell
 * is built for a `bundle_products` row that came out of `query()`, whose predicate is
 * `store_id = getCurrentStore()`; the row's own `store_id` is therefore the caller's store, and it
 * is a column rather than anything a request can choose. CLAUDE.md records that a predicate built
 * from caller-supplied input — `$request->store_id`, a query-string `store_id` — is not a tenant
 * check and has produced four separate defects; there is no request key anywhere below.
 *
 * `getCurrentStore()` is deliberately NOT called again here. It reads `auth()->user()->current_store`,
 * so it is derived from the principal and would be a correct answer, but asking twice is how two
 * answers come to disagree: the row the cell describes is the only thing that can say whose name
 * the cell may print. A row whose `store_id` says nothing prints nothing — see
 * {@see storeIdOf()}.
 *
 * No permission is checked here and no operator branch exists. The vendored `index()` demands
 * `Manage Bundle Product` before this class is reached, and the platform operator's own list is
 * whatever `getCurrentStore()` resolves for them — this class narrows a CELL to the row's store and
 * does not decide who may open the screen.
 *
 * **NOTHING IS WRITTEN AND NO HISTORICAL ROW IS CHANGED.** The foreign ids stay in the table.
 * Removing them is a data migration over live rows, which is an owner decision.
 *
 * =================================================================================================
 *  THE TWO WAYS THIS IS NOT BYTE-IDENTICAL TO THE VENDORED CELL
 * =================================================================================================
 *
 * This section said "THE ONE WAY" and named only the first until 2026-12-03, while
 * `memberNamesFor()`'s own docblock already stated the second -- two docblocks in one file
 * disagreeing, which an independent review caught. The method-level one was right.
 *
 * 1. A stored member list that names the SAME id twice printed two badges and now prints one:
 *    {@see \App\Support\Commerce\BundleProductMemberIds::fromStored()} de-duplicates, because the
 *    storefront reader it is shared with has to put the ids to one `whereIn`. The shipped form is a
 *    multi-select and cannot post a duplicate, so this is a row no legitimate write produces;
 *    printing one badge for one member is also the better answer.
 *
 * 2. A member whose PRODUCT ROW HAS BEEN DELETED printed an empty `<span class="badge …"></span>`
 *    with its `<br>` and now prints nothing at all. Unlike (1) this is a perfectly legitimate
 *    state: the module does not clean `bundle_products` when a product is deleted, so any store
 *    that has ever deleted a bundled product holds such a row. An empty badge is not information,
 *    so dropping it is the better answer here too -- but it is a REAL rendering change on
 *    ordinary data, not an impossible row, which is why pretending there was only one difference
 *    was the worse error of the two.
 *
 * Those are the only differences for a bundle whose every part belongs to the caller's store, and
 * `BundleProductMerchantListReadTest::test_an_ordinary_bundle_is_left_exactly_as_it_was` is the
 * control on the rest. The EXPORT and PRINT sinks are a separate matter, recorded at
 * `dataTable()`: `?action=csv|excel|pdf|print` reaches the same closures, so the parent column now
 * carries HTML entities into a spreadsheet cell where the vendored closure put the raw name. Same
 * trade as `TenantScopedCampaignsData`; escaping conditionally would be worse.
 */
final class TenantScopedBundleProductData extends BundleProductData
{
    /**
     * THE CELLS, WITH EVERY PRODUCT LOOKUP CARRYING A `store_id` AND THE MODULE'S OWN MARKUP KEPT.
     *
     * The structure is the vendored one on purpose — the same columns, the same `rawColumns` set,
     * the same badge classes, the same `filterColumn` closure — so that a merchant whose bundle is
     * entirely their own sees a byte-identical list. Only two things change: the two product
     * lookups carry a tenant predicate, and the data goes through `e()`.
     *
     * The escaping stays INLINE in the closures rather than moving into the helpers below, so that
     * what reaches the browser is visible at the sink: `DataTableRawColumnsTest` reads these
     * closures and requires an `e(` in each cell that claims to escape, and a helper that returned
     * pre-escaped markup would satisfy nobody reading the closure.
     *
     * `filterColumn('product_id', …)` IS CHANGED, and the sentence that stood here was the defect.
     * It said the closure "can only ever narrow the already-scoped `query()`" and was therefore
     * safe. That is true about ROWS and irrelevant to the leak, because NARROWING IS ITSELF THE
     * ANSWER: the row comes back or it does not, so `recordsFiltered` answered *"does store B's
     * product name contain <kw>"* for any historical row of the caller's own store, rebuilding
     * substring by substring exactly the name the cell above refuses to print. Found by
     * `tenant-authz-reviewer` on this diff -- the printed value was contained and the question was
     * not -- and then driven: the search box returned the row for a keyword present only in the
     * foreign `products.name`. `whereHas('product', …)` reaches `Product`, absent from
     * `scoped_models`, so the subquery carried no `store_id` for any principal.
     *
     * The predicate is `whereColumn`, not a third `getCurrentStore()` call: yajra's subquery is
     * already correlated to `bundle_products`, so comparing the two columns keeps the filter in
     * exact agreement with the cell's own row-derived tenant and costs nothing for a bundle whose
     * parent is the caller's own. `BundleProductMerchantListReadTest::test_the_search_box_does_not
     * _answer_questions_about_a_foreign_parents_name` drives the GLOBAL search box, with a positive
     * control on the merchant's own parent name so that breaking search outright cannot read as a
     * fix.
     */
    public function dataTable(QueryBuilder $query): EloquentDataTable
    {
        return (new EloquentDataTable($query))
            ->addIndexColumn()
            ->addColumn('action', function (BundleProduct $product) {
                return view('bundle-product::action', compact('product'));
            })
            ->editColumn('product_id', fn ($product) => e($this->parentNameFor($product)))
            ->editColumn('bundle_products', function ($product) {
                $html = '';

                foreach ($this->memberNamesFor($product) as $name) {
                    $html .= '<span class="badge rounded f-w-600 bg-light-success">' . e($name) . '</span><br>';
                }

                return $html;
            })
            ->filterColumn('product_id', function ($query, $keyword) {
                $query->whereHas('product', function ($q) use ($keyword) {
                    $q->where('name', 'like', "%{$keyword}%")
                        ->whereColumn('products.store_id', 'bundle_products.store_id');
                });
            })
            ->rawColumns(['action', 'product_id', 'bundle_products']);
    }

    /**
     * The name of the row's PARENT product, if that product belongs to the store that owns the row.
     *
     * `''` — not the name, and not a placeholder — whenever it does not: a row written before any
     * ownership guard existed can name another tenant's product as its parent, and the vendored
     * cell printed that tenant's name. An empty cell is what the vendored closure already produced
     * for a parent that had been deleted, so nothing new has to be understood by the reader.
     *
     * PUBLIC, and separate from the closure, for the reason
     * {@see \App\View\Composers\BundleProductStorefrontScope::membersFor()} is: every branch can
     * then be asserted directly, including the ones `query()`'s predicate means a request cannot
     * reach. The test drives the real route as well, so the wiring is measured and not assumed.
     */
    public function parentNameFor(BundleProduct $row): string
    {
        $storeId = $this->storeIdOf($row);

        if ($storeId === null) {
            return '';
        }

        $parentId = (int) $row->getAttribute('product_id');

        if ($parentId <= 0) {
            return '';
        }

        /*
         * ELOQUENT, NOT `DB::table()`, AND THE REASON IS NOT STYLE. This is the module's own
         * lookup with one predicate added, so the cell cannot disagree with the rest of the
         * product about which row it is, and the raw-entry-point inventory in
         * `tests/Feature/Tenancy` gains no new site. `Product` carries no `SoftDeletes`, so the
         * two spellings select the same rows, and its `StoreScope` is inert -- the predicate
         * below is the whole tenant control, not the scope.
         */
        return (string) (Product::query()
            ->where('id', $parentId)
            ->where('store_id', $storeId)
            ->value('name') ?? '');
    }

    /**
     * The names of the row's MEMBER products that belong to the store that owns the row, in the
     * order the row stores them.
     *
     * STORED ORDER, not the database's: the merchant chose it and the vendored cell printed it, so
     * re-ordering the badges would be a visible change to a merchant who has done nothing wrong.
     * A member the store does not own, or that no longer exists, is simply absent — which is what
     * the vendored cell already did for a deleted member, except that it printed an empty badge.
     *
     * @return list<string>
     */
    public function memberNamesFor(BundleProduct $row): array
    {
        $storeId = $this->storeIdOf($row);

        if ($storeId === null) {
            return [];
        }

        $stored = $row->getAttribute('bundle_products');

        $ids = BundleProductMemberIds::fromStored(is_string($stored) ? $stored : null);

        if ($ids === []) {
            return [];
        }

        $names = Product::query()
            ->whereIn('id', $ids)
            ->where('store_id', $storeId)
            ->pluck('name', 'id');

        $ordered = [];

        foreach ($ids as $id) {
            if ($names->has($id)) {
                $ordered[] = (string) $names->get($id);
            }
        }

        return $ordered;
    }

    /**
     * The store that owns this row, or NULL — and NULL fails closed in both callers.
     *
     * `bundle_products.store_id` is nullable, and the alternative to printing nothing for a row
     * that cannot say whose it is, is printing an unfiltered name. `query()`'s predicate means a
     * request does not reach such a row; `dataTable()` is a public method and a future caller
     * might.
     */
    private function storeIdOf(BundleProduct $row): ?int
    {
        $storeId = $row->getAttribute('store_id');

        if ($storeId === null) {
            return null;
        }

        $storeId = (int) $storeId;

        return $storeId > 0 ? $storeId : null;
    }
}
