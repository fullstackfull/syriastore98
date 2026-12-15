<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MerchantPermissions;
use App\Support\Orders\ReturnInspectionQueue;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * `RET-002` — THE RETURNS TO INSPECT: EVERY RETURNED LINE OF THIS STORE, ACROSS ORDERS.
 * =================================================================================================
 *
 * The plan's §04-F clause is «فحص حالة المنتج قبل إعادته للبيع». `RET-002` shipped the door and the
 * gate; the worklist is this. {@see \App\Support\Orders\ReturnInspectionQueue} carries the three
 * measurements that make it a journey gap — the only inspection control in the product is on the
 * refund-request detail screen, the order list's return filter narrows on `return_status = 1` and
 * cannot reach an APPROVED return at all, and for a store with `RefundPolicy::REQUIRE_INSPECTION`
 * on an uninspected line is stock held from sale.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAME FIVE PROPERTIES AS `INV-008`'s DISPATCH QUEUE, DELIBERATELY
 * -------------------------------------------------------------------------------------------------
 *
 *  1. **NO NEW WRITE PATH.** Every control posts to `order.return.inspection` — the route that
 *     already exists, `OrderPolicy::updateStatus` checked inside `OrderController::order_return_inspection()`,
 *     the verdict vocabulary `ReturnInspection::VERDICTS`, the "that item is not on this order"
 *     refusal, the upsert and the audit entry all unchanged.
 *  2. **NO ORDER-LEVEL FIGURE DERIVED PER ROW.** No refund total, no credit, no entitlement;
 *     `RefundIntegrityService` owns those and a second answer to a money question is `ARCH-002`'s
 *     parallel engine.
 *  3. **THE STORE COMES FROM `OperatorStoreSelection::reportStoreId()`**, so an operator who has
 *     selected nothing is refused rather than shown store 1's returns — `getCurrentStore()` ends in
 *     a hard-coded literal `1` for a `super admin` and store 1 belongs to an ordinary merchant
 *     (GAP-223(b)). No `store_id` is read from the query string or the body.
 *  4. **AN ABSENT TABLE GIVES A STATED NOTICE**, not a crash and not an empty worklist, which would
 *     say "you have nothing to inspect".
 *  5. **THE SCREEN'S GATE IS NEVER WIDER THAN THE GATE OF THE DOOR WHOSE CONTROLS IT OFFERS.**
 *     {@see permits()} has no tenant-root limb, because `OrderPolicy::allow()` has none either: it
 *     is operator-first and then `isAbleTo($permission) && sameStore()`. The dispatch queue shipped
 *     with that limb copied from `WarehouseController::permits()` and a roleless merchant was shown
 *     controls whose every press answered *"Permission denied."* — `P4-F033`'s shape, caught by a
 *     mutation. The rule is applied here from the start rather than rediscovered.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE DEPARTURE FROM THE DISPATCH QUEUE, AND IT IS THE EXISTING DOOR'S SHAPE RATHER THAN A CHOICE
 * -------------------------------------------------------------------------------------------------
 *
 * The parcel doors take the order id as a ROUTE SEGMENT, because `Request::__get` reads `all()`
 * before the route parameters and a posted `id` would win over the URL — measured on
 * `order-status-change`, where a POST carrying a victim's id acted on the victim (`P1-ORD-04`).
 *
 * **`order.return.inspection` HAS NO ROUTE PARAMETER AT ALL**, so there is nothing for a body key to
 * shadow: `$request->id` is the only id, it is resolved with `Order::find()` and then
 * `authorize('updateStatus', $order)` decides ownership. The hazard is a body key OVERRIDING a
 * segment, not a body key being read; and changing that route's shape would break the AJAX contract
 * `order/refund_details.blade.php` already posts to, which is a second caller this slice is not
 * authorised to move. So the door is reused exactly as it is, and the reason is written here rather
 * than left to look like an oversight.
 *
 * **IT ANSWERS JSON**, because its first caller is an AJAX control on the refund screen. The screen
 * this controller renders therefore posts through `fetch` and reloads, showing the door's own
 * `message` — never a sentence of its own, so the two surfaces cannot start saying different things
 * about the same refusal.
 */
class OrderReturnQueueController extends Controller
{
    /**
     * HOW MANY ORDERS ONE PAGE SHOWS.
     *
     * 25, the figure the order list's own table uses, so a merchant moving between the two screens
     * pages at the same rhythm. The reader clamps its own argument to 1..100 regardless.
     */
    private const PER_PAGE = 25;

    /** The permission the order area already requires. No new name is introduced. */
    private const PERMISSION = 'Manage Order';

