# Feature Compatibility Matrix (Flutter feature → Store Syria)

**Status: derived by script, VERIFIED inputs.** For every feature in the 23 feature dossiers ([`../discovery/03-FEATURE-MATRIX.md`](../discovery/03-FEATURE-MATRIX.md), evidence in `../discovery/evidence/features/`) the endpoint constants it calls were joined with the status each constant received in [`API-CONTRACT-MATRIX.md`](API-CONTRACT-MATRIX.md) (Store Syria `1eebc721`, skeptic adjustments applied). Counts are per feature and de-duplicated within a feature; a constant used by two features counts for each.

Reading the verdict column:
- **AWAITING_STORE_SYRIA (no API equivalent)** — every call the feature makes is `MISSING` or `WEB_ONLY` in Store Syria. The feature stays in the app, default-enabled, until the backend provides it (`FeatureCapabilities` can switch it off per merchant).
- **ADAPTER NEEDED** — every call has some counterpart (shape, semantics or partial), none is directly usable: an adapter behind the existing repository interface is required once the backend gaps in `BACKEND-GAP-REGISTER.md` close.
- **PARTIAL** — some calls have a counterpart, others have none.
- **LOCAL / no backend call** — the dossier lists no endpoint constant of its own for the feature. Either it works without any backend (for example the pharmacy health tools) or it only consumes data fetched by another feature or calls literal/server-nominated URLs (for example the checkout address pickers reuse the address list); read the dossier before concluding it is backend-independent.
- **unclear / not in the contract matrix** — the dossier lists no mappable constant (literal URLs, server-nominated endpoints, WebView flows); see the dossier.

The dossiers list 231 feature rows (the register `03-FEATURE-MATRIX.md` carries 232 because it splits one). Totals over all feature×call pairs: EXISTS_DIFFERENT_SEMANTICS 35, EXISTS_DIFFERENT_SHAPE 44, MISSING 165, PARTIAL 58, UNKNOWN 7, UNMAPPED 9, WEB_ONLY 28. **No feature has an `EXISTS_COMPATIBLE` call**: nothing can be pointed at Store Syria by changing a base URL.

## address_location

