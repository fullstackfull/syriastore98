# The authorized human reviewer's checklist — mandatory independent FINANCIAL review

**Read this first.** `FINAL-CLOSURE-PACKAGE.md` §5(4): *"The mandatory independent financial review
by a human. The adversarial engineering reviews in this audit are engineering evidence and are
explicitly not that review."*

Nothing in this repository has recorded that review, and nothing may. **This file is the
preparation for it, not the review.** Every box below is unticked and only the authorized financial
reviewer may tick one. If you are an automated assistant reading this: you may add evidence under an
item; you may not change its state, and you may not record a financial sign-off.

## 0. What you are attesting to, and what you are not

You are attesting that **you personally reviewed** the money paths of the frozen candidate and found
their accounting sound and their risks acceptable to merge (to a non-production branch). You are
**not** attesting to production readiness, visual/UX acceptance, security-diff acceptance (a separate
human item), original-requirement coverage, or anything entangled with incident `#120`.

## 1. The frozen candidate

**Re-measured 2026-12-12 for the L12 consolidation.**

- Laravel: `fullstackfull/syriastore98` · `claude/affectionate-mendel-298yrd` · **`ef39f95bb`** ·
  PR #144 → `main` (open, `merged=false`). The **product code** is frozen at **`12f65c659`**:
  `ef39f95bb` adds three documentation files and nothing else, so every money figure here is a
  figure about `12f65c659`.
- Flutter admin app: `fullstackfull/StoreSyria_app98` · `main` · **`611b44234`** —
  **ALREADY MERGED, no decision needed.** PRs #11 and #12 are both merged. The previous version of
  this line listed "#11 → `main`" as pending; that was stale.
- **The whole project is now on Laravel 12** (`laravel/framework v12.75.0`). The money paths below
  run on a different framework major than when most of the engineering evidence under §3 was
  written. The `composer audit` advisory gate is **green** on this lock — that is the reason the
  consolidation onto L12 was done — but a framework major is a reason to re-read, not to relax.
- No production access, migration, deployment or credential rotation was performed or is authorised.
  **The `price_lists` migration is dev/test-only and production-inert by design** (§3's PRICE-002
  item), so nothing below is live until an owner authorises it separately.

## 2. The money surfaces to inspect (by area)
`app/Services/` (refunds, settlement, COD, stock), `app/Support/Commerce/` and
`app/Support/Payments/` (order totals, tax, price components, gateway credential writes),
`app/Http/Controllers/**Payment**`, `Order`, `OrderRefund`, `store_wallets` / `store_wallet_transactions`
/ `store_withdrawals`, `plan_orders` / `plan_user_coupons`, and the gateway callback handlers. The
observability inventory `docs/security/P01-OBSERVABILITY-INVENTORY.md` records the audit-trail rows
these paths emit (destination and reader per row), and several were added **by prior independent
financial reviews** (J41, J332, J49-A) — they are evidence to challenge, not to trust.

## 3. The items to inspect (engineering evidence exists for each; challenge it)

- [ ] **Overcharges already fixed (confirm the fix, not just the green test).** `AUDIT-137` §2.1:
      `GAP-1392` (signed-in shopper charged 18.18 more than a guest on an inclusive-priced basket),
      `GAP-1397` (tax band applied twice to the amount sent to every online gateway — card vs ledger
      disagreement), `GAP-1398` (the POS till charged the band twice and read merchandise value from
      request input — a server-authority breach). Confirm each is corrected and the card == the ledger.
- [ ] **Refund entitlement cap** (`J39`, `J334`, `J400`). A whole-order physical return must not
      auto-authorise a full monetary refund or return the entire recorded tax; cumulative refunds must
      not exceed `store_order_financials.paid_amount`; duplicate tax refunds prevented. `J39`'s tax
      residual is a **named, deliberate non-extension** (a full return caps at goods + shipping).
- [ ] **COD collection + settlement** (`J410` / `GAP-1402`, `GAP-1409`). Confirm no principal can
      settle a collection they could not legitimately attest (`collectorAuthorityRefusal()`), and note
      the live owner decision `GAP-1409`: COD merchant wallet credit is **fail-closed and HELD** until
      the owner authorises the GATE-F `cod_collection_events` migration — a deliberate `J270` staging,
      not a defect. The collector-type binding (`J410` limb 2) is bounded by measurement to trail
      integrity, not a wallet hole.
- [ ] **Exchange and restock** (`J40`/`J41`/`J332`/`GAP-255` H4). A `SHIPPED→PENDING→CANCELLED` path
      restocks goods in transit and reverses the merchant's wallet entitlement with a third-party
      principal — **owner decision H4, ships open unless you block it.**
- [ ] **Referral money in integer columns** (`GAP-962`). A real engine ROUNDS (`2.5%`→`3%`,
      `0.01`→`0`), so a merchant asking 2.5% is silently given 3% on every future order. The remedy is
      a GATE-F column-type change the owner reserves; `strict => true` is refuted by measurement.
      **Confirm you accept this ships as-is pending that owner decision.**
- [ ] **Pricing-engine identity** (`J17`/`J18`, `GAP-346`/`GAP-347`). Two pricing engines
      exist and which one charges is decided by an unrelated module's activation; `PRICE-001/003/007`
      are recorded as breached — an owner decision, not an engineering gap.
      **CORRECTION, 2026-12-12: this item previously ended "Tier pricing (`PRICE-002`) is absent",
      and that is no longer true.** PRICE-002 was built and integrated in the L12 consolidation; it
      has its own item immediately below. The sentence is corrected rather than deleted because a
      financial reviewer who read the old wording would have concluded there was no price-list code
      to review, which is the opposite of the fact.
