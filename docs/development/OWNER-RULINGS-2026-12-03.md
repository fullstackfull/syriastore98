# Owner rulings — 2026-12-03

**What this is.** The owner's rulings of 2026-12-03 on the twenty decisions put to them that day,
plus six standing instructions. **This is a decision record, not a findings document.** It states
what was decided and what engineering must build. It deliberately carries **no reachability recipe,
no exploitation mechanics and no measured bypass detail** — see §0.

**Authority.** `OWNER-DECISION-PACKAGE.md` remains the authoritative register of the *questions*.
This file is the authoritative record of the *answers*. The original Master Product Plan and the
approved amendments remain binding; none of these rulings reduces approved scope.

**Scope of every ruling below: DEVELOPMENT AND TEST IMPLEMENTATION ONLY.** No production access, no
production migration, no production deployment, no credential rotation, no merge into `main`, and
the exposed production dump of incident #120 is not to be opened.

---

## 0. Five rulings are deliberately NOT in this file

**Both repositories are public** — measured 2026-12-03, `"visibility": "public"` for each.

Five of the twenty rulings answer questions about **unremediated** authorization, input-handling and
financial-record-protection defects. The project's own publication rule, recorded on `GAP-390`, is
**publish a finding with its fix**, and the `P05-09` inventory keeps its findings *"deliberately
undescribed until fixed"*. A ruling on such a question cannot be stated without stating what is
currently wrong, and five of them in one list is a far better reading order for an attacker than the
same facts scattered through a 657 KB register.

**So they are recorded confidentially and are NOT reproduced here**, by id only: `J410`, `J430`,
`J431`, `J440`. The engineering lanes that implement them hold the full ruling directly. Each will be
published **with its fix**, which is when publishing it stops being a disclosure. Nothing has been
renamed, encoded or moved to get it past a classifier — it is simply not here.

**`J334` WAS THE FIFTH AND IS NOW PUBLISHED, which is this mechanism working rather than an
exception to it.** It was withheld on 2026-12-03 while the financial-record-protection defect it
answers was unremediated; the remediation landed the same day, so the condition stated here — *with
its fix* — is met, and the ruling is in §5 in full. **The withheld list is therefore four**, and a
reader comparing this paragraph against the commit that created this file, which says five, is
looking at the right thing: the count falls as each fix ships, so follow the ids and not the number.

The rulings below invent no exploitation detail and are published in full.

---

## 1. `S21.4` / `GAP-143` — tax correction · **APPROVED**

| | ruling |
|---|---|
| **Q1 charge** | **APPROVED.** Correct the duplicated and compounded tax calculation across **every** affected checkout path. The exclusive-tax fixture must charge **245.00**, not 267.00; the inclusive-tax fixture **225.00**, not 243.18. |
| **Q2 columns** | **`net_base` APPROVED** as the canonical financial representation **for newly calculated orders**: `product_price` = net merchandise value before separately recorded tax · `tax_price` = the applicable tax · `delivery_price` = shipping · `coupon_price` = the recorded discount, consistent with the approved existing contract · **`final_price` must reconcile against the correctly defined components.** |
| **Q3 jurisdiction** | **Jurisdiction restrictions determine applicable taxation, not merely whether a second amount is added.** Implement jurisdiction-aware pricing and tax calculation. Preserve explicit inclusive-price behaviour. **Do not invent statutory tax obligations** — where the actual legal requirement is unknown, **isolate that configuration decision** rather than choosing one. |
| **Q4 further findings** | **APPROVED.** Record and fix the additional distinct findings **independently**, including the shipping-enabled order-creation failure and the jurisdiction inconsistencies. **Do not absorb unrelated defects into a single closed row.** |

**Binding constraints on the implementation**
- **Do not assume existing historical rows already follow the `net_base` representation.**
- Handle tax-inclusive merchandise by **extracting its contained tax correctly without charging it
  again.** Preserve the customer-facing meaning of inclusive and exclusive prices.
- **Shipping must not become newly taxable through this repair.**
- Update all affected consumers, **including the identified 37 call sites where applicable.**
- **Do not silently change displayed price semantics and do not break existing API compatibility** —
  the shipped Flutter client and Lynomia Chat read these contracts.

