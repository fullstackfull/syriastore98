# Owner decision brief — opened 2026-12-01, corrected 2026-12-02

**What this is.** The owner asked for *one concise consolidated decision package* giving, per
decision: the ID, the exact unresolved question, the available options, **a recommended answer**, the
consequences of that choice, and whether it blocks implementation or only release.

**What this is NOT.** It is not a new decision register. `OWNER-DECISION-PACKAGE.md` remains the
authoritative record and every row below points into it; nothing here is new, and no option has been
invented — each is quoted or summarised from that file's own entry. Where this brief and that file
disagree, **that file is authoritative and this one is stale.**

**Standing rule this brief obeys.** Engineering does not invent financial, commercial, legal,
consent or authorization policy. The owner restated it in the transfer directive: *"Do not invent
cash, collection, shipment or refund policy."* Where an option would do that, the recommendation
takes one of two shapes — the most reversible option that creates nothing new, or an explicit
*"engineering recommends none, because choosing would invent &lt;the named policy&gt;"* with the smallest
safe interim posture named. **Both are recommendations.** Neither is a refusal to answer the
directive.

**Nothing below is blocking the lanes that are running now.** Ten implementation lanes are working
requirements that need none of these answers. This brief exists so that the work which *is* waiting
stops waiting, not to pause anything.

---

## 0. THREE CORRECTIONS TO THIS BRIEF'S OWN FIRST VERSION, MADE 2026-12-02

Read these first, because they change what you are being asked. The first version of this brief
**asked you three questions you had already answered**, and in one case told you the product was
more broken than it is.

| | what the first version said | measured 2026-12-02 |
|---|---|---|
| `J31` KYC | *"`config('kyc.document_kinds')` ships **empty**, and an empty list refuses every upload. So no merchant can be verified at all."* | **You answered this on 2026-11-30** — *"Store Syria cells only, for now"* — and engineering wired it. `individual.store_syria` carries **4** kinds (`national_id`, `passport`, `selfie_with_id`, `proof_of_address`); `company.store_syria` carries **5** (`commercial_registration`, `articles_of_association`, `authorised_signatory_id`, `authorisation_letter`, `proof_of_address`). The other four cells are empty **by your decision**, not by omission. Store Syria's own verification works. |
| `J30` support access | *"the merchant consent screen is not built"*, and the brief recommended *"measure first, then enforce"* | **That recommendation WAS your answer**, given 2026-11-30, and the engineering half is delivered: `resources/views/support_access/consent.blade.php` + `SupportAccessConsentController`, the operator queue, and a read-only count command whose own description reads *"J30: measure before enforcing"*. |
| `J44` five public policies | asked for the five texts and recommended *"(a) or (c)"* | **You answered this on 2026-11-30** — *"Keep them owed, block release on them."* So it is a **named release blocker**, not an open question. No placeholder, no draft, no interim notice. |

**Why this happened, because the cause matters more than the three rows.** Those four answers were
recorded in a dated `DECIDED` batch near the top of the package, and the **entries themselves were
never updated**. A reader who opens `### J30` sees an open question with an open "The decision"
paragraph. The brief was built from the entries. **The fix is not a better reader** — it is that a
decision's answer belongs in the entry it answers, and three of the seven batches do not put it
there.

### 0.1 · And the same shape had closed four decisions nobody answered

Found and corrected the same day, with a test (`AlreadyDecidedSectionNamesOnlyDecidedIdsTest`):

The package's section headed **"Already decided — do not re-ask"** named `H1`, `H2`, `H3`, `H4`,
`H5` as decided 2026-11-25. Section H's own heading says *"ALL THREE DECIDED"* and your verbatim
answer names **H1, H2 and H3 and no others**. `H4` and `H5` carry an open "The choice" row and no
dated decision anywhere. The same sentence named **`J1`…`J9`**; none of those nine carries a
decision marker anywhere in `docs/development/`.

**The direction of the error is the point.** `H4` is a money and stock path: `6 (SHIPPED) → 0
(PENDING) → 2 (CANCELLED)` lands, the cancel arm restocks and reverses the merchant's entitlement,
and on the courier webhook the principal is a **third party** holding the merchant's secret. Six of
section J's thirteen are money, `J1` among them — *"it moves a refund AMOUNT, which is the one thing
the standing rules put furthest out of engineering's reach"*, its own words. **A reader who trusted
that heading would have filed a live stock defect as owner-approved and stopped asking.**

So **eleven decisions join this brief that the first version did not know were open**: `H4`, `H5`,
and `J1` through `J9`. They are not new work; they are old questions that a sentence closed.

---

## 1. WHAT IS GENUINELY OPEN — the count, measured

| | |
|---|---|
| decisions **declared** in the package | **179** (two shapes: `### <id>` sections and `| **<id>** |` table rows — a census that knows only one shape misses half, which is how the 27 table-row decisions went unnoticed). The 175th is `J420`, section AI, which a lane lodged correctly in its phase document and the INTEGRATOR failed to move here for part of 2026-12-02 — and no gate could see it, because the integrity ratchet reads backticked ids in the GAP REGISTER and `J420` was named only in `app/`, a phase document and the observability inventory |
| **provably decided** — a dated `DECIDED` marker in the entry, its row, or its section's heading | **27** — **`J50` and `I11` joined them on 2026-12-06, and they are ONE decision counted under two ids** (the package declares the same question twice, as section `J50` and as row `I11` of the blocked-scope table), so the count moves by two while one question was answered: the Flutter gateway editors are declined, payment gateway credential configuration stays web-only, and the six commented-out files were deleted under it on 2026-12-02 (`GAP-1083`). The decision was recorded then; the matrix row and `GAP-180` were closed `ACCEPTED OUT OF SCOPE` on 2026-12-06, which is when this figure moved. `J45` joined them on 2026-12-06 (announcement targeting: permitted with four conditions, three already met, and the fourth — an announcement already sent is not retargetable — implemented the same day). `J35` joined them on 2026-12-06 (the operator decision queue: decided wider than the recommendation, six by-construction populations in one read-and-route list, implemented the same day). `J334` joined on 2026-12-03 (refund-record protection: option D approved with option A as the floor, implemented and published with its fix the same day). Its **retention period** is still open and is NOT counted as decided here, because the ruling itself says to complete the prohibition without waiting for it |
| **genuinely open** | **152** — 154 until `J50`/`I11` were counted on 2026-12-06, 156 until `J35` and then `J45` were decided the same day |
| of those, carrying a recommendation | **150** of **152** (152 of 154 until `J50`/`I11`, which carried one, were counted on 2026-12-06; 154 of 156 until `J35` and then `J45`, each of which also carried one, were decided the same day) — the four recommendation lanes finished on 2026-12-02 and every open decision carried one, which is what the directive asked for. `J420` and `J180` are the two exceptions and deliberately so: engineering declines to pick between paginating the announcement list and letting notices age out, because option (iii) is what ships only by virtue of being what the code already does. **The count was NOT bumped to 153 to keep the sentence tidy** — that would have claimed a recommendation that does not exist. |
| of those, carrying **no recommendation at all** | **0** — down from 91 measured this morning |

