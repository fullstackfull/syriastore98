# Phase 02 — merchant web ↔ Flutter parity

Measured, not estimated.

**Re-measured on Flutter 3.47.8 / Dart 3.13.7** (head `2774a76d`):

```
flutter pub get --enforce-lockfile   exit 0      # blocker B2 CLEARED; pubspec.lock unchanged
flutter analyze                      246 issues · 0 warning · 0 error
flutter test                         1195 PASSED, 0 FAILED        # was 1186, then 1189
flutter build web --release          FAILS — blocker B4, see §6
```

The earlier figures (Flutter 3.41.2 / Dart 3.11.0, 1186 tests) are superseded, not contradicted:
the counts grew because tests were added, and `analyze` is unchanged at 246 with zero errors.

**`flutter pub get --enforce-lockfile` now succeeds**, which settles blocker B2 — it was an
artefact of 3.41.2, as that row suspected. The lockfile is untouched by this phase.

**One SDK behaviour to know about:** `pub get` rewrites `analysis_options.yaml` to exclude the
platform directories. That silently narrows what `analyze` sees, so it is reverted after every
`pub get` and the 246 above is measured without it.

---

## 1. What the Flutter app is

A **merchant / store-owner admin console**, not a shopper app and not a courier app. Five bottom-nav
tabs — Home · Orders · Products · Categories · More
(`lib/core/controller/dashboard_manager_controller/dashboard_manager_controller.dart:15-19`). It
*assigns* orders to delivery boys rather than receiving them, and there is no cart, checkout or
wishlist anywhere in `lib/view/screen/`.

Its auth entry point is `POST /api/admin/adminlogin` and its base URL is
`https://storesyria.com/api/admin` (`lib/utils/base_api.dart:2`). **It must therefore be
benchmarked against the merchant web panel, not against a storefront** — and on several dimensions
it is better than the web panel.

## 2. The shared API surface

**139 endpoint fields** are declared in `lib/utils/base_api.dart` — **138 the app calls and 1
commented out** — all under `routes/api.php`'s single `Route::prefix('admin')->as('admin.')->group(...)`
declaration. The storefront API (`api/{slug}/...`)
is called by **no client in either repository**.

**THIS READ "119 endpoint fields … 118 the app calls and 1" UNTIL 2026-12-18, AND IT HAD DRIFTED
ACROSS SEVERAL READ-DOOR SLICES — the figure-keyed-document hazard CLAUDE.md §3 names.** The
`FlutterParityDocumentIsNotStaleTest` reads the generated manifest and asserts this sentence against
it, so the drift was always a red test, not a silent stale: the recent read doors (INV/PRICE/ORD/
RET/CHAN/ANA-SUMMARY/TAX-RATES read, then the TAX-RATES method WRITE doors) each regenerated the
manifest, and this sentence is reconciled to the measured 135/134/1 in the same commit as the last
of them. Re-measure against the manifest rather than quoting this number; nothing else states it.

**THIS READ "91 distinct endpoint paths … at `routes/api.php:133-387`" UNTIL 2026-12-13, AND BOTH
HALVES WERE WRONG IN THE WAY CLAUDE.md §3 NAMES.** The count was four low — seven live constants
arrived and six commented ones left under ruling `D-31` — and the LINE RANGE is the citation shape
this project has retired: CLAUDE.md's own routing bullet carried `182-436` for the same group,
*both* ends stale against a real `206-506`, which silently excluded 70 lines of admin routes.
`ClaudeConfigurationTest::test_claude_md_cites_the_admin_route_group_rather_than_a_line_range`
guards the instruction file; nothing guarded this document, so it rotted for three weeks in the
section a reader opens to learn what the contract IS.

**95 -> 97 later the same day**, by the two brand/label CREATE constants this lane added to the app
(`addProductBrandUrl`, `addProductLabelUrl`). No server route was added for them — the nine
brand/label doors were already declared inside the admin group and only the two list ones were
reachable from the app — so `server-api-routes.json` does not move with that change.

**97 -> 99 on the same day**, by the two reserved-stock constants (`stockHoldsUrl`,
`stockHoldReleaseUrl`), which between them cover THREE doors: `GET api/admin/stock-holds` lists,
`POST` to the same URI places, and `POST api/admin/stock-holds/{hold}/release` ends one. Again no
server route was added — `INV-002` declared all three with the note that *"no installed copy of the
app calls it yet"* — so `server-api-routes.json` holds at **221** across both changes, which is the
evidence that each is a client reaching an existing door rather than a new surface. The release
constant is written with the server's own `{hold}` placeholder so `ContractChecker` resolves it
exactly; it is the app's only parameterised endpoint constant.

**99 -> 102 on the same day, AND THIS IS THE FIRST DELTA IN THE SECTION WHERE THE SERVER ROUTE COUNT
MOVES TOO — `server-api-routes.json` 221 -> 224.** Every delta above is a client reaching a door
that already existed; these three routes **did not exist**. Both parity items were reported as
residuals by an earlier lane for exactly that reason: the membership tier
(`customer-segments/{id}/tier`) was declared ONLY inside `routes/web.php`'s
`['auth','xss','setlocate','verified']` panel group, and the wave pick list (`order.pick_list`) was a
web GET returning a Blade keyed on `?orders[]=`. So the pair of numbers says which KIND of change a
delta was, and reading the endpoint count alone would not.

