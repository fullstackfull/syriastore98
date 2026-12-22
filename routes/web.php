<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\ZidOAuthController;
use App\Services\Zid;
use App\Http\Controllers\UserController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\PlanRequestController;
use App\Http\Controllers\StripePaymentController;
use App\Http\Controllers\PlanCouponController;
use App\Http\Controllers\PaystackPaymentController;
use App\Http\Controllers\RazorpayPaymentController;
use App\Http\Controllers\MercadoPaymentController;
use App\Http\Controllers\SkrillPaymentController;
use App\Http\Controllers\PaymentWallPaymentController;
use App\Http\Controllers\PaypalPaymentController;
use App\Http\Controllers\FlutterwaveController;
use App\Http\Controllers\PaytmPaymentController;
use App\Http\Controllers\MolliePaymentController;
use App\Http\Controllers\CoingateController;
use App\Http\Controllers\SspayController;
use App\Http\Controllers\ToyyibpayController;
use App\Http\Controllers\PaytabsController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderDeliveryDetailController;
use App\Http\Controllers\OrderShipmentController;
use App\Http\Controllers\OrderFollowUpController;
use App\Http\Controllers\IyziPayController;
use App\Http\Controllers\BankTransferController;
use App\Http\Controllers\PayFastController;
use App\Http\Controllers\BenefitPaymentController;
use App\Http\Controllers\CashfreeController;
use App\Http\Controllers\AamarpayController;
use App\Http\Controllers\PaytrController;
use App\Http\Controllers\YookassaController;
use App\Http\Controllers\XenditPaymentController;
use App\Http\Controllers\MidtransController;
use App\Http\Controllers\EmailTemplateController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\PlatformDocsController;
use App\Http\Controllers\PlatformSiteController;
use App\Http\Controllers\ShippingController;
use App\Http\Controllers\ShippingZoneController;
use App\Http\Controllers\ShippingMethodController;
use App\Http\Controllers\CountryController;
use App\Http\Controllers\StateController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\CityController;
use Illuminate\Support\Facades\Artisan;
use App\Http\Controllers\PixelFieldsController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\BlogCategoryController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\TaxOptionController;
use App\Http\Controllers\TaxMethodController;
use App\Http\Controllers\FlashSaleController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\TestimonialController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\SubCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\DeliveryBoyController;
use App\Http\Controllers\ProductAttributeController;
use App\Http\Controllers\ProductAttributeOptionController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\MenuItemsController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\AppSettingController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\ProductQuestionController;
use App\Http\Controllers\AccountProfileController;
use App\Http\Controllers\AddonController;
use App\Http\Controllers\WishlistController;
use App\Http\Controllers\SupportQueueController;
use App\Http\Controllers\SupportTeamController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\AITemplateController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\Customer\Auth\CustomerLoginController;
use App\Http\Controllers\ThemeAnalyticController;
use App\Http\Controllers\OrderNoteController;
use App\Http\Controllers\CodCollectionController;
use App\Http\Controllers\CodReconciliationController;
use App\Http\Controllers\WoocomCategoryController;
use App\Http\Controllers\WoocomProductController;
use App\Http\Controllers\WoocomCustomerController;
use App\Http\Controllers\WoocomCouponController;
use App\Http\Controllers\ShopifyProductController;
use App\Http\Controllers\ShopifyCategoryController;
use App\Http\Controllers\ShopifyCustomerController;
use App\Http\Controllers\ShopifyCouponController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\OrderRefundController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\NepalstePaymnetController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\ModuleReviewController;
use App\Http\Controllers\KhaltiPaymnetController;
use App\Http\Controllers\PayHerePaymnetController;
use App\Http\Controllers\ProductBrandController;
use App\Http\Controllers\ProductCollectionController;
use App\Http\Controllers\ProductCustomisationController;
use App\Http\Controllers\ProductBundleDefinitionController;
use App\Http\Controllers\ProductComplementController;
use App\Http\Controllers\ProductTemplateController;
use App\Http\Controllers\BackorderPolicyController;
use App\Http\Controllers\StockHoldController;
use App\Http\Controllers\StocktakeController;
use App\Http\Controllers\AuthorizeNetPaymnetController;
use App\Http\Controllers\TapPaymnetController;
use App\Http\Controllers\PhonePePaymentController;
use App\Http\Controllers\PaddlePaymentController;
use App\Http\Controllers\PaiementProPaymentController;
use App\Http\Controllers\FedPayPaymentController;
use App\Http\Controllers\ProductLabelController;
use App\Http\Controllers\CinetPayController;
use App\Http\Controllers\SenangPayController;
use App\Http\Controllers\CyberSourceController;
use App\Http\Controllers\OzowController;
use App\Http\Controllers\EasebuzzController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\MyFatoorahController;
use App\Http\Controllers\NMIPayController;
use App\Http\Controllers\PayUPaymentController;
use App\Http\Controllers\OfertemagController;
use App\Http\Controllers\PaynowController;
use App\Http\Controllers\SofortController;
use App\Http\Controllers\ESewaPaymentController;
use App\Http\Controllers\DPOPayController;
use App\Http\Controllers\BraintreeController;
use App\Http\Controllers\PowertranzPaymentController;
use App\Http\Controllers\SSLCommerzPaymentController;
use App\Http\Controllers\PaymentSettingController;
use App\Http\Controllers\ThemeCustomizeController;
use App\Http\Controllers\ThemeVersionController;
use App\Http\Controllers\DeliverySyriaController;
use App\Http\Controllers\OtpIntegrationController;
use App\Http\Controllers\StoreFinanceController;
use App\Http\Controllers\CurrencyRateController;

use Illuminate\Support\Facades\Http;
/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/









// NEW-finance-authorization / NEW-withdrawal-authz / SEC-R5-01.
//
// The permission group below used to close immediately after the `/finance` GET,
// leaving EVERY finance mutator with no route middleware at all -- not even
// `auth`. The effective gate was `where('store_id', getCurrentStore())` inside
// the controller, which rejects an anonymous caller only by the accident of SQL
// NULL semantics, and does not constrain an authenticated caller's permissions
// at all. Reachable today by any authenticated web-guard user whose
// current_store resolves, with NO permission -- i.e. merchant staff escalating
// past 'View Finance Withdrawal Requests'.
//
// CORRECTION TO THIS COMMENT'S EARLIER CLAIM. It previously said "every
// permission name below already exists and is already used by this same
// controller. None is invented." The second half was right -- the names match
// the controller's own call sites -- but "already exists" was wrong, and the
// distinction turned out to be the whole problem. The names exist as CALL SITES.
// They do not exist as ROWS. Utility::addNewData() is the only mechanism that
// creates permission rows and contains zero occurrences of "Finance", so on a
// database built from source all six resolve to "denied" for everybody.
// Verified by execution: isAbleTo() returned false for a super admin on all six.
// One of them, View Finance Dashboard, was already in the baseline here, so this
// is pre-existing rather than introduced.
//
// These routes therefore use `finance.permission:<name>`, which routes through
// the `finance` gate in AuthServiceProvider and has a super-admin path that
// needs no seeded row. Two alternatives were tried and rejected, both verified
// by execution rather than by reading:
//
//   permission:<name>   Laratrust's own alias. Resolves purely through the pivot
//                       tables, no super-admin bypass -> 403 for everyone.
//   can:finance,<name>  Laravel's alias. Authorize::getModel() turns an UNQUOTED
//                       literal into NULL, so the gate received null and raised
//                       "Argument #2 ($permission) must be of type string" on the
//                       first request. A quoted form works but makes an
//                       authorization control depend on quote characters inside a
//                       middleware string.
//
// Seeding the six names in Utility::addNewData() is still the clean completion
// and is reported as a cross-agent dependency (Agent 2 owns Utility.php). The
// gate keeps the platform operable without it and keeps delegated users working
// once it lands. Pinned by tests/Feature/Security/FinancePermissionTest.php.
//
// CurrencyRateController::update already calls auth()->id() at :40, so it
// assumes an authenticated user; it simply never had `auth` applied.
Route::middleware(['auth'])->group(function () {

    Route::get(
        '/currency-rates',
        [CurrencyRateController::class, 'index']
    )->name('currency-rates.index');

    Route::post(
        '/currency-rates/{id}',
        [CurrencyRateController::class, 'update']
    )->name('currency-rates.update');

    Route::get('/finance', [StoreFinanceController::class, 'index'])
        ->middleware('finance.permission:View Finance Dashboard')
        ->name('finance.index');

    Route::post('/finance/add-balance', [StoreFinanceController::class, 'addBalance'])
        ->middleware('finance.permission:Add Finance Balance')
        ->name('finance.add.balance');

    Route::post('/finance/deduct-balance', [StoreFinanceController::class, 'deductBalance'])
        ->middleware('finance.permission:Deduct Finance Balance')
        ->name('finance.deduct.balance');

    Route::post(
        '/finance/withdrawal/request',
        [StoreFinanceController::class, 'requestWithdrawal']
    )->middleware('finance.permission:Request Finance Withdrawal')
     ->name('finance.withdrawal.request');

    Route::get('/finance/withdrawals', [StoreFinanceController::class, 'withdrawals'])
        ->middleware('finance.permission:View Finance Withdrawal Requests')
        ->name('finance.withdrawals');

    /*
     * D4 / D-29.4. A READ-ONLY review surface for a collected payment that has no order, gated on
     * a SEEDED VIEW permission because it is a view. There is deliberately no POST sibling: every
     * action a reviewer might want -- mark paid, create the order, release the claim, restore
     * stock -- is one D-29.4 forbids without gateway evidence, and a merchant's statement is not
     * evidence. See StoreFinanceController::unreconciledCaptures for the full account.
     */
    Route::get('/finance/unreconciled-captures', [StoreFinanceController::class, 'unreconciledCaptures'])
        ->middleware('finance.permission:View Finance Dashboard')
        ->name('finance.unreconciled.captures');

    // approve / reject / pay had NO authorization of any kind, in the route file
    // or in the controller. The controller halves are now guarded too
    // (StoreFinanceController::approveWithdrawal / rejectWithdrawal /
    // payWithdrawal), so removing this middleware no longer leaves them open.
    //
    // NEW-withdrawal-view-permission-authorises-state-change -- FIXED HERE.
    //
    // These three used to carry `finance.permission:View Finance Withdrawal
    // Requests`: a VIEW permission authorising three state-changing,
    // money-moving actions, so anyone who could READ the withdrawal list could
    // also APPROVE and PAY. The comment that used to sit here flagged exactly
    // that and left it standing; it is closed now.
    //
    // The guard requires ALL of StoreFinanceController::
    // WITHDRAWAL_REVIEW_PERMISSIONS -- the view permission AND 'Edit Finance
    // Payment Status'. `finance.permission:A,B` is AND, never OR
    // (App\Http\Middleware\FinancePermission::handle, which also fails closed
    // on an empty parameter list). A delegated user holding only the view
    // permission keeps the list at finance.withdrawals and loses approve/pay.
    //
    // WHY NOT A DEDICATED 'Approve Finance Withdrawal' PERMISSION. It would be
    // the cleaner split, and it is reported as an owner decision rather than
    // taken here, because a permission name absent from Utility::addNewData()
    // cannot exist as a ROW -- and that is the precise defect that made all six
    // finance names 403 for every user including the platform operator. A
    // seventh unseeded name would recreate that lockout for every delegated
    // user. Both names used here are already seeded (Utility.php:2881-2886).
    //
    // The parameter list is built from the controller's own constant so the
    // route guard and the controller guard cannot drift apart. The controller's
    // DB::transaction + lockForUpdate are deliberately left untouched.
    $withdrawalReviewGate = 'finance.permission:'
        . implode(',', StoreFinanceController::WITHDRAWAL_REVIEW_PERMISSIONS);

    Route::post('/finance/withdrawals/{id}/approve', [StoreFinanceController::class, 'approveWithdrawal'])
        ->middleware($withdrawalReviewGate)
        ->name('finance.withdrawals.approve');

    Route::post('/finance/withdrawals/{id}/reject', [StoreFinanceController::class, 'rejectWithdrawal'])
        ->middleware($withdrawalReviewGate)
        ->name('finance.withdrawals.reject');

    Route::post('/finance/withdrawals/{id}/pay', [StoreFinanceController::class, 'payWithdrawal'])
        ->middleware($withdrawalReviewGate)
        ->name('finance.withdrawals.pay');

    Route::post(
        '/finance/order-financials/{id}/payment-status',
        [StoreFinanceController::class, 'updateFinancialPaymentStatus']
    )->middleware('finance.permission:Edit Finance Payment Status')
     ->name('finance.order-financial.status');
});











// NEW-ANON-SETTINGS-ROUTES-01. These five declarations sat at the TOP LEVEL of this
// file, outside every group, so they carried only the `web` group: no auth, no
// verified, nothing. They are MERCHANT SETTINGS endpoints -- the only callers in
// either repository are resources/views/setting/otp_setting.blade.php:8 and :380 and
// resources/views/setting/partials/abandoned-carts.blade.php:411, all admin-side
// screens. No theme and no storefront view references any of them, so nothing
// anonymous is lost by requiring a session.
//
// MEASURED ANONYMOUSLY, before the fix, with no session at all:
//   POST /otp-integration                  -> 500 (it reached the write; the 500 is
//                                             the undeclared `otp_integrations`
//                                             table, which is in the GATE F family)
//   GET  /otp-integration                  -> 500 (same, through the view)
//   POST /chatwoot/abandoned-carts/send    -> 302 from the CONTROLLER, i.e. it ran
//                                             the loop over caller-supplied
//                                             customer_ids
//                                             [RETIRED: this route, its controller and the
//                                             blade named above no longer exist. The record
//                                             is kept because it is why the OTP routes below
//                                             are inside this group.]
//
// WHY IT MATTERS MORE THAN A JUNK ROW. OtpIntegrationController::save() writes
// `OtpIntegration::firstOrNew(['store_id' => $storeId])` and $storeId is
// getCurrentStore(), which is NULL for an anonymous caller by documented decision
// (R4-02, app/Helper/helper.php:357-381). Illuminate's Builder::where() turns a null
// value into `whereNull`, so the row an anonymous caller writes with store_id NULL is
// the SAME row that OtpIntegrationController::test() then reads back with
// `OtpIntegration::where('store_id', $storeId)->first()`. test() posts to
// $integration->base_url. The two endpoints together were therefore an anonymous
// outbound-request primitive with a caller-chosen URL -- an SSRF, reachable without
// any credential, and the stored api_secret is attacker-chosen too.
//
// Gated with the same stack the rest of the admin surface uses. A permission check
// on top of `auth` would be better still and is NOT added here: the controllers are
// not this workstream's files, and a permission name that Utility::addNewData() does
// not seed cannot exist as a row -- the precise defect that made all six finance
// names 403 for everyone. Recorded as a cross-agent dependency.
//
// Pinned in both directions by tests/Feature/Security/AnonymousSettingsRoutesTest.
Route::middleware(['auth', 'xss', 'setlocate', 'verified'])->group(function () {
    Route::post(
        '/otp-integration/test',
        [OtpIntegrationController::class, 'test']
    )->name('otp.integration.test');

    Route::get('/otp-integration', [OtpIntegrationController::class, 'index'])
        ->name('otp.integration');

    Route::post('/otp-integration', [OtpIntegrationController::class, 'save'])
        ->name('otp.integration.save');









});





// The legacy Chatwoot integration lived here: seven /settings/chatwoot/* routes plus two
// /chatwoot/abandoned-carts routes in the group above. All nine are retired along with their
// controllers, services, models and views. The replacement is the Store Syria x Lynomia Chat
// integration, which is a separate project and is NOT started here -- no placeholder routes.












Route::get('/store/paymera/callback/{orderId}', [PaymentController::class, 'handlePaymeraCallback'])->name('paymera.callback');




