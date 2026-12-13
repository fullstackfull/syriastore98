<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\DocumentDirection;
use App\Support\Api\AdminApiStore;
use App\Support\Orders\PickList;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * `ORD-008` — THE WAREHOUSE WAVE ON A PHONE. ONE PICK LIST FOR SEVERAL ORDERS.
 * =================================================================================================
 *
 * WHAT WAS MISSING, MEASURED FROM BOTH SIDES. Four sibling order documents ship on the web — the
 * invoice (`order-receipt/{id}`), the shipping label (`shippinglabel/pdf/{id}`), the per-order
 * packing list (`order-packing-list/{id}`) and this one, the wave (`order-pick-list?orders[]=…`) —
 * and the admin app has **only the invoice**. The wave is the one a picker actually walks with, and
 * it was reachable from a browser alone: a merchant standing in their own warehouse holding a phone
 * had no way to see which SKUs a batch of orders needs.
 *
 * **THE DATA, NOT THE DOCUMENT.** The web twin renders `order.pick-list`, a printable Blade. This
 * returns the SAME `PickList::forOrders()` array as JSON, so the app lays the wave out natively
 * instead of displaying somebody else's HTML in a web view — and so the two surfaces cannot disagree
 * about what is in the wave, because they call one builder.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, LIMB FOR LIMB FROM THE WEB TWIN
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `@can()` and `$user->can()` are
 *      ALWAYS false here and `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR — on a database built
 *      from source no role holds the order permissions at all.
 *   2. **THEN `Show Order`**, the READ permission and not `Manage Order`: this is a read of orders a
 *      merchant can already open one at a time, and a door that demanded a write permission to
 *      print a document would push merchants to give pickers more than they need. It is the same
 *      seeded name the web twin asks for, not a new one — `Utility::addNewData()` is the seeder, so
 *      a name absent from it is a row nobody holds and the feature would ship refused for everybody.
 *   3. **THEN THE STORE, FROM THE PRINCIPAL AND NEVER FROM THE REQUEST.** The ORDER IDS are the
 *      caller's input; the store they are filtered against is not. CLAUDE.md: a predicate built from
 *      caller-supplied input is not a tenant check — it only compares the caller's own two values.
 *   4. **AND AN OPERATOR WHO HAS CHOSEN NO MERCHANT IS REFUSED**, which is not the same question as
 *      (1) and is the one a reader skips. {@see AdminApiStore} resolves NOTHING for an operator who
 *      names no store, which is narrower than the web twin's own guard: that one reads
 *      `getCurrentStore()`, whose hard-coded literal `1` is a real merchant's tenant.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the TOKENABLE
 * CLASS, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it here while `auth('web')` stays
 * null — and a `Customer` token takes the SAFE branch of the shape that produced thirty-one measured
 * defects in this codebase, so all three kinds are driven by the tests.
 *
 * **WHY NOT `OrderDocumentAccessGuard`, WHICH OWNS EVERY OTHER ORDER DOCUMENT.** Its `TARGETS` map
 * is keyed on a URI carrying one `{id}` and decides ONE order's ownership. A wave names many, so
 * there is no single row for it to resolve and no earlier decision to lean on. That is also why
 * {@see PickList::forOrders()} carries a tenant predicate of its own while
 * {@see \App\Support\Orders\PackingSlip::forLines()} is documented as having to carry none.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND EVERY REFUSAL IS HTTP 200 + `status: 0`
 * -------------------------------------------------------------------------------------------------
 *
 * It writes nothing — not a fulfilment stage, not a shipment, not a stock movement. Marking the wave
 * picked stays with `OrderFulfilment`, per order, where the owner's 2026-11-29 stage decision put
 * it; a document that silently advanced a stage would make printing a side effect, and the app
 * already has `POST api/admin/orders/fulfilment-stage` for the write.
 *
 * **NEVER A 401 ON ANY PATH**, because the shipped app force-clears its session on one. The three
 * refusal sentences are the WEB handler's own constants, imported rather than re-typed
 * ({@see OrderPickListController::REFUSED_NOT_AUTHORISED} and its two siblings), so the phone and
 * the browser cannot come to describe one refusal differently — and each is distinguishable by
 * REASON, which is the rule that matters: a `status: 0` from a gate and a `status: 0` from an empty
 * wave are the same envelope and opposite facts.
 *
 * @see \App\Http\Controllers\OrderPickListController  the web twin, whose refusals this imports
 * @see \App\Support\Orders\PickList                   the one builder both doors call
 */
class OrderPickListApiController extends Controller
{
    use ApiResponser;

    /** The seeded READ ability the web twin requires. No new name is introduced. */
    public const PERMISSION = 'Show Order';

    /**
     * `GET api/admin/orders/pick-list?orders[]=…`
     *
     *     orders[]   the wave. Capped, de-duplicated and integer-validated by
     *                {@see PickList::forOrders()}, then filtered against the PRINCIPAL's store — a
     *                single `?orders=12` is accepted too, which is a legitimate shape from a
     *                hand-built link and the web twin takes it as well.
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *
     * READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(OrderPickListController::REFUSED_NOT_AUTHORISED));
        }

        if (! UserPolicy::isOperator($principal) && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->error([], __(OrderPickListController::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(OrderPickListController::REFUSED_NO_STORE));
        }

        /*
         * READ FROM `query()` AND NOT `$request->input('orders')`, which the web twin uses. The web
         * route is a GET inside the panel group and has no body to confuse it; this one is reached
         * by a client that may send both, and `Request::input()` reads the merged bag. Naming the
         * source exactly is the same discipline `StockHoldApiController` applies to `store_id`.
         */
        $requested = $request->query('orders', []);

        if (! is_array($requested)) {
            $requested = [$requested];
        }

        try {
            $wave = PickList::forOrders($requested, $storeId);
        } catch (\Exception $e) {
            /* The same argument the web twin records: a caught exception that leaves no trace is a
               defect in its own right, and the bindings here are order ids and a store id, both
               already known to an authorised caller. No customer field, no price, no credential. */
            Log::warning('order pick list could not be built', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'at' => $e->getFile() . ':' . $e->getLine(),
                'store_id' => (int) $storeId,
                'surface' => 'api/admin/orders/pick-list',
            ]);

            return $this->error([], __('Something was wrong.'));
        }

        if ($wave['orders'] === []) {
            /*
             * A REFUSAL AND NOT AN EMPTY SUCCESS. "No order in this wave is yours" and "here is an
             * empty wave" are different facts, and an app that rendered the second would show a
             * picker a blank sheet with nothing to ask about. `refused` travels on the refusal too,
             * so the merchant learns the ids named something — a COUNT and never the ids, because
             * echoing back an id belonging to another tenant confirms its existence.
             */
            return $this->error(
                ['refused' => (int) $wave['refused']],
                __(OrderPickListController::REFUSED_NO_ORDERS)
            );
        }

        return $this->success([
            'store_id' => $storeId,
            /*
             * THE DOCUMENT'S LOCALE, DIRECTION AND LOGO COME FROM THE STORE, through the same
             * service every other order document uses — `P1-SEC-11` criteria 1 and 4:
             * `Utility::Setting()` would hand a platform operator reading a merchant's wave their
             * OWN logo and an `lang="en"` with no direction. The app needs all three to lay the
             * wave out the way the printed sheet looks.
             */
            'locale' => DocumentDirection::localeFor($storeId),
            'rtl' => DocumentDirection::isRtl($storeId),
            'logo' => DocumentDirection::invoiceLogoFor($storeId),
            /*
             * THE WAVE, EXACTLY AS THE BUILDER ANSWERS IT, and the keys are spread rather than
             * re-mapped so a field added to `PickList` reaches the app without a second edit here —
             * and so no key can be renamed on the way out, which is how a client ends up parsing a
             * name the server stopped sending. `orders` and `skus` are `list<>`s, so `json_encode`
             * emits JSON ARRAYS: `ShipmentPayload::forOrder()` measured the hazard, where a PHP
             * array keyed `'0','2'` emits an OBJECT and one keyed `'0','1'` emits an array, so a
             * client received two different JSON types from one endpoint.
             *
             * IT CARRIES NO MONEY, which is `PickList`'s own definition: no price, no total, no
             * payment state. The priced document for an order is the receipt, so no figure here can
             * disagree with the order's own totals.
             */
            'orders' => $wave['orders'],
            'skus' => $wave['skus'],
            'units' => (int) $wave['units'],
            'distinct' => (int) $wave['distinct'],
            'returned' => (int) $wave['returned'],
            /*
             * AN ID THAT IS NOT THIS STORE'S IS REPORTED, NOT SILENTLY DROPPED — a picker handed a
             * list quietly missing two orders packs a wave short and finds out at dispatch.
             */
            'refused' => (int) $wave['refused'],
            /*
             * SAID OUT LOUD RATHER THAN LEFT TO BE INFERRED: the builder caps a wave, so a client
             * that sent more ids than this is looking at a TRUNCATED wave and must be able to tell.
             * Read from the constant, so the two cannot drift.
             */
            'max_orders' => PickList::MAX_ORDERS,
        ], 'order pick list');
    }
}
