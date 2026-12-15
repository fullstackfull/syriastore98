<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\StoreSettingsAccess;
use App\Support\Commerce\DiscountStackPolicy;
use Illuminate\Http\Request;

/**
 * THE MERCHANT'S DISCOUNT-STACKING RULE. `PRICE-004` / `PRICE-005` / owner ruling `J18`.
 * ======================================================================================
 *
 * One setting, one store, one of two declared values. Owner ruling `J18` (2026-12-03) authorises
 * stacking *"**only** where explicitly authorized by merchant configuration"*, and this is where a
 * merchant does the authorising. Without it `DiscountStackPolicy` would be a rule no merchant can
 * reach, which is not a delivered capability.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A DEDICATED CONTROLLER RATHER THAN A 29TH METHOD ON `SettingController`
 * -------------------------------------------------------------------------------------------------
 * That class is 2,000+ lines with 28 tab writers, and three line-keyed inventories read it. This
 * writer touches money — it decides whether a shopper's coupon reaches a discounted line — so it
 * is worth being readable on its own. The GET still renders through the shared tab machinery
 * (`SettingController::settingForm()`'s `$views` map), so there is exactly one settings screen.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GATE IS THE SHARED ONE, AND IT IS NOT THE MENU
 * -------------------------------------------------------------------------------------------------
 * `StoreSettingsAccess::permits()` — operator, then the store owner, then `Manage Setting`. The
 * tab is hidden from a user without the permission, but `P1-SEC-27` and `P1-SEC-30` were both
 * exactly this: a settings tab whose POST target had no check at all, reachable by URL by any
 * logged-in user of the store. A hidden menu entry is not a control.
 *
 * A refusal is a redirect with an error flash, **never a 401**: `CLAUDE.md` records that the
 * shipped Flutter app forces a logout on any 401, and this route is a web form in any case.
 *
 * -------------------------------------------------------------------------------------------------
 * THE VALUE IS AN ENUMERATED SET, NOT A STRING THE CALLER CHOOSES
 * -------------------------------------------------------------------------------------------------
 * `Rule::in(DiscountStackPolicy::MODES)` — the same constant the pricing engine reads, so a mode
 * cannot be stored that the engine would not recognise. `DiscountStackPolicy::modeFor()` already
 * fails an unknown value to `STACK_ALL`, but relying on that would mean the panel accepting a
 * value and the engine silently ignoring it, which is how a merchant comes to believe a rule is on
 * when it is off.
 *
 * `Setting::putForStore()` addresses the row by `(name, store)` rather than by the saving user —
 * `P1-PLT-07`: with `created_by` in the match key, a staff save inserted a SECOND row for the same
 * name in the same store instead of updating the owner's, and the readers serve the owner's.
 */
class DiscountStackSettingController extends Controller
{
    /**
     * Store this store's stacking mode.
     *
     * The store is `getCurrentStore()` — the authenticated principal's own current store — never
     * a `store_id` from the request. `CLAUDE.md` §1: a tenant predicate built from caller-supplied
     * input only compares the caller's own two values, and `Setting` carries no effective global
     * scope, so this is the whole of the tenancy here.
     */
    public function store(Request $request)
    {
        if (! StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'discount_setting']);

        /*
         * AND THE WRITE REFUSES WHEN NO TENANT RESOLVES, which the gate above does not cover.
         * `getCurrentStore()` answers `null` for a signed-in user with no `current_store` and no
         * store of their own, and `Setting::putForStore()` would then write a row keyed to NO
         * store. `DiscountStackPolicy::modeFor()` already refuses a non-positive store id and
         * returns the default, so such a row can never reach a price -- that is the important
         * half, and it is closed on the READ side where every caller passes through it. This arm
         * closes the other half: `CLAUDE.md` records `null_tenant => 'open'`, which is exactly how
         * a row belonging to no tenant comes to answer for one, so a money-adjacent setting is not
         * stored without a tenant to own it.
         */
        $ssStoreId = getCurrentStore();

        if (empty($ssStoreId)) {
            return redirect()->back()->with('error', __('No store is selected, so this setting cannot be saved.'));
        }

        $validator = \Validator::make($request->all(), [
            'discount_stacking' => ['required', 'string', \Illuminate\Validation\Rule::in(DiscountStackPolicy::MODES)],
        ], [
            'discount_stacking.required' => __('Choose how discounts combine.'),
            'discount_stacking.in' => __('Choose one of the two discount rules offered.'),
        ]);

        if ($validator->fails()) {
            /*
             * THE REFUSAL NAMES THE FIELD. `SettingsRefusalNamesEveryFieldTest` records why: a
             * bare "Something is wrong" leaves a merchant on a 26-tab screen with no idea which
             * control refused.
             */
            return redirect()->back()->with('error', implode(' ', $validator->getMessageBag()->all()));
        }

        $status = Setting::putForStore(
            DiscountStackPolicy::SETTING,
            $request->input('discount_stacking'),
            $ssStoreId,
            auth()->user()->id
        );

        /*
         * AND THE READ PATH IS FLUSHED. `Setting` is `Cachable` (`CLAUDE.md` §1: most models are),
         * so without this the very next page load — and `DiscountStackPolicy::modeFor()` with it —
         * serves the pre-save row, and the merchant sees their own change not take effect.
         */
        (new Setting)->flushCache();

        if (isset($status)) {
            return redirect()->back()->with('success', __('Discount rules successfully updated.'));
        }

        return redirect()->back()->with('error', __('Something is wrong'));
    }
}
