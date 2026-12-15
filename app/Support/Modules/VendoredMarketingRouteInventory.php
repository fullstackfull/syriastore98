<?php

namespace App\Support\Modules;

/**
 * P05-09 -- THE AUTHENTICATED-ROUTE INVENTORY OF THE THREE VENDORED MARKETING MODULES.
 * ====================================================================================
 *
 * `App\Support\ModuleRouteManifest` classifies module routes that carry NO authentication, and the
 * census that drives it (`RouteCensusGateTest`) skips the rest -- `unclassified()` returns early on
 * `$row['authenticated']`. So Marketing's 62 authenticated routes had never been read, and the
 * P05-09 traceability row carried that as an open residual together with two unexecuted leads
 * (`P1-SEC-69`, `P1-SEC-76`).
 *
 * This is the other half: one DISPOSITION per HANDLER for every route of `Campaigns`, `Marketing`
 * and `BoostSales`, authenticated or not.
 *
 * ---------------------------------------------------------------------------------------------
 *  THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE, ON BOTH AXES
 * ---------------------------------------------------------------------------------------------
 *
 * The project has paid twice for the opposite: a concatenation census keyed on `'literal' . $var`
 * reported ONE dynamic raw-SQL site where there were fifteen, and a route-coverage gate keyed on
 * one spelling of a path reported thirteen undriven routes where there were none. So:
 *
 *   WHAT COUNTS AS SAFE. A handler is accounted for only by appearing in `HANDLERS` below, with a
 *   disposition from `DISPOSITIONS`. A handler that is not there is UNACCOUNTED FOR, and
 *   `VendoredMarketingRouteInventoryTest` fails the build on it. Nothing is inferred from the
 *   middleware, the uri, the verb or the method name -- in particular `auth` is NOT a disposition:
 *   it admits every signed-in user of every tenant, which is the defect in most of this set.
 *
 *   HOW A ROUTE IS RECOGNISED. From the BOOTED route table (`route-census.php`, every module loaded
 *   through the production loader), keyed on `$route->getActionName()`. Not from reading route
 *   files: a later declaration replaces an earlier one for the same method+URI and silently drops
 *   the earlier middleware, so a file-reading census credits middleware that is not there. The key
 *   is the action and not the uri, so a module update that adds a verb or renames a path to an
 *   already-read handler is credited, while a NEW handler is unaccounted for by default.
 *
 * `ROUTED` is asserted against that table in both directions, so a module update that adds or
 * removes a route is a red build rather than a silent change in what this file claims to cover.
 *
 * ---------------------------------------------------------------------------------------------
 *  WHAT THE INVENTORY FOUND
 * ---------------------------------------------------------------------------------------------
 *
 * Measured 2026-12-02 on the booted table (the per-module figures are `ROUTED` below, and are not
 * restated here because only the asserted copy is safe): **Campaigns and BoostSales carry NO
 * route-level authentication at all** and are authenticated HOST-SIDE instead --
 * `ModuleAdministrativeRouteGuard` requires an `auth('web')` user for every key in
 * `ModuleRouteManifest::ADMINISTRATIVE` -- and every one of their routes is already in one of the
 * two manifest tables. **So the P05-09 row's "the authenticated ones" named Marketing's alone**, and
 * Marketing's were the gap: 32 of its 76 routes, reaching 16 handlers, were in neither table, all 32
 * authenticated.
 *
 * FIVE of those 16 handlers -- ten of the 32 routes -- were writers that took their target store
 * from the request (`P1-SEC-95`), and one list printed a public visitor's text as markup
 * (`P1-SEC-96`). Both are closed host-side and read `guarded` / `principal` below. The other eleven
 * handlers are `principal`, `storefront`, `inert` or the single `residual`, each read and each
 * named; `platform` and `operator` belong to Campaigns.
 *
 * TWO CLAIMS IN THE P05-09 ROW ARE REFINED RATHER THAN CONFIRMED, and the refinement is the point:
 *
 *   "none of BoostSales' 11 routes carries the plan check" -- true, and not an exposure, for the
 *   reason `PLAN_UNCHECKED` gives: almost all of them are `inert`.
 *
 *   "45 of Campaigns' 81 sit outside its gated group" -- true, and every one of them is a
 *   payment-gateway leg or a public landing-page read, so the plan check's absence there is the
 *   classification and not an oversight. `PLAN_UNCHECKED` carries the reason per module, and the
 *   counts there are asserted against the booted table rather than restated here.
 */
final class VendoredMarketingRouteInventory
{
    /** The three modules the P05-09 row names. */
    public const MODULES = ['BoostSales', 'Campaigns', 'Marketing'];

    /**
     * Routes per module in the booted table, and how many carry a ROUTE-LEVEL authentication
     * middleware. Asserted in both directions: a module update that changes either is a red build.
     *
     * @var array<string,array{routed:int,route_authenticated:int}>
     */
    public const ROUTED = [
        'BoostSales' => ['routed' => 11, 'route_authenticated' => 0],
        'Campaigns' => ['routed' => 81, 'route_authenticated' => 0],
        'Marketing' => ['routed' => 76, 'route_authenticated' => 62],
    ];

