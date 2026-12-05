<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\MerchantPermissions;
use App\Services\OrderFulfilment;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\OrderFollowUp;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;

/**
 * `ORD-009` — THE "NEEDS FOLLOW-UP" CENTRE.
 * =================================================================================================
 *
 *     ORD-009  مركز «يحتاج متابعة».
 *
 * WHAT A MERCHANT HAD INSTEAD. `OrderController::orderAttentionCounts()` puts three BADGE COUNTS at
 * the top of the order list — pending, returns requested, and `payment_status = 'Unpaid'` — with no
 * reason attached to any row and no screen that gathers them. Two other things in the tree carry
 * the phrase and are not this: `StoreFinanceController`'s `needs_follow_up` is a count of
 * unreconciled COD captures, and `recovery_queue` is abandoned-basket marketing (Phase 05).
 *
 * This is a door and nothing else: a GET, no other verb declared, not one write. Every reason comes
 * from {@see OrderFollowUp::reasonsFor()}, which is where the five facts and the two refusals to
 * invent a rule are argued at length — no age threshold, and no new normalisation of the free-text
 * `payment_status` column.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SQL IS A SUPERSET AND THE PHP IS THE AUTHORITY
 * -------------------------------------------------------------------------------------------------
 *
 * Two of the five reasons cannot be expressed cleanly as a predicate — `STATE_UNREADABLE` is
 * *"a value the state machine cannot name"*, and `PAYMENT_CONTRADICTS` needs the one
 * case-insensitive comparison `OrderStateDimensions` owns. Deriving either in SQL would be a second
 * definition of "needs follow-up" that could silently disagree with the first.
 *
 * So {@see candidates()} selects a SUPERSET with a cheap predicate and `reasonsFor()` decides each
 * row. One definition, and the query stays bounded instead of walking the whole order book. The
 * superset is asserted to be one: `OrderFollowUpCentreTest` drives a row of every status value
 * through both and fails if the predicate ever excludes a row the authority would have kept.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION AND TENANCY — the order this codebase gets wrong by default
 * -------------------------------------------------------------------------------------------------
 *
 *   1. THE PLATFORM OPERATOR FIRST, because Laratrust has no super-admin bypass here and
 *      `isAbleTo()` alone REFUSES the one principal who may see every store.
 *   2. THE TENANT OWNER, so a merchant created before a permission name existed is not locked out
 *      of their own order book.
 *   3. `Manage Order`, WHICH IS SEEDED, scoped to this store. It is the name the order list and
 *      every order write already require, and no new name is introduced: a name absent from
 *      `Utility::addNewData()` cannot exist as a row and evaluates FALSE for everybody.
 *
 * The store comes from `OperatorStoreSelection::reportStoreId()` and from NO REQUEST KEY. `Order`
 * is in neither `config/tenancy.php`'s `scoped_models` nor under any global scope, so the
 * `where('store_id', …)` below is the whole tenancy control — there is no scope to fall back on,
 * for any principal.
 */
class OrderFollowUpController extends Controller
{
    /** SEEDED by `Utility::addNewData()`; asserted as a premise by the suite. */
    private const PERMISSION = 'Manage Order';

    /** A real store's follow-up list is not a page. Oldest first, so the top is the most overdue. */
    private const PER_PAGE = 25;

    /**
     * THE STATUS VALUES THAT CARRY NO FOLLOW-UP REASON OF THEIR OWN.
     *
     * Delivered (1), cancelled (2) and returned (3) are finished; confirmed (4), picked up (5) and
     * shipped (6) are moving; pre-order (8) is an ORDER TYPE sharing this column (`ORD-003`) and
     * says nothing is waiting. What is left — pending (0), partially paid (7), and anything the
     * machine cannot name — is the superset.
     *
     * A `return_status = 1` row is admitted WHATEVER its status, because a return is requested on a
     * DELIVERED order, which is the normal case. Excluding delivered orders here would have hidden
     * every return request in the shop.
     *
     * @var list<int>
     */
    private const NO_REASON_STATES = [
        FulfilmentStateMachine::STATE_DELIVERED,
        FulfilmentStateMachine::STATE_CANCELLED,
        FulfilmentStateMachine::STATE_RETURN,

        /* STATE_CONFIRMED LEFT THIS LIST ON 2026-12-05 and is deliberately absent. A confirmed
           order carries `AWAITING_PREPARATION` while nothing has been picked, so excluding it
           here would hide exactly the rows that reason exists for -- the superset query would
           never offer them and `reasonsFor()` would never be asked. */
        FulfilmentStateMachine::STATE_PICKED_UP,
        FulfilmentStateMachine::STATE_SHIPPED,
        FulfilmentStateMachine::STATE_PRE_ORDER,
    ];

