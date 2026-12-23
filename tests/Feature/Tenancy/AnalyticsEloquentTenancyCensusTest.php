<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Analytics\AnalyticsTenancyCensus;

/**
 * GAP-167 / P05-19 — THE ANALYTICS TENANCY CENSUS. `RawQueryTenancyInventoryTest`'s RULE, APPLIED
 * TO ELOQUENT, AND TO WHERE THE PREDICATE'S VALUE COMES FROM.
 * =================================================================================================
 *
 * WHAT THE ROW ASKS FOR, verbatim: "A census of every read of `Order`, `Visit` and the other
 * unscoped models in the analytics and report controllers, asserting a store predicate DERIVED FROM
 * THE PRINCIPAL on each: the raw-query inventory's rule applied to Eloquent, and to where the
 * predicate's value comes from rather than to whether a column name appears."
 *
 * WHY IT IS NEEDED, and why the existing inventory cannot answer it. `RawQueryTenancyInventoryTest`
 * attributes `DB::table('literal')` sites and says of itself, as its own first limit, that it counts
 * a statement as tenant-aware when the WORD `store_id` appears in it. GAP-167 records what that cost:
 * the operator dashboard's visit-log read said `whereNotNull('store_id')` and `pluck('store_id')`,
 * was filed as aware, and filtered nothing. It also "does not see an Eloquent read of an unscoped
 * model at all" -- and for these models there is no scope to see it for them:
 * `StoreScope::isActiveFor()` short-circuits for any model absent from `config/tenancy.php`'s
 * `scoped_models`, and `null_tenant => 'open'` adds nothing when no tenant resolves either. So an
 * Eloquent `Order::where(...)` in a report handler is exactly as reachable as a raw statement.
 *
 * WHAT THIS FILE IS AND IS NOT. It is a MEASUREMENT with a disposition per site shape, in both
 * directions: an undispositioned shape fails it, and a disposition for a shape that no longer exists
 * fails it too. It is NOT a clean bill of health -- `AnalyticsTenancyCensus`' four stated limits
 * apply to every figure here, and the first of them is that `principal` says where the value came
 * from and not that the predicate is the right one.
 *
 * WHY THE DISPOSITIONS ARE KEYED ON SHAPE AND NOT ON `file:line`. CLAUDE.md §6b: four inventories in
 * this repository are keyed on `file:line` and "ANY edit above one breaks them" -- measured twice in
 * one session, a 25-line comment shifting three inventories at once. `RawQueryTenancyInventoryTest`
 * made the same call for the same reason and says so: a file:line ratchet over another workstream's
 * files "would go red on every unrelated edit above them and would be deleted within a phase". So a
 * site is identified by its FILE, its `Model::call` and its verdict, with a COUNT -- exact, and
 * stable under an insertion. The line numbers are in the census object for a reader who wants them.
 */
final class AnalyticsEloquentTenancyCensusTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THE MEASURED TOTALS. Each verdict is defined in `AnalyticsTenancyCensus`' docblock.
     *
     * `principal` 126 is the figure the row asked to establish and it is a LOWER BOUND on safety,
     * not an upper bound on exposure: see LIMIT 1.
     */
    private const TOTALS = [
        /* 2026-12-04 [`DATA-007`, lane G-IAM]: +5 sites, and NOT five new reads of an unscoped
           model. `DATA-007` wrapped ten order aggregations in `Order::onlyNewSales()` /
           `Order::withoutReissues()` so a reissued or imported order stops counting as a new
           sale, and each wrapper is a second `Order::` call on a statement that already had
           one. The queries, their predicates and their store containment are unchanged; what
           moved is how many `Order::` call sites the census sees. */
        /* 187 -> 189: two of the wrappers sit on statements whose store predicate the census
           already traces to the principal, so they land in the verdict that needs no
           disposition -- `ReportController`'s two chart handlers. */
        /* 189 -> 183 [2026-12-05, `DATA-007` continued]: SIX call sites DELETED, not re-keyed and
           not newly unvouched. `order_reports_chart_data()` had its own `$TotalOrderCount` query in
           each of its five branches -- a separate window from the one every other figure in the
           branch uses -- and they are gone, the figure now being the count of the branch's own
           `$orders`. Five of those six carried `where('store_id', reportStoreId())` on the
           statement, which is why they were `principal`; the sixth is the `seven-day` one, which was
           already `Order::newSales`. Measured with this census's own class over both trees:
           `Order::query` 24 -> 9 (the fifteen un-narrowed sites), `Order::newSales` 31 -> 38
           (+8 conversions, -1 deletion), ReportController total 128 -> 120 -- so the whole movement
           is the eight deletions and NO SURVIVING READ BECAME INVISIBLE. */
        /* 183 -> 165 [2026-12-06, `P05-05`, lane L]: EIGHTEEN call sites DELETED -- nine in each
           chart handler's `seven-day` branch -- and not one read re-keyed or newly unvouched. That
           branch built each of seven dates' four money figures with its own
           `Order::newSales()->whereDate(...)->get()->sum(...)`, eight such statements plus a ninth
           `->count()` for the date's order count, all re-selecting rows the branch had ALREADY
           hydrated into `$ordersForDate` two statements above under the identical predicates: 56
           queries per request for data in memory. The money is now accumulated in that existing
           loop, which is what lets the currency decision be made per ORDER -- a `->sum('final_price')`
           over a fresh query cannot make it. Every deleted statement carried
           `where('store_id', reportStoreId())`, which is why all eighteen were `principal`; the
           surviving read is `$ordersForDate` itself, which carries the same predicate and is
           already counted. So the movement is eighteen deletions and NO SURVIVING READ BECAME
           INVISIBLE -- the same shape as the `189 -> 183` movement above, one step further. */
        /* 161 -> 160 [2026-12-17, `ANA-002`]: ONE principal site moved out of `ReportController`,
           not deleted and not newly unvouched. `showOrderStatusReport()` had its own
           `Order::where('store_id', OperatorStoreSelection::reportStoreId())->...->groupBy(...)`
           read -- `reportStoreId()`-derived, hence `principal` -- and that aggregation now lives
           in the shared `OrderStatusAnalytics::countsFor()` reader so the web panel and the
           admin-API door cannot disagree. Inside the reader the store id is a method PARAMETER, so
           the one surviving read is a `parameter` site, counted below (`parameter` 16 -> 17). The
           predicate is unchanged and still `reportStoreId()`-derived at the ReportController call
           site; what moved is which bucket the census sees it in. Net site count unchanged. */
        'principal' => 163, // 160 -> 163 [2026-12-19, P05-19 integration reconciliation]: +1 from a new already-watched-model read in the merchant-analytics admin-API door, and +2 from the two now-watched TaxMethod reads in the censused tax/analytics surfaces -- all three principal-derived (store from AdminApiStore::forPrincipal / a $storeId parameter), none a `none` exposure. Verified store-safe by the P05-19 one-pass review.
        /* 50 -> 47 [2026-12-07, p-h-saas integration, RE-MEASURED on the merged tree, not summed]:
           the lane's `Api/DashboardController` refactor (SAAS-004 createOrderViaApi + operator
           surfaces) removed three ownership-checked reads. All three were VOUCHED, so `vouched`
           moves 109 -> 106 and `TOTAL_SITES` 330 -> 327 below; no dangerous bucket moved (`none`,
           `route_store`, `request` all hold). The per-shape disposition map still matches live
           (its own test passes), so only these summary scalars move. */
        'ownership_checked' => 47,
        'route_store' => 9,
        /* 14 -> 15 [2026-11-29]: `P05-11` / §17 added `LoyaltyPointActivity::logged()`, one
           builder factory whose `whereIn(store_id, $storeIds)` comes from its `MetricScope`
           parameter -- the same shape as the two `MerchantAnalyticsFigures` rows above it. */
        /* 15 -> 16 [2026-12-06, `P05-14`]: the cross-tenant conversion rate's order count in
           `PlatformAnalyticsFigures::conversion()`, whose `whereIn(store_id, ...)` is the subset
           of the operator's own store list that has logged a page view -- derived from the screen's
           own read of the visit log, never from a request. The visit-log sites did NOT move: the
           three new visit breakdowns all go through one extracted reader (`groupedVisits()`) and
           `devices()` was converted onto it in the same change, so one site left and one arrived. */
        /* 16 -> 17 [2026-12-17, `ANA-002`]: the `OrderStatusAnalytics::countsFor()` reader's one
           `Order::where('store_id', $storeId)`, $storeId the entry parameter. It is the same read
           that left `principal` above (ReportController's status aggregation, extracted into the
           shared reader); both its callers derive the store from the principal -- the web panel
           passes `OperatorStoreSelection::reportStoreId()`, the admin-API door passes
           `AdminApiStore::forPrincipal($request, $principal)` -- so it is VOUCHED, dispositioned below. */
        'parameter' => 17,
        'no_store_column' => 6,
        /* 11 -> 13 [2026-12-04, `DATA-007`]: the two `Api/DashboardController` wrappers. Same
           two statements, same request-sourced `$storeId`, and BOTH handlers call
           `$this->resolveOwnedStore($storeId)` before the read -- measured at :9083 before
           :9150, and :11711 before :11786. See that shape's disposition. */
        /* 9 -> 8 [2026-12-22, R08-7]: `createStoreApi()` saves its store through
           `PlanEntitlements::saveOneMore()`, so its `Store::create()` is gone. */
        'request' => 8,
        /* 75 -> 76 on 2026-11-30 [ORD-008]: one more bare `Order::find()`, in the fulfilment-stage
           write endpoint. See that shape's disposition for why it reads as unvouched here while
           being gated by `OrderPolicy::updateStatus`. */
        /*
         * 76. The two movements that produced it, newest first, because a single trailing comment
         * contradicted the value on its own line and an independent review caught it:
         *   75 -> 76 [2026-11-30]: ORD-008's `Order::find()` in `updateFulfilmentStage`, counted
         *                          `none` because `Gate::forUser(` is not a PRINCIPAL_TOKEN --
         *                          honest under-vouching, named in its disposition.
         *   76 -> 75 [2026-11-26]: GAP-286 removed the anonymous platform-wide wishlist read;
         *                          see the note above its deleted disposition.
         */
        /* 76 -> 77 [2026-12-04, `DATA-007`]: ONE net. Two wrappers land here and one existing
           site is re-keyed away -- `HomeController`'s `Order::selectRaw` becomes
           `Order::newSales`, the same dead builder under a new call name. */
        /* 77 -> 75 [2026-12-05, `DATA-007` continued]: the two bare `$orders = Order::query();`
           lines in the two chart handlers' `year` branches became `Order::newSales()`. They were
           the only `Order::query|none` sites whose next statement is `$start = strtotime(...)`
           rather than the predicate, which is why the look-ahead could not vouch for them; after
           the conversion both land in `principal`. So this movement is two sites getting a BETTER
           verdict, not two reads disappearing -- the count moves because the shape key changed. */
        /* 75 -> 76 on 2026-12-05 [`INV-008`]: `shipmentGate()`'s `Order::find()`. The verdict
           is `none` because `Gate::forUser(` is not in `PRINCIPAL_TOKENS`, not because the
           site is unguarded -- the disposition below records what reading it found, and the
           census's own limit is named there rather than worked around here. */
        /* 76 -> 77 on 2026-12-06 [LANE N, admin-API brand/label picker]: `ProductBrandList()`'s
           one `ProductBrand::whereIn()`. The verdict is `none` because the predicate expression is
           `$this->tenantStoreIdsOf($store)` and `$this` is a variable with no binding, which
           `source()` reads as `unknown` and `classify()` maps to `none` -- NOT because the read is
           unguarded. `$store` on its own would have classified `principal`: it is bound two
           statements above by `$store = $this->resolveOwnedStore($request->store_id);`, a
           PRINCIPAL_TOKEN, with `storeAccessDenied()` on failure. A HELPER CALL IS ALWAYS AT LEAST
           AS WEAK AS `$this` HERE, so every future `$this->...($principal)` predicate lands in this
           verdict; the disposition below names the reading rather than widening the token list,
           which is the same choice the `Gate::forUser(` rows above made. */
        /* 76 -> 77 on 2026-12-06 [`ANA-003`(b)]: `CustomReportRun::compute()`'s one
           `Order::onlyNewSales($query)` call. The verdict is `none` because the argument is a
           `DB::table('orders')` BUILDER, so the look-ahead finds the store predicate on the
           statement that BUILT it rather than on this one -- the predicate is there and is
           `$storeId`-derived; the disposition below records the reading. */
        /* 165 -> 161 AND 13 -> 9 [2026-12-06, `P05-04`, lane L]: EIGHT SITES, ALL IN
           `Api\DashboardController`, ALL REMOVED, NONE ADDED, AND THE DELTA IS MEASURED SITE BY
           SITE rather than inferred from the totals -- `AnalyticsTenancyCensus::sitesIn()` run
           against the working copy and against `git show HEAD:<file>` in a shadow root:

             Order::where|principal|$storeId            2 -> 0
             Order::withoutReissues|principal|$storeId  2 -> 0
             Order::where|request|$storeId              5 -> 3
             Order::withoutReissues|request|$storeId    2 -> 0
             file total                               145 -> 137

           They are the lifetime-spend count and sum in `CustomerList()` (the `principal` four)
           and in `getCustomerOrdersApi()` (the `request` four), which `P05-04` replaced with
           `Customer::Ordercount()`/`::total_spend()`/`::aov()`. NOTHING IN THIS CENSUS'S SCOPE
           GAINED A SITE: the resolver lives in `app/Support/Customers/`, which is not in
           `AnalyticsTenancyCensus`'s file list, and neither is `app/Models/Customer.php`.

           ONE THING WORTH CARRYING, AND IT IS AN ARGUMENT FOR THE CHANGE RATHER THAN BOOKKEEPING:
           the two handlers held the SAME four-line expression and this census gave them DIFFERENT
           verdicts -- `principal` in one, `request` in the other -- because `$storeId` is assigned
           from `$request->store_id ?? getCurrentStore()` in the first and `$request->query(...)`
           in the second. A duplicated query is not even classified consistently by the instrument
           that watches it, which is the clearest case this file has for one resolver. */
        'none' => 79,
    ];

    private const TOTAL_SITES = 329;   // 330 -> 329 [2026-12-22, R08-7]: `createStoreApi()`'s `Store::create()` left. PRIOR: 327 -> 330 [2026-12-19, P05-19 integration reconciliation]: +3 principal reads (one merchant-analytics admin-API door + two now-watched TaxMethod reads), all store-scoped. PRIOR: 330 -> 327 [2026-12-07, p-h-saas integration]: DashboardController refactor removed 3 vouched ownership_checked reads; RE-MEASURED, not summed.
                                       // 329 -> 330 [2026-12-06, p-f-storefront integration]:
                                       // RE-MEASURED on the merged tree. CUST-003 routed storefront
                                       // brand selection through `StorefrontProductQuery::ids($request->get('product_brand'))`,
                                       // so HomeController's `ProductBrand::where()` site moved from the
                                       // `route_store` disposition (10 -> 9) to `none` (78 -> 79); the net
                                       // site count rose by one against the integration branch's pre-merge
                                       // literal because the merged ProductBrandList census surface carries
                                       // one additional unvouched `none` site. array_sum(TOTALS) == 330.
                                       // 353 -> 354 [2026-12-06, LANE N]: ProductBrandList()'s one
                                       // `ProductBrand::whereIn()`, dispositioned above.
                                       // 352 -> 353 [2026-12-05, `INV-008`]: shipmentGate()'s
                                       // one `Order::find()`, dispositioned above with the
                                       // reading that preceded the bump.
                                       // 360 -> 352 [2026-12-05]: the eight deleted sites above
                                       // 355 -> 360 [2026-12-04, `DATA-007`]: the five wrappers above   // 353 -> 354 [2026-11-29]: the one new `parameter` site above
                                       // 354 -> 355 [2026-11-30, ORD-008]: the one new `none` site,
                                       // the fulfilment-stage endpoint's `Order::find()`

    /**
     * EVERY SITE SHAPE THAT IS NOT `principal`, WITH ITS COUNT AND ITS REASON.
     *
     * The key is `<file>|<Model>::<call>|<verdict>`. A reason beginning "NOT VOUCHED FOR" is an
     * honest declaration that this slice did not establish the site's safety -- the count is
     * published so nothing is hidden, and the row names which census owns it.
     */
    private const DISPOSITIONS = [
        'app/Http/Controllers/Api/DashboardController.php|Category::where|request' => [1,
            'NOT VOUCHED FOR: request-sourced at the predicate itself with no gate in the same expression; a gate ELSEWHERE in the handler is NOT established either way'],
        'app/Http/Controllers/Api/DashboardController.php|DeliveryAddress::create|ownership_checked' => [1,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|DeliveryAddress::create|request' => [1,
            'NOT VOUCHED FOR: request-sourced at the predicate itself with no gate in the same expression; a gate ELSEWHERE in the handler is NOT established either way'],
        'app/Http/Controllers/Api/DashboardController.php|DeliveryAddress::where|ownership_checked' => [5,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Order::create|request' => [1,
            'NOT VOUCHED FOR: request-sourced at the predicate itself with no gate in the same expression; a gate ELSEWHERE in the handler is NOT established either way'],
        'app/Http/Controllers/Api/DashboardController.php|Order::find|none' => [3,
            /* 1 -> 2 on 2026-11-30 [ORD-008]: the fulfilment-stage write endpoint resolves its
               order with a bare `Order::find()` too. STILL "NOT VOUCHED FOR" HERE, AND THE REASON
               IS THE CENSUS'S OWN LIMIT RATHER THAN AN ABSENT CONTROL: that handler authorises
               through `Gate::forUser($actor)->allows('updateStatus', $order)`, i.e.
               `OrderPolicy::updateStatus`, whose `sameStore()` limb IS the tenancy control on the
               row -- and `Gate::forUser(` is not in `PRINCIPAL_TOKENS`. The census's own note on
               `resolveChangeableOrder(` says a helper nobody has added classifies as unvouched,
               "which is the safe direction for this census to be wrong in -- but it IS being
               wrong, and the dispositions say so". This is that, said. Adding the token would
               reclassify sites beyond this one, so it is named here rather than done quietly. */
            /* 2 -> 3 on 2026-12-05 [`INV-008`, owner Decision 8]: `shipmentGate()`, which both
               shipment-write endpoints call, is the SAME shape a third time -- a bare
               `Order::find()` authorised by `Gate::forUser($actor)->allows('updateStatus', $order)`.
               Read before registering, because a count that is bumped without reading the site is
               the failure this census exists to prevent: the handler establishes the PRINCIPAL
               first (`$actor instanceof User`, so a `Customer` or `DeliveryBoy` token that
               `custom.auth` admitted cannot enumerate `order_id` from 1), looks the row up second,
               and refuses a foreign order 403 through the policy, whose own ordering is
               operator-first. So the control is present and it is the policy, exactly as the two
               sites already here. A `store_id` predicate on the `find()` would be the WRONG remedy:
               it would make the operator's own cross-store access -- which the policy grants
               deliberately -- impossible, and it would turn a 403 into a "not found" for a foreign
               order, collapsing the deliberate trade documented at the handler. The honest fix for
               all three is to teach `PRINCIPAL_TOKENS` about `Gate::forUser(`, which reclassifies
               sites beyond these and is therefore a change of its own, not a rider on a feature. */
            'NOT VOUCHED FOR by this census: no store predicate in the window and no gate token it '
            . 'recognises. All THREE are in fact gated by OrderPolicy::updateStatus through '
            . 'Gate::forUser() -- the ORD-008 fulfilment-stage write and the two INV-008 shipment '
            . 'writes, which share shipmentGate() -- and PRINCIPAL_TOKENS does not name that call'],
        'app/Http/Controllers/Api/DashboardController.php|Order::orderBy|none' => [1,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Order::order_detail|none' => [1,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Order::order_detail|ownership_checked' => [2,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Order::order_status_change|none' => [1,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Order::select|none' => [3,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Order::where|none' => [3,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        /* 6 -> 4 [2026-12-06, `P05-04`, lane L]: the two `Order::where` sites of
           `getCustomerOrdersApi()`'s lifetime-spend count and sum, which now go through
           `Customer::Ordercount()`/`::total_spend()`. The remaining four are other handlers' and
           their reading is unchanged. */
        'app/Http/Controllers/Api/DashboardController.php|Order::where|request' => [4,
            'NOT VOUCHED FOR: request-sourced at the predicate itself with no gate in the same expression; a gate ELSEWHERE in the handler is NOT established either way'],
        /* REMOVED 2026-12-06 [`P05-04`, lane L]: both sites are gone, so the reason goes with
           them rather than outliving the thing it was written for -- which is this test's own
           stated failure mode for a stale disposition. Its reading is NOT discarded: the two
           `resolveOwnedStore()` gates it names still guard both handlers, and the AOV concern it
           opens with ("an AOV whose numerator and denominator disagreed would be a money figure
           nobody could reconcile") is what `P05-04` acted on -- the two halves now share one
           resolver and one predicate, so they cannot disagree. The row it carried read:

             [2, 'DATA-007, 2026-12-04. The lifetime-spend count and sum in CustomerList() and
              getCustomerOrdersApi(), each wrapped so the order COUNT and the order SUM exclude the
              same rows ... OWNERSHIP IS ESTABLISHED ... CustomerList calls
              $this->resolveOwnedStore($storeId) ... getCustomerOrdersApi calls it ...']

           Its four line citations had already gone stale, which is the second reason it is quoted
           rather than re-pointed: CLAUDE.md's convention is to cite a METHOD, and both methods are
           named above. */
        'app/Http/Controllers/Api/DashboardController.php|OrderBillingDetail::create|no_store_column' => [1,
            'a WRITE at :9037, not a read: the billing row of an order this handler has just created, keyed on that order own id'],
        'app/Http/Controllers/Api/DashboardController.php|OrderBillingDetail::where|no_store_column' => [2,
            'two sites. DeleteOrder:4350 is the third leg of the gated transaction above. :11042 reads EVERY tenant billing row for one email address -- where(email, $customer->email) with no store column and no join -- and the containment is the NEXT statement, Order::where(store_id, $storeId)->whereIn(id, $order_id), so no foreign order survives. Same shape as OwnedPathRawQueryInventoryTest own disposition: the tenant control is the comparison two lines later. RESIDUAL NAMED: the intermediate array holds another tenant name, email and order ids in memory and is not returned; a future line that returned or logged it would disclose them'],
        'app/Http/Controllers/Api/DashboardController.php|OrderCouponDetail::where|no_store_column' => [1,
            'DeleteOrder:4349, the same transaction and the same gate. THIS IS THE ONLY DIRECT READ OF OrderCouponDetail IN THE CENSUSED FILES: the coupon-discount tile a merchant reads does NOT come through here -- CouponRedemption joins FROM Metric::orders($scope), so the detail rows it sums are reachable only through orders the scope owns, and its docblock states that order_coupon_details has no store_id column for exactly this reason'],
        'app/Http/Controllers/Api/DashboardController.php|OrderTaxDetail::where|no_store_column' => [1,
            'DeleteOrder:4348, where(order_id, $order->id)->delete() inside one transaction. No store_id column exists on order_tax_details, so the tenancy is the ORDER: resolveOwnedStore($request->store_id) gates the handler and the order is resolved through that owned store BEFORE the child deletes, which the handler own comment records was once a live platform-wide defect -- any admin token deleted any order and its tax, coupon and billing rows by sending one integer'],
        'app/Http/Controllers/Api/DashboardController.php|Product::Sub_image|ownership_checked' => [1,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        /* `Api\DashboardController|Product::where|ownership_checked` WAS HERE AND IS GONE
           [2026-12-06, `GAP-1415`]: its one site was `indexAllPlan()`'s own product count, which
           reported the whole tenant's catalogue where every product-creation door counts one
           storefront. The handler now reads `PlanEntitlements`. The entry is REMOVED rather than
           set to 0, because this map is compared as a SET and a zero would be a key the census
           never produces. */
        'app/Http/Controllers/Api/DashboardController.php|Product::where|request' => [1,
            'NOT VOUCHED FOR: request-sourced at the predicate itself with no gate in the same expression; a gate ELSEWHERE in the handler is NOT established either way'],
        'app/Http/Controllers/Api/DashboardController.php|ProductBrand::slugs|ownership_checked' => [1,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|ProductBrand::where|none' => [4,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|ProductBrand::whereIn|none' => [1,
            'VOUCHED FOR, under-classified by this census: ProductBrandList() reads whereIn(store_id, $this->tenantStoreIdsOf($store)) where $store is the return of resolveOwnedStore($request->store_id) -- gated, with storeAccessDenied() on failure -- and tenantStoreIdsOf() derives the merchant-tenant store set from it. The verdict is none only because $this carries no binding, so the expression reads unknown; the census cannot see through a helper call'],
        'app/Http/Controllers/Api/DashboardController.php|ProductImage::where|ownership_checked' => [3,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|ProductVariant::where|ownership_checked' => [1,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|ProductVariant::withoutGlobalScopes|ownership_checked' => [2,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Store::find|none' => [4,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Store::query|none' => [1,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Store::slugIsReserved|ownership_checked' => [1,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Store::where|none' => [3,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Store::where|ownership_checked' => [2,
            // 2026-12-06, `GAP-1415`: one site fewer. `indexAllPlan()` counted this
            // quota itself and disagreed with the door that enforces it; it now reads
            // `PlanEntitlements`. See the `ownership_checked` note in TOTALS.
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Testimonial::AvregeRating|ownership_checked' => [2,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Testimonial::find|ownership_checked' => [1,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|User::find|none' => [6,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|User::find|ownership_checked' => [2,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|User::slugs|none' => [1,
            'NOT VOUCHED FOR: no store predicate in the window and no gate token in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|User::where|ownership_checked' => [1,
            // 2026-12-06, `GAP-1415`: one site fewer. `indexAllPlan()` counted this
            // quota itself and disagreed with the door that enforces it; it now reads
            // `PlanEntitlements`. See the `ownership_checked` note in TOTALS.
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/Api/DashboardController.php|Wishlist::where|ownership_checked' => [1,
            'resolveOwnedStore()/resolveChangeableOrder() gate present in the handler'],
        'app/Http/Controllers/HomeController.php|Category::select|none' => [1,
            'NOT VOUCHED FOR: storefront predicate on a $store this census could not trace in one step'],
        'app/Http/Controllers/HomeController.php|Category::where|none' => [3,
            'NOT VOUCHED FOR: storefront predicate on a $store this census could not trace in one step'],
        'app/Http/Controllers/HomeController.php|Category::where|route_store' => [1,
            'storefront: the route slug resolved the store'],
        'app/Http/Controllers/HomeController.php|Category::with|none' => [1,
            'NOT VOUCHED FOR: storefront predicate on a $store this census could not trace in one step'],
        'app/Http/Controllers/HomeController.php|DeliveryAddress::where|none' => [1,
            'NOT VOUCHED FOR: a shopper address read; the storefront census owns it'],
        'app/Http/Controllers/HomeController.php|Order::order_detail|route_store' => [1,
            'storefront: the route slug resolved the store'],
        'app/Http/Controllers/HomeController.php|Order::newSales|none' => [1,
            'THE SAME SITE AS the former Order::selectRaw|none row, re-keyed on 2026-12-04 because DATA-007 prefixed the order-source scope: Order::selectRaw(...) became Order::newSales()->selectRaw(...). The disposition it inherits is unchanged and still measured -- dead builder: overwritten by the next line, which carries getCurrentStore(). Recorded as a re-key rather than silently swapped, because a disposition that appears while another disappears is indistinguishable from a census losing a site'],
        'app/Http/Controllers/HomeController.php|Order::where|none' => [1,
            'NOT VOUCHED FOR: storefront predicate on a $store this census could not trace in one step'],
        'app/Http/Controllers/HomeController.php|OrderBillingDetail::where|no_store_column' => [1,
            'storefront order lookup at :1580: where(order_id, $candidate->id)->value(email) inside a loop over Order::where(product_order_id, ...)->where(store_id, $store->id), so every candidate is already scoped to the route resolved store'],
        'app/Http/Controllers/HomeController.php|Product::productSalesTag|route_store' => [2,
            'storefront: the route slug resolved the store'],
        'app/Http/Controllers/HomeController.php|Product::where|none' => [8,
            'NOT VOUCHED FOR: storefront predicate on a $store this census could not trace in one step'],
        'app/Http/Controllers/HomeController.php|ProductBrand::where|none' => [4,
            'NOT VOUCHED FOR: storefront predicate on a $store this census could not trace in one step'
            . ' (3 -> 4, and ProductBrand::where|route_store 1 -> 0 [p-f-storefront integration'
            . ' 2026-12-06]: CUST-003 routed the brand selection through'
            . ' StorefrontProductQuery::ids($request->get(\'product_brand\')), so the route-slug'
            . ' predicate this census had traced is no longer the spelling at that site; re-measured'
            . ' on the merged tree per CLAUDE.md, NOT summed from the two lanes)'],
        'app/Http/Controllers/HomeController.php|ProductVariant::where|route_store' => [5,
            'storefront: the route slug resolved the store'],
        'app/Http/Controllers/HomeController.php|Store::find|none' => [6,
            'host-to-store resolution, before any principal: the host is the tenant selector'],
        'app/Http/Controllers/HomeController.php|Store::query|none' => [1,
            'host-to-store resolution, before any principal: the host is the tenant selector'],
        'app/Http/Controllers/HomeController.php|Testimonial::where|none' => [1,
            'NOT VOUCHED FOR: storefront predicate on a $store this census could not trace in one step'],
        'app/Http/Controllers/HomeController.php|User::find|none' => [5,
            'the resolved store owner or the signed-in user own row, by id'],
        /* `HomeController.php|Wishlist::with|none` stood here, dispositioned as "REGISTERED SEPARATELY BY THE COORDINATOR AND NOT FIXED HERE: wishlist() reads EVERY wishlist row on the platform anonymously". It is gone because `3276bcfef` (GAP-286) REMOVED that read rather than scoping it, so the disposition had become a reason outliving the thing it was written for -- which this test's own message calls "how a security assertion becomes decoration". The site was read, not the number adjusted: all that survives at HomeController.php:2362 is a comment recording what was removed, and the census strips comments, which is why the measurement no longer sees it. */
        'app/Http/Controllers/ReportController.php|Category::find|ownership_checked' => [11,
            'merchant: id set narrowed to the current store by reportSelectionWithinCurrentStore(); operator: admitted unnarrowed by its own limb, same privilege level; GATE ATTRIBUTION IS PER-METHOD AND NOT PER-ARM -- a declared mutation in mutate-gap167.py shows that deleting one of the four gate calls in this one method moves no number'],
        /* SHAPE CHANGED 2026-12-01 and the KEY was re-pointed, not the verdict. This read
           `ReportController.php|Order::selectRaw|none` until `38c994133` replaced the file's
           MySQL-only constructs with portable Eloquent, so the same three sites now present as
           `Order::query`. The DISPOSITION was re-verified at each site rather than carried over:
           `Order::query()` at :128, :159 and :212 is narrowed in place by the very next statement,
           which carries `->where('store_id', OperatorStoreSelection::reportStoreId())` -- a query
           builder is mutable, so the predicate applies without reassignment. Count 3 and verdict
           `none` are unchanged because neither the number of sites nor their scoping moved; only
           the method name did. The old wording said "overwritten by the next line", which was
           always loose -- the builder is narrowed, not replaced -- and is corrected here. */
        'app/Http/Controllers/ReportController.php|Order::query|none' => [1,
            'store-scoped by the NEXT statement, which narrows this builder in place with '
            . 'reportStoreId(); verified at all three sites on 2026-12-01. 3 -> 1 on 2026-12-05: '
            . 'the other two were the two chart handlers\' `year` branches, where the next '
            . 'statement is $start = strtotime(...) and the predicate is one further on -- which is '
            . 'why the look-ahead would not vouch for them. Both are now Order::newSales() and land '
            . 'in `principal`, so they left this bucket by being vouched for rather than by being '
            . 'removed. The one that remains is the third site, unchanged'],
        'app/Http/Controllers/ReportController.php|ProductBrand::find|ownership_checked' => [10,
            'Category::find twin: ProductBrand carries NO scope at all, and the same reportSelectionWithinCurrentStore() gate narrows the id set; same operator limb; same per-method attribution limit, and this is the shape the declared mutation measures'],
        'app/Http/Controllers/ReportController.php|ProductVariant::where|none' => [3,
            'narrowed by a parent product already scoped to reportStoreId(); the variant store_id column is not also asserted'],
        'app/Services/Reports/ScheduledReportRunner.php|Store::find|none' => [1,
            'the stored schedule row own store_id; no request and no caller-supplied id'],
        'app/Services/Reports/ScheduledReportRunner.php|User::find|none' => [1,
            'the schedule owner, read to re-check the permission at send time'],
        'app/Support/Analytics/OrderStatusAnalytics.php|Order::where|parameter' => [1,
            'ANA-002, 2026-12-17. where(store_id, $storeId) in the same expression that names the '
            . 'table; $storeId is the countsFor() entry parameter and both callers derive it from '
            . 'the principal -- ReportController::showOrderStatusReport() passes '
            . 'OperatorStoreSelection::reportStoreId(), OrderStatusAnalyticsApiController passes '
            . 'AdminApiStore::forPrincipal($request, $principal). The optional period window JOINS '
            . 'the store predicate, never replaces it. This is the read that left `principal` when '
            . 'the aggregation was extracted from ReportController into this shared reader'],
        'app/Support/Metrics/MerchantAnalyticsFigures.php|Order::orderSourceLabel|none' => [1,
            'not a query: a static label helper on the model class'],
        'app/Support/Metrics/MerchantAnalyticsFigures.php|Order::query|parameter' => [5,
            'where(store_id, $storeId); $storeId is the entry parameter, fed only from getCurrentStore() or a schedule row'],
        /* 3 -> 2 on 2026-12-05. The third site was `visitCoverageStart()`'s MIN(created_at),
           which `ANA-004`(f) moved whole into `App\Support\Metrics\VisitCoverage` so a second
           surface could ask the same question; it appears below under that file with the same
           verdict and the same predicate. Nothing was removed and no site lost its `where`,
           which is why the verdict totals did not move -- the row below is the same site. */
        'app/Support/Metrics/MerchantAnalyticsFigures.php|Visit::query|parameter' => [2,
            'where(store_id, $storeId); $storeId is the entry parameter, fed only from getCurrentStore() or a schedule row'],
        'app/Support/Metrics/Metric.php|Order::onlyNewSales|none' => [1,
            'DATA-007, 2026-12-04. Metric::newSales() is `Order::onlyNewSales($this->orders($scope))` -- the ONE place every GMV entry point inherits the new-sale exclusion from, which is why it is in the metric base class rather than copied into each figure. The verdict is `none` because the static call carries no store predicate IN ITS OWN EXPRESSION, and that is the honest reading: the containment is the ARGUMENT. Order::orders($scope) is the scope-derived builder this whole file is built on, already counted as a `parameter` site in both figures classes, and onlyNewSales() only adds `replaced_order_id IS NULL` and an order_source predicate -- it can narrow a row set and cannot widen one, so it cannot reach a tenant the passed builder did not already allow'],
        'app/Support/Metrics/PlatformAnalyticsFigures.php|Order::orderSourceLabel|none' => [1,
            'not a query: a static label helper on the model class'],
        'app/Support/Metrics/PlatformAnalyticsFigures.php|Order::query|parameter' => [2,
            'whereIn(store_id, $storeIds) from the operator scope; MetricScope refuses an empty '
            . 'list. 1 -> 2 on 2026-12-06 (`P05-14`): the conversion rate\'s order count, whose '
            . 'store list is the ATTRIBUTED subset -- the stores the visit log has rows for, read '
            . 'by this class itself. It is narrower than the operator scope and comes from the '
            . 'same screen, so it is the same verdict for a stricter predicate; a non-attributed '
            . 'store would contribute a numerator with no denominator, which is why the subset '
            . 'exists at all'],
        'app/Support/Metrics/PlatformAnalyticsFigures.php|Store::query|none' => [3,
            'deliberately cross-tenant: the operator screen, whose measurement IS every tenant'],
        'app/Support/Metrics/PlatformAnalyticsFigures.php|Visit::query|parameter' => [4,
            'whereIn(store_id, $storeIds) from the operator scope; MetricScope refuses an empty list'],
        'app/Support/Metrics/StoreInventoryValuation.php|Product::disableCache|parameter' => [1,
            'whereIn(products.store_id, $storeIds) from the metric scope'],
        'app/Support/Metrics/LoyaltyPointActivity.php|LoyaltyPointTransaction::query|parameter' => [1,
            'whereIn(loyalty_point_transactions.store_id, $storeIds) from the metric scope, in the same expression that names the table; one builder factory feeds all eight aggregates so there is no second shape, and MetricScope refuses an empty list'],
        'app/Support/Metrics/StoreInventoryValuation.php|ProductVariant::disableCache|none' => [1,
            'window ended at a semicolon inside the join closure; the statement carries two store predicates and a whereColumn'],
        'app/Support/Reports/CustomReportRun.php|Order::onlyNewSales|none' => [1,
            '`ANA-003`(b). The call is `Order::onlyNewSales($query)` -- a POPULATION filter applied '
            . 'to a builder, not a read of its own: it adds the `DATA-007` exclusions (reissues and '
            . 'the non-sale sources) and no store predicate, by design, because it is shared by '
            . 'every surface and none of them agree on how the tenant is named. The verdict is '
            . '`none` because the look-ahead reads the statement the call is ON, and the store '
            . 'predicate is on the statement that BUILT the builder two lines above: '
            . '`DB::table(\'orders\')->where(\'orders.store_id\', $storeId)`. `$storeId` comes from '
            . '`MerchantAnalyticsController::resolveStore()` on the screen path and from the '
            . 'schedule row\'s own `store_id` on the runner path -- never from request input, which '
            . 'is asserted in both directions (a posted `store_id` is ignored; two stores holding '
            . 'the same report NAME get their own figures). So this is the census\'s own window '
            . 'limit, not an unguarded read, and the figures themselves are pinned against a '
            . 'second tenant\'s 5,000.00 order in `CustomReportArithmeticTest` and '
            . '`CustomReportScheduleTest`'],
        'app/Support/Metrics/VisitCoverage.php|Visit::query|parameter' => [1,
            'ANA-004(f). where(store_id, $storeId) in the same statement as the MIN(created_at); '
            . '$storeId is the only constructor input, it is REFUSED when not positive (so the '
            . 'open-ended "no store" read that `null_tenant => open` would otherwise permit cannot '
            . 'be expressed), and the one caller is MerchantAnalyticsFigures::forStore(), whose own '
            . 'store argument this file already vouches for in '
            . 'test_the_merchant_figures_entry_point_takes_its_store_from_the_principal. This is '
            . 'the site that left MerchantAnalyticsFigures above, carried over unchanged'],
    ];

    private function census(): AnalyticsTenancyCensus
    {
        return new AnalyticsTenancyCensus(base_path());
    }

    /**
     * THE PREMISE, AND IT IS A REACHABILITY ASSERTION. The tenancy skill's §7: "Add a reachability
     * assertion, so a rename cannot make the scan pass vacuously." A census whose pattern stops
     * matching reads exactly like one that looked and found nothing -- which happened twice while
     * this file was being written, costing 79 then 11 false "unscoped" verdicts.
     */
    public function test_the_premise_that_the_census_reads_the_tree_and_finds_the_known_shapes(): void
    {
        $census = $this->census();

        $this->assertNotSame([], $census->files(), 'the census read no files at all');

        foreach ($census->files() as $relative) {
            $this->assertFileExists(base_path($relative));
        }

        $sites = $census->sites();

        $this->assertGreaterThan(200, count($sites),
            'the census found almost nothing, which is what a broken pattern looks like');

        /* The two shapes this codebase really writes, one static and one instance. The static form
           is 33 sites in `ReportController` alone and the first version of the pattern could not
           see it. */
        $shapes = [];

        foreach ($sites as $site) {
            $shapes[$site['model'] . '::' . $site['call']] = true;
        }

        foreach (['Order::where', 'Order::query', 'Visit::query', 'Store::query'] as $shape) {
            $this->assertArrayHasKey($shape, $shapes,
                "the census no longer finds any {$shape} site, so its pattern has stopped matching "
                . 'the code rather than the code having stopped doing it');
        }
    }

    /**
     * AND COMMENTS CANNOT SATISFY OR BREAK IT. CLAUDE.md §3 records eight occasions a census was
     * satisfied -- or broken -- by prose about the thing it measures, four of them on one day.
     */
    public function test_the_premise_that_comments_are_stripped_before_anything_is_counted(): void
    {
        $census = $this->census();

        $raw = (string) file_get_contents(base_path('app/Http/Controllers/ReportController.php'));
        $code = $census->codeOnly('app/Http/Controllers/ReportController.php');

        $this->assertLessThan(strlen($raw), strlen($code),
            'the stripper removed nothing from a file that is full of docblocks, so prose is being '
            . 'counted as code');

        /* AND IT DID NOT EAT THE CODE, which is the opposite failure and the dangerous one: a
           stripper that removes too much turns every absence verdict into a free pass. */
        $this->assertStringContainsString("Order::where('store_id'", $code,
            'the stripper removed real code, so every verdict below is unsafe');

        /* LINE NUMBERS SURVIVE, because each comment is replaced by exactly its own newlines. */
        $this->assertSame(
            substr_count($raw, "\n"),
            substr_count($code, "\n"),
            'the stripped source has a different number of lines, so every line number this census '
            . 'reports points at the wrong statement'
        );
    }

    /**
     * THE MODEL LIST IS A CLAIM ABOUT `config/tenancy.php`, SO IT IS MEASURED AGAINST IT.
     *
     * `AnalyticsTenancyCensus::UNSCOPED_MODELS` is a hardcoded list, and CLAUDE.md's standing
     * warning is that this project's scoped/unscoped table "has been wrong in BOTH directions" --
     * it said `DeliveryBoy` was unscoped until an adversarial verifier refused it, and was silent
     * about eight more. A census whose subject list is stale measures the wrong set and says so
     * nowhere, so both directions are asserted here against the booted container's own config.
     */
    public function test_every_model_this_census_watches_really_adds_no_predicate(): void
    {
        $scoped = array_map('strval', (array) config('tenancy.scoped_models', []));

        $this->assertNotSame([], $scoped,
            'config/tenancy.php declares no scoped models at all, so the comparison below is '
            . 'vacuous and every model would read as unscoped');

        foreach (AnalyticsTenancyCensus::UNSCOPED_MODELS as $short) {
            /* `Visit` is Shetabit's and in no allowlist; everything else is a first-party model. */
            $class = $short === 'Visit'
                ? \Shetabit\Visitor\Models\Visit::class
                : 'App\\Models\\' . $short;

            $this->assertTrue(class_exists($class),
                $class . ' does not exist, so the census is watching a model name that is gone');

            $this->assertNotContains($class, $scoped, sprintf(
                '%s is in config/tenancy.php\'s scoped_models, so StoreScope DOES attach a '
                . 'predicate for it and this census should not be counting its reads as the open '
                . 'door it exists to measure. Remove it from UNSCOPED_MODELS and re-point the '
                . 'totals, naming the slice that scoped it.',
                $class
            ));
        }

        /* THE CONVERSE, so the list cannot silently gain a model the scope really filters. Three
           of the eleven, chosen because each one's absence from this list is load-bearing. */
        foreach ([\App\Models\Customer::class, \App\Models\Cart::class, \App\Models\SupportTicket::class] as $class) {
            $this->assertContains($class, $scoped,
                $class . ' left scoped_models. If a model this census does NOT watch stopped being '
                . 'scoped, its analytics reads became the open door and belong in UNSCOPED_MODELS.');

            $this->assertNotContains(
                class_basename($class),
                AnalyticsTenancyCensus::UNSCOPED_MODELS,
                class_basename($class) . ' is really scoped and is in the census list, which would '
                . 'count a filtered read as an unfiltered one'
            );
        }
    }

    /**
     * THE PATTERN CAN SEE EVERY SPELLING THE CODEBASE USES — and this is the premise that was
     * missing, not the one that was weak.
     *
     * `test_the_premise_that_the_census_reads_the_tree_and_finds_the_known_shapes` required
     * `Order::where`, `Order::query`, `Visit::query` and `Store::query` to be found SOMEWHERE. They
     * were — in the unqualified spelling — while `\App\Models\Order::where(...)` was invisible for
     * a single character: the lookbehind class contained a literal backslash. 34 reads were hidden,
     * 31 of them in the file this census claims to read whole, several with no store predicate at
     * all. An independent review found it; the premise could not.
     *
     * So the premise is now a SELF-TEST of the pattern against both spellings and against the
     * things it must still refuse. A census that cannot see its subject reads exactly like one that
     * looked and found nothing, which is the tenancy skill's §7 in its fourth dress.
     */
    public function test_the_premise_that_the_pattern_sees_every_spelling_and_refuses_the_rest(): void
    {
        $census = $this->census();

        /* The five spellings this repository really writes, measured: the bare class, the
           leading-backslash fully-qualified form, the same inside a chained expression, the
           imported form after a `(`, and one across a line break. */
        $mustSee = [
            "Order::where('store_id', 1)",
            "\\App\\Models\\Order::where('store_id', 1)",
            "\$x = \\App\\Models\\DeliveryAddress::where('customer_id', 1)->get()",
            "foo(Visit::query()->count())",
            /* The five money-bearing models promoted on 2026-11-26, in both spellings, because a
               pattern that cannot see the newest additions is the item-1 defect returning. */
            "OrderCouponDetail::where('order_id', 1)",
            "\\App\\Models\\OrderBillingDetail::where('email', \$e)",
            "Tax::where('store_id', 1)",
            "\\App\\Models\\Shipping::where('store_id', 1)",
            "Store::query()\n    ->orderBy('id')",
        ];

        foreach ($mustSee as $source) {
            $this->assertNotSame([], $this->matchesOf($census, $source), sprintf(
                "The census pattern cannot see this spelling, so every read written that way is\n"
                . "invisible and the totals are a lower bound by an unknown amount:\n  %s",
                str_replace("\n", ' ', $source)
            ));
        }

        /* And the exclusions that do real work. Each one is a false POSITIVE if it matches. */
        $mustRefuse = [
            "SomeOrder::where('x', 1)",
            "\$Order::where('x', 1)",
            "\$this->Order::where('x', 1)",
        ];

        foreach ($mustRefuse as $source) {
            $this->assertSame([], $this->matchesOf($census, $source), sprintf(
                'The census pattern matches "%s", which is not a read of a watched model. A false '
                . 'positive inflates the totals and sends a reader to a line that is not there.',
                $source
            ));
        }

        /* A SOURCE-LEVEL PIN ON THE EXACT DEFECT, because the self-test above would also pass if
           somebody replaced the pattern with something looser that happened to match. */
        $this->assertStringNotContainsString(
            '(?<![\\w\\\\\\\\$>])',
            file_get_contents(base_path('tests/Support/Analytics/AnalyticsTenancyCensus.php')),
            'the lookbehind excludes a literal backslash again, which hides every fully-qualified '
            . 'model reference'
        );
    }

    /**
     * The sites the census finds in one string of source, through the census's own code path.
     *
     * @return list<array<string, mixed>>
     */
    private function matchesOf(AnalyticsTenancyCensus $census, string $source): array
    {
        $file = tempnam(sys_get_temp_dir(), 'ws6census') . '.php';
        file_put_contents($file, "<?php\n" . $source . ";\n");

        try {
            $probe = new AnalyticsTenancyCensus(dirname($file));

            return $probe->sitesIn(basename($file));
        } finally {
            @unlink($file);
        }
    }

    /**
     * THE WATCH LIST COVERS EVERY UNSCOPED MODEL THESE FILES READ — item 3, and until an
     * independent review said so nothing measured it.
     *
     * `test_every_model_this_census_watches_really_adds_no_predicate` asserts the list contains
     * nothing SCOPED. Nothing asserted it contains everything UNSCOPED, and the proof was
     * `ProductBrand`: `Category`'s identical twin, read 17 times in `ReportController` with 10 of
     * them a bare `find()`, carrying no `BelongsToStore` and no `StoreScope` at all — strictly more
     * open than `Category`'s inert scope — and entirely uncounted, so removing one of the four gate
     * calls that narrow those ids would have moved no number.
     *
     * Every other model these files read is now either watched or exempted BY NAME WITH A REASON in
     * `AnalyticsTenancyCensus::NOT_WATCHED`. An exemption a reader can disagree with is a different
     * thing from a model nobody has looked at.
     */
    public function test_the_watch_list_covers_every_unscoped_model_these_files_read(): void
    {
        $census = $this->census();
        $scoped = array_map('strval', (array) config('tenancy.scoped_models', []));

        $this->assertNotSame([], $scoped, 'no scoped models are configured, so this test is vacuous');

        $read = [];

        foreach ($census->files() as $relative) {
            preg_match_all(
                '/(?<![\w$>])([A-Z][A-Za-z0-9]*)::(?:\w+)\s*\(/',
                $census->codeOnly($relative),
                $found
            );

            foreach ($found[1] as $short) {
                $read[$short] = true;
            }
        }

        $unscopedAndRead = [];

        foreach (array_keys($read) as $short) {
            $class = 'App\\Models\\' . $short;

            if (! class_exists($class)) {
                /* Not a first-party model: a facade, a support class, an exception, a vendored
                   class. `Visit` is the one vendored MODEL these files read and it is watched. */
                continue;
            }

            if (! is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
                continue;
            }

            if (in_array($class, $scoped, true)) {
                continue;
            }

            $unscopedAndRead[] = $short;
        }

        sort($unscopedAndRead);

        $accounted = array_values(array_unique(array_merge(
            AnalyticsTenancyCensus::UNSCOPED_MODELS,
            array_keys(AnalyticsTenancyCensus::NOT_WATCHED)
        )));

        $unaccounted = array_values(array_diff($unscopedAndRead, $accounted));

        $this->assertSame([], $unaccounted, sprintf(
            "These models are read in the censused files, are Eloquent models, and are in neither\n"
            . "`config/tenancy.php`'s scoped_models NOR this census's own two lists:\n  %s\n\n"
            . "Each is a model whose reads add NO predicate for any principal and that this census\n"
            . "does not count. Watch it (UNSCOPED_MODELS) or exempt it by name with a reason\n"
            . "(NOT_WATCHED) — `ProductBrand` was exactly this, 17 reads and 10 bare find()s, and\n"
            . "nothing moved when it was missing.",
            implode(', ', $unaccounted) ?: '(none)'
        ));

        /* AND THE EXEMPTIONS ARE NOT DEAD TEXT: an exemption for a model these files no longer read
           is a claim outliving its subject, which is how a register becomes decoration. */
        $stale = array_values(array_diff(array_keys(AnalyticsTenancyCensus::NOT_WATCHED), array_keys($read)));

        $this->assertSame([], $stale, sprintf(
            'NOT_WATCHED exempts %s, which the censused files no longer read. Delete the entry.',
            implode(', ', $stale) ?: '(none)'
        ));
    }

    /**
     * THE `no_store_column` VERDICT IS A CLAIM ABOUT THE SCHEMA, SO IT IS MEASURED AGAINST ONE —
     * in both directions, on the live migrated database.
     *
     * The verdict says a store predicate is not MISSING at a site but IMPOSSIBLE, which is a
     * stronger statement than any other verdict here makes and the only one that would be a false
     * ACQUITTAL if it were wrong: a table that does carry `store_id` and is read without one is an
     * ordinary unscoped read, and calling it structural would excuse it. CLAUDE.md's rule is to
     * check `Schema::hasColumn()` rather than the migration's wording, so that is what this does.
     *
     * The converse matters as much: a model on the watch list that is NOT in the structural list
     * must really have the column, or the census is asking a question its table cannot answer and
     * every `none` verdict on it is a false accusation.
     */
    public function test_the_structural_list_is_measured_against_the_live_schema_in_both_directions(): void
    {
        foreach (AnalyticsTenancyCensus::TABLES_WITHOUT_STORE_COLUMN as $model => $table) {
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable($table), sprintf(
                '%s is declared structural against the table `%s`, which does not exist.', $model, $table
            ));

            $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn($table, 'store_id'), sprintf(
                "`%s` DOES carry a `store_id` column, so %s's reads are ordinary unscoped reads and\n"
                . "the `no_store_column` verdict is excusing them. That verdict is the only one here\n"
                . 'that would be a false ACQUITTAL if it were wrong -- move the model out of '
                . 'TABLES_WITHOUT_STORE_COLUMN and re-disposition its sites.',
                $table, $model
            ));

            /* AND THE ONLY PREDICATE ITS ROWS CAN CARRY IS THE ONE ITS DISPOSITIONS NAME. */
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn($table, 'order_id'), sprintf(
                '`%s` carries neither `store_id` nor `order_id`, so this census cannot say where its '
                . 'tenancy could come from at all.', $table
            ));
        }

        /* THE CONVERSE. Every watched model whose table is NOT declared structural must have the
           column, or its `none` verdicts accuse it of omitting something unavailable. */
        $tables = [
            'Order' => 'orders', 'Visit' => 'shetabit_visits', 'Store' => 'stores',
            'User' => 'users', 'Product' => 'products', 'Category' => 'categories',
            'ProductBrand' => 'product_brands', 'Wishlist' => 'wishlists',
            'Testimonial' => 'testimonials', 'ProductImage' => 'product_images',
            'DeliveryAddress' => 'delivery_addresses', 'ProductVariant' => 'product_variants',
            'Coupon' => 'coupons', 'Tax' => 'taxes', 'Shipping' => 'shippings',
            /* `TaxMethod` added 2026-12-19 [`P05-19`]: `tax_methods` is a real table with a
               `store_id` column; watched alongside `Tax` above. Every censused read of it carries
               `->where('store_id', ...)`, so its sites classify `principal`, counted below. */
            'TaxMethod' => 'tax_methods',
            /* `P05-11` / §17. Declared NOT structural, which this direction of the test is what
               proves: `loyalty_point_transactions.store_id` is `unsignedBigInteger`, NOT NULL and
               indexed `(store_id, created_at)`, so a `none` verdict on it would be a real omission
               rather than a false accusation. */
            'LoyaltyPointTransaction' => 'loyalty_point_transactions',
        ];

        foreach (AnalyticsTenancyCensus::UNSCOPED_MODELS as $model) {
            if (array_key_exists($model, AnalyticsTenancyCensus::TABLES_WITHOUT_STORE_COLUMN)) {
                continue;
            }

            /*
             * `Store` AND `User` CARRY THEIR TENANT ON ANOTHER COLUMN, and this direction of the
             * test is what found that: `stores` has no `store_id` -- its `id` IS the tenant -- and
             * `users` carries `created_by`, the tenant ROOT. Their named column is asserted to
             * exist instead, and LIMIT 6 records that every `none` verdict on either means "no
             * `store_id` predicate" rather than "no tenant predicate".
             */
            if (array_key_exists($model, AnalyticsTenancyCensus::TENANT_COLUMN_IS_NOT_STORE_ID)) {
                $column = AnalyticsTenancyCensus::TENANT_COLUMN_IS_NOT_STORE_ID[$model];

                $this->assertTrue(
                    \Illuminate\Support\Facades\Schema::hasColumn($tables[$model] ?? '', $column),
                    sprintf('%s is declared to carry its tenant on `%s`, which its table does not have.', $model, $column)
                );

                $this->assertFalse(
                    \Illuminate\Support\Facades\Schema::hasColumn($tables[$model] ?? '', 'store_id'),
                    sprintf(
                        '`%s` DOES carry `store_id` after all, so %s should be asked the ordinary '
                        . 'question and the exemption is excusing it.',
                        $tables[$model] ?? '', $model
                    )
                );

                continue;
            }

            $this->assertArrayHasKey($model, $tables, sprintf(
                '%s is watched and this test does not know its table, so its structural status is '
                . 'unmeasured. Name the table here.', $model
            ));

            $this->assertTrue(
                \Illuminate\Support\Facades\Schema::hasColumn($tables[$model], 'store_id'),
                sprintf(
                    "`%s` has NO `store_id` column, so %s's reads cannot carry one and every `none`\n"
                    . 'verdict on it is a false accusation. Declare it in '
                    . 'TABLES_WITHOUT_STORE_COLUMN.',
                    $tables[$model], $model
                )
            );
        }
    }

    public function test_the_verdict_totals_are_exactly_these(): void
    {
        $counts = [];

        foreach ($this->census()->sites() as $site) {
            $counts[$site['verdict']] = ($counts[$site['verdict']] ?? 0) + 1;
        }

        ksort($counts);
        $expected = self::TOTALS;
        ksort($expected);

        $this->assertSame($expected, $counts,
            "The analytics Eloquent tenancy census moved. This is a ratchet, not a nuisance: a new\n"
            . "read of an unscoped model in an analytics surface must be looked at, and a read that\n"
            . "stopped being principal-derived must be looked at twice. Update the figures here AND\n"
            . "the disposition for the shape that moved, with the reason in the same change.\n");

        $this->assertSame(self::TOTAL_SITES, array_sum($counts));
    }

    /**
     * THE DISPOSITION TABLE, ASSERTED IN BOTH DIRECTIONS. An undispositioned shape fails this, and a
     * disposition for a shape that no longer exists fails it too -- which is the half that keeps the
     * table honest as the code moves.
     */
    public function test_every_non_principal_site_shape_is_dispositioned_with_its_count(): void
    {
        $measured = [];

        foreach ($this->census()->sites() as $site) {
            if ($site['verdict'] === 'principal') {
                continue;
            }

            $key = $site['file'] . '|' . $site['model'] . '::' . $site['call'] . '|' . $site['verdict'];
            $measured[$key] = ($measured[$key] ?? 0) + 1;
        }

        $declared = [];

        foreach (self::DISPOSITIONS as $key => [$count, $reason]) {
            $this->assertNotSame('', trim($reason), $key . ' is declared with no reason at all');
            $declared[$key] = $count;
        }

        ksort($measured);
        ksort($declared);

        $this->assertSame($declared, $measured,
            "The census and its dispositions disagree.\n\n"
            . "A key present in the MEASURED side and absent from DISPOSITIONS is a read of an\n"
            . "unscoped model in an analytics surface that nobody has said anything about. A key\n"
            . "present in DISPOSITIONS and absent from the measurement is a reason outliving the\n"
            . "thing it was written for, which is how a security assertion becomes decoration.\n"
            . "Either way the fix is to read the site, not to adjust the number.\n");
    }

    /**
     * AND THE REASONS SAY WHAT KIND OF STATEMENT THEY ARE. A disposition that only asserts safety is
     * indistinguishable from one that declares an open question, and GAP-167 asks for the second to
     * be visible: the row's own next action says a census that only measures is worth less than one
     * that measures and closes, so the two must be countable apart.
     */
    public function test_the_declared_but_unvouched_sites_are_counted_separately(): void
    {
        $vouched = 0;
        $declared = 0;

        foreach (self::DISPOSITIONS as [$count, $reason]) {
            if (str_starts_with($reason, 'NOT VOUCHED FOR')) {
                $declared += $count;

                continue;
            }

            $vouched += $count;
        }

        /*
         * 108 VOUCHED, 59 DECLARED, 167 non-principal sites in all. Both figures are exact and both
         * are published, which is the point: the analytics and report producers are wholly accounted
         * for, and the two wide controllers GAP-167 also names -- `HomeController` (2,413 lines,
         * mostly storefront) and `Api/DashboardController` (12,492 lines, the admin app's whole CRUD
         * surface) -- are NOT, because censusing a 12,000-line controller's product and coupon
         * handlers is a different piece of work from the analytics subject this row asks for.
         * Nothing is hidden by that: every one of the 59 has its count and its reason above.
         *
         * THE VOUCHED FIGURE ROSE 72 -> 102 ON A CORRECTION, not on new work, and the correction is
         * worth more than the number. The old reason text on the request-sourced sites read "with no
         * `resolveOwnedStore()` in the handler", and that was FALSE: `source()` tested the request
         * tokens BEFORE the principal ones, so the admin API's documented shape -- gate the
         * requested id, then filter on the gated store -- classified as `request`, and the sentence
         * pointed the next reader at about forty-five sites of remediation work against a hole that
         * is not there. An independent review verified the gate at `DashboardController.php:1755`,
         * `:1806`, `:1934`, `:2065`, `:4373` and `:4860` and counted `resolveOwnedStore(` 144 times
         * in that file. Testing the principal first moved 35 sites from `request` to `principal`;
         * the 17 that remain are request-sourced at the predicate with no gate in the same
         * expression, and their reason now says only that, because a gate ELSEWHERE in the handler
         * is something this census does not establish either way.
         */
        /* 108 -> 107 and TOTAL_SITES 354 -> 353, both by the SAME one site: GAP-286 (`3276bcfef`)
         * removed `HomeController::wishlist()`'s anonymous platform-wide `Wishlist::with` read
         * rather than scoping it, so it leaves the census entirely. Its disposition read
         * "REGISTERED SEPARATELY BY THE COORDINATOR AND NOT FIXED HERE", which this file counts
         * as VOUCHED (only a "NOT VOUCHED FOR" prefix marks the other kind) -- which is why the
         * vouched figure moved and the declared-but-unvouched 59 did not. */
        /* 107 -> 108 and TOTAL_SITES 353 -> 354, both by the SAME one site: `P05-11` / §17 added
         * `LoyaltyPointActivity::logged()`, whose `whereIn(store_id, $storeIds)` comes from its
         * `MetricScope` parameter. Its reason carries no "NOT VOUCHED FOR" prefix, so it counts
         * as VOUCHED -- the predicate is in the same expression that names the table and the
         * scope cannot be built empty -- and the declared-but-unvouched 59 does not move. */
        /* 59 -> 60 and TOTAL_SITES 354 -> 355, both by the SAME one site: `ORD-008`'s
         * fulfilment-stage write endpoint resolves its order with a bare `Order::find()`. Its
         * disposition carries the "NOT VOUCHED FOR" prefix, so it counts as DECLARED-BUT-UNVOUCHED
         * and the vouched 108 does not move -- even though the site IS gated, by
         * `OrderPolicy::updateStatus` through `Gate::forUser()`. That is this census under-vouching
         * rather than over-vouching, which is the direction its own gate-vocabulary note asks for,
         * and the disposition says it in as many words. */
        /* 108 -> 111 [2026-12-04, `DATA-007`]: the three new dispositions are all VOUCHED, and the
           arithmetic is the check that they are not quietly something else. Two are
           `Api/DashboardController`'s `Order::withoutReissues` wrappers, vouched on a gate READ at
           :9083 and :11711 rather than assumed; one is `Metric::onlyNewSales`, vouched because the
           containment is its argument. The fourth change is a RE-KEY of an already-vouched row
           (`HomeController`'s `Order::selectRaw` -> `Order::newSales`), so it moves nothing here.
           `declared` stays at 60: this slice vouched for everything it added and reclassified
           nothing anybody else had declared unvouched. The assertion below reconciles both against
           TOTAL_SITES, which is why these figures cannot be moved independently. */
        /* 111 -> 109 [2026-12-05]: the two `Order::query|none` sites in the chart handlers' `year`
           branches. They were VOUCHED -- their disposition said the next statement narrows the
           builder in place -- and they left this bucket by becoming `Order::newSales()`, which the
           look-ahead reads as `principal`. `declared` stays at 60: nothing anybody had declared
           unvouched was reclassified. The reconciliation below is what makes these three figures
           un-moveable independently, and it is the reason this slice had to touch all of them:
           352 - 183 = 109 + 60. */
        /* 109 -> 110 [2026-12-06, LANE N]: `ProductBrandList()`'s one `ProductBrand::whereIn()`,
           and it lands in VOUCHED rather than DECLARED on the same footing as the two
           `Order::withoutReissues` wrappers added on 2026-12-04 -- a gate READ in the handler, not
           assumed: `$store = $this->resolveOwnedStore($request->store_id);` with
           `storeAccessDenied()` on failure, two statements above the read, and the predicate is
           `tenantStoreIdsOf($store)` derived from that gated store. It is NOT the `Gate::forUser(`
           shape, which is declared-but-unvouched because nothing in the handler names the store at
           all. `declared` stays at 61. Reconciliation: 354 - 183 = 110 + 61. */
        /* 109 -> 110 on 2026-12-06 [`ANA-003`(b)]: `CustomReportRun`'s one
           `Order::onlyNewSales($query)` site. It is VOUCHED -- its disposition carries no
           "NOT VOUCHED FOR" prefix -- because the store predicate was READ on the statement two
           lines above it and both of that `$storeId`'s callers were read as well, not because the
           look-ahead vouched for it (it cannot: the predicate is on the statement that built the
           builder). `declared` stays at 61: nothing anybody had declared unvouched was
           reclassified, and the reconciliation closes at 354 - 183 = 110 + 61. */
        /* 110 -> 108 and 61 -> 59 [2026-12-06, `P05-04`, lane L]: the eight sites `P05-04`
           removed, split four and four between these two buckets, and BOTH FIGURES ARE SET FROM
           ONE GREEN RUN rather than one from a run and the other by arithmetic. That matters here
           for a reason this file has met before and the coordinator restated today: PHPUnit stops
           at the first failing `assertSame`, so when `vouched` failed at 108 the `declared`
           literal below it still read 61 and looked unmoved. It had moved.
             VOUCHED -2: the `Order::withoutReissues|request` disposition, count 2, whose reason
               carried no "NOT VOUCHED FOR" prefix. Both its sites are gone; the row is deleted and
               quoted in the DISPOSITIONS note above rather than left to outlive them.
             DECLARED -2: `Order::where|request` 6 -> 4, which is the unvouched row.
           The reconciliation closes: 328 - 161 = 108 + 59 = 167. */
        /* 109 -> 110 [2026-12-06, `P05-14`]: the conversion rate's order count, VOUCHED -- its
           `whereIn(store_id, ...)` is in the same expression that names the table and the id list
           is read from the visit log by this same class, never from a request. `declared` stays at
           61: this slice vouched for what it added and reclassified nothing. The reconciliation
           below is what stops these three figures moving independently: 354 - 183 = 110 + 61. */
        /* [p-f-storefront integration 2026-12-06]: re-measured on the merged tree per CLAUDE.md,
           NOT summed. CUST-003's HomeController brand-selection change reclassified one
           ProductBrand::where site (route_store -> none, see DISPOSITIONS above); because the
           vouched/declared scalars are derived from DISPOSITIONS, fixing that map to match the
           live code leaves vouched at 109 (the stale route_store disposition had inflated the
           first raw read to 110). */
        /* 109 -> 106 [2026-12-07, p-h-saas integration, RE-MEASURED, not summed]: the three vouched
           ownership_checked DashboardController reads the lane's refactor removed (see TOTALS). The
           reconciliation still closes: TOTAL_SITES 327 - principal 161 = 166 = vouched 106 + declared 60. */
        /* 106 -> 107 [2026-12-17, `ANA-002`]: the `OrderStatusAnalytics::countsFor()` parameter
           site, VOUCHED (both callers derive the store from the principal; see its disposition).
           It did NOT arrive as new work -- it is the read that left `principal` when the status
           aggregation was extracted from ReportController, so `principal` dropped 161 -> 160 in the
           same change and TOTAL_SITES is unchanged. `declared` does not move. Reconciliation:
           TOTAL_SITES 327 - principal 160 = 167 = vouched 107 + declared 60. */
        $this->assertSame(107, $vouched, 'the vouched-for count moved');
        /* 60 -> 61 on 2026-12-05 [`INV-008`]: `shipmentGate()`'s site, and it lands in DECLARED
           rather than VOUCHED because `Gate::forUser(` is not a token this census recognises --
           so the reconciliation below still closes: 353 - 183 = 109 + 61. The vouched count does
           NOT move, which is the honest reading: nothing about the new site is vouched for BY THIS
           INSTRUMENT, and what makes it safe is recorded in its disposition instead. */
        /* 59 -> 60 [p-f-storefront integration 2026-12-06]: RE-MEASURED on the merged tree per
           CLAUDE.md, NOT summed. CUST-003 moved HomeController's `ProductBrand::where` site from
           `route_store` to `none` (see DISPOSITIONS); that site is declared-but-unvouched on the
           merged tree because the storefront brand predicate is now sourced through
           `StorefrontProductQuery::ids($request->get('product_brand'))`, which this census reads as
           request-derived rather than a recognised principal token -- so it is the same honest
           under-vouching as the `Gate::forUser(` row above. The reconciliation identity below
           closes on the live scalars: 330 - 161 = 109 + 60 = 169. */
        // 60 -> 59 [2026-12-22, R08-7]: `createStoreApi()`'s `Store::create()` left.
        $this->assertSame(59, $declared, 'the declared-but-unvouched count moved');
        $this->assertSame(
            self::TOTAL_SITES - self::TOTALS['principal'],
            $vouched + $declared,
            'the two halves do not add up to the non-principal total'
        );
    }

    /**
     * THE ONE DISPOSITION THAT RESTS ON A CLAIM ABOUT ANOTHER FILE, MEASURED RATHER THAN QUOTED.
     *
     * Eight of `MerchantAnalyticsFigures`' sites are dispositioned on the entry condition "`$storeId`
     * reaches this method from `getCurrentStore()` only". That is a sentence in a docblock, and
     * CLAUDE.md's standing warning is that a docblock is evidence somebody understood something, not
     * evidence it is still true. So the call sites are read here.
     */
    public function test_the_merchant_figures_entry_point_takes_its_store_from_the_principal(): void
    {
        $census = $this->census();

        $controller = $census->codeOnly('app/Http/Controllers/MerchantAnalyticsController.php');

        $flat = (string) preg_replace('/\s+/', ' ', $controller);

        /*
         * THE SPELLING IS NOT `forStore((int) getCurrentStore())` AND ASSUMING IT WAS COST A RED
         * TEST. The controller resolves through a private `resolveStore()` that ALSO refuses a
         * platform operator who has chosen no store -- the GAP-077 / GAP-223(b) limb, without which
         * the screen would read store 1's figures for the operator. So the chain is asserted as it
         * is written: the helper derives the id from `getCurrentStore()`, refuses a non-positive
         * one, and every call to the figures class passes that one variable.
         */
        $this->assertStringContainsString('$storeId = (int) getCurrentStore();', $flat,
            'MerchantAnalyticsController::resolveStore() no longer derives the store from '
            . 'getCurrentStore(), so the eight parameter-dispositioned reads inside the figures '
            . 'class rest on nothing');

        $this->assertStringContainsString('if ($storeId <= 0) {', $flat,
            'the non-positive refusal is gone: a merchant with no store would reach the figures '
            . 'class with 0 and `where(store_id, 0)` is not a tenant check');

        $this->assertStringContainsString('UserPolicy::isOperator($caller) && empty($caller->current_store)', $flat,
            'the operator-with-no-store refusal is gone, which is how this screen would read '
            . 'store 1 for the platform operator');

        /* EVERY CALL, not the first one: there are two (the screen and its CSV export) and a
           census satisfied by one of them is the §7 failure "keyed on the methods somebody
           happened to look at". */
        $calls = [];
        preg_match_all('/MerchantAnalyticsFigures::forStore\(\s*([^,]+),/', $flat, $calls);

        $this->assertGreaterThanOrEqual(2, count($calls[1]),
            'the screen and its export both call the figures class; fewer calls than that means '
            . 'one of them has changed shape');

        foreach ($calls[1] as $argument) {
            $this->assertSame('$storeId', trim($argument),
                'a call to MerchantAnalyticsFigures::forStore() passes something other than the '
                . 'resolved $storeId, so the store it reads is no longer the principal\'s');
        }

        $runner = $census->codeOnly('app/Services/Reports/ScheduledReportRunner.php');

        $this->assertStringContainsString('MerchantAnalyticsFigures::forStore(', $runner,
            'the scheduled runner no longer calls the figures class; re-read the disposition');
        $this->assertStringContainsString('$schedule->store_id', $runner,
            'the scheduled runner no longer scopes by the schedule row own store');

        /* AND THERE IS NO THIRD CALLER, because a new one could pass anything. */
        $callers = [];

        foreach (['app', 'packages'] as $directory) {
            $found = [];
            exec('grep -rl --include=*.php ' . escapeshellarg('MerchantAnalyticsFigures::forStore(')
                . ' ' . escapeshellarg(base_path($directory)) . ' 2>/dev/null', $found);

            foreach ($found as $path) {
                $callers[] = ltrim(str_replace(base_path(), '', $path), '/');
            }
        }

        sort($callers);

        /* THREE as of 2026-12-19 [`P05-19`]: the merchant-analytics admin-API door
           (`MerchantAnalyticsSummaryApiController`) is a new caller of
           `MerchantAnalyticsFigures::forStore()` -- it computes the SAME money tiles for Flutter
           that the web `MerchantAnalyticsController` renders, through the one shared reader. Its
           `$storeId` is `AdminApiStore::forPrincipal($request, $principal)` (principal, never
           request input), so it is part of the tenancy argument and store-safe. The class itself
           still does not appear via `self::`. PRIOR: TWO, not three -- the first version listed
           three (counting the self-call) and was red. */
        $this->assertSame([
            'app/Http/Controllers/Api/MerchantAnalyticsSummaryApiController.php',
            'app/Http/Controllers/MerchantAnalyticsController.php',
            'app/Services/Reports/ScheduledReportRunner.php',
        ], $callers,
            'a new caller of MerchantAnalyticsFigures::forStore() exists. The eight reads inside that '
            . 'class carry a predicate whose value is its $storeId parameter, so every caller is part '
            . 'of the tenancy argument: read the new one and either add it here or scope it.');
    }
}
