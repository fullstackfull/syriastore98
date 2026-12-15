<?php

namespace App\Http\Controllers;

use App\Policies\UserPolicy;
use App\Support\Orders\PickList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * `ORD-008` — THE WAREHOUSE WAVE. ONE PICK LIST FOR SEVERAL ORDERS.
 * =================================================================================================
 *
 * `ORD-008`'s first noun is «Picking», and four of its five nouns were already built (see
 * {@see \App\Support\Orders\PickList} for the measurement and for what this adds). The gap this
 * door closes is that every existing surface is PER ORDER: a picker fetching nine orders got nine
 * slips and had to add up the same SKU nine times. This prints one line per SKU with the total.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A CONTROLLER OF ITS OWN, AND NOT A METHOD ON `OrderController`
 * -------------------------------------------------------------------------------------------------
 *
 * The `OrderShipmentController` precedent, for the same measured reason:
 * `Feature\Merchant\OrderActionPermissionCensusTest`'s completeness check enumerates every route
 * whose action begins with `OrderController@` and fails for any that is neither censused nor
 * declared as guarded elsewhere. A handler added there is a census edit, which this slice is not
 * authorised to make. A controller named for its one job also keeps the narrowness readable from
 * the route list instead of from a docblock.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, IN THE ORDER IT HAS TO BE IN
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `@can()` and `$user->can()` are
 *    always false here, and `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR — on a database built
 *    from source no role holds the order permissions at all. `UserPolicy::isOperator()` is asked
 *    before `isAbleTo()`, the ordering `OrderPolicy::allow()` records as having locked the
 *    operator out of four handlers when it was the other way round.
 *
 * 2. **THEN THE PERMISSION**, `Show Order`: this is a READ of orders a merchant can already open
 *    one at a time, so it is the read permission and not `Manage Order`. A door that demanded a
 *    write permission to print a document would push merchants to give pickers more than they need.
 *
 * 3. **THEN THE STORE, FROM THE PRINCIPAL AND NEVER FROM THE REQUEST.** CLAUDE.md: a predicate
 *    built from caller-supplied input is not a tenant check — it only compares the caller's own
 *    two values, and that shape has produced four separate defects here. The order ids ARE the
 *    caller's input; the store they are filtered against is not.
 *
 * 4. **AND AN OPERATOR WHO HAS CHOSEN NO MERCHANT IS REFUSED**, which is not the same question as
 *    (1) and is the one a reader skips. `getCurrentStore()` answers the LITERAL `1` for a
 *    `super admin` with an empty `current_store` — its own comment says "Default store for super
 *    admin" — so without this limb an unselected operator would print whichever tenant owns store
 *    1, a disclosure rather than a misattribution because this handler only reads. `P4-F031` and
 *    Owner Decision 7 forbid the write form of exactly this; the predicate is
 *    `StoreFinanceController::operatorHasChosenNoStore()`'s, on the same column the helper
 *    branches on, so it cannot disagree with the fallback it guards.
 *
 * **WHY NOT `OrderDocumentAccessGuard`, WHICH OWNS EVERY OTHER ORDER DOCUMENT.** Its `TARGETS` map
 * is keyed on a URI carrying one `{id}` and decides ONE order's ownership. A wave names many, so
 * there is no single row for it to resolve and no earlier decision for this handler to lean on.
 * That is also why {@see PickList::forOrders()} carries a tenant predicate while
 * {@see \App\Support\Orders\PackingSlip::forLines()} is documented as having to carry none: the
 * slip's lines arrive already authorised, the wave's ids arrive from a query string.
 *
 * **THE REFUSALS ARE DISTINGUISHABLE BY REASON, not by status.** CLAUDE.md records that a gateless
 * handler's own "not found" branch is also a 302, so a 302 from a missing row and a 302 from a gate
 * are the same status and opposite facts. Each refusal below carries its own message and
 * `Ord008PickListDoorTest` keys on the message.
 */
class OrderPickListController extends Controller
{
    /** The merchant is not allowed here at all. */
    public const REFUSED_NOT_AUTHORISED = 'You do not have permission to view this.';

    /** An operator who has selected no merchant. Reuses the existing translated sentence. */
    public const REFUSED_NO_STORE = 'No store is selected.';

    /** The wave named nothing usable. */
    public const REFUSED_NO_ORDERS = 'Choose at least one order to pick.';

    /**
     * `GET order-pick-list?orders[]=…`
     *
     * READ ONLY. It writes nothing — not a fulfilment stage, not a shipment, not a stock movement.
     * Marking the wave picked stays with `OrderFulfilment`, per order, where the owner's 2026-11-29
     * stage decision put it; a document that silently advanced a stage would make printing a
     * side effect.
     */
    public function index(Request $request)
    {
        $actor = auth()->user();

        if ($actor === null) {
            return redirect()->back()->with('error', __(self::REFUSED_NOT_AUTHORISED));
        }

        $isOperator = UserPolicy::isOperator($actor);

        if (! $isOperator && ! $actor->isAbleTo('Show Order')) {
            return redirect()->back()->with('error', __(self::REFUSED_NOT_AUTHORISED));
        }

        if ($isOperator && empty($actor->current_store)) {
            return redirect()->back()->with('error', __(self::REFUSED_NO_STORE));
        }

        $storeId = getCurrentStore();

        if (empty($storeId) || getStoreById($storeId) === null) {
            return redirect()->back()->with('error', __(self::REFUSED_NO_STORE));
        }

        $requested = $request->input('orders', []);

        if (! is_array($requested)) {
            // A single `?orders=12` is a legitimate shape from a hand-built link.
            $requested = [$requested];
        }

        try {
            $wave = PickList::forOrders($requested, $storeId);
        } catch (\Exception $e) {
            /* The same argument `OrderController::order_packing_list()` records: a caught exception
               that leaves no trace is a defect in its own right, and the bindings here are order
               ids and a store id, both already known to an authorised caller. No customer field,
               no price, no credential. */
            Log::warning('order pick list could not be built', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'at' => $e->getFile() . ':' . $e->getLine(),
                'store_id' => (int) $storeId,
            ]);

            return redirect()->back()->with('error', __('Something was wrong.'));
        }

        if ($wave['orders'] === []) {
            return redirect()->back()->with('error', __(self::REFUSED_NO_ORDERS));
        }

        /*
         * THE DOCUMENT'S LOCALE, DIRECTION AND LOGO COME FROM THE STORE, through the same service
         * every other order document uses — `P1-SEC-11` criteria 1 and 4: `Utility::Setting()`
         * would hand a platform operator printing a merchant's wave their OWN logo and an
         * `lang="en"` with no `dir`.
         */
        $documentLocale = \App\Services\DocumentDirection::localeFor((int) $storeId);
        $documentRtl = \App\Services\DocumentDirection::isRtl((int) $storeId);
        $invoice_logo = \App\Services\DocumentDirection::invoiceLogoFor((int) $storeId);

        return view('order.pick-list', compact('wave', 'documentLocale', 'documentRtl', 'invoice_logo'));
    }
}