The three constants are `customerSegmentsUrl` (`GET /customer-segments`), `customerSegmentTierUrl`
(`GET /customer-segments/{segment}/tier`) and `orderPickListUrl` (`GET /orders/pick-list`). **THREE
FOR TWO ITEMS, AND THE THIRD IS NOT PADDING:** nothing in the app carried a segment id — measured
before either door was written, the string `segment` occurred in three files of `lib/` and in none of
them as an identifier — so a tier endpoint with no list endpoint is a screen a merchant cannot open.
The list door mirrors `CustomerSegmentController::index()`, which has shipped on the web since
`MKT-004`. `customerSegmentTierUrl` carries a `{segment}` placeholder for the same reason the release
constant does, which makes it the app's **second** parameterised constant — the paragraph above says
"only", and that was true when it was written.

All three arrived as **read-only GETs**, and **THIS PARAGRAPH SAID THE WRITE WAS "deliberately not
mirrored" UNTIL 2026-12-15, WHEN `MKT-005` MIRRORED IT** — `POST api/admin/customer-segments/{id}/tier`
now exists beside the GET, on the SAME URI, which is why the endpoint count did not move for it (the
app reuses `customerSegmentTierUrl`, exactly as `stockHoldsUrl` carries two verbs). The reason the
paragraph gave for not mirroring it was real and became the DOOR'S OWN CONTRACT rather than an
argument against building it: the API door is a **partial update keyed on key EXISTENCE**
(`$request->has()`, never `filled()` — `""` is how a merchant clears a benefit and `0` is a real
rank), so a key the phone does not send is not written, and the published-with-no-public-name
invariant is checked on the MERGED state rather than on the request, which makes it stricter than the
web's `required_if`. The original wording, kept because it is what a reader of this section believed: its
handler records why a blank field may mean *"clear this"* there (that form is rendered with the
current values in it), so a phone omitting a key would reproduce the defect `updateTier()` exists to
correct — a merchant re-saving one field and silently taking a storefront label down.

**102 -> 104 on 2026-12-15, AND THE SERVER ROUTE COUNT MOVES AGAIN — `server-api-routes.json`
224 -> 226.** The two constants are `warehousesUrl` (`GET /warehouses`) and `warehouseStockUrl`
(`GET /warehouses/stock`). By the rule the delta above established, the pair of numbers says this is a
new SURFACE: `routes/api.php` held **zero** warehouse routes before this change, while the web panel
has shipped `warehouses.index`, `.stock`, `.allocate`, `.transfer`, `.edit`, `.update` and `.destroy`
since Phase 04. A merchant holding only the app could see a product's total stock and never which
warehouse held it — and `routes/api.php` contains the sentence *"a merchant standing in their
warehouse with a phone"* twice, in prose about other doors, which is the shape of the gap.

**THIS PARAGRAPH SAID THE WRITES WERE ABSENT BY DECISION, AND IT WAS SUPERSEDED LATER THE SAME
DAY.** Kept verbatim, because the correction only reads beside it: *"`warehouses.allocate` and
`.transfer` rest on `lockForUpdate()`, which compiles to **nothing** on SQLite — CLAUDE.md §1's own
measurement — so no test in this repository can fail for the concurrency guarantee those doors would
be published on, and publishing a stock MOVE whose guarantee cannot be measured here is a worse
outcome than publishing neither."* Every clause of that is true and the conclusion does not follow.
See the next paragraph. The two reads are declared
inside the admin group with `['custom.auth', 'AdminApiLog']`, and the installation check runs AFTER
the permission gate so an unauthorised caller learns nothing about whether the dimension exists.
`WarehouseInventory::available()` is **false in production** until an owner runs the migration, which
is why both payloads carry `installed` and the app renders a named not-installed state rather than an
error.

**104 -> 106 ON 2026-12-15, THE WRITE HALF — `server-api-routes.json` 226 -> 228.** The two
constants are `warehouseAllocateUrl` (`POST /warehouses/stock/{product}`, the SET) and
`warehouseTransferUrl` (`POST /warehouses/transfer/{product}`, the MOVE), mirroring the web twin's
own URIs one for one. **They are the first PARAMETERISED warehouse constants** — `{product}` is a
path segment, which `ContractChecker::resolve()` does see, unlike the `?page=` and `?product_id=`
query values the reads take.

**WHY THE PARAGRAPH ABOVE WAS WRONG, IN TWO STEPS.** (1) *These doors implement no concurrency.* They
call `WarehouseInventory::allocate()` and `::transfer()` — the same mutators the merchant web panel
has called since `INV-001`. A second caller of an already-verified mutator adds no unverified
guarantee; what it adds is a gate, a store resolution, four coercions and nine sentences, all of
which the SQLite suite measures exactly as it measures the web twin's. (2) *The evidence the
paragraph named as missing already existed.*
`tests/Support/Security/bin/verify-warehouse-allocation-on-mysql.php` and
`verify-warehouse-transfer-on-mysql.php` were both in this repository when that sentence was written
— the controller's own docblock cited them by name in the same change — and both were re-run on
MariaDB 10.11.14 before the write doors were declared: **18 checks / 0 failures** and **16 checks /
0 failed**, exit 0, with the row lock observed blocking, the conditional decrement affecting zero
rows behind a committed writer, and the derived default never rising.