    /**
     * The follow-up centre: every order waiting on this merchant, grouped by why.
     */
    public function index(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $orders = $this->candidates($resolved)->paginate(self::PER_PAGE);

        $this->attachFulfilmentStages($resolved, $orders);

        /* `reasonsFor()` is the authority. A candidate the superset admitted and the authority
           rejects simply carries no reason and is not shown — which is what makes the predicate
           safe to be a superset rather than exact. */
        $reasons = [];
        $counts = array_fill_keys(OrderFollowUp::REASONS, 0);

        foreach ($orders as $order) {
            $rowReasons = OrderFollowUp::reasonsFor($order);

            if ($rowReasons === []) {
                continue;
            }

            $reasons[$order->id] = $rowReasons;

            foreach ($rowReasons as $reason) {
                $counts[$reason]++;
            }
        }

        return view('order.follow-up', [
            'orders' => $orders,
            'reasons' => $reasons,
            'counts' => $counts,
        ]);
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Attach each row's `ORD-008` fulfilment stage, in ONE query for the whole page.
     *
     * `OrderStateDimensions` reads its inputs and touches no database -- `Order` is `Cachable`, so
     * a projection that queried would serve stale rows, and one called per row would do it 25
     * times. The stage therefore arrives as an attribute the caller sets, and the caller is here,
     * where a single `whereIn` covers the page.
     *
     * **THE STORE IS THE RESOLVED TENANT, NEVER REQUEST INPUT.** `$storeId` comes from
     * {@see self::resolveStore()}, and `order_fulfilment_stages` is not a `scoped_models` entry,
     * so this predicate is the only thing standing between a page of orders and another tenant's
     * stages. The ids are this page's own rows, which were already filtered by the same store.
     *
     * An order with no recorded row reads as {@see FulfilmentStage::NOT_STARTED}, which is what
     * {@see \App\Services\OrderFulfilment::stageFor()} answers for one and is a true statement
     * about an order nobody has begun preparing. When the table is unavailable the batch reader
     * returns `[]` and every row reads `not_started` -- so this is written to leave the attribute
     * UNSET in that case instead, which the projection reports as "not supplied" and which raises
     * no reason at all. Degrading to silence is right; degrading to "every confirmed order needs
     * attention" would be a screen full of noise caused by a missing migration.
     *
     * `fulfilment_stage` IS NOT A COLUMN ON `orders`, and setting it marks the model dirty. That
     * is safe here and only here: this screen renders and saves nothing, which
     * `OrderFollowUpCentreTest::test_the_centre_is_read_only()` asserts by declaring the class's
     * verbs. A future caller that attaches the attribute and then saves the row would try to
     * write a column that does not exist, so attach it where you can see there is no save.
     *
     * @param  \Illuminate\Contracts\Pagination\Paginator|iterable<object>  $orders
     */
    private function attachFulfilmentStages(int $storeId, $orders): void
    {
        if (! OrderFulfilment::available()) {
            return;
        }

        $ids = [];

        foreach ($orders as $order) {
            $ids[] = $order->id;
        }

        $stages = (new OrderFulfilment)->stagesFor($storeId, $ids);

        foreach ($orders as $order) {
            $order->fulfilment_stage = $stages[(int) $order->id] ?? FulfilmentStage::NOT_STARTED;
        }
    }

    /**
     * THE SUPERSET QUERY. Oldest first.
     *
     * `whereNull` is listed beside `whereNotIn` on purpose: SQL's `NOT IN` is UNKNOWN for a NULL
     * operand, so a NULL status would be dropped by the predicate while
     * `FulfilmentStateMachine::stateOf(null)` answers PENDING — i.e. the authority says the row
     * needs follow-up and the query would never have offered it. That is the classic three-valued
     * -logic hole and it would have hidden exactly the orders this screen exists for.
     *
     * `orderBy('id')` as the tiebreak so a page boundary is stable: `order_date` is nullable and
     * two orders placed in the same second would otherwise paginate unpredictably and show or hide
     * a row depending on which page it landed on.
     */
    private function candidates(int $storeId)
    {
        return Order::where('store_id', $storeId)
            ->where(function ($query) {
                $query
                    ->where('return_status', OrderFollowUp::RETURN_REQUEST_PENDING)
                    ->orWhereNull('delivered_status')
                    ->orWhereNotIn('delivered_status', self::NO_REASON_STATES);
            })
            ->orderByRaw('order_date is null desc')
            ->orderBy('order_date')
            ->orderBy('id');
    }

    /**
     * Operator, then the tenant owner, then the seeded permission scoped to this store.
     *
     * @return int|\Illuminate\Http\RedirectResponse
     */
    private function resolveStore()
    {
        /*
         * `auth('web')` NAMED, NOT `auth()`. The default guard is whatever was last signed in, and
         * a visitor holds a `web` and a `customers` session at once because registration is open
         * and the guards are separate. `instanceof User` on top, because a `Customer` and a
         * `DeliveryBoy` are not Laratrust subjects and `isAbleTo()` on one is a FATAL.
         */
        $user = auth('web')->user();

        if (! $user instanceof User) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            /* BEFORE the permission: `allows($user, …, 0)` would evaluate store-scoped roles
               against a store that matches none of them and answer "no" for a reason that has
               nothing to do with the grant. */
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        if (! $this->permits($user, $storeId)) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        return $storeId;
    }

    private function permits(User $user, int $storeId): bool
    {
        if (UserPolicy::isOperator($user)) {
            return true;
        }

        // `creatorId()` returns `$this->id` for type admin/super admin, so this is "the root of
        // their own tenant" and not a second operator check.
        if ((int) $user->creatorId() === (int) $user->id) {
            return true;
        }

        return MerchantPermissions::allows($user, self::PERMISSION, $storeId);
    }
}