The directive asks for a recommended answer to each. **Four lanes are writing them into the package
entries now**, in four disjoint ranges so the owner's decision record cannot be corrupted by a merge:
21 + 21 + 20 + 27 decisions. This brief carries the ones that were already recommended and the four
families below; the per-decision recommendations land in the package itself, where the next reader
will look, and in `docs/development/decision-recommendations/`.

---

## 2. WHAT BLOCKS THE REST OF THE PLAN — the classification the directive asked for

The directive asks *exactly which requirements remain blocked by owner decisions, external
dependencies or human acceptance*, and warns against *claiming programming completion merely because
most remaining requirements are owner-dependent.* Measured over all **395** requirement rows in
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`:

| status | rows |
|---|---|
| VERIFIED COMPLETE | **221** | *(**RESTORED to 221 later the same day, 2026-12-17, when `P2.5-A-03` was RE-PROMOTED: the four report surfaces that had gone non-terminal were driven in a real browser and captured in four combinations each, `PENDING` went 4 -> 0, and the requirement's own Expected behaviour -- *"All 295 inventoried surfaces carry a terminal state"* -- holds again. **THE ROUND TRIP IS KEPT IN FULL, AND THE NET FIGURE IS THE LEAST INFORMATIVE THING ABOUT IT:** a reader who sees only 221 -> 220 -> 221 learns that nothing happened, when what happened is that the matrix refused to call a non-terminal state terminal and then the work was done that made it terminal. Both halves were true when written. **And the capture pass is what found the eight uncaught JavaScript exceptions on five merchant report pages** -- every one behind HTTP 200 with a correct server-rendered body, so no status assertion and no suite could see them; they are fixed, and the harness that had collected and then ignored them now fails on a console error.** **220 from 2026-12-16 until 2026-12-17, when `P2.5-A-03` was DEMOTED to `PARTIALLY IMPLEMENTED` — the ONLY demotion in this chain, and a correction rather than a regression: four Phase 2.5 surfaces had been BLOCKED on `ReportController`'s MySQL-only constructs, those constructs left the file on 2026-12-01, and the generator then gave those four rows a non-terminal `PENDING` state, so the requirement's own Expected behaviour — *"All 295 inventoried surfaces carry a terminal state"* — stopped holding. `PARTIALLY IMPLEMENTED` rose by the same one row. THE STALE FIGURE IN THIS CELL WAS CAUGHT BY THE RATCHET AND NOT BY THE LANE THAT MOVED IT: that lane's worktree had no `vendor/`, so it could not run `tests/Unit/Governance` at all.** **220 from 2026-12-16, when `P03-C-01` was promoted — and it moved on a DECISION ALREADY ON RECORD (`D-21`, 2026-12-06, *"Approved as built"*) rather than on any new engineering, which is the only kind of promotion in this chain that does not represent work landing; `PARTIALLY IMPLEMENTED` fell by the same one row. The same reconciliation pass put thirty-one other rows to the same question and promoted NONE of them.** **219 until 2026-12-16, when `PRICE-003` was promoted — the priced customisation was built end to end, from the storefront form through the basket into the order row and out to the admin app, and the two live money defects its independent review found were fixed and each falsified by restoring its own mutation; `PARTIALLY IMPLEMENTED` fell by the same one row.** 218 until 2026-12-15, when `PRICE-002` was promoted — its fourth axis, markets, was built, so all four nouns of *price lists for wholesale, tiers, markets and channels* are delivered; `PARTIALLY IMPLEMENTED` fell by the same one row.** 212 until 2026-12-13, when `P05-01` closed, then 216, then 218 when the integrator re-termed `P02-G5` and `P02-K8` -- both engineering-closed rows whose stale descriptive fields had kept a `PARTIALLY IMPLEMENTED` label alive; this cell is ratcheted against the matrix, so it tracks the matrix rather than the date in this file's name)*
| PARTIALLY IMPLEMENTED | 111 | *(**back to 111 on 2026-12-17**, when `P2.5-A-03` left again for `VERIFIED COMPLETE` on the captures described in the cell above -- it had arrived here that same morning, and the day's two movements cancel in this figure while recording two different true statements. 112 from 2026-12-16 until 2026-12-17, when `P2.5-A-03` was demoted here from `VERIFIED COMPLETE` for the reason in the cell above. 112 until 2026-12-16; `P03-C-01` left for `VERIFIED COMPLETE` on `D-21`, with no new engineering. 113 until 2026-12-16; `PRICE-003` left for `VERIFIED COMPLETE`. 114 until 2026-12-15; `PRICE-002` left for `VERIFIED COMPLETE`)*
| IMPLEMENTED — VERIFICATION INCOMPLETE | 23 |
| OWNER-APPROVED DEFERRED *(closed, with a decision behind it)* | 18 |
| OWNER DECISION REQUIRED | 8 |
| EXTERNALLY BLOCKED | 10 |
| NOT IMPLEMENTED | 0 | *(the label is still in the vocabulary; no row carries it as of 2026-12-13)*
| ACCEPTED OUT OF SCOPE *(closed)* | 3 |
| MEASURED, NONE VERIFIED COMPLETE | 1 | *(`P05-MKT-ANA`, the eighteen recovered MKT and ANA decision ids as one family group. **This cell is why this table's total is ONE more than the matrix headline's**, re-stated 2026-12-13 after the off-by-one was recorded rather than reconciled on 2026-12-12: the headline and the summary table are built from the eight-label controlled vocabulary, which this label is not in, while this table is built from every `**Status:**` line there is. Both are right about what they measure. It is NOT re-labelled into the vocabulary, because that would move a denominator the owner is reading.)*

<!-- RE-MEASURED 2026-12-06 by the same scan the gate uses (`OwnerDecisionBriefQuotesMeasuredFiguresTest::requirementStatuses()`), over the same 387 rows. SIX of the nine figures had drifted and only ONE of the six was this day's work, which is why the whole column was re-measured rather than the one cell edited: VERIFIED COMPLETE 207 -> 208 (`PRD-002`, promoted when its business-type taxonomy was supplied), PARTIALLY IMPLEMENTED 111 -> 109, IMPLEMENTED - VERIFICATION INCOMPLETE 22 -> 23, OWNER DECISION REQUIRED 11 -> 15, NOT IMPLEMENTED 7 -> 2. The gate asserts only the total, the VERIFIED COMPLETE count and the open count, so the other four had drifted silently -- the duplicated-figure hazard in the document whose whole purpose is to give the owner measured figures. -->

Setting aside the 21 that are closed, **153** are open. **BACK TO 153 on 2026-12-17**, when `P2.5-A-03` was re-promoted on the four captures; the closed set is unchanged at 21, so the whole of this move is one requirement leaving the open side because the terminal-state claim its Expected behaviour makes holds again -- `PENDING` is 0 and the four surfaces are captured, not merely unblocked. **154 from 2026-12-16 until 2026-12-17**, when `P2.5-A-03` was demoted to `PARTIALLY IMPLEMENTED`; the closed set is unchanged at 21, so the whole of this move is one requirement returning to the open side because the terminal-state claim its Expected behaviour makes stopped being true — the four surfaces it covers are no longer BLOCKED, which is why they are no longer terminal. **154 until 2026-12-16**, when `P03-C-01` was promoted on the recorded decision `D-21` and no new engineering; the closed set is unchanged at 21, so the whole of this move is one requirement leaving the open side because a decision it was waiting on had already been given. **155 until 2026-12-16**, when `PRICE-003`'s priced customisation was built and that row closed; the closed set is unchanged at 21, so again the whole of the move is one requirement leaving the open side. **156 until 2026-12-15**, when `PRICE-002`'s markets axis was built and that row closed; the closed set is unchanged at 21, so the whole of the move is one requirement leaving the open side. **RE-MEASURED AGAIN 2026-12-13, LATER THE SAME DAY — 157 → 155, because the integrator's single figure pass re-termed `P02-G5` (workspace UI preferences, delivered under owner ruling `J53` and measured at 22 passed / 78 assertions) and `P02-K8` (Flutter orders and order details, all four surfaces closed by execution that day). NEITHER IS NEW ENGINEERING: both rows were engineering-closed already and both carried `Actual behaviour`, `Gap`, `Implementation` and `Evidence` fields describing a state their own later bullets had refuted, so the label was stale rather than the work incomplete. That is the opposite direction from the `GAP-347` and `PRICE-002` corrections above, and both directions are the same defect: a figure that is not what the rows say. MEASURED by the gate's own scan (394 rows − 218 VERIFIED − 18 OWNER-APPROVED DEFERRED − 3 ACCEPTED OUT OF SCOPE = 155).** **RE-MEASURED 2026-12-13 at the full-completion integration — 156 → 157, and the denominator 393 → 394, because `PRICE-002` (wholesale, customer segments, tiers, channels and markets) was given the requirement section it had never had: `PRICE-001` and `PRICE-003`…`PRICE-007` each carried one and `PRICE-002` carried none, so the row existed in the register and in no status tally. THE RISE IS THE SAME KIND AS `GAP-347`'s BELOW AND IS NOT A REGRESSION — it was an approved plan requirement, open the whole time and invisible. Its wholesale/segment, tier and channel limbs are BUILT; markets are not, which is why the status is `PARTIALLY IMPLEMENTED`. The four other cells in the table above moved in the same re-measurement and ONLY ONE of the five was this day's work — `PARTIALLY IMPLEMENTED` 109 → 115, `OWNER DECISION REQUIRED` 15 → 8, `EXTERNALLY BLOCKED` 9 → 10, `NOT IMPLEMENTED` 2 → 0, `ACCEPTED OUT OF SCOPE` 2 → 3 — which is the 2026-12-06 note's lesson repeating: the gate asserts three figures and the rest of the column drifts silently. MEASURED by the gate's own scan over this tree's matrix (394 rows − 216 VERIFIED − 18 OWNER-APPROVED DEFERRED − 3 ACCEPTED OUT OF SCOPE = 157).** **CORRECTED 2026-12-13 — 157 → 156, because `P01-LEDGER-OWN-05` closed: its limb (b), pint, was decided under the delegated authority against adoption, with a measured reason.** **CORRECTED 2026-12-13 — 160 → 159, because `P05-01` closed: `D-N43` was resolved under the owner's delegation of routine product decisions and the answer was built.** **CORRECTED AGAIN 2026-12-12 — 157 → 161 and the denominator 387 → 393, because `GAP-347`'s six §04-E pricing requirements (`PRICE-001`, `PRICE-003`, `PRICE-004`, `PRICE-005`, `PRICE-006`, `PRICE-007`) were carried into the matrix for the first time: four PARTIALLY IMPLEMENTED and two VERIFIED COMPLETE, so the open population rises by four even though two requirements were promoted. **THE RISE IS THE POINT AND NOT A REGRESSION** — these six were approved plan requirements that no tracker had ever counted, so they were open the whole time and invisible, which is exactly what §4.1's *"never silently reduce the approved scope"* forbids. MEASURED by the gate's own scan over the matrix (393 rows − 211 VERIFIED − 18 OWNER-APPROVED DEFERRED − 3 ACCEPTED OUT OF SCOPE = 161).** **CORRECTED AT THE p-h-saas MERGE, 2026-12-07 — 158 → 157, because `P06-07` was declined (`J50`/`I11`) to `ACCEPTED OUT OF SCOPE`, which is a closed label; MEASURED by the gate's own scan over the merged matrix (387 rows − 209 VERIFIED − 18 OWNER-APPROVED DEFERRED − 3 ACCEPTED OUT OF SCOPE = 157). Before that, 159 → 158 by delivery at lane M's merge, and the VERIFIED COMPLETE count 208 → 209, both MEASURED by the gate's own scan over the merged matrix rather than inferred from either branch's figure.** `P01-LEDGER-MIG-02` (the `customers.password_otp` type mismatch)
left the open set: the web password reset stopped writing a bcrypt hash into that `int(11)` column
and now issues the code through `CustomerPasswordResetService`, so the `D-15` column widening it
was waiting on is **unnecessary rather than outstanding** and the row is `VERIFIED COMPLETE`,
verified on 10.11.14-MariaDB with the strict `sql_mode` set by the harness itself. Its blocker in
the table below was **owner decision**, so that bucket moves with it and nothing else in the table changes. Lane M's own narrative for the row is kept above verbatim; only its arithmetic is this tree's. **CORRECTED 2026-12-06 — 160 → 159, and the blocker table below moves with it rather than being left to add up to the old figure.** `PRD-002` (attributes and templates by business type) was promoted to `VERIFIED COMPLETE` on 2026-12-06, so it left the open set. **Its blocker in this brief was `owner decision` — the business-type taxonomy, which the row's own `Next action` had put to the owner — and the thing that discharged it was a DELEGATION rather than an owner answer:** the Phase 04 lane coordinator supplied the taxonomy under the owner's directive of that date §2, and `config/business_types.php` records that the owner did not supply it. So that bucket is **58 → 57** and nothing else in the table changes; the new sum is 159. **PREVIOUS CORRECTION, 2026-12-05 — 161 → 160.** `P04-P1-05` (cart and GUEST checkout) was promoted to `VERIFIED COMPLETE` by the integrator on 2026-12-05, so it left the open set. Its blocker in this brief was **owner decision** — the oversell default, raised as `GAP-500` on 2026-12-01 with the row's own words *"it is NOT engineering's to take unasked"* — and the owner answered it as `J74` the next day, which is what let the engineering half finish. So that bucket is **59 → 58** and nothing else in the table changes; the new sum is 160. The row's one residual, `J331`, is `INV-004`'s and is counted there, not here. Classifying those by what blocks them, with
**ENGINEERING as the default bucket** — the safe-set inversion, so a row whose blocker is spelled in
a way nobody anticipated lands in the bucket that gets *worked* rather than the one that gets
*excused*:

| blocker | rows |
|---|---|
| owner decision | 57 |
| owner decision **+** external dependency | 25 |
| owner decision **+** human acceptance | 23 |
| external dependency | 13 |
| human acceptance | 8 |
| owner **+** external **+** human | 4 |
| external **+** human | 2 |
| **ENGINEERING — still ours to build** | **27** |

**THAT 27 IS A FLOOR AND NOT A FIGURE, AND THE MEASUREMENT THAT SAYS SO IS THIS.** I read six of the
27 whole, and **three were misclassified by their own dispatch fields**: `P2.5-E-07`'s next action
begins *"Owner: decide the GAP-218 audience question"* (owner-blocked, my patterns missed it);
`SAAS-005` carries `IMPLEMENTED - VERIFICATION INCOMPLETE` while its own next action says **DONE
2026-11-30** with a named test and 6 of 6 mutants caught (a stale label over finished work); and
`P06-01`'s `Next action` still read *"Obtain the original plan, in particular exclusions
EX-001–EX-012, before Phase 06 is scoped"* when `DECISION-ID-REGISTER.md` has carried all twelve
since **2026-11-16** — sixteen days. Corrected in `20c511f29`.

So the bucket contains rows that are not engineering's, and omits rows that are. **It is a reading
order, not a completion claim.** Engineering is NOT asserting that programming is done.

---

## 3. The four that are genuinely open and block Phase 06 implementation

### 3.1 · `J42` — Alerting: five values, and nothing alerts anybody today

| | |
|---|---|
| **Exact question** | Five values: incident **thresholds** (queue depth, oldest waiting job, failures per hour, disk used, connections in use), **recipients** and channel, whether any severity carries a **response commitment**, whether a merchant ever **sees** a platform incident, and **retention**. |
| **State today** | Incidents, an append-only event trail, a declared state machine and two operator screens all ship. `PlatformIncidentPolicy::isAlertingConfigured()` returns a hard-coded `false` **and a test asserts that it does**, so the day somebody wires an alert, the screens that say "nothing alerts anybody" go red rather than quietly lying. The policy file is asserted to contain **no numeric literal at all**, so no threshold can arrive by accident. Retention today is **for ever, by default**. |
| **Options** | (a) Answer all five now. (b) Answer thresholds + recipients only, and record response targets, merchant visibility and retention as deferred. (c) Ship with alerting off and record the whole family as deferred. |
| **Recommended** | **(b).** Thresholds and recipients are what make the feature exist; the other three are commitments to merchants — a response time in a label is a promise — and are safer taken deliberately and late than quickly. |
| **Consequence of (b)** | Operators get alerted. No response-time promise is made to anyone, and retention stays "for ever" until you choose, **which is a cost and not a neutral default**. |
| **Blocks** | **IMPLEMENTATION.** A threshold invented by engineering would become the platform's definition of "broken", which the standing rule forbids. |

### 3.2 · `J31`'s residual — what a lapse costs, and who may approve

| | |
|---|---|
| **Exact question** | Your 2026-11-30 answer deliberately left three things open: **validity periods** per document kind, **who may approve** beyond the platform operator, and **what a lapse costs**. |
| **State today** | A lapse costs **nothing** — measured and asserted. Nothing in the product depends on a verification: no payment method, no plan. The config is an **allowlist of what MAY be collected**; it has no required/optional dimension, so *"every merchant must supply X before selling"* is not expressible there and is unbuilt. |
| **Options** | (a) Leave the lapse costing nothing and record that as the answer. (b) Attach a consequence — which is a commercial decision about restricting selling. (c) Set validity periods only, and leave approval and lapse open. |
| **Recommended** | **(a) now, (c) when you have a reason to.** (b) is the only one that changes what a merchant may do, and nothing in the product is waiting on it. Keeping a lapse free is reversible; a restriction that stops a merchant selling is not, and it would be engineering inventing the commercial rule if we chose it. |
| **Consequence of (a)** | Verification stays informational. The screens are honest about that. No merchant is ever stopped by an expired document, which may or may not be what you want — that is the question, and it stays yours. |
| **Blocks** | **NOTHING.** `J85` (how often the expiry sweep runs, and who runs it) sits on top of this and is equally unblocking. |

### 3.3 · `J30`'s residual — the three numbers, and whether to enforce

| | |
|---|---|
| **Exact question** | Grant duration (placeholder 1440 min / 240 emergency), the scope set (five, derived from existing permission families), the approver count (placeholder 2) — and then whether to switch enforcement on. |
| **State today** | Your *"measure first, then enforce"* answer is **delivered**: consent screen, operator queue, and `support:access-gap`, a read-only count of support access taken without merchant consent. `support_access.enforce` ships **`false`**, and the unconstrained door at `StoreController::LoginWithAdmin()` stays open meanwhile — **that is the stated cost of your answer, not an oversight.** |
| **Recommended** | **Run `support:access-gap` over a real period, then set the three numbers against the count.** Engineering has no further half to build before you can. |
| **One caveat worth knowing before you settle `2`** | The `emergency` path authorises a cross-tenant reach with **no merchant involvement at all**, and its entire strength is *"two distinct eligible operators, neither of them the grantee"* — so what that number buys depends on how many `users.type = 'super admin'` rows exist and who can mint one. At two operators it is every operator you have. |
| **Blocks** | **RELEASE** of enforcement. Nothing in implementation waits. |

### 3.4 · `J44` — the five public policy texts

| | |
|---|---|
| **State** | **Answered 2026-11-30: "keep them owed, block release on them."** All five stay empty; `CTRL-003` stays open and visibly waiting on your words. |
| **Recommended** | **No decision is being asked for.** The outstanding item is the five texts themselves, from you or from counsel. Engineering cannot draft them: the words bind the business. |
| **Blocks** | **RELEASE,** by your own decision. No engineering work waits on it. |

---

## 4. Money — the decisions where a wrong answer moves cash

### 4.1 · `J23` — Should a Benefit/Tap return be refused when the charged amount does not match?

| | |
|---|---|
| **Exact question** | When a verified provider reports a captured charge whose amount does not match the plan's server-owned price, should the activation be refused? |
| **Why it is sharper now** | `GAP-440`'s **free-activation** arm and its **replay** arm were both closed on 2026-12-01 (the replay half at integration, after two independent reviews refuted the stated reason for deferring it). What is left on that rail is exactly this: the charge is verified `CAPTURED` but bound to **neither the plan nor the amount**, so a merchant who really pays for the cheapest plan can present that charge once and name the dearest. **`J23` is now the only thing standing between a verified charge and plan substitution.** |
| **What changed in the argument** | The handler used to defer this because *"the unit Tap posts back cannot be established from this environment"*. That was refuted from inside the same file — `planPayWithTap()` sends `'amount' => $price` in major units from the same computation. So the unit **is** known. The honest reason to defer is narrower: per-currency rounding, and a BHD store carrying **3 decimals**, which means a blind comparison can refuse a payment that really moved. |
| **Options** | (a) Refuse on any mismatch. (b) Refuse only when the charge is **less** than the price, with a currency-aware tolerance. (c) Record the mismatch and activate anyway. (d) Leave unbound and accept substitution. |
| **Recommended** | **(b).** It closes substitution — the attack is always "pay less, claim more" — while never refusing an overpayment or a rounding artefact. (a) risks refusing real payments on a live integration, which is the worse failure. |
| **Consequence of (b)** | Substitution stops. A tolerance has to be stated per currency, and getting it wrong refuses a genuine payment, **so the number is the whole decision and not a detail.** |
| **Blocks** | **IMPLEMENTATION** of the last open half of `GAP-440`. Nothing else waits. |

**Also open on the same rail, recorded rather than fixed, and NOT asking for a decision yet:** the
Tap secret key is the platform operator's single setting row, so any captured charge in that one
account verifies for any caller — the new replay guard binds a *spent* charge to its buyer, but an
unspent one is bounded only by being unguessable.

### 4.2 · `J57` + `H4`/`GAP-255` — COD cash, and stock credited for goods in transit

| | |
|---|---|
| **Exact question** | `J57`: a COD order can be marked Paid with **no cash recorded**, and doing so credits the store wallet. `H4`: `6 (SHIPPED) → 0 (PENDING) → 2 (CANCELLED)` lands, and the cancel arm restocks and reverses the entitlement — **stock credited for a parcel still in transit**, and on the courier webhook the principal is a third party holding the merchant's `deliverysyria_secret`. |
| **State today** | Detection is implemented for both. `H4` was listed as decided by a sentence until 2026-12-02 and is **not** decided. |
| **Options** | `H4`: (a) refuse `0` as a write target at both integer doors, and tell the courier platform. (b) refuse it at the webhook only. (c) a from-state rule for `cancel` wherever it is reached. (d) accept and record. `J57`: all its options are statements about when cash is **deemed collected**. |
| **Recommended — `H4`** | **(a), staged as (b) first.** The waypoint is the mechanism for all five states at once; `0` has **no legitimate meaning as a destination** on either door, since no merchant surface in the product writes Pending. (b) first because the webhook is the surface with a third-party principal and no client-side mitigation. **This is a contract change on two endpoints, one of them a third-party integration** — that is the cost, and it is why it is yours and not ours. |
| **Recommended — `J57`** | **Engineering recommends none of its options, because every one of them states when cash is deemed collected, and the directive forbids us inventing that.** The recommendation we *can* make is the interim posture: **stop the wallet credit from being created by a status word alone** — detection already exists, so the smallest reversible step is to refuse the credit until a cash record exists, which creates no cash policy and invents no collection rule. That still needs your word, because it changes what a merchant sees today. |
| **Consequence** | Until `J57` is answered, a merchant's wallet can be credited for money nobody has recorded collecting. Until `H4` is answered, stock can be credited for goods nobody has recorded receiving, by a third party. |
| **Blocks** | **IMPLEMENTATION** of both remedies. Detection ships and all unrelated commerce work continues. |

### 4.3 · `J1`…`J9` — nine decisions a sentence had closed, six of them money

These are in `OWNER-DECISION-PACKAGE.md` section J's table and **have never had a recommendation put
to anybody**, because the "do not re-ask" heading above them hid them. A lane is writing a
recommendation for each now. `J1` is the sharpest: *"should the refund engine honour the store's
'deduct shipping' setting, and what happens to refunds already issued under the present
behaviour?"* — a refund amount, which the standing rules put furthest out of engineering's reach.

**Blocks: IMPLEMENTATION** for the money ones. **They were invisible, not deferred** — that is the
material fact, and it is why they are in this brief rather than only in the package.

### 4.4 · `J182` and `J183` — raised 2026-12-02, and they were ESCALATED INVISIBLY

Both came out of the merchant-settings remainder, both carry full measurements in the gap register
(`GAP-530`, `GAP-531`), and **neither had an entry in the decision package until today** — the gate
that exists to catch exactly that matched only one spelling of a citation, and the register used
another. That is now inverted and both directions are proven. Eight instances of this census class
are on record; this is the eighth.

| | |
|---|---|
| **`J182`** | **Is storage per-store, or the platform's?** `Utility::upload_file()` resolves the driver with `Setting::where('created_by', 1)` — **no store predicate**, and `created_by = 1` is not a tenant — then pushes that row-set's S3 and Wasabi keys, secrets and buckets into the request's filesystem config. So a merchant who selects S3 **changes nothing**, and every store's media is written with the operator's credentials to the operator's bucket. The product offers four controls that say otherwise. |
| **Recommended** | **Withdraw the four controls (option (b)).** It is the only option that makes the product truthful **without moving a single file and without requiring any merchant to hold cloud credentials.** Per-store storage (option (a)) changes where new uploads go while every existing file stays put — working uploads, 404ing history — and needs a position on whose bucket already holds whose customers' files. **Cost of the recommendation:** a merchant who had set one of those controls learns it never applied. That is a disclosure, and better made by you than discovered. |
| **What is deliberately NOT claimed** | This is **not** asserted to be a cross-tenant *read*: the upload path is built from a store id and separation was not driven. One unmeasured follow-up is named in the entry rather than reported as a finding. |
| **`J183`** | **Two merchant controls save a value nothing reads.** `display_tax_option` is written at `TaxOptionController::taxSettings()` and that is its only occurrence in `app/`; `site_time_format` has no formatter at all — `Utility::timeFormat()` does not exist. A merchant chooses, saves, sees a success message, and nothing behaves differently. |
| **Recommended** | **Remove `display_tax_option`; implement `site_time_format`** — they are not the same control and one answer flatters one of them. The first duplicates a choice `price_type`/`shop_price` already make (ten call sites read that pair). The second has no duplicate and the work is one formatter plus a named surface list. |
| **Blocks** | **IMPLEMENTATION** of six of the nine open settings-guidance items — four behind `J182`, two behind `J183`. An instruction for any of them would describe behaviour that does not happen, and the tests pin that silence. |

### 4.5 · `J196`, `J197`, `J198` — raised 2026-12-02 by the payment-surface accessibility pass

| | |
|---|---|
| **`J196`** | **Eight VENDORED payment views restrict pinch-zoom and there is no first-party layout to fix them from** — none `@extends` anything, each being a standalone document with its own `<head>`. The nine first-party ones are fixed. **Recommended: override all eight** through `resources/views/vendor/…`, a mechanism already in use here three times; the edit is one attribute per file. **Cost: eight more vendored documents this project owns and must re-reconcile on every vendor update, on a payment path.** |
| **`J197`** | **Four payment documents render in QUIRKS MODE and the Arabic payment form comes out left-aligned**, although it loads the RTL stylesheet, because no element carries `dir`. Measured against a standards-mode twin: the first label moves `left` 240 → 911 at 1280px. **Recommended: add `dir` now, add the doctype when a payment-surface capture round is scheduled** — `dir` alone mirrors the Arabic form and does not touch box sizing, while the doctype moves every input's computed box model on nine money surfaces and nothing has looked at that. |
| **`J198`** | **A DISCLOSURE, not a question left open.** A payment form's submit button measured **2.03:1** and its `:hover` failed by the same number where a DOM walk cannot see it. The accent was darkened on engineering's own authority at **equal hue and saturation** (5.01:1 rest and hover), and the gateway **logo keeps the exact brand teal**, asserted. **You are told rather than asked because it is a third party's brand colour on a page carrying their name.** If DPO's guidelines mandate the fill, the alternative that keeps `#54C7C3` exactly is dark-teal ink on it: `#174544`, measured at **5.24:1**. |

