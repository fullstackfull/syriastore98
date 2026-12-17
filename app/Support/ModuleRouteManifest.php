<?php

namespace App\Support;

/**
 * P1-SEC-04 -- the classification of every WorkDo module route that carries NO authentication middleware.
 *
 * Measured with tests/Support/Security/bin/route-census.php (every module loaded through the production loader, 70 of them): a module declares
 * its routes in `Route::middleware(['web'])` groups, and shopper-facing endpoints and merchant screens share them. Each such route is exactly
 * one of:
 *
 *   ADMINISTRATIVE        a merchant/operator screen or writer. App\Http\Middleware\ModuleAdministrativeRouteGuard makes it require a signed-in
 *                         `web` user (and, for the ownership rules, the right tenant). Rules are documented there.
 *   ANONYMOUS_BY_DESIGN   meant to be reachable without a login: a storefront page or action bound to a public {storeSlug}, a payment-gateway
 *                         return/notify URL, a webhook that carries its own credential, an OAuth redirect, or a route another host guard owns
 *                         (named in the value). Being listed here is a CLASSIFICATION, not a clean bill: the entries marked `storefront` still
 *                         write rows for an anonymous shopper, bound to the slug's tenant.
 *
 * tests/Feature/Security/RouteCensusGateTest re-runs the census and FAILS when a module route with no authentication middleware is in neither
 * table -- so a module update that adds an unclassified route is a red build -- and when a listed key no longer exists (a stale entry would hide a
 * future route that reuses the key).
 *
 * Keys are `METHOD uri` exactly as the router reports them (HEAD is folded into GET).
 */
