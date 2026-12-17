# Phase 2.5 — cumulative coverage matrix

**GENERATED. Do not hand-edit** — `docs/development/phase-2.5/tools/build-coverage-matrix.py`
rebuilds it from `PHASE-2.5-SURFACE-INVENTORY.md` and refuses to run if the surface count moves.
The directive requires that "a screen must not silently disappear from the inventory"; a
hand-maintained matrix is precisely how that happens.

## Where Phase 2.5 stands

| state | count | of 295 |
|---|---:|---:|
| PREMIUM VERIFIED | 24 | 8.1% |
| REDESIGNED AND VERIFIED | 225 | 76.3% |
| BLOCKED | 6 | 2.0% |
| OUT OF SCOPE | 28 | 9.5% |
| DUPLICATE | 8 | 2.7% |
| PENDING | 4 | 1.4% |
| **total** | **295** | |

**PENDING is not one of the directive's four states, and that is the point.** The four
describe a finished surface. A cumulative matrix has to be able to say "not yet", and
saying it out loud is the opposite of claiming completion. **Phase 2.5 cannot be presented
for acceptance while PENDING is above zero.**

**VERIFIED means rendered.** A surface earns a verified state only when the running
application was driven and captured in all four combinations. Inheriting a shared
component's repair is not verification — Wave 1's table work reaches roughly a hundred
screens and exactly three of them have been looked at. The other ~97 stay PENDING.

## By merchant area

| area | total | premium | redesigned | blocked | out of scope | pending |
|---|---:|---:|---:|---:|---:|---:|
| Flutter merchant admin app | 51 | 0 | 47 | 2 | 1 | 0 |
| CATALOGUE taxonomy | 38 | 13 | 24 | 0 | 0 | 0 |
| Staff/Roles/Permissions + Merchant Settings & Integrations | 38 | 3 | 27 | 2 | 6 | 0 |
| Phase 2.5 Wave A | 30 | 0 | 26 | 0 | 4 | 0 |
| Reports/Analytics presentation, Notifications, and the con | 26 | 0 | 18 | 0 | 2 | 4 |
| Flutter merchant/employee admin app | 24 | 0 | 16 | 0 | 6 | 0 |
| Customers and customer management | 20 | 0 | 16 | 2 | 2 | 0 |
| ORDERS | 17 | 0 | 14 | 0 | 3 | 0 |
| PRODUCTS | 16 | 1 | 13 | 0 | 2 | 0 |
| Merchant admin NAVIGATION SHELL | 13 | 4 | 7 | 0 | 1 | 0 |
| Stock/inventory reporting + finance/wallet/payout screens | 13 | 0 | 12 | 0 | 0 | 0 |
| Merchant dashboard and KPI presentation | 9 | 3 | 5 | 0 | 1 | 0 |

## Every surface

`audit` is the state the Phase 2.5 audit recorded for the surface. `state` is what has
actually been done to it since. They are different questions and the matrix keeps both.