    public function index(Request $request)
    {
        $store = $this->resolveStore();

        if (! is_int($store)) {
            return $store;
        }

        /* THE ASKED STATE IS NARROWED BY THE READER, not validated here: it drops anything outside
           `ReturnInspectionQueue::STATES`, so an edited url or a stale bookmark shows the
           unfiltered worklist instead of a refusal. */
        $queue = app(ReturnInspectionQueue::class)->forStore(
            $store,
            $request->query('ss_return_state'),
            self::PER_PAGE,
            (int) $request->query('page', 1)
        );

        return view('order.return-queue', [
            'ssQueue' => $queue,
            'ssAskedState' => $queue['state'] === null ? '' : (string) $queue['state'],
            'ssOrders' => $this->pagerFor($request, $queue),
        ]);
    }

    /**
     * THE READER'S PAGE, WRAPPED IN THE PAGINATOR THE ADMIN ALREADY RENDERS.
     *
     * `forStore()` answers rows and a count, not a `LengthAwarePaginator`. The view name is not
     * optional: `->links()` with no argument renders Laravel's TAILWIND paginator and this admin has
     * no Tailwind build, so the controls would not paint at all — `warehouses/stock.blade.php`
     * carries the same note. `withQueryString()` is not cosmetic either: `P2.5-ORD-10` measured
     * page 2 of a filtered set coming back unfiltered, which is worse than no filter because the
     * first page looked right.
     *
     * @param  array<string, mixed>  $queue
     */
    private function pagerFor(Request $request, array $queue): LengthAwarePaginator
    {
        return (new LengthAwarePaginator(
            $queue['orders'],
            $queue['total_orders'],
            $queue['per_page'],
            $queue['page'],
            ['path' => $request->url()]
        ))->withQueryString();
    }

    /**
     * THE STORE THIS CALLER MAY WORK IN, or a redirect that says why not.
     *
     * The order of the three checks is load-bearing: the store resolves BEFORE the permission,
     * because `MerchantPermissions::allows($user, …, 0)` would evaluate a merchant's store-scoped
     * roles against a store that matches none of them and answer "no" for a reason that has nothing
     * to do with their grant. Both outcomes redirect to the same place, so the order costs the
     * caller nothing and makes the log honest.
     *
     * `route('dashboard')` and not `back()`: `back()` on a refused GET resolves to this handler and
     * loops.
     *
     * @return int|\Illuminate\Http\RedirectResponse
     */
    private function resolveStore()
    {
        /*
         * `auth('web')` NAMED, AND `instanceof User` ON TOP. The default guard is whichever was last
         * signed in, and GAP-307 is what that costs: `PlanController::planDisable` admitted a
         * `Customer` typed `super admin`. A `Customer` and a `DeliveryBoy` are not Laratrust
         * subjects either, so `isAbleTo()` on one is a FATAL — the absence of exactly this line once
         * turned 112 storefront tests into 500s. The dispatch queue's roster measured which half is
         * load-bearing: the class check.
         */
        $user = auth('web')->user();

        if (! $user instanceof User) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            OperatorStoreSelection::logRefusal('OrderReturnQueueController::index');

            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        if (! $this->permits($user, $storeId)) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        return $storeId;
    }

    /**
     * MAY THIS USER WORK THE RETURNS WORKLIST OF THIS STORE?
     *
     * ONE GATE, not two. The platform operator is admitted by `MerchantPermissions::names()`, which
     * answers `[WILDCARD]` for one through the single helper (`UserPolicy::isOperator()`, which
     * `rtrim`s SPACE only to agree with MySQL's PAD SPACE collation) — so a local operator limb here
     * would be a twin that makes its partner untestable, which is what the dispatch queue's roster
     * proved by surviving. `Ret002ReturnInspectionQueueTest` asserts the operator's admission at the
     * service, with a control that the same service refuses a staff member holding nothing.
     *
     * `MerchantPermissions::allows()` rather than `isAbleTo()`, which is STORE-BLIND —
     * `allPermissions()` unions every role the user holds with no store predicate — so a staff
     * member granted `Manage Order` in store B would pass it for the store this screen resolves from
     * their own `current_store`. Narrower than the door is safe; wider is the defect above.
     *
     * `permissions_as_gates => false`, so `@can()` and `$user->can()` are always false for a
     * PERMISSION here; nothing in this class or its view uses them.
     */
    private function permits(User $user, int $storeId): bool
    {
        return MerchantPermissions::allows($user, self::PERMISSION, $storeId);
    }
}
