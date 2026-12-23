<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Classes\Module;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use App\Listeners\EnforceLotteryTicketPrice;
use App\Listeners\NormaliseRewardRedemptionFlag;
use App\Listeners\RecordLoyaltyPointAttribution;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Observers\CustomerLoyaltyPointObserver;
use App\Observers\OrderObserver;
use App\Observers\ProductImageVariantObserver;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * PHASE 03 M4-5. `scoped`, NOT `singleton`: this holds an unpublished draft, and a
         * singleton survives between requests in a worker that keeps the application alive
         * (Octane, queue workers). A draft leaking into an anonymous shopper's request is the one
         * failure the preview slice exists to prevent, and shared state is how it would happen.
         */
        $this->app->scoped(\App\Support\Theme\ThemePreviewContext::class);

        /*
         * `P01-D2`. `scoped` FOR THE SAME REASON AS THE LINE ABOVE, and here it is a money control.
         *
         * This carries the durable gateway-return claim from `GuardsGatewayReturn` (which must take
         * it BEFORE the order exists) to `OrderObserver::created()` (which can only bind it AFTER).
         * A `singleton` survives between requests in a worker that keeps the application alive, so
         * one shopper's capture could be bound to the NEXT shopper's order -- a cross-customer
         * financial record, which is worse than the replay the claim exists to refuse. `scoped` is
         * discarded per request, and `PendingGatewayClaim::take()` is single-use on top of that.
         */
        $this->app->scoped(\App\Support\Commerce\PendingGatewayClaim::class);

        /*
         * `P04-P6-05`. THE PROVIDER CONVERSATION OF THE REFUND RAIL, BOUND BY INTERFACE SO A TEST
         * CAN SUBSTITUTE IT -- which in this container is a safety control and not a convenience.
         *
         * CLAUDE.md records that `https_proxy` is set here and a payment provider's host is not in
         * `no_proxy`, so a `curl_exec()` from a test really reaches the internet; a lane acting on
         * a document that said otherwise sent a fabricated bearer token to a live payment provider.
         * `App\Services\Payments\Refunds\StripeRefundDriver` therefore talks to
         * `StripeRefundApi` and never to `\Stripe\StripeClient`, and the only class that touches
         * the network is the thin implementation bound here.
         *
         * `bind` AND NOT `singleton`: the implementation is stateless and builds a client per call
         * from the SECRET THE CALLER PASSED, because every store has its own Stripe account and a
         * process-global key -- which is what `\Stripe\Stripe::setApiKey()` sets on the charging
         * path -- is the shape in which one merchant's refund goes out on another's account.
         */
        $this->app->bind(
            \App\Services\Payments\Refunds\StripeRefundApi::class,
            \App\Services\Payments\Refunds\StripeSdkRefundApi::class
        );

        /*
         * THE SECOND RAIL'S PROVIDER CONVERSATION, bound for exactly the same reason and with the
         * same `bind` rather than `singleton`: every store has its own Braintree merchant account,
         * and `Braintree\Configuration`'s static setters -- which the SDK's own
         * `Transaction::refund()` facade reads -- are process-global, the shape in which one
         * merchant's refund goes out on another's account.
         *
         * `App\Services\Payments\Refunds\BraintreeSdkRefundApi` is the only class in that rail
         * that names `\Braintree\Gateway`, asserted by a comment-stripped source census in
         * `BraintreeGatewayRefundTest`.
         */
        $this->app->bind(
            \App\Services\Payments\Refunds\BraintreeRefundApi::class,
            \App\Services\Payments\Refunds\BraintreeSdkRefundApi::class
        );

        /*
         * THE THIRD RAIL'S PROVIDER CONVERSATION. `bind` for the same reason again, and here the
         * reason is the sharpest of the three: `Mollie\Api\MollieApiClient` holds the API KEY ON
         * THE INSTANCE, so a `singleton` would carry whichever store's key was set last and a
         * refund would be drawn from another tenant's Mollie account. The implementation builds a
         * client per call from the credential it was passed.
         *
         * `App\Services\Payments\Refunds\MollieSdkRefundApi` is the only class in that rail
         * that names `MollieApiClient`, asserted by a comment-stripped source census in
         * `MollieGatewayRefundTest`.
         */
        $this->app->bind(
            \App\Services\Payments\Refunds\MollieRefundApi::class,
            \App\Services\Payments\Refunds\MollieSdkRefundApi::class
        );

        /*
         * THE FOURTH RAIL'S PROVIDER CONVERSATION. `bind` for the same reason a fourth time, and
         * here the reason is the sharpest yet AND it is measured rather than inferred:
         * `Xendit\Configuration::getDefaultConfiguration()` is a PROCESS-GLOBAL SINGLETON
         * (`private static $defaultConfiguration`) and EVERY generated API object's constructor
         * falls back to it, while `RefundApi::setApiKey()` writes into whatever configuration the
         * object holds. So a `singleton` here -- or a bare `new RefundApi()` anywhere -- would set
         * one store's key for every later Xendit object in the process, which is the shape in which
         * one merchant's refund goes out on another's account. `Configuration::setXenditKey()` is
         * that mistake as a one-liner, and `App\Xendit\Xendit::setApiKey()` (the in-app legacy
         * client the CHARGE uses) is static too.
         *
         * `App\Services\Payments\Refunds\XenditSdkRefundApi` builds a FRESH `Configuration` per
         * call from the credential it was passed and touches neither static; it is also the only
         * class in that rail that names a Xendit client, both halves asserted by
         * `XenditGatewayRefundTest`.
         */
        $this->app->bind(
            \App\Services\Payments\Refunds\XenditRefundApi::class,
            \App\Services\Payments\Refunds\XenditSdkRefundApi::class
        );

        /*
         * THE FIFTH RAIL'S PROVIDER CONVERSATION. `bind` a fifth time -- and this is the one rail of
         * the five where the reason is NOT a process-global: Authorize.Net takes its credential as a
         * `MerchantAuthenticationType` object on the request and its environment as an argument to
         * `executeWithApiResponse()`, both per call. The binding exists for the OTHER reason the
         * four above also have, which on this rail is the whole of it: the implementation is the
         * only class that names the SDK, so no test can reach `api2.authorize.net` -- and what a
         * test would reach there is a `refundTransaction`, which is why this seam is not optional.
         * CLAUDE.md §3 records what happened the last time a lane believed this container makes no
         * outbound call to a payment provider.
         *
         * `App\Services\Payments\Refunds\AuthorizeNetSdkRefundApi` is that class, asserted by a
         * comment-stripped source census in `AuthorizeNetGatewayRefundTest`.
         */
        $this->app->bind(
            \App\Services\Payments\Refunds\AuthorizeNetRefundApi::class,
            \App\Services\Payments\Refunds\AuthorizeNetSdkRefundApi::class
        );

        /*
         * THE SIXTH RAIL'S PROVIDER CONVERSATION. `bind` a sixth time, and here the process-global
         * reason returns in its sharpest form: `Midtrans\Config::$serverKey` and
         * `Config::$isProduction` are PLAIN STATICS the SDK's `Transaction` methods read directly,
         * so there is no per-object configuration to build as Xendit's rail does -- the only control
         * is to set the key immediately before each call from the credential passed in. A merchant's
         * refund going out on another tenant's Midtrans account is the shape this prevents, and the
         * environment is pinned to sandbox to match the charge, which `processMidtrans()` hardcodes.
         *
         * `App\Services\Payments\Refunds\MidtransSdkRefundApi` is the only class in that rail that
         * names `\Midtrans`, asserted by a comment-stripped source census in `MidtransGatewayRefundTest` --
         * and on this rail, as on the others, a provider call written into the driver would reach
         * `api.sandbox.midtrans.com` from a test run.
         */
        $this->app->bind(
            \App\Services\Payments\Refunds\MidtransRefundApi::class,
            \App\Services\Payments\Refunds\MidtransSdkRefundApi::class
        );

        /*
         * THE SEVENTH RAIL'S PROVIDER CONVERSATION. `bind` a seventh time, and iyzico sits at the
         * opposite end of the spectrum from the sixth: `Iyzipay\Options` is an ordinary object
         * passed into every call, so `App\Services\Payments\Refunds\IyzipaySdkRefundApi` builds a
         * fresh one per call from the credential it is handed and touches nothing global -- Xendit's
         * position rather than Midtrans's. It is `bind` and not `singleton` all the same, because
         * nothing should be able to acquire a long-lived object that has remembered one store's
         * keys, and the three credentials (`iyzipay_private_key` -> `apiKey`,
         * `iyzipay_secret_key` -> `secretKey`, `iyzipay_mode` -> the base URL) come from the
         * CAPTURE's own store, resolved from `order_gateway_references`.
         *
         * `App\Services\Payments\Refunds\IyzipaySdkRefundApi` is the only class in that rail that
         * names `\Iyzipay`, asserted by a comment-stripped source census in `IyzipayGatewayRefundTest`
         * -- and on this rail, as on the others, a provider call written into the driver would reach
         * `sandbox-api.iyzipay.com` from a test run, on a REFUND.
         */
        $this->app->bind(
            \App\Services\Payments\Refunds\IyzipayRefundApi::class,
            \App\Services\Payments\Refunds\IyzipaySdkRefundApi::class
        );

        /*
         * `J28` / `GAP-1193`. `scoped` FOR THE SAME REASON AS THE TWO LINES ABOVE, and it is the
         * third money control in this shape.
         *
         * This remembers which `(subject, plan)` expiries THIS request has already written, so
         * `RenewalAnchor` can refuse to measure a new period from an expiry the same request
         * produced. Ten handlers called `User::assignPlan()` twice in one block for one purchase,
         * and since `J28` the second call anchors on the first call's expiry: one legitimate
         * activation granted two periods.
         *
         * A `singleton` would survive between requests and between queued jobs in a worker that
         * keeps the application alive, and the failure would point the OTHER way -- a merchant's
         * genuine renewal next month refused the unused days `J28` exists to preserve. `scoped` is
         * discarded per request and by the queue worker's own `forgetScopedInstances()`.
         * `OnePurchaseGrantsOnePeriodTest::test_the_granted_period_ledger_is_forgotten_at_a_scope_boundary`
         * drives that call rather than reading the container's protected property.
         */
        $this->app->scoped(\App\Support\Saas\GrantedPeriodLedger::class);

        // P1-SEC-77. `decrypt()` is `unserialize()` with no class restriction, APP_KEY is in git history, and over a hundred call sites hand it a value from the
        // request: an object-injection door at every one. The framework registers its encrypter before any app provider, so this EXTENDS that singleton (the key,
        // the cipher and the previous keys come from it) with one whose `decrypt()` hands PHP nothing but plain data and refuses the rest as a tampered payload.
        // See ObjectFreeEncrypter for what the application encrypts (ids and arrays of scalars) and why nothing legitimate can notice.
        $this->app->extend('encrypter', function (\Illuminate\Encryption\Encrypter $encrypter, $app) {
            return (new \App\Support\Security\ObjectFreeEncrypter($encrypter->getKey(), $app['config']['app.cipher']))
                ->previousKeys($encrypter->getPreviousKeys());
        });

        // P1-SEC-75. The Helpdesk module's ticket list builds the name, subject, creator, category and status cells as raw markup (`rawColumns`) from text a merchant typed. The
        // controller injects the module's class, so binding the subclass that escapes those cells over it is what changes what the operator's browser is handed. Bound by NAME:
        // nothing here loads either class, so this costs nothing while the module is off.
        $this->app->bind(\Workdo\Helpdesk\DataTables\HelpdeskData::class, \App\DataTables\SafeHelpdeskData::class);
        // ... and the module's category and status lists, whose colour swatch writes a stored value into a `style` attribute of a raw column (the operator's pages)
        $this->app->bind(\Workdo\Helpdesk\DataTables\HelpdeskCategoryData::class, \App\DataTables\SafeHelpdeskCategoryData::class);
        $this->app->bind(\Workdo\Helpdesk\DataTables\HelpdeskStatusData::class, \App\DataTables\SafeHelpdeskStatusData::class);

        // P1-SEC-69. The Campaigns module's list applies its tenant predicate only when `users.type` is the literal 'admin' -- a merchant OWNER's type -- so a merchant's STAFF were served
        // every tenant's campaigns, and the expiry loop at the end of that same query wrote to every row it returned. Measured by driving the route with the module loaded. Bound by NAME for
        // the same reason as the three above: nothing here loads either class, so this costs nothing while the module is off.
        $this->app->bind(\Workdo\Campaigns\DataTables\AllCampaignsData::class, \App\DataTables\TenantScopedCampaignsData::class);

        // P1-SEC-96. The Marketing module's appointment list declares `name` in `rawColumns()` and fills it with `ucfirst($row->name)` -- and that column is written by the module's
        // PUBLIC booking form, which validates nothing, so a visitor with no account chose the markup the merchant's own screen rendered. The controller type-hints the module's
        // DataTable, so the subclass that escapes that one cell is what it is handed. Bound by NAME, for the same reason as the four above.
        //
        // P1-SEC-98 extended that subclass and added the one below. BOTH Marketing lists also declare `status` raw and concatenate it into their own badge, and BOTH writers --
        // `Workdo\Marketing\app\Http\Controllers\AppointmentController::note_store()` and `Workdo\Marketing\app\Http\Controllers\ContactController::note_store()` (spelled in full: the host has a `ContactController` of its own, so a bare
        // citation resolves to the wrong class) -- assign `$request->status` to a `varchar` column with no validation, behind one edit
        // permission. The badge and the data arrive from the vendored closure as ONE string, so there is nothing to escape without re-emitting the markup: each subclass now
        // REBUILDS `dataTable()` on the `SafeHelpdeskData` pattern, keeping the vendored markup and raw-column set and putting `e()` round the data.
        $this->app->bind(\Workdo\Marketing\DataTables\AppointmentDataTable::class, \App\DataTables\SafeMarketingAppointmentData::class);
        $this->app->bind(\Workdo\Marketing\DataTables\MarketingContactDataTable::class, \App\DataTables\SafeMarketingContactData::class);

        // PRD-005 (GAP-184), the last of the historical bundle READ. The BundleProduct module's list is store-scoped at the ROW level (`query()` filters `store_id`) and unscoped at the CELL
        // level: both `editColumn` closures resolve a product by a BARE id (`\App\Models\Product::find()`), and `Product` is absent from `config/tenancy.php`'s `scoped_models`, so that
        // reaches every tenant's catalogue. A row written before BundleProductMemberOwnershipGuard existed can name another tenant's product -- as a member or as the PARENT -- so the
        // merchant's own list printed that tenant's product name. The subclass REBUILDS `dataTable()` (it must not call parent::dataTable(): yajra keeps every registered closure, so the
        // vendored unscoped cells would still run) and leaves the vendored `query()`, columns and HTML builder alone. Bound by NAME, for the same reason as the five above.
        $this->app->bind(\Workdo\BundleProduct\DataTables\BundleProductData::class, \App\DataTables\TenantScopedBundleProductData::class);

        // P1-SEC-98. The SAME module declares `status` raw on BOTH its appointment and its contact list and builds its own badge markup around
        // `ucFirst($row->status)` -- while `AppointmentController::note_store()` and `Workdo\Marketing\app\Http\Controllers\ContactController::note_store()` each write `$row->status =
        // $request->status` unvalidated into a `varchar` that is not an enum, behind one edit permission. So a staff member chose the markup their
        // owner's list renders (the staff-to-owner direction P1-SEC-80 round 3 established). P1-SEC-96's fix escaped `name` and deliberately left
        // `status`, on a stated reason that did not hold: the module builds markup AROUND the request-written string. The appointment subclass above
        // now rebuilds that badge too; this is the contact list's, which had no override at all. Bound by NAME, like the five above.
        $this->app->bind(\Workdo\Marketing\DataTables\MarketingContactDataTable::class, \App\DataTables\SafeMarketingContactData::class);

        /*
         * GAP-138 / P04-P5-04. Three VENDORED payment services ask Tap to POST the Benefit charge --
         * amount, currency, the payer's name and email, and the charge id the return paths treat as
         * proof of payment -- to `https://webhook.site/fd8b0712-...`, a public bin whose URL is
         * committed in this repository and in its git history. The two first-party copies were
         * removed under P4-F046; these are the remainder, and `packages/workdo/` must not be edited.
         *
         * All three controllers take their payment service by CONSTRUCTOR INJECTION, so binding a
         * host subclass over the vendored name is what the controller is handed. Each subclass
         * overrides the public `process()`, takes the `Benefit` branch itself with `post.url` set to
         * `''`, and delegates every other gateway to `parent::process()`. `processBenefit()` is
         * private in all three, so it cannot be overridden directly.
         *
         * `''` removes the bin WITHOUT choosing a destination -- that is the OPEN owner escalation
         * P1-SEC-55 and `ModuleBenefitCallback` deliberately does not pre-empt it.
         *
         * Bound BY NAME from one list, for the same reason as the four above: `::class` on an
         * imported name is a compile-time string, so nothing here loads either class and this costs
         * nothing while the modules are switched off.
         */
        foreach (\App\Support\Modules\ModuleBenefitCallback::OVERRIDES as $vendored => $hostOverride) {
            $this->app->bind($vendored, $hostOverride);
        }

        /*
         * J43. `Milon\Barcode\DNS1D::getBarcodeHTML()` interpolates its `$color` argument into
         * `style="background-color:…"` with no escaping, and `ProductBarCode` hands it the stored
         * `barcode_color` setting at two sites: the STOREFRONT CART (via
         * `front_end/hooks/cart_table_body.blade.php`, read by anonymous shoppers) and the
         * merchant's own barcode list (a `rawColumns` cell). Neither is editable -- the view and the
         * DataTable are both vendored and the markup is built in the package -- so this replaces the
         * package's own `'DNS1D'` singleton with the subclass that judges the colour where the
         * markup is built. Package providers register before app providers, which is what makes this
         * the binding that wins (the same mechanism as `larabug` and `shetabit-visitor` below).
         */
        $this->app->singleton('DNS1D', function () {
            return new \App\Support\Html\SanitisedBarcode();
        });

        $this->app->singleton('module', function ($app) {
            return new Module();
        });

        // P1-SEC-13. Replaces the package's own binding (package providers register before app providers)
        // with a subclass that does not persist the request body or credential headers. See the class.
        // P1-SEC-14. The error tracker's payload carried cookies, the session, the request body and the user model; this subclass scrubs it
        // (package providers register first, so this replaces the package's own 'larabug' binding, as the visitor binding below does).
        $this->app->singleton('larabug', function () {
            return new \App\Services\ScrubbedLaraBug(new \LaraBug\Http\Client(
                config('larabug.login_key', 'login_key'),
                config('larabug.project_key', 'project_key')
            ));
        });

        /*
         * `bind`, NOT `singleton`, AND THE DIFFERENCE CORRUPTED EVERY VISIT ROW AFTER THE FIRST.
         * `GAP-461`, measured 2026-12-01 while investigating review finding `F8`.
         *
         * `Shetabit\Visitor\Visitor` keeps the `Request` it is CONSTRUCTED with in `$this->request`
         * and reads it for two things: the `except` path list, and `prepareLog()`, which is where
         * the row's `url` comes from. As a SINGLETON it was built once per process, on the first
         * request that called `visitor()`, and then judged every later request against that first
         * one.
         *
         * MEASURED, two requests in one process, with the wildcard `unsubscribe` entry in
         * `config/visitor.php`'s `except` list (written there as a glob; it is NOT quoted verbatim
         * here because the glob ends in the two characters that close a PHP block comment, and the
         * first form of this docblock did exactly that and broke the file -- the same
         * comment-delimiter trap CLAUDE.md records for Blade):
         *
         *   /about then unsubscribe  ->  2 rows, and the SECOND row's url is `/about` as well.
         *                                The unsubscribe request was LOGGED (its path never
         *                                reached the except test) and logged under the wrong URL.
         *   unsubscribe then /about  ->  0 rows. The genuine `/about` view was SUPPRESSED, because
         *                                the stale unsubscribe path still matched the except entry.
         *
         * So the same two requests produce 2 wrong rows or 0 rows depending only on their order.
         * Under PHP-FPM one request per process makes this latent; under Octane, RoadRunner or any
         * long-lived worker it is live, and it is live in the TEST process today -- which is why
         * nothing caught it: every visit-related test was measuring the stale-request behaviour.
         *
         * `bind` resolves a fresh instance per `visitor()` call with the request the framework has
         * rebound for the current one, which is what the package assumed. It replaces the package's
         * own binding either way (package providers register before app providers), and nothing
         * depends on the instance's identity -- `SanitisedVisitor`'s only cross-call state is the
         * STATIC `$attributedStoreId`, which the `Visit::creating` hook below reads and which is
         * unaffected by instance lifetime.
         */
        $this->app->bind('shetabit-visitor', function () {
            return new \App\Services\SanitisedVisitor(app(\Illuminate\Http\Request::class), config('visitor'));
        });

        /*
         | MKT-005 -- the note that tells the loyalty ledger WHY a balance moved.
         |
         | A SINGLETON, which is the whole point: `RecordLoyaltyPointAttribution` writes the note and
         | `CustomerLoyaltyPointObserver` claims it a moment later in the same request, so they must
         | be handed the same instance. Resolved without a binding, the container builds a fresh one
         | per `app()` call and every note would be lost -- a failure that shows up as ledger rows
         | correctly recording the movement and silently never naming its order.
         |
         | Bound rather than made static so it does not outlive the request: a static would persist
         | across tests in one process and across queued jobs in one worker.
         */
        $this->app->singleton(\App\Support\Loyalty\LoyaltyAttribution::class);

        /*
         | `P05-09` -- THE CAMPAIGN TRANSPORT, BOUND SO THAT A TEST CAN STAND IN FOR IT.
         |
         | CLAUDE.md records that this container has real outbound egress and that a document
         | claiming otherwise led to a fabricated credential reaching a live payment provider. The
         | lesson taken from it here is structural rather than procedural: the only way a campaign
         | message leaves is through this interface, so a test binds a recording implementation and
         | NOTHING resolves a real sender. The suite's `MAIL_MAILER=array` is a second, independent
         | stop, and the shipped implementation is the one that goes through Laravel's Mailable path
         | so the two consent `MessageSending` listeners stay in front of it.
         |
         | NOT a singleton: it holds no cross-call state, and a per-resolution instance means a test
         | that rebinds mid-run gets what it asked for.
         */
        $this->app->bind(
            \App\Support\Marketing\CampaignTransport::class,
            \App\Services\Marketing\MailCampaignTransport::class
        );

        /*
        | `MKT-007` — THE AUTOMATED RECOVERY NUDGE'S TRANSPORT. Same contract and same reasoning as
        | the campaign one above: the shipped binding really mails, every test binds a recording
        | double, and so no suite can reach a mail server by accident on a path that runs from the
        | scheduler without a person watching it.
        */
        $this->app->bind(
            \App\Support\Marketing\RecoveryNudgeTransport::class,
            \App\Services\Marketing\MailRecoveryNudgeTransport::class
        );

        // Phase 07 App Builder (AB-05b). The export runner needs a generator invoker; in production it
        // is the argument-array Symfony-Process invoker. A test binds a fake over this so the whole
        // runner can be exercised without the Dart toolchain. Bound by interface so OQ-2 (web host vs a
        // separate worker) can be answered later by swapping the binding, not the orchestration.
        $this->app->bind(
            \App\Services\AppStudio\Generator\GeneratorInvoker::class,
            \App\Services\AppStudio\Generator\ProcessGeneratorInvoker::class
        );

        // Every store of config/cache.php with the `database` driver, which is what production runs on: two transactions with
        // nothing in common rolled each other back over the model cache's rows. The class says how, and what it does instead.
        $this->callAfterResolving('cache', function ($cache) {
            $cache->extend('database', fn ($app, array $config) => $cache->repository(
                \App\Support\Cache\TransactionAwareDatabaseStore::fromConfig($app, $config),
                $config
            ));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Order::observe(OrderObserver::class);

        /*
         | `MKT-006` / `J37` -- THE REFUND CHAIN'S HALF OF THE REFERRAL REVERSAL.
         |
         | Registered beside the order observer because it is the same decision about the same
         | money, reached through a different column: `OrderRefundController` writes
         | `order_refunds.refund_status` and assigns `orders.delivered_status` NOWHERE (measured:
         | zero occurrences), so the order observer could never see a refund that was paid out.
         | `App\Observers\OrderRefundObserver`'s docblock carries the measurement and the reason it
         | is an observer rather than a line in a 700-line handler another workstream holds.
         */
        \App\Models\OrderRefund::observe(\App\Observers\OrderRefundObserver::class);

        /*
         | GAP-274 -- RESPONSIVE/WEBP VARIANTS ARE GENERATED WHERE THE PATH IS PERSISTED.
         |
         | Registered here rather than in the models' own `booted()` for two reasons. The generation
         | point is one decision and it reads as one decision in one place; and `app/Models/Product.php`
         | is named by `ResidualTenancyExposureTest`'s raw-query inventory at a FILE:LINE (CLAUDE.md
         | §6b), so adding lines inside its `booted()` would move an unrelated inventory row for a
         | change that has nothing to do with it.
         |
         | NOT in `app/Listeners`: event discovery is on and registers everything there with a typed
         | `handle()` automatically, under a `Class@handle` key, which CLAUDE.md records as a source of
         | double registration and of tests that cannot see what is registered.
         |
         | See App\Observers\ProductImageVariantObserver for what was rejected (on-demand resizing,
         | and hooking the four uploader functions) and why the model is the right hook.
         */
        Product::observe(ProductImageVariantObserver::class);
        ProductImage::observe(ProductImageVariantObserver::class);

        /*
         | P03-A-03, 2026-12-13 -- THE SAME HOOK FOR THE OTHER FOUR TABLES A STOREFRONT PICTURE IS
         | STORED IN. A category tile, a category icon, a brand logo, a blog cover and a reviewer's
         | avatar had no variant to offer whatever the markup asked for, because only the two product
         | columns were ever hooked. `StorefrontImageVariantObserver::COLUMNS` carries which column
         | belongs to which model, so a model registered here without an entry there fails a test
         | rather than silently generating nothing.
         */
        /* FULLY QUALIFIED, and no `use` statement added: four documents cite this file at lines
           19, 29-35, 39-45 and 54-61, and an import inserted at the top would move every one
           of them. CLAUDE.md's rule about a line-keyed citation, applied to the file being
           edited rather than to the one being cited. */
        \App\Models\Category::observe(\App\Observers\StorefrontImageVariantObserver::class);
        \App\Models\ProductBrand::observe(\App\Observers\StorefrontImageVariantObserver::class);
        \App\Models\Blog::observe(\App\Observers\StorefrontImageVariantObserver::class);
        \App\Models\Testimonial::observe(\App\Observers\StorefrontImageVariantObserver::class);

        /*
         | CUST-003 / GAP-190 / J38 -- THE ARABIC FOLD OF A PRODUCT NAME IS STORED WHERE THE NAME IS.
         |
         | `products.name` is assigned at fifteen sites in seven files and SIX of those sites are
         | inside `packages/workdo/`, which must not be edited -- the auction module, the digital
         | product module and the ImportExport CSV importer, which mass-assigns the name straight
         | from a spreadsheet cell. So "hook every writer" is not available as stated, and keying on
         | the DATA covers all fifteen plus the next writer somebody adds.
         |
         | Here rather than in `Product::booted()` for the reason the block above gives:
         | `app/Models/Product.php` is named by `ResidualTenancyExposureTest`'s raw-query inventory
         | at a FILE:LINE (CLAUDE.md §6b).
         |
         | See App\Observers\ProductNameIndexObserver for the census, and for why a `saving` hook
         | that fills a NULL fold must not turn a no-op save into an `updated_at` bump.
         */
        Product::observe(\App\Observers\ProductNameIndexObserver::class);

        /*
         | ANA — A STOREFRONT VISIT NOW SAYS WHICH STORE IT WAS. Measured 2026-11-20: it said nobody's.
         |
         | `ActiveTheme` logs every themed page view with `visitor()->visit($store)`, but the vendored
         | package records the subject only when the model it is handed has a `visitLogs()` method
         | (`Shetabit\Visitor\Visitor::visit()`, the `method_exists` branch). `App\Models\Store` has
         | neither that method nor the package's `Visitable` trait, so the call fell through to
         | `Visit::create($data)` and the `$store` argument was DISCARDED — the row carried no
         | `visitable_*` and no `store_id`.
         |
         | Nine first-party queries filter those rows by `store_id`: `Api\DashboardController`'s visitor
         | and unique-visitor counts (twice each), `ThemeAnalyticController`'s urls, device, browser,
         | platform, count and unique IPs, and `HomeController`'s `whereNotNull('store_id')`. Each read
         | nothing for every store and reported **0 visitors** instead of failing — the "fallback that
         | never fires" shape P5-10 recorded.
         |
         | Filling the column as the row is created is ONE write, needs no vendored edit and no migration
         | (the column has existed since 2024-01-26). `SanitisedVisitor` supplies the attribution: the
         | store the caller named, else `getRouteStoreId()`. `store_id` is absent from the package model's
         | `$fillable`, which is why this is a direct assignment and not mass assignment. A console run, a
         | queue job or an unknown slug resolves null and the row honestly names no store. Attribution is
         | by this COLUMN, not by the package's morph, because the column is what every reader filters on.
         | Pinned by tests/Feature/Analytics/StorefrontVisitAttributionTest.
         */
        \Shetabit\Visitor\Models\Visit::creating(static function (\Shetabit\Visitor\Models\Visit $visit): void {
            if ($visit->store_id === null) {
                $visit->store_id = \App\Services\SanitisedVisitor::attributedStoreId();
            }
        });

        /*
         * P1-INV-21 / #68 item 1 -- the lottery ticket's recorded price comes from a client-posted
         * hidden input while the CHARGE comes from the database. This rewrites the recorded value
         * from the authoritative `lottery_settings.ticket_price`.
         *
         * REGISTERED BY EVENT-NAME STRING rather than `PurchaseTicket::observe()`, because the
         * model lives in a vendored module that may not be loaded. `Event::listen` on a string key
         * needs no class, so this cannot fatal when LotteryPrizes is absent and cannot race the
         * module loader when it is present -- module providers boot from `app->booted()`, after
         * this one. The listener's docblock records how it was verified that `Cachable` does not
         * suppress the `creating` event, and why it rewrites the amount and nothing else.
         */
        Event::listen(EnforceLotteryTicketPrice::EVENT, EnforceLotteryTicketPrice::class);

        /*
         * D7 -- the vendored `AddRewardClubPointLis:38` mis-binds `??` against `==`/`&&`, so its
         * guard collapses to the TRUTHINESS of the posted `club_point_is_active`. `'off'` is
         * truthy, and `'off'` is exactly what the shipped checkout form posts on every order, so
         * the redemption branch runs and REPLACES `customers.total_club_point` with just that
         * order's earned points. This listener reduces the flag to `'on'`-or-absent and touches
         * nothing else.
         *
         * THE ORDERING IS THE POINT: this runs during the host's own `boot()`, while module
         * providers are brought in from `app->booted()` — strictly later. The event object is
         * passed by handle, so the array rewritten here is the array the vendored listener then
         * reads. MEASURED, not assumed: a probe listener registered from `app->booted()`, exactly
         * as a module provider arrives, observed the flag as ABSENT.
         *
         * THIS LINE IS BELT-AND-BRACES, NOT THE ONLY REGISTRATION, and saying so here matters
         * because a mutation that deletes it does NOT break the behaviour. Laravel 11's
         * `Application::configure()` calls `->withEvents()` unconditionally, and the framework
         * EventServiceProvider it registers has discovery ON over `app/Listeners` — so the class
         * is auto-registered by its `handle()` signature as well. It is kept explicit anyway,
         * because `App\Providers\EventServiceProvider::shouldDiscoverEvents()` returns FALSE and
         * would lead a reader to conclude discovery is off. The handler is idempotent and a test
         * pins that, so running twice is harmless. Full mechanism in the listener's docblock.
         */
        Event::listen(NormaliseRewardRedemptionFlag::EVENT, NormaliseRewardRedemptionFlag::class);

        /*
         | MKT-005 / P05-11 -- «سجل حركات», THE LOYALTY POINT TRANSACTION LOG.
         |
         | THE OBSERVER IS THE CHOKEPOINT. The vendored `AddRewardClubPointLis` moves
         | `customers.total_club_point` with an assignment and `$customer->save()` -- an ordinary
         | Eloquent save, measured by reading the module -- and it is the only writer of that column
         | anywhere in this tree. So an observer sees the REAL before and after and re-derives none of
         | the module's arithmetic, which is what keeps this from becoming the "second copy of a
         | decision the host already makes elsewhere" that the project skill forbids. A listener on
         | `AddRewardClubPoint` could not do it: module providers are brought in from `app->booted()`,
         | so every first-party listener runs strictly EARLIER than the write (the ordering measured
         | in `NormaliseRewardRedemptionFlag`'s docblock).
         |
         | IT CHANGES NO BALANCE. The only write in this slice is an INSERT into
         | `loyalty_point_transactions`; a store without the vendored module has no such column, so
         | `LoyaltyBalance::available()` is false and the observer returns on its first line, leaving
         | today's behaviour exactly as it is.
         |
         | THE LISTENER ONLY ANNOTATES. It names the order about to cause the movement and touches
         | `$event` not at all, so unlike the normaliser above it changes nothing any later listener
         | reads. Registered explicitly here AND discovered out of `app/Listeners` -- discovery is on
         | whatever `EventServiceProvider::shouldDiscoverEvents()` returns -- so
         | `LoyaltyAttribution::attribute()` is idempotent and a test pins that.
         */
        Customer::observe(CustomerLoyaltyPointObserver::class);
        Event::listen(RecordLoyaltyPointAttribution::EVENT, RecordLoyaltyPointAttribution::class);

        /*
         * P06-EVENT-DUP -- every provider extending Laravel's base `EventServiceProvider` registers
         * `Registered -> SendEmailVerificationNotification` AGAIN, because that base's guard
         * inspects its OWN `$listen` rather than the application's listener list. MEASURED at four
         * identical listeners here and four `VerifyEmail` notifications per event; the figure is
         * `1 + (booted base-extending providers)`, and all 70 module providers under
         * `packages/workdo/` qualify.
         *
         * Queued rather than run, and nested rather than plain, because `PackageServiceProvider`
         * loads database-enabled modules from its own `$app->booted()` callback -- which is queued
         * AFTER this provider's. The measurement and the mechanism are in the class docblock.
         */
        \App\Support\Events\NormaliseDuplicateEventListeners::queue($this->app);

        $cachePath = storage_path('framework/cache/data');

        if (! File::exists($cachePath)) {
            File::makeDirectory($cachePath, 0755, true);
        }
    }
}