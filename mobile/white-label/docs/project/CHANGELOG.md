# Changelog

Chronological, newest first. Documentation-only commits are grouped under "docs". Commit ids are on branch `claude/nice-babbage-5zey5s`.

## 2026-12-22 — The order pages on Store Syria

The order page, its tracking steps and the cancel button now read `api/v1`
(`StoreSyriaOrderDetailsRepository`, GAP-V1-10 closed on the platform). The tabs
of the history are filtered by the server, so their page counts are right.
Amounts are the server's recorded figures. The tracking page prints the number
on the shopper's order instead of the platform's internal id, and an order
without lines says so instead of stopping with an error.

## 2026-12-21 — Phase 07 Stream B (AB-09): product-detail adapter (B11 keystone)

Added `StoreSyriaProductDetailsRepository extends ProductDetailsRepository`:
`get(slug)` → `GET api/v1/{slug}/products/by-slug/{slug}` (the B01 door, body ==
`CatalogueController@show`) translated into the `ProductDetailsModel` body. Every
field the model parses WITHOUT a null guard is supplied in the exact type it
needs — `variant_product` (int), `attributes` (`cast<int>`→list), `unit_price`/
`discount` (double from the v1 prices), `purchase_price`/`shipping_cost` (0.0 —
not customer-facing on detail; authoritative at cart/checkout), `request_status`
(1) — and each variant carries the numeric v1 `variant_id` so a later variant
add-to-cart can send it (GAP-V1-09 bridge). GAP-V1-05 is now closed end to end
(backend slug door + app adapter). Tests:
`store_syria_product_details_repository_test.dart` 2 passed; analyze clean;
config-selected, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): loyalty adapter (B10)

Added `StoreSyriaLoyaltyRepository extends LoyaltyPointRepository`: `getList` →
`GET api/v1/{slug}/loyalty` (`ApiController@loyality_program_json`,
customer-scoped) returning `{point, reward_history: <paginator>}`, mapped into
`LoyaltyPointModel` — `total_loyalty_point` = the parsed balance, each
reward-history order row → a `loyalty_point_list` entry (`credit` = that order's
reward points, `transaction_type: order_reward`). Per-row `balance` is 0 (the
model hard-derefs it; v1 exposes no per-transaction running ledger — the
aggregate is `total_loyalty_point`); existing loyalty rules/eligibility stay the
server's. `convertPointToCurrency` and the referral feature have no v1 door and
stay on the legacy adapter (unavailable surfaced honestly). Tests:
`store_syria_loyalty_repository_test.dart` 3 passed; all 58 store_syria_v1
adapter tests green; analyze clean; config-selected, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): orders + cancel adapter (B09)

Added `StoreSyriaOrderRepository extends OrderRepository`: `getOrderList` →
`GET api/v1/{slug}/orders` (WorkDo `ApiController@order_list`, a Laravel
PAGINATOR, customer-scoped server-side) mapped into the app's `OrderModel`
(`{total_size, limit, offset, orders:[...]}`). WorkDo does not filter by the
app's status tab, so the adapter filters client-side (delivered =
`delivered_status == 3`, else ongoing); `order_amount` carries the real order
total (`final_price`) while the per-order discount/shipping/extra breakdown — not
present in the list door — is 0 (it lives on the order-detail door). An empty
history maps to an empty order list, not an error. `cancelOrder` → `POST
orders/cancel {order_id}`. The order-detail screen and a dedicated tracking feed
have no standalone v1 doors wired yet and stay on the inherited legacy adapter
(follow-up). Tests: `store_syria_order_repository_test.dart` 4 passed; analyze
clean; config-selected, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): splash/config adapter + payment discovery (B08)

Added `StoreSyriaSplashRepository extends SplashRepository`: `getConfig` →
`GET api/v1/{slug}/config` (`BootstrapController@config`) synthesised into a
valid `ConfigModel` body — the FOUNDATIONAL bootstrap the app needs to boot
under v1. It provides the fields the splash controller hard-requires (a
one-entry `currency_list` whose id matches `system_default_currency`, which the
controller iterates to pick the default; `base_urls` for image resolution; and
`unit`, whose parse is an unguarded `.cast<String>()` — caught by the test).
**B08 payment discovery:** `cash_on_delivery: true` (COD is the one approved
live path) and `digital_payment: false` (gateway/digital payment stays
owner-gated / sandbox-only, no live transaction offered). The richer v1
`GET payment-methods` list is authenticated + cart-scoped (unavailable at
splash), so COD selection is driven by this flag and the COD placement is
`StoreSyriaCheckoutRepository` (B07). Tests:
`store_syria_splash_repository_test.dart` 2 passed; analyze clean;
config-selected, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): checkout + COD adapter (B07) — purchase journey connected

Added `StoreSyriaCheckoutRepository extends CheckoutRepository`:
`cashOnDeliveryPlaceOrder` resolves the selected `addressID`/`billingAddressId`
via `GET addresses` and builds `place_order`'s `billing_info` from the numeric
geo ids (firstname, billing_user_telephone, delivery_* and billing_*
country/state/city), then POSTs `api/v1/{slug}/checkout` (= WorkDo
`ApiController@place_order`, the existing hardened order engine) with
`payment_type: 'cod'`, `coupon_code`, `order_note`. **No amount is sent** —
place_order computes the authoritative total server-side from the cart (the
money invariant); the adapter sends only identifiers. `customer_id` is a
validation formality the handler ignores (authz is the token). Duplicate submits
are guarded SERVER-SIDE (place_order's intake fingerprint returns the same
order_id on replay), so the adapter issues exactly one POST and never retries a
placement. Success returns `{new_user:false, order_ids, slug, message}`; a
refusal (e.g. out-of-stock) maps to an error the checkout controller shows. This
connects the full COD purchase journey (browse→cart→coupon→shipping→address→
checkout). Tests: `store_syria_checkout_repository_test.dart` 3 passed
(billing_info ids + no-amount, missing-address guard, refusal); analyze clean;
config-selected, legacy default unchanged. No new financial semantics.

## 2026-12-21 — Phase 07 Stream B (AB-09): address read adapter (B07 prerequisite)

Added `StoreSyriaAddressRepository extends AddressRepository`: `getList` →
`GET api/v1/{slug}/addresses` mapped into `AddressModel` (full_name→
contact_person_name, title→address_type, postcode→zip, default_address→
is_billing), `delete` → `DELETE addresses/{id}`. The v1 address carries numeric
`country_id`/`state_id`/`city_id`, not the country/state/city NAMES the list
shows, so those are null for display (GAP-V1-03, display-only — checkout builds
billing_info from the ids directly, so order placement is unaffected). add/update
are surfaced as unavailable (GAP-V1-03: the AddressModel carries names, not the
numeric ids the v1 write needs); the delivery-restricted lists return empty.
Tests: `store_syria_address_repository_test.dart` 4 passed; analyze clean; all 46
store_syria_v1 adapter tests green; config-selected, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): shipping adapter (B06) + envelope rawData

Added `StoreSyriaShippingRepository extends ShippingRepository`:
`getShippingMethod` → `GET api/v1/{slug}/shipping-methods`
(`ApiController@delivery_list`) mapping each WorkDo method (`method_name`→`title`,
string `cost`) into `ShippingMethodModel`. WorkDo computes the delivery charge at
checkout from the chosen method + country/state, so the app's choose/persist
step has no v1 equivalent — `addShippingMethod` is a no-op success and
`getChosenShippingMethod` returns an empty list; tax is cart-level (surfaced at
checkout). Also extended `V1Envelope` with `rawData`/`dataList` because
`delivery_list` returns the methods as a top-level JSON **array** in `data`
(the Map-coercing `data` getter would have dropped it) — additive, all 42
store_syria_v1 adapter tests still green. Tests:
`store_syria_shipping_repository_test.dart` 3 passed; analyze clean;
config-selected, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): coupon adapter (B05)

Added `StoreSyriaCouponRepository extends CouponRepository`: `get(code)` reads
the current cart for the server `sub_total`, POSTs `api/v1/{slug}/cart/apply-coupon`
(`ApiController@apply_coupon`, server-authoritative eligibility/expiry/spend),
and returns `{coupon_discount}` from the server's `coupon_discount_amount`. A
refusal is surfaced as a non-200 Response carrying the server's message (the
coupon controller shows `response.data` on non-200) — no invented discount, no
client recalculation. `getAvailableCouponList`/seller/list return an honest
empty list (v1 has no promo-coupon list; the apply door still validates any
typed code). Tests: `store_syria_coupon_repository_test.dart` 3 passed; analyze
clean; config-selected, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): cart adapter (B02/B03/B04 — the money keystone)

Added `StoreSyriaCartRepository extends CartRepository` + the shared
`store_syria_cart_mapping.dart` field-by-field contract. The v1 cart reuses
WorkDo's `ApiController@{cart_list,addtocart,cart_qty}`, so the adapter
translates WorkDo's cart shape into the app's `CartModel`: per-unit `price` =
`orignal_price`, per-unit `discount` = `per_product_discount_price`,
`discounted_price` = original − discount (all parsed from SetNumber **strings**
to double, nothing rounded); tax is cart-level in WorkDo so per-line `tax` is a
documented 0 (not a substituted unknown — the authoritative tax/total come from
the server at checkout, never recomputed in Flutter). B02 decision: v1 has no
guest cart (all cart routes are `v1.customer`), so `mergeGuestCart` is a no-op
(GAP-V1-08) and nothing about identity is invented. Write lifecycle bridges the
app's cart-id/absolute-qty edits onto WorkDo's product_id/variant_id +
relative increase/decrease/remove via a cache populated from each list read
(GAP-V1-09); non-variant add works, variant add is refused honestly until the
detail door surfaces v1 variant ids. `customer_id` on `cart_qty` is a
validation formality the handler ignores (authz is the token), so the stored id
is supplied safely. Tests: `store_syria_cart_repository_test.dart` 10 passed
(list money-map, add±variant, update-bridge step count, remove, unknown-id
refresh, merge no-op, refusal, typed getCartData), mutation-verified the
per-unit-final mapping bites; analyze clean; config-selected, legacy default
unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): product-review adapter

Added `StoreSyriaReviewRepository extends ReviewRepository`: `get(productId)` →
`GET api/v1/{slug}/products/{id}/reviews` mapped into the `ReviewResponseModel`
body (`total_size`/`average_rating`/`reviews[{id,rating,comment,customer.name}]`),
and `submitReview` → `POST products/{id}/reviews {rating_no,title,description}`
synthesising the `http.StreamedResponse` the controller consumes (200 success;
a server-side `ReviewEligibility` refusal becomes a non-200 whose reasonPhrase
carries the message). Recorded GAP-V1-07: the legacy review has no title (so a
short title is derived from the comment), review images are ignored, and the
order-wise/delivery-man review flows have no v1 door and stay on the inherited
legacy adapter. Tests: `store_syria_review_repository_test.dart` 4 passed;
analyze clean; config-selected, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): wishlist adapter

Added `StoreSyriaWishlistRepository extends WishListRepository` — the
config-selected `api/v1` wishlist adapter: `getWishList`/`getList` → `GET
api/v1/{slug}/wishlist` translated to the bare `[{product_id,
product_full_info:{...}}]` list the wishlist controller parses with
`WishlistModel.fromJson` (each product via the shared
`storeSyriaProductToLegacy`), `add(id)` → `POST wishlist {product_id}`,
`delete(id)` → `DELETE wishlist/{id}`. The bearer token is carried on every
call and the customer identity is the backend's (from the token) — never a
request `customer_id`. The v1 wishlist has no server search, so the legacy
`search` argument is honoured by a client-side name filter. Tests:
`store_syria_wishlist_repository_test.dart` 5 passed (token+list map, search
filter, add-posts-product_id-only, delete path, refusal); analyze clean;
config-selected in di_container, legacy default unchanged.

## 2026-12-21 — Phase 07 Stream B (AB-09): search adapter + shared catalogue mapping

Added `StoreSyriaSearchRepository extends SearchProductRepository` — the
config-selected `api/v1` search adapter (`getSearchProductList` → `GET
api/v1/{slug}/search?q&per_page&page&min_price&max_price&sort&category_id|brand_id`),
and extracted the product-list translation into a shared
`store_syria_catalogue_mapping.dart` (`storeSyriaProductToLegacy` /
`storeSyriaProductListToLegacy`) so the browse and search adapters share ONE
mapping — a second copy would be the duplicated-logic hazard the project
records. The browse adapter was refactored onto the shared helper (its 4 tests
still pass). Fidelity limits are honest and recorded as GAP-V1-06: a facet is
forwarded only when the legacy JSON array holds exactly one id (v1 takes a
single `category_id`/`brand_id`); author/publisher facets are dropped; `sort`
passes through only when it is already a v1 token; name suggestions stay on the
legacy adapter. Also recorded GAP-V1-05 (product detail is id-based on v1 but
slug-based in the app, so the detail adapter is deferred, not faked). Tests:
`store_syria_search_repository_test.dart` 4 passed (endpoint+parse, single-vs-
multi facet, sort/price passthrough, refusal); catalogue 4 still pass on the
shared mapper; `flutter analyze --no-pub` clean on `lib/core/store_syria_v1/`,
the tests and `di_container.dart`.

## 2026-12-21 — Phase 07 Stream B (AB-09): catalogue browse adapter (category/brand)

