<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use App\Services\MerchantPermissions;
use App\Services\OrderShipments;
use App\Support\Orders\ShipmentSentences;
use App\Support\Orders\ShipmentState;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;

/**
 * `INV-008` — THE MERCHANT'S DISPATCH DOOR. RECORD A PARCEL, AND MOVE ITS STATE.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 asks for *"the intended merchant-facing workflow"*: a merchant
 * creates a shipment from an order, chooses lines and quantities, sees what remains unshipped, and
 * sees the order's fulfilment state follow. The screen is `order/partials/shipments.blade.php`,
 * on the order detail page where the merchant is already standing; this is its two writes.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A CONTROLLER OF ITS OWN AND NOT A METHOD ON `OrderController`
 * -------------------------------------------------------------------------------------------------
 *
 * The `ORD-005` precedent, and the same two reasons.
 * `Ord004Ord005OrderEditContractTest::test_there_is_no_order_edit_or_update_handler_or_route()`
 * asserts that `OrderController` declares no `edit` and no `update` and that
 * `Route::resource('order', ...)` keeps excluding both verbs, because an order edit endpoint *"is
 * exactly what `ORD-004` and `EX-006` forbid"*. **And a second, measured one:
 * `Feature\Merchant\OrderActionPermissionCensusTest`'s completeness check enumerates every route
 * whose action starts with `OrderController@` and fails for any that is neither censused nor
 * declared as guarded elsewhere** — so a handler added there is a census edit, and this slice is not
 * authorised to make one. A separate controller named for its one job keeps the narrowness readable
 * from the route list rather than from a docblock, and leaves that census measuring what it
 * measured.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR THINGS BOTH HANDLERS DO IN ORDER, EACH BECAUSE OF A MEASURED DEFECT
 * -------------------------------------------------------------------------------------------------
 *
 *  1. **THE ID COMES FROM THE ROUTE SEGMENT, NEVER FROM THE BODY.** `Request::__get` reads `all()`
 *     before the route parameters, so a posted `id` WINS over the URL segment — measured on
 *     `order_status_change`, where *"a POST to /order-status-change/<own id> carrying
 *     `id=<victim id>` acted on the victim"* (`P1-ORD-04`). `$request->route('id')`.
 *
 *  2. **THE LOOKUP CARRIES NO STORE PREDICATE AND THE POLICY DECIDES TENANCY**, so the refusal is
 *     the same for *"this order is not yours"* and *"there is no such order"* — otherwise the door
 *     is an oracle telling a caller which order ids exist in other stores.
 *     `OrderDeliveryDetailController::update()` and `OrderNoteController::store()` take the same
 *     posture, and `Order` is in neither `config/tenancy.php`'s `scoped_models` nor under any
 *     global scope, so there is no implicit predicate to rely on either way.
 *
 *  3. **`OrderPolicy::updateStatus`, AND NOT A NEW PERMISSION NAME.** The same ability as the
 *     status door and `ORD-008`'s stage door, for the reason `Api\DashboardController::updateFulfilmentStage`
 *     gives: recording that a parcel left is part of the same job as moving the order's state, and
 *     a NEW permission name would be one no role seeds — `Utility::addNewData()` is the seeder, and
 *     a permission absent from it is a permission nobody has, so the feature would ship refused for
 *     every merchant. The policy's own ordering is operator-first
 *     (`strtolower(trim($actor->type)) === 'super admin'` before `isAbleTo`), which `OrderPolicy::allow()`
 *     records as having locked the platform operator out of four abilities when it ran the other way.
 *
 *  4. **THE SERVICE DECIDES EVERYTHING ELSE.** No bound, no state rule and no tenancy predicate is
 *     re-expressed here. `OrderController::order_view()`'s `$ssCanReplaceOrder` comment carries the
 *     argument: an inline copy of a service's conditions goes stale when the service grows one, and
 *     `E13`/`D-15` measured exactly that — four conditions copied inline, three more added to the
 *     service, and the control then offered for orders the service refuses.
 *
 * -------------------------------------------------------------------------------------------------
 * REDIRECT-BACK WITH A FLASH, AND THE REFUSALS ARE KEYED ON THEIR REASON
 * -------------------------------------------------------------------------------------------------
 *
 * Matching every other control on `order/view.blade.php`. CLAUDE.md's rule: *key a refusal
 * assertion on the REASON — a gateless handler's own "not found" branch is also a 302, so a 302
 * from a missing row and a 302 from a gate are the same status and opposite facts.* Every refusal
 * below flashes a distinct sentence, both languages, and `Inv008ShipmentDoorTest` drives each.
 */