final class ModuleRouteManifest
{
    /** @var array<string,string> `METHOD uri` => rule */
    public const ADMINISTRATIVE = [
        'POST Imagebadge-store' => 'auth',
        'POST Wizzchat-form' => 'auth',
        'POST admin_email_template_lang/{id}' => 'owner:email-template',
        'GET admin_email_template_lang/{id}/{lang?}' => 'owner:email-template',
        /*
         * P1-SEC-87 -- THE APPOINTMENT ROWS, THE SAME SHAPE AS THE CONTACTS P1-SEC-84 CLOSED.
         *
         * Found by following P1-SEC-84's own "still unexamined" note rather than by a new census:
         * these sit in the SAME Marketing route group and looked like the same pattern.
         *
         * `AppointmentController` (vendored, not edited) acts on a row by bare id in four
         * handlers: `destroy()` checks only the 'Delete Appointment' PERMISSION, `note_store()`
         * only 'Edit Appointment' before writing `status` and `note`, `add_note()` reads the row,
         * and `getAppointmentDetails()` CHECKS NOTHING AT ALL -- `find($id)` and then renders the
         * calendar modal, which shows a customer's name, contact details and appointment time.
         * That last one is the worst of the four and the reason this is not merely tidy-up.
         *
         * The module itself knows these rows are tenant-scoped: `index()` and
         * `getCalenderAllData()` both read
         * `where('store_id', $id)->where('created_by', auth()->user()->creatorId())`. Nothing else
         * supplied the predicate -- `appointment_deatails` (the typo is the vendored migration's)
         * carries `store_id` and `created_by`, and `AppointmentDeatail` is absent from
         * `config/tenancy.php` `scoped_models`.
         *
         * `appointments/delete/{id}` is `Route::any`, hence six verbs. The four
         * `appointments/{appointment}` keys below take the bound parameter's name instead, and
         * three of them are DEAD: `show()`, `update()` and `edit()` do not exist on the controller,
         * so the resource routes pointing at them throw. They are listed anyway, for the reason
         * P1-SEC-84 listed `contacts/update`: a rule must not depend on a method staying absent.
         *
         * `get_appointment_data` (six verbs) IS DELIBERATELY NOT LISTED, and it is worth saying why
         * rather than leaving a gap that looks like an oversight. P1-SEC-87 first recorded it as a
         * body-keyed door needing its own guard. MEASURED AFTERWARDS, THAT WAS WRONG on both
         * counts:
         *
         *   - `$request->id` is used as a STORE id and not an appointment id, and in BOTH branches
         *     it is ANDed with a predicate derived from the authenticated principal:
         *     `where('store_id', $id)->where('created_by', auth()->user()->creatorId())`. A caller
         *     naming another tenant's store gets `store_id = theirs AND created_by = mine`, which
         *     is empty. The caller-supplied value never stands alone, which is the whole of the
         *     objection to such predicates.
         *   - `$objUser->current_business` is NOT a column on `users` -- `Schema::hasColumn()` is
         *     false and the only column matching is `current_store`. So it resolves to null, the
         *     handler takes its `else` branch, and that branch is `where('created_by', creatorId())`:
         *     scoping still holds through `created_by`. What is lost is the per-STORE narrowing, so
         *     a merchant with several stores sees their own appointments across all of them rather
         *     than only the current one. A correctness and interface defect, not a tenant leak, and
         *     not fixed here because changing a vendored handler's behaviour needs a first-party
         *     vehicle and an owner who wants that behaviour changed.
         *
         * ONE LEAD REMAINS, stated as a lead: `creatorId()` answers with the OPERATOR's id for a
         * principal the operator roots -- staff they created, or a merchant who changed their own
         * `type`. Such a caller would read the operator's own appointments here. That is the same
         * disposition `RolePolicy::tenantOwner()` records for operator-created staff and which
         * P1-SEC-83 fixed only where the ceiling ROSE, so it needs its own measurement rather than
         * a reflex.
         */
        'POST appointment-note-store/{id?}' => 'store-row:appointment_deatails:id',
        'GET appointment-note/{id?}' => 'store-row:appointment_deatails:id',
        'DELETE appointments/delete/{id}' => 'store-row:appointment_deatails:id',
        'GET appointments/delete/{id}' => 'store-row:appointment_deatails:id',
        'OPTIONS appointments/delete/{id}' => 'store-row:appointment_deatails:id',
        'PATCH appointments/delete/{id}' => 'store-row:appointment_deatails:id',
        'POST appointments/delete/{id}' => 'store-row:appointment_deatails:id',
        'PUT appointments/delete/{id}' => 'store-row:appointment_deatails:id',
        'DELETE appointments/{appointment}' => 'store-row:appointment_deatails:appointment',
        'GET appointments/{appointment}' => 'store-row:appointment_deatails:appointment',
        'PATCH appointments/{appointment}' => 'store-row:appointment_deatails:appointment',
        'PUT appointments/{appointment}' => 'store-row:appointment_deatails:appointment',
        'GET appointments/{appointment}/edit' => 'store-row:appointment_deatails:appointment',
        'GET get-appointment-detail/{id}' => 'store-row:appointment_deatails:id',
        'POST auction-order-assign' => 'auth',
        'POST auction-order-return' => 'auth',
        'POST auction-order-status-change/{id}' => 'auth',
        'GET auction-order-view/{id}' => 'auth',
        'POST auth/duo/verify' => 'auth',
        'GET authduologin' => 'auth',
        'DELETE badge-setting-form' => 'auth',
        'GET badge-setting-form' => 'auth',
        'OPTIONS badge-setting-form' => 'auth',
        'PATCH badge-setting-form' => 'auth',
        'POST badge-setting-form' => 'auth',
        'PUT badge-setting-form' => 'auth',
        'POST badge-store' => 'auth',
        'POST barcode-settings' => 'settings:store',
        'GET barcode-type' => 'auth',
        'POST bitbucket-settings' => 'settings:global',
        /*
         * `P1-SEC-76` -- THE ELEVEN LEADS THAT NO HOST GUARD'S ROUTE TABLE NAMED, EXECUTED 2026-12-16.
         *
         * `map-module-id-lookups.py` listed 75 authenticated module routes whose handler body looks a
         * row up by id and mentions no tenant marker. The header says in terms that a lead is not a
         * finding and that another host guard may already cover one, so each was checked against the
         * UNION of every host guard's own route table (this one, `STORE_SLUG_WRITERS`, and the nine
         * bespoke guards' `TARGETS` / `GUARDED_ROUTES` / `DERIVED` constants, read by reflection rather
         * than by grepping PHP). **64 of the 75 were already answered** -- `ModuleResourceOwnershipGuard`
         * alone carries the ten `bundleproduct` entries that `BundleProductMemberOwnershipGuard`'s own
         * docblock names as "the ROW question". Eleven were not.
         *
         * ONE OF THE ELEVEN IS REFUTED AND IS DELIBERATELY NOT HERE:
         * `POST super-admin/lynomia-integration/links/{link}/reauthenticate` reads
         * `lynomia_store_links` by a bare id on purpose -- its route group is
         * `PlatformOperatorOnly`, and approving or re-keying a workspace claim is an operator act
         * across every store by design. That is the exact case the mapper's header predicts ("it
         * will list a handler that looks up PLATFORM data on purpose"), and adding a tenancy rule
         * there would break the surface rather than protect it.
         *
         * THE OTHER TEN ARE REAL, AND THE ROUTE ROWS BELOW ARE 25 RATHER THAN 10, which is the
         * census-spelling lesson again: the mapper flags a route only when the HANDLER BODY matches,
         * so on a `Route::resource` it reported `destroy` and stayed silent about `update` on the
         * same uri. Two of those `update` handlers are live writers --
         * `RecentlyViewedProductsController@update` sets `product_id` from the request AND
         * `store_id = getCurrentStore()`, so it MOVES another store's row into the caller's own, and
         * `SideMenuController@update` writes a foreign menu row with its permission check commented
         * out. The rest (`show`, and BackupRestore's and ReviewReminder's `update`) are stubs today;
         * they are listed anyway because the question the rule asks -- is this row yours -- is right
         * whatever the body does, and an unlisted verb is what a later census reports again.
         */
        'DELETE backuprestore/{backuprestore}' => 'store-row:backup_restore_logs:backuprestore',
        'GET backuprestore/{backuprestore}' => 'store-row:backup_restore_logs:backuprestore',
        'PATCH backuprestore/{backuprestore}' => 'store-row:backup_restore_logs:backuprestore',
        'PUT backuprestore/{backuprestore}' => 'store-row:backup_restore_logs:backuprestore',
        'POST boost-sales-setting' => 'settings:store',
        'DELETE delete-status/{id}' => 'tenant-row:helpdesk_statuses:id',
        'GET edit-status/{id}' => 'tenant-row:helpdesk_statuses:id',
        'DELETE helpdesk/delete-category/{id}' => 'tenant-row:helpdesk_categories:id',
        'GET helpdesk/edit-category/{id}' => 'tenant-row:helpdesk_categories:id',
        'GET iframe/{id}' => 'store-row:side_menus_option:id',
        'DELETE order-review-reminder/{order_review_reminder}' => 'store-row:order_reviews:order_review_reminder',
        'GET order-review-reminder/{order_review_reminder}' => 'store-row:order_reviews:order_review_reminder',
        'PATCH order-review-reminder/{order_review_reminder}' => 'store-row:order_reviews:order_review_reminder',
        'PUT order-review-reminder/{order_review_reminder}' => 'store-row:order_reviews:order_review_reminder',
        'DELETE recently-view/{recently_view}' => 'store-row:recently_viewed_products:recently_view',
        'GET recently-view/{recently_view}' => 'store-row:recently_viewed_products:recently_view',
        'PATCH recently-view/{recently_view}' => 'store-row:recently_viewed_products:recently_view',
        'PUT recently-view/{recently_view}' => 'store-row:recently_viewed_products:recently_view',
        'DELETE reviewreminder/{reviewreminder}' => 'store-row:order_reviews:reviewreminder',
        'GET reviewreminder/{reviewreminder}' => 'store-row:order_reviews:reviewreminder',
        'PATCH reviewreminder/{reviewreminder}' => 'store-row:order_reviews:reviewreminder',
        'PUT reviewreminder/{reviewreminder}' => 'store-row:order_reviews:reviewreminder',
        'DELETE sidemenu/{sidemenu}' => 'store-row:side_menus_option:sidemenu',
        'GET sidemenu/{sidemenu}' => 'store-row:side_menus_option:sidemenu',
        'PATCH sidemenu/{sidemenu}' => 'store-row:side_menus_option:sidemenu',
        'PUT sidemenu/{sidemenu}' => 'store-row:side_menus_option:sidemenu',
        'GET boostsales' => 'auth',
        'POST boostsales' => 'auth',
        'GET boostsales/create' => 'auth',
        'DELETE boostsales/{boostsale}' => 'auth',
        'GET boostsales/{boostsale}' => 'auth',
        'PATCH boostsales/{boostsale}' => 'auth',
        'PUT boostsales/{boostsale}' => 'auth',
        'GET boostsales/{boostsale}/edit' => 'auth',
        'GET campaigns/applycouponpromote' => 'auth',
        'GET campaigns/campaigns' => 'auth',
        'POST campaigns/campaigns' => 'auth',
        'DELETE campaigns/campaigns-DPO/create' => 'auth',
        'OPTIONS campaigns/campaigns-DPO/create' => 'auth',
        'PATCH campaigns/campaigns-DPO/create' => 'auth',
        'POST campaigns/campaigns-DPO/create' => 'auth',
        'PUT campaigns/campaigns-DPO/create' => 'auth',
        'GET campaigns/campaigns-analytics/{id}' => 'owner:campaign-route',
        'DELETE campaigns/campaigns-braintree-payment' => 'auth',
        'OPTIONS campaigns/campaigns-braintree-payment' => 'auth',
        'PATCH campaigns/campaigns-braintree-payment' => 'auth',
        'POST campaigns/campaigns-braintree-payment' => 'auth',
        'PUT campaigns/campaigns-braintree-payment' => 'auth',
        /*
         * P1-SEC-86 -- `auth` IS THE RIGHT CLASSIFICATION HERE, AND IT IS NOT THE WHOLE STORY.
         *
         * `campaignsCost()` deletes `cost_setting` rows by `whereIn('id', $deletedIds)` and updates
         * them by `find($costSetting['id'])`, both from BODY input and neither with an ownership
         * predicate. The update is a TRANSFER rather than an edit: `created_by` is assigned from
         * the caller BEFORE `update()`, so naming another principal's row hands it over.
         *
         * The ownership check is `App\Http\Middleware\CampaignsCostOwnershipGuard`, appended to
         * the `web` group, which keys off its own `TARGETS` rather than a rule here. A `guarded:`
         * rule would be WRONG IN THIS TABLE: `administrativeRule()` reads only `ADMINISTRATIVE`,
         * and `ModuleAdministrativeRouteGuard`'s `match` has no `guarded:` arm, so such a rule
         * falls to `default => false` and denies every non-operator -- measured, when a first
         * version of this change did exactly that and broke a merchant's own create and delete.
         * `guarded:` belongs in `ANONYMOUS_BY_DESIGN` below, where it records that a named guard
         * protects a route carrying no authentication.
         *
         * AND THIS ROUTE CARRIES NO `Authenticate` MIDDLEWARE EITHER -- measured, the census
         * reports `authenticated: false`, because the Campaigns group is `['web']` plus
         * `PlanModuleCheck:Campaigns` and nothing else. The rule below is what authenticates it:
         * `ModuleAdministrativeRouteGuard` refuses a null `auth('web')` user for an `auth` rule,
         * and it runs at stack position 21, BEFORE `CampaignsCostOwnershipGuard` at 23. So the
         * ownership guard's own anonymous limb is unreachable today and is defence in depth; a
         * mutation removing it survives for that reason, which its test records rather than
         * hides.
         *
         * NOT `store-row:`, which reads a ROUTE parameter and compares `store_id`: these ids are in
         * the body and `cost_setting` has no `store_id`. NOT `operator` either, which the sibling
         * `campaigns-system-setup` carries and which was the first thing that came to mind: these
         * are per-principal pricing tiers keyed on `created_by` alone, so an operator-only rule
         * would take every merchant's own tiers away from them.
         */
        'DELETE campaigns/campaigns-cost' => 'auth',
        'GET campaigns/campaigns-cost' => 'auth',
        'OPTIONS campaigns/campaigns-cost' => 'auth',
        'PATCH campaigns/campaigns-cost' => 'auth',
        'POST campaigns/campaigns-cost' => 'auth',
        'PUT campaigns/campaigns-cost' => 'auth',
        'POST campaigns/campaigns-costing' => 'auth',
        'POST campaigns/campaigns-enable' => 'owner:campaign',
        'DELETE campaigns/campaigns-pay-with/DPO' => 'auth',
        'OPTIONS campaigns/campaigns-pay-with/DPO' => 'auth',
        'PATCH campaigns/campaigns-pay-with/DPO' => 'auth',
        'POST campaigns/campaigns-pay-with/DPO' => 'auth',
        'PUT campaigns/campaigns-pay-with/DPO' => 'auth',
        'DELETE campaigns/campaigns-pay-with/Powertranz' => 'auth',
        'OPTIONS campaigns/campaigns-pay-with/Powertranz' => 'auth',
        'PATCH campaigns/campaigns-pay-with/Powertranz' => 'auth',
        'POST campaigns/campaigns-pay-with/Powertranz' => 'auth',
        'PUT campaigns/campaigns-pay-with/Powertranz' => 'auth',
        'DELETE campaigns/campaigns-payu-payment/{pay}' => 'auth',
        'OPTIONS campaigns/campaigns-payu-payment/{pay}' => 'auth',
        'PATCH campaigns/campaigns-payu-payment/{pay}' => 'auth',
        'POST campaigns/campaigns-payu-payment/{pay}' => 'auth',
        'PUT campaigns/campaigns-payu-payment/{pay}' => 'auth',
        'POST campaigns/campaigns-product' => 'tenant-store:store_id',
        'GET campaigns/campaigns-settings' => 'auth',
        'GET campaigns/campaigns-status/{id}/{response}' => 'operator',
        'GET campaigns/campaigns-system-setup' => 'operator',
        'POST campaigns/campaigns-system-setup' => 'operator',
        'GET campaigns/campaigns-system-setup/create' => 'operator',
        'DELETE campaigns/campaigns-system-setup/{campaigns_system_setup}' => 'operator',
        'GET campaigns/campaigns-system-setup/{campaigns_system_setup}' => 'operator',
        'PATCH campaigns/campaigns-system-setup/{campaigns_system_setup}' => 'operator',
        'PUT campaigns/campaigns-system-setup/{campaigns_system_setup}' => 'operator',
        'GET campaigns/campaigns-system-setup/{campaigns_system_setup}/edit' => 'operator',
        'GET campaigns/campaigns-view/{id}' => 'operator',
        'GET campaigns/campaigns/create' => 'auth',
        'DELETE campaigns/campaigns/{campaign}' => 'auth',
        'GET campaigns/campaigns/{campaign}' => 'auth',
        'PATCH campaigns/campaigns/{campaign}' => 'auth',
        'PUT campaigns/campaigns/{campaign}' => 'auth',
        'GET campaigns/campaigns/{campaign}/edit' => 'auth',
        /*
         * P1-SEC-97 -- THE MARKETING COOKIE-CONSENT LOG, KEYED ON A SLUG THE CALLER CHOOSES.
         *
         * Found by an independent review of P1-SEC-95, on a handler the `P05-09` authenticated-route
         * inventory had dispositioned as "keyed on the posted {slug}'s own store, which is the
         * storefront shape". THERE IS NO SLUG IN THE ROUTE. `GET card_cookie_consent` is declared
         * inside Marketing's `['auth', 'web', 'PlanModuleCheck:Marketing']` group -- so the only
         * principals who can reach it at all are signed-in merchant-side users entitled to
         * Marketing -- and `Workdo\Marketing\app\Http\Controllers\StoreController::cardCookieConsent()` resolves
         *
         *     Store::where('slug', '=', $request->slug)->first()
         *
         * then appends a consent line to `base_path() . '/uploads/sample/' . $data->slug . '.csv'`.
         * The host `Store` model is absent from `config/tenancy.php` `scoped_models`, so that is the
         * whole of the predicate: none. An entitled merchant could append attacker-shaped consent
         * rows (their IP, the date, a filtered cookie level, and the device, browser and language
         * their own User-Agent and Accept-Language headers spell) to ANY other store's GDPR consent
         * file, gated only on THAT store's `is_gdpr_enabled` and `cookie_logging`.
         *
         * `tenant-store-slug:slug` IS A NEW RULE TYPE AND IT HAD TO BE, which is why this sat open:
         * every other rule in this file keys on a route parameter or a body id, and this handler
         * keys on a SLUG in the request. The rule asks the question in the two parts the handler
         * splits it into -- the slug's SHAPE (a single path segment, refused for everybody including
         * the operator, because it is interpolated into a path) and then its OWNER (every `stores`
         * row the slug matches belongs to the caller's own merchant tenant). See
         * ModuleAdministrativeRouteGuard::slugsAreSinglePathSegments() and tenantOwnsStoreBySlug().
         *
         * WHAT THIS DELIBERATELY DOES NOT DECIDE. The route's `auth` + plan check mean the module's
         * own cookie banner cannot log an ANONYMOUS card visitor's consent at all, which is the
         * audience a GDPR consent log exists for -- so the feature is already inert for everybody
         * but an entitled merchant. Whether that route should be anonymous instead is a product and
         * compliance decision about a vendored route, and it is handed to the owner rather than
         * taken here; this rule only stops one tenant writing into another's file. The remaining
         * consequence is stated rather than hidden: a signed-in entitled merchant who accepts
         * cookies on ANOTHER merchant's business card no longer has that consent logged.
         *
         * The handler is still a `residual` in `VendoredMarketingRouteInventory` on a DIFFERENT
         * axis -- it `unserialize()`s a plaintext `http://ip-api.com` response (P1-SEC-77 d), which
         * is the owner's and is not an ownership question.
         *
         * EXECUTED, red before this entry: tests/Feature/Security/MarketingConsentLogOwnershipTest.
         */
        'GET card_cookie_consent' => 'tenant-store-slug:slug',
        'POST club-point-setting' => 'settings:store',
        /*
         * P1-SEC-84 -- THE MARKETING CONTACT ROWS, WHICH WERE REACHABLE BY ID FOR ANY TENANT.
         *
         * `ContactController` (vendored, not edited) acts on a row by bare id in four handlers and
         * applies a tenant predicate in none of them: `destroy()` checks only the
         * 'Delete Marketing Contact' PERMISSION, `edit()` checks NOTHING AT ALL and renders the
         * row, `note_store()` checks only 'Edit Marketing Contact' and writes `status` and `note`,
         * and `update()` overwrites the four text fields.
         *
         * Nothing else supplied the predicate. `MarketingContact` is ABSENT from
         * `config/tenancy.php` `scoped_models` and declares only `HasFactory, Cachable` -- no
         * `BelongsToStore`, no `StoreScope` -- so `find($id)` reaches every tenant's rows. And the
         * only Marketing-contact keys in this file were the six STOREFRONT verbs of
         * `marketing/contacts/store/{slug}`, the public submit form, so `administrativeRule()`
         * returned null here and the guard passed through before it read the user.
         *
         * `store-row:marketing_contacts:id` IS THE MODULE'S OWN QUESTION, not a convenient one:
         * it compares the row's `store_id` to the caller's `current_store`, which is exactly what
         * `MarketingContact::cardContactData()` does (`where('store_id', getCurrentStore())`). The
         * writer sets `store_id` (`ContactController::store()`, from a Store matched by slug AND
         * id), so existing rows carry one and this does not fail-close legitimate access.
         *
         * The `{id?}` routes deny when the id is absent, which costs nothing real: with a null id
         * `add_note()` resolves no row and `note_store()` would throw on it.
         *
         * `POST contacts/update/{id}` IS CURRENTLY INERT and is listed anyway. Its signature is
         * `update(Request, Contacts $Contacts, $id)` where `Contacts` is `Melipayamak\Contacts`,
         * whose constructor takes two required untyped arguments, so the container cannot build it
         * and the route throws for EVERY caller including the row's owner -- measured, after a
         * positive control refused to pass. The rule must not depend on a vendor constructor
         * signature: if that stray import is ever removed, the door goes live with no warning.
         *
         * NOT given a rule, deliberately: `GET contacts/store/show{id}` routes to `index()`, which
         * ignores the id entirely and renders the list, so it is not a row door.
         *
         * STILL UNEXAMINED, so not mistaken for covered: the `contacts/{contact}` resource family
         * and `appointments/delete/{id}` / `appointment-note-store/{id?}` in this same route group
         * are the same SHAPE and have had no measurement of their own.
         */
        'POST contact-note-store/{id?}' => 'store-row:marketing_contacts:id',
        'GET contact-note/{id?}' => 'store-row:marketing_contacts:id',
        'DELETE contacts/delete/{id}' => 'store-row:marketing_contacts:id',
        'GET contacts/delete/{id}' => 'store-row:marketing_contacts:id',
        'OPTIONS contacts/delete/{id}' => 'store-row:marketing_contacts:id',
        'PATCH contacts/delete/{id}' => 'store-row:marketing_contacts:id',
        'POST contacts/delete/{id}' => 'store-row:marketing_contacts:id',
        'PUT contacts/delete/{id}' => 'store-row:marketing_contacts:id',
        'GET contacts/edit/{id}' => 'store-row:marketing_contacts:id',
        'POST contacts/update/{id}' => 'store-row:marketing_contacts:id',
        'POST count-down-setting' => 'settings:store',
        /*
         * P1-SEC-89 (a) -- A CUSTOMER'S LOYALTY HISTORY, KEYED ON THE CUSTOMER'S ID.
         *
         * `RewardClubPointController::clubPointHistory($customerId)` runs
         * `RewardClubPoint::with('orderData')->where('customer_id', $customerId)->get()` with no
         * permission check and no store predicate, and `RewardClubPoint` is NOT one of the eleven
         * `config/tenancy.php` `scoped_models` and declares only `HasFactory, Cachable`. So the
         * points, used_points, reward_price, order_id and product_id of SOMEBODY ELSE'S shopper
         * were rendered.
         *
         * EASY TO MISS, AND WORTH SAYING WHY: `App\Models\Customer` IS scoped, so the
         * `Customer::find($customerId)` beside that query returns null for another tenant's
         * customer and the page renders with no customer at all -- it looks broken rather than
         * leaky, while the figures beside it are real and foreign.
         *
         * THE RULE NAMES `customers`, NOT `reward_club_points`, and that is the whole point of
         * classifying this door separately from the module's `show()` below: the parameter is a
         * CUSTOMER id, so the row whose ownership decides the request is the customer's.
         * `store-row:reward_club_points:customerId` would compare a customer id against
         * reward-row ids and so admit or refuse the wrong rows -- a rule that is wrong in a way
         * that still looks like a control.
         */
        'GET customer-club-point-history/{customerId}' => 'store-row:customers:customerId',
        'POST coupencode/Status/store' => 'auth',
        'POST couponemail-settings' => 'settings:global',
        'GET couponlist' => 'auth',
        'POST couponlist' => 'auth',
        'GET couponlist/create' => 'auth',
        'DELETE couponlist/{couponlist}' => 'auth',
        'GET couponlist/{couponlist}' => 'auth',
        'PATCH couponlist/{couponlist}' => 'auth',
        'PUT couponlist/{couponlist}' => 'auth',
        'GET couponlist/{couponlist}/edit' => 'auth',
        'GET customer-email/email_template_lang/{id}/{lang?}' => 'owner:email-template',
        'PUT customer-email/update/email_template/{id}' => 'owner:email-template',
        // P1-SEC-68: the seven AUTHENTICATED Helpdesk ticket routes -- edit-ticket, update-ticket and ticket-reply by the encrypted ticket NUMBER;
        // delete-ticket, ticket-conversion-store and ticket-note-store by the ROW id; get-user-data (name + e-mail of any user id) for the operator alone,
        // because the only form that calls it renders its company select for the operator. The table is sorted by uri, so they are not together.
        'DELETE delete-ticket/{ticketId}' => 'owner:helpdesk-ticket-row',
        'DELETE digital-products/{id}/delete' => 'auth',
        'GET duo2fa' => 'auth',
        'POST duo2fa' => 'auth',
        'POST duo2fa-setting' => 'owner:duo-setting',
        'GET duo2fa/create' => 'auth',
        'DELETE duo2fa/{duo2fa}' => 'auth',
        'GET duo2fa/{duo2fa}' => 'auth',
        'PATCH duo2fa/{duo2fa}' => 'auth',
        'PUT duo2fa/{duo2fa}' => 'auth',
        'GET duo2fa/{duo2fa}/edit' => 'auth',
        'GET edit-ticket/{ticketId}' => 'owner:helpdesk-ticket-link',
        'GET enquiry-email/email_template_lang/{id}/{lang?}' => 'owner:email-template',
        'PUT enquiry-email/update/email_template/{id}' => 'owner:email-template',
        'POST facebooklogin-setting' => 'settings:global',
        'POST free-shipping-popup-setting' => 'settings:store',
        'GET freeshippingpopup' => 'auth',
        'POST freeshippingpopup' => 'auth',
        'GET freeshippingpopup/create' => 'auth',
        'DELETE freeshippingpopup/{freeshippingpopup}' => 'auth',
        'GET freeshippingpopup/{freeshippingpopup}' => 'auth',
        'PATCH freeshippingpopup/{freeshippingpopup}' => 'auth',
        'PUT freeshippingpopup/{freeshippingpopup}' => 'auth',
        'GET freeshippingpopup/{freeshippingpopup}/edit' => 'auth',
        'POST frequently-product-setting' => 'settings:store',
        'DELETE frequently-product-setting-form' => 'auth',
        'GET frequently-product-setting-form' => 'auth',
        'OPTIONS frequently-product-setting-form' => 'auth',
        'PATCH frequently-product-setting-form' => 'auth',
        'POST frequently-product-setting-form' => 'auth',
        'PUT frequently-product-setting-form' => 'auth',
        'GET frequentlyproduct' => 'auth',
        'POST frequentlyproduct' => 'auth',
        'GET frequentlyproduct/create' => 'auth',
        'DELETE frequentlyproduct/{frequentlyproduct}' => 'auth',
        'GET frequentlyproduct/{frequentlyproduct}' => 'auth',
        'PATCH frequentlyproduct/{frequentlyproduct}' => 'auth',
        'PUT frequentlyproduct/{frequentlyproduct}' => 'auth',
        'GET frequentlyproduct/{frequentlyproduct}/edit' => 'auth',
        'POST get-user-data' => 'operator',
        'POST github-settings' => 'settings:global',
        'POST googlelogin-setting' => 'settings:global',
        'GET helpdesk-ticket-show/{ticketId}' => 'owner:helpdesk-ticket-link',
        'POST helpdesk-ticket/{ticketId}' => 'owner:helpdesk-ticket',
        'POST hubspot/setting/store' => 'settings:global',
        /*
         * P1-SEC-85 -- THE PLATFORM'S OWN HOME PAGE, WHICH ANY MERCHANT COULD REWRITE.
         *
         * `LandingPage\...\HomeController` states its own audience in `index()`:
         * `if (\Auth::user()->type == 'super admin') { ...the screen... } else { 'Permission
         * Denied.' }`. A grep for EVERY authorization reference in that file -- `isAbleTo`,
         * `'super admin'`, `authorize`, `Gate::`, `__construct` -- returns exactly ONE line, that
         * one, inside `index()`. So `store()`, `update()`, `destroy()`, `create()`, `edit()` and
         * `show()` had none: the READ was gated and the WRITES were not.
         *
         * NOT a tenancy defect, and that distinction is why the rule is `operator` and not
         * `store-row:`: `landing_page_settings` is `id`, `name` (unique), `value`, `timestamps` --
         * no `store_id`, no `created_by` -- so it is a single GLOBAL key-value table by design and
         * no tenant predicate is missing. The rows are the content of the platform's PUBLIC home
         * page, which is the operator's to set.
         *
         * `store()` writes a HARD-CODED list of ten key names, so this is not an arbitrary-name
         * settings writer either and `settings:global` would be the wrong rule as well as the
         * wrong table.
         *
         * All eight verbs of `Route::resource('homesection', ...)` are listed, `GET homesection`
         * included: the operator passes the guard and then the handler's own check, and a
         * non-operator is now refused by the guard instead of by the handler -- the same outcome,
         * earlier, and it stops the read and the write disagreeing again.
         *
         * The group is `['auth','web','xss','setlocate','verified']` with NO `PlanModuleCheck`, and
         * `verified` is a pass-through unless the operator turns e-mail verification on, so `auth`
         * was the only thing these routes asked for. The guard itself WAS already on the request
         * (measured in the census middleware stack); it simply had no rule.
         *
         * LandingPage loads UNCONDITIONALLY -- `PackageServiceProvider::register()` carries
         * `$staticAddons = ['LandingPage', 'LynomiaChat']` and the dynamic loader force-appends it
         * again -- so these routes exist on every install, not only where an add_on_managers row
         * does.
         *
         * STILL OPEN and recorded rather than implied: the same handler's two upload doors
         * (`LandingPageSetting::upload_file()` / `::keyWiseUpload_file()`), which
         * `PlatformUploadPolicy` explicitly disclaims, are a separate item.
         */
        'GET homesection' => 'operator',
        'POST homesection' => 'operator',
        'GET homesection/create' => 'operator',
        'DELETE homesection/{homesection}' => 'operator',
        'GET homesection/{homesection}' => 'operator',
        'PATCH homesection/{homesection}' => 'operator',
        'PUT homesection/{homesection}' => 'operator',
        'GET homesection/{homesection}/edit' => 'operator',

        /*
         * P1-SEC-90 -- EIGHT MODULE RESOURCES WHOSE ROW ROUTES CARRIED NO TENANT CHECK AT ALL.
         *
         * Taken from the P1-SEC-76 lead list and executed rather than inferred: eight controller
         * groups, one analyst each, then an independent refuter per claimed defect told to default
         * to REFUTED unless it could confirm from the source. Fourteen survived at high confidence
         * and NONE was refuted -- but three verdicts came back "needs nothing", which is what makes
         * the fourteen worth acting on rather than a panel that agreed with itself.
         *
         * WHAT NEEDED NOTHING, so that no second control is bolted beside a working one:
         *   - `DELETE auctionorder/{auctionorder}` and `DELETE auctionsetting/{auctionsetting}` are
         *     already covered by `ModuleResourceOwnershipGuard`, which names both with their table,
         *     parameter and permission and is registered on the `web` group (bootstrap/app.php:181).
         *     Verified by reading that file, not by accepting the verdict.
         *   - `POST super-admin/lynomia-integration/links/{link}/reauthenticate` -- first-party, and
         *     its own controller already resolves the row through an owner-scoped predicate.
         *
         * THE TWO `operator` RULES ARE FORCED BY THE SCHEMA, not chosen. `join_us` declares
         * `id`, `email`, `timestamps` and NOTHING else, and `notifications` declares `created_by`
         * with no `store_id` -- so `store-row:` is not merely wrong for them, it is impossible:
         * `ComparesRowOwnership::readRowStore()` has no column to read. These rows belong to the
         * platform, so no merchant is denied anything they had a claim to. Every other table here
         * was checked the same way and does carry `store_id`.
         *
         * THE SIBLING VERBS ARE LISTED EVEN WHERE THE HANDLER IS INERT, for the reason this file
         * already records for `contacts/update` and the appointment resources: a rule must not
         * depend on a method staying empty or absent. `donationhistory`'s `update()` is `//`, and
         * its `show()`/`edit()` return views that do not exist and throw today.
         *
         * `product-enquiry` AND `productenquiry` ARE TWO LIVE RESOURCES ON ONE CONTROLLER, and
         * their route PARAMETERS ARE SPELLED DIFFERENTLY -- `{product_enquiry}` against
         * `{productenquiry}` -- because only the hyphenated resource name gives
         * `ResourceRegistrar::getResourceWildcard()` something to convert. A rule string copied
         * from one to the other would name a parameter the route does not have, `ownsStoreRow()`
         * would read a null id, and the door would fail closed FOR THE RIGHTFUL OWNER while the
         * manifest looked complete. Measured from the route census, both spellings.
         *
         * THREE OF THESE KEYS WERE IN NO LEAD, and were found by reading the route census against
         * the module route files rather than the lead list -- so the honest scope of this change is
         * wider than the batch that prompted it:
         *   - `GET submenus/{id}` is `SubMenuController::create($id)`, whose `SideMenuOption::find()`
         *     is unscoped and whose view prints that row's `name` into a hidden input. Its sibling
         *     write verbs were already classified here; the READ was not.
         *   - `GET submenus-edit/{id}/{parentid}` reads TWO rows unscoped, but only `{id}`
         *     ($menu_builder) reaches the view, which renders its link, icon, menu_type,
         *     window_type and is_enable. `$parent_data` is passed to the view and never used --
         *     grepped, not assumed -- so one parameter is enough and `store-row:` need not learn to
         *     name two.
         *   - `POST notification-template/{pid}` writes a `notification_template_langs` row for the
         *     template named in the URL. `operator`, for the same schema reason as its GET
         *     siblings: `NotificationController::index()` is `Notification::get()` with no
         *     predicate at all, and `notifications` has no `store_id`, so these templates are the
         *     platform's.
         * `POST join_us/store` was also never named, and needed nothing: it is already classified
         * `storefront` in the ANONYMOUS_BY_DESIGN table below, which is correct -- it is the public
         * newsletter form.
         *
         * AND THAT SENTENCE, AS FIRST WRITTEN, WAS THE WHOLE OF WHAT THIS FILE SAID ABOUT POSTING
         * TO join_us -- WHICH CONFLATED TWO DIFFERENT ROUTES AND LEFT THE DANGEROUS ONE OPEN.
         * `POST join_us/store` (three segments, `joinUsUserStore()`, the public form) is NOT
         * `POST join_us` (two segments, the RESOURCE's `store()`), and only the first was looked
         * at. `Route::resource('join_us', ...)` registers the second inside
         * `['auth','web','xss','setlocate','verified']` with no `PlanModuleCheck`, and LandingPage
         * is in `PackageServiceProvider::$staticAddons`, so it loads on every install. Its
         * `store()` carries NO authorization of any kind while the sibling `index()` on the same
         * controller checks `type == 'super admin'` -- the read gated and the write not, the shape
         * P1-SEC-85 already recorded once. It writes `joinus_status`, `joinus_heading` and
         * `joinus_description` through `LandingPageSetting::updateOrCreate(['name' => ...])`, and
         * `landing_page_settings` is `id`, `name` (unique), `value`, `timestamps` -- so the rows
         * are the PLATFORM'S and `operator` is compelled by the schema here too, not chosen.
         *
         * Found by the independent review this change should have had BEFORE it was committed, not
         * after. Classified above; `ModuleRowOwnershipBatchTwoTest` drives it.
         *
         * A LIMIT OF THIS VOCABULARY, SO THAT A READER DOES NOT ASSUME MORE COVERAGE THAN EXISTS.
         * `store-row:` reads the ROUTE only -- deliberately, and its own docblock above says why --
         * and `tenant-store:` judges a store id in the body, not a row id. So neither form can
         * express "the row named by THIS BODY KEY must belong to my store". Three authenticated
         * module write paths in this batch's modules need exactly that form and are therefore NOT
         * closed by any key here, including resources whose URL-addressed verbs ARE classified
         * above. They are read, counted and tracked off-repository per the project's rule that an
         * unpatched finding is not described in a public repository; closing them needs a new rule
         * form or a first-party guard, which is its own change with its own review.
         *
         * `preordersetting/get-product-variants/{id}` TAKES A PRODUCT ID, NOT A SETTING ID. The URI
         * reads like the latter and the handler is `Product::find($id)`, so the rule names
         * `products`. CLAUDE.md records `Product` as scoped for nobody -- not a merchant, not the
         * operator -- which is why this one returns another tenant's variant rows as JSON.
         */
        'DELETE donationhistory/{donationhistory}' => 'store-row:customer_donations:donationhistory',
        'GET donationhistory/{donationhistory}' => 'store-row:customer_donations:donationhistory',
        'PATCH donationhistory/{donationhistory}' => 'store-row:customer_donations:donationhistory',
        'PUT donationhistory/{donationhistory}' => 'store-row:customer_donations:donationhistory',
        'GET donationhistory/{donationhistory}/edit' => 'store-row:customer_donations:donationhistory',

        'DELETE donation/{donation}' => 'store-row:donations:donation',
        'GET donation/{donation}' => 'store-row:donations:donation',
        'PATCH donation/{donation}' => 'store-row:donations:donation',
        'PUT donation/{donation}' => 'store-row:donations:donation',
        'GET donation/{donation}/edit' => 'store-row:donations:donation',

        'DELETE join_us/{join_u}' => 'operator',
        'GET join_us/{join_u}' => 'operator',
        'PATCH join_us/{join_u}' => 'operator',
        'PUT join_us/{join_u}' => 'operator',
        'GET join_us/{join_u}/edit' => 'operator',
        'POST join_us' => 'operator',

        'DELETE product-enquiry/{product_enquiry}' => 'store-row:product_enquiries:product_enquiry',
        'GET product-enquiry/{product_enquiry}' => 'store-row:product_enquiries:product_enquiry',
        'PATCH product-enquiry/{product_enquiry}' => 'store-row:product_enquiries:product_enquiry',
        'PUT product-enquiry/{product_enquiry}' => 'store-row:product_enquiries:product_enquiry',
        'GET product-enquiry/{product_enquiry}/edit' => 'store-row:product_enquiries:product_enquiry',

        'DELETE productenquiry/{productenquiry}' => 'store-row:product_enquiries:productenquiry',
        'GET productenquiry/{productenquiry}' => 'store-row:product_enquiries:productenquiry',
        'PATCH productenquiry/{productenquiry}' => 'store-row:product_enquiries:productenquiry',
        'PUT productenquiry/{productenquiry}' => 'store-row:product_enquiries:productenquiry',
        'GET productenquiry/{productenquiry}/edit' => 'store-row:product_enquiries:productenquiry',

        'DELETE countdowntimer/{countdowntimer}' => 'store-row:count_down_timers:countdowntimer',
        'GET countdowntimer/{countdowntimer}' => 'store-row:count_down_timers:countdowntimer',
        'PATCH countdowntimer/{countdowntimer}' => 'store-row:count_down_timers:countdowntimer',
        'PUT countdowntimer/{countdowntimer}' => 'store-row:count_down_timers:countdowntimer',
        'GET countdowntimer/{countdowntimer}/edit' => 'store-row:count_down_timers:countdowntimer',

        'DELETE additionalfieldincheckout/{additionalfieldincheckout}' => 'store-row:additional_fields:additionalfieldincheckout',
        'GET additionalfieldincheckout/{additionalfieldincheckout}' => 'store-row:additional_fields:additionalfieldincheckout',
        'PATCH additionalfieldincheckout/{additionalfieldincheckout}' => 'store-row:additional_fields:additionalfieldincheckout',
        'PUT additionalfieldincheckout/{additionalfieldincheckout}' => 'store-row:additional_fields:additionalfieldincheckout',
        'GET additionalfieldincheckout/{additionalfieldincheckout}/edit' => 'store-row:additional_fields:additionalfieldincheckout',

        'DELETE spintowin-label/{spintowin_label}' => 'store-row:spin_to_win_labels:spintowin_label',
        'GET spintowin-label/{spintowin_label}' => 'store-row:spin_to_win_labels:spintowin_label',
        'PATCH spintowin-label/{spintowin_label}' => 'store-row:spin_to_win_labels:spintowin_label',
        'PUT spintowin-label/{spintowin_label}' => 'store-row:spin_to_win_labels:spintowin_label',
        'GET spintowin-label/{spintowin_label}/edit' => 'store-row:spin_to_win_labels:spintowin_label',

        'DELETE additionalcustomfields/destroy/{id}' => 'store-row:additional_custom_fields:id',
        'GET additionalcustomfields/edit/{id}' => 'store-row:additional_custom_fields:id',
        'PUT additionalcustomfields/update/{id}' => 'store-row:additional_custom_fields:id',

        'DELETE submenus/{submenu}' => 'store-row:side_menus_option:submenu',
        'PATCH submenus/{submenu}' => 'store-row:side_menus_option:submenu',
        'PUT submenus/{submenu}' => 'store-row:side_menus_option:submenu',
        'GET submenus/{id}' => 'store-row:side_menus_option:id',
        'GET submenus-edit/{id}/{parentid}' => 'store-row:side_menus_option:id',

        'GET preordersetting/get-product-variants/{id}' => 'store-row:products:id',

        /*
         * P1-SEC-90 ROUND 2 -- THE RESOURCE'S OWN ROW VERBS, ON THE VERY CONTROLLER ROUND 1
         * GUARDED ONE ROUTE OF. Each carries a real `isAbleTo` permission and no store predicate:
         * `edit()` and `destroy()` resolve `PreOrderSetting::find($id)`, and `update()` also
         * assigns `store_id = getCurrentStore()` before saving -- the shape P1-SEC-86 recorded
         * once for `created_by`. `pre_order_settings` carries `store_id`, so `store-row:` closes
         * it. Found by the independent review, which round 1 should have had before it landed.
         */
        'DELETE preordersetting/{preordersetting}' => 'store-row:pre_order_settings:preordersetting',
        'GET preordersetting/{preordersetting}' => 'store-row:pre_order_settings:preordersetting',
        'PATCH preordersetting/{preordersetting}' => 'store-row:pre_order_settings:preordersetting',
        'PUT preordersetting/{preordersetting}' => 'store-row:pre_order_settings:preordersetting',
        'GET preordersetting/{preordersetting}/edit' => 'store-row:pre_order_settings:preordersetting',

        'GET notification-template/{id}/{lang?}' => 'operator',
        'GET notification-template/{notification_template}' => 'operator',
        'POST notification-template/{pid}' => 'operator',
        'GET invoices/preview/{template}/{color}' => 'auth',
        'POST linkedin-setting' => 'settings:global',
        'POST lottery-order-return' => 'auth',
        'POST lottery-order-status-change/{id}' => 'auth',
        // P1-SEC-64b: the SEVENTH template door. LotteryPrizes' handlers read and rewrite EmailTemplate::where('id', $id) with no ownership check, behind only
        // `auth` and its plan check -- the write-up said seven module copies were guarded; this table named six.
        'GET lottery_email_lang/{id}/{lang?}' => 'owner:email-template',
        'PUT lottery_email_lang/{id}' => 'owner:email-template',
        'POST mail-settings' => 'auth',
        'GET mail-settings/create' => 'auth',
        /*
         * P1-SEC-95 -- MARKETING'S BUSINESS-CARD WRITERS TAKE THE STORE FROM THE REQUEST.
         *
         * Found by finishing the authenticated-route inventory this row's own census never did:
         * RouteCensusGateTest classifies only module routes with NO authentication, and Marketing
         * declares 62 of its 76 behind `auth` + `PlanModuleCheck:Marketing`, so they had never
         * been read. 32 appeared in neither table; these five are the writers whose target store
         * is a route parameter or a POST body key.
         *
         * `StoreController` (vendored, not edited):
         *
         *   updatedata($request, $id)          writes the HOST `stores` row named by {id}: name,
         *                                      slug, industry, description, Company, logo, banner.
         *                                      Its own ownership test is
         *                                      `Store::where('id', $store->id)->count() == 0`,
         *                                      which asks whether the row it has just read exists
         *                                      -- never false, so "This store number is not yours."
         *                                      is unreachable code. `slug` is the storefront's
         *                                      public identity.
         *   blocksetting($id, $request)        creates or updates NINE card-block rows keyed on
         *                                      `store_id = {id}` (contact_infos, store_hours,
         *                                      appoinments, services, marketingTestimonial,
         *                                      socials, galleries, card_products, card_payments),
         *                                      each with `created_by` read off the FOREIGN store.
         *   savePWA($request, $id)             writes storage/uploads/theme_app/store_{id}/manifest.json.
         *   saveCustomQrsetting($request, $id) `Storeqr::updateOrCreate(['store_id' => $id], ...)`.
         *   destroyGallery($request)           `Gallery::where('store_id', $request->store_id)`,
         *                                      then drops the image named by the body key `id`.
         *
         * Nothing else supplied the predicate: the host `Store` model is absent from
         * `config/tenancy.php` `scoped_models`, and so is every `Workdo\Marketing\*` model.
         *
         * THE RULES DIFFER BECAUSE THE HANDLERS READ DIFFERENT KEYS, which is the one question a
         * wrong answer to turns a guard into a thing that authorises one row while the handler
         * mutates another. The first four take `$id` as a METHOD ARGUMENT, so the value is the
         * ROUTE parameter and a body key of the same name cannot move it -- `store-row:stores:id`.
         * `destroyGallery` has no route parameter and reads `$request->store_id`, so it is
         * `tenant-store:store_id`, the body-key rule P1-SEC-69 (b) added for Campaigns' AJAX
         * product reader.
         *
         * `store-row:stores:id` is current-store equality, which is also the invariant the
         * handlers already assume: `blocksetting` and `savePWA` write some of their own output
         * through `getCurrentStore()` while keying the rest on {id}, so a parameter naming a
         * different store -- even another of the caller's own -- made the two halves disagree.
         *
         * FOUR SIBLINGS ON THE SAME SCREEN ARE DELIBERATELY NOT LISTED, measured rather than
         * assumed: `storedata` (edit-theme), `saveseo`, `saveCookiesetting` and `domainsetting`
         * ignore the parameter entirely and write through `getCurrentStore()`.
         *
         * EXECUTED, five cases red before these entries: tests/Feature/Security/MarketingStoreScreenOwnershipTest.
         */
        'DELETE marketing/Store/update/{id}' => 'store-row:stores:id',
        'GET marketing/Store/update/{id}' => 'store-row:stores:id',
        'OPTIONS marketing/Store/update/{id}' => 'store-row:stores:id',
        'PATCH marketing/Store/update/{id}' => 'store-row:stores:id',
        'POST marketing/Store/update/{id}' => 'store-row:stores:id',
        'PUT marketing/Store/update/{id}' => 'store-row:stores:id',
        'POST marketing/Store/destroy' => 'tenant-store:store_id',
        'POST marketing/store/block-setting/{id}' => 'store-row:stores:id',
        'POST marketing/store/custom_qrcode/{id}' => 'store-row:stores:id',
        'POST marketing/store/pwa/{id}' => 'store-row:stores:id',
        'DELETE marketing/store/domain-store/{id}' => 'settings:global',
        'GET marketing/store/domain-store/{id}' => 'settings:global',
        'OPTIONS marketing/store/domain-store/{id}' => 'settings:global',
        'PATCH marketing/store/domain-store/{id}' => 'settings:global',
        'POST marketing/store/domain-store/{id}' => 'settings:global',
        'PUT marketing/store/domain-store/{id}' => 'settings:global',
        'GET marketplacelist' => 'auth',
        'POST marketplacelist' => 'auth',
        'GET marketplacelist/create' => 'auth',
        'DELETE marketplacelist/{marketplacelist}' => 'auth',
        'GET marketplacelist/{marketplacelist}' => 'auth',
        'PATCH marketplacelist/{marketplacelist}' => 'auth',
        'PUT marketplacelist/{marketplacelist}' => 'auth',
        'GET marketplacelist/{marketplacelist}/edit' => 'auth',
        'DELETE order-review-store/{Id}' => 'store-row:order_reviews:Id',
        'GET order-review/email_template_lang/{id}/{lang?}' => 'owner:email-template',
        'POST order-review/update/email_template/{id}' => 'owner:email-template',
        'POST order-review/update/email_template_status/{id}' => 'owner:email-template',
        'POST outlooklogin-setting' => 'settings:global',
        'POST partial-payment-settings' => 'settings:store',
        'GET partialpayments' => 'auth',
        'POST partialpayments' => 'auth',
        'GET partialpayments/create' => 'auth',
        'DELETE partialpayments/{partialpayment}' => 'auth',
        'GET partialpayments/{partialpayment}' => 'auth',
        'PATCH partialpayments/{partialpayment}' => 'auth',
        'PUT partialpayments/{partialpayment}' => 'auth',
        'GET partialpayments/{partialpayment}/edit' => 'auth',
        'GET payment-email/email_template_lang/{id}/{lang?}' => 'owner:email-template',
        'PUT payment-email/update/email_template/{id}' => 'owner:email-template',
        'POST payment-status-change/{id}' => 'auth',
        'GET preorder-setting/email_template_lang/{id}/{lang?}' => 'owner:email-template',
        'PUT preorder-setting/update/email_template/{id}' => 'owner:email-template',
        'GET productcatelog' => 'auth',
        'GET productcatelog/create' => 'auth',
        'DELETE productcatelog/{productcatelog}' => 'auth',
        'GET productcatelog/{productcatelog}' => 'auth',
        'PATCH productcatelog/{productcatelog}' => 'auth',
        'PUT productcatelog/{productcatelog}' => 'auth',
        'GET productcatelog/{productcatelog}/edit' => 'auth',
        'POST productpricing/rulesCondition' => 'settings:store',
        'GET productspdf' => 'auth',
        'POST productspdf' => 'auth',
        'GET productspdf/create' => 'auth',
        'DELETE productspdf/{productspdf}' => 'auth',
        'GET productspdf/{productspdf}' => 'auth',
        'PATCH productspdf/{productspdf}' => 'auth',
        'PUT productspdf/{productspdf}' => 'auth',
        'GET productspdf/{productspdf}/edit' => 'auth',
        'POST purchase-notification-setting' => 'settings:store',
        'POST recent-orders-settings' => 'settings:store',
        'POST recently-view-setting' => 'settings:store',
        /*
         * P1-SEC-89 (b) -- THE POINT TRANSACTION ITSELF.
         *
         * `show($id)` is `RewardClubPoint::find($id)` then `explode(',', $row->product_id)`, with
         * no check of any kind, so another tenant's transaction rendered its product ids; and a
         * null row made `->product_id` a 500 rather than a refusal.
         *
         * `reward_club_points` carries `store_id`, so the existing rule reaches it. Here the
         * parameter IS the reward row's id, which is why this rule names a different table from
         * the history route above.
         *
         * THE OTHER VERBS ARE INERT AND ARE CLASSIFIED ANYWAY: `destroy()` and `update()` have
         * empty bodies (`//`) and `edit()` returns a static view and ignores its id. Listed for
         * the reason P1-SEC-84 listed `contacts/update` and P1-SEC-87 the three dead resource
         * verbs -- a rule must not depend on a method body staying empty.
         */
        'DELETE rewardclubpoint/{rewardclubpoint}' => 'store-row:reward_club_points:rewardclubpoint',
        'GET rewardclubpoint/{rewardclubpoint}' => 'store-row:reward_club_points:rewardclubpoint',
        'PATCH rewardclubpoint/{rewardclubpoint}' => 'store-row:reward_club_points:rewardclubpoint',
        'PUT rewardclubpoint/{rewardclubpoint}' => 'store-row:reward_club_points:rewardclubpoint',
        'GET rewardclubpoint/{rewardclubpoint}/edit' => 'store-row:reward_club_points:rewardclubpoint',
        'GET request-amount/{id}/{status}' => 'store-row:transaction_orders:id',
        'GET search-products-barcode' => 'auth',
        'POST skip-cart-settings' => 'settings:store',
        'POST slack-settings' => 'settings:global',
        'POST sms-settings' => 'settings:global',
        'POST spam-prevent' => 'auth',
        'POST store-donation' => 'settings:store',
        'POST store-quick-checkout' => 'settings:store',
        'GET subscribe' => 'auth',
        'GET subscribe/create' => 'auth',
        'DELETE subscribe/{subscribe}' => 'auth',
        'GET subscribe/{subscribe}' => 'auth',
        'PATCH subscribe/{subscribe}' => 'auth',
        'PUT subscribe/{subscribe}' => 'auth',
        'GET subscribe/{subscribe}/edit' => 'auth',
        'POST tawk-to-setting' => 'settings:global',
        'POST tawktomessenger-form' => 'auth',
        'POST theme-hours-settings' => 'auth',
        'POST ticket-conversion-store/{ticketId}' => 'owner:helpdesk-ticket-row',
        'POST ticket-note-store/{ticketId}' => 'owner:helpdesk-ticket-row',
        'GET ticket-reply/{ticketId}' => 'owner:helpdesk-ticket-link',
        'POST twitter-settings' => 'settings:global',
        'POST update-auction-status' => 'auth',
        'POST update-ticket/{ticketId}' => 'owner:helpdesk-ticket-link',
        'GET wholesaleproduct' => 'auth',
        'POST wholesaleproduct' => 'auth',
        'GET wholesaleproduct/create' => 'auth',
        'DELETE wholesaleproduct/{wholesaleproduct}' => 'auth',
        'GET wholesaleproduct/{wholesaleproduct}' => 'auth',
        'PATCH wholesaleproduct/{wholesaleproduct}' => 'auth',
        'PUT wholesaleproduct/{wholesaleproduct}' => 'auth',
        'GET wholesaleproduct/{wholesaleproduct}/edit' => 'auth',
        'GET wizzchat' => 'auth',
        'POST wizzchat' => 'auth',
        'POST wizzchat-setting' => 'settings:global',
        'GET wizzchat/create' => 'auth',
        'DELETE wizzchat/{wizzchat}' => 'auth',
        'GET wizzchat/{wizzchat}' => 'auth',
        'PATCH wizzchat/{wizzchat}' => 'auth',
        'PUT wizzchat/{wizzchat}' => 'auth',
        'GET wizzchat/{wizzchat}/edit' => 'auth',

        /*
         * GAP-391 -- THE WHOLE LANDING-PAGE CMS, NOT ONLY ITS HOME PAGE AND ITS NEWSLETTER.
         *
         * P1-SEC-85 (above) closed `Route::resource('homesection', ...)` and P1-SEC-90 closed the
         * `join_us` resource, each after measuring that the module's controller gated `index()` and
         * nothing else. THE SAME SHAPE IS IN EVERY OTHER CONTROLLER OF THE SAME MODULE, and neither
         * of those two changes said so. Measured 2026-11-30 by
         * `tests/Support/Security/bin/census-landing-page-authorization.php`, which strips comments
         * through `token_get_all()` (this module `//`-es out three real permission checks, so a
         * census that read comments would invert the finding) and which asserts its own expected
         * shape in both directions. Over all NINETEEN controllers in
         * `packages/workdo/LandingPage/src/Http/Controllers/`, 225 methods:
         *
         *   13  gate on the OPERATOR (`type == 'super admin'`): twelve `index()` methods and
         *       `LandingPageController::seoView()`.
         *   13  gate on a PERMISSION (`Manage LandingPage` / `Manage Marketplace`): five `index()`
         *       methods and `MarketPlaceController`'s eight `*index()` readers.
         *    2  read the principal and decide nothing -- `OwnerMenuController::store()` and
         *       `::manageOwnermenu()` stamp `created_by` from the session. Counted separately on
         *       purpose: collapsing them into the gates would overstate the coverage by two.
         *  197  carry NO authorization reference at all -- not `isAbleTo`, not `'super admin'`, not
         *       `authorize`, not `Gate::`, not `can(`.
         *
         * So 18 of the 19 controllers gate their LISTING method and nothing else, and
         * `PixelController` gates nothing and is the one controller with no routed method, so it
         * needs nothing. Every writer in the module was reachable by any signed-in `web` user.
         * Registration is open, so "authenticated" is a self-service state.
         *
         * `operator` IS COMPELLED BY THE SCHEMA, NOT CHOSEN -- the same reasoning P1-SEC-85 and
         * P1-SEC-90 recorded, now applied to all six of the module's tables:
         *
         *     landing_page_settings      id, name (unique), value, timestamps
         *     marketplace_page_settings  id, name, value, module, timestamps
         *     join_us                    id, email (unique), timestamps
         *     owner_menus                id, name, content, created_by, timestamps
         *     owner_menu_items           id, menu_id, title, slug, type, icon, target, timestamps
         *     owner_menu_settings        id, menus_id, enable_*, created_by, timestamps
         *
         * NOT ONE HAS A `store_id`. So `store-row:<table>:<param>` is not merely the wrong rule --
         * it is impossible: `ComparesRowOwnership::readRowStore()` has no column to read. These rows
         * are the platform's, and the module agrees: its own `PermissionTableSeeder` grants all
         * fifteen of its permissions to the `super admin` ROLE alone, and `RolePolicy::grantableNames()`
         * lets a tenant grant only names its own tenant owner holds, so no merchant can come to hold
         * `Manage LandingPage` through the product. No merchant is denied anything they had a claim to.
         *
         * WHAT THE ROWS REACH, which is why this is a visitor-facing finding and not tidy-up.
         * `App\Http\Controllers\HomeController::Landing()` renders `landing-page::layouts.landingpage`
         * for an ANONYMOUS visitor whenever `display_landing` is `on`, which is the seeded default in
         * both default maps. That layout prints six settings through `{!! !!}`; `layouts.custompage`
         * prints the custom page's name and body and three testimonial fields the same way; and
         * `HomeController::Pricing()` renders `layouts.pricing` and `layouts.marketplace` to a visitor
         * who is not signed in. The platform's own LOGIN screen reads `owner_menu_settings` for
         * `created_by = 1` and renders the `owner_menus` row it names -- escaped there, so that limb is
         * an integrity defect rather than a script one, and it is still the operator's navigation.
         *
         * THE READ VERBS ARE LISTED TOO, for the reason P1-SEC-85 gave when it listed `GET homesection`:
         * the operator passes the guard and then the handler's own check, a non-operator is refused by
         * the guard instead of by the handler -- the same outcome, earlier -- and the read and the write
         * cannot drift apart again. It also closes the thirty-nine screens
         * `LandingPageEditorIsNotReachableWithoutPermissionTest` measured as carrying no permission
         * check at all and refused today only by an HTTP 500 from a view the module ships under another
         * name; that file asserts the property ("not 200") and deliberately did not add the control.
         *
         * SIBLING VERBS ARE LISTED EVEN WHERE THE HANDLER IS INERT, as this file already records for
         * `contacts/update` and the appointment resources: `LandingPageController::update()` and
         * `::destroy()` are `//`, and many `show()`/`edit()` methods name views the module does not
         * ship. A rule must not depend on a method staying empty.
         *
         * THE OPTIONS AND DELETE VERBS ON READER METHODS ARE NOT A MISTAKE. `MarketPlaceController`'s
         * screens are declared with `Route::any`, so the router really answers six verbs per uri; the
         * keys are taken from the route census, not from the route file.
         *
         * THREE ROUTES OF THESE CONTROLLERS ARE DELIBERATELY NOT HERE, each in ANONYMOUS_BY_DESIGN
         * already and each with its reason in `LandingPageModuleRoutesAreClassifiedTest::EXCEPTIONS`:
         * `GET landing-pages/{slug}` (the public custom page), `POST join_us/store` (the public
         * newsletter form -- three segments, NOT the resource's two-segment `POST join_us`, which IS
         * `operator`), and `GET 2fa-verify`, which this module does not declare at all: GoogleAuthentication
         * imports this module's `HomeController` and points its 2FA screen at `index()`, so the census
         * attributes it here by the action's class name.
         *
         * AND THE TWO PUBLIC ONES ARE NOT ALIKE, which a mutation measured rather than this note
         * assuming. `GET landing-pages/{slug}` resolves with an **EMPTY middleware list** -- the
         * module declares it outside every group, so it carries no `web`, no session, no CSRF and
         * NOT this guard. A key here could not gate it even if somebody added one, which is why a
         * mutation that did survived. `POST join_us/store` declares `['web', 'xss']` and therefore
         * DOES carry the guard, so for that one the by-design classification is load-bearing and
         * `LandingPagePublicReadsStayAnonymousTest` drives it from the anonymous side.
         *
         * STILL OPEN AND RECORDED RATHER THAN IMPLIED, as P1-SEC-85 did for the same doors: the
         * module's two upload paths (`LandingPageSetting::upload_file()` and
         * `Utility::upload_file()` as `seoStore()` calls it) are now operator-only to REACH, which
         * is not the same as validated; `PlatformUploadPolicy` still disclaims them. And the
         * `owner_menu*` writers remain unscoped WITHIN the operator's own principals -- staff the
         * operator created would still reach another operator principal's menu -- which is the
         * `creatorId()`-rooted-at-the-operator lead this file records for the appointment rows.
         *
         * Driven by `LandingPageWriteRoutesAreOperatorOnlyTest` (behaviour, one writer per
         * controller, each with the row it writes, plus the operator control) and
         * `LandingPageModuleRoutesAreClassifiedTest` (completeness, keyed on the handler rather
         * than on the uri, over the whole resolved route table).
         */

        /* BuiltTechSectionController -- landing_page_settings -- `buildtech_*`. */
        'GET buildtech' => 'operator',
        'POST buildtech' => 'operator',
        'GET buildtech/create' => 'operator',
        'GET buildtech/delete/{key}' => 'operator',
        'GET buildtech/edit/{key}' => 'operator',
        'POST buildtech/store' => 'operator',
        'POST buildtech/update/{key}' => 'operator',
        'GET buildtech/{buildtech}' => 'operator',
        'PUT buildtech/{buildtech}' => 'operator',
        'PATCH buildtech/{buildtech}' => 'operator',
        'DELETE buildtech/{buildtech}' => 'operator',
        'GET buildtech/{buildtech}/edit' => 'operator',
        'POST buildtechs/store' => 'operator',

        /* CustomPageController -- landing_page_settings -- `menubar_page` (the custom pages, printed raw by layouts.custompage) and, through customStore(), `site_description` plus a site-logo upload. Its customPage() reader is the public route and is excepted. */
        'GET custom_page' => 'operator',
        'POST custom_page' => 'operator',
        'GET custom_page/create' => 'operator',
        'GET custom_page/{custom_page}' => 'operator',
        'PUT custom_page/{custom_page}' => 'operator',
        'PATCH custom_page/{custom_page}' => 'operator',
        'DELETE custom_page/{custom_page}' => 'operator',
        'GET custom_page/{custom_page}/edit' => 'operator',
        'POST custom_store' => 'operator',

        /* DedicatedSectionController -- landing_page_settings -- `dedicated_*`. */
        'GET dedicated' => 'operator',
        'POST dedicated' => 'operator',
        'GET dedicated/create' => 'operator',
        'GET dedicated/delete/{key}' => 'operator',
        'GET dedicated/edit/{key}' => 'operator',
        'POST dedicated/store' => 'operator',
        'POST dedicated/update/{key}' => 'operator',
        'GET dedicated/{dedicated}' => 'operator',
        'PUT dedicated/{dedicated}' => 'operator',
        'PATCH dedicated/{dedicated}' => 'operator',
        'DELETE dedicated/{dedicated}' => 'operator',
        'GET dedicated/{dedicated}/edit' => 'operator',
        'POST dedicateds/store' => 'operator',

        /* DiscoverController -- landing_page_settings -- `discover_*`. */
        'GET discover' => 'operator',
        'POST discover' => 'operator',
        'GET discover/create' => 'operator',
        'GET discover/delete/{key}' => 'operator',
        'GET discover/edit/{key}' => 'operator',
        'POST discover/store' => 'operator',
        'POST discover/update/{key}' => 'operator',
        'GET discover/{discover}' => 'operator',
        'PUT discover/{discover}' => 'operator',
        'PATCH discover/{discover}' => 'operator',
        'DELETE discover/{discover}' => 'operator',
        'GET discover/{discover}/edit' => 'operator',

        /* FaqController -- landing_page_settings -- `faqs`. */
        'GET faq' => 'operator',
        'POST faq' => 'operator',
        'GET faq/create' => 'operator',
        'GET faq/delete/{key}' => 'operator',
        'GET faq/edit/{key}' => 'operator',
        'POST faq/store' => 'operator',
        'POST faq/update/{key}' => 'operator',
        'GET faq/{faq}' => 'operator',
        'PUT faq/{faq}' => 'operator',
        'PATCH faq/{faq}' => 'operator',
        'DELETE faq/{faq}' => 'operator',
        'GET faq/{faq}/edit' => 'operator',

        /* FeaturesController -- landing_page_settings -- `feature_*`, `other_features`, `highlight_feature_*`. */
        'GET feature/create' => 'operator',
        'GET feature/delete/{key}' => 'operator',
        'GET feature/edit/{key}' => 'operator',
        'POST feature/store' => 'operator',
        'POST feature/update/{key}' => 'operator',
        'POST feature_highlight_create' => 'operator',
        'GET features' => 'operator',
        'POST features' => 'operator',
        'GET features/create' => 'operator',
        'GET features/delete/{key}' => 'operator',
        'GET features/edit/{key}' => 'operator',
        'POST features/store' => 'operator',
        'POST features/update/{key}' => 'operator',
        'GET features/{feature}' => 'operator',
        'PUT features/{feature}' => 'operator',
        'PATCH features/{feature}' => 'operator',
        'DELETE features/{feature}' => 'operator',
        'GET features/{feature}/edit' => 'operator',

        /* FooterController -- landing_page_settings -- `footer_*`. */
        'GET footer' => 'operator',
        'POST footer' => 'operator',
        'GET footer/create' => 'operator',
        'GET footer/edit/{key}' => 'operator',
        'POST footer/store' => 'operator',
        'POST footer/update/{key}' => 'operator',
        'GET footer/{footer}' => 'operator',
        'PUT footer/{footer}' => 'operator',
        'PATCH footer/{footer}' => 'operator',
        'DELETE footer/{footer}' => 'operator',
        'GET footer/{footer}/edit' => 'operator',
        'POST footer_store' => 'operator',
        'GET footers/delete/{key}' => 'operator',

        /* JoinUsController -- join_us and landing_page_settings -- the two verbs P1-SEC-90 did not list. `POST join_us/store` (three segments) is the PUBLIC form and stays `storefront`. */
        'GET join_us' => 'operator',
        'GET join_us/create' => 'operator',

        /* LandingPageController -- landing_page_settings -- the topbar and the SEO block. store() writes `topbar_notification_msg`, printed by `{!! !!}` in the anonymous landing layout; seoStore() also takes a FILE through `Utility::upload_file()`. */
        'GET image-view/{slug}/{section?}' => 'operator',
        'POST image-view/{slug}/{section?}' => 'operator',
        'PUT image-view/{slug}/{section?}' => 'operator',
        'PATCH image-view/{slug}/{section?}' => 'operator',
        'DELETE image-view/{slug}/{section?}' => 'operator',
        'OPTIONS image-view/{slug}/{section?}' => 'operator',
        'GET landingpage' => 'operator',
        'POST landingpage' => 'operator',
        'GET landingpage/create' => 'operator',
        'GET landingpage/{landingpage}' => 'operator',
        'PUT landingpage/{landingpage}' => 'operator',
        'PATCH landingpage/{landingpage}' => 'operator',
        'DELETE landingpage/{landingpage}' => 'operator',
        'GET landingpage/{landingpage}/edit' => 'operator',
        'GET seo-data' => 'operator',
        'POST seo-data/store' => 'operator',

        /* MarketPlaceController -- marketplace_page_settings (id, name, value, module, timestamps -- also global). Seventy-seven route-and-verb rows, most of them `Route::any`, which is why the OPTIONS and DELETE verbs appear on reader methods. */
        'GET marketplace/{slug?}' => 'operator',
        'POST marketplace/{slug?}' => 'operator',
        'PUT marketplace/{slug?}' => 'operator',
        'PATCH marketplace/{slug?}' => 'operator',
        'DELETE marketplace/{slug?}' => 'operator',
        'OPTIONS marketplace/{slug?}' => 'operator',
        'GET marketplace/{slug}/addon' => 'operator',
        'POST marketplace/{slug}/addon' => 'operator',
        'PUT marketplace/{slug}/addon' => 'operator',
        'PATCH marketplace/{slug}/addon' => 'operator',
        'DELETE marketplace/{slug}/addon' => 'operator',
        'OPTIONS marketplace/{slug}/addon' => 'operator',
        'GET marketplace/{slug}/create' => 'operator',
        'GET marketplace/{slug}/dedicated' => 'operator',
        'POST marketplace/{slug}/dedicated' => 'operator',
        'PUT marketplace/{slug}/dedicated' => 'operator',
        'PATCH marketplace/{slug}/dedicated' => 'operator',
        'DELETE marketplace/{slug}/dedicated' => 'operator',
        'OPTIONS marketplace/{slug}/dedicated' => 'operator',
        'GET marketplace/{slug}/dedicated/create' => 'operator',
        'GET marketplace/{slug}/dedicated/delete/{key}' => 'operator',
        'GET marketplace/{slug}/dedicated/edit/{key}' => 'operator',
        'POST marketplace/{slug}/dedicated/store' => 'operator',
        'POST marketplace/{slug}/dedicated/update/{key}' => 'operator',
        'GET marketplace/{slug}/delete/{key}' => 'operator',
        'GET marketplace/{slug}/edit/{key}' => 'operator',
        'GET marketplace/{slug}/embeded_url' => 'operator',
        'POST marketplace/{slug}/embeded_url' => 'operator',
        'PUT marketplace/{slug}/embeded_url' => 'operator',
        'PATCH marketplace/{slug}/embeded_url' => 'operator',
        'DELETE marketplace/{slug}/embeded_url' => 'operator',
        'OPTIONS marketplace/{slug}/embeded_url' => 'operator',
        'GET marketplace/{slug}/embeded_url/create' => 'operator',
        'GET marketplace/{slug}/embeded_url/delete/{key}' => 'operator',
        'GET marketplace/{slug}/embeded_url/edit/{key}' => 'operator',
        'POST marketplace/{slug}/embeded_url/store' => 'operator',
        'POST marketplace/{slug}/embeded_url/update/{key}' => 'operator',
        'GET marketplace/{slug}/page_url' => 'operator',
        'POST marketplace/{slug}/page_url' => 'operator',
        'PUT marketplace/{slug}/page_url' => 'operator',
        'PATCH marketplace/{slug}/page_url' => 'operator',
        'DELETE marketplace/{slug}/page_url' => 'operator',
        'OPTIONS marketplace/{slug}/page_url' => 'operator',
        'GET marketplace/{slug}/page_url/create' => 'operator',
        'GET marketplace/{slug}/page_url/delete/{key}' => 'operator',
        'GET marketplace/{slug}/page_url/edit/{key}' => 'operator',
        'POST marketplace/{slug}/page_url/store' => 'operator',
        'POST marketplace/{slug}/page_url/update/{key}' => 'operator',
        'GET marketplace/{slug}/product' => 'operator',
        'POST marketplace/{slug}/product' => 'operator',
        'PUT marketplace/{slug}/product' => 'operator',
        'PATCH marketplace/{slug}/product' => 'operator',
        'DELETE marketplace/{slug}/product' => 'operator',
        'OPTIONS marketplace/{slug}/product' => 'operator',
        'POST marketplace/{slug}/product/store' => 'operator',
        'GET marketplace/{slug}/screenshot' => 'operator',
        'POST marketplace/{slug}/screenshot' => 'operator',
        'PUT marketplace/{slug}/screenshot' => 'operator',
        'PATCH marketplace/{slug}/screenshot' => 'operator',
        'DELETE marketplace/{slug}/screenshot' => 'operator',
        'OPTIONS marketplace/{slug}/screenshot' => 'operator',
        'GET marketplace/{slug}/screenshot/create' => 'operator',
        'GET marketplace/{slug}/screenshot/delete/{key}' => 'operator',
        'GET marketplace/{slug}/screenshot/edit/{key}' => 'operator',
        'POST marketplace/{slug}/screenshot/store' => 'operator',
        'POST marketplace/{slug}/screenshot/update/{key}' => 'operator',
        'POST marketplace/{slug}/store' => 'operator',
        'POST marketplace/{slug}/update/{key}' => 'operator',
        'GET marketplace/{slug}/whychoose' => 'operator',
        'POST marketplace/{slug}/whychoose' => 'operator',
        'PUT marketplace/{slug}/whychoose' => 'operator',
        'PATCH marketplace/{slug}/whychoose' => 'operator',
        'DELETE marketplace/{slug}/whychoose' => 'operator',
        'OPTIONS marketplace/{slug}/whychoose' => 'operator',
        'POST marketplace/{slug}/whychoose/store' => 'operator',
        'POST marketplaces/{slug}/addon/store' => 'operator',
        'POST marketplaces/{slug}/dedicated/store' => 'operator',

        /* MenuPagesController -- landing_page_settings -- the same `menubar_page` blob as CustomPageController, from a second screen. */
        'GET menu-pages' => 'operator',
        'POST menu-pages' => 'operator',
        'GET menu-pages/create' => 'operator',
        'GET menu-pages/{menu_page}' => 'operator',
        'PUT menu-pages/{menu_page}' => 'operator',
        'PATCH menu-pages/{menu_page}' => 'operator',
        'DELETE menu-pages/{menu_page}' => 'operator',
        'GET menu-pages/{menu_page}/edit' => 'operator',

        /* OwnerMenuController -- owner_menus, owner_menu_items, owner_menu_settings -- the platform navigation the LOGIN screen renders. updateMenu(), updateMenuItem(), deleteMenuItem(), addPageToMenu() and addLinkToMenu() take a bare row id from the request and their permission checks are COMMENTED OUT in the vendored source. */
        'GET add-ownercustom-link' => 'operator',
        'GET add-page-to-ownermenu' => 'operator',
        'GET delete-ownermenuitem/{id}/{key}/{in?}' => 'operator',
        'POST manage_ownwemenu' => 'operator',
        'GET ownermenus' => 'operator',
        'POST ownermenus' => 'operator',
        'GET ownermenus/create' => 'operator',
        'GET ownermenus/{ownermenu}' => 'operator',
        'DELETE ownermenus/{ownermenu}' => 'operator',
        'GET ownermenus/{ownermenu}/edit' => 'operator',
        'GET update-ownermenu' => 'operator',
        'POST update-ownermenuitem/{id}' => 'operator',

        /* PackageDetailsController -- landing_page_settings -- `packagedetails_*`. */
        'GET packagedetails' => 'operator',
        'POST packagedetails' => 'operator',
        'GET packagedetails/create' => 'operator',
        'POST packagedetails/store' => 'operator',
        'GET packagedetails/{packagedetail}' => 'operator',
        'PUT packagedetails/{packagedetail}' => 'operator',
        'PATCH packagedetails/{packagedetail}' => 'operator',
        'DELETE packagedetails/{packagedetail}' => 'operator',
        'GET packagedetails/{packagedetail}/edit' => 'operator',

        /* PricingPlanController -- landing_page_settings -- `plan_heading` and `plan_description`, both printed raw by the anonymous landing layout. */
        'GET pricing_plan' => 'operator',
        'POST pricing_plan' => 'operator',
        'GET pricing_plan/create' => 'operator',
        'GET pricing_plan/{pricing_plan}' => 'operator',
        'PUT pricing_plan/{pricing_plan}' => 'operator',
        'PATCH pricing_plan/{pricing_plan}' => 'operator',
        'DELETE pricing_plan/{pricing_plan}' => 'operator',
        'GET pricing_plan/{pricing_plan}/edit' => 'operator',

        /* ReviewController -- landing_page_settings -- `reviews`. */
        'GET review' => 'operator',
        'POST review' => 'operator',
        'GET review/create' => 'operator',
        'GET review/delete/{key}' => 'operator',
        'GET review/edit/{key}' => 'operator',
        'POST review/store' => 'operator',
        'POST review/update/{key}' => 'operator',
        'GET review/{review}' => 'operator',
        'PUT review/{review}' => 'operator',
        'PATCH review/{review}' => 'operator',
        'DELETE review/{review}' => 'operator',
        'GET review/{review}/edit' => 'operator',

        /* ScreenshotsController -- landing_page_settings -- `screenshots*`. */
        'GET screenshots' => 'operator',
        'POST screenshots' => 'operator',
        'GET screenshots/create' => 'operator',
        'GET screenshots/delete/{key}' => 'operator',
        'GET screenshots/edit/{key}' => 'operator',
        'POST screenshots/store' => 'operator',
        'POST screenshots/update/{key}' => 'operator',
        'GET screenshots/{screenshot}' => 'operator',
        'PUT screenshots/{screenshot}' => 'operator',
        'PATCH screenshots/{screenshot}' => 'operator',
        'DELETE screenshots/{screenshot}' => 'operator',
        'GET screenshots/{screenshot}/edit' => 'operator',

        /* TestimonialsController -- landing_page_settings -- `testimonials`, whose title, description and designation are printed raw by layouts.custompage. */
        'GET testimonials' => 'operator',
        'POST testimonials' => 'operator',
        'GET testimonials/create' => 'operator',
        'GET testimonials/delete/{key}' => 'operator',
        'GET testimonials/edit/{key}' => 'operator',
        'POST testimonials/store' => 'operator',
        'POST testimonials/update/{key}' => 'operator',
        'GET testimonials/{testimonial}' => 'operator',
        'PUT testimonials/{testimonial}' => 'operator',
        'PATCH testimonials/{testimonial}' => 'operator',
        'DELETE testimonials/{testimonial}' => 'operator',
        'GET testimonials/{testimonial}/edit' => 'operator',
    ];

