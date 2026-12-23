<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'setlocate' => \App\Http\Middleware\SetLocate::class,
            'themelanguage' => \App\Http\Middleware\ThemeLanguage::class,
            'APILog' => \App\Http\Middleware\APILog::class,
            'AdminApiLog' => \App\Http\Middleware\AdminApiLog::class,
            'xss' => \App\Http\Middleware\XSS::class,
            'activeTheme' => \App\Http\Middleware\ActiveTheme::class,
            'custom.auth' => \App\Http\Middleware\CustomAuth::class,
            // Phase 07 (Amendment 04) — api/v1 customer-commerce API. `v1.store`
            // resolves the store from the route slug (never request input);
            // `v1.customer` requires an authenticated customer of that store and
            // runs AFTER custom.auth (authN) as the authZ control.
            'v1.store' => \App\Http\Middleware\V1StoreContext::class,
            'v1.customer' => \App\Http\Middleware\V1CustomerAuth::class,
            'PlanModuleCheck' => \App\Http\Middleware\PlanModuleCheck::class,
            'verified' => \App\Http\Middleware\EmailIsVerified::class,
            'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
            '2fa' => \PragmaRX\Google2FALaravel\Middleware::class,
            'demo_mode' => \App\Http\Middleware\DemoModeMiddleware::class,
            // PHASE 03 M4-2. One authorization boundary for every theme-editing route, both verbs.
            // Closes the measured inversion in which the four GETs required `Manage Themes` while
            // the three POSTs required nothing, so zero-permission staff could not open the editor
            // and could drive every write in it by direct POST.
            'theme.editor' => \App\Http\Middleware\ThemeEditorAccess::class,
            // PHASE 03 M4-5. Authorises a draft preview, injects it below the view composer, sets
            // the theme BEFORE any view is resolved, and marks the response no-store.
            'theme.draft.preview' => \App\Http\Middleware\ThemeDraftPreview::class,
            // PHASE 03 M4-7. The WIDER draft boundary: tenant membership, so staff may prepare and
            // preview drafts they cannot publish. See ThemeDraftAccess for why it is separate.
            'theme.draft' => \App\Http\Middleware\ThemeDraftAccess::class,
            // Finance route guard. Routes through the `finance` gate, which has a
            // super-admin path that does not depend on a seeded permission row --
            // see App\Http\Middleware\FinancePermission for why neither
            // Laratrust's `permission:` nor Laravel's `can:` is usable here.
            'finance.permission' => \App\Http\Middleware\FinancePermission::class,
        ]);
        // Append middleware to the 'web' group
        $middleware->appendToGroup('web', \App\Http\Middleware\SetLocate::class);

        /*
         * P2-06-7. Notes the merchant page just visited, as a navigation `name` rather than a
         * URL -- see the middleware for why that distinction is the requirement and not a
         * detail. Appended AFTER SetLocate so the page title it resolves is already localised,
         * and it runs on the way OUT so it only records a successful render.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\RecordRecentMerchantPage::class);
        // P1-SEC-16, acceptance 2. `withInput()` with no argument flashes the WHOLE request body into
        // `_old_input`, and session encryption is off with the database driver, so a credential the form
        // posted sits in `sessions.payload` in plaintext. Four host-app sites were changed to
        // `withInput($request->except([...]))`; the census found five more, ALL of them in
        // packages/workdo/ -- EMailBox's mailbox-settings save flashes `emailbox_mail_password` on its
        // catch branch -- which is vendored and cannot be edited. Appended to the group so that on the
        // RESPONSE leg it runs before StartSession writes the payload (StartSession::saveSession is called
        // after $next inside handle(), and a group member appended last unwinds first), and so no module's
        // later route declaration can take the slot. Inert unless the session holds `_old_input`.
        $middleware->appendToGroup('web', \App\Http\Middleware\FlashedCredentialScrubber::class);
        // P1-SEC-22 (b). Six vendored payment/voucher services end a failed checkout with
        // `->with('error', $e)` -- the EXCEPTION OBJECT -- and the three layouts that render a flashed
        // message interpolate it, so the shopper was shown the message, file, line and STACK TRACE, and
        // it was written into the unencrypted `sessions.payload`. All six are under packages/workdo/;
        // the host app's own count is zero. Keyed on the TYPE (a Throwable is never a message under any
        // flash key) rather than on the key names, and registered here for the same reasons as the
        // scrubber above. The real exception goes to the log instead.
        $middleware->appendToGroup('web', \App\Http\Middleware\FlashedMessageSafety::class);
        // NEW-BULKDELETE-01. The addon route
        // packages/workdo/BulkDelete/src/routes/web.php:17-18 is gated only by `auth` +
        // PlanModuleCheck, and its controller deletes by bare id over 61 models with no tenant
        // predicate. Registered HERE, on the `web` group, rather than on the route: the addon
        // registers its routes from `$this->app->booted()`
        // (app/Providers/PackageServiceProvider.php:20), i.e. after routes/web.php is read, so a
        // re-declaration there would lose route matching and the fix would silently not apply;
        // and bootstrap/app.php still executes under `route:cache`, where route files do not.
        // The guard is inert on every other route -- it returns early unless the MATCHED route is
        // that endpoint. See the class docblock for the full argument and the measured stack.
        $middleware->appendToGroup('web', \App\Http\Middleware\BulkDeleteTenantGuard::class);
        // P01-SEC-2. Order documents -- order details, receipts, shipping labels, print labels
        // and the invoice preview -- were readable across tenants. Nine of the seventeen guarded
        // uris were ANONYMOUS, declared in a ['web']-only group in a module route file
        // (AutomaticOrderPrinting :24-31, AuctionProduct :24-35, LotteryPrizes :32-58). The
        // subtle one is AutomaticOrderPrinting:31: it re-declares the SAME uri AND the SAME
        // controller action as the authenticated host declaration at routes/web.php:1178, so the
        // later declaration wins the method+uri slot and `Authenticate` silently disappears from
        // the stack while the action name stays identical -- nothing a reviewer comparing
        // controllers would see. Measured both ways in
        // tests/Feature/Security/OrderDocumentRouteResolutionTest.
        //
        // The other eight uris are host routes that DO carry a principal requirement -- four
        // admin routes behind `Authenticate`, two storefront routes behind
        // EnsureCustomerAuthenticated, plus the refund screen and a second uri on an
        // already-guarded handler -- and every one of them is live with no module enabled at all.
        // Their handlers load the order by id with no store predicate, and most check no
        // permission either. Authentication was never the whole gap. Four of the eight were found
        // by an adversarial audit AFTER this guard's first commit, because the first uri census
        // matched on uri WORDS and none of those four spells anything it looked for; the handler
        // census in OrderDocumentRouteResolutionTest replaces that reasoning.
        //
        // Registered HERE for the same two reasons as the guard above, and for one more: the
        // module route files are required from $this->app->booted()
        // (app/Providers/PackageServiceProvider.php:35), i.e. AFTER routes/web.php, so
        // re-declaring them there would simply lose the slot again. The guard is inert unless the
        // MATCHED route is one of seventeen named uris. See the class docblock for the rule, for
        // why a Policy is not the vehicle, and for the two disclosed behaviour changes.
        $middleware->appendToGroup('web', \App\Http\Middleware\OrderDocumentAccessGuard::class);
        // P4-F101. Three of the eight vendored social sign-in modules resolve a returning shopper
        // with NO store predicate -- GoogleLogin and Signinwithgithub on `social_id` alone,
        // SignInWithSlack on `email` alone, the last adopting a password row with no social_type at
        // all -- and then call `Auth::guard('customers')->login($row)`. Measured live on the real
        // module routes: all three sign the shopper in as ANOTHER STORE'S customer.
        //
        // HERE FOR THE SAME REASON AS THE GUARD ABOVE: `packages/workdo/` is vendored and under a
        // modification guard, a group registration survives `route:cache` because the cache stores
        // declared middleware NAMES unexpanded, and a module's own route declaration cannot drop
        // it. `S29` is the precedent for the mechanism; its LOCATION
        // (`CustomerLoginController::login`) cannot be reused, because its own write-up records
        // that the modules authenticate through the guard directly and never reach that controller.
        // An auth EVENT listener cannot work either: `SessionGuard::login()` fires `Login` and THEN
        // calls `setUser()`, so a `logout()` in a listener is half-undone in the same call. The
        // class docblock carries all three.
        //
        // Inert unless THIS request performed the sign-in and the route resolves a store slug, so
        // panel, operator and API paths are untouched -- and a pre-existing mismatched session is
        // deliberately left to its own separate finding.
        $middleware->appendToGroup('web', \App\Http\Middleware\RefuseCrossStoreCustomerSession::class);
        // P1-INV-14. Six ANONYMOUS admin mutations, declared in `['web']`-only groups in two
        // vendored module route files -- no `auth`, no `PlanModuleCheck`, no permission:
        //   LotteryPrizes/src/routes/web.php:56,59  (lottery-order-status-change/{id},
        //                                            lottery-order-return)  -> App\Models\Order
        //   AuctionProduct/src/routes/web.php:28,31-33 (update-auction-status,
        //                                            auction-order-assign,
        //                                            auction-order-status-change/{id},
        //                                            auction-order-return)
        // The two lottery routes are the worst of the six because they drive the HOST Order
        // model: `lottery-order-status-change` reaches the `cancel` limb that writes
        // payment_status = 'Unpaid', which fires OrderObserver -> OrderFinancialService, so an
        // anonymous caller could cancel any store's order AND walk back its finance record.
        //
        // Registered HERE for the same reasons as the two guards above -- the module route files
        // are required from $this->app->booted() (app/Providers/PackageServiceProvider.php:35),
        // i.e. AFTER routes/web.php, and RouteCollection keys on method+domain+uri, so a host
        // re-declaration would LOSE the slot to the module's; and bootstrap/app.php still
        // executes under `route:cache`, where route files do not. Editing the module is not an
        // option: packages/workdo/ is vendored and guard-no-workdo-changes.sh enforces it.
        //
        // FIVE OF THE SIX ARE LIVE; `auction-order-return` is LATENT and the difference is
        // stated rather than rounded up. Its handler iterates `product_json` as a list of order
        // lines, but the only writer of that column on an auction order
        // (AuctionProduct/src/app/Console/Auction.php:97) stores a single product OBJECT, so the
        // loop reads an offset off a scalar and the route 500s before any write, for every
        // principal. Guarding an anonymous entry point to a broken handler is still right;
        // calling it a live hole would not be. Raised as #61.
        //
        // The guard is inert unless the MATCHED route is one of those six uris. See the class
        // docblock for the uri census, for why each row id is read from the same request key the
        // handler reads -- the BODY, because Request::__get reads all() before route parameters,
        // and a key that is PRESENT decides even when it is unusable (an `id=5abc` that fell
        // through to the route segment was a live cross-tenant write, measured on MySQL) -- and
        // for why the permission limb fires only when a `permissions` row of that name exists.
        // That last point corrects an earlier claim here that the auction permissions are not
        // seeded: the MODULE ships its own PermissionTableSeeder and the enable path runs it.
        $middleware->appendToGroup('web', \App\Http\Middleware\ModuleOrderMutationGuard::class);
        // P1-SEC-103. `/update/database` migrated and seeded for any visitor, and `/install` opened on a server that had
        // lost `storage/installed`. The routes are a package's. Inert on every other route.
        $middleware->appendToGroup('web', \App\Http\Middleware\InstallerDoorGuard::class);
        // P1-SEC-104. Links that give money or a plan away answer only when they are opened from the panel itself.
        $middleware->appendToGroup('web', \App\Http\Middleware\MoneyLinkGuard::class);
        // P1-SEC-17 F1. Two vendored modules (Donation, LotteryPrizes) return `https://api.telegram.org/
        // bot<TOKEN>/sendMessage` -- the merchant's bot token -- to an anonymous caller from their own
        // `getWhatsappUrl()`. Closed here for the same reasons as the guards above; see the class.
        $middleware->appendToGroup('web', \App\Http\Middleware\WithholdTelegramBotUrl::class);
        // P1-INV-17. FOUR CROSS-TENANT WRITES BEHIND AuctionProduct's Route::resource routes,
        // and two of them are not auction tables at all: AuctionProductController::update:861
        // and destroy:1509 resolve App\Models\Product::find($id) -- the HOST catalogue model,
        // which carries NO effective global scope (absent from config/tenancy.php's
        // scoped_models) -- so any entitled merchant could edit or DELETE another store's
        // product, its images, and whatever products.category_id's ON DELETE CASCADE takes with
        // it. P1-INV-01 closed the same defect on the host ProductController; this is a separate
        // copy in vendored code it could not reach.
        //
        // AuctionProductSettingController::update:115 is the subtlest of the four: it writes
        // store_id = getCurrentStore(), so it does not merely modify another store's row -- it
        // MOVES it into the caller's tenant, where the victim can no longer see it and the
        // attacker can.
        //
        // These are NOT anonymous -- the module's resource group carries auth +
        // PlanModuleCheck:AuctionProduct -- so they need a plan carrying the module. Reproduced
        // by execution: four of the five cases wrote across tenants on the first run. The fifth,
        // the product UPDATE, writes NULL into NOT NULL columns from unposted fields, so SQLite
        // REFUSES it while production MySQL (config/database.php:55, strict => false) coerces and
        // the write lands -- the P1-INV-01 engine-hiding again, proven in a MySQL script rather
        // than claimed.
        //
        // Registered HERE for the same reasons as the three guards above. The guard is inert
        // unless the matched route's METHOD+uri is one of nine entries -- keyed on method+uri
        // because Route::resource puts GET, PUT, PATCH and DELETE on one uri and those are not
        // the same question. The id comes from the ROUTE PARAMETER only, the opposite of the
        // guard above, because these handlers take $id as a method argument.
        $middleware->appendToGroup('web', \App\Http\Middleware\ModuleResourceOwnershipGuard::class);
        // P1-INV-18. `POST lotteryresult` draws ANOTHER TENANT'S ticket codes.
        // LotteryResultController::store():66-193 has NO permission check (only index():32 checks
        // 'Manage Lottery Winner'), takes `selected_codes` from request input, resolves
        // PurchaseTicket::whereIn('lottery_code', ...) with NO store predicate, and then writes a
        // HOST App\Models\Order per ticket carrying the VICTIM'S product_id and ticket_price at
        // payment_status => 'Paid' with store_id => the ATTACKER'S store -- plus
        // LotteryCustomer::insert() rows with store_id => the VICTIM'S, which is the unusual
        // direction: planting rows INSIDE another tenant, past every global scope.
        //
        // REPRODUCED BY EXECUTION: a merchant in store 1 drew store 2's code and produced an
        // `orders` row with store_id 1, payment_status 'Paid' and a product_json whose embedded
        // store_id is 2.
        //
        // THE PREDICATE IS A SET, which is why this is a third guard and not an entry in either
        // sibling: the request names no row, only a comma-separated list of ticket CODES. Every
        // code must resolve to a purchase_tickets row in the caller's store or the WHOLE call is
        // refused -- filtering the list would authorise a subset while the handler re-read the
        // whole of it.
        //
        // NEITHER SIBLING'S CENSUS COULD HAVE FOUND THIS, and that was my own mistake: P1-INV-17's
        // scope was `update()` and `destroy()` only, and the census exemption for this very
        // resource read "stub: update() and destroy() are both //" -- true of those two methods and
        // falsely reassuring about the resource. See the guard docblock.
        $middleware->appendToGroup('web', \App\Http\Middleware\LotteryDrawOwnershipGuard::class);
        // P1-INV-20. Three more LotteryPrizes defects, each measured before anything was
        // written and each needing its own vehicle -- they share a module, not a mechanism.
        //
        //   1. `StoreLotteryPayment` writes a `purchase_tickets` row ANONYMOUSLY into whichever
        //      store the caller's URL slug names, with the caller's own `amount`. Measured: an
        //      unauthenticated GET to /{slug}/store-lottery-payment returned HTTP 200 and took
        //      purchase_tickets from 0 to 1 in the victim's store. Eight routes reach that one
        //      method from a ['web']-only group (routes/web.php:41-52) -- the same shape as the six
        //      in P1-INV-14.
        //
        //      THIS ONE IS NOT CLOSED, AND THE GUARD'S NAME SHOULD NOT SUGGEST OTHERWISE. An
        //      earlier version of this comment said requiring the session "refuses the attacker".
        //      It costs them one request. MEASURED: POST /{victim}/lottery-form-data (no auth on
        //      that route either) with the victim's product and payment_methods=telegram returns
        //      200 and leaves `lottery_request_data` in the caller's own session --
        //      processTelegram (LotteryPaymentService:1135-1140) is just
        //      `Session::put(...); return view(...)` -- after which GET
        //      /{victim}/store-lottery-payment returns 200 and writes the SAME row: victim's
        //      store, customer_id 0, the caller's amount.
        //
        //      What the guard does close is the single-request, validator-free variant: the
        //      `$request->all()` fallback at :567-569, the only path to the five gateway-callback
        //      routes, through which fields the form never collects can be supplied by hand. All
        //      34 `Session::put('lottery_request_data', ...)` sites in LotteryPaymentService
        //      populate the key on the real path, and the session-less path cannot serve a genuine
        //      cross-site callback anyway (the gateway's POST body has no `ticket_price` and :571
        //      reads one, so it 500s) -- so refusing it takes nothing from a legitimate caller and
        //      replaces their 500 with a message.
        //
        //      Closing it properly needs the gateway's own signature or a transaction lookup
        //      INSIDE the handler; no middleware can ask Paystack whether money moved, and
        //      requiring auth('customers') would break guest purchase, which is a real flow
        //      (:613 writes customer_id = 0 for it). #67 item 1 stays OPEN; the forgeable amount
        //      is #68.
        //      -> LotteryTicketWriteGuard
        //
        //   2. `refund_lottery_form_data` DELETES a ticket keyed on the posted code plus the
        //      customer id, with no store predicate -- `PurchaseTicket` is a Workdo model, absent
        //      from config/tenancy.php's `scoped_models`, so it adds no predicate for anyone.
        //      Measured: a refund posted on store A's form returned 302 "Refund sucessfully" and
        //      deleted store B's row. Reachable because `customers` is ONE session guard, not one
        //      per store, so a shopper's id ends up on rows in several stores. An unmatched code is
        //      separately a 500: `->delete()` on null.
        //      -> LotteryRefundOwnershipGuard
        //
        //   3. A LEGITIMATE own-store draw returns 500 AFTER writing, because
        //      LotteryResultController:157 does `$FailTemplate['id']` on null when the merchant has
        //      no 'Lottery Fail' template. Ordinary, not an edge case: the only code that creates
        //      that template is `EmailTemplateDefaultData()`, called from exactly one place -- the
        //      mail-settings screen at LotteryPrizesController:315 -- where sibling modules wire
        //      the same call into a ViewComposer that runs on every render (SpinToWinReward's
        //      ViewComposer:42). A merchant who never opens that screen has no template.
        //      -> LotteryMailTemplatePrerequisite
        //
        // All three are keyed on the CONTROLLER ACTION rather than the uri. P1-INV-17's census
        // missed live routes twice by keying on uri shape -- once on uri words, once on a prefix --
        // and item 1 alone spans eight uris, two with an optional {storeSlug?} segment.
        //
        // Registered on the `web` GROUP, not on the routes: module route files load from
        // `app->booted()`, after routes/web.php, and re-declaring a method+uri there replaces the
        // earlier declaration and silently drops its middleware. The group survives
        // `route:cache`, which stores declared middleware names unexpanded.
        //
        // NOT CLOSED, and recorded rather than implied: a caller who submits the lottery form
        // legitimately may still skip the gateway and call the return URL directly, so the ticket
        // is written unpaid -- that needs the gateway's own signature check, inside the handler.
        // `ticket_price` is also a client-posted hidden input (lottery-form.blade.php:277) that
        // lands in `purchase_tickets.amount`, so the RECORDED amount is forgeable even when the
        // charge is not. And `sendOwnerEmailTemplate:715` resolves the email template with no
        // `created_by`, which is cross-tenant: it is a static call from inside vendored
        // controllers, with no middleware, policy or scope seam between caller and callee, and the
        // only host-side lever -- a global scope on the shared App\Models\EmailTemplate -- would
        // reach every module's template reads and the operator's own management screens. Left to
        // upstream, stated, not quietly dropped.
        $middleware->appendToGroup('web', \App\Http\Middleware\LotteryTicketWriteGuard::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\LotteryRefundOwnershipGuard::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\LotteryMailTemplatePrerequisite::class);
        // P1-SEC-35. The Duo2FA module's `/duologin` logged an ANONYMOUS caller in as any user, the platform operator included, from a
        // forged "Duo response" (EXECUTED: tests/Feature/Security/Duo2FALoginForgeryTest). The module is vendored, so the control is a route
        // guard: a signed-in user, naming themselves in both the request and both halves of the response, on a store whose Duo keys are set.
        $middleware->appendToGroup('web', \App\Http\Middleware\Duo2FALoginGuard::class);
        // P1-SEC-04. Administrative module routes that carried no authentication at all (the census found 452 module routes that answer
        // an anonymous caller; six had a real anonymous effect, EXECUTED in AnonymousAdministrativeModuleRoutesTest). The classification is
        // App\Support\ModuleRouteManifest; RouteCensusGateTest fails when a module route is in neither of its two tables.
        $middleware->appendToGroup('web', \App\Http\Middleware\ModuleAdministrativeRouteGuard::class);

        /*
         * P1-SEC-69 (c). The Campaigns gateway-return handler writes a campaign's store and product
         * from a caller-supplied JSON blob with no ownership test. Those six route keys are
         * `payment-callback` in ANONYMOUS_BY_DESIGN -- a gateway return must stay reachable in the
         * shape the gateway sends it -- so the control is a guard of its own rather than a manifest
         * rule requiring a signed-in user. It short-circuits on any other uri.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\CampaignIntentOwnershipGuard::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\CampaignsCostOwnershipGuard::class);
        // P1-SEC-04 review follow-up: the SpamPrevent and ProductReview storefront handlers wrote customer_id / store_id / status from the body
        // (anonymous comments as any customer with raw HTML, reviews planted into any store). Derived from the session or the slug instead.
        $middleware->appendToGroup('web', \App\Http\Middleware\ModuleStorefrontInputGuard::class);
        // P1-SEC-101. The two vendored Marketing `note_store()` writers put `$request->status` straight onto a `varchar` with no rule, no cast
        // and no enum, so the column holds whatever was posted -- measured through the real route. `packages/workdo/` is not edited here, and
        // the owner's `J440` makes input validation a limb of its own, so the control is a host route-level rule over the enumerated set the
        // module's own radio pair offers. NOT an observer and NOT `required`: see the class for both reasons, each measured.
        $middleware->appendToGroup('web', \App\Http\Middleware\ModuleAdministrativeValueGuard::class);
        // P1-INV-22 item 5. `POST lotteryproduct` -> LotteryPrizesController::store():90-137 writes
        // `lottery_settings` rows whose `lottery_products` is a CALLER-SUPPLIED product id, with no
        // check that the product is the caller's. REPRODUCED BY EXECUTION: a merchant holding
        // `Edit Lottery Setting` posted two repeater rows, one naming their own product and one
        // naming store 2's, and both were written into store 1 with the caller's own ticket_price.
        // The row lands in the attacker's OWN tenant -- `:107` scopes the existing rows by
        // getCurrentStore() and `:114` writes that same store_id -- which is precisely why no
        // store_id predicate in the application notices. The cross-tenant part is the REFERENCE,
        // and it is financial: `lottery_form_data:535` resolves the product with `Product::find()`,
        // no store predicate and `Product` in no scoped_models list, then `:537-539` matches the
        // setting on (store_id, lottery_products) -- so the forged row makes the attacker's own
        // storefront sell tickets for the victim's product at the attacker's price, and the draw
        // awards the victim's product. The guard asks the one question store() never asks.
        //
        // IT DOES NOT PASS THE OPERATOR THROUGH, and this comment used to say it did. That was
        // wrong, and it was the most dangerous thing in the change: it described the guard's FIRST
        // version -- the one removal check R8 withdrew -- at the registration site a future reader
        // consults, so following it would have re-opened the gap R8 found. The three guards that do
        // pass the operator through are ModuleOrderMutationGuard, ModuleResourceOwnershipGuard and
        // LotteryDrawOwnershipGuard, and they are right to, because THEIR handlers let the operator
        // in. This one does not: `:92`'s isAbleTo has no operator limb, so the handler refuses a
        // bare super admin anyway (item 3, a vendored fail-closed defect). A pass-through would
        // therefore have changed nothing observable while leaving a hole for the moment item 3 is
        // fixed -- and that hole is reachable today, because a super admin GRANTED a role carrying
        // the permission does pass isAbleTo. The operator is subject to the ownership rule like
        // anyone else; LotterySettingProductOwnershipTest asserts it twice.
        $middleware->appendToGroup('web', \App\Http\Middleware\LotterySettingProductOwnershipGuard::class);
        /*
         * MASTER PLAN `PRD-005` (GAP-184). THE SAME SHAPE AS THE LOTTERY GUARD ABOVE, on the
         * BundleProduct module's two `Route::resource` declarations.
         *
         * `BundleProductController::store()` and `::update()` write
         * `$bundle_product->product_id = $request->product_id` and
         * `json_encode($request->bundle_products)` with no check that either names a product of the
         * caller's store, and set `store_id = getCurrentStore()` -- so the row lands in the
         * CALLER's own tenant and no store_id predicate anywhere notices. The module's own
         * `ViewComposer::boot()` then reads the members with
         * `Product::whereIn('id', $bundle_product_ids)->get()` -- no store predicate, and `Product`
         * is absent from config/tenancy.php's `scoped_models`, so that call adds none for ANY
         * principal -- and pushes them into the storefront product page through
         * `<x-product-card>`, which prints the product's name, image and price. A forged member id
         * therefore puts another tenant's catalogue entries on a PUBLIC page.
         *
         * NO OPERATOR PASS-THROUGH, for the reason stated at length above the lottery guard: both
         * handlers gate on a module permission with no operator limb, Laratrust has no super-admin
         * bypass, so a bare `super admin` is refused by the handler anyway -- while a pass-through
         * would leave a hole for the moment upstream adds that limb, and for a super admin who has
         * been GRANTED a role carrying the permission.
         *
         * THE WRITE SIDE ONLY, and that bound WAS deliberate: rows written before this guard
         * existed still rendered through the unscoped read above. CLOSED HOST-SIDE 2026-12-02 by
         * `App\View\Composers\BundleProductStorefrontScope` (registered from `ViewServiceProvider`,
         * driven by `BundleProductStorefrontReadTest`), which narrows the members to the store
         * whose page is rendering AND re-resolves the row with the `store_id` the vendored
         * `BundleProduct::where('product_id', ...)` also lacks -- not the override view this note
         * used to name, which could not have seen that second read. The premise test is unchanged.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\BundleProductMemberOwnershipGuard::class);
        // P1-INV-06 (#32). The two vendored "frequently bought together" add-to-cart writers --
        // BoostSalesController@product_cartlist and FrequentlyProductController@product_cartlist --
        // sit in `['web']`-only groups (anonymous, no PlanModuleCheck) and resolve every posted
        // product id with `Product::find()`. `Product` carries no StoreScope AND is absent from
        // config/tenancy.php's scoped_models, so that call adds no predicate for ANY principal: a
        // posted id naming another tenant's product writes a `carts` row under the slug's store
        // priced from the foreign catalogue. MEASURED from both routes, 200 with the row written.
        //
        // TWO CLAIMS THAT WERE HERE AND ARE WRONG, corrected rather than deleted because this is
        // the comment a future reader consults at the registration site -- the same failure this
        // file already documents a few lines above:
        //   - "an id matching no product writes one at price zero (floatval(null))". It does not;
        //     it 500s, because the guest branch has no null guard and reading a property on null
        //     raises. Measured.
        //   - "the two handlers differ only in their success strings". They do not. BoostSales'
        //     braces mis-nest, so it has NO reachable customer branch: a signed-in customer gets
        //     an empty 200 and no row. Its cross-tenant write is live on the guest branch only,
        //     and the unvalidated-`qty` defect is live on FrequentlyProduct only.
        // One guard still covers both, because the keys it reads are read by both and it runs
        // ahead of either. ModuleCartWriteGuardTest pins each of these statements.
        $middleware->appendToGroup('web', \App\Http\Middleware\ModuleCartWriteGuard::class);
        // P1-INV-19. `POST /{storeSlug}/product-bid` writes ALL FOUR of its columns from request
        // input, so any customer with a session on ANY store can forge a bid attributed to another
        // customer on another store's product. AuctionProductController:1600-1603. The
        // authenticated principal is used only for a PRESENCE test at :1582 and then discarded;
        // $storeSlug is used only in the failure redirect; $product at :1585 is assigned and never
        // read. The route's gatherMiddleware() is literally ["web"].
        //
        // MEASURED -- attacker customer 1 in store 1, victim customer 2 in store 2:
        //   POST /store-a/product-bid  product_id=<store B's product>  bid_amount=999999
        //                              customer_id=<victim>  store_id=<attacker's choice>
        //   -> 302 "Your Bid place successfully."
        //      ROW product_id=2 customer_id=2 store_id=1 bid_amount=999999
        //      and store B's displayed maximum went 150 -> 999999, because :1568 and :1635 read
        //      max('bid_amount') keyed on product_id alone.
        //
        // THE FIX DERIVES RATHER THAN REFUSES, because the module's own form
        // (place_bid.blade.php:312-314) posts customer_id = the signed-in customer and
        // store_id = $product->store_id -- both values the server already holds. Middleware
        // rewrites them with $request->merge(), which the handler then reads through
        // Request::__get -> all(). It also enforces the bid rule the module only ever enforced in
        // the browser: an HTML `min` and a JS border recolour that does not block submit, with a
        // controller validator asking only `required`.
        //
        // IT NOW RESTRICTS WHICH STORE'S PRODUCT MAY BE BID ON. CORRECTED 2026-11-11 (issue #136),
        // and the paragraph that stood here said the exact opposite, so read this one.
        //
        // What it used to say: "IT DOES NOT RESTRICT WHICH STORE'S PRODUCT MAY BE BID ON,
        // deliberately ... A slug-versus-store check would add nothing (the attacker can already
        // see the product) and would refuse a real flow." That was a reasoned position, not an
        // oversight: `customers` is one session guard and storefronts are public, so the forgery
        // was closed by DERIVING store_id from the product row rather than by refusing the request.
        //
        // The owner decided otherwise in #136: "Resolve store context from the validated
        // route/storefront ... ensure the selected auction and bid target match the store." The
        // guard now also refuses when getRouteStoreId() is null or differs from the product's
        // store_id. The derivation is UNCHANGED and still runs -- the refusal is an addition, not a
        // replacement, so this is a pure tightening.
        //
        // The old paragraph's "would refuse a real flow" was measured and is not the case:
        // AuctionProductController::product_detail() resolves the product with a store_id
        // predicate, so a storefront only ever shows its own auction products, and the bid form
        // posts that same store's slug. A cross-store bid only arrives hand-crafted.
        //
        // WHAT IS STILL NOT RESTRICTED, so nobody mistakes the scope: the check is ROUTE store vs
        // PRODUCT store, NOT customer store vs product store. A customer registered at store A may
        // still bid on store B's product by posting to /store-b/product-bid, which is
        // indistinguishable from a genuine visit. That is deliberate and is the half of the old
        // paragraph that survives.
        //
        // NOT CLOSED: rows already written before this guard. A forged bid in the table still
        // counts toward max('bid_amount'), which has no store predicate in the vendored reads. A
        // reconciliation pass belongs with the P1-OWN-07 data-residue work, not here.
        $middleware->appendToGroup('web', \App\Http\Middleware\AuctionBidIdentityGuard::class);
        // S39-3 / P1-INV-16 (#61): `AuctionProductOrder::product_return()` restocks
        // `Product::find($request->product_id)` and `ProductVariant::where('product_id', $request->product_id)`
        // -- the row comes from the REQUEST, not from the order -- and `Product` is absent from
        // config/tenancy.php's `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the lookup
        // carries no predicate for any principal. `ModuleOrderMutationGuard` above authorises the auction ORDER
        // the request names and its own docblock says it cannot authorise this second row; that is what this
        // guard adds, for that one uri. REGISTERED AFTER IT ON PURPOSE: the order and permission questions are
        // then answered first, so this guard's refusal reason is only ever reached by a caller already
        // authorised for the order -- which is what lets a test tell the two 403s apart. The path is LATENT
        // today for three measured reasons (the loop shape faults, the non-variant restock is `+= null`, and
        // `auction_product_orders` has no `final_price`/`return_price` column), every one of them asserted in
        // tests/Feature/Security/AuctionReturnRestockLatencyTest -- and the stock write LANDS AND COMMITS
        // before the money save fails, so a loop-shape fix alone arms the cross-tenant variant restock.
        $middleware->appendToGroup('web', \App\Http\Middleware\AuctionReturnProductOwnershipGuard::class);
        // GAP-322: `AuctionProductOrder::order_status_change()` is the first-party writer's whole branch chain hand-copied
        // over `auction_product_orders` with LOOSE comparisons and NO call to FulfilmentStateMachine -- so it carries GAP-321's
        // boolean (`{"delivered": true}` ran the cancel arm, 0 -> 2 with cancel_date stamped, measured on the live door) AND a
        // defect the host writer never had: no from-state rules at all beyond two ad-hoc checks, so a CANCELLED order was
        // shipped (2 -> 6) and a DELIVERED one moved back to pickedup (1 -> 5). Vendored, so the control is here. REGISTERED
        // AFTER ModuleOrderMutationGuard AND THE RETURN GUARD ON PURPOSE: the row and permission questions are answered first,
        // so a cross-tenant caller gets their 403 and never reads a business-rule sentence. Unlike those two this guard answers
        // 200 with {status: error, message} -- the shape the vendored handler's own two refusals and the first-party
        // refuseIllegalTransition() already use -- because its question is a business rule, not authorization, and a new
        // refusal STATUS on a path a client calls is a user-visible regression. LATENT today only because `auction:order` is
        // unscheduled by owner decision D-03; GAP-322's disposition is "MUST CLOSE BEFORE D-03 IS REVISITED". See the class for
        // the four things it deliberately does not do, including the vendored `return` arm's HTTP 500 (it writes `return_date`
        // and `return_status`, columns this table does not have), which is registered separately and NOT masked here.
        $middleware->appendToGroup('web', \App\Http\Middleware\AuctionOrderStatusTransitionGuard::class);
        // P1-SEC-70: the two vendored sign-in settings handlers (SignInWithFacebook, SignInWithLinkedIn) delete the file named by the
        // OLDEST `<provider>_sign_in_image` row -- `Setting::where(['name' => ...])->first()`, no store predicate, `Setting` is not in
        // config/tenancy.php's scoped_models -- so every later tenant's save deleted the first tenant's image, and a merchant who writes their
        // own row (the Store Setting handlers take every posted name) could name any file under uploads/. The modules are vendored and are not
        // edited, and a route re-declared in routes/web.php would lose the route (the addons register theirs from `booted()`), so the control is
        // here: for a POST to those two routes the `File` facade's root is a StoreBoundFilesystem that carries out a delete under uploads/
        // only for the signed-in user's own store. See the class for what it does not do.
        $middleware->appendToGroup('web', \App\Http\Middleware\SignInImageDeleteGuard::class);

        /*
         * PHASE 06, item 2A. A SUSPENDED ACCOUNT'S EXISTING SESSION IS ENDED ON EVERY REQUEST.
         *
         * Measured: suspension was enforced at exactly two places in the application, and both are
         * login FORMS -- `Auth\AuthenticatedSessionController:68` and `:72` for a `User`,
         * `Customer\Auth\CustomerLoginController:862` for a `Customer`. Nothing read either flag
         * again afterwards, so a principal who was already signed in when the flag was flipped kept
         * working indefinitely: the operator's only account-suspension control had no effect after
         * sign-in. The token half of the same defect is closed in `CustomAuth`.
         *
         * Appended to `web` so it runs after `StartSession` and can see the session at all, which is
         * the same seam the 22 guards above it use. It logs the suspended principal out of THAT
         * guard and lets the request continue -- Laravel's own `auth` middleware then redirects an
         * unauthenticated visitor away from a protected route, so there is nothing to redirect or
         * abort here and no loop to design.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\SuspendedAccountGuard::class);

        /*
         * AND IT MUST RUN BEFORE `Authenticate`, WHICH APPENDING ALONE DOES NOT ACHIEVE.
         *
         * MEASURED, AFTER THE FIRST VERSION OF THIS GUARD PRODUCED A 500. `Authenticate` is in
         * Laravel's middleware PRIORITY list and this guard is not, so the sort put `Authenticate`
         * at position 6 and the guard at 31 -- i.e. `auth` passed on a principal the guard then
         * logged out, and the controller ran with `auth()->user()` null. On `/dashboard` that is a
         * null dereference: HTTP 500 instead of a redirect, which is WORSE than the defect being
         * fixed, and the probe that found it printed `auth('web')->check() === false` next to
         * `status: 500`.
         *
         * THE ANCHOR IS THE INTERFACE, NOT `Authenticate`, and that is not a style choice. Laravel's
         * priority list holds `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` -- the
         * INTERFACE the concrete middleware implements -- so anchoring on
         * `Illuminate\Auth\Middleware\Authenticate::class` matches nothing, and
         * `addToMiddlewarePriorityBefore()` then falls back to appending at the END of the list. That
         * is exactly what the first attempt did: the guard landed at position 12 of 13, after the
         * auth entry it was meant to precede, and the 500 above persisted with no error to say the
         * registration had not taken. Printed the live list to find it.
         *
         * `prependToPriorityList()` inserts the guard immediately before that entry, which is after
         * `StartSession` in the same list -- so the session exists when the guard reads it, and
         * `Authenticate` sees the logged-out state and issues its own redirect. That is what lets the
         * guard stay a plain `logout()` with no redirect logic of its own: the framework already
         * knows where to send an unauthenticated visitor, per guard, and reimplementing that was the
         * alternative worth avoiding.
         */
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\SuspendedAccountGuard::class
        );

        /*
         * PHASE 06, item 2(B). A SWITCHED-OFF APPLICATION'S AUTHENTICATED ROUTES ARE REFUSED.
         *
         * Measured: `PackageServiceProvider:47` loads every module regardless of `is_enable`, so
         * disabling an application removed nothing -- 1,464 of the 3,058 routes in the table are
         * owned by a module, across 68 modules, and all of them stayed mounted. The guard's own
         * docblock has the counts, why this is a request guard rather than a filter at the loader,
         * and which part of the boundary is an owner decision rather than engineering's.
         *
         * BOTH GROUPS, and that was measured rather than assumed: 18 of the 1,464 module routes sit
         * OUTSIDE `web` -- LynomiaChat's 8 commerce endpoints, CartQuantityControl's 8, and one each
         * from LandingPage and ProductsPDF. A `web`-only registration would have missed them.
         *
         * No priority entry: unlike the suspension guard this one does not log anybody out, so it
         * does not matter whether it runs before or after `Authenticate`.
         *
         * THE REST OF THIS NOTE USED TO SAY "It reads the ROUTE, not the session", AND THAT IS NO
         * LONGER TRUE -- corrected after independent review rather than deleted, because the order
         * now has two measurable consequences and a reader needs both:
         *
         *   1. ROUTE-LEVEL MIDDLEWARE RUNS AFTER THIS GROUP'S. Campaigns declares its payment writer
         *      inside `PlanModuleCheck:Campaigns`, so for that module this guard decides first and
         *      the module's own entitlement gate refuses afterwards --
         *      `ModulePaymentFlows::completionIsEntitlementGated()` exists because of it, and
         *      without it the boundary recorded a payment as honoured that was then refused.
         *   2. IT RUNS AFTER `LotteryTicketWriteGuard::class` AND
         *      `CampaignIntentOwnershipGuard::class` in this same `append()` list -- CITED BY CLASS,
         *      NOT BY LINE: the two numbers that used to stand here, `:280` and `:299`, were both
         *      stale by the time an independent review read them on 2026-12-16 (the registrations
         *      had moved to 300 and 319), which is the drift CLAUDE.md records for every absolute
         *      line citation. Both of them redirect a session-less return before it is reached, so
         *      the expired-session case this guard records is recorded for Donation only. Moving this
         *      guard earlier would widen that, and would also move it ahead of two ownership checks
         *      -- which is a decision, not a tidy-up, and is not taken here.
         *
         * It reads the session (the payer's own payment reference) and writes one key of its own,
         * so it must stay after `StartSession`. Appending to the group puts it there.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\DisabledModuleRouteGuard::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\DisabledModuleRouteGuard::class);

        /*
         * `IAM-003` — TWO-PERSON APPROVAL FOR DANGEROUS OPERATOR ACTIONS.
         *
         * Recovered decision text (`docs/development/master-plan/DECISION-ID-REGISTER.md:239`):
         * *"موافقات ثنائية للإجراءات الخطرة."*
         *
         * APPENDED TO THE GROUP AND NOT DECLARED ON THE ROUTE, which is CLAUDE.md's rule rather
         * than convenience: "Later route declarations replace earlier ones for the same
         * method+URI, silently dropping the earlier middleware." The governed handler is
         * `PlanController@planDisable`, whose route this workstream does not own; a group
         * registration survives a re-declaration of it, and survives `route:cache` too, because
         * the cache stores declared middleware NAMES unexpanded.
         *
         * INERT ON EVERY OTHER REQUEST, and inert on ALL of them on a stock install:
         * `config/operator_approvals.php`'s `enforced` is false by default (its header gives the
         * measured reason — one seeded operator account makes enforcement a lockout), so this
         * middleware's first test short-circuits. It keys on `$route->getActionName()` rather than
         * on the URI, because the skill records four censuses in this repository that missed what
         * they claimed to cover by keying on spelling.
         *
         * It reads nothing from the session and writes nothing to it, so its position after
         * `StartSession` is incidental rather than required — but it DOES read `auth()->user()`,
         * which needs the session, so it must not be moved ahead of it.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\RequiresTwoPersonApproval::class);
        /*
         * `IAM-001` — FINE-GRAINED PERMISSIONS FOR SUPER ADMIN STAFF.
         *
         * Recovered decision text (plan section **06-G**, the IAM table, row 1):
         * *«صلاحيات دقيقة لموظفي Super Admin.»* — fine-grained permissions for Super Admin staff.
         *
         * INERT ON EVERY REQUEST BY ANY PRINCIPAL THAT EXISTS ON A STOCK INSTALL. The middleware
         * returns `$next($request)` unless the `web`-guard principal is a `User`, IS a platform
         * operator, AND holds a row in `operator_capability_grants`.
         * `PermissionTableSeeder::run()` creates exactly one `super admin` and no path in the
         * application writes that type, so that table is empty until somebody delegates and the
         * scoped operator is a NEW kind of principal. That is why re-gating 68 routes was safe
         * here where `PHASE-06-IAM-FAMILY.md` §3 judged the blast radius too large: no existing
         * principal's answer can change.
         *
         * A SEPARATE MIDDLEWARE AND NOT A CLAUSE INSIDE `PlatformOperatorOnly`, for three reasons
         * stated at length in `OperatorCapabilityGate`'s own header. The short form: reversing that
         * middleware's operator-first ordering is a lockout rather than a tightening
         * (`FinancePermission` did it once already), the surface to confine is BIGGER than the
         * routes it gates (`PlanController@destroy`'s gate is in the handler, which `IAM-003` §4.1a
         * measured as the shape a surface census cannot see), and the skill's §5 rule is to append
         * to the group rather than re-declare a route — a module's own declaration would win the
         * method+uri slot and the middleware would silently disappear.
         *
         * ON `api` AS WELL AS `web`, like `DisabledModuleRouteGuard` and for the same kind of
         * reason: `StoreFinanceController::addBalanceApi()` and `::deductBalanceApi()` credit and
         * debit a merchant's wallet on `api/admin` routes the shipped Flutter app reaches, and
         * `CustomAuth` logs a `User`'s Sanctum token into the `web` guard — so an operator's API
         * request is found by the same `auth('web')` read.
         *
         * AFTER `RequiresTwoPersonApproval`, and the order is not arbitrary. That middleware asks
         * "did a second person agree to this effect"; this one asks "may this person ask at all".
         * A principal with no right to the screen should be refused for that reason rather than
         * told an approval is pending for an action they cannot take — but the opposite order is
         * not a hole either, because the approval mechanism produces no effect at request time. An
         * appended group member runs in registration order on the way in, and a case asserts this
         * line's position rather than trusting it.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\OperatorCapabilityGate::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\OperatorCapabilityGate::class);
        /*
         * `GAP-962` (`F-7`). THE ONLY WRITER OF THE REFERRAL COMMISSION RULE ASKED NO PERMISSION.
         *
         * `ProductAffiliateController::store()` is the sole write to `affiliate_settings` and
         * checks nothing, while `index()` three methods above it requires
         * `Manage Affiliate Product` -- so any authenticated `web` principal of an entitled store
         * could set that store's commission rate, which `ReferralRewards` reads on every rewarded
         * order. Registered on the GROUP for the reason given at length below: the addon declares
         * its routes from `$this->app->booted()`, after routes/web.php, and packages/workdo/ must
         * not be edited. Operator first, then the module's own permission; inert unless the
         * MATCHED route is one of the three `productaffiliate` write routes.
         *
         * BEFORE THE RANGE GUARD, DELIBERATELY. A principal with no right to touch this setting at
         * all should be refused for that reason, not told which bound their value missed. An
         * appended group member runs in registration order on the way in, so this line's position
         * above the next one is the ordering, and a test asserts it rather than trusting it.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\AffiliateSettingsPermissionGuard::class);
        /*
         * `GAP-962` (F2). THE SILENT CLAMP THE PRECISION WIDENING MOVES TO WRITE TIME.
         *
         * `affiliate_settings.percentage` becomes `decimal(5,2)` (max 999.99) while its only writer
         * is the vendored `ProductAffiliateController::store()`, whose rule for that field is
         * `'required'` and nothing else -- so on production's `'strict' => false` connection a
         * merchant posting 5000 is CLAMPED to 999.99 with a warning, silently rewriting their own
         * stored configuration. Registered on the GROUP for the reason `BulkDeleteTenantGuard`
         * above gives at length: the addon registers its routes from `$this->app->booted()`, after
         * routes/web.php is read, so a host re-declaration loses route matching and the guard would
         * silently not apply -- and packages/workdo/ must not be edited. Inert unless the MATCHED
         * route is `productaffiliate.store`/`.update`; the bounds are read from
         * `ReferralPrecisionSchema::TARGETS` rather than restated. It NARROWS a money rule's
         * configurable range, which is named in the migration and reserved to the financial review.
         */
        $middleware->appendToGroup('web', \App\Http\Middleware\AffiliateRateRangeGuard::class);
        // SEC-R1-02 / R2-07 / NEW-throttle-bypass: the RateLimiter named 'api'
        // is defined at app/Providers/RouteServiceProvider.php:27-29 but was
        // never applied to the 'api' middleware group, so it was dead code and
        // all 211 API route declarations were unthrottled. 120/min is a
        // deliberately generous starting value -- APILog and AdminApiLog
        // already instrument the traffic, so tune it down from real logs.
        $middleware->throttleApi('120,1');
        // Exclude specific routes from CSRF protection
        $middleware->validateCsrfTokens(
            except: [
                'iyzipay/callback/*',
                '/aamarpay/*',
                '*/aamarpay/callback?*',
                '*/get-payment-paytm',
                '*/get-payment-aamarpay?*',
                '*/get-payment-iyzico',
                'plan-get-phonepe-status',
                '*/store-payment-phonepe',
                '*/get-donation-payment-paytm',
                '*/get-donation-payment-iyzipay',
                '*/get-donation-payment-aamarpay',
                'plan-easebuzz-payment-notify*',
                '*get-payment-easebuzz*',
                // P1-SEC-01 item D. `'/login'` WAS HERE AND IS DELETED. It made `POST /login`
                // -- the MERCHANT AND OPERATOR login -- exempt from CSRF, which is login CSRF:
                // an attacker can log a victim into the ATTACKER'S account and then observe or
                // capture whatever the victim does in it. `inExceptArray()` trims the slashes, so
                // the leading one did not make the entry dead.
                //
                // MEASURED BOTH WAYS, by two independent agents on a patched tree: with the entry
                // present, `POST /login` with NO token succeeds; with it deleted, the full real
                // flow still works -- GET /login, scrape the 40-char `_token`, POST -> 302
                // /dashboard, GET /dashboard -> 200 rendering the user's name. The form already
                // emits `@csrf` (resources/views/auth/login.blade.php:38), so the token was always
                // being sent and always being ignored. Nothing depended on the exemption.
                //
                // `'/duologin'` is LEFT ALONE deliberately: it is a different route with a
                // different caller, and nothing in this item measured it.
                //
                // The acceptance criterion as filed asked that the exemption "not be satisfied by
                // a prefixed or localised path". That half was already true and is not the defect:
                // `inExceptArray` matches with `Str::is`, which honours only `*`, so `ar/login` and
                // `{storeSlug}/login` never matched. The defect was the bare path itself.
                '/duologin',
                'plan-get-Powertranz-status*',
                'store-get-Powertranz-status*',
                'campaigns-card-payment/',
                'campaigns-Powertranz',
                'plan-payfast-payment',
                '/plan/sslcommerz/status/*',
                '*/get-payment-sslcommerz',
                '*/checkout',
                '*/get-ticket-payment-paytm',
                '*/get-ticket-payment-aamarpay',
                'join_us/store/',
              'store/paymera/trigger/*',
              'delivery-syria/status',
            ] // Add your routes here
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();