### 4.6 · `J230` and `J231` — raised 2026-12-02 by the translation-quality pass

| | |
|---|---|
| **`J230`** | **Should fifteen machine-translated locales ship at all, and will you commission translations?** The pass fixed **72 values across 15 of 16 locale files** where the shipped string named a *different real thing* — but it fixed only the class where the right answer is readable without a native speaker, and the measurement of what remains is the question. Measured: the sign-out control's Russian string was `Выход из строя`, **the fixed idiom for equipment BREAKING DOWN**; Turkish `Disable` was `Etkinleştir` — **the same word as that locale's own `Enable`**, so clicking it on an enabled module disabled it under a label reading the opposite; pay buttons read *wages* in six locales; the cart became a **railway track** in Hebrew and a horse-drawn carriage in Dutch; 60 confirm dialogs carry film-subtitle lines (`Je ne sais pas .` for `No`); and the product's **central noun** — `Order` — reads as a sequence, a military command or tidiness in **12 of 15** locales (`ar`, `da`, `it` are correct). |
| **Recommended** | **Ship fewer languages well.** Arabic and English are the product's declared pair and both are in good shape; a locale whose sign-out button says "subscribe" and whose module toggle says the opposite of what it does is worse for that market than no localisation at all, because a shopper or merchant cannot tell a translation error from a product error. **Cost:** withdrawing a language is visible, and some merchants may already rely on one. Commissioning fifteen reviews is the alternative and it is a budget decision, which is why it is yours. |
| **`J231`** | **Which Spanish — `Guardar` or `Salvar`?** `es.json` contradicts itself today. Both are real Spanish; the answer follows from the market. |
| **Recommended** | **`Guardar`, and name the variant once** (`es-ES` or `es-419`) so the question stops recurring per key. Blocks nothing. |