### Flutter merchant admin app

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Splash / Welcome | ``GetX /splash (initialRoute)`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-AUTH; four captures under evidence/flutter-auth-2026-11-09/ |
| Onboarding | ``GetX /onboarding`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-AUTH; four captures under evidence/flutter-auth-2026-11-09/ |
| Login | ``GetX /login`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-AUTH; four captures under evidence/flutter-auth-2026-11-09/ |
| Dashboard shell (bottom navigation) | ``GetX /dashboard`` | needs-polish | **DUPLICATE** | the same surface as **Bottom-nav shell (DashBoardManagerScreen)** — the same GetX route `/dashboard` and the same widget. Two audit passes recorded the bottom-navigation shell under two names; claiming both would count one screen twice. |
| Home / Overview (tab 0) | ``tab 0 of /dashboard`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-HOME; four captures under evidence/flutter-home-2026-11-09/ |
| Home widgets (stat tiles, QR, profile row) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-P1-FLUTTER; four captures under evidence/flutter-components2-2026-11-10/ |
| Orders list (tab 1) | ``tab 1 of /dashboard`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-ORDERS; four captures under evidence/flutter-orders-2026-11-09/ |
| Order detail | ``Get.to(() => OrderDetailScreen()) from orders, notifications,` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-DETAIL2; four captures under evidence/flutter-order-detail-2026-11-10/ |
| Create order | ``GetX /addOrder, and Get.to(() => CreateOrderScreen()) from or` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-CREATEORDER; four captures under evidence/flutter-create-order-2026-11-10/ |
| Invoice (PDF build) / Invoice viewer | ``Get.to(() => InvoicePdfViewScreen()) from order detail`` | premium-already | **BLOCKED** | the PDF body cannot be rendered under flutter_test: PdfPreview rasterises through the printing plugin and the capture raises MissingPluginException for `rasterPdf` on channel net.nfet.printing, leaving the loadingWidget shimmer. Measured in all four combinations; documenting captures at evidence/flutter-invoice-2026-11-10/. The page format was wrong while we were there -- it opened at US Letter and is now pinned to A4 by test/screens/invoice_viewer_capture_test.dart. REMEDIATION: capture on a device or emulator; behaviour is pinned by tests meanwhile. |
| Products list (tab 2) | ``tab 2 of /dashboard`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-PRICE; four captures under evidence/flutter-harness-2026-11-09/ |
| Product detail | ``Get.to(() => ProductDetailScreen()) from products list`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-PRODUCTDETAIL; four captures under evidence/flutter-product-detail-2026-11-10/ |
| Add / edit product | ``Get.to(() => AddNewProductScreen(isUpdate:)) from products li` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-EDITORS; four captures under evidence/flutter-editors-2026-11-10/ |
| Add rating / review | ``Get.to(() => AddRatingScreen()) from product detail`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-EDITORS; four captures under evidence/flutter-editors-2026-11-10/ |
| Product card / field partials | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-P1-FLUTTER; four captures under evidence/flutter-components2-2026-11-10/ |
| Categories (tab 3) | ``tab 3 of /dashboard`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-HARNESS; four captures under evidence/flutter-harness-2026-11-09/ |
| Add / edit category (modal) | ``showModalBottomSheet from categories`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHEETS; four captures under evidence/flutter-sheets-2026-11-10/ |
| More / Settings grid (tab 4) | ``tab 4 of /dashboard`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SETTINGS; four captures under evidence/flutter-settings-2026-11-09/ |
| App settings | ``GetX /appSettings`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SETTINGS; four captures under evidence/flutter-settings-2026-11-09/ |
| Store settings grid | ``Get.to(() => StoreSettingScreen()) from the More grid`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-DETAIL; four captures under evidence/flutter-detail-2026-11-09/ |
| Store information | ``GetX /storeInfo`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-COPY-DECK; four captures under evidence/flutter-store-settings-2026-11-09/ |
| Store language & currencies | ``GetX /lang`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-STORE-SETTINGS; four captures under evidence/flutter-store-settings-2026-11-09/ |
| Store email settings | ``Get.to(() => EmailSettingScreen()) from store settings`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-ACCOUNT; four captures under evidence/flutter-account-2026-11-09/ |
| Loyalty programme | ``Get.to(() => LoyaltyProgramScreen()) from store settings`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-ACCOUNT; four captures under evidence/flutter-account-2026-11-09/ |
| Store payment methods | ``Get.to(() => PaymentSettingScreen()) from store settings`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-DETAIL2; four captures under evidence/flutter-payment-methods-2026-11-10/ |
| COD / Stripe / Bank-transfer gateway editors | ``unreachable — no Get.to, no AppRoutes entry anywhere in lib/`` | deficient | **BLOCKED** | inactive, not merely unreachable: all six files are 100%% commented out -- 815 lines, 0 live (cod/stripe/bank_transfer screen and controller). The classes an earlier note cited were matched INSIDE comments. No reason is recorded and the only commit touching them carries an unrelated message. This is a WEB/FLUTTER PARITY GAP: the web offers gateway configuration as a merchant settings tab (setting/index.blade.php:55), while the app's live PaymentSettingScreen lists methods read-only. REMEDIATION: an owner decision on whether the app should edit payment gateways; reviving them would expose financial configuration, which Priority 2 reserves. No design work is owed meanwhile -- there is nothing on screen to review. |
| Tax | ``GetX /tax`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-OPS; four captures under evidence/flutter-ops-2026-11-09/ |
| Add / edit tax (modal) | ``showModalBottomSheet from tax`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHEETS; four captures under evidence/flutter-sheets-2026-11-10/ |
| Shipping | ``GetX /shipping`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-OPS; four captures under evidence/flutter-ops-2026-11-09/ |
| Add / edit shipping (modal) | ``showModalBottomSheet from shipping`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHEETS; four captures under evidence/flutter-sheets-2026-11-10/ |
| Customers list | ``GetX /customers`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-HARNESS; four captures under evidence/flutter-harness-2026-11-09/ |
| Customer detail | ``Get.to(() => CustomerDetailsScreen()) from customers list`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-DETAIL; four captures under evidence/flutter-detail-2026-11-09/ |
| Add / edit customer (modal) | ``showModalBottomSheet from customers list`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHEETS; four captures under evidence/flutter-sheets-2026-11-10/ |
| Delivery men (staff) list | ``GetX /delivery_boys`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-HARNESS; four captures under evidence/flutter-harness-2026-11-09/ |
| Coupons list | ``GetX /coupon`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-HARNESS; four captures under evidence/flutter-harness-2026-11-09/ |
| Coupon detail | ``Get.to(() => CouponDetailScreen()) from coupons list`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-DETAIL2; four captures under evidence/flutter-coupon-detail-2026-11-10/ |
| Notifications | ``GetX /notifications, and Get.to(() => NotificationScreen()) f` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-OPS; four captures under evidence/flutter-ops-2026-11-09/ |
| Analytics / statistics | ``GetX /statistics`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-STATS; four captures under evidence/flutter-stats-2026-11-09/ |
| Statistics widgets | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMP; four captures under evidence/flutter-stats-charts-2026-11-10/ |
| Wallet | ``GetX /wallet`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-OPS; four captures under evidence/flutter-ops-2026-11-09/ |
| My plan | ``GetX /myPlan`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-DETAIL2; four captures under evidence/flutter-my-plan-2026-11-10/ |
| Profile / My account | ``Get.to(() => ProfileScreen()) from the dashboard profile row`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-ACCOUNT; four captures under evidence/flutter-account-2026-11-09/ |
| Shared app bar | ``partial/component`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared empty / error / stale states | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared skeletons | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared text field | ``partial/component`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared toast (live) | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMP; four captures under evidence/flutter-feedback-2026-11-10/ |
| Shared toast (duplicate class) | ``partial/component`` | deficient | **OUT OF SCOPE** | dead code: `lib/view/new_widgets/app_snackbar.dart` has ZERO importers in lib/ or test/ -- nothing renders it, so there is no surface to photograph and no design work is owed. It is a second class named `AppSnackBar`, built on `Get.snackbar` with four hardcoded hex colours, beside the live one in `lib/view/widget/common_snak_bar_widget.dart` that all ~271 `commonToast` call sites reach. REPORTED AS A HAZARD RATHER THAN REDESIGNED: the two share a name AND a compatible signature -- `AppSnackBar.success(title:, message:)` compiles against either -- so an auto-import would silently swap a themed overlay toast for a GetX snackbar at the top of the screen, with no per-theme palette and none of the live-region semantics. Deleting the file is the right fix and is a tidy-up rather than a Phase 2.5 surface, so it is recorded here and left for the owner. |
| Shared confirmation dialog | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMP; four captures under evidence/flutter-feedback-2026-11-10/ |
| Shared status badge / pill | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared buttons / loader / search / filter / popup menu | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |

### CATALOGUE taxonomy

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Category list | ``GET /category`` | premium-already | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Category create (modal) | ``GET /category/create`` | premium-already | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-modals/ |
| Category edit (modal) | ``GET /category/{category}/edit`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Category row actions | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Brand list | ``GET /product-brand`` | needs-polish | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Brand create (modal) | ``GET /product-brand/create`` | deficient | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-modals/ |
| Brand edit (modal) | ``GET /product-brand/{productBrand}/edit`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Brand row actions | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Attributes list | ``GET /product-attributes`` | premium-already | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Attribute create / edit (modals) | ``GET /product-attributes/create, GET /product-attributes/{id}/` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WEB-MODALS-2; four captures under evidence/web-modals2-2026-11-10/ |
| Attribute row actions | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-P1-WEB; four captures under evidence/web-components-2026-11-10/ |
| Attribute options (DS pilot screen) | ``GET /attribute-option/{id?}`` | premium-already | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-pages/ |
| Attribute option create / edit (modals) | ``GET /add-attribute-option/{id?}, GET /edit-attribute-option/{` | premium-already | **DUPLICATE** | the same surface as **Attribute option create / edit (modal)** — the same two routes. PHASE-2.5-SURFACE-INVENTORY.md:301 lists `GET /add-attribute-option/{id?}, GET /edit-attribute-option/{id?}` and :147 lists the same pair with their route names attached. The owner row carries the pair. |
| Tag list | ``GET /tag`` | needs-polish | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-pages/ |
| Tag create / edit (modals) | ``GET /tag/create, GET /tag/{tag}/edit`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Tag row actions | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Product label list | ``GET /product-label`` | needs-polish | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Product label create / edit (modals) | ``GET /product-label/create, GET /product-label/{id}/edit`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Product label row actions | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Coupon list | ``GET /coupon`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WAVE-2; four captures under evidence/wave-2/ |
| Coupon detail | ``GET /coupon/{coupon}`` | deficient | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-pages/ |
| Coupon create (modal) | ``GET /coupon/create`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Coupon edit (modal) | ``GET /coupon/{coupon}/edit`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Coupon row actions | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Flash sale list | ``GET /flash-sale`` | needs-polish | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-pages/ |
| Flash sale status cell | ``partial/component`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Flash sale create (modal) | ``GET /flash-sale/create`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Flash sale edit (modal) | ``GET /flash-sale/{id}/edit`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-2026-11-10/ |
| Product question list | ``GET /product-question`` | needs-polish | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-pages/ |
| Product question reply (modal) | ``GET /product-question/{id}/edit`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Product question row actions | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Testimonial list | ``GET /testimonial`` | deficient | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-pages/ |
| Testimonial create / edit (modals) | ``GET /testimonial/create, GET /testimonial/{Testimonial}/edit`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Testimonial row actions | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| FAQ list | ``GET /faqs`` | needs-polish | **PREMIUM VERIFIED** | P2.5-PKG-B; four captures under evidence/pkg-b-pages/ |
| FAQ create (modal) | ``GET /faqs/create`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| FAQ edit (modal, repeater) | ``GET /faqs/{faq}/edit`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-2026-11-10/ |
| FAQ row actions | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |

### Staff/Roles/Permissions + Merchant Settings & Integrations

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Settings hub (26 AJAX tabs) | ``GET /setting`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WEB-FINAL; four captures under evidence/web-p25-final-2026-11-09/ |
| Brand Settings tab | ``partial/component (POST /business-settings)`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| System Settings tab | ``partial/component (POST /setting-form)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Storage Settings tab | ``partial/component (POST /storage-settings)`` | premium-already | **OUT OF SCOPE** | super-admin only (setting/index.blade.php:75 gates it on users.type == 'super admin'); a merchant never sees this tab, so it is Phase 06 operator scope, not Phase 2.5 |
| Currency Settings tab | ``partial/component (POST /setting-form)`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Cache Settings tab | ``partial/component (GET /config-cache to clear)`` | needs-polish | **OUT OF SCOPE** | super-admin only (setting/index.blade.php:75 gates it on users.type == 'super admin'); a merchant never sees this tab, so it is Phase 06 operator scope, not Phase 2.5 |
| LYNOMIA OTP Settings tab | ``partial/component (POST otp.integration.save)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Shopify Settings tab | ``partial/component (POST /shopify-settings)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| WooCommerce Settings tab | ``partial/component (POST /woocommerce-settings)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Webhook Settings tab | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Pixel Settings tab | ``partial/component (resource pixel-setting)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Tax Option / Payment / reCAPTCHA / Cookie / SEO / Stock / Refund / PWA / Style / ChatGPT / Twilio / WhatsApp x3 / Email x3 / Loyalty tabs | ``partial/component (POST /setting-form + per-panel save routes` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Delivery Syria (wallet + parcels) | ``GET /setting (tab) and POST /delivery-syria/update`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Users / staff list (card grid) | ``GET /users`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Users / staff list (table view) | ``GET /user-list`` | premium-already | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Create staff user (modal) | ``GET /users/create -> POST /users`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-MODAL; four captures under evidence/web-modals-2026-11-10/ |
| Edit staff user (modal) | ``GET /users/{id}/edit -> PUT /users/{id}`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-2026-11-10/ |
| Reset staff password (modal) | ``POST users.resetpassword`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-2026-11-10/ |
| Staff detail / user info | ``GET /user-info/{id}`` | needs-polish | **OUT OF SCOPE** | Phase 06 (SaaS & Super Admin), measured rather than assumed. `GET user-info/{id}` is an AJAX MODAL, not a page -- it returns an unstyled fragment with no <title> and no `dir`, opened through `data-ajax-popup="true"`. Its only two callers are store/index.blade.php:159 and store/action.blade.php:29, and both live on the STORE LIST, whose controller is operator-only: StoreController::index opens with `if (auth()->user()->type == 'super admin')` and redirects everyone else. A merchant cannot reach this fragment from anywhere in the product, so it is not a Phase 2.5 merchant-experience surface. (action.blade.php also passes `encrypt($user->id)`, which is why driving it with a raw id renders the wrong branch.) |
| Own profile (WorkDo) | ``GET /profile`` | premium-already | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Breeze profile (orphan) | ``GET /profile/edit`` | deficient | **OUT OF SCOPE** | not a screen: GET /profile/edit used to render an empty page (the Breeze `$slot` was dropped by the WorkDo `@yield('content')` layout) and now redirects to GET /profile, the profile screen the product actually ships. Fixed and pinned on this branch. |
| Roles list | ``GET /roles`` | premium-already | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Create role (xl modal, permission matrix) | ``GET /roles/create -> POST /roles`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WAVE-12; four captures under evidence/wave-12/ |
| Edit role (xl modal, permission matrix) | ``GET /roles/{id}/edit -> PUT /roles/{id}`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WAVE-12; four captures under evidence/wave-12/ |
| Shipping classes / zones / methods | ``GET /shipping, /shipping-zone, /shipping-method (+ free-shipp` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-FINAL; four captures under evidence/web-p25-final-2026-11-09/ |
| Taxes and tax methods | ``GET /taxes, /taxes/{id}, /taxes-method/create/{tax_option_id}` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-FINAL; four captures under evidence/web-p25-final-2026-11-09/ |
| Webhooks (create/edit modals) | ``GET /webhook/create, /webhook/{id}/edit -> POST\` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-2026-11-10/ |
| Delivery boys | ``GET /deliveryboy, /deliveryboy-list, /deliveryboy/reset-passw` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-FINAL; four captures under evidence/web-p25-final-2026-11-09/ |
| Shopify import screens (product, category, sub_category, coupon, customer) | ``GET /shopify_product, /shopify_category, /shopify_sub_categor` | deficient | **BLOCKED** | cannot be rendered without a connected Shopify store: ShopifyProductController::index requires the `shopify_setting_enabled` setting plus a store URL and access token, then calls the Shopify Admin API before returning a view. Measured HTTP 500 in all four combinations on the dev fixture. REMEDIATION: an owner-provided Shopify sandbox credential, or an explicit decision to leave these screens unverified in Phase 2.5. |
| WooCommerce import screens (product, category, coupon, customer) | ``GET /woocom_product, /woocom_category, /woocom_coupon, /wooco` | deficient | **BLOCKED** | refused before it renders, by two gates, and the first is the one that fires: WoocomProductController::index needs isAbleTo('Manage Woocommerce Product'), which the fixture merchant does not hold, and then needs the setting woocommerce_setting_enabled == 'on', whose row does not exist -- so granting the permission would only reach the second gate, which needs a connected store with credentials. Both refusal arms end in `redirect()->back()`, so the surface has NO pixels of its own and a screenshot of it is meaningless by construction: measured landing on /dashboard when driven from /dashboard and on /webhook/create when driven from /webhook/create. Evidence is the measurement at evidence/web-sweep-2026-11-10/after/_woocom_product__MEASUREMENT.json, not a capture. REMEDIATION unchanged: an owner-provided WooCommerce sandbox credential, or an explicit decision to leave these screens unverified in Phase 2.5. |
| Pixel create/update (modals) | ``GET /pixel-setting/create, /pixel-setting/{id}/edit`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-2026-11-10/ |
| Email templates | ``GET /email_template_lang/{lang?} and /email_template_lang/{id` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-email-2026-11-10/ |
| Languages | ``GET /languages (LanguageController) + GET /create-language`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-MODALS-2; four captures under evidence/web-modals2-2026-11-10/ |
| Menus | ``GET /menus, /menus/{id}/edit`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-FINAL; four captures under evidence/web-p25-final-2026-11-09/ |
| Support tickets | ``GET /support_ticket, /ticket-view/{id}`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-FINAL; four captures under evidence/web-p25-final-2026-11-09/ |
| Pages / Blog / Blog categories / Contact / Newsletter | ``GET /pages, /blog, /blog-category, /contacts, /newsletter`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-FINAL; four captures under evidence/web-p25-final-2026-11-09/ |
| Payment gateway checkout pages (plan purchase) | ``various POST /plan-pay-with-*`` | deficient | **OUT OF SCOPE** | third-party hosted pages: each POST /plan-pay-with-* handler either refuses with redirect()->back()->with('error', ...) -- which lands on the plan screen this inventory already covers, as its own toast -- or hands the browser to the GATEWAY's checkout page with redirect($payment_link) (CinetPayController:160 and the same shape in the others). The page a merchant then sees is served by Cinetpay, Paystack, Razorpay and the rest on their own domains: there is no Store Syria markup on it to redesign, and reaching one at all would need live merchant credentials for each gateway. |
| Theme customize / storefront visual editor | ``GET /theme-customize (+ /customize-settings)`` | unknown | **OUT OF SCOPE** | Phase 03 (Storefront), not Phase 2.5. CLAUDE.md section 4 assigns "themes, visual editor" to Phase 03 by the approved six-phase plan. Driven anyway for the record: GET /theme-customize answers 200 in all four combinations but lands on the DASHBOARD -- a redirect()->back() refusal, because ThemeCustomizeController::index gates on `Manage Themes` which the dev fixture does not hold. Granting it would have photographed a Phase 03 surface. |