**Historical orders.** **Do not rewrite historical financial records, captured amounts, VAT
disclosures or refunds automatically.** Prepare a **read-only impact assessment** and a **separately
authorized remediation proposal**. **No retrospective refunds and no production data changes are
authorized.**

**Gate: mandatory independent financial AND security review before integration.**

## 2. `J18` — discount evaluation

Implement **deterministic, explainable** discount evaluation **through the existing pricing
architecture**. **No parallel pricing engine.**

- Use the **actual configured product price**.
- Explicit **eligibility, compatibility, priority and stacking** rules.
- **Do not stack mutually exclusive promotions.** Allow stacking **only** where explicitly
  authorized by merchant configuration and the approved business rules.
- **Prevent duplicate application** of a discount.
- Preserve transparent pricing; **the payable amount cannot become negative.**
- Apply the **legally appropriate taxable basis after eligible discounts**. **Do not invent new tax
  policies.**
- **The same basket must produce the same financial result across every supported checkout and
  payment path.**
- **If a specific conflict between two existing approved discount rules remains unresolved, present
  that exact conflict** — do not reopen the entire pricing policy.
- **Complete `GAP-143` and `GAP-346` consistently.**

## 3. `J181` — optional spending limit · **option B APPROVED**

Blank or absent maximum spend means **no maximum**. **Zero must never mean unlimited.** A positive
value is the explicitly configured ceiling. Reject a nonsensical zero ceiling with a clear
**validation message** if appropriate. Make **client validation, server validation, persistence and
coupon eligibility consistent.** **Do not reinterpret historical values silently.**

## 4. `J180` — discount equal to minimum spend · **allow it**

Allow the configured discount to **equal** the minimum eligible spend. A valid **zero-payable**
checkout may be supported **only through the existing authorized financial rules.** Never produce
negative payable totals, fabricated payment captures, wallet credits, or unintended free shipping.
Keep **percentage and fixed** discounts correctly distinguished. **Complete together with `J181`.**

## 5. `J334` — refund-record protection · **option D APPROVED, with option A as the immediate floor**

**Withheld on 2026-12-03 under §0 and PUBLISHED HERE WITH ITS FIX**, which is the condition §0 set.
The implementation and its evidence are
`docs/development/phase-4/PHASE-04-J334-REFUND-RECORD-PROTECTION.md`.

**Prohibit ordinary deletion of financial refund records by merchants, staff AND platform
operators** — all three principals, and **there is no operator exemption here**. **Preserve the
original financial record and settlement history.** Provide a **restricted, audited correction
mechanism** that annotates or corrects through **explicit compensating events rather than deleting
evidence**. **Preserve permanent idempotency and duplicate-refund protection**, and **do not
introduce soft-delete or archive behaviour that removes records from the duplicate-payment check.**
**No automatic financial-record deletion** until a legally appropriate retention policy is explicitly
approved; **no historical deletion is authorized.** **Complete the immediate prohibition without
waiting for the final retention period.**

**STILL OPEN, AND NO DEFAULT HAS BEEN TAKEN: the retention period.** There is deliberately no
configured number, no expiry, no scheduled deletion and no command anywhere in the implementation, so
nothing can become policy by being the value somebody typed first. What a ruling on it would have to
settle is set out in §5 of the phase document above.

**Gate: a mandatory independent financial AND security review.** Not held.

## 6. `J370` — missing payment ledger · **preserve the conservative refusal**

Missing financial evidence is **unknown, not unlimited**. **Do not use a reconstructed order total
alone as proof that money was collected.** Provide an **explicit reconciliation path** for
legitimate cases. **Do not fabricate payment records.**

## 7. `J371` — shipping-refund policy · **confirm once**

**Require merchants to confirm their actual shipping-refund policy once.** Correct the misleading
labels in **Arabic and English**. **Do not assume old stored settings necessarily represent the
merchant's intention.** Preserve historical refunds; **do not retroactively alter completed
settlements.**

## 8. `J400` — settled-order recomputation · **APPROVED**