    /** @var array<string,string> `METHOD uri` => category */
    public const ANONYMOUS_BY_DESIGN = [
        'GET 2fa-verify' => 'storefront',
        'GET api/lynomia/commerce/v1/carts/abandoned' => 'own-credential:LynomiaChat',
        'POST api/lynomia/commerce/v1/customers/lookup' => 'own-credential:LynomiaChat',
        'GET api/lynomia/commerce/v1/customers/{customer}/orders' => 'own-credential:LynomiaChat',
        'GET api/lynomia/commerce/v1/orders' => 'own-credential:LynomiaChat',
        'GET api/lynomia/commerce/v1/orders/{order}' => 'own-credential:LynomiaChat',
        'GET api/lynomia/commerce/v1/store' => 'own-credential:LynomiaChat',
        'DELETE appoinments/store/{slug}' => 'storefront',
        'GET appoinments/store/{slug}' => 'storefront',
        'OPTIONS appoinments/store/{slug}' => 'storefront',
        'PATCH appoinments/store/{slug}' => 'storefront',
        'POST appoinments/store/{slug}' => 'storefront',
        'PUT appoinments/store/{slug}' => 'storefront',
        'GET cartquantitycontrol' => 'inert:unresolvable-middleware',
        'POST cartquantitycontrol' => 'inert:unresolvable-middleware',
        'GET cartquantitycontrol/create' => 'inert:unresolvable-middleware',
        'DELETE cartquantitycontrol/{cartquantitycontrol}' => 'inert:unresolvable-middleware',
        'GET cartquantitycontrol/{cartquantitycontrol}' => 'inert:unresolvable-middleware',
        'PATCH cartquantitycontrol/{cartquantitycontrol}' => 'inert:unresolvable-middleware',
        'PUT cartquantitycontrol/{cartquantitycontrol}' => 'inert:unresolvable-middleware',
        'GET cartquantitycontrol/{cartquantitycontrol}/edit' => 'inert:unresolvable-middleware',
        'GET auction-order-receipt/{id}' => 'guarded:OrderDocumentAccessGuard',
        'GET auction/shippinglabel/pdf/{id}' => 'guarded:OrderDocumentAccessGuard',
        'GET campaigns/campaigns-DPO/create' => 'payment-callback',
        'DELETE campaigns/campaigns-Powertranz' => 'payment-callback',
        'GET campaigns/campaigns-Powertranz' => 'payment-callback',
        'OPTIONS campaigns/campaigns-Powertranz' => 'payment-callback',
        'PATCH campaigns/campaigns-Powertranz' => 'payment-callback',
        'POST campaigns/campaigns-Powertranz' => 'payment-callback',
        'PUT campaigns/campaigns-Powertranz' => 'payment-callback',
        'GET campaigns/campaigns-braintree-payment' => 'payment-callback',
        'DELETE campaigns/campaigns-card-payment' => 'guarded:CampaignIntentOwnershipGuard',
        'GET campaigns/campaigns-card-payment' => 'guarded:CampaignIntentOwnershipGuard',
        'OPTIONS campaigns/campaigns-card-payment' => 'guarded:CampaignIntentOwnershipGuard',
        'PATCH campaigns/campaigns-card-payment' => 'guarded:CampaignIntentOwnershipGuard',
        'POST campaigns/campaigns-card-payment' => 'guarded:CampaignIntentOwnershipGuard',
        'PUT campaigns/campaigns-card-payment' => 'guarded:CampaignIntentOwnershipGuard',
        'DELETE campaigns/campaigns-get-DPO-status' => 'payment-callback',
        'GET campaigns/campaigns-get-DPO-status' => 'payment-callback',
        'OPTIONS campaigns/campaigns-get-DPO-status' => 'payment-callback',
        'PATCH campaigns/campaigns-get-DPO-status' => 'payment-callback',
        'POST campaigns/campaigns-get-DPO-status' => 'payment-callback',
        'PUT campaigns/campaigns-get-DPO-status' => 'payment-callback',
        'GET campaigns/campaigns-pay-with/DPO' => 'payment-callback',
        'GET campaigns/campaigns-pay-with/Powertranz' => 'payment-callback',
        'GET campaigns/campaigns-payu-payment/{pay}' => 'payment-callback',
        'GET campaigns/campaigns-sort' => 'storefront',
        'GET campaigns/campaigns/contact-view/{id}' => 'storefront',
        'GET campaigns/campaigns/share/{slug}' => 'storefront',
        'GET cards/{slug}' => 'storefront',
        'GET download/{slug}' => 'storefront',
        'DELETE duologin' => 'guarded:Duo2FALoginGuard',
        'GET duologin' => 'guarded:Duo2FALoginGuard',
        'OPTIONS duologin' => 'guarded:Duo2FALoginGuard',
        'PATCH duologin' => 'guarded:Duo2FALoginGuard',
        'POST duologin' => 'guarded:Duo2FALoginGuard',
        'PUT duologin' => 'guarded:Duo2FALoginGuard',
        'POST getstore' => 'storefront',
        'POST join_us/store' => 'storefront',
        'GET landing-pages/{slug}' => 'storefront',
        'GET lottery-order-receipt/{id}' => 'guarded:OrderDocumentAccessGuard',
        'GET lottery-order-view/{id}' => 'guarded:OrderDocumentAccessGuard',
        'GET lottery/shippinglabel/pdf/{id}' => 'guarded:OrderDocumentAccessGuard',
        'POST lynomia/events/{store}' => 'webhook',
        'POST lynomia/platform-events' => 'webhook',
        'POST manage-customer-data/{slug?}' => 'storefront',
        'POST manage-winner-customer/{slug?}' => 'storefront',
        'DELETE marketing/contacts/store/{slug}' => 'storefront',
        'GET marketing/contacts/store/{slug}' => 'storefront',
        'OPTIONS marketing/contacts/store/{slug}' => 'storefront',
        'PATCH marketing/contacts/store/{slug}' => 'storefront',
        'POST marketing/contacts/store/{slug}' => 'storefront',
        'PUT marketing/contacts/store/{slug}' => 'storefront',
        /*
         * P01-B1 / P01-B2, 2026-12-06. WAS `storefront`, AND THIS TABLE'S OWN HEADER MADE A CLAIM
         * ABOUT IT THAT WAS FALSE: entries marked `storefront` *"still write rows for an anonymous
         * shopper, **bound to the slug's tenant**"*. This one was not. `orderReviewStore()` wrote
         * `store_id = $request->store_id ?? 0` -- the body's tenant -- so an anonymous caller planted
         * a review row on any merchant's review screen, measured four ways in
         * `ReviewReminderOrderReviewTenantBindingTest`. `ModuleStorefrontInputGuard` now derives the
         * store from the slug and requires the order to belong to it, the same rule it already
         * applied to ProductReview's `product_review.store`; the classification follows the control.
         */
        'POST order-review-store/{slug}/{order?}' => 'guarded:ModuleStorefrontInputGuard',
        'GET order-review/{slug}/{order?}' => 'storefront',
        'GET printlabel/{id?}/{template?}/{color?}' => 'guarded:OrderDocumentAccessGuard',
        'POST productcatelog' => 'storefront',
        /*
         * `GAP-1143`, 2026-12-16. WAS `storefront`, and the header's claim about that category --
         * *"still write rows for an anonymous shopper, bound to the slug's tenant"* -- was wrong in
         * BOTH halves for this one: the handler refuses without a `customers` session, and there is
         * no slug (the store comes from the principal, which is why no cross-tenant deletion
         * reproduced). What it did not do is compare the route's `{id}` with the signed-in shopper
         * or ask what the row it deletes IS, so a shopper of the store destroyed any other
         * shopper's newest `transaction_orders` row -- an APPROVED payout included, which is the
         * input to three entitlement readers. `ModuleStorefrontInputGuard::ownPendingPayoutRequest()`
         * now requires the id to be the shopper's own and the row to be a PENDING request; the
         * classification follows the control, as `order-review-store` did.
         */
        'GET request-amount-cancel/{id}' => 'guarded:ModuleStorefrontInputGuard',
        'GET request-amount-sent/{id}' => 'storefront',
        'POST request-amount-store/{id}' => 'storefront',
        'GET shippinglabel/{id?}/{template?}/{color?}' => 'guarded:OrderDocumentAccessGuard',
        'POST skip-empty-cart' => 'storefront',
        'GET spam-fetch-prevent' => 'guarded:ModuleStorefrontInputGuard',
        'GET spintowinreward-create/{slug?}' => 'storefront',
        'POST spintowinreward-store/{slug?}' => 'storefront',
        'POST subscribe' => 'storefront',
        'GET {slug}/auth/bitbucket' => 'oauth',
        'GET {slug}/auth/bitbucket/callback' => 'oauth',
        'GET {slug}/auth/facebook' => 'oauth',
        'GET {slug}/auth/facebook/callback' => 'oauth',
        'GET {slug}/auth/github' => 'oauth',
        'GET {slug}/auth/github/callback' => 'oauth',
        'GET {slug}/auth/google' => 'oauth',
        'GET {slug}/auth/google/call-back' => 'oauth',
        'GET {slug}/auth/linkedin' => 'oauth',
        'GET {slug}/auth/linkedin/callback' => 'oauth',
        'GET {slug}/auth/outlook' => 'oauth',
        'GET {slug}/auth/outlook/call-back' => 'oauth',
        'GET {slug}/auth/slack' => 'oauth',
        'GET {slug}/auth/slack/call-back' => 'oauth',
        'GET {slug}/auth/twitter' => 'oauth',
        'GET {slug}/auth/twitter/callback' => 'oauth',
        'GET {slug}/coupencode/get' => 'storefront',
        'POST {slug}/coupencode/request/store' => 'storefront',
        'GET {slug}/product-catelog-list' => 'storefront',
        'GET {slug}/product-compare-list' => 'storefront',
        'GET {slug}/wholesale_price/{id}' => 'storefront',
        'GET {storeSlug?}/customerpayment/{id}' => 'owner-exemption:S12-payment-by-link-and-emailed-order-link',
        'GET {storeSlug?}/donation-success' => 'storefront',
        'DELETE {storeSlug?}/donation-telegram' => 'storefront',
        'GET {storeSlug?}/donation-telegram' => 'storefront',
        'OPTIONS {storeSlug?}/donation-telegram' => 'storefront',
        'PATCH {storeSlug?}/donation-telegram' => 'storefront',
        'POST {storeSlug?}/donation-telegram' => 'storefront',
        'PUT {storeSlug?}/donation-telegram' => 'storefront',
        'DELETE {storeSlug?}/donation-whatsapp' => 'storefront',
        'GET {storeSlug?}/donation-whatsapp' => 'storefront',
        'OPTIONS {storeSlug?}/donation-whatsapp' => 'storefront',
        'PATCH {storeSlug?}/donation-whatsapp' => 'storefront',
        'POST {storeSlug?}/donation-whatsapp' => 'storefront',
        'PUT {storeSlug?}/donation-whatsapp' => 'storefront',
        'GET {storeSlug?}/ticket-success' => 'storefront',
        'DELETE {storeSlug?}/ticket-telegram' => 'storefront',
        'GET {storeSlug?}/ticket-telegram' => 'payment-callback',
        'OPTIONS {storeSlug?}/ticket-telegram' => 'storefront',
        'PATCH {storeSlug?}/ticket-telegram' => 'storefront',
        'POST {storeSlug?}/ticket-telegram' => 'storefront',
        'PUT {storeSlug?}/ticket-telegram' => 'storefront',
        'DELETE {storeSlug?}/ticket-whatsapp' => 'storefront',
        'GET {storeSlug?}/ticket-whatsapp' => 'payment-callback',
        'OPTIONS {storeSlug?}/ticket-whatsapp' => 'storefront',
        'PATCH {storeSlug?}/ticket-whatsapp' => 'storefront',
        'POST {storeSlug?}/ticket-whatsapp' => 'storefront',
        'PUT {storeSlug?}/ticket-whatsapp' => 'storefront',
        'GET {storeSlug}/auction-order-list' => 'storefront',
        'GET {storeSlug}/auction-order/{id}' => 'owner-exemption:S12-payment-by-link-and-emailed-order-link',
        'GET {storeSlug}/auction-product/{product_slug}' => 'storefront',
        'POST {storeSlug}/boost-sales-cart' => 'storefront',
        'POST {storeSlug}/boost-sales-price' => 'guarded:ModuleStorefrontInputGuard',
        'POST {storeSlug}/checkout-cart' => 'storefront',
        'GET {storeSlug}/coupons' => 'storefront',
        'GET {storeSlug}/customer-donation-create' => 'storefront',
        'POST {storeSlug}/customer-donation-store' => 'storefront',
        'POST {storeSlug}/donation-get-massage' => 'storefront',
        'POST {storeSlug}/frequently_product_cart' => 'storefront',
        'POST {storeSlug}/frequently_product_price' => 'guarded:ModuleStorefrontInputGuard',
        'POST {storeSlug}/get-donation-amount' => 'storefront',
        'DELETE {storeSlug}/get-donation-payment-aamarpay' => 'payment-callback',
        'GET {storeSlug}/get-donation-payment-aamarpay' => 'payment-callback',
        'OPTIONS {storeSlug}/get-donation-payment-aamarpay' => 'payment-callback',
        'PATCH {storeSlug}/get-donation-payment-aamarpay' => 'payment-callback',
        'POST {storeSlug}/get-donation-payment-aamarpay' => 'payment-callback',
        'PUT {storeSlug}/get-donation-payment-aamarpay' => 'payment-callback',
        'DELETE {storeSlug}/get-donation-payment-iyzipay' => 'payment-callback',
        'GET {storeSlug}/get-donation-payment-iyzipay' => 'payment-callback',
        'OPTIONS {storeSlug}/get-donation-payment-iyzipay' => 'payment-callback',
        'PATCH {storeSlug}/get-donation-payment-iyzipay' => 'payment-callback',
        'POST {storeSlug}/get-donation-payment-iyzipay' => 'payment-callback',
        'PUT {storeSlug}/get-donation-payment-iyzipay' => 'payment-callback',
        'DELETE {storeSlug}/get-donation-payment-midtrans' => 'payment-callback',
        'GET {storeSlug}/get-donation-payment-midtrans' => 'payment-callback',
        'OPTIONS {storeSlug}/get-donation-payment-midtrans' => 'payment-callback',
        'PATCH {storeSlug}/get-donation-payment-midtrans' => 'payment-callback',
        'POST {storeSlug}/get-donation-payment-midtrans' => 'payment-callback',
        'PUT {storeSlug}/get-donation-payment-midtrans' => 'payment-callback',
        'DELETE {storeSlug}/get-donation-payment-paytm' => 'payment-callback',
        'GET {storeSlug}/get-donation-payment-paytm' => 'payment-callback',
        'OPTIONS {storeSlug}/get-donation-payment-paytm' => 'payment-callback',
        'PATCH {storeSlug}/get-donation-payment-paytm' => 'payment-callback',
        'POST {storeSlug}/get-donation-payment-paytm' => 'payment-callback',
        'PUT {storeSlug}/get-donation-payment-paytm' => 'payment-callback',
        'DELETE {storeSlug}/get-ticket-payment-aamarpay' => 'payment-callback',
        'GET {storeSlug}/get-ticket-payment-aamarpay' => 'payment-callback',
        'OPTIONS {storeSlug}/get-ticket-payment-aamarpay' => 'payment-callback',
        'PATCH {storeSlug}/get-ticket-payment-aamarpay' => 'payment-callback',
        'POST {storeSlug}/get-ticket-payment-aamarpay' => 'payment-callback',
        'PUT {storeSlug}/get-ticket-payment-aamarpay' => 'payment-callback',
        'DELETE {storeSlug}/get-ticket-payment-midtrans' => 'payment-callback',
        'GET {storeSlug}/get-ticket-payment-midtrans' => 'payment-callback',
        'OPTIONS {storeSlug}/get-ticket-payment-midtrans' => 'payment-callback',
        'PATCH {storeSlug}/get-ticket-payment-midtrans' => 'payment-callback',
        'POST {storeSlug}/get-ticket-payment-midtrans' => 'payment-callback',
        'PUT {storeSlug}/get-ticket-payment-midtrans' => 'payment-callback',
        'DELETE {storeSlug}/get-ticket-payment-paytm' => 'payment-callback',
        'GET {storeSlug}/get-ticket-payment-paytm' => 'payment-callback',
        'OPTIONS {storeSlug}/get-ticket-payment-paytm' => 'payment-callback',
        'PATCH {storeSlug}/get-ticket-payment-paytm' => 'payment-callback',
        'POST {storeSlug}/get-ticket-payment-paytm' => 'payment-callback',
        'PUT {storeSlug}/get-ticket-payment-paytm' => 'payment-callback',
        'POST {storeSlug}/lottery-form-data' => 'storefront',
        'GET {storeSlug}/lottery-form/{product_slug}' => 'storefront',
        'GET {storeSlug}/lottery-product/{product_slug}' => 'storefront',
        'POST {storeSlug}/make-payment' => 'storefront',
        'POST {storeSlug}/manage-deposit' => 'storefront',
        'GET {storeSlug}/market' => 'storefront',
        'GET {storeSlug}/on-page-checkout' => 'storefront',
        'GET {storeSlug}/place-bid/{product_slug}' => 'storefront',
        'GET {storeSlug}/preordersetting/out-of-stock-products' => 'storefront',
        'POST {storeSlug}/product-bid' => 'storefront',
        'POST {storeSlug}/product-enquiry' => 'storefront',
        'GET {storeSlug}/product-quick-view/{product_slug}' => 'storefront',
        'POST {storeSlug}/product-review' => 'guarded:ModuleStorefrontInputGuard',
        'GET {storeSlug}/product-review/{product_slug}' => 'storefront',
        'GET {storeSlug}/product_compare/{product_slug}' => 'storefront',
        'DELETE {storeSlug}/product_compare_remove/{id}' => 'storefront',
        'GET {storeSlug}/product_compare_remove/{id}' => 'storefront',
        'OPTIONS {storeSlug}/product_compare_remove/{id}' => 'storefront',
        'PATCH {storeSlug}/product_compare_remove/{id}' => 'storefront',
        'POST {storeSlug}/product_compare_remove/{id}' => 'storefront',
        'PUT {storeSlug}/product_compare_remove/{id}' => 'storefront',
        'GET {storeSlug}/product_pdf/{product_slug}' => 'storefront',
        'GET {storeSlug}/product_review/{id}' => 'storefront',
        'POST {storeSlug}/refund-lottery-form-data' => 'storefront',
        'GET {storeSlug}/refund-lottery-form/{product_slug}' => 'storefront',
        'POST {storeSlug}/spamprevent' => 'guarded:ModuleStorefrontInputGuard',
        'GET {storeSlug}/store-donation-payment' => 'payment-callback',
        'DELETE {storeSlug}/store-donation-payment-authorized' => 'payment-callback',
        'GET {storeSlug}/store-donation-payment-authorized' => 'payment-callback',
        'OPTIONS {storeSlug}/store-donation-payment-authorized' => 'payment-callback',
        'PATCH {storeSlug}/store-donation-payment-authorized' => 'payment-callback',
        'POST {storeSlug}/store-donation-payment-authorized' => 'payment-callback',
        'PUT {storeSlug}/store-donation-payment-authorized' => 'payment-callback',
        'DELETE {storeSlug}/store-donation-payment-khalti' => 'payment-callback',
        'GET {storeSlug}/store-donation-payment-khalti' => 'payment-callback',
        'OPTIONS {storeSlug}/store-donation-payment-khalti' => 'payment-callback',
        'PATCH {storeSlug}/store-donation-payment-khalti' => 'payment-callback',
        'POST {storeSlug}/store-donation-payment-khalti' => 'payment-callback',
        'PUT {storeSlug}/store-donation-payment-khalti' => 'payment-callback',
        'GET {storeSlug}/store-lottery-payment' => 'payment-callback',
        'DELETE {storeSlug}/store-ticket-payment-authorized' => 'payment-callback',
        'GET {storeSlug}/store-ticket-payment-authorized' => 'payment-callback',
        'OPTIONS {storeSlug}/store-ticket-payment-authorized' => 'payment-callback',
        'PATCH {storeSlug}/store-ticket-payment-authorized' => 'payment-callback',
        'POST {storeSlug}/store-ticket-payment-authorized' => 'payment-callback',
        'PUT {storeSlug}/store-ticket-payment-authorized' => 'payment-callback',
        'DELETE {storeSlug}/store-ticket-payment-khalti' => 'payment-callback',
        'GET {storeSlug}/store-ticket-payment-khalti' => 'payment-callback',
        'OPTIONS {storeSlug}/store-ticket-payment-khalti' => 'payment-callback',
        'PATCH {storeSlug}/store-ticket-payment-khalti' => 'payment-callback',
        'POST {storeSlug}/store-ticket-payment-khalti' => 'payment-callback',
        'PUT {storeSlug}/store-ticket-payment-khalti' => 'payment-callback',
        'POST {storeSlug}/ticket-get-massage' => 'storefront',
        'GET {storeslug}/csvExport/{id}' => 'storefront',
    ];