Route::middleware(['web'])->group(function () {
  // Route::get('/', function () {
  //     return view('welcome');
  // });
  require __DIR__ . '/auth.php';

  //Route::get('/', [HomeController::class, 'Landing'])->name('landing')->middleware('setlocate');

  Route::get('change-languages/{lang}', [LanguageController::class, 'changelanguage'])->name('changelanguage')->middleware('setlocate');

  Route::get('add-on/details/{slug}', [HomeController::class, 'SoftwareDetails'])->name('software.details')->middleware('setlocate');

  // module page before login
  Route::get('add-on', [HomeController::class, 'Software'])->name('apps.software');
  Route::any('/', [HomeController::class, 'Landing'])->name('start')->middleware('setlocate');

  /*
  |--------------------------------------------------------------------------
  | PHASE 03 M5 — the official Store Syria website
  |--------------------------------------------------------------------------
  |
  | The platform's own public pages: what Store Syria is, what it does, what it costs, how to
  | start, and how to reach us. The merchant's STOREFRONT is a different thing entirely and lives
  | under `{storeSlug}/...` in routes/customer.php.
  |
  | WHY THEY ARE DECLARED HERE AND NOT IN A GROUP FURTHER DOWN. `routes/customer.php` is required
  | at the foot of this file and declares `{storeSlug?}/faq`, `{storeSlug?}/contact-us` and the
  | rest. Laravel matches in declaration order, so `/platform/faq` must be registered before those
  | patterns or the storefront would answer for the platform's own page. `PlatformSiteRoutesTest`
  | pins it by resolving each URL through the real router and asserting the controller.
  |
  | `setlocate` only — the same middleware the root route carries. These pages are public by
  | design, read no request input, touch no tenant and write nothing, so there is nothing here for
  | `auth`, `xss` or `verified` to protect.
  |
  | The LandingPage module still owns `/`. Nothing here replaces it or duplicates its builder.
  */
  Route::middleware('setlocate')->prefix('platform')->name('platform.')->group(function () {
      Route::get('/', [PlatformSiteController::class, 'home'])->name('home');
      Route::get('features', [PlatformSiteController::class, 'features'])->name('features');
      Route::get('pricing', [PlatformSiteController::class, 'pricing'])->name('pricing');
      Route::get('getting-started', [PlatformSiteController::class, 'onboarding'])->name('onboarding');
      Route::get('faq', [PlatformSiteController::class, 'faq'])->name('faq');
      Route::get('contact', [PlatformSiteController::class, 'contact'])->name('contact');
      Route::get('legal', [PlatformSiteController::class, 'legal'])->name('legal');

      /*
       * PHASE 03 M6 — the bilingual documentation centre.
       *
       * NOT `/api-docs`, which is `packages/workdo/Api/src/routes/web.php:18`, sits behind the
       * merchant auth stack and documents the HTTP API rather than the product.
       *
       * `docs/search` IS DECLARED BEFORE `docs/{category}` and the order is load-bearing: both are
       * two-segment GETs, so the later pattern would otherwise swallow `/platform/docs/search` and
       * answer it with a 404 for a category named "search". `PlatformDocsRoutesTest` resolves the
       * URL through the real router and asserts the controller method, which is the only check
       * that can tell those two 404s apart.
       *
       * There is no `/{locale}/` segment. `setlocate` has already resolved the reader's language
       * and the site chrome's switch already works; a locale in the path would give every article
       * two addresses that disagree with the header.
       */
      Route::get('docs', [PlatformDocsController::class, 'index'])->name('docs.index');
      Route::get('docs/search', [PlatformDocsController::class, 'search'])->name('docs.search');
      Route::get('docs/{category}', [PlatformDocsController::class, 'category'])->name('docs.category');
      Route::get('docs/{category}/{article}', [PlatformDocsController::class, 'article'])->name('docs.article');

      /*
       * `P03-MP-01(b)` — THE OFFICIAL SITE'S OWN SITEMAP, with each entry's Arabic and English
       * versions. One member of the platform sitemap index declared at the foot of this file; see
       * `App\Http\Controllers\Seo\PlatformSitemapController`.
       *
       * IT IS IN THIS GROUP FOR THE REASON THIS GROUP'S HEADER GIVES, measured the hard way: as a
       * two-segment declaration at the foot of the file it was SWALLOWED by
       * `{storeSlug}/sitemap.xml`, which matches it with `storeSlug = 'platform'` and aborts 404
       * for the store that does not exist. Declared here it is registered before `customer.php`,
       * exactly as `/platform/faq` must be.
       *
       * `withoutMiddleware('setlocate')`: this document renders no view and emits no translated
       * string, and its contents must not depend on the reader's locale — the language versions are
       * in the annotations, not in the choice of URLs. Throttled for the reason
       * `StorefrontSitemapRoute` records: an anonymous GET that enumerates rows is a cheap
       * amplifier.
       */
      Route::get('sitemap.xml', [\App\Http\Controllers\Seo\PlatformSitemapController::class, 'official'])
          ->middleware('throttle:30,1')
          ->withoutMiddleware('setlocate')
          ->name('sitemap');
  });
  Route::get('pricing', [HomeController::class, 'Pricing'])->name('apps.pricing');

  // GAP-268. THE "Session Save Addon Routes" PAIR WAS HERE AND IS DELETED:
  //   GET  add-on/session/create  ->  ModuleController@AddOnSessioncreate
  //   POST add-on/session/save    ->  ModuleController@AddOnSessionSave
  // Neither method exists -- `ModuleController` defines index, enable, remove,
  // Check_Child_Module, Check_Parent_Module, install, add, moveExtractedFiles and
  // deleteDirectory -- so both were an HTTP 500 for any request that reached them. Deleted
  // rather than implemented: the names `add-on.session.create` and `add-on.session.save` are
  // referenced NOWHERE outside their own declarations -- measured across app/, resources/,
  // routes/, packages/, themes/, config/, database/, bootstrap/, .github/ AND tests/. THE SUITE
  // WAS MISSING FROM THAT LIST ON THE FIRST PASS AND IT COST FIVE FEATURE ASSERTIONS: three
  // pre-existing files asserted these names still existed (a public-route allowlist, a positive
  // storefront list and a both-ways dead-action census), and the census that swept product code
  // never looked at them. Product code is not the whole of "nothing references this" -- there is no view to
  // render and no "addon session" concept anywhere else in the application, so there is no
  // intent to implement against. 404 is the honest answer.

  Route::middleware(['auth', 'xss', 'setlocate', 'verified'])->group(function () {

    Route::get('/dashboard', [HomeController::class, 'index'])->name('dashboard');
    Route::post('/top-brand-category-chart', [HomeController::class, 'top_brand_category_chart'])->name('top.brand.category.chart');

    Route::get('themean-alytic', [ThemeAnalyticController::class, 'index'])->name('theme_analytic');
    // NEW-ROUTE-SHADOW-01. This declaration USED TO BE `Route::get('/profile', ...)`,
    // which shares a method and a URI with routes/web.php:865
    // `Route::get('profile', [UserController::class, 'profile'])->name('profile')`.
    // Illuminate\Routing\RouteCollection indexes routes by method+domain+URI and
    // rebuilds the name lookup from that index, so the later declaration replaced this
    // one outright and the NAME `profile.edit` disappeared from the registry with no
    // error. THE DEFECT WAS LATENT, NOT LIVE. An earlier draft of this comment claimed
    // every successful PATCH /profile wrote the record and then 500ed; that was inferred
    // from the Redirect call, and it is measurably wrong. Nothing a merchant can reach
    // posted to PATCH /profile. The profile screen this product ships is
    // resources/views/users/profile.blade.php, whose form is
    // `Form::model($userDetail, array('route' => array('update.account'), ...))` at :47 --
    // a POST to UserController@editprofile (:925), which never enters ProfileController.
    // The only poster to auth.profile.update is the Breeze partial
    // resources/views/profile/partials/update-profile-information-form.blade.php:16,
    // included solely by resources/views/profile/edit.blade.php, which only
    // ProfileController@edit renders -- that is, the very GET this shadowing had dropped.
    // The two route('profile.edit') links in
    // resources/views/layouts/navigation.blade.php:37,83 could not 500 either: nothing
    // extends or includes that view. Proven positively by
    // tests/Feature/Platform/ProductProfileSavePathTest, which saves successfully on a
    // tree where route('profile.edit') genuinely throws. The repair below still stands:
    // the name belongs in the registry and the Breeze screen needs its own URI.
    //
    // THE URI MOVES, THE NAME AND THE ACTION DO NOT. GET /profile deliberately keeps
    // serving UserController@profile under the name `profile`: that is the profile
    // screen this product ships, it is what resources/views/partision/header.blade.php
    // links to, and five GoogleAuthentication callbacks redirect to route('profile').
    // Taking that URI for the Breeze screen instead would silently change which page a
    // merchant sees at /profile, which is a product change, not a defect repair.
    // Pinned from both sides by tests/Feature/Platform/RouteRegistrationIntegrityTest
    // and tests/Feature/Security/RouteShadowingTest.
    Route::get('/profile/edit', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('auth.profile.update');
    // P0-PROFILE. THROTTLED, because this route verifies a password.
    //
    // `ProfileController::destroy` validates `current_password`, and the resolved middleware
    // stack carried no ThrottleRequests -- so it was an unlimited password-confirmation oracle
    // for anyone holding a session. `throttle:6,1` is the same bound routes/auth.php:45,49
    // already use, and Laravel keys it on the authenticated user for a signed-in request, so one
    // merchant cannot exhaust another's budget.
    Route::delete('/profile', [ProfileController::class, 'destroy'])
        ->middleware('throttle:6,1')
        ->name('profile.destroy');
    Route::resource('roles', RoleController::class);
    Route::resource('users', UserController::class);
    Route::get('user-info/{id}', [UserController::class, 'userInfo'])->name('user.info');
    Route::post('user-unable', [UserController::class, 'userUnable'])->name('user.unable');
    Route::get('user-enable-login/{id}', [UserController::class, 'userLoginManage'])->name('users.enable.login');

    //*************************country-state-city**********************
    Route::resource('countries', CountryController::class);
    Route::resource('state', StateController::class);
    Route::resource('city', CityController::class);
    Route::get('/stock-report/low-stock', [ReportController::class, 'getLowStockProducts'])->name('stockReport.lowStock');
    Route::get('/stock-report/out-stock', [ReportController::class, 'getOutOfStockProducts'])->name('stockReport.outOfStock');
    Route::get('/stock-report/most-stocked', [ReportController::class, 'getMostStockedProducts'])->name('stockReport.mostStocked');

    Route::post('/get-country', [CountryController::class, 'getCountry'])->name('get.country');
    Route::post('/country-tab', [CountryController::class, 'getAllCountry'])->name('country.tab');
    Route::post('/get-state', [StateController::class, 'getState'])->name('get.state');
    Route::post('/get-city-state', [StateController::class, 'getCityState'])->name('getcitystate');
    Route::get('/get-all-city', [StateController::class, 'getAllState'])->name('get.all.state');

    Route::resource('plan', PlanController::class);

    /*
     * SAAS-001 / SAAS-002 — THE MERCHANT'S OWN SUBSCRIPTION AND BILLING SCREEN.
     *
     * `plan.index` above is the plan CATALOGUE. These four are the merchant's own account: what
     * they are on, until when, what they are using of it, what they have paid, and the
     * end-of-term cancellation. Operator-first authorization on the EXISTING `Manage Plan`
     * permission is inside the controller; both write doors refuse a platform operator outright,
     * because `creatorId()` resolves an operator to their own row and `getCurrentStore()` answers
     * a hard-coded `1` for one with no `current_store` -- and store 1 is a real merchant's shop.
     *
     * THE INVOICE NUMBER IS CONSTRAINED TO THE SERIES ALPHABET. It is a path segment, so a value
     * carrying a slash would change which route matched; `SubscriptionInvoices::find()` also
     * predicates on the owner, so a guessed number answers null rather than another merchant's
     * document.
     */
    Route::get('subscription', [SubscriptionController::class, 'index'])->name('subscription.index');
    Route::get('subscription/invoice/{number}', [SubscriptionController::class, 'invoice'])
        ->where('number', '[A-Za-z0-9\-]+')
        ->name('subscription.invoice');
    Route::post('subscription/cancel', [SubscriptionController::class, 'cancel'])->name('subscription.cancel');
    Route::post('subscription/resume', [SubscriptionController::class, 'resume'])->name('subscription.resume');

    //strip
    Route::get('/stripe/{code}', [StripePaymentController::class, 'stripe'])->name('stripe.plan');

    // NEW-PLAN-REFUND-UNGATED-01. PlanController::refund marks ANY plan order `is_refund = 1`
    // and then calls `$user->assignPlan(1)` on a caller-supplied user_id, so it downgraded an
    // ARBITRARY merchant to the free plan. The Refund affordance is already super-admin-only in
    // the UI -- resources/views/plans/action.blade.php:20-23 renders it inside
    // `@foreach ($userOrders ...)` and PlanOrderDataTable.php:22-32 populates $userOrders ONLY
    // for `type == 'super admin'` -- so the route was the only thing not enforcing it.
    // PlanController is not this workstream's file; the gate is attached here, where it is.
    Route::get('/refund/{id}/{user_id}', [PlanController::class, 'refund'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('plan.order.refund');

    // GAP-268. MEASURED: PlanRequestController defines index / userRequest / cancelRequest /
    // acceptRequest. The six other resource actions -- create, store, show, edit, update,
    // destroy -- were each an HTTP 500, so they are not registered.
    Route::resource('plan-request', PlanRequestController::class)->only(['index']);
    Route::get('request-send/{id}', [PlanRequestController::class, 'userRequest'])->name('send.request');
    Route::get('request-cancel/{id}', [PlanRequestController::class, 'cancelRequest'])->name('request.cancel');
    Route::get('request-response/{id}/{response}', [PlanRequestController::class, 'acceptRequest'])->name('response.request');

    // *************************PlanCoupon*****************************
    // NEW-PLAN-COUPON-MERCHANT-PERM-01. Every method on PlanCouponController operates on
    // `plan_coupons` -- the discount codes the PLATFORM issues against its own subscription
    // Plans, with no store_id at all -- but the controller gated them on 'Manage/Create/Edit/
    // Delete Coupon', which are MERCHANT permissions for STORE coupons: Utility.php:3018-3021
    // grants them to the merchant `admin` role and :3126-3129 to `super admin`, so any merchant
    // with ordinary store-coupon rights passed every check and could read, create, edit and
    // DELETE platform subscription coupons. show() had no check at all. The bulk path for this
    // same model is already refused -- `plan-coupon` is in BulkDeleteTenantGuard::PLATFORM_GLOBAL
    // (app/Http/Middleware/BulkDeleteTenantGuard.php:213) -- and these are the single-row paths
    // that guard does not inspect. Gated with the EXISTING platform-operator control rather than
    // a new permission name, because Utility::addNewData() is the only thing that creates
    // Permission rows and a name absent from it is a permanent 403 for everyone (the 'Edit Order'
    // defect). The controller's own isAbleTo() checks are left in place behind this gate.
    Route::resource('plan-coupon', PlanCouponController::class)
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class);
    // DELIBERATELY OUTSIDE THE GATE. applyCoupon is the AJAX price preview on the plan-purchase
    // page and its caller is the MERCHANT buying a plan: it takes an encrypted plan id and a
    // coupon code, writes nothing, and returns a recomputed price for the plan the buyer is
    // already looking at. Gating it would 403 every merchant out of applying a plan coupon at
    // checkout.
    Route::get('/apply-coupon', [PlanCouponController::class, 'applyCoupon'])->name('apply.coupon');
    Route::resource('setting', SettingController::class);







    // *************************newcode*****************************

Route::post('/store/paymera/trigger/{orderId}', [PaymentController::class, 'handlePaymeraTrigger'])->name('paymera.trigger');




         Route::post('/delivery-syria/update', [SettingController::class, 'saveDeliverySyria'])->name('delivery.syria.update');



Route::get(
    '/delivery-syria',
    [DeliverySyriaController::class, 'index']
)->name('delivery-syria.index');



    Route::post('storage-settings', [SettingController::class, 'StorageSettings'])->name('storage.settings');
    Route::post('business-settings', [SettingController::class, 'BusinessSettings'])->name('business.settings');
    Route::post('/payment-setting', [PaymentSettingController::class, 'update'])->name('payment.settings');

    /*
     * F141 — removing ONE stored gateway credential, as an action of its own.
     *
     * BOTH ARE POST, including the one that only ASKS. The confirmation step writes nothing, so
     * a GET would be defensible — but it carries a credential's field name in the url, which
     * would then sit in browser history, in a referer header and in any access log. A POST keeps
     * it in the body. `StateChangingGetInventoryTest` ratchets the state-changing GETs in this
     * codebase and neither of these joins that set.
     *
     * Permission is enforced in the handlers via `StoreSettingsAccess::permits()`, operator
     * first, exactly as `payment.settings` above does — the route group's `auth` is not a
     * permission check.
     */
    Route::post('/payment-setting/secret/confirm', [PaymentSettingController::class, 'confirmSecretRemoval'])
        ->name('payment.secret.confirm');
    Route::post('/payment-setting/secret/remove', [PaymentSettingController::class, 'removeSecret'])
        ->name('payment.secret.remove');
    Route::post('/setting-form', [SettingController::class, 'settingForm'])->name('setting.form');

    Route::get('plan/prepare-amount', [PlanController::class, 'planPrepareAmount'])->name('plan.prepare.amount');

    // cinetpay
    Route::post('/plan-pay-with-cinetpay', [CinetPayController::class, 'planPayWithCinetpay'])->name('plan.pay.with.cinetpay');
    Route::match(['get', 'post'], '/plan-cinetpay-payment-return', [CinetPayController::class, 'return_url'])->name('plan.cinetpay.return');
    Route::match(['get', 'post'], '/plan-cinetpay-payment-notify', [CinetPayController::class, 'notify_url'])->name('plan.get.cinetpay.notify');


    // strip
    Route::get('/plan-stripe/{code}', [StripePaymentController::class, 'stripe'])->name('stripe');
    Route::post('plan-stripe-payment', [StripePaymentController::class, 'addpayment'])->name('stripe.payment');

    // Paystack
    Route::post('/plan-pay-with-paystack', [PaystackPaymentController::class, 'planPayWithPaystack'])->name('plan.pay.with.paystack');
    Route::get('/plan-paystack-payment/{pay_id}/{plan_id}', [PaystackPaymentController::class, 'getPaymentStatus'])->name('plan.paystack');


    Route::post('/plan-pay-with-razorpay', [RazorpayPaymentController::class, 'planPayWithRazorpay'])->name('plan.pay.with.razorpay');
    Route::get('/plan-razorpay-payment/{txref}/{plan_id}', [RazorpayPaymentController::class, 'getPaymentStatus'])->name('plan.razorpay');

    Route::post('/plan-pay-with-mercado', [MercadoPaymentController::class, 'planPayWithMercado'])->name('plan.pay.with.mercado');
    Route::get('/plan-mercado-payment/{plan}', [MercadoPaymentController::class, 'getPaymentStatus'])->name('plan.mercado');


    Route::post('/plan-pay-with-skrill', [SkrillPaymentController::class, 'planPayWithSkrill'])->name('plan.pay.with.skrill');
    Route::get('/plan-skrill-payment/{plan}', [SkrillPaymentController::class, 'getPaymentStatus'])->name('plan.skrill');


    Route::post('/plan-pay-with-paymentwalls', [PaymentWallPaymentController::class, 'paymentwall'])->name('plan.paymentwallpayment');
    Route::post('/plan-paymentwalls-payment/{plan}', [PaymentWallPaymentController::class, 'planPayWithPaymentWall'])->name('plan.pay.with.paymentwall');
    Route::get('/plan/{flag}', [PaymentWallPaymentController::class, 'planeerror'])->name('error.plan.show');


    Route::post('plan-pay-with-paypal', [PaypalPaymentController::class, 'addpayment'])->name('paypal.payment');
    Route::get('{id}/{amount}/plan-paypal-payment/', [PaypalPaymentController::class, 'planGetPaymentStatus'])->name('plan.get.payment.status');


    Route::post('/plan-pay-with-flutterwave', [FlutterwaveController::class, 'addpayment'])->name('flutterwave.payment');
    Route::get('/plan-flaterwave-payment/{txref}/{plan_id}', [FlutterwaveController::class, 'getPaymentStatus'])->name('plan.flaterwave');


    Route::post('/plan-pay-with-paytm', [PaytmPaymentController::class, 'planPayWithPaytm'])->name('plan.pay.with.paytm');
    Route::post('/plan-paytm-payment/{plan_id}', [PaytmPaymentController::class, 'getPaymentStatus'])->name('plan.paytm');


    Route::post('/plan-pay-with-mollie', [MolliePaymentController::class, 'planPayWithMollie'])->name('plan.pay.with.mollie');
    Route::get('/plan-mollie-payment/{plan}', [MolliePaymentController::class, 'getPaymentStatus'])->name('plan.mollie');

    Route::post('plan-pay-with-coingate', [CoingateController::class, 'coingatePaymentPrepare'])->name('coingate.prepare.plan');
    Route::get('plan-coingate-payment', [CoingateController::class, 'coingatePlanGetPayment'])->name('coingate.coingate.callback');

    Route::post('plan-pay-with-sspay', [SspayController::class, 'SspayPaymentPrepare'])->name('sspay.prepare.plan');
    Route::get('plan-sspay-payment/{plan_id}/{amount}/{couponCode}', [SspayController::class, 'SspayPlanGetPayment'])->name('plan.sspay.callback');

    Route::post('plan-pay-with-toyyibpay', [ToyyibpayController::class, 'toyyibpayPaymentPrepare'])->name('toyyibpay.prepare.plan');
    Route::get('plan-toyyibpay-payment/{plan_id}/{amount}/{couponCode}', [ToyyibpayController::class, 'toyyibpayPlanGetPayment'])->name('plan.toyyibpay.callback');

    Route::post('plan-pay-with-paytabs', [PaytabsController::class, 'PaytabsPaymentPrepare'])->name('paytabs.prepare.plan');
    Route::any('/plan-paytabs-payment', [PaytabsController::class, 'planGetPaymentStatus'])->name('plan.paytabs.callback');

    Route::post('plan-pay-with-iyzipay', [IyziPayController::class, 'initiatePayment'])->name('iyzipay.payment.init');
    Route::post('iyzipay/callback/plan/{id}/{amount}/{coupan_code?}', [IyziPayController::class, 'iyzipayCallback'])->name('iyzipay.payment.callback');

    Route::post('plan-pay-with-bank', [BankTransferController::class, 'planPayWithbank'])->name('plan.pay.with.bank');
    // NEW-PLAN-ORDER-SHOW-IDOR-01. show() (BankTransferController.php:111) does
    // `PlanOrder::find($id)` with NO ownership test and renders order/show.blade.php, which
    // prints the plan name, the price paid, the payment status and a DOWNLOAD LINK TO THE
    // UPLOADED BANK SLIP -- so any authenticated user could read any merchant's subscription
    // order, and their bank document, by changing one path segment. The predicate enforced here
    // is the one PlanOrderDataTable::query():87-89 has always used for the LISTING (a merchant
    // sees rows with their own plan_orders.user_id, a super admin sees all); only the detail
    // route never applied it. Gated on the route, not in the controller, because
    // BankTransferController is a plan-purchase gateway controller -- the same reason
    // order.approve and order.reject below are gated here.
    Route::get('plan/orders/show/{id}', [BankTransferController::class, 'show'])
        ->middleware(\App\Http\Middleware\PlanOrderViewGate::class)
        ->name('plan.order.show');
    Route::delete('/bank_transfer/{order}/', [BankTransferController::class, 'destroy'])->name('bank_transfer.destroy');
    // NEW-PLAN-APPROVE-UNGATED-01. orderapprove (BankTransferController.php:119) sets
    // payment_status = 'Approved' on any PlanOrder id and calls
    // `$user->assignPlan($order->plan_id, $plann->duration)` -- with NO authorization, so any
    // authenticated merchant could approve THEIR OWN pending bank-transfer order and receive a
    // paid plan without paying. Reviewing an uploaded bank-transfer receipt is a platform
    // action; the Approval/Reject buttons rendering for the payer
    // (resources/views/order/show.blade.php:39-40, reached through the plan.order.show modal)
    // is the defect itself, not a workflow to preserve. BankTransferController is the payments
    // workstream's file, so the gate is attached on the route.
    Route::any('order_approve/{id}', [BankTransferController::class, 'orderapprove'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('order.approve');
    Route::any('order_reject/{id}', [BankTransferController::class, 'orderreject'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('order.reject');

    Route::post('plan-pay-with-payfast', [PayFastController::class, 'index'])->name('payfast.payment');
    Route::any('plan-payfast-payment/{success}', [PayFastController::class, 'success'])->name('payfast.payment.success');

    Route::any('plan-pay-with-Benefit', [BenefitPaymentController::class, 'initiatePayment'])->name('benefit.initiate');
    Route::any('plan-Benefit-payment', [BenefitPaymentController::class, 'call_back'])->name('benefit.call_back');

    Route::post('plan-pay-with-cashfree', [CashfreeController::class, 'cashfreePayment'])->name('cashfree.payment');
    Route::any('cashfree/payments/success', [CashfreeController::class, 'cashfreePaymentSuccess'])->name('cashfreePayment.success');


    Route::post('aamarpay/payment', [AamarpayController::class, 'paywithaamarpay'])->name('pay.aamarpay.payment');
    Route::any('aamarpay/success/{data}', [AamarpayController::class, 'aamarpaysuccess'])->name('pay.aamarpay.success');

    Route::post('plan-pay-with-paytr', [PaytrController::class, 'PlanpayWithPaytr'])->name('plan.pay.with.paytr');
    Route::any('plan-paytr-payment/success/', [PaytrController::class, 'paytrsuccessCallback'])->name('pay.paytr.success');

    Route::post('plan-pay-with-yookassa', [YookassaController::class, 'paywithyookassa'])->name('pay.yookassa.payment');
    Route::get('/plan-yookassa-payment/success', [YookassaController::class, 'planGetYooKassaStatus'])->name('plan.get.yookassa.status');

    Route::get('plan-pay-with-Xendit', [XenditPaymentController::class, 'PaywithXendit'])->name('pay.Xendit.payment');
    Route::any('plan-xendit-payment/status', [XenditPaymentController::class, 'planGetXenditStatus'])->name('plan.xendit.status');


    Route::post('plan-pay-with-midtrans', [MidtransController::class, 'paywithMidtrans'])->name('pay.midtrans.payment');
    Route::any('/plan-midtrans-payment', [MidtransController::class, 'planGetMidtransStatus'])->name('plan.get.midtrans.status');
    Route::post('/recaptcha-settings', [SettingController::class, 'RecaptchaSetting'])->name('recaptcha.settings');
    Route::post('loyality-program-settings', [SettingController::class, 'LoyalityProgramSettings'])->name('loyality.program.settings');
    Route::resource('pixel-setting', PixelFieldsController::class);

    Route::post('plan-pay-with-nepalste', [NepalstePaymnetController::class, 'planPayWithnepalste'])->name('pay.nepalste.payment');
    Route::get('nepalste/status/', [NepalstePaymnetController::class, 'planGetNepalsteStatus'])->name('nepalste.status');
    Route::get('nepalste/cancel/', [NepalstePaymnetController::class, 'planGetNepalsteCancel'])->name('nepalste.cancel');

    /*
     * NEW-PLAN-DISABLE-UNGATED-01. THE SAME DEFECT AS `order.approve` AND `plan.order.refund`
     * ABOVE, found 2026-11-24, and gated the same way for the same measured reason.
     *
     * The route carried `web`, `Authenticate`, `XSS`, `SetLocate` and `EmailIsVerified` and
     * nothing else -- read from the router, not from this file -- while `planDisable` does
     * `Plan::where('id', $request->id)->update(['is_disable' => $request->is_disable])` straight
     * from the body. `plans` is a PLATFORM table: one request from any authenticated,
     * email-verified visitor withdrew a plan from sale for every merchant on it, or put one the
     * operator had withdrawn back on sale.
     *
     * PLATFORM-OPERATOR AND NOT A PERMISSION, decided from the application's own UI exactly as
     * the refund gate was: the switch is rendered only inside
     * `@if (\Auth::user()->type == 'super admin' && $plan->price > 0)`
     * (resources/views/plans/index.blade.php:77). `Edit Plan` would be the wrong gate -- it is a
     * MERCHANT permission a tenant can grant itself on the roles screen.
     */
    Route::post('plan-disable', [PlanController::class, 'planDisable'])
        ->name('plan.disable')
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class);
    Route::get('plan-trial/{id}', [PlanController::class, 'planTrial'])->name('plan.trial');

    Route::post('plan-pay-with-khalti', [KhaltiPaymnetController::class, 'planPayWithKhalti'])->name('pay.khalti.payment');
    Route::post('plan-get-khalti-status', [KhaltiPaymnetController::class, 'planGetKhaltiStatus'])->name('plan.get.khalti.status');

    // PAYHERE IS RETIRED (owner decision) BUT THESE ROUTES DELIBERATELY STAY REGISTERED.
    //
    // Both handlers now refuse: planPayWithPayHere() returns a redirect-with-error before any
    // lookup or write, and planGetPayHereStatus() is gated by assertPlanActivationEnabled(),
    // which aborts 403 before any write. Keeping them means an old link or a stale bookmark
    // gets a clean "not available" instead of a 404, and nothing about the refusal depends on
    // the route being absent.
    //
    // DELETING THEM WOULD BE WORSE, and this is measured rather than assumed. Three live
    // references resolve these NAMES at render or test time, and route() on an unregistered
    // name raises RouteNotFoundException -- a 500 on a page that currently loads:
    //   resources/views/plans/stripe.blade.php:1871  route('pay.payhere.payment') -- and its
    //     @if at :1863 is `isset(...) == 'on'`, i.e. `true == 'on'`, which is TRUE in PHP 8,
    //     so the block renders whenever payhere_merchant_secret is non-empty, regardless of
    //     is_payhere_enabled. That view belongs to another agent, so it is not edited here.
    //   tests/Feature/Security/PlanPaymentInitiatorAvailabilityTest.php:69,106
    //   tests/Feature/Security/PlanPaymentFailClosedTest.php:80,959
    Route::post('plan-pay-with-payhere', [PayHerePaymnetController::class, 'planPayWithPayHere'])->name('pay.payhere.payment');
    Route::any('plan-get-payhere-status/{plan_id}', [PayHerePaymnetController::class, 'planGetPayHereStatus'])->name('plan.get.payhere.status');

    Route::post('plan-pay-with-authorizenet', [AuthorizeNetPaymnetController::class, 'planPayWithAuthorizeNet'])->name('pay.authorizenet.payment');
    Route::post('/plan-get-authorizenet-status', [AuthorizeNetPaymnetController::class, 'planPayWithAuthorizeNetData'])->name('plan.get.authorizenet.status');

    Route::post('plan-pay-with-tap', [TapPaymnetController::class, 'planPayWithTap'])->name('pay.tap.payment');
    Route::get('/plan-get-tap-status', [TapPaymnetController::class, 'planGetTapStatus'])->name('plan.get.tap.status');

    Route::post('plan-pay-with-phonepe', [PhonePePaymentController::class, 'planPayWithPhonePe'])->name('pay.phonepe.payment');
    Route::any('/plan-get-phonepe-status', [PhonePePaymentController::class, 'planGetPhonePeStatus'])->name('plan.get.phonepe.status');

    Route::post('plan-pay-with-paddle', [PaddlePaymentController::class, 'planPayWithPaddle'])->name('pay.paddle.payment');
    Route::any('/plan-get-paddle-status', [PaddlePaymentController::class, 'planGetPaddleStatus'])->name('plan.get.paddle.status');
    Route::any('/plan-get-paddle', [PaddlePaymentController::class, 'planGetStatus'])->name('plan.get.paddle');

    Route::post('plan-pay-with-paiementpro', [PaiementProPaymentController::class, 'planPayWithPaiementpro'])->name('pay.paiementpro.payment');
    Route::any('/plan-get-paiementpro-status', [PaiementProPaymentController::class, 'planGetPaiementproStatus'])->name('plan.get.paiementpro.status');

    Route::post('plan-pay-with-fedpay', [FedPayPaymentController::class, 'planPayWithFedPay'])->name('pay.fedpay.payment');
    Route::any('/plan-get-fedpay-status', [FedPayPaymentController::class, 'planGetFedPayStatus'])->name('plan.get.fedpay.status');

    // easebuzz
    Route::post('/plan-pay-with-easebuzz', [EasebuzzController::class, 'planPayWithEasebuzz'])->name('plan.pay.with.easebuzz');
    Route::match(['get', 'post'], '/plan-easebuzz-payment-return', [EasebuzzController::class, 'return_url'])->name('plan.easebuzz.return');
    Route::match(['get', 'post'], 'plan-easebuzz-payment-notify', [EasebuzzController::class, 'notify_url'])->name('plan.get.easebuzz.notify');

    //nmi
    Route::post('/plan/company/nmi', [NMIPayController::class, 'planPayWithNMI'])->name('plan.pay.with.nmi');
    Route::any('/plan/company/nmi/payment/{plan_id}', [NMIPayController::class, 'planPayWithNMIView'])->name('plan.pay.with.nmi.view');

    //PayU
    Route::post('/plan-pay-with-payu', [PayUPaymentController::class, 'planPayWithPayU'])->name('plan.pay.with.payu');
    Route::any('/plan-payu-payment/status/{plan_id}', [PayUPaymentController::class, 'planGetPayUStatus'])->name('plan.payu.status');
    
    // Paynow
    Route::post('plan-pay-with/paynow', [PaynowController::class, 'planPayWithPaynow'])->name('plan.pay.with.Paynow');
    Route::get('plan-get-Paynow-status/{plan_id}', [PaynowController::class, 'planGetPaynowStatus'])->name('plan.get.Paynow.status');

    //MyFatoorah
    Route::post('/plan/company/myfatoorah', [MyFatoorahController::class, 'planPayWithmyfatoorah'])->name('plan.pay.with.myfatoorah');
    Route::any('/myfatoorah/call_back', [MyFatoorahController::class, 'paymentCallback'])->name('myfatoorah.call_back');
    // Sofort
    Route::post('plan-sofort-payment', [SofortController::class, 'addpayment'])->name('sofort.payment');
    Route::post('/plan-pay-with-soforts', [SofortController::class, 'failure'])->name('plan.payment.failure');
    Route::any('/plan-pay-with-sofort', [SofortController::class, 'success'])->name('plan.payment.success');

    // ESewa
    Route::post('plan-esewa-payment', [ESewaPaymentController::class, 'addpayment'])->name('esewa.payment');
    Route::post('/plan-pay-with-esewa', [ESewaPaymentController::class, 'failure'])->name('plan.esewa.payment.failure');
    Route::any('/plan-pay-with-esewa', [ESewaPaymentController::class, 'success'])->name('plan.esewa.payment.success');

    // DPO
    Route::any('plan-pay-with/DPO/create', [DPOPayController::class, 'create'])->name('plan.dpo.view');
    Route::any('plan-pay-with/DPO', [DPOPayController::class, 'planPayWithDPOPay'])->name('plan.pay.with.dpo');
    Route::any('plan-get-DPO/{plan_id}', [DPOPayController::class, 'planGetDPOPayStatus'])->name('plan.get.dpo.status');

    //Braintree

    Route::post('/plan/payment', [BraintreeController::class, 'planPayWithBraintree'])->name('plan.pay.with.braintree');
    Route::post('/plan/payment/status', [BraintreeController::class, 'planGetBraintreeStatus'])->name('plan.braintree.status');
    Route::get('pay', [BraintreeController::class, 'pay'])->name('braintree.pay');

    //Powertranz
    Route::any('plan-pay-with/Powertranz/create', [PowertranzPaymentController::class, 'create'])->name('plan.Powertranz.view');
    Route::any('plan-pay-with/Powertranz', [PowertranzPaymentController::class, 'planPayWithPowertranz'])->name('plan.pay.with.Powertranz');
    Route::any('plan-get-Powertranz-status/{plan_id}', [PowertranzPaymentController::class, 'planGetPowertranzStatus'])->name('plan.get.Powertranz.status');

    //SSLCommerz
    Route::post('plan-pay-with/sslcommerz', [SSLCommerzPaymentController::class, 'planPayWithSSLCommerz'])->name('plan.sslcommerz.view');
    Route::any('/plan/sslcommerz/status/{plan_id}', [SSLCommerzPaymentController::class, 'planGetSSLCommerzStatus'])->name('plan.get.sslcommerz.status');

    ///*************************cache setting******************** ***/
    /*
     * F197 (b). `cache:clear` REMOVED FROM THIS ROUTE, and the compiled-artifact clears kept.
     *
     * This is a GET inside the `['auth','xss','setlocate','verified']` group with NO permission
     * check, so any logged-in merchant could reach it -- and `cache:clear` empties the DEFAULT
     * store, which in production holds every tenant's `gateway-return-claim:*`,
     * `paymera_pending_*`, `paymera_claim_*` and `paymera_lock_*`. One merchant pressing "Clear
     * Cache" on their own settings screen destroyed another merchant's in-flight checkout and
     * un-took the replay claim that stops one capture becoming two paid orders.
     *
     * WHAT THE BUTTON IS FOR, and why the replacement is not a loss. The other five commands clear
     * COMPILED ARTEFACTS -- routes, views, config, the optimisation manifest -- which is what a
     * settings screen's "clear cache" is for and which carries no payment state. The one thing
     * `cache:clear` additionally bought was dropping `settings_store_<id>`, the `rememberForever`
     * entry `Utility::GetValByName()` wrote until 2026-12-22 and nothing else forgot. It is forgotten
     * directly, for the store the caller is actually in, which is the same targeted shape the F188
     * slice used on the language routes.
     *
     * STILL OPEN AND RECORDED, NOT FIXED HERE: this route has no permission check. That is a
     * separate question from the payment-cache destruction, and narrowing who may press a button
     * that now only clears compiled artefacts is a smaller matter than the flush was. See F197.
     */
    Route::get('/config-cache', function () {
      session()->put(['setting_tab' => 'cache_setting']);
      Artisan::call('optimize');
      Artisan::call('route:clear');
      Artisan::call('view:clear');

      /*
       * `--except=cache`, AND REMOVING THE EXPLICIT `cache:clear` WAS NOT ENOUGH WITHOUT IT.
       *
       * `optimize:clear` runs `cache:clear` as the FIRST of its six tasks
       * (`OptimizeClearCommand::getOptimizeClearTasks()`: cache, compiled, config, events, routes,
       * views). So dropping the explicit call left this route still emptying the whole store
       * through `optimize:clear` — the test drove the real route and caught it, which a
       * source-level assertion would not have.
       *
       * `--except` takes either the task key or the command name and is rejected from the task
       * list before anything runs, so this keeps `clear-compiled`, `config:clear`, `event:clear`,
       * `route:clear` and `view:clear` exactly as before and drops only the destructive one.
       */
      Artisan::call('optimize:clear', ['--except' => 'cache']);
      Artisan::call('config:clear');

      \Illuminate\Support\Facades\Cache::forget('settings_store_' . getCurrentStore());

      return redirect()->back()->with('success', 'Clear Cache successfully.');
    })->withoutMiddleware('setlocate');

    // **************************style custmization**************************
    Route::post('/customize-settings', [SettingController::class, 'CustomizeSetting'])->name('customize.settings');
    Route::post('/meta-seo-settings', [SettingController::class, 'SEOSetting'])->name('meta-seo.settings');

    Route::post('twilio-settings', [SettingController::class, 'TwilioSettings'])->name('twilio.settings');
    Route::post('chatgpt-setting', [SettingController::class, 'ChatgptSettings'])->name('chatgpt.setting');
    Route::post('stock-settings', [SettingController::class, 'StockSettings'])->name('stock.settings');

    /*
     * `CUST-005` / owner question `J19` — whether a product review requires a completed purchase.
     *
     * A POST ONLY. Its pane is fetched by `setting.form` with `data-tab=review_setting`, like every
     * sibling tab, so there is no new named GET route in the panel and no second settings screen.
     * Gated inside the handler by `StoreSettingsAccess::permits()`, as the 28 sibling settings
     * writers are -- `P1-SEC-27` records what this family cost when a POST target had no check.
     */
    Route::post('review-settings', [SettingController::class, 'ReviewSettings'])->name('review.settings');

    /*
     * `PRICE-004` / `PRICE-005` / owner ruling `J18` — the merchant's discount-stacking rule.
     * Its own controller, gated by `StoreSettingsAccess::permits()` in the handler, inside this
     * group's middleware exactly as the 28 sibling settings writers are.
     */
    Route::post('discount-settings', [\App\Http\Controllers\DiscountStackSettingController::class, 'store'])->name('discount.settings');

    /*
     * `P03-MP-01` §8 bullet 8 — the merchant's own control over appearing in the platform store
     * directory (`GET /sitemap.xml`, the `<sitemapindex>` over every active store). Its own
     * controller for the reason the line above has one, gated in the handler, inside this group's
     * middleware exactly as its 29 sibling settings writers are.
     *
     * POST ONLY, and the control renders inside the SEO tab's existing `storefront_visibility`
     * panel — so no new named GET route, and no new help surface obligation.
     */
    Route::post('storefront-directory-listing', [\App\Http\Controllers\Storefront\StorefrontDirectoryListingController::class, 'store'])
        ->name('storefront.directory.listing');

    /** Email Setting Routes */
    Route::post('email-settings', [SettingController::class, 'saveEmailSettings'])->name('email.settings');
    Route::post('email-test', [SettingController::class, 'TestMail'])->name('email.test');
    Route::post('test-send-mail', [SettingController::class, 'testSendMail'])->name('test.send.mail');
    Route::post('get-email-fields', [SettingController::class, 'getEmailSettingFields'])->name('get.email.fields');
    Route::post('email-notification-status', [EmailTemplateController::class, 'updateEmailNotificationStatus'])->name('update.email.statue');

    /** Email Templates Routes */
    Route::get('email_template_lang/{lang?}', [EmailTemplateController::class, 'emailTemplate'])->name('email_template');
    Route::get('email_template_lang/{id}/{lang?}', [EmailTemplateController::class, 'manageEmailLang'])->name('manage.email.language');
    Route::put('email_template_lang/{id}/', [EmailTemplateController::class, 'updateEmailSettings'])->name('updateEmail.settings');

    /** Shipping Routes */
    Route::resource('shipping', ShippingController::class);

    /** Shipping Zone Routes */
    Route::resource('shipping-zone', ShippingZoneController::class);
    Route::post('shipping-states-list', [ShippingZoneController::class, 'states_list'])->name('shipping-states.list');

    /** Shipping Method Routes */
    Route::resource('shipping-method', ShippingMethodController::class);
    Route::get('{id}/free-shipping-edit', [ShippingMethodController::class, 'freeShippingEdit'])->name('free-shipping.edit');
    Route::post('{id}/free-shipping', [ShippingMethodController::class, 'freeShippingUpdate'])->name('free-shipping.update');
    Route::get('{id}/local-shipping-edit', [ShippingMethodController::class, 'localShippingEdit'])->name('local-shipping.edit');
    Route::post('{id}/local-shipping', [ShippingMethodController::class, 'localShippingUpdate'])->name('local-shipping.update');

    /** Blog Routes */
    // GAP-268. MEASURED: BlogController has no `show`; the other six exist.
    Route::resource('blog', BlogController::class)->except(['show']);
    /** Blog  Category Routes */
    Route::resource('blog-category', BlogCategoryController::class);

    // webhook Setting
    Route::resource('webhook', WebhookController::class);

    /** Tax Routes */
    Route::resource('taxes', TaxController::class);
    Route::resource('taxes-method', TaxMethodController::class)->except(['create']);
    Route::get('taxes-method/create/{tax_option_id}', [TaxMethodController::class, 'create'])->name('taxes-method.create');
    Route::post('tax-option-settings', [TaxOptionController::class, 'taxSettings'])->name('tax-option.settings');
    Route::post('cities-list', [TaxMethodController::class, 'cities_list'])->name('cities.list');
    Route::post('states-list', [ShippingZoneController::class, 'states_list'])->name('states.lists');

    /** Flash Sale */
    Route::resource('flash-sale', FlashSaleController::class);
    Route::post('update-flashsale-status', [FlashsaleController::class, 'updateStatus'])->name('update-flashsale-status');
    Route::post('get-options', [FlashSaleController::class, 'get_options'])->name('get.options');
    /** Faqs Routes */
    Route::resource('faqs', FaqController::class);
    // Store Setting
    /*
     * `ADM-002` — THE EARLIER OF TWO IDENTICAL `Route::resource('stores', …)` DECLARATIONS IS GONE.
     *
     * `ADM-002`'s *Next action* in the traceability matrix asked for exactly this: *"Remove one of
     * the two `Route::resource('stores', …)` declarations, or record why both stand."* There were
     * two, 26 lines apart, inside this same group, byte-identical — the shape CLAUDE.md §1 warns
     * about, where *later route declarations REPLACE earlier ones for the same method+URI, silently
     * dropping the earlier middleware.* One `Route::resource` generates seven routes, so this was
     * the widest version of that defect in the file.
     *
     * NOTHING WAS LOST TODAY AND THAT WAS ALREADY MEASURED, which is why this is a cleanup and not
     * a fix: `NoAccidentalDuplicateRouteDeclarationsTest` carried it as a declared EXACT
     * re-declaration — same action, same name, same middleware — and found no `stores` duplicate in
     * the BUILT table, because `RouteCollection::add()` had already collapsed the seven pairs.
     *
     * THE LATER DECLARATION IS THE ONE KEPT, DELIBERATELY. It is the one that was WINNING the slot,
     * so keeping it leaves the built table's registration order for every `stores.*` route exactly
     * as it was. Removing the later one and keeping this earlier one would have installed a
     * different — if identical — route object at a different position, which is a change nobody
     * needs to reason about. MEASURED rather than argued: the whole built table was dumped before
     * and after (1,495 routes; method, uri, name, action and gathered middleware, sorted) and the
     * two dumps are IDENTICAL. `stores/user/create` is three segments, so `stores/{store}` never
     * matched it and its position relative to the surviving resource is immaterial.
     */
    Route::get('stores/user/create', [StoreController::class, 'userCreate'])->name('store.user.create');
    Route::get('store/customdomain', [StoreController::class, 'customDomain'])->name('store.customdomain');
    Route::get('store/subdomain', [StoreController::class, 'subDomain'])->name('store.subdomain');
    /*
     * P2-SEC-F12(b). POST, NOT GET -- the same finding as `change-store` one screen away, found
     * by the independent review of that fix rather than by the sweep that produced it.
     *
     * `changeStatus()` writes `stores.is_active` from query input, so as a GET
     * `<img src="/store/change-status?id=<a store the caller owns>&status=0">` on any page a
     * signed-in merchant visits takes that storefront OFFLINE -- no token, no click, and link
     * prefetching reaches it too. `resolveOwnedStore()` confines it to the caller's own stores
     * and the last-active-store guard saves a single-store merchant, so a merchant with two or
     * more stores is the exposed case.
     *
     * The route NAME is unchanged, and both callers are jQuery `$.ajax` calls in
     * store/index.blade.php and store/list.blade.php; each is switched to POST and now sends the
     * CSRF token. There is no bookmarkable use of this uri -- it answers JSON to a toggle.
     */
    Route::post('store/change-status', [StoreController::class, 'changeStatus'])->name('store.active.status');
    Route::get('store/list', [StoreController::class, 'list'])->name('store.list');

    Route::post('pwa-settings/{id}', [StoreController::class, 'pwaSetting'])->name('pwa.setting');
    Route::post('/cookie-setting', [SettingController::class, 'CookieSettings'])->name('cookie.setting');
    Route::any('/cookie-consent', [SettingController::class, 'CookieConsent'])->name('cookie-consent');

    Route::resource('stores', StoreController::class);
    Route::get('store-reset-password/{id}', [StoreController::class, 'storeResetPassword'])->name('stores.reset.password');
    Route::post('store-reset-password-update/{id}', [StoreController::class, 'storeResetPasswordUpdate'])->name('stores.reset.password.update');

    /*
     * P2-SEC-F12. POST, NOT GET -- this writes `users.current_store`, the tenant pointer every
     * `where('store_id', getCurrentStore())` in the application reads.
     *
     * As a GET it was a state-changing request with no CSRF token, so it fired from a
     * third-party page's `<img src>` or link, and from browser link prefetching with no click at
     * all. `changeStore()` ownership-checks the target (R4-03), so the reachable effect was
     * bounded to flipping a merchant between stores they already own -- not a cross-tenant
     * write -- but that is still a silent tenant switch, and every screen the merchant then
     * loads reports another store's data as if they had asked for it. P2-01-11 made switching a
     * permanently visible control rather than an admin-only menu item, which is what moved this
     * from recorded to fixed.
     *
     * The ROUTE NAME is unchanged, so `route('change.store', $id)` still resolves for every
     * caller; both of them (partision/header.blade.php and partision/workspace-chip.blade.php)
     * are converted to posting forms in the same change. A bookmarked GET now answers 405,
     * which is the correct answer for this URI and is asserted in TenantSwitchTest.
     */
    Route::post('/change-store/{id}', [StoreController::class, 'changeStore'])->name('change.store');

    Route::resource('testimonial', TestimonialController::class);
    Route::post('get-product', [TestimonialController::class, 'get_product'])->name('get.product');

    Route::resource('category', CategoryController::class);

    Route::resource('product', ProductController::class);
    Route::get('product-list', [ProductController::class, 'list'])->name('product.list');

    Route::post('get-slug', [ProductController::class, 'get_slug'])->name('get.slug');

    // Menus Routes
    Route::resource('menus', MenuController::class)->except(['update']);
    Route::post('add-category-menu/{menu_id}', [MenuItemsController::class, 'addCategoryMenu'])->name('add.category.menu');
    Route::post('add-page-menu/{menu_id}', [MenuItemsController::class, 'addPageMenu'])->name('add.page.menu');
    Route::post('add/customlink/{menu_id}', [MenuItemsController::class, 'addCustomLink'])->name('add.customlink.menu');
    Route::post('add-brand-menu/{menu_id}', [MenuItemsController::class, 'addBrandMenu'])->name('add.brand.menu');
    Route::post('add-product-menu/{menu_id}', [MenuItemsController::class, 'addProductMenu'])->name('add.product.menu');
    Route::post('add-blog-menu/{menu_id}', [MenuItemsController::class, 'addBlogMenu'])->name('add.blog.menu');
    Route::post('/menu/update-order', [MenuController::class, 'updateOrder'])->name('menu.updateOrder');
    Route::post('/menu/add-item', [MenuController::class, 'addItem'])->name('menu.addItem');
    Route::delete('/menu/delete-item/{id}', [MenuController::class, 'deleteItem'])->name('menu.deleteItem');
    Route::post('update/customlink/{id}', [MenuItemsController::class, 'updateCustomLink'])->name('update.customlink.menu');
    Route::delete('delete-custom-link/{id}', [MenuItemsController::class, 'deleteCustomLink'])->name('delete.custom.link.menu');

    // Pages Routes
    Route::resource('pages', PageController::class);
    Route::post('update-page-status', [PageController::class, 'updateStatus'])->name('update-page-status');

    Route::resource('deliveryboy', DeliveryBoyController::class);
    Route::get('deliveryboy/reset-password/{id}', [DeliveryBoyController::class, 'resetPassword'])->name('deliveryboy.reset');
    Route::post('deliveryboy/reset/{id}', [DeliveryBoyController::class, 'updatePassword'])->name('deliveryboy.reset.password');
    Route::get('deliveryboy-list', [DeliveryBoyController::class, 'list'])->name('deliveryboy.list');

    Route::post('order-assign', [OrderController::class, 'order_assign'])->name('order.assign');

    Route::resource('product-attributes', ProductAttributeController::class);

    Route::post('products/attrinbute_option', [ProductController::class, 'attribute_option'])->name('products.attribute_option');

    Route::post('products/attribute_combination', [ProductController::class, 'attribute_combination'])->name('products.attribute_combination');

    Route::get('add-attribute-option/{id?}', [ProductAttributeOptionController::class, 'create'])->name('product-attribute-option.create');

    Route::get('attribute-option/{id?}', [ProductAttributeOptionController::class, 'show'])->name('product-attribute-option.show');

    Route::post('store-attribute-option/{id?}', [ProductAttributeOptionController::class, 'store'])->name('product-attribute-option.store');

    Route::post('product-attribute/option', [ProductAttributeOptionController::class, 'option'])->name('attribute-option');

    Route::get('edit-attribute-option/{id?}', [ProductAttributeOptionController::class, 'edit'])
      ->name('product-attribute-option.edit');

    Route::delete('delete-attribute-option/{id?}', [ProductAttributeOptionController::class, 'destroy'])->name('product-attribute-option.destroy');

    Route::post('update-attribute-option/{id?}', [ProductAttributeOptionController::class, 'update'])->name('product-attribute-option.update');

    Route::post('products/attribute_combination', [ProductController::class, 'attribute_combination'])->name('products.attribute_combination');

    Route::post('products/sku_combination', [ProductController::class, 'sku_combination'])->name('products.sku_combination');

    Route::delete('products/{id}/delete', [ProductController::class, 'file_delete'])->name('products.file.detele');

    Route::put('products/attribute_combination/edit', [ProductController::class, 'attribute_combination_edit'])->name('products.attribute_combination_edit');
    /*
     * `PUT products/sku_combination/edit` IS GONE. P1-INV-10 (b).
     *
     * It pointed at `ProductController::sku_combination_edit`, which does not exist -- grep over
     * app/, routes/, resources/ and packages/ found the name in that route declaration and
     * nowhere else -- so every request to it raised BadMethodCallException, a 500. The twin of
     * S36's addToCartVariant.
     *
     * REMOVED rather than pointed at a method, because nothing calls it: `route(
     * 'products.sku_combination_edit')` appears in no Blade template and no JavaScript (0 hits in
     * resources/ and public/). The POST sibling `products.sku_combination` -> `sku_combination()`
     * is left alone -- BUT NOT FOR THE REASON THIS COMMENT GAVE, and the reason it gave is why
     * nobody looked again. It read "its method exists, so it does not 500". **The METHOD exists;
     * the VIEW does not.** `sku_combination()` returns `view('product.sku_combinations')`, which
     * is absent, so the route answers HTTP 500 for a verified provisioned merchant -- measured,
     * with 0 references to `sku_combination` in `resources/` or `public/`. A question answered
     * about the wrong object: true of the method, false of the route, and the claim is what
     * caused this route to be passed over by the census that withdrew its sibling. `GAP-318`.
     *
     * It is STILL left alone, on three grounds that do hold: nothing calls it; its live
     * replacement is `attribute_combination_data()`, the renderer the product editor actually
     * injects; and inventing a Blade file for an endpoint nothing calls is building a feature,
     * while deleting the route reopens P1-INV-10. `KnownUnrenderableRoutesTest` pins it in the
     * FALSE direction -- whoever makes that view exist is told to delete the test and correct
     * this paragraph.
     */
    Route::any('products/attribute_combination_data/edit', [ProductController::class, 'attribute_combination_data'])->name('products.attribute_combination_data');

    Route::delete('product-attribute-delete/{id}', [ProductController::class, 'product_attribute_delete'])->name('product.attribute.delete');

    /*
     * D-26 -- the one image a product variant may carry. Add/replace and remove.
     *
     * In this group, so they inherit its middleware; declared ONCE each, because a later
     * declaration of the same method+URI silently replaces an earlier one along with its
     * middleware (CLAUDE.md). Both handlers gate on `Edit Products` and resolve ownership through
     * the variant's PRODUCT before touching anything.
     */
    Route::post('products/variant-image', [ProductController::class, 'variant_image_store'])->name('product.variant.image.store');
    Route::delete('products/variant-image', [ProductController::class, 'variant_image_destroy'])->name('product.variant.image.destroy');

    // GAP-268. MEASURED: AppSettingController defines index, create and store (plus named
    // routes of its own below). show / edit / update / destroy were each an HTTP 500.
    Route::resource('app-setting', AppSettingController::class)->only(['index', 'create', 'store']);
    Route::get('mobile-screen-content', [AppSettingController::class, 'MobileScreenContent'])->name('mobilescreen.content');
    Route::post('theme-settings', [AppSettingController::class, 'ThemeSettings'])->name('theme.settings');
    Route::DELETE('ownerstore-remove/{id}', [StoreController::class, 'ownerstoredestroy'])->name('ownerstore.remove');

    Route::post('/seo-setting', [AppSettingController::class, 'seoSettings'])->name('seo.settings');
    Route::post('/shipping-label-setting', [AppSettingController::class, 'shippingLabelSettings'])->name('shippinglabel.settings');

    Route::post('site-setting', [AppSettingController::class, 'SiteSetting'])->name('site.setting');
    // Coupon Routes
    Route::get('coupon/export', [CouponController::class, 'fileExport'])->name('coupon.export');
    Route::resource('coupon', CouponController::class);

    //Woocommerce
    Route::post('woocommerce-settings', [SettingController::class, 'WoocommerceSettings'])->name('woocommerce.settings');

    Route::resource('woocom_coupon', WoocomCouponController::class);
    // GAP-268. MEASURED: WoocomProductController has no `create` or `store`; the other five exist.
    // GAP-268 follow-up. `->whereNumber()` because withdrawing `create` UNSHADOWED `show`:
    // `Route::resource` declares `<r>/create` before `<r>/{param}`, so `GET woocom_product/create`
    // began binding `{woocom_product} = 'create'` and reaching `@show`. MEASURED safe -- every
    // link passes a numeric id (`route('woocom_product.show'|'.edit', $customer->id)`,
    // resources/views/woocommerce/product_action.blade.php) -- and it hardens the parameter.
    Route::resource('woocom_product', WoocomProductController::class)
        ->except(['create', 'store'])
        ->whereNumber('woocom_product');
    // GAP-268. MEASURED: WoocomCategoryController has no `update` or `destroy`; the other five exist.
    Route::resource('woocom_category', WoocomCategoryController::class)->except(['update', 'destroy']);
    Route::resource('woocom_customer', WoocomCustomerController::class);

    // shopify
    Route::post('shopify-settings', [SettingController::class, 'shopifySettings'])->name('shopify.settings');

    // GAP-268. MEASURED: ShopifyProductController defines index, show and edit (plus
    // fetchProducts / getNextPageInfo). create / store / update / destroy were each an HTTP 500.
    // GAP-268 follow-up: see `woocom_product` above. `route('shopify_product.show'|'.edit',
    // $product_data['id'])` (resources/views/shopify/product.blade.php) is a Shopify numeric id.
    Route::resource('shopify_product', ShopifyProductController::class)
        ->only(['index', 'show', 'edit'])
        ->whereNumber('shopify_product');
    // GAP-268. MEASURED: ShopifyCategoryController has no `create` or `store`; the other five exist.
    // GAP-268 follow-up: see `woocom_product` above. `route('shopify_category.show'|'.edit',
    // $cat_data['id'])` (resources/views/shopify/category.blade.php) is a Shopify numeric id.
    Route::resource('shopify_category', ShopifyCategoryController::class)
        ->except(['create', 'store'])
        ->whereNumber('shopify_category');
    Route::resource('shopify_customer', ShopifyCustomerController::class);
    Route::resource('shopify_coupon', ShopifyCouponController::class);

    Route::post('whatsapp-settings', [SettingController::class, 'WhatsappSettings'])->name('whatsapp.settings');
    // Route::post('custom-msg', [StoreController::class, 'customMassage'])->name('customMassage');
    Route::get('store/{id}/login-with-admin', [StoreController::class, 'LoginWithAdmin'])->name('login.with.admin');
    Route::get('login-with-admin/exit', [StoreController::class, 'ExitAdmin'])->name('exit.admin');
    Route::get('{id}/stores-link', [StoreController::class, 'StoreLinks'])->name('stores.link');
    Route::get('stores/{id}/plan', [StoreController::class, 'upgradePlan'])->name('plan.upgrade');
    Route::get('store-plan-active/{id}/plan/{pid}', [StoreController::class, 'activePlan'])->name('plan.active');

    /** System Setting Routes */
    Route::post('system-settings', [SettingController::class, 'SystemSettings'])->name('system.settings');

    /** Currency Setting Routes */
    Route::post('currency-settings', [SettingController::class, 'currencySettings'])->name('currency.settings');
    Route::post('update-note-value', [SettingController::class, 'updateNoteValue'])->name('update.note.value');

    // Profile route
    Route::get('profile', [UserController::class, 'profile'])->name('profile');
    Route::post('edit-profile', [UserController::class, 'editprofile'])->name('update.account');
    Route::put('user-password-update', [UserController::class, 'password_update'])->name('user.password.update');
    Route::get('user-list', [UserController::class, 'list'])->name('user.list');

    // SEC-F5. Theme install/delete/enable unpack or activate code inside the
    // running application, so they are platform-operator actions. The Gate is
    // defined in AuthServiceProvider::boot(). Each controller method ALSO calls
    // $this->authorize() itself, so the control does not rest on this grouping
    // alone -- relying on grouping alone is what failed in SEC-F2.
    Route::middleware('can:manage-platform-addons')->group(function () {
        // GAP-268. MEASURED: AddonController defines index, create and destroy (plus
        // ThemeInstall / ThemeEnable / AddonApps, declared by name just below). store / show /
        // edit / update were each an HTTP 500.
        Route::resource('addon', AddonController::class)->only(['index', 'create', 'destroy']);
        Route::get('addon-apps', [AddonController::class, 'AddonApps'])->name('addon.apps');
        Route::post('theme-addon', [AddonController::class, 'ThemeInstall'])->name('addon.theme');
        Route::post('theme-enable', [AddonController::class, 'ThemeEnable'])->name('theme.enable');

        /*
         * MARKET-002 / MARKET-004. THE ADD-ON REVIEW REGISTER.
         *
         * Declared inside this group, beside install and theme-enable, because it decides the same
         * question they do: whether code that arrived by upload may run. `ModuleTrust` refuses an
         * uploaded package until a decision is recorded here, so without these three routes the
         * install door would be a dead end — and removing the ability to install is not what
         * MARKET-004 asks for; it asks for untrusted code not to EXECUTE.
         *
         * `can:manage-platform-addons` is the Gate (AuthServiceProvider::boot()), a `users.type`
         * string comparison. NOT an `isAbleTo()` permission name: CLAUDE.md §1 records that
         * Laratrust has no operator bypass, so a permission check would refuse the platform
         * operator on any database where the name was not seeded for their role. Every method
         * asserts the Gate again itself, for the reason the comment above this group gives.
         */
        Route::get('module-review', [ModuleReviewController::class, 'index'])->name('module.review.index');
        Route::get('module-review/{subject_type}/{subject}', [ModuleReviewController::class, 'show'])->name('module.review.show');
        Route::post('module-review-decision', [ModuleReviewController::class, 'decide'])->name('module.review.decide');
    });

    /*
     * P5-4 — THE MERCHANT ANALYTICS SCREEN. ANA-001…ANA-004.
     *
     * Declared beside the reports because it IS one and shares their gate. `ReportPermission` is
     * attached explicitly here rather than inherited from a constructor, because the handler lives on
     * its own controller (ReportController cannot run under the Feature suite at all: 36 `MONTH(` and
     * 9 `YEAR(` in `selectRaw` are absent from SQLite, so a screen whose purpose is honest figures
     * would have been untestable). The action method is `index`, which `ReportPermission::ACTIONS`
     * maps to the seeded `Manage Reports` — no new permission name, because a name absent from
     * `Utility::addNewData()` cannot exist as a row and evaluates false for everybody, the tenant
     * owner included. The middleware's own ordering (operator, then tenant owner, then permission) is
     * what makes this correct for the platform operator, who holds no Laratrust role.
     */
    Route::get('analytics', [\App\Http\Controllers\MerchantAnalyticsController::class, 'index'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.index');

    /**
     * `MKT-001` (c). THE MARKETING SECTION'S LANDING PAGE.
     *
     * `CompanyMenuListener` registered `marketing` with `'route' => ''` -- a sidebar parent that was
     * a container and nothing else, so "marketing" had nowhere to go. This is where it goes.
     *
     * NO middleware of its own -- WHICH IS NOT THE SAME AS NO MIDDLEWARE, and the distinction is
     * spelled out because CLAUDE.md records this codebase misreading it repeatedly (a `-guest`
     * route suffix that is not public). This declaration sits inside the
     * `['auth', 'xss', 'setlocate', 'verified']` group, so `route:list -v` shows `web`,
     * `Authenticate`, `XSS`, `SetLocate` and `EmailIsVerified` on it: an anonymous visitor never
     * reaches the handler. What it adds NOTHING of is a marketing gate.
     *
     * AND THAT IS DELIBERATE, as the opposite of the `/analytics` line
     * above. `ReportPermission` exists because the report screens are a family with an action map;
     * the marketing screens are gated INSIDE their handlers by the one shared predicate
     * `MarketingScreenAccess::refusal()`, and all five of them do it that way. A new middleware here
     * would be a second place the question is asked -- and CLAUDE.md records that a handler-level
     * check behind an `abort()`ing middleware is invisible to an HTTP test, which is how a gateless
     * handler passed a green suite. One question, in the handler, callable directly by a test.
     *
     * NO PARAMETER, so there is no identifier for the request to supply. The store is never read.
     */
    Route::get('marketing', [\App\Http\Controllers\MarketingOverviewController::class, 'index'])
        ->name('marketing.overview');


    /**
     * P5-8. The same figures as a file. SAME middleware as the screen -- an export with a weaker
     * guard than the surface it exports is how a control gets lost. `ReportPermission::ACTIONS`
     * maps `export` to the same seeded `Manage Reports` as `index`, so no new permission name is
     * introduced (a name absent from `Utility::addNewData()` cannot exist as a row and evaluates
     * false for everybody, the tenant owner included).
     */
    Route::get('analytics/export', [\App\Http\Controllers\MerchantAnalyticsController::class, 'export'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.export');

    /**
     * ANA-003. A merchant's standing request for that export on a schedule.
     *
     * SAME MIDDLEWARE AS THE SCREEN AND THE DOWNLOAD, for the reason the note above gives: a write
     * that creates a recurring send must not be reachable by anyone who cannot read the figures it
     * would send. `ReportPermission::ACTIONS` names both actions explicitly rather than leaning on
     * its fail-closed fallback.
     *
     * The RECIPIENT is not a parameter -- see `AnalyticsReportSchedule`. It is the authenticated
     * user's own account address, so this cannot become an authenticated mail relay.
     */
    Route::post('analytics/schedules', [\App\Http\Controllers\MerchantAnalyticsController::class, 'storeSchedule'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.schedules.store');

    Route::delete('analytics/schedules/{id}', [\App\Http\Controllers\MerchantAnalyticsController::class, 'destroySchedule'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.schedules.destroy');

    /**
     * ANA-003(d). Pause or resume a schedule without destroying its configuration.
     *
     * SAME MIDDLEWARE AS THE SCHEDULE'S OWN CREATE AND DELETE, because it is the same authority:
     * it decides whether this store's figures are e-mailed on a timer. `ReportPermission::ACTIONS`
     * names `setScheduleActive` explicitly rather than leaning on the fail-closed fallback.
     *
     * POST AND NOT PATCH, matching the five sibling writes on this screen: the panel's forms are
     * plain Blade forms and the only method-spoofed one here is the DELETE above, which needs the
     * verb to distinguish it from the create on the same path.
     *
     * The desired state travels in the body as `active` rather than being inferred, so a double
     * submit is idempotent -- see the handler for why a toggle is not.
     */
    Route::post('analytics/schedules/{id}/active', [\App\Http\Controllers\MerchantAnalyticsController::class, 'setScheduleActive'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.schedules.active');

    /**
     * ANA-009. The merchant's own floors on their own metrics.
     *
     * SAME MIDDLEWARE AS THE SCREEN, and for a sharper reason than the schedule route above: this
     * write decides what the store is told about its money, so it must not be reachable by someone
     * who cannot read those figures on the screen. `ReportPermission::ACTIONS` names
     * `storeThresholds` explicitly; its fallback is `Manage Reports` fail-closed, which would have
     * been the same answer, but an unnamed action is an accident waiting for the next permission.
     *
     * NO STORE PARAMETER. The target store is `resolveStore()`'s, i.e. the authenticated
     * principal's, and an operator with nothing selected is refused rather than writing onto store 1.
     */
    /**
     * `ANA-003`(b) — CUSTOM REPORTS: the merchant defines the report, these four routes serve it.
     *
     * SAME MIDDLEWARE AS `/analytics` AND ITS EXPORT, for the reason the notes above give and one
     * more that is specific to this surface: a custom report reads the same `orders` rows the
     * analytics screen reads, grouped differently. A weaker gate here would hand every figure on
     * that screen to a principal who may not open it, by a different URL — which is exactly
     * `P1-SEC-09`, the defect `ReportPermission` was written for. `ReportPermission::ACTIONS`
     * names all four actions EXPLICITLY rather than leaning on its fail-closed fallback, so
     * deleting an entry reddens `AnalyticsRouteAuthorizationCensusTest` instead of silently
     * falling back to the same answer by accident.
     *
     * THE ROUTE NAMES ALL BEGIN `analytics.`, which is not cosmetic:
     * `ContextualHelp::surfaceForRoute()` keys on the FIRST dot-segment, so these four resolve the
     * `reports` help surface that `analytics.index` already resolves — and the guide gained a
     * section on custom reports in both languages with this change, rather than pointing a new
     * screen at prose that does not mention it.
     *
     * THE DELETE TAKES NO ROUTE PARAMETER. A report is identified by the name a merchant typed,
     * which may contain a slash or Arabic letters, so it travels in the body; see
     * `MerchantAnalyticsController::destroyCustomReport()`.
     */
    Route::get('analytics/reports', [\App\Http\Controllers\MerchantAnalyticsController::class, 'customReports'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.reports');

    Route::get('analytics/reports/export', [\App\Http\Controllers\MerchantAnalyticsController::class, 'exportCustomReport'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.reports.export');

    Route::post('analytics/reports', [\App\Http\Controllers\MerchantAnalyticsController::class, 'storeCustomReport'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.reports.store');

    Route::delete('analytics/reports', [\App\Http\Controllers\MerchantAnalyticsController::class, 'destroyCustomReport'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.reports.destroy');

    Route::post('analytics/thresholds', [\App\Http\Controllers\MerchantAnalyticsController::class, 'storeThresholds'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.thresholds.store');

    /**
     * `D2` / `GAP-225` -- the trend, unusual-figure and forecast settings. `ANA-009`'s other half.
     *
     * SAME MIDDLEWARE AS THE FLOOR'S OWN WRITE, for the same reason: a write that decides what this
     * store calls a drop, or calls unusual, must not be reachable by somebody who cannot read the
     * figures it is about. `ReportPermission::ACTIONS` names `storeMovementSettings` explicitly
     * rather than leaning on the fail-closed fallback, because an implicit gate is one nobody can
     * find by reading that map.
     *
     * IT CONFIGURES AND SENDS NOTHING. `MetricMovement` computes and explains; `D2` keeps outbound
     * delivery disabled until approved configuration exists, and a safe-set import census over that
     * class fails on anything that could deliver.
     */
    Route::post('analytics/movement', [\App\Http\Controllers\MerchantAnalyticsController::class, 'storeMovementSettings'])
        ->middleware(\App\Http\Middleware\ReportPermission::class)
        ->name('analytics.movement.store');

    /**
     * P5-7. THE SAME FIGURES ACROSS EVERY TENANT, for the platform operator only.
     *
     * `PlatformOperatorOnly` and NOT `ReportPermission`, which is the difference that matters. The
     * report middleware admits three principals in order -- operator, then the tenant OWNER, then
     * the holder of `Manage Reports` -- and the second and third of those are merchants. This
     * handler reads EVERY store (`Store` is not in `config/tenancy.php`'s `scoped_models`, so no
     * global scope narrows it for anybody), so admitting a tenant owner here would be a
     * cross-tenant disclosure. A merchant also creates their own roles, so a permission name is
     * substantially self-assignable and is the wrong shape of gate for this screen.
     *
     * Inside the same `auth` group, so an anonymous caller is redirected to sign in by `auth` --
     * which runs first -- rather than told 403 by the operator check. 403 and never 401 for a
     * signed-in non-operator: repo B maps any 401 to a forced logout.
     */
    Route::get('platform/analytics', [\App\Http\Controllers\PlatformAnalyticsController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.analytics');

    // P5-8. Same gate as the screen above, for the same reason, across every tenant at once.
    Route::get('platform/analytics/export', [\App\Http\Controllers\PlatformAnalyticsController::class, 'export'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.analytics.export');

    /*
     * GAP-195 / OPS-002 — REAL RESOURCE MEASUREMENTS, for the platform operator only.
     *
     * Declared here, beside the cross-tenant analytics screen, because it is the same kind of
     * surface and takes the same gate for the same reason: `PlatformOperatorOnly` and NOT a
     * permission name, because a merchant creates their own roles and a permission is therefore
     * substantially self-assignable, while the subject of this screen is the machine every tenant
     * shares. Inside the same `auth` group, so an anonymous caller is redirected to sign in by
     * `auth` — which runs first — rather than told 403 by the operator check; and 403 and never
     * 401 for a signed-in non-operator, because repo B maps any 401 to a forced logout.
     *
     * NO PARAMETER, ON PURPOSE. The handler reads nothing from the request, and a `path` segment
     * on a screen that calls `disk_free_space()` would hand the caller an arbitrary-filesystem
     * probe. `PlatformResourcesScreenTest` asserts that a query string changes nothing.
     */
    Route::get('platform/resources', [\App\Http\Controllers\SuperAdminResourcesController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.resources');

    /*
     * OPS-001 — THE DATABASE, QUEUE AND INTEGRATION MEASUREMENTS, for the platform operator only.
     *
     * The other three subjects of the recovered requirement whose SERVERS half is the route above:
     * "مراقبة الخوادم وقواعد البيانات والطوابير والتكاملات". A SEPARATE SCREEN rather than four
     * more tables on `platform/resources`, because the two answer different questions and fail
     * differently — `/platform/resources` is about the machine this request is running on, which is
     * one host of however many, while this one is about the shared database, the shared queue and
     * the integrations every tenant's checkout depends on. The resources screen's own closing
     * sentence named these three as unmeasured and now links here instead.
     *
     * Same gate as its neighbours and for the same reason: `PlatformOperatorOnly`, not a permission
     * name, because a merchant creates their own roles through the product and a permission is
     * therefore substantially self-assignable. AND THE SUBJECT MAKES IT STRICTER THAN THE MACHINE
     * SCREEN, NOT LOOSER: this page discloses, per payment gateway, how many stores have it
     * switched on and how many of those are misconfigured. That is commercial information about
     * third parties and an attacker's shopping list, so identity is the gate.
     *
     * NO PARAMETER, ON PURPOSE. The handler reads nothing from the request. A `store_id` in the
     * query string on a screen whose figures span every tenant would be a cross-tenant selector
     * wearing a filter's clothes, which `CLAUDE.md` records as having produced four separate
     * defects here. `PlatformOperationsScreenTest::test_a_query_string_changes_nothing` asserts it.
     */
    Route::get('platform/operations', [\App\Http\Controllers\SuperAdminOperationsController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.operations');

    /*
     * OPS-003 — THE PLATFORM'S OWN INCIDENT LOG, for the platform operator only.
     *
     * "إدارة الحوادث والتنبيهات والتشخيص" — incident, alert and diagnostics management. The RECORD
     * half: what went wrong with the shared infrastructure, the states it passed through, and who
     * moved it. The ALERT half is not here and is not coming by accident:
     * `App\Support\Operations\PlatformIncidentPolicy` records the five decisions that would be
     * needed first, and a test asserts that nothing on this platform alerts anybody.
     *
     * THE FIRST WRITING SURFACE IN THIS GROUP, and that changes what the gate is protecting. Its
     * three read-only neighbours disclose; these three routes let a caller WRITE the platform's
     * operational history, which is the one record that must not be forgeable. Same gate for the
     * same reason — `PlatformOperatorOnly` and not a permission name, because a merchant creates
     * their own roles through the product and `isAbleTo()` alone would refuse the operator — and
     * `SuperAdminIncidentsController` repeats the test in all five actions, because a later
     * declaration of the same verb and URI REPLACES the earlier one and silently drops its
     * middleware (`GAP-268` found a real duplicate in this file).
     *
     * `{incident}` IS NOT A ROUTE-MODEL BINDING, deliberately. The handler calls `find()` and
     * answers its own redirect for a missing row, so a bad id is an error message on the index and
     * not a 404 page — and nothing about it is implicitly resolved before the operator check runs.
     * There is no tenant dimension to get wrong here: the table has no `store_id` at all.
     *
     * Inside the same `auth` group as its neighbours, so an anonymous caller is redirected to sign
     * in by `auth` — which runs first — rather than told 403; and 403 and never 401 for a signed-in
     * non-operator, because repo B maps any 401 to a forced logout.
     */
    Route::get('platform/incidents', [\App\Http\Controllers\SuperAdminIncidentsController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.incidents.index');

    Route::post('platform/incidents', [\App\Http\Controllers\SuperAdminIncidentsController::class, 'store'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.incidents.store');

    Route::get('platform/incidents/{incident}', [\App\Http\Controllers\SuperAdminIncidentsController::class, 'show'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.incidents.show');

    Route::post('platform/incidents/{incident}/transition', [\App\Http\Controllers\SuperAdminIncidentsController::class, 'transition'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.incidents.transition');

    Route::post('platform/incidents/{incident}/note', [\App\Http\Controllers\SuperAdminIncidentsController::class, 'note'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.incidents.note');

    /*
     * `P01-LEDGER-SEC-32` (d) — THE OPERATOR'S HOST-CLAIM RELEASE PATH, owner decision `D4`.
     *
     * After `P1-SEC-32` (a)/(b) a host is held by one store and every other store is refused
     * permanently, with no expiry and no reclaim — so a host saved by the wrong store LOCKED the
     * rightful owner out forever. `D4`: *"forced release/transfer is operator-only after verifying
     * ownership, with previous holder, new holder, operator, reason and time in the audit log; DNS
     * change alone never transfers a claim"*.
     *
     * `PlatformOperatorOnly` here AND the identity test inside both actions AND the same test
     * inside `HostClaimRelease::release()` — three, not belt-and-braces: `CLAUDE.md` records that
     * a later declaration of the same method+URI silently replaces this one and drops its
     * middleware (`GAP-268` found a real duplicate in this file), and on this route that would be
     * a stranger taking a merchant's domain away.
     */
    Route::get('platform/host-claims', [\App\Http\Controllers\SuperAdminHostClaimsController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.host-claims.index');

    Route::post('platform/host-claims/release', [\App\Http\Controllers\SuperAdminHostClaimsController::class, 'release'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.host-claims.release');

    /*
     * `P01-F7` — THE OPERATOR'S SECURITY LOG, the reader half.
     *
     * The inventory (`docs/security/P01-OBSERVABILITY-INVENTORY.md`) enumerates the security-
     * relevant log lines, `config/logging.php` floors the level so they cannot be configured into
     * silence, and `ObservabilityReachesTheChannelTest` proves a record arrives. This is the only
     * part of that chain that was still missing: somewhere an operator can READ them without
     * opening a file over SSH. It is deliberately NOT an alert — notifying anybody needs an
     * address, a channel or a provider account, which is owner decision `J42`.
     *
     * GET ONLY, and there is no writer: nothing on this screen changes anything, which is why one
     * declaration is the whole surface.
     *
     * `PlatformOperatorOnly` here AND the same identity test inside the action — not belt-and-
     * braces: a later declaration of this method+URI would silently replace this line and drop its
     * middleware (`GAP-268` found a real duplicate in this file), and what is behind this door is
     * every tenant's log lines in one file.
     */
    Route::get('platform/security-log', [\App\Http\Controllers\SuperAdminSecurityLogController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.security-log.index');

    /*
     * `P01-LEDGER-SEC-32` (c) — THE MERCHANT'S DNS-CONTROL CHALLENGE, owner decision `D-07`.
     *
     * A FIRST-PARTY SCREEN because the Domain tab that saves `domains`/`enable_domain` is in the
     * vendored `Marketing` module, which must not be edited. The CONTROL is host-side — it runs
     * from the `Setting` model's `saving` event, so the vendored writer passes through it — but a
     * hook cannot tell a merchant which TXT record to publish, and refusing the save without
     * telling them would be a lockout.
     *
     * NOT operator-gated: this is the merchant's own store. `DomainVerificationController` gates on
     * `Manage Store Setting` with the operator tested FIRST, because Laratrust has no super-admin
     * bypass here and `isAbleTo()` alone refuses the platform operator.
     */
    Route::get('domain-verification', [\App\Http\Controllers\DomainVerificationController::class, 'index'])
        ->middleware('auth')
        ->name('domain.verification.index');

    Route::post('domain-verification/verify', [\App\Http\Controllers\DomainVerificationController::class, 'verify'])
        ->middleware('auth')
        ->name('domain.verification.verify');

    /*
     * GAP-192 / SAAS-007 — THE PLATFORM'S OWN REVENUE (MRR/ARR), SEPARATE FROM MERCHANT SALES.
     *
     * A SEPARATE SCREEN FROM `platform/analytics` ON PURPOSE, because the separation IS the
     * recovered requirement: "فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات التجار". Two more tiles on
     * the analytics screen would put an MRR next to a cross-tenant GMV, which is how somebody
     * eventually adds them — they are different money, from different payers, in different
     * currencies, and `plans.price` has no currency column at all.
     *
     * Same gate as its two neighbours and for the same reason: `PlatformOperatorOnly`, not a
     * permission name, because a merchant creates their own roles. This screen reports what every
     * merchant on the platform pays, so it is commercial information about third parties.
     */
    Route::get('platform/revenue', [\App\Http\Controllers\SuperAdminRevenueController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.revenue');

    /*
     * `IAM-001` — FINE-GRAINED AREAS FOR SUPER ADMIN STAFF.
     *
     * «صلاحيات دقيقة لموظفي Super Admin.» Operator access was BINARY until this landed: every
     * operator-gated route's only test is `UserPolicy::isOperator()`, so an account that can read
     * platform revenue could also decommission a Lynomia link. These three routes are where an
     * UNRESTRICTED operator scopes a staff account to named areas of the `platform/*` surface.
     *
     * SAME GATE AS EVERY NEIGHBOUR AND FOR THE SAME REASON — `PlatformOperatorOnly`, never a
     * permission name, because a merchant creates their own roles and a permission is therefore
     * substantially self-assignable while `users.type` is not. And `operator-access` is the ONE
     * area `OperatorAreas` refuses to make grantable, so the middleware already turns away every
     * RESTRICTED operator here: a scoped account cannot widen itself. Each handler asks the same
     * question again from the principal, because a later declaration for the same method+URI
     * replaces this one and silently drops the middleware.
     *
     * The subject is a ROUTE PARAMETER. There is no `user_id` form field on the screen, so there
     * is nothing for a caller to put a different id into after the page was rendered.
     */
    Route::get('platform/operator-access', [\App\Http\Controllers\OperatorAccessController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.operator-access.index');

    Route::post('platform/operator-access/{user}/restrict', [\App\Http\Controllers\OperatorAccessController::class, 'restrict'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.operator-access.restrict');

    Route::post('platform/operator-access/{user}/lift', [\App\Http\Controllers\OperatorAccessController::class, 'lift'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.operator-access.lift');

    /*
     * GAP-232 / ADM-002 — STORE 360°: EVERY STORE'S STATE, AND ONE STORE'S, FOR THE OPERATOR.
     *
     * The recovered decision is `مساحة Store 360° لمراجعة حالة كل متجر وإدارته من أنظمته الأصلية`
     * — a Store 360° space to review the state of EACH store and manage it FROM ITS OWN SYSTEMS.
     *
     * WHY A NEW PAIR OF ROUTES AND NOT `stores.show`, WHICH IS THE OBVIOUS HOME. `Route::resource`
     * already declares `GET stores/{store}` as `stores.show`, and `StoreController::show()` is an
     * EMPTY STUB — measured on a response, not read off the source: as the operator AND as a
     * merchant that uri answers **HTTP 200 with a zero-length body**, because the method body is
     * literally `//` and the route carries `web,auth,xss,setlocate,verified` and NO operator gate
     * and NO permission. Filling that stub would have put a cross-tenant read behind a route any
     * verified user reaches, so the 360° lives beside the other `platform/*` operator screens
     * where the gate is, and `stores.show` is left exactly as it was — pinned by
     * `StoreThreeSixtyOperatorGateTest::test_premise_stores_show_is_still_an_ungated_empty_stub`,
     * so the day somebody fills it, its gate is decided deliberately.
     *
     * THIS PARENTHESIS USED TO SAY `Route::resource('stores', ...)` IS DECLARED TWICE IN THIS FILE
     * AND IT NO LONGER IS — corrected 2026-12-04, measured by `grep -c "Route::resource('stores'"`,
     * which answers ONE. The duplicate was removed under `ADM-002`; the surviving declaration sits
     * in the Store Setting group above, with the full account of what the duplicate cost in the
     * comment beside it. The reason this correction is worth making rather than deleting is that
     * the stale version read as a STANDING HAZARD, so the next reader either re-removes a duplicate
     * that is not there or distrusts the rest of a docblock that is otherwise measured.
     * The argument the parenthesis supported still holds on its own: a control attached to one
     * member of a `Route::resource` is fragile precisely because a later declaration for the same
     * method+uri would replace it and silently drop the middleware.
     *
     * SAME GATE AS ITS FOUR NEIGHBOURS AND FOR THE SAME REASON: `PlatformOperatorOnly`, NOT a
     * permission name. `isAbleTo()` refuses the platform operator outright here — there is no
     * super-admin bypass — and a merchant creates their own roles through the product, so a
     * permission is substantially self-assignable while these two screens read every tenant.
     * Inside the same `auth` group, so an anonymous caller is redirected to sign in by `auth`,
     * which runs first; 403 and never 401 for a signed-in non-operator, because repo B's
     * `lib/network/network.dart` maps any 401 to a forced logout that clears stored preferences.
     *
     * THE HANDLERS CHECK THE SAME THING AGAIN, and that is not redundancy for its own sake:
     * CLAUDE.md records that a handler-level check behind an `abort()`ing middleware is INVISIBLE
     * to an HTTP test. Measured here by mutation rather than quoted: with the handler check
     * deleted, the route-driven refusal cases stayed GREEN and only the direct-call case went red.
     *
     * `{store}` IS AN ORDINARY ROUTE-MODEL BINDING AND IS NOT CALLER-SUPPLIED TENANCY. A tenant
     * predicate built from request input is not a tenant check — four defects in this codebase say
     * so — but that rule is about deriving the CALLER's tenant from what the caller sent. The
     * operator has no tenant: the gate above decides whether they may read any store, and the
     * parameter then chooses which one, the way `plan.upgrade` and `stores.link` already do.
     */
    Route::get('platform/stores', [\App\Http\Controllers\StoreThreeSixtyController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.stores.index');

    Route::get('platform/stores/{store}', [\App\Http\Controllers\StoreThreeSixtyController::class, 'show'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.stores.show');

    /*
     | `SUPPORT-004` / `SUPPORT-005` / `P06-03` — THE OPERATOR'S SUPPORT-ACCESS QUEUE.
     |
     | The half both requirement rows name and both put on Phase 06 rather than on the owner:
     | `SUPPORT-004` (b)'s *"the operator-facing request and approval UI"* and `SUPPORT-005`'s
     | *"`SupportAccessGrants::decide()` is callable and nothing calls it from a screen, so the
     | N-approver rule is enforced in code and exercised only by tests."* The merchant's own
     | consent screen (`support-access`, in the `auth` group further down) has had a deliberate
     | hole in it for want of this one, and says so in its own docblock.
     |
     | `PlatformOperatorOnly` AND NOT A PERMISSION NAME, for the same reason as every neighbour
     | above: a merchant creates their own roles through the product, so "holds permission X" is
     | substantially self-assignable and is the wrong KIND of gate for a screen that reads every
     | tenant's grants at once. There is also no support permission to name — the vocabulary holds
     | exactly two, `Manage Support Ticket` and `Delete Support Ticket`, and both are a merchant's
     | own helpdesk inside their own tenant (`SUPPORT-005`'s elevation measurement, §7 of
     | `PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md`).
     |
     | THE GATE IS REPEATED IN EVERY HANDLER and that is not redundant: this middleware `abort()`s,
     | so `GAP-307` applies — the route answers 403 whether or not the handler checks anything, and
     | `PlanController::planDisable` admitted a `Customer` typed `super admin` behind exactly such a
     | green gate. `SupportAccessOperatorQueueTest` calls the handlers directly.
     |
     | FOUR WRITERS AND ONE READER. These are the SECOND set of writing routes behind this gate
     | after the incident log, and the first that can authorise a reach into a merchant's data —
     | though only part of one: a grant written here allows nothing until the merchant consents or
     | two other operators approve. `PlatformOperatorOnly`'s own partition table and
     | `PlatformOperatorOnlyPrincipalTest::GROUP_SIZES` are moved from 29 to 34 in the same change,
     | because a count that lives only in prose is what went stale there five times.
     |
     | NO ROUTE-MODEL BINDING ON `{grant}`, deliberately and for the merchant screen's reason:
     | `SupportAccessGrant` carries no `StoreScope` (its usual reader is the operator), so a binding
     | would resolve every tenant's grants and make the lookup a separate statement from the
     | authorization. The handler reads the segment as an id, or `0`, which is never a key.
     */
    Route::get('platform/support-access', [\App\Http\Controllers\SupportAccessOperatorController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.support_access.index');

    Route::post('platform/support-access', [\App\Http\Controllers\SupportAccessOperatorController::class, 'store'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.support_access.store');

    Route::post('platform/support-access/{grant}/approve', [\App\Http\Controllers\SupportAccessOperatorController::class, 'approve'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.support_access.approve');

    Route::post('platform/support-access/{grant}/decline', [\App\Http\Controllers\SupportAccessOperatorController::class, 'decline'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.support_access.decline');

    Route::post('platform/support-access/{grant}/revoke', [\App\Http\Controllers\SupportAccessOperatorController::class, 'revoke'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.support_access.revoke');

    /*
     |--------------------------------------------------------------------------
     | `SUPPORT-004` (fourth clause) — THE SCOPED SUPPORT CONSOLE
     |--------------------------------------------------------------------------
     |
     | THE CLAUSE THE FIVE ROUTES ABOVE DID NOT CLOSE. `SUPPORT-004` is *"temporary, scoped support
     | access with merchant consent and an audit log"*, and
     | `PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md` item 4 of "what is NOT built" named the residual
     | exactly: *"Read surfaces that honour a narrow scope. The narrow scopes are expressible,
     | consentable and refused at the impersonation door, but no surface yet SERVES a scoped grant."*
     | So a merchant could consent to support seeing their ORDERS and support could do nothing with
     | it, which pushed every real interaction to `full` — the one scope that admits impersonation.
     |
     | TWO READERS, AND NO WRITER AT ALL. Everything on this surface is a GET over `DB::table()`
     | reads; the only write anywhere near it is `SupportAccessGrants::recordUse()`, which is the
     | merchant's own audit trail rather than a change to their data. A support grant is consent to
     | LOOK, so there is deliberately no edit path to link to.
     |
     | NO ROUTE-MODEL BINDING ON `{grant}`, for the five neighbours' reason: `SupportAccessGrant`
     | carries no `StoreScope`, so a binding would resolve every tenant's grants and make the lookup
     | a separate statement from the authorization. The handler reads the segment as an id, or `0`.
     |
     | `{slice}` IS A ROUTE SEGMENT AND NOT A QUERY PARAMETER because it is part of the identity of
     | the page — one audit row per slice opened, so the merchant's trail says WHICH part was read
     | rather than only that something was. It is matched against `SupportAccessConsole::DOORS`,
     | never used to build a query.
     */
    Route::get('platform/support-console', [\App\Http\Controllers\SupportAccessConsoleController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.support_access_console.index');

    Route::get('platform/support-console/{grant}/{slice}', [\App\Http\Controllers\SupportAccessConsoleController::class, 'show'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.support_access_console.show');

    /*
     |--------------------------------------------------------------------------
     | `IAM-001` — OPERATOR STAFF AND THEIR DELEGATED CAPABILITIES
     |--------------------------------------------------------------------------
     |
     | Recovered decision text (plan section **06-G**, the IAM table, row 1):
     | *«صلاحيات دقيقة لموظفي Super Admin.»* — fine-grained permissions for Super Admin **staff**.
     |
     | `PHASE-06-IAM-FAMILY.md` §2 classified this requirement **MISSING FUNCTIONALITY (large)** and
     | §3 said what it would need: *"a capability namespace a tenant cannot reach at all — not a
     | `permissions` row. Concretely: a first-party list of operator capabilities, a grant table
     | keyed on `users.id`, and `PlatformOperatorOnly` re-expressed as 'operator AND holds this
     | capability', with the owner (a full operator) holding every capability implicitly so the
     | control cannot lock the platform out."* That is `App\Support\Iam\OperatorCapabilities`,
     | `operator_capability_grants`, and `App\Http\Middleware\OperatorCapabilityGate` — which is a
     | SEPARATE middleware on the `web` and `api` groups rather than a clause inside
     | `PlatformOperatorOnly`, because reversing that middleware's operator-first ordering is a
     | lockout rather than a tightening (`FinancePermission`, six unseeded finance names) and
     | because the surface is bigger than the one it gates: `PlanController@destroy` is a dangerous
     | operator door in this very group with its gate in the handler, which `IAM-003` §4.1a
     | measured as the shape *"a surface census cannot see"*.
     |
     | `PlatformOperatorOnly` AND NOT A PERMISSION NAME, for the same reason as every neighbour
     | above, and here the reason is the requirement itself: a merchant creates their own roles
     | through the product, so a `permissions` name is substantially self-assignable, and
     | `permissions_as_gates => false` means `isAbleTo()` refuses the platform operator anyway.
     | §3 of the family document calls that *"wrong in both directions at once"*.
     |
     | THE GATE IS REPEATED IN EVERY HANDLER and that is not redundant: this middleware `abort()`s,
     | so `GAP-307` applies — the route answers 403 whether or not the handler checks anything, and
     | `PlanController::planDisable` admitted a `Customer` typed `super admin` behind exactly such a
     | green gate. `OperatorCapabilityDelegationTest` calls all five handlers directly.
     |
     | **A THIRD REFUSAL SITS IN THE HANDLER AND IS NOT A COPY OF THE OTHER TWO:**
     | `refuseAnyoneButAFullOperator()` refuses a SCOPED operator as well as a non-operator, because
     | one request here is permanent self-escalation. `OperatorCapabilities::PLATFORM_STAFF` is
     | absent from `GRANTABLE` and `OperatorDelegations::delegate()` refuses an actor who holds a
     | delegation, so three independent clauses say the same thing about the one screen whose
     | compromise would make the family decorative.
     |
     | FOUR WRITERS AND ONE READER. They take `platform/` to 40 and the gate's blast radius to 68;
     | `PlatformOperatorOnly`'s own partition table and
     | `PlatformOperatorOnlyPrincipalTest::GROUP_SIZES` move in the same change, because a count
     | that lives only in prose is what went stale there six times.
     |
     | NO ROUTE-MODEL BINDING ON `{user}`, for the support-access desk's reason: the handler reads
     | the segment as an id and applies the `type` predicate as part of the LOOKUP, so it cannot
     | hand back a merchant for a caller to then delegate to, and a segment that is not a run of
     | digits is `0`, which is never a key.
     */
    Route::get('platform/staff', [\App\Http\Controllers\OperatorStaffController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.staff.index');

    Route::post('platform/staff', [\App\Http\Controllers\OperatorStaffController::class, 'store'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.staff.store');

    Route::post('platform/staff/{user}/capabilities', [\App\Http\Controllers\OperatorStaffController::class, 'capabilities'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.staff.capabilities');

    Route::post('platform/staff/{user}/revoke', [\App\Http\Controllers\OperatorStaffController::class, 'revoke'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.staff.revoke');

    Route::post('platform/staff/{user}/restore', [\App\Http\Controllers\OperatorStaffController::class, 'restore'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.staff.restore');

    /*
     * GAP-107 / P03-D-04 — THE DOCUMENTATION CENTRE'S EDITORIAL SURFACE, for the platform
     * operator only.
     *
     * The public centre is `platform/docs/...`, registered in the unauthenticated group near the
     * top of this file and serving PUBLISHED articles only. These two routes are the other side of
     * that: what state every article is in, and the draft itself rendered for the reviewer who has
     * to approve it. Both read `DocumentationLibrary::editorial*`, which sees drafts.
     *
     * DECLARED HERE, BESIDE `platform/analytics`, `platform/resources` AND `platform/revenue`,
     * because it is the same kind of surface and takes the same gate for the same reason:
     * `PlatformOperatorOnly` and NOT a permission name. A merchant creates their own roles through
     * the product, so a permission is substantially self-assignable, while the subject here is the
     * platform's own unpublished content. `isAbleTo()` alone would also refuse the platform
     * operator outright -- there is no super-admin bypass in this codebase -- so a permission gate
     * would be wrong in both directions at once.
     *
     * Inside the same `auth` group as its neighbours, so an anonymous caller is redirected to sign
     * in by `auth` -- which runs first -- rather than told 403 by the operator check; and 403 and
     * never 401 for a signed-in non-operator, because repo B maps any 401 to a forced logout.
     *
     * THE HANDLERS CHECK AGAIN. `DocumentationEditorialController::refuseAnyoneButTheOperator()`
     * repeats the test, because relying on route grouping alone has failed in this repository
     * before and a later edit that moves one of these routes out of the group would otherwise open
     * unpublished content silently.
     *
     * `platform/documentation` AND NOT `platform/docs/...`: the public patterns `docs/{category}`
     * and `docs/{category}/{article}` are declared EARLIER in this file and Laravel matches in
     * declaration order, so a preview route under `platform/docs/` would be swallowed by the
     * public category pattern and answer a reader's 404 instead.
     */
    /*
     * OWNER RULING I10 + I19, 2026-12-02 -- THE GATE ON THESE TWO ROUTES CHANGED, AND NOTHING ELSE
     * ABOUT THEM DID.
     *
     *   "Implement the documentation editorial workflow, role-based reviewer permissions,
     *    delegation and version history. The owner will assign actual people later."
     *
     * `DocumentationEditorialAccessOnly` REPLACES `PlatformOperatorOnly` here. PlatformOperatorOnly
     * abort(403)s every non-operator before any handler runs, so with it on these routes a
     * delegated reviewer is refused before the handler's own gate is reached -- the delegation half
     * of the ruling would be dead code that every HTTP test agrees with.
     *
     * NOTHING IS WIDENED. The new middleware's operator limb is PlatformOperatorOnly's own, through
     * the same UserPolicy::isOperator() call behind the same `instanceof User` clause in the same
     * order. The only principal it admits and that one did not holds `Review Documentation` AND an
     * unrevoked row in `documentation_reviewers` -- a row only the operator can write, through a
     * screen only the operator can reach. App\Support\Docs\DocumentationEditorialAccess has the
     * argument for why that conjunction is the control rather than belt-and-braces.
     *
     * AND IT MOVES A RATCHETED FIGURE: PlatformOperatorOnly's docblock partitions every route on
     * that gate and PlatformOperatorOnlyPrincipalTest asserts it in BOTH directions. These two
     * leaving take the `platform/` group 34 -> 32 and the total 62 -> 60; both files are updated in
     * the same change, which is what that test exists to force.
     *
     * `platform/documentation` AND NOT `platform/docs/...`: the public patterns `docs/{category}`
     * and `docs/{category}/{article}` are declared EARLIER in this file and Laravel matches in
     * declaration order, so a preview route under `platform/docs/` would be swallowed by the public
     * category pattern and answer a reader's 404 instead.
     */
    Route::get('platform/documentation', [\App\Http\Controllers\DocumentationEditorialController::class, 'index'])
        ->middleware(\App\Http\Middleware\DocumentationEditorialAccessOnly::class)
        ->name('platform.documentation.index');

    Route::get('platform/documentation/{category}/{article}', [\App\Http\Controllers\DocumentationEditorialController::class, 'preview'])
        ->middleware(\App\Http\Middleware\DocumentationEditorialAccessOnly::class)
        ->name('platform.documentation.preview');

    /*
     * OWNER RULING I10 + I19 -- THE TWO WRITES THE WORKFLOW NOW HAS, AND IT STILL HAS NO OTHERS.
     *
     * THE CORPUS IS STILL FILES IN THE REPOSITORY. PHASE-03-DOCS-EDITORIAL-WORKFLOW.md §3.3 stands:
     * "A web form that rewrote `resources/docs/*.md` would write to a container filesystem that is
     * replaced on the next deploy, and the edit would be lost with no trace." Neither route below
     * writes an article. One records a REVIEW DECISION against a revision of the text, the other
     * delegates or revokes the right to read unreleased content -- both are rows about the process,
     * never the prose, and a contract test still fails if a form, a button or a filesystem write
     * against `resources/docs/` appears.
     *
     * TWO ROUTES AND NO `{id}` SEGMENT, PlatformMaintenanceController's shape and its reasoning:
     * the id arrives in the BODY, where SubstituteBindings -- `web`-group middleware, which runs
     * BEFORE route middleware -- cannot answer 404 ahead of the gate, which is how a refusal test
     * comes to be satisfied by a route that never reached the guard.
     *
     * THE TWO GATES DIFFER, AND THAT IS THE POINT OF HAVING TWO ROUTES. A review DECISION is
     * `DocumentationEditorialAccessOnly` plus `Approve Documentation` inside the handler, so a
     * delegate can be given reading without the authority to sign anything off. DELEGATING is
     * `PlatformOperatorOnly`: only the platform operator may decide who reads unreleased content,
     * and a delegate must not be able to delegate onward.
     *
     * THE REVIEW WRITE DROPS `xss`, AND THIS IS `platform/site-content`'s CASE. The route carries a
     * reviewer's NOTE -- prose about why something is not ready -- and XSS deletes
     * ['&lt;', '&gt;', 'javascript', 'alert'] from every string it handles, so "the javascript
     * example in step 3 is wrong" would be stored with the word missing and nothing to say it had
     * happened. The note is printed through Blade {{ }} on the editorial screen and nowhere else,
     * and DocumentationDelegationTest drives a hostile note to that screen and asserts the
     * escaping. CSRF is in the `web` GROUP, not in `xss`.
     */
    Route::post('platform/documentation/review', [\App\Http\Controllers\DocumentationEditorialController::class, 'review'])
        ->middleware(\App\Http\Middleware\DocumentationEditorialAccessOnly::class)
        ->withoutMiddleware('xss')
        ->name('platform.documentation.review');

    Route::post('platform/documentation/delegate', [\App\Http\Controllers\DocumentationEditorialController::class, 'delegate'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->withoutMiddleware('xss')
        ->name('platform.documentation.delegate');

    /*
     * `IAM-003` — TWO-PERSON APPROVAL FOR DANGEROUS OPERATOR ACTIONS. The second operator's queue.
     *
     * Recovered decision text (`docs/development/master-plan/DECISION-ID-REGISTER.md:239`):
     * *"موافقات ثنائية للإجراءات الخطرة."* — two-person approval for dangerous actions.
     *
     * DECLARED HERE, BESIDE THE OTHER `platform/*` SCREENS, and taking the same gate for the same
     * reason: `PlatformOperatorOnly` and NOT a permission name. A merchant creates their own roles
     * through the product, so a permission is substantially self-assignable — and `isAbleTo()`
     * alone would refuse the platform operator outright, since there is no super-admin bypass in
     * this codebase, so a permission gate would be wrong in both directions at once.
     *
     * Inside the same `auth` group as its neighbours, so an anonymous caller is redirected to sign
     * in by `auth` — which runs first — rather than told 403 by the operator check; and 403 and
     * never 401 for a signed-in non-operator, because repo B maps any 401 to a forced logout.
     *
     * THE HANDLERS CHECK AGAIN. `OperatorApprovalController::refuseAnyoneButTheOperator()` repeats
     * the test on every method, because relying on route grouping alone has failed in this
     * repository before, and because `GAP-307` measured a handler-level check behind an
     * `abort()`ing middleware being invisible to its own green HTTP tests.
     *
     * NO ROUTE-MODEL BINDING ON `{approval}`. It is a plain segment the controller parses with
     * `FILTER_VALIDATE_INT` and looks up itself: `SubstituteBindings` is `web`-group middleware and
     * therefore runs BEFORE this route's `PlatformOperatorOnly`, so a bound model that did not
     * exist would answer 404 ahead of the gate and satisfy a refusal assertion the guard never
     * reached.
     *
     * THESE THREE ROUTES TAKE THE GATE'S MEASURED BLAST RADIUS FROM 37 TO 40, all three inside the
     * existing `platform/` bucket (9 → 12). `PlatformOperatorOnlyPrincipalTest::GROUP_SIZES` and
     * the partition table in `PlatformOperatorOnly`'s own docblock are updated in the same change —
     * that test fails in both directions precisely so this cannot be forgotten.
     */
    Route::get('platform/approvals', [\App\Http\Controllers\OperatorApprovalController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.approvals.index');

    Route::post('platform/approvals/{approval}/approve', [\App\Http\Controllers\OperatorApprovalController::class, 'approve'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.approvals.approve');

    Route::post('platform/approvals/{approval}/reject', [\App\Http\Controllers\OperatorApprovalController::class, 'reject'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.approvals.reject');

    /*
     * ADM-001 / OWNER DECISION `J35` (DECIDED 2026-12-06) — THE OPERATOR'S DECISION QUEUE.
     *
     * ONE GET AND NO WRITER, which is the ruling rather than an unfinished first slice: every item
     * routes to the screen that already owns its decision, each of which carries its own gate,
     * validation, recorded actor / timestamp / reason and bilingual refusal. A decide door here
     * would be a second way to perform the underlying action.
     * `OperatorDecisionQueueTest::test_the_queue_declares_no_state_changing_route_of_its_own()`
     * asserts the absence against the booted route table, so a POST cannot be added quietly.
     *
     * It takes this gate for the reason its eleven `platform/*` neighbours do, and it moves
     * `PlatformOperatorOnlyPrincipalTest::GROUP_SIZES['platform/']` by exactly 1 — that test fails
     * in both directions so the arithmetic cannot be skipped. Its uri is `platform/<one segment>`
     * with no parameter, which is the shape `OperatorPlatformNavigationTest` computes its
     * navigation census from, so `SuperAdminMenuListener` carries an entry for it in this same
     * change; four earlier operator screens shipped unreachable for want of exactly that.
     */
    Route::get('platform/decisions', [\App\Http\Controllers\OperatorDecisionQueueController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.decisions.index');

    /*
     * GAP-104 / P03-C-05 — THE OFFICIAL WEBSITE'S CONTENT EDITOR, for the platform operator only.
     *
     * The public site is `platform/...`, registered in the unauthenticated group near the top of
     * this file. These three routes are the other side of it: what an operator may change about the
     * platform's own public words without a code change, review, merge and deploy — which is the
     * capability GAP-104 records as absent, and the reason the five legal documents and the contact
     * details could previously only be published by a developer.
     *
     * DECLARED HERE, BESIDE `platform/analytics`, `platform/resources`, `platform/revenue` AND
     * `platform/documentation`, because it is the same kind of surface and takes the same gate for
     * the same reason: `PlatformOperatorOnly` and NOT a permission name. A merchant creates their
     * OWN roles through the product, so a permission is substantially self-assignable, while the
     * subject here is what the company says about itself at its own address. `isAbleTo()` alone
     * would also refuse the platform operator outright — there is no super-admin bypass in this
     * codebase — so a permission gate would be wrong in both directions at once.
     *
     * Inside the same `auth` group as its neighbours, so an anonymous caller is redirected to sign
     * in by `auth` — which runs first — rather than told 403 by the operator check; and 403 and
     * never 401 for a signed-in non-operator, because repo B maps any 401 to a forced logout.
     *
     * THE HANDLERS CHECK AGAIN. `PlatformContentController` repeats the test in all three actions,
     * because relying on route grouping alone has failed in this repository before and a later edit
     * that moved one of these routes out of the group would otherwise open the company's own public
     * copy — including, once the owner supplies it, the text that binds the business.
     *
     * `platform/site-content` AND NOT `platform/content`: nothing collides either way today, but
     * the public group earlier in this file owns `platform/{literal}` for seven page names and
     * `platform/docs/{category}`, and a one-word second segment is the shape most likely to be
     * added to it later. `PlatformContentEditorGateTest` resolves all three names through the real
     * router and asserts the resolved middleware stack, which is the only check that can tell a
     * shadowed route from a working one.
     */
    Route::get('platform/site-content', [\App\Http\Controllers\PlatformContentController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.site_content.index');

    Route::get('platform/site-content/{page}', [\App\Http\Controllers\PlatformContentController::class, 'edit'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.site_content.edit');

    /*
     * THE WRITE ROUTE DROPS `xss`, AND ONLY `xss`, AND ONLY ON THIS ROUTE. Found by the
     * authorization review of this change and MEASURED before acting.
     *
     * `App\Http\Middleware\XSS` deletes four substrings from EVERY string in EVERY request it
     * handles -- `['&lt;', '&gt;', 'javascript', 'alert']` (XSS.php:35, applied at :116) -- with an
     * exemption list that covers credential-shaped keys only. This is the one route in the
     * application whose entire purpose is to carry PROSE the operator typed, so an acceptable-use
     * document reading "you may not inject javascript into your storefront" saved, reported
     * success, and published "you may not inject  into your storefront" on the company's own
     * website. `str_replace` is case-sensitive, so "JavaScript" survived and "javascript" did not.
     * For the five legal documents that is binding text being altered without anybody seeing it.
     *
     * WHAT IS GIVEN UP, named rather than waved away: nothing this path relies on. `XSS` is an
     * INPUT sanitiser, not an output encoder, and the controls that actually stop markup reaching
     * a reader are downstream and tested -- Blade escaping for a `line` or `block` field, and
     * `DocumentationRenderer::html()` (`html_input => 'strip'`, `allow_unsafe_links => false`) for
     * a `markdown` one. The mutation that replaces that renderer with a raw echo reddens
     * `test_html_in_a_published_legal_document_is_stripped`, which is what proves the renderer and
     * not this middleware was doing the work.
     *
     * The other thing `XSS` does -- redirecting a super admin to the installer when a migration is
     * pending (XSS.php:56-78) -- still happens on the two GET routes above, so an operator reaching
     * this screen is still bounced. It is a setup check, not an authorization control.
     *
     * CSRF IS UNAFFECTED: `ValidateCsrfToken` is in the `web` GROUP, not in `xss`, and XSS.php's
     * own docblock records that it has already run by the time this middleware does.
     */
    Route::post('platform/site-content/{page}', [\App\Http\Controllers\PlatformContentController::class, 'update'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->withoutMiddleware('xss')
        ->name('platform.site_content.update');

    /*
     * PHASE 06 `CTRL-001` / `CTRL-002` / `CTRL-003` — THE FEATURE CONTROL PLANE'S OPERATOR SCREEN.
     *
     * Declared here, beside `platform/analytics`, `platform/resources`, `platform/revenue`,
     * `platform/documentation` and `platform/site-content`, because it is the same kind of surface
     * and takes the same gate for the same reason: `PlatformOperatorOnly` and NOT a permission name.
     * A merchant creates their OWN roles through the product, so a permission is substantially
     * self-assignable, while the subject here is WHICH TENANTS a feature reaches. CLAUDE.md records
     * that `isAbleTo()` alone would also refuse the platform operator outright — there is no
     * super-admin bypass in this codebase — so a permission gate would be wrong in both directions
     * at once.
     *
     * Inside the same `auth` group as its neighbours, so an anonymous caller is redirected to sign
     * in by `auth` — which runs first — rather than told 403 by the operator check; and 403 and
     * never 401 for a signed-in non-operator, because repo B maps any 401 to a forced logout.
     *
     * THE HANDLER CHECKS AGAIN, in all four actions, because relying on route grouping alone has
     * failed in this repository before: `RouteCollection::addToCollections()` keys on
     * method+domain+uri, so a later declaration of the same verb and URI REPLACES the earlier one
     * and silently drops its middleware (`GAP-268` found a real instance).
     *
     * THE THREE WRITES ARE POSTs AND CARRY NO ROUTE PARAMETER. A GET would let a crawled link, a
     * prefetch or a stale bookmark switch a platform feature off; and a `{key}` segment would be
     * bound before the gate ran — `SubstituteBindings` is `web`-group middleware, so a missing
     * model answers 404 ahead of the operator check, which is how a refusal test comes to be
     * satisfied by a route that never reached the guard. The key arrives in the body and is
     * validated there.
     *
     * THE THREE WRITES DROP `xss`, AND ONLY `xss`, FOR THE SAME REASON `platform/site-content`'s
     * WRITE DOES — AND THIS COMMENT SAID THE OPPOSITE UNTIL IT WAS MEASURED.
     *
     * `App\Http\Middleware\XSS` deletes four substrings from EVERY string in EVERY request it
     * handles — `['&lt;', '&gt;', 'javascript', 'alert']`, `XSS::STRIPPED_SUBSTRINGS`, applied by a
     * case-sensitive `str_replace` with an exemption list covering credential-shaped keys only.
     * The first draft of this block claimed these routes "carry identifiers and a number, none of
     * which can contain those substrings in a form the middleware would touch". That is false, and
     * obviously so once executed:
     *
     *     str_replace(XSS::STRIPPED_SUBSTRINGS, '', 'stock-alerts')   ===   'stock-s'
     *
     * `alert` is not an exotic word in a feature key — `stock-alerts`, `price-alert`,
     * `alert-banner` are the names somebody really types. So an operator would declare a flag, the
     * screen would report success, a DIFFERENT key would be stored, and the code asking for the
     * key they typed would get `NotControlled` for ever. Silently. The same applies to a pilot
     * group named `stock-alerts` and to a target naming one.
     *
     * WHAT IS GIVEN UP, named rather than waved away: nothing these routes rely on. `XSS` is an
     * INPUT sanitiser, not an output encoder. Of the fields these three accept, `key`, `value` and
     * `group` are validated against `^[A-Za-z0-9._-]+$` — which cannot express markup at all —
     * `axis`, `effect` and `action` against `in:` lists, and `store_id` and `percentage` as
     * integers. The only free prose is `label` (≤120) and `description` (≤2000), and both are
     * printed in exactly one place, `resources/views/platform/feature_control.blade.php`, through
     * Blade `{{ }}`. That escaping is what stops markup reaching a reader, and
     * `PlatformFeatureControlScreenTest::test_markup_in_a_label_is_escaped_rather_than_rendered`
     * proves it rather than asserting it — the mutation that replaces that print with `{!! !!}`
     * reddens it.
     *
     * CSRF IS UNAFFECTED: `ValidateCsrfToken` is in the `web` GROUP, not in `xss`, and XSS.php's
     * own docblock records that the token has already been compared by the time it runs.
     *
     * The other thing `XSS` does — redirecting a `super admin` to the installer when a migration is
     * pending — still happens on the GET route above, so an operator reaching this screen is still
     * bounced. It is a setup check, not an authorization control.
     *
     * `platform/feature-control` AND NOT `platform/features`: the public group earlier in this file
     * already owns `platform/features` (`platform.features`, the official website's features page),
     * and Laravel matches in declaration order — so that name would be shadowed by a public page
     * and an operator would be shown marketing copy. `PlatformFeatureControlScreenTest` resolves
     * all four names through the real router and asserts the controller, which is the only check
     * that can tell a shadowed route from a working one.
     */
    Route::get('platform/feature-control', [\App\Http\Controllers\PlatformFeatureControlController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.feature_control.index');

    Route::post('platform/feature-control/state', [\App\Http\Controllers\PlatformFeatureControlController::class, 'state'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->withoutMiddleware('xss')
        ->name('platform.feature_control.state');

    Route::post('platform/feature-control/target', [\App\Http\Controllers\PlatformFeatureControlController::class, 'target'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->withoutMiddleware('xss')
        ->name('platform.feature_control.target');

    Route::post('platform/feature-control/pilot', [\App\Http\Controllers\PlatformFeatureControlController::class, 'pilot'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->withoutMiddleware('xss')
        ->name('platform.feature_control.pilot');

    /*
     * PHASE 06 `CTRL-003` — THE MAINTENANCE ANNOUNCEMENTS THE PLATFORM SHOWS ITS MERCHANTS.
     *
     * The second limb of *"سياسات عامة وإعلانات صيانة وسجل تغييرات"*. Same gate and same reasoning
     * as its five `platform/*` neighbours: `PlatformOperatorOnly` and NOT a permission name,
     * because a merchant creates their own roles through the product while the subject here is what
     * the platform says to every tenant at once. The handler repeats the test in both actions.
     *
     * TWO ROUTES AND NO `{id}` SEGMENT. A resource controller would put five more declarations on
     * this gate for no gain, and there is deliberately no `destroy` at all — withdrawing
     * unpublishes, because what the platform published and when is the record somebody asks for
     * after an incident. The id arrives in the body, where `SubstituteBindings` cannot answer 404
     * ahead of the operator check (it is `web`-group middleware and runs BEFORE route middleware,
     * which is how a refusal test comes to be satisfied by a route that never reached the guard).
     *
     * THE WRITE DROPS `xss`, AND THIS IS `platform/site-content`'s CASE EXACTLY — the strongest
     * instance of it in this change. The route's entire purpose is to carry PROSE the operator
     * typed about tonight's maintenance, and `XSS` deletes `['&lt;', '&gt;', 'javascript',
     * 'alert']` from every string it handles: "we are fixing the javascript error on the checkout
     * page" would publish, to every merchant on the platform, as "we are fixing the  error on the
     * checkout page", with nothing anywhere to say it had happened. `str_replace` is
     * case-sensitive, so "JavaScript" would survive and "javascript" would not.
     *
     * WHAT IS GIVEN UP: nothing this path relies on. `XSS` is an INPUT sanitiser, not an output
     * encoder. The titles and bodies are printed in exactly two places — `platform/maintenance`
     * and `components/ss/maintenance-notice` — both through Blade `{{ }}`, and
     * `MaintenanceAnnouncementTest` drives a hostile title through the real route to the real
     * merchant banner and asserts the escaping, so the control is proved rather than asserted. The
     * dates are `date`-validated and the severity is an `in:` list. CSRF is in the `web` GROUP, not
     * in `xss`.
     */
    Route::get('platform/maintenance', [\App\Http\Controllers\PlatformMaintenanceController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.maintenance.index');

    Route::post('platform/maintenance', [\App\Http\Controllers\PlatformMaintenanceController::class, 'apply'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->withoutMiddleware('xss')
        ->name('platform.maintenance.apply');

    /*
     * PHASE 06 CTRL-003 / OWNER RULING J46 -- THE MERCHANT-READABLE RELEASE NOTES, OPERATOR SIDE.
     *
     * CTRL-003's third limb is «سجل تغييرات», a change log, and it has two defensible readings.
     * `platform_control_changes` is the operator's audit record -- the first reading, and the one
     * that was built. J46 ruled for BOTH: "Preserve an operator audit-oriented change record and
     * provide a separate merchant-readable release-notes surface where required by the original
     * plan." These two routes are the second reading's write side; `merchant-release-notes` below
     * is its read side.
     *
     * NOT A SECOND CHANGE LOG. Every write here records an entry in `platform_control_changes`
     * through PlatformChangeLog::SUBJECT_RELEASE_NOTE, so the operator's audit record covers the
     * release notes, and the release notes never read the audit record. One arrow, so neither
     * surface can quietly become the other -- App\Support\Control\ReleaseNotes has the full
     * reasoning, including why a `merchant_visible` column on an APPEND-ONLY table would have been
     * a contradiction rather than a shortcut.
     *
     * SAME GATE AND SAME REASONING AS ITS SIX `platform/*` NEIGHBOURS: PlatformOperatorOnly and
     * NOT a permission name, because a merchant mints their own roles through the product while the
     * subject here is what the platform publishes to every tenant at once. The handler repeats the
     * test in both actions, because a later declaration of the same verb and URI REPLACES this one
     * and drops its middleware with it (GAP-268 found a real instance in this file).
     *
     * TWO ROUTES AND NO `{id}` SEGMENT, and there is deliberately no `destroy` -- withdrawing
     * unpublishes, because what the platform told its merchants about a release and when is the
     * record somebody asks for afterwards. The id arrives in the BODY, where SubstituteBindings
     * cannot answer 404 ahead of the operator check (it is `web`-group middleware and runs BEFORE
     * route middleware, which is how a refusal test comes to be satisfied by a route that never
     * reached the guard).
     *
     * `platform/release-notes` AND NOT `platform/releases`: the public group earlier in this file
     * owns `platform/{literal}` for seven page names, and a one-word second segment is the shape
     * most likely to collide with an eighth.
     *
     * THE WRITE DROPS `xss`, AND THIS IS `platform/site-content`'s CASE EXACTLY. The route's whole
     * purpose is to carry PROSE the operator typed about a release, and XSS deletes
     * ['&lt;', '&gt;', 'javascript', 'alert'] from every string it handles: "we fixed the javascript
     * error on the product form" would publish, to every merchant, as "we fixed the  error on the
     * product form", with nothing anywhere to say it had happened. What stops markup reaching a
     * reader is Blade's {{ }} on both screens, and ReleaseNotesSurfaceTest drives a hostile title
     * through this route to the real merchant screen and asserts the escaping. CSRF is in the `web`
     * GROUP, not in `xss`.
     */
    Route::get('platform/release-notes', [\App\Http\Controllers\PlatformReleaseNotesController::class, 'index'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->name('platform.release_notes.index');

    Route::post('platform/release-notes', [\App\Http\Controllers\PlatformReleaseNotesController::class, 'apply'])
        ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
        ->withoutMiddleware('xss')
        ->name('platform.release_notes.apply');

    // Report
    // GAP-268. MEASURED: ReportController defines index and 36 named report handlers, none of
    // which is a resource action. create / store / show / edit / update / destroy were each an
    // HTTP 500.
    Route::resource('reports', ReportController::class)->only(['index']);
    Route::get('reports-chart', [ReportController::class, 'reports_chart'])->name('reports.chart');

    /*
     * ANA-001. Finance in the Reports centre. TWO GATES, both required: the group's own
     * `ReportPermission` (which maps this action to `View Finance Dashboard`, NOT `Manage Reports` --
     * see the note on that constant) and `finance.permission` on top, the same middleware `/finance`
     * uses. Either alone would be enough to refuse the wrong principal; both are here because the
     * two are maintained by different lists and a change to one should not silently widen the other.
     */
    Route::get('finance-reports', [ReportController::class, 'financeReport'])
        ->middleware('finance.permission:View Finance Dashboard')
        ->name('reports.finance');

    /*
     * `ANA-003`(c). The same figures as a file, behind BOTH of the same gates -- the group's
     * `ReportPermission` (which maps this action to `View Finance Dashboard` too) and
     * `finance.permission` on top. An export route with a weaker guard than the surface it exports
     * is how a control gets lost, and this is the one report whose permission is narrower than
     * `Manage Reports`, so inheriting the fallback here would have WIDENED the audience for a
     * tenant's money.
     */
    Route::get('finance-report-export', [ReportController::class, 'finance_report_export'])
        ->middleware('finance.permission:View Finance Dashboard')
        ->name('reports.finance.export');
    Route::get('report-export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('order-reports', [ReportController::class, 'OrderReport'])->name('reports.order_report');
    Route::get('order-reports-chart', [ReportController::class, 'order_reports_chart'])->name('reports.order.chart');
    Route::get('order-report-export', [ReportController::class, 'order_report_export'])->name('order.reports.export');
    Route::get('order-barchart-report-export', [ReportController::class, 'order_bar_report_export'])->name('order.barchart.reports.export');
    Route::get('order-reports-data', [ReportController::class, 'BarChartOrderReport'])->name('orders.barchart_order_report');
    Route::get('order-reports-chart-data', [ReportController::class, 'order_reports_chart_data'])->name('reports.order.chart.data');
    Route::get('stock-reports', [ReportController::class, 'StockReport'])->name('reports.stock_report');
    Route::get('/stock-report', [ReportController::class, 'StockReport'])->name('stock.report');

    /* `ANA-003`(c). The three stock tabs as files, one tab per request (`?tab=`), gated by
       `ReportPermission` from the controller's constructor -- its action is mapped to
       `Manage Stock Reports` beside the three datatable handlers it exports. An unknown tab is
       refused rather than defaulted; see the handler. */
    Route::get('stock-report-export', [ReportController::class, 'stock_report_export'])->name('reports.stock_report.export');

    Route::get('product-order-sale-reports', [ReportController::class, 'OrderSaleProductReport'])->name('reports.order_product_report');
    Route::get('product-order-reports', [ReportController::class, 'order_product_reports'])->name('reports.product.order.chart');
    Route::get('product-order-export', [ReportController::class, 'product_order_export'])->name('product.order.export');
    Route::get('category-order-sale-reports', [ReportController::class, 'OrderSaleCategoryReport'])->name('reports.order_category_report');
    Route::get('category-order-reports', [ReportController::class, 'order_category_reports'])->name('reports.category.order.chart');
    Route::get('category-order-export', [ReportController::class, 'category_order_export'])->name('category.order.export');
    Route::get('order-downloadable-reports', [ReportController::class, 'OrderDownlodableReport'])->name('reports.order_downloadable_report');

    Route::get('Brand-order-sale-reports', [ReportController::class, 'OrderSaleBrandReport'])->name('reports.order_brand_report');
    Route::get('brand-order-reports', [ReportController::class, 'order_brand_reports'])->name('reports.brand.order.chart');
    Route::get('brand-order-export', [ReportController::class, 'brand_order_export'])->name('brand.order.export');

    Route::get('top-all-reports', [ReportController::class, 'top_product'])->name('reports.top_product');
    Route::get('Status-reports', [ReportController::class, 'showOrderStatusReport'])->name('reports.orderStatusReport');
    Route::get('order-country-reports', [ReportController::class, 'showCountryOrderReport'])->name('reports.orderCountryReport');

    /* Section 04-D bullet 10 -- «تقارير أداء لشركات التوصيل من بيانات فعلية». Inside the
       reports group, so `ReportPermission` gates it from `ReportController`'s constructor;
       its action is mapped to `Manage Order Reports` there, and `ReportAuthorizationTest`
       fails if a routed report action is ever left out of that map. */
    Route::get('delivery-performance-reports', [ReportController::class, 'deliveryPerformanceReport'])
        ->name('reports.delivery_performance');

    /* `ANA-003`(c). The carrier table as a file. Same group, so the same `ReportPermission`; its
       action is mapped to `Manage Order Reports` beside the screen's. */
    Route::get('delivery-performance-report-export', [ReportController::class, 'delivery_performance_export'])
        ->name('reports.delivery_performance.export');

    Route::resource('wishlist', WishlistController::class);
    Route::post('abandon-wish-emailsend', [WishlistController::class, 'abandon_wish_emailsend'])->name('wish.emailsend');
    Route::post('abandon-wishlist-message-send', [WishlistController::class, 'abandonWishlistMsgSend'])->name('wishlist.message.send');

    Route::post('whatsapp-notification', [SettingController::class, 'whatsapp_notification_setting'])->name('whatsapp-notification');
    Route::get('update-whatsapp-notification', [SettingController::class, 'whatsapp_notification'])->name('update.whatsapp.notification');
    //send test whatsapp message
    Route::post('whatsapp-massage-test', [SettingController::class, 'Testwhatsappmassage'])->name('whatsappmassage.test');

    Route::post('whatsapp-send-massage', [SettingController::class, 'testSendwhatsappmassage'])->name('whatsapp.send.massage');

    // abandon carts handled
    Route::get('abandon-carts-handled', [CartController::class, 'abandon_carts_handled'])->name('abandon.carts.handled');
    Route::get('abandon-carts-show/{customerId}', [CartController::class, 'abandon_carts_show'])->name('carts.show');
    Route::delete('abandon-carts-destroy/{customerId}', [CartController::class, 'abandon_carts_destroy'])->name('carts.destroy');
    Route::post('abandon-carts-emailsend', [CartController::class, 'abandon_carts_emailsend'])->name('carts.emailsend');

    Route::post('abandon-carts-messagesend', [CartController::class, 'abandon_carts_messsend'])->name('carts.messagesend');

    Route::post('abandon-wish-emailsend', [WishlistController::class, 'abandon_wish_emailsend'])->name('wish.emailsend');

    //support-ticket
    // GAP-268. MEASURED: SupportTicketController defines index, edit and destroy (plus
    // conversion_store / ticket_status_change). create / show / store / update were each an
    // HTTP 500.
    Route::resource('support_ticket', SupportTicketController::class)->only(['index', 'edit', 'destroy']);
    // GAP-268. `Route::get('ticket-view/{id}', [SupportTicketController::class, 'show'])
    // ->name('support_ticket.view')` WAS HERE, and it is why restricting the resource above
    // removed 54 of the expected 55 broken actions instead of all of them: `@show` was routed
    // TWICE, so the action stayed in the table after the resource stopped naming it. Deleted
    // rather than repointed, on three measurements: the method does not exist (guaranteed
    // HTTP 500); the name `support_ticket.view` is referenced NOWHERE outside its own
    // declaration; and viewing a ticket is already served -- `SupportTicketController::edit`
    // renders `support.edit`, the ticket conversation screen, at `support_ticket.edit`.
    Route::post('ticket/{id}/conversion', [SupportTicketController::class, 'conversion_store'])->name('conversion.store');
    Route::post('ticket-status-change/{id}', [SupportTicketController::class, 'ticket_status_change'])->name('support_ticket.status.change');
    /*
     * `SUPPORT-001` -- WHO OWNS A TICKET, AND BY WHEN. The assignee and SLA halves of gap (a).
     *
     * DECLARED ONCE, AND BELOW ITS SIBLINGS ON PURPOSE: CLAUDE.md records that a later declaration
     * REPLACES an earlier one for the same method+URI and silently drops the earlier middleware,
     * which is how `support_ticket.view` survived the resource being restricted. `ticket/{id}/assign`
     * collides with nothing -- `conversion.store` is `ticket/{id}/conversion` and the resource's
     * members are `support_ticket/{id}`.
     *
     * The group's middleware is the gate that answers first; the handler's own `Manage Support
     * Ticket` check and tenant confinement are inside `SupportTicketController::assign()`.
     */
    Route::post('ticket/{id}/assign', [SupportTicketController::class, 'assign'])->name('support_ticket.assign');

    /**
     * `SUPPORT-001` — SUPPORT TEAMS, the third of gap (a) after the assignee and SLA halves.
     *
     * FIVE ROUTES, ALL INSIDE THIS GROUP, so `auth` answers an anonymous request before any
     * handler runs. The authorization that matters is in `SupportTeamController::refuse()` and is
     * asserted by CALLING the handlers rather than by driving these paths: CLAUDE.md / `GAP-307`
     * records that a handler-level check behind an `abort()`ing or redirecting middleware is
     * invisible to an HTTP test, because the route answers the same whether or not the handler
     * checks anything.
     *
     * NOT A `Route::resource`, deliberately. A resource would declare `create`, `show` and `edit`
     * routes this screen does not have — and an unhandled named GET route is exactly what
     * `ContextualHelpPanelCoverageTest` demands a help surface for, so the three phantoms would
     * each need a help article about a screen that does not exist.
     *
     * `support-team/{team}` COLLIDES WITH NOTHING: the ticket desk's own members are
     * `support_ticket/{id}` and `ticket/{id}/...`. Checked rather than assumed, because CLAUDE.md
     * records that a later declaration REPLACES an earlier one for the same method+URI and
     * silently drops the earlier middleware — which is how `support_ticket.view` survived the
     * resource being restricted.
     *
     * The team id is a ROUTE PARAMETER on every member route, never a body key: the skill's §4
     * rule, after a door that read `input('id')` where its handler took the identifier as an
     * argument pointed its record at a plan no URL named.
     */
    Route::get('support-team', [SupportTeamController::class, 'index'])->name('support_team.index');
    Route::post('support-team', [SupportTeamController::class, 'store'])->name('support_team.store');
    Route::post('support-team/{team}/rename', [SupportTeamController::class, 'update'])->name('support_team.rename');
    Route::post('support-team/{team}/members', [SupportTeamController::class, 'members'])->name('support_team.members');
    Route::post('support-team/{team}/queues', [SupportTeamController::class, 'routes'])->name('support_team.queues');
    Route::delete('support-team/{team}', [SupportTeamController::class, 'destroy'])->name('support_team.destroy');

    /**
     * `SUPPORT-001` — THE SUPPORT QUEUE, the fourth of gap (a): what the desk owes, and who owes it.
     *
     * TWO ROUTES, inside this group so `auth` answers an anonymous request first. The authorization
     * is `SupportQueueController::refuse()`'s and is asserted by CALLING the handlers, for
     * `GAP-307`'s reason: a handler-level check behind a redirecting middleware is invisible to an
     * HTTP test, because the route answers the same whether or not the handler checks anything.
     *
     * THE ROUTE NAME'S FIRST SEGMENT IS `support_queue`, WITH AN UNDERSCORE, while the URI is
     * `support-queue` with a hyphen — deliberately matching `support_team` and `support_ticket`,
     * because `ContextualHelp::surfaceForRoute()` splits the NAME on a dot and keys on the first
     * segment, so a hyphenated name would resolve no help surface however the map is written. That
     * is recorded in `ContextualHelp`'s own map beside the `support_team` entry.
     *
     * `support-queue/reassign` IS A POST AND CARRIES NO IDENTIFIER IN THE PATH, which is the one
     * place this block departs from the team routes' *"the id is a route parameter"* rule — and it
     * is not an exception to it: the hand-over names a person it is moving tickets FROM and a person
     * it is moving them TO, and neither is the resource the URL addresses. The tickets are selected
     * from the tenant-confined query, never from the path.
     */
    Route::get('support-queue', [SupportQueueController::class, 'index'])->name('support_queue.index');
    Route::post('support-queue/reassign', [SupportQueueController::class, 'reassign'])->name('support_queue.reassign');

    //Question-answer
    Route::resource('product-question', ProductQuestionController::class);

    // AI tool Route
    Route::get('generate/{template_name}', [AITemplateController::class, 'create'])->name('generate');
    Route::post('generate/keywords/{id}', [AITemplateController::class, 'getKeywords'])->name('generate.keywords');
    // P1-SEC-22(e): throttled -- this endpoint spends an OpenAI key. See RouteServiceProvider's
    // `ai-generate` limiter; keyed on the authenticated user, since the route is behind `auth`.
    Route::post('generate/response', [AITemplateController::class, 'aiGenerate'])
        ->middleware('throttle:ai-generate')
        ->name('generate.response');

    /*
     * MKT-004 — CUSTOMER SEGMENTS, static and dynamic.
     *
     * `Manage Customer` IS THE GATE AND IT IS SEEDED. The controller enforces it (operator, then
     * the tenant owner, then the permission -- the ordering this codebase gets wrong by default),
     * and the name is the same one `/customer` requires, because a segment lists the same people
     * with the same e-mail addresses. Introducing a new name would be worse than reusing this one:
     * a permission absent from `Utility::addNewData()` cannot exist as a row and evaluates FALSE
     * for everybody, the tenant owner included, and that exact lockout has happened here.
     *
     * NO `store_id` IS A PARAMETER on any of these. The store comes from
     * `OperatorStoreSelection::reportStoreId()`, so an operator with nothing selected is refused
     * rather than editing store 1's segments (GAP-223(b)).
     *
     * The member routes take the SEGMENT in the URL and the customer in the body, and both are
     * re-resolved inside the store -- `customers.id` values are reused across tenants in a shared
     * database, so a posted id that names another store's customer must not resolve.
     */
    Route::get('customer-segments', [\App\Http\Controllers\CustomerSegmentController::class, 'index'])
        ->name('customer-segments.index');
    Route::post('customer-segments', [\App\Http\Controllers\CustomerSegmentController::class, 'store'])
        ->name('customer-segments.store');
    Route::get('customer-segments/{id}', [\App\Http\Controllers\CustomerSegmentController::class, 'show'])
        ->name('customer-segments.show');
    Route::delete('customer-segments/{id}', [\App\Http\Controllers\CustomerSegmentController::class, 'destroy'])
        ->name('customer-segments.destroy');
    /*
     * MKT-005 / GAP-191 — the tier a segment shows its shoppers, edited where it is DISPLAYED.
     * POST and not PUT because this is a plain Blade form on the segment's own page, like the
     * member controls beside it; `store()`'s upsert deliberately no longer touches these columns,
     * so this is the only path that can take a published tier back off a storefront.
     */
    Route::post('customer-segments/{id}/tier', [\App\Http\Controllers\CustomerSegmentController::class, 'updateTier'])
        ->name('customer-segments.tier.update');
    Route::post('customer-segments/{id}/members', [\App\Http\Controllers\CustomerSegmentController::class, 'addMember'])
        ->name('customer-segments.members.add');
    Route::delete('customer-segments/{id}/members', [\App\Http\Controllers\CustomerSegmentController::class, 'removeMember'])
        ->name('customer-segments.members.remove');

    /*
     * `PRICE-002` / `GAP-186` — the merchant configuration surface for first-party price lists.
     * Same `['auth','xss','setlocate','verified']` panel group as the segment routes above; the
     * handler gates (operator -> tenant owner -> `Manage Product`) and resolves the store from
     * `OperatorStoreSelection::reportStoreId()`, never request input. The rows written here are read
     * on the money path by `PriceListReader` inside the one pricing engine.
     */
    Route::get('price-lists', [\App\Http\Controllers\PriceListController::class, 'index'])
        ->name('price-lists.index');
    Route::post('price-lists', [\App\Http\Controllers\PriceListController::class, 'store'])
        ->name('price-lists.store');
    Route::put('price-lists/{id}', [\App\Http\Controllers\PriceListController::class, 'update'])
        ->name('price-lists.update');
    Route::delete('price-lists/{id}', [\App\Http\Controllers\PriceListController::class, 'destroy'])
        ->name('price-lists.destroy');

    /*
     * `PRICE-002` — the markets a store sells into, the fourth axis of the price-list requirement.
     * The same panel group and the same handler gate as `price-lists` above (operator -> tenant
     * owner -> `Manage Product`), deliberately: a market is a pricing concept, and a staff member
     * who may set prices must be able to name the regions those prices are for.
     *
     * `store-markets.default` is a PUT and not a GET, because it CHANGES WHICH PRICE EVERY SHOPPER
     * OF THIS STORE IS QUOTED by default -- a state-changing GET on that would be both a CSRF door
     * and a `StateChangingGetInventoryTest` entry.
     */
    Route::get('store-markets', [\App\Http\Controllers\StoreMarketController::class, 'index'])
        ->name('store-markets.index');
    Route::post('store-markets', [\App\Http\Controllers\StoreMarketController::class, 'store'])
        ->name('store-markets.store');
    Route::put('store-markets/{id}', [\App\Http\Controllers\StoreMarketController::class, 'update'])
        ->name('store-markets.update');
    Route::put('store-markets/{id}/default', [\App\Http\Controllers\StoreMarketController::class, 'makeDefault'])
        ->name('store-markets.default');
    Route::delete('store-markets/{id}', [\App\Http\Controllers\StoreMarketController::class, 'destroy'])
        ->name('store-markets.destroy');

    /*
     * `P05-09` / `MKT-001` — THE CAMPAIGN COMPOSER. Write, preview, schedule, send, read the result.
     *
     * `Manage Marketing` IS THE GATE, through `MarketingScreenAccess::refusal()` — the ONE predicate
     * the Marketing overview and five of its tiles already share. Operator first (Laratrust has no
     * super-admin bypass), then the permission, then the two store guards that make `GAP-223(b)`'s
     * refusal happen instead of store 1 being served to an operator who selected nothing. The name
     * is seeded by `Utility::addNewData()` and granted to the `admin` role, so the tenant owner holds
     * it; a new name would be a permanent 403 for everybody, which has happened here.
     *
     * NO `store_id` IS A PARAMETER on any of these, and every id is a METHOD ARGUMENT rather than a
     * body field — `Request::__get` reads `all()` BEFORE route parameters, so a posted `id` would
     * otherwise win over the URL, which is the project skill's §4 in one sentence.
     *
     * `campaigns/create` AND `campaigns/preview` ARE DECLARED BEFORE `campaigns/{id}` and that
     * ordering is load-bearing: both are two-segment GETs/POSTs under the same prefix, and Laravel
     * matches in declaration order, so `{id}` would otherwise swallow the literal. The ordering note
     * on `platform/docs/search` in this file records the same trap arriving the other way round.
     *
     * NOTHING HERE SENDS TO ANYBODY THE LEDGER HAS NOT RECORDED AN EXPLICIT AGREEMENT FOR.
     * `App\Support\Marketing\CampaignAudience` decides that, in every enforcement mode — see its
     * docblock for why a composer built in this change does not inherit the send gate's `off`
     * default — and the preview calls the same object, so the figure on the screen is the figure the
     * send uses.
     */
    Route::get('marketing/campaigns', [\App\Http\Controllers\MarketingCampaignController::class, 'index'])
        ->name('marketing.campaigns.index');
    Route::get('marketing/campaigns/create', [\App\Http\Controllers\MarketingCampaignController::class, 'create'])
        ->name('marketing.campaigns.create');
    Route::post('marketing/campaigns/preview', [\App\Http\Controllers\MarketingCampaignController::class, 'preview'])
        ->name('marketing.campaigns.preview');
    Route::post('marketing/campaigns', [\App\Http\Controllers\MarketingCampaignController::class, 'store'])
        ->name('marketing.campaigns.store');
    Route::get('marketing/campaigns/{id}', [\App\Http\Controllers\MarketingCampaignController::class, 'show'])
        ->name('marketing.campaigns.show');
    Route::post('marketing/campaigns/{id}/schedule', [\App\Http\Controllers\MarketingCampaignController::class, 'schedule'])
        ->name('marketing.campaigns.schedule');
    Route::post('marketing/campaigns/{id}/send', [\App\Http\Controllers\MarketingCampaignController::class, 'send'])
        ->name('marketing.campaigns.send');
    Route::post('marketing/campaigns/{id}/cancel', [\App\Http\Controllers\MarketingCampaignController::class, 'cancel'])
        ->name('marketing.campaigns.cancel');

    /*
     * `P04-P4-02` / `INV-001` — THE MERCHANT'S DOOR ONTO THE WAREHOUSE DIMENSION.
     *
     * `App\Services\WarehouseInventory` carried the whole engine and nothing reached it: the
     * traceability matrix recorded that *"a merchant cannot create a warehouse through the
     * product"*. These seven routes are that door and nothing below it — every mutation in
     * `WarehouseController` is a call to that service, and not one of them writes
     * `products.product_stock`, which is the only column `ProductStockService`'s oversell predicate
     * names.
     *
     * `Manage Products` IS THE GATE AND IT IS SEEDED, which matters more than it sounds: a
     * permission absent from `Utility::addNewData()` cannot exist as a row, can be held by no role,
     * and evaluates FALSE for everybody including the tenant owner — the lockout that happened here
     * when six finance names were gated on while none was seeded. So no new name is introduced, and
     * the controller enforces the ordering this codebase gets wrong by default: PLATFORM OPERATOR
     * first (Laratrust has no super-admin bypass, so `isAbleTo()` alone refuses the one principal
     * who sees every store), then the tenant OWNER, then the permission.
     *
     * NO `store_id` IS A PARAMETER ON ANY OF THEM. The store comes from
     * `OperatorStoreSelection::reportStoreId()`, so an operator with nothing selected is refused
     * rather than editing store 1's warehouses (GAP-223(b)), and a posted `store_id` is read by
     * nothing — `WarehouseScreenTest` sends the other tenant's id on every hostile case to prove it.
     *
     * NO PERMISSION MIDDLEWARE, DELIBERATELY, and the consequence is written down because it is a
     * trap in the other direction: a handler-level check behind an `abort()`ing middleware is
     * INVISIBLE to an HTTP test (CLAUDE.md §1 — `PlanController::planDisable` admitted a `Customer`
     * typed `super admin` behind a gate whose HTTP tests were green). The handler's own check is
     * therefore the whole control here, and
     * `WarehouseScreenTest::test_the_handler_refuses_a_foreign_warehouse_when_called_directly`
     * calls it directly so that adding middleware later cannot make the HTTP cases stop measuring
     * anything.
     *
     * THERE IS NO `GET warehouses/{id}`, so `warehouses/stock` has no literal-versus-placeholder
     * ordering question to get wrong: `{id}` appears only on the `edit`, `PUT` and `DELETE`
     * declarations. Later declarations REPLACE earlier ones for the same method+URI in this
     * codebase, silently dropping the earlier middleware, so a `show` added later would have to be
     * read against this.
     */
    Route::get('warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
    Route::post('warehouses', [WarehouseController::class, 'store'])->name('warehouses.store');
    Route::get('warehouses/stock', [WarehouseController::class, 'stock'])->name('warehouses.stock');
    Route::post('warehouses/stock/{product}', [WarehouseController::class, 'allocate'])
        ->name('warehouses.allocate');
    /*
     * `INV-003` — the MOVE, beside the SET it complements. A POST under `warehouses/` and not a
     * segment of `warehouses/stock/{product}`, because the two doors take different bodies and a
     * single handler branching on which keys arrived is how a posted key ends up deciding which
     * rule applies. There is no `POST warehouses/{id}`, so `transfer` cannot be read as an id.
     */
    Route::post('warehouses/transfer/{product}', [WarehouseController::class, 'transfer'])
        ->name('warehouses.transfer');
    Route::get('warehouses/{id}/edit', [WarehouseController::class, 'edit'])->name('warehouses.edit');
    Route::put('warehouses/{id}', [WarehouseController::class, 'update'])->name('warehouses.update');
    Route::delete('warehouses/{id}', [WarehouseController::class, 'destroy'])->name('warehouses.destroy');

    /*
     * `INV-002` / `INV-009` — THE STOCK-LEVELS SCREEN: recorded, available, promised and on hand.
     *
     * ONE DECLARATION, ONE VERB, AND NO `store_id` PARAMETER. The handler is a GET that writes
     * nothing; the store comes from `OperatorStoreSelection::reportStoreId()` and from no request
     * key, because a tenant predicate built from caller-supplied input is this repository's most
     * productive defect class. A later declaration for the same method+URI would REPLACE this one
     * and silently drop this group's middleware, which is why there is no second spelling of the
     * path — `InventoryDoorTest::test_the_premise_that_the_route_is_declared_once_and_guarded`
     * asserts it against the resolved route table.
     *
     * Deliberately a SIBLING of `warehouses/stock` and not a section of it: that screen answers
     * *where* the units are and is a no-op for a store with no warehouses, while this one answers
     * *how many there really are* and is answered for every store.
     */
    Route::get('inventory', [InventoryController::class, 'index'])->name('inventory.index');

    /*
     * ---------------------------------------------------------------------------------------------
     * `INV-003` — THE STOCK HISTORY: *why is this 7 and not 9*. ONE GET, AND NOTHING ELSE.
     * ---------------------------------------------------------------------------------------------
     *
     * A SECTION of `inventory` and not a sibling, which is the opposite choice from
     * `backorder-policy` and `stock-hold` above and is made for their own stated reason read the
     * other way: those two WRITE, so hanging them on a pure-read door would contradict the posture
     * `InventoryController` is asserted on. This one is a READ of the same figures the same screen
     * prints, so it belongs to it -- and `ContextualHelp::surfaceForRoute()` compares the route
     * name's FIRST dot-segment, so `inventory.history` resolves to the `inventory` surface that is
     * already mapped. **No new help entry is needed and none is invented**: the article a merchant
     * needs here is `products/stock-and-availability`, which is already one of that surface's
     * articles and gained a section on reading the history in BOTH languages with this route.
     *
     * NO ROUTE-MODEL BINDING, deliberately, and the same reason `stock-hold/{hold}` gives: a bound
     * `Product` is resolved before the handler runs and therefore before any store is known, and
     * `Product` is in no `scoped_models` list so the binding would carry no tenant predicate of its
     * own. The handler takes the id as a method argument and asks about the ROW --
     * `InventoryController::history()` records why the lookup is deliberately unfiltered and where
     * the control actually is.
     *
     * `{product}` IS NUMERIC-CONSTRAINED so this path cannot shadow a future literal section of
     * `inventory/…`, and because a non-numeric id would otherwise reach the handler only to be
     * refused there.
     */
    Route::get('inventory/{product}/history', [InventoryController::class, 'history'])
        ->whereNumber('product')
        ->name('inventory.history');

    /*
     * `INV-006` — THE BACKORDER POLICY: the store's default for new products, and the date a
     * permitted backorder is promised for.
     *
     * A SIBLING OF `inventory` AND NOT A SECTION OF IT, deliberately: that screen is a pure READ
     * door whose own docblock says it writes nothing to any column, and hanging a write on it would
     * contradict the posture it is asserted on. This one writes a `settings` document and never
     * `products.stock_order_status`.
     *
     * THE TWO WRITES ARE POST, never GET -- see the note on `product-brand-status`: four handlers on
     * the product pages were once GETs that wrote a column from query input, so an `<img src>` on
     * any page a signed-in merchant visited flipped a row with no token and no click.
     *
     * `backorder-policy` IS ITS OWN FIRST SEGMENT, which `ContextualHelp::surfaceForRoute()`
     * compares whole -- so `inventory`'s mapping does not claim it and it has its own declared
     * entry. The product id in the path is checked against the caller's store IN THE HANDLER:
     * `Product` registers `StoreScope` and is NOT in `scoped_models`, so the scope adds no
     * predicate and route-model binding would hand over any tenant's product.
     *
     * `POST backorder-policy` and `POST backorder-policy/{product}` are different URIs, so neither
     * can take the other's slot -- `RouteCollection` keys on method+domain+uri.
     */
    Route::get('backorder-policy', [BackorderPolicyController::class, 'index'])
        ->name('backorder-policy.index');
    Route::post('backorder-policy', [BackorderPolicyController::class, 'storeDefault'])
        ->name('backorder-policy.default');
    Route::post('backorder-policy/{product}', [BackorderPolicyController::class, 'promise'])
        ->name('backorder-policy.promise');

    /*
     * `INV-002` — RESERVED STOCK: the ledger of units promised to something that has not taken them.
     *
     * A SIBLING OF `inventory` AND NOT A SECTION OF IT, for the reason the block above gives: that
     * screen is a pure READ door asserted on writing no column, and this one writes a ledger row.
     *
     * NEITHER WRITE IS A GET -- see `product-brand-status`: four handlers on the product pages were
     * once GETs that wrote a column from query input, so an `<img src>` on any page a signed-in
     * merchant visited flipped a row with no token and no click. Releasing a reservation makes
     * units sellable again, which is precisely the kind of effect that must not be reachable from a
     * third-party page.
     *
     * `stock-hold` IS ITS OWN FIRST SEGMENT, which `ContextualHelp::surfaceForRoute()` compares
     * whole, so `inventory`'s mapping does not claim it and it has its own declared entry.
     *
     * The hold id in the path is checked against the caller's store IN THE HANDLER and route-model
     * binding is deliberately not used: `product_stock_holds` has no Eloquent model at all (see
     * `StockHolds`), so there is nothing for the router to bind and nothing that would carry a
     * tenant predicate if there were.
     */
    Route::get('stock-hold', [StockHoldController::class, 'index'])
        ->name('stock-hold.index');
    Route::post('stock-hold', [StockHoldController::class, 'store'])
        ->name('stock-hold.store');
    Route::post('stock-hold/{hold}/release', [StockHoldController::class, 'release'])
        ->name('stock-hold.release');
    /* `INV-002`, 2026-12-06: whether a reservation stops a sale in this store. A POST for the same
       reason the two above are: it decides whether the shop can sell, which is the most effectful
       thing on this screen, and a GET would make it reachable from a third-party page. No new named
       GET, so `ContextualHelp`'s surface map is unchanged and `stock-hold` still has exactly one
       declared entry. */
    Route::post('stock-hold/binding-policy', [StockHoldController::class, 'bindingPolicy'])
        ->name('stock-hold.binding-policy');

    /*
     * ---------------------------------------------------------------------------------------------
     * `INV-003` — STOCKTAKE AND ADJUSTMENTS: the arithmetic, after the record.
     * ---------------------------------------------------------------------------------------------
     *
     * The record of the absolute writes shipped first (`inventory/{product}/history`); this is the
     * path the plan's *"stocktakes and adjustments"* actually names -- one that MOVES
     * `products.product_stock` and `product_variants.stock` by a figure the merchant enters.
     *
     * A SIBLING OF `inventory` AND NOT A SECTION OF IT, for the reason the two blocks above give:
     * `InventoryController` is a pure READ door whose own docblock says it writes no column, and
     * hanging the one door that deliberately moves a sellable total onto it would contradict the
     * posture it is asserted on.
     *
     * NEITHER WRITE IS A GET, and here that matters more than anywhere else on this surface. Four
     * handlers on the product pages were once GETs that wrote a column from query input, so an
     * `<img src>` on any page a signed-in merchant visited flipped a row with no token and no
     * click. These two change what shoppers may buy.
     *
     * `stocktake` IS ITS OWN FIRST SEGMENT, which `ContextualHelp::surfaceForRoute()` compares
     * whole, so `inventory`'s mapping does not claim it and it has its own declared entry and its
     * own bilingual guide.
     *
     * NO ROUTE-MODEL BINDING AND NO ID IN EITHER PATH. The line travels in the BODY and is confined
     * in the handler: `Product` registers `StoreScope` and is in NO `scoped_models` list, so the
     * scope adds no predicate for any principal and a bound model would be resolved before the
     * handler runs and therefore before any store is known. `StocktakeController::line()` records
     * why its lookup is deliberately unfiltered and where the control actually is.
     *
     * `POST stocktake/count` and `POST stocktake/adjust` are different URIs, so neither can take
     * the other's slot -- `RouteCollection` keys on method+domain+uri, and a later declaration of
     * the same pair silently REPLACES the earlier one along with its middleware.
     */
    Route::get('stocktake', [StocktakeController::class, 'index'])
        ->name('stocktake.index');
    Route::post('stocktake/count', [StocktakeController::class, 'count'])
        ->name('stocktake.count');
    Route::post('stocktake/adjust', [StocktakeController::class, 'adjust'])
        ->name('stocktake.adjust');

    /*
     * MKT-007 — THE RECOVERY QUEUE and the ages that fill it.
     *
     * `Abandon Cart` IS THE GATE and the controller enforces it (operator, then the tenant owner,
     * then the permission). It is the same seeded name the existing one-click recovery requires, so
     * the audience is the people who already follow baskets up -- neither widened nor narrowed.
     *
     * THREE ROUTES AND STILL NONE OF THEM SENDS ANYTHING, WHICH IS A STRONGER STATEMENT THAN THE
     * ONE THIS COMMENT USED TO MAKE AND IS WORTH THE CORRECTION.
     *
     * It read: *"TWO ROUTES AND NEITHER SENDS ANYTHING. There is deliberately no send or release
     * route: automatic promotional sending stays disabled until the required consent enforcement is
     * approved and active."* `MKT-007`'s release slice built the sending, so the second sentence's
     * premise is gone -- but the first sentence stays true BY DESIGN. There is still no route that
     * sends: `recovery-queue.automation` writes a merchant's rules to `settings` and returns a
     * redirect, and the sending happens in `marketing:release-recovery-nudges` on the scheduler,
     * per store, with the consent ledger consulted per address. A web route that mailed a store's
     * shoppers on a button press would be a request-shaped mass send, and nothing about this
     * feature needs one.
     *
     * The per-basket follow-up a merchant can already do stays where it is (`carts.emailsend`),
     * behind the same ledger reservation -- and the sweep now shares that reservation's identity
     * key, so the two cannot double up on one basket.
     */
    Route::get('recovery-queue', [\App\Http\Controllers\RecoveryQueueController::class, 'index'])
        ->name('recovery-queue.index');
    Route::post('recovery-queue/ages', [\App\Http\Controllers\RecoveryQueueController::class, 'storeAges'])
        ->name('recovery-queue.ages');
    Route::post('recovery-queue/automation', [\App\Http\Controllers\RecoveryQueueController::class, 'storeAutomation'])
        ->name('recovery-queue.automation');

    /*
     * `MKT-005` — THE MERCHANT'S REFERRAL PROGRAMME REPORT. ONE ROUTE, READ-ONLY, NO WRITER.
     *
     * The rule lives in `affiliate_settings`, a vendored-owned table with a vendored editor, and a
     * second writer for the same row is the "two authorities for the same rows" drift
     * `ReferralRewards`'s docblock refuses. So there is deliberately no POST here and the screen
     * says where the percentage is set.
     *
     * Gated by `MarketingScreenAccess::refusal()` inside the handler, operator-first, on
     * `Manage Referrals` — ITS OWN NAME AND NOT THE SECTION'S `Manage Marketing`, which this
     * sentence named until `MarketingOverviewScreenTest` went red: the overview filters its tiles
     * by permission and `Manage Marketing` gates the overview itself, so a tile asking for it is
     * visible to everybody who can reach the page and the honest empty state becomes unreachable.
     * The name is seeded on every login by `Utility::addNewData()`, so its arrival locks nobody out.
     */
    Route::get('marketing/referrals', [\App\Http\Controllers\ReferralProgrammeController::class, 'index'])
        ->name('marketing.referrals.index');

    /*
     * `MKT-005` — «نقاط ولاء». THE MERCHANT'S LOYALTY RULES. ONE READ AND ONE WRITE.
     *
     * UNLIKE THE REFERRAL SCREEN THIS ONE HAS A WRITER, and the difference is the table: the
     * referral rule lives in vendored-owned `affiliate_settings` with a vendored editor, while
     * these rules are `settings` rows this application owns outright and nothing else writes. One
     * authority either way, which is the rule rather than the asymmetry.
     *
     * Gated by `MarketingScreenAccess::refusal()` inside the handler, operator-first, on
     * `Manage Loyalty` — its own name, seeded on every login by `Utility::addNewData()`.
     */
    Route::get('marketing/loyalty', [\App\Http\Controllers\LoyaltyProgrammeController::class, 'index'])
        ->name('marketing.loyalty.index');
    Route::post('marketing/loyalty', [\App\Http\Controllers\LoyaltyProgrammeController::class, 'store'])
        ->name('marketing.loyalty.store');

    /*
     * `MKT-003` — «اشترِ واحصل على هدية». THE MERCHANT'S BUY-X-GET-Y PROMOTION. ONE READ, ONE WRITE.
     *
     * THE RULE IS FIRST PARTY AND THE ARITHMETIC IS NOT HERE. `App\Support\Promotions\BogoRule`
     * carries the rule and the measurement that refutes the one-line alternative (the vendored
     * pricing engine contains the string `variant` zero times, so handing variant lines to it
     * would price them off the product row); `App\Services\Commerce\BogoBasketAllocator` decides
     * which units are free, in integer minor units.
     *
     * Gated by `MarketingScreenAccess::refusal()` inside the handler, operator-first, on
     * `Manage Promotions` — its own name, seeded on every login by `Utility::addNewData()`.
     */
    Route::get('marketing/promotions', [\App\Http\Controllers\BogoPromotionController::class, 'index'])
        ->name('marketing.promotions.index');
    Route::post('marketing/promotions', [\App\Http\Controllers\BogoPromotionController::class, 'store'])
        ->name('marketing.promotions.store');

    // Customer Route
    /*
     * P2.5-PKG-C (F-C-04). `except(['edit','update'])`, because `CustomerController` has NEITHER
     * METHOD and the resource was registering both anyway.
     *
     * MEASURED: `GET /customer/1/edit` answered HTTP 500,
     * `BadMethodCallException: Method App\Http\Controllers\CustomerController::edit does not
     * exist.` The coverage matrix already describes this surface as "registered, unimplemented" --
     * but unimplemented here meant a 500 ERROR PAGE, not a 404, and a registered route that
     * throws is a defect regardless of whether anything links to it.
     *
     * NOTHING LINKS EITHER ONE, verified rather than assumed: a repository-wide search for
     * `customer.edit` and `customer.update` (any quoting, including the `'route' => ...` form that
     * a `route('...')`-only grep would miss) returns no hit outside the Shopify and WooCommerce
     * controllers, which have their own separate resources. For contrast the same search finds
     * `customer.store` at `customer/create.blade.php:28`, so the method is sound.
     *
     * 404 IS THE CORRECT ANSWER for a screen that does not exist. This is the opposite call to
     * F-SEC-07's -- there the routes stayed registered because a handler existed and had to start
     * REFUSING; here there is no handler at all, so there is nothing to refuse with.
     *
     * WHETHER A MERCHANT SHOULD BE ABLE TO EDIT A CUSTOMER IS A SEPARATE, FUNCTIONAL QUESTION and
     * is not answered here. Implementing it would be new merchant functionality, which Phase 2.5
     * does not authorise; this change only stops the dead URL throwing.
     */
    Route::resource('customer', CustomerController::class)->except(['edit', 'update']);
    Route::get('/customer-filter', [CustomerController::class, 'CustomFilter'])->name('customer.filter');
    Route::get('/customer-filter-data', [CustomerController::class, 'CustomFilterData'])->name('customer.filter.data');
    /*
     * P2-05-1. POST, not GET. `customerStatus()` already carries the operator-first permission
     * check and the ownership predicate (Phase 01); what it did not have was a verb that
     * matched what it does. It writes `customers.status` from query input, so an `<img src>` on
     * any page a signed-in merchant visited deactivated one of their own customers with no
     * token and no click. The route NAME is unchanged.
     */
    Route::post('/customer-status', [CustomerController::class, 'customerStatus'])->name('update.customer.status');
    Route::get('/customer-timeline/{id}', [CustomerController::class, 'customerTimeline'])->name('customer.timeline');
    
    
    
    
    Route::get('customer-grid', [CustomerController::class, 'customer_grid_view'])->name('customer.grid');

    // Order Route
    Route::get('order/export', [OrderController::class, 'fileExport'])->name('order.export');
    // GAP-268. MEASURED: OrderController has no `edit` or `update` -- the order screens use
    // `order_view`, `updateStatus` and the named routes below. The other five exist.
    // SAAS-004, DECIDED 2026-12-06, WIRED 2026-12-07. `store` is declared separately so it carries
    // the merchant-side selling guard and nothing else on this resource does. The decision is "gate
    // new sales, not obligations", and `SAAS-004`'s other half PRESERVES access to existing orders
    // -- so `GET order`, `GET order/{order}` and `DELETE order/{order}` stay open (no guard).
    // `LapsedSubscriptionMerchantSellingGuard` enforces ONLY when the owner's activation flag
    // `saas.merchant_selling_gate_active` is set (default FALSE -> INERT in production); see
    // config/saas.php and docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md §3b.
    // `store` is split OUT of the resource, so `ORD-004` (`Ord004Ord005OrderEditContractTest`) now
    // sees the exclusion `['edit','update','store']`. The explicit `POST order` is declared BEFORE
    // the resource so the router keeps exactly one `POST order` (CLAUDE.md "later declaration
    // replaces earlier").
    Route::post('order', [OrderController::class, 'store'])
        ->middleware(\App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard::class)
        ->name('order.store');
    Route::resource('order', OrderController::class)->except(['edit', 'update', 'store']);
    // GAP-268. `Route::get('order/all', [OrderController::class, 'allOrders'])` WAS HERE and is
    // deleted. `OrderController` has no `allOrders`, and the route was additionally UNREACHABLE:
    // the resource above declares `GET order/{order}` first, Laravel matches in declaration
    // order, so `GET /order/all` bound `{order} = 'all'` and dispatched `OrderController@show`.
    // Measured against the booted router, and still asserted -- that URI must keep resolving to
    // `order/{order}`, or this deletion was not the no-op it is described as. The route was also
    // unnamed and referenced nowhere.
    // Pinned by DeadControllerRoutesWithdrawnTest::test_premise_order_all_is_shadowed_by_the_resource_show_route.
    // GATE C, limb 1 -- NEW-order-view-auth-shadowed-by-duplicate-registration.
    //
    // THIS registration was DEAD. `order-view/{id}` was declared twice: here,
    // inside the ['auth','xss','setlocate','verified'] group, and again in the
    // public block further down with ['themelanguage']. Laravel's
    // RouteCollection::addToCollections keys allRoutes by method+domain+uri, so
    // the SECOND declaration REPLACED this one -- the surviving route was the
    // UNAUTHENTICATED one. Measured, not inferred: a route-table dump on
    // bd6900bc printed exactly one `GET|HEAD order-view/{id}` and its middleware
    // was [web,themelanguage]. The earlier comment claiming the duplicate had
    // been deleted was wrong; only one of the two copies had been.
    //
    // UnauthenticatedRouteBoundaryTest::test_order_view_is_registered_exactly_once
    // counted 1 and passed, because the replacement had already happened by the
    // time it looked. It was asserting the symptom away.
    //
    // The public copy is deleted and this one survives. Nothing customer-facing
    // is lost: OrderController::order_view:287 requires isAbleTo('Show Order'),
    // a merchant permission no shopper holds, and not one of the three shipped
    // themes references this route (`grep -rn "order.view\|order-view" themes/`
    // returns nothing). Every caller is an admin screen or DataTable --
    // app/DataTables/OrderDataTable.php:31, resources/views/order/action.blade.php:20,
    // resources/views/order/grid.blade.php:136,161, resources/views/dashboard.blade.php:364,
    // resources/views/customer/view.blade.php:44,185, plus four workdo admin packages.
    //
    // `themelanguage` is added here so the effective middleware is what was
    // actually running before PLUS auth, rather than silently dropping the
    // locale middleware the surviving copy carried.
    Route::get('order-view/{id}', [OrderController::class, 'order_view'])
        ->name('order.view')
        ->middleware('themelanguage');

    Route::get('order-grid', [OrderController::class, 'order_grid_view'])->name('order.grid');
    // P2-04-7. A READ-ONLY view of the same orders. GET, because it reads; every status control
    // on it posts to `order.status.change`, which is the only order-status writer.
    Route::get('order-kanban', [OrderController::class, 'order_kanban_view'])->name('order.kanban');
    /*
     * `ORD-009` -- THE "NEEDS FOLLOW-UP" CENTRE. A GET, beside the order list's other views.
     *
     * Declared ONCE: a later declaration REPLACES an earlier one for the same method and URI,
     * silently dropping the earlier middleware, and `OrderFollowUpCentreTest` asserts the count.
     *
     * NO `store_id` PARAMETER, deliberately and permanently. The store comes from
     * `OperatorStoreSelection::reportStoreId()` inside the handler; a tenant predicate built from
     * caller-supplied input is CLAUDE.md's most productive defect class here -- four separate
     * defects -- and `Order` is in no `scoped_models` list, so there is no scope to fall back on.
     */
    Route::get('order-follow-up', [OrderFollowUpController::class, 'index'])->name('order.followup');

    /*
     * P2-04-9 -- saved filter views. Inside this group, so `auth` applies; every handler then
     * derives the store and the employee from the principal and checks `SavedViewPolicy`.
     * POST and DELETE only: nothing here is a state-changing GET, which is the defect class
     * F14/F30/F31 record on this very controller's neighbours.
     */
    Route::post('saved-views', [\App\Http\Controllers\SavedViewController::class, 'store'])->name('saved-views.store');
    Route::post('saved-views/{id}/apply', [\App\Http\Controllers\SavedViewController::class, 'apply'])->name('saved-views.apply');
    Route::delete('saved-views/{id}', [\App\Http\Controllers\SavedViewController::class, 'destroy'])->name('saved-views.destroy');

    /*
     * P2-06-2. The merchant's global search.
     *
     * Inside the authenticated admin group, so it is never anonymous, and every SECTION of the
     * response is gated and tenant-scoped in the controller -- a search box is an enumeration
     * oracle otherwise. GET because it is a read; it writes nothing and has no side effects.
     */
    Route::get('merchant-search', [\App\Http\Controllers\MerchantSearchController::class, 'search'])
        ->name('merchant.search');

    /*
     * P2-06-7. The merchant marks a page as a favourite.
     *
     * POST because it changes state; see the note on the notification marks below for why a
     * state-changing GET is not used here either. No permission middleware: the authorisation is
     * per PAGE inside the handler, since an employee who may open Products and not Orders must be
     * able to favourite the first and be refused the second.
     *
     * `merchant-favourite-page`, matching the `merchant-` prefix on this phase's other new
     * routes -- `RouteShadowingTest` compares DECLARED strings across `routes/`, so a new name has
     * to be unique in the files and not merely at runtime.
     */
    Route::post('merchant-favourite-page', [\App\Http\Controllers\MerchantPageShortcutController::class, 'toggle'])
        ->name('merchant.pages.favourite');

    /*
     * P02-G5. ONE WORKSPACE UI PREFERENCE, FOR THE CALLER'S OWN SESSION.
     *
     * No permission middleware, deliberately, and the controller's class note says why: the value
     * is the caller's own UI choice, stored in the caller's own session, disclosing nothing and
     * affecting no other principal. The `auth` middleware on this group is the whole gate.
     *
     * Declared beside the favourites toggle because it is the same shape of endpoint -- a POST
     * carrying one closed-vocabulary name, with the principal and the store taken from the session
     * and never from the request.
     */
    Route::post('workspace-preference', [\App\Http\Controllers\MerchantWorkspacePreferenceController::class, 'store'])
        ->name('merchant.workspace.preference');

    /*
     * P2-06-3. The merchant's notifications on the web, against the SAME `store_notifications`
     * rows the shipped Flutter app already reads through `api/admin/notification`. No schema
     * change, and that API is untouched -- see MerchantNotificationController's class note on
     * why its `count` cannot be corrected from here.
     *
     * The two marks are POST, because they change state. A state-changing GET is reachable from
     * a third-party `<img>` and by link prefetching, which is F12 and F14 on this phase's
     * ledger; it is not repeated.
     *
     * No permission middleware: authorisation is BY NOTIFICATION TYPE inside the handler, since
     * a merchant who may read order notifications and not customer ones must get the first and
     * not the second rather than a 403 for the whole bell.
     */
    /*
     * `merchant-notifications`, NOT `notifications`.
     *
     * `routes/api.php:347` already declares `Route::get('notifications', ...)` for the delivery
     * boy's own feed. At RUNTIME the two do not collide -- that one sits inside
     * `Route::prefix('admin')` and registers as `api/admin/notifications` -- but
     * `RouteShadowingTest` compares the DECLARED strings in the route files, and it is right to:
     * "only the later declaration survives registration, with no error" is how an authenticated
     * `order-view/{id}` once lost its slot to an unauthenticated copy. Two identical `get
     * notifications` lines in `routes/` is a hazard whether or not today's prefixes happen to
     * separate them, and the `merchant-` prefix matches `merchant-search` on this phase's other
     * new route. Found by that guard, not by review.
     */
    Route::get('merchant-notifications', [\App\Http\Controllers\MerchantNotificationController::class, 'index'])
        ->name('merchant.notifications');
    Route::get('merchant-notifications/feed', [\App\Http\Controllers\MerchantNotificationController::class, 'feed'])
        ->name('merchant.notifications.feed');
    Route::post('merchant-notifications/{id}/read', [\App\Http\Controllers\MerchantNotificationController::class, 'markRead'])
        ->name('merchant.notifications.read');
    Route::post('merchant-notifications/read-all', [\App\Http\Controllers\MerchantNotificationController::class, 'markAllRead'])
        ->name('merchant.notifications.read-all');

    /*
     * PHASE 06 SUPPORT-002 -- «وإعلانات للويب وFlutter»: the merchant's durable list of what the
     * PLATFORM announced.
     *
     * NOT THE SAME THING AS THE NOTIFICATIONS ABOVE, and the distinction is the reason this is a
     * separate screen rather than a tab on that one. A `store_notifications` row is a TENANT's own
     * row about its own orders and customers, scoped and per-merchant. An announcement is the
     * PLATFORM talking to every tenant on it, with no `store_id` to scope by. Folding them would
     * mean one screen whose rows answer to two different isolation rules, which is how a
     * cross-tenant read gets written by somebody who reasonably assumed the other kind.
     *
     * NOT A SECOND ANNOUNCEMENT SYSTEM EITHER. CTRL-003 owns the table, the operator's writes and
     * the transient in-panel banner; this reads the same rows through
     * App\Support\Help\MerchantAnnouncements, which is also what `api/admin/announcements` calls,
     * so the web and the Flutter app cannot drift. ARCH-002 forbids a parallel engine and a second
     * table would have been one.
     *
     * `merchant-announcements`, NOT `announcements`, for the reason the block above records about
     * `merchant-notifications`: `routes/api.php` declares `announcements` inside
     * `Route::prefix('admin')`, so the two cannot collide TODAY -- and two identically-named
     * declarations in `routes/` are a hazard whether or not today's prefixes happen to separate
     * them, because CLAUDE.md records that a later declaration silently REPLACES an earlier one for
     * the same method+URI and drops its middleware with it.
     *
     * GET ONLY. A merchant cannot dismiss, delete or acknowledge a platform announcement: what the
     * platform told its merchants, and when, is the record somebody asks for after an incident, and
     * CTRL-003 offers the operator no delete for the same reason.
     */
    Route::get('merchant-announcements', [\App\Http\Controllers\MerchantAnnouncementController::class, 'index'])
        ->name('merchant.announcements');

    /*
     * PHASE 06 CTRL-003 / OWNER RULING J46 -- THE MERCHANT READS WHAT CHANGED IN THE PRODUCT.
     *
     * NOT THE SAME SCREEN AS `merchant-announcements` ABOVE, and the distinction is why this is a
     * second route rather than a tab. An ANNOUNCEMENT says what is happening to the platform: an
     * outage tonight, a window, a severity, and since J45 possibly an audience. A RELEASE NOTE says
     * what the product now does: platform-wide, dated by release rather than by window, no
     * severity and no audience at all. Folding them would put rows answering to two different
     * publication rules on one screen -- the same hazard the announcement/notification split one
     * block above records about two different ISOLATION rules.
     *
     * NO AUDIENCE, AND UNDER J47 THAT IS A DECISION RATHER THAN AN OMISSION. A release note shown
     * to some merchants and not others tells its recipients that a feature exists for a subset,
     * which is internal operational targeting leaking through a publication channel. A merchant who
     * does not have a feature is told about it by `my-features`, in terms of their own account.
     *
     * GET ONLY. A merchant cannot dismiss, acknowledge or hide a release note, for the reason the
     * block above gives: what the platform told its merchants, and when, is the record somebody
     * asks for afterwards.
     *
     * `merchant-release-notes`, NOT `release-notes`, for the reason the two blocks above record:
     * two identically-named declarations in `routes/` are a hazard whether or not today's prefixes
     * separate them, because a later declaration silently REPLACES an earlier one for the same
     * method+URI and drops its middleware with it.
     */
    Route::get('merchant-release-notes', [\App\Http\Controllers\MerchantReleaseNotesController::class, 'index'])
        ->name('merchant.release_notes');

    /*
     * PHASE 06 CTRL-001 / OWNER RULING J47 -- WHAT THIS MERCHANT'S OWN ACCOUNT HAS.
     *
     * > J47 -- Keep internal pilot membership details private unless explicitly intended for
     * > merchant disclosure. Merchants should receive accurate explanations of their available
     * > features without exposing internal operational targeting.
     *
     * The shipped posture was "nothing merchant-facing was built", which left a merchant who
     * notices their panel differs from a neighbour's with no way to find out why and a support
     * conversation with nothing the merchant can read. This screen is the explanation; the privacy
     * is kept by what it is ALLOWED to say, and that is decided in
     * App\Support\Control\MerchantFeatureExplanations rather than in the view: a name, a
     * description and ONE OF TWO sentences, with no bucket, percentage, axis, group or target row
     * anywhere in the payload.
     *
     * THE WORDS ARE OPT-IN PER FEATURE. A flag appears here only when the operator has written
     * MERCHANT-FACING copy for it, in the four columns `2026_12_02_000300` adds -- never from
     * `label`, which is the operator's own shorthand and would disclose an internal ring's
     * existence and the reader's membership of it through a name.
     *
     * NO REQUEST INPUT AT ALL. The handler takes no arguments: no store id, no key, no filter. The
     * store comes from getCurrentStore() on the `web` guard, because a merchant who could pass a
     * store id would read another tenant's availability -- a tenant breach and the targeting
     * disclosure J47 forbids, in one request.
     *
     * `my-features`, NOT `features`: the public group earlier in this file already owns
     * `platform/features` (the official website's features page), and a bare `features` is the
     * shape most likely to be declared twice -- a later declaration of the same method+URI
     * silently REPLACES the earlier one and drops its middleware with it.
     *
     * GET ONLY. A merchant cannot opt into or out of a feature here: availability is the
     * operator's decision, and a control implying otherwise would be a worse answer than none.
     */
    Route::get('my-features', [\App\Http\Controllers\MerchantFeatureAvailabilityController::class, 'index'])
        ->name('merchant.features');

    /*
     * PHASE 06 SUPPORT-002 -- «مساعدة سياقية»: the help for the screen the merchant came from.
     *
     * The header's help control resolves the CURRENT route name to a surface key server-side and
     * links here carrying it, so a screen gains contextual help by one line in
     * ContextualHelp::routeSegments() and no view is edited at all.
     *
     * `surface` ARRIVES IN THE QUERY STRING AND IS NOT A PREDICATE OVER DATA. It selects between
     * entries of a class constant whose values are filenames in `resources/docs/`; there is no
     * tenant row in the answer and an unknown key answers with the full map and says so. The
     * handler derives its PRINCIPAL from `auth('web')` and tests `instanceof User` itself, because
     * CLAUDE.md records that a handler check behind an abort()ing middleware is invisible to an
     * HTTP test.
     *
     * NOT UNDER `platform/docs/`, deliberately. Those patterns are declared EARLIER in this file,
     * are unauthenticated, and `docs/{category}` would swallow a two-segment sibling -- the same
     * trap the operator's documentation preview route records.
     */
    Route::get('merchant-help', [\App\Http\Controllers\ContextualHelpController::class, 'index'])
        ->name('merchant.help');

    /*
     * PHASE 04 `P04-CH-01` / `CHAN-001`…`CHAN-004` — THE MERCHANT'S SALES-CHANNEL SCREENS.
     *
     * §04-G's five obligations shipped as engines (`App\Support\Channels\*`) with no reader at all:
     * a census of `app/` for those class names found two vendored inbound controllers and one
     * console command, and no route and no view. So the switches that are the MERCHANT's by the
     * plan's own wording — «قواعد ظهور ونشر وتسعير حسب القناة» and «عزل التكاملات غير الجاهزة» —
     * were settable only from a test. These five declarations are that reader.
     *
     * `merchant-sales-channels`, NOT `channels`: `routes/api.php`'s admin prefix and the
     * notification vocabulary both use the bare word, and CLAUDE.md records that a later
     * declaration silently REPLACES an earlier one for the same method+URI and drops its
     * middleware with it. The prefix also matches `merchant-announcements` and `merchant-help`
     * above, which carry the same reasoning.
     *
     * NO PERMISSION MIDDLEWARE, AND THAT IS NOT AN OMISSION. The gate is
     * `MerchantChannelAccess`, called by the handler, because CLAUDE.md records twice that a
     * handler-level check behind an `abort()`ing middleware is INVISIBLE to an HTTP test — once with
     * a `Customer` typed `super admin` reaching a real handler at HTTP 200 (`GAP-307`). The group's
     * `auth` redirects rather than aborting, so the handler's own clause is reachable and
     * `MerchantChannelScreenTest` drives it by calling the method. The resolver also has to answer
     * WHICH STORE, not only whether, and a middleware cannot hand that down.
     *
     * `{channel}` IS NOT ROUTE-MODEL-BOUND. There is no `SalesChannel` model, deliberately:
     * CLAUDE.md's model-caching census asserts the contents of `app/Models/`, and more to the point
     * route-model binding would resolve the row BEFORE any tenant predicate ran — the exact shape
     * of the S19 stock drain. The handlers take the id as a method argument (so a posted body key
     * cannot displace it, per the skill's `Request::__get` note), parse it with `filter_var`, and
     * ask `ChannelCatalogue::channelForStore()` with the resolved tenant.
     *
     * NO DESTROY. Deleting a channel would orphan or destroy the per-product rules behind it, and
     * `is_enabled` already answers "stop using this channel" without losing the merchant's work.
     * A delete that also had to decide the fate of the rules is a data question, not a button.
     */
    Route::get('merchant-sales-channels', [\App\Http\Controllers\MerchantChannelController::class, 'index'])
        ->name('merchant.channels');

    Route::post('merchant-sales-channels', [\App\Http\Controllers\MerchantChannelController::class, 'store'])
        ->name('merchant.channels.store');

    Route::put('merchant-sales-channels/{channel}', [\App\Http\Controllers\MerchantChannelController::class, 'update'])
        ->name('merchant.channels.update');

    Route::get('merchant-sales-channels/{channel}/rules', [\App\Http\Controllers\MerchantChannelController::class, 'rules'])
        ->name('merchant.channels.rules');

    Route::post('merchant-sales-channels/{channel}/rules', [\App\Http\Controllers\MerchantChannelController::class, 'saveRule'])
        ->name('merchant.channels.rules.save');

    /*
     * `P04-CH-01` OBLIGATION 2 — «مزامنة ثنائية محكومة». THE OUTBOUND TRIGGER.
     *
     * `ChannelOutboundSync::push()` had NO CALLER AT ALL until these two declarations: no route, no
     * command, no listener. Its own header reserved the question as `J292` — *"who triggers a push"*
     * — and the answer taken here is THE MERCHANT, from their own channel screen, with no scheduler
     * and no queue job, because an unattended job that rewrites a third party's catalogue on its own
     * timetable is a change a merchant cannot explain afterwards. The decision and `J291`'s (one
     * attempt, never an automatic retry) are recorded in full on `ChannelSyncRunner`.
     *
     * **BOTH ARE `POST`.** A push writes into a third party's catalogue, so a GET would be a
     * state-changing GET — reachable by a prefetch, a crawler and an `<img src>`, which is how a
     * merchant's Shopify prices would get republished by somebody else's page. `StateChangingGetInventoryTest`
     * exists for exactly this class of mistake.
     *
     * NO PERMISSION MIDDLEWARE, for the reason the group above gives: the gate is
     * `MerchantChannelAccess` called by the handler, so the clause stays reachable by an HTTP test.
     * The handlers additionally apply owner decision F206's catalogue-write clause, because a push
     * writes the merchant's price into a channel under the merchant's own credential.
     */
    Route::post('merchant-sales-channels/{channel}/sync-product', [\App\Http\Controllers\MerchantChannelController::class, 'syncProduct'])
        ->name('merchant.channels.sync.product');

    Route::post('merchant-sales-channels/{channel}/sync', [\App\Http\Controllers\MerchantChannelController::class, 'syncChannel'])
        ->name('merchant.channels.sync');

    /*
     * `CHAN-004` / §04-G OBLIGATION 4 -- EXTERNAL ORDER IMPORT.
     *
     * The GET is READ-ONLY and is the screen: which external orders were seen, what each became,
     * and which lines an import could not match. The two POSTs are the only state-changing doors,
     * for the same reason the sync pair above is POST -- bringing orders in CREATES ORDERS AND
     * DECREMENTS STOCK, so as a GET it would be reachable by a prefetch, a crawler or an `<img
     * src>`, and the consequence here is commercial records rather than a republished price.
     *
     * NO PERMISSION MIDDLEWARE, as in the group above: the gate is `MerchantChannelAccess` called
     * by the handler, so the clause stays reachable by an HTTP test rather than being answered by
     * an `abort()`ing middleware the handler never sees behind. The two POSTs additionally apply
     * owner decision F206's catalogue-write clause; the GET does not, because F206 preserves the
     * operator's READ of a merchant's catalogue in the same sentence that forbids the write, and
     * diagnosing a stuck import is that case.
     *
     * The route NAME's first dot-segment is `merchant`, which `ContextualHelp` already carries, so
     * `ContextualHelpPanelCoverageTest` needs no new help surface for these three.
     */
    Route::get('merchant-sales-channels/{channel}/imports', [\App\Http\Controllers\MerchantChannelController::class, 'imports'])
        ->name('merchant.channels.imports');

    Route::post('merchant-sales-channels/{channel}/imports', [\App\Http\Controllers\MerchantChannelController::class, 'fetchOrders'])
        ->name('merchant.channels.imports.fetch');

    Route::post('merchant-sales-channels/{channel}/imports/resolve', [\App\Http\Controllers\MerchantChannelController::class, 'resolveImportLine'])
        ->name('merchant.channels.imports.resolve');

    /*
     * P2-03-6. The product quick-preview fragment, read-only.
     *
     * Unlike the order preview, this needs NO entry in OrderDocumentAccessGuard -- that guard is
     * about order documents and arming it here would be a category error. Products are
     * authorised by the handler itself, in the same shape `show()`, `update()` and `destroy()`
     * already use (P1-INV-01). The id is raw: encryption is an encoding here, not a control.
     */
    Route::get('product-preview/{id}', [ProductController::class, 'product_preview'])
        ->name('product.preview');

    /*
     * PRICE-006. The read-only price preview and explanation, JSON.
     *
     * Same shape and same gate as `product.preview` above: authorised by the handler itself
     * (operator first, then `Manage Products`, then the product's own `store_id` against the
     * principal's current store), because `Product` carries no effective global scope and the
     * breakdown exposes a store's commercial configuration. The id is raw, for the same reason.
     */
    Route::get('product-price-explanation/{id}', [ProductController::class, 'price_explanation'])
        ->name('product.price.explanation');

    /*
     * P2-04-5. The read-only quick-preview fragment for the order side panel.
     *
     * GET, because it is a read -- and because OrderDocumentAccessGuard arms only on GET
     * (`! in_array('GET', $route->methods(), true)` returns early). Its uri is registered in
     * that guard's TARGETS map, which is what authorises it; the handler repeats the ownership
     * test as defence in depth. The id is RAW: `Crypt::encrypt()` is an encoding here, not a
     * control, because APP_KEY is in git history and unrotated (owner decision D7).
     */
    Route::get('order-preview/{id}', [OrderController::class, 'order_preview'])
        ->name('order.preview');
    // Pos Route
    // GAP-268. MEASURED: PosController defines index, create and store (plus printView /
    // cartDiscount). show / edit / update / destroy were each an HTTP 500.
    // SAAS-004: the till SALE carries the merchant-side selling guard, which enforces ONLY when the
    // owner's flag `saas.merchant_selling_gate_active` is set (default FALSE -> inert in production).
    // Same posture as `POST order` above; `index`/`create` stay open (browsing the till is not a sale).
    Route::resource('pos', PosController::class)->only(['index', 'create']);
    Route::post('pos', [PosController::class, 'store'])
        ->middleware(\App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard::class)
        ->name('pos.store');
    Route::get('product-categories', [CategoryController::class, 'getProductCategories'])->name('product.categories');
    Route::get('search-products', [ProductController::class, 'searchProducts'])->name('search.products');
    Route::get('search-products-sku', [ProductController::class, 'searchProductsSku'])->name('search.products.sku');
    Route::post('/cartdiscount', [PosController::class, 'cartDiscount'])->name('cartdiscount');
    Route::get('addToCart/{id}/{session}/{variation_id?}', [ProductController::class, 'addToCart'])->name('pos.add.to.cart');
    Route::patch('update-cart', [ProductController::class, 'updateCart']);
    Route::delete('remove-from-cart', [ProductController::class, 'removeFromCart'])->name('remove-from-cart');
    Route::get('printview/pos', [PosController::class, 'printView'])->name('pos.printview');
    // SAAS-004: the second spelling of the same till sale; same flag-gated guard as `POST pos`.
    Route::post('pos/data/store', [PosController::class, 'store'])
        ->middleware(\App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard::class)
        ->name('pos.data.store');
    Route::post('empty-cart', [ProductController::class, 'emptyCart'])->name('empty-cart');
    // POS variant Route
    Route::get('pos/product-variant/{id}/{session}', [ProductController::class, 'productVariant'])->name('pos.product.variant');
    /*
     * `GET pos/add-cart-variant/...` IS GONE TOO. P1-INV-10 (b), the recorded twin.
     *
     * S36 found this one first and only wrote it down: "routes/web.php:1100 points at
     * ProductController::addToCartVariant, which does not exist anywhere in app/ (a dead route
     * that 500s on call, not a security gap)" -- P01-SECURITY-WORK-QUEUE.md:3369-3371. No task
     * row was ever opened for it, so it was still live. S38-3b then recorded the sku_combination
     * twin above and called it "the twin of addToCartVariant recorded in S36", which is how both
     * ended up in one task. Same one-line removal, same controller, already measured: closing
     * only the newer of two identical findings is census-failure mode 4.
     *
     * Unreferenced: `route('addToCartVariant')` and the literal uri appear in no Blade template,
     * no JavaScript and no module (0 hits in resources/, public/ and packages/). That check is
     * the one that matters for a removal -- a view calling `route()` on a name that no longer
     * exists throws RouteNotFoundException and 500s the whole page, which would be worse than
     * the dead route.
     */
    Route::get('get-products-variant-quantity', [ProductController::class, 'getProductsVariantQuantity'])->name('get.products.variant.quantity');

    Route::resource('contacts', ContactController::class)->except(['store']);

    // Tag Route
    Route::resource('tag', TagController::class);

    Route::get('change-language/{lang}', [LanguageController::class, 'changeLanquage'])->name('change.language');
    Route::get('manage-language/{lang?}/{module?}', [LanguageController::class, 'manageLanguage'])->name('manage.language');
    Route::post('store-language-data/{lang?}/{module?}', [LanguageController::class, 'storeLanguageData'])->name('store.language.data');
    Route::get('create-language', [LanguageController::class, 'createLanguage'])->name('create.language');
    Route::post('store-language', [LanguageController::class, 'storeLanguage'])->name('store.language');
    Route::delete('/lang/{lang}', [LanguageController::class, 'destroyLang'])->name('lang.destroy');

    Route::post('disable-language', [LanguageController::class, 'disableLang'])->name('disablelanguage');

    Route::post('product-image-delete', [AppSettingController::class, 'image_delete'])->name('product.image.delete');
    Route::post('firebase-settings', [AppSettingController::class, 'FirebaseSettings'])->name('firebase.settings');


    // Module Install
    Route::get('modules/list', [ModuleController::class, 'index'])->name('module.index');
    Route::post('modules-enable', [ModuleController::class, 'enable'])->name('module.enable');
    Route::post('remove-modules/{module}', [ModuleController::class, 'remove'])->name('module.remove');
    Route::get('modules/add', [ModuleController::class, 'add'])->name('module.add');
    // SEC-F5. install() extracts an uploaded archive into packages/workdo.
    Route::post('install-modules', [ModuleController::class, 'install'])
        ->middleware('can:manage-platform-addons')
        ->name('module.install');

    // Product Brand
    Route::resource('product-brand', ProductBrandController::class);
    /*
     * P2-05-1. POST, NOT GET -- the route NAMES are unchanged, so every caller keeps working
     * once its `type` is corrected. These three wrote `product_brands.status`,
     * `product_brands.is_popular` and `product_labels.status` from QUERY INPUT on a GET, so an
     * `<img src>` on any page a signed-in merchant visited flipped a row with no token and no
     * click, and link prefetching reached them too. F12 and F14 on this phase's ledger are the
     * same shape; this is the third and fourth instance.
     *
     * The verb was the smaller half. The handlers had no permission check, no ownership check
     * and no tenant predicate at all, and neither model is in `config/tenancy.php`'s
     * `scoped_models` -- see the controllers' own notes.
     */
    Route::post('product-brand-status', [ProductBrandController::class, 'changeStatus'])->name('product-brand.status');
    Route::post('product-brand-popular', [ProductBrandController::class, 'changePopular'])->name('product-brand.popular');

    /*
     * PRD-006 — product collections, manual and smart, and their link to a theme.
     *
     * A RESOURCE ROUTE PLUS ONE EXTRA POST, and the extra one is POST rather than GET on purpose:
     * `placements` WRITES. Four handlers on this same page were GETs that wrote a column from
     * query input, so an `<img src>` on any page a signed-in merchant visited flipped a row with
     * no token and no click — see the note on `product-brand-status` below.
     *
     * `only(...)` and not the bare resource: there is no `show` screen, and a declared route with
     * no handler is a 500 rather than a 404.
     */
    Route::resource('product-collection', ProductCollectionController::class)
        ->only(['index', 'create', 'store', 'edit', 'update', 'destroy']);
    Route::post('product-collection/{id}/placements', [ProductCollectionController::class, 'placements'])
        ->name('product-collection.placements');

    /*
     * PRD-003 — per-product customisations (text, file, colour, and a chosen option).
     *
     * Nested under the product because a customisation has no meaning without one, and the id in
     * the path is checked against the caller's store in the handler — `Product` is registered with
     * `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the scope adds no
     * predicate and route-model binding would hand over any tenant's product.
     */
    Route::get('product/{product}/customisation', [ProductCustomisationController::class, 'index'])
        ->name('product-customisation.index');
    Route::post('product/{product}/customisation', [ProductCustomisationController::class, 'store'])
        ->name('product-customisation.store');
    Route::put('product/{product}/customisation/{id}', [ProductCustomisationController::class, 'update'])
        ->name('product-customisation.update');
    Route::delete('product/{product}/customisation/{id}', [ProductCustomisationController::class, 'destroy'])
        ->name('product-customisation.destroy');

    /*
     * PRD-005 — complementary products («منتجات مكملة»), the half of that decision that was
     * assigned to no owner decision and to no other workstream.
     *
     * Nested under the product for the same reason the customisations are: a suggestion has no
     * meaning without the product it appears on, and the id in the path is checked against the
     * caller's store IN THE HANDLER — `Product` is registered with `StoreScope` and is NOT in
     * `config/tenancy.php`'s `scoped_models`, so the scope adds no predicate and route-model
     * binding would hand over any tenant's product.
     *
     * THE TWO WRITES ARE POST AND DELETE, never GET. Four handlers on the product pages were once
     * GETs that wrote a column from query input, so an `<img src>` on any page a signed-in
     * merchant visited flipped a row with no token and no click — see the note on
     * `product-brand-status` above.
     *
     * `order` is declared BEFORE the `{complementId}` DELETE and on a different verb, so neither
     * can shadow the other: `RouteCollection` keys on method+domain+uri and a later declaration
     * for the same pair silently replaces the earlier one along with its middleware.
     */
    Route::get('product/{product}/complement', [ProductComplementController::class, 'index'])
        ->name('product-complement.index');
    Route::post('product/{product}/complement', [ProductComplementController::class, 'store'])
        ->name('product-complement.store');
    Route::post('product/{product}/complement/order', [ProductComplementController::class, 'reorder'])
        ->name('product-complement.reorder');
    Route::delete('product/{product}/complement/{complementId}', [ProductComplementController::class, 'destroy'])
        ->name('product-complement.destroy');

    /*
     * PRD-005 / OWNER DECISION `J62` — the merchant's composer for a FIXED or FLEXIBLE bundle.
     *
     * `J62` landed the definition layer, the selection limits and the pricing integration and
     * declared NO ROUTE for any of it, which is a shape no census in this repository could find:
     * `DeliveredScreenReachabilityTest` finds a delivered feature whose routes name only each
     * other, and a service layer with no routes is not something it can ask about. The entry point
     * from the product row is asserted by `ProductBundleComposerScreenTest` instead.
     *
     * Nested under the product for the same reason the customisations and complements are, and the
     * id in the path is checked against the caller's store IN THE HANDLER — `Product` is registered
     * with `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the scope adds no
     * predicate and route-model binding would hand over any tenant's product.
     *
     * THE TWO WRITES ARE POST AND DELETE, never GET — see the note on `product-brand-status`: four
     * handlers on the product pages were once GETs that wrote a column from query input, so an
     * `<img src>` on any page a signed-in merchant visited flipped a row with no token and no click.
     * There is one definition per product, so the DELETE needs no second id and cannot shadow the
     * GET: `RouteCollection` keys on method+domain+uri.
     */
    Route::get('product/{product}/bundle', [ProductBundleDefinitionController::class, 'index'])
        ->name('product-bundle.index');
    Route::post('product/{product}/bundle', [ProductBundleDefinitionController::class, 'store'])
        ->name('product-bundle.store');
    Route::delete('product/{product}/bundle', [ProductBundleDefinitionController::class, 'destroy'])
        ->name('product-bundle.destroy');

    /*
     * PRD-002 (`GAP-183`) — REUSABLE PRODUCT TEMPLATES, and the store's business type.
     *
     * NOT nested under `product/`, unlike the bundle, the complements and the customisations above:
     * a template exists BEFORE any product does and is the thing a new product is spawned FROM, so
     * hanging it off `product/{product}` would make it unreachable in the one state a merchant most
     * needs it — an empty catalogue.
     *
     * `product-template` IS ITS OWN FIRST SEGMENT and that is load-bearing twice over.
     * `ContextualHelp::surfaceForRoute()` compares the whole first dot segment of the route NAME,
     * so `product` does not claim this and the mapping is declared for it explicitly; and
     * `RouteCollection` keys on method+domain+uri, so `product-template` cannot shadow — or be
     * shadowed by — the `product` resource, whatever order they are declared in.
     *
     * THE TWO WRITES ARE POST AND DELETE, never GET — see the note on `product-brand-status` above:
     * four handlers on the product pages were once GETs that wrote a column from query input, so an
     * `<img src>` on any page a signed-in merchant visited flipped a row with no token and no click.
     * `business-type` is declared on POST and the key DELETE is on a different verb, so neither can
     * take the other's slot.
     *
     * APPLYING a template is NOT a route here. It is `product.create?template=<key>`, read by
     * `ProductController::create()` — a GET that writes nothing, so the create form is the one place
     * a product is written from and there is no second write path into `products`.
     */
    Route::get('product-template', [ProductTemplateController::class, 'index'])
        ->name('product-template.index');
    Route::post('product-template', [ProductTemplateController::class, 'store'])
        ->name('product-template.store');
    Route::post('product-template/business-type', [ProductTemplateController::class, 'businessType'])
        ->name('product-template.business-type');
    Route::delete('product-template/{key}', [ProductTemplateController::class, 'destroy'])
        ->name('product-template.destroy');

    // Product Label
    Route::resource('product-label', ProductLabelController::class);
    // P2-05-1. POST, not GET -- see the note on product-brand-status above.
    Route::post('product-label-status', [ProductLabelController::class, 'changeStatus'])->name('product-label.status');

    Route::get('newsletter/export', [NewsletterController::class, 'fileExport'])->name('newsletter.export');

    Route::resource('currency', CurrencyController::class)->except(['edit']);
    Route::get('/currency/{id}/edit', [CurrencyController::class, 'edit'])->name('currency.edit');

    /** Themes Setting Route */
    /*
     * PHASE 03 M4-2 -- OWNER DECISION 2026-11-15. ONE BOUNDARY, ALL EIGHT ROUTES, BOTH VERBS.
     *
     * Before this group existed the two verbs disagreed: the four GETs each opened with
     * `isAbleTo('Manage Themes')` while the three POSTs carried NO permission middleware and were
     * entitled by store ownership alone, so a `type`-`staff` user with no role and no permission
     * could not open the editor and COULD drive every write in it by direct POST
     * (`ThemeCustomizeWebRoutesTest.php:177-186`). `theme.file.get` had no authorization of ANY
     * kind: any authenticated verified user posted a path and got back a URL minted from the super
     * admin's storage configuration.
     *
     * `theme.editor` resolves the store through the gate -- never `getCurrentStore()`, never a
     * `{store}` parameter from the caller -- and admits the operator naming a store explicitly, the
     * verified tenant owner, or a same-tenant holder of `Manage Themes`. The controller keeps its
     * own check as `mayManageThemes()`, which asks the SAME gate this middleware does, so the two
     * cannot disagree: defence in depth, and deleting it on the strength of a middleware line is how
     * a guard goes missing when a route is later moved out of a group.
     *
     * THAT IS NOT THE OLD CHECK, and an earlier version of this comment said it was ("the
     * controller's own `isAbleTo()` checks are LEFT IN PLACE"). The four read handlers used to run
     * a bare `isAbleTo('Manage Themes')`, which refuses the platform operator (no bypass exists)
     * and the verified tenant owner (who holds no permission row). The gate admits both on
     * purpose, so a verified owner without the permission goes from a 302 to a 200 on those four
     * GETs, pinned by `ThemeEditorAuthorizationMatrixTest::test_the_owner_can_open_the_editor_
     * without_holding_the_permission`.
     */
    Route::middleware(['theme.editor'])->group(function () {
        Route::get('theme-customize', [ThemeCustomizeController::class, 'index'])->name('theme.index');
        Route::get('theme-customize/{theme}/pages', [ThemeCustomizeController::class, 'themePages'])->name('theme.pages');
        Route::get('theme-customize/{theme}/page/{slug?}/{sub_slug?}', [ThemeCustomizeController::class, 'themeCustomize'])->name('theme.customize');
        Route::post('theme-customize/{theme}/update', [ThemeCustomizeController::class, 'themeCustomizeUpdate'])->name('theme.customize.update');
        Route::post('theme-customize/file-get', [ThemeCustomizeController::class, 'imageFileGet'])->name('theme.file.get');
        Route::get('theme-customize/{theme}/pages/order/{slug?}/{sub_slug?}', [ThemeCustomizeController::class, 'changeOrder'])->name('theme.customize.order');
        Route::post('theme-customize/{theme}/order/update', [ThemeCustomizeController::class, 'updateOrder'])->name('theme.customize.update.order');
        Route::post('theme-preview/make-active', [ThemeCustomizeController::class, 'makeActiveTheme'])->name('theme-preview.make-active');

        /*
         * PHASE 03 M4-6 -- PUBLISH, ROLLBACK AND HISTORY. `ThemePublishingService` has existed
         * since M3-D with NO production caller; this is its front door, inside the same
         * `theme.editor` boundary as every other theme route.
         *
         * NO `theme-preview/` PREFIX, deliberately. `theme-preview/make-active` above already owns
         * part of it and the vendored WorkDo `ThemeCustomizer` owns `theme-preview/{theme?}/
         * change-style` and `theme-preview-content/{theme?}`. A later declaration REPLACES an
         * earlier one for the same method+URI and silently drops its middleware -- and no WorkDo
         * module loads in a test run without an `add_on_managers` row, so a collision there is
         * invisible in CI and live in production.
         */
        Route::post('theme-version/{theme}/publish', [ThemeVersionController::class, 'publish'])->name('theme.version.publish');
        Route::post('theme-version/{theme}/rollback', [ThemeVersionController::class, 'rollback'])->name('theme.version.rollback');
        Route::get('theme-version/{theme}/history', [ThemeVersionController::class, 'history'])->name('theme.version.history');
    });

    /*
     * PHASE 03 M4-5 -- THE AUTHENTICATED DRAFT PREVIEW, and the first authenticated route in this
     * codebase that renders a STOREFRONT view. It sits OUTSIDE the `theme.editor` group because its
     * rule is different by design: previewing a draft is tenant-membership work, so staff may do it,
     * while publishing stays on the management rule. `theme.draft.preview` owns that check.
     *
     * The URL carries neither a `{theme}` parameter nor a `themes` segment, and does not use the
     * `theme-preview/` prefix -- see `ThemeDraftPreview`'s docblock for what each of those three
     * would switch on. The version id carries the theme.
     *
     * IT DOES CARRY `{storeSlug}`, AND THAT IS NOT OPTIONAL. MEASURED: without it the page answers
     * 404 even though the controller returns a View, because `ViewServiceProvider`'s composer
     * resolves `$store` from `request()->route('storeSlug')` and `abort(404)`s when it is null --
     * the same composer that recomputes `$themeSettings`, one layer deeper than the settings seam
     * reaches. Naming the parameter `storeSlug` puts the request on the composer's SAFE branch
     * (`:50-51`), the one that looks the store up by slug; the dangerous branch at `:52-55` is
     * keyed on `{theme}`, which this route does not have.
     *
     * The slug is caller-supplied, so `ThemeDraftPreview` refuses unless it is the slug of the
     * store the GATE resolved. A predicate built from request input is not a tenant check.
     */
    /*
     * PHASE 03 M4-7 -- SAVING A DRAFT IS NOT A LIVE WRITE, so it sits behind the WIDER boundary.
     * Inside `theme.editor` it was unreachable for the principal it exists for: measured, staff
     * holding no permission were refused by the middleware before the handler's own membership
     * check ran. Drafts live in `theme_versions`, which no storefront path reads.
     */
    Route::middleware(['theme.draft'])->group(function () {
        Route::post('theme-version/{theme}/draft', [ThemeVersionController::class, 'saveDraft'])
            ->name('theme.version.draft');
    });

    Route::middleware(['theme.draft.preview'])->group(function () {
        Route::get('theme-draft/{storeSlug}/{version}/preview', [ThemeVersionController::class, 'preview'])
            ->whereNumber('version')
            ->name('theme.draft.preview');
    });

  // ===================================================================
  // SEC-F2 / NEW-public-mutating-routes / NEW-order-payment-status.
  //
  // THE BRACE MOVE. The `auth` group opened above used to close immediately
  // after the line above this comment, which left the whole administrative
  // order/refund block below inside the ['web'] group but OUTSIDE `auth` --
  // session middleware, no authentication. `themelanguage` adds nothing:
  // app/Http/Middleware/ThemeLanguage.php:22-38 only sets the locale.
  //
  // The worst limb was `order-payment-status`, an ANONYMOUS arbitrary write of
  // payment_status onto any order in any store
  // (OrderController::order_payment_status -- Order::find($request->order_id),
  // assign, save; no auth, no permission, no tenant scope, no validation).
  //
  // These declarations are unchanged; only the group boundary moved. The
  // genuinely public routes, and the customer-reachable order READS that are
  // pending GATE C, stay outside the group below.
  // ===================================================================
  // `store` is EXCLUDED and re-registered outside this group below. It is the
  // storefront footer subscribe form, which is anonymous by design in all three
  // shipped themes. Sweeping it inside `auth` stopped newsletter signup working
  // on every store.
  Route::resource('newsletter', NewsletterController::class)->except(['store'])->middleware('themelanguage');
  Route::get('shippinglabel/pdf/{id}', [OrderController::class, 'shippinglabel'])->name('shippinglabel.pdf');
  Route::post('order-status-change/{id}', [OrderController::class, 'order_status_change'])->name('order.status.change')->middleware('themelanguage');
  /*
   * E13 requirement D, reachable as of D-32 (identical products, quantities and prices only).
   * Deliberately alongside order-status-change and in the same group: the operation IS a cancel
   * plus a reissue, it is authorised by the same OrderPolicy::updateStatus gate, and the `{id}`
   * segment is what the handler reads -- a posted `id` would otherwise win over the URL, which
   * is measured on the sibling route above. Merchant-initiated only; the storefront and customer
   * API stay out of scope, which D-32 states explicitly.
   */
  Route::post('order-replace/{id}', [OrderController::class, 'order_replace'])->name('order.replace')->middleware('themelanguage');
  Route::post('order-payment-status', [OrderController::class, 'order_payment_status'])->name('order.payment.status')->middleware('themelanguage');
  /*
   * `J57` -- THE COLLECTION-RECORDING SURFACE, and it is HERE on purpose.
   *
   * Inside the same `auth` group as `order-payment-status`, because it is the other end of the
   * same workflow: the owner's ruling is that COD settlement needs authoritative cash-collection
   * evidence, and this is where that evidence is recorded. It is authorised by the same
   * `OrderPolicy` ability (`Manage Order`, through `recordCashCollection`), so a merchant who may
   * assert a payment may record the collection that justifies it and no wider permission is
   * introduced.
   *
   * The brace comment above this block records what being OUTSIDE this group cost
   * `order-payment-status`: an anonymous arbitrary payment_status write on any order in any store.
   * A new route for a money-adjacent write belongs inside it and nowhere else.
   */
  Route::post('cod-collection', [CodCollectionController::class, 'store'])->name('cod.collection.store')->middleware('themelanguage');
  /*
   * `P04-COD-01` -- THE RECONCILIATION READ, beside the door that writes the events it totals.
   *
   * In this `auth` group with its two neighbours because it is the same workflow and the same
   * tenant question: the screen reports one store's cash-collection events against that store's
   * cash-on-delivery orders, and the store comes from the authenticated principal. It is a GET and
   * writes nothing -- settlement stays at `order-payment-status`, behind
   * `CodSettlementRule::refusalForAssertedSettlement()`.
   *
   * `Manage Order` through `MerchantPermissions::allows()` rather than an `OrderPolicy` ability,
   * because there is no single order to authorise: the policy's methods all take one. The
   * permission is the SAME one the recording door asks, which is the rule a read surface has to
   * respect in that direction -- a reader may not be gated more tightly than the writer.
   */
  Route::get('cod-reconciliation', [CodReconciliationController::class, 'index'])->name('cod.reconciliation')->middleware('themelanguage');
  /*
   * `ORD-005` -- CORRECTING AN ORDER'S DELIVERY DATA. HERE FOR THE SAME REASON AS ITS NEIGHBOURS.
   *
   * Inside this `auth` group, beside `order-status-change` and `order-replace`, because it is the
   * same kind of operation on the same row and is authorised by the same `OrderPolicy` ability
   * (`Manage Order`, through `editDeliveryData`). The brace comment above records what being
   * OUTSIDE this group cost `order-payment-status`: an anonymous arbitrary write on any order in
   * any store.
   *
   * `{id}` IS WHAT THE HANDLER READS, and it is a segment rather than a body field for the reason
   * measured on `order-status-change`: `Request::__get` reads `all()` before the route parameters,
   * so a posted `id` wins over the URL and a POST carrying a victim's id acted on the victim.
   *
   * NOT A METHOD ON THE `order` RESOURCE, and not `edit`/`update` on it either.
   * `Ord004Ord005OrderEditContractTest` asserts that resource keeps excluding both verbs, because
   * an order edit endpoint is what `ORD-004` and `EX-006` forbid. This door writes only
   * `DeliveryDataEdit::EDITABLE`, which is why it can exist at all, and a separate controller
   * named for that one job keeps the narrowness readable from the route list.
   */
  Route::post('order-delivery-detail/{id}', [OrderDeliveryDetailController::class, 'update'])
      ->name('order.delivery.detail.update')->middleware('themelanguage');
  // GAP-268. MEASURED: OrderNoteController defined exactly `store` and `destroy`, and index /
  // create / show / edit / update were each an HTTP 500 -- which is why this list is explicit.
  //
  // `ORD-005` ADDED `update` ON 2026-12-05, and it is listed here because the HANDLER now exists:
  // `OrderNoteController::update()` lets the AUTHOR of a typed note correct its wording, behind
  // `OrderNotePolicy::update()`. The other four verbs stay off the list for GAP-268's original
  // reason. `edit` is NOT added: there is no separate edit SCREEN -- the control is on the order
  // detail page beside the note it edits, so a route that renders a form has nothing to render.
  Route::resource('order-note', OrderNoteController::class)->only(['store', 'update', 'destroy']);

  Route::post('update-order-status/{id}', [OrderController::class, 'updateStatus'])->name('order.order_status_update')->middleware('themelanguage');

  // ===================================================================
  // GATE C, limbs 2-5 -- CLOSED. These four were in
  // UnauthenticatedRouteBoundaryTest's PUBLIC_ROUTE_ALLOWLIST marked "PENDING
  // GATE C", awaiting the owner's answer on whether guest order tracking is a
  // real customer flow. The evidence answers it: it is NOT this flow.
  //
  //   1. NOT ONE of the three shipped storefront themes references any of them.
  //      `grep -rn "order.receipt\|order.order_view\|order.return\|order-receipt\|
  //      order-return\|order-view" themes/` returns NOTHING across
  //      themes/stylique, themes/greentic and themes/techzonix.
  //   2. Every caller is an ADMIN view:
  //        order.receipt      resources/views/order/view.blade.php:31 (the admin
  //                           order screen that order_view itself renders)
  //        order.order_view   resources/views/order/action.blade.php:13,
  //                           resources/views/order/grid.blade.php:154,
  //                           packages/workdo/PreOrder/.../preorder/action.blade.php:19
  //        order.return       resources/views/order/view.blade.php:635 (admin AJAX)
  //        order.return.request
  //                           resources/views/order/index.blade.php:56,
  //                           resources/views/order/grid.blade.php:215,
  //                           packages/workdo/AuctionProduct/.../auctionorder/index.blade.php:37,
  //                           packages/workdo/PreOrder/.../preorder/index.blade.php:37
  //   3. The customer-facing order flow is a SEPARATE set of routes in
  //      routes/customer.php -- order.track:63, track.order:72,
  //      customer.order:208, order.return.list:193, order.refund:210,
  //      order.refund.request:211 -- served by AccountProfileController and
  //      rendering `front_end.sections.order_view`
  //      (AccountProfileController.php:831), not `order.*`. So guest/customer
  //      order tracking is not served by these routes at all and nothing
  //      storefront-facing breaks.
  //
  // WHAT WAS ACTUALLY OPEN, and it is worse than two unguarded reads:
  //
  //   order.return.request  POST, ANONYMOUS, arbitrary write.
  //                         OrderController::order_return_request:451 does
  //                         `Order::find($request->id)` -- no auth, no
  //                         permission, no tenant predicate -- then on
  //                         status==2 walks product_json and does
  //                         `$product->product_stock += ...; $product->save()`
  //                         on ANY store's products (:460-471), then writes
  //                         return_price and return_status onto that order
  //                         (:474-476). An anonymous caller could inflate any
  //                         merchant's stock and mark any order returned.
  //   order.return          POST, ANONYMOUS, arbitrary write. Reaches
  //                         Order::product_return (app/Models/Order.php:637),
  //                         which does `Order::find($order_id)` and then
  //                         increments Product::product_stock /
  //                         ProductVariant::stock and re-saves product_json on
  //                         ANY store's order. It also dereferences
  //                         `$Order->delivered_status` with no null check, so an
  //                         unknown id is a 500.
  //   order.order_view      GET, ANONYMOUS, full read. OrderController::show:276
  //                         has NO auth and NO permission check whatsoever --
  //                         it decrypts the id and renders the ADMIN blade
  //                         order.order_show with the complete order detail.
  //   order.receipt         GET, ANONYMOUS, full read. order_receipt:416 is the
  //                         same shape: decrypt, Order::order_detail, render.
  //
  // This is the same class as `order-payment-status` above, which was already
  // closed for exactly this reason. Crypt::decrypt() of the id is NOT an
  // authorization control: it is an encoding, it is keyed by the one shared
  // APP_KEY, and an id that leaks once (a link, a referrer, a browser history,
  // a shared screenshot) stays valid forever.
  //
  // Each keeps `themelanguage`, so the only change to their effective
  // middleware is the addition of auth/xss/setlocate/verified -- the same set
  // their siblings order.status.change and order.payment.status directly above
  // already carry.
  //
  // IF the owner later decides guest order tracking IS wanted, the READS
  // (order.receipt, order.order_view) are the two candidates, and the right
  // home is routes/customer.php behind Laravel's `signed` middleware, so the
  // link itself carries a verifiable grant. The two WRITES must not go back
  // outside auth under any decision: they are merchant return-approval
  // actions, as their own response strings say -- "Return request approve
  // successfully" / "Return request reject successfully"
  // (OrderController.php:484-487).
  // ===================================================================
  Route::post('order-return', [OrderController::class, 'order_return'])->name('order.return')->middleware('themelanguage');
  Route::get('orders/order_view/{id}', [OrderController::class, 'show'])->name('order.order_view')->middleware('themelanguage');
  Route::get('order-receipt/{id}', [OrderController::class, 'order_receipt'])->name('order.receipt')->middleware('themelanguage');
  /*
   * ORD-008 (GAP-185) — THE THIRD SIBLING ORDER DOCUMENT, declared beside the second on purpose.
   *
   * The master plan's 04-C clause is "Picking وPacking والباركود والملصقات والفواتير": the label
   * (`shippinglabel/pdf/{id}`, in this same group above) and the invoice (`order-receipt/{id}`,
   * the line above) were already here; this is the picking and packing one. Same group, same
   * `themelanguage` middleware, same `Crypt::encrypt($order->id)` segment, same handler shape —
   * so a reader sees three siblings rather than two and an oddity.
   *
   * ITS OWNERSHIP RULE IS NOT IMPLIED BY THE RESEMBLANCE. `OrderDocumentAccessGuard::TARGETS` is
   * keyed on the URI, so this route is guarded only because it was added to that map in the same
   * change — the property that map's own P2-04-5 note exists to preserve. The handler decrypts the
   * segment and derives the order exactly as `order_receipt()` does and asks no ownership question
   * of its own; `OrderPackingListScreenTest` drives the owning merchant, another store's order
   * (403, which only the guard produces) and a missing row (302, which only the handler does).
   */
  Route::get('order-packing-list/{id}', [OrderController::class, 'order_packing_list'])->name('order.packing_list')->middleware('themelanguage');
  /*
   * ORD-008 (GAP-185) — THE FOURTH SIBLING, AND THE ONLY ONE THAT IS NOT PER ORDER.
   *
   * The three documents above each describe ONE order. A warehouse picks a WAVE, so this one takes
   * `?orders[]=…` and prints one line per SKU with the total units across the wave. Measured absent
   * before this change: no pick-list, picklist or batch-picking surface anywhere in `app/`,
   * `resources/views/` or `routes/`.
   *
   * ITS OWNERSHIP RULE IS NOT `OrderDocumentAccessGuard`'S, AND THE DIFFERENCE IS THE REASON THE
   * HANDLER LIVES SOMEWHERE ELSE. That map is keyed on a URI carrying one `{id}` and resolves one
   * order; a wave names many and carries no id segment at all, so there is nothing for the map to
   * key on and no earlier decision for the handler to lean on. `OrderPickListController::index()`
   * therefore asks the question itself, operator-first, and filters the caller's ids against the
   * PRINCIPAL's store — never against a request value. `Ord008PickListDoorTest` keys every refusal
   * on its message, because a 302 from a gate and a 302 from an empty wave are the same status and
   * opposite facts.
   *
   * It is in no `OrderController@` census because it is not an `OrderController` action — the same
   * reason `OrderShipmentController` is its own class.
   */
  Route::get('order-pick-list', [\App\Http\Controllers\OrderPickListController::class, 'index'])->name('order.pick_list')->middleware('themelanguage');
  Route::post('order-return-request', [OrderController::class, 'order_return_request'])->name('order.return.request')->middleware('themelanguage');

  /*
   * RET-002 (the plan's 04-F: "فحص حالة المنتج قبل إعادته للبيع") — the door that records the
   * inspected condition of ONE returned line. `App\Services\ReturnInspection::blocksRestock()` is
   * what reads it, from all three restock doors.
   *
   * Declared beside `order.return.request` on purpose: same group, same `themelanguage`
   * middleware, same handler shape, and the SAME ability — `OrderPolicy::updateStatus`, checked
   * inside the handler, operator-first. It invents no permission.
   *
   * ITS OWNERSHIP RULE IS NOT IMPLIED BY THE RESEMBLANCE, which is the property the
   * `order.packing_list` note above this block exists to preserve. The handler resolves the order
   * with `Order::find()`, authorises it, and then takes the store from `$order->store_id` — never
   * from request input, which would only compare the caller's own two values.
   * `ReturnConditionInspectionDoorTest` drives the owning merchant, another store's merchant, an
   * unrecognised verdict, a product that is not on the order, and a missing order.
   */
  Route::post('order-return-inspection', [OrderController::class, 'order_return_inspection'])->name('order.return.inspection')->middleware('themelanguage');

  /*
   * `RET-002` — AND THE READ THAT THE DOOR ABOVE HAD NO SURFACE FOR: THE RETURNS TO INSPECT.
   *
   * The POST above shipped the door and the gate. Until this route the only control that posts to it
   * was on `order/refund_details.blade.php`, so **inspecting a returned item was reachable only
   * through a refund request** — and the order list cannot stand in for the worklist either:
   * `OrderDataTable::applyFilters()` narrows the return dimension on `return_status = 1` alone, so an
   * APPROVED return (`2`) is not reachable from it at all. For a store with
   * `RefundPolicy::REQUIRE_INSPECTION` on, each uninspected line is stock the merchant is holding
   * and cannot sell. `App\Support\Orders\ReturnInspectionQueue`'s header carries all three
   * measurements.
   *
   * A READ, AND IT ADDS NO WRITER. Every per-line control posts to `order.return.inspection` above —
   * the same route, the same `OrderPolicy::updateStatus` check inside the same handler, the same
   * verdict vocabulary. `order.shipment.queue` took the same posture, as did `order_kanban_view`
   * before it (*"it creates NO update path"*).
   *
   * **NO `{id}` SEGMENT AND NO STORE PARAMETER**, and unlike the parcel doors there is no id in the
   * URL to protect: the store comes from `OperatorStoreSelection::reportStoreId()` and the only thing
   * read from the request is the `ss_return_state` filter, which the service narrows to its own
   * vocabulary. The door it offers controls for reads its ids from the BODY and has no route
   * parameter of its own, so the `P1-ORD-04` shadowing hazard has nothing to shadow there;
   * `OrderReturnQueueController`'s header records why that door is reused exactly as it stands.
   *
   * **IT CARRIES A SIDEBAR ENTRY IN THE SAME CHANGE** (`CompanyMenuListener`, `Manage Order`, order
   * 5), because this is a screen of its own and `DeliveredScreenReachabilityTest` asks about exactly
   * that. `Ret002ReturnInspectionQueueTest` asserts the entry and the route name together.
   *
   * NOT ON `OrderController`: `Feature\Merchant\OrderActionPermissionCensusTest` enumerates every
   * `OrderController@` route and fails for one that is neither censused nor declared guarded
   * elsewhere, and `OrderShipmentController` and `OrderPickListController` are the precedent.
   */
  Route::get('order-return-queue', [\App\Http\Controllers\OrderReturnQueueController::class, 'index'])
      ->name('order.return.queue')->middleware('themelanguage');

  /*
   * `RET-003` / `RET-004` (the plan's 04-F) — RECORD AN EXCHANGE AGAINST A DELIVERED ORDER, under
   * the owner's `J41` of 2026-12-02.
   *
   * Declared beside `order.return.inspection` on purpose: same group, same `themelanguage`
   * middleware, same handler shape, and the SAME ability — `OrderPolicy::updateStatus`, checked
   * inside the handler and again inside `App\Services\OrderExchange`, operator-first. It invents no
   * permission, because an exchange against a delivered order is a change to that order's
   * commercial state and a new permission name would be a row no role holds.
   *
   * ITS OWNERSHIP RULE IS NOT IMPLIED BY THE RESEMBLANCE, which is the property the two notes above
   * exist to preserve. `Order::find()` has no tenant predicate — `Order` is absent from
   * `config/tenancy.php`'s `scoped_models` — so the policy is the ownership question, and the
   * service then takes the store from `$order->store_id` and validates the REPLACEMENT product
   * against it. A `store_id` from the request would only compare the caller's own two values.
   *
   * IT WRITES NO COLUMN OF `orders`: *"Do not reopen the delivered order"* is the ruling's second
   * clause, and `J41OrderExchangeTest::test_the_delivered_order_is_not_reopened_or_modified_at_all`
   * compares the whole row before and after.
   */
  Route::post('order-exchange', [OrderController::class, 'order_exchange'])->name('order.exchange')->middleware('themelanguage');

  /*
   * `J330` — ASK THE CUSTOMER FOR AN EXCHANGE DIFFERENCE, OR WITHDRAW THE ASK. Owner ruling,
   * 2026-12-05: *"Build the actual collection rail for legitimate exchanges where the customer owes
   * a difference ... Provide an explicit payment request and customer acceptance flow."*
   *
   * Declared beside `order.exchange` on purpose: same group, same `themelanguage` middleware, same
   * handler shape, and the SAME ability — `OrderPolicy::updateStatus`, checked inside the handler
   * and again inside `App\Services\ExchangeDifferenceCollection`, operator-first. It invents no
   * permission, because asking a customer for money owed on an order is a change to that order's
   * commercial state and a new permission name would be a row no role holds.
   *
   * ITS OWNERSHIP RULE IS NOT IMPLIED BY THE RESEMBLANCE, which is the property the notes above
   * exist to preserve. `Order::find()` has no tenant predicate — `Order` is absent from
   * `config/tenancy.php`'s `scoped_models` — so the policy IS the ownership question, and the
   * service then takes the store and the customer from the ORDER row and validates the
   * caller-supplied exchange id against BOTH that store and that order. A `store_id` from the
   * request would only compare the caller's own two values.
   *
   * IT WRITES NO COLUMN OF `orders` AND NO MONEY FIGURE ANYWHERE: the amount and the currency are
   * read off the exchange row, and `order_exchanges` is touched only by a provider's own confirmed
   * settlement, through `OrderExchange::settleCollectionFrom()`.
   */
  Route::post('order-exchange-collection', [OrderController::class, 'order_exchange_collection'])->name('order.exchange.collection')->middleware('themelanguage');

  /*
   * ORD-008 (GAP-185) — THE DOOR THAT MOVES AN ORDER THROUGH THE PICKED AND PACKED STAGES.
   *
   * The plan's 04-C clause is «Picking وPacking والباركود والملصقات والفواتير», and four of its five
   * nouns were already here: the label, the invoice and the picking/packing DOCUMENT are the three
   * GET routes a few lines above, and the barcode is a module. This is the fifth — the WORKFLOW —
   * approved by the owner on 2026-11-29 as an additive representation rather than two new
   * `delivered_status` values. `App\Support\Orders\FulfilmentStage`'s header carries the
   * measurement of why the column could not take them.
   *
   * Declared beside `order.return.inspection` on purpose: same group, same `themelanguage`
   * middleware, same handler shape, and the SAME ability — `OrderPolicy::updateStatus`, checked
   * inside the handler, operator-first. It invents no permission.
   *
   * ITS OWNERSHIP RULE IS NOT IMPLIED BY THE RESEMBLANCE, which is the property the two notes above
   * exist to preserve. The handler resolves the order with `Order::find()` — which has no tenant
   * predicate, because `Order` is not in `config/tenancy.php`'s `scoped_models` — authorises it, and
   * only then takes the store from `$order->store_id`, never from request input.
   * `Ord008FulfilmentStageDoorTest` drives the owning merchant, another store's merchant in both
   * directions, a staff member holding nothing, the platform operator, each of the four transition
   * refusals keyed on its own sentence, and a missing order.
   *
   * No GET route: the stage is read and written on the order detail screen, which is where a human
   * finds it, so there is no screen of its own for `DeliveredScreenReachabilityTest` to ask about.
   */
  Route::post('order-fulfilment-stage', [OrderController::class, 'order_fulfilment_stage'])->name('order.fulfilment.stage')->middleware('themelanguage');

  /*
   * `INV-008` — THE MERCHANT'S DISPATCH DOOR. Owner ruling 2026-12-05: *"Approve implementing
   * proper recorded shipments with an independent shipment data model. [...] Complete the intended
   * merchant-facing workflow"*.
   *
   * TWO WRITES AND, SINCE 2026-12-06, ONE GET — and the reason the GET was absent is kept because it
   * is still true of the screen it was about. *One order's* parcels are listed and recorded on the
   * order detail screen, which is where a human finds them, so there is no PER-ORDER screen of its
   * own for `DeliveredScreenReachabilityTest` to ask about — a second place to go for one fact about
   * the order in front of you is what that test records the cost of. The GET added below answers a
   * different question (*which of my parcels are waiting to go out*), which belongs to no order; see
   * its own note.
   *
   * **THE ORDER ID IS A ROUTE SEGMENT ON BOTH**, because `Request::__get` reads `all()` before the
   * route parameters, so a posted `id` would win over the URL — measured on `order-status-change`,
   * where a POST carrying a victim's id acted on the victim (`P1-ORD-04`).
   *
   * NOT ON `OrderController`, for two reasons: `Ord004Ord005OrderEditContractTest` asserts that
   * controller declares no `edit`/`update` and that its resource keeps excluding both verbs, and
   * `Feature\Merchant\OrderActionPermissionCensusTest` enumerates every `OrderController@` route and
   * fails for one that is neither censused nor declared guarded elsewhere. `ORD-005`'s
   * `order-delivery-detail/{id}` is the precedent in both respects.
   *
   * Authorization is `OrderPolicy::updateStatus` INSIDE each handler — the same ability as the status
   * door and the stage door, because a new permission name would be one `Utility::addNewData()` does
   * not seed and therefore one nobody holds.
   */
  /*
   * AND THE GET THAT THE NOTE ABOVE SAID THERE WAS NONE OF — THE DISPATCH QUEUE, added 2026-12-06.
   *
   * THE NOTE IS CORRECTED RATHER THAN DELETED, because its reasoning was right about the screen it
   * was reasoning about and wrong only as a general claim. *"The parcels are listed and recorded on
   * the order detail screen, which is where a human finds them"* holds for ONE ORDER's parcels, and
   * a second place to go for a fact about the order in front of you is what
   * `DeliveredScreenReachabilityTest` records the cost of. It does not hold for the OTHER question a
   * merchant asks every morning — *which parcels of mine are waiting to go out* — which is not about
   * an order in front of them and has no home on an order screen. The shipment table's own migration
   * had already named that reader: `index(['store_id', 'state'])` is declared there as *"THE DISPATCH
   * BOARD'S QUERY [...] which the merchant list screen pages"*, and until this route nothing paged it.
   *
   * A READ, AND IT ADDS NO WRITER. The per-row controls post to `order.shipment.state` below — the
   * same route, the same `OrderPolicy::updateStatus` check inside the handler, the same state
   * machine. The order board took the same posture (`order_kanban_view`: *"it creates NO update
   * path"*).
   *
   * **IT CARRIES A SIDEBAR ENTRY IN THE SAME CHANGE** (`CompanyMenuListener`, `Manage Order`, order
   * 4), because this one IS a screen of its own and `DeliveredScreenReachabilityTest` asks about
   * exactly that. `Inv008DispatchQueueTest` asserts the entry and the route name together.
   *
   * NO `{id}` SEGMENT and no store parameter: the store comes from
   * `OperatorStoreSelection::reportStoreId()` and the only thing read from the request is the
   * `ss_shipment_state` filter, which the service narrows to its own vocabulary.
   */
  Route::get('order-shipments', [OrderShipmentController::class, 'index'])
      ->name('order.shipment.queue')->middleware('themelanguage');

  Route::post('order-shipment/{id}', [OrderShipmentController::class, 'store'])
      ->name('order.shipment.store')->middleware('themelanguage');
  Route::post('order-shipment/{id}/state/{shipment}', [OrderShipmentController::class, 'transition'])
      ->name('order.shipment.state')->middleware('themelanguage');

  Route::post('update-refund-status', [OrderRefundController::class, 'updateRefundStatus'])->name('update-refund-status')->middleware('themelanguage');
  Route::post('cancel-refund-status', [OrderRefundController::class, 'CancelRefundStatus'])->name('cancel.refund.status')->middleware('themelanguage');
  Route::post('refund-stock', [OrderRefundController::class, 'RefundStock'])->name('refund.stock')->middleware('themelanguage');
  Route::post('/update-final-price/{id}', [OrderRefundController::class, 'updateFinalPrice'])->name('updateFinalPrice')->middleware('themelanguage');
  Route::post('/refund-amount/{id}', [OrderRefundController::class, 'RefundAmonut'])->name('refund.amount')->middleware('themelanguage');

  // GAP-268. MEASURED: OrderRefundController defines index and show (plus updateStatus /
  // CancelRefundStatus / RefundStock / RefundAmonut). create / store / edit / update / destroy
  // were each an HTTP 500.
  // GAP-268 follow-up. DELIBERATELY NOT `->whereNumber()`, unlike the three import resources.
  // Withdrawing `create` unshadowed `show` here too, so `GET refund-request/create` now binds
  // `{refund_request} = 'create'` and reaches `@show`, where `Crypt::decrypt('create')` throws
  // and `catch (\Throwable $th)` redirects back with an error. That is not a 404 -- and the
  // obvious tidy-up is a LIVE REGRESSION: this id is an ENCRYPTED BLOB, not a number
  // (`route('refund-request.show', Crypt::encrypt($refund_request->order_id))`,
  // resources/views/order/refund-action.blade.php:2), so a numeric constraint would 404 every
  // real refund link to tidy a URL nothing requests. Pinned as-is by
  // tests/Unit/Routing/ResourceWithdrawalDoesNotRedirectTrafficTest.
  Route::resource('refund-request', OrderRefundController::class)
      ->only(['index', 'show'])
      ->middleware('themelanguage');
  Route::post('refund-settings', [OrderRefundController::class, 'updateStatus'])->name('refund.settings')->middleware('themelanguage');

  /*
   * `P04-RET-02` -- THE PER-STORE RETURN WINDOW. Owner Decision 10, 2026-12-05.
   *
   * A SEPARATE DOOR FROM `refund.settings` ABOVE, although both save the same panel. That handler
   * loops over every posted name and writes each into `order_refund_settings.is_active`, a
   * boolean-ish column for a switch; a window is a NUMBER OF DAYS in `settings`. Routing it through
   * a boolean writer would store `14` where every reader expects on/off and leave the window
   * unreadable. `App\Http\Controllers\ReturnPolicySettingController` carries the full argument.
   *
   * Same gate as its neighbour (`StoreSettingsAccess::permits()`, which asks the OPERATOR limb
   * first), same `themelanguage` middleware, same group -- so it inherits exactly the
   * authentication and tenancy this block already establishes and reads no `store_id` from the
   * request.
   */
  Route::post('return-window-settings', [\App\Http\Controllers\ReturnPolicySettingController::class, 'update'])->name('return.window.settings')->middleware('themelanguage');

  /*
   * `J334` — THE CORRECTION PATH THAT REPLACES DELETING A REFUND RECORD. Owner ruling, 2026-12-03.
   *
   * Ordinary deletion of a financial refund record is prohibited for merchants, staff and platform
   * operators (`BulkDeleteTenantGuard::FINANCIAL_RECORDS`); the ruling asks for *"a restricted,
   * audited correction mechanism that annotates or corrects through explicit compensating events
   * rather than deleting evidence"* in its place. This is that door. It appends one `audit_logs`
   * row and changes nothing on the record, so the record stays visible to the duplicate-payment
   * check — which is the owner's explicit constraint.
   *
   * `{id}` IS THE REFUND RECORD and the handler takes it as a METHOD ARGUMENT, so it reads the
   * route parameter and a posted `id` key cannot redirect it. Deliberately NOT `->whereNumber()`:
   * `findRefundInCurrentStore()` already parses with `FILTER_VALIDATE_INT` and answers 404 for
   * anything else, which keeps the refusal in one place and shaped like its siblings'.
   *
   * No `destroy` route is added here or anywhere, and none may be: the prohibition is the point.
   */
  Route::post('refund-correction/{id}', [OrderRefundController::class, 'recordCorrection'])
      ->name('refund.correction')
      ->middleware('themelanguage');

  Route::post('product-page-setting', [AppSettingController::class, 'product_page_setting'])->name('product.page.setting');

  /*
   |--------------------------------------------------------------------------
   | GAP-194 / KYC-001 … KYC-003 — verification of individuals and companies
   |--------------------------------------------------------------------------
   |
   | Phase 06 section 06-C, التوثيق والامتثال. Three approved sentences: verify individuals and
   | companies; manage PRIVATE documents, reviews, renewal and ACCESS LOGS; keep Store Syria's own
   | verification SEPARATE from payment-provider and government-licence verification.
   |
   | TWO SIDES, TWO GATES, AND THEY ARE DELIBERATELY NOT THE SAME GATE.
   |
   |   the merchant's own five routes   carry the group's `auth` and NOTHING ELSE at the route, and
   |                                    each handler asks `KycAccess::permitsOwnDocuments()` with a
   |                                    store it derived from the PRINCIPAL (`KycAccess::ownStore()`)
   |                                    or from the ROW. A permission name alone would be the wrong
   |                                    gate twice over: a merchant creates their own roles, so it is
   |                                    substantially self-assignable, and this feature's permission
   |                                    is deliberately NOT seeded, so a route-level `can:` would
   |                                    refuse every merchant on earth.
   |   the operator's three routes      carry `PlatformOperatorOnly` as well, because reviewing and
   |                                    seeing the cross-store queue is a platform action. A MERCHANT
   |                                    MUST NEVER APPROVE THEIR OWN IDENTITY PAPERS — that is a
   |                                    safety invariant, not a policy choice — and `KycAccess::permitsReview()`
   |                                    says the same thing inside the handler.
   |
   | THE DOWNLOAD IS A GET THAT WRITES, and that is correct here: it writes the ACCESS LOG row, which
   | is the requirement. `KycDocumentStore::readForActor()` is the only reader of the bytes and it
   | records before it returns, so there is no way to open a document without leaving a trace.
   |
   | NO DELETE ROUTE, ON PURPOSE. Retention of identity papers is an owner decision (`D-P6-46`) and a
   | destructive operation on personal data is an escalation. A replaced document is superseded.
   |
   | Inside this `auth` group so an anonymous caller is redirected to sign in by `auth`, which runs
   | first, rather than told 403; and 403 and never 401 for a signed-in principal who may not,
   | because repo B maps any 401 to a forced logout.
   */
  Route::get('verification', [\App\Http\Controllers\KycVerificationController::class, 'index'])
      ->name('kyc.index');
  Route::post('verification/documents', [\App\Http\Controllers\KycVerificationController::class, 'store'])
      ->name('kyc.documents.store');
  Route::post('verification/{record}/submit', [\App\Http\Controllers\KycVerificationController::class, 'submit'])
      ->name('kyc.submit');
  Route::get('verification/documents/{document}/download', [\App\Http\Controllers\KycVerificationController::class, 'download'])
      ->name('kyc.documents.download');
  Route::get('verification/documents/{document}/access-log', [\App\Http\Controllers\KycVerificationController::class, 'accessLog'])
      ->name('kyc.documents.access-log');

  /*
   |--------------------------------------------------------------------------
   | `SUPPORT-004` / `J30` — the merchant's support-access consent screen
   |--------------------------------------------------------------------------
   |
   | The owner answered `J30` on 2026-11-30: "Measure first, then enforce." These three routes are
   | the consent half — the page `PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md` named first under
   | *What is NOT built*. `config('support_access.enforce')` stays `false`; nothing here reads it.
   |
   | THE GROUP'S `auth` AND NOTHING ELSE AT THE ROUTE, deliberately, and for the same two reasons
   | the KYC merchant routes above carry nothing else:
   |
   |   NOT `PlatformOperatorOnly`   this is a MERCHANT screen and the operator must be REFUSED. An
   |                               operator who could consent on the merchant's behalf would be
   |                               self-authorising, which is the state `SUPPORT-004` exists to end.
   |   NOT a `can:` PERMISSION      a merchant creates their own roles, so a permission name is
   |                               substantially self-assignable; and the owner's answer names the
   |                               TENANT ROOT, which is an ownership fact rather than a permission.
   |
   | So the gate is `App\Support\SupportAccess\SupportAccessConsent::permits()`, inside the handler,
   | and `SupportAccessConsentScreenTest::test_the_routes_carry_only_the_group_auth` asserts this
   | route table rather than trusting it — because a handler-level check behind an `abort()`ing
   | middleware is invisible to an HTTP test, and the converse claim needs the same evidence.
   |
   | NO ROUTE-MODEL BINDING on `{grant}`: `SupportAccessGrant` carries no `StoreScope` (its usual
   | reader is the platform operator, for whom a scope would be wrong), so a binding would resolve
   | every tenant's grants. The handler's lookup IS the authorization.
   */
  Route::get('support-access', [\App\Http\Controllers\SupportAccessConsentController::class, 'index'])
      ->name('support-access.index');
  Route::post('support-access/{grant}/consent', [\App\Http\Controllers\SupportAccessConsentController::class, 'consent'])
      ->name('support-access.consent');
  Route::post('support-access/{grant}/revoke', [\App\Http\Controllers\SupportAccessConsentController::class, 'revoke'])
      ->name('support-access.revoke');

  /*
   | `J31`'s APPROVER LIMB -- THE REVIEW ROUTES ADMIT A DELEGATED REVIEWER, THE DELEGATION ROUTES
   | DO NOT.
   |
   | The three review routes carry `KycReviewerOnly` (operator OR a user holding
   | `Review Store Verification` AND an unrevoked `kyc_reviewers` row), because
   | `PlatformOperatorOnly` cannot un-abort and would have refused every delegate before any
   | handler ran -- making the approver half of the ruling dead code every HTTP test agreed with.
   | That middleware's docblock carries the full argument and the ratchet arithmetic.
   |
   | THE TWO DELEGATION WRITERS STAY ON `PlatformOperatorOnly`, DELIBERATELY NARROWER THAN THE
   | SCREEN THEY SIT ON: a delegate must not be able to delegate onward, which would make the
   | operator's revocation unreliable -- revoke one row and a row that row created still stands.
   | `platform/documentation/delegate` is the same asymmetry for the same reason.
   |
   | POST ONLY for both writers, and `{delegation}` is NOT route-model bound: `kyc_reviewers` has
   | no model at all (it is a raw-table repository, `KycReviewers`), so there is nothing to bind
   | and no scope to be wrong about. The handler's lookup is the authorization.
   */
  Route::get('platform/verification', [\App\Http\Controllers\KycVerificationController::class, 'queue'])
      ->middleware(\App\Http\Middleware\KycReviewerOnly::class)
      ->name('kyc.queue');
  Route::post('platform/verification/documents/{document}/decide', [\App\Http\Controllers\KycVerificationController::class, 'decideDocument'])
      ->middleware(\App\Http\Middleware\KycReviewerOnly::class)
      ->name('kyc.documents.decide');
  Route::post('platform/verification/{record}/decide', [\App\Http\Controllers\KycVerificationController::class, 'decideRecord'])
      ->middleware(\App\Http\Middleware\KycReviewerOnly::class)
      ->name('kyc.records.decide');
  Route::post('platform/verification/reviewers', [\App\Http\Controllers\KycVerificationController::class, 'delegateReviewer'])
      ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
      ->name('kyc.reviewers.delegate');
  Route::post('platform/verification/reviewers/{delegation}/revoke', [\App\Http\Controllers\KycVerificationController::class, 'revokeReviewer'])
      ->middleware(\App\Http\Middleware\PlatformOperatorOnly::class)
      ->name('kyc.reviewers.revoke');
  });
  // ^^^ the `auth` group now closes HERE, after the administrative block.

  // --- Genuinely public: these four are the PUBLIC_ROUTE_ALLOWLIST asserted by
  // --- tests/Feature/Security/UnauthenticatedRouteBoundaryTest.php.
  Route::post('contacts/{slug?}', [ContactController::class, 'store'])->name('contacts.store');
  // The storefront footer subscribe form. All three shipped themes post here
  // anonymously -- themes/stylique/views/front_end/partison/footer.blade.php:52,
  // themes/greentic/views/front_end/common/subscribe.blade.php:10 and
  // themes/techzonix/views/front_end/common/subscribe.blade.php:2, each
  // `action="{{ route('newsletter.store', $slug) }}"`.
  //
  // Declared with NO uri parameter on purpose: NewsletterController::store()
  // takes only a Request and recovers the store from the QUERY STRING
  // (NewsletterController.php:44-48 walks $request->query() and uses the first
  // key as the slug). `route('newsletter.store', $slug)` therefore renders
  // /newsletter?<slug>, which is the URL shape the themes have always posted to
  // and the shape the controller already parses. Adding a {slug?} segment here
  // would change that URL and break the controller's own slug recovery.
  Route::post('newsletter', [NewsletterController::class, 'store'])->name('newsletter.store')->middleware('themelanguage');
  Route::get('change-language-store/{lang}', [LanguageController::class, 'changeLanquageStore'])->name('change.languagestore');

  // --- GATE C: CLOSED. The five order routes that used to sit here -- the two
  // --- reads (order.receipt, order.order_view), the two writes (order.return,
  // --- order.return.request) and the duplicate order-view/{id} -- have moved
  // --- inside the administrative `auth` group above. The evidence for each,
  // --- including the route-table measurement showing that the duplicate
  // --- order-view/{id} declared HERE was shadowing the authenticated one, is
  // --- recorded at both ends. Nothing replaces them in this public block: the
  // --- customer-facing order flow lives in routes/customer.php.

  Route::get('/pay/{pay}', [PayUPaymentController::class, 'pay'])->name('payu.pay');


  Route::post('/format-price', [ProductController::class, 'formatPrice'])->name('format.price');
  require __DIR__ . '/customer.php';
});

/*
 * GAP-117 / `P03-MP-01` — THE PER-STORE XML SITEMAP.
 *
 * Declared from first-party code so the URI, the name, the throttle and the action have ONE owner;
 * see `App\Support\Storefront\StorefrontSitemapRoute`. Until this line existed the route was
 * declared only by two tests' `setUp()`, so `GET /{slug}/sitemap.xml` was a 404 in production and
 * every sitemap assertion passed against a route the application did not have — which is why the
 * census now carries an assertion that does NOT call `declare()` itself.
 *
 * AFTER the `customer.php` require, and outside the `web` group that closes on the line above.
 * Two reasons, both measured rather than assumed:
 *
 *   - ORDER. A later declaration replaces an earlier one for the same method+URI, silently
 *     dropping the earlier middleware. Nothing can take this slot: every existing two-segment
 *     storefront route has a LITERAL second segment, there is no `Route::fallback`, no
 *     two-parameter route, and no module declares `sitemap` in any module route file (grepped across every
 *     module's own routes). NOTE: that glob is deliberately written in words — spelling it
 *     with a star-slash inside a block comment CLOSES THE COMMENT, which is how the first
 *     draft of this very block produced a parse error, and is the same trap GAP-256 hit in
 *     CSS an hour earlier.
 *     So this adds a slot rather than taking one.
 *   - OUTSIDE `ActiveTheme`/`themelanguage` ON PURPOSE. `ActiveTheme` calls
 *     `visitor()->visit($store)`, so serving this from inside that group would log every crawler
 *     fetch of a machine-readable file as a shop VISIT and inflate the merchant's analytics.
 *     Neither middleware is a security control and this route renders no view, so nothing is lost.
 */
\App\Support\Storefront\StorefrontSitemapRoute::declare();

/*
 * `P03-MP-01(b)` — THE HOST ROOT'S `robots.txt`, THE PLATFORM SITEMAP INDEX AND THE OFFICIAL
 * SITE'S OWN SITEMAP.  The owner refused the close of this limb and named "tenant-aware sitemaps",
 * which selects `J113`'s option 1: a `Sitemap:` directive takes ONE absolute URL, so a shared root
 * file can only speak for many tenants through a sitemap INDEX whose members are the per-tenant
 * documents. See `App\Http\Controllers\Seo\PlatformSitemapController`.
 *
 * `robots.txt` CARRIES NO MIDDLEWARE, and that is the one decision here that is not cosmetic. A
 * crawler reads a 5xx `robots.txt` as "disallow everything" for a period, so the file that governs
 * every tenant AND the platform's own marketing site must not be able to fail with the application.
 * `withoutMiddleware('web')` also excludes `SetLocate`, which is appended to that group and whose
 * anonymous path reads the operator row; the handler then composes a constant and `url()`.
 * `PlatformSitemapIndexAndRobotsTest::test_robots_txt_runs_no_database_query` counts the queries.
 * The same spelling is already used four times at the foot of this file, so it is not a new shape.
 *
 * `public/robots.txt` IS DELETED IN THE SAME CHANGE and that is a precondition, not a tidy-up: the
 * standard `try_files` serves `public/` before the application, so the file would shadow this route
 * silently and the only symptom would be a missing `Sitemap:` directive.
 *
 * ONE SEGMENT EACH, so nothing can take these two slots: every storefront route carries a literal
 * segment after `{storeSlug?}` and there is no one-parameter route at the host root (the commented
 * `Route::get('{storeSlug?}', ...)` in `customer.php` is the one that would have conflicted).
 *
 * THE OFFICIAL SITE'S OWN SITEMAP IS **NOT** DECLARED HERE, AND THE FIRST DRAFT PUT IT HERE AND
 * MEASURED A 404. `platform/sitemap.xml` is two segments, and `StorefrontSitemapRoute`'s
 * `{storeSlug}/sitemap.xml` is declared above it and MATCHES IT with `storeSlug = 'platform'` —
 * Laravel matches in declaration order, so the storefront pattern won the request, found no store
 * with that slug and aborted 404. Probed through the real router:
 * `match('/platform/sitemap.xml')` answered `storefront.sitemap`. So it is declared inside the
 * `platform` prefix group instead, which is registered BEFORE `customer.php` is required — the
 * identical ordering that group's own header pins for `/platform/faq`, and the reason that header
 * exists.
 *
 * BOTH XML ROUTES ARE THROTTLED, for the reason `StorefrontSitemapRoute` records for the per-store
 * one: an anonymous GET that enumerates rows is a cheap amplifier, and the index enumerates every
 * store on the platform. `throttle:30,1` is far above any crawler's real sitemap rate.
 */
Route::get('robots.txt', [\App\Http\Controllers\Seo\PlatformSitemapController::class, 'robots'])
    ->withoutMiddleware('web')
    ->name(\App\Http\Controllers\Seo\PlatformSitemapController::ROBOTS_NAME);

Route::get('sitemap.xml', [\App\Http\Controllers\Seo\PlatformSitemapController::class, 'index'])
    ->middleware('throttle:30,1')
    ->name(\App\Http\Controllers\Seo\PlatformSitemapController::INDEX_NAME);



// Was registered with no middleware at all: an anonymous caller could read any
// store's Zid orders using that merchant's stored Zid credentials.
//
// P1-SEC-18 F7: `auth` alone still let ANY logged-in user -- a merchant, a merchant's staff -- read whichever connected
// store's orders they named. `zid_stores.store_id` is Zid's own store id and the row links to a Delivery Syria merchant,
// not to a StoreSyria tenant, so there is no column to write an ownership predicate against: these are operator tooling,
// referenced by no view, script or the admin app, and are limited to the platform operator (403, never 401).
Route::get('/zid/{storeId}/orders', function ($storeId) {
    return Zid::store($storeId)->get('/managers/store/orders')->json();
})->middleware(['auth', \App\Http\Middleware\PlatformOperatorOnly::class]);

Route::get('/zid/{storeId}/webhooks', function ($storeId) {
    return \App\Services\Zid::store($storeId)->get('/managers/webhooks')->json();
})->middleware(['auth', \App\Http\Middleware\PlatformOperatorOnly::class]);


Route::post('/zid/events/{v?}', function (\Illuminate\Http\Request $r) {
    // NEW-ZID-HOOK-FAILOPEN-01. This check used to read:
    //     $allowed = $r->header('X-Hook-Secret') === config('services.zid.hook_pass')
    //         || ($r->getUser() === config('services.zid.hook_user')
    //             && $r->getPassword() === config('services.zid.hook_pass'));
    //
    // Request::header() returns NULL for an absent header and Request::getUser() /
    // getPassword() return NULL for a request with no basic-auth credentials, so if
    // either configured value were ever absent -- moved to .env and the key not set,
    // a typo in the config key, config:cache run before the value was added -- the
    // comparison became `null === null`, $allowed became TRUE and this endpoint
    // accepted ANY anonymous request. It writes `zid_events` and, on an
    // `application.uninstall` payload, DELETES the caller-named store's `zid_stores`
    // row (below), so failing open here is a destructive anonymous write.
    //
    // It is latent rather than live at HEAD: config/services.php does define both
    // values today (not reproduced here). It is still wrong, because the whole point
    // of moving those literals into the environment -- which SEC-CFG-02 asks for --
    // would have silently opened the endpoint.
    //
    // Fails closed now, on both arms, and compares in constant time. Covered in both
    // directions by tests/Feature/Security/ZidWebhookSecretTest: a correct secret is
    // still accepted (header arm and basic-auth arm), and an unset secret is refused
    // instead of waved through.
    //
    // The 401 below is NOT changed to 403. This is a server-to-server webhook
    // rejection on a non-/api path; the 403-not-401 rule exists because repo B's
    // lib/network/network.dart turns any 401 from the API it calls into a forced
    // logout, and repo B is not in this worktree so no claim about its call sites is
    // made here. Flagged for the coordinator rather than changed blind.
    $configuredSecret = (string) config('services.zid.hook_pass');
    $configuredUser   = (string) config('services.zid.hook_user');

    $allowed = false;

    if ($configuredSecret !== '') {
        $headerSecret = (string) $r->header('X-Hook-Secret');

        if ($headerSecret !== '' && hash_equals($configuredSecret, $headerSecret)) {
            $allowed = true;
        }

        if (! $allowed && $configuredUser !== '') {
            $basicUser = (string) $r->getUser();
            $basicPass = (string) $r->getPassword();

            if (
                $basicUser !== '' && $basicPass !== ''
                && hash_equals($configuredUser, $basicUser)
                && hash_equals($configuredSecret, $basicPass)
            ) {
                $allowed = true;
            }
        }
    }

    if (! $allowed) {
        \Illuminate\Support\Facades\Log::warning('Zid webhook rejected 401', [
            'path'    => $r->path(),
            'headers' => array_keys($r->headers->all()),
            'body'    => \Illuminate\Support\Str::limit(json_encode($r->all(), JSON_UNESCAPED_UNICODE), 500),
        ]);
        abort(401);
    }

    $event   = $r->header('X-Zid-Event') ?? $r->input('event');
    $raw     = json_encode($r->all(), JSON_UNESCAPED_UNICODE);
    $storeId = $r->input('store_id') ?? $r->input('store.id');

    /*
     * GAP-925 -- DELIVERY-LEVEL IDEMPOTENCY. THE CLAIM AND THE ROW IT GATES COMMIT TOGETHER.
     *
     * This endpoint used to insert one `zid_events` row per HTTP DELIVERY with nothing keyed on the
     * delivery, so a provider redelivery produced a second inbox row. Harmless at the ORDER level
     * today -- `ZidProcessEvents::saveOrder()` keys on `zid_orders.zid_order_id`, which carries a
     * UNIQUE index -- and the hazard is any future event type that is NOT idempotent, which a
     * redelivery would then apply twice. Built before a second event type exists rather than after.
     *
     * WHAT IDENTIFIES A DELIVERY, AND WHAT THIS REPOSITORY DOES NOT KNOW. See
     * `App\Support\Channels\ChannelWebhookDelivery` for the whole account: NOTHING HERE ESTABLISHES
     * THAT ZID SENDS A DELIVERY IDENTIFIER. `X-Zid-Event` carries an event TYPE, the payload root
     * carries the ORDER's id (two status updates for one order share it), and the subscription this
     * application registers asks for none. So the key is read from one DECLARED header --
     * `Idempotency-Key`, whose definition IS "a retry carries the same value" -- and is NULL for
     * every Zid delivery until Zid's own header is established, which is a one-line change to that
     * constant. No header name was invented to make this look live, and the body is NEVER hashed:
     * two legitimately identical events hash the same, and deduplicating on that discards a real
     * provider event, which is worse than recording a duplicate of an idempotent one.
     *
     * A NULL key collides with nothing -- both engines permit any number of NULLs in a unique index,
     * measured on each -- so a keyless delivery is recorded exactly as it is today.
     *
     * `insertOrIgnore` AND THE UNIQUE INDEX TOGETHER, never a read-then-insert: two concurrent
     * redeliveries would both read "absent" and both proceed, which is the race
     * `ExternalOrderImport`'s header calls "the obvious reinvention". The guarantee is the engine's.
     *
     * IN ONE TRANSACTION WITH THE `zid_events` INSERT, and that is the part that makes this safe
     * rather than merely correct. Claim-then-write without one leaves a window where the claim is
     * committed and the event is not, and the retry is then answered "already handled" -- turning a
     * loud repeated failure into a SILENTLY DROPPED EVENT. That insert can fail on its own:
     * production's `zid_events` carries a `json_valid(payload)` CHECK and `json_encode` answers
     * `false` for malformed UTF-8.
     *
     * AND IT FAILS **OPEN** ON EVERY OTHER PROBLEM. The ledger's migration is development-and-test
     * only until an owner decides otherwise, so `available()` answers false where it has not run;
     * refusing there would answer 500 to every Zid delivery and record nothing at all. Both
     * directions are driven by `ZidWebhookDeliveryIdempotencyTest`.
     *
     * NOT CHANGED BY THIS SLICE: the credential gate above, and the uninstall trigger below. A
     * redelivery does return before the unlink, which is the point -- the gate must stop the WORK
     * and not only the audit row. The one residual, stated rather than hidden: if the unlink itself
     * throws after this transaction has committed, the claim stands and no retry will re-attempt it.
     * That leaves a merchant LINKED, which `NEW-ZID-UNINSTALL-SUBSTRING-01` already argues is the
     * visible and reversible direction -- "not unlinking is visible and reversible, unlinking
     * wrongly is neither".
     */
    [$deliveryKey, $deliveryKeySource] = \App\Support\Channels\ChannelWebhookDelivery::keyFrom($r);

    // The two FORENSIC columns are normalised HERE and the key is not, which is deliberate: an
    // over-long key is refused and an over-long event name is truncated. `recordable()` carries the
    // reason, and the asymmetry is asserted rather than described.
    $deliveryEvent = \App\Support\Channels\ChannelWebhookDelivery::recordable(
        $event,
        \App\Support\Channels\ChannelWebhookDelivery::MAX_EVENT_LENGTH
    );
    $deliveryStoreId = \App\Support\Channels\ChannelWebhookDelivery::recordable(
        $storeId,
        \App\Support\Channels\ChannelWebhookDelivery::MAX_STORE_ID_LENGTH
    );

    $isFirstDelivery = DB::transaction(static function () use (
        $event,
        $raw,
        $storeId,
        $deliveryKey,
        $deliveryKeySource,
        $deliveryEvent,
        $deliveryStoreId
    ): bool {
        if (\App\Support\Channels\ChannelWebhookDelivery::available()) {
            try {
                $claimed = DB::table(\App\Support\Channels\ChannelWebhookDelivery::TABLE)->insertOrIgnore([
                    'channel_code'        => \App\Support\Channels\ChannelWebhookDelivery::ZID,
                    'delivery_key'        => $deliveryKey,
                    'delivery_key_source' => $deliveryKeySource,
                    'event'               => $deliveryEvent,
                    'channel_store_id'    => $deliveryStoreId,
                    'received_at'         => now(),
                    'created_at'          => now(),
                    'updated_at'          => now(),
                ]) > 0;
            } catch (\Throwable $theDeliveryCouldNotBeClaimed) {
                // FAIL OPEN: a ledger that cannot be written must not cost us the event itself.
                \Illuminate\Support\Facades\Log::warning(
                    'Zid webhook: the delivery ledger could not be written, so this delivery was '
                    . 'recorded WITHOUT a duplicate check. See GAP-925.',
                    [
                        'event' => $event,
                        'had_delivery_key' => $deliveryKey !== null,
                        'error' => $theDeliveryCouldNotBeClaimed->getMessage(),
                    ]
                );

                $claimed = true;
            }

            if (! $claimed) {
                return false;
            }
        }

        DB::table('zid_events')->insert([
            'store_id'   => $storeId,
            'event'      => $event,
            'payload'    => $raw,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    });

    if (! $isFirstDelivery) {
        // A REDELIVERY. Answered 200 so the provider stops retrying something already handled --
        // and deliberately BEFORE the uninstall branch below, so the key gates the work too.
        return response()->json(['ok' => true]);
    }

    /*
     * NEW-ZID-UNINSTALL-SUBSTRING-01 -- THE UNLINK IS DRIVEN BY THE EVENT NAME, NOT BY A
     * SUBSTRING OF THE WHOLE BODY.
     *
     * This line used to read
     *
     *     if ($storeId && str_contains($raw . ' ' . $event, 'application.uninstall')) {
     *
     * where `$raw` is `json_encode($r->all())` -- THE ENTIRE REQUEST BODY. So the DELETE on the
     * next line fired on any authenticated webhook whose body merely CONTAINED that string
     * anywhere, in any field, at any depth.
     *
     * MEASURED, not reasoned about. An ordinary order webhook with the correct secret:
     *
     *     {"store_id":"7654321","event":"order.create",
     *      "order":{"items":[{"name":"Guide to application.uninstall webhooks (paperback)"}]}}
     *
     * returned HTTP 200, recorded `event = "order.create"` in `zid_events`, and LEFT ZERO ROWS in
     * `zid_stores`. The merchant's OAuth credentials were destroyed by a product name -- and the
     * audit row this handler had just written said the event was `order.create`, so nothing in the
     * system would have explained why they were unlinked. Product names, order notes and addresses
     * are merchant- and shopper-controlled content that Zid relays verbatim, which makes this
     * remotely triggerable by content, not by a request anyone had to craft. And
     * 2026_11_02_001300_create_zid_stores_table.php's own down() records that the row "cannot be
     * reconstructed without re-authorising", so the loss is not recoverable from this side.
     *
     * It was invisible until 2026-11-02 because `zid_stores` was declared by no migration, so no
     * environment built from this repository had a row to delete. GATE F is what made it
     * observable -- the direction nobody watches: behaviour that depended on a table being ABSENT.
     *
     * WHY THIS SHAPE, AND WHAT IS DELIBERATELY NOT DECIDED HERE. The condition now reads the event
     * name THIS HANDLER ITSELF RESOLVED one screen up -- the same value it writes to
     * `zid_events.event` -- so the handler can no longer record one thing and do another.
     * `str_contains` is kept ON THE EVENT NAME rather than tightened to `===`, so a prefixed or
     * versioned spelling still matches and the only requests whose behaviour changes are the ones
     * where the string appears OUTSIDE the event name, which is exactly the defect.
     *
     * The open question is factual and is NOT guessed at: whether Zid's uninstall callback carries
     * its event name in `X-Zid-Event` or in a top-level `event` key, which is where this handler
     * looks. If it carries it somewhere else, an uninstall now goes UNPROCESSED -- so that case is
     * LOGGED rather than dropped in silence, and the two failure modes are deliberately asymmetric:
     * not unlinking is visible and reversible, unlinking wrongly is neither.
     */
    $resolvedEvent = (string) ($event ?? '');
    $isUninstall = $resolvedEvent !== '' && str_contains($resolvedEvent, 'application.uninstall');

    /*
     * THE WARNING MATCHES CASE-INSENSITIVELY AND THE ACTION DOES NOT, on purpose.
     *
     * Both used to be case-sensitive, which left the safety net exactly as brittle as the thing it
     * guards: an uninstall spelled `Application.Uninstall` would be neither acted on NOR logged,
     * and the whole asymmetry argument above rests on the logging. Widening the WARNING costs
     * nothing and can only make a missed uninstall visible; widening the ACTION would decide,
     * without evidence, that another spelling should destroy a merchant's credentials. So the net
     * is deliberately wider than the trigger. Raised by independent review.
     *
     * ALSO WORTH KNOWING, AND NOT CHANGED: the truthiness test in `if ($storeId && $isUninstall)`
     * below is what stops a numeric `store_id` of 0 becoming a MASS DELETE. `zid_stores.store_id`
     * is varchar(255), and MySQL coerces a varchar column to DOUBLE for a numeric binding, so
     * `where('store_id', 0)` would match every row whose id is non-numeric. Both `0` and `"0"` are
     * falsy, so the guard holds -- but it was written to skip a MISSING id, not to block coercion,
     * and SQLite cannot show the hazard. Do not "tidy" it to `$storeId !== null`.
     */
    if (! $isUninstall && str_contains(strtolower((string) $raw), 'application.uninstall')) {
        \Illuminate\Support\Facades\Log::warning(
            'Zid webhook: "application.uninstall" appears in the body but NOT in the resolved '
            . 'event name, so the store was NOT unlinked. If this was a real uninstall, Zid sends '
            . 'the event name somewhere this handler does not read -- see '
            . 'NEW-ZID-UNINSTALL-SUBSTRING-01.',
            [
                'store_id' => $storeId,
                'resolved_event' => $resolvedEvent,
                'had_x_zid_event_header' => $r->hasHeader('X-Zid-Event'),
            ]
        );
    }

    if ($storeId && $isUninstall) {
        DB::table('zid_stores')->where('store_id', $storeId)->delete();
    }

    return response()->json(['ok' => true]);
})->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);




////////////new



// NEW-DS-ROUTE-SHADOW-01 -- DELETED, and the deletion is the fix.
//
// This file used to declare an inline closure on
//     Route::match(['GET', 'POST'], '/api/delivery-syria/orders/update-status', ...)
// and routes/api.php:35-38 declares the SAME METHOD AND URI:
//     Route::post('/delivery-syria/orders/update-status',
//         [DeliverySyriaOrderController::class, 'updateStatus'])
// (the api group is registered under the `api` prefix, so both normalise to
// `api/delivery-syria/orders/update-status`).
//
// Illuminate\Foundation\Configuration\ApplicationBuilder::buildRoutingCallback
// registers the API file FIRST (vendor/.../ApplicationBuilder.php:210-214) and the
// web file SECOND (:244-248), and RouteCollection::addToCollections keys
// $routes[$method] by domain+URI, so THIS CLOSURE WON THE POST SLOT and the
// controller was unreachable.
//
// MEASURED, by dispatching the real request rather than reading the table:
//   POST /api/delivery-syria/orders/update-status with an empty body
//     -> 422 {"success":false,"message":"product_order_id and status are required."}
//   POST the same URI WITH the correct `X-Platform: deliverysyria` header
//     -> 422, the same closure
// Api\DeliverySyriaOrderController answers an absent platform header with
// 403 {"message":"Invalid platform."} (:27-32) and an unmatched bearer token with
// 403 {"message":"Invalid credentials."} (:161-179, hash_equals against the store
// owner's users.deliverysyria_secret). Neither reply was reachable. The per-store
// webhook credential control added for NEW-delivery-syria-status was dead code on
// this endpoint.
//
// AND THE CLOSURE WAS ITSELF AN ANONYMOUS STATE CHANGE. It accepted GET as well as
// POST, took product_order_id off the query string, stripped the 'ZID-' prefix,
// looked the row up in `zid_orders`, decrypted that merchant's stored Zid
// authorization and manager token with Crypt::decryptString and POSTed a
// caller-chosen order_status to api.zid.sa/.../change-order-status. No
// authentication, no platform header, no token, no tenant predicate, no signature:
//   GET /api/delivery-syria/orders/update-status?product_order_id=ZID-1&status=1
// reaches the `zid_orders` lookup with no credential of any kind (measured: on this
// schema it reaches SQLSTATE[HY000] "no such table: zid_orders", i.e. it got past
// every control to the database).
//
// WHAT IS LOST, stated plainly for the owner rather than implied away: the closure
// also PUSHED the new status back to Zid, and the controller does not. That push
// cannot be kept at this URI, because occupying this URI is exactly what disabled
// the authenticated webhook -- the two cannot both own
// `POST api/delivery-syria/orders/update-status`, and moving the push to a different
// URI would break the integration just as surely, since the URI is what
// DeliverySyria is configured to call. It is also unverifiable here: `zid_orders`
// and `zid_stores` are declared by no migration (the GATE F family), so no test in
// this repository can exercise a Zid push at all. If the owner wants it, the place
// for it is inside Api\DeliverySyriaOrderController::updateStatus AFTER the
// hash_equals secret check, behind a Schema::hasTable('zid_stores') guard, and it
// needs the schema first. Recorded as a cross-agent dependency, NOT re-implemented
// here.
//
// COMPATIBILITY: a caller that was using GET now gets 405, and a POST caller now
// has to send `X-Platform: deliverysyria` and a bearer token equal to the store
// owner's users.deliverysyria_secret. That is the documented contract of
// Api\DeliverySyriaOrderController and of the sibling endpoint
// POST api/delivery-syria/status, which has required both since
// NEW-delivery-syria-status; this endpoint is the one that was still exempt.
//
// Pinned by tests/Feature/Security/RouteShadowingTest.







// NEW-ZID-TOKEN-DUMP-01 -- DELETED, and the deletion is the fix.
//
// This file used to declare, right here and with NO authentication at all:
//     Route::get('/zid/show-token', function (Request $r) {
//         abort_unless($r->query('key') === '<hardcoded literal>', 403);
//         $s = DB::table('zid_stores')->first();
//         return response("Authorization:\nBearer " . Crypt::decryptString($s->authorization)
//             . "\n\nX-Manager-Token:\n" . Crypt::decryptString($s->access_token));
//     });
//
// Measured posture before deletion (dumped from the booted router):
//     GET|HEAD  zid/show-token  name=  action=Closure  mw=[web]
// -- no `auth`, no gate, no signature. The only control was equality against an
// eight-character literal committed in this file, and the response body was the
// DECRYPTED Zid Authorization bearer and X-Manager-Token of whichever row
// `zid_stores` returned first. Reading the repository was therefore enough to
// take over a merchant's Zid account.
//
// This is the SECOND instance of the defect class that
// tests/Feature/Security/UnauthenticatedRouteBoundaryTest::test_zid_statuses_test_route_no_longer_exists
// was written for. That test matches the literal substring 'zid-statuses-test'
// in the URI, so it passed while this route -- same closure shape, same
// Crypt::decryptString disclosure, different URI -- stayed live. The URI-specific
// assertion is kept and a property-based one is added next to it:
// tests/Feature/Security/RouteShadowingTest::test_no_unauthenticated_route_dumps_decrypted_credentials
// now scans the route table for closure routes outside `auth` whose source
// contains Crypt::decryptString, so instance three cannot be added silently.
//
// No replacement is declared. Nothing in either repository calls this route
// (`grep -rn "zid/show-token"` outside this comment returns nothing) and a
// credential read-out has no legitimate caller; the OAuth flow that establishes
// those credentials lives in ZidOAuthController below.
Route::get('/zid/oauth/callback', [ZidOAuthController::class, 'callback']);




Route::get('/zid/oauth/redirect', [ZidOAuthController::class, 'redirect']);


Route::get('/zid/connect/return', [\App\Http\Controllers\ZidOAuthController::class, 'connectReturn']);

// =================================================================================================
//  GAP-268 (THE MONEY HALF). THE FOUR MYFATOORAH ROUTES A VENDORED PACKAGE DECLARES AND NO METHOD
//  SERVES -- WITHDRAWN HERE, BECAUSE HERE IS THE ONLY PLACE THAT CAN REACH THEM.
// =================================================================================================
//
//  WHAT WAS BROKEN. `EveryRouteActionExistsTest` measured 73 controller actions a route names and
//  no class defines. Four were MyFatoorah's, and one was money:
//
//      POST myfatoorah/webhook  ->  MyFatoorahController, action `webhook`      HTTP 500, measured
//                                   -- A METHOD THAT CLASS DOES NOT DEFINE, which is the defect
//
//  WHERE THEY COME FROM -- not from this directory. `grep -rn MyFatoorahController routes/` returns
//  three declarations and all three name `planPayWithmyfatoorah` or `paymentCallback`, the two
//  methods that exist. The four broken ones are declared by
//  `vendor/myfatoorah/laravel-package/src/MyFatoorahServiceProvider::register()`, auto-discovered
//  because `extra.laravel.dont-discover` is empty. That package PUBLISHES its own sample controller
//  over `app/Http/Controllers/MyFatoorahController.php`; WorkDo overwrote that file with their own
//  two-method version, so the package's four routes were orphaned by the overwrite.
//
//  WHY NOT `dont-discover`. The same `register()` also defines
//  MYFATOORAH_LARAVEL_PACKAGE_VERSION, and THREE live payment call sites read it --
//  app/Services/PaymentService.php, app/Http/Controllers/MyFatoorahController.php and
//  packages/workdo/Campaigns/src/app/Services/CampaignsPaymentService.php. Un-discovering the
//  provider would turn all three into an undefined-constant fatal: a real regression on a money
//  path, to close a latent one. Pinned by
//  MyFatoorahPackageRoutesWithdrawnTest::test_premise_three_payment_call_sites_depend_on_the_providers_constant.
//
//  WHY A HOST DECLARATION REACHES THEM. `register()` runs before `routes/web.php` is loaded, and
//  `RouteCollection` keys on method+domain+uri, so these four declarations REPLACE the package's.
//  This is CLAUDE.md's "later route declarations replace earlier ones, silently dropping the
//  earlier middleware" -- the one case where that behaviour is the remedy rather than the hazard.
//  The package's four carry NO middleware at all (measured), so nothing is dropped.
//
//  WHAT THESE ANSWER, AND WHAT THEY DELIBERATELY DO NOT DO.
//
//  404. They record nothing. NO PAYMENT RECORD IS CREATED OR CHANGED AND NO MONEY MOVES.
//
//  404 is not invented: it is the vendored integration's OWN answer for this configuration. The
//  package's sample `webhook()` opens
//      $secretKey = config('myfatoorah.webhook_secret_key');
//      if (empty($secretKey)) { return response(null, 404); }
//  and `config/myfatoorah.php` ships that key as '' with no env() behind it -- the webhook was
//  never enabled on the MyFatoorah account. Had the method existed it would answer 404 today, so
//  the 500 was never a capture dropped in flight; it was a trap for whoever pastes a secret key in
//  later. Two more measurements agree: the package's `changeTransactionStatus()` writes nothing
//  (its four steps are COMMENTS), so the package never shipped capture recording either; and this
//  product books its captures synchronously in `paymentCallback()`, which creates the `PlanOrder`
//  and calls `assignPlan()`.
//
//  THE PAYMENT DECISION LEFT OPEN, so it is not mistaken for finished work: whether Store Syria
//  should consume MyFatoorah webhooks AT ALL. A plan purchase is booked only on the browser
//  callback, so a payer who closes the tab after paying is charged and never activated. Closing
//  that needs a handler that writes a payment record -- a change to payment behaviour, and an
//  owner decision. NOT done here.
//
//  `withoutMiddleware('web')` IS LOAD-BEARING, and not for tidiness. This file is wrapped in the
//  `web` group; `myfatoorah/webhook` is not in `bootstrap/app.php`'s `validateCsrfTokens(except:)`
//  list; CSRF runs BEFORE the action. Without the exclusion a provider's tokenless POST answers
//  419 and the declared 404 is never reached -- a route table that says one thing and does another.
//  Excluding the group by name resolves it to its members and rejects each, which reproduces the
//  package's own empty middleware exactly. Driven, not assumed:
//  MyFatoorahPackageRoutesWithdrawnTest::test_the_webhook_answers_404_to_a_tokenless_post.
//
//  The names are kept. Nothing references them (measured: zero hits for `myfatoorah.callback`,
//  `myfatoorah.cardView`, `myfatoorah.webhook` across app/, resources/, routes/, packages/,
//  themes/, config/, database/, bootstrap/, .github/ and tests/ -- the suite was missing from the
//  first pass of this census and cost five Feature assertions elsewhere), but `route()` on an
//  undeclared name throws at RENDER time, which
//  turns one dead click into a blank page. Keeping them costs nothing and removes that class.
//
//  The package's sample VIEWS were published too (`resources/views/myfatoorah/`). They are reached
//  only from each other and from the three methods withdrawn here; they are left in place because
//  deleting published vendor assets is not a routing change.
$myFatoorahSampleFlowWithdrawn = static function () {
    abort(404);
};

Route::get('myfatoorah', $myFatoorahSampleFlowWithdrawn)
    ->withoutMiddleware('web')
    ->name('myfatoorah');

// myfatoorah/laravel-package 2.2.6 (resolved by the `"*"` constraint on the Laravel-12 upgrade,
// up from 2.2.4) added a FIFTH sample-flow route, `myfatoorah/process` -> MyFatoorahController@process.
// WorkDo overwrote that controller and it has no `process` method, so the vendor route answers HTTP
// 500 (BadMethodCallException) on every request. Withdrawn as a 404 closure exactly like its four
// siblings below — the app's real MyFatoorah entrypoints are `plan.pay.with.myfatoorah` and
// `myfatoorah.call_back`, declared above; packages/ is not editable here.
Route::get('myfatoorah/process', $myFatoorahSampleFlowWithdrawn)
    ->withoutMiddleware('web')
    ->name('myfatoorah.process');

Route::get('myfatoorah/callback', $myFatoorahSampleFlowWithdrawn)
    ->withoutMiddleware('web')
    ->name('myfatoorah.callback');

Route::get('myfatoorah/checkout', $myFatoorahSampleFlowWithdrawn)
    ->withoutMiddleware('web')
    ->name('myfatoorah.cardView');

Route::post('myfatoorah/webhook', $myFatoorahSampleFlowWithdrawn)
    ->withoutMiddleware('web')
    ->name('myfatoorah.webhook');