**What engineering did NOT escalate, and the lane corrected itself on it.** Two of its own "owner
question" labels were withdrawn after review: `es` `Approve` = *"approve the project"*, on three
controls including a **merchant withdrawal approval**, is a mistranslation with a correct answer and
is engineering's; and `Order` across twelve locales needs a native speaker rather than a ruling,
since the standard commercial term is established in every one of them. Raising either would have
been the mirror image of the defect this brief's §0 records — putting a decision to the owner that
is not theirs.

### 4.7 · `J260` and `J261` — raised 2026-12-02 by the refund-rails lane

| | |
|---|---|
| **`J260`** | **An order with NO recorded payment is capped at its written-down total after a whole return. Should the merchant be told so?** This is a **wording** question with a money consequence, not a money question — the figure is already settled by your `J39` and `J7` and is not re-opened. `J49`(B) is built: a whole return through the line-return door now carries shipping and tax, measured on the canonical 500 goods / 20 shipping / 20 tax order as a ceiling of **40.00 → 540.00** where a ledger row records the 540.00 paid. Where there is **no** financial row the ceiling stays **40.00**, deliberately: the only stand-in would be the order's stored total, which the return itself wrote down, and nothing on an `orders` row distinguishes a COD order (whose driver collects what is still owed, so the written-down figure *is* what arrived) from a card order (collected in full, up front). Raising it was the first form of the fix and an existing COD test refused it — the bound became 540.00 against 240.00 actually taken. So today the merchant hits a silent dead end on an order whose goods all came back. |
| **Recommended** | **Tell them, and name the remedy** — *"this order records no payment, so the refund is limited to the amount still outstanding; record the payment against the order to refund what was paid."* The ceiling does not move, recording the payment is a route they already have, and it is what lifts the ceiling to 540.00. **Programming after approval:** one translated sentence on an existing refusal arm, both directions. **Blocks:** nothing. |
| **`J261`** | **Which gateways are in contractual use, so a refund rail can name the original captured payment?** This is the single input that unblocks your `I6` ruling, and it may need **no migration at all**. The rail is built and is **empty for a measured reason with two axes whose intersection is empty**: **ten** gateways have a refund contract available here (the provider's own SDK is an installed dependency), and **three** rails record the provider's own capture identifier — every other rail records `checkout:<nonce>`, this server's own nonce, which names no payment at any provider. A Stripe driver written today has nothing to pass as `payment_intent`; a Tap driver has an identifier and no contract here. Asserted as a set relation so it cannot decay. **No gateway was contacted and none may be.** |
| **Recommended** | **Name the live gateways.** For each named one its own integration document supplies the refund endpoint, field names, amount unit, idempotency semantics and partial-refund support, and the capture identifier can be read at the return **without a schema change** — most returns already carry it and the platform simply does not read it, because reading an unused rail's field would be guessing at a contract. The alternative, persisting a capture identifier for every rail, is a persistent migration and therefore yours. **Programming after approval:** one driver per named gateway plus its registry row. **Blocks:** `P04-P6-05` / `GAP-141` implementation and its verification. |

**Settled either way and needing no ruling:** nothing is ever labelled refunded without the
provider's own reference. `RefundOutcome` cannot be constructed as settled without one, and the
status writer additionally requires a live driver at the moment it writes. The lane's own
independent-review pass caught the opposite error in its own work first — a driver merely *existing*
had been enough to report `Refunded` — which is exactly what `I6` prohibits, and it is fixed.

---

### 4.8 · `J300` — raised 2026-12-02 by the multilingual-SEO build, and it is not a money decision

| | |
|---|---|
| **`J300`** | **The platform sitemap index now publishes the roster of active stores, and there is no opt-out.** Your `J113` ruling selected the only construct that lets one shared `robots.txt` speak for many tenants — a sitemap **index** — because a `Sitemap:` directive takes exactly one absolute URL and a crawler reads `robots.txt` only from the origin root. So `GET /sitemap.xml` lists every store whose `is_active` is 1. **No page becomes reachable that was not already reachable:** every storefront is public and indexable today and a crawler following links already finds them. What changes is that the *roster* is in one machine-readable place. |
| **Recommended** | **An operator-level exclusion list, as a CONFIG list that ships empty** — so no migration, inside the authority you have already given, and behaviour identical to today until you put something in it. The reason is that one half of this is speculative and one half is concrete: a competitor enumerating live shops costs little, because the shops are already public, but **staging, demo and internal stores are advertised to search engines today if their `is_active` is 1**, and that is a real defect the moment one exists. The alternative — a per-store merchant setting — is a stored column and therefore a persistent migration, so it stays yours; choose it if the ask ever becomes "merchants control their own visibility" rather than "the platform should not advertise its own test shops". **Blocks nothing.** |

**Both multilingual-SEO requirements are closed by this build**, on an additive `?lang=` parameter — the
only strictly backward-compatible URL form, which is what your constraint *"preserve existing shared
URLs"* selected. No route URI changed, no internal link was rewritten, no cookie is written, and an
indexed URL's canonical is byte-identical to what it was. The honest cost of that choice is stated
rather than hidden: a parameter is weighted less by search engines than a path segment or a
subdomain, so the Arabic half goes from *not separately indexable at all* to *indexable at a
parameter address* — with nothing moved.

---

---

## 5. Phase 2.5 — five decisions, all acceptance rather than engineering

| ID | Exact question | Options | Recommended | Blocks |
|---|---|---|---|---|
| `J51` | **80 golden images over 20 surfaces** are capturable and **asserting nothing**: the suite's 80 skips are all golden cases, skipping because no reviewed baseline exists. Only you can release them as the baseline. | (a) release as baseline (b) re-capture first (c) leave unasserted | **(a)** — the capture pipeline was executed end to end on 2026-12-01 (`flutter test --tags golden --update-goldens`, exit 0, 80 PNGs written; with baselines present the compare run is 91 passed / 0 skipped against 80 skipped without). Leaving them unasserted means the next visual regression is invisible. The images were then **deleted**, because releasing a baseline is this decision. | RELEASE |
| `J77` | `P2.5-B-02`: accept the existing merchant-admin captures, or re-capture? **The terms have changed** since they were taken. | (a) accept as-is (b) re-capture under current terms | **(b)** if the changed terms affect what the captures show; the entry states what changed | RELEASE |
| `J79` | `P2.5-F-03`: the "no emojis as interface icons" rule has **one conditional exception**. Record it, or drop the flag? | (a) record the exception (b) drop the rule's flag | **(a)** — an unrecorded exception is how a rule decays | RELEASE |
| `J80` | `P2.5-G-03`: 85 evidence directories **cannot** be made to satisfy the rule. Is "satisfied going forward" satisfied? | (a) accept going-forward (b) require retrofit | **(a)** — retrofitting 85 historical directories buys nothing a reader needs | RELEASE |
| `J59` | 4,293 controls are below the 44px touch target, **656 of them below WCAG's own 24px floor**. | (a) fix the 656 only (b) fix all 4,293 (c) accept with a recorded caveat | **(a)** — the 656 are a real WCAG failure; the remaining 3,637 are a design-density preference. Note the 44px figure is already **your** number, from the 2026-11-30 batch-six ruling. | IMPLEMENTATION of the fix |

---

## 6. Phase 01 — what is still owed, and none of it is engineering's

| ID | Exact question | Recommended | Blocks |
|---|---|---|---|
| `E3` | The security attestation's **human checklist**. It requires a person to work `.github/SECURITY-DIFF-REVIEW.md` and put the marker on its own line in the PR description. | **A person does it. Adding it from automation would be a falsified security approval** and must not happen. The workflow listens for `edited`, so it re-runs on a description change with no commit needed. | RELEASE |
| `P01-G9` | Human acceptance of every surface built. | A person looks. No measurement substitutes. | RELEASE |
| `GAP-030`/`GAP-050` | `APP_KEY` is in git history and unrotated, so `Crypt::encrypt()` is an encoding and not a control. Rotation needs owner authorisation. | **Authorise rotation**, with the re-encryption plan the entries carry. The migration is prepared and MySQL-proven. | RELEASE |
| `#120` | The exposed database dump. Unresolved security incident. | Owner-coordinated. **Engineering must not open the dump** and no UI work remediates it. | RELEASE |
| `P04-FIN-04`, `D-N40` | Need a **restored production copy**, which incident #120 forbids bringing into this container. | Stays blocked; not engineering's. | RELEASE |

---

## 7. Three questions whose answers would each discharge a tracked requirement in one sentence

Cheapest value in the package.

| ID | Question | Recommended |
|---|---|---|
| `J112` | `P03-MP-01(a)`: `hreflang` for Arabic and English, when **one URL serves both languages**. The store's language is a **cookie**, so every alternate would point at the same URL and a crawler with no cookie sees only the default. | Three of its four options **change a published public URL contract**, which is why engineering may not pick. The entry carries the recommendation; the choice is a URL-contract decision. |
| `J113` | `P03-MP-01(b)`: `robots.txt` sits at the **shared host root** across every store and the platform's own site, so `{slug}/robots.txt` is a path no crawler requests. | Either answer is one sentence. A lane is writing the recommendation into the entry now. |
| `J110`/`J111` | Whether "replay of a gateway return" covers **subscription** purchases as well as storefront orders (`J110`); and which remedy for a merchant who pays for a legacy-duration plan, gets **no expiry**, and is downgraded at next login (`J111`, `GAP-441`). | `J110`: **ratify the scope engineering has already had to assume** — the replay guard now covers the subscription rails, the Tap arm having landed 2026-12-01, so the control is applied by inference until you say so. `J111` is a live money defect with a named, bounded population; its remedy is commercial. |

---

## 8. What engineering is NOT asking

Stated so the list above is not read as larger than it is.

* **No blanket approval** of unresolved business or financial decisions is sought, and none would be
  accepted as one.
* **`J33`** (the marketplace's commercial model) is **closed** — you deferred it explicitly on
  2026-11-30, which §4.1 counts as a real disposition.
* **No claim that programming is complete.** §2 above says exactly the opposite, with the
  measurement.
* Anything already decided is closed. The transfer directive's instruction — *"Do not ask questions
  the owner has already answered"* — is why the seven `DECIDED` batches are not restated here, and
  §0 is the correction where this brief broke that rule itself.

---

## Where each entry lives

Every row above is a pointer. The full text, with the measured evidence behind each state-of-play
sentence, is in `docs/development/OWNER-DECISION-PACKAGE.md` under the same ID, and the
per-decision recommendations being written now land there and in
`docs/development/decision-recommendations/`. Where this brief and that file disagree, **that file
is authoritative and this one is stale.**