Added `StoreSyriaCatalogueRepository extends ProductRepository` — the config-selected
Store Syria `api/v1` catalogue adapter, wired in `di_container.dart` only when the
merchant document selects `api.backend == 'store_syria_v1'` (legacy 6amMart adapter
stays the default). This slice overrides the **category / brand product browse**
(`getBrandOrCategoryProductList`) onto `GET api/v1/{slug}/products`
(`category_id`|`brand_id`, `q`, `per_page`, `page`) and translates the v1 list
envelope into the legacy paged body the product controller parses with
`ProductModel.fromJson` (`{total_size, limit, offset, products:[...]}`). The product
map is built in Dart with every type pinned to what the strict parse requires:
`unit_price` coerced to `double` (int-on-the-wire safe), `discount` = `price -
final_price` with `discount_type: 'amount'`, `current_stock` defaulted, the
`{key,path,status:200}` thumbnail shape, and — a correction to the derived recipe —
`reviews_avg_rating` **stringified** because the model assigns it to a `String?`
field (a raw numeric `average_rating` throws at parse time; proven by a revert-and-
fail mutation). A v1 business refusal (HTTP 200 `status:0`) maps to an error response,
never a success. Recorded GAP-V1-04 (no api/v1 merchandising flags for the home
featured/best-selling/deal tabs and no related-products endpoint — those stay on the
legacy adapter until an api/v1 equivalent exists). Tests:
`test/core/store_syria_v1/store_syria_catalogue_repository_test.dart` 4 passed
(category browse + typed parse, brand/search/page, int-price coercion, refusal);
`flutter analyze --no-pub` clean on the adapter, its test and `di_container.dart`.

## 2026-12-21 — Phase 07 Stream B (AB-09): profile UPDATE adapter + api/v1 gap register

Added the profile **UPDATE** override to `StoreSyriaProfileRepository`: maps the
legacy multipart `updateProfile(...)` onto `PUT api/v1/{slug}/profile` (JSON;
updates `first_name`/`last_name`/`mobile`) and synthesises the `http.StreamedResponse`
the profile controller consumes (`stream.bytesToString()` + a 200-status check;
`{message}` on success, `{errors:[{message}]}` on refusal). Two legacy concerns have
no v1 door and are recorded in `BACKEND-GAP-REGISTER.md` §14 (new "Phase 07 api/v1"
section): a profile **image** upload (GAP-V1-01, the `image` field is ignored) and a
signed-in **password** change (GAP-V1-02, surfaced as a 422 "not available" rather
than silently dropped). Also recorded the address geo-lookup gap (GAP-V1-03). Config
selection + the legacy default are unchanged. Tests:
`test/core/store_syria_v1/store_syria_profile_repository_test.dart` now 5 passed
(2 read + 3 update: success, password-unsupported-without-backend-call, refusal);
`flutter analyze --no-pub` clean on the touched files.

## 2026-12-21 — Phase 07 Stream B (AB-09): Store Syria api/v1 integration begins

The backend now has a store-scoped customer API (`api/v1/{slug}/...`, Store Syria
branch `claude/phase07-app-builder` @ `e3d12c4ad`; AB-08/AB-09 Stream A). Recorded
it in `docs/integration/API-CONTRACT-MATRIX.md` as the new `api/v1` section
(`EXISTS_COMPATIBLE_V1` at that branch commit, pinned by the backend
`CustomerApiV1ContractTest`), supplementing — not replacing — the `1eebc721`
verification. First integration slice, protocol-compliant
(`.claude/rules/backend-integration.md`): a config-selected adapter under
`lib/core/store_syria_v1/` — `StoreSyriaV1Client` (http, store+base from
`MerchantRuntimeConfig`, never hard-coded) and `StoreSyriaAuthRepository extends
AuthRepository` overriding **login + logout** against api/v1 and translating the
envelope to the legacy body the auth controllers parse. Selected ONLY when the
merchant document sets `api.backend == "store_syria_v1"`
(`MerchantRuntimeConfig.useStoreSyriaV1`, default legacy); legacy adapters stay
registered and default. Tests: `test/core/store_syria_v1/store_syria_auth_adapter_test.dart`
3 passed (login success reshape, refusal→error, logout bearer). analyze clean on
the touched files. register/recovery/catalogue/cart/checkout/orders/loyalty
adapters + journey wiring follow in subsequent slices; full suite runs in the
cross-repo verification (Stream E). Nothing merged to main.

## 2026-10-28 — Session 13: the Health Tools module is retired

An owner product decision (**D-044**), not a cleanup and not a quality
judgement: the pharmacy health vertical is no longer part of the Store Syria
white-label product. It supersedes the preservation rule for that one module;
everything else in the application is untouched.

### What was removed

* **Code** — 35 Dart files under `lib/features/health/` and
  `lib/core/health_storage/`, and 9 test files (67 tests). Inbound references
  went with them: two imports and three startup lines in `main.dart`
  (`NewsProvider`, the health notification channels, `Hive.initFlutter()` —
  Hive had no other user), the storage gateway in `di_container.dart`, a stale
  import and a dead label case in `dashboard_screen.dart`,
  `Images.healthCenterIcon`.
* **Assets** — 61 files and 13,147,390 bytes: 56 health illustrations, the
  pregnancy image manifest, the three authored clinical prose files, and the
  ambient audio loop whose only player was the mental-health screen. The
  tracked asset tree goes from 373 files / 20,107,442 bytes to 312 /
  6,960,052.
* **Dependencies** — eight direct entries; six leave `pubspec.lock` outright
  and take four transitive packages with them (357 packages → 347).
  `sqflite` and `universal_platform` stay in the lock for
  `flutter_cache_manager` and `pdfx`, and the audit says so rather than
  implying a saving.
* **Android permissions** — `RECEIVE_BOOT_COMPLETED`, `SCHEDULE_EXACT_ALARM`
  and `USE_EXACT_ALARM`. Nothing schedules a local notification now, and Play
  restricts `USE_EXACT_ALARM` to alarm- and calendar-class apps, so every
  merchant was declaring a capability they could not justify.
  `POST_NOTIFICATIONS` and `VIBRATE` stay: order notifications need them.

### What was deliberately kept

The commercial `NotificationService` in `lib/features/notification/`, the
`AppHealthReporter` / `appHealthUri` / `AppFeature.appHealthReporting`
telemetry family and `audioplayers` (the digital-product audio preview) are
name collisions, not part of the module. `SessionTeardown.releaseScopedStores`
keeps its documented synchronous-invalidation guarantee and its regression
tests with no consumer, because that guarantee is the hard part and the next
account-scoped store will need it.

### Retired, not forbidden: the configuration keys

`health_tools` and `integrations.health_news_feed_url` became **retired
keys**, with `retiredFeatureKeys` and `retiredDefineKeys` as the single
sources of truth. A merchant document that tries to *enable* a retired
capability is refused (`runtime_feature_retired`); one that merely *carries*
it disabled still validates, with a warning, because it was a correct document
when it was written. A retired key never reaches a generated runtime document
or a build define, so no export ships configuration for a feature the app does
not have.

### Private data was not touched

Nothing deletes health records already on a device: the retirement removed the
code that could read them. The policy — leave them, offer a deletion, or the
rejected silent delete — is `docs/architecture/HEALTH-DATA-OWNERSHIP.md` §8,
along with the one residue that is not a file (notification channels survive
an update; scheduled alarms cannot). No device in existence is affected, since
nothing has shipped.

### OI-034 finished, and OI-067 cancelled

`RestockController` and `CompareController` now reset through the existing
`SessionResetListener`, with a test that fills user A's restock and comparison
lists, ends the session, signs B in and shows both empty; the listener's
exact-set assertion covers 16 controllers. The `AuthRepository` can no longer
build its own partial teardown — the trap is a compile error now. OI-067's
remaining items (activation behind the capability gate, encryption at rest)
are **cancelled as superseded**: there is no feature left to activate.

## 2026-10-28 — Session 12: whose data is this, and what a failure does to a screen

No feature was added, removed or redesigned. One privacy defect closed across
every surface it actually touched, one bounded behind an opt-in, and five
reliability defects that a careful read of the existing code turned up.

### OI-067 closed in code: the health tools' local data has an owner

The original entry described seven Hive boxes. There were four surfaces:

* the seven Hive stores, each opened by a bare literal name — one drawer per
  device, shared by everyone who signed in;
* `health.db`, the module's SQLite store (daily summary and record history),
  with no user column, no delete path, and a process-wide cached handle that
  an account switch did not drop;
* one device-wide preference key holding the module's most sensitive content
  in free text: chronic conditions, allergies, past surgery, current
  medication;
* the medication alarms, whose title and body are the drug and dose the user
  typed, held by the operating system, surviving a logout **and** a restart,
  and never cancelled by anything in `lib/`.

All four now carry their owner, derived at open time from what is on the
device, with "signed in but not identified yet" refused rather than guessed.
The session ending raises an epoch **synchronously** — before the first
`await` — so a logout nobody awaited cannot race the next login; it closes the
stores and the database, withdraws the health channels' alarms, and **deletes
nothing**. A different owner's alarms are also withdrawn at open time,
including after a restart, while the same owner keeps their own.

The account id is now persisted; it was computed into a field on a
factory-registered controller and dropped, and `AppConstants.userId` had never
been written.

Data written before ownership existed is **fail closed**: reported, never
read, never migrated, never deleted. Its owner is unknowable and on a shared
phone may be several people's; handing it to whoever signs in first is the
defect, not the fix. `docs/architecture/HEALTH-DATA-OWNERSHIP.md` records that
policy with its three recovery options, and states plainly that the data is
**not encrypted at rest** and why that cannot be fixed as a side effect.

**The module stays unreachable.** Nothing outside it constructs its home
screen and no route points at it; a ratchet keeps that true. Enabling it is
the owner's decision and needs device check 15a.

### OI-066 implemented behind an opt-in, default unchanged

The default engine's fetch is `http.readBytes` — verified in the pinned
package: no timeout, no size cap, no cancellation, and a status check that
only rejects 400 and above. `PDF_PREVIEW_BOUNDED=true` makes the app fetch
with its own bounded loader (30 s connect, 60 s receive, 50 MiB cap, a working
cancel, a magic-byte check, no credentials, real progress, no file left) and
hand the bytes to `SfPdfViewer.memory`. The two constructors are the same
widget with the same options over one byte-loading path — an argument from the
package source, not a device observation, so the default has not moved
(check 11b). The package compares a rebuilt memory source by identity and
then byte by byte, so the preview holds one byte list for its lifetime and a
test fails if that stops being true.

### Five more defects, each with a test that failed first

- **A session's own push topics** (a restock list) were never unsubscribed, so
  "back in stock" for one person's wish list kept arriving after a logout and
  for the next account. OI-034, half closed; the merchant's broadcast topics
  are deliberately kept.
- **Six uploads pinned their spinner forever** on any transport failure, in
  controllers that live as long as the app. OI-043, closed.
- **Seven unguarded `print` calls**, one of them printing every order id and
  price of the signed-in customer, and four `kDebugMode`-guarded logs of the
  whole push payload. D-013 says a debug guard is not a licence.
- **Two 401 paths depended on a widget tree.** Both ended the session through
  `Provider.of<AuthController>(Get.context!)`; when that failed the throw
  replaced the session ending, so the token stayed and — from inside a
  repository's `catch` — the screen's spinner stayed too.
- **Every response body was stringified** in every build by the logging
  interceptor, for output that is commented out.

### `ENGINEERING-BASELINE.md`: one readiness document

What is verified, by which command, and what is blocked on whom — with six
status words and the reproducibility limits written down (no clean room, a
warm Gradle cache, Maven Central answering 429 after six requests).
`PROJECT-STATE.md` now points at it and keeps its per-session history as
history.

### Verified on the artifacts, not only in the suite

Two synthetic merchants generated and verified pristine before anything ran
inside them: 1261 and 1252 files, both matching their own
`merchant-export.json`; acme generated twice is byte-identical; neither
export contains the other's application id; `scan_legacy_identity.dart` run
inside each reports 0 hard findings; no signing material, `.env` or keystore
anywhere; the delivery record says `internal` with no authorization block,
which is correct.

## 2026-10-28 — Session 11: the Gradle half of the dependency surface, and twelve defects found by reading

No feature was added, removed or redesigned. The work was dependency reproducibility, native notices, and the defects that a careful read of the existing code turns up — each one traced to a real caller, fixed with a test written first, and most of them proved by reverting the fix and watching that test fail for its own reason.

### OI-064 closed: what reaches a merchant's Android build through Gradle

`THIRD-PARTY-LICENSES.md` says of itself that native SDKs pulled through Gradle or CocoaPods are outside its scope. That half is now audited for the Android side.

- **The Facebook SDK is pinned.** `facebook_app_events` declares the open range `[18.0,19.0)`, so two merchants building the same generated source on different days could ship different native code — in a pipeline where every merchant publishes their own binary, the one difference nobody could explain afterwards. `android/build.gradle.kts` forces **18.3.0** through a `resolutionStrategy.eachDependency` with a `because()` reason, and Gradle's own `dependencyInsight` reports it as *"Selected by rule"* with that reason. The resolved version is the one this project already built against, so no binary changed.
- **Apache Tika's NOTICE is reproduced verbatim** in `lib/core/licensing/asset_licenses.dart` — Apache-2.0 §4(d) makes it a redistributor's obligation — with the artifact's size and SHA-256. `sqlite3-native-library` 3.52.0 (Public Domain per its POM, three `libsqlite3.so`) and `androidx.datastore`'s four `libdatastore_shared_counter.so` are in the same entry with their ABIs, sizes and digests.
- **`docs/legal/NATIVE-DEPENDENCIES.md`**, rendered by `tool/native_dependency_inventory.py` from a JSON evidence file and checked in CI, lists the **eight** artifacts of the app's real release runtime classpath (restricted by Gradle's own resolution report, which is what kept AGP's build tooling out of it). It states what it does **not** establish: one resolution on one machine, and nothing at all on the CocoaPods side.

### OI-065 measured, nothing decided (`docs/legal/SYNCFUSION-STATUS.md`)

