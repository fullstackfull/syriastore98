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
- Laravel: `fullstackfull/syriastore98` · `claude/affectionate-mendel-298yrd` · PR #144 → `main`
  (current head — see the PR; a docs/dependency commit will be ahead of any SHA quoted here).
- Flutter admin app: `fullstackfull/StoreSyria_app98` · PR #11 → `main`.
- No production access, migration, deployment or credential rotation was performed or is authorised.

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
- [ ] **Pricing-engine identity** (`J17`/`J18`, `PRICE-002`, `GAP-346`/`GAP-347`). Two pricing engines
      exist and which one charges is decided by an unrelated module's activation; `PRICE-001/003/007`
      are recorded as breached. Tier pricing (`PRICE-002`) is absent on an engine whose identity is
      itself unresolved — an owner decision, not an engineering gap.
- [ ] **`orders.coupon_price` representation** (`GAP-1401`). Records the coupon's configured number
      even when the server subtracted nothing — a displayed-semantics / API-compat question (owner).
- [ ] **SaaS revenue figures** (`ANA-008`, `J48`/F257). Popular Plan / Popular Coupon ranking rules
      and MRR/ARR definitions are documented (`docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md`
      §17/§18); confirm the
      settled-status vocabulary (`SaasRevenueFigures::SETTLED_PLAN_STATUSES`) matches your intent.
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
```
FINANCIAL-REVIEW:
reviewer:
date:
candidate (Laravel):   fullstackfull/syriastore98@<current head of PR #144>
candidate (Flutter):   fullstackfull/StoreSyria_app98@<current head of PR #11>
money owner-decisions acknowledged (§3/§4):
```
