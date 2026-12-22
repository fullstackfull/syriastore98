# Consolidated owner-decision package

**Purpose.** One place for every decision that is genuinely the owner's, so no workstream waits on a
question nobody has been asked. Requested by the owner directive of 2026-11-25 §9.

**What this file is NOT.** It is not a new plan, not a status report, and not a list of engineering
work. Anything engineering can decide for itself is absent by design.

**Every entry names what it blocks — and for some the honest answer is "nothing".** The header said
"every entry below blocks real work" until section G was added, and that would have been a reason to
overstate three new entries or to leave them out. Both are worse than the entry. A decision belongs
here when **engineering must not pick the answer** — because it would contradict a decision the
owner already took, invent policy the platform does not have, or change a contract a shipped client
reads. Whether work is waiting on it is a separate fact, stated per entry. G1 and G3 block nothing
and are still the owner's; the alternative was shipping an answer under the owner's name.

**Standing rule this file obeys:** engineering does not invent financial, commercial, legal, consent
or authorization policy. Where an option would do that, it is marked and not taken.

**WHAT THIS FILE IS NOT KEYED BY, AND WHERE TO GO IF THAT IS THE KEY YOU HOLD.** This file is keyed
by **decision topic** — money, security, commercial policy, text, what a figure means, acceptance,
scope — because that is the shape that lets the owner take them a kind at a time. It is **not keyed
by Master-Plan requirement id**, and searching it for one (`P01-F7`, `P01-RP-5`, `P05-10`,
`P01-LEDGER-OWN-nn`) finds nothing, which was measured on 2026-12-16 and reads like an omission. It
is not one. Those rows are held in **`REMAINING-ACTION-REGISTER.md` §2 (outside this container) and
§2.1 (still `OWNER DECISION REQUIRED`)**, each with what it needs and from whom.

**Neither document is a subset of the other, and neither is being merged into the other.** This one
holds decisions raised by engineering that have no matrix row; that one holds matrix rows whose
residual is a decision. Deliberately no count of either set appears here: a duplicated figure is only
safe if something checks it, and nothing would check this one. Read the two sections by name.

---

## INDEX — every open decision, grouped by what kind of thing it is

**Why this index exists and the sections below do not replace it.** Sections A–O are in the order
the decisions were *raised*, which is a log. A log is the wrong shape for deciding: it puts a legal
text next to a line-citation question and buries the money paths. This index is the same decisions
grouped by **what kind of judgement each needs**, so you can take them a kind at a time. Nothing
here is new; every row points at its own entry.

**If you read only one group, read the first two.**

### 1. Money — what somebody is charged, refunded or credited

Engineering may not answer any of these, by the standing rule at the top of this file.

| | the question in one line | what ships today |
|---|---|---|
| `J39` | What is a refund capped **against**? | **DECIDED 2026-11-29 — "Goods plus shipping."** Implemented: the ceiling is the returned lines' value, plus the shipping charged when the whole order comes back. Was the ORDER TOTAL, so a one-unit return worth 100.00 on a 540.00 order admitted **540.00** and was not reported as capped |
| `J17` | A flash sale makes a product FREE, and the repair moves prices | **DECIDED AND IMPLEMENTED 2026-11-29** — "treat 0 as absent, guard both routes"; three routes closed host-side, no vendored file changed |
| `J18` | Which discounts may stack, in what order, against which base | a two-level priority vocabulary ships; `PRICE-005`'s forbidden rule ships **commented out**, so the prohibition is honoured by an omission rather than a rule |
| `J20` | May a `Paid` on a CANCELLED or RETURNED order credit the merchant's wallet? | **DECIDED 2026-11-29 — "Terminal for credit, pay what it is now worth."** Implemented: it cannot, and a credit on a live order is now `orders.final_price` rather than the original `customer_total`. Nothing is refused at the door. It could, at the ORIGINAL total |
| `J23` | Should a Benefit/Tap return be refused when the charged amount does not match? | one missing fact (a BHD store's stored total); BHD has 3 decimals and the comparison refuses rather than rounds |
| `J41` | The exchange: which price, who pays the difference, may a delivered order reopen at all | the link machinery exists and **cannot** serve an exchange — `performProductReturn()` needs `delivered_status == 1` and `cancelAndReplace()` needs `0` |
| `A2` `A3` `A4` `B1` `B3` | three development-only payment migrations · scheduling `payments:reconcile` · `PAYTM_CALLBACK_ENABLED` · should a late payment auto-apply · the order↔wallet axis | see section A/B |
| `J28` | Does renewing a plan ADD unused time or restart from today? | **DECIDED 2026-12-02 — "preserve unused paid subscription time."** Implemented: a SAME-PLAN renewal now measures the new period from the merchant's own unexpired expiry, so 0 of 30 days are days already held. A change to a DIFFERENT plan still recomputes from today and is the open half below |
| `J29` | What allowance does a merchant with **no readable plan** get? | the exhausted-allowance refusal (conservative) |

### 2. Security — a control that is absent, unenforced, or off by default

| | the question | state |
|---|---|---|
| `J32` | **Activate P1-SEC-40's written deny rules?** Identity documents are stored under a document root that *serves files*. Engineering made the path unguessable and mints no URL; it cannot refuse a client that already knows the path. | **DECIDED — approved.** Armed in the repository's `.htaccess` and the nginx snippet; document root not moved; no deployment. #120 separate and unresolved. |
| `J43` | What should the `xss` middleware do to prose? Its strip is **case-sensitive** and corrupts merchant text; its two entity needles are **dead code** (a decode runs first), and it stores escaped text as live markup. | being patched route by route, which is the worst of the three options |
| `J30` | Support access: enforce at the door? plus duration, scopes, approver count | mechanism built; `enforce` ships **false**, and every ungranted login already writes a row, so the size of the gap is **countable before enforcing** |
| `J42` | Alerting: thresholds, recipients, response targets, merchant visibility, retention | **nothing on this platform alerts anybody**, and a test asserts that `isAlertingConfigured()` returns false so it cannot be switched on silently |
| `J22` | 39 ungated landing-page editor routes are reachable only because they crash | as described |
| `J25` | A competitor reads your unit cost from your public slug | `GAP-244` |
| `G2` | What may a storefront product payload contain? It includes `cost_price` and a `users.email` | as described |
| `C1` `C2` `C3` `G1` `G3` `J16` | five authorization questions that change what a live user can do | sections C and G |
| `J21` | May the assigned delivery DRIVER declare goods returned? | **DECIDED 2026-11-30 — "No — the courier may not declare a return." Implemented: `FulfilmentStateMachine::refusalForDriver()` refuses `return` for a `DeliveryBoy` at all three doors that admitted one. Measured before: the assigned driver's own token took `delivered_status` 6 → 3 at two word doors and `product_stock` 5 → 7 with `final_price` 100.00 → 50.00 at `product-return`** |

### 3. Commercial and product policy

| | the question in one line | measured |
|---|---|---|
| `J230` | **Should fifteen machine-translated locales ship at all, and will you commission translations?** The switcher offers 16 languages; Arabic and English are maintained and the other fourteen are not. | 72 labels in 15 files named a DIFFERENT action and are fixed; **the central noun `Order` still reads as a sequence, a military command or tidiness in 12 of the 15**, and 251 first-party strings render English on the Arabic page. Related: `D3` the Arabic catalogue, `H5` the storefront chrome. |
| `J231` | **Which Spanish does the product speak — `Guardar` or `Salvar`?** Both are real Spanish for Save; the answer follows from the market, not from a dictionary. | `es.json` contradicts itself: `Save` = `Salvar`, `Save Changes` = `Guardar cambios`. Blocks nothing. |

~~`J27` grace-period length~~ **DECIDED 2026-11-30 — 14 days; implemented, `SAAS-004` closed. The mechanism is no longer inert: the period ships 14 and day 15 restricts new selling** · `J33` the marketplace's commercial model — **not actionable by the plan's own words**, which make it conditional on an approval that is nowhere in the repository · `J34` the app review standard · `J37` activate the existing referral engine or leave referrals unbuilt · `J40` must a returned item be inspected before restock (mandating it would **stop every restock on day one**, since every store has zero verdicts) · `J19` must a product review require a purchase · `J14` may a basket holding another store's product complete without it · ~~`J35` must the platform dashboard carry operator decision queues~~ **DECIDED 2026-12-06 — yes, and wider than recommended: six by-construction populations in one read-and-route list, two measured exclusions; implemented** · ~~`J45` may a maintenance announcement target a subset~~ **DECIDED 2026-12-06 — yes, with four conditions; three were already met and the fourth, no retrospect for an announcement already sent, is implemented** · `J47` may a merchant see which pilots they are in · `J170` what does an authorised warehouse override MEAN once a sale has already sourced the units · `H1` `H2` `H4` `D1` `D2`.

### 4. Text only the owner can write

| | |
|---|---|
| `J44` | **The five public policies** — terms of service, privacy notice, acceptable use, billing-and-refunds, customers'-data handling. All five are marked `owed => true` with **no built-in copy**; the editor, the public page and the operator-only write guard all exist and are tested. The words bind the business. |
| `J31` | Which identity documents, per subject type and per authority. `config('kyc.document_kinds')` ships **empty**, so no merchant can be verified at all. |
| `D3` | The Arabic catalogue |
| `H5` | Translate the storefront chrome, or keep the merchant's ability to rename it |

### 5. What a figure MEANS — reporting definitions

| | the question | measured |
|---|---|---|
| `J48` **DECIDED 2026-11-29 — Mirror F257; landed, see the entry** | **What do the operator's two ranking cards count — purchases, or paid purchases?** `Popular Coupon` and `Popular Plan` were narrowed to settled purchases on engineering's reading of an argument. **No approved text defines either metric.** | one fixture, 5 coupons, 30 redemptions, MariaDB at the production collation **and** SQLite, 16 checks 0 failed: the card prints a **different coupon**, the leader's count goes **12 → 5**, and **all five change position**. One coupon with 7 redemptions **disappears**, because its rows name no existing order — a second, larger exclusion than "unpaid", which nothing on the screen distinguishes. |
| `J24` | a caveat on eleven merchant surfaces overstates its own risk by a thousandfold | **the measurement EXISTS and this cell was empty until 2026-12-01, so the question read as a hunch.** `verify-money-column-precision-on-mysql.php`, MariaDB 10.11.14, 2026-11-26: **18 checks, 0 failed.** `orders.final_price` and `order_coupon_details.coupon_discount_amount` are declared `$table->float()`, which Laravel emits as a MySQL **`double`** (`DATA_TYPE=double`, `NUMERIC_PRECISION=22`); every money value from 0.01 to **2,500,000.49 round-trips exactly**; and a 10,000-row accumulation, in SQL and in PHP, differs from the exact decimal total by **0.0000111163 on 253,136,425.00** — four orders of magnitude below the "smallest units" the caveat's own message names. **What is still unmeasured is only the PRODUCTION column type** (`SHOW CREATE TABLE` there is the one thing that settles it), which is why engineering has neither removed the caveat nor attached a fifth. The finding is gated by `FloatPrecisionBasisIsRecordedTest`, which refuses a fifth attachment site and a `MetricCaveat` that goes back to calling the column a float; this container has no MySQL, so the script was not re-run here. Withdrawing a monetary disclosure from eleven merchant surfaces stays yours. |
| `J26` | a field the Flutter app receives is permanently null, and its column does not exist | |

**Why `J48` is not a defect report.** Four earlier slices met this same shape and **not one narrowed a figure on engineering's authority** — `F257` was escalated (and your ruling excluded only *cancelled* orders while keeping every order **regardless of payment status**, so the shipped rule is *broader* than the one exclusion you have approved), `e967e3788` relabelled rather than refigured, `P5-R7` disclosed, and `D-N31` — the same question about the panel beside it — **is still open**. Its own words are the argument: *"extending a decision to a figure it does not name is exactly how a rule gets invented."* And neither answer is the cheap one: the two test files are each other's contradiction, so **exactly one can be green until you choose** (driven both ways: 5 red under one rule, 6 under the other).

### 6. Human acceptance — a person must look, and no measurement substitutes

`E1` 24 premium-verified surfaces of 295 · `E2` Flutter visual evidence · `E3` the security attestation's checklist · `E6` the two platform screens · plus, newly owed and **not** claimed as measured: the Store 360 screens, the KYC screens, CTRL's three views and the operations/incidents screens — each asserted bilingual in content with no colour declared and no side pinned, **none** put through the compositing contrast harness with `APP_DEBUG` off.

### 7. Scope and mapping

`J11` is `P06-05` a derived duplicate of `ADM-001` + `ADM-002`? — **rule on the mapping before the scope**, because it may dissolve the requirement · `E4` two recovered requirements whose scope cannot be read from their text · `J36` which of 27 storefront product reads must filter `status` (several **must not**: an order already placed must still resolve its product; a 27th appeared on 2026-12-01 and is a PRICING quote, a third kind) · `J38` what "dynamic filters" means · `J10` the theme editor's generated form · `J12` the web and the app disagree in Arabic · `J13` `D-25`'s corrected inputs · `J15` the storefront focus ring · `A1` the disabled-application boundary · `B2` `F1`, and section I's scope questions.

### DECIDED 2026-11-30 — eight more approvals, recorded verbatim

**These are CLOSED. Do not re-ask them.** Four were taken on the consolidated-verification report and
four on the first batch of outstanding decisions.

| | decision | the owner's conditions, verbatim |
|---|---|---|
| `ORD-008` migration | **Authorize promotion into the normal development and test migration sequence.** | *"Verify fresh installation, upgrade compatibility, rollback safety, existing order integrity and backward API compatibility on real MySQL/MariaDB. **Production migration execution is NOT authorized.**"* |
| `J39` tax residual | **A full refund must include the tax actually paid.** | *"A full refund must include the applicable tax actually paid by the customer, in addition to the refundable goods and shipping amounts. **Use the original recorded order amounts, not current tax settings.** Preserve partial-refund accounting, remaining refundable balance, rounding, idempotency and financial reconciliation. **Never refund more than the eligible amount actually paid.** Obtain independent financial and security review."* |
| Flutter stage write | **Authorize an additive, backward-compatible admin API endpoint.** | *"Complete the Flutter-side workflow, **not merely the endpoint**. Enforce tenant isolation, merchant permissions, valid transitions, audit attribution and compatibility with existing clients. Verify Arabic/English, RTL/LTR, light/dark and relevant user journeys."* |
| Acceptance & `#137` | **Prepare the evidence and execute the audit at final integration.** | *"Prepare the required visual acceptance evidence and execute the existing #137 comprehensive audit obligation at the final integration stage. **Do not fabricate human approval.**"* |
| `I15` | **Add `telegram` to the carve-out.** | Treat it as a settle-by-arrangement relay exactly like `whatsapp`. |
| `I17` | **Never select the subject; floor at 1 seat.** | Exclude the subject from its own cascade **unconditionally — not by widening the `super admin` exemption** — and treat a plan offering fewer than 1 seat as deactivating nobody. |
| `J43` | **Replace the strip with escaping on output.** | Behind a census proving every affected surface escapes on output **before** removing the strip, plus tests for the measured strings. Independent review required. |
| `J31` | **Owner supplies the document list; engineering wires the rest.** | The document kinds per subject type and authority unblock every upload. Validity periods, approvers beyond the platform operator, and what a lapse costs stay **explicitly open**. |

**`J31` IS THE ONE WAITING ON THE OWNER RATHER THAN ON ENGINEERING.** `config('kyc.document_kinds')`
ships empty and refuses every upload, so no merchant can be verified at all; the structural half is
done and asserted. **Do not invent a document list** — that is the `CLAUDE.md` §4.1 prohibition the
three missing GOV/ARCH texts are the standing example of. Wire it from the owner's list when it
arrives, leave validity periods configurable-but-unset, keep approval at operator-only, and let a
lapse cost nothing until ruled otherwise.

**TWO CONDITIONS THAT ARE EASY TO READ PAST.** `J39`'s *"use the original recorded order amounts,
not current tax settings"* means the order's own stored figures — tax settings may have changed
since the sale, and recomputing would refund an amount the customer never paid. And the Flutter
decision says *"not merely the endpoint"*: an endpoint with no app workflow does not satisfy it.

**ANSWERED BY EVIDENCE RATHER THAN BY RULING, so do not put these to the owner again:** `I7`
(add the loyalty slice or defer it) — `P5-9` was added to the plan on 2026-11-17 and the loyalty
metric and merchant surface shipped 2026-11-29; and `I1` (was multi-warehouse `EX-*` excluded or
still required) — the owner has directed warehouse work three times, including the merchant door
that shipped 2026-11-29, so the capability is approved scope by conduct. `I12` is not a scope
question at all but a production action, and production execution is unauthorised.

### DECIDED 2026-11-29 — four approvals, recorded verbatim

**These four are CLOSED. Do not re-ask them.** The owner answered on 2026-11-29 and attached
conditions to each; the conditions are part of the decision, not commentary on it.

**The id cells below are deliberately NOT bolded.** `OwnerDecisionPackageIntegrityTest` reads
`| **<id>** |` as a DECLARATION of a decision, and `J48`/`J32` are declared in their own sections
already — bolding them here made the uniqueness ratchet fire, correctly. These rows RECORD an
approval of an existing decision; they do not declare a new one, so they must not wear the
declaration's shape. Renumbering, which the ratchet's message suggests, would have been exactly
wrong: these ARE `J48` and `J32`.

| | decision | the owner's conditions, verbatim |
|---|---|---|
| `GAP-380` | **Approve Guard both files.** | *"Apply the default notification guard in both PaymentService and PayUPaymentController. Preserve all existing pricing, payment, inventory and notification business rules. Add regression coverage for both affected paths. Verify order creation, stock integrity, payment integrity and transaction rollback on failure. Obtain independent financial and security review before integration."* |
| `J48` | **Approve Mirror F257.** | *"Exclude cancelled orders while retaining valid orders regardless of payment status. Apply the equivalent documented eligibility rule to Popular Plan purchases without inventing subscription states. Disclose excluded orphan records clearly rather than silently dropping them. Reconcile the implementation, metric definitions, Arabic/English descriptions, fixtures and all five conflicting tests."* |
| `J32` | **Approve Arm rules in repo.** | *"Implement the repository-level document access protections. Verify direct access denial in isolated environments, including the supported Apache and Nginx configurations. Preserve legitimate authenticated access to KYC documents. Do not move the document root at this stage. No production deployment or configuration changes are authorized. Preserve existing confidentiality restrictions. Do not publish sensitive incident details or restricted remediation to a public repository. Incident #120 remains a separate unresolved security obligation."* |
| `ORD-008` | **Approve Add stages, additively.** | *"Implement picked and packed fulfilment stages as required by the Master Product Plan. Coordinate this implementation with the multi-warehouse merchant workflow. Preserve every existing API status value and its meaning. Prove compatibility with existing Flutter clients. Do not assume unknown values are safely ignored. If extending the existing delivered_status column cannot preserve compatibility and clear state semantics, use a backward-compatible additive fulfilment representation consistent with the approved architecture. Complete the actual merchant workflow, permissions, navigation, Arabic/English interface and regression tests. Do not close ORD-008 merely because the new status values exist."* |

**`J32` HAS A FOLLOW-UP DECISION, TAKEN 2026-11-29 — DO NOT RE-RAISE IT.** Arming the whole written
ruleset included GROUP 1's **version-control-metadata** rule, which collides with a standing owner
instruction quoted verbatim in the file that was replaced: *"DO NOT block or change public access to
the test website or its `.git` directory."* That instruction was the reason the rules were parked,
and `J32` unparks them, so the collision was escalated rather than resolved by engineering. **The
owner's answer: keep the `.git` rule ARMED.** The reasoning recorded with it: the instruction was a
*parking* instruction whose purpose was to keep the rules inert, so honouring it over the later
decision would re-park them by the back door; nothing changes until somebody deploys; the deployer
is warned in the `.htaccess` header itself; and if the test host must keep serving `/.git/` for
evidence, the control is **not deploying this branch there** — which is already the case, since no
deployment is authorised. **Incident #120 is unaffected and remains separate and unresolved.**

**Three of the four carry a condition that is easy to read past, so they are repeated here.**

1. **`ORD-008`: *"Do not assume unknown values are safely ignored."*** The option as proposed to the
   owner argued that additive status values would be ignored by shipped clients. The owner
   explicitly refused that assumption. Flutter compatibility must be **proved by execution against
   the client**, and if `delivered_status` cannot carry the new stages while preserving clear state
   semantics, the decision authorises a **separate additive representation** instead of forcing the
   column. The decision also says ORD-008 is **not closed by the status values existing** — the
   merchant workflow, permissions, navigation, bilingual interface and regression tests are all
   part of it.
2. **`J32`: the repository is not a safe place for incident detail.** The approval covers arming the
   protections and verifying them locally against Apache and Nginx. It does **not** authorise any
   production deployment or configuration change, and it **restates** the standing confidentiality
   restriction. **Incident #120 is explicitly preserved as separate and unresolved** — nothing in
   this decision may be represented as remediating it.
3. **`J48`: the orphan exclusion is in scope.** Mirroring `F257` settles the *cancelled-order*
   question. It does **not** settle the second, larger exclusion the measurement found — redemption
   rows naming no existing order, which removed a whole coupon from the card. The owner ruled those
   must be **disclosed clearly rather than silently dropped**, so disclosure is a deliverable and
   not a presentational nicety. And *"without inventing subscription states"* binds: if no existing
   plan-purchase state genuinely corresponds to "cancelled", the honest outcome is to apply **no**
   exclusion to Popular Plan and record that, not to manufacture a counterpart.

**What `GAP-380`'s approval did NOT cover, stated so the gap is not read as closed.** The guard
stops the measured crash. It does not close the structural window behind it: in
`PaymentService::getProductStatus()` the stock decrement runs before `DB::beginTransaction()`, so
`restoreStockDecrements()` in the `catch` cannot reach it and **any other throw in that region still
loses stock**. That is a separate finding and remains open.

### DECIDED 2026-11-30 — `ORD-008`'s migration promotion, recorded verbatim

**CLOSED. Do not re-ask it.** The owner answered on 2026-11-30:

| | decision | the owner's conditions, verbatim |
|---|---|---|
| `ORD-008` migration | **Authorize migration promotion into the normal development and test migration sequence.** | *"Verify fresh installation, upgrade compatibility, rollback safety, existing order integrity and backward API compatibility on real MySQL/MariaDB. Production migration execution is NOT authorized."* |

**The id cell is deliberately NOT bolded**, for the reason the 2026-11-29 block gives: this records
an approval against an existing decision and does not declare a new one, so it must not wear the
declaration's shape that `OwnerDecisionPackageIntegrityTest` reads.

**THE CONDITION THAT IS EASY TO READ PAST IS THE LAST SENTENCE.** The authorisation covers the
**development and test** sequence. **Production migration execution is not authorised and has not
been performed.** Until an owner runs it, `OrderFulfilment::available()` answers false in production
and no order path behaves differently — the posture `App\Services\OrderFulfilment`'s own docblock
describes.

**What was delivered against it**, all five conditions measured on 10.11.14-MariaDB by
`tests/Support/Security/bin/verify-ord008-migration-on-mysql.php` (**53 checks, 0 failed**, on
`run-mysql-verifications.sh`'s roster), each section named for its condition: FRESH INSTALLATION,
UPGRADE COMPATIBILITY, ROLLBACK SAFETY, EXISTING ORDER INTEGRITY, BACKWARD API COMPATIBILITY. The
promotion also replaced the migration's blind `Schema::hasTable()` early return with
`App\Support\Database\OrderFulfilmentStageSchema::assertCompatible()`, which compares the live
structure against a measured `SHOW CREATE TABLE` and throws naming every disagreement rather than
recording the migration as Ran against a structure nobody verified. `down()` remains a documented
no-op, now asserted rather than read. **Two items of `ORD-008` are still outstanding and are not
this decision's**: the Flutter client half, and human acceptance.

### DECIDED 2026-11-30 (batch four) — four approvals, recorded verbatim

All four were answered. **Recorded as given; a recommendation of mine is not an approval, and the
words below are the owner's.** Ids are unbolded on purpose: `OwnerDecisionPackageIntegrityTest`
reads a bolded id cell as a DECLARATION and all four are declared in their own sections above.

| decision | the owner's answer | what it authorises, and what it does not |
|---|---|---|
| `J31` KYC document kinds | **"Store Syria cells only, for now."** | Fill `individual.store_syria` and `company.store_syria` with the candidate kinds. `payment_provider` and `government_licence` stay **EMPTY** until a provider is actually contracted and what it demands is known. Store Syria's own verification goes live; the other two authorities keep refusing every upload, which is honest rather than broken — and `KYC-003`'s separation is then provable by one authority working while two do not. **No deployment authorised.** |
| `J30` support access | **"Measure first, then enforce."** | Leave `support_access.enforce` **false**; build the merchant consent screen; report the `support_access_ungranted` count over a real period so enforcement is decided against a number. **The unconstrained door at `StoreController::LoginWithAdmin()` stays open meanwhile — that is the stated cost of this answer, not an oversight.** The consent screen is a prerequisite for enforcement either way. Enforcement itself is NOT authorised by this answer. |
| `J44` the five public policies | **"Keep them owed, block release on them."** | All five stay empty. They become a **named release blocker** rather than a silent gap: nothing misleading is ever published, and `CTRL-003` stays open and visibly waiting on the owner's words. No placeholder, no draft, no interim notice. |
| `MARKET-003` / `J33` marketplace | **"Defer it explicitly, as a recorded decision."** | `MARKET-003` moves `OWNER DECISION REQUIRED` → `OWNER-APPROVED DEFERRED` — a real disposition, not an open question. `MARKET-001`'s developer-submission half is deferred **with it and for the same stated reason**. The 70 manifests' `monthly_price`/`yearly_price` columns stay unused. **This is a deferral with an owner decision behind it**, which is the distinction §4.1 insists on: an engineering report deferring something is not one. |

**What `J31` does NOT settle, stated because the mechanism has no axis for it.** The config is an
allowlist of what MAY be collected. It has no required/optional dimension, so "every merchant must
supply X before selling" is not expressible there and remains unbuilt. The owner has approved which
papers may be collected, not that any of them is mandatory.

**CORRECTION, 2026-12-13 — THE PARAGRAPH ABOVE IS WRONG, AND IT IS WHAT THE OWNER WAS TOLD BEFORE
ANSWERING.** It is true of the UPLOAD door and false of the APPROVAL door, which is the one that
decides whether a merchant is ever verified. `KycReview::decideVerification()` calls
`missingKinds()` before an approval and refuses while **any** configured kind lacks a current
approved document, so **every kind on the list the owner supplied is mandatory for an approval.**
The mechanism does have a required dimension; it is the list itself. Measured, not argued, by
`tests/Feature/Kyc/TheShippedDocumentPolicyAdmitsASubmissionTest` — which exists because until that
date **no test had ever driven the shipped list**: every KYC case replaces it with a one-element
fixture, so the suite would pass byte-identically if the cells were empty.

**THE EDGE THIS PUTS BACK TO THE OWNER, AND IT IS NARROW.** The `individual` list is
`national_id, passport, selfie_with_id, proof_of_address`, and `config/kyc.php`'s own note explains
the order as *"`national_id` before `passport` because the passport is the alternative for a
non-national"* — an either/or. The code reads it as an **and**, so **a Syrian national who holds no
passport can never be approved for Store Syria verification.** Two questions follow, and engineering
has deliberately answered neither, because both are halves of `J31` that the owner's answer did not
cover:

1. **Is the list a checklist?** If every paper is required, the current behaviour is correct and
   this correction is only to the prose. If it is not, the mechanism needs a required/optional axis,
   which is real engineering and not a config edit — and the fallback of reading the list as merely
   permitted is worse than either, because it would let a record be approved with **no documents at
   all**.
2. **Are `national_id` and `passport` alternatives?** If they are, an individual needs one of the
   two rather than both, and nothing in the mechanism can express "one of" today.

Engineering's own position, for the owner to accept or refuse: **treat the company list as a
checklist (all five are plausibly required of a registered business) and make the two identity
papers an either/or for an individual.** Nothing was changed on that view. Until it is answered the
behaviour stands and is pinned by a test whose failure message says not to relax it; the merchant
and operator screens say nothing false, because they list what is outstanding rather than claiming
what is optional.

### DECIDED 2026-11-30 (batch five) — `J39` is NOT COMPLETE, and four rulings on completing it

**The independent financial review the owner required on `J39` found that the requirement was not
met, and the integrator verified the load-bearing claim independently before reporting it.** This
block records the owner's four answers and the finding that prompted them, because a decision read
without it looks arbitrary.

**WHAT THE REVIEW FOUND.** The owner's ruling was *"A full refund **must include** the applicable
tax actually paid"* — a requirement on the refund. What shipped raises the **ceiling** from 520.00 to
540.00 and changes nothing about what any client sends. Measured end to end on the canonical 540.00
order with the shipping box ticked: the screen posts **520.00**, the settlement stores **520.00**,
`capped = false`, and the tax does not come back. Verified independently by the integrator:
`resources/views/order/refund_details.blade.php` contains **zero** occurrences of `tax`
(case-insensitive), **zero** editable `refund_amount` inputs, and posts the figure read out of a
rendered cell. **So a merchant cannot cause the tax to be refunded.** The test that looks like proof
passes `'540'` straight to the handler, so it proves the ceiling admits 540 — not that a full refund
recovers the tax. **This is the clearest instance in the project of a passing test over an unmet
requirement, and it is exactly what §4.1's "CI success alone does not establish product-scope
completeness" is about.**

| decision | the owner's answer | what it authorises |
|---|---|---|
| `J39`-a scope | **"Complete it: the figure must carry the tax."** | Add the tax term **server-side** so a full refund's amount INCLUDES the recorded tax, rather than relying on a client to send it. Needs its own regression tests, Arabic and English strings, and **a further independent financial review of the new figure** — explicitly not to be shipped on the existing `J39` tests, which drive the handler directly and did not catch this. |
| `J39`-b the bound | **"Clamp against what was actually paid."** | Read `store_order_financials.paid_amount` — written once at order creation, `decimal(15,2)` in production, never updated by any refund path (verified). Implements the ruling's last sentence literally. **Measured gap being closed:** a delivered, `Unpaid`, `cod` order admits **540.00** while `paid_amount` is **0.00**, and neither refund door reads `payment_status` anywhere. Must fail closed for an order with no financial row **without** refusing legitimate refunds on historical ones. |
| `J39`-c the residual | **"Drop tax from the recomputation on a full refund."** | On the `Refunded` branch, stop adding `tax_price` back into the recomputed total when the whole order came back. **Measured:** the platform pays 540.00 and leaves `orders.final_price` at **40.00** — exactly delivery + tax — and that residual **doubled** from 20.00 with the `J39` change, while `orders.final_price` is what revenue reporting reads. The **shipping** half of the same residual is pre-existing and stays, by this decision's own wording. |
| `J39`-d three cleanups | **"Fix all three as engineering corrections."** | (a) Compare the clamp at two decimal places or in cents — it fires spuriously on **roughly a seventh** of taxed full returns -- **14.68%** over 40,000 consistent synthetic orders at seed 20261130, by the committed generator `tests/Support/Security/bin/measure-refund-bound-cents-incidence.php`; the 14.40% this row quoted until 2026-12-01 came from a generator that was never committed and the review's own returned 16.54%, so only the order of magnitude is distribution-free (`F9`); no money moves (largest spurious reduction **1.81899e-12** by that same generator — this row read *"largest reduction 9.1e-13"* until 2026-12-03, a ROUNDING of the superseded uncommitted generator's 9.095e-13 and wrong by a factor of two, quoted as a current measurement in the same sentence that corrects the percentage beside it; the superseded figure survives below as the record of having been wrong, and the reduction is bounded by the double's spacing at the magnitudes drawn rather than by the sample size, so it is quoted WITH its generator or not at all) but it writes a misleading `cap_basis` into `audit_logs` and emits a warning naming three causes that apply to none of them, and that warning is the control's only observability. (b) Document and test the partial-return clamp as deliberate — it applies there too, which the docblock and tests present as whole-order-only. (c) Correct the `is_numeric` claim: `TAX_WITHHELD_UNREADABLE` is dead on the live path because `$casts['tax_price'] => 'float'` runs first. |

**`J39` therefore stays PARTIALLY IMPLEMENTED until (a) lands and is reviewed.** It must not be
recorded as VERIFIED COMPLETE on the ceiling alone; doing so is the silent scope reduction §4.1
forbids, and the owner was offered that option explicitly and declined it.

### DECIDED 2026-11-30 (batch six) — four rulings, recorded verbatim

Chosen on one criterion: **each is the whole of a row that no amount of engineering moves.** The
reconciliation earlier the same day found 12 rows carrying `OWNER DECISION REQUIRED` that read, in
the published five-figure list, as part of the 120 partial. These are four of them.

| decision | the owner's answer | what it authorises, and the cost named with it |
|---|---|---|
| `J27` / `SAAS-004` grace days | **"14 days."** | `config/saas.php`'s grace value becomes **14**. The mechanism is already built and wired at exactly the three doors that open a new order from outside the panel; the ~20 gateway callbacks are deliberately NOT gated, because each continues a checkout that already passed the door. **On day 15 after `plan_expire_date` a lapsed merchant's storefront stops accepting new orders** — existing orders, fulfilment, refunds and the panel are untouched. A non-whole-number reads as unset and never as zero, so a typo cannot start stopping sales. This is the whole of `SAAS-004`'s restriction half. |
| `D-25` + `P05-16` shared chrome | **"Fix both — contrast now, tap targets now."** | Repaint the ONE colour pair behind all 22 remaining contrast findings (`span.dash-mtext` and the settings tab rail, 2.58:1 dark against a 4.5:1 floor, re-measured over 27 surfaces × 4 combinations, 108 of 108 cells, `APP_DEBUG=false`), and raise the three shared-chrome tap targets to the 44px floor (sidebar search 188×39, rail toggle 30×30, breadcrumb link 35×20). **The cost the owner accepted explicitly: this changes the appearance of every merchant's screen across all 70 modules**, so it needs AR/EN × light/dark captures before and after, and **the owner looks at them before it is called done** — that is part of the decision, not an engineering nicety. |
| `J21` courier returns | **"No — the courier may not declare a return."** | Remove `return` from the `DeliveryBoy`'s permitted transitions out of `STATE_SHIPPED`. **Why:** measured, no vocabulary rule and no permission applies to a `DeliveryBoy` on that path — a third party to the merchant, admitted with no permission at all, holding a Sanctum token that never expires — and a return credits stock and reverses the merchant's entitlement. **The cost is a real workflow gap and the owner accepted it:** a genuine doorstep refusal has no path and the courier must contact the merchant. The "record it as the courier's claim" option was offered and not taken, so **do not build an intermediate claim state** on this decision. |
| `P2.5-K-04` operator rights | **"Decline §8.1; the grant stays; gate the merchant-identity door."** | Three parts. (1) Directive **§8.1 is declined as superseded**. (2) The operator's automatic per-login user-management grant **is intended and stays** — an operator who cannot manage users cannot run the platform; the "narrow it" option was offered and not taken. (3) **`StoreController::edit()`/`update()` gets a permission and a policy**: it rewrites a merchant's NAME and EMAIL gated on `type == 'super admin'` alone, and in this codebase that string comparison is the only control on the door. Identity change with no permission, no policy and no audit basis. |

**`J27`'s 14 and the 44px floor are the only two NUMBERS in this batch, and both are now owner
figures rather than engineering ones** — which is the distinction §4.1 draws between a deferral with
a decision behind it and an engineering report deferring something.

### ASKED 2026-11-30 — the fourth batch, put to the owner and awaiting an answer

Four decisions were put to the owner on 2026-11-30, chosen on one criterion: **each unblocks a whole
family rather than a single row, and none of them is engineering's to answer.** Ids are written
unbolded here on purpose — `OwnerDecisionPackageIntegrityTest` reads a bolded id cell as a
DECLARATION, and these are already declared in their own sections.

- `J31` — the KYC document list. The owner answered on 2026-11-29 *"Send me the document list; I'll
  wire the rest."* That list is now
  `docs/development/phase-6/KYC-DOCUMENT-KINDS-FOR-OWNER-DECISION.md`: six cells (two subject types
  × three authorities), with the limit of engineering's own knowledge stated **before** the list
  rather than after it — nothing in it asserts what Syrian law requires or what any contracted
  payment provider demands. Until a cell is filled, every upload is refused, which is the safe
  default and is deliberate.
- `J30` — support access: whether to enforce at the door, and the four values. The point that makes
  this answerable rather than a guess is that enforcement being off is **not silent**: every
  ungranted support login already writes a `support_access_ungranted` row, so the size of the gap is
  countable before it is enforced.
- `J44` — the text of the five public policies. The one blank in the package that is purely the
  owner's words.
- `MARKET-003` / `J33` — the marketplace's commercial model. The requirement's own text makes it
  conditional on an approval that is nowhere in this repository, so building would be inventing the
  approval.

**A recommendation is not an approval and this section records none.** When answers arrive they are
recorded verbatim in a dated DECIDED block above, as the three earlier batches were.

### Already decided — do not re-ask

**`H1`, `H2`, `H3`** were decided 2026-11-25 (section H's own heading records it, and so does the
verbatim owner block inside it). **`H4` AND `H5` ARE NOT DECIDED, AND THIS SENTENCE CLOSED THEM
UNTIL 2026-12-02.** Measured against the section itself: its heading says *"ALL THREE DECIDED
2026-11-25"* and the owner's quoted answer names `H1`, `H2` and `H3` and no others, while `H4`
and `H5` each still carry an open `The choice` row, an unanswered `Recommendation` and no dated
`DECIDED` line anywhere in them. The direction of the error is the part that matters: `H4` is a
**money and stock path** — `6 (SHIPPED) → 0 (PENDING) → 2 (CANCELLED)` lands, the cancel arm
restocks and reverses the merchant's entitlement, and on the courier webhook the principal is a
third party — so a reader who trusted this line would have filed a live stock defect as approved.
This is the duplicated-figure hazard `CLAUDE.md` records, in the one shape that is worst: a
second statement of which decisions are closed, asserted by nothing. **`J1`…`J9` ARE NOT DECIDED EITHER, AND THIS SENTENCE READ AS CLOSING THEM.** It said they
*"are recorded in section J's table with their reasoning"*, which is true and is about where to
FIND them — but under a heading that says *do not re-ask*, a reader closes them. Measured
2026-12-02: **none of the nine carries a decision marker anywhere in `docs/development/`**, and
section J's fourth column is headed *"why it is yours and not engineering's"* — that column is
the REASON each one is the owner's, not an answer to it. **Six of section J's thirteen are
money**, `J1` among them (*"it moves a refund AMOUNT, which is the one thing the standing rules
put furthest out of engineering's reach"*, its own words). All nine are OPEN and all nine are in
section J's table below. Two exclusions were **resolved by measurement** rather than by decision: `EX-011` (nothing deletes merchant data on subscription end — verified by execution, with a standing guard) and `EX-010` (which was **violated**, and is now enforced).

---

## A. Decisions that block the most work

### A1 — The disabled-application boundary: `storefront` (100 routes) and `oauth` (16)

| | |
|---|---|
| **Where** | `docs/development/phase-6/PHASE-06-DISABLED-APPLICATION-BOUNDARY.md` §4; preserved verbatim from #204 |
| **The choice** | When a merchant's *application* is switched off, what happens to (a) the 100 routes categorised `storefront` and (b) the 16 categorised `oauth`? |
| **Already decided, do not re-ask** | `payment-callback` (87) and `webhook` (2) — keep a safe, authenticated, idempotent reconciliation for previously initiated payments; do not permit NEW transactions. `own-credential` (6) and `owner-exemption` (2) were settled earlier. `guarded` (22) and `inert` (8) are orthogonal. |
| **Engineering recommendation (a)** | Application disablement should **not** automatically disable independent customer-facing storefront functionality. A shopper browsing a catalogue is not using the disabled application. |
| **Recommendation (b)** | Refuse NEW OAuth authorizations for a disabled application. A previously initiated callback may need validated rejection, cleanup or safe protocol handling — **without** granting a token or restoring a disabled privilege. |
| **Consequence of deciding (a) "disable"** | 100 routes begin refusing, which takes a merchant's storefront down as a side effect of an administrative action. Visible to shoppers. |
| **Consequence of deciding (a) "leave"** | A disabled application's storefront keeps serving. This is the recommendation and the current behaviour. |
| **Blocked** | The remaining half of P06-2B. Nothing else. The payment half is built and committed. |

### A2 — The three development-only payment migrations

| | |
|---|---|
| **Tables** | `plan_purchase_intents`, `order_gateway_references`, `module_payment_initiations` |
| **The choice** | Promote any of them to production, or leave them development-and-test-only? |
| **Why it matters now** | Each is the durable proof a payment was initiated. Without `module_payment_initiations` the disabled-application payment boundary is **inert in production by construction**: a module return cannot be told from a new transaction, and refusing it would turn an outstanding migration into a lost payment. Starting a payment is refused either way. |
| **Recommendation** | Promote `module_payment_initiations` and `plan_purchase_intents`. Both are additive, both are written only by first-party code, and `GateFSchemaGuard`'s pattern exists for exactly this. `order_gateway_references` has no production writer, so promoting it buys nothing yet. |
| **Consequence of leaving them** | The payment boundary and the plan-intent binding stay inert in production. The code is correct and does nothing. |
| **Blocked** | Production effect of P06-2B's payment half, and F229's plan-purchase binding. |
| **Not engineering's** | A migration against production. |

### A3 — Scheduling `payments:reconcile`

| | |
|---|---|
| **The choice** | Should the reconciliation command run on a schedule, and at what cadence? |
| **Recommendation** | Hourly, **report-only** (no `--apply`), until one real provider handshake has been observed; then daily with `--apply`. |
| **Consequence of not scheduling** | A captured payment that activated nothing is found only when somebody runs the command by hand. |
| **Consequence of scheduling with `--apply` now** | No live Paytm transaction has ever been verified from this project, so the first real settlement would happen unattended. |
| **Blocked** | Nothing. The command exists, is committed, and is safe to run by hand. |

### A4 — `PAYTM_CALLBACK_ENABLED`

| | |
|---|---|
| **The choice** | Open the Paytm provider callback route? |
| **Needs** | One real sandbox payment driven by somebody holding Paytm credentials. **External dependency, not a judgement.** |
| **Recommendation** | **Do not open it: leave `PAYTM_CALLBACK_ENABLED` at the shipped empty value**, so the route stays closed, until one real sandbox payment has been driven by somebody holding Paytm credentials. Re-measured 2026-12-02 so this does not rest on a stale reading: `config/payments.php` reads `env('PAYTM_CALLBACK_ENABLED', '')`, so the shipped default is an unambiguous "not yes" and nothing is open today — the row's premise holds. This is the most reversible option and it creates nothing new. **The cost is the one the row already names and it does not shrink by waiting:** the provider-callback path stays unverified end to end, so whenever Paytm is first sold as a rail the first real settlement is also the first execution of that handler against a live provider, and a signed *synthetic* response cannot establish the provider's own field names or signature ordering. `Blocks: IMPLEMENTATION` — agreeing with the row's "Blocked", and naming which half blocks what: your *judgement* blocks nothing here, the *credential* blocks the verification. |
| **Blocked** | Verification of the provider-callback path end to end. The code path is built, reviewed and tested against a signed synthetic response. |

---

## B. Financial and data policy

### B1 — Should a late payment ever auto-apply? (`ENTITLEMENT_MOVED_ON`)

`assignPlan()` SETS the plan. So applying a three-day-old payment is not "recording a purchase",
it is **changing what the buyer currently holds**: a measured case downgraded a buyer who had since
bought a dearer plan and switched off two of their three stores.

This paragraph said *"it does not accumulate"* until `J28` was ruled on (2026-12-02), and the
correction makes this question **more** pressing rather than less: a same-plan renewal now measures
from the buyer's own unexpired expiry, so a late auto-apply of a payment for the plan they already
hold would add a whole further period. The reconciler refuses such a settlement today and records
it; nothing auto-applies.

Current behaviour refuses and records. **Recommendation: keep refusing**; a person decides per case,
and `--acknowledge-intent` now lets them close it on the record. Deciding "auto-apply" would require
a rule for what happens to the entitlement the buyer already has, which is a commercial policy.

**Blocked:** nothing. **Not engineering's:** the rule itself.

### B2 — `product_variants.store_id` is nullable and has been measured drifting (GAP-237)

`ProductController:2873-2895` records an operator's no-op save stamping `store_id = 1` on a
**store-7** product's variants, and names the store-scoped readers that then stop seeing them — one
of which a drifted row *outlives the deletion of its own store*. The application holds **two
contradictory policies**: `productOfCartLineStore()` deliberately accepts a NULL `store_id` and
refuses "only a provable mismatch", while every other reader refuses NULL outright.

| | |
|---|---|
| **The choice** | Is a NULL or drifted `store_id` a provable mismatch or not? One answer, applied to every reader. |
| **Measure first** | `select count(*) from product_variants v join products p on p.id = v.product_id where v.store_id is null or v.store_id <> p.store_id` — needs a production replica. |
| **Recommendation** | Treat it as NOT a mismatch (follow `productOfCartLineStore`), and derive the store from the parent product, which is what the GAP-131 fix now does for `cart_check_guest`. |
| **Blocked** | A consistent policy across the readers. The one handler that mattered is already safe. |
| **Not engineering's** | Backfilling the column — a data repair on a live table. |

### B3 — The order↔wallet axis of P04-FIN-04

Needs `report-settlement-entitlement.php` run against a **restored copy of production**.
**External/operator dependency.** The reconciliation surface it shares a row with is built.

**Recommendation.** Do not bring a production copy here, and do not let that stand in for a deferral: have the operator run the committed `report-settlement-entitlement.php` **in the production environment** and return only its aggregate output. Verified 2026-12-02 — the script is present at `tests/Support/Security/bin/report-settlement-entitlement.php`, so nothing further is engineering's and the remaining input is an operator action, not a judgement. This is the only option that creates nothing new: restoring a copy into a development container is forbidden while incident #120 is unresolved, so it is not a real alternative to be weighed against this one. **The cost:** the order↔wallet axis stays unmeasured until somebody with production access runs it, so `P04-FIN-04` cannot be dispositioned, and a settlement reconciliation that has never met real data would go live on synthetic evidence alone. `Blocks: RELEASE` — nothing in development waits, because the reconciliation surface it shares a row with is built; but a money reconciliation whose real-data reading has never been taken should not be relied on at release.

---

## C. Authorization decisions that change what a live user can do

### C1 — GAP-003 / the `AddCustomer` permission gate

Gating it would make a **shipped Flutter endpoint start refusing** for staff who can use it today.

**Recommendation:** gate it, operator-first, returning 403 (never 401 — the app force-clears its
session on a 401). The create side of the same resource is already gated on `Manage Customer`, and
the *delete* side is not, so one staff member can currently delete a customer they cannot create.
That asymmetry is the stronger argument for gating than the row itself.

**Blocked:** GAP-003's remaining half.

### C2 — GAP-218 / should the operator be ADMITTED to the abandoned-cart show and send legs?

The four legs now **refuse** an operator who has chosen no store (GAP-077, committed). That is pure
narrowing and needed no decision. The open question is the opposite: should the platform operator be
*admitted* to those legs at all, as they are to the list leg?

**Recommendation:** yes for the read (`show`), no for `destroy` and the two send legs — admitting the
operator to a list is not admitting them to a delete or an outbound message, which is what
`MarketingScreenAccess`'s own docblock already says.

**Blocked:** nothing. Refusal is in place either way.

### C3 — GAP-044 / D10: may a holder of `Manage Store Setting` alone write four specific names?

Recorded as blocked on an owner decision since 2026-10-22; the decision exists in
`15-DEFERRED-OWNER-DECISIONS.md:299` but the ledger row was never updated. **This may already be
answered** — it needs reading against that record rather than re-asking.

**Recommendation.** **No recommendation is owed and none is offered, because this is already answered — and the entry's own "This may already be answered" is now confirmed rather than suspected.** Measured 2026-12-02: the `D10` row in `docs/development/phase-1/15-DEFERRED-OWNER-DECISIONS.md` (still at the cited `:299`, so that citation has not rotted) carries the owner's answer verbatim — **"preserve the existing delegation — any holder of `Manage Store Setting` may edit permitted store JS/CSS and analytics; do not narrow it to the owner or invent a new mandatory permission"** — with five conditions attached: tenant ownership, authentication, CSRF, no crossing into another merchant's or the operator's origin, no server-side secrets, and the delegation risk documented. The same file's "Two places where a final decision contradicts what this project had concluded" records that this is the **opposite** of the narrowing this project had recommended, so there is nothing left to weigh and the answer must not be re-derived from engineering's preference. What remains is engineering verification, and `MASTER-PLAN-GAP-REGISTER.md`'s `GAP-044` row already says exactly that. **The cost of the answer, stated because accepting it means accepting the cost:** nothing is narrowed, so a `Manage Store Setting` holder can place script on a payment-bearing page by design — D10 requires that risk to be *documented*, not removed. `Blocks: NOTHING` — no owner decision is outstanding; `GAP-044` stays PARTIALLY IMPLEMENTED on engineering's verification of D10's five conditions and the stale ledger row.

---

## D. Marketing, consent and analytics policy

### D1 — GAP-226 / recovery nudges: transactional or promotional?

The pipeline detects, deduplicates and queues, and **sends nothing, by owner decision**. Two
switches are off: `marketing_consent.enforcement` (D8) and `marketing.nudge_min_interval_seconds`
(GAP-219).

Two parts: **(1)** is a recovery nudge transactional (may send once consent enforcement is on) or
promotional (also needs the cadence)? **(2)** when sending is approved, how is the existing backlog
released — all at once, only candidates newer than a date, or not at all? The queue keeps
`detected_at` precisely so this is a choice: on a store with a year of history, releasing everything
would message every basket ever abandoned.

**Blocked:** all outbound recovery messaging. Engineering has nothing further to do without (1).

**Recommendation.** **On (1) engineering recommends none, because classifying a recovery nudge as transactional *is* the consent decision** — it decides whether this platform may message a shopper who has recorded no permission, which the standing rule at the top of this file reserves to you. Re-measured 2026-12-02 so the recommendation does not rest on a stale reading of the two switches: `config/marketing_consent.php` ships `enforcement => env('MARKETING_CONSENT_ENFORCEMENT', 'off')` and `config/marketing.php` ships `nudge_min_interval_seconds => env('MARKETING_NUDGE_MIN_INTERVAL_SECONDS', null)`, so both are off exactly as the entry says. The smallest safe interim posture is to leave them there: the pipeline keeps detecting, deduplicating and queueing, and sends nothing. **On (2), the backlog, engineering does recommend one of the entry's own three options, because it rests on a mechanism rather than on a preference: "only candidates newer than a date", the date being the day you approve sending.** The queue already stores `detected_at`, so that cut-off needs no new mechanism and no new concept, and for today's backlog it produces the same outcome as "not at all" while leaving the forward case open. **The cost of both halves, named:** no shopper is recovered at all while (1) is unanswered; and under the dated cut-off every basket abandoned before your approval is never recovered — a one-time, permanent loss of whatever that backlog is worth, chosen deliberately over messaging people whose baskets are up to a year old. The classification in (1) remains yours. `Blocks: IMPLEMENTATION` — agreeing with the entry's own "all outbound recovery messaging; engineering has nothing further to do without (1)".

**ANSWERED 2026-12-02 — PROMOTIONAL, AND A DATED CUT-OFF.** (A bolded paragraph rather than a second
`### D1` heading, for the reason `J43`'s answer gives: a duplicate id makes one entry un-findable by
its own number, and `OwnerDecisionPackageIntegrityTest` refuses one.)

The ruling: *"Classify abandoned-cart recovery nudges as **promotional by default**. Respect explicit
consent, opt-out and applicable legal requirements. **Release only eligible candidates detected after
the approved activation point. No retrospective bulk sending.**"* So **(1)** is promotional — the
opposite of the classification that would have let a nudge send on consent enforcement alone — and
**(2)** is the dated cut-off, which engineering had recommended because it rests on `detected_at`
rather than on a preference.

**What was built, and it is a decision class with no transport.** `App\Support\Marketing\RecoveryRelease`,
plus one configuration key: `marketing_consent.recovery_activation_at`, **shipped unset**. The
verdict for one queued candidate is one of six, asked in a fixed order: no approved activation point ·
detected at or before it · consent enforcement off · no approved cadence · no address · no recorded
consent · eligible. **Nothing sends**, and the ruling authorised no sender, so `GAP-226`'s release
step stays open.

**THE ACTIVATION QUESTION IS ASKED FIRST AND UNCONDITIONALLY, WHICH IS WHAT MAKES THE REFUSAL
PERMANENT.** A candidate detected before the approved point is not *waiting*; it can never become
eligible. Driven across five configuration combinations — nothing set, consent reporting, consent
enforced, cadence only, both — with an explicit grant on file for the very address, and the verdict
does not move. Asking it after the consent and cadence gates would have made the backlog releasable
by loosening either, which is exactly the retrospective bulk send the ruling forbids; that
re-ordering is a mutation in the group and is caught.

**"PROMOTIONAL BY DEFAULT" WAS BUILT AS AN INVERSION, NOT A LIST.** `messageClassFor()` answers
`MessageClass::Marketing` for every kind, **including a kind that does not exist**, and the test
drives a spelling no `RecoveryCandidates::KINDS` entry carries. A `match` over the known kinds with a
transactional fallback would make a recovery kind added next year consent-free by omission; that
mutation is in the group and is caught. This is deliberately the opposite ruling from
`MessageClass`'s own *"THERE IS NO DEFAULT"*, and the two are consistent: inside the recovery
pipeline every message is a win-back by construction, so the safe answer is known in advance,
whereas in the general mail seam a guess either stops receipts or leaks promotions.

**A REAL DEFECT WAS FOUND BY THIS WORK'S OWN TEST AND FIXED.** The first form of
`activationPoint()` read the key with `CarbonImmutable::parse()` inside a `try/catch`.
`parse('0000-00-00 00:00:00')` — MySQL's zero-date, which MySQL itself writes outside strict mode —
does **not** throw: it answers `-0001-11-30`, year minus one. That is before every row in the table,
so the whole queue would have read as post-activation and therefore **eligible**: `D1`'s
retrospective bulk send, arriving through a parse quirk rather than through a decision.
`parse('2026-13-45 99:99:99')` is the same shape. The reader now enumerates the five **accepted**
spellings and refuses everything else, which is the project's safe-set rule applied to a value
rather than to a census — a list of bad spellings would have been short by exactly this one.

**A SECOND CORRECTION CAME FROM A CENSUS NOBODY IN THIS LANE OWNS, AND IT CHANGED THE DESIGN RATHER
THAN BEING WAVED THROUGH.** The first form asked `MarketingSendGate::decide()` for the per-address
consent question. `ConsentLedgerCensusTest` flagged it as a third `->decide()` caller, and the flag
was substantively right: `decide()` answers **allow** in `report` mode — that is the whole point of
report mode, and it is correct for a live pipeline under observation — so a release authority reading
it would have recorded "consent verified" when consent was merely being observed. The class now reads
`ConsentLedger::stateOf()` and `ConsentState::permitsMarketing()`, the path that census's own
docblock names as sanctioned, and `RecoveryRelease.php` is registered in `GATE_MODE_READERS`, a list
that still holds it to the `->decide()` ban **and** to naming no sender. Adding it to `GATE_CALLERS`
would have been the evasion and is recorded as rejected in that file.

**OPT-OUT IS RESPECTED AND THE TEST CAN SEE IT.** The four ledger states give three different
answers: silence and a withdrawal and a suppression all refuse, an explicit current grant permits, and
a suppression outranks a later opt-in. A mutation reading "anything but silence" as permission — which
releases every withdrawn and suppressed address — is caught, and it is the one a weaker test could not
have seen: a case driving only "no record" against "granted" cannot tell `permitsMarketing()` from
`!== None`.

**A PHONE CHANNEL CANNOT REACH THE ELIGIBLE VERDICT AT ALL,** and it is asked before the ledger
rather than after. While `marketing_consent.phone_identity_canonical` is false, `0912345678` and
`963912345678` are one handset and two keys, so a withdrawal recorded under one spelling does not
*bind* a send addressed under the other — which means the ledger's answer is not evidence in either
direction. A distinct verdict says so instead of guessing.

**THE MERCHANT SURFACE TELLS THE TRUTH IN BOTH DIRECTIONS.** `/recovery-queue` prints either *"No
start date for automatic follow-up has been approved yet"* or the approved date **and the number of
queued rows that can never be followed up automatically**. The count is measured against the table
with the store stated — the list is paginated at 50, so counting the rendered rows would have answered
"of the fifty shown" — and it is **zero** when nothing is approved, because with no activation point
every row is held for want of an approval, which is reversible, and calling that *permanent* would
tell a merchant their queue is dead when it is merely unapproved. Both strings are in `en.json` and
`ar.json`. A mutation dropping the store predicate is caught by a second store's rows.

**Evidence:** 18 cases in `tests/Feature/Marketing/RecoveryReleaseEligibilityTest`, 3 added to
`RecoveryQueueScreenTest`; `tests/Feature/Marketing` + `tests/Unit/Marketing` = 406 passed, 1,819
assertions; 16 mutations in `tests/Support/bin/mutate-d1-recovery-activation.py` — 15 caught, **one
declared survivor**, measured: on PHP 8.3.6 `createFromFormat('!Y-m-d\TH:i:sP', '…Z')` succeeds, so
the explicit `Z` format is redundant on this build. It is **kept** rather than deleted, because that
is one build's parser edge and this project has had a required CI job go red on exactly such a pin;
the harness checks the equivalence in both directions, so a build whose `P` stops taking `Z` turns
that mutation CAUGHT and fails the run.

**Still open:** the release step itself, and therefore `GAP-226`. `D1` authorised a classification
and an eligibility rule; it authorised no sender, and none was built.

**Status: ANSWERED (1) and (2) (2026-12-02). Nothing sends. The activation point ships unset, so no
candidate is eligible today.**

### D2 — GAP-225 / threshold alerts: delivery, and trend/anomaly/forecast

**(a)** The alert is written to `store_notifications` with `push_sent => false` and sends nothing. Is
it transactional (may send while D8 enforcement is off) or must it wait for the consent framework?
**(b)** A trend needs a baseline, an anomaly a notion of normal, a forecast a model — each is a
business policy, and the requirement row names inventing one as the trap. Engineering has already
built the comparison, the configuration surface, the schedule and the deduplication.

**Recommendation.** **On (a), the most reversible option that creates nothing new: leave delivery off.** The alert keeps being written to `store_notifications` with `push_sent => false` — verified 2026-12-02, `App\Services\StoreNotificationService` writes that literal at six sites — and nothing is dispatched, so no classification is made and none has to be. What stays unbuilt is the alert's whole point: a merchant learns about a threshold crossing only by opening the panel, which makes it a record rather than an alert. One measured fact is worth having before you rule, because it narrows the question rather than answering it: `config/marketing_consent.php`'s own docblock states that *"transactional and operational messages never reach the store at all"*, so the consent gate already exempts that category — the decision is therefore not whether to build an exemption but whether a merchant-addressed threshold alert belongs inside it, and that classification is a consent decision and yours. **On (b) engineering recommends none, because a baseline, a notion of normal or a forecast model is precisely the business definition the requirement row names as the trap.** Interim posture: keep shipping only the comparison against a number the merchant set themselves, and ship no trend, anomaly or forecast until a definition exists to build against. **The cost:** the trend/anomaly/forecast half of the requirement stays unbuilt and visibly open, and merchants get thresholds they must come looking for. The choice in both halves remains yours. `Blocks: IMPLEMENTATION` — (a) blocks delivery and (b) blocks the analytics half; the comparison, the configuration surface, the schedule and the deduplication are already built, so nothing else waits.

**ANSWERED 2026-12-02 — (a) DELIVERY STAYS OFF; (b) BUILD THE INFRASTRUCTURE AND TELL THE TRUTH.**
(A bolded paragraph rather than a second `### D2` heading, for the reason `J43`'s answer gives.)

The ruling: *"Preserve the original alerting, trend, anomaly and forecasting scope. **Build
configurable infrastructure and truthful indicators.** Do not invent unsupported forecasts, business
thresholds or default recipients. Keep outbound delivery disabled until approved configuration
exists."*

On **(a)** that agrees with the recommendation: nothing is dispatched, `push_sent => false` stays,
and the recipient/channel question now has a place to be answered — `J42`'s
`platform_operations.recipients` and `delivery_channel`, both shipped empty, with
`PlatformOperationsControls::deliveryIsWired()` a hard-coded `false`. On **(b)** it **overrules** the
recommendation of *none*.

**AND THE THREE ARE NOT THE SAME KIND OF THING, WHICH IS THE WHOLE DESIGN.** Collapsing them into
one "insight" would have forced a policy on the two that need one, so each is answered at its own
honesty level:

| limb | needs a policy? | shipped answer |
|---|---|---|
| trend | **no** — "this window against the preceding window of equal length" is arithmetic | **really computed**, a real number |
| is that change significant? | yes — *"20%? against last week?"* | `NOT_CONFIGURED`, and the trend is shown **without a verdict** |
| anomaly | yes, **twice** — how many prior windows are normal, and how far from normal is unusual | `NOT_CONFIGURED` until **both** are set; it never answers *normal* |
| forecast | a model, and there is none | `NOT_SUPPORTED`, and it can never carry a figure |

**THE LOAD-BEARING INVARIANT:** *only a `COMPUTED` reading may carry a value*, enforced in a
constructor. The way a figure like this misleads is not a wrong number — it is a **plausible** number
standing in for an absent one: a forecast with no model answering `0.0`, an anomaly check with no
baseline answering *normal*, a trend with no prior period answering *flat*. Each reads on a screen
exactly like a real measurement, and each is the invented figure `D2` forbids.

**THE MUTATION RUN FOUND THE INVARIANT ITSELF UNTESTABLE, AND THAT IS THE MOST USEFUL THING IN THIS
SLICE.** Deleting **either** half of it left every case green, because the four factories each pass a
constant — `computed()` a value, the other three `null` — and the constructor was private, so no
caller could violate the pairing. The guard was unreachable: *"a check that cannot fail is a trap,
not depth"*, in the project skill's own words. The fix was not a bigger test but a **reachable
guard** — `of()` is now the one named constructor and is public, the factories delegate to it, and
all four hostile pairings are driven with the two legitimate ones as a premise. That also makes it a
real control rather than a test hook: a reading reconstructed from stored data arrives as a
`(state, value)` pair from outside, which is exactly where the two can disagree with nothing else to
notice.

**`NO_BASELINE` IS A SEPARATE STATE FROM `NOT_CONFIGURED`, AND `NOT_SUPPORTED` FROM BOTH.** *"I have
no history to compare with"*, *"nobody has decided what unusual means"* and *"nothing in this product
can answer this"* are three different facts, and collapsing them hides which one a merchant can act
on. The forecast is `NOT_SUPPORTED` precisely so a merchant does not go looking for a setting that
does not exist — and a configured model **name** still produces no forecast, with the explanation
naming it, so an operator who set the key learns why nothing happened instead of assuming it was
ignored.

**CONFIGURATION IS THE MERCHANT'S, IN `settings`,** which is the mechanism `ANA-009`'s floor half
already established: no new table and no migration. These are judgements about one merchant's own
business, so a platform-wide value would be the invented business threshold `D2` forbids — one number
standing in for every store's idea of a quiet week. The one platform key is
`analytics_movement.forecast_model`, because *which models exist* is not a merchant's decision; it is
null and `MetricMovement::MODELS` is empty.

**A ZERO IS REFUSED IN ALL THREE SETTINGS,** and each zero is the one that cries wolf: zero baseline
windows is no baseline, a zero deviation makes every figure unusual, a zero significance makes every
change a drop. The `OPS-003` policy prices that failure as *"trains an operator to ignore the log"*.
A zero is also far likelier to be an unset field an `empty()` turned into a number.

**THE MERCHANT SEES IT.** `/analytics` carries a *Trends, unusual figures and forecasts* card with
the three fields and the three readings' own explanations, including the sentence that does the real
work: *"Nothing is called unusual here... **This is not a statement that the figure is normal.**"*
Without the card the infrastructure is unreachable by the person whose judgement it encodes, and an
invisible truthful indicator is worth nothing. `POST analytics/movement` carries the same
`ReportPermission` as the floor's own write, named explicitly in `ACTIONS` rather than relying on the
fail-closed fallback, because a write that decides what the store calls a drop must not be reachable
by somebody who cannot read the figures it is about.

**Evidence:** 23 cases in `tests/Feature/Reports/MetricMovementTest`, 6 in `MetricMovementScreenTest`;
`tests/Feature/Reports` + `tests/Unit/Metrics` = 387 passed, 8,048 assertions. 12 mutations in
`tests/Support/bin/mutate-d2-metric-movement.py`, **ALL CAUGHT**, no declared survivors — two
survived the first run and both were the invariant, as described above. Bilingual: 21 `en.json`/`ar.json`
pairs; `app.debug` off.

**Still open:** delivery, which `D2` itself keeps closed, and the anomaly VERDICT for a particular
figure — this slice answers *what counts as unusual* and deliberately not *is this figure unusual*,
because judging one figure needs the baseline's own history and a second place the metric layer is
read is how an alert comes to disagree with the screen a merchant checks after receiving it. The
reader imports nothing but `Setting`, asserted as a safe set.

**Status: ANSWERED both halves (2026-12-02). Nothing is delivered. The trend is real; the
significance, the anomaly rule and the forecast all say truthfully that they do not know.**

### D3 — GAP-224 / the Arabic catalogue

68 vendored module catalogues redefine 1,589 of our keys, **1,126 with different Arabic**, much of it
wrong in sense (`"Print"` → *a printing press*). Measured favourable: **our catalogue wins**, so
those are inert wherever we define the key. The live exposure is keys only a module defines —
**753** in `LynomiaChat`, 5 in `LandingPage`.

**The choice:** commission an Arabic review of (a) the 758 module-only keys that render today, and/or
(b) the 1,126 shadowed ones that render only if our entry is removed? Retranslating is a bilingual
content review and would mean inventing wording for vendored modules this project must not edit.
**Engineering can add a CI census pinning the 1,589 overlap so a new disagreement is seen** — that
needs no decision and is the recommendation.

---

## E. Acceptance and evidence

### E1 — GAP-078 / does 24 premium-verified surfaces of 295 satisfy the premium objective?

The owner saw 96 captures of 24 surfaces. The other 225 "redesigned and verified" surfaces were never
put to the owner for a judgement on whether they meet the premium bar. **The choice:** accept, or
name the areas owed a second premium pass.

**Recommendation.** Take the entry's second option — **"name the areas owed a second premium pass"** — rather than accept. The evidence basis is 96 captures of 24 surfaces, so accepting the premium objective as met would put your name on a judgement about 225 surfaces nobody has shown you; that is exactly what §4.1 means by keeping human acceptance a separate state from engineering completeness. Engineering cannot accept on your behalf and does not propose to — what it can say is which of the two options the evidence supports, and it supports naming. Re-measured 2026-12-02: `MASTER-PLAN-GAP-REGISTER.md`'s `GAP-078` row still reads PARTIALLY IMPLEMENTED on exactly this basis and still names this question as its next action, so the entry is current and not stale. **The cost, and it is real:** naming a second pass creates capture and review work on a Phase 2.5 surface that is not authorised to start, so the areas would be named now and worked later, and `GAP-078` stays open meanwhile; accepting instead costs nothing today and cannot be withdrawn once a premium claim rests on it. `Blocks: RELEASE` — no engineering waits either way, but no premium-objective claim can be made until you answer.

### E2 — GAP-062 / GAP-084 / Flutter visual evidence

No Flutter screen of this app has ever been rendered and seen by anyone or anything in these
containers; goldens cover 2 widgets of 75 surfaces. **Route 2 (an Android emulator in CI) needs no
owner decision** and is the recommendation. The alternative is to record explicitly that Flutter
evidence stops at the widget harness.

### E3 — The security attestation's human checklist

**Must stay red.** It requires a person to work `.github/SECURITY-DIFF-REVIEW.md` and leave a marker
recording **who** gave it. An agent typing that marker would defeat the control rather than satisfy
it. It is not a required CI job and blocks nothing in development. **No decision is requested here —
this entry exists so nobody mistakes it for one.**

**Recommendation.** **Engineering recommends the entry's own answer and no other: it must stay red, and a person must work `.github/SECURITY-DIFF-REVIEW.md` and leave the marker recording who gave it.** There is no option to weigh here. The only alternative on the table is an agent or a script writing that marker, and **that would be a falsified security approval rather than a satisfied control, so it is never recommended, at any schedule cost.** Verified 2026-12-02: the checklist is present at `.github/SECURITY-DIFF-REVIEW.md` and `.github/workflows/ci.yml` carries the attestation gate with its enforcing/report-only split, so the control exists and behaves as the entry describes. **The cost:** the attestation stays red for as long as no named person works it, and because it is not a required CI job that costs nothing in development — what it costs is that no release may truthfully claim a security sign-off, because none has been given. `Blocks: RELEASE` — this extends the entry's "blocks nothing in development" rather than contradicting it: development is unaffected; a release-time security claim is not.

### E4 — GAP-231 / GAP-232 — two recovered requirements whose scope cannot be read from their text

`ADM-001` ("a comprehensive platform command dashboard"): an operator dashboard and
`/platform/analytics` exist. Does `ADM-001` describe what exists, a superset, or a replacement?
Engineering cannot tell from the recovered one-line text.

`ADM-002` ("a Store 360° space"): **not located** — zero hits across `app/`, `resources/`, `routes/`
and `packages/workdo/`. Phase 06 scope, not started.

**MEASURED 2026-12-02 — `ADM-002`'s "not located" IS NOW STALE. The old reading is left above deliberately, because it is why the question was asked.** Re-run today over the same four trees the sentence above names: **10 files**, and it is a deliberate implementation rather than an incidental name — `app/Support/Operator/StoreThreeSixty.php`, whose own docblock names `ADM-002` and quotes the recovered text «مساحة Store 360° لمراجعة حالة كل متجر وإدارته من أنظمته الأصلية»; `app/Http/Controllers/StoreThreeSixtyController.php` (`index`, `show`); `resources/views/superadmin/store_360_index.blade.php` and `store_360.blade.php`; the routes `platform/stores` and `platform/stores/{store}`; `App\Http\Middleware\PlatformOperatorOnly`; `App\Listeners\SuperAdminMenuListener`; and both `resources/lang/en.json` and `resources/lang/ar.json`. This file's own INDEX §6 already lists "the Store 360 screens" among the surfaces newly owed human acceptance, so the package was internally inconsistent on this point.

**Recommendation.** Two parts, and the measurement changes the second. On `ADM-001`, rule that it **describes what exists**, with `J35`'s decision queues as the one named open increment: the recovered text is a single line, nothing in it asks for a replacement, and an operator dashboard plus `/platform/analytics` are both built and in use. On `ADM-002`, **do not rule on "not started" — rule on what shipped.** The live question is no longer whether it is in scope but whether the read-only space that now exists satisfies the recovered text's last clause, «وإدارته من أنظمته الأصلية» — and engineering recommends accepting that reading, because `StoreThreeSixty`'s docblock treats that clause as the load-bearing one: it reads state and writes nothing, handing the operator the **existing** route into each subsystem rather than building a second operator-side editor, which would be the parallel system the clause argues against. **The cost of both, named:** the "describes what exists" reading closes `ADM-001` against surfaces you have not accepted — this file's `E6` and INDEX §6 list them — so coverage would be claimed on engineering's reading of a one-line text, which is the reason it needs your word and not ours; and accepting the read-only `ADM-002` means no operator-side write surface is ever built, so an operator who must change something uses impersonation, which is `J30`'s own open door. `Blocks: IMPLEMENTATION` — agreeing with the entry's "engineering cannot tell from the recovered one-line text", which is an implementation blocker for any increment; nothing looks blocked today only because what was built was built to the narrowest defensible reading.

---

### E5 — What should an Arabic store name become in a URL? (audit §3.1, stage 4)

| | |
|---|---|
| **Settled already, not asking** | The defect is fixed. `User::slugs()` no longer hands out `-` or an empty slug for an Arabic name; it falls back to `store-<uniqid>`, which is the fallback the function already shipped. The audit authorised stage 4 directly ("worth doing on its own merits ... whether or not numeric subdomains ship"). |
| **The choice** | Should an Arabic name be TRANSLITERATED instead — `متجر سوريا` → `mtjr-swrya` — rather than replaced with an opaque `store-a1b2c3`? |
| **Why it is yours** | It decides what a merchant's public URL looks like. Engineering must not pick a URL scheme. |
| **Evidence it was the original intent** | `User::slugs()` carries a commented-out `transliterator_transliterate('Any-Latin; Latin-ASCII', ...)` on the line above the pass that strips Arabic. Somebody meant to transliterate and the line was disabled. |
| **Consequence of transliterating** | Readable, name-bearing URLs for Arabic merchants. Needs the `intl` PHP extension present in production, and transliteration of Arabic to Latin is lossy and ambiguous (`سوريا` → `swrya`), so two different names can still collide. |
| **Consequence of leaving it** | Arabic merchants get `store-a1b2c3`: unique, routable, and meaningless. Latin-named stores keep readable slugs, so the two groups are treated visibly differently. |
| **Blocked** | Nothing. The breakage is fixed either way; this is the aesthetic. |
| **Related, and genuinely blocking a bigger thing** | §8(c) and §8(d) of the audit — whether the numeric subdomain supersedes discovery recommendation D-08(a), and the cookie-domain question that would log every session out at stage 3. Those are untouched and still the owner's. |

### E6 — Acceptance of the two platform screens (added with this batch)

Neither `/superadmin` platform-revenue nor platform-resources has been seen by the owner. They are
operator-only, they are additive (no existing screen changed), and they are covered by 93 tests, so
nothing is blocked by the absence of acceptance — but **GAP-192 cannot be closed without it**, and
the figures are the platform's own revenue, which is exactly the kind of number worth one human
reading before it is relied on.

**Recommendation.** **Do not accept these two screens on the evidence that exists: take the captures first, then accept or name what is owed.** This file's own INDEX §6 lists the newly-owed surfaces as "asserted bilingual in content with no colour declared and no side pinned, **none** put through the compositing contrast harness with `APP_DEBUG` off", so an acceptance today would rest on evidence that was never taken — and `CLAUDE.md` records that a harness run with `APP_DEBUG` on reports findings that are not in the product at all. Verified 2026-12-02: both screens exist and are reachable, `resources/views/superadmin/platform_revenue.blade.php` and `platform_resources.blade.php` behind `platform/revenue` and `platform/resources` in `routes/web.php`, so what is owed is the capture set and not the screens. The smallest sufficient set is the four combinations (AR/EN × light/dark) per screen with `APP_DEBUG=false` — the same standard you attached to `D-25` on 2026-11-30. **The cost:** `GAP-192` stays open until you look, and the capture work is real; accepting without looking costs nothing today and means the platform's own revenue figure is relied on without one human having read it. `Blocks: RELEASE` — agreeing with the entry's "nothing is blocked by the absence of acceptance", and naming the release side the entry names itself: `GAP-192` cannot be closed.

## F. First-party module behaviour

### F1 — LynomiaChat's six self-scheduled reconcilers keep running for a switched-off module

For a bundled first-party integration that is probably right. It is a decision and it is unstated.
**Recommendation:** leave them running and say so in the module's record, since a chat integration
going silent mid-conversation is worse than one that keeps reconciling.

## G. Decisions raised by the 2026-11-25 admin-API and storefront gating batch

These three came out of fixing nine authorization families in one batch. All three are cases where
**engineering could pick an answer and must not**, because each one either contradicts a decision
already taken on the merchant web, invents a rule the platform does not have, or changes a payload a
shipped client reads.

### G1 — The admin API now admits the platform operator to coupon, tax and shipping writes. The merchant web refuses them on all nine.

| | |
|---|---|
| **Where it stands** | Nine handlers were gated in this batch: 3 coupon writers (P4-F065) and 6 tax/shipping writers (P4-F075). The gate is the project's standard two-limb shape, which means `MerchantPermissions::allowsAny()` — and that returns `WILDCARD` for the platform operator, so **the operator is admitted**. |
| **The contradiction** | On the merchant web, the operator is **refused on all nine**. Two different reasons, and the difference matters: `ShippingController::shippingWriteRefusal()` refuses them **by name**, consistent with the F157 coupon precedent the owner set on 2026-10-28 — a deliberate decision. `TaxController` refuses them as a **by-product** of bare `isAbleTo()` with no operator limb (`:50`, `:172`, `:218`) — nobody decided that; it is the shape of the call. The independent review drew this distinction and it changes the question. |
| **The choice** | (a) Admit the operator on the API, and fix the web to match — i.e. treat F157 as superseded. (b) Refuse the operator on the API, matching the web and extending F157 to tax and shipping. (c) Admit on the API, refuse on the web, deliberately, and record why two surfaces differ. |
| **Recommendation** | **(b).** F157 is an existing owner decision about exactly this question (may the platform operator write a merchant's commercial terms), and the API should not quietly reverse it. It is also the conservative direction: refusing is reversible, whereas admitting leaves writes in merchants' ledgers. |
| **Why it is yours** | F157 was an owner decision. Engineering cannot overturn it by porting a different default into a second surface. |
| **What is blocked** | Nothing is blocked — the nine handlers are gated and tested either way. But **two test names currently carry the open question rather than an answer**: `test_the_platform_operator_still_writes_coupons_PENDING_AN_OWNER_DECISION` and `test_the_platform_operator_still_writes_PENDING_AN_OWNER_DECISION`. They were renamed because their old names read as an APPROVAL of behaviour the owner had explicitly withheld on the other surface. On answer (a) or (c) they lose the suffix; on (b) the expectation flips and the web gains a named refusal for tax. |

### G2 — What may a storefront product payload contain? It currently includes `products.cost_price` and a `users.email`.

| | |
|---|---|
| **Where it stands** | GAP-233 closed the CROSS-TENANT read on `product-detail`/`product-detail-guest`. It did **not** close what the endpoint serves at the owning store's own slug, which any token holder may name. `Product` has no `$hidden`, so `$product->toArray()` includes **`cost_price`** — the merchant's margin — plus `created_by` and stock internals. The review payload also emits `user_email` from `Testimonial::UserData()`, a `hasOne(User::class, 'id', 'user_id')`: a **`users`** address, where `testimonials.user_id` defaults to **1** (the platform operator) and the storefront's own writer puts a **customers** id in it. |
| **The choice** | What belongs in a public product payload? At minimum: does `cost_price` leave the server at all, and should `user_email` be dropped, or sourced from the `customers` row the writer actually references? |
| **Recommendation** | Add `cost_price` to `Product::$hidden` and drop `user_email` from both twins. A reviewer's display name is the product requirement; their e-mail address is not, and `cost_price` has no storefront use at all. |
| **Why it is yours** | It is a payload contract on a storefront surface, and a shipped client cannot be redeployed alongside the server. Narrowing a payload is a compatibility decision, not a bug fix — which is why this was NOT folded into the tenancy fix. |
| **One thing to know before answering** | The GAP-233 control test currently **pins** the disclosure: `StorefrontProductDetailTenancyTest:258-263` asserts the merchant's e-mail IS present for a store's own review. That was a defensible scoping choice when the test was written, but it means a narrowing must edit that test — it will not simply go green. |
| **What is blocked** | GAP-244. |

### G3 — None of the three review handlers has a permission check. Should they?

| | |
|---|---|
| **Where it stands** | `DeleteReview` had **no predicate at all** and deleted any store's review for any bearer token (GAP-242, fixed in this batch with an ownership predicate). Its two siblings, `AddReview` and `UpdateReview`, have the ownership predicate but — like the fixed deleter — **no permission check**. So any staff member of the store can write and delete reviews. |
| **The choice** | Should the review handlers require a permission (e.g. a `Manage Testimonial` family), or is store membership the intended boundary for moderating one's own reviews? |
| **Recommendation** | Leave as-is for now and decide with the F113 family, not separately. A permission added to one handler of three invents a rule; added to all three it is a product decision about who moderates social proof, and it should be made once, with the name chosen from whatever the merchant web uses for the same screen. |
| **Why it is yours** | It is a new permission family, i.e. new product surface — not a port of an existing web gate, which is what every other row in this batch was. |
| **What is blocked** | Nothing. The destructive defect is closed; this is the residual policy question, recorded so it is not mistaken for an oversight. |

---

## What is NOT in this file, deliberately

- Anything engineering can decide. The `OrderList` owner-limb asymmetry, the storefront API's
  remaining unscoped reads, the **four remaining** ungated admin-API families (eight until
  2026-11-25; F106, F109, F065, F075 and F110 are now gated), the `substr`→`mb_substr` sweep and
  the missing `empty($store)` guards are all engineering and are in the gap register.
- Production deployment, credential rotation, live-host changes, repository visibility and merging
  the stacked PR chain. Those are owner actions, not decisions, and the standing restrictions already
  cover them.
- P1-SEC-81. Held local and unpublished **by owner decision**; nothing about it belongs in a public
  file.

## H. Decisions raised by the 2026-11-25 platform-revenue batch — **ALL THREE DECIDED 2026-11-25**

Raised from building `SaasRevenueFigures` (GAP-192 / `SAAS-007`) and from closing the second
fulfilment-state-machine door (GAP-135). Each was a case where engineering had already taken the
conservative half and the remaining half was a rule rather than a fix.

> **OWNER DECISION, 2026-11-25. All three approved, option A — with H3 carrying a staged second
> half.** Recorded verbatim as given:
>
> - **H1: Approved option A.** *Enforce Unlimited, Month and Year as the currently approved plan
>   duration values on creation and update. Do not silently rewrite historical values or introduce
>   new billing periods.*
> - **H2: Approved option A.** *Enforce the delivered-order backward-transition invariant centrally
>   in the existing fulfilment state machine. Preserve legitimate return and refund workflows,
>   idempotency, inventory integrity and existing approved client compatibility.*
> - **H3: Approved option A now, and option B with the appropriate Flutter release.** *Preserve the
>   current caller-specific response contracts until coordinated migration is safe.*
>
> Each entry below keeps the question and the options as they were put, so the decision can be read
> against what was actually asked, and adds what was implemented under it. **No entry is deleted
> once decided** — a decided entry that disappears leaves the next reader unable to tell an approved
> rule from an unasked one.

### H1 — What may `plans.duration` contain, and should the plan form enforce it?

| | |
|---|---|
| **Where it stands** | `Plan::$arrDuration` defines exactly three words: `Unlimited`, `Month`, `Year`. `plans.duration` is `$table->string('duration')->nullable()` — free text — and **`PlanController`'s validation for store and update does not mention `duration` at all** (it covers `name`, `price`, `max_stores`, `max_products`, `max_users`, `storage_limit`). The form is a `Form::select`, which constrains the UI and not the request. |
| **What it cost** | The platform-revenue producer branched `$duration === 'Year' ? $price / 12 : $price`, so every other spelling fell down the MONTHLY branch at its whole price. A plan priced 1200 a year reading `Yearly` reported MRR 1200 instead of 100 — a **twelvefold overstatement** of the platform's own revenue. |
| **Already done, and not needing a decision** | The READ side is closed. An unrecognised duration now goes to a named, visible `Duration not recognised` bucket with its reason, instead of being counted or dropped — the same refusal `Unlimited` and `plan_missing` already get. Deliberately **not** a synonym table mapping `Yearly`/`year`/`annual` onto `Year`: that is the producer inventing the figure it exists to stop inventing, and it is wrong the first time somebody adds a quarterly plan. |
| **The choice** | (a) Add `'duration' => 'required|in:Unlimited,Month,Year'` to `PlanController`'s store and update rules, so the three words become the contract. (b) Widen the vocabulary first — a quarterly or weekly plan is a product decision, and if one is coming the rule should admit it on the same day. (c) Leave the column unvalidated and rely on the read-side refusal, accepting that a bad duration silently removes a paying merchant from MRR until somebody looks at the bucket. |
| **Recommendation** | **(a)**, unless a new billing period is actually planned. It makes the existing three words enforceable rather than conventional, and it is the write-side counterpart of a read-side refusal that already works. |
| **Why it is yours** | It is a validation rule on plan creation — a contract change on the operator's own plan surface — and the vocabulary question ("are three periods the product's whole answer?") is a product decision, not an engineering one. |
| **What is blocked** | Nothing. Both figures are correct and tested either way; (a) stops bad data being written, it does not fix any figure. |
| **DECIDED 2026-11-25 — option (a)** | *"Enforce Unlimited, Month and Year as the currently approved plan duration values on creation and update. Do not silently rewrite historical values or introduce new billing periods."* So the three words in `Plan::$arrDuration` become the contract on both write paths, the vocabulary is NOT widened, and **existing rows carrying anything else are left exactly as they are** — the read side already reports them in their own named `Duration not recognised` bucket rather than guessing. |
| **IMPLEMENTED 2026-11-25, and one reading was chosen that the owner can reverse in a line** | The rule is on all **three** request-side writers — `store()` and **both** of `update()`'s rule arrays, since the branch is picked by the stored `$plan->price > 0` and a zero-priced plan takes the second one. The set is `array_keys(Plan::$arrDuration)`, never a literal. Nothing is migrated and nothing is auto-corrected. **The one judgement call, and why it was not left to the literal reading:** the edit form renders `Form::select('duration', $arrDuration, null, …)`, and measured on the rendered page a stored `Yearly` matched no option, emitted **no `selected` attribute at all**, and a browser therefore showed and submitted the **first** option — so an operator editing `max_products` on a legacy plan silently replaced `Yearly` with `Unlimited`, *accepted* by the new rule because `Unlimited` is approved. The decision's two clauses cannot both hold that way, so the form now shows each row **its own** stored value, labelled `(no longer offered)`, and the update rule accepts **that one value back from that one row** — read from the stored column, never from the request, so no request can introduce a billing period and a plan stored as `Month` still refuses `Yearly` while another plan legitimately carries it. Re-submitting the word already in the column writes nothing new. **If you meant the literal reading** — that a legacy row cannot be saved at all until its duration is corrected — say so and it is one `Rule::in` argument away; be aware it then blocks every edit to every other field of such a plan, and the only way out for an operator is to change a live plan's billing period, which is itself a material payments change. The deleted test case and this trade-off are stated in `tests/Feature/Saas/PlanDurationValidationTest`'s "Historical values" section header. |
| **Two adjacent corrections made at the same time** | `packages/workdo/LynomiaChat`'s staging fixture seeder wrote `'Monthly'`, which is not one of the three and which `SaasRevenueFigures` cannot read — a seeder uses `forceFill()` and bypasses both `$fillable` and request validation, so H1's rule could never have caught it. Corrected to `Month`. A second suggestion was **tried and withdrawn**: adding an `attributes` entry so the refusal reads `Duration` / `المدة` rather than the raw column name. `ArabicValidationMessagesTest::test_the_attributes_map_is_empty_in_both_locales` refuses it, and its reasoning is right — that map changes **every form in the platform at once**, which no cosmetic gain in one message justifies. The raw word stays. **Still open and not touched:** `plan_requests.duration` is a different table with no validation anywhere, `PlanRequestController` copies a plan's duration into it and then builds a dynamic property name from it (`$plan->{$duration . '_price'}`). |

### H2 — What may a DELIVERED order become? Two doors can still walk delivery backwards in two requests

| | |
|---|---|
| **Where it stands** | Both GAP-135 doors now compose the machine's two questions — `refusalForLeaving()` (may this row move at all: no, out of `TERMINAL`) and `refusalFor()` (is this target permitted). That closes the money path: `2 (CANCELLED) -> 0 -> 1 (DELIVERED)` was measured answering **200 then 200** and reaching the state `Order::product_return()` gates on before it REDUCES `final_price`; the first hop is now refused, so nothing composes past it. The same shape out of `3 (RETURN)` is closed with it. |
| **What is still open, measured on both doors independently** | **DELIVERED is not `TERMINAL`.** So `1 -> 0 -> 2` lands on the courier webhook, and `1 -> 7|8 -> 4|5|6` lands on the admin door, while each one-step move is refused. A cancel RESTORES STOCK, so the first path gives stock back for goods already delivered; the second un-does a delivery. Both are pinned as `test_MEASURED_*` cases asserting TODAY's behaviour, by this repository's `test_UNGATED_*` convention — whoever closes it inverts the assertion in the same change. |
| **Why engineering stopped here, and this is the part that makes it yours** | `PERMITTED[STATE_DELIVERED]`'s own comment says *"forward into the return workflow, or re-stamped. **Never backwards**"* — so the INTENT is already stated in the machine and the MECHANISM cannot express it. `PERMITTED` rows list WORDS, and no word targets Pending, 7 or 8. Closing it therefore needs either an ordering over the state integers (which they do not carry: 2 is cancel, 3 is return, 4 is confirmed, so "backwards" is not computable from them) or a governed word for each non-fulfilment value — and the machine's own docblock calls 7 and 8 "a schema problem that this machine must not pretend to have solved". Either is a business rule about what an order may do, on a surface every order door reads. |
| **A draft that overstepped, recorded so it is not retried** | My first fix had the machine refuse EVERY untranslated target. It closed this residual as a side effect, and it also refused 7 and 8 out of a Pending row — undoing `P2-07-12`, which deliberately widened the admin endpoint to all nine values, on a shipped client path. Its justification ("no `PERMITTED` row targets Pending") is equally true of 7 and 8, so it never singled Pending out. Withdrawn, and the narrower machine-grounded predicate kept. |
| **The choice** | (a) Add a backwards invariant to the machine — name the states a DELIVERED row may not reach, in one place, and both doors inherit it. (b) Govern 7 and 8 as targets, which means deciding what they mean as destinations, not just as stored values. (c) Leave it, accepting that a delivered order can be walked back by any principal who can reach either door. |
| **Recommendation** | **(a).** It is the smallest change that matches what the machine already says it means, it needs no new vocabulary, and it closes both doors at once. (c) is the status quo and leaves a stock-restoring path open. |
| **What is blocked** | Nothing in the code: the terminal-reopening path, which is the one that touches `final_price`, is closed and tested on both doors. |
| **TWO COSTS OF H2, ACCEPTED BY THE DECISION AND RECORDED SO THEY ARE NOT DISCOVERED LATER** | (1) **A wrongly-DELIVERED order is now unrecoverable from any product surface.** `1 → 4/5/6` was already refused by `PERMITTED[STATE_DELIVERED]`, so `1 → 0` through an integer door was the only correction path and H2 closes it. The one move left out of DELIVERED is `return`, which stamps `return_status = 1` and puts the order into the REFUND workflow — not a correction. So a mis-click on the order detail page, which offers `delivered` from six states, is permanent short of a database edit. This compounds with a defect that is **still open**: `Api\ApiController::order_status_change` constrains ownership but not WHICH status a principal may set, and `PERMITTED[PENDING]` contains `delivered` — so a storefront customer can push their own order to DELIVERED and, after H2, nobody can move it back. "Correct an order that reached Delivered in error" is a legitimate workflow that now has no surface; it is the accepted cost of the invariant, and closing `P4-F036` is what removes the sharp edge. (2) **The shared writer inherits the rule**, not only the two doors — `Order::refuseIllegalTransition()` calls `refusalFor()` alone — so out of the three forward-only states an unrecognised word now answers `MESSAGE_NOT_PERMITTED` instead of F81's "That order status is not recognised.", and the `partial_paid` / `pre_order` module arms become unreachable. The second is probably right (it closes `2 → 7 → 1` at the writer) but no WorkDo module loads in any test run, so neither is visible to the suite. |
| **DECIDED 2026-11-25 — option (a), and IMPLEMENTED** | *"Enforce the delivered-order backward-transition invariant centrally in the existing fulfilment state machine. Preserve legitimate return and refund workflows, idempotency, inventory integrity and existing approved client compatibility."* Delivered as `FulfilmentStateMachine::FORWARD_ONLY` — `[STATE_DELIVERED, STATE_CANCELLED, STATE_RETURN]` — enforced inside `refusalFor()` where an untranslatable target arrives. **Both doors inherited it with no edit to either controller**, which is the point of "centrally": the previous attempt at this defect was a local check, and a local check disagreeing with the single definition is what made the door wrong to begin with. Each of the four preservation clauses is enforced by a named test rather than asserted: the RETURN workflow (`returned` and `delivered` are governed words in `PERMITTED[STATE_DELIVERED]`, so the invariant never reaches them, and `return_status` 1→2/3 does not come through this machine at all); IDEMPOTENCY (both doors short-circuit an unchanged status *before* consulting the machine, so a courier retry still answers 200); INVENTORY INTEGRITY (**one** stock-bearing route, not two — the independent review corrected this: `1 → 0 → 2` is refused at the first hop, while `1 → 7 → 2` was already closed, because hop 2 is `refusalFor(7, 'cancel')` and `7 != 0` answers `MESSAGE_CANCEL_REFUSED`. The documented residual was `1 → 7|8 → 4|5|6`, which un-does a delivery and moves no stock); and CLIENT COMPATIBILITY, which the review pressed hardest on and which is now settled BY MEASURING THE CLIENT rather than by reasoning about the server. `FORWARD_ONLY` is per-state, so a PENDING row still accepts 7 and 8 — the values `P2-07-12` widened the endpoint for — and a mutation applying the rule as a *blanket* fails that case, so the distinction is load-bearing. **But the newly refused set is `{from = 1} × {target = 0, 7, 8}`, and the ledger's first version only claimed the PENDING half**, which left the changed half undisclosed. Measured in the shipped app's own source: `payment_status_bottom_sheet.dart:367` declares `const statusIds = [0, 1, 2, 3, 4, 5, 6]`, so **the app cannot send 7 or 8 as a write target at all** and refusing them out of DELIVERED breaks nothing a client does. The app DOES echo the order's current `delivered_status` when changing payment only (`:177`), and for a DELIVERED order that echo is the governed word `delivered`, which `PERMITTED[STATE_DELIVERED]` admits — so that path still succeeds, driven and confirmed.) Four mutations, all caught; 59 tests across the machine and both doors. The two `test_MEASURED_*` residual pins that recorded the open behaviour were inverted in the same change, by this repository's own convention. |

### H5 — A bilingual storefront is labelled from single-language text fields: translate the chrome, or keep the merchant's ability to rename it? (GAP-259)

| | |
|---|---|
| **Where it stands** | The cart and checkout print **thirteen** labels as `{{ $themeSettings['<key>'] ?? __('<English>') }}`, and **all three themes ship a default for all thirteen**, so `??` never fires and the `__()` is unreachable for every real store. All thirteen Arabic strings are in `ar.json` and nothing prints them. Found by the new bilingual harness, which drove these two screens in both languages for the first time. |
| **What a shopper sees, measured** | On an Arabic store, inside **one response**: `المنتج كمية السعر مجموع الجزئي … Continue Shopping  Clear Cart  Order Summary  Subtotal  Total  Proceed to Checkout`, and the checkout summary ends `… إجمالي  Place Order`. The same words in the slide-out basket — which has no shadow — come out `مجموع الجزئي / الضريبة / إجمالي / استمر في التسوق / إذهب إلى الخروج`. So the page contradicts itself, and the shipped default is English for every store in every language. `checkout_button` is sharper: it substitutes a *different* English string, so `__('Complete Order')` is never printed and `Place Order` is. |
| **Why it is a decision and not a bug to fix** | The shadow is a **feature**: it is how a merchant renames their own buttons. Removing it to let the translations through takes that away. Keeping it means a storefront that serves two languages is labelled from single-language text fields — and an Arabic merchant who edits one **breaks the English view of the same shop**. Neither side of that is engineering's to choose. |
| **The class is wider than the cart, and the first report of it was wrong about why** | The footer's `Quick Links` and `Customer Service` are not hardcoded Blade literals, as first reported — they are `footer_menu_repeater` in each theme's `default_data/settings.php`, a JSON blob of merchant-editable titles shipped with English defaults. **Same mechanism, one layer out.** So this is one decision about how theme settings relate to languages, not a list of views to patch. Measured before recording, because the view-literal reading would have pointed the fix at the wrong place. |
| **The choice** | (a) **Per-language theme settings** — the only option that satisfies both halves: a merchant renames a button *per language*, and an unset language falls back to the `__()` that is already translated. The largest change, and it touches the theme editor, the settings schema and the defaults of three themes. (b) **Drop the shadow on these thirteen** and let the translations through: one-line view edits, and merchants lose renaming on exactly these labels. (c) **Keep it and accept it**, on the basis that a merchant can type Arabic into the field — which only works for a single-language shop. |
| **Recommendation** | **(a)** as the answer, **(b) as a staged first step** if (a) is not scheduled soon. (c) is the one option that leaves a self-contradicting page shipping, and the defaults are English, so it is not neutral — it is "English unless every merchant notices and retypes thirteen fields". |
| **Much smaller since 2026-12-22, and what is left to choose** | A fourth way took nothing from anyone: a text that is still, letter for letter, the one the theme shipped now goes through the translator, and a text the merchant wrote is shown as written (`App\Support\Theme\ShippedThemeText`, storefront views only; the editor and the stored settings are untouched). The Arabic shopper no longer reads English buttons on a store whose merchant changed nothing, and renaming still works. **Left open is only the merchant who does rename a button on a shop with two languages:** their words show in both. That is option (a), and it is now a wish for more rather than a page that contradicts itself. Demonstration texts (slogans, team members, sample policies) stay in English until the merchant writes their own. |
| **What is NOT blocked** | Nothing. The harness ships and pins the present rendering, so whichever way this goes it shows up as a diff rather than as a silent change. The adjacent half — three attributes hardcoded with no `__()` at all, which no key census could see, including an `alt` that announced every basket line as "Artisan Sourdough Bread" to a screen reader — needed no decision and is **already fixed**. |

### H4 — May PENDING be a status the two integer doors can write? The cancel refusal is still one request from irrelevant for five states (GAP-255)

| | |
|---|---|
| **Where it stands** | H2 closed the three forward-only states. It did not close the defect CLASS, and the review of the H2 change measured the rest: `MESSAGE_CANCEL_REFUSED` restricts `cancel` to a PENDING order, and **`6 (SHIPPED) → 0 (PENDING) → 2 (CANCELLED)` lands** — hop 1 because 6 is not forward-only and `cancel` is not the word asked about, hop 2 because `PERMITTED[PENDING]` holds `cancel`. Same from 4, 5, 7 and 8. |
| **Why it is money and not ordering** | The cancel arm runs `restoreCancelledOrderStock()` and `OrderEntitlementReversal::reverseOrLog()`, so **stock is credited for goods in transit** and the merchant's wallet entitlement is reversed. The admin door's cancel arm restocks unconditionally, its own comment stating "The guard above means this only ever runs from Pending" — which the waypoint defeats. **On the courier webhook the principal is a third party:** whoever holds that merchant's `deliverysyria_secret` can cancel any shipped order of those stores, crediting stock for goods it is itself carrying. |
| **Why engineering has not taken it** | The obvious fix is to add 4..8 to `FORWARD_ONLY`, and the reviewer and I both think that is **wrong**: it would refuse `delivered_status` 7 and 8 out of in-flight rows, which is a larger compatibility change than H2 authorised and exactly the blanket over-reach H2's own implementation withdrew. The shape that fits is to make **PENDING a target the two integer doors may not write** — both validators currently advertise `0`, so that is a contract change on two endpoints, one of them a third-party integration. That is the same class of decision as H2 itself. |
| **The choice** | (a) Refuse `0` as a write target at both integer doors, and tell the courier platform. (b) Refuse it at the webhook only — the unmitigated surface — and leave the admin door, whose exposure is to a crafted request rather than a button. (c) Add a from-state rule for `cancel` wherever it is reached rather than constraining the waypoint. (d) Accept it and record it, on the basis that the admin door needs a merchant's own credentials and the webhook needs the merchant's secret. |
| **Recommendation** | **(a).** The waypoint is the mechanism for all five states at once, `0` has no legitimate meaning as a destination on either door (no merchant surface in the product writes Pending), and (b) leaves the admin door able to do by request what its own comment says cannot happen. If the contract change must be staged, do (b) first — the webhook is the surface with a third-party principal and no client-side mitigation. |
| **Measured mitigation, so the urgency is not overstated** | The shipped app offers only `[0,1,2,3,4,5,6]` as write targets (`payment_status_bottom_sheet.dart:367`), and reaching a cancel this way needs two deliberate requests, so the admin-door exposure is to a crafted request rather than to a mis-click. The webhook's is **not** mitigated: the courier platform composes its own requests. |
| **What is blocked** | Nothing is blocked, and nothing is waiting on this to proceed. It is recorded as HIGH because the consequence is stock and entitlement, not because it stops work. |

### H3 — The two GAP-135 doors answer the same refusal with different HTTP codes

| | |
|---|---|
| **Where it stands** | `Api\DeliverySyriaOrderController` answers a refused transition with **409**, consistent with its own neighbours and with `ProductController:4222`, `StoreFinanceController:2582`, `OrderRefundController:709`, `PosController:417`. The sibling door of the same fix, `Api\DashboardController::updateStatus`, answers **HTTP 200 with `success: false`**, consistent with ITS neighbours — `ApiResponser::error()` answers 200 by default and the shipped Flutter app force-logs-out on any 401, so that controller answers 200 for nearly everything. |
| **Why it is not simply a bug** | Each door matches its own client. The Flutter admin app reads the `admin` API and would need a release to understand a 409; the Delivery Syria webhook is a server-to-server integration with no such constraint. Neither answer is wrong for its caller. |
| **The choice** | (a) Leave them different and record it, as here. (b) Make the admin door answer 409 too, which needs a Flutter release first. (c) Make the webhook answer 200, which hides a refusal from a machine client that has no reason to read a body flag. |
| **Recommendation** | **(a) now, (b) with the next Flutter release.** (c) is the wrong direction for a server-to-server caller. |
| **What is blocked** | Nothing. It is declared so it reads as a decision rather than as drift. |
| **DECIDED 2026-11-25 — option (a) now, option (b) with the appropriate Flutter release** | *"Preserve the current caller-specific response contracts until coordinated migration is safe."* So **no code changes under this decision today**, deliberately: the webhook keeps its 409 and the admin door keeps HTTP 200 with `success: false`, each matching its own client, and the difference is now an approved decision rather than drift. **What this decision creates is an obligation on a FUTURE change**, recorded here because it will otherwise be forgotten: when the next Flutter release is prepared, the admin door moves to 409 *in the same coordinated change as the client that understands it* — not before, because a 409 the shipped app does not expect is a user-visible regression, and not silently, because `ApiResponser::error()` answering 200 is what every other refusal on that controller does. Until then, a reader finding the two codes different should find this row rather than conclude one door is wrong. |

---

## I. Scope questions that block a NOT-IMPLEMENTED requirement, collected 2026-11-25

**These are the requirements that cannot be built from this repository**, pulled out of the gap
register so they sit in one place instead of twelve rows. Each one is blocked on a *scope* answer,
not on engineering: nothing here is waiting for a design, a measurement or a test. Implementation of
every other actionable requirement continues in parallel and is not held by any of them.

**Two kinds, and the difference matters.** `I1`–`I5` are blocked because **the original text is
lost** — the Decision Register's `EX-*` exclusions and three requirement texts (1 GOV, 2 ARCH) were
never committed, so the repository cannot say whether the thing was excluded or simply dropped.
Those cannot be answered by anyone but the owner, and must not be inferred from the WorkDo surface
that happens to exist. `I6`–`I11` have a recoverable requirement but a genuine product or
commercial choice inside them.

| | Requirement | The question, in one line | Why engineering cannot take it |
|---|---|---|---|
| **I1** | `P04-P4-02` (`GAP-134`) — multi-warehouse stock | Was it `EX-*` excluded, or is it still required? | The entire capability turns on the answer, and the exclusions list is lost. |
| **I2** | `P04-CH-01` (`GAP-119`) — "channels" | What does the word mean in the Decision Register? | Both the requirement's meaning **and** any work against it are unrecoverable here. |
| **I3** | `P04-P9-01` (`GAP-145`) — six end-to-end journeys | Resupply the list of journeys A, B, D, E and F. | Five of six have no recoverable definition; the phase closed without restating them. The owner is the only source. |
| **I4** | `P06-04` (`GAP-177`) — platform "controls" and "operations" | What do those two words cover? | They are two words in a derived summary with no original behind them. Inferring scope from the vendored super-admin surface would be engineering inventing the requirement. |
| **I5** | `P03-C-05` (`GAP-104`) — official-website content management | Accept code-owned marketing copy, or schedule a managed-content path? | Also gates the five legal documents and the contact details, which only the owner can supply, and names where legal text is published from. |
| **I6** | `P04-P6-05` (`GAP-141`) — gateway refunds | In scope? | Building it needs provider credentials, so **verification stays externally blocked even once built** — worth knowing before it is scheduled. Phase 02's E13 records the same blocker. |
| **I7** | `P05-11` (`GAP-159`) — loyalty | Add the slice to Phase 05, or defer it explicitly? | It is an approved requirement the execution plan omitted. The owner's own accounting rule says a slice list must not stand as the definition of scope, so it needs a decision either way rather than silence. |
| **I8** | `P03-MP-01` (`GAP-117`) — storefront SEO | Scope it (canonical, hreflang ar/en, sitemap, robots, structured data) and assign it to a phase. | An owner-approved Phase 03 scope item the execution plan omitted, so it was never built, dispositioned or reported. The per-store meta half is being implemented now under `GAP-118`; the rest is a scoping decision. |
| **I9** | `P03-B-06` (`GAP-099`) — the theme reorder control | Should saved section ordering drive the storefront at all? | The control is now fully keyboard-operable (`GAP-100`, closed today) and still changes nothing a shopper sees. Removing a control is a product decision; making it accessible was not. |
| **I10** | `P03-D-04` (`GAP-107`) — documentation editorial workflow | Name a documentation owner and the release process. | Working documentation exists; an editorial workflow does not. "Who drafts, who reviews the Arabic, who approves, how a change reaches production" is an organisational answer, not a code change. |
| **I11** | `P06-07` (`GAP-180`) — a financial-configuration question | Stated on the row. | **DECIDED 2026-12-02 as `J50`/`I11` — NO, and executed:** *"Payment gateway credential configuration remains web-only. Do not revive sensitive Flutter gateway editors under the current authentication model."* The six files (815 lines, 100% commented, 0 live) are deleted, the ratchet they carried was replaced by a safe-set guard rather than removed with them (`GAP-1083`), and `GAP-180` plus the matrix row are `ACCEPTED OUT OF SCOPE` as of 2026-12-06. Financial configuration was and remains reserved to the owner by the standing escalation rules; this is that reservation being exercised, not waived. |
| **I12** | `P01-LEDGER-MIG-02` (`GAP-030`) | Apply the prepared migration. | **Not a scope question — a production action.** The migration exists and is verified; applying it is a persistent migration against live data, which this authorization explicitly excludes. On MySQL the web password reset silently fails or truncates until it is applied (P01-SEC-13). |

| **I13** | `P04-P8-02` (`GAP-262`) — shipping cost is chosen by the method's NAME | Decide the cost arm from `calculation_type`/`shipping_requires` instead of from three hardcoded English names? | **It changes what shoppers are charged on live orders.** Every merchant whose method is named anything other than `Delivery Syria`, `Flat Rate` or `Local pickup` currently ships **free** — including every method named in Arabic, which on a bilingual product is the ordinary case. Measured on one row, name the only variable: `Local pickup` charges 25.00, `استلام من المتجر` charges 0.00. The engineering is obvious; starting to charge shipping that is not being charged today is a price change, which the standing rules reserve to you. The present behaviour is pinned by a test, so whichever way this goes it shows as a diff. **ONE INPUT CORRECTED 2026-11-26, and it changes the COST of this decision rather than the answer: the platform already charges that cost on its other door.** There is a second copy of the same name-based decision in `Api\ApiController::delivery_charge`, and measured on ONE row with only the name changed, the web checkout quotes **0.00** while the storefront API quotes the configured **25.00**. That API arm also knows only two of the three names, so `Delivery Syria` falls through it too. So "merchants would start charging what they do not charge today" is true of the web door and already false of the API door -- the two doors disagree about the same merchant's row. Both answers are now pinned, with an assertion that fails if they ever converge. The free-text premise is also confirmed from the markup rather than assumed: the zone form's method control is a `tagsinput`, and the store validator has no `in:` rule. Nothing was changed. |
| **I14** | `P05-01` (`GAP-149`) — which entitlement states the finance door accepts | Carried already as `D-N43` in the Phase 05 decision register; listed here so the one package shows it. | The finance screen **renders** all six states correctly in both languages, but the door accepts only `paid` and `unpaid`. Admitting `cancelled` or `refunded` would let the finance screen declare a reversal the refund engine never recorded, and `P5-FIN-3` already settled that a refund REQUEST is not a refund COMPLETION. The three copies of that list are now one constant, so whichever option you choose is a single edit. |

| **I15** | `P04-P5-01` (`GAP-263`) — every order taken over Telegram sits unpaid | Is `telegram` a settle-by-arrangement relay like `whatsapp`, or should it stay Pending until collection is confirmed? | **DECIDED 2026-11-30 — the owner's words, verbatim: "Add telegram to the carve-out." IMPLEMENTED.** `telegram` is in `PaymentVerificationService::OFFLINE_PAYMENT_TYPES`, so a Telegram order is born `Paid` and credits the merchant's wallet at creation exactly as a WhatsApp order already did: measured on one 100.00 basket through the one writer, `orders.payment_status` Pending → **Paid**, `store_order_financials` pending/100.00 outstanding → **paid/0.00 outstanding**, wallet **0.00 → 100.00** with a matching credit transaction. The deliverable is that the two relays are now pinned TO ONE OUTCOME AS A PAIR (`TelegramOrderPaymentStatusTest`, 7 cases, 46 assertions) rather than each against a literal, so a future drift between them fails on the equality; dropping either entry is caught, including the "both drifted together" case. `UnpaidOrders`' three buckets read 0.00 either way and its unclassified-pending disclosure went 1 row → 0; the refund seam already listed `telegram`. Not a widening of the no-unverified-gateway-`Paid` directive — no Telegram payment API exists in this platform, so no such order reaches the branch that directive governs. **As put to you:** **Live, and it decides when a merchant's wallet is credited.** `OFFLINE_PAYMENT_TYPES` lists `whatsapp` but not `telegram`, while `POST {slug}/telegram` routes to the **same handler** — so two identical relay channels resolve to Paid and Pending respectively. The asymmetry was invisible until your no-unverified-Paid decision inverted the default; the constant's docblock shows `pos` and `lottery product` were added for exactly this reason and `telegram` was missed. The fix is one list entry, but it changes a money rule for every store taking Telegram orders. The opposite reading is equally coherent: if the carve-out is meant to be narrow, it is `whatsapp`'s entry that needs re-examining. Pinned by a ratchet, so either choice shows as a failing test. |
| **I16** | `P01-DEFECT-REG`, `P02-A-01` (`GAP-264`) — a merchant with no resolvable store is signed out of the panel | What should a storeless merchant see: a store-creation screen, an explanatory page that KEEPS the session, or the present sign-out? | **It is the first screen the affected merchant sees, and today it is a closed door.** `HomeController::index()` signs out any merchant whose `current_store` resolves to nothing and sends them to `/login`; they can sign in, and are bounced again, indefinitely. This PREDATES GAP-013 — `getOrderChart()` already did it — and GAP-013 only replaced the HTTP 500 that used to happen on the way, so **the present behaviour is strictly better than what it replaced and nothing is urgent.** Registration always creates a store, so the reachable population is a merchant whose only store was deleted or whose `current_store` was cleared. Engineering is small either way; which of the three a merchant should get is a product call, not a defect fix, so it is not taken here. The redirect is pinned by its own test, so whichever way this goes it shows as a diff rather than as silence. |
| **I17** | `P06-01`, `P01-G1` (`GAP-266`) — a plan's seat cascade can deactivate the account it is applied to | Should a plan with fewer seats than 1 deactivate anybody, and should the cascade ever be able to select the subject itself? | **DECIDED 2026-11-30 — the owner's words, verbatim: "Never select the subject; floor at 1 seat." IMPLEMENTED.** Both halves are in `User::assignPlan()`. The subject is excluded with `whereKeyNot($this->id)`, which covers EVERY principal, because the owner's reasoning constrained the fix: *a cascade that can select its own subject is wrong for every principal, not just id 1*, and widening the `super admin` exemption *is the same special-case shape that left this row uncovered in the first place*. A plan offering fewer than one seat now writes nothing at all — not a deactivation and not an activation, since granting seats a plan does not offer is the opposite error; `max_users == -1` is still tested first so the unlimited sentinel is untouched. The measured path is driven end to end over HTTP: `POST /register` with plan 1 at the column default now leaves `users.is_active = '1'` and `GET /dashboard` answers 200, where before it read `'0'` and redirected to `/login` with the suspension flash. The cascade still works — one seat and three staff is still `[1, 0, 0]` — and an ordinary merchant is byte-identical, asserted as a control. Five mutants, including the shape you refused (exempt id 1 instead of fixing the predicate), each caught by the case that names it. **One residual for you, not fixed:** the twin STORE cascade is not floored, so a plan offering fewer than one store still deactivates the subject's stores — your decision names seats, and extending it to stores would be a product change nobody asked for. **As put to you:** **It locks a real merchant out of the product, and the suspension guard completes it one request later.** `User::assignPlan()` selects `where('created_by', '=', $this->id)`, so a user whose `created_by` is their own id is their own staff. Registration hard-codes `created_by => 1`, and the existing exemption covers only `type = 'super admin'`, so a MERCHANT who is id 1 is the uncovered row. Measured end to end: `POST /register` provisioned the user, store, wallet and role, left `users.is_active = '0'`, and `GET /dashboard` then redirected to `/login` flashing "Your Account is de-activate". Latent on a seeded install, live wherever the first `users` row is a merchant, and the `max_users` half is live for any plan carrying the column default of 0. **Two questions, and only the first is a bug:** the predicate should exclude the subject itself (a one-line fix engineering can make on your word), but whether a 0-seat plan should deactivate existing staff at all is a product rule about what customers get for their money, which the standing rules reserve to you. Pinned by a test that fails in either direction, so neither answer can land silently. |
| **I18** | `P03-B-06` (`GAP-099`) — the themes' reorder tokens do not describe the themes | Align each theme's declared `orders` tokens with its real sections, and does greentic gain the control at all? | **It decides how much of their own shop a merchant can actually rearrange.** The storefront now honours a saved ordering, so the control works — but a stylique merchant can reorder **5 of 9** top-level sections and a techzonix merchant **6 of 9**; four stylique sections (logo, collection, blog, service) cannot be moved at all, and greentic declares no orderable page. The declared tokens list four names that match no block and omit four blocks that exist. Exact proposed strings are in `docs/development/phase-3/PHASE-03-SECTION-ORDERING-STOREFRONT-CONSUMPTION.md` §7. Not engineering's call: it changes what the merchant editor shows, and giving greentic the control is a NEW capability rather than a correction. Nothing in the delivered mechanism has to move whichever way you decide — stored rows stay valid either way. **ANSWERED IN ENGINEERING 2026-12-06, AND THIS ROW IS KEPT AS THE RECORD OF WHAT IT ASKED.** Under the standing instruction not to leave an approved feature permanently unbuilt: the cell's premise — *"it changes what the merchant editor shows"* — is true but does not make it a product question, because **nobody has to decide which sections a theme renders; the theme's own `main_file.blade.php` already says**. The mismatch was a defect in the theme data. And *"giving greentic the control is a NEW capability rather than a correction"* was the half worth refusing: withholding a shipped feature from one of three themes was never a position anybody took, it is what an absent `is_order` flag did. Both lists now live once in `StorefrontSectionOrder::SECTIONS`, read by the storefront renderer and by the reorder screen. **If you disagree, the whole decision reverses by editing one constant.** Evidence and the two further defects it uncovered are in the `P03-B-06` section of `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`. **What is genuinely still yours is narrower and real: linguistic acceptance of the nineteen Arabic section names.** |
| **I19** | `P03-D-04`, `P03-D-05` (`GAP-107`, `GAP-108`) — the documentation workflow's three unnamed things | Who owns the documentation, who reviews the Arabic, may review be delegated to a non-operator — and what version should an article say it describes? | **A review process with no named reviewer is a document, not a process.** The mechanism is built and enforced: drafts are invisible to readers on all four read paths, every article must declare a recognised status in both locales, and the operator gets an editorial screen with preview. What it does not have is people. Delegation to a non-operator additionally needs a permission seeded in `Utility.php::$arrPermissions`, which was deliberately NOT added because an unseeded permission refuses everybody. On the version: `version:` parses and renders, but **nothing in this repository carries a version to populate it from** — `composer.json` and `config/app.php` both have none — so the question is partly "does this product version itself at all". A test re-measures that and will say so if it ever changes. |

## J. Decisions raised by the 2026-11-26 accelerated parallel batch

Eight workstreams and nine independent security reviews ran on 2026-11-26. Everything engineering
could settle was settled; these are what is left. **Six of the thirteen are money**, which is why
the section is this long rather than this being a list of preferences.

Two things about this section's shape, stated so it is read correctly. First, **three entries exist
because a measurement refuted something this repository already believed** — `J9`, `J11` and `J13`.
Those are not new questions; they are old answers that stopped being true, and leaving them
unasked would mean a document in this repository keeps telling the owner something measurably
wrong. Second, **`J5` is a question with one missing fact rather than a choice between options.**
It is here because engineering declined to guess the fact, not because the owner must weigh
anything.

| | row | the question | why it is yours and not engineering's |
|---|---|---|---|
| **J1** | `P04-P6-04` (`GAP-140`) — `shiping_deduct`, the third refund toggle | Should the refund engine honour the store's "deduct shipping" setting, and what happens to refunds already issued under the present behaviour? | **It moves a refund AMOUNT, which is the one thing the standing rules put furthest out of engineering's reach.** The other two toggles in the same setting group — `manage_stock` and `attachment` — were enforced, because one gates a stock movement and one gates whether a file is stored: neither changes a figure. `shiping_deduct` is different and the chain was measured rather than assumed: `RefundAmonut()` zeroes `orders.delivery_price` on `isTrendingChecked` and then recomputes `orders.final_price` **from that column in the same transaction**, and `final_price` is what `OrderEntitlementReversal::reverse()` debits. So honouring the toggle changes what a shopper is refunded. Engineering stopped at the measurement and shipped the other two. |
| **J2** | `P04-P5-04`, `SAAS-007` (`GAP-283`) — the MyFatoorah webhook | Should Store Syria consume MyFatoorah webhooks at all? | **Because a payer who closes the tab after paying is charged and never activated.** A plan purchase is booked only on the browser callback (`paymentCallback()` creates the `PlanOrder` and calls `assignPlan()`), so an abandoned tab is a completed payment with no entitlement. Closing that needs a handler that **writes a payment record**, which is a money path. Three things were measured so the question is not confused with the 500 that was there: the vendored sample `webhook()` returns 404 when `myfatoorah.webhook_secret_key` is empty and the config ships it as `''`, so it would have answered 404 anyway — the 500 was a trap for whoever pastes a key in later, not a capture dropped in flight; the package's `changeTransactionStatus()` writes nothing (its four steps are comments); and `dont-discover` is ruled out because three live payment call sites read a constant that same `register()` defines. The four routes now answer 404 host-side, which reproduces the vendored integration's own answer for this configuration. |
| **J3** | `P01-D4`, `P04-P5-02` (`GAP-282`) — the eSewa failure callback | Should the eSewa failure callback exist at its own URI, and which? | **Because the remedy starts executing a handler that has never executed, on a live gateway's POST.** `routes/web.php:857` declares `Route::post('/plan-pay-with-esewa', …'failure')` and `:858` declares `Route::any('/plan-pay-with-esewa', …'success')` — the same URI. `Route::any` includes POST and is second, so it takes the slot, while `route('plan.esewa.payment.failure')` **still resolves by name to that URL**. Driven: a POST reaches `@success`. It looks like a missing `s`, because the Sofort pair three lines above uses two different URIs — and "looks like" is no basis for re-routing a payment callback. Declared, driven and pinned so nobody tidies the spelling. |
| **J4** | `P5-FIN-6` (`GAP-138`) — which capture predicate every Benefit rail shares | The plan rail gates on `$data->gateway->response->code == '00'`; the new storefront check gates on `status === 'CAPTURED'`. Which should both use? | **A money rule, and the divergence is currently in the SAFE direction, which is why it was left rather than unified.** Independent review established that `CAPTURED` rejects authorised-but-uncaptured and pending states that `'00'` accepts, while every genuinely captured charge was also approved — so unifying would **tighten the plan rail, never loosen the storefront one**. Engineering kept one handler internally consistent rather than changing a second rail's behaviour on its own authority. Note one sub-case that belongs to `J5` rather than here: a refunded Tap charge can still read `CAPTURED`. |
| **J5** | `GAP-285` — binding a Benefit charge to its order's AMOUNT | What is a BHD store's stored `cartlist_final_price`? | **This is one missing fact, not a choice.** The single-use claim half is implemented (one `Cache::add` on store + `tap_id`, reusing `claimGatewayReturn()`'s own contract), so a captured charge now pays for one order. The amount half was deliberately not implemented, and the reason is arithmetic rather than caution: `serverPayableAmount()` rounds to 2 decimals, `OrderTotalReconciler::amountsMatch()` compares at SCALE=4 and **refuses rather than rounds**, Benefit is the Bahraini network and **BHD has 3 decimals**, while `processBenefit()` sends the unrounded `cartlist_final_price`. Too loose a comparison is theatre; too tight refuses real Bahraini payments. Given the fact, it is three lines. |
| **J6** | `P04-P2-03` (`GAP-293`) — `tax_methods.priority` is a VARCHAR | Cast the sort, or migrate the column to an integer — and what should an existing non-numeric `priority` become? | **It changes what an order is CHARGED for existing stores.** Measured on 10.11.14-MariaDB and proved to be the sort rather than insertion order: `ProductPrice()` does `orderBy('priority','asc')` on a VARCHAR, so the engine sorts as text and `'10'` precedes `'9'`. With bands at 9 (25%) and 10 (10%) the engine returns the 10 row — **20.00 of tax where the merchant's own lowest-numbered band says 50.00, a 30.00 difference per order.** A merchant who numbers bands 1–9 never sees it. Either remedy changes which band applies to live stores, and a migration additionally has to decide the non-numeric case. |
| **J7** | `P04-P6-04` (`GAP-294`) — a NULL `orders.final_price` | What does a NULL `final_price` mean, and what should the refund ceiling be for such an order? | **Because the two obvious defaults are both wrong, in opposite directions.** The ceiling derives from `final_price`, which is nullable, so a NULL caps every refund at zero and the merchant cannot refund that order at all. Treating NULL as zero refuses a legitimate refund; treating it as unbounded uncaps one. So the remedy is a question about the DATA, not about the expression — and engineering should not pick which. The ceiling demonstrably works where the value exists: a 500 request on a 267 order caps at 267, and an in-range request is not capped. |
| **J8** | `P04-P1-06` (`GAP-288`) — `carts` has no product-name column | Should `carts` carry a denormalised product name, or the basket a snapshot, so a delisted product can be named to the shopper? | **A new column on a live table is a persistent migration, which the standing rules reserve.** The agreed `GAP-241` remedy is "drop the stale line and tell the shopper WHICH product went" — and with no name column, a deleted **product** cannot be named, only a deleted **variant** can. The nameless case is the common one, because "a merchant delisted a product" is precisely the scenario `GAP-241` exists for. So that remedy is **half deliverable by construction**, and the register says so rather than reading as met. Both cases are pinned, including an assertion that the nameless wording is what a deleted product produces. |
| **J9** | `P05-04`, `ANA-007` (`GAP-287`) — `MetricCaveat::FLOAT_PRECISION`'s basis is refuted | Re-ground the caveat on a production reading, or withdraw it? | **Only you or the operator can take the reading, and the sentence is on the busiest money figure in the product.** The caveat tells a merchant a figure "is stored at limited precision", grounded in a docblock claiming `orders.final_price` is FLOAT. Measured through Laravel's own schema builder on 10.11.14-MariaDB, with a literal-`FLOAT` control: `$table->float()` emits **`double`** and **0 of 5** money values lose precision, while the control loses **3 of 5** (`999999.99` → `1000000`). So the reasoning would have been sound for the column the docblock names, and that is not the column the migrations create. **The limit is real and is why this is yours:** that measures a FRESH schema, and the migrations are not the schema — `SHOW CREATE TABLE orders` on production is the only thing that closes it, and nothing in a container can reach production. Re-runnable at `tests/Support/Security/bin/measure-float-money-basis.php`. CLAUDE.md records a caveat withdrawn on exactly this point once before. **SHARPENED 2026-11-26, and the sharpening changes the question rather than answering it.** An independent re-measurement asked what happens to a figure every surface ACCUMULATES: over 10,000 rows, `SUM()` and PHP `+=` differ from the exact decimal total by **0.0000111163 on 253,136,425.00**, where a `DECIMAL(15,2)` sum is exact to the cent. **So the caveat is wrong in two directions at once.** Its stated basis is refuted — and a real accumulation error does exist, which is why simple withdrawal is not obviously right either. But that error is about a thousandth of a cent, **three orders of magnitude smaller than "the smallest units" the sentence promises**, and would need ~450x more accumulation than a merchant performs to reach half a cent. **Engineering's recommendation, stated as one:** the sentence overstates on every basis that survives measurement, so it should be re-worded or withdrawn rather than kept as is — but engineering did neither, because it is a monetary disclosure on eleven merchant-facing surfaces and the deciding input is still production's own column type. Nothing new may attach on the float reasoning meanwhile: a ratchet refuses a fifth site. |
| **J10** | `P03-B-02` (`GAP-098`) — the theme editor's generated form | Should `customize.blade.php`'s **generated** form controls move onto the design system, or does the shell stay on host Bootstrap now its contrast failures are closed? | **It is a merchant-visible visual change across all three themes, through generated markup, and it closes no measured failure.** The editor shell's 14 contrast findings are down to 2 (the excluded `D-25` item), so a further conversion buys legibility nowhere — and the precedent is measured: 23 of a previous slice's 30 conversions closed nothing measurable, and one produced byte-identical captures. The remainder is ~498 host class tokens across five views (23 `form-control` fields built from theme JSON, 122 field labels, 73 section titles, 29 page titles). **The plan's own cost estimate points the wrong way**, so a "too expensive" ruling given on its figures would be given on stale ones: the shell as built has **no tabs and no modals**, which was the plan's single largest named cost for this package. Engineering's recommendation is to keep this row open on this branch alone and record the contrast half as done — declaring the whole shell out of scope would be false now that its contrast is clean, and converting on a slice's authority would start a three-theme visual change. |
| **J11** | `P06-05`, `P06-01` (`GAP-178`, `GAP-174`) — is `P06-05` the same requirement as `ADM-001` + `ADM-002`? | Rule on the MAPPING before ruling on scope: is `P06-05` a derived duplicate of two requirements already tracked as `GAP-231`/`GAP-232`, or does it name something additional? | **Ruling on the mapping is cheaper than ruling on a candidate set that may belong to a different row, and it may dissolve the requirement rather than answer it.** `P06-05`'s entire text is the two words "platform admin" from a **derived** summary; `P06-01`…`P06-08` appear nowhere in the recovered plan, and `GAP-174`'s own next action is to re-key these rows onto the family ids they trace to. The platform-admin family is `ADM-001` (platform command dashboard) and `ADM-002` (Store 360°), both already tracked separately, with the scope reconciliation recording `ADM-001` as overlapping `P06-05`/`P06-06` "by subject only". **Measured input the existing escalation lacked:** `D-P6-36`'s candidate list was written from screen NAMES and predates four operator screens, understating the set by six routes — two of which are this row's whole subject. The real partition is `PlatformOperatorOnly` 37 routes (Lynomia 15, `platform/*` 9, `plan-coupon` 7, four plan/order actions, `zid/*` 2), `can:manage-platform-addons` 7, and the `platform/` prefix as 9 operator + 11 public. No screen, route or capability was added pending your ruling. |
| **J12** | `P2.5-I-02` (`GAP-270`) — the web and the app disagree in Arabic | Should the Flutter app's Arabic and the web's Arabic be unified, and on whose wording? | **Because unifying it re-words values already shipped on a screen under review.** The app's `ar.dart` glosses the wallet transaction types as verbal nouns and uses استرجاع for refund; the web's `resources/lang/ar.json` spells the same nine as completed actions (تم إلغاء الطلب, تم استرداد الطلب) and uses استرداد. Only `withdrawal_request` agrees exactly. Engineering added the five missing app keys in the app's own house terminology so the nine read as one set there, and did **not** re-word the four already shipped. A copy decision, and the kind that is cheap now and expensive after a release. |
| **J13** | `D-25` (`GAP-179`) — unchanged question, **corrected inputs** | No new question. Two things you were told about `D-25` were wrong, and the estimate may be incomplete. | **The file list in the row was wrong and a brief issued from it repeated the error.** It named `layouts/app.blade.php` and `partision/sidebar.blade.php`; measured, **`sidebar.blade.php` contains `dash-mtext` ZERO times** and the three files that do are `layouts/app.blade.php`, `partision/menu-tree.blade.php` and `partision/menu-zones.blade.php`. A worker told to avoid the two named files could have edited `menu-tree.blade.php` believing it outside `D-25`. **A fourth site is not a Blade file at all:** the admin chrome builds a `btn btn-sm btn-primary` inside a **JavaScript template string** on every admin page, at the same 2.58:1, invisible to a DOM harness. **And the population may be incomplete:** `GAP-179`'s surface list derives from `PlatformOperatorOnly`, so surfaces behind other middleware were never measured — twelve of fourteen findings on the theme editor were defect classes `D-25`'s sibling slices had already repaired elsewhere. A re-derived census is under way; its count is the input your ruling needs. **ROOT CAUSE LOCATED 2026-11-27, AND IT IS ONE CHARACTER.** `D-25`'s dark-mode failures have been costed as a conversion job across surfaces that render on every merchant screen. They are not that. `public/css/store-syria-ds.css` already records that this token's name *was* `--ss-onbrand` and the declared one is `--ss-on-brand`, *"one hyphen, and it cost a dark-mode contrast failure on every active sidebar and list item"* — **the CONSUMERS were corrected and the PRODUCER was not.** Measured by the integrator on the merged tree: `resources/views/layouts/app.blade.php:527`'s first-in-body luminance script still writes **`--ss-onbrand`**; every occurrence of that spelling in `public/css/` is **inside a comment**; the hyphenated `--ss-on-brand` carries **10 live rules**. So the script computes the right colour and writes it to a name nothing reads, while the stylesheets read a name nothing writes and fall back to its declared default. **Measured live, dark mode:** the script wrote `#ffffff`, `getComputedStyle` of `--ss-on-brand` answered `#04222a`, and writing the script's own value to the **hyphenated** name took the active sidebar label from **2.58:1 to 6.42:1** in the browser. **One thing is deliberately NOT claimed:** `.btn-primary`'s label did **not** move under the same override, and CDP matched-styles confirms `body .btn-primary { color: var(--ss-on-brand, #fff) }` is the winning declaration — so why the override does not reach it is **unresolved and said to be unresolved** rather than guessed. **The fix was not taken, correctly:** those files render on every merchant screen across all 70 vendored modules, which is why `D-25` is yours. What changes is that you are now ruling on a one-character producer/consumer mismatch with a measured 2.58 → 6.42 effect, not on an open-ended conversion estimate. |

**Still open from earlier sections and not restated here:** the double-applied tax band charging
267.00 where 245.00 is correct (work-queue S21.4), `D-25` itself, `GAP-006`/`GAP-024`, `GAP-030`'s
prepared and MySQL-proven migration, the five legal documents and contact details, the Flutter
baselines awaiting human review, and `I1`–`I19` above.

### J14 — `GAP-280`: should a basket holding another store's product COMPLETE without it, or keep being refused?

| | |
|---|---|
| **Where** | `GAP-280`, `GAP-241`; measurement at `tests/Support/Security/bin/measure-foreign-product-cart-read.php` |
| **The choice** | **(A)** scope the cart reader to the slug-resolved store, so a foreign line is dropped and reported and **the basket completes without it**; or **(B)** keep the present refusal and only make it name the offending line. |
| **Engineering has taken (B)** | Integrator decision, 2026-11-26, because (B) changes no behaviour and fixes the user-visible half. (A) is yours. |
| **Why (A) is not engineering's** | **It is a payments behaviour change, measured rather than argued.** On `POST {slug}/get-payment-paiementpro` with a guest cookie basket: today a mixed own+foreign basket writes **0 orders** and flashes *"item this store does not sell"*; under (A) it writes **1 order** and the shopper's own stock moves **50 → 48**. So a basket that is refused today completes. |
| **And (A) disarms a control as a side effect** | `basketHasForeignProduct()` takes `$cartlist['product_list']` as its **input**, so dropping the line empties the gate's input and the gate cannot fire. Six security cases assert that refusal. The control's own docblock says it was extended and wired for this leg. |
| **Cross-tenant protection holds either way** | Measured in all four combinations: **no foreign stock moves and no foreign product reaches an order** under (A) or (B). This is not a tenancy question. |
| **What (B) leaves unfixed** | The foreign line's price stays folded into the displayed total (`87.00` measured on a `10.00` basket). The basket still cannot be paid — so the total is not a charge — but the screen shows a figure the shopper cannot act on until they remove the line. (B) gives them the affordance; it does not correct the arithmetic. |
| **(A) additionally needs a second workstream** | The gateway arm lives in `PaymentController` and the gateway controllers. A half-enacted (A) would let a mixed basket through the API arm while the gateway arm still refused it, so behaviour would depend on which checkout the shopper reached. |
| **Severity, corrected** | The row originally read as a confidentiality exposure. It is **not**: the same principal reads the same name, price and image through store B's own slug on `product-detail` (`GAP-244`'s recorded property). It is an **integrity** defect plus an ownership oracle of small increment. |
| **Recommendation** | **Keep (B) — "keep the present refusal and only make it name the offending line".** The entry's own measurements point one way: (A) feeds `basketHasForeignProduct()` its input, so dropping the foreign line empties the gate and the gate cannot fire, against six security cases that assert that refusal; (A) also needs a second workstream in `PaymentController` and the gateway controllers, and a half-enacted (A) makes a mixed basket's fate depend on which checkout the shopper reached. Cross-tenant protection was measured to hold in all four combinations, so (A) buys convenience and not safety — and the integrator has already taken (B) for a change-nothing reason, which this endorses rather than re-opens. Verified 2026-12-02: the predicate is live at both arms, `GuardsGatewayReturn::basketHasForeignProduct()`, which `PaymentService` and the Authorize.Net controller both reach, so the control (A) would disarm is the one in use. **The cost, and (B) does not pay it:** the foreign line's price stays folded into the displayed total — `87.00` measured on a `10.00` basket — so the shopper is shown a figure they cannot act on until they remove the line. (B) gives them the affordance and leaves the arithmetic wrong, and some shoppers will read a total they cannot pay as a broken store and leave. `Blocks: NOTHING` — agreeing with the entry: (B) ships without you, (A) waits. |
| **Blocked** | Nothing. (B) ships without you. (A) waits. |

### J15 — `GAP-300`: the storefront focus ring is one fixed colour, and the storefront has brand-coloured bars

| | |
|---|---|
| **Where** | `GAP-300`; measured by `tests/Support/bin/check-storefront-keyboard-live.cjs` — 884 checks over 30 pages when this row was written, **re-measured 2026-11-30 over 60 pages (1,798 checks) once the harness gained the second appearance** |
| **The choice** | A second ring tone, an outline-plus-shadow pair, or per-theme ring tokens? |
| **Why it is yours** | It is a visual-design decision across **three** themes, and the engineering is trivial next to it. |
| **Measured** | 32 of 534 focus stops fall below WCAG 1.4.11's 3:1 — techzonix purple `rgb(153,82,224)` **1.02:1**, greentic green `rgb(57,132,60)` **1.04:1**, stylique's coral arrow **2.64:1**. Read with the runtime Tailwind JIT's 216–263 injected rules present, because a ring read without them is read against a cascade no shopper sees. |
| **AND THAT FIGURE WAS LIGHT MODE ONLY, WHICH CHANGES WHAT YOU ARE DECIDING** | The harness measured one appearance and did not say so: the storefront writes `data-ss-theme="auto"` for a shopper who has chosen nothing, `auto` follows the operating system, and the browser it was driven in was light. Re-measured 2026-11-30 with both appearances, 646 focus stops each, the re-theming of every capture asserted as a premise: **33 below 3:1 in light, 50 in dark** — and the direction is not uniform across the themes. **stylique, the theme the product ships as active, goes from 2 to 28** and fails on all five measured surfaces in dark, where in light it fails only on the home page's coral arrow; greentic goes 3 → 2 and techzonix 28 → 20. So a remedy chosen against the light figure alone would be chosen against the better half of the problem, on the theme most of your merchants are using. Worst single reading: 1.00:1 light (techzonix), 1.13:1 dark (stylique). Full per-theme table and the stated uncertainty: `docs/development/phase-3/PHASE-03-SEO-ROLE-DOCS-AND-KEYBOARD-APPEARANCE.md` §3. |
| **And a figure in the repository was surface-specific** | The focus layer records "4.44:1 / 8.27:1". That is true **against the page background only** — the one surface that existed when it was written. A contrast figure taken on one surface and recorded as a property of the ring is how 32 failures sat behind a documented pass, and it is the same shape as `GAP-272`'s "dark passes throughout". **The 2026-11-30 run settles the second half of that figure too:** "8.27:1 dark" is the ring against the dark page background, and per surface dark is the WORSE appearance, not the better one. One greentic stop shows both numbers at once — the newsletter input's ring reads 2.47:1 against the green brand bar it is drawn on and 7.60:1 against the element beside it. |
| **What engineering did and did not do** | The *other* half of this surface is fixed: a closed off-canvas menu was in the tab order of **every** page, focus leaving the visible page after the footer, and that is closed using the themes' own `hidden` convention with offscreen stops 90 → 0. The ring is left alone. |
| **The closing condition is executable** | The pinning test fails the moment the focus layer declares a `box-shadow`, so whichever remedy you choose announces itself rather than needing to be noticed. |
| **2026-12-01 — EVERY FIGURE ABOVE WAS PRODUCED BY AN INSTRUMENT THAT READ THE RING AT ITS START COLOUR, AND THE CORRECTED ONES ARE BELOW** | The harness read the computed style in the **same tick as the Tab press**, which is the start of any transition. stylique's `.btn-primary` carries `transition: all 0.5s`; `outline-style` is a *discrete* property so it flips to `solid` immediately, while `outline-width`, `outline-color` and `outline-offset` animate — so the read saw the focused state's STYLE with the unfocused state's WIDTH, COLOUR and OFFSET, i.e. the CSS **initial values** `medium` (3px), `currentcolor` and `0`. That is why stylique's ring read as the button's own dark text colour at **1.32:1**. Measured on one element, one press, three moments: `none 3px rgb(11,18,31) 0` unfocused, `solid 3px rgb(11,18,31) 0` immediately, **`solid 2px rgb(104,203,225) 2px` 600 ms later** — `--ss-cyan-400`, **8.27:1** on that surface, the design system's dark ring landing exactly as declared. **So "stylique goes from 2 to 28" was an artefact and stylique is NOT the worst theme; it is now 0.** |
| **THE CORRECTED MEASUREMENT, and it does not change the DECISION, only its size and its subject** | 84 pages (7 surfaces × 3 themes × 2 locales × 2 appearances), 2854 checks, 0 premise failures, settle bounded by each element's own declared transition. **104 of 2,136 focus stops** fall below 3:1 — **46 light, 58 dark** — and the by-subject tally attributes every one: **76 on techzonix's purple utility bar** `rgb(153,82,224)` (1.02:1 light, 2.42:1 dark) — `a "Shop now"` 28, `a "Shop Now"` 20, `button "AR"` 14, `button "EN"` 14; **12** the greentic checkout close control, cyan-400 on the widget's **white** panel (1.87:1, **dark only**); **8** the Swiper arrows; **8** the newsletter field and button on greentic's green bar. Worst single reading **1.02:1** light, **1.87:1** dark — not 1.00 and 1.13. The negative control reproduces the old figures exactly (`SS_SF_NO_SETTLE=1` → 144), so the numbers moved because the instrument changed and **no storefront source changed at all**. Full account, four runs and every control: `docs/development/phase-3/evidence/p03-a04-instrument-truth-2026-12-01/`. |
| **What that changes for you** | The decision is the same decision and is still yours. What changes is (a) it is **two brand surfaces, not three** — techzonix's purple and greentic's green, plus one third-party widget's white panel; stylique has none; (b) **dark is no longer dramatically worse** (46 vs 58, not 33 vs 50 with stylique collapsing); (c) the option list is unchanged. Nothing is newly blocked and nothing was newly built. |
| **Recommendation** | **Per-theme ring tokens**, of the entry's three options. The corrected 2026-12-01 attribution is what decides it: every one of the 104 failing stops sits on a **theme-owned brand surface** or a third party's panel — 76 on techzonix's purple utility bar, 8 on greentic's green bar, 8 the Swiper arrows, 12 the greentic checkout close control — while stylique, the theme the product ships as active, is at **0** and already lands the design system's declared ring at 8.27:1. A single second tone cannot satisfy a purple bar and a green bar at once, and an outline-plus-shadow pair would change the ring on every storefront including the one that already passes. **The cost, named in three parts:** three declarations to maintain instead of one, and any new theme must declare its own ring or inherit one that may fail on its brand colour; the existing pinning test is shaped against the shadow option (it fails the moment the focus layer declares a `box-shadow`), so choosing tokens leaves that pin as-is while choosing the pair deliberately trips it; and **per-theme tokens do not fix 12 of the 104** — the greentic checkout close control is cyan-400 on a *third-party widget's* white panel, which needs the widget, not our tokens, and saying so is part of the price of this answer. `Blocks: NOTHING` — agreeing with the entry; what is at stake is not the schedule but whether a WCAG 1.4.11 claim can be made for the storefront at release. |
| **2026-12-06 — RULED: THE TWO-TONE INDICATOR. BUILT THE SAME DAY.** | The owner ruled for the two-tone option, against this entry's own recommendation of per-theme ring tokens, with three conditions: re-point the pinning ratchet deliberately and record the authority in the test itself; leave `public/css/store-syria-ds.css` to the premium-UI lane; and measure the remedy rather than assert it, holding the real-browser capture for the consolidated stage while writing the harness now. All three were met. **AND ONE MEASURED FACT IN THIS ENTRY ARGUES FOR THE RULING OVER THE RECOMMENDATION, SO IT IS RECORDED RATHER THAN LEFT IMPLICIT:** the recommendation's own cost section says per-theme tokens *"do not fix 12 of the 104"* — the greentic checkout close control is our ring on a THIRD-PARTY widget's white panel, which no token of ours can reach. A two-tone indicator does not depend on knowing what is behind it, so it covers those 12 as well; the ruled option is strictly larger in coverage than the recommended one. Built: a white inner band at 0–2px, the existing `--ss-focus-ring` token between at 2–4px, a near-black outer band at 4–6px, all in `public/css/storefront-keyboard.css` with `!important` (the runtime Tailwind JIT wins on source order otherwise) and `box-shadow: none` in the `forced-colors` arm. The pair is **18.72:1** apart and the worst `max(inner, outer)` over a 262,144-point sweep of the RGB cube is **4.33:1**, so no background — a merchant's own configured colour included — leaves the indicator below 3:1; a first candidate (ring plus near-black) was REJECTED by that sweep at 2.05:1. **The 104 is unchanged on purpose:** it is a real-browser figure and the capture is held, so changing it from the arithmetic would be the one failure the declaration exists to prevent. Full account, every figure and the two defects extending the harness found: `docs/development/phase-3/PHASE-03-J15-TWO-TONE-FOCUS-INDICATOR.md`. |
| **AND THE CLOSING CONDITION ROW ABOVE IS NOW HISTORY, NOT CURRENT STATE** | *"The pinning test fails the moment the focus layer declares a `box-shadow`"* was true until 2026-12-06 and is the guard that held the remedy until the ruling. It is **replaced** by `StorefrontKeyboardMeasurementTest::test_the_focus_layer_declares_the_authorised_two_tone_indicator()`, which is strictly harder — both tones present, parsed, 3:1 apart, and the sweep — and the superseded assertion is quoted in place in that file with this date. Read that row as the mechanism that worked, not as something still in force. |
| **Blocked** | Nothing. The measurement, the fix to the menu, and the declarations all ship without you. |

### J16 — the platform operator can write coupons and tax/shipping through the API, while the web refuses them

| | |
|---|---|
| **Where** | `CouponController::refuseOperatorWrite` (`":229 READ AND EXPORT ONLY"`) against the admin API's coupon and tax/shipping writers |
| **The choice** | Should the API match the web's refusal, or should the web match the API's permission? |
| **Why it is yours** | The web's refusal is **your decision of 2026-10-28**. Engineering cannot resolve a divergence from an owner decision by picking the side it prefers. |
| **Measured** | The divergence is real and is pinned by name in two tests that say so: `AdminApiCouponWritePermissionTest::test_the_platform_operator_still_writes_coupons_PENDING_AN_OWNER_DECISION` and its tax/shipping equivalent. It is the **only** genuinely open item in the eight permission rows' territory — the other eight are gated and independently re-measured. |
| **What follows from each** | Matching the web means the operator loses a capability they have in the shipped app today. Matching the API means your 2026-10-28 decision is narrowed. Either is one change; neither is engineering's to choose. |
| **Recommendation** | **Engineering recommends neither side, because either choice resolves a divergence from your own 2026-10-28 decision, and that is the one thing this file's standing rule puts out of reach: authorization policy.** Matching the web extends a decision to a surface it does not name, which is the move `J48`'s own entry calls *"exactly how a rule gets invented"*; matching the API narrows a ruling you took. Smallest safe interim posture, and it is what ships: change nothing and leave the divergence held by the two tests that carry it in their names, so neither side can drift silently — verified 2026-12-02, `AdminApiCouponWritePermissionTest::test_the_platform_operator_still_writes_coupons_PENDING_AN_OWNER_DECISION` and `AdminApiTaxShippingWritePermissionTest::test_the_platform_operator_still_writes_PENDING_AN_OWNER_DECISION` are both present. **The cost of the interim, and it is the reason not to leave it indefinitely:** the operator keeps a capability on one surface and not the other, so what the platform permits depends on which client the operator happened to open, and anyone who uses both will read that as a defect. The choice remains yours. **One citation in this row has rotted, measured 2026-12-02:** the `":229 READ AND EXPORT ONLY"` anchor now sits at `CouponController.php:263`, with `refuseOperatorWrite()` declared at `:286`. The claim is unchanged and still true — only the line moved, which is why `CLAUDE.md` asks for the method rather than the number. `Blocks: NOTHING` — agreeing with the entry. |
| **Blocked** | Nothing. |

### J17 — `GAP-310`: a flash sale makes a product FREE, and the repair moves prices

| | |
|---|---|
| **The choice** | Does a blank sale price mean "no sale price", or a legitimate zero? |
| **Why it is yours** | The fix is one word. It changes the price of **every product whose merchant left the sale price blank** — a material change to prices, which your standing instruction reserves to you. |
| **Measured** | `sale_price` is `float NOT NULL DEFAULT 0` and the product form writes `$request->sale_price ?? 0`, so a merchant who does not fill the field stores `0`. `empty(0)` is TRUE. Put that product in a flash sale and `Product::ProductPrice()` answers **`0.00`**, by two separate routes (flat and percentage), and the basket reports **`total_sub_price 0.00`** — the cash a COD driver collects at the door. |
| **Engineering recommendation** | Treat `0` as absent. But it is pinned KNOWN BAD with the arithmetic rather than repaired, because we must not move prices on our own authority. |
| **Coupled** | It edits the same expression as `J18` and as `GAP-143`'s 267.00-vs-245.00. Decide `J18` first or decide them together. |
| **Blocked** | The repair. Nothing else. |


> **WIDER THAN STATED — MEASURED 2026-11-26, AND THIS CHANGES WHAT YOU ARE DECIDING.** The entry
> above describes a blank sale price **plus a flash sale**. There is a second route that needs no
> flash sale at all: with the `WholesaleProduct` module active, the cart readers use that module's
> own pricing engine, and `WholesaleProduct::Wholesale_Product_price():109` assigns
> `$product_price = $product->sale_price;` **unguarded**, where the host engine guards the same
> assignment (`Product.php:323`, `if (!empty($product->sale_price)) { … }`). So a blank sale price
> charges **0.00** whenever that module is on. Verified at source by the coordinator, not taken on
> report. The decision you are being asked for is unchanged; its REACH is larger than written, and
> a repair scoped to the flash-sale path would leave the other route free. See `GAP-346`.

> **DECIDED 2026-11-29 AND IMPLEMENTED.** The owner approved *"Treat 0 as absent, guard both
> routes"* — a stored `0` in `sale_price` means "no sale price", both routes closed, and the
> vendored module guarded **host-side** so that no `packages/workdo/` file changes (verified
> mechanically: `git diff --stat -- packages/workdo/` is empty for the change).
>
> The decision is `App\Support\Commerce\SalePriceBase` — one predicate, `baseFor()`, which is
> `Product::ProductPrice()`'s OWN long-standing guard (`!empty(sale_price) ? sale_price : price`)
> lifted to the readers that lacked it. **THREE** readers were corrected, not two: implementing the
> decision found a third route the decision's own text does not name.
>
> | route | reader | before | after |
> |---|---|---|---|
> | one | `Product::ProductPrice()`'s flash-sale arm, flat **and** percentage | `0.00` | **`90.00`** (10.00, or 10%, off the 100.00 list price) |
> | one | the basket's `total_sub_price` for that line — the COD cash | `0.00` | **`90.00`** |
> | two | `WholesaleProduct::Wholesale_Product_price()`, no flash sale, no tier, no coupon | `0.00` | **`100.00`** |
> | three | `FlashSale::saleDiscount()` via `ProductController::product_price()`, **no flash sale at all** | `0.00` | **`100.00`** |
> | three | the same with a 10.00 flash sale | `0.00` | **`90.00`** |
>
> **Route three was not in the decision's text and is the widest of the three**: the `??` chain
> `$product->sale_price ?? $product->final_price ?? 0` fires on NULL alone against a `NOT NULL`
> column, so its fallback was dead and the storefront product-detail price endpoint answered
> `0.00` for a priced product in the plainest configuration in the system — no flash sale, no
> module, no basket.
>
> **NOTHING `J18` DECIDES WAS MOVED, and a mutation proves it rather than a promise:** replacing
> the new base with the list price unconditionally — a stacking position — reddens **10** existing
> tests. A genuine sale price still applies and still compounds with a flash sale (`72.00` off
> `80.00` at 10%), the price-list engine still discards a flash sale (`80.00`, not `72.00`), and a
> matching tier still replaces both.
>
> **WHAT IT COSTS A MERCHANT WHO MEANT `0`:** the sale-price field can no longer express "free".
> The form accepts an explicit `0` there (`sale_price` is `nullable|numeric|min:0|lt:price`) and
> cannot tell it from blank, because the writer stores `$request->sale_price ?? 0` into a
> `NOT NULL DEFAULT 0` column. A deliberate giveaway is expressed as **`price = 0`** with the sale
> price left blank — accepted (`price` is `required|numeric|min:0`), and still free on all three
> routes after the change. The merchant-facing note now says exactly that
> (`PriceExplanation::noteText()['blank_sale_price_is_absent']`, with an Arabic translation beside
> it).
>
> **RESIDUALS, named so they are not read as repaired.** Four more host readings of a stored `0`
> were measured and deliberately left, because each changes a DIFFERENT figure from the product
> price the owner ruled on: `ApiController::delivery_charge()` uses `sale_price` as a shipping-band
> input; `ApiController::cart_list()`'s `orignal_price` / `total_orignal_price` display the
> struck-through "was" price as `0.00` (a missing fallback rather than a `0` read as a price, and a
> Flutter contract key); `CartController`'s tax-preview totals; and `Cart::cookie_to_cart()`'s
> `carts.price` snapshot. Recorded on `GAP-310` for a separate disposition.
>
> Evidence: `tests/Feature/Commerce/J17ZeroSalePriceIsAbsentTest` (14 cases),
> `tests/Unit/Commerce/J17SalePriceBasePredicateTest` (6), three inverted KNOWN-BAD cases, nine
> mutations all caught, and `tests/Support/Security/bin/verify-j17-sale-price-base-on-mysql.php`
> — **25 checks, 0 failed on MariaDB 10.11.14**, which is where "a stored `0` reads back as
> exactly `0` off a `double`" is established rather than assumed.

### J18 — `GAP-311` / `PRICE-004`: which discounts may stack, in what order, against which base

| | |
|---|---|
| **The choice** | The stacking rule. There is none in the code and `PRICE-004` does not exist. |
| **Why it is yours** | Every option changes what shoppers pay. |
| **Measured** | Five layers compound, and their order is an emergent property of which function each sits in: `sale_price` overrides `price` → flash sale applies to the *sale* price → tax → coupon (on a line that already includes tax) → tax again. Driven: list `100.00`, sale `80.00`, flash 10%, 25% coupon → the shopper pays `54.00`, i.e. `100 × 0.80 × 0.90 × 0.75`. **The merchant configured offers summing to 55% off and the shopper got 46%.** `PRICE-005`'s auto-stacking half is breached; its lowest-price half holds. |
| **Consequence of not deciding** | **AMENDED 2026-11-29: `J17` HAS been repaired without taking a position here, so this was wider than it needed to be.** The three do edit the same expression, but `J17`'s repair changes the base only where the stored `sale_price` is `0` — i.e. where there is no second discount to order — so it is orthogonal to stacking. A mutation giving the flash sale the list price unconditionally (a `J18` answer) reddens 10 tests, which is how that orthogonality is held rather than claimed. `GAP-143`'s 267.00-vs-245.00 **is** still blocked: it is one tax band applied twice, which is a stacking question. |
| **Recommendation** | **Engineering recommends none of the stacking rules, because every option changes what shoppers pay and `PRICE-004` states no rule — choosing one would invent the pricing policy your standing instruction reserves.** The smallest safe interim posture is what ships: leave the five compounding layers exactly as measured and pinned (list `100.00`, sale `80.00`, flash 10%, 25% coupon → the shopper pays `54.00`, a 46% discount against configured offers summing to 55%), and keep `apply_smaller_price_rule` disabled — verified 2026-12-02, it is still commented out at `ProductPricing`'s `ProductPricingRule.php:41`, with `Price004PriorityVocabularyCensusTest` asserting in both directions that it stays so. **One recommendation engineering can make without choosing the rule:** express whatever you decide in the two-level vocabulary your merchants' own screens already speak — store-level `all_rules_condition` (`apply_all_rules` / `apply_first_rule`) and rule-level `rule_status` (`apply_with_other_rules` / `apply_this_rule_and_disregard_other_rules`) — so the decision needs no new concepts and no new merchant-facing words. **The cost of the interim:** `GAP-143`'s 267.00-vs-245.00 double-applied tax band and `GAP-346`'s discarded-flash-sale half stay unrepaired, and meanwhile merchants keep configuring offers that sum to one number and deliver another, which they will report as a pricing defect because in effect it is one — even though every layer is behaving exactly as written. The rule remains yours. `Blocks: IMPLEMENTATION` — agreeing with the entry's two named pricing repairs. |
| **Blocked** | Two pricing repairs — `GAP-143`, and `GAP-346`'s discarded-flash-sale half. `J17` is done. |


> **A CORRECTION TO THE PREMISE — MEASURED 2026-11-26.** This entry says there is no explicit
> discount-priority rule "in the code". That is true of the census it rests on — comment-stripped
> `Product.php` and `CouponBasketAllocator.php` — but **not of the codebase**. The vendored
> `ProductPricing` module ships an explicit, two-level, merchant-facing priority vocabulary, wired
> into both cart readers: at store level `settings.all_rules_condition` takes
> `apply_all_rules` (stack all) or `apply_first_rule` (first only); at rule level
> `product_pricing_rules.rule_status` takes `apply_with_other_rules` or
> `apply_this_rule_and_disregard_other_rules`.
>
> Two things follow for you. First, **you may already have the vocabulary you need** — your
> merchants' own UI speaks it, so a decision expressed in those terms needs no new concepts.
> Second, and more pointedly: **`PRICE-005`'s forbidden behaviour ships in the source, commented
> out.** `apply_smaller_price_rule` ("Apply rule for smaller price") is exactly the
> auto-pick-the-lowest that the approved text forbids; it is disabled, and a test now asserts in
> both directions that it stays disabled, so re-enabling it reddens a test carrying the decision's
> own wording.
>
> Limits, so this is not over-read: it governs only that module's own rules, not the seven pricing
> layers; it is module-gated and defaults to `none`; it is vendored; and both host call sites hand
> it an **already-discounted** price, so its rules compound rather than order. This is a source
> census, not a driven measurement, and is labelled as such. See `GAP-346`.

### J19 — `GAP-312` / `CUST-005`: must a product review require a purchase?

| | |
|---|---|
| **The choice** | Does a review require a completed purchase of that product, and what happens to reviews already published without one? |
| **Why it is yours** | It is a product rule. Phase 03 is engineering-complete, so inventing it here would be the scope decision `CLAUDE.md` §4.1 forbids. |
| **Measured** | A customer with **0 orders** posts a review and gets HTTP 200, `status 1`, published immediately, no moderation. No writer consults `orders`, `order_details` or `product_json`. **And there is nowhere to record the fact** — no `verified`, `is_verified`, `verified_purchase` or `order_id` column, asserted against the live schema rather than the migration. |
| **Engineering** | A column, a writer predicate and a badge. Small, once the rule exists. |
| **Separately, and already fixed** | A real cross-tenant defect found in the same work: two merchant-panel writers did not scope `product_id`, so one merchant could plant a review on another store's product and that store's own shoppers were served it (`GAP-313`). That needed no decision and is closed. |
| **Recommendation** | **Engineering recommends none on either part, because requiring a purchase decides whose words appear on a merchant's product page and what happens to words already published — a trust-and-content policy, not an engineering choice.** Smallest safe interim posture: add no column, change no review's visibility, and keep the measured behaviour recorded rather than assumed closed. **One half engineering CAN ground, because it is a measured impossibility rather than a preference:** whichever rule you choose can only apply to reviews written *after* the decision, because there is nowhere to classify the existing ones. Re-measured 2026-12-02 against the `product_reviews` migration — the table carries `id`, `category_id`, `product_id`, `rating_no`, `title`, `description`, `status`, `store_id` and timestamps, and **no** `verified`, `is_verified`, `verified_purchase` or `order_id` — so a retrospective rule would have to guess which existing reviews were purchases. **The cost either way:** with no rule, anyone holding a customer account publishes on any product with no purchase and no moderation, and the merchant's page carries words nobody had to earn; with a forward-only rule, the existing corpus stays unlabelled for good, so the badge truthfully means "verified since <date>" and not "verified". The rule remains yours. `Blocks: IMPLEMENTATION` — agreeing with the entry: the gate, not the tenancy fix. |
| **Blocked** | The gate. Not the tenancy fix. |

### J20 — `GAP-257`: may a `Paid` on a CANCELLED or RETURNED order credit the merchant's wallet?

**DECIDED 2026-11-29 — the owner's words, verbatim: "Terminal for credit, pay what it is now
worth." CLOSED. Do not re-ask.** Implemented the same day, in three parts:

1. **TERMINAL FOR THE CREDIT DIRECTION.** A cancelled or returned order credits nothing, whatever
   the financial row says. The refusal is inside `OrderFinancialService::markFinancialAsPaid()`,
   **not in a caller**, so both of its callers inherit it — that placement is `GAP-257`'s own
   lesson applied, since P4-F124 put the sibling check one caller deep and the other caller was the
   finance surface. Cases (C) a RETURNED order and (D) a cancellation whose row is non-terminal both
   go from **100.00 to 0.00**, and (D)'s ledger from **two `order_paid` credits against one debit**
   to one against one. The first credit is not retracted: it happened, and the debit beside it is
   what reverses it.
2. **NOTHING IS REFUSED AT THE DOOR**, which is the other half of the ruling and the opposite error
   already on record. `order_payment_status` still writes `orders.payment_status`, still answers
   success, and still leaves the audit line naming the actor and both values. What is withheld is
   the WALLET CREDIT; the deliberate route to it already exists and is a different door —
   `StoreFinanceController::addBalance()`, gated on `Add Finance Balance`, validating an explicit
   `amount` and REQUIRING a `description`. **No capability is lost**; a silent, unamounted,
   full-total duplicate of it is. The financial row is left alone rather than written `paid`,
   because a row reading `paid` whose money never entered the wallet would make the later `unpaid`
   path and the entitlement reversal DEBIT a credit that was never made.
3. **PAY WHAT IT IS NOW WORTH.** The credit is `orders.final_price`, not the financial row's
   `customer_total`. `customer_total` is NOT rewritten — the historical snapshot stays — and
   `paid_amount` records what actually entered the wallet, which is what both
   `markFinancialAsUnpaid()` and `OrderEntitlementReversal::amountToReverse()` fall back to, so a
   reversal can never take back more than was credited. Measured: a 100.00 order marked down to
   60.00 credits **60.00**. Floored at zero, so a negative total cannot make a `credit` row debit.

**THE AUDIT PREDICATE IS WIDENED, AND IT IS NOW ONE COPY RATHER THAN TWO EDITED IN STEP.** The
ruling asked for `delivered_status = 3 OR return_price > 0` in both copies because *"editing one
copy of a two-copy rule is this codebase's own recorded defect class"* — so the literal list that
lived in `OrderController::order_payment_status` and again in `Api\DashboardController` is now
`SettledOrderRule::isSettled()`, which **both doors and the credit guard read**. A test asserts all
three still read it and that neither door has grown a list of its own again. The widening is the
point: `Order::product_return()` does not move `delivered_status` (it stays 1) and writes
`return_price`, so the LINE-level return — the shape that credited the wrong figure — was outside
both traces. Both doors' log lines now also carry `return_price`, so an operator can tell a
line-level return from an order-level one.

**TWO RESIDUALS, named rather than left to be found.** (1) **A sub-cent is now possible at the
source**: the credit moved from a `decimal(15,2)` column to a `double` one. Driven on MariaDB
10.11.14 — a 60.005 `final_price` gives wallet **60.01**, ledger **60.01** and `paid_amount`
**60.01**, all three agreeing, because the conversion service rounds to two decimals and the engine
rounds into the decimal column. **So no rounding was added at the source**, and that is a
measurement rather than a judgement; SQLite stores 60.005 verbatim in all three places and cannot
ask the question. (2) The guard's **unreadable-order branch is defensive, not a workflow** — a
financial row cannot outlive its order, because `fk_order_financial_order` is `cascadeOnDelete()`
(measured; it refuted a test's first premise). The one shape that reaches it is an order and a
financial row naming different stores, and it credits the historical snapshot rather than refusing,
because a guard that withholds money must not fail closed on data it cannot read.

**Evidence:** `SettledOrderPaymentCreditTest` (the four end-to-end cases, three INVERTED, same
fixtures and figures), `SettledOrderCreditRuleTest` (10 cases: the predicate's truth table, both
audit copies, the figure, the floor, the cascade and the placement), and
`tests/Support/Security/bin/verify-settled-order-credit-on-mysql.php` (24 checks on MariaDB
10.11.14, 0 failures).

**This entry exists because the decision was named and never asked.** `GAP-257`'s disposition has
said "both are a change to a money rule and belong with an owner decision" since it was raised, and
it was not in this file — so the one place the owner reads did not contain it. Added 2026-11-26 by
the workstream sent to fix it, which found the money half reserved and the cases unmeasured.
**Numbered `J20`, not `J16`:** it was drafted as `J16` against the branch as it stood that
morning, and the branch gained its own `J16`–`J19` from other workstreams while this one ran, so
it was renumbered before the merge. The commit messages behind it still say `J16`; that is the
same entry.

| | |
|---|---|
| **Where** | `GAP-257`; `OrderFinancialService::syncFromOrder()`'s P4-F124 guard. Both doors: `OrderController::order_payment_status` (panel) and `Api\DashboardController` (app), each behind `Manage Order`. |
| **The choice** | Treat `delivered_status` 2 (cancelled) and 3 (returned) as terminal for the `paid` direction regardless of the financial row's state — or route a settled-order payment correction through the finance surface on both doors — or leave both as they are. |
| **Why it is yours** | It decides whether a merchant is credited for an order the customer cancelled or returned, and the opposite error is already on record: refusing at the door is the regression the settled-order echo fix exists to close, because a genuine late payment on a settled order has to be recordable. |
| **MEASURED 2026-11-26, through the real panel route, not traced** | `tests/Feature/Commerce/SettledOrderPaymentCreditTest` drives all four cases and reads the raw wallet row. The guard COVERS a cancellation and a refund whose reversal ran (financial row terminal): wallet stays **0.00**, no credit. It MISSES two. **(C) a RETURNED order** — nothing calls `OrderEntitlementReversal` for a return, so the row sits at `unpaid` and a `Paid` moves the wallet **0.00 → 100.00** on a fixture whose goods came back. **(D) a cancellation whose row is non-terminal** (a reversal that threw, or one predating P4-F124, whose unconditional update wrote the row back after the debit): the ledger ends holding **two `order_paid` credits and one `order_cancelled` debit for one order**, and the wallet keeps **100.00** of a cancelled order's value. That is the "credit the merchant a second time" P4-F124's own docblock names, now measured rather than inferred. |
| **One correction to the row** | Case (D) needs the order's OWN `payment_status` column to move, because `OrderObserver::updated()` returns early unless `wasChanged('payment_status')`. A `Paid` posted onto an order already reading `Paid` moves nothing — the first draft of the test read 0.00 for exactly that reason, which is a request that did nothing, not a defect that is absent. |
| **What engineering did ship, because it is not a money rule** | The register's stated mitigation — "an audit line already ships, so a double credit is reconstructible in the meantime" — was true of **one of the two doors**. `Log::warning('Payment status changed on a settled order')` existed only in `Api\DashboardController`, whose own comment names the panel door as the older and wider one. The panel door now carries the identical line and predicate, so a credit on a settled order names the actor on both. Nothing refuses, no figure moves. |
| **The FIGURE, which is the second half of the same decision, now measured** | A `Paid` credits the financial row's `customer_total` — the order's ORIGINAL total — while `Order::product_return()` has by then written `orders.final_price` down. Measured: a 90.00 line returned out of a 100.00 order leaves `final_price` **10.00** and `return_price` **90.00** with `customer_total` still **100.00**, and the credit is **100.00** — 90.00 for goods the merchant has back. So this decision has two parts and they can be answered differently: *may* a settled order be credited at all, and *how much* — nothing, or what the order is now worth. |
| **A residual of what engineering shipped, named rather than left for you to find** | `Order::product_return()` does NOT move `delivered_status`; it stays 1. The order-level `3` comes from a different door (`order_status_change`'s `return` arm), which leaves `final_price` alone. **So two different things are called a return**, and the audit line's predicate — `delivered_status` 2 or 3, the same on both doors — does not cover the LINE-level one, which is precisely the shape that credits the wrong figure. Widening it is one line in each of the two copies (the platform's own wider test is `delivered_status = 3 OR return_price > 0`), and editing one copy of a two-copy decision is the drift this codebase treats as its own defect class — so it waits for this ruling rather than being taken on a slice's authority. The gap is asserted by a test, so it cannot close silently. |
| **Blocked** | Nothing is waiting on you. The behaviour is pinned in both directions, so whichever way you decide shows as a failing test rather than as silence. |

### J21 — may the assigned DELIVERY DRIVER declare goods returned?

**DECIDED 2026-11-30 — "No — the courier may not declare a return."** The ruling and its accepted
cost are recorded verbatim in *DECIDED 2026-11-30 (batch six)* above; the table below is the question
as it was put, preserved unedited. **Built 2026-11-30**, and three things about the build are worth
reading beside the decision rather than discovering later:

* **It is a PRINCIPAL rule, not an edit to `PERMITTED[STATE_SHIPPED]`.** That row is the ORDER's
  vocabulary and every principal shares it, so deleting `return` from it would have taken the
  merchant's, their staff's and the operator's return out of SHIPPED as well. The rule is
  `FulfilmentStateMachine::DRIVER_FORBIDDEN` / `refusalForDriver()`, the same shape
  `refusalForShopper()` has for the other third-party principal.
* **Three doors admitted a courier's return, not one.** Measured with the assigned driver's own
  never-expiring token before the rule existed: `POST api/admin/status-change` (`delivered=return`)
  took `delivered_status` **6 → 3** with `return_status` 0 → 1 and `return_date` stamped, and **1 → 3**
  out of DELIVERED; `POST api/{slug}/order-status-change` did the same; and `POST
  api/{slug}/product-return` — the LINE-level return — took `products.product_stock` **5 → 7**,
  `orders.final_price` **100.00 → 50.00** and `return_price` 0.00 → 50.00. All three are now refused
  with each door's own already-translated *You do not have permission to perform this action.*
* **TWO READINGS WENT WIDER THAN THE AUTHORISING SENTENCE, and both are disclosed rather than
  taken silently.** That sentence says *"out of `STATE_SHIPPED`"*, and the headline says *"the
  courier may not declare a return"*. (a) The refusal is not scoped to one from-state, because
  `6 → delivered → return` composes to the identical row in one extra request — the shape this
  codebase has already measured twice on the courier webhook. (b) `product-return` is covered,
  because a courier refused at the two word doors otherwise reaches a LARGER stock and money effect
  through it. Both are the headline applied; narrowing either is a one-block revert and the code
  says which block.
* **One principal is deliberately NOT narrowed.** `Api\DeliverySyriaOrderController` also writes
  `delivered_status = 3`, but its principal is whoever holds the merchant's `deliverysyria_secret`
  rather than a `DeliveryBoy`. Extending a narrowing to a different principal by analogy is what
  this entry's own *"Why it is yours"* row reserves to you, so it is reported here and not changed.
  If you want it closed too, say so and it is the same rule asked at one more door.

| | |
|---|---|
| **Where** | `FulfilmentStateMachine::PERMITTED[STATE_SHIPPED]`, which holds `return` |
| **The choice** | Should a `DeliveryBoy` be able to move an order from SHIPPED to RETURNED? |
| **Why it is yours** | The same reasoning that narrowed the SHOPPER's transitions applies to the courier — and engineering must not extend a narrowing to a new principal by analogy. Who may declare goods returned is a commercial relationship, not a state-machine detail. |
| **Measured** | `PERMITTED[STATE_SHIPPED]` includes `return`, and **no vocabulary rule and no permission applies to a `DeliveryBoy`** on that path. The driver is a third party to the merchant, admitted by `OrderStateChangeAuthorization` with no permission at all, holding a Sanctum token that never expires. |
| **What follows** | A return credits stock and reverses the merchant's entitlement. If the courier may declare it, the merchant's inventory and balance move on a third party's word. If not, a genuine doorstep refusal has no path and the courier must call the merchant. |
| **Not taken** | Deliberately. The adjacent `J-`/`H4` question (`GAP-255`: `6 → 0 → 2` crediting stock for goods in transit) is the same family and already yours. |
| **Blocked** | Nothing ships on this. The machine is correct as written; what is undecided is whether it should be. |

### J22 — `GAP-319`: 39 ungated landing-page editor routes are reachable only because they crash

| | |
|---|---|
| **The choice** | Withdraw the 37 routes to 404, or gate them and then repair the views? |
| **Why it is yours** | Either option changes who can edit the platform's landing page. Repair alone would open the surface. |
| **Measured, and it inverts the finding** | Of 43 LandingPage routes with a missing view, the **4** that carry `isAbleTo('Manage LandingPage')` are exactly the ones that **do not** 500 — the gate fires first. The **39** with no gate are exactly the ones that 500. With four view aliases in place, a staff member with `type=staff`, **0 roles** and `isAbleTo === false` got **HTTP 200** on four editor paths. **So today the HTTP 500 is the only thing standing between a roleless staff member and the platform owner's landing-page editor.** |
| **And the repair is cheap, which is the danger** | The module ships 13 of the 20 missing views under a `details.`/`custom.` infix; a one-line host-side `@include` alias turned one route from 500 to 200 with no package edit. A well-meaning "fix the 500" lands the escalation. |
| **A trap in the gate-then-repair option** | The 4 gated handlers gate on `isAbleTo()` **alone**, which refuses the **platform operator** — the one principal who should be editing the landing page. "Add the same gate to the other 39" propagates that defect 39 times. |
| **If you withdraw** | The names must be kept: 12 of 45 are referenced by name, three of them first-party, and a merchant on the module's own existing section screens has buttons that 500 today. |
| **Recommendation** | **Withdraw — take the entry's "withdraw the 37 routes to 404" over "gate them and then repair the views".** It is the only option that creates nothing new and removes nothing anybody has: the surface is unusable today, so a 404 changes no user's capability and merely makes the existing refusal honest. The measurement is the argument — the HTTP 500 is the only thing between a `type=staff` member with **0 roles** and `isAbleTo === false` and the platform owner's landing-page editor, and with four view aliases in place that principal got **HTTP 200** on four editor paths; so "fix the 500" is the cheap, well-meaning edit that lands the escalation. Gating instead propagates a known defect: verified 2026-12-02, every one of the module's 14 `Manage LandingPage` sites is a bare `\Auth::user()->isAbleTo('Manage LandingPage')` with no operator-first test, and in this codebase that refuses the **platform operator** — the one principal who should be editing that page. **The cost, named:** withdrawal is a 404 at kept names, not a deletion (12 of 45 are referenced by name, three of them first-party), so a merchant on the module's own section screens keeps buttons that fail — 404 instead of 500, visibly broken rather than quietly repaired; and the platform's landing-page editor stays unbuilt until somebody gates it operator-first and repairs the views deliberately, which is a real feature deferred rather than a tidy-up postponed. `Blocks: NOTHING` — agreeing with the entry: nothing ships on this either way. |
| **Blocked** | Nothing ships on this. The surface is already unusable; the question is which way to make it safe. |

### J23 — `GAP-285`: should a Benefit/Tap return be refused when the charged amount does not match?

| | |
|---|---|
| **The choice** | Compare the captured charge against what this server actually sent the gateway, and refuse on a mismatch — or keep accepting whatever comes back? |
| **Why it is yours** | It would start **refusing returns that are accepted today**, on a path where the shopper has already been charged. |
| **The diagnosis is not what we first thought** | The comparison is fine at three decimals — `amountsMatch('10.123','10.123')` is true. **The loss is `serverPayableAmount()` rounding the server's own figure to two decimals before any comparison happens** (`round(10.123, 2) = 10.12`, driven through the real method). So a genuine 3-decimal charge is refused by the rounding, not by the comparison's scale. |
| **Live, not hypothetical** | `processBenefit()` sends `"currency" => $CURRENCY_NAME ?: 'BHD'`, so **BHD — three decimals — is the default for any store that has not set `CURRENCY_NAME`**, and BHD, KWD, OMR and JOD are all on this platform's own supported list for that rail. |
| **Engineering recommendation, and why it was not taken** | Do **not** change `serverPayableAmount()`'s rounding: `AuthorizeNetPaymnetController` uses that same figure as **the amount actually captured from the card**, so changing it changes what a card is charged on a different rail. Instead compare against `$state['cartlist_final_price']` — what `processBenefit()` passes to Tap verbatim as `"amount"` — so both sides are the same scale and no currency-exponent table is needed. That is the shape this codebase already uses one rail along. |
| **A hard limit on what engineering can establish** | Tap's charge-object field names cannot be confirmed from this environment without a credential, and the capture check itself is unreachable in tests (a live cURL constructed with `new` inside the handler). The sibling rail's own comment already records the same boundary: *"no amount-mismatch refusal is added, because the unit Tap posts back cannot be established from this environment."* |
| **Already closed without you** | The replay half: one charge id used to write **two** orders, and now claims. That needed no decision. |
| **Blocked** | Only the amount refusal. |

### J24 — `GAP-287`: a caveat on eleven merchant surfaces overstates its own risk by a thousandfold

| | |
|---|---|
| **The choice** | Re-word the caveat, or withdraw it? |
| **Why it is yours** | It is a sentence merchants read, on eleven surfaces, with an Arabic translation beside it. A more accurate wording is copy, and engineering must not write it. |
| **What it says now** | *"This figure is stored at limited precision and may differ from the ledger in the smallest units."* |
| **Measured, and it is wrong in both directions** | **(1) The stated basis is refuted.** Its docblock grounded the caveat in `orders.final_price` being *"FLOAT — about seven significant digits"*. `$table->float()` emits a MySQL **`double`**: `COLUMN_TYPE double`, `NUMERIC_PRECISION 22`, and **0 of 5 money values lose precision** — while the control, a column declared literally `FLOAT`, loses **3 of 5**. **(2) The magnitude is overstated by three orders of magnitude.** Over 10,000 accumulated rows the running total diverged from the exact decimal by **0.0000111163 on 253,136,425.00** — about a thousandth of a cent. The sentence promises a difference *in* the smallest units; the measured difference is a thousandth of one. |
| **Why engineering did not simply withdraw it** | **The migrations are not the schema**, and nothing in this environment can read production's `orders` table. A column altered by hand years ago reads however it was altered. Withdrawing a disclosure on the strength of a *fresh* schema would be the same error in the opposite direction. |
| **What engineering did do** | Corrected both docblocks, which are developer-facing and need no translation, and left the merchant string byte-identical. The existing Arabic is a faithful translation of a sentence that overstates, so it is wrong in the same way and by the same amount — **one content decision fixes both.** |
| **What would settle it outright** | `SHOW CREATE TABLE orders` on production. If the column is a `double` there too, the caveat can be re-worded to the measured magnitude or dropped; if it is a real `FLOAT`, the present wording is roughly right and should stay. |
| **Recommendation** | **Re-word, not withdraw — and the wording cannot be finalised until `SHOW CREATE TABLE orders` is read on production, which is the row's own "what would settle it outright".** Re-word rather than withdraw because the sentence is wrong in its *magnitude*, not in its *existence*: the stated basis is refuted (`$table->float()` emits a `double`, 0 of 5 money values lose precision against a literal-`FLOAT` control's 3 of 5), but a real accumulation error does exist — 0.0000111163 on 253,136,425.00 over 10,000 rows — so a withdrawal would tell merchants there is no imprecision when there is about a thousandth of a cent of it. Verified 2026-12-02: the live string at `MetricCaveat::FLOAT_PRECISION` is byte-identical to the quotation in this row, and `FloatPrecisionBasisIsRecordedTest`'s own docblock records the caveat as "still attached at four sites, deliberately" — so the four code attachments and the eleven merchant surfaces are two different populations and neither figure is the other's. **Why the production reading still gates the words, not just the decision:** if that column is a real `FLOAT` there, the error is the control's (`999999.99` → `1000000`) and the present wording is roughly right, so a re-wording written today to the measured magnitude would understate on the very column it describes. **The cost:** merchants keep reading an overstated sentence on eleven surfaces until you write the replacement, so the platform goes on telling them a money figure is less trustworthy than it measurably is — a trust cost, but in the conservative direction; and one content decision fixes the English and the Arabic together, because the existing translation is faithful to a sentence that overstates. `Blocks: NOTHING` — agreeing with the entry: the wording only. |
| **Blocked** | The wording only. Nothing else waits on this. |

### J25 — `GAP-244`: a competitor reads your unit cost from your public slug

| | |
|---|---|
| **The choice** | Drop `cost_price` and `user_email` from the two storefront product-detail responses, or leave them? |
| **Why it is yours** | It changes a public API payload, which your standing instruction reserves to you. |
| **Measured on a real response, both routes** | Store A's product carrying `cost_price 42.42` returns `"42.42"` to a **customer** token of store B, a **merchant** token of store B, and a **driver** token of store B — all three, because `custom.auth` keys on the tokenable class. **The case that matters is the merchant: store B's owner holds a legitimate token, needs only A's public slug, and reads A's unit cost on every product.** The payload also carries `created_by`, `detail`, `store_id` and over twenty product columns. |
| **And the e-mail is the ordinary case, not a contrivance** | `product-rating` stores a **`customers`** id; the review's `UserData()` joins **`users`**; the page prints that row's address. An attempt to *construct* a colliding `users` row **failed with `UNIQUE constraint failed: users.id`, because `customers.id = 1` and `users.id = 1` — the store's own merchant — already collide.** The field also defaults to `1`, which is the platform operator. |
| **Engineering recommendation** | **`unset()` both keys at both storefront handlers, unconditionally.** There is no principal on that surface for whom either field is legitimate — unlike the admin API, the storefront has no "who may see it" axis at all. |
| **The precedent is this repository's own** | The same question was decided on the admin API and the answer was `unset()` at the handler, whose docblock records that *"the client reads `cost_price` with a null-safe default"*. **So client tolerance for that key's absence is already established by our own prior finding.** `user_email` has no equivalent evidence, so that half wants a look at the shipped app before it moves. |
| **Two remedies NOT to take** | `$hidden` on the `Product` model would break the merchant's **own** app — their product list assigns `cost_price` on every row. And sourcing `user_email` from `customers` instead is **not** safer: it would publish the **shopper's** address on a public page. |
| **Blocked** | Only the narrowing. The measurement, the pins and all seven candidate-remedy mutations are done, so the change is three lines in two byte-identical twins — applied **twice** — plus the one test that currently pins the disclosure in the other direction on purpose. |

**Two findings registered this batch that are NOT owner decisions**, listed so nobody escalates
them by mistake: the public route reading every wishlist on the platform (`GAP-286`) and the
settings panel that switches another principal's setting off (`GAP-289`) are both engineering's to
fix, and are assigned or queued as such.

---

**What is already decided and must not be re-asked:** `H1`–`H5` above, and everything in sections
A–G. Section `J` is new on 2026-11-26; `J20`, `J32`, `J39`, `J48`, the four rows of *DECIDED 2026-11-29* and the four rows of *DECIDED 2026-11-30 (batch six)* — `J27`/`SAAS-004`, `D-25`+`P05-16`, `J21` and `P2.5-K-04` — are the entries in it that have been decided. (This sentence named only the first set until 2026-11-30, while batch six was already recorded above it: a duplicated statement of which decisions are closed is only safe if something checks it, and nothing checks this one.) In section `I`, `I15` and `I17` were decided on 2026-11-30 and are implemented. A recommendation in this file is a recommendation; only a dated `DECIDED` line is an answer.

### J26 — `GAP-342`: a field your Flutter app receives is permanently null, and its column does not exist

| | |
|---|---|
| **The choice** | Create `orders.return_status_message`, remove the key from the order payload, or leave it exactly as it is? |
| **Why it is yours** | All three readings are reserved to you by your standing instructions. Creating it is a **persistent migration**. Removing it is a **public-API compatibility change** on a path the shipped app parses. Leaving it is a decision to ship a field that can never carry a value. |
| **Measured** | `Order::order_detail()` writes `$order->return_status_message` into the order payload and `Api\DashboardController` reads it again — but no migration anywhere creates that column, and `Schema::hasColumn('orders', 'return_status_message')` is false. Eloquent returns null for an unknown attribute instead of throwing, so the field has always been null in every response. Your own committed contract fixtures record exactly that: `packages/workdo/Api/src/documentation/admin.json` shows it null. |
| **How it stayed hidden** | A TEST was the only thing in the repository suggesting the column exists. `OrderCancelRestockTest` built its own `orders` table and declared `return_status_message` in it, commented "Read by `Order::order_detail()`" — so the suite rendered a field the product cannot populate, and the suite agreed with itself. The invented column is now dropped and its absence asserted, which is how this surfaced. |
| **What each choice costs** | **Create it:** the feature presumably becomes buildable, but nothing today writes it, so the migration alone changes nothing a merchant sees — it is only worth doing if the return-message feature is wanted. **Remove the key:** the payload loses a field; your app parses this response, so if any screen reads the key without a null guard it would need checking first. **Leave it:** no change and no risk, but the next person to read the handler will believe the feature exists. |
| **Engineering recommendation** | **Decide what the feature is first, then pick.** We cannot tell from the repository whether the return message was planned and dropped or never built, and guessing produces either a migration nobody wanted or the removal of a key you intended to fill. If you tell us it was never a feature, removing the key is three lines and we will check the Flutter side for a null-unsafe read before touching it. |
| **Blocked** | Everything. No engineering action is correct until the intent is known, and none has been taken: the payload's shape is exactly what your app already receives. |

---

## K. Decisions raised by the 2026-11-26 Phase 06 decision-family batch

Six families (ADM, SAAS, KYC, MARKET, SUPPORT, and the Phase 03/04/05 CHAN/CUST/MKT group) were
measured against the **recovered** `DECISION-ID-REGISTER.md` texts rather than against derived phase
summaries. Each entry below states what ships **today**, measured, and why engineering stopped
rather than choosing. **Every mechanism named here is built, tested and inert or conservative by
default** — none of these decisions is blocking engineering, which is why work continued past them.

### J27 — `SAAS-004`: how many days of grace after a subscription lapses?

**The question.** How many days after `plan_expire_date` may a merchant keep taking **new orders**
before new selling is restricted?

**WHAT SHIPS TODAY — CORRECTED 2026-12-02; THE SENTENCE BELOW WAS TRUE WHEN WRITTEN AND IS NOW
FALSE.** Measured against the booted container: `config('saas')` is `['grace_period_days' => 14]`,
because the owner answered this on 2026-11-30 (*"14 days"*, recorded verbatim in *DECIDED
2026-11-30 (batch six)*) and the value was wired. **So the mechanism is LIVE, not inert: on day 15
after `plan_expire_date` a lapsed merchant's storefront stops accepting new orders.** This entry is
CLOSED and is kept only because a decided entry that disappears leaves the next reader unable to
tell an approved rule from an unasked one. **Why the stale sentence matters more than the figure:**
it is the entry's own *What ships today* line, so a reader checking whether the decision had taken
effect would have concluded it had not — and found an inert mechanism where a live selling
restriction exists. Found by the recommendation pass, in a NOTE from outside its own permitted
range rather than by anything that checks.

**A SECOND PART OF THE KEPT SENTENCE WENT STALE ON 2026-12-04, and it is the DOOR COUNT rather
than the grace value.** The quotation says the guard is wired at *exactly the three doors that open
a new order from outside the panel*. That was a list of route URIs, not a census. Inverting
`LapsedSubscriptionSellingGuardTest` onto every method in `app/` that creates an `App\Models\Order`
found **three more storefront entry doors with no guard**, which were therefore selling on day 15
while the three listed here refused: `POST {storeSlug?}/whatsapp` and `POST {storeSlug?}/telegram`
(the checkout payment list's relay options, both reaching `PaymentController::whatsapp()`, which
writes an `Order::SOURCE_STOREFRONT` row with no gateway in it) and `POST api/{slug}/order-save`.
All six carry the guard now. The quotation below is still kept unchanged, for the same reason as
before.

**The original sentence, kept unchanged:** `config/saas.php`'s grace value ships **NULL**, so the
whole mechanism is **inert and nothing changes for any live merchant.** The guard (`LapsedSubscriptionSellingGuard`) is
wired at exactly the three doors that open a new order from outside the panel — `POST
{storeSlug?}/process-order`, `POST api/{slug}/place-order` and its `-guest` twin — enumerated from
the route table, not guessed. Both handlers take their store from `getStore($slug)`, **the same
source the guard reads**, so the gate and the handler can never disagree. The ~20 gateway callback
controllers are deliberately **not** gated: each continues a checkout that already passed the door,
and refusing there would reject a sale after the shopper's money had moved.

**Why engineering stopped.** `SAAS-004` makes the restriction *conditional on a grace period* and
states no length. Measured as an identifier across `app/ database/ routes/ resources/ config/
packages/workdo/`: **one hit, and it is `config/jwt.php`'s unrelated `blacklist_grace_period`.** So
there is no existing value to infer from. A non-whole-number reads as unset, never as zero, so a
typo cannot start stopping sales.

**What is preserved regardless, asserted positively:** `track-order`, `order-track`,
`support-ticket`, `add-ticket`, `store-ticket`, `cart` and every panel route carry the guard on
**none** of their declarations. The refusal is never 401 (the Flutter client force-clears on any
401): JSON gets 403, browsers a redirect, and the message does not disclose the merchant's billing
state to a shopper.

### J28 — `SAAS-002`: does renewing a plan ADD to unused time, or restart from today?

**The question.** A merchant with 20 days left renews a monthly plan. Do they get 30 days, or 50?

**DECIDED AND IMPLEMENTED, 2026-12-02.** The ruling, verbatim: *"The owner has already approved
preserving unused paid subscription time. Implement renewal against the valid existing paid expiry
when it remains in the future, rather than discarding the remaining entitlement. Preserve the
approved financial safeguards."*

**What shipped.** `User::assignPlan()` now measures the period it grants from
`App\Support\Saas\RenewalAnchor`, which answers the merchant's stored `plan_expire_date` when — and
only when — the plan being assigned is the one they already hold and that expiry is readable and
has not passed. Otherwise it answers `now()`, byte-identical to before. So a merchant with 20 days
left who renews a monthly plan now receives those 20 days plus a full month: **0 of the 30 days they
pay for are days they already held**, where it was 20 before, and five months survive a yearly
renewal where they used to be discarded.

**What was previously recorded here, kept because it is the measurement the ruling answered.**
*"`User::assignPlan()` recomputes expiry from now, so they get one month from today — 20 of the 30
days they paid for were days they already held. Worse on a yearly plan. `SAAS-002` lists «التجديد»
(renewal) and says nothing about unused time. This is a business rule on a money path, so the
behaviour was pinned as-is by a test rather than changed."* The three pins named there
(`test_an_early_renewal_discards_the_unused_days`,
`test_a_months_payment_extends_service_by_only_the_days_not_already_held`,
`test_an_early_renewal_of_a_yearly_plan_also_discards_the_remainder`) are **revised, not deleted**:
each now requires the accumulating answer and refuses the old one, each carries its predecessor's
reasoning verbatim, and `test_a_renewal_after_the_period_ended_starts_from_today` was correct under
both rules and is unchanged as the control.

**ONE HALF IS STILL YOURS AND WAS NOT INVENTED.** The ruling speaks of *renewal* — "the valid
existing paid expiry" is the expiry of the plan being renewed. **A change to a DIFFERENT plan still
recomputes from today**, pinned by
`SubscriptionRenewalTest::test_a_change_to_a_different_plan_still_recomputes_from_today`, because
carrying a remainder onto another plan is a separate commercial question in both directions: on an
upgrade it hands the merchant a stretch of the dearer plan bought at the cheaper plan's price, and a
*floor* at the old expiry on a downgrade would stop an operator shortening a subscription at all.
If you want the remainder carried across plans, that is the case to revise.

**THE SAFEGUARD QUESTION THIS RAISES, STATED PLAINLY BECAUSE IT IS NOT CLOSED.** Recompute-from-now
was *idempotent*: running it twice wrote the same date, so a duplicated gateway callback moved no
entitlement. Accumulation cannot be idempotent without knowing which payment it is for. Measured
2026-12-02, over comment-stripped source so the census cannot be satisfied by prose about itself:
**56** files under `app/` call `assignPlan()` in code. **Five gateway controllers** reach the replay
guard (Tap, Cashfree, Mollie, Paytm, Benefit — six files counting the shared trait), and the
reconciler (`PlanPurchaseSettlement`) has its own purchase-intent check. That leaves **49 routed
classes that call `assignPlan()` with neither — 42 of them payment-gateway returns**, the other
seven being bank transfer, the plan screens, the plan-request screen, the store screen,
registration, login and the locale switch. On those 42 rails a merchant who re-presents their own
return while their paid time is still live now gains a period per replay, where before they would
have LOST time by doing it. (Several of the 42 carry `GuardsGatewayReturn`'s claim machinery; this
lane did not measure whether that stops a replay, and does not claim it does.) `Blocks: RELEASE` — the ruling is implemented and nothing waits on you, but the replay
guard's roll-out to the remaining rails is the work that makes it safe at scale, and it is a lane of
its own.

### J29 — `SAAS-001`: what allowance does a merchant with NO readable plan get?

**What ships today.** The refusal each handler already has for an **exhausted** allowance — the
conservative choice. Before 2026-11-26 both doors crashed instead: `StoreController::store()`
answered HTTP 500, and `ProductController::store()`'s `catch (\Exception)` showed the merchant
`Attempt to read property "max_products" on null` — **a database column name in a user-facing
message** (`GAP-354`). Both shapes are real: `users.plan_id` is nullable and
`PlanController::destroy()` repoints no subscribers.

**Why engineering stopped.** Whether "no plan" should mean zero, one, or a free-plan allowance is a
commercial choice. **No allowance was invented.**

**Recommendation.** **Engineering recommends none of "zero, one, or a free-plan allowance", because an allowance is a commercial grant and inventing one would create a tier the platform does not have.** The most reversible posture that creates nothing new is the one that ships: keep the exhausted-allowance refusal for an unreadable plan — it grants nothing, it is already the conservative branch, and verified 2026-12-02 it is now a real refusal rather than the two crashes it replaced (`StoreController`'s store guard reads `if ($plan && ...)`, and `ProductController`'s `max_products` comparisons sit behind the same shape, with the docblock recording the old user-facing `Attempt to read property "max_products" on null`, `GAP-354`). What stays unbuilt is any notion of a no-plan entitlement, so the state is reachable and unhandled: `users.plan_id` is nullable and `PlanController::destroy()` repoints no subscribers. **The cost:** a merchant in that state cannot add a store or a product and is told their allowance is exhausted — a true statement about their allowance and a misleading one about their situation — and because an operator's own plan deletion reaches it, support will meet it. One repair needs no ruling from you and should not wait for one: a message naming an unreadable plan instead of an exhausted allowance invents no allowance. `Blocks: NOTHING` — agreeing with section K: the refusal is safe, nothing waits, and the residual is wording engineering may fix.

### J30 — `SUPPORT-004`/`005`: four values for support access, and whether to enforce it at all

**The mechanism is built** (`SupportAccessGate`, `SupportAccessGrants`, `SupportAccessAudit`,
`SupportAccessScope`, `AccessKind`; models `SupportAccessGrant`/`SupportAccessApproval`; tables
`support_access_grants` / `_approvals`): *temporary* (`expires_at` NOT NULL; a null expiry reads as **expired**), *scoped*,
*consented* (only the tenant root may consent; `consented_at` is outside `$fillable`), *audited*
(the existing `audit_logs`). The emergency path is separate by **disjoint predicate**, enforced
structurally rather than by policy: `UNIQUE (grant_id, approver_id)`, the grantee's own approval
never counts, **one recorded decline is fatal** however many approvals sit beside it, and a zero
requirement refuses rather than self-approving.

**The decision.** `support_access.enforce` ships **`false`**. `true` with an empty grant table would
refuse **every** support login on first deploy, and the merchant consent screen is not built.

**The input you do not have yet, and can get for free.** Enforcement being off is **not silent**:
every ungranted support login writes a `support_access_ungranted` row. So the size of the gap
becomes **countable before it is enforced**, and that count is the best input to this decision.
Both modes run in CI.

Three further values are placeholders — duration (1440 min / 240 emergency), scopes (five, derived
from existing permission families), approver count (2). The *existence* of a bound is enforced; the
numbers are yours.

**ONE THING TO KNOW BEFORE YOU SETTLE THE NUMBER `2`, added 2026-12-01 from the independent
authorization review of the operator queue.** The `emergency` path authorises a cross-tenant reach
**with no merchant involvement at all** — its entire strength is "two distinct eligible operators,
neither of them the grantee". So the protection that number buys depends on **how many
`users.type = 'super admin'` rows exist, and who can mint one.** If the platform runs with two
operators, "two distinct approvers" is every operator you have; if one operator can create another,
the bound is self-serviceable.

That is a **pre-existing operator capability which this change neither widens nor narrows** — it is
not a defect introduced here, and the review found no hole in the queue itself. It is stated because
the number you are being asked to approve means something different at two operators than at twenty,
and nothing else in this package says so. Two sub-questions: who may approve (today `null` = any operator but the grantee;
**there is no support-lead role in `roles` to name, and inventing one would be inventing an org
chart**), and whether a merchant's staff may consent (today no — tenant root only; narrow is
reversible, wide is not). All of it is in
`docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`, ratcheted in **both**
directions against the real config.

**Context that changes how this reads:** the register row for this requirement (`GAP-197`) said no
impersonation door existed and called that absence a security property. **It was false** — the door
is at `StoreController::LoginWithAdmin()` with no consent, expiry or scope constraint. So
`SUPPORT-004` **narrows an existing unconstrained door**; it does not open a new one.

### J31 — `KYC-002`: which identity documents, and what happens when one lapses?

**The mechanism is built and INERT BY CONSTRUCTION.** `config('kyc.document_kinds')` ships **empty**
and therefore **refuses every upload**. Eleven questions follow from that one blank, all in the
workstream's own notes; the four that matter most: which documents per subject type **and** per
authority; validity periods; who may approve beyond "the platform operator"; and **what a lapse
costs** — today, measured and asserted, **nothing happens**. Nothing in the product *depends* on a
verification: no payment method, no plan.

`KYC-003`'s separation is structural rather than procedural: unique on `(store_id, authority)`,
`authority` ∈ `{store_syria, payment_provider, government_licence}`, and **no column anywhere
answers "is this store verified" without naming an authority** — asserted in all six ordered pairs.

**UPDATE 2026-12-06 — TWO OF THIS QUESTION'S FOUR LIMBS ARE NOW CLOSED, so the paragraph above is
kept as the question you were asked and is no longer the state of the product.** The document list
was answered on 2026-11-30 (*"Store Syria cells only, for now"*) and two of the six cells hold nine
kinds, so `config('kyc.document_kinds')` does **not** ship empty and an individual and a company can
both be verified for the Store Syria authority today. And **what a lapse costs is ruled and built**:
a lapsed or expired verification pauses **withdrawals** from that store's balance — per authority,
configurable, defaulting to restrict, with the existing notice window and grace period — and
nothing else. The store keeps selling, its orders are unaffected and payments into its balance carry
on. So *"nothing in the product depends on a verification"* has stopped being true, which is the
sentence a reader of this page would otherwise still act on. The refusal is taken at both withdrawal
doors in `StoreFinanceController` rather than on the screen, and the operator's review queue now
states the consequence and its limits in Arabic and English.

**WHAT REMAINS YOURS ON THIS QUESTION:** validity periods per authority, and who may approve beyond
the platform operator. Also unchanged: the four `payment_provider` and `government_licence` document
cells stay empty by your own answer, so those two authorities still refuse every upload — and the
withdrawal restriction cannot fire on them, because a verification that was never valid cannot
lapse.

### J32 — **SECURITY**: identity documents are stored under a document root that serves files

**This is the one entry in section K that is not merely a policy blank.**

KYC documents are private by every means engineering controls: a local disk rooted at
`storage/app/private/kyc` with **no `url` key**, filenames of 64 hex characters from
`random_bytes(32)` with **no extension** and nothing of the merchant, kind or time in them, no URL
ever minted, and a census allowing **exactly one class** to name the disk.

**What engineering cannot do here.** Per P1-SEC-40's own live measurement, the deployed document
root **is the repository root** and `.htaccess` carries no deny rules by standing instruction — that
measurement records `GET /storage/logs/laravel.log` answering **200** with 3,421,645 bytes. **So on
that host a directory choice is not a control.** Engineering guarantees the path is unguessable; it
cannot refuse a client that already **knows** the path.

**The decision — APPROVED, and implemented in the repository.** The written deny rules at
`docs/security/p1-sec-40-apache-deny.conf` (GROUP 2 refuses `^/storage/(logs|framework|app)`, which
covers this root) are armed in the served `.htaccess` files, and the nginx snippet
`p1-sec-40-nginx-deny.conf` carries the same rules for a server that ignores `.htaccess`. The
document root was **not** moved. A test couples the disk root to the rules, so moving the document
root out of `storage/app` fails rather than silently losing the coupling; a second test asserts both
that the directives are present and that the served files are no longer directive-identical to
`main`, which is how they were kept inert. Verified on real Apache 2.4 and real nginx 1.24 against a
throwaway document root by `tests/Support/Security/bin/verify-document-root-deny-rules.sh`, with the
merchant's own authorised download door preserved. **No production deployment or configuration
change was made or is authorised, and issue #120 remains a separate unresolved obligation that this
does not address.** Related and separate: encryption at rest under a key
**separate from the published `APP_KEY`** — `APP_KEY` is in git history and unrotated, so it is an
encoding, not a control.

### J33 — `MARKET-003`: the marketplace's commercial model

**Not actionable by the plan's own words**, which is why this is a question and not a gap.
`MARKET-003` reads «عند اعتماد نموذجها التجاري» — *once its commercial model is approved*. That
approval is nowhere in the repository. Measured: `add_on_managers.monthly_price` and `yearly_price`
exist and are **0 in all 70 vendored manifests**. No pricing model and no revenue split were
invented. `MARKET-001`'s developer-submission half is blocked on this and on nothing else.

### J34 — `MARKET-002`: what is the review standard an app must meet?

The review **record** and the four review inputs are built, read **statically** (never by running
the package), and the operator screens exist. What the plan does not state is the *standard*.
Measured, the existing machinery is weaker than it looks: `Check_Parent_Module()` exists but **0 of
70 manifests declare `parent_module`, so it has never fired**; `version` is in all 70, read in
exactly one place through `sprintf('%.1f')`, and **nothing compares two versions**; and the only way
to learn a package's permissions was to **run** its seeder.

**Recommendation.** **Record a deferral of `MARKET-002`'s standard alongside `MARKET-003`/`J33`, for the same reason you gave on 2026-11-30 — and record it as yours, because §4.1 is explicit that an engineering report deferring something is not a deferral.** The grounds are in the batch-four block above: the marketplace's commercial model is `OWNER-APPROVED DEFERRED` and `MARKET-001`'s developer-submission half is deferred with it, so there are no submissions to review; a standard written now would be written against nothing and would be engineering inventing a commercial acceptance bar. **The cost, named with the measurement that makes it concrete:** `MARKET-002` stays visibly open, and the machinery stays weaker than it looks — re-measured 2026-12-02, `ModuleController::Check_Parent_Module()` exists and **0 of 70** `module.json` manifests declare `parent_module`, so it has still never fired; `version` is in all 70 and nothing compares two versions; and learning a package's permissions meant running its seeder. So if an app is ever admitted, the platform has four review inputs and no bar — and naming the bar later is cheap, while admitting an app before it exists is not reversible. The standard itself remains yours. `Blocks: NOTHING` — agreeing with section K; what cannot happen without your word is the *disposition*, because a deferral needs a decision behind it.

### J35 — `ADM-001`: must the platform dashboard carry operator DECISION QUEUES?

Every one of the six dashboard cards is a count or a name linking to a list; nothing says what needs
the operator's decision today. The design system already ships `<x-ss.attention>` for that shape and
three candidate queues have data.

**Why engineering did not guess.** `plan_orders.payment_status` *does* have a classified vocabulary,
and that classification records `pending` as **"awaiting the payer OR the operator"**. So a count of
pending plan orders is **not** a count of operator decisions, and separating them means defining an
operator workflow the one-line recovered text does not state.

**Recommendation.** **Yes, the dashboard should carry decision queues — but add no queue derived from `plan_orders.payment_status`, and surface the one queue whose rows are the operator's by construction.** The entry's own measurement rules out the obvious candidate: `pending` is classified as "awaiting the payer OR the operator", so a count of pending plan orders would send the operator to rows they cannot act on. What needs no new workflow definition already exists — verified 2026-12-02, `platform/approvals` is backed by `App\Models\OperatorActionApproval` (`IAM-003`, "one request for a dangerous operator action, and its approval") with `approve` and `reject` actions, so every row in it is an operator decision by definition rather than by interpretation; and `<x-ss.attention>` exists and is already in production use on four views, so the shape costs nothing to adopt. **The cost of this answer:** it is the *narrow* one. It leaves the other two candidate queues unsurfaced, so the dashboard still will not tell the operator everything that needs them — and separating "awaiting the payer" from "awaiting the operator" on plan orders, which is where the volume is, still needs the operator workflow the one-line recovered text does not state. That definition remains yours. `Blocks: NOTHING` — agreeing with section K: nothing waits, and no screen or capability was added pending your ruling.

**DECIDED 2026-12-06 under the Phase 06 delegated authority over administrative controls and
workflows, and the answer is WIDER than the recommendation above.** The recommendation's own named
cost — *"it is the narrow one … the dashboard still will not tell the operator everything that needs
them"* — is what ruled it out: §4.1 forbids leaving an approved requirement substantially unbuilt,
and five of the six by-construction populations would have stayed invisible, including both KYC
queues, which are merchants waiting on the platform. What shipped is one screen,
`platform/decisions`, listing **six** populations whose rows are the operator's by construction —
`operator_action_approvals`, awaiting support-access grants, KYC records, KYC documents, plan
requests and pending module reviews — merged oldest-first, each item naming what is asked, both
outcomes' consequences, who asked, how long it has waited and on behalf of which store. It is
**read-and-route**: no POST route of its own, no second executor, each item linking to the existing
screen that already records the actor, timestamp, reason and bilingual refusal. **Both exclusions
this entry's reasoning implies are honoured and asserted**: `plan_orders.payment_status = pending`
stays out for the reason given above, and `store_withdrawals.status = pending` stays out because its
approve door carries `finance.permission:` and resolves `financeStoreId()` — a decision taken inside
the merchant's own store, which the operator cannot clear. The screen names both exclusions in both
languages. Full ruling, alternatives and costs:
`docs/development/phase-6/PHASE-06-J35-OPERATOR-DECISION-QUEUE.md`. Evidence:
`tests/Feature/Saas/OperatorDecisionQueueTest` — 17 cases, 151 assertions, four mutants caught.
**What remains open on `ADM-001` is NOT this**: it is `E4`, the owner's scope reading of the
recovered one-line text, plus human acceptance.

### J36 — `CUST-003`: which of 27 storefront product reads must filter `status`, and which must not?

Four **search** doors were closed on 2026-11-26 (`GAP-351`) — including a header dropdown that put
unpublished product names in the source of **every storefront page**. A comment-stripped,
brace-matched-per-method census then found **26** storefront methods reading `products` with no
`status` predicate: `place_order`, `apply_coupon`, `confirm_order`, `ordersave`, `product_detail`
and `wishlist` among them.

**Several of those must NOT filter.** An order that is already placed must still resolve its product
after the merchant unpublishes it, so a blanket predicate would break fulfilment. The decision is
which are **discovery** surfaces and which are **fulfilment** surfaces. Carried meanwhile by a
**bounded** assertion, so closing a door cannot redden it — only opening a new one.

**UPDATED 2026-12-01 — 26 → 27: A TWENTY-SEVENTH DOOR APPEARED, AND IT IS A THIRD KIND THIS
QUESTION DOES NOT YET HAVE A CATEGORY FOR.** `Api\ApiController::tax_guest` entered the population
when `P4-F079` (commit `ae184bfc1`) fixed it quoting **zero tax for every store, product and
basket** — it built `Tax::TaxCount()`'s argument with no `product_tax_id`, so `Tax::find(0)` was
null and the computation was gated off. The fix added a store-scoped product read whose only purpose
is to obtain that product's `tax_id`. The bounded assertion reddened on the integration tip, which
is the carrier working as designed, and the door was attributed to its commit rather than absorbed.

**IT IS NEITHER DISCOVERY NOR FULFILMENT: IT IS A PRICING QUOTE**, and the two categories above do
not decide it. Measured in both directions on 2026-12-01 rather than argued:

| | |
|---|---|
| **with** `->where('status', 1)` | a product deactivated between basket and quote is quoted **0.00** tax instead of 15.00 — **`P4-F079` reintroduced**, for exactly the products a shopper is most likely to meet it on |
| **without** it | the quote is correct and matches what the order writer will charge |

**So the edit that makes the census green is the edit that reintroduces the defect.** And the harm is
not confined to the quote: `place_order`, `confirm_order` and `ordersave` are all themselves in this
population, so with the predicate a shopper would be **shown one total and billed another** — worse
than either answer alone. Left unfiltered, recorded at the census entry with that measurement, and
pinned by `GuestTaxEndpointTest::test_a_deactivated_product_is_still_quoted_its_correct_tax` plus an
assertion that the door stays in the population, so adding the predicate reds and names the
consequence. **No engineering choice is being made here by default** — the quote simply must not
become the availability gate, because that would answer this question by side effect in the one
place where the symptom is a silently wrong number rather than a refusal.

**Recommendation.** **Adopt the three-way partition the measurements already imply: filter `status` on discovery surfaces only; leave fulfilment reads unfiltered; and treat the pricing quote as a third kind that must not filter either.** The decisive case is measured in both directions rather than argued — with the predicate, `Api\ApiController::tax_guest` quotes **0.00** tax instead of 15.00 for a product deactivated between basket and quote, which is `P4-F079` reintroduced on exactly the products a shopper most often meets it on; and because `place_order`, `confirm_order` and `ordersave` are themselves in this population, filtering the quote alone would show one total and bill another, which is worse than either answer. Verified 2026-12-02: `GuestTaxEndpointTest::test_a_deactivated_product_is_still_quoted_its_correct_tax` is present, so the negative cannot decay quietly. **The cost, and it is the part this answer does not solve:** a deactivated product stays reachable by direct id on every fulfilment and quote door, so "unpublish" never means "unreachable" — a merchant who unpublishes to stop selling will find a shopper already holding the id can still be quoted and billed, and closing that needs a deliberate availability gate at the order writer, not a `status` predicate on 27 reads. **And the partition must be recorded door by door**, because the **27** and the census's bound of **25** count different populations: a future door filed in the wrong category produces a silently wrong number rather than a refusal, which is the one failure shape this question keeps producing. `Blocks: NOTHING` — agreeing with section K and with the entry's own "no engineering choice is being made here by default"; the bounded assertion carries it meanwhile, and what cannot be dispositioned without your ruling is `CUST-003`.

**THE TWO FIGURES IN THIS QUESTION COUNT DIFFERENT POPULATIONS, AND CONFLATING THEM IS THE OBVIOUS
MISTAKE, so the reconciliation is written down once, here, rather than repeated.** The **27** is
every storefront product read with no `status` predicate, on the basis this question was first
drafted (before `GAP-351`'s fixes). The census's **bound of 25** counts the same rule over the two
files it walks, *after* those fixes: `26 − 2` (`ApiController::search` and
`HomeController::search_products`, the two of `GAP-351`'s four doors that live in those files)
`= 24`, `+ tax_guest = 25`. Neither number is wrong and neither is the other's.

### J37 — `MKT-005`: activate the existing referral engine, or leave referrals unbuilt?

Vendored `ProductAffiliate` implements customer-refers-customer with a reward in all but name, and
`ARCH-002` forbids a second engine — so the question is whether to **activate**, not whether to
build. **Nothing was built, deliberately.**

One measured caveat that sharpens this: the referral substrate's **tables do not exist in the host
schema at all** (`reward_club_points`, `customers.total_club_point`, `affiliate_code`,
`affiliate_transactions` — host migrations NONE, vendored for all four), so
`Schema::hasColumn('customers','total_club_point')` is **FALSE** and nothing in the suite can verify
that code, activated or not. The VIP half **is** built, as a `min_loyalty_points` segment rule
gated on `Schema::hasColumn` — named VIP tiers *with benefits* remain marketing policy.

**Recommendation.** Take *"leave referrals unbuilt"* — do not activate `ProductAffiliate`. The entry's own
measurement is the argument: all four pieces of the substrate (`reward_club_points`,
`customers.total_club_point`, `affiliate_code`, `affiliate_transactions`) have **no host migration**, so
`Schema::hasColumn('customers','total_club_point')` is false and *"nothing in the suite can verify that code,
activated or not"* — activating would put a customer-reward path live on tables this schema does not declare
and no test here can reach. *(Re-checked 2026-12-02: the only host-migration hits for the first two names are
**comments** inside `2026_11_27_000100_create_loyalty_point_transactions_table.php` saying they are not in this
schema — the census-reads-comments trap, and the claim holds.)* **The consequence, with its cost:** `MKT-005`
stays NOT IMPLEMENTED, no customer-refers-customer reward ships, and named VIP tiers *with benefits* stay
marketing policy; and nothing is saved by waiting, because a later yes still needs the same four migrations
plus a reward-value decision that is yours. `Blocks: IMPLEMENTATION` — activation, which no lane may take
alone; nothing shipping depends on it.

**ANSWERED 2026-12-02 — THE RECOMMENDATION ABOVE WAS REFUSED, AND REFUSED CORRECTLY.** (A bolded
paragraph rather than a second `### J37` heading, for the reason `J43`'s answer gives.)

The ruling: *"**Do NOT accept an indefinite referral deferral merely to close the requirement.**
Complete the original approved referral and loyalty scope using the existing architecture. **Recover
approved reward rules first.** Do not invent monetary reward policies. Prepare necessary
development/test migrations and verification without executing production changes."*

**WHY THE REFUSAL WAS RIGHT, STATED PLAINLY BECAUSE THE RECOMMENDATION WAS MINE.** The argument above
is that the substrate has no host migration, so *"nothing in the suite can verify that code,
activated or not"*. That is true and it is not a reason to leave the requirement unbuilt — it is a
description of the first task. The owner's reading is the correct one: **the migrations are part of
the work.** And the cost of the recommendation was not neutral, which the entry itself half-admits
(*"nothing is saved by waiting"*): leaving it unbuilt kept four cross-tenant and arithmetic defects
on a money path **invisible**, because nothing could reach them.

**THE APPROVED REWARD RULES, RECOVERED FIRST, AND THERE ARE NO NUMBERS IN THEM.** Recovered from
`docs/development/master-plan/` before a line was written. The whole of what the plan says about
rewards is three sentences — `MKT-005` «نقاط ولاء وVIP وإحالات مع سجل حركات», `MKT-006` «عكس
المكافآت عند الإلغاء والاسترداد», `CUST-002` «عزل العناوين والطلبات والمفضلة والولاء» — plus the
Phase 05 constraint «دون إنشاء نظام محاسبي موازٍ». **Measured across both recovered texts and the
decision register: not one percentage, threshold, tier or currency amount appears anywhere.** So the
plan names the mechanism and leaves every value open. The reward percentage is therefore the
MERCHANT'S own `affiliate_settings` row, `is_enable` defaults to `0`, and **nothing is rewarded
anywhere today** — the `kyc.document_kinds` shape: built, gated, logged and closed until somebody
decides.

**FOUR MIGRATIONS PREPARED, DEVELOPMENT AND TEST ONLY, NONE EXECUTED AGAINST PRODUCTION.**
`affiliate_settings`, `affiliate_transactions`, `transaction_orders` and the three `customers`
columns. Their basis is the **vendored migration source** and not a measured production dump —
stated as the weaker basis it is, because these tables are not in the dump either — so the four
vendored files are **pinned by hash** and their column sets compared, in
`ReferralSubstrateMigrationParityTest`. Every `down()` is a documented no-op, for the Gate F reason
one column worse: `commission_amount` is money owed to a person, and the tables may have been
created by the module in an environment where it is installed. The host migration deliberately does
**not** copy the vendored backfill of a random `affiliate_code` for every existing shopper — a data
write does not belong in a migration nobody has approved for production, its uniqueness check is
cross-tenant and guarantees nothing without an index, and a code nobody asked for is a referral
identity attached to people before any merchant has switched a programme on.

**AND THE PATH WAS WRONG IN FOUR WAYS, ALL ON A MONEY PATH, NONE PREVIOUSLY REACHABLE** — recorded in
full as `GAP-960`: the referrer was matched **across tenants** (and `Customer` being in
`scoped_models` is exactly why it looked safe: no tenant resolves for a shopper and `null_tenant`
is `open`); "has this buyer already earned" was asked of a table in no scope at all **and per buyer
rather than per order**, so a shopper's second referred order paid nothing; the balance was a
read-modify-write where `increment()` is atomic; and a shopper arriving with their **own** code was
paid a percentage of their own order. All four are closed in `App\Support\Referrals\ReferralRewards`,
which `Utility::affiliateTransaction()` now delegates to, so the fix reaches all seven call sites
without touching any of them.

**A FIFTH CAME FROM REVIEWING MY OWN CLASS AGAINST THE PROJECT'S AUTHORIZATION CHECKLIST, NOT FROM A
FAILURE.** `reverseFor()` is public and took the store from the OBJECT it was handed, so a caller
choosing that value would aim a balance DEBIT at another tenant's log row. The store is now re-read
from the `orders` row, which a caller cannot choose — CLAUDE.md's rule applied to an internal caller,
because "its only caller today passes the real model" is a premise and not a control.

**AND A FALSE CLAIM OF MINE WAS CAUGHT BY THE SAME REVIEW AND IS CORRECTED RATHER THAN QUIETLY
FIXED.** My first docblock said three of the seven callers pass the shopper explicitly. A grep across
`app/` and all 70 vendored modules returns **seven calls, every one with a single argument**; the only
two-argument match is the declaration. I wrote the claim from the signature instead of from the call
sites, which is the exact failure the project skill names — *"list EVERY call site and read how each
uses the result"*.

**`MKT-006` IS BUILT AND WIRED.** The reversal recomputes the amount from the log row's own
`final_price` and `commission`, so it invents nothing; it does **not** delete the log row, because
`MKT-005` requires a transaction log and a log that erases undone entries cannot answer what
happened; it is idempotent on the trail, because a cancellation and a refund both fire for one order.
It is reached from `OrderObserver::updated()` — the one place every order update passes through,
gated on a transition into `FulfilmentStateMachine::TERMINAL`. **The safety argument for landing it
on a money path: it cannot alter any balance that exists today**, because no commission has ever been
granted anywhere (`is_enable` defaults to `0`).

**NO NEW TABLE, NO NEW MODEL, AND THE SECOND IS A CHOICE ON THE MERITS.** The three tables are
vendored-owned; a first-party Eloquent model over them would be two authorities for the same rows,
and the vendored models are not reliably autoloadable here (`ProductAffiliate` is not in
`$staticAddons`), so a service depending on them would be unusable in exactly the environment this
slice exists to make verifiable. A raw `DB::table()` reader is right on the merits; **the
`app/Models/` census is a second reason and not the reason.** The money column is still written
through Eloquent, which is measured and not stylistic: `Model::query()->increment()` flushes the
model cache and `DB::table()` does not, so a raw write would show a referrer the balance they had
before their commission.

**Evidence:** 30 cases in `tests/Feature/Marketing/ReferralRewardsTest`, 5 in
`tests/Unit/Database/ReferralSubstrateMigrationParityTest`; `tests/Feature/Marketing` +
`tests/Unit/Marketing` + `tests/Unit/Database` + `tests/Unit/Loyalty` = 628 passed, 3,387 assertions;
`tests/Unit/Governance` 141 passed. 19 mutations in
`tests/Support/bin/mutate-j37-referral-rewards.py` — **18 caught, one declared survivor**, and the
two that survived the first run were both real test gaps closed with a case each. The declared one is
the read-modify-write, and the measurement is the useful part: a single-process test cannot race, and
the prediction that a stale `Cachable` instance would show it sequentially was tried and is **false**,
so that defect is stated as an argument about atomicity rather than as a measurement.

**STILL OPEN:** `J310` above (the negative-balance policy), `GAP-961` (no unique key on
`(store_id, order_id)`, so idempotence is a predicate and not a constraint; since 2026-12-22 a row
lock closes the window inside the application) and `GAP-962` (money in an
`integer` column, which **this suite structurally cannot see** — SQLite stores `2.5` in an `INTEGER`
column, measured, which is how `P01-SEC-13` survived). **`GAP-962` IS NO LONGER UNMEASURED, AND THE
FIGURES CHANGE THE WEIGHT OF THE DECISION — 2026-12-04, on 10.11.14-MariaDB:** the engine rounds, so
`2.50 -> 3`, `2.49 -> 2` and **`0.01 -> 0`**, and a merchant asking for a **2.5% commission rate is
silently given 3%**, applied to every future order. The *"no MySQL is reachable in this container"*
clause that used to end this sentence is withdrawn — it rested on an `apt-get install` run without
`apt-get update` first — and `verify-referral-money-integer-columns-on-mysql.php` is on the roster.
Strict mode is **not** a mitigation: measured, it rounds identically and refuses nothing.

**Status: ANSWERED (2026-12-02). Built, verified, and inert until a merchant configures a rule. No
production migration was executed and none is implied.**

### J38 — `CUST-003`: what does "dynamic filters" mean, and how far should Arabic search normalise?

The filter set (category, brand, price band, sort; the API adds rating) is **hard-coded**. Whether
the plan's «فلاتر ديناميكية» means merchant- or attribute-driven filters is unresolved, and the two
readings are different projects.

On synonyms: `App\Support\Docs\DocumentationSearch::normalise()` is **a first-party Arabic
normaliser already in this repository** (alef variants, teh marbuta, alef maqsura, tatweel,
diacritics), applied only to the documentation centre. Product search is one `LIKE %term%` on
`products.name`. **Normalising the query alone is insufficient — `LIKE` cannot normalise the
haystack** — so the slice is a stored `name_normalised` column, a hook on every product writer, and
a backfill. Stated at that size rather than half-built.

**Recommendation.** Split the row and take only the search half, on the shape the entry already measured —
*"a stored `name_normalised` column, a hook on every product writer, and a backfill"* — and leave
«فلاتر ديناميكية» unanswered until you say which reading you meant. Grounded in the entry: *"Normalising the
query alone is insufficient — `LIKE` cannot normalise the haystack"*, and the normaliser is already first-party
(`DocumentationSearch::normalise()`, verified present at `app/Support/Docs/DocumentationSearch.php:208`), so the
search half has a known shape while the filter half is *"two different projects"*. **The consequence, with its
cost:** the column is a persistent migration and therefore yours to authorise — recommended on the same
isolated dev-and-test-only footing as your 2026-10-27 `merchant_favourite_pages` decision; ~~the writer hook
cannot reach the product writers inside `packages/workdo/`, which this project may not edit as a shortcut, so
the column will be absent for module-created products and Arabic search will be right for most of the catalogue
rather than all of it~~; and until it lands an Arabic shopper's query still misses every spelling variant.

**ONE COST IN THE PARAGRAPH ABOVE IS STRUCK THROUGH BECAUSE IT WAS MEASURED FALSE, AND IT IS STRUCK THROUGH
RATHER THAN DELETED BECAUSE IT IS A COST YOU WERE ASKED TO WEIGH.** It assumed a PER-WRITER hook. The build
keyed on the DATA instead — one `Product::saving` observer — and a model event fires for a vendored writer
exactly as it does for a first-party one, so `packages/workdo/` needs no edit and module-created products are
NOT missing from normalised search. Verified by execution, not by reading: the auction and digital-product
modules assign `$product->name = $request->name` on an Eloquent model, the ImportExport CSV importer uses
`new Product([...])->save()`, and `ProductNameIndexObserverTest::test_a_mass_assigned_name_is_folded_too`
drives that same mass-assignment shape and asserts the fold was written. The inverted census behind it — every
`DB::table('products')` statement in `app/` and `packages/` is a READ, and there is no `Product::insert`,
`::upsert` or `Product::where(...)->update(...)` anywhere — was re-run on 2026-12-05 and still holds, and
`ProductNameIndexCoverageTest` re-runs it so a raw writer added later fails a test rather than quietly
producing stale folds. **So the search half is cheaper than this entry priced it: there is no "most of the
catalogue rather than all of it".**

**AND THE SEARCH HALF IS NOW BUILT, WHICH CHANGES WHAT YOU ARE BEING ASKED.** It landed on 2026-11-27 and was
extended on 2026-12-05; `GAP-190` and the `CUST-003` traceability row carry the detail, and both had been stale
for eight days. The column migration exists and is additive, nullable, with a documented no-op `down()`, and
**has not been run against production** — that run, and the separate dry-run-by-default backfill command, are
still yours. Nothing degrades meanwhile: the predicate keeps the raw `name LIKE` limb first and omits the
folded limb entirely when the column is absent, so a database the migration has not reached answers exactly
today's query.

**WHAT IS STILL GENUINELY YOURS, AND IT IS NARROWER AND SHARPER THAN "HOW FAR SHOULD ARABIC SEARCH
NORMALISE".** The build took the floor that needs no decision — removing characters **nobody can type**:
every Arabic combining mark, tatweel, and the invisible bidi and zero-width controls. That changes which
SPELLINGS match, never which WORDS do. Three things above it are decisions, not engineering:

  1. ~~**«فلاتر ديناميكية» — unanswered, and the two readings are still different projects.** Untouched.~~
     **BUILT 2026-12-06 UNDER THE DELEGATION, ON THE ATTRIBUTE-DRIVEN READING, AND THIS ENTRY DID NOT
     MOVE WITH IT — struck through rather than deleted, because it is what the entry said for a week
     after the code landed and it sent a later lane to re-scope work that exists.**
     `App\Support\Storefront\ProductFacets` derives the panel from the store's own published
     catalogue: an attribute is offered only where the catalogue DISTINGUISHES by it, terms carry
     counts, and every selection is validated against this store's own panel before it reaches a
     query (a foreign attribute id or an unknown term resolves away rather than being queried —
     `Product` is outside `scoped_models`, so that validation is the isolation). Applied at both web
     doors — `HomeController::product_page()` builds it, `product_page_filter()` applies it — with an
     availability toggle, and rendered in `front_end/pages/product-list.blade.php`, which no theme
     overrides, so one copy serves all three. Evidence: `StorefrontDynamicFacetsTest` (27 cases,
     including both text directions, label-for-control accessibility, and three tenancy cases) and
     `ShopperCatalogueFiltersWithoutJavascriptTest`; 52 passed / 253 assertions, re-run 2026-12-13.
     **THE MERCHANT-DRIVEN READING IS STILL YOURS and is untouched** — which filters a merchant may
     turn on or order is a configuration project with its own schema, merchant screens and Flutter
     parity, and the attribute-driven build does not pre-empt it.
  2. ~~**A curated synonym dictionary** — «مرادفات»'s other reading. A list of which words mean the same thing
     is a merchandising artefact, and who maintains it (you, each merchant, or nobody) is part of the question.~~
     **BUILT UNDER THE DELEGATION as a REPLACEABLE WORKING DEFAULT, in the posture this package already
     uses for business types (`J61`) and KYC document kinds (`J31`), and this entry did not move with
     that either.** `config/search_synonyms.php` holds the groups and records its own provenance;
     `App\Support\Search\SynonymRegistry` is the single validated reader (a group of one, a term
     expanding to itself, and a malformed group are all refused there rather than at each caller);
     `App\Support\Search\ProductNameIndex` expands a query term through it. **WHO MAINTAINS IT IS
     STILL YOURS** — the default is explicitly replaceable and the config file says so; what was
     delegated was shipping a default, not ruling on custody.
  3. **Persian/Urdu LETTER variants — the one concrete case where "how far" really bites, and it is cheap to
     answer.** `ک` (`U+06A9`) and `ی` (`U+06CC`) are visually indistinguishable from the Arabic `ك` and `ي` in
     most fonts, and a supplier's sheet typed on a Persian or Urdu keyboard carries them. Folding them is two
     map entries. It is left to you because it is a ruling that **one letter of one language is the same letter
     as another's** — which can be wrong in a way a shopper cannot see — and because the fold is shared with
     the documentation centre, so it would change what that matches too. The same question covers the extended
     Arabic-Indic digits `۰-۹`.

`Blocks: IMPLEMENTATION` — **the Persian/Urdu LETTER-variant ruling (item 3) and nothing else.** It is the
only clause of `CUST-003` that is still a decision rather than engineering: folding `ک`/`ی` into `ك`/`ي`
rules that one letter of one language IS another's, which can be wrong in a way a shopper cannot see, and the
fold is shared with the documentation centre so it would change what that matches too. **No longer the
orthographic search half** (built, and depending on you only for the migration run and the backfill),
**no longer «فلاتر ديناميكية» in the attribute-driven reading** (built 2026-12-06, item 1), and **no longer
the «مرادفات» synonym-dictionary reading** (built as a replaceable default, item 2). The MERCHANT-DRIVEN filter reading
and CUSTODY of the synonym list remain yours and are stated on their items.

**THIS LINE HAS NOW BEEN STALE THREE TIMES ON THE SAME DECISION, EACH TIME FOR THE SAME REASON: the build
commit touched no governance file.** `dfad8c525` (orthographic fold) left it stale for eight days,
`2a2765503` (synonyms) and `55d4901f3` (facets) each landed with no edit to this package, to
`MASTER-PLAN-GAP-REGISTER.md` or to the traceability row — verified with `git show --stat`. The third
instance cost a lane a re-scope: it was briefed to build the dynamic filters and found them built. It is now
ratcheted in both directions by
`tests/Unit/Governance/OpenOwnerDecisionsDoNotNameBuiltCodeTest`, which pairs each clause of `CUST-003`
with the CLASS that implements it and fails if this line claims a clause is blocked while its implementation
is on disk — or if the class is gone while the line says it is built.

---

## L. Decisions raised by the 2026-11-26 returns family (`RET-001`…`RET-007`)

All seven RET decisions were untracked by every `MASTER-PLAN-*` file before this date; they appear
only in `docs/development/master-plan/`, confirmed at §04-F whose seven bullets match the register's
seven texts verbatim. Four are now built or verified. Three need you.

### J39 — `RET-005`: what is a refund capped AGAINST?

**DECIDED 2026-11-29 — the owner's words, verbatim: "Goods plus shipping." CLOSED. Do not
re-ask.** Implemented the same day: `RefundIntegrityService::refundEntitlementLimit()` computes the
ceiling from the order's own lines — the per-line `refunded_value` counters — **plus
`orders.delivery_price` when the whole order comes back**, which is read as *every line empty and at
least one unit recorded as returned*. A PARTIAL return therefore gets goods only, because the ruling
scopes shipping to the whole order coming back. `RefundAmonut()` now takes its limit from that
method, so **the cap reports when it bites**: the 540.00-for-100.00 case is capped to 100.00, flagged
`capped`, and the merchant's message names which ceiling applied. The two pinned cases in
`ReturnEntitlementAndRecordRetentionTest` were **INVERTED, not deleted**, with the same figures and
the same fixture; `tests/Feature/Commerce/RefundCapBasisTest` (16 cases) and
`tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php` (38 checks on MariaDB
10.11.14, 0 failures at that commit; **69 checks, 0 failures** today, the later sections having been
added by each ruling since) carry the rest.

**EXTENDED 2026-11-30 — THE TAX RESIDUAL IS NOW DECIDED. The owner's words, verbatim: "A full
refund must include the applicable tax actually paid by the customer, in addition to the refundable
goods and shipping amounts. Use the original recorded order amounts, not current tax settings. …
Never refund more than the eligible amount actually paid." CLOSED. Do not re-ask.** Implemented the
same day in the same method: a whole-order return's ceiling is goods + shipping +
`orders.tax_price`, and the full return on the 540.00 fixture moved from **520.00** to **540.00**.
`orders.tax_price` is the source because it is an original recorded amount no return or refund path
rewrites — `product_return()` used to zero it and P1-INV-15 (C) stopped that, `order_refund_request()`
writes `product_json` only, and `RefundAmonut()` reads it but never writes it. Current tax settings
(`Tax::TaxCount()`, `TaxOption`) are excluded in terms by the ruling; `order_tax_details` is a
breakdown of the same figure rather than an independent one; and there is **no per-line tax figure at
all** — both carts' `product_list` was read key by key and neither carries one, which is why the arm
rides on the same whole-order predicate as the shipping arm and prorates nothing. A SECOND control
enforces the last sentence: the ceiling is bounded by the order's own recorded total, which closes
inclusive-tax pricing on guest orders (`Cart::cart_list_cookie()` records the tax and does not add
it to the charge, while `Api\ApiController::cart_list()` adds it unconditionally — both read) and an
un-prorated coupon, and which is what makes a total a prior return wrote down the bound. Evidence:
`tests/Feature/Commerce/RefundTaxEntitlementTest` (23 cases), the three INVERTED pins in
`RefundCapBasisTest`, and §H / §I of the MySQL harness. (**That count read 19 until 2026-11-30, in
this file and in the gap register, and the file had 22** — three cases arrived in a later commit that
touched neither document, while that commit's own message quoted the rule that a duplicated figure is
only safe if something checks it. All three counts are now asserted against the files themselves by
`RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_real_case_counts`.) **TWO BOUNDS RECORDED RATHER THAN FIXED:** an
order with **no** recorded total gets its goods-and-shipping ceiling but **no tax**, because there is
nothing to bound the tax by (GAP-294 measured that such orders exist); and a `final_price` already
INFLATED by GAP-261 / P4-F082 makes that bound looser than the truth —
`store_order_financials.customer_total` is an immutable snapshot that would close it and is
deliberately not read, since the query-free alternative was measured to clamp a legitimate
2,500,000.56 ceiling down to 520.07 off a stale `product_price`, i.e. to refuse a real refund.

**COMPLETED 2026-11-30 (batch five), AFTER THE INDEPENDENT REVIEW FOUND THE RULING WAS NOT MET.**
The extension above moved the CEILING from 520.00 to 540.00 and nothing about what any client sends:
measured end to end on the same fixture with the shipping box ticked, **the screen posts `$520.00`,
the settlement stored 520.00, `capped = false`, and the tax did not come back** — and the test that
looked like proof passed `'540'` straight to the handler, so it proved the ceiling ADMITS 540 rather
than that a refund RECOVERS the tax. The owner's four answers are implemented:
**(a)** `RefundIntegrityService::settlementAmount()` completes a positive request for a whole-order
return with the recorded tax, SERVER-SIDE — `min(capped + tax, ceiling)`, so a partial return
acquires nothing, a refused request stays refused and a figure that already carries the tax is not
topped up twice. **AND NOT when the ceiling was itself bounded by what was paid**, which
self-review found and which the slice's own earlier analysis already implied: that clamp is the
signature of INCLUSIVE-tax pricing or an un-prorated coupon, where the goods already carry the tax,
and completing from those components would have refunded the shipping a merchant chose to keep under
the name of tax (measured on the inclusive fixture: 500.00 would have become 520.00). The cost is
stated rather than hidden — a part-paid order is not completed either, so its refund can fall short
of the bound by the clamp's margin. The posted 520.00 now settles and STORES **540.00**, the merchant is told the tax
was added, the audit row records `tax_added`, and the screen renders a server-computed breakdown
(goods / shipping / tax / most refundable) in Arabic and English — it named the tax nowhere before.
**(b)** the bound is `store_order_financials.paid_amount`, not `orders.final_price`. A delivered,
`Unpaid`, `cod` order admitted 540.00 against a `paid_amount` of 0.00; nothing is now refundable
against it, with a refusal that names that cause rather than one of the three sentences that are
false for it. An order with NO ledger row keeps the old bound, deliberately: the table's migration
backfills nothing and its writer swallows its own failure, so "no row" means a historical order and
refusing it would refuse a legitimate refund — which is the ruling's own second clause.
**(c)** the settlement's recomputation no longer adds `tax_price` back on a whole-order return, so a
fully refunded order's `final_price` is **20.00** (the shipping, which stays by the ruling's wording)
where it was 40.00. That figure is read as revenue by `GrossMerchandiseValue`,
`PlatformAnalyticsFigures`, `Customer::total_spend()`, `ActivityLog::totalspend()`,
`TopSellersByRevenue`, `CustomerDataTable`, `OrderDataTable`, `OrderExport`, `CodCollectionService`
and `ReportController`, each of which was counting the tax of an order the platform had refunded.
**(d)** the bound compares CENTS (it fired on **roughly a seventh** of 40,000 consistent synthetic
orders, writing a false `cap_basis` into `audit_logs`; **0** after the fix, which is not a sampling
result — a consistent order's components and its total are the same integer number of cents. This
read *"14.40%, largest spurious reduction 9.095e-13"* until `F9` of the second independent review:
that came from an uncommitted generator, the review's own returned 16.54%, and the percentage is a
function of a distribution that was never stated. The generator is now committed as
`tests/Support/Security/bin/measure-refund-bound-cents-incidence.php` — 14.68% / 0 / 1.81899e-12 at
seed 20261130 — and only the order of magnitude is quoted), its application to a PARTIAL return is
documented and pinned as deliberate, and
`TAX_WITHHELD_UNREADABLE` is reachable from the live caller instead of only from the harness's
`stdClass`. **`J39` remains PARTIALLY IMPLEMENTED until the further independent financial review of
the new figure that the owner required has happened**; the engineering is done and the review is not
this workstream's to sign.

**THAT REVIEW HAS NOW HAPPENED, AND IT RETURNED *DO NOT INTEGRATE* — 2026-11-30, second pass over
`bcb23ad2e`.** Twelve findings; the three blocking ones are fixed as engineering corrections under
the owner's standing authorisation to do so, each reproduced as a failing test before anything was
changed and each fix reverted afterwards to confirm the test reddens again. Full record, with the
measured figures before and after, in §7 of
`docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md`.

* **F1 (top finding).** The completion was gated on `paid_ceiling_applied`, which is TRUE for any
  couponed order because the lines are stored pre-coupon — so **a full refund of a 535.00 order
  carrying a 5.00 coupon stored 520.00 and withheld 15.00 of the customer's own tax, with
  `capped = false` and no message.** The paragraph above calling that clamp *"the signature of
  INCLUSIVE-tax pricing or an un-prorated coupon"* is the error, named: one flag was carrying three
  facts and the completion needs one of them. The gate is now
  `RefundIntegrityService::howTheTaxWasCharged()`, which asks only whether the order records the tax
  as charged ON TOP of its line prices, from the order's own figures. The inclusive case is
  unchanged; the part-paid shortfall this document stated as "the cost of the rule" is gone with it.
* **F2.** The bound was currency-blind. `StoreCurrencyConversionService::convertStoreCurrentValues()`
  rewrites the order's money columns and `orders.currency_code` and does not touch
  `store_order_financials`, so an order converted to SYP (charged 7,020,000) was bounded by a USD
  ledger row of 540.00 and **settled 540.00 — a 7,019,460.00 shortfall, an error that is a ratio**.
  A figure in another denomination is no longer treated as a bound.
* **F3.** *"Never refund more than the eligible amount actually paid"* was **unenforced for the one
  population the arm was written for**: `boundedByWhatWasPaid()`'s guard was `$bound > 0`, so a
  `paid` / `0.00` ledger row beside a NULL `final_price` — the shape `createForOrder()` writes by
  construction — admitted the whole goods ceiling (520.00 measured, 9,020.00 with larger lines).
  Now refused, with a sentence naming the order's missing TOTAL rather than its payment.
* **F4.** A line return followed by a COD collection made the rest of the order **permanently**
  unrefundable, because `markFinancialAsPaid()` refuses a settled order and so never records what
  the driver collected. Driven end to end; the bound now reads the order's own `payment_status` as
  the other record of the same fact, and the `Unpaid` order `J39`-b was written for is still refused.
* **F5 — A CORRECTION TO THIS DOCUMENT RATHER THAN TO THE CODE.** `J39`-b above is framed as "the
  measured gap closed". The review's point stands: COD orders are created `Pending` by **D-06** and
  `paid_amount` becomes positive only when a human flips `orders.payment_status`, so the refusal
  applies to a POPULATION — every COD order nobody has marked paid — and not to an edge case. The
  behaviour is the ruling and is not changed; the framing is.
* **F8, F9, F11** are figure and evidence corrections (a mutation count that disagreed in three
  places, a 14.40% headline that was not reproducible from this repository, and a payout that
  exceeded the ceiling its own audit row recorded by half a cent). All three fixed; the incidence
  generator is now committed.
* **F7 and F10 were CLOSED on a second pass; F6 / F6b and F12 are NOT fixed and are named with a
  disposition each** in §7. **(F7)** the refusal ending the zero-amount branch still read *"no
  greater than the order total"*, which `J39` stopped the ceiling being — measured, a partial
  return worth 100.00 on an order recorded at 320.00 was told its amount had to be no greater than
  320.00, which is GAP-316 one sentence further down. The clause now names the refundable amount the
  screen already shows; the refusal, the 422 and the ceiling are unchanged. **Correcting a false
  clause is not the content decision this bullet grouped it with**, which is why it moved. **(F10)**
  `cappedRefundAmount()` still compares raw doubles and its arithmetic is still not changed, but
  "no reachable client figure" was a judgement nothing checked; it is now evidenced — exactly one
  application caller, handed a cent-aligned ceiling on every exit, both pinned and mutation-proved,
  on SQLite and on MariaDB. **(F6 / F6b)** two merchant-facing hints naming the wrong cause in
  shapes this work did not touch: genuine content decisions, and the owner's. **(F12)** the
  completion's `info` log line sits outside an inventory whose census is literally
  `['critical', 'warning']`, so it cannot be inventoried without changing that file's design.
* **AND THE THREE REFUSAL SENTENCES THIS DOOR LEFT UNTRANSLATED ARE NOW TRANSLATED.** They were in
  NEITHER language file, so `__()` printed the English key on an Arabic merchant's screen and no
  ratchet could see it — `ArabicInventoryRatchetTest` compares `en.json` with `ar.json`, and these
  were in neither. The earlier reasoning ("Arabic copy for a merchant-facing financial refusal is a
  content decision") is sound for REWORDING and does not reach TRANSLATING; the same slice had
  already translated five sibling sentences on the same branch.

**`J39` THEREFORE REMAINS PARTIALLY IMPLEMENTED.** The three blocking findings are closed by
engineering correction; whether the corrected figure is accepted is the owner's, and integration is
not this workstream's to perform.

**AND THE WIP THAT CARRIED THOSE CORRECTIONS HAS NOW BEEN MEASURED.** It was committed mid-task,
unverified, saying so itself ("no gates were run on this state, no mutation battery was completed").
Executed since: `tests/Feature/Commerce` **1,901 passed, 26,701 assertions**; the MariaDB harness
**66 checks, 0 failures** before the second pass added `F10`'s three, **69** with them; the mutation battery **31 applied,
29 caught, 2 declared survivors**; and the incidence generator reproduces §4's block exactly. So
`F1`–`F4` and `F11` are not merely written but proved, on both engines, one mutation at a time.

**THREE RESIDUALS OF THE IMPLEMENTATION, named rather than left to be found.** (1) **TAX WAS OUTSIDE
THE CEILING — NO LONGER, see the 2026-11-30 extension above.** As first ruled: `orders.tax_price` is
a third, order-level column and is neither goods nor shipping, so on a 500.00 + 20.00 delivery +
20.00 tax order a full return capped at **520.00** and the 20.00 of tax the customer paid could not
be refunded through this door; the ruling named no tax arm and inventing one would have been writing
a money rule. The owner has now written it, and the figure is 540.00. (2) **THE FALLBACK IS
NULL-PERMISSIVE.** An order whose lines carry no counter at
all — a legacy order, or a refund row written by hand — still caps at the ORDER TOTAL, because
capping such a refund at 0.00 would make every pre-existing refund unpayable. It is logged. (3) **ON
MySQL THAT FALLBACK IS REACHABLE BY SIZE.** `orders.product_json` is `text()`, i.e. 65,535 bytes,
and under production's `strict => false` an over-long write is silently truncated, which makes the
json undecodable and reverts the ceiling to the order total — measured, §F of the harness, at
roughly 792 lines. Such an order cannot reach a refund through the storefront door anyway, because
`order_refunds.product_refund_id` is a VARCHAR(191/255) that already overflows at three lines
(P1-ORD-11), so the bound is stated and no exposure is claimed.

**What ships today, measured.** `cappedRefundAmount($request->refund_amount, $order->final_price)`
caps a refund at the **order's own total**, not at the value of the goods that came back. So a
**one-unit return worth 100.00 on a 540.00 order admits a 540.00 refund — and it is not even
reported as capped.**

**One thing checked rather than claimed.** It would be natural to conclude "each refund caps at the
order total, so N refunds take N× the order." **That is false:** `order_refund_request()` refuses
when a refund row already exists, so cumulative over-refund across rows is unreachable through the
product. The exposure is **one oversized refund, not many** — which is why this is a cap-basis
question and not an incident.

**The question.** Goods only, goods plus shipping, or the whole order at the merchant's discretion?

**Why engineering stopped.** It moves a refund amount, which the standing rules put furthest out of
engineering's reach — the same boundary as `J1` and `J5`. The behaviour is pinned with figures to
the cent, and the pin is mutation-proved to measure the cap's **basis** (re-keying it to the line
price turns both cases red), so answering this **inverts** the test rather than deleting it.

The quantity half of `RET-005` needs nothing: a per-line request above `$line['qty']` is refused
outright and the restock clamp caps units. Both were already asserted.

### J40 — `RET-002`: must a returned item be inspected before it can be restocked?

**What ships today.** A recorded "not resellable" verdict now blocks restock at all three
post-delivery return doors (`GAP-363`). What is **not** built is *requiring* an inspection before
any restock.

**Why engineering stopped.** Every store on the platform has zero verdicts, so mandating inspection
would **stop every restock everywhere on day one** — a stock-policy change, not a defect fix. It is
one per-store boolean away, in the shape `order_refund_settings` already uses.

Worth knowing how the built half fails, because it is the reverse of the project's usual posture:
`blocksRestock()` fails **OPEN** on an unreadable table, where `RefundPolicy::allows()` fails
closed. Deliberate — that gate refuses an action, this one blocks one, and failing closed would
withhold a merchant's goods on no evidence and break every unmigrated environment.

**Recommendation.** Do not mandate inspection: leave *"requiring an inspection before any restock"* unbuilt,
and do not add the per-store boolean either. **This is the most reversible option and it creates nothing new.**
The entry's own measurement decides it — *"Every store on the platform has zero verdicts, so mandating
inspection would stop every restock everywhere on day one"* — so the mandate's first effect is to freeze every
merchant's returns, which is a stock policy and not a defect fix. **What stays unbuilt, and the cost:** an
uninspected return still re-enters sellable stock, so damaged goods can be resold and nothing records that
nobody looked; and a merchant who *wants* mandatory inspection cannot ask for it, because the switch is not
there. **Engineering recommends no rule on when returned goods are fit to resell** — that is goods-condition
policy, and the choice stays yours. `Blocks: IMPLEMENTATION` — only the requiring half; the recorded-verdict
block ships at all three doors, and `ReturnInspection::blocksRestock()` fails open by design (verified at
`app/Services/ReturnInspection.php:260`).

### J41 — `RET-003`/`RET-004`: the exchange, and whether a delivered order may be reopened

**The link machinery that looks like an exchange cannot serve one, and the reason is one exact
fact.** `orders.replaced_order_id`, its UNIQUE index and `OrderReplacement::cancelAndReplace()` all
exist — but `Order::performProductReturn()` refuses unless `delivered_status == 1`, and
`cancelAndReplace()` refuses when `delivered_status != 0`. **No order can be both.**
`cancelAndReplace()` serves `ORD-006` (correct an order before it ships) and merely shares a column.
Driven on one order from both ends and pinned.

`RET-004` has nothing to block: replacement copies `product_price`, `coupon_price`,
`delivery_price`, `tax_price` and `final_price` across **verbatim**, and **no arithmetic anywhere
computes a difference** — asserted as an identity over all five columns, so the gap fails rather
than staying silent.

**Three values, none inferable:** which price the replacement goods carry (today's catalogue or the
original order's); what happens to the difference (charge, refund, wallet credit); and whether a
delivered order may be reopened at all, since `FulfilmentStateMachine::PERMITTED[STATE_DELIVERED]`
currently forbids it. **No exchange engine was built, deliberately** — it decides what a customer is
charged or refunded on an uneven swap.

**Recommendation.** **Engineering recommends none of the three values, because choosing any one of them would
invent refund-and-charge policy** — which price the replacement goods carry, what happens to the difference
(*"charge, refund, wallet credit"*), and whether a delivered order may reopen are each a rule about what a
customer is charged. **The smallest safe interim posture is what ships today:** leave the exchange unbuilt, keep
`cancelAndReplace()` scoped to `ORD-006` (verified: it refuses `delivered_status != 0` at three sites in
`app/Services/OrderReplacement.php`), keep `FulfilmentStateMachine::PERMITTED[STATE_DELIVERED]` forbidding a
reopen, and keep the identity assertion over all five money columns, so the day arithmetic appears it fails a
test instead of charging somebody. **The consequence, with its cost:** `RET-003`/`RET-004` stay NOT
IMPLEMENTED; a customer wanting a swap must return and re-order, which is two money events where the business
meant one, and the merchant absorbs carriage both ways with no record that it was an exchange. **The three
values remain yours.** `Blocks: IMPLEMENTATION` — the exchange engine; nothing shipping depends on it.

### Not a decision, but adjacent to one — `GAP-366`

`RefundPolicy::MANAGE_STOCK` gates **one of the three** restock doors, so a merchant who switches
"Manage Stock" off still has stock restored by the other two. Honouring it at all three changes
stock behaviour for any store that has it off, which makes it the same shape as `J1`'s
`shiping_deduct` — a merchant setting that moves a quantity — rather than a defect to fix on a
slice's authority.

---

## M. Decisions raised by the 2026-11-26 operations family (`OPS-001`…`OPS-003`)

`OPS-001` and `OPS-003` had **no matrix row of any kind** before this date; the only OPS row in
either tracker was `GAP-195` → `OPS-002`. All three are now measured, and the monitoring and
incident mechanisms are built. One decision follows, in five parts, and it is the one that turns a
record into an operations practice.

### J42 — `OPS-003`: alerting. Five values, and nothing on this platform alerts anybody today

**What ships.** `platform_incidents` and its append-only event trail, a declared state machine
(`mitigated` ≠ `resolved`; a self-move refused so a second "resolve" click cannot drag `resolved_at`
forward; a reopen keeps the **first** resolution time), a diagnostics snapshot taken at open and
never re-measured on read, and two operator screens.

**What does not.** `PlatformIncidentPolicy::isAlertingConfigured()` returns a hard-coded `false`
**and a test asserts that it does** — so the day somebody wires an alert, the two screens that say
"nothing alerts anybody" go red with it rather than quietly lying. The policy file is asserted to
contain **no numeric literal at all**, so no threshold can arrive by accident.

| part | the question | what answering it by accident would cost |
|---|---|---|
| thresholds | At what measured value does each figure become an incident — queue depth, oldest waiting job, failures per hour, disk used, connections in use? | A threshold invented by engineering becomes the platform's definition of "broken". |
| recipients | Who is told, through what channel — in-product only, email, SMS, chat? | Picking a channel commits a cost and a dependency. |
| response_targets | Does any severity carry a response commitment, and what is it? | **No severity states a response time today, and a word census refuses one** — a promise written into a label is a promise to merchants. |
| merchant_visibility | Does a merchant ever see a platform incident — status page, banner, nothing? | This is the difference between an internal log and a public status commitment. |
| retention | How long is an incident and its trail kept? | **Today: for ever, by default.** |

**Recommendation.** Keep the shipped posture on all five parts and change nothing yet: `merchant_visibility`
**nothing** (no status page, no banner — the current behaviour), and retention left as the entry measures it,
*"for ever, by default"*. **Engineering recommends none** of `thresholds`, `recipients` or `response_targets`,
because each is the policy this entry itself prices: a threshold invented here *"becomes the platform's
definition of 'broken'"*, a channel *"commits a cost and a dependency"*, and a response target *"written into a
label is a promise to merchants"*. **The consequence, with its cost, and it is not small:**
`PlatformIncidentPolicy::isAlertingConfigured()` stays hard-coded false (verified, and
`IncidentStateMachineTest` asserts it), so **nobody is told when the platform degrades** and an incident is
discovered by a merchant complaining; and *"for ever"* stays a default rather than a decision, so incident
diagnostics accumulate as a retention and personal-data obligation nobody has accepted. **The five values stay
yours.** `Blocks: IMPLEMENTATION` — alerting cannot be built from any of the five parts. Whether the platform
may be released with nothing alerting anybody is a separate operations-readiness judgement this entry does not
settle, and it should not be read as settled by this classification.

**ANSWERED 2026-12-02 — ALL FIVE ARE NOW CONFIGURABLE, AND NONE IS CONFIGURED.** (A bolded paragraph
rather than a second `### J42` heading, for the reason `J43`'s answer gives.)

The ruling: *"Implement configurable thresholds, recipients, response targets, merchant visibility
and retention controls. **Do not invent operational or contractual SLA values. Preserve conservative
defaults until configured.**"* This **overrules the recommendation above**, which was to change
nothing at all.

**AND IT ANSWERED NONE OF THE FIVE QUESTIONS, WHICH IS THE DISTINCTION THE WHOLE SLICE RESTS ON.** It
answered a different one: *where does each answer go when it is taken?* So the five stay open,
`PlatformIncidentPolicy::openDecisions()` still names all five, `IncidentStateMachineTest` still
asserts all five are in the register — and each now has a configuration key shipped at a conservative
value, plus a reader that says truthfully whether it has been answered. Reading the ruling the other
way round would have been the failure mode, and its own second sentence forecloses it: a shipped
`queue_depth => 1000` or a `critical => 15 minutes` would be the opposite of compliance however much
it would look like finished work.

**THE FIVE SURFACES AND THEIR CONSERVATIVE DEFAULTS**, in `config/platform_operations.php`:

| control | key | shipped default | what that means today |
|---|---|---|---|
| thresholds | `platform_operations.thresholds` | `[]` | no figure is judged against any value |
| recipients | `platform_operations.recipients` + `delivery_channel` | `[]` and `null` | nobody is told, through nothing |
| response targets | `platform_operations.response_targets` | `[]` | no severity carries a commitment |
| merchant visibility | `platform_operations.merchant_visibility` | `'none'` | operator-only, which is what ships |
| retention | `platform_operations.retention` | `incidents => null`, `incident_events => null` | kept **for ever** — now stated rather than arrived at |

**THE FILE IS ASSERTED TO CONTAIN NO NUMERIC LITERAL AT ALL**, comment-stripped. Every value in it is
a threshold, a response target or a retention period and there is nothing else, so "no digits" admits
every question and refuses every answer to it — the same property `IncidentStateMachineTest` asserts
of the policy class, moved to where the values would now live.

**`isAlertingConfigured()` IS UNTOUCHED AND STAYS A HARD-CODED `false`, DELIBERATELY.** The obvious
move once configuration exists is to make it read configuration, and that would destroy the property
it was built for. A hard `false` is a tripwire on a **code** change: whoever wires a transport must
edit that method, and editing it reddens the assertion that three screens tell the truth. A
config-reading version would flip silently in whichever environment set a key.
`PlatformOperationsControls::deliveryIsWired()` is the same `false` for the same reason, and a
mutation making it read configuration is caught.

**SO A SECOND TRIPWIRE WAS NEEDED, BECAUSE `J42` CREATED A WAY FOR AN EXISTING SENTENCE TO START
LYING.** `noAlertingNotice()` said *"No threshold is applied to any figure here"* and that was safe
while no threshold could exist anywhere. With a threshold now possible in configuration, the sentence
becomes **false on three screens** the moment one is set — with nothing going red, because the policy
file still has no digits and `isAlertingConfigured()` is still false, both correctly. The notice is
therefore now a function of the measured control state, and `PlatformIncidentPolicyNoticeTest` drives
**both branches**, because a one-branch test cannot tell a function of the state from a constant. The
half that never changes is *"nothing on this platform sends an alert"*, and both branches say it. The
machine variant asks the narrower question — whether the **disk** has a threshold — because a
threshold on the queue changes nothing that page shows.

**THE OPERATOR SEES ALL FIVE, which is `D2`'s "truthful indicators" applied to the controls
themselves.** `/platform/operations` carries an *Operational controls* card naming each question and
what it is today: *"Not set. Nothing is judged against a value"*, *"Nobody. No recipient and no
channel are approved, and nothing is built to deliver to one"*, *"Nothing. No severity carries a
response commitment"*, *"Nothing. A platform incident is visible to the operator only"*, *"For ever.
Nothing removes an incident or its trail, which is why this is stated rather than left to be
discovered."* Without it the configuration is invisible, and an invisible unanswered question is worse
than an absent one. With every control configured the card still says *"Nothing is delivered to them:
no sender is built"*, which is asserted.

**EVERY REFUSAL NARROWS AND NONE WIDENS — the property the mutations attack.** An unreadable setting
is an UNSET setting, in all five: a threshold on a figure nobody measures, a recipient that is not an
address, a target on an undeclared severity, a retention period on a subject nothing stores, and a
retention of **zero** (which reads as *delete the whole history* and is irreversible) are each
refused; an unrecognised `merchant_visibility` falls back to `none` and **never** to the widest
member, because a typo must not be able to publish an incident to merchants. `merchant_visibility` is
the one asymmetry — its shipped value is a real string, so "configured" cannot mean "non-empty" or
the conservative default would report as a decision somebody took.

**WHAT WAS NOT BUILT, AND WHY NOT.** No sender, and **no retention sweep**. `J42` asked for retention
*controls*, not a retention job: the incident audit trail has no update or delete path on purpose and
deleting an operational history cannot be undone, so the sweep that would act on a configured period
is a separate authorisation. The reader is held to a safe-set **import** census that fails on anything
that could deliver or delete — a dangerous-spellings list would be evaded by a mailer resolved through
the container, a facade alias or a model reached by `app(...)`.

**Evidence:** 20 cases in `tests/Unit/Operations/PlatformOperationsControlsTest`, 5 in
`PlatformIncidentPolicyNoticeTest`, 3 in `tests/Feature/Operations/PlatformOperationsControlsScreenTest`;
`tests/Unit/Operations` + `tests/Feature/Operations` = 124 passed, 6,699 assertions, the pre-existing
`IncidentStateMachineTest` included. 13 mutations in
`tests/Support/bin/mutate-j42-operational-controls.py`, **ALL CAUGHT**, with no declared survivors —
two survived the first run (a zero response target, and a retention period for a subject nothing
stores) and both were real test gaps, closed with a case each rather than by weakening the mutation.
Bilingual: 18 `en.json`/`ar.json` pairs; checked with `app.debug` off.

**Status: ANSWERED (2026-12-02). All five controls exist, none is configured, nothing alerts anybody,
and nothing deletes anything. The five VALUES remain the owner's.**

### Not decisions, but owed before this family is complete

- **`GAP-367`** — the shipped `SESSION_DRIVER=database` against a `sessions` table no migration
  creates, and absent from the *measured* production DDL. The question that comes first is not the
  migration; it is **what production actually runs**, which only the operator can answer.
- **`GAP-368`** — no integration records a failure, so "which integrations recently failed" is
  answerable only for queued work. Design handed over; deliberately not built in payment paths at
  the end of a long session.
- **Reachability** (`OPS-001`): whether a gateway, mail host or SMS provider can be reached *right
  now* needs an outbound request from a web request — a cost, a timeout, and a decision about
  blocking a page render. Stated on the screen rather than guessed.
- **Fleet-wide monitoring** is **externally blocked**, not undecided: `/platform/resources`
  measures the one host serving the request, and "are all web nodes healthy" needs the production
  host list or an agent per node.
- **A time series** of resource figures needs a retention rule (yours) and a running scheduler —
  and this project's own notes record that production may have no `schedule:run` cron at all.

---

## N. One decision that is not a feature: what should the `xss` middleware do to prose?

### J43 — `GAP-370`: a blind substring strip is silently corrupting merchant text, and it is being fixed one route at a time

**The mechanism.** `App\Http\Middleware\XSS::handle()` runs
`str_replace(['&lt;', '&gt;', 'javascript', 'alert'], '', $value)` over every non-credential input,
and `xss` sits on the two route groups that cover the whole merchant panel.

**Measured, and the case-sensitivity is the part that makes it indefensible as-is:**

| typed | stored |
|---|---|
| `alert` | *(empty)* |
| `alert10` | `10` |
| `alerta` | `a` |
| `stock-alerts` | `stock-s` |
| `low-stock alert` | `low-stock ` |
| `I get a javascript error on checkout` | `I get a  error on checkout` |
| `no-javascript fallback` | `no- fallback` |
| `Alert` · `ALERT10` · `Alerta` · `JavaScript` · `Alert Dog Collar` | **unchanged** |

So two merchants typing the same word in different cases get different data, with no error and no
notice. It reaches product names, descriptions, category names, coupon codes, email templates and
ticket replies.

**Why this is a decision and not a patch.** `XSS` is an **input** sanitiser; the controls that
actually stop markup reaching a reader are downstream and tested — Blade escaping, and
`DocumentationRenderer::html()` with `html_input => 'strip'` and `allow_unsafe_links => false`. The
previous workstream that hit this proved exactly that, by showing the mutation which replaces the
renderer with a raw echo reddens its own test. So the substring strip is not load-bearing for XSS;
it is belt-and-braces that corrupts data.

**Three options:**

1. **Drop the substring strip** and rely on output encoding, which is where the real control is.
2. ~~Keep the two HTML-entity needles (`&lt;`, `&gt;`) and drop the two English words.~~
   **WITHDRAWN, measured after this entry was first written.** `handle()` runs
   `htmlspecialchars_decode($value)` **before** the strip, and the needles are the **entity** forms,
   so after the decode there is no `&lt;` left to match: **those two needles can never fire.**
   Measured — `'<script>alert(1)</script>'` comes out as `'<script>(1)</script>'`, script tags
   intact, only the word `alert` gone. Option 2 is therefore indistinguishable from option 1.
3. **Go on opting out route by route.**

**And a question the first version of this entry did not ask.** That same decode means
`'&lt;script&gt;'` is **stored as `'<script>'`** — the middleware called `XSS` converts escaped text
into live markup in the stored value. Nothing is exposed today, because every sink on the paths
reviewed uses Blade's `{{ }}`; but it is the opposite of what the component's name promises, and
whether the `htmlspecialchars_decode` belongs there at all is part of this decision.

**Option 3 is what is happening by default, and it is the worst of the three.** `platform/site-content`
opted out and documented it; `CTRL-003` independently hit the identical defect and opted out on four
more routes. Neither registered the general case, so the next workstream finds it again — and every
route nobody has reached yet is still silently corrupting text. Any of (1) or (2) changes what every
panel write stores, which is why it is yours.

**ANSWERED 2026-11-30, AND THE CENSUS IT WAS CONDITIONED ON SAYS THE CONDITION CANNOT BE MET.**
(Written as a bolded paragraph and not as a `###` heading on purpose: a second `### J43` would
be a duplicate id, and `OwnerDecisionPackageIntegrityTest` refuses one — two entries carrying
the same number make one of them un-findable by its own number.)

The ruling was option 1, *"behind a census proving every affected surface escapes on output before
removing the strip"*. The census was executed first, and **`App\Http\Middleware\XSS` is unchanged**,
because its answer is no: `tests/Unit/Security/UnescapedOutputCensusTest` reads every raw print in
the three rendered view trees and both spellings — **2,357 sites, 1,979 safe by shape, 378
dispositioned, 141 that render typed input without escaping it.**

**Zero of the 142 are accidents.** Six were, and all six are closed with a failing test first. Four
by `tests/Feature/Security/StorefrontFreeTextEscapingTest`: two shipped themes printed a **shopper's**
review text raw on the store's home page (`themes/greentic` prints the same column with `{{ }}`, and
`config('theme.active')` is the affected `stylique`); the storefront FAQ printed `$detail->answer`
raw beside an already-escaped `$detail->question`; and `ProductVariant::variantlist()` concatenated a
merchant-written attribute name into HTML that the cart, the checkout, the order detail and the
refund page print raw.

**Two more were found on 2026-11-30, in the vendored modules, and they are why that class had to be
read site by site rather than counted** — `docs/security/J43-DISPOSITION-M-CONTAINMENT.md`, closed by
`tests/Feature/Security/VendoredModuleRawPrintContainmentTest`, **neither fix editing
`packages/workdo/`**. The Marketing digital-card theme `theme2` printed a store's sub-title
(`stores.industry`) as markup on `GET cards/{slug}`, which carries no authentication, while the
**eighteen of the other twenty card themes print the same column with `{{ }}`**, the remaining two printing it nowhere; and `ProductBarCode` handed the
stored `barcode_color` setting to a package builder that writes it into a `style` attribute with no
escaping, on the **storefront cart** every shopper of that store opens. Both are the
one-view-printing-raw-what-its-siblings-escape shape of the first four, both were measured live for an anonymous reader
before the fix, and both are now escaped where the value is built. **That leaves the `M` class at 63,
fourteen of which are contained per site and 49 of which are the platform's own landing page.**

**The other 142 are three design decisions**, which is why the condition as worded cannot become
true: 19 rich-text fields the product edits and renders as HTML (C-5 in `P1-SEC-80`, already on your
desk), 60 sites printing code a merchant or operator supplies on purpose (`storecss`, `storejs`,
pixel snippets, chat widgets — and the strip silently mangles a merchant's own `alert(` there), and
63 sinks inside vendored modules that must not be edited. Theme settings print raw as well and do
**not** block: `ThemeConfigurationService::writeSettings()` refuses markup at the writer.

**And the strip protects none of them.** Measured: `<img src=x onerror=confirm(1)>`,
`<svg onload=print()>`, `JavaScript:confirm(1)` and `<script>fetch(...)</script>` all pass through
byte-for-byte, and on an already-escaped payload the middleware is **worse than nothing** —
`&lt;script&gt;alert(1)&lt;/script&gt;` is stored as `<script>(1)</script>`, tags live. It changes an
attacker's spelling, not their capability.

**So one narrow question remains yours, and it is the whole of what is left of J43:** are the
rich-text feature, merchant-supplied code and the vendored module sinks **excluded** from *"every
affected surface"*? If yes, the removal is mechanical and the recipe is written down
(`docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` §7). If no, the strip stays until a rich-text
sanitiser, a decision about merchant code, and a host-side override per module are delivered — three
pieces of work larger than this one, two of them product decisions.

The twelve strings in the table above are no longer prose: they are executed and pinned
(`tests/Feature/Security/XssStripMutatesMerchantProseTest`), as are the five
`->withoutMiddleware('xss')` exemptions, in both directions, so a sixth cannot be added quietly.

---

## O. Decisions raised by the 2026-11-26 control family (`CTRL-001`…`CTRL-004`)

None of the four ids is in the traceability matrix; the register covers all four through a range
(`GAP-199`), which a literal grep cannot see. Two are now closed (`CTRL-002`, `CTRL-004`). The
engineering for the other two is delivered and four values are yours.

### J44 — `CTRL-003`: the text of five public policies

`PlatformContent::LEGAL_DOCUMENTS` carries terms of service, privacy notice, acceptable use,
billing-and-refunds and customers'-data handling — **all five marked `owed => true` with no built-in
copy.** The editor, the public page and the operator-only write guard all exist and are tested.

**The words bind the business, so they were not invented.** This is the clearest case in the whole
package of a blank that only you can fill.

### J45 — `CTRL-003`: may a maintenance announcement be aimed at a subset of merchants?

**DECIDED 2026-12-06 — YES, with four conditions, and the details were delegated to engineering:**
*"targeting is permitted; use the EXISTING pilot-group mechanism, the default must be all, the
operator's screen must say who will see it in both languages before it is sent, and an announcement
already sent is not retargetable — the setting governs admission, never retrospect."*

**Three of the four were already met by the 2026-12-02 audience work and are now asserted as
PREMISES rather than re-implemented**, because a condition that holds by accident is one refactor
from not holding: `AnnouncementAudience::AXES` **IS** `PlatformFeatureFlagTarget::TARGET_TYPES`, so a
pilot audience resolves through `FeatureControl::pilotGroupMembers()` and `PlatformPilotGroupMember`
and there is no second audience mechanism; the stored and resolved default is `everyone`; and the
operator's picker names each audience in one translated literal in both languages.

**THE FOURTH WAS NOT MET AT ALL, and it is the one with a consequence a merchant can observe.**
`MaintenanceAnnouncements::save()` filled and saved an existing row with no publication check, so
the audience of an announcement merchants had ALREADY READ could be changed — and
`platform_control_changes`, the append-only record an operator consults when somebody asks *"who was
told about the outage?"*, would then answer with an audience that was never the audience. Built
2026-12-06: `MaintenanceAnnouncements::audienceIsFrozen()` (ever published, not currently published —
`withdraw()` is deliberately not a delete, so reading `is_published` alone would leave a
withdraw-retarget-republish evasion), a refusal the operator reads, a disabled picker that says why,
and the service as the single-writer backstop. **The freeze is on the audience and on nothing else**:
wording, severity and the window stay editable, because an operator who cannot fix a typo in a live
notice writes a SECOND announcement and then the audience is fragmented for a reason that has nothing
to do with targeting. Evidence: `tests/Feature/Control/SentAnnouncementIsNotRetargetableTest.php` —
10 passed, 42 assertions; `tests/Support/bin/mutate-j45-sent-not-retargetable.py` — 8 mutations, all
caught.

Announcements are built and are **platform-wide with no audience targeting**, because `CTRL-001`
names three axes and `CTRL-003` names none. The first thing an operator will ask for is "announce it
to the pilot group first" — and the primitives for that are two tables away, which is exactly why it
is a question rather than a commit.

Worth knowing: **a merchant who only uses the Flutter app sees no maintenance announcement.**
Measured in the second repository — there is no announcement or maintenance surface in `lib/`, so
there was nothing to extend, and `api/admin` is untouched, which preserves the shipped app's
contract.

**Recommendation.** Keep announcements *"platform-wide with no audience targeting"*, the shipped behaviour, and
do not add a plan/store/pilot axis. Grounded in the entry and re-verified 2026-12-02: `CTRL-003` *"names none"*
of the three axes `CTRL-001` names, and `platform_maintenance_announcements` carries only title, body,
`severity`, `starts_at`/`ends_at`, `is_published` and `created_by` — its own migration docblock says adding a
plan/store/pilot audience here *"would be inventing a requirement"*. **The consequence, with its cost:** an
operator cannot *"announce it to the pilot group first"*, so every maintenance notice reaches every merchant or
nobody, and a staged feature rollout has no staged notice to go with it; and the entry's own measurement means
platform-wide does not mean everybody — **a merchant who only uses the Flutter app sees no announcement at
all**, which is the worse half of this cost and is unchanged by either answer. Adding the axis later is
additive — one column and a resolver — so nothing is foreclosed by waiting. `Blocks: IMPLEMENTATION` — the
targeting axis only; announcements ship and work.

### J46 — `CTRL-003`: is the change log the operator's record, or merchant-readable release notes?

«سجل تغييرات» is read here as **the operator's record** of platform-control changes, which §06-H's
subject matter supports. A second reading is merchant-facing release notes. **Both are defensible
from the sentence and they are different products.** The operator's record is what was built —
append-only, enforced at the Eloquent boundary, with a test asserting the *limit* of that
enforcement (a raw `DB::table()->delete()` still works), so the docblock cannot quietly become a
claim of immutability.

**Recommendation.** Keep *"the operator's record"* reading — which is what was built — and do not add
merchant-readable release notes. Grounded in the entry: *"§06-H's subject matter supports"* that reading, and
the mechanism matches it (verified: `app/Support/Control/PlatformChangeLog.php` exposes `record()`,
`forSubject()`, `forSubjectType()` and `recent()` and nothing that deletes), which is an audit trail rather
than a publication. **The consequence, with its cost:** merchants get no release notes from this mechanism, so
a change appearing in their panel is unannounced unless somebody writes a maintenance announcement by hand —
and `J45`'s answer governs whether that reaches a subset; and the append-only claim keeps the measured limit
the entry already records, that *"a raw `DB::table()->delete()` still works"*, so this is the operator's record
and must never be described to anyone as immutable. **Both readings stay defensible on the sentence; if you
want the second, it is a different product rather than an extension of this one.**
`Blocks: IMPLEMENTATION` — the merchant-facing reading; the operator's record ships.

### J47 — `CTRL-001`: may a merchant see which pilots they are in?

`platform_pilot_group_members` is the only place that records it, and nothing merchant-facing was
built. A merchant being enrolled in a pilot without being told is a product posture, not an
oversight.

**Recommendation.** Keep the shipped posture — *"nothing merchant-facing was built"* — and leave pilot
membership invisible to the merchant for now. Grounded in the entry and verified: `platform_pilot_group_members`
is *"the only place that records it"* (the table ships in
`2026_11_26_000100_create_platform_feature_control_tables.php` and is read only by `App\Support\Control\FeatureControl`),
so nothing leaks today and a merchant view is purely additive whenever you want one. **The consequence, with
its cost, and it is the whole of the question:** *"A merchant being enrolled in a pilot without being told is a
product posture, not an oversight"* — a merchant can be given different behaviour from their neighbour, notice
it, and have no way to find out why, and a support conversation about it has nothing the merchant can read.
That is a transparency choice about your own customers and it stays yours. `Blocks: IMPLEMENTATION` — the
merchant-facing view; feature control itself ships and is gated.

### Human acceptance owed on this family

Three views are asserted to declare **no colour at all** (no inline style, no hex, no `rgb()`/`hsl()`,
none of the host colour classes) and to pin no physical side. **That was a census, not a
measurement.**

**The measurement was taken on 2026-12-01 and the contrast half is no longer owed:** `evidence/control-views-contrast-2026-12-01/` — 240 readings over 12 of 12 cells, **0 contrast findings**, tightest text margin 5.049:1 against a 4.5 floor,
in all four combinations, `APP_DEBUG` off with `.phpdebugbar` roots asserted to be 0 per cell. The
two RTL combinations are confirmed live rather than mislabelled LTR ones, because the Arabic strings
are asserted to have really rendered.

**Still owed from a person, and narrowed to exactly this:**

1. **Acceptance itself.** A measurement is not an acceptance, and `P06-08` bars any row in this
   family from VERIFIED COMPLETE on the register's ordered reading alone.
2. **The RTL rendering looked at.** Contrast in RTL is measured; whether the *layout* reads well to
   a person who reads Arabic is not a ratio and was not measured.
3. **The banner seen above a real merchant's content** on a dashboard, order list or product form.
   The placement measured is the layout's own insertion point (after the page header, before
   `@yield('content')`) on the operator's own maintenance screen. Seeing it on those three merchant
   screens needs the dev fixture seeded with a live announcement, which is held — seeding it would
   put a banner on all 334 merchant screens in the premium lane's two trees, including the read-only
   historical before/after baseline.

---

## P. The decision raised by the 2026-11-27 Popular Coupon reconciliation

Raised by asking the question the owner directed: *has this metric's business meaning changed without owner approval?* The answer is **yes, and no approved text defines it in either direction** — so the entry below is the decision, and the five tests encoding the previous rule are **deliberately red** rather than rewritten to match an unapproved one.

### J48 — `ADM-001` / `GAP-231`: what do the operator's two ranking cards count — purchases, or paid purchases?

> **DECIDED 2026-11-29 — "Approve Mirror F257."** *Exclude cancelled orders while retaining valid
> orders regardless of payment status. Apply the equivalent documented eligibility rule to Popular
> Plan purchases without inventing subscription states. Disclose excluded orphan records clearly
> rather than silently dropping them.*
>
> **Landed.** `GAP-231`'s narrowing is reversed on both cards; `plan_orders` has **no** cancellation
> state (measured — not a column, and not one of the eight `payment_status` spellings the
> application writes), so the ruled exclusion is declared and applies to nothing, with a tripwire
> test for the day one arrives. The orphan redemptions — the only exclusion that remains — are now
> printed on the screen **as a count**, in Arabic and English. Both cards have documented definitions
> for the first time: `PHASE-05-METRIC-DEFINITIONS.md` §17 and §18. The two contradicting test files
> are reconciled, the one encoding the overruled rule rewritten case for case rather than deleted.
> Full record: `docs/development/phase-6/PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md` §10.
>
> **Still open, and deliberately not decided by this ruling:** `D-N31` (the same question about the
> *Top Selling Store* panel beside these cards), the absence of a stated period on either ranking,
> and the unfiltered `plan_coupons.is_active` / `plans.is_disable`. The rows below are the evidence
> the decision was taken on and are left as they were written.

`Popular Coupon` and `Popular Plan` on `/dashboard` were changed on 2026-11-26 to rank on
**settled** purchases only. Before that they ranked on every row. **No approved text defines
either metric** — `ADM-001`'s whole recovered text is *«لوحة قيادة شاملة للمنصة»*, the `ANA-008`
metric-definitions document has zero mentions of plan coupons, and no entry in this package
governs it — so the new meaning shipped on engineering's reading of an argument, not on a
decision. Reported here rather than left, because it is a figure you read.

**Measured, one fixture of 5 coupons and 30 redemptions, on MariaDB 10.11 at the production
collation and on the suite's SQLite, 16 checks 0 failed**
(`tests/Support/Security/bin/measure-popular-coupon-ranking-rules.php`):

| | the card prints | the leader's count |
|---|---|---|
| **(a) every redemption** — as shipped until 2026-11-26 | `LAUNCH20` | **12**, of which 9 were never paid |
| **(b) settled, matchable redemptions** — as shipped today | `LOYAL10` | **5**, all paid |

A different coupon, and **all five change position**. One coupon with **7** redemptions
disappears entirely under (b) — its rows name orders that do not exist, which is a second and
larger exclusion than "unpaid", and nothing on the screen tells the two exclusions apart.

| | |
|---|---|
| **(a) keep every redemption** | The card ranks on *usage*: which coupon code merchants reach for. It is then led, as measured, by a coupon whose redemptions were three-quarters unpaid, and by rows that match no order at all. It is also the basis the REST of the product already uses for a plan coupon — see the row below. Four earlier slices met this shape of question and **not one of them narrowed a figure on engineering's authority**: `F257` was escalated (you then narrowed it), `e967e3788` relabelled, `P5-R7` item 3 disclosed, `D-N31` is held. |
| **(b) settled only** | The card ranks on *revenue influence*: which coupon code the platform was actually paid against. Already shipped, already disclosed in both languages, and `OperatorDashboardRankingsCountSettledOnlyTest`'s 8 cases state it as the contract. |
| **Neither choice is the cheap one, measured** | The two test files are each other's contradiction, so exactly one can be green at a time until you choose. Driven both ways by removing the two predicates and restoring them: rule (b) leaves **5** red (the old cases), rule (a) leaves **6** red (six of the eight new ones). That is the clearest statement available that this is a decision and not a defect. §6.4. |
| **What (b) already costs, measured** | **The product now holds two meanings of "used" for one plan coupon, and they can disagree about the same coupon.** The exhaustion limit every payment path enforces is `PlanCoupon::used_coupon()` — `hasMany(PlanUserCoupon::class)->count()`, **every** row, called from about 120 sites — and `/plan-coupon/{id}`, one click from the screen this card links to, lists every redemption row unfiltered (`PlanCouponDetailDataTable::query()` filters on `coupon_id` alone). So `LAUNCH20` can be **exhausted at 12 of 12**, show 12 rows on its detail screen, and be ranked third on 3 by this card, with nothing anywhere explaining the gap. `D-N31`'s own words: *"One name should carry one meaning."* |
| **(c) rank on settled, state the attempted count beside it** | The reading `ANA-005` (*separate sales, collection and settlements*) most nearly asks for. Not a revert — `<x-dashboard-card>` has one value slot, so it needs a shape decision. |
| **The standing rule nearest to this** | The `ANA-008` metric-definitions document's own words, about the sibling demand measure: *"**stated as an option, not a default** … The report must label which it used. **Never silently pick one.**"* And your one ruling on a comparable figure — `F257`, the merchant *Order value* — excluded **cancelled** orders while keeping every order *regardless of payment status*. Rule (b) is broader than that: it also drops `pending`, `failed` and `rejected`. |
| **What the sibling card's precedent suggests** | **(a) plus disclosure.** `e967e3788` relabelled `Total Orders` → `Total Plan Orders` on this exact screen *"rather than changing its figure"*, writing down that *"changing the number … is a product decision"*. `GAP-231` kept `Total Plan Orders` unfiltered for the same reason and said so: *"a predicate there would silently redefine a figure the owner reads"*. **That argument applies word for word to the two cards beside it, and was not applied to them.** `D-N31` is the same question about the *Top Selling Store* panel on the same screen, is still open, and its own reasoning is the answer to this one: *"extending a decision to a figure it does not name is exactly how a rule gets invented."* |
| **Engineering has not chosen** | Both rules are measured, neither is pinned as the contract by anything this workstream wrote, and the five tests that encode the old rule are **left red with the reason recorded** rather than rewritten. The one change made is bilingual, not definitional: the Arabic disclosure named none of its three cards and now names all three. |
| **What an answer releases** | (a): a two-line revert, plus one disclosure sentence in two catalogues and two test files, all named in §6.3 of `PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md`. (b): five test fixtures gain a settled plan order each, which makes them rule-agnostic. (c): a card shape. |
| **Also yours, and smaller** | The ranking states **no period** (it is all-time, while every other figure this product ships states its window) and does not filter `plan_coupons.is_active`, so a switched-off coupon can be the `Popular Coupon`. Both pre-existing, both recorded in `PHASE-06-DASHBOARD-CARD-LABELS.md`, neither touched. |
| **Full analysis** | `docs/development/phase-6/PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md` |
**One ruling should cover `Popular Plan` too.** The same commit applied the same predicate to
`Plan::most_purchese_plan()` on the same argument. Splitting the ruling would leave two cards
side by side counting differently.

### J49 — `RET-005` / `GAP-398`: must the tax completion require the payout to be a FULL refund, and does a storefront-path return count as a whole-order return?

> **ANSWERED AND IMPLEMENTED, 2026-12-03 — `J49-A`. THIS ENTRY IS CLOSED; NOTHING HERE IS WAITING
> ON YOU.** Part (A) was ruled on and the ruling is in the code; part (B) was withdrawn the same day
> as already answered and already shipped. **Everything below (A)'s heading describes the behaviour
> BEFORE the ruling** and is kept because the correction is only legible against it.
>
> **THE RULING:** *"A whole-order physical return does NOT automatically authorize a full monetary
> refund or the return of the entire recorded tax. Full tax completion must require a genuine
> full-refund entitlement... For partial monetary refunds: Do not automatically add the order's
> entire recorded tax. Calculate the applicable tax adjustment from the eligible refunded
> components and approved tax treatment. Distinguish the requested payout from the tax-exclusive
> refund basis... Prevent duplicate tax refunds. Prevent cumulative refunds exceeding the
> legitimate entitlement. Do not blindly introduce an unconditional goods-plus-shipping comparison
> where approved shipping deductions, discounts or inclusive taxes make that comparison incorrect.
> The regression case where a requested 1.00 payout becomes 21.00 solely because all goods were
> returned must be corrected. Preserve all valid full-refund cases. No retrospective financial
> adjustment is authorized."*
>
> **WHAT WAS IMPLEMENTED, and it is NOT the comparison this entry asked you to approve.** You
> refused that comparison by name, so `RefundIntegrityService::settlementAmount()` instead takes a
> PRO RATA SHARE: `min($tax, round($amount * $tax / $taxableBase, 2))`, where `taxable_base` is a
> new entitlement key equal to `order_total - shipping_recorded - tax` — the same identity that
> establishes `CHARGE_TAX_ON_TOP`, so the base and the charge shape cannot disagree. A share needs
> no full-refund gate at all: at `$amount === $taxableBase` it returns the whole tax exactly, so
> every valid full-refund case is preserved arithmetically, and shares of bases that sum to the
> taxable base sum to the tax, so successive refunds can neither duplicate it nor fall short. The
> ceiling, the bound, the currency and prior settlement records are unchanged. Shipping stays
> outside the base because `SingleTaxApplication::forBasket()` never adds `$deliveryPrice` to
> `$applicableTax` — measured and now asserted.
>
> **MEASURED AFTER THE REPAIR** on goods 500 / shipping 20 / tax 20 / total 540, paid: posted 0.01
> settles **0.01** (was 20.01), 1.00 settles **1.04** (was 21.00 — the case you named), 100.00
> settles **104.00**, 250.00 settles **260.00**, and the two figures the shipped screen can
> actually post are **UNCHANGED** at 520.00 and 540.00.
>
> **THE THREE THINGS YOU MADE MANDATORY, all done:** an independent financial review; targeted
> regression tests (the pin INVERTED into
> `RefundSettlementCarriesTheTaxTest::test_a_partial_payout_on_a_whole_order_return_receives_only_its_own_share_of_the_tax`,
> a premise case on the taxable base, a third on the share's cap, and three new mutations — all
> caught); and real-database verification — §N of
> `tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php`, **99 checks / 0 failures
> on MariaDB 10.11.14**, which re-measures all six rows, the cumulative case and the cap on the
> production column types rather than quoting the SQLite suite.
>
> **AND THE REVIEW YOU MADE MANDATORY EARNED ITS PLACE: IT FOUND YOUR OWN NAMED REGRESSION STILL
> REACHABLE.** `F1` — the share's denominator is `order_total - shipping - tax`, which under the
> tax-on-top identity is `goods - coupon`, so a coupon approaching the goods value shrinks it
> toward zero while the recorded tax stays put. Measured on a real MariaDB at the implementing
> commit: goods 500.00, coupon 499.99, shipping 20.00, tax 20.00, charged 40.01, basis **0.01** —
> **a posted 1.00 settled 21.00**, which is your sentence word for word. The share is now taken
> only where the implied rate is possible (`tax <= basis`); above that the tax is withheld and
> logged. A second basis was refused because the stored figures cannot say whether the tax was
> computed before or after the coupon — the identity constrains only the sum — and choosing one
> would be the invention you forbade. Both controls hold: a coupon leaving a sane basis still
> shares the tax, and the row sitting exactly on the 100% threshold still completes. §N.4 of the
> harness, three rows, driven on the production column types; reverting the guard there reproduces
> `settled=21.0` exactly.
>
> **ONE JUDGEMENT IS RECORDED RATHER THAN TAKEN:** a tax regime charging MORE than its own basis
> does not exist, so 100% is written as a policy floor in one comparison. If such a regime is ever
> real it is your decision, not an arithmetic correction.

**HISTORICAL FROM HERE DOWN. TWO QUESTIONS, ONE RULING ASKED FOR, BOTH MEASURED AND NEITHER DECIDED
BY ENGINEERING.** Raised
2026-12-01 by the **third** independent financial review of the refund figure, which returned
*INTEGRATE WITH NAMED CONDITIONS*. Both change a **payout**, which is reserved to you — and both are
**pinned** in the test suite meanwhile, so neither behaviour can move without this entry being
answered.

Your ruling of 2026-11-30 was: *"A full refund must include the applicable tax actually paid by the
customer, in addition to the refundable goods and shipping amounts. … Never refund more than the
eligible amount actually paid."* The two questions below are the two places that sentence turns out
not to settle.

---

**(A) A PARTIAL PAYOUT ON A WHOLE-ORDER RETURN RECEIVES THE ORDER'S WHOLE RECORDED TAX.**

The completion fires when the GOODS all came back. Nothing in it requires the amount being paid out
to be a full refund. Measured through the real service on goods 500 / shipping 20 / tax 20, order
total 540, recorded `Paid`:

| posted | settled | tax added | over the ceiling? | merchant told "tax added" |
|---|---|---|---|---|
| 0.01 | **20.01** | 20.00 | no (ceiling 540.00) | yes |
| 1.00 | **21.00** | 20.00 | no | yes |
| 100.00 | 120.00 | 20.00 | no | yes |
| 500.00 | 520.00 | 20.00 | no | yes — *this is what the screen posts* |
| 520.00 | 540.00 | 20.00 | no | yes — *the screen, shipping ticked* |

A merchant paying back 1.00 pays back 21.00. **Nothing is ever paid above the ceiling or above what
the customer paid**, and **the shipped screen cannot produce these rows** — it has no editable
amount box, so only 500.00 and 520.00 are reachable and both are correct. The shape needs a
hand-crafted request.

*The reviewer proposed requiring the posted amount to be at least the goods plus the shipping.* That
is a **tightening** — it would pay out **less** in those rows — and it is not applied, because it
changes a payout.

**What is being asked:** should the tax completion require a full-refund payout, or is "the goods all
came back" enough?

---

**(B) A WHOLE RETURN MADE PARTLY THROUGH THE STOREFRONT'S OWN RETURN PATH IS NOT TREATED AS A WHOLE
RETURN AT ALL, SO IT GETS NEITHER THE SHIPPING NOR THE TAX.**

The whole-order test asks whether every line has **zero quantity left**. The storefront's return
path records the return and reduces the order total, but never sets a line's quantity to zero. So
however much comes back through that door, the order never qualifies. Measured on the same
500 / 20 / 20 order with every unit returned that way and the total reduced to 340:

| the order's record | treated as whole? | ceiling | owed goods+shipping+tax | **short by** |
|---|---|---|---|---|
| a payment of 540 recorded | no | 500.00 | 540.00 | **40.00** |
| no payment record (older orders) | no | 340.00 | 540.00 | **200.00** |

**This is a shortfall to the customer, never an over-refund**, and it is consistent with the cautious
reading taken everywhere else. But your sentence *"a full refund must include the applicable tax
actually paid"* **is not being honoured for these orders**, which is why it is in front of you rather
than argued away.

Both remedies — zeroing a fully returned line's quantity, or asking "has as much come back as was
ordered" instead of "is the line empty" — would pay out **more** on live orders.

**What is being asked:** should a return made through the storefront path count as a whole-order
return, and the shipping and tax be paid on it?

---

**Full evidence, with the measurements and why neither was decided here:** `GAP-398` in
`MASTER-PLAN-GAP-REGISTER.md`, and §9 of
`docs/development/phase-4/PHASE-04-J39-REFUND-FIGURE-COMPLETION.md`. (A)'s present behaviour is
pinned by `RefundSettlementCarriesTheTaxTest::test_a_partial_payout_on_a_whole_order_return_receives_only_its_own_share_of_the_tax`
— **that pin was INVERTED on 2026-12-03 when you ruled**, which is what a pin is for, and it now
carries both the pre-ruling and post-ruling tables. The pin's old name, which this sentence cited
until the same day, was `test_pin_a_partial_payout_...still_receives_the_whole_tax`; it is written
here without the `Class::method` citation shape because it resolves to nothing by design, and
`CitedTestMethodsExistTest` is what found the stale citation rather than a reader following it to
an empty result. The reviewer's own suggested change for (A) was driven against the pin to confirm
it reddens — and it still is, as mutation `P1` of `tests/Support/bin/mutate-j39-authz-review.py`,
now checked against the inverted case: your ruling makes that comparison a WRONG answer to a
DECIDED question rather than an unauthorised answer to an open one, so it still has to redden.

> **PART (B) OF THIS ENTRY IS WITHDRAWN, 2026-12-03 — IT WAS ALREADY ANSWERED AND ALREADY SHIPPED
> WHEN IT WAS ASKED, AND NOTHING ABOVE IT IN THIS ENTRY DESCRIBES CURRENT BEHAVIOUR.** Re-measured
> by driving each return door itself rather than imitating its output: the LINE door
> (`Order::product_return()`) and the REQUEST door (`order_refund_request()`) **both** give
> `whole_order_returned` **true**, shipping **20.00**, tax **20.00** and a ceiling of **540.00** on
> the canonical 500 / 20 / 20 order. The `$flaggedReturned` branch in
> `RefundIntegrityService::refundEntitlementLimit()` satisfies a returned line by its `return` flag
> instead of its quantity, and that branch is the `J49`(B) fix whose before/after table this same
> document already carries under `J260`. The figures (B) quotes came from a hand-built fixture that
> writes the request door's counters onto the line door's quantities with no `return` flag — a shape
> **no writer in this application produces** — and the pin that held it, whose name was
> `test_pin_a_storefront_path_whole_return_is_not_a_whole_order_return` (written without the
> `Class::method` citation shape because it was REMOVED and now resolves to nothing), is replaced by
> five cases that drive the doors themselves. **There is nothing for you to decide in (B).**
>
> **WHAT IS REAL AND STILL YOURS IS NOT THIS QUESTION.** On an order with **no**
> `store_order_financials` row the line door's whole-order return is clamped to the written-down
> total — a **500.00 shortfall**, measured again on 2026-12-03 (limit 40.00, `capped` true,
> `tax_added` 0.00, bound `orders.final_price_no_financial_row`) — exactly as `J260`'s second table
> row says. That is the `J39`-b bound, carried on `GAP-1111`, and the REQUEST door is not in its
> population at all because it leaves `orders.final_price` intact. **(A) is untouched by all of
> this** and is still the live question in this entry.

**Recommendation (added 2026-12-02 by the integrator, because the recommendation pass's four ranges
did not cover this entry and the directive asks for one per decision).** The two halves get
different answers, and the reason is that **your own ruling already settles one of them and not the
other.**

**(A) — engineering recommends NO change to any amount, and ONE change to what is accepted.** The
reviewer's proposal pays out **less** in those rows, which is a refund rule and therefore yours. But
the entry's own measurement is the way out: *"the shipped screen cannot produce these rows — it has
no editable amount box, so only 500.00 and 520.00 are reachable and both are correct. The shape
needs a hand-crafted request."* So the exposure is not a wrong payout policy, it is a door accepting
an amount the product never offers. **Refuse the unreachable shape** — accept only amounts the screen
can post — and no figure moves, no ceiling changes and nobody is paid a different sum. That is the
derive-from-the-product rule this codebase applies everywhere else, not a new refund rule.
**Cost, stated:** it is still a merchant-visible change, because a crafted request that used to
settle 21.00 would be refused rather than settled, so it needs your word even though it invents no
policy. **If you would rather rule on the payout question itself, engineering recommends none of its
answers** — "is the goods all came back enough?" is a statement about when a refund is complete.

**(B) — engineering recommends making the storefront path qualify, because YOU HAVE ALREADY RULED ON
THE PRINCIPLE.** Your 2026-11-30 sentence is *"a full refund must include the applicable tax actually
paid by the customer"*, and these orders are a **shortfall to the customer** of 40.00 and 200.00 on
the measured fixture — so leaving it is the one option that contradicts a decision you have taken.
What is genuinely open is only the mechanism, and of the entry's two, **prefer "has as much come back
as was ordered" over zeroing a fully returned line's quantity**: the predicate is a READ, while
zeroing destroys the record of what was ordered and would make the same question unanswerable next
time. **Cost, stated plainly and it is the whole of the decision: this pays out MORE on live orders**
— up to 200.00 on an order with no payment record — and that is money leaving the merchant, so the
recommendation is on the mechanism and the amount consequence is yours to accept.

**Blocks: IMPLEMENTATION** of both remedies. Present behaviour is pinned in both directions, so
neither can move quietly.

## Q. Decisions raised by the 2026-12-01 parallel batch

### J50 — `P06-07`: may merchants configure payment gateways from the Flutter admin app?

**WITHDRAWN IN PART, SAME DAY IT WAS RAISED. Two of this entry's three limbs were my error and are NOT owner
questions.** I raised `P06-04` and `P06-05` as unanswerable scope, quoting those rows' own words that their
content is *"unrecoverable"* and *"two words in a derived summary"*. **Those words were true when written and
stopped being true on 2026-11-16**, when the master plan was recovered into this repository — and I repeated
them in the same session in which I was reporting that lanes kept catching stale figures of mine. A commerce
lane found the identical staleness on `P04-CH-01` and that is what prompted me to check my own.

**What the recovered plan actually holds.** Phase 06 has EIGHT sections, each naming its decision family and
carrying its obligations verbatim:

| section | family | subject |
|---|---|---|
| 06-A | `ADM-001`…`002` | Super Admin and Store 360° |
| 06-B | `SAAS-001`…`007` | plans, trials, invoices, usage limits, grace periods, platform revenue separated from GMV |
| 06-C | `KYC-001`…`003` | documentation and compliance |
| 06-D | `OPS-001`…`003` | monitor servers, databases, queues and integrations; real resource measurements; incidents, alerts, diagnostics |
| 06-E | `MARKET-001`…`005` | marketplace for apps, themes and developers |
| 06-F | `SUPPORT-001`…`005` | support and help |
| 06-G | `IAM-001`…`004` | enterprise identity and permissions |
| 06-H | `CTRL-001`…`004` | feature enablement by plan/store/pilot group, gradual rollout and safe stop, public policies, maintenance announcements, change log |

So *"controls, operations"* is **06-H and 06-D**, and *"platform admin"* is **06-A** — all three specified, none
inferred. `GAP-174` established this on 2026-11-25 (*"33 ids, 33 texts"*, count-matched) and said plainly that
`P06-01`…`P06-08` **appear nowhere in the recovered plan** because that numbering is the derived summary's.

**So there is no decision here, there is unexecuted bookkeeping — and `GAP-174`'s own next action already
specifies it:** re-key the `P06-NN` rows onto the family ids they trace to, so each row names the verbatim text
it is measured against. Until that is done, two rows read NOT IMPLEMENTED against requirements that are partly
BUILT: `/platform/resources`, `/platform/operations`, `SuperAdminOperationsController` and
`SuperAdminIncidentsController` all ship, and `SAAS-007` is already certified against its original. Nothing is
owed from you for either limb.

One genuine finding falls out of it, and it is a tracking gap rather than a decision: **`OPS-001`…`003` and
`CTRL-001`…`004` have no rows of their own in the traceability matrix** — their work is tracked under the
derived `P06-NN` numbering instead. That is the same class as the 20 recovered-and-untracked requirements, and
it is engineering's to fix by the re-keying above.

---

**DECIDED 2026-12-02 — the answer is NO, and the entry's own "if no" branch was executed the same day:**
*"Payment gateway credential configuration remains web-only. Do not revive sensitive Flutter gateway editors
under the current authentication model."* Recorded as `J50`/`I11`. The six files are **deleted** — 815 lines,
100% commented, 0 live — after a repository-wide verification of zero live references, and the ratchet they
carried was **replaced rather than deleted**: `test/security/flutter_gateway_credential_surface_test.dart` now
asserts a SAFE SET (the two payment-settings directories hold exactly the read-only screen and controller, both
LIVE, `getRequest` the only permitted verb, no gateway-credential endpoint declared live in the API class),
proved by mutation in both directions. `GAP-1083` carries the searches verbatim; `GAP-180` and the matrix row
`P06-07` are closed `ACCEPTED OUT OF SCOPE` as of 2026-12-06, and the Phase 2.5 row is re-dispositioned
**DECLINED** rather than deferred, which is the last clause of the recommendation below.

**One residual is reported rather than swept, and it is deliberately NOT treated as covered by this decision.**
Nine commented-out lines remain inside LIVE files — six endpoint declarations in `lib/utils/base_api.dart` and
three getters in `lib/config/repository/payment_setting_repository.dart`. The permission granted here covers
dead FILES, so the executing lane left those nine and made them the SUBJECT of the new guard instead of
extending its own authority over live ones. The argument that removed 815 lines — that commented-out financial
configuration reads as a promise — applies to those nine too, so whether a follow-up slice removes them is an
integrator call and not a reopening of this decision.

**Two things this closure does NOT decide.** `GAP-1045` is a different question that cites the same row — the
three new operator-published surfaces (`merchant-release-notes`, `my-features`, the audience-targeted
announcements) are web-only, and its own next action says *"do not close `P06-07` on the web surfaces alone"*.
And the decision is conditioned on *"the current authentication model"*: if that model changes, a Flutter
gateway editor returns as a NEW requirement with its own row and its own independent financial review, not as a
revival of this one.

---

**WHAT REMAINED FOR YOU, and it was unaffected by any of the above because it is a product decision rather than a
recovery question.**

`P06-07`: the COD / Stripe / bank-transfer gateway editors in the Flutter admin app are six files, **815 lines,
100% commented out, 0 live**. Reviving them exposes financial configuration. The deferral to Phase 06 is
recorded in a Phase 2.5 **engineering** document and no evidence was found that you approved it, so it must not
be treated as an owner-approved boundary.

**What is needed:** a yes or no on whether merchants configure payment gateways from the Flutter admin app at
all. If yes, it is a Phase 06 slice with an independent financial review attached. If no, the six files should
be deleted rather than left commented out, and the Phase 2.5 row re-dispositioned as declined rather than
deferred.

**This is the largest open scope question in the project and it has never been put to you.** Three Phase 06
requirements read NOT IMPLEMENTED, and engineering cannot proceed on any of them — not because they are hard,
but because **their requirement text does not exist.** Measured 2026-12-01 while assigning lanes:

- **`P06-04`** — the requirement is the words *"controls, operations"* in a DERIVED summary. The row's own Gap
  says so: *"Its content is unrecoverable: 'controls' and 'operations' are two words in a derived summary."*
  Its `Next action` already says *"Do not infer scope from the WorkDo super-admin surface; get the owner's
  definition first."*
- **`P06-05`** — the requirement is the words *"platform admin"*, likewise derived. Measured over all **150**
  local and remote refs in this clone: `app/Http/Controllers/SuperAdmin/` exists on **0** of them. But the
  `SuperAdmin/IntegrationController` the Lynomia documents describe **is** on this branch, with **15** routed
  operations behind `PlatformOperatorOnly` — so an operator surface partly exists and nobody has said whether
  it is the one this requirement means.
- **`P06-07`** — COD / Stripe / bank-transfer gateway editors in the Flutter app: six files, 815 lines,
  **100% commented out, 0 live**. Reviving them exposes financial configuration. The deferral to Phase 06 is
  recorded in a Phase 2.5 *engineering* document and **no evidence was found that you approved it**, so it must
  not be treated as an owner-approved boundary.

**What is needed:** for `P06-04` and `P06-05`, a definition of what the operator must be able to do — even a
few sentences is enough to make them buildable. For `P06-07`, a yes or no on whether merchants configure
payment gateways from the Flutter admin app at all.

**What will NOT be done meanwhile:** no lane will infer this scope from the vendored WorkDo super-admin
surface. Building a platform-admin surface from a guess is inventing business rules, which your directive
forbids, and it would be the most expensive guess available — an operator surface is the one place a mistake
reaches every tenant at once.

**Recommendation.** On the one limb that is still yours — `P06-07` — the answer is **no**: merchants do not
configure payment gateways from the Flutter admin app, and *"the six files should be deleted rather than left
commented out, and the Phase 2.5 row re-dispositioned as declined rather than deferred."* Re-measured
2026-12-02, and the entry's figure is exact: `cod_screen` 159, `stripe_screen` 169, `bank_transfer_screen` 152,
`cod_controller` 129, `bank_transfer_controller` 94, `stripe_controller` 112 — **815 lines, 100% commented, 0
live** — while `payment_setting_screen.dart` and `payment_setting_controller.dart` beside them are live and
untouched by this answer. Reviving them *"exposes financial configuration"* on a client whose Sanctum tokens
never expire, which is the wrong place for a gateway secret. **The consequence, with its cost:** a merchant who
runs the business from the phone must open the web panel to switch COD on or change a Stripe key, which is a
real capability the app will not have; and deleting the files discards the drafted layout, so a later yes
starts again — recoverable from git history, which is precisely why deleting is cheaper than leaving 815
commented lines reading as a promise. **A yes instead is a Phase 06 slice with an independent financial review
attached, and that is yours rather than engineering's.** `Blocks: IMPLEMENTATION` — `P06-07` in either
direction, and the Phase 2.5 row's disposition.

### J51 — `P2.5-I-02`: 80 golden images are captured and asserting nothing, and only you can release them

The Flutter app defines **20 golden surfaces**, four of them whole screens, producing **80 images across four
configurations**. `.gitignore` carries `test/golden/goldens/*.png` and the directory holds a README and **no
baseline at all**, so every case takes the not-ready branch and **skips with a printed reason**.

That design is correct — an absent baseline asserts nothing rather than passing vacuously — but it means the
entire visual-regression layer is inert, and **adding a 21st surface would add one more skip, not one more
assertion.** The gate is a human reviewing a rendered image and committing it with `git add -f`.

**What is needed:** either review and release a baseline (which turns 80 inert images into 80 live assertions),
or say that visual regression is not wanted for this app, so the lane stops treating it as owed.

Everything else on `P2.5-I-02` is downstream of that one action. The lane declined to widen coverage and built
a clipping census instead, which runs today — so no time was spent on count without assertion.

**ONE WARNING BEFORE YOU APPROVE A BASELINE, measured 2026-12-01 and the reason this entry is not a formality.**
At least one of the 80 images shows a defect the product does **not** have. `ErrorState` is a `CustomScrollView`
with `SliverFillRemaining(hasScrollBody: false)`, so a box too short for it neither clips nor overflows — it
**scrolls**, and the retry control goes below the fold. `test/golden/shared_states_golden_test.dart` already
sets `kErrorStateBox = 300` *because* 210 is too short and its own header says so; but
`test/screens/component_gallery_capture_test.dart` still passes **210**, so the error-state captures in
`evidence/flutter-components2-2026-11-10/` show a clipped retry button.

**The product's own call sites are safe** — they use `MediaQuery…height * .5` and `* .6`, and because the
component's metrics are ScreenUtil-scaled the control stays visible down to 320×480 (measured at four surface
sizes, with about 6pt of margin at the smallest). So approving that specimen as-is would freeze a defect the
app does not have into the baseline, which is the same trap as the eight pre-framing-fix candidates.

**What this adds to the decision:** the specimen constant wants correcting to 300 before any baseline is
approved, or that one image wants excluding from the set you review. Either is small; discovering it after
approval is not.

**Recommendation.** *"Review and release a baseline"* — but correct one specimen first. Re-verified 2026-12-02:
`test/golden/goldens/` holds a README and **no `.png`**, `.gitignore` carries `test/golden/goldens/*.png`, and
the README's own table is the authoritative set — **20 surfaces × 4 combinations = 80 images**, four of them
whole screens — so the layer is inert exactly as the entry says. **~~Correct
`test/screens/component_gallery_capture_test.dart`'s `SizedBox(height: 210, …)` to 300 before you look at
anything~~ — DONE 2026-12-02, and this citation is now dead in the way `CLAUDE.md` warns about:** the
literal is gone, so *"still 210 at its line 81"* points at nothing. Both copies of that figure now read
one shared `kErrorStateSpecimenBox`, which is the method-not-line rule applied to a constant. The lane
also measured the defect itself differently from this entry: `ErrorState` is a `CustomScrollView` +
`SliverFillRemaining(hasScrollBody: false)`, so a short box neither clips nor throws — **it scrolls**, and
at 210 the control hung 42.0pt below the fold with 6pt of a 48pt button in frame. At 300 it sits with
24.0pt clearance and a 48.0×48.0 target in all four combinations. *(One stale figure found 2026-12-02 and not in this entry: the
ignore rule's own note in `StoreSyria_app98/.gitignore` still says "The eight captured golden images are
candidates" — the eight the README corrected to 80, so a reviewer who reads the ignore rule rather than the
README would still plan around eight.)* **The consequence, with its cost:** releasing a baseline is a person
looking at 80 images in both themes and both directions, and the README is explicit that this step cannot be
skipped — the first capture came back with MaterialIcons drawn as empty squares; and once released, every
intentional design change costs a re-review of the affected images for ever. **The alternative you were
offered — *"say that visual regression is not wanted for this app"* — is cheaper and leaves the Flutter
rendering-evidence blocker with no route 1.** `Blocks: RELEASE` — the Flutter visual-regression evidence and
`P2.5-I-02`; no engineering work waits on it, which is why it is a release classification and not an
implementation one.

### J52 — `P03-A-03`: stylique's brand colour fails contrast, and changing it is a design decision

> **WITHDRAWN AS A DECISION ON 2026-12-01, AND THE MEASUREMENT THAT WITHDREW IT IS WHY THE ENTRY STAYS.**
> This question was raised against **8 nodes on one theme in light mode**. Widening the axe sweep to the two
> fixture stores that render **techzonix** and **greentic** — themes no Phase 03 axe run had ever loaded on
> `/product/{slug}` — found the **same component failing on every theme, in opposite appearances**:
>
> | theme | colour on surface | ratio | which appearances |
> |---|---|---|---|
> | stylique | `#f8796c` on `#ffffff` | **2.64:1** | light only |
> | techzonix | `#9952e0` on `#262b33` | **3.14:1** | **dark only** |
> | greentic | `#39843c` on `#262b33` | **3.07:1** | **dark only** |
>
> So the figure put to you was **8 on one theme** where the real one is **24 across three**, and the direction
> was half of the truth: the brand is too LIGHT for white on one theme and too DARK for the dark card on the
> other two. That is the same overclaim shape as M2's *"0 axe violations over 160 loads"* — a figure true of
> the stores somebody happened to seed. **You were being asked to make a brand decision against the wrong
> number**, which is why the correction is recorded here rather than only in the row.
>
> **AND THE ANSWER TURNED OUT NOT TO BE YOURS, because this entry's own first option was already shipping.**
> *"A darker brand colour for text use (the bars and fills can keep the current one)"* is exactly
> `--brand-ink-on-surface`, which **every theme already declares** with a light and a dark arm and which the
> shared appearance layer already applies to `.text-primary`, `.btn-outline` and
> `.border-[var(--primary-color)]`. stylique applies it **ten lines above the defect**, to
> `.collection-sec ul li .tab-btn.active`. The product-detail tab strip (`.tab-button`, a different component
> with a nearly identical class name) was simply never wired to it, because its route was never scanned.
> Pointing it at that token changes **no brand colour and no fill**, so no decision was taken on your behalf:
> driven, 8 nodes → **0**, with stylique light 2.64 → 4.98:1, techzonix dark 3.14 → 5.59:1 and greentic dark
> 3.07 → 5.05:1. Evidence: `docs/development/phase-3/evidence/p03-a03-themes-product-checkout-2026-12-01/`.
>
> **WHAT IS STILL YOURS, AND IT IS SMALLER THAN THIS ENTRY ORIGINALLY ASKED.** Only whether you accept the
> `--brand-ink-on-surface` family at all — i.e. that brand-coloured **text** is rendered at a deepened or
> lightened shade of the brand while every bar, fill and border keeps the brand exactly. That mechanism landed
> in M2 across all three themes and has never been put to you as a decision. **Nothing is blocked**: it ships
> today and is tested in both directions.

The storefront accessibility sweep went from **104 axe nodes to 8**, driven, before and after committed. **All
8 remaining are one colour:** `button.tab-button` at **2.64:1**, `#f8796c` on white — stylique's own
`--primary-color`. The theme's stylesheet already records it (*"#f8796c as text is 2.64:1 on white — a failure
M2-B recorded and left open"*) and it is finding 1 of the keyboard measurement's declared remainder, with the
standing disposition *"needs a visual-design decision"*. **The two sentences above are the 2026-12-01 reading
and are kept because they are what this entry asserted when you were asked** — the "all 8 remaining are one
colour" clause was true of the stores that sweep covered and was never a statement about the storefront.

**What is needed:** either a darker brand colour for text use (the bars and fills can keep the current one), or
an accepted exception recorded against WCAG AA for this theme. **The first of these is what shipped**, through
a token the themes already declared; see the correction above.

**Engineering will not take this one:** changing a theme's brand colour is not a defect fix, and a lane that
repainted it to make a number go green would be making a brand decision on your behalf. **That rule was
obeyed and is the reason the fix is a `var()` indirection rather than a new hex value** — not one of the three
`--primary-color` declarations was touched.

**Recommendation.** Accept *"the `--brand-ink-on-surface` family"* — brand-coloured **text** rendered at a
deepened or lightened shade of the brand, while every bar, fill and border keeps the brand exactly.
Re-verified 2026-12-02: all three themes declare the token with a light and a dark arm (stylique's at
`themes/stylique/assets/css/main-style.css:75` light and `:105`/`:112` dark) and `.tab-button` now reads
`var(--brand-ink-on-surface, var(--primary-color))` at `:621`/`:636`, so **not one of the three
`--primary-color` declarations was touched** and the measured result is 8 nodes → 0 (stylique light 2.64 →
4.98:1, techzonix dark 3.14 → 5.59:1, greentic dark 3.07 → 5.05:1). **The consequence, with its cost:**
brand-coloured text will not be the exact brand hex in either appearance, so a merchant comparing a link
against their own logo sees a near-match rather than a match; and the mechanism is now load-bearing for
accessibility, so a theme added later that omits the token falls back to `--primary-color` and silently
reintroduces the failure — the fallback is both the compatibility that makes this safe and the hole in it.
**Declining it instead means recording an accepted WCAG AA exception on three themes rather than one**, which
is the figure this entry had to correct. `Blocks: NOTHING` — agreeing with the entry's own *"Nothing is
blocked"*: it ships today and is tested in both directions.

### J53 — `P02-G5`: does a merchant's workspace layout follow them between devices?

The collapsed-navigation preference was browser-global in `localStorage`, so on a shared terminal whoever
collapsed the rail decided it for whoever signed in next. That is fixed: it now lives in the employee's own
session, keyed by employee id and store id, with no table and nothing rendered into the DOM.

What remains is whether it should **outlive the session** and follow the merchant between devices.

**The argument previously recorded for "device-local by design" is refuted by measurement.** It held that *"a
merchant who collapses the rail on a laptop has said nothing about their phone"* — but of **38** `.minimenu`
rules in the shipped stylesheet, the only ones inside a `@media` block are three at `max-width: 1024px` that
**neutralise** the collapsed layout. Below 1024px the class changes nothing a merchant can see, so the phone
that argument protected is unaffected either way.

**What is needed:** either authorise a small `merchant_workspace_preferences` table on the same footing as your
2026-10-27 `merchant_favourite_pages` decision (isolated dev and test only, no production migration), or state
that workspace layout is device-scoped on some other ground.

**One shortcut is deliberately not offered:** reusing the favourites table. Its `page` column holds a
navigation *name* and is 64 characters wide in order to make that structural, so storing a layout flag there
would corrupt the column's meaning.

**Recommendation.** Authorise *"a small `merchant_workspace_preferences` table on the same footing as your
2026-10-27 `merchant_favourite_pages` decision (isolated dev and test only, no production migration)"*.
Grounded in the measurement that refuted the opposite argument: of **38** `.minimenu` rules the only ones
inside a `@media` block are three at `max-width: 1024px` that **neutralise** the collapsed layout, so *"below
1024px the class changes nothing a merchant can see"* and the phone the device-local argument protected is
unaffected either way. **The consequence, with its cost:** one more table and one more write whenever a
merchant collapses the rail; a persistent migration owed later with its own authorisation, which this answer
does not grant; and a merchant who deliberately wants a different layout on a second screen can no longer have
one, because the preference now follows them. The shortcut of reusing the favourites table is correctly
refused — its `page` column holds a navigation *name* and is 64 characters wide to make that structural.
`Blocks: IMPLEMENTATION` — the cross-device half only; the session-scoped fix ships and already closes the
shared-terminal defect.

### J54 — `P03-MP-01`: the platform's URL strategy for locales, and per-tenant SEO files

> **SUPERSEDED 2026-12-02 BY `J112` AND `J113` — DO NOT ANSWER THIS ENTRY AND THAT PAIR
> SEPARATELY.** They are the same two questions: `J112` is (a) `hreflang` with one URL serving both
> languages, `J113` is (b) `robots.txt` at the shared host root. The later pair is **fuller** — four
> costed options each — and three of `J112`'s four **change a published public URL contract**, which
> is why engineering may not pick. **Answer `J112` and `J113`; this entry is the same decision's
> first, narrower statement and is kept for its measurements, not for its question.** Found by the
> recommendation pass across two separate ranges, which is the only way a duplicate of this shape
> becomes visible: both entries are individually correct and each reads as the whole decision.
>
> **The risk this closes is specific and worse than duplication.** Asked twice, these could be
> answered two different ways, and the product would then carry two owner rulings on the same URL
> contract with nothing recording which came second. The one thing `J54` carries that the pair does
> not state as sharply is the consequence, so it is repeated here: **a crawler carries no cookie, so
> the Arabic half of a bilingual product is not separately indexable at all** — that is the cost of
> the do-nothing option, and it is a product consequence rather than an SEO detail.

Two items were standing separately on this row and **they are one decision** — taken apart, each produces work
the other would redo.

**(a) `hreflang` is NOT IMPLEMENTABLE as the site is currently addressed**, measured 2026-12-01. The locale is
a **cookie and session** value (`Cookie::queue('LANGUAGE', …)`, `Session::put`) and **no route carries a locale
segment**, so `/platform/pricing` is both the Arabic and the English page. There is no alternate URL to point
an `hreflang` at, and emitting tags whose `href` does not vary is worse than omitting them.

**AND THE LARGER FINDING IS NOT ABOUT `hreflang` AT ALL: a crawler carries no cookie, so the Arabic site is
not separately indexable.** Every crawl sees whichever locale the server defaults to. That is a bilingual
product's Arabic half being invisible to search, and no row currently carries it.

**(b) `robots.txt` exists — the row's claim that it is missing is stale.** `public/robots.txt` is present and
allows everything. What it lacks is a `Sitemap:` line, and that **cannot be global**: the sitemap route is
`{storeSlug}/sitemap.xml`, per tenant, so one root file would advertise a single store's sitemap to the whole
platform.

**What is needed:** a direction on addressing. Either locales get URL segments (`/ar/...`, `/en/...`), which
makes `hreflang` expressible and the Arabic site indexable and is the larger change; or the platform accepts
that its public pages are single-locale to crawlers and the Arabic half is reached only by a visitor who
switches. The per-tenant `Sitemap:` question follows from whichever is chosen.

**Nothing is being built against either option.** A guess here would be rebuilt by the other answer.

**Recommendation.** Take *"the platform accepts that its public pages are single-locale to crawlers and the
Arabic half is reached only by a visitor who switches"* — the option that creates nothing new and moves no
public URL — and record it as a decision so the obligation stops standing open. Grounded in the entry: the
locale is *"a cookie and session value"* and *"no route carries a locale segment"*, so there is no alternate
URL for an `hreflang` to point at and *"emitting tags whose `href` does not vary is worse than omitting
them"*; and the `robots.txt` half is re-verified today — `public/robots.txt` is present, 24 bytes, allow-all,
with **no `Sitemap:` line** — so the row's missing-file claim is the stale half and the `Sitemap:` claim is the
live one. **The consequence, with its cost, and it is commercial rather than technical:** the Arabic site stays
invisible to search — *"a bilingual product's Arabic half being invisible to search"* — which in an Arabic-first
market is the larger of the two costs on this entry and compounds the longer it stands. Giving locales URL
segments is the only option that fixes it, and it moves every storefront link a merchant may already have
published, which is exactly why it is yours and not engineering's. **The per-tenant `Sitemap:` question follows
from whichever you choose and needs no separate answer.** `Blocks: IMPLEMENTATION` — the `hreflang` and
indexability limbs of `P03-MP-01`, which agrees with the later `J112`/`J113` entries; **those two restate these
same halves with four costed options, so answer it once, in one place, not twice.**

### J55 — `P04-CH-01`: which of section 04-G's five channel obligations are in scope this phase?

**The question is NOT "what does channels mean" — that was answered on 2026-11-16 and the row had not been
re-read against it.** `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` **§04-G** carries five obligations
verbatim, `CHAN-001`…`CHAN-004` map to them, and **all twelve `EX-*` exclusions are recovered with none
excluding channels** — `EX-009` and `EX-010` bound *how* an integration may ship, neither removes the
requirement.

Measured against the code, so the scope question is concrete:

| §04-G obligation | state today |
|---|---|
| per-channel visibility, publication and pricing | **nothing** — no channel column or expression anywhere |
| governed two-way sync with clear data ownership | **one-way only** — the Shopify client exposes only `GET`; there is no outward write to Shopify or Woo, so there is no ownership rule to govern yet |
| conflict detection | **nothing** in the integration path |
| external order import without duplication | **implemented for Zid** — acts once per event and keys on the external order id |
| isolate a not-ready integration | **partial** — per-event catch plus module gating, with no test asserting it |

**What is needed:** which of the five are in scope now. Obligations 3 and 5 need no decision from you — they
are properties of integrations that already exist and can simply be finished. **Obligations 1 and 2 are the
ones that need you**: per-channel pricing changes what a merchant is charged, two-way sync decides what a third
party may overwrite, and each would need its own table.

**Recommendation.** Take obligations **3** and **5** — *"conflict detection"* and *"isolate a not-ready
integration"* — into scope now, and leave **1** and **2** — *"per-channel visibility, publication and pricing"*
and *"governed two-way sync with clear data ownership"* — out of this phase. Grounded in the entry's own
reading: 3 and 5 *"need no decision from you — they are properties of integrations that already exist and can
simply be finished"*, and 5 is already partial (per-event catch plus module gating, with no test asserting it),
while 1 *"changes what a merchant is charged"* and 2 *"decides what a third party may overwrite"*. Re-verified
2026-12-02: `app/Services/ShopifyAdminApi.php` exposes only `urlFor()`, `get()` and `getWithHeaders()` — **no
outward write exists at all**, so there is genuinely no ownership rule to govern yet. **The consequence, with
its cost:** §04-G stays two-fifths unmet and `CHAN-001`…`CHAN-004` stay PARTIAL; a merchant selling on Shopify
or Woo still cannot price or hide a product per channel, and one-way import means the storefront remains the
only writer — safe, and also a product limitation you are accepting rather than a defect being fixed.
**Obligations 1 and 2 remain yours; 1 is a pricing rule and each needs its own table.**
`Blocks: IMPLEMENTATION` — obligations 1 and 2; 3 and 5 can start the moment you say so.

### J56 — `P04-P9-01`: name five customer journeys

The requirement names journeys **A–F**. Three end-to-end exercises exist and pass (32 tests, 417 assertions),
and they **over-meet** the acceptance clause *"every journey asserts on state, never on HTTP 200 alone"* — both
long exercises carry self-tests proving the exercise would catch a regression. Journey **C** is named in the
execution plan (concurrent oversell) and its MySQL harness re-runs at 14 checks, 0 failures.

**What is unrecoverable is only which letter each covers, and the obvious guess is refuted:** A–F are not the
plan's `04-A`…`04-F` sections, because Journey C is concurrent oversell, which is **04-B**'s subject and not
04-C's.

**What is needed:** names for **A, B, D, E and F**. The row reads NOT IMPLEMENTED purely because five letters
match nothing — not because the work is absent, which is the four-state distinction this project is required to
keep. **If no names come, the honest disposition is to re-cast the row against the exercises that exist** rather
than leave it reading as though nothing was built; say so and engineering will do that instead.

**Recommendation.** Take *"re-cast the row against the exercises that exist"* rather than supplying five
names. Grounded in the entry: *"What is unrecoverable is only which letter each covers"*, the obvious guess is
already refuted (Journey C is concurrent oversell, which is **04-B**'s subject and not 04-C's), and the work is
present and over-meets the acceptance clause — three exercises, 32 tests, 417 assertions, with self-tests
proving they would catch a regression (verified present:
`tests/Feature/Journeys/{Commerce,Customer,Merchant}JourneyTest.php`). Naming five letters nobody wrote would
be inventing the requirement rather than recovering it, which §4.1 forbids in the same breath as it forbids
reducing it. **The consequence, with its cost:** `P04-P9-01` stops reading NOT IMPLEMENTED and starts reading
against three named exercises, so the register gives up the claim that six specific journeys are covered — and
if the original A–F ever surfaces, the row is reconciled again and any journey it names that nothing exercises
becomes a new gap. **If you do recall the five names, supplying them is strictly better and engineering will
take them instead.** `Blocks: NOTHING` — the exercises ship and pass; only the row's wording waits, and
engineering can re-cast it on your word.

### J57 — `P04-COD-01` / `GAP-400`: a COD order can be marked Paid with no cash recorded, and it credits the store wallet

**This is a money path and it is live. It was found by driving a door nobody had driven, and it is NOT fixed,
for two reasons — the second of which is why it needs you rather than a held-back patch.**

Your 2026-10-24 decision requires a verified cash collection event before a COD order settles. That rule is on
**both creation doors**, which refuse `cod` + `Paid` with ten cases pinning them. **`OrderController::order_payment_status()`
carries no such rule** — its request class validates `payment_status` against a *vocabulary* and says nothing
about the payment type.

**Driven:** a merchant holding `Manage Order` moves a `cod` / `Unpaid` order to `Paid` in one request, with no
collection event. **And it is not only a column.** The save reaches `OrderObserver::updated()`, a transition to
`Paid` runs `OrderFinancialService::markFinancialAsPaid()`, and that **credits the store wallet**. The guards
that method does carry are about cancelled and already-settled orders; **none is about COD.** So a merchant is
credited for a parcel whose cash nobody has recorded collecting.

**Why no gate was added: your own chosen remedy is unbuildable today.** Settlement is supposed to *require* a
verified collection event, and **`cod_collection_events` has no migration** — it is still a draft under
`_gate_f_pending/`, and the fifteen promoted GATE F migrations do not include it. With no table there is **no
event to require**, so a gate added now could only refuse the transition outright, which would stop a merchant
recording a genuine collection at all. **That is a worse product than the hole**, so "gate the door" is not a
smaller option than "build the table" — it is a wrong one until the table exists.

**What is needed — one decision covering both halves:**

- **Either** authorise `cod_collection_events` and the collection-recording surface, at which point this door
  gets a gate that *requires* an event and the pin is inverted in the same change; **or**
- **state that COD settlement stays unavailable**, in which case this door is a deliberate escape hatch and
  should say so in-source rather than being an omission a reader takes for an oversight.

Either way it changes **when a payment is considered received**, which your standing rules reserve, and it will
go through the independent financial reviewer before integration.

**Pinned, not left to drift.** `CodPaidAfterCreationTest` records the present behaviour behind two premises —
that the table really has no migration, and that the creation door really *does* carry the guard this one lacks,
so this is an **asymmetry** and not a uniform absence — plus a control that a non-COD order still passes the
same door, so a later gate that refuses every payment type reddens it instead of passing. Every message says
**invert, do not delete.**

**Recommendation.** Take the second option — ***"state that COD settlement stays unavailable"***, and make
this door say so in-source. **It is the most reversible option and it creates nothing new:** no table, no
migration, no new state, and no change to when any payment is considered received. It is also what your own
2026-10-24 decision already says, quoted verbatim in `App\Services\CodCollectionService`'s docblock — *"any
schema-dependent accounting functionality remains gated on GATE F"* — and re-verified 2026-12-02:
`cod_collection_events` has **no migration**, only
`database/migrations/_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft`, and `record()`
refuses while the table is absent. **Engineering recommends nothing on when cash is deemed collected**,
because deciding that is inventing collection policy; your 2026-10-24 words already define what makes an event
*verified* — collector type and id, amount, `collected_at`, evidence — and nothing engineering writes may
extend or narrow them. **What stays unbuilt, and the cost, which is the whole reason this is yours:** the hole
stays live. A merchant holding `Manage Order` moves a `cod`/`Unpaid` order to `Paid` in one request with no
collection event; `OrderObserver::updated()` reaches
`OrderFinancialService::markFinancialAsPaid()`; **the store wallet is credited** — so a merchant is credited
for cash nobody recorded collecting, for as long as this option stands. Saying so in-source does not close
that; it stops the next reader taking it for an oversight. A gate is **not** the cheaper half, on the entry's
own measurement: with no table *"a gate added now could only refuse the transition outright, which would stop
a merchant recording a genuine collection at all."* **The first option — authorising `cod_collection_events`
and the collection-recording surface — is the only thing that closes the wallet credit; it is a persistent
migration on a money path, so it is yours, and engineering will invert `CodPaidAfterCreationTest`'s pins in
the same change and send it to the independent financial reviewer.** `Blocks: RELEASE` — recorded as a
deliberate disagreement with the narrower reading: the gate is blocked from implementation too, but the
decisive fact is that COD cannot honestly be released while this door credits a wallet against your own
standing decision.

### J58 — `INV-006`: does enabling a pre-order imply permitting a backorder?

The write side is built. What is missing is a business rule nobody has stated: when a merchant enables
pre-orders on a product, does that by itself permit the stock to go negative through an ordinary sale, or are
the two separate permissions a merchant grants independently?

**Engineering will not choose this.** Either reading is defensible, they produce different merchant-visible
behaviour on the same screen, and a guess becomes the rule the moment a merchant relies on it.

**Recommendation.** Take the *"two separate permissions a merchant grants independently"* reading: enabling a
pre-order does **not** by itself permit stock to go negative through an ordinary sale. Grounded not in
preference but in the recovered plan's own words, which the sibling entry `J74` quotes and measures — §04-B's
`INV-004` is *«منع البيع فوق المتاح افتراضياً»*, prevent selling above available **by default**, and `INV-006`
is *«الطلب المسبق الاختياري والصريح»*, *optional and explicit* pre-order, i.e. the **exception** to it; an
exception that must be *explicit* reads as a second deliberate act rather than a side effect of the first. The
code already keeps the two switches apart (verified: the vendored module's per-store `enable_pre_order`, read
in `app/Models/Product.php`, and `stock_order_status` per product and per variant). **The consequence, with its
cost:** a merchant who enables pre-orders expecting backorders finds an ordinary sale still refused, which
reads as a bug until a screen explains it — so this reading owes one line of help text on both product forms
and a note for the Flutter form, which does not carry `stock_order_status` at all. **Either reading stays
defensible and the choice is yours**; this is the one the plan's own adjective supports, and the one that does
not let a marketing switch quietly authorise negative stock. `Blocks: IMPLEMENTATION` — `INV-006`'s coupling to
`INV-004` in either direction; the write side ships.

### J59 — `P2.5` density: 4,293 controls are below the 44px touch target, and 656 of them below WCAG's own 24px floor

Measured 2026-12-01 over the rendered merchant admin, with `APP_DEBUG` off and the debug bar excluded by ancestor.
**4,293 findings against the 44px floor you set, in 121 distinct control signatures.** Of those, **656 findings in
15 signatures are also under WCAG 2.5.8's 24×24 AA floor** — `input.select-row` at 152 findings across 11
surfaces, `a.ss-link` at 92 across 5.

**Nothing has been changed for it**, because raising them makes every merchant table taller. That is a decision
about what the product feels like to use all day, not an accessibility bug to be silently fixed: a merchant
working a hundred-row order list has a different interest in row height from a merchant tapping on a phone.

**What is needed:** a direction, with three options costed in
`PHASE-2.5-OPEN-OWNER-DECISIONS-2026-11-30.md` §8 — raise everything to 44, raise only the 656 that fail the
WCAG floor, or accept the current density with the measurement recorded. Any of the three is defensible; the
one thing engineering will not do is pick.

**Recommendation.** Take *"raise only the 656 that fail the WCAG floor"*, applying WCAG 2.5.8's own
line-height exception where it genuinely applies — which is option 2 of
`PHASE-2.5-OPEN-OWNER-DECISIONS-2026-11-30.md` §8: raise the checkboxes and dropdown toggles, leave the inline
links under the exception. Grounded in the measurement, re-verified 2026-12-02 against that document's §8:
**4293 findings in 121 signatures** against your 44px bar, **656 in 15 signatures** also under 24px, largest
`input.select-row` 152 across 11 surfaces and `a.ss-link` 92 across 5 — and the exception *"covers part of the
`a.ss-link` population and none of the checkboxes"*, so the 656 are not one homogeneous set. **The
consequence, with its cost, in both directions:** fifteen signatures change, the row-selection column grows on
11 surfaces and merchant tables get taller — *"fewer orders per screen on the busiest surfaces in the
product"* — while **3,637 findings stay below the 44px floor you yourself set** in the 2026-11-30 batch-six
approvals, so this option is also a decision to accept your own figure as unmet at scale, and only you can
take that. *(One reading correction, 2026-12-02, recorded rather than edited in above: this entry paraphrases
the options as "raise everything to 44 / raise only the 656 / accept the current density", while §8's option 1
is narrower — raise the fifteen under-24px signatures — and its option 2 narrower still. The paraphrase is not
a fourth option; §8 is where each is costed.)* `Blocks: RELEASE` — recorded as a deliberate disagreement with
the sibling entry `J131`, which reads *"Nothing is blocked"* for thirteen controls on one screen: thirteen
controls are an exception a record can carry, 4,293 across 121 signatures is the bar itself, and a Phase 2.5
acceptance cannot record the merchant admin as meeting your 44px floor while they stand.

### J60 — `PlanController`: the reserved 53-file decrypt set contains a cheap half that cannot currently be approved

The standing escalation covers 53 files whose `Crypt::decrypt` over caller input sits outside any `try`, so a
malformed id answers HTTP 500. It is framed as *"a payment-path change at 53 files, 47 of them the identical
gateway-callback head"* — and that framing is why it has not moved: it offers only an all-or-nothing approval
on a payment path.

**Measured 2026-12-01, the set is not uniform.** `PlanController::planTrial()` is **not a gateway callback** —
it is the merchant's own free-trial door, reached from the panel. Converting its 500 into the `'Plan not
found.'` refusal the same controller already returns **moves no money and changes no payment behaviour.**
`planPrepareAmount()`, beside it, computes a coupon price and is genuinely a money path.

**What is needed:** permission to fix the panel-door subset separately from the gateway-callback subset. The
cheap half is a crash becoming an existing refusal; the expensive half stays reserved and reviewed. Nothing has
been changed, because the set is reserved as a whole and no lane may narrow your reservation on its own.

**Recommendation.** Grant it: *"permission to fix the panel-door subset separately from the gateway-callback
subset."* Grounded in the entry's measurement and re-verified 2026-12-02 —
`PlanController::planTrial()` decrypts caller input at `PlanController.php:697` and is *"not a gateway callback
… the merchant's own free-trial door, reached from the panel"*, so converting its 500 into the `'Plan not
found.'` refusal the same controller already returns *"moves no money and changes no payment behaviour"*;
`planPrepareAmount()` decrypts at `:578`, computes a coupon price, and stays reserved with the 47 callback
heads. **The consequence, with its cost:** your 53-file reservation stops being one block, so somebody must
keep the split honest — the narrowing has to be enumerated **by handler, in the escalation itself**, not left
to a lane's judgement, or the next slice argues that a money path is "basically a panel door"; that is the real
price of splitting a reservation and it is paid in governance rather than code. **Declining costs little:** a
malformed id answering HTTP 500 on the panel door is a crash rather than a leak, so nothing here is urgent;
what the fix buys is a merchant seeing a refusal instead of an error page. `Blocks: IMPLEMENTATION` — the cheap
half, which no lane may narrow on its own; the expensive half stays reserved either way.

### J61 — `PRD-002`: what are the business types?

Confirmed unrecoverable, and **checked rather than assumed**: three rows today rested on a "cannot be
recovered" claim that the 2026-11-16 plan recovery had falsified, so this one was re-tested against the
recovered plan. It holds. §04-A states the requirement — *«خصائص وقوالب حسب نوع النشاط»*, properties and
templates by business type — and **nowhere enumerates the types**.

**What is needed:** the list. It is a product-catalogue decision, and no enumeration can be inferred from the
code without inventing the product's market segmentation.

**Recommendation.** **Engineering recommends no list, because enumerating the business types would invent the
product's market segmentation** — which merchants the platform is for is a commercial decision, and §04-A
*«خصائص وقوالب حسب نوع النشاط»* (re-verified verbatim 2026-12-02 at
`docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md:241` and `…-WITH-AMENDMENTS.md:255`) states the
requirement and *"nowhere enumerates the types."* **The smallest safe interim posture, and it has your own
precedent:** build the mechanism against an **empty, owner-supplied allowlist** — exactly the shape you
approved for `J31`'s `kyc.document_kinds`, where an empty cell refuses rather than invents. Until a type is
listed, no business-type chooser renders and no template is offered, which is honest rather than broken, and
the day your list arrives it is wired with no schema change. **What stays unbuilt, and the cost:** `PRD-002`
ships inert, so a merchant onboarding today picks no business type and gets the generic product form; and the
properties-and-templates half cannot even be designed, because a template is a template *of* something.
**The list remains yours.** `Blocks: IMPLEMENTATION` — `PRD-002` entirely; the empty-allowlist mechanism is the
only part engineering can take without you.

### J62 — `PRD-005`: what does a "flexible" bundle mean, and how is one priced?

The fixed half of bundle pricing exists. The flexible half is reserved because **bundle pricing changes what a
customer is charged**, which your standing rules put with you, and because "flexible" admits several pricing
rules (sum of components, a discount on the sum, a fixed bundle price, or the cheapest-component rule) that
produce different totals on the same basket.

**Recommendation.** **Engineering recommends none of the four pricing rules, because choosing one would
invent what a customer is charged** — the entry names them and the reason itself: *"sum of components, a
discount on the sum, a fixed bundle price, or the cheapest-component rule"* produce *"different totals on the
same basket"*, and bundle pricing sits in your reserved set. **The smallest safe interim posture is what ships:
keep the fixed half only and build nothing flexible.** Re-verified 2026-12-02 against `PRD-005`'s traceability
row: `bundle_products` carries a parent `product_id` and a JSON member list and **no per-member quantity and no
price of any kind**, so there is no half-built pricing path left running and no partial rule a merchant could
come to rely on. **What stays unbuilt, and the cost:** `PRD-005` stays PARTIALLY IMPLEMENTED; a merchant cannot
offer a mix-and-match bundle at all; and *complementary products* — the third clause of the same requirement —
were never located, so the row is further from complete than "the flexible half" suggests. **Whether a merchant
chooses the rule per bundle is part of the same decision and is also yours.** `Blocks: IMPLEMENTATION` — the
flexible half, and `PRICE-003` with it; the fixed half ships behind its two ownership guards.

*(Placed here rather than after the "What is needed" paragraph below because this lane's permitted edit range
ends at that paragraph's first line; the recommendation answers the question the paragraph restates.)*

**What is needed:** which rule, and whether a merchant chooses per bundle. Nothing is built; a guess becomes
the rule the moment a merchant prices a bundle with it.

### J63 — `GAP-402`: should a payment gateway's own error text reach the shopper's browser?

Both Paymera error paths do `redirect()->back()->with('error', 'Paymera Error: ' . $e->getMessage())`,
where the exception text is **gateway-authored and of unknown content** — a gateway echoing an invalid
field back would echo the merchant's `terminalId`. The same text also goes to the log, and **the log is
the lesser half**: a log is read by the operator, a flash message is read by the payer.

**Bounded rather than guessed.** `Http::post()` is called **without** `->throw()`, so a
`RequestException` and its embedded response body are *not* raised here, and a `ConnectionException`
carries only the URL. So the exposure is whatever the gateway puts in its own `ErrorMessage` field,
which cannot be established from this repository — it needs gateway documentation or a sandbox
credential, the same blocker `P01-D4` already carries.

**Nothing was changed.** This is a payer-visible change on a payment path, which your standing rules
reserve, and the log half cannot be redacted without knowing what the gateway sends — while deleting
it would destroy the only diagnostic a failed Paymera payment leaves.

**What is needed:** should a payer see a gateway's own words at all, or a generic refusal plus a
reference the merchant can quote to support? The log half follows from whichever you choose.

**Recommendation (added 2026-12-02).** Take *"a generic refusal plus a reference the merchant can
quote to support"*, and keep the gateway's own words in the log. The entry's own bound is the
argument: `Http::post()` is called without `->throw()`, so the only text that can reach a payer is
whatever the gateway writes into its own `ErrorMessage` field — re-measured 2026-12-02, both arms
still build the flash as `'Paymera Error: ' . $e->getMessage()` over exactly that field, and its
content cannot be established from this repository, so the exposure can be bounded but not read. A
payer-visible string of unknown content on a payment path is the one case where "unknown" should
resolve to "do not print it". **Cost, and it is real:** the payer loses whatever genuine diagnostic
the gateway's words carried, so a shopper whose card was refused for a reason they could have acted
on now sees a message that tells them nothing, and some will retry a payment that cannot succeed;
support contact rises, and each contact is only useful if the reference is a value the merchant can
actually find in the log. The log half then keeps text of unknown sensitivity — that residual is
**accepted** by this choice rather than closed by it, and it is the right half to accept, because a
log is read by the operator and deleting it destroys the only diagnostic a failed Paymera payment
leaves. `Blocks: IMPLEMENTATION` — `GAP-402`'s remediation cannot be written either way round until
this is answered, and engineering has changed nothing.

### J64 — the dev fixture's safety guard, and two fixture values that distort every measurement

Three related items about the **development fixture**, none of them product behaviour, all of which
change what this project can measure about itself.

**(a) `DevFixtureDatabaseGuard` refuses MySQL by design, and that now blocks a requirement.**
`P05-17` needs its merchant fixture on MySQL, because the three report-chart handlers use MySQL-only
SQL (proved by execution: all three render on MySQL and all three raise `no such function: MONTH` on
SQLite with the same schema). `database/seed-p2dev.php` cannot target MySQL: the guard requires
*"sqlite AND a known dev fixture filename"*, **and that guard exists because the development fixture
was once emptied** — its docblock carries the values measured from inside the destroying run.

So the blocker is **widening a safety control written after real data loss**, which is why no lane
took it. The recommendation, which I endorse but have not acted on: teach the seeder a MySQL path
gated by the **`verify`-name convention** that eighteen `tests/Support/Security/bin/` scripts already
use and the guard has no notion of. That convention *is* this project's existing answer to "this
database is a throwaway", and the guard not knowing it is arguably the actual gap. Two other options
are costed in the evidence directory.

**(b) The dev fixture merchant does not hold `Show Customer`** — measured, 0 rows, while
`Manage Customer` has 1. Every control inventory therefore reports a **working permission gate** as a
capability loss, and each one has to carry the footnote. Either grant it, or the footnote repeats
forever.

**(c) Four modules are not activated** (FlashSale, Testimonial, Tag, FAQ), so four premium surfaces
cannot be captured and have no pixel before-and-after.

**(b) and (c) are each one command.** I first held both on the stated ground that the fixture is
shared between worktrees — **and that reasoning was wrong, corrected 2026-12-01 by resolving the
link rather than repeating the claim.** `prem-before/database/p2dev.sqlite` symlinks to
`prem/database/p2dev.sqlite`, i.e. **within one lane's own pair of worktrees**, not to a
repository-wide file; every other worktree holds an independent copy (measured at 2.0 MB, 2.0 MB,
3.5 MB and 2.0 MB, all different). So granting the permission does **not** move what other lanes
measure. What it does move is the comparison *inside* that one lane's before-and-after pair, which is
a smaller and more manageable thing.

They are still your call rather than a chore, because **every future inventory inherits whichever
answer you give** and the footnote otherwise repeats forever. But the obstacle I described does not
exist, and a decision held for a wrong reason is worse than one held for a stated one.

**(d) A FOURTH ITEM, FOUND WHILE CHECKING THE ABOVE, AND IT IS A LIVE HAZARD RATHER THAN A DECISION.**
`/home/user/syriastore98/database/p2dev.sqlite` — the **main checkout's** dev fixture — is **0 bytes,
0 tables.** It is gitignored, so `git status` reports nothing and it *looks present*. Any harness run
from the main checkout gets a database that opens successfully and contains nothing, which is the
exact shape of a test passing for the wrong reason. The lane that found it rebuilt one in its own
worktree from the canonical recipe rather than touching the shared one. **No decision is needed —
engineering will rebuild it — but it is recorded here because the fixture's own guard exists for the
same reason: this file has been destroyed before, and that is why `DevFixtureDatabaseGuard` in (a)
was written.**

### J65 — Flutter: should the Cupertino switches become `Switch.adaptive`?

Three switches on merchant-facing sheets are 39dp, below both platform minimums. They have been fixed
by giving each a `kMinInteractiveDimension` hit area **without changing the painted control**, which
is the conservative repair.

`Switch.adaptive` would fix the size natively and the customer sheet already uses one, passing at
60×48. It was **deliberately not done**: the coupon switches carry hand-tuned `activeColor`,
`thumbColor` and `trackColor`, `switch_active_track_contrast_test.dart` exists to pin that work, and
converting them is a **visual change to a merchant-facing control**.

**What is needed:** whether you want visual consistency across these switches. If yes, it is a small
change with a contrast re-measurement attached; if no, the hit-area repair stands and the paint stays
as somebody deliberately set it. **Engineering will not take a design decision by default**, which is
the same posture as the storefront brand colour in `J52`.

**Recommendation (added 2026-12-02).** Decline the conversion: *"the hit-area repair stands and the
paint stays as somebody deliberately set it."* The measured defect — three switches at 39dp, below
both platform minimums — is already closed by `kMinInteractiveDimension` without touching the
painted control, so `Switch.adaptive` would buy appearance rather than accessibility, and it would
discard work that `switch_active_track_contrast_test.dart` exists to pin. **Cost:** the merchant
coupon sheets keep Cupertino switches while the customer sheet already renders a `Switch.adaptive`
at 60×48, so the app ships two switch appearances on merchant-facing surfaces indefinitely, and the
next UI review will raise it again — as an inconsistency finding rather than an accessibility one,
which is a weaker reason to act and therefore a cost that recurs rather than resolves. If you want
consistency later it stays a small change, but it carries a contrast re-measurement of the three
hand-tuned colours, so deferring it does not make it free. `Blocks: NOTHING` — the accessibility
repair shipped; this is a design preference only.

### J66 — the cross-repo contract gate needs a credential, and the cheap alternative is measurably wrong

The Laravel repository publishes a **verbatim copy** of a block the Flutter repository owns: the
response keys a shipped client reads, so dropping one blanks a tile on an installed phone **with every
test in both repositories green**. The copy's own `_staleness_direction` field says **UNSAFE**, because
nothing in the Laravel repository can detect that it has gone out of date. The sibling endpoint
manifest went stale by three endpoints in exactly that way.

**Measured, not assumed:** `secrets.GITHUB_TOKEN` is scoped to the repository running the workflow,
and `ci.yml` declares `contents: read`. Across all three workflows there are **11 checkouts and zero
with a `repository:`** — so there is no second-repo pattern to follow. Reaching the sibling needs a
fine-grained PAT, a GitHub App installation token or a deploy key, stored here as a secret. **The
reverse direction has the identical constraint**, measured in the Flutter repository's own `ci.yml`.
One thing that could not be measured: whether a suitable secret is *already* configured, since
repository secrets are not readable from a checkout.

**AND THE CHEAP OPTION I SUGGESTED IS REFUTED BY MEASUREMENT.** I floated failing on *age* or on the
recorded source commit. The copy is **identical to its source right now** — compared entry by entry —
while the recorded `_source_commit` is **behind the sibling's actual HEAD**. So that check would be
**red today on perfectly correct content**, and red again on every unrelated Flutter commit. A gate
red for reasons nobody can act on is one this project has watched get switched off.

| option | credential | what it fails to catch |
|---|---|---|
| **A** Laravel CI checks out the sibling | yes | nothing in scope |
| **B** Flutter CI asserts the Laravel copy | yes, granted the other way | nothing extra, and it fails on the PR where somebody can still fix it |
| **C** publish to a third location | depends | adds a third copy that can itself go stale; a public one would disclose the admin API's read surface |
| **D** a `bin/` script run where both checkouts exist | **no** | drift at the moment a PR opens — somebody must run it |
| **E** age or commit pointer | no | the case that matters, and it is red today on correct content |

**What is needed:** whether to grant a cross-repository credential, and in which direction.
**Engineering's recommendation is B**, because the obligation belongs where the authority is; **D** if
no credential is granted, which is strictly better than the comment that guards it today and costs
about two hours; **C should not be built.** Nothing has been built, because building the preferred
option would pre-empt the decision.

The check itself must compare the `response_keys_read` **block alone** — not the whole file, whose
`_generated_at` and `_source_commit` change on every regeneration, which would be red every run and
ignored within a week.

### J67 — `P01-D2` / `GAP-407`: a part-payment settled online leaves a "needs follow-up" note the merchant cannot clear

**ONE QUESTION, MEASURED, AND DELIBERATELY NOT DECIDED BY ENGINEERING.** Raised 2026-12-01 by the
**third** independent financial review of the gateway replay claim. *(The id `J67` was allocated by
the integration coordinator; `J63`–`J66` belong to other lanes in flight, so there is no missing
text here.)*

---

**WHAT A SHOPPER DOES.** They owe a balance on an order they already placed — a part payment — and
they pay it online. The gateway sends them back to the site, the balance is marked settled, and
they are done. **No new order is created, because there is no new order: they are finishing an old
one.**

**WHAT THE MERCHANT NOW SEES, since the replay protection shipped.** The platform records every
payment that comes back from a gateway, so the same payment cannot be counted twice. It then ties
that record to the order it paid for. A part payment has no new order to tie it to, so the record
stays untied — and an untied payment is what the platform shows the merchant as **"needs follow-up"**
on their finance screen.

So every online part payment now adds a note to that list. **The merchant has no way to tick it
off**, because by your earlier decision **D-29.4** the platform may not mark a payment settled on
its own — that was deliberate, to stop the system declaring money received without proof.

Measured on a real part payment: the balance **was** settled, no order was written, and the
follow-up list went from **0 to 1**. Before the replay protection it stayed at 0, because nothing
was being recorded at all.

---

**WHY ENGINEERING HAS NOT CHOSEN.** The three ways out are all decisions rather than fixes:

| | what it would mean |
|---|---|
| **Leave it** | Every online part payment needs a merchant to look at it. That may be RIGHT — the money arrived from an unverified return, against a balance, with no order — but it is a new routine task for the merchant, on every part payment. |
| **Tie it to the original order** | Tidy, and it would say the payment produced that order, which it did not. The record would be wrong in a ledger. |
| **Let the platform tick it off** | Needs the platform to mark a payment settled by itself — the one thing **D-29.4** forbids, and the absence of that ability is asserted in the test suite by name. |

**What is being asked:** should an online part payment appear on the merchant's follow-up list?

**Recommendation (added 2026-12-02 by the integrator, for the reason given in `J49`).**
**Leave it — the entry's first option.** It is the only one of the three that writes nothing untrue:
tying the payment to the original order *"would say the payment produced that order, which it did
not"*, and letting the platform tick it off is the single thing `D-29.4` forbids, with its absence
asserted. A follow-up list that is occasionally longer than necessary costs a merchant attention; a
ledger that records a payment as having produced an order it did not costs them the ability to
reconcile at all, and that is not recoverable by looking harder.

**Cost, stated:** every online part payment adds an item a person must clear by hand, and that list
grows with payment volume rather than with the number of problems — so on a busy store the signal
this screen exists to carry gets quieter over time. That is a real cost of the recommendation and
not a detail.

**One thing engineering CAN do under this answer, and it is mine rather than the entry's — offered,
not assumed.** The note's wording is not part of `D-29.4`. Today an online part payment joins a list
headed *"needs follow-up"*, which tells the merchant there may be a problem when there is not one;
the same row could say *"part payment settled online — no order to attach"*. That changes a label,
not a ledger: nothing is marked settled by the platform, nothing is tied to an order, and the item
still waits for a person. Say the word and it is a small slice; it is listed here rather than built
because it changes what a merchant reads on a finance screen.

**Blocks: NOTHING.** The balance settles correctly today; what is at issue is one line on a list.

---

**ANSWERED 2026-12-06 BY THE MONEY LANE, UNDER ITS DELEGATED DECISION AUTHORITY — AND NOT WITH ANY
OF THE THREE OPTIONS ABOVE, INCLUDING THE INTEGRATOR'S RECOMMENDATION.** Recorded here rather than
in an "already decided" section, because the owner has not answered and this is engineering
deciding, not the owner: the directive this lane works under grants decision authority over
business-rule defaults and instructs it not to leave an approved behaviour unbuilt on a pending
question. **The answer to the question as asked — *should an online part payment appear on the
merchant's follow-up list?* — is NO.**

**THE FOURTH OPTION, which the table above does not contain.** The platform does not *tick the item
off*; it *records why there is nothing to chase*. The same code that settles the balance, in the
same request, from the gateway's own return, marks the payment record **"settled a balance on an
order that already existed"** — and **leaves the order link EMPTY**, so the record still says, truly,
that no order came of this payment. The follow-up list then skips it for the same reason it already
skips a payment the gateway refused: there is nothing for a person to do.

**WHY THIS IS NOT THE THING `D-29.4` FORBIDS.** That decision forbids the platform declaring money
received without proof, releasing or restoring stock on a guess, and releasing the replay claim
unsafely. None of the three happens here. No payment status changes, no stock moves, no claim is
released, and — the point — **nobody attests to anything**: this is not a merchant saying "I
received it", it is the server writing down what the server has just done. The ability `D-29.4`
reserves, a way for a person to mark a payment settled, **still does not exist**, and the test that
asserts its absence by name still passes.

**WHY IT BEATS THE RECOMMENDATION ON THE RECOMMENDATION'S OWN TEST.** *"Leave it"* was recommended
because it is *"the only one of the three that writes nothing untrue"*. This writes nothing untrue
either — the order link stays empty, which is the exact falsehood option 2 would have introduced —
**and** it avoids the cost the recommendation states about itself: *"the signal this screen exists
to carry gets quieter over time"*. A list that grows with payment volume rather than with the
number of problems stops being read, and then it is not protecting anything. Getting both halves is
why this was built rather than deferred.

**CHEAPLY REVERSIBLE, WHICH IS PART OF THE ARGUMENT FOR DECIDING NOW.** If the owner prefers option
(a), removing one call from each settle branch restores today's behaviour exactly, and the test that
asserts the new behaviour says to invert rather than delete it — the same instrument this entry's
own pin used. Nothing in the database has to be migrated or undone: the payment records are
unchanged apart from one state value.

**ALSO DONE, from the "one thing engineering CAN do" paragraph above:** nothing. That offer was to
re-word the follow-up row for an item that would still be listed. Under this answer the item is not
listed at all, so there is no label to soften — and a row that says *"part payment settled online —
no order to attach"* while still demanding a person's attention is the cost of option (a) with a
politer voice.

**Measured:** `PartialPaymentCaptureQueueTest` — 11 cases, the inverted pin plus the discriminating
negative (**a REFUSED settlement still leaves the row on the list**, because then money may have
arrived with nothing recorded against it, which is what the list is for), the three refusals the
writer makes (a payment already linked to an order, one the gateway refused, one in another store),
the cross-store guard driven directly, and a source census over `app/` asserting that **every**
settle branch reconciles its payment so a ninth handler cannot re-open this silently. Four
mutations driven, four caught.


If yes, nothing changes and the answer is recorded. If no, the third option is what it takes, and
that is an exception to D-29.4 that only you can grant.

---

**The behaviour WAS PINNED while this was open**, by a case then named
`test_pin_a_settled_partial_payment_leaves_an_unclearable_queue_row` — written apart from its class
here because it no longer exists under that name, and a citation of a method that does not exist is
refused by `CitedTestMethodsExistTest`, rightly. It was INVERTED rather than deleted when the answer
below was taken, which is what its own failure message asked for; the live case is
`PartialPaymentCaptureQueueTest::test_a_settled_partial_payment_no_longer_leaves_an_unclearable_queue_row`,
and the discriminating negative beside it is
`PartialPaymentCaptureQueueTest::test_a_refused_settlement_leaves_the_capture_in_the_queue`. So
answering this entry either way is still a visible, tested change, in both directions. Full
measurement: `GAP-407` (renumbered from `GAP-403` at integration; another lane had already taken that id).

### J68 — `StorePolicy::administerIdentity` locks the platform operator out of the door it exists for

**THIS IS CURRENTLY TWO RED TESTS IN THE BLOCKING FEATURE GATE, AND I AM NOT DECLARING THEM AS ACCEPTED
OUTCOMES WHILE THEY WAIT.** They are two sides of one defect with a known introducing commit, which is the
opposite of a case for declaring. The gate stays red until this is answered.

**The defect.** `8d273d9f5`, implementing **your decision `P2.5-K-04`**, replaced an operator-identity guard
with `StorePolicy::administerIdentity()`, which asks `isAbleTo('Edit User')` **first** and
`type == 'super admin'` second. `isAbleTo()` alone **refuses the platform operator** — that is `CLAUDE.md`
§1's ordering rule, and the reason it exists.

**It is worse than a test failure.** The operator's role receives `Edit User` only from
`Utility::addNewData()` on login, and only if a role literally named `super admin` exists — a condition that
method's own null guard records as false on some databases. **On any database without that role row,
`edit()` and `update()` are refused for everyone, permanently, and the door is dead.** `PUT /stores/{id}`
is a `Route::resource` whose whole gate is this policy, and the method's own docblock calls email rewriting
an account-takeover primitive.

**The obvious middle fix was measured and is wrong, which is the useful part.** Making the permission
conditional on its row existing fixes one test and leaves the other red, because a second test file grants
`Edit User` to the **merchant** through a `firstOrCreate` — so the row exists there and the operator is
refused again. **A gate whose answer depends on whether an unrelated principal happens to hold a permission
is not a gate.** It was measured, then reverted; the policy is byte-identical.

**Two options, both of which change what a principal may do, which is why they are yours:**

| | what it does | what it costs |
|---|---|---|
| **(a)** operator-identity only, restoring the prior rule | admits operators who lack `Edit User`; refuses every non-operator exactly as today | drops a conjunct **your decision asked for** — its diagnosis was *"identity change with no permission, no policy and no audit basis"* |
| **(b)** grant the operator `Edit User` in both fixtures | changes **no** production behaviour | parks the deployment hazard, and makes the operator case assert the weaker claim *"an operator **with** `Edit User` can administer a store"* |

**Engineering's reading is (a)**, and the argument is worth your attention because it says the conjunct cannot
do what it was added for: on an **operator-only** door, `type == 'super admin'` is the second conjunct, so no
non-operator can pass either way — which makes the permission **dead code in the admitting direction and a
lockout in the refusing one.** Your decision asked for a permission *and a policy*; under (a) the policy and
the audit basis both remain.

**A third option was considered and rejected** rather than offered: operator-first *then* permission, which is
`CLAUDE.md`'s literal template. On a **cross-tenant identity** door that would admit merchant staff, which is
worse than either option above.

**What constrains any fix** (passing cases that must stay passing): permissionless staff cannot rewrite a
store; an operator spelling that MySQL would accept is still refused here, so the policy's exact `==` is
deliberate; and the operator can still open the edit form. Note also that `update()` has **three** returns of
`Permission denied.` — the gate, a missing store and a missing user — so neither a status code nor the flash
string identifies which branch answered.

**STATE OF PLAY RE-MEASURED 2026-12-02, AND THE PREMISE ABOVE HAS MOVED. The paragraphs above are
left exactly as written, because they are why the question was asked.** Three things, each read out
of the tree at this head rather than argued. (1) **The lockout was REFUTED on 2026-12-01**, in
commit `992a59c56`, by two lanes independently: `PermissionTableSeeder` calls
`Utility::addNewData()`, which grants the role named `super admin` 29 permissions including
`Edit User`, so on a seeded database `isAbleTo('Edit User')` is TRUE and `administerIdentity()` is
TRUE — measured on a throwaway MariaDB 10.11 by
`tests/Support/Security/bin/verify-operator-edit-user-grant-on-mysql.php`, **21 checks, 0
failures**, creating and dropping its own database. (2) **The fixture was the defect, not the
policy.** `makePlatformAdmin()` builds a `users` row with no role at all, a state a seeded database
never produces; both fixtures now CALL `addNewData()` rather than copying its list
(`SecurityTestCase::grantOperatorGlobalRole()` and the local `operatorAsProductionProvisionsOne()`,
used at the operator case in `StoreAdministrationAuthorizationTest`), mutation-proved five ways by
`tests/Support/bin/mutate-store-identity-operator-fixture.py`. **`StorePolicy` is still
byte-identical** — nothing was reordered and nothing was seeded. (3) `.github/known-test-outcomes.json`
declares **zero** expected failures and the gate asserts that set in both directions, so neither
case can be red at this head without the required job failing. No suite was run for this note; it
is a reading of the tree and of that commit.

**Recommendation (added 2026-12-02).** Option **(b)**, *"grant the operator `Edit User` in both
fixtures"* — which is what has already landed, so what is asked of you is a **ratification** rather
than a build. Beyond the refutation above, option (a) is refused in terms by one of your own
instructions this entry does not quote: `StorePolicy`'s class docblock carries your decision of
2026-11-10 verbatim — *"Do not grant operators unrestricted user-editing privileges. Preserve
least-privilege authorization. Use existing explicit roles and permissions. Do not reorder the
policy merely to bypass a permission denial."* — and (a) does more than reorder, it **deletes** the
permission conjunct, which is the half of `P2.5-K-04` that distinguishes *"a permission and a
policy"* from the bare string comparison the door shipped with. **Cost, and this answer does not
close it:** (b) leaves the deployment hazard the entry names. On a database where no role named
`super admin` exists and is assigned, neither limb can be satisfied and the identity door is dead
for everyone. The production dump records user 1 holding that role with `Edit User` among its 75
permissions (`PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md` §6.4), so the hazard is a **provisioning
precondition** rather than a live outage — and it belongs on the release checklist as a pre-deploy
read (*does the `super admin` role row exist and carry `Edit User`*), not as something answered
here. (b) also means the operator case asserts the weaker claim *"an operator **with** `Edit User`
can administer a store"*, which is now the true claim about a seeded install rather than a weakened
one. `Blocks: NOTHING` — **and that is a correction to this entry's own opening**, which classified
it as two red tests in the blocking Feature gate: true when written, not true at this head, for the
dated reasons above.

### J69 — should CI run the browser contrast harness, now that its cost is measured rather than guessed?

**The decision has been recorded as yours twice already, in `ci.yml` itself**, and this is the first time it
comes with numbers instead of an estimate. The workflow says of the sibling tool: *"**THE BROWSER HALF IS
DELIBERATELY NOT HERE.** `browser-checks.cjs` … needs Playwright, Chromium and eight rendered fixtures.
**Adding that to every run is a dependency and a runtime decision for the owner**, not something to slip into
a security sprint"* — and of capture regeneration, *"with a browser and a served application, is a separate
decision — recorded here rather than hidden behind a flag."* The Pillow question in the same file shows this
pattern resolving rather than accumulating: deferred, then *"THE OWNER MADE IT on 2026-11-11."*

**What is being asked for:** a pinned `playwright` devDependency and a node step in CI. There is currently
**no node, npm, npx, `setup-node` or browser step anywhere in `ci.yml`** — measured, zero occurrences — so
this is a new dependency and new per-run egress, not a tweak to an existing step.

**The cost, measured in this container rather than estimated:**

| step | measured |
|---|---|
| `migrate --force` (sqlite) | 72 s |
| `seed-p2dev.php` | 28 s |
| module enable / operator role | 1 s / 2 s |
| `artisan serve` start | ~5 s |
| the harness, 37 surfaces × 4 combinations = **148 cells** | **332 s** |
| **total** | **≈ 7.3 min** |

Against CI's existing ~37 minutes of test time that is **about +20%, not a doubling** — which is the figure
that makes this answerable. **This figure was +16% / 238 s until 2026-12-01 and rose when the harness was
made deterministic:** the fixed sleep it replaced was *cheaper and wrong*, and +94 s is the price of waiting
on evidence rather than on a clock. Stated rather than quietly resubmitted, because a cost figure that only
ever falls is a cost figure somebody is managing. `npm i` and any browser download on a GitHub runner **cannot be measured from
here** and are the only unknown left in that column.

**The 392 MB browser download is probably avoidable, and this was measured too.** The harness calls
`chromium.launch()`, which uses Playwright's own build (392 MB on disk). But `ubuntu-latest` ships Chrome, and
Playwright 1.63.0 drives it: with `channel: 'chrome'` against Chrome for Testing 158, the full surface list
produced **147 of 148 cells byte-identical**. That reduces the ask to `npm i playwright@1.63.0`. The one-line
option was added to take the measurement and then **reverted**, so the instrument other lanes share is
byte-identical — it belongs with this decision rather than ahead of it.

**Two things that are NOT part of this decision, so that it is not larger than it looks.** The fixture needs
no decision at all: `DevFixtureDatabaseGuard::ALLOWED_FIXTURES` is `['p2dev.sqlite']` and the connection must
be `sqlite`, so SQLite is not merely sufficient but the **only permitted** target — `J64(a)`'s MySQL question
is not on this path. The fixture was **destroyed and cold-rebuilt** from the documented recipe to establish
that, after which the harness measured 12 of 12 cells with 0 premise failures. And the surface list is already
guarded by `OperatorContrastSurfaceCensusTest`.

**THE HOLD IS LIFTED AS OF 2026-12-01 — BOTH DEFECTS FOUND WHILE SCOPING THIS ARE CLOSED, AND THE QUESTION IS
NOW GENUINELY YOURS.** What follows is kept because it is why the question waited, and because the second
defect was not the one being looked for.

**Defect 1, the one that caused the hold.** One surface, `/setting`, is **non-deterministic**: three
runs on the *same* engine measured 15 controls twice and **13** the third time. The cause is a fixed-sleep
race, not a wrong page — `setting/index.blade.php` carries 8 `ajax`/`.load(`/`setTimeout` sites, and the
harness navigates `waitUntil: 'domcontentloaded'` (which waits for no ajax at all) and then sleeps a fixed
900 ms; `networkidle` is never used. **The verdict is stable at 0 findings in every run; the COVERAGE is not.**
A run can silently examine two fewer controls and still print PASS — *passed having measured less,
undetectably*, which is one step milder than the `measured 0 of 0 printed PASS` hole and the same family.

A gate whose coverage varies run to run is a gate somebody eventually switches off, so the fix came first.
**It is done, and it was not done by lengthening the sleep** — which would have made the symptom rarer and the
measurement no sounder. Both fixed sleeps are gone; a settler now waits until a signature of the population
the scan will walk has been **identical four times running** (600 ms of quiet against the old flat 900 ms),
with a 12 s deadline, and a page still moving at the deadline is a **premise failure whose cell is not
measured** rather than a cell measured and hoped over. All 148 readings are **byte-identical** to the pre-fix
baseline, so nothing was re-measured into a different answer: only the determinism changed.

**And five green runs were explicitly refused as proof**, because the old code also agreed with itself twice
before it disagreed. The proof is a page that *will not* settle: a self-contained verifier drives the
harness's own exported settler against `data:` URLs it builds, so it cannot be made green by the fixture or by
anything the application renders — 6 of 6, including a page growing for ~2,000 ms (deliberately longer than
the 900 ms it replaced) which settles on the **final** count, and an endless page refused **by the deadline**
at 12,135 ms with the moving signature attached as evidence.

**Defect 2 was not the one being looked for, and it is the reason this write-up changed twice.** While adding
the vacuity premise you would need for a CI job, the lane found that the run's failure total omitted
**reachability** failures: a surface that stopped being reachable — an HTTP status, or a `redirect()->back()`
landing on the previous screen, the failure this harness documents most carefully — printed a warning and the
run still exited **0**. Measured in both directions on a copy with one unreachable surface: pre-fix
`measured 1 of 2` → **exit 0**; post-fix → **exit 1**. One assertion now closes that, the `measured 0 of 0`
hole and every future early-`continue` at once: measured cells must **equal** surfaces × combinations, not
merely reach a floor, because a `>=` lets a surface drop out quietly.

**What the instrument still cannot see, stated so that a yes to this question is not read as more than it
is.** It proves the DOM stopped changing, **not that it stopped at the right content** — a screen that
silently renders an empty table settles perfectly. And the settler's signature tracks the scan's population
through four selectors plus text length; **nothing asserts that correspondence**, so extending the scan to
count something orthogonal would leave the signature still while the new population moved. The lane named
that as the weakest joint in its own fix rather than leaving it to be found.

**AND WHAT THIS DECISION BUYS IS NARROWER THAN IT WAS WHEN THE QUESTION WAS WRITTEN — stated because a lane pointed it out against its own work.** A roster ratchet landed on 2026-12-01 that moves *"is every verification harness registered"* into the **blocking Unit suite**, which needs no MySQL and no browser. So if you decline a browser or MySQL service in CI, the **completeness** half is still guarded; what stays unguarded is only whether the harnesses **pass**. That is a materially smaller gap than the question implied, and it should be weighed against the +20%: you are buying "somebody ran them and they were green", not "they exist and are wired".

**AND A SECOND NARROWING, FROM THE 2026-12-01 RUN — THE ARGUMENT FOR A CI JOB IS NOW STRONGER ON ONE POINT
AND WEAKER ON ANOTHER, SO BOTH ARE STATED.** Stronger: a run on that date found **two failures nothing else
could have found**, and one of them appears and disappears with the CALENDAR. `verify-ana005-sales-collection-on-mysql`
seeds its clamp scenario relative to `startOfMonth()`, so on the first of a month both anchors leave the
window and four money assertions fail against CORRECT behaviour — 22 checks / 4 failed on 2026-12-01 against
22 / 0 on 2026-11-30, same commit, same server. A harness run only when somebody remembers is run on
whichever date they remembered, and a date-dependent one is then either a false alarm or a silent pass.
(The fixture is fixed; the general point survives it.) Weaker: the same run showed that **four harnesses had
been registered and were asserting nothing at all** — they could not reach a server that was running,
because MariaDB's `root` authenticates over a unix socket and they only tried TCP. A CI job would have run
those four every time and reported them green-ish for as long as the defect lasted, because the runner
counted a skip as a pass until that was fixed too. **So a CI job buys "somebody ran them on a schedule", and
it does NOT buy "the harnesses are measuring what they claim".** Only reading a run's output does that, and
the run on this head is the first with `skipped: 0` (`docs/development/phase-1/evidence/MYSQL-ROSTER-2026-12-01.md`,
0 failed, 0 skipped).

**One factual correction for weighing the cost: there is no MySQL service to PROVISION in this container —
there is one to START.** MariaDB 10.11.14 is installed and was merely stopped; `service mariadb start` plus
`DB_SOCKET=/run/mysqld/mysqld.sock` is the whole of it, and 92 scripts then ran back to back, each creating
and dropping its own throwaway database. That says nothing about a GitHub Actions runner, where a service
container is a real cost — but it does mean the local half of this question was never blocked, and several
rows across the matrix and the register had been reading it as though it were.

**Status: OPEN — and now genuinely yours.** The hold is lifted: both defects found while scoping it are closed
and proved by refusal rather than by agreement. Nothing is blocked while you decide — the harness runs on
demand and its evidence is committed per run; what a CI job would add is the assurance that **somebody ran
it**, which is the one thing no test in the suite can establish.

**Recommendation (added 2026-12-02).** Say **yes**, in the cheap shape the entry measured: a pinned
`npm i playwright@1.63.0` and a node step driving `channel: 'chrome'` against the Chrome
`ubuntu-latest` already ships, rather than Playwright's own build. The entry's numbers carry it —
148 cells in 332 s, ≈7.3 min, **about +20%** against CI's ~37 minutes, and `channel: 'chrome'`
produced **147 of 148 cells byte-identical**, so the ask is one npm package and not a 392 MB
download. Re-measured 2026-12-02: `package.json` declares no `playwright`, and `ci.yml` contains no
node, npm or browser **step** — its only two matches for those words sit inside comments, one of
them the very passage this entry quotes, which is the census-reads-comments trap `CLAUDE.md`
records rather than a contradiction of the entry's "zero occurrences". The argument that decides it
is the one the lane made against its own instrument: the verdict was stable at 0 findings while the
**coverage** read 15, 15 and 13 on the same surface, so a harness can pass having measured less —
and a harness run when somebody remembers is a harness nobody notices measuring less. **Cost:** a
new dependency class and new per-run egress in a workflow that has neither today; `npm i` and any
runner-side browser resolution cannot be measured from here, so +20% is a floor and not a ceiling;
the one-line `channel: 'chrome'` option was deliberately reverted so the shared instrument stays
byte-identical, so adopting this means re-landing it; and what it buys is narrow — *"somebody ran it
and it was green"*, not that the instrument measures what it claims, since the 2026-12-01 roster run
found four harnesses that had been registered and were asserting nothing. The **completeness** half
is already guarded in the blocking Unit suite, so declining costs you only the pass half.
`Blocks: NOTHING` — the harness runs on demand and commits its evidence per run.

### J70 — `SUPPORT-003`: accept "keep both support desks and fix in place"?

**One sentence to answer, and no engineering action exists in between.** `SUPPORT-003`'s `Responsible` field
already reads *"owner (accept the verdict)"*, so this is not a new escalation — it is the escalation that row
has been waiting on, now stated plainly enough to answer.

**What was asked and what was found.** The review recorded at `GAP-176` was **SATISFIED 2026-11-25**. The
question was whether the platform should keep two support desks or replace one. The verdict was **KEEP BOTH
AND FIX IN PLACE**, and the review found **four first-party defects in the course of reaching it**, all closed
in the same change — including `conversion_store` writing **cross-tenant replies** under the actor's store for
a principal that resolves no tenant, which is the `null_tenant => 'open'` hazard arriving on a support path.
A fifth was raised as `GAP-349`.

**What each answer costs.**
- **Accept** → the row completes on evidence that already exists. Nothing is built, nothing is re-run.
- **Decline** → the replacement question reopens, and with it a scope item nobody has costed. The four
  defects stay closed either way; they were defects whichever desk survives.

**There is no third option, and engineering did not invent one.** The lane that read this row looked for an
intermediate action and reported that none exists — which is the right outcome to report rather than to fill.

**Status: OPEN — one sentence from you completes a tracked requirement.**

**Recommendation (added 2026-12-02).** **Accept** — *"the row completes on evidence that already
exists. Nothing is built, nothing is re-run."* The review is recorded as satisfied on 2026-11-25,
and it closed **four first-party defects** on the way to its verdict, including `conversion_store`
writing cross-tenant replies under the actor's store for a principal that resolves no tenant, which
is the `null_tenant => 'open'` hazard arriving on a support path. Those four are closed whichever
desk survives, so declining buys no safety; it reopens a replacement question nobody has costed.
**Cost:** the platform keeps two support desks permanently — two code paths to maintain, two sets of
tenancy predicates to keep honest, and two surfaces for a merchant and an operator to learn. The
hazard class that produced the cross-tenant reply now has two doors to be watched rather than one,
`GAP-349` (the fifth defect, raised and not closed) stays on its own schedule, and accepting also
accepts that nobody will revisit the duplication on engineering grounds later, because this entry is
the occasion for revisiting it. `Blocks: RELEASE` — no engineering waits either way, but
`SUPPORT-003` cannot reach a verified disposition without your sentence, and §4.1 makes requirement
coverage a precondition of any completion claim.

### J71 — `MARKET-004(b)`: three production reads, for the release checklist rather than an engineering row

**Not a decision so much as a placement.** `MARKET-004`'s half (a) is **CLOSED 2026-12-01** and its three
survivors are marked *"DISCHARGED — do not re-run them as open items"*. Half (b) names **production** in the
requirement's own words («في الإنتاج»), so it cannot be discharged from a container, and leaving it on a
Phase 06 engineering row makes the phase look incomplete for a reason engineering cannot act on.

**The three reads that would discharge it, written down now so that whoever has host access does not have to
re-derive them:**

1. that `ModuleTrust` is the code path that actually runs on the host — the original defect was a **missing
   predicate**, not a wrong one: `loadDynamicAddons()` plucked `is_enable` with no predicate at all, and
   `loadAddons()` registered every provider regardless;
2. that `module_review_records` exists there and holds **no unregistered package**;
3. that **no `packages/workdo/` entry is unknown to the trust check**.

All three are reads. None is available from here. **Requested disposition: move half (b) to the release
checklist and leave half (a) closed**, so the row stops reading as unfinished engineering. Say no and it stays
where it is; nothing breaks either way.

**Status: OPEN — a placement decision, not a build.**

**Recommendation (added 2026-12-02).** Take the entry's own requested disposition: *"move half (b)
to the release checklist and leave half (a) closed."* The requirement's own words name «في الإنتاج»,
all three residual items are **reads on a production host**, and production access is explicitly
unauthorised in this project — so this is not engineering's row to finish, and leaving it on one
makes Phase 06 read incomplete for a reason no engineering change can touch. **Cost, and it is the
one that matters:** moving a row improves a figure without verifying anything, so the three reads
must travel **verbatim** onto the checklist or the obligation is lost in the move — that
`ModuleTrust` is the code path that actually runs on the host, that `module_review_records` holds no
unregistered package, and that no `packages/workdo/` entry is unknown to the trust check. Until
somebody with host access performs them none of the three is known, and the original defect was a
**missing** predicate rather than a wrong one, so what is being checked is the absence of a check —
which is exactly the kind of thing a checklist item loses if it is paraphrased. `Blocks: RELEASE` —
by construction: this is a release-checklist item and nothing else.

### J72 — may the derived `P06-NN` rows be retired now that the requirements they stand for have their own rows?

**A counting decision, not a scope one — and it is lodged rather than taken because taking it would move the
denominator.** `GAP-198` already settled the principle in the other direction: moving an untracked requirement
*into* the matrix *"would change the asserted per-phase totals, which is a governance decision rather than a
correction."* This is the same act in reverse, so it gets the same treatment.

**What happened.** `P06-04` and `P06-05` are **derived** rows — their `Source` is `CLAUDE.md §4` and
`PROJECT-STATE.md`, not the owner's plan. `GAP-174` established on 2026-11-25 that `P06-01`…`P06-08` appear
**nowhere** in the recovered plan, because that numbering belongs to a summary somebody wrote *about* the plan.
The real obligations are:

- `P06-04` *"controls, operations"* → **§06-H** `CTRL-001`…`CTRL-004` and **§06-D** `OPS-001`…`OPS-003`;
- `P06-05` *"platform admin"* → **§06-A** `ADM-001` and `ADM-002`.

**All nine now have their own rows.** `ADM-001`/`ADM-002` already did; the seven `OPS`/`CTRL` rows were spliced
in on 2026-12-01, each naming the verbatim Arabic obligation it is measured against. So `GAP-174`'s next
action, specified on 2026-11-25 and never run, is **executed**.

**The problem this leaves is arithmetic.** Both derived rows still read `NOT IMPLEMENTED` while every
requirement they stand for is tracked separately and several are partly verified — so the published figures
count the same obligations twice, once under a derived number as *not implemented* and once under the real ids
at their true state. `P06-04`'s `NOT IMPLEMENTED` is actively misleading: its own `Actual behaviour` field
measures **57** `platform/` route declarations and **four** host controllers.

**Options.**
1. **Retire both derived rows** (recommended) — the denominator falls from 386 to 384 and the Phase 05+06
   figures change accordingly. Nothing is deleted: each row would be kept as a redirect naming the ids that
   replaced it, so the audit trail survives and the double count stops.
2. **Keep them and re-label** to a status meaning *"superseded by re-keyed rows"* — needs a new entry in the
   controlled vocabulary, which the resync tool refuses to invent (*"a new status is a decision, not a
   recount"*), so it is the same decision in a different place.
3. **Leave as is** — the figures keep double-counting and a reader keeps meeting `NOT IMPLEMENTED` on a
   surface that measurably exists.

**Nothing is blocked either way; this is about whether the published numbers are honest.** `P06-07` is a
separate matter and stays open on its own question (whether merchants configure payment gateways from the
Flutter app — financial configuration, which the standing rules reserve to you).

**AMENDED 2026-12-01, AND THE AMENDMENT MATTERS MORE THAN THE ORIGINAL QUESTION — I ALMOST ASKED YOU TO RETIRE A ROW THAT IS THE ONLY TRACKING OF A PLAN REQUIREMENT.** This entry was written against `P06-04` and `P06-05`. A lane then checked the other three rows that carry **the same heading**, *"Phase 06 — scope (derived)"*, and found:

* **`P06-02` and `P06-03` ARE derived duplicates**, so they join the question. `P06-02`'s content is `SAAS-001`…`SAAS-007`, all seven with their own rows — and **one of them is already VERIFIED COMPLETE**, so the derived row's single `PARTIALLY IMPLEMENTED` cannot be made to agree with a set that has no single status. `P06-03`'s own body says *"'SUPPORT' IS DEFINED AND THIS BULLET WAS LEFT BEHIND BY THIS ROW'S OWN RECONCILIATION BLOCK"*.
* **`P06-06` IS NOT DERIVED, and must NOT be retired.** Its heading says `(derived)` and its `Source` cites only `CLAUDE.md` §4 and `PROJECT-STATE` — but a **verbatim recovered source exists**: `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` **Addendum C, "Premium Super Admin as Phase 06 acceptance scope"**, requiring *"comprehensive premium UI/UX for ALL Super Admin screens"* and *"actual screen-by-screen review, screenshots, defect fixes and retesting"*, and stating that it **is part of Phase 06's acceptance criteria**.

**It cannot be re-keyed the way `P06-04`/`P06-05` can.** Those point at families of verbatim per-id texts (`CTRL-001`…`004`, `OPS-001`…`003`, `ADM-001`/`002`). **Addendum C has no decision id at all** — the nearest family, `UX-001`…`UX-014`, is family-level content only, is **Phase 02**, and has **zero** rows in this matrix. **So `P06-06` is the sole tracking of Addendum C**, and retiring it as derived would be the silent scope reduction §4.1 forbids. Its heading is being corrected; the `(derived)` label is precisely what made this easy to miss, and it very nearly worked.

**So the question is now: retire `P06-04`, `P06-05`, `P06-02` and `P06-03` — FOUR rows, not two — and keep `P06-06`.** The denominator would fall from 386 to 382, each retired row kept as a redirect naming the ids that replaced it.

**Status: OPEN — recommendation is option 1, narrowed to the four.**

### J73 — `GAP-404`: the newsletter insert writes a column no migration declares, and ignores the one it does

**This is a schema decision with live rows behind it, which is why it is not being fixed on anyone's
initiative.** Found while testing an authorization bug on the same handler; it is independent of that bug and
would outlive its fix.

**Measured on the booted container.** `newsletters` declares exactly `id, customer_id, email, store_id,
created_at, updated_at`. The subscribe handler writes **`user_id`** — a column **no migration declares**. It is
one of the two acknowledged GATE F skips, named in `2026_11_02_001400_create_zid_orders_table.php`.

**What that means in each environment, stated separately because they differ:**
- **production** — the column presumably exists, having been added outside the migrations (this is the
  documented "the migrations are not the schema" condition), so the insert works there;
- **CI, staging, and every NEW tenant database** — the column does not exist, so **this insert 500s for every
  caller**, authorization bug or not.

**And the second half is the one that matters for tenancy.** `newsletters.store_id` **is** declared and is
**never written**, so on a platform whose entire discriminator is `store_id`, a newsletter subscription is
attributed to **no store**. Whatever is decided about `user_id`, this one is a data-model defect on a shared
table.

**Why engineering has not simply repointed the write.** The obvious repair — write the declared `customer_id`
instead of the undeclared `user_id` — **needs a data migration for the existing live rows**, and this session
holds no production access and no authority to run one. Choosing instead to declare `user_id` in a migration
is the opposite decision and equally yours. Either way it is a persistent migration, which the standing rules
reserve.

**A test-discipline note worth keeping, because it is why this was found at all.** A Feature test that simply
drove the route would have gone **green for the wrong reason in the opposite direction**: it would have seen a
missing-column 500 and concluded the authorization fix had not worked, when the 500 was the schema. The
shipped test therefore **asserts the column's absence first, then adds it** — so the authorization assertion is
about authorization.

**Requested: (a) which repair for `user_id`, and (b) confirmation that `store_id` should be populated** — it
is declared, unused, and the discriminator.

**ANSWERING THIS ALSO DISCHARGES THE FEATURE SUITE'S ONLY DECLARED SKIP, which I did not expect and which
raises its value.** `.github/known-test-outcomes.json` currently declares **zero** expected failures and
**one** expected skip: `CustomerAccountBoundaryTest::test_an_anonymous_visitor_is_not_gated_out_of_newsletter_signup`,
whose `blocked_on` field is literally **`newsletters.user_id`**. So the column has been blocking a declared
test for long enough to be written into the gate, and `GAP-404` is the same defect arriving from the other
side — found by a lane testing authorization, not schema. **Note the consequence under the gate's own rule:**
it asserts the declared set in *both* directions, so once the column question is settled and that test starts
passing, **the entry must be DELETED or CI fails** — a resolved entry left in place is the silent lie that
record exists to prevent. Whoever implements the answer removes it in the same change.

**Status: OPEN. Not blocking: the authorization defects on that handler are fixed and tested independently of
this.**

**Recommendation (added 2026-12-02).** On (a) take the entry's first repair — *"write the declared
`customer_id` instead of the undeclared `user_id`"* — and on (b), **yes: `store_id` must be
populated.** Two facts measured 2026-12-02 decide (a), and neither is stated above. First, the only
two in-tree **readers** of this table already read the declared column: `NewsletterDataTable::query()`
filters on `newsletters.customer_id` for its identified/guest split, and `TableFilterMemory` records
the same three columns — so the merchant's newsletter screen is already keyed on `customer_id`, and
the writer is the only thing in the product naming `user_id`. Second, the alternative repair is
**blocked on a read nobody here may take**: the declared skip's own note in
`.github/known-test-outcomes.json` says the column's type *"was never measured"* and that closing it
means *"measure the column on a restored copy, add it to that document, then migrate"* — and a
restored production copy is what incident #120 forbids bringing here. So declaring `user_id` is the
option that cannot start; repointing the write is the option that can, and it needs **no schema
change in any environment**. **Cost:** the write repair alone **splits the live data** — historic
production rows carry the subscriber in `user_id` while new rows carry it in `customer_id`, so on the
merchant's screen new subscribers resolve as identified and every historic one keeps resolving as a
guest. That is already true today, but beside correctly-attributed new rows it will read as a
regression rather than as the pre-existing gap it is. The backfill (`user_id` → `customer_id`, plus
`store_id` for rows that have none) is the persistent data migration your standing rules reserve, so
you are approving a two-step repair whose second step still needs your authorisation and a
production row count. And whoever lands step one must **delete** the `expected_skips` entry in the
same change: the gate asserts its set in both directions, so a declared skip that starts passing
fails CI until the entry is gone. `Blocks: IMPLEMENTATION` — **a stated disagreement with this
entry's own "Not blocking"**, which is right about the authorization defects on that handler (fixed
and tested independently of this) and not about the schema: the insert 500s for every caller in CI,
staging and every new tenant database, and engineering may not choose the repair.

### J74 — `INV-004`: overselling is permitted by default, and the only fix that covers every writer is the reader

**The requirement, verbatim from the recovered plan and with the id corrected.** Line 268, §04-B:
«**منع البيع فوق المتاح افتراضياً**» — *prevent selling above available **by default*** — is **`INV-004`**.
Line 270, «الطلب المسبق الاختياري والصريح» — *optional and explicit pre-order* — is **`INV-006`**, the
**exception** to it. The coordinator's brief conflated the two; they are a default and its exception, which is
exactly why *"optional and explicit"* is load-bearing rather than decorative.

**The measured state.** `ProductStockService::mustNotOversell()` is
`($model->stock_order_status ?? null) === 'not_allow'`: **one exact word refuses, and everything else — NULL
included — permits.** Driven over the real storefront order route, a product with no stored choice sells its
last unit **twice**: two `orders` rows, `product_stock` at **-1**.

**Your blocking question is answered and it is the good answer: flipping the default removes nothing.**
- **Merchant web has the opt-in.** Four views carry the three radios (`product/create`, `product/edit`,
  `attribute_combinations`, `attribute_combinations_edit`), and **every create form ships `not_allow`
  checked** — pinned, including a case proving an explicit `allow` still round-trips.
- **The Flutter app does not** — `stock_order_status` is in none of the product form's 17 field keys — **but
  nothing changes for it today**, because `BackorderPolicy` is wired into `AddProduct()`/`UpdateProduct()`, so
  app-created products already land `not_allow`. The API accepts the field, so no capability is lost either
  way.

**THE FINDING THAT DECIDES THE SHAPE OF THE FIX, AND IT IS IN CODE WE MAY NOT EDIT.** A seventh and eighth
writer family was found in **`packages/workdo/`**: `AuctionProductController` writes `stock_order_status`
straight from the request at three sites (**NULL** when the key is absent) and as `?: 0` at two more
(**integer 0**) — both unrecognised by the reader, both therefore permitting oversell, both on the very rows
`ProductStockService` decrements. The earlier census that found "six sites across two controllers" was over
`app/` only, and a grep for `use App\Models\Product;` would have missed these because the import is grouped.

**Vendored code must not be edited, so no write-side policy can ever cover those five sites.** That is an
argument for fixing the **reader's** default which does not depend on anything else being decided.

**What is actually yours to decide, in two parts.**

1. **The reader's default** — make `mustNotOversell()` refuse unless an explicit choice permits, so NULL and
   `0` mean *refuse* rather than *permit*. This satisfies `INV-004` as written and is the only option that
   covers the vendored writers. **Recommended.**
2. **The existing NULL rows** — a behaviour change for any live product currently relying on the permissive
   default, or a persistent backfill migration. Both are yours; the second needs a production row count this
   session cannot take. **No count is offered: no production access, and a dev-fixture count would be a number
   about the fixture.**

**Two things deliberately NOT proposed.** `ORDER_STATUS_PRE_ORDER` is **not** the explicit opt-in — it is a
label, set from caller-supplied `order_type`, gated only on the module being active and a customer being
logged in, and read in neither `Cart` nor `ProductStockService`. Wiring it as the opt-in would make **a
shopper-supplied field the merchant's permission to oversell.** (The module's two tables *are* shaped like
`INV-006` — a per-store `enable_pre_order` defaulting to `'off'` and a per-product `status` defaulting to `0`
— and what is missing is the enforcement link, which is `INV-006`'s own business rule and still open.) And
**not a validator**, because three of the writer keys come from the unbounded
`stock_order_status_<combination>` family.

**An honest note on the evidence, raised by the lane against its own work.** Two green tests now say different
things about the same endpoint: a real key-absent `POST /api/admin/addproduct` stores `not_allow`, while the
oversell pin's premise says NULL *"is the state the shipped Flutter admin app leaves every product it creates
in"*. Both pass, because the pin **fabricates** the NULL row instead of going through the endpoint. The pin
still measures something real — the reader permits a stored NULL — but its stated cause was removed when
`BackorderPolicy` landed. So the live residue is **legacy rows**, which is why part 2 above is a data decision
and not a default.

**Status: OPEN. Nothing is built; no stock writer has been touched.** Whoever implements part 1 goes through
independent review as a stock-path change.

### J75 — `P03-M0-01`: three Phase 03 decisions were taken by engineering during execution, and the plan says they are yours

**Engineering can produce the RECORD and never the RULING, which is why this is here rather than closed.** The
plan's §M0 says these *"are not engineering choices"* and *"should be taken before the first commit"*. All
three were in fact taken **during** execution, by engineering, and no document written afterwards can undo
either the timing or the authority. The provenance of each — what was actually decided, on what basis, and
what an overrule would cost — is recorded in `docs/development/phase-3/PHASE-03-DECISION-PROVENANCE.md`.
**No `D-` id has been minted**: the register runs to `D-42`, `D-43` is reserved and unwritten, and an id
there would assert that somebody decided.

**Decision 1 — is dark mode in or out of Phase 03's scope? Taken as IN.**
The only owner trace is M2's *"as the owner approved"* — which approves the **per-viewer, per-store storage
shape**, not in-versus-out. That is real evidence you knew about dark mode, and it is not an answer to the
question §M0 asked.
**Cost of overruling: roughly half of Phase 03's rendered evidence is four-combination** — 84 keyboard pages,
16 `P03-A-03` captures, 20 editor cells. §M0 warned in terms that taking this decision late *"invalidates
every capture made before it"*, and that warning has now come true in the direction it predicted.

**Decision 2 — reuse the module publish machinery, or not? Taken as NO.**
On a measured basis rather than a preference: `composer.json` carries no `Workdo\` PSR-4 entry, so a
first-party view naming a module class is fatal wherever the module is off — *"i.e. all test runs"*. **This is
the likeliest straight ratification of the three.**

**Decision 3 — what indexes documentation search? AND THIS ONE IS NOT A MENU CHOICE.**
The question listed three options. What was built is **none of them**: PHP ranking over a file-built cached
index, chosen on a measured Arabic-orthography argument. M6 itself records that the brief **allowed** a
database-backed search. So this is a larger ask than ratifying one of three — it is accepting an approach the
question did not contain, and the row never said so.

**Requested: ratify all three, or name which you overrule.** On the evidence, `P03-M0-01`'s `Responsible`
should read **owner (ratify all three); phase 03 only if one is overruled** rather than `phase 03 (unclosed)`,
and it will be corrected to that whichever way you answer.

**Status: OPEN. Nothing is blocked** — the work exists and is tested; what is missing is the authority behind
three choices, and an overrule of decision 1 is the only one that would cost rework.

**Recommendation (added 2026-12-02).** **Ratify all three** — and say in the ratification that
decision 3 approves something the question did not contain. Decision 2 rests on a fact rather than a
preference: `composer.json` carries no `Workdo\` PSR-4 entry, so a first-party view naming a module
class is fatal wherever the module is off, *"i.e. all test runs"*. Decision 1's overrule is the only
one of the three that costs rework, and it costs roughly half of Phase 03's rendered evidence (84
keyboard pages, 16 `P03-A-03` captures, 20 editor cells), which §M0 warned about in the direction it
has now come true. **Cost:** ratifying decision 3 accepts PHP ranking over a file-built cached index
when the question offered three other shapes and M6 records that a database-backed search was
**allowed** — so unless the ratification says so in terms, the record will later read as though you
picked from the menu, and a reader who assumes a menu choice will never look for the Arabic-orthography
argument the choice actually rests on. Ratifying also does not make the timing right: all three were
taken during execution by engineering, which no later document undoes, so `P03-M0-01`'s
`Responsible` should be corrected to *"owner (ratify all three); phase 03 only if one is overruled"*
whichever way you answer. `Blocks: NOTHING` — the work exists and is tested; what is missing is the
authority behind it.

### J76 — a shopper with accounts at two stores: refuse, or resolve? Two in-tree controls now openly disagree

**This is not a bug report. Both behaviours are deliberate, both are defensible, and they are now implemented
side by side on the same platform — so whichever lane next touches a storefront write will settle a product
question by accident unless you settle it on purpose.**

**The situation.** The `customers` session cookie is per-host and storefronts are path-prefixed on one host, so
a shopper signed in at store B is signed in on the `customers` guard while browsing store A. Registration is
open, so holding accounts at two stores is ordinary, not exotic.

**Shape 1 — COMPARE AND REFUSE.** `ApiController::resolveStoreCustomer()`, and now the web add-to-cart writer
and four API twins: the principal's `store_id` is compared with the resolved store and a mismatch is refused.
This closed a real defect — a store-B shopper could persist a `carts` row in store A carrying their own
`customer_id`, which checkout then carried onto an order in store A.
**Consequence:** that person **cannot add to store A's basket at all**, ever, while signed in with B's row.

**Shape 2 — RESOLVE.** `ModuleStorefrontInputGuard::shopperComment()` deliberately **resolves the same person's
row in the slug store by e-mail**, on the stated ground that *"one person legitimately holds a row at A and at
B"* and that refusing *"denies a journey the platform itself offers"*.
**Consequence:** the same person is served, under their store-A identity.

**Both are in the tree today, on the same platform, for the same situation.** The second was written with the
journey in mind; the first was written with the cross-tenant write in mind. Neither author was wrong about
their own problem.

**What is NOT in question.** The cross-tenant write must not happen — a basket row in store A must never carry
a store-B `customer_id`. Shape 2 satisfies that too, by resolving to the A row rather than writing the B one.
So this is **not** a security trade-off; it is a question about what the shopper experiences.

**The options.**
1. **Refuse everywhere** (what the newest code does): simplest, and the five scoped API siblings already agree
   with it. Cost: a shopper with two accounts meets a dead add-to-cart button on the store they are not signed
   in to, with no explanation that would help them.
2. **Resolve everywhere**, on the `shopperComment()` precedent: the journey works. Cost: an e-mail match
   becomes an identity bridge between two stores' customer records, which is a privacy-relevant linkage and a
   bigger change than it looks — it is also adjacent to `J-SLACK`/`P4-F101`'s open question about whether a
   verified e-mail may adopt an existing account.
3. **Refuse, but tell the shopper** — a refusal that names the reason and offers the store-A sign-in. More work
   than either, and the only option that treats the shopper as a person rather than as a predicate.

**Engineering's reading: option 3 if you want the journey, option 1 if you want it closed** — and **not option
2 without a ruling**, because an e-mail-keyed bridge between tenants is policy, not implementation, and the
standing rule says engineering does not invent it.

**NARROWED 2026-12-01 BY AN INDEPENDENT REVIEW, AND IT MAY NOT NEED YOU AT ALL. The two shapes are not in conflict — they are the correct answers to two different situations, and nobody had written down the rule that distinguishes them.** A reviewer asked to judge this gave four reasons, in descending order of weight:

1. **A resolved cart row would be INVISIBLE to the shopper who created it.** The basket is read back by the **session** id (`Cart::forCustomer(auth('customers')->id())`). Resolve store-A's session onto store-B's row and the line is written under B's id — the shopper cannot see, change or delete it, **and checkout can still pick it up.** A comment thread has no such asymmetry: it is fetched per store.
2. **The cart is a money path.** `processOrder()` carries `carts.customer_id` onto an order. Writing a basket under an identity the session does not hold is worse on a payment path than refusing it; a comment has no financial consequence.
3. **The first-party cart door already refuses, and that was reviewed.** The module guard now makes the module door agree with it — otherwise *the same button* would behave one way on `product_cart` and another on `frequently_product_cart`.
4. **The resolve was justified by facts specific to its own module, and those facts do not hold on the cart.** That widget is rendered on the basis of an e-mail match, so the module's own UI asserts *"you are signed in here"*, and its send AJAX has **no `error` callback** — a 403 showed the shopper literally nothing. The cart slider **does** have an `error` callback, so a refusal there is legible.

**So engineering now has a principled rule rather than a coin-toss: resolve where the module's own UI declares the shopper present and the row is non-financial and read per store; REFUSE where the row is money and is read back by session id.** Both shapes ship, each in its right place, and each docblock will point at the other so the next reader meets a rule instead of a disagreement.

**WHAT IS LEFT FOR YOU IS SMALLER AND IS A PRODUCT CHOICE, NOT AN ARCHITECTURE ONE:** option 3 above — whether a refused two-store shopper should be *told why* and offered the sign-in for the store they are browsing. Today they get a generic failure toast. That is the only part of this entry that still needs an answer, and nothing waits on it.

**One real inconsistency found while settling this, recorded rather than fixed:** the comment guard is in fact **stricter** about a NULL `store_id` than the cart guard — `(int) null === 0` never equals a store id, so a legacy row falls through to its e-mail lookup. Harmless today, and it belongs with the owed `customers WHERE store_id IS NULL` count rather than with this decision.

**Status: OPEN but much reduced** — the architecture question is answered by engineering on the four grounds above; what remains is whether the refusal should explain itself to the shopper.

**Recommendation (added 2026-12-02).** On the one part that remains, take option **3** — *"Refuse,
but tell the shopper"*. The independent review's fourth ground is what makes it affordable at this
door and not at the module's: the cart slider **has** an `error` callback, so a refusal here is
already legible to the shopper and all that is missing is words. The other three grounds say why the
refusal itself must stay — a resolved row would be written under an identity the session does not
hold, invisible to the shopper who created it because the basket is read back by session id, yet
still collectable by checkout, on a path that carries `carts.customer_id` onto an order. **Cost:**
option 3 is *"more work than either"* of the others — two strings in Arabic and English, a sign-in
link that must resolve the store being browsed, and a storefront write path touched for a message
rather than a behaviour. It also carries one constraint that is easy to get wrong: the message must
describe the **session** the shopper holds and must not assert that an account exists at the store
they are browsing, because an e-mail-keyed statement about another tenant's customer records is
precisely the identity bridge option 2 would have invented and which the standing rule reserves to
you. Declining leaves today's generic failure toast: it costs nothing and tells a two-account shopper
nothing. `Blocks: NOTHING` — as the entry states.

### J77 — `P2.5-B-02`: accept the existing merchant-admin captures, or re-capture? The terms have changed

**This was a blind choice this morning and it is an enumerated one now.** It is a standard-of-evidence
question, which is why it is yours: engineering can measure what is wrong with the evidence and cannot decide
how good the evidence has to be.

**The question.** 244 committed capture cells (61 merchant-admin surfaces × 4 combinations of theme and
language) back the Phase 2.5 verified rows. Should they be accepted as they stand, or re-captured under the
per-capture assertion?

**WHY THE OLD FRAMING WAS WRONG, and this is the part worth your attention.** It was put as *re-capture and be
safe* versus *accept and carry risk*. Then a browser harness turned out to be reading some surfaces **before
their ajax had finished**, and the decisive measurement was that **an under-populated capture PASSES the
per-capture assertion**: its landmark text was 288 characters against a settled 576, and route, title, theme,
direction and landmark were all correct. **Every check the gate applied was satisfied by a photograph of an
empty grid.** So re-capturing under the assertion *as it stood* would not have caught this class at all, and
the money was better spent on a content floor — which now exists, compares each cell against its own settled
reading, and is asymmetric (content missing fails, content added does not).

**What the floor found, named rather than estimated. SEVEN of the 244 committed cells are short:**

| cell | committed | settled | short by |
|---|---:|---:|---|
| `stock_reports__dark-en` | 160 | 585 | **72.6%** |
| `product__dark-en` | 384 | 1052 | 63.5% |
| `category__light-ar` | 96 | 250 | 61.6% |
| `order__dark-en` | 537 | 1331 | 59.7% |
| `menus__light-ar` | 71 | 149 | 52.3% |
| `support_ticket__light-en` | 92 | 174 | 47.1% |
| `support_ticket__dark-en` | 92 | 174 | 47.1% |

A race hits a **strict subset** of a surface's four cells, because it is timing — every other cell on those
six surfaces is identical to the character. A settled sweep produced **244 of 244 cells with 0 unsettled**, and
two independent runs hours apart agree to the character on every cell they share.

**And four more refusals are a legitimate content GAIN, not a defect** — `merchant_help` grew by exactly 101 in
both English cells and exactly 86 in both Arabic ones, traced to the commit that wired four published
troubleshooting articles onto that screen. **Timing cannot produce a locale-consistent pair.** That
discriminator is recorded as a triage rule for a human and **deliberately not encoded in the comparator**,
because a rule that guessed at cause would be wrong in exactly the cases that matter.

**So the choice is now:**
1. **Accept the existing captures, with the seven named cells re-captured** (recommended). The settled readings
   for all 244 already exist; the seven PNGs regenerate from one command. This is no longer accepting an
   unquantified risk — it is accepting 237 cells that are confirmed correct and fixing seven that are
   confirmed wrong.
2. **Re-capture all 244.** Thorough, and now demonstrably *not* what makes the evidence trustworthy — the floor
   is. Cost: one full sweep plus 42 MB of PNGs.
3. **Accept all 244 as they stand.** Defensible only if you are content that seven cells photograph a screen
   mid-load; the readings are in the repository either way.

**A standing condition to know whichever you choose:** a baseline is only as current as its last settled
sweep, so a surface that gains content needs the builder re-run — and the builder **raises** a short stored
reading while **refusing a lower one by name**, so that re-run is a human decision rather than an automatic
lowering of the bar.

**Status: OPEN, and cheaper to answer than it was.** Nothing is blocked; the floor is in the suite and the
seven are named in the evidence record.

### J78 — `P03-A-02(b)`: do the ten Phase 03 browser harnesses become CI gates, or are they manual-by-design?

**This question already has an answer written into `ci.yml` for the equivalent harness one phase earlier, by you.**
It is put again because the Phase 03 set needs **strictly more** than the one that precedent covers, and because a
measured basis now exists that the row did not have.

**The precedent, quoted from `ci.yml`:** *"**THE BROWSER HALF IS DELIBERATELY NOT HERE** … it needs Playwright,
Chromium and eight rendered fixtures. **Adding that to every run is a dependency and a runtime decision for the
owner**, not something to slip into a security sprint. **It stays a documented manual run.**"*

**The measured state, re-checked 2026-12-01.** `.cjs` appears in `.github/workflows/` **exactly once, and it is a
comment**. **Ten** Phase 03 harnesses exist and **none** is referenced by any workflow.

**AND THE BASIS IS STRONGER THAN THE ROW KNEW: NEITHER TOOL IS A DEPENDENCY OF THIS REPOSITORY.**
- `package.json`'s `devDependencies` are the eight Vite/Tailwind entries — **neither `playwright` nor `axe-core`** —
  and `git ls-files` matches **0** files for either.
- `playwright` resolves to **`/opt/node-tools/node_modules/playwright`**, *outside the repository*: a container-level
  install.
- **`axe-core` is not installed in this container at all**; the recipe is `npm install --no-save axe-core@4.10.2`.
- Three of the ten need axe; all ten need playwright **and a live server**.

**So every Phase 03 browser figure in this repository rests on a tool that is not part of this project.** A fresh
clone elsewhere reproduces none of it without those two installs plus the seeded multi-store fixture, a free port,
two dev symlinks and `APP_DEBUG=false`. That is a fact about the evidence base, not an argument for either option.

**ONE OF THOSE LISTED COSTS SHRANK ON 2026-12-01, AND THE RECOMMENDATION ABOVE IS UNCHANGED BY IT.** *"The seeded
multi-store fixture"* was, until then, **not reproducible at all**: the documented recipe produced three of the five
declared stores while all three of its commands exited 0, because with no `.env` present `APP_ENV` falls back to
`production`, `seed-p2dev.php` correctly refuses, and `php artisan tinker --execute` prints that exception and
**exits 0**. It is reproducible now — one documented sequence, all five stores, and the fixture tool **refuses** an
incomplete set instead of reporting success. So this item is now an ordinary setup step rather than an obstacle
nobody could clear. **This is recorded because it slightly strengthens the case for the option engineering did NOT
recommend**, and an owner should not have to discover that for themselves. **It does not touch the basis of the
recommendation**, which is the two undeclared tools: `playwright` lives outside the repository and `axe-core` is not
installed here at all, and neither fact is changed by anything about the fixture. Evidence:
`docs/development/phase-3/evidence/p03-fixture-store-set-2026-12-01/`.

**Engineering's recommendation: declare them manual-by-design on your own precedent**, recording the two undeclared
tools as the reason. **No `ci.yml` change has been made** and none will be without this answer.

**One thing the recommendation does NOT say, and it matters for how you read the Phase 03 evidence:
manual-by-design is not "unverified".** Nine of the ten assert their own premises and **refuse rather than report a
reassuring zero** — which is how one sweep found **104** accessibility nodes on surfaces an earlier run had never
visited. What manual-by-design actually costs is **regeneration**: nothing re-runs them when a token changes, which
is the precise failure the `ci.yml` comment above was written about for the other harness.

**Related and already with you: `J69`** asks the same question for the Phase 06 contrast harness, with a measured
+20% on CI's ~37 minutes. **If you answer one, say whether the answer governs both** — they are the same class of
tool with the same two missing dependencies, and a different answer for each would be a defensible choice but needs
saying, because the next lane will otherwise apply whichever precedent it finds first.

**Status: OPEN. Nothing is blocked** — the harnesses run on demand and their evidence is committed per run.

### J79 — `P2.5-F-03`: your "no emojis as interface icons" rule has one conditional exception. Record it, or drop the flag?

**Your rule, quoted from `ACCOUNT-HANDOFF.md`:** *"No emojis as interface icons."* It is the owner's rule, so an
exception to it is the owner's too — which is the only reason this is here. Engineering is finished.

**The row overstated the problem and a census settled it.** Over every merchant-admin view with comments stripped
there are **zero** emoji characters: nothing in this repository's admin markup draws one. What exists is a single
**configuration** — `flagType: 'emoji'` — which makes a vendored map library draw country flags at runtime.

**The judgement the row said nobody had made, made on three grounds read from the code:** the element is
`aria-hidden="true"`; the same figures render beside it as a captioned `<table>` with `<th scope="col">`, whose own
note tells the reader *"A picture of the same figures. The table above is the readable version."*; and nothing is
clicked or submitted by a flag. **That is decoration, not an interface icon** — which is what your rule governs.

**And the exception is now ENFORCED rather than written down, which is what makes recording it safe.** A test fails
the moment the map stops being `aria-hidden`, the readable table goes away, a second emoji use appears, or any admin
view draws an emoji — and **its premise fails if your rule stops being in `ACCOUNT-HANDOFF.md`, so the exception
cannot outlive its own authority.** The previous dismissal of this item stood precisely because it was prose.

**Your options.**
1. **Record the exception** (recommended) — now safe to choose, because its three conditions are assertions rather
   than claims.
2. **Drop the flag.** A one-line change; the map simply shows no flags.
3. **Host the flag assets locally.** About 250 SVGs for an `aria-hidden` picture.

**Two corrections worth having, because the row argued against option (b) on false grounds.** It said switching to
image flags *"would add a new external CDN host to a repo that ratchets hosts in CI"*. The host that library fetches
from is **already referenced by an admin view** (`order/shippinglabel.blade.php`), and **nothing ratchets the hosts
a view may reference** — the CI ratchet covers the design skills. **The real cost is different:** a merchant report
would fetch decoration from a third party at render time, and **every capture harness blocks off-origin assets, so
every future contrast run would photograph a map with no flags on it.**

**Status: OPEN. Nothing is blocked.**

### J80 — `P2.5-G-03`: 85 evidence directories cannot be made to satisfy the rule. Is "satisfied going forward" satisfied?

**A standard-of-evidence question, like `J77`, and for the same reason: engineering can measure what is missing and
cannot decide how much is enough.**

**The requirement:** *"Evidence directories must preserve the machine-readable record of their own measurements —
'0 findings' must be evidenced, not attested."*

**Measured 2026-12-01, across every evidence directory holding captures:**

| | |
|---|---|
| directories with captures | **94** |
| record covers every surface it vouches for | **9** |
| record **under-records** what it vouches for | **4** |
| **no machine-readable record at all** | **81** |

**The four under-recorders had never been identified**, and three of them are new findings: one vouches for 10
surfaces and records 2, another 8 and records 2, another 3 and records 2.

**AND THE 85 CANNOT BE FIXED, which is why this is a decision and not a backlog.** The renders are gone. Re-running
those harnesses would describe **different pages** — that is precisely why the one known directory's own record was
deliberately left alone rather than regenerated. They also include every Flutter capture set, whose harness lives in
the second repository.

**What engineering can guarantee, it has:** the 85 are **declared by name and asserted in both directions**, so a
new directory cannot under-record silently *and* a repaired one must be pruned rather than left as an exemption
outliving its reason.

**So the question is the label.** `PARTIALLY IMPLEMENTED` is true and uninformative — it reads as "somebody will
finish this", and nobody can. The honest alternative is **satisfied going forward, with an enumerated historical
exemption**, which the ratchet turns from an intention into an assertion. **I am keeping `PARTIALLY IMPLEMENTED`
until you answer**, because inventing a status is a decision rather than a recount and the resync tool refuses one.

**A note on how the figure was reached, because it was wrong twice first.** The record has several *shapes* — three
directories write a bare top-level list, one writes a per-tab map — so a reader keyed on one shape called four
**complete** directories under-recording; and the captures use two naming schemes, so splitting on the wrong
separator made every capture its own surface and inflated the denominator. **A shape the reader cannot read is now
reported as `unreadable` — a finding about the census — rather than counted as zero.**

**Status: OPEN. Nothing is blocked; the ratchet holds the forward half either way.**

**Recommendation (added 2026-12-02).** Take *"satisfied going forward, with an enumerated historical
exemption."* The 85 cannot be repaired by anybody: the renders are gone, re-running those harnesses
would describe **different pages** — which is why the one directory holding a record was deliberately
left alone rather than regenerated — and the Flutter capture sets' harness lives in the second
repository. `PARTIALLY IMPLEMENTED` is true and reads as *"somebody will finish this"*, while the 85
are already declared by name and asserted in both directions, so the exemption is an assertion
rather than an intention and a repaired directory must be pruned rather than left as an exemption
outliving its reason. **Cost:** you are accepting a permanent hole — 85 directories whose *"0
findings"* stays **attested rather than evidenced**, so any later claim resting on one of them rests
on an attestation and nothing will ever upgrade it. The exemption must also say explicitly which
side of the line the **four under-recorders** fall on (one vouches for 10 surfaces and records 2,
another 8 and records 2, another 3 and records 2): three of the four are new findings, and a list
that quietly absorbs them legitimises an under-record nobody has examined. `Blocks: NOTHING` — as
the entry states; the ratchet holds the forward half either way.

### J81 — the merchant's Top Category and Top Brand cards rank by revenue INCLUDING cancelled orders. Extend `J48`, or not?

**One sentence answers this, and it is the cheapest open analytics decision in Phase 05.** It is yours rather than
engineering's for a reason recorded in your own `J48` entry, quoted below.

**What ships.** `resources/views/order/brand_category_chart.blade.php` renders "By Sales" cards for Top Category
and Top Brand, fed by `TopSellersByRevenue::compute()` through `HomeController`. Read with comments stripped,
`revenueByProduct()`'s order set is exactly:

```
DB::table('orders')->where('store_id', $storeId)  [+ created_at >= $from]  [+ created_at < $to]
```

**Zero `payment_status`, `order_status` or `delivery_status` predicates.** So those two cards rank by revenue
**including cancelled orders**.

**Why that is a decision and not a bug.** `J48` — your ruling — says *"exclude cancelled orders while retaining
valid orders regardless of payment status."* It names **Popular Coupon and Popular Plan**, the operator's two
ranking cards. **It does not name the merchant's cards.** So the merchant's ranking is **broader than the only
ranking rule you have ever approved**, and nobody has asked whether that is intended.

**Engineering did not narrow it, and the precedent for not narrowing it is `J48`'s own register entry:**

> Four earlier slices met this same shape and **not one narrowed a figure on engineering's authority** — `F257`
> escalated, `e967e3788` relabelled, `P5-R7` disclosed, `D-N31` still open — *"extending a decision to a figure
> it does not name is exactly how a rule gets invented."*

Writing the missing definition would have required either stating *"every order, cancelled included"* as the
rule, which no approval covers, or narrowing it, which that precedent forbids. **This entry is the fourth
non-inventing move: disclosure.**

**The two options, and both are one sentence.**
1. **Extend `J48` to the merchant's cards** — cancelled orders excluded, payment status still ignored. Makes the
   merchant's ranking agree with the operator's.
2. **Decline, and the current behaviour is the rule** — in which case it gets written down as a definition and
   stops being an absence.

**What this corrects in the record, so the figure is not re-litigated.** `P05-03`'s next action says its clause
(c) is *"DISCHARGED — do not redo"* and `P05-04` says those figures *"have no DEFINITION"*. **Measured, neither is
right.** Of the ten figures (c) named, **six are defined** (`/analytics` Orders, Page views, Buyers, Devices,
Referrers, Channel); `total_spend` is **treated** with a caveat and tenancy but given no inclusion-rule section;
`aov` has **one mention**, inside that sentence; and **Top Category and Top Brand have zero mentions in the whole
document.** The precise residual is **Top Category, Top Brand and `aov`** — and `aov` probably rides with
`total_spend`'s open attribution question rather than needing its own answer.

**Status: DECIDED AND IMPLEMENTED 2026-12-06 — OPTION 1, which is this entry's own recommendation.**
Taken under the standing engineering authority over reporting definitions ("decide, record it in
one or two sentences, continue") rather than left open a fourth time, and recorded here rather than
only in code because this entry is where a reader looks.

**What was done, and it is slightly more than option 1 as written.** (i) **Cancelled orders are
excluded** — `(orders.delivered_status IS NULL OR orders.delivered_status != 2)`, the identical
predicate and the identical spelling `GrossMerchandiseValue(includeCancelled: false)` uses.
(ii) **Payment status is still ignored**, and an unpaid order is now asserted to count, in as many
words, because "cancelled orders are out" invites a reader to assume payment was filtered too.
(iii) **`DATA-007`'s population is applied** — `Order::onlyNewSales()` — which this entry did not
contemplate and which is NOT a second decision: that predicate's own contract says it is applied by
*"every figure that reports what a store SOLD"*, and this method had simply been missed by it. A
reissue copies every economic value from the order it replaces, so counting both inflated the
ranking by a whole order every time a merchant corrected an address. (iv) **Returns (state 3) still
count**, for the reason `F257` gives: it and `J48` name cancelled orders and nothing else.

**On the precedent this entry cites against engineering deciding.** The move `J48`'s register entry
forbids is inventing a **payment** rule by extension; that is the rule the four earlier slices
declined to write, and it is not this one. Payment status remains irrelevant here, which is `J48`'s
own explicit second half. What was extended is the cancellation clause, to a figure of the same kind
on the same platform, where the alternative — option 2 — required writing *"every order, cancelled
included"* down as an approved rule, which no approval covers. The entry says as much itself.

**The disclosure this entry's cost paragraph asks for is in.** Every row's caveat now carries
*"Cancelled orders, replacement orders and imported history are left out of this ranking. Unpaid
orders are still counted."*, in both languages, built with the row rather than in the view, so the
report screens and the exports cannot drift from the card. Evidence: four cases driving the four
population claims one at a time (three move the figure the same way, so one total could be satisfied
by the wrong one), and five mutations all caught — removing the cancellation exclusion, removing
`onlyNewSales`, writing the exclusion as a bare inequality that drops pending orders, adding a
payment predicate, and dropping the disclosure. `PHASE-05-METRIC-DEFINITIONS.md` §28 carries the
full definition with the superseded measurement kept verbatim.

**What is NOT closed by this.** `aov` — the measured residual this entry names alongside the two
cards — is untouched and still rides with `total_spend`'s open attribution question.

**Recommendation (added 2026-12-02).** Take option **1** — *"Extend `J48` to the merchant's cards"*,
cancelled orders excluded and payment status still ignored. Re-measured 2026-12-02 with comments
stripped by `token_get_all()`: `App\Support\TopSellersByRevenue` contains **zero** occurrences of
`payment_status`, `order_status` or `delivery_status` and one `DB::table('orders')`, so the entry's
reading is exact and the merchant's ranking is broader than the only ranking rule approved on this
platform. Option 1 is also the only one of the two that does not ask you to approve a rule nobody
has stated: declining means writing *"every order, cancelled included"* down as a definition, which
is a new rule in all but name. And extending your own `J48` to a figure it does not name is
something only you can do — engineering extending it is the move `J48`'s own entry forbids.
**Cost:** merchant-visible figures will **change**, in the way `J48`'s own fixture measured for the
operator's card — a different leader, the leader's count falling, every position moving — so it
needs a disclosure line and both languages, and a merchant who screenshots a card this week sees a
different one next week with no explanation unless one is written. It also does not finish the
definition work: the measured residual is Top Category, Top Brand **and `aov`**, and `aov` probably
rides with `total_spend`'s open attribution question rather than with this answer.
`Blocks: NOTHING` — the cards ship and are tenant-scoped, as the entry states.

### J82 — `OPS-001`: does «مراقبة … التكاملات» oblige a failure record for mail and SMS too, or is the payment rail enough?

**A scope reading, not a build — and the build it would authorise is already sized.** `OPS-001` is
«مراقبة الخوادم وقواعد البيانات والطوابير والتكاملات» — *monitor servers, databases, queues and integrations*.
Three of those four nouns were measured months ago. The fourth reported **configuration** rather than **health**:
`/platform/operations` could say which gateways a merchant had switched on, and nothing in the product could
answer *"which integrations have recently failed"*. `GAP-368` recorded that and handed over a design.

**What was built on 2026-12-01, so the question is about what remains and not about the whole clause.**
`PaymentFailure::redirectBack()` — the single answer to a payment that could not be STARTED, eight call sites in
five classes — now writes a durable row: the provider, the exception class, the rail (a merchant paying the
platform, or a shopper paying a merchant), and the time. Two rows on `/platform/operations` show the count inside
a stated window and the breakdown by provider, each with its own basis and exclusions. **No provider message is
stored**, deliberately: a provider's message can carry a merchant's key (the P1-SEC-17 reviewer printed fifteen
characters of one out of an exception) and that screen spans every tenant.

**What still records nothing, which is the whole of the question.**

1. **Mail.** The screen can say which transport is selected and which host it points at. Whether a message was
   accepted or refused is nowhere.
2. **SMS and WhatsApp.** The same: how many stores configured a provider and how many switched it on, never
   whether a send failed.
3. **Payment legs AFTER the start.** A callback, a verification or a webhook that fails leaves nothing —
   `PaymentVerificationService::recordVerification()` writes its record into the SESSION, which is gone at the
   end of the request.

**Why engineering is not deciding this.** The clause names «التكاملات» and no more. Reading it as *"every
integration must record its failures"* authorises three more observers; reading it as *"the operator can see the
state of the integrations the platform depends on"* is arguably already met, because the one rail that carries
every plan purchase and every storefront checkout now reports health. Both readings are honest, and choosing the
wider one on engineering's authority would be inventing an operations policy — the same posture `OPS-003` takes
on alert severities and thresholds, where the answer is yours.

**The cost of each answer, so this is a choice and not a formality.**

* **Say the payment rail is enough** → `OPS-001` becomes complete on its functional half and waits only on human
  acceptance of the screen in Arabic and English. Nothing further is built.
* **Say mail and SMS are obliged** → two more observers, and they are genuinely the shape `GAP-368` wrongly
  attributed to the payment rail: there is **no shared funnel** for a mail or SMS failure, so each send site
  would be touched. That is a real slice, not a tidy-up, and it is why it is not being started on a guess.

**Requested disposition: tell us which reading governs.** No answer is urgent — the screen states its own limits
in both languages today, so an operator is not being misled either way.

**Status: OPEN — a scope reading. Nothing is blocked; what is missing is whether three absent observers are
requirements or extras.**

**Recommendation (added 2026-12-02).** Take *"the payment rail is enough"* — the narrower reading —
and when you answer, **say which legs of that rail you mean**, because the two are not the same and
the entry's own item 3 falls between them. This is the more reversible of the two answers and builds
nothing: three of `OPS-001`'s four nouns were measured months ago, and the one rail carrying every
plan purchase and every storefront checkout now writes a durable failure row — confirmed 2026-12-02,
`PaymentFailure::redirectBack()` calls `PlatformIntegrationFailureLog::record($gateway, $e)` and puts
the provider's message only in the application log, truncated, never in the cross-tenant row. The
wider reading stays raisable later as its own slice; nothing here forecloses it. **Cost, and it is
three named holes:** mail accept/refuse records nothing; SMS and WhatsApp send failures record
nothing; and **payment legs after the start** record nothing, because
`PaymentVerificationService::recordVerification()` writes its record into the SESSION, which is gone
at the end of the request. Of the three, the third is the one with money behind it — a failing
callback, verification or webhook strands a payment that has already left a shopper's bank — and it
is a **payment-rail** gap, not a mail-or-SMS one. A bare *"the payment rail is enough"* can be read
as covering it and does not: if you mean **payment-start failures only**, say so, and the post-start
legs stay a named open item rather than being closed by a reading. `Blocks: NOTHING` — the screen
states its own limits in both languages, so an operator is not misled either way.

### J85 — `KYC-002`: how often should the verification-expiry sweep run, and who runs it?

**Numbered `J85`, not `J83`:** it was drafted as `J83` against the branch as it stood, and the
coordinator had already renumbered the analytics lane's marketing-unsubscribe question into that
id before this one was allocated (`J84` is reserved for the operator-permission question a third
lane is measuring). The commit message behind this entry still says `J83`; that is the same entry.
This was the sixth id collision of 2026-12-01 — the expected cost of parallel allocation, not a
mistake, and the old id is kept visible here because a later reader meets a renumbered decision by
its OLD name in a commit message.

**A cadence, not a mechanism — and the mechanism is finished and tested.** `KYC-002` is «إدارة
الوثائق الخاصة والمراجعات والتجديد وسجلات الوصول» — *manage private documents, reviews, renewal and
access logs*. The renewal limb is `KycRenewal::sweep()`, reached by `php artisan kyc:expire`: it
marks every document and verification record whose expiry date has passed, and writes an access-log
row for each lapse. It is registered, it is covered by thirteen cases in `KycRenewalTest`, and
**nothing in this repository ever runs it.**

**WHY NOBODY SIMPLY SCHEDULED IT, AND WHY THAT WAS RIGHT.** The command's own docblock refuses to:
*"how often a platform runs its compliance housekeeping is an operations decision. Adding a schedule
entry would also change what every deployment of this branch does on its own."* That is the same
posture `OPS-003` takes on alert severities and the retention question in `GAP-368` — engineering
builds the mechanism and declines to invent the policy. This entry is that refusal written down,
because until now it existed only in a code comment that nothing checked.

**THE PART THAT MAKES THIS NOT URGENT, measured rather than assumed.** A missed sweep cannot GRANT
anything. `KycVerification::isCurrent()` and `KycDocument::isCurrent()` read the stored DATE, so a
record whose expiry passed an hour ago is already not current whether or not the command has run —
and `KycExpirySweepCadenceTest::test_the_sweep_changes_no_entitlement_answer` now drives the three
shapes a record can have (expired, unexpired, undated) before and after a sweep and asserts the
answers are identical. Mutating `isCurrent()` to trust the stored status instead of the date reddens
it. So the sweep is **bookkeeping, not a control**, and that is deliberately the opposite way round
from the projection pattern elsewhere in this codebase, where a projection the gate trusts is a
projection whose staleness is an authorization bug.

**WHAT IS THEREFORE ACTUALLY AT STAKE,** so this is a real choice and not a formality: with no
sweep, a lapsed verification keeps `status = approved` **in the table**, so the operator's review
queue and every screen that reads the stored status show a merchant as verified after their
documents have expired, and the lapse never reaches the access log. Entitlement answers are right;
the operator's picture is wrong, and the audit trail of lapses is empty.

**The three things to decide, each one short.**

1. **Cadence.** Daily is the obvious answer for a date-based sweep — anything finer changes nothing,
   because the dates are days. Say daily and it is one line.
2. **Who.** This platform's four own scheduled commands run on the application's scheduler. If
   compliance housekeeping should instead be run by hand, or by an operator from a screen, say so —
   there is no such screen today and building one is a different slice.
3. **Whether the lapse should notify anybody.** The sweep logs; it tells nobody. Who, if anyone,
   hears that a merchant's verification has lapsed is the same shape of question as `OPS-003`'s
   severities and may want the same answer.

**Requested disposition: name a cadence.** Answering (1) alone is enough to close the engineering
half; (2) and (3) can stay open without blocking it.

**Status: OPEN — a cadence decision. Nothing is blocked and no entitlement is wrong; what is wrong
without it is the operator's view of who is currently verified.**

**Recommendation (added 2026-12-02).** On (1) take **daily** — *"Daily is the obvious answer for a
date-based sweep — anything finer changes nothing, because the dates are days"* — and on (2) the
platform's existing mechanism, the application's scheduler, where its four own scheduled commands
already run. Re-measured 2026-12-02: `kyc:expire` is registered (`ExpireKycVerifications`, signature
`kyc:expire`) and appears in **no** `Schedule::command` entry, and `routes/console.php` holds exactly
four such entries — so "daily, on the scheduler" is one line beside three others and invents no
mechanism. **Cost, named because the command's own docblock names it:** a schedule entry *"would
also change what every deployment of this branch does on its own"*, so every deployment begins doing
compliance housekeeping unprompted, writing status changes and access-log rows nobody asked for —
and a deployment used as a staging copy will mark its copied records lapsed. Against that, without a
sweep a lapsed verification keeps `status = approved` in the table, so the operator's review queue
shows a merchant as verified after their documents expired and the audit trail of lapses stays
empty. Entitlements are unaffected either way, measured in both directions:
`KycVerification::isCurrent()` and `KycDocument::isCurrent()` read the stored date, pinned by
`KycExpirySweepCadenceTest::test_the_sweep_changes_no_entitlement_answer`. **Engineering recommends
none on (3)** — who hears that a merchant's verification has lapsed is a communication to a merchant
about their standing, and choosing it would invent a notification policy with a compliance edge. The
smallest safe interim posture is the one that ships: the sweep logs and tells nobody. It is the same
question `OPS-003`'s severities ask and may want the same answer, and the choice stays yours.
`Blocks: IMPLEMENTATION` — **a narrow disagreement with this entry's own "Nothing is blocked"**,
which is right about entitlements; what is blocked is the one-line schedule entry, which engineering
declines to write without a cadence.

**ANSWERED 2026-12-02 — DAILY, ON THE SCHEDULER, TELLING NOBODY.** (A bolded paragraph and not a
second `### J85` heading, for the reason `J43`'s answer gives: a duplicate id makes one entry
un-findable by its own number, and `OwnerDecisionPackageIntegrityTest` refuses one.)

The ruling: *"Authorize daily scheduled KYC expiry processing in development and test. Preserve
audit evidence. Do not invent new notification, suspension or entitlement policies."* So (1) is
**daily**, (2) is **the application's scheduler**, and (3) is **no** — the refusal engineering
recommended, taken as a ruling.

**What changed, and it is one line plus three docblocks.** `routes/console.php` now holds
`Schedule::command('kyc:expire')->daily()->withoutOverlapping()`, so the booted schedule went from
eleven entries to twelve. `ExpireKycVerifications`' docblock said *"IT IS NOT SCHEDULED HERE"* and
now says why it is; `KycExpirySweepCadenceTest`'s class docblock records that its subject changed
sides rather than that the case was deleted.

**The ratchet turned over instead of off, which is the part worth copying.**
`test_the_kyc_expiry_sweep_is_deliberately_not_scheduled` pinned the ABSENCE so nobody could take
the cadence decision quietly. Deleting it on the grant would have left the owner's *daily* protected
by nothing. It is now `test_the_kyc_expiry_sweep_is_scheduled_daily` and asserts the **cron
expression** (`0 0 * * *`, exactly one entry), not the presence of the string — so `everyMinute()`
reddens, which is a different decision from the one granted and would multiply the audit rows for a
day's lapses by 1,440.

**Daily and not hourly, measured rather than assumed, and the reason is the opposite of its four
neighbours'.** Those four are deduplicated, so their tick rate only bounds how late their work can
be. This one is not deduplicated — it writes one `audit_logs` row per transition every time it finds
one — but its subject is a DATE, and a date turns over once a day: an hourly sweep finds the day's
lapses at 00:00 and nothing for the next twenty-three hours. Daily is the owner's word and is also
the only rate at which the work exists.

**The two refusals are now asserted and not merely stated.**
`KycExpirySweepCadenceTest::test_the_sweep_notifies_nobody` drives `kyc:expire` through the console
with `Notification::fake()` and `Mail::fake()` and asserts nothing was sent or queued, behind a
premise proving the sweep really did expire a record — without that premise it would pass against a
sweep that found nothing, which is failure mode 3 in the project skill's list.
`test_the_sweep_writes_one_audit_row_per_transition` reads `audit_logs` raw and asserts exactly one
`kyc.verification.expired` row for the subject, which is `J85`'s *"preserve audit evidence"* as a
positive rather than an intention. Both were proved in both directions: with the schedule line
reverted the cadence case and the premise count fail, and with it restored all seven pass.

**Still open, and untouched by this:** what a lapse COSTS a merchant — suspension, payment
withdrawal, plan change — is `D-P6-46`, and this ruling explicitly declines to invent it. **ANSWERED
2026-12-06 and built: it is the withdrawal, and only the withdrawal — see `J31`'s update above. This
paragraph is left standing because the sentence after it is still exactly true, and it is the reason
the answer was cheap to implement: the sweep changes no entitlement answer, so the restriction reads
the stored DATES at the withdrawal door and a missed sweep can therefore never GRANT a withdrawal.**
The sweep
changes the stored status and the trail; it changes no entitlement answer, which
`test_the_sweep_changes_no_entitlement_answer` drives across all three shapes a record can have.

**Status: ANSWERED (2026-12-02). Development and test only; no production deployment is implied, and
`php artisan schedule:run` in a server's crontab remains an unverified Phase 7 readiness item.**
---

### J110 — `P01-D2`: does "replay of a gateway return" cover SUBSCRIPTION purchases, or only storefront orders?

*(Renumbered 2026-12-01 from `J82`, which is the saas6 lane's integrations question. The money lane now owns the `J110`–`J119` block; the old id is kept visible because commit `9d0f73426` names this question as `J82`.)*

**This is a scope question about one of your own acceptance criteria, and it decides whether `P01-D2` needs one
re-assessment or two. Nothing is blocked by it; five live rails are blocked by `B1`, which is a different question
already in front of you.**

`P01-D2` (`14-PHASE-01-ACCEPTANCE-CRITERIA.md §D, row D2`) reads:

> "Replay of a gateway return cannot produce a second order or a second charge"

Engineering has read that, throughout Phase 01, as the STOREFRONT order population: 16 write sites whose model is
`App\Models\Order`, censused by `GatewayReplayGuardCensusTest`, all eight gateway-return writers among them now
taking a replay claim. On 2026-12-01 a measurement showed there is a **second** population with the same shape and
it has never been assessed against this criterion:

- `plan_orders` is a table of SUBSCRIPTION purchases — a merchant buying a plan from the platform.
- **65 methods write one** (64 until 2026-12-22). 23 of them are protected by the fail-closed `plan_activation` map; the rest are not
  covered by that map, which is the only plan-side control the storefront census mentions.
- **Five of them admit a replay**: one paid plan return, re-presented, writes a second `plan_orders` row and calls
  `User::assignPlan()` again. The rails are Tap, CinetPay, Flutterwave, Khalti and Xendit (`GAP-440`; Tap alone was
  already on the register as `GAP-326`).

So a `plan_orders` row **is** an order, a subscription activation **is** a charge, and the entitlement **does** move.
On the plain words, D2 covers it. On the Phase 01 record, D2 was only ever measured against the storefront.

**WHY WE ARE ASKING RATHER THAN DECIDING.** The two readings lead to different places and neither is obviously yours:

- **D2 COVERS PLAN PURCHASES.** Then `P01-D2` stays `IMPLEMENTED - VERIFICATION INCOMPLETE` until the five rails are
  guarded, and closing them is on the Phase 01 path rather than the Phase 06 one. The remedy itself still waits on
  `B1`.
- **D2 IS THE STOREFRONT ONLY.** Then `P01-D2` has one open question (the 16-site re-assessment it already names) and
  the plan-side family is a Phase 06 SaaS matter under `GAP-440`, closed on its own schedule. **It would NOT mean the
  defect is acceptable** — only that it is not a Phase 01 acceptance blocker.

**WHAT IS TRUE EITHER WAY, so that the answer is not read as larger than it is.** The five rails are a live money
defect in both readings. Three further rails were REFUTED on measurement and are not part of it (Powertranz, Paynow,
MyFatoorah). And one bound on the refutation is worth your attention independently of this question: Powertranz is
safe only because `plan_orders.order_id` is UNIQUE and it writes the provider's own identifier there. That index is
proven on a real MariaDB **from this repository's migrations** (11 checks, 0 failures) — not on the live table, which
dates from 2023 and which nothing here can read. If the live table lacks it, Powertranz is a sixth rail in production.

**Status: OPEN. Not blocking.** `P01-D2` is held at `IMPLEMENTED - VERIFICATION INCOMPLETE` on the narrower reading
regardless, so no promotion is waiting on this; what is waiting is whether the plan-side family belongs to Phase 01's
acceptance set or Phase 06's.

**Recommendation (added 2026-12-02).** Take the first reading — *"D2 COVERS PLAN PURCHASES"* — and
ratify it, **because engineering has already had to assume it.** Measured 2026-12-02 against this
head: `GuardsPlanActivation::refusePlanActivationReplay()` now has **five call sites** — Cashfree,
Tap, Paytm, Benefit and Mollie — so the replay guard this criterion is about has already crossed onto
the subscription rails, and the **Tap** arm (one of the five rails this entry names) landed at
integration on 2026-12-01 after two independent reviews. Nobody ruled that D2 reaches `plan_orders`;
the guard was extended because *a `plan_orders` row is an order and an activation is a charge*,
which is the wider reading **applied by inference**. Ratifying makes the assumption the rule.
Declining means code has been written to a scope the acceptance criterion does not have, and
somebody should then record which rails were guarded on what authority. **And one state-of-play
correction, with the entry above left as written:** its *"The remedy itself still waits on `B1`"* was
refuted on 2026-12-01 inside `TapPaymnetController`'s own docblock — `refusePlanActivationReplay()`'s
refusal arms never call `assignPlan()` at all and its same-buyer arm calls it only
`if (! $alreadyHoldsIt)`, so no arm can reset or extend an expiry and *"`B1` was never implicated"*;
the real blocker was narrower and in that file, where `txn_id` was written and then overwritten with
`''`, leaving no reference for any guard to key on. **Cost:** the four remaining rails — CinetPay,
Flutterwave, Khalti and Xendit, measured 2026-12-02 as carrying no call to that guard — move onto
**Phase 01's** acceptance path rather than Phase 06's, so Phase 01's acceptance set grows and
`P01-D2` stays `IMPLEMENTED - VERIFICATION INCOMPLETE` until they are guarded. And the refutation's
own bound stays: Powertranz is safe only because `plan_orders.order_id` is UNIQUE and it writes the
provider's own identifier there — proven from this repository's migrations on a real MariaDB and
**not** on the live table, which dates from 2023. If the live table lacks that index Powertranz is a
sixth rail in production, and that is a production read nobody here may take. `Blocks: NOTHING` — as
the entry states; `P01-D2` is held at the same status on either reading.

---

### J111 — `GAP-441`: a merchant pays for a legacy-duration plan, gets no expiry, and is downgraded at next login. Which remedy?

*(Renumbered 2026-12-01 from `J83`, which is the analytics lane's. Commit `9d0f73426` names it as `J83`.)*

**A live money defect with three possible fixes, every one of which is a business rule. Engineering has measured it
and pinned it and will not choose. Nothing is blocked while you decide; the exposure is bounded by how many live
`plans` rows carry a duration outside the three approved words, which nothing in our container may read.**

**WHAT HAPPENS.** `User::assignPlan()` — the single funnel every plan activation goes through — turns a plan's
`duration` word into the merchant's `plan_expire_date`. It understands exactly three words: `Month`, `Year`,
`Unlimited`. There is no fallback. For any other word — **or for no word at all, since `plans.duration` is
nullable** — it **leaves the expiry exactly as it was** and still reports success.

That wording matters, and we corrected it after an independent review: the expiry is left UNTOUCHED, not wiped.
So the merchant does not lose time they already hold — they simply buy **none**. For the ordinary merchant that is
the same thing, because the free plan everyone starts on has no expiry at all, so "unchanged" means "still empty"
and the next login treats it as lapsed. A merchant who happens to be mid-term keeps their remaining days and is
downgraded when those run out.

The **login** then reads that empty expiry as "expired" and puts the merchant back on plan 1. (Only the login —
we had also listed a piece of middleware, and that was wrong: it skips the empty case by design.) So:

> the merchant pays · the purchase succeeds · a `plan_orders` row is written · their plan is set ·
> **their next login takes it away.**

Measured for `Yearly`, `Lifetime`, lowercase `month` and `Monthly`. The three approved words behave correctly, which
is the control.

**WHY SUCH PLANS EXIST, AND IT IS BECAUSE OF A DECISION YOU TOOK.** Your decision `H1` said: enforce the three words
on creation and update, **and do not silently rewrite historical values**. Both clauses are implemented. The second
one means plans created before `H1` keep their old word, and the edit form deliberately accepts that old word back so
an operator can change a plan's price without silently re-billing it. Those rows are preserved on purpose — and
`assignPlan()` has never known about them.

**THE FOUR WAYS OUT, with what each costs.**

- **(a) Treat an unknown word as monthly.** Smallest code change. It invents a billing period for a plan you priced,
  and it is precisely what the platform revenue screen's `Duration not recognised` bucket was built to stop doing.
- **(b) Refuse the activation.** Honest about not knowing the period. But the merchant's payment has already
  succeeded, so this turns a silent downgrade into a settled payment with no subscription — arguably worse, and
  certainly a different defect we would then be raising.
- **(c) Repair the row at login.** Treat an empty expiry on a recurring plan as "needs a period" rather than
  "expired". `SubscriptionLifecycle` already names this as *"a separate question"* and declines to answer it, because
  repairing a row at login is a write on a path that currently only reads.
- **(d) A one-off data decision.** Tell us how many live plans carry a word outside the three and what each should
  become. This is the smallest real fix and `H1` deliberately did not take it — its second clause forbids rewriting
  those rows without your word.

**WHAT WE HAVE DONE WITHOUT A DECISION.** Pinned both halves so neither can decay, and added a ratchet in the
blocking test suite so the problem cannot GROW: if anyone adds a fourth approved duration (`Week`, say — an ordinary
billing period) without teaching `assignPlan()` about it, a required test fails. Without that ratchet, that one-line
change would have silently cost every merchant who bought the new plan their subscription.

**Status: OPEN. Not blocking.** `GAP-441` carries the measurements; `tests/Unit/Saas/PlanDurationEntitlementVocabulary
Test` and `tests/Feature/Saas/LegacyPlanDurationLosesTheEntitlementTest` carry the pins, and both say in their own
failure messages to invert rather than delete once you have ruled.

**Recommendation (added 2026-12-02).** Take **(d)**, *"A one-off data decision"* — you name how many
live plans carry a word outside the three and what each should become — and engineering recommends
**against (a), (b) and (c)**, because each embeds a billing rule engineering would be inventing: (a)
*"invents a billing period for a plan you priced"*, (b) converts a silent downgrade into a settled
payment with no subscription, and (c) writes an entitlement on a login path that means "indefinite
until somebody rules". (d) is the only one of the four that changes **no billing behaviour** and
leaves every remedy for the merchants already affected — honour it, refund it, or re-grant it —
entirely open. Those are commercial choices and this recommendation deliberately touches none of
them. (d) is also the shape `H1` left room for: its second clause forbids rewriting those rows
*without your word*, which is exactly what (d) supplies. Re-measured 2026-12-02: `User::assignPlan()`
still understands only `Month`, `Year` and `Unlimited`, and the fall-through leaves
`plan_expire_date` untouched with no fallback, so the entry's measurement stands. **Cost, and it is
the honest objection to (d):** it cannot start from here. The mapping needs a count of live `plans`
rows carrying an off-vocabulary duration, which is a production read nobody in this project may
take, so (d) is a decision that then waits on host access — and until it lands the defect stays
live, so any merchant who buys such a plan pays, succeeds, and loses the subscription at their next
login. (d) also fixes only the **rows**: it does nothing for a merchant already downgraded, which is
the commercial question above and must be answered separately or it will be read as answered by this
one. `Blocks: IMPLEMENTATION` — **a stated disagreement with this entry's own "Not blocking"**, which
is right that no other row waits on it; the repair itself is engineering work that cannot start, and
a live money defect sits behind it.
---

### J112 — `P03-MP-01(a)`: `hreflang` for Arabic and English, when **one URL serves both languages**

**ID NOTE.** `J112` and `J113` were RENUMBERED at integration on 2026-12-01 from the `J82`/`J83` allocated on `wk/store`, because `J82` was already taken on the integration branch by `OPS-001` (the seventh id collision in this series). The citations this note named have been updated with the renumber. Four id
collisions have already happened at integration on this file, so if the integrator renumbers these, the
citations to update are `MASTER-PLAN-GAP-REGISTER.md`'s `GAP-117` row and
`docs/development/phase-3/PHASE-03-BLOCKED-DISPOSITIONS.md` §4's `P03-MP-01` row.

**What was asked.** `P03-MP-01`'s SEO obligations list five limbs. Three landed and are asserted
(`rel=canonical`, a per-route `<meta name="robots">` with a CI-blocking route census, `Organization`
JSON-LD, a per-store sitemap; `Product` structured data landed 2026-11-30). **`hreflang` is one of the two
that did not**, and engineering is not able to build it correctly without this answer.

**Why it is not an engineering task, measured rather than argued.** `hreflang` is a mapping from a language
to **the URL that serves that language**. The storefront has no such URL.

```
routes/web.php:2816   Route::get('change-language-store/{lang}', ... )->name('change.languagestore')

LanguageController::changeLanquageStore($lang)
    Cookie::queue('LANGUAGE', $lang, 1440);
    Session::put(['LANGUAGE' => $lang]);
    return redirect()->back();          <- the SAME url the shopper was on

app/Http/Middleware/ThemeLanguage::handle()
    1. Cookie::get('LANGUAGE')
    2. Auth::user()->language            (web guard; `customers` has NO `language` column -- measured)
    3. $store->default_language
    4. config('platform.default_language', 'en')
```

**No path segment, no subdomain and no query parameter carries the language** — measured: zero reads of a
`lang` request key in `ThemeLanguage`, `SetLocate` or `app/Helper/helper.php`. So
`https://host/{slug}/product/{x}` renders Arabic or English depending on a **cookie**, and:

- every `<link rel="alternate" hreflang="ar">` and `hreflang="en">` the page could emit would carry **the
  page's own URL** — a self-referential pair that tells a crawler nothing and that Google documents as an
  error rather than as a no-op;
- a crawler has no cookie, so it sees **only** step 3's `$store->default_language`. One language per store is
  indexed today, and that is not a gap `hreflang` can close on its own;
- the `rel=canonical` that already ships would collapse any per-language URL back onto one anyway, so the two
  controls would contradict each other unless the canonical changes too.

**So this is a URL-design decision, and three of the four options change a shipped public contract.**

1. **Per-language path prefix** — `/{lang}/{slug}/...` or `/{slug}/{lang}/...`. Correct `hreflang`, correct
   canonical, indexable in both languages. **Cost:** every storefront route gains a segment, so existing
   links, any external link a merchant has published, and the per-store sitemap all move. The Flutter apps
   call `api/...` and are unaffected; the storefront API is `api/{slug}/...` and no client calls it.
2. **Per-language query parameter** — `?lang=ar`. Cheapest to build, and the weakest: a parameter-only
   variant is routinely treated as the same page, and it adds a second source of truth beside the cookie
   that `ThemeLanguage` would have to be taught to honour.
3. **Subdomain per language** — `ar.host`, `en.host`. Clean for SEO, but the host is shared by every tenant
   and by the platform's own site, so it is an infrastructure and certificate decision, not a route change.
4. **Decline, and record that one language per store is indexed.** Nothing breaks; the limb is closed as
   *will not build* with its reason, instead of staying an open obligation forever. `P03-MP-01` then needs a
   receiving phase for nothing.

**Engineering has no recommendation here on purpose.** Option 1 is the only one that makes `hreflang` mean
what it says, and it also changes every public storefront URL — which is a commercial decision about links
merchants may already have shared, not a technical one. **Nothing is currently broken:** canonical, robots
and the sitemap all ship and agree with each other.

**Status: OPEN.** Blocks: the `hreflang` limb of `P03-MP-01`, and nothing else.

---

### J113 — `P03-MP-01(b)`: `robots.txt` sits at the **shared host root**, so a per-store one is not a file any crawler reads

**What ships.** `public/robots.txt`, 24 bytes, the vendored allow-all:

```
User-agent: *
Disallow:
```

**Why engineering did not add to it, and why a per-store file is not the answer.** A crawler fetches
`robots.txt` from the **origin root** and from nowhere else. The storefront is **path-based**
(`host/{slug}/...`), so:

- `host/robots.txt` is **one file shared by every tenant and by the platform's own website**. Anything written
  there — a `Disallow`, or the `Sitemap:` line that would make the per-store sitemaps discoverable without
  Search Console — applies to all of them at once. That is a **platform-operator** decision about the whole
  host, not something a Phase 03 storefront change may take.
- `host/{slug}/robots.txt` would be a route that returns a file **no crawler ever requests.** Writing one
  would look like delivery and index nothing.

**What already covers the per-page question, so this is narrower than it sounds.** Indexability is enforced
per route by `StorefrontSeo::robotsDirectiveFor()`, whose default for an unlisted route is `noindex`, with the
allow-list asserted against the real router by `StorefrontSeoRouteCensusTest`. An inactive store's pages are
`noindex` too. **So `robots.txt` is not carrying any access control today and would not start to.** The only
thing it would add is discoverability of the sitemaps.

**The options.**
1. **Add a `Sitemap:` line to the shared root file.** It must name a single URL, so it would have to be a
   platform-level sitemap index listing each store's sitemap — which does not exist and is a slice, not a
   line. Makes every store's sitemap discoverable without Search Console.
2. **Add nothing, and submit per-store sitemaps through Search Console.** What happens today. Each merchant
   (or the operator on their behalf) submits `host/{slug}/sitemap.xml`. No code, a manual step per store.
3. **Declare the limb closed as *not applicable to a path-based multi-tenant host*,** with the reason above
   recorded, so it stops being an open obligation. Option 1 can still be raised later as its own slice.

**What engineering must not do, and this is the reason this is an entry and not a commit.** Editing the shared
`robots.txt` changes crawler behaviour for **every tenant and for the platform's own marketing site** from one
24-byte file. No Phase 03 requirement authorises that, and the file is vendored.

**Status: OPEN. Nothing is blocked** — the storefront's indexability is enforced per route and the sitemaps
exist and are correct; what is missing is only whether they should be discoverable without Search Console.

**Recommendation (added 2026-12-02).** Take option **3** — *"Declare the limb closed as not
applicable to a path-based multi-tenant host"* — with the reason recorded. It is the option that
creates nothing and keeps everything open, and the measurement behind it is a property of the web
rather than a preference: a crawler fetches `robots.txt` from the origin root and nowhere else, so
`host/{slug}/robots.txt` would be *"a route that returns a file no crawler ever requests"*, and the
shared file governs every tenant and the platform's own marketing site at once (re-measured
2026-12-02: `public/robots.txt`, **24 bytes**, `User-agent: *` then `Disallow:`). Option 1 is not a
line but a slice — a `Sitemap:` directive must name one URL, so it needs a platform-level sitemap
index that does not exist — and the entry says in terms that option 1 stays raisable after option 3.
**Cost:** the per-store sitemaps stay undiscoverable without Search Console, so option 2's manual
submission per store remains the operational path by default and nothing automates it; and the
record must say the limb was closed as **not applicable** rather than delivered, or a later reader
counts `P03-MP-01(b)` as shipped SEO and goes looking for a file that was deliberately not written.
Indexability is unaffected either way — it is enforced per route by
`StorefrontSeo::robotsDirectiveFor()`, default `noindex` for an unlisted route, asserted against the
real router. `Blocks: NOTHING` — as the entry states.
### J83 — `GAP-381`: should a marketing email carry its unsubscribe link BEFORE enforcement is switched on?

*(Lodged as `J82` on 2026-12-01 and renumbered the same day: the saas6 lane had already taken `J82` for a different question — whether «مراقبة … التكاملات» obliges a failure record for mail and SMS and for the payment legs after the start. Renumbered by the integrator, who records it as the FIFTH id collision of the day across this file and the gap register and as the expected cost of parallel allocation rather than anybody's mistake.)*

**One sentence answers this. It changes nothing engineering has built — only the condition under which the link
appears — and nothing is blocked on it.**

**What was wrong, and is now fixed.** `UnsubscribeTokens::issue()` is the only producer of an unsubscribe token
and therefore the only way a link can be built, and it had **zero callers**. The page, the storefront route, the
rate-limited redemption and the consent ledger were all real and tested, and **nothing a recipient could click
reached any of them** (`GAP-381`). `App\Services\Marketing\StampUnsubscribeLinkOnMail` is now wired to the same
`MessageSending` seam as the consent gate and stamps a per-recipient link into the body and the `List-Unsubscribe`
header of every marketing email, driven end to end by `UnsubscribeLinkInMailTest` (14 tests, 49 assertions; 8 of 8 mutants
caught).

**The condition engineering chose, and why.** The stamper is inert while `MARKETING_CONSENT_ENFORCEMENT` is `off`
— the shipped default, and production today. The reason is not the enforcement question but a schema one:
**issuing a token WRITES to `marketing_unsubscribe_tokens`**, and an environment whose gate is `off` is by
definition one the three D8 migrations have not been applied to. Your own rollout (`PHASE-05-MKT-008-ENFORCEMENT-DESIGN.md`
§8) applies them at **step 4** and sets `report` at **step 5**, so `mode !== off` is exactly the precondition an
issue needs, and no second switch was invented to say the same thing.

**Why it is nevertheless your call.** That proxy conflates two things you may want separately. **Carrying an
unsubscribe link is a courtesy to the recipient; holding a send is enforcement.** `UnsubscribeController`'s own
rule already says the first is not gated by the second — *"honouring an unsubscribe is not an enforcement
decision: the withdrawal is recorded whatever the send gate's mode is"* — and by that logic the LINK should not be
gated by it either. Engineering did not extend that rule from redemption to issuance, because issuance writes and
redemption does not.

**The two options.**
1. **Keep it as built** — links appear when enforcement moves to `report`, i.e. your step 5. Simplest; one
   condition; and a recipient who unsubscribes in `report` mode is recorded but still receives mail until step 6,
   which is a consequence worth knowing either way.
2. **Decouple it** — links appear as soon as the consent tables exist (step 4), whatever the enforcement mode.
   This is a small change (a cached schema check, or a third configuration value) and it means the product honours
   withdrawal requests a stage earlier, before any send is held.

**Status: OPEN. Nothing is blocked.** Option 1 is what ships; the engineering half of `GAP-381` is closed either
way, and what remains in both options is your own step 4/5 authorisation, which no engineering change can supply.

**Recommendation (added 2026-12-02).** Take option **1**, *"Keep it as built"* — links appear when
enforcement moves to `report`, your step 5 — and read this on the axis the question really sits on,
which is **send nothing misleading**. On that axis option 1 is the safer of the two, and not for the
reason it looks like: an **absent** unsubscribe link promises nothing, while a link that records a
withdrawal and does not stop the mail is a **false promise** — and the entry measures that window
itself, *"a recipient who unsubscribes in `report` mode is recorded but still receives mail until
step 6."* Option 2 does not remove that window; it **lengthens** it by a stage, from step 4 instead
of step 5. Option 1 is also the most reversible: it is what ships, it needs no second switch and no
cached schema check, and `mode !== off` is already exactly the precondition an issue needs, since
issuing **writes** to `marketing_unsubscribe_tokens` and an `off` environment is by definition one
your rollout has not migrated. **Cost, and this is the part engineering cannot rule on:** until step
5, marketing mail carries **no** unsubscribe link and no `List-Unsubscribe` header at all. Whether a
marketing send may lawfully go out with no withdrawal mechanism is a legal question and not an
engineering one; if your view is that it may not, that view overrides this recommendation and option
2 is the answer. The smallest safe interim posture meanwhile is that **no marketing campaign is sent
while the mode is `off`**, because in that mode a recipient has no in-mail way to withdraw. The
choice remains yours. `Blocks: NOTHING` — as the entry states; `GAP-381`'s engineering half is
closed either way.

### J121 — `GAP-460`: four platform-operator bypasses are dead code. Grant, reorder, or delete them?

*(Lodged as `J84` on 2026-12-01 and renumbered the same day. `J84` was withdrawn by the integrator on the
grounds that the question it was first written around did not exist — see the next paragraph, which agrees —
and the analytics lane was then given its own block, `J120`–`J129`. **`J84` stays reserved and unused** so that
nothing which referenced it dangles. This entry is NOT the withdrawn question: it is the separate finding the
investigation turned up, and it survives the refutation that killed the first one.)*

**READ THIS FIRST, BECAUSE A RELATED QUESTION WAS PUT TO YOU AND IS NOW WITHDRAWN.** The investigation began
from a report that `StorePolicy::administerIdentity()` locks the platform operator out of the store-identity
door by asking `isAbleTo('Edit User')` before testing operator status. **That report is refuted and there is no
question in it.** `Utility::addNewData()` grants `Edit User` to the role named `super admin` and runs on every
successful login, so the operator holds the permission in production; the red test was measuring a fixture with
no role at all. Two lanes reached that conclusion independently. **Nothing was reordered and nothing was
seeded**, which is the correct outcome: either change would have altered an operator door for no reason.

**What follows is a different finding, measured in the same sweep, and it does need you. One choice answers it.
Nothing engineering has built is blocked on it, and nothing was changed in either direction without you.**

**The detail of the refutation, for the record, because the incomplete check is instructive.** The supporting
claim was that `database/seeders/PermissionTableSeeder.php` attaches no permission to the `super admin` role. It
is true that the file contains no `givePermission()`, `attachPermission()` or `syncPermissions()` of its own, and
true that its `$superAdminRole` local is assigned and never read. But the file **calls `Utility::addNewData()`**,
which grants that role the 29 names in its own `$superadminNewPermission` array. One source was enumerated and
treated as the population — the same shape as a census keyed on spellings. Measured on a throwaway MariaDB 10.11
with `migrate` plus the real seeder chain: **`isAbleTo('Edit User')` TRUE, `administerIdentity()` TRUE**, 29
permissions on the role, 200 `permissions` rows. Evidence:
`tests/Support/Security/bin/verify-operator-edit-user-grant-on-mysql.php`, 21 checks, 0 failures, creating and
dropping its own database. The fixture was corrected instead of the door, by a helper that **calls
`addNewData()`** rather than copying its list, so it cannot grant a permission the seeder does not.

**Second, the finding that is real, which the breadth search found four doors away.** That limb order is harmless
only where the permission happens to be granted. Enumerating the **safe** set rather than hunting dangerous
spellings — over 70 handlers on the operator surface, keyed on the route table's own action names — found **0
suspect handlers**, and all 9 permissions the operator's menu gates visibility on are granted. But in
`app/Policies`, where limb order actually lives, **four** abilities ask for a permission the operator is **never**
granted, with the operator limb **below** it:

| ability | asks for | granted to the operator? | its `isPlatformAdmin()` limb |
|---|---|---|---|
| `OrderNotePolicy::create` | `Create Order Note` | **no** | **unreachable** |
| `OrderNotePolicy::delete` | `Delete Order Note` | **no** | **unreachable** |
| `RolePolicy::update` | `Edit Role` | **no** | **unreachable** |
| `RolePolicy::delete` | `Delete Role` | **no** | **unreachable** |

Each of those methods contains `if ($this->isPlatformAdmin($actor)) { return true; }` and **that statement can
never execute for the platform operator**, because the permission question above it returns first. The author's
intent is not in doubt: it is written in the code.

**The control that makes this a measurement and not a reading.** `RolePolicy::create()`, in the **same file**,
puts the two limbs the other way round. The same operator, the same role row and the same `isPlatformAdmin()`
helper answer **TRUE** there and **FALSE** in `update()`. So the four refusals are limb order and nothing else —
not the fixture, not the subject rows, not `getCurrentStore()`. This is drift inside one class.
`OrderPolicy::allow()`'s own comment records the identical defect being fixed once already: *"Previously
isAbleTo() ran ahead of it and returned false, so this method was unreachable for a platform operator."*

**Why I did not fix it, when I fixed everything else in this task.** Every road out is yours:

1. **Reorder the four limbs operator-first.** Restores the capability and changes no grant. Refused by your
   decision of **2026-11-10** as quoted above — and the resemblance to the genuine operator-first defect is
   exactly why that decision exists, so I will not read it narrowly.
2. **Add the four names to `$superadminNewPermission`.** Honours least privilege, restores the capability, and
   converges on every login with no migration. But it **broadens the operator's grant from 29 names to 33**, and
   your instruction of **2026-11-11** is *"Do not broaden operator permissions."*
3. **Accept that the operator may not create or delete an order note, nor edit or delete a role — and delete the
   four dead `isPlatformAdmin()` statements.** Needs no new permission and no reordering. It is the only option
   that changes no privilege at all.

**My recommendation is 3, with a reservation.** Leaving dead bypass code inside an authorization policy is the
worst of the three states: it tells the next reader that the operator is admitted, which is false, and that is how
this survived. If the operator genuinely needs those four capabilities — editing a merchant's roles is plausible
platform support work — then 2 is right and the broadening is deliberate rather than accidental. I cannot settle
that: it is a question about what the platform operator's job is.

**What is NOT the answer, and why the existing test did not catch this.** There is already a test asserting that
*"every permission name this guard requires is created by the seeder"*. **Creating a permission is not attaching it
to the operator's role** — all four names exist as `permissions` rows and are tickable in the role editor; none is
granted. That gap is precisely how four unreachable bypasses survived, and it is worth knowing before anyone
proposes a similar assertion as cover.

**Pinned while open.** `tests/Feature/Security/OperatorPermissionLimbOrderTest` asserts the four as dead and both
controls as live, and recomputes the set from source so a fifth cannot land silently. It was falsified in **both**
of your directions: reordering `RolePolicy::update` reddens all three cases, and granting `Edit Role` reddens two.
So whichever way you rule, the ruling arrives as a red test that must be updated, not as prose that can drift.

**One residual I am declaring rather than hiding.** `addNewData()` grants under a null guard
(`if ($superadminRole && ! $superadminRole->hasPermission($op))`). On a database with **no `super admin` role
row** the grant is a silent no-op, nothing repairs it, and **every** permission-first operator gate closes
permanently — `StorePolicy::administerIdentity()` included. That is measured (section 4 of the verification
script) and it is the same accepted lockout class the `StorePolicy` docblock already declares, not a new one.

**Status: OPEN. Nothing is blocked.** The suite is green either way; what is waiting is a decision about the
platform operator's capabilities, which no engineering change can supply.

### J120 — `OrderController@store`: does an operator-created manual order need two people?

**This is a money question and engineering has deliberately not answered it. The entry below is a measurement
and a classification request, not a proposal.**

**How it surfaced.** `OperatorPlanDeletionApprovalTest`'s inverted census — *"every operator-reachable handler
carries a disposition in `config/operator_approvals.php`"* — moved from **36** to **37** non-gated write routes
whose handler asks the operator question itself, and its own falsifiability self-test then reported **two**
undeclared handlers where it expects one. Both figures are re-measured by running that test, not added up. The
entrant is `App\Http\Controllers\OrderController@store`, the **manual order writer**, which became
operator-aware in a pre-existing commit (`9384492ca`, `P4-F031`).

**What the handler actually does with the operator, measured rather than inferred.** Its `isOperator` test is a
**restraint on the operator, not a capability of one**:

```php
if ($ssCaller !== null
    && \App\Policies\UserPolicy::isOperator($ssCaller)
    && empty($ssCaller->current_store)) {
    return redirect()->back()->with('error', __('Select a store before creating an order.'));
}
```

`getCurrentStore()` answers the literal `1` for a `super admin` who has chosen no merchant, and this method
writes the order, the `order_notes` row, the stock decrement and — when `payment_status` is `Paid` — the
financial rows against that id. So without that guard the operator, having selected no merchant, wrote inside
whichever tenant happens to own store 1. The admitting limb is elsewhere and is already safe-ordered:
`mayUseOrderScreen()` reads `isOperator($user) || $user->isAbleTo($permission)`, operator first.

**So the narrow reading is that it belongs in `safe`** — it creates an order rather than withdrawing a product
every merchant buys, it is not irreversible (the merchant's own cancel and refund paths reverse it), and the
match that enrols it is a guard against the operator, not a power of one. **Engineering wrote that classification
and then took it out**, because the integrator is right that the real question is wider than the two criteria
`plan.disable` and `plan.delete` were chosen on: **should the platform operator be able to create an order, with
a stock decrement and financial rows, inside a merchant's store on their own authority?** That is a question
about money and about what support staff may do in a merchant's books, and `CLAUDE.md` §2 reserves material
changes to prices, payments, stock and business rules to you.

**The options.**
1. **`safe`** — one operator may do it alone. The reason above is the argument, and it is a real one: the
   effect is an ordinary order row the merchant can see and reverse.
2. **`proposed`** — add it to `proposed_actions` and govern it with two-person approval, like `plan.delete`.
   The cost is that a support agent cannot place an order for a merchant without a colleague, which may make
   ordinary support slower for no gain if the merchant can reverse it anyway.
3. **`owner_decision`** — record that the danger is real and the governance is yours, and leave it ungoverned
   for now. **This is where the entry sits today**, with its reason naming this question, because that bucket
   exists for exactly *"a real danger whose governance is another family's or the owner's question"* and it is
   the only one of the three that does not decide the money question in order to make a test green.

**What `owner_decision` costs and does not cost.** It keeps the census honest in both directions — a new
operator-destructive route still cannot land unclassified — without asserting that one operator may do this
alone. It does **not** add an approval requirement, so nothing about the manual order screen changes today.

**Status: OPEN. Nothing is blocked.** The suite is green. What is waiting is whether operator-created manual
orders are a two-person action.

**Recommendation (added 2026-12-02).** **Engineering recommends neither option 1 nor option 2, and
recommends keeping option 3, `owner_decision`, as the holding classification** — because choosing
between `safe` and `proposed` would invent the rule about what one member of platform support may do
inside a merchant's books, which is a money and authorization policy your standing rules reserve.
Option 3 is the only one of the three that *"does not decide the money question in order to make a
test green"*: it creates nothing new, it keeps the inverted census honest in both directions so a new
operator-destructive route still cannot land unclassified, and it changes nothing about the manual
order screen today. One measurement is worth carrying into whichever answer you give: the
`isOperator` test in `OrderController@store` is a **restraint** on the operator and not a capability
of one — without it an operator who had selected no merchant wrote the order, the `order_notes` row,
the stock decrement and, on a `Paid` order, the financial rows against the literal store `1`. So the
handler's operator-awareness is not evidence that anybody decided an operator may do this. **Cost of
the holding posture, stated rather than implied:** the door stays **ungoverned**. One operator,
alone, with a merchant selected, can create an order with a stock decrement and financial rows in
that merchant's books, with no second person and no approval record. The only mitigations are that
the merchant can see the order row and reverse it through their own cancel and refund paths, and that
`owner_decision` **records** the danger rather than reducing it. `Blocks: NOTHING` — as the entry
states; the suite is green and nothing waits.

### J150 — `MARKET-005`: when an app is removed, a merchant's own staff role silently loses the permission and a re-install does not give it back. Is that «إتلاف بيانات التاجر»?

**Raised by the SaaS lane, 2026-12-01, from a measurement `MARKET-005`'s own delivery block already carries —
this question has no `J` number and has been sitting inside a requirement row.** `J34` is `MARKET-002`'s review
*standard* and `J33` is the deferred developer half, so neither covers it.

`MARKET-005` is «تعليق التطبيقات أو سحب صلاحياتها دون إتلاف بيانات التاجر» — *suspend apps or withdraw their
permissions without destroying merchant data*. The withdrawal itself is clean and measured: `ModuleController::remove()`
wraps the module's `Permission` rows and its `add_on_managers` row in one transaction, touches no merchant data
table, and a bystander module's rows, the merchant's own role and their unrelated grants all survive — asserted
in both directions, with three of the seven mutations being **widenings** for exactly that reason.

**What the measurement found, stated as it was measured rather than as it was first predicted.**
`permission_role.permission_id` carries `onDelete('cascade')`, so deleting an app's permission also strips it
from every role that held it — a merchant's own staff role included. A re-install on its own restores nothing
(`install()` never calls `package:seed`); `enable()` is the restore path, and it recreates the permission as a
**new row with a new id**. So:

- the permission **comes back**;
- a **platform** grant comes back, because the vendored seeders grant to the platform `admin` role;
- the **merchant's** assignment does **not**, and nothing anywhere records that it existed.

The first write-up of this said "no grant comes back" and the measurement read **one**. The assertion is now by
**role name** rather than by count, because a count cannot tell a platform grant from a merchant's.

**The question, in two parts.**

1. Does a lost role assignment count as «إتلاف بيانات التاجر»? A permission is arguably platform configuration
   rather than merchant data — but *which of my staff may do this* is a decision the merchant made, and it is
   gone with no record.
2. If it does: should a removal **record the grants it cascades away**, so a later re-install can offer them
   back? That is a new table and a new screen, and it is not worth building on a guess.

**Why engineering is not answering it.** Both parts are product rules about a merchant's own configuration, and
the repository has no in-tree precedent to read one off: the cascade is the schema's, not a decision anybody
recorded. Nothing is blocked and nothing is at risk today — the behaviour is measured, pinned by
`tests/Feature/Marketplace/RemoveThenReinstallRestoresWhatItCanTest` (5 tests, 39 assertions) and
`tests/Support/bin/mutate-market005-remove-cycle.py` (7 mutations, 7 caught), re-executed 2026-12-01 in a run of
**210 passed, 7837 assertions**, so whichever way this is answered the current state is on the record rather
than available to be rediscovered.

**Status: OPEN — a product rule, not a defect. `MARKET-005` stays `IMPLEMENTED - VERIFICATION INCOMPLETE` either
way, because its other open item is human acceptance.**

**Recommendation (added 2026-12-02).** **Engineering recommends none on part 1, because answering it
would invent the definition of «إتلاف بيانات التاجر» — what counts as a merchant's own data** — and
that phrase is the whole operative text of `MARKET-005` and carries whatever obligations you attach
to it elsewhere in the plan. It is genuinely arguable in both directions, as the entry says: a
permission row is platform configuration, while *which of my staff may do this* is a decision the
merchant made. Engineering has no in-tree precedent to read it off, because the behaviour is the
**schema's** and not anybody's decision — re-measured 2026-12-02, `permission_role.permission_id`
carries `onDelete('cascade')` in `2023_12_08_100022_laratrust_setup_tables.php`, so the cascade was
never chosen for this case at all. On part 2 engineering endorses the entry's own position: a table
recording cascaded grants plus a screen to offer them back *"is not worth building on a guess"*, and
it must not be started before part 1. **The smallest safe interim posture is what ships:** the
behaviour stays measured and pinned in both directions
(`RemoveThenReinstallRestoresWhatItCanTest`, and 7 of 7 mutations caught), so whichever way you rule,
the current state is on the record rather than available to be rediscovered. **Cost of leaving it:**
a merchant who removes and re-installs an app silently loses their own staff grants — the permission
returns as a **new row with a new id**, the platform `admin` grant returns with it because the
vendored seeders grant there, and the merchant's assignment does not return and is recorded nowhere.
So the merchant is not told, cannot find out, and will experience it as staff losing access for no
reason. The choice remains yours. `Blocks: NOTHING` — as the entry states; `MARKET-005` stays
`IMPLEMENTED - VERIFICATION INCOMPLETE` on human acceptance either way.
---

## R. The decision raised by the 2026-12-01 storefront lane

### J160 — `P03-E-02`: INP has no measurement and no phase. Is deferring it to Phase 05 your decision?

**THIS ENTRY EXISTS BECAUSE A DEFERRAL WAS WRITTEN DOWN AND NEVER PUT TO YOU, WHICH IS THE EXACT FAILURE
PHASE 03 WAS AUDITED FOR.** `PHASE-03-BLOCKED-DISPOSITIONS.md` §3 names it in terms: *"eleven things are
waiting on a person, and Phase 03 never put them in front of that person."* `P03-E-02`'s INP deferral is a
twelfth. It is recorded in `PHASE-03-PERFORMANCE-TARGETS.md` §4 as **an engineering recommendation**, and
that document says so honestly — but the row is then held open *because an owner decision is missing*, and
nobody had asked for one. An engineering report deferring something is not a deferral (`CLAUDE.md` §4.1).

**What the requirement asks for.** *"Set measurable targets for LCP/CLS/INP, accessibility and rendering
correctness after baseline measurements; do not invent pass thresholds as existing facts."* Eight of the nine
targets are set and written down — two of them **failing**, and written down failing. **INP is the one with no
number at all.**

**Why engineering did not set one.** Interaction to Next Paint is a **field** metric: the latency of real
interactions across a real person's whole session, at the 75th percentile of that person's interactions. A
headless browser clicking once is not a session. There is no real-user collector in this repository, and
building a one-off one inside Phase 03 would duplicate the instrumentation Phase 05 owns. **M2's `click p75`
column (23–30 ms) is not INP, is not a lower bound on INP, and must not be quoted as either** — it is recorded
in the targets document only so nobody later mistakes it for the missing measurement.

**The options.**

1. **Defer to Phase 05 (Marketing & Analytics)** — the engineering recommendation. Phase 05 owns analytics and
   instrumentation; the collector it needs is in that scope anyway. The cost is that the storefront ships with
   one of its three Core Web Vitals unmeasured and untargeted, for however long Phase 05 takes.
2. **Defer to Phase 04 (Commerce)** or any other named phase. The work is the same; only the queue position
   changes.
3. **Require a lab proxy now** — a scripted-interaction latency figure, targeted and tracked under a name that
   is **not** INP. This is cheap and it is honest only if it is never called INP. Engineering will not choose
   this on its own, because a number that resembles a Core Web Vital and is not one is the "wish" this
   requirement exists to forbid.
4. **Accept that INP is out of scope for this product** and record it, so the requirement's INP limb is closed
   by a decision rather than left open indefinitely.

**What is NOT being asked.** Nothing here asks you to approve the eight targets that ARE set; those are
engineering's to set against measured baselines, and two of them are recorded as currently failing (`T7`
accessibility, `T8` focus-indicator contrast — the latter is `J15`/`GAP-300` and is already yours).

**Status: OPEN. Nothing is blocked by it, and one requirement cannot close without it.** `P03-E-02` stays
`PARTIALLY IMPLEMENTED` until this is answered — not because work is outstanding, but because the only thing
left in it is a deferral with no authority behind it.
### J170 — `INV-007`: what does an authorised warehouse override MEAN once a sale has already sourced the units?

**MEASURED 2026-12-01, and the reason this is a question rather than a wiring job.** `P04-P4-02`'s gap (a) says
*"`INV-007`'s override still has no door … the picking surface `ORD-008` asks for does not exist"*. **That
blocker is now half stale: the surface exists.** `POST order-fulfilment-stage` (`routes/web.php:2678`) and
`POST api/admin/orders/fulfilment-stage` (`routes/api.php:267`) both ship, and `App\Services\OrderFulfilment`
already **records a `warehouse_id`** per order — *"where the goods were PICKED FROM"*, in its own words, with an
absent key deliberately preserving whatever the row holds.

**What is still true, and it is what makes the remaining work a decision.** `OrderFulfilment` moves no stock:
its own docblock says *"this record GATES NOTHING: no money, no stock, no order transition depends on it"*, and
a grep for `ProductStockService`, `WarehouseInventory::sourceFrom` and `decrement` across that file returns
**one hit, in a comment**. And nothing threads the override into the stock path either:
`ProductStockService::sourceFromWarehouse()` READS `$evidence['warehouse_id']` and
`$evidence['warehouse_override_by']` at `:505`, and a repository-wide search for a WRITER of either key finds
**no caller outside that file and its own docblock** — so the service's statement *"no shipped caller threads
either yet"* is still exact.

**THE DECISION.** By the time a merchant records a pick, the units have **already left**: the sale decremented
`products.product_stock` or `product_variants.stock` at checkout, and `WarehouseSelector::planFor()` already
chose depots and `WarehouseInventory::sourceFrom()` already debited them. So an override recorded at pick time
cannot *choose* the source — it can only **re-attribute units between depots after the fact**, which is a new
stock-accounting behaviour and not the delivery of an existing one. Three answers are defensible and engineering
must not pick:

1. **The pick record stays a log.** `warehouse_id` on `order_fulfilment_stages` says where the merchant says
   they picked from, the depot allocations keep whatever the automatic selection debited, and the two may
   disagree. Cheapest, and it means the merchant's own statement never corrects the books.
2. **The pick record re-sources.** Recording a pick from Bay 2 moves the already-debited units from whatever
   `WarehouseSelector` chose onto Bay 2. This makes the allocations match reality and it **changes stock
   accounting on a fulfilment path** — `CLAUDE.md` §2 reserves material changes to stock rules — and it needs
   its own answer for what happens when Bay 2 did not hold them (clamp, go negative, refuse the pick).
3. **The override moves to the SALE**, where `WarehouseSelector` can still honour it, and the pick record stays
   a log. That is the literal reading of `INV-007` («اختيار مستودع التنفيذ تلقائياً مع تعديل مصرح به» —
   automatic fulfilment-warehouse selection with an authorised override) but there is no merchant at a checkout
   to authorise anything, so it only exists for the manual-order and POS writers.

**Status: OPEN. Nothing is blocked and nothing is waiting on it today** — `P04-P4-02` stays
`PARTIALLY IMPLEMENTED` on (a), (b) and (d) either way, and gap (c) was closed on 2026-12-01 without touching
the sourcing path. What the answer decides is whether (a) is a slice at all or belongs to a later phase.

**Recommendation (added 2026-12-02).** Take option **1**, *"The pick record stays a log"* — which is
what ships, is therefore the most reversible answer, and creates no new stock-accounting behaviour.
The entry's own measurement is the argument: by the time a merchant records a pick the units have
**already left**, so an override recorded there cannot *choose* a source and could only re-attribute
units between depots after the fact, which is a new behaviour rather than the delivery of an
existing one. Re-confirmed 2026-12-02: `ProductStockService::sourceFromWarehouse()` **reads**
`$evidence['warehouse_override_by']` and `$evidence['warehouse_id']`, nothing outside that file
writes either key, and both fulfilment-stage routes exist and are wired to a record whose own
docblock says it *"GATES NOTHING"*. Options 2 and 3 are both real and both yours: option 2 changes
stock accounting on a fulfilment path, which `CLAUDE.md` §2 reserves, and it needs its own ruling for
what happens when the named bay did not hold the units (clamp, go negative, or refuse the pick);
option 3 is the literal reading of `INV-007` but has no merchant present at a checkout to authorise
anything, so it would exist only for the manual-order and POS writers. **Cost of option 1:** the
merchant's own statement never corrects the books, so `order_fulfilment_stages.warehouse_id` and the
depot allocations `WarehouseSelector` and `WarehouseInventory` actually debited may disagree
permanently, with no reconciliation path and nothing that reports the disagreement — a
warehouse-level stock figure can drift from the physical shelf and still look authoritative. And
`INV-007`'s «تعديل مصرح به» stays **undelivered**: the override's read keys remain a door with no
writer, and `P04-P4-02` stays `PARTIALLY IMPLEMENTED` on (a). `Blocks: NOTHING` — as the entry
states; what the answer decides is whether (a) is a slice at all or belongs to a later phase.
---

### J131 — `GAP-541`: `/analytics`'s own form controls are 38px and 41px against a 44px floor, and a committed record said the owner had already accepted them. Which floor applies to a dense form?

| | |
|---|---|
| **Where** | `GAP-541`; `P05-06`'s row (record (ii) and the divergence block); `PHASE-05-BILINGUAL-APPEARANCE-GATE.md` §6; `docs/development/phase-5/evidence/p05-06-app-debug-off-2026-12-01/` (the measurement and `reconcile-small-target-attribution.cjs`); `docs/development/phase-5/evidence/p5-r8-four-combinations-2026-11-24/README.md` (the corrected record) |
| **What is measured** | `/analytics` carries **13** controls below the 44px tap-target floor, identical in all four AR/EN × light/dark combinations: **nine `.form-control` inputs and selects at 41px** and **four `.ss-btn … w-100` buttons at 38px**. They are the period control, the saved-period form, the scheduled-export form and the three alert-threshold fields. The failing axis is **height** in every case — every width is at least 184px. Nothing else on the screen fails: 0 overflow, 0 broken images, 0 nameless controls, 0 low contrast, with `APP_DEBUG` observed off. |
| **Why you are being asked and not told** | **38px and 41px are the shipped `.ss-btn` and `.form-control` metrics of the Store Syria Design System, not values chosen for this screen.** Raising either repaints every form in the product — merchant admin, operator screens and the 70 vendored modules' own forms, which use the same Bootstrap-derived classes. `CLAUDE.md` §2 reserves material design-system changes to you, and a change of this reach is exactly that. Engineering measured it, corrected the record, and stopped. |
| **And one thing you were told is wrong** | **A committed evidence record said these were already accepted by you, and that was wrong the day it was written.** `p5-r8-four-combinations-2026-11-24` reported **16** small targets on this screen and stated *"Every small target belongs to the SHARED CHROME, not to either screen"*, tying them to *"Phase 2.5's 24 PREMIUM VERIFIED surfaces went through owner visual acceptance with that chrome as it is"*. It accounts for 13 of its 16 as `a.dash-link 224x43` sidebar entries. The harness's own rule is `((w < 44 \|\| h < 44) && tagName !== 'A') \|\| (w < 24 \|\| h < 24)` — it **exempts an `A` element unless a dimension is under 24** — so a 224×43 anchor **cannot be flagged at all**, and those thirteen were never in that count. The 16 was 3 shared-chrome controls plus **13 of this screen's own controls**; the three were raised to 44px by the `D-25`/`P05-16` slice on 2026-11-30, leaving exactly the same thirteen. Proved by executing the predicate (11 shapes, 0 verdicts changed), with a premise step that re-reads the rule out of the live harness. **An acceptance that covered shared chrome does not cover a screen's own controls** — your Phase 2.5 acceptance was of the merchant layout every surface renders, and these are Phase 05 forms built after it. They have had no acceptance of any kind. |
| **The choice — four options, and engineering recommends none of them** | **(A) Raise the design-system metrics.** `.form-control` 41 → 44 and `.ss-btn` 38 → 44 in `public/css/store-syria-ds.css`. One change, every form in the product meets the floor, and every form in the product changes height — including the 24 Phase 2.5 surfaces you accepted and the vendored modules' forms, which nobody has captured. **(B) Raise only `/analytics`'s instances.** A scoped rule on this screen's four forms. Small and reversible, and it makes this screen's controls a different height from the same controls everywhere else, which is the drift a design system exists to prevent — and it leaves every other dense form in the product below the floor, unmeasured. **(C) Accept 38/41px as the floor for a dense form, as a recorded exception.** The 44px figure is already **your** number, not engineering's — it was recorded as an owner figure in the `DECIDED 2026-11-30 (batch six)` block, where you ruled *"Fix both — contrast now, tap targets now"* for three shared-chrome controls. WCAG 2.1 AA's own target criterion (2.5.5) is AAA at 44px; 2.5.8 at AA asks 24px, which all thirteen already clear on both axes. This option costs nothing and says so in the record. **(D) Re-derive the floor rather than rule on these thirteen.** Decide the floor once, for the product, by control class and density, and let every surface be measured against it — which would also settle the vendored forms nobody has looked at. The largest option and the only one that stops this question recurring per screen. |
| **What is true whichever you choose** | No figure, no money and no permission is involved: this is the height of a control. The screen is otherwise clean in all four combinations, and the thirteen are **named individually** in `audit-analytics-four-combinations.txt`, so whichever option you take can be verified against a list rather than a count. |
| **Status: OPEN. Nothing is blocked.** | The screen ships and works; the suite is green. What is waiting is which floor a dense form answers to, and engineering must not answer it. |

---

## S. Decisions raised by the 2026-12-02 merchant-settings remainder

Both were raised in the gap register on 2026-12-02 (`GAP-530`, `GAP-531`) by the lane that closed
the settings-guidance remainder, and **neither had an entry here until this section existed.** That
is recorded rather than quietly fixed, because the way they were invisible is the point: the
register escalated them as *"OWNER QUESTION `J182`"*, and
`OwnerDecisionPackageIntegrityTest::test_every_decision_the_gap_register_escalates_exists_in_the_package`
matched only the spelling *"`OWNER-DECISION-PACKAGE.md` &lt;id&gt;"*. **A census keyed on one spelling of
a citation is a dangerous-spellings list wearing a safe-set costume** — `CLAUDE.md` records the class
and this is its eighth instance. The gate now recognises five spellings and treats any
owner-question citation as an escalation by default; measured over the register, **17 citations in
the original spelling, 23 across all five, and exactly these two missing.**

### J182 — `GAP-530`: every store's uploads use the platform operator's storage driver and credentials, and the merchant's own choice is read by nothing

| | |
|---|---|
| **Exact question** | Is storage **per-store** or **the platform's**? The product currently offers merchants four controls that say the first and behaves as the second. |
| **State today, measured in `app/Models/Utility.php`** | `upload_file()` resolves the driver with `Setting::where('created_by', 1)->pluck('value', 'name')` — **no store predicate of any kind**, and `created_by = 1`, which `CLAUDE.md` records explicitly is **not a tenant**. It then pushes that row-set's `wasabi_key`, `wasabi_secret`, `wasabi_region`, `wasabi_bucket`, `s3_key`, `s3_secret`, `s3_region` and `s3_bucket` into `config('filesystems.disks.*')` for the request. So a merchant who selects S3 or Wasabi on `storage_setting` **changes nothing**, and every store's media is written with the operator's credentials to the operator's bucket. |
| **What is NOT claimed** | This is **not** asserted to be a cross-tenant READ. Line 393 computes `$store_id = getCurrentStore() ?? 1` and the path is built from it, so files are expected to be path-separated per store; that was not driven. **One thing worth knowing and equally not driven:** `getCurrentStore()` reads the default `web` guard, so it is **null for a shopper** and the `?? 1` then applies — the same class as `P1-SEC-71`. Whether any shopper-reachable caller passes through `upload_file()` is unmeasured and is named here as a follow-up, not as a finding. |
| **Options, from `GAP-530`** | (a) **Per-store storage is real** — then this needs a migration plan for existing media and a validation gate before a merchant may switch. (b) **Storage is the platform's** — then the four controls should not be offered to merchants at all, which is a UI removal. (c) **Leave as is and DISCLOSE**, which is the only option a guidance slice could have taken and is why the four items sit open. |
| **Recommended** | **(b).** It is the only option that makes the product truthful **without moving a single file and without requiring any merchant to hold cloud credentials.** (a) is the largest: it changes where new uploads go while every existing file stays put, so a merchant who switches gets working uploads and 404ing history, and it needs a position on whose bucket already holds whose customers' files — which is a data decision and not ours. (c) ships a control that does nothing and says so, which is honest but strange. |
| **Consequence of (b)** | Four controls disappear from `storage_setting`. **A merchant who had set one learns that it never applied**, which is the cost and is not cosmetic — it is a disclosure, and it is better made by you than discovered. Platform storage stays exactly as it is, so no file moves and no upload starts failing. |
| **Why it is yours and not engineering's** | Every option is a statement about **whose infrastructure holds whose customers' files**. Choosing (a) commits the platform to per-tenant credentials; choosing (b) withdraws a capability the UI has been advertising. Neither is a defect repair. |
| **Blocks** | **IMPLEMENTATION** of the four `storage_setting` guidance items, which is why they are four of the nine open items in the settings remainder — an instruction for them would describe behaviour that does not happen, and `SettingsChoiceGroupGuidanceTest` pins that silence. |

### J183 — `GAP-531`: two merchant settings controls save a value nothing ever reads

| | |
|---|---|
| **Exact question** | What should happen to a merchant-facing settings control that has **no behaviour**? |
| **State today, both measured by reading every call site** | **(1)** `display_tax_option` is assigned in `TaxOptionController::taxSettings()` and that assignment is the **only** occurrence of the key anywhere in `app/`. **(2)** `site_time_format` has no formatter at all — `Utility::timeFormat()` **does not exist**, and nothing in `app/` formats a time with the stored value. A merchant can choose, save, see a success message, and nothing anywhere behaves differently. Both are pinned by named `DeferredChoiceGuidanceTest` cases, so neither reason can decay into "nobody got round to it". |
| **Options, from `GAP-531`** | (a) **REMOVE** — honest, and a UI removal that drops a field some merchants have already set. (b) **IMPLEMENT** — new behaviour, so a scope decision; for `site_time_format` it means writing the formatter and choosing every surface that would use it. (c) **DISCLOSE** — keep it and say it has no effect yet. |
| **Recommended** | **(a) for `display_tax_option`, (b) for `site_time_format` — they are not the same control and one answer flatters one of them.** `display_tax_option` duplicates a choice `price_type`/`shop_price` already make (ten call sites in `app/` read that pair), so removing it removes a second, contradictory way to say the same thing. `site_time_format` has no duplicate: a merchant choosing 12- or 24-hour is a reasonable thing to want, and the work is one formatter plus a named surface list. |
| **Consequence** | (a) drops a stored field, which is a one-way disclosure. (b) is new scope, small but real, and it must name which surfaces change — a time format applied to half the product is worse than none. |
| **Why it is yours and not engineering's** | (a) and (b) are product calls — remove a merchant-facing capability, or add one — and (c) is the state they are already parked in. **A guidance slice can take none of the three**, which is why the lane raised it rather than writing a sentence. |
| **Blocks** | **IMPLEMENTATION** of two of the nine open settings-guidance items. Nothing else waits. |

**One question for both in the register, two recommendations here, deliberately.** `GAP-531` asks it
once because the decision has the same *shape*; the recommendation splits because the two controls
differ in the one way that matters — whether another control already does the job. Answering them
together would take the cheaper answer for both.

---

## T. Decisions raised by the 2026-12-02 payment-surface accessibility pass

All three come from one lane's measurements over nine first-party payment views, 36 page loads with
`APP_DEBUG=false` forced, and a safe-set viewport recogniser. `GAP-660`…`GAP-664` carry the full
evidence. **The escalation census named all three the moment the rows landed**, which is the
inverted gate added the same day doing its job on its second real case.

### J196 — `GAP-660`: eight VENDORED payment views restrict pinch-zoom, and there is no first-party layout to fix them from

| | |
|---|---|
| **Exact question** | Should the platform **fork** eight vendored payment documents to let a shopper zoom a payment form, or leave them as the vendor ships them? |
| **State today, measured** | Nine **first-party** views restricted zoom and all nine are fixed. Eight **vendored** ones carry the same defect: six under `packages/workdo/Campaigns/src/resources/views/payment/`, one under `Donation`, one under `LotteryPrizes`. **None `@extends` anything** — each is a standalone document with its own `<head>` — so there is no first-party layout where a fix could land. WCAG 2.1 SC 1.4.4 is **level AA**. |
| **Why it is yours** | `CLAUDE.md` §2's safety boundary: *"Do not edit vendored `packages/workdo/` as a shortcut."* An override path exists and is already in use — `resources/views/vendor/<namespace>/payment/…`, with three such overrides in the tree — so the mechanism is not the obstacle. **Forking eight vendored documents is a maintenance commitment**: each becomes a file this project owns and must re-reconcile on every vendor update, on a payment path. |
| **Options** | (a) Override all eight through `resources/views/vendor/…`. (b) Override only those a merchant can actually reach today, and record the rest. (c) Leave them, record the defect, and raise it with the vendor. |
| **Recommended** | **(a).** The edit is one `content` attribute per file, the override mechanism is already proven here, and the alternative leaves a shopper unable to zoom a payment form on eight surfaces — a level-A-adjacent failure on the one page where a mistyped digit costs money. **The cost, stated plainly:** eight more vendored documents this project owns, to re-reconcile whenever those modules update. (c) is the cheapest and leaves the defect live for however long the vendor takes. |
| **Blocks** | **IMPLEMENTATION** of the vendored half only. The nine first-party views ship fixed, and two directory-wide assertions now cover a tenth payment page nobody has written yet. |

### J197 — `GAP-662`: four payment documents render in quirks mode, and the Arabic payment form comes out left-aligned

| | |
|---|---|
| **Exact question** | Should these documents get a doctype and a `dir`, which **moves box sizing and mirrors the layout on a live payment form**, or should quirks mode be recorded and left? |
| **State today, measured** | Four payment documents have **no `<html>` and no doctype** — they begin at `<meta charset>` — and Chromium reports `compatMode: BackCompat`. Probed against a standards-mode twin whose only difference is a prepended `<!DOCTYPE html><html lang dir>`, at 1280px and 375px in both languages: `storefront-nmi`'s inputs compute `border-box` as shipped against `content-box` in the twin, and **the Arabic form renders LTR although it loads `rtl-main-style.css`** — both storefront views do switch stylesheet, measured, but all 18 captures compute `direction: ltr` because no element carries `dir`. In the twin the first label moves `left` 240 → 911 at 1280px and 23 → 223 at 375px. The other five views hardcode `lang="en"` with no `dir`. **Explicitly NOT a reflow failure:** `scrollWidth == clientWidth` at 375px everywhere. |
| **Options** | (a) Add the doctype and `dir` to all nine, and re-capture every payment surface in both languages before and after. (b) Add `dir` only, leaving quirks mode, so the Arabic form reads right-to-left without changing box sizing. (c) Record quirks mode as accepted and leave the Arabic form left-aligned. |
| **Recommended** | **(b) now, (a) when a payment-surface capture round is scheduled.** An Arabic payment form that renders left-to-right is a defect a merchant's own customers meet, and `dir` alone does not touch box sizing, so it is the smaller of the two changes by a wide margin. (a) is correct and larger: it moves control geometry on nine money surfaces, which is exactly the class this project does not change without captures the owner has looked at. |
| **Consequence** | (b) mirrors the Arabic payment form and changes nothing else — measurable in one capture pair. (a) additionally changes every input's computed box model on those documents; nothing says it breaks, and nothing has looked. |
| **Blocks** | **IMPLEMENTATION.** The measurement is complete; the remedy is one decision. |

### J198 — `GAP-664`: a DISCLOSURE, not a question left open — the DPO accent was darkened on engineering's own authority

| | |
|---|---|
| **What was done, and under what authority** | `DPO/pay`'s submit button measured **2.03:1** (white on `rgb(84,199,195)`, 16px/500) against a 4.5 floor, and its `:hover` failed by the same number where a DOM walk structurally cannot see it — it swaps the same two colours, and a contrast ratio is symmetric, **so fixing only the resting state would have read as a discharge**. The lane changed three declarations in that view's own inline `<style>`: `#54C7C3` → `#287B78`, **same hue (177.9°), same saturation (51%)**, lightness 55% → 32%. Rest **5.01:1**, hover **5.01:1**, hover border **5.01:1** (which also clears SC 1.4.11), focus border 2.03 → **5.01:1**. The authority claimed was "change markup and styling", on the ground that leaving a 2.03:1 submit button on a payment form was worse than acting. |
| **Why you are being told rather than asked** | It is a **third party's brand colour on a page that carries their name**. The gateway **logo keeps the exact brand teal** — WCAG exempts logos — and that is *asserted*, so a future palette sweep must fail rather than repaint DPO's mark. But if DPO's brand guidelines mandate the button **fill**, this change is not ours to have made. |
| **The alternative, measured** | Keeping `#54C7C3` exactly and darkening the **ink** instead: `#174544` on the brand teal reads **5.24:1**. One line, same clearance, brand fill preserved. |
| **Recommended** | **Keep the darkened fill unless DPO's guidelines mandate the fill colour**, in which case switch to the dark-teal ink. Either clears the floor; only one of them is a question about somebody else's trademark, and that is why this entry exists. |
| **Blocks** | **NOTHING.** Both options ship today. |
## U. Decisions raised by the 2026-12-02 translation-quality lane

> **RENUMBERED S -> U AT INTEGRATION, 2026-12-02.** Two lanes appended a section `S` on the same
> day, in disjoint worktrees, and git merged both without a conflict in the heading itself — the
> same hazard `OwnerDecisionPackageIntegrityTest` was built for one level up, where two lanes
> numbered an ENTRY `J16`. The decision ids inside are untouched: this is `J230` and `J231`, and
> the commits behind them call this section `S`.


### J230 — should fifteen machine-translated locales ship at all, and will you commission translations for them?

**THIS EXISTS BECAUSE A PASS OVER THE ACTION LABELS MEASURED WHAT THE OTHER FIFTEEN LANGUAGES ACTUALLY
SAY, AND THE ANSWER IS NOT "A FEW ROUGH EDGES".** 72 labels in 15 of the 16 shipped locale files named a
**different action** from the control they sit on. Fixed and ratcheted; the evidence is
`docs/development/evidence/i18n-action-label-pass-2026-12-02.md`. What that pass could not do is decide
whether these locales should be offered in the first place.

**The measurement, so you can decide without re-deriving it.** `resources/lang/language.json` offers
**16** languages in the switcher. Arabic and English are first-class and maintained. The other
**fourteen** carry 2,817 keys each and show a consistent machine-translation signature:

- A **sign-out** control read `Iscriviti` ("sign up") in Italian, `Uitsluiten` ("exclude") in Dutch,
  `Desligar` ("switch off") in Portuguese, `Wycofać się` ("retreat") in Polish, and
  `Выход из строя` — the fixed Russian idiom for a piece of **equipment breaking down**. In all three
  storefront themes that string is the `aria-label` of an icon-only link, so for an Italian
  screen-reader user the **only** name of the sign-out control was "Subscribe".
- The **Enable/Disable** pair on the operator's module screen was the **same word** in Turkish
  (`Etkinleştir`, "enable"), on both the action that disables a module and the badge that says one is
  disabled.
- **Pay** buttons read `le salaire`, `給料`, `loon`, `remuneração`, `løn` — the *noun* pay, as in wages.
- The shopping **cart** became a vehicle, a different one per language: a car (`tr`, `fr`), a
  horse-drawn carriage (`nl`), a **railway track** (`he`), a luggage trolley (`es`), a rail freight
  wagon (`de`).
- `Yes` and `No` on **60 confirm dialogs** are film-subtitle lines, complete with leading hyphens:
  `- Ja, det er jeg.` ("- Yes, I am."), `Nein , nein .`, `- Sì , sì .`, and French `Yes` =
  `Je suis d' accord .` ("I agree .").
- **The central noun of an e-commerce product is wrong in 12 of the 15.** `Order` reads as a sequence,
  a military command or tidiness: French `Le commandement` ("the commandment"), German `Ordnung`,
  Japanese `順番` ("one's turn in a queue"), Russian `Порядок`, Chinese `顺序`. **Arabic, Danish and
  Italian are correct**, which is what makes it a defect rather than a limitation of the languages.
- Separately, first-party strings with no entry in `en.json` or `ar.json` at all render **English on
  the Arabic page** (`GAP-642`). **THAT HALF IS NOW CLOSED AND WAS NEVER THE SIZE THIS ENTRY SAID.**
  Re-censused 2026-12-16 over `app/**`, `resources/views/**` and `themes/**`: **31 live gaps, not
  251** — the `app/` half had gone 211 -> 0 and the view half 40 -> 31 in the fortnight between, in
  OPPOSITE directions. Six of the 31 were a call site asking for a key one trailing space longer, or
  one misspelling, of a key both files already carried, so the Arabic existed and only the call site
  was wrong; **24 strings were genuinely absent and are now written into both catalogues by hand**,
  each term counted against the existing Arabic. So this bullet's share of the decision below is
  **discharged, at 24 strings rather than 251**, and it is ratcheted whole-tree by
  `Tests\Unit\Localisation\FirstPartyKeysAreDeclaredInBothFilesTest`. The figure that reached this
  entry was wrong by a factor of eight, which is the strongest argument in this document for its own
  next sentence. **For the record of what it replaced: that population was measured at 251 when this
  entry was written, and 16 of them were closed on 2026-12-02** — the fourteen exchange messages in `OrderController`
  and the two inspection-setting strings, each written into BOTH catalogues with its terminology
  counted against the existing Arabic rather than chosen. **The figure is deliberately not restated
  here, because nothing asserts it and a duplicated figure is only safe if something checks it** —
  this one would have been silently stale from the moment those sixteen landed. The live count is
  whatever `Tests\Unit\Localisation\StorefrontMessagesAreDeclaredTest` and
  `Tests\Unit\Merchant\ArabicUiCoverageTest` report, and both are green as of 2026-12-02, so the
  remainder is the population those two do not cover rather than a number anyone is tracking.

**What has already been fixed without you.** Every label that named a different *action* — 72 values —
because a control whose word tells a user to do the opposite of what it does is a defect with one
correct answer, not a choice. Each is pinned in
`TranslationFileIntegrityTest::test_the_repaired_action_labels_hold_their_corrected_values` with what
the shipped value meant in English, and
`TranslationFileIntegrityTest::test_no_action_label_carries_the_translation_of_a_different_action`
fails if any future edit puts one action's label on another's control.

**Why this is yours and not engineering's.** Fixing the rest is not a matter of judgement about words —
the standard commercial term exists in all twelve languages — it is a matter of **how much translation
this product buys, for which languages**. That is a market decision. Engineering will not quietly
delete locales from the switcher, and will not sweep twelve languages on one reader's judgement: the
standing rule is that a plausible-looking wrong word is worse than a known gap.

**The options.**

1. **Commission a native-speaker review per locale** for the ~60 remaining control labels
   (`GAP-640`, `GAP-641`, `GAP-643`, `GAP-644`, `GAP-647`, `GAP-648`). **`GAP-642` IS NO LONGER PART
   OF THIS OPTION'S COST** — the "251 untranslated strings" it used to name here were re-measured at
   31 and closed on 2026-12-16, which is the duplicated figure this entry's own bullet above says is
   only safe if something checks it, arriving in the option list four paragraphs below the warning.
   Highest cost, keeps all 16 languages, and is the only option that makes the switcher's offer true.
2. **Ship fewer languages well.** Reduce `language.json` to Arabic and English — both maintained and
   both verified — plus any locale you have a real market for, and commission only those. The removed
   files can stay on disk; a locale absent from `language.json` is simply not offered.
3. **Keep all 16 and fix only the control labels**, locale by locale as a native speaker becomes
   available, accepting that informational strings stay machine-translated. This is the current
   trajectory by default, and the default is what this entry exists to stop being chosen silently.
4. **Mark the fourteen explicitly as community/beta quality in the product**, so the offer is honest
   without buying translations. Needs a string and a place to put it, which is engineering's once you
   choose the wording policy.

**What this does NOT block.** Nothing today. Arabic and English are complete and verified, and the 72
inversions are already fixed. This decides what happens to the other fourteen, and it determines whether
seven gap rows are closed by purchase or by sweep.

**What is NOT being asked.** Not whether to fix the 72 — done. Not which word is right in any language —
that is engineering's with a speaker. Not Arabic (`J231` is a separate and much smaller question about
Spanish).

### J231 — which Spanish does this product speak: `Guardar` or `Salvar`?

**A SMALL QUESTION, RAISED ONLY BECAUSE `es.json` CONTRADICTS ITSELF AND ENGINEERING TAKING IT WOULD BE
INVENTING A PRODUCT RULE.** Measured 2026-12-02: `es.json` gives `Save` as **`Salvar`** and
`Save Changes` as **`Guardar cambios`**. `Save` renders on 13 first-party controls.

**Why it is not simply a defect.** `Salvar` is the *rescue* sense of save — the reason it reads oddly on
a button — but it is live usage for saving files in parts of Latin America. `Guardar` is the software
sense in peninsular Spanish and the more common choice in most Latin American style guides. **Both are
real Spanish for the action**, so unlike `GAP-640`'s twelve locales there is no single correct word to
look up; the answer follows from **which market the product addresses**, and it recurs across `es.json`
rather than at this one key.

**The options.**

1. **`Guardar` throughout** — the broader convention, and it makes the file self-consistent with the
   `Save Changes` value already shipped.
2. **`Salvar` throughout**, if the target market is one where that is the idiom.
3. **Name the Spanish variant once** (`es-ES` vs `es-419`) and let engineering apply it to this and
   every future Spanish string. This is the answer that stops the question recurring, and it is the one
   engineering would most like.

**What it blocks:** nothing. The shipped value is understood either way. `GAP-646` stays open against
this entry rather than being closed on engineering's taste.


## V. Decisions raised by the 2026-12-02 refund-rails lane

> **MOVED HERE AT INTEGRATION, 2026-12-02, AND THE REASON IS THE RATCHET WORKING.** The lane wrote
> both entries in `docs/development/phase-4/PHASE-04-REFUND-RAILS-OWNER-QUESTIONS.md` and
> deliberately did NOT add them here, because a new `### J<n>` heading moves this document's
> declared and open counts, which `OwnerDecisionBriefQuotesMeasuredFiguresTest` asserts the brief
> quotes — a counter the lane's brief forbade it to touch. It refused rather than evading, and the
> integrator moved the text and re-derived the three figures once. The text below is the
> authoritative version; the phase-4 document is the lane's evidence record and says so.

### `J260` — a whole-order return on an order with NO recorded payment is capped at the written-down total. Should the merchant be told so?

**It is a WORDING question with a money consequence, not a money question.** The figure is already
decided by `J39` and `J7` and is not being re-opened here.

`J49`(B) is implemented: a whole return made through `Order::product_return()` is now treated as a
whole-order return, so it carries the shipping and the tax. **Measured** on the canonical
500 goods / 20 shipping / 20 tax order with every line returned through that door:

| population | before | after |
|---|---|---|
| a `store_order_financials` row recording 540.00 paid | ceiling **40.00** | ceiling **540.00** |
| **no** financial row at all | ceiling **40.00** | ceiling **40.00** — unchanged |

The first row is the fix: a **500.00 shortfall** to a customer who returned everything, closed. The
second is deliberately **not** closed, and the reason is the owner's own two sentences. `J39` ends
*"Never refund more than the eligible amount actually paid"*, and `J7` says *"Do not automatically
settle an amount that cannot be justified by authoritative payment evidence."* With no ledger figure
the only stand-in is the order's stored total — which the return itself wrote down — and **nothing on
an `orders` row distinguishes a COD order (whose driver collects what is still owed, so the
written-down total IS what arrived) from a card order (collected in full, up front, so it is not).**

Raising it was the first form of the fix, and an existing test caught it:
`RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`
drives a COD order whose driver collected 240.00, and the reconstructed total made the bound 540.00
— admitting more than twice what was taken.

**So the engineering is settled and the gap is in what the merchant is told.** Today they get the
generic ceiling refusal. The entitlement now reports both figures (`order_total` 540.00 from
`TOTAL_BEFORE_LINE_RETURNS`, `order_total_recorded` 40.00), so a sentence is one line of work.

**The options.**

1. **Say nothing** — the shipped behaviour. Zero work, and the merchant hits a silent dead end on an
   order whose goods all came back. This is the `GAP-316` failure mode: a refusal naming the only
   thing they cannot change while withholding the only thing they can.
2. **Tell them, and name the remedy**: *"this order records no payment, so the refund is limited to
   the amount still outstanding; record the payment against the order to refund what was paid."*
   Recording the payment is a route they already have, and it is what moves the ceiling to 540.00.
   **Engineering's preference**, because the figure does not change and the dead end stops being
   silent.
3. **Raise the ceiling for this population too** — pays out the full 540.00 with no payment evidence.
   Named for completeness; it is the one that contradicts `J39`'s last sentence.

**What it blocks:** nothing. Option 2 is a translated sentence on an existing refusal arm.

---

### `J261` — which gateways are contractually in use, so a refund rail can name the original captured payment?

> **CORRECTED 2026-12-13, lane f-payments — THE PREMISE BELOW IS STALE AND IT IS STALE IN THE
> DIRECTION THAT UNDERSTATES WHAT SHIPS. THE QUESTION ITSELF IS UNCHANGED AND STILL OPEN.** When this
> section was written the registry held no drivers, and the paragraphs below say so (*"it is
> **empty**"*, *"The intersection is empty"*, *"A Stripe driver written today would have nothing to
> pass"*). Since then a refund rail has been built for every gateway whose refund contract is
> installed here and whose capture is nameable — the live list is
> `RefundDriverRegistry::paymentTypes()` and is deliberately **not** restated here, because a count
> written in prose beside a list that moves is this repository's most-repeated documentation defect.
> Three things follow, and the third is why the question stays open:
>
> 1. **An approved refund on an order paid through one of those gateways now really creates a refund
>    at the provider.** The blocker this section recorded was not a credential: it was a capture
>    reference this platform was HANDED and dropped, at a different point for each gateway. Each rail
>    was a reading task, and `CaptureHandoff` + `order_gateway_references` is where the reference now
>    lands. **Each rail still ships inert** — it is reachable only for a store with that provider
>    configured AND an order whose reference was recorded, which only orders placed after each rail
>    can have.
> 2. **The remaining gateways are now refused for FOUR measured reasons rather than one**, which is
>    what `RefundDriverRegistry::unsupportedMatrix()` publishes: no refund contract in this repository
>    at all (the default — `coingate`'s real position, its installed SDK having no refund method
>    anywhere); **no capture taken on the storefront leg at all** (`paypal` — `GAP-483`, and the
>    consequence there is larger than refunds: the shopper is never charged); retired by owner
>    decision (`yookassa`, `payhere`); or a capture reference recorded with no contract to name it to
>    (`khalti`, `cinetpay`, `Tap`, `benefit`).
> 3. **`J261` IS STILL THE QUESTION, AND `GAP-483` HAS JOINED IT.** Naming the gateways in
>    contractual use is what says which of these rails matter, which residuals need a provider
>    answer (two rails have no provider-side idempotency and no refunded-so-far total, so the only
>    guard against a second payout is this platform's own entitlement cap, and a refund a merchant
>    makes by hand in the provider's console is invisible to it), and whether the PayPal capture
>    should be taken at all. **The mandatory independent financial review has not been waived.**
> `P04-P6-05` in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` carries the per-rail measurements.


**This is the single input that unblocks `I6`, and it is not a schema question first — it may be
answerable with no migration at all.**

The `I6` ruling refused a deferral and asked for *"supported refund rails … Respect provider
capabilities, original captured payments"*. The rail is built — `RefundDriver`, `RefundOutcome`,
`RefundDriverRegistry`, and `hasGatewayRefundDriver()` is a real lookup rather than a literal — and
it is **empty**, for a measured reason with two axes:

* **Ten gateways have a refund contract available in this repository**, because the provider's own
  SDK is an installed composer dependency: stripe, mollie, braintree, midtrans, xendit, iyzipay,
  authorizenet, yookassa, paypal, coingate. An SDK shipped by the provider *is* the provider's
  documented contract, so a driver against one invents nothing.
* **Three rails record the provider's own capture identifier**, measured from
  `GuardsGatewayReturn::gatewayTransactionIdentity()`, the single producer of
  `order_gateway_references.reference`: khalti (`payload.token`), cinetpay (`cpm_trans_id`) and the
  shared storefront return (`tap_id`, supplied only by the Tap and benefit rails). Every other rail
  — five other claim labels, and 26 of the 28 `PaymentService::process*` methods behind
  `storefront-return` — records `checkout:<nonce>`, **this server's own nonce**, which names no
  payment at any provider. `orders` carries no gateway reference of any kind.

**The intersection is empty.** A Stripe driver written today would have nothing to pass as
`payment_intent` or `charge`; a Tap driver has an identifier and no contract here to use it with.
That is `I6`'s *"Missing credentials or provider capabilities are genuine dependencies"*, as a
measurement, and `GatewayRefundRailTest::test_the_refund_contracts_and_the_identifiable_captures_do_not_intersect`
asserts it as a set relation so it cannot decay.

**What is being asked:** name the gateways actually in contractual use. Most gateway returns already
*carry* a transaction identifier in the request; the platform does not read it, because reading an
unused rail's field would be guessing at a contract. For a named gateway that question becomes
answerable from its own integration document, and a driver follows. **No gateway was contacted and
none may be.**

**The options.**

1. **Name the live gateways** (engineering's preference). For each, its integration document supplies
   the refund endpoint, field names, amount unit, idempotency semantics and partial-refund support,
   and the capture identifier can be read at the return without a schema change.
2. **Persist a provider capture identifier for every rail** — a schema decision, and therefore a
   persistent migration, which is reserved to the owner.
3. **Leave it** — the rail stays empty, every online refund stays `Accept` rather than `Refunded`,
   and a merchant refunding a card payment does it in the gateway's own console with the platform
   holding no record. `orders.final_price`, the merchant's wallet and the settlement figures all stay
   at the pre-refund amount for a refund that really happened, and the divergence grows with volume.

**One thing is settled either way and needs no ruling:** nothing is ever labelled refunded without
the provider's own reference. `RefundOutcome` cannot be constructed as settled without one, and
`settlementStatusFor()` additionally requires a live driver at the moment the status is written.

**What it blocks:** `P04-P6-05` / `GAP-141` implementation, and the verification half of it.
---

## W. The decision raised by the 2026-12-02 referral build (`J37`)

> **RENUMBERED V -> W AT INTEGRATION, 2026-12-02.** Two lanes appended a section `V` on the same
> day, in disjoint worktrees — the SECOND time this has happened here, after the two `S` sections
> that became `S` and `U`. The decision id inside is untouched: this is `J310`, and the lane's own
> commits call this section `V`. The pattern is now established rather than accidental, so the
> fix belongs in the lanes' reserved blocks: a lane owns a disjoint range of decision IDS but
> nothing allocates SECTION LETTERS, and git merges two identical `## V` headings without a
> conflict in the heading itself. The next allocation scheme should reserve letters with the ids.

### J310 — `MKT-006`: may reversing a referral commission drive a referrer's balance below zero?

**THE ONLY MONETARY QUESTION `J37`'s RECOVERY COULD NOT ANSWER, AND IT IS NARROW ON PURPOSE.** The
approved reward rules were recovered from `docs/development/master-plan/` before anything was built,
and the whole of what the plan says about rewards is three sentences, quoted verbatim:

| id | recovered text | English |
|---|---|---|
| `MKT-005` | «نقاط ولاء وVIP وإحالات مع سجل حركات» | loyalty points, VIP and referrals, with a transaction log |
| `MKT-006` | «عكس المكافآت عند الإلغاء والاسترداد» | reverse rewards on cancellation and refund |
| `CUST-002` | «عزل العناوين والطلبات والمفضلة والولاء» | isolate addresses, orders, wishlists and loyalty |

plus the Phase 05 objective's constraint, «دون إنشاء نظام محاسبي موازٍ» — *without creating a parallel
accounting system*. **Measured across both recovered texts and the decision register: not one
percentage, threshold, tier or currency amount appears anywhere.** So the plan names the mechanism
and leaves every value open — which is why the reward percentage is the MERCHANT'S, in their own
`affiliate_settings` row, with `is_enable` defaulting to `0` so a merchant who has not switched a
referral programme on does not have one. Nothing was invented, and nothing is rewarded today.

**THE GAP.** `MKT-006` says to reverse a reward on cancellation and refund. It does not say what to
do when there is nothing left to reverse — and there often will not be, because a referrer can
request a payout, so by the time an order is cancelled the commission may already have left.

**The two answers cost different things, and neither is engineering's to pick.**

1. **Clamp at zero** — the shipped behaviour. The balance stops at zero and the un-recoverable
   remainder is **recorded** in `audit_logs` under `referral.commission.shortfall`, with the amount
   granted, the amount recovered and the cause. The platform or the merchant absorbs the difference.
2. **Allow a negative balance** — `config('referrals.allow_negative_balance')`, which ships `null`
   and is compared with `=== true` so no truthy string can switch it on by accident. The product
   then asserts a **debt against a shopper**, which is a claim on a person rather than a bookkeeping
   entry, and the next commission they earn silently pays it off.

**Engineering recommends the shipped default — the clamp — and recommends it weakly**, because it is
the one that asserts nothing against a person, not because it is right. It is also the one that
quietly costs money, and that is exactly why the shortfall is written down rather than forgiven: the
decision should be taken with a figure. **A third answer nobody has priced** is to chase the
shortfall against the referrer's future earnings without a negative balance — which is option 2 in
substance with better manners, and is more engineering than either.

**What it blocks:** nothing today. The referral programme is inert everywhere
(`affiliate_settings.is_enable` defaults to `0`), so no commission has been granted and no reversal
has run. The question becomes live the first time a merchant switches a programme on, and it is
cheaper to answer before that than after.

**Status: OPEN.** `Blocks: IMPLEMENTATION` only in the narrow sense that option 2 is one
configuration line and option 3 is a slice; the mechanism, the log, the reversal and the shortfall
record all ship.

## X. The decision raised by the 2026-12-02 multilingual-SEO build (`J112`/`J113`)

> **ADDED AT INTEGRATION, 2026-12-02, AS SECTION `X`.** The lane wrote this entry out in full and
> deliberately did not lodge it, because a new `### J<n>` heading moves this document's declared and
> open counts, which a CI gate asserts the brief quotes. Third lane in two days to refuse rather than
> evade, and third time the letter had to be allocated here rather than by the lane — `V` collided
> once already today.

### J300 — `P03-MP-01(b)`: the platform sitemap index publishes the roster of active stores, and there is no opt-out

**Nothing is blocked.** This ships as built; every option below is additive afterwards and none moves
a URL. The entry exists because the artifact your `J113` ruling selected has a consequence `J113`
itself did not state, and it is a product consequence rather than a technical one.

**What was built, and why it had to be this.** Your ruling named *"tenant-aware sitemaps"* and refused
the not-applicable close, which selects `J113`'s option 1. A `Sitemap:` directive takes exactly **one**
absolute URL and a crawler reads `robots.txt` only from the origin root, so the only construct by
which one shared file can speak for many tenants on a path-based host is a sitemap **index** whose
members are the per-tenant documents. `GET /sitemap.xml` is therefore a `<sitemapindex>` listing the
official site's own sitemap and `host/{slug}/sitemap.xml` for every store whose `is_active` is 1.

**The consequence.** The complete list of active merchant storefronts is now a machine-readable
document at a well-known URL. **No page becomes reachable that was not already reachable:** every
storefront is public and indexable today, and a crawler following links already finds them. What
changes is that the *roster* is published in one place, so a competitor, a scraper or a journalist
can enumerate every live shop with one request instead of discovering them.

**The options.**

1. **No opt-out — what ships.** Every active store is listed. Maximum discoverability, which is the
   point of the requirement; the roster is public as a side effect.
2. **A per-store merchant setting.** A quiet shop is left out of the index while its own
   `host/{slug}/sitemap.xml` keeps being served and keeps working in Search Console. Needs a stored
   flag, so a **persistent migration**, which is yours to authorise.
3. **An operator-level exclusion list.** The same mechanism controlled by you rather than the
   merchant — useful for staging, demo and internal stores, which today are listed if they are active.

**What engineering can say.** 2 and 3 are the same column with a different writer and both are small;
neither is needed for the requirement. A store that must not appear today has one existing lever —
`is_active = 0` excludes it, because its own sitemap 404s and an index must not advertise a dead
document — but that also switches the shop off, so it is not a visibility control.

**INTEGRATOR'S RECOMMENDATION, added because the lane wrote none and the directive asks for one per
decision: option 3, implemented as a CONFIG list that ships empty.** It is the only option that
addresses a concrete problem rather than a speculative one. The speculative half — a competitor
enumerating live shops — costs little, because the shops are already public and a crawler already
finds them by following links; publishing the roster changes the effort, not the access. The concrete
half is that **staging, demo and internal stores are advertised to search engines today if their
`is_active` is 1**, and that is a real defect the moment one exists. As a config list it needs **no
migration**, so it is inside the development-and-test authority this message already gives, it ships
empty so behaviour is identical to option 1 until you put something in it, and it follows the
configurable-and-unset shape three other slices in this batch already use. **Option 2 stays open as a
separate question**, because a per-store merchant flag is a stored column and therefore yours; and it
is the one to choose if the ask ever becomes "merchants should control their own visibility" rather
than "the platform should not advertise its own test shops".

**Status: OPEN. Blocks: NOTHING.**

## Y. Decisions raised by the 2026-12-02 sales-channels build (§04-G, `CHAN-001`-`CHAN-004`)

> **SECTION HEADER ADDED AT INTEGRATION, 2026-12-02.** The lane appended these five entries with no
> `##` section of its own, so they would have landed inside whichever section happened to precede
> them. Fourth allocation of a section letter at integration in two days, after `V` collided and `W`
> and `X` were assigned here: a lane owns a disjoint range of decision IDS and nothing allocates
> LETTERS, which is now a standing defect in the scheme rather than an accident.

### J290 — `P04-CH-01` / §04-G obligation 2: may a channel overwrite a merchant's price, stock and publication status? (TODAY IT CAN, and the mechanism to stop it now exists)

**You refused the reduction and the obligation is built. This is the one decision inside it that is
yours, and it is live rather than hypothetical.**

**What I measured, on 2026-12-02, before writing anything.** `P04-CH-01`'s row records obligation 2
as *"ONE-WAY ONLY … with no outward write there is no data-ownership rule to govern"*. That is true
of the OUTBOUND direction and it is half the obligation. The INBOUND direction exists and was
ungoverned:

| door | what a channel payload overwrote |
|---|---|
| `ShopifyProductController::edit()` (re-sync of an already-imported product) | `price`, `product_stock`, `status = 1`, `track_stock`, `stock_order_status` |
| `WoocomProductController::edit()` | `product_stock`, `price` |
| `ZidProcessEvents::saveOrder()` | every mapped field, with ONE implicit rule — a comment saying it preserves `parcel_status` |

So a merchant who edits a product's price in Store Syria and then re-syncs it from Shopify gets
Shopify's price. And `status = 1` is unconditional: a product the merchant had **withdrawn from
sale** is republished by the sync.

**What is built, and what it does today.** `App\Support\Channels\ChannelDataOwnership` states the
rule in one place, and both resync doors and the Zid importer now consult it. It has two parts:

- an **absolute** set no channel may ever write — `products.store_id`, `created_by`, `cost_price`,
  `name_normalised`, and `zid_orders`' parcel bookkeeping. This needs no decision from you:
  tenancy is not a sync subject and `cost_price` is your merchants' own margin. It is enforced now.
- a **declared** set — price, sale price, stock, publication status, the stock toggles — whose owner
  is a per-channel setting, `sales_channels.catalogue_authority`.

**NOTHING CHANGES UNTIL YOU SAY SO, and that is deliberate.** The assumed authority for a channel the
registry does not know is the **channel's**, and the registry is a development-and-test-only
migration, so in production no channel is registered and every field those doors wrote they still
write. That is asserted by a test that must never be weakened
(`ChannelDataOwnershipTest::test_an_unregistered_channel_keeps_todays_behaviour_and_writes_every_field`).
A channel registered through the registry defaults the other way and the merchant's figures stand.

**What is needed.** Which default is right.

1. **Leave it as it is** — the channel is the authority unless a merchant says otherwise. Keeps
   today's behaviour exactly; a merchant's price edit is still silently lost on the next re-sync, and
   a withdrawn product is still republished.
2. **Flip the default to the platform** — a re-sync updates copy, images and attributes and leaves
   price, stock and publication alone unless the merchant hands them to the channel. This is a
   **material change to prices and stock**, which your standing rules reserve to you, and it changes
   what existing merchants' imports do on the next run.
3. **Split it** — the platform owns `status` (so a withdrawal is never undone) and the channel keeps
   price and stock. The republication is the half with no plausible upside: a merchant who takes a
   product off sale did so on purpose.

**Recommendation.** Take option **3**, the split: the platform owns `status`, the channel keeps price
and stock. Grounded in the measurement rather than in taste — the republication has no plausible
upside (a merchant who takes a product off sale did so on purpose, and `status = 1` is assigned
unconditionally, so the sync undoes it on every run), while price and stock are the fields a merchant
*chose* a channel integration in order to receive, and flipping those changes what every existing
import does the next time it runs. **The consequence, with its cost:** a merchant's price edit is
still silently lost on the next re-sync, which is a product limitation you would be accepting rather
than a defect being fixed; and `status` becoming platform-owned means a product the merchant withdrew
stays withdrawn even when the channel believes it is live, so the two systems can disagree visibly —
which is better than disagreeing silently, and is what obligation 3's conflict report is for.

**What it blocks:** nothing is waiting on this to ship. The rule, both doors and 36 tests are in
place, so your answer is a one-line change to one constant plus inverting one test. `Blocks: NOTHING`.

### J291 — §04-G obligation 2: what should happen when an outbound channel push fails halfway?

`ChannelOutboundSync::push()` makes **one attempt and reports what happened**. No retry, no queue, no
idempotency key — because a retried write to a third party's catalogue can duplicate a product there,
and I will not choose that on your behalf.

**What is needed.** Whether an outbound push should be retried, on what schedule, and whether a
duplicate on the channel's side is an acceptable cost of a retry. If the answer is "retry", the
provider's own idempotency facility is the mechanism and it needs the credential in `J293` to be
exercised at all.

**Recommendation.** **No retry.** One attempt, reported, with the failure visible — which is what is
built. Grounded in the asymmetry: an unsent price can be sent again by hand, while a duplicated
product on a merchant's Shopify storefront is theirs to clean up and may already have been bought.
Revisit it if `J292` ever makes pushes automatic, because a scheduled pusher that never retries
diverges quietly. **The cost:** a transient network failure leaves the channel's price stale until
the next push, and nothing tells the merchant.

**What it blocks:** nothing today, because nothing calls `push()` (see `J292`). `Blocks: NOTHING`.

### J292 — §04-G obligation 2: who triggers an outbound push, and when?

The governed push door is built and **no route, command or listener calls it.** A merchant-facing
"publish to channel" surface belongs to a UI phase, and a scheduled pusher changes what a third
party's catalogue says on its own timetable, which is a product decision.

**What is needed.** One of: a merchant action (a button on the product, pushing on demand); a
scheduled sweep (and how often); or neither for now, in which case the capability stays available to
the next phase and this entry records that it was a decision rather than an omission.

**Recommendation.** A **merchant action**, not a schedule. Grounded in `EX-009`/`EX-010`'s direction —
both bound *how* an integration may ship rather than removing it — and in the fact that a merchant
pressing a button knows a third party's catalogue is about to change, while a sweep changes it on a
timetable nobody is watching. **The cost:** per-channel prices do not propagate until somebody acts,
so a merchant who sets one and forgets will find the channel still selling at the old price.

**What it blocks:** the per-channel price can be recorded and cannot yet leave the platform. Phase
04's own deliverable is engines with tests, so the obligation is met at that level either way.
`Blocks: NOTHING in this phase`.

### J293 — §04-G obligation 2: a Shopify token with `write_products`, so the outbound half can be verified against a real provider

**This is the one genuinely credential-dependent item in §04-G, and it is separated from missing code
exactly as you asked.**

- **MISSING CODE — now written.** `ShopifyAdminApi` had no outward write at all (it set
  `CURLOPT_CUSTOMREQUEST => 'GET'`). `ShopifyAdminApi::write()` exists, shares the read path's SSRF
  posture (the address judged before the handle is built, the connection pinned, redirects refused,
  a deadline), and is driven by 19 tests through the governed door.
- **CREDENTIAL-DEPENDENT — still unverified.** What no test here can establish is the provider's
  ANSWER: that Shopify accepts the payload, that the scope is sufficient, that the price lands on the
  variant rather than the product. That needs a real shop and a token with `write_products`. No such
  token exists in this repository or in this container, and the door refuses with
  `refused_no_verified_credential`, naming it.

**What is needed.** Either a development Shopify shop and a token with `write_products` that
engineering may use for a one-off verification, or an instruction that the outbound half ships
unverified against the provider and the refusal stands as the shipped behaviour.

**Recommendation.** Provide a **development shop and a scoped token**, for a one-off verification
only. Grounded in what the tests cannot reach: every refusal and the whole governed path are driven,
and what is unverified is the provider's answer — whether the price lands on the variant rather than
the product is the sort of thing only a real call settles, and the sort of thing that is otherwise
discovered in production. **The cost:** a credential enters the project's environment and must be
rotated afterwards, which is why the request is for a development shop and not a live one.

**What it blocks:** the provider-side verification of obligation 2's outbound half, and nothing else.
`Blocks: VERIFICATION`.

### J294 — §04-G obligations 3 and 4: no column ties a channel store to a Store Syria merchant, and that is what keeps three channel surfaces operator-only

**A structural gap, measured and not a defect in anything built.** `zid_orders.store_id` is **Zid's
own** store identifier, and `zid_stores` links it to a Delivery Syria account rather than to a
`stores.id`. There is no column against which an ownership predicate could be written, which is
already why the two `/zid/{storeId}/…` routes are operator-only (`P1-SEC-18` F7).

Three things follow, and all three are honoured in code rather than left to be discovered:

1. `ChannelOrderConflicts` (obligation 3) reads every connected channel store's orders with no tenant
   predicate **because none can be written**, so any surface over it must stay operator-only.
2. the external-order ledger (obligation 4) records `store_id = NULL` for a Zid import, and its
   merchant-scoped reader shows such a row to **nobody** rather than to everybody.
3. an outbound push cannot be authorised per store for Zid, even though its client CAN post — so the
   refusal there is `refused_no_provider_write_capability` with the reason named, not a credential
   problem.

**What is needed.** Whether a column tying a channel store to a Store Syria store should be added. It
is a change to a live integration's data model and it needs a backfill decision for the Zid stores
already connected, which is why it is yours rather than engineering's.

**Recommendation.** **Add the column**, and do not backfill automatically. Grounded in the three
things it unblocks all being merchant-facing and all stopped at the same wall, and in the backfill
being the only risky half: a wrong guess about which merchant owns a connected Zid store would show
one merchant another's orders, which is the exposure the operator-only boundary exists to prevent.
So — the column nullable, written on the next OAuth install, and existing stores left NULL and
operator-only until a human maps them. **The cost:** merchants who connected Zid before the change
get nothing new until somebody maps their store by hand, and the ledger's merchant reader goes on
showing them nothing: correct, and unhelpful.

**What it blocks:** a merchant-facing channel-conflict report, a merchant-facing channel order list,
and per-store outbound sync for Zid. Everything in those three is built to the operator-only
boundary and no further. `Blocks: FEATURE`.

## Z. The decision raised by the 2026-12-02 Flutter build (`J51`/`J50`/`J12`)

> **ADDED AT INTEGRATION, 2026-12-02.** Raised in the Flutter repository, where the lane wrote it into
> its own lane document because this package lives in the Laravel repository and a lane may not move
> the counters a CI gate asserts. Fifth section letter allocated here in two days.

### J360 — the three wallet STATUS values diverge from the web too, and unifying them re-words every order surface

**`J12` is executed and this is what it did not cover.** The nine wallet TYPE values now follow
`resources/lang/ar.json`; seven moved. The three wallet STATUS values were measured in the same pass
and diverge as well:

| key | the app says | the web says |
|---|---|---|
| `pending` | قيد الانتظار | **معلق** |
| `completed` | مكتمل | مكتمل — agrees |
| `cancelled` | ملغى | **تم إلغاؤه** |

**Why this is a separate decision rather than more of `J12`.** These are **not** wallet-specific keys.
`pending` and `cancelled` are read across the app's order surfaces — status pills, filter chips, detail
screens — so unifying them re-words a shipped, user-visible label on **every order screen of a released
client**. That blast radius was not in front of you when `J12` was ruled on, and `J12`'s own cost note
(*"needs a coordinated Flutter release with Arabic captures"*) applies with more force here. Only two
values actually move.

**The options.**

1. **Unify now on the web wording**, accepting the app-wide re-word. **The lane's recommendation and
   mine**, for `J12`'s own reason: the cost rises every release the divergence survives, and two
   values is as small as this ever gets. As its own slice, with before/after Arabic captures of the
   order list, the order detail and the filter chips.
2. **Unify only the wallet card's rendering**, leaving the shared keys. This produces **two Arabic
   words for one state inside one app**, which is the condition `J12` was raised to end — so it buys
   consistency on one screen by creating the original defect somewhere else.
3. **Accept the divergence.** Free, and the merchant reads one word in the panel and another in the app
   for the same state.

**What it blocks:** nothing. **Status: OPEN.** This is a question with a recommended answer, not a
deferral.

## AA. Decisions raised by the 2026-12-02 COD settlement build (`J57`, `H4`)

> **SECTION HEADER ADDED AT INTEGRATION, 2026-12-02 — the FIFTH allocated here in two days, and the
> letters have now run past `Z`.** The scheme reserves disjoint ranges of decision IDS per lane and
> allocates no letters at all, so every lane that appends a section picks one that another lane has
> already taken. Recorded here rather than fixed because renumbering the existing sections would
> move every cross-reference to them.

### J270 — `J57` follow-on: what counts as *authoritative* cash-collection evidence, and may a merchant self-attest a courier's collection?

> **RULED BY THE OWNER ON 2026-12-03, AND IMPLEMENTED. The ruling is quoted verbatim in
> `OWNER-RULINGS-2026-12-03.md` §27.2; this block is the implementation status, which that file says
> belongs here. The question text below is preserved unchanged, because the ruling answers it and a
> reader needs to see what was asked.**
>
> **WHAT THE RULING DID *NOT* DO, FIRST, BECAUSE IT IS THE COUNTER-INTUITIVE PART.** It named **no
> evidence kinds**, so `config('cod.authoritative_evidence')` still ships with all three cells
> empty and an empty cell still means the approved minimum. *"Do not invent provider-specific
> evidence identifiers without the actual provider contract"* forbids filling one, and no contract
> exists. So the question *"which kinds are authoritative"* is **still the owner's, still blocked on
> a provider contract**, and `CodEvidenceDecisionTest` is NOT inverted.
>
> **WHAT IT DID ANSWER, AND WHAT LANDED.** The ruling replaced the single question with two
> narrower ones, each of which is answerable without a provider:
>
> 1. **Is the evidence a traceable REFERENCE, rather than arbitrary text?**
>    `config('cod.evidence_reference_digits')`, keyed per collector, enforced at the WRITE door
>    (`CodCollectionService::rejectionReason()`) **and** at the settlement read
>    (`CodSettlementRule::evidenceCarriesATraceableReference()`). The write door is not optional:
>    the draft schema has `unique('order_id')`, so an event with untraceable evidence would occupy
>    the order's one slot for ever and the merchant could never record the real reference.
>    **The default is 1 digit and that is a judgement, recorded as one** — a draft shipped 3 on a
>    claimed measurement that turned out to be false (this platform issues no fixed-width
>    reference; `orders.id` really is `1` on a new store), and with the floor at the write door an
>    over-high default refuses a merchant whose genuine receipt is short. The key's own header
>    states plainly that a digit run **is not proof**; what bears the money is (2).
> 2. **Is the collection ATTRIBUTABLE to somebody who could attest it?**
>    `CodSettlementRule::collectorAuthorityRefusal()`, which is **option D** of §AG's table below.
>    A merchant collection must be entered from the merchant panel; a courier collection must be
>    entered by that courier, who must be the courier `orders.deliveryboy_id` names; a
>    `delivery_company` collection cannot settle at all while
>    `config('cod.settling_collectors.delivery_company')` is false, because there is no verified
>    company to attribute evidence to and no integration to receive it from.
>
> **THE COURIER SURFACE THE RULING ASKED FOR EXISTS**:
> `POST api/admin/cod-collection-confirm` (`Api\CodCourierConfirmationController`), which takes
> **no** collector type, collector id, recorder or store from its caller — all four are literals or
> come from `auth('deliveryboy')` and the order row. *"Where required, implement the missing
> authorized courier confirmation surface."*
>
> **AND A NEW STORED FIELD WAS NEEDED**: `cod_collection_events.recorded_by_type`, because
> `recorded_by` is a bare id and the `users` / `delivery_boys` id spaces collide — they have already
> collided once in this codebase. The column is on the GATE F draft, is REQUIRED by the service, and
> its vocabulary is `CodCollectionService::RECORDER_TYPES`.
>
> **WHAT THE RULING AUTHORISED ON THE XSS SIDE** — *"Resolve destructive evidence-text processing
> through the approved security architecture without weakening XSS protection"* — is a ONE-KEY
> exemption, `XSS::PRESERVED_KEYS = ['evidence']`, whose safety premise (nothing renders the field
> unescaped) is asserted in both directions by
> `Tests\Unit\Security\CodEvidenceIsNeverRenderedRawTest`. That is the staged retirement `J440`
> authorises, not the global removal it forbids. The mechanical note in §AG below, which said the
> field *"is not exempt"*, is corrected there.
>
> **WHAT IS STILL OUTSTANDING AND IS NOT ENGINEERING'S**: the ruling's *"Mandatory independent
> financial and security review applies"*, and the GATE F promotion of the draft, which is the
> owner's and is a persistent migration on a money path.
>
> **A DEFECT THIS IMPLEMENTATION INTRODUCED AND THE SUITE CAUGHT**, recorded because it is the kind
> a refusal-only suite cannot see: `OrderFinancialService::markFinancialAsPaid()` builds a synthetic
> order from a four-column raw read, so the new assignment check read "assigned to nobody" and
> **every legitimate courier credit on the platform would have been refused**. Four red cases in
> `CodCollectionAndRemittanceSeparationTest` reported it; `deliveryboy_id` joined that projection.
> Fail-closed defects on a money path are the ones a suite of refusals passes over in silence.

**`J57` is BUILT. This is the one narrow thing your own words did not settle, presented separately exactly as
you asked.** No work is waiting on it; the workflow ships and enforces the approved minimum.

**What your decision of 2026-10-24 already settles, and is therefore enforced in code and not configurable.**
It names the event's four fields — *"recording the collector (merchant, courier or delivery company),
collection amount, time and supporting evidence"* — so the collector's type and identity, the amount, the time
and the **presence** of supporting evidence are all enforced by `CodCollectionService::refusalFor()`. A
collection that does not settle the order total is refused; a fourth collector type is refused; an event
against a non-COD order is refused.

**What it does not settle.** It says evidence must EXIST. `J57` then raised the bar in one word —
*"authoritative"* — without saying which kinds are. `CodCollectionService`'s own docblock had already drawn
that boundary before either ruling: *"What counts as sufficient is the owner's to define per store; that it
EXISTS is enforced here."*

**So the decision has a home and the home ships EMPTY.** `config('cod.authoritative_evidence')` has one cell
per collector type — `merchant`, `courier`, `delivery_company` — and all three are `[]`. **An empty cell means
the approved minimum: evidence present and non-empty, your 2026-10-24 wording and not one word more.** A cell
you fill tightens it: the event's evidence must then name one of the listed kinds for that collector.
`CodEvidenceDecisionTest` asserts all three cells are empty, that an empty cell admits any present evidence,
and — in the other direction — that a filled cell really does refuse evidence of another kind and does not
leak across collectors. **Engineering has filled nothing**, because filling a cell is inventing collection
policy, which `J57` forbids in terms.

**Why empty means the minimum rather than deny, since the sibling pattern is the opposite.**
`config('kyc.document_kinds')` ships empty and empty means DENY, because there no decision existed about
collecting identity documents at all. Here a decision DOES exist and it approves presence-checked evidence, so
denying would withhold something you already authorised and would make the whole workflow inert — the
closure-by-disablement you refused. The default-deny in this workflow is on the **money** instead and is not
configurable: no COD order credits a wallet without a verified collection event, whatever this file says.

**The second half of the same question, and it is smaller.** Your decision names who may **collect**; it says
nothing about who may **record**. The recording door therefore reuses the platform's existing authorisation
for an order write — `Manage Order`, through `OrderPolicy::recordCashCollection()`, operator-first and
tenant-scoped — and `recorded_by` is captured from the session separately from `collector_id`, so the
collector-liability trail you asked to keep survives. **What is unanswered is whether a merchant may record a
COURIER's collection on their own say-so**, which is what that authorisation currently permits. A tighter
reading would require the courier's own credential; a looser one is what ships.

**Recommendation.** Engineering recommends **nothing on which evidence kinds count** — choosing them is
inventing collection policy. On the second half, engineering recommends leaving it as it ships (a `Manage
Order` holder may record any collector's collection) **until you say otherwise**, because the alternative
needs a courier-facing credential this platform does not have and the event already records who entered it.
`Blocks: NOTHING` — the workflow ships and enforces the approved minimum; your answer only tightens it.

### J271 — `J57` follow-on: which balance does a verified COD collection credit, and when?

**This is the accounting half of `J57` and it is the recovered obligation `DECISION-ID-REGISTER.md` section
04-D bullet 7 already states**, so it is yours twice over. It is presented separately because `J57` says *"Do
not invent the ... accounting policy where it is not already approved."*

**Bullet 7, verbatim:** *«الفصل بين التسليم والتحصيل والتحويل للتاجر»* — separate delivery, collection, and
transfer to the merchant. Three legs.

**Measured, and unchanged by `J57`.** `store_wallets` carries both `available_balance` and `pending_balance`,
so the schema can express the separation. The writer does not use it: once an order's payment status reaches
`Paid`, `OrderFinancialService::markFinancialAsPaid()` credits **`available_balance`** — the merchant's
SPENDABLE balance — and `StoreFinanceController`'s withdrawal path draws on exactly that. So for a courier-
collected COD order the merchant may request money the platform has not yet received. There is no state for
*"the courier has collected this cash and has not yet remitted it"*.

**What `J57` changed, and what it deliberately did not.** A COD order now reaches that credit only on a
verified, evidenced, full-amount collection event. **Where the money then goes is untouched.**
`CodCollectionAndRemittanceSeparationTest` has recorded since it was written that *"the repair is not
engineering's"*, because routing a collection to `pending_balance` changes which money every merchant on the
platform may withdraw today — and that test now measures the sharper statement: *even a verified, evidenced,
full-amount collection by a COURIER credits the spendable balance and never the pending one.*

**The question in one line:** does a verified collection credit the merchant's spendable balance at the moment
of collection, or does a courier-collected COD sit in `pending_balance` until the cash is remitted to the
platform — and if so, what event marks the remittance?

**AND ONE THING THAT MUST BE RE-DECIDED THE MOMENT THE DRAFT IS PROMOTED, added 2026-12-02 by the independent
review of the COD remediation.** `OrderFinancialService::createForOrder()` and
`OrderFinancialService::markFinancialAsPaid()` both leave `orders.payment_status` reading `Paid` while the
financial row records nothing paid — deliberately, because `J20` says the column write is not what is withheld.
That disagreement has **three** readers and the third reads it the other way round:
`RefundIntegrityService::amountActuallyPaid()`'s last arm before `BOUND_NOTHING_PAID` asks the ORDER's own
status and, when it says paid, bounds the refund by the **whole order total**, logging *"That is a recording gap
in the writer, not evidence that nothing was collected."* For the chain that arm was written for — a line
returned, the written-down remainder genuinely collected — that premise is true. For a COD order whose credit
was withheld it is inverted: the writer refused *because* there is no collection evidence. So a merchant who
asserts `Paid` on an uncollected parcel and then settles a refund is told to hand cash back that the ledger says
never arrived. No wallet is debited, so no balance goes negative; what moves is the **payout instruction**,
because for an offline payment type *"Refunded"* means cash over the counter.

**It is not actionable today and that is exactly why it belongs here.** While `cod_collection_events` has no
table, no COD order can carry evidence at all, so that arm is the only thing keeping a COD refund payable —
its own docblock records that refusing it *"turned a payable refund into a permanent refusal"*. The two premises
are indistinguishable BECAUSE there is no mechanism. **The moment the draft is promoted, *"the ledger says it is
not paid"* stops meaning *"there was no mechanism"* and starts meaning *"there is no evidence"*, and the same arm
begins funding refunds from unevidenced assertions.** Engineering has changed nothing there and is not proposing
a refund policy; what is asked is that the promotion decision be taken together with this one. Recorded in
`MASTER-PLAN-GAP-REGISTER.md` `GAP-1260` and in `createForOrder()`'s own disclosure.

**Recommendation.** Engineering recommends **nothing**, and this is a case where that is the answer rather than
caution. The three readings — credit on collection regardless of collector; credit on collection only when the
MERCHANT collected and hold a courier's in `pending_balance`; hold every collection until a remittance event —
are each defensible, they produce different withdrawable balances for every store on the platform, and the
third needs a remittance event the product does not have. **Cost of leaving it:** the platform can report a
merchant as able to withdraw cash a courier is still carrying. That is narrower than it was before `J57` (it
now requires an evidenced collection rather than a click) but it is not closed. `Blocks: NOTHING for `J57`;
blocks bullet 7's third leg and bullet 9's "pending amounts".`

## AB. Decisions raised by the 2026-12-02 refund remediation (`I6`, `J1`, `J7`, `J39`, `J49`)

> **MOVED HERE AT INTEGRATION, 2026-12-02.** The lane wrote both entries in
> `docs/development/phase-4/PHASE-04-REFUND-RAILS-OWNER-QUESTIONS.md` and deliberately named
> NEITHER id in the gap register, because `OwnerDecisionPackageIntegrityTest` reads every `J<n>` in
> that register as an escalation requiring an entry here — so naming one without an entry would
> have been a row that only LOOKS escalated, and adding the entry moves counters its brief forbade
> it to touch. Same handling as `J260`/`J261`. Sixth section letter allocated at integration.
> The lane's own document keeps them as its evidence record; this is the authoritative text.

### `J370` — may an order with NO ledger row be bounded by its reconstructed original total?

**What the owner already ruled.** `J39`: *"Use the original recorded order amounts, not current tax
settings … **Never refund more than the eligible amount actually paid.**"* `J7`: *"A missing
`final_price` is unknown, not zero and not an unlimited refund entitlement. **Do not automatically
settle an amount that cannot be justified by authoritative payment evidence.**"*

**The measurement.** `J49`(B) exists because a customer who returned every unit of a 540.00 order
could be refunded 40.00. It closed that **for orders with a `store_order_financials` row**. With no
such row the ceiling is still **40.00** — basis `amount_actually_paid`, bound
`orders.final_price_no_financial_row` — while `order_total` correctly reports 540.00. The merged
change's own headline claimed 540.00 *"in BOTH populations"*; that was false and is corrected
(`GAP-1111`).

**Why engineering cannot take it.** With no ledger row the only figure available is
`orders.final_price`, which `Order::product_return()` has written DOWN. The engine **cannot tell a
COD order collected AFTER the return** — where the written-down figure IS what the driver took —
**from a card order collected in full up front.** The first form of the `J49`(B) fix used the
reconstruction here and
`RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`
caught it admitting more than twice what was collected. Raising this bound pays out more on a live
population on the strength of a figure `J7` calls unknown.

**The options.**

1. **Leave it.** The shortfall stands for this population; a merchant who wants to refund more
   records the payment against the order first, which gives the bound a figure. Conservative, and
   consistent with `J7`.
2. **Bound such an order by the reconstruction** (`Order::originalRecordedTotalFor()`), accepting
   that a post-return COD collection can then be over-refunded.
3. **Bound by the reconstruction only where the order's own `payment_status` says the whole order
   was paid before any return.** Needs a rule for distinguishing the COD case, and the engine holds
   no timestamp that separates them — so this option is a question about what evidence exists, not a
   design engineering can simply adopt.

**It also wants one operator fact, which no code here can obtain:** a production count of orders
with **no `store_order_financials` row**, and of those how many carry a refund request. The known
causes are orders predating the table and orders whose financial insert failed — `OrderObserver`
logs *"Order financial record was not written; the wallet credit for this order is lost."* **No
production access was used by this lane and none is implied.**

**What it blocks:** closing `GAP-1111`; the `J49`(B) claim being true of every order.

---

### `J371` — for a store that has NEVER configured the Refund tab, is shipping refundable?

**What the owner ruled.** `J1`: *"Honour the merchant's disclosed deduct-shipping refund policy
**where applicable**. Never deduct shipping twice. Do not apply retrospective financial changes.
**Preserve statutory and customer refund rights.**"* `J39`: *"**Goods plus shipping.**"*

**What was implemented, and it is not in question.** The refund entitlement now consults
`order_refund_settings.shiping_deduct` (`GAP-1100`), so a store whose disclosed policy is that
shipping is deducted is not made to refund it. That is `J1`'s first sentence.

**The question is the DEFAULT, and the population is most stores.** `RefundPolicy::allows()` is
default-deny, for the reason that class states: **nothing seeds that table**, and the settings screen
renders an absent row as an OFF switch, so *"never configured"* and *"configured off"* are the same
claim to a merchant. So a store that has never opened the Refund tab now gets **no shipping in the
refund ceiling**. Two readings, both defensible:

1. **Absent is OFF (implemented).** It matches what the screen shows and what the product has always
   done: the *"Refund Shipping Amount"* box renders only when the row is ON, so such a merchant has
   never been able to put shipping into a refund through their own screen. Before `J49`(B) the
   ceiling for this shape was 40.00 for everybody.
2. **Absent is NO DISCLOSURE, so `J39`'s unnarrowed *"Goods plus shipping"* applies.** `J1` says
   *"where applicable"*, and reading silence as a disclosure invents one — against *"Preserve
   statutory and customer refund rights"*.

**MEASURED, AND IT IS WHY THIS IS NOT URGENT: THE TWO READINGS PAY THE SAME FIGURE THROUGH THE
SCREEN.** `refund_details.blade.php` has no editable amount input; the refund button posts the text
of a rendered cell, which for a policy-OFF store is the returned goods. So the payout is goods +
recorded tax (520.00 on the canonical order) under either reading, and they differ only in what a
**hand-crafted** POST can collect. Pinned by
`RefundShippingEntitlementPolicyTest::test_the_screens_own_figure_pays_the_same_either_way_so_the_overpayout_needed_a_crafted_post`.

**ONE THING MAKES THE DISCLOSURE ITSELF DOUBTFUL FOR BOTH POPULATIONS, AND IT IS WHY THIS IS ASKED
AT ALL.** The switch's label was **backwards** — *"Shipment amount deduct during"* in English and
Arabic, on a setting the code reads as *"shipping MAY be refunded"* (`GAP-1114`, corrected to
*"Refund the shipping amount"* in the same change). A merchant who switched it ON believing it
DEDUCTS shipping was switching shipping refunds on. So the stored rows may not mean what the
merchants who set them intended, in either direction, and since `J1` that choice decides money.

**The options.**

1. **Keep absent-is-OFF** (implemented). No screen-reachable payout changes.
2. **Treat an absent row as no disclosure** and grant the shipping until a merchant says otherwise.
3. **Keep absent-is-OFF and prompt merchants to confirm the setting once**, given the label was
   backwards. A product decision, not an engineering one.

**What it blocks:** nothing today — option 1 is live and no screen-reachable figure moves. It is
asked because the population is most stores and the decision is monetary.

## AC. Decisions raised by the 2026-12-02 platform and operator build (`J45`-`J47`, `J53`, `I10`/`I19`)

> **MOVED HERE AT INTEGRATION, 2026-12-02.** Seventh section letter allocated here in two days. The
> lane wrote both entries into `docs/development/phase-6/PHASE-06-PLATFORM-DECISIONS-W6.md` and did
> not touch this document's headings, as instructed, so moving them and re-deriving the counters is
> the integrator's. The lane's document keeps them as its evidence record; this is the
> authoritative text.
>
> **Both exist because a LANE chose the shipped answer and the choice was the owner's to make.**
> `J345`'s shipped behaviour was selected on `J47` reasoning rather than by a ruling, and `J346` is
> pricing-adjacent. Neither blocks anything.

### `J345` — may a release note be aimed at a subset of merchants, as an announcement now can?

`J45` gave `platform_maintenance_announcements` a plan/store/pilot audience. `platform_release_notes`
deliberately has **none**, and that was an engineering reading of `J47` rather than an owner
decision:

- a maintenance announcement says what is **happening to the platform**, so *"only the stores on the
  affected shard"* is a real audience;
- a release note says what the **product now does**, and one shown to some merchants and not others
  tells its recipients that a feature exists for a subset — internal operational targeting leaking
  through a publication channel.

**The cost of the shipped answer:** an operator who releases a feature to a pilot group cannot write
a release note for that group, so either every merchant reads about a feature most of them do not
have, or nobody reads about it at all. `J45`'s own entry records the same shape as *"a staged feature
rollout has no staged notice to go with it"*.

**Options.** (a) Leave it platform-wide — nothing is foreclosed, adding the axis later is one column
and a resolver, and the `J47` posture stays simple. (b) Add the same three axes, accepting that a
targeted release note is a disclosure channel and that `my-features` already tells a merchant what
they have. (c) Allow a `plan` axis only, which is commercially ordinary (a merchant knows their own
plan) while keeping store and pilot out.

**Recommendation: (a)**, on the ground that `J47` was ruled nine words after `J46` and the two read
together favour the conservative publication channel. **It is the owner's, not engineering's**, and
it is raised rather than deferred because the shipped answer was chosen by a lane.

### `J346` — may the feature screen tell a merchant that a feature is on a higher plan?

`my-features` gives every unavailable feature the same sentence, *"Not available on your account
yet."* That is deliberate (§4) and it is also **commercially blunt**: when the only thing excluding a
merchant is their **plan**, that is not internal targeting at all — the merchant already knows their
plan, and the sentence *"included from the Growth plan"* is an upsell the product currently refuses
to make.

**Why engineering may not decide this.** It is a pricing-adjacent surface: it changes what the
product says about what a merchant could buy. It is also not free of risk — a plan-specific sentence
distinguishes one internal reason from the other three, which is precisely the distinction §4 was
built to hide, so a merchant comparing notes with a neighbour on the same plan learns that something
else is separating them.

**Options.** (a) Keep one sentence for everything — simplest, and no inference is possible beyond
the inherent one. (b) Add a plan sentence **only** when the plan axis is the *sole* reason, leaving
the uniform sentence for every other case; this needs `decide()` to report which rule refused, which
is a real change to a control plane and would need its own review. (c) Say nothing on this screen and
put plan entitlements on the subscription screen instead, where a merchant expects to read about
their plan.

**Recommendation: (c)**, which gets the commercial benefit without teaching the availability screen
to distinguish reasons. **Monetary and product; the owner's.**

---

## AD. The decision raised by the 2026-12-02 refund remediation's second pass

> **MOVED HERE AT INTEGRATION, 2026-12-02.** Eighth section letter allocated here in two days. The
> lane wrote this into `docs/development/phase-4/PHASE-04-J400-SETTLED-RECOMPUTE-DOOR-DIVERGENCE.md`
> and deliberately left `J400` **un-backticked** in its gap-register cell, because
> `OwnerDecisionPackageIntegrityTest` requires a package entry for any `` `J<n>` `` the register
> names — so a backticked id with no entry here would have been a row that only LOOKS escalated.
> Same handling as `J260`/`J261` and `J370`/`J371`. Moving it and re-backticking the cell is one
> pair of hands, which is mine.

### `J400` — the settled recompute writes a fully refunded order's total UP, and the two return doors disagree by 500.00

**This is a RECORDED REVENUE question, not a payout question.** No customer is paid more or less by
it; what moves is `orders.final_price`, and that column is read as revenue by `GrossMerchandiseValue`,
`PlatformAnalyticsFigures`, `Metric`'s money-column map, `CustomerLedgerMoney`, `TopSellersByRevenue`,
`Customer::total_spend()`, the order and customer datatables, the order export, `ReportController` —
**and by `CodCollectionService`, where it is the cash a driver is owed.** That last reader is why
engineering did not simply pick the arithmetic it thought right.

**Measured 2026-12-02 on the canonical 500 goods / 20 shipping / 20 tax order, paid 540.00:**

| the line came back through | `orders.final_price` after the refund settles | `product_price` | `originalRecordedTotalFor()` |
|---|---|---|---|
| the **line-return** door (`Order::performProductReturn()`) | **520.00** | **500.00** | **1020.00** |
| the **request** door (`AccountProfileController::order_refund_request()`) | **20.00** | **0.00** | 540.00 |
| what `J39`-c's own comment in that branch states | **20.00** | — | — |

The cause is that the recompute sums every line with no `return` check, and the two doors leave the
lines in **different shapes**: the request door scales a refunded line's `final_price` down and banks
`refunded_value`, so a full refund leaves 0; the line-return door stamps `return: 1` and leaves `qty`
and `final_price` exactly as they were. So on the line-return door the refund path **raises** the
order's recorded total by 480.00 on an order it has just refunded 540.00 of.

**Why it is yours.** The fix is one line — skip flagged lines in that sum — and engineering believes
it is right, because a returned line's remaining value is 0 and that is what the other door's own
data already says. But it changes a figure already written on live orders and read by a dozen
reporting surfaces plus the cash a driver is owed, so adopting it silently would move recorded
revenue. **Status: OPEN. Blocks: nothing** — the divergence is recorded and pinned in both directions
so it cannot drift while you decide.

### What the recompute does

`OrderRefundController::RefundAmonut()`'s settled branch — the `$targetStatus === STATE_REFUNDED`
arm — sums **every** line of `orders.product_json` with no `return` check:

```
$lineTotal += (float) $line['final_price'];          // every line, flagged or not
$grandTotal = ($lineTotal + delivery_price + $taxInTheTotal) - coupon_price;
$order->product_price = $lineTotal;
$order->final_price   = max(0.0, $grandTotal);
```

`J39-c`'s own comment states the intended figure in terms: *"a fully refunded order's total is its
**delivery charge minus its coupon**"*, and `RefundSettlementCarriesTheTaxTest::
test_the_shipping_half_of_the_residual_is_left_exactly_as_it_was` asserts **20.00** for the
canonical order.

### There are TWO return doors and they leave the lines in different shapes

| door | what it writes on the line | what it writes on `orders.final_price` |
|---|---|---|
| `AccountProfileController::order_refund_request()` (the storefront request) | scales the line's `final_price` **down** by what it refunded and banks that part in `refunded_value` | nothing (`D3` moved the adjustment to the settlement) |
| `Order::performProductReturn()` (the line-return door) | stamps `return: 1` and leaves `qty` and `final_price` **exactly as they were** | writes it **down** itself (540 → 240 → 40) |

So the recompute's line sum is **0.00** through the first door and **500.00** through the second,
for the same economic event.

### Measured, 2026-12-02, on the canonical order

500 goods / 20 shipping / 20 tax, `final_price` 540.00, `paid_amount` 540.00, no coupon; whole order
returned, `payment_type = cod`, 540.00 settled.

| | request door | line-return door | `J39-c`'s stated intent |
|---|---|---|---|
| `orders.final_price` after settlement | **20.00** | **520.00** | 20.00 |
| `orders.product_price` after settlement | **0.00** | **500.00** | 0.00 |
| `Order::originalRecordedTotalFor()` afterwards | 20.00 | **1020.00** | — |

**EVERY FIGURE ABOVE IS THE *"Refund Shipping Amount"* BOX **UNTICKED**, AND THAT WAS NOT WRITTEN
DOWN — a later independent review read the same door as 500.00 for exactly that reason.** Re-measured
2026-12-03 on this fixture, both tick states, 540.00 settled through the line-return door: unticked
`final_price` **520.00** with `delivery_price` 20.00, ticked **500.00** with `delivery_price` 0.00.
**Both are real and neither supersedes the other** — the 20.00 between them is the delivery charge,
which `RefundAmonut()` zeroes on a ticked refund. The cause the review gave (*"`J39-c` removed
exactly the 20.00 tax"*) is not the cause: that removal is already in both readings, the pre-`J39-c`
unticked figure having been 540.00. So this row stands as recorded and both figures are now pinned,
in `RefundReconstructionConsistencyTest`; the full note is in
`docs/development/phase-4/PHASE-04-J400-SETTLED-RECOMPUTE-DOOR-DIVERGENCE.md`.

The last row is the figure `GAP-1104`'s docblock already measured at 1020.00 against a true 540.00
and treated as a reason to harden the charge-shape question rather than to fix the writer. **The
cause is still there.**

**The platform has just refunded 540.00 of this order and raised its recorded total by 480.00.**

### Why it is a revenue question and not a payout question

`orders.final_price` is read as revenue by `GrossMerchandiseValue`, `PlatformAnalyticsFigures`,
`Metric`'s money-column map, `CustomerLedgerMoney`, `TopSellersByRevenue`, `Customer::total_spend()`,
`ActivityLog::totalspend()`, `CustomerDataTable`, `OrderDataTable`, `OrderExport`,
`ReportController` **and `CodCollectionService` (the cash a driver is owed)** — the measured list
carried by `RefundPolicy`'s own docblock.

The PAYOUT consequence is closed twice over, which is why this is not an escalation of severity:
`GAP-1104`'s charge-shape arm refuses to read a negative excess as *"tax on top"*, and `GAP-1103`'s
cumulative bound subtracts a prior settled payout. What remains is the recorded figure, the driver's
collection figure derived from it, and the reconstruction `J49`(B) rests on.

### The options

1. **Leave it** — the shipped behaviour, and `GAP-1106`'s standing disposition. Recorded revenue on
   the line-return population stays 480.00 too high per fully refunded order, `originalRecordedTotalFor()`
   stays wrong by the flagged lines, and the two doors keep answering 520.00 and 20.00 for the same
   event. Zero work, zero risk to any live figure.
2. **Skip flagged lines in the sum** — `if ((int) ($line['return'] ?? 0) === 1) { continue; }`. One
   line, and it makes the line-return door agree with the request door and with `J39-c`'s stated
   intent: `final_price` 20.00, `product_price` 0.00, reconstruction 20.00. **It changes a recorded
   revenue figure on every future settlement through that door** — downwards, by the value of the
   returned goods — and it changes `CodCollectionService`'s figure for an order whose goods have
   come back. Engineering's reading is that this is the correct figure; the decision that it may be
   written is the owner's.
3. **Make the two doors write the same line shape** — teach the line-return door to zero a returned
   line's `qty` and `final_price` as the request door does. **Not recommended, and the reason is
   measured elsewhere in the tree:** `RefundIntegrityService::refundEntitlementLimit()`'s own
   docblock records that this *"destroys the record of what was ordered, and `RefundStock`'s clamp
   and `restorationPlan`'s bound on cancel are both built on that record."* It is a larger change
   with a stock consequence, for the same end as option 2.
4. **Reconcile the rows already written.** Out of scope either way: it needs a production read,
   which incident #120 forbids bringing here, and `originalRecordedTotalFor()`'s own docblock
   already declines to repair rows for the same reason.

**What it blocks:** nothing is waiting on the answer. Options 2 and 3 both change a recorded figure
and neither is taken.

### What this lane did instead

Added the missing assertion, on the door that was not asserted. `RefundCumulativeCapTest` drives the
line-return door in five cases and asserts `delivery_price`, `limit`, `already_refunded`, `bound` and
the refund sums — **never `orders.final_price`** — so the `J39-c` invariant was asserted on one of
two doors, which is how the divergence survived. The new case pins **520.00 and 500.00** with this
document's id in its failure message, beside the existing 20.00 pin on the request door, so whichever
way the owner decides, one of the two tests says so.

**ONE QUALIFICATION, BECAUSE THE REVIEW'S FRAMING UNDERSTATED WHAT ALREADY EXISTED.** The finding was
reported as *"`RefundCumulativeCapTest` drives this exact door and never asserts `orders.final_price`,
so the `J39-c` invariant is asserted on one of two doors"*, which is true of that file. But
`RefundReconstructionConsistencyTest::test_a_second_refund_on_an_inclusive_order_is_not_handed_the_tax_on_top`
already pinned **520.00** on the line-return door as `GAP-1106`'s own pin — on an INCLUSIVE-tax order
charged 520.00, which is a different fixture from the canonical exclusive-tax 540.00 one every other
figure in this family is quoted on, and it asserts nothing about `product_price`. So what was missing
was narrower and more specific than "the assertion": the canonical fixture, the `product_price` half
(which **no** case asserted at all), and the two doors measured side by side on one method so that
the 500.00 gap is a fact rather than an inference across two test files. Both of those are now in
that file, next to the pin they qualify.

## AE. Decisions raised by the 2026-12-02 returns, exchange and restock build (`J40`, `J41`, `J74`)

> **MOVED HERE AT INTEGRATION, 2026-12-02.** Ninth section letter allocated here in two days. The
> lane wrote all three into `docs/development/phase-4/PHASE-04-J40-J41-J74-EXCHANGE-AND-RESTOCK.md`
> and named no `J<n>` in the gap register, because any id there is an escalation by default and
> requires a matching entry here. Moving them is the integrator's. Reordered into id order; the
> lane's document has them `J331`, `J332`, `J330`.
>
> **`J331` is the one to read first**, because it bears on a live revenue behaviour: two shipped
> checkout flows now refuse a product whose backorder choice was never recorded, and the backfill
> that would make those rows explicit is deliberately unapplied, so the refusal lands on live rows.

### `J331` — the legacy NULL backorder rows: does the strict reader apply to them, or does the backfill run first?

> **ROUTING NOTE, 2026-12-05.** `OWNER-DECISIONS-2026-12-05.md` carries `J330` as its item 1 and
> `J332` as its item 2, and **did not carry `J331`** — the one this section's own preamble calls
> *"the one to read first, because it bears on a live revenue behaviour"*. Added there as item 11,
> pointing back here rather than restating the options. The engineering half was re-verified by
> execution the same day and nothing is blocked on it: `BackorderPolicy::permitsOversell()` asked by
> both readers, `CommerceJourneyTest` 9 passed / 165 assertions, `J74LegacyBackorderNullMeasurement
> Test` 8 passed, and the prepared backfill 19 checks / 0 failures on 10.11.14-MariaDB.

**This is `J74`'s own part 2, which the ruling left open, and this lane's change decides it by
default unless the owner says otherwise.** The `J74` entry of `OWNER-DECISION-PACKAGE.md` put it in
these words: *"The existing NULL rows — a behaviour change for any live product currently relying on
the permissive default, or a persistent backfill migration. **Both are yours.**"*

**What ships, stated plainly, because it is a live behaviour change in a shipped flow.** Two shipped
checkout surfaces — the storefront's own `POST {slug}/process-order` pre-flight and the WhatsApp
order path, which share `PaymentController::assertStockAvailable()` — **now refuse a product with no
recorded backorder choice when it is at or below its stock**, where they previously sold it. The
backfill that would make those rows explicit is deliberately **unapplied**
(`database/migrations/_j74_pending/`), so **the refusal lands on live rows.**

Set beside the ruling's last sentence — *"Do not silently reinterpret existing production records"* —
that is the question. The change is not silent: it is measured shape by shape, the two pins that
encoded the old behaviour were **inverted rather than weakened** (old text quoted verbatim, the
ruling cited, `allow` and `notify_customer` still asserted orderable), and this entry exists. But
whether a documented reinterpretation satisfies a ruling that also asks for *"a safe migration or
compatibility policy"* is the owner's reading, not engineering's.

**The population cannot be sized from here.** No production access, and a dev-fixture count would be
a number about the fixture. What IS measured: every first-party writer now stores an explicit word,
so NULL arises only from legacy rows and from `packages/workdo/AuctionProductController`'s five
unfixable sites; and the shipped web create form has always posted `not_allow` checked, so rows
created by clicking were never in this population.

| | option | what it costs |
|---|---|---|
| **A** | **The strict reader applies to legacy rows** (what ships). | Any product whose backorder choice was never recorded stops selling below stock in two shipped flows. For a merchant who was relying on the permissive default, that is lost revenue they did not ask for. It is also exactly what `INV-004` asks for, and the refusal is the safe direction for stock. |
| **B** | **Run the backfill first, then the strict reader applies to explicit rows only.** | Needs the migration authorised and a production read; after it every row says `not_allow` and the behaviour is identical to A — so this is A with the record made honest first, at the cost of rewriting stored merchant choices. |
| **C** | **The absent value keeps its old permissive meaning; the strict default applies forward only.** | No live behaviour changes. But nothing can tell a legacy NULL from a new one, so the only honest implementation is a dated or configured cutoff, and `INV-004`'s *«افتراضياً»* stays unsatisfied for the existing catalogue indefinitely. |

**Engineering's recommendation is B**, because it is the only one that leaves no row whose stored
value disagrees with how the platform reads it — and the ruling asked for the migration to be
*prepared*, which it is. **A is what ships because B needs an authorisation this lane does not
have**, and C would require inventing a cutoff. `Blocks: NOTHING` on this branch, which is not
authorised to merge or release; it blocks the production posture.

### `J330` — may an exchange be recorded while no approved rail can settle its difference?

**The measurement.** `J41` says *"Any difference must be collected or refunded through approved
financial rails"* and *"No fabricated settlement"*. Measured over `app/`:

* **Money owed TO the customer** (the replacement costs less) goes through `RefundDriverRegistry`,
  which is **empty**, for the measurement in its own docblock: of the ten gateways whose refund
  contract is in this repository none records a provider capture reference, and of the three that
  record one none has a refund contract here. So the exchange records the registry's own cause for
  that gateway and no settlement reference. The rail itself is real and tested — a driver registered
  through the registry's seam settles on the provider's confirmation and reports `awaiting` on a mere
  acceptance — so the day a driver lands, exchanges use it with no edit.
* **Money owed TO the merchant** (the replacement costs more) has **no platform rail at all.** The
  two nearest things are not it: the `PartialPayments` module's `pending_payment` is a **vendored**
  table driven by the shopper at a checkout, and `cod_collection_events` records cash a courier
  **already took** rather than requesting any.

So for the common case — a customer swapping up — the ruling's two sentences point in different
directions: the difference *must* go through an approved rail, and there is none, and nothing may be
fabricated.

**The options.**

| | option | what it costs |
|---|---|---|
| **A** | **Record the exchange with the difference marked due and the absent rail named** (what ships today). | An exchange can exist whose money the platform has not collected and does not track to settlement. The merchant collects by whatever means they have — cash at the counter, a separate invoice — and the platform's record says plainly that it did not settle it. |
| **B** | **Refuse any exchange whose difference no rail can settle.** | Exchanges become unusable on this platform today for every uneven swap, in both directions, because neither rail exists. Even swaps would still work. This removes a capability the ruling asked for. |
| **C** | Build a collection rail: a first-party "amount owed on a delivered order" record a shopper can pay through the existing checkout. | Real work, a new money path, and a new shopper-facing flow — and it is a product decision about whether merchants may bill a customer after delivery at all. |

**Engineering recommends A**, which is what ships: it removes no capability, fabricates nothing, and
the record is explicit about what the platform did and did not do. **It is not engineering's to
choose**, because the question is whether a merchant may record a commercial obligation the platform
cannot collect — a business rule about what a customer owes. The owner's standing instruction is
explicit that an engineering recommendation of "none" is not a permanent deferral, so this is raised
as a question with options rather than settled by the code that happens to be written.

`Blocks: NOTHING SHIPPING.` Option A is live behind the new door and no screen exposes it yet
(`GAP-1003`), so answering this changes a state constant and the UI slice's shape, not a released
behaviour.

---

### `J332` — the exchange and the refund door differ by the delivery charge, and the divergence is `J1`'s

**Measured by the independent financial review, both figures, on one order.** Single-line order,
goods 200.00 / delivery 20.00 / tax 10.00, paid 230.00:

* the **exchange** credits **230.00** — the engine reads a wholly-returned order and includes
  delivery and tax, which is `J39`'s ruling working as intended;
* the **refund door's** maximum for the same goods is **210.00**, because
  `RefundPolicy::allows(SHIPPING_DEDUCT, …)` measures **false** — nothing seeds
  `order_refund_settings`, so that is **every store on the platform** — and under `J1` the door
  *refuses with 422* a request that asks for the shipping while the policy is off.

So the two doors pay a different amount for the same returned goods, by exactly the delivery charge,
and the exchange additionally funds the **second** delivery out of the same credit while consulting
no policy at all.

**Neither figure is wrong on its own terms.** `J39` put the tax and shipping of a wholly-returned
order inside the ceiling; `J1` said the merchant's disclosed deduct-shipping policy must be honoured
*"where applicable"*. Whether an exchange is a place that policy applies is a reading of `J1`, and
making the exchange honour it would change a credit by 20.00 on every single-line exchange at every
store — a money-policy change this project reserves to the owner even as a tightening (`GAP-398`'s
disposition on the same engine).

| | option | what it costs |
|---|---|---|
| **A** | The exchange ignores the policy (what ships). | A customer exchanging a whole single-line order is credited 20.00 more than the same customer refunding it. The merchant also pays the outbound delivery on the replacement out of that credit. |
| **B** | The exchange consults `SHIPPING_DEDUCT` like the refund door. | The two doors agree. Every single-line exchange credits 20.00 less than today at every store, since the policy is off everywhere. |

**Engineering recommends B on consistency grounds and does not take it**, because it reduces a
customer credit platform-wide. `Blocks: NOTHING shipping` — no screen exposes the exchange yet
(`GAP-1003`).

## AF. Decisions raised by the 2026-12-02 referral remediation (`J37`, `MKT-005`, `MKT-006`)

> **MOVED HERE AT INTEGRATION, 2026-12-02.** Tenth section letter. Full write-up, including the cost
> shapes and the implementation cost of each option from where the code now is, in
> `docs/development/phase-5/PHASE-05-J380-REFERRAL-REWARD-FREQUENCY.md`.

### `J380` — how often does one referral pay: once per referred buyer, or on every order they ever place?

**A LANE SHIPPED THE NARROWER POSTURE AND SAID SO; THIS IS THE CHOICE IT MADE ON YOUR BEHALF AND
WANTS RATIFIED OR OVERTURNED.** Measured from the vendored writer (`git show 3d9fef1dc^`): the
product has **always** paid **once per referred buyer**. The first build of the referral path changed
the idempotence key to `(store_id, order_id)` and never clears `used_affiliate_code`, so a referrer
would be paid on **every order that shopper ever places, without limit** — argued at the time as a
defect fix, because per-order is what the log's shape records. **The recovered plan says nothing
about frequency**, and `J37` says not to invent a reward policy.

**What ships now:** once per referred buyer, per store, as
`config('referrals.rewarded_orders_per_referred_customer')` — **unset, and unset means 1**. The
per-order *log* is unchanged, so a different answer is a config change rather than a rewrite, and a
test asserts that rather than promising it.

**The lane's reasoning for choosing the narrow side, which I accept:** it restores the frequency the
product has always had, so it invents nothing, where shipping the wider one would invent the
expensive policy; and the two errors are **asymmetric** — paying too rarely is correctable later,
while paying too often is money gone, which is precisely why `J310` exists. **The options are: once
per buyer (as shipped); every order for ever; the first N orders; or a bounded window.** Blocks
nothing either way.

### `J382` — a referral commission reversed because an order stopped being paid is not re-paid if the order is marked paid again. Should it be?

**RAISED 2026-12-02 BY THE LANE THAT CLOSED THE OTHER HALF, AND IT IS A CHOICE THAT LANE MADE ON
YOUR BEHALF.** `GAP-1145`: the `J37` build moved the referral earn onto the `payment_status`
transition and left the opposite transition unhandled, so a commission was **granted once and never
taken back** — a `Manage Order` holder or the operator could mark a COD order `Paid` (commission
credited), find the cash had never been collected, set it back to `Unpaid` (the merchant's own
wallet credit is walked back by `OrderFinancialService::markFinancialAsUnpaid()`), and the referrer
kept the money. That half is now closed.

**What ships now:** leaving the settled set reverses the commission once. A LATER `Paid` does **not**
re-pay it, because `grant()`'s idempotence predicate keys on the `affiliate_transactions` row and
`MKT-005`'s «سجل حركات» deliberately keeps a reversed row rather than deleting it. So a merchant who
mis-clicks `Unpaid` and corrects it costs the referrer their commission permanently.

**THE OTHER READING WAS BUILT AND REFUSED, AND THE REASON IS WHY THIS IS A QUESTION RATHER THAN A
RECOMMENDATION.** Keying that predicate on *a grant that has not been reversed* keeps the corrected
mis-click paying, and looks strictly better until you follow it one case along: `SettledOrderRule`
answers "have this order's goods been cancelled or returned?" from `delivered_status` and
`return_price`, and a **REFUNDED** order moves neither — `OrderRefundController`'s settlement writes
`product_price` and `final_price`. So a refunded order later marked `Paid` would **re-grant a
commission on money that had already gone back**, which is the defect class this lane was fixing,
recreated inside the fix for it. The conservative direction was taken for the same asymmetry `J380`
records: paying too rarely can be corrected by a decision, paying too often is money already gone.

**The options are:** (a) as shipped — reverse once, never re-pay, and a merchant who needs to put it
right does so deliberately; (b) re-pay on a later settlement, which needs the refund and
cancellation states added to the re-grant predicate first, or it opens the door above; (c) refuse the
`Unpaid` correction itself on an order that has earned a commission, which removes a legitimate
action and is the closure-by-disablement `J57` refused. **Blocks nothing either way.** Measured and
pinned by `ReferralCheckoutPaymentPredicateTest::test_settling_the_order_twice_credits_the_commission_once`
and `ReferralReversalCoversTheLineReturnAndTheUnsettledPaymentTest`.

### `J381` — a partial refund now reverses the referral commission in full. Should it be pro-rata?

Raised because the lane's own fix for the refund half of `MKT-006` made this reachable: the reversal
is now wired to the routes the product actually uses, so a **partial** refund reverses the whole
commission. **Full reversal invents nothing** — it matches the existing route and the amount is
recomputed from the log row rather than guessed. **Pro-rata would invent arithmetic** the plan does
not specify: there is no stated rule for apportioning a commission across part of an order.
Engineering recommends leaving it as full reversal. Blocks nothing.

## AG. The decision raised by the 2026-12-02 COD remediation — `J270`'s second limb

> **MOVED HERE AT INTEGRATION, 2026-12-02.** Eleventh section letter. The lane wrote `J410`
> **un-backticked** in its two gap-register cells **deliberately**, and disclosed that in the row
> rather than quietly: `OwnerDecisionPackageIntegrityTest` treats any backticked `J<n>` in the
> register as an escalation requiring an entry here, so a backticked id without this entry would
> have made a correct ratchet red. The entry now exists and the cells are backticked.

### `J410` — the evidence rule's SUBJECT is caller-chosen, so filling one cell can be bypassed in one field

**This is the second limb of `J270` and it becomes live the day you fill the first cell.**
`CodSettlementRule::evidenceIsAuthoritative()` reads
`config('cod.authoritative_evidence.' . $collectorType)`, and `$collectorType` is **the string the
merchant posted**. Today every cell is empty and an empty cell means the approved minimum, so
nothing is reachable. But with `courier` filled and `merchant` empty, a merchant records
`collector_type=merchant` and the courier rule never applies to their own event.

**The existing test asserted that non-binding as a FEATURE**, which it is for the keying, *without
noticing that the key is caller-supplied* — and **that case was inverted on 2026-12-04** under the
owner's ruling that *"caller-selected strings must not determine which security or evidence policy
applies"*. It is now
`CodEvidenceDecisionTest::test_a_filled_cell_binds_every_collector_a_caller_could_name`, and
`CodSettlementRule::evidencePolicySubjects()` is the rule: a label the caller chose is judged
against every label they could have chosen, while a type the platform DERIVES (a courier's own
confirmation) keeps its own cell.

**One thing to settle before you word any kind at all**, measured by the lane: `XSS::handle()`
deletes `javascript`, `alert`, `&lt;` and `&gt;` from every non-credential request value, `evidence`
included. So stored evidence is **not byte-identical to what was typed**, and a kind containing any
of those four substrings could never match.

## The question in one sentence

`J270` asks the owner **which evidence kinds are authoritative, per collector type.** This limb asks
**who decides which collector type an event has** — because today the merchant recording the event
does, by posting a string, and that string is the key the evidence rule is looked up under.

## The mechanism, measured

`CodSettlementRule::evidenceIsAuthoritative()` reads

```php
$kinds = (array) config('cod.authoritative_evidence.' . $collectorType, []);

if ($kinds === []) {
    return true;          // the approved minimum: evidence present and non-empty
}
```

and `$collectorType` is `$event->collector_type`, i.e. the value the merchant posted to
`POST /cod-collection` and `CodCollectionService::record()` stored.

`config/cod.php` ships with all three cells empty, and an empty cell means **true**. That default is
right and is `J270`'s own reasoning — denying would make the workflow inert, which is the
closure-by-disablement `J57` refused in terms. **But it is also what makes this limb live the moment
the owner answers the first one:**

| `config('cod.authoritative_evidence')` | a merchant records `collector_type` | the rule applied |
|---|---|---|
| all cells empty (today) | anything | the approved minimum |
| `courier` filled, `merchant` empty | `courier` | the owner's courier rule |
| `courier` filled, `merchant` empty | **`merchant`** | **the approved minimum — the courier rule never runs** |

So the *first* owner answer that tightens one collector and not another can be stepped around by
naming the other collector, by a merchant who holds `Manage Order` on their own order.

## What this lane fixed, and what it deliberately did not

**Fixed, because it needed no decision:** the collector id is now resolved. A `courier`
`collector_id` must be a `delivery_boys` row whose `store_id` is the ORDER's, and a `merchant` one
must be the order's store's own owner or a user rooted in that owner's tenant by `User::creatorId()`
(`CodCollectionService::collectorDoesNotBelongToThisStore()`). The draft migration's own prose had
claimed that rule existed and it did not. `delivery_company` keeps the positive-integer check,
because no delivery-company table exists to resolve it against, and that is stated at the draft and
pinned in both directions by
`CodSettlementWorkflowTest::test_a_delivery_company_collector_is_still_only_a_positive_integer`.

**Not fixed, because every available answer is a business rule:**

1. **May a merchant self-attest a COURIER's collection at all?** Already deferred to `J270` in
   `OrderPolicy::recordCashCollection()`'s docblock, and correctly: `Manage Order` currently permits
   it, and narrowing it needs either a second permission name (which no role holds until somebody
   seeds it, i.e. a permanent 403) or a rule about which collector types a merchant may name.
2. **And if they may, is their choice of `collector_type` binding?** This limb. An event whose
   collector type is caller-chosen means the evidence rule's SUBJECT is caller-chosen, and the
   wording of the kinds cannot fix that.

**Engineering must not pick for the owner, because each option changes who may record what:**

| option | consequence |
|---|---|
| **A. Leave it** — the merchant names the collector type; the owner's per-type rules apply to whatever they name. | Simplest, and honest about what `Manage Order` already permits. The table above is then the documented behaviour rather than a hole, and the merchant's name is on the row (`recorded_by` is `auth()->id()`, never request input, so a forged attribution is still attributable). |
| **B. Derive `courier` from the order.** An order carrying a `deliveryboy_id` is a courier collection and nothing else may be recorded against it. | Closes the step-around for the common case. Needs a decision about an order with no assigned driver, and about a collection by a driver who was never assigned — a real operational case on a courier round. |
| **C. Require the strictest configured rule** when the cells disagree. | Needs no new field and no order predicate. But it means filling ONE cell tightens ALL collectors, which is the opposite of `J270`'s own "the three collectors are not alike" reasoning, and could withhold a credit the owner never meant to withhold. |
| **D. Narrow who may name each type** — a merchant may record `merchant`, and a `courier` event needs the courier's own confirmation. | The strongest, and the largest: it needs a driver-side recording surface, which is a product increment rather than a rule. |

## What is true in the shipped code today

- **No cross-tenant exposure.** The order comes from `OrderPolicy::recordCashCollection()`, the
  event's `store_id` is `$order->store_id` and never `getCurrentStore()`, and the collector id is
  now resolved against the order's own store. An independent tenant/authorization review of this
  work found no cross-tenant and no principal-confusion hole.
- **No money moves on an unevidenced event.** `CodSettlementRule::refusalForCredit()` refuses the
  wallet credit for any COD order with no settling collection event, at all four credit readers.
- **The trail is unverified, not destroyed.** `recorded_by` is the session's user, so every event
  names whoever typed it in.

So this is a **wording-and-authority** question with a money consequence, exactly like `J260`, and
not a live defect. It becomes live the day the first `authoritative_evidence` cell is filled.

## One mechanical note for whoever words the kinds

**Stored `evidence` WAS not byte-identical to what the merchant typed, AND IS NOW — FIXED UNDER THE
2026-12-03 `J270` RULING, so this note is kept as the finding's history rather than as current
behaviour.** `XSS::handle()` deletes the substrings `&lt;`, `&gt;`, `javascript` and `alert` from
every non-credential request value (`XSS::STRIPPED_SUBSTRINGS`), and the recording door's `evidence`
field **was not exempt**. So a configured kind containing one of those four substrings could never
have been matched by any real event, and an evidence reference that happened to contain one was
stored with it removed — in the one field settlement is decided on.

This paragraph's own conclusion was that *"the right fix if it ever bites is an exemption in that
middleware, not a vocabulary chosen around it"*, and the owner authorised exactly that: *"Resolve
destructive evidence-text processing through the approved security architecture without weakening
XSS protection."* `XSS::PRESERVED_KEYS` now holds `evidence` and nothing else. The exemption is safe
only while nothing renders the field unescaped, which is a claim about VIEWS and therefore decays
silently — so it is asserted in both directions by
`Tests\Unit\Security\CodEvidenceIsNeverRenderedRawTest`, which also pins the list at one key so
the staged retirement `J440` authorises cannot grow into the global removal it forbids.

**And the evidence length is now bounded at 16,000 characters**, not 65,535: Laravel's `max` rule
counts characters and the draft's column holds 65,535 **bytes**, which Arabic exhausts at about
32,000 characters. Any kind the owner words will fit; a pasted document would not have fitted the
column either, it would have been silently truncated.

## Where the instruments are

| claim | instrument |
|---|---|
| a filled cell binds every collector type a CALLER could name, and only its own when the type was DERIVED | `Tests\Unit\Commerce\CodEvidenceDecisionTest::test_a_filled_cell_binds_every_collector_a_caller_could_name` — **this row asserted the OPPOSITE until 2026-12-04**, when the owner ruled that *"caller-selected strings must not determine which security or evidence policy applies"*. The old case pinned the non-binding as a FEATURE of the keying, which it is for a type the platform derives and was the defect for one the caller names. The keying survives where it means something: `Tests\Unit\Commerce\CodEvidencePolicySubjectTest::test_a_couriers_own_confirmation_is_judged_by_the_courier_vocabulary_alone` |
| all three cells ship empty | `CodEvidenceDecisionTest::test_the_authoritative_evidence_decision_ships_unset` — **`J270` was answered on 2026-12-03 and this case is deliberately NOT inverted**, because the ruling named no kinds and forbade inventing any without a provider contract. Invert it when a cell is filled WITH such a contract in hand, naming it |
| the evidence is a traceable reference, not arbitrary text | `CodSettlementRule::evidenceCarriesATraceableReference()`, driven in both directions and per collector by `Tests\Unit\Commerce\CodCollectorAuthorityTest`; refused at the write door by `CodCollectionService::rejectionReason()` |
| only a principal who could attest it settles a collection | `Tests\Unit\Commerce\CodCollectorAuthorityTest` (five refusals, each by name, with two passing controls) and `Tests\Feature\Commerce\CodCourierConfirmationTest` (real Sanctum tokens: a merchant's and a shopper's both pass `custom.auth` and must still write nothing) |
| `delivery_company` cannot settle, and a config flip alone does not change that | `CodCollectorAuthorityTest::test_flipping_the_cell_alone_does_not_let_a_delivery_company_collection_settle` — **this row said the opposite until 2026-12-03 and the claim came from `config/cod.php`'s own header** (*"`true` here … is the whole change"*). An independent review (F3) showed that sentence was an invitation: `collectorAuthorityRefusal()` fell THROUGH to its merchant arm, so flipping one boolean would have let a merchant type `collector_type = delivery_company` at their own door and credit their own wallet. The arm is enumerated now, so there are **two** gates — the owner's cell, and code that can judge that collector's attestation — and opening it needs the arm written as well |
| `settling_collectors` is real configuration, not decoration | `CodCollectorAuthorityTest::test_the_settling_collectors_cell_is_consulted_and_not_decoration` — proved on the **`merchant`** cell, which is the one with an implemented arm, so the cell is the only variable. On `delivery_company` both gates are shut, so no flip of either alone can show the other is consulted — which is why the proof had to move |
| the `evidence` XSS exemption removes no protection | `Tests\Unit\Security\CodEvidenceIsNeverRenderedRawTest` — asserts the render-path premise in both directions, and that the exemption stayed one key |
| the collector id is of the order's store | `Tests\Feature\Commerce\CodSettlementWorkflowTest::test_a_courier_collector_must_name_a_delivery_boy_of_the_orders_store` and `::test_a_merchant_collector_must_name_a_user_of_the_orders_store` |
| `delivery_company` is unresolvable by design | `CodSettlementWorkflowTest::test_a_delivery_company_collector_is_still_only_a_positive_integer` — fails the day a `delivery_companies` table appears |

## AH. Decisions raised by the 2026-12-02 route-census classification, and one the integrator raises

> **MOVED HERE AT INTEGRATION, 2026-12-02.** Twelfth section letter. `J430` and `J431` are the
> lane's, written into `docs/development/phase-6/PHASE-06-CENSUS-CLASSIFICATION-W7.md`; `J440` is
> mine, raised because a ratchet fired and the remedy it names is a security-posture decision.
>
> **That lane inverted my own brief's premise and was right.** I had told it two of its six failures
> "change what a gate admits, so this is not optional". **Neither did.** In both cases the gate was
> the half that was done and the census was the half that was stale -- and it proved the first by
> mutation: deleting the explicit permission entry reddens the census while the behavioural test
> stays GREEN, because the fallback resolves to the same permission. Nothing under `app/`,
> `routes/`, `resources/`, `database/` or `packages/` changed in that slice.

### `J430` — should `ReportPermission`'s fallback REFUSE an action it does not know, instead of admitting it under `Manage Reports`?

**The question, in the owner's terms.** The report gate resolves a permission from
`ReportPermission::ACTIONS[$action] ?? 'Manage Reports'`. An action nobody has mapped is therefore
admitted to everyone holding `Manage Reports`. Should an unmapped action be refused instead?

**Why it is being asked now.** The census
`AnalyticsRouteAuthorizationCensusTest::test_every_merchant_analytics_action_resolves_to_its_declared_permission`
fails with the message *"the report gate falls back to Manage Reports for a name it does not know,
which admits by the wrong permission rather than refusing"*, and this slice was asked whether the
fallback itself should change. **It is not change-on-sight**: a gate that starts refusing is a
behaviour change on a shipped surface.

**The measured blast radius today is ZERO.** 2026-12-02, against the booted route table: **34 routes
carry `ReportPermission`, across 31 distinct actions; `ACTIONS` holds exactly 31 entries; the
routed set and the mapped set are IDENTICAL in both directions** — no routed action relies on the
fallback, and no map entry names an action that is not routed behind the gate. So flipping the
fallback to refuse would change the answer for **no request that exists today**.

**What it would change, which is the part that needs a decision.**

* **The failure mode for a future unmapped action.** Today: admitted to `Manage Reports` holders,
  silently and possibly too widely — the exact harm `ReportPermission`'s own `FINANCE` comment
  records (*"an unmapped finance action would have been admitted by the wrong permission rather than
  refused"*). With a refusing fallback: refused. The refusal would **not** lock out the operator or
  the tenant owner, because `ReportAccess::permits()` admits both **before** the permission is asked
  — so the loss falls on delegated staff only, and presents as "this report screen 403s for my
  staff", which is discoverable and reversible by one map entry.
* **The property the constructor attachment was chosen for.** `ReportPermission` is attached in
  `ReportController`'s constructor precisely so that *"a handler added later is covered without a
  line of its own"*. A refusing fallback keeps the coverage and makes it fail closed instead of
  open; the cost is that a new report screen does not work for staff until it is mapped.
* **The existing belt.** `ReportAuthorizationTest::test_every_routed_report_action_is_mapped_and_gated`
  already fails CI on an unmapped routed action, so the fallback is the runtime braces to a CI belt.
  The case where only the runtime matters is a change that reaches production without that gate
  running.

**Engineering has taken no default.** The recommendation, offered and not applied: the tightening is
small, has zero measured blast radius, and fails closed on the one principal class that is
substantially self-assignable — but it is a behaviour change on a shipped surface and the owner's to
authorise. If authorised, the safe form is a sentinel permission resolved **after** the operator and
owner limbs, never a bare `abort()`, so the ordering trap CLAUDE.md records for `FinancePermission`
is not re-run.

---

### `J431` — should a write route gated by a named rule that admits the operator carry a disposition?

`GAP-1341` above is the concrete instance: `DocumentationEditorialController@review`. The IAM
family's inverted census classifies every handler the operator can reach **through
`PlatformOperatorOnly`, or through a handler that names the operator itself**. A third shape now
exists — a write gated by a named rule whose operator limb lives one call deeper, in a service —
and it is in neither input.

Two answers are defensible and the choice is a governance-scope one, not an engineering one:

1. **Widen input 2** to recognise any predicate that admits the operator. Honest, and it would pull
   in every handler that delegates its check to a service, which is a much larger declared set than
   the family currently claims to have read.
2. **Declare the named rules**, as `AnalyticsRouteAuthorizationCensusTest` now does for the
   `platform/` prefix, and require a disposition for the writes behind each. Narrower, and it keeps
   the census's input a closed, readable set — but it only covers the rules somebody has declared.

Engineering's own preference is (2), because it keeps the safe set enumerated rather than hunting
for dangerous spellings, which is the rule this project has paid for repeatedly. No default has been
taken, and `@review` carries no disposition today.


**EVIDENCE ADDED 2026-12-02, AND IT CHANGES THE QUESTION RATHER THAN JUST SUPPORTING IT. THERE ARE
TWO INSTANCES, NOT ONE, AND THE SECOND ARRIVED NINE DAYS AFTER THE FIRST.** `GAP-1341` recorded
`DocumentationEditorialController@review` — a **write** — as the single occurrence.
`DocumentationEditorialController@index` is the same shape on a **read**: `GET platform/documentation`,
behind the same named rule (`DocumentationEditorialAccessOnly`), with the operator limb one call
deeper in a service.

**The read instance cost something the write one did not: it took THREE censuses out at once** — the
operator's navigation census, the contrast-surface census, and the `GAP-179` host-utility population
census — because all three recognised an operator screen by **one spelling of the gate**
(`str_contains($middleware, 'PlatformOperatorOnly')`), written three times by three workstreams, all
of which went blind on the same day.

**One of those three failures was a false "stale exemption", and that is the part that should decide
this.** The contrast census reported its own `NOT_THE_ADMIN_CHROME` exemption for
`platform/documentation/{category}/{article}` as stale. The route exists, is operator-reachable, and
the measured reason for the exemption still holds. **The cheapest way to make that test pass was to
delete a correct, measured exemption**, after which the screen would have silently re-enrolled as
unmeasured. So a recognition that misses a gate is **not** a conservative error — it invites a
remedy that removes real coverage.

**So the question is no longer only "should a write behind such a rule carry a disposition".** It is
also *how many instruments key on the gate's spelling* — and the answer measured on 2026-12-02 is at
least **four**: those three plus `AnalyticsRouteAuthorizationCensusTest`, which had already adopted
answer (2) for the `platform/` prefix.

**Measured from the booted route table, so the scale of either answer is known.** The `platform/`
prefix holds **50** route rows: **35** behind `PlatformOperatorOnly`, **3** behind a named rule, **0**
authenticated-but-ungated, **12** public. All three named-rule rows are
`DocumentationEditorialAccessOnly` — `GET platform/documentation`,
`GET platform/documentation/{category}/{article}` and **`POST platform/documentation/review`**, which
is `J431`'s own instance. `platform.documentation.delegate` is a POST and keeps `PlatformOperatorOnly`,
so a delegate cannot delegate onward.

**Engineering's stated preference (2) is now implemented for the RECOGNITION axis only, and it
pre-empts neither answer.** The named rules are declared in one shared place with the limb that admits
the operator, matched on the **class** rather than a substring (`str_contains(…, 'PlatformOperatorOnly')`
is also true of a class merely *named after* it), and pinned in both directions: an undeclared rule
reddens naming the rule, and a declared rule that gates nobody reddens rather than becoming a stale
exemption. **No route's admitted set changed, and no disposition was added or removed** — answer (1)
would still widen census input 2 for the IAM family's **disposition** question, which is what remains
open and untouched.

**And one census that looks like it asks the same question has a different right answer, which is
worth knowing before you pick (1).** `HostUtilityCensusPopulationTest`'s population **is** the filter:
the register's 19 routes, their views, occurrence counts and ratios were all measured over exactly the
`PlatformOperatorOnly` set. Widening its recognition would silently redefine the population those
figures belong to. It therefore declares the **departure** instead, and its arithmetic subtracts it so
the declaration cannot quieten the shortfall for free. **A single answer applied to every instrument
would have made that one wrong.**

**One residual, named rather than left:** the contrast **capture** for `/platform/release-notes`
(Arabic and English × light and dark) is **unrun** as of 2026-12-02. The surface is now declared, so
the instrument knows it exists; a declared surface with no capture is a known gap, an undeclared one
is an invisible one.

### `J440` — a global strip mutates every request value, and route-by-route exemption has now happened eight times

**A ratchet fired and I am passing on what it says rather than what I did.** `XSS::handle()` deletes
`javascript`, `alert`, `&lt;` and `&gt;` from every non-credential request value.
`GAP-370` records that this corrupts merchant prose, offers **three options and no recommendation**,
and calls route-by-route exemption **(c)** the worst of the three *"because it corrupts whatever
nobody has reached yet"*.

**It has now been done eight times.** Five were already pinned. Three arrived on 2026-12-02 with the
`I10`/`I19` editorial workflow and `J46`'s release-notes surface:
`platform.documentation.delegate`, `platform.documentation.review`, `platform.release_notes.apply`.

**I extended the pin rather than reverting them, and the reasoning is the decision you are being
asked to confirm or overturn.** Those three routes exist to carry **prose a person wrote** —
editorial documentation, a review note, merchant-readable release notes — so removing their
exemptions would corrupt the very content the feature exists to publish. That is a worse outcome
than another instance of option (c). The exemptions stand, the pin records all eight in both
directions, and a ninth still fails.

**What is overdue is the general case.** At eight routes, "exempt the next one too" is a pattern
rather than an exception, and the thing being decided is a **security posture**: whether a global
strip over every request value should exist at all, or be replaced by escaping at the point of
output (which `J43`'s census already measures) and validation at the point of input. That is yours
rather than engineering's, which is why `GAP-370` has carried three options and no recommendation
since it was raised.

**What it blocks:** nothing today. **Status: OPEN**, and the cost of leaving it is one more exemption
per feature that publishes prose, each of which is a route whose input is no longer stripped while
every other route's still is — so the posture is already inconsistent and becoming more so.

## AI. The decision the integrator failed to move, found by a review of the lane that raised it

> **MOVED HERE 2026-12-02, LATE.** Thirteenth section letter. **`J420` was lodged correctly by its
> lane** — written up in full as `docs/development/phase-6/PHASE-06-CONTEXTUAL-HELP-AND-ANNOUNCEMENTS.md`
> §8.3, with the residual on `GAP-1301` and **no `J<n>` named in the gap register**, which is exactly
> the convention: an id there is an escalation by default and requires an entry here, so naming one
> without an entry would be a row that only LOOKS escalated. **The step that did not happen is mine.**
> Moving a lane's question into this document is the integrator's, and I did not do it — so for part
> of a day `app/Support/Help/MerchantAnnouncements.php` carried two docblock references telling a
> reader that `J420` asks the owner a product question, while this document had never heard of it.
>
> **Nothing caught it, and that is worth recording.** `OwnerDecisionPackageIntegrityTest` reads every
> backticked `` `J<n>` `` in the **gap register** and requires a matching entry here. `J420` is named
> in `app/`, in a phase document and in the observability inventory — **none of which that ratchet
> reads** — so an id can be live in shipped source with no owner-facing entry and no gate says so.
> The register half of the convention worked perfectly; the half that depends on a person did not.
> Found only because the lane's closing note asked me whether three residuals should stay under one
> `J420` or become separate rows, and the id was unfamiliar.

### `J420` — should the durable announcement list paginate, or should published notices age out?

**Original Master Plan requirement:** `CTRL-003` — «سياسات عامة وإعلانات صيانة وسجل تغييرات»
(*public policies, maintenance announcements and a change log*), via `GAP-1301`.

**Exact question.** A merchant's own announcements are found up to `MAX_SCAN` rows of platform
history deep. Past that their list is **incomplete, the platform is told in the log, and the merchant
is not** — deliberately. Should the list paginate, should published announcements age out, or is the
bound the answer?

**Why there is a bound at all.** Without one a reader walks the whole table one page at a time, which
is a self-inflicted outage on the merchant panel for a table nobody prunes. The only thing that
removes the horizon entirely is matching the audience in SQL, which is ruled out on collation grounds
and would be a second copy of `AnnouncementAudience::reaches()`.

**Three bounds, one question, and all three are now measured.** An independent review of the lane
that raised this corrected its own framing — the walk was **not** conditional on a reader matching
nothing, so it was the ordinary state of a platform with a hundred published notices and some
targeting, not an extreme. Measured on a four-page history, a quarter of it platform-wide: the panel
read the announcement table **five times per visit** (four its own, one the layout banner's) and the
app door **twice per call**. Both doors now ask for one screenful — **panel 2, app 1** — and the
ceiling report is throttled to once per process, because past `MAX_SCAN` rows it fired once per
request per merchant, and a line describing the ordinary state is a line nobody reads.

**That fix added a fourth bound at a nearer number, which is why it is the same question.** The
durable list now ends at a screenful with **no pagination and no marker** — the silent truncation
`GAP-1300` closed for the audience case, at a different depth. And the bound is a **coarser version
of the channel that change closed**: a caller reads `min(N, their own total among the newest
MAX_SCAN published rows)`, so a merchant who already knows a notice was sent to them learns from its
absence that roughly `MAX_SCAN` or more rows are newer, with a one-to-ten-query timing channel beside
it. One bit per notice the reader already knows about — recorded, not fixed, because it is strictly
narrower than what `GAP-1300` closed and the remedy is this decision's option (ii).

| | option | what it costs |
|---|---|---|
| **(i)** | **Paginate the durable list**, so a merchant can page back through their own history. | A UI change on a screen that shows one page today. Removes the screenful truncation; leaves the `MAX_SCAN` horizon and the enumeration bit. |
| **(ii)** | **Give published announcements a retention or archive rule**, so the table stops growing without bound. | Settles all three residuals at once, including the enumeration bit. But it decides that platform notices expire, which is a product statement about your own change log. |
| **(iii)** | **Accept the bound and the log line as the answer.** | Nothing to build. A platform publishing a hundred notices between one merchant's own is in a different conversation — but a merchant's list is then quietly incomplete and only the platform knows. |

**Engineering has taken no default and says so.** Option (iii) is what ships, because it is what the
code already does, not because it was chosen.

**Remaining programming after approval:** (i) a paginated list plus its pins — small-to-medium.
(ii) a retention rule, an archive decision and a migration — medium, and it needs your retention
period. (iii) none; close `GAP-1301` with your ruling as its disposition.

**Blocks implementation or release:** **neither.** `platform_maintenance_announcements` ships empty,
so no merchant has a screenful of their own to lose yet. The cost of leaving it is that the bound
becomes load-bearing the first time the platform publishes in volume.

## AJ. Two more the integrator failed to move — found by a census, not by noticing

> **MOVED HERE 2026-12-02.** Fourteenth section letter. After `J420` (section AI) I ran the census I
> should have run first: every `J<n>` named anywhere in `app/`, `tests/`, `docs/`, `routes/`,
> `config/` or `database/`, against the ids this document declares. **The person-dependent step had
> failed THREE times, not once** — `J420`, and these two.
>
> **A note on how the census itself nearly went wrong, because it is the same lesson:** my first run
> enumerated the safe set as *"ids with a `###` heading or a `| **id** |` row"* and found **128**
> declared where the gate derives **175**. I took that as a recognition failure in my own scanner —
> the trap this file records repeatedly — and went to read the gate's scanner rather than trust mine.
> It turned out both were right: the gate's pattern is `[A-Z]{1,2}[0-9]{1,3}`, so its 175 spans every
> id family and my 128 was the `J` family alone. **The comparison was sound; my confidence in it was
> not, and checking cost one command.** A census whose safe set credits far less than a known count
> should be suspected on that alone — and then actually checked, because sometimes it is fine.
>
> **AND THE REAL FIX IS NOT THIS SECTION.** Three misses in one convention is a gate's absence, not
> three careless moments. `Tests\Unit\Governance\EveryEscalatedIdReachesTheOwnerTest` now asserts
> that every `J<n>` named in `app/` has an entry here, in both directions — so a lane may raise a
> question in a docblock and the suite, not the integrator's memory, is what carries it to you.

### `J180` — may a coupon's discount equal its minimum spend, or must it be strictly less?

**Original Master Plan requirement:** the coupon rules under Phase 04 promotions, via `GAP-525`.

**Exact question.** `CouponSpendRule` refuses a discount that is **equal** to the minimum spend
(`>=`, not `>`). So a merchant may not write "spend 50, save 50" — only "spend 50, save 49.99". Is
that the rule you want?

**Why it is yours and not engineering's.** It is the shipped handler's behaviour, preserved exactly
and measured by `Tests\Feature\Merchant\CouponSpendGuardAgreesWithTheServerTest` driving the real
route. What a coupon may be is a business rule. The class was extracted because the rule existed in
**four copies with three different behaviours** — two controller methods and two browser guards that
agreed with neither — so the only defect engineering closed was the client lying about the server.
Changing the operator from `>=` to `>` would be a business-rule change dressed as a tidy-up.

| | option | what it costs |
|---|---|---|
| **A** | Keep `>=` — a discount equal to the minimum spend is refused *(ships)*. | A merchant cannot offer a 100%-of-threshold coupon, which is an ordinary promotion ("spend 50, get 50 off"). |
| **B** | Change to `>` — equal is allowed, only a discount **exceeding** the minimum is refused. | Permits a zero-net-cost order on the goods, which may be exactly what a promotion wants, or may be a hole depending on whether carriage is still charged. |

**Engineering recommends nothing** and says so: both are defensible and the choice is commercial.

**Remaining programming after approval:** one operator in one class, plus its pins and the browser
guard rendered from it — **small**, and it moves every surface at once by construction.

**Blocks implementation or release:** neither. The behaviour ships and is consistent across server
and browser for the first time.

### `J181` — a blank maximum spend refuses the coupon outright, and it looks like an accident

**Original Master Plan requirement:** as `J180`, via `GAP-525`.

**Exact question.** A merchant who sets a minimum spend and leaves the maximum spend **blank cannot
save a non-percentage coupon at all.** Is that intended, or should a blank maximum mean "no maximum"?

**The mechanism, measured.** `ConvertEmptyStringsToNull` is in this application's global middleware
stack, so an untouched `Form::number()` arrives as `null`; the comparisons are **loose**, not
numeric; and `null <= $discount` is **TRUE** in PHP 8.3 — so the refusal fires. Note the asymmetry
that makes this look unintended: **a blank MINIMUM spend skips the whole rule**, because the
handler's gate is `isset($request->minimum_spend)` and `Request::__isset()` is
`! is_null($this->__get($key))`, so `null` there means "no spend rule" rather than "a minimum of
zero". **The same blank value means "no constraint" in one field and "refuse the save" in the other.**

| | option | what it costs |
|---|---|---|
| **A** | Keep it *(ships)*. | A merchant filling in only a minimum hits a refusal with no obvious cause. This is the shape most likely to be read as a bug by whoever meets it. |
| **B** | A blank maximum means **no maximum**, matching what a blank minimum already means. | Consistent, and almost certainly what a merchant expects — but it is still a business-rule change, and it makes a previously-unsaveable coupon saveable. |
| **C** | Require the maximum explicitly, and say so in the form. | No rule changes; the merchant is told. Smallest behavioural change, largest UI change. |

**Engineering's reading, offered and not applied: B**, on the ground that one blank value should not
mean two opposite things in two adjacent fields. **It is not engineering's to take**, because it
changes what a coupon may be. **This is the one of the three I would put to you first**, since A is
indistinguishable from a defect to the merchant who meets it.

**Remaining programming after approval:** *A* — none. *B* — the loose comparison's null arm plus
pins and the browser guard — **small**. *C* — a form change and a validation message — small.

**Blocks implementation or release:** neither, but A is a live merchant-facing refusal with no
stated cause.

## AK. The decision a lane drafted and the integrator's own new gate would NOT have caught

> **MOVED HERE 2026-12-02.** Fifteenth section letter. `J334` was drafted in full by the refund-guard
> lane in `docs/development/phase-4/PHASE-04-J40-J41-J74-EXCHANGE-AND-RESTOCK.md` §4, correctly left
> un-lodged and with no `J<n>` written into the gap register, exactly as `J330`–`J332` were handled.
>
> **AND IT IS THE CASE THAT PROVES MY OWN GATE WAS TOO NARROW, WHICH IS WHY THAT IS RECORDED HERE
> RATHER THAN QUIETLY FIXED.** Earlier the same day I added
> `Tests\Unit\Governance\EveryEscalatedIdReachesTheOwnerTest` after three ids (`J420`, `J180`, `J181`)
> turned out to be live in shipped source with no entry in this document. That gate reads **`app/`
> only**. `J334` is named in a phase document and **not** in `app/`, so **the gate I had just built to
> stop this class would have missed the very next instance** — and `J420` was caught only because it
> happened to be named in `app/` *as well*.
>
> That is the recognition-axis failure this file records over and over, arriving in the control
> written to prevent it, one working day after the lesson. The gate's population is now `app/` **plus**
> `docs/development/phase-*/`, which is where the convention says a lane lodges its question, and it
> was proved on `J334` itself — red naming the id and the phase document **before** this section
> existed, green after — rather than on a planted probe.

### `J334` — may a merchant delete its own refund records, and under what retention rule?

> **DECIDED 2026-12-03 — option D APPROVED, with option A as the immediate floor, and IMPLEMENTED
> the same day and published with its fix** (`OWNER-RULINGS-2026-12-03.md` §5,
> `docs/development/phase-4/PHASE-04-J334-REFUND-RECORD-PROTECTION.md`). Deletion of a financial
> refund record is prohibited for merchants, staff **and** the platform operator, with no operator
> exemption; the original record and its settlement history are preserved; and an audited correction
> path annotates through explicit compensating events instead. Nothing that hides a record from the
> duplicate-payment check was introduced, which the ruling forbids by name.
>
> **THE RETENTION PERIOD IS NOT SETTLED AND NO DEFAULT WAS TAKEN.** The ruling asked for the
> prohibition to be completed without waiting for it, so the implementation carries no expiry, no
> scheduled deletion and no command. **Gate: a mandatory independent financial AND security review —
> not held.**
>
> The question below is left exactly as it was asked. This file is the register of the *questions*,
> and an answered one is still the record of what was put to you and why.

**Original Master Plan requirement:** the refund-record obligations under `P04-P6` / `RET-005`, via
`GAP-1229`, and your standing instruction of 2026-11-11.

**Exact question.** A merchant can bulk-delete their own `order_refunds` rows **with no permission
check at all.** Should refund records join `plan-order` as records that may not be deleted — and if
so, under what retention and correction policy?

**Measured end to end**, `tests/Support/Security/bin/measure-bulk-delete-order-refunds-door.php`, 0
unexpected readings:

* `BulkDeleteTenantGuard` maps `'order-refunds' => OrderRefund::class`, and `order-refunds` is in
  **none** of `FINANCIAL_RECORDS` (which holds `'plan-order'` and nothing else), `PLATFORM_GLOBAL`,
  `PERMISSIONS` (26 entries) or `CUSTOMER_KEYED`.
* **Driven:** a merchant holding **neither** `Manage Order Refund Request` **nor any** `Delete *`
  permission → **HTTP 200**, and their own settled `Refunded` row is **gone**. The other tenant's is
  intact.
* **Reachability needs two rows and neither is a permission.** `POST bulk-delete` does not exist with
  `add_on_managers` empty and `BulkDelete` is not a static addon; one row makes the module loadable —
  and `loadDynamicAddons()` has no `is_enable` predicate, so even a **disabled** row registers the
  route — while a `userActiveModule` row carries it past the module's own plan check.
* **The tenancy half is closed twice** (the guard narrows the id list, and `OrderRefund` really is in
  `scoped_models`). **What is open is authorization**, and `order-refunds` is the only merchant-data
  type on that door that asks for nothing.

**Why it matters beyond the deletion itself.** It removes the **one-row-per-order premise that the
whole no-double-payment argument rests on.** Afterwards the storefront creator's duplicate check
answers false, so a new request can be created, approved and paid a second time — while
`store_order_financials.paid_amount` survives by design (`P4-F124`), so the ceiling has not shrunk to
stop it.

| | option | what it costs |
|---|---|---|
| **A** | **Add `'order-refunds'` to `FINANCIAL_RECORDS`** — one fail-closed line, the same family as your 2026-11-11 instruction. | It **removes a working screen's function** for every merchant with `BulkDelete` active; and that list is checked **ahead of the operator bypass**, deliberately, so it refuses **the platform operator too** — leaving **no correction path** for a refund row created in error. |
| **B** | **Add it to `PERMISSIONS` instead** — require a named permission to delete. | Narrows staff but **not the owner**, and the owner is the party the record is evidence against. Named as a smaller alternative and **not** recommended as a substitute for A. |
| **C** | **Leave it**, and state that refund rows are merchant-deletable. | No behaviour change; the double-payment premise stays breakable by a merchant with no relevant permission. |
| **D** | **A** plus a retention-and-correction policy that defines who may correct an erroneous row and how. | The complete answer, and the one your 2026-11-11 wording points at — it made the prohibition explicitly *pending a policy* rather than permanent. It needs you to state the policy. |

**Engineering recommends A as the floor and D as the answer**, and did not land either: A is a
behaviour change on a shipped surface **and** it refuses the operator, which this project does not do
to the platform operator without your word.

**Remaining programming after approval:** *A* — one line plus pins, **small**. *B* — one line plus
pins, small. *C* — none; close `GAP-1229` with your ruling. *D* — A, plus a correction path for the
operator (a soft-delete or an audited correction door), **medium**, and it cannot start until you
state the retention rule.

**Blocks implementation or release:** blocks neither today. **But it is the one open item that can
re-open a closed double-payment channel**, so it belongs with the refund decisions rather than after
them.