**One** file imports Syncfusion, two packages are declared and nine resolve at 32.2.9, three of which register for no mobile platform. A full grep over both declared packages finds **no licence-registration API at all** — no `registerLicense`, no validation, no banner — so "runs unregistered" is a property of the product line rather than an omission here, which corrects Session 10's wording. The Essential Studio EULA still cannot be read from this container. Nothing was removed, the default engine is unchanged, and the page recommends nothing until the owner has the five pieces of evidence it lists.

### Task H: the handoff contract, in the twelve parts it was asked for

`docs/architecture/STORE-SYRIA-FLUTTER-CONTRACT.md` is restructured into the twelve sections a platform team needs, 1:1 and in order, with four subjects that were scattered or only implied now standing on their own: the manifest's eleven field groups, what the asset and Firebase **bundle** must contain, the security boundaries with what enforces each, and the responsibility split as a table where every platform row is marked not implemented. `test/docs/handoff_contract_test.dart` holds the page to it, and found three errors in it while doing so — a cited issue code no source constructs, a version number placed in the wrong file, and a document that is generated per export rather than living here.

### Twelve defects, with tests

- **The error path stopped throwing out of every repository.** `ApiErrorHandler.getMessage` is called from inside the `catch` block of every repository, so anything it threw replaced the error it was describing and left the calling controller's loading flag set for the session. A non-JSON error body — an HTML maintenance page, a WAF block page, a bare array — raised `NoSuchMethodError` past its `FormatException` guard. `ApiChecker`'s eager `ErrorResponse.fromJson` downcast and `getError(...).errors![0]`, which every auth screen reads, were the same class of bug.
- **The seller list stopped being written to the device log.** `debugPrint` is not stripped from a release build, so that answer reached `logcat` on every device. `test/logging_guard_test.dart` keeps any logging call that interpolates a server answer behind a debug guard.
- **The default PDF preview has a failure state**, and the native one no longer treats a single unrenderable page as a document failure or lets another preview's sweep delete its live temp file. OI-066 records the one gap left open: the default viewer's fetch has no timeout, no size cap and no real cancellation, and closing that means feeding it from `DioPdfDownloader` — a change to how the default engine gets its bytes, which waits for the device comparison and the owner's decision.
- **Four generator integrity defects.** The adaptive launcher icon was decided by the background colour rather than the artwork, so a manifest with a colour and no adaptive slot shipped the **template's** own launcher mark (D-035); `merchant-export.json`'s `delivery` block, the one thing no hash covers, could be rewritten to claim a commercial delivery against a forged authorization record and still verify; a `runtime.features` key the app does not know was accepted in silence and shipped that feature **enabled**; and the private-key content scan skipped every file over 2 MiB, of which every export already carries one.
- **Four application defects.** The invoice spinner never stopped (an unguarded write to a path that is unwritable on API 30+ and absent on iOS, and a `List<int>.from` on a String); a notification that cold-started the app never opened its target, because the startup work was gated on the deep-link route that a notification tap does not set; every foreground push posted a tray notification, because the guard said `||` where it meant `&&`; and the maintenance countdown armed an uncancellable `Timer.periodic` on every `initConfig`.
- **The generated build instructions named the wrong JDK.** `android/` compiles against Java 21 and the page a merchant reads before their first build said 17 — in every export at once. The requirement now comes from the template descriptor, and both Android-building workflows select the runner's JDK 21 explicitly instead of trusting the image default.

### Gates

3388 tests pass (0 failed, 0 skipped), 0 analyzer errors with the inherited 254 issues unchanged, format gate exit 0, 0 hard identity findings, no leaks in the tree or the 309-commit history, licence inventory ok over 357 packages, 373 asset files, 8 PDF fixtures, 8 audited native artifacts, and both synthetic merchants generate deterministically (byte-identical across two runs) and verify.

## 2026-10-28 — Session 10: where the code actually comes from, and an export that says what it is

The licensing question was turned from a worry into a measurement, and the export machinery learned to tell a test run from a delivery. Nothing was removed, rewritten or redesigned.

### The measurement (`docs/legal/SOURCE-PROVENANCE-MATRIX.md`)

`tool/provenance_census.py` classifies every file by git: present at the baseline commit and unchanged, present and modified here, or added here — and does the same over a real generated export, where anything in neither state is the merchant's own or generated. The numbers:

- **A merchant's package is 1264 files: 79.1% inherited unmodified, 12.7% inherited and modified here, 6.8% first-party, 1.4% generated.**
- **In `lib/` Dart source: 74.9% of lines are unchanged purchased code, 19.0% purchased code edited here (5.8% churn inside those files), 6.1% written here.**
- Not one of the 46 `lib/features/` directories is wholly this project's work; five contain first-party files. `lib/core/` is ours, with one inherited exception (`core/animations/app_animations.dart`).
- 66 files were deleted since the baseline — the legacy icon set, the previous owner's Firebase files, brand art, duplicate pre-feature-first copies, development artefacts.
- The only two copyright headers in `lib/`, `android/` and `ios/` are a vendored Flutter SDK widget (BSD-3, notice intact) and our own licence-notice registry quoting the font copyrights.

So the factual answer to *"does purchased material remain in merchant export packages?"* is **yes, and it is the majority** — which is precisely why the licence is worth asking about, and why asking is cheaper than guessing. The page claims no clearance and alleges nothing, and a test holds it to that wording and to naming the commits it was measured against.

### The question, ready to send (`docs/legal/LICENSOR-CONFIRMATION-REQUEST.md`)

Four questions to the party the source was purchased from, the measurement that makes them answerable, and four blanks from the purchase record. It admits nothing and assumes nothing; it asks how a licence that was paid for applies to one described delivery model.

### The dependency half, which turned out to be sharper than expected

The pub packages are licensed by their own authors and are untouched by the purchased source's terms. Two measured facts matter anyway: every merchant export ships **`pubspec.lock` as well as `pubspec.yaml`**, so each merchant's own `flutter pub get` fetches and compiles the nine Syncfusion packages — the commercial dependency travels as a declaration to an independent third party; and **no Syncfusion licence key is registered anywhere**, so every build runs unregistered. The licence text shipped with the package states the Community tier's two caps verbatim (under $1M gross revenue a year, fewer than five developers); the Essential Studio EULA itself could not be read from this container and nothing about it is inferred (OI-065).

OI-064 records three Gradle-level chains the pub inventory says of itself it cannot see: the Facebook SDK declared as an open range `[18.0,19.0)`, an Apache-2.0 `NOTICE` from `tika-core` that the in-app page does not reproduce, and a second prebuilt native library (`sqlite3`) beside the PDFium one.

### An export now says what it is (D-042)

`--delivery internal|commercial`, defaulting to **internal** so every existing run behaves as before. A commercial export must name the authorization record the supplier holds (`--authorization <file>`); the export carries that record's base name, size and SHA-256 — never its contents — and both `merchant-export.json` and `BUILD-INSTRUCTIONS.md` state that the generator **does not verify** it. Five fail-closed refusals write nothing. The point is not to prove a right, which no flag can do: it is that a test artefact announces itself, and that an assertion can be checked later against a named record.

## 2026-10-28 — Session 9: six defects found by reading rather than running, the PDF corpus, and the question behind the asset register

Nothing was rebuilt and no toolchain moved. What this session produced is the material the three blocked verifications need, and the defects that reading for that material exposed.

### Six defects, each with a test that fails on the previous code

Three in the PDF preview, two in the owner-facing evidence, one in the iOS project:

- **The platform engine counted pages twice.** `pdfx` numbers pages from 1; the shared shell counts from 0 (flutter_pdfview's convention on both of its native sides) and renders `page + 1`. With `PDF_PREVIEW_ENGINE=platform` the indicator read `2 / 12` on the first page and `13 / 12` on the last.
- **The page indicator was reordered in Arabic.** `4 / 12` is two number runs around a neutral separator; under an RTL `Directionality` the bidi algorithm gives the separator the paragraph direction and the line reads `12 / 4`. Shared shell code, so all three engines were affected.
- **The platform engine never closed the native document.** `PdfControllerPinch` has no `dispose()` of its own and no viewer in the package calls `PdfDocument.close()`, so the handle outlived the dialog while the shell deleted the file underneath it — and the test that was supposed to cover this proved only that a `ValueNotifier` was disposed, because its injected controller held a future that never completes. That is also why the off-by-one slipped through: nothing exercised the `onRender` or `onPageChanged` adapters at all.
- **The asset inventory was 20 files short.** `git ls-files` C-quotes a path with a space or a non-ASCII character; the tool split that on whitespace and then dropped the fragments with a silent `if not p.is_file(): continue`. The document said 353 files and 18,604,428 bytes where the tree holds **373 and 20,107,442**, and the tool's own `--check` could not see it because it compared the document with its own short list. All twenty are live health illustrations with Arabic names.
- **`ios.bundle_id` was never shape-checked.** The Android application id has been pattern-checked since P2-4; the iOS one reached Xcode, the Firebase cross-check and the publishing record unexamined, so `Runner`, `com..shop`, `.com.shop` or `com.shop.` produced a complete export that would first be refused at an App Store upload.
- **Every merchant build carried `Runner` as its short bundle name.** `CFBundleName` was `$(PRODUCT_NAME)`, and the project sets `PRODUCT_NAME = "$(TARGET_NAME)"` in all three configurations — the template's own identity inside a merchant's app, which D-023 forbids.

### The device comparison now has its inputs (LIC-3 / OI-047)

`tool/generate_pdf_fixtures.py` generates eight documents into `test/fixtures/pdf/`: standard, 12-page, Arabic/RTL, 3-page scan, 80-page, mixed page sizes, truncated, and user-password-protected. They are built from code and the OFL Arabic font already in the repository, so they raise no provenance question of their own; reportlab runs in invariant mode, so a regeneration is byte-identical; the Arabic page is shaped through Pillow with raqm (the script refuses to write without it) and was inspected before it was committed. `index.json` records what each case is for and what each engine is expected to do, 12 tests read the bytes rather than the manifest, and CI re-checks the corpus with a pinned pypdf.

`PDF-VIEWER-REPLACEMENT.md` gains the ten-point acceptance matrix across all three engines. Two facts in it change the decision the owner faces: today's default ships **text selection, a password dialog and a hyperlink dialog** by default and neither candidate has any of them; and `flutter_pdfview` **does** support a document password on both platforms — this app simply never passes one, so one candidate could close that requirement with a prompt and one argument.

### The question behind OI-041, written out (and nothing replaced)

`docs/legal/TEMPLATE-REDISTRIBUTION-QUESTIONS.md` quotes the marketplace's Regular and Extended licences and its licensing FAQ, each with a URL and the date read, and lists the **twelve** documents the owner must supply, tied to the asset groups they clear. The FAQ — which the licences make part of themselves — answers this project's exact shape: an app or service that generates customised copies for users is not covered by a single licence, and no developer or multi-client licence exists. The licences separately forbid redistributing the item "with source files", which is what a merchant export is. **No clearance is claimed and no asset was replaced**; the bucket sizes in `ASSET-PROVENANCE.md` are re-derived from the corrected inventory (341 files inside `assets/` that one document would have to cover).

### The handoff contract, field by field (P3-7)

`BUILD-TIME-VS-RUNTIME.md` gains the table the App Studio needs: for every manifest field, which artefact it lands in and what a change costs. The headline is worth stating plainly — **no manifest field is runtime-changeable today**, because the resolver has exactly one source, the bundled asset. Two fields reach nothing (`app.description`) or reach the binary but no screen (`app.slogan`), and only the first deep-link host reaches Dart: OI-063.

### Checked and still blocked, with evidence

- **CI (OI-060):** six runs for this head, every job failed 2-4 seconds after creation with no runner and no log; the repository reads `private`, Actions is not disabled. Unchanged, and no workflow file was altered to work around it.
- **iOS (OI-062):** no macOS, no `xcodebuild`. PR #1 was not merged to make the job dispatchable, and the billed-runner guard stays.
- **Devices:** no `adb`, no `/dev/bus/usb`, no `/dev/kvm`, no `vmx`/`svm`. The checklist is 25 observations and has never been executed.
- **OI-061:** `flutter_inappwebview_android` is still 1.1.3 stable; the newest stable AGP (9.4.1) now documents a Gradle 9.6.0 minimum, so the recorded upgrade target is already stale. Not retried, baseline kept.

### Also

The CI format gate now proves its own coverage (12 first-party files were outside it), the generator's reproducibility was re-checked with two `--check` runs per merchant against Session 8's recorded hashes, the release-size difference between the two merchants was explained from the exports rather than guessed, and the verifier's refusal of the Session 8 export trees was traced to the build that ran inside them rather than to generation.

## 2026-10-28 — Session 8: two signed merchant releases compared field by field, a third PDF engine on the platform's own renderer, three defects the cross-checks found, and the evidence list for the licence question

### Both merchants now have a verified signed release APK, and the pair proves what one could not

`docs/project/BUILD-EVIDENCE-S8.md` carries the numbers; the short version is that merchant **A** (`com.acme.shop`, 58,470,186 bytes) and merchant **B** (`com.bravo.mart`, 58,504,698 bytes) were built from their own generated exports with identical flags, and `apksigner` **verifies** both — one signer each, v2 scheme, and **different certificates**, each matching the fingerprint `keytool` reported for *that merchant's own alias* (`acme-upload`, `bravo-upload`). B's release binary is the first ever built from a second merchant.

Two differences in the pair are the reason for building both rather than one:

- **Per-merchant signing is real, not configured.** Two distinct certificates, each traced to its own declared alias.
- **Per-merchant permissions reach the native manifest of a release build.** A has 20 permissions including external storage and the exact-alarm pair; B has neither of those and adds the four `ACCESS_ADSERVICES_*` entries. The manifest's permission groups, not the template, decided that.

Isolation was then checked over the **binaries**: `aapt2 dump strings` finds **0 hits** of the other merchant's package id, label or Firebase project in each APK, both directions; and neither APK contains `key.properties`, a keystore or a password field (0 entries). The disposable keystore — one JKS, two aliases, two days' validity, created outside every repository, its password random and never printed — **was deleted at the end of the session**, as was every `key.properties` written inside an export.

### A gate that was red and could not be seen

Running the CI format step *with its real exit code*, rather than through a pipe, showed **7 of 222 files** failing `dart format --set-exit-if-changed` — and **5 of them were already red at Session 7's end commit**, verified by formatting that commit's own copies of the files. Every one is a file this white-label work created (`tool/merchant_generator/`, `test/generator/`, `test/ci_supply_chain_test.dart`, `test/native/`), so formatting them is exactly what the project rule prescribes and no inherited file was touched. All 7 are formatted; the step is now 222 files, 0 changed, exit 0.

Worth naming why it hid for two sessions: CI has not run since 2026-10-22 (OI-060), so the only check was local — and a local check whose exit code is swallowed by `| tail` reports success no matter what it found. Session 7's "215 files, 0 changed" line was wrong; `PROJECT-STATE.md` corrects it.

### The PDF proof of concept, and what it measured (LIC-3 / OI-047)

`pdfx` 2.11.0 is in the tree, pinned exactly, behind `PDF_PREVIEW_ENGINE=platform` — a **third** engine, not a switch of the default. The implementation is thin on purpose: `NativePdfPreview` already exposed a `PdfViewBuilder`, so the new engine supplies one and inherits the bare-Dio download (no bearer token to a preview host), the `%PDF-` check, the 50 MB cap, the loading and error states with Retry, the RTL-aware page indicator and the file cleanup. The viewer is pdfx's `PdfViewPinch`: continuous vertical scroll, pinch zoom capped at 3x.

Three measurements, all taken rather than assumed:

- The resolution added exactly **two** packages — `pdfx` and `extension`, both **MIT** — and the licence inventory went 355 → **357 packages with the same 13 exceptions**. No new exception, and no PDFium package in the lock.
- A real APK of the template with this engine is **160,512,107 bytes** against **160,333,819** before pdfx existed: **+178,288 bytes**, Dart only, and the **native library list is identical in both**. So pdfx contributes **no native binary**; the two PDFium objects in that list are `flutter_pdfview`'s, in every build today whatever the engine — which is OI-047 itself. Whether they leave with `flutter_pdfview` is still INFERRED, and belongs in the same change as the removal (LIC-7).
- A correction to the parity table: `pdfx` **does** accept a password in Dart and forwards it through Pigeon, and **both native sides drop it** (Android builds `PdfRenderer(fileDescriptor)` with no `LoadParams`; the Darwin side never calls `unlockWithPassword`). So a protected file reaches the error state on both platforms — nothing half-works silently.

8 tests; rendering is not among them, because pdfx refuses to run on a Linux host at all (`PlatformNotSupportedException` before any channel call). Syncfusion is still the default and `flutter_pdfview` is still present.

### Two more defects found by cross-checking, not by reading

**The parity corpus was recording UTF-16 lengths as byte counts (P3-7).** Verifying the corpus *from another language* — which is the whole reason it exists — had python report every SHA-256 as a match and every `bytes` field as wrong: 4629 against a recorded 4577, 3263 against 3262, 702 against 685. The generator was writing `produced.length`, Dart's **UTF-16** code-unit count, so every case with Arabic text or an em dash read smaller than the file; a PHP implementation comparing with `strlen()` would have seen a failure where the content was identical. The Dart test agreed with the bug because it compared the same expression. `bytes` is now the UTF-8 length, asserted against both the encoding and the file on disk, and the consumption contract is written down in six points.

**A merchant's export could be generated without a file it needs (deterministic generation).** Merchant A's signed release build failed with `Error when reading '.../platform_pdf_preview.dart': No such file or directory` — the export is built from `git ls-files`, so a new, **untracked** file under an exported path is simply missing from it, while the tracked files that reference it are not. The generator only *warned* (`template_dirty`), and the merchant got source that does not compile. Untracked exported files are now a **`template_untracked` error** that refuses the export; modified and deleted files keep the warning, because those are read from the work tree or are visibly absent from the export's own file list. `git add` clears it — a commit is not required. The pinned expectation that documented the old behaviour was updated in the same change, and the test now also proves that staging is enough.

### The licence question, reduced to one page (OI-041)

`tool/asset_evidence.py` generates `docs/legal/TEMPLATE-ASSET-EVIDENCE.md` from the tree: per group the file count, the bytes, the **real** formats by magic bytes (83 files named `.png`/`.jpg` are WebP), how many files anything references, and how many are first-party. Of **353** tracked asset files (18,604,428 bytes), **41** are referenced by nothing — they need a decision to delete, not a licence answer. What remains is exactly the list worth putting in front of whoever can answer for the marketplace template, and exactly the list worth replacing if the answer is no. CI checks the list is current next to the licence inventory. It establishes no licence, and says so.

### Checked and still blocked, with evidence

- **OI-061 (the AGP 9 upgrade):** `flutter_inappwebview_android`'s newest **stable** release is still **1.1.3** — the version that calls the API AGP 9 removed — with only `1.2.0-beta.1/2/3` above it, and the umbrella package is still 6.1.5 stable against 6.2.0-betas. The upgrade was **not** retried: the baseline (Gradle 8.14.3 / AGP 8.11.1 / KGP 2.2.20 / JDK 21) stands.
- **OI-060 (CI):** six runs created for `50dc448`, every one failed 3-4 seconds after creation, every job `completed/failure` in 2-3 seconds with no fetchable log. Runs are created, so Actions is not disabled; they never get a runner. Consistent with an account-side block and **not proven** — the API exposes no billing field. The register now carries the exact four owner steps.
- **Device tests (the primary outstanding requirement):** still impossible here, re-checked: no `adb`, no `/dev/bus/usb`, no device, no `/dev/kvm`, **no** `vmx`/`svm` CPU flag, no emulator package. The checklist grew to **25** observations — check 11 now compares three engines with a multipage and a network-fetched document, and Session 8's named checks became explicit items: social login and session cleanup, cold-start notification navigation, medication reminders, a blocked account in a release build, download and navigation flows, and that the signed release installs and runs.
- **iOS (OI-062):** the host is Linux with no `xcodebuild`; the workflow's branch trigger and its billed-runner guard are unchanged, and nothing was merged to make it dispatchable.

## 2026-10-28 — Session 7: the AGP 9 attempt and its one blocker, notices for a binary nobody had noticed, and the routes that were missing

### Priority One: the toolchain upgrade was attempted, diagnosed and reverted — on purpose (OI-061, D-037)

**Step B is done and kept** (`75929f6`). The `com.android.build.gradle.BaseExtension` cast is gone from `android/settings.gradle.kts`; each module's Java 21 level is forced through AGP's **public** DSL (`ApplicationExtension` / `LibraryExtension` / `CompileOptions`), which both the old and the new DSL implement. Not a reading exercise: a real debug APK was built on the current toolchain (`c17b17c1…`) and `:firebase_core:properties` reported `sourceCompatibility: 21` through the new path. Guard: `test/native/agp9_readiness_test.dart` (4).

**Step C was attempted and reverted the same day, with the blocker named.** Gradle 9.3.1 + AGP 9.1.0 + KGP 2.4.0 went in and the build ran. What worked: Gradle 9.3.1 downloaded and its checksum verified **two ways** (`17f27786…` from `…/gradle-9.3.1-all.zip.sha256`, cross-checked against the versions API); every plugin marker resolved once `gradlePluginPortal()` was put ahead of `mavenCentral()`; Flutter's own Gradle plugin **compiled under KGP 2.4.0**; and **more than forty plugin projects configured under AGP 9.1.0**. What stopped it, once:

> `flutter_inappwebview_android-1.1.3/android/build.gradle:44` calls `getDefaultProguardFile('proguard-android.txt')`, which AGP 9 removed ("no longer supported since it includes `-dontoptimize`").

Measured rather than feared: that is **1 of the 53** plugin `android/build.gradle` files in the pub cache, and **none** of them reaches into `com.android.build.gradle.*`. 1.1.3 is the current **stable** release of that package (2024-10-02); the fix exists upstream only in `1.2.0-beta.3`. So the versions were reverted to the verified baseline (Gradle 8.14.3 `ed1a8d68…`, AGP 8.11.1, KGP 2.2.20), the evidence was written into the two build files, and the retry trigger is recorded: `flutter_inappwebview_android` 1.2.0 **stable**. A working, verified Android build is worth more than removing warnings.

**Kept from the attempt:** `gradlePluginPortal()` before `mavenCentral()` in `pluginManagement.repositories` — right on the merits (that block resolves plugin *markers*), and what made marker resolution survive this container's rate limiting.

**An environment fact, written down because it will bite again:** `repo.maven.apache.org` answers **429** to this container after about six sequential requests, and the Plugin Portal **proxies** Maven Central, so a cold resolution of a *new* toolchain cannot complete here at all. The attempt only got as far as it did through a **local, uncommitted** init script that put the Google Cloud Storage mirror of Maven Central first (200 on 8 of 8 probes). Nothing was added to the committed supply chain.

### The notices nobody had registered (OI-047 / LIC-8, `56d092d`)

Flutter's licence page collects pub packages and the engine. A **Gradle** artifact is invisible to it — so the prebuilt PDFium that every Android build links in through `flutter_pdfview` shipped with no notice at all, while BSD-3-Clause, the FreeType licence and OpenJPEG's BSD-2 each oblige a *binary* redistributor to reproduce theirs. The app now yields a `PDF preview native libraries (Android)` entry that names both JitPack artifacts with the sizes and SHA-256 measured from what the real release build resolved, reproduces the notices of every component identified inside the stripped objects, **states** the FreeType clause-2 disclaimer in the app's own words (reproducing that licence's text does not satisfy the clause), and says plainly that the objects are stripped, the PDFium revision undocumented and the set possibly incomplete — so it cannot be read as a cleared chain. Four licence texts were added to the bundle with their sources and digests recorded. 5 tests, including one that fails if the entry ever starts reading like a clearance.

**And the alternative stopped being an inference.** `pdfx` 2.11.0 was read from its own sources: **no binary of any kind** in the package, Android renders with `android.graphics.pdf.PdfRenderer`, Darwin with `CGPDFDocument`/`CGPDFPage`, and its Android module depends only on `kotlin-stdlib` and `kotlinx-coroutines-core` with **no JitPack repository**. So option (1) really does end the third-party-binary problem: the whole redistribution surface becomes MIT plus two Apache-2.0 packages every build already links. It costs password-protected previews and text selection on mobile — a product trade-off, which is the owner's. `pdfrx` 2.10.1 is **not** an escape: it brings PDFium back through its own packages. Nothing was switched or added.

### Two routes that did not exist (P3-4 / OI-062, `6bd1a20` + `c0731ac`)

`ios-verify.yml` was `workflow_dispatch`-only, and GitHub offers the Run button only for workflows on the **default** branch — which this project may not touch. The single macOS job in the repository was therefore unreachable. It now also triggers on a push to the development branch, scoped by path, and resolves `TARGET` once so a push (which carries no inputs) cannot build an empty target.

Then the correction that mattered: the first commit said this "costs no minutes" because D-023 made both repositories public. The **decision** is public; the **state** is not — the API still reports this repository as `"private": true`. So the job now guards itself at job level (`workflow_dispatch || github.event.repository.private == false`): a push while the repository is private creates the run and skips the job, allocating nothing. Only the owner starting it by hand spends anything, which is their decision to make.

### OI-060 re-measured, and still owner-side

At `8dc2cb9`: the repository reads `"private": true`; the three runs created at 08:19:56Z — flutter-ci #131 (40656010747), merchant-export-build #10 (40656010764), android-build #20 (40656010786) — each report **every job failed two seconds after creation**, with no steps and with the job-log endpoint returning **HTTP 404**. There is no log because nothing ran. The leading mechanism is an account-side Actions block on a private repository (spent included minutes, or a spending limit of zero); it fits every measurement but **cannot be proven from outside**. Owner action: restore the public visibility D-023 recorded, or enable/raise the Actions spending limit.

### Every merchant-configured URL must be https (OI-004, `5df3a20`)

The manifest's own `api.base_url` was checked; the embedded `runtime` and `publishing` documents were not — and that is where the logo URL, the dark logo, the social links and the runtime copy of the API base live. The app forbids cleartext (D-026), so an `http://` host there does not produce an insecure app, it produces a broken one that only a device run reveals. The parser now walks both documents and refuses any `http://` value (`url_insecure`, naming the path, never the value) and checks the shape of every `https://` one. Generic by design: a URL added to the runtime document later is covered without editing the validator, while free text that merely mentions a URL is left alone. 8 tests.

### The device pass, written down so it can be executed (`a6c000c`)

`docs/project/DEVICE-SMOKE-TEST.md` is the ordered procedure for the one verification this project has never been able to do: nineteen numbered observations in six groups, each with the device, the OS version and the build recorded, covering exactly what D-021, D-035, D-036 and OI-004 are waiting for. `tool/device_smoke_test.sh` does the mechanical half for Android — records the device, hashes and installs the build, captures the log, takes the screenshots you ask for, writes a report skeleton — and does **nothing** to the device beyond that install, because a tester runs it on their own phone. The captured log is treated as sensitive: never printed, and reported only as counts of lines matching token/OTP/phone/e-mail patterns. 6 tests, one of which fails if the checklist ever drops a blocked ID.

