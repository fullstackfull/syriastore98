# AB-08 — Customer-app ↔ Store Syria customer-API compatibility matrix (measurement)

**Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04. Measured 2026-12-21.**
Repos: customer template `fullstackfull/app-unlock` (HEAD at measurement), backend `fullstackfull/syriastore98` `main`.

This is the AB-08 **measurement** (re-measure the customer-API call matrix vs current `main`). The AB-08/AB-09
**implementation** (building the customer commerce API and the mobile journeys) is **OWNER-GATED** — see
§4. Nothing here changes code; it is evidence for an owner architectural decision.

---

## 1. Headline

The White-Label customer template (`app-unlock`) calls a **6amMart/6valley-style `/api/v1/…` customer
commerce API**. The current Store Syria backend (`syriastore98` `main`) serves **none of it**.

| Measurement | Value | How |
|---|---|---|
| Distinct `/api/v1/…` endpoints the customer app references | **171** | `grep -rhoE "/api/v1/[^'\"]+" app-unlock/lib \| sort -u \| wc -l` |
| Endpoint-bearing string constants in the app | 185 | `grep` over `lib/` for `static const String … = '/…'` |
| Primary registry | `lib/core/network/legacy_endpoints.dart` (111 constants) + feature-local constants | — |
| `/api/v1` routes in `syriastore98` `main` `routes/api.php` | **0** | `grep -rcE "api/v1\|v1/" routes/api.php` |

**So the current compatibility is 0 of 171 (0%).** The prior "167-call" figure in the amendment is of the
same order; re-measurement puts it at **171** at this HEAD. The number is indicative and nothing asserts
it — re-measure rather than quoting.

Store Syria's actual API surface is different in both shape and versioning: `api/admin/…` (the merchant
admin/Flutter app) and `api/{slug}/…` (the WorkDo storefront, which CLAUDE.md §1 records "no client
calls"). There is **no `/api/v1/` customer API** and no customer mobile API layer to adapt to.

---

## 2. The customer app's API surface, by domain

171 endpoints across ~30 top-level domains (occurrence counts by first path segment):

| Domain | ~count | Examples |
|---|---|---|
| `customer/*` | 51 | address, wishlist, order list, wallet, loyalty, account |
| `products/*` | 32 | details, search, related, reviews, stock |
| `auth/*` | 22 | register, login, check-phone, verify-otp, social-customer-login, reset-password |
| `seller/*` | 8 | shop pages, seller products |
| `cart/*` | 8 | add, update, remove, select-cart-items, get-merge-guest-cart |
| `theme/*` | 6 | storefront theme/config for the app |
| `categories/*` | 6 | list, products, page-header |
| `mapapi/*` | 5 | geocode / places (Google-maps-style) |
| `order/*`, `edit-order/*` | 8 | place, track, cancel, re-order, edit |
| `shipping-method/*` | 4 | list, select |
| `brands/*`, `flash-deals/*`, `coupon(s)/*`, `deals/*`, `dealsoftheday/*` | ~15 | merchandising |
| `config`, `banners`, `business-pages`, `notifications`, `digital-payment`, `cash`, `add-to-fund`, `contact-us`, `analytics/events`, `app-health`, `get-guest-id`, `attributes`, `deep-link` | ~16 | config, payments, misc |

The shapes (`guest_id`, `shop_slug`, `/auth/check-phone`, `digital-payment`, `add-to-fund` wallet,
`select-cart-items`) are characteristic of the 6amMart/6valley commerce platform the template was forked
from — not of WorkDo eCommerceGo, which backs Store Syria.

---

## 3. What this means for Track B

The amendment's AB-08 intent was *"adapters behind existing Flutter interfaces (no parallel engines)."*
The measurement shows the premise does not hold as stated: **there is no existing Store Syria customer
API to put adapters in front of.** Delivering the customer commerce app requires one of two owner-level
architectural choices, both large and both outside autonomous scope:

- **(a) Build a `/api/v1/` customer commerce API** on Store Syria that satisfies the 171-endpoint
  contract (auth, cart, checkout, orders, payments, wallet, coupons, loyalty, shipping). This introduces
  new order/cart/checkout/payment/wallet **financial semantics** and a **public API** surface.
- **(b) Rewrite the customer app's data layer** to speak Store Syria's existing `api/{slug}/…` storefront
  API, and build whatever that storefront API still lacks for a native app (auth tokens, cart, checkout,
  push, wallet).

Either path is a commerce-engine and public-API undertaking. The WorkDo storefront `api/{slug}` surface
is also recorded as unexercised by any client, so its fitness for a mobile client is itself unverified.

---

## 4. Gating determination (why AB-08/09 implementation is NOT autonomously executed)

The governing Phase-02 rules authorise implementation of approved functionality **but still escalate**:
*"material changes to prices/payments/stock/business rules or public API compatibility"* and *"Introduce
NO new financial semantics … or unauthorised … product decision."* Building the customer commerce API (or
re-platforming the app's data layer) would:

- introduce **new financial semantics** (cart totals, checkout, order placement, COD/digital payment,
  wallet top-up — `cash`, `digital-payment`, `add-to-fund`);
- define a **new public API** contract (versioned `/api/v1/`), which the rules call out explicitly;
- make an **architecture decision** (a vs b) that the plan assumed away ("adapters … no parallel
  engines") but the measurement refutes.

**Therefore AB-08 (implementation) and AB-09 (customer journeys) are isolated as owner-gated (Wave 10).**
The measurement above is the independent, non-gated deliverable. Track B readiness is reported **separately
from Track A** and the two are never equated: **Track A (the generation service) is engineering-complete;
Track B (customer commerce integration) is blocked on an owner architecture + commercial decision and the
establishment of the customer-API contract.**

---

## 5. Reproduce

```bash
# customer-app endpoint inventory
grep -rhoE "/api/v1/[^'\"]+" app-unlock/lib | sort -u | wc -l          # 171
grep -cE "static const String .* = " app-unlock/lib/core/network/legacy_endpoints.dart   # 111

# backend coverage
grep -rcE "api/v1|v1/" syriastore98/routes/api.php                      # 0
```

Nothing asserts these figures; re-measure at the current HEADs rather than trusting this file.