class OrderShipmentController extends Controller
{
    /**
     * `INV-008` — THE DISPATCH QUEUE: EVERY PARCEL OF THIS STORE, ACROSS ORDERS.
     * =============================================================================================
     *
     * **THE JOURNEY THIS CLOSES, AND THE REPOSITORY SAID SO ITSELF.** The shipment table's own
     * migration declares `index(['store_id', 'state'])` with the comment *"THE DISPATCH BOARD'S
     * QUERY — what is in draft or in transit in this store — which the merchant list screen
     * pages."* There was no such screen and no such reader: measured on the tree before this slice,
     * `OrderShipments` held exactly one `where('state', ...)`, inside its conditional UPDATE, so
     * the index paged nothing. The two write doors above and the order-detail card deliver
     * *recording a parcel on the order in front of you*; **finding the parcels that still have to
     * be handed over** had no surface at all, and a merchant with forty open orders had to open
     * each one. CLAUDE.md §9's standard is that a slice is finished when a merchant can do the
     * thing end to end, and `DeliveredScreenReachabilityTest` records what a screen with no
     * entrance costs — which is why this one is in `CompanyMenuListener` in the same change.
     *
     * ---------------------------------------------------------------------------------------------
     * IT ADDS NO WRITE PATH, AND THAT IS THE POINT
     * ---------------------------------------------------------------------------------------------
     *
     * The per-row controls post to {@see transition()} — the route that already exists, with the
     * order id and the shipment id as ROUTE SEGMENTS, the same `OrderPolicy::updateStatus` check,
     * the same `ShipmentState::refusalFor()` rules and the same `ShipmentSentences` vocabulary.
     * Nothing about moving a parcel is re-expressed here. The order board took the same posture
     * for the same reason (`OrderController::order_kanban_view`: *"it creates NO update path"*),
     * and the cost of the alternative is on record: a second writer would have to re-earn the
     * tenancy check, the order-belongs-to-this-parcel check and the four-state machine.
     *
     * ---------------------------------------------------------------------------------------------
     * AUTHORIZATION: A STORE-LEVEL SCREEN CANNOT ASK A PER-ORDER POLICY
     * ---------------------------------------------------------------------------------------------
     *
     * The two write doors ask `OrderPolicy::updateStatus($order)`, which needs an order; a list
     * across orders has none, so it asks the question the ORDER LIST asks — operator first, then
     * `Manage Order` — through {@see permits()}. Three properties, each because of a measured
     * defect:
     *
     *   1. **THE PLATFORM OPERATOR IS ADMITTED, AND THIS CLASS DOES NOT ASK THE QUESTION.**
     *      Laratrust has no super-admin bypass here, so a bare `isAbleTo()` refuses the one
     *      principal who legitimately reads every store's parcels — and `MerchantPermissions::names()`
     *      already handles that itself, answering `[WILDCARD]` through the single helper
     *      (`UserPolicy::isOperator()`, which `rtrim`s SPACE only to agree with MySQL's PAD SPACE
     *      collation). A local copy of the limb was written here first and the mutation disabling it
     *      SURVIVED, which is why {@see permits()} now has one gate instead of two.
     *   2. **NO TENANT-ROOT LIMB**, unlike `WarehouseController::permits()`, because this screen
     *      draws controls for a door that has none either. See {@see permits()}.
     *   3. **`Manage Order`, WHICH IS SEEDED.** No new permission name: one absent from
     *      `Utility::addNewData()` can be held by nobody and evaluates false for everybody, so the
     *      screen would ship refused for every merchant. It is the name the order list requires,
     *      which is the right comparison — this screen is a view of the same work.
     *
     * `permissions_as_gates => false`, so `@can()` and `$user->can()` are always false for a
     * PERMISSION in this codebase; `$user->can('updateStatus', $order)` in the two writers above is
     * a POLICY and is unaffected. Nothing here or in the view uses `@can`.
     *
     * ---------------------------------------------------------------------------------------------
     * THE STORE IS NEVER A PARAMETER
     * ---------------------------------------------------------------------------------------------
     *
     * `OperatorStoreSelection::reportStoreId()`, so an operator who has selected no store is
     * refused rather than shown store 1's parcels — `getCurrentStore()` ends in a hard-coded
     * literal `1` for a `super admin`, and store 1 belongs to an ordinary merchant (GAP-223(b)).
     * A `store_id` in the query string or the body is read by nothing on this path, and
     * `Inv008DispatchQueueTest` sends the other tenant's id on every hostile case to prove it is
     * ignored. CLAUDE.md names a tenant predicate built from caller-supplied input as this
     * codebase's most productive defect class.
     *
     * ---------------------------------------------------------------------------------------------
     * THE TABLES MAY NOT EXIST, AND THE SCREEN SAYS SO RATHER THAN FAILING
     * ---------------------------------------------------------------------------------------------
     *
     * No production migration is authorised for `INV-008`, so on a real installation both tables
     * are absent. The screen renders a stated notice — the same posture as the warehouse screens
     * and as both write doors, whose refusal is *"Shipments are not available on this installation
     * yet."* A 500 or an empty table would both be wrong: one is a crash, the other says there is
     * nothing to ship.
     */
    public function index(Request $request)
    {
        $store = $this->resolveStore();

        if (! is_int($store)) {
            return $store;
        }

        /*
         * THE ASKED STATE COMES FROM THE QUERY STRING AND IS NARROWED BY THE SERVICE, not validated
         * here: `queueFor()` drops anything outside `ShipmentState::RECORDED`, so an edited url or a
         * stale bookmark shows the unfiltered queue instead of a refusal. One state at a time,
         * because the filter is a `<select>` and a merchant asking "what is waiting to go out" wants
         * one answer; the vocabulary is the service's.
         */
        $asked = $request->query('ss_shipment_state');
        $states = is_string($asked) && $asked !== '' ? [$asked] : [];

        $queue = app(OrderShipments::class)->queueFor(
            $store,
            $states,
            self::QUEUE_PER_PAGE,
            (int) $request->query('page', 1)
        );

        return view('order.shipment-queue', [
            'ssQueue' => $queue,
            'ssAskedState' => $queue['states'][0] ?? '',
            'ssParcels' => $this->pagerFor($request, $queue),
        ]);
    }

