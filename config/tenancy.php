<?php

/**
 * TENANT ISOLATION CONFIGURATION.
 *
 * This file is referenced by App\Scopes\StoreScope::isActive() (was StoreScope.php:138) and did
 * NOT exist before this increment, so the scope fell through to its static default on every call
 * and the config read was dead code. It exists now, and it is the single place where tenant
 * enforcement is turned on or off.
 *
 * ============================================================================================
 *  THE ARCHITECTURE IS UNCHANGED. ONE shared database, ONE `store_id` discriminator, ONE tenant
 *  resolver (`getCurrentStore()` at app/Helper/helper.php:357-381). This file adds no second
 *  tenancy mechanism, no second resolver and no schema change. It only decides which models the
 *  EXISTING global scope is allowed to constrain.
 * ============================================================================================
 *
 * WHY A PER-MODEL ALLOWLIST AND NOT A SINGLE BOOLEAN.
 *
 * `StoreScope::$enabled = true` would have constrained every model carrying the BelongsToStore
 * trait at once. That is unsafe here, and the reason is measured rather than assumed:
 *
 *   $ grep -rn "where('store_id'" app/ packages/ resources/ routes/ --include=*.php | wc -l
 *   1282
 *   $ ... | grep -c "getCurrentStore()"
 *   497
 *   $ ... | grep -vc "getCurrentStore()"
 *   785
 *
 * 785 of the 1,282 existing `store_id` filters pass a store id that is NOT the current store. A
 * scope keyed on the current store composes with those into `store_id = A AND store_id = B`,
 * which matches no row. Enabling everything at once would therefore turn working pages into
 * silently empty ones. An allowlist makes enabling one model a reviewed, one-line decision that
 * cannot accidentally become 95.
 *
 * WHAT A MODEL MUST SATISFY BEFORE IT GOES ON `scoped_models`. All four, with evidence:
 *   1. Its table really has a `store_id` column. Verified against the LIVE migrated schema by
 *      tests/Feature/Tenancy/TenantModelClassificationTest, not from the model's $fillable.
 *   2. Every insert path populates `store_id`. A row with a NULL `store_id` matches no
 *      `store_id = ?` predicate, so scoping a model whose writers leave it null makes existing
 *      rows invisible to everyone -- a silent outage that looks like data loss.
 *   3. No call site filters it by a FOREIGN store id (the 785 above).
 *   4. It is NOT reachable through the admin API's request-supplied `store_id` path. See the
 *      DEFERRED note below -- this is the condition that excludes the big commerce models.
 *   5. NO STOREFRONT READ SITE FILTERS IT BY A SLUG-RESOLVED STORE ID. This condition was
 *      missing from the list, and it is the one Cart and Customer fail.
 *
 *      Storefronts are path-prefixed ({storeSlug?}) on the SAME host, and routes/customer.php
 *      is `require`d from routes/web.php:1222, so storefront routes sit INSIDE the `web`
 *      middleware group -- confirmed from the router, which reports status.cancel as
 *      [web, ActiveTheme, themelanguage]. config/session.php:146 sets the cookie path to '/'.
 *      So a merchant or staff member with a live admin session is a POPULATED WEB-GUARD
 *      PRINCIPAL on every storefront request, and getCurrentStore() returns their ADMIN
 *      store -- not the store whose storefront they are viewing.
 *
 *      A storefront query of the form `where('store_id', $slugResolvedStore->id)` is then
 *      ANDed with this scope's predicate and returns zero rows, SILENTLY, because a find()
 *      or get() that returns nothing is indistinguishable from "no such record".
 *
 *      That is a broken storefront, and this project has already shipped that failure twice:
 *      a brace move behind `auth` killed newsletter signup on every store, and scoping Menu
 *      blanked the storefront navigation until an explicit withoutGlobalScope was added at
 *      app/Helper/helper.php. A control that breaks the storefront is a defect, not a fix.
 *
 * THE ADMIN-API CONSTRAINT IS NOW SOLVED, NOT DEFERRED. Batch 1 deferred Product, Order,
 * Category, Cart, Customer, Setting and Shipping on one argument: the admin API resolves its
 * tenant from the REQUEST (`$request->store_id`, ~100 sites in
 * app/Http/Controllers/Api/DashboardController.php), authorises it by OWNERSHIP via
 * `resolveOwnedStore()` (:3627-3641, `created_by = creatorId()`) and NOT by `current_store`, so a
 * `current_store` predicate would answer a legitimate multi-store request with zero rows.
 *
 * That argument was right, and its unstated premise is now PROVEN rather than assumed:
 * app/Http/Middleware/CustomAuth.php:80-81 logs a `User` token in with `auth()->login()` on the
 * DEFAULT web guard, so `auth()->user()` really is populated on every admin API call and the
 * scope really is live there. (Had it authenticated on another guard, the scope would have been a
 * no-op on that path and the whole deferral would have been unnecessary.)
 *
 * The fix is in App\Scopes\StoreScope::admissibleStoreIds(): the predicate admits
 * `{current_store} UNION {stores whose created_by = creatorId()}` -- the controller's OWN
 * authorisation test, plus today's value. `store_id = 7 AND store_id IN (5,7)` returns store 7's
 * rows, so the legitimate multi-store request works; `store_id = 9 AND store_id IN (5,7)` returns
 * nothing, so the ~70 remaining bare `Store::find($request->store_id)` sites have their IDOR
 * closed. Because `current_store` is always a member, the new predicate is a STRICT SUPERSET of
 * the old one and cannot blank a page that works today.
 *
 * SO WHY ARE Product, Category, Shipping, Setting AND Order STILL NOT HERE? A DIFFERENT AND
 * STRONGER REASON, measured for this batch: they are read on the PUBLIC STOREFRONT, and the scope
 * cannot tell a merchant reading their own admin panel from the same merchant browsing another
 * merchant's shop -- both are web-guard principals. Scoping them blanks the catalogue, the
 * category menu, the checkout shipping and tax options for a signed-in merchant browsing any
 * store they do not own, with no error, and buys no confidentiality at all because the anonymous
 * visitor those pages exist for resolves no tenant and was never filtered. That is exactly the
 * trap that blanked the storefront navigation when `Menu` was scoped, and it needed a
 * `withoutGlobalScope` escape at app/Helper/helper.php to undo. Per-model evidence sits against
 * each entry in the DEFERRED block at the bottom of this file.
 *
 * Deferred models keep the trait, so `forStore()`, `isOwnedByCurrentStore()` and the explicit
 * fail-closed predicates stay available to call sites that want them.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Master kill switch
    |--------------------------------------------------------------------------
    |
    | TRUE lets the per-model allowlist below take effect. FALSE disables tenant scoping
    | everywhere in one move, whatever the allowlist says, and is the operational escape hatch if
    | enforcement ever turns out to break a merchant workflow in production.
    |
    | This is NOT the "scope everything" switch. Even when true, ONLY the models named in
    | `scoped_models` are constrained. The all-models flip remains App\Scopes\StoreScope::$enabled,
    | which stays false -- see the class docblock there.
    |
    | No .env change is required or implied: the deployed .env is owner-accepted as-is and is not
    | modified by this increment. The default below is the shipped behaviour.
    |
    */

    'enforcement_enabled' => env('TENANCY_ENFORCEMENT_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Per-model allowlist -- BATCH 1, audited model by model
    |--------------------------------------------------------------------------
    |
    | Only these models get the `store_id` predicate. Each line below records what the scope
    | CLOSES, because every one of these models is reachable today by bare primary key with no
    | ownership check at all.
    |
    | packages/workdo/BulkDelete/src/app/Http/Controllers/BulkDeleteController.php:115 runs
    |     $model::whereIn('id', $request->ids)->delete();
    | over a 40-entry model map with NO tenant predicate. For an allowlisted model the scope
    | constrains that DELETE, because Eloquent's Builder::delete() goes through toBase() and so
    | carries global scopes. tests/Feature/Tenancy/EnforcedModelIsolationTest proves exactly that
    | rather than trusting the framework's documented behaviour.
    |
    */

    'scoped_models' => [

        // AppStudioProject (Phase 07 App Builder, Amendment 04) -- one app project per store. The
        // model uses BelongsToStore; it is scoped so a bare AppStudioProject::find() cannot reach
        // another tenant's project. AppStudioProjectService ALSO asserts ownership with a 403, because
        // null_tenant => 'open' adds no predicate when no tenant resolves (§4.6). The drafts/revisions/
        // assets/exports it owns are reached through it, not scoped by their own id.
        App\Models\AppStudioProject::class,

        // Menu -- app/Helper/helper.php:2319 `Menu::with('store')->find($menuId)`,
        // app/Http/Controllers/MenuItemsController.php:19,46,105,132,159 `Menu::find($menu_id)`
        // and app/Http/Controllers/MenuController.php:111 `Menu::findOrFail($id)->delete()` all
        // take a bare id with no ownership check. The one store-filtered read,
        // helper.php:2259 `Menu::where('store_id', getCurrentStore())`, AGREES with the scope.
        // Writer: MenuController.php:60 sets `store_id = getCurrentStore()`.
        App\Models\Menu::class,

        // SupportTicket -- app/Http/Controllers/SupportTicketController.php:133
        // `SupportTicket::where('id', $id)->delete()` deletes by id with no tenant predicate, and
        // the model has NO `where('store_id', ...)` filter anywhere in the codebase.
        // Writer: AccountProfileController.php:606 sets `store_id = $store->id`.
        App\Models\SupportTicket::class,

        // SupportConversion -- SupportTicketController.php:132
        // `SupportConversion::where('ticket_id', $id)->delete()` is keyed only on a foreign id,
        // so another tenant's ticket thread is deletable. No store filter exists anywhere.
        // Writers: SupportTicketController.php:80 (`getCurrentStore()`) and
        // AccountProfileController.php:810 (`$store->id`) both set it.
        App\Models\SupportConversion::class,

        // FlashSaleCondition -- app/Http/Controllers/FlashSaleController.php:303 `->first()` and
        // :471 `->delete()` are keyed only on `flashsale_id`. The one store-filtered read at
        // :254 uses `getCurrentStore()` and AGREES with the scope.
        // Writer: FlashSaleController.php:85 sets `store_id = getCurrentStore()`.
        App\Models\FlashSaleCondition::class,

        // ThemeCustomizeOrder -- both call sites already pass `getCurrentStore()`
        // (ThemeCustomizeController.php:165 and the updateOrCreate at :178), so the scope is
        // redundant here rather than behaviour-changing. It is allowlisted because that makes it
        // the control of record instead of two hand-written filters. The updateOrCreate's match
        // array carries `store_id => getCurrentStore()`, which agrees with the predicate, so it
        // still UPDATEs and does not start INSERTing duplicates.
        App\Models\ThemeCustomizeOrder::class,

        // NotifyUser -- app/Http/Controllers/ProductController.php:1611,1619 and
        // packages/workdo/AuctionProduct/.../AuctionProductController.php:1467,1475 read and
        // delete keyed only on `product_id`, with no store filter anywhere.
        // Writer: app/Http/Controllers/Api/ApiController.php:6517 sets `store_id = $store->id`
        // on the raw insert. That insert is a DB::table() call and so is not scope-governed,
        // which does not matter for a write that supplies the column explicitly.
        App\Models\NotifyUser::class,

        /*
        |----------------------------------------------------------------------------------------
        | BATCH 2 -- unlocked by the owned-stores predicate, audited model by model
        |----------------------------------------------------------------------------------------
        |
        | Every entry below satisfies the four conditions above AND one more that batch 1 did not
        | have to state: IT IS NOT PUBLIC STOREFRONT CONTENT. Each is either merchant-admin data
        | or a customer's own record, never a page an anonymous visitor renders, so scoping it
        | cannot blank the shop. Each is proven by two independent merchants owning two
        | independent stores in tests/Feature/Tenancy/Batch2ModelIsolationTest -- negative
        | (A cannot read, update or delete B's row, asserted through raw DB::table() so the scope
        | cannot hide damage it failed to prevent) AND positive (A can still do all three to its
        | own), plus a super-admin cross-store read.
        |
        */

        // OrderRefund -- the cleanest case in the codebase. ZERO occurrences in
        // Api/DashboardController (measured: `grep -c 'OrderRefund::'` = 0), so the
        // request-supplied-store_id path does not reach it at all and the owned-stores predicate
        // is not even needed to make it safe.
        // WHAT THE SCOPE CLOSES: AccountProfileController.php:910 `OrderRefund::find($id)` and
        // OrderRefundController.php:253 `OrderRefund::where('order_id', $order['id'])->first()`
        // are both keyed on a bare id with no tenant predicate, and
        // BulkDeleteController.php:115 deletes `order-refunds` by id with none either.
        // WHAT AGREES WITH IT: OrderRefundController.php:69 and :233 both pass
        // `getCurrentStore()`.
        // Writer: AccountProfileController.php:983 sets `store_id = $store->id`.
        // Storefront note: the customer-facing reads at AccountProfileController.php:537 and
        // AuctionOrdersController.php:337 run on the `customers` guard or anonymously, where
        // `auth()->user()` on `web` is null and the scope adds nothing (MODE_UNRESOLVED).
        App\Models\OrderRefund::class,

        // OrderNote -- merchant-to-shopper and system text on an order, never rendered to an
        // anonymous visitor.
        // WHAT THE SCOPE CLOSES: BulkDeleteController does not carry it, but
        // SupportTicket-style bare-id access does: the notes read at
        // Api/DashboardController.php:1899 and :7287 are keyed on `order_id` plus a store that
        // came from the request, so before the ownership repair any token read any store's notes.
        // The scope is now the backstop behind that repair.
        // WHY IT NEEDED THE OWNED-STORES PREDICATE: all three admin-API sites filter on
        // `$store->id` where `$store = resolveOwnedStore($request->store_id)` (:173, :251; the
        // method itself is defined at :3772 and has 73 call sites), which
        // may legitimately differ from `current_store`. Under the old `= current_store` predicate
        // a multi-store merchant's notes list would have gone empty.
        // Writers: OrderNote.php:46 (`$data['store_id']`), OrderController.php:259 and
        // Api/DashboardController.php:5661/:5671 all set it explicitly (both pass
        // `'store_id' => $storeId`; the trait deliberately does NOT auto-populate it, see
        // app/Models/Concerns/BelongsToStore.php:102, so an omission here would have been a
        // silent zero-row read once the scope went on).
        App\Models\OrderNote::class,

        // Customer -- the highest-value PII table that is NOT storefront-public. A customer's
        // record is read on the `customers` guard (their own account) or anonymously during
        // registration and login, and in BOTH of those the web guard has no principal, so the
        // scope adds no predicate and the storefront is untouched.
        // WHAT THE SCOPE CLOSES: BulkDeleteController.php:115 maps `customer` and deletes by bare
        // id across every store on the platform, and Api/DashboardController.php:5360, :7215 and
        // :7910 read a customer keyed on a request-supplied id (:7910 on `$request->customer_id`,
        // :7215 on `$request->query('id')` at :7201, :5360 on `$customerId`).
        // WHAT AGREES WITH IT: :5216 and :8062 filter on a store derived from the request, which
        // the owned-stores predicate admits when the caller owns it and denies when it does not.
        // (:7215 and :7910 already carry BOTH an id and that store filter.)
        // Writers: ALL SIXTEEN insert paths set `store_id`, verified one by one --
        // Api/AuthController.php:88, CustomerController.php:39, PaymentController.php:1093,
        // Customer/Auth/CustomerLoginController.php:727, ShopifyCustomerController.php:185,
        // Api/DashboardController.php:5442/:7430 and the eight social-login packages
        // (GoogleLogin:123, SignInWithFacebook:186, SignInWithLinkedIn:129, Signinwithgithub:117,
        // SignInWithSlack:119, SignInWithTwitter:114, SignInWithBitbucket:109,
        // SignInWithOutlook:172).
        // ***** RE-ENABLED IN BATCH 3, and the condition that blocked it is GONE rather than
        // ***** waived. The revert note said: "Re-enable ONLY after every storefront read site
        // ***** has an explicit withoutGlobalScope escape AND a test drives the
        // ***** authenticated-web-guard case (the anonymous case fails open and so passes
        // ***** trivially)."
        // *****
        // ***** Both halves are met, and the first is met BETTER than it was asked for. Rather
        // ***** than bolting a withoutGlobalScope escape onto each of the five breaking sites
        // ***** (CustomerLoginController.php:87, :585, :751, :796, :847) -- which would have
        // ***** meant five chances to miss one, forever, on a model this sensitive -- the
        // ***** PREDICATE ITSELF now resolves per context, so on a storefront request the
        // ***** slug-resolved store is admissible and those five reads need no escape at all.
        // ***** See `storefront_tenant` below and App\Scopes\StoreScope::resolveTenant().
        // ***** The authenticated-web-guard case is driven explicitly, in BOTH directions, by
        // ***** tests/Feature/Tenancy/StorefrontContextModelIsolationTest (a logged-in merchant
        // ***** browsing another merchant's storefront) and
        // ***** StorefrontContextTenantResolutionTest, and the exact shape of each of the five
        // ***** sites is asserted by StorefrontWebGuardScopeTest.
        App\Models\Customer::class,

        // Cart -- abandoned-cart rows. Read on the storefront and in every payment controller,
        // but always on the `customers` guard or anonymously by `cookie_session_id`, so the scope
        // contributes nothing there and cannot empty a shopper's basket.
        // WHAT THE SCOPE CLOSES: BulkDeleteController.php:113 deletes `abandoncart` by
        // `customer_id` -- not even by id -- with no tenant predicate, so one merchant could clear
        // another merchant's carts for any customer id.
        // WHY IT NEEDED THE OWNED-STORES PREDICATE: Api/DashboardController.php:2108 and :2197
        // run `Cart::where('product_id', ...)->delete()` as product-deletion cleanup on a store
        // that came from the request. Under `= current_store` that cleanup would have silently
        // stopped deleting for a multi-store merchant, orphaning cart rows against a deleted
        // product -- a data-integrity regression introduced by a security control, which is
        // exactly what this phase is told not to do.
        // Writers: Cart.php:162 and :851, Api/ApiController.php:1533, CartController.php:382,
        // and the FrequentlyProduct / BoostSales package inserts all set `store_id`.
        // ***** RE-ENABLED IN BATCH 3, on the same evidence as Customer above. The two
        // ***** breaking sites -- app/Models/Cart.php:166 (`Cart::where('cookie_session_id',
        // ***** $session_id)->where('store_id', $store_id)` in Cart::cart_add) and :208 (the
        // ***** same shape in Cart::cart_list_cookie, where `$store_id` comes from
        // ***** `Store::find($storeid)`, i.e. the SLUG-resolved store) -- now meet an
        // ***** admissible set that CONTAINS that slug store, so they return their rows
        // ***** instead of nothing. Proven for the authenticated-web-guard principal, not
        // ***** just the anonymous one, by StorefrontWebGuardScopeTest and
        // ***** StorefrontContextModelIsolationTest.
        App\Models\Cart::class,

        /*
        |----------------------------------------------------------------------------------------
        | BATCH 4 -- DeliveryBoy.  P1-PLT-08.
        |----------------------------------------------------------------------------------------
        |
        | RAISED BY P1-PLT-03's model inventory as the one trait-carrier with no recorded reason
        | either way, and held back from that row deliberately: DeliveryBoy is an AUTHENTICATION
        | PROVIDER (config/auth.php's `deliveryboy` guard), and changing an auth provider's
        | visibility is the class of change that has twice broken this codebase without raising an
        | error. So it gets its own row, its own full-suite evidence and its own isolation tests.
        |
        | THE FOUR CONDITIONS, each measured rather than assumed:
        |   1. `delivery_boys.store_id` exists and is `nullable()->index()`.
        |   2. BOTH writers set it -- Api/DeliveryBoyApiController.php:160 and
        |      DeliveryBoyController.php:71. This is NOT the `Role` nullable trap, where the column
        |      exists and the writers leave it null.
        |   3. No call site filters it by a FOREIGN store id. The four that filter at all
        |      (DeliveryBoyController.php:18 `getCurrentStore()`, OrderController.php:535 the
        |      order's own store, Api/DeliveryBoyApiController.php:93 and
        |      Api/DashboardController.php:8487) all agree with the predicate -- and :93 is the one
        |      the owned-stores predicate exists for: it takes the store from the REQUEST, so under
        |      a `= current_store` predicate a multi-store merchant's admin app would have gone
        |      silently empty. Under `IN ({owned stores})` it still matches, and the
        |      request-supplied value can no longer name a store the caller does not own.
        |   4. Not public storefront content. Drivers are merchant-admin data and a driver's own
        |      record; no anonymous shop page renders them.
        |
        | WHAT THE SCOPE CLOSES: five bare-id reads in DeliveryBoyController (:98, :128, :155, :168,
        | :192 -- `DeliveryBoy::find($id)` with no ownership check, behind the resource routes at
        | routes/web.php:871) and the driver ASSIGNMENT at OrderController.php:1568,
        | `DeliveryBoy::find($request->delivery_boy)` -- caller-supplied input, so one merchant
        | could attach another merchant's driver to their own order. Of 26 DeliveryBoy:: query
        | sites in app/, 22 carry no store filter at all, so for those the scope becomes the
        | control of record.
        |
        | WHY DRIVER LOGIN IS UNAFFECTED, which is the question that made this its own row.
        | A driver authenticates on the `deliveryboy` guard -- `Auth::guard('deliveryboy')->attempt()`
        | in Api/DashboardController::deliveryLogin (:4437), and `auth('deliveryboy')->login()` in
        | App\Http\Middleware\CustomAuth (:83) for a driver's Sanctum token. NEITHER calls
        | `shouldUse()`, so the DEFAULT guard holds no principal, `auth()->user()` is null,
        | `resolveTenant()` returns MODE_UNRESOLVED and `null_tenant => 'open'` adds NO predicate.
        | The two `DeliveryBoy::find($user->id)` reads inside that login therefore still find the
        | row. Driven explicitly in tests/Feature/Tenancy/DeliveryBoyScopeTest, not reasoned about:
        | that distinction is the fifth way a test passes for the wrong reason in this project's
        | skill, because `actingAs($x, 'deliveryboy')` DOES call `shouldUse()` and would hand the
        | test a tenant production never resolves.
        |
        | THE ONE PRECONDITION THAT IS THE OPERATOR'S: a LEGACY row with `store_id` NULL *or* 0 becomes
        | invisible to its own merchant. This codebase writes no such row, but a deployment may hold
        | one from before the column existed. The count is a read-only SELECT in
        | tests/Support/Security/bin/diagnose-data-integrity.php, which also counts rows naming a
        | store that no longer exists.
        |
        | THREE THINGS THIS PREDICATE DOES NOT DO, added after a read-only review of the first cut,
        | because the conditions above otherwise read as though it always applies to a web principal:
        |
        |   * IT IS INERT FOR A CUSTOMER'S OR A DRIVER'S SANCTUM TOKEN. `custom.auth` logs a token's
        |     owner into the guard matching its tokenable class, so those principals leave the DEFAULT
        |     guard empty, `resolveTenant()` returns MODE_UNRESOLVED and `null_tenant => 'open'` adds
        |     nothing. The admin API's handlers must therefore carry their own ownership test -- see
        |     `Api\DeliveryBoyApiController::refuseUnlessOperatorOwns()`, which all five methods now
        |     call; two of them did not until a review of this entry found it. Condition 3's reading of
        |     `:93` is about the SQL, not about the principal.
        |
        |   * IT IS INERT FOR A STAFF MEMBER WITH AN EMPTY `current_store`. `getCurrentStore()` falls
        |     back to `Store::where('created_by', $user->id)` -- the staff member's OWN id, not
        |     `creatorId()` -- which is null for staff, so `resolveTenant()` returns MODE_UNRESOLVED.
        |     Pre-existing and not fixable from an allowlist; recorded so the predicate is not read as
        |     universal.
        |
        |   * AND THE DRIVER APP NOW DEPENDS ON `null_tenant => 'open'`. Setting
        |     TENANCY_NULL_TENANT=closed would take down driver login and every driver API endpoint as
        |     well as the storefront. The 'closed' prose further down names the storefront, the customer
        |     API and queued jobs; the driver app is new with this entry and is named here.
        |
        */

        App\Models\DeliveryBoy::class,

        /*
        |----------------------------------------------------------------------------------------
        | STILL NOT ENABLED, with the per-model evidence -- Product, Category, Shipping
        |----------------------------------------------------------------------------------------
        |
        | These three carry the BelongsToStore trait and their tables really do have `store_id`,
        | so each is one config line from enforcement -- EXCEPT that a test already forbids it.
        | All three are named in TenantModelClassificationTest::publicStorefrontModels() with the
        | storefront surface each one renders ("the catalogue itself, on every shop page";
        | "the category navigation and listing pages"; "shipping options at checkout"), and
        | test_no_public_storefront_model_is_enforced asserts that none of them is allowlisted.
        | So adding one here turns that suite RED, deliberately, and the failure message says what
        | evidence is needed first. `Setting` and `Order` are in that list too.
        |
        | THEY ARE NOT ENABLED, and the reason is a measurement rather than caution:
        |
        | THEY ARE READ BY BARE PRIMARY KEY ON THE STOREFRONT, WHERE NOTHING NAMES A STORE.
        | The per-context repair above fixes the reads that filter on a slug-resolved store id;
        | it does nothing for a read that carries NO store predicate at all, because the scope
        | then becomes the only filter and silently narrows it. Measured on this branch:
        |
        |   $ grep -rnE "\bProduct::(find|findOrFail)\(" app/ packages/ --include=*.php | wc -l
        |   159
        |   $ grep -rnE "\bCategory::(find|findOrFail)\(" app/ packages/ --include=*.php | wc -l
        |   18
        |   $ grep -rnE "\bShipping::(find|findOrFail)\(" app/ packages/ --include=*.php | wc -l
        |   13
        |
        | A storefront product-detail page resolves its product from the PRODUCT slug, not the
        | store slug, and `{storeSlug?}` is optional -- so a product URL that matched without the
        | store prefix has a resolvable product and NO resolvable store. Under 'additive' that
        | request resolves CONTEXT_MERCHANT_ADMIN for a signed-in merchant, and the catalogue
        | read is then narrowed to their own stores: the storefront blanks for exactly the
        | principal batch 2 broke. Closing that needs each of those 190 sites classified as
        | storefront or admin, which is a reviewed per-site exercise and NOT something to infer
        | from a grep count.
        |
        | Order and Setting are a step further back still: NEITHER CARRIES THE TRAIT
        | (app/Models/Order.php:13 and app/Models/Setting.php:12 are `use HasFactory, Cachable`),
        | so enabling them means ADDING the trait as well -- and `Setting` is read on every page
        | render through `getAdminAllSetting()` (app/Helper/helper.php:350-382), which already
        | passes an explicit `store_id` that is frequently NOT the current store:
        |
        |   $ grep -rn "Setting::where('store_id'" app/ packages/ --include=*.php \
        |       | grep -vc getCurrentStore
        |   76
        |
        | That is the widest blast radius in the codebase and must not be changed on a grep.
        |
        | Each of the five is reported OPEN with this evidence rather than quietly enabled.
        |
        */

    ],

    /*
    |--------------------------------------------------------------------------
    | Null-tenant policy
    |--------------------------------------------------------------------------
    |
    | What the scope does when no tenant can be resolved. `getCurrentStore()` reads the `web`
    | guard only, so the tenant is legitimately absent in FOUR contexts, all of which are proven
    | in tests/Feature/Tenancy/NullTenantContextTest:
    |
    |   1. a queued job            (no authenticated principal)
    |   2. a console command       (routes/console.php:9 drives the Zid sync)
    |   3. the storefront          (store resolved by slug, not by session)
    |   4. the `customers` and `deliveryboy` guards (invisible to auth()->user() on `web`)
    |
    | 'open'   -- add NO predicate. All rows remain visible to that query.
    | 'closed' -- add `1 = 0`. The query returns nothing.
    |
    | THE DEFAULT IS 'open', AND IT IS A DELIBERATE, UNCOMFORTABLE TRADE, NOT AN OVERSIGHT.
    |
    | 'open' means the scope is DEFENCE IN DEPTH behind the explicit per-call-site predicates,
    | never a substitute for them: in those four contexts it contributes nothing, and the control
    | of record remains the explicit `where('store_id', ...)` at the call site. That is a real,
    | acknowledged isolation hole and it is reported, not papered over.
    |
    | 'closed' is nonetheless the WRONG default here, because `store_id = NULL` semantics are not
    | the issue -- reachability is. Every storefront page, every customer API response and every
    | queued job resolves its store WITHOUT a web-guard principal, so 'closed' would empty the
    | entire storefront and silently stop the scheduled Zid sync. A control that takes the shop
    | offline would simply be switched off, and then there would be no control at all.
    |
    | Operators who serve no storefront from this deployment can set 'closed' for strictly
    | stronger isolation. Both branches are exercised by the tests above, so the choice is
    | evidence-backed either way rather than a claim in a comment.
    |
    */

    'null_tenant' => env('TENANCY_NULL_TENANT', 'open'),

    /*
    |--------------------------------------------------------------------------
    | Which stores the predicate admits for a resolved tenant
    |--------------------------------------------------------------------------
    |
    | 'owned_stores'  -- DEFAULT. `store_id IN ({current_store} UNION {stores whose created_by
    |                    equals the principal's creatorId(), WHEN creatorId() NAMES A MERCHANT --
    |                    a type-`admin` user; for a root that is not one the second term is
    |                    empty, P1-SEC-67b})`. This is the controller's own
    |                    authorisation test (Api/DashboardController::resolveOwnedStore, :3627)
    |                    rather than a second, disagreeing definition of "this merchant's data",
    |                    and it is what makes batch 2 possible -- see the header of this file and
    |                    App\Scopes\StoreScope::admissibleStoreIds() for the full argument.
    |
    | 'current_store' -- the pre-batch-2 predicate, `store_id = current_store`, exactly. Correct
    |                    and strictly narrower for a deployment where every merchant owns exactly
    |                    one store; it is what returns zero rows for a legitimate multi-store
    |                    admin API request.
    |
    | Because `current_store` is always a member of the 'owned_stores' set, that set is a STRICT
    | SUPERSET of 'current_store'. Switching to the default can therefore never make a query that
    | returns rows today return fewer -- the property that makes this safe to ship, asserted in
    | tests/Feature/Tenancy/OwnedStoresTenantResolutionTest rather than argued here.
    |
    | A single-store merchant resolves to a one-element set, and StoreScope::apply() emits the
    | same single `where()` it always has for that case, so the SQL and every model-caching key
    | are byte-identical for the common principal.
    |
    */

    'tenant_scope' => env('TENANCY_TENANT_SCOPE', 'owned_stores'),

    /*
    |--------------------------------------------------------------------------
    | How a STOREFRONT request resolves its tenant
    |--------------------------------------------------------------------------
    |
    | THIS KEY IS THE REPAIR FOR THE BATCH-2 REVERT. Condition 5 above describes a defect whose
    | cause was not that Cart and Customer are unscopeable -- it was that ONE predicate was being
    | asked to serve FIVE different contexts. A storefront request's tenant is the store the URL
    | names; a merchant-admin request's tenant is the stores that merchant owns. Resolving both
    | from `getCurrentStore()` alone is what returned zero rows on every storefront read made by a
    | principal with a live admin session.
    |
    | The contexts are now named constants on App\Scopes\StoreScope and each returns its own
    | admissible set (CONTEXT_SUPER_ADMIN, CONTEXT_MERCHANT_ADMIN, CONTEXT_STOREFRONT_WEB,
    | CONTEXT_STOREFRONT_PUBLIC, CONTEXT_EXPLICIT, CONTEXT_CONSOLE, CONTEXT_UNRESOLVED). This key
    | controls only the two storefront ones:
    |
    | 'additive'  -- DEFAULT. On a storefront request the slug-resolved store is ADDED to the
    |                admissible set: `{slug store} UNION {current_store} UNION {owned stores}`. An
    |                anonymous or `customers`-guard storefront request is left exactly as it is
    |                today -- fail-open, no predicate.
    |
    |                WHY ADDITIVE IS THE DEFAULT, and it is the same argument that made
    |                'owned_stores' safe: the set stays a STRICT SUPERSET of what the predicate
    |                admits today, so NO query that returns rows today can return fewer. A replace
    |                would NARROW every already-allowlisted model on every storefront request, and
    |                a silently blank storefront is the exact failure this project has already
    |                shipped twice (a brace move behind `auth` killed newsletter signup; scoping
    |                Menu blanked the navigation).
    |
    |                AND IT GRANTS NOTHING NEW. On the same URL an anonymous visitor resolves no
    |                tenant and so gets NO predicate at all, which means the slug store's rows are
    |                already fully readable by anyone who can load the page. Admitting that one
    |                store for an authenticated principal removes a predicate that was WRONG, not
    |                one that was holding anything back.
    |
    | 'slug_only' -- the strict per-context predicate: a storefront request is scoped to the
    |                slug-resolved store and NOTHING else, including for anonymous and
    |                `customers`-guard requests. Strictly stronger isolation -- it closes the
    |                storefront fail-open hole that `null_tenant` documents -- at the cost of
    |                being a narrowing, so it must be chosen deliberately. Not the default.
    |
    | Both branches are exercised by tests/Feature/Tenancy/StorefrontContextTenantResolutionTest,
    | so the choice is evidence-backed either way rather than a claim in a comment.
    |
    | THE SLUG IS READ FROM THE SAME PLACE THE STOREFRONT READS IT: the `storeSlug` route
    | parameter, which is what `getStore()` uses at app/Helper/helper.php:2332, falling back to the
    | first path segment ONLY for routes carrying the ActiveTheme middleware -- which is what
    | ActiveTheme itself does at app/Http/Middleware/ActiveTheme.php:21. There is no second
    | resolver and no new source of truth.
    |
    */

    'storefront_tenant' => env('TENANCY_STOREFRONT_TENANT', 'additive'),

    /*
    |--------------------------------------------------------------------------
    | Null-tenant observability
    |--------------------------------------------------------------------------
    |
    | TRUE logs a debug line every time an ALLOWLISTED model is queried with no resolvable
    | tenant, which is how the fail-open hole above stops being silent and becomes measurable.
    |
    | It defaults to FALSE on purpose: the storefront hits this path on essentially every query,
    | so leaving it on in production writes a log line per query. Turn it on temporarily to find
    | out which jobs and commands touch tenant-owned models without a tenant -- that inventory is
    | the input to the next batch.
    |
    */

    'log_null_tenant' => env('TENANCY_LOG_NULL_TENANT', false),

];