Dossier: [`evidence/features/address_location.md`](../discovery/evidence/features/address_location.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Address book CRUD (list / add / edit / delete) | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 4 | 1 | 0 | 3 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Checkout address pickers (saved shipping / billing address lists) | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Delivery restriction lists (restricted countries / restricted zip code | OLD_BACKEND_DEPENDENT, PARTIAL, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, OBSOLETE_WITH_EVIDENCE | 2 | 0 | 1 | 0 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Map location picker, place autocomplete and reverse geocoding (feature | BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL, SECURITY_SENSITIVE | 5 | 0 | 0 | 0 | 3 | 0 | 2 | AWAITING_STORE_SYRIA (no equivalent for the mapped calls; rest unmapped) |

## auth

Dossier: [`evidence/features/auth.md`](../discovery/evidence/features/auth.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| F1 Manual login (email/phone + password, remember-me, continue as gues | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F2 Registration (email + phone + password, referral code, terms) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, PARTIAL, AWAITING_STORE_SYRIA | 1 | 1 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F3 Email/phone OTP verification after login or registration (backend-i | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA | 8 | 0 | 0 | 0 | 8 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F4 OTP (passwordless) login and OTP registration completion | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, AWAITING_STORE_SYRIA | 3 | 0 | 1 | 0 | 2 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| F5 Firebase phone authentication (OTP via Firebase, verified server-si | OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F6 Google Sign-In | PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F7 Facebook Login | PARTIAL, EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F8 Sign in with Apple (iOS only) | EXISTING_UNVERIFIED, SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F9 Social-login response routing, existing-account reconciliation ('Is | BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 0 | 2 | 0 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| F10 Forgot password -> OTP/token verification -> reset password | PARTIAL, OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE, AWAITING_STORE_SYRIA | 5 | 0 | 3 | 1 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| F11 Session, guest identity, logout, device-token and language sync | EXISTING_WORKING, OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE | 4 | 1 | 0 | 0 | 3 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| F12 Profile contact re-verification (email/phone from profile screen) | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA | 3 | 0 | 0 | 0 | 3 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F13 Legacy MobileVerificationScreen (unrouted) | OBSOLETE_WITH_EVIDENCE, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F14 Supporting widgets shared beyond auth (CodePickerWidget, terms che | EXISTING_WORKING, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## banner_brand_category

Dossier: [`evidence/features/banner_brand_category.md`](../discovery/evidence/features/banner_brand_category.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Banner slots and banner tap routing | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 1 | 0 | 0 | 1 | ADAPTER NEEDED (equivalent exists, differs) |
| Offers (discounted products) list screen | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Brands: home strip, All Brands screen with sort, brand filter state | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 0 | 1 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Categories: tree, home rail, Category tab landing | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, AWAITING_STORE_SYRIA | 1 | 1 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Category page header / hero banner | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Seller-scoped (shop) brand and category lists | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA | 2 | 0 | 1 | 0 | 0 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| Find-what-you-need model (Aster theme block) | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, AWAITING_STORE_SYRIA | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Dead and legacy code inside the bundle (SubCategoriesScreen, commented | OBSOLETE_WITH_EVIDENCE, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## cart_coupon

Dossier: [`evidence/features/cart_coupon.md`](../discovery/evidence/features/cart_coupon.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| F1 Server cart (list/add/remove, seller-grouped cart screen, totals, c | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, PARTIAL, SECURITY_SENSITIVE | 3 | 2 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F2 Quantity update (increment / decrement / delete-at-minimum) | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F3 Select cart items (per-item and per-seller checkboxes, partial chec | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F4 Guest cart and guest-cart merge on login | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 0 | 0 | 0 | 1 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F5 Restock request from the cart bottom sheet (notify when back in sto | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F6 Coupon apply / remove at checkout | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F7 My coupons list screen and seller-wise coupon list | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, PARTIAL | 2 | 0 | 0 | 0 | 0 | 2 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F8 Applicable coupons (available promo) in the checkout coupon sheet | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F9 Referral discount redeem (ReferralAmount model hosted in cart_model | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |

## chat

Dossier: [`evidence/features/chat.md`](../discovery/evidence/features/chat.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| F1. Inbox — conversation list (delivery-man / vendor tabs, unread badg | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F2. Inbox search | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F3. Conversation screen — message thread, text send, emoji, availabili | OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED, PARTIAL, SECURITY_SENSITIVE, AWAITING_STORE_SYRIA | 3 | 0 | 0 | 0 | 3 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F4. Attachment capture — images, videos, documents, previews, limits | PARTIAL, SECURITY_SENSITIVE, EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F5. Attachment viewing and downloading — media grid, file cards, full- | PARTIAL, SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT, EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F6. Navigation, preload and push integration into chat (cross-feature  | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F7. Dead / legacy code inside the bundle (zero references) | OBSOLETE_WITH_EVIDENCE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## checkout_payment_shipping

Dossier: [`evidence/features/checkout_payment_shipping.md`](../discovery/evidence/features/checkout_payment_shipping.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Checkout orchestration (screen, address hand-off, order summary, terms | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, PARTIAL, SECURITY_SENSITIVE | 3 | 0 | 0 | 1 | 2 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Cash-on-delivery order placement (incl. bring-change amount) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE, PARTIAL | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Digital (gateway) payment and WebView result handling | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 0 | 0 | 0 | 1 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Wallet payment at checkout | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Offline payment (method list, dynamic customer fields, placement, orde | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL, SECURITY_SENSITIVE | 2 | 0 | 0 | 2 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Guest checkout and create-account-with-order | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE, AWAITING_STORE_SYRIA | 4 | 0 | 0 | 2 | 1 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| Coupon application and referral discount at checkout | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Shipping method selection (seller-wise / in-house, chosen methods) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 5 | 0 | 1 | 0 | 2 | 0 | 2 | PARTIAL (some calls have no equivalent) |
| Order-placed confirmation (bottom sheet / dialog, id copy, guest invoi | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Due payments on edited orders (cross-feature with order_details) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 4 | 0 | 0 | 0 | 4 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Legacy leftovers with zero references (dead-code candidates) | OBSOLETE_WITH_EVIDENCE, EXISTING_UNVERIFIED | 2 | 0 | 0 | 0 | 0 | 0 | 2 | unclear (no call site / unmapped) |

## compare_wishlist

Dossier: [`evidence/features/compare_wishlist.md`](../discovery/evidence/features/compare_wishlist.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| F1. Product compare list and 3-slot comparison screen | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 4 | 0 | 0 | 0 | 2 | 2 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F2. Compare slot picker (search-driven add/replace) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 1 | 0 | 0 | 1 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| F3. Wishlist screen (list, server search, remove, dashboard tab) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 2 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F4. Wishlist toggle and shared 'is wishlisted' state (heart button, co | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 3 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |

## contact_support

Dossier: [`evidence/features/contact_support.md`](../discovery/evidence/features/contact_support.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Contact Us form | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 0 | 1 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Support ticket list and close | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 2 | 0 | 0 | 0 | 1 | 1 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Create support ticket (category, priority, attachments) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE, PARTIAL | 1 | 0 | 0 | 0 | 0 | 1 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Support ticket conversation (replies with attachments) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE, PARTIAL | 2 | 0 | 0 | 0 | 0 | 2 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |

## deals_clearance

Dossier: [`evidence/features/deals_clearance.md`](../discovery/evidence/features/deals_clearance.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Flash Deals (home strip, /flash-deal screen, countdown, PLP strip, pro | EXISTING_UNVERIFIED, PARTIAL, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 1 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Featured Deals (home carousel and /featured-deal grid) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 1 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Clearance Sale, storefront-wide (home carousel, /clearance-sale-all-pr | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 5 | 1 | 0 | 1 | 3 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Clearance Sale per shop (shop overview carousel and /clearance-sale-sh | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Deal of the Day (adjacent: ProductController.getRecommendedProduct, Re | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |

## dynamic_theme

Dossier: [`evidence/features/dynamic_theme.md`](../discovery/evidence/features/dynamic_theme.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| F1 Theme payload schema and lenient parser | EXISTING_WORKING, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F2 Revision sync, offline cache and refresh triggers | PARTIAL, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 0 | 0 | 0 | 2 | 0 | 1 | AWAITING_STORE_SYRIA (no equivalent for the mapped calls; rest unmapped) |
| F3 Capability negotiation (X-UI headers, engine/schema versions) | EXISTING_WORKING, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F4 Renderer registry, engine assembly, section isolation and diagnosti | EXISTING_WORKING, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F5 Banner section family (hero_banner, promotional_banner, split_banne | EXISTING_WORKING, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 0 | 0 | 1 | not in the contract matrix |
| F6 Product rail family (9 types) with ThemeShopHeader and deal countdo | EXISTING_WORKING, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F7 Taxonomy rails (category_grid, brand_slider, vendor_slider) | EXISTING_WORKING, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F8 Inline content sections (usp_strip, stats_bar, testimonials, faq, i | EXISTING_WORKING, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F9 Utility sections (product_tabs, stories, branches, before_after, sh | EXISTING_WORKING, PARTIAL, SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F10 Chrome sections and the header page (announcement_bar, spacer) | EXISTING_WORKING, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F11 Action resolver and view-all navigation | PARTIAL, SECURITY_SENSITIVE, EXISTING_UNVERIFIED, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F12 Home integration, impressions and click analytics | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 0 | 0 | 1 | not in the contract matrix |
| F13 Composed experience pages (ExperiencePageScreen) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F14 Design tokens and shared section chrome (ThemeStyle, ThemeSectionS | EXISTING_WORKING, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F15 Regression test suite in test/ | EXISTING_WORKING, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## health

> **Retired (D-044, 2026-10-28).** The rows below describe a module that is no
> longer in the product: the owner retired the Health Tools vertical in session
> 13 and its code, assets, dependencies and configuration key were removed.
> Nothing here is a Store Syria requirement any more — no endpoint in this
> section needs to exist, and the `AWAITING_STORE_SYRIA` labels in it are
> **withdrawn**. Kept as the record of what the inherited application had.

Dossier: [`evidence/features/health.md`](../discovery/evidence/features/health.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Health Hub home screen, daily health score and tool grid (HealthHomeSc | PARTIAL, EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Health news (WordPress feed, carousel, NewsFeedScreen, NewsDetailsScre | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL, EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Medication reminders | PARTIAL, BROKEN, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Local notification service (awesome_notifications wrapper, Notificatio | PARTIAL, BROKEN | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Water intake tracker (WaterReminderScreen) | EXISTING_UNVERIFIED, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Sleep tracker (SleepTrackerScreen) | EXISTING_UNVERIFIED, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Pregnancy tracker (40-week guide, PregnancyTrackerScreen + JSON assets | EXISTING_UNVERIFIED, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Period tracker | PARTIAL, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Blood pressure tracker | BROKEN, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Blood sugar tracker (BloodSugarScreen, UI mock-up) | PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Daily steps (DailyStepsScreen, UI mock-up) | PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| BMI and weight coach | BROKEN, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Calorie counter (CalorieCounterScreen) | PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Dosage calculators (converter and kids dosage) | PARTIAL, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Drug interaction checker | PARTIAL, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Lab analysis reference (MedicalAnalysisScreen) | PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| First aid guide plus orphaned JSON dataset and illustrations | EXISTING_UNVERIFIED, PARTIAL, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Vaccination schedule (VaccinationScreen, static demo) | PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Medical records form (personal health information) | EXISTING_UNVERIFIED, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Mental health coach (MentalHealthScreen: mood, breathing overlay, medi | PARTIAL, EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Health challenges (HealthChallengesScreen: points and leaderboard) | PARTIAL, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Health blog (HealthBlogScreen, unreachable demo) | PARTIAL, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Local health data store and daily health score | PARTIAL, BROKEN, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Stale duplicates and orphan assets (cleanup candidates inside the heal | OBSOLETE_WITH_EVIDENCE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## home

Dossier: [`evidence/features/home.md`](../discovery/evidence/features/home.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Home variant selection and dynamic-theme switch | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 0 | 0 | 1 | 2 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Home data loaders (HomePage / AsterThemeHomeScreen / FashionThemeHomeP | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 30 | 4 | 4 | 7 | 14 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| Default home page HomePage (themed gradient header + legacy section st | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| In-house chat floating button (home page) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 4 | 0 | 0 | 0 | 4 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Aster theme home (AsterThemeHomeScreen) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 5 | 1 | 0 | 0 | 4 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Fashion theme home (FashionThemeHomePage) - unreachable screen | PARTIAL, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 0 | 0 | 0 | 3 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Home product feed (filter chips + paginated masonry grid) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 4 | 1 | 1 | 1 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Just-for-you rail (JustForYouView) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| View-all products screen (/view-all-product) | PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 7 | 2 | 2 | 1 | 2 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Featured-products rail (FeaturedProductWidget) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Top-sellers rail (TopSellerWidget) - multi-vendor | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Find-what-you-need rail (Aster) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Order-again card and reorder (Aster) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 3 | 1 | 0 | 0 | 1 | 0 | 1 | PARTIAL (some calls have no equivalent) |
| More-stores strip (MoreStoreView / MoreStoreWidget) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Shop-again-from-recent-store (Fashion + list screen) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Most-demanded product and 'your most searching' (Fashion) | BROKEN, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Announcement bar (AnnouncementWidget + MarqueeWidget) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Home shimmers (shimmers/ + FindWhatYouNeedShimmer) | EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Orphan home widgets and duplicated helpers | OBSOLETE_WITH_EVIDENCE, EXISTING_UNVERIFIED | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |

## loyalty_wallet_referral

Dossier: [`evidence/features/loyalty_wallet_referral.md`](../discovery/evidence/features/loyalty_wallet_referral.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Loyalty points history (balance header, ledger list, filters, how-to-u | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED, PARTIAL | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Convert loyalty points to wallet money | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE, EXISTING_UNVERIFIED, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Wallet balance and transaction history (card, ledger list, filters, pu | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Add funds to wallet (online payment top-up via in-app WebView) | SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Wallet bonus offers carousel | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Referral code sharing (Refer and earn) | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED, PARTIAL | 3 | 0 | 0 | 2 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |

## notification_deeplink_blog

Dossier: [`evidence/features/notification_deeplink_blog.md`](../discovery/evidence/features/notification_deeplink_blog.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| F1. In-app notification list (screen, unread badge, mark-as-seen, pagi | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED, PARTIAL | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F2. Push notification runtime (FCM foreground/background handlers, loc | PARTIAL, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F3. FCM token registration and topic subscriptions | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE, PARTIAL, EXISTING_UNVERIFIED | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F4. Notification-tap routing (cold start / background / foreground-loc | BROKEN, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F5. Deep link gateway screen + resolver (published shop links, banner  | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F6. Blog screen (WebView of the shop blog) | OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED, PARTIAL | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |

## onboarding

Dossier: [`evidence/features/onboarding.md`](../discovery/evidence/features/onboarding.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Onboarding carousel screen (3 slides, route /onboarding) | EXISTING_UNVERIFIED, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Concentric transition widget kit (ConcentricPageView, ConcentricClippe | EXISTING_UNVERIFIED, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| First-launch intro flag and routing gate (SharedPreferences 'intro', s | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 1 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Onboarding list layer (OnBoardingController / Service / Repository / O | PARTIAL, EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Onboarding content: slide artwork, copy keys, palette, and the assets/ | EXISTING_UNVERIFIED, PARTIAL, OBSOLETE_WITH_EVIDENCE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## order_details

Dossier: [`evidence/features/order_details.md`](../discovery/evidence/features/order_details.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Order details screen (customer view of one order) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 6 | 3 | 0 | 2 | 0 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| Order actions: cancel, reorder, track button, support link | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 1 | 0 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Guest order tracking (order id + phone) and tracking timeline data | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 1 | 0 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| Invoice download (PDF) | PARTIAL, SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Digital product download (direct file + guest OTP flow) | BROKEN, PARTIAL, SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 0 | 0 | 0 | 2 | 1 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Delivery man review | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Contact seller / delivery man from an order (call + chat) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Refund entry (header menu, product picker, per-line refund request / s | PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 0 | 0 | 1 | 0 | 2 | 0 | PARTIAL (some calls have no equivalent) |
| Product review entry from order lines ('My review') | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 0 | 0 | 1 | 2 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Due payment for edited orders (pay difference, return amount, edit his | PARTIAL, SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, EXISTING_UNVERIFIED | 5 | 0 | 0 | 1 | 4 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Bundle housekeeping: unreferenced code and duplicates (not user-facing | OBSOLETE_WITH_EVIDENCE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## order_tracking_reorder

Dossier: [`evidence/features/order_tracking_reorder.md`](../discovery/evidence/features/order_tracking_reorder.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Order history list (status tabs, pagination, guest gate) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 2 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Order cancellation | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 2 | 1 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Order tracking timeline (logged-in) and delivery-man contact | PARTIAL, BROKEN, EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 3 | 2 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Guest order tracking (lookup by order id + phone, tracking deep links) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 3 | 0 | 0 | 1 | 1 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| Reorder action | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 1 | 0 | 1 | AWAITING_STORE_SYRIA (no equivalent for the mapped calls; rest unmapped) |
| Order again home rail and delivered-order local cache | PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 2 | 1 | 0 | 0 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Order domain model and shared contracts (cross-cutting) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE | 3 | 3 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |

## product_catalog

Dossier: [`evidence/features/product_catalog.md`](../discovery/evidence/features/product_catalog.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| F1. Catalogue core (Product/ProductModel models, ProductRepository/Ser | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F2. Home product-type lists and 'view all' by type (selected-type grid | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL, BROKEN | 6 | 2 | 2 | 1 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| F3. 'Latest offers' home carousel and LatestProductWidget (compact car | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 1 | 1 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F4. Deal of the day card with client-side countdown | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F5. Home category product sections (banner + 4-product grid per home c | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F6. Brand / category product listing screen (sibling tabs, breadcrumb, | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 4 | 1 | 0 | 2 | 0 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| F7. Discovery rails: just for you, most demanded, find what you need | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 3 | 0 | 1 | 0 | 2 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| F8. 'Your most searching' list (rail data + dedicated list screen) | BROKEN, EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F9. Related products (controller slice used by product details) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 1 | 1 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| F10. Offers (discounted) list and clearance-sale list + clearance sear | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 3 | 0 | 0 | 2 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| F11. Seller (shop) product lists: products with filters, best selling, | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 2 | 0 | 0 | 1 | 0 | 0 | 1 | ADAPTER NEEDED (equivalent exists, differs) |
| F12. Shop again from recent store | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| F13. Vendored stacked swiper library (unused fork of card_swiper) | OBSOLETE_WITH_EVIDENCE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| F14. Dead stubs and unused API surface in the bundle | OBSOLETE_WITH_EVIDENCE, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## product_details_search

Dossier: [`evidence/features/product_details_search.md`](../discovery/evidence/features/product_details_search.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| product_details_page_core | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 2 | 0 | 0 | 1 | 0 | 0 | 1 | ADAPTER NEEDED (equivalent exists, differs) |
| variant_selection_cart_buy_now | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 1 | 1 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| restock_request_entry | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| gallery_image_viewer | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| reviews_display | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| product_counters | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| share_link | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| youtube_video | EXISTING_UNVERIFIED, SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| digital_product_preview_download | PARTIAL, BROKEN, SECURITY_SENSITIVE, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| specification_html | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| wishlist_favourite_button | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 2 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| shop_info_seller_chat_entry | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| whatsapp_contact_button | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| company_promise_strip | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| related_and_more_from_shop | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 1 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| search_screen_results | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 1 | 0 | 0 | 1 | ADAPTER NEEDED (equivalent exists, differs) |
| search_suggestions_autocomplete | EXISTING_UNVERIFIED, PARTIAL, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 1 | 0 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| search_history_local | EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| popular_tags_most_searching | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| search_filter_sort | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| author_publishing_house_filters | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |

## profile_review

Dossier: [`evidence/features/profile_review.md`](../discovery/evidence/features/profile_review.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Profile view and session user model | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Profile edit and update (names, phone, e-mail, password, avatar) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Contact verification entry points on the profile screen (e-mail/phone  | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 3 | 0 | 0 | 0 | 3 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Account deletion (bottom sheet plus account-delete) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 1 | 0 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Language change (local switch plus server preference sync) | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Product review list and rating summary | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 1 | 0 | 0 | 0 | ADAPTER NEEDED (equivalent exists, differs) |
| Review submit and update with image upload (order-bound) | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 2 | 0 | 0 | 1 | 1 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Order-wise review fetch ('my review' panel) and delete review image | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Delivery-man review (controller/repository in review bundle, UI in ord | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Standalone all-reviews screen (ReviewScreen, route /review) | PARTIAL, EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Legacy ProfileScreen (profile_screen.dart), dead duplicate profile edi | OBSOLETE_WITH_EVIDENCE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## refund_restock

Dossier: [`evidence/features/refund_restock.md`](../discovery/evidence/features/refund_restock.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Refund request submission (pre-flight info, reason, photos, multipart  | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL, SECURITY_SENSITIVE | 2 | 0 | 0 | 1 | 0 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| Refund status, details and change log | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 2 | 0 | 0 | 0 | 0 | 2 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| Restock request list, delete one and clear all (plus the create call t | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL, BROKEN | 4 | 0 | 1 | 0 | 3 | 0 | 0 | PARTIAL (some calls have no equivalent) |
| Restock push notification sheet and FCM topic subscription | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## shell_dashboard

Dossier: [`evidence/features/shell_dashboard.md`](../discovery/evidence/features/shell_dashboard.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| Splash screen and configuration bootstrap | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Launch transition (Concept 3A opening animation and branded splash sur | EXISTING_UNVERIFIED | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Dashboard shell (bottom navigation, tab stack, central search, exit co | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Drawer menu (MenuScreen inside ZoomDrawer) | EXISTING_UNVERIFIED, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| More / account hub (MoreScreen, profile header, shortcut strip, logout | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Business pages, legal pages, About Us and FAQ viewer | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Settings (language and currency) | EXISTING_UNVERIFIED, BROKEN, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Maintenance mode | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL, SECURITY_SENSITIVE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Forced update | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| Become a merchant | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, PARTIAL | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |

## shop_seller

Dossier: [`evidence/features/shop_seller.md`](../discovery/evidence/features/shop_seller.md)

| Feature | Classification (dossier) | Calls | SHAPE | SEMANTICS | PARTIAL | MISSING | WEB_ONLY | other | Verdict |
|---|---|---|---|---|---|---|---|---|---|
| vendor_directory_top_new_all_sellers | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA, SECURITY_SENSITIVE | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| more_stores_strip_and_list | EXISTING_UNVERIFIED, PARTIAL, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| seller_shop_page | EXISTING_UNVERIFIED, PARTIAL, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| shop_availability_vacation_temporary_close | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| seller_wise_coupons_carousel | EXISTING_UNVERIFIED, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 0 | 1 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| seller_wise_categories_brands_filters | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 4 | 0 | 1 | 0 | 2 | 1 | 0 | PARTIAL (some calls have no equivalent) |
| seller_wise_product_listings | PARTIAL, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 1 | 0 | 0 | 1 | ADAPTER NEEDED (equivalent exists, differs) |
| per_shop_clearance_sale | EXISTING_UNVERIFIED, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 2 | 0 | 0 | 0 | 2 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| shop_chat_entry | EXISTING_UNVERIFIED, BROKEN, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
| product_details_seller_card_data | EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| shop_again_from_recent_store | PARTIAL, EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, AWAITING_STORE_SYRIA | 1 | 0 | 0 | 0 | 1 | 0 | 0 | AWAITING_STORE_SYRIA (no API equivalent) |
| shop_orphans_and_scaffolding | PARTIAL, OBSOLETE_WITH_EVIDENCE | 0 | 0 | 0 | 0 | 0 | 0 | 0 | LOCAL / no backend call |