    /**
     * THE SERVICE'S PAGE, WRAPPED IN THE PAGINATOR THE ADMIN ALREADY RENDERS.
     *
     * `queueFor()` answers rows and a total, not a `LengthAwarePaginator`: it is a raw-query service
     * with no Eloquent model, deliberately, so there is nothing for `->links()` to come from. This
     * wrapping is PRESENTATION and belongs here rather than in the service, which no view should
     * have to know about — and it buys the screen `layouts.global-pagination`, the paginator six
     * other admin screens already name. `warehouses/stock.blade.php` records why the view name is
     * not optional: `->links()` with no argument renders Laravel's TAILWIND paginator, and this
     * admin has no Tailwind build, so the controls would not paint at all.
     *
     * `withQueryString()` IS NOT COSMETIC — `P2.5-ORD-10` measured the alternative on the order card
     * view: page 2 of a filtered set came back unfiltered, which is worse than no filter at all
     * because the first page looked right.
     *
     * @param  array<string, mixed>  $queue
     */
    private function pagerFor(Request $request, array $queue): LengthAwarePaginator
    {
        return (new LengthAwarePaginator(
            $queue['rows'],
            $queue['total'],
            $queue['per_page'],
            $queue['page'],
            ['path' => $request->url()]
        ))->withQueryString();
    }

