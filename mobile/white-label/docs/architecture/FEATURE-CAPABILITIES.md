# Feature Capabilities

Status: register IMPLEMENTED (`lib/core/config/feature_capabilities.dart`, tests in `test/core/config/feature_capabilities_test.dart`); UI gating PROPOSED. Policy source: `.claude/rules/feature-preservation.md`.

## Purpose

Give every commercially meaningful capability a stable name **now**, so that (a) the Feature Preservation Register can refer to it, (b) Store Syria's future per-store configuration can switch capabilities off by name, and (c) nothing is ever "removed because the backend lacks it" — it is disabled by configuration, per merchant, reversibly.

## Semantics

- `FeatureCapabilities.all()` — the default and the Phase 1 behaviour: everything enabled.
- `FeatureCapabilities.fromMap(json)` — only explicit falsy values (`false`, `0`, `"off"`, `"no"`, `"disabled"`) disable; unmentioned keys stay enabled; unknown keys are recorded in `unknownKeys` and reported by `MerchantRuntimeConfig.validate()` as warnings.
- `CapabilitySource` records provenance: `buildDefault` < `legacyShopConfig` < `merchantConfig` (precedence for a future merge).
- Wire keys are `snake_case` of the enum name (`AppFeature.loyaltyPoints.key == 'loyalty_points'`); `AppFeature.fromKey` also accepts the camelCase name and `kebab-case`.

## Register

Legacy flag = the `ConfigModel` field (from `GET /api/v1/config`) that gates the capability today, where one exists. The authoritative field-by-field mapping is produced by discovery (`docs/discovery/evidence/architecture/config_bootstrap_contract.md`); entries below marked *(verify)* are to be confirmed from that report before gating is wired.

| Capability (`AppFeature`) | Wire key | What it covers | Legacy shop flag | Store Syria today | Gating plan |
|---|---|---|---|---|---|
| categories, brands, search | `categories`, `brands`, `search` | catalogue browsing, filters, suggestions | always on | catalogue APIs exist (shape differs) | never gated |
| flashDeals, featuredDeals, dealOfTheDay, clearanceSale | `flash_deals`, … | promotional product sets | *(verify)* | partial (coupons/campaign modules; see matrix) | hide sections |
| productReviews, productCompare, wishlist, restockRequests | … | engagement around products | *(verify)* | review/wishlist exist; compare = module; restock = gap | hide entry points |
| digitalProducts | `digital_products` | downloads, OTP-protected download | *(verify)* | DigitalProduct module | hide download UI |
| multiVendor | `multi_vendor` | seller shops, seller lists, per-seller coupons/categories | marketplace vs single-vendor *(verify)* | Store Syria is single-store per app ⇒ expected **off** | hide seller surfaces |
| cart, guestCheckout, coupons, shippingMethods | … | commerce core | `guest_checkout` *(verify)* | exist (shape differs) | guestCheckout gatable |
| cashOnDelivery, digitalPayment, walletPayment, offlinePayment | … | payment rails | payment method lists *(verify)* | COD/bank/online exist; wallet/offline = gaps | hide payment options |
| orderTracking, orderCancellation, reorder, refunds, invoices, deliveryManReview | … | post-order | `refund_policy`, cancellation windows *(verify)* | tracking/cancel/return exist; invoice/reorder/delivery review = gaps | hide actions |
| phoneOtp, emailOtp, firebaseAuth | … | verification channels | `customer_verification.*` *(verify)* | OTP via SMS module exists for password reset; registration OTP = gap | drive auth flow |
| socialLoginGoogle / Facebook / Apple | … | social sign-in | `social_login[]` *(verify)* | merchant-side modules only ⇒ gap for customers | hide buttons |
| addressBook, maps, accountDeletion | … | profile features | map keys in config *(verify)* | address APIs exist; account delete exists | maps gatable |
| wallet, loyaltyPoints, referral | … | customer money & rewards | `wallet_status`, `loyalty_point_status`, `ref_earning_status` *(verify)* | RewardClubPoint module; customer wallet = gap | hide screens |
| chat, supportTickets, contactUs | … | support channels | *(verify)* | Helpdesk/chat modules without customer API | hide screens |
| notifications, pushNotifications | … | inbox, FCM | always on | FCM token save exists | pushNotifications never fully off (OS permission governs) |
| blog, businessPages | … | content | *(verify)* | blog/pages exist on web | hide links |
| dynamicTheme | `dynamic_theme` | server-driven home | theme version endpoint | ThemeCustomizer (web) ⇒ gap for app payload | fall back to static home |
| deepLinks | `deep_links` | universal links, short links | deep-link config endpoint | gap | fall back to in-app routing only |
| analyticsEvents, metaTracking, appHealthReporting | … | telemetry | `meta_app_tracking` *(verify)* | gaps | off per merchant |
| maintenanceMode, forcedUpdate | … | lifecycle screens | `maintenance_mode`, `user_app_version_control` *(verify)* | gap (needs app-config endpoint) | always on |

## Rules for gating (when it is wired)

1. Gating hides entry points (menu items, home sections, routes); it never deletes code.
2. A gated route reached by deep link shows a graceful "not available in this app" screen, not a crash.
3. Defaults are permissive; tests must assert `FeatureCapabilities.all()` enables every `AppFeature`.
4. Legacy shop flags and merchant config are merged by precedence (`CapabilitySource`); a merchant config may only further disable, never re-enable something the shop config turned off (PROPOSED, to decide in CAP-1).

## Retired keys

A key that named a feature an owner decision retired is **not** removed from
the vocabulary, it is moved to `retiredFeatureKeys`
(`lib/core/config/feature_capabilities.dart`), which is the single source of
truth for the app, the manifest validator, the generator and the release
validator. Such a key:

* cannot be **enabled** — manifest validation refuses it
  (`runtime_feature_retired`), because no build can deliver the feature;
* is accepted when a document merely **carries** it disabled, with a warning
  (`runtime_feature_retired_ignored`), so a manifest written before the
  decision stays valid;
* never reaches a generated runtime document, so no export ships
  configuration for a feature the app does not have;
* is reported in `FeatureCapabilities.retiredKeys` rather than
  `unknownKeys`, so it reads as "known and dead" instead of "this build is
  older than the server".

| Retired key | Decision | What it named |
|---|---|---|
| `health_tools` | **D-044** | the pharmacy health vertical: medication reminders, pregnancy and cycle trackers, sleep and water tracking, body calculators |
