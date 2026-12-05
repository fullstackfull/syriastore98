<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\ReturnWindowPolicy;
use App\Services\StoreSettingsAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * THE MERCHANT'S RETURN WINDOW.  OWNER DECISION 10, 2026-12-05.  `P04-RET-02`.
 *
 * *"Allow merchant configuration subject to applicable statutory customer rights and approved
 * product policy."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY ITS OWN DOOR AND NOT `OrderRefundController::updateStatus()`
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The control sits in the Refund tab of the Settings screen, beside the four toggles that handler
 * writes — but it cannot go through it. `updateStatus()` loops over **every posted name** and writes
 * each into `order_refund_settings.is_active`, a boolean-ish column for a switch. A window is a
 * NUMBER OF DAYS in `settings`, and routing it through a boolean writer would store `14` in a column
 * every reader treats as on/off and leave the window unreadable — the same class of defect as the
 * accessor `14f514dcf` removed, where a value landed somewhere nothing could read it back from.
 *
 * So this is one handler, one field, and a validator that is a real range rather than `required`.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * AUTHORIZATION: `StoreSettingsAccess::permits()`, THE SAME GATE AS THE PANEL IT SITS IN
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Not a hand-written check. That service already asks the three questions in the order this
 * codebase requires, and getting that order wrong is a lockout rather than a tightening:
 *
 *   1. the platform OPERATOR first — Laratrust here has `permissions_as_gates => false` and there is
 *      no super-admin bypass, so `isAbleTo()` ALONE REFUSES the operator (CLAUDE.md);
 *   2. the tenant OWNER, through `User::creatorId()`, the application's own definition of the root
 *      of a tenant rather than a re-implemented string comparison;
 *   3. `isAbleTo('Manage Setting')`, the permission behind the Settings menu entry this panel lives
 *      under.
 *
 * `refund.settings` — the handler for the four toggles in the same panel — asks exactly this
 * (`P1-SEC-27`), so a merchant who can save the toggles can save the window and no other principal
 * can save either. One gate, two writers, no drift.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE STORE COMES FROM THE PRINCIPAL. THERE IS NO `store_id` IN THE REQUEST
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `getCurrentStore()` resolves the web-guard principal's own store (and resolves a staff member to
 * their employer), which is what every sibling settings writer uses. CLAUDE.md records four separate
 * defects from a predicate built out of caller-supplied input: *"a tenant predicate built from
 * `$request->store_id` is not a tenant check — it only compares the caller's own two values."*
 * This handler reads no store from the request at all, so there is nothing to compare.
 *
 * A principal for whom no store resolves is REFUSED rather than defaulted. `settings` has a
 * nullable `store_id` and a write with a null one is a row every store's `GetValueByName()` can
 * read, so defaulting would publish one merchant's window to the whole platform.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS CANNOT DO, BY CONSTRUCTION
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *  - **It cannot change an order already placed.** The terms are snapshotted onto
 *    `order_return_policies` at order creation and read from there; this writes only the figure
 *    FUTURE orders will snapshot. That is the ruling's own clause, and
 *    `ReturnWindowPolicyTest::test_a_later_setting_change_does_not_move_an_existing_orders_entitlement`
 *    is what holds it.
 *  - **It cannot remove a statutory right.** {@see ReturnWindowPolicy::PROTECTED_REASONS} is a
 *    constant, not a setting, and `refusalFor()` consults it BEFORE it looks at any window. A
 *    merchant setting the window to 0 still takes back defective, incorrect and misdescribed goods.
 *    The panel says so on screen, in both languages, so the merchant is not left to infer it.
 *  - **It cannot store a figure outside `0..MAX_WINDOW_DAYS`.** The validator refuses, and
 *    `configuredDaysFor()` independently falls back to the authorised default for anything
 *    unusable — two layers, because rows exist from before any rule (the lesson
 *    `StoredPathPolicy` records: validate where the value is READ, not only where it is written).
 */
class ReturnPolicySettingController extends Controller
{
    /**
     * Store the per-store return window.
     *
     * Answers a redirect back with a flash, like every sibling settings writer, and puts the Refund
     * tab back in the session so the merchant lands on the panel they submitted.
     */
    public function update(Request $request)
    {
        if (! StoreSettingsAccess::permits(Auth::user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $storeId = getCurrentStore();

        if (empty($storeId)) {
            /*
             * No store resolved. Refused rather than written with a null `store_id`: see the class
             * header — such a row is readable by every store.
             */
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'refund_setting']);

        /*
         * A RANGE, NOT `required`. `integer|min:0|max:365` is the whole rule: 0 is a legitimate
         * window (the delivery day itself) and the ceiling is the service's own constant, so the
         * form and the reader cannot disagree about what is storable.
         */
        $validator = \Validator::make($request->all(), [
            'return_window_days' => ['required', 'integer', 'min:0', 'max:' . ReturnWindowPolicy::MAX_WINDOW_DAYS],
        ], [
            'return_window_days.*' => __('Enter a return window between :min and :max days.', [
                'min' => 0, 'max' => ReturnWindowPolicy::MAX_WINDOW_DAYS,
            ]),
        ]);

        if ($validator->fails()) {
            return redirect()->back()->with('error', __('Enter a return window between :min and :max days.', [
                'min' => 0, 'max' => ReturnWindowPolicy::MAX_WINDOW_DAYS,
            ]));
        }

        /*
         * `updateOrCreate` keyed on (name, store_id), which is how `GetValueByName()` reads it —
         * `pluck('value', 'name')` over the store's rows, so a duplicate name would make the
         * answer depend on row order. `RefundPolicy::allows()`'s docblock records what that costs
         * on a table that permits duplicates: the screen and the gate can disagree about one store.
         */
        Setting::updateOrCreate(
            ['name' => ReturnWindowPolicy::SETTING_NAME, 'store_id' => $storeId],
            ['value' => (string) (int) $request->return_window_days, 'created_by' => Auth::id()]
        );

        return redirect()->back()->with('success', __('Return policy saved successfully.'));
    }
}