    /**
     * The disposition vocabulary. Every one is a statement about rows, made by reading the handler.
     *
     *   principal   every row the handler reads or writes is keyed on a value derived from the
     *               AUTHENTICATED PRINCIPAL -- `getCurrentStore()`, `creatorId()`,
     *               `$user->current_store`, `Auth::id()` -- and never from request input alone.
     *   guarded     the handler takes its target from request input and a FIRST-PARTY rule supplies
     *               the predicate. The note names the rule, and the test checks the rule is really
     *               on every route of that handler.
     *   storefront  bound to the public `{slug}`/`{storeSlug}`: reachable without a login by
     *               design, acting inside the tenant the slug resolves to. A classification, not a
     *               clean bill -- the same wording `ModuleRouteManifest` uses.
     *   inert       no body, or a view with no row lookup. Nothing to isolate.
     *   platform    reads PLATFORM-WIDE rows on purpose (operator-set placement pricing, plan
     *               coupons). The note says which, because "it is meant to be global" is the
     *               sentence a leak hides behind.
     *   operator    the platform operator only -- the handler's own `type == 'super admin'` test or
     *               the manifest's `operator` rule.
     *   dead        the route points at a method the controller does not define, so the route
     *               throws, AND the missing method is the only thing standing between the caller
     *               and the row. Listed, never omitted: a disposition must not depend on a method
     *               staying absent.
     *
     *               THE AXIS IS THE CONTROL, NOT THE HANDLER, and an independent review was right
     *               that the published `dead` count reads as the second. **NINE routes of these
     *               three modules point at an absent method** (verified by source: Campaigns'
     *               `CampaignsController` defines no `destroy`, `show`, `edit` or `update` -- five
     *               routes -- and Marketing's `AppointmentController` defines no `show`, `edit` or
     *               `update` -- four more). Only the five are filed `dead`: the four appointment
     *               routes carry `store-row:appointment_deatails:appointment`, so a rule refuses a
     *               foreign caller BEFORE the absent method is reached, and filing them by the
     *               weaker fact would hide the control that is actually there. Each of those four
     *               names the absent method in its own note. If the module ever defines them, the
     *               rule is already in place -- which is exactly why a disposition must not rest on
     *               a method staying absent.
     *   residual    READ, and the target is not principal-derived and nothing here guards it. The
     *               note carries the reason and the owner. This is the only disposition that is an
     *               open item, and the test prints them.
     */
    public const DISPOSITIONS = ['principal', 'guarded', 'storefront', 'inert', 'platform', 'operator', 'dead', 'residual'];

