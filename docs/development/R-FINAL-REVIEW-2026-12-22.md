# Final deep engineering review, adversarial audit & integration — R01–R12 (2026-12-22)

Owner directive: comprehensive final engineering + product review across the Store Syria ecosystem
(syriastore98 / StoreSyria_app98 / app-unlock), discover and FIX real defects, integrate completed
work. This document is the evidence record; it does not itself make a merge or release decision.

**Boundaries honoured:** no APP_KEY rotation, no incident #120 material, no history rewrite, no
production, no live financial transactions, no commercial activation/redistribution. Mandatory
human gates (H1 security, H2 financial) are NOT self-attested; blocked merges stay PR-ready.

## Integration performed (R11 foundation)
The Phase 07 App Builder + api/v1 work (`claude/phase07-app-builder`, 50 commits) and the Master
Plan line (`claude/focused-shannon-23zfkl`: MP verify sweep, Lynomia kill-switch fix, owner
decisions) were divergent off shared base `e6c1ae744`. Merged **non-destructively** (merge commit
`8505fd0e0`) after `git merge-tree` reported **zero conflicts** and `composer.lock` identical. The
integrated tree carries both; `php artisan` boots (Laravel 12.75); governance+appstudio+tenancy
units 320 passed. No history rewritten; nothing merged to `main`.

## Independent review workstreams (R02/R03/R04/R08) — four parallel agents

### R03 — adversarial tenancy / authorization (api/v1, App Studio, Lynomia): **CLEAN**
No new exploitable cross-tenant/authz defect. Verified: v1 store-from-slug + customer-from-principal
(`V1StoreContext`/`V1CustomerAuth`/`StorefrontCustomerResolver`, the `custom.auth` trap closed);
App Studio store-from-principal (`AdminApiStore::forPrincipal`, self-demotion-hardened via
`merchantTenantRoot`), no IDOR on export/project/draft/asset ids, download gated OFF by default +
hash-verified; Lynomia `EnsureStoreOwnsLink` + the kill-switch guard. One **pre-existing, not
introduced** latent note recorded: `StorefrontCustomerResolver` treats a Customer with
`store_id IS NULL` as valid for any store; documented that no first-party insert produces such a row
— flagged for the import-path watch, not a new finding.

### R04 — financial / commerce correctness: money paths well-hardened
Verified correct: `OrderTotalReconciler` (integer-minor-unit, rejects unrepresentable),
`ProductStockService` (cache-flushing `Model::query()` writes + atomic oversell gate),
`CouponRedemptionGuard` (locking reads matching the REPEATABLE-READ hazard), reward-point discount,
server-derived gateway charge amount, dup-submit guards. Findings:
- **F1 — POS `store()` does not clamp the cashier discount to the subtotal** → an inflated
  `product_price` is recorded on an over-discount (`PosController` :370/:629/:631/:676). **Disposition:
  H2-deferred, not autonomously fixed.** The in-code comment at :624-630 already records that
  clamping "changes what the till accepts at the counter" and defers it to the independent financial
  review. Clamping is an owner/H2 decision; recorded, not changed.
- **F2 — `ordersave()` lacks the `warnIfInconsistent` reconciler self-check `place_order()` has**
  (observability parity, warn-only). **Disposition: recorded; low value, no wrong output.** Owed as
  a parity follow-up.

### R02 — dead code / duplicate logic / hard-coded assumptions
- **Stripe 3-decimal minor-unit ×100 undercharge** → **FIXED** (see below).
- Asia/Kolkata timezone set process-globally (`Product.php`, `ProductVariant.php`, `helper.php`):
  the in-code comment records it as **deliberately preserved as its own future change** — a tracked
  deferral, not changed here.
- `created_by => 1`, `plan_id => '1'`, USD fallback duplication: known/compensated (UserPolicy fails
  closed on `created_by=1`; USD canonical in StoreWalletProvisioning). Recorded, not changed.
- Dead imports (`OrderCouponDetail` in ReportController:7, `CheckAbilities` in api.php:11) and four
  identical-middleware duplicate route registrations: harmless; recorded. No genuine
  silent-middleware-drop hazard found (negative result).

### R08 — api/v1 ↔ app-unlock adapter compatibility
- **#1 — COD checkout 500** (`place_order` read missing billing keys unconditionally) → **FIXED**
  (see below).
- **#2 — customer order-cancel can never succeed**: the v1 `orders/cancel` route →
  `DashboardController::orderCancel` → `resolveChangeableOrder` has no customer-ownership limb (only
  delivery-boy / operator / merchant), so a customer cancelling their own pending order always gets
  "Order not found." **Disposition: confirmed broken approved-scope feature (AB-09 cancel); recorded
  as GAP-V1-10, backend fix owed** (add a customer-ownership limb for the v1 route, with a
  tenant-authz review + test). Not yet fixed.
- #3 phone-login UX, #4 coupon `code` vs `coupon_code` key (adapter falls back; cosmetic), #5
  `company_phone` → "null" string (cosmetic): recorded, not changed.

## Defects FIXED this session (REPRODUCE → FIX → TEST → REVIEW → COMMIT)

| # | Defect | Fix | Evidence | Commit |
|---|---|---|---|---|
| 1 | Lynomia kill switch did not inert the merchant proxy path for a stale link | fail-closed guard in `ProxiesToLynomia::proxy()` | `LynomiaCampaignInertWhileDisabledTest` 3/9 bite-checked; tenant-authz CLEAN; Feature/{Lynomia,Marketing} 1,853/0 | `06bc22237` |
| 2 | Stripe 3-decimal currencies undercharged 10× (×100 not ×1000) | `StripeMinorUnits` helper, line-neutral call-site edits | `StripeMinorUnitsTest` 6/21 bite-checked; Governance+Money 252 passed | `582cb9bbd` |
| 3 | `place_order` 500 + orphan order on a partial v1 billing_info | defensive `?? ''` on 8 billing reads (mirrors `ordersave`) | v1 suite + storefront place_order test 83/0 non-regression; partial-billing e2e test owed | `8acb6723f` |

All three are first-party, introduce no new financial semantics, and are line-neutral where they
touch heavily-cited files. Financial-adjacent changes (2, and the money surface generally) remain
subject to the H2 human review before any release.

## Recorded, owner/human-gated or deferred (NOT self-executed)
POS discount clamp (H2); customer order-cancel limb GAP-V1-10 (owed backend fix); `ordersave`
reconciler parity (owed); timezone global-set (tracked separate change); null-`store_id` customer
(import-path watch); APP_KEY rotation / incident #120 / live payments / commercial activation /
#144→main merge — all remain the owner's.