**109 -> 111 on 2026-12-16 (`GAP-1045`), AND THE SERVER ROUTE COUNT MOVES WITH IT —
`server-api-routes.json` 231 -> 233**, so by the rule this section established, these are new
SURFACES rather than new callers. The two constants are `merchantReleaseNotesUrl`
(`GET /merchant-release-notes`, ruling `J46`) and `myFeaturesUrl` (`GET /my-features`, ruling
`J47`), each spelled exactly as its web twin. `routes/api.php` held **zero** release-note and
**zero** feature-availability routes before this change — measured by grep over the whole file —
while `routes/web.php` has shipped `merchant.release_notes` and `merchant.features` since the
`J46`/`J47` work of 2026-12-02, so an operator could publish what the product now does and every
app-only merchant would read nothing at all.

**`GAP-1045` NAMES THREE SURFACES AND THIS DELTA IS TWO, WHICH IS WORTH SAYING HERE RATHER THAN
LEAVING A READER TO WONDER WHICH ONE WAS DROPPED.** The third — the audience-targeted maintenance
announcements of ruling `J45` — was already closed on BOTH halves: `announcementsUrl` entered this
manifest with `SUPPORT-002`, the app has carried `announcement_screen` since, and
`MerchantAnnouncements::feed()` has matched the audience through `AnnouncementAudience::reaches()`
since the `GAP-1300` fix. Measured and left alone rather than built twice; the gap row is corrected
in `MASTER-PLAN-GAP-REGISTER.md` in the same change.

**BOTH ARE READ-ONLY GETS AND THAT IS NOT A DEFERRAL.** Neither surface has a write on the web
either: a merchant cannot dismiss, acknowledge or hide a release note, because what the platform
told its merchants and when is the record somebody asks for afterwards; and availability is the
operator's decision, so a control implying a merchant could opt in would be a worse answer than
none. **Neither constant is parameterised** — both take `?lang=` as a query value, which
`ContractChecker::resolve()` never sees, so the paths resolve exactly and the payloads are pinned by
`Gap1045ReleaseNotesAndFeaturesContractTest`. **Neither sends a store id**, and for `my-features`
that is a security property rather than a convenience: availability IS per store and the server
resolves it from the authenticated principal, so a store id the phone could pass would be another
tenant's availability — a tenant breach and the targeting disclosure `J47` forbids, in one request.

**WHAT IS STILL NOT PUBLISHED, and this one IS a scope decision:** no stocktake and no adjustment.
Both change `products.product_stock` — HOW MANY units there are rather than WHERE they are — which
is a stock business rule and therefore an owner decision. Allocation and transfer preserve Σ by
construction.

**The authority for the figure is the generated manifest, not this sentence.**
`tests/Support/ApiContract/manifests/flutter-endpoints.json` is produced by
`generate-manifests.php` from the app's own `base_api.dart`, and
`FlutterEndpointManifestTest` pins the count and the whole field-to-path map by hash. The number
above is now **asserted against that manifest** by
`FlutterParityDocumentIsNotStaleTest::test_the_parity_document_quotes_the_generated_endpoint_count`,
in both directions — a duplicated figure is only safe if something checks it, which is the lesson
the eleven stale model-caching docblocks paid for.

This is the contract Phase 02 must not break, and the ways it could:

| Contract property | Why it is load-bearing |
|---|---|
| `ApiResponser::error()` returns **HTTP 200** with `{status: 0, ...}` by default | A handler "hardened" to return a non-200 changes the shape every one of these paths is parsed against |
| **The app clears its session on any 401** | A new 401 on a path the app calls logs the merchant out. This is a user-visible regression, not a hardening win — and it is the single easiest way to break this app from the Laravel side |
| Sanctum tokens never expire and carry `['*']` | There is no refresh path for this client. See `docs/security/P01-TOKEN-EXPIRY-PROPOSAL.md` before touching token lifetime |
| Lynomia Chat | `lib/view/widget/powered_by_lynomia.dart` on the login screen. Behaviour preserved; placement is an owner decision, not a bug |

**Phase 02 has changed no Laravel API handler, no route, no middleware and no response shape.** The
web work so far is presentation (`resources/views/**`, `public/css`, `public/js`) plus one additive
read-only count in `HomeController`, which is a web-session controller the app never calls.

## 3. Feature parity matrix

Legend — **Web**: the merchant panel. **Flutter**: the app. *parity* = both can do it;
*web-only* = deliberately stays on the web; *gap* = the app should have it and does not.