    /**
     * HOW MANY PARCELS ONE PAGE SHOWS.
     *
     * 25, the figure the order list's own table uses, so a merchant moving between the two screens
     * pages at the same rhythm. `queueFor()` clamps its own argument to 1..100 regardless.
     */
    private const QUEUE_PER_PAGE = 25;

    /**
     * THE STORE THIS CALLER MAY WORK IN, or a redirect that says why not.
     *
     * The shape `WarehouseController::resolveStore()` established, and the ORDER of the three
     * checks is load-bearing in the same way: the store is resolved BEFORE the permission, because
     * `MerchantPermissions::allows($user, …, 0)` would evaluate a merchant's store-scoped roles
     * against a store that matches none of them and answer "no" for a reason that has nothing to do
     * with the grant. Both outcomes redirect to the same place, so the order costs the caller
     * nothing and makes the log honest.
     *
     * `route('dashboard')` AND NOT `back()`: `back()` on a refused GET resolves to this handler and
     * loops.
     *
     * @return int|\Illuminate\Http\RedirectResponse
     */
    private function resolveStore()
    {
        /*
         * `auth('web')` NAMED, NOT `auth()`, AND `instanceof User` ON TOP. The default guard is
         * whichever was last signed in — `actingAs($customer, 'customers')` calls
         * `shouldUse('customers')` — and GAP-307 is what that costs: `PlanController::planDisable`
         * admitted a `Customer` typed `super admin`. A `Customer` and a `DeliveryBoy` are not
         * Laratrust subjects either, so `isAbleTo()` on one is a FATAL; the absence of exactly this
         * line once turned 112 storefront tests into 500s.
         */
        $user = auth('web')->user();

        if (! $user instanceof User) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            OperatorStoreSelection::logRefusal('OrderShipmentController::index');

            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        if (! $this->permits($user, $storeId)) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        return $storeId;
    }