### Phase 2.5 Wave A

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Store Syria Design System stylesheet | ``partial/component — linked globally at resources/views/layout` | premium-already | **OUT OF SCOPE** | not a screen: a 7,305-line CSS file, linked from layouts/app.blade.php:274 and guest.blade.php:245 and never rendered. Tests\Unit\Ui\DesignSystemStylesheetScopeTest already asserts that every selector in it is confined by an `.ss-` class or a `data-ss-` attribute -- i.e. the file only ever paints OTHER surfaces and owns no element of its own. No route serves it as a page. |
| DS theme hook + opt-in partial | ``partial/component`` | premium-already | **OUT OF SCOPE** | not a screen, and it is two artefacts neither of which emits a painting element. The HOOK is an HTML attribute: layouts/app.blade.php:86 writes data-ss-theme onto <html> server-side and an inline script re-derives it with a MutationObserver; an attribute on <html> has no bounding box. The OPT-IN PARTIAL is layouts/includes/store-syria-ds.blade.php -- 52 lines of which 27 are a Blade comment and the rest one <link>, one <script defer> and an inline theme-sync script. |
| x-ss.page-header | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.card | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.stat | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.stats | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.status-badge | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.empty | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.panel (side sheet / drawer) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.confirm-dialog | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.actionbar | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.breadcrumb | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.chip | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.switch | ``partial/component`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.progress | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.help | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.field-help | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.error-summary | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.filter-summary | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.report-filter | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.secret-field | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.setup-checklist | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.attention | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.attention-item | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.bar-chart | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.advanced-fields | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.choice-group | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-datatable | ``partial/component — used by 39 host views; 66 of 68 DataTable` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-P1-WEB; four captures under evidence/web-components-2026-11-10/ |
| custom.css F126 region | ``partial/component — public/css/custom.css, loaded on every ad` | premium-already | **OUT OF SCOPE** | not a screen: a ~100-line region of public/css/custom.css (and its mirror in rtl-custom.css) that re-colours text inside `html[data-ss-theme="dark"] .modal-content`. Pure CSS -- there is no markup and no element the region owns. Its effect is visible in every dark modal capture already taken, which is where it was measured and accepted. |
| Legacy Breeze/Tailwind component set (co-resident) | ``partial/component`` | deficient | **OUT OF SCOPE** | measured one component at a time rather than as a set, because it is four different things. 2 of the 22 are not Breeze at all (datatable and dashboard-card are Bootstrap + the Store Syria DS; datatable carries the P2-03-1 pinned action column and serves 66 of 68 tables). 8 are DEAD -- five are used only by layouts/navigation.blade.php, which nothing includes, and three only by profile/partials/*, which only profile/edit.blade.php includes and whose controller now redirects. 5 are Phase 03 storefront. The remaining 7 are live on the WEB AUTH screens (login, register, forgot/reset password, verify-email, confirm-password), and those six screens are not rows in this 295-surface merchant-admin inventory, so there is nothing here to claim them against. The audit's "deficient" Tailwind markup was therefore almost entirely unreachable -- and the ONE reachable Tailwind page it did have, auth/confirm-password.blade.php, was rendering BLANK and has been repaired. |

### Reports/Analytics presentation, Notifications, and the con

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Customer Reports (reports hub) | ``GET reports`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Customer report body (AJAX fragment) | ``GET reports-chart`` | premium-already | **PENDING** | the engine blocker that held this row is GONE -- `ReportController::reports_chart` no longer builds MySQL-only SQL (measured 2026-12-17, comments stripped), and `tests/Feature/Analytics/ChartReportsSuiteReachabilityTest` drives `/reports-chart` to assertOk on SQLite. It has still never been rendered or captured, so a four-combination capture pass is now OWED rather than blocked. |
| Sales Report (line) | ``GET order-reports`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Sales report body (AJAX fragment) | ``GET order-reports-chart`` | premium-already | **PENDING** | the engine blocker that held this row is GONE -- `ReportController::order_reports_chart` no longer builds MySQL-only SQL (measured 2026-12-17, comments stripped), and `tests/Feature/Analytics/ChartReportsSuiteReachabilityTest` drives `/order-reports-chart` to assertOk on SQLite. A four-combination capture pass is now OWED rather than blocked. |
| Sales Report (radial/bar variant) | ``GET order-reports-data`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Sales report bar body (AJAX fragment) | ``GET order-reports-chart-data`` | premium-already | **PENDING** | the engine blocker that held this row is GONE -- `ReportController::order_reports_chart_data` no longer builds MySQL-only SQL (measured 2026-12-17, comments stripped), and `tests/Feature/Analytics/ChartReportsSuiteReachabilityTest` drives `/order-reports-chart-data` to assertOk on SQLite. A four-combination capture pass is now OWED rather than blocked. |
| Stock Reports | ``GET stock-reports (also registered as GET /stock-report, same` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Stock report row cells (status + action) | ``partial/component — rendered into GET stockReport.lowStock / ` | premium-already | **DUPLICATE** | the same surface as **Low in Stock — row payload** — the same pixels. shoot-fragments.cjs clips `#low-stock-table`, `#out-of-stock-table` and `#most-stocked-table` -- the tables the row payloads land in -- so the three payload rows are already claimed on captures OF these cells. A fourth claim on the same images would inflate the count. |
| Sales by Product | ``GET product-order-sale-reports`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Sales by Category | ``GET category-order-sale-reports`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Sales Brand Report | ``GET Brand-order-sale-reports`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Brand sales body (AJAX fragment) | ``GET brand-order-reports`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-FRAGMENTS; four captures under evidence/web-fragments-2026-11-10/ |
| Category / Product sales bodies (AJAX fragments) | ``GET category-order-reports, GET product-order-reports`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Sales Downloadable Product | ``GET order-downloadable-reports`` | unknown | **REDESIGNED AND VERIFIED** | P2.5-P3; four captures under evidence/web-blocked-2026-11-10/ |
| Top Sales Report | ``GET top-all-reports`` | premium-already | **PENDING** | the engine blocker that held this row is GONE -- `ReportController::top_product` no longer joins on SUBSTRING_INDEX (measured 2026-12-17, comments stripped: 7 raw grep hits, 0 live), and `tests/Feature/Analytics/TopSalesReportSuiteReachabilityTest` drives `/top-all-reports` to assertOk on SQLite. A four-combination capture pass is now OWED rather than blocked. |
| Order Status Report | ``GET Status-reports`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Top Selling By Country Report | ``GET order-country-reports`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Notifications (full list) | ``GET merchant-notifications`` | premium-already | **DUPLICATE** | the same surface as **Notifications (the bell's destination)** — the same route, GET merchant-notifications. The owning row is already PREMIUM VERIFIED (P2.5-WAVE-33, `_merchant_notifications__`), so claiming this one from the 2026-11-10 sweep would count one screen twice. |
| Notification bell feed (JSON) | ``GET merchant-notifications/feed`` | premium-already | **OUT OF SCOPE** | not a screen: MerchantNotificationController::feed() returns JsonResponse in every branch. The data it serves is rendered and captured as the notification bell dropdown, so a separate capture would reuse that evidence for a second surface. |
| Mark read / mark all read | ``POST merchant-notifications/{id}/read, POST merchant-notifica` | needs-polish | **OUT OF SCOPE** | not a screen: both handlers return response()->json(...) and never a view (MerchantNotificationController::markRead :179, markAllRead :224 -- every exit is a JSON body, including the 403 and 404 refusals). They are POST-only routes (routes/web.php:1325, :1327) driven by the notification list over XHR, and their only visible effect -- the unread count on the bell and the read state of a row -- is already inside the notifications screen captures. |
| Report period filter (shared component) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| Chart (shared component) | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| Contextual help (shared component) | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| Field help (shared component) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| Setup checklist (onboarding component) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| Needs-attention block (components) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |

### Flutter merchant/employee admin app

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| App root / shell | ``n/a — widget root, wraps every route`` | needs-polish | **OUT OF SCOPE** | not a screen: StoreGoApp (lib/store_go.dart) is GetBuilder -> ScreenUtilInit -> GetMaterialApp and sets only configuration -- initialRoute, bindings, getPages, theme, locale, delegates. No Scaffold, no AppBar, no background, no painting widget: it has no pixels of its own, only the current route's. Mounting it would photograph initialRoute /splash, which is the separate "Splash / Welcome" row already captured. |
| Theme definition (the only ThemeData in the app) | ``partial/component`` | needs-polish | **OUT OF SCOPE** | not a screen: theme_controller.dart builds one ThemeData (confirmed the only one -- 17 ThemeData hits in lib/, all in that file bar the pdf package's unrelated class in invoice.dart:149 and a doc comment). A ThemeData is a value object with no build method; each component theme it declares appears only inside another row's capture. golden_harness.dart:146 builds exactly this object in order to render other surfaces. |
| Design tokens (colour) | ``partial/component`` | deficient | **OUT OF SCOPE** | not a screen: utils/colors.dart is 95 lines of bare `static Color` fields (62 across AppColor, DarkThemeColor, LightThemeColor) plus the anchors in store_syria_brand.dart. No widget, no build method. Live rather than inert -- 612 `AppColor.` references across 72 files -- so every token's effect is already inside the captures of the widgets that read it. No palette or style-guide screen exists in lib/ to photograph. |
| Design tokens (typography) | ``partial/component`` | deficient | **OUT OF SCOPE** | not a screen: utils/text_style.dart is `appFontFamily = Tajawal` and 32 top-level getters returning TextStyle only. A TextStyle paints nothing until a Text consumes it. Live -- 36 files import it -- so every step of the scale is already visible inside other rows' captures, and no type specimen is rendered anywhere in the app. |
| Bottom-nav shell (DashBoardManagerScreen) | ``/dashboard (GetX named route)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMP; four captures under evidence/flutter-shell-tablet-2026-11-10/ |
| Nav destination 1 — Home/dashboard | ``/dashboard tab 0`` | unknown | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHELL; four captures under evidence/flutter-shell-2026-11-09/ |
| Nav destination 2 — Orders | ``/dashboard tab 1`` | unknown | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHELL; four captures under evidence/flutter-shell-2026-11-09/ |
| Nav destination 3 — Products | ``/dashboard tab 2`` | unknown | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHELL; four captures under evidence/flutter-shell-2026-11-09/ |
| Nav destination 4 — Categories | ``/dashboard tab 3`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHELL; four captures under evidence/flutter-shell-2026-11-09/ |
| Nav destination 5 — More/Settings | ``/dashboard tab 4`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-SHELL; four captures under evidence/flutter-shell-2026-11-09/ |
| Shared app bar (simpleAppBar) | ``partial/component — 28 live screens`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared text field (AppTextField) | ``partial/component — 45 live call sites`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared dropdown (commonDropdownButtonWidget) | ``partial/component — 2 call sites (add_shipping, add_tax botto` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared buttons (CommonButton family) | ``partial/component — 2 live CommonButton + 11 live CommonIconB` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared button (AppButton, inside app_dialog.dart) | ``partial/component — used by AppDialog`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared confirmation dialog (AppDialog) | ``partial/component — 12 live call sites`` | needs-polish | **DUPLICATE** | the same surface as **Shared confirmation dialog** — the same method. Both rows are `AppDialog.showCustomDialog` in lib/view/widget/app_dialog.dart -- the "12 live call sites" in this row's own title are the twelve callers of the method the other row names. The other row carries the capture set. |
| Shared action feedback (AppSnackBar) | ``partial/component`` | needs-polish | **DUPLICATE** | the same surface as **Shared toast (live)** — the same class. Both rows are `AppSnackBar` in lib/view/widget/common_snak_bar_widget.dart, reached by the single `commonToast` function that all ~271 call sites use. The other row carries the four-type capture set. |
| Shared empty / error / stale states | ``partial/component — EmptyState and ErrorState each adopted in` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared skeletons (AppShimmer) | ``partial/component — adopted in 22 files`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Shared status indicators | ``partial/component — statusPill 5 live sites; StatusBadgeHelpe` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMPONENTS; four captures under evidence/flutter-components-2026-11-09/ |
| Theme switch animation | ``partial/component — wraps the whole app via GetMaterialApp bu` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-FLUTTER-COMP; four captures under evidence/flutter-feedback-2026-11-10/ |
| Loading indicator (Loader / LoadingWidget) | ``partial/component — Loader.showLoader() live at 4 sites`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-P2; four captures under evidence/flutter-components2-2026-11-10/ |
| Routing table | ``partial/component`` | needs-polish | **OUT OF SCOPE** | not a screen: routes/routes.dart is 29 path constants and a List<GetPage> of 17 entries, consumed as data at store_go.dart:37-39. It declares nothing visual at all -- no transition, transitionDuration, curve or custom page builder appears in the file, and GetMaterialApp sets no defaultTransition -- so it contributes neither chrome nor animation. Every screen it names is its own inventory row. |
| Bindings / DI | ``partial/component`` | needs-polish | **OUT OF SCOPE** | not a screen: lib/bindings/ is 11 Bindings subclasses whose dependencies() bodies are only Get.put / Get.lazyPut calls. A grep for Widget or transition across the directory returns zero hits -- no file there builds or configures a widget. Live (AppBinding is the initialBinding) but with nothing to render. |

### Customers and customer management

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Customer list | ``GET customer (customer.index)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WAVE-1; four captures under evidence/wave-1/ |
| Customer grid (card view) | ``GET customer-grid (customer.grid)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-R-07; four captures under evidence/r06-customer-filter/ |
| Customer row actions | ``partial/component (rendered into the DataTable 'action' colum` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Customer status toggle | ``partial/component (DataTable 'status' column) + POST customer` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-P1-WEB; four captures under evidence/web-components-2026-11-10/ |
| Customer filter result fragment | ``GET customer-filter-data (customer.filter.data)`` | deficient | **OUT OF SCOPE** | not a screen: GET customer-filter-data answers HTTP 200 with a JSON-encoded HTML string and HAS NO CALLER -- the customer grid stopped calling it in P2.5-R-07. Nothing renders it, so there is nothing to photograph and no design work is owed. |
| Customer filter field metadata | ``GET customer-filter (customer.filter)`` | needs-polish | **OUT OF SCOPE** | not a screen: GET customer-filter returns application/json and never a view. Its output is already rendered and captured as part of the filter bar (P2.5-PKG-G), so claiming it separately would mean reusing that evidence for a second surface. |
| Create customer | ``GET customer/create (customer.create) + POST customer (custom` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-PKG-E; four captures under evidence/pkg-e-customer-write/ |
| Customer orders (reached by the cart icon) | ``GET customer/{id} (customer.show)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WAVE-13; four captures under evidence/wave-13/ |
| Customer activity timeline | ``GET customer-timeline/{id} (customer.timeline)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WAVE-16 + 16c; four captures under evidence/wave-16c/ |
| Archive customer | ``DELETE customer/{customer} (customer.destroy)`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-PKG-I; four captures under evidence/pkg-i-customer-area/ |
| Edit customer (registered, unimplemented) | ``GET customer/{customer}/edit (customer.edit) + PUT/PATCH cust` | deficient | **BLOCKED** | NOT a missing screen -- a WEB/FLUTTER PARITY GAP, and the inventory description is stale. The routes are NOT registered: routes/web.php:1200 is Route::resource('customer', ...)->except(['edit','update']), applied by P2.5-PKG-C (F-C-04) because CustomerController has neither method and GET /customer/1/edit answered HTTP 500. But a COMPLETE customer-update backend ships today and the Flutter admin already uses it: routes/api.php:267 POST update-customer -> DashboardController::updateCustomerInfo (:9113), writing first_name/last_name/email/mobile/status at :9193-9197, consumed by StoreSyria_app98 lib/utils/base_api.dart:122 through an edit bottom-sheet. REMEDIATION: an owner decision on whether the WEB screen should exist. Building it is new merchant functionality, which routes/web.php:1187-1189 records as unauthorised in Phase 2.5. |
| Abandoned carts list | ``GET abandon-carts-handled (abandon.carts.handled)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-PKG-C; four captures under evidence/pkg-c-abandoned/ |
| Abandoned-cart product cell | ``partial/component (DataTable 'product' column)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-C; four captures under evidence/pkg-c-abandoned/ |
| Abandoned-cart products modal | ``GET abandon-carts-show/{customerId} (carts.show)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-C; four captures under evidence/pkg-c-abandoned/ |
| Abandoned-cart row actions (send mail / send message / delete) | ``partial/component; POST abandon-carts-emailsend (carts.emails` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-I; four captures under evidence/pkg-i-customer-area/ |
| Abandoned wishlists list | ``GET wishlist (wishlist.index)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-PKG-C; four captures under evidence/pkg-c-abandoned/ |
| Abandoned-wishlist product cell | ``partial/component (DataTable 'product' column)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-C; four captures under evidence/pkg-c-abandoned/ |
| Abandoned-wishlist products modal | ``GET wishlist/{wishlist} (wishlist.show)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-C; four captures under evidence/pkg-c-abandoned/ |
| Abandoned-wishlist row actions (send mail / send message / delete) | ``partial/component; POST abandon-wish-emailsend (wish.emailsen` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-I; four captures under evidence/pkg-i-customer-area/ |
| Wishlist create / edit / store / update (registered, unimplemented) | ``GET wishlist/create, GET wishlist/{wishlist}/edit, POST wishl` | deficient | **BLOCKED** | All four routes resolve and none renders a byte. WishlistController::create() (:34) and ::store() (:45) have bodies that are literally `//`; ::edit() and ::update() carry P2.5-PKG-B security guards that REFUSE rather than render. No control on any merchant screen targets any of the four. REMEDIATION: owner decision on whether merchant-authored wishlists are a product feature at all. There is nothing to design until there is something to render. |

### ORDERS

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Order list | ``GET order (order.index)`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WAVE-1; four captures under evidence/wave-1/ |
| Order board (Kanban) | ``GET order-kanban (order.kanban)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-ORDERS; four captures under evidence/ord-repair-2026-11-09/ |
| Order detail | ``GET order-view/{id} (order.view)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WAVE-11; four captures under evidence/wave-11/ |
| Order quick preview (side panel fragment) | ``GET order-preview/{id} (order.preview)`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FRAG; four captures under evidence/web-fragments-2026-11-10/ |
| Order AJAX modal (the eye / Show button) | ``GET orders/order_view/{id} (order.order_view)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-FRAG; four captures under evidence/web-fragments-2026-11-10/ |
| Order grid (card view) | ``GET order-grid (order.grid)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-ORDERS; four captures under evidence/ord-repair-2026-11-09/ |
| Order row actions (DataTable partial) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Order filter bar + saved views | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-P1-WEB; four captures under evidence/web-components-2026-11-10/ |
| Create order | ``GET order/create (order.create); POST order (order.store)`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WEB-SWEEP; four captures under evidence/web-sweep-2026-11-10/ |
| Refund request list | ``GET refund-request (refund-request.index)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WEB-DOCS; four captures under evidence/web-refund-label-2026-11-10/ |
| Refund detail / decision screen | ``GET refund-request/{id} (refund-request.show)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WAVE-11; four captures under evidence/wave-11/ |
| Printable receipt | ``GET order-receipt/{id} (order.receipt)`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-receipt-2026-11-10/ |
| Printable shipping label | ``GET shippinglabel/pdf/{id} (shippinglabel.pdf)`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WEB-DOCS; four captures under evidence/web-refund-label-2026-11-10/ |
| Order note author (metadata partial) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Plan-order bank-transfer review modal (OUT OF SCOPE — Phase 06) | ``GET plan/orders/show/{id} (plan.order.show)`` | unknown | **OUT OF SCOPE** | Phase 06 (SaaS & Super Admin), as the inventory row title itself states. It was reported as BLOCKED only because its audit column says `unknown`, which the generator treats as "needs rendering and classifying" -- the classification was in the row name all along. |
| Top brand/category chart fragment (OUT OF SCOPE — Phase 05) | ``partial/component`` | unknown | **OUT OF SCOPE** | Phase 05 (Marketing & Analytics), as the inventory row title itself states. BLOCKED for the same reason as the row above: an `unknown` audit column, not a technical obstacle. |
| order/create.blade.php and order/edit.blade.php (DEAD) | ``partial/component`` | unknown | **OUT OF SCOPE** | dead views: nothing renders them. OrderController::create returns view('order.createOrder') (:556), a different file, and a repo-wide grep for view('order.create') / view('order.edit') across app/ and packages/ returns nothing. The `'order.create'` that does appear (MerchantQuickActions.php:77) is a ROUTE name, not a view name. |

### PRODUCTS

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Product list (table view) | ``GET /product → product.index`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WAVE-1; four captures under evidence/wave-1/ |
| Product list (grid view) | ``GET /product-list → product.list`` | deficient | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Product editor — create | ``GET /product/create → product.create`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Product editor — edit | ``GET /product/{product}/edit → product.edit`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-PARAM; four captures under evidence/web-param-routes-2026-11-10/ |
| Product detail (read-only) | ``GET /product/{product} → product.show`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PARAM; four captures under evidence/web-param-routes-2026-11-10/ |
| Product row actions (list cell fragment) | ``partial/component — rendered by ProductDataTable::dataTable()` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-ROW; four captures under evidence/web-row-actions-2026-11-10/ |
| Product list filter bar | ``partial/component — included by product/index.blade.php:51`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-P1-WEB; four captures under evidence/web-components-2026-11-10/ |
| Product quick-preview panel body | ``GET /product-preview/{id} → product.preview`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-FRAG; four captures under evidence/web-fragments-2026-11-10/ |
| Variant panels — create side | ``POST /products/attribute_combination → products.attribute_com` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Variant panels — edit/show side (saved variants) | ``ANY /products/attribute_combination_data/edit → products.attr` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Variant panels — rebuild after attribute change | ``PUT /products/attribute_combination/edit → products.attribute` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Variant delete confirmation dialog | ``partial/component — included by edit, show, attribute_combina` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-P1-WEB; four captures under evidence/web-components-2026-11-10/ |
| SKU combination table | ``POST /products/sku_combination → products.sku_combination`` | deficient | **OUT OF SCOPE** | NOT A SCREEN, AND NOT A JUDGEMENT CALL -- two independent measurements. (1) NOTHING CALLS IT: `grep -rn "sku_combination"` over resources/, public/ and packages/ returns ZERO hits, so no view and no JavaScript in the product reaches `POST products/sku_combination`. (2) ITS VIEW DOES NOT EXIST: `sku_combination()` ends `return view('product.sku_combinations')`, and `View::exists('product.sku_combinations')` is FALSE -- `find . -name "sku_combination*"` finds only `sku_combinations_edit.blade.php`. So the route would answer HTTP 500, not a fragment, if anything did call it. THE RECORD IN `routes/web.php`'s `P1-INV-10 (b)` comment -- the block opening "`PUT products/sku_combination/edit` IS GONE", cited by its opening words rather than by a line number, which has already outrun this comment twice -- IS CORRECTED BY THIS: it kept the route on the stated grounds that "its method exists, so it does not 500". The method does exist; its VIEW does not, so it 500s for the other reason. That note was written while removing the PUT sibling, whose method was missing and whose view is the one that survives -- a crossed pair. Removing the route is a contract change this phase is not authorised to make, so it stays and is named in the closure report as a one-line owner decision. Nothing a merchant can reach is affected either way. |
| Attribute-option picker fragment | ``POST /products/attrinbute_option → products.attribute_option`` | unknown | **OUT OF SCOPE** | not a screen: ProductController::attribute_option returns response()->json(...) and never a view. It is called over XHR from product/create.blade.php:848 and product/edit.blade.php:1128 to fill a picker, so its OUTPUT is already rendered and captured inside those screens; photographing it separately would reuse their evidence. |
| Attribute options list (DS pilot) | ``GET /attribute-option/{id?} → product-attribute-option.show`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WEB-FINAL; four captures under evidence/web-p25-final-2026-11-09/ |
| Attribute option create / edit (modal) | ``GET /add-attribute-option/{id?} → product-attribute-option.cr` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-2026-11-10/ |

### Merchant admin NAVIGATION SHELL

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Merchant admin layout (the shell itself) | ``partial/component — the layout for the 85 merchant views that` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-PKG-A-09; four captures under evidence/pkg-a-09/ |
| Sidebar (navigation rail) | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-PKG-A-02; four captures under evidence/package-a/ |
| Sidebar nav tree (items + submenus) | ``partial/component (recursive @include of itself)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-A-02; four captures under evidence/package-a/ |
| Sidebar navigation zones (group headings) | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-PKG-A-02; four captures under evidence/package-a/ |
| Workspace chip (store switcher, sidebar) | ``partial/component; switching posts to POST /change-store/{id}` | premium-already | **PREMIUM VERIFIED** | P2.5-PKG-A-09; four captures under evidence/pkg-a-09/ |
| Header / topbar | ``partial/component`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-A-06; four captures under evidence/package-a/ |
| Command palette (global search) | ``partial/component; data from GET /merchant-search and POST /m` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-PKG-A-07; four captures under evidence/package-a/ |
| Breadcrumb component | ``partial/component (rendered by the layout on every screen exc` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-PKG-A-09; four captures under evidence/pkg-a-09/ |
| Page-header component | ``partial/component`` | needs-polish | **PREMIUM VERIFIED** | P2.5-PKG-A-09; four captures under evidence/pkg-a-09/ |
| Notifications (the bell's destination) | ``GET /merchant-notifications`` | needs-polish | **PREMIUM VERIFIED** | P2.5-WAVE-33; four captures under evidence/wave-33/ |
| Settings popup (vendored, inert) | ``partial/component — included by layouts/app.blade.php:573 on ` | deficient | **OUT OF SCOPE** | the file was deleted: resources/views/partision/settingPopup.blade.php does not exist. layouts/app.blade.php:767 carries the deletion record and tests/Unit/Ui/SidebarActiveStateAndIconographyTest holds the path as DEAD_MODAL. There is nothing left to render or photograph. |
| Footer + script bundle | ``partial/component`` | needs-polish | **PREMIUM VERIFIED** | P2.5-PKG-A-09; four captures under evidence/pkg-a-09/ |
| Design-system opt-in partial | ``partial/component`` | premium-already | **DUPLICATE** | the same surface as **DS theme hook + opt-in partial** — the same file -- resources/views/layouts/includes/store-syria-ds.blade.php -- which the other row already covers as its "opt-in partial" half. Two audit passes listed it in two sections. |

### Stock/inventory reporting + finance/wallet/payout screens

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Stock Reports (3-tab shell) | ``GET stock-reports (reports.stock_report) and the duplicate GE` | needs-polish | **DUPLICATE** | the same surface as **Stock Reports** — the same controller action. routes/web.php:1108-1109 register it as BOTH GET stock-reports (reports.stock_report) and GET /stock-report (stock.report); the inventory's own route column says so. Claimed once, on `_stock_reports__`. |
| Low in Stock — row payload | ``GET /stock-report/low-stock (stockReport.lowStock) — routes/w` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WEB-FRAGMENTS; four captures under evidence/web-fragments-2026-11-10/ |
| Out Of Stock — row payload | ``GET /stock-report/out-stock (stockReport.outOfStock) — routes` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WEB-FRAGMENTS; four captures under evidence/web-fragments-2026-11-10/ |
| Most Stocked — row payload | ``GET /stock-report/most-stocked (stockReport.mostStocked) — ro` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-WEB-FRAGMENTS; four captures under evidence/web-fragments-2026-11-10/ |
| Stock Settings panel | ``POST stock-settings (stock.settings) — routes/web.php:842 (re` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-SET; four captures under evidence/web-settings-tabs-2026-11-09/ |
| Finance dashboard | ``GET /finance (finance.index) — routes/web.php:208`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WAVE-10 + #12; four captures under evidence/wave-10/ |
| Add Balance modal | ``POST /finance/add-balance (finance.add.balance) — routes/web.` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Deduct Balance modal | ``POST /finance/deduct-balance (finance.deduct.balance) — route` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Request Withdrawal modal | ``POST /finance/withdrawal/request (finance.withdrawal.request)` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Withdrawal queue | ``GET /finance/withdrawals (finance.withdrawals) — routes/web.p` | deficient | **REDESIGNED AND VERIFIED** | P2.5-WAVE-10 + #12; four captures under evidence/wave-10/ |
| Withdrawal approve / pay / reject | ``POST /finance/withdrawals/{id}/approve\` | deficient | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Order payment-status update (inline) | ``POST /finance/order-financials/{id}/payment-status (finance.o` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-CLOSURE; four captures under evidence/web-closure-frag-2026-11-10/ |
| Payments Awaiting Review (unreconciled captures) | ``GET /finance/unreconciled-captures (finance.unreconciled.capt` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WAVE-10; four captures under evidence/wave-10/ |

### Merchant dashboard and KPI presentation

| surface | route / kind | audit | state | evidence or reason |
|---|---|---|---|---|
| Merchant dashboard (page shell) | ``GET /dashboard`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-WAVE-3 + 3b; four captures under evidence/wave-3b/ |
| Dashboard overview region (KPI surface) | ``partial/component (included by GET /dashboard)`` | premium-already | **PREMIUM VERIFIED** | P2.5-PKG-A-10; four captures under evidence/pkg-a-10/ |
| Top Category / Top Brand "By Sales" body | ``POST /top-brand-category-chart (routes/web.php:414)`` | deficient | **REDESIGNED AND VERIFIED** | P2.5-PKG-A-03; four captures under evidence/package-a/ |
| x-ss.stat / x-ss.stats (KPI cell + grid) | ``partial/component`` | needs-polish | **PREMIUM VERIFIED** | P2.5-PKG-A-10; four captures under evidence/pkg-a-10/ |
| x-ss.bar-chart | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.attention / x-ss.attention-item | ``partial/component`` | premium-already | **PREMIUM VERIFIED** | P2.5-PKG-A-10; four captures under evidence/pkg-a-10/ |
| x-ss.setup-checklist | ``partial/component`` | premium-already | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| x-ss.progress | ``partial/component`` | needs-polish | **REDESIGNED AND VERIFIED** | P2.5-DS-GALLERY; four captures under evidence/ds-gallery-2026-11-09/ |
| Super Admin dashboard | ``GET /dashboard (type='super admin' branch)`` | unknown | **OUT OF SCOPE** | Phase 06 (SaaS & Super Admin), not Phase 2.5 Merchant Experience |

<!--
Everything ABOVE the marker on the next line is generated from
PHASE-2.5-SURFACE-INVENTORY.md by docs/development/phase-2.5/tools/build-coverage-matrix.py.
Do not edit it by hand: a regeneration overwrites it, and `--check` compares only this far.
Everything BELOW the marker is hand-maintained, and a regeneration carries it over
byte-for-byte. Add such a section below the marker, never above it.
-->
<!-- SS-MATRIX: GENERATED ABOVE / HAND-MAINTAINED BELOW -->

## Inherited from Phase 02 — the un-deferred partials, carried forward BY NAME (`P02-XC-07`, `P02-B4`)

`P02-XC-07`'s `Next action` asked for exactly this and it had never been done: *"Carry the
un-deferred partials (D9/I2, I4/I5, G5, K8-G8/G9, K13-G4, K17 stages 2–3) into the Phase 2.5
register explicitly, so closure is not claimed on them."* Written 2026-12-13 by the integrator.
Before this section, four of those six spellings appeared **nowhere** under
`docs/development/phase-2.5/` — so an item whose whole purpose was to stop a false closure claim was
invisible to the register that would have made the claim.

**This section records them; it does NOT re-assess them.** Each row's verdict column is the
2026-10-25 coverage audit's own wording, quoted, and the last column is only what the matrix says
TODAY — which for two of them is *closed*, so the carry-forward is **four items, not six**:

| audit id | requirement, as the audit worded it | audit verdict (2026-10-25) | where it went | state today |
|---|---|---|---|---|
| `B4` | Improved header | **MISSING** — *"has no row at all"* | `P02-B4` | **OPEN.** The header restyle is the inherited item; the row says in terms that WS B4 must not be reported as fully delivered in Phase 02 terms. |
| `D9` / `I2` | Contextual help / contextual field help | **MISSING** — *"no row (same gap as I2)"* | ledger row `P2-06-10`, acceptance *"help attached to the field it is about via `aria-describedby`, in both languages"* | **OPEN as a register item.** `tests/Feature/Merchant/ContextualFieldHelpTest` exists and was touched again on 2026-12-13; this section does not read a test's existence as closure, which is the standard `P02-XC-07` was written to protect. |
| `I4` / `I5` | Short task-oriented instructions / accessible UI guidance | **MISSING** — *"no row"*, twice | ledger row `P2-06-12` | **OPEN as a register item.** |
| `G5` | Workspace UI preferences | PARTIAL — *"workspace chip/rail exist; no row for UI preferences as a set"* | ledger row `P2-01-11` → `P02-G5` | **CLOSED 2026-12-13.** Re-termed `VERIFIED COMPLETE` in the requirement matrix by the integrator's figure pass — delivered under owner ruling `J53`, measured at 22 passed / 78 assertions. Not new engineering: the row had been engineering-closed with stale descriptive fields keeping a `PARTIALLY IMPLEMENTED` label alive. |
| `K8` (gaps G8/G9) | Orders and order details | PARTIAL — *"status naming fixed; orders/order-detail UX not tracked"* | ledger row `P2-07-6` → `P02-K8` | **CLOSED 2026-12-13.** Re-termed `VERIFIED COMPLETE`; all four Flutter surfaces closed by execution that day. |
| `K13` (gap G4) | Employee permissions in the app | **MISSING** — *"employee permissions in the app: no row"* | ledger row `P2-07-13`, acceptance *"the app hides and refuses what the employee may not do"* | **OPEN as a register item.** |
| `K17` stages 2–3 | Secure authentication behaviour in the app | **MISSING** — *"no row"* | ledger row `P2-07-15`, acceptance *"token handling, logout and refusal behaviour are correct and do not log"* | **OPEN as a register item.** `K17` is the one spelling of the six that was already discoverable here (10 documents mention it), which is why its stages are named rather than the id alone. |

**Why the two closures are stated here rather than left to the matrix:** `P02-XC-07`'s list was
written on 2026-10-25 and nothing re-read it after the matrix moved, so a reader carrying the six
forward today would have re-opened two requirements that are closed — the same direction of error as
every other stale list in this repository, costing work rather than hiding it. The four that remain
open are open **as register items**: none is asserted to be unbuilt, and none may be reported as
delivered without the evidence its ledger row asks for.