Exclude the appropriately flagged returned/refunded lines from the erroneous recomputation. Preserve
original order and settlement evidence. **Do not increase recorded revenue or COD collection
obligations because a refund occurred.** **Verify both return doors, the reporting consumers and COD
accounting.** **Gate: mandatory independent financial review.**

## 9. `J332` — exchange and refund consistency · **option B APPROVED**

Use the **same approved shipping-refund policy consistently** for equivalent refund and exchange
entitlements. Represent **original refundable credit, replacement purchase price and replacement
shipping independently.** **Prevent duplicate use of the original delivery charge.** No unapproved
historical credit adjustments. **Gate: independent financial review.**

## 10. `J330` — unsettled exchange · **option A, within the existing explicit unsettled-record semantics**

An exchange request **may** be recorded while an approved settlement rail is unavailable. **Do not
represent the exchange as financially settled.** **Do not finalize irreversible fulfilment,
entitlement or inventory changes that depend on an unpaid difference.** Complete settlement **only**
through approved rails. **No fabricated collections, refunds or merchant credits.**

## 11. `J331` — legacy backorder data · **option B APPROVED in principle**

Authorize **completion, review and development/test verification** of the prepared backfill
migration.

- Produce a **deterministic classification and dry-run report.**
- **Preserve explicit existing merchant choices.**
- **Do not convert every unknown legacy value into permission to oversell.**
- Where historical intent **cannot** be established, require **merchant confirmation** or an
  **explicitly approved conservative compatibility rule.**
- Ensure the release sequence **does not unexpectedly disable valid existing products.**

**PRODUCTION BACKFILL EXECUTION IS NOT AUTHORIZED BY THIS RULING.** Prepare the production migration
**and rollback package** for separate approval.

## 12. `J380` — referral reward frequency · **once per eligible referred buyer**

Preserve the existing commercial policy. **Prevent self-referrals, duplicate reward claims and
cross-tenant attribution.** Preserve the approved reward eligibility and financial rules.

## 13. `J382` — reversed commission · **option A APPROVED**

**Do not re-grant a reversed commission merely because an order later receives another `Paid`
status.** Any legitimate new entitlement must arise from a **separately verified economic event.**
Preserve idempotency and auditability.

## 14. `J381` — partial-refund commission · **full reversal APPROVED**

**Do not introduce pro-rata commission arithmetic at this stage.** Make the rule **explicit and
auditable**. **Prevent repeated reversal.** No retrospective financial adjustments.

## 15. `J410` — COD evidence subject

**Ruled on 2026-12-03. Recorded confidentially — see §0.** The implementing lane holds the
ruling in full. It will be published with its fix.

## 16. `J430` — report authorization fallback

**Ruled on 2026-12-03. Recorded confidentially — see §0.** The implementing lane holds the
ruling in full. It will be published with its fix.

## 17. `J431` — named authorization rules

**Ruled on 2026-12-03. Recorded confidentially — see §0.** The implementing lane holds the
ruling in full. It will be published with its fix.

## 18. `J440` — legacy request stripping

**Ruled on 2026-12-03. Recorded confidentially — see §0.** The implementing lane holds the
ruling in full. It will be published with its fix.

## 19. `J420` — announcements · **pagination APPROVED**

Implement **pagination and accessible navigation** for announcement history. **Preserve existing
announcements.** Support an **explicit** archival or expiry mechanism **where configured**. **Do not
silently expire or delete historical notices. No automatic destructive retention policy.**

## 20. `J345` — release notes · **keep platform-wide for now**

Keep merchant-readable release notes platform-wide. Preserve targeted **maintenance-announcement**
functionality **separately**. **Do not automatically expose pilot membership or internal operator
records.** **This does not authorize removing any original approved requirement.**

## 21. `J346` — subscription entitlements · **option C APPROVED**

Provide accurate **plan entitlement and feature comparisons on the subscription screen**. Preserve
legitimate merchant upgrade journeys. **Do not disclose sensitive internal rollout or authorization
details through the availability screen.**

---

## 22. Older decisions and financial reviews