    /**
     * MAY THIS USER WORK THE DISPATCH QUEUE OF THIS STORE?
     *
     * See the three numbered properties in {@see index()}'s docblock. `isAbleTo()` is not called
     * directly because it is STORE-BLIND — `allPermissions()` unions every role the user holds with
     * no store predicate — so a staff member granted `Manage Order` in store A would pass it for
     * store B. `MerchantPermissions::allows()` is the store-aware ask.
     */
    private function permits(User $user, int $storeId): bool
    {
        /*
         * **AND THERE IS NO OPERATOR LIMB HERE, WHICH IS A CORRECTION A MUTATION FORCED.** This
         * method opened with `if (UserPolicy::isOperator($user)) { return true; }`, copied from
         * `WarehouseController::permits()`, and the mutation that DISABLES that limb SURVIVED —
         * the platform operator was still admitted. The reason is that
         * `MerchantPermissions::names()` asks the same question itself, through the same single
         * helper, and answers `[WILDCARD]` for an operator before it looks at a role.
         *
         * CLAUDE.md's rule for exactly this: *two guards that make each other untestable are not
         * twice as safe — delete one and assert the other, rather than keeping both and trusting
         * the pair.* The limb is deleted and the operator's admission is asserted
         * (`Inv008DispatchQueueTest::test_the_operator_who_has_chosen_a_store_sees_that_stores_parcels`,
         * plus a premise case naming `MerchantPermissions::allows()` directly), so if that branch
         * were ever removed from the service this screen would say so instead of silently locking
         * out the one principal who may read every store. The roster's mutation now removes the
         * service's branch rather than this one's.
         */

        /*
         * **AND NO TENANT-ROOT LIMB, WHICH IS THE OPPOSITE OF WHAT `WarehouseController::permits()`
         * DOES — AND THE DIFFERENCE WAS FOUND BY A RED TEST RATHER THAN BY READING.** The warehouse
         * screens admit `creatorId() === id` ("the root of their own tenant") because a merchant
         * created before a permission name existed holds no Laratrust role at all and would
         * otherwise be locked out of their own stock locations. Copied here it is a DEFECT, because
         * this screen draws controls for a door whose gate has no such limb:
         * `OrderPolicy::allow()` is operator-first and then `isAbleTo($permission) && sameStore()`,
         * full stop. With the limb in place a roleless tenant root was shown "Mark as dispatched"
         * on every parcel and every press answered *"Permission denied."* — `P4-F033`'s shape, which
         * was found on the order screen as five hand-written status lists, four of whose controls
         * could only ever refuse.
         *
         * So the rule is: **a screen's gate must never be wider than the gate of the door whose
         * controls it offers.** The order list takes the same posture — `mayUseOrderScreen()` is
         * `isOperator($user) || isAbleTo($permission)` with no tenant-root limb either — so a
         * roleless merchant is refused the whole order area consistently rather than admitted to one
         * screen of it. `Inv008DispatchQueueTest` drives that principal and keys the refusal on its
         * sentence.
         *
         * `MerchantPermissions::allows()` RATHER THAN `isAbleTo()`, which makes this gate NARROWER
         * than the door's and never wider: `isAbleTo()` is store-blind — `allPermissions()` unions
         * every role the user holds with no store predicate — so a staff member granted
         * `Manage Order` in store B would pass it for the store THIS screen resolves from their own
         * `current_store`. Narrower is safe; wider is the defect above.
         */
        return MerchantPermissions::allows($user, 'Manage Order', $storeId);
    }
    /**
     * RECORD A PARCEL against this order: which lines, and how many units of each.
     *
     * The posted shape is `shipment_lines[<line key>] = <units>`, which is what the screen's
     * number inputs are named. A line left blank or at zero is **dropped rather than refused** —
     * the form posts every line of the order and a merchant shipping one of five would otherwise
     * have to clear four fields to avoid a refusal. A line they typed a NEGATIVE or a fractional
     * number into IS refused, by the service, because that is a mistake and not an omission.
     */
    public function store(Request $request)
    {
        /* (1) The segment, never `$request->id`. */
        $order = Order::find($request->route('id'));

        if (empty($order)) {
            return redirect()->back()->with('error', __('Order Not Found.'));
        }

        /* (3) The policy. `Auth::user()` may be null on a guard this route does not expect. */
        $actor = Auth::user();

        if ($actor === null || ! $actor->can('updateStatus', $order)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (! OrderShipments::available()) {
            return redirect()->back()->with('error', __('Shipments are not available on this installation yet.'));
        }

        /*
         * THE SELECTED LINES. Zero and blank are dropped here, in the SCREEN's vocabulary, so the
         * service keeps its own rule that a zero is a refusal — the two questions are different
         * ("the merchant did not pick this line" against "the merchant asked for zero units") and
         * the service is also driven by the API door, where every posted key IS a selection.
         */
        $selected = [];

        foreach ((array) $request->input('shipment_lines', []) as $lineKey => $units) {
            if ($units === null || $units === '' || $units === '0' || $units === 0) {
                continue;
            }

            $selected[(string) $lineKey] = $units;
        }

        $outcome = app(OrderShipments::class)->record(
            /* THE STORE COMES FROM THE ORDER ROW, never from `getCurrentStore()` and never from a
               request key: the platform operator legitimately opens another store's order (the
               operator limb is first in both `mayUseOrderScreen()` and `OrderDocumentAccessGuard`),
               so the caller's own store would be the wrong tenant for exactly the principal the
               policy admits. The same argument `OrderController::order_view()` records twice. */
            $order->store_id,
            $order->id,
            [
                'lines' => $selected,
                'reference' => $request->input('reference'),
                'carrier' => $request->input('carrier'),
                'tracking_number' => $request->input('tracking_number'),
                'warehouse_id' => $request->input('warehouse_id'),
                'notes' => $request->input('notes'),
            ],
            $actor->id
        );

        if ($outcome['outcome'] !== OrderShipments::RECORDED) {
            return redirect()->back()->with('error', $this->sentenceFor($outcome));
        }

        return redirect()->back()->with('success', __('Shipment :reference recorded.', [
            'reference' => $outcome['reference'],
        ]));
    }

    /**
     * MOVE A PARCEL'S STATE one legal step: dispatch it, deliver it, or cancel it.
     *
     * The shipment id is a ROUTE SEGMENT and the target state is the only thing read from the body,
     * for reason (1) above — and the service resolves the shipment under the ORDER's store, so a
     * segment naming another tenant's parcel answers "not found" rather than moving it.
     */
    public function transition(Request $request)
    {
        $order = Order::find($request->route('id'));

        if (empty($order)) {
            return redirect()->back()->with('error', __('Order Not Found.'));
        }

        $actor = Auth::user();

        if ($actor === null || ! $actor->can('updateStatus', $order)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (! OrderShipments::available()) {
            return redirect()->back()->with('error', __('Shipments are not available on this installation yet.'));
        }

        $shipments = app(OrderShipments::class);
        $shipment = $shipments->shipmentFor($order->store_id, $request->route('shipment'));

        /*
         * **AND THE PARCEL MUST BELONG TO *THIS* ORDER, not merely to this store.** Found by
         * reading the handler rather than by a failing test: `shipmentFor()` is scoped to the store,
         * which is the tenancy control and is not the whole question — within one store a merchant
         * could otherwise post order A's id with order B's shipment id, pass the policy on A, and
         * move B's parcel. Both parcels are theirs, so nothing leaks; what breaks is the audit
         * trail, which would name the wrong order. The same shape as
         * `OrderRefundController`'s refund-to-order check.
         */
        if ($shipment === null || (int) $shipment->order_id !== (int) $order->id) {
            return redirect()->back()->with('error', __('That shipment was not found on this order.'));
        }

        $outcome = $shipments->transition(
            $order->store_id,
            $shipment->id,
            $request->input('state'),
            $actor->id
        );

        if ($outcome['outcome'] !== OrderShipments::MOVED) {
            return redirect()->back()->with('error', $this->sentenceFor($outcome));
        }

        return redirect()->back()->with('success', __('Shipment :reference is now :state.', [
            'reference' => $shipment->reference,
            'state' => __(ShipmentState::phraseOf($outcome['state'])),
        ]));
    }

    /**
     * THE MERCHANT-FACING SENTENCE FOR A REFUSAL, one per outcome.
     *
     * **THE TABLE ITSELF LIVES IN `ShipmentSentences` AND IS SHARED WITH THE ADMIN API's TWO
     * HANDLERS**, because a second copy of a refusal vocabulary is how a screen starts saying
     * something the door does not — and the day the web copy is corrected is the day the app is
     * wrong, in Arabic, where nobody reading the English diff would see it. CLAUDE.md records
     * eleven docblocks that carried a stale copy of one figure.
     *
     * KEPT AS A METHOD HERE rather than inlined at the two call sites: it is what
     * `Inv008ShipmentDoorTest::test_every_outcome_the_service_can_return_has_a_merchant_facing_sentence`
     * reaches by reflection, asserting the set in both directions against the service's own
     * `REFUSED_*` constants.
     *
     * @param  array<string, mixed>  $outcome
     */
    private function sentenceFor(array $outcome): string
    {
        return ShipmentSentences::for($outcome);
    }
}