    /**
     * `Controller@method` => [disposition, note].
     *
     * The key is the action name exactly as `$route->getActionName()` reports it, which is what the
     * booted table is keyed on.
     *
     * @var array<string,array{0:string,1:string}>
     */
    public const HANDLERS = [
        // ---- BoostSales -------------------------------------------------------------------------
        // The upsell popup. Its resource controller is a scaffold: four methods render a view with
        // no row lookup and three have empty bodies, which is why no plan check on them is not an
        // exposure (PLAN_UNCHECKED).
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@index' => ['inert', 'reads and writes NOTHING. It returns `view(\'boostsales::index\')` and that namespace DOES NOT EXIST -- the provider registers `boost-sales` -- so the route throws rather than rendering (measured). `inert` is still the disposition, because the axis this inventory is on is rows, and no row is touched either way'],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@create' => ['inert', 'as index(): the `boostsales` view namespace does not exist (the provider registers `boost-sales`), so it throws; no row is read or written'],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@show' => ['inert', 'the {boostsale} parameter is not read at all; it returns a view in the non-existent `boostsales` namespace and therefore throws'],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@edit' => ['inert', 'the {boostsale} parameter is not read at all; it returns a view in the non-existent `boostsales` namespace and therefore throws'],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@store' => ['inert', 'the resource scaffold: the method body is empty, so the route writes nothing and reads nothing'],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@update' => ['inert', 'the resource scaffold: the method body is empty, so the {boostsale} parameter is never used'],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@destroy' => ['inert', 'the resource scaffold: the method body is empty, so the {boostsale} parameter is never used'],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@boostSalesSettings' => ['guarded', "settings:store -- the module's only real writer; it takes every posted name into `settings` for the caller's own store, and StoreSettingsAccess decides who may and refuses a restricted name"],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@product_cartlist' => ['storefront', 'the shopper cart endpoint behind {storeSlug}; ModuleCartWriteGuard owns the cart write'],
        'Workdo\BoostSales\app\Http\Controllers\BoostSalesController@product_price' => ['guarded', "guarded:ModuleStorefrontInputGuard -- P1-SEC-102, AND THIS ENTRY READ `storefront` UNTIL IT WAS DRIVEN. The disposition was taken from the slug prefix rather than from the body: `storefront` in this vocabulary means acting INSIDE the tenant the slug resolves to, and this handler opens Product::find on the body's product_id with no predicate (Product is absent from scoped_models, so StoreScope adds none for anybody) and RETURNS that product's sale_price in the subtotal. Measured anonymously through store A's slug: a store-B product with status 0 came back as subtotal 777, and an id no product has came back HTTP 500 -- a cross-tenant read of unpublished pricing, an enumeration oracle over the whole table, and an anonymous 500, with no credential at all. Now gated: a product_id that is present must belong to a store the slug matches, for every principal including the operator. Executed in tests/Feature/Security/StorefrontPriceQuoteTenantScopeTest (the twin, FrequentlyProduct's identical handler, is covered by the same rule)"],

        // ---- Campaigns: the merchant's own placement screens ------------------------------------
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@index' => ['principal', 'the list query is TenantScopedCampaignsData (bound over the module class, P1-SEC-69) and the filter lists come from CampaignsTenantFilterScope; both key on UserPolicy::merchantTenantRoot()'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@create' => ['principal', "the form's store and product lists come from CampaignsTenantFilterScope, a view composer over campaigns::create (P1-SEC-69 b)"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@store' => ['principal', "starts a payment and writes no campaign; its overlap check reads Campaigns::where('created_by', Auth::user()->creatorId())"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@paymentSuccess' => ['guarded', 'guarded:CampaignIntentOwnershipGuard -- the gateway-return handler, and the place a campaign is actually written; it took the store and product from a caller-supplied blob (P1-SEC-69 c)'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@campaignsEnable' => ['guarded', "owner:campaign -- the body key `id` must name an APPROVED campaign of the caller's tenant"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@productAnalytics' => ['guarded', "owner:campaign-route -- the route's {id} must name a campaign of the caller's tenant"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@productData' => ['guarded', "tenant-store:store_id -- the AJAX product reader took its store from the POST body and answered a principal rooted at the operator with the OPERATOR's products (P1-SEC-69 b)"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@campaignsCost' => ['guarded', 'guarded:CampaignsCostOwnershipGuard -- it deletes and updates cost_settings rows by a comma list of ids'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@costData' => ['platform', "reads the operator's placement price band (cost_settings by day range) for the campaign form; the prices are platform-wide by design -- campaignsSetup, which writes them, is operator-only"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@applyCouponPromote' => ['platform', 'validates a platform PlanCoupon code; the same platform-wide coupon table the plan checkout uses, and no tenant row is read or written'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@campaignsSetup' => ['operator', "the handler's own `type == 'super admin'` test; it renders the placement-price screen"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@viewCampaigns' => ['operator', "the operator's approval screen; manifest rule `operator`"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@ChangeStatus' => ['operator', "the operator's approve/decline writer; manifest rule `operator`"],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@destroy' => ['dead', 'the resource route is registered and CampaignsController defines no destroy(): the route throws. This is the P05-09 usability finding ("a merchant cannot edit or delete a campaign")'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@show' => ['dead', 'no show() on the controller'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@edit' => ['dead', 'no edit() on the controller'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignsController@update' => ['dead', 'no update() on the controller'],

        // ---- Campaigns: the operator's placement-price screens ---------------------------------
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@index' => ['operator', 'manifest rule `operator`'],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@create' => ['operator', 'manifest rule `operator`'],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@store' => ['operator', 'manifest rule `operator`'],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@show' => ['operator', 'manifest rule `operator`'],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@edit' => ['operator', 'manifest rule `operator`'],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@update' => ['operator', 'manifest rule `operator`'],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@destroy' => ['operator', 'manifest rule `operator`'],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@campaginSorting' => ['storefront', "the platform landing page's campaign strip: approved, in-window placements only (campaigns.status = 1 between start and end). A public read of data the operator approved for publication"],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@share' => ['storefront', 'getStore($slug) and a share view: a public read by slug'],
        'Workdo\Campaigns\app\Http\Controllers\settingmenuController@contactData' => ['inert', 'returns a view; the {id} is not read'],

        // ---- Campaigns: the seven payment-gateway handlers --------------------------------------
        // Each is registered on six verbs; the GET of each is classified `payment-callback` in
        // ModuleRouteManifest::ANONYMOUS_BY_DESIGN, because a gateway return must stay reachable in
        // the shape the gateway sends it. The campaign itself is written by paymentSuccess above,
        // which CampaignIntentOwnershipGuard owns.
        'Workdo\Campaigns\app\Http\Controllers\CampaignPaymentController@create' => ['storefront', 'a gateway redirect/return leg (DPO); the write is paymentSuccess, which is guarded'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignPaymentController@pay' => ['storefront', 'a gateway redirect/return leg (PayU)'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignPaymentController@payBraintree' => ['storefront', 'a gateway redirect/return leg (Braintree)'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignPaymentController@storePayWithDPO' => ['storefront', 'a gateway redirect/return leg (DPO)'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignPaymentController@storeGetDPOStatus' => ['storefront', 'a gateway status callback (DPO)'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignPaymentController@CampaignPayWithPowertranz' => ['storefront', 'a gateway redirect/return leg (Powertranz)'],
        'Workdo\Campaigns\app\Http\Controllers\CampaignPaymentController@campaignsGetPowertranzStatus' => ['storefront', 'a gateway status callback (Powertranz)'],

        // ---- Marketing: the business-card screens (StoreController) -----------------------------
        'Workdo\Marketing\app\Http\Controllers\StoreController@index' => ['principal', 'getStoreById(getCurrentStore()) and the card blocks by that store id'],
        'Workdo\Marketing\app\Http\Controllers\StoreController@storedata' => ['principal', 'writes theme_color and card_theme onto getStoreById(getCurrentStore()); the route {id} is NOT read, which is why it needs no rule'],
        'Workdo\Marketing\app\Http\Controllers\StoreController@updateData' => ['guarded', "store-row:stores:id -- it writes the host `stores` row named by the route {id} (name, slug, industry, description, logo, banner) and its own ownership test, Store::where('id', \$store->id)->count(), can never be false (P1-SEC-95)"],
        'Workdo\Marketing\app\Http\Controllers\StoreController@blocksetting' => ['guarded', 'store-row:stores:id -- it creates or updates nine card-block rows keyed on the route {id}, with created_by read off that store (P1-SEC-95)'],
        'Workdo\Marketing\app\Http\Controllers\StoreController@destroyGallery' => ['guarded', "tenant-store:store_id -- Gallery::where('store_id', \$request->store_id) straight from the POST body (P1-SEC-95)"],
        'Workdo\Marketing\app\Http\Controllers\StoreController@savePWA' => ['guarded', 'store-row:stores:id -- it interpolates the route {id} into storage/uploads/theme_app/store_<id>/manifest.json (P1-SEC-95)'],
        'Workdo\Marketing\app\Http\Controllers\StoreController@saveCustomQrsetting' => ['guarded', "store-row:stores:id -- Storeqr::updateOrCreate(['store_id' => \$id], ...) from the route (P1-SEC-95)"],
        'Workdo\Marketing\app\Http\Controllers\StoreController@saveseo' => ['principal', "every write is Setting::updateOrCreate keyed on getCurrentStore(); the route {id} is accepted and not read"],
        'Workdo\Marketing\app\Http\Controllers\StoreController@saveCookiesetting' => ['principal', 'every write is Setting::updateOrCreate keyed on getCurrentStore(); the route {id} is accepted and not read'],
        'Workdo\Marketing\app\Http\Controllers\StoreController@domainsetting' => ['principal', 'every write is Setting::updateOrCreate keyed on getCurrentStore(); the route {id} is read into an unused variable. Also behind settings:global, so only a Manage Setting holder reaches it'],
        'Workdo\Marketing\app\Http\Controllers\StoreController@getcard' => ['storefront', 'the public business card by {slug}'],
        'Workdo\Marketing\app\Http\Controllers\StoreController@getVcardDownload' => ['storefront', 'the public vCard download by {slug}'],
        'Workdo\Marketing\app\Http\Controllers\StoreController@cardpdf' => ['storefront', "a PDF of the same public card, by getStore({slug}); it is behind `auth` only because the module declared it in the authenticated group, and it reads nothing the slug's own page does not already show"],
        'Workdo\Marketing\app\Http\Controllers\StoreController@cardCookieConsent' => ['residual', "P1-SEC-77 (d), THE OWNER'S AND ALREADY RECORDED: this is the vendored twin of the ip-api.com call that unserialize()s a plaintext HTTP response. The bytes are the remote host's or any on-path party's, and packages/workdo/ is not edited; the first-party copy was fixed and a census (UnserializeInAppNamesItsAllowedClassesTest) keeps app/ clean. AND THE FIRST FORM OF THIS NOTE WAS WRONG ABOUT THE SECOND HALF, which an independent review caught: it said the consent row \"is keyed on the posted {slug}'s own store, which is the storefront shape\". There is no slug in the ROUTE. `GET card_cookie_consent` carries `Authenticate` and `PlanModuleCheck:Marketing` (measured), and the handler resolves `Store::where('slug', \$request->slug)->first()` -- request-keyed, with `Store` absent from `scoped_models`, so no predicate at all -- and then appends a line to `uploads/sample/<that store's slug>.csv`. That is the P1-SEC-95 shape on an authenticated route: an entitled merchant can append to ANOTHER tenant's GDPR consent file by naming its slug, gated only on that store's own `is_gdpr_enabled` and `cookie_logging`. Recorded as `P1-SEC-97` and now CLOSED host-side: the rule keyed on a request SLUG did not exist, and does now -- `GET card_cookie_consent` carries `tenant-store-slug:slug`, so every `stores` row the slug matches must belong to the caller's own merchant tenant (a SET, because the collation can match several and the handler takes `->first()` of them). THE SPECULATIVE PATH-TRAVERSAL LEAD WAS MEASURED AND IS REAL, and is `P1-SEC-99`: `stores.slug` carries no character rule anywhere in the application, so a merchant who may only reach their OWN consent file could still point it outside `uploads/sample/` -- an ownership rule does not close that, and the same rule now refuses a slug that is not a single path segment, FOR EVERYBODY INCLUDING THE OPERATOR, before ownership is asked. The column half is not fixed here, so it is stated and not spelled out; measured alongside it, this handler is the ONLY site in app/ or packages/workdo/ that interpolates a store slug into a filesystem path. THIS ENTRY STAYS `residual` BECAUSE THE OTHER AXIS IS STILL OPEN: the `unserialize()` of the plaintext ip-api.com response is P1-SEC-77 (d) and the owner's, and dropping the disposition to `guarded` would take that off the printed residual list. The ownership half is asserted separately, by route, in VendoredMarketingRouteInventoryTest; executed in tests/Feature/Security/MarketingConsentLogOwnershipTest"],

        // ---- Marketing: contacts (P1-SEC-84) ---------------------------------------------------
        'Workdo\Marketing\app\Http\Controllers\ContactController@index' => ['principal', "MarketingContactDataTable::query() reads where('created_by', creatorId())->where('store_id', \$user->current_store); the `contacts/store/show{id}` route's {id} is not read. Its name, email, phone and message cells are NOT in the DataTable's raw-column list, so yajra escapes them. (The spelling of that method with its call parens is deliberately avoided here: these notes are STRING LITERALS, which survive the comment stripping DataTableRawColumnsTest does with the tokenizer, and an empty-parens occurrence failed that census from this file.)"],
        'Workdo\Marketing\app\Http\Controllers\ContactController@store' => ['storefront', "the public contact form behind marketing/contacts/store/{slug}; it writes a marketing_contacts row into the store the posted slug+id pair resolves to -- anonymous by design, and the merchant's list escapes every cell of it"],
        'Workdo\Marketing\app\Http\Controllers\ContactController@edit' => ['guarded', 'store-row:marketing_contacts:id (P1-SEC-84)'],
        'Workdo\Marketing\app\Http\Controllers\ContactController@update' => ['guarded', 'store-row:marketing_contacts:id (P1-SEC-84)'],
        'Workdo\Marketing\app\Http\Controllers\ContactController@destroy' => ['guarded', 'store-row:marketing_contacts:id (P1-SEC-84)'],
        'Workdo\Marketing\app\Http\Controllers\ContactController@add_note' => ['guarded', 'store-row:marketing_contacts:id (P1-SEC-84)'],
        'Workdo\Marketing\app\Http\Controllers\ContactController@note_store' => ['guarded', 'store-row:marketing_contacts:id (P1-SEC-84)'],

        // ---- Marketing: appointments (P1-SEC-87, P1-SEC-96) ------------------------------------
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@index' => ['principal', "the calendar JSON and the list both read where('store_id', \$user->current_store)->where('created_by', creatorId()); the list's own query (AppointmentDataTable) keys on current_store and the caller's id. Its `name` cell was raw and is now escaped by App\\DataTables\\SafeMarketingAppointmentData (P1-SEC-96)"],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@create' => ['inert', 'the method body is empty, so GET appointments/create renders nothing and touches no row'],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@store' => ['storefront', "the public booking form behind appoinments/store/{slug}; the authenticated `POST appointments` reaches the SAME handler and can do nothing an anonymous visitor cannot already do, so it is not an escalation. It validates nothing, which is why its `name` reaching a raw list cell was P1-SEC-96"],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@edit' => ['guarded', 'store-row:appointment_deatails:appointment (P1-SEC-87); the controller defines no edit(), and the rule is listed anyway because it must not depend on a method staying absent'],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@show' => ['guarded', 'store-row:appointment_deatails:appointment (P1-SEC-87); no show() on the controller, same reason'],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@update' => ['guarded', 'store-row:appointment_deatails:appointment (P1-SEC-87); no update() on the controller, same reason'],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@destroy' => ['guarded', 'store-row:appointment_deatails:{id,appointment} (P1-SEC-87)'],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@add_note' => ['guarded', 'store-row:appointment_deatails:id (P1-SEC-87)'],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@note_store' => ['guarded', 'store-row:appointment_deatails:id (P1-SEC-87)'],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@getAppointmentDetails' => ['guarded', 'store-row:appointment_deatails:id (P1-SEC-87) -- it carried no check of any kind, not even a permission, and rendered the booker\'s name and contact details'],
        'Workdo\Marketing\app\Http\Controllers\AppointmentController@get_appointment_data' => ['principal', "its \$request->id is used as a STORE id and is ANDed with where('created_by', creatorId()) in both branches, so a caller naming another tenant's store gets an empty set. `\$objUser->current_business` is not a column on `users`, so the else branch runs and scoping holds through created_by; what is lost is the per-store narrowing (an interface defect, recorded at the manifest's appointment block, not a tenant leak)"],
    ];

    /**
     * THE ROUTES `HANDLERS` CANNOT HOLD: THE ONES WHOSE HANDLER IS A **CLOSURE**.  Added 2026-12-05.
     *
     * `classify()` takes a route for one of these modules when the census says `module`, and the
     * census derives that from `^Workdo\<Module>\` in the ACTION NAME. A closure's action name is the
     * bare string `Closure`, so a route a module declares with one reads as a HOST route: it is in
     * neither this inventory nor `RouteCensusGateTest`'s module set, and all three are authenticated,
     * so `unclassified()` skipped them as well. **This is the census-failure class CLAUDE.md §3
     * names, arriving on the spelling nobody thought of, which is "no spelling"** -- and it is why
     * the `0 unaccounted for` row was true of 168 routes while these three modules route 171.
     *
     * RECOGNISED BY THE FILE THE CLOSURE IS DEFINED IN (`action_file`, new in `route-census.php`),
     * which is exact: a module cannot be renamed into or out of coverage without the path moving.
     * KEYED ON `METHOD uri`, because a closure has no method name to key on -- and the uri IS a
     * closure's identity, since there is nothing else about it to cite. NOT on a line number: an
     * absolute line citation goes stale on any insertion above it, which this repository has paid
     * for repeatedly.
     *
     * SEPARATE FROM `HANDLERS` AND FROM `ROUTED` ON PURPOSE. Folding these three into the published
     * per-module counts would move figures two documents quote, for a change that ADDS coverage
     * rather than correcting any of them; CLAUDE.md's rule is that a census wanting a new named row
     * gets a new row. `ROUTED` therefore remains "routes reaching a controller action", which is
     * what it has always measured, and this is the second table.
     *
     * WHAT THEY ARE, MEASURED (one request each, with the guards flushed between, because Laravel's
     * `RequestGuard` memoises its user for the lifetime of the test application and a second request
     * in the same test answers for the FIRST caller -- which is how a first reading of these three
     * appeared to serve one merchant's row to a customer, a driver AND an anonymous caller):
     *
     *   `GET api/v1/marketing`, `GET api/v1/boostsales`  `auth:sanctum`. Each answers with the
     *       CALLER'S OWN row -- a `users`, `customers` or `delivery_boys` record as JSON, whichever
     *       class the token belongs to -- and no other. `$hidden` already covers `password`,
     *       `remember_token`, `password_otp` and the 2FA secrets (P1-SEC-16, P1-PLT-08), so this is
     *       self-disclosure and not a tenancy defect. `principal`, and the note is the measurement.
     *   `GET api/campaigns`  `auth:api`, and **there is no `api` guard in this application**
     *       (CLAUDE.md: three session guards plus `sanctum`), so `AuthManager` throws and every
     *       caller including an anonymous one gets HTTP 500 before any handler code.
     *
     * A disposition must never rest on something staying broken -- the rule `dead` states for an
     * absent method -- so `api/campaigns` is filed on what it would do if the guard existed, with the
     * throw recorded in the note rather than used as the control.
     *
     * @var array<string,array{0:string,1:string,2:string}>  `METHOD uri` => [module, disposition, note]
     */
    public const CLOSURE_HANDLERS = [
        'GET api/campaigns' => ['Campaigns', 'principal', "the WorkDo module scaffold's api route: `Route::middleware('auth:api')->get('/campaigns', fn (Request \$r) => \$r->user())`. It would answer with the caller's own row and nothing else, which is why it is `principal` -- but TODAY every caller including an anonymous one gets HTTP 500, because this application defines no `api` guard and AuthManager throws before the closure runs. Measured with a merchant, a customer, a driver token and no token: four 500s, message `Auth guard [api] is not defined`. Recorded and not guarded: it discloses nothing, and the 500 is a denial"],
        'GET api/v1/boostsales' => ['BoostSales', 'principal', "the module scaffold's api route behind `auth:sanctum`, returning `\$request->user()`. Measured with the three tokenable classes separately: each gets ITS OWN row (`users`, `customers` or `delivery_boys`) and no other, with `password`, `remember_token`, `password_otp` and the 2FA secrets already hidden from serialisation. Self-disclosure, not a tenant leak. NOTE for whoever widens it: a sanctum token of ANY of the three classes is accepted here, because `CustomAuth`'s class-to-guard mapping is not on this route"],
        'GET api/v1/marketing' => ['Marketing', 'principal', "identical to BoostSales' (the same scaffold, the same `fn (Request \$request) => \$request->user()`), measured the same way and with the same answer: the caller's own row only. It is also the one route of these three modules that `DisabledModuleRouteGuard` cannot see -- that guard's `moduleOf()` reads the action namespace too -- so these endpoints stay reachable for an application the operator has switched off. Recorded there and here; it is a gap in that control's coverage, not in this inventory's"],
    ];

    /**
     * The closure routes these three modules declare, keyed as `CLOSURE_HANDLERS` is.
     *
     * PURE, and here rather than in the test for the reason `classify()` is: a second copy of a
     * scanner is the same hazard as a second copy of a figure.
     *
     * @param  array<int,array<string,mixed>>  $censusRows  `routes` from tests/Support/Security/bin/route-census.php
     * @return array<string,array<string,mixed>>
     */
    public static function closureRoutes(array $censusRows): array
    {
        $rows = [];

        foreach ($censusRows as $row) {
            $file = (string) ($row['action_file'] ?? '');

            if ($file === '' || ($row['action'] ?? null) !== 'Closure') {
                continue;
            }

            foreach (self::MODULES as $module) {
                // The module's own directory, with both separators, so the match cannot be satisfied
                // by a module whose name merely starts the same way (`Marketing` vs `MarketingX`).
                if (! str_contains(str_replace('\\', '/', $file), 'packages/workdo/' . $module . '/')) {
                    continue;
                }

                $rows[$row['method'] . ' ' . $row['uri']] = [
                    'module' => $module,
                    'uri' => $row['uri'],
                    'file' => $file,
                    'name' => $row['name'] ?? null,
                    'authenticated' => (bool) ($row['authenticated'] ?? false),
                    'middleware' => (array) ($row['middleware'] ?? []),
                ];
            }
        }

        return $rows;
    }

    /**
     * Why a module's routes carry no `PlanModuleCheck`, per module, with the count asserted.
     *
     * Required for any module whose plan-unchecked count is above zero, so that the P05-09 row's
     * bare "45 of Campaigns' 81" cannot sit in a document with nobody having dispositioned it.
     *
     * THE COUNT IS A FIELD AND THE PROSE DOES NOT REPEAT IT. A duplicated figure is only safe if
     * something checks it, and `VendoredMarketingRouteInventoryTest` checks this one against the
     * booted table in both directions; a number written again in the sentence beside it would not
     * be checked by anything.
     *
     * @var array<string,array{count:int,why:string}>
     */
    public const PLAN_UNCHECKED = [
        'BoostSales' => [
            'count' => 11,
            'why' => 'Every route of the module. Seven of the nine administrative routes are `inert`: four return a view in the `boostsales` namespace, WHICH DOES NOT EXIST (the provider registers `boost-sales`), so they throw -- a 500, not an empty screen, and the first form of this sentence said the latter -- and three have empty bodies. The one real writer is behind settings:store and writes only the caller\'s own store\'s settings, and the remaining two are storefront endpoints. Adding the check host-side would change a vendored module\'s ENTITLEMENT behaviour, which is an owner decision (D-N37) and not a containment: nothing a merchant without the entitlement can reach here acts on another tenant.',
        ],
        'Campaigns' => [
            'count' => 45,
            'why' => 'The seven payment-gateway handlers on six verbs each, plus three public landing-page reads (campaigns-sort, contact-view/{id}, share/{slug}). A gateway return must stay reachable in the shape the gateway sends it -- a plan check there would break a payment whose plan lapsed mid-flow -- and the three reads are public pages. The campaign write itself (paymentSuccess) IS plan-checked and is owned by CampaignIntentOwnershipGuard.',
        ],
        'Marketing' => [
            'count' => 14,
            'why' => 'The storefront endpoints only: the public card, the vCard download, and the public contact and booking forms on six verbs each. The plan check belongs to the merchant screens, and every one of those carries it.',
        ],
    ];

    /**
     * The first-party `web`-group guards that own routes of these three modules, with the constant
     * on each that lists the uris it acts on.
     *
     * WHY THIS EXISTS, AND IT IS THE TWO-AXES LESSON ARRIVING IN THIS FILE. The first version of
     * `classify()` inverted "what counts as gated" correctly -- an ownership RULE, never bare
     * `auth` -- and then keyed that set on ONE SPELLING of how a gate is recorded: a rule in
     * `ADMINISTRATIVE`, or a `guarded:<Class>` category in `ANONYMOUS_BY_DESIGN`. It therefore
     * reported `campaigns/campaigns-cost` as ungated on all six verbs, when
     * `CampaignsCostOwnershipGuard` is on the route and has a rule for exactly that uri -- its
     * manifest entry just says `auth`, because the route needs a session as well. Six false
     * findings from a recognition axis that was a dangerous-spellings list wearing a safe-set
     * costume.
     *
     * Read from the GUARD's own constant, so renaming the uri in one place and not the other is a
     * red build rather than a silent loss of coverage.
     *
     * @var array<class-string,string>
     */
    public const HOST_GUARDS = [
        \App\Http\Middleware\CampaignIntentOwnershipGuard::class => 'TARGETS',
        \App\Http\Middleware\CampaignsCostOwnershipGuard::class => 'TARGETS',
    ];

    /** The manifest rules that are an OWNERSHIP question. `auth` is deliberately absent: it admits every signed-in user of every tenant. */
    public const OWNERSHIP_RULES = ['operator', 'owner:', 'store-row:', 'tenant-store:', 'tenant-store-slug:', 'settings:store', 'settings:global'];

    /**
     * One row per route of the three modules, joined from the BOOTED table and the manifest.
     *
     * PURE, and it lives here rather than in the test or in the evidence script because both of
     * them need it and a second copy of a scanner is the same hazard as a second copy of a figure
     * -- the project has a measured case where the duplicate was wrong AND passing.
     *
     * @param  array<int,array<string,mixed>>  $censusRows  `routes` from tests/Support/Security/bin/route-census.php
     * @param  array<string,string>  $administrative  ModuleRouteManifest::ADMINISTRATIVE
     * @param  array<string,string>  $byDesign        ModuleRouteManifest::ANONYMOUS_BY_DESIGN
     * @return array<int,array<string,mixed>>
     */
    public static function classify(array $censusRows, array $administrative, array $byDesign): array
    {
        $rows = [];

        foreach ($censusRows as $row) {
            if (! in_array($row['module'] ?? null, self::MODULES, true)) {
                continue;
            }

            $key = $row['method'] . ' ' . $row['uri'];
            $rule = $administrative[$key] ?? null;
            $category = $byDesign[$key] ?? null;
            $action = (string) ($row['action'] ?? '');
            $middleware = (array) ($row['middleware'] ?? []);

            // THE PLAN CHECK MUST NAME THIS MODULE. `PlanModuleCheck:Other` on a Marketing route
            // would be a check and not THIS module's check, and a census keyed on the bare class
            // name would count it. Measured spelling: `App\Http\Middleware\PlanModuleCheck:Marketing`.
            $plan = false;

            foreach ($middleware as $m) {
                if (is_string($m) && str_contains($m, 'PlanModuleCheck:')
                    && in_array($row['module'], explode('-', substr($m, strpos($m, ':') + 1)), true)) {
                    $plan = true;
                }
            }

            [$disposition, $note] = self::HANDLERS[$action] ?? [null, null];

            $rows[] = [
                'module' => $row['module'],
                'key' => $key,
                'action' => $action,
                'name' => $row['name'] ?? null,
                // AUTHENTICATED is the SAFE SET, enumerated: a route-level authentication middleware,
                // or a manifest rule -- ModuleAdministrativeRouteGuard refuses an anonymous caller
                // for every key in ADMINISTRATIVE. Anything else is anonymous BY DEFAULT.
                'route_authenticated' => (bool) ($row['authenticated'] ?? false),
                'authenticated' => (bool) ($row['authenticated'] ?? false) || $rule !== null,
                // OWNERSHIP-GATED is the SAFE SET too: an ownership rule, or a named host guard that
                // really is on the route. `auth` is not one, and neither is "it looks harmless".
                'ownership_gated' => self::isOwnershipRule($rule)
                    || ($category !== null && str_starts_with($category, 'guarded:'))
                    || self::aHostGuardActsOnThisRoute((string) $row['uri'], $middleware),
                'rule' => $rule,
                'category' => $category,
                'plan_checked' => $plan,
                'disposition' => $disposition,
                'note' => $note,
            ];
        }

        usort($rows, static fn ($a, $b) => [$a['module'], $a['key']] <=> [$b['module'], $b['key']]);

        return $rows;
    }

    /**
     * Is one of the declared host guards on this route AND does it name this uri?
     *
     * Both halves, for the reason `RouteCensusGateTest::test_the_guard_is_really_on_every_route_it_is_supposed_to_protect`
     * records: a guard registered on the `web` group only fires on a route that is IN that group,
     * and a guard that is on the route but has no rule for it protects nothing.
     *
     * @param  array<int,mixed>  $middleware
     */
    public static function aHostGuardActsOnThisRoute(string $uri, array $middleware): bool
    {
        foreach (self::HOST_GUARDS as $class => $constant) {
            if (! in_array($class, $middleware, true)) {
                continue;
            }

            try {
                $targets = (new \ReflectionClassConstant($class, $constant))->getValue();
            } catch (\Throwable $e) {
                // Fail CLOSED on a guard whose constant has been renamed: "not gated" sends a reader
                // to look, which is the right direction for an inventory to be wrong in.
                continue;
            }

            if (is_array($targets) && in_array($uri, $targets, true)) {
                return true;
            }
        }

        return false;
    }

    public static function isOwnershipRule(?string $rule): bool
    {
        if ($rule === null) {
            return false;
        }

        foreach (self::OWNERSHIP_RULES as $prefix) {
            if ($rule === $prefix || str_starts_with($rule, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
