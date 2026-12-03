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
| `GAP-398` A/B, `J270` | **Still require a ruling — presented 2026-12-03.** `GAP-398`(A) and (B) each `Blocks: IMPLEMENTATION` and both behaviours are pinned in the suite meanwhile, so neither can move quietly. **`J270` must NOT be treated as answered** without its exact existing question and options; it `Blocks: NOTHING` — the COD workflow ships and enforces the approved minimum, and an answer only tightens it. |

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
