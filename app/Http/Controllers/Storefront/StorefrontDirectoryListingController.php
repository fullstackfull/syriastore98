<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Store;
use App\Policies\UserPolicy;
use App\Services\StoreSettingsAccess;
use App\Support\Storefront\StorefrontDirectoryListing;
use Illuminate\Http\Request;

/**
 * THE MERCHANT'S OWN CONTROL OVER BEING LISTED IN THE PLATFORM STORE DIRECTORY.
 * `P03-MP-01` §8 bullet 8.
 * =================================================================================================
 *
 * The decision this implements, and why it needed no owner authorisation, is recorded once on
 * {@see \App\Support\Storefront\StorefrontDirectoryListing}. This class is the door.
 *
 * -------------------------------------------------------------------------------------------------
 * A DEDICATED CONTROLLER, FOR THE REASON `DiscountStackSettingController` GIVES
 * -------------------------------------------------------------------------------------------------
 * `SettingController` is 2,000+ lines with 28 tab writers and **three line-keyed inventories read
 * it** — `SettingsRefusalNamesEveryFieldTest`'s `REPAIRED` map is `line => handler`, and CLAUDE.md
 * records that map citing the wrong validation rule after lines were inserted above its pins, found
 * three red tests deep in the required Feature gate. Adding a 29th method there would have been a
 * line-key risk for no gain. The GET side adds nothing: the control renders inside the SEO tab's
 * existing `storefront_visibility` panel, through the shared tab machinery, so there is still
 * exactly one settings screen and **no new named GET route** (which would also oblige a contextual
 * help surface).
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE IS THE CALLER'S OWN TENANT'S, AND THIS DOOR IS DELIBERATELY STRICTER THAN ITS SIBLINGS
 * -------------------------------------------------------------------------------------------------
 * `getCurrentStore()` is the right source for a panel screen and every sibling settings writer uses
 * it — but it is not sufficient here, and the SEO tab's own branch in `SettingController` already
 * says why in its comment: **it returns the hardcoded literal `1` for a `super admin` with no
 * `current_store`**. For the money-adjacent siblings that is latent (their readers refuse a
 * non-positive store); for this control it would mean an operator landing on the settings screen
 * and flipping **store 1's** listing — a real merchant's shop quietly leaving the public directory,
 * written as that merchant's own setting. So two further facts are required:
 *
 *  - the resolved store ROW must exist (`$storeExists`, the same guard the SEO tab applies); and
 *  - it must have been created by the caller's own **merchant** tenant root
 *    (`UserPolicy::merchantTenantRoot()`), which `P1-SEC-66` established as the only safe spelling
 *    of "the stores this user owns": `creatorId()` alone is the OPERATOR's id for a user rooted at
 *    the platform, which selected the operator's stores.
 *
 * **THE OPERATOR IS REFUSED BY THAT SAME PREDICATE RATHER THAN BY A BRANCH, and that is the design
 * rather than an accident.** `merchantTenantRoot()` answers null for a `super admin`
 * (`UserPolicy::isMerchantRow()` excludes the operator), so the one check that scopes a merchant to
 * their own stores also keeps this control out of operator hands — which is decision 2 in the
 * service's docblock. One decision point, and a special case that cannot be forgotten in a later
 * edit. CLAUDE.md's `GAP-307` is the hazard of an unreachable handler check; this is the opposite
 * shape, a reachable check that is the ONLY check, driven per principal by
 * `PlatformDirectoryListingTest`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE VALUE IS A DECLARED PAIR, AND THE REFUSAL IS A REDIRECT
 * -------------------------------------------------------------------------------------------------
 * `boolean` on a checkbox the panel always posts (a hidden `0` precedes the box, so "unlist" is
 * expressible — an unchecked box posts nothing, which is precisely why this is not a field on the
 * blanket `meta-seo.settings` form). The stored value is then `StorefrontDirectoryListing::LISTED`
 * or `::NOT_LISTED` and never the caller's bytes.
 *
 * A refusal is a redirect with an error flash, **never a 401**: CLAUDE.md records that the shipped
 * Flutter app forces a logout on any 401, and this is a web form in any case.
 */
class StorefrontDirectoryListingController extends Controller
{
    public function store(Request $request)
    {
        $user = auth()->user();

        if (! StoreSettingsAccess::permitsStoreScreen($user)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'seo_setting']);

        $storeId = (int) (getCurrentStore() ?? 0);
        $root = UserPolicy::merchantTenantRoot($user);

        /*
         * `withoutGlobalScopes()` to match the SEO tab's own read: `Store` carries no effective
         * global scope (CLAUDE.md's scoped-model table), so this is explicit rather than load-
         * bearing, and the OWNERSHIP predicate below is the whole of the tenancy here.
         */
        $store = $storeId > 0 && $root !== null
            ? Store::withoutGlobalScopes()->whereKey($storeId)->where('created_by', $root)->first()
            : null;

        if ($store === null) {
            return redirect()->back()->with('error', __('No store of your own is selected, so this setting cannot be saved.'));
        }

        $validator = \Validator::make($request->all(), [
            'store_sitemap_listed' => ['required', 'boolean'],
        ], [
            'store_sitemap_listed.required' => __('Choose whether your shop appears in the platform store directory.'),
            'store_sitemap_listed.boolean' => __('Choose whether your shop appears in the platform store directory.'),
        ]);

        if ($validator->fails()) {
            /* THE REFUSAL NAMES THE FIELD, for the reason `SettingsRefusalNamesEveryFieldTest`
               records: a bare "Something is wrong" leaves a merchant on a multi-tab screen with no
               idea which control refused. */
            return redirect()->back()->with('error', implode(' ', $validator->getMessageBag()->all()));
        }

        $listed = $request->boolean('store_sitemap_listed');

        Setting::putForStore(
            StorefrontDirectoryListing::SETTING,
            $listed ? StorefrontDirectoryListing::LISTED : StorefrontDirectoryListing::NOT_LISTED,
            $store->id,
            $user->id
        );

        /*
         * AND THE READ PATH IS FLUSHED. `Setting` is `Cachable`, so without this the panel the
         * merchant is redirected back to can serve the pre-save row and show them their own change
         * not taking effect. The sitemap index reads `DB::table()` and is unaffected either way.
         */
        (new Setting)->flushCache();

        return redirect()->back()->with('success', $listed
            ? __('Your shop will be listed in the platform store directory.')
            : __('Your shop will not be listed in the platform store directory.'));
    }
}