    /**
     * ROUTES WHOSE HANDLER WRITES `stores.slug` -- THE STOREFRONT'S PUBLIC IDENTITY -- FROM A REQUEST KEY.
     * `METHOD uri` => the request key the handler reads.
     *
     * P1-SEC-99 (writer limb). `Store::slugIsReserved()` has three callers in the application --
     * `User::slugs()` (mint, suffixes), `AppSettingController::ThemeSettings()` and the Flutter store-settings
     * update in `Api\DashboardController` (both refuse) -- and a FOURTH writer consults none of them:
     * `Workdo\Marketing\app\Http\Controllers\StoreController::updatedata()` assigns `$request->slug`
     * after a uniqueness count and nothing else. Measured, not inferred: a merchant with the Marketing
     * entitlement and `Update Store Data` took `platform` on their own store through that screen, which
     * `Store::RESERVED_SLUGS` exists to prevent (`routes/customer.php` would then serve THEIR customer
     * login and registration at `/platform/login` and `/platform/register`), and wrote `../../etc/passwd`
     * into the same column. The controller is vendored and not edited, so the rule is host-side, the way
     * P1-SEC-95 closed the OWNERSHIP half of this same route.
     *
     * EVERY METHOD IS LISTED BECAUSE THE ROUTE IS `Route::any`. The screen's own form posts PUT; POST and
     * GET reach the same handler, and `$request->input()` reads the query string, so a rule keyed on one
     * verb is not a rule. Asserted in tests/Feature/Security/MarketingStoreSlugWriteRuleTest.
     *
     * WHAT IT REFUSES is in ModuleAdministrativeRouteGuard::mayWriteStoreSlug(): a reserved slug, a value
     * that is not a single path segment, and an absent or empty one (the handler assigns unconditionally
     * once its uniqueness count passes, and no row holds the empty slug -- on SQLite that is a 500, and on
     * this application's MySQL connection, which sets `strict => false`, the same UPDATE is COERCED to `''`,
     * i.e. the storefront identity is blanked. MEASURED on MariaDB 10.11.14 by
     * `tests/Support/Security/bin/verify-store-slug-nullability-on-mysql.php`, 8 checks / 0 failed, with the
     * strict-mode refusal as the control; a single-row INSERT of the same NULL raises instead, so the four
     * CREATE writers cannot blank it this way and only a rename door could). It does NOT impose a character grammar:
     * that would decide the public identity space and is P1-SEC-99's open, owner-facing limb.
     *
     * @var array<string,string>
     */
    public const STORE_SLUG_WRITERS = [
        'DELETE marketing/Store/update/{id}' => 'slug',
        'GET marketing/Store/update/{id}' => 'slug',
        'OPTIONS marketing/Store/update/{id}' => 'slug',
        'PATCH marketing/Store/update/{id}' => 'slug',
        'POST marketing/Store/update/{id}' => 'slug',
        'PUT marketing/Store/update/{id}' => 'slug',
    ];