### The PHP side can now test against something (P3-7, `9f716a6`)

`test/fixtures/parity/` is a canonical-JSON parity corpus: per case an input, the expected bytes and their digest, indexed with the rule summary in `index.json`. The two merchant cases point at the canonical files `test/fixtures/manifests/` already owns — a second copy would be a second source of truth. `canonical/edge-shapes.json` adds one value per rule: key order (a non-ASCII key, `Aa` before `aa`), empty containers, raw non-ASCII with `/`, DEL and U+2028, the five named control escapes plus lower-case `\u00xx`, quotes and backslashes, ±2^53 integers. `tool/generate_parity_fixtures.dart` checks by default and `--write` refreshes. The export tree hash is deliberately not fixtured: it is per template version and travels in each export's own metadata.

### The defect only a second merchant could show (D-035's correction)

Priority Two asked for **both** merchants' APKs, and that is what found it. Merchant B's export failed in `:app:processDebugResources`:

> `AAPT: error: resource mipmap/ic_launcher_round (aka com.bravo.mart:mipmap/ic_launcher_round) not found`

The template's manifest declares `android:roundIcon="@mipmap/ic_launcher_round"`, and that name exists **only** as `mipmap-anydpi-v26/ic_launcher_round.xml` — there is no round *legacy* bitmap at any density. P3-6 removes the adaptive XMLs from an export whose merchant supplied no layers, so the manifest was left pointing at a resource the export no longer carried: **every merchant without adaptive layers had an unbuildable export**, and the Dart tests could not see it, because they checked the removal, the `removed_files` list and the references *inside* the anydpi XMLs — never the manifest's own references afterwards. The generator now drops the attribute in the same branch (which is what D-035 intends: Android then uses the merchant's own legacy bitmaps), the new test walks **every** `@mipmap`/`@drawable` the exported manifest names, and one pinned expectation was updated to assert that this line is the *only* difference from the template outside the marker pairs.

Then merchant B's APK built: **129,765,712 bytes**, sha256 `16e5c610…075ae1`, `com.bravo.mart`, label `Bravo Mart`, `versionCode 9`, `targetSdk 36`, carrying only its own Firebase project. `aapt2 dump strings` finds no identifier of merchant A in it, and none of B's in A's; the legacy-identity scan over B's extracted APK reports **0 hard findings** in 2052 files. The export verifier was exercised in both directions as well: it accepts the untouched tree and rejects a tampered one (and rejected a stray `.dart_tool/` the same way).

### One more fix found by re-reading my own work

`url_insecure` compared the scheme case-sensitively, so a manifest written with `HTTP://` slipped through — and Dart lower-cases a scheme when parsing, so the app would have treated it as cleartext and Android would have blocked it, silently. The comparison is now case-insensitive for both schemes.

### Also

- **OI-059 closed** (`2cad9dd`): six denylist ids that spelled the value they hash were replaced with opaque ones, so the committed file can be rebuilt by its own builder. Soft findings 326 → 320 — which is the proof that those ids were disclosing. A deterministic test now fails if any id repeats its own published mask, or another entry's.
- **Priority Six** reading of the asset register: a four-bucket summary at the top of `docs/legal/ASSET-PROVENANCE.md` (verified / owner documentation required / safely replaceable / blocked) with counts, so the one document that would clear ~266 files is visible without reading five tables.
- **Store Syria** re-checked, read-only: `origin/main` is still `bf383bdb`, unchanged since Session 6's check; the local checkout is clean at the snapshot commit. Nothing was written there.

## 2026-10-28 — Session 6: a signed release, isolation proven through the committed tools, and two measurements that changed decisions

### The headline: a **signed** release APK for a generated merchant (OI-031, half of it closed)
Session 5 built debug APKs. This one built the real thing. A throwaway key was generated outside every repository (two days' validity, deleted afterwards; its password never printed), a merchant export was generated from the committed fixtures, and `flutter build apk --release` produced **`app-release.apk`, 47,286,019 bytes, sha256 `1abccd0b…422d2233`**. Then it was verified rather than assumed:

- `apksigner verify --print-certs` → **Verifies**, one signer, `CN=Session 6 Throwaway Build Test`, certificate SHA-256 `9160972557a2b8a8cc8bd4700cb94bdbfd01d90cdf89b44db19236b8d6b4912e` — **the same fingerprint `keytool` reported for the key**, so the release variant really was signed with the release key and not the debug one. (v2 scheme; v1 is unnecessary at `minSdk 24`, v3 is not enabled — noted, not a defect.)
- `aapt2 dump badging` → `package: name='com.acme.shop' versionCode='14' versionName='2.1.0' compileSdkVersion='36'`, `application-label:'Acme Shop'`, `minSdkVersion:'24'`.
- The APK's **compiled string resources** carry the merchant's own Firebase project: `project_id = acme-shop-1a2b3`, `google_app_id = 1:482915037264:android:…`, `google_storage_bucket = acme-shop-1a2b3.firebasestorage.app`.
- The legacy-identity scanner over the APK's own bytes: **0 hard, 0 soft findings**. No keystore, `key.properties` or private key inside it.
- And the guard still refuses: with `key.properties` moved away, the same export's release build stops in 6 seconds with the documented sentence.

### Two measurements that decided things, instead of being cautious about them
**Release shrinking (OI-029, D-036) buys nothing here.** R8 and resource shrinking are configured now — `android/app/proguard-rules.pro` plus an opt-in switch — and a shrunk release APK of the same merchant is **4,120 bytes LARGER** than the unshrunk one (47,290,139 against 47,286,019). R8 really ran: 642,118 renamed members, 31,307 removed entries, and **no warnings at all**. The artefact is dominated by the Flutter engine, the AOT snapshot and the assets, which R8 never touches. So the switch stays off on evidence, and flips in the same change that records a device run.

**The toolchain is not "behind with warnings" — it is ON Flutter's error floors (OI-061, D-037).** Flutter 3.47.7's own version checker sets `errorAGPVersion = 8.11.1` and `errorKGPVersion = 2.2.20`; this project uses exactly those. The next Flutter that promotes its warn floors breaks the build with no warning stage. The obvious upgrade triple is also **not** vendor-supported: Kotlin documents KGP 2.3.x against AGP only up to 9.0.0, below Flutter's 9.0.1 floor. The one triple all three vendors state as compatible is **Gradle 9.3.1 + AGP 9.1.0 + KGP 2.4.0** — Flutter 3.47.7's own template — and a `BaseExtension` cast in this project's `settings.gradle.kts` must go first, because AGP 9 documents it as a `ClassCastException`. Deliberately not upgraded: the working build is the baseline, and re-verification needs two Android builds this container had no disk for.

### P3-6 — a merchant's own adaptive launcher icon, or none at all (D-035)
Android 8.0 masks a legacy bitmap into the launcher's shape, so the template now carries a real adaptive icon (XML, a flat background colour, transparent foregrounds generated at the 108dp canvas for five densities, `android:roundIcon`). The merchant side is an **optional** slot plus `branding.adaptive_icon_background`. The rule that shapes it: template artwork must never reach a merchant's launcher — so a merchant that supplies no layers has the adaptive XML and the unused foregrounds **removed** from its export, which the export verifier checks. No `<monochrome>` layer, and the XML says why.

### Two-merchant isolation, revalidated through the committed tools rather than the tests
Doing it end to end with `tool/generate_sample_bundle.dart` (not the in-memory fixtures) exposed three gaps in the committed corpus, all fixed: the bundle tool wrote optional slots the manifest did not name; only acme's Firebase fixtures existed, so **merchant B could not be generated at all**; and neither merchant exercised BR-11's font selection. Measured on the pair afterwards: **A 1251 files / 85 merchant-specific / 0 removed; B 1242 / 74 / 7 removed** (the adaptive icon it did not buy), both verified against their own `merchant-export.json`, both byte-identical across two runs, the master template's tree hash unchanged, 0 hard identity findings each, and **neither merchant's identifiers anywhere in the other's export** — every field of the two runtime documents differs. One stubborn false positive turned out to be the Gradle error message's example id, which happened to be merchant A's; it is `com.example.myshop` now.

### CI (OI-060): the diagnosis is no longer circumstantial
The jobs are refused a runner before execution. `billable.UBUNTU.total_ms` is **0** on a run GitHub marks failed; `runner_id` is 0 with no `steps` array; and the boundary is sharp — flutter-ci **#107 ran 6 min 1 s and succeeded** on 2026-10-22, **#108 failed in 5 s** on 2026-10-27, with one line of a shell string changed between them, while this repository's own real failures took 4-6 minutes. All four workflow files parse. Runs are still created, so Actions is enabled and only allocation fails. Also found: **`ios-verify.yml` is not registered as a workflow at all**, because `workflow_dispatch` is only offered for files on the default branch — so the iOS job cannot be started from this branch even once CI returns.

### Licensing: the PDF chain is worse than recorded, and the register had an omission
The artefacts a real release build resolved are in this container, so the "could not be downloaded here" note is gone. `PdfiumAndroid:1.9.8` declares its licence as **`Other` with an empty URL**, ships **eight** prebuilt objects and **no notice file**, and its `libpdfium.cr.so` contains FreeType, OpenJPEG, abseil, LLVM libc++ and Adobe font data — so the notice set a merchant app must reproduce is larger than the fork documents, and the PDFium revision is undocumented with the binary stripped, which means **a correct NOTICE cannot be authored today**. Moving to the upstream artifact does not clean the chain and would lose 16 KB alignment. The asset register gained three rows it never had (~135 KB of authored health prose) and four corrections measured in the tree, including that **83 of 207 files named `.png`/`.jpg` are really WebP**.

### Records
The two files every session reads first said Android builds were impossible; they say the opposite now, with the two prerequisites (`LANG=C.UTF-8`, serial Gradle downloads) written where the commands are. Fifteen other stale claims across `PROJECT-STATE`, `OPEN-ISSUES`, `THEME-ENGINE`, `BUILD-AND-RELEASE-STRATEGY`, the backlog, the security audit and the handoff were corrected the same way: the wrong sentence struck, the true one in its place, the trail kept.

## 2026-10-28 — Session 5: the first real Android build, and the merchant export as a build target

### The Android toolchain works in this container now (P3-4, ENV-1)
The network policy changed: `dl.google.com` answers (it was a `403 CONNECT` refusal when it was probed on 2026-10-27), so the Android SDK **was installed here** — command-line tools, platform 36, build-tools 36, and then, pulled in by the project's own plugins during the build, platforms 31/34/35 and build-tools 35, plus NDK r28c because `android/app/build.gradle.kts` pins `ndkVersion`. That is about 4.5 GB of SDK and 7 GB of Gradle cache for a first build, which is worth knowing before anyone tries it on a small disk. What the first attempts hit was **not** a project defect: `repo.maven.apache.org` answered `429 Too Many Requests` under Gradle's parallel downloads (a single `curl` of the same URL returned 200), so the build was retried with `org.gradle.parallel=false` and Gradle's own artifact retry/backoff, which carried it past resolution into compilation. The result of the build itself is recorded in `PROJECT-STATE.md` under this session's numbers; nothing about a device is claimed.

### A defect only a real build could find: the locale that cannot read our own assets
`:app:compileFlutterBuildDebug` failed with `Could not stat file …/الإسعافات الأولية.webp`. The app's bundle carries Arabic file names (the pharmacy health categories), and Gradle decodes file names with the JVM's `sun.jnu.encoding`, which follows the **operating system locale** and is ignored when passed as `-D` (verified on JDK 21: `-Dsun.jnu.encoding=UTF-8` leaves it at `ANSI_X3.4-1968`, while `LANG=C.UTF-8` sets it). So on any machine with no locale — a plain container image, several CI images, this development container — every one of those assets is unreadable and the build dies late with a message that names neither the cause nor the cure. The root Gradle build now **refuses such a machine immediately** and says what to set, the two Android CI jobs set `LANG`, and `test/native/build_locale_guard_test.dart` pins the guard, its prefix match (so `en_US.utf8` is accepted too), the premise that non-ASCII asset names exist, and the CI locale. Verified with real Gradle both ways: without a locale the build stops in 13 s with the message, with `LANG=C.UTF-8` it proceeds.

### OI-058 — the merchant export is a build target now (closed)
The synthetic merchant's artwork moved out of the test helper into `tool/merchant_generator/sample_bundle.dart`, and `tool/generate_sample_bundle.dart` writes it to disk (52 files, flat colours at the exact platform sizes, no identity, deterministic), so the tests and a pipeline build the same bytes. `.github/workflows/merchant-export-build.yml` then generates a merchant source package from the committed fixtures, verifies it against its own metadata, scans it for a former merchant's identity and **builds its APK**, asserting the artefact carries the merchant's application id and not the template's. Run here by hand, to the end: 1244 files generated, all verified against `merchant-export.json`, 0 hard identity findings, and a **real APK** of 129,708,503 bytes whose `aapt2` badging reads `package: name='com.acme.shop' versionCode='14' versionName='2.1.0'` and `application-label:'Acme Shop'`, with no `com.example.whitelabel` in it. That is the whole white-label promise, checked by a build rather than by reading files.

### iOS has a path that needs no signing material (P3-4)
`.github/workflows/ios-verify.yml` builds the template or a generated export on a macOS runner with `flutter build ios --no-codesign` and prints the bundle id, the name, a configured purpose string and the registered localizations. It is `workflow_dispatch` only, because macOS minutes are billed at a multiple of Linux minutes and are charged to the account while the repository is private. **It has never run.**

### BR-4, BR-9, BR-11 — the last three branding seams
- **BR-4:** the theme preference was a bool, so `branding.theme_mode: system` meant light and the device was never followed. It is a `ThemeMode` now, persisted as a word, migrating the old bool once (a shopper who had chosen dark keeps dark), resolved against the platform brightness for the widgets that read the flag directly, and `MaterialApp` is given `darkTheme` and `themeMode` so Flutter chooses. An absent `theme_mode` still starts light, so a build with no merchant document is unchanged.
- **BR-9:** `MerchantLogo` draws the merchant's own logo — the dark one on a dark surface when it published one, else the light one — with the bundled lockup as the floor for every other case (no document, an unusable URL, a failed fetch, the loading moment), so the footprint never changes. The URL rule is the one `socialLinks` already applied, extracted so the two cannot drift. Six call sites swapped, no redesign.
- **BR-11:** a font is an asset, so `branding.font_family` **selects** among the families the app carries; `MerchantTypography` installs it at startup, both themes read it instead of naming a family, an unknown family keeps the template's and is reported, and the generator refuses it outright rather than shipping a build that would fall back to the platform font.

### Records corrected (priority 8)
**FB-1 is withdrawn, everywhere.** It asked which of the legacy shop's two Firebase projects was authoritative; D-023 removed the question — the reusable core carries no Firebase project and each merchant brings its own (D-019). `PROJECT-STATE.md` no longer lists it as a pending owner decision, the backlog row is struck through with the reason, and FB-2/BLD-1 no longer depend on it. **OI-060** now carries the evidence-based diagnosis of the Actions failure and the exact owner-side steps.

## 2026-10-27 — Session 4: Phase 3 begins — the merchant's configuration reaches the app

Findings are referenced by ID only. Store Syria was not touched. No Android or iOS build was run **in this container**; a CI job that builds the template APK on a GitHub runner was added (see below).

### Interrupted work recovered first
The previous session ended on the account's weekly model limit while three fix packages were mid-flight. Their uncommitted work was recovered from the worktrees, finished and verified rather than discarded (`e276701`): **OI-054** PNG pixel-data validation (IHDR combination, palette and transparency rules, chunk order, the inflated IDAT stream against the declared geometry for both interlace modes, bounded output; 37 tests) and **OI-055** the scanner performance tests, now same-process ratios with a hang guard instead of wall-clock budgets (a quadratic mutant still fails 33 of 39 tests). **OI-056** was finished in its own worktree and merged (`c33de12`): the denylist builder refuses an id or category that names a value in either direction after folding case, separators, digits, invisible characters and Arabic forms, plus a mask-completion and a transliteration rule (15 tests, 8 of 9 mutants killed).

### P3-2 / OI-057 — the theme is the merchant's (`f230a52`, `57e427b`)
`MerchantPalette` derives the whole chrome palette from the merchant's branding: supporting colour, accent, body and muted text, surfaces, night surfaces, hairline, label colours and the three gradients, by a pure function, with the contrast each role needs solved against the surface it sits on. `BrandColors` serves that palette (installed at startup from the resolved document) instead of three compiled brand hexes; the light and dark themes build from it; state colours moved to `FunctionalColors`. The colour pair a shop publishes at runtime now reaches the UI — `light()` and `dark()` accepted it and ignored it before. `branding.theme_mode` can start the app dark. A label colour is solved against the colour it sits on and the primary gradient stops where that label stays readable (a defect the new end-to-end test found). Decision **D-031**.

### P3-1 — the merchant's identity, languages, currency, contacts and capabilities (`0f94bb9`, `dccb6a6`)
`MerchantPresentation` is one accessor over the runtime document (name per language, languages narrowed to the catalogues the app ships, default currency and price formatting, contact channels, social links validated as absolute https, capability flags), with the build-time template values wherever the document is silent. Installed at startup and read through `MerchantScope` by the task-switcher title, the home header, the coupon card, the about page, the licence notices, the referral share text, the social sign-in headline and the language picker. The about page fills its contact rows from the merchant where the shop configuration has none and shows its social accounts (`MerchantContactSheet`); a price shown before the shop configuration arrives uses the merchant's currency; the wallet, loyalty and referral entries need both the shop flag and the merchant capability (**D-032**), which hides an entry without deleting a feature.

### Security and notifications (`2ac605a`, `0d8664f`)
- **SEC-8 / OI-048:** the `block` push ended the session only in debug builds, so a blocked shopper kept a working session in every release. `handleBlockMessage` takes its effects as callbacks, touches neither Firebase nor `Get.context` nor `kDebugMode`, and runs on the foreground path and on the notification tap.
- **SEC-9:** chat, review, support tickets, re-order and the notification list reset with the session; `SessionResetListener` now covers 15 controllers. `SupportTicketController` no longer reads a translation through `Get.context` in a field initialiser.
- **NTF-1 / OI-023:** the payload of a notification that cold-starts the app was read and then never used; it is now routed once the configuration has loaded, through the same decision the running-app tap uses, and a payload that names a screen without its id falls back to the notification list instead of throwing.
- **HLT-1 / OI-022:** nothing ever registered the health reminder channels or asked for permission, so Android could drop a medication reminder silently. `NotificationReadiness` registers once and asks once, lazily on every scheduling path; the startup registers the channels without prompting.

### P3-3 — the merchant's iOS permission purpose strings (merged from `wp-p33`)
Ten slots (camera, photo library and add, location when-in-use and always, microphone, Face ID, contacts, calendars, Bluetooth) map to eleven plist keys — `location_always` writes the modern and the legacy key, as the template does today. A slot may carry one sentence or one per locale; a localized slot also gets `ios/Runner/<locale>.lproj/InfoPlist.strings`, a sorted `CFBundleLocalizations`, and the Xcode registration those files need (a file reference per locale, one `InfoPlist.strings` variant group, that group in the Runner group and in the resources build phase, the locales in `knownRegions`), with deterministic object ids. The base sentence that goes into `Info.plist` is the one for the merchant's default language, else the alphabetically first — a fixed rule so two runs never disagree. A slot the merchant leaves out keeps the template's text, so an export without the block is unchanged. Purpose strings refuse a tab and a line feed (a raw line break ends an entry in an Apple `.strings` file), and `ios.tracking_usage_description` now carries the same rule so the two cannot drift. 107 tests, 24 of 24 mutants killed; **Xcode has never opened the result.**

### P3-4 — native builds, re-probed (`6c96a613`)
The container still cannot install the Android SDK: `dl.google.com` and `maven.google.com` are refused by the network policy (`CONNECT tunnel failed, response 403`), and `maven.google.com` only redirects to `dl.google.com`, so the Android Gradle Plugin could not be fetched even with a pre-seeded SDK. iOS remains impossible here (Linux, no Xcode). A new workflow (`.github/workflows/android-build.yml`) builds the **template** debug APK on `ubuntu-latest`, whose image ships an SDK, and checks the artefact's package name against the template identity. A generated merchant export still cannot be built in CI because no asset bundle is committed (**OI-058**).

### Documents
`OPEN-ISSUES.md` (OI-048, OI-054..OI-057 closed; OI-058..OI-060 added), `DECISIONS.md` (D-031, D-032), `PROJECT-STATE.md`, `IMPLEMENTATION-BACKLOG.md`, `REPOSITORY-VISIBILITY.md` (the repository now reports **private**, which contradicts D-023 — recorded as **OI-060** for the owner, nothing was changed by this project), and the architecture documents of the configuration and theme contracts.

## 2026-10-21/22 — Session 3: Phase 2, the fully dynamic white-label core (owner directive D-023)

Findings are referenced by ID only; both repositories stay public (D-023). Decisions D-023..D-028. Store Syria was not touched. Nothing here was built with the Android SDK or Xcode.

### Done
- **Core without a merchant (P2-2/P2-3).** Synthetic template identity (`TemplateIdentity`: `White Label App`, `com.example.whitelabel`, `whitelabelapp`, `https://api.template.invalid`) replaces every former-merchant default; `lib/firebase_options.dart` is define-only; Firebase is an explicit unconfigured state (guarded push/auth/OTP flows); vendor portal, news feed, launch wordmark and onboarding fallbacks are build defines (`f0547b6`, `edc6210`, `11aa670`). Neutral first-party art generated by `tool/generate_template_assets.py` replaces the former merchant's art; language catalogues, `pubspec.yaml` (no identity-rewriting block), launch asset generator neutralised (`bd970a4`, `802957b`, `faafac7`, `1c1c999`).
- **Data-driven natives.** Android: `android/merchant.properties` drives `applicationId` and manifest placeholders, conditional google-services plugin, fixed neutral namespace, generator-owned `strings.xml`/`colors.xml`, three marker pairs (permissions, deep links, URL scheme) plus a `queries` pair added in review, cleartext off (loopback only in debug) (`45fd476`..`f85cfc8`, `4c4b087`). iOS: `Template.xcconfig` under a generated `Merchant.xcconfig`, `$(VAR)` in pbxproj/plists, the template tracks no Firebase client file and a build phase copies the merchant's, Firebase/Maps/Facebook start only when configured (`3e4346f`..`5c9f700`, `a6eac1e`). Template-state tests in `test/native/`.
- **Hashed legacy-identity denylist (P2-7, D-024).** SHA-256 + four-character mask entries; tokenising scanner (`lib/core/security/legacy_identity_scan.dart`), CLI `tool/scan_legacy_identity.dart`, release-gate integration (`legacy_identity_present`, by entry id only), CI step; documents use `[legacy:<id>]` aliases (`e9c0dad`, `b2c24dd`, `eb79bf3`). gitleaks baseline for the six findings already in the public history (`2f6f4dd`, `.gitleaks-baseline.json`); history not rewritten.
- **Merchant manifest and generator (P2-4/P2-5/P2-6, D-025).** Strict manifest parser, JSON Schema, canonical JSON with a parity corpus (`1ab9ecc`, `98606e5`, `e9b6751`); in-memory `FileTree`, allow-list `template.json`, orchestrator with generic/Android/iOS/asset transforms, output verification, deterministic ZIP, CLI, machine-readable report, offline `verify_merchant_export` (`2032c94`..`6834972`, `846cbbf`, `9813254`, `67d22f1`); synthetic merchants A and B with isolation, determinism and non-mutation tests (`test/generator/`, about 700 tests at the time).
- **Documents (P2-8).** `MERCHANT-MANIFEST.md`, `SOURCE-GENERATION-AND-EXPORT.md`, `BUILD-TIME-VS-RUNTIME.md`, `TEMPLATE-CONTRACT.md`, `MERCHANT-VARIABLES-INVENTORY.md`, `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md` (design only; GAP-160..172), decisions D-023..D-028, Phase 2/3 backlog (`d46155a`, `f9d37a5`, `6c69aec`).
- **Separation of sensitive security evidence (P2-9, D-027).** Weakness detail was reduced to id, coarse area, severity and status in the discovery, integration and architecture documents, the evidence dossiers and the open-issue list; the unreduced originals were handed to the owner in a private archive (`9bcf136` and the commits of this session's end). Git history keeps the older text.

### Independent review of Phase 2 and its fixes (57 confirmed findings, each addressed or recorded)
- `405c8e6` CI format step and the export-completeness test (two CI breakers).
- `f52358a` relative / trailing-slash directories; the output-path guard resolves `..` and links lexically; unexpected exceptions are exit 2.
- `9efb582` required `launch_mark` slot (validated inert SVG); `8efd083` iOS launch storyboard colour from `branding.launch_background`.
- `50c76d3` template reading (tracked links/submodules refused, git's recorded mode, LF, build output excluded), `forbidden_files.dart` (names by case/backup suffix, PEM content), export verifier hardening and `--expect-tree-sha256`; `bb86c81` machine files from an unpacked archive.
- `959a525` defines `APPLE_SIGN_IN_ENABLED`, `ATT_REQUEST_ENABLED`, `META_TRACKING_ENABLED`, `LAUNCH_BACKGROUND` derived from the manifest; warning `apple_sign_in_recommended`.
- `28a2fb9` manifest rules (control characters, `$(`/`${`, reserved URL schemes, build number ≤ 2100000000, hosts, channel ids, nesting depth, push-environment agreement), ExportOptions comment, vendor-app visibility (`merchant:queries`, `LSApplicationQueriesSchemes`).
- `f7d76e4` PNG size overflow and colour-key alpha; `0dd2066` report written after the output, denylisted names withheld from messages, bounded bundle reader; `ad27529` Pillow provisioned in CI and missing Pillow fails there; baseline regeneration documented.
- Runtime Dart (`053826e`..`03c183f`): device token no longer waits for the FCM topic; become-a-merchant shows only configured options; OTP refusal tells the shopper; capability gates for the Apple/Google buttons, the ATT prompt and Meta tracking; default Android notification channel created at startup; launch colour is a define; `1024d26` Facebook login asks for ATT only when the build opted in; `68da193` the OTP "or" separator needs a button.
- Scanner hardening (Unicode boundaries, joined/split/encoded forms, bounded time, unmatchable entries refused, the real list pinned): see the entries below once merged.

### Second independent review of Phase 2 (54 confirmed findings) and its fixes
Four parallel fix packages (generator tooling, manifest/asset validation, runtime Dart, scanner) plus lead-owned test fixes, merged as `wp-g1`, `wp-g2`, `wp-d2`, `wp-s2`:
- **Generator tooling (G1).** Decorated Firebase client file names refused; legacy-encrypted, PGP and UTF-16 private-key material detected; output paths resolved once (overlap, nesting and `..` spellings refused, partial trees cleaned up); only regular files read (a FIFO no longer hangs a run); text decided by content, so a CRLF checkout gives the same tree; linked parent directories never followed; the machine output of the template's own ignore files excluded without git; a work tree that differs from its commit reported; a development push entitlement refused in an export; the report always written and every message filtered through the denylist (`94c7a71`..`31852f8`).
- **Input and file validation (G2).** Vendor package names may carry upper case; `app.version` components bounded; the manifest parser never throws and refuses numbers it cannot represent canonically; URL fields must be absolute https URLs without credentials; no manifest string may hold a build-tool variable reference; secret-shaped material is found inside a string, not only as a whole token; messages echo at most 60 characters and never secret-shaped text (`lib/core/config/safe_echo.dart`, `secret_shapes.dart`); the iOS plist is read as a property list, so a decoy in a comment cannot change what the app is built against; the SVG gate matches local element names and closes the processing-instruction, entity and CSS-escape bypasses (`cec044e`..`6122c83`).
- **Runtime Dart (D2).** Fifth capability define `META_ADVERTISER_ID_ENABLED`, derived from `sign_in.facebook.advertiser_id_collection`, so the launch helper no longer overrides the manifest; the ATT prompt is iOS-only; the "or" separators are drawn only when a social button follows, with a neutral notice when none is; a blank store link counts as absent; the launch overlay's whole palette derives from `LAUNCH_BACKGROUND` (`lib/core/config/launch_palette.dart`) with a source scan that fails on a colour literal (`8d53229`..`e412860`).
- **Scanner (S2).** Entries that carry separators are found inside longer tokens; long numeric references, `\U` escapes and double-escaped `\u` are decoded; default-ignorable characters outside category Cf are read as invisible (`51378e2`..`d6d2e74`).
- **Tests and CI (lead).** The art tests no longer depend on test order or on python3 being installed; the CI Pillow-step guard ties pip, venv and `GITHUB_PATH` together and rejects four mutants that used to pass; the tracked-files branch of the legacy-identity scan is covered; the descriptor tests skip outside a git work tree (`b6b4fe0`, `5771fb5`, `db6ad98`, and the merge commit's follow-up).
- **Documents.** The 11 renamed denylist ids replaced their old spellings in 18 documents and 13 remaining brand tokens were masked as `[legacy:<id>]`, so `dart run tool/scan_legacy_identity.dart` reports 0 hard findings over 1595 files.
- **Not fixed, recorded instead:** OI-054 (PNG pixel-data validation), OI-055 (timing thresholds of the scanner performance tests), OI-056 (`build_legacy_denylist` give-away check), OI-057 (the former brand's colours still in the theme and the banner renderer). Findings 6 and 31 are documented limits (POSIX-only path handling; a matched file name is reported by its path).

### Verification of the final tree
See `PROJECT-STATE.md` ("Verified numbers"); Android and iOS builds were not run.

## 2026-10-21 — Session 2: Phase 1 (Flutter foundation hardening and configuration adoption)

Findings are referenced by ID only in this section while the repository is public (OI-033).

### Done
- docs: repository-visibility review (`4216d62`): both repositories public; recommendation, interim controls, security rule (OI-033, D-017); PR #1 description sanitised
- **SEC-6** session teardown (closes OI-021 for the logout buttons, the 401 handlers and account deletion; the block push is not covered in release builds, OI-048; tests first, 14 new tests = 6 teardown + 2 local cache + 6 reset listener, three mutants of the teardown all caught):
  - `DioClient.clearSession()`: token and `Authorization` header cleared (requests go out like a fresh install's), memory/disk caches and in-flight requests dropped, a session epoch stops a late answer from re-entering the cache
  - `AppDatabase.deleteUserScopedCache(keepPrefixes, keepKeys)` + `publicCachePrefixes` / `publicCacheKeys`: every cached row except config and theme is private by default (the shop-config row is stored under the bare key and was wrongly deleted at sign-out until `145777e`, see the final-review entry)
  - `SessionTeardown` / `SessionEvents`: credentials first, then caches (best effort), then a notification; wired through `AuthRepository.clearSharedData()` so the logout buttons, the 401 handlers and account deletion use it; a guest's 401 keeps the legacy minimal behaviour. **One push-triggered session end is not covered in release builds** (OI-048, SA-012; backlog SEC-8). The commit title of `ed63c63` and earlier wording of this entry listed the block push as covered; that was wrong
  - `SessionResetListener` (in the app builder) resets cart, address, profile, order, wishlist, checkout, wallet, loyalty, coupon and refund state; `resetForNewSession()` added to wallet, loyalty, coupon, refund

- **BLD-2 / OI-030** fail-closed release configuration (D-018; the validation never needed Firebase or signing material, so BLD-2 left the "blocked" list):
  - `AppEnvironment` is pure Dart and resolves to production in any release binary (`dart.vm.product`), whatever `APP_ENV` says; debug, profile and tests keep the define
  - `lib/core/config/build_config_validator.dart` + `tool/validate_build_config.dart`: `--release` requires an explicit `APP_ENV=production`, rejects unknown keys, local/private API hosts, plain http, a trailing slash, placeholders; `--strict` requires `STORE_KEY`; APP_VERSION must equal the pubspec version; `white_label/release.example.json` added
  - `tool/test_release_environment.sh` compiles a probe with `dart compile exe` for five APP_ENV variants (none, development, staging, a typo, production), runs a JIT control and two override probes (24 checks; 8 checks fail against the old behaviour)
  - CI runs the validator on the example (must pass), on `dev.json` (must fail) and the AOT proof; 11 + 3 new unit tests, 5 validator mutants caught
  - **Customer-visible for the legacy app:** release builds enforce TLS for every host (OI-035)

- **CFG-2** `resolveMerchantConfig` (startup): `MerchantConfigResolver` runs once in `di.init()`; the only source is the optional bundled document named by the new `MERCHANT_CONFIG_ASSET` define (empty by default, so a plain build reads nothing and registers exactly the former fallback); a missing, corrupt, invalid or other-store document falls back and is reported in `rejected`; `MerchantConfigResolution` and `MerchantRuntimeConfig` are registered in the locator; 10 new tests (the DI line itself is not unit-tested: `di.init` needs the full platform)

- **LIC-2** Syncfusion date picker replaced (D-021): `pickDateRange` (`lib/common/basewidget/date_range_picker.dart`) wraps the Flutter SDK range picker (BSD), used by the wallet and loyalty filter sheets; `CustomCalendarWidget` and the `syncfusion_flutter_datepicker` dependency removed (lock diff: that package only). 7 tests first (5 for the helper, incl. Arabic/RTL and unusable initial ranges; 2 drive the real wallet and loyalty sheets end to end), 2 guard mutants caught. Visible change: the SDK's Material range dialog instead of an inline calendar; a start-only range is no longer possible (a single day is start = end). Device check of the look is pending.

- **FB-3..FB-6** merchant-owned Firebase configuration (D-019; tests first, 38 new tests in `test/core/firebase/`):
  - `lib/core/firebase/`: lenient parsers for `google-services.json` / `GoogleService-Info.plist`; consistency check between both files, the application id, the bundle id, the Google server client id and the eight `FIREBASE_*` defines (as first written it compared only the two app ids and the sender id; the API keys, bucket and OAuth client ids joined in `b682b43`, see the final-review entry); refuses retired project ids, placeholders and any service-account / private-key material (never echoed); identifiers are masked in messages
  - `lib/firebase_options.dart` reads build defines (defaults = the legacy shop's values, so a plain build is unchanged); `main.dart` uses `initializeFirebase` (native default app tolerated, `duplicate-app` falls back, a failure at that call no longer aborts the launch)
  - `tool/validate_build_config.dart --firebase-android/--firebase-ios`; `--strict` requires both files; CI runs it on fictional fixtures `test/fixtures/firebase/`
  - FB-6: the Xcode project references `Runner/GoogleService-Info.plist` instead of the stray root plist (OI-001); guarded by a text-level test that fails on the old reference. **Not verified:** Xcode build, device start. The stray plist is not deleted (needs FB-1)
  - a fake PEM in a test tripped the secret scan; it is now assembled at run time

- **PUB-1 / PUB-2** merchant publishing identity (D-020; tests first, 38 + 5 + 6 new tests, 15 mutants of the model each caught):
  - `lib/core/config/publishing_identity.dart`: Android upload-key alias and SHA-256 fingerprint, Apple Team ID, profile *name*, push environment, `secret:<name>` references; secrets (by value at any depth; by field name at the top level and in the `android`/`ios` sections, and, since `adc82b9`, at any depth below an unknown container), an Apple ID password and Google's Play app-signing key are refused and never echoed (the first version checked names only at the top level and in the two sections)
  - `checkMerchantBuild` / `tool/validate_build_config.dart --publishing`; `--strict` requires the document; CI passes the fictional fixture `test/fixtures/publishing/acme.publishing.json`
  - templates without values: `android/key.properties.example` (keys tested against the Gradle guard's list), `ios/ExportOptions.plist.template` (three placeholders, exports, never uploads)
  - **Not verified:** any real signing (no keystore, no Xcode, no Play/App Store)

- **CFG-3** legacy configuration adapter (tests first, 38 tests + 1 for `copyWith`, 13 mutants of the adapter each caught): `mergeLegacyShopConfig(base, ConfigModel?, isIos:)` in `lib/features/splash/domain/services/legacy_config_adapter.dart` reads the legacy `GET /api/v1/config` model as a `MerchantRuntimeConfig`. Precedence: published merchant configuration > legacy shop > build fallback. Legacy quirks are not copied (the string "null" phone, inactive currencies, a dangling default currency, a switched-off forced update); an absent or unrecognised flag is "no decision", never a silent off (for `guest_checkout` and `decimal_point_settings` this became true only with `3c99322`: `ConfigModel.fromJson` fills in 0 and 1 for a missing key and the first version of the adapter read those fill-ins as the shop's decision, which could switch guest checkout off; see the final-review entry). **No screen consumes it yet**, so no behaviour change; `MerchantRuntimeConfig.copyWith` added for it

- **API-1** typed endpoint catalogue (tests first; 9 tests, 8 mutants of the catalogue and the forwarders each caught): `lib/core/network/legacy_endpoints.dart` holds the 163 endpoint names (158 distinct paths) in seven groups with a typed registry (`LegacyEndpoint`: name, path, `EndpointGroup`, `takesSuffix`); `AppConstants` forwards under the same names, so no call site changed. (Now 164 names / 159 paths: API-2 added the probe path `cacheDurationUri` = `/api/v1/cash`.) The existing path golden was untouched by this move and `test/goldens/legacy_endpoint_names.txt` (name → path, captured from the code before the move) proves every name still points at its original path. No behaviour change

- **CI-2** supply-chain pins (OI-032, closed as C-019; tests: `test/ci_supply_chain_test.dart` 6 + `tool/test_setup_checksum.sh` 21 checks, 13 mutants caught): CI actions pinned to commit SHAs with their release in a comment; `tool/setup_dev_env.sh` checks the Flutter archive against a pinned SHA-256 before extraction (manifest value, confirmed by hashing the real download) and refuses a malformed override; the Gradle wrapper has `distributionSha256Sum` (from gradle.org/release-checksums; not re-derived by download); CI also runs the installer scenarios

- **LIC-4 / LIC-5 / LIC-6** fonts, audio and licence notices (D-022; tests first):
  - SF Pro Rounded (Apple: "may not embed") removed; its two sites use the bundled OFL `IBM_Plex_Sans_Arabic` with `height: 1.2`; the font file is deleted from the tree; `test/licensing_guard_test.dart` checks declared families, the absence of `SF-Pro`, and an OFL marker inside every bundled font file (it reads the font `name` tables)
  - the ocean mp3 (provenance unproven) is replaced by `assets/music/ocean-waves-loop.wav`, synthesised by the committed deterministic `tool/generate_ocean_loop.py` (CC0, seamless, level-matched, 2.6 MB); the Mental Health screen uses one constant and `startAmbientLoop`, so a failing sound no longer stops the breathing exercise (before: an uncaught exception before the overlay); the old file stays in git history
  - `tool/licenses/license_inventory.py` classifies all 355 packages by licence text and fails CI if a shipped package is not permissive without a documented exception (13 in force: 9 Syncfusion, 4 MPL-2.0) or if `docs/legal/THIRD-PARTY-LICENSES.md` is stale; 24 Python tests, 12 mutants caught
  - More > Open-source licenses opens Flutter's licence page with extra entries for the font OFL texts and the first-party audio; new key `open_source_licenses` in all five language files
  - `docs/legal/ASSET-PROVENANCE.md`: what is cleared, replaced, or still UNKNOWN (images, Lottie, notification sound, logos)
  - **Not done / not verified:** the Syncfusion PDF viewer is still shipped (device verification needed before a swap); the loop was measured, not listened to; no release build was inspected for the MPL-2.0 packages

- **LIC-3 (prepared, not switched)** native PDF preview: `NativePdfPreview` on `flutter_pdfview` (MIT; pinned exactly) selectable with `--dart-define=PDF_PREVIEW_ENGINE=native` (new define, validated: `pdf_preview_engine_invalid`); default stays the Syncfusion viewer because rendering equivalence cannot be proven without a device (owner rule). It downloads with a bare Dio (no token to preview hosts), checks `%PDF-`, caps size, shows loading/error/Retry, indicates `page / total`, and cleans up its temporary file; three new messages in five languages. 23 Dart tests (the real `PDFView` through mocked platform views on Android and iOS); FakeNetwork gained byte replies. Procedure and device checklist: `docs/legal/PDF-VIEWER-REPLACEMENT.md`. **Syncfusion packages are still shipped.** **Not covered by that switch:** `flutter_pdfview` is a dependency that predates this work and its Android libraries (AndroidPdfViewer, a PdfiumAndroid wrapper with a prebuilt libpdfium, resolved from JitPack) are linked into every Android build whatever `PDF_PREVIEW_ENGINE` says; their notices are not registered in the in-app licence page and the artifacts are not pinned (OI-047, backlog LIC-8; first written as a pre-switch device check, which was wrong).

- **API-2** transport and cache boundaries (tests first; mutants caught: 21 cache + 24 upload):
  - `ApiResponseCache` (`lib/data/datasource/remote/dio/api_response_cache.dart`): the static memory/disk cache, in-flight de-duplication, session epoch and server-provided lifetime left `DioClient`; injected clock; characterised first by 15 tests against the old code (fake network; `test/data/dio_client_transport_test.dart` holds 16 now, the multipart one came with the upload move), then 20 on the class (`test/data/api_response_cache_test.dart`). Two hardenings: a corrupt disk copy is a miss instead of an exception on every call; a response that cannot be written to disk is still served. The cache-duration probe path `/api/v1/cash` joined the endpoint catalogue (both goldens updated)
  - `test/helpers/fake_network.dart`: records requests (headers, bodies, multipart parts), scripted replies/failures/held requests/byte replies; used by every network test since
  - **five direct `package:http` uploads moved onto DioClient** (profile update, review submit/update, refund request, chat message, support ticket create/reply) through one function, `sendMultipart`. Transport only: each repository still builds the same `http.MultipartRequest`, so the server receives the same multipart bytes (checked against a loopback server: same boundary style, part headers, field and file order, exact content length). What changes: the identification headers (`lang`, `X-Platform`, `X-App-Version`, `X-Client-Id`), the 60 s connect/receive timeouts, the logging interceptor and TLS policy, shared keep-alive connections; the token is read from the client (a caller-set bearer wins; an empty bearer for guests, as before); `Accept` stays unsent. No more `Get.context`/`Provider`/`main.dart` in those repositories; the log lines that printed the customer's review text were removed
  - `test/transport_guard_test.dart`: no `request.send()`, only two documented `http.get` callers (OI-045), and a ratchet over the twelve repositories that still import `main.dart` or use `Get.context` (OI-046; eleven when first written, the scan then missed `DataSyncRepo` in the misspelt `lib/data/reposotories/`, fixed in `2ac987e`)
  - the workflow's skeptic reviewers found only low-severity wire differences in a first, Dio-encoded version; a second round of automatic fixes re-created package:http's behaviour with per-repository copies, which was replaced by this single shared function (the 154 repository tests, which pin field order, file parts and statuses, carried over with 13 expectations adapted)
  - **Not verified:** any server (OI-044); the controllers still have no error handling around these calls (OI-043)

### Final review of Phase 1 (skeptic-verified): fixes
A last adversarial review of the branch (every finding challenged by a skeptic) confirmed findings that are fixed below. They are named by class and ID only while the repository is public (OI-033). Residuals: OI-047, OI-048 (see "Deliberately not changed").

Code and tests (one concern per commit):
- `145777e` (SEC-6 follow-up, cache): the shop-config cache row, which `SplashController` stores under the bare key `AppConstants.configUri`, now survives sign-out. `AppDatabase.deleteUserScopedCache(keepPrefixes, keepKeys)` plus `publicCacheKeys`; the test seeds the bare key (the prefix list never matched it, so the row was deleted with the private ones)
- `b682b43` (BLD-2 / FB-3 follow-up, strict release gate; `tool/validate_build_config.dart` / `checkMerchantBuild`): compares `FIREBASE_ANDROID_API_KEY` and `FIREBASE_IOS_API_KEY` (equal to the file's key) and `FIREBASE_STORAGE_BUCKET` (equal to the file's bucket when it has one) with the Firebase files; requires the OAuth client-id defines `FIREBASE_ANDROID_CLIENT_ID` / `FIREBASE_IOS_CLIENT_ID` to start with the files' project number (iOS: equal to the plist `CLIENT_ID` when the plist lists one; an empty value means "none" and is allowed); reports `firebase_define_missing` for any of those five defines that is left out (error under `--release` / `--strict`, warning otherwise), because an omitted define compiles in the legacy shop's value. A whitespace-only `STORE_KEY` no longer satisfies `--strict`. The `APP_VERSION`-vs-pubspec comparison finds `pubspec.yaml` relative to the tool (not the working directory), accepts a quoted version, and `--release` / `--strict` fail with `pubspec_version_unreadable` when it cannot be read. New CLI test `test/tool_validate_build_config_test.dart`
- `adc82b9` (PUB-1 follow-up): secret-named fields (password, token, p12, ...) are refused at any depth below an unknown container (before: top level and the `android` / `ios` sections only); secret-looking values were already refused at any depth
- `3c99322` (CFG-3 follow-up, 5 new tests): `ConfigModel.fromJson` records `guestCheckOutDefaulted` / `decimalPointSettingsDefaulted` when it fills in `guest_checkout` (0) / `decimal_point_settings` (1) because the key was absent; `mergeLegacyShopConfig` treats those fill-ins as no decision (the legacy screens still see the same values)
- `2ac987e` (tests only): `asset_licenses_test` uses its own bundle (it was order dependent); `ci_supply_chain_test` checks every checkout and job structurally and is tested against 8 mutants; `transport_guard_test` also scans the misspelt `lib/data/reposotories` and the singular `repository` directories, which adds `DataSyncRepo` to the ratchet, so **twelve** repositories still use `main.dart` / `Get.context` (OI-046); the signing-template ignore test tolerates a missing git; the date filter tests accept a month rollover. The CI format step now also covers `test/tool_validate_build_config_test.dart` and `test/date_filter_flow_test.dart`
- `4bd3b48` (comments only): comments that overstated what the code does, in four files

Documentation corrected against the repository (each number re-measured): the block push is no longer listed as covered by SEC-6 (it is OI-048 / SEC-8); test counts (LIC-2 7, SEC-6 14, API-2 cache 20, health illustrations 56 WebP); the APP_ENV probe described as five compiled variants plus a JIT control and two override probes; API-1 / API-2 counts (164 names, 159 paths; the `/api/v1/cash` row of the contract matrix); the "eleven" repositories of OI-046 are twelve; CI-2 records the green runs instead of "pending"; the Firebase cross-check, the publishing-identity field-name check and the CFG-3 "absent flag" statements say what the code does at HEAD; the PDF replacement page no longer treats the native-library notice and JitPack as pre-switch device checks (OI-047 / LIC-8); the repository-visibility register classifies the files that hold exploit-level mechanics of unfixed Store Syria defects as Restricted (nothing moved or redacted, visibility unchanged: moving is the owner's step, OI-033); `docs/legal/license-exceptions.json` names `flutter_local_notifications_linux` among the routes to `dbus` (its generated `THIRD-PARTY-LICENSES.md` was regenerated with `--write`; `license_inventory.py --check` prints ok: 355 packages, 13 exceptions).

Deliberately **not** changed:
- **Push-triggered session end (OI-048, SA-012, backlog SEC-8):** not covered in release builds; only the claims were corrected (SEC-6 covers the logout buttons, the 401 handlers and account deletion). The fix needs a product confirmation, a test and a release-build device check. Mechanics: OI-048 / SA-012.
- **`flutter_pdfview` native libraries (OI-047, backlog LIC-8):** no dependency or code change. Their notices and the unpinned JitPack artifacts are a licence and supply-chain action for the owner; the archives could not be downloaded here, so their contents are unverified
- **Date filter tests:** they keep the real clock (no injection) and are only made tolerant of a month rollover
- Store Syria (read-only) and the repository's visibility are untouched

Verification as recorded by the session at `4bd3b48`: `flutter test --no-pub` 629 passed (also with `--test-randomize-ordering-seed=random`), analyzer 251 issues / 0 errors (baseline unchanged). flutter-ci runs 56/57 on `4bd3b48` succeeded. **Not run:** any Android or iOS build, any device; the documentation pass did not re-run `flutter test`.

## 2026-10-20/21 — Session 1: Phase 0 discovery, foundation, project memory

Baseline `9b4206c`. Verified at the end of the session: analyzer 0 errors / 78 warnings / 173 infos; `flutter test` 165 passed (18 files); `tool/test_release_signing_guard.sh` 33/33 scenarios; gitleaks 0 findings. Android/iOS builds were not possible. The branch was then reviewed by an independent adversarial workflow (4 reviewers, each finding challenged by a skeptic): 24 confirmed findings, all low severity after verification, 2 refuted. A second review of the fixes themselves confirmed 16 more (all low; 2 refuted). All fixes are listed under "Review fixes".

### Code and behaviour
- `da5e814` fix: compile against dio 5.11 and awesome_notifications 0.12 (analyzer errors 2 → 0; 6 test files can compile again)
- `f5c14de` build: commit `pubspec.lock`; un-ignore it
- `d706530` chore: remove `backup_chat.ps1`, `test_carousel.dart`, `update_lang.dart`, stale root `localization/` and `push_notification/` copies (grep-verified unreferenced)
- `0c7e570` security: remove token/PII logging (DioClient, AuthRepository, social login, Meta tracking, forgot-password)
- `c567fd8` security: remove the remaining credential/PII log statements (checkout, profile, phone verification, tracking permission, Apple sign-in, API error handler)
- `6ee9a7e` security: the bearer token is no longer persisted in the drift response cache (`encodeCacheHeaders`)
- `7e9c58a` security: "remember me" stores the identifier, never the password; legacy records are scrubbed on first read. **User-visible:** the password field is no longer pre-filled (D-015)
- `2ac8759` fix(theme): overflow fixes in `_StatTile` and `_ShippingCutoff` (render-matrix 91/93 → 93/93)
- `2b8bc09` feat(config): `lib/core/config` white-label foundation, `AppConstants` identity via `BuildDefines`, `APP_ENV`-gated TLS bypass, DI registration, 41 new tests (39 config + 2 endpoint-golden)
- `e0bc306` build(android): release builds fail instead of debug-signing (**not executed**, no Android SDK)
- `6cbb281` build: `package_rename` to dev_dependencies, `flutter_facebook_auth` pinned, README rewritten
- `d5ae9c7` chore: ignore secret and signing material patterns

### Review fixes (independent review of the branch; each with a test or a validated scenario)
- `83b89d6` fix(config): mixed-case default locale/currency, `min_app_version_invalid` warning, store-key binding in the resolver (D-016), non-finite JSON numbers, corrupt/throwing sources recorded as `source_unreadable`, trailing slash on the API base URL, punycode TLDs and `com.example` matched by segment, defaults pinned in tests (10 tests failed first)
- `75276e4` security: legacy remember-me password scrubbed at startup (a user who stays signed in never opened the login screen)
- `421c13d` fix(theme): `2ac8759` had shrunk stat-tile text to ~5px for long labels; width is pinned again so the label wraps and only a height overflow scales
- `cc19afc` security: drift schema v2 blanks bearer tokens already stored in `cache_response.header` (closes OI-025), tested on a real v1 database file
- `1e70fc3` tooling: PATH persisted before `pub get`; SDK install staged and refuses to delete a non-SDK directory; Linux-x86_64 check; SHA-256 pinned inside `tool/scan_secrets.sh` (4 platforms) with exit 1 = findings / 2 = could not scan; anchored gitleaks allowlist; read-only CI token; machine-specific path removed from `tool/dart_mcp.sh`
- `688e395` build(android): guard matches only signing/packaging tasks, requires all four keystore keys and an existing file, honours `android.injected.signing.*`; `tool/test_release_signing_guard.sh` (real Gradle, also a CI job; the commit message says 24 scenarios, there were 21 — see `4411976`)
- `4411976` fix: second review (16 confirmed, all low): the cache migration now also overwrites the old token bytes (`secure_delete`, `cookie` headers, `VACUUM`; the first version only blanked the column and left the bytes in the SQLite file; new test scans the file); `scrubLegacyLoginRecord` never throws; the store key is compared trimmed; `scan_secrets.sh` no longer reports an unreadable git history as clean, supports macOS `shasum`, exits 2 on infrastructure failures; the guard regex accepts underscore flavours and the guard test has 33 scenarios (7 guard mutants all caught); CI fails instead of skipping when Gradle is missing; stale documentation corrected
- Not fixed, recorded: OI-030 (release binary without `APP_ENV=production` keeps the legacy TLS bypass; policy D-005), OI-031 (AGP side of signing unexecuted), OI-032 (actions/Flutter archive/Gradle wrapper not pinned)

### Tooling and CI
- `cf54345` ci: Flutter analyze/format-new-code/test workflow
- `ec24e2b` tooling: idempotent `tool/setup_dev_env.sh`, cloud SessionStart hook, Dart MCP server (`.mcp.json`)
- `ef33832` tooling: tooling registry, vendored engineering skills, Dart MCP launcher, pinned gitleaks scan (`tool/scan_secrets.sh`, `.gitleaks.toml`)
- `1762272` project skills `frontend-design`, `ui-ux-pro-max` (pinned 2.15.0, web-only sub-skills pruned) + `skills-lock.json`
- `9379603` style: format new files only

### Docs
- `6fbb7c5` rules, decisions, white-label architecture, config contract, build/release strategy, feature capabilities, repository inventory, test baseline
- `5a5b828` CLAUDE.md, AGENTS.md, open issues, backlog, changelog
- `28340be`, `3553b91` discovery evidence, API inventory, external-integrations inventory
- `edead79`, `b53f630` architecture, security, dependency, debt, theme-engine and Firebase/OTP documents, then their review corrections
- `4b203d3`, `bcdccdd`, `6b5625f` Store Syria snapshot, API contract matrix (189 rows), gap register (85), deferred work, evidence
- `503d8a1`, `f9044ff` open issues OI-001..OI-029 and backlog from verified findings; fixed issues closed
- `55e9c31` Feature Preservation Register (232 rows), 23 feature dossiers, feature compatibility matrix
- `e5c05ec` executive summary
- final commit of the session: `PROJECT-STATE.md`, `SESSION-HANDOFF.md`, D-015, backlog corrections, this changelog
