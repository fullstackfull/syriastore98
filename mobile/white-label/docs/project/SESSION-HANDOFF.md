# Session Handoff

Written for the next Claude Code conversation (or a human). Read after `CLAUDE.md` and `PROJECT-STATE.md`. Replace this file's "Latest session" section at the end of each substantial session; keep older sessions as a one-line history at the bottom.

## Session 14 (2026-12-21) — Phase 07 Stream B: Store Syria api/v1 integration begins (branch `claude/phase07-customer-commerce`)

### Read this first
1. **The backend now HAS a customer API.** Store Syria branch `claude/phase07-app-builder` @ `e3d12c4ad` serves store-scoped `api/v1/{slug}/...` (AB-08/09 Stream A), pinned by its own `tests/Contract/CustomerApiV1ContractTest`. Recorded in `docs/integration/API-CONTRACT-MATRIX.md` as the new `api/v1` section (`EXISTS_COMPATIBLE_V1` at that branch commit) — it supplements, does NOT overwrite, the `1eebc721` main verification, and it is NOT yet on main.
2. **Integration is a config-selected adapter, legacy preserved (protocol).** `lib/core/store_syria_v1/`: `StoreSyriaV1Client` (http; store+base from `MerchantRuntimeConfig`, never hard-coded) and `StoreSyriaAuthRepository extends AuthRepository` overriding **login+logout** against api/v1, translating the envelope to the legacy body the controllers parse. Selected ONLY when the merchant document sets `api.backend == "store_syria_v1"` (`MerchantRuntimeConfig.useStoreSyriaV1`, parsed from the manifest, default legacy). DI picks it at the `AuthRepository` registration in `lib/di_container.dart`; the legacy 6amMart adapters stay registered + default; the legacy endpoint golden is untouched.
3. **Done this slice:** auth login+logout journey, tested (`test/core/store_syria_v1/store_syria_auth_adapter_test.dart`, 3 passed; `flutter analyze` clean on touched files).
4. **DONE so far (config-selected adapters, MockClient-tested, pushed):** auth register+login+logout (`StoreSyriaAuthRepository`), profile READ + **UPDATE** (`StoreSyriaProfileRepository.getProfileInfo` + `updateProfile` → `PUT api/v1/{slug}/profile`, synthesising the `http.StreamedResponse` the controller consumes). **10 tests** in `test/core/store_syria_v1/` (5 auth + 5 profile). Pattern proven across two feature repos; DI selects each at its `registerLazySingleton<...>` the same way. Backend gaps found and recorded in `BACKEND-GAP-REGISTER.md` §14: GAP-V1-01 (profile image upload), GAP-V1-02 (signed-in password change), GAP-V1-03 (address geo lookups).
5. **NEXT slices (each a faithful adapter behind its interface + a MockClient test, same pattern) — with the traps found while doing auth/profile:**
   - **profile UPDATE**: ✅ DONE (2026-12-21, commit on `claude/phase07-customer-commerce`). Mapped onto `PUT api/v1/{slug}/profile` (first_name/last_name/mobile), synthesising the `http.StreamedResponse` the controller reads (`{message}`@200 / `{errors:[{message}]}`@non-200). Image upload and signed-in password change have no v1 door → GAP-V1-01/02; a typed password is surfaced as 422 "not available", not dropped.
   - **addresses**: ⚠️ RE-SCOPED — CRUD does NOT map cleanly after all. The v1 `addresses` payload carries numeric `country_id/state_id/city_id`; the legacy `AddressModel` stores/show city/state/country as **names** (free text), and the app's address FORM collects them via `country_list/state_list/city_list` pickers that **api/v1 does not have** (GAP-V1-03). So: READ (getList) + DELETE map (getList shows ids-as-strings until the lookups exist); **ADD/UPDATE are blocked** — the form cannot produce valid ids without the pickers. Do read+delete now only if needed; the write half waits on GAP-V1-03 (owner-gated backend work). `AddressService.getList` iterates `response.data` as a bare list → the adapter's getList must return `ApiResponseModel.withSuccess(Response(data: <list of legacy address maps>))`; map v1 `full_name→contact_person_name`, `title→address_type`, `postcode→zip`, `city_id/state_id/country_id→city/state/country` (as strings).
   - **catalogue** (products/categories/detail/search) — **BROWSE DONE** (`StoreSyriaCatalogueRepository.getBrandOrCategoryProductList` → `GET api/v1/{slug}/products?category_id|brand_id&q&per_page&page`, 4 MockClient tests, revert-and-fail mutation proved the `reviews_avg_rating` stringify guard bites; config-selected in di_container). **One recipe correction baked in:** `reviews_avg_rating` must be STRINGIFIED (`.toString()`) — the model assigns it to a `String?` field, so a raw numeric `average_rating` throws. **SEARCH DONE** (`StoreSyriaSearchRepository.getSearchProductList` → `GET search`, single-facet per GAP-V1-06, shares the extracted `store_syria_catalogue_mapping.dart`; 4 tests). REMAINING catalogue slices: product **detail** — **DEFERRED on GAP-V1-05** (the app fetches detail by SLUG, `.get(slug)`, but v1 `products/{id}` is id-based and casts a slug to 0 → 404; needs a backend `products/by-slug/{slug}` door, so detail stays on the legacy adapter), and the **home-section fetchData path** (`getProductModelByType`/`getRecommendedProduct`/… — a different mechanism: cache-aware `fetchData<T>` + `DataSourceEnum`; and the merchandising tabs have no v1 flags → GAP-V1-04, stays on legacy). The strict parses that crash (all null-guarded EXCEPT the wrapper's `limit`/`offset`): wrapper `ProductModel.fromJson` does `int.parse(limit)`,`int.parse(offset)` (REQUIRED) and reads `total_size`; `Product.fromJson` crashes only on a PRESENT-but-wrong-TYPE value for `refundable` (int.parse), `unit_price`/`purchase_price`/`tax`/`discount` (`.toDouble()` → must be a `num`, never a String), `shipping_cost`/`multiply_qty`/`reviews_count` (parse). **Safe recipe: emit only display fields in their exact types, OMIT the rest.** Build the legacy map IN DART (control the types). Per product: `{id, name, slug, 'unit_price': price(double), 'discount': price-final(double), 'discount_type':'amount', 'current_stock': product_stock ?? 0, 'thumbnail_full_url': {'key':'cover','path': cover_image_url, 'status':200}, 'reviews_avg_rating': average_rating, 'status':1}` (`ImageFullUrl` = `{key,path,status}`; the card reads `thumbnailFullUrl.path`, and status≠200 blanks it). Wrapper: `{'total_size': pagination.total, 'limit': pagination.per_page, 'offset': pagination.current_page, 'products':[...]}`. v1 shapes: `CatalogueController::productArray` = id,name,slug,category_id,price,sale_price,final_price,cover_image_url,average_rating,stock_status,product_stock; list door wraps in `{products, pagination:{total,per_page,current_page,last_page}, is_search}`; detail `show` adds description/detail/specification/images/variants + `pricing_note:'display_only_authoritative_at_checkout'`. The adapter must override the several product-fetch methods (latest/featured/category/search/detail) — it's the biggest slice and unblocks wishlist+cart+checkout (all parse `Product.fromJson`).
   - **wishlist**: ✅ DONE (`StoreSyriaWishlistRepository` get/add/delete → `api/v1/{slug}/wishlist`, bearer token, product_full_info via the shared mapper, client-side name search; 5 tests). **Product REVIEWS**: ✅ DONE (`StoreSyriaReviewRepository` list+submit → `products/{id}/reviews`; title derived from the comment, images/order-wise deferred — GAP-V1-07; 4 tests). addReview is gated server-side by `ReviewEligibility`+`VerifiedPurchase` (a refusal is 200 status:0 → non-200 StreamedResponse carrying the message).
   - **cart**: ✅ DONE (`StoreSyriaCartRepository` list/add/update/remove + `store_syria_cart_mapping.dart`; 10 tests; money keystone, mutation-verified). coupon ✅ DONE (`StoreSyriaCouponRepository.get` server-authoritative apply; 3 tests). shipping ✅ DONE (3 tests; `V1Envelope.rawData`/`dataList` added for top-level-array envelopes). address read ✅ DONE (`StoreSyriaAddressRepository` getList+delete; names null=GAP-V1-03; add/update deferred; 4 tests).

   **checkout + COD (B07): ✅ DONE** (`StoreSyriaCheckoutRepository.cashOnDeliveryPlaceOrder` resolves address_id→billing_info ids → POST checkout payment_type cod, NO amount, server-authoritative total, dup-submit guarded server-side, returns order_ids; 3 tests). **NEXT = B09 orders+tracking** (`GET orders`/`POST orders/detail`/`orders/cancel`/`orders/returns` → OrderRepository + OrderModel mapping), then B10 loyalty+referrals (`GET loyalty`), B08 payment-methods list (COD is the only live path; gateways sandbox/deferred), B11 reconcile + product-detail, then B-FINAL gate. **B01 BACKEND IS DONE (syriastore98 `254a51ff2`): `GET products/by-slug/{slug}` (detail) and `geo/{countries,states,cities}` doors exist and are contract-tested — so the product-detail adapter (`ProductDetailsRepository.get(slug)` → `GET products/by-slug/{slug}` → `ProductDetailsModel`) is now UNBLOCKED, and the address name display / write can use the geo doors.** syriastore98 local + origin are at `254a51ff2`; B-FINAL runs the full gate against that tree. **Original B07 study (kept for reference):**
   - **The adapter is `StoreSyriaCheckoutRepository extends CheckoutRepository`**, override `cashOnDeliveryPlaceOrder({addressID, couponCode, couponDiscountAmount, billingAddressId, orderNote, ...})`.
   - **It must resolve `addressID` → `billing_info` ids** by calling `GET api/v1/{slug}/addresses` (the v1 address carries `country_id`/`state_id`/`city_id`/`full_name`/`phone`/`address`), finding the row whose `id == addressID` (and `billingAddressId` for the billing geo, else same as delivery).
   - **`place_order` (= v1 `POST checkout`) request body** (verified in `ApiController@place_order`, rules at ~4270): `{customer_id` (a validation formality the handler IGNORES — authz is the token, same as cart_qty — send the stored userId or '0'), `billing_info` (REQUIRED), `payment_type: 'cod'` (validated by `StoreOffersRelayChannel`; 'cod' is allowed), `coupon_code`, `order_note}`.
   - **`billing_info` keys `place_order` actually reads** (verified by enumerating `$billing['...']` + `billing_info['...']` across 4211–5250): `firstname`, `email`, `billing_user_telephone`, `delivery_country`/`delivery_state`/`delivery_city` (ids), `billing_country`/`billing_state`/`billing_city` (ids). Build: firstname=full_name, email='' (v1 address has none; non-critical — used only for optional stock mail), billing_user_telephone=phone, delivery_* from the delivery address ids, billing_* from the billing address ids.
   - **COD response the controller expects** (checkout_controller ~230–271): success `response.data` must carry `{new_user: false, order_ids: <id or "[id]">, message}`. Map from place_order's success return (read its final `$this->success(...)` for the order id shape). On a v1 refusal, map to a non-200 so the controller shows the message.
   - **No dup submit**: the app already guards `_addToCartLoading`/button state; keep the adapter idempotent-friendly (one POST per call); do NOT retry a place_order on timeout (a retry could double-create). 
   - **Totals**: do NOT send an amount — place_order computes the authoritative total server-side from the cart (that's the money invariant). The adapter sends only identifiers + coupon_code.
   - After B07: payment (B08 — v1 `GET payment-methods`; COD is the only approved live path, gateways sandbox/deferred), orders+tracking (B09 — v1 `orders`/`orders/detail`/`orders/cancel`/`orders/returns`), loyalty+referrals (B10 — v1 `loyalty`), B11 reconcile + product-detail adapter once B01's slug door lands. Each behind its interface, config-selected in di_container, MockClient-tested.

   **CART SLICE — STUDY DONE, build it carefully (money path, give it the tenant-authz lens):**
   - **Key architectural finding (verified in `syriastore98` routes/api.php A6–A9):** the v1 cart/coupon/shipping/checkout routes **DELEGATE to the existing WorkDo `ApiController` handlers** (`cart_list`, `addtocart`, `cart_qty`, `cart_check`, `apply_coupon`, `delivery_list`, `delivery_charge`, `payment_list`, `place_order`) — reused, not reimplemented, so there is no competing cart engine. **Consequence:** the v1 cart response SHAPE is **WorkDo's**, NOT the app's 6amMart `CartModel`. The adapter must map WorkDo's `ApiController::cart_list` output → the app's `CartModel` (fields that carry money: `price`, `discountedPrice`, `discount`, `discountType`, `tax`/`taxModel`/`taxType`, `shippingCost`, `quantity`, `maxQuantity`). Read WorkDo `app/Http/Controllers/Api/ApiController.php@cart_list` IN FULL before mapping — do not guess a money field.
   - **Token mismatch to resolve:** the app cart uses a `guest_id` guest token (`AuthController.getGuestToken()`, read via `Get.context`); v1 cart is behind `v1.customer` (authenticated, customer from the bearer token). So the v1 cart adapter is for the **signed-in** cart only; the guest-cart path has no v1 equivalent (likely a new GAP-V1-08). Also `getCartData<T>` goes through the `fetchData<T>` cache path (like the home sections) — the adapter must override `getCartData` and `getCartList` (and `addToCartListData`, `updateQuantity`, cart-check, `applyCoupon`).
   - **Interfaces:** `lib/features/cart/domain/repositories/cart_repository_interface.dart`; models `cart_model.dart` (`CartModel`, `CartModelBody`), `features/coupon/` for apply-coupon. Same extend-the-legacy-repo + config-select-in-di pattern as the five adapters already shipped.
   Full `flutter test` + `analyze` run in the cross-repo verification (Stream E) once all three repos' Phase-07 branches are ready.
5. **Do not** run the full `flutter test` while the Store Syria Stream C/D PHP suites are running in parallel (memory-cgroup OOM risk, CLAUDE.md). Nothing merged to main.

## Session 13 (2026-10-28) — the Health Tools module is retired, and the last of the session isolation

### Read this first

1. **An owner product decision, not a cleanup.** D-044 retires the Health
   Tools vertical. It supersedes the preservation rule for that one module and
   nothing else. `CLAUDE.md` and `.claude/rules/feature-preservation.md` say
   so; do not re-add it, re-gate it or plan for it.
2. **The two name traps cost a session if you miss them.** The commercial
   `NotificationService` (`lib/features/notification/`) and the
   `AppHealthReporter` / `appHealthUri` / `AppFeature.appHealthReporting`
   telemetry family are **not** the health module. Neither is `audioplayers`,
   which serves the digital-product audio preview. A `grep -i health` hits all
   of them.
3. **A retired key is a third state, not a removed one.** `health_tools` and
   `integrations.health_news_feed_url` are refused when a document tries to
   *enable* them and accepted with a warning when a document merely *carries*
   them, so a manifest written before the decision still validates. The
   register is `retiredFeatureKeys` / `retiredDefineKeys`; the same pattern now
   exists for a retired Android permission group (`exact_alarms`).
4. **Mutation-verify a redundant guard.** The retired permission group is
   stopped twice — the manifest reader drops it and the transform has nothing
   for it — so removing either guard alone left the behaviour test green. The
   first mutation run showed that, and the fix was an explicit assertion per
   layer, not a stronger behaviour test.
5. **The container can lose the Flutter SDK.** After a restart this session,
   `flutter` was not on `PATH` and `$CLAUDE_ENV_FILE` was gone; the SDK itself
   was still at `/root/.sdk/flutter`. Prefix commands with
   `export PATH="/root/.sdk/flutter/bin:$PATH"` rather than re-running the
   setup script, which would re-download it.
6. **Stale `/tmp/flutter_tools.*` directories eat the disk.** Four of them
   held 1.1 GB after the restart, with 2.7 GB free and an Android build
   needing 2 GB. Deleting them by exact path works; a glob sweep of `/tmp` is
   refused.

### The health module is retired (D-044) — nothing is left to do on it

The owner retired the Health Tools module in Session 13. Everything the
previous handoff listed as a gate on enabling it is **cancelled**, not
pending: there is no module, no capability key, no device check 15a, no
legacy-data decision to make for a shipped app, and no encryption decision.

What a later session needs to know:

* **Do not re-add it.** `CLAUDE.md`, `.claude/rules/feature-preservation.md`
  and D-044 all say so; `health_tools` is a retired configuration key that
  cannot be enabled, and a test asserts the enum no longer has it.
* **Residual device data** is the one live remnant:
  `docs/architecture/HEALTH-DATA-OWNERSHIP.md` §8. No device in existence is
  affected (nothing has shipped), and the policy is to leave such files alone
  rather than delete private records silently.
* **What came back for free:** 61 asset files and 13.1 MB out of the bundle,
  eight direct dependencies (ten packages out of the lock), three Android
  permissions — including the Play-restricted `USE_EXACT_ALARM` — and the
  three unsourced clinical-prose files that were the awkward part of the asset
  provenance register.
* **Two name traps.** The commercial `NotificationService` in
  `lib/features/notification/` and the `AppHealthReporter` / `appHealthUri` /
  `AppFeature.appHealthReporting` telemetry family are **not** the health
  module. Neither is `audioplayers`, which serves the digital-product audio
  preview.

### What landed

* **The retirement** (`dbe39be`, `b804901`, `293380b`, `c4d7d16`): the
  decision record first, then the code and assets, then the configuration
  surface, then the dependencies and permissions. Each commit left the suite
  green, which is why they are four and not one.
* **OI-034 finished** (`9bf0bb8`): `RestockController` and `CompareController`
  reset through the existing `SessionResetListener`, with a test that proves
  user B cannot inherit user A's restock list or comparison list. The
  listener's exact-set assertion now covers 16 controllers, so the next
  controller holding account data cannot be added without answering this.
* **The sign-out path can no longer build a partial teardown** (`8fffd84`):
  `AuthRepository.sessionTeardown` is required, so the old trap — constructing
  a teardown that silently skipped the scoped stores — is a compile error.

### Where to start

The backlog's health items are cancelled, so the next real work is P3-5 and
after. Before anything else, read `ENGINEERING-BASELINE.md`: it names the
commit every gate was measured at, and it is now correct (it had been naming a
session-11 commit).

## Session 12 (2026-10-28) — whose data is this, and what a failure does to a screen

### Read this first

1. **`ENGINEERING-BASELINE.md` is the readiness document now.** When you need
   to say what is verified, read and update that, not the nine dated
   "verified numbers" sections in `PROJECT-STATE.md`. Those stay as history.
2. **A privacy finding is usually wider than its first write-up.** OI-067 was
   recorded as "seven Hive boxes". It was four surfaces, and the worst was not
   Hive at all: a single device-wide preference key holding free-text chronic
   conditions, allergies, surgery and current medication, plus medication
   alarms held by the operating system that no code in `lib/` had ever
   cancelled. Before fixing a storage finding, grep for *every* way that
   feature persists anything — Hive, sqflite, SharedPreferences, and the OS.
3. **A synchronous epoch bump is what makes a logout safe.** The teardown
   raises it before its first `await`, so every handle a screen already holds
   dies at that instant. If you ever need to add a hook to `SessionTeardown`,
   keep its synchronous part first: a hook that awaits before invalidating is
   a race that tests will not catch by accident.
4. **A widget test's clock cannot drive real file IO.** Three tests hung for
   ten minutes before this landed: `pumpAndSettle` only runs frames, and a
   future waiting on the IO queue never completes inside `FakeAsync`. Open the
   box (or start the future) inside `tester.runAsync`, or hand the widget
   something already open. A refusal is synchronous and needs none of this —
   which is why the refusal tests passed immediately and the success test did
   not. **The same trap bit a second time, worse:**
   `await SharedPreferences.getInstance()` inside a `testWidgets` body hangs —
   the mock store answers through the platform-channel path and that reply
   never arrives under the fake clock. It does not fail, it hangs, so the
   whole suite stops with no error and a wrapper's exit code can still read
   0. Resolve preferences in `setUp`, which runs outside that clock.
5. **Hoisting a `BuildContext` into a local is what `use_build_context_
   synchronously` looks for.** Null-checking `Get.context` into a variable
   after an `await` turned nine latent crashes into eighteen analyzer
   findings. The fix that keeps both clean: a small synchronous helper that
   reads the context and uses it in the same breath. Suppressing with
   `// ignore:` would have been a report, not a fix.
6. **Read the package source before claiming equivalence.** OI-066's whole
   argument — that `.memory` loses nothing against `.network` — is two files
   in `syncfusion_flutter_pdfviewer-32.2.9`: both constructors take the same
   sixteen options and both go through one `_source.getBytes` path. The same
   read found the trap (`BytePDFSource` has no `operator ==`), which became a
   test.
7. **Check the pipeline's exit code, not the task's.** A background
   `flutter test ... | grep | tail` reports `tail`'s status, so a failing
   suite looked like exit 0 and a broken test of mine reached the full-suite
   run before I saw it. Redirect to a log and grep the log.
8. **`git checkout --` is not an undo for a mutation test.** It reverted an
   uncommitted fix in the same file. Copy the file aside and copy it back.

### Still open, unchanged by this session

OI-060 (CI, re-checked once: jobs still fail before a runner is allocated —
owner action), OI-062 (iOS, no macOS here), OI-061 (the toolchain baseline
stands; do **not** retry AGP 9), the licence confirmations, and the device
pass. `OPEN-ISSUES.md` has the rest; `IMPLEMENTATION-BACKLOG.md` has what to
pick up.

## Session 11 (2026-10-28) — the Gradle half of the supply chain, and twelve defects found by reading

### Read this first

1. **The pub licence inventory cannot see the Gradle side, and now something can.** `tool/native_dependency_inventory.py` renders `docs/legal/NATIVE-DEPENDENCIES.md` from a JSON evidence file; it reads the artifacts out of the Gradle module cache, restricted to the app's **real release runtime classpath** by Gradle's own dependency report. That restriction is the whole trick: without it the audit listed 55 artifacts including AGP's own build tooling (a 37 MB `intellij-core`), which is not something a merchant ships. Eight artifacts, each with a digest. The CocoaPods side is still untouched and the page says so.
2. **An open version range is a white-label problem, not a style problem.** `facebook_app_events` declares `[18.0,19.0)`, and in a pipeline where every merchant builds and publishes their own binary from the same source, two merchants resolving different native code is a difference nobody can reconstruct afterwards. The pin is a `resolutionStrategy.eachDependency` with a `because()` reason, which is worth the extra line: `./gradlew --offline :app:dependencyInsight --dependency facebook-android-sdk` prints that reason back as *"Selected by rule"*, so the next reader learns why from the tool rather than from a commit message.
3. **Gradle works offline here.** `--offline` against the module cache answered every dependency question this session without touching the network, which matters because `repo.maven.apache.org` still answers 429 to this network after about six sequential requests.
4. **Write the doc-accuracy test; it finds things.** `test/docs/handoff_contract_test.dart` checks that every issue code the contract tells a platform to branch on is actually constructed somewhere in `tool/` or `lib/`, that every path it cites exists, and that every document it names is either under `docs/` or written by the generator. It immediately caught three errors in the page: a code no source constructs, a version number attributed to the wrong file, and a document that is generated per export rather than living here. A page nobody can verify against the code is where errors go to live.
5. **The best defects come from reading two things against each other.** Every one of this session's twelve came from comparing a call site with the package behind it, or one engine with another, or a validator with the runtime it validates for: `SfPdfViewer`'s failure branches are all guarded behind a callback this app never wired; `onPageError` is page-level and was routed into the document-level handler; `validateRuntimeDocument` checked feature values and never feature keys while the app's own `fromMap` silently defaults an unknown key to **enabled**; `merchant-export.json` is the one file the tree hash cannot cover, and nothing cross-checked it against anything that is covered.
6. **Watch the test fail, then revert the fix and watch it fail again.** Several of this session's tests passed on the first run for the wrong reason — one because `Stream.fromFutures` starts its futures eagerly, so a deletion scheduled "during" a download actually ran before the file existed. Mutation is what caught that, and it is cheap: `cp` the file, break the fix, run the one test, restore.
7. **Disk is the binding constraint on an Android build in this container.** The build needs about 2 GB free and the session started with 1.6 GB on a 97% full disk. Old scratch exports and APKs from earlier sessions are the thing to delete (their evidence is in the docs); the Gradle cache is not, because re-downloading it hits the 429.

### What landed

- `d8aeb84` the Facebook SDK pin, the Gradle-side notices (Tika verbatim, sqlite3, datastore), `tool/native_dependency_inventory.py` + `docs/legal/NATIVE-DEPENDENCIES.md`, a CI step, 13 tests — **OI-064 closed**.
- `98dbc0e` `docs/legal/SYNCFUSION-STATUS.md` and three accuracy tests — **OI-065 measured**, nothing removed, nothing decided.
- `54816bb` the handoff contract in its twelve required parts, and the 19-test accuracy guard.
- `98e1720` the JDK the Android build actually requires — in the generated build instructions and in both Android-building workflows.
- `4a72472` the error path (31 tests) and the logging guard.
- `22a97c6` the three PDF engines' failure behaviour, and **OI-066** for the one gap left open.
- `33e90e7` four generator integrity defects: the adaptive icon, the delivery claim, the feature keys, the key scan.
- `d644e35` four application defects: the invoice, the notification cold start, the push guard, the countdown timer.

### What is still blocked, and by whom

- **GitHub Actions (OI-060)** — owner. Re-measured once this session at `3cae71e`: all three `flutter-ci` jobs `failure` **3 seconds** after creation, `runner_id: 0`, `runner_name: ""`, no steps, no annotation. That is a job that never got a runner, not a job that failed. Nothing in the workflow files can fix it and they were not touched for that reason.
- **iOS (OI-062)** — environment. No macOS, no Xcode. Unchanged, not re-probed.
- **Device tests** — environment. The 25-observation smoke-test package is ready and has never been run.
- **Syncfusion (OI-065) and the template licence** — owner, out of band. The EULA is not reachable from this network.
- **OI-066** — owner decision, because bounding the default PDF engine's download changes how it gets its bytes.
- **OI-067** (new) — the health trackers' Hive boxes are device-global and nothing clears them on logout. Not reachable today (nothing constructs `HealthHomeScreen`), and the gate on wiring `AppFeature.healthTools`.

### Where to start

`docs/project/IMPLEMENTATION-BACKLOG.md`. The remaining Flutter-side work that does not need the owner or a device is small; what is left is mostly waiting on one of the six items above.

## Session 10 (2026-10-28) — the licensing question became a measurement, and an export learned to say what it is

### Read this first

1. **Measure before you worry, and before you reassure.** "How much of the purchased source is still in what we ship?" has a number, and `tool/provenance_census.py` produces it in seconds: 79.1% of a merchant package is purchased code unchanged, 12.7% purchased code we edited, 6.8% ours. That single number decides which documents matter and which questions are worth asking; opinions about it are worth nothing.
2. **De-branding is not provenance.** The identity scan has been clean for sessions, and it is irrelevant to this question: removing a former merchant's name changes identity, not authorship. Both directions of that mistake are easy to make.
3. **The dependency question can be sharper than the template question.** Here it was: every export ships `pubspec.lock`, so each merchant resolves and compiles the nine Syncfusion packages on their own machine, and no licence key is registered anywhere in the tree. Those are two greps, and they reframed a whole issue (OI-065).
4. **A flag cannot create a right — so do not let it pretend to.** The new `--delivery commercial` names the authorization record and records its digest; the export says, in its own words, that the generator does not verify it. That is the honest limit, and it is the whole design.
5. **Three of this session's five investigations were measurements, not opinions** — and the two that could not be measured (the Syncfusion EULA, which this network cannot reach) are marked BLOCKED rather than guessed. Keep that split visible in anything legal-facing.

### What landed

- `c47d9de` the delivery record (`--delivery`, `--authorization`, 5 fail-closed codes, 10 tests) and `tool/provenance_census.py` + `docs/legal/SOURCE-PROVENANCE-MATRIX.md` + `LICENSOR-CONFIRMATION-REQUEST.md`.
- `40903a2` the dependency half of the measurement, OI-064 (three Gradle-level chains) and OI-065 (the Syncfusion facts), D-042, and the export architecture document.
- `docs/architecture/STORE-SYRIA-FLUTTER-CONTRACT.md` — the single page the platform team programs against: settings, generation, validation, runtime configuration, verification, signing ownership, packaging and the error vocabulary. Design only; no backend code exists or may exist here.
- The five named PDF axes (text selection, passwords, hyperlinks, Arabic, platform support) resolved from the packages' own sources, with all three engines kept.

### What still needs people

The licence confirmations (the template vendor, and Syncfusion separately — §8a of the matrix), **OI-060** (CI), the **device pass** (25 observations, inputs prepared), and **iOS** (no macOS here). Nothing in this repository can close any of them, and nothing in this repository claims they are closed.

## Session 9 (2026-10-28) — six defects found by reading, the PDF corpus, and the licence question written out

### Read this first

1. **An independent pass over your own session's work pays.** Five read-only investigations over this session's code (PDF engines, the iOS project, the manifest-to-artefact map, the asset register, the toolchain) found six defects that tests and builds had not: three in the PDF preview, one in the asset tooling, two in the iOS project. Every one needed a reader, not a runner. Budget for it.
2. **A test can prove less than its name.** `builds the pinch viewer and reports the page count` asserted no page count: its injected controller held a future that never completed, so the document never "loaded" and two adapters were never exercised. That is how a 1-based/0-based mismatch shipped. When a fake stands in for a platform object, check that the code under test actually reaches the branch you care about.
3. **Do not rebuild what has not changed.** Before touching a 58 MB APK, ask whether anything in the **exported surface** moved: `git diff --name-only <then>..HEAD`, then test each path against the export tree. Fourteen files had changed here and none of them was exported, and two `--check` runs per merchant reproduced Session 8's tree hashes exactly — so the existing signed-release evidence still describes the template, and the right amount of rebuilding was none.
4. **Verify an export before you build in it.** `flutter pub get` and `flutter build` write `android/local.properties`, `ios/Flutter/ephemeral/…` and `.dart_tool/` **inside** the tree, so `verify_merchant_export.dart` then reports `export_tree_hash_mismatch` and two forbidden files. That is the verifier working. Keep a pristine copy, or verify first.
5. **The gates keep having blind spots of the same shape.** Session 8: an exit code swallowed by a pipe. Session 9: a hand-maintained path list that twelve first-party files were outside. Both were invisible because CI cannot run. When you add a gate, add the test that proves the gate covers what it claims.

### What landed

- `719a7b7` two PDF defects: pdfx's 1-based pages double-counted, and the page indicator reordered under Arabic (all three engines).
- `82f3ef2`, `fbe3438` the PDF fixture corpus (8 generated documents, 312 KB, byte-identical on regeneration) + the CI format gate's own coverage test.
- `32320eb` iOS: `ios.bundle_id` shape-checked at manifest level, the app-side regex tightened to reverse-DNS, `CFBundleName` is the merchant's display name, and two tests that read the four bundle-id statements out of a generated tree.
- `78d82e5` the asset inventory was 20 files short (NUL-separated listing; an unreadable tracked path now fails the run); corrected totals 373 files / 20,107,442 bytes.
- `d2498c4` the platform engine now closes the native document, with a fake `PdfDocument`/`PdfPage` pair that makes both that and the page count provable here.
- `f8052a0`, `7299781` the redistribution questions with primary citations, the PDF acceptance matrix, and the field-by-field build-time/runtime contract.

### What still needs people

Unchanged, and all three now have their inputs prepared: **OI-060** (CI — the four owner steps are in the register), **the device pass** (25 observations, and check 11 now has its eight documents), and the **licence decisions** (OI-047's trade-off is quantified; OI-041's twelve documents are listed). Nothing in this repository can close any of them.

## Session 8 (2026-10-28) — two signed merchant releases, the platform PDF engine, and three defects the cross-checks found

### Read this first

1. **Never read a gate's result through a pipe.** `dart format --output=none --set-exit-if-changed … | tail` prints the summary line and hands you `tail`'s exit code, so a failing format step reads as a pass. Run it bare, capture `$?`, and only then pipe the saved output. Running it bare this session showed the step had been **red since Session 7** (7 of 222 files, 5 of them already red at `50dc448`), unseen because CI cannot run either (OI-060). Same rule for `apksigner`, `aapt2`, the validators — `${PIPESTATUS[0]}` if you must pipe.
2. **Do not retry AGP 9.** Re-checked from pub.dev this session: `flutter_inappwebview_android`'s newest **stable** is still `1.1.3`, the version that calls the API AGP 9 removed; only `1.2.0-beta.*` exists above it. The trigger in D-037 has not fired. The baseline stands.
3. **Commit (or at least `git add`) before generating an export.** The generator builds the export from `git ls-files`, so an untracked file under an exported path is **missing** from it. That cost a release build this session; it is now a hard `template_untracked` error rather than a warning, so the generator refuses instead of handing over source that does not compile. If you see that error, `git add` is enough.
4. **Verify a cross-language contract from the other language.** The parity corpus's `bytes` field was Dart's UTF-16 string length, not UTF-8 bytes, and the Dart test agreed with the bug. Python found it in one pass. When a fixture exists for another implementation, read it with another implementation.
5. **The PDF decision is now a one-paragraph choice, with numbers.** Three engines exist behind `PDF_PREVIEW_ENGINE`; `platform` (pdfx) adds **no native binary** and +178 KB of Dart, and loses password-protected previews and text selection on mobile. Everything else about it needs a device. Nothing was switched or removed.
5. **Disk is still the binding constraint, and two builds do not fit at once.** A four-ABI debug build needs ~2 GB on top of the Gradle caches; an arm64-only release build is much smaller. Delete `build/` the moment an artefact is copied out, and never let two Gradle builds run together.
6. **`pkill -f <pattern>` keeps killing the shell that runs it**, even with a bracket in the pattern — it cost two command losses across Sessions 7 and 8. Get the PIDs first and kill those, or check `pgrep -c` and skip the kill when it is zero.

### What landed

- `82f3a4b` P3-7: the corpus records UTF-8 byte counts, with the consumption contract written out in six points.
- `073d63d` OI-041: `tool/asset_evidence.py` + the generated evidence list (353 asset files, 41 referenced by nothing), checked in CI.
- `84f11c2` LIC-3 / OI-047: the `platform` PDF engine on pdfx, 8 tests, the APK measurement, and the device checklist grown to 25 observations.
- `0cc766f` the generator refuses an export missing an untracked template file (`template_untracked`, error), 2 tests.
- **Both merchants' signed release APKs, built and verified, with the pair compared field by field** — `docs/project/BUILD-EVIDENCE-S8.md`. Different certificates traced to each merchant's own alias, different permission sets, 0 cross-merchant string hits either way, no signing material inside either APK. The disposable keystore and its password file were **deleted** at the end of the session, so a re-verification needs a new throwaway key (two `keytool` calls; the aliases are `acme-upload` and `bravo-upload`, from each merchant's publishing document).
- The 7 unformatted files the real format-step exit code exposed, formatted; the step is green again (222 files, 0 changed).

### What still needs people

Unchanged from Session 7, and all four are now stated with this session's evidence: **OI-060** (the owner's four steps are in the register), **the device pass** (the only way to close D-021, D-035, D-036 and half of OI-004), **the marketplace template licence** (the evidence list is now one page), and **the PDF trade-off decision** (the measurements are complete; the choice is a product one).

## Session 7 (2026-10-28) — the AGP 9 attempt and its one blocker, notices for the binary nobody noticed, and the routes that did not exist

### Read this first

1. **Do not retry the AGP 9 upgrade until `flutter_inappwebview_android` 1.2.0 is stable.** Everything else is ready and was proved so: Gradle 9.3.1 verifies, the markers resolve with `gradlePluginPortal()` first, Flutter's Gradle plugin compiles under KGP 2.4.0, and 40+ plugin projects configure under AGP 9.1.0. The single blocker is `flutter_inappwebview_android-1.1.3/android/build.gradle:44` calling `getDefaultProguardFile('proguard-android.txt')`, which AGP 9 removed — 1 of 53 plugin build files, fixed upstream only in `1.2.0-beta.3`. The evidence is in `android/settings.gradle.kts` and the wrapper properties; D-037 carries the full record. Re-reading it takes a minute; re-deriving it took an hour.
2. **This container cannot resolve a *cold* toolchain at all.** `repo.maven.apache.org` answers 429 after about six sequential requests, and the Plugin Portal proxies Maven Central, so any new AGP/KGP combination dies in resolution here even when it is correct. The AGP 9 attempt — and, later, merchant B's build — only progressed through an init script putting the Google Cloud Storage mirror of Maven Central first (`https://maven-central.storage-download.googleapis.com/maven2`, 200 on 8 of 8 probes while Maven Central was 429ing). Nothing was added to the committed supply chain: the script lives **in the container only**, at `/root/.gradle/init.d/00-maven-central-mirror.gradle`, where Gradle applies it to every build without the project knowing. If a later session sees resolution behave differently from CI, that file is why; deleting it restores the plain behaviour. A hosted runner does not need it. Two traps inside that trick, both paid for: adding the mirror to `pluginManagement` or to project `repositories` makes Gradle refuse the whole resolution ("prefer settings repositories... repository 'maven' was added by settings file"), because Flutter's included build pins its repositories; only `buildscript.repositories` may be touched.
3. **Disk is the binding constraint, as always.** The AGP 9 attempt left 3.3 GB in `~/.gradle/caches/9.3.1` and 768 MB in the 9.3.1 wrapper distribution; both were deleted. Delete the whole `caches/<version>` directory, never just `transforms` (bookkeeping is left behind and the next build fails on a missing transformed jar).
4. **The repository is still private.** D-023 decided public; the API says `"private": true`, and that is the standing explanation for CI (OI-060) and the reason the new iOS job guards itself against starting a **billed** macOS runner. Do not "fix" CI from here; it is an owner-side account condition.

### What landed

- `75929f6` Step B of the toolchain work: the `BaseExtension` cast replaced by AGP's public DSL, verified by a real APK and by `:firebase_core:properties`.
- `2cad9dd` OI-059 closed: opaque denylist ids, soft findings 326 → 320.
- `56d092d` OI-047: the native PDF stack's notices registered in the app (four licence texts added to the bundle), and the platform-renderer option measured rather than inferred.
- `5df3a20` OI-004: every URL in the embedded `runtime`/`publishing` documents must be https (`url_insecure`), generic walk, 8 tests.
- `6bd1a20` + `c0731ac` the iOS verification route, then the billed-runner guard and the correction that the repository is private, not public.
- `a6c000c` the device smoke-test package: the nineteen-observation checklist and the Android evidence collector.
- `9f716a6` P3-7: the canonical-JSON parity corpus for the PHP side, plus Priority Six's four-bucket reading of the asset register.

### Traps this session added to the list

- **A commit message that argues from a decision instead of a measurement is a bug.** The first iOS-route commit said the push trigger "costs no minutes" because D-023 made the repositories public. The decision is public; the state is private. The follow-up commit corrects it and the job now guards itself. Check `"private"` with the API before reasoning about Actions cost, every time.
- **Disk, not logic, ended one check — and then the retry passed.** The template's debug build after the toolchain revert was stopped by a full disk, was reported as *skipped* rather than passed, and succeeded on a retry once space was freed (`app-debug.apk`, 160,333,819 bytes, `a20030e1…`). Before a build, free space: ~4 GB came back from `~/.gradle/caches/9.3.1` and the unused 9.3.1 wrapper distribution alone, and a full four-ABI debug build of this app needs about 2 GB on top of what the Gradle caches already hold.
- **A test that checks a removal does not check what still points at the removed thing.** P3-6 removed the adaptive icon from a merchant's export and nine tests proved it was gone — while the manifest kept `android:roundIcon="@mipmap/ic_launcher_round"`, a name that existed only as the deleted XML, so `aapt2` refused the build. Every merchant without adaptive layers had an unbuildable export for a day. When you delete a resource, assert over the *references*: the new test walks every `@mipmap`/`@drawable` the exported manifest names.
- **Build the second merchant, not just the first.** Merchant A supplies adaptive layers, so nothing in A's build could ever have shown this. The whole point of having two synthetic merchants is that they take different paths; a verification that only ever builds A is half a verification.
- **`pkill -f <pattern>` matches your own shell.** A `pkill -f s7_agp9.sh` inside a command whose text contains `s7_agp9.sh` kills the command itself, and the heredocs after it never run. Use `pgrep -f 'run_mirror[_]build'` (a bracket in the pattern) and kill the PIDs.
- **A new file in `assets/licenses/` needs no pubspec change** (the directory is declared) but it does change the generator's exported tree — run the generator tests, not just the feature's own.
- **`package:crypto` is not a declared dependency of this project**, on purpose: use `lib/core/security/sha256.dart` (`sha256Hex`), which is what the generator and the tools use, or the analyzer reports it and the tool stops being runnable on the plain Dart VM.

### What still needs people

- **OI-060 (owner, unchanged):** restore the public visibility D-023 recorded, or enable/raise the Actions spending limit. Until then there is no CI, no Xcode verification and no runner of any OS.
- **The device pass (owner or a tester):** `docs/project/DEVICE-SMOKE-TEST.md` is now executable work rather than a wish. It is what D-021, D-035, D-036 and half of OI-004 are waiting for.
- **The marketplace template licence (owner):** one document clears about 266 files — three quarters of the uncleared asset surface (`docs/legal/ASSET-PROVENANCE.md`, bucket 2). Do not commission replacement artwork before that answer exists.
- **The PDF decision (owner):** accept losing password-protected previews and text selection on mobile in exchange for a chain with no third-party native binary (measured: `pdfx` ships none), or fund notice work on a binary whose revision cannot be established. Either way the notices now ship for what was identified.

## Session 6 (2026-10-28) — a signed release, isolation proven through the tools, and two measurements

### Read this first
1. **There is a verified signed release APK now.** A generated merchant's `app-release.apk` was built and `apksigner verify --print-certs` confirmed the signer is the expected key (the certificate SHA-256 matches what `keytool` reported), with the merchant's application id, label, version and its own Firebase project inside and no legacy identity, keystore or private key. The numbers are in `PROJECT-STATE.md`. How to repeat it: generate an export, create a keystore **outside** every repository, write `android/key.properties` inside the export (gitignored there too), `ENABLE_SHRINKING` unset, `flutter build apk --release`, then `apksigner verify --print-certs` — and delete the key afterwards.
2. **Release shrinking is configured and off, and the reason is a number.** A shrunk release APK of the same merchant is **4,120 bytes larger** than the unshrunk one, while R8 renamed 642,118 members and warned about nothing. The artefact is engine + AOT snapshot + assets, which R8 never touches. Turn it on with `ENABLE_SHRINKING=true`; flip the default only in the same change that records a device run (D-036).
3. **The toolchain is at Flutter's error floors, not merely behind.** `errorAGPVersion = 8.11.1` and `errorKGPVersion = 2.2.20` in Flutter 3.47.7 are exactly what this project uses. Read D-037 before touching versions: the obvious triple is not vendor-supported, the supported one is Gradle 9.3.1 + AGP 9.1.0 + KGP 2.4.0, and a `BaseExtension` cast in `android/settings.gradle.kts` has to go first. **The first increment is that cast, not the version bump.**
4. **`ios-verify.yml` cannot be dispatched from this branch.** GitHub offers `workflow_dispatch` only for workflows on the default branch, and the API does not register the file as a workflow at all. iOS verification therefore needs the PR merged or a one-off run the owner arranges — it is not simply waiting for CI.
5. **No emulator can run here either.** `/dev/kvm` does not exist and the CPU exposes no `vmx`/`svm`, so every device item (OI-001, OI-022, OI-023, SEC-8 on release, the PDF comparison, a shrunk-binary smoke test) needs real hardware or a different runner. This is now checked, not assumed.

### Traps this session added to the list
- **Generate from a committed tree** (again): the generator exports what git tracks, so a new untracked file is left out while a tracked file importing it is exported. It warns; believe the warning.
- **The bundle tool now matches its manifest.** It used to write every optional slot unconditionally, so a manifest naming no onboarding or adaptive slot got files no slot asked for. If you add an optional slot, teach `tool/generate_sample_bundle.dart` to follow the manifest for it.
- **Two merchants need two Firebase fixtures.** `test/fixtures/firebase/bravo.*` exists now because the generator cross-checks the Firebase file against the manifest's application id — acme's file in bravo's export is a configuration error, not a placeholder.
- **Don't use a synthetic merchant's id as an example string.** The Gradle error message's `com.acme.shop` made an automated cross-contamination check report a leak that was not one.
- **Gradle's caches must be deleted together** (from Session 5, and it bit again): removing `caches/<version>/transforms` alone leaves bookkeeping that points at it and the next build dies with `NoSuchFileException … transformed/original/gradle-1.0.0.jar`. Delete the whole `caches/<version>`; keep `modules-2`.
- **Disk is the binding constraint**, not CPU: each Android build wants about 2 GB of `build/` and R8 more. Capture an artefact's size, hash and `badging` **before** freeing its build directory, because that evidence is all that survives.

### What still needs people
- **Owner:** OI-060 (restore CI; the four ordered actions are in that issue), REL-1 (a real keystore), the **PDF decision** (leave third-party native binaries behind and lose password-protected previews and text selection, or fund notice work on a binary whose provenance cannot be established — OI-047), the **marketplace template licence** (one document clears about three quarters of the uncleared asset surface), and who wrote the health prose that now has rows in the asset register.
- **A Mac:** the first Xcode build, and P3-5 (which should stay CocoaPods until then).
- **A device:** everything in item 5 above.

## Session 5 (2026-10-28) — the Android toolchain, the merchant export as a build target, the last branding seams

### Read this first
1. **The container builds Android, and both APKs exist.** The egress policy answers `dl.google.com` (it refused it the day before), so `/home/user/android-sdk` is installed and `flutter build apk --debug` **succeeded** — for the template (160,287,901 bytes, `package: name='com.example.whitelabel'`, label `White Label App`) and for a generated merchant export (129,708,503 bytes, `package: name='com.acme.shop'`, label `Acme Shop`). Hashes and full badging are in `PROJECT-STATE.md` under this session. What it costs and what it trips over:
   - About 4.5 GB of SDK (command-line tools, platforms 31/34/35/36, build-tools 35/36 and **NDK r28c**, which `android/app/build.gradle.kts` pins) and about 7 GB of `~/.gradle`. On this disk that is most of the free space: check `df` first, and `build/` plus the caches are the first things to delete when a write fails.
   - `repo.maven.apache.org` answers **429 Too Many Requests** under Gradle's parallel downloads while a single `curl` of the same URL returns 200. Build with `GRADLE_OPTS="-Dorg.gradle.parallel=false -Dorg.gradle.workers.max=2 -Dorg.gradle.internal.repository.max.tentatives=10 -Dorg.gradle.internal.repository.initial.backoff=2000"`, and wrap the command in a retry loop. Without that the build dies in dependency resolution and looks like a project defect, which it is not.
   - It is **slow**: with parallelism off, each plugin's Kotlin compile is minutes, and there are dozens. Start it in the background, log to a file, and do other work; do not sit on it.
   - A build writes `android/.kotlin/sessions/`; it is ignored now (`android/.gitignore`), so the working tree stays clean.
   - **Set `LANG`.** This container has no locale, so the JVM decodes file names as ASCII and the app's Arabic asset names cannot be read. The root Gradle build now refuses that machine with the cure in the message; `export LANG=C.UTF-8` before building, and `./gradlew --stop` first if a daemon is already running with the old locale.
2. **A merchant export is a build target, not only the template** (OI-058, closed). `dart run tool/generate_sample_bundle.dart --out <dir>` writes the 52 inert files one synthetic merchant needs (flat colours at the exact platform sizes, a triangle launch mark, the two committed Firebase fixtures), from the same builder the generator tests use (`tool/merchant_generator/sample_bundle.dart`), so the tests and a pipeline cannot drift. `.github/workflows/merchant-export-build.yml` then generates, verifies, scans and **builds** that export and asserts the APK carries `com.acme.shop` and not the template id. **The whole chain ran here by hand and the APK exists**: 1244 files generated and verified, 0 hard identity findings, and an APK of 129,708,503 bytes whose badging reads `package: name='com.acme.shop' versionCode='14' versionName='2.1.0'`, `application-label:'Acme Shop'` — the merchant's identity, no `com.example.whitelabel` anywhere in it. The workflow itself has **never run in CI** (OI-060).
2a. **Two traps the real builds taught, both cheap to avoid.**
   - **Generate from a committed tree.** The generator exports the files git tracks, so a **new, uncommitted** file is left out while a tracked file that imports it is exported — the export then fails to compile. It warns (`template_dirty: … differ from the last commit`); believe the warning. Commit, then generate.
   - **The generator runs on the plain Dart VM.** Anything `tool/merchant_generator` imports from `lib/` must not reach `package:flutter/...`, or `dart run tool/generate_merchant_source.dart` stops compiling while the whole `flutter test` suite stays green. That is what `lib/core/config/bundled_fonts.dart` is for, and `test/generator/cli_runs_on_dart_vm_test.dart` starts each tool with the Dart VM so the mistake cannot come back.
   - **Gradle's caches must be deleted together.** Removing `~/.gradle/caches/<version>/transforms` to free disk leaves the bookkeeping that points at it, and the next build dies with `NoSuchFileException … transformed/original/gradle-1.0.0.jar`. Delete the whole `caches/<version>` directory instead; `caches/modules-2` holds the downloaded artifacts and is the one worth keeping, because it is what the 429s make expensive.

3. **OI-060 is diagnosed as far as this environment allows and is the owner's to fix.** Every run since 2026-10-22 ends in about four seconds with `runner_id: 0`, an empty runner name, no steps and no fetchable logs — a job that never got a runner. The workflows are `active`, the YAML parses, the action pins resolve. The repository reports **private** (re-checked 2026-10-28), and the billing and permissions endpoints are not readable with this token. The four ordered owner actions are in `OPEN-ISSUES.md` under OI-060. **Nothing in the tree can fix it**, so until it is fixed every number in `PROJECT-STATE.md` is local-only and three workflows (`android-build.yml`, `merchant-export-build.yml`, `ios-verify.yml`) have never executed.
4. **iOS has a path that needs no signing material.** `.github/workflows/ios-verify.yml` is `workflow_dispatch`-only (macOS minutes are billed while the repository is private) and builds the template **or** a generated export with `flutter build ios --debug --no-codesign`, then prints the bundle id, the name, a merchant purpose string and `CFBundleLocalizations`. It **cannot be dispatched from this branch** — `workflow_dispatch` is only offered for workflows on the default branch, and the API does not even register the file as a workflow (OI-060). It needs the PR merged or a one-off owner run: nothing about P3-3 (the purpose strings, the `InfoPlist.strings` variant group, the pbxproj registration) or the Firebase copy phase has ever been seen by Xcode.

4a. **The release-signing guard has now met the real Android Gradle Plugin** (OI-031, half closed). Until today it was only exercised by `tool/test_release_signing_guard.sh` in a toy project. All three documented cases behave: no `android/key.properties` refuses the build with its own sentence, `-PallowDebugSignedRelease=true` lets it configure, a complete `key.properties` lets it configure. What is still missing is a **signed release APK** — `apksigner verify --print-certs` has never confirmed which key signed anything, and release shrinking (OI-029) is unmeasured. Both need a keystore the owner supplies (REL-1); the keystore used for the three checks here was generated in the scratchpad, valid for one day, and deleted.

### What else landed
- **BR-4 / BR-12 (theme mode):** the preference is a tri-state `ThemeMode`, `MaterialApp` gets `darkTheme` and `themeMode`, `system` follows the device through `syncPlatformBrightness`, and the legacy bool is migrated once so a shopper who had chosen dark keeps dark. `branding.theme_mode` finally means something; an absent field still starts light. Watch the one subtlety: `materialThemeMode` hands Flutter `ThemeMode.light` for an explicit dark choice, because the resolved dark `ThemeData` already sits in the `theme` slot that `animated_theme_switcher` owns — handing `ThemeMode.dark` as well applies the dark palette twice.
- **BR-9 (logo):** `MerchantLogo` draws the merchant's own logo with the bundled lockup as the floor for every other state; `MerchantPresentation.publishedUrl`/`logoFor` share the URL rule with `socialLinks`.
- **BR-11 (typography):** `branding.font_family` selects among the bundled families; an unknown family keeps the template's and is reported, and the **generator refuses** it (`runtime_font_unsupported`) rather than exporting a build that would fall back to the platform font. A merchant's own font file is build-time work, not a runtime token.
- **FB-1 is withdrawn, in every document** (priority 8). It asked which legacy Firebase project was authoritative; D-023 removed the question — the core carries none and each merchant brings its own (D-019). `PROJECT-STATE.md` no longer lists it as pending, the backlog row is struck through, and FB-2/BLD-1 no longer wait on it. `ENV-1` is corrected too: Android builds are no longer blocked in this container.

### What still needs people
- **Owner:** OI-060 (CI), REL-1 (real signing material), OI-004 (cleartext hosts), OI-047 (the native PDF libraries' notices and supply chain), OI-041 (assets without provenance), and the `OBSOLETE_WITH_EVIDENCE` retirements.
- **A Mac:** P3-5 (Swift Package Manager) and the first Xcode build, unless `ios-verify.yml` is started once CI runs.
- **A device:** OI-001 (iOS Firebase start), OI-022/OI-023 (a reminder that fires, a notification tap on a cold start), SEC-8 on a release build, OI-031 (the signing matrix with `apksigner`), OI-029 (release shrinking), LIC-3/LIC-7 (the PDF preview comparison).

## Session 2 (2026-10-21) — Phase 1 implemented and reviewed, awaiting the owner

**Owner decisions approved this session** (D-019 independent merchant-owned Firebase, D-020 merchant-owned signing and self-publication, D-021 prefer free redistributable components): recorded in DECISIONS, the architecture documents and `docs/architecture/MERCHANT-SIGNING-AND-PUBLISHING.md`. They are **decisions and designs only until the table in PROJECT-STATE says otherwise**; the implementation items are FB-3..FB-6, PUB-1/2, LIC-2..LIC-7 in the backlog. Store Syria stays read-only and no Store Syria API is invented.

Done so far (details: CHANGELOG "Session 2", DECISIONS D-017/D-018, OPEN-ISSUES C-017/C-018):
- repository-visibility recommendation (owner decision pending); security rule: findings by ID only while a repository is public
- SEC-6: `AuthRepository.clearSharedData()` runs `SessionTeardown` (token + headers + caches + non-public database rows + controller resets via `SessionResetListener`). It is reached from the logout buttons, the 401 handlers and account deletion. **One push-triggered session end is not covered in release builds** (OI-048, SA-012; backlog SEC-8). The shop-config cache row is public and survives sign-out on purpose (145777e).
- BLD-2 / OI-030: release binaries are always production; `tool/validate_build_config.dart`, `tool/test_release_environment.sh`, CI steps. The strict gate also compares all eight `FIREBASE_*` defines with the Firebase files (b682b43 added the API keys, bucket and client ids; an omitted one of those five is `firebase_define_missing`), refuses a whitespace-only `STORE_KEY`, and checks `APP_VERSION` against `pubspec.yaml` (b682b43; `test/tool_validate_build_config_test.dart`).
- Verification commands now: `flutter test --no-pub` (the whole suite must pass; 629 tests at `4bd3b48`, the count grows with every increment; also green with `--test-randomize-ordering-seed=random`), `./tool/test_release_environment.sh` (needs `dart`), `./tool/test_release_signing_guard.sh` (needs Gradle), `dart run tool/validate_build_config.dart --release --strict --firebase-android test/fixtures/firebase/acme.google-services.json --firebase-ios test/fixtures/firebase/acme.GoogleService-Info.plist --publishing test/fixtures/publishing/acme.publishing.json white_label/release.example.json` (the form CI runs; without the three file options `--strict` exits 1 by design), `./tool/scan_secrets.sh`

- CFG-2: `resolveMerchantConfig` in `di.init()`; bundled document only via the `MERCHANT_CONFIG_ASSET` define
- API-2: `ApiResponseCache` (own class, injected clock) + `DioClient`; `sendMultipart(DioClient, http.MultipartRequest)` in `multipart_upload.dart` is the one way an upload leaves the app (profile, review, refund, chat, support); `test/transport_guard_test.dart` guards it. Tests use `test/helpers/fake_network.dart`. Do not re-introduce `request.send()`. The same guard ratchets the twelve repositories that still use `main.dart` / `Get.context` (OI-046; the count may only go down).
- LIC-3: `NativePdfPreview` exists behind `--dart-define=PDF_PREVIEW_ENGINE=native` (default `syncfusion`). A person with a device compares them, then follows `docs/legal/PDF-VIEWER-REPLACEMENT.md` (flip default, delete `SyncfusionPdfPreview`, remove the 9 Syncfusion packages and exceptions). Not part of that device check: `flutter_pdfview` 1.4.5 (a non-dev dependency that predates this phase) already links its Android native libraries into every Android build, whatever `PDF_PREVIEW_ENGINE` says; their notices are not in the in-app licence page and the artifacts are not pinned or checksummed (OI-047, an owner licence/supply-chain action; the artifacts could not be downloaded here, so their contents are unverified).
- LIC-4/5/6 (D-022): SF Pro Rounded gone (2 sites on IBM Plex), ocean track replaced by a synthesised CC0 loop (`tool/generate_ocean_loop.py`), `tool/licenses/license_inventory.py --check` in CI (policy + `docs/legal/THIRD-PARTY-LICENSES.md`), `docs/legal/ASSET-PROVENANCE.md`, More > Open-source licenses. Remember: after removing an asset, `touch pubspec.yaml` before `flutter test` or the stale test bundle still lists it. Still open: Syncfusion PDF viewer (LIC-3/LIC-7), unknown-provenance assets (OI-041).
- CI-2: actions pinned to SHAs (`# vX.Y.Z` comments), `tool/setup_dev_env.sh` verifies the Flutter archive's SHA-256 before extracting (override only via `FLUTTER_ARCHIVE_SHA256`), `distributionSha256Sum` in the Gradle wrapper; to bump a pin, change the SHA and the comment together and run `test/ci_supply_chain_test.dart`.
- API-1: `lib/core/network/legacy_endpoints.dart` (`LegacyEndpoints` + typed `all` registry); `AppConstants` endpoint constants are now forwarders with the same names; `test/legacy_endpoint_catalogue_test.dart` pins paths *and* name→path (golden captured before the move). Older docs cite `app_constants.dart:<line>` for endpoints: those lines predate the move.
- CFG-3: `mergeLegacyShopConfig` (splash feature) reads the legacy `ConfigModel` as a `MerchantRuntimeConfig`; published merchant config wins, legacy fills gaps; `MerchantRuntimeConfig.copyWith` added. 38 + 1 tests, 13 mutants caught. An absent `guest_checkout` / `decimal_point_settings` is recorded as defaulted and counts as no decision in the merge (3c99322). No application code calls it yet (only its test does) and no screen reads the config (CAP-1 / CFG-4).
- PUB-1/PUB-2 (D-020): `lib/core/config/publishing_identity.dart` (identifiers and `secret:<name>` references only; secrets refused by field name and by value at any depth, adc82b9; never echoed), `--publishing` in the CLI (`--strict` requires it), `android/key.properties.example`, `ios/ExportOptions.plist.template`. 49 tests (38 + 5 + 6); 15 mutants of the model caught. No real keystore, Xcode or store run.
- FB-3..FB-6 (D-019): `lib/core/firebase/` (parsers, consistency check, `initializeFirebase`), Firebase build defines, validator flags `--firebase-android/--firebase-ios`, Xcode plist reference moved to `Runner/GoogleService-Info.plist`. Verified: 38 tests, analyzer 0 errors (251 issues, unchanged), full suite 248 passed at that increment (629 at `4bd3b48`), secret scan clean. **Not verified:** Xcode build / device start (no macOS). The stray `ios/GoogleService-Info.plist` is still in the tree on purpose.

### State at hand-off (end of session 2)
- Branch `claude/nice-babbage-5zey5s`, draft PR #1 (not merged; `main` untouched). Store Syria untouched (read-only, snapshot `1eebc721`).
- Measured on the final tree: `flutter analyze --no-pub` 0 errors / 251 issues (baseline unchanged); `flutter test --no-pub` 629 passed, also in shuffled order; format check of every file the CI list names clean; `./tool/scan_secrets.sh` 0 findings; `license_inventory.py --check` ok (355 packages, 13 exceptions); `tool/test_setup_checksum.sh` 21 checks. `flutter-ci` runs 56/57 on `4bd3b48` succeeded; see PROJECT-STATE for the run history.
- Independent final review: six lenses over the whole phase, each finding checked by a skeptic; 31 confirmed and fixed (commits 145777e, b682b43, adc82b9, 3c99322, 2ac987e, 4bd3b48, 21a0e01), 6 refuted. Residuals are in OPEN-ISSUES (OI-043..OI-048).
- **Not executed:** any Android/iOS build, anything on a device (PDF preview parity, iOS Firebase start, push), the Gradle plugin side of signing, any live backend call, the Gradle wrapper checksum (copied, not re-derived), the new ocean loop by ear.

### What waits for people
- Owner: repository visibility (OI-033) and the move of the Restricted documents; FB-1 (the legacy shop's Firebase project); real signing material; the licence/supply-chain action on the PDF libraries (OI-047) and the asset provenance (OI-041); product confirmation for the push-triggered session end (OI-048).
- A person with a device: the PDF preview comparison (LIC-3/LIC-7), an iOS start with the moved plist reference, a release build of the legacy app against its real hosts (TLS now enforced, D-018).
- Next engineering work, in order: CAP-1 / CFG-4, SEC-8, NTF-1 / HLT-1, TST-1; BLD-1 once FB-1 is decided.

## Session 1 (2026-10-20 → 2026-10-21): Phase 0

### State at hand-off (end of session 1; historical snapshot, the figures below are not current)
- Branch `claude/nice-babbage-5zey5s` pushed; baseline `9b4206c`; **draft pull request https://github.com/fullstackfull/app-unlock/pull/1** is open (not merged; `main` untouched). Do not merge it automatically: it needs the owner's review. If new work continues on this branch, push to it and the PR updates.
- Store Syria (`fullstackfull/syriastore98`) untouched; audited at `1eebc721`; the local clone is shallow.
- Measured results: analyzer 0 errors / 78 warnings / 173 infos; `flutter test` 165 passed (18 files); `tool/test_release_signing_guard.sh` 33/33 scenarios; gitleaks 0 findings; GitHub Actions 12 successes, 0 failures (8 superseded runs cancelled), including the 33-scenario signing-guard job.
- Not executed: any Android/iOS build, the Android Gradle Plugin side of signing, device behaviour, anything against a live backend. (The guard block itself runs in `tool/test_release_signing_guard.sh`.)

### Exact continuation instructions (written at the end of session 1; steps 4 and 6 are updated for the state of session 2)
1. Read `CLAUDE.md`, `docs/project/PROJECT-STATE.md`, this file, then `docs/discovery/00-EXECUTIVE-SUMMARY.md`.
2. `git fetch origin && git checkout claude/nice-babbage-5zey5s && git status && git log --oneline -15`; run `git remote set-head origin main` (the built-in `/security-review` needs it).
3. Toolchain: in a Claude Code cloud session the SessionStart hook installs Flutter 3.47.7. Elsewhere run `./tool/setup_dev_env.sh`, then `flutter pub get --enforce-lockfile`. The script installs to `$HOME/.sdk/flutter` (override with `FLUTTER_SDK_DIR`) and prints where it found or put the SDK. In the container of session 1 the SDK was already at `/home/user/.sdk/flutter` while `$HOME` was `/root`: if `flutter` is "command not found", add that `bin` directory to `PATH` or set `FLUTTER_ROOT`.
4. Baseline check before changing anything: `flutter analyze --no-pub` (expect 0 errors, 251 issues) and `flutter test --no-pub` (expect every test to pass; 629 at `4bd3b48`, 165 at the end of session 1, the total grows with every increment, so compare with the last figure in `PROJECT-STATE.md`). If the analyzer figure differs or a test fails, find out why before proceeding (dependency drift is the usual cause; the lockfile is authoritative).
5. Store Syria drift check, read-only: `git -C <syriastore98 clone> fetch && git -C <clone> log 1eebc721..origin/main --oneline -- routes/api.php app/Http/Controllers/Api app/Models database/migrations`. If anything moved, follow `docs/integration/STORE-SYRIA-SNAPSHOT.md` (hash comparison, regenerate the matrix rows that changed). Never write to that repository.
6. Pick work from `docs/project/IMPLEMENTATION-BACKLOG.md` "Next (READY)". CFG-2, CFG-3, API-1, API-2, SEC-6, SEC-7 and BLD-2 are done. Recommended order now: **CAP-1 / CFG-4 → SEC-8 (block push, OI-048) → NTF-1/HLT-1 → TST-1**, and BLD-1 once FB-1 is decided; one concern per commit, test first (`test-driven-development` skill), `verification-before-completion` before claiming anything.
7. Before committing config or native files: `./tool/scan_secrets.sh`.
8. At the end: update `PROJECT-STATE.md`, this file, `CHANGELOG.md`, `OPEN-ISSUES.md`, `DECISIONS.md` (if a decision was made); push the branch.

### What the next session should not redo
Repository inventory, architecture, feature register (232 rows), API inventory (163 constants), hardcoded-value inventory (271 rows), security/dependency audits, Store Syria contract matrix (189 rows) and gap register (85 gaps), tool evaluation (41 registry rows). All are in `docs/`; extend them when something changes.

### Traps and lessons (from this session)
- **Dependency drift**: the pre-existing project did not compile with freshly resolved dependencies (dio 5.11 `transformTimeout`, awesome_notifications 0.12). Always use `--enforce-lockfile`; never `pub upgrade` casually.
- `APP_ENV` fails **closed**: an unknown value means production (TLS bypass off). The default (no define) intentionally keeps legacy behaviour so existing developer flows do not change (superseded for release binaries by D-018: a release binary is always production and enforces TLS whatever `APP_ENV` says; only debug and profile builds honour the define).
- `.gitleaks.toml` must use `[[allowlists]]` only; mixing the legacy `[allowlist]` table breaks the config. The Firebase client keys in `google-services.json`/`firebase_options.dart` are allow-listed on purpose (client identifiers, not secrets) — see `.claude/rules/security.md`.
- `tool/scan_secrets.sh` downloads a pinned gitleaks and verifies its SHA-256; it needs egress to GitHub releases.
- `ui-ux-pro-max` search script must run with `python3 -E -s` (not `-I`) so it can import its sibling modules.
- Shell hygiene in this environment: avoid `rm` with globs and `pkill -f` (the latter killed the session shell once).
- The Fable model's usage limit interrupted long workflow runs once; resumable workflows (`resumeFromRunId`) recovered them. Prefer small, resumable fan-outs.
- The evidence reports under `docs/integration/evidence/` and the gap register describe **unfixed** Store Syria security defects. Both repositories are public (OI-033): refer to findings by ID only; making them private, or moving the Restricted documents, is the owner's decision.

### Where Session 4 stopped (2026-10-27)
- **Phase 3 is under way and merged on `claude/nice-babbage-5zey5s`.** The merchant's runtime document now reaches the app: its name (per language), languages, currency, contact channels, social links and capability flags (`MerchantPresentation` / `MerchantScope`, P3-1) and its whole chrome palette (`MerchantPalette`, P3-2, D-031), with the light and dark themes, the launch surfaces, the health reminder channel and the "more" entries following it. No brand colour is compiled into the reusable code any more (OI-057 closed).
- **The interrupted work of Session 3 was recovered, not discarded**: the uncommitted PNG validation (OI-054) and performance-test rework (OI-055) were taken from the worktrees, finished and verified; OI-056 was completed in its own worktree and merged. OI-048 (SEC-8), SEC-9, NTF-1 and HLT-1 are implemented with tests.
- **The local gates are green** (3008 tests, 0 analyzer errors, format clean, 0 hard identity findings in the tree and in a generated export, no secret-scan leaks, licence check ok, a real generation that verifies and is byte-identical across runs). **The repository's CI has not run since 2026-10-22** — see OI-060; that is the first thing to look at, because nothing in the tree can fix it and until it runs every number here is local-only.
- **No worktrees are left**: all six (`wp-g1`, `wp-g2`, `wp-d2`, `wp-s2`, `wp-oi056`, `wp-p33`) are merged and removed, and their branches are deleted. Before removing them, every uncommitted file was compared against the branch; the only differences left were `dart format` reflows and one scratch copy of the old performance test, which is kept outside the repository at `/tmp/claude-0/-home-user/cf510430-5871-55c1-acc4-8d9dd8ce2dfe/scratchpad/recovered/`. The lesson worth keeping: a worktree's **uncommitted** work can be worth more than its commits — check it before you clean up.
- **P3-3 (iOS purpose strings) landed too**: ten slots to eleven plist keys, per-locale `InfoPlist.strings` with the Xcode registration they need, the base sentence chosen by the merchant's default language. Nothing about it has been seen by Xcode.
- **What is deliberately NOT started**: Store Syria integration (owner directive: its own plan comes first; the compatibility matrix describes an earlier snapshot), any change to repository visibility, and any claim about a native build.

### Where Session 3 stopped (2026-10-22)
- Phase 2 is implemented and merged on `claude/nice-babbage-5zey5s`: template without a merchant, data-driven natives, hashed legacy-identity denylist and scanner, manifest + deterministic generator + export verifier, capability defines, and the documentation of all of it.
- Two independent review rounds were run on the Phase 2 delta. The 57 findings of the first round and the 54 of the second are addressed, except the four recorded as OI-054..OI-057 and the two documented limits (POSIX-only path handling in the generator's output guard; a denylisted file **name** is reported by its path, since the path is what matched).
- The second round's fixes were produced in four git worktrees (`wp-g1`, `wp-g2`, `wp-d2`, `wp-s2`) and merged with `--no-ff`. Three of those packages were interrupted by the account's weekly model limit **after** their commits were made; their uncommitted work was deliberately **not** merged. What remains of them is exactly OI-054 (PNG pixel data), OI-055 (timing thresholds) and OI-056 (denylist give-away check), plus one comment in `android/app/src/main/AndroidManifest.xml` that still says "three marker pairs" where the template now has four.
- The worktrees are still on disk under `.claude/worktrees/` with their branches; remove them with `git worktree remove --force .claude/worktrees/wp-<n> && git branch -D wp-<n>` once nothing is needed from their uncommitted state.
- The documentation reduction (P2-9) finished its last repair round; 30 document groups were re-verified by independent agents, and the last round of 40 verifier agents could not run because of the same weekly limit. The reduction itself is committed; what was not re-verified a third time is the evidence-dossier group.
- Draft PR #1 was **not** updated in this session (the GitHub MCP server disconnected at the end). The branch is pushed; the PR body still describes the state before the second review round.

### Open decisions waiting for the owner
See `PROJECT-STATE.md` ("Owner decisions pending") and `docs/discovery/00-EXECUTIVE-SUMMARY.md` §5. The two that block the most work: Firebase project custody (FB-1) and release signing material (REL-1).

### Known soft spots in this session's own work
- ~~The Android Gradle Plugin side has never been executed~~ — **done on 2026-10-28**: all three cases ran under the project's own AGP (no keystore refuses with the guard message in 6-13 s; `-PallowDebugSignedRelease=true` configures; a complete `key.properties` configures), and a **signed release APK** was produced and verified with `apksigner`. The historical instruction is kept because it is still the right sequence on a new machine.
- The OI-001 iOS startup abort is **inferred** from source and plugin logic, not observed.
- `MerchantRuntimeConfig` is resolved at startup (CFG-2: the bundled `MERCHANT_CONFIG_ASSET` or the build fallback); the legacy-shop merge (CFG-3) exists and is tested but nothing calls it yet; `FeatureCapabilities` is registered in DI. No screen or menu reads either, so behaviour is unchanged until CAP-1 / CFG-4 wire consumers.
- 13 `OBSOLETE_WITH_EVIDENCE` rows in the feature register are provisional; nothing was removed on their account.

## History
| Session | Date | Summary |
|---|---|---|
| 1 | 2026-10-20/21 | Phase 0: discovery, documentation, config foundation, security log/credential fixes, compile fixes, CI, tooling. |