| Area | Web | Flutter | Verdict | Note |
|---|---|---|---|---|
| Login / logout | session | `/adminlogin`, `/adminlogout` | **parity** | different mechanisms, same capability |
| Dashboard summary | redesigned in P2-02 | `/dashboard`, `/staticsdata`, `/Top_orders` | **parity** | both surfaces now state each figure's period and withhold order money from staff without the order permission — G3 closed 2026-10-28. The app's wording is taken from the web's own `<x-ss.stat :period>` values (`all time`, `in this store`) so the two read the same. |
| Orders list / view | yes | `/orderlist`, `/vieworder` | **parity** | **Both sides now name all NINE `delivered_status` values.** The web dashboard's honesty pass came first (P2-04-2); the app said "unknown" for 7 and 8 until P2-07-6. ~~**The SERVER still does not**: `Order`'s `order_status_text` defaults to `__('Pending')` and is overwritten only for 0–6, so the API reports a Pre Order to the app as Pending — ledger F29, a public-response change and an owner decision.~~ **STRUCK 2026-12-13 — STALE SINCE 2026-10-26, WHICH IS BEFORE MOST OF THIS DOCUMENT WAS WRITTEN.** F29 was fixed on the owner's written approval the same week: `Order::order_detail()` now maps 7 and 8 from `HomeController::ORDER_STATUS_PARTIALLY_PAID` / `ORDER_STATUS_PRE_ORDER` to the web panel's own strings, so all nine are named on BOTH sides. `order_status` still carries the numeric value unchanged, and F154 then added `order_status_key` and `order_status_label` beside the text rather than touching it. The ledger row (`F29`) records the fix and the all-nine test; this row went on asserting the defect, which is the class of staleness that sends a lane to rebuild finished work. |
| Order status change | yes | `/orders/update-status` | **parity** | |
| Order notes | yes | `/orders/notes/create`, `/orders/notes/delete` | **parity** | |
| Manual order entry | yes | `/createOrderViaApi` | **parity** | |
| Assign order to a delivery boy | yes | `/assignOrders` | **parity** | |
| Products CRUD | yes | `/productlist`, `/addproduct`, `/updateproduct`, `/deleteproduct`, `/viewproduct` | **parity** | |
| Product brands / labels | yes, full CRUD | `/productbrandlist`, `/productlabellist` (read) + `/addproductbrand`, `/addproductlable` (create, 2026-12-13) | **parity for the form, web-only beyond it** | The server declares NINE brand/label routes inside the admin group; the app reaches the two list ones and the two create ones. **Rename, delete and the status/popular toggles stay web-only ON PURPOSE** — the app surface is the product form's picker, not a taxonomy manager, and a half-built manager is worse than an honest absence. Creating is the one act a merchant cannot defer: before this a store with no brands showed an empty picker and sent them to the web admin mid-task. The create doors gate on `Create Product Brand` / `Create Product Label`, which are NOT the list permissions, so the dialog renders the server's own refusal rather than a retry. |
| Product search | yes | `/searchproduct`, `/searchProductsByName` | **parity** | |
| Reserved stock (holds) | yes, `stock-hold` index / store / release | `/stock-holds` (read + place), `/stock-holds/{hold}/release` (2026-12-13) | **parity** | The three admin doors shipped with NO client at all — their own route comments in `routes/api.php` said so, and a set difference of the two manifests found them among the admin routes nothing in the app read. The app now shows the nine figures, releases a hold and places one. **All four parameters are query-string, on the POSTs too** (`StockHoldApiController` reads `$request->query(...)`), so a body `store_id` selects nothing and the client appends them to the path; `variant_id` is OMITTED at 0, because the service reads 0 as a variant that does not exist. The read door's `Manage Products` and the write doors' `Edit Products` are carried to the screen rather than flattened: a merchant holding only the read half is offered no Release and no reserve action, and a refusal keeps the server's own sentence. |
| Categories | yes | `/categorylist`, `/addcategory`, `/updatecategory`, `/deletecategory` | **parity** | |
| Customers | yes | `/customerlist`, `/AddCustomer`, `/update-customer`, `/destroyCustomer` | **parity** | |
| Delivery boys | yes | `/deliveryboysIndex` + 4 more | **parity** | |
| Coupons | yes | `/couponlist`, `/addcoupon`, `/updatecoupon`, `/deletecoupon` | **parity** | |
| Taxes, shipping | yes | `/taxlist`, `/shippinglist` + CRUD | **parity** | |
| Reviews | yes | `/reviewlist`, `/reviewstatus`, `/addreview` | **parity** | |
| Wallet | yes | `/wallet/transactions`, `/wallet/add-balance`, `/wallet/deduct-balance` | **parity** | money paths — any change is an escalation |
| Notifications | **inbox + bell badge (P2-06-3)** | `/notification` + FCM (`/store/fcm-token`) | **parity on the inbox AND on the unread count since 2026-12-13; Flutter still ahead on PUSH** | Both now read the same `store_notifications` rows. The app keeps what the web does not: Firebase push. **The `is_read` asymmetry §7 recorded is CLOSED** — `GET api/admin/notification` carries an additive `unread_count` beside the unchanged `count`, and the app reads it as authoritative (`NotificationReadState.unreadCountIn`), falling back to its device-local subtraction only when the key is ABSENT, never treating absence as zero. `notification/mark-as-read` and `/mark-all-as-read` give the app the clearing action the web had. |
| Store switching | header switcher | `/changestore`, `/getStoreInfo` | **parity** | |
| Language / currency | yes | `/getAvailableLanguages`, `/updateStoreLanguage`, `/getCurrenciesApi` | **parity** | |
| Plans / subscription | yes | `/indexAllPlan` | **partial** | viewing only |
| **Theme builder, CMS pages, blog** | yes | — | **web-only, correct** | Phase 03 scope; complex editors belong on a large screen |
| **Reports / analytics** | yes | `/staticsdata` only | **web-only, correct** | Phase 05 scope |
| **Staff and permissions admin** | yes | — | **gap, deliberate for now** | see §5 G4 |
| **Global search** | neither | `/searchdata` exists | **gap on web** | the app already has a search endpoint the web panel does not use |

**Conclusion: the app is at functional parity on the daily operational surface.** The gaps are not
missing CRUD; they are the four UX/behaviour items in §5.

## 4. Where the app is better than the web panel, and should not be "upgraded" away

Measured, and worth stating because a modernisation pass can destroy these by accident:

| Strength | Evidence |
|---|---|
| **Loading / shimmer** | `lib/view/new_widgets/shimmer.dart`, 668 lines, theme-aware **and** RTL-aware, imported by 20 files — the strongest UX artefact in either repository |
| **Empty and error states** | `lib/view/widget/error_empty_state.dart`, imported by 15 files; `SliverFillRemaining` so pull-to-refresh still works on an empty list |
| **Pull-to-refresh** | 17 files |
| **Translation parity** | `en.dart` / `ar.dart`; no key present in en and missing from ar. **P2-07-6 added 13 keys to each**: statuses 7 and 8, an unrecognised-status label, and the nine status descriptions that had been ARABIC STRING LITERALS with no `.tr` — so an English merchant read them in Arabic. Translation parity by key count had not caught that, because the strings were never keyed at all. |
| **Push notifications** | FCM wired in the app; the web has nothing equivalent **and was not given a timer instead**. An interval on every admin page is a request per merchant per tab per interval, forever, for a number that changes when an order arrives — which the merchant sees on the next page they load anyway. Live updates on the web are a push channel (the same Firebase path `StoreNotificationService` already uses), not a poll added quietly. |

## 5. The real gaps, and their state

| # | Gap | Severity | State |
|---|---|---|---|
| **G1** | **RTL was inert.** `flutter_localizations` was declared and never wired, so the ambient `Directionality` was LTR while Arabic was both the default and the fallback locale. Every `*Directional` call resolved the wrong way; Material's date pickers and selection menus rendered English. | **P0** | **FIXED** (`3c45fbf`). Two tests, both bite. **The RTL visual pass over the screens is NOT done and needs a device** — see §6. |
| **G2** | **Avatar fallback fetched from the upstream vendor's demo server** (`apps.rajodiya.com`), on two production screens. Availability dependency, traffic/IP leak, another company's demo face. | **P1** | **FIXED** (`e69f531`). Host-level guard test. |
| **G3** | **The app's dashboard has not had the honesty pass the web one just had.** No period on its figures, and no permission gate on money. The web now withholds order value from staff without `Manage Order`; the app shows whatever `/dashboard` returns. | **P1** | **CLOSED [2026-10-28]** by P2-07-13 + P2-07-9. **THE ESCALATION THIS ROW CALLED FOR WAS ANSWERED BY THE OWNER**, who authorised the API change in writing with conditions — additive only, no existing field removed or retyped, permissions bound to the current store, Laravel to enforce for real, and *never* a 401 for a permission denial. All five are met and each is pinned by a test. Server side: `api/admin/adminlogin` additively returns `permissions` + `user_type`; `dashboard` resolves the grants once and **withholds** order counts, `recent_order[].final_price`, `coupons[].discount_amount`, the top-product list (it carries `cost_price`) and the order chart. Client side: the tiles state their period, the "Total Sales" **count** is relabelled "Total Delivered", and a withheld figure renders an em dash with a spoken reason instead of `0`. **Nothing answers 403 on this path and nothing answers 401** — fields are omitted, so no shipped client sees a new status code. |
| **G4** | **Zero accessibility affordances.** `grep -rn "Semantics(\|semanticLabel" lib` → **0** across 198 files. Icon-only controls (the 5-tab bottom bar, the 6-item popup menu, the password-visibility toggle) expose no label to TalkBack or VoiceOver. | **P2** | **PARTLY CLOSED, AND THE FIGURE IN THE GAP COLUMN IS NO LONGER THE MEASUREMENT — re-measured 2026-12-02.** The `0` is now **60** hits across **203** `lib/*.dart` files, and **all three named controls are covered**: `dashboard_manager.dart` (the 5-tab bar) 3, `pop_up_menu.dart` 1, `app_txt_field.dart` (the password toggle) 5. So the row as written would send a lane to build what exists on exactly the controls it names — the `GAP-305` mis-dispatch shape. **What is genuinely left is the BREADTH, not the three exemplars:** the 60 sites sit in roughly 20 of 203 files, with the density in `add_new_product_screen.dart` (10) and `new_coupon_bottomsheet.dart` (7), so the sweep across the remaining screens is the open work. The `0`/`198` is kept struck-through rather than overwritten because it is what the P2 severity was set against. |
| **G5** | **The same order status is a different colour on the two surfaces, and the web's own two surfaces had drifted first.** P2-04-4 found the dashboard's "Latest orders" card and the order list disagreeing about four of the nine statuses, and fixed that by giving both one source (`App\Support\OrderStatusTone`). The web now has **five semantic tones** — warning, success, danger, info, neutral — while the app's `order_status_badge.dart` gives each status **its own hue**: 3 Return purple (web: danger), 5 Picked Up cyan (web: info), 6 Shipped amber (web: info), 7 Partially Paid indigo (web: neutral), 8 Pre Order brown (web: neutral). Both sides are internally consistent, both are above AA on their own surface, and both name the status in text — so nothing is unreadable or ambiguous. What a merchant loses is recognising a status by its colour when moving between app and web. | **P2** | **DECIDED AND CLOSED [2026-12-06] — the app keeps its nine hues, the web keeps its five tones, and the divergence is ACCEPTED rather than open.** Taken as a UI judgement under this phase's autonomous authority (not a business rule, a price, a permission or an API shape) and recorded in full, with both tables re-read from source, at `StoreSyria_app98/docs/development/G5-ORDER-STATUS-COLOUR-PARITY-DECISION.md`. Two things the re-measurement changed: the count is **five** statuses that differ, not four (`GAP-269` had repainted the app's light borders after this row was written), and the parity carrier is named — **the TEXT, which both surfaces already have for all nine**, with a tenth code answering `status_unrecognised` rather than a raw key, so colour is a redundant cue and WCAG 1.4.1 is satisfied on each surface independently. No pixels change on either side. This row stays here with its measurement because the decision is the useful artefact, not the gap. |
| **G7** | **The two surfaces disagreed about "out of stock", and the app was the wrong one.** The web reads `products.stock_status` only when `track_stock == 0`; for a tracked product it derives the badge from `product_stock <= out_of_stock_threshold` (`list.blade.php:115-129`). The app read the column unconditionally — and that column is written only from merchant input at create/update and **never recomputed when stock drains through an order**, so a sold-out tracked product still carries `in_stock`. The web said Out of stock; the app said In stock. | **P1** | **FIXED [2026-10-28]** (P2-07-10). One rule in `lib/core/stock/stock_state.dart`, used by the list card and the detail screen, matching the web line for line; the per-store threshold is reported additively on `productlist`. 10 client tests + 3 server tests, three guards bitten. **Variant products are NOT part of this gap** — the web prints `-` and "In Variant" for one too, so the app's `stock: -` was already parity. ~~**Stated limit:** the detail screen uses threshold 0, because the detail response does not carry the setting.~~ **STATED LIMIT LIFTED 2026-12-02, WITH NO API CHANGE — AND IT WAS NEVER A RESPONSE GAP.** Measured in the app: the key was already on the wire and already parsed (`ProductModel` reads `out_of_stock_threshold`); what was missing was the lift into the controller. `getProductData()` took `currency_symbol` off the parsed response and nothing else, so `outOfStockThreshold` had exactly **two** writers — a cached read at `onInit` and two resets to 0 — and was therefore **0 on every path with no cache**: a fresh install, any launch after storage was cleared, and worst, immediately after `resetForStoreChange()`, which clears the cache and calls that method, i.e. **exactly when the threshold changes**. It is now assigned from the response in that method (`product_controller.dart`, verified at integration). **Why it was invisible:** 0 is also the setting's own default, so every surface compared against a real-looking value. The cost while it stood was a product reading "Out of stock" on the list and "In Stock" on the detail **one tap apart**. **And the variant clause stays true for the PARITY question while the contradiction it was hiding did not:** the web prints `-` and "In Variant" too, so `stock: -` was parity — but the app rendered `Multiple Variants · Out of Stock` in an ACCENT-coloured pill, identical at parent stock 0 and 99, and the detail screen printed the raw column `in_stock` to the merchant in a grey pill in both languages. Both fixed and pinned; neither was a parity defect, which is why this row could be true and the screens still wrong. |
| **G8** | **The merchant web order list and detail page name which path created an order; the admin app does not show it — although it now RECEIVES it.** P2-04-11 added `orders.order_source` and stamped all fifteen first-party writers, so the fact is recorded for every order created from now on. **MY FIRST VERSION OF THIS ROW SAID THE DATA REACHES NO API RESPONSE, AND THAT WAS WRONG** — independent review found that three handlers serialise WHOLE `Order` models rather than an explicit key list, so each already carries `order_source` per order: `GET api/admin/orderlist`, `POST api/admin/searchdata` (type=order), and `POST api/{slug}/loyality-program-json`. What IS withheld on purpose is narrower than I recorded: the `order_source_label` accessor is kept out of `Order::$appends` (so no translated label is serialised anywhere), and the order-DETAIL response is unchanged because `OrderController::order_view` reads the source itself instead of through `Order::order_detail()`, which builds the web array **and** that response. | **P3** | **CLOSED ON ALL FOUR SURFACES [verified by execution 2026-12-13].** `orderlist` (the card's chip), `vieworder` (`order_source` added in the HANDLER, not in `Order::order_detail()`, so a shopper's own order detail is not widened), `customer/orders` (per order row) and `Top_orders` (two edits — the `select()` and the literal array it maps each row into). The client half renders the same `orderSourceChip` on all four, with the full label vocabulary in both languages. Driven, not read: `NotificationReadStateAndOrderSourceKeysContractTest` asserts each key with its VALUE, and `ShippedClientResponseKeysContractTest` now drives all four against the Flutter repository's own published block. **The bullet below is the history that explains the shape and is kept for that; it is no longer the status.** ~~OPEN BY DESIGN, AND CHEAPER TO CLOSE THAN STATED [2026-10-28].~~ Because `orderlist` already carries the raw column, closing this for the app's order LIST is **client-side only** — a label map in `lib/`, no server change at all. The detail screen would additionally need one key on the detail response, which is the piece that remains a deliberate decision rather than a side effect. **Nothing is broken meanwhile:** an added key cannot change the presence or type of any key a named-key reader already looks for, there is no `assertExactJson` anywhere in `tests/`, and `--testsuite=Contract` (26 pass at the time; 138 on 2026-12-13) asserts the wire format the shipped app depends on. The three handlers are **deliberately not narrowed** to explicit key lists — removing keys from a live list response would be a real break, where widening one is not. Note that `createOrderViaApi`, the app's OWN order writer, stamps `manual`, so orders the app creates are correctly attributed even while the app cannot display the attribution. |
| **G9** | **The merchant web order detail names who wrote each note; the admin app does not.** P2-04-6 added `order_notes.created_by` and both human note writers record it — the web form and the app's own `AddOrderNote` endpoint — so the fact is captured for every note typed from now on, including notes typed IN the app. It reaches no response: `AddOrderNote` returns an explicit key list (`id, order_id, customer_id, note, note_type, status, created_at`) and the slice deliberately did not add to it, because that payload is parsed by the shipped app. A test pins the exact key set so the omission is a decision rather than a drift. | **P3** | **CLOSED [verified by execution 2026-12-13], and the honest-absence rule travelled with it.** `GET api/admin/vieworder` carries `author_name` on every `notes` row, resolved on the server by `OrderNote::authorNameFor(?User $viewer)` — an instance method taking the AUTHENTICATED principal, never a request value, which answers a name only when `created_by` is set, the user still exists, and the author is inside the viewer's tenant or the viewer is the platform operator. It is `null` and never `""`, and the app renders `note_by` only `if (note.authorName != null)`, so an unattributed note shows no dangling "by". **`AddOrderNote`'s own explicit key list is still unchanged** — the key is on the detail read, not on the write echo the shipped app parses. ~~OPEN BY DESIGN [2026-10-28].~~ The original reasoning, kept because the four unattributed cases are still real: four kinds of note carry no author (older than the column, system notes, the generated "Order created" notes, and notes whose author cannot be named) and the app must render those as unattributed rather than guessing — the same rule the web partial applies. **Nothing is broken meanwhile:** the app shows notes exactly as before. |
| **G6** | **P2-03-8 organised the WEB product editor into basic and advanced fields; the app's `add_new_product_screen.dart` (1111 lines) is still one flat run.** Measured against the app's own screen rather than assumed: it renders name, description, category, price, sale price, cost price, stock, `tax_id`, `shipping_id` and `product_weight` — so **three of the six fields the web just collapsed exist on the app too** (`tax_id`, `shipping_id`, `product_weight`) and would benefit from the same grouping. Two do **not exist in the app at all**: `brand_id` and `label_id`, which is a field-coverage gap in the app's favour of the web, separate from the grouping question. Also note the app already carries the web's `cost_price` rule — `'Cost price must be less than or equal to price.'` — so **F58 will bite the app's create screen too** the moment it posts against a migration-built database. | **P2** | **OPEN, and correctly out of this slice.** P2-03-8 changed no API contract and no payload key, so the app is unaffected today and the Contract suite was unmoved by it (26/26 then; 138 passed on 2026-12-13). Closing it is a Flutter UI slice with its own device verification, and it should wait for the owner's F58 decision — grouping a create screen whose create cannot succeed would be polish over a broken path. |
| **G10** | **A SERVER CHANGE SHIPPED WITHOUT ITS CLIENT HALF, AND NEITHER REPOSITORY'S CI COULD SEE IT.** P1-SEC-46 made `api/admin/viewproduct` **omit** `cost_price` for a principal that does not hold `Manage Products` — correct, and the sibling `productlist` endpoint had always gated it. That shipped to Laravel `main` in PR #124 (`230d2e12`). Flutter `main` still rendered the row, and `ProductModel` parses the absent key through `formatPriceRaw(null)`, which returns an **empty string** rather than null — so it did not crash, it drew a labelled blank followed by the currency symbol, reading to a merchant as **"this product costs nothing"**. Found by diffing the two repositories against each other after the server half merged; Laravel's CI cannot see the Flutter client, and Flutter's CI cannot see the API. The Contract suite pins paths and parameters, not which keys a response omits under a permission. | **P1** | **CLOSED [2026-11-02]**, Flutter PR #6 (`94cdcdb0`). The row is wrapped in `if (costPrice.trim().isNotEmpty)` with its own divider — **the same test the `sale_price` row above it already used**, so the screen has one shape rather than two. A merchant who *does* hold the permission sees it unchanged. A second, pre-existing defect surfaced in the same file: `product_detail_screen` asks for `'cost_price'.tr` while `add_new_product_screen` asks for `'costPrice'.tr`, and only the second spelling was in either translation map — so that screen rendered the **raw identifier** to the merchant, in **both** languages. Both keys now exist. **The gap worth carrying forward is the method, not the fix:** nothing in either pipeline asks "does the client still render every field this response may omit?", and this one was caught by hand |

## 5b. RTL — measured for LAYOUT this cycle

The RTL visual pass was recorded as blocked for *"no device, no emulator, no Flutter rendering"*.
**Two of those three have changed.** A widget test is not a mock: `pumpWidget` builds, lays out and
paints through the same RenderObject tree a device uses, and `tester.getRect()` reads the resolved
geometry — which is what *"does it mirror"* actually asks.

A census of `lib/view` found only **seven files** using a direction-blind alignment or padding, and
**five of those shapes were defects**:

| file | was | why it mattered |
|---|---|---|
| `customers_details.dart` | `Alignment.centerLeft` on the `latest_order` and `personal_data` headings | an ARABIC heading pinned to the physical left of its row |
| `top_orders.dart` | `EdgeInsets.only(right:)` margin; `centerLeft` date | an RTL row spaced from the wrong side |
| `app_txt_field.dart` | `EdgeInsets.only(left: 8, right: 12)` | the field suffix's inset did not follow the text |
| `common_drop_down_widget.dart` | `EdgeInsets.only(right: 4)` | the chevron flush in Arabic, gapped in English |

`invoice.dart` and `product_widget.dart` are deliberately left alone: an invoice is a printed
document with its own direction, and `product_widget`'s two are a default parameter and a numeric
column.

`test/localization/rtl_mirroring_test.dart` asserts the painted geometry is a **mirror** rather
than merely different — the start inset equal, the physical sides swapped — plus that the OLD shape
does **not** mirror (so the difference is a measured fact, not a claim), plus a "did it move" case
so a centred layout cannot pass by symmetry, plus a comment-proofed ratchet over the four files.

**Still not verified:** no Flutter screen has been SEEN. See §6.

## 6. What cannot be verified here, stated plainly

- **No device, no emulator, no Flutter screenshot.** Everything claimed about the app is from
  `flutter analyze`, `flutter test` and reading the source. **No screen of this app has been seen
  rendering**, by me or by anything in this container. The RTL visual pass G1 unblocks is therefore
  outstanding, and it is the larger half of that item.
- ~~**`flutter pub get --enforce-lockfile` fails** on Flutter 3.41.2; a plain `pub get` resolves by
  moving five SDK-pinned packages. An SDK-version artefact, and `pubspec.lock` is deliberately not
  committed.~~ **STRUCK 2026-12-02 — STALE IN BOTH CLAUSES, AND THIS DOCUMENT ALREADY CONTRADICTED
  ITSELF ABOUT IT.** Its own §0 header reads `flutter pub get --enforce-lockfile   exit 0   # blocker
  B2 CLEARED`, and §1 says in terms that the command *"now succeeds, which settles blocker B2"* — so
  the stale sentence sat eleven screens below the measurement that refuted it, in the section a
  reader opens precisely to learn what cannot be checked. **Both clauses are now false:** the pinned
  toolchain is **3.47.7**, not 3.41.2 (`.github/workflows/ci.yml`, `FLUTTER_VERSION`), and
  `pubspec.lock` **is committed** — `git ls-files pubspec.lock` returns it in `StoreSyria_app98`.
  `CLAUDE.md` §3 records the whole app verifying in place on that toolchain with the lockfile
  byte-identical. **The lesson is the one about WHERE a stale line lives:** a "cannot be verified"
  list is read as a standing constraint rather than a dated snapshot, so it is the worst place for a
  measurement to rot — nobody re-drives an item they have been told is impossible.
- **Syncfusion charts licence.** `syncfusion_flutter_charts ^34.1.32` is used by the statistics
  screen with **no `registerLicense` call anywhere**. Commercial, and without a key it renders a
  licence banner in release builds. **An owner decision; it blocks release of that screen, not
  engineering.**


---

## 7. Contract compatibility — unchanged, and checked

Nothing in this phase altered an API response shape, a status code or a route the app calls.

- **The Contract suite passes: 138 tests, 1,193 assertions — measured 2026-12-13. It read 26/83
  when this line was written and NOTHING ASSERTS IT, so re-run the suite rather than quoting this
  number.** It replays a committed artifact of Lynomia's real producer output through this side's
  real ingress, so a drift between the two repositories fails it.
- **The store switch changed verb on the WEB route only** (`change.store`, GET → POST). The app
  calls the API sibling, `POST /api/admin/changestore`, which was already POST and is untouched.
- **No new 401 on any path a client calls.** The shipped app force-logs-out on any 401, so the new
  endpoints answer 403 for a permission refusal and 404 for an unreadable row — never 401 — and the
  authorization tests assert exactly that.
- **The new endpoints are web-only** (`order-preview/{id}`, `product-preview/{id}`,
  `merchant-search`, `notifications` and its three siblings), inside the authenticated admin
  group, and no client in either repository calls them. The app's own product read stays
  `/api/admin/viewproduct`, untouched.
- **NOTIFICATIONS ARE THE ONE PLACE THE TWO CLIENTS SHARE A TABLE, and the API was untouched in
  P2-06-3.** It reads the same `store_notifications` rows the app reads through
  `GET api/admin/notification` (`Api\DashboardController::noti`), with no schema change and not a
  line changed in that handler at the time. Two consequences were stated, **and the gap the second
  one named is now CLOSED — P02-K12, verified by execution 2026-12-13:**

  - **That endpoint's `count` is a TOTAL, not an unread count**, and it still is. The app derived
    its badge by diffing it against a previous total stored on the device
    (`NotificationController._calculateUnreadCount`) and never read `is_read`. Narrowing `count`
    to mean "unread" would have changed that arithmetic in an installed binary, so `count` was
    **left exactly as it is** — which is why this bullet is not struck.
  - ~~**a merchant who clears their notifications on the web will NOT see the app's badge clear**~~
    **— CLOSED, and closed ADDITIVELY rather than by the breaking change this bullet contemplated.**
    `noti()` now answers an additive `unread_count` **beside** `count`, derived from the SAME
    `$scope()` closure as the list and the total, so all three answer about one set: the rows of
    this store, of the types this caller may read. The app reads it as authoritative and falls back
    to the device heuristic only when the key is **ABSENT** — never treating absence as `0`, which
    would clear a real badge on the first refresh against a server that has not been widened. The
    web's clearing action reached the app in the same change (`notification/mark-as-read`,
    `notification/mark-all-as-read`), so a merchant who clears on either surface sees the other
    agree. Asserted by `NotificationReadStateAndOrderSourceKeysContractTest` and, since 2026-12-13,
    driven by `ShippedClientResponseKeysContractTest` against the app's own published key block.
- **The concurrent-edit token is opt-in by design.** A save with no `ss_last_seen_at` is not
  refused, precisely so the API and the Flutter app — which post the product form without it —
  keep working unchanged. That is asserted by a test rather than assumed.
- **The concurrent-edit refusal's SHAPE is the web page's shape, and it adds no new one.** It
  returns `['flag' => 'error', 'msg' => …]`, which is what every other refusal in
  `ProductController::update` already returns and what `product/edit.blade.php`'s `$.ajax` handler
  already reads. A client that posts no token never reaches it; a client that does would receive a
  body it can already parse. The earlier `redirect()->back()` would have been the new shape — and
  on the web page it produced a blank error toast, which is how it was found.