    /** @var array<string,array<string,string>>|null uri => [METHOD => rule], built once per process */
    private static ?array $byUri = null;

    /** @var array<string,array<string,string>>|null uri => [METHOD => request key], built once per process */
    private static ?array $slugWritersByUri = null;

    public static function administrativeRule(string $method, string $uri): ?string
    {
        if (self::$byUri === null) {
            self::$byUri = [];

            foreach (self::ADMINISTRATIVE as $key => $rule) {
                [$verb, $path] = explode(' ', $key, 2);
                self::$byUri[$path][$verb] = $rule;
            }
        }

        $method = strtoupper($method);

        return self::$byUri[$uri][$method === 'HEAD' ? 'GET' : $method] ?? null;
    }

    /** The request key that becomes `stores.slug` on this route, or null when the route writes no slug. */
    public static function storeSlugWriterKey(string $method, string $uri): ?string
    {
        if (self::$slugWritersByUri === null) {
            self::$slugWritersByUri = [];

            foreach (self::STORE_SLUG_WRITERS as $key => $requestKey) {
                [$verb, $path] = explode(' ', $key, 2);
                self::$slugWritersByUri[$path][$verb] = $requestKey;
            }
        }

        $method = strtoupper($method);

        return self::$slugWritersByUri[$uri][$method === 'HEAD' ? 'GET' : $method] ?? null;
    }
}