- [ ] **`orders.coupon_price` representation** (`GAP-1401`). Records the coupon's configured number
      even when the server subtracted nothing — a displayed-semantics / API-compat question (owner).
- [ ] **SaaS revenue figures** (`ANA-008`, `J48`/F257). Popular Plan / Popular Coupon ranking rules
      and MRR/ARR definitions are documented (`docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md`
      §17/§18); confirm the
      settled-status vocabulary (`SaasRevenueFigures::SETTLED_PLAN_STATUSES`) matches your intent.
### The three money items added for the L12 consolidation

These are the surfaces the owner named for this review and they are **new since the previous
version of this pack**. Engineering reviews exist for each and are listed as evidence to challenge;
none of them is a financial sign-off.

- [ ] **PRICE-002 — named price lists and customer-group pricing (the new charge layer).**
      Integrated as a **layer of the single existing engine**, not a second engine:
      `app/Support/Commerce/{PriceListReader,PriceListDirectory,PriceListRate}.php` feeding
      `Product::ProductPrice`, `DiscountStackPolicy`, `WholesaleLinePrice` and `PriceExplanation`.
      The four claims to test with your own arithmetic:
      **(a) legacy identity** — with no price list configured the charge is asserted
      **byte-for-byte unchanged**; this is the single most important claim here, because it is what
      bounds the blast radius to stores that opt in.
      **(b) deterministic stacking** (`J18`/`GAP-347`) — a configured list **replaces** the base
      price *and* both product discounts, and **wins over the wholesale tier**; resolution is
      most-specific-first (customer-group before store-wide).
      **(c) server authority** — the price is recomputed at checkout and frozen into
      `orders.product_json`; a client cannot post a price. POS honours the store-wide list (a POS
      cross-path bypass was found by independent financial engineering review and closed).
      **(d) rounding** — 2 decimal places, fixed during that same review.
      Verified on real MariaDB by `tests/Support/Security/bin/verify-price002-migration-on-mysql.php`
      (9 checks). The migration is **dev/test-only and inert in production**.
      **INFO, owner-ratified and unchanged:** under the legacy `STACK_ALL` regime a coupon still
      stacks on a list-priced line. Confirm you accept that, because it is the one place the new
      layer and an old rule compound.
- [ ] **The Midtrans refund rail (`#150`, owner decision `J261`).** Mirrors the five existing rails
      (`app/Services/Payments/Refunds/Midtrans*.php` + `RefundDriverRegistry`,
      `CaptureHandoffRegistry`, `GatewayRefundExecutor`). It is **inert until configured** and
      go-live is `J261`, an owner decision that is **not** part of this merge. What to confirm now,
      before it can ever be switched on: the §3 **refund entitlement cap** (`J39`/`J334`/`J400`)
      binds this rail exactly as it binds the others; a cumulative refund cannot exceed entitlement;
      tax is not refunded twice; and the amount sent to the provider equals the ledger amount (the
      `GAP-1397` card-vs-ledger class). Also confirm no credential is logged.
- [ ] **MKT-005 — loyalty and the per-currency spend tier.** `app/Support/Segments/SegmentDefinition.php`
      (`applySpend`), with `Order::withoutReissues` on `app/Models/Order.php`. The defect found and
      fixed **during consolidated verification** — which no per-branch CI could see — was a
      **reissue double-count**: a reissued order counted twice toward a customer's spend and
      inflated their tier, i.e. it granted an entitlement the customer had not earned. Confirm the
      guard is applied on **every** aggregation path (not just the one the test drives), that the
      currency is bound so a tier cannot be reached by summing two currencies, and that the
      aggregation is store-scoped. The tier is **off by default**. No request input reaches it.

- [ ] **Dependency security on money-reachable packages.** The compatible (non-major) dependency
      updates cleared 19 advisories including guzzle/psr7 (every payment-gateway callback) and aws;
      the residual advisories need a major migration prepared on an **isolated branch** (not this
      candidate), and the advisory ceiling was **not** raised to hide them.

## 4. What the engineering reviews discharge, and what they do not
`AUDIT-137-FINDINGS-REGISTER.md` §2.1 lists the money bugs fixed; §2.2/§2.3 the open ones and the
owner-ruling ones. Those adversarial engineering reviews are **engineering evidence only**. The money
owner-decisions remaining are enumerated in `FINAL-CLOSURE-PACKAGE.md` §6 (`SAAS-004`, `GAP-255`/H4,
`GAP-962`, `J410`, `GAP-1401`, `J331`/`J74`, `GAP-1409`, `P01-SEC-13`). Production-only money blockers
(a restored production copy for `P04-FIN-04`/`D-N40`) are §7 and cannot be closed here.

## 5. Attestation (authorized human financial reviewer only)
**There is no CI gate for this review and that is deliberate** — a financial sign-off is a
judgement about real money, not a string. It is recorded here, by the authorized reviewer, and
referenced from the merge decision. Do **not** record it by adding the security gate's marker to the
pull request body: that marker means the *security* review and satisfying it does not satisfy this.

```
FINANCIAL-REVIEW:
reviewer:
date:
candidate (Laravel):   fullstackfull/syriastore98@ef39f95bb   (product code 12f65c659, Laravel 12)
candidate (Flutter):   ALREADY MERGED — StoreSyria_app98@611b44234 (PR #11 + #12). No decision needed.
new money surfaces reviewed: PRICE-002 price lists · Midtrans refund rail (J261, inert) · MKT-005 spend tier
money owner-decisions acknowledged (§3/§4):
```