| | ruling |
|---|---|
| `J31` | **Already answered — Store Syria KYC cells only. DO NOT RE-ASK.** |
| `J44` | **Already answered — keep the five legal texts owed and BLOCK RELEASE until supplied.** |
| `J39` | **Complete the independent financial review already running. All four implemented limbs remain subject to its actual verdict. DO NOT convert an interrupted or absent review into acceptance.** |
| `GAP-390` | **Preserve it.** |
| `GAP-398` A/B, `J270` | **SUPERSEDED THE SAME DAY — BOTH ARE NOW RULED; see §27.1 and §27.2 below.** This row is the state as of the earlier 2026-12-03 message and is kept because it is why the questions were presented at all, not because it is current. It then read: *"Still require a ruling — presented 2026-12-03. `GAP-398`(A) and (B) each `Blocks: IMPLEMENTATION` and both behaviours are pinned in the suite meanwhile, so neither can move quietly. **`J270` must NOT be treated as answered** without its exact existing question and options; it `Blocks: NOTHING` — the COD workflow ships and enforces the approved minimum, and an answer only tightens it."* The caution was honoured: the ruling in §27.2 is quoted verbatim and the implementation reads it rather than paraphrasing it. |

**Standing:** continue unrelated programming; **do not reopen previously answered decisions.**

## 23. All original channel and product requirements remain in scope

**Earlier owner rulings are preserved and must be finished, not re-decided**, covering: central
catalogue governance · per-channel visibility and pricing · supported two-way synchronization ·
conflict detection · external order import and deduplication · flexible bundles · Arabic search and
dynamic filters · referrals and loyalty · multilingual SEO · supported gateway refunds · premium
accessibility · Laravel and Flutter parity.

**Do not treat earlier owner-approved scope as still undecided merely because the dispatch backlog
predates those approvals.** Verify the recorded rulings and **finish their implementation**.
**Do not silently limit channels to obligations 3, 4 and 5. Do not create parallel engines.**

> **Consequence for `P04-CH-01`, recorded because the backlog says otherwise.**
> `IMPLEMENTATION-BACKLOG-2026-12-02.md` Bucket 2 #11 dispatches **obligation 4 only** and reserves
> obligations 1 and 2 as the owner's. **This ruling supersedes that reservation**: per-channel
> visibility and pricing, two-way synchronization and conflict detection are **approved scope to
> finish.** The backlog row is stale, not wrong at the time it was written.

## 24. Implementation lanes, and dependency ownership

Continue the existing nine programming lanes and the independent financial review; complete their
actual approved implementation. Resolve **`P1-SEC-97`** and **`P1-SEC-98`** through the authorized
security workflow.

**Binding environment rules:**
- **Maintain separate worktrees and coordinated dependency ownership.**
- **Do not launch multiple competing Composer installations into shared directories.**
- **Preserve the committed dependency lockfiles.**
- **Use isolated or otherwise demonstrably safe dependencies, autoloading and mutable test caches.**
- **Do not modify dependencies through shared hardlinks.**
- **Do not claim Laravel test results until the environment is functional and the tests actually
  run.**
- **Preserve Flutter 3.47.7 and the existing analyzer ceiling.**

## 25. The sensitive-information classifier

- **The reported blocked push must not be bypassed.**
- **Do not assume the classifier is wrong merely because the commit contains no credentials.**
- **Review the proposed public material against the existing confidentiality and publication
  rules.**
- Publish authorized non-sensitive implementation and appropriate evidence; **keep unresolved
  sensitive findings confidential.**
- **Do not disguise, encode, rename or transfer restricted content to evade the classifier.**
- If an authorized deliverable **cannot** be published safely, **report its disposition** and
  preserve it through an explicitly authorized secure method.

## 26. Final execution sequence

All rulings authorize **development/test implementation only**. Continue maximum safe parallel
implementation; finish all actionable approved programming across the complete original Master
Product Plan and **both** repositories. Do not repeat general discovery. Do not spend credits
repeatedly recalculating governance statistics. Run **focused** tests and the mandatory independent
financial/security reviews **during** implementation. Complete all resulting approved changes
**before** the consolidated final verification. Then, in order:

1. Integrate all completed work.
2. Freeze the final candidate.
3. Run comprehensive Laravel, Flutter, MySQL/MariaDB, browser and CI verification.
4. Complete the existing **#137** final audit.
5. Fix confirmed defects.
6. Re-verify the final candidate.
7. Prepare genuine project-wide closure and merge readiness.

