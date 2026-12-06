<?php

namespace App\Http\Controllers;

use App\Services\CodReconciliationReport;
use App\Services\MerchantPermissions;
use App\Policies\UserPolicy;
use Illuminate\Http\Request;

/**
 * `P04-COD-01` — THE CASH-ON-DELIVERY RECONCILIATION SCREEN.
 * =================================================================================================
 *
 * The owner's decision of 2026-10-24 requires *"a separate verified cash collection event,
 * recording the collector (merchant, courier or delivery company), collection amount, time and
 * supporting evidence"*, and `J57` refused the engineering recommendation to leave the workflow
 * declared complete behind a door: *"Complete the approved collection and settlement workflow."*
 * Recording and settlement both exist. **Reconciliation did not** — every reader of
 * `cod_collection_events` in the application was per order, so a merchant could see one parcel's
 * cash and could not total the bag a driver handed them. A record nobody can total is not a
 * reconciliation, and `ADM-001`'s rule applies one level down: a built mechanism nobody can read
 * is not delivered.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION: OPERATOR FIRST, THEN `Manage Order`, AND THE STORE FROM THE PRINCIPAL
 * -------------------------------------------------------------------------------------------------
 * `MerchantPermissions::allows()` is the established gate and it is operator-first by construction
 * — `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR in this codebase, so a bare permission check
 * is a lockout rather than a tightening (`FinancePermission` records that happening once for six
 * finance names). `Manage Order` and **not a new permission name**: a permission no row exists for
 * can be held by no role, which is a permanent 403 until somebody seeds it, and
 * `OrderPolicy::recordCashCollection()` already uses `Manage Order` for the WRITE this screen only
 * reads. A reader may not be gated more tightly than the writer.
 *
 * THE STORE IS `getCurrentStore()`'s AND NOT A `store_id` THE CALLER SUPPLIES. A tenant predicate
 * built from caller input only compares the caller's own two values — four defects in this
 * codebase. This handler accepts no `store_id` at all.
 *
 * **AN OPERATOR WHO HAS CHOSEN NO MERCHANT IS REFUSED, which is `P4-F031`'s shape on a READ.**
 * `getCurrentStore()` answers the literal `1` for a `super admin` with an empty `current_store` —
 * its own comment says "Default store for super admin" — so without this limb the platform
 * operator would be shown whichever tenant owns store 1 and told it was a reconciliation. On a
 * cash report that is a cross-tenant disclosure of money. The predicate is
 * `StoreFinanceController::operatorHasChosenNoStore()`'s, written out here for the same reason that
 * file gives: operator AND `current_store` empty, the same `empty()` on the same column the helper
 * branches on, so it cannot disagree with the fallback it guards. A SELECTED operator keeps
 * working, which is owner decision 7's second clause.
 *
 * -------------------------------------------------------------------------------------------------
 * IT DECIDES NOTHING ABOUT MONEY
 * -------------------------------------------------------------------------------------------------
 * Every state, label and total is {@see CodReconciliationReport}'s, which in turn asks
 * {@see \App\Support\Orders\CodCollectionState}, which asks
 * {@see \App\Services\CodSettlementRule}. This handler authorises, resolves the store, passes two
 * dates and renders. It writes nothing: there is no POST here, and settling an order stays at
 * `OrderController::order_payment_status()` behind the rule it already asks.
 *
 * @see \App\Services\CodReconciliationReport  the read, the window and the cap
 * @see \App\Http\Controllers\CodCollectionController  the recording door
 */
class CodReconciliationController extends Controller
{
    public function index(Request $request, CodReconciliationReport $report)
    {
        $caller = auth()->user();

        if ($caller === null) {
            return redirect()->route('login');
        }

        /*
         * REFUSED BEFORE THE PERMISSION IS ASKED, because an unselected operator HOLDS the
         * permission — `MerchantPermissions::names()` returns the wildcard for an operator — so
         * asking the gate first would admit them and then report store 1's cash. The order of
         * these two limbs is the control.
         */
        if (UserPolicy::isOperator($caller) && empty($caller->current_store)) {
            return redirect()->route('dashboard')
                ->with('error', __('No store is selected.'));
        }

        $storeId = getCurrentStore();

        if (empty($storeId)) {
            return redirect()->route('dashboard')
                ->with('error', __('No store is selected.'));
        }

        if (! MerchantPermissions::allows($caller, 'Manage Order', $storeId)) {
            return redirect()->route('dashboard')
                ->with('error', __('Permission denied'));
        }

        /*
         * `is_string` AND NOT A CAST. `?from[]=x` arrives as an ARRAY, and `(string) []` is a
         * PHP error rather than a date the window can refuse — the same shape as the
         * `cpm_trans_id[]=x` delivery `GuardsGatewayReturn` refuses. Anything that is not a string
         * is handed over as null, which the report reads as "use the default window".
         */
        $ssDate = static function ($value): ?string {
            return is_string($value) ? $value : null;
        };

        return view('order.cod-reconciliation', [
            'ssCod' => $report->forStore(
                $storeId,
                $ssDate($request->query('from')),
                $ssDate($request->query('to')),
            ),
        ]);
    }
}
