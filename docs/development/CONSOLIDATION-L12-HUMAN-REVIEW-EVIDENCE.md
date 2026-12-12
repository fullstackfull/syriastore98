# L12 Consolidation — human-review evidence pack (for the mandatory gates)

**Branch:** `claude/mp-consolidated-l12-...` (head after census fixes `d3f45c5174`) = Laravel 12 +
wave-1 (#145) + wave-2 (#147) + wave-3 (#148/#149/#150/#151) + wave-4/5 (#152, incl. the VIP
reissue guard) + PRD-002 + PRICE-002 (incl. all review fixes). This pack is **evidence for the two
human gates on the merge to `main`. It is not an attestation; an engineering agent cannot sign
either gate.** A human must review and add the standalone PR-body line `SECURITY-DIFF-REVIEW:
completed`, and a human must perform the independent financial review (especially the payment rails).

## Verification state at the time of writing
- **Unit suite on the L12 tree: 10203 passed / 1 pre-existing skip / 0 failed** (re-measured; a
  merge-collision fatal and 9 census ratchets were found and fixed during consolidated verification).
- **Feature suite on the L12 tree: 21636 passed, 1 failed** — the single failure was
  `DeliveredScreenReachabilityTest` flagging PRICE-002's `price-lists.index` merchant screen as
  having no navigation entry; fixed (a `CompanyMenuListener` entry, commit `72e93a1b3`) and
  re-verified green (reachability + the four navigation censuses, 25 tests). So the tree is
  effectively 21637 / 0 on Feature. The junit/teamcity logs are written for the known-outcomes gate,
  which CI re-runs authoritatively on the integration PR.
- **Advisory gate:** green on the L12 lock (the whole point of consolidating onto L12).
- Repo B (Flutter admin) already merged to main (Phase 01-06 integration + architecture graph).

## SECURITY gate — the app/ surfaces a human must review
Independent `tenant-authz-reviewer` / 8-shape checks were run per lane (engineering review, not the
human sign-off). Summary of what changed and the engineering verdict:

| Area | Files | Engineering verdict (needs human confirmation) |
|---|---|---|
| PRICE-002 pricing | `app/Support/Commerce/{PriceListReader,PriceListDirectory,PriceListRate}.php`, `app/Support/Database/PriceListSchema.php`, `app/Http/Controllers/PriceListController.php`, edits to `Product::ProductPrice`, `DiscountStackPolicy`, `WholesaleLinePrice`, `PriceExplanation`, `routes/web.php`, `app/Helper/helper.php` (POS) | Independent security review: **CLEAN** (6 concerns line-traced certain). Explicit `store_id` on every query; `Product`/`Category` unscoped so no reliance on a global scope; customer-group resolved from `auth('customers')` only (merchant/driver/guest priced store-wide, cannot obtain a segment price); GAP-341 closure on the group OR; operator→owner→`isAbleTo('Manage Product')` gate; migration dev/test prod-inert (no production execution). |
| MKT-005 loyalty | `app/Support/Segments/SegmentDefinition.php` (`applySpend`) | Reissue double-count guard (`Order::withoutReissues`), double store-scoped, bound currency, no request input. |
| INV-006 | `SaleAvailability`, cart readers, order/packing views | Display-only promised date; no new field/rule; frozen into `product_json`. |
| SUPPORT-004 / ADM-001 | `config/support_access.php`, `SupportAccessEnforcement`, operator dashboard | Enforcement env-aware, **inert in production**; no production migration. |
| Payments (#150) | midtrans refund rail | Mirrors 5 existing rails; inert until configured; **see financial gate**. |

**What the security human must confirm:** that the consolidated app/ diff introduces no cross-tenant
read/write, no auth/role escalation, no new unauthenticated surface, and no secret handling — then
add `SECURITY-DIFF-REVIEW: completed` to the PR body.

## FINANCIAL gate — the money paths a human must independently review
Independent financial-logic engineering review of PRICE-002 ran (no critical defect on the storefront
path; all 8 charge-correctness modes cleared) and its MEDIUM/LOW findings were fixed (POS cross-path
bypass closed; 2-dp rounding; SEO offer price; honest no-op flash). Still requires the human review:
- **PRICE-002 charge path:** a configured price list REPLACES the base price + both product discounts
  (deterministic stacking, J18/GAP-347), wins over the wholesale tier, most-specific-wins
  (segment > store-wide); **legacy charge is byte-for-byte unchanged when no list is configured**;
  server-authoritative (recomputed at checkout, frozen into `orders.product_json`); verified on real
  MariaDB (`verify-price002-migration-on-mysql`, 9 checks). INFO: under the legacy STACK_ALL regime a
  coupon still stacks on a list-priced line (the owner-ratified default, unchanged).
- **#150 midtrans refund rail:** go-live is owner decision J261; rail inert until configured.
- **MKT-005 VIP spend tier:** per-currency, off-by-default; now excludes reissued orders.

**What the financial human must confirm:** that the pricing engine, the refund rail, and the loyalty
spend arithmetic are correct for real money, and record the independent financial review.

## Boundaries held
No production deployment or migration; no fabricated approval; no self-attestation of either gate;
vendored WorkDo boundaries and incident #120 untouched.