**Preserve actual implementation evidence, human acceptance requirements and production release
blockers. Do not silently reduce the original Master Plan scope to obtain closure.**

---

## 27. The FINAL DECISIONS of 2026-12-03 — the owner's second message that day

Sections 1–26 above record the owner's message *"STORE SYRIA — OWNER RULINGS AND FINAL PROGRAMMING
CONTINUATION"*. This section records the **separate, later** message *"STORE SYRIA — FINAL
DECISIONS, SAFE PRESERVATION AND PROJECT AUDIT"*, which carries the two rulings that message 2 had
deliberately held back (`J49` and `J270` were the two listed in §0 above as *"deliberately NOT in
this file"*). The numbering above is left untouched so that the record of each message stays the
record of that message.

### 27.1 `GAP-398` / `J49-A` — the refund tax of a partial payout · **RULED, AND IMPLEMENTED**

> *"A whole-order physical return does NOT automatically authorize a full monetary refund or the
> return of the entire recorded tax. Full tax completion must require a genuine full-refund
> entitlement under the approved refund policy. For partial monetary refunds: Do not automatically
> add the order's entire recorded tax. Calculate the applicable tax adjustment from the eligible
> refunded components and approved tax treatment. Distinguish the requested payout from the
> tax-exclusive refund basis. Preserve the original captured payment, currency, refund ceiling and
> prior settlement records. Prevent duplicate tax refunds. Prevent cumulative refunds exceeding the
> legitimate entitlement. Do not blindly introduce an unconditional goods-plus-shipping comparison
> where approved shipping deductions, discounts or inclusive taxes make that comparison incorrect.
> The regression case where a requested 1.00 payout becomes 21.00 solely because all goods were
> returned must be corrected. Preserve all valid full-refund cases. No retrospective financial
> adjustment is authorized. Mandatory independent financial review, targeted regression tests and
> appropriate real-database verification are required. J49-B remains withdrawn as already answered
> and implemented. Do not reopen it."*

**Implemented the same day.** `RefundIntegrityService::settlementAmount()` takes a pro-rata share
of the recorded tax, `min($tax, round($amount * $tax / $taxableBase, 2))`, against a new
entitlement key `taxable_base` = `order_total - shipping_recorded - tax`. That subtraction is the
same identity that establishes `CHARGE_TAX_ON_TOP`, so the base cannot disagree with the charge
shape; shipping is outside it because `SingleTaxApplication::forBasket()` accumulates the tax from
the product lines alone, which is measured and asserted rather than assumed. **The owner's refusal
of the goods-plus-shipping comparison is honoured by needing no comparison at all:** a share returns
the whole tax exactly when the payout equals the taxable base, and shares of bases that sum to the
base sum to the tax. The ceiling, bound, currency and prior settlement records are unchanged, and
no historical row is rewritten.

| posted | before | now | tax share |
|---|---|---|---|
| 0.01 | 20.01 | **0.01** | 0.00 |
| 1.00 | 21.00 | **1.04** | 0.04 |
| 100.00 | 120.00 | **104.00** | 4.00 |
| 250.00 | 270.00 | **260.00** | 10.00 |
| 500.00 | 520.00 | **520.00** (unchanged — the screen's figure) | 20.00 |
| 520.00 | 540.00 | **540.00** (unchanged — shipping ticked) | 20.00 |

**THE MANDATORY INDEPENDENT FINANCIAL REVIEW EARNED ITS PLACE: IT FOUND THE RULING'S OWN NAMED
REGRESSION STILL REACHABLE.** `F1` — `taxable_base` is `goods - coupon` under the identity above, so
a coupon approaching the goods value shrinks the share's denominator toward zero while the recorded
tax stays put. Measured on MariaDB 10.11.14 at the implementing commit: goods 500.00, coupon 499.99,
shipping 20.00, tax 20.00, charged 40.01, basis **0.01** — **a posted 1.00 settled 21.00**, the
owner's sentence word for word. The share is now taken only where the implied rate is possible
(`cents(basis) >= cents(tax)`); above that the tax is withheld and logged. A second basis was
refused because the stored figures cannot say whether the tax was computed before or after the
coupon — the identity constrains only the sum — so choosing one would be the invention the owner's
*"do not invent statutory tax obligations"* forbids. Both controls hold: a coupon leaving a sane
basis still shares the tax, and the row exactly ON the 100% threshold still completes. **One
judgement is left to the owner rather than taken:** a tax regime charging more than its own basis
does not exist, so 100% is written as a policy floor in a single comparison.

**AND THE REVIEW FALSIFIED A PREMISE THE IMPLEMENTATION HAD WRITTEN DOWN** — `F5`/`F6`, which raises
the class's severity rather than lowering it. The merchant screen has no editable amount input, but
the figure it posts comes from `order_refunds.product_refund_price`, stored from the **shopper's**
own `product_sub_total` hidden field, so a payout below the taxable base is the ordinary path and
needs no crafted request. The screen hint and the post-settlement message are reworded in Arabic and
English to say the tax *on the amount refunded* was added — true of a full payout and of a share.

**All three of the owner's conditions are met, and the real-database one found two defects in the
instrument itself:** the harness had been crashing at §L on a missing `order_coupon_details` table
since 2026-12-02, introduced by commits that are ancestors of the published base, and two of its
checks were reading a stale `Cachable` value. Both fixed; **99 checks / 0 failures** on MariaDB
10.11.14, with §N.4 driving `F1` on the production column types.

Full disposition: `GAP-398` in `MASTER-PLAN-GAP-REGISTER.md`; `J49` in `OWNER-DECISION-PACKAGE.md`;
§10 of `docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md` carries the tables and
the three residuals (`F2` +0.80 shipping in the numerator, `F3` ±10.00 blended rate, `F7` 20.04
cumulative rounding, all latent or unfixable from stored data).

### 27.2 `J270` — COD collection evidence, and collector identity · **RULED**

> *"Authorize collector-specific evidence policies. Merchant collection: require an authorized
> merchant-side collection confirmation with a traceable evidence reference. Courier collection:
> require confirmation attributable to the authenticated and authorized courier actually assigned
> to the order. Delivery-company collection: require authoritative collection or settlement
> evidence from the verified company or its approved integration. Do not treat arbitrary non-empty
> text as sufficient proof of settlement. Use existing authoritative evidence types where they
> exist. Do not invent provider confirmations or fabricate collected amounts. Authorize necessary
> development/test implementation of explicit, configurable collector-specific evidence validation.
> Do not invent provider-specific evidence identifiers without the actual provider contract.
> Collector identity: approve option D as the target policy, using the actual assigned courier or
> delivery company as part of the identity resolution. The collector identity must be derived from
> authoritative order assignment, authenticated identity and authorized collection context. Never
> trust a caller-selected collector type as authority. An assigned `deliveryboy_id` establishes
> expected assignment, not proof that cash has been collected. Where required, implement the
> missing authorized courier confirmation surface. Preserve legitimate merchant collection,
> reassignment and delivery-company workflows through explicit audited rules. An unconfirmed
> collection may remain pending, but must not be represented as settled. No wallet credit or
> financial settlement without authoritative evidence. Prevent replay, duplicate collection,
> cross-tenant attribution and collector-type substitution. Preserve `J410`. Resolve destructive
> evidence-text processing through the approved security architecture without weakening XSS
> protection. Mandatory independent financial and security review applies."*

Implementation status is tracked on `J270` in `OWNER-DECISION-PACKAGE.md` and on its `GAP` rows —
**not here**, which is the same rule sections 1–26 follow.

### 27.3 What the same message authorised, beyond the two rulings

Completion of remaining approved actionable implementation from the existing backlog and decision
register (no new discovery); a frozen final candidate per repository with the `2f2647fc2` /
`fc37b3ba7` diff verified rather than assumed; execution of the existing **#137** engineering audit
across both repositories; and one project-wide closure package. **Explicitly withheld:** human
security attestation (the engineering audit does not substitute for it, and
`SECURITY-DIFF-REVIEW: completed` must not be written on a human's behalf), production access,
production migration, credential rotation, deployment, any merge into `main`, retargeting the
`main → #138 → #139 → #140 → #141` chain, and opening the exposed dump of incident #120.
