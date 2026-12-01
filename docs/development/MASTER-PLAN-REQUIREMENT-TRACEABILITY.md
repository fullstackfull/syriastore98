# Master Plan — requirement traceability matrix

**Generated from a read-only recovery pass over every phase's authoritative sources.**

> **AUTHORITY WARNING - REVISED 2026-11-16.** The owner-approved *Master Product Plan / Decision
> Register v1.0 (2026-10-14)* was **recovered from preserved project conversations and is now
> committed** at `master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md`, with its three approved amendments
> in `...-WITH-AMENDMENTS.md` and all 181 decision IDs registered in
> `master-plan/DECISION-ID-REGISTER.md`.
>
> **Every row below was written BEFORE that recovery**, against the best derivation then available,
> and **no row's status was changed by the recovery.** Three things follow:
>
> 1. A row may now be **re-traced against REGISTER authority** - the requirement's own text. Until a
>    row is re-traced, its authority is what it says: DIRECT, DERIVED or INFERRED.
> 2. **One INFERRED reading is known to be wrong.** `PRD-001` was read as governing honest metric
>    presentation; the register defines it as *"full product editor"*. The rows citing it are
>    identified in `DECISION-ID-REGISTER.md` section 4.1. **No row may be marked VERIFIED COMPLETE
>    on INFERRED authority alone** - this is why.
> 3. **Eighteen recovered requirements are not in this matrix at all**, because their text was
>    unavailable when it was built. They are `GAP-182`...`GAP-199` in the gap register, category R,
>    all at `COVERAGE NOT ASSESSED`. **Ten of the eighteen fall in Phases 03 and 04, which are
>    already declared engineering-complete.**
>
> **Total alignment can now be certified against the RECOVERED plan.** It still cannot be certified
> against a pre-reorganization original, which the recovery document itself declines to claim to be.

## Totals

**379 requirements recovered. 193 VERIFIED COMPLETE. 186 are not.**

**Plus 20 recovered on 2026-11-16** and held in the gap register at `COVERAGE NOT ASSESSED`, so the
project-wide figure is **399 known requirements, 193 verified complete, 206 not.** *(181/189 until 2026-11-26, when `P05-24` was promoted.)* It read 368/198
until 2026-11-24, when `ADM-001` (the platform command dashboard) and `ADM-002` (Store 360°) were
found tracked nowhere and became `GAP-231`/`GAP-232`: the 2026-11-16 recovery carried twenty
never-tracked requirements, not the eighteen first counted.

These are exact counts of recovered requirements. They are measured against the recovered plan, not
against a pre-reorganization original.

> **Counts corrected 2026-11-20, and now pinned by a test.** The table below had drifted from the
> body it summarises: it read `PARTIALLY IMPLEMENTED 76` / `NOT IMPLEMENTED 47` while the rows
> themselves held 79 and 44 — three rows had been re-traced from NOT to PARTIAL without the summary
> following, so the headline understated what had been looked at. Nothing checked, which is the same
> failure as a metric citing a section that does not exist. `MasterPlanTraceabilityCountsTest` now
> asserts every status is in the controlled vocabulary and that each count equals the number of rows
> carrying it, so a status change that forgets the summary fails CI instead of ageing quietly.
> `P05-12` moving to VERIFIED COMPLETE the same day is the only *substantive* change to the figures.
>
> **2026-11-21.** `P05-15` (P5-8 Export) moves PARTIALLY IMPLEMENTED -> VERIFIED COMPLETE, so
> VERIFIED COMPLETE 171 -> 172 and PARTIALLY IMPLEMENTED 78 -> 77; the 350 total is unchanged and
> Phase 05/06 goes 2 -> 3 verified. The row's own stated next action ("give a report screen a
> caveat consumer, then the six exports have something to carry") is what was built: five of the
> six `ReportController` exports now carry a disclosure column, and the sixth was MEASURED to be
> counts-only rather than skipped. Two residuals are named in the row and are not folded into it
> -- `GAP-217` (two hintless money tiles on `_sales_stats`) and `P05-05`'s unfiltered predicates.
>
> **2026-11-22. A COUNT WENT DOWN, AND THAT IS THE DOCUMENT WORKING.** `P05-14` (P5-7 Platform /
> operator reporting) moves VERIFIED COMPLETE -> PARTIALLY IMPLEMENTED, so VERIFIED COMPLETE
> 172 -> 171 and PARTIALLY IMPLEMENTED 79 -> 80; the 350 total is unchanged and Phase 05/06 goes
> 3 -> 2 verified. The requirement says "the SAME metrics across tenants". Counted against the code,
> the operator's view carries four of the merchant screen's twelve figure groups
> (re-measured 2026-11-24; three when this note was written, before `f87bb160` shipped Repeat
> purchase); the row had read
> "the same metrics" as "built on the same metric classes" and declared no gap. Nothing regressed --
> the screen, its gate and its thirteen tests are what they were. What changed is that the trace
> finally compared the two lists. The eight missing counterparts are buildable and are the row's
> next action.
>
> **The same change found two derived figures that nothing checked.** The status table and the
> headline were repaired and every consistency test passed -- while the per-phase table below still
> credited Phase 05/06 with three verified rows, and the sentence above still said 172 of 368.
> `MasterPlanTraceabilityCountsTest` now asserts both, and that `CLAUDE.md` quotes the same figures;
> `tools/resync-traceability-summaries.py` recomputes all four from the rows.
>
> **2026-11-22, later the same day. EIGHT ROWS A MEASUREMENT CALLED *ALREADY DONE* WERE PUT TO
> REFUTATION, AND SEVEN FELL.** Eight reviewers were each given one row and told to refute it against
> the requirement's own text. Only `P05-21` survived. The deciding claims were then re-verified by
> hand before any row was rewritten. The counts move in BOTH directions, which is what an honest
> re-trace looks like: `P05-15` (Export) VERIFIED COMPLETE -> PARTIALLY IMPLEMENTED, because the
> Sales Report's own two files carry none of the sentences their screen prints and the test cited
> as proof enforced that divergence; `P05-06` (the merchant dashboard) and `P05-23` (the
> verification standard) NOT IMPLEMENTED -> PARTIALLY IMPLEMENTED, because both rows described work
> as not begun that has shipped. VERIFIED COMPLETE 171 -> 170; PARTIALLY IMPLEMENTED 80 -> 83; NOT
> IMPLEMENTED 41 -> 39; Phase 05/06 2 -> 1 verified. Where what remained was a rule rather than
> work, it went to the owner's register as `D-N35`...`D-N40`. **No row was promoted to VERIFIED
> COMPLETE.**
>
> **2026-11-25 (#204).** `P04-FIN-04` moves NOT IMPLEMENTED -> PARTIALLY IMPLEMENTED (35 / 86), and
> that is the only figure that changed. Its reconciliation SURFACE now exists -- `payments:reconcile`,
> the first reader `PlanPurchaseIntent::unreconciled()` has ever had -- while the wallet-versus-order
> axis the row is named for is still a read-only reporter that has never run against real data. The
> row says which half is which. **No row was promoted to VERIFIED COMPLETE**, and the project-wide
> 170 verified is unchanged: a surface that has never seen a live provider handshake is not a
> verified requirement.
>
> **2026-11-25 (GAP-131).** `P04-P1-06` (cart and guest checkout) moves NOT IMPLEMENTED ->
> **VERIFIED COMPLETE** (34 / 171), the first promotion since the account transfer, and Phase 04
> goes 15 -> 16 verified. It is promoted because the requirement is *this route* and the route was
> reproduced leaking at HEAD, fixed on both of its lookups, and falsified by three mutations each
> killing exactly one case -- not because the defect family is finished. The row says so explicitly:
> `product-detail-guest` is reported to disclose the same figure, and the siblings will be
> registered as their own rows.
>
> **2026-11-25 (GAP-114).** `P03-E-04` moves IMPLEMENTED - VERIFICATION INCOMPLETE ->
> **VERIFIED COMPLETE** (172 verified; that status 19 -> 18), and Phase 03 goes 10 -> 11 verified.
> Promoted because the row's gap was the VERIFICATION and the verification now exists with three
> mutations caught — not because the code changed; it needed no change. The row records what the
> measurement corrected (`plans.themes` is NOT NULL, so the unrestricted state is an empty string)
> and what it pins without fixing (a plan downgrade does not force a store off an excluded theme).
> The requirement's other two halves — storefront session behaviour and the merchant-to-store
> relationship — are still covered only indirectly, and the row says so.
>
> **2026-11-25 (the admin-API authorization batch) — NINE FAMILIES GATED AND THE COUNTS DO NOT MOVE.
> That is correct, and it is recorded here because it looks like an error.** In one batch, eight of
> the nine ungated admin-API permission families under `GAP-142` were closed (`P4-F106` order
> detail, `F108` driver assignment, `F109` five driver-credential routes, `F110` order notes,
> `F112` whole-order dumps, `F113`'s delete half, `F065` coupon writes, `F075` six tax/shipping
> writers), plus two live defects found by reviewing those fixes (`GAP-242`, a review deleter with
> **no predicate of any kind** reachable by any bearer token; `GAP-243`, the web twin of the coupon
> address read). None of that changes a single figure above, for two separate reasons, and both
> matter more than the arithmetic:
>
> 1. **These are FINDINGS, not requirements.** `P4-F1xx`/`P3-F1xx` are finding labels from the phase
>    findings documents, not Decision IDs from the 181-id register. Only a recovered *requirement*
>    changes the 370 (that is what took it 368 -> 370 on 2026-11-24). A fixed finding changes a gap
>    row.
> 2. **The requirement they sit under is still PARTIALLY IMPLEMENTED.** `GAP-142` maps to
>    `P04-P7-01`, and **two half-rows remain open** — `F113`'s read half (`CustomerList`,
>    `searchCustomerByName`, `getCustomerOrdersApi`, which serves a full delivery address) and
>    `F111` (`searchProductsByName`, which serves `products.cost_price`). Eight of nine is not nine.
>    Promoting `P04-P7-01` now would be exactly the silent scope reduction this document exists to
>    prevent.
>
> **A correction belonging to this entry.** The first draft of the `GAP-142` row credited five
> closures and missed three, because three implementation agents worked the same two controllers
> concurrently and the row was reconciled from their summary reports rather than from the code. It
> was corrected by grepping every named handler for a gate limb before publishing. The lesson is
> narrower than "check the code": **a batch of concurrent agents produces a reconciliation hazard
> that a sequential one does not**, because no single report describes the tree. Two line numbers in
> the original row had also drifted by ~500 lines (`assignOrder` `:10288` -> `:10791`), so a
> line-number lookup would have missed the handler that a name grep found.
>
> **2026-11-26. TWENTY-EIGHT RECOVERED DECISION IDS HAD NO ROW IN THIS DOCUMENT, SO EVERY COUNT
> OVER IT EXCLUDED THEM.** The total goes **354 -> 379** and the project-wide figure **374 -> 399**,
> and **not one of the 25 new rows is VERIFIED COMPLETE**, so that figure stays at 182 and the
> "are not" side carries the whole increase (172 -> 197; 192 -> 217 project-wide). The distribution
> moves PARTIALLY IMPLEMENTED 105 -> 120, IMPLEMENTED - VERIFICATION INCOMPLETE 18 -> 26, NOT
> IMPLEMENTED 9 -> 10 and OWNER DECISION REQUIRED 12 -> 13; per phase, 03 goes 36 -> 38, 04 goes
> 47 -> 48 and 05/06 goes 35 -> 57. All four summaries were recomputed from the rows with
> `docs/development/tools/resync-traceability-summaries.py --write` rather than by hand.
>
> **The measure of how blind the document was: a case-insensitive search for `kyc` returned ZERO
> occurrences while `KYC-001`...`KYC-003` were built, migrated and tested.** `SAAS-`, `MARKET-`,
> `SUPPORT-` and `CHAN-` each returned zero as well; `ADM-001`/`ADM-002` appeared only in the
> narrative above, describing `GAP-231`/`GAP-232`, never as rows. The six decision families were
> measured against the **recovered** `master-plan/DECISION-ID-REGISTER.md` texts on 2026-11-26 and
> the findings were committed to `MASTER-PLAN-GAP-REGISTER.md` (`GAP-348`...`GAP-361`, plus
> amendments to `GAP-176`/`191`/`194`/`196`/`197`/`231`/`232`/`312`) and to
> `OWNER-DECISION-PACKAGE.md` §K (`J27`...`J38`) -- **in those two documents and not in this one**,
> which is exactly the shape of the disagreement `GapRegisterAndTraceabilityAgreeTest` was added to
> catch four days earlier. That gate compares statuses for ids BOTH documents carry; it cannot see
> an id this document never names, and all 28 were of that kind.
>
> **WHY NO ROW WAS PROMOTED, stated once because it decides 25 statuses.** The register declares
> ADM, SAAS, KYC, MARKET and SUPPORT **COUNT-MATCHED**: the plan writes each family as an
> unnumbered bullet list under a declared range, the Nth bullet is read as the Nth id, and *the
> source never says so* -- so its own rule is that **no matrix row may be marked VERIFIED COMPLETE
> on that pairing alone**. Eight rows are nonetheless `IMPLEMENTED - VERIFICATION INCOMPLETE`
> rather than `PARTIALLY IMPLEMENTED`, because for those the missing thing really is the
> verification and each row names it: three named mutation survivors (`MARKET-004`), an execution
> proof taken on SQLite where MySQL is the schema that matters (`SAAS-003`, `SAAS-006`), an
> unenumerated entry-point set (`SAAS-005`), a separation never exercised because the feature is
> inert (`KYC-003`), an unrun contrast harness (`ADM-002`), an unmeasured reinstall path
> (`MARKET-005`), and a review verdict with no owner acceptance behind it (`SUPPORT-003`).
>
> **CUST and CHAN are FAMILY-LEVEL ONLY and are not written as though they were not.** The plan
> cites `CUST-001`...`CUST-008` against a nine-bullet section and `CHAN-001`...`CHAN-004` against a
> five-bullet one, so no per-id pairing is derivable. `CUST-003` and `CUST-005` get rows because the
> gap register, §K and `docs/development/phase-6/` already use those labels for bullets 3 and 5 and
> the findings need somewhere to land -- but each row says in its `Source` field that **the label is
> this project's convention and not the plan's statement**, and quotes the bullet verbatim rather
> than paraphrasing a per-id requirement into existence. `CHAN` gets **one** section for four ids,
> because the register's only row for it (`GAP-189`) names the whole range and records no per-id
> finding; splitting it would assert four requirement statements the plan does not make.
>
> **Two register claims were re-measured rather than restated, and they disagree.** `GAP-231` lists
> two open sub-findings against the operator dashboard. *Popular Plan reads every `plan_orders` row
> into PHP* is **false at this commit** -- `Plan::most_purchese_plan()` is a single grouped
> aggregate with `limit(1)->toBase()`, and the coupon ranking beside it was given the same
> treatment. *Three cards carry no `payment_status` predicate* **holds for the two that were
> checked** -- `PlanOrder::total_orders()` is `return PlanOrder::count();` and `most_purchese_plan()`
> counts every row whatever its payment state. A third was not identified and the register's number
> is not restated here as this document's own. **That is the register's lesson about itself working
> as intended:** a row can outlive the defect it records, and the only figures this entry states as
> measured are the ones re-run in the pass that wrote it.

| status | count |
|---|---|
| VERIFIED COMPLETE | **193** |
| PARTIALLY IMPLEMENTED | **114** |
| NOT IMPLEMENTED | **7** |
| IMPLEMENTED - VERIFICATION INCOMPLETE | **25** |
| OWNER-APPROVED DEFERRED | **18** |
| OWNER DECISION REQUIRED | **11** |
| EXTERNALLY BLOCKED | **9** |
| ACCEPTED OUT OF SCOPE | **2** |

### The two denominators are both correct, and the published five-figure list is not a partition

**Reconciled 2026-11-30, on the owner's instruction to settle the 399-vs-379 figures.** There is no
discrepancy to settle. They are two different denominators, both stated above and both already
asserted by `MasterPlanTraceabilityCountsTest`:

- **379** is the number of requirement rows in THIS matrix. It is the sum of the status table
  immediately above, which `test_the_summary_table_agrees_with_the_rows_it_summarises` checks
  against the rows themselves, status by status, in both directions.
- **399** adds the **20** requirements recovered on 2026-11-16 that have **no row here at all** —
  they are held in `MASTER-PLAN-GAP-REGISTER.md` at `COVERAGE NOT ASSESSED`. Asserted by
  `test_the_project_wide_sentence_agrees_with_the_headline`.

Neither figure was ever wrong. What makes them look contradictory is that a reader meets 399 in one
sentence and 379 in the one above it.

**WHAT IS GENUINELY WORTH CORRECTING IS THE FIVE-FIGURE LIST ITSELF, which sums to 338, not 399.**
As published it reads *399 known requirements, 183 verified complete, 120 partially implemented, 9
not implemented, 26 with incomplete verification*. Those last four are **four of the eight statuses
in the controlled vocabulary**, so the list is a selection, not a partition, and the 61 it omits are
the ones a reader would assume are accounted for:

| not in the published list | count | why it matters |
|---|---|---|
| `OWNER-APPROVED DEFERRED` | **18** | settled by an owner decision; no engineering is owed |
| `OWNER DECISION REQUIRED` | **11** | **blocked on the owner, not on engineering** |
| `EXTERNALLY BLOCKED` | **9** | needs a credential, a replica or a provider this environment has no authorised route to |
| `ACCEPTED OUT OF SCOPE` | **2** | named in a scope decision |
| recovered, never tracked here | **20** | `COVERAGE NOT ASSESSED` in the gap register |

339 + 40 + 20 = 399, against the table's CURRENT counts rather than the published ones (it read `338 + 41 + 20` until 2026-11-30, when `P2.5-K-04` moved from `OWNER DECISION REQUIRED` to `VERIFIED COMPLETE` on the owner decision of that date — one figure out of the four omitted statuses and one into the published subset, which is why the sum is unchanged while two of its terms moved). The `OWNER DECISION REQUIRED` rows are the operative finding: read against the
published list they look like part of the 120 partial, and they are not — nothing engineering does
moves them. **There were thirteen when this block was written; `MARKET-003` became the twelfth the
same day**, by being answered *"Defer it explicitly"* rather than by anything being built, which is
the only way that column goes down. The count is not restated in prose here on purpose — the table
above is the one the ratchet checks. **And `PARTIALLY IMPLEMENTED` passed back THROUGH the published
120 on its way to 118** — briefly equal to the figure it had drifted from, by a different route,
which is the sharpest form of the lesson this block exists for.

**AND FOUR OF THE FIVE ARE STALE, WHILE THEIR SUM IS NOT — which is the trap in quoting a
selection.** The 2026-11-30 re-trace moved every one of them except the denominator, in the
direction of MORE delivered, not less:

| published | now | what moved it |
|---|---|---|
| `VERIFIED COMPLETE` 183 | **193** | `P01-E3` and `P01-F4`, both closed by measurement rather than by new code — see below; `SAAS-004`, closed by an owner decision; `P03-D-05` and `P03-D-06`; then `P03-B-02`, `P03-E-01` and `P03-E-03` |
| `PARTIALLY IMPLEMENTED` 120 | **114** | **it went 120 → 121 → 120 → 118 → 115, which is the trap in one figure:** `SUPPORT-002` and `P05-11` arrived from `NOT IMPLEMENTED`; `P01-E3`, `SAAS-004`, `P03-D-05` and `P03-D-06` left for `VERIFIED COMPLETE`. It was briefly EQUAL to the published figure by a different route, which is not the same as unchanged |
| `NOT IMPLEMENTED` 9 | **7** | `SUPPORT-002` and `P05-11`, whose rows understated what ships |
| `IMPLEMENTED - VERIFICATION INCOMPLETE` 26 | **25** | `P01-F4` |
| `399` known | **399** | unchanged |

Their sum is **338 before and after**, because the movements cancel. A reader checking the published
list's arithmetic would have found it still adds up and concluded nothing had changed. That is why
the ratchet keyed on this block asserts each figure against the table separately rather than
checking the total — **and `PARTIALLY IMPLEMENTED` has since gone 120 → 121 → 120, arriving back at
the published figure by a different route, which is the same lesson a second time: a figure equal to
its old self is not a figure that did not move.**

`P01-E3` and `P01-F4` are worth naming because **neither was closed by writing anything**. Both
next-actions asked for work that already existed: E3 asked for a MySQL last-unit-oversell script that
has been on disk and in the roster for some time, and F4 repeated that same request plus a runner
pass. The roster run on `3fa8b59ed` found the script reporting 22 checks, 0 failures. Two rows had
been understating delivery because nothing re-read their gap statements — the seventh and eighth
instances of that inversion in this document, and both in the same direction as `SUPPORT-002`'s.

The arithmetic above is not restated anywhere else, and the relationship — published subset, plus
the four omitted statuses, plus the untracked twenty, equals the known total — is asserted by
`MasterPlanTraceabilityCountsTest::test_the_published_five_figure_list_is_a_subset_and_says_so`, so
it cannot drift silently the way a prose figure does.

| phase | recovered | verified complete | not complete |
|---|---|---|---|
| 01 Foundation — architecture, security, tenant isolation, pe | 70 | 20 | **50** |
| 02 Merchant Experience | 114 | 100 | **14** |
| 2.5 Premium Merchant Experience | 52 | 30 | **22** |
| 03 Storefront, Themes, Official Website and Documentation (M | 38 | 20 | **18** |
| 04 Commerce (P4-0 .. P4-9) | 48 | 19 | **29** |
| 05 Marketing & Analytics AND 06 SaaS & Premium Super Admin | 57 | 4 | **53** |

---


## Phase 01 Foundation — architecture, security, tenant isolation, permissions, database integrity, API compatibility, CI, design-system foundations, release prerequisites

### `P01-A1` — A. Task completion

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Every task in the ledger is `DONE`, or `BLOCKED` with a named owner decision" — shown by "`phase-01-tasks.json` + the GitHub milestone agree, with no task left `IN_PROGRESS`"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §A, row A1`
- **Owner decisions:** None found authorising the PARTIAL status or waiving A1. HANDOFF §13a records it as disclosed, not approved.
- **Expected behaviour:** Every one of the 109 ledger rows reads DONE, or BLOCKED with a named owner decision; the GitHub milestone matches; nothing is IN_PROGRESS.
- **Actual behaviour:** I ran `python3 docs/development/phase-1/tools/ledger-tool.py counts`: DONE 82 · PARTIAL 4 · BLOCKED 21 · BACKLOG 2 = 109, owner-decision 26. Six rows (4 PARTIAL + 2 BACKLOG) are neither DONE nor BLOCKED. Two of the 21 BLOCKED rows carry `owner_decision: false` (P1-PLT-02, P1-OWN-01) — they are blocked on an environment observation, not a named owner decision. PARTIAL is disclosed in HANDOFF-CURRENT.md §13a as "a seventh status value, introduced during execution and NOT owner-authorised". The GitHub-milestone half I could not check from this container.
- **Implementation:** docs/development/phase-1/phase-01-tasks.json
- **Evidence:** ledger-tool.py counts, executed in this pass; docs/development/phase-1/phase-01-tasks.json
- **Gap:** 6 rows are in statuses the criterion does not admit, one of which (PARTIAL) was never owner-authorised; 2 BLOCKED rows name no owner decision; milestone agreement unverified.
- **Responsible:** Phase 01 closure owner + repository owner
- **Next action:** Either obtain an owner decision admitting PARTIAL/BACKLOG as closing states for those 6 rows, or resolve each to DONE/BLOCKED-with-named-decision; reconcile with the GitHub milestone.

### `P01-A2` — A. Task completion

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "No task is `DONE` on a commit alone" — "each `DONE` row carries acceptance evidence: commit sha, test names, measured numbers"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §A, row A2`
- **Expected behaviour:** Every DONE row's evidence field names a commit, the tests and the measured numbers.
- **Actual behaviour:** Measured in this pass over phase-01-tasks.json: 0 of 109 rows has an empty `evidence` field, 0 DONE rows have empty evidence, and 0 rows lack an issue number. Rows I read (P1-PLT-02, P1-INV-03, P1-PAY-03) carry commit shas, test names and measured numbers. The earlier audit recorded a qualification I did not re-check: for P1-INV-11 and P1-ORD-12 the mutation counts appear only in commit messages, with no on-disk record.
- **Implementation:** docs/development/phase-1/phase-01-tasks.json
- **Evidence:** Programmatic check over docs/development/phase-1/phase-01-tasks.json in this pass (0 empty evidence fields, 0 missing issue numbers)
- **Gap:** Two rows' measured numbers may live only in commit messages (carried over from the earlier audit; not re-checked here).
- **Responsible:** Phase 01
- **Next action:** Optionally move P1-INV-11 and P1-ORD-12's mutation counts on-disk, following the pattern in docs/security/P1-INV-14-MODULE-ORDER-MUTATION-VERIFICATION.md.

### `P01-A3` — A. Task completion

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Every corrective task is linked to the work it corrects" — shown by "ledger `queue_refs` and the issue cross-links"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §A, row A3`
- **Expected behaviour:** Each corrective ledger row carries queue_refs pointing at the S-row it closes, and the issue cross-link.
- **Actual behaviour:** Measured in this pass: 11 of 109 rows carry no `queue_refs` — P1-INV-21, P1-INV-22, P1-INV-23, P1-INV-24, P1-INV-25, P1-ORD-15, P1-SEC-07, P1-SEC-33, P1-SEC-34, P1-SEC-35, P1-TST-01. The earlier Final Decision Report found 8; the number has grown to 11, so this has drifted further since it was first marked FAIL. All 109 rows carry issue numbers, so the issue half holds.
- **Implementation:** docs/development/phase-1/phase-01-tasks.json
- **Evidence:** Programmatic check over docs/development/phase-1/phase-01-tasks.json in this pass
- **Gap:** 11 rows have no queue_refs; the Final Decision Report called this "cheap to fix" and it was not fixed before closure.
- **Responsible:** Phase 01
- **Next action:** Add queue_refs to the 11 named rows, or record for each that it corrects no queue row.

### `P01-B1` — B. Security and identity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "No storefront or admin handler derives its subject, store, price or quantity from caller input unchecked" — shown by "the security suites, each control removal-checked"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §B, row B1`
- **Owner decisions:** None closing these. The AddCustomer row cites the owner instruction "No silent payment behavior or authentication policy changes" as the reason it is not fixed — that is a constraint on how to fix it, not an approval to leave it.
- **Expected behaviour:** On every reachable handler, the subject/store/price/quantity is derived from the authenticated principal or the server's own state, never from unchecked request input.
- **Actual behaviour:** The named Phase 01 exception is closed: `AccountProfileController::edit_address_form` (:1749) now resolves through `ownedAddress()` (:1773), and 6 address sites route through that one predicate. But the criterion is universal and the work queue still carries open rows of exactly this shape: `POST api/admin/AddCustomer` has no permission check and no operator limb — state recorded as "MEASURED, PINNED, NOT FIXED — awaiting an owner decision", with a staff member holding no permissions measured getting 201 and a chosen password; and an S3 row where the order-status webhook fires the CALLER's store's URL with the ORDER's data.
- **Implementation:** app/Http/Controllers/AccountProfileController.php (ownedAddress); app/Http/Controllers/Api/DashboardController.php::addCustomer() is the unfixed site
- **Evidence:** tests/Feature/Security/ (274 files); tests/Feature/Security/AdminApiCustomerCreatePermissionTest.php pins the AddCustomer behaviour AS IT IS, not as it should be
- **Gap:** AddCustomer permission gate unfixed (owner decision pending because it would make a shipped Flutter endpoint start refusing); the order-status webhook store-selection leak unfixed.
- **Responsible:** Owner decision + engineering
- **Next action:** Obtain the owner decision on the AddCustomer gate (403, operator-first), then fix; fix the webhook sink selection to the order's store.

### `P01-B2` — B. Security and identity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Cross-tenant reads and writes are refused on every reachable path found in Phase 01" — shown by "`tests/Feature/Tenancy` + `tests/Feature/Security`, and the S-row table in the queue"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §B, row B2`
- **Owner decisions:** The P1-INV-16 ledger row records that adding Product to scoped_models "is needed IF the vehicle chosen is..." — i.e. it is an open owner-facing choice, not an approved deferral.
- **Expected behaviour:** Every cross-tenant read or write path discovered in Phase 01 is refused, with a driven negative test per path.
- **Actual behaviour:** The three exceptions the Final Decision Report named are closed in the ledger (P1-SEC-12, P1-SEC-28, P1-INV-03 all DONE). But the structural cause is still open and CLAUDE.md states it as current: `App\Models\Product` is absent from `config/tenancy.php`'s `scoped_models` — I confirmed the list by reading lines 141-400 (Menu, SupportTicket, SupportConversion, FlashSaleCondition, ThemeCustomizeOrder, NotifyUser, OrderRefund, OrderNote, Customer, Cart, DeliveryBoy) — so `Product::find($id)` still adds no predicate for any principal. The work queue's S3 webhook row is an open operator-reachable cross-store disclosure.
- **Implementation:** config/tenancy.php (Product deliberately absent, reasons documented in the file)
- **Evidence:** tests/Feature/Tenancy/ (26 files), tests/Feature/Security/ (274 files)
- **Gap:** Product is unscoped platform-wide; the Final Decision Report's §F.2 proposed adding it to scoped_models as "one change that closes a whole class" and that was not done. One operator-reachable cross-store webhook disclosure remains.
- **Responsible:** Owner decision + engineering
- **Next action:** Decide whether Product joins scoped_models (broad behavioural change) or whether per-handler predicates remain the control, and record it; close the webhook sink row.

### `P01-B3` — B. Security and identity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Merchant, customer and driver token boundaries hold under the `custom.auth` guard-class trap" — shown by "a driven test per boundary, with a merchant and a driver token — not only a customer token"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §B, row B3`
- **Expected behaviour:** For each boundary, a test drives a merchant token and a driver token (not only a customer token) and asserts refusal.
- **Actual behaviour:** tests/Feature/Security/ResidualSafetyCorrectionsTest.php exists; the Final Decision Report records `::test_neither_a_merchant_nor_a_driver_token_can_enrol_a_user` driving a merchant and a driver token and asserting zero rows written, run green in that session's Security suite, plus AuctionBidForgeryTest acting as the deliveryboy guard directly. I confirmed the file exists; I did not re-run it in this pass.
- **Implementation:** app/Http/Middleware/CustomAuth.php; ApiController::resolveStoreCustomer()
- **Evidence:** tests/Feature/Security/ResidualSafetyCorrectionsTest.php; recorded green run in docs/development/phase-1/PHASE-01-FINAL-DECISION-REPORT.md §I row B3
- **Gap:** Proven per endpoint, not per journey step — that shortfall is tracked separately as G3.
- **Responsible:** Phase 01
- **Next action:** None for B3 itself; see G3.

### `P01-B4` — B. Security and identity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Role and permission escalation is refused, including the finance-permission denylist gap" — shown by "`P1-SEC-02`'s negative tests"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §B, row B4`
- **Expected behaviour:** Role/permission escalation (including the RoleController users.type rewrite and the six unseeded finance permission names) is refused, proven by negative tests.
- **Actual behaviour:** P1-SEC-02 is DONE in the ledger with evidence; the Final Decision Report marks B4 PASS with FinancePermission's operator-first ordering as the recorded fix. Not re-driven in this pass.
- **Implementation:** Not re-read in this pass
- **Evidence:** P1-SEC-02 ledger row evidence; the Security suite recorded green in PHASE-01-FINAL-DECISION-REPORT.md §I row B4
- **Responsible:** Phase 01
- **Next action:** None.

### `P01-B5` — B. Security and identity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Session hygiene: logout symmetry, regeneration, `same_site`, CSRF path-matching, MFA ordering" — shown by "`P1-SEC-01`'s tests in both locales"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §B, row B5`
- **Owner decisions:** D-01 — SESSION_SAME_SITE stays at its current value (docs/development/phase-1/15-DEFERRED-OWNER-DECISIONS.md §D-01).
- **Expected behaviour:** All five session-hygiene properties hold, with tests in Arabic and English.
- **Actual behaviour:** P1-SEC-01 is DONE; docs/security/P01-SESSION-HYGIENE.md exists. The Final Decision Report marks B5 PASS but states plainly that it "rests on the suite rather than on a targeted run" and that the locale-specific cases were not singled out. Owner decision D-01 keeps SESSION_SAME_SITE at its current value.
- **Implementation:** Not re-read in this pass
- **Evidence:** P1-SEC-01 ledger row; docs/security/P01-SESSION-HYGIENE.md
- **Gap:** The both-locales limb was never singled out in a targeted run — the report says so at the row.
- **Responsible:** Phase 01
- **Next action:** If locale coverage matters for acceptance, run the P1-SEC-01 tests in both locales and record the output.

### `P01-B6` — B. Security and identity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Every remaining security row is either closed with evidence or recorded as an owner decision" — shown by "`docs/security/P01-SECURITY-WORK-QUEUE.md`, S1…S37"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §B, row B6`
- **Owner decisions:** None closing the S1/S2/S3 rows at the head of the queue.
- **Expected behaviour:** No security row sits in neither state; every one is closed with evidence or recorded as an owner decision.
- **Actual behaviour:** The P1-SEC-22 failure the Final Decision Report named is DONE in the ledger. The queue itself has since grown rows that are neither closed nor owner-decided at the time of writing: the S2 AddCustomer row's own text says CLAUDE.md sends readers to this queue and "this one was escalated to the owner in a report and a findings document without a row in the queue — so the one place a reader is told to look did not have it"; the S3 webhook row was "recorded here rather than repaired"; the S1 BackupRestore row opens on an owner action that has not been taken.
- **Evidence:** docs/security/P01-SECURITY-WORK-QUEUE.md
- **Gap:** Open rows exist that are recorded but not decided; the queue has demonstrably lagged behind escalations at least once.
- **Responsible:** Owner decision + engineering
- **Next action:** Walk the queue head-to-tail and give every open row either closure evidence or a dated owner decision.

### `P01-C1` — C. Orders, checkout and monetary integrity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "One server-authoritative total per order writer; no posted money field reaches a persisted total" — shown by "the survey test pattern, failing when a writer bypasses the seam"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §C, row C1`
- **Owner decisions:** None approving the deferral. The ledger classifies it as "a release-scale decision", i.e. a decision not yet taken — not an approved one.
- **Expected behaviour:** Every order writer derives its total through one seam; a writer that bypasses it fails a survey test.
- **Actual behaviour:** Measured in this pass from tests/Feature/Commerce/OrderTotalReconcilerCoverageTest.php: COVERED = 3 files (PaymentService.php, PaymentController.php, Api/ApiController.php); DECLARED_UNCOVERED holds the rest of the 16 writers. The ledger row P1-ORD-02 criterion 1 reads "OPEN and NOT STARTED. This is the cutover". The 3 that do reconcile do so WARN-ONLY — promoting `warnIfInconsistent()` to `assertConsistent()` refuses orders and is recorded as a release decision. The posted-money-field limb IS closed (criterion 2, commits a2a5b9ca and 13bec7d3).
- **Implementation:** app/Services/OrderTotalReconciler.php (13,341 bytes)
- **Evidence:** tests/Feature/Commerce/OrderTotalReconcilerCoverageTest.php — asserts the covered/uncovered partition in both directions
- **Gap:** 13 of 16 writers do not reconcile; the 3 that do are warn-only; no single derivation seam exists.
- **Responsible:** Owner decision + engineering (carried into Phase 02 per HANDOFF §13c)
- **Next action:** Owner decision on unifying the derivation seam and on promoting warn-only reconciliation to refusal, then the cutover.

### `P01-C2` — C. Orders, checkout and monetary integrity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "A coupon that is printed is a coupon that is charged" — shown by "`P1-ORD-01`'s positive tests per coupon type"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §C, row C2`
- **Owner decisions:** The owner directed "defer the redesign, defer no confirmed integrity defect; document the deferral and its safety evidence" (PHASE-01-OWNER-EXECUTION-REPORT.md §A.1 item 6). That approves deferring the REDESIGN only — the 12 unestablished writers are not a documented safety claim.
- **Expected behaviour:** On every writer that prints a coupon, the charged total is reduced by that coupon, for each coupon type.
- **Actual behaviour:** P1-ORD-01 is PARTIAL: 5 of 7 criteria closed, and only for the storefront writer `api/{slug}/place-order`. The row states criteria 1 and 4 are "NOT ESTABLISHED for the other 12 writers that persist coupon_price — the subtraction is written three different ways and no source scan can settle it", and explicitly withdraws an earlier "criterion 4 CLOSED" claim as an overstatement. An unauthorized discount of unbounded size (10% coupon yielding 100,000.00 off a 200.00 basket) was fixed on that one writer.
- **Implementation:** Storefront writer api/{slug}/place-order; app/Models/Cart.php, app/Models/Utility.php
- **Evidence:** tests/Feature/Commerce/OrderTotalCouponTest; docs/security/P01-ORD-01-COUPON-POLICY-DEFERRAL.md
- **Gap:** 12 other coupon_price writers unestablished in either direction; blocked behind C1.
- **Responsible:** Owner decision (C1) + engineering
- **Next action:** Establish, writer by writer, whether the printed coupon is the charged coupon; close C1 first.

### `P01-C3` — C. Orders, checkout and monetary integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Invalid quantities are refused at both ends — non-positive **and** above the sanity ceiling" — shown by "the three cash-on-delivery writers plus the gateway returns"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §C, row C3`
- **Expected behaviour:** Non-positive, fractional, non-numeric and above-ceiling line quantities are refused on the three COD writers and on the gateway returns.
- **Actual behaviour:** Closed, but by later-phase work, not by Phase 01. `GuardsGatewayReturn::MAX_SANE_LINE_QUANTITY = 1000000` and the shared `basketHasUnusableQuantity()` helper are now wired at 6+ sites: PaymentService.php:2538, AuthorizeNetPaymnetController.php:433 and :672, Api/ApiController.php:3655 and :9237, PaymentController.php:3549 and :5000. The in-code comment records what was open at Phase 01 close: "qty 2147483647 on a 50-unit product: products.product_stock 50 -> -2147483597, order written, product_price = final_price = 21474836470.0, status 'Paid' ... still open on the three writers that take cash on delivery. GuardsGatewayReturn::MAX_SANE_LINE_QUANTITY existed and was wired into none of them."
- **Implementation:** app/Http/Controllers/Concerns/GuardsGatewayReturn.php:110,687; 6 call sites listed above
- **Evidence:** tests/Support/Security/bin/verify-cart-quantity-guard-on-mysql.php (P01-SEC-14 E5, real MySQL); the measured exploit figures recorded at ApiController.php:3640-3652
- **Responsible:** Closed in Phase 04; Phase 01 ledger not updated
- **Next action:** None. Record in the Phase 01 ledger that C3 was closed by Phase 04 (F276 / P01-COMMERCE-SEC-01), so the Phase 01 acceptance matrix stops reading PARTIAL.

### `P01-C4` — C. Orders, checkout and monetary integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "No partial write: a refused basket leaves no order, no stock movement and no orphan decrement" — shown by "the orphan-decrement test, with fixture order stated"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §C, row C4`
- **Expected behaviour:** A refused basket leaves no order row, no stock movement and no orphan decrement.
- **Actual behaviour:** OrderWriteTransactionTest, CheckoutCartPreservationTest and CheckoutPreflightStockTest are recorded on disk and inside a green Commerce run (443 passed / 7 skipped). The Final Decision Report marks C4 PASS but states the orphan-decrement fixture was not re-driven individually, so it rests on the suite. tests/Feature/Commerce/ holds 76 files including GatewayCancelReturnWritesNoOrderTest.php and PreTransactionStockGiveBackTest.php.
- **Implementation:** Not re-read in this pass
- **Evidence:** tests/Feature/Commerce/ (76 files) incl. GatewayCancelReturnWritesNoOrderTest.php; tests/Feature/Security/PreTransactionStockGiveBackTest.php
- **Gap:** The criterion's "with fixture order stated" was not singled out.
- **Responsible:** Phase 01
- **Next action:** None.

### `P01-C5` — C. Orders, checkout and monetary integrity

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Returns and refunds restore exactly what the order took, and only for the owning store" — shown by "`P1-INV-02`, `P1-INV-05`"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §C, row C5`
- **Expected behaviour:** A return or refund restores exactly the units the order took — product, variant and per-line — and only within the owning store.
- **Actual behaviour:** The Final Decision Report marked C5 FAIL on `OrderRefundController::restorationPlan()` placing an entry on any line of the same product with no bound when no counted line fits. P1-ORD-14 (#83) and P1-INV-05 (#31) are both DONE in the final ledger; the closeout records #31 closed by `ReturnRestoresExactlyWhatWasTakenTest`, which "drives the real decrement then the real /order-return and asserts net zero for product, variant and per-line. 4 mutants, all bite." I confirmed tests/Feature/Security/ReturnRestoresExactlyWhatWasTakenTest.php exists, plus RefundStockIdempotencyTest, ReturnApprovalStockTest, SecondReturnTotalTest and RefundIntegrityTest in tests/Feature/Commerce/. I did not re-read restorationPlan() in this pass.
- **Implementation:** app/Http/Controllers/OrderRefundController.php (not re-read here)
- **Evidence:** tests/Feature/Security/ReturnRestoresExactlyWhatWasTakenTest.php; tests/Feature/Commerce/{RefundStockIdempotencyTest,ReturnApprovalStockTest,SecondReturnTotalTest,RefundIntegrityTest}.php
- **Gap:** I found no artefact that re-states the C5 criterion as met after P1-ORD-14 closed; the only full A–H assessment on disk still reads FAIL at this row.
- **Responsible:** Phase 01 closure owner
- **Next action:** Re-assess C5 against the closed P1-ORD-14/P1-INV-05 evidence and record the verdict, so the acceptance matrix is not left stale at FAIL.

### `P01-D1` — D. Payments and financial integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Payment state transitions are derived, never asserted from a browser return" — shown by "`PaymentVerificationService` is the only writer of `Paid`, and each unverified write is logged"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §D, row D1`
- **Owner decisions:** D2 (2026-10-22) — "a return URL, redirect or client flag proves nothing"; D-05 payment verification posture.
- **Expected behaviour:** No browser return can assert a payment state; PaymentVerificationService derives it and is the only writer of Paid; unverified writes are logged.
- **Actual behaviour:** app/Services/PaymentVerificationService.php exists. The ledger records the no-record rule at :294-304 sitting ABOVE the ENFORCED_PAYMENT_TYPES test at :324, so the Pending default governs all 52 payment types. PaymentStatusDerivationTest, PaymentStatusNormalizationTest and GatewayReturnTrustBoundaryTest are recorded green. Scope limit stated at the row: derived is not verified-against-the-provider — that is D4.
- **Implementation:** app/Services/PaymentVerificationService.php
- **Evidence:** tests/Feature/Commerce/GatewayReturnTrustBoundaryTest.php; PaymentStatusDerivationTest; recorded green run in PHASE-01-FINAL-DECISION-REPORT.md §I row D1
- **Responsible:** Phase 01
- **Next action:** None.

### `P01-D2` — D. Payments and financial integrity

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Replay of a gateway return cannot produce a second order or a second charge" — shown by "`P1-PAY-02`"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §D, row D2`
- **Owner decisions:** D2 requires "replay/duplicate protection" (15-DEFERRED-OWNER-DECISIONS.md, D1…D18 table).
- **Expected behaviour:** Replaying any gateway return produces no second order and no second charge, on every writer.
- **Actual behaviour:** The Final Decision Report marked D2 FAIL — "No idempotency key exists anywhere" — with PaymeraCallbackIdempotencyTest the single exception. P1-PAY-02 was then "promoted from BACKLOG and closed" in PHASE-01-CLOSURE-EXECUTION.md §7a and is DONE in the final ledger. app/Services/GatewayReference.php (333 lines) exists and tests/Support/Security/bin/verify-gateway-reference-idempotency-on-mysql.php and verify-gateway-return-claim-on-mysql.php exist. I did not read the closure evidence line by line or re-run anything.
- **Implementation:** app/Services/GatewayReference.php
- **Evidence:** tests/Support/Security/bin/verify-gateway-reference-idempotency-on-mysql.php; verify-gateway-return-claim-on-mysql.php; PaymeraCallbackIdempotencyTest
- **Gap:** I did not establish in this pass that the idempotency claim covers all 16 order writers rather than the gateway-return family; the only full A–H assessment on disk still reads FAIL here.
- **Responsible:** Phase 01 closure owner
- **Next action:** Re-assess D2 against the P1-PAY-02 closure evidence, naming the writers covered, and record the verdict.

### `P01-D3` — D. Payments and financial integrity

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** "COD settlement timing is explicit and owner-approved" — shown by "`P1-PAY-04`"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §D, row D3`
- **Owner decisions:** D-06 (APPROVED 2026-10-22) and D1 of the final set; D-15 gates creating cod_collection_events. Cited from docs/development/phase-1/15-DEFERRED-OWNER-DECISIONS.md.
- **Expected behaviour:** COD settlement timing is decided by the owner, recorded, and the shipped state machine implements it.
- **Actual behaviour:** Decided: D-06 (2026-10-22, APPROVED) settled COD timing, and D1 in the final set rejects the trigger the shipped machine uses — "a merchant marking their own order delivered" — requiring that "the actual collector and verified collection event are recorded" and "no wallet credit for creation or for 'Delivered'". P1-PAY-04 (#26) is DONE in the final ledger, and `CodStateMachineTest::test_gate_f_cannot_be_released_while_marked_delivered_is_the_settlement_trigger` goes red if GATE F is promoted before the trigger question is answered. tests/Unit/Database/CodCollectionEventsStillAbsentTest.php exists and `cod_collection_events` was deliberately NOT created.
- **Implementation:** app/Services/CodCollectionService.php; cod_collection_events deliberately absent by D-15
- **Evidence:** CodStateMachineTest (ratchet); tests/Unit/Database/CodCollectionEventsStillAbsentTest.php
- **Gap:** The real collection event still cannot be recorded — the table does not exist by decision — so COD settlement remains tied to a trigger D1 rejects, held safe only because the wallet credit path is inert.
- **Responsible:** Owner (D-15 prerequisites) + engineering
- **Next action:** When GATE F is released, create cod_collection_events and move settlement onto a recorded collection event; until then the ratchet must stay.

### `P01-D4` — D. Payments and financial integrity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Gateway callback authenticity is enforced for every gateway the owner elects to enforce" — shown by "`P1-PAY-03`, per-gateway fixtures"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §D, row D4`
- **Owner decisions:** D2 (2026-10-22) sets the policy — an unverifiable gateway stays Pending and writes no paid ledger entry — and requires the owner to "surface gateways that must be disabled". That policy limb is met; the per-gateway enrolment is not an approved deferral.
- **Expected behaviour:** For each gateway the owner elects, the callback is verified server-side against the provider — ownership, reference, amount, currency and status.
- **Actual behaviour:** P1-PAY-03 is BLOCKED. Its own acceptance text: criterion 1 "NOT MET as literally written. Three of 52 types are provider-verified (paymera, khalti, nmi). The rest resolve to Pending". Criterion 2 (Khalti's amount binding) was recorded NOT MET and "unblocked engineering, not credentials" — and it has since been fixed: KhaltiPaymnetController.php:936 now records "the amount Khalti is asked about is the SERVER's (`cartlist_final_price` from the stored state) rather than `$payload['amount']`", with Khalti asked exactly once per return. The MET limbs: no gateway payment is recorded Paid without a verification record, and the order is always written so the merchant can reconcile.
- **Implementation:** app/Services/PaymentVerificationService.php; app/Http/Controllers/KhaltiPaymnetController.php
- **Evidence:** tests/Feature/Commerce/PaiementProReturnVerificationTest.php; PaymentStatusDerivationTest; the D-13 block at app/Http/Controllers/KhaltiPaymnetController.php:932-948
- **Gap:** ~48 of 52 payment types have no provider-side verification of any kind; they resolve to Pending, which is safe but is not the criterion. Named commercial residuals: AuthorizeNet performs its own capture and records no verification so it now writes Pending; Khalti's writer refuses on a failed curl, leaving a charged customer with no order row.
- **Responsible:** Owner + credentials (per gateway)
- **Next action:** Owner names the gateways to enforce and supplies a sandbox credential per gateway; then enrol them one at a time. Separately decide the AuthorizeNet and Khalti commercial residuals.

### `P01-D5` — D. Payments and financial integrity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "GATE F readiness: the money tables are either released with a recovery plan, or contained with the containment proven" — shown by "`guard-gate-f-containment.sh`, and `P1-MIG-01`"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §D, row D5`
- **Owner decisions:** D-15 — "GATE F / production migrations approved, execution conditioned on ten objective prerequisites" and "Do not promote guessed schemas from _gate_f_pending" (15-DEFERRED-OWNER-DECISIONS.md).
- **Expected behaviour:** Either the money tables are released with an approved recovery plan, or they are contained and the containment is proven in CI.
- **Actual behaviour:** The containment limb was proven at Phase 01 close (guard-gate-f-containment.sh exit 0; 235 migration files scanned; 0 of 6 money tables created by any discoverable migration). The schema limb then closed on 2026-11-02: all 15 tables and 3 columns now have migrations in database/migrations/ derived from App\Support\Database\GateFProductionSchema (I confirmed the file and the migrations exist, and both ordering constraints hold from the filenames: 2026_10_26_000100 cost_price < 2026_11_02_000400 store_order_financials; 2026_11_02_000500 commission columns < 2026_11_02_000600 delivery_earnings). The drafts remain in database/migrations/_gate_f_pending/ (9 .draft files). cod_collection_events deliberately not created.
- **Implementation:** database/migrations/2026_10_26_000100…2026_11_02_000600; app/Support/Database/GateFProductionSchema.php
- **Evidence:** tests/Support/Security/bin/verify-gate-f-migrations-on-mysql.php (29 checks, 0 failed); .github/scripts/guard-gate-f-containment.sh; tests/Unit/Database/CodCollectionEventsStillAbsentTest.php
- **Gap:** "Released with a recovery plan" is not met: promotion is a no-op against production by design, so nothing live is reconciled, and D-15's ten prerequisites (restored backup, verified recoverable backup, rehearsal, rollback, NULL store_id inventory) remain outstanding.
- **Responsible:** Owner + production environment
- **Next action:** Satisfy D-15's ten prerequisites against a restored backup before any production application; keep the containment guard in CI meanwhile.

### `P01-DEFECT-PROFILE` — Declared known-bad outcomes

**Status: VERIFIED COMPLETE**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `VERIFIED COMPLETE`, and the register was right.** The two canonical documents disagreed for
> seven requirement ids and NOTHING CROSS-CHECKED THEM, so the disagreement was invisible;
> all seven leaned the same way, with this document understating what had been delivered.
> That is the safe direction and still wrong, because §4.1 forbids a figure that is not the
> exact one. Checked against the code and the commit before this line was changed, not
> taken from the register.
>
> Both lines this row names were already guarded and its known-outcome manifest entry already deleted: `getThemeUrl()` returns null for a null store and again for a slug-less one, covering `:610` and `:612` by returning before either is reached, and `ProfileTest::test_profile_page_is_displayed` passes. The same change added the null-store guard at `HomeController::index()` that replaced an HTTP 500 -- whose side effect is carried separately as GAP-264 / owner decision I16.
>
> Evidence: `GAP-013` in `MASTER-PLAN-GAP-REGISTER.md`, commit `8e472c81`. The original wording of this
> section is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** Same as above. Classification "A REAL APPLICATION DEFECT": GET /profile answers 500 with ErrorException: Attempt to read property "slug" on null
- **Source:** `.github/known-test-outcomes.json → expected_failures → Tests\Feature\ProfileTest::test_profile_page_is_displayed`
- **Owner decisions:** None.
- **Expected behaviour:** The merchant profile page renders for a user with no current_store.
- **Actual behaviour:** Measured, and re-measured 2026-11-10: `route('landing_page', $store->slug)` at HomeController.php:610 and :612, reached from resources/views/partision/header.blade.php:11-12 via getStoreById(getCurrentStore()), which is null for a User with no current_store and no store they created. /profile is served by UserController@profile, so this is the real merchant profile page, not Breeze's.
- **Implementation:** app/Http/Controllers/HomeController.php:610,:612
- **Evidence:** tests/Feature/Platform/AddonMigrationStrandingTest::test_the_profile_page_failure_is_not_this_bug — reddens if it is ever fixed
- **Gap:** Needs a null-store guard at both lines.
- **Responsible:** app/ owner — unassigned
- **Next action:** Add the null-store guard and remove the manifest entry.

### `P01-DEFECT-REG` — Declared known-bad outcomes

**Status: VERIFIED COMPLETE**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `VERIFIED COMPLETE`, and the register was right.** The two canonical documents disagreed for
> seven requirement ids and NOTHING CROSS-CHECKED THEM, so the disagreement was invisible;
> all seven leaned the same way, with this document understating what had been delivered.
> That is the safe direction and still wrong, because §4.1 forbids a figure that is not the
> exact one. Checked against the code and the commit before this line was changed, not
> taken from the register.
>
> Registration no longer commits a half-provisioned merchant. The `admin` role lookup moved ABOVE the first write, so with the role absent nothing is created, nobody is signed in and no verification mail goes out, instead of the measured prior behaviour: 302, authenticated visitor, users +1, stores +1, store_wallets +1 and role_user **0**. Closing it emptied the Feature suite's declared-failure set.
>
> Evidence: `GAP-014` in `MASTER-PLAN-GAP-REGISTER.md`, commit `8e472c81`. The original wording of this
> section is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** Implied by acceptance criterion F2's manifest discipline: a declared failure must carry a cause, an owner and a classification. This entry's own classification is "OPEN -- ACTIONABLE DEFECT": POST /register silently skips the admin-role assignment, so "the user, the store and the login are committed and the merchant ends up with no role and no error"
- **Source:** `.github/known-test-outcomes.json → expected_failures → Tests\Feature\Auth\RegistrationTest::test_new_users_can_register`
- **Owner decisions:** None. Being declared in the manifest is a CI bookkeeping state, not an owner approval.
- **Expected behaviour:** A merchant who registers is provisioned with a role, or registration fails loudly.
- **Actual behaviour:** Measured and recorded in the manifest: both addRole call sites (:179 and :310) are null-guarded by `if ($role_r)`, so when the admin role is absent the assignment is SILENTLY SKIPPED and a half-provisioned merchant survives. Latent in production (the role is seeded there), live in test. Owner recorded as "app/ -- NOT owned by the CI workstream".
- **Implementation:** app/Http/Controllers/Auth/RegisteredUserController.php:179,:310
- **Evidence:** tests/Feature/Platform/AddonMigrationStrandingTest.php proves it is not the casing bug
- **Gap:** Needs a null guard plus a decision about what to do when the role is absent — the half-provisioned row should not survive.
- **Responsible:** app/ owner — unassigned
- **Next action:** Fix the silent tolerance and delete the manifest entry (the manifest requires a resolved entry to be removed).

### `P01-E1` — E. Inventory and stock

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Product and variant ownership is checked on every reachable mutation — 'scoping the product does not scope the variant'" — shown by "the S36/S37 suites"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §E, row E1`
- **Owner decisions:** None. Final Decision Report §F.2 proposes adding Product to scoped_models as "one change that closes a whole class" and the P1-INV-16 row records that choice as needing an owner decision.
- **Expected behaviour:** Every reachable mutation of a product or variant checks ownership.
- **Actual behaviour:** Confirmed open in this pass by reading config/tenancy.php: `App\Models\Product` is NOT in scoped_models, so StoreScope::isActiveFor() short-circuits and Product adds no predicate for any principal. CLAUDE.md states the same as a current fact and cites a live cross-tenant stock drain (S19) that the customer_id sweep missed. The per-handler work is extensive and largely done (P1-INV-03, P1-INV-10 closed), but the criterion says *every reachable mutation*, which cannot be asserted while the model itself is unscoped.
- **Implementation:** Per-handler predicates in ProductController, PosController, ApiController
- **Evidence:** config/tenancy.php (read in this pass); CLAUDE.md §1 scoped-models table
- **Gap:** No structural control — the per-handler census is the only control, and a census is the failure mode this project has repeatedly hit.
- **Responsible:** Owner decision + engineering
- **Next action:** Owner decision on adding Product to scoped_models; if declined, record why and keep the per-handler census ratcheted.

### `P01-E2` — E. Inventory and stock

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "`stock_management` ON enforces, OFF does not deduct, on every writer" — shown by "`StockManagementSettingTest` (40 cases over four settings states)"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §E, row E2`
- **Expected behaviour:** With stock_management ON every writer enforces stock; with it OFF no writer deducts.
- **Actual behaviour:** tests/Feature/Commerce/StockManagementSettingTest.php exists; the Final Decision Report records it executed as 40 passed / 63 assertions — exactly the criterion's own "40 cases over four settings states".
- **Implementation:** app/Services/ProductStockService.php
- **Evidence:** tests/Feature/Commerce/StockManagementSettingTest.php — 40 passed / 63 assertions, recorded executed
- **Responsible:** Phase 01
- **Next action:** None.

### `P01-E3` — E. Inventory and stock

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Concurrent checkout of the last unit cannot oversell" — shown by "`P1-INV-05`, **on MySQL** (SQLite cannot show it)"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §E, row E3`
- **Expected behaviour:** Ten concurrent checkouts of five units apply exactly five, on real MySQL with true simultaneous transactions and row locks.
- **Actual behaviour:** The property is proven on SQLite: OrderStockConcurrencyTest::test_ten_concurrent_checkouts_cannot_oversell_five_units gives ten callers the stale read before any writes and asserts 5 applied / 5 rejected / 0 remaining, and ::test_the_decrement_is_a_single_guarded_update_statement asserts the mechanism from the query log. The criterion's own "on MySQL" limb was marked NOT VERIFIED — no MySQL in that container. A MySQL harness now exists with 49 verify-*-on-mysql.php scripts, including verify-cart-reconciliation-concurrency-on-mysql.php and verify-order-replacement-concurrency-on-mysql.php, but I found none named for the last-unit oversell case and did not run any.
- **Implementation:** app/Services/ProductStockService.php — single guarded conditional UPDATE
- **Evidence:** tests/Feature/Commerce/OrderStockConcurrencyTest.php (11 passed / 58 assertions, SQLite); `tests/Support/Security/bin/verify-last-unit-oversell-on-mysql.php` — 22 checks, 0 failures on 10.11.14-MariaDB, recorded in `docs/development/phase-1/evidence/MYSQL-ROSTER-2026-11-30.md`
- **Gap:** **CLOSED. The gap statement and the next action above were both stale, and the next action asked for something that already existed.** `tests/Support/Security/bin/verify-last-unit-oversell-on-mysql.php` is on disk, is registered in the roster (`run_one verify-last-unit-oversell-on-mysql`), and reported **22 checks, 0 failures** on 10.11.14-MariaDB in the 2026-11-30 phase-wide run. It is the instrument the criterion actually asks for rather than a second SQLite simulation: it `pcntl_fork()`s ten children, each opening its OWN connection AFTER the fork, all blocking on a filesystem barrier until every one is connected, and only then firing the guarded UPDATE — so the row lock is genuinely CONTENDED instead of taken and released between ten sequential statements in one process, which is the specific thing PHPUnit cannot do and which the script's own header says in those terms. It states its two preconditions (a reachable server and `pcntl`) and refuses rather than passing when either is absent, and it creates and drops its own throwaway database.
- **Responsible:** closed
- **Next action:** None. Re-runs come with the roster (`MYSQL-ROSTER-2026-11-30.md`).

### `P01-E4` — E. Inventory and stock

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Cancellation and return restore stock exactly" — shown by "`P1-INV-05` positive test"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §E, row E4`
- **Expected behaviour:** Cancelling or returning an order restores exactly the stock it took, once.
- **Actual behaviour:** Cancellation was already proven (OrderCancelRestockTest, ReturnApprovalStockTest, RefundStockIdempotencyTest green). The refund-by-line half that made this PARTIAL is tied to C5, and P1-INV-05 (#31) is recorded "DONE and closed. AC3 closed by ReturnRestoresExactlyWhatWasTakenTest ... 4 mutants, all bite." Files confirmed present: tests/Feature/Security/ReturnRestoresExactlyWhatWasTakenTest.php, tests/Feature/Commerce/{OrderCancelRestockTest,MerchantCancelRestockTest,DeliverySyriaReturnRestockTest,RefundStockIdempotencyTest}.php.
- **Implementation:** Not re-read in this pass
- **Evidence:** tests/Feature/Security/ReturnRestoresExactlyWhatWasTakenTest.php; tests/Feature/Commerce/OrderCancelRestockTest.php and siblings
- **Gap:** Same as C5 — no refreshed A–H assessment records E4 as met after P1-INV-05 closed.
- **Responsible:** Phase 01 closure owner
- **Next action:** Re-assess E4 with C5 and record the verdict.

### `P01-F1` — F. Platform foundation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "CI gates run on both event classes, or are explicitly report-only" — shown by "the three gate-wiring tests"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §F, row F1`
- **Expected behaviour:** Each CI gate runs on both push and pull_request, or is explicitly declared report-only, asserted by tests.
- **Actual behaviour:** tests/Unit/Ci/ holds RequiredGateWiringTest.php, RegressionGateTest.php, SensitiveDiffGateTest.php plus AdvisoryGateIsolationTest, SecurityAttestationWiringTest, KnownTestOutcomesCheckerTest, SecretScannerCoverageTest and ClaudeConfigurationTest. The three named gate-wiring tests are present and were recorded inside a green Unit run (349 passed / 1827 assertions).
- **Implementation:** .github/workflows/ci.yml
- **Evidence:** tests/Unit/Ci/{RequiredGateWiringTest,RegressionGateTest,SensitiveDiffGateTest}.php — confirmed present in this pass
- **Responsible:** Phase 01
- **Next action:** None.

### `P01-F2` — F. Platform foundation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "The known-outcome gate exits 0 with the declared set unchanged, and the manifest unmodified" — shown by "`assert-known-test-outcomes.php` + `git diff` on the manifest"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §F, row F2`
- **Expected behaviour:** The gate exits 0, asserting the outcome set in both directions, with no manifest entry added to obtain green.
- **Actual behaviour:** Confirmed by reading .github/known-test-outcomes.json in this pass: expected_failures holds 2 entries, expected_skips holds 1 (down from 17 once GATE F closed), plus require_reason_log=true and minimum_testcases=1000. Both declared failures are classified in the manifest itself as "OPEN -- ACTIONABLE DEFECT" owned by app/: POST /register silently skips the admin-role assignment and provisions a merchant with no role, and GET /profile answers 500 at HomeController.php:610/:612 on a null store. The closure records exit 0 with the manifest unmodified at the delivered tree, and one earlier run that FAILED (exit 1, four undeclared failures) and was declared rather than worked around.
- **Implementation:** .github/scripts/assert-known-test-outcomes.php
- **Evidence:** .github/known-test-outcomes.json read in this pass; .github/scripts/assert-known-test-outcomes.php; tests/Unit/Ci/KnownTestOutcomesCheckerTest.php
- **Gap:** The gate is honest, but the two declared failures are real open application defects that Phase 01 shipped as accepted outcomes — they are tracked as declared, not fixed.
- **Responsible:** Phase 01 (gate) / app owner (the two defects)
- **Next action:** Treat the two declared failures as open defects with owners, not as permanent manifest furniture.

### `P01-F3` — F. Platform foundation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Unit, Feature and Contract suites all run, with the Contract suite pinning the Flutter and Lynomia contracts" — shown by "the three suite runs"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §F, row F3`
- **Expected behaviour:** All three suites run; the Contract suite pins the shipped Flutter admin and Lynomia Chat contracts.
- **Actual behaviour:** tests/Contract/ holds AddCustomerPermissionRefusalContractTest, AdminOrderPayloadShapeContractTest, LynomiaAudienceFieldsContractTest, LynomiaConsentContractTest, LynomiaDeliveryStatusContractTest, OrderStatusLocaleContractTest, StoreOwnerInfoThemeWriteContractTest and a lynomia/ fixture directory. Recorded executed: Unit 349 / Contract 26 / Feature in the gate. CLAUDE.md now cites Unit 1079 and Contract 27. Stated limit at the row: the Contract suite replays a committed artifact of Lynomia's producer output and does not reach a live Lynomia.
- **Implementation:** phpunit.xml testsuites
- **Evidence:** tests/Contract/ (7 test files + lynomia fixtures), confirmed present in this pass; recorded suite runs
- **Gap:** Lynomia is pinned against a replayed artifact, not a live producer — disclosed at the row.
- **Responsible:** Phase 01
- **Next action:** None.

### `P01-F4` — F. Platform foundation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Schema-sensitive evidence is verified on **real MySQL**, not SQLite" — shown by "`P1-PLT-01`'s harness, with at least one SQLite-masked finding re-verified"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §F, row F4`
- **Expected behaviour:** Anything schema-sensitive is verified on real MySQL, with at least one SQLite-masked finding re-verified there.
- **Actual behaviour:** The harness is substantial and present: 49 scripts under tests/Support/Security/bin/ matching *mysql*, plus run-mysql-verifications.sh. GATE F was proved on a real server (verify-gate-f-migrations-on-mysql.php — 29 checks, 0 failed, log committed under docs/development/phase-2/evidence/phase-01-gates-2026-11-02/). The SQLite-masked finding P01-SEC-13 has verify-sec13-migration-on-mysql.php. I ran none of them in this pass, and the Final Decision Report's session had no MySQL at all.
- **Implementation:** tests/Support/Security/bin/
- **Evidence:** 49 tests/Support/Security/bin/verify-*-on-mysql.php scripts + run-mysql-verifications.sh, confirmed present; verify-gate-f-migrations-on-mysql.php log recorded as 29 checks / 0 failures
- **Gap:** **CLOSED 2026-11-26 and the gap statement was STALE in both halves.** It said "no run in this pass; E3's last-unit oversell case still has no MySQL script". Measured on the integration candidate: `tests/Support/Security/bin/verify-last-unit-oversell-on-mysql.php` EXISTS and the roster invokes it (`run_one verify-last-unit-oversell-on-mysql`), and there is now a recorded phase-wide run — `docs/development/phase-1/evidence/MYSQL-ROSTER-2026-11-26.md`, **71 passed, 0 failed, 1 skipped**, exit 0, on 10.11.14-MariaDB. The script was written after this assessment and nothing re-read the gap.
- **Responsible:** closed
- **Next action:** None. **Both clauses of the previous next action are now satisfied, and the second one was asking for a file that already existed** — see `P01-E3`. The run on the current head is `docs/development/phase-1/evidence/MYSQL-ROSTER-2026-11-30.md`: **81 scripts on disk, 80 passed, 0 failed, 1 measured skip**, runner exit 0 on 10.11.14-MariaDB, with the roster's own completeness ratchet accounting for every script. The requirement's "at least one SQLite-masked finding re-verified" limb is carried by `verify-sec13-migration-on-mysql` (**31 checks, 0 failures** in that same run) — `customers.password_otp` is the finding SQLite's type affinity hid, which is why it is the right one to cite. The "49 scripts" figure in Actual behaviour and Evidence above is this row's own history and is left as written; the roster is 81 as of this run, and the count is not restated as a live figure anywhere, because a script count drifts on every merge.

### `P01-F5` — F. Platform foundation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Migration readiness: every parked draft is reviewed, and nothing runnable exists that the owner has not released" — shown by "`guard-gate-f-containment.sh`, `_gate_f_pending/`, `_sec13_pending/`"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §F, row F5`
- **Owner decisions:** D-15 released GATE F conditionally.
- **Expected behaviour:** Every parked draft is reviewed and nothing runnable exists that the owner has not released.
- **Actual behaviour:** guard-gate-f-containment.sh is present in .github/scripts/ and was recorded exit 0 (235 migration files scanned, 0 of 6 money tables created by any discoverable migration). database/migrations/_gate_f_pending/ still holds 9 .draft files plus a README. Since 2026-11-02 the GATE F migrations ARE runnable in database/migrations/ — released under D-15 with structure measured rather than guessed, every down() a documented no-op, and GateFSchemaGuard::assertCompatible() throwing on any disagreement.
- **Implementation:** app/Support/Database/GateFProductionSchema.php; GateFSchemaGuard
- **Evidence:** .github/scripts/guard-gate-f-containment.sh; database/migrations/_gate_f_pending/ (9 drafts retained); verify-gate-f-migrations-on-mysql.php
- **Gap:** The 'review' half of the criterion rests on the drafts' READMEs; P1-MIG-02's customers.password_otp draft remains parked and unapplied.
- **Responsible:** Phase 01
- **Next action:** None for F5; P1-MIG-02 is tracked separately below.

### `P01-F6` — F. Platform foundation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Design System foundation intact and contrast-gated" — shown by "`check-contrast.py` in CI"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §F, row F6`
- **Expected behaviour:** The Store Syria Design System foundation is preserved and a contrast gate runs in CI.
- **Actual behaviour:** Confirmed in this pass: .github/workflows/ci.yml:325 runs `python3 docs/design-system/tools/check-contrast.py public/css/store-syria-ds.css`. The Final Decision Report records it resolving --ss-* var() chains and computing WCAG 2.1 ratios for 40 foreground/background pairs across light and dark, failing if the auto scope drifts from dark. The browser half (browser-checks.cjs) is deliberately a documented manual run, not wired — which is also P1-OWN-05(c), an open owner choice.
- **Implementation:** public/css/store-syria-ds.css; docs/design-system/
- **Evidence:** .github/workflows/ci.yml:325 (read in this pass); docs/design-system/tools/check-contrast.py
- **Gap:** Token-level contrast only — rendered-page contrast checking is not wired (tracked as P1-OWN-05(c) and G8).
- **Responsible:** Phase 01
- **Next action:** None for F6; see P01-OWN-05 and G8.

### `P01-F7` — F. Platform foundation

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Observability: the security-relevant log lines are enumerated and reach a channel an operator reads" — shown by "`P1-PLT-05`"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §F, row F7`
- **Expected behaviour:** Security-relevant log lines are enumerated in one place and demonstrably reach a channel an operator reads.
- **Actual behaviour:** The Final Decision Report marked F7 FAIL (P1-PLT-05 was BACKLOG; "nothing enumerates them in one place and nothing asserts an operator can see them"). P1-PLT-05 was then "promoted from BACKLOG and closed" (PHASE-01-CLOSURE-EXECUTION.md §7a) and is DONE. docs/security/P01-OBSERVABILITY-INVENTORY.md exists (62 KB) and is ratcheted by SecurityLogInventoryTest::test_the_observability_inventory_matches_the_source, keyed on file:line, with a regeneration script at docs/development/phase-1/tools/resync-observability-inventory.py; the ledger records 92 source lines / 92 documented and that planting a new Log::warning makes it report the undocumented line.
- **Implementation:** docs/security/P01-OBSERVABILITY-INVENTORY.md
- **Evidence:** docs/security/P01-OBSERVABILITY-INVENTORY.md; SecurityLogInventoryTest; docs/development/phase-1/tools/resync-observability-inventory.py
- **Gap:** The enumeration half is closed and ratcheted. The second half — "reach a channel an operator reads" — I found no artefact asserting; the inventory names a destination per line but nothing establishes an operator actually receives it, and P1-SEC-14 criterion 3 (the only production observability reading) is still open for production.
- **Responsible:** Owner/operations + engineering
- **Next action:** Record, per channel, who reads it and how that was verified; otherwise state the half as open.

### `P01-G1` — G. Phase-wide verification (the directive's §9)

**Status: VERIFIED COMPLETE**

> **CLOSED/ADVANCED 2026-11-26 by the journey exercises built for this gate.** The end-to-end MERCHANT journey exercise now exists and was run: `tests/Feature/Journeys/MerchantJourneyTest::test_the_merchant_journey_runs_end_to_end_as_one_exercise` drives §G step 1 as ONE test method, one process, one session, nothing inserted between legs -- register, dashboard, a two-variant product created through `POST /product`, a shopper's COD order arriving through the real storefront checkout, four fulfilment moves read back from the column, settlement with a matching `store_order_financials` row, and the return accepted with the VARIANT restocked. 9 controls; 2 mutations CAUGHT, each asserted to fail at the leg that owns the behaviour. Verified independently of the agent that wrote it: 23 passed, 251 assertions.
>
> Evidence: `docs/development/phase-1/PHASE-01-G1-G2-JOURNEY-EVIDENCE.md`, and the gap
> register rows `GAP-020` / `GAP-022`. The exercises also produced three findings no unit
> test had reached, registered as `GAP-265`…`GAP-267`. The original wording of this section
> is kept below unchanged.

- **Requirement (original wording / faithful reference):** "End-to-end **merchant** journey: create product with variants → receive order → fulfil → return" — run "as one exercise, not as a sum of task tests"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 1`
- **Owner decisions:** None deferring §G. The 2026-10-24 closing direction accepted engineering completion "subject to the recorded acceptance limitations" and said "No restarted discovery, no repeated tests" — that is not an approval of §G going unrun, and §G is not listed among the recorded limitations.
- **Expected behaviour:** One exercise drives the whole merchant journey end to end.
- **Actual behaviour:** NOT DONE. Confirmed in this pass: `find tests -iname '*journey*' -o -iname '*EndToEnd*' -o -iname '*E2E*'` returns nothing. The segments are covered by task tests; no single test drives the journey. The criterion is explicit that a sum of task tests is not the same thing.
- **Gap:** No end-to-end merchant journey exercise exists.
- **Responsible:** Phase 01 acceptance
- **Next action:** Run §G as one exercise, or obtain an explicit owner waiver naming §G.

### `P01-G10` — G. Phase-wide verification (the directive's §9)

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "CI and the security attestation on the final head"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 10`
- **Expected behaviour:** CI is green and the security attestation covers the final head.
- **Actual behaviour:** Recorded met at closure: "At `1bff9dc7` all 9 check runs are `success` (run 40102841581, read back from the API)", with the attestation boundary covered by PR3-ATTESTATION-S21.md §4, §22 and §23 (the last covering production code and working all eight SECURITY-DIFF-REVIEW questions). The attestation gap was itself found and closed as a release prerequisite that "lives nowhere else". I did not re-read the check runs from the API in this pass.
- **Implementation:** .github/SECURITY-DIFF-REVIEW.md; .github/scripts/flag-sensitive-diff.sh
- **Evidence:** docs/development/phase-1/PR3-ATTESTATION-S21.md; recorded CI run 40102841581 at 1bff9dc7
- **Gap:** The recorded green head (1bff9dc7) predates later Phase 02–05 work on the same repository; nothing re-attests the current head for Phase 01's purposes.
- **Responsible:** Phase 01 acceptance
- **Next action:** Confirm the attestation and CI state at whatever commit is offered for Phase 01 acceptance.

### `P01-G2` — G. Phase-wide verification (the directive's §9)

**Status: PARTIALLY IMPLEMENTED**

> **CLOSED/ADVANCED 2026-11-26 by the journey exercises built for this gate.** The end-to-end CUSTOMER journey exercise exists for the COD path and was run (`tests/Feature/Journeys/CustomerJourneyTest`), with 6 controls and 2 caught mutations. **The online-gateway leg of §G step 2 is NOT exercised and is measured as blocked rather than faked:** it needs a provider sandbox credential written as per-store `settings` rows, outbound reachability to that sandbox host, and a public callback hostname for a provider-initiated return. No capture is faked and no test double is offered as the leg. The blockage itself is asserted by a test that fails the moment a credential appears -- and that test was VACUOUS in its first form (it read two `config/services.php` keys that do not exist, comparing null to null) and was repaired to read the real per-store settings with a positive control.
>
> Evidence: `docs/development/phase-1/PHASE-01-G1-G2-JOURNEY-EVIDENCE.md`, and the gap
> register rows `GAP-020` / `GAP-022`. The exercises also produced three findings no unit
> test had reached, registered as `GAP-265`…`GAP-267`. The original wording of this section
> is kept below unchanged.

- **Requirement (original wording / faithful reference):** "End-to-end **customer** journey: browse → cart → checkout (COD and one online gateway) → order history → return request"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 2`
- **Owner decisions:** None.
- **Expected behaviour:** One exercise drives the whole customer journey, including one online gateway.
- **Actual behaviour:** NOT DONE as one exercise — no journey test exists (verified by search). COD segments are covered by CodStateMachineTest and CodCashCollectionTest. The online-gateway segment "cannot be driven in this environment — no credentials, and none should be here".
- **Gap:** No end-to-end customer journey exercise; the online-gateway leg needs a provider sandbox (same dependency as P1-ORD-13 criterion 4).
- **Responsible:** Owner/infrastructure + Phase 01 acceptance
- **Next action:** Obtain a provider sandbox credential, then run the journey as one exercise.

### `P01-G3` — G. Phase-wide verification (the directive's §9)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Cross-tenant attempt at **every** step of both journeys, with a merchant, a customer and a driver token"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 3`
- **Owner decisions:** None.
- **Expected behaviour:** At every step of both journeys, a cross-tenant attempt is made with all three token classes and refused.
- **Actual behaviour:** PARTIAL: the three-token discipline exists and is proven per endpoint (B3), not per journey step — and the journeys themselves do not exist as exercises (G1, G2).
- **Evidence:** tests/Feature/Security/ResidualSafetyCorrectionsTest.php; AuctionBidForgeryTest
- **Gap:** Per-endpoint, not per journey step.
- **Responsible:** Phase 01 acceptance
- **Next action:** Depends on G1/G2 existing first.

### `P01-G4` — G. Phase-wide verification (the directive's §9)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Checkout and payment status consistency across the nine order writers"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 4`
- **Expected behaviour:** Checkout and payment status are consistent across all order writers.
- **Actual behaviour:** PARTIAL: EnforcedPaymentTypesIntegrityTest and UnguardedOrderWriterTrustBoundaryTest survey the writers and ran green; the totals survey (C1) exists now as OrderTotalReconcilerCoverageTest but declares 13 of 16 writers uncovered. Note the criterion says "nine order writers" while the measured census found 16 files persisting an order total — the original figure was an undercount.
- **Implementation:** app/Services/OrderTotalReconciler.php
- **Evidence:** tests/Feature/Commerce/OrderTotalReconcilerCoverageTest.php; EnforcedPaymentTypesIntegrityTest; UnguardedOrderWriterTrustBoundaryTest
- **Gap:** Totals consistency is declared, not achieved, for 13 of 16 writers; payment-status consistency rests on the Pending default rather than per-writer verification.
- **Responsible:** Owner decision (C1) + engineering
- **Next action:** Close C1, then re-run this step.

### `P01-G5` — G. Phase-wide verification (the directive's §9)

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Refund and inventory restoration"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 5`
- **Expected behaviour:** Refund and inventory restoration verified as part of the phase-wide exercise.
- **Actual behaviour:** Was FAIL on C5/E4; both underlying rows (P1-ORD-14, P1-INV-05) have since closed with ReturnRestoresExactlyWhatWasTakenTest, but the phase-wide exercise itself was never run.
- **Evidence:** tests/Feature/Security/ReturnRestoresExactlyWhatWasTakenTest.php
- **Gap:** No phase-wide run; the A–H matrix still reads FAIL here.
- **Responsible:** Phase 01 acceptance
- **Next action:** Re-assess with C5/E4 and run inside the §G exercise.

### `P01-G6` — G. Phase-wide verification (the directive's §9)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Financial integrity with GATE F in whichever state the owner has approved"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 6`
- **Owner decisions:** D-15 approved GATE F conditionally; no decision resolves R1/R2/R3.
- **Expected behaviour:** Financial integrity verified against the owner-approved GATE F state.
- **Actual behaviour:** The state is now approved (D-15) and the schema side is closed and measured. But GateFReconciliation's R1/R2/R3 computed against the restored production copy found live integrity defects that remain unresolved: a wallet whose stored balance cannot be reconstructed from its own ledger (9 broken chain links, worst jump −98.28bn, three currencies summed into one column); 17 COD orders recorded paid with no collection evidence; 89 of 92 P&L rows with zero product cost. Nothing was reconciled, activated or corrected — deliberately.
- **Implementation:** GateFReconciliation (read-only; no INSERT/UPDATE/DELETE)
- **Evidence:** GateFReconciliationReportTest (10 tests, clean-store negative control, tokenizer ratchet asserting no write statement); docs/GATE-F-RECONCILIATION-ITEMS.md; docs/GATE-F-VERIFIED-SCHEMA.md
- **Gap:** Three measured financial integrity defects in live data, each needing a fact the business holds. "Do not write a corrected balance, fabricate a collection event, or back-fill a cost to make a column agree."
- **Responsible:** Owner / business
- **Next action:** Owner supplies the business facts for R1, R2 and R3; until then financial integrity cannot be asserted.

### `P01-G7` — G. Phase-wide verification (the directive's §9)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Flutter admin and Lynomia Chat contracts (`tests/Contract`)"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 7`
- **Expected behaviour:** The Flutter admin and Lynomia Chat contracts are pinned and pass.
- **Actual behaviour:** Contract suite recorded 26 passed / 83 assertions; 7 contract test files confirmed present. Stated limit: it replays a committed artifact of Lynomia's producer output and does not reach a live Lynomia.
- **Evidence:** tests/Contract/ (7 files + lynomia fixtures); recorded run 26 passed / 83 assertions
- **Gap:** Lynomia pinned against a replayed artifact.
- **Responsible:** Phase 01
- **Next action:** None.

### `P01-G8` — G. Phase-wide verification (the directive's §9)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Storefront and theme compatibility, Arabic (RTL) and English (LTR), contrast-checked"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 8`
- **Owner decisions:** The closure doc classifies this as an environment blocker, not an owner-approved deferral: "it is one session with a rendered app and staging, or an explicit decision to accept them on test evidence" — and no such explicit decision is recorded.
- **Expected behaviour:** The storefront and themes render correctly in Arabic RTL and English LTR, contrast-checked on rendered pages.
- **Actual behaviour:** NOT VERIFIED at Phase 01 close — "the token-level contrast gate is in CI; rendered-page checking is not". The closure doc also records this among "Three acceptance criteria [that] need a browser or live server" and says "No further engineering reaches DONE on these here". Substantial rendered-page storefront RTL/LTR and contrast work exists now, but it was done in Phase 03 (tests/Unit/Ui/StorefrontDarkModeLayerTest, StorefrontAccessibleNamesTest, per CLAUDE.md) — not against Phase 01's criterion.
- **Evidence:** docs/design-system/tools/check-contrast.py in CI (token level); Phase 03 storefront capture matrices (not a Phase 01 artefact)
- **Gap:** No Phase 01 rendered-page RTL/LTR contrast verification; the criterion was left to a browser/live-server session that did not happen in Phase 01.
- **Responsible:** Owner decision or a session with a rendered app
- **Next action:** Either run the rendered-page check in both directions against the Phase 01 head, or obtain the explicit owner decision to accept on test evidence.

### `P01-G9` — G. Phase-wide verification (the directive's §9)

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "MySQL-specific validation for anything schema-sensitive"
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G, step 9`
- **Expected behaviour:** Everything schema-sensitive is validated on MySQL as part of the phase-wide exercise.
- **Actual behaviour:** Same state as F4: a 49-script MySQL harness exists and GATE F was proved on a real server with 29 checks / 0 failures, but no phase-wide MySQL validation run is recorded against the final head, and E3's case has no script.
- **Evidence:** tests/Support/Security/bin/run-mysql-verifications.sh + 49 scripts
- **Gap:** **Two phase-wide runs are now recorded, and the row stays VERIFICATION INCOMPLETE anyway — deliberately.** The later is `docs/development/phase-1/evidence/MYSQL-ROSTER-2026-11-30.md` on `3fa8b59ed` against 10.11.14-MariaDB: **81 scripts on disk, 80 passed, 0 failed, 1 measured skip**, exit 0, with the roster's completeness ratchet accounting for every script; the earlier is `MYSQL-ROSTER-2026-11-26.md` on `ff8581b39` (71 passed). What neither settles is the criterion's "final head" clause: both are integration candidates, not a head offered for Phase 01 acceptance. **This is the distinction `P01-F4` does not have** — F4 says "the current head" and is therefore closeable by a run on the current head, while G9's clause is about a head that does not exist yet, so no run this session can close it. Promoting it on the strength of a passing run would be exactly the "green CI is not product readiness" error CLAUDE.md §4.1 forbids.
- **Responsible:** Phase 01 engineering, at acceptance
- **Next action:** Re-run `run-mysql-verifications.sh` on whatever commit is offered for Phase 01 acceptance and commit the log beside the two existing rosters. Nothing before that moves this row.

### `P01-H` — H. Honest limits

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Phase 01 cannot be reported complete while any of these is unrecorded: controls that are **subsumed** rather than independently proven; controls that **cannot be proven in this environment**; findings recorded but **not verified by execution** (`P1-SEC-03`, `P1-INV-04`); owner decisions outstanding, each with what it blocks. A phase report that omits these is not an acceptance report."
- **Source:** `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §H`
- **Expected behaviour:** All four classes of honest limit are recorded in the phase report.
- **Actual behaviour:** All four classes are recorded. The Final Decision Report §I group H lists them explicitly, including that B5 and C4 are marked PASS on a suite run rather than a targeted drive; the closure's §3 names where each limitation lives rather than restating it. The closure is unusually candid — it preserves a corrected warning that was wrong, records a gate that FAILED and was not worked around, and records a review that found a defect in the author's own fix.
- **Evidence:** docs/development/phase-1/PHASE-01-FINAL-DECISION-REPORT.md §I group H; PHASE-01-CLOSURE-EXECUTION.md §3 and CLOSEOUT §2
- **Responsible:** Phase 01
- **Next action:** None.

### `P01-LEDGER-AUCTION` — Open ledger rows (BACKLOG)

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** P1-INV-16 (#61) and P1-ORD-06 (#62): five implementation defects — the unscoped Product restock, the missing replay guard, the silent no-op non-variant path, the auction status-change reading the host orders table with an auction id, and the PII POST to a merchant-configured URL
- **Source:** `docs/development/phase-1/phase-01-tasks.json tasks P1-INV-16, P1-ORD-06; docs/development/phase-1/16-POST-PHASE-01-BACKLOG.md §A`
- **Owner decisions:** Owner direction 2026-10-24, quoted verbatim in 16-POST-PHASE-01-BACKLOG.md: "For #61 and #62, keep dormant auction functionality safely disabled and transfer noncritical implementation work to a clearly documented future backlog. Do not delete historical data." Plus D-03 (auction:order stays unscheduled) and D12.
- **Expected behaviour:** The five defects are fixed, or safely dormant with the dormancy asserted and the work carried as a named backlog item with a precondition.
- **Actual behaviour:** Deferred under an explicit owner direction, with the dormancy MEASURED rather than assumed: AuctionOrderDormancyTest asserts over app/, packages/workdo/, routes/ and bootstrap/ that the console command is the only writer of auction orders, that it is registered but scheduled nowhere, and that no route creates an auction order — each assertion with a mutant that fails the file. The five defects are explicitly restated as not fixed: "Did NOT fix the three implementation defects in A1 or the two in A2 — stated plainly here rather than implied by their absence from a completed list."
- **Implementation:** No fix; containment only
- **Evidence:** tests/Feature/Security/AuctionOrderDormancyTest.php (3 passed, 3 mutants); docs/development/phase-1/16-POST-PHASE-01-BACKLOG.md
- **Gap:** An operator check remains and is a release prerequisite, not a completed test: `SELECT COUNT(*) FROM auction_product_orders;` — a non-zero result moves these from "deferred" to "scheduled before D-03 is revisited". The open question that decides A1 defect 1's severity (can an auction order's product_json reference a product outside the order's store?) is unanswered.
- **Responsible:** Owner (count) + post-phase engineering
- **Next action:** Run the auction_product_orders count; if non-zero, schedule the five defects before D-03 is revisited.

### `P01-LEDGER-MIG-02` — Open ledger rows

**Status: NOT IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P1-MIG-02 (#39): "The column holds the value the reset writes, on MySQL" and "Verified by the MySQL harness, not by SQLite" — customers.password_otp is INTEGER while the web reset writes a 60-char bcrypt hash
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-MIG-02; CLAUDE.md §1 Schema`
- **Owner decisions:** D-15 governs applying migrations; no decision applies this one.
- **Expected behaviour:** customers.password_otp holds the value the password reset writes, verified on real MySQL.
- **Actual behaviour:** Still open. CLAUDE.md states it as a current fact: "`customers.password_otp` is `INTEGER` but the web reset writes a 60-char bcrypt hash (P01-SEC-13, migration prepared, **not applied**)." The draft is parked as `.php.draft` so Laravel cannot load it. This is the finding that survived because SQLite's type affinity hides it — the canonical example in CLAUDE.md §3.
- **Implementation:** Draft only, not loadable
- **Evidence:** tests/Support/Security/bin/verify-sec13-migration-on-mysql.php (the pattern); the parked draft in database/migrations/_sec13_pending/
- **Gap:** The migration has not been applied anywhere; on MySQL the reset silently fails or truncates.
- **Responsible:** Owner (D-15) + engineering
- **Next action:** Apply under D-15's conditions and verify with verify-sec13-migration-on-mysql.php on real MySQL.

### `P01-LEDGER-MIG-04` — Open ledger rows

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P1-MIG-04 (#41): "Each table is either drafted with a reviewed migration or recorded as deliberately retired" and "zid_orders and newsletters.user_id unblock their two declared test skips"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-MIG-04`
- **Owner decisions:** D12 — retired Chatwoot tables retained, not destructively dropped.
- **Expected behaviour:** All nine SCHEMA-01 tables are drafted or retired, and the two declared test skips are unblocked.
- **Actual behaviour:** Largely closed by the 2026-11-02 GATE F work, with D12 retaining the retired Chatwoot tables. One residual confirmed in this pass by reading .github/known-test-outcomes.json: a single declared skip remains — CustomerAccountBoundaryTest::test_an_anonymous_visitor_is_not_gated_out_of_newsletter_signup, blocked on `newsletters.user_id`, "an undeclared COLUMN, not a table… Its type was never measured… so declaring it would be exactly the guess GATE F exists to forbid."
- **Implementation:** database/migrations/ (GATE F set)
- **Evidence:** .github/known-test-outcomes.json expected_skips (1 entry, read in this pass)
- **Gap:** newsletters.user_id is undeclared and unmeasured; one test remains skipped and newsletter signup's insert always fails.
- **Responsible:** Owner (restored backup) + engineering
- **Next action:** Measure newsletters.user_id on a restored copy, add it to docs/GATE-F-VERIFIED-SCHEMA.md, then migrate.

### `P01-LEDGER-ORD-09` — Open ledger rows

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P1-ORD-09 (#73): "the emailed link no longer opens the order from a different device with no login" (NOT DONE); "the credential is bound to ONE order and expires" (NOT DONE); consumers all route through one guard (PARTIAL); "sequencing with #43 is untouched" (NOT DONE)
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-ORD-09`
- **Owner decisions:** D8 bears on this (token design); D7/D-10 defer rotation. Neither decides the document-token lifetime, which the row names as the owner's call.
- **Expected behaviour:** The order-document credential is bound to one order, expires, and every consumer routes through one guard; the sequencing with APP_KEY rotation is settled.
- **Actual behaviour:** The exposure is closed: OrderDocumentAccessGuard refuses `{storeSlug?}/order/{id}` and `{storeSlug?}/customerpayment/{id}` to every anonymous caller, so a ciphertext forged with the leaked APP_KEY no longer renders anyone's order. The disclosed cost: a GUEST's emailed link stops working, because orders.customer_id is 0 on a guest order. No signed-URL machinery exists in this codebase (routes/auth.php:45 is the only `signed` route). ReviewReminder order-review* and AuctionProduct auction-order/{id} are NOT in TARGETS and remain open.
- **Implementation:** app/Services/... OrderDocumentAccessGuard
- **Evidence:** OrderDocumentAccessGuard::TARGETS; docs/security/P01-SEC-11-ORDER-DOCUMENT-DIRECTION.md
- **Gap:** Guest emailed links are broken (a disclosed behaviour regression); no expiring per-order token; two consumer routes outside the guard; sequencing with APP_KEY rotation unsettled.
- **Responsible:** Owner (lifetime) + engineering
- **Next action:** Owner decides the document-token lifetime; then implement a scoped expiring token and bring order-review* and auction-order/{id} into TARGETS.

### `P01-LEDGER-OWN-01` — Open ledger rows

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** P1-OWN-01 (#42): BackupRestore containment — five criteria, including "A regression test asserts the BackupRestore routes are NOT registered when the module is not enabled" and "The host-side containment steps are specified and ready to apply … specified, NOT applied to any server"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-01; docs/security/P01-SECURITY-WORK-QUEUE.md S1`
- **Owner decisions:** D17 — "BackupRestore kept disabled/isolated until server exposure is checked; no public access to backups, logs or sensitive storage paths." That is an approved posture, not a closure.
- **Expected behaviour:** The module stays disabled, the exposure is documented, containment is specified and the three read-only server observations are taken.
- **Actual behaviour:** The engineering half is recorded COMPLETE; the three read-only server observations (does an add_on_managers row for BackupRestore exist at all; what sits in storage/uploads/{Files,Database}_Backup; does .htaccess already deny those paths) have not been made. The queue's S1 row documents the full chain: document root is the repository root, artefacts written inside it at chmod 0777, the file archive is the entire application root including .env and .git, a failed dump is logged as a success, shell injection via $request->database_name, DB password on the command line, and there is no restore.
- **Implementation:** Host-side containment specified, not applied
- **Evidence:** docs/security/P1-OWN-01-BACKUPRESTORE-CONTAINMENT.md §5 (the three checks); docs/security/S1-BACKUPRESTORE-ADMIN-VERIFICATION.md; docs/security/P1-OWN-01-SERVER-VERIFICATION-RUNBOOK.md
- **Gap:** Three read-only observations outstanding; if the module IS active this is an incident, not a queue item.
- **Responsible:** Owner / operator with server access
- **Next action:** Make the three read-only observations; if a row exists in add_on_managers, treat as an incident.

### `P01-LEDGER-OWN-02` — Open ledger rows

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** P1-OWN-02 (#43): "Rotation executed per docs/security/SECRET-ROTATION-CHECKLIST.md"; "The Zid secret is provisioned in the environment BEFORE it is moved out of config"; "An APP_KEY rotation is preceded by an inventory of every encrypted-cast column"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-02`
- **Owner decisions:** D7 and D-10 (2026-10-22) — "No production key rotation now. Residual risk accepted and to be documented without claiming remediation." D-35 constraint 2 forbids rotating APP_KEY in the current workstream. Both predate the P1-SEC-40 finding.
- **Expected behaviour:** APP_KEY and the four tracked config secrets are rotated, in the stated order.
- **Actual behaviour:** Not rotated. CLAUDE.md states it as current: "`APP_KEY` is in git history and unrotated, so `Crypt::encrypt()` is an encoding, not a control. An encrypted id in a URL is forgeable." The deferral was decided when exploiting it was believed to require a repository clone; P1-SEC-40 §3.2.1 then established the key is retrievable over plain HTTP from the production host by any anonymous visitor, and says in terms "The item's severity should be re-rated on that basis."
- **Evidence:** docs/security/SECRET-ROTATION-CHECKLIST.md; docs/security/P1-SEC-40-INCIDENT.md §3.2.1
- **Gap:** The premise of the existing deferral no longer holds; no re-rating decision has been taken.
- **Responsible:** Owner
- **Next action:** Owner re-rates D7/D-10 against the anonymous-HTTP retrieval finding and decides rotation order relative to deploying the deny rules.

### `P01-LEDGER-OWN-03` — Open ledger rows

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** P1-OWN-03 (#44): "Up to 15 days of plaintext passwords, OTPs and bearer tokens are treated as compromised"; "A retention decision is recorded for API request/response bodies"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-03`
- **Owner decisions:** D-09 (data retention, 2026-10-22) and D5 set retention policy generally; neither records the decision for API request/response bodies specifically.
- **Expected behaviour:** The API log's plaintext credentials are treated as compromised and a retention decision is recorded.
- **Actual behaviour:** Open. Requires access to the running server; "Past malicious use cannot be determined from the repository." The log writer itself was redacted in Phase 01 (P1-SEC-16 / increment 5), but the already-written files are untouched.
- **Implementation:** Redaction of the writer is done; the existing files are not
- **Gap:** Existing api-*.log files and their backups not purged or confirmed clean; no recorded retention decision.
- **Responsible:** Owner / operator
- **Next action:** Purge or confirm clean the api-*.log files and backups; record the retention decision.

### `P01-LEDGER-OWN-04` — Open ledger rows

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** P1-OWN-04 (#45): "A decision on expiry and abilities, with a compatibility window for shipped binaries"; "`Api\AuthController::login` is routed, or its absence is recorded as intended"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-04; docs/security/P01-TOKEN-EXPIRY-PROPOSAL.md`
- **Owner decisions:** D8 (2026-10-22) — "Tokens: narrow abilities to real client roles; preserve installed-app compatibility; expiring tokens plus a secure refresh via staged rollout; no sudden mass device invalidation; avoid blanket ['*']." That is a decision to DO this with a staged rollout, which also makes it a client release-window dependency.
- **Expected behaviour:** Token expiry and abilities are decided and rolled out with a compatibility window; the customer login endpoint is routed or its absence recorded as intended.
- **Actual behaviour:** Open. CLAUDE.md states the current position: "Sanctum tokens never expire (no config/sanctum.php) and every one carries ['*']. CheckAbilities is imported in routes/api.php and never used. There is no refresh path for any client, and Api\AuthController::login is unrouted — customers have no login endpoint." The constraint that makes it a release-window item: the shipped Flutter app force-logs-out on any 401.
- **Evidence:** docs/security/P01-TOKEN-EXPIRY-PROPOSAL.md
- **Gap:** Non-expiring wildcard tokens remain in the field; no refresh path; no customer login endpoint.
- **Responsible:** Owner (release window) + engineering
- **Next action:** Plan the staged rollout D8 describes against a client release window; route or formally record Api\AuthController::login.

### `P01-LEDGER-OWN-05` — Open ledger rows

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** P1-OWN-05 (#46): three parts — S12-c anonymous order-document access; "pint: no pint.json, no authorised reformatting pass"; "browser checks: still a documented manual run, not wired with Playwright in CI"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-05`
- **Owner decisions:** None on (b) or (c).
- **Expected behaviour:** All three settled.
- **Actual behaviour:** (a) S12-c is CLOSED — link-bearer access is no longer accepted. (b) and (c) remain open owner choices with no security content: pint would touch every file, and wiring Playwright into CI is a budget and runtime decision. (c) is the same gap as G8's rendered-page contrast checking.
- **Evidence:** OrderDocumentAccessGuard (for the closed limb (a))
- **Gap:** (b) pint adoption and (c) Playwright-in-CI undecided.
- **Responsible:** Owner
- **Next action:** Owner chooses on pint and on Playwright-in-CI; (c) also unblocks rendered-page contrast checking for G8.

### `P01-LEDGER-OWN-06` — Open ledger rows

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** P1-OWN-06 (#47): "main requires a pull request"; "The required checks include both Tests jobs, the merge-base gate and the attestation"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-06`
- **Owner decisions:** D16 approves merging to main in sequence "only when branch/release gates permit", which presupposes the protection exists.
- **Expected behaviour:** Branch protection on main requires a PR and the four named required checks.
- **Actual behaviour:** Not established — "Repository owner setting. Cannot be scripted from a session." I could not verify branch protection from this container. Note that main has since received a merge (4e878b8d, 2026-11-12), so whether protection was in force at that point is unknown here.
- **Gap:** Branch protection state unknown and unverified.
- **Responsible:** Repository owner
- **Next action:** Owner sets and confirms branch protection on main with the four required checks, and records a screenshot or API read as the evidence.

### `P01-LEDGER-OWN-07` — Open ledger rows

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** P1-OWN-07 (#56): "The five queries are run READ-ONLY and their row counts recorded"; remediation per class if residue exists; exposure window from products.updated_at; "If all empty, that is recorded as the finding and this closes"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-07`
- **Owner decisions:** None required to run them; remediation would need one.
- **Expected behaviour:** The pre-fix WooCommerce transfer residue is inventoried read-only and either remediated under an approved plan or recorded as empty.
- **Actual behaviour:** Not done — needs read-only access to the production database. "The repository cannot show which rows the pre-fix WooCommerce transfer primitive moved."
- **Gap:** The five read-only queries have not been run.
- **Responsible:** Owner / operator with read access
- **Next action:** Run the five read-only queries and record the counts.

### `P01-LEDGER-OWN-08` — Open ledger rows

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** P1-OWN-08 (#86): "The owner states scrub or purge, and the scrub is run against a restored copy first and verified"; "The owner states whether customers are notified and forced to reset passwords, and the mechanism exists before the statement is made"; backups/replicas accounted for; order relative to the APP_KEY rotation stated
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-08`
- **Owner decisions:** D6 (2026-10-22) gives the DIRECTION — "inventory, preserve evidence under restricted access, rehearse on a restored backup, clean request/header fields, invalidate sessions, force password resets for affected accounts … retention must not preserve exposed plaintext credentials" — but execution needs the restored backup and the specific scrub/purge and notification statements, which have not been made.
- **Expected behaviour:** shetabit_visits rows holding plaintext customer passwords, session cookies and possibly card fields are scrubbed or purged, customers are notified or not by decision, and the sequencing with APP_KEY rotation is stated.
- **Actual behaviour:** Open. P1-SEC-13 stops NEW rows holding secrets; it cannot undo the stored rows. The row records that every customer who logged in, registered or reset a password on a themed storefront since 2024-01-26 has a plaintext password in the table — failed attempts included, which are often near-misses of the real one — and that store_id is never set on these rows, so any operation is table-wide. Seven sub-items including whether card-bearing rows start a PCI process.
- **Implementation:** P1-SEC-13 stops new rows
- **Gap:** Historical plaintext credentials remain stored; no notification decision; no PCI determination.
- **Responsible:** Owner + restored backup
- **Next action:** Owner states scrub vs purge and the notification decision; rehearse on a restored copy; sequence against APP_KEY rotation.

### `P01-LEDGER-OWN-09` — Open ledger rows

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** P1-OWN-09 (#88): "The owner states whether merchants are told to rotate, and the guidance exists before the statement is made"; "The access-log check has been done by someone with access, and its result is recorded here"; API log files accounted for; order relative to the APP_KEY rotation stated
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-09`
- **Owner decisions:** D7 defers production key rotation but says residual risk is "to be documented without claiming remediation" — it does not decide the merchant-notification question.
- **Expected behaviour:** Merchants are told (or not, by decision) to rotate their gateway keys; the access logs are checked; the API log files are purged or confirmed clean.
- **Actual behaviour:** Open. Every store's payment-gateway secrets were readable by any internet visitor (56 secret fields across Stripe, Paystack, PayPal, Razorpay and others). P1-SEC-15 stops the endpoint answering; it cannot un-disclose what it already answered. The access-log check is "the only evidence of exploitation" and is time-critical — P1-SEC-40 §6 step 4 warns to pull the logs "before rotation discards the window".
- **Implementation:** P1-SEC-15 closed the endpoint
- **Evidence:** docs/security/P1-SEC-55-OUTBOUND-SENDER-CENSUS.md (adjacent); GatewaySecretRedactor
- **Gap:** No merchant rotation guidance; no access-log check; API log files not purged.
- **Responsible:** Owner + operator
- **Next action:** Owner decides merchant rotation guidance; operator runs the read-only access-log check and records the result before any rotation.

### `P01-LEDGER-OWN-10` — Open ledger rows

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** P1-OWN-10 (#103): "The owner has decided keep / purge / ignore, and the decision is recorded"; "If /uploads/ is ignored or purged, no test or handler in the repository depends on a tracked file there" — 407 user-uploaded files committed to the repository
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-10`
- **Owner decisions:** D11 (2026-10-22), cited verbatim above from docs/development/phase-1/15-DEFERRED-OWNER-DECISIONS.md.
- **Expected behaviour:** The owner decides and the decision is recorded; residual exposure documented; new user uploads prevented from being committed.
- **Actual behaviour:** The decision IS made and recorded, but the ledger row still reads BLOCKED on it. D11: "leave them in the tree and in history; no deletion, no history rewrite, no force-push; prevent new user uploads being committed; document residual exposure; identify files needing separate legal/security handling; do not claim preservation removes confidentiality risk." The recurrence guard exists (.github/scripts/guard-no-new-root-uploads.sh) and docs/security/P01-OWN-10-ROOT-UPLOADS-EXPOSURE.md documents the exposure.
- **Implementation:** guard-no-new-root-uploads.sh in CI
- **Evidence:** .github/scripts/guard-no-new-root-uploads.sh; docs/security/P01-OWN-10-ROOT-UPLOADS-EXPOSURE.md
- **Gap:** D11's sub-item "identify files needing separate legal/security handling" — I found no artefact recording that identification.
- **Responsible:** Owner (triage) + ledger bookkeeping
- **Next action:** Close the ledger row against D11, and record the legal/security triage of the 407 files that D11 asks for.

### `P01-LEDGER-OWN-11` — Open ledger rows

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** P1-OWN-11 (#106): "The three results are recorded with the date, and a unique key is either decided or declined"; "If (2) returns rows, those stores are told and P1-SEC-29's fix is checked against that data"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-11`
- **Owner decisions:** None.
- **Expected behaviour:** Three read-only statements on the live settings table (SHOW INDEX; hosts held by more than one store; rows renamed by a case variant) are run and recorded, and a unique key decided or declined.
- **Actual behaviour:** Not done. The three statements are written out verbatim in the row; counts and store ids suffice and no values need leave the server. "Engineering will not connect to the live database."
- **Gap:** Three read-only statements outstanding; the unique-key decision depends on their output.
- **Responsible:** Owner / operator with read access
- **Next action:** Run the three statements and record the results with the date.

### `P01-LEDGER-OWN-12` — Open ledger rows

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P1-OWN-12 (#108): "The decision is recorded, and implemented if it is (b) or (c)"; "The test that pins today's behaviour is changed in the same commit, with the decision cited" — who may put script and style on every storefront page, checkout included (storejs, storecss, google_analytic, fbpixel_code)
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-OWN-12`
- **Owner decisions:** D10 (2026-10-22), quoted above.
- **Expected behaviour:** The owner decides between (a) leave as is, (b) require Manage Setting, (c) keep and sanitise; the decision is recorded and implemented.
- **Actual behaviour:** The decision was made on 2026-10-22 and the ledger row has not been updated — it still reads BLOCKED on a decision that exists. D10 chose (a) with conditions: "preserve the existing delegation — any holder of Manage Store Setting may edit permitted store JS/CSS and analytics; do not narrow it to the owner or invent a new mandatory permission; but enforce tenant ownership and authentication, keep CSRF, prevent crossing into another merchant's or the operator's origin, no access to server-side secrets, and document the delegation risk." The register notes this is "the opposite of the narrowing this project had recommended". Whether D10's four conditions are implemented was not established from code in this pass.
- **Implementation:** Not established from code in this pass
- **Evidence:** docs/security/P01-OWN-12-STOREFRONT-SCRIPT-DELEGATION.md
- **Gap:** D10's conditions (tenant ownership, authentication, CSRF, no cross-origin, documented delegation risk) are unverified; the ledger row is stale.
- **Responsible:** Engineering
- **Next action:** Verify D10's four conditions in code, pin them with tests citing D10, and close the ledger row.

### `P01-LEDGER-PLT-02` — Open ledger rows

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P1-PLT-02 (#34): "Neither writer can persist an order with a NULL store_id" and "Existing NULL-store rows are COUNTED and reported (not modified)"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-PLT-02`
- **Owner decisions:** None — the row carries owner_decision: false. It is an environment blocker, not an owner decision.
- **Expected behaviour:** MercadoPaymentController and SkrillPaymentController cannot write a NULL store_id, and a read-only script counts the existing NULL-store rows in production.
- **Actual behaviour:** The fix limb is implemented (commit 8909272f) but the row's own evidence says the reconciliation "did not re-verify the acceptance criteria". The IN_REVIEW audit returned BLOCKED: 2 of 4 criteria PROVEN, 1 UNPROVEN, 1 OWNER-GATED. The outstanding half is the count: "Run report-null-store-orders.php against production and record the count." This is also load-bearing for S6 — these writers must stop creating NULL-store rows before any tightening of `null_tenant` can be considered, and `null_tenant => 'open'` means an unresolved tenant adds no predicate at all.
- **Implementation:** app/Http/Controllers/MercadoPaymentController.php:86; app/Http/Controllers/SkrillPaymentController.php:106
- **Evidence:** commit 8909272f; tests/Support/Security/bin/report-null-store-orders.php (prepared, not run against production)
- **Gap:** The production NULL-store count has not been taken; the row's acceptance criteria were never re-verified after the fix landed.
- **Responsible:** Operator with read access + engineering
- **Next action:** Run report-null-store-orders.php read-only against production, record the count, then re-verify the row's four criteria.

### `P01-LEDGER-SEC-26` — Open ledger rows

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** P1-SEC-26 (#99): four criteria, including "A route that names no store never serves the lowest-id merchant's settings to a caller" and "The decision on an unknown slug (fail closed vs. legacy read) is made and tested"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-SEC-26`
- **Owner decisions:** None.
- **Expected behaviour:** Every no-argument getAdminAllSetting() caller is classified; platform settings read getSuperAdminAllSetting(); an unknown slug's behaviour is decided and tested.
- **Actual behaviour:** Split: criterion 3 needs one read-only owner query (`SELECT store_id, created_by, value FROM settings WHERE name = 'storage_setting'`) because defaultSetting() seeds storage_setting for the super admin only while the merchant-shaped read answers with a store's row — "Guessing it either breaks every image-existence check on a deployment where the lowest-id merchant held the row, or leaves the defect." The remaining parts are engineering. Note the unknown-slug limb has since been closed on the storefront by Phase 03 (P3-M0.5, "unknown storefront slug fails closed").
- **Implementation:** app/Helper/helper.php:1500 (check_file/delete_file/logo helpers)
- **Gap:** The storage_setting query has not been run; the remaining classification work is unfinished.
- **Responsible:** Owner / operator (query) + engineering
- **Next action:** Run the one read-only query, then classify the remaining callers.

### `P01-LEDGER-SEC-32` — Open ledger rows

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P1-SEC-32 (#111): "(c) proof of control. Approved in principle by D-07; the challenge needs a column, so it is gated on D15"; "(d) a release path for the rightful owner"
- **Source:** `docs/development/phase-1/phase-01-tasks.json, task P1-SEC-32`
- **Owner decisions:** D-07 (2026-10-22, APPROVED) for (a)(b)(c in principle); D4 of the final set answers (d) in full, quoted above. Both from 15-DEFERRED-OWNER-DECISIONS.md.
- **Expected behaviour:** A host is not taken by whoever saves it first; reserved hosts refused; DNS control proven; a release path exists for the rightful owner.
- **Actual behaviour:** (a) and (b) are decided by D-07 and implemented as one rule in app/Services/HostClaims.php, with verify-host-claims-on-mysql.php as evidence. (c) is approved in principle but needs a column to store the challenge, gated on D-15. (d) was recorded as "the single smallest outstanding owner decision in Phase 01" and then WITHDRAWN on 2026-10-24 — D4 had already answered it: "forced release/transfer is operator-only after verifying ownership, with previous holder, new holder, operator, reason and time in the audit log; DNS change alone never transfers a claim". What remains for (d) is implementation: the release path needs an audit record with five named fields, and no table provides one.
- **Implementation:** app/Services/HostClaims.php (a and b)
- **Evidence:** tests/Support/Security/bin/verify-host-claims-on-mysql.php; app/Services/HostClaims.php
- **Gap:** (c) DNS-control challenge column; (d) the five-field audit record and the operator release path.
- **Responsible:** Owner (D-15) + engineering
- **Next action:** Under D-15, add the challenge column and the host-claim audit table, then implement (c) and (d) to D4's specification.

### `P01-RP-0` — Release prerequisites (CLOSEOUT §2C)

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** "`P1-SEC-40` (#120) — A PRODUCTION DATABASE DUMP IS IN `main`'s CURRENT TREE. Read this one first; it is the only item on this list that is a live exposure right now rather than a pending check." … "blocks production deployment / real customer data: **YES** — must be reassessed first"
- **Source:** `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md CLOSEOUT §2C item 0; docs/security/P1-SEC-40-INCIDENT.md`
- **Owner decisions:** D-35 (2026-11-02) overrode this item's BLOCKING effect on development-only `main` integration AND NOTHING ELSE — explicitly "not fixed and not resolved", still blocking production deployment. PR #122 was closed, not merged, by the owner. The owner's statement that customer rows are test/demo data bears only on the personal-data impact of those rows and does not touch the APP_KEY exposure.
- **Expected behaviour:** The exposure is contained, the history purge and exposure assessment are completed, and the item is reassessed before any production deployment or real customer data.
- **Actual behaviour:** Partly contained, and the finding has grown. The file is no longer in main's current tree (removed by commit 32f562c4, "the dump was the reason for looking, not the worst thing found") but I confirmed the blob is STILL reachable: `git cat-file -e 3935dee8:storesyria_ecommercego.sql` succeeds. The incident doc's own status line reads "partially contained, two remediation steps blocked on owner authorization", and §3.2.1 records something worse: the live host serves its own `.git`, the deployed clone is a full clone of main, and the root commit contains a committed `.env` — so "the production `APP_KEY` and database credentials are retrievable over plain HTTP from https://storesyria.com/.git/ by any anonymous visitor", with an exposure window running from first deployment (root commit 2026-08-27), not the dump's 18 days. §6 steps 1–10 are PLAN ONLY, NOT EXECUTED.
- **Implementation:** Deny rules **ARMED 2026-11-29** in the served `/.htaccess` and `public/.htaccess` under owner decision `J32` — they were prepared and deliberately dormant until then. Dump removed from the current tree. **Arming the repository is not a deployment and remediates nothing live:** no host was touched and none is authorised.
- **Evidence:** docs/security/P1-SEC-40-INCIDENT.md; docs/security/p1-sec-40-apache-deny.conf and p1-sec-40-nginx-deny.conf (now ARMED in the served files, verified against real Apache 2.4.58 and nginx 1.24.0 by tests/Support/Security/bin/verify-document-root-deny-rules.sh — 54 checks, 0 failed, with a negative control that returns the document's bytes when the pre-decision files are restored); git cat-file check run in this pass
- **Gap:** The emergency step (stop the server serving .git, or move/delete it) has not been taken; APP_KEY and DB password not rotated; access logs not pulled; repository visibility not decided; history not rewritten; GitHub Support not asked; affected-account resets and notification obligations not decided.
- **Responsible:** Owner (authorisation) + server access
- **Next action:** Owner authorises, in order: (1) stop production serving .git; (2) confirm 404s; (3) rotate DB password and APP_KEY; (4) pull access logs before rotation discards the window; (5) decide repository visibility; (6-8) history rewrite and force-push; (9-10) GitHub Support purge and clean-clone verification.

### `P01-RP-1` — Release prerequisites (FINAL §2a)

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** "OUTSTANDING RELEASE PREREQUISITES — these are NOT test results. Read this table as a list of things that have not happened." 13 environment/server observations: P1-PLT-02 #34, P1-OWN-01 #42, P1-OWN-03 #44, P1-OWN-06 #47, P1-OWN-07 #56, P1-OWN-08 #86, P1-OWN-09 #88, P1-OWN-11 #106, P1-SEC-26 #99, P1-OWN-04 #45, P1-OWN-05 #46, P1-ORD-13 #82 (criterion 4), P1-SEC-14 #89 (criterion 3) — plus a fourteenth of the same kind, P1-PLT-04 #36 criterion 2
- **Source:** `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md FINAL §2a; restated at CLOSEOUT §2C item 1`
- **Owner decisions:** The owner's direction of 2026-10-24 item 4 was to "Record the 13 environment checks and 5 D15-gated migrations as outstanding release prerequisites, not completed tests" — i.e. they are recorded as open, not approved as waived.
- **Expected behaviour:** Each observation is taken on the running server or restored backup and its result recorded.
- **Actual behaviour:** None is recorded as taken against production. One has a partial result: #89 criterion 3 was run in a release-integration container on 2026-11-02 and the log committed, but the closure states plainly "THIS DOES NOT CLOSE THE CRITERION FOR PRODUCTION" because the report's first line is `APP_ENV : local` and the criterion says "run where the app runs". Where a script exists, writing it was the engineering and is done; running it is the prerequisite.
- **Implementation:** Prepared scripts: report-null-store-orders.php, report-larabug-configuration.php, report-storefront-entitlement-gap.php
- **Evidence:** docs/development/phase-2/evidence/phase-01-gates-2026-11-02/larabug-configuration-local-container.log (for #89 criterion 3, local only)
- **Gap:** 13 (+1) observations outstanding; each is named with its exact read-only command in FINAL §2a.
- **Responsible:** Owner / operator with server access
- **Next action:** Run each read-only observation where the app runs and paste the output into its issue.

### `P01-RP-2` — Release prerequisites (CLOSEOUT §2C)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "5 D15-gated migrations" — P1-MIG-01 #38, P1-MIG-02 #39, P1-MIG-03 #40, P1-MIG-04 #41, P1-SEC-32 #111 (c) and (d) — with the two ordering constraints preserved
- **Source:** `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md CLOSEOUT §2C item 2`
- **Owner decisions:** D-15 (approved, ten prerequisites); D12 (retired Chatwoot tables retained, answering P1-MIG-04's open sub-question).
- **Expected behaviour:** The parked drafts become reviewed, runnable migrations without promoting a guessed schema, preserving both ordering constraints.
- **Actual behaviour:** Struck through and marked "CLOSED 2026-11-02. GATE F is closed; the migrations exist." Confirmed in this pass: all the named migrations are in database/migrations/ and both ordering constraints are verifiable from the filenames. Proved on a real server by verify-gate-f-migrations-on-mysql.php (29 checks, 0 failed). But "Promotion is a no-op against production by design" — it aligns fresh environments and reconciles nothing live. P1-MIG-02 (customers.password_otp INTEGER vs a 60-char bcrypt hash) is NOT in that set and CLAUDE.md still records its migration as "prepared, not applied". P1-SEC-32(c) and (d) remain implementation gated on an audit record no table provides.
- **Implementation:** app/Support/Database/GateFProductionSchema.php; GateFSchemaGuard::assertCompatible()
- **Evidence:** tests/Support/Security/bin/verify-gate-f-migrations-on-mysql.php; database/migrations/2026_10_26_000100 … 2026_11_02_000600; docs/GATE-F-VERIFIED-SCHEMA.md
- **Gap:** P1-MIG-02 unapplied; P1-SEC-32(c)/(d) unimplemented; nothing applied to production; cod_collection_events deliberately absent.
- **Responsible:** Owner (D-15 prerequisites) + engineering
- **Next action:** Apply P1-MIG-02 under D-15's conditions on real MySQL; build the host-claim audit record for P1-SEC-32(c)/(d).

### `P01-RP-3` — Release prerequisites (CLOSEOUT §2C)

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** "#82 criterion 4 — one provider sandbox per gateway. Owner/infrastructure." The underlying criterion: "Every gateway return handler is driven end to end (the vendored-style handlers are in the host app, so they are in scope)"
- **Source:** `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md CLOSEOUT §2C item 3; phase-01-tasks.json P1-ORD-13 acceptance[3]`
- **Owner decisions:** The owner directed this as "gateway test infrastructure, not another business decision" (PHASE-01-OWNER-EXECUTION-REPORT.md §A.1 item 7) — i.e. it is to be built, not waived.
- **Expected behaviour:** Every gateway return handler is driven end to end against a provider sandbox.
- **Actual behaviour:** P1-ORD-13 is PARTIAL with criteria 1–3 executed (8 mutants) — the primary key is carried through gateway returns, two same-second guest orders each get their own thank-you page, and the Paymera replay branch is closed. Criterion 4 needs a provider sandbox per gateway and has not been done. The requirements are specified in docs/security/P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md (52 payment types, 11 order-writing return paths, 12 fail-closed controls named with file:line).
- **Implementation:** app/Services/OrderCompleteBinding.php
- **Evidence:** docs/security/P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md; criteria 1-3 evidence in the ledger row (8 mutants)
- **Gap:** No gateway return handler has been driven end to end against a real provider sandbox.
- **Responsible:** Owner / infrastructure
- **Next action:** Owner provisions one sandbox credential per gateway; then drive each return handler.

### `P01-RP-4` — Release prerequisites (CLOSEOUT §2C)

**Status: EXTERNALLY BLOCKED**

- **Requirement (original wording / faithful reference):** "#89 criterion 3 — `php tests/Support/Security/bin/report-larabug-configuration.php`, run where the app runs; its output is the record." Underlying criterion: "The owner is told whether the tracker is keyed in production, and the answer is recorded"
- **Source:** `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md CLOSEOUT §2C item 4; phase-01-tasks.json P1-SEC-14 acceptance[2]`
- **Owner decisions:** The owner directed "disable outbound reporting until sensitive-data protection is verified; preserve local logging" — done. The production reading is still owed.
- **Expected behaviour:** A reading of the error tracker's configuration taken where the application runs, recorded.
- **Actual behaviour:** Run on 2026-11-02 in the release-integration container and the output committed: larabug keys SET BUT BLANK, `larabug in this env = no`, isConfigured() = false, mayReportOutbound() = false. The closure then says in bold: "THIS DOES NOT CLOSE THE CRITERION FOR PRODUCTION, and must not be read as doing so" — the report's first line is `APP_ENV : local`. Criteria 1 and 2 (the blacklist, and a payload built with the real LaraBug class carrying a card number, a gateway secret and a session cookie) are closed with 3 mutants, plus an outbound gate that makes the answer harmless.
- **Implementation:** ScrubbedLaraBug; larabug.outbound_enabled defaults false
- **Evidence:** docs/development/phase-2/evidence/phase-01-gates-2026-11-02/larabug-configuration-local-container.log; docs/security/P01-SEC-14-ERROR-TRACKER-EXPOSURE.md
- **Gap:** DONE for a from-source install, OPEN for production — one command, output is the record.
- **Responsible:** Owner / operator
- **Next action:** Run report-larabug-configuration.php on production and paste the output into issue #89.

### `P01-RP-5` — Release prerequisites (CLOSEOUT §2C)

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** "The three GATE F reconciliation items — R1 a wallet whose stored balance cannot be reconstructed from its own ledger …; R2 17 COD orders recorded paid with no collection evidence …; R3 89 of 92 P&L rows with zero product cost … **Each needs a fact the business holds. Do not write a corrected balance, fabricate a collection event, or back-fill a cost to make a column agree.**"
- **Source:** `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md CLOSEOUT §2C item 5; docs/GATE-F-RECONCILIATION-ITEMS.md`
- **Owner decisions:** None resolves them. D-15 and the 2026-10-24 direction both say keep the reconciliation gates pending and invent nothing.
- **Expected behaviour:** Each of R1, R2, R3 is resolved with a fact the business holds, before the financial subsystem is relied on.
- **Actual behaviour:** All three measured against a restored copy by code that provably cannot write (GateFReconciliation has no INSERT/UPDATE/DELETE, asserted by a tokenizer ratchet). R1: 0 arithmetic violations but 9 broken chain links, worst jump −98.28bn, three currencies summed into one column. R2: 17 COD orders paid with no collection evidence — which cannot exist because cod_collection_events does not. R3: 89 of 92 P&L rows with zero product cost, and recomputing against today's costs would change 0 of 89, so the costs were never entered. Nothing was reconciled, activated or corrected. The dump was destroyed and every database dropped.
- **Implementation:** GateFReconciliation (read-only)
- **Evidence:** GateFReconciliationReportTest (10 tests, clean-store negative control, tokenizer ratchet); docs/GATE-F-RECONCILIATION-ITEMS.md; docs/GATE-F-VERIFIED-SCHEMA.md
- **Gap:** Three unresolved live financial integrity defects.
- **Responsible:** Owner / business
- **Next action:** Owner supplies the business facts: the true wallet balances, the COD collection record, and the historical product costs.

### `P01-RP-6` — Release prerequisites (CLOSEOUT §2C)

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** "#20's compatibility condition — the coupon fix **changes charged amounts**: a coupon that was silently refused now applies. That was always the condition on the row and it is not waived."
- **Source:** `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md CLOSEOUT §2C item 6`
- **Owner decisions:** None. The closeout says in terms that it "is not waived".
- **Expected behaviour:** The owner explicitly accepts the changed charged amounts before release.
- **Actual behaviour:** Not recorded as accepted. The Final Decision Report marks C2 BLOCKED for exactly this reason: "P1-ORD-01 (#20) changes charged amounts and needs explicit owner acceptance."
- **Implementation:** The coupon fix on api/{slug}/place-order
- **Gap:** No recorded owner acceptance of the revenue-affecting behaviour change.
- **Responsible:** Owner
- **Next action:** Obtain and record the owner's explicit acceptance before release.

### `P01-RP-7` — Release prerequisites (FINAL §4 / CLOSEOUT §2C item 7)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Mandatory merge and release gates — preserved and unmet … per the owner's direction `main` is not to be merged and production is not to be deployed while they remain unmet." Gates: both required Tests jobs, the merge-base regression gate, assert-known-test-outcomes.php, guard-no-workdo-changes.sh, guard-gate-f-containment.sh, guard-no-new-root-uploads.sh, guard-test-isolation.sh, guard-no-env-files.sh, scan-secrets.sh, and .github/SECURITY-DIFF-REVIEW.md
- **Source:** `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md FINAL §4 and CLOSEOUT §2C item 7`
- **Owner decisions:** D16 — "Merge to `main` approved as a goal, in sequence, and separate from deployment … merge only when branch/release gates permit … do not auto-deploy. If gates do not pass, do not merge." D-35 — development-only main integration unblocked for P1-SEC-40 only.
- **Expected behaviour:** All gates preserved and unweakened; no merge to main and no production deployment while release prerequisites are unmet.
- **Actual behaviour:** The gate scripts are all present in .github/scripts/ (confirmed in this pass: assert-known-test-outcomes.php, guard-composer-lock-integrity.sh, guard-gate-f-containment.sh, guard-no-env-files.sh, guard-no-new-root-uploads.sh, guard-no-workdo-changes.sh, guard-test-isolation.sh, scan-secrets.sh, regression-gate.php, flag-sensitive-diff.sh, assert-human-approval.sh). Nothing was weakened and no manifest entry was added to obtain green. **The no-merge condition has since been overtaken by events**: `main` HEAD is now 4e878b8d "Merge Phase 2.5 Premium Merchant Experience into main" (2026-11-12), so Phase 01 work has been merged into main while its release prerequisites remain unmet.
- **Implementation:** .github/workflows/ci.yml
- **Evidence:** .github/scripts/ (11 gate scripts confirmed present); git log -1 origin/main
- **Gap:** The gates are preserved, but the "main is not to be merged" half no longer holds. D-35 authorised development-only main integration for the P1-SEC-40 item specifically; I found no owner decision covering the general Phase-01 no-merge condition, and production deployment remains blocked.
- **Responsible:** Owner
- **Next action:** Record, against D16, which release gates were judged to permit the 2026-11-12 merge, and confirm production deployment remains blocked.


## Phase 02 Merchant Experience

### `P02-A-PROSE-01` — A — Design System Adoption (prose requirement)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Use CSS logical properties." (and "Preserve semantic design tokens", "Do not introduce a second competing design system", "Do not replace Laravel Blade with a new frontend framework")
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A, prose after the bullet list`
- **Expected behaviour:** No physical left/right declaration in the design system where a logical property exists, enforced by a ratchet; Blade remains the rendering layer.
- **Actual behaviour:** tests/Unit/Ui/DesignSystemStylesheetScopeTest.php holds `test_the_stylesheet_uses_logical_properties_only`, a detector self-test (`test_the_physical_property_detector_actually_detects`) and a token-scope assertion. StoreAreaRtlPhysicalPropertiesTest adds `test_no_inline_physical_offset_anywhere_in_the_area`. The merchant admin remains Blade; no second design system was introduced.
- **Implementation:** public/css/store-syria-ds.css
- **Evidence:** tests/Unit/Ui/DesignSystemStylesheetScopeTest.php (read here); tests/Feature/Merchant/StoreAreaRtlPhysicalPropertiesTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-A1` — A — Design System Adoption

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Consistent typography and spacing"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A`
- **Expected behaviour:** Every merchant page draws type and spacing from the Store Syria design-system tokens rather than ad-hoc values.
- **Actual behaviour:** public/css/store-syria-ds.css carries the token scale; 26 <x-ss.*> Blade components exist under resources/views/components/ss/. Type-scale ratchets exist as tests (MerchantTypeScaleTest, DashboardTypeScaleTest, StoreAreaTypeScaleTest).
- **Implementation:** public/css/store-syria-ds.css; resources/views/components/ss/*
- **Evidence:** tests/Unit/Ui/MerchantTypeScaleTest.php, DashboardTypeScaleTest.php, StoreAreaTypeScaleTest.php; docs/development/phase-2/tools/browser-checks-p02.cjs
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-A2` — A — Design System Adoption

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Consistent cards, forms, buttons, tables, badges and alerts"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A`
- **Expected behaviour:** One component vocabulary for each of the six families, used by merchant screens.
- **Actual behaviour:** Measured in store-syria-ds.css: .ss-card 26 rules, .ss-table 37, .ss-btn 34, .ss-badge 8, .ss-alert 11, .ss-field 11. Components card/chip/stat/status-badge/panel/empty/switch exist as Blade components.
- **Implementation:** public/css/store-syria-ds.css; resources/views/components/ss/*
- **Evidence:** tests/Unit/Ui/SsButtonVariantTest.php, OrderTablesUseDesignSystemTest.php, FinanceTablesUseDesignSystemTest.php, StoreTablesInDesignSystemTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-A3` — A — Design System Adoption

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Unified page headers and breadcrumbs"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A`
- **Expected behaviour:** One breadcrumb and one page-header component used by every merchant screen; current page not a link; correct RTL separator.
- **Actual behaviour:** resources/views/components/ss/breadcrumb.blade.php and page-header.blade.php exist and are used across merchant views (e.g. page/index, taxes/index, plans/create). BreadcrumbContractTest asserts: no screen uses the host theme's class, exactly one item marked current, the current item is never a link, every link carries the DS class, the layout renders the one component.
- **Implementation:** resources/views/components/ss/breadcrumb.blade.php; resources/views/layouts/app.blade.php
- **Evidence:** tests/Unit/Ui/BreadcrumbContractTest.php (8 methods, read here); docs/development/phase-2/evidence/p2-01-14/breadcrumb-live-24-configurations.txt
- **Gap:** No before/after screenshots for this slice — the evidence is a 24-configuration measurement log.
- **Responsible:** Phase 02 (closed)
- **Next action:** None required; screenshots would close the Mandatory Visual Evidence gap (see P02-XC-02).

### `P02-A4` — A — Design System Adoption

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Arabic RTL and English LTR"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A`
- **Expected behaviour:** Every merchant surface renders correctly in both directions.
- **Actual behaviour:** browser-checks-p02.cjs drives both directions and asserts direction-sensitive geometry (e.g. 'first stat cell starts at the right edge under rtl'). Screenshot folders carry ar/en pairs for dashboard, products, orders, search, notifications, onboarding.
- **Implementation:** public/css/rtl-custom.css; public/css/store-syria-ds.css; layout direction switch
- **Evidence:** docs/development/phase-2/tools/browser-checks-p02.cjs; docs/development/phase-2/screenshots/* (ar/en pairs in 16 folders)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-A5` — A — Design System Adoption

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Light and dark themes"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A`
- **Expected behaviour:** Both themes legible and AA-contrast on every merchant surface.
- **Actual behaviour:** [data-ss-theme="dark"] blocks exist in store-syria-ds.css (including the .dropzone override that closed F76). A family of dark-contrast ratchets exists: DarkPageSurfaceTest, DarkModalSurfaceContrastTest, DarkTextUtilityContrastTest, DarkEditorAndPickerSurfaceTest, DarkTimelineSurfaceContrastTest.
- **Implementation:** public/css/store-syria-ds.css dark blocks
- **Evidence:** tests/Unit/Ui/Dark*Test.php (5 classes); screenshots in light/dark pairs across 16 folders
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-A6` — A — Design System Adoption

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Responsive desktop, tablet and mobile layouts"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A`
- **Expected behaviour:** Merchant screens usable at phone, tablet and desktop widths.
- **Actual behaviour:** browser-checks-p02.cjs declares WIDTHS = [360, 390, 414, 576, 768, 992, 1280, 1440] and runs its checks across them; PhonePageOverflowTest and ReportsFamilyPhoneLayoutTest pin phone-width behaviour.
- **Implementation:** public/css/custom.css, rtl-custom.css, store-syria-ds.css
- **Evidence:** docs/development/phase-2/tools/browser-checks-p02.cjs:25; tests/Unit/Ui/PhonePageOverflowTest.php, ReportsFamilyPhoneLayoutTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-A7` — A — Design System Adoption

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Keyboard navigation and accessibility"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A`
- **Expected behaviour:** Every interactive merchant surface reachable and operable by keyboard, with visible focus and a trap where modal.
- **Actual behaviour:** Tracked as a single contract under P2-01-20. Focus/keyboard tests exist: CommandPaletteFocusTrapTest, OffCanvasSidebarFocusTest, FocusIndicatorRestorationTest, SettingsTabRailKeyboardTest, FileUploadKeyboardReachabilityTest, ShellSearchAndFocusTest. Live log of 4 configurations recorded.
- **Implementation:** public/js/store-syria-ds.js; resources/views/components/ss/panel.blade.php, actionbar.blade.php
- **Evidence:** docs/development/phase-2/evidence/p2-01-20/keyboard-focus-live-4-configurations.txt; tests/Unit/Ui/{CommandPaletteFocusTrap,OffCanvasSidebarFocus,FocusIndicatorRestoration,SettingsTabRailKeyboard}Test.php
- **Gap:** Evidence is a measurement log, not before/after screenshots.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-A8` — A — Design System Adoption

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Clear loading, empty, success, validation and error states"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream A`
- **Expected behaviour:** All five states exist as design-system surfaces, including the two (loading, success) the 2026-10-25 audit found untracked.
- **Actual behaviour:** .ss-skeleton and .ss-btn[aria-busy="true"] rules exist in store-syria-ds.css (lines ~898 and ~1704); empty/validation/error components exist (empty.blade.php, error-summary.blade.php). TableLoadingStateTest, TableEmptyStatePresentationTest, DataTableEmptyStateTest, ValidationFeedbackVisibilityTest, TransientFeedbackContractTest all exist.
- **Implementation:** public/css/store-syria-ds.css; public/js/store-syria-ds.js; resources/views/components/ss/{empty,error-summary,progress}.blade.php
- **Evidence:** tests/Unit/Ui/TableLoadingStateTest.php, TableEmptyStatePresentationTest.php, TransientFeedbackContractTest.php; tests/Feature/Merchant/EmptyStateTest.php, ValidationFeedbackVisibilityTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-B1` — B — Merchant Workspace and Navigation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Workspace switcher with current-store visibility"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B`
- **Owner decisions:** getCurrentStore() semantics frozen by the master prompt; unchanged.
- **Expected behaviour:** The merchant always sees which store they are in and can switch without a state-changing GET.
- **Actual behaviour:** resources/views/partision/workspace-chip.blade.php exists and is rendered by the sidebar; User::switchableStores() supplies the list; the store-switch route was converted from GET to POST under P2-05-1/F12 and is ratcheted by StateChangingGetInventoryTest.
- **Implementation:** resources/views/partision/workspace-chip.blade.php; app/Models/User.php (switchableStores)
- **Evidence:** tests/Feature/Security/StateChangingGetInventoryTest.php; docs/development/phase-2/screenshots/p2-01-sidebar-nav/ (14 images)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-B2` — B — Merchant Workspace and Navigation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Clear navigation groups by merchant workflow"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B`
- **Expected behaviour:** Sidebar grouped by workflow, still honouring Menu::add() entitlement and Laratrust permissions.
- **Actual behaviour:** config/merchant-navigation.php defines zones; app/Helper/helper.php menuZones() builds them; resources/views/partision/menu-zones.blade.php renders them. The menu registry was converted from an HTML string to structured data (P2-01-10) with a DOM-tree parity harness that bites twice.
- **Implementation:** config/merchant-navigation.php; app/Helper/helper.php; resources/views/partision/menu-zones.blade.php, menu-tree.blade.php
- **Evidence:** tests/Support/Security/bin/verify-menu-render-parity.php (17 checks); tests/Unit/Ui/SidebarActiveStateAndIconographyTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-B3` — B — Merchant Workspace and Navigation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Collapsible sidebar"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B`
- **Expected behaviour:** The sidebar collapses to a rail and the choice persists.
- **Actual behaviour:** public/js/store-syria-nav.js implements the rail and stores its state in localStorage inside try/catch (reads can throw in a private window). Sidebar zones/rail markup in partision/sidebar.blade.php.
- **Implementation:** public/js/store-syria-nav.js; resources/views/partision/sidebar.blade.php
- **Evidence:** docs/development/phase-2/screenshots/p2-01-sidebar-nav/; browser-checks-p02.cjs
- **Gap:** Persistence is per browser (localStorage), not per employee — see P02-G5.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-B4` — B — Merchant Workspace and Navigation

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Improved header"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B (one of the 31 requirements the 2026-10-25 audit found tracked by no row)`
- **Owner decisions:** D-29.7 (owner, 2026-10-30, PHASE-02-DECISION-REGISTER.md:2566): the conservative header implementation is ACCEPTED FOR PHASE 02 SCOPE, conditional on the accessibility/responsiveness/language/no-regression tests continuing to pass, with the broader visual improvement moved to Phase 2.5. The owner added: 'This approval concerns the header scope only, and does not mean final acceptance of all of Phase 02.'
- **Expected behaviour:** The merchant header is on the design system, its controls have accessible names, and the store link opens safely.
- **Actual behaviour:** Two of three acceptance clauses are closed and tested: the mobile sidebar toggle (an <a> wrapping three divs, announced as bare 'link' on every merchant screen) now carries an aria-label, pinned by HeaderAccessibleNamesTest (4 tests, written failing first); rel=noopener is asserted on target=_blank links. The third clause is NOT met in the strong sense: D-25 Step 1 added `ss-appbar` ALONGSIDE `dash-header`, which stays, because dash.js/side-dash.js select #mobile-collapse inside it and the theme carries ~210 .dash-header rules. The partial is 322 lines with 10 `ss-` occurrences.
- **Implementation:** resources/views/partision/header.blade.php; public/css/store-syria-ds.css (ss-appbar)
- **Evidence:** tests/Unit/Ui/HeaderAccessibleNamesTest.php, HeaderContrastTokensTest.php, HeaderDropdownTriggerNamesTest.php, SharedHeaderDesignSystemScopeTest.php, MerchantHeaderStaysOnScreenTest.php
- **Gap:** The header's styling has NOT moved onto design-system tokens; it is an additive scope only. The ledger cell itself says so: 'THE STATUS CELL THEREFORE STAYS PARTIAL.'
- **Responsible:** Phase 2.5 — Premium Merchant Experience (owner decision)
- **Next action:** Carry the header restyle into Phase 2.5 as an explicit inherited item; do not report WS B4 as fully delivered in Phase 02 terms.

### `P02-B5` — B — Merchant Workspace and Navigation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Quick actions"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B (audit: MISSING on 2026-10-25)`
- **Owner decisions:** D-24a (owner, 2026-10-28) settled which create-actions belong in the palette; the row was deliberately held at PARTIAL until that decision existed rather than closed by assertion.
- **Expected behaviour:** A permission-aware quick-action surface reachable from anywhere; the host theme's own 'Quick Add' does not satisfy it.
- **Actual behaviour:** app/Services/MerchantQuickActions.php supplies four create-actions as a CONSTANT list (product, manual order, customer, coupon) rendered in the command palette's shortcuts region; the palette is included by layouts/app.blade.php so it is on every merchant screen. 31 target tests plus live checks across 6 screens x AR/EN. The ledger records that three deliberate bites did not bite at first because the page gate dominates, and the cases were reconstructed until each gate bit.
- **Implementation:** app/Services/MerchantQuickActions.php; resources/views/partision/command-palette.blade.php
- **Evidence:** tests/Feature/Security/MerchantQuickActionTargetsTest.php (31); docs/development/phase-2/tools/check-quick-actions-live.cjs; docs/development/phase-2/evidence/p2-01-18/
- **Gap:** The host theme's own 'Quick Add' control remains in partision/header.blade.php (removing it is shared-chrome work deferred with B4). Evidence is logs, not before/after screenshots.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-B6` — B — Merchant Workspace and Navigation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Accessible search/navigation controls"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B`
- **Expected behaviour:** Search and navigation controls carry explicit accessible names and are operable by keyboard.
- **Actual behaviour:** resources/views/partision/sidebar.blade.php:123-124 gives #sideBarsearch an explicit aria-label alongside the placeholder (the file comments record a live probe showing the placeholder alone was computing a name, so the fix is explicit-name robustness rather than a missing name). The brand link carries an aria-label. ShellSearchAndFocusTest and CommandPaletteFocusTrapTest pin the palette.
- **Implementation:** resources/views/partision/sidebar.blade.php; resources/views/partision/command-palette.blade.php
- **Evidence:** tests/Unit/Ui/ShellSearchAndFocusTest.php, CommandPaletteFocusTrapTest.php, IconOnlyControlNameTest.php; docs/development/phase-2/evidence/sidebar-search-name/
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-B7` — B — Merchant Workspace and Navigation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Persistent employee-level preferences"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B`
- **Expected behaviour:** A merchant employee's table/UI choices survive navigation and reload and are scoped to that employee.
- **Actual behaviour:** buildDataTable() in app/Helper/helper.php applies stateSave to all 68 DataTables from one shared helper (39 first-party + 29 inside vendored modules, so no packages/workdo file is edited). TablePreferencesTest and TableFilterMemoryTest exist; server-side per-employee filter memory is app/Services/TableFilterMemory.php.
- **Implementation:** app/Helper/helper.php; public/js/store-syria-ds.js; app/Services/TableFilterMemory.php
- **Evidence:** tests/Feature/Merchant/TablePreferencesTest.php, TableFilterMemoryTest.php; docs/development/phase-2/tools/check-table-prefs-live.cjs
- **Gap:** Device-local state (sort/length/column visibility) is per browser; only the filter memory is server-side per employee.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-B8` — B — Merchant Workspace and Navigation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Saved favorites and recent pages where appropriate"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B (audit: MISSING on 2026-10-25; same gap as G4)`
- **Owner decisions:** Owner decision 2026-10-27 (ledger P2-06-7): favourites are permanent per-employee preferences restored after login and from other devices; recents are short-lived within the session, not a browsing history. D-24d approved the migration under dev/test-only conditions.
- **Expected behaviour:** A merchant can mark pages as favourites and see recently visited ones, both permission-aware; favourites persist across devices, recents are session-scoped.
- **Actual behaviour:** app/Services/FavouritePages.php and RecentPages.php exist; app/Models/MerchantFavouritePage.php plus database/migrations/2026_10_27_000100_create_merchant_favourite_pages_table.php; MerchantPageShortcutController serves them into the command palette.
- **Implementation:** app/Services/{FavouritePages,RecentPages}.php; app/Http/Controllers/MerchantPageShortcutController.php; resources/views/partision/command-palette.blade.php
- **Evidence:** tests/Feature/Merchant/FavouritePagesTest.php; tests/Unit/Ui/FavouriteToggleStateContractTest.php
- **Gap:** The favourites table is a migration approved for development and test environments only (D-24d). On production, where no Phase 02 migration has been run, favourites cannot persist.
- **Responsible:** Owner — production migration authorisation
- **Next action:** Before release, decide whether merchant_favourite_pages is migrated in production; until then the feature is inert there.

### `P02-B9` — B — Merchant Workspace and Navigation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Responsive mobile navigation"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream B`
- **Expected behaviour:** The sidebar/navigation is legible and operable below desktop width.
- **Actual behaviour:** P2-01-13 fixed legibility below 1025px in public/css/custom.css and rtl-custom.css with 10 browser checks across 5 widths x 2 languages, bite-tested (revert → exactly 8 failures). OffCanvasSidebarFocusTest pins the off-canvas focus behaviour.
- **Implementation:** public/css/custom.css; public/css/rtl-custom.css; public/js/store-syria-nav.js
- **Evidence:** tests/Unit/Ui/OffCanvasSidebarFocusTest.php; browser-checks-p02.cjs; docs/development/phase-2/screenshots/p2-01-sidebar-nav/
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-C1` — C — Merchant Dashboard

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Store overview"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream C`
- **Expected behaviour:** A store overview region on the merchant home, honest about what it knows and absent when empty.
- **Actual behaviour:** P2-02-15 added the three regions the master prompt names and the page lacked (inventory alerts, store overview, important notifications). resources/views/dashboard/overview.blade.php holds them; DashboardMissingRegionsTest pins them.
- **Implementation:** resources/views/dashboard/overview.blade.php; app/Http/Controllers/HomeController.php
- **Evidence:** tests/Feature/Merchant/DashboardMissingRegionsTest.php; docs/development/phase-2/screenshots/p2-final-dashboard/ (49 images)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-C2` — C — Merchant Dashboard

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Sales and orders summary"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream C`
- **Owner decisions:** PRD-001 (label, referenced by the ledger; the defining register document is missing — see missing_sources).
- **Expected behaviour:** Sales/orders figures shown with their period, with sales, payments, settlements and profit kept distinct.
- **Actual behaviour:** The stat grid carries a period per figure; the order-value figure is labelled as gross order value and gated on 'Manage Order' (P2-02-10); the status breakdown partitions the total (P2-04-1, bites: old behaviour shows 1,272 against a total of 1,284).
- **Implementation:** resources/views/dashboard/overview.blade.php; app/Http/Controllers/HomeController.php
- **Evidence:** tests/Feature/Merchant/DashboardFigureHonestyTest.php, DashboardOrderValueTest.php; tests/Unit/Ui/DashboardOverviewOperatorGateTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-C3` — C — Merchant Dashboard

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Recent orders"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream C`
- **Expected behaviour:** A recent-orders card showing real rows.
- **Actual behaviour:** Present in overview.blade.php. The ledger records the honest failure that produced it: the two list cards had been built, screenshotted and signed off while they had never held a row, because the fixture left orders.product_id at '0'. Fixed and pinned.
- **Implementation:** resources/views/dashboard/overview.blade.php
- **Evidence:** tests/Feature/Merchant/DashboardBestSellersTest.php (4 tests, bitten three ways); database/seed-p2dev.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-C4` — C — Merchant Dashboard

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Pending operational tasks"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream C`
- **Expected behaviour:** A 'needs attention' worklist, absent when there is nothing to do.
- **Actual behaviour:** Implemented in overview.blade.php (P2-02-2) with a browser check asserting the block is ABSENT in the empty state rather than showing a permanent zero.
- **Implementation:** resources/views/dashboard/overview.blade.php; resources/views/components/ss/attention.blade.php
- **Evidence:** docs/development/phase-2/tools/browser-checks-p02.cjs; screenshots/p2-wsc-dashboard/*attention*
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-C5` — C — Merchant Dashboard

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Inventory alerts"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream C`
- **Expected behaviour:** Low/out-of-stock alerting on the dashboard, using the product list's own rule so the two cannot disagree.
- **Actual behaviour:** HomeController reuses ProductDataTable's own predicate (P2-02-3); P2-02-15 added the low-stock region via ProductDataTable::scopeToLow*; DashboardStockCountAgreementTest asserts the dashboard and the list agree.
- **Implementation:** app/Http/Controllers/HomeController.php; app/DataTables/ProductDataTable.php; resources/views/dashboard/overview.blade.php
- **Evidence:** tests/Feature/Merchant/DashboardStockCountAgreementTest.php; DashboardMissingRegionsTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-C6` — C — Merchant Dashboard

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Shortcuts to common actions"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream C`
- **Expected behaviour:** The merchant can reach common actions from the dashboard.
- **Actual behaviour:** Status counts link out (P2-02-4) and links/chip interactivity are dropped for principals the controller would refuse (P2-02-11: ungated staff get 0 links and 6 static chips). The quick-action surface (P02-B5) is reachable from the dashboard via the command palette.
- **Implementation:** resources/views/dashboard/overview.blade.php; resources/views/components/ss/chip.blade.php
- **Evidence:** tests/Feature/Merchant/DashboardStatusChipLinkTest.php; browser-checks-p02.cjs; tests/Feature/Security/MerchantQuickActionTargetsTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-C7` — C — Merchant Dashboard

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Important store notifications"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream C`
- **Expected behaviour:** Important notifications surfaced on the dashboard without a second polling feed.
- **Actual behaviour:** overview.blade.php:323 renders a [data-ss-notification-digest] section that is hidden when the feed is empty and reuses the header bell's single per-page fetch (merchant.notifications.feed) rather than adding a second feed — the file states that reasoning inline.
- **Implementation:** resources/views/dashboard/overview.blade.php; app/Http/Controllers/MerchantNotificationController.php
- **Evidence:** resources/views/dashboard/overview.blade.php:301-337 (read here); tests/Feature/Merchant/DashboardMissingRegionsTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-C8` — C — Merchant Dashboard

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Clear date range and data state" (with "Do not invent financial metrics", "Do not display unverified profitability", "Preserve differences between sales, payments, settlements, and profit")
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream C`
- **Expected behaviour:** Every figure carries its period; no profitability figure; honest unavailable states.
- **Actual behaviour:** Browser checks assert every stat carries a period and that no 'revenue'/'profit' claim appears, with a disclaimer present (P2-02-1, P2-02-5). The dashboard chart was stopped from serving platform data to merchant staff (P2-02-12), verified by a branch-level harness bitten three ways.
- **Implementation:** resources/views/dashboard/overview.blade.php; app/Http/Controllers/HomeController.php
- **Evidence:** tests/Support/Security/bin/verify-order-chart-operator-branch.php (9 checks); tests/Feature/Merchant/DashboardFigureHonestyTest.php; browser-checks-p02.cjs
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D1` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Modern product list"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Expected behaviour:** A design-system product list, including row density the merchant can choose and that persists.
- **Actual behaviour:** buildDataTable/buildDataTableColumn in app/Helper/helper.php plus components/datatable.blade.php; row density shipped under P2-03-10 with RowDensityTest and dedicated screenshots.
- **Implementation:** app/Helper/helper.php; resources/views/components/datatable.blade.php; public/css/store-syria-ds.css
- **Evidence:** tests/Feature/Merchant/RowDensityTest.php; docs/development/phase-2/screenshots/p2-03-density/ (8); docs/development/phase-2/evidence/p2-03-1/
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D10` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Validation summary and inline errors"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Owner decisions:** D-03 (F70) approved the validation/error-surfacing work.
- **Expected behaviour:** A focusable validation summary plus inline field errors.
- **Actual behaviour:** resources/views/components/ss/error-summary.blade.php is live on both product forms; P2-01-9 drives the summary's focus move in a browser.
- **Implementation:** resources/views/components/ss/error-summary.blade.php; public/js/store-syria-ds.js
- **Evidence:** tests/Feature/Merchant/ValidationFeedbackVisibilityTest.php, ValidationRefusalNamesEveryFieldTest.php; docs/development/phase-2/screenshots/p2-wsf-validation/ (32)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D11` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Sticky save controls"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Expected behaviour:** Save reachable without scrolling back up a long form.
- **Actual behaviour:** ss-actionbar with scroll-padding-block-end in .ss-has-actionbar; the need was measured, not asserted — the only Save was #submit-all in the page header, sitting at y = -1175 at 1440px and y = -3131 at 390px when scrolled to the bottom of the create form.
- **Implementation:** resources/views/components/ss/actionbar.blade.php; public/css/store-syria-ds.css
- **Evidence:** docs/development/phase-2/tools/check-product-editor-live.cjs; browser-checks-p02.cjs (21 interactive checks)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D12` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Unsaved-change detection"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Expected behaviour:** A dirty-state guard that arms on real edits.
- **Actual behaviour:** data-ss-dirty-track plus a beforeunload guard in public/js/store-syria-ds.js, driven in a browser: armed by TYPING and — the case that matters — NOT armed by focus alone.
- **Implementation:** public/js/store-syria-ds.js
- **Evidence:** docs/development/phase-2/tools/browser-checks-p02.cjs (P2-01-9 interactive checks)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D13` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Concurrent-edit conflict detection"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Expected behaviour:** A stale edit is refused without losing the other editor's work, and no migration is required.
- **Actual behaviour:** ProductController::update compares an ss_last_seen_at token (updated_at is the token, so no schema change). ProductConcurrentEditTest covers 5 cases including a stale token being refused with A's price and name surviving; bite-tested (disabling the comparison fails exactly the stale-token case). The token is deliberately opt-in so the Flutter app and API, which post without it, keep working.
- **Implementation:** app/Http/Controllers/ProductController.php; resources/views/product/edit.blade.php
- **Evidence:** tests/Feature/Merchant/ProductConcurrentEditTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D14` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Record preview side panel"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Expected behaviour:** A quick product preview in a side panel, authorised server-side.
- **Actual behaviour:** ProductController::product_preview with its own route and panel partial; ProductPreviewAuthorizationTest covers 8 cases including cross-tenant refusal, a same-tenant staff member refused without Manage Products and admitted once granted, anonymous refused, and a non-integer id refused rather than coerced.
- **Implementation:** app/Http/Controllers/ProductController.php; resources/views/product/partials/preview.blade.php; routes/web.php
- **Evidence:** tests/Feature/Merchant/ProductPreviewAuthorizationTest.php (named in ledger; class present in tests tree)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D2` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Fast search and filters"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Expected behaviour:** Real filters on the product list (status/stock/category/variants), carried in the URL.
- **Actual behaviour:** ProductDataTable::applyFilters plus resources/views/product/partials/filters.blade.php. The ledger records that the list previously had no filters at all beyond DataTables' free-text box.
- **Implementation:** app/DataTables/ProductDataTable.php; resources/views/product/partials/filters.blade.php; ProductController::index
- **Evidence:** tests/Feature/Merchant/ProductListFilterTest.php; docs/development/phase-2/tools/check-product-filters-live.cjs
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D3` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Saved table preferences"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Expected behaviour:** The merchant's table preferences persist.
- **Actual behaviour:** Same mechanism as B7: one change in buildDataTable() reaches all 68 tables; filter memory is server-side per employee.
- **Implementation:** app/Helper/helper.php; app/Services/TableFilterMemory.php
- **Evidence:** tests/Feature/Merchant/TablePreferencesTest.php, TableFilterMemoryTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D4` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Clear product status and stock indicators"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D (audit: PARTIAL — a defect fix with no requirement row)`
- **Expected behaviour:** Status and stock distinguishable without colour, carrying their rule, agreeing with the list's own predicate.
- **Actual behaviour:** ProductDataTable gained trackedStockState(), stockFallbackThreshold() and a stock_status column (P2-03-9); ProductStockIndicatorTest and ProductGridBadgeContrastTest pin behaviour and contrast.
- **Implementation:** app/DataTables/ProductDataTable.php; app/Support/*
- **Evidence:** tests/Feature/Merchant/ProductStockIndicatorTest.php, ProductGridBadgeContrastTest.php; tests/Feature/Merchant/DashboardStockCountAgreementTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D5` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Full-page product editor"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Owner decisions:** D-01 (products.cost_price migration approved, dev/test) unblocked CREATE.
- **Expected behaviour:** Create and edit are full-page forms that really save, with no field lost.
- **Actual behaviour:** product/create.blade.php and edit.blade.php carry the sticky action bar, validation summary and dirty tracking; the sticky Save proxies a click to the existing #submit-all rather than adding a second submit path (which would bypass the concurrency token). Field inventory asserted before/after: create 45→45, edit 48→48. End-to-end UPDATE and CREATE both driven live (9/9) after the parked products.cost_price migration was approved (D-01/F58).
- **Implementation:** resources/views/product/{create,edit}.blade.php; public/js/store-syria-ds.js (wireClickProxy)
- **Evidence:** docs/development/phase-2/tools/check-product-editor-live.cjs; tests/Feature/Merchant/ProductCreateSaveReentrancyTest.php, ProductUpdateRefusalPersistsNothingTest.php; screenshots/p2-03-products/ (28)
- **Gap:** The ledger cell still reads PARTIAL; its stated remainders (contextual help, status/stock indicators, media) are each DONE or owner-deferred elsewhere, so the cell is stale in the conservative direction.
- **Responsible:** Phase 02 (closed)
- **Next action:** Correct the stale PARTIAL on ledger row P2-03-3 so it does not read as an open gap.

### `P02-D6` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Basic and advanced field organization"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D (audit: MISSING on 2026-10-25)`
- **Expected behaviour:** Everyday fields separated from advanced ones without hiding any existing field; keyboard reachable and announced.
- **Actual behaviour:** resources/views/components/ss/advanced-fields.blade.php used by product create and edit; AdvancedFieldsDisclosureTest pins the disclosure.
- **Implementation:** resources/views/components/ss/advanced-fields.blade.php; resources/views/product/{create,edit}.blade.php
- **Evidence:** tests/Feature/Merchant/AdvancedFieldsDisclosureTest.php
- **Gap:** The Flutter product editor is still one flat run (parity gap G6) — see P02-K9.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-D7` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Images and media workflow"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Owner decisions:** D-06 (owner, 2026-10-26): gallery image reorder DEFERRED to Phase 03 with full parity across storefront, web, Flutter and the WorkDo add-ons; explicitly recorded as a scope-limited deferral, with no unused sort_order column and no web-only ordering. D-26 (owner, 2026-10-29): per-variant media approved for Phase 02 (built); Bulk Edit Across Combinations assigned to Phase 04.
- **Expected behaviour:** Upload, deletion, primary image, validation errors and per-variant media work and are verified by driving them.
- **Actual behaviour:** Four of the owner's five closing conditions verified by driving (upload, deletion, primary image, validation errors); media driven 17/17 with the client now refusing a GIF before upload and reporting server refusals by name. The two items the ledger left open are now closed in code: F76 (.dropzone white in both themes) has a dark override at store-syria-ds.css:5069+ pinned by DarkEditorAndPickerSurfaceTest, and the missing `accept` attributes are pinned by UploadFieldAcceptContractTest ('every named file field advertises the server's own list').
- **Implementation:** app/Services/UploadLimits.php; app/Http/Controllers/ProductController.php; resources/views/product/{create,edit}.blade.php
- **Evidence:** tests/Unit/Ui/UploadFieldAcceptContractTest.php, DarkEditorAndPickerSurfaceTest.php (both read here); docs/development/phase-2/tools/check-gallery-upload-feedback-live.cjs; tests/Unit/Merchant/UploadLimitsTest.php
- **Gap:** Gallery image REORDER is not implemented and is not a Phase 02 deliverable; bulk edit across variant combinations is not implemented.
- **Responsible:** Phase 03 (reorder), Phase 04 (bulk edit) — by owner decision
- **Next action:** Carry D-06's reorder into the Phase 03 requirement set so it is not lost at phase boundary.

### `P02-D8` — D — Product Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Existing variants/options support"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D`
- **Owner decisions:** D-09/D-16 (owner, 2026-10-26) approved design A1. D-20 is recorded as PARTIAL for the narrowing-an-option-set case: refusal and blocking implemented, the no-loss alternative analysed and NOT built.
- **Expected behaviour:** Existing variant/option behaviour preserved and correct — no silent data loss.
- **Actual behaviour:** Design A1 was approved (D-16) and implemented, closing four real defects: F82 (a variant price edit silently discarded), F83 (rebuild hard-deleting variants and zeroing prices), F84 and F105 (an ordinary save zeroing 11 of 12 variant prices). ProductVariantPersistenceTest, ProductVariantOrdinarySaveGuardTest and VariantCombinationVocabularyTest pin it.
- **Implementation:** app/Http/Controllers/ProductController.php; resources/views/product/attribute_combinations*.blade.php
- **Evidence:** tests/Feature/Merchant/ProductVariantPersistenceTest.php, ProductVariantOrdinarySaveGuardTest.php, VariantFieldLabelAssociationTest.php; docs/development/phase-2/P2-03-4-VARIANT-PERSISTENCE-DECISION.md
- **Responsible:** Phase 02 (closed) with D-20's no-loss alternative open
- **Next action:** Track D-20's unbuilt no-loss alternative into a later phase rather than letting it close with Phase 02.

### `P02-D9` — D — Product Management Experience

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Contextual help"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream D (audit: MISSING on 2026-10-25; same gap as I2)`
- **Owner decisions:** None found.
- **Expected behaviour:** Help attached to the field it is about via aria-describedby, in both languages, on the merchant's forms.
- **Actual behaviour:** Measured here: resources/views/components/ss/field-help.blade.php is used by exactly three forms — product/create.blade.php, product/edit.blade.php and customer/create.blade.php. The ledger row P2-06-10 says so itself: 'DONE on the product editor; the other screens remain.'
- **Implementation:** resources/views/components/ss/field-help.blade.php; product/{create,edit}, customer/create
- **Evidence:** tests/Feature/Merchant/ContextualFieldHelpTest.php
- **Gap:** Every other merchant form (orders, categories, attributes, staff, settings, shipping, taxes, coupons) has no contextual field help. No owner decision defers this.
- **Responsible:** Phase 2.5 or a later merchant-experience slice
- **Next action:** Either extend field-help to the remaining merchant forms or obtain an explicit owner decision scoping it to the product and customer forms.

### `P02-E1` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Improved default order table"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E`
- **Expected behaviour:** The order list is on the design system with correct status tone and row actions.
- **Actual behaviour:** OrderDataTable plus app/Support/OrderStatusTone.php and order/action.blade.php; F19 fixed (the list no longer renders the Unix epoch as a date — Utility::dateFormat() passed strtotime(null)=false into date()).
- **Implementation:** app/DataTables/OrderDataTable.php; app/Support/OrderStatusTone.php; resources/views/order/action.blade.php
- **Evidence:** tests/Feature/Merchant/OrderStatusDateTest.php (4 cases through the real yajra AJAX leg); tests/Unit/Ui/OrderTablesUseDesignSystemTest.php, OrderListControlNamesAndContrastTest.php; docs/development/phase-2/tools/check-row-actions-live.cjs
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-E10` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Better printing and export UI where already supported"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E (audit: MISSING on 2026-10-25)`
- **Owner decisions:** D-24b (owner, 2026-10-28): 'APPROVED: KEEP WORKDO.' The absence of a new first-party invoice preview is explicitly NOT a Phase 02 shortfall; any further preview work is deferred to a later phase.
- **Expected behaviour:** Shipping label, receipt, invoice preview and exports are reachable, permission-gated and on the design system.
- **Actual behaviour:** Shipping label (routes/web.php:1601), receipt (:1697) and the order/report exports (order.export, reports.export and six siblings) exist and are gated by OrderDocumentAccessGuard. Export control presentation is pinned by tests.
- **Implementation:** routes/web.php; app/Http/Controllers/OrderController.php; app/Support/OrderDocumentAccessGuard.php
- **Evidence:** tests/Unit/Ui/ReportExportControlContractTest.php; tests/Feature/Merchant/OrderExportColumnAlignmentTest.php, ReportExportFailureFeedbackTest.php; tests/Feature/Security OrderDocumentAccess tests
- **Gap:** No first-party invoice preview. The existing preview is vendored (packages/workdo/AutomaticOrderPrinting/), which Phase 02 may not edit.
- **Responsible:** Later phase (owner decision D-24b)
- **Next action:** None in Phase 02; carry a first-party invoice preview as an explicitly deferred item.

### `P02-E11` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** RULE: "No editing order products or quantities after creation"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E, approved order rules (audit: MISSING — no row, no guard test)`
- **Owner decisions:** ORD-001 is cited by the ledger as forbidding it outright; the defining register document is missing (see missing_sources).
- **Expected behaviour:** A server-side guard, not a hidden control: an attempt to change order lines or quantities after creation is refused.
- **Actual behaviour:** OrderLineImmutabilityTest (read here) asserts the fixture really holds the lines it claims, that no order endpoint applies posted line items, that lines survive a whole sequence of legitimate changes, and that no handler mass-assigns request data into an order.
- **Implementation:** app/Http/Controllers/OrderController.php; app/Models/Order.php
- **Evidence:** tests/Feature/Security/OrderLineImmutabilityTest.php (4 test methods, read here)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-E12` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** RULE: "Only authorized delivery and internal note changes when allowed"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E, approved order rules (audit: MISSING)`
- **Expected behaviour:** Delivery assignment and order notes are writable only by a principal holding the matching permission and owning the store.
- **Actual behaviour:** OrderAssignPermissionTest (read here): a merchant without Manage Order cannot assign their own order; the same principal succeeds once granted; the platform operator may assign without holding the permission (the operator-first ordering this codebase requires). Note authorship and visibility are pinned separately.
- **Implementation:** app/Http/Controllers/OrderController.php; app/Policies/OrderNotePolicy.php
- **Evidence:** tests/Feature/Security/OrderAssignPermissionTest.php (3 methods, read here); tests/Feature/Merchant/OrderNoteAuthorTest.php, OrderNoteVisibilityTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-E13` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** RULE: "Product corrections through cancellation and linked replacement orders"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E, approved order rules (audit: MISSING; later the single BLOCKED item in the 2026-10-30 re-derivation)`
- **Owner decisions:** D-07 (minimum safe path approved in Phase 02), D-15 (owner, 2026-10-26: conditional approval with nine binding conditions, including 'do not treat the original order as having consumed stock without evidence' and migration in isolated dev/test only), D-32 (owner, 2026-10-31: identical products, quantities and prices only; different-item replacement is Phase 04 and this is not approval of new refund, settlement or stock rules).
- **Expected behaviour:** The UI offers no in-place product correction; it offers cancel-and-replace, and the replacement is linked to the original, with no duplicated payment or stock movement.
- **Actual behaviour:** app/Services/OrderReplacement::cancelAndReplace() builds the replacement from the original's own product_json (identical lines), refuses collected states by ALLOWLIST, refuses a second replacement per original, and runs in one transaction. It is reachable: routes/web.php:1611 POST order-replace/{id} → OrderController::order_replace (:1782), behind the existing OrderPolicy::updateStatus gate with no new permission invented. orders.replaced_order_id plus replacedOrder()/replacementOrder() relations exist. The stock-evidence prerequisite that previously blocked it is wired: AppliesCartStockChanges.php:190 now calls StockMovement::attributeToOrder() in the production path (this was F237 — the guard had been inert).
- **Implementation:** app/Services/OrderReplacement.php; app/Http/Controllers/OrderController.php::order_replace; database/migrations/2026_10_31_000300_add_replaced_order_id_to_orders_table.php
- **Evidence:** tests/Feature/Commerce/OrderReplacementTest.php (29 methods incl. 'the pair moves the stock once and the lines say why', 'a replayed call produces no second replacement', 'a dispatched original is refused and nothing is written'); tests/Feature/Merchant/OrderReplacementEntryPointTest.php (9); tests/Feature/Commerce/StockAttributionTest.php; tests/Support/Security/bin/verify-order-replacement-concurrency-on-mysql.php; screenshots/e13-order-replace/ (19)
- **Gap:** TWO REAL LIMITS. (1) The linking migration is approved for development and test environments only (D-15 condition 9), and OrderReplacement::available() checks Schema::hasColumn, so on production the operation is INERT. (2) D-15 requirement E — collected, partial or unverifiable payments — is handled by refusal, not by a settlement path; no refund to a customer is possible anywhere in the codebase, which is why the automatic path is refused for those cases.
- **Responsible:** Owner — production migration authorisation; Phase 04 — different-item replacement
- **Next action:** Record explicitly that E13 is implemented but production-inert until the owner authorises the replaced_order_id migration.

### `P02-E14` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** RULE: "No duplication of payments or inventory movements"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E, approved order rules (audit: MISSING)`
- **Owner decisions:** D-31 (fail-closed financial fix) and D-33 (Benefit and Flutterwave deferred out of Phase 02 scope) bound what was in scope for the payment half.
- **Expected behaviour:** No path produces a second payment row or a second stock movement for one event, cancellation and replacement included.
- **Actual behaviour:** A family of idempotency tests exists over the real writers: WebCheckoutIntakeIdempotencyTest, StorefrontOrderIntakeIdempotencyTest, PosSaleIdempotencyTest, GatewayReferenceIdempotencyTest, PaymeraCallbackIdempotencyTest, RefundStockIdempotencyTest, WalletChangeIdempotencyTest, plus GatewayReplayGuardCensusTest. The replacement pair's net stock movement is asserted as -N, not -2N. The 2026-10-31 handoff also records that the earlier F220 census was wrong in all four of its numbers (Order::create had no left anchor and matched PlanOrder::create) and was corrected.
- **Implementation:** app/Services/{OrderReplacement,ProductStockService,StockMovement,OrderFinancialService}.php; app/Http/Controllers/Concerns/{AppliesCartStockChanges,RestoresCancelledOrderStock}.php
- **Evidence:** tests/Feature/Commerce/*IdempotencyTest.php (8 classes); GatewayReplayGuardCensusTest.php; OrderReplacementTest::test_the_pair_moves_the_stock_once_and_the_lines_say_why
- **Gap:** The ledger's own wording is 'every REACHABLE customer-order writer' — reachability, not exhaustiveness, is the claim.
- **Responsible:** Phase 02 (closed) with D-33's two providers deferred
- **Next action:** None in Phase 02.

### `P02-E2` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Optional Kanban presentation"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E`
- **Expected behaviour:** An optional board view of orders that respects permissions and order rules.
- **Actual behaviour:** Route `order-kanban` → OrderController::order_kanban_view (routes/web.php:1312) renders order/kanban.blade.php with kanban-card partial and .ss-board* styles.
- **Implementation:** app/Http/Controllers/OrderController.php; resources/views/order/kanban.blade.php; public/css/store-syria-ds.css (.ss-board)
- **Evidence:** tests/Feature/Merchant/OrderKanbanTest.php, OrderKanbanMoveTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-E3` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Saved views and filters"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E (audit: PARTIAL — filters shipped, SAVED VIEWS had no row)`
- **Owner decisions:** D-24d (owner, 2026-10-28) approved four migrations with conditions, for development and test environments only.
- **Expected behaviour:** A named set of filters a merchant can save, reuse and share.
- **Actual behaviour:** app/Models/SavedView.php, database/migrations/2026_10_28_000003_create_saved_views_table.php and SavedViewController with store/apply/destroy routes (routes/web.php:1320-1322). Sharing was already satisfied because P2-04-8 made every filter combination a URL.
- **Implementation:** app/Models/SavedView.php; app/Http/Controllers/SavedViewController.php; migration 2026_10_28_000003
- **Evidence:** tests/Feature/Merchant/SavedViewInterfaceTest.php; tests/Feature/Merchant/OrderListFilterTest.php
- **Gap:** The ledger marks this 'DONE — dev/test migration only'. The saved_views table has not been migrated in production, so the feature is inert there.
- **Responsible:** Owner — production migration authorisation
- **Next action:** Include saved_views in whatever production migration authorisation precedes release.

### `P02-E4` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Quick order preview"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E`
- **Expected behaviour:** A read-only order preview panel carrying its own tenant predicate derived from the authenticated principal, not from an encrypted id.
- **Actual behaviour:** OrderController::order_preview with its own route, its own store predicate, and an OrderDocumentAccessGuard::TARGETS entry. OrderPreviewAuthorizationTest covers 9 cases (cross-tenant, per-permission, anonymous, non-integer ids) and measures the two controls separately.
- **Implementation:** app/Http/Controllers/OrderController.php; resources/views/order/partials/preview.blade.php; app/Support/OrderDocumentAccessGuard.php
- **Evidence:** tests/Feature/Merchant/OrderPreviewAuthorizationTest.php; screenshots/p2-04-orders/ (24)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-E5` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Full order detail page"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E`
- **Owner decisions:** D-25 (shared merchant chrome scope) authorised the restyle in three steps, all executed.
- **Expected behaviour:** A complete, authorised, design-system order detail page.
- **Actual behaviour:** order/view.blade.php restyled under D-25 Step 3; the earlier blocker (Order::order_detail() reaching Order::find() with no tenant predicate on a forgeable Crypt id) is covered by OrderDocumentAccessGuard with 'order-view/{id}' in TARGETS and cross-tenant data sets in the access test.
- **Implementation:** resources/views/order/view.blade.php; app/Support/OrderDocumentAccessGuard.php
- **Evidence:** tests/Feature/Merchant/OrderDetailTest.php, OrderDetailContractTest.php, OrderDetailControlNamesTest.php; tests/Unit/Ui/OrderDetailShellContractTest.php; screenshots/p2-04-detail/ (16)
- **Gap:** The guard keys on $route->uri(), so any NEW route reaching order_detail() needs its own TARGETS entry and test case — a standing trap, documented.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-E6` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Distinct order, payment, fulfilment and shipping status presentation"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E (audit: PARTIAL — the four-way split was not a row)`
- **Expected behaviour:** The four kinds of status are presented as different things, not collapsed into one badge.
- **Actual behaviour:** Read here: order/partials/filters.blade.php groups the two non-fulfilment values under an optgroup labelled 'Recorded in the same field, but not fulfilment states' (delivered_status holds nine values; 7 is Partially Paid, 8 is Pre Order); order/partials/preview.blade.php states three readings — fulfilment, payment and order type — explicitly.
- **Implementation:** resources/views/order/partials/*; app/Http/Controllers/HomeController.php status constants
- **Evidence:** resources/views/order/partials/{filters,preview}.blade.php (read here); tests/Feature/Merchant/OrderStatusLabelTest.php, PaymentTypeDisplayTest.php; tests/Unit/Ui/OrderGridStatusLabelTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-E7` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Permission-aware actions"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E (audit: MISSING on 2026-10-25)`
- **Expected behaviour:** Every order action is hidden AND refused for a principal who may not perform it — hiding alone is not the requirement.
- **Actual behaviour:** Enforced through OrderPolicy and mayUseOrderScreen; a census test asserts the hidden-and-refused pair per action.
- **Implementation:** app/Http/Controllers/OrderController.php; app/Policies/OrderPolicy.php; resources/views/order/action.blade.php
- **Evidence:** tests/Feature/Merchant/OrderActionPermissionCensusTest.php; tests/Feature/Security/AdminApiOrderWritePermissionTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-E8` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Clear manual order entry workflow where supported"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E (audit: MISSING on 2026-10-25)`
- **Owner decisions:** D-24d / D-24d-i (owner, 2026-10-28) approved orders.order_source with five recorded decisions, for dev/test only.
- **Expected behaviour:** The manual/POS order path is on the design system and its difference from a storefront order is visible to the merchant.
- **Actual behaviour:** Two manual paths already existed (POS under Route::resource('pos') gated on Manage Pos, and the order form); neither could be told apart from a storefront order. orders.order_source was added (migration 2026_10_28_000001) and is written by the order writers, with a writer census pinning that no writer forgets it.
- **Implementation:** database/migrations/2026_10_28_000001_add_order_source_to_orders_table.php; app/Http/Controllers/OrderController.php; POS path
- **Evidence:** tests/Feature/Merchant/OrderSourceAttributionTest.php; tests/Unit/Database/OrderSourceWriterCensusTest.php
- **Gap:** Dev/test migration only — on production, orders.order_source does not exist, so the distinction is not visible there. The Flutter app receives order_source but does not display it (parity gap G8).
- **Responsible:** Owner — production migration authorisation; Flutter display is a later slice
- **Next action:** Carry G8 (app does not show order_source) forward as an explicit open parity item.

### `P02-E9` — E — Order Management Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Operational \"Needs Attention\" center"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream E (audit: PARTIAL — the dashboard block does not satisfy it)`
- **Expected behaviour:** An order-level attention surface, distinct from the dashboard block, naming what needs doing and linking to it.
- **Actual behaviour:** OrderController::index/orderAttentionCounts feed an order-level attention surface; OrderAttentionCentreTest pins it.
- **Implementation:** app/Http/Controllers/OrderController.php; resources/views/order/index.blade.php
- **Evidence:** tests/Feature/Merchant/OrderAttentionCentreTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F-PROSE-01` — F — Reusable Forms and Record Panels (prose requirement)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Preserve existing AJAX modal contracts during migration."
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F, closing sentence (audit: found by reading the prose, not the bullets)`
- **Expected behaviour:** Every data-ajax-popup caller still works after a screen is migrated; a ratchet counts them so a migration cannot quietly drop one.
- **Actual behaviour:** AjaxPopupContractRatchetTest exists as that ratchet; the ledger records the practice it encodes (P2-04-5 added the side panel BESIDE the modal rather than replacing it).
- **Implementation:** resources/views/**/action.blade.php; public/js/custom.js
- **Evidence:** tests/Unit/Ui/AjaxPopupContractRatchetTest.php; tests/Unit/Ui/ActionPartialContractTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F1` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Full-page editing for complex forms"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F`
- **Expected behaviour:** Complex records are edited on a full page, not in a modal.
- **Actual behaviour:** The product editor is the reference implementation (see P02-D5); order detail is a full page.
- **Implementation:** resources/views/product/{create,edit}.blade.php; resources/views/order/view.blade.php
- **Evidence:** docs/development/phase-2/tools/check-product-editor-live.cjs; tests/Unit/Ui/OrderDetailShellContractTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F2` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Side panels for quick previews and simple editing"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F`
- **Expected behaviour:** One side-panel surface with correct focus and scroll behaviour, used for previews.
- **Actual behaviour:** components/ss/panel.blade.php with .ss-panel styles; driven in a browser by 21 interactive checks — focus trap 8/8, Esc, scroll lock, focus return to trigger, RTL panel edge.
- **Implementation:** resources/views/components/ss/panel.blade.php; public/js/store-syria-ds.js
- **Evidence:** docs/development/phase-2/tools/browser-checks-p02.cjs (P2-01-9); tests/Unit/Ui/PanelStringContractTest.php; screenshots/p2-01-components/
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F3` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Dialogs for confirmations"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F (audit: MISSING on 2026-10-25)`
- **Expected behaviour:** One confirmation component, preserving the existing show_confirm behaviour.
- **Actual behaviour:** resources/views/components/ss/confirm-dialog.blade.php exists; ConfirmationDialogContractTest and ConfirmDialogButtonContrastTest pin shape and contrast.
- **Implementation:** resources/views/components/ss/confirm-dialog.blade.php; public/js/custom.js (show_confirm preserved)
- **Evidence:** tests/Unit/Ui/ConfirmationDialogContractTest.php, ConfirmDialogButtonContrastTest.php, ModalFooterButtonContrastTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F4` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "No confusing nested modal workflows"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F (audit: MISSING — no row, no check)`
- **Owner decisions:** D-24c (owner, 2026-10-28) states the nested-modal rule as binding.
- **Expected behaviour:** A ratchet asserting no merchant screen opens a modal from inside a modal.
- **Actual behaviour:** tests/Unit/Ui/AjaxPopupContractRatchetTest.php is the only test in the tree matching 'nested modal'; it is the ratchet over data-ajax-popup callers, and the owner stated the rule itself as D-24c ('Preserve Existing Contracts, Eliminate Nested User Experience').
- **Implementation:** resources/views/**; public/js/custom.js
- **Evidence:** tests/Unit/Ui/AjaxPopupContractRatchetTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F5` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Keyboard and focus management"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F`
- **Expected behaviour:** Focus managed as one contract across panel, action bar, dialogs and the palette, not per component.
- **Actual behaviour:** Same contract as P02-A7, tracked under P2-01-20; focus-return-to-trigger and trap behaviour driven live.
- **Implementation:** public/js/store-syria-ds.js
- **Evidence:** docs/development/phase-2/evidence/p2-01-20/keyboard-focus-live-4-configurations.txt; tests/Unit/Ui/FocusIndicatorRestorationTest.php, CommandPaletteFocusTrapTest.php; screenshots/f251-focus/
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F6` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Unsaved-change protection"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F`
- **Expected behaviour:** A shared dirty-state guard available to any merchant form.
- **Actual behaviour:** Same mechanism as P02-D12 (data-ss-dirty-track + beforeunload), implemented in the shared DS script rather than per form.
- **Implementation:** public/js/store-syria-ds.js
- **Evidence:** docs/development/phase-2/tools/browser-checks-p02.cjs
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F7` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Reliable field validation"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F`
- **Owner decisions:** F142's fix was taken on an owner decision (2026-10-27) with the impact measured gradually.
- **Expected behaviour:** Validation that actually runs and names every refused field.
- **Actual behaviour:** A family of 'refusal names every field' tests exists (ValidationRefusalNamesEveryFieldTest, SettingsRefusalNamesEveryFieldTest, CommerceSettingsRefusalNamesEveryFieldTest, ContentAndIntegrationRefusalNamesEveryFieldTest, StoreAndStaffRefusalNamesEveryFieldTest, ModalFormRefusalFeedbackTest). This requirement is where F142 was found — the payment screen's required-field validation had never run because processGateway() discarded validateGatewayFields()'s return.
- **Implementation:** app/Http/Controllers/**; resources/views/components/ss/error-summary.blade.php
- **Evidence:** tests/Feature/Merchant/*RefusalNamesEveryField*Test.php (5 classes); ModalFormRefusalFeedbackTest.php; tests/Unit/Ui/PaymentGatewayFieldContractTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-F8` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Concurrent edit/version conflict handling"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F`
- **Expected behaviour:** A version-conflict mechanism usable by merchant forms, whose refusal shape does not break existing clients.
- **Actual behaviour:** As P02-D13. The refusal returns ['flag' => 'error', 'msg' => …], the shape ProductController::update already returns, so no new response shape is introduced for any client.
- **Implementation:** app/Http/Controllers/ProductController.php; resources/views/product/edit.blade.php
- **Evidence:** tests/Feature/Merchant/ProductConcurrentEditTest.php (5 cases, bite-tested)
- **Gap:** Implemented on the product editor only; it is not yet a shared contract other merchant forms adopt.
- **Responsible:** Phase 2.5 / later for breadth
- **Next action:** If other complex forms gain concurrent editing, reuse the ss_last_seen_at token rather than inventing a second mechanism.

### `P02-F9` — F — Reusable Forms and Record Panels

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Accessible error messages"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream F`
- **Expected behaviour:** Error messages reachable and announced to assistive technology.
- **Actual behaviour:** The validation summary is focusable and its focus move is driven in a browser; transient feedback is announced via ss_announce_transient()/announceLive; toast contrast and persistence pinned.
- **Implementation:** resources/views/components/ss/error-summary.blade.php; public/js/custom.js; public/js/store-syria-ds.js
- **Evidence:** tests/Unit/Ui/TransientFeedbackContractTest.php, ToastContrastTest.php, ToastErrorPersistenceContractTest.php; browser-checks-p02.cjs
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-G1` — G — Employee Preferences

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Saved table filters"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream G (audit: MISSING — P2-06-4 saves sort/length/columns, not filters)`
- **Expected behaviour:** A merchant's filter selection survives navigation and reload, per employee and per table.
- **Actual behaviour:** app/Services/TableFilterMemory.php (server-side) is wired into ProductController::index and OrderController::index with a filter-summary component. Its docblock records why the four non-migration alternatives were each ruled out by measurement — notably that `settings` cannot hold a per-employee value because SettingOwnership rewrites created_by to creatorId(), collapsing two employees onto one row.
- **Implementation:** app/Services/TableFilterMemory.php; ProductController::index; OrderController::index
- **Evidence:** tests/Feature/Merchant/TableFilterMemoryTest.php; resources/views/components/ss/filter-summary.blade.php
- **Gap:** Only the product and order lists have it.
- **Responsible:** Phase 02 (closed) for the two lists
- **Next action:** None.

### `P02-G2` — G — Employee Preferences

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Visible columns and column order where supported"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream G (audit: PARTIAL — visibility saved, ORDER was not)`
- **Owner decisions:** Owner decision 2026-10-27 (ledger P2-06-6): study and integrate a compatible open-source version in the dev environment, no licence purchase, no external CDN, keep the licence notice, prevent moving action columns into positions that break them.
- **Expected behaviour:** Both column visibility and column order persist where the table supports it, without a licence purchase or an external CDN.
- **Actual behaviour:** public/vendor/datatables/dataTables.colReorder.min.js is vendored locally with its LICENSE file kept alongside it; ColumnReorderContractTest pins the contract including keeping action columns out of positions that break them.
- **Implementation:** public/vendor/datatables/dataTables.colReorder.min.js; app/Helper/helper.php; public/js/store-syria-ds.js
- **Evidence:** tests/Unit/Ui/ColumnReorderContractTest.php; public/vendor/datatables/dataTables.colReorder.LICENSE.txt
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-G3` — G — Employee Preferences

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Page size and sorting preferences"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream G`
- **Expected behaviour:** Page length and sort order persist.
- **Actual behaviour:** stateSave applied by buildDataTable() across all 68 tables, with sanitizeTableState() guarding what is restored.
- **Implementation:** app/Helper/helper.php; public/js/store-syria-ds.js
- **Evidence:** tests/Feature/Merchant/TablePreferencesTest.php; docs/development/phase-2/tools/check-table-state.cjs
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-G4` — G — Employee Preferences

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Favorite pages"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream G (audit: MISSING; same gap as B8)`
- **Owner decisions:** Owner decision 2026-10-27; D-24d conditions on the migration.
- **Expected behaviour:** Favourites are permanent per-employee preferences restored after login and from other devices.
- **Actual behaviour:** See P02-B8 — MerchantFavouritePage model plus its own table, FavouritePages service, toggle state contract test.
- **Implementation:** app/Services/FavouritePages.php; app/Models/MerchantFavouritePage.php; migration 2026_10_27_000100
- **Evidence:** tests/Feature/Merchant/FavouritePagesTest.php; tests/Unit/Ui/FavouriteToggleStateContractTest.php
- **Gap:** Dev/test migration only — inert on production.
- **Responsible:** Owner — production migration authorisation
- **Next action:** As P02-B8.

### `P02-G5` — G — Employee Preferences

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Workspace UI preferences" (with "Preferences must be scoped correctly by user and store where appropriate.")
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream G`
- **Owner decisions:** None found scoping this to device-local.
- **Expected behaviour:** Workspace-level UI choices persist and are scoped to the employee where that matters.
- **Actual behaviour:** Measured here: the collapsed-rail choice is stored in localStorage by public/js/store-syria-nav.js (RAIL_KEY, inside try/catch). That is a per-browser slot, not a per-employee one — the project's own TableFilterMemory docblock argues exactly this limitation for a shared terminal. No server-side workspace-preference store exists.
- **Implementation:** public/js/store-syria-nav.js
- **Evidence:** public/js/store-syria-nav.js:29-37 (read here); browser-checks-p02.cjs
- **Gap:** Workspace UI preferences are device-local. Two employees sharing a terminal share the rail state; the preference does not follow an employee to another device, unlike favourites and filter memory.
- **Responsible:** Phase 2.5 or a later preferences slice
- **Next action:** Either state explicitly that workspace UI preferences are device-local by design, or move them to the per-employee store used by favourites.

### `P02-H1` — H — Unified Search and Notifications

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Unified search covering "Navigation"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream H`
- **Expected behaviour:** Navigation destinations are searchable, filtered by permission and module entitlement on the server.
- **Actual behaviour:** MerchantSearchController serves navigation results from the permission-filtered MerchantPageDirectory; the palette renders them.
- **Implementation:** app/Http/Controllers/MerchantSearchController.php; app/Services/MerchantPageDirectory.php; resources/views/partision/command-palette.blade.php
- **Evidence:** tests/Feature/Security/MerchantSearchAuthorizationTest.php (11 cases); screenshots/p2-06-search/
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-H2` — H — Unified Search and Notifications

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Unified search covering "Products"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream H`
- **Expected behaviour:** Product results filtered server-side by tenant and permission.
- **Actual behaviour:** Read here: MerchantSearchController puts an explicit where('store_id', $storeId) on each query (lines 219, 243, 316) precisely because Product and Order carry no effective global scope, and its header comments say so. Permission checks are operator-first ($isOperator \|\| $user->isAbleTo(...), line 180).
- **Implementation:** app/Http/Controllers/MerchantSearchController.php
- **Evidence:** app/Http/Controllers/MerchantSearchController.php (read here); tests/Feature/Security/MerchantSearchAuthorizationTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-H3` — H — Unified Search and Notifications

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Unified search covering "Orders"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream H`
- **Expected behaviour:** Order results filtered server-side by tenant and permission; a section the caller may not see is absent, not empty.
- **Actual behaviour:** Same controller and predicate; the authorization test asserts absence rather than emptiness for a forbidden section, plus the positive case once granted.
- **Implementation:** app/Http/Controllers/MerchantSearchController.php
- **Evidence:** tests/Feature/Security/MerchantSearchAuthorizationTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-H4` — H — Unified Search and Notifications

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Unified search covering "Customers"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream H`
- **Expected behaviour:** Customer results scoped to the tenant even though Customer already carries a global scope.
- **Actual behaviour:** The controller adds the explicit store predicate to Customer as well, not relying on the scope (the codebase's null_tenant => 'open' rule makes scope-only isolation unsafe).
- **Implementation:** app/Http/Controllers/MerchantSearchController.php
- **Evidence:** tests/Feature/Security/MerchantSearchAuthorizationTest.php; app/Http/Controllers/MerchantSearchController.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-H5` — H — Unified Search and Notifications

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Unified search covering "Supported quick actions"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream H (audit: MISSING on 2026-10-25)`
- **Owner decisions:** D-24a bounded the action set.
- **Expected behaviour:** A search result offers the actions the principal may actually perform on it.
- **Actual behaviour:** cmdActions() in store-syria-ds.js plus the per-result action bar; SearchResultActionsTest pins which actions appear for which principal, with nothing destructive in the palette.
- **Implementation:** app/Http/Controllers/MerchantSearchController.php; public/js/store-syria-ds.js; resources/views/partision/command-palette.blade.php
- **Evidence:** tests/Feature/Merchant/SearchResultActionsTest.php; tests/Feature/Security/MerchantQuickActionTargetsTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-H6` — H — Unified Search and Notifications

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Temporary action feedback" (separated from persistent notifications)
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream H (audit: MISSING on 2026-10-25)`
- **Expected behaviour:** A consistent transient feedback surface, distinct from the notification inbox, announced to assistive technology, preserving show_toastr.
- **Actual behaviour:** ss_announce_transient() is called from show_toastr in public/js/custom.js (preserving the existing API); announceLive in store-syria-ds.js; TransientFeedbackContractTest pins the separation.
- **Implementation:** public/js/custom.js; public/js/store-syria-ds.js
- **Evidence:** tests/Unit/Ui/TransientFeedbackContractTest.php, ToastErrorPersistenceContractTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-H7` — H — Unified Search and Notifications

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Persistent operational notifications"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream H`
- **Owner decisions:** None taken on the count semantics; it is an open public-response change reserved to the owner.
- **Expected behaviour:** A persistent notification inbox reusing the existing notification data without breaking the Flutter client.
- **Actual behaviour:** MerchantNotificationController plus notification/index.blade.php and the header bell read the same store_notifications rows the Flutter app already reads through GET api/admin/notification, with no schema change and no change to that handler. The ledger's headline: the rows already existed and the web could not see them.
- **Implementation:** app/Http/Controllers/MerchantNotificationController.php; resources/views/notification/index.blade.php; resources/views/partision/header.blade.php
- **Evidence:** docs/development/phase-2/tools/shoot-notifications-live.cjs; screenshots/p2-06-notifications/ (24)
- **Gap:** A recorded, unfixed asymmetry: the API's `count` is a TOTAL and the app derives its badge by diffing totals locally (NotificationController._calculateUnreadCount), never reading is_read. So clearing notifications on the web does NOT clear the app's badge. Correcting `count` to mean 'unread' would break a shipped build's arithmetic — recorded as a finding and an owner decision, not done.
- **Responsible:** Owner — API response-shape decision
- **Next action:** Carry the unread-count asymmetry forward as an explicit open item; it is a cross-client correctness gap, not merely cosmetic.

### `P02-I1` — I — Onboarding and Contextual Help

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Merchant onboarding guidance"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream I`
- **Owner decisions:** Owner continuation instruction C1.3 required diagnosing the RTL defect in the real application before enabling it — which is what happened.
- **Expected behaviour:** Lightweight onboarding that does not block experienced merchants.
- **Actual behaviour:** Verified here that the checklist is really rendered: resources/views/dashboard/overview.blade.php:216 contains <x-ss.setup-checklist :steps="$ssSetupSteps" />, i.e. the component is no longer the commented-out block the ledger's blocker column describes. The RTL double-mark anomaly that held it was settled at runtime per the handoff; 16 screenshots exist in 4 combinations plus mobile.
- **Implementation:** resources/views/components/ss/setup-checklist.blade.php; resources/views/dashboard/overview.blade.php
- **Evidence:** docs/development/phase-2/screenshots/p2-06-onboarding/ (16 images, ar/en x light/dark x desktop/mobile); resources/views/dashboard/overview.blade.php:216 (read here)
- **Gap:** Ledger row P2-06-1 still carries its old blocker text ('Not rendered on the dashboard until then'), which is now false.
- **Responsible:** Phase 02 (closed)
- **Next action:** Clear the stale blocker text on ledger row P2-06-1.

### `P02-I2` — I — Onboarding and Contextual Help

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Contextual field help"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream I (audit: MISSING on 2026-10-25; same gap as D9)`
- **Owner decisions:** None found.
- **Expected behaviour:** Help attached to the field via aria-describedby, in both languages, across the merchant's forms.
- **Actual behaviour:** Same measurement as P02-D9: three forms only (product create, product edit, customer create).
- **Implementation:** resources/views/components/ss/field-help.blade.php
- **Evidence:** tests/Feature/Merchant/ContextualFieldHelpTest.php; grep of resources/views for x-ss.field-help (3 consumers)
- **Gap:** The ledger row P2-06-10 says it: 'DONE on the product editor; the other screens remain.' No owner decision scopes it there.
- **Responsible:** Phase 2.5 or a later merchant-experience slice
- **Next action:** Decide explicitly: extend to the remaining merchant forms, or record an owner-approved scope limit.

### `P02-I3` — I — Onboarding and Contextual Help

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Helpful empty states"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream I (audit: MISSING on 2026-10-25)`
- **Expected behaviour:** Every list and panel has an empty state saying what to do next, not merely that there is nothing.
- **Actual behaviour:** dataTableEmptyState() was added to app/Helper/helper.php and wired into buildDataTable(), so the empty state reaches every table from the one shared helper; +13 language keys.
- **Implementation:** app/Helper/helper.php; resources/views/components/ss/empty.blade.php; resources/lang/{ar,en}.json
- **Evidence:** tests/Feature/Merchant/EmptyStateTest.php (7); tests/Unit/Ui/DataTableEmptyStateTest.php, TableEmptyStatePresentationTest.php, CustomerTimelineEmptyStateTest.php, EmailTemplateEmptyStateTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-I4` — I — Onboarding and Contextual Help

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Short task-oriented instructions"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream I (audit: MISSING on 2026-10-25)`
- **Owner decisions:** None found.
- **Expected behaviour:** Short instructions wherever a merchant must choose.
- **Actual behaviour:** Measured here: resources/views/components/ss/choice-group.blade.php is used only by the product screens (create, edit, attribute_combinations, attribute_combinations_data, attribute_combinations_edit). Ledger P2-06-12 says 'DONE on the product editor's two choice groups; other screens' choice groups remain.'
- **Implementation:** resources/views/components/ss/choice-group.blade.php
- **Evidence:** tests/Feature/Merchant/ChoiceGroupGuidanceTest.php; grep of resources/views for x-ss.choice-group
- **Gap:** Choice groups on orders, settings, shipping, staff and the rest carry no task-oriented instruction.
- **Responsible:** Phase 2.5 or a later slice
- **Next action:** Extend or obtain an explicit scope decision; do not let the ledger's DONE-with-a-caveat read as complete.

### `P02-I5` — I — Onboarding and Contextual Help

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Accessible UI guidance"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream I (audit: MISSING on 2026-10-25)`
- **Owner decisions:** None found.
- **Expected behaviour:** Guidance reachable by assistive technology wherever it is offered.
- **Actual behaviour:** Where guidance exists it is accessible (aria-describedby on field help, choice-group semantics, live-region announcements). Its COVERAGE is the same partial set as I2/I4.
- **Implementation:** resources/views/components/ss/{field-help,choice-group,help}.blade.php
- **Evidence:** tests/Feature/Merchant/ChoiceGroupGuidanceTest.php, ContextualFieldHelpTest.php; tests/Unit/Ui/TransientFeedbackContractTest.php
- **Gap:** Tied to I2/I4: accessible guidance exists only on the surfaces that have guidance at all.
- **Responsible:** Phase 2.5 or a later slice
- **Next action:** Resolve with I2 and I4 as one coverage decision.

### `P02-I6` — I — Onboarding and Contextual Help

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Arabic and English translations"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream I`
- **Owner decisions:** D-11 (Arabic validation and UI translations implemented under existing authority).
- **Expected behaviour:** Every new string ships in both languages at ship time, with correct Arabic sense.
- **Actual behaviour:** Arabic added alongside every new string per slice (e.g. +22 keys for the dashboard, 0 changed, 0 removed; +13 for empty states); resources/lang/ar/{validation,auth,passwords,pagination}.php added; wrong-sense Arabic corrected in 8 entries (P2-01-12). Coverage tests exist (ArabicUiCoverageTest, ArabicValidationMessagesTest, ArabicActionLabelRegisterTest).
- **Implementation:** resources/lang/{ar,en}.json; resources/lang/ar/*.php
- **Evidence:** tests/Unit/Merchant/ArabicUiCoverageTest.php, ArabicValidationMessagesTest.php; tests/Unit/Ui/ArabicActionLabelRegisterTest.php; screenshots in ar for every slice
- **Gap:** P2-01-12 carries a standing owner blocker: 'needs a native reviewer before release.' That has not been recorded as done anywhere I found.
- **Responsible:** Owner — native-speaker review before release
- **Next action:** Schedule the native Arabic review; it is a release gate that is still open.

### `P02-J1` — J — Other Merchant Screens

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Apply the established components to "Customers"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream J`
- **Expected behaviour:** The customers list and its row actions use ss-* components, every control has an accessible name, AA in four configurations, no functionality removed.
- **Actual behaviour:** customer views migrated (P2-05-2) with a family of customer tests covering grid filters, numeric operators, create form, order status chips and the timeline.
- **Implementation:** resources/views/customer/*.blade.php; app/DataTables/CustomerDataTable.php
- **Evidence:** tests/Feature/Merchant/CustomerGridFilterTest.php, CustomerListFilterApplyTest.php, CustomerNumericFilterOperatorsTest.php, CustomerCreateFormTest.php; tests/Unit/Ui/CustomerTimeline*Test.php (3)
- **Gap:** No screenshot evidence folder for P2-05-2 — the coverage audit names it as one of seven slices with logs but no before/after images.
- **Responsible:** Phase 02 (closed)
- **Next action:** Capture the four-configuration screenshots to satisfy Mandatory Visual Evidence.

### `P02-J2` — J — Other Merchant Screens

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Apply the established components to "Inventory views"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream J`
- **Expected behaviour:** Stock figures carry their rule, AA in four configurations, nothing removed.
- **Actual behaviour:** P2-05-3 migrated the stock views and found four defects on that one screen, three recorded as F106 (status column empty on two of three tabs and reading the wrong setting; row actions). Evidence folder with PNGs exists.
- **Implementation:** resources/views/stock*/; app/DataTables/*
- **Evidence:** docs/development/phase-2/evidence/p2-05-3/; tests/Feature/Merchant/StockReportPredicateTest.php, ProductStockIndicatorTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-J3` — J — Other Merchant Screens

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Apply the established components to "Categories and attributes"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream J`
- **Expected behaviour:** Category, attribute and attribute-option screens use ss-*; the attribute_option pilot stays the reference; AA in four configurations.
- **Actual behaviour:** category/*, attributes/*, attribute_option/* migrated (P2-05-4) with an evidence folder of PNGs.
- **Implementation:** resources/views/{category,attributes,attribute_option}/*.blade.php
- **Evidence:** docs/development/phase-2/evidence/p2-05-4/; tests/Feature/Merchant/CategoryAttributeRowActionsTest.php; tests/Unit/Ui/AttributeOptionOptionalIdTest.php, CatalogueFormLabelAssociationTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-J4` — J — Other Merchant Screens

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Apply the established components to "Staff and permissions"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream J`
- **Expected behaviour:** Users and roles screens use ss-*; the permission names rendered are ones that actually exist.
- **Actual behaviour:** users/* and roles/* migrated (P2-05-5) with PNG evidence. The permission-name trap this requirement names is itself pinned by DashboardPermissionNamesTest, which exists because isAbleTo('Manage Product') — singular — exists in no seeder and no live permissions table and had hidden surfaces from every principal.
- **Implementation:** resources/views/users/*.blade.php; resources/views/roles/*.blade.php; app/DataTables/UserDataTable.php
- **Evidence:** docs/development/phase-2/evidence/p2-05-5/; tests/Feature/Merchant/StaffAndRoleRowActionsTest.php; tests/Unit/Dashboard/DashboardPermissionNamesTest.php; tests/Unit/Ui/RolePermissionTableUsesDesignSystemTest.php, StaffCardAccessibleNamesTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-J5` — J — Other Merchant Screens

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Apply the established components to "Reports already supported by the backend"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream J (audit: MISSING — named in WS J and present in no row before the audit)`
- **Expected behaviour:** Report screens reachable, gated on Manage Reports / Manage Order Reports / Manage Stock Reports, on the design system, every figure carrying its period and qualification.
- **Actual behaviour:** P2-05-6 migrated resources/views/reports/ with a PNG evidence folder; period labelling and export controls are pinned by tests.
- **Implementation:** resources/views/reports/*.blade.php; app/Http/Controllers/ReportController.php
- **Evidence:** docs/development/phase-2/evidence/p2-05-6/ (PNGs in four configurations); tests/Unit/Ui/ReportPeriodLabelTest.php, ReportExportControlContractTest.php, ReportsFamilyPhoneLayoutTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-J6` — J — Other Merchant Screens

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Apply the established components to "Store settings"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream J`
- **Owner decisions:** The three findings this slice raised (F141/F142/F143) were each fixed on an owner decision of 2026-10-27, not left open.
- **Expected behaviour:** The ~20 setting panels use ss-*; no secret or credential is rendered into the page; AA in four configurations.
- **Actual behaviour:** P2-05-7 migrated the settings panels with a README and PNGs per panel in four configurations; credential exposure is pinned by SettingsCredentialExposureTest and the secret-field component.
- **Implementation:** resources/views/setting/*.blade.php; resources/views/components/ss/secret-field.blade.php
- **Evidence:** docs/development/phase-2/evidence/p2-05-7/ (README + per-panel PNGs); tests/Unit/Ui/SettingsCredentialExposureTest.php, SettingsPanelContractTest.php, SettingsPanelFreshStoreRenderTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-J7` — J — Other Merchant Screens

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Apply the established components to "Integrations already supported by the backend"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream J (audit: MISSING — named in WS J, absent from every row before the audit)`
- **Owner decisions:** F141/F142/F143 each fixed on an explicit owner decision (2026-10-27), F142 'gradually and with the impact measured'.
- **Expected behaviour:** Payment, Shopify, pixel, reCAPTCHA and ChatGPT panels are on the design system, keep their contracts, and render no credential.
- **Actual behaviour:** P2-05-8 migrated them. Three real defects were found and fixed here on owner decisions: F141 (nothing could CLEAR a stored gateway secret — a credential could be rotated but never removed, including a leaked one), F142 (the payment screen's required-field validation had never run), F143 (paiementpro_mode written empty on every save).
- **Implementation:** resources/views/setting/*.blade.php; app/Http/Controllers/SettingController.php (processGateway, payment.secret.clear)
- **Evidence:** tests/Unit/Ui/PaymentGatewayFieldContractTest.php, SettingsCredentialExposureTest.php; tests/Feature/Merchant/ContentAndIntegrationRefusalNamesEveryFieldTest.php; tests/Feature/Merchant/PaymentGatewayRequiredFieldsTest (the renamed class the ledger records)
- **Gap:** No screenshot evidence folder for P2-05-8 — one of the seven slices with logs only.
- **Responsible:** Phase 02 (closed)
- **Next action:** Capture the four-configuration screenshots for the integration panels.

### `P02-K1` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Feature parity matrix comparing "Merchant web functionality"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K`
- **Expected behaviour:** The web merchant panel's functionality is enumerated as one axis of a real parity matrix.
- **Actual behaviour:** PHASE-02-WEB-FLUTTER-PARITY.md §3 lists ~22 functional areas with a per-area verdict (parity / web-only / gap) and names why each web-only area is correct (theme builder → Phase 03, reports → Phase 05).
- **Implementation:** documentation deliverable
- **Evidence:** docs/development/phase-2/PHASE-02-WEB-FLUTTER-PARITY.md §3 (read here)
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K10` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Modernize priority: "Quick daily operations"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: MISSING on 2026-10-25)`
- **Owner decisions:** D-23 bounds the API permission contract.
- **Expected behaviour:** The operations a merchant performs daily are reachable in few steps, within what the existing API already supports.
- **Actual behaviour:** Api\DashboardController::updateStatus plus an authorisation test on the server (7 cases) and the app's own flow; scoped to the existing API, with no new endpoint lacking authorization tests.
- **Implementation:** app/Http/Controllers/Api/DashboardController.php; ../StoreSyria_app98/lib/core/controller/order_controller/order_controller.dart
- **Evidence:** tests/Feature/Security/AdminApiOrderWritePermissionTest.php (7); ../StoreSyria_app98/test/contract/permission_gated_endpoints_test.dart
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K11` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Modernize priority: "Search and filters"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: MISSING on 2026-10-25)`
- **Expected behaviour:** Search and filters matching the web's, permission-aware.
- **Actual behaviour:** lib/view/new_widgets/filter_tabs.dart with test/ui/order_filter_status_coverage_test.dart, matched server-side by ApiOrderFilterStatusCoverageTest so the app's filter vocabulary cannot drift from the nine delivered_status values.
- **Implementation:** ../StoreSyria_app98/lib/view/new_widgets/filter_tabs.dart; app/Http/Controllers/Api/DashboardController.php
- **Evidence:** ../StoreSyria_app98/test/ui/order_filter_status_coverage_test.dart; tests/Feature/Merchant/ApiOrderFilterStatusCoverageTest.php
- **Gap:** The app has a /searchdata endpoint the WEB panel did not use — recorded in the matrix as a gap on the web side, now closed by P02-H1..H4's own search.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K12` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Modernize priority: "Notifications"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: PARTIAL)`
- **Owner decisions:** None on the count semantics — reserved to the owner as a public-response change.
- **Expected behaviour:** Notifications work on the app and agree with the web.
- **Actual behaviour:** The app already had FCM push and a notification screen; the web was brought onto the same store_notifications rows with no change to the API handler. Parity is recorded as 'parity on the inbox; Flutter still ahead on PUSH'.
- **Implementation:** ../StoreSyria_app98 notification controller; app/Http/Controllers/MerchantNotificationController.php
- **Evidence:** docs/development/phase-2/PHASE-02-WEB-FLUTTER-PARITY.md §3 and §7; ../StoreSyria_app98/lib/core/controller/notification_controller/notification_controller.dart
- **Gap:** The unread-count asymmetry in P02-H7: clearing on the web does not clear the app's badge, because the app diffs a TOTAL and never reads is_read.
- **Responsible:** Owner — API response-shape decision
- **Next action:** Same as P02-H7.

### `P02-K13` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Modernize priority: "Employee permissions"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: MISSING on 2026-10-25; security-relevant — the app trusted what the API returned)`
- **Owner decisions:** D-23 governs the API contract; no owner decision covers the absent staff-admin screen.
- **Expected behaviour:** The app hides and refuses what the employee may not do, as the web does.
- **Actual behaviour:** app/Services/MerchantPermissions.php plus the client-side merchant_permissions.dart; the app's security test folder holds 17 files including denial_not_empty_success_test.dart and refusal_reads_as_refusal_test.dart — i.e. a refusal must read as a refusal, not as an empty success.
- **Implementation:** app/Services/MerchantPermissions.php; ../StoreSyria_app98/lib/core/permissions/merchant_permissions.dart
- **Evidence:** ../StoreSyria_app98/test/security/ (17 files, census taken here); tests/Feature/Security/AdminApiPermissionExposureTest.php
- **Gap:** Staff/permissions ADMINISTRATION remains web-only (parity G4, 'gap, deliberate for now'). That is an engineering judgement recorded in the parity doc, not an owner decision.
- **Responsible:** Later slice
- **Next action:** Record G4's web-only staff administration as an explicitly open parity decision rather than a settled one.

### `P02-K14` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Modernize priority: "Arabic/English support"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: PARTIAL)`
- **Expected behaviour:** Full AR/EN coverage in the app with no key present in one language and missing from the other.
- **Actual behaviour:** lib/translations/{ar,en}.dart; the parity doc records 'no key present in en and missing from ar' and that P2-07-6 added 13 keys to each (statuses 7 and 8, an unrecognised-status label, nine status descriptions). test/translations/ holds coverage tests.
- **Implementation:** ../StoreSyria_app98/lib/translations/{ar,en}.dart
- **Evidence:** ../StoreSyria_app98/test/translations/ (2 files); PHASE-02-WEB-FLUTTER-PARITY.md §4
- **Gap:** Same standing caveat as P02-I6: no native Arabic reviewer has signed off before release.
- **Responsible:** Owner — native-speaker review before release
- **Next action:** Include the app's Arabic strings in the native review.

### `P02-K15` — K — Flutter Merchant Experience

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Modernize priority: "RTL/LTR"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K`
- **Owner decisions:** None — this is an environment blocker, not a decision.
- **Expected behaviour:** The app mirrors correctly in Arabic, verified — and per §6, never claimed as visually tested if only inspected statically.
- **Actual behaviour:** The P0 was real and is fixed: flutter_localizations was declared and never wired, so the ambient Directionality was LTR while Arabic was both default and fallback (G1). test/localization/rtl_mirroring_test.dart asserts PAINTED geometry is a mirror (start inset equal, physical sides swapped), asserts the OLD shape does not mirror, includes a 'did it move' case so a centred layout cannot pass by symmetry, and ratchets four files. test/rtl/directional_positioning_test.dart adds five more cases, run in CI.
- **Implementation:** ../StoreSyria_app98/lib/store_go.dart; lib/translations/translation_service.dart; 4 widget files
- **Evidence:** ../StoreSyria_app98/test/localization/rtl_mirroring_test.dart, test/rtl/ (2 files); docs/development/phase-2/evidence/flutter-ci/run-41118104452.txt (GitHub Actions run, 'flutter test' success)
- **Gap:** LAYOUT is verified; PIXELS are not. No screen of this app has ever been rendered and seen, by anyone or anything in these containers. The ledger's own status is 'DONE for LAYOUT, BLOCKED for PIXELS'.
- **Responsible:** EXTERNAL — no device, no emulator; `flutter build web --release` fails inside firebase_messaging_web 3.5.18 under Dart 3.13.7, with zero files under lib/ in the failure (blocker B4)
- **Next action:** Obtain a device, emulator or a working web build before claiming visual verification of any Flutter screen.

### `P02-K16` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Modernize priority: "Loading, empty and error states"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: MISSING on 2026-10-25)`
- **Expected behaviour:** Each screen has all three and none of them is a blank page.
- **Actual behaviour:** test/ui/screen_state_census_test.dart is a census over the app's screens; lib/view/widget/error_empty_state.dart is imported by 15 files and uses SliverFillRemaining so pull-to-refresh still works on an empty list; shimmer.dart (668 lines, theme- and RTL-aware) is imported by 20 files.
- **Implementation:** ../StoreSyria_app98/lib/view/widget/error_empty_state.dart; lib/view/new_widgets/shimmer.dart; home/statistic controllers
- **Evidence:** ../StoreSyria_app98/test/ui/screen_state_census_test.dart; lib/view/widget/error_empty_state.dart (present); PHASE-02-WEB-FLUTTER-PARITY.md §4
- **Gap:** Verified by widget tests and source census, not by looking at a running app (P02-K15).
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K17` — K — Flutter Merchant Experience

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Modernize priority: "Secure authentication behavior" (with "the existing Flutter app may clear its session on HTTP 401; do not introduce incompatible authorization response behavior")
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: MISSING on 2026-10-25)`
- **Owner decisions:** Decision Register row 13: 'APPROVED — staged: observability → explicit abilities → 30-day expiry for NEW merchant tokens only; customers and drivers out of scope; no Sanctum global expiration; no mass invalidation.' Stages 2 and 3 are authorised and NOT built; stage 4 (idle expiry) is not in the decision and stage 5 is out of scope by it.
- **Expected behaviour:** Token handling, logout and refusal behaviour are correct and do not log the merchant out on an unrelated 401.
- **Actual behaviour:** Two real improvements landed. (1) adminlogin now honours is_active and is_enable_login — it checked neither, so an employee the merchant had disabled in the web UI could still sign in to the app with a never-expiring token; mirrored from AuthenticatedSessionController including the super-admin exemption, and the refusal keeps error()'s HTTP 200 + status:0 so no status code changed on a path every client calls. (2) The 401-vs-403 boundary is pinned from both sides: the client test asserts the 403 branch does NOT call onUnauthorized() and that 401 still does; the server test asserts no gated route answers 401. Stage 1 of the token plan shipped as a read-only `tokens:inventory` command.
- **Implementation:** app/Http/Controllers/Api/DashboardController.php (login); app/Console/Commands/TokenInventoryReport.php
- **Evidence:** tests/Feature/Security/AdminApiPermissionExposureTest.php (4 account-state tests); ../StoreSyria_app98/test/contract/permission_gated_endpoints_test.dart (4); app/Console/Commands/TokenInventoryReport.php
- **Gap:** Re-measured 2026-12-01: stages 2 and 3 ARE built, contrary to this row's earlier wording. All five `createToken` sites in `app/` name an ability (`['merchant']`, `['storefront']` x3, `['delivery']`) and none carries `['*']` — but `CheckAbilities` is imported and used by no route, so abilities are recorded rather than enforced. Stage 3's mechanism is built and INERT: the third `expiresAt` argument comes from `config('tokens.merchant_token_lifetime_days')`, which parses strictly and ships null, and `expires_at` is written at creation so enabling it cannot invalidate an existing session. What remains is the lifetime FIGURE and the absent refresh path. Api\AuthController::login remains unrouted, so customers still have no login endpoint.
- **Responsible:** Next slice — stages 2 and 3 are already owner-approved
- **Next action:** Owner action rather than engineering: choose `MERCHANT_TOKEN_LIFETIME_DAYS` against a production `tokens:inventory` run (unmeasurable in any container here), and decide whether a refresh path is wanted — it needs a new `api/admin` route, an owner-reserved contract addition. Any refresh design must first account for the measured app-side finding that THREE paths force a logout, not one.

### `P02-K2` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Feature parity matrix comparing "Existing Flutter functionality"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K`
- **Expected behaviour:** What the app actually does today, measured from its source.
- **Actual behaviour:** The matrix identifies it as a merchant/store-owner admin console with five bottom-nav tabs read from dashboard_manager_controller.dart:15-19, and states it must be benchmarked against the merchant web panel, not a storefront.
- **Implementation:** documentation deliverable
- **Evidence:** docs/development/phase-2/PHASE-02-WEB-FLUTTER-PARITY.md §1
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K3` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Feature parity matrix comparing "Shared APIs"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K`
- **Expected behaviour:** The shared API surface enumerated from the app's own source.
- **Actual behaviour:** 91 distinct endpoint paths read from lib/utils/base_api.dart, all under Route::prefix('admin') at routes/api.php:133-387; the storefront API is called by no client in either repository.
- **Implementation:** documentation deliverable
- **Evidence:** docs/development/phase-2/PHASE-02-WEB-FLUTTER-PARITY.md §2
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K4` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Feature parity matrix comparing "Permission behavior"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K`
- **Owner decisions:** D-23 (owner-authorised 2026-10-28) governs the admin API's permission contract.
- **Expected behaviour:** How permissions behave on each surface, compared.
- **Actual behaviour:** Covered in the matrix and implemented under P2-07-13/D-23: app/Services/MerchantPermissions.php server-side and lib/core/permissions/merchant_permissions.dart client-side, with security tests on both sides.
- **Implementation:** app/Services/MerchantPermissions.php; app/Http/Controllers/Api/DashboardController.php; ../StoreSyria_app98/lib/core/permissions/merchant_permissions.dart
- **Evidence:** ../StoreSyria_app98/test/security/merchant_permissions_test.dart, permission_gated_ui_test.dart, denial_not_empty_success_test.dart, refusal_reads_as_refusal_test.dart; tests/Feature/Security/AdminApiPermissionExposureTest.php
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K5` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Feature parity matrix comparing "Missing mobile workflows"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K`
- **Expected behaviour:** Gaps named as gaps, with severity and state.
- **Actual behaviour:** §5 lists G1–G10 with severity and state, including the ones still open (G4 staff admin, G6 flat product editor, G8 order_source not displayed, G9 note author not displayed).
- **Implementation:** documentation deliverable
- **Evidence:** docs/development/phase-2/PHASE-02-WEB-FLUTTER-PARITY.md §5 (read here)
- **Responsible:** Phase 02 (closed)
- **Next action:** Carry open G-items into the next phase's register rather than closing them with Phase 02.

### `P02-K6` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Feature parity matrix comparing "Features intentionally retained on web"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K`
- **Expected behaviour:** Deliberate web-only features distinguished from gaps.
- **Actual behaviour:** The matrix marks theme builder / CMS / blog and reports/analytics as 'web-only, correct' with their phase assignment, and §4 lists five places where the APP is better than the web and must not be 'upgraded' away (shimmer, empty/error states, pull-to-refresh, translation parity, push).
- **Implementation:** documentation deliverable
- **Evidence:** docs/development/phase-2/PHASE-02-WEB-FLUTTER-PARITY.md §3–§4
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K7` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Modernize priority: "Dashboard usability"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: MISSING on 2026-10-25; parity gap G3)`
- **Expected behaviour:** The app dashboard carries the same honesty the web one does: every figure its period, money gated on permission.
- **Actual behaviour:** Implemented on both halves: Laravel ApiDashboardFigurePeriodTest on the server, and test/ui/dashboard_figure_honesty_test.dart in the app.
- **Implementation:** ../StoreSyria_app98/lib/view/screen/home_screen/*; app/Http/Controllers/Api/DashboardController.php
- **Evidence:** ../StoreSyria_app98/test/ui/dashboard_figure_honesty_test.dart; tests/Feature/Merchant/ApiDashboardFigurePeriodTest.php
- **Gap:** Never seen rendering — see P02-K15.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-K8` — K — Flutter Merchant Experience

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Modernize priority: "Orders and order details"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: PARTIAL)`
- **Owner decisions:** D-04 (owner approval for order status display and translation, explicitly NOT for the status rules).
- **Expected behaviour:** The app's order list and detail match the web's honesty and usefulness.
- **Actual behaviour:** The status honesty pass landed (P2-07-6): statuses 7 and 8 no longer render 'unknown', nine Arabic-literal descriptions translated, the 'Cancel' button word replaced by the order STATE, three badge colour pairs raised above AA (one was at 1.85:1). The server half of that defect (F29 — order_status_text defaulting to Pending for statuses 7 and 8, plus a 'Comfirmed' misspelling no translation can match) was fixed on written owner approval.
- **Implementation:** ../StoreSyria_app98/lib/view/new_widgets/order_status_badge.dart; lib/view/screen/order_screen/order_screen.dart
- **Evidence:** ../StoreSyria_app98/test/widgets/order_status_label_test.dart; tests/Feature/Merchant/OrderStatusLabelTest.php; PHASE-02-WEB-FLUTTER-PARITY.md §5 G8/G9
- **Gap:** Three limbs, not two (re-measured 2026-12-01). G8 LIST: CLOSED — the card names the creating path and the call site is asserted by `test/screens/order_list_source_chip_test.dart`, which drives the real `OrderScreen` in four combinations with a page whose third row carries no `order_source` key at all. G8 DETAIL: blocked on one additive key, `order_source` on the `/vieworder` response. G9: blocked on one additive key, a resolved author name per `notes` row — not computable client-side, because the web's `OrderNote::authorNameFor()` is a tenant-scoped User lookup with a cross-tenant refusal and the app holds no user table.
- **Responsible:** Next merchant-experience slice / Phase 2.5
- **Next action:** Two owner decisions, each one additive response key: `order_source` on `/vieworder`, and a resolved author name per `notes` row. The app-side workaround for the detail limb was considered and rejected on the merchant's experience — `OrderDetailScreen` is reachable from four places and only the order list holds `order_source`, so passing it through navigation would show a source opened one way and none opened another, for the same order.

### `P02-K9` — K — Flutter Merchant Experience

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Modernize priority: "Products and inventory visibility"
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §5 Workstream K (audit: MISSING on 2026-10-25)`
- **Expected behaviour:** The merchant can see product and stock state in the app, matching what the web shows.
- **Actual behaviour:** lib/core/stock/stock_state.dart plus test/ui/stock_state_parity_test.dart in the app, and ApiProductListStockParityTest on the server, close parity gap G7 (the two surfaces disagreed about 'out of stock' and the app was the wrong one: the web reads products.stock_status only when track_stock == 0).
- **Implementation:** ../StoreSyria_app98/lib/core/stock/stock_state.dart; app/Http/Controllers/Api/DashboardController.php
- **Evidence:** ../StoreSyria_app98/lib/core/stock/stock_state.dart, test/ui/stock_state_parity_test.dart; tests/Feature/Merchant/ApiProductListStockParityTest.php
- **Gap:** G6 remains: the app's add_new_product_screen.dart (1111 lines) is still one flat run while the web editor was organised into basic/advanced (P02-D6).
- **Responsible:** Later slice for G6
- **Next action:** Carry G6 forward as an open app-side organisation gap.

### `P02-XC-01` — Cross-cutting — §6 Testing and Quality Assurance

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Compare actual frontend performance against a measured baseline."
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §6`
- **Owner decisions:** None.
- **Expected behaviour:** A measured baseline AND a comparison of the phase's frontend performance against it.
- **Actual behaviour:** An artefact now exists — docs/development/phase-2/tools/measure-performance-baseline.cjs with evidence/performance-baseline/{README.md,baseline.json}, measured 2026-11-01 at commit cecc522f over six merchant screens in both directions, median of 3 after a discarded warm-up. But it is a POST-HOC single run: no pre-Phase-02 measurement exists, so nothing is compared to anything. Worse, the two committed artefacts disagree: the README's table reports dashboard LTR TTFB 263 ms / LCP 796 ms where baseline.json records 823 / 4224, and dashboard RTL CLS 0.0838 where baseline.json records 0.1182 — which breaks the README's own conclusion that the dashboard is 'still inside the 0.1 good threshold'.
- **Implementation:** docs/development/phase-2/tools/measure-performance-baseline.cjs
- **Evidence:** docs/development/phase-2/evidence/performance-baseline/README.md and baseline.json (both read and compared here)
- **Gap:** The COMPARISON half of the requirement is not met, and the baseline's own README contradicts its data file.
- **Responsible:** Phase 2.5 / whoever next touches merchant performance
- **Next action:** Re-run the harness, regenerate README.md from baseline.json rather than by hand, and state plainly that the first comparison can only happen at the next run.

### `P02-XC-02` — Cross-cutting — Mandatory Visual Evidence

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "For every significant UI change, capture before-and-after screenshots… desktop and mobile layouts, Arabic RTL and English LTR, and light and dark modes… Do not mark UI work as visually verified without actually rendering and testing it in a browser… If browser testing is unavailable, report the limitation explicitly."
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md, 'Mandatory Visual Evidence — Phase 02'`
- **Owner decisions:** None deferring this.
- **Expected behaviour:** Before/after images in four configurations plus mobile for every significant UI change, under docs/development/phase-2/screenshots/.
- **Actual behaviour:** Counted here: 16 screenshot folders holding 421 images, plus per-panel PNGs under evidence/p2-05-3..7. Seven slices with significant UI change carry only text measurement logs: P2-01-14 (breadcrumbs), P2-01-15 (loading/success), P2-01-18 (quick actions), P2-01-20 (keyboard), P2-05-2 (customers), P2-05-8 (integrations), P2-05-9 (30 row-action partials). No Flutter screen has ever been rendered.
- **Implementation:** docs/development/phase-2/tools/*.cjs harnesses
- **Evidence:** docs/development/phase-2/screenshots/* (directory census taken here); docs/development/phase-2/evidence/p2-01-14,-15,-18,-20 (logs only)
- **Gap:** Seven web slices lack before/after images; the entire Flutter workstream lacks any image.
- **Responsible:** Phase 2.5 for the web gap; EXTERNAL blocker B4 for Flutter
- **Next action:** Capture the seven missing web slices; keep the Flutter limitation reported explicitly rather than implied.

### `P02-XC-03` — Cross-cutting — §3 Mandatory Discovery of Existing Work

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Create a concise reuse inventory… Classify existing work as: Reuse unchanged / Extend / Adapt / Superseded / Not applicable… Do not rebuild components that already satisfy the approved requirements."
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §3`
- **Expected behaviour:** A reuse inventory produced before building, with branch forensics against p01b-design-foundation.
- **Actual behaviour:** docs/development/phase-2/PHASE-02-REUSE-INVENTORY.md exists (172 lines) and slice P2-00 carries five rows: branch forensics (git diff --stat recorded), a check that no Phase 02 work existed on any branch (git log --all --grep, per-branch ls-tree), the component inventory, a real Flutter SDK measurement, and a design pass written before implementation.
- **Implementation:** documentation deliverable
- **Evidence:** docs/development/phase-2/PHASE-02-REUSE-INVENTORY.md; docs/development/phase-2/design/P2-DESIGN-FOUNDATION.md; ledger rows P2-00-1..5
- **Gap:** I did not re-read the inventory's classifications in this pass; its existence and the P2-00 rows were confirmed.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-XC-04` — Cross-cutting — §10 Completion Criteria

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** "No security-sensitive data has been exposed." (and §4: "The publicly exposed production database dump incident, P1-SEC-40 / issue #120, remains an unresolved security issue… Do not… claim that Phase 02 UI work resolves the incident.")
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §4 and §10`
- **Owner decisions:** D-35 (owner, 2026-11-02): issue #120 is OWNER-DEFERRED and remains OPEN, with seven constraints including that the dump must not be deleted and must not be reintroduced; development-only main integration may proceed. D-29.7's closing note repeats that it 'must not be described as closed'.
- **Expected behaviour:** At completion, no security-sensitive data is exposed.
- **Actual behaviour:** NOT SATISFIED, and correctly reported as such throughout. The production dump is still in main's tree: the handoff records HEAD:storesyria_ecommercego.sql as d3d42e68…, 20,470,785 bytes, byte-identical to origin/main's, and PR #122 (which would remove it) is deliberately NOT merged. Phase 02 added no .sql/.dump/.pem/.key/.env file. P1-SEC-43 (a forged Zid webhook creating a real parcel at another merchant's account with an attacker-chosen COD amount) is OPEN, S1 and deployment-blocking.
- **Implementation:** n/a
- **Evidence:** docs/development/phase-2/PHASE-02-HANDOFF.md §-1 (dump hash and size, PR #122 unmerged); PHASE-02-CLOSURE-RECORD.md §7
- **Gap:** The completion criterion itself is not met. Deferral is of the REMEDIATION, not of the exposure.
- **Responsible:** Owner — security incident #120 and P1-SEC-43
- **Next action:** Keep #120 and P1-SEC-43 visible as release blockers in every later phase's register; neither is a Phase 02 deliverable and neither is resolved.

### `P02-XC-05` — Cross-cutting — §10 Completion Criteria

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Existing WorkDo functionality has not been lost."
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §10 (and §4: "Avoid modifying commercial packages/workdo/ modules")`
- **Expected behaviour:** No vendored module edited and no existing capability removed while screens were migrated.
- **Actual behaviour:** A CI guard exists (.github/scripts/guard-no-workdo-changes.sh, cited by D-24b) and the design-system work reached the 29 vendored DataTables through the shared buildDataTable() helper rather than by editing module files. Field-inventory preservation was asserted per screen (product create 45→45, edit 48→48) and the AJAX-popup ratchet counts modal callers so a migration cannot drop one.
- **Implementation:** app/Helper/helper.php; .github/scripts/guard-no-workdo-changes.sh
- **Evidence:** tests/Unit/Ui/AjaxPopupContractRatchetTest.php; tests/Unit/Ui/ActionPartialContractTest.php; ledger field-inventory counts
- **Gap:** There is no single global proof that no WorkDo capability was lost; the evidence is a set of per-screen inventories plus a no-edit guard. CLAUDE.md also records that no WorkDo module loads in a test run unless the test inserts an add_on_managers row, so the suite is structurally blind to module routes.
- **Responsible:** Phase 2.5 / release review
- **Next action:** If a stronger claim is needed before release, enable the modules in a run and census their routes rather than inferring from the no-edit guard.

### `P02-XC-06` — Cross-cutting — §11 Required Final Report

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "When Phase 02 engineering reaches its final review, provide [11 items]… Report clearly and concisely in Arabic."
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §11`
- **Owner decisions:** D-34 (owner, 2026-11-02) — engineering accepted; MERGED TO MAIN / RELEASE READY / DEPLOYED all NO at that moment.
- **Expected behaviour:** An Arabic, evidence-based completion and acceptance report delivered to the owner.
- **Actual behaviour:** PHASE-02-ACCEPTANCE-REPORT-AR.md (170 KB, 1,587 lines) exists, with PHASE-02-CLOSURE-REPORT-AR.md, PHASE-02-FINAL-CLOSURE-AR.md, PHASE-02-INTEGRATION-CLOSURE-AR.md and RELEASE-INTEGRATION-REPORT-AR.md alongside it. The owner acted on it: D-34 (2026-11-02) records PHASE 02 ENGINEERING OWNER ACCEPTED = YES with named accepted SHAs on both repositories.
- **Implementation:** documentation deliverable
- **Evidence:** docs/development/phase-2/PHASE-02-ACCEPTANCE-REPORT-AR.md (existence and size confirmed); PHASE-02-DECISION-REGISTER.md D-34 (read here)
- **Gap:** I confirmed the report's existence and the owner's recorded acceptance; I did not read its 11 sections in this pass.
- **Responsible:** Phase 02 (closed)
- **Next action:** None.

### `P02-XC-07` — Cross-cutting — §10 Completion Criteria

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "All approved Phase 02 requirements have an implementation or a clearly documented genuine external blocker." and "Engineering completion does not automatically mean production readiness."
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §10`
- **Owner decisions:** D-34 (engineering accepted), D-38 / PHASE-02-CLOSURE-RECORD.md (owner, 2026-11-03: development integration authorised and executed; Phase 02 CLOSED for development, explicitly not a release, with an owner-accepted exception on a RED human-checklist gate and no independent human review of any diff).
- **Expected behaviour:** Every A–K requirement implemented or blocked for a named external reason, with release readiness kept separate.
- **Actual behaviour:** On this audit's reading: 96 of the 104 A–K requirements are implemented with evidence I inspected; 8 are PARTIALLY IMPLEMENTED (B4, D9, G5, I2, I4, I5, K8, K15, K17 — nine, of which K15's remainder is externally blocked); none is NOT IMPLEMENTED. Separation of states is maintained explicitly: PHASE-02-CLOSURE-RECORD.md §7 keeps RELEASE READY = NO and DEPLOYED = NO with named open blockers.
- **Implementation:** n/a
- **Evidence:** PHASE-02-CLOSURE-RECORD.md §5–§8; this matrix's per-requirement rows
- **Gap:** The eight/nine partial requirements above are not all covered by an owner decision: D9/I2, I4/I5, G5 and K8's G8/G9 have no decision deferring them. Phase 02 was closed for development with those open.
- **Responsible:** Owner / Phase 2.5
- **Next action:** Carry the un-deferred partials (D9/I2, I4/I5, G5, K8-G8/G9, K13-G4, K17 stages 2–3) into the Phase 2.5 register explicitly, so closing Phase 02 does not retire them.

### `P02-XC-08` — Cross-cutting — §9 Git and §4 Execution Principles

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Never force-push. Never rewrite main… Do not deploy… Do not merge the Phase 02 branch into main without owner authorization and release review." and "Never treat green CI as sufficient evidence of production readiness."
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md §4 and §9`
- **Owner decisions:** D-36 (owner merged PR #123, main went red, follow-up required), D-37 (follow-up merged, main's own CI green), D-38 / closure record (development integration authorised with a documented exception).
- **Expected behaviour:** Branch discipline preserved; no deployment; CI never reported as proof of readiness.
- **Actual behaviour:** The record states, and checks, that no history was rewritten and nothing was force-pushed (the continuation branch is a strict superset of the older one — git log continuation..merchant-experience empty). Merges to main were owner-authorised (D-36, D-38). Every gate statement carries the assertion script's own caveat: 'This is NOT a statement that the suite is green. It is a statement that the suite is failing and skipping exactly the tests the project has recorded.' Eight branches ahead of main were INVENTORIED rather than merged.
- **Implementation:** n/a
- **Evidence:** docs/development/phase-2/PHASE-02-CLOSURE-RECORD.md §2, §5, §6 (read here); PHASE-02-HANDOFF.md §-1
- **Gap:** One honest caveat the record itself states: main is NOT a protected branch, so a RED check did not block the final merges; the restraint was a choice, and the automation's credential reports admin: true.
- **Responsible:** Owner — branch protection (P1-SEC-54 / S58, owner-deferred)
- **Next action:** None in Phase 02; branch protection remains the highest-value open control.


## Phase 2.5 Premium Merchant Experience

### `P2.5-A-01` — A. Authorisation and scope

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "I formally AUTHORIZE the START and IMPLEMENTATION of PHASE 2.5 — PREMIUM MERCHANT EXPERIENCE & VISUAL EXCELLENCE... START IMPLEMENTATION. DO NOT STOP AT PLANNING OR AN AUDIT REPORT."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-39 (owner, 2026-11-03), lines 11-30`
- **Owner decisions:** D-39 authorises start and implementation only; it does not authorise deployment or release.
- **Expected behaviour:** Real implementation lands on merchant surfaces, not another audit document.
- **Actual behaviour:** 295 surfaces inventoried and worked; 2,558 capture PNGs on disk under docs/development/phase-2.5/evidence/; 33 numbered waves plus packages A-E; code changes in public/css/store-syria-ds.css, app/Support/Branding/StoreSyriaBrand.php, app/Support/Customers/CustomerListFilter.php and ~70 Blade/DataTable files.
- **Implementation:** docs/development/phase-2.5/PHASE-2.5-TASK-LEDGER.md (275 KB ledger, one row per slice)
- **Evidence:** I ran `python3 docs/development/phase-2.5/tools/build-coverage-matrix.py --check` -> "coverage matrix is current: 295 surfaces, {'REDESIGNED AND VERIFIED': 225, 'PREMIUM VERIFIED': 24, 'OUT OF SCOPE': 28, 'DUPLICATE': 8, 'BLOCKED': 10}"
- **Responsible:** phase
- **Next action:** None for this clause.

### `P2.5-A-02` — A. Authorisation and scope

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Visual polish, usability corrections and accessible presentation only. Unbuilt functionality — Kanban behaviour, saved-view persistence — stays a Phase 02 row under its original identifier and must not be reported as Phase 2.5 work."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-39, the five-questions table, Q1; restated as the "Standing scope rule" at PHASE-2.5-TASK-LEDGER.md:15-25`
- **Owner decisions:** D-39 Q1 (owner directed this explicitly).
- **Expected behaviour:** No new merchant feature is built under a Phase 2.5 identifier; anything found that is unbuilt functionality is escalated with its Phase 02 id.
- **Actual behaviour:** The ledger carries a dedicated escalation section (§3 "Found, NOT in this slice, and not silently absorbed", line 275). Two BLOCKED matrix rows refuse to build screens on exactly this ground: "Edit customer (web)" — "Building it is new merchant functionality, which routes/web.php:1187-1189 records as unauthorised in Phase 2.5" — and "Wishlist CRUD".
- **Evidence:** PHASE-2.5-COVERAGE-MATRIX.md:303 and the Flutter gateway-editor row at :81; PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §3.5
- **Responsible:** phase
- **Next action:** None.

### `P2.5-A-03` — A. Authorisation and scope

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Phase 2.5 completion criterion is the full 295-surface inventory, not a wave number. Phase 2.5 cannot be presented for acceptance while PENDING is above zero" and "a screen must not silently disappear from the inventory".
- **Source:** `docs/development/phase-2.5/ACCOUNT-HANDOFF.md §2; the "must not silently disappear" clause is quoted from the directive at PHASE-2.5-COVERAGE-MATRIX.md:5`
- **Expected behaviour:** All 295 inventoried surfaces carry a terminal state; the matrix is generated, not hand-edited, and refuses to run if the surface count moves.
- **Actual behaviour:** PENDING is 0. The matrix is generated by tools/build-coverage-matrix.py from PHASE-2.5-SURFACE-INVENTORY.md and has a --check mode that fails on drift; I ran it and it is green at 295.
- **Implementation:** docs/development/phase-2.5/tools/build-coverage-matrix.py
- **Evidence:** build-coverage-matrix.py --check, executed by me 2026-11-16: 295 surfaces, 225/24/28/8/10/0
- **Responsible:** phase
- **Next action:** None.

### `P2.5-A-04` — A. Authorisation and scope

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Do not automatically merge Phase 2.5 PRs to `main` or claim the phase is closed without an explicit subsequent integration decision from the owner."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-39, verbatim quotation`
- **Owner decisions:** Asserted owner integration directive of 2026-11-12, cited only in PROJECT-STATE.md and phase-3/PHASE-03-EXECUTION-PREP.md; not quoted anywhere verbatim.
- **Expected behaviour:** Nothing merges to either main until the owner issues a separate integration decision, and that decision is recorded.
- **Actual behaviour:** At closure (2026-11-11) both PRs were drafts with zero reviews and nothing was merged (OFFICIAL-CLOSURE §0, §12.7). Later, PROJECT-STATE.md:22-23 records both mains AT the Phase 2.5 merge: Laravel `4e878b8d` (PR #134), Flutter `cbf6283f` (PR #9). The authorising owner integration decision is NOT in the Phase 2.5 decision register, which ends at D-42 (2026-11-04). It survives only as engineering prose in PROJECT-STATE.md:25 ("Both SHAs verified against the owner's directive") and phase-3/PHASE-03-EXECUTION-PREP.md:16.
- **Evidence:** PHASE-2.5-OFFICIAL-CLOSURE.md §0, §6, §12.6-12.7 (not merged, 0 reviews, acknowledgement absent); PROJECT-STATE.md:22-25, 40 (merged)
- **Gap:** The merge happened; the owner decision that authorised it is not recorded in the decision register and no D-43 exists. The register therefore ends on a state ("no merge to main") that is no longer true, which is the exact silent-drift failure the register exists to prevent.
- **Responsible:** owner dependency (supply/confirm the directive text), then phase
- **Next action:** Add the 2026-11-12 integration/acceptance decision to PHASE-2.5-DECISION-REGISTER.md as D-43, quoting the owner, so the merged state has a cited authority.

### `P2.5-A-05` — A. Authorisation and scope

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "The 19 blocker findings in the inventory are NOT automatically accepted as verified defects. Finish the adversarial verification. Refuted findings must not become implementation tasks."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-40, "And a condition on the inventory itself"`
- **Owner decisions:** D-40 condition, quoted.
- **Expected behaviour:** Every one of the 290 inventory findings carries an adversarial verdict before any of it becomes work.
- **Actual behaviour:** All 290 findings carry a verdict: 229 upheld, 61 refuted or stale (blocker row 19 -> 15 upheld / 4 refuted). Two runs disagreed on 10 findings; a third adjudication pass settled each by reading code — 5 upheld, 4 refuted, 1 stale. One refutation overturned a repair that had already been written, tested and bitten (flutter-dropdown-hint-white-on-white).
- **Evidence:** PHASE-2.5-VERIFICATION-RESULTS.md §2 (corrected table, 229/61); PHASE-2.5-ADJUDICATED-DISAGREEMENTS.md (all ten, case by case)
- **Responsible:** phase
- **Next action:** None.

### `P2.5-B-01` — B. Coverage matrix and surface states

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Preserve the 295-row matrix "with no artificial promotions"; finalise the blocked dispositions "without falsifying the authoritative matrix".
- **Source:** `docs/development/phase-2.5/PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §2; owner final-acceptance directive quoted at PHASE-2.5-BLOCKED-DISPOSITIONS.md:19`
- **Owner decisions:** Final-acceptance directive, 2026-11-11: "without falsifying the authoritative matrix".
- **Expected behaviour:** Counts move only when real evidence moves, never to clear a decision.
- **Actual behaviour:** Frozen at 225 REDESIGNED AND VERIFIED / 24 PREMIUM VERIFIED / 28 OUT OF SCOPE / 8 DUPLICATE / 10 BLOCKED / 0 PENDING across closure, blocked dispositions, final acceptance and the owner correction round. Group A's four rows were deliberately NOT promoted after they rendered HTTP 200 on real MySQL, because four-combination captures still do not exist.
- **Evidence:** I re-ran build-coverage-matrix.py --check on 2026-11-16: identical set. PHASE-2.5-OFFICIAL-CLOSURE.md §2, §12.3; PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §5 (matrix unchanged after the 13 corrections)
- **Gap:** The matrix uses FIVE states; the directive named four (PREMIUM VERIFIED / REDESIGNED AND VERIFIED / BLOCKED / OUT OF SCOPE). DUPLICATE (8 rows) is an engineering addition and no owner decision is cited for it.
- **Responsible:** owner dependency
- **Next action:** Get DUPLICATE acknowledged as a legitimate fifth state, or re-state those 8 rows under one of the four.

### `P2.5-B-02` — B. Coverage matrix and surface states

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "VERIFIED means rendered. A surface earns a verified state only when the running application was driven and captured in all four combinations" — English LTR and Arabic RTL, light and dark. "Do not fabricate, duplicate or overclaim evidence."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-COVERAGE-MATRIX.md §"Where Phase 2.5 stands"; owner premium bar at ACCOUNT-HANDOFF.md §10`
- **Expected behaviour:** Each of the 249 verified rows has four real captures of the surface it names.
- **Actual behaviour:** The matrix generator's gate is file EXISTENCE, not content. The project itself documents two measured counterexamples that satisfied the gate: four blank 16x16 tiles for the inline payment-status control, and four `_attribute_option__` captures that photographed a permission-denied toast. Both were found by audit and repaired. Engineering states plainly: "the matrix proves a claimed capture EXISTS; it does not prove the capture shows the surface", and "a third gap has no detector at all: a capture that is neither a duplicate nor a refusal but simply the wrong screen."
- **Implementation:** docs/development/phase-2.5/tools/check-distinct-surface-captures.py; tools/detect-refusal-toast-captures.py (now wired into .github/workflows/ci.yml:386 with a premise check at :398)
- **Evidence:** I ran check-distinct-surface-captures.py (2,558 captures, 2,212 distinct, "no two captures claiming different surfaces share content") and detect-refusal-toast-captures.py (932 captures checked, exit 0, top offender 0.47%). PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §5.2 and §8
- **Gap:** No detector exists for a capture that is simply the wrong screen. The claim "249 surfaces verified" rests on file existence plus two partial detectors, not on per-surface content proof.
- **Responsible:** phase
- **Next action:** Either accept the residual risk explicitly, or build a per-capture assertion (route/title/landmark text read out of the page at capture time and stored beside the PNG).

### `P2.5-B-03` — B. Coverage matrix and surface states

**Status: ACCEPTED OUT OF SCOPE**

- **Requirement (original wording / faithful reference):** 28 surfaces classified OUT OF SCOPE, each with its reason recorded individually in the matrix.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-COVERAGE-MATRIX.md; PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §2`
- **Owner decisions:** Six-phase Master Product Plan / Decision Register v1.0 (2026-10-14) supports the Phase 06 assignment only.
- **Expected behaviour:** Every out-of-scope row is a measurement (operator-only surface, non-screen, route with no caller), not an opinion.
- **Actual behaviour:** Engineering corrected its own earlier claim: 25 are measurements but THREE are phase-scope assignments carrying no measurement of the surface at all — Super Admin dashboard ("Phase 06, not Phase 2.5 Merchant Experience"), Plan-order bank-transfer review modal, and Top brand/category chart fragment — resting on the inventory row title.
- **Evidence:** PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §2, final paragraph
- **Gap:** Three of the 28 are judgements, not measurements, and no owner decision is cited for those three specifically. The Super Admin dashboard assignment to Phase 06 does follow the approved six-phase plan, so it is defensible; the other two are not traceable to an owner boundary.
- **Responsible:** phase
- **Next action:** Measure the two unmeasured rows, or get them named in a scope decision.

### `P2.5-C-01` — C. Brand identity (D-41)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Audit existing Laravel and Flutter brand tokens, then establish one cohesive identity based on the real logo. Do not blindly replace colors. Preserve accessibility, semantic status colors, dark-mode contrast and existing functionality. Apply the unified branding gradually across Laravel and Flutter, with rendered visual verification. Do not redesign or replace the logo itself." Brand blue `#335DA8`, brand cyan `#0EAED1`.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-41 (owner, 2026-11-03, corrected the same day; #097465 superseded)`
- **Owner decisions:** D-41, with the same-day correction preserved in the register rather than deleted.
- **Expected behaviour:** One brand constant set, derived from the committed artwork, consumed by the web token ramp, the admin chrome default and the Flutter theme, with contrast preserved and the logo untouched.
- **Actual behaviour:** app/Support/Branding/StoreSyriaBrand.php exists and is measured from the committed artwork (1080x1080, 30,235 chromatic pixels, hue band 189.4-218.9 deg): BLUE = '#335da8', CYAN = '#0eaed1', CHROME_DEFAULT = BLUE (replacing theme-3 #10B77F at hue 159.9 deg). Flutter mirrors it at lib/utils/store_syria_brand.dart. The class docblock states "NOT A LOGO CHANGE. Nothing here alters, regenerates or replaces the artwork."
- **Implementation:** app/Support/Branding/StoreSyriaBrand.php; public/css/store-syria-ds.css; ../StoreSyria_app98/lib/utils/store_syria_brand.dart
- **Evidence:** I ran tests/Unit/Ui/StoreSyriaBrandTokensTest.php — passed (part of a 24-test / 270-assertion run with DarkModalSurfaceContrastTest and HeaderGreetingBidiTest). PHASE-2.5-VERIFICATION-MATRIX.md row 11: every element's computed colour classified against the logo's hue band on /dashboard and /category in 4 combinations — 8 rows clean, 1 off-brand colour recorded. PHASE-2.5-BRAND-AUDIT.md
- **Gap:** One off-brand colour survives on /category: #3ec9d6 at hue 185.1 deg on the vendored DataTables reset button. Recorded, not fixed.
- **Responsible:** phase
- **Next action:** Decide whether the vendored DataTables reset button is worth an override (it is in packages/workdo territory).

### `P2.5-C-02` — C. Brand identity (D-41)

**Status: ACCEPTED OUT OF SCOPE**

- **Requirement (original wording / faithful reference):** "Do not blindly replace colors" — the 293 hardcoded colour literals in the Flutter app were left untouched.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-41, "How it is being honoured" table, row 4`
- **Owner decisions:** D-41: "Do not blindly replace colors" — cited verbatim in the register.
- **Expected behaviour:** No global find-and-replace; literals already inside the logo's hue family stay as they are.
- **Actual behaviour:** 293 literals deliberately untouched; the register records the reason as the owner's own instruction to avoid a blind global replacement, and the brand audit measured that Flutter's tokens were already on the logo's hues (cBlue 218.1 deg, cAccent 190.0 deg) while the WEB design system was the one that had drifted (171.6 deg).
- **Evidence:** PHASE-2.5-DECISION-REGISTER.md D-41 audit table; PHASE-2.5-BRAND-AUDIT.md
- **Responsible:** owner dependency
- **Next action:** None.

### `P2.5-C-03` — C. Brand identity (D-41)

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** "Preserve ... dark-mode contrast" (D-41). Open item: `--ss-brand` resolves to cyan `#2AC3E5` in dark mode, so the primary action changes hue with the theme.
- **Source:** `docs/development/phase-2.5/ACCOUNT-HANDOFF.md §3, "Unresolved — awaiting the owner", item 35`
- **Owner decisions:** none
- **Expected behaviour:** One brand hue for the primary action in both themes, or an explicit owner decision that it may shift.
- **Actual behaviour:** Still listed as an unresolved owner decision in the handoff. I found no later document closing it; the brand tokens test asserts every token resolves inside the logo's hue band, which both blue and cyan do, so the ratchet does not catch the shift.
- **Evidence:** ACCOUNT-HANDOFF.md §3 item 35
- **Gap:** No owner decision recorded; no closing document found.
- **Responsible:** owner dependency
- **Next action:** Owner: accept the theme-dependent primary hue, or pin the primary action to one brand colour in both themes.

### `P2.5-D-01` — D. Approved repairs (D-40)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "APPROVED, within the following boundaries. You may repair confirmed defects in existing merchant-facing functionality discovered during Phase 2.5, when those defects prevent normal use, visual verification, or accessibility." Named explicitly: `/product-list` returning HTTP 500.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-40 (owner, 2026-11-03)`
- **Owner decisions:** D-40, named item.
- **Expected behaviour:** /product-list renders in all four combinations.
- **Actual behaviour:** Root cause was `compact()` on `$filterCategories`, assigned nowhere in `ProductController::list()`. Repaired as P2.5-R-01; 7 tests, 3 bites each failing its own test; rendered 200 in all four combinations.
- **Implementation:** app/Http/Controllers/ProductController.php
- **Evidence:** PHASE-2.5-VERIFICATION-MATRIX.md row 7 ("before: HTTP 500 in all four", after "4/4 rendered at 200"), tools/render-matrix.cjs; PHASE-2.5-TASK-LEDGER.md §3b P2.5-R-01
- **Responsible:** phase
- **Next action:** None.

### `P2.5-D-02` — D. Approved repairs (D-40)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Repair the Kanban **Move** action — "repair only the existing authorized action and UI integration. If restoring it requires changing order state-transition semantics, stop that specific change and report the owner decision required."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-40, Kanban carve-out quoted verbatim`
- **Owner decisions:** D-40 carve-out honoured — no state-transition semantics changed.
- **Expected behaviour:** Selecting a move and clicking Move changes the card's column; no change to state-transition semantics or money handling.
- **Actual behaviour:** Three faults repaired (select named `order_status` vs handler reading `$request->delivered`; `picked_up` vs `pickedup`; `response()->json()` stranding a plain form POST on raw JSON). Measured before: 200, raw JSON, board unchanged. After: 302, back on /order-kanban, Pending 1->0, Confirmed 1->2. The ledger records that `Order::order_status_change()`, its vocabulary, its cancel guard and its money handling are untouched.
- **Implementation:** order kanban view + OrderController status-change integration
- **Evidence:** PHASE-2.5-VERIFICATION-MATRIX.md row 10, tools/probe-kanban-move.cjs; PHASE-2.5-TASK-LEDGER.md §3b P2.5-R-05 (10 tests, 3 bites)
- **Responsible:** phase
- **Next action:** None.

### `P2.5-D-03` — D. Approved repairs (D-40)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Repair the customer **Apply** filter control not functioning.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-40, named item`
- **Owner decisions:** D-40 forbids changing financial calculations to repair a filter — cited as the reason both residuals stand.
- **Expected behaviour:** Choosing a field, operator and value and clicking Apply filters the list; Reset restores it; the same operators mean the same thing on the list and the grid.
- **Actual behaviour:** Repaired in four stages. R-02 fixed the dead Apply button (measured 0 requests on click; after: rows 3->1, Reset restores 3; 18 live checks across en/ltr/light and ar/rtl/dark). R-03 fixed the 'Last active' vs 'Last Active' spelling. R-06 then found the filter returned WRONG ANSWERS in two byte-identical copies: AOV 'Equal' was an assignment `&& $AOV = $text_field_float`; 'Less Than' had a duplicated branch testing `>`; 'More Than' had no branch at all; and `!empty("0")` discarded a zero threshold so the whole filter silently did not run. R-07 found the customer GRID filter had never worked by any path. I confirmed in code that the shared `app/Support/Customers/CustomerListFilter.php` now exists with a real `'More Than' => $figure > $threshold` branch at :324, and that CustomerDataTable::query() keeps the tenant predicate on its own line before calling it.
- **Implementation:** app/Support/Customers/CustomerListFilter.php; app/DataTables/CustomerDataTable.php:139-176; app/Http/Controllers/CustomerController.php
- **Evidence:** PHASE-2.5-VERIFICATION-MATRIX.md rows 8-9; PHASE-2.5-TASK-LEDGER.md §3b P2.5-R-02/-R-03/-R-06/-R-07 (R-06: 14 failed/7 passed before the fix, 27 tests after, bite evidence in PHASE-2.5-R-06-BITE-EVIDENCE.md; R-07: 18 tests, 13 bites)
- **Gap:** Two residuals recorded, not fixed, both because D-40 reserves them: the AOV money arithmetic is copied verbatim rather than improved, and the numeric operators remain N+1 by construction (1 + 200 queries for 100 customers) because replacing them with SQL aggregates changes how the figures are computed.
- **Responsible:** phase
- **Next action:** Carry the N+1 and the AOV arithmetic forward as a named open item rather than leaving them in a ledger paragraph.

### `P2.5-D-04` — D. Approved repairs (D-40)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Repair the Flutter `iconData` null-handling / runtime crash.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-40, named item`
- **Owner decisions:** D-40, named item.
- **Expected behaviour:** A caller that takes the optional signature at its word does not crash.
- **Actual behaviour:** Six shared Flutter buttons declared `title` and `iconData` optional and then force-unwrapped them. Repaired backward-compatibly as P2.5-R-04; 9 tests reproduced it first; the 48dp tap target from D-01 asserted to survive the icon-less branch.
- **Implementation:** ../StoreSyria_app98/lib shared button widgets
- **Evidence:** PHASE-2.5-TASK-LEDGER.md §3b P2.5-R-04 and the discussion at :248
- **Responsible:** phase
- **Next action:** None.

### `P2.5-D-05` — D. Approved repairs (D-40)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Conditions on every repair: "Reproduce the defect before fixing it · confirm the existing intended behaviour · identify the root cause · preserve tenant isolation and authorization · do not change business rules, financial calculations, or order transition rules · preserve existing routes and Flutter API compatibility · prefer backward-compatible repairs · add regression tests with positive and negative controls · run the relevant existing security and contract tests · use the `tenant-authz-reviewer` · record each repair separately as a post-closure Phase 02 defect discovered during Phase 2.5."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-40, "The conditions, each of which is a gate on a repair landing"`
- **Owner decisions:** D-40 conditions.
- **Expected behaviour:** Each repair carries a reproduction, a root cause, bite-tested regression coverage and an authorization review where relevant.
- **Actual behaviour:** Every ledger repair row carries a reproduction and bite count (R-01 3 bites, R-03 2, R-05 3, R-06 bite evidence in its own file, R-07 13). The tenant-authz-reviewer was run on R-02 (which found R-03) and on the 2026-11-12 correction set (clean, with five secondary findings, four acted on and one recorded accepted). Contract suite green at 38 passed. The ledger also records a reviewer catching that a security fix had silently emptied an existing test (P1-SEC-60, 30 -> 42 assertions once repaired).
- **Evidence:** PHASE-2.5-TASK-LEDGER.md §3b, §3i, §3n; PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §5b; PHASE-2.5-OFFICIAL-CLOSURE.md §5.1 (Contract 38 passed)
- **Gap:** "Record each repair separately as a post-closure Phase 02 defect" is honoured inside the Phase 2.5 ledger rather than by rows added to PHASE-02-TASK-LEDGER.md; I did not find Phase 02 ledger rows for R-01..R-07.
- **Responsible:** phase
- **Next action:** Confirm whether the Phase 02 ledger was meant to receive these rows; if so, add them under their Phase 02 identifiers.

### `P2.5-E-01` — E. D-42 follow-up repairs (development only)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** D-42.1 CI merge-base regression gate — "APPROVED, as a separate small PR, kept out of #130. Verify hard-link support rather than assume it; a correct file-copy fallback otherwise; never resolve PHP paths back into the HEAD checkout; prove it on real GitHub Actions. Do not hide errors, skip the baseline, weaken assertions or force a successful exit."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-42.1 (owner, 2026-11-04)`
- **Owner decisions:** D-42.1.
- **Expected behaviour:** A merge-base regression gate exists in CI and reports new failures only.
- **Actual behaviour:** `.github/workflows/ci.yml:1842` declares the job "Merge-base regression gate (new failures only)" and computes `BASE="$(git merge-base "origin/${{ github.base_ref }}" HEAD)"` at :1869. ACCOUNT-HANDOFF §1 records it green on real GitHub Actions for Laravel `7ccf5188`.
- **Implementation:** .github/workflows/ci.yml
- **Evidence:** .github/workflows/ci.yml:1842, :1869 (read by me); ACCOUNT-HANDOFF.md §1 CI table
- **Gap:** I did not verify the hard-link-support check or the file-copy fallback line by line.
- **Responsible:** phase
- **Next action:** None.

### `P2.5-E-02` — E. D-42 follow-up repairs (development only)

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** D-42.2 the ungated settings writer — "APPROVED, using the existing merchant settings policy. No new permission model, no WorkDo behaviour change. Also investigate and report `WebhookController` and `PixelFieldsController` without silently widening authorization."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-42.2`
- **Owner decisions:** D-42.2.
- **Expected behaviour:** The settings writer is gated by the existing policy; the two named controllers are investigated and reported, not quietly widened.
- **Actual behaviour:** Not established from code in this pass. I did not locate a ledger row or report that closes D-42.2 with a measurement, and the closure and acceptance reports do not name it.
- **Gap:** No evidence artefact found for D-42.2 in the Phase 2.5 documents I read. The investigation of WebhookController and PixelFieldsController is not reported anywhere I found.
- **Responsible:** phase
- **Next action:** Find or produce the D-42.2 closure record: the gate applied, and the written report on WebhookController and PixelFieldsController.

### `P2.5-E-03` — E. D-42 follow-up repairs (development only)

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** D-42.3 money display accuracy — "APPROVED for display only. Explicitly not stored amounts, calculations, wallet balances, settlement, payments or conversion rates. Faithful representation, not silent rounding."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-42.3`
- **Owner decisions:** D-42.3.
- **Expected behaviour:** Money figures render faithfully; nothing stored or computed changes.
- **Actual behaviour:** Applied: the ledger records Reports "has had only its money figures corrected (D-42.3)". Dedicated ratchets exist — tests/Unit/Ui/FinanceMoneyFigureContrastTest.php and FinanceMoneyFiguresTest.php — and tools/measure-finance-money-contrast-live.cjs and measure-money-figures-live.cjs. One related behaviour change IS named rather than folded in: 'Total Spend' cast its threshold with `(int)` so "Equal 300.50" answered "Equal 300"; a spend threshold is now read as money, with the ledger stating no stored or computed amount changes.
- **Implementation:** finance and report views
- **Evidence:** tests/Unit/Ui/FinanceMoneyFigureContrastTest.php, FinanceMoneyFiguresTest.php (present on disk); PHASE-2.5-TASK-LEDGER.md §4.11 and §3b R-06 note
- **Gap:** I did not run the money tests, and no single document states the full D-42.3 before/after set with its "display only" boundary re-verified at closure.
- **Responsible:** phase
- **Next action:** Run the two finance money test classes and record the result against D-42.3 explicitly.

### `P2.5-E-04` — E. D-42 follow-up repairs (development only)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** D-42.4 CurrencyController — "Keep the two already verified CurrencyController validation-message corrections if they are strictly presentation-only and preserve existing Super Admin permissions and behavior. Record them as a limited post-closure defect correction, not as authorization to begin Phase 06. No additional Super Admin redesign, currency policy change or feature development is authorized."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-42.4, quoted in full`
- **Owner decisions:** D-42.4, quoted verbatim; the condition is measured rather than asserted.
- **Expected behaviour:** Exactly two flash-message lines change; permissions, validators and HTTP shape untouched.
- **Actual behaviour:** Measured in the register: the whole diff is `app/Http/Controllers/CurrencyController.php \| 4 ++--` — two identical substitutions at :51 (store) and :104 (update), `$messages->first()` -> `implode(' ', $messages->all())`. Changed lines touching isAbleTo/permits/type/'super admin'/store_id/Validator::make or any rule: ZERO. Covered by tests/Feature/Merchant/CommerceSettingsRefusalNamesEveryFieldTest.php, driven and individually bitten.
- **Implementation:** app/Http/Controllers/CurrencyController.php:51, :104
- **Evidence:** PHASE-2.5-DECISION-REGISTER.md "D-42.4 in full" with the measured diff and the zero-count
- **Responsible:** phase
- **Next action:** None.

### `P2.5-E-05` — E. D-42 follow-up repairs (development only)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** D-42.5 the security checklist — "NOT a bypass. Do NOT create or simulate a human security acknowledgement." A focused security-review summary is required instead; the acknowledgement must follow genuine human review.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-42.5; restated in the final-acceptance directive item 6, OFFICIAL-CLOSURE §12.6`
- **Owner decisions:** D-42.5, quoted.
- **Expected behaviour:** The line `SECURITY-DIFF-REVIEW: completed` never appears in a PR body unless a human typed it.
- **Actual behaviour:** Measured from the GitHub API on 2026-11-11: PR #134 draft, 0 reviews of any kind, acknowledgement ABSENT. Engineering recorded that it would clear the check by editing the description and deliberately did not, noting GitHub enforces nothing (`protected: false`, empty rulesets) so nothing was stopping it. A security closure dossier was produced instead (PHASE-2.5-SECURITY-CLOSURE-REPORT.md, 41 KB).
- **Evidence:** PHASE-2.5-OFFICIAL-CLOSURE.md §6, §12.6; PHASE-2.5-SECURITY-CLOSURE-REPORT.md
- **Gap:** PR #134 is now merged (PROJECT-STATE.md:22), so a human presumably supplied the line, but nothing in the repository evidences who or when. The engineering obligation ("do not add it") is discharged; the human review it was collecting is not evidenced in-repo.
- **Responsible:** owner dependency
- **Next action:** Record who supplied the acknowledgement on #134 and when, so the gate's purpose is evidenced and not just its mechanics.

### `P2.5-E-06` — E. D-42 follow-up repairs (development only)

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** D-42.6 Flutter `commonToast` — "APPROVED as an isolated, backward-compatible repair of the shared mechanism, not 275 call sites. Reproduce on the real GetX 4.7.3 / Flutter 3.47.7 shape, with no artificial outer Overlay masking it. Correct the test that treated the failure as expected without weakening assertions. Report any device-verification limitation explicitly."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-42.6`
- **Owner decisions:** D-42.6.
- **Expected behaviour:** One shared toast mechanism repaired; ~270 call sites unchanged; a11y announcement pinned.
- **Actual behaviour:** `../StoreSyria_app98/lib/view/widget/common_snak_bar_widget.dart` carries `commonToast` at :33 with a docblock citing "271 call sites -- 269 `commonToast` plus..." and "roughly 270 `commonToast` call sites -- every save, every refusal", guarded by `test/a11y/toast_announcement_test.dart`, "which drives `commonToast` for all four" combinations. Matrix row "Shared toast (live)" is REDESIGNED AND VERIFIED with four captures under evidence/flutter-feedback-2026-11-10/.
- **Implementation:** ../StoreSyria_app98/lib/view/widget/common_snak_bar_widget.dart
- **Evidence:** ../StoreSyria_app98/lib/view/widget/common_snak_bar_widget.dart:33, :262, :476, :499 (read by me); PHASE-2.5-COVERAGE-MATRIX.md Flutter area
- **Responsible:** phase
- **Next action:** None.

### `P2.5-E-07` — E. D-42 follow-up repairs (development only)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** D-42.7 the operator's implicit store 1 — "APPROVED as a narrow financial safety guard: fail closed on the identified financial write paths when no explicit merchant selection exists. Do not globally rewrite `getCurrentStore()`. Owner's own stop condition: if an explicit choice cannot be reliably distinguished from the fallback, stop and report the blocker."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-42.7`
- **Owner decisions:** D-42.7, including the owner's own stop condition.
- **Expected behaviour:** Named financial write paths refuse when no merchant is selected; getCurrentStore() itself is untouched.
- **Actual behaviour:** Partially established, and wider than it was. The Arabic acceptance-readiness report documents four StoreFinanceController handlers (index, requestWithdrawal, withdrawals, updateFinancialPaymentStatus) changed from 500 / raw exception / empty money list to a refusal naming the state, and records that this is hardening not disclosure because `store_id` is NOT NULL. Reports go through `OperatorStoreSelection::reportStoreId()`; the four Marketing list screens through `MarketingScreenAccess`. **2026-11-25: the abandoned-cart surface named by open item 84 is closed.** That item's worry — that fixing one leg would make the two disagree — had materialised *in reverse*: GAP-218 fixed the LIST leg and left four siblings, each measured open at HEAD, because each guards on `empty(getCurrentStore())` and the literal 1 that an unselected operator receives is not empty. `abandon_carts_show` answered 200 with store 1's cart lines; `abandon_carts_destroy` had **no store guard at all** and deleted store 1's cart rows; `_emailsend` and `_messsend` accepted a cart id and would have emailed and texted a real merchant's shopper about that merchant's products. All four now refuse through `OperatorStoreSelection::unchosen()` — the refusal half only, with every `isAbleTo()` check untouched, so no principal gained anything.
- **Implementation:** app/Http/Controllers/StoreFinanceController.php, app/Http/Controllers/CartController.php (four legs), app/Support/Tenancy/OperatorStoreSelection.php, app/Services/MarketingScreenAccess.php
- **Evidence:** PHASE-2.5-ACCEPTANCE-READINESS-AR.md §1.1(b) table of four handlers before/after; ACCOUNT-HANDOFF.md §3 open items 83, 84 (84 now closed); `tests/Feature/Security/AbandonedCartOperatorStoreSelectionTest.php` — five cases driving all four legs with the permission GRANTED so no assertion rests on "Permission denied.", each of the four guards individually mutation-checked, and controls proving a selected operator is still served and may still clear the cart
- **Gap:** The known surfaces are guarded; what is missing is the PROOF that they are all of them. "At least one surface" was never a counted set, and no exhaustive census establishes that every `getCurrentStore()` reader has an operator limb — that census is GAP-167's next action and is where this row's remaining risk lives. The separate question of whether the operator should be ADMITTED to the show and send legs rather than merely refused is the GAP-218 audience half and remains the owner's.
- **Responsible:** phase (the census, via GAP-167), then owner dependency (the audience question)
- **Next action:** Run GAP-167's census over every `getCurrentStore()` caller so the surface list becomes counted rather than illustrative. Do not report a D-42.7 stop-condition blocker for the abandoned-cart screen: an explicit choice IS reliably distinguishable there, which is what `OperatorStoreSelection::unchosen()` measures, and four legs now prove it in both directions.

### `P2.5-F-01` — F. Design skills and the premium bar

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "`frontend-design`, `ui-ux-pro-max`, `design-system` and `ui-styling` are mandatory for this phase and each must be actively applied and documented" — including "recommendations that were rejected and why". "Do not invent skill usage."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md D-39 Q5; ACCOUNT-HANDOFF.md §10; PHASE-2.5-DESIGN-PACKAGES.md "What governs every package"`
- **Owner decisions:** D-39 Q5 and the owner's correction of 2026-11-04.
- **Expected behaviour:** Each work package records which skills were applied, what they recommended and what was rejected.
- **Actual behaviour:** The ledger records skill application per work package with explicit rejections and reasons, e.g. "`ui-ux-pro-max` (CLI run; rejected its slate+green palette as colliding with D-41's blue/cyan, Glassmorphism as `accessibility risk: conditional` by its own output, and Fira Code headings as having no Arabic coverage; kept dashboard density, subtle motion, status-colour discipline, tabular figures)" and "`ui-styling` (theming and dark-mode only — its shadcn + Tailwind component library does not transfer to Blade + vendored Bootstrap)". A tooling-policy correction (P2.5-F-02) fixed a stale claim that two of the four skills were absent, and repaired the ratchet that passed vacuously.
- **Implementation:** .claude/skills/ (all four committed in-repo)
- **Evidence:** PHASE-2.5-TASK-LEDGER.md:1483 ("The owner's correction of 2026-11-04 required, per work package: which design skills were applied"), :1496, :1508, :1542, :1584, :1598; :281 (P2.5-F-02)
- **Responsible:** phase
- **Next action:** None.

### `P2.5-F-02` — F. Design skills and the premium bar

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Premium is not a contrast ratio. A surface is not premium because it renders, answers 200 or passes WCAG. Layout, information hierarchy, iconography, spacing and responsiveness are the work... A real visual transformation — not contrast repairs, CSS tweaks or Bootstrap-class swaps. When a layout is weak, redesign its composition instead of applying another minor patch."
- **Source:** `docs/development/phase-2.5/ACCOUNT-HANDOFF.md §10 "What 'premium' means here"; PHASE-2.5-DESIGN-PACKAGES.md "What governs every package"`
- **Owner decisions:** The directive's four states permit REDESIGNED AND VERIFIED as terminal; no owner decision says 24 premium surfaces satisfy "Premium Merchant Experience" for the phase.
- **Expected behaviour:** Merchant surfaces are visually transformed, not merely repaired, and the transformation is shown.
- **Actual behaviour:** 24 of 295 surfaces (8.1%) reached PREMIUM VERIFIED; 225 (76.3%) are at REDESIGNED AND VERIFIED, which IS one of the directive's four states, so this is not off-scope by itself. But of the 24 premium rows, engineering's own second cut measures 13 CHANGED and 11 ALREADY-PREMIUM, and "no `before/` capture exists for any of the 24". The ledger also records, as of 2026-11-06, that "No work package in this section was visually verified on a device, only in headless Chromium at 1440x900 on one machine" and "No Arabic native-reader review has taken place" — the latter was then borne out by the owner's own review finding nine Arabic mistranslations including `Slug` -> `السناجب` ("the squirrels").
- **Implementation:** public/css/store-syria-ds.css and ~70 merchant views
- **Evidence:** PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §3.1 (13/11 split, 96 of 96 captures, 0 before/); PHASE-2.5-TASK-LEDGER.md §4.11; PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §1
- **Gap:** The owner saw only the 24 premium surfaces' 96 captures. The 225 REDESIGNED AND VERIFIED surfaces were never put to the owner for a judgement on whether they meet the premium bar, and the package says a Flutter visual acceptance pass "is a separate request". There is no measurement anywhere of how many of the 295 received a composition redesign versus a repair.
- **Responsible:** owner dependency
- **Next action:** Ask the owner explicitly whether 24 PREMIUM VERIFIED of 295 satisfies the premium objective, or whether a second premium pass is owed on named areas.

### `P2.5-F-03` — F. Design skills and the premium bar

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "No emojis as interface icons."
- **Source:** `docs/development/phase-2.5/ACCOUNT-HANDOFF.md §10, owner premium bar`
- **Owner decisions:** none for this instance
- **Expected behaviour:** No emoji is used where an interface icon belongs.
- **Actual behaviour:** One instance survives and I confirmed it in code: `resources/views/reports/order_country_Report.blade.php:135` sets `flagType: 'emoji'` for svgMap. The map element is `aria-hidden="true"` (:81), so it is sighted-only decoration, not a control icon. The worklist dismissed the finding on the grounds that "no repository directive forbids emoji", having checked `PHASE-02-MASTER-EXECUTION-PROMPT.md` — the Phase 02 prompt, not the Phase 2.5 bar, which does contain the rule.
- **Evidence:** resources/views/reports/order_country_Report.blade.php:135, :81 (read by me); PHASE-2.5-REMAINING-AREAS-WORKLIST.md:271, :400
- **Gap:** The engineering refutation cited the wrong document. The Phase 2.5 owner bar does forbid emojis as interface icons; the finding was closed against a Phase 02 file that has no such rule. The surviving use is arguably decoration rather than an interface icon, which is a judgement nobody has made explicitly. The stated alternative (`flagType: 'image'`) would add a new external CDN host to a repo that ratchets hosts in CI.
- **Responsible:** phase
- **Next action:** Re-check the finding against ACCOUNT-HANDOFF.md §10 rather than the Phase 02 prompt, and decide: local flag assets, drop the flag, or record the decorative emoji as an accepted exception.

### `P2.5-F-04` — F. Design skills and the premium bar

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Preserve every merchant function, data field, permission and business workflow. Nothing is removed or hidden without an accessible way to reach it." "Do not change payment logic, wallet balances, tenant ownership, financial calculations or commercial rules for aesthetic reasons."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-DESIGN-PACKAGES.md "What governs every package"; ACCOUNT-HANDOFF.md §3 standing prohibitions`
- **Expected behaviour:** No merchant capability is lost to a visual change, and no money behaviour moves.
- **Actual behaviour:** Measured where it was most at risk: the roles-chip translation change was proved non-functional by counting rows and hashing the name set before and after — permissions 206 -> 206, name-set md5 identical, permission_role 126 -> 126 — and `__()` wraps the print only. The independent review verified repo-wide that there is no `isAbleTo(__(`, no `hasPermission(__(`, no `in_array(__(` and that the role write path uses permission ids. The Tag-list change narrowed an unconditionally-declared column header to match the already-`@permission`-gated cells.
- **Implementation:** resources/lang/ar.json, resources/lang/en.json, role and tag views/DataTables
- **Evidence:** PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §4 (row/hash table) and §5b (tenant-authz-reviewer findings)
- **Gap:** The preservation claim is proved for the specific changes most likely to break it, not across all 295 surfaces. There is no phase-wide inventory asserting that no merchant control was removed or hidden.
- **Responsible:** phase
- **Next action:** If a phase-wide claim is wanted, produce a control inventory (per surface: controls before, controls after) rather than inferring it from per-slice reviews.

### `P2.5-F-05` — F. Design skills and the premium bar

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Report to the owner in Arabic after each substantial package."
- **Source:** `docs/development/phase-2.5/ACCOUNT-HANDOFF.md §10`
- **Expected behaviour:** Each substantial package has an Arabic owner report.
- **Actual behaviour:** 30 Arabic documents exist in docs/development/phase-2.5/ (PHASE-2.5-*-REPORT-AR.md covering waves 1-33, packages C and F, R-06/R-07, security F-SEC-05-08, plus PHASE-2.5-ACCEPTANCE-READINESS-AR.md and PHASE-2.5-PROGRESS-REPORT-AR.md). I read the readiness report's opening and it is genuine Arabic prose with measured tables, not a translation stub.
- **Evidence:** `ls docs/development/phase-2.5/*-AR*.md \| wc -l` -> 30 (run by me); PHASE-2.5-ACCEPTANCE-READINESS-AR.md §1.1
- **Responsible:** phase
- **Next action:** None.

### `P2.5-G-01` — G. Evidence integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Three integrity gates must be green and must not be cleared "by weakening a guard, deleting valid evidence or approving a duplicate".
- **Source:** `docs/development/phase-2.5/PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §3`
- **Expected behaviour:** build-coverage-matrix.py --check, check-distinct-surface-captures.py and detect-refusal-toast-captures.py all pass on real evidence.
- **Actual behaviour:** All three are green today and I ran all three myself: matrix --check green at 295; distinct-capture scanned 2,558 captures, 2,212 distinct, "no two captures claiming different surfaces share content"; refusal-toast checked 932 captures, exit 0, highest toast-red 0.47%. Two of the three were RED when acceptance began and both were red for real false evidence (WooCommerce captures were pictures of /webhook/create; four attribute-option captures were pictures of a permission-denied toast).
- **Implementation:** docs/development/phase-2.5/tools/*.py
- **Evidence:** All three tools executed by me on 2026-11-16, outputs quoted above
- **Responsible:** phase
- **Next action:** None.

### `P2.5-G-02` — G. Evidence integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Recommendation 11 of the final acceptance report: "Make `detect-refusal-toast-captures.py` a required CI step rather than a documented manual run. It found a false VERIFIED claim that every other gate passed." — explicitly flagged "Recommended, cheap, not done without a nod".
- **Source:** `docs/development/phase-2.5/PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §8 item 11`
- **Owner decisions:** The report flagged it as needing a nod; it was implemented. No owner decision is cited, but it only tightens a gate.
- **Expected behaviour:** The detector runs in CI and cannot pass silently when Pillow is missing.
- **Actual behaviour:** Done. `.github/workflows/ci.yml:386` runs `docs/development/phase-2.5/tools/detect-refusal-toast-captures.py`, and :398 raises a PREMISE FAILED error on exit 2, explicitly refusing to treat "checked nothing" as a pass and citing S51 ("the time a silent guard was filed as a green release gate").
- **Implementation:** .github/workflows/ci.yml
- **Evidence:** .github/workflows/ci.yml:375-398 (read by me)
- **Responsible:** phase
- **Next action:** None.

### `P2.5-G-03` — G. Evidence integrity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Evidence directories must preserve the machine-readable record of their own measurements ("0 findings" must be evidenced, not attested).
- **Source:** `docs/development/phase-2.5/PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §5, "On '0 findings' for the fragment directory, which is the weakest evidence claim in this report"`
- **Owner decisions:** none
- **Expected behaviour:** Each evidence directory's measurements.json records every surface it vouches for.
- **Actual behaviour:** For `evidence/web-closure-frag-2026-11-10/` (29 surfaces, 116 captures) the file on disk records SIX surfaces, not 29 — later filtered re-runs (`--only finance`, `--only variant-panels`) overwrote the earlier surfaces' findings, which are preserved nowhere. Engineering states: "Treat '0 findings' as evidenced for the 6 recorded surfaces and attested-but-not-preserved for the other 23. A full unfiltered re-run would fix that and has not been done."
- **Implementation:** docs/development/phase-2.5/evidence/web-closure-frag-2026-11-10/after/measurements.json
- **Evidence:** PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §5
- **Gap:** 23 of 29 surfaces in that directory have pictures but no preserved measurement record.
- **Responsible:** phase
- **Next action:** Run the fragment harness unfiltered once and commit the full measurements.json, or restate those 23 rows' evidence as captures-only.

### `P2.5-H-01` — H. Visual acceptance

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Final-acceptance directive item 4: "Present the 24 Premium surfaces for genuine owner visual approval", grouped by web and Flutter, and "identify actual visual changes and distinguish them from screens that were already premium". Item 6/§12.11 prohibition: do not sign or simulate approval on the owner's behalf.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-OFFICIAL-CLOSURE.md §12 items 4 and 6; PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §2, §3.1`
- **Owner decisions:** Final-acceptance directive items 4 and 6.
- **Expected behaviour:** A package the owner can actually look through, with the changed/already-premium distinction made, and no approval recorded by engineering.
- **Actual behaviour:** PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md names all 24 with their 96 capture filenames; PHASE-2.5-VISUAL-ACCEPTANCE-VIEWER.html (50 KB, generated by parsing the package so it cannot drift) puts all 96 on one page. The changed/already-premium cut is given as §3.1: 13 CHANGED / 11 ALREADY-PREMIUM. There is no Flutter group because no Flutter surface is PREMIUM VERIFIED, and the package says so in terms. Every document repeats that no approval is recorded.
- **Evidence:** PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §1-§6; PHASE-2.5-VISUAL-ACCEPTANCE-VIEWER.html present (50,518 bytes); I spot-checked three of the 96 captures on disk (wave-33/after/_category__en_ltr_light.png 103,680 B; pkg-b-modals/after/brand-create__ar_rtl_dark.png 17,389 B; pkg-a-10/after/kpi__en_ltr_dark.png 13,892 B)
- **Gap:** §3.1 disagrees with §3 on SEVEN rows (Coupon detail, Product question list, Page-header, x-ss.stat, Category create modal, Own profile, x-ss.attention) and the disagreement is "reported, not resolved". The two cuts came from different sources and neither was re-derived from the other.
- **Responsible:** phase
- **Next action:** Resolve the seven-row disagreement per row, so "was a change made" has one answer.

### `P2.5-H-02` — H. Visual acceptance

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Owner's visual review, 2026-11-12: twelve bounded corrections plus one shared footer correction across the 24 PREMIUM VERIFIED surfaces (Brand create modal, Testimonial list, Product grid, Tag list, Product label list, Flash sale list, Category list, Category create modal, Attributes list, Users/staff list, Own profile, Roles list, + footer).
- **Source:** `docs/development/phase-2.5/PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §1 (the twelve, itemised with the owner's complaint and the fix)`
- **Owner decisions:** The owner's review of 2026-11-12: 12 surfaces accepted, 12 corrections requested, plus the footer.
- **Expected behaviour:** All thirteen corrections applied, each reproduced on a running page first, each re-captured.
- **Actual behaviour:** All thirteen done. Two of the thirteen were photographs, not defects (Tag-list Action column already rendered Edit/Delete; the footer already read "2026 Store Syria" in source, pinned by MerchantFooterBrandTest) and were established as such before any code changed. Nine Arabic mistranslations repaired, including `Slug` -> `السناجب` ("the squirrels") -> `المعرّف`, `Avatar` -> `الأفتار` -> `الصورة الرمزية`. A key collision was caught: translating the shared `Terms` key would have relabelled the storefront "Terms & Conditions" link "Values", so the attribute column got its own key. The active profile tab went 2.09:1 -> 6.42:1 in dark. 181 Arabic permission labels added, 206 permissions and 126 permission_role rows unchanged.
- **Implementation:** resources/lang/ar.json, resources/lang/en.json, public/css/custom.css, product/brand/tag/flash-sale/category DataTables and views, a committed avatar asset under public/
- **Evidence:** I ran tests/Feature/Ui/VisualAcceptanceCorrectionsTest.php -> 27 passed, 126 assertions. 56 before-captures exist at docs/development/phase-2.5/evidence/owner-review-2026-11-12/before/ (counted by me). PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §5 (render-matrix 48 rows 0 not clean; shoot-modals FINDINGS: 0; matrix unchanged at 225/24/28/8/10/0)
- **Gap:** A deeper finding was reported and NOT fixed: `public/storage` is a tracked regular file containing a vendor build path, so no `/storage/...` URL resolves from any clone and `RegisteredUserController` writes that same path as every new user's `profile_image`.
- **Responsible:** owner dependency
- **Next action:** Decide on `public/storage` — it changes how every uploaded image in the application resolves, so it is not a visual-acceptance correction.

### `P2.5-H-03` — H. Visual acceptance

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Owner visual approval has not been given and is not implied by anything here. §4 is where you give or withhold it." The decision asked for: accept all 24 / accept with exceptions / defer pending a pixel before-after / reject named surfaces.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §1 and §6; PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §6`
- **Owner decisions:** Asserted (PROJECT-STATE.md:56); not quoted, not registered.
- **Expected behaviour:** A recorded owner decision accepting, qualifying or rejecting the 24.
- **Actual behaviour:** Contradictory records. The last Phase 2.5 document, PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md (2026-11-12), states in its header "No design is marked approved, here or anywhere else" and in §6 "the 12 corrected surfaces are presented for the owner's decision; the 12 the owner found acceptable remain unsigned too". PROJECT-STATE.md:56 (2026-11-16) states "All 24 Premium surfaces were visually accepted by the owner after thirteen corrections" and :40 marks the phase "COMPLETE, owner-visually-accepted, merged to both mains". No decision-register entry records the acceptance; the register ends at D-42.
- **Evidence:** PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md header and §6; PROJECT-STATE.md:40, :56; phase-3/PHASE-03-EXECUTION-PREP.md:16
- **Gap:** The acceptance that closed this requirement is asserted by two later engineering documents and contradicted by the Phase 2.5 document of the same date. Nothing quotes the owner. This is exactly the silent-closure risk the owner's rule exists to prevent — the strongest claim in the project state rests on the weakest evidence in it.
- **Responsible:** owner dependency
- **Next action:** Record the owner's visual acceptance as a dated decision-register entry quoting the owner, and amend PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §6 so the two documents agree.

### `P2.5-H-04` — H. Visual acceptance

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Before/after evidence for the premium surfaces (the package offers: "A genuine pixel before/after is reconstructible for any of the fourteen changed surfaces by checking out the pre-change view from git and re-driving it... Name the surfaces you want it for.")
- **Source:** `docs/development/phase-2.5/PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §4`
- **Owner decisions:** The package explicitly leaves the reconstruction to an owner request; no request is recorded.
- **Expected behaviour:** Where a change was visual, the owner can see before and after.
- **Actual behaviour:** No `before/` capture exists for any of the original 24, in any of the five backing folders — measured and stated. After the 2026-11-12 correction round, 56 before-captures exist for the 14 corrected surfaces (I counted them). The package argues that much of what changed is invisible in pixels (an added aria-label photographs identically) and that where the change was visual it was measured (2.66:1 -> 0 findings; 1.04:1 -> paired tokens).
- **Implementation:** docs/development/phase-2.5/evidence/owner-review-2026-11-12/before/
- **Evidence:** PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §3.1 ("before/ captures: none exist for any of the 24"); `ls docs/development/phase-2.5/evidence/owner-review-2026-11-12/before/ \| wc -l` -> 56 (run by me)
- **Gap:** 13 of the 24 are recorded as CHANGED and still have no pixel before/after; only the 14 touched in the correction round do.
- **Responsible:** owner dependency
- **Next action:** Either reconstruct before/after for the 13 CHANGED surfaces, or record the owner's decision that the measurements suffice.

### `P2.5-I-01` — I. Web / Flutter parity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Phase 2.5 scope is "premium UI/UX across merchant web AND Flutter, with verified evidence" — 75 inventoried Flutter surfaces across two areas.
- **Source:** `docs/development/PROJECT-STATE.md:40; PHASE-2.5-COVERAGE-MATRIX.md per-area table; PHASE-2.5-DESIGN-PACKAGES.md Flutter packages F0-F3`
- **Owner decisions:** none recorded on Flutter visual acceptance
- **Expected behaviour:** Every Flutter surface carries a terminal state with four-combination evidence.
- **Actual behaviour:** Flutter merchant admin app: 51 surfaces — 0 premium, 47 redesigned, 2 blocked, 1 out of scope, 1 duplicate. Flutter merchant/employee admin app: 24 — 0 premium, 16 redesigned, 0 blocked, 6 out of scope, 2 duplicate. 0 PENDING. 421 Flutter capture PNGs exist under docs/development/phase-2.5/evidence/flutter-*. Gates: flutter test 2,001 passed, flutter analyze 0 errors / 0 warnings / 247 info against a ceiling of 248.
- **Implementation:** ../StoreSyria_app98/lib
- **Evidence:** PHASE-2.5-COVERAGE-MATRIX.md §"By merchant area" and the Flutter surface table; PHASE-2.5-OFFICIAL-CLOSURE.md §5.2; `find docs/development/phase-2.5/evidence -path './flutter-*' -name '*.png' \| wc -l` -> 421 (run by me)
- **Gap:** 0 of 75 Flutter surfaces reached PREMIUM VERIFIED, and the visual acceptance package states "If you want a Flutter visual acceptance pass, that is a separate request" — so no Flutter surface has been put to the owner at all.
- **Responsible:** owner dependency
- **Next action:** Ask the owner whether a Flutter visual acceptance pass is wanted; it was never requested or refused.

### `P2.5-I-02` — I. Web / Flutter parity

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "The blocker is verification infrastructure, not permission to abandon Flutter" (directive §5). Three costed routes: golden tests (no cost, no approval), Android emulator in CI (no cost), real devices (owner decision: approval + billing). "Flutter web is explicitly not device verification and must not be presented as such."
- **Source:** `docs/development/phase-2.5/ACCOUNT-HANDOFF.md §5; ../StoreSyria_app98/docs/PHASE-2.5-FLUTTER-RENDERING-EVIDENCE-BLOCKER-AR.md`
- **Owner decisions:** Route 3 needs an owner decision (approval + billing) and none is recorded.
- **Expected behaviour:** At least route 1 or 2 taken, since neither needs an owner decision.
- **Actual behaviour:** Route 1 partially taken: a golden harness exists with 8 reference images for exactly TWO widgets (customer-card, delivery-boy-card) in four combinations each, at ../StoreSyria_app98/test/golden/goldens/. Route 2 (Android emulator in CI) was not taken. Route 3 remains blocked (no Android SDK, no keystore, no emulator, no device — handoff blocker #6 still open). The verification matrix §4 states the limitation plainly and never substitutes Flutter web; `flutter build web` is recorded as failing outright in firebase_messaging_web interop.
- **Implementation:** ../StoreSyria_app98/test/golden/
- **Evidence:** ../StoreSyria_app98/test/golden/goldens/ (8 PNGs, listed by me); PHASE-2.5-VERIFICATION-MATRIX.md §4 rows "Flutter on a device" and F1/F2; PHASE-2.5-OFFICIAL-CLOSURE.md §5.2 ("no release APK was built or signature-verified — that needs the keystore, which no runner has")
- **Gap:** Goldens cover 2 widgets of 75 surfaces. The emulator-in-CI route, which needed no owner decision, was not taken. No Flutter surface has a device frame.
- **Responsible:** phase, then owner dependency for route 3
- **Next action:** Take route 2 (Android emulator in CI) — it needs no owner decision — or record explicitly that Flutter evidence stops at the widget harness.

### `P2.5-I-03` — I. Web / Flutter parity

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Parity gap: the web offers payment-gateway configuration as a merchant settings tab (setting/index.blade.php:55) while the Flutter app's live PaymentSettingScreen lists methods read-only; the app's COD / Stripe / Bank-transfer gateway editors are 100% commented out — 815 lines, 0 live.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-COVERAGE-MATRIX.md:81 (BLOCKED row, "This is a WEB/FLUTTER PARITY GAP")`
- **Owner decisions:** Owner final-acceptance directive, 2026-11-11, quoted in PHASE-2.5-BLOCKED-DISPOSITIONS.md.
- **Expected behaviour:** An owner decision on whether the app should edit payment gateways.
- **Actual behaviour:** I confirmed six files under ../StoreSyria_app98/lib/view/screen/setting_screen/payment_setting_screen/ contain commented-out code (cod_screen.dart:114, stripe_screen.dart:120, bank_transfer_screen.dart:109 all show `//` -prefixed `iconData:` lines). Disposed by the owner's final-acceptance directive as SCHEDULED to Phase 06; the row stays BLOCKED in the matrix because no capture exists.
- **Evidence:** PHASE-2.5-BLOCKED-DISPOSITIONS.md "Final dispositions" row 8; owner sentence quoted at PHASE-2.5-BLOCKED-DISPOSITIONS.md:10-12 — "scheduling inactive/new functionality in its appropriate future phase"; grep of the three Flutter screen files (run by me)
- **Gap:** Reviving them exposes financial configuration, which Phase 2.5 reserved; the Phase 06 commitment is recorded in a Phase 2.5 document, not in a Phase 06 plan.
- **Responsible:** owner dependency / Phase 06
- **Next action:** Carry this into the Phase 06 scope document so the deferral has a receiving home.

### `P2.5-I-04` — I. Web / Flutter parity

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Parity gap: "a merchant can edit a customer from their phone and not their desk" — `POST update-customer` -> `DashboardController::updateCustomerInfo` ships and the Flutter admin uses it, while `routes/web.php:1200` registers `Route::resource('customer', ...)->except(['edit','update'])`.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-COVERAGE-MATRIX.md:303 (BLOCKED row); PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §3.5`
- **Owner decisions:** Owner final-acceptance directive, 2026-11-11.
- **Expected behaviour:** An owner decision on whether the web screen should exist; building it is new merchant functionality Phase 2.5 may not add.
- **Actual behaviour:** Disposed by the owner's final-acceptance directive as SCHEDULED to Phase 04 (Commerce). Still BLOCKED in the matrix because no capture exists. Phase 04 is now active (PROJECT-STATE.md:44) and I found no Phase 04 row carrying this screen.
- **Evidence:** PHASE-2.5-BLOCKED-DISPOSITIONS.md "Final dispositions" row 9; the owner sentence at :10-12
- **Gap:** The Phase 04 execution plan was not checked for a row receiving this commitment; if it has none, the deferral has nowhere to land.
- **Responsible:** owner dependency / Phase 04
- **Next action:** Confirm docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md carries the Edit-customer web screen; add it if not.

### `P2.5-I-05` — I. Web / Flutter parity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Flutter Arabic copy: 72 untranslated merchant strings blocked on the owner, because GetX `.tr` renders the raw identifier when a key is missing, so translating without copy is worse than the defect.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-TASK-LEDGER.md §3g item 1; ../StoreSyria_app98/docs/development/phase-2.5/COPY-DECK-UNTRANSLATED-SCREENS.md`
- **Owner decisions:** Owner authorised the copy in the Phase 2.5 final directive.
- **Expected behaviour:** Owner-supplied Arabic copy, then conversion.
- **Actual behaviour:** RESOLVED 2026-11-09. The copy deck's own header: "The owner authorised the copy in the Phase 2.5 final directive and it is written. All 68 unique strings across the five screens below are translated, at 76 call sites, and the keys are in lib/translations/ar.dart and en.dart." Terminology was aligned to the Laravel `ar.json` side, and `State` was moved on BOTH surfaces from `الدولة` (country — a collision with `البلد`) to `المحافظة`, guarded by tests/Unit/Localisation/AddressTerminologyTest.php in the Laravel repo.
- **Implementation:** ../StoreSyria_app98/lib/translations/ar.dart, en.dart; tests/Unit/Localisation/AddressTerminologyTest.php
- **Evidence:** ../StoreSyria_app98/docs/development/phase-2.5/COPY-DECK-UNTRANSLATED-SCREENS.md header "RESOLVED — 2026-11-09" (read by me)
- **Gap:** A second ledger item in the same section is NOT recorded as resolved: `OrderRefundController::refundDenied()` passes bare English literals unwrapped by `__()`.
- **Responsible:** phase
- **Next action:** Close or re-raise the refundDenied() English-literal row.

### `P2.5-I-06` — I. Web / Flutter parity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Preserve Flutter API contract compatibility (standing principle 2; D-40 "preserve existing routes and Flutter API compatibility").
- **Source:** `CLAUDE.md §2 principle 2; PHASE-2.5-DECISION-REGISTER.md D-40 conditions`
- **Expected behaviour:** The cross-repo contract does not drift.
- **Actual behaviour:** Contract suite green at 38 passed / 149 assertions. Regenerating the manifest from the live Flutter checkout produced a byte-identical file — zero drift, verified in both directions — which closed NEW-CONTRACT-STALE-02 in the stabilization register, a row previously filed "BLOCKED — EXTERNAL EVIDENCE REQUIRED" because it needed both repositories present.
- **Evidence:** PHASE-2.5-OFFICIAL-CLOSURE.md §5.1 and §5.2 ("cross-repo API contract — green in both directions, zero drift")
- **Responsible:** phase
- **Next action:** None.

### `P2.5-J-01` — J. Blocked surfaces — explicitly accepted exceptions

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Owner final-acceptance directive: "Recommend accepting Group A's MySQL measurements and Group C's invoice evidence, deferring external sandbox coverage, and scheduling inactive/new functionality in its appropriate future phase." Group A = the four report bodies (reports-chart, order-reports-chart, order-reports-chart-data, top-all-reports).
- **Source:** `docs/development/phase-2.5/PHASE-2.5-BLOCKED-DISPOSITIONS.md:10-12 (owner sentence, quoted); Final dispositions rows 1-4`
- **Owner decisions:** Owner final-acceptance directive, 2026-11-11, quoted verbatim in PHASE-2.5-BLOCKED-DISPOSITIONS.md.
- **Expected behaviour:** The four report bodies are accepted on the MySQL measurement; no promotion in the matrix.
- **Actual behaviour:** MariaDB 10.11.14 installed in-container, 132 tables migrated, database/seed-p2dev.php seeded, all four routes driven over HTTP as the fixture merchant: 200 / 3,060 B; 200 / 8,689 B; 200 / 7,099 B (after a fix); 200 / 88,461 B. The third had a second defect its matrix row never mentioned — `count(): Argument #1 must be of type Countable\|array, int given` in x-ss.bar-chart, because ReportController::order_reports_chart_data() initialises `$PurchasedItemTotal = 0` and passes a scalar as a series; the component guarded only `$values2`. Fixed and pinned by tests/Unit/Ui/BarChartScalarSeriesTest.php (20 cases). All four rows deliberately stay BLOCKED: no four-combination capture exists.
- **Implementation:** resources/views/components/ss/bar-chart.blade.php
- **Evidence:** PHASE-2.5-OFFICIAL-CLOSURE.md §4 Group A table; evidence/mysql-reports-2026-11-11/_report_bodies__MEASUREMENT.json; tests/Unit/Ui/BarChartScalarSeriesTest.php present on disk (confirmed by me)
- **Gap:** The screens have never been seen in four combinations. "ACCEPTED ON MEASUREMENT" means the route executes, not that the screen is right.
- **Responsible:** owner dependency
- **Next action:** None owed in Phase 2.5. If these screens matter visually, capture them on the MySQL fixture in a later phase.

### `P2.5-J-02` — J. Blocked surfaces — explicitly accepted exceptions

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Group B — Shopify import screens (5) and WooCommerce import screens (4): "deferring external sandbox coverage".
- **Source:** `docs/development/phase-2.5/PHASE-2.5-BLOCKED-DISPOSITIONS.md Final dispositions rows 5-6; owner sentence at :10-12`
- **Owner decisions:** Owner final-acceptance directive, 2026-11-11.
- **Expected behaviour:** Deferred, not reclassified, pending owner-provided sandbox credentials.
- **Actual behaviour:** Both stay BLOCKED–DEFERRED. Engineering had recommended reclassifying them OUT OF SCOPE and deliberately did NOT: "The owner said deferring, not reclassifying... Reclassifying would have moved two rows between authoritative counts on my own initiative." Measured separately rather than lumped together: Shopify answers HTTP 500 in all four combinations (the Admin API is called before a view is returned, every failure arm is `redirect()->back()`); WooCommerce answers HTTP 200 with an empty body and no `<html>` element, and has no pixels of its own because both refusal arms are `redirect()->back()` — which is how four of its captures came to be pictures of /webhook/create.
- **Evidence:** PHASE-2.5-BLOCKED-DISPOSITIONS.md Final dispositions; PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §3.2; PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §3.1
- **Gap:** Nine merchant screens have never been rendered. Nothing is owed by Phase 2.5.
- **Responsible:** owner dependency
- **Next action:** Owner: provide a Shopify and a WooCommerce sandbox credential if these screens are to be verified.

### `P2.5-J-03` — J. Blocked surfaces — explicitly accepted exceptions

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Group C — Flutter invoice PDF viewer: "accepting ... Group C's invoice evidence".
- **Source:** `docs/development/phase-2.5/PHASE-2.5-BLOCKED-DISPOSITIONS.md Final dispositions row 7; owner sentence at :10-12`
- **Owner decisions:** Owner final-acceptance directive, 2026-11-11.
- **Expected behaviour:** Accepted on existing evidence; a device capture is optional.
- **Actual behaviour:** The viewer CHROME is captured in all four combinations (evidence/flutter-invoice-2026-11-10/, 4 PNGs counted by me); the PDF BODY is not, because PdfPreview rasterises through the printing plugin and flutter_test raises MissingPluginException for `rasterPdf` on channel net.nfet.printing. A real defect was found while investigating: the viewer opened at US Letter and is now pinned to A4 by test/screens/invoice_viewer_capture_test.dart. This is the one of the ten blocked rows that IS a capture gap, and engineering says so rather than smoothing it over.
- **Implementation:** ../StoreSyria_app98/test/screens/invoice_viewer_capture_test.dart
- **Evidence:** PHASE-2.5-COVERAGE-MATRIX.md Flutter invoice row; PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §3.3 and §3 preamble; evidence/flutter-invoice-2026-11-10/ (4 PNGs)
- **Gap:** The PDF body has never been seen.
- **Responsible:** owner dependency
- **Next action:** None owed.

### `P2.5-J-04` — J. Blocked surfaces — explicitly accepted exceptions

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Group D row 10 — Wishlist create/edit/store/update: four routes resolve and none renders a byte; `WishlistController::create()` and `::store()` have bodies that are literally `//`. Recommended: "Unregister the routes regardless; the feature question is the owner's."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-BLOCKED-DISPOSITIONS.md Final dispositions row 10; PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §3.5`
- **Owner decisions:** Owner final-acceptance directive, 2026-11-11 ("scheduling inactive/new functionality in its appropriate future phase").
- **Expected behaviour:** The dead routes are unregistered and the feature question goes to the owner.
- **Actual behaviour:** Disposed as SCHEDULED to Phase 04. The matrix row stays BLOCKED. The "unregister the routes regardless" half — which engineering recommended as unconditional — is not recorded as done anywhere I found; the final disposition says only "a product decision on whether merchant-authored wishlists exist at all".
- **Evidence:** PHASE-2.5-BLOCKED-DISPOSITIONS.md Final dispositions row 10
- **Gap:** Two write endpoints that render nothing remain registered. The recommendation to unregister them regardless of the feature decision was absorbed into the deferral rather than actioned or explicitly declined.
- **Responsible:** owner dependency / Phase 04
- **Next action:** Confirm whether the routes were unregistered; if not, raise it as its own item for Phase 04.

### `P2.5-K-01` — K. Security items the directive named

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** The four critical Composer advisories — "Do not raise AUDIT_CEILING or suppress" (standing directive; the ceiling was deliberately lowered 70->58 and "must not be raised").
- **Source:** `docs/development/phase-2.5/PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §6.1-6.2; ACCOUNT-HANDOFF.md §3; PHASE-2.5-SECURITY-CLOSURE-REPORT.md:158`
- **Owner decisions:** The lock change is owner-gated and was taken through PR #133 into the Phase 2.5 branch "not main", which is where the directive placed it.
- **Expected behaviour:** Clear the criticals by a same-major lock change, not by raising the ratchet.
- **Actual behaviour:** Done, and I verified it in the lock: laravel/framework v11.57.1, mtdowling/jmespath.php 2.9.2, phpoffice/phpspreadsheet 1.30.8 — exactly the three same-major, non-breaking bumps the report named as remediation. `.github/workflows/ci.yml:843` still reads `AUDIT_CEILING: '58'` — unchanged. The inventory went 66 (RED, failing by 8) to 52 re-measured on the integrated tree, "passes with 6 to spare".
- **Implementation:** composer.lock (PR #133, merged into the Phase 2.5 branch)
- **Evidence:** composer.lock parsed by me (three versions above); .github/workflows/ci.yml:843 read by me; PHASE-2.5-OFFICIAL-CLOSURE.md §5.1 ("52 advisories / 20 packages against AUDIT_CEILING: '58'")
- **Gap:** A CI comment refuted during this phase should still be corrected: ci.yml:616-625 justified "not reachable" partly with "the vulnerable auto-detection branch is never entered", which was measured FALSE (all eight import controllers accept `txt`, `config('excel.extension_detector.txt')` is NULL, so `evil.txt` does fall into IOFactory::identify()). The conclusion survives on the server-generated filename; the stated reason does not.
- **Responsible:** phase
- **Next action:** Correct the refuted reasoning in the ci.yml comment so nobody relies on it.

### `P2.5-K-02` — K. Security items the directive named

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Incident P1-SEC-40 (#120) — the committed production dump and the publicly served `.git` metadata and historical credentials on the test host. Owner standing instruction: no key rotation, no change to public access, no deployment, no history rewrite, no visibility change.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-OFFICIAL-CLOSURE.md §7 "OPEN — OWNER-DEFERRED — UNRESOLVED SECURITY RISK"; PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §6.3`
- **Owner decisions:** Owner standing instruction, recorded as "OWNER-DEFERRED — UNRESOLVED SECURITY RISK" — a deferral, explicitly not a remediation and not release approval.
- **Expected behaviour:** Containment of RECURRENCE only; the incident itself stays owner-deferred and is never described as remediated.
- **Actual behaviour:** Measured without printing values: ~29,790 rows, 90 bcrypt password hashes (33 users, 57 customers), 137 distinct IPv4 addresses across 6,471 occurrences, 6,442 rows of raw visitor request logs. No live gateway key, no APP_KEY in the dump. `.gitignore` now refuses dump shapes; the dump file `storesyria_ecommercego.sql` is no longer present in the working tree (I checked). The Apache deny rules were LIFTED OUT of `/.htaccess` and `public/.htaccess` into docs/security/p1-sec-40-apache-deny.conf (present on disk, read by me) — because the live document root IS the repository root and merging would otherwise have armed them on the next `git pull`, against the standing instruction. Both served files are directive-identical to origin/main; 32 tests pin it, two of which fail if either served file gains an active deny directive.
- **Implementation:** .gitignore, docs/security/p1-sec-40-apache-deny.conf, tests/Unit/Security/DumpAndVcsPathsAreDeniedTest.php
- **Evidence:** docs/security/p1-sec-40-apache-deny.conf exists; storesyria_ecommercego.sql absent from the tree (both checked by me); PHASE-2.5-OFFICIAL-CLOSURE.md §7, §12.9, §12.11; PHASE-2.5-MERGE-SAFETY.md
- **Gap:** Nothing is remediated. `/.git/HEAD` and `/.git/objects/info/packs` still answered 200 on 2026-11-11. 90 bcrypt hashes and 6,442 visitor-log rows remain exposed; credential rotation and customer notification are outstanding owner calls. P1-SEC-62 was raised as conditional on P1-SEC-40 (the operator diagnostic's log line reproduces a distinction the refusal message withholds, and laravel.log is publicly served).
- **Responsible:** owner dependency
- **Next action:** Owner: the three decisions in §8.1 of the final acceptance report (read-only probe, root .htaccess deny, history rewrite), plus credential rotation and customer notification.

### `P2.5-K-03` — K. Security items the directive named

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Five live security defects found during the closure, none of them a matrix row: DELETE /bank_transfer/{order}, DELETE /menu/delete-item/{id}, DELETE /delete-custom-link/{id}, DELETE /plan/{plan}, GET /users/{id}/edit.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §5`
- **Owner decisions:** Owner decision 8 of the final acceptance report asks whether these five are admitted as release blockers or logged separately; I found no recorded answer.
- **Expected behaviour:** All fixed with tests, and NOT folded into the matrix as surface rows.
- **Actual behaviour:** All five fixed, each measured end to end through the real routes before being fixed, each fix mirroring an existing gate rather than inventing a policy. Pinned by tests/Feature/Security/DestructiveRoutesTenantGuardTest.php (10 cases, covering both the refusal and that the legitimate owner and the operator can still do the work) and CrossTenantPolicyGridTest (+2). Every fix was reverted individually and the matching test reddened; the check caught that one fix had NO test at all (its row was only ever reached as a cascade through another route). They were deliberately not added as matrix rows.
- **Implementation:** BankTransferController, MenuItemsController, MenuController, PlanController, UserController::edit
- **Evidence:** PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §5, §4.2 (the per-fix revert table)
- **Gap:** Two cross-tenant READS remain unfixed and named: `product_price` and `getProductsVariantQuantity`, both `Product::find($request->...)` with no store predicate — Product is registered with StoreScope but is not allowlisted, so it adds no predicate for anyone.
- **Responsible:** phase, then owner dependency
- **Next action:** Close the two cross-tenant product reads, or record them as accepted; and get an answer on owner decision 8.

### `P2.5-K-04` — K. Security items the directive named

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** `P0-USER-DELETION-CASCADE.md` §8.1 — the scoped operator-authorization change: one Laratrust role `platform-operator` carrying exactly `Edit User`.
- **Source:** `docs/development/phase-2.5/PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §6.4`
- **Owner decisions:** **DECIDED 2026-11-30, recorded verbatim in `OWNER-DECISION-PACKAGE.md`'s *DECIDED 2026-11-30 (batch six)* table:** *"Decline §8.1; the grant stays; gate the merchant-identity door."* Three parts. (1) Directive §8.1 is **declined as superseded**. (2) The operator's automatic per-login user-management grant **is intended and stays** — *"an operator who cannot manage users cannot run the platform; the 'narrow it' option was offered and not taken."* (3) *"`StoreController::edit()`/`update()` gets a permission and a policy."*
- **Expected behaviour:** Either make the change or report why not, without taking the decision on the owner's behalf.
- **Actual behaviour:** Measured: the change is a no-op in production and the condition it was written for does not exist. In the production dump there is exactly one operator (user 1), role_user assigns role 1 `super admin`, and permission_role gives that role 75 permissions including Manage/Create/Edit/Delete User and Reset Password — granted by product code (`Utility::addNewData()`) that runs on every successful login. So UserPolicy::update() already admits the live operator. Engineering recommended declining §8.1 as superseded and surfaced the larger question instead; **the owner answered both on 2026-11-30 and the engineering the answer authorises has landed.** All three parts are implemented and asserted: (1) **no `platform-operator` role is created** — the absence is asserted against a from-zero migration and against the text of every migration, seeder and `Utility.php`, because "we did not build it" is otherwise unobservable; (2) **`Utility::addNewData()` is untouched**, and the test DRIVES it and reads the grant back rather than asserting from the source; (3) **`StoreController::edit()`/`update()` now ask `StorePolicy::administerIdentity`**, which requires `Edit User` **and** the byte-identical operator comparison that shipped. **Measured through the real route BEFORE the gate:** an operator holding an EMPTY permission set took `users.name` `'ORIG MERCHANT'` → `'REWRITTEN MERCHANT'`, `users.email` → `'attacker@example.test'`, `stores.name`, `stores.slug` `'orig-slug'` → `'rewritten-store'` and `stores.email` in one 302, with `audit_logs` 0 → 0 rows, and `GET /stores/{userId}/edit` answered **200**. **AFTER:** the same request answers 302 with `Permission denied.`, all five columns unchanged, and the read door 302 instead of 200; the operator holding `Edit User` still does the work and the change now writes one `store_identity_updated` audit row naming the actor and both before/after identities. The permission is `Edit User` — the sibling identity door's own ability — asked BEFORE operator status, which is the owner's recorded decision of 2026-11-10 quoted in §8.1 itself (*"Preserve least-privilege authorization ... Do not reorder the policy merely to bypass a permission denial"*) and the same composition `UserPolicy::update()` uses, so the two identity doors cannot drift. The operator comparison is NOT normalised to `UserPolicy::isOperator()`: that would ADMIT a `'Super Admin'` row this door refuses today, against the owner instruction of 2026-11-11, and the disagreement with MySQL's collation stays reported rather than resolved.
- **Evidence:** PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §6.4; `OWNER-DECISION-PACKAGE.md` *DECIDED 2026-11-30 (batch six)*; `app/Policies/StorePolicy.php`; `tests/Unit/Security/P25K04StoreIdentityPolicyTest` (9 cases — the policy's truth table, the four unnormalised operator spellings, the declined role's absence and the preserved grant driven through `addNewData()`); `tests/Feature/Security/P25K04MerchantIdentityDoorTest` (10 cases through the real routes, including a premise that the routes carry no `abort()`ing authorization middleware and a premise that the `xss` updater gate did not answer instead of the handler); `tests/Support/bin/mutate-j21-p25k04.py` (13 `P25K04/*` mutations, 12 CAUGHT, 1 declared equivalent).
- **Gap:** **None on this row.** Two things are deliberately NOT done and are named rather than folded in. The `edit()`/`update()` **route-parameter mismatch** — `edit()` takes a USER id and `update()` a STORE id, so a number that is a valid id of both kinds writes to the wrong store — is pre-existing, operator-only and unchanged; it is recorded on `StoreController::edit()`'s own docblock and is a behavioural change rather than an authorization one. And the `== 'super admin'` / `utf8mb4_unicode_ci` disagreement is preserved on purpose, pinned in the admitting direction by `test_the_operator_test_is_not_broadened`, because resolving it would broaden the door.
- **Responsible:** closed
- **Next action:** None. The two named residuals above are separate items and neither is this requirement.

### `P2.5-K-05` — K. Security items the directive named

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** The test suites must run to completion and the known-outcome set must be asserted in both directions; "Do not manufacture green results or weaken checks"; nothing added to `.github/known-test-outcomes.json`.
- **Source:** `CLAUDE.md §2 (autonomous execution); PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §4 and §4.1`
- **Expected behaviour:** Unit, Contract and the Feature known-outcome gate green, with the declared failure set unchanged.
- **Actual behaviour:** On the final integrated tree: Unit 1,639 passed / 12,222 assertions; Contract 38 passed / 149; Feature 8,439 testcases, 8,436 passed, 2 failed, 1 skipped; known-outcome gate OK — "2 declared failures, 1 declared skip, 0 errors, and nothing undeclared". `.github/known-test-outcomes.json` differs from main by two lines and that change only re-measured a stale file:line INSIDE an already-declared entry; no entry added or removed. The gate caught three real regressions introduced by repairs during the phase (twelve shifted log lines, FinanceControlLabellingTest asserting attribute order, and a +28 line shift from the §5.5 repair) and each time the fix was to correct what the gate defended.
- **Evidence:** PHASE-2.5-OFFICIAL-CLOSURE.md §5.1; PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §4, §4.1, §4.3. I independently ran four test classes (DarkModalSurfaceContrastTest, StoreSyriaBrandTokensTest, HeaderGreetingBidiTest: 24 passed / 270 assertions; VisualAcceptanceCorrectionsTest: 27 passed / 126 assertions) — all green on the current tree.
- **Gap:** The two declared Feature failures are real and named: RegistrationTest (a fixture gap exposing a latent robustness defect — a missing `admin` role would register a user with no role and no error) and ProfileTest (GET /profile answers 500 with `Attempt to read property "slug" on null` for a User with no current_store and no store they created). The one declared skip is SCHEMA-01: `newsletters.user_id` is written by AccountProfileController::add_newsletter and no migration declares it.
- **Responsible:** phase
- **Next action:** The two declared failures and the SCHEMA-01 skip are real defects carried forward; they belong in a project-wide gap register, not only in a test manifest.

### `P2.5-K-06` — K. Security items the directive named

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Final-acceptance directive item 9: "Ensure merging does not trigger a deployment and does not activate the deferred `.htaccess` rules."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-MERGE-SAFETY.md:3 (owner question, quoted); OFFICIAL-CLOSURE §12.9`
- **Owner decisions:** Owner final-acceptance directive item 9.
- **Expected behaviour:** Prove merging is inert with respect to deployment and to public access.
- **Actual behaviour:** Proven, and it found a real defect of the branch's own making. No deployment can be triggered: three workflows in Laravel, one in Flutter; four actions between them (checkout, upload-artifact, gitleaks, setup-php), none able to ship files; the three deploy-shaped grep hits in ci.yml are prose in comments; no .cpanel.yml or auto-deploy manifest; no tracked git hooks; core.hooksPath set nowhere. The branch HAD committed the deny rules into both .htaccess files, which would have armed on the next `git pull` on the live host; they were lifted out and both served files are now directive-identical to origin/main.
- **Implementation:** docs/security/p1-sec-40-apache-deny.conf; tests/Unit/Security/DumpAndVcsPathsAreDeniedTest.php
- **Evidence:** PHASE-2.5-MERGE-SAFETY.md (including two falsification tests that FAIL when a deny directive is re-added to either served file); PHASE-2.5-OFFICIAL-CLOSURE.md §12.9
- **Gap:** One thing could not be checked: repository webhooks — that GitHub API path returns 403 to the session. Recorded as unverified rather than cleared.
- **Responsible:** owner dependency
- **Next action:** Owner: check Settings -> Webhooks once, to close the one unverified channel.

### `P2.5-K-07` — K. Release readiness

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Green CI is necessary evidence, not proof that a production release is ready." The four states must be distinguished and not claimed until their requirements hold: ENGINEERING COMPLETE, OWNER ACCEPTED, MERGED TO MAIN, PRODUCTION RELEASE READY.
- **Source:** `CLAUDE.md §2 principle 3; docs/development/phase-2.5/PHASE-2.5-OFFICIAL-CLOSURE.md §0 and §11`
- **Owner decisions:** Owner deferral of P1-SEC-40; Phase 01 release gates predate this phase.
- **Expected behaviour:** Each state is reported separately with its own verdict and its own decider.
- **Actual behaviour:** Kept apart rigorously and repeatedly. At closure: ENGINEERING COMPLETE YES; OWNER ACCEPTED NO; MERGED TO MAIN NO; PRODUCTION RELEASE READY NO. The acceptance report leads with "The two things that are true at once" and refuses release readiness on four named grounds. An earlier version of the engineering closure report collapsed two of these into one row and the correction is recorded rather than quietly edited.
- **Evidence:** PHASE-2.5-OFFICIAL-CLOSURE.md §0, §11; PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md §1, §9; PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §1
- **Gap:** PRODUCTION RELEASE READY remains NO and nothing in Phase 2.5 changes it: the security exposure is owner-deferred and unresolved, and "the Phase 01 release gates remain outstanding and were not in this directive's scope".
- **Responsible:** owner dependency
- **Next action:** Keep Phase 01's release gates and #120 visible in any release decision; neither is waived by Phase 2.5's merge.


## Phase 03 Storefront, Themes, Official Website and Documentation (M0–M7)

### `P03-A-01` — 03-A Existing storefront themes

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Inventory the three existing storefront themes, templates, routes and current configurability."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-A (line ~145)`
- **Expected behaviour:** A measured inventory of stylique/techzonix/greentic — view counts, theme selection mechanism, settings taxonomy — exists and is checkable.
- **Actual behaviour:** Verified against code: themes/ holds exactly stylique, techzonix, greentic; each has views/main_file.blade.php and front_end/layouts/app.blade.php; theme selection is stores.theme_id resolved by ActiveTheme middleware + ViewServiceProvider + a View::composer (read app/Providers/ViewServiceProvider.php:85-106). The prep inventory and PHASE-03-M1-THREE-THEME-BASELINE.md record blade counts and the ~520-key settings files, and M0/M1 fixtures cover all three themes plus the empty-theme_id fallback store.
- **Implementation:** docs/development/phase-3/fixtures/, docs/development/phase-3/tools/seed-storefront-fixture.php
- **Evidence:** docs/development/phase-3/PHASE-03-M0-STOREFRONT-BASELINE.md; PHASE-03-M1-THREE-THEME-BASELINE.md; evidence/m1-storefront-baseline-2026-11-12/ (5 store directories)
- **Responsible:** phase 03
- **Next action:** None.

### `P03-A-02` — 03-A Existing storefront themes

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "Deliver a consistent, premium responsive storefront experience for each, without replacing working WorkDo controllers or commerce paths."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-A (line ~146)`
- **Expected behaviour:** All three themes are visually upgraded and tokenised, render at mobile/tablet/desktop, and no WorkDo commerce controller is replaced or duplicated.
- **Actual behaviour:** M2 tokenised all three themes and added storefront dark mode and a per-store appearance preference; evidence/m2e-all-stores-2026-11-12/ holds captures for 5 stores x 7 routes x {en,ar} x {light,dark} x 3 viewports. guard-no-workdo-changes reports packages/workdo/ untouched. I did not re-run the harness; I verified the capture files and matrix JSON exist on disk. No owner visual acceptance has occurred for any Phase 03 surface — grep for 'visual acceptance' in phase-3 docs returns only references to Phase 2.5's.
- **Implementation:** themes/{stylique,techzonix,greentic}/, public/css/storefront-appearance.css
- **Evidence:** docs/development/phase-3/evidence/m2e-all-stores-2026-11-12/*/storefront-matrix.json and PNGs; PHASE-03-M2-PREMIUM-STOREFRONTS.md §4
- **Gap:** 'Premium' was never accepted by a human: no owner visual acceptance for Phase 03, unlike Phase 2.5 where 24 surfaces were visually accepted after thirteen corrections. The browser harnesses are manual tools — grep of .github/workflows/ci.yml finds no reference to storefront-matrix.cjs, platform-site-matrix.cjs, verify-a11y-matrix.cjs or any Phase 03 .cjs tool, so none of this evidence is regenerated or gated by CI.
- **Responsible:** owner (visual acceptance) + phase 03
- **Next action:** Put the Phase 03 storefront captures in front of the owner for visual acceptance in the Phase 2.5 shape, and decide whether the harnesses become CI gates or are declared manual-by-design.

### `P03-A-03` — 03-A Existing storefront themes

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Validate product discovery, collections, product detail, cart and checkout UX against the existing engine." (The Master Plan scope line for Phase 03 likewise names "shopper experience, checkout UX".)
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-A (line ~147); CLAUDE.md §4 Phase 03 row`
- **Expected behaviour:** Each named surface — discovery, collections, PRODUCT DETAIL, cart and CHECKOUT — is driven and its UX validated in the agreed combinations.
- **Actual behaviour:** Measured from the evidence directories: the captured route set is exactly home, product_list, collections, cart, wishlist, track_order, contact_us (7 routes) in M1 and again in M2-E. Product detail and checkout appear in NO capture set. PHASE-03-M1-THREE-THEME-BASELINE.md §5.4 states it plainly: 'No product-detail or checkout-flow capture. /product/{slug} needs a per-store product slug the harness does not yet thread through; the 16-route HTTP sweep covers their status only.' The a11y/vitals matrix is narrower still — PHASE-03-M2-PREMIUM-STOREFRONTS.md:178 records 'routes \| 4 — /home, /product-list, /cart, /login'.
- **Evidence:** Route set derived from `ls docs/development/phase-3/evidence/m2e-all-stores-2026-11-12/damascus-textiles/`; PHASE-03-M1-THREE-THEME-BASELINE.md §5.4; PHASE-03-M2-PREMIUM-STOREFRONTS.md:178
- **Gap:** Product detail and checkout — the two highest-value shopper surfaces — were never captured, never contrast-checked, never axe-scanned and never UX-validated in Phase 03. An HTTP status sweep is not UX validation. No owner decision defers them.
- **Responsible:** phase 03 (unclosed)
- **Next action:** Thread a per-store product slug through the harness, capture /product/{slug} and the checkout flow in the agreed combinations, and run axe and contrast over both; or obtain an explicit owner deferral naming them.

### `P03-A-04` — 03-A Existing storefront themes

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Design Arabic RTL and English LTR, light/dark where supported, mobile/tablet/desktop, accessibility, keyboard operation and performance."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-A (line ~148)`
- **Expected behaviour:** All seven named dimensions, including keyboard operation, are designed and checked for the storefront.
- **Actual behaviour:** AR-RTL/EN-LTR, light/dark and three viewports are captured (M2-E, 160 loads); axe reports 0 WCAG A/AA nodes; LCP/CLS measured over 80 loads. KEYBOARD OPERATION IS NOW MEASURED (corrected 2026-11-30: this clause was stale) over 60 pages — 3 themes x 2 locales x 5 surfaces x 2 APPEARANCES, 1798 checks, 646 focus stops per appearance, by `tests/Support/bin/check-storefront-keyboard-live.cjs` in real Chromium: PHASE-03-M7-INTEGRATION.md §7 states 'Keyboard order, focus management, whether a label describes its control... are not measured and not claimed', and PHASE-03-M4-THEME-EDITOR-PLAN.md:~300 measured 'neither first-party sortable has any keyboard path (keydown count 0 in both)'. INP is explicitly not measured (M2 §4.4).
- **Implementation:** themes/*, public/css/storefront-appearance.css
- **Evidence:** PHASE-03-M2-PREMIUM-STOREFRONTS.md §4.3–4.4; PHASE-03-M7-INTEGRATION.md §7
- **Gap:** Keyboard operation — an explicitly named original requirement — has no evidence of any kind on the storefront. Human accessibility review is listed as an outstanding owner item, which covers review but not the engineering requirement to DESIGN for keyboard operation.
- **Responsible:** phase 03 (unclosed) + owner (human review)
- **Next action:** Measure keyboard operability of the storefront (tab order, focus visibility, operable controls) and record it; treat the human a11y review as a separate owner item rather than the discharge of this requirement.

### `P03-ACC-01` — Acceptance criteria — evidence integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "No capture may be a redirect, a refusal toast, a reused file or a blank page claimed as a screen. The three Phase 2.5 integrity gates run unchanged over storefront evidence."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Acceptance criteria / Evidence`
- **Expected behaviour:** Integrity gates run over Phase 03 evidence and catch reused or refused captures.
- **Actual behaviour:** The gates exist and were run: check-distinct-surface-captures.py, detect-refusal-toast-captures.py and a new Phase 03 tool check-cross-store-captures.py, which PROJECT-STATE records as finding 28 collisions on the first Phase 03 evidence run (and records that the Phase 2.5 tool had hardcoded its own path and silently ignored arguments). M7's premise model is stricter still: a row counts only if the page is not the error page, the content area holds real text, dir agrees with the locale, the surface's own content marker is present and nothing was fetched off-origin — and the light/dark pair is compared AS A PAIR.
- **Implementation:** docs/development/phase-3/tools/
- **Evidence:** docs/development/phase-3/tools/check-cross-store-captures.py; PHASE-03-M2-PREMIUM-STOREFRONTS.md:314; PHASE-03-M7-INTEGRATION.md §3; PROJECT-STATE.md §Phase 03 tooling
- **Gap:** The gates ran over the evidence that exists; they cannot speak for the surface that was never captured (P03-E-03).
- **Responsible:** phase 03
- **Next action:** None.

### `P03-ACC-02` — Acceptance criteria — bilingual (OWNER-SUSPECTED GAP E)

**Status: VERIFIED COMPLETE**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `VERIFIED COMPLETE`, and the register was right.** The two canonical documents disagreed for
> seven requirement ids and NOTHING CROSS-CHECKED THEM, so the disagreement was invisible;
> all seven leaned the same way, with this document understating what had been delivered.
> That is the safe direction and still wrong, because §4.1 forbids a figure that is not the
> exact one. Checked against the code and the commit before this line was changed, not
> taken from the register.
>
> The Arabic acceptance numbers are closed and ratcheted in BOTH directions. Re-measured against this tree: en.json 4,676 keys, ar.json 4,670; missing Arabic rows 35, each triaged with a reason per group, and 35 rows are UNtranslated ON PURPOSE rather than by omission.
>
> Evidence: `GAP-096` in `MASTER-PLAN-GAP-REGISTER.md`, commit `a7b502dd`. The original wording of this
> section is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** "Arabic and English both correct in logical and visual order; the inventory's measured gaps — 35 English keys with no Arabic row, 28 Arabic values identical to their key, 31 with no Arabic script — are closed or explicitly accepted with a reason."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Acceptance criteria / Bilingual (lines 266-270); the counts are from §Measured inventory line 95`
- **Expected behaviour:** Each of the three named gaps is either closed or dispositioned with a written reason.
- **Actual behaviour:** MEASURED BY ME TODAY against resources/lang/en.json and ar.json: en 4,111 keys, ar 4,107; English keys with no Arabic row = 35 (UNCHANGED); Arabic values byte-identical to their key = 29 (was 28 — one WORSE); Arabic values containing no Arabic-script character = 31 (UNCHANGED). None is closed. And none is dispositioned: grep for '35 English', '28 Arabic', 'no Arabic-script' across phase-3 docs and PROJECT-STATE returns only the two places in the plan that state the requirement. The only ratchet in place, TranslationFileIntegrityTest, bounds a DIFFERENT number — the 31 ar.json keys that en.json does not declare (the surplus), which M5 §9 correctly reports as unchanged. Phase 03 added ~380 new Arabic strings, so the file grew while the measured defects did not move.
- **Evidence:** Direct measurement of resources/lang/{en,ar}.json
- **Gap:** A named acceptance criterion with named numbers was neither met nor dispositioned, and the ratchet that exists measures something else, which makes the gap easy to mistake for closed.
- **Responsible:** phase 03 (unclosed)
- **Next action:** Close the 35 missing Arabic rows and triage the 29 key-identical and 31 non-Arabic-script values; or write the acceptance with a reason per group and add a ratchet on those three numbers so they cannot drift again.

### `P03-ACC-03` — Acceptance criteria — correctness and isolation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "The three existing themes keep rendering for stores already configured against them, including the store whose theme_id is empty."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Acceptance criteria / Correctness and isolation`
- **Expected behaviour:** An empty theme_id store renders correctly, with a dir attribute and real stylesheets, in both languages.
- **Actual behaviour:** Closed in M0.4 and carried through every later capture set: the fixture store p3fixt-no-theme has its own capture directory in m1-storefront-baseline, storefront-baseline-2026-11-12b and m2e-all-stores, covering 7 routes x 2 locales x 3 viewports (x 2 appearances at M2-E). The original defect — no dir attribute and a themes//assets/css/rtl-main-style.css link that exists in no theme — was named in the prep inventory and the fixture exists specifically to hold it closed.
- **Implementation:** resources/views/front_end/layouts/app.blade.php; theme RTL assets
- **Evidence:** docs/development/phase-3/evidence/*/p3fixt-no-theme/ (three capture sets); PHASE-03-M0-STOREFRONT-BASELINE.md
- **Responsible:** phase 03
- **Next action:** None.

### `P03-ACC-04` — Acceptance criteria — honesty

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Known failures and skips reported as they are; no ratchet widened to force green."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Acceptance criteria / Honesty`
- **Expected behaviour:** The known-outcome manifest is not padded and ratchets are not relaxed.
- **Actual behaviour:** Honoured, and visibly so. Gates at close: Unit 1845/1 skipped, Contract 45, Feature 8,828 passed with 2 declared failures and 1 declared skip, known-outcome gate matching the manifest exactly with nothing added. When a ratchet fired during M7 (ResidualTenancyExposureTest's line-absolute raw-query census moved because M5/M6 added lines above getRelatedSlugs()), the census was re-read rather than renumbered and the move recorded. Every control in M5 and M6 was falsified by removal — 25 named falsifications, each re-run.
- **Implementation:** .github/known-test-outcomes.json (unchanged)
- **Evidence:** PHASE-03-FINAL-REPORT.md §7 and §8; PHASE-03-M5-OFFICIAL-WEBSITE.md §8 falsification table; PHASE-03-M6-DOCUMENTATION-CENTRE.md §6
- **Responsible:** phase 03
- **Next action:** None.

### `P03-ACC-05` — Acceptance criteria — honesty

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Anything blocked gets a disposition, not a silent omission."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Acceptance criteria / Honesty`
- **Expected behaviour:** Every incomplete item appears in an outstanding list with a disposition.
- **Actual behaviour:** Partly. PHASE-03-FINAL-REPORT.md §9 lists nine owner items and the deferred reorder UI, and §10 is unusually candid about what the numbers do not say. But several incomplete items appear in NO outstanding list: SEO in any form (P03-MP-01/02), product-detail and checkout captures (P03-A-03), the editor's missing four-combination capture (P03-E-03), the editor shell never moved onto the design system (P03-B-02), the reorder UI's WCAG 2.1.1 keyboard failure (P03-B-07), docs editorial ownership / version labels / release process (P03-D-04/05), the official site being unlinked from `/` (P03-C-02), content management for the official site (P03-C-05), and the three named Arabic translation gaps (P03-ACC-02). Phase 2.5 produced a BLOCKED-DISPOSITIONS document; Phase 03 produced none.
- **Evidence:** PHASE-03-FINAL-REPORT.md §9; absence of any phase-3 dispositions document (`ls docs/development/phase-3/`)
- **Gap:** At least nine incomplete items left Phase 03 with no disposition of any kind — the precise failure mode the owner's rule exists to prevent.
- **Responsible:** phase 03 (unclosed)
- **Next action:** Produce a Phase 03 dispositions document carrying every row in this matrix that is not VERIFIED COMPLETE, each with a named disposition.

### `P03-B-01` — 03-B Controlled visual theme editor

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Provide a section-based visual editor with an explicit allowlist of configurable blocks, theme tokens and settings; no arbitrary executable HTML/JS and no bypass of existing permissions."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-B (line ~152)`
- **Expected behaviour:** Only allowlisted fields are editable; executable markup is refused; the editor cannot bypass permissions.
- **Actual behaviour:** Verified in code: app/Support/Theme/ThemeFieldCatalog.php derives the editable-field allowlist from the themes' own JSON; app/Support/Theme/ThemeSettingValidator.php refuses '<script\|iframe\|object\|embed\|applet\|form\|meta\|link\|base\|style\|svg' and the 'javascript:\|vbscript:' URL schemes with named reasons, and refuses unknown field types rather than allowing them. app/Support/Theme/ThemeFieldTree.php supplies page->section->field grouping and is pinned to editableFields() in both directions.
- **Implementation:** app/Support/Theme/ThemeFieldCatalog.php, ThemeSettingValidator.php, ThemeFieldTree.php
- **Evidence:** tests/Feature/Theme/ThemeFieldTreeTest.php, ThemeConfigurationServiceTest.php; M3-C allowlist derivation described in PHASE-03-M3-THEME-VERSIONING.md §9
- **Responsible:** phase 03
- **Next action:** None.

### `P03-B-02` — 03-B Controlled visual theme editor

**Status: VERIFIED COMPLETE** *(2026-11-30 — the engineering and the evidence; HUMAN VISUAL ACCEPTANCE IS A SEPARATE STATE AND HAS NOT HAPPENED, see the caveat under Gap)*

- **Requirement (original wording / faithful reference):** "A merchant-facing theme editor experience on the merchant web admin, bilingual AR (RTL) and EN (LTR)" with sections, preview, publish, rollback and permissions; M4-7 required "a four-combination capture (LTR/RTL x light/dark) with contrast checked".
- **Source:** `docs/development/phase-3/PHASE-03-M4-THEME-EDITOR-PLAN.md §1 (line 136-144) and §M4-7 (line 276)`
- **Expected behaviour:** The editor shell is rebuilt on the Store Syria Design System and proven to render correctly in all four combinations with contrast checked.
- **Actual behaviour (as recorded before 2026-11-30, kept because it is what the gap WAS):** The editor exists and is bilingual at the string level (M4-8, 151 Arabic strings, pinned by a test that walks the real theme JSON). But the shell was NOT moved onto the design system: resources/views/theme_customize/customize.blade.php still hard-codes '#f8f9fa', '#e9ecef' — the exact values M4-7 flagged — and carries only 3 'ss-' matches, which M4-7 measured as all breadcrumb. Only _version-panel.blade.php (10 matches) uses DS components. Admin dark mode is server-side via style-dark.css, so those hard-coded light values stay light. No four-combination capture of the editor exists anywhere in the repository. **The literals were repaired on 2026-11-26 (`GAP-113`'s contrast half) and the shell itself on 2026-11-30 — see the two entries below.**
- **Implementation:** app/Http/Controllers/ThemeCustomizeController.php, app/Http/Controllers/ThemeVersionController.php, resources/views/theme_customize/
- **Evidence:** None for rendering. grep of resources/views/theme_customize/*.blade.php for 'var(--ss\|ss-' and for the hard-coded hex values.
- **2026-11-30 — THE SHELL IS ON THE DESIGN SYSTEM, AND BOTH FIGURES ARE MEASURED WITH ONE TOKENISER.** Design-system share of the five views' `class` attributes, comment-stripped: `git show HEAD:` **50 of 568 = 8.8%** before, the working tree **273 of 383 = 71.3%** after. (The disposition document's 46/544/8.5% is the same question with a narrower extraction — it did not read the `'class' => '…'` form inside the `Form::` helper calls that render 23 of `customize.blade.php`'s fields.) **No host COMPONENT class remains in any of the five views**, asserted by an INVERTED census: `ThemeEditorShellDesignSystemTest` enumerates the SAFE set (declared `ss-*`, an explicit Bootstrap grid/spacing list with a reason per pattern, and behaviour hooks each asserted to be read by a script) and fails on anything else, so a host class nobody thought of is caught by default. A forbidden-spellings list would have missed `bg-whight` (sic), `fs-5`, `rounded-circle`, `flex-1` and `input-group-text`, all of which were really there. `store-syria-ds.css` is **byte-unchanged**; one additive token-only sheet, `public/css/store-syria-theme-editor.css`, carries the three things the design system genuinely lacks (a fixed-ratio theme thumbnail, a VERTICAL rail — `.ss-tabs` is a horizontal strip — and the four rules that were a pushed `<style>` block).
- **AND THE GENERATED FORM MOVED, WHICH IS THE BRANCH THE DISPOSITION LEFT OPEN.** `customize.blade.php` is 234 of the 383 tokens and renders 23 field types from each theme's own JSON; its controls are now `ss-field`/`ss-label`/`ss-input`/`ss-select`/`ss-textarea`/`ss-choicegroup`, so the change reaches all three themes' settings. Captured on `/theme-customize/stylique/page/footer`, the only stylique page that renders an image upload, a four-item slider repeater, an icon field and a summernote textarea at once.
- **Six defects found by rendering it that were not contrast failures:** the index had **no empty state** (with an empty `addons` table it is a blank white bar under a correct `h1`, which passes every capture premise); the live theme was identifiable only by the ABSENCE of its "Make Active" button; every card wrapped its contents in `<label for="theme-1">` — the same id on every card, matching no control; the settings form rendered **two identical `Save` submits**; three repeater delete controls had **no accessible name at all**; and the `icon` field's picker trigger was bootstrap-iconpicker's `icp icp-dd`, whose plugin appears in **no** script or stylesheet in this repository, so it opened an empty Bootstrap dropdown.
- **Implementation:** resources/views/theme_customize/{index,pages,customize,order,_version-panel,customize-script}.blade.php, public/css/store-syria-theme-editor.css
- **Evidence:** docs/development/phase-3/evidence/p03-b02-theme-editor-shell/ (20 PNGs + README + measure-before/after.txt); tests/Unit/Ui/ThemeEditorShellDesignSystemTest.php (15), ThemeEditorShellLegibilityTest.php (10), tests/Feature/Theme/ThemeEditorShellRendersTest.php (7); tests/Support/bin/mutate-p03-b02-theme-editor-shell.py — **13 mutations, all caught**; revert proof: 20 of the 32 tests redden and the harness returns to 10 findings in 3 groups.
- **Gap:** **Human visual acceptance of a merchant-facing redesign has not happened and is not engineering's to give.** The captures exist; nobody has approved them. Also outstanding and recorded rather than fixed: `span.dash-mtext` at 2.58:1 dark on every one of these screens (`D-25`, the owner's scope decision); the Summernote toolbar, which is a third party's chrome inside the textarea; and **30 of the 31 section/page `detail` strings across the three themes have no Arabic** — visible in these captures on all 25 page cards and under every section-editor title. Not a regression (the `__()` call is byte-identical before and after) and NOT visible to `ArabicUiCoverageTest`, whose census extracts `__()` over string LITERALS while the whole theme taxonomy is `__()` over a variable.
- **Responsible:** owner (visual acceptance)
- **Next action:** Owner review of the 20 captures in `evidence/p03-b02-theme-editor-shell/`. No engineering action is outstanding on this row.

### `P03-B-03` — 03-B Controlled visual theme editor

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Separate preview/draft from publish and preserve backwards compatibility for existing storefront configurations."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-B (line ~153)`
- **Expected behaviour:** A draft can be previewed without touching the live projection; shoppers keep seeing the published configuration; existing stores keep working.
- **Actual behaviour:** Verified: routes/web.php declares a separate 'theme.draft' middleware group for draft save/preview beside the 'theme.editor' management group; the preview renders through the real storefront handler (HomeController::storeSlug) via a request-scoped ThemePreviewContext bound 'scoped' not 'singleton'. Tests drive the real behaviours by name: test_the_preview_shows_the_draft_while_the_public_shop_still_shows_published, test_previewing_does_not_change_published_data, test_the_preview_response_is_not_cacheable, test_a_draft_does_not_survive_into_a_later_anonymous_request.
- **Implementation:** app/Support/Theme/ThemePreviewContext.php, routes/web.php:1542-1570, app/Http/Controllers/ThemeCustomizeController.php
- **Evidence:** tests/Feature/Theme/ThemeDraftPreviewRouteTest.php (10 named tests), ThemePreviewSeamTest.php
- **Responsible:** phase 03
- **Next action:** None.

### `P03-B-04` — 03-B Controlled visual theme editor

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Enforce store ownership and policy checks on every editor, preview and publish API." Acceptance criterion: "Every editor, preview, publish and rollback path carries a negative cross-tenant test, including the null/unresolved store case."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-B (line ~154) and §Acceptance criteria / Correctness and isolation`
- **Owner decisions:** OWNER DECISION, 2026-11-15, quoted in PHASE-03-M4-THEME-EDITOR-PLAN.md §OWNER DECISION: publish and rollback require Manage Themes; 'A global permission alone must NEVER authorize access to another tenant'; 'Do not infer tenant ownership from type=admin alone'; no separate Publish Theme permission; one boundary on all eight routes, both verbs.
- **Expected behaviour:** One boundary on all theme routes, both verbs; a global permission never authorizes another tenant; the operator never falls back to store 1.
- **Actual behaviour:** Verified in routes/web.php:1513-1570 — eight theme routes inside the 'theme.editor' group plus a 'theme.draft' membership group. ThemeEditorGate resolves the store through the gate, never getCurrentStore(). The matrix test drives the owner, same-tenant permission holder, operator-with-named-store, zero-permission staff, another tenant's permission holder, another tenant's merchant, a demoted merchant, the operator with no store, and the unauthenticated caller, and names test_a_global_permission_never_authorizes_another_tenants_store.
- **Implementation:** app/Support/Theme/ThemeEditorGate.php, app/Http/Middleware (theme.editor / theme.draft), routes/web.php:1513-1570
- **Evidence:** tests/Feature/Theme/ThemeEditorAuthorizationMatrixTest.php (14 named tests), ThemeEditorGateTest.php, ThemeDraftPreviewRouteTest.php cross-tenant cases, tests/Feature/Platform/NullTenantGuardCanaryTest.php
- **Gap:** Minor: `theme-customize/file-get` is inside the gated group but no test drives that URI directly (grep of tests/ for 'file-get' returns no match). The boundary is the group, so it is covered by construction rather than by a named test.
- **Responsible:** phase 03
- **Next action:** Add one direct test for theme.file.get so the guard cannot go missing if the route is later moved out of the group.

### `P03-B-05` — 03-B Controlled visual theme editor

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Version configuration safely and provide rollback for drafts/published themes without mutating product or checkout business data."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-B (line ~155)`
- **Expected behaviour:** Atomic publish with conflict detection, readable history and a working rollback that touches no commerce data.
- **Actual behaviour:** Four additive migrations with engine-enforced integrity (including a composite key making cross-tenant publication impossible), a canonical payload hash, publish/rollback/history over HTTP, lazy capture of a store's first version on first editor open or draft save (no backfill, which the owner reserves), optimistic conflict detection with the expected-live-version carried in the form, and a refusal audit. Rollback proved end to end over HTTP, including that it appends a publication event. Six two-process races proved on MariaDB via tests/Support/Security/bin.
- **Implementation:** app/Services/Theme/ThemePublishingService.php, app/Support/Theme/ThemePayload.php, database/migrations/2026_11_13_* and 2026_11_15_000100_*
- **Evidence:** tests/Feature/Theme/ThemePublishRoutesTest.php (rollback restores the baseline and appends an event, lines ~301-340), ThemePublishingServiceTest.php, ThemeBaselineVersionTest.php, ThemeWriteUnderCallerTransactionTest.php; MariaDB concurrency harness described in PHASE-03-M3-THEME-VERSIONING.md §9-§12
- **Gap:** Version snapshots cover SETTINGS ONLY — section ordering is not in a snapshot, so publish and rollback cannot restore an ordering (measured and stated at PHASE-03-M4-THEME-EDITOR-PLAN.md §M4-9 point 2). That is a real limit of 'version configuration', recorded here rather than left implicit.
- **Responsible:** phase 03
- **Next action:** Record the settings-only scope of a version as a known limit on the rollback contract, and fold ordering into the snapshot if and when P03-B-06 is closed.

### `P03-B-06` — 03-B Controlled visual theme editor (OWNER-SUSPECTED GAP A)

**Status: PARTIALLY IMPLEMENTED**

> **ADVANCED 2026-11-26.** This section read `NOT IMPLEMENTED`. A saved section ordering now changes the rendered home page, in all three themes and both locales. `app/Support/Theme/StorefrontSectionOrder.php` plus a `@push`/`@stack` sequence in each `main_file.blade.php`; proved in a real Chromium (148 checks, 0 failed, painted order rather than DOM order). The ENGINEERING deferral recorded in `PHASE-03-FINAL-REPORT.md` §9 is discharged -- and CLAUDE.md §4.1 is explicit that an engineering report deferring something was never an owner deferral. **Remaining:** the themes' declared `orders` tokens do not describe their real sections (stylique 5 of 9, techzonix 6 of 9, greentic none), which is owner decision I18.
>
> Evidence: the gap register row, and the phase-3 evidence document named there. The
> original wording of this section is kept below unchanged.

- **Requirement (original wording / faithful reference):** Section ordering is part of a "section-based visual editor": the merchant reorders a page's sections and the storefront renders them in that order. The M4 plan states the test of it directly — M4-9 point 1: "Nothing on the storefront consumes saved ordering (verified exit 1)."
- **Source:** `docs/development/phase-3/PHASE-03-M4-THEME-EDITOR-PLAN.md §M4-9 (lines ~290-305); PHASE-03-EXECUTION-PREP.md §03-B; PHASE-03-FINAL-REPORT.md §9 ("the M4 reorder UI \| deferred")`
- **Owner decisions:** None found. The only Phase 03 owner decision on record (2026-11-15) concerns the theme-route authorization model, not ordering.
- **Expected behaviour:** A saved section order changes what a shopper sees on the storefront.
- **Actual behaviour:** CONFIRMED BY CODE, NOT BY THE REPORT. The order can be saved and is validated: ThemeCustomizeController::updateOrder() (line 592) writes theme_customize_orders keyed on (store_id, theme_id, page_slug) after validating page_slug and the tokens against the theme. But NOTHING READS IT BACK FOR RENDERING. ThemeCustomizeOrder::resolveFor() has exactly ONE caller in the entire application — ThemeCustomizeController.php:559, inside changeOrder(), i.e. the editor screen itself redisplaying what was saved. grep for ThemeCustomizeOrder/resolveFor/theme_customize_orders across app/, themes/ and resources/ finds no storefront consumer; HomeController does not reference it. I read themes/stylique/views/main_file.blade.php directly: the home page is a FIXED sequence of hard-coded <section> blocks each gated only by `$themeSettings['<section>_status'] == 1` — slider, logo, ... blog, service — with no ordering variable anywhere. Three copies, one per theme. So a merchant drags sections, gets 'Order change successfully.' and the shop renders unchanged.
- **Implementation:** Partial only: app/Http/Controllers/ThemeCustomizeController.php:592-660 (write), app/Models/ThemeCustomizeOrder.php (resolveFor), resources/views/theme_customize/order.blade.php (jQuery UI sortable UI)
- **Evidence:** None — and an order value CAN be saved, which is exactly the false signal the owner warned about.
- **Gap:** The feature is non-functional end to end. PHASE-03-FINAL-REPORT.md §9 lists 'the M4 reorder UI \| deferred; waits on the storefront consuming saved ordering (Phase 04)' — an ENGINEERING deferral with no owner decision cited anywhere, so it is not OWNER-APPROVED DEFERRED. Worse, the landing place named for it does not exist: grep of docs/development/phase-4/*.md for 'reorder', 'section ordering' or 'theme_customize_orders' returns nothing relevant, and Phase 04 is closed. The deferral fell through.
- **Responsible:** owner decision required; then phase 03 or a named later phase
- **Next action:** Raise this to the owner as an open Phase 03 requirement with no owner deferral and no receiving phase; decide whether to make the three main_file.blade.php templates consume ThemeCustomizeOrder (and add ordering to the version snapshot) or to withdraw the reorder screen from the product so it stops promising an effect it does not have.

### `P03-B-07` — 03-B Controlled visual theme editor

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "...accessibility, keyboard operation..." applied to the editor's reorder control. M4-9 measured the defect: "neither first-party sortable has any keyboard path (keydown count 0 in both), a WCAG 2.1.1 and 2.5.7 failure for any reorder UI shipped as-is."
- **Source:** `docs/development/phase-3/PHASE-03-M4-THEME-EDITOR-PLAN.md §M4-9 (line ~303); PHASE-03-EXECUTION-PREP.md §03-A/03-E accessibility criteria`
- **Expected behaviour:** The reorder control is operable by keyboard, or it is not shipped.
- **Actual behaviour:** Measured when this row was written: `grep -c keydown resources/views/theme_customize/order.blade.php` returned 0, alongside `tabindex` 0 and `role=` 0 — the screen shipped a jQuery UI `.sortable()` with `disableSelection()` and no keyboard path, at the named route theme.customize.order. M4-9 fixed the third-party jQuery UI load and the input validation but not the keyboard failure, and the final report did not mention it. **RE-MEASURED AND PARTLY CLOSED 2026-11-25 (`5608bd54`).** The named view now carries native `<button type="button">` move controls per row — a visually-hidden name giving direction and section, `aria-describedby` to a per-row `Position n of N`, `aria-disabled` rather than `disabled` so the end stops stay in the tab order, focus restored after a move, a polite live region, `aria-hidden` on the decorative glyph — and one shared writer for the persisted order, the position text and the end stops, so the drag and the keyboard path cannot disagree. Buttons and not arrow keys **because 2.5.7 wants a non-dragging POINTER alternative** and an arrow-key handler answers only 2.1.1. Verified keyboard-only in a real Chromium: 44 checks across LTR and RTL, 0 failed; 21 mutants caught; with the pre-fix view restored 10 of 13 tests fail. Up/down are **not** mirrored in RTL, which mirrors the inline axis only. **A caution for anyone re-running M4-9's instrument:** `grep -c keydown` on that view now returns 1 and all of it is PROSE in a comment quoting the original finding — zero listeners remain, which the Unit test proves by stripping `{{-- --}}` first. The two sortables the finding covers are not both done: `resources/views/attribute_option/index.blade.php` re-measures at `keydown` 0, and five new strings have no Arabic entry.
- **Implementation:** resources/views/theme_customize/order.blade.php:88-116
- **Gap:** None. Both halves of the original finding are closed and were re-verified on 2026-11-26 rather than taken from the row: the keyboard path exists on BOTH first-party sortables (`theme_customize/order.blade.php` and `attribute_option/index.blade.php`, each with native buttons, `aria-describedby` position text, `aria-disabled` end stops that stay in the tab order, visually-hidden directional names and a live region), and the 2.1.1/2.5.7 failure is carried in `PHASE-03-FINAL-REPORT.md` §9 rather than existing only in an M4 planning document. Buttons and not arrow keys deliberately, because an arrow-key handler satisfies 2.1.1 and NOT 2.5.7 and the original finding names both; and up/down are correctly NOT mirrored in RTL, since RTL mirrors the inline axis and not the block axis.
- **Responsible:** phase 03 (unclosed)
- **Next action:** **Both halves of the original action are done for the named control:** the keyboard reordering path ships, and the gap is now carried explicitly in `PHASE-03-FINAL-REPORT.md` §9 rather than existing only in an M4 planning document. The control was made accessible rather than removed, because removing it is a product decision — `P03-B-06` is untouched and still the owner's, and nothing on the storefront consumes saved ordering, so the control is now fully operable and still changes nothing a shopper sees. Remaining, and the reason this is PARTIALLY and not VERIFIED COMPLETE: the second sortable (`attribute_option/index.blade.php`, which persists by AJAX rather than a hidden input, so the same fix needs the shared writer pointed at its endpoint) and the five untranslated strings, which no coverage census catches because `ArabicUiCoverageTest::SURFACES` does not glob `resources/views/theme_customize/`.

### `P03-C-01` — 03-C Official website (OWNER-SUSPECTED GAP B)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Build on the existing WorkDo LandingPage foundation for the official Store Syria site; avoid a second landing-page engine." Directive fragment quoted in M5: "Build the official company/platform website using the existing WorkDo LandingPage foundation. Do not create a second unrelated landing-page engine..."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-C (line ~158); PHASE-03-M5-OFFICIAL-WEBSITE.md §1 (lines 10-13)`
- **Owner decisions:** None found for this deviation.
- **Expected behaviour:** The official site is built ON the LandingPage foundation — reusing its pages, settings or content model — rather than beside it.
- **Actual behaviour:** WHERE IT SATISFIES THE REQUIREMENT: nothing was replaced or duplicated as an ENGINE — routes/web.php:430-460 adds a plain prefixed group, no block system, no section builder, no second configurable-page mechanism; `/` still routes to HomeController::Landing which returns view('landing-page::layouts.landingpage'). WHERE IT DEVIATES: the seven pages are first-party Blade views (resources/views/platform/*.blade.php) served by a first-party controller; they consume no LandingPage entity, setting or view. M5 §2 gives the measured reason (no PSR-4 entry for Workdo\, so class_exists on a LandingPage entity is false until loadAddons() runs, and landing-pages/{slug} stores HTML in a row needing a production seeder). The reasoning is sound and documented, but it is a DEVIATION from the stated direction, not a fulfilment of it — M5 §2 frames it as 'What is kept from the foundation: / is untouched', which is leaving the foundation alone rather than building on it. No owner decision approving the deviation is recorded.
- **Implementation:** routes/web.php:430-460, app/Http/Controllers/PlatformSiteController.php, resources/views/platform/, public/css/store-syria-platform.css
- **Evidence:** tests/Feature/Platform/PlatformSiteRoutesTest.php (route precedence and controller identity), ReservedStoreSlugTest.php
- **Gap:** The architectural deviation was decided and documented by engineering, not approved by the owner. There is no Phase 03 decision register in which such an approval could live.
- **Responsible:** owner decision required
- **Next action:** Put the deviation to the owner explicitly — first-party code-owned pages instead of LandingPage content — with M5 §2's measurements as the rationale, and record the ruling.

### `P03-C-02` — 03-C Official website (OWNER-SUSPECTED GAP B)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Build the official company/platform website" — i.e. the site a visitor to Store Syria actually reaches.
- **Source:** `docs/development/phase-3/PHASE-03-M5-OFFICIAL-WEBSITE.md §1 (owner directive fragment); PHASE-03-EXECUTION-PREP.md §03-C`
- **Expected behaviour:** A visitor arriving at the platform's front door sees the official Store Syria site.
- **Actual behaviour:** NOT the case today, measured. `display_landing` defaults to 'on' (app/Models/Utility.php:106, database/seeders/DefaultSetting.php:28), so `/` renders the vendored WorkDo LandingPage module (HomeController::Landing, line 124-126). The new official site lives only under /platform, and NOTHING LINKS TO IT: grep of resources/views/ for 'platform.home' / 'platform.features' / 'platform.pricing' / 'platform.docs' outside resources/views/platform/ returns zero hits, and no link exists in the LandingPage module views either. The official site is an unreferenced island reachable only by typing the URL.
- **Implementation:** routes/web.php:430-460; app/Http/Controllers/HomeController.php:43,124-126
- **Gap:** Seven well-built, well-tested pages that no visitor path reaches. Neither the M5 document nor the final report records this; M5 §11 lists outstanding items and this is not among them.
- **Responsible:** owner decision required; then phase 03
- **Next action:** Decide and implement the front door — either /platform becomes the site `/` serves, or the LandingPage content links to it — and record the decision.

### `P03-C-03` — 03-C Official website

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Include the approved bilingual marketing, product explanations, merchant onboarding, pricing representation from canonical plan data, help/contact and privacy/legal links as approved."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-C (line ~159)`
- **Owner decisions:** Owner restriction reserving 'unapproved changes to legal or commercial policy' is cited in M5 §6 as the reason legal copy is a placeholder — a previously approved boundary, correctly applied.
- **Expected behaviour:** All six content areas present, bilingual, with prices read from the plans table and legal/contact content as approved by the owner.
- **Actual behaviour:** Marketing, product explanations, onboarding and pricing are delivered and tested: PlatformSiteController::publishedPlans() reads the plans table, sorts in PHP because price is a string column, filters on the inverted is_disable flag, and no price literal appears in any view; -1 is handled as the unlimited sentinel. Bilingual assertions are written as 'English must be ABSENT'. Contact and legal are deliberately empty: contact links contactus_url where set and otherwise states details are being confirmed; legal gives five documents a stable address and says none is published. Both are recorded as owner content items.
- **Implementation:** app/Http/Controllers/PlatformSiteController.php, resources/views/platform/{pricing,contact,legal}.blade.php
- **Evidence:** tests/Feature/Platform/PlatformPricingTest.php (10), PlatformSiteRoutesTest.php (11), PlatformSiteBilingualTest.php (11); falsification table in PHASE-03-M5-OFFICIAL-WEBSITE.md §8
- **Gap:** The 'as approved' half is not satisfied: published contact details and approved legal text for five documents do not exist. These are legitimately owner content items (the owner's own restrictions reserve legal and commercial policy), but the requirement is not discharged until they land.
- **Responsible:** owner content / legal
- **Next action:** Owner to supply published contact details and approved legal text; until then the pages ship as honest placeholders.

### `P03-C-04` — 03-C Official website

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Content should not promise unsupported functionality or bypass plan/tenant permissions."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-C (line ~160)`
- **Expected behaviour:** Every capability claim is anchored to something that really exists, and the public page is no wider than a signed-in merchant's view.
- **Actual behaviour:** 34 claims live in App\Support\Platform\PlatformCapabilities; a module-backed claim renders only while packages/workdo/<Module> is on disk; theme names are read from themes/. The independent review found and fixed a real widening — publishedPlans() originally ignored the inverted plans.is_disable flag, so the public pricing page advertised plans the operator had switched off, a strictly wider view than a merchant gets.
- **Implementation:** app/Support/Platform/PlatformCapabilities.php, app/Http/Controllers/PlatformSiteController.php
- **Evidence:** tests/Unit/Platform/PlatformCapabilitiesTest.php (10); PlatformSiteRoutesTest::the_features_page_renders_the_filtered_registry_and_nothing_else; the F2 finding and its two tests, PHASE-03-M5-OFFICIAL-WEBSITE.md §10
- **Gap:** One disclosed weakness, carried forward honestly by the team: the page-level 'filtered-out titles must not appear' loop currently has $filtered === 0 and so executes zero assertions; the registry-to-view link rests on the unit test.
- **Responsible:** phase 03
- **Next action:** None required now; the disclosed loop becomes evidence the day a named module is removed.

### `P03-C-05` — 03-C Official website (OWNER-SUSPECTED GAP B — content management)

**Status: PARTIALLY IMPLEMENTED**

> **ADVANCED 2026-11-26.** The capability exists — an operator-only editor makes 51 fields
> across the seven official-site pages editable without a deploy, stored in the EXISTING
> `settings` table with no migration. The CONTENT is not: five legal documents and four contact
> details remain owed by the owner in both languages, and nine fields deliberately ship with no
> wording so the pages say so rather than showing a placeholder.
>
> **The independent review of this change found a live defect it made reachable** — a storeless
> merchant could overwrite the published text through two host settings routes — now closed and
> carried as `GAP-275`. Three owner decisions remain: content outside git with no audit trail,
> delegation to a non-operator, and whether an audit trail is required before the legal
> documents land. The original wording of this section is kept below unchanged.

- **Requirement (original wording / faithful reference):** Implied by "Build on the existing WorkDo LandingPage foundation": the LandingPage module is an operator-editable content builder, so the official site was to be manageable without a code change. No requirement anywhere formally excludes content management.
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-C; PHASE-03-M5-OFFICIAL-WEBSITE.md §2 (the trade-off is described but never excluded)`
- **Owner decisions:** None found.
- **Expected behaviour:** The operator can change the official site's marketing copy, pricing narrative, FAQ entries and legal text through the product.
- **Actual behaviour:** Not possible. All seven pages are Blade templates under resources/views/platform/ with literal copy wrapped in __(); the only dynamic data is the plans table and the capability registry. Changing a headline, an FAQ answer or the legal text requires a code change, review, merge and deploy. There is no admin screen for platform content — grep finds no controller or route for editing it. M5 §2 argues the trade-off (git-diffable, testable, no production seeder) but does not record it as an accepted exclusion, and no owner decision exists.
- **Implementation:** resources/views/platform/*.blade.php (literal copy)
- **Gap:** The official website has no content-management capability and the loss is undocumented as a decision. Note the knock-on: the five legal documents and the contact details, which the owner must supply, can only be published by a developer.
- **Responsible:** owner decision required
- **Next action:** Record this as a formal owner decision — accept code-owned marketing copy, or schedule a managed-content path — and name where legal text will be published from.

### `P03-D-01` — 03-D Documentation centre

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Build bilingual, searchable, discoverable docs with categories..."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-D (line ~163)`
- **Expected behaviour:** A bilingual documentation centre with categories, working search and navigation.
- **Actual behaviour:** Verified: resources/docs/{en,ar}/ holds 5 categories and 16 articles each (42 files with _category.md), served at /platform/docs with index, category, article and search routes. Search is PHP over a cached index with eleven Arabic folding rules (alef variants, alef maqsura, ta marbuta, hamza carriers, tashkeel, tatweel, Arabic-Indic digits), each its own test, plus an opposite-direction test that a constant-returning normaliser would fail.
- **Implementation:** app/Support/Docs/{DocumentationLibrary,DocumentationSearch,DocumentationRenderer}.php, app/Http/Controllers/PlatformDocsController.php, resources/views/platform/docs/
- **Evidence:** tests/Unit/Platform/DocumentationSearchTest.php (23), DocumentationLibraryTest.php (9), tests/Feature/Platform/PlatformDocsRoutesTest.php (12), PlatformDocsBilingualTest.php (7); M7 captures docs-index/category/article/search in 4 combinations
- **Gap:** Discoverability from outside the platform site is bounded by P03-C-02 — nothing outside resources/views/platform/ links to /platform/docs.
- **Responsible:** phase 03
- **Next action:** None for the centre itself; see P03-C-02 for reachability.

### `P03-D-02` — 03-D Documentation centre (OWNER-SUSPECTED GAP C)

**Status: VERIFIED COMPLETE**

> **RECONCILED 2026-11-30. Both named absences are closed, and the row below is the state BEFORE
> that.** The original text's two findings — "THERE IS NO TROUBLESHOOTING CATEGORY OR ARTICLE" and
> "there are no role-separated tracks" — were re-measured before anything was built
> (`grep -rli troubleshoot resources/docs/` returned nothing, and the front-matter parser had no
> role field), so neither was closed by a stale reading. What ships:
> `resources/docs/{en,ar}/06-troubleshooting/` — four articles plus a category file per locale, and
> an optional `audience` front-matter field (`owner` / `staff` / `everyone`) rendered as a chip on
> the article and in the category listing, in the reader's language.
>
> **Role-based is STRUCTURE, not voice**, which is what the requirement asks for: one article is
> written for the staff member who hit the wall and ends by naming what to ask the owner for.
> **The CI census is the requirement, not the category's existence** — it asserts recognised values
> only, that the two locales AGREE, and that the troubleshooting category carries MORE THAN ONE
> role in both locales. Four owner-voiced articles would satisfy "a category exists" and would be
> exactly the state the original text complained about.
>
> **Delivery is asserted, not assumed:** the docs index carries a real anchor to
> `/platform/docs/troubleshooting` in both languages — a category reachable only from inside itself
> is the shape that has shipped twice in this project. The `audience` default leans the OPPOSITE way
> to `DocumentationStatus`'s, deliberately: it is a label and not a gate, so a typo must not hide a
> working help page. Evidence: `DocumentationAudienceTest` 57 passed, `TroubleshootingRoleBadgesRenderTest`
> 12 passed, `tests/Feature/Documentation` 86 passed; chip contrast computed from the committed
> tokens at 5.58:1 light and 6.84:1 dark (stated as COMPUTED — no browser was driven over the
> platform site in that package). Full record: `docs/development/phase-3/PHASE-03-SEO-ROLE-DOCS-AND-KEYBOARD-APPEARANCE.md` §2.

- **Requirement (original wording / faithful reference):** "...with categories, role-based how-tos, onboarding, troubleshooting and merchant/employee workflows."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-D (line ~163)`
- **Expected behaviour:** Five named content types present: categories, role-based how-tos, onboarding, TROUBLESHOOTING, and merchant/employee workflows.
- **Actual behaviour:** Measured corpus: 01-getting-started (3 articles), 02-your-storefront (4), 03-products (4), 04-orders (2), 05-your-account (3). Onboarding is covered by 01-getting-started. Employee workflow is covered thinly by 05-your-account/01-staff-and-what-they-can-do.md. THERE IS NO TROUBLESHOOTING CATEGORY OR ARTICLE, and there are no role-separated tracks — every article is written for the merchant/owner voice. M6 §7 lists 'more articles (payments per provider, shipping zones, reports)' as a later phase but does not name troubleshooting or role-based how-tos.
- **Implementation:** resources/docs/en/, resources/docs/ar/
- **Evidence:** `find resources/docs/en -name '*.md'` — 16 articles, listed above
- **Gap:** Troubleshooting is entirely absent; role-based how-tos are absent as a structure. Neither is recorded as deferred or accepted.
- **Responsible:** phase 03 (unclosed) or owner decision
- **Next action:** Either add a troubleshooting category and role-separated how-tos, or get an owner decision narrowing the original 03-D content list and record it.

### `P03-D-03` — 03-D Documentation centre

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Preserve correct Arabic typography, RTL layout, navigation, code samples and English LTR reading direction."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-D (line ~164)`
- **Expected behaviour:** Arabic typography and RTL, navigation, correctly-rendered code samples, and English LTR all correct.
- **Actual behaviour:** RTL/LTR and navigation are proved by M7's 44 loads (dir agrees with locale in every row; an untranslated article is served in English with lang='en' dir='ltr' and a visible notice, driven against a real gap the test creates and removes). CODE SAMPLES ARE UNEXERCISED: `grep -rln '```' resources/docs/` returns no file — the corpus contains zero code blocks, so bidirectional code rendering has never been exercised in either language. Arabic typography correctness is a native-speaker judgement that has not been made; M6 §7 lists 'native Arabic review of the 16 translated articles and the 14 new UI strings' as outstanding.
- **Implementation:** app/Support/Docs/DocumentationRenderer.php, resources/views/platform/docs/article.blade.php
- **Evidence:** docs/development/phase-3/evidence/m7-platform-2026-11-15/docs-article--{en,ar}--{light,dark}.png; PlatformDocsBilingualTest.php
- **Gap:** Code-sample rendering is untested because no article contains one; native Arabic typography review is outstanding (correctly recorded as an owner item).
- **Responsible:** phase 03 (code samples) + owner (Arabic review)
- **Next action:** Add one article containing a code block (or a renderer test over a fixture) so LTR code inside an RTL page is proved; owner to commission the native Arabic review.

### `P03-D-04` — 03-D Documentation centre (OWNER-SUSPECTED GAP C)

**Status: PARTIALLY IMPLEMENTED**

> **ADVANCED 2026-11-26.** This section read `NOT IMPLEMENTED`. The editorial workflow exists: a written release process, a `status: draft|review|published` front-matter field enforced across all four public read paths including search, a CI-gated census requiring an explicit recognised status on all 32 files in both locales, and an operator-only editorial screen with draft preview. The transition is a reviewed commit rather than a button, deliberately -- a web write would land on a container filesystem the next deploy replaces. **Remaining:** the documentation owner and the Arabic reviewer are unnamed, and delegating review to a non-operator needs a seeded permission. Owner decision I19.
>
> Evidence: the gap register row, and the phase-3 evidence document named there. The
> original wording of this section is kept below unchanged.

- **Requirement (original wording / faithful reference):** "Establish editorial ownership... and a content release process."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-D (line ~165)`
- **Owner decisions:** None found.
- **Expected behaviour:** A named owner for documentation content and a defined process by which an article is written, reviewed, approved and published.
- **Actual behaviour:** NOT ESTABLISHED. The phrase 'editorial ownership' / 'content release process' appears exactly once in the repository — in the plan line itself (PHASE-03-EXECUTION-PREP.md:160). grep across docs/development/phase-3/, resources/docs/ and app/Support/Docs/ for 'editorial', 'content release', 'publication process' returns nothing else. Front matter supports only title, order, summary and related (DocumentationLibrary.php:304-316, parser is strict and ignores unknown keys), so there is no author, owner, reviewer or status field. De facto the process is 'a developer edits a Markdown file and it ships with the next deploy'.
- **Gap:** This is the distinction the owner asked for: working documentation exists; an editorial workflow does not. Neither M6 §7 nor the final report records this as outstanding, so it was dropped silently.
- **Responsible:** owner (ownership) + phase 03 (process doc)
- **Next action:** Name a documentation owner and write down the release process (who drafts, who reviews Arabic, who approves, how a change reaches production); add the supporting front-matter fields if the process needs them.

### `P03-D-05` — 03-D Documentation centre (OWNER-SUSPECTED GAP C)

**Status: VERIFIED COMPLETE**

> **ADVANCED 2026-11-26.** This section read `NOT IMPLEMENTED`. A reader can now tell how old an article is, in their own language: the date renders through `TimelineMoment` with `ar_SY`, so a Syrian reader gets `25 تشرين الثاني 2026`. It previously printed the raw ISO string in both languages, justified by a view comment that was measurably false in this repository. `datetime` stays ISO; `<bdi>` replaced `dir="ltr"` because forcing an LTR base is right for neutral digits and wrong for Arabic words. **Remaining:** "which release it describes" -- `version:` parses and renders but no article declares one, and nothing in the repository carries a version to populate it from. Owner decision I19.
>
> Evidence: the gap register row, and the phase-3 evidence document named there. The
> original wording of this section is kept below unchanged.
>
> **PINNED END TO END 2026-11-30.** The next action below asks for three things — a field, a
> RENDER, and a test that EVERY article carries one. The first was delivered on 2026-11-25 and the
> third was delivered for front matter and for the index. What nothing asserted was the second
> applied to the third: the only test that rendered a PAGE rendered **one of sixteen**
> (`ArticleFreshnessLabelRendersPerLocaleTest`, `getting-started/create-your-account`), and the
> other two assertions read the view's SOURCE. A template assertion cannot answer "does a reader
> see it": a view renders inside a layout, behind a controller, after a locale resolver, and any of
> the three can drop a field the template is willing to print.
>
> `ArticleFreshnessLabelRendersForEveryArticleTest` now drives the real route for **all 32 pages**
> — 16 articles × 2 locales — and reads each result as a **DOM**: exactly one `<time>`, its
> `datetime` equal to that article's own front-matter value, and its **visible text** equal to the
> date as the product formats it for that reader, with the bare ISO string refused as visible text
> on the Arabic page. Measured: 34 tests, all green at first run, so this records
> behaviour that was already correct and is now unable to decay silently. Nothing is hard-coded —
> every expected value is computed from the file's own front matter, because all 32 articles carry
> the same date today and a literal would outlive the corpus.
>
> Seven mutations, each applied through `tests/Support/bin/mutate.py` and each **CAUGHT**: the
> `<time>` element deleted; the localisation reverted to the bare ISO string (the defect fixed on
> 2026-11-26); the `datetime` attribute stopped carrying the article's own date; the label dropped;
> the library stopped carrying the field; **one Arabic article's `updated` line removed (1 failed,
> 31 passed — the census really is per article and really reaches the Arabic half)**; and
> `TimelineMoment::locale()`'s `ar_SY` replaced by `ar`. The last one SURVIVED the first run, and
> the reason is worth recording: the per-article cases compute their expected value through the
> product's own formatter, so both sides of the comparison moved together. It is now pinned once,
> independently, by asking Carbon for `ar_SY` directly — `ar` yields the transliterated `نوفمبر`
> where a Syrian merchant writes `تشرين الثاني`.
>
> **AND ONE REAL HOLE WAS FOUND AND CLOSED IN THE EXISTING CENSUS.** `DocumentationArticleFreshnessTest`
> required `updated` to match `^\d{4}-\d{2}-\d{2}$` and nothing more, while
> `DocumentationLibrary::isoDate()` also calls `checkdate`. Measured by writing `updated:
> 2026-02-31` into a real Arabic article: the file-level census — the one whose message names the
> file and tells a writer what to put in it — **passed on all 32 files**, while the rendered page
> carried no `<time>` element at all. The library census and the new DOM census both caught it, so
> it could not have reached a reader; what was wrong is that the census reporting on the files
> meant something different by "valid" than the parser does. `status: draft` is where the
> containment ran out: the library census reads `articles()`, which is published-only. The calendar
> predicate is now asserted there too, red-then-green against that same mutation.
>
> **Still remaining, unchanged:** the release clause is owner decision I19, and the `0` in
> `DocumentationReleaseLabelTest::test_the_two_locales_declare_the_same_release_labels` is the
> record of it. **The status label above is deliberately NOT moved.** It feeds the
> `| 03 Storefront … | 38 | 14 |` matrix row, which `MasterPlanTraceabilityCountsTest::test_the_instruction_file_quotes_the_per_phase_figures`
> asserts against the figure quoted in `CLAUDE.md` §4 — two files this workstream is not authorised
> to edit. Moving it is one integrator change to all three at once, not three changes.

- **Requirement (original wording / faithful reference):** "Establish... version labels..."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-D (line ~165)`
- **Expected behaviour:** Each article carries a version or last-reviewed label so a reader knows whether it still describes the shipped product.
- **Actual behaviour:** NOT IMPLEMENTED. I read the front matter of resources/docs/en/01-getting-started/*.md and the category files: the keys are title, order, summary, related only. DocumentationLibrary's parser accepts no version, date, author or status key. grep of resources/views/platform/docs/*.blade.php for 'version', 'updated', 'last reviewed' returns nothing — no label is rendered anywhere.
- **Gap:** **CLOSED 2026-11-30, and the gap was never the behaviour — it was the pin.** Measured before anything was written: all 32 article pages (16 articles × 2 locales) already rendered one `<time>` with the right `datetime` and a locale-correct visible date. The chain read *every file has a date · the index carries it · the template WOULD render it · **one page does***, and that last link is what was missing — `ArticleFreshnessLabelRendersPerLocaleTest` drove 1 of 16 articles. `tests/Feature/Documentation/ArticleFreshnessLabelRendersForEveryArticleTest` now drives the real route for all 32 and reads each as a **DOM** by XPath rather than by substring, because a substring passes on a date that appears only in a `<meta>` tag. Nothing is hard-coded: all 32 articles share one date today, so a literal would outlive the corpus.
- **And it found a real hole in the existing census, which meant something different by "valid" than the parser does.** The file census required `updated` to match a date-shaped regex and nothing more, while `DocumentationLibrary::isoDate()` also calls `checkdate`. Measured with `updated: 2026-02-31` in a real Arabic article: **the file census passed on all 32 files** — the one census whose message names the file and tells a writer what to put in it — while the rendered page carried no `<time>` at all. The other two instruments caught it, so no reader was ever affected; what was wrong is that the writer-facing control disagreed with the parser. Fixed red-then-green.
- **The OWNER CARVE-OUT, and why this is still VERIFIED COMPLETE.** The requirement reads "a version **or** last-reviewed label". The last-reviewed branch is delivered, rendered, localised and now pinned per article in both languages. The **version** branch is plumbing only, and deliberately: this application still carries **no release identifier**, re-measured by `DocumentationReleaseLabelTest::test_this_application_still_carries_no_release_identifier`, so a value would have to be INVENTED. That is owner decision `I19`, and `assertSame(0, $withLabel)` is the standing record of its absence. The disjunction is satisfied by the branch that ships; `I19` governs whether the other is ever built.
- **A mutation survived first and was fixed rather than hidden:** `ar_SY`→`ar` passed all 32 cases, because the per-article expected value is computed *through* the product's own formatter, so both sides moved together. The locale is now pinned once, independently, by asking Carbon for `ar_SY` directly — `ar` gives transliterated `نوفمبر`, `ar_SY` the Levantine `تشرين الثاني`. 13 mutations, all caught, including one Arabic article's `updated` removed (1 failed, 31 passed — the census really is per article and really reaches the Arabic half).

- **Responsible:** closed; the version branch is owner decision `I19`
- **Next action:** None. Do **not** build the version label without `I19` — there is no release identifier to put in it, and inventing one is what the standing assertion exists to prevent.

### `P03-D-06` — 03-D Documentation centre

**Status: VERIFIED COMPLETE**

> **STRENGTHENED 2026-11-29.** The corpus-wide assertion named below exists and runs in the Unit
> suite, so link checking is a standing control. What changed is its instrument, and the change was
> a correction: it read the Markdown source with regexes, and the application's renderer makes
> links the source scan could not see. Measured — a bare URL, a bare `www.host` (which GFM
> autolinks to insecure `http://`) and a bare email address are real anchors; a link in a list item
> indented four spaces or one tab was deleted before extraction; a fragment on a cross-article link
> was never resolved at all, and the fixture that was shipped as a GOOD link
> (`…/add-a-product#what-you-need`) names no heading of that article; `/typo-page/cart` resolved
> through the storefront's `{storeSlug?}/cart` pattern. The scan now renders each article and reads
> every `<a href>` and `<img src>` from the DOM, resolves a fragment on the target article in the
> reader's own language, enumerates the application's static GET paths instead of asking the router,
> reports raw HTML that `html_input => strip` silently removes, and whitelists schemes. 84 tests,
> 202 assertions; 9 mutations each caught; four broken links inserted into real articles in both
> locales each caught with the right reason, and a legitimate bilingual link left green.
>
> **Still outside it, deliberately:** an external host is never fetched (no CI egress, and a 200
> today says nothing about tomorrow), a fragment on a page whose ids live in Blade is refused rather
> than trusted, and the browser journey crawl of the eleven public surfaces remains a manual tool.
> The status label above is left for the integrator to move, because the per-phase figures it feeds
> are quoted in files this workstream may not edit.
>
> **THE ASSET CLASS, 2026-11-30 — A CONTROL THAT REFUSED EVERY FILE WAS NOT CHECKING FILES.**
> Re-measured against the validator itself at `3fa8b59ed`: `/css/store-syria-ds.css`,
> `/favicon.ico`, `/robots.txt` and `/images/product-placeholder.png` — four files this application
> serves, all tracked in git — were **all refused**, with the *same sentence* as
> `/images/no-such-image-xyzzy.png`: "matches no static route in this application". The cause is
> that `public/` is the document root, so an image or a download is served by the web server and
> `Route::getRoutes()` knows nothing about it; resolving an asset path against the route table
> answers "no" for every asset there has ever been. The corpus holds no image today
> (`grep -rn '!\[' resources/docs/` finds nothing), so what this actually blocked was **the first
> screenshot anybody adds to a help article**, failing the build with a message pointing at the one
> place that could not have helped — the kind of cost that makes writers route around a control.
>
> **And the rejection fixture for it was passing for the wrong reason.** `image with a dead
> internal source` expected `matches no static route`, and got it — not because the file was
> missing but because no asset path can ever be a route. It would have gone on passing with a file
> check deleted, which is this repository's recorded failure shape (`GAP-307`, and the
> `#what-you-need` "good link" on this very surface) in its exact form.
>
> An asset destination is now resolved against `public/` **after** the route table and **before**
> the refusal, with `realpath` containment in both the literal and percent-encoded spellings, and
> with a reason disjoint from the page reason so neither branch can satisfy the other's fixtures.
> The ordering is measured, not tidy: two static GET routes of this application —
> `livewire/livewire.js` and `livewire/livewire.min.js.map` — look exactly like files, are served
> by the **router**, and have nothing of that name under `public/`, so asking the filesystem first
> would refuse them. 95 tests, 228 assertions. Six mutations, all **CAUGHT**: the branch removed
> (the pre-change state); a missing file accepted; the containment guard deleted; every path
> treated as a file (collapsing the two reasons); the filesystem asked before the route table; and
> the acceptance fixtures re-pointed at a file that is not there (the premise that stops a "good
> link" fixture naming something absent).
>
> **The requirement's own next action is satisfied and the mechanism is standing**, in the Unit
> suite, which `.github/workflows/ci.yml` runs as "Unit suite -- BLOCKING". **No CI change was
> needed and none was made.** The journey crawl remains manual, which the plan line permits
> ("EITHER run the journey crawl in CI OR add a corpus-wide … assertion").

- **Requirement (original wording / faithful reference):** "Establish... link checking..."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-D (line ~165)`
- **Expected behaviour:** Documentation links are checked, so a renamed article or a typo does not leave a dead link.
- **Actual behaviour:** Partly covered, and honestly scoped. DocumentationLibraryTest::every_related_id_names_a_real_article walks the whole corpus in both locales and fails on any dangling related id — and it runs in the Unit suite, which is a CI gate. platform-site-journeys.cjs crawls every internal href on the eleven public surfaces in both languages and resolves every in-page anchor (64 links / 32 anchors, 0 broken), but it is a manual tool — grep of .github/workflows/ci.yml finds no reference to it — and it covers one article per locale, not all 16. There is no checker for Markdown body links, and none is needed today: `grep -rn '](' resources/docs/` returns zero matches, so the corpus contains no body links at all.
- **Implementation:** app/Support/Docs/DocumentationLibrary.php::related()
- **Evidence:** tests/Unit/Platform/DocumentationLibraryTest.php::every_related_id_names_a_real_article; docs/development/phase-3/tools/platform-site-journeys.cjs lines 153-221; evidence/m7-platform-2026-11-15/journeys.json
- **Gap:** **CLOSED 2026-11-30 by the second route the next action itself offers.** A corpus-wide link assertion now stands in the **blocking Unit suite**, so link checking is a standing control rather than a one-off run — and it reads the **rendered DOM**, not the Markdown source, which is the only reading that works here (`Str::markdown` is GitHub-flavoured, so bare URLs, bare `www.host` and bare emails become real anchors a regex never sees). A 2026-11-29 session had already replaced the regexes with the renderer; this extended that instrument rather than starting over.
- **The class that was modelled WRONGLY, and what it was blocking.** `/css/store-syria-ds.css`, `/favicon.ico`, `/robots.txt` and `/images/product-placeholder.png` — four files this application serves, all tracked — were **all refused, with the same sentence as `/images/no-such-image-xyzzy.png`**. `public/` is the document root, so an asset is served by the web server and the router knows nothing about it: resolving asset paths against the route table answers "no" for every asset there has ever been. The corpus has no image yet, so what this refused was **the first screenshot anybody adds to a help article**. **And its rejection fixture was passing for the wrong reason** — it expected "matches no static route" and got it because no asset path *can* be a route, so it would have survived the file check being deleted outright. Assets now resolve against `public/` **after** the route table, `realpath`-contained in both the literal and `%2e%2e` spellings, with `is_file()` so a directory is refused and a reason asserted disjoint from the page reason. **The ordering is measured, not tidy:** `livewire/livewire.js` and `livewire/livewire.min.js.map` look exactly like files, are served by the **router**, and have no file of that name under `public/` — asking the filesystem first would refuse them.
- **What it does NOT cover, stated rather than implied:** no network check (there is no CI egress, and a 200 today says nothing about tomorrow); a fragment on a Blade page or inside a file is refused rather than trusted; the browser journey crawl stays manual, which the next action's own "EITHER … OR" permits; and `_category.md` bodies are never rendered, so they are not a link class.

- **Responsible:** closed
- **Next action:** None. The manual journey crawl remains available but is no longer load-bearing — the standing control is the Unit-suite assertion.

### `P03-D-07` — 03-D Documentation centre

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Establish... accessibility..." for the documentation centre.
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-D (line ~165)`
- **Expected behaviour:** The docs centre is accessible, verified to the project's standard.
- **Actual behaviour:** axe reports 0 WCAG A/AA and 0 best-practice violation nodes across the four docs surfaces in four combinations, and a real defect was found and fixed by rendering (landmark-complementary-is-top-level, 12 nodes — the sidebar <aside> inside <main> became a <div>). The team states the limit itself: PHASE-03-M7-INTEGRATION.md §7, 'Zero axe violations is not an accessibility pass. axe automates roughly a third of WCAG.' No human review has happened.
- **Implementation:** resources/views/platform/docs/_aside.blade.php and layout
- **Evidence:** docs/development/phase-3/evidence/m7-platform-2026-11-15/a11y.json; PHASE-03-M7-INTEGRATION.md §4C
- **Gap:** Automated-only. Keyboard order, focus management and label quality unmeasured, as the project itself states.
- **Responsible:** owner
- **Next action:** Owner-commissioned human accessibility review, which is already on the outstanding list (PHASE-03-FINAL-REPORT.md §9).

### `P03-E-01` — 03-E Shared design and quality

**Status: VERIFIED COMPLETE** *(2026-11-30 — the editor was the only surface outstanding)*

- **Requirement (original wording / faithful reference):** "Reuse the Phase 2.5 approved design-system components, existing page routes and test/screenshot harnesses."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-E (line ~169)`
- **Expected behaviour:** New and touched surfaces use the Store Syria Design System rather than new one-off styling.
- **Actual behaviour:** Satisfied for the public surfaces: public/css/store-syria-platform.css is additive over store-syria-ds.css and PlatformSiteAssetsAreLocalTest fails on any literal colour or any token the DS does not define; the storefront themes were tokenised in M2 and are pinned by StorefrontDarkModeLayerTest / StorefrontAccessibleNamesTest. NOT satisfied for the merchant theme editor **until 2026-11-30**: resources/views/theme_customize/customize.blade.php hard-coded #f8f9fa, #e9ecef and kept its own pushed <style>, with 3 'ss-' matches (M4-7 measured those as breadcrumb only). **Both are now closed — see the entry below.**
- **Implementation:** public/css/store-syria-platform.css, public/css/storefront-appearance.css
- **Evidence:** tests/Unit/Ui/PlatformSiteAssetsAreLocalTest.php; tests/Unit/Ui/StorefrontDarkModeLayerTest
- **2026-11-30 — THE EDITOR IS NOW SATISFIED TOO, which was the one remaining exception.** Design-system share of the five shell views' `class` attributes, comment-stripped and read with one tokeniser from git for the before: **50 of 568 = 8.8%** → **273 of 383 = 71.3%**; zero host COMPONENT classes remain, asserted by an inverted census. The *"existing test/screenshot harnesses"* half of the requirement was reused rather than replaced: `tests/Support/bin/measure-lynomia-merchant-live.cjs` — the merchant four-combination harness — gained ONE flag, `--dpr`, defaulting to 1 so every earlier invocation is byte-identical, and nothing else. `store-syria-ds.css` is byte-unchanged; the one new sheet, `public/css/store-syria-theme-editor.css`, is additive and token-only in exactly the relationship `store-syria-platform.css` has with it, and is pinned the same way (`test_premise_the_editor_stylesheet_exists_and_is_additive_over_the_design_system` fails on any literal colour or any token the design system does not declare).
- **Implementation:** public/css/store-syria-platform.css, public/css/storefront-appearance.css, public/css/store-syria-theme-editor.css
- **Evidence:** tests/Unit/Ui/PlatformSiteAssetsAreLocalTest.php; tests/Unit/Ui/StorefrontDarkModeLayerTest; tests/Unit/Ui/ThemeEditorShellDesignSystemTest.php; docs/development/phase-3/evidence/p03-b02-theme-editor-shell/
- **Gap:** None for this requirement. The editor's HUMAN visual acceptance is outstanding and is tracked on `P03-B-02`, not here — this row asks whether the design system was reused rather than whether anybody approved the result.
- **Responsible:** phase 03
- **Next action:** None.

### `P03-E-02` — 03-E Shared design and quality (OWNER-SUSPECTED GAP E)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Set measurable targets for LCP/CLS/INP, accessibility and rendering correctness after baseline measurements; do not invent pass thresholds as existing facts." Acceptance: "Performance targets are set after M1's baseline. A target invented before a measurement is a wish."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-E (line ~170) and §Acceptance criteria / Evidence`
- **Expected behaviour:** After M1, the project writes down its own LCP, CLS and INP targets and judges later work against them.
- **Actual behaviour:** Baselines were measured: M2's verify-performance-a11y.cjs over 80 loads (LCP p75 380–660 ms, CLS p75 0.077–0.084) and M7's 44 loads (worst lab LCP 224 ms, worst CLS 0.0234). But NO PROJECT TARGETS WERE EVER SET — grep for 'target' across M1, M2, M7 and the final report returns only unrelated uses (link targets). M2 §4.4 judges against Google's generic 'good' thresholds ('0 outside the "good" thresholds'), which is a borrowed threshold, not a target set after the baseline. INP IS NOT MEASURED AT ALL and is declared unmeasurable in this setup (M2 §4.4, M7 §7). All numbers are lab figures from `artisan serve` on localhost against SQLite — stated plainly by the team each time.
- **Implementation:** docs/development/phase-3/tools/verify-performance-a11y.cjs, platform-site-journeys.cjs
- **Evidence:** PHASE-03-M2-PREMIUM-STOREFRONTS.md §4.4 table; evidence/m7-platform-2026-11-15/journeys.json vitals
- **Gap:** The target-setting step the acceptance criterion names did not happen, so there is nothing for Phase 04+ to regress against beyond 'the numbers last time'. INP has no measurement and no stated plan.
- **Responsible:** phase 03 (unclosed)
- **Next action:** Write the Phase 03 performance targets down against the measured baselines, and state explicitly whether INP is deferred to field instrumentation (and in which phase).

### `P03-E-03` — 03-E Shared design and quality (OWNER-SUSPECTED GAP D)

**Status: VERIFIED COMPLETE** *(2026-11-30 — the editor capture the row names now exists, in 20 cells)*

- **Requirement (original wording / faithful reference):** "Run actual browser captures for Arabic/English, RTL/LTR and relevant viewports, plus route-auth, tenant boundary and regression tests." Acceptance: "No capture may be a redirect, a refusal toast, a reused file or a blank page claimed as a screen."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-E (line ~171) and §Acceptance criteria / Evidence`
- **Owner decisions:** None — no owner decision waives the editor capture.
- **Expected behaviour:** Every Phase 03 surface, including the merchant theme editor, has real authenticated browser captures in the agreed combinations.
- **Actual behaviour (as recorded before 2026-11-30, kept because it is what the gap WAS):** CONFIRMED GAP. Storefront: 160-load cross-store matrix. Public platform site and docs: 44 loads, 11 surfaces x {en,ar} x {light,dark}, listed file-by-file in evidence/m7-platform-2026-11-15/ (44 PNGs — home, features, pricing, onboarding, faq, contact, legal, docs-index, docs-category, docs-article, docs-search). THE THEME EDITOR IS IN NEITHER SET. A repository-wide search for a PNG whose name contains theme/editor/customize finds only vendored WorkDo module assets. The only /theme-customize capture that exists anywhere is Phase 2.5's: evidence/web-blocked-2026-11-10/after/render-matrix.json records every row as title 'Store Syria - Dashboard', h1 'Dashboard', premiseFail 'landed on /dashboard, asked for /theme-customize (redirect — likely a permission refusal)' — four pictures of the dashboard, correctly flagged. M4's own plan required the capture (§M4-7, 'a four-combination capture (LTR/RTL x light/dark) with contrast checked') and warned against exactly this trap (§M4-7, 'The four _theme_customize__*.png ... are pictures of the dashboard ... Any capture must assert the landed path and the h1'). It was never produced.
- **2026-11-30 — THE CAPTURE EXISTS: FIVE SCREENS x FOUR COMBINATIONS, 20 OF 20 CELLS, 0 PREMISE FAILURES, `APP_DEBUG=false`.** `docs/development/phase-3/evidence/p03-b02-theme-editor-shell/` — index, pages, section editor (which includes the version panel), the GENERATED form, and the order screen, driven as an authenticated merchant holding `Manage Themes` at `deviceScaleFactor: 2`. Every cell asserts four premises, each of which fails the run: the landed path, the `h1` (with `--forbid-h1 Dashboard,لوحة`, never triggered), the appearance (`data-ss-theme` plus the dark sheet's own `rgb(34,36,44)` body background, so a dark capture cannot be a light one wearing a dark label) and the direction (`dir` on `<html>`, which follows the USER'S language rather than the store's `SITE_RTL`). The headings read *Themes* / *Theme Customize* in English and *الموضوعات* / *تخصيص المواضيع* in Arabic.
- **FIVE SCREENS AND NOT FOUR, and the fifth is the one that matters.** `/theme-customize/stylique/page/footer` is the only stylique page that renders an image upload, a four-item slider repeater, an icon field and a summernote textarea at once — the 301-token generated form the disposition document called the whole remaining question. A capture of the editor's chrome alone could not have shown it.
- **CONTRAST: 10 findings in 3 groups → 2 in 1, and the 8 that closed were ONE element the previous run of this surface could not reach.** `button.btn.btn-sm.btn-outline-danger` — "Restore this version" — measures rgb(255,58,110) on rgb(255,255,255) = **3.45:1 LIGHT** and on rgb(41,42,51) = **4.13:1 DARK** against a 4.5:1 floor: a failure in BOTH themes, which none of `GAP-113`'s original 14 was. It was invisible to the 2026-11-26 run because of the FIXTURE, not the code: the version panel builds that control only for a publication-history row whose version is not the live one, and that fixture had a draft but no published version and no history. `tests/Support/bin/grant-dev-theme-merchant.php` now creates the state that reaches it, and records the four preconditions in a script rather than in prose. The 2 remaining are `span.dash-mtext` at 2.58:1 dark — `D-25`, the owner's, excluded on purpose and asserted as a negative.
- **A THIRD DEFECT THE FIXTURE EXPOSED:** `/theme-customize` renders a card only `@if (in_array($folder, $addons))` and had no `@else`, so on a fixture whose `addons` table is empty it is a **blank white bar** with the correct `h1` "Themes" and HTTP 200 — a screen that satisfies every premise a capture can assert. `AddonSeeder` creates those rows and `DatabaseSeeder` calls it, so a real install has them and `seed-p2dev.php` did not. The view now has an empty state and `ThemeEditorShellRendersTest` pins it.
- **Evidence:** docs/development/phase-3/evidence/p03-b02-theme-editor-shell/ — 20 PNGs, README.md, measure-before.txt, measure-after.txt; tests/Support/bin/grant-dev-theme-merchant.php; tests/Feature/Theme/ThemeEditorShellRendersTest.php is the CI-runnable half (the harness needs a dev server), asserting the landed page and forbidding the dashboard heading in both the followed and the unfollowed shape, with a premise test in each direction.
- **Gap:** None for this requirement. No capture here is a redirect, a refusal, a reused file or a blank page: the blank-page case was found, named and fixed rather than photographed. **Human review of the captures has not happened** and is tracked on `P03-B-02`.
- **Responsible:** phase 03
- **Next action:** None.

### `P03-E-04` — 03-E Shared design and quality

**Status: VERIFIED COMPLETE** *(2026-11-25 — the theme-gating half; see the caveat under Gap)*

- **Requirement (original wording / faithful reference):** "Ensure plan gating, storefront session behavior and existing merchant-to-store integration stay intact."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Workstreams / 03-E (line ~172)`
- **Expected behaviour:** Phase 03 does not break plan entitlements, storefront sessions or the merchant-to-store relationship.
- **Actual behaviour:** Plan gating of themes is preserved in code: ThemeCustomizeController::index() reads Plan::find($user->plan_id) and restricts the theme list to $plan->themes, falling back to the three shipped themes when empty (app/Models/Plan.php exposes 'themes' in $fillable and splits the CSV). Storefront session behaviour and merchant-to-store integration are indirectly covered by the Feature suite remaining at its declared outcome set (8,828 passed, 2 declared failures, 1 declared skip, known-outcome gate matching exactly). I found no Phase 03 test that asserts plan gating of themes specifically.
- **Implementation:** app/Http/Controllers/ThemeCustomizeController.php::index(), app/Models/Plan.php
- **2026-11-25 — THE VERIFICATION NOW EXISTS.** `tests/Feature/Theme/ThemeEditorPlanConstraintTest.php`, 4 cases / 17 assertions, asserting the handler's **actual answer** (`viewData('themes')`) rather than the rendered page, which also names themes in copy and asset paths and would pass on a name never offered. **Three mutations, all caught:** ignoring the plan, dropping the empty-list fallback, dropping the current-theme exception. The constraint itself needed no change — it was already correct, which is why this row was `IMPLEMENTED - VERIFICATION INCOMPLETE` and not `NOT IMPLEMENTED`.
- **Two things the measurement corrected, both of which a reader of the old row would have got wrong:** (1) `plans.themes` is `text` **NOT NULL**, so the "plan does not restrict themes" state is an **empty string**, not a null — which is exactly what the handler's `!empty()` tests, and a future tightening to `!== null` would silently empty the editor for every such plan. (2) **The store's CURRENT theme is offered even when the plan excludes it** (`array_unshift` before `array_unique`), which is the shape a plan DOWNGRADE produces. Pinned as behaviour and deliberately **not corrected**: hiding the theme a merchant is actually running would leave them unable to edit their live site, and forcing a downgraded store off its theme is a commercial decision engineering must not take.
- **One test of mine was wrong in a way worth recording:** the current-theme case first used `markTestSkipped()` when `APP_THEME()` did not resolve as expected. Measured — removing the exception made that case **SKIP rather than FAIL**, a survived mutation hiding behind a skip, which reads as covered. It is also a manifest hazard, since the known-outcome gate asserts the skip SET in both directions. Replaced with a hard premise assertion.
- **Evidence:** `tests/Feature/Theme/ThemeEditorPlanConstraintTest.php` (4 cases, 3 mutations caught); whole Theme suite 192 passed / 607 assertions on the same tree. The earlier known-outcome-gate figure quoted from PHASE-03-FINAL-REPORT.md §7 remains the evidence for the row's OTHER two halves.
- **Gap:** The theme-gating half is closed. **The row's wording covers two more things this does not verify** — "storefront session behaviour" and "the merchant-to-store relationship" — which remain covered only indirectly, by the Feature suite holding its declared outcome set. That is weaker than a targeted test and is stated rather than implied.
- **Responsible:** closed for theme gating; phase 03 for the other two halves
- **Next action:** None for theme gating. If the other two halves are to be verified rather than inferred, they need their own targeted tests. **One owner question, not engineering work:** should a plan downgrade force a store off a theme its new plan excludes? Today it does not.

### `P03-M0-01` — M0 Prerequisites gate

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "The three decisions above are recorded." The three: (1) storefront dark mode in or out; (2) does the official website reuse the theme editor's publish machinery; (3) what indexes the documentation search. The plan says they "are not engineering choices and should be taken before the first commit, not during 03-A".
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Milestones M0 and §Dependency map (lines 196-215)`
- **Owner decisions:** Dark-mode storage shape: 'as the owner approved' (M2 §opening). Nothing comparable for decisions 2 and 3.
- **Expected behaviour:** Three decisions, taken by the owner before the first commit and recorded.
- **Actual behaviour:** All three were resolved, but during execution and largely by engineering. (1) Dark mode: built in M2 across all three themes; M2 line 12 says the per-viewer, per-store storage is 'as the owner approved', which is the only owner trace on any of the three. (2) Publish-machinery reuse: answered implicitly by M5 building fixed first-party pages; no decision is recorded as such. (3) Search: answered in M6 (PHP over a cached index, with the measured argument that a LIKE query would be worse for Arabic). There is no Phase 03 decision register, so none of the three has a dated decision record.
- **Evidence:** PHASE-03-M2-PREMIUM-STOREFRONTS.md:12; PHASE-03-M5-OFFICIAL-WEBSITE.md §2; PHASE-03-M6-DOCUMENTATION-CENTRE.md §2
- **Gap:** M0's done-when required the decisions recorded; two of three have only an engineering rationale inside a milestone document. The absence of a Phase 03 decision register is the structural cause.
- **Responsible:** phase 03 (unclosed)
- **Next action:** Open a Phase 03 decision register retrospectively and record all three with their actual basis, flagging which were engineering calls the owner has not ruled on.

### `P03-M7-01` — M7 Phase 03 closeout

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "Matrix, evidence, suites and an acceptance package in the Phase 2.5 shape. Release readiness assessed separately, as always."
- **Source:** `docs/development/phase-3/PHASE-03-EXECUTION-PREP.md §Milestones, M7 row (line 235)`
- **Expected behaviour:** A closeout package shaped like Phase 2.5's: a coverage matrix, an evidence index, suite results, blocked dispositions, and an owner-facing acceptance report.
- **Actual behaviour:** Evidence and suites are delivered (three harnesses, 44 loads, full gate results). The rest is not. `ls docs/development/phase-3/` holds ten documents and three directories — no coverage matrix, no dispositions document, no decision register, no acceptance report. Phase 2.5 by contrast ships PHASE-2.5-COVERAGE-MATRIX.md, PHASE-2.5-BLOCKED-DISPOSITIONS.md, PHASE-2.5-DECISION-REGISTER.md, PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md and PHASE-2.5-ACCEPTANCE-READINESS-AR.md. No owner visual acceptance has occurred for any Phase 03 surface.
- **Implementation:** docs/development/phase-3/PHASE-03-FINAL-REPORT.md
- **Evidence:** `ls docs/development/phase-3/` vs `ls docs/development/phase-2.5/`
- **Gap:** The milestone was marked engineering complete without the acceptance package its own done-when names. That is how the gaps in this matrix left the phase unrecorded.
- **Responsible:** phase 03 (unclosed) + owner (acceptance)
- **Next action:** Build the Phase 03 acceptance package in the Phase 2.5 shape — coverage matrix, dispositions, decision register, owner-facing acceptance report — before Phase 03 is presented for merge.

### `P03-MP-01` — Master Plan scope (OWNER-SUSPECTED GAP E)

**Status: PARTIALLY IMPLEMENTED**

> **RECONCILED 2026-11-26, AND THIS SECTION'S OWN `Source` LINE WAS THE REASON THE REQUIREMENT
> READ AS UNBUILDABLE.** It says the figures come from "CLAUDE.md §4 … the plan itself is not in
> the repo". That was true when written and false since **2026-11-16**, when the plan was
> recovered. The real source is `master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md:222` — the last
> bullet of Phase 03 §`03-B` تجربة العميل, decision family `CUST-001`…`CUST-008`, **family-level
> mapping only** (8 ids against 9 bullets, so which id carries this bullet is NOT derivable and
> was not guessed). I read line 222 myself rather than taking it from a report.
>
> The bullet is **five** obligations, not one: SEO, indexing, performance, images, structured
> data. Three are now built — route-derived `rel=canonical`, a fail-closed per-route `robots`
> directive with a CI-blocking census, `Organization` JSON-LD, and a per-store sitemap, all
> emitted from the only seam present in all four layout copies. Performance is `GAP-112`.
> **Images had no tracked row at all and is now `GAP-274`.**
>
> Implementation: `app/Support/Storefront/StorefrontSeo.php`, `StorefrontSitemapRoute.php`,
> `app/Http/Controllers/Storefront/SitemapController.php`, `app/Helper/helper.php`
> (`metaKeywordSetting`). Evidence: the three new test suites (69 tests, 285 assertions, re-run
> independently) and `docs/development/phase-3/PHASE-03-GAP-117-STOREFRONT-SEO.md`. Responsible:
> **owner decision** on the hreflang URL shape and on `robots.txt` policy, then engineering. The
> original wording of this section is kept below unchanged.

- **Requirement (original wording / faithful reference):** Phase 03 scope per the approved six-phase Master Product Plan: "themes, visual editor, shopper experience, checkout UX, SEO, plus a separately scoped Official Website and a bilingual Documentation Center."
- **Source:** `CLAUDE.md §4, Phase 03 row (quoting the owner-approved Master Product Plan / Decision Register v1.0, 2026-10-14 — the plan itself is not in the repo)`
- **Owner decisions:** None — no owner decision removes SEO from Phase 03.
- **Expected behaviour:** SEO is delivered for Phase 03's surfaces — at minimum canonical URLs, per-page titles and descriptions, a sitemap, a meaningful robots policy and bilingual hreflang.
- **Actual behaviour:** SEO WAS DROPPED FROM THE PLAN AND NEVER TRACKED. A case-insensitive grep for 'seo\|sitemap\|robots\|canonical\|structured data\|meta description' across docs/development/phase-3/*.md returns only incidental matches on the word 'canonical' used in other senses ('canonical plan data', 'canonical payload'). It is in none of workstreams 03-A..03-E, none of M0–M7, and not in the final report. Measured in code: no sitemap route anywhere (grep of routes/ and app/Http/Controllers/); public/robots.txt is the vendored allow-all 'User-agent: * / Disallow:'; no rel=canonical, no hreflang, no application/ld+json or schema.org markup in any view under resources/views/ or themes/. The M5/M6 platform pages do carry a per-page meta description and robots index,follow, which is partial and first-party.
- **Implementation:** Partial and incidental: resources/views/platform/layout.blade.php:101-102 plus @section('meta_description') on all ten platform/docs pages.
- **Gap:** An owner-approved Phase 03 scope item was omitted by the execution plan and so was never built, never dispositioned and never reported. This is exactly 'dropped because a later execution plan omitted it'.
- **Responsible:** owner decision required; then phase 03 or a named later phase
- **Next action:** Raise SEO to the owner as an unaddressed Phase 03 scope item; scope it (canonical, hreflang for ar/en, sitemap, robots policy, product/organization structured data) and assign it to a phase.

### `P03-MP-02` — Master Plan scope (OWNER-SUSPECTED GAP E)

**Status: VERIFIED COMPLETE**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `VERIFIED COMPLETE`, and the register was right.** Found by
> `GapRegisterAndTraceabilityAgreeTest`, the cross-document gate added the same day: the
> first seven disagreements were found by hand, and running the gate immediately produced
> five more, of which this is one. Checked against the code and the commit before this
> line was changed.
>
> Per-store SEO meta is wired: the merchant-configurable feature that was connected to nothing now reaches the rendered page, and the order of the two jobs turned out to be load-bearing. The `metaKeywordSetting` escaping hazard flagged in the same row was handled with it.
>
> Evidence: `GAP-118` in `MASTER-PLAN-GAP-REGISTER.md`, commit `9b8b3606`. The original wording of this section
> is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** Consequence of the same scope item: a merchant's storefront should present that store's own SEO metadata. The product already collects it — the merchant SEO settings form writes metatitle, metakeyword and metadesc.
- **Source:** `CLAUDE.md §4 Phase 03 scope ('SEO'); resources/views/setting/seo_setting.blade.php (the merchant-facing form)`
- **Expected behaviour:** A store's configured meta title, description and image appear on its storefront pages.
- **Actual behaviour:** THEY NEVER DO. All four copies of the storefront layout — resources/views/front_end/layouts/app.blade.php:12 and the stylique, techzonix and greentic copies at the same line — call metaKeywordSetting($metakeyword ?? null, $metadesc ?? null, $metaimage ?? null, $slug). I traced the variables: no storefront controller assigns them (grep of app/ for metakeyword/metadesc/metaimage outside AppSettingController, SettingController and the helper returns only Utility defaults), and the ViewServiceProvider composer shares only languages, currentTheme, currantLang, store, themeSettings, slug, search_products, MainCategoryList, customer_name, customer, adminSetting (app/Providers/ViewServiceProvider.php:93-106). So every argument is null and app/Helper/helper.php:1180-1183 substitutes config('app.name'): every storefront page of every store emits title/description/og/twitter values of 'Store Syria'. Pre-existing vendored defect, inside Phase 03's scope, untouched and unreported by Phase 03.
- **Implementation:** app/Helper/helper.php:1177-1202 (helper); four layout call sites; no producer
- **Gap:** A merchant-configurable feature is wired to nothing. Also worth flagging while here: metaKeywordSetting interpolates its arguments into single-quoted HTML attributes with no escaping, so it would be an injection sink the moment a real value reaches it — fix the plumbing and the escaping together.
- **Responsible:** owner decision required (phase assignment); then engineering
- **Next action:** Record as a Phase 03 scope defect; when SEO is scheduled, pass per-store meta from the storefront controllers (or the view composer) and escape the helper's output.

### `CUST-003` — 03-B. Shopper experience (FAMILY-LEVEL id)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «بحث ذكي ومرادفات وفلاتر ديناميكية.» — *smart search, synonyms and dynamic filters*. Bullet **3** of nine in section `03-B`.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the CUST-001...CUST-008 family-level entry, Content of 03-B, bullet 3`. **`CUST-001`…`CUST-008` is FAMILY-LEVEL ONLY in the register**: the plan cites the whole range against section `03-B` تجربة العميل, whose bullet count (**9**) does not equal the id count (**8**), *"so no per-id pairing is derivable"*. The OBLIGATION quoted below is the plan's own bullet, verbatim. **The id label is this project's working convention, not the plan's statement** — the gap register, `OWNER-DECISION-PACKAGE.md` §K and `docs/development/phase-6/` all use `CUST-003` for bullet 3 and `CUST-005` for bullet 5, an ordered reading of a family the register says cannot be ordered. The rows are written under those labels so the existing findings have somewhere to land; **nothing here asserts that the plan assigns bullet 3 to `CUST-003`.**
- **Owner decisions:** None. **Two** are open: `J36` (which of 26 storefront product reads must filter `status` and which must not) and `J38` (what "dynamic filters" means, and how far Arabic search should normalise).
- **Expected behaviour:** A shopper searching a storefront gets results that understand Arabic spelling variants, and can narrow them with filters the merchant's own catalogue defines.
- **Actual behaviour:** **Measured per clause, and the three clauses are in three different states.** *Search* works and was leaking: `GAP-351` closed **four doors that offered unpublished products**, the widest of which was on every page — `products.status` is `integer default 1`, `HomeController::product_page_filter()` filtered `status = 1`, and `ViewServiceProvider`'s `$search_products`, `HomeController::search_products()` and `ApiController::search()` (both branches) did not. All three themes' `front_end/partison/header.blade.php` iterate `$search_products`, so **unpublished product names were in the source of every storefront page** whether or not anybody searched. Evidence of omission rather than decision: `$CategoryList`, **two lines above** `$search_products` in the same method, was already `Category::where('status', 1)`. I confirmed the repair in this pass — `app/Providers/ViewServiceProvider.php` now reads `Product::where('store_id', $store->id)->where('status', 1)` and cites this requirement by id in its own comment. *Synonyms*: **absent for products.** `App\Support\Docs\DocumentationSearch::normalise()` **is** a first-party Arabic normaliser already in this repository — alef variants, teh marbuta, alef maqsura, tatweel, diacritics — but it is applied only to the documentation centre; product search is one `LIKE %term%` on `products.name`. *Dynamic filters*: the filter set — category, brand, price band, sort, plus rating on the API — is **hard-coded**.
- **Implementation:** `app/Providers/ViewServiceProvider.php` (`$search_products`); `app/Http/Controllers/HomeController.php` (`search_products()`, `product_page_filter()`); `app/Http/Controllers/Api/ApiController.php` (`search()`); `app/Support/Docs/DocumentationSearch.php` (`normalise()`, documentation only)
- **Evidence:** `GAP-351`, `GAP-356`, `GAP-357`, `GAP-190` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J36`, `J38`; `tests/Feature/Storefront/SearchDoesNotOfferUnpublishedProductsTest` — **8 cases, 5/5 mutants**, each door individually plus the API store predicate (the register's figures). Contract suite 58 passed and no response field changed shape. The `status = 1` predicate in `ViewServiceProvider` read directly in this pass.
- **Gap:** **(a) A live defect, OPEN:** `GAP-356` — `Category::product_details()` is `hasMany(Product::class, 'category_id', 'id')` with **no `status` filter**, and **stylique's and greentic's home-page category blocks render it, so the home page lists unpublished products.** It is distinct from `GAP-351`: that closed four *search* doors, this is a *listing* door. The predicate belongs at the **three storefront call sites**, not on the relation — four eager-load sites plus a `count()` a merchant reads, and changing the relation would change the merchant's own count. **(b) Owner decision:** `J36` — a comment-stripped, brace-matched-per-method census found **26** storefront methods reading `products` with no `status` predicate, and **several must NOT have one**: an order that is already placed must still resolve its product after the merchant unpublishes it, so a blanket predicate would break fulfilment. Carried meanwhile by a **bounded** assertion (`<= 24`), so closing a door cannot redden it — only opening a new one. **(c) Missing functionality:** Arabic synonym normalisation for products, which `J38` sizes honestly rather than half-building — **normalising the query alone is insufficient, because `LIKE` cannot normalise the haystack**, so the slice is a stored `name_normalised` column, a hook on every product writer, and a backfill. And dynamic filters, where `J38` records that the merchant-driven and attribute-driven readings **are different projects**. **(d) Human acceptance:** absent; Phase 03 has no owner-facing acceptance report (see *Missing source material*).
- **Responsible:** owner (`J36`, `J38`); Phase 03 for `GAP-356`
- **Next action:** **`GAP-356` IS CLOSED at its three storefront call sites (2026-11-30, re-verified by execution 2026-12-01) — do not redo it.** `HomeController::storeSlug()`'s `$top_categories` and both branches of `getProductCategory()` now constrain the eager load for status AND store; the relation is left unfiltered on purpose so the merchant's own product count keeps counting unpublished rows, and a test holds that. A second defect was found and closed on the way — a store-B product moved on to a store-A category id was listed on store A's home page, because `Product` is outside `scoped_models` and `products.category_id` carries no foreign key. 6 tests (5 red before the fix), 5 mutations all caught. **Everything else on this row is the owner's and must not be scoped first:** answer `J36` before touching the other 26 sites, and `J38` before scoping synonyms or filters — both readings of "dynamic filters" are larger than they look.

### `CUST-005` — 03-B. Shopper experience (FAMILY-LEVEL id)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «التقييمات الموثقة والأسئلة والمفضلة.» — *verified reviews, questions and favourites*. Bullet **5** of nine in section `03-B`.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the CUST-001...CUST-008 family-level entry, Content of 03-B, bullet 5`. **`CUST-001`…`CUST-008` is FAMILY-LEVEL ONLY in the register**: the plan cites the whole range against section `03-B` تجربة العميل, whose bullet count (**9**) does not equal the id count (**8**), *"so no per-id pairing is derivable"*. The OBLIGATION quoted below is the plan's own bullet, verbatim. **The id label is this project's working convention, not the plan's statement** — the gap register, `OWNER-DECISION-PACKAGE.md` §K and `docs/development/phase-6/` all use `CUST-003` for bullet 3 and `CUST-005` for bullet 5, an ordered reading of a family the register says cannot be ordered. The rows are written under those labels so the existing findings have somewhere to land; **nothing here asserts that the plan assigns bullet 3 to `CUST-003`.**
- **Owner decisions:** None. `J19` is open: must a product review require a completed purchase, and what happens to the reviews already published without one?
- **Expected behaviour:** A shopper sees reviews that are **verified** — tied to a real purchase — can ask questions about a product, and can keep favourites.
- **Actual behaviour:** **Three clauses, and the one the word «الموثقة» (*verified*) governs is the one that is half built.** *Verified reviews*: `GAP-312` records that a customer with **0 orders** posts a product review and gets HTTP 200, `status 1`, published immediately with no moderation, and that **no writer consults `orders`, `order_details` or `product_json`.** The *record* half is now closed: `testimonials` carries two nullable columns via `2026_11_26_000100_add_verified_purchase_to_testimonials_table` (no backfill, documented no-op `down()` — `testimonials` is a production table, the exact case CLAUDE.md §1's 45 `cost_price` values warns about), `App\Support\Commerce\VerifiedPurchase::orderIdFor()` and `::isVerified()` name `store_id` explicitly because `Order` carries **no** global scope, `ApiController::product_rating()` and `::add_review()` stamp it, and `product_detail`/`product_detail_guest` emit `verified_purchase` as a strict boolean (additive). **The GATE half is not built, deliberately** — whether a review requires a purchase is a product rule and Phase 03 is engineering-complete, so inventing it here is the scope decision CLAUDE.md §4.1 forbids. *Questions*: present on both sides — `App\Models\ProductQuestion`, a merchant-panel `Route::resource('product-question', …)` at `routes/web.php:1616`, and `HomeController` reading `ProductQuestion::where('product_id', $id)->where('store_id', $storeId)` for the storefront product page (all three confirmed in this pass). *Favourites*: a `Wishlist` model exists; CLAUDE.md §1's scoped-model table records it as carrying **no** `StoreScope` and not being in `scoped_models`, so it is not store-scoped by the framework.
- **Implementation:** `app/Support/Commerce/VerifiedPurchase.php` (`orderIdFor()`, `isVerified()`); `app/Http/Controllers/Api/ApiController.php` (`product_rating()`, `add_review()`, `product_detail()`); `database/migrations/2026_11_26_000100_add_verified_purchase_to_testimonials_table.php`; `app/Models/ProductQuestion.php`; `app/Http/Controllers/ProductQuestionController.php`; `app/Models/Wishlist.php`
- **Evidence:** `GAP-312`, `GAP-193`, `GAP-313`, `GAP-335` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K / §J `J19`; the migration's own columns and the three `ProductQuestion` sites read in this pass. `GAP-193` says in terms that **"the matrix row still needs `CUST-005`'s *verified* clause traced"** and that *"a requirement that appears zero times in the matrix is invisible to every count over it"* — this row is that trace.
- **Gap:** **(a) Owner decision — the whole of the *verified* clause:** `J19`. The engineering behind it is a column, a writer predicate and a badge; the rule is not engineering's. **(b) Missing functionality, named and not assumed safe:** the record is **point-in-time with no reversal**, so a later cancellation or refund leaves `verified_purchase = 1` — structurally `MKT-006`'s unmet reversal problem in another column. And the storefront **web** product page renders only aggregate stars and **no per-review list at all**, so there is no web surface to badge even once the rule exists. **(c) A deliberate omission with a measured reason:** `payment_status` is **not** in the predicate, because `P04-COD-01` records that `cod_collection_events` has no migration, so **no COD order can ever be settled** and a `Paid` clause would mark every COD buyer unverified permanently. `is_guest = 0` **is** required, as a security clause: `GAP-214` records a guest checkout adopting the `Customer` id found from the typed billing e-mail with no proof of ownership. **(d) Missing verification:** `Wishlist` is unscoped by the framework, and this row did not measure whether its handlers carry their own predicate. **(e) Human acceptance:** absent.
- **Responsible:** owner (`J19`); then Phase 03 or a named later phase
- **Next action:** Answer `J19`. Note that two live cross-tenant review defects were found on the way to this trace and are closed (`GAP-313`, a merchant planting a review on another store's product and moving that store's `products.average_rating` 5 → 1; `GAP-335`, the same handler's unscoped `user_id`), so the review surface is no longer the primitive it was — but the requirement's own clause is still unmet.

## Phase 04 Commerce (P4-0 .. P4-9)

### `P04-CH-01` — Commerce channels

**Status: NOT IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Phase 04 scope element 'channels' ('products, multi-warehouse stock, pricing, fulfilment, COD, returns, CHANNELS').
- **Source:** `CLAUDE.md §4 (DERIVED); docs/development/phase-2/PHASE-02-SCOPE.md:35 routes 'channels' to Phase 04`
- **Owner decisions:** None.
- **Expected behaviour:** Unknown — no surviving source defines which commerce channels are supported or what 'channels' means in the approved plan.
- **Actual behaviour:** Not addressed and not defined. PHASE-04-EXECUTION-PLAN.md and PHASE-04-FINAL-REPORT.md never use the word 'channel'. Channel-shaped surfaces that exist (storefront web, Flutter admin, POS, WhatsApp order intake, Zid/Shopify import services) all predate Phase 04 and were untouched by it.
- **Gap:** Both the requirement's meaning and any work against it.
- **Responsible:** owner dependency
- **Next action:** Ask the owner what 'channels' means in the Decision Register; it cannot be recovered from this repository, and the EX-001..EX-012 exclusions that would say whether it was excluded are lost.

### `P04-COD-01` — COD collection and settlement

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Owner decision, 2026-10-24, FINAL, quoted verbatim in app/Services/CodCollectionService.php: 'Withdraw the Delivered-based COD payment/settlement trigger now ... Require a separate verified cash collection event, recording the collector (merchant, courier or delivery company), collection amount, time and supporting evidence ... Implement the safe state transitions and required tests now; any schema-dependent accounting functionality remains gated on GATE F.'
- **Source:** `app/Services/CodCollectionService.php:10-25 (owner decision verbatim); CLAUDE.md §4 Phase 04 scope element 'COD'`
- **Owner decisions:** The 2026-10-24 decision authorises the staged seam, and GATE F gating covered schema-dependent accounting. GATE F has since CLOSED without this table, so the gating condition has lapsed rather than been satisfied — it is no longer a live approved deferral.
- **Expected behaviour:** A COD order settles only on a recorded verified collection event carrying collector type, collector id, amount, collected_at and evidence.
- **Actual behaviour:** THE SEAM EXISTS AND CAN NEVER FIRE. CodCollectionService (added at the Phase 2.5 merge 4e878b8d, not in Phase 04) writes to `cod_collection_events`, and that table has NO migration: it is still 0009_draft_create_cod_collection_events_table.php.draft under database/migrations/_gate_f_pending/, and the 15 promoted GATE F migrations (2026_11_02_000100..001500) do not include it — GATE F closed on 2026-11-02 covering tables that already exist in production, and this one does not. isAvailable() is therefore false, record() refuses with a Log::critical and verifiedCollectionFor() answers null. A grep for CodCollectionService across app/, routes/ and resources/views finds no caller outside comments — there is no merchant or courier UI to record a collection.
- **Implementation:** app/Services/CodCollectionService.php (seam only); app/Services/PaymentVerificationService.php COD state machine
- **Evidence:** tests/Feature/Commerce/CodCashCollectionTest.php and CodStateMachineTest.php exist (pre-Phase 04) and pin the refusing seam
- **Gap:** No table, no write path, no UI — so no COD order can ever be settled through the approved mechanism. Phase 04 did not touch this despite COD being a named scope element.
- **Responsible:** owner dependency (schema), then Phase 04/05 engineering
- **Next action:** Owner decision: create cod_collection_events (a NEW table, outside the GATE F production-alignment set) and build the collection-recording surface, or state that COD settlement stays unavailable.

### `P04-COD-02` — COD collection and settlement

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-F126 — 'a merchant may assert Paid on a COD order at creation, which credits the wallet before the parcel leaves — the literal condition owner decision D-06 forbids'. Owner principle 3: 'COD is paid only after verified collection'.
- **Source:** `docs/development/phase-4/PHASE-04-FINAL-REPORT.md §4; docs/finance/P4-FINANCIAL-POLICY-DECISION-PACKAGE.md §3`
- **Owner decisions:** Owner decision D-06 and principle 3; the owner chose the validation option.
- **Expected behaviour:** Both manual order doors refuse cod + Paid at creation; a genuine counter sale stays expressible.
- **Actual behaviour:** IMPLEMENTED IN THE CURRENT TREE (post-Phase-04). Guards present at app/Http/Controllers/Api/DashboardController.php:6760 ('P4-F126 — AN UNCOLLECTED COD PARCEL MAY NOT BE ASSERTED AS ALREADY PAID') and app/Http/Controllers/OrderController.php:117; counter sales preserved via the existing POS payment type.
- **Implementation:** commit e03d72db
- **Evidence:** tests/Feature/Commerce/CodAssertedPaidAtCreationTest.php (10 cases); Phase 05 plan §0 records 'both guards falsified'
- **Gap:** Guards the CREATION door only; a merchant can still move a COD order to Paid later with no collection event, because no collection event can exist (P04-COD-01).
- **Responsible:** Phase 05 branch (P5-FIN-2), closing a Phase 04 finding
- **Next action:** Close the loop once collection events can be recorded.

### `P04-COD-03` — COD collection and settlement / Flutter

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-F145 — 'a merchant cannot change a COD order's status from the shipped app': the app always sends payment_status, the sheet echoes the order's current value, COD resolves to Pending under D-06, and the validator's in:Paid,Unpaid turns the echo into HTTP 422.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md §P4-F145`
- **Owner decisions:** Fixed on the owner's instruction in the post-closure financial package.
- **Expected behaviour:** An echoed payment status is not a transition and must not block a delivery-status change.
- **Actual behaviour:** IMPLEMENTED IN THE CURRENT TREE (post-Phase-04). app/Http/Controllers/Api/DashboardController.php:350-357 defines the statuses a merchant may SET, :417 restricts the validator to format only, :546 'P4-F145, PART 1 — AN ECHO IS NOT A TRANSITION', :572 'PART 2 — A REAL TRANSITION IS STILL CONSTRAINED'.
- **Implementation:** commit 05c58799
- **Evidence:** tests/Feature/Commerce/OrderStatusEchoCompatibilityTest.php (15 cases); Phase 05 plan §0 records 'both limbs falsified'
- **Responsible:** Phase 05 branch (P5-FIN-7), closing a Phase 04 finding
- **Next action:** None.

### `P04-EV-01` — MySQL-specific verification

**Status: VERIFIED COMPLETE** *(2026-11-29, by execution on MariaDB 10.11.14)*

- **Requirement (original wording / faithful reference):** Schema- and money-sensitive behaviour must be verified on real MySQL, because 'SQLite's type affinity hides real MySQL defects — that is how P01-SEC-13 survived'.
- **Source:** `CLAUDE.md §3; PHASE-04-FINAL-REPORT.md §7 'What the gates do not prove'`
- **Expected behaviour:** Phase 04's money arithmetic (coupon allocation, tax jurisdiction, refund totals, order-write transaction boundary) verified on a real MySQL/MariaDB harness.
- **Actual behaviour:** ONLY ONE NEW HARNESS WAS ADDED IN THE ENTIRE SPAN. `git log --diff-filter=A 54f607d8..HEAD -- tests/` shows exactly one new file under tests/Support/Security/bin/: verify-store-wallet-provisioning-on-mysql.php (and that came from the post-closure P4-F032 work). The report admits it: 'the money arithmetic in P4-F070 and P4-F082 is verified on SQLite decimals only.' The 40 pre-existing *-on-mysql.php harnesses cover earlier phases' concerns.
- **Evidence:** tests/Support/Security/bin/verify-store-wallet-provisioning-on-mysql.php only
- **Gap:** **CLOSED 2026-11-29, BY EXECUTION — and this row's own Gap line had gone stale.** It read *"Coupon allocation, tax banding, refund totals and the new transaction boundary have no MySQL verification"*, and its Next action asked for exactly four harnesses. **All four were added in a single commit, `19e659a51` on 2026-11-26** — after this row was written — and the row was never updated, so it kept asking for work that existed. Measured on a real **MariaDB 10.11.14** (the version CLAUDE.md's own measurements were taken on), provisioned in the container for this purpose: `verify-coupon-allocation-on-mysql` **13 checks**, `verify-tax-band-totals-on-mysql` **19**, `verify-refund-total-coercion-on-mysql` **14**, `verify-order-write-transaction-on-mysql` **13** — **0 failures across all four**.
- **The whole suite was run, not just these four, and that produced two further findings.** All **77** `verify-*-on-mysql.php` harnesses were executed: **71 passed, 1 skipped (it declined to measure), 0 product defects.** The one initial FAIL was `verify-dashboard-rankings-on-mysql` and it was **a precondition, not a defect** — its own docblock requires a TCP account deliberately other than `root`, because MariaDB's root authenticates over the unix socket; provisioning that account gave 13 checks, 0 failed. And the runner's own closing ratchet — *"A script nobody runs is not evidence"* — reported **five scripts the roster never invoked**: `verify-ops-measurements`, `verify-plan-order-id-uniqueness`, `verify-product-name-fold`, `verify-support-access-grants` and `verify-warehouse-allocation`. Each was run by hand (**24 + 5 + 16 + 31 + 18 = 94 checks, 0 failures**) and then **wired into the roster**, so they are standing evidence rather than scripts that happen to exist. Three needed their own env prefix and `ops-measurements` reads no environment at all, taking CLI flags — presumably why they were left off.
- **Responsible:** Phase 04 engineering — **done for this row.** What is NOT established is anything about the *production* server: this is a throwaway MariaDB in a container, so it proves the arithmetic and the collation behaviour, not the state of any live database.
- **Next action:** None for the four money paths. Keep the roster complete — the runner fails loudly when a harness exists off it, which is how these five were found.

### `P04-EV-02` — Browser / integration evidence

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** 'Written from measurement, not from reading alone'; 'HTTP 200 is not evidence ... Every assertion must read the body or the database' (standing constraints).
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md header and §8`
- **Expected behaviour:** Captured, reproducible browser/integration evidence for the commerce surfaces the phase touched.
- **Actual behaviour:** The phase opened with a genuine browser measurement (plan §2.1-§2.3: a completed guest COD order, a forged encrypted order link refused with HTTP 403) but produced NO captured artefacts. There is no docs/development/phase-4/evidence/ directory, while phases 2, 2.5 and 3 each have one. All Phase 04 evidence is PHPUnit-level: 21 new test files plus 1 MySQL harness.
- **Evidence:** narrative measurements in PHASE-04-EXECUTION-PLAN.md §2; 21 test files added in the span
- **Gap:** No reproducible browser/integration evidence set; the §2.1 and §2.2 measurements cannot be re-run by a later reader.
- **Responsible:** Phase 04 engineering
- **Next action:** Capture the journeys (P04-P9-01) into an evidence directory on the pattern phases 2.5 and 3 already use.

### `P04-FIN-01` — Order / wallet reconciliation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-F124 — 'what cancelling an order should do to payment_status for prepaid, COD, wallet-credited, refunded, uncollected and duplicate-cancelled orders'. Owner principles 1 and 2: payment status reflects actual customer settlement; cancellation does not erase evidence of a captured payment.
- **Source:** `docs/development/phase-4/PHASE-04-FINAL-REPORT.md §4; docs/finance/P4-FINANCIAL-POLICY-DECISION-PACKAGE.md §2`
- **Owner decisions:** Owner chose Option A; the decision text is quoted verbatim in the service's docblock.
- **Expected behaviour:** Cancellation reverses the merchant's entitlement without rewriting orders.payment_status, idempotently, with the reason recorded in the financial ledger (owner Option A).
- **Actual behaviour:** IMPLEMENTED IN THE CURRENT TREE (post-Phase-04). app/Services/OrderEntitlementReversal.php carries the owner's Option A verbatim and never touches orders.payment_status; call sites now cover the doors the package measured — app/Models/Order.php:757, Api/DashboardController.php:700, :6097, :6115, Api/DeliverySyriaOrderController.php:242 — and OrderFinancialService:386 recognises the new states. Note the package's own correction: there are SEVEN cancel doors, not six.
- **Implementation:** app/Services/OrderEntitlementReversal.php; app/Services/OrderFinancialService.php
- **Evidence:** tests/Feature/Commerce/CancellationLedgerSemanticsTest.php (17 cases); commits 14aeb185, 8abce4c8, 6ee6de56 (the three doors that bypassed the engine)
- **Responsible:** Phase 05 branch (P5-FIN-1), closing a Phase 04 finding
- **Next action:** None. Phase 05's own plan table still shows an older 'three non-engine doors outstanding' status — that row is stale and should be resynced.

### `P04-FIN-02` — Order / wallet reconciliation

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-F032 — 'an order in a store with no store_wallets row writes no financial record and loses that credit permanently'. Owner principle 5: 'Missing wallets must never silently lose credits'.
- **Source:** `docs/development/phase-4/PHASE-04-FINAL-REPORT.md §4; docs/finance/P4-F032-WALLET-RECONCILIATION-PROCEDURE.md`
- **Owner decisions:** Owner approved the forward provisioning and separately gated historical recovery.
- **Expected behaviour:** A wallet exists wherever an order can credit one; a lost credit is never silent.
- **Actual behaviour:** FORWARD FIX IMPLEMENTED IN THE CURRENT TREE: app/Services/StoreWalletProvisioning.php is the single creator of a store_wallets row, called by the two store-creation doors and by OrderFinancialService::createForOrder(). Within Phase 04 itself only the SILENCE was fixed (a critical log naming order, store and amount, commit c6f77fb4).
- **Implementation:** app/Services/StoreWalletProvisioning.php, commit aa9535e6
- **Evidence:** tests/Feature/Commerce/StoreWalletProvisioningTest.php (10 cases); tests/Support/Security/bin/verify-store-wallet-provisioning-on-mysql.php — the ONLY new MySQL harness in this whole span (13 checks per the Phase 05 plan)
- **Gap:** Historical lost credits — see P04-FIN-03.
- **Responsible:** Phase 05 branch (P5-FIN-5), closing a Phase 04 finding
- **Next action:** None for the forward fix.

### `P04-FIN-03` — Order / wallet reconciliation

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Owner instruction, verbatim: 'Do not backfill or credit existing production orders automatically. Prepare a READ-ONLY reconciliation procedure for historical missing credits, including the required production-replica queries. Historical recovery remains separately approval-gated.'
- **Source:** `docs/finance/P4-F032-WALLET-RECONCILIATION-PROCEDURE.md (owner instruction quoted verbatim)`
- **Owner decisions:** YES — the verbatim instruction above. Cited rather than inferred.
- **Expected behaviour:** A read-only procedure exists, is never run from here, and historical recovery stays approval-gated.
- **Actual behaviour:** The procedure exists and declares its own state: 'STATUS: PROCEDURE ONLY. NOTHING HERE HAS BEEN RUN, AND NOTHING HERE WRITES.' Every row count is written as '?' because this session has no production access.
- **Implementation:** documentation only, by instruction
- **Evidence:** docs/finance/P4-F032-WALLET-RECONCILIATION-PROCEDURE.md §1-§2
- **Gap:** How many orders lost credit, and whether it is recoverable, is unanswered and unanswerable without a production replica.
- **Responsible:** owner dependency (production access)
- **Next action:** Run the queries on a replica when someone with access is authorised to.

### `P04-FIN-04` — Order / wallet reconciliation

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P4-F128 — 'the wallet can be moved without the order, in both directions, with no reconciliation anywhere'.
- **Source:** `docs/development/phase-4/PHASE-04-FINAL-REPORT.md §4; docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §0 ('P4-F128 reconciliation + finance-screen audit — outstanding')`
- **Owner decisions:** Owner principle 4 covers the direction; no implementation decision has closed it.
- **Expected behaviour:** Wallet movements reconcile against orders; a movement without an order is detectable.
- **Actual behaviour:** *Re-measured 2026-11-25 (#204).* **PARTIALLY IMPLEMENTED, and the two halves of this row are now in different states.** THE RECONCILIATION SURFACE NOW EXISTS: `php artisan payments:reconcile` (`App\Console\Commands\ReconcileInitiatedPayments` over `App\Services\Payments\Reconciliation\`) asks each provider that can be asked authoritatively about every previously initiated PLAN payment, settles a confirmed and matching one exactly once in one transaction through the existing engine, records a discrepancy on the intent and in `audit_logs`, and lists what only a person can resolve — and it is the FIRST READER `PlanPurchaseIntent::unreconciled()` has ever had (that query had zero readers in `app/`, `routes/` and `resources/views`, so the surface the F229 design 'points a human at' pointed at nobody). It is report-only unless `--apply`. THE WALLET-VERSUS-ORDER AXIS THIS ROW NAMES IS STILL NOT CLOSED: that remains the read-only reporter `report-settlement-entitlement.php`, which has never been run against real data because no production replica is reachable from here. The sentence 'app/Console/Commands/ holds no reconciliation command' was true when written and is now false.
- **Gap:** The order↔wallet reconciliation this row is about — a wallet movement with no order behind it — is still detectable only by the read-only reporter, and that reporter has never produced a result on real data. What #204 closed is the PLAN half and the surface the wallet half will need; it did not change what the finance screen does or what a wallet movement means.
- **Responsible:** Phase 05 (P5-FIN-4), on a Phase 04 finding
- **Next action:** Run `report-settlement-entitlement.php` against a restored copy of production (owner/operator: no replica is reachable from here), and decide whether the wallet axis gets its own `payments:reconcile` leg or stays a report. **Evidence for the part that is built:** `docs/finance/P204-PAYMENT-RECONCILIATION.md`; `tests/Feature/Payments/PlanPaymentReconciliationTest` (32 cases); `verify-module-payment-boundary-on-mysql.php` (16 checks).

### `P04-FL-01` — Flutter end-to-end compatibility

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** Preserve Flutter compatibility including its API contracts (standing principle 2), and P4-F114 — 'POST /api/admin/update-customer answers 401 to merchant staff, forcing a logout in the shipped app'.
- **Source:** `CLAUDE.md §2 standing principle 2; docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md medium table (P4-F114); CLAUDE.md §1 ('the shipped Flutter app forces a logout on any 401')`
- **Expected behaviour:** No Phase 04 change breaks the shipped app, and the known 401-logout defect is removed.
- **Actual behaviour:** Compatibility was actively protected (OrderStatusEchoCompatibilityTest, the F145 echo fix, and the F124 package's refusal of a new payment_status value precisely because 'shipping the server first strands the app'). But P4-F114 IS STILL LIVE: app/Http/Controllers/Api/DashboardController.php:9728-9735 returns HTTP 401 whenever the token's user type is not in ['admin','super admin'] — i.e. for merchant staff — which force-logs-out the shipped app. The Contract suite is 7 files / 45 tests and drives payload shape, locale and Lynomia contracts; it drives no commerce journey.
- **Implementation:** app/Http/Controllers/Api/DashboardController.php (F145 and F124 arms)
- **Evidence:** tests/Contract/ (7 files, 45 tests); tests/Feature/Commerce/OrderStatusEchoCompatibilityTest.php
- **Gap:** None. `P4-F114` is fixed (`bc0d48cc`, verified 2026-11-26) and an end-to-end journey is now driven: `tests/Contract/FlutterOrderJourneyContractTest.php` runs 10 cases over `orderlist` -> `vieworder` -> `orders/update-status` -> `order-cancel` -> `update-customer`, endpoints taken from `flutter-endpoints.json` and premise-asserted as still manifested and still routed with `custom.auth`.
- **Responsible:** Phase 04 engineering
- **Next action:** Fix F114 with a staff-token test, and add contract coverage for the Flutter order/cancel/status journey.

### `P04-FL-02` — Flutter end-to-end compatibility

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P4-F104 / P4-F105 — the app's Return transition writes return_status=2 without restocking and 'silently disarms the web's restock door'.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md high table`
- **Expected behaviour:** The app's Return and status transitions account for the goods exactly once and do not disarm the web door.
- **Actual behaviour:** The restock half was closed under P4-4, which also CORRECTED the finding ('both return arms write return_status = 1, not 2'). The transition-guard half of F105 is not closed — see P04-P4-03.
- **Implementation:** commits 227425d7, 4f804baf
- **Evidence:** tests/Feature/Commerce/ApiOrderStatusTransitionTest.php, DeliverySyriaReturnRestockTest.php
- **Gap:** No from-state transition rules on the shared writer.
- **Responsible:** Phase 04 engineering
- **Next action:** Covered by P04-P4-03.

### `P04-GOV-01` — Governance of Phase 04 closure

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** 'EVERY ORIGINAL REQUIREMENT MUST REMAIN ACCOUNTED FOR' — a phase may not close with requirements deferred, partially delivered or unevidenced without that being visible.
- **Source:** `The owner's standing rule as given to this audit; PHASE-04-FINAL-REPORT.md's own framing`
- **Expected behaviour:** The closure report accounts for every package and every confirmed finding, including the ones not done.
- **Actual behaviour:** The report is unusually honest about what it did NOT do (§4 six owner decisions, §5 security blockers, §6 'Recorded, not fixed', §7 'What the gates do not prove', and §3 on four layers of review finding defects in its own fixes). But three things are NOT accounted for anywhere in it: (1) P4-1 is still an OPEN package — the project's own task ledger carries 'P4-1: storefront commerce correctness' as PENDING — while the report reads as a closure; (2) the six end-to-end journeys A-F are never mentioned; (3) of 94 confirmed register findings, roughly 33 were closed and the remainder are neither fixed nor individually dispositioned in the report. The report's headline counts only the HIGH set ('sixteen of the eighteen HIGH confirmed findings are now closed').
- **Evidence:** PHASE-04-FINAL-REPORT.md; docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md; the project task ledger
- **Gap:** No disposition line for ~60 confirmed medium/low findings; no statement that P4-1 is open; no statement about journeys A-F.
- **Responsible:** Phase 04 engineering, then owner acceptance
- **Next action:** Give every one of the 94 confirmed rows an explicit disposition, and state P4-1's open status in the closure document.

### `P04-M0-01` — P4-0 Inventory and plan

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-0 deliverable: a commerce inventory and an executable execution plan, 'written from measurement, not from reading alone'; 12 domains inventoried, every claimed defect handed to an independent reviewer told to refute it.
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md (header, §5); docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md:1-25`
- **Expected behaviour:** A plan a later reader can execute, plus a register of claims each confirmed or refuted by adversarial review, with per-domain detail.
- **Actual behaviour:** Both artefacts exist and are substantive: the plan (17 KB) with packages P4-0..P4-9 and per-package acceptance clauses, and the register (88 KB) with 117 claims, 94 confirmed (18 high / 42 medium / 34 low), 17 refuted by name, 6 already tracked, plus 12 per-domain files (52-88 KB each) under docs/development/phase-4/findings/. The register states its own limit: 'a register row is a claim about the code, not a measurement of runtime, and not work done'.
- **Implementation:** docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md; docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md
- **Evidence:** docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md and the 12 files in docs/development/phase-4/findings/ (cart, checkout, customer-identity, flutter-contract, inventory-stock, order-lifecycle, order-write, payments-core, payments-gateways, pricing-discounts, refunds-returns, tax-shipping)
- **Responsible:** Phase 04 engineering
- **Next action:** None. Note that the inventory is a claim set, not evidence of delivery — 61 of the 94 confirmed rows are still open (see rows below).

### `P04-P1-01` — P4-1 Storefront commerce correctness

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** 'a storefront's language is its own, not the first merchant's' — every commerce AJAX message must follow the store being visited, not the first type-admin row in the shared database.
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §3 and §7 (row 1)`
- **Expected behaviour:** On an English storefront, POST /product_cart, /wish-list-count and /states-list answer in English; the fallback consults the store, never Cache::remember('admin_details').
- **Actual behaviour:** Fixed. tests/Feature/Commerce/StorefrontLocaleFollowsTheStoreTest.php exists (203 lines, 5 #[Test] cases) and the plan records falsification: 'restoring the admin fallback reddens 4 of 5'. I read the test file's structure, not its execution.
- **Implementation:** app/Http/Middleware/ThemeLanguage.php, commit 073de166
- **Evidence:** tests/Feature/Commerce/StorefrontLocaleFollowsTheStoreTest.php (5 cases); falsification recorded in PHASE-04-EXECUTION-PLAN.md §7
- **Responsible:** Phase 04 engineering
- **Next action:** None.

### `P04-P1-02` — P4-1 Storefront commerce correctness

**Status: PARTIALLY IMPLEMENTED**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `PARTIALLY IMPLEMENTED`, and the register was right.** Found by
> `GapRegisterAndTraceabilityAgreeTest`, the cross-document gate added the same day: the
> first seven disagreements were found by hand, and running the gate immediately produced
> five more, of which this is one. Checked against the code and the commit before this
> line was changed.
>
> The bilingual cart/checkout harness -- half of P4-1's stated acceptance -- SHIPS: `tests/Feature/Commerce/BilingualCartCheckoutHarnessTest`, 47 cases and 481 assertions, driving all three parts in both languages. It also surfaced three attributes that needed no decision.
>
> Evidence: `GAP-128` in `MASTER-PLAN-GAP-REGISTER.md`, commit `13d30927`. The original wording of this section
> is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** P4-1 acceptance, verbatim: 'a storefront harness driving cart and checkout in BOTH languages, asserting the message language matches the page'.
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6, P4-1 acceptance clause 2`
- **Expected behaviour:** A repeatable harness that drives add-to-cart and checkout on an Arabic (RTL) and an English (LTR) storefront and asserts message language against page language.
- **Actual behaviour:** No such harness exists. The only artefact is the 5-case locale test above, which pins the fallback, not a driven cart/checkout journey in two languages. No Phase 04 evidence directory exists at all (phases 2, 2.5 and 3 each have docs/development/phase-*/evidence/; phase-4 has only three .md files plus findings/).
- **Gap:** The bilingual cart/checkout harness, which is half of P4-1's stated acceptance.
- **Responsible:** Phase 04 engineering — P4-1 is still open (task ledger row 'P4-1: storefront commerce correctness' is PENDING while the phase was reported closed)
- **2026-12-01 — BUILT. THE OWNER DECISION THIS LINE OFFERED AS AN ALTERNATIVE IS NOT NEEDED AND MUST NOT BE SOUGHT.** The next action below read *"Build the two-language cart+checkout harness, or record an explicit owner decision that the 5-case locale pin is sufficient."* The harness ships — `tests/Feature/Commerce/BilingualCartCheckoutHarnessTest`, named in the reconciliation block at the top of this row since 2026-11-26 — and the reconciliation block and this line then disagreed for five days, which is how a workstream came to be dispatched to build it a second time. **MEASURED 2026-12-01: 47 passed, 481 assertions**, driving add-to-cart, the basket and checkout on an Arabic (RTL) and an English (LTR) storefront and asserting the message language against the page language, which is the acceptance clause verbatim. Three attributes it surfaced needed no decision and were fixed with it. The 5-case locale pin remains as the fallback pin it always was; it is not a substitute and nothing now rests on it.
- **The rendered half is separate and also done**, so do not confuse the two: a browser capture of the same two-language cart and checkout was taken with Playwright/Chromium and committed (`6be0e5784`). A harness proves the strings; a capture proves the paint. Neither replaces the other.
- **Next action:** None for the harness or the capture. Promote this row only on the rest of P4-1 — see `P04-P1-03` (the three cart-edge rows) and `P04-P1-04`'s note that variant SELECTION is still not exercised by a driven journey. Do **not** put the 5-case-pin question to the owner; the work it was an alternative to is finished.

### `P04-P1-03` — P4-1 Storefront commerce correctness

**Status: PARTIALLY IMPLEMENTED**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `PARTIALLY IMPLEMENTED`, and the register was right.** The two canonical documents disagreed for
> seven requirement ids and NOTHING CROSS-CHECKED THEM, so the disagreement was invisible;
> all seven leaned the same way, with this document understating what had been delivered.
> That is the safe direction and still wrong, because §4.1 forbids a figure that is not the
> exact one. Checked against the code and the commit before this line was changed, not
> taken from the register.
>
> All three named defects now have a verdict, and one of them -- P4-F004, guest basket identity -- DID NOT REPRODUCE: it was already fixed on 2026-11-22 by `App\Support\Commerce\GuestBasketIdentity::forRequest()`, so the word 'untouched' in the original row was stale when it was written. The guest remove and the login merge are fixed.
>
> Evidence: `GAP-129` in `MASTER-PLAN-GAP-REGISTER.md`, commit `7645b564`. The original wording of this
> section is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** 'cart edge behaviour (quantity bounds, removal, guest→customer persistence); P4-F002 P4-F004'.
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6, P4-1 scope line`
- **Expected behaviour:** Quantity bounds enforced; removal actually removes; a guest basket survives sign-in without orphaning or duplicating lines.
- **Actual behaviour:** Not addressed. P4-F004 is still live in the code I read: the guest cart is WRITTEN under session()->getId() (app/Http/Controllers/CartController.php:401) and READ from the cart cookie (:134, :169, :188). P4-F005 (quantity_type=remove reports success and removes nothing) and P4-F011 (login merge creates a duplicate line) carry no fix or test. No cart-edge test was added in the phase.
- **Gap:** Guest basket identity, removal no-op and login-merge duplication are all untouched.
- **Responsible:** Phase 04 engineering (P4-1 open)
- **Next action:** Close P4-1 properly or re-classify these three register rows with the reason they were dropped.

### `P04-P1-04` — P4-1 Storefront commerce correctness

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** The variant-control question in §4 — only 1 of 32 store-1 products is variant_product=1 and its page renders a variant_form with no variant controls; 'whether the missing control is the theme or the data is P4-1's first question'.
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §4 (table row 4) and §7 (row 2)`
- **Expected behaviour:** A variant product renders its selectors and remains sellable after an edit.
- **Actual behaviour:** The root cause was found and fixed as P4-F119 ('editing a variant product makes it unsellable' — the edit emptied the storefront selectors). tests/Feature/Storefront/VariantOptionsRenderTest.php was added; the plan records 'reverting the partial reddens 5 of 6; the one that stays green is the create-shape guard'.
- **Implementation:** commit 23092f17 'P4-1: editing a variant product stopped it selling'; register §P4-F119
- **Evidence:** tests/Feature/Storefront/VariantOptionsRenderTest.php; falsification in PHASE-04-EXECUTION-PLAN.md §7
- **Gap:** The original fixture observation (a store with one variant product) is unchanged, so variant SELECTION is still not exercised end to end by a driven journey.
- **Responsible:** Phase 04 engineering
- **Next action:** Exercise variant selection in the P4-1 harness when it is built.

### `P04-P1-05` — Cart and GUEST checkout

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** Full cart and GUEST checkout must work end to end (the phase's premise: 'a guest can buy something today', order #020261115232155, COD, is_guest=1).
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §1 and §2.1`
- **Expected behaviour:** A guest adds to cart, enters billing, chooses COD and reaches /order-complete with an order row written.
- **Actual behaviour:** The journey works — but the evidence is a one-off narrative measurement in the plan (order reference quoted, orders table 9→10 rows) with no captured artefact, no script and no test. One real guest defect was fixed in the phase: P4-F096, an incomplete guest billing form answered HTTP 500 instead of the shopper's validation message (commit 51d8f45e), falsified ('removing the guard re-reddens it with the measured 500').
- **Implementation:** pre-existing WorkDo checkout; P4-F096 fix at commit 51d8f45e
- **Evidence:** PHASE-04-EXECUTION-PLAN.md §2.1 narrative only; P4-F096 has a test per the final report §2, no evidence artefact directory exists for phase 4
- **Gap:** No reproducible guest-checkout journey artefact: no screenshot set, no harness script, no state-asserting test for the whole journey.
- **Responsible:** Phase 04 engineering (P4-9)
- **2026-12-01 — THE HARNESS EXISTS AND ASSERTS EXACTLY WHAT THE NEXT ACTION ASKED FOR, INCLUDING THE DISTINCTION THAT IS THE WHOLE POINT.** `tests/Feature/Journeys/CommerceJourneyTest::test_journey_1_a_guest_completes_the_purchase_the_plan_measured()` drives the journey the plan narrated — catalogue, product page, a basket **minted by the application** rather than hand-written, the basket page, checkout, then `POST {slug}/process-order` with `payment_type=cod` — and it names this requirement in its own body. **It asserts the LANDED PATH, not the status**, and says why in-source: a refusal on that door is ALSO a 302, to `/` with a session error, so the status cannot tell "ordered" from "refused" and the destination can; the failure message prints the Location it actually got and the session error beside it. **Then it asserts the `orders` row**: exactly one row, `store_id`, `is_guest = 1`, `payment_type = 'cod'`, `final_price` against the basket total to a delta, a non-empty `product_order_id` (without which `/order-complete` has nothing to show), and the decoded `product_json` line count and product id. **Two premises carry it, and both are the kind that make a journey test pass for the wrong reason if left out:** `settings.stock_management` must be `on` or the order writer never enters its stock block and the stock assertion is about code that did not run; and a separate case asserts the guest order route carries **no** authentication guard, with the message that if it ever does, *"journey 1 no longer exists as a journey and `P04-P1-05` must be re-read."* **One assertion in it was asserted the wrong way round first and the refutation is recorded rather than quietly dropped:** a guest order DOES carry a `customers` row — `PaymentController::handleCustomerRegistration()`'s guest arm creates it, and `is_guest` records only that no account LOGIN was used — so the assertion worth making is the 2026-11-07 owner safeguard's, that the row belongs to THIS store, read through `Customer::withoutGlobalScopes()` because `Customer` is one of the eleven models that really filter and a scoped read would answer against a resolved tenant instead of against the table.
- **MEASURED 2026-12-01: `CommerceJourneyTest` 9 passed, 165 assertions.** Not promoted to `VERIFIED COMPLETE` here, and the reason is not the harness: journey 1 passes, and a sibling case in the same file (`test_a_product_with_no_oversell_choice_sells_its_last_unit_twice`) PINS a live oversell on the same writer. The guest journey is verified; the file it lives in also records what is not.
- **Next action:** None for the harness — it exists, it asserts the landed path and the `orders` row, and it is named above. The remaining gap in this row's own wording is the **evidence artefact** (a `docs/development/phase-4/evidence/` directory, which still does not exist, where phases 2, 2.5, 3 and 6 each have one); a rendered capture of the same journey belongs there, not a second harness.

### `P04-P1-06` — Cart and GUEST checkout

**Status: VERIFIED COMPLETE** *(2026-11-25)*

- **Requirement (original wording / faithful reference):** P4-F002 — 'api/{slug}/cart-check-guest discloses any tenant's product and per-variant stock to any Sanctum token holder'.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md, medium-severity table (P4-F002)`
- **Expected behaviour:** The guest cart check resolves products within the slug's store and discloses no other tenant's stock.
- **Actual behaviour:** **FIXED AND FALSIFIED.** Reproduced at HEAD before the change rather than inferred from the earlier reading: `POST /api/{storeA-slug}/cart-check-guest` carrying a store-B product id answered **HTTP 200** with that product's stock figure — 4242 on the plain arm, 777 on the per-variant arm — **identically for a customer, a merchant and a driver token of store A**, because `custom.auth` logs a token's owner into the guard matching its tokenable class and this handler has no customer binding at all. `$store = getStore($slug)` was read at the top and used for nothing but the "Store not found." early return. Nothing underneath contained it: `Product` and `ProductVariant` carry `StoreScope` but neither is in `config/tenancy.php`'s `scoped_models`, so `isActiveFor()` short-circuits and **no predicate is added for any principal** — the `null_tenant => 'open'` rule does not even come into it. Both lookups now carry `->where('store_id', $store->id)`, the pattern `check_variant_stock()` in the same class already shipped. **Line numbers had drifted** from the earlier reading (:6818/:6821 → :6862/:6866).
- **Implementation:** `app/Http/Controllers/Api/ApiController.php`, `cart_check_guest()` — both the plain and the variant lookup
- **Evidence:** `tests/Feature/Security/StorefrontGuestCartStockTenancyTest.php` — 9 cases. Failing-first: the two disclosure cases failed on the exact figures ("4242 is not equal to 4242", "777 is not equal to 777") and the malformed-item case on a 500, while every control passed. Three mutations, each disabling one guard, each killing exactly one case: the plain predicate, the variant predicate, and the defensive key reads. Contract suite 45 passed, so the shipped Flutter app's contract is unchanged; the storefront siblings (`StorefrontCrossTenantProductTest`, `StorefrontCartWishlistAuthorizationTest`, `ForeignProductCartChainTest`) 63 passed.
- **Three things this fix deliberately also records:** fixing only the plain lookup would have **looked** like a fix while leaving the per-variant figure fully disclosed, because the variant branch overwrites `$product` before the stock is read; the handler reads the request key as the misspelled `varient_id`, which appears nowhere else in `app/`, so a census grepping `variant_id` misses this surface entirely (the spelling is preserved because it is the contract clients already send); and **the variant arm is gated on the already store-verified product rather than on a second `store_id` predicate** — the independent review's finding. `product_variants.store_id` is nullable and this project has MEASURED it drifting (`ProductController:2873-2895`: an operator's no-op save stamped `store_id = 1` on a store-7 product's variants, and the comment names the store-scoped readers that then stop seeing them, including one whose deletion a drifted row survives). A fourth blind reader on a pre-checkout stock gate would tell a shopper their own merchant does not sell their own product. Gating on the product is as safe and agrees with `productOfCartLineStore()`, which deliberately accepts a NULL `store_id`. Carried as `GAP-237`.
- **Gap:** None for this route. **The defect FAMILY is wider than this requirement's wording and is now registered rather than described:** `GAP-233` (`product-detail` and `product-detail-guest` return the whole foreign product row, its image gallery and reviewer names and **e-mail addresses** — strictly worse than this requirement's one integer — plus a missing `empty($store)` guard that 500s on an unknown slug), `GAP-234` (`sub-category` / `-guest` return every store's uncategorised products when `category_id` is omitted, via the null-to-`whereNull` conversion), `GAP-235` (an existence oracle and two live 500s), `GAP-236` (the guard-class census misses `auth('customers')->guest()`, a third syntax, at three further sites), `GAP-237` (the unresolved NULL/drift policy).
- **Responsible:** closed; the sibling routes remain Phase 04 engineering
- **Next action:** None for P4-F002. `GAP-233` is the next slice, being strictly worse than this one: same family, larger payload, includes customer e-mail addresses.

### `P04-P2-01` — P4-2 Pricing arithmetic

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-2 acceptance: 'a multi-line basket fixture ... in which a flat coupon reduces the basket by its own amount exactly once, and a basket under the spend threshold is not discounted at all, asserted on orders.final_price and not on the AJAX figure alone'. (P4-F001, P4-F063, P4-F062)
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-2; §7 rows 3-6`
- **Owner decisions:** P4-F118 and P4-F120 were deliberately NOT fixed because each changes what a merchant's existing coupons do or what a money column means — see P04-P2-03.
- **Expected behaviour:** One flat discount per basket; minimum_spend/maximum_spend gates applied in the cart readers as well as apply_coupon; order-independent allocation.
- **Actual behaviour:** Fixed and falsified. tests/Feature/Commerce/MultiLineCouponArithmeticTest.php exists (14 cases). The plan records 'reverting both readers reddens 7 of 10', the spend gate 'in the same 7', and that review of the fix itself caught a first-come allocation that moved the tax base by 20.00 and then a pro-rata bound error (933.33 discount on a 750.00 basket, final report §3).
- **Implementation:** commits under P4-2; app/Models/Cart.php coupon readers
- **Evidence:** tests/Feature/Commerce/MultiLineCouponArithmeticTest.php (14 cases), tests/Feature/Commerce/RefusedCouponLinePriceTest.php; falsifications recorded in PHASE-04-EXECUTION-PLAN.md §7
- **Gap:** Arithmetic verified on SQLite decimals only — see P04-EV-01.
- **Responsible:** Phase 04 engineering
- **Next action:** None for the arithmetic; carry the MySQL gap to P04-EV-01.

### `P04-P2-02` — Coupon-redemption integrity

**Status: PARTIALLY IMPLEMENTED**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `PARTIALLY IMPLEMENTED`, and the register was right.** The two canonical documents disagreed for
> seven requirement ids and NOTHING CROSS-CHECKED THEM, so the disagreement was invisible;
> all seven leaned the same way, with this document understating what had been delivered.
> That is the safe direction and still wrong, because §4.1 forbids a figure that is not the
> exact one. Checked against the code and the commit before this line was changed, not
> taken from the register.
>
> The deactivated coupon is gated at `Coupon::findByExactCode()` and at `Cart::getCouponTotalAmount()`, with one explicit `activeOnly: false` opt-out for the redemption recorder. 7 new cases on the web writer and 12 added to the authorization test.
>
> Evidence: `GAP-132` in `MASTER-PLAN-GAP-REGISTER.md`, commit `86332084`. The original wording of this
> section is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** Coupon redemption must be recorded truthfully: P4-F134 'ordersave may record no coupon redemption at all, so coupon caps never see those orders'; P4-F135 'a refused coupon still writes order_coupon_details and user_coupons, burning the shopper's allowance'; P4-F061 'coupons.status is written by every coupon editor and read by no gate — deactivating a store coupon does not stop it discounting'.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md (medium table P4-F061; §P4-F134, §P4-F135); PHASE-04-FINAL-REPORT.md §6 'Recorded, not fixed'`
- **Owner decisions:** None recorded. The report's own words are 'Needs a driven test before anything changes' — that is an engineering judgement, so this is NOT OWNER-APPROVED DEFERRED.
- **Expected behaviour:** Every redemption that discounts an order is recorded; a refused coupon records nothing; a deactivated coupon does not discount.
- **Actual behaviour:** All three open. F061 verified in the code I read: app/Models/Cart.php:1146-1178 gates the coupon on expiry date, total usage limit and per-user limit only — there is no `status` predicate anywhere in that gate, and none in ApiController::apply_coupon's query (:4499). F134/F135 are explicitly 'RECORDED, NOT FIXED' in the register and the final report, with the engineering reason 'the fix direction changes what shoppers may spend' — an engineering deferral, not an owner decision.
- **Gap:** Coupon caps can be evaded (F134) and shopper allowances burned on refusals (F135); deactivated coupons still discount (F061).
- **Responsible:** Phase 04 engineering, with an owner decision on what live coupons may do
- **2026-12-01 — ALL THREE ROWS ARE CLOSED WITH TESTS, AND THE NEXT ACTION BELOW WAS DISCHARGED IN TWO SEPARATE CHANGES THAT NEITHER REVISED IT.** It read *"Drive F134/F135 with a test before changing behaviour, as the register asks; add the status predicate for F061 behind a decision about live coupons."* **`P4-F061`** — the reconciliation block at the top of this row already records the gate, at `Coupon::findByExactCode()` and `Cart::getCouponTotalAmount()`, with one explicit `activeOnly: false` opt-out for the redemption recorder, which is the right exception: a recorder that refused a deactivated coupon would fail to record a redemption that had already been granted. The merchant-facing half shipped separately — the coupon list now shows whether a coupon is switched on, because a gate the merchant cannot see is a gate they cannot use. **`P4-F134`** (an order writer recording no redemption at all, so coupon caps never see those orders) and **`P4-F135`** (a refused coupon still writing `order_coupon_details` and `user_coupons`, burning the shopper's allowance) are both driven, in BOTH writers and the register's required order — test first, then the change: `tests/Feature/Commerce/ApiCouponRedemptionRecordingTest` (8 cases over a data provider of **both** API order paths, including the premise case that each path really does create an order for the fixture basket) and `tests/Feature/Commerce/WebCheckoutCouponRedemptionTest` (7 cases on the web COD writer). The discriminating pairs are the ones the two findings name: *an accepted coupon records exactly one redemption* against *a refused coupon burns no allowance*, plus *a coupon worth the whole basket records nothing if the discount was refused* — the shape where the recorder is most likely to fire on an amount nobody was charged. Both files also close the adjacent authorization question rather than leaving it for a later row: a posted coupon **id** cannot name another store's coupon, and a posted id does not steer the recorded row away from the coupon actually granted. The recorded discount is asserted to be **the server's figure, not the posted one**.
- **MEASURED 2026-12-01.** `ApiCouponRedemptionRecordingTest` + `WebCheckoutCouponRedemptionTest` + `CouponDiscountAuthorizationTest` + `Gap143ShippingTaxOrderTotalsTest`: **67 passed, 273 assertions**.
- **Next action:** Nothing on F061, F134 or F135. This row stays `PARTIALLY IMPLEMENTED` only for the money-semantics questions held one row over in `P04-P2-03` (`P4-F118`, `P4-F120`), which are owner decisions and not engineering. Do **not** re-drive F134/F135; the tests are named above and a second pass would re-measure a closed finding.

### `P04-P2-03` — Pricing semantics

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** P4-F118 'the fixed product discount arm does not do what the merchant form says' and P4-F120 'orders.coupon_price records the coupon's headline amount, not the discount given'.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md §P4-F118, §P4-F120; PHASE-04-EXECUTION-PLAN.md §7 closing paragraph`
- **Owner decisions:** No owner answer exists yet; recorded as pending in the plan §7 and register.
- **Expected behaviour:** Either the behaviour matches the merchant-facing form, or the owner decides the semantics explicitly.
- **Actual behaviour:** Recorded as owner decisions and not fixed, because 'each changes what a merchant's existing coupons do or what an existing money column means'. That is a genuine escalation of a money-semantics question and is stated as such in both documents.
- **Gap:** Two unresolved money-semantics questions that Phase 05 revenue reporting will read.
- **Responsible:** owner dependency
- **Next action:** Put F118 and F120 to the owner alongside the financial-policy package.

### `P04-P3-01` — P4-3 Order-write integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-3 acceptance: 'a store's shipping charge is decided by THAT store's plan, proved by a second tenant whose plan disagrees' (P4-F014, P4-F023, P4-F024).
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-3; §7 rows 7-8`
- **Expected behaviour:** Twelve order writers price shipping from the order's own store plan; ordersave's shipping-on arm includes the product subtotal.
- **Actual behaviour:** Fixed and falsified: 'reverting the plan read reddens the shipping-on test: a real 25.00 delivery charge is dropped'; 'with both defects restored the order total is 0.00 on a 100.00 basket'. tests/Feature/Commerce/OrderTotalUsesTheStoresOwnPlanTest.php was added in the phase.
- **Implementation:** commit 360b176a 'P4-3: the store's own plan decides its money, and the subtotal is in the total'
- **Evidence:** tests/Feature/Commerce/OrderTotalUsesTheStoresOwnPlanTest.php; PHASE-04-EXECUTION-PLAN.md §7
- **Responsible:** Phase 04 engineering
- **Next action:** None.

### `P04-P3-02` — P4-3 Order-write integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-3 acceptance: 'a forced child-table failure leaves no order row; a double submit creates one order' — plus the unscoped orders.customer_id write (P4-F025/P4-F026/P4-F018).
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-3`
- **Expected behaviour:** The Order row and its four child tables are one transaction; a repeated checkout POST writes one order and takes stock once; a store may not be billed another store's customer.
- **Actual behaviour:** Fixed, with five follow-on defects found inside the fix itself (P4-F130 rollback of a caller's transaction, P4-F131 $order->exists after rollback, P4-F136 cart ids that are a loop index on the guest branch, P4-F137 payment arms ending in exit/die stranding the claim, P4-F139/F140). Tests added: StorefrontOrderWriteAtomicityTest (6 cases), WebCheckoutIntakeIdempotencyTest. Falsifications are listed per-row in the final report §2.
- **Implementation:** commits a49a8bc4, 6a28a818; app/Http/Controllers/OrderController.php::store, app/Http/Controllers/Api/ApiController.php order writers
- **Evidence:** tests/Feature/Commerce/StorefrontOrderWriteAtomicityTest.php, tests/Feature/Commerce/WebCheckoutIntakeIdempotencyTest.php, tests/Feature/Commerce/ApiOrderWriterStockCompensationTest.php (extended); PHASE-04-FINAL-REPORT.md §2
- **Gap:** The final report's own caveat applies: 'any unreviewed fix in these files should be treated as provisional', and register-recorded P4-F138 (cart_id means a row id on one branch and a loop index on the other) is still open as a storefront contract issue.
- **Responsible:** Phase 04 engineering
- **Next action:** Resolve P4-F138's contract question before any further change to the cart remove/quantity endpoints.

### `P04-P4-01` — P4-4 Stock integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-4 acceptance: 'for each cancel and return door, a test asserting the stock delta, including the idempotency marker — one restock, never two, and never zero' (P4-F034, P4-F056, P4-F104, P4-F105), preserving OrderReplacement's deliberate non-restock.
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-4`
- **Expected behaviour:** Every merchant-side, API, driver and webhook cancel/return door accounts for the goods exactly once.
- **Actual behaviour:** Closed per the register's 'P4-4 — stock integrity across every cancel and return door (CLOSED)' section, which also records corrections to the findings (both return arms write return_status = 1, not 2) and a fifth defect found in the fix by its own tests. Tests added: MerchantCancelRestockTest (19 cases), DeliverySyriaReturnRestockTest, ApiOrderStatusTransitionTest; three more cancel doors added later by the ledger inventory (commit 4f804baf).
- **Implementation:** commits 227425d7, 4f804baf; app/Models/Order.php restock arms, app/Services/ProductStockService.php
- **Evidence:** tests/Feature/Commerce/MerchantCancelRestockTest.php (19 cases), tests/Feature/Commerce/DeliverySyriaReturnRestockTest.php, tests/Feature/Commerce/ApiOrderStatusTransitionTest.php, pre-existing OrderCancelRestockTest
- **Responsible:** Phase 04 engineering
- **Next action:** None.

### `P04-P4-02` — Multi-warehouse inventory

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** **CORRECTED 2026-11-27 — THIS ROW CITED A DERIVED SUMMARY AND CALLED THE PLAN SILENT. THE PLAN WAS NOT SILENT.** `MASTER-PRODUCT-PLAN-v1.0-BASE.md` §**04-B — المخزون والمستودعات** carries ten bullets under «القرارات: INV-001 إلى INV-010», three of which are this requirement's subject, verbatim: «مستودع افتراضي واحد مع إمكانية تعدد المستودعات» (`INV-001` — one default warehouse, with multi-warehouse capability), «اختيار مستودع التنفيذ تلقائياً مع تعديل مصرح به» (`INV-007` — automatic fulfilment-warehouse selection with an authorised override), «توزيع التنفيذ على عدة مستودعات وشحنات جزئية» (`INV-008` — split fulfilment across warehouses, and partial shipments). §04-D repeats the pair: «شحنات جزئية ومستودعات متعددة». Bounded by `INV-002`, `INV-009`, `INV-010`/`EX-004`, `EX-002`, and `ARCH-002` «عدم تكرار محركات المنتجات والمخزون والطلبات والتسعير».
- **Source:** `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md §04-B` (identical in `-WITH-AMENDMENTS.md`) and `DECISION-ID-REGISTER.md`'s `INV-001`, `INV-007`, `INV-008`. **The previous Source line cited `CLAUDE.md §4`, a DERIVED summary**, which is how the row came to describe its own requirement as absent from the plan. A derived summary is never the source when the plan itself is in the repository.
- **Owner decisions:** `INV-008` (split fulfilment and partial shipments — needs a `shipments` entity, absent under every spelling across all 285 migrations, and changes what `orders.delivered_status` means, which is open question `H4`); `INV-003` (stocktakes and adjustments — they move `products.product_stock` itself); `INV-002`'s reserved/available split (a reservation changes **when** stock becomes unbuyable, i.e. oversell behaviour); and whether a return goes back to the warehouse it was sourced from. **The previous line read "None. Do not read the plan's silence as approval" — the warning was right and its premise was wrong.**
- **Expected behaviour:** Stock held and decremented per warehouse/location, with fulfilment choosing a source.
- **Actual behaviour:** **THE ENGINE WAS BUILT 2026-11-27; `INV-001`'S MERCHANT DOOR LANDED 2026-11-29 AND THE SENTENCE THAT FOLLOWED THIS ONE ("THE MERCHANT UI IS NOT") IS SUPERSEDED — see the Gap line for what is still doorless.** The absence was re-measured first and held: `warehouse`, `location`, `branch`, `bin`, `depot`, `outlet`, `rack`, `shelf`, `مخزن`, `مستودع`, `فرع` across `app/`, `database/migrations/`, `routes/`, `resources/`, `config/`, `tests/` **and all 70 vendored modules** — the 8 `warehouse` hits in module PHP are **six prose docblocks and two Tabler icon names**, and the only location-shaped tables among all **285** migrations are `store_locators` (one address per store, no product or stock column), `shipping_zones` (a *destination*) and `stock_movements`. So `ARCH-002` was never in conflict with a module — it was in conflict with `products.product_stock`, and that drove the design. **Built:** `warehouses` + `product_warehouse_stock` (additive, documented no-op `down()`), `App\Services\WarehouseInventory`, `App\Support\Commerce\WarehouseSelector` (`INV-007`), and **116 lines added to `ProductStockService` with 0 removed and 0 changed**, so all five decrement sites inherit it. **The invariant is `Σ(breakdown) === products.product_stock`, because the default warehouse's figure is DERIVED rather than stored** — a stored default could disagree with `product_stock`, and then something would have to reconcile them; nothing reconciles anything here. Consequences, each pinned rather than implied: no backfill, no column's meaning changed, no total's value changed, oversell behaviour untouched (the conditional `UPDATE` is still the only sale gate), and all six restore doors unchanged because a restore raises `product_stock` and the remainder rises with it. **THE DOOR (2026-11-29).** `WarehouseController` plus seven routes in `routes/web.php`'s `['auth','xss','setlocate','verified']` group and three Blade screens (`resources/views/warehouses/{index,edit,stock}.blade.php`): a merchant lists, creates, edits, removes and deactivates their own warehouses, sees `breakdownFor()`'s per-warehouse figures for each of their products, and sets one. **Every mutation is a call to `WarehouseInventory`** — no second engine, no Eloquent model for either table (so `ClaudeMdCachableModelClaimTest`'s census of `app/Models/` is untouched) and **no write to `products.product_stock` on any path**, which is what keeps the oversell predicate and the `Σ(breakdown) === product_stock` invariant exactly as the engine left them. Authorization is `Manage Products` — a name `Utility::addNewData()` really seeds, asserted as a premise — asked operator-first, then the tenant owner, then `MerchantPermissions::allows($user, …, $storeId)` rather than store-blind `isAbleTo()`; the store comes from `OperatorStoreSelection::reportStoreId()` and from no request key. The screen renders a stated notice rather than an empty list where the migration has not been run, which is production.
- **Gap:** **`INV-001`'S DOOR IS CLOSED (2026-11-29) AND THE PREVIOUS GAP LINE'S FIRST CLAUSE — *"a merchant cannot create a warehouse through the product"* — IS NO LONGER TRUE.** What remains, each for its own reason: (a) **`INV-007`'s override still has no door.** The selector and its three refusals are implemented and tested at the service boundary, but the picking surface `ORD-008` asks for does not exist, so nothing offers a merchant the choice of source for a specific order — the warehouse screens are bookkeeping about where units are, never a fulfilment control. (b) **No API handler or Flutter contract surface is touched**, deliberately: the shipped admin app calls `api/admin/*` and adding a warehouse surface there is a contract change, which CLAUDE.md §2 reserves. (c) **Variant-level allocation is not on the breakdown screen.** `WarehouseInventory` takes a `variant_id` and the screen passes `NO_VARIANT`; a variant product's row says so in words rather than showing a figure that would be the product's own. (d) `INV-008`, `INV-003` and `INV-002`'s reservation split are owner decisions, listed above. **Status stays PARTIALLY IMPLEMENTED on (a)–(d)**, so no per-phase verified figure moves.
- **Implementation (the door):** `app/Http/Controllers/WarehouseController.php`; `routes/web.php` (seven routes, `warehouses.*`); `resources/views/warehouses/{index,edit,stock}.blade.php`; `app/Listeners/CompanyMenuListener.php` (the sidebar entry, same permission as Product); `resources/lang/{en,ar}.json` (54 strings each).
- **Evidence (the door only; the engine's own evidence is in the Actual-behaviour line above):** `tests/Feature/Commerce/WarehouseScreenTest.php` (25 cases — four principals on the door, create/edit/delete/deactivate, a cross-tenant attempt on every route, the handler called DIRECTLY because a handler-level check behind an `abort()`ing middleware is invisible over HTTP, the breakdown's two figures read off the rendered markup, and each allocation refusal keyed on its own reason); `tests/Feature/Commerce/WarehouseScreensRenderBilinguallyTest.php` (7 cases — all three screens in Arabic RTL and English LTR, plus the not-installed state driven by dropping both tables); `tests/Unit/Commerce/WarehouseStringsAreTranslatedTest.php` (54 strings, both language files, and no Arabic entry that is the English copied); `tests/Support/bin/mutate-p04-p4-02-warehouse-ui.py` (21 mutations, 19 caught; the two survivors are a declared masked pair whose load-bearing-ness mutations 06 and 07 measure).
- **Responsible:** owner dependency (scope), then a future phase
- **Next action:** Ask the owner whether multi-warehouse stock was EX-* excluded or is still required; it cannot be settled from this repository because the Decision Register and its exclusions were never committed. Engineering's own next slice is `INV-007`'s picking door, which needs `ORD-008`'s surface first.

### `P04-P4-03` — Order lifecycle / fulfilment states

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P4-F033 'Order::order_status_change() has no from-state rules; the order board offers a forward move on a Cancelled or Returned card'; P4-F042 (webhook has no transition rules); P4-F043 'ordersave writes delivered_status from request input — an order can be born Delivered, bypassing the fulfilment gate on refunds and returns'; P4-F036 (a shopper can set their own order to delivered).
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md, medium-severity table`
- **Expected behaviour:** Order status moves obey a state machine; an order cannot be born Delivered; a shopper cannot deliver their own order.
- **Actual behaviour:** **RE-MEASURED 2026-11-25; the entry here was written before the state machine existed and is superseded.** The machine now exists as `App\Support\Orders\FulfilmentStateMachine` (one `PERMITTED` matrix, one refusal message set) and `Order::refuseIllegalTransition()` routes the SHARED WRITER through it, so the first clause of the old gap -- "no state machine on the shared writer" -- is closed. Of the doors that assign `orders.delivered_status` WITHOUT going through that writer: **`Api\DeliverySyriaOrderController::updateStatus` is closed** (20 of its 56 reachable transitions were accepted before and now answer 409 with the machine's own message), and **`Api\DashboardController::updateStatus` is NOT**, which is the remaining door. **P4-F033's UI half is closed:** the board and the order detail page offered 15 moves the server refuses -- a Cancelled or Returned card kept all four forward moves, because the card dropped a move by comparing TRANSLATED LABELS instead of asking the machine, and the detail page's `cancel` control was gated on a hand-written integer list (`0,4,5,7,8`) while the machine permits cancel out of Pending alone. Both surfaces now intersect their own affordances with `FulfilmentStateMachine::permits()`: 15 refused controls removed, 0 permitted controls lost or added. **F043 (an order can be born Delivered) and F036 (a shopper can deliver their own order) remain untouched** -- nothing routes order CREATION through the machine. **SUPERSEDED 2026-11-26, and the two sentences before this one are now FALSE: re-measured by driving the routes, `Api\DashboardController::updateStatus` IS closed, F043 IS closed and F036 IS closed.** The Gap line below carries the measurement and names what replaced them; this paragraph is kept because the doc's practice is to supersede in place rather than overwrite, and because the dates matter -- the 2026-11-25 text was written the day before the three closures landed.
- **Implementation:** `app/Support/Orders/FulfilmentStateMachine.php`; `app/Models/Order.php::refuseIllegalTransition`; `app/Http/Controllers/Api/DeliverySyriaOrderController.php`; `resources/views/order/kanban.blade.php`, `order/partials/kanban-card.blade.php`, `order/view.blade.php`
- **Evidence:** `tests/Unit/Commerce/FulfilmentStateMachineTest.php`; `tests/Feature/Commerce/OrderFulfilmentStateMachineTest.php`; `tests/Feature/Security/DeliverySyriaOrderTransitionTest.php` (14 cases, including a census of all 56 reachable transitions and a two-push composition case); `tests/Feature/Merchant/OrderBoardOffersOnlyPermittedMovesTest.php` (17 cases over RENDERED output, one of which POSTs every offered option to the real route); the older `ApiOrderStatusTransitionTest.php` and `OrderStatusEchoCompatibilityTest.php` still cover the Flutter door only; `tests/Feature/Security/AdminApiPiiAndCatalogueRouteGateTest.php` §5 (12 methods, 30 cases) is what pins `Api\DashboardController::updateStatus` closed, which the Gap line below had not read; `tests/Unit/Commerce/Gap135OrderBirthStateTest.php` and `tests/Unit/Commerce/Gap135ShopperStatusVocabularyTest.php` plus `tests/Feature/Security/Gap135ShopperFulfilmentTransitionTest.php` cover the birth and shopper clauses; **`tests/Feature/Security/OrderStatusWordIsNotABooleanTest.php`** (28 cases) is the loose-`==` defect, driving all three token classes -- the assigned `DeliveryBoy`, a `User` as owner and again as staff, and a `Customer` -- plus the merchant web session, and asserting `orders.delivered_status`, `orders.cancel_date` and `products.product_stock` rather than a status code
- **Gap:** **ALL THREE CLAUSES OF THE PREVIOUS GAP LINE WERE STALE AND ARE RE-MEASURED HERE (2026-11-26).** The line read: *"`Api\DashboardController::updateStatus` does not consult the machine and translates an integer the same way, so it carries the same two-push bypass an independent review found in the Delivery Syria door. An order can still be born Delivered. A shopper can still deliver their own order."* Each was driven: (a) that door **does** consult the machine -- it composes `refusalForLeaving($order->delivered_status) ?? refusalFor(...)` (`DashboardController.php:882-886`) and `AdminApiPiiAndCatalogueRouteGateTest` §5 pins it with 12 methods / 30 green cases, ten of which are the two-push `settled -> 0 -> X` composition the line names; (b) BIRTH is closed -- `FulfilmentStateMachine::refusalForBirth()` / `BIRTH_PERMITTED` name the rule, `GAP-258` removed the only request-driven writer, and `Gap135OrderBirthStateTest` asks the machine about every creation site in `app/`; (c) the SHOPPER clause is closed -- `refusalForShopper()` is asked at `Api\ApiController::order_status_change:8635`, with `Gap135ShopperFulfilmentTransitionTest` driving a customer, a merchant, a driver and the operator. **WHAT IS ACTUALLY OPEN on this row is three other things, and one of them was a live money-and-goods defect that the stale line's prescription would not have touched.** **CLOSED 2026-11-26 in this change:** the shared writer's branch chain compared LOOSELY (`$order_status == 'cancel'`) while `FulfilmentStateMachine::governs()` compares STRICTLY, and under PHP 8 `true == 'cancel'` is TRUE -- so `{"delivered": true}` ran the CANCEL arm on a value no transition rule had governed, stamping `cancel_date`, moving `delivered_status` 0 -> 2 and reversing the merchant's entitlement, while every caller's restock gate (`(string) $x === 'cancel'` -> `'1'`) left the goods OFF THE SHELF. Reachable over `POST api/admin/status-change` by the ASSIGNED DRIVER (a third party to the merchant, admitted by `OrderStateChangeAuthorization` with no permission at all), by the store owner, and by tenant staff holding `Manage Order`; and over the merchant web door on a JSON body, where CSRF bounds it to the merchant's own session. **It is not an authorization hole:** all three of those principals may legitimately change an order's status. What no rule governed is the STATE they could produce -- money reversed, goods lost -- which is why the fix belongs in the writer and not in a gate. TWO of nine non-string shapes behave this way, and the second is why the fix is `is_string()` rather than a `(string)` cast: an object with `__toString()` returning `'cancel'` is matched by the writer's `==` and not by the machine's `in_array(..., true)` either, and a cast would have produced the literal `'cancel'` and kept that shape open (as well as being a fatal on the array shape). It cannot arrive from a request body, since JSON yields no objects, but the writer is a public static method the whole application and every vendored module can call, so it is latent rather than absent. `false`, `1`, `0`, `null`, `''`, an array and a float were all already refused, because PHP 8 compares `1 == 'cancel'` as strings. Fixed in ONE place, on the machine (`FulfilmentStateMachine::wordOf()`), asked once at the top of `Order::order_status_change()` before `refuseIllegalTransition()`, so all five sharers of that writer inherit it -- the vendored `LotteryPrizes` door included, which passes `$request->delivered` raw and cannot be given a fix of its own. **STILL OPEN, both owner questions and neither engineering's to take:** `GAP-255` / `OWNER-DECISION-PACKAGE.md` H4 (`6 (SHIPPED) -> 0 (PENDING) -> 2 (CANCELLED)` lands at both integer doors, crediting stock for goods in transit, because hop 1 is permitted and `PERMITTED[PENDING]` holds `cancel`); and the assigned DRIVER being able to declare goods returned out of SHIPPED, which the shopper narrowing's own justification applies to equally.
- **Responsible:** Phase 04 engineering
- **Next action:** Nothing engineering may take. `refusalForTranslatedTarget()` named in the previous next-action **does not exist** and never did -- the Delivery Syria door composes `refusalForLeaving() ?? refusalFor()`, and the Dashboard door already does the same. The two remaining clauses are owner decisions: H4 for `GAP-255`, and a scope view on whether a courier may declare goods returned. Do not re-open the three closed clauses; each has a named test and re-fixing a closed door is how a second definition of a rule gets written.

### `P04-P5-01` — P4-5 Payment and callback integrity census

**Status: VERIFIED COMPLETE**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `VERIFIED COMPLETE`, and the register was right.** The two canonical documents disagreed for
> seven requirement ids and NOTHING CROSS-CHECKED THEM, so the disagreement was invisible;
> all seven leaned the same way, with this document understating what had been delivered.
> That is the safe direction and still wrong, because §4.1 forbids a figure that is not the
> exact one. Checked against the code and the commit before this line was changed, not
> taken from the register.
>
> THE TABLE THIS SECTION SAYS WAS NEVER PRODUCED NOW EXISTS: `docs/development/phase-4/PHASE-04-P5-01-GATEWAY-CLASSIFICATION.md`, built from the code rather than from the register's estimate -- and the estimate was wrong in BOTH directions. Not '~45 payment types' but **57 payment-type identifiers, 50 gateway ids naming 48 distinct providers, and 7 that are not gateways at all**. The externally-blocked column the requirement asks for is present, and a sixth term NO GATEWAY (7) was added so that cash in a courier's hand is not counted as an unverified gateway capture. The census also found a live defect, carried as GAP-263 / owner decision I15 -- **decided and closed on 2026-11-30** ("Add telegram to the carve-out"), so Telegram relay orders are born `Paid` like WhatsApp ones.
>
> Evidence: `GAP-136` in `MASTER-PLAN-GAP-REGISTER.md`, commit `ea7e842c`. The original wording of this
> section is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** P4-5 acceptance, verbatim: 'the ~30 gateway controllers as a table: which verify server-side, which check amount, which have replay guards, which are covered by existing Gateway* tests ... every gateway classified; none marked verified without evidence; gateways needing external credentials marked EXTERNALLY BLOCKED'.
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-5`
- **Expected behaviour:** A per-gateway classification table, published, with an explicit externally-blocked column.
- **Actual behaviour:** The table was never produced. No census document exists under docs/ for Phase 04; the register's P4-5 sections cover only specific defects (F044, F096, F141, F142, F143, F144). The nearest standing artefacts are TEXT censuses in tests that predate the phase (PendingPaymentGatewayCensusTest, whose own docblock says 'This is a TEXT census. It proves a handler carries the construct, not that the construct is reached'; GatewayReplayGuardCensusTest) and the Phase 01 docs/security/P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md.
- **Gap:** The gateway classification table — the one artefact that would let a reader see which of ~45 payment types are verified and which are not.
- **Responsible:** Phase 04 engineering
- **Next action:** Produce the table from the code, marking credential-dependent gateways EXTERNALLY BLOCKED rather than untested.

### `P04-P5-02` — Real payment verification and provider dependencies

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Real server-side payment verification: an order may be recorded Paid only on provider-confirmed capture, with the captured amount reconciled against the order.
- **Source:** `Owner decision preserved verbatim in app/Services/PaymentVerificationService.php:50-60 — 'never Paid. Do not create a falsely paid order, and preserve a safe reconciliation path for customers who may have been charged'; plan §6 P4-5`
- **Owner decisions:** The no-unverified-Paid default is an approved owner decision and is implemented; it is a safe default, not a substitute for verification.
- **Expected behaviour:** Every gateway either verifies server-side or the order stays Pending; amount binding where a provider reports one.
- **Actual behaviour:** PARTIAL BY DESIGN AND MEASURED: PaymentVerificationService::ENFORCED_PAYMENT_TYPES holds exactly THREE types — paymera, nmi, khalti — for which the captured AMOUNT is reconciled. OFFLINE_PAYMENT_TYPES holds bank_transfer, whatsapp, pos, lottery product. Every other gateway (the register says ~45) falls through to STATUS_PENDING: no false Paid, but no verification either. findings/payments-core.md records the same for Tap: 'recordVerification() is never called' over the whole of getProductStatus. Phase 04 added no new enforced gateway.
- **Implementation:** app/Services/PaymentVerificationService.php
- **Evidence:** app/Services/PaymentVerificationService.php:65-144; tests/Feature/Commerce/UnverifiedGatewayStaysPendingTest.php, KhaltiAmountBindingTest.php, Paymera* tests (all pre-existing)
- **Gap:** ~42 payment types have no server-side capture verification. The final report states plainly: 'No journey was driven against a real gateway. Every gateway assertion is either a stored-state drive or a source-structural one.'
- **Responsible:** Phase 04 engineering + external provider credentials
- **Next action:** Classify each gateway (P04-P5-01) and name which need provider credentials; those are EXTERNALLY BLOCKED for verification, NOT verified.

### `P04-P5-03` — P4-5 Payment and callback integrity

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-F044 — 'Gateway cancel returns land on the generic storefront order writer: an order row and a stock decrement for a payment that never happened'.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md high table; §P4-F044`
- **Expected behaviour:** Pressing Cancel at the gateway writes no order, takes no stock, does not empty the cart and does not consume the return claim.
- **Actual behaviour:** Fixed (commit adcf3c37) and falsified ('removing the reader reddens both cancel cases'). Two further LIVE instances were then found behind the ratchet written to prevent them — P4-F141 (CoinGate) and P4-F142 (PayTR merchant_fail_url byte-identical to its success URL, Xendit failure_redirect_url); the report measures that the 'exhaustive' rewrite enumerated 10 of the file's 47 return-URL sites.
- **Implementation:** commits adcf3c37, d2579ffe, d5c4aef7
- **Evidence:** tests/Feature/Commerce/GatewayCancelReturnWritesNoOrderTest.php; PHASE-04-FINAL-REPORT.md §2 and §3
- **Gap:** The report's own warning stands: 'a ratchet that enumerates by name rather than by destination should be assumed incomplete until someone counts what it actually covers'. P4-F143 (Mollie finality) and P4-F144 (AamarPay blob-as-slug) are recorded, not fixed.
- **Responsible:** Phase 04 engineering
- **Next action:** Re-key the ratchet on destination, and close F143/F144.

### `P04-P5-04` — Payment callbacks — data egress

**Status: PARTIALLY IMPLEMENTED**

> **ADVANCED 2026-11-26.** The public-bin callback destination is gone from all five sites —
> the two first-party ones under P4-F046 and the three VENDORED ones host-side, with
> `packages/workdo/` unedited, so the literals are unreachable rather than removed. An
> independent review found the first implementation left ONE rail open on a one-character class
> (`LotteryPaymentService` spells the switch arm `benefit`, lower case, alone among the three),
> reachable by an unauthenticated public POST; fixed narrowly, because the wider fix would have
> enabled a payment branch that currently errors. **The other half of this row — Benefit capture
> verification, `P5-FIN-6` — is NOT started**, and a tripwire test holds that absence so it
> cannot be forgotten. Evidence: the `GAP-138` register row and
> `docs/development/phase-4/PHASE-04-GAP-138-MODULE-BENEFIT-CALLBACK.md`. The original wording
> of this section is kept below unchanged.

- **Requirement (original wording / faithful reference):** P4-F046 — 'Storefront Benefit/Tap charge sets its server-to-server callback to a hardcoded public webhook.site bin, and the storefront return performs no capture verification for benefit at all'. Owner principle 6: 'Payment callbacks require trusted destinations and server-side verification'.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md high table; PHASE-04-FINAL-REPORT.md §4; docs/finance/P4-FINANCIAL-POLICY-DECISION-PACKAGE.md §1 principle 6`
- **Owner decisions:** Escalated, unanswered. Listed in PHASE-04-FINAL-REPORT.md §4 as one of the six questions that are 'the owner's, not engineering's'.
- **Expected behaviour:** No first-party payment callback points at a public bin; Benefit returns verify the capture server-side.
- **Actual behaviour:** STILL OPEN IN FIRST-PARTY CODE — I read the live lines: app/Services/PaymentService.php:1817 and app/Http/Controllers/BenefitPaymentController.php:129 both still set `"post" => ["url" => "https://webhook.site/fd8b0712-..."]`. Three further copies are in vendored modules (Campaigns, Donation, LotteryPrizes) which must not be edited. Only the DEAD webhook_backup() path was removed and ratcheted by GatewayCallbackDestinationTest. No Benefit capture verification exists.
- **Implementation:** partial: dead webhook_backup() removed
- **Evidence:** tests/Feature/Commerce/GatewayCallbackDestinationTest.php covers the removed dead path only
- **Gap:** A live payment callback still points at a public bin; Benefit capture is unverified.
- **Responsible:** owner dependency for the destination; engineering for the removal and the capture check
- **Next action:** Remove the first-party egress and add Benefit capture verification (task P5-FIN-6, pending); the destination choice is the open P1-SEC-55 escalation.

### `P04-P6-01` — P4-6 Refunds, returns, cancellations

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-F082 — 'Returning a second distinct line re-subtracts the first line's value from the already-reduced order total, driving final_price negative'.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md high table; §P4-F082`
- **Expected behaviour:** A second return subtracts only its own line; a 147.50 order owing 17.50 lands at 17.50, not −72.50.
- **Actual behaviour:** Fixed (commit 9ca8019a) and falsified: 'reverting one line reddens 3 of 4'.
- **Implementation:** commit 9ca8019a
- **Evidence:** tests/Feature/Commerce/SecondReturnTotalTest.php
- **Responsible:** Phase 04 engineering
- **Next action:** None.

### `P04-P6-02` — Full refunds

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-F127 (full-refund half) — 'a fully refunded order keeps payment_status = Paid, keeps its store_order_financials row at paid and keeps the merchant's wallet credit'. Owner principle 4: 'Refunds and wallet reversals are separate, auditable, idempotent events'.
- **Source:** `docs/development/phase-4/PHASE-04-FINAL-REPORT.md §4; docs/finance/P4-FINANCIAL-POLICY-DECISION-PACKAGE.md §1`
- **Owner decisions:** Owner Option A for F124 governs the mechanism and is quoted verbatim in app/Services/OrderEntitlementReversal.php.
- **Expected behaviour:** A COMPLETED refund reverses the merchant's entitlement, idempotently, without rewriting the customer's payment history.
- **Actual behaviour:** IMPLEMENTED IN THE CURRENT TREE (post-Phase-04, on the Phase 05 branch). app/Http/Controllers/OrderRefundController.php:1238 calls OrderEntitlementReversal::reverse($order, REASON_REFUNDED, 'refund settled') inside the refund transaction, gated on $targetStatus === STATE_REFUNDED; app/Services/OrderEntitlementReversal.php moves store_order_financials.payment_status to 'refunded' under lockForUpdate(), leaves orders.payment_status untouched and preserves paid_amount/paid_at.
- **Implementation:** app/Services/OrderEntitlementReversal.php, app/Http/Controllers/OrderRefundController.php:1238 (commits be0c6ea9, 621d60ae)
- **Evidence:** tests/Feature/Commerce/RefundEntitlementReversalTest.php (11 cases); tests/Feature/Commerce/CancellationLedgerSemanticsTest.php (17 cases) for the shared engine
- **Gap:** Reachable only for OFFLINE payment types — see P04-P6-05.
- **Responsible:** Phase 05 branch (P5-FIN-3), closing a Phase 04 finding
- **Next action:** None for this half.

### `P04-P6-03` — Partial refunds

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Partial refunds, with proportional financial handling. Owner instruction, verbatim: 'For partial refunds, implement proportional financial handling only if actual partial amounts can be safely reconciled and made idempotent. If the existing ledger cannot safely represent a partial refund, leave the financial mutation blocked and document the missing capability rather than approximating it.'
- **Source:** `docs/finance/P4-F127-PARTIAL-REFUND-CAPABILITY.md (owner instruction quoted verbatim at the head)`
- **Owner decisions:** YES — the verbatim owner instruction above authorises leaving the mutation blocked with documentation. This is the one row in this matrix where OWNER-APPROVED DEFERRED is supported by a cited owner decision rather than an engineering report.
- **Expected behaviour:** Either proportional, reconcilable, idempotent partial refunds — or a documented determination that the ledger cannot represent one, with the mutation left blocked.
- **Actual behaviour:** The determination was made and documented: five measured structural blockers (refund_amount written by assignment not accumulation; at most one order_refunds row per order with no unique constraint; per-line detail is untyped display text in a VARCHAR(255) blob; no currency on refund_amount; FLOAT money columns). The financial mutation is left blocked; OrderRefundController's reversal explicitly does not scale with a partial amount and says so in-source.
- **Implementation:** deliberately none
- **Evidence:** docs/finance/P4-F127-PARTIAL-REFUND-CAPABILITY.md §1-§3; the in-source statement at app/Http/Controllers/OrderRefundController.php (PARTIAL REFUNDS ARE NOT TOUCHED)
- **Gap:** The CAPABILITY is still missing: a merchant cannot issue a reconcilable partial refund. The deferral covers the financial mutation only — it does not make the product gap disappear.
- **Responsible:** owner dependency (whether to build the capability)
- **Next action:** If partial refunds are required product behaviour, the five blockers are a schema and workflow work package, not a patch.

### `P04-P6-04` — Refund correctness and idempotency

**Status: PARTIALLY IMPLEMENTED**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `PARTIALLY IMPLEMENTED`, and the register was right.** Found by
> `GapRegisterAndTraceabilityAgreeTest`, the cross-document gate added the same day: the
> first seven disagreements were found by hand, and running the gate immediately produced
> five more, of which this is one. Checked against the code and the commit before this
> line was changed.
>
> The double stock credit across the refund/return/cancel doors is CLOSED, and it reproduced before it was fixed. The refund door is now inside the stock-restore protocol. The row's other three items -- unenforced refund policy, actor attribution, the operator locked out of the refund list -- remain open, which is why this is PARTIALLY and not VERIFIED.
>
> Evidence: `GAP-140` in `MASTER-PLAN-GAP-REGISTER.md`, commit `ef805b8a`. The original wording of this section
> is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** P4-6 acceptance: 'negative tests for authorization, ownership, transitions, amount limits and duplicates'. Register rows P4-F083 (refund restock ignores Order::LINE_STOCK_RESTORED so a line is credited twice), P4-F084 (Accept → RefundStock → Cancel double-counts), P4-F086 (the three OrderRefundSetting toggles are never read server-side), P4-F087 (four state-changing mutators record no actor), P4-F089 (operator locked out of GET /refund-request).
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-6; PHASE-04-FINDINGS-REGISTER.md medium/low tables`
- **Expected behaviour:** Refund stock credit is idempotent across doors, policy toggles are enforced server-side, every mutation records an actor.
- **Actual behaviour:** Only P4-F082 was fixed under P4-6. F083, F084, F086, F087 and F089 carry no fix, no test and no owner decision in the register or the final report. The partial-refund determination independently records that the refund door 'is outside the per-line marker protocol the other three stock doors share' and that RefundAmonut 'is replayable without limit' for online payment types.
- **Gap:** Double stock credit across the refund/return/cancel doors; unenforced refund policy; no actor attribution; operator locked out of the refund list.
- **Responsible:** Phase 04 engineering
- **2026-12-01 — THE NEXT ACTION BELOW IS DISCHARGED, AND IT HAD BEEN DISCHARGED FOR DAYS WITHOUT THIS ROW SAYING SO.** It read *"Bring the refund door into the LINE_STOCK_RESTORED protocol and add the five negative tests the acceptance clause names."* Both halves are done, and a workstream was sent to do them again on the strength of this line — which is `GAP-305`'s shape exactly (a `Gap`/`Next action` line contradicting a dated entry three bullets above it), so the discharge is recorded here rather than left to be rediscovered a third time. **(a) The protocol.** The refund door participates through `OrderRefundController::markRefundedLinesRestored()`, which stamps `Order::LINE_STOCK_RESTORED` on the stored `product_json` lines a restock has left with nothing outstanding, and consults `Order::lineStockAlreadyRestored()` before crediting — the same two calls `RestoresCancelledOrderStock::markCancelledLinesRestored()` and `OrderController`'s return arm make. It is the shared marker, not a parallel mechanism. **(b) The five.** `RefundStockCrossDoorTest` carries them under their own banner quoting `PHASE-04-EXECUTION-PLAN.md §6 P4-6` verbatim, and deliberately asks each one **at the new seam** — with a cross-door credit already on the line — so that no refusal can be satisfied by a journey that was never going to credit anything: `test_negative_authorization_a_user_without_the_permission_cannot_credit_stock` (403, stock unmoved, **and no marker stamped**), `test_negative_ownership_another_stores_refund_cannot_credit_this_stores_stock` (**four fixtures**, because the wholly-foreign one is refused by three independent predicates and reported "caught" for a control it never exercised — mutation M15), `test_negative_transitions_a_processing_refund_cannot_credit_stock` (422), `test_negative_amount_limits_an_already_credited_line_allows_no_further_units` (a record claiming 500 units credits 0, asserted **behind a 200 premise** so the clamp is what refuses and not the door), and `test_negative_duplicates_one_line_is_credited_once_whichever_door_ran_first` (**both orderings in one case**, since a guard that closes only the order it was written for is the defect this row records). **MEASURED 2026-12-01, not read:** `RefundStockCrossDoorTest` + `RefundPolicyEnforcementTest` + `OrderRefundAuthorizationTest` = **70 passed, 1,808 assertions**. **(c) The row's other three items are also closed with tests**, which this row's 2026-11-26 note still lists as open: `P4-F086` the three `OrderRefundSetting` toggles (`RefundPolicyEnforcementTest`, including the honest negative that the shipping-deduction toggle **is read by no PHP in the application** and the separate case that it nonetheless reaches the order total), `P4-F087` actor attribution on all four mutators (accept, reject, restock, pay out, plus an operator actor and the discriminating *"a refused mutation records no actor row"*), and `P4-F089` the operator's access to `GET /refund-request` (operator admitted, unpermissioned staff still refused, permitted merchant admitted — all three, because a gate that admits the operator by refusing nobody is the regression this family has already produced).
- **WHAT KEEPS THIS ROW `PARTIALLY IMPLEMENTED`, STATED SO NOBODY PROMOTES IT ON THE PARAGRAPH ABOVE.** Three things, none of them the acceptance clause. (1) **No refund money ever leaves this server** — `P04-P6-05`, a separate row and an owner dependency, not reachable from here. (2) **`GAP-261`'s measured residual:** `orders.final_price` can still end NEGATIVE when the order's stored `coupon_price` exceeds what the detail row's `coupon_discount_number` takes off the returned total, which the chosen clamp does not floor because that total is positive; it is the recorded-versus-configured coupon disagreement `P4-F134`/`P4-F135` leave open. (3) **`GAP-317`** settles that `orders.final_price` stays nullable as a decision, and the deciding production query is not runnable in this container. The refund cap, tax and currency arithmetic in `RefundIntegrityService` is in flight in a separate workstream as of 2026-12-01 and is not claimed here.
- **Next action:** Promote this row only on `P04-P6-05` and on `GAP-261`'s negative-total residual — the acceptance clause itself is satisfied and re-driving it adds nothing. Do **not** re-derive the five negative tests; they exist, they are named above, and `RefundStockCrossDoorTest`'s own banner quotes the clause they answer.

### `P04-P6-05` — Refunds — money actually returned

**Status: NOT IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Full refunds must return the customer's money, not merely record a status.
- **Source:** `Derived from P4-6 and from the owner principle 'Refunds and wallet reversals are separate, auditable, idempotent events' (docs/finance/P4-FINANCIAL-POLICY-DECISION-PACKAGE.md §1 principle 4)`
- **Owner decisions:** None. The absence is documented, which is not the same as approved.
- **Expected behaviour:** An approved refund on a gateway-paid order issues a provider refund and records the provider's confirmation.
- **Actual behaviour:** NO REFUND EVER LEAVES THIS SERVER. Recorded in-source at app/Http/Controllers/OrderRefundController.php:1206-1210: 'hasGatewayRefundDriver() is a hardcoded return false for every type and the two gateway refund HTTP clients in this tree have zero callers. No refund request has ever left this server.' Consequently resolveRefundStatus() returns STATE_REFUNDED only for an OFFLINE payment type; every online gateway resolves to 'Accept' — approved, not settled — and the merchant-facing message now says so ('No gateway refund was issued, so the money has not been returned yet').
- **Implementation:** none — the capability does not exist
- **Evidence:** the honest merchant message and the in-source statement are the evidence that the gap is known, not that it is closed
- **Gap:** The entire gateway-refund execution path. Phase 02's E13 row records the same blocker ('no gateway refund driver exists, so D-15 condition 6 refuses every collected payment').
- **Responsible:** owner dependency, then engineering + provider credentials
- **Next action:** Decide whether gateway refunds are in scope; building them needs provider credentials, so VERIFICATION would be externally blocked even once built.

### `P04-P7-01` — P4-7 Authorization on the commerce API

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P4-7 acceptance: 'operator-first checks that fail against the defect' for P4-F037, P4-F107 'and the permission rows'.
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-7`
- **Owner decisions:** The plan flagged that F107-style gating 'may refuse a live merchant, so it is an owner decision'. In practice the known-outcome gate caught exactly that (a gate refusing the store owner) and it was corrected in code — no owner decision was taken or needed for the three gated routes.
- **Expected behaviour:** Every order-mutating and money- or PII-bearing admin API route carries a permission check with the operator tested first.
- **Actual behaviour:** THREE ROUTES WERE GATED, THE REST WERE NOT. Measured by mapping every MerchantPermissions::allowsAny() call to its method in app/Http/Controllers/Api/DashboardController.php: gates exist on DeleteOrder (:3562), callerMayChangeOrderState (:5048, serving status-change and order-cancel), createOrderViaApi (:6852), addCustomer (:9121), DeleteVariant (:2627) — 17 isAbleTo mentions in a ~10k-line file, most of them in comments. I read ViewOrder (:2796) and assignOrder (:10023) in full: both resolveOwnedStore() for tenancy and NEITHER has any permission check. **[SUPERSEDED — both are gated as of 2026-11-25, and both LINE CITATIONS ARE NOW STALE: `ViewOrder` is at `:3411` and `assignOrder` at `:12304`, the file having grown to 12,493 lines. The ~2,500 lines of drift is independent corroboration that this reading is old, and is exactly why `GAP-304` makes method-named citation the convention. Read the dated entries below, not this paragraph.]** The register's other permission rows — P4-F106 (vieworder), P4-F108 (assignOrders), P4-F109 (DeliveryBoyApiController), P4-F110 (order notes), P4-F111 (cost_price in product search), P4-F112 (searchdata dumps Order rows), P4-F113 (customerlist/destroyCustomer), P4-F065 (coupon writes), P4-F075 (six tax/shipping writers) — are all still open.
- **Implementation:** commits c62f06f7, and the P4-9b correction after the known-outcome gate caught a gate that refused the store's own owner
- **Evidence:** tests/Feature/Security/AdminApiOrderDeletePermissionTest.php, tests/Feature/Security/AdminApiOrderStatusPermissionTest.php (the two gated families only)
- **2026-11-25 — THE FIRST OF THE NINE IS GATED: P4-F106, `GET api/admin/vieworder`.** It had **no permission check of any kind**, so any authenticated member of the store read the whole order, its `order_billing_details` and every internal `order_notes` row holding no order permission — customer PII and the merchant's own employee-level access control. `resolveOwnedStore()` settles tenancy and settles nothing about who inside the store may read it. Now gated on `callerIsStoreOwner() || MerchantPermissions::allowsAny(['Show Order','Manage Order'])`, the shape `DeleteOrder` already shipped. Three principals verified still working: the platform operator (whom `isAbleTo()` alone refuses — `MerchantPermissions` answers WILDCARD), the store's own owner (who does not implicitly hold the order permissions, and whom the known-outcome gate once caught a gate in this family refusing), and staff holding either name. Refusal is an explicit **403** — never 401, because the shipped app force-clears its session on one, and never `$this->error()`, which answers HTTP 200 by default. `AdminApiOrderViewPermissionTest` (7 cases) asserts the PII is absent from the refused body separately from the status, and its cross-tenant control had to be corrected to read the `{status: 0}` envelope rather than a non-200 status — on this API a refusal IS a 200. Evidence: Contract 45 passed (the route is in `flutter-endpoints.json`, so the shipped app calls it), and the three other suites that drive it, 50 passed.
- **2026-11-25 — ALL NINE NAMED FAMILIES ARE NOW GATED, AND THIS ROW STAYS `PARTIALLY IMPLEMENTED`, BECAUSE ITS CRITERION SAYS "EVERY".** The nine the register tracked are closed with tests: F106 (order detail), F108 (`assignOrder`, which deletes `DeliveryEarning` rows and inserts commission), F109 (five `DeliveryBoyApiController` routes, including a password write and a login-e-mail write — 14/14 mutants caught with per-mutant exclusivity), F110 (order notes), F112 (whole-`Order` dumps), F113 (both halves — the customer book with total spend and postal addresses, and the delete side), F111 (`products.cost_price`), F065 (three coupon writers), F075 (six tax/shipping writers). Each carries the operator, store-owner and permitted-staff controls, refuses with an explicit 403, and was driven failing-first. Consolidated verification on the batch: Unit 6,242 + 1 declared skip; Contract 49; Security+Tenancy+Platform 7,373 with 0 failures; Feature 12,040 passed with exactly the 1 declared failure and 1 declared skip, and `assert-known-test-outcomes.php` reporting the observed set matches the manifest in both directions.
- **BUT THE REQUIREMENT'S WORDING IS "EVERY order-mutating and money- or PII-bearing admin API route", AND THAT IS NOT ESTABLISHED.** Closing the nine rows a census once named is not the same claim. I attempted to establish it and **the attempt failed, which is worth recording because the figure it produced is wrong and would otherwise look authoritative.** A token census over the 124 admin-API handler routes reported 84 with "no permission limb", of which 24 had "no ownership predicate either" and 12 of those wrote. **Three of the three cases I then checked by hand were false positives:** `DeleteStore` has an inline `Store::where('created_by', $user->id)` predicate; `StoreFinanceController::addBalanceApi` and `deductBalanceApi` — wallet MONEY writes — gate on `canFinance('Add Finance Balance')` / `canFinance('Deduct Finance Balance')` plus an inline ownership predicate with a `super admin` limb. Widening the token list moved the figures from 84/24 to 79/19, which is itself the proof: **the controllers define at least 22 distinct refusal-shaped helper names** (`canFinanceAll`, `canManageRefunds`, `mayUseOrderScreen`, `refuseOperatorWrite`, `mayManageThemes`, `refuseUnlessMayAdministerStoreSettings`, …), so matching a hand-picked token set measures my list, not the gating. **No figure from that census is recorded as a finding and none should be quoted.** This is the same failure mode as the withdrawn `GAP-246` on the same day — a measurement answering a narrower question than the one asked — and it is the third time in that batch that my own tooling, not the code, was the defect.
- **Next action, revised:** establish the "every" clause **BEHAVIOURALLY, not by token matching**, which is the only method that cannot be defeated by a spelling. Drive each of the 124 admin-API routes with (a) an unpermissioned staff member of the owning store and (b) a merchant of another tenant, and record the status and whether the effect landed; a route that answers success to (a) is ungated **in fact**. Classify the results by what the route touches (money, PII, order state, catalogue) and raise one row per genuinely ungated route, with its evidence. Only then can this requirement be promoted. Until that census exists, the honest status is: **the nine known families are closed and verified; the population is unmeasured.**
- **The names are the SINGULAR family**, deliberately: `Utility::addNewData()` seeds `Manage Order`/`Show Order`/`Delete Order` in the merchant block and `Manage Orders`/`Show Orders`/`Delete Orders` in the platform block, so a gate naming the plural set would admit nobody a merchant can grant. Admitting **both** singular names is wider than the web's `order_view` (`Show Order` alone) — recorded in the test as a product decision rather than taken by analogy, because narrowing it would refuse staff who can open an order in the shipped app today.
- **Gap (CORRECTED 2026-11-26 — THIS LINE CONTRADICTED ITS OWN ROW FOR A DAY).** It read *"EIGHT confirmed permission rows remain ungated on the Flutter admin API"* — three bullets BELOW the 2026-11-25 entry that records *"ALL NINE NAMED FAMILIES ARE NOW GATED"* with per-family tests. Both cannot be true. **Re-measured independently 2026-11-26: all eight are gated, plus F106.** Per handler, by full-body brace matching with comments stripped: `assignOrder` `callerMayActInStore`; five `DeliveryBoyApiController` routes `refuseUnlessOperatorOwns` + `refuseWithoutDeliveryPermission('Manage Deliveryboy')`; order notes `callerMayActInStore` + `storePermissionDenied`; `SearchProduct`/`searchProductsByName` gated *because* they serve `cost_price`, and say so; `SearchData`; all four F113 handlers; three coupon writers; six tax/shipping writers. Driven, not read: the eight rows' own suites 174 passed (1,032 assertions), four behavioural censuses 142 passed (1,475), Contract 58, and `check-contract.php` UNRESOLVED 0. **The open half of this requirement is the one the row already states correctly** — the "EVERY route" clause, whose population is unmeasured. That is what keeps this row `PARTIALLY IMPLEMENTED`; it is not these eight. See `GAP-305` for why this line went stale silently and why a token census over these two controllers is actively misleading.
- **Responsible:** Phase 04 engineering
- **Next action [THE NINE-FAMILY SCHEDULE BELOW IS DISCHARGED — all nine are gated and re-measured 2026-11-26; its line citations are stale by ~2,500 lines and it is kept as the record of what was scheduled, not as work outstanding. The live next action is the "establish the EVERY clause BEHAVIOURALLY" entry above.]** Continue one family at a time with the refusal tests, in the order the independent review established by what the principal GETS, which is not the order I first wrote. **1. P4-F109 `DeliveryBoyApiController` — five routes with no permission limb of any kind** (`index:79` route `:390`, `store:134` `:392`, `update:202` `:395`, `destroy:265` `:397`, `resetPassword:339` `:399`; the only gate is `refuseUnlessOperatorOwns()`). `resetPassword` is a PASSWORD WRITE and `update` rewrites a driver's login e-mail, so this is a **takeover primitive**, not a privacy row — it outranks every PII read below it. **2. F108 `assignOrder`** (`:10288`, route `:249`): deletes `DeliveryEarning` rows and inserts commission — a money write with no permission check. **3. F065 coupon writes** (`AddCoupon:2063`, `UpdateCoupon:2104`, `DeleteCoupon:2159`) and **4. F075 six tax/shipping writers** (`:2207`, `:2238`, `:2276`, `:2307`, `:2336`, `:2380`) — price-affecting. **5. F113 write half `destroy:6830`** (route `:269`), which carries an asymmetry worth fixing with it: the CREATE side of the same resource IS gated on `Manage Customer` (`:9378-9388`), so today one staff member can DELETE a customer they cannot create. Then the PII reads: **6. F113 read half** (`CustomerList:6649`, `getCustomerOrdersApi:9043` which serves a full delivery address, `searchCustomerByName:10159`), **7. F110 order notes** (`AddOrderNote:169`, `DeleteOrderNote:276`), **8. F112 `SearchData:3644`** (dumps whole `Order` rows at `:3662-3664`, the same money the list one route over gates on), **9. F111 `cost_price`** (`searchProductsByName:7824`, `SearchProduct:3942`). Each needs all three controls F106's test carries — operator, store owner, permitted staff — because a gate refusing the operator or the store's own owner is the regression this family has already produced. Two things to normalise while scheduling, both harmless today because `resolveOwnedStore()` has already proved the value: several of these key on `$request->store_id` rather than `$store->id`, and the sibling list's `refuseWithoutPermission()` has no owner limb, so a roleless merchant can open an order it would refuse to list.

### `P04-P8-01` — P4-8 Tax

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** P4-F070 — 'Jurisdiction-restricted tax methods are charged to non-matching shoppers when price_type is not inclusive'.
- **Source:** `docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md §P4-8`
- **Owner decisions:** The report flags this as a behaviour change the owner should see — it REDUCES what shoppers are charged, toward the merchant's own configuration.
- **Expected behaviour:** A tax restricted to a city is charged only to shoppers in it; nothing is charged before an address exists.
- **Actual behaviour:** Fixed (commit fec6856e) and falsified ('reverting Cart.php reddens 5 of 8'). The register records the measured figures: 8.00 charged where 5.00 was owed, and 8.00 where 0.00 was owed before an address is entered; both the exclusive and inclusive spellings were removed.
- **Implementation:** app/Models/Cart.php::getProductTaxAmount, commit fec6856e
- **Evidence:** tests/Feature/Commerce/CartTaxJurisdictionTest.php (8 cases, two of them premises)
- **Gap:** Money arithmetic verified on SQLite decimals only (final report §7).
- **Responsible:** Phase 04 engineering
- **Next action:** Carry to P04-EV-01.

### `P04-P8-02` — P4-8 Shipping, tax and totals — fixture and reconciliation

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P4-8 acceptance, verbatim: 'seed shipping methods and tax, resolve "CURRENCY": null. Acceptance: totals reconcile against OrderTotalReconciler with shipping and tax present.'
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-8, built on the measured fixture gaps in §4`
- **Expected behaviour:** A fixture with a real shipping method and a real tax, and a reconciliation of order totals with both present.
- **Actual behaviour:** Not done. The register's whole P4-8 section is P4-F070 and nothing else. The §4 gaps are unchanged: POST /shipping-method still has nothing to return in the fixture, no tax seed was added, and 'CURRENCY': null was never resolved or classified (the plan said P4-4 'must determine which' — product defect or fixture gap — and no document answers it). OrderTotalReconciler exists and is called from PaymentVerificationService/OrderTaxResolver/PaymentService, but no Phase 04 test reconciles a total with shipping AND tax present.
- **Gap:** The clause is exercised end to end on a stored order and the `CURRENCY` question is resolved as a code defect and fixed, but **the derivation it exercises applies the merchant tax band TWICE to what the shopper is charged** (measured: 267.00 against a correct 245.00 on a 2 x 100.00 basket with 25.00 carriage and one 10% band), so this is not verified. That arithmetic is work-queue S21.4 and changing it alters what every taxed order is charged, which is an owner decision. Three specifics of the previous text were wrong and are withdrawn: `POST /shipping-method` does have something to return, a tax seed does exist, and `"CURRENCY": null` is resolved. Reconciled for the shared web cod/bank-transfer writer only; the ~20 gateway-return writers and the two API writers belong to `P04-P8-03`. Evidence: `tests/Feature/Commerce/Gap143ShippingTaxOrderTotalsTest.php`, 15 tests / 110 assertions, 13 of 13 mutations caught.
- **Responsible:** Phase 04 engineering
- **2026-12-01 — EVERY CLAUSE OF THIS NEXT ACTION IS ANSWERED IN THE ROW'S OWN `Gap` LINE, AND THE LINE BELOW STILL ASKED FOR ALL THREE.** It read *"Seed the fixture and write the reconciliation test the acceptance clause names; answer the CURRENCY question as defect or fixture."* The `Gap` line directly above it already records that the clause **is** exercised end to end on a stored order, that `"CURRENCY": null` **is** resolved as a code defect and fixed, and that three specifics of the earlier text were wrong and withdrawn — `POST /shipping-method` does have something to return and a tax seed does exist. The fixture and the reconciliation test are `tests/Feature/Commerce/Gap143ShippingTaxOrderTotalsTest` (15 tests, 110 assertions, 13 of 13 mutations caught), which reconciles a total against `OrderTotalReconciler` with shipping **and** tax present, which is the acceptance clause verbatim. **MEASURED 2026-12-01 as part of 67 passed / 273 assertions with the coupon suites.** So nothing in the next action was outstanding, and a workstream was dispatched against all three clauses on 2026-12-01 on the strength of it.
- **WHAT IS ACTUALLY OPEN, AND IT IS NOT A FIXTURE.** The derivation the reconciliation exercises **applies the merchant's tax band TWICE to what the shopper is charged** — measured 267.00 against a correct 245.00 on a 2 × 100.00 basket with 25.00 carriage and one 10% band. That is work-queue **S21.4**, it changes what every taxed order is charged, and `CLAUDE.md` §2 reserves it to the owner. The reconciliation is also scoped to the shared web cod/bank-transfer writer; the ~20 gateway-return writers and the two API writers belong to `P04-P8-03`. Both bounds are already in the `Gap` line and are restated here so the next reader does not mistake the open half for the fixture half.
- **Next action:** Owner, not engineering: S21.4, the double tax application. Do **not** re-seed the fixture, re-write the reconciliation test or re-open the `CURRENCY` question — all three are done and named above.

### `P04-P8-03` — Fulfilment and shipping workflows

**Status: PARTIALLY IMPLEMENTED**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `PARTIALLY IMPLEMENTED`, and the register was right.** Found by
> `GapRegisterAndTraceabilityAgreeTest`, the cross-document gate added the same day: the
> first seven disagreements were found by hand, and running the gate immediately produced
> five more, of which this is one. Checked against the code and the commit before this
> line was changed.
>
> The two cross-customer address reads this row put first were ALREADY CLOSED when it was written, measured rather than re-fixed, and the inert leftovers were removed and the pattern ratcheted. Four of the six shipping/tax rows remain, so this stays PARTIALLY.
>
> Evidence: `GAP-144` in `MASTER-PLAN-GAP-REGISTER.md`, commit `4141d58a`. The original wording of this section
> is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** Phase 04 scope element 'fulfilment' and the shipping register rows: P4-F074 (tax banding diverges between engines and priority sorts lexicographically), P4-F076 (saving a shipping zone with every method deselected is a 500), P4-F077 (Delivery Syria branch weighs a line with an unscoped Product::find()), P4-F078 (delivery_list resolves the zone with no country/state predicate), P4-F021/P4-F073 (shipping quote reads any customer's DeliveryAddress by id).
- **Source:** `CLAUDE.md §4 scope summary; docs/development/phase-4/PHASE-04-FINDINGS-REGISTER.md medium/low tables`
- **Expected behaviour:** Shipping zones, methods and quotes are tenant-safe, validated, and consistent with the catalogue engine.
- **Actual behaviour:** None of these rows was fixed, tested or escalated in Phase 04. No fulfilment workflow work appears in the plan beyond the shipping-charge plan source (P04-P3-01) and the fixture gap (P04-P8-02).
- **Gap:** Six confirmed shipping/tax rows, two of them cross-customer address reads.
- **Responsible:** Phase 04 engineering
- **2026-12-01 — THE SHIPPING FAMILY IS SCHEDULED AND DISCHARGED; ALL SIX ROWS HAVE A VERDICT, FOUR FIXED AND TWO PINNED FOR THE OWNER.** The next action below read *"Schedule the shipping family; F021/F073 are ownership defects and should go first."* They did go first and they were already closed when that line was written — the reconciliation block at the top of this row says so, and the line underneath kept dispatching workstreams at them anyway. Verdicts, each verified by grep against the suite and then **driven**, not read: **`P4-F021`/`P4-F073`** (the shipping quote reading any customer's `DeliveryAddress` by id) closed ahead of this row, per the block above. **`P4-F076`** (clearing every shipping method on a zone was a 500) FIXED — `tests/Feature/Commerce/ShippingZoneMethodListValidationTest`, 7 cases, and note it covers the three shapes the finding's own review added to the one it started with: the empty list, a SCALAR `shipping_method`, and the field absent on a NEW zone, because `store()`'s rule was `required` and not `required|array`. **`P4-F077`** (the Delivery Syria arm weighing a line with an unscoped `Product::find()`) FIXED — `tests/Feature/Commerce/ShippingQuoteForeignProductTest` plus `tests/Unit/Commerce/CartLineProductAgreesWithTheApiQuoteTest`, including the census case that no COPY of the quote resolves a basket line with an unscoped lookup and its own premise that the comment-stripping the census depends on is load-bearing. **`P4-F074`** (`tax_methods.priority` is a VARCHAR, so bands sort 1, 10, 2) PINNED and ESCALATED, not fixed, because a numeric sort changes which band every affected shopper is charged — `tests/Feature/Commerce/TaxBandPriorityOrderingTest` and `verify-tax-band-priority-ordering-on-mysql.php` on the roster; reconciled with `GAP-293`, which is the same sort reached from `Product::ProductPrice()`. **`P4-F078`** (`delivery_list` resolves the zone with no country/state predicate, so the API and web doors offer different methods to the same shopper) PINNED and ESCALATED — making it jurisdiction-aware means either new request parameters, which is a public API contract addition, or deriving the jurisdiction from the principal, which changes what a shopper is charged; `tests/Feature/Commerce/DeliveryListIgnoresJurisdictionTest` holds an `assertNotSame` between the two doors so an accidental convergence in EITHER announces itself, and every case says to INVERT it rather than delete it when the decision is taken.
- **MEASURED 2026-12-01.** `ShippingZoneMethodListValidationTest` + `ShippingQuoteForeignProductTest` + `DeliveryListIgnoresJurisdictionTest` + `CartLineProductAgreesWithTheApiQuoteTest`: **24 passed, 118 assertions**. `TaxBandPriorityOrderingTest`: **7 passed, 8 assertions**.
- **Next action:** Nothing engineering may take on the six rows. The row stays `PARTIALLY IMPLEMENTED` on the two PINS, which are owner decisions about what a shopper is charged (`P4-F074`) and about a public API contract (`P4-F078`) — put both to the owner with `GAP-262`/I13 and `GAP-293`, which are the same class of decision and already waiting. Do **not** re-schedule F021/F073/F076/F077; they are closed with named tests above.

### `P04-P9-01` — P4-9 End-to-end journeys

**Status: NOT IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P4-9: 'End-to-end journeys A–F, integrated verification, closure ... every journey asserts on state, never on HTTP 200 alone.'
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-9; the journeys themselves are defined only in the owner directive, which is absent`
- **Owner decisions:** None. The plan did not record a decision to drop them; they simply do not appear in the closure report.
- **Expected behaviour:** Six named commerce journeys driven end to end, each asserting database state.
- **Actual behaviour:** NO JOURNEY ARTEFACT EXISTS AND THE CLOSURE REPORT NEVER CLAIMS ONE. A repo-wide grep for 'Journey [A-F]' in docs/ and tests/ returns exactly one hit — the plan's own reference to 'Journey C in the directive'. PHASE-04-FINAL-REPORT.md contains the word 'journey' once, and it is a disclaimer: 'No journey was driven against a real gateway.' There is no journey test, no journey evidence directory and no journey section in the report. Journey C (concurrent-checkout oversell) is the only one with engine-level coverage, via the PRE-EXISTING tests/Support/Security/bin/verify-stock-oversell-concurrency-on-mysql.php (14 checks, reported passing on this container's MariaDB in the plan §2.3 — I did not re-run it).
- **Evidence:** only the pre-existing oversell harness for one journey
- **Gap:** Five of six journeys have no evidence and, worse, no recoverable definition. The phase closed without ever restating what A, B, D, E and F were.
- **Responsible:** owner dependency (the journey definitions), then Phase 04 engineering
- **Next action:** Ask the owner to resupply the journey list (it is the only source), then drive each with state assertions.

### `P04-P9-02` — P4-9 Integrated verification and gates

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** P4-9: 'Then full gates, CI on the Draft PR, and PHASE-04-FINAL-REPORT.md.'
- **Source:** `docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md §6 P4-9`
- **Owner decisions:** The checklist is explicitly the owner's to clear; it was not falsified or worked around, which is the correct handling.
- **Expected behaviour:** All required gates measured on one clean tree AND the required CI jobs completing on the Draft PR.
- **Actual behaviour:** Local gates were measured on one clean tree (ee3c68ca, git status empty): Unit 1845 passed / 1 skipped, Contract 45 passed, Commerce+Security+Tenancy 6648 passed / 1 skipped, Feature 8977 testcases with 2 failures and 1 skip matching the known-outcome manifest exactly, nothing added to .github/known-test-outcomes.json. BUT the report states: 'the required Tests jobs have NEVER COMPLETED' — cancelled at six successive SHAs — and 'Security-sensitive diff: human checklist is red by design and is the owner's to clear'. So CI on the Draft PR is unsatisfied.
- **Evidence:** PHASE-04-FINAL-REPORT.md §7 (each figure names the command); .github/known-test-outcomes.json unchanged
- **Gap:** Required CI Tests jobs never completed on PR #139; the human security checklist is unresolved.
- **Responsible:** Phase 04 engineering + owner (checklist)
- **Next action:** Let one CI run finish without being superseded, and put the security checklist to the owner.


### `INV-006` — Optional and explicit pre-order (`GAP-182`)

**Status: PARTIALLY IMPLEMENTED** *(first assessed 2026-11-26)*

- **Requirement (original wording / faithful reference):** «الطلب المسبق الاختياري والصريح.» — *optional and explicit pre-order*, `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:270`, §04-B المخزون والمستودعات. It is the sixth of `INV-001…010` and sits between `INV-004` («منع البيع فوق المتاح افتراضياً», *prevent selling above available by default*, :268) and `INV-009` (:273), so it governs **when a shopper may order beyond stock**, not a status label.
- **Source:** the recovered plan, §04-B. Never tracked until now; the register row that recorded it named only `ORDER_STATUS_PRE_ORDER` and was materially incomplete.
- **Owner decisions:** none found. No decision descoping or deferring pre-order exists anywhere in the repository.
- **Expected behaviour:** a merchant chooses, per product, whether a shopper may order beyond available stock, and the choice is explicit rather than inherited.
- **Actual behaviour:** **present in TWO mechanisms, neither of which the register row named.** (1) `products.stock_order_status` / `product_variants.stock_order_status` — a three-way per-product choice `not_allow` / `notify_customer` / `allow`, rendered as the "Allow BackOrders" radio group in four views, with `not_allow` shipped `checked` on the create form: this is the host's real optional-and-explicit switch. (2) the vendored `PreOrder` module — `pre_orders.enable_pre_order` (per store, default `off`), `pre_order_settings` (per product/variant), `carts.order_type`, `pre_order_histories` — opt-in at both levels by construction. **What did NOT exist was any guarantee the column held one of the three words.** `ProductStockService::mustNotOversell()` is `=== 'not_allow'`, so one exact word refuses and everything else permits; measured against the shipped reader, a product with `null`, `''`, `'0'`, `'allow'`, `'notify_customer'` or `'nope'` all oversold to **−4**. The Flutter admin app's `AddProduct()` and `UpdateProduct()` wrote the column **nowhere** (0 occurrences, measured), so every product the shipped app has ever created holds NULL; `ProductController::update()` assigned the request value unconditionally, so a PUT omitting the key wrote NULL over an explicit `not_allow`.
- **Evidence:** `App\Support\Commerce\BackorderPolicy` applied at 13 usages across 2 controllers; `tests/Feature/Commerce/BackorderChoiceIsExplicitTest` — 13 cases, 59 assertions, 5 defect cases red before the fix, and each of the 7 guarded sites reverted alone turns the file red.
- **Gap:** the READER and existing rows are untouched, deliberately — making `mustNotOversell()` read a stored NULL as "refuse" would change the stock behaviour of every product the admin app has already created, which is a stock-rule change on live data. And the two mechanisms are **not wired together**: nothing in `packages/workdo/PreOrder` touches `product_stock` or `stock_order_status`, so a product with `pre_order_settings.status = 1` but `stock_order_status = 'not_allow'` is refused at checkout.
- **Responsible:** Phase 04 for the write side (done); **owner** for whether enabling a pre-order should imply permitting a backorder, which is a business rule and was not invented.
- **Next action:** put the wiring question to the owner. Do not close this row on the write side alone.

### `PRD-002` — Attributes and templates by business type (`GAP-183`)

**Status: PARTIALLY IMPLEMENTED** *(first assessed 2026-11-26)*

- **Requirement (original wording / faithful reference):** «خصائص وقوالب حسب نوع النشاط.» — *attributes and templates by business type*, `:255`, §04-A. A second plan sentence bears on it and the register row did not cite it: §02-E:166, «تُجهّز الواجهة لاستيعاب قوالب المنتجات … بينما ينفذ منطقها التجاري المتقدم ضمن Phase 04» — *the interface is prepared to accommodate product templates, while their advanced commercial logic is implemented in Phase 04.*
- **Source:** the recovered plan, §04-A and §02-E. Never tracked until now.
- **Owner decisions:** none found.
- **Expected behaviour:** a merchant's product attributes come from templates appropriate to their kind of business.
- **Actual behaviour:** **the ATTRIBUTE half exists in three per-store mechanisms** — `product_attributes` + `product_attribute_options` (host, ownership already closed); `products.custom_field` / `custom_field_status` (host, per product); and `packages/workdo/AdditionalCustomFields`, whose store-level field definitions reused across a store's products are the closest thing in the codebase to the plan's «قوالب». **The BUSINESS-TYPE half has no representation at all**, measured in both directions: across all 144 migrated tables, **0** columns match `business|activity|industry|vertical|niche|sector`; `stores` has exactly 11 columns and none is a type; and the plan itself mentions «نوع النشاط» **exactly once — inside PRD-002 — and names zero business types anywhere** (checked against nine Arabic trade words).
- **Evidence:** `tests/Feature/Security/AdditionalCustomFieldOwnershipTest` — 8 cases, 40 assertions, every case asserting the entitlement premise; the three `store-row:additional_custom_fields:id` rules were already in place but nothing drove them.
- **Gap:** **the taxonomy that would decide what templates exist is not recoverable from the plan.** Every engineering piece — a `business_type` on `stores`, a per-type template set, an "apply template" action — depends on both a migration and owner-supplied content.
- **Responsible:** **owner** for the taxonomy; Phase 04 afterwards.
- **Next action:** ask the owner what the business types are. Nothing was built for this half, deliberately: inventing a taxonomy would be inventing product.

### `PRD-005` — Fixed and flexible bundles, and complementary products (`GAP-184`)

**Status: PARTIALLY IMPLEMENTED** *(first assessed 2026-11-26)*

- **Requirement (original wording / faithful reference):** «باقات ثابتة ومرنة ومنتجات مكملة.» — *fixed and flexible bundles, and complementary products*, `:258`, §04-A.
- **Source:** the recovered plan, §04-A. Never tracked until now.
- **Owner decisions:** none found. `PRICE-003` («أسعار للمتغيرات والتخصيصات والباقات») is a separate recovered id with no recovered detail.
- **Expected behaviour:** a merchant composes fixed and flexible bundles and offers complementary products.
- **Actual behaviour:** **the register row's claim that "fixed and flexible bundles are not located" is WITHDRAWN for the fixed half.** `packages/workdo/BundleProduct` exists — `bundle_products` (parent `product_id` plus a JSON member list), a DataTable, a menu entry, four seeded permissions and two `Route::resource` declarations. **Locating it meant reading it, which found two live cross-tenant defects**, both now closed: `BundleProductController` resolved by bare id in `edit()` (no permission check at all), `update()` and `destroy()`, with no `BelongsToStore` and no `scoped_models` entry — **executed against the unguarded tree, store B's merchant DELETED store A's `bundle_products` row by its integer id**; and the member references were written with no ownership check while `ViewComposer::boot()` read them back with `Product::whereIn('id', …)` and no store predicate, putting another tenant's catalogue entries on a **public** storefront page.
- **Evidence:** ten entries in `ModuleResourceOwnershipGuard::TARGETS` (ten, not five, because the module declares the resource twice under two parameter names); `App\Http\Middleware\BundleProductMemberOwnershipGuard`; `BundleProductOwnershipTest` 10 cases / 59 assertions and `BundleProductMemberOwnershipTest` 14 cases / 83 assertions, six mutants killed.
- **Gap:** the unscoped READ still renders rows written before the guard, pinned by a premise test so an upstream fix reddens it. **Flexible bundles and bundle pricing are not built:** `bundle_products` carries no per-member quantity and no price of any kind, and what "flexible" means and how a bundle is priced are owner decisions. Complementary products were not located.
- **Responsible:** Phase 04 for the guards (done); **owner** for flexible bundles and `PRICE-003`.
- **Next action:** put the flexible-bundle and pricing definitions to the owner; the fixed half's remaining work is the historical-row read.

### `ORD-008` — Picking, packing, barcodes, labels and invoices (`GAP-185`)

**Status: PARTIALLY IMPLEMENTED** *(first assessed 2026-11-26)*

- **Requirement (original wording / faithful reference):** «Picking وPacking والباركود والملصقات والفواتير.» — one clause, five nouns, `:287`, §04-C الطلبات والتجهيز. The section also carries `:153`: «قواعد ORD-002 إلى ORD-008 تظل ملزمة، ويجري استكمال محركها التشغيلي في Phase 04» — *their operational engine is being completed in Phase 04.*
- **Source:** the recovered plan, §04-C. Never tracked until now.
- **Owner decisions:** none found.
- **Expected behaviour:** all five exist as working merchant surfaces.
- **Actual behaviour:** **the register row was WRONG about labels and silent about invoices.** Measured: **barcodes** — `packages/workdo/ProductBarCode`, which adds `products.product_code`; **labels** — `OrderController::shippinglabel()` with its own first-party document, plus `AutomaticOrderPrinting`'s templates; **invoices** — `OrderController::order_receipt()` plus `AutomaticOrderPrinting::invoice_preview()`. All three were already in `OrderDocumentAccessGuard::TARGETS`. **The row was RIGHT about picking and packing:** a whole-word census of `picking|packing|picklist|pick_list|packing_slip|packingslip` across `app/`, `resources/views/`, `packages/workdo/` and `database/` returned **13 hits — 11 prose in comments about unrelated subjects, 2 in a marketplace blurb, 0 surfaces.** `orders.picked_date` and `FulfilmentStateMachine::STATE_PICKED_UP` are the **courier** collecting the parcel, not warehouse picking.
- **Evidence:** `App\Support\Orders\PackingSlip` + `resources/views/order/packing-list.blade.php`, rendered on the order screen and at `order-packing-list/{id}` with its `OrderDocumentAccessGuard::TARGETS` entry; `PackingSlipTest` 11 cases / 44 assertions and `OrderPackingListScreenTest` 15 cases / 93 assertions, eleven mutants killed. One document serves both nouns because the plan names them in one clause and distinguishes them nowhere; **no money appears on it**, pinned by a test, which is what keeps this engineering rather than a pricing question.
- **The owner answered the stage question on 2026-11-29, and the stage is now built.** The decision, verbatim: *"ORD-008 — Approve Add stages, additively. Implement picked and packed fulfilment stages as required by the Master Product Plan. Coordinate this implementation with the multi-warehouse merchant workflow. Preserve every existing API status value and its meaning. Prove compatibility with existing Flutter clients. Do not assume unknown values are safely ignored. If extending the existing delivered_status column cannot preserve compatibility and clear state semantics, use a backward-compatible additive fulfilment representation consistent with the approved architecture. Complete the actual merchant workflow, permissions, navigation, Arabic/English interface and regression tests. Do not close ORD-008 merely because the new status values exist."*

  **THE ADDITIVE BRANCH WAS TAKEN, AND BOTH HALVES OF THE CONDITION WERE MEASURED RATHER THAN ASSUMED.** (a) The shipped Flutter admin app reads the INTEGER — a grep of the whole client for `order_status_key` returns **zero** hits — and renders `'status_unrecognised'.tr` with a neutral grey `Icons.info_outline` badge for anything outside 0..8 (`order_status_badge.dart`, `getOrderLabel`/`getOrderConfig` `default:`), so a merchant whose order sat in a new state would read *"status unrecognised"* on their own order, in both languages. It does not crash and does not log anyone out, which is exactly why *"degrades gracefully"* and *"degrades usefully"* are different claims. (b) Two more values in `delivered_status` would deepen the `ORD-003` conflation `App\Support\Orders\OrderStateDimensions` documents, failing the *"clear state semantics"* condition.
- **What is built (2026-11-29):** `App\Support\Orders\FulfilmentStage` (the vocabulary and the single-step machine, with nothing out of `FulfilmentStateMachine::FORWARD_ONLY`), `App\Services\OrderFulfilment` (the only writer of `order_fulfilment_stages`, every statement naming `store_id`, no new model — `ClaudeMdCachableModelClaimTest`), `OrderController::order_fulfilment_stage()` behind `POST order-fulfilment-stage` (`order.fulfilment.stage`) gated by `OrderPolicy::updateStatus`, the fulfilment card on `order/view.blade.php` with bilingual strings and no physical direction, and three additive keys on `/api/admin/vieworder` only. **`orders.delivered_status` is never written by any of it**: a `picked` or `packed` order reports **4 `confirmed`** — true because `5 picked_up` is the courier collecting the parcel and `6 shipped` is in transit, so preparation sits between confirmation and collection. `ORD-003`'s fourth dimension (التجهيز), which `OrderStateDimensions` records as having *"no representation anywhere in the schema"*, now has one.
- **Tests:** `Ord008FulfilmentStageTest` (17/128, pins the nine `OrderStatusContract` values in both directions), `Ord008FulfilmentStageRecordTest` (10/48), `Ord008FulfilmentStageDoorTest` (17/95), `Ord008FulfilmentStageScreenTest` (10/65), `Ord008FulfilmentStageReachabilityTest` (5/24, the real screen and the real routes end to end), `Ord008StagedOrderIsUnchangedForOldClientsContractTest` (5/62, a whole-payload diff), `FlutterOrderStatusHandlingTest` (5/38, the committed client artifact, asserted in both directions). 35 mutants planned, 35 killed. Readable evidence: `tests/Support/Security/bin/show-ord008-staged-order-payload.php`. **Promotion (2026-11-30):** `Ord008MigrationPromotionTest` (6/17, driving the real migration file's `up()` and `down()` on SQLite, including a refusal naming every disagreement) and `tests/Support/Security/bin/verify-ord008-migration-on-mysql.php` (53 checks, 0 failed on 10.11.14-MariaDB, with its own negative control).
- **Gap:** **(a) THE MIGRATION IS NOW PROMOTED INTO THE NORMAL DEVELOPMENT AND TEST SEQUENCE (owner decision, 2026-11-30) AND PRODUCTION EXECUTION IS STILL NOT AUTHORISED.** The decision, verbatim: *"ORD-008 migration: Authorize migration promotion into the normal development and test migration sequence. Verify fresh installation, upgrade compatibility, rollback safety, existing order integrity and backward API compatibility on real MySQL/MariaDB. **Production migration execution is NOT authorized.**"* All five conditions are measured on 10.11.14-MariaDB by `tests/Support/Security/bin/verify-ord008-migration-on-mysql.php` — **53 checks, 0 failed**, on the `run-mysql-verifications.sh` roster — each section named for the condition it answers: a fresh database receives the measured structure read back from `SHOW CREATE TABLE` and an enforcing unique key; a populated pre-ORD-008 database takes the migration with **not one of 161 other structures** and **no row of `orders`, `store_order_financials`, `store_wallets` or `store_wallet_transactions`** changed (read through PDO, because `Order` is `Cachable`); `migrate:rollback` drops nothing and loses no stage row; and `/api/admin/vieworder` is **byte-identical with the table absent and present**. **The promotion also replaced the blind `Schema::hasTable()` early return**, which would have recorded the migration as Ran against a structure nobody verified: `App\Support\Database\OrderFulfilmentStageSchema::assertCompatible()` now compares the live structure against a measured `SHOW CREATE TABLE` and throws naming every disagreement, and the script's NEGATIVE CONTROL shows the pre-promotion revision of the same file **accepting four corrupted tables and recording itself as Ran** where the promoted one exits 1 and changes nothing. `down()` stays a documented no-op, now asserted rather than read (two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 `cost_price` values; these rows are a merchant's own record of physical work and nothing reconstructs them). **`OrderFulfilment::available()` still answers false where the table is absent and every entry point checks it first, so in production the workflow remains simply absent and no order path behaves differently. (b) Flutter parity is server-side only.** The three additive keys are on the wire and the shipped app does not read them, so a merchant sees the stage on the web and not in the app; the client-side change is specified for the Flutter workstream and not made here. **(c) Human acceptance:** absent. **This row therefore stays PARTIALLY IMPLEMENTED on (b) and (c), and on production execution, so no per-phase verified figure moves.**
- **Responsible:** **owner** for PRODUCTION migration execution (promotion into development and test is granted and verified); the Flutter workstream for the client half; then human acceptance.
- **Next action:** route the Flutter-side change (read `fulfilment_stage`, `fulfilment_stage_label`, `fulfilment_picked_at`, `fulfilment_packed_at` from `/vieworder`; add the two stages to the order detail screen; do **not** add them to the `statusIds` picker, which writes `delivered_status`). Four of the five nouns were already present and the fifth now has both a document and a workflow — but this row must not be read as closing the requirement until (a) and (c) are settled.

### `CHAN-001` … `CHAN-004` — 04-G. Sales channels (FAMILY-LEVEL group)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** the five obligations of section `04-G`, verbatim: «كتالوج مركزي مع قواعد ظهور ونشر وتسعير حسب القناة.» · «مزامنة ثنائية محكومة مع ملكية واضحة للبيانات.» · «كشف التعارضات.» · «استيراد الطلبات الخارجية دون تكرار.» · «عزل التكاملات غير الجاهزة حتى لا توقف المتجر.». *(A central catalogue with per-channel visibility, publication and pricing rules · governed two-way sync with clear data ownership · conflict detection · import external orders without duplication · isolate not-ready integrations so they do not halt the store.)*
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the CHAN-001...CHAN-004 family-level entry, Content of 04-G`. **`CHAN-001`…`CHAN-004` is FAMILY-LEVEL ONLY in the register**: the plan cites the whole range against `04-G`, whose bullet count (**5**) does not equal the id count (**4**), *"so no per-id pairing is derivable"*. **This is therefore ONE section covering FOUR ids, not four sections.** That matches the evidence as well as the plan: the register's only row for this family (`GAP-189`) names the whole range and records no per-id finding, so splitting it would assert four separate requirement statements the plan does not make. The four ids `CHAN-001`, `CHAN-002`, `CHAN-003` and `CHAN-004` are each covered here and are spelled out so a search for any of them reaches this row.
- **Owner decisions:** None. `GAP-189` records *"Owner disposition needed"* and has had none.
- **Expected behaviour:** One catalogue publishes to several sales channels under explicit per-channel rules, syncs both ways with a stated owner for each field, detects conflicts, imports external orders without creating duplicates, and quarantines an integration that is not ready so the store keeps working.
- **Actual behaviour:** **`GAP-189` reads "Not located" and its own next action asks for exactly the assessment below: *"the Zid models in `app/Models/` are an integration surface that should be assessed against CHAN-004 before CHAN is called absent."* I did that assessment in this pass, and the answer is "partly, and for a different purpose".** Three of the five obligations are absent with measured zeroes: a case-insensitive search of `app/` for `sales_channel`, `salesChannel` and `channel_id` as identifiers returns **two files, both Firebase notification channels** — a different sense of the word — so there is **no channel catalogue, no per-channel visibility/publication/pricing rule, no governed two-way sync and no conflict detection**. `packages/workdo/MarketPlaceList` is a store-listing and business-hours module, not a channel integration. **The external-order obligation has a real, live surface, and it is not this product's order engine.** `zid_stores`, `zid_orders` and `zid_events` all have host migrations (`2026_11_02_0013/0014/0015`) and appear in `docs/GATE-F-VERIFIED-SCHEMA.md`, so they exist in the production schema rather than being vendored and inert. `App\Console\Commands\ZidProcessEvents` (signature `zid:process-events`, scheduled `everyMinute()->withoutOverlapping()` in `routes/console.php`) describes itself as *"Save Zid order events into zid_orders and create Delivery Syria parcels"*: it reads `zid_events` rows `whereNull('processed_at')`, 200 at a time, writes `zid_orders`, marks each event processed, and catches `\Throwable` **per event** so one bad payload cannot halt the sweep. **So duplication is guarded (`processed_at`) and isolation holds for this path (a scheduled command out of the request path, with a per-event catch) — but the orders become `zid_orders` rows and courier parcels, not `orders` rows.** It is a delivery-provider bridge, not a sales-channel import into the commerce engine the requirement is about.
- **Implementation:** `app/Console/Commands/ZidProcessEvents.php`; `app/Models/ZidEvent.php`, `app/Models/ZidStore.php`; `app/Services/Zid.php`; `app/Http/Controllers/ZidOAuthController.php`; the `zid_*` migrations. Nothing implements the catalogue, sync, pricing-rule or conflict-detection obligations.
- **Evidence:** `GAP-189` in `MASTER-PLAN-GAP-REGISTER.md`; `docs/GATE-F-VERIFIED-SCHEMA.md` (the `zid_stores` / `zid_orders` DDL); measured in this pass — 0 channel identifiers in `app/` outside the Firebase sense, the three `zid_*` migrations present, `ZidProcessEvents::handle()` / `::saveNewEvents()` read directly, and `routes/console.php`'s schedule line.
- **Gap:** **(a) Missing functionality — four of five obligations:** the central catalogue with per-channel visibility, publication and pricing rules; governed two-way sync with clear data ownership; conflict detection; and external-order import **into this product's order engine** rather than into a courier bridge. **(b) Owner decision:** `GAP-189`'s standing disposition, and one that this assessment sharpens — is the Zid bridge intended to *become* `CHAN-004`'s import path, or is it a separate delivery integration that `CHAN-004` sits beside? The two answers scope differently. **(c) Missing verification:** the isolation obligation holds for the Zid path by construction; it is **not** established as a general property of every integration, and `ARCH-005` states the same rule from the architecture side. **(d) Human acceptance:** absent. **(e)** The family pairing means this row cannot say which of the four ids carries which obligation, so **no sub-id may be reported closed independently.**
- **Responsible:** owner (the disposition and the Zid question); then Phase 04 or a named later phase
- **Next action:** Put the Zid question to the owner with this measurement attached, then scope `CHAN` against the answer. Until then do not record this family as "not located" — it is four-fifths absent with one live adjacent surface, which is a different disposition.

## Phase 05 Marketing & Analytics AND 06 SaaS & Premium Super Admin

### `GOV-120` — Open security incident

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** P1-SEC-40 / Issue #120 — the live test host serves /.git/ and historical credentials.
- **Source:** `docs/development/PROJECT-STATE.md:213; CLAUDE.md §2 ("Coordinate security incident P1-SEC-40 (#120) independently; UI work does not remediate the database dump exposure")`
- **Owner decisions:** The deferral is the owner's and is recorded. The standing restrictions in PROJECT-STATE.md §6 include 'No representing deferred exposure as remediated'.
- **Expected behaviour:** The exposure is closed and the exposed credentials rotated.
- **Actual behaviour:** OWNER-DEFERRED and UNRESOLVED **as an incident**, and that is unchanged — but the containment artefacts are **no longer inert**: the owner approved `J32` on 2026-11-29 and the rules are armed in the served `.htaccess` files, proved on real Apache and nginx. **This closes nothing about #120**, whose exposure is a live host this repository cannot reach. Formerly: docs/security/p1-sec-40-apache-deny.conf and p1-sec-40-nginx-deny.conf are documentation-only, and PROJECT-STATE records that both .htaccess files are directive-identical to main so a merge cannot arm them. PROJECT-STATE §6 also notes the coupling: closing this by moving the document root to public/ would break all 76 asset('public/…') references at that moment, pinned by tests/Unit/Security/PublicAssetPrefixCouplingTest.php. P1-SEC-62 (operator diagnostic readable via the publicly served log) is recorded as dependent on it.
- **Evidence:** docs/security/P1-SEC-40-INCIDENT.md, docs/security/p1-sec-40-apache-deny.conf, docs/security/p1-sec-40-nginx-deny.conf; tests/Unit/Security/PublicAssetPrefixCouplingTest.php
- **Gap:** The exposure is live. Standing owner restrictions forbid secret rotation, live-host access change and production deployment, so no engineering action here can close it.
- **Responsible:** Owner — host access and credential rotation
- **Next action:** Nothing is closable from the repository. Keep it named in every phase closure and in the #137 audit scope, and never describe the armed-in-repository deny rules as remediation of the live exposure — arming is not deploying, and the two were conflated in this row until 2026-11-29. Formerly: never describe the dormant deny rules as mitigation.

### `GOV-137` — Post-Phase-06 audit

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** "Final project audit (#137) happens after this, before any production release" (Phase 06 row), and "The owner has deferred the comprehensive security review to the end of Phase 06 (Issue #137). That is a deferral, not a remediation."
- **Source:** `docs/development/PROJECT-STATE.md:44 and :208`
- **Owner decisions:** The deferral to the end of Phase 06 is recorded as an owner decision in PROJECT-STATE.md:208 and is cited as Issue #137. I did not read the issue itself.
- **Expected behaviour:** A project-wide security and production-readiness audit runs after Phase 06 and before any production release.
- **Actual behaviour:** Scheduled, not started. Phase 06 has not started, so the audit cannot have. PROJECT-STATE.md §5 lists what it will have to pick up: P1-SEC-40, P1-SEC-61's root cause, P1-SEC-62, the public/storage tracked-file defect, user-deletion/financial-retention limits, and Phase 01's outstanding release gates.
- **Gap:** The audit itself, and the backlog it inherits, which grows with each phase. The deferral is of timing only and remediates nothing.
- **Responsible:** Owner-scheduled, after Phase 06
- **Next action:** Keep the inherited backlog visible phase by phase; the deferral must not let an item drop out of the accounting between now and then.

### `P05-01` — P5-1 Finance ledger surfacing

**Status: OWNER DECISION REQUIRED** *(re-measured 2026-11-24; this row read NOT IMPLEMENTED and its "actual behaviour" paragraph was stale. The READING half is built and verified; what remains is `D-N43` and is not engineering's.)*

- **Requirement (original wording / faithful reference):** "Admit `cancelled` and `refunded` to the finance screens and validators that today accept only `in:paid,unpaid`, so a merchant can see and act on a reversed order... Without it a reversed row is invisible to the one screen that owns it."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2, slice P5-1`
- **Owner decisions:** None for the reading half. **Open: `D-N43`** — whether a merchant may declare `cancelled` or `refunded` by hand, which `P5-FIN-3`'s request-is-not-completion ruling bears directly on.
- **Expected behaviour:** A merchant opening the finance dashboard sees a cancelled or refunded order in its true state, and the status control accepts those values.
- **Actual behaviour, RE-MEASURED 2026-11-24.** The paragraph this row carried until today said the badge "still renders anything that is not the literal 'paid' as a danger badge labelled 'Not Received'". **That was refuted by reading the code:** `App\Support\Finance\EntitlementStateLabel` holds all **SIX** entitlement states with a design-system tone and a label each (`paid`, `partially_paid`, `pending`, `refunded`, `cancelled`, `unpaid`), the badge renders through it, and `resources/views/finance/index.blade.php` renders a state the form cannot offer as a **disabled selected** option -- so a merchant opening the screen reads *Refunded* or *Cancelled*, not *Not Received*. That shipped with `P5-R4` / `GAP-149`, so this row went STALE rather than having been wrong when written.
  **THE VALIDATOR IS A DELIBERATE RESTRICTION, NOT THE REST OF THE GAP.** `StoreFinanceController` accepted only `paid` and `unpaid`, which is exactly `EntitlementStateLabel::selectable()`: `cancelled` and `refunded` are written by `OrderEntitlementReversal` (`P4-F124`, `P4-F127`), and `P5-FIN-3` settled that a refund REQUEST is not a refund COMPLETION -- so a dropdown declaring either by hand would contradict a shipped financial decision. Whether a merchant should be able to is now **`D-N43`** on the owner's register, with three options and no recommendation.
  **WHAT WAS ACTUALLY WRONG, AND IS FIXED (2026-11-24): ONE LIST EXISTED THREE TIMES.** The markup hard-coded the two options AND their labels; `EntitlementStateLabel::SELECTABLE` held the same pair; the validator held it a third time as a literal. They agreed only because nobody had changed any of them -- the `ReportFigureNote` failure mode, where one definition in four Blades let two of them silently drift. All three now read `EntitlementStateLabel::selectable()`, and each option's text comes from `label()`, so a badge and an option cannot word the same state differently.
- **Evidence (executed 2026-11-24):** `tests/Feature/Commerce/FinanceAdjustmentAccountabilityTest.php` -- 24 tests, three of them new: every state the form offers is accepted by the door; every state it cannot offer is refused AND leaves the row untouched; and the form offers exactly the helper's set, each option worded as its badge is. 4 of 4 mutations caught (the door narrowed, the door widened, the markup hard-coded again, an option re-worded). **One of the three was VACUOUS when first written and a mutation found it:** it wrapped `EntitlementStateLabel::states()` -- which already returns a LIST -- in `array_keys()`, so it posted the integers 0-5, which no validator accepts, and the case passed whatever the door did. Its premise now asserts the VALUES are state names rather than merely that the list is non-empty.
- **Gap:** The write half, which is `D-N43` and not engineering's. Nothing else: the six states are readable, the three copies are one, and both directions of the restriction are pinned.
- **Responsible:** Phase 05 (P5-1); the remaining decision is the owner's
- **Next action:** `D-N43`. Whichever of its three options comes back is ONE edit to `EntitlementStateLabel::SELECTABLE`, which is the point of having removed the duplication.

### `P05-02` — P5-2 Metric layer

**Status: PARTIALLY IMPLEMENTED** *(re-traced 2026-11-22; a first-pass measurement had called it already done, and that was refuted)*

- **Requirement (original wording / faithful reference):** "One query object per metric in §1–§10 of PHASE-05-METRIC-DEFINITIONS.md, each with its tenant predicate at the call site, its currency handling, and its caveat flag. No controller computes money inline. Every metric gets the verification test its definition names."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2, slice P5-2`
- **Owner decisions:** None for what is built. **Open: `D-N35`** — whether, and under which label, the five figures nothing renders are shown.
- **Expected behaviour:** Ten named metrics exist as query objects, each tenant-scoped, currency-aware, carrying its caveat, and each with a passing verification test.
- **Actual behaviour:** *Measured 2026-11-22 by an adversarial review instructed to REFUTE the claim that this row was already done (frozen at `d60fed3a`). A ✔ marks what was then re-verified by hand against the code at this head; the rest is the review's own execution or reading, reported as such.* **The layer exists and is no longer unconsumed — but it is not what the requirement's fifth clause asks for, and half of it reaches nobody.** Eleven metric classes extend `Metric`, each taking a REQUIRED `MetricScope`. Six reach a screen through the figure facades: `CollectedCustomerPayments`, `StoreRevenueMargin`, `CouponRedemption`, `CustomerRetention`, `MerchantWalletEntitlement`, and `GrossMerchandiseValue` (the operator's store ranking, the platform order count and the threshold alert). **FIVE ARE COMPUTED BY A CLASS NOTHING INSTANTIATES ✔:** `UnpaidOrders` (§3), `CancelledOrders` (§4), `CompletedRefunds` (§5), `NetFinancialReceipts` (§6), `ShippingAndTax` (§10). The only `new` of any of them outside tests is `CompletedRefunds` inside `NetFinancialReceipts`, which itself has no caller. So the unpaid three-way split, cancellations, completed refunds, net receipts and shipping/tax appear on no screen, export or alert, and `NetFinancialReceipts::reconcile()` has never reconciled a real ledger. **"NO CONTROLLER COMPUTES MONEY INLINE" IS NOT DELIVERED ✔.** Counted with comments stripped at this head: `ReportController` holds 55 `+= (float)` accumulations and 12 `sum()` sites over `final_price` / `delivery_price` / `coupon_price`; `HomeController` 16 and 7; `Api\DashboardController` 2; and `StoreFinanceController::index()` still computes inventory cost, retail value and potential profit in a loop. No test or census pins this clause and no owner decision retires it.
- **Evidence:** `tests/Feature/Metrics/MetricLayerTest.php` (51 tests, 154 assertions, executed 2026-11-22), including every metric driven against a two-store fixture; `tests/Support/Security/bin/verify-metric-layer-on-mysql.php` (run by hand only — nothing under `.github` references it).
- **Gap:** **(1)** Money is still computed inline in four controllers. **(2)** Five of the ten §1–§10 metrics reach no surface; showing them needs labels the owner has not approved — D2 settled four — so that is `D-N35`. **(3)** Two verification limbs the definitions NAME have no committed test: §5 *a replayed refund contributes once* (the class says it holds "by construction"; no test reads a replayed refund through the metric) and §4 *a cancellation through each door appears* (the test inserts two raw rows and drives no door). The review's probes found the behaviour holding for the doors it drove; what is owed is the named test, and four cancellation handlers were driven by nobody.
- **Gap, RE-MEASURED 2026-11-30 (comments stripped by PHP's own tokenizer; the three clauses above are left as written):**
  **(3) IS CLOSED.** Both named limbs have committed tests that drive real doors and then read the FIGURE: `tests/Feature/Analytics/CancellationAndRefundDoorsReachTheMetricTest` — nine cases, including `::test_a_cancellation_through_the_web_engine_door_appears_in_the_metric`, `::test_a_cancellation_through_the_flutter_door_appears_in_the_metric`, `::test_the_door_that_stamps_no_cancel_date_is_still_counted_through_the_fallback`, `::test_a_replayed_refund_contributes_once` and `::test_a_refund_replayed_through_the_engine_contributes_once`.
  **(1) IS THREE CONTROLLERS, NOT FOUR, AND THE COUNTS WERE WRONG IN BOTH DIRECTIONS.** `StoreFinanceController::index()` no longer computes inventory cost, retail value or potential profit in a loop: it reads `App\Support\Metrics\StoreInventoryValuation::forStore()` for all seven figures and builds a `CaveatedFigure::forFigures()` disclosure from the metric's own caveat list. Its only two remaining `+=` are wallet balances, not money figures. `ReportController` holds **32** `+= (float)` accumulations, not 55; `HomeController` holds **16**, which is what this row said; `Api\DashboardController` holds **0**. On the `sum()` half the counts depend on what is counted and the figures above do not say, so both readings are given: `ReportController` has **12** `->sum('<money column>')` calls — matching this row — plus **4** `->sum(function …)` closures summing the same columns, so 12 or 16; `HomeController` **6** plus **2**, so 6 or 8 where this row said 7; `Api\DashboardController` **2** `->sum('final_price')`, matching.
  **AND THE SHAPE OF WHAT IS LEFT DECIDES THE METHOD.** All 32 of `ReportController`'s surviving accumulations sit inside exactly two handlers — `order_reports_chart()` (16) and `order_reports_chart_data()` (16) — which hold **5** and **12** MySQL-only constructs (`MONTH(`, `YEAR(`, `DATE_FORMAT(`, `DAYNAME(`), so under SQLite they answer HTTP 500 and the suite cannot reach them. `order_category_reports()` and `order_brand_reports()`, the two CLAUDE.md names as suite-reachable, hold **0** MySQL-only constructs and **0** accumulations in code — the single raw grep hit in that range is a comment *about* this formula, the census-reads-comments trap again. So clause (1) cannot be closed test-first in this suite, and per CLAUDE.md §1 the evidence for a suite-unreachable handler belongs in `tests/Support/Security/bin/`, never in a test. That is this clause's next executable step, and it is a different shape of work from re-pointing a reachable surface.
- **Gap, RE-MEASURED 2026-11-30 (second pass, by the harness and the census named below):**
  **(1) IS NOW EVIDENCED WHERE IT CAN BE, AND IS STILL OPEN AS A REQUIREMENT.** Measured by `tests/Unit/Metrics/InlineMoneyAccumulationCensusTest` with comments stripped by PHP's own tokenizer and bodies brace-matched: **32** inline `+= (float)` accumulations, **0** of them outside `order_reports_chart()` and `order_reports_chart_data()`, which carry **6** and **16** MySQL-only constructs respectively, while `order_category_reports()` and `order_brand_reports()` carry **0** of either. That census now OWNS the figure in both directions — it fails if an accumulation appears in a third handler, if either chart handler stops being suite-unreachable, if either suite-reachable handler acquires one, and if this row's number drifts from the code.
  **WHAT THE HANDLERS COMPUTE IS NOW MEASURED ON A REAL SERVER** by `tests/Support/Security/bin/verify-p0502-inline-chart-money-on-mysql.php` (**103 checks, 0 failed**, MariaDB 10.11), registered on `run-mysql-verifications.sh`. Over all four `chart_data` branches of both handlers it asserts each handler's six summary figures against an independent recomputation AND against the per-day series in its own response, with `last-month` as the control that reads a window holding none of the fixture — so a later re-point to the metric layer has a value-preserving baseline to be measured against rather than an intention.
  **AND IT PUTS A NUMBER ON THE INCLUSION QUESTION INSTEAD OF DESCRIBING IT:** on a fixture of one paid, one unpaid, one cancelled and one refunded order, the money figures read **1,100.00** while the ledger-sourced `Payments received` tile on the same card reads **600.00** — an overstatement of **500.00**, being the unpaid and cancelled orders, which no predicate in these handlers excludes. Which figure a report SHOULD show is owner decision **D1/D2**; neither the script nor this row decides it.
- **Responsible:** Phase 05 (P5-2 built it; P5-3/P5-4/P5-7/P5-8 are the slices that must consume it)
- **Next action:** **The "two named test limbs first" instruction is DISCHARGED** — see the re-measured gap above. Next: a `tests/Support/Security/bin/` evidence script for the two unreachable chart handlers, because the 32 remaining accumulations are all inside them and cannot be driven by the suite. The inclusion-rule half still waits on D1/D2 (`P05-05`), and a value-preserving re-point there would change the currency handling and the caveats without changing a number — which is the only part engineering is entitled to do unasked. `D-N35` for the five unreached figures.

### `P05-03` — Metric definition contract

**Status: PARTIALLY IMPLEMENTED** *(re-traced 2026-11-22)*

- **Requirement (original wording / faithful reference):** Owner instruction, quoted verbatim in the document: "Every metric must have an explicit definition, source, inclusion/exclusion rules and verification tests", and "Do not reuse `SUM(orders.final_price)` as settled revenue merely because existing reports do."
- **Source:** `docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md header`
- **Owner decisions:** The requirement wording is the owner's, quoted verbatim in the document header. **Open: `D-N36`** — the inclusion rules for §9 and §10.
- **Expected behaviour:** Each metric carries a definition, a named source table/column, explicit includes/excludes, and a verification test that actually runs.
- **Actual behaviour:** *Measured 2026-11-22 by an adversarial review instructed to REFUTE the claim that this row was already done (frozen at `d60fed3a`). A ✔ marks what was then re-verified by hand against the code at this head; the rest is the review's own execution or reading, reported as such.* **The definitions document now has fourteen sections and the class-level tests exist and pass. Five things the owner's sentence asks for are still not there.** **(a) A verification test is NAMED for eleven of the sections, not for all ✔:** §9 (coupon redemption) and §12 (retention) name none, although tests for both exist in code. **(b) Explicit inclusion and exclusion rules are missing for §9 and §10**, and the code decides in silence: `ShippingAndTax`, defined as amounts *collected*, sums every ledger row whatever its payment state, and `CouponRedemption` has no order-state predicate, so a coupon on a cancelled or refunded order counts. Which reading is right is a finance rule, not an engineering one — `D-N36`. **(c) Figures merchants read have no definition at all:** on `/analytics` the Orders, Page views and Buyers tiles and the device, referrer and channel breakdowns (conversion and campaign arrivals were defined on 2026-11-22 as §13 and §14); on the merchant dashboard *Top Category* and *Top Brand* by sales; on the admin API `total_spend` and `aov`. **(d) Five of the eleven defined metrics reach no surface** (see `P05-02`), so their definitions have been verified against a class and never against the product. **(e) §6's sentence — "the two computations agree" — was reported FALSE for records the application itself writes:** after a currency change through the admin API, which unlike the web door does not convert the wallet, one ordinary paid order produced a ledger row in one currency and a wallet movement in another, and the reconciliation disagreed. Reported from the review's own probe; it is being reproduced and is tracked as a financial defect, not asserted here.
- **Evidence:** `docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md`; `tests/Feature/Metrics/MetricLayerTest.php` (51 tests); `tests/Unit/Metrics/MetricDefinitionsAreDocumentedTest.php`; `verify-metric-layer-on-mysql.php` (by hand; not in CI, which refuses a non-SQLite database).
- **Gap:** (a) to (e) above. And **the MySQL evidence is not gated**: the DECIMAL and `ONLY_FULL_GROUP_BY` properties the harness exists for are protected only when somebody runs it.
- **Delivered 2026-11-30 — (a), (c) and (e); (b) and (d) are unchanged and are not engineering's.**
  **(a) CLOSED, AND RATCHETED SO IT CANNOT RECUR.** §9 now names `MetricLayerTest`'s two per-window cases, `CouponRedemptionCoverageTest`'s ten, and the tile's own withholding case; §12 names the customer-not-order rule, the declared basis in both settings, the tenant predicate and the three `Repeat purchase` cases. Both were one-line corrections to a document whose tests already existed. **`MetricDefinitionsAreDocumentedTest::test_every_numbered_metric_section_names_a_verification_test`** now enumerates sections from the document's own headings and fails for any numbered one carrying no `**Verification test**` line, so the next section cannot ship without one; and **`::test_every_test_the_document_cites_resolves_to_a_real_class_and_method`** resolves every cited class AND method against the filesystem — a `::test_…` continuation against the last class named in its paragraph — because a citation that no longer resolves is the same drift as a stale line number.
  **(c) CLOSED for the six figures the row names.** §22 Orders placed, §23 Page views, §24 Buyers, §25 Devices, §26 Referring pages, §27 Orders by channel — **numbered §20–§25 when written on 2026-11-30 and RENUMBERED on 2026-12-01**, because `SAAS-007` added its own §20 (MRR) and §21 (ARR) on the same day on a different branch and those two are cited from the gap register, this matrix and `PlatformRevenueFiguresStateTheirSourceTest`; the merge was resolved as the union of both sides rather than by taking one, and the six moved because they were the half nothing else cited yet. Each with its computing method, its source table and column, its inclusion and exclusion rules, its known limits and its verification tests, and each registered in `PRESENTER_FIGURE_SECTIONS` so the method it names is checked by reflection. Written from what the code does, so each carries the fact a reader would get wrong — that §23 counts requests and not people and begins at the store's first ATTRIBUTED row; that §25's large not-recorded bucket is the detector's doing (it identifies no Windows, Linux or ChromeOS computer at all) and not a failure; that §26 never classifies a host and never calls a missing referer *Direct*; and that §27's counts are ORDERS and cannot be divided by §25 or §26 to make a rate per channel.
  **(e) REPRODUCED, AND THE MECHANISM IT BLAMED IS CLOSED — the one that remains is now LABELLED instead of being reported as a defect.** `Api\DashboardController`'s currency handler goes through `App\Services\StoreCurrencyChange`, the same service the web screen uses, which converts the wallet and stamps its `currency_code` — so "the admin API, unlike the web door, does not convert the wallet" is stale. **The divergence is still reachable by a route nothing can close:** the movement leg is stamped in the wallet's currency with a converted amount while `store_order_financials.currency_code` is written at order creation and never converted (`StoreCurrencyConversionService` converts products, the wallet's balances and pending undelivered COD orders, and touches neither ledger table), so an order created before a currency change and settled after it leaves the two legs denominated differently, permanently — §11 rule 3 forbids conversion inside a metric. **So §6's own stated remedy was implemented** — it read *"Separating the two states is proposed and not implemented"* — and `reconcile()` now answers a three-way `state` (`agrees` / `diverges` / `not_comparable`), deciding comparability from the two legs' sets of denominations BEFORE their amounts, with `MetricCaveat::RECONCILIATION_NOT_COMPARABLE` beside the existing defect caveat. **No figure changed:** the value is still the movement record, unaveraged and unconverted, and nothing in `app/` consumes this class. Converting the historical records, or realigning wallet and display currency, is a rewrite of money records and stays the owner's (`D-N40`-adjacent, not re-asked here).
  Evidence: `tests/Feature/Metrics/ReconciliationSeparatesNotComparableFromDivergingTest` (10 tests, 26 assertions, 8 of which failed before the change); `tests/Support/bin/mutate-p0503e-reconciliation-state.py` (4 mutations, 4 caught, plus one DECLARED SURVIVOR with a proof that the two spellings of `agrees` are equivalent in every reachable state); `tests/Support/bin/mutate-p0503-definitions.py` (6 mutations, 6 caught); `tests/Feature/Metrics` + `tests/Unit/Metrics` + `MetricCaveatMessagesAreTranslatedTest`: 269 passed, 0 failed.
- **Responsible:** Phase 05 (P5-2)
- **Next action:** **(a), (c) and (e) are DISCHARGED — see the block above; do not redo them.** What is left is **(b)**, the inclusion rules for §9 and §10, which is `D-N36` and the owner's; and **(d)**, the five §1–§10 metrics that reach no surface, which is `P05-02`(2) / `D-N35`. The currency misalignment behind (e) is recorded, labelled on the figure, and held for an owner decision; it must not be "fixed" by converting money records.

### `P05-04` — Trustworthy analytics

**Status: PARTIALLY IMPLEMENTED** *(corrected 2026-11-17 — the row said "no figure in the product
carries a caveat today", and as of P5-10 two do.)*

- **Requirement (original wording / faithful reference):** "A metric with a known gap displays the gap. §9 is blocked, §5 excludes partials, §8 has a cost caveat, §4 has a date caveat. A number that hides its own limits is worse than no number — which is the whole point of 'trustworthy analytics'."
- **Source:** `docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md §11 rule 5; CLAUDE.md §4 names Phase 05 scope as "campaigns, loyalty, reports and trustworthy analytics"`
- **Owner decisions:** None found.
- **Expected behaviour:** Every displayed figure that rests on an unresolved or incomplete record shows its caveat on the screen and in any export of it.
- **Actual behaviour:** **Two figures now carry a visible caveat, and they are the first in the product.** P5-10 wired disclosure into `/finance` for both places it renders profit: the `Potential Profit` tile and the per-order `Profit` column. Each names a measured count and, for the tile, the exact amount exposed — "Cost is not recorded for 1 of 2 in-stock products… overstated by up to that amount" — computed in the same pass that builds the figure, so it self-adjusts and falls silent when the data is complete. Rendered with `.ss-help` (contrast measured 8.28:1 light, 8.25:1 dark; `border-inline-start`, so it flips for RTL), translated in both languages, and pinned by `tests/Feature/Merchant/FinanceInventoryValuationTest.php`.
  **Everywhere else the row still stands.** No report screen and no export carries a caveat, and the 12-key `MetricCaveat` vocabulary built for exactly this purpose still has **zero consumers** outside `app/Support/Metrics/` and `tests/` — measured 2026-11-17. `COUPON_REDEMPTION_UNRELIABLE` is marked BLOCKING ("This figure is not authoritative", by owner instruction pending P4-F134/F135) and nothing renders it.
  **BOTH OF THOSE SENTENCES ARE NOW STALE. RE-MEASURED 2026-11-30, with comments stripped by PHP's own tokenizer for the PHP files and by a `{{-- --}}` strip for the Blades.** `MetricCaveat::all()` returns **17** keys, not 12. It is referenced in CODE by **five** files outside `app/Support/Metrics/` — `ReportFigureNote`, `CustomerMoneyTiles`, `StoreThreeSixty`, `StoreFinanceController` and `finance/index.blade.php` — so "zero consumers" is refuted. **And the honest form of that figure is worth more than the figure:** a RAW grep answers **twenty** files, and FIFTEEN of those hits are comments and docblocks *about* the vocabulary, including six `reports/*.blade.php` whose code contains no caveat reference at all. This row's own first draft of this paragraph quoted the raw twenty — CLAUDE.md §3's census-reads-comments trap firing on the census that measures it, for the ninth recorded time.
  **FIVE IS NOT A SHORTFALL, AND IT IS NOT THE FINISHED SHAPE EITHER.** The report screens and the six report exports do carry their caveats, and they get them from `ReportFigureNote` — one consumer class feeding many surfaces, rather than a `MetricCaveat` reference per view. But `GAP-152` records, correctly, that `ReportFigureNote`'s per-figure static composites are still "the per-view shape this gap asks to replace", and its next action is to fold them into the carrier so the sales and order exports derive their disclosure from a caveat list; that remains open and is `GAP-152`'s, not this row's. What is refuted here is only the sentence "zero consumers". Gated by `ReportScreensShowTheirCaveatTest` (both languages, and asserting the sentence comes from the vocabulary rather than from prose), `ReportExportsCarryTheScreensCaveatTest`, and `CaveatCarrierReachesEverySurfaceTest`, which asserts every caveat a figure attaches is stated on `/finance`, `/analytics`, `reports/finance_report` and in the `/analytics` export, in Arabic too. `GAP-152`'s carrier — `App\Support\Metrics\CaveatedFigure`, whose `hint()` is DERIVED from `caveats()` so no call site can omit one — is what closed it.
  **WHAT WAS STILL OPEN, MEASURED THE SAME DAY, IS THE WORD "BLOCKED" IN THE REQUIREMENT.** `isAuthoritative()` and `isBlocking()` had **no consumer anywhere** outside `app/Support/Metrics/` — **0** code occurrences across `app/` and `resources/views/` with comments stripped, the seven raw view hits for "authoritative" being unrelated English prose. Measured by rendering the real components through the real Blade compiler: `CaveatedFigure::of('5', 'last 7 days', [COUPON_REDEMPTION_UNRELIABLE])` was **accepted**, and `<x-ss.figure>` rendered it as `<span class="ss-stat__value" aria-describedby=...>5</span>` with the disqualification as one muted `.ss-stat__hint` sentence among however many the figure carried — byte for byte the markup of a trustworthy tile. So "§9 is blocked" was recorded in a constant and not implemented: the one live consumer, `MerchantAnalyticsFigures::redemptions()`, withholds the number by hand, which is the per-view decision the carrier exists to abolish. **FIXED 2026-11-30:** `CaveatedFigure::build()` now refuses a blocking caveat beside a non-null value, naming the caveat and the honest `null` state; `statedAs` cannot launder it either. Nothing in `app/` constructed that shape, so no figure in the product changes today — what changes is that the next surface cannot. Pinned in both directions by `tests/Unit/Metrics/BlockedFigureCannotPrintAValueTest`.
  **And the mechanism that was supposed to carry the caveats cannot display them.** `<x-ss.stat>` renders its `hint` inside `<span class="ss-visually-hidden">`, which `store-syria-ds.css:2238-2246` clips to 1×1 with no hover or focus reveal — verified by hand. Ten `:hint=` usages sit on that component across six files; nine are precisely Phase 05's "this is not payments received, and not profit" sentences, so that work was invisible to every sighted merchant. **FIXED by P5-11 (2026-11-17)** -- the hint now renders as a visible `<p class="ss-stat__hint">` associated with the figure by `aria-describedby`, measured at 5.98:1 light and 7.18:1 dark in all four language/theme combinations. The three sibling components all render their hint visibly, and no test pins the difference as intended.
- **Gap:** **Re-measured 2026-11-30, and three of the four items this line carried are closed.** The `<x-ss.stat>` defect is fixed and pinned; `MetricCaveat` has five code consumers outside its namespace, feeding the report screens and their six exports, which do carry their caveats. The blocking/qualifying distinction is closed in the carrier as of 2026-11-30. **What remains is not display plumbing:** the figures a merchant reads that have no DEFINITION to attach a caveat to (`P05-03`(c)), the five §1–§10 metrics that reach no surface (`P05-02`(2), `D-N35`), and the `FLOAT_PRECISION` sentence whose stated basis is refuted and whose withdrawal is the owner's (`GAP-287` / `J24`) — a caveat that overstates is its own trustworthiness defect.
- **Evidence:** docs/development/phase-5/PHASE-05-MKT-ANA-MEASUREMENT-2026-11-17.md §4 and §5.1; tests/Feature/Merchant/FinanceInventoryValuationTest.php; **and, for the 2026-11-30 re-measurement:** `tests/Unit/Metrics/BlockedFigureCannotPrintAValueTest`, `tests/Unit/Ui/StatHintIsVisibleTest`, `tests/Unit/Ui/CaveatedFigureRendersItsCaveatsTest` (which renders the carrier path in Arabic as well as English), `tests/Feature/Metrics/CaveatCarrierReachesEverySurfaceTest`.
- **Responsible:** Phase 05 (P5-10 delivered the first two; P5-11 delivered the `<x-ss.stat>` repair; P5-3/P5-8 delivered reports and exports; the remainder is `P05-03`, `D-N35` and `J24`)
- **Next action:** **The "fix `<x-ss.stat>` first" instruction this line carried is DISCHARGED — measured 2026-11-30 by rendering the component both ways through the real Blade compiler: with a hint it emits `<p class="ss-stat__hint" id="ss-stat-hint-…">` and `aria-describedby` on the value, and without one it emits no hint element at all; `ss-visually-hidden` appears nowhere in the output.** It landed with P5-11 and this row's own Actual behaviour already said so, so the line was self-contradictory rather than wrong. Next: `P05-03`(c)'s undefined figures, then `D-N35`, then `J24` — none of which is display plumbing.

### `P05-05` — P5-3 ReportController predicate replacement

**Status: PARTIALLY IMPLEMENTED** *(re-measured 2026-11-24; every figure in the previous text was stale)*

- **Requirement (original wording / faithful reference):** "Point the existing report surfaces at the P5-2 metric layer, one surface at a time, with a before/after figure recorded for each. This changes numbers merchants currently see — every surface needs its delta stated, not just its code changed."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2, slice P5-3; §1 "REUSE THE SURFACE, REPLACE THE PREDICATES"`
- **Owner decisions:** None found. The owner instruction 'Do not reuse SUM(orders.final_price) as settled revenue merely because existing reports do' is quoted in PHASE-05-METRIC-DEFINITIONS.md and is not yet honoured in code.
- **Expected behaviour:** Each report surface reads a defined metric instead of an unfiltered SUM, and the change in the figure a merchant sees is recorded per surface.
- **Actual behaviour (re-measured 2026-11-24 — the text here said "Unchanged" and carried three figures that are no longer true):**
  **Begun, not finished.** `ReportController` reads a defined metric for money on the sales report: `FinanceLedgerFigures::forStore($storeId, $currencyCode, $window, $periodLabel)['payments']` at :644, over the window the report is answering, and again at :800 for the figures block. `MetricWindow` builds the chart period at :530-572 and `WalletEntitlementFigure` the wallet figure at :814. `HomeController`'s `$total_revenues` is no longer an unfiltered fulfilment-only sum either: at :426-435 it reads a metric result, folds the unrecorded-currency bucket with `assumingUnknownCurrencyIs()` and takes `totalIn($storeCurrencyCode)`. The cited line `:319` no longer exists.
  **AND THE OLD MEASUREMENT METHOD IS NOW SATISFIED BY PROSE, which is worth more than the figure it produced.** `wc -l` is **4489**, not 3660. `grep -c payment_status` is **2**, not 0 — and BOTH occurrences are inside comments (:738, :745), prose about the very row that counted them. CLAUDE.md §3 names this failure mode: "a census that reads comments can be satisfied — or broken — by prose about the thing it measures". A future re-trace of this row must strip comments (`Tests\Support\StripsSourceComments`) before counting anything.
  Surfaces re-pointed since the previous text, each with its own commit and tests: `Payments received` on the sales report (ANA-005); the sales-by-product report, which was adding foreign currencies together (P5-R7-A); Top Category and Top Brand (ANA-TOP); period filters on the five genuinely unfiltered report screens (ANA-002 / `GAP-221`); and the six export handlers, matched to their on-screen twins.
- **Gap:** ~~The **before/after figure record per surface**~~ — **DELIVERED 2026-11-30**: `docs/development/phase-5/PHASE-05-P5-3-SURFACE-DELTA-RECORD.md`, with the deltas recomputed on every run by `tests/Feature/Analytics/RepointedSurfaceDeltaRecordTest` rather than written down, because a prose delta cannot fail and a surface silently re-pointed BACK to an unfiltered sum would leave every written number intact. Three surfaces carry a measured pair of numbers; two carry an executable invariant and say why no pair is recoverable. **What remains:** the surfaces still computing money over every order in the window whatever its payment state — the 53 of 70 inventoried surfaces that depend on an unresolved ledger question are unchanged in number, because none of the work above touched one of them.
- **Evidence (executed 2026-11-30):** `tests/Feature/Analytics/RepointedSurfaceDeltaRecordTest` — 4 cases, 46 assertions. Each delta is shown to be non-vacuous by a mutation of the thing it measures, run and restored one at a time: dropping the `paid_at` window predicate in `CollectedCustomerPayments` reddens surface 1; suppressing the no-overlap refusal in `FinanceLedgerFigures::narrow()` reddens surface 2; blanking the order currency in `DimensionPeriodRevenue::forOrders()` reddens surface 3.
- **Responsible:** Phase 05 (P5-3), gated on P5-2
- **Next action:** **The "record the before/after delta for the five surfaces already re-pointed" instruction is DISCHARGED** — see the record above, which also states, with the measurement, which of the five could not be given a pair of numbers from the current tree and why. Next: continue surface by surface, and the remaining 53 wait on D1/D2. One measured fact changes the order of that work: every surviving inline accumulation in `ReportController` is inside a handler the suite cannot execute (`P05-02`'s re-measured clause (1)), so the next step there is a `tests/Support/Security/bin/` script, not a test. P5-2 exists; `app/Support/Metrics/` holds 34 classes.

### `P05-06` — P5-4 Merchant analytics dashboard

**Status: PARTIALLY IMPLEMENTED** *(re-traced 2026-11-22; this row read NOT IMPLEMENTED and said "the entire slice" was missing)*

- **Requirement (original wording / faithful reference):** "Sales, orders, conversion and customer insight, bilingual (AR RTL / EN LTR), contrast-checked in light and dark, permission-gated and tenant-isolated. Built on P5-2 only."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2, slice P5-4; CLAUDE.md §4 "merchant analytics"`
- **Owner decisions:** None for what is built. **Open: `D-N32`** (what conversion counts), and `D-N21`, `D-N22` already on the register.
- **Expected behaviour:** A merchant opens one analytics dashboard showing trustworthy sales, order, conversion and customer figures, in Arabic or English, correct in light and dark.
- **Actual behaviour:** *Measured 2026-11-22 by an adversarial review instructed to REFUTE the claim that this row was already done (frozen at `d60fed3a`). A ✔ marks what was then re-verified by hand against the code at this head; the rest is the review's own execution or reading, reported as such.* **The dashboard exists.** `/analytics` (`MerchantAnalyticsController` → `MerchantAnalyticsFigures`), gated by `ReportPermission`, with a period control, saved periods, scheduled exports, alert thresholds and a CSV download. Its tiles are Orders, Page views, Conversion, Buyers, Repeat purchase, Payments received, Estimated gross profit and Coupon discounts given, with four breakdowns. **Against the requirement's own clauses:** **SALES — the period control does not reach the money ✔.** `MerchantAnalyticsFigures` calls `FinanceLedgerFigures::forStore()` with no window, so *Payments received* and *Estimated gross profit* read "all time" while every other tile follows the period chosen. Each is labelled with the period it covers, so nothing is false; it is not what a period control implies. D1 Option A already governs the intersection and the sales report already does it. **BILINGUAL — an Arabic merchant meets English ✔:** the sentence for a period whose START was moved to today has no Arabic, and the scheduled-exports table prints a raw period key, a raw outcome code and an unlocalised date. **BUILT ON P5-2 ONLY — not met for half the screen.** Orders, Page views, Conversion, Buyers and all four breakdowns are direct reads of `orders` and the visit log inside the figures class; only four tiles go through P5-2 objects. The plan's later data-basis table names those tables as sources, so this is a deviation the plan half-records and nobody has dispositioned. **CONVERSION — the numerator is every order at the store**, point-of-sale and manually entered ones included; ten page views, one storefront order and four point-of-sale orders read 50%. The owner has not ruled on what conversion counts (`D-N32`). **CONTRAST — no committed record.** The review's scratch render found no text below WCAG AA in either theme or language; that is uncommitted, covers no hover, focus or error state, and is not acceptance. **CLOSED THE SAME DAY:** the screen's own Download button ignored the period on screen — fixed, with tests that follow the link; and three of the eight hand-written store predicates were held by no test — a whole-screen isolation sweep now holds all eight, each proven by removing it.
- **Evidence:** `tests/Feature/Analytics/` (181 tests executed 2026-11-22), including `MerchantAnalyticsTenantIsolationSweepTest` (8 mutations, one per store predicate, all caught) and five tests in `AnalyticsPeriodFilterTest` that read the download link out of the rendered page.
- **Delivered — `P5-R15` and the Arabic gaps are CLOSED; re-verified by execution on 2026-12-01 rather than taken from the commit message.**
  **THE MONEY TILES FOLLOW THE PERIOD (`cd1fa46c1`), and the shape of the fix is the part worth reading.** `MerchantAnalyticsFigures::forStore()` takes a `$moneyFollowsThePeriod` flag that is **a separate signal from the period itself**, because one nullable period cannot answer both questions on this screen. `AnalyticsPeriod::fromRequest([])` falls through to `last_30_days`, so resolving a period unconditionally would narrow every existing reader's money **without being asked** — the identical trap the sibling finance report had already been fixed for (`FinanceReportPeriodTest`). And `analytics_report_schedules.period_key` is `string(32)` NOT NULL, so every saved schedule row holds a concrete preset whether or not a merchant ever chose one: a stored row is **not evidence of a choice**, and `ScheduledReportRunner` therefore passes `false` and says so at its call site, so a recurring e-mail set up months ago does not silently change its figure. Nothing re-implements the clamp: `FinanceLedgerFigures::narrow()` still owns clamping a request to the ledger's verified coverage, re-spelling the label as the span it really read, and refusing in words a period ending before the records begin. **The change of meaning is stated on screen, not just in the code** — `<x-ss.stat>` makes `period` a required prop and each money tile prints its own, so a narrowed tile says which days it read and an unnarrowed one says "from 2 November 2026", the ledger-coverage start.
  **THE THREE TABLE VALUES AND THE MISSING SENTENCE ARE TRANSLATED.** Measured against the shipped files on 2026-12-01: the scheduled-exports table prints the period through `$periodOptions[$schedule->period_key]` (the same words the period control uses) with a custom range rendered as two dates, the outcome through `$scheduleOutcomes[$schedule->last_outcome]`, and the run time through `->locale(app()->getLocale())->isoFormat('D MMMM YYYY')` with the clock in an explicit `dir="ltr"` span; and all three `AnalyticsPeriod` clamp notes — both "moved to today" sentences and the "shortened to the most recent :count days" one — carry Arabic in `resources/lang/ar.json`.
  Evidence: `php artisan test tests/Feature/Analytics/AnalyticsMoneyFollowsTheChosenPeriodTest.php` — **10 passed, 27 assertions**, which covers both directions (a chosen period narrows; no period asked for leaves the figures unchanged), the *All time* option **not** counting as a period, a saved period counting as one, the stored-schedule case, the runner's explicit flag, the rendered screen in both states, and the export following the same rule as the screen.
- **Gap:** **What is left is evidence and decisions, not behaviour.** Definitions or an explicit disposition for the figures not built on P5-2; committed AR/EN × light/dark evidence (the review's clean render was a scratch run, covers no hover, focus or error state, and is not acceptance); a MySQL harness for the screen's own GROUP BY and LIKE reads, which have run on SQLite only. `D-N32` (conversion), `D-N21` and `D-N22`. Not accepted by anyone.
- **Responsible:** Phase 05 (P5-4), gated on P5-2
- **Next action:** **`P5-R15` and the translation half are DISCHARGED — do not redo them; the block above is the executed evidence.** Next is the four-combination AR/EN × light/dark evidence, committed and with the `APP_DEBUG`-off setting stated; then a MySQL harness for this screen's GROUP BY and LIKE reads in `tests/Support/Security/bin/`. `D-N32`, `D-N21` and `D-N22` are the owner's and must not be answered here.

### `P05-07` — P5-4 Conversion

**Status: PARTIALLY IMPLEMENTED** *(re-measured 2026-11-22)*

- **Requirement (original wording / faithful reference):** "conversion" is named as part of the merchant analytics dashboard (P5-4) and in the owner scope statement: "merchant analytics, platform reporting, sales and order metrics, conversion and customer insight..."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2 (P5-4) and §5`
- **Owner decisions:** None. The §3 exclusion is an engineering plan statement, NOT a cited owner decision, so it cannot retire this requirement.
- **Expected behaviour:** A merchant sees a conversion figure — visitors or sessions against orders — they can act on.
- **Actual behaviour:** **A conversion figure ships, and this row said none existed because it searched for the wrong name.** The previous text rested on `grep -rln 'conversion_rate\|conversionRate' app/` returning nothing. The method is `MerchantAnalyticsFigures::conversion()` -- the `GAP-229` pattern, and one of that row's own four listed instances. The `Conversion` tile is on `/analytics` (P5-5): orders in the period divided by storefront page views in the same period, to two decimals; no figure and the reason when there are no page views; a stated explanation when orders exceed page views; the date page views began to be recorded when the period starts before it; and the change against the earlier period in percentage POINTS, withheld when that period has no page views or straddles the coverage date. Defined in `PHASE-05-METRIC-DEFINITIONS.md` §13 on 2026-11-22, which `MetricDefinitionsAreDocumentedTest` ties by reflection to the method and to its verification tests (`MerchantAnalyticsFiguresTest`, `ConversionBaselineTest`, `VisitCoverageStartTest`).
- **Gap:** **The figure divides by PAGE VIEWS, and the expected behaviour above names VISITORS OR SESSIONS.** It is neither, and says so on the tile every time. So the requirement as worded is not met; an honest approximation of it is delivered. Separately, it is a ratio of two counts and not a funnel: no visit row is linked to an order row, so conversion by stage, device, source or campaign is not derivable from this schema.
- **Responsible:** Owner, for whether page-view-based conversion satisfies the requirement; then Phase 05 or a later phase for anything further
- **Next action:** The ONE question is now on the owner's register as **`D-N32`**: accept the page-view basis as shipped, ask for a visitor- or session-based figure instead, or withdraw the tile until one exists. A visitor-based or funnel figure needs an order to carry the identity of the visit that produced it -- a persistent schema change, and so the owner's decision. Do not build either by inference.

### `P05-08` — P5-4 Customer insight

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "customer insight" as part of the merchant analytics dashboard, and "customer insights" in the Phase 05 scope statement.
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2 (P5-4) and §5`
- **Owner decisions:** None found.
- **Expected behaviour:** A merchant sees who their customers are and what they are worth, on figures they can trust.
- **Actual behaviour:** Pre-existing surfaces partly deliver this and all of them are untrustworthy by the phase's own standard. ReportController::index computes new/returning customer and guest counts per period, store-scoped. Api/DashboardController serves a customer list with lifetime spend as SUM(orders.final_price) per customer (inventory rows: ':6417-6420' and ':8661-8667'), which the inventory marks dependent on F124, F126 and F127 — 'total spend counts cancelled, unpaid and refunded orders'. No Phase 05 work.
- **Gap:** One item, and it is an OPEN OWNER DECISION rather than an owner-approved deferral — **and since 2026-12-01 it is the only one, the definition half having closed (see the delivery block below):** `Total Spend` and the admin API's `total_spend` still carry their shipped meaning and are not repointed at the ledger, because doing so would silently change which customers a live saved segment returns and would change a public API key the shipped Flutter app reads. Five money-bearing customer surfaces now carry `collected` and `retained` beside an order-value figure that says what it is; the order-value figure itself is unchanged by owner decision Option A (`app/Models/Order.php:731-734`), which forbids a predicate on `orders`. A sixth surface would now fail the Unit suite. Evidence: `CustomerMoneySurfacesTest` and `CustomerMoneyFigureCensusTest`, 37 tests / 5303 assertions.
- **Responsible:** Phase 05 (P5-4), gated on P5-2
- **Delivered 2026-12-01 — the DEFINITION and the WEB surface. The Flutter half is specified and handed over, not built here.**
  **THE QUESTION HAD NO ANSWER ANYWHERE, AND THAT IS WHAT WAS MISSING — not a computation.** Both quantities already shipped (`CustomerLedgerMoney::collected()` and `::netRetained()`, §15), yet **nothing on any of the four surfaces used the words *lifetime value***. So a merchant asking what a customer is worth landed on **Order Value** — `SUM(orders.final_price)`, which counts cancelled, refunded and never-paid orders in full — because that is the figure that LOOKS like a lifetime total. `ANA-008` is open against exactly that shape: a figure whose definition a reader cannot reach.
  **§15.3 NOW DEFINES IT, AGAINST §2 AND EXPLICITLY NOT §1, and it is NOT a new metric.** Customer lifetime value is §15's `collected` figure read over an unbounded window — §2's inclusion rule applied to one person — machine key `customer_collected_payments`, labelled *Payments collected*. **Inventing a computation would have been the wrong answer**, and §15's closing line was not stale: what it declines to build is a **predicted** lifetime value (a forecast, a discount rate, a churn probability, a margin assumption), which is a business choice §11 leaves to whoever is entitled to make it; what `P05-08` asks for is which **recorded** quantity answers the question, and that one exists. §15.3 also states why `collected` and not `retained`: `retained` (§6) excludes completed reversals, so it answers *what did the business keep* — a question about the business — while `collected` answers *what did this person pay*, which is what lifetime value is.
  **THE WEB SURFACE IS REPOINTED BY SENTENCE, AND NO VALUE MOVED.** `CustomerMoneyTiles::lifetimeValueHint()` makes the collected figure say that it covers all time and that it is the lifetime-value figure; `::spendHint()` — the one sentence all four surfaces print under *Order Value* — now **names** it. The second half is the one that closes the row: naming the collected tile while leaving Order Value silent would still send anyone looking for *what is this customer worth* to an order-value total, because Order Value is the figure a merchant reaches for first. Both sentences are bilingual (ar/en) and both are rendered, not screen-reader-only. **`total_spend`, the saved segments that filter on it and the admin API's `total_spend` key all keep their shipped meaning and their shipped values** — repointing them would change which customers a live saved segment returns without a merchant being able to see that it had, which is this row's own stated reason, and the API key is a public contract.
  **THE FLUTTER CHANGE, SPECIFIED HERE AND NOT BUILT: NO `api/admin` ROUTE WAS ADDED OR CHANGED, deliberately.** A public API contract change is the owner's. Nothing new is needed on the server — the figure the app must read **already ships**, added by `GAP-156`:
  - **Endpoint:** `GET api/admin/customerlist` (`Api\DashboardController::CustomerList()`), and `GET api/admin/customer/orders` (`::getCustomerOrdersApi()`). Both are inside `routes/api.php`'s single `Route::prefix('admin')->as('admin.')->group(...)`, both carry `custom.auth` and `AdminApiLog`.
  - **Shape:** each customer row carries a `ledger` object beside the existing `total_spend` and `aov`, built by `DashboardController::customerLedgerPayload()`. Its keys, all eight present in **both** branches: `available` (bool), `payments_collected` (string or `null`), `net_retained` (string or `null`), `period` (string, reads *all time*), `attribution` (`direct` / `billing_email` / `none` / `unresolvable`), `payments_collected_note`, `net_retained_note`, `order_value_note`.
  - **The change:** render **`ledger.payments_collected`** as the customer's lifetime value, with `ledger.payments_collected_note` as its caveat and `ledger.period` as its period. Keep `total_spend` if it is shown, but label it *Order Value* and print `ledger.order_value_note` with it — that string now names the lifetime-value figure, so the app needs no wording of its own.
  - **`null` IS NOT ZERO and must never render as `0.00`.** `available: false` means a figure had to be withheld (no ledger row for the customer's orders, or real amounts in more than one currency, which are listed in the note and never added). `available` is `false` whenever **either** figure is unreadable, so an app showing one and hiding the other would invite them to be read as a pair when only half is known.
  - **One attribution mismatch to render rather than hide:** these two endpoints attribute `orders`/`total_spend`/`aov` by `customer_id` alone, while the ledger figures follow `Customer::ownStoreOrders()`, which falls back to matching unattributed orders on the billing e-mail for a customer with none of their own. So a row can legitimately read `orders: 0` beside a non-zero `payments_collected`; `attribution: "billing_email"` says so and the note explains it. Which rule is right is a product question, not a correctness one.
  Evidence: `CustomerMoneySurfacesTest` — 4 new cases, 13 assertions, including the **rendered** collected tile on a customer whose figure is readable (so the hint sits on a number and not on a refusal) and the customer timeline driven **over HTTP** as a merchant holding `Show Customer`; `tests/Support/bin/mutate-p0508-lifetime-value.py` — **7 mutations, 7 caught, 0 survived**. One of those seven is the reason the timeline case asserts two sentences separately: its first form matched `lifetime value` page-wide and **survived** a mutation stripping the sentence from the collected figure, because the Order Value caveat carries the same two words and renders on the same page. `php artisan test tests/Feature/Customers/ tests/Unit/Metrics/` — **139 passed, 6545 assertions**.
- **Next action:** **The definition and the web surface are DISCHARGED — do not redo them.** What is left is the **Flutter** change, specified verbatim in the block above and belonging to the Flutter lane; and the OPEN OWNER DECISION this row's gap already states — whether `Total Spend` and the admin API's `total_spend` should be repointed at the ledger, which would change which customers a live saved segment returns and change a public API key the shipped app reads. Engineering has taken the non-destructive half (the figure is named where a merchant reads it) and will not decide that one.

### `P05-09` — P5-5 Campaign management

**Status: PARTIALLY IMPLEMENTED** *(re-traced 2026-11-22)*

- **Requirement (original wording / faithful reference):** "Campaign *management* is not blocked; campaign *outcome measurement* is." Campaign management is named in the Phase 05 scope statement and in CLAUDE.md §4 ("campaigns").
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2 (P5-5) and §5; CLAUDE.md §4`
- **Owner decisions:** None found. **Open: `D-N37`** — which surface is the supported campaign-management surface; `D-N27` and `D-N30` bear on it.
- **Expected behaviour:** A merchant can create and run campaigns from a supported surface.
- **Actual behaviour:** *Measured 2026-11-22 by an adversarial review instructed to REFUTE the claim that this row was already done (frozen at `d60fed3a`). A ✔ marks what was then re-verified by hand against the code at this head; the rest is the review's own execution or reading, reported as such.* **NO MERCHANT CAN CREATE OR RUN A CAMPAIGN FROM ANY SUPPORTED SURFACE TODAY.** Two capabilities exist and neither is reachable: the vendored Campaigns module registers no route on a default install ✔ (0 of 1,496; it loads only from an `add_on_managers` row and no seeder writes one), and the first-party Lynomia campaign surface is routed but disabled and held by `D-N27`. Phase 05's own *Campaign traffic* panel counts landings and lets nobody create anything. **WHAT THE NAMED MODULES ARE was never reconciled with the requirement.** Campaigns is a PAID PLACEMENT on the platform's landing page, which the operator prices, approves and declines; Marketing is a business-card and contacts module; BoostSales is an upsell popup whose resource handlers are empty stubs. Whether paid landing-page placement is "campaign management" has never been asked — `D-N37`. **THE INVENTORY THIS ROW ASKED FOR IS HALF DONE, AND WHAT IT FOUND IS NOT SAFE.** The route manifest classifies only ANONYMOUS module routes; the authenticated ones — 62 of Marketing's 76 — were left unread by design. Driven with the modules loaded, the review found tenancy and authorization defects in Campaigns and in Marketing. **Two were already on the security queue as read-but-not-executed (`P1-SEC-69`, `P1-SEC-76`); the rest are deliberately not described here or there until they are fixed.** They are being guarded from first-party code, since vendored code is not edited. They matter only where a module is enabled, and whether any is enabled in production cannot be read from this repository. **PLAN GATING:** none of BoostSales' 11 routes carries the plan check, and 45 of Campaigns' 81 sit outside its gated group. **USABILITY:** a merchant cannot edit or delete a campaign — the resource routes are registered and the controller defines only index, create and store.
- **Evidence:** `php artisan route:list` on this checkout; `docs/development/phase-5/PHASE-05-MKT-ANA-MEASUREMENT-2026-11-17.md`; `docs/security/P01-SECURITY-WORK-QUEUE.md` (`P1-SEC-69`, `P1-SEC-76`).
- **Gap:** No reachable surface; no decision about which surface is the supported one; an unfinished and unsafe module inventory; and no written reuse-or-wrap recommendation, which is what the inventory exists for. **Scope note:** the plan's P5-5 slice was later rewritten so that it no longer contains the campaign-management sentence and is marked complete on a coupon tile; this row keeps the requirement, because no owner decision retired it.
- **Responsible:** Phase 05 (P5-5)
- **Next action:** Guard the executed module defects first (security). Finish the authenticated-route inventory for the three modules. Then write the reuse-or-wrap recommendation and put `D-N37` to the owner with it.

### `P05-10` — P5-5 Coupon and promotion analytics

**Status: OWNER DECISION REQUIRED**

- **Requirement (original wording / faithful reference):** Owner instruction, quoted verbatim: "Review P4-F134 and P4-F135 before using coupon-redemption records as authoritative data." The metric document marks coupon redemption "BLOCKED AS AN AUTHORITATIVE FIGURE, by instruction" and the plan says "Until those are resolved, coupon redemption is reportable only with its two-directional error displayed."
- **Source:** `docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md §9; docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2 (P5-5)`
- **Owner decisions:** The owner instruction to review F134/F135 first is quoted verbatim in the metric document; no record of that review exists.
- **Expected behaviour:** Coupon and promotion performance is reported only once redemption records are known to be accurate, or else with its error stated on the screen.
- **Actual behaviour:** Not built, and the owner-mandated review has not happened. P4-F134 (ordersave may record no redemption at all — under-counts) and P4-F135 (a refused coupon still writes order_coupon_details and user_coupons — over-counts) are both recorded as open in the metric document and in PHASE-04-FINAL-REPORT.md §8. Both errors are unquantified. Pre-existing surfaces already present coupon money with no caveat: ReportController's coupon total, app/DataTables/UserCouponDataTable.php's Amount column.
- **Gap:** The owner's required review of F134/F135 has not been performed or recorded, so no coupon figure can be made authoritative, and the existing uncaveated coupon totals keep shipping.
- **Responsible:** Owner review of P4-F134 / P4-F135, then Phase 05 (P5-5)
- **Next action:** Put F134/F135 to the owner as a decision; until then do not build a coupon-redemption report, and consider caveating the existing coupon totals.

### `P05-11` — P5-9 Loyalty

**Status: PARTIALLY IMPLEMENTED** *(corrected 2026-11-30: the metric and the merchant surface shipped 2026-11-29, which is what the Gap line asked for)*

- **Requirement (original wording / faithful reference):** "loyalty" is named in the owner-derived Phase 05 scope in two places: CLAUDE.md §4 ("campaigns, loyalty, reports and trustworthy analytics") and the plan's own scope statement ("...coupon and promotion analytics, loyalty, retention, marketing performance..."). PHASE-04-FINAL-REPORT.md §8 repeats it: "Phase 05 is Marketing & Analytics ... campaigns, loyalty, reports and trustworthy analytics."
- **Source:** `CLAUDE.md §4; docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §5; docs/development/phase-4/PHASE-04-FINAL-REPORT.md §8`
- **Owner decisions:** None. No owner decision deferring or descoping loyalty was found anywhere in the repository.
- **Expected behaviour:** A loyalty capability — points, rewards or tiers — exists for merchants and is measurable.
- **Actual behaviour:** NOT MEASURABLE, which is the half of this requirement that is still open. The metric document defines no loyalty metric and no merchant-facing loyalty surface exists. **The slice gap is closed:** loyalty was carried by none of the plan's original eight slices (P5-1…P5-8) and appeared only in the §5 prose scope statement; **`P5-9 — Loyalty` was added to the plan on 2026-11-17** rather than deferred, so the plan's slice list is now P5-1…P5-9. The underlying capability does exist and has now been measured (`PHASE-05-MKT-006-REWARD-REVERSAL.md`): the vendored `packages/workdo/RewardClubPoint` earns and redeems points, **one** listener (`AddRewardClubPointLis`) is its only writer, and `app/` holds **zero** writes to `customers.total_club_point` — all 11 first-party references are reads that spend the balance. Those eleven spend paths shared one copy-pasted expression that threw `DivisionByZeroError` during payment confirmation whenever `reward_points` was absent or 0; that is fixed in `App\Support\Money\RewardPointDiscount` with the arithmetic proved unchanged on every configured input. No loyalty *metric* or merchant-facing loyalty surface was built.
- **Gap:** The measurable loyalty capability. **The omission from the slice list is CLOSED, and this line said otherwise for nine days while the paragraph above it said the opposite — corrected 2026-11-26.** `P5-9 — Loyalty` was added to the plan on 2026-11-17 and the *Actual behaviour* paragraph has recorded that ever since; this Gap line and the section heading both kept the pre-2026-11-17 reading, so the row contradicted itself in two places and the heading was the only one of the sixteen Phase 05 rows carrying no slice prefix. Found by the workstream writing `P05-24`'s report, which compared the matrix's headings against the plan's slice list instead of against each other. **That is the accounting rule working, not failing** — the requirement was never lost, only its bookkeeping lagged. What remains open is the capability: no loyalty metric and no merchant-facing loyalty surface exists.
- **Recovered decision IDs now traced here:** **`MKT-005`** (loyalty points, VIP and referrals, with a transaction log) — **PARTIAL**: points and the `RewardClubPoint` transaction log exist; VIP tiers and referrals were not located and remain open, see `GAP-191`. **`MKT-006`** (reverse rewards on cancellation and refund) — **NOT MET**, measured: the module contains no cancel, refund or reversal handling at all, so a shopper keeps the points for an order that was cancelled or refunded and can spend them on the next one. Recorded as not met, **not** deferred — per CLAUDE.md §4.1 an engineering report deferring something is not an owner decision. **Update, 2026-11-18 (D6 stage 1, `GAP-203`):** the redemption thresholds and the programme switch are now enforced server-side at the quote and at the WhatsApp / Telegram writer, and a refusal reaches the event so a shopper's points are not spent for a discount they did not get. **The gateway-return handlers are not covered** (a shopper who starts a checkout as one customer and returns as another is priced from one and debited from the other — `GAP-214`, an owner decision), so `MKT-005` stays **PARTIAL** and D6 is not closed.
- **Delivered on the branch, 2026-11-29 — THE MEASURABILITY HALF IS BUILT AND THIS ROW'S STATUS LINE IS DELIBERATELY NOT CHANGED.** The gap sentence above — *"no loyalty metric and no merchant-facing loyalty surface exists"* — is now false of this branch: `app/Support/Metrics/LoyaltyPointActivity.php` + `LoyaltyPointFigures.php` compute six figures over `loyalty_point_transactions` (movements, customers whose balance moved, points awarded, net change, times points were spent, changes with no recorded cause), and `MerchantAnalyticsFigures::loyalty()` renders them as the **Loyalty points panel on `/analytics`**, in both languages, in the CSV export through `AnalyticsExportRows::build()`. Written up as **§17 of `PHASE-05-METRIC-DEFINITIONS.md`**, cited by `LoyaltyPointActivity::definition()` and pinned in both directions by `MetricDefinitionsAreDocumentedTest`. Evidence: `LoyaltyPointActivityMetricTest` (12) + `LoyaltyPanelTest` (12), with **16 mutations, each reddening only its own case** (6 metric, 7 surface — one of which removes the panel and must redden all twelve — and 3 over the document pairing). **Three quantities are reported as NOT DERIVABLE rather than inferred, which is the substance of the slice:** gross points redeemed (the vendored redemption branch *replaces* the balance instead of debiting it, so one observed movement is the net of a spend and an award — §17.1), the money value of any point (the discount rate is read from the store's settings at checkout and recorded against no movement), and total points outstanding (the balance column is vendored and `LoyaltyReconciliation` already refuses to sum it). `MKT-006`, referrals (`J37`) and VIP tiers (`GAP-191`) are untouched, and §17 names each as not built. **The status flip is the integrator's**, not this workstream's: `MasterPlanTraceabilityCountsTest` ties this row's status to the summary table, the narrative headline, the per-phase table, `CLAUDE.md` §4's *3 of 57* and `PROJECT-STATE.md`, and `CLAUDE.md` is another workstream's file — changing one of the six and not the rest is how a figure goes stale in the direction that bites.
- **Responsible:** Phase 05
- **Next action:** Add a loyalty slice to the Phase 05 plan, or obtain an explicit owner decision to defer it; do not let the slice list stand as the definition of scope. For MKT-006 specifically, four remedy options with their consequences are in `docs/development/phase-5/PHASE-05-MKT-006-REWARD-REVERSAL.md` §3d — all of them change customer-visible loyalty balances, so none was taken. A backfill of historical balances is explicitly out of scope. **For the measurability half: reconcile the six figures above in one change** rather than editing this row's status alone.

### `P05-12` — P5-6 Retention and repeat purchase

**Status: VERIFIED COMPLETE** *(2026-11-20)*

- **Requirement (original wording / faithful reference):** "Derived from `orders` + `customers`, no new events invented. Gate: P5-2 (a repeat-purchase rate computed over unsettled orders is not a retention figure)."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2, slice P5-6; §5 scope statement ("retention")`
- **Owner decisions:** **D1** (historical coverage, Option A) governs the period the surface may claim. Reconciled 2026-11-20: the §3 question of `PHASE-05-FOUR-FIGURE-LABELLING-PROPOSAL.md` that this slice was recorded as blocked on **is** D1, already answered and already implemented in `LedgerCoverage`. No new decision was required and none was asked for.
- **Expected behaviour:** A merchant sees repeat-purchase and retention rates computed over settled orders only.
- **Actual behaviour:** **Metric, surface and written definition all exist.** `app/Support/Metrics/CustomerRetention.php` + `RetentionFigures.php` compute the figures through the P5-2 metric layer; the settled-orders-only gate the plan demands is a constructor flag with its own test contrasting it against the unsettled reading. Customers are identified on `customer_id > 0` alone — deliberately **not** on `is_guest`, because `PaymentService` assigns a real `Customer` id on its guest branch, so an `is_guest` predicate silently dropped identified repeat buyers (found by a mutation that failed to redden). The surface is the **`Repeat purchase` tile on `/analytics`** (`MerchantAnalyticsFigures::retention()`), which measures over `LedgerCoverage::window()` rather than the screen's thirty days — a repeat purchase needs two orders, so a thirty-day window reports every store as less loyal than it is — states its period per D1 (*all time* / *from &lt;date&gt;*), renders *Not available* with the reason when the ledger can vouch for no period, and discloses by count the orders it excluded (guest orders; orders with no financial row). Three tests pin those three behaviours and **three complementary mutations were run**, each reddening only its own case. The metric is now documented as **§12 of `PHASE-05-METRIC-DEFINITIONS.md`**, and `CustomerRetention::definition()` cites it; `MetricDefinitionsAreDocumentedTest` pins every metric's citation to a section that exists and every metric section to exactly one class, in both directions (4 mutations, one of which reproduces this row's own former state).
- **Gap:** None outstanding for this slice. Cohort retention, churn and lifetime value are **not** part of it and are named as not-built in §12, since each needs either a subscription record or an assumption about what counts as churned.
- **Responsible:** Phase 05 (P5-6), gated on P5-2
- **Next action:** None. Not independently accepted — Phase 05 acceptance covers it.

### `P05-13` — Marketing performance reporting

**Status: PARTIALLY IMPLEMENTED** *(re-measured 2026-11-22)*

- **Requirement (original wording / faithful reference):** "marketing performance" is named in the Phase 05 scope statement: "...coupon and promotion analytics, loyalty, retention, marketing performance, bilingual premium dashboards, permissions, tenant isolation and export".
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §5`
- **Owner decisions:** None found.
- **Expected behaviour:** A merchant can see whether their marketing activity produced orders and revenue.
- **Actual behaviour:** **Half built.** A campaign ARRIVALS panel is on `/analytics` (P5-5, `MerchantAnalyticsFigures::campaigns()`): for each `utm_source` / `utm_campaign` pair, the number of storefront requests whose landing address carried that tag -- on screen and in the export, bounded and saying when the bound is reached. Defined in `PHASE-05-METRIC-DEFINITIONS.md` §14 on 2026-11-22 and tied by `MetricDefinitionsAreDocumentedTest` to the method and to `CampaignTrafficTest`. Coupon redemption is authoritative per window (§9). **What a merchant still cannot see is the thing the expected behaviour names:** whether that activity produced ORDERS AND REVENUE.
- **Gap:** **Orders and revenue per campaign are not derivable, and must not be inferred.** Nothing links a visit row to an order row, so "this campaign earned you X" would be an invented attribution. No campaign cost is recorded anywhere either, so cost per arrival and return on ad spend have no inputs. The arrivals panel counts landings -- not people, not sessions, not last-touch -- and says so.
- **Responsible:** Phase 05
- **Next action:** Recorded as BLOCKED ON THE SCHEMA rather than unimplemented, so nobody builds it by joining on a guess: campaign revenue becomes buildable only if an order starts carrying the identity of the visit that produced it. That is a persistent schema change and an owner decision, registered as **`D-N33`**. Marketing performance is therefore P5-5's arrivals panel PLUS a blocked attribution half -- not P5-5 under another name.

### `P05-14` — P5-7 Platform / operator reporting

**Status: PARTIALLY IMPLEMENTED** *(re-traced 2026-11-22; this row read VERIFIED COMPLETE from 2026-11-20)*

- **Requirement (original wording / faithful reference):** "The super-admin view of the same metrics across tenants. Operator-first authorization (`MerchantPermissions::allowsAny()`), never bare `isAbleTo()`." The scope statement names it "platform reporting".
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2, slice P5-7; §5`
- **Owner decisions:** None required for what is built. D1 governs the period a ledger-based figure may claim and is applied. **One question is open and is the owner's** — `D-N31` in `phase-5/PHASE-05-OWNER-DECISION-REGISTER.md`; see *Gap*.
- **Expected behaviour:** The platform operator sees cross-tenant metrics, with authorization that tests operator status before any Laratrust permission check.
- **Actual behaviour:** **Built.** `/platform/analytics` (`PlatformAnalyticsController` → `PlatformAnalyticsFigures` → the P5-2 metric layer), gated by the pre-existing `PlatformOperatorOnly` middleware. **The gate is identity and NOT a permission, and that is the one decision in the slice.** For a cross-tenant screen "operator-first" collapses to operator-ONLY: `ReportPermission`'s second and third limbs admit the tenant owner and any holder of `Manage Reports`, both merchants, and a merchant creates their own roles (`RoleController::store`, reachable with the `Create Role` that the shared `admin` role carries for every self-registered merchant), so a permission name is substantially self-assignable. `config/superadminaccess.php` was considered and not used: it is a 15-name *grantability* control over plan / country / language / module / currency administration, filtered server-side on both role write paths, and widening it to cover reporting would change an unrelated surface to express what `users.type` already says. Three things the data cannot support are refused rather than faked: money is reported **per currency and never summed** (no historical FX record exists in this schema — `currency_rates` holds current rates and nothing stamps a rate onto an order); a cross-store total is dated from the **latest** `verifiedFrom` among the included stores, because a sum is only as covered as its least-covered contributor; and a store whose ledger can vouch for no period is **excluded and counted**, never counted as zero.
  **RE-TRACED 2026-11-22, AND THIS ROW'S STATUS WAS TOO HIGH.** The requirement's words are "the SAME metrics across tenants". Counted against the code rather than read: `MerchantAnalyticsFigures::forStore()` returns **twelve** figure groups — payments, estimated gross profit, orders, visits, conversion, buyers (new and returning), coupon redemptions, retention, devices, referring pages, orders by channel, campaign traffic. `PlatformAnalyticsFigures::forPlatform()` returned **four** — stores, orders, buyers, payments — of which **three** had a merchant counterpart. So for **nine of the twelve** the operator had no cross-tenant view at all: profit, visits, conversion, redemptions, retention, devices, referring pages, orders by channel, campaign traffic. *(Re-measured 2026-11-24: `forPlatform()` now returns **five**, because `f87bb160` shipped retention as *Repeat purchase*, so **four** of the twelve have a counterpart and **eight** lack one. Every other figure in the 2026-11-22 sentence is unchanged.)* Five of those nine already existed on the merchant screen the day this row was closed (commit `20c6d613` — profit, visits, conversion, redemptions, retention), and the row said *"Gap: None outstanding"* without naming them. It had read "the same metrics" as "built on the same metric classes" — true, and the reason the two screens cannot disagree about a number, but a property of the implementation and not what the sentence asks for. Nobody decided to leave them out; the trace did not look.
  **THE PRE-EXISTING OPERATOR DASHBOARD IS REPAIRED (2026-11-22)** — the surface this row used to hand to `P05-05` and call "not claimed by this row". Both of its cross-tenant panels were bare queries older than the metric layer. *Top Selling Store* ranked every store in one list by `SUM(final_price)` whatever its currency, and printed each total in the SIGNED-IN OPERATOR's store's currency; it is now one ranked list per currency on `GrossMerchandiseValue::perStore()`, each amount in its own currency, with a sentence saying what it counts. *Most Popular Store* pulled the store id of EVERY row of the visit log into PHP to count five numbers; it is now one grouped, limited query. Both take a required `MetricScope`. And the page itself answered HTTP 500 for an operator with no store, and signed out — while rendering — an operator whose selected store had been deleted; both repaired.
- **Evidence (executed 2026-11-22):** `tests/Feature/Platform/PlatformAnalyticsScreenTest.php` — **13 tests, 27 assertions** (this row said 9; it was stale). The differentiating case is `test_a_staff_member_holding_manage_reports_is_still_refused`, which first asserts as a premise that the same principal opens `/analytics` with HTTP 200. `tests/Feature/Security/AnalyticsRouteAuthorizationCensusTest.php` (7 tests) holds every `platform/`-prefixed analytics route to `PlatformOperatorOnly`. For the dashboard: `OperatorDashboardTopStoresTest` (11), `OperatorDashboardWithoutAStoreTest` (7), `OperatorDashboardPopularStoresTest` (8), and `OperatorImplicitStoreFinancialGuardTest` (26) with its recorded 500 turned into a requirement as its own note asked. **Mutations: 24 of 24 and 10 of 10 caught**, including dispatching every signed-in user to the operator's handler. Independent `tenant-authz-reviewer` reads of both dashboard changes.
- **Gap:** **(1) FOUR merchant figure groups have no operator counterpart, and EVERY ONE IS BLOCKED** *(was nine, then eight; retention shipped 2026-11-22, then `devices`, estimated gross profit, page views and orders by channel on 2026-11-24 -- so all four that engineering could build are built, and what remains is **3 owner-decision** (`conversion` `D-N32`, `channels` `D-N41`, `campaigns` `D-N42`) **/ 1 data-gated** (`redemptions`). This row cannot move further without an owner answer.)* — listed above; `GAP-162`. **THE CLAIM THAT ALL EIGHT NEED NO POLICY IS REFUTED, and it was mine.** This row and `GAP-162` both said they "can be computed across tenants without inventing policy". A mapping pass on 2026-11-24 -- four readers over the eight figures by data-source group, each map then challenged by an adversarial verifier, all four returning SOUND_WITH_CORRECTIONS -- measured otherwise, and in two cases the verifier refuted the mapper's own `buildable_now` using the mapper's own text. The split is **4 / 3 / 1**: **BUILDABLE NOW (4):** `profit` -- `StoreRevenueMargin` already groups by `store_order_financials.currency_code` through `Metric::sumByCurrency()` and already takes the whole scope through `Metric::financials()`, so the metric itself needs no change. `visits` -- a page-view row count, and NOT blocked by `D-N32`, because a count is not the contested ratio. `devices` -- a closed classification grouped in SQL. `sources` -- a closed three-value vocabulary, a composite index, SQL-side grouping, a public namer and no row cap. **OWNER DECISION FIRST (3):** `conversion` is blocked on **`D-N32` / `GAP-155`** -- `PHASE-05-METRIC-DEFINITIONS.md` §13 states verbatim that the owner has not ruled on the basis, the requirement expects *"visitors or sessions against orders"* while the tile divides by page views, and one of the three registered options is to WITHDRAW the tile; building a cross-tenant version would build on a basis that has never been accepted. `channels` and `campaigns` -- what the row cap MEANS across tenants (one global top-N, or a bounded contribution per store) and whether the campaign list is AGGREGATED across tenants or ATTRIBUTED per store each decide the SQL that has to be written, so neither producer can be written before the answer. **BLOCKED BY A DATA GATE (1):** `redemptions` -- `COUPON_REDEMPTION_UNRELIABLE` is blocking, the all-time branch is unconditionally non-authoritative, and `order_coupon_details` carries no `store_id`. **THREE IMPLEMENTATION FACTS for whatever is built, each measured:** the EMPTY-SCOPE GUARD is the one omission that would ship red -- `MetricScope`'s constructor throws on an empty store list and all four existing platform figures open with a zero-store branch, and a breakdown also needs an empty return carrying a `rows` key, which `nothingYet()` has not; the PLATFORM EXPORT HAS NO BREAKDOWN LOOP -- and this is a CORRECTION to what this row said when it was first written, which claimed the export was "breakdown-blind" and that the seam had to be built. `FigureCsv::breakdownRows()` ALREADY EXISTS and `AnalyticsExportRows::build()` already loops it for the merchant file. What is missing is narrower and lives elsewhere: `PlatformAnalyticsController::export()` calls `FigureCsv::rows()` with a hard-coded four-key map and then `currencyRows()` for payments, and never calls `breakdownRows()` at all -- so a breakdown key added to that map is dropped by `rows()`'s `array_key_exists('value', ...)` limb. The symptom is as described; the fix is a loop in that one handler, not new machinery. Worth knowing because that handler's own docblock records this class of omission happening THREE times already (the campaign breakdown shipping to the screen and not the file, `retention` repeating it, and the map-versus-source drift `FigureExportTest` now guards); and RULE 5 NEEDS NOTHING -- `routes/web.php` already attaches `PlatformOperatorOnly` to both `platform.analytics` and `platform.analytics.export`, both figures render inside those handlers, and no route is added. **(2) OWNER'S QUESTION, registered as `D-N31` and not answered here:** the operator's store ranking sums every order placed, cancelled ones included. The merchant dashboard's order value excludes cancellations by owner decision F257; F257 names that figure and not this one. It is left as shipped, stated on the panel, and pinned by a test so that changing it is a deliberate act. **(3)** One lead found on the way turned out to be a defect and was fixed the same day -- the two storefront-API order writers recorded the currency SYMBOL as the order's currency code, which is what a per-currency ranking stands on (`P5-R14`; existing rows are `D-N34`). The others are recorded on `GAP-162` rather than fixed here.
- **Responsible:** Phase 05 (P5-7), gated on P5-2
- **Next action:** ALL FOUR buildable counterparts are built (2026-11-24): `devices`, `profit`, `visits`, `sources`. Nothing further here is engineering's on the metric layer, each with a required `MetricScope::stores()` AND a zero-store branch, operator-only, in the export, in both languages — and the breakdown export seam before the breakdown figures. Register the three owner questions rather than answering them: `conversion`'s basis is already `D-N32`; the cross-tenant row-cap meaning and the aggregated-versus-attributed campaign question are new. `redemptions` waits on its data gate. Not independently accepted.

### `P05-15` — P5-8 Export

**Status: PARTIALLY IMPLEMENTED** *(re-traced 2026-11-22; this row read VERIFIED COMPLETE from 2026-11-21, and that was refuted by execution)*

- **Requirement (original wording / faithful reference):** "Wherever the existing export surfaces already support it. Exports carry the same caveats as the screens; an export that drops a caveat is a defect." The scope statement names "data export".
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2, slice P5-8; §5`
- **Owner decisions:** None for what is built. **Open: `D-N38`** — whether a qualifier on a COUNT is a caveat under this requirement.
- **Expected behaviour:** Every export carries the same exclusions and caveats as the screen it came from.
- **Re-trace, 2026-11-22.** *Measured 2026-11-22 by an adversarial review instructed to REFUTE the claim that this row was already done (frozen at `d60fed3a`). A ✔ marks what was then re-verified by hand against the code at this head; the rest is the review's own execution or reading, reported as such.* **Three things this row said were done are not, and the test this row cites enforces one of them the wrong way round.** **(1) THE SALES REPORT'S OWN TWO FILES CARRY NONE OF THE SENTENCES THEIR SCREEN PRINTS ✔.** The nine-column export note is the plural precision sentence and nothing else (`ReportFigureNote::moneyRowHint()`); the screen says *this is not payments received, and not profit* and five more. Driven on MariaDB by the review: every screen sentence was absent from the file, and the file's one sentence appears nowhere on the screen. `ReportExportsCarryTheScreensCaveatTest` REQUIRES that screen-absent sentence for those two files — so it enforces the divergence instead of detecting it. **(2) *PAYMENTS RECEIVED* IS ON BOTH SALES REPORT SCREENS AND IN NEITHER FILE.** It was added to the screen four hours after this row was closed, and no export was touched. **(3) THE ANALYTICS SCREEN'S DOWNLOAD BUTTON IGNORED THE PERIOD ON SCREEN — FIXED 2026-11-22.** The link was the bare export address; the two tests that claimed coverage typed the query string by hand. Five tests now read the link out of the rendered page and follow it. **(4) COUNT QUALIFIERS ARE DROPPED:** the product file has no *units ordered, not delivered or paid for*; the customer file — which this row called "correctly caveat-free" — omits two qualifying sentences its screen prints. Counts-only was right; caveat-free was true only if a caveat must be about money, which is ruled nowhere (`D-N38`). **(5)** The comparison this row called "measured at both ends" asserts that the FILE's sentence is contained in the SCREEN. A caveat present on the screen and missing from the file cannot fail it — and that is the direction the requirement protects. History shows the cost: two later commits added disclosures to the screen without touching any export, and the export tests stayed green.
- **What was built, unchanged from the 2026-11-21 text and still true of the surfaces it names:**
  **(a) THE HONEST SURFACES NOW EXPORT, and this row's own next action is what was built:** "treat the export as a view of the metric object so a caveat cannot be dropped at the export boundary". `App\Support\Metrics\FigureCsv` is handed the SAME array the Blade is handed — no second query, so screen and file cannot disagree about a number — and makes the period and the disclosure **columns**, so no sorting or copying in a spreadsheet can separate a figure from its limits. A null exports as the words *Not available*, never as a blank, because a blank cell reads as zero. Bidi isolates are stripped from the value column only (a spreadsheet treats them as text, breaking `=SUM()`), and `fputcsv` with a UTF-8 BOM handles quoting and Arabic. `/analytics/export` carries `ReportPermission`, the same gate as its screen; `/platform/analytics/export` carries `PlatformOperatorOnly`, the same as its screen.
  **(b) `ReportController`'s EXPORTS NOW CARRY A DISCLOSURE — five of six, and the sixth was measured, not skipped.** As of 2026-11-20 this half was *vacuous*: `MetricCaveat` had **zero** consumers outside `app/Support/Metrics/` and `tests/`, so there was nothing on any report screen for an export to carry. `ANA-007` closed that for the category and brand screens; this row's remaining work was to get the sentences into the files.
  **The enforceable version of the rule is one source, not one sentence repeated.** Measured 2026-11-21: the "Order value" definition was an *identical string literal in four blades*, and because nothing read it from one place, **two of the four carried the precision caveat beside it and two silently did not**. The duplication is what permitted the divergence. `App\Support\Reports\ReportFigureNote` now holds both definitions; the screens' `<x-ss.stat>` `:hint` and the export handlers call the same method, so the file and the screen cannot disagree because there is one string. `ReportFigureNoteIsTheOnlySourceTest` asserts each sentence appears in exactly one first-party file.
  **Which caveat, and why only that one.** Every money figure on these surfaces is accumulated in PHP as `+= (float)` (or `array_sum()` / `->sum()`) off `orders.final_price`, `delivery_price` and `coupon_price` — all FLOAT columns — which is precisely `FLOAT_PRECISION`, with no exceptions. `MONEY_FLOAT_PRECISION` was added as its **plural**, not as a new definition: `order_report` and `bar_chart_order_report` write nine columns of which **six are money**, so "This figure" cannot name which it means. No payment-status wording was invented — `payment_status` appears **zero** times in these handlers, and monetary definitions are the owner's D1/D2 decision.
  **The sixth export is correctly caveat-free, measured.** `export()` returns `monthList`, `userTotal`, `registerTotal`, `guest`, `newguestTotal` — all counts, no money — so there is no money caveat to carry; its screen twin `chart_data.blade.php` is correctly caveat-free too, and its view is `ReportCsvHeaderLocalisationTest`'s protected exemplar.
  **Screen half completed in the same change:** `order_product_chart` and **both** money tiles on `_sales_stats` gained the caveat they were missing; the two chart fragments became a pure refactor to the same string. No tile was added, so the `<x-ss.stat>` hint census stays at 23.
  Their *series* half was reconciled earlier by P5-3, which found and fixed two HIGH wrong-data bugs (`category_order_export` and `brand_order_export` each exported one series repeated) and one MEDIUM (`order_bar_report_export` was two columns narrower than its screen).
- **Evidence:** `tests/Feature/Analytics/FigureExportTest.php` (11 tests; 88 assertions when re-run 2026-11-22); `tests/Feature/Reports/ReportExportsCarryTheScreensCaveatTest.php` (7 tests — see (1) and (5) for what they do not hold); `tests/Unit/Reports/ReportFigureNoteIsTheOnlySourceTest.php`; and, new on 2026-11-22, the five download-link tests in `AnalyticsPeriodFilterTest` with 6 mutations caught.
- **Delivered 2026-11-30 — (1), (4) and (5) are CLOSED; (2) was already closed by P5-R7-B and is re-stated here with its evidence.**
  **(1) THE TWO SALES FILES NOW CARRY EVERY SENTENCE THEIR SCREEN PRINTS.** `ReportFigureNote::salesCardDefinitions()` holds the six per-column definitions and `salesRowFigures()` merges them into the cell, **including the null-tile branch**, which used to drop them with the ledger figure — the definitions do not depend on the ledger, so a window the report cannot express is no reason to stop saying what the six money columns are. Each definition is prefixed with its figure's own label, for the same reason `MONEY_FLOAT_PRECISION` exists beside `FLOAT_PRECISION`: an unlabelled *"The total value of items ordered…"* leaves the reader of a nine-column row guessing which column it describes. The labels are the keys the column headers already use, so nothing new is translated.
  **(2) *Payments received* IS IN BOTH FILES**, with its period and its caveats, and has been since P5-R7-B — `salesRowHint()` composes it from the tile the screen rendered and derives the caveat sentences from the tile's own list. Now asserted end to end against the rendered card rather than against the method.
  **(4) THE PRODUCT FILE'S COUNT QUALIFIER IS CLOSED; THE CUSTOMER FILE IS NOT, AND IS `D-N38`'s.** `productRowHint()` is a third composition because the product file writes one money column AND a count, and its screen carries a hint on each: sending the money hint alone dropped *units ordered, not delivered or paid for*. It is deliberately NOT folded into `orderValueHint()` — the category and brand screens have no units tile, and a file must not state a sentence its screen does not show either, which the same test now asserts as set equality. The two literals behind this moved into `ReportFigureNote` and the only-source census caught a **second copy** of the units qualifier in `order_product_chart.blade.php` the moment it did, which is that census working.
  **(5) THE DIRECTION IS FLIPPED, AND IT READS THE DOM.** `ReportExportsCarryTheScreensCaveatTest::test_every_sentence_the_screen_renders_is_in_the_file` drives each screen over HTTP, decodes its `html` envelope (`json_encode` escapes non-ASCII, so reading the raw body for Arabic finds nothing while the Arabic sits there escaped), reads every `p.ss-stat__hint` with `DOMDocument`, and asserts **set equality** of sentences between screen and file — so a caveat added to a screen fails the build until its export carries it, and a file inventing a sentence fails too. **Per SENTENCE and not per hint, and a measurement forced that:** the product screen reads *"&lt;definition&gt; &lt;precision&gt;"* while its file reads *"&lt;definition&gt; &lt;units qualifier&gt; &lt;precision&gt;"*, so the screen's hint is not a substring of the file although every sentence in it is there — a whole-hint assertion would have demanded the two files compose their claims in the same ORDER, a coupling with no requirement behind it.
  **ANA-007(h) CLOSED IN THE SAME CHANGE.** The `Orders` tile on the sales card had no definition while the identically named `/analytics` tile did — the same word naming the same quantity, defined on one screen and not the other. `MerchantAnalyticsFigures`' own sentence moved to `ReportFigureNote::ordersPlaced()` and **both** screens and both sales files now read it, so there is one definition rather than two literals that can drift; `GAP-217`'s recorded remainder is discharged and the `<x-ss.stat>` hint census moved **21 → 22** with its reason written into the test, which is what that row said adding it would cost.
  Evidence: `tests/Feature/Reports/SalesExportCarriesEverySentenceOnItsScreenTest` (6 tests, 85 assertions; 2 failed before the fix and 4 more failed before the session key was corrected); the flipped case in `ReportExportsCarryTheScreensCaveatTest` (7 tests, 129 assertions); `tests/Support/bin/mutate-p0515-export-sentences.py`; `tests/Feature/Reports` + `tests/Unit/Reports`: **267 passed, 0 failed**; `StatHintIsVisibleTest` 9 passed.
  **One declared equivalence, stated rather than tolerated:** each tile's hint ends with `FLOAT_PRECISION` ("THIS figure") and the sales file carries `MONEY_FLOAT_PRECISION` once ("these figures"), so the comparison subtracts the singular sentence by IDENTITY against `MetricCaveat::message()` and requires the plural one separately — the distinction both directions of `test_the_multi_money_exports_use_the_plural_statement_and_the_others_do_not` already protect.
- **Gap:** **The customer file's two count qualifiers, which are `D-N38`** — whether a qualifier on a COUNT is a caveat under this requirement is the owner's, and the product file's was closed only because its screen prints it beside a money figure in the same card. Separately and unchanged: the exported money series carry no payment-status predicate, which is `P05-05` and waits on D1/D2. No human has accepted a downloaded file in either language.
- **Responsible:** Phase 05 (P5-8), gated on P5-2 and P5-3
- **Next action:** **(1), (2), (4-product) and (5) are DISCHARGED — see the block above.** `D-N38` for the customer file's count qualifiers; `P05-05` for the series' predicates; and human acceptance of a downloaded file in both languages, which no test can supply.

### `P05-16` — Bilingual interfaces

**Status: PARTIALLY IMPLEMENTED** *(re-measured 2026-11-24; the previous text predated both analytics screens)*

- **Requirement (original wording / faithful reference):** "bilingual (AR RTL / EN LTR)" for the merchant analytics dashboard; "bilingual premium dashboards" in the scope statement. CLAUDE.md: "Any UI change must be checked in both directions, and contrast-checked."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2 (P5-4) and §5; CLAUDE.md §6`
- **Owner decisions:** None found.
- **Expected behaviour:** Every Phase 05 surface renders correctly in Arabic RTL and English LTR.
- **Actual behaviour (re-measured 2026-11-24):** Two Phase 05 surfaces exist — `resources/views/analytics/index.blade.php` (`/analytics`) and `resources/views/platform/analytics.blade.php` (`/platform/analytics`) — and both print every string through `__()`: zero bare text spans in either, measured. Direction comes from the layout's own `dir`, with no hard-coded ltr/rtl and no directional margin in either file.
  **The Arabic coverage question the previous text left open is now answered, and the answer was no.** A census of all 33 sources behind the two screens (the views, the two controllers and every class in `app/Support/Metrics/`) found 183 distinct `__()` keys, of which **7 were declared in NEITHER `en.json` nor `ar.json`** — so they rendered correctly in English by accident and rendered IN ENGLISH on the Arabic page. Six are now declared in both files; the seventh was removed, because reading it in order to translate it showed it said the OPPOSITE of what the code does (it told the operator that guest orders "are counted here at all" when they are excluded). A dead near-duplicate of one of the six was found in both files at the same time and removed.
  `AnalyticsMessagesAreDeclaredTest` now holds it: every key either screen prints must be declared in both files, with the metric-class scope derived by glob so a class added tomorrow is covered the day it is added.
- **Evidence:** `docs/development/phase-5/evidence/p5-r8-four-combinations-2026-11-24/` — **the four-combination capture, done 2026-11-24**: eight images (two screens x AR/EN x light/dark), each with its own HTTP status, rendered `dir` and computed `body` background recorded per shot, 8 distinct contents by `check-distinct-surface-captures.py`. `tests/Unit/Localisation/AnalyticsMessagesAreDeclaredTest.php` (2 tests, 143 assertions; 5 of 6 mutations caught, the sixth uncatchable by construction); `tests/Unit/Localisation/TranslationFileIntegrityTest.php` (key parity and the Arabic-only orphan ceiling, held at 31); `tests/Unit/Reports/ReportCsvHeaderLocalisationTest.php` (pre-existing, export headers only)
  **For the tap-target half (2026-11-30):** `docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/` — `CAPTURE-MATRIX.md` and `README.md`, the per-control target census in `logs/merchant-before.txt` / `logs/merchant-after.txt` (40 of 40 cells each, 0 premise failures, 0 unreachable), and 40 close-up captures before and after at `deviceScaleFactor: 2` with `READINGS.txt` beside each. `tests/Unit/Ui/SharedChromeTapTargetTest.php` (15 tests, 90 assertions) holds the source half, with **each control asserted inside its own rule body and the three bodies asserted distinct** — the guard against the masking CLAUDE.md records, proved by four mutations in `logs/mutation-p0516.txt`: dropping the floor from ONE component reddens only that component's test while the other two still carry it.
- **Gap (narrowed 2026-11-24; the tap-target half CLOSED 2026-11-30 on an owner decision):** Both screens are captured and measured in all four combinations, with **zero** contrast failures, zero overflow, zero broken images and zero nameless controls on either, identical across the four. The **three SHARED-CHROME small tap targets** this row recorded and left to the owner — the sidebar search, the rail toggle and the breadcrumb link — were put to the owner and **approved in `OWNER-DECISION-PACKAGE.md`'s `DECIDED 2026-11-30 (batch six)` block**: *"Fix both — contrast now, tap targets now"*, with the 44px floor recorded there as **an owner figure rather than an engineering one**. All three are now at the floor.
  **Every figure was re-measured before it was changed** rather than carried forward from this row, in the running admin, as BOTH principals, in all four combinations, `APP_DEBUG=false`; all three matched. Measured before → after: `#sideBarsearch` **188x39 / 189x39 → 174x44 / 175x44**; `#vertical-nav-toggle` **30x30 → 44x44**; `a.ss-breadcrumb__link` **34.97x19.5** English and **31.48–64.23 x 19** Arabic (**38.86x22.09** on the dashboard trail) **→ 44x44**, and ≥44 wide where the label is longer. The search field gets NARROWER because the toggle beside it grew by 14px in a flex row; the axis that was failing was the block one. The merchant harness reports **128 target findings before and 0 after** over 40 cells.
  **The remaining caveat on this row is unchanged:** the captures show the EMPTY and SMALL states of the dev fixture (2 tenants, 10 orders, 3 ledger rows); a populated-state capture is not claimed. **And owner visual acceptance of the new captures has NOT occurred** — the decision requires the owner to look at them before it is called done, and that has not happened.
- **Responsible:** Phase 05
- **Next action:** **Owner visual acceptance of the 2026-11-30 before/after captures**, which the batch-six decision makes part of the decision rather than an engineering nicety. **That directory now holds a second arm** — `D-25` extended to light mode later the same day on a further owner instruction — so acceptance covers 24 more frames per side; `CAPTURE-MATRIX.md` §2A says which captures belong to which arm, and the light arm's 24 pairs are byte-identical by design because this fixture's brand is one the repair must not move. The three tap targets are **unaffected by that arm**: it changes a colour token and no box. Nothing else on this row for engineering: the string half is enforced by a test, the rendering half is captured and measured, and the three shared-chrome tap targets are now at the owner's floor with the change held by a test per control. A populated-fixture capture would be a nicety, not a gap.

### `P05-17` — Responsive premium dashboards

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "responsive premium dashboards" (task framing); the plan's §5 wording is "bilingual premium dashboards", and P5-4 requires the dashboard be "contrast-checked in light and dark".
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2 (P5-4) and §5`
- **Owner decisions:** The Phase 2.5 BLOCKED rows were dispositioned in docs/development/phase-2.5/PHASE-2.5-BLOCKED-DISPOSITIONS.md. I did not find an owner approval of that disposition for these three chart-body rows specifically.
- **Expected behaviour:** The analytics surfaces meet the premium visual bar in four combinations (AR/EN x light/dark), responsively.
- **Actual behaviour:** No Phase 05 dashboard exists. Phase 2.5 did redesign the report *shells*: the reports hub, Sales Report (line), Sales Report (bar variant), Stock Reports, Sales by Product and Sales by Category are all 'REDESIGNED AND VERIFIED' with four captures each. But the report *chart bodies* are BLOCKED — reports-chart, order-reports-chart and order-reports-chart-data each returned HTTP 500 in all four combinations because ReportController builds raw SQL with MONTH()/YEAR(), which SQLite does not implement; the stated remediation is a MySQL dev fixture.
- **Evidence:** docs/development/phase-2.5/PHASE-2.5-COVERAGE-MATRIX.md rows at :233-242 (shells verified with captures under evidence/web-sweep-2026-11-10/; three chart-body rows BLOCKED)
- **Gap:** No Phase 05 dashboard; and the existing chart bodies have never been visually verified in any combination because the dev fixture cannot render them.
- **Responsible:** Phase 05, with a MySQL dev fixture dependency
- **Next action:** Stand up the MySQL dev fixture so chart bodies can be rendered and captured at all; Phase 05 will need it regardless.

### `P05-18` — Permissions

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** "permission-gated" (P5-4); "Operator-first authorization (`MerchantPermissions::allowsAny()`), never bare `isAbleTo()`" (P5-7); "permissions" in the scope statement.
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2 (P5-4, P5-7) and §5`
- **Owner decisions:** None needed; this traces to P1-SEC-09 in Phase 01.
- **Expected behaviour:** Only a principal holding the right permission can open or export a report; the platform operator is admitted before any Laratrust check.
- **Actual behaviour (re-traced 2026-11-22 — the previous text predated every Phase 05 surface and said there was nothing to gate):** **Seven Phase 05 analytics routes exist and every one carries a gate**, read from the route table at runtime rather than from the route file. `analytics`, `analytics/export`, `POST analytics/schedules`, `DELETE analytics/schedules/{id}` and `POST analytics/thresholds` carry `ReportPermission`; `platform/analytics` and `platform/analytics/export` carry `PlatformOperatorOnly`. The ordering is the one CLAUDE.md requires and is now in one place: `ReportPermission::handle()` resolves the permission and calls `App\Services\ReportAccess::permits()`, which refuses a null user, then tests the operator by a normalised string compare on `users.type`, then admits the tenant owner, and only then asks `isAbleTo()`. Refusal is 403 for JSON and a redirect otherwise — never 401, so the Flutter app is not force-logged-out. The pre-existing `ReportController` surface is gated by the same middleware from its constructor.
  **What was genuinely missing was census COVERAGE, not a gate, and it is built:** `ReportAuthorizationTest`'s census filtered on `ReportController@`, so the two Phase 05 analytics controllers were outside it — a new analytics route added without middleware would have passed every test. `AnalyticsRouteAuthorizationCensusTest` closes that: each merchant analytics route must carry `ReportPermission` and appear in a declared action map; each platform analytics route must carry `PlatformOperatorOnly`; and the `platform/` prefix is partitioned so the public site and documentation are named as public rather than left unaccounted for.
- **Evidence (executed 2026-11-22):** `tests/Feature/Security/ReportAuthorizationTest.php` — 77 tests, 216 assertions, including the non-canonical operator spelling, the unmapped-action fallback, and 403-not-401 for a JSON caller. `tests/Feature/Security/AnalyticsRouteAuthorizationCensusTest.php` — 7 tests, 56 assertions. `PlatformAnalyticsScreenTest::test_a_staff_member_holding_manage_reports_is_still_refused`.
- **Gap:** No engineering gap is known. **What keeps this from VERIFIED COMPLETE is the kind of evidence, not its amount:** it is automated measurement by the same party that wrote the gates, and this row is a security control. It has not been independently accepted.
- **Responsible:** Phase 05 for new surfaces
- **Next action:** Independent acceptance of the two gates and the census. Any new analytics route fails `AnalyticsRouteAuthorizationCensusTest` until it is gated and declared.

### `P05-19` — Tenant isolation

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "tenant-isolated" (P5-4); metric rule 2: "Tenant predicate at the call site. `Order` is not in `config/tenancy.php`'s `scoped_models`, so no global scope will add `store_id` for you — on any principal, operator included."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §2 (P5-4); PHASE-05-METRIC-DEFINITIONS.md §11 rule 2`
- **Owner decisions:** None found.
- **Expected behaviour:** Every analytics query carries an explicit store_id predicate; no figure relies on a global scope.
- **Actual behaviour (re-traced 2026-11-22 — the previous text said no metric layer existed):** **For everything Phase 05 built, the rule is enforced by construction, more strongly than this row's old next action asked.** All eleven metric classes take it — nine through `for(MetricScope $scope, MetricWindow $window)`, and `ShippingAndTax` and `UnpaidOrders` through `all(MetricScope $scope, MetricWindow $window)`; the scope is a REQUIRED typed parameter, applied by the `Metric` base class in the same expression that names the table. `MetricScope` has a private constructor, only `store()` / `stores()` factories, **no "every tenant" factory**, and an empty list throws — `whereIn(..., [])` would compile to `0 = 1` and report a tenant that sold nothing.
  **The two deliberately cross-tenant panels now say so (2026-11-22).** The operator dashboard's *Top Selling Store* and *Most Popular Store* were the only cross-tenant analytics reads with no stated isolation design: bare queries whose breadth was the absence of a predicate. Both now receive `MetricScope::stores($everyStoreId)` at the call site. Their gate is the dispatch in `HomeController::index()` on `users.type`, held by a merchant-refusal test on each and by a mutation that dispatches every signed-in user there.
  **A census this row relied on was wrong about one of them.** `RawQueryTenancyInventoryTest` classifies a raw statement as tenant-aware if the word `store_id` appears in it, and states that as its own first limit. The visit-log read contained the word twice (`whereNotNull('store_id')`, `pluck('store_id')`) and so was counted as scoped while filtering nothing. The limit is real, and it is now recorded beside the count with this case as its example.
  **THE CENSUS THIS ROW ASKED FOR NOW EXISTS IN BOTH HALVES, AND THE SECOND HALF FOUND THREE LIVE DEFECTS (2026-11-30).** The Eloquent half is `AnalyticsEloquentTenancyCensusTest` (354 sites, dispositioned per shape). The half nobody held is the **raw** statements of the same surfaces — that census's window is a text window around a `Model::call(` site, so `ThemeAnalyticController` contributed **zero** sites to it although its whole screen is raw, while `RawQueryTenancyInventoryTest` does read raw statements and classifies them by *whether the word `store_id` appears*, which is this row's own stated complaint. `ReportSurfaceRawPredicateCensus` applies the value-source rule there, and adds the one population both censuses missed: `ReportController::OrderDownlodableReport()` queries nothing and type-hints `App\DataTables\SalesDownloadableProductDataTable`, which holds the row set AND every cell — `app/DataTables/` was in neither file list, the tenancy skill's §7 failure keyed on the CONTROLLER rather than on the handler. **The safe set is enumerated, not the dangerous one** (CLAUDE.md §3), and `getCurrentStore()` is deliberately OUTSIDE it on a report surface — which is how the first defect was found nine days after the sweep that was meant to have closed it.
  **Measured both ways: pre-repair 41 sites with `principal` 5, at this head 39 sites with `principal` 11 and zero `unknown`, zero `request`, zero `current_store_helper`, zero `principal_column`.** The three defects, all repaired here with a mutant per limb: (a) the downloadable-sales report's row set said `getCurrentStore()`, whose hard-coded literal 1 served **store 1's** report to a storeless platform operator (the owner's direction of 2026-11-21) and whose uncast null became `store_id IS NULL`, selecting the platform's **orphaned** orders; (b) that report's two cell formatters resolved `product_json`'s ids with **no** store predicate, printing a foreign product's name and the stored path of a foreign tenant's **downloadable file** as an `<img src>`; (c) four of `ThemeAnalyticController::index()`'s six `shetabit_visits` reads took the store from the principal's `current_store` COLUMN while the gate used `getCurrentStore()` — different values when the column is empty, and `shetabit_visits.store_id` is nullable with the application writing null rows, so the screen served the platform's unattributed traffic. `P1-SEC-82`'s own table is where (c) hid: it reads "all filtered by `getCurrentStore()` / `current_store`", one phrase for two expressions.
  **AND THE HALF THAT WAS ALREADY SOUND IS REPORTED TOO:** no request-sourced store predicate exists anywhere in these surfaces — zero `request` verdicts in 39 sites, and a direct search for `$request->store_id` / `request('store_id')` / `input('store_id')` across the four analytics and report controllers and the four producer directories finds none.
- **Evidence (executed 2026-11-22):** `tests/Feature/Metrics/MetricLayerTest.php` — 51 tests, 154 assertions, including `test_every_metric_refuses_to_read_another_tenant` (every metric driven against a two-store fixture, the whole map asserted at once so a regression names each leaking metric) and `test_a_scope_naming_no_store_is_refused`. `OperatorDashboardTopStoresTest` and `OperatorDashboardPopularStoresTest` each carry a structural test that the handler names its breadth and no longer holds its own query. `tests/Feature/Tenancy/` — 451 tests, with the raw-query inventory moved 195 → 194 for the removed site.
  **Evidence (executed 2026-11-30):** `tests/Feature/Tenancy/ReportSurfaceRawPredicateCensusTest` — 18 tests, 218 assertions: totals and per-shape dispositions asserted in both directions, plus an eight-case self-test of the predicate pattern (four spellings it must SEE, four it must REFUSE — `whereNotNull('store_id')` and `pluck('store_id')` among them, because those are the exact pair this row records the raw inventory mis-filing). `tests/Feature/Security/DownloadableReportTenantScopeTest` — 8 tests, 69 assertions. `tests/Feature/Security/ThemeAnalyticVisitPredicateTest` — 3 tests, 77 assertions. `tests/Support/bin/mutate-p05-19-report-predicates.py` — **10 mutants, all 10 behaved as declared, every file restored by checksum**; it fails in both directions and refuses to measure when a search string does not occur exactly once. Two results worth quoting: the join-predicate mutant **SURVIVED the first six cases** (the joined `products.name` is the table's sort key and never reaches the response, so the property is asserted on the executed statement instead), and the trap mutant that moves the join condition from the `ON` clause to a `WHERE` is caught by the case asserting the merchant keeps their own multi-line order. `tests/Support/Security/bin/verify-theme-analytic-visit-predicate-on-mysql.php` — **31 checks, 0 failed** on 10.11.14-MariaDB; against the exact pre-repair source, 31 checks, 10 failed with **`4 of 34` statements compiling to `store_id IS NULL`** and the platform's unattributed dimensions rendered on a merchant's page while their own were absent. Full write-up: `docs/development/phase-5/PHASE-05-P05-19-REPORT-SURFACE-PREDICATE-CENSUS.md`, `docs/security/P01-SECURITY-WORK-QUEUE.md` §P1-SEC-92.
- **Gap:** **(1) The census is now exhaustive over the analytics and report PRODUCERS and is NOT exhaustive over the two wide controllers.** `AnalyticsEloquentTenancyCensusTest`'s 59 declared-but-unvouched sites are all in `Api/DashboardController.php` and `HomeController.php`, whose product, coupon and storefront handlers are a different piece of work; two further leads in the first of those are recorded rather than fixed (a category-delete product count with no store predicate — fail-closed, an existence-and-count oracle; and five settings writers that re-read the request key after gating it). **A verdict says where a value came from, not that the predicate is the right one, so every non-principal column is a lower bound.** **(2)** The "review every metric with the tenant-authz-reviewer" clause was met per slice, not as one pass over the layer. **(3)** Not independently accepted.
- **Responsible:** Phase 05 (P5-2), with the tenant-authz-reviewer subagent per CLAUDE.md §6
- **Next action:** The producer census is DISCHARGED and ratcheted in both directions. What remains is (2) the one-pass metric review, (3) acceptance, and a decision on whether to extend the value-source rule to `Api/DashboardController`'s and `HomeController`'s non-analytics handlers — which is a new scope, not this row's, and should be sized before it is started.

### `P05-20` — Scope constraint

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** Owner instruction, quoted verbatim: "Do not create a second analytics or campaign engine if equivalent functionality already exists." The plan adds: "campaigns — inventory before building. Vendored code must not be edited; a first-party campaign surface may wrap it but must not fork it."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md header and §1`
- **Owner decisions:** The constraint wording is the owner's, quoted verbatim in the plan header.
- **Expected behaviour:** Phase 05 reuses ReportController's surfaces, the existing coupon tables, StoreFinanceController, StoreNotificationService and the vendored campaign modules rather than building rivals.
- **Actual behaviour:** No second engine exists, but only because no Phase 05 engineering has started. The constraint has not yet been tested against a real build decision, and the precondition it depends on — the §1 instruction to inventory the vendored campaign modules before building — has not been performed.
- **Gap:** The required inventory of packages/workdo/Campaigns, Marketing, BoostSales and RewardClubPoint.
- **Responsible:** Phase 05
- **Next action:** Perform the module inventory before P5-5 begins, so the reuse-or-wrap decision is made on measurement.

### `P05-21` — Scope constraint

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE** *(re-traced 2026-11-22; the one verdict of eight that survived refutation)*

- **Requirement (original wording / faithful reference):** "Edit vendored `packages/workdo/`" is listed under "What this phase will NOT do". CLAUDE.md §2 repeats it: do not edit vendored packages/workdo (except first-party LynomiaChat) as a shortcut.
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §3; CLAUDE.md §2`
- **Owner decisions:** Standing owner constraint, recorded in CLAUDE.md §2. **Open: `D-N39`** — whether replacing vendored behaviour from first-party code is within it.
- **Expected behaviour:** packages/workdo/ is untouched by Phase 05.
- **Actual behaviour:** *Measured 2026-11-22 by an adversarial review instructed to REFUTE the claim that this row was already done (frozen at `d60fed3a`). A ✔ marks what was then re-verified by hand against the code at this head; the rest is the review's own execution or reading, reported as such.* **Honoured, and measured rather than asserted ✔.** `git rev-parse <commit>:packages/workdo` is the same tree — `68b4c64b` — at the branch's merge-base with `main`, at the last CI-verified head and at this one: no Phase 05 commit has touched a vendored file. The `guard-no-workdo-changes` CI job ran on the pull request's head and passed.
- **Evidence:** The tree hash above; ci.yml #589 on `d60fed3a`.
- **Gap:** The guard has not yet run on the closing Phase 05 head. **And one question the guard cannot see:** vendored BEHAVIOUR has been replaced from the host side on this branch — two Helpdesk view overrides and three container bindings, added under `P1-SEC-75`. Engineering's convention treats that as "not an edit"; whether it is within the owner's constraint has never been asked (`D-N39`).
- **Responsible:** Phase 05
- **Next action:** Keep the guard in the gate set through the closing head. `D-N39`. Acceptance at phase close.

### `P05-22` — Refund metrics

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** Owner instruction, quoted verbatim: "For partial refunds, implement proportional financial handling only if actual partial amounts can be safely reconciled and made idempotent. If the existing ledger cannot safely represent a partial refund, leave the financial mutation blocked and document the missing capability rather than approximating it." The metric consequence: "Partial refunds are excluded entirely and must be reported as a known gap."
- **Source:** `docs/finance/P4-F127-PARTIAL-REFUND-CAPABILITY.md (owner instruction quoted at the head); PHASE-05-METRIC-DEFINITIONS.md §5`
- **Owner decisions:** The owner's instruction is conditional and its condition was met and documented, which is what makes this an approved deferral rather than an engineering one. The condition does not extend to the reporting caveat.
- **Expected behaviour:** Either proportional partial-refund handling exists, or the mutation stays blocked with the missing capability documented and every refund figure stating that partials are excluded.
- **Actual behaviour:** The determination was made and documented: five measured properties each independently block proportional handling (refund_amount written by assignment not accumulation; at most one order_refunds row per order with no unique constraint; per-line detail is untyped display text in a VARCHAR(255) blob; refund_amount carries no currency; every money column is FLOAT). The mutation is left blocked, as instructed. The *metric* half — excluding partials and reporting the exclusion as a known gap on screen — is not implemented, because no refund metric exists.
- **Evidence:** docs/finance/P4-F127-PARTIAL-REFUND-CAPABILITY.md §1-§2 (the measured determination)
- **Gap:** The deferral covers only the financial mutation. The requirement that every refund figure display the partial-refund exclusion is NOT implemented and is not covered by the owner's instruction.
- **Responsible:** Phase 05 for the metric caveat; the mutation stays deferred
- **Next action:** Do not let the approved mutation deferral be read as covering the reporting gap; carry the caveat requirement under P05-04.

### `P05-23` — Verification standard

**Status: PARTIALLY IMPLEMENTED** *(re-traced 2026-11-22; this row read NOT IMPLEMENTED and said the standard "applies to work not yet begun")*

- **Requirement (original wording / faithful reference):** Eight-point standard, per slice: "(1) a demonstrated failing case; (2) a positive control; (3) a negative regression; (4) falsification — revert the fix, confirm the test reddens; (5) independent review for anything touching money, authorization or tenancy; (6) real MySQL where SQLite's type affinity or writer serialisation could hide the defect; (7) the full applicable gates on the final committed tree; (8) honest documentation, including every caveat the metric carries."
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §4`
- **Owner decisions:** The plan states the standard is unchanged from the financial work "because the owner's standard does not change between phases".
- **Expected behaviour:** Every Phase 05 slice is accepted only against all eight points.
- **Actual behaviour:** *Measured 2026-11-22 by an adversarial review instructed to REFUTE the claim that this row was already done (frozen at `d60fed3a`). A ✔ marks what was then re-verified by hand against the code at this head; the rest is the review's own execution or reading, reported as such.* **The standard has been applied to the slices that shipped, unevenly, and there is no per-slice record of it.** Points 1 to 5 — a failing case, a positive control, a negative regression, falsification and independent review — are evidenced slice by slice in the tests and commit messages of this branch, most with a mutation count. **Point 6, real MySQL, WAS the weak one, and the roster half of it is now closed — RE-MEASURED 2026-11-30 and the sentence that stood here was stale.** It read: *"57 `verify-*-on-mysql.php` harnesses exist and the runner registers 42 of them; fifteen are outside it, `verify-ana005-sales-collection-on-mysql.php` among them"*. Measured at this head by parsing the runner (its own `for label in` loop as well as its literal `run_one` calls, with comment lines stripped so prose about a script cannot satisfy the count): **82 harnesses on disk, 80 invoked, 2 exempt by name with a reason, 0 unaccounted.** `verify-ana005-sales-collection-on-mysql.php` is registered — `b2ad91ced` completed the roster and `3fa8b59ed` added the last of the twelve stragglers. So the "fifteen unregistered" figure is a duplicated figure that nothing asserted, which is the same shape as the eleven stale model-caching docblocks CLAUDE.md records. **The part of this that still stands:** nothing under `.github` runs any of the 82 — the runner is a FIFTH gate that no CI job executes, which is exactly how an unregistered script went unnoticed in the first place, and the runner's own comment on `verify-j17-sale-price-base-on-mysql` says so. No real-MySQL evidence was found for `NudgeLedger`'s duplicate-key limb and race, `CustomerRetention`, `CouponRedemptionCoverage`, the analytics screen's GROUP BY breakdowns, or the loyalty redemption path — nor a recorded per-slice decision that point 6 does not apply to them.
- **Evidence:** The test suites and mutation drivers of the delivered slices; `tests/Support/Security/bin/run-mysql-verifications.sh`.
- **Gap:** The roster is complete and the registration half is DISCHARGED (82 on disk, 80 invoked, 2 exempt, 0 unaccounted — measured, not quoted). What remains: **the runner is still run by no CI job**, so its completeness ratchet only fires for whoever runs it by hand; real-MySQL evidence, or a recorded decision that it is not needed, for `NudgeLedger`'s duplicate-key limb and race, `CustomerRetention`, `CouponRedemptionCoverage`, the analytics screen's GROUP BY breakdowns and the loyalty redemption path; the eight points for every slice the plan does not yet mark complete; and a per-slice eight-point record — which may be a section of the Phase 05 final report (`P05-24`) but does not replace the work. **Human acceptance owes the `Security-sensitive diff: human checklist`**, which is red on every head by design and which only a person may clear.
- **Responsible:** Phase 05
- **Next action:** The ANA-005 registration and the twelve stragglers are done; `verify-theme-analytic-visit-predicate-on-mysql.php` was added and registered in the same change (2026-11-30, 31 checks 0 failed on 10.11.14-MariaDB), so the ratchet stayed green rather than being satisfied after the fact. Next: the five missing real-MySQL measurements above, and then the per-slice table, written from what each slice's tests and mutation runs actually show rather than from memory. **Whether the runner should become a CI job is an owner decision** — it needs a MySQL service in the workflow and it is slow — and it is the one change that would stop this gate depending on somebody remembering.

### `P05-24` — Phase 05 reporting honesty

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** "Work completed will be reported as completed and work not started will be reported as not started — the final report states, per slice, which of the two it is, with evidence." Plus the vocabulary rule: an approved design is never described as implemented until measured, and engineering completion is never described as production readiness.
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §0 and §5`
- **Owner decisions:** None found.
- **Expected behaviour:** The Phase 05 final report states per slice whether it was completed or not started, with evidence, and never conflates engineering completion with release readiness.
- **Actual behaviour — PROMOTED 2026-11-26, AND THE SENTENCE BELOW IS STALE.** `docs/development/phase-5/PHASE-05-FINAL-REPORT.md` **exists** (on `ws/p06-ws6-analytics`, which is why it is absent from this branch and why the stale reading survived) and satisfies **both** clauses of the requirement, **with a gate asserting each in both directions** so neither can decay. `Phase05FinalReportTest` carries eight cases: `test_every_plan_slice_has_an_explicit_verdict_and_no_verdict_is_orphaned` is clause 1, `test_no_verdict_claims_what_only_a_person_or_a_ci_run_can_grant` is the vocabulary rule, `test_every_cited_evidence_path_exists` covers "with evidence", and `test_every_phase_05_requirement_is_carried_whether_or_not_a_slice_owns_it` covers this row's own next-action. **Measured: all nine of P5-1…P5-9 carry a verdict** — `P5-2` and `P5-4`…`P5-8` VERIFIED BY LOCAL TESTS, `P5-1` split (reading half verified, writing half awaiting human approval), `P5-3` and `P5-9` IMPLEMENTED IN DEVELOPMENT — PARTIAL. **THE VERDICTS ARE RICHER THAN THE REQUIREMENT'S BINARY, AND THAT IS A JUDGEMENT RATHER THAN A TECHNICALITY, SO IT IS STATED HERE:** the requirement asks per slice for "completed or not started" and the report answers in four states. That satisfies the requirement's INTENT more exactly than its letter, because its own vocabulary rule — *an approved design is never described as implemented until measured, and engineering completion is never described as production readiness* — is precisely what the binary would force a reader to conflate. A slice that is implemented, measured by local tests and not yet accepted by a person is neither "completed" nor "not started", and saying so is the honesty this requirement is named for. **If the owner reads the binary as literal, this promotion is the thing to challenge.** *(Superseded reading, kept per this document's convention: No Phase 05 final report exists — that part is unchanged and is the whole of this row.)* The count beside it was stale: `docs/development/phase-5/` holds **17 files and an `evidence/` directory**, not "three files only" — among them the metric layer, the D6 wiring measurement, the MKT/ANA measurement and dispositions, the owner decision package and register, the P5-3 prerequisites, the R7 demand-vs-collected map and the four-figure labelling proposal. None of them is the per-slice completed/not-started report this row asks for. The project task ledger carries P5-Z as pending.
- **Gap:** **NONE.** The report exists, both clauses are satisfied, and both are gate-asserted in each direction. *(Superseded: The report, and with it the per-slice completed/not-started statement this matrix is currently standing in for.)*
- **Responsible:** Phase 05 (P5-Z)
- **Next action:** **DISCHARGED.** Each of P5-1…P5-9 carries an explicit verdict and the requirements with no owning slice are carried in the report's §6 — **twelve**, which the gate asserts against this matrix in both directions. It read 13 until `P05-11`'s heading was corrected to name its slice; that coordination edit lives on `ws/p06-ws6-analytics` with the report. *(Superseded: When the report is written, give each of P5-1…P5-9 an explicit verdict, and carry the loyalty, conversion and marketing-performance requirements that have no slice.)*

### `P05-MKT-ANA` — the eighteen recovered MKT and ANA decision IDs

**Status: MEASURED, NONE VERIFIED COMPLETE** *(added 2026-11-17)*

- **Requirement (original wording / faithful reference):** the ten `MKT-*` and ten `ANA-*`
  decision texts in `master-plan/DECISION-ID-REGISTER.md` §`MKT-001`…`MKT-010` and
  §`ANA-001`…`ANA-010`. `MKT-005` and `MKT-006` are traced under `P05-11` and are not repeated
  here, which leaves **eighteen**.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md:122-155`
- **Owner decisions:** None. The requirement texts are the owner's, recovered verbatim; no
  owner decision has been taken on any of the eighteen.
- **Expected behaviour:** each decision text is satisfied by the shipped product.
- **Actual behaviour:** all eighteen were measured against the code on 2026-11-17 and each
  verdict was then challenged by two opposed adversarial passes. **Seventeen are PARTIALLY
  IMPLEMENTED; one (`ANA-010`, a prohibition) is machine-verified complete and is NOT counted
  as verified here.** Seventeen of the eighteen verdicts were challenged by at least one lens.
  Per-id detail, citations and the two lenses' findings are in
  `docs/development/phase-5/PHASE-05-MKT-ANA-MEASUREMENT-2026-11-17.md`.

| id | requirement | measured | the half that is missing |
|---|---|---|---|
| `MKT-001` | An independent marketing section, linked to analytics | **PARTIAL** | **THE DECISIVE SENTENCE OF THE PREVIOUS ROW WAS FALSE AND IS WITHDRAWN (corrected 2026-11-22, re-verified by hand against the code, not from the measurement alone).** It read: "grep for route('reports / analytic / chart across resources/views/{coupon,newsletter,flash-sale,wishlist,cart} returns ZERO matches: no page in the Marketing section links to, embeds or references any report or the analytics page." The grep searched **`theme_analytic`**, which is a DIFFERENT route (`ThemeAnalyticController`, uri `themean-alytic`) from `analytics.index`. This is the fourth row in this matrix found wrong because a census looked for an identifier the feature does not use. **(a) IMPLEMENTED AND VERIFIED — the marketing-to-analytics direction exists and must not be rebuilt.** All five Marketing-menu screens render a link resolving `route('analytics.index')` through one shared partial: `resources/views/coupon/index.blade.php:33`, `newsletter/index.blade.php:27`, `flash-sale/index.blade.php:11`, `wishlist/index.blade.php:8`, `cart/index.blade.php:10`, each `@include('marketing._analytics_link')`. The partial (`resources/views/marketing/_analytics_link.blade.php`) gates on **`ReportAccess::permits()` — the route's own predicate — and deliberately NOT on `@permission('Manage Reports')`**, because `@permission` is `isAbleTo()` alone and would hide the link from exactly the two principals `/analytics` admits: the platform operator (Laratrust has no super-admin bypass) and a tenant owner whose seeded role predates the permission name. Verified present at the five call sites by direct read on 2026-11-22. **(b) NOT IMPLEMENTED — the REVERSE direction.** No analytics, report or finance screen links to any marketing screen. Buildable with no owner decision: it is the mirror of (a), one shared partial plus an include. **(c) NOT IMPLEMENTED — a marketing landing/overview page.** The section has no surface of its own, so "linked to analytics" cannot be expressed as more than per-screen links. One controller, route, view, menu entry, bilingual strings, plus the `ArabicUiCoverageTest` glob. **(d) PARTIALLY IMPLEMENTED — marketing PERFORMANCE figures.** No per-coupon redemption count or revenue, no newsletter list growth, no flash-sale performance. The per-coupon redemption COUNT is buildable now (`CouponRedemption` already exists); the RATE figures need a definition first and are recorded in the decision register, not built. **(e) NOT IMPLEMENTED — any marketing section in the shipped Flutter admin app.** Large, and gated by a contract constraint rather than a policy one: `ApiResponser::error()` returns HTTP 200 by default and the shipped app force-logs-out on any 401, so a new endpoint must not introduce one on a path the app already calls. **(f) NOT IMPLEMENTED — two Phase 05 marketing capabilities are outside the section.** They are reachable but absent from `config/merchant-navigation.php`'s `grow` items. Very small. **STATE: PARTIAL.** (a) is complete and verified; (b)-(f) are the remaining work, and none of (b), (c), (f) needs an owner decision. |
| `MKT-002` | Simple by default, advanced when needed | **PARTIAL** | **THE ROW'S DECISIVE GREP IS STILL LITERALLY TRUE AND IS NOW MISLEADING — corrected 2026-11-22.** It read: "Zero of the five Marketing-menu surfaces uses the project's own `x-ss.advanced-fields` component, or any `<details>`, `data-ss-disclose`, Bootstrap collapse, accordion or tab-pane." Re-running that exact grep set still returns nothing in those five files. **But since 2026-11-21 all five carry a progressive disclosure built with a SIXTH mechanism the grep set does not enumerate**: `<x-ss.marketing-filters>` (`coupon/index.blade.php:63`, `newsletter/index.blade.php:41`, `flash-sale/index.blade.php:36`, `wishlist/index.blade.php:20`, `cart/index.blade.php:22`), which renders `<x-ss.filter-disclosure>` — an unnamed checkbox plus a general-sibling-combinator CSS rule. Verified by direct read on 2026-11-22: all five files render the component. **(a) IMPLEMENTED — progressive disclosure on the five Marketing surfaces, AT PHONE WIDTH ONLY.** This is the correction that matters and a careless re-read would get it wrong: `public/css/store-syria-ds.css:5996` is `.ss-filterbar__disclosure { display: none; }`, and every rule that makes it work lives inside `@media (max-width: 575.98px)` (css:6005-6043). Verified by direct read 2026-11-22. **(b) NOT IMPLEMENTED — desktop progressive disclosure on those same five.** Above 575.98px the filter bar is fully expanded and the control does not exist. The collapsing rules exist and would need a second breakpoint or an unconditional variant — but **whether a desktop merchant SHOULD get a collapsed filter bar is a design judgement with no written acceptance criterion for MKT-002 to settle it against**, so it is in the decision register, not the build queue. **(c) NOT IMPLEMENTED — 'simple by default' on the COUPON FORM, the row's second named half.** Coupon create and edit are each one flat grid of roughly 30 controls with no advanced section. `x-ss.advanced-fields` already exists and is proven on `product/create.blade.php:96-166` and `product/edit.blade.php:148-196`, so this is wrapping existing fields in an existing component twice. Which fields count as advanced is a design judgement, not a business policy — no threshold, cadence, discount or monetary rule is implied — so this one IS buildable. **(d) NOT IMPLEMENTED — any of this on the admin API**, so the shipped Flutter app has none of it. The vocabulary and predicates are already factored into `TableFilterMemory` and the five DataTables; an API leg must reuse them rather than copy them. **STATE: PARTIAL**, and the verdict label survives the correction — but for a different reason than the row gave. |
| `MKT-003` | Coupons, automatic discounts and BOGO | **PARTIAL** | BOGO does not apply to variant products AT ALL. Both of the only two call sites that invoke the rule engine gate on `empty($cart_value->variant_id) && $cart_value->variant_id == 0` — app/Models/Cart.php:594 and … |
| `MKT-004` | Static and dynamic customer segments | **PARTIAL** | **BOTH HALVES NOW EXIST FIRST-PARTY AND REACH A MERCHANT SCREEN — 2026-11-21.** The original measurement stands as history: neither half was a usable segment feature. DYNAMIC existed only in LynomiaChat Audiences, behind an engineering kill switch (`LYNOMIA_INTEGRATION_ENABLED` defaults false and both env files set it false), so **no store could reach it as shipped**, and its `audience_fields` live in a remote system this repository does not own. STATIC had no dedicated table; a review lens refuted "nowhere" only in spirit, finding that vendored `ProductPricing` persists a merchant-picked customer list per pricing rule — a static membership set in all but name, welded to a pricing rule and unreachable as a segment. **(a) WHAT IS DELIVERED.** `customer_segments` + `customer_segment_members` (dev-only migration, documented no-op `down()`), `CustomerSegment`, `SegmentDefinition` and `/customer-segments` with a list, a create form, a member editor and a per-segment page. **ONE TABLE AND ONE `kind` COLUMN FOR BOTH KINDS**, deliberately: `CustomerSegment::customers()` answers a static segment from its rows and a dynamic one from its rule, and no caller branches — which is what stops this becoming two half-features that disagree about what a segment is. **(b) THE DYNAMIC HALF IS A SAVED PREDICATE OVER DATA THE APPLICATION ALREADY HOLDS**, not a second engine: five rules (at least / at most N orders, ordered since, NOT ordered since, has a basket left behind), each a fact, each in an allowlisted vocabulary, re-sanitised ON READ because the row outlives the code — the discipline `SavedView` already applies. Nothing in the column reaches SQL; the JSON supplies values only, each through its own coercion. **No rule ships a number**, pinned by a comment-stripped source census. Rules combine with AND and the screen says so. An EMPTY definition matches **nothing**, never everything — the dangerous reading would address a store's whole customer base. **(c) THREE CORRECTNESS CHOICES WORTH NAMING, each measured.** `max_orders` uses a COUNT SUBQUERY and not `whereHas(..., '<=', N)`, which requires one related row and would silently skip the customers who have never ordered — the ones a merchant filtering "at most 1 order" is looking for. `not_ordered_since` uses `whereNotExists` and not a `<` date comparison, which needs a row to be false about and would report a store's dormant customers as active. And `orders.is_guest = 0` throughout, because `orders.customer_id` defaults to 0 and a guest checkout would otherwise attribute a stranger's order to whichever customer holds that id. **(d) A LIVE CACHE DEFECT IN THE FIRST VERSION, FOUND BY THE TESTS AND NOT BY REVIEW.** `Customer` is one of the 79 `Cachable` models, and `CacheKey::getBindingsSlug()` reads the MODEL's fresh query bindings rather than the builder's — so a value bound into an `Expression` column (which a count subquery is) contributes nothing to the key. Measured: `min_orders >= 2` then `min_orders >= 1` in one request returned **the same rows**, and `flushCache()` between them changed the answer. In production (`CACHE_STORE=database`) that stale answer outlives the request, so a merchant would read one segment's members under another's name until an unrelated `Customer` write flushed the tag. `customers()` now calls `disableCache()`, with a behavioural ratchet and a source ratchet. CLAUDE.md records three measured false readings from this trait; this is a fourth, and the first in first-party code rather than in a test. **(e) AUTHORIZATION IS `Manage Customer`, REUSED AND SEEDED.** The same name `/customer` requires, because a segment lists the same people with the same e-mail addresses; ordering is operator then tenant owner then permission, and no new name is introduced (a name absent from `Utility::addNewData()` cannot exist as a row and evaluates false for everybody, the owner included). The store is `OperatorStoreSelection::reportStoreId()`'s, never request input — a posted `store_id` is ignored and an operator with nothing selected is refused rather than editing store 1's segments (GAP-223(b)). Bilingual: 35 Arabic strings, and the surface's glob was added to `ArabicUiCoverageTest` **in the same change that created it** rather than in a later audit. **(f) WHAT KEEPS THIS PARTIAL, named rather than deferred quietly.** A **SPEND RULE IS ABSENT BY DECISION**: spending is held in whichever currency each order was taken in, the metric layer refuses a mixed-currency total rather than summing one, and a segment cannot "refuse" — it would silently EXCLUDE every customer whose orders are in another currency and the merchant would never see it. That needs an owner decision about denomination, and the screen tells the merchant the rule does not exist and why. **A SEGMENT IS ALSO NOT A SENDER**: nothing here messages anybody, and a test asserts the screen offers no send control, because who may be messaged and on what consent is MKT-007 and D8, whose enforcement is off by owner decision. And the LynomiaChat dynamic half remains unreachable behind its kill switch — this is a first-party alternative, not a fix for that. Evidence: 41 focused tests (21 definition and membership, 20 screen), 18 mutations — 17 caught, 1 declared (a membership-row store predicate that the outer `customers.store_id` already covers, measured, and whose over-claiming comment was corrected). |
| `MKT-007` | Recover carts and incomplete payments, without duplication | **PARTIAL** | **DETECTION, DEDUPLICATION AND SCHEDULING NOW EXIST; SENDING IS DELIBERATELY OFF — 2026-11-21.** The original measurement: "NO AUTOMATED OR SCHEDULED CART RECOVERY. Recovery is one merchant click per cart row." Its last clause ("the only scheduled commands in the whole tree are `zid:process-events` and ...") is now historical: ANA-003, ANA-009 and this slice all schedule. **(a) WHAT WAS ALREADY THERE AND IS REUSED RATHER THAN REBUILT.** The duplicate guard at the SEND step (`NudgeLedger`, keyed on the logical action with no clock in it) and the cadence limb (`NudgeThrottle`, built with its number absent by owner decision) are GAP-219's; the consent gate at the sender (`MarketingSendGate`, enforcement `off`) is D8's; the per-basket follow-up click (`CartController::abandon_carts_emailsend`) is pre-existing and untouched. What was absent was **detection** — nobody looked unless a person remembered to open a screen. **(b) WHAT IS DELIVERED.** `RecoveryCandidates` detects two kinds over existing data: an abandoned basket (a `carts` row older than the merchant's age whose owner has not BOUGHT since) and an incomplete payment (a `store_order_financials` row at `unpaid` or `pending` older than the merchant's age). `marketing_recovery_candidates` is the queue, unique on (store, kind, subject). `marketing:detect-recovery-candidates` runs hourly with `withoutOverlapping()`. `/recovery-queue` shows the queue and takes the two ages. **THERE IS NO DEFAULT AGE**: a store that has set nothing detects nothing, pinned by a comment-stripped source census — the same rule ANA-009 is built on, because how long before a basket counts as abandoned is a marketing judgement. **(c) NOTHING IS SENT, AND THAT IS ASSERTED THREE WAYS.** Every queued row is written `held` with the reason IN THE ROW (`consent_enforcement_off` today), the screen states in words that automatic sending is off and which gate says so, and a source test asserts the sweep references no sender at all — so flipping a config value cannot start it sending. **WHY THE QUEUE EXISTS IF NOTHING IS SENT**, which is the question worth answering in advance: a pipeline with no memory would, on the day sending is approved, discover every abandoned basket in the store's history and message all of them. A queue whose rows carry `detected_at` lets that backlog be released deliberately, aged out or ignored. Building the memory now is what makes switching sending on a decision rather than an incident. **(d) FOUR CORRECTNESS CHOICES, each with its own test.** `partially_paid` is NOT an incomplete payment — money arrived, so "you did not pay" is the wrong message and "you still owe X" is a different one. A GUEST order IS listed, with a null customer, because it is real money that never arrived and dropping it for who placed it would hide it. A basket belonging to nobody (`carts.customer_id` defaults to 0) is skipped. And **"has ordered since" means "has BOUGHT since"** — the first version read it as "has an order row since", so a shopper who abandoned a basket and then started a checkout they never paid for was treated as RECOVERED and dropped from the list. That is the opposite of the truth: they are further down the funnel and more worth following up. Found by the two-kinds test failing, fixed by requiring the order's ledger row to be out of the same unpaid statuses, and pinned by its own named test. **(e) A CENSUS WAS SHARPENED RATHER THAN EXEMPTED.** `ConsentLedgerCensusTest` held that only a WIRED seam may name `MarketingSendGate`, because until now every file that named it was one. This slice is the first that separates "names the gate" from "sends through the gate": three files read `mode()` to decide what to RECORD and what to SAY. Adding them to `GATE_CALLERS` was rejected and the rejection is recorded — membership there also exempts a file from the `->decide()` rule, and these must stay subject to it. They get a `GATE_MODE_READERS` list instead, still subject to `->decide()`, plus a new assertion that a mode reader references no sender; three mutations prove the exemption is not a hole. **(f) WHAT KEEPS THIS PARTIAL.** SENDING. The requirement is about recovering carts, and today the pipeline detects, queues and tells the merchant — it does not message a shopper without a human clicking. That is the owner's instruction (automatic promotional sending stays disabled until the required consent enforcement is approved and active), and it is recorded as `GAP-226` with the two switches that would release it. Also absent: any recovery of an incomplete payment beyond listing it — there is no "pay now" link, which would be its own slice and its own security review. Evidence: 34 focused tests (18 detection and sweep, 16 screen), 26 mutations — all 26 CAUGHT, 3 of them only after the first run exposed three real coverage gaps (a one-element store list that hid a sliced loop, a detector bound the form's validator was answering for, and a page-wide `assertSee` that matched the card instead of the row). **(g) WHAT AN INDEPENDENT AUTHORIZATION REVIEW FOUND, AND WHAT IT DECIDED NOT TO CHANGE.** It confirmed no cross-tenant read or write on any path including the console, that the two subqueries' predicates are on the right tables, that no observer, event or model hook fires on the new table, and that nothing the sweep or the screen reaches can send. It found **one behavioural defect**, fixed here and described in (d): the recovery subquery's INNER JOIN made "no ledger row" mean "no order", so a shopper whose order lost its `store_order_financials` row to `OrderObserver`'s swallowed exception would have been chased about a basket they had bought from. It also found a latent `LogicException` in MKT-004 (`CustomerSegment::definition()` shadowed the `definition` column, so Eloquent would resolve it as a relationship and throw on any instance where the attribute was unset — renamed to `rule()`), a membership delete whose redundant `store_id` predicate would have **preserved** the mis-stamped orphan its own docblock said must not survive, an unpaginated index running one count per row, and four tests weaker than they read: the "seeded permission" premise (`grantPermission()` creates the row, so the case would pass for a name absent from `Utility::addNewData()`), two page-wide absence ratchets that covered the layout and sidebar rather than the feature's own markup, and — measured by a mutation — a join-key test that passed by ID COINCIDENCE because the fixture's `orders.id` and `store_id` were both 1. All fixed; the two sender vocabularies are now ONE shared constant, because review found each list missing names the other had. **TWO OBSERVATIONS DELIBERATELY NOT ACTED ON, recorded as choices:** `isAbleTo()` is a union across a merchant's own stores (pre-existing in every report and settings screen, `MerchantPermissions` exists for it, within one tenant — fixing it on these two screens alone would make them inconsistent with twenty others); and the queue is gated on `Abandon Cart` (the SEND permission) where the existing READ of the same data is `Manage Cart` — a narrowing for a `Manage Cart` holder, and for an `Abandon Cart`-only holder a list of basket and order ids with no PII, which is coherent since that permission already authorises messaging a shopper about a cart. |
| `MKT-008` | Respect customer eligibility and consent for messages | **PARTIAL** | A customer-level consent flag: `customers` has NO consent/eligibility column at all. Read the create migration (database/migrations/2023_12_15_112855_create_customers_table.php, all 25 columns) and `Customer::$fillable` — there … |
| `MKT-009` | Lynomia integration when ready, without duplication | **PARTIAL** | **Corrected 2026-11-22. The row's "NO GUARD" is stale as written; what it describes as missing is half built.** **(a) IMPLEMENTED — a duplication guard exists and the previous row did not mention it.** `tests/Unit/Marketing/ShopperMessagingDuplicationTest` pins the first-party side. **(b) STILL TRUE, AND IT IS THE SUBSTANCE OF THE REQUIREMENT — there is NO RUNTIME guard between the first-party shopper-messaging path and Lynomia, and neither side can see the other.** Measured by behaviour on 2026-11-22: `grep -rn 'NudgeLedger|NudgeGate|MarketingNudgeSend|marketing_nudge_sends|NudgeThrottle|AbandonedMessageDispatch|MarketingSendGate|ConsentLedger' packages/workdo/LynomiaChat/` returns **ZERO**, and `grep -rni lynomia app/Services/Marketing/ app/Support/Marketing/ app/Services/AbandonedMessageDispatch.php app/Http/Controllers/RecoveryQueueController.php app/Console/Commands/DetectRecoveryCandidates.php` returns **ZERO**. Both competing routes still resolve: `POST abandon-carts-messagesend` (`carts.messagesend`) and `POST abandon-wishlist-message-send` (`wishlist.message.send`, `WishlistController.php:679` blockedReason, `:711` handOver). **(c) GENUINELY BLOCKED — a merchant-reachable Lynomia surface in a default-seeded installation.** The code is extensive (99 resolving routes, a menu listener, an overview screen). Enabling it for a real merchant is **explicitly reserved by `config/lynomia.php:21-25` pending the APP_KEY / secret-exposure prerequisite** — an owner decision tied to a security precondition. A dev/test fixture is small and unblocked (`LynomiaStagingFixtureSeeder` already exists in the package). **(d) NOT IMPLEMENTED — any inbound link to `{storeSlug}/communication-preferences`**, the ONLY first-party surface that can record a shopper's marketing GRANT. The page is routed and reachable only by typing the URL. Small: one footer or account-menu entry in four layout copies, the Arabic string and its glob. Note the surrounding feature is inert by owner decision (D8 enforcement `off`), so linking it changes what a shopper can RECORD, not what any sender does. **STATE: PARTIAL.** (b) is the real remaining engineering; (c) is owner-blocked on a named security prerequisite; (d) is buildable now. |
| `MKT-010` | In-store conversion tools, linked to the themes | **PARTIAL** | **THE ROW'S HEADLINE SENTENCE WAS STALE IN ALL THREE CLAUSES — corrected 2026-11-22 and verified by direct read.** It read: "greentic's product card omits the quick-view/compare hook entirely … calls productSalesPage (line 5) and ProductcardButton (line 42) but NEVER `Product::actionLinks()`." **greentic DOES call it**, at `themes/greentic/views/components/product-card.blade.php:20`, inside a `<div class="absolute top-4 right-4 z-10">` at `:19`. Both cited line numbers had also moved: `productSalesPage` is at `:12` (not 5) and `ProductcardButton` at `:58` (not 42), because a ten-line explanatory comment was added at `:1-10`. **This was closed as `GAP-220` on 2026-11-21 and the matrix row was never updated** — a governance failure, not an engineering one. **(a) IMPLEMENTED — the hook is at parity across all four card copies** (greentic `:20`, techzonix `:20`, stylique `:20`, fallback `resources/views/components/product-card.blade.php:20`) and the wrapper is now styled rather than inert: `resources/views/front_end/hooks/action_link.blade.php:20` carries `class="ss-product-actions supdiv"` and `public/css/store-syria-ds.css:7542-7570` styles it. The dead inline `top: 40px` is gone. **(b) NOT IMPLEMENTED — the brand-colour token two of the three themes need is never declared**, so modules that tint with it fall back to a generic blue on those themes. Two declarations, each the RGB triplet of a colour the theme already declares (`#39843c`, `#9952e0`). Small, no decision. **(c) NOT IMPLEMENTED — the conversion rail does not mirror in Arabic** and collides with the chat/WhatsApp rail there. Small for the CSS (logical properties); the three-theme `right-4` to `end-4` change is medium because it must be done in all three at once and captured. **(d) NOT IMPLEMENTED — no Arabic/RTL coverage ratchet reaches any of these surfaces**, so a conversion string added in English only would not fail CI. Small to add the globs; the backlog they surface is unknown until added, because globs cover retroactively. **(e) NOT IMPLEMENTED — any in-store conversion tool in the admin API**, so the shipped Flutter app cannot see or configure one. Medium. **ONE BULLET OF THE PREVIOUS ROW WAS FACTUALLY WRONG WHEN WRITTEN** (the claim about which vendored modules tint with `rgba(var(--primary-color-rgb …))`) and is withdrawn rather than carried forward. **STATE: PARTIAL**, with (b), (c) and (d) buildable now and none needing an owner decision. |
| `ANA-001` | A centre for sales, finance, products, customers and marketing | **PARTIAL** | FINANCE is not in the centre. The Reports group has no finance screen and no finance permission, and ReportController's 3,835 lines contain 0 occurrences of payment_status, refund, cost_price, profit or margin ('tax' only as a … |
| `ANA-002` | Comparisons, filters and saved periods | **PARTIAL** | **THE SENTENCE EXPLAINING WHY THIS WAS PARTIAL IS FALSE FOR SIX SCREENS — corrected 2026-11-22, verified by direct read.** It read: "`ReportController`'s report screens have **no period filter at all** — measured, 0 of 24 `resources/views/reports/*.blade.php` contain `type=\"date\"` or a date-range control." The grep is **literally true and structurally misleading**: the input is not in those files because **it lives in a shared component**, `resources/views/components/ss/report-filter.blade.php` — four preset chips `name="chart_data"` at `:62` and `<input type="date" name="date">` at `:69`. The denominator was wrong too: there are **25** such blades, and only 12 are screens; the other 13 are AJAX fragments and row partials. **(a) IMPLEMENTED AND VERIFIED — a period filter on SIX report screens.** `reports/index.blade.php`, `order_report.blade.php`, `bar_chart_order_report.blade.php`, `sale_by_product.blade.php`, `sale_by_category.blade.php`, `sale_by_brand.blade.php` all render `<x-ss.report-filter>` and post `chart_data` + `Date`. **The project's own suite already ratchets this**: `tests/Feature/DesignSystem/ReportFilterBarTest::test_each_report_screen_uses_the_shared_bar` (`:138`) with a data provider naming those exact six files. **The previous row contradicted a passing Feature test in this repository.** **(b) IMPLEMENTED AND VERIFIED — all three capabilities on `/analytics`**: prior-period comparison on the two count tiles (money tiles excluded on ledger-coverage grounds), `AnalyticsPeriod` presets + custom range with disclosed clamps, and `SavedView`-backed saved periods. Unchanged by this correction. **(c) NOT IMPLEMENTED — a DATE-RANGE control (two-ended window) on any report screen.** The handlers' arithmetic already supports two distinct bounds; the server limb exists and is already driven by a test. Small-to-medium. Evidence note: `order_category_reports` and `order_brand_reports` are the two suite-reachable handlers and can carry real Feature evidence; the other four need the MySQL harness. **(d) NOT IMPLEMENTED — a period filter on the other SIX report screens** (`stock_report`, `top_5_reports`, `orderStatusReport`, `order_country_Report`, `downloadable_product_report`, `finance_report`). Medium for five. **`finance_report` is already settled by owner decision D1 (Option A — narrow-but-never-widen, answer from where the record begins, refuse a window ending before it)**, so wiring it is engineering, not new policy. **(e) NOT IMPLEMENTED — saved periods on any report screen.** No migration needed: `saved_views` already exists with `(store_id, created_by, screen, name)` unique and the security shape is solved (ownership columns non-fillable, resolved through `forCurrentPrincipal()`, never `find()`). The work is a vocabulary entry naming the report screens' own keys — `chart_data`, `Date`, which are **NOT** `ss_period`/`ss_from`/`ss_to`. **(f) NOT IMPLEMENTED — a period filter on the merchant dashboard (web) and the Flutter dashboard/statistics screens.** This is an **API-contract change, not a policy decision**: `Api\DashboardController::dashboard()`'s tiles are captioned "all time" in the app and `ApiDashboardFigurePeriodTest` asserts that caption is true, so narrowing the counts requires the Flutter labels to change in step. Phase 02 parity work. **STATE: PARTIAL**, with (c), (d), (e) and (f) buildable and none requiring an owner decision. |
| `ANA-003` | Custom reports, export and scheduling, permission-gated | **PARTIAL** | **This row was re-measured on 2026-11-22 and found ACCURATE — the only one of the nine that was.** Its statement of what keeps it partial stands unchanged: custom reports do not exist, and the 24 `ReportController` screens have neither export scheduling nor a period filter. Recorded here because an accurate row is evidence too, and because the previous text carried a self-declared historical clause that could be misread as current. **(a) IMPLEMENTED AND VERIFIED — export and scheduling for the analytics centre.** `/analytics/export` ships the same figures as the screen, and `analytics_report_schedules` + `ScheduledReportRunner` + `analytics:send-scheduled-reports` run hourly. The scheduled file is asserted **byte for byte** identical to the downloaded one, so the two cannot drift. Authorization is **re-checked at send time against the owning user** — a schedule outlives the session that made it — and the recipient is not a parameter. **(b) NOT IMPLEMENTED — custom reports.** A merchant cannot define a report: choose columns, measures or groupings, anywhere. The only schedulable artefact is the fixed analytics export. This is what keeps the row PARTIAL and it is unchanged. **(c) NOT IMPLEMENTED — server-side export, and therefore export scheduling, for the 24 report screens.** **Bounded by testability rather than effort, and this is the sequencing constraint that matters:** most of `ReportController` cannot run under the suite (37 `MONTH(` / 10 `YEAR(` in `selectRaw`, absent from SQLite, so those handlers answer HTTP 500 in a Feature test), so an export written there would be unverifiable. Only `order_category_reports` (1893-2360) and `order_brand_reports` (2382-2903) are measured to hold **zero** MySQL-only constructs. The honest order is the one `GAP-221` already records: do those two, then either stand up a MySQL harness or move the date grouping to Eloquent. **(d) IMPLEMENTED BUT UNREACHABLE — pausing a schedule.** The capability exists in the code and no screen exposes it, which for this requirement is ABSENT. Small: a pause/resume control, a paused state in the *Last sent* column so a dormant row does not read as live, and one test. **(e) NOT IMPLEMENTED — any of ANA-003 on the admin API.** The shipped Flutter app has no report, export or schedule endpoint at all. Constrained rather than blocked: a new endpoint must not introduce a 401 on a path the client already calls, because the app force-logs-out on any 401. **STATE: PARTIAL.** (d) is the smallest real win; (c) is large and testability-bound; (b) is the requirement's core and is open. |
| `ANA-004` | Conversion, device and channel analysis | **PARTIAL** | **THE PREVIOUS MEASUREMENT WAS STALE AND IS REPLACED (2026-11-22, 49-agent read-only measurement, 22 claims survived adversarial verification and 22 were refuted). It said "CONVERSION ANALYSIS -- absent entirely" on the strength of a grep for `conversion_rate|conversionRate|funnel|add_to_cart_rate|checkout_rate`. The method is called `conversion()`.** This is the THIRD row in this matrix found stale because a census looked for the wrong identifier, and here there is a specific trap: the word *channel* has FOUR unrelated meanings in this repository (marketing-consent channel, notification channel, Lynomia chat channel, and sales channel), so a name-based census over it cannot land. **(a) CONVERSION EXISTS.** `MerchantAnalyticsFigures::conversion()` (`app/Support/Metrics/MerchantAnalyticsFigures.php:378-399`) is orders / storefront page views as a percentage to two decimals, over ONE shared window; it is a tile on `/analytics` under `ReportPermission`, in the CSV export from the same array the Blade is handed, and in Arabic (`"Conversion": "معدل التحويل"`). A zero denominator returns **no number and says why** rather than 0%; a ratio above 100% is **disclosed** rather than clamped (POS and manual orders log no page view). Suite-reachable -- no `MONTH(`/`YEAR(`/`DATE_FORMAT` anywhere in the file -- and tested (`MerchantAnalyticsFiguresTest::test_conversion_is_orders_over_visits` and four more). **(b) DEVICE EXISTS, on FIVE merchant-visible surfaces**: the `/analytics` table, its CSV, the scheduled-report e-mail attachment, the pre-existing `/themean-alytic` donut, and the shipped Flutter admin app's donut from `api/admin/staticsdata`. Data is `shetabit_visits.device` (NOT a table called `visits`), written per themed storefront request; the detector's vocabulary is **measured closed at 148 rule keys**, so no crafted User-Agent can inject a label. `/analytics`'s breakdown is store-scoped by an EXPLICIT predicate, windowed `startOfDay()..endOfDay()`, and names an unrecorded device as an absence. **(c) CHANNEL EXISTS IN TWO SENSES, AND ONE OF THEM IS NEVER AGGREGATED.** A referer-host breakdown is on `/analytics` -- and is deliberately labelled **"Referring pages", never "channel"**, with a missing referer labelled `No referring page recorded` rather than `Direct`, and its 500-row cap disclosed. Separately `orders.order_source` IS a real sales-channel column (`string(20)`, nullable, composite index `(store_id, order_source)`, vocabulary exactly `pos|manual|storefront`), merchant-visible as a Source column and filterable -- **but it is never aggregated anywhere: there is no "orders by channel" figure, chart or breakdown on any surface.** **(d) WHAT IS GENUINELY ABSENT (31 items measured, NONE blocked by an owner decision):** no funnel, no stage counts, no add-to-cart or checkout rate -- and no table could answer them, because `carts` deletes the rows that converted and nothing records a checkout attempt; **no link at all between a visit and an order**, so conversion can never be segmented by device, channel, product or landing page; no UTM parsing (though UTM values ARE retained verbatim in the visits table, so the data is there and nothing reads it); no marketing-channel classification; no device-CLASS rollup (raw model names, ungrouped); no bot or crawler exclusion anywhere; no de-duplication of any kind on the conversion denominator; no coverage-start object for visits although the money tiles on the same screen have `LedgerCoverage`; no baseline or delta on the conversion tile although BOTH of its inputs have one; and no operator cross-tenant view. **(e) GOVERNANCE DEFECT FOUND BY THE SAME MEASUREMENT: ANA-004 had no gap-register row at all**, while every neighbouring ANA requirement has one -- so none of the above was tracked anywhere. Opened as `GAP-227`. **(f) STILL PARTIAL, and the reason is now precise rather than wrong:** the three named analyses each exist as a store-wide figure and none exists as a CROSS-TAB, which is what "conversion, device and channel analysis" asks for. |
| `ANA-005` | Separate sales, collection, settlements and profitability | **PARTIAL** | **THE ORIGINAL MEASUREMENT ON THIS ROW WAS STALE AND IS CORRECTED HERE (2026-11-21).** It read "COLLECTION HAS NO FIGURE", on the evidence that `sum('paid_amount')`, `SUM(paid_amount)` and `sum('remaining_amount')` appear ZERO times across app/, resources/ and packages/. That grep is **still literally true and it misleads**, because collection is not computed from `orders.paid_amount` at all: it is `App\Support\Metrics\CollectedCustomerPayments`, which reads `store_order_financials` and is dated by `paid_at`. A census for the wrong identifier reports absence, which is the same failure mode that let a cross-tenant stock drain through a `customer_id` sweep. **ALL FOUR OF OWNER DECISION D2's FIGURES (2026-11-17, with D1 Option A) NOW REACH A MERCHANT SCREEN**, each under its approved label and each saying what it is not: *Order value, including shipping and tax* and *Order value* on the sales report (`reports/_sales_stats.blade.php`, P5-3e); *Payments received* on `/finance` and `/analytics` (P5-16) **and, since this change, on the sales report beside Order value** — the one piece the labelling proposal recorded as decided-but-unbuilt; *Available to withdraw* on `/finance` with the D2-mandated "A running balance, not revenue." caption; *Estimated gross profit* on `/finance` and `/analytics`. The sales-report figure reads through the SAME assembler as the other two ledger figures (`FinanceLedgerFigures`, extended to accept a narrowing window), so there is one definition of collection, one caveat vocabulary and one coverage rule rather than a second copy. D1 Option A is enforced centrally: a caller may narrow the verified period, never widen it; a request reaching back past the ledger is answered from where the record begins **with the tile's own period replaced by the span actually read**, and one ending before the record begins is **refused with the date records start** — never rendered as a zero. The window mirrors the handler's own `whereDate` bounds rather than `chartPeriodLabels`'s prose, because the point of the tile is to cover the same orders as the six beside it. Neither handler is suite-reachable (5 `MONTH(`/1 `YEAR(` and 12/4), so the assembler, the partial and the handlers' source are pinned by `SalesReportCollectionFigureTest`, `SalesStatsPassesItsCollectionFigureTest` and `StatHintIsVisibleTest`, and both handlers are driven end-to-end on real MariaDB by `tests/Support/Security/bin/verify-ana005-sales-collection-on-mysql.php` (22 checks). **WHAT KEEPS THIS PARTIAL, measured not inferred:** (a) **RESOLVED 2026-11-21, so this is no longer what keeps the row partial.** The SETTLEMENT figure now goes through the metric layer: `WalletEntitlementFigure` reads `MerchantWalletEntitlement` and renders *Available to withdraw* as an `<x-ss.stat>` carrying the WALLET's own currency code, with the four sibling wallet figures moved in the same change. The wallet currency is written once at provisioning and is not rewritten when `defult_currancy` changes, so the two can disagree — the tile states both and converts nothing, and a store whose wallets span more than one currency gets a refusal and a list rather than a total. `GAP-222` CLOSED; `NetFinancialReceipts` still reaches no surface. (b) 22 of the 24 `ReportController` screens still show demand figures with no collection, settlement or profit counterpart, and `/finance` carries no *Order value*, so no single screen lets a merchant compare all four. (c) The two sales exports carry the screen's caveats (P05-15) but only the chart SERIES — they never carried the summary totals, so the seventh tile adds no export gap; a per-day collection series would be new metric work and is not requested by the approved proposal. **THREE THINGS THE AUTHORIZATION REVIEW OF THIS SLICE ESTABLISHED, recorded here rather than discovered later.** (i) The figure now ALSO renders behind `Manage Order Reports` (`ReportPermission` maps both handlers to `self::ORDERS`), where before it sat only behind `View Finance Dashboard` and `Manage Reports`. So a merchant's delegated "order-reports analyst" — a role carrying `Manage Order Reports` and neither of the other two — now reads the tenant's collected cash and its ledger-gap counts. Within one tenant, and implied by the owner's own approval of this placement in the labelling proposal, so it is not a defect; it is a permission consequence worth being on the record. (ii) A PLATFORM OPERATOR WHO HAS CHOSEN NO STORE gets no tile: `getCurrentStore()` returns the literal 1 for them, so without a limb this screen would have shown store 1's collected cash while `/finance` refuses the same principal the same assembler. The six demand tiles beside it still show store 1's order value — pre-existing, `GAP-223(b)`. (iii) `GAP-223(a)`: on 33 days in every five years the card's `last-month` label names a different month from its figures, for all seven tiles, because the handler's window uses `strtotime('-1 month')` and its label uses `'first day of last month'`. Measured over 1,827 days. |
| `ANA-006` | Do NOT claim precise profitability when cost or fee data is missing | **PARTIAL** | **The fee half of this row is entirely true and was re-established by behaviour on 2026-11-22, not by repeating its grep. Two corrections and one NEW DEFECT.** **(a) IMPLEMENTED — and the row under-counted the blast radius by 3x.** It said "the new `/finance` *Estimated gross profit* tile states what it leaves out", naming ONE surface. The figure and its hint now reach **FOUR**, all from the same assembler: `/finance` (`resources/views/finance/index.blade.php:133`), `/analytics` (`resources/views/analytics/index.blade.php:465`), `/finance-reports` (`resources/views/reports/finance_report.blade.php:39`, routed at `routes/web.php:1260`), and the analytics CSV (`AnalyticsExportRows.php:41` through `FigureCsv`, which writes each figure's own disclosure as a cell). Verified by direct read 2026-11-22. Anyone planning a wording change must touch four surfaces. Note for sequencing: `ReportController::financeReport` (`:746-773`) contains **zero** `MONTH(`/`YEAR(`/`selectRaw`/`DB::raw`/`whereRaw`/`havingRaw`/`orderByRaw`, so unlike most of that file it **IS** suite-reachable. **(b) NEW DEFECT, FOUND BY THIS RE-MEASUREMENT — the missing cost is not a passive schema artefact; it is actively unrepairable from the merchant web admin.** `ProductController::update()` validates `cost_price` as `required|numeric|min:0|lte:price` at `:1869` and **never assigns it**. The only `cost_price` write in the file is `:837`, inside `store()`'s simple-product branch. So a merchant who omits a cost at creation can never add one afterwards through the product form, and the "at least N paid orders have no product cost on record" disclosure can never be driven to zero by any action available to them. This is a correctness defect in its own right and is logged as such rather than left inside a disclosure row. **(c) PARTIALLY IMPLEMENTED — the fee OMISSION is now disclosed (2026-11-22); the fee DATA is still absent.** `gross_profit` is `(product_amount − discount_amount) − product_cost` and subtracts no gateway or processing fee. `MetricCaveat::EXCLUDES_PAYMENT_FEES` now says so, unconditionally, on every surface that renders the margin figure's caveats — it states the omission, invents no rate, estimates no fee, reads no gateway and changes no figure's value, which is why it needed no owner decision. Evidence: 4 tests (all 4 failed before), 4 mutations all caught, including one that made the disclosure conditional and one that let it displace `EXCLUDES_SHIPPING_AND_TAX`. **The fee DATA question remains the owner's (`D-N9`/`D-N13`):** `store_order_financials` still has no fee column — confirmed by reading its 19 columns on 2026-11-22 — so no figure can subtract a fee, only decline to claim one. **(d) STILL TRUE — the schema cannot tell "cost unknown" from "cost is genuinely zero"**, and `MetricCaveat::EXCLUDES_SHIPPING_AND_TAX` remains half untrue for inclusive-tax stores (`GAP-213(d)`). **STATE: PARTIAL**, with (c) buildable now and (b) raised as a new correctness item. |
| `ANA-007` | Show data quality, estimates and omissions | **PARTIAL** | **THREE SEPARATE CLAIMS IN THE PREVIOUS ROW ARE STALE — corrected 2026-11-22, each verified by direct read.** **(a) IMPLEMENTED — the row said "no merchant analytics surface labels any figure as an estimate, approximation or assumption".** Three merchant screens now carry a figure whose LABEL is the word *Estimated*: `resources/views/finance/index.blade.php:133`, `resources/views/analytics/index.blade.php:465`, `resources/views/reports/finance_report.blade.php:39`, all reading `profit` from `app/Support/Metrics/FinanceLedgerFigures.php:122-131`. An explicit ASSUMPTION is disclosed in words at `FinanceLedgerFigures.php:289-293` and `WalletEntitlementFigure.php:122-126` ("…counted in your store currency"), and a lower-bound statement at `FinanceLedgerFigures.php:128-129`. The grep was true of the English word stems and missed the feature. **(b) IMPLEMENTED — the row's Gap bullet said "the `MetricCaveat` vocabulary has zero consumers".** It now has one outside `app/Support/Metrics`: `app/Support/Reports/ReportFigureNote.php` (`:5,71,77,100,114,129`) calls `MetricCaveat::message()`, and that output reaches six report blades and five CSV exports (`ReportController.php:1258, 1293, 2207, 2705, 3271`). **(c) IMPLEMENTED — the same bullet said "`<x-ss.stat>` cannot display a hint at all".** It renders the hint as a VISIBLE `<p class="ss-stat__hint">` with `aria-describedby` on the value (the P5-11 change). **(d) NOT IMPLEMENTED — the one dedicated DATA-QUALITY SCREEN in the product is unreachable from any screen.** `/finance/unreconciled-captures` renders a `role=status` warning and nothing links to it. Small: one menu child or card link on `/finance`, behind the `View Finance Dashboard` permission the route already carries, plus a test that the link exists and resolves. No threshold, cadence or monetary definition involved. **(e) PARTIALLY IMPLEMENTED — the generic "render this figure's caveats" path reaches nothing.** 12 of the 14 `MetricCaveat` sentences never reach a merchant verbatim; every shipped disclosure is bespoke. Small-to-medium, and **a design question before it is a build**: either route the bespoke sentences through `MetricCaveat` (they carry counts the constants do not, so this means parameterising them) or declare the figures classes the single source and delete the unreferenced vocabulary. Either way no threshold or monetary rule is invented. **(f) NOT IMPLEMENTED — the admin (Flutter) API carries no caveat and no omission on any figure**, and has no analytics, report or finance endpoint at all. The sentences already exist server-side (`MerchantAnalyticsFigures.php:164`), so the server half is additive key work plus the Contract suite; the client half is a new widget slot in the second repository. **Note separately that `CLAUDE.md` §2 puts changes to public API compatibility under owner escalation even when additive** — a governance step, not a business-policy decision. **(g) NOT IMPLEMENTED — the customer report's four summary tiles disclose nothing, and one silently omits rows.** Small: four hints reusing the sentences the sibling charts already carry, plus the undated-customer count; the arithmetic is already in the handler. **Testability caveat: the renderer is `reports_chart` (`ReportController:84-448`, 21 `MONTH(`/`YEAR(` hits), so this needs a source census or the MySQL harness, not a Feature test.** **(h) NOT IMPLEMENTED — the `Orders` tile on the sales-summary card has no definition while the identically named `/analytics` tile does.** Trivial: one hint, already written on the sibling. **STATE: PARTIAL**, with (d), (g) and (h) buildable now, (e) needing a design call recorded in the register, and (f) carrying a governance escalation. |
| `ANA-008` | Document metric definitions and their sources | **PARTIAL** | **The sentence justifying this row's PARTIAL had three clauses; TWO are now wrong — corrected 2026-11-22.** It read: "`ReportController`'s screens and the six export handlers carry no definition or source text at all, and the definitions document covers the eleven metric-layer figures only." **(a) IMPLEMENTED — "ReportController's screens carry no definition … at all" is STALE for the DEFINITION half.** Measured by behaviour (what must a definition on a report screen be? a rendered string tied to a figure — the `<x-ss.stat> :hint` slot or an `<x-ss.card> :note`): **16 of the 25** `resources/views/reports/*.blade.php` now contain at least one definition or caveat string, with 13 `:hint=` call sites. Every money tile on the sales card carries one (`_sales_stats.blade.php:17,22,41,69`; `order_product_chart.blade.php:36`; `order_category_chart.blade.php:33`; `order_brand_chart.blade.php:33`). The hint is VISIBLE, not screen-reader-only. **(b) IMPLEMENTED — "the six export handlers carry no definition or source text at all" is STALE.** Five of the six emit a disclosure: `ReportController.php:1258, 1293` (`ReportFigureNote::moneyRowHint()`) and `:2207, 2705, 3271` (`ReportFigureNote::orderValueHint()`, which is definition **and** caveat). **(c) IMPLEMENTED AND VERIFIED — the `CustomerRetention` half closed on 2026-11-20.** `MetricDefinitionsAreDocumentedTest` pins the citations in **both** directions: every `definition()` must name a section the document has, and every numbered metric section must be claimed by exactly one class, so this class of drift cannot recur silently. **(d) STILL NOT IMPLEMENTED FOR A MERCHANT, BUT NO LONGER TRUE OF THE PRODUCT — corrected 2026-11-30 by the `SAAS-007` slice, and the correction is deliberately narrow.** The clause read "not one rendered string in the product says which table, column or record a figure comes from", and that sentence is now false: the operator's platform-revenue screen (`resources/views/superadmin/platform_revenue.blade.php`, the *Where these figures come from* block) renders a source sentence for each of its five figures, built by `SaasRevenueFigures::forPlatform()` and naming `plans.price`, `plans.duration`, `users.plan_expire_date` and `plan_orders` — the **first rendered source statement in this product**, with `PHASE-05-METRIC-DEFINITIONS.md` §20/§21 as its documented half and `PlatformRevenueFiguresStateTheirSourceTest` asserting that the document and the screen name the SAME records. **What that does NOT close is this clause's own scope.** The clause says *merchant-reachable*, and that screen is operator-only behind `PlatformOperatorOnly`, so **no merchant-facing figure states its source yet** and (d) stays open as written. It was done there because `SAAS-007` separates two kinds of money and the thing that MAKES them two is that they are read from different records — a disclaimer asks to be believed, a source can be checked. Small for the metric-layer figures (one presenter method plus a hint-composition change in `FinanceLedgerFigures`/`MerchantAnalyticsFigures`, both of which already build a notes array); medium if extended to the report screens, and blocked there by the inclusion-rule decision. **(e) NOT IMPLEMENTED — a metrics/analytics article in the bilingual documentation centre, or any in-product glossary a merchant can open.** The definitions document is engineering-facing. Medium: two locales x one category x roughly 4-6 articles plus a `_category.md`, written from existing text; the centre's loader, search and routing already exist. **(f) NOT IMPLEMENTED — any definition or source on the ADMIN API.** The dashboard figures the Flutter app renders carry none. Small-to-medium: the figures are already computed, so the work is mapping each response key to an existing sentence, plus a Contract-suite test. **(g) NOT IMPLEMENTED — nine of the 25 report screens define none of their terms.** All nine are stock/inventory lists or the reports index, **so no MONEY figure is undefined** — which is why this is (g) and not (d). One hint string per screen. **Testability varies and matters: `showOrderStatusReport` (`:3497`) and `showCountryOrderReport` (`:3536`) use only SQLite-valid constructs and ARE suite-reachable (`CountryReportHonestyTest` already drives the latter); `StockReport` (`:1775`) has zero raw constructs; but `top_product` (`:3275`) uses MySQL-only `SUBSTRING_INDEX` in two joins, so a screen test for Top Sales must be a source census or a MariaDB script.** **(h) NOT IMPLEMENTED — definitions for the figures that exist OUTSIDE the metric layer but on merchant analytics screens** (Conversion, Page views, Buyers, Repeat purchase, Devices, Referring pages). Small: six sections written from existing strings, plus extending `MetricDefinitionsAreDocumentedTest`'s reverse direction so an undocumented analytics figure fails. **STATE: PARTIAL.** (d) is the requirement's unmet half; (g) and (h) are buildable now with the testability constraints named. |
| `ANA-009` | Alerts and proactive analytics, with clear controls | **PARTIAL** | **THE THRESHOLD HALF NOW EXISTS, MERCHANT-CONFIGURABLE, AND THE OTHER HALVES STILL DO NOT — 2026-11-21.** The original measurement read: no sales-drop, trend, anomaly, forecast or threshold-on-a-metric detection anywhere in app/ or packages/workdo/. It also named the trap, and the trap is why only one half is built: deciding what counts as a "drop" — 20%? against last week? against the same week last year? — is a **business policy**, and this project does not invent those. **(a) WHAT IS DELIVERED.** `MetricThreshold` compares a period's figure against a floor **the merchant typed**, using the SAME metric objects the screens read (`CollectedCustomerPayments`, `GrossMerchandiseValue`), so an alert cannot disagree with the screen the merchant checks after receiving it. No new table and no new engine: the floor is an ordinary `settings` row, the same mechanism `out_of_stock_threshold` uses, and the dedup state is a `store_notifications` row. **THERE IS NO DEFAULT AND NO SHIPPED NUMBER** — a store has no thresholds until a merchant writes one, and `configuredFor()` returns an empty array for every store that has not, so on a platform where nobody has configured anything NOTHING fires. Three tests hold that, one of them a comment-stripped source census asserting the class carries no numeric fallback beyond the window length. A blank field means "do not watch this"; a typed `0` means "tell me if I take nothing at all"; those are different instructions and four tests hold them apart, because a single `empty()` anywhere in the chain collapses them silently in one direction or the other. **(b) "WITH CLEAR CONTROLS" IS THE CONFIGURATION SURFACE**, on `/analytics`: a field per metric, a window in days, and three hints that say what the comparison is (a floor, not a trend), where the notice goes, and that the check runs on the server. Same `ReportPermission` as the screen whose figures it bounds — named explicitly in `ACTIONS`, not left to the fail-closed fallback — so the audience is neither widened nor narrowed. The store is `resolveStore()`'s, never request input, and a posted `store_id` is ignored (asserted). An operator with no store selected is refused rather than configuring store 1 (`GAP-223(b)`). Bilingual: 11 Arabic strings, pinned by `ArabicUiCoverageTest`. **(c) `analytics:check-metric-thresholds`, hourly, `withoutOverlapping()`**, beside ANA-003's runner. Safe at that rate because the alert is deduplicated on the PERIOD, not the run — 24 ticks over one breached day write ONE notice. A mixed-currency period is **not compared at all**, because a floor is denominated in one currency and there is no rate at this layer; skipping is the honest outcome. **(d) WHAT KEEPS THIS PARTIAL, named rather than deferred.** TREND, ANOMALY AND FORECAST DETECTION REMAIN ABSENT — each needs a baseline or a seasonality rule, i.e. policy this slice is not entitled to write. And **DELIVERY IS DELIBERATELY UNWIRED**: the alert is written to the store's notifications and is NOT e-mailed and NOT pushed (`push_sent => false`, asserted as the contract). A merchant who never opens the bell is never told. Both are scope statements, not oversights, and the requirement is not complete while either holds. **(e) TWO DEFECTS IN THE FIRST VERSION, FOUND BY INDEPENDENT REVIEW AND NOT BY THE SUITE**, both recorded because each was invisible to a green test run. (i) The notification type was not in `MerchantNotificationController::TYPE_PERMISSIONS`, so the web bell and the admin API — both of which filter `whereIn('type', …)` — would have served it to NOBODY, operator included. It failed closed, so no disclosure; the feature simply did not work. Two existing ratchets caught it the moment it was measured, which is what they are for. Now mapped to `Manage Reports`: the same permission as the screen the figure comes from and the form that sets the floor, so `Manage Order` would have NARROWED it incoherently. (ii) `store_notifications.reference_id` is an `unsignedBigInteger` and the dedup key was written into it as the string `payments_received:2026-06-15`. **SQLite's type affinity stores that verbatim and the whole suite was green**; measured on MariaDB 10.11, a non-strict MySQL coerces it to **0** — so the first alert a store ever raised would match every later metric and every later day and suppress it, ONE NOTICE PER STORE EVER — and a strict one raises 1366, the writer catches it and NO alert is written. That is the P01-SEC-13 shape exactly. The identity is now split to fit its columns (metric in `reference_type`, window end as `Ymd` in `reference_id`), proved by `tests/Support/Security/bin/verify-ana009-alert-key-on-mysql.php` (19 checks, which also prove the OLD shape fails both ways), with an engine-independent ratchet in the suite and two cases that a mutation run showed were missing: two metrics in one window, and one metric in two windows. |
| `ANA-010` | Do NOT build a new accounting engine | **COMPLETE (machine)** | — |

- **Gap:** eighteen requirements with a measured status and no owner acceptance. **Two outrank
  the rest and are not actionable without an owner decision.** `MKT-008`: four message senders
  (`CouponEmail` ×3, `ReviewReminder`, the newsletter list, the back-in-stock push) consult no
  consent flag, `customers` carries no consent column at all, and there is no unsubscribe path
  anywhere — every sender named is in a **vendored** module and a consent column is a
  **persistent migration**, both standing owner decisions. `ANA-007`: the `MetricCaveat`
  vocabulary has zero consumers, and `<x-ss.stat>` cannot display a hint at all.
- **Evidence:** docs/development/phase-5/PHASE-05-MKT-ANA-MEASUREMENT-2026-11-17.md
- **Responsible:** Phase 05 for the `ANA-*` reporting ids; owner for `MKT-008` and for any
  change to a vendored sender.
- **Next action:** Do not let the measured statuses harden into acceptance. `ANA-010` needs a
  human reading before it counts toward the verified total; `MKT-008` needs an owner decision
  before any code moves; the rest are ordinary Phase 05 scope with a now-known starting point.

> **These eighteen do not change the requirement totals.** They were already inside the 181
> not-verified; what changed is that they now have measured statuses and citations instead of
> nothing. 169 verified complete and 181 not are both unchanged.

### `P05-GATE-01` — Phase 05 dependency gate

**Status: PARTIALLY IMPLEMENTED** *(re-traced 2026-11-22)*

- **Requirement (original wording / faithful reference):** "No Phase 05 metric may be built on an outstanding row above." The gate table lists P4-F145, P4-F032, P4-F124, P4-F127 (partial), P4-F126, P4-F127 (full verified refund), P4-F128 (reconciliation + finance-screen audit) and P4-F046 (webhook.site egress + Benefit capture).
- **Source:** `docs/development/phase-5/PHASE-05-EXECUTION-PLAN.md §0`
- **Owner decisions:** The gate derives from the owner's six financial principles. **Open: `D-N40`** — the residual owner actions on F128 and F046, and confirmation of the two decisions those documents record.
- **Expected behaviour:** Before any Phase 05 metric or report is built, the ledger semantics it reads are settled, so a figure means one agreed thing.
- **Actual behaviour:** *Measured 2026-11-22 by an adversarial review instructed to REFUTE the claim that this row was already done (frozen at `d60fed3a`). A ✔ marks what was then re-verified by hand against the code at this head; the rest is the review's own execution or reading, reported as such.* **Two of the gate's rows are part-built, and Phase 05 metrics were shipped on them without a record that the gate was satisfied.** **F046, three-quarters done.** The first-party public bin is gone ✔. **Benefit server-side capture verification — the thing the row names — is NOT implemented ✔:** `PaymentController` mentions `benefit` once, in an allowlist, and has finality branches for three other providers only. The finance document itself calls the branch writable; what is externally blocked is exercising it against the real provider. **Three vendored copies of the same public bin remain ✔** — in the Campaigns, Donation and LotteryPrizes payment services — and editing them, or choosing a callback destination, is the owner's. **F128, built and never run.** The reconciler is read-only and the finance adjustment now requires a reason and writes an audit row. But it has never produced a result on real data; it lives under the test namespace, which production installs omit; and the audit rows it writes have no reader anywhere in the product. The review also executed its third leg under `ONLY_FULL_GROUP_BY` and got a SQL error on an empty database — the CLI wrapper escapes it only by turning strict mode off. Approving and paying a withdrawal write audit rows with no reason, marked in the source as an open owner question. **F127 full verified refund** is delivered for offline payment types only: no refund leaves this server. **THE GATE RULE HAS NO RECONCILED RECORD.** *Payments received* is rendered on three screens while the plan's own gate table still lists F127-full, F128 and F046 as outstanding and contradicts itself forty lines later.
- **Evidence:** `docs/finance/P4-F128-SETTLEMENT-ENTITLEMENT-RECONCILIATION.md`, `docs/finance/P4-F046-BENEFIT-CALLBACK-AND-CAPTURE.md`; `tests/Feature/Commerce/FinanceAdjustmentAccountabilityTest.php` — every case of which drives the operator, never the delegated permission-holder or a merchant owner.
- **Gap:** Benefit capture verification; a real-data run of the reconciler; a reader for the audit trail; the reconciler's strict-mode fault and a MySQL harness for it; the vendored bins; and a gate table that agrees with itself. **Provenance:** the owner decisions on F128 and F046 are recorded only as engineering-written lines at the head of two finance documents, while the decision package's own header still reads *AWAITING DECISION* (`D-N40`).
- **Responsible:** Phase 05 financial workstream + owner decision on F128/F046
- **Next action:** Engineering: the Benefit verification branch behind a test seam; the reconciler's GROUP BY fault with a MySQL harness; reconcile the plan's gate table. Owner, consolidated as `D-N40`: a production-replica run of the reconciliation report, the callback-destination and vendored-bin decisions, and whether approving or paying a withdrawal needs a reason.

### `P06-01` — Phase 06 — source

**Status: PARTIALLY IMPLEMENTED**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `PARTIALLY IMPLEMENTED`, and the register was right.** Found by
> `GapRegisterAndTraceabilityAgreeTest`, the cross-document gate added the same day: the
> first seven disagreements were found by hand, and running the gate immediately produced
> five more, of which this is one. Checked against the code and the commit before this
> line was changed.
>
> The central claim of the original row -- "no Phase 06 requirement can be certified against an original" -- is now FALSE, and while it stood it was blocking five rows. Measured against `docs/development/master-plan/DECISION-ID-REGISTER.md`, which was recovered on 2026-11-16 and does carry the originals this row said did not exist.
>
> Evidence: `GAP-174` in `MASTER-PLAN-GAP-REGISTER.md`, (re-traced 2026-11-25). The original wording of this section
> is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** "Phase 06 — SaaS & Super Admin" — the phase name, quoted from the owner-authored master execution prompt, which quotes the approved Master Product Plan / Decision Register v1.0 of 2026-10-14 directly.
- **Source:** `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md:92 (owner-authored, preserved verbatim, marked not to be edited)`
- **Owner decisions:** docs/development/MASTER-PLAN-SOURCE-VERIFICATION.md §3.4 already records 'Any Phase 06 source at all' as unrecoverable; this pass independently confirms it.
- **Expected behaviour:** A Phase 06 requirements source exists against which delivery can be traced.
- **Actual behaviour:** VERIFIED IN THIS PASS: there is no Phase 06 source document of any kind. `docs/development/phase-6/` does not exist on disk (ls returns 'No such file or directory'), and `git log --all --name-only` across the entire history returns exactly three PHASE-6-* paths, all under docs/development/lynomia-integration/. The title above is the only owner-authored Phase 06 wording that survives anywhere in the repository.
- **Gap:** Everything below this row is DERIVED from summaries, not from an owner requirements document. No Phase 06 requirement can be certified against an original.
- **Responsible:** Owner — supply the Master Product Plan / Decision Register v1.0
- **Next action:** Obtain the original plan, in particular exclusions EX-001–EX-012, before Phase 06 is scoped. Note one small correction: MASTER-PLAN-SOURCE-VERIFICATION.md calls docs/development/phase-6/ an 'empty directory'; it does not exist at all, and never has in git history.

### `P06-02` — Phase 06 — scope (derived)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "SaaS subscriptions" (CLAUDE.md §4) / "SaaS administration, plans, subscriptions" (PROJECT-STATE.md §2).
- **Source:** `CLAUDE.md §4; docs/development/PROJECT-STATE.md:44 — both DERIVED summaries of the absent plan`
- **Owner decisions:** None found for Phase 06.
- **Expected behaviour:** Merchants subscribe to plans, are billed, and lose access when a subscription lapses.
- **Actual behaviour:** Substantial pre-existing infrastructure, with open defects recorded at Discovery and partly repaired since. Present today: PlanController, PlanRequestController, PlanCouponController, BankTransferController, and ~37 plan-payment gateway routes. Discovery (capability 10) recorded two P0s — plan-expiry enforcement commented out in SetLocate.php, and `order_approve/{id}` grantable by any authenticated merchant with no authorization. I re-checked the second one in this pass and it HAS been fixed: routes/web.php:715 now attaches App\Http\Middleware\PlatformOperatorOnly, the handler is idempotent against an already-Approved order, wraps the grant in a DB::transaction and writes an AuditLog row. The expiry-enforcement finding was not re-checked.
- **Gap:** No Phase 06 engineering has begun. Discovery's remaining subscription findings (expiry enforcement commented out; no recurring billing — cashier-paddle installed but no config, no subscriptions migration, no subscribe() call; plans.price is a string column) are unverified at current HEAD.
- **Responsible:** Phase 06
- **Next action:** **DONE 2026-11-30 — the re-measurement is `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md` §1, with evidence per item.** Capability 10 makes **six** distinct claims: **two are closed**, **three hold**, and **one is now an open owner decision rather than a defect**. Closed: *plan-expiry enforcement commented out / the revenue rail unenforced* — the `return redirect()` in `SetLocate` is still commented out and now says why, because the enforcement MOVED to `LapsedSubscriptionSellingGuard` at the three doors that open a new order from outside the panel, and `config/saas.php` ships `env('SAAS_GRACE_PERIOD_DAYS', 14)` under owner decision `J27`, so the mechanism is no longer inert; and *`order_approve/{id}` ungated and self-approvable* — both it and `order_reject/{id}` now carry `PlatformOperatorOnly`. Holding: *no recurring billing* (every limb — `cashier-paddle` required, `Billable` on `User`, **no** `config/cashier.php` or `config/paddle.php`, no subscriptions migration, no `subscribe()`/`newSubscription()` call anywhere in `app/`); *`plans.price` is a `string` column* (and no later plan migration alters it); *one plan seeded with tiny limits* (`Free Plan`, `Unlimited`, 2/5/5). **Stale in its detail:** *no expiry job* — `routes/console.php` schedules **four** commands now, not one, and none of them is a subscription sweep, so the substance holds and the number does not; expiry is evaluated on request instead. **Now an owner decision:** the *Unlimited-plan assignment for a lapsed merchant with an empty `plan_id`* branch is still there, narrowed and reached only through `SubscriptionLifecycle::hasLapsed()` — and it is the same question as **`J29`**, which `OWNER-DECISION-PACKAGE.md` records as open. **So the register is stale in the safe direction on two of six and in its details on a third, and must not be planned from as it stands.**

### `P06-03` — Phase 06 — scope (derived)

**Status: PARTIALLY IMPLEMENTED**

> **RECONCILED 2026-11-26 — this section read `NOT IMPLEMENTED` while the gap register recorded the
> work as `PARTIALLY IMPLEMENTED`, and the register was right.** The two canonical documents disagreed for
> seven requirement ids and NOTHING CROSS-CHECKED THEM, so the disagreement was invisible;
> all seven leaned the same way, with this document understating what had been delivered.
> That is the safe direction and still wrong, because §4.1 forbids a figure that is not the
> exact one. Checked against the code and the commit before this line was changed, not
> taken from the register.
>
> Per-requirement verdicts are measured against the five recovered texts, and the support desk is confined to its tenant -- including a live HTTP 500 on the fix's own refusal path, which the independent review found: the cross-tenant refusal returned a `403` view that does not exist anywhere in this repository.
>
> Evidence: `GAP-176` in `MASTER-PLAN-GAP-REGISTER.md`, commit `4468e00e`. The original wording of this
> section is kept below unchanged — it records what was true when it was written.

- **Requirement (original wording / faithful reference):** "support" (CLAUDE.md §4 Phase 06 scope: "SaaS subscriptions, support, controls, operations, platform admin, plus premium Super Admin UX").
- **Source:** `CLAUDE.md §4 — DERIVED summary`
- **Owner decisions:** None found.
- **Expected behaviour:** Merchants can raise support requests and the platform can work them.
- **Actual behaviour:** Not established beyond module presence. packages/workdo/Helpdesk exists as a vendored module; no first-party support surface was found and no Phase 06 work exists. Whether Helpdesk is enabled, tenant-safe or authorised is not established from code in this pass.
- **Gap:** The whole requirement, and its definition — 'support' is a single word in a derived summary with no original behind it.
- **Responsible:** Phase 06
- **Next action:** Ask the owner what 'support' covers before inventorying Helpdesk against it.

### `P06-04` — Phase 06 — scope (derived)

**Status: NOT IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "controls, operations" (CLAUDE.md §4) / "tenant governance" (PROJECT-STATE.md §2).
- **Source:** `CLAUDE.md §4; docs/development/PROJECT-STATE.md:44 — DERIVED summaries`
- **Owner decisions:** None found.
- **Expected behaviour:** The platform operator has controls over tenants and day-to-day operational tooling.
- **Actual behaviour:** Not built as a phase deliverable. Scattered pieces exist from earlier phases — App\Http\Middleware\PlatformOperatorOnly, App\Support\Platform\PlatformCapabilities, App\Services\MerchantPermissions, a `can:manage-platform-addons` route group at routes/web.php:1155 — but there is no operator control surface. app/Http/Controllers/SuperAdmin/ does not exist on this branch, and resources/views/superadmin/ contains exactly one file, dashboard.blade.php.
- **Gap:** The whole requirement. Its content is unrecoverable: 'controls' and 'operations' are two words in a derived summary.
- **Responsible:** Phase 06
- **Next action:** Do not infer scope from the WorkDo super-admin surface; get the owner's definition first.

### `P06-05` — Phase 06 — scope (derived)

**Status: NOT IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "platform admin" (CLAUDE.md §4) — the super-admin administration surface.
- **Source:** `CLAUDE.md §4 — DERIVED summary`
- **Owner decisions:** None found.
- **Expected behaviour:** A platform administrator can run the SaaS: tenants, plans, modules, operations.
- **Actual behaviour:** Only fragments exist. There is no app/Http/Controllers/SuperAdmin/ directory on this branch and `grep -n SuperAdmin routes/web.php` returns nothing — note that the Lynomia integration documents describe a `SuperAdmin/IntegrationController` with nine operations, but that is on a different branch and a different project. The platform operator dashboard surface is resources/views/superadmin/dashboard.blade.php plus HomeController's operator branch.
- **Gap:** The whole requirement.
- **Responsible:** Phase 06
- **Next action:** **ANSWERED BY MEASUREMENT 2026-11-30 — there is no other branch.** Over all **150** local and remote refs in this clone: `app/Http/Controllers/SuperAdmin/` exists on **0** of them, so that half of this row is true and true everywhere. But the `SuperAdmin/IntegrationController` the Lynomia documents describe **is on this branch** — `packages/workdo/LynomiaChat/src/app/Http/Controllers/SuperAdmin/IntegrationController.php`, present on **120 of 150** refs with its oldest commit here dated **2026-10-23** — so *"that is on a different branch and a different project"* is **REFUTED**, confirming the lead `PHASE-06-INVENTORY-2026-11-24.md` reported and did not pursue. It is routed: **15** operations (not the documents' nine) under `prefix('super-admin/lynomia-integration')`, the whole group behind `PlatformOperatorOnly`. And `grep -n SuperAdmin routes/web.php` **no longer returns nothing** — it returns **9** declarations onto four host controllers, `SuperAdminResourcesController` and `SuperAdminRevenueController` added **2026-11-25** (`1cde58005`, `GAP-192`/`SAAS-007`) and `SuperAdminOperationsController` and `SuperAdminIncidentsController` added **2026-11-26** (`3056c1dae` `OPS-001`, `7006d474d` `OPS-003`), all nine operator-gated. **So the platform-admin surface is RICHER than this row assumes**: 15 vendored operator operations plus 9 host ones. This closes the next action only — the requirement's own CONTENT remains unrecoverable and is the owner's. Full account in `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md` §2.

### `P06-06` — Phase 06 — scope (derived)

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "premium Super Admin UX" (CLAUDE.md §4 and PROJECT-STATE.md §2). CLAUDE.md §4's phase table also records that Phase 02.5 was "a separately approved FUTURE polish stage over Phase 02's surfaces" and that Phase 06 carries "premium Super Admin UX" of its own.
- **Source:** `CLAUDE.md §4; docs/development/PROJECT-STATE.md:44 — DERIVED summaries`
- **Owner decisions:** None found for Phase 06 specifically.
- **Expected behaviour:** The super-admin surfaces reach the same premium visual bar that Phase 2.5 established for merchant surfaces, bilingual and contrast-checked.
- **Actual behaviour:** Three engineering slices exist (this sentence read 'Not started' until 2026-11-26, after two of them had landed). Phase 2.5 was explicitly merchant-scoped — 'Premium Merchant Experience ... premium UI/UX across merchant web and Flutter' — and its 295-row matrix covers merchant surfaces, so no operator screen had ever been measured before Phase 06 (this sentence read 'No super-admin premium work exists' until 2026-11-26, in the same paragraph as the account of two slices of it — one 'State' field cannot carry CLAUDE.md §4.1's four states). **Slice 2 (2026-11-26)** took the subscription plan screens and the country grid from **94 findings in 14 groups to 4 in 1**, all four in the excluded shared chrome -- **90 of 90 addressable closed, with no change to `store-syria-ds.css`.** Across both slices the operator surface is **25 screens**: slice 1 measured 24 and had missed `/plan/{id}/edit`, which still carried slice 1 own 2.58:1 defect and was found by adding the surface rather than by looking harder. Two of three repairs were INERT on the first attempt, because host selectors outrank a single class; the remedy is the span-wrapping the design system already prescribes, and a ratchet now fails if the class goes back on the element, since an inert class reads as a finished repair. **Slice 3 (2026-11-26)** took the operator surface to **27 screens** and the measured total from **46 findings in 10 groups to 22 in 1** — **24 of 24 addressable closed, again with no change to `store-syria-ds.css`**, the drop exactly equal to what was repaired and no other row moving. It re-read the Phase 2.5 white-dialog decision slice 1 had left unassumed (`P2.5-A-01/A-02`: the host keeps `--bs-modal-bg: #ffffff` in dark, so a design-system component in a modal must carry `data-ss-theme="light"` — a recorded rule, with four views already following it), and found that **`plan-coupon/show.blade.php` was the only one of 67 views that hand-rolled a DataTable**, which is why it was the only grid missing every repair scoped under `.ss-dt-card-body`. 12 mutations, all caught; the instrument's own two changes were proved a no-op on the numbers AND proved to bite, in both directions. **AND THE OBVIOUS REPAIR FOR THE BIGGEST GROUP WAS WRITTEN, MEASURED CLEAN, AND WITHDRAWN -- the finding of this slice.** Rendering `<x-datatable>` closed all 16 grid-tool findings in all four combinations and would have been reported as finished. The component also pushes `bulk-delete::pages.script`, which is where `bulkDelete()` is DEFINED: measured on the live screen with a redemption row present, `.select-row` 1 and `a.bulk-delete` 1 on BOTH sides, but `typeof window.bulkDelete` is `"undefined"` committed and `"function"` converted. The button and its checkbox are rendered by the shared helpers for every grid, so the control is on screen either way -- but on this screen its handler has never existed. The conversion would have **switched on bulk deletion of coupon-redemption history as a side effect of a colour change**, which is a business-rule change and a standing escalation. **No contrast harness can see this**; a capability probe found it, and the first probe could NOT, because the empty grid read `.select-row` 0 on both sides and called the control harmless. The narrower repair (one class on the card body) ships instead, with zero behaviour change, and the test now FORBIDS the conversion and pins the component's `@include` as the premise, because the tidier version is exactly what a later reader would do as a cleanup. **ONE OF MY OWN FINDINGS WAS HIDING INSIDE THE `D-25` GROUP:** the census keys on theme+kind+colour pair, so the before log's `rgb(4,34,42) on rgb(51,93,168)` group reads **x24 on 12 surfaces** -- 22 `D-25` chrome selectors plus 2 `span.btn-inner--text`. Reading a group total as the exclusion's size would have overstated `D-25` by 2 and left a finding of mine unfixed; the selector list is what separates them, and after the repair the group is back to 22 on 11 surfaces with that selector gone.
- **Gap:** **22 contrast findings, ALL of them `D-25`** — re-measured 2026-11-26 by slice 3 over **27 surfaces × 4 combinations, 108 of 108 cells, 0 premise failures, `APP_DEBUG=false`**. Of §4's 98: **76 were already closed** (slice 2's 90-of-90, plus the 4 vendored `LynomiaChat` findings closed by `5be3602bd`), **2 were open and slice 3 took them**, and **22 remain**: `span.dash-mtext` and the settings tab rail at 2.58:1 dark on 11 surfaces. That is `D-25`, an owner scope decision a Phase 06 slice must not take — the three files carrying it (`layouts/app.blade.php`, `partision/menu-tree.blade.php`, `partision/menu-zones.blade.php`) render on every merchant screen across all 70 vendored modules. **None of the 22 is owner-deferred; the fix is reserved, not the finding.** **AND §4'S 98 WAS NEVER THE WHOLE INVENTORY:** slice 3 added `/plan-coupon/{id}` and `/plan-coupon/{id}/edit` and found **22 further findings** on them — both were UNMEASURABLE rather than clean, because `seed-p2dev.php` created no `plan_coupons` row, so the grid was empty, no edit trigger rendered anywhere and the detail route did not resolve. Also open and recorded rather than fixed: `country/tab.blade.php` carries the unrepaired copy of `/countries`' grid, which would be a live 12-finding regression if `POST /country-tab` (currently called by nothing in either repository) were ever wired up. Four Tier A screens measured clean in all four combinations and need nothing.
  **`D-25` WAS PUT TO THE OWNER AND ANSWERED ON 2026-11-30**, in `OWNER-DECISION-PACKAGE.md`'s `DECIDED 2026-11-30 (batch six)` block: *"Fix both — contrast now, tap targets now"*, with the cost named and accepted — *"this changes the appearance of every merchant's screen across all 70 modules"* — and with AR/EN x light/dark captures before and after required, **the owner to look at them before it is called done**. The repaint is done; **owner visual acceptance has NOT occurred**, so this row does not advance past PARTIALLY IMPLEMENTED on the strength of it.
  **MEASURED BEFORE → AFTER**, same harness, unmodified, 31 surfaces x 4 combinations = **124 of 124 cells, 0 premise failures, 0 unreachable, `APP_DEBUG=false`**: **48 contrast findings in 3 groups → 2 in 1 group**. `span.dash-mtext` and the `/profile` tab rail go from `rgb(4,34,42)` on `rgb(51,93,168)` **2.58:1** to `rgb(255,255,255)` on `rgb(51,93,168)` **6.42:1** in dark, and light mode is measured **unchanged** at 6.42:1 in both directions. The 2 that remain are a DIFFERENT pair — `a.alert-link` on `/modules/add`, `rgb(120,148,198)` on `rgb(216,244,247)` **2.66:1**, present before the change and outside this decision — recorded rather than repainted.
  **AND THIS ROW'S FIGURE OF 22 IS STALE IN THE DIRECTION THAT UNDERSTATES.** The same pair appears **46** times over **31** surfaces, not 22 over 27: `NAV-004` added four Tier A operator screens to the harness after slice 3 measured it (`/platform/verification`, `/platform/approvals`, `/platform/incidents`, `/platform/operations` — none is in slice 3's own log), two of them now render `.btn-primary` controls because the fixture seeds their rows, and the `.btn-primary` family was never in the inventory on either side. A **merchant** run, which no Phase 06 slice had ever taken, adds **28 more** of the same pair over 10 surfaces x 4 combinations, closing to **0**. So the owner's *"the 22 remaining findings are ONE colour pair"* is right about the pair and understates the count; the repair is the same either way.
  **The cause was one token doing two jobs, not a bad colour.** `--ss-on-brand` is the ink for `--ss-brand` (the cyan `#2ac3e5` in dark, 7.92:1 — correct and unchanged); the host chrome's fill is `--color-customColor`, the merchant's own brand, defaulting to `#335da8`. **No single value serves both grounds** — against the cyan the lightest ink reaches 2.09:1 and against the blue the darkest reaches 3.27:1 — so the token is RE-POINTED for the six host-chrome selectors rather than repainted, onto `--ss-onbrand`, the per-merchant ink `layouts/app.blade.php` already computed by measured WCAG ratio and which **nothing read, because the declared name carries one more hyphen**. All ten host presets plus the platform default clear 4.5:1 under that rule.
  **One figure already in the design system was wrong and is corrected in place:** the comment above `[data-ss-theme="dark"] .dash-content .list-group-item.active` records its repair as **7.92:1**. 7.92:1 is `#04222a` on the cyan; that element is filled `rgb(51,93,168)`, so the repair actually moved it from 2.09:1 to **2.58:1** and still failed. Measured on `/profile` in dark, compositing upwards.
  **THE LIGHT-MODE ARM, AUTHORISED AND DONE THE SAME DAY (2026-11-30).** The dark arm above recorded, without fixing, that light mode had the same shape of gap for a merchant who is not on the shipped brand. The owner then authorised the extension — *"Extend the re-point to light mode now. Point the light-mode host-chrome selectors at the same per-merchant ink the dark fix now uses."* **Light chrome had always painted a flat `#ffffff` on whatever brand the merchant chose**, because the one-hyphen miswiring made the `F9` mechanism inert there too: 6.42:1 on the shipped `#335da8` and on five other presets, and **below AA on four — `theme-2` 2.19:1, `theme-8` 2.49:1, `theme-3` 2.59:1, `theme-6` 3.66:1**. The same six selectors now take the same per-merchant ink, which puts those four at **8.19:1, 7.19:1, 6.92:1 and 4.90:1**.
  **The seven brands that already cleared AA are unchanged, and that is a proof rather than seven measurements.** The script returns whichever of `#ffffff` and `#11181c` has the higher ratio, and the two are equal at **4.23:1 — below AA** — so a brand white already cleared is necessarily on white's side of that crossover and the script returns white for it. **`#335da8` therefore stays at 6.42:1 in light, measured**, and all 24 light-arm close-ups are **byte-identical** between the before and after trees.
  **MEASURED, in the running admin, both principals, all four combinations, `APP_DEBUG=false`, 0 cells refused:** light cells whose ink follows `--ss-onbrand` go from **0 of 22 to 22 of 22**; dark stays **22 of 22**; ink on fill is `rgb(255,255,255)` on `rgb(51,93,168)` → 6.42:1 in every cell of both arms. An identical capture pair is the evidence FOR the unchanged-brand condition, so the repair itself is shown by a **probe** — `--ss-onbrand` set to a sentinel on `<html>`, asking whether each family's ink follows — which is the only part of a non-default merchant's screen this project can observe rather than compute.
  **TWO THINGS THE LIGHT ARM COULD NOT DO THE OBVIOUS WAY, both recorded in the stylesheet.** `[data-ss-theme="light"]` would have been **inert**: measured, `data-ss-theme` is set only in dark mode and reads `null` in light, so the rule is hung on `[data-ss-admin]`, which is also what keeps it off the storefront and guest layouts that load the same sheet. And the re-point alone reaches **five of the six families**: in light the tab rail is inked by Bootstrap from `--bs-list-group-active-color`, which never reads our token, and the design system's own arm for it sits inside the `P2.5-WAVE-31` span that `DarkPageSurfaceTest` requires to be dark-confined — so a second rule, outside that span, carries the light ink.
  **NINE OF THE TEN PRESETS ARE ARITHMETIC, NOT RENDERING, and that limit is not closed.** The owner was offered a wider option including a browser render of all ten and declined it. One brand is rendered: the platform default. The ten `theme-N` presets are computed from values parsed out of the host stylesheet; a colour typed into the picker is covered by the rule and by nothing else.
  **The brief that authorised this arm gave its "after" figures against the wrong ink** — 7.57:1 / 6.65:1 / 6.39:1 / 4.53:1 are exact matches for `#04222a`, the design system's dark brand ink, i.e. the value this slice exists to stop painting on the host's brand fill. The script's near-black is `#11181c`; the figures above are that one, and 4.90:1 is what `custom.css`'s own `F9` comment already records as the worst case. The brief **understated** the repair on all four and no conclusion changes.
  **`a.alert-link` at 2.66:1 on `/modules/add` is still open.** A different colour pair, still outside this decision, still recorded rather than repainted.
- **Responsible:** Phase 06
- **Next action:** **`D-25` is answered and done; what is left is the owner LOOKING at the captures, which their own decision makes part of it.** The before/after sets are `docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/` — `CAPTURE-MATRIX.md` says what every capture is; 124 operator and 40 merchant full-page cells before and after, plus 40 close-ups each at `deviceScaleFactor: 2`. **Do not record acceptance of them on this row or anywhere else** — that is the owner's. One thing found while doing it is recorded and not fixed: `a.alert-link` at 2.66:1, a different pair. The LIGHT-mode gap this row also recorded as left alone was **authorised and closed the same day** — see the light-arm paragraphs under **Gap**, `README.md` §9 and `CAPTURE-MATRIX.md` §2A; its 24 before and 24 after frames are in the same directory and are **also awaiting the owner's look**, and its nine unrendered presets are arithmetic rather than rendering, which the owner chose. Two standing conditions for any re-measurement: run `tests/Support/bin/grant-dev-operator-role.php` first, or six operator screens silently measure the previous page; and measure with **`APP_DEBUG` off** — measured 2026-11-26 with it on, the harness files 3 phantom findings per theme on `span.phpdebugbar-badge` at 3.89:1 (CLAUDE.md §6 says four; the number is however many badges the bar shows, so the control is the setting and not a count). Engineering only — not original-requirement coverage, not human acceptance, not production readiness.

### `P06-07` — Phase 06 — carried-in item

**Status: NOT IMPLEMENTED**

- **Requirement (original wording / faithful reference):** "COD / Stripe / Bank-transfer gateway editors (Flutter) — SCHEDULED — Phase 06 (SaaS & Super Admin). All six files are 100% commented out, 815 lines, 0 live. Reviving them exposes financial configuration, which Phase 2.5 reserves."
- **Source:** `docs/development/phase-2.5/PHASE-2.5-BLOCKED-DISPOSITIONS.md:295`
- **Owner decisions:** The disposition is an engineering scheduling decision recorded in a Phase 2.5 document. PROJECT-STATE.md §3 records owner visual acceptance of the 24 Premium surfaces; I found NO evidence the owner approved this specific deferral to Phase 06, so it must not be treated as an owner-approved boundary.
- **Expected behaviour:** A product decision in Phase 06 on whether merchants configure payment gateways from the Flutter admin app, and if so, those six files are revived and verified.
- **Actual behaviour:** Carried forward, unaddressed. The row is still BLOCKED in the Phase 2.5 matrix (which counts 10 BLOCKED rows) and the stated 'what it needs' is 'a product decision in Phase 06'.
- **Gap:** The product decision and the work behind it.
- **Responsible:** Phase 06, pending an owner product decision
- **Next action:** Put the question to the owner explicitly when Phase 06 opens; it concerns financial configuration, which the standing escalation rules reserve.

### `P06-08` — Phase 06 — numbering hazard

**Status: VERIFIED COMPLETE**

> **CLOSED 2026-11-26.** The next action -- "State the three-way collision wherever Phase 06
> is discussed" -- is done, in `CLAUDE.md` §4 directly under the six-phase table and in a new
> `docs/development/phase-6/README.md`. All three are quoted from their own documents. A
> fourth fact was found while verifying and is recorded with them: the Lynomia numbering
> continues to a Phase 7 that has no Master Plan counterpart, so a document citing "Phase 7"
> is never the product plan.

- **Requirement (original wording / faithful reference):** Verification of the task's own premise: the PHASE-6-* files under docs/development/lynomia-integration/ are a different project, not the Master Plan's Phase 06.
- **Source:** `docs/development/lynomia-integration/PHASE-6-SCOPE-PROPOSAL.md; docs/development/MASTER-PLAN-SOURCE-VERIFICATION.md §3.4`
- **Owner decisions:** The owner's master prompt: "Do not reinterpret an older technical roadmap as permission to change this approved six-phase product plan."
- **Expected behaviour:** The two numberings are kept apart so a Lynomia completion report is never read as Phase 06 delivery.
- **Actual behaviour:** CONFIRMED, and the Lynomia document says so itself: 'This is NOT the Store Syria platform roadmap's Phase 6.' Its scope is 'Integration Administration, Partner Operations & Platform Communication Operations' across two repositories, status 'CONDITIONAL GO for staging. NOT production-ready.' A THIRD numbering also exists and is worth recording: that same document identifies docs/discovery/09-DEVELOPMENT-ROADMAP.md §9's 'Phase 6' as 'Arabic & Storefront Experience', from the older ten-phase technical roadmap which the owner's master prompt forbids treating as overriding the six-phase plan.
- **Evidence:** git log --all --name-only confirms the only PHASE-6-* paths in the entire history are the three lynomia-integration files
- **Gap:** None for this verification. The hazard is live: three different things are called 'Phase 6' in this repository.
- **Responsible:** Governance
- **Next action:** State the three-way collision wherever Phase 06 is discussed.

#### Reading the twenty-two Phase 06 family rows below

> **This note is a PREMISE, not a requirement, and deliberately carries no `Status:` line — it must
> not be counted as a twenty-third row.** It states once what would otherwise be repeated in each of
> the twenty-two rows that follow.

- **Requirement (original wording / faithful reference):** the twenty-two `ADM-*`, `SAAS-*`, `KYC-*`, `MARKET-*` and `SUPPORT-*` decision texts recovered verbatim in `master-plan/DECISION-ID-REGISTER.md` §2. This note is the family-level premise for the twenty-two rows that follow it; it is **not** a twenty-third requirement, and the rows below are each counted in their own right.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the ADM / SAAS / KYC / MARKET / SUPPORT tables`
- **Owner decisions:** None closes any of the twenty-two. Twelve are **open questions put to the owner** as `J27`…`J38` in `OWNER-DECISION-PACKAGE.md` §K. Per CLAUDE.md §4.1 an engineering report deferring something is not an owner decision, so **nothing below is recorded as OWNER-APPROVED DEFERRED**.
- **Expected behaviour:** every one of the twenty-two decision texts is traceable to a row in this matrix, so a count over the matrix can answer "what of Phase 06 is actually implemented".
- **Actual behaviour:** **until this change, nineteen of the twenty-two appeared nowhere in this document at any spelling.** A case-insensitive search for `kyc` returned **zero** occurrences while `KYC-001`…`003` were built and tested; `SAAS-`, `MARKET-`, `SUPPORT-` and `CHAN-` each returned zero; `ADM-001`/`ADM-002` appeared only in the Totals narrative describing `GAP-231`/`GAP-232`, never as rows. So every count over this matrix excluded them, and the matrix understated Phase 06 coverage by construction. The five families were measured against the recovered texts on 2026-11-26 and the findings committed to `MASTER-PLAN-GAP-REGISTER.md` (`GAP-348`…`GAP-361`, plus amendments to `GAP-176`/`191`/`194`/`196`/`197`/`231`/`232`/`312`) and to `OWNER-DECISION-PACKAGE.md` §K — in the register and the decision package, **not here**, which is the gap this row closes.
- **Implementation:** not a code requirement. The rows below carry the implementations.
- **Evidence:** `docs/development/master-plan/DECISION-ID-REGISTER.md` §2 (the texts); `MASTER-PLAN-GAP-REGISTER.md` `GAP-348`…`GAP-361`; `OWNER-DECISION-PACKAGE.md` §K `J27`…`J38`; `docs/development/phase-6/PHASE-06-MARKETPLACE-FINDINGS.md`; `docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`.
- **Gap:** **The register declares this family **COUNT-MATCHED**: the plan writes it as an unnumbered bullet list under a declared range, so the Nth bullet is read as the Nth id and *the source never says so*. The register's own rule follows: **no matrix row may be marked VERIFIED COMPLETE on that pairing alone**, which is why no row in this group carries it.** Two further limits apply to every row below and are not repeated in each. (1) **No human acceptance exists for any Phase 06 surface** — CLAUDE.md §4 records Phase 06 as "engineering under way on the branch", not authorised to merge or release. (2) Every measurement below was taken in this container on SQLite under `CACHE_STORE=array`; where a row's claim is schema-sensitive it says so.
- **Responsible:** governance (this note); Phase 06 and the owner (the rows below)
- **Next action:** None for this note. Read it before reading the twenty-two, and do not promote any of them to VERIFIED COMPLETE without either an owner statement of the per-id mapping or evidence that does not depend on it.

### `ADM-001` — ADM. Platform administration

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «لوحة قيادة شاملة للمنصة.» — *A comprehensive platform command dashboard*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the ADM table, row 1; carried as GAP-231`
- **Owner decisions:** None. `J35` asks the owner whether the dashboard must carry operator **decision queues**; it is open.
- **Expected behaviour:** The platform operator opens one surface that commands the whole platform.
- **Actual behaviour:** **An operator command surface exists and now names its own instruments.** Measured in this container: `routes/web.php` declares eleven `platform/<segment>` groups behind `App\Http\Middleware\PlatformOperatorOnly` (`analytics`, `revenue`, `resources`, `stores`, `documentation`, `docs`, `content`, `site-content`, `faq`, `verification`), and `resources/views/superadmin/dashboard.blade.php` renders six `<x-dashboard-card>` tiles plus an `Across the whole platform` link panel. `GAP-231`'s amendment records that `SuperAdminMenuListener` declared ten entries and **not one** was a `platform/*` screen; a six-child navigation group now exists, ratcheted against the booted route table. `GAP-355` closed a live inconsistency on this exact path: `HomeController::index()` branched on `$user->type == 'super admin'` while `HomeController::handleRegularUser()` asked `UserPolicy::isOperator()` two lines later, so a `'super admin '` row — which `utf8mb4_unicode_ci` PAD SPACE folds, making it the operator to the engine and to `PlatformOperatorOnly` — was sent to the merchant branch and drew the **merchant dashboard, empty, to the platform operator**. `index()` now asks `UserPolicy::isOperator()`. **Whether that constitutes «لوحة قيادة شاملة» — a *comprehensive* command dashboard — is a product judgement and not a measurement**, and the recovered text is one line.
- **Implementation:** `app/Http/Controllers/HomeController.php` (`index()`, `handleRegularUser()`); `app/Listeners/SuperAdminMenuListener.php`; `app/Policies/UserPolicy.php` (`isOperator()`); `resources/views/superadmin/dashboard.blade.php`; the eleven `platform/*` route groups in `routes/web.php`
- **Evidence:** `GAP-231` and `GAP-355` in `MASTER-PLAN-GAP-REGISTER.md`; `tests/Feature/Saas/OperatorDashboardOneOperatorDefinitionTest.php`, `OperatorDashboardPlatformLinksTest.php`, `OperatorPlatformNavigationTest.php` (file existence confirmed in this pass; not re-run here)
- **Gap:** Four-way, because they are four different kinds of thing. **(a) Owner decision:** does `ADM-001` describe the dashboard that exists, a superset of it, or a replacement — and must it carry decision queues (`J35`)? **(b) Missing functionality:** none identified beyond (a). **(c) Missing verification / a live residual:** `GAP-231` lists two open sub-findings. **I re-measured both in this pass and they disagree.** *Popular Plan reads every `plan_orders` row into PHP* is **STALE — the claim is false at this commit**: `Plan::most_purchese_plan()` is a single `selectRaw('plan_id, COUNT(*) …')->groupBy('plan_id')->orderByDesc(…)->limit(1)->toBase()->first()`, and `PlanCoupon` was given the same treatment in the same file. *Three cards carry no `payment_status` predicate* **HOLDS for the two I checked**: `PlanOrder::total_orders()` is `return PlanOrder::count();` and `most_purchese_plan()` counts every `plan_orders` row whatever its `payment_status`, so `Total Plan Orders` and `Popular Plan` both count unpaid subscription attempts. I did not identify a third and do not restate the register's number as my own. **(d) Human acceptance:** absent.
- **Responsible:** owner (the scope question and `J35`); Phase 06 (the two uncounted-payment cards)
- **Next action:** Put `J35` to the owner. **The two-cards half is DONE 2026-11-30** — `tests/Feature/Saas/TotalPlanOrdersBasisTest.php`, 6 cases, **6 of 6 mutants caught**. `Plan::most_purchese_plan()` already had its basis (owner decision `J48`, 2026-11-29, delegated to `App\Support\Operator\OperatorPlanRankings::popularPlan()`); `PlanOrder::total_orders()` did not, and now delegates to `::totalPlanOrders()` in the same class, so the three cards on one screen cannot drift apart. **The before/after figures, measured on one fixture of nine purchases across the eight `payment_status` spellings the application writes:** before (`PlanOrder::count()`) **9**; after **9**; under a settled-only basis **4** — a **56% understatement** of how many subscriptions the platform has sold; under an `is_refund = 0` basis **8**. The BEFORE figure was taken by reverting the delegation and re-running the case, not inferred. **So the change is a no-op on the number and not a no-op on the product:** the basis is stated once instead of absent in one method of three, and the two bases `J48` rejected are driven so the size of the disagreement is on the record rather than available to be rediscovered. The screen already states the basis for all three cards in both languages and that is now pinned — a mutant replacing the disclosure reddens. See `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md` §6.

### `ADM-002` — ADM. Platform administration

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «مساحة Store 360° لمراجعة حالة كل متجر وإدارته من أنظمته الأصلية.» — *A Store 360° space to review and manage each store from its own systems*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the ADM table, row 2; carried as GAP-232`
- **Owner decisions:** None. The register records the screen as built; no owner has seen it.
- **Expected behaviour:** The operator opens one space per store that shows that store's state, and manages it through the store's own systems rather than through a parallel administration surface.
- **Actual behaviour:** **Built and gated.** `GET platform/stores` and `GET platform/stores/{store}` are declared at `routes/web.php:1414` and `:1418` onto `StoreThreeSixtyController::index()` / `::show()`, both behind `PlatformOperatorOnly` **at the route and again in the handler** — the `GAP-307` double-check, which this slice reproduced in its own code: deleting the handler-level check left the route-driven refusals green and only the direct-call case red. «من أنظمته الأصلية» is satisfied by `StoreThreeSixty::doors()` returning five **existing** routes with their **existing** gates, so the screen reads and management happens in the merchant's own systems. Every query names its store rather than trusting the scope, for three measured reasons CLAUDE.md §1 also records (`StoreScope::apply()` has an operator bypass, `null_tenant` is `'open'`, and `Product`/`Category` are not in `scoped_models`), and the scope is dropped **by name** so `Customer`'s `SoftDeletingScope` is not dropped with it. **Two deliberate refusals to invent a vocabulary:** order lifecycle buckets come off `OrderStatusContract::allKeys()` with a visible `unclassified` bucket, and there is **no payment breakdown at all**, because a census of `orders.payment_status` literal writes found eight spellings in two casings.
- **Implementation:** `app/Support/Operator/StoreThreeSixty.php`; `app/Http/Controllers/StoreThreeSixtyController.php`; `routes/web.php:1414-1420`
- **Evidence:** `GAP-232` and `GAP-358` in `MASTER-PLAN-GAP-REGISTER.md`; `tests/Feature/Saas/StoreThreeSixtyFactsTest.php`, `StoreThreeSixtyOperatorGateTest.php`, `StoreThreeSixtyBilingualScreenTest.php` (file existence confirmed in this pass). The register records **28 cases across three files and 9 mutants all caught** — that figure is the register's, not re-measured here.
- **Gap:** **(a) Missing verification — this is why the row is not promoted:** the two screens have had no four-combination (AR/EN × light/dark) visual capture and **the contrast harness was not run**; bilingual *content* is asserted, bilingual *appearance* is not. **(b) Missing functionality:** none for `ADM-002` itself. **(c) A live adjacent defect, open:** `GAP-358` — `StoreController::show()` answers HTTP 200 with a zero-length body to **any verified user** behind `web,auth,xss,setlocate,verified` with no operator gate, and `Route::resource('stores', …)` is declared **twice** (`routes/web.php:992` and `:1018`), the shape CLAUDE.md §1 warns about. The stub was deliberately **pinned rather than filled**, so the day somebody fills it its gate is a decision; the duplicate declaration is untouched. **(d) Human acceptance:** absent. **(e)** the family pairing caveat in the note above this group.
- **Responsible:** Phase 06 (the visual capture); owner (acceptance); whoever owns the duplicate route declaration
- **Next action:** Run the four-combination capture with `APP_DEBUG` **off** and `tests/Support/bin/grant-dev-operator-role.php` first, per `P06-06`'s two standing conditions; then present both screens for acceptance. Remove one of the two `Route::resource('stores', …)` declarations, or record why both stand.

### `SAAS-001` — SAAS. Subscriptions

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «الباقات والتجارب والفواتير وحدود الاستخدام.» — *Plans, trials, invoices and usage limits*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SAAS table, row 1`
- **Owner decisions:** None. `J29` asks what allowance a merchant with **no readable plan** gets; it is open and no allowance was invented.
- **Expected behaviour:** Merchants subscribe to plans, may take a trial, receive an invoice for what they paid, and are held to the plan's usage limits.
- **Actual behaviour:** **Three of the four limbs are present; the fourth I can only report as partial.** *Plans*: `Plan`, `PlanController`, the plan screens. *Trials*: `Plan::$fillable` carries `trial` and `trial_days`, `users` carries `trial_plan` and `trial_expire_date` (`database/migrations/2024_03_13_065856_add_trial_plan_to_users_table.php`), `PlanController::planTrial()` enforces once-only against the permanent `trial_plan` marker, and `User::assignPlan()` has a trial branch gated on `$plan->trial_days` with `$plan->price == 0`. *Usage limits*: `plans.max_stores`, `max_products`, `max_users`, `storage_limit`, enforced at `StoreController::store()` and `ProductController::store()`. *Invoices*: measured — `resources/views/plans/receipt.blade.php` exists; I did **not** locate a general plan-invoicing surface and do not claim one. **`GAP-354` closed a live pair of defects on the usage-limit doors:** both dereferenced a plan that may not exist — `StoreController::store()` answered **HTTP 500**, and `ProductController::store()`'s `catch (\Exception)` showed the merchant `Attempt to read property "max_products" on null`, **a database column name in a user-facing message**. Both shapes are real: `users.plan_id` is nullable and `PlanController::destroy()` repoints no subscribers.
- **Implementation:** `app/Models/Plan.php`; `app/Models/User.php` (`assignPlan()`); `app/Http/Controllers/PlanController.php` (`planTrial()`, `destroy()`); `app/Http/Controllers/StoreController.php` (`store()`); `app/Http/Controllers/ProductController.php` (`store()`); `resources/views/plans/receipt.blade.php`
- **Evidence:** `GAP-354` and `GAP-192` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J29`; `tests/Feature/Saas/UsageLimitWithoutAPlanTest.php`, `PlanDurationValidationTest.php` (file existence confirmed in this pass)
- **Gap:** **(a) Owner decision:** `J29` — whether "no plan" means zero, one or a free-plan allowance. Until it is answered a merchant with no readable plan gets each handler's existing *exhausted* refusal, which is the conservative choice and not the approved one. **(b) Missing functionality:** no server-side rule constrains what `PlanController` accepts for `plans.duration` — it is `string nullable` free text while `Plan::$arrDuration` defines exactly `Unlimited|Month|Year`, and the store/update rules **do not mention `duration`** (`GAP-192`), so a bad duration can still be written. The invoicing limb is a single receipt view, not an invoice record. **(c) Missing verification:** the trial branch was not driven in this pass. **(d) Human acceptance:** absent.
- **Responsible:** owner (`J29`, and the duration vocabulary); Phase 06
- **Next action:** Answer `J29`. **The two engineering halves were answered on 2026-11-30 and are recorded in `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md` §3.** (a) *The server-side `duration` rule already existed and this row was STALE about it:* decision `H1` (2026-11-25) put `Rule::in(array_keys(Plan::$arrDuration))` on all **three** request-side writers in `PlanController` -- `store()` and both of `update()`'s rule arrays -- and `PlanDurationValidationTest` drives 23 cases over HTTP. What `H1`'s own entry names as open is the **second table**: `plan_requests.duration` had no rule at all, and `PlanRequestController::userRequest()` copied a legacy plan's unapproved word straight into it (driven, over HTTP **and** by calling the handler directly, which is the leg `GAP-307` says catches what an HTTP test cannot see). Closed, comparing exactly as `SaasRevenueFigures` compares -- case-sensitively and with no trim, because the engine's `utf8mb4_unicode_ci` reading and a trimmed one each admit a period that producer files under `Duration not recognised`. `GAP-354`'s **third site** was closed in the same change: that door answered HTTP **500** for a plan id naming no row. **And on 2026-12-01 a FOURTH site, one step earlier at the same door, was found and closed:** `Crypt::decrypt()` ran over the **path segment** outside any `try`, so a segment that is not a valid payload answered HTTP **500** before the plan lookup and before `H1`'s rule — measured on three inputs, failing first with *Failed asserting that 500 is not identical to 500*. It now answers the **same** refusal a missing row gets, so a prober cannot learn which guess decoded, and writes nothing, so `users.requested_plan` stays at zero. **8 of 8 mutants caught**, with one measured EQUIVALENT mutant recorded rather than chased (swallowing the exception into `$planID = null` reaches the same arm and emits the same refusal). **The census is the larger finding and is ESCALATED, not swept:** `Crypt::decrypt` appears at **84 sites across 56 files** in `app/Http/Controllers/`, **79 over caller-supplied input**, 47 of them the identical `Crypt::decrypt($request->plan_id)` at the head of a plan-payment gateway controller, and only **3 of the 56 files name `DecryptException`** — so **53 files still answer HTTP 500 for a malformed id**. Those are 63 of the 71 doors `ReactivationFunnelTest` enumerates into `assignPlan()`, so changing them is a payment-path change. Scoped in `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md` §3.1 and §8 row 5. (b) *The invoice question is answered and ESCALATED:* `resources/views/plans/receipt.blade.php` is a one-cell DataTable fragment, and driven per payment type it emits the GATEWAY's hosted receipt for `STRIPE`, the MERCHANT's own uploaded slip for bank transfer, prose for manual and free-coupon, and **`-` for every other gateway**; **zero** migrations name an invoice, so there is no number series, issuer identity, tax treatment or line items. «الفواتير» is **NOT delivered**, and what a subscription invoice must contain is commercial and legal policy.

### `SAAS-002` — SAAS. Subscriptions

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «الترقيات والتخفيضات والتجديد وفترات السماح.» — *Upgrades, downgrades, renewal and grace periods*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SAAS table, row 2`
- **Owner decisions:** None. `J27` (grace length) and `J28` (does renewal add unused time or restart from today?) are both open. The renewal behaviour was **pinned as-is by a test rather than changed**, which records it as a measurement and not an endorsement.
- **Expected behaviour:** Upgrades, downgrades, renewals and grace periods all work, and a merchant is never cut off on a day they paid for.
- **Actual behaviour:** **Two of the four limbs work; one ships inert and one is an undecided money rule.** *Upgrades and downgrades* run through `User::assignPlan()`, which recomputes entitlements and deactivates what exceeds the new plan — proved by execution under `SAAS-003` below. *Renewal* **recomputes expiry from now**, so a merchant with 20 days left who renews a monthly plan gets one month from today: **20 of the 30 days they paid for were days they already held**, and worse on a yearly plan (`J28`). *Grace periods*: `config/saas.php` ships `'grace_period_days' => env('SAAS_GRACE_PERIOD_DAYS')` with **no default**, so `App\Support\Saas\SubscriptionLifecycle::graceDays()` answers `null`, a lapsed subscription reports `EXPIRED_GRACE_UNDEFINED` and nothing is restricted — **I read the config file in this pass and confirm the value ships unset**. A non-whole-number reads as unset rather than as zero, so a typo cannot start stopping sales. **`GAP-353` closed a live defect of exactly this requirement's shape:** six surfaces each did their own expiry arithmetic and the three auth sites branched on `diff(...)->format('%r%a') <= 0`, **true on the expiry date itself** — driven over HTTP, a `Month`-plan merchant with `plan_expire_date = date('Y-m-d')` posted `/login` and came back on plan **1** with `plan_expire_date` NULL, modules cut, two of three storefronts and a staff seat switched off, while `SaasRevenueFigures::subscriptions()` still counted the row `live`. The decisive evidence was a sixth surface that was already right: `Api\DashboardController`'s `is_expired` uses `greaterThan()`, which the shipped Flutter app reads straight to the merchant's phone. The web login now agrees with it and **no API field was touched**.
- **Implementation:** `app/Models/User.php` (`assignPlan()`); `app/Support/Saas/SubscriptionLifecycle.php` (`graceDays()`, `restrictsNewSelling()`); `config/saas.php`
- **Evidence:** `GAP-353` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J27`, `J28`; `tests/Feature/Saas/LoginExpiryBoundaryTest.php`, `SubscriptionRenewalTest.php` (file existence confirmed in this pass); `config/saas.php` read in this pass
- **Gap:** **(a) Owner decision:** `J27` — how many days of grace; `J28` — the renewal arithmetic, which is a business rule on a money path. **(b) Missing functionality:** the grace limb is built and **inert**; it restricts nothing for any live merchant until the owner sets a number. **(c) Missing verification:** one behaviour is deliberately preserved and unexamined — a recurring plan with an **empty** `plan_expire_date` still downgrades at login, because `new \DateTime('')` is now; repairing such a row is a separate question. **(d) Human acceptance:** absent.
- **Responsible:** owner (`J27`, `J28`); Phase 06
- **Next action:** Answer `J27` and `J28`. Until `J27` is answered, do not describe the grace mechanism as delivered — it is wired and switched off.

### `SAAS-003` — SAAS. Subscriptions

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «عدم حذف بيانات المتجر عند انتهاء الاشتراك.» — *Do NOT delete store data when a subscription ends (see EX-011)*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SAAS table, row 3; the same rule as exclusion EX-011, whose per-id mapping the register calls **EXPLICIT**`
- **Owner decisions:** None required — this is a prohibition the plan states twice (`SAAS-003` and `EX-011`). `DECISION-ID-REGISTER.md` §3's `EX-011` verdict was rewritten on 2026-11-26 from *unverified* to **verified by execution**.
- **Expected behaviour:** The end of a subscription deactivates; it deletes nothing the merchant owns.
- **Actual behaviour:** **Verified by execution, not by reading.** Every lifecycle transition funnels through `User::assignPlan()`, which writes only `users.plan_id` / `plan_expire_date` / `active_module`, `is_active` on staff and stores past the new plan's limits, and `user_active_modules` rows. Driven: a merchant with 3 stores and 2 staff downgraded to a 1-store plan kept **3 store rows and 3 user rows**, two of each flipped to `is_active = 0`; products, orders, customers and tickets untouched on every branch. The guard **enumerates the safe set** rather than listing dangerous verbs — every row-removing statement in `assignPlan()` must be one of the two the method is permitted to make, so an unthought-of verb is caught by default (`detach()` was, as a mutant). Mutants caught include over-limit stores *deleted* instead of deactivated, products past `max_products` pruned, and the expiry handler deleting support tickets.
- **Implementation:** `app/Models/User.php` (`assignPlan()`) — the single funnel; no `Schema::drop`, `dropIfExists` or `migrate:rollback` statement exists anywhere in `app/` (**0**, measured in this pass)
- **Evidence:** `DECISION-ID-REGISTER.md` §3 `EX-011`; `tests/Unit/Saas/SubscriptionLifecycleDestroysNothingTest.php` — its four cases are `assign_plan_removes_nothing_but_the_entitlement_rows`, `the_permitted_statement_is_really_in_the_method`, `no_expiry_handler_removes_a_row`, `the_schedule_runs_no_plan_limit_prune` (read in this pass); `tests/Feature/Saas/SubscriptionDataPreservationTest.php`
- **Gap:** **(a) Missing functionality:** none. **(b) Missing verification — why this is not promoted:** two reasons, both narrow and both stated rather than waved at. The execution proof ran under the suite on **SQLite `:memory:`**, and a deletion that a MySQL foreign key would cascade is exactly the class of defect SQLite's looser enforcement hides (CLAUDE.md §3); and the row's status would otherwise rest on the register's **ordered reading** of the SAAS bullet list, which the family note above forbids as a sole basis — though here the obligation is corroborated by `EX-011`, which needs no ordered reading. **(c) Owner decision:** none outstanding. **(d) Human acceptance:** absent.
- **Responsible:** Phase 06
- **Next action:** **DONE 2026-11-30 — `tests/Support/Security/bin/verify-subscription-downgrade-on-mysql.php`, 24 checks 0 failed on MariaDB 10.11.14** at the production collation and `strict => false`, registered on `run-mysql-verifications.sh` so it is on the roster rather than off it. The downgrade removed no row, deactivated 2 of 3 stores and 2 of 3 seats, and left four products, a customer, an order and a ticket untouched; re-assigning the larger plan restored every store and seat with no row added or removed across the round trip. **Its sixth section is what makes the run non-redundant**, because the five results above would read identically on SQLite: a control inside a ROLLED-BACK transaction deleted a store (`store_wallets` 1->0, `currency_rates` 1->0) and then the merchant (**3 stores -> 0**, because `stores` references `users` ON DELETE CASCADE -- the exact shape `EX-011` forbids), and the script asserts its own premises (`@@foreign_key_checks = 1` here, `PRAGMA foreign_keys = 0` on SQLite, measured in the same process) and that the control was rolled back. Mutating `assignPlan()` to `$store->delete()` turns it 5 of 24 failed, so it can fail. **AND IT NARROWED THE GAP IT WAS WRITTEN FOR:** of the 85 foreign keys these migrations build, **none** is on `products`, `orders`, `customers` or `support_tickets` referencing `stores`, so for the merchant's own content the SQLite proof and this one agree -- the cascade risk is real for the platform-level child tables and for `stores` itself. Promotion with `SAAS-006` is now the integrator's call; full account in `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md` §4.

### `SAAS-004` — SAAS. Subscriptions

**Status: VERIFIED COMPLETE**

- **Requirement (original wording / faithful reference):** «تقييد البيع الجديد بعد انتهاء فترة السماح، مع الحفاظ على الطلبات القائمة والتتبع والدعم.» — *Restrict new selling after the grace period, while preserving existing orders, tracking and support*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SAAS table, row 4`
- **Owner decisions:** **`J27` ANSWERED 2026-11-30 — "14 days"**, recorded verbatim in `OWNER-DECISION-PACKAGE.md`'s `DECIDED 2026-11-30 (batch six)` block. It was this requirement's **precondition**: the approved text makes the restriction conditional on a grace period and states no length, which is why engineering escalated rather than choosing. The owner was given the measurement that made it a question — no grace value existed anywhere in this codebase to infer from — and the consequence: **on the 15th day after `plan_expire_date` a lapsed merchant's storefront stops accepting new orders.**
- **Expected behaviour:** After the grace period a lapsed merchant may not open new sales, while existing orders, their tracking and support all keep working.
- **Actual behaviour:** **The preservation half is delivered and asserted positively; the restriction half is built and INERT.** `App\Http\Middleware\LapsedSubscriptionSellingGuard` is wired at exactly the three doors that open a new order from outside the panel — `POST {storeSlug?}/process-order`, `POST api/{slug}/place-order` and its `-guest` twin — **enumerated from the route table rather than guessed**. Both handlers take their store from `getStore($slug)`, the same source the guard reads, so the gate and the handler can never disagree. The ~20 gateway callback controllers are deliberately **not** gated: each continues a checkout that already passed the door, and refusing there would reject a sale after the shopper's money had moved. The preservation clause is asserted **positively**: `track-order`, `order-track`, `support-ticket`, `add-ticket`, `store-ticket`, `cart` and every panel route carry the guard on **none** of their declarations. The refusal is never 401 — the shipped Flutter client force-clears on any 401 — so JSON gets 403, browsers a redirect, and the message does not disclose the merchant's billing state to a shopper. **But `config/saas.php`'s grace value ships NULL** (read in this pass), so `SubscriptionLifecycle::restrictsNewSelling()` is FALSE and **nothing is restricted for any live merchant**.
- **Implementation:** `app/Http/Middleware/LapsedSubscriptionSellingGuard.php`; `app/Support/Saas/SubscriptionLifecycle.php` (`restrictsNewSelling()`, `restrictsNewSellingForStore()`, `graceDays()`); `config/saas.php`
- **Evidence:** `OWNER-DECISION-PACKAGE.md` §K `J27`; `tests/Feature/Saas/LapsedSubscriptionSellingGuardTest.php` (file existence confirmed in this pass); `config/saas.php` read in this pass
- **Gap:** **CLOSED 2026-11-30.** (a) **Owner decision:** `J27` answered, **14 days**, implemented as `config/saas.php`'s `env('SAAS_GRACE_PERIOD_DAYS', 14)` default — a default and not a literal, so a deployment may still override it without a code change. (b) **Missing functionality:** none; the guard was already built and wired at exactly the three doors that open a new order from outside the panel, and the ~20 gateway callbacks are deliberately NOT gated because each continues a checkout that already passed the door. (c) **Missing verification:** closed, and the thing that was missing is worth naming — **every pre-existing grace case in `SubscriptionLifecycleTest` sets `config([...])` first, so the suite measured the MECHANISM and was silent about the VALUE THAT SHIPS.** While the shipped value was null that was the right division of labour; now `::test_the_shipped_grace_period_sells_on_its_last_day_and_not_the_day_after` drives the shipped configuration with no override, in **both** directions (day 14 sells, day 15 does not), because a door refusing everything would satisfy one case alone and a door refusing nothing would satisfy the other. (d) **Human acceptance:** not applicable — this is a configuration value the owner chose, not a surface.
- **The safety property is unchanged and matters more than the figure:** anything that is not a whole number of days `>= 0` still reads as **unset** rather than as zero, so a typo in an environment file cannot start stopping sales. `SubscriptionLifecycle::graceDays()` enforces it and the test drives every unreadable shape.
- **One test was INVERTED rather than deleted**, per this repository's convention: `::test_the_shipped_configuration_names_no_grace_period` asserted NULL with the reason *"a default here would be this repository inventing it"*. That reason was correct and is now **discharged by an owner decision**, so the case now pins the owner's figure and says in the file why it changed.
- **Next action:** None. **A deployment note rather than engineering work:** the figure now ships, so the first deployment carrying it begins restricting lapsed merchants on day 15. Nothing about that is automatic here — no production deployment is authorised or implied by this row.

### `SAAS-005` — SAAS. Subscriptions

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «إعادة التفعيل دون فقد البيانات.» — *Reactivation without data loss*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SAAS table, row 5`
- **Owner decisions:** None required; this is the positive counterpart of `SAAS-003` / `EX-011`.
- **Expected behaviour:** A merchant who reactivates gets their stores and staff back, with no data lost in the interval.
- **Actual behaviour:** **Driven, in both directions.** Because `assignPlan()` deactivates rather than deletes (see `SAAS-003`), reactivation is a matter of flipping `is_active` back, and that is exercised rather than argued: `SubscriptionDataPreservationTest` carries `test_reactivation_restores_the_stores_and_loses_no_data()` and `test_reactivation_restores_the_staff_seats()` — I read both case names in this pass — beside `test_the_row_counts_are_identical_across_an_expiry()` and `test_a_downgrade_keeps_every_product_over_the_new_plans_limit()`.
- **Implementation:** `app/Models/User.php` (`assignPlan()`) — the same funnel; nothing separate implements reactivation, which is why the `SAAS-003` guarantee is what makes this one hold
- **Evidence:** `tests/Feature/Saas/SubscriptionDataPreservationTest.php`, cases `test_reactivation_restores_the_stores_and_loses_no_data` and `test_reactivation_restores_the_staff_seats` (case names read in this pass; the suite was not re-run here)
- **Gap:** **(a) Missing functionality:** none identified. **(b) Missing verification — why this is not promoted:** the same two reasons as `SAAS-003`, the SQLite basis and the ordered reading, and one of its own: the tests reactivate by re-assigning a plan through `assignPlan()`, which is the only path measured; **whether every reactivation route a merchant or operator can actually reach goes through it was not enumerated here.** `SAAS-003`'s guard asserts the funnel for *deletion*, not for *restoration*. **(c) Owner decision:** none. **(d) Human acceptance:** absent.
- **Responsible:** Phase 06
- **Next action:** **DONE 2026-11-30 — `tests/Feature/Saas/ReactivationFunnelTest.php`, 6 cases, 6 of 6 mutants caught.** (No assertion count is quoted: three of the six cases enumerate over the booted route table and over `app/`, so the figure moves whenever any lane lands a route or a file — it read 3,210 when written and **3,218** after the 2026-12-01 merge forward, with the declared door sets unchanged.) **71 routed handlers** can reach `User::assignPlan()`, enumerated from the booted route table (63 plan-payment gateway callbacks, 2 auth paths, 4 operator-initiated, 2 merchant self-service), all declared literally with the equality asserted in both directions so a new door **and** a removed one each redden. **The plan-entitlement half IS a single funnel:** `users.plan_expire_date` is assigned in exactly four statements across all of `app/` and all four are inside `assignPlan()`, with a second assertion pinning them to the METHOD because the census counts per file. **The `is_active` half is NOT, and that is the finding:** `StoreController::changeStatus` and `UserController::UserUnable` both switch a store back on without consulting `max_stores`, so a merchant downgraded to one store can exceed the allowance until the next `assignPlan()` recomputes it. The direction is the **safe** one for this requirement -- the merchant gets their store back -- so both are pinned as `test_MEASURED_*`; **ESCALATED**, because making either consult the plan changes what a merchant may do with their own storefront. `is_active` carries two meanings with nothing in the schema separating them, which is why each write site is declared with which it is. See `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md` §5.

### `SAAS-006` — SAAS. Subscriptions

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «عدم حذف محتوى يتجاوز حدود الباقة المخفضة.» — *Do NOT delete content that exceeds a downgraded plan’s limits*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SAAS table, row 6`
- **Owner decisions:** None required; a prohibition.
- **Expected behaviour:** Downgrading a plan never deletes the content that now exceeds its limits.
- **Actual behaviour:** **Asserted by mutation, in the direction that matters.** The same enumerate-the-safe-set guard that carries `SAAS-003` kills the two mutants that are precisely this requirement's failure: **over-limit stores deleted instead of deactivated**, and **products past `max_products` pruned**. The positive behaviour is driven too — `test_a_downgrade_keeps_every_product_over_the_new_plans_limit()` and `test_over_limit_stores_are_deactivated_and_still_present()` (case names read in this pass).
- **Implementation:** `app/Models/User.php` (`assignPlan()`); no row-removing statement outside the two the method is permitted to make
- **Evidence:** `tests/Unit/Saas/SubscriptionLifecycleDestroysNothingTest.php`; `tests/Feature/Saas/SubscriptionDataPreservationTest.php`, cases `test_a_downgrade_keeps_every_product_over_the_new_plans_limit` and `test_over_limit_stores_are_deactivated_and_still_present`
- **Gap:** **(a) Missing functionality:** none identified. **(b) Missing verification:** the SQLite basis and the ordered reading, as `SAAS-003`. In addition, «محتوى» (*content*) is broader than stores, staff and products: the guard proves that `assignPlan()` removes no rows at all, which covers every content type by construction, **but only for that method** — a content type pruned by some other actor on downgrade would not be caught, and no such actor was enumerated. **(c) Owner decision:** none. **(d) Human acceptance:** absent.
- **Responsible:** Phase 06
- **Next action:** **The MySQL re-run is DONE — see `SAAS-003`'s next action.** All four products survived a plan whose `max_products` is 1 and were not even deactivated, measured on MariaDB 10.11.14. Promote with `SAAS-003`; the two stand or fall together, and both now rest on evidence that does not depend on the register's ordered reading. The «محتوى»-is-broader caveat is unchanged: the guard still proves only that `assignPlan()` removes no rows, and no other actor was enumerated.

### `SAAS-007` — SAAS. Subscriptions

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات التجار.» — *Separate platform revenue (MRR/ARR) from GMV and merchant sales*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SAAS table, row 7; carried as GAP-192`
- **Owner decisions:** None. `GAP-192` records that **the owner has not accepted either screen**.
- **Expected behaviour:** Platform revenue (MRR/ARR) is reported separately from GMV and from merchants' own sales, and the two are never confused on a screen.
- **Actual behaviour:** **Built 2026-11-25 and explicitly NOT closed.** `App\Services\SaasRevenueFigures` computes MRR, ARR and paying-merchant counts from `plans`/`users`, and plan receipts per currency from `plan_orders`, on two operator-only screens. **Every figure states its own period, basis and exclusions**, receipts are never added across currencies (the schema records no rate per payment date), and the screen says in its own words that this is not what shoppers pay merchants — which is the requirement itself, stated where an operator chooses between `Platform revenue` and `Platform analytics`. An independent financial review raised fifteen findings and **three were real corrections to the producer**: the receipt bucket key and the platform denomination both used `strtoupper(trim())` where the project's single definition of a currency code is `CurrencySymbol::code()`, so a `price_currency` of `Dollar` split one real currency in two; `MoneyText::buckets()` was called with its default `dropEmpty`, so a settled payment of 0.00 — an ordinary free-plan or 100%-coupon purchase — vanished from the screen entirely, row and order count; and ARR was derived from the **rounded** MRR. A fourth finding was **refuted by measurement and the refutation is the useful part**: `plan_orders.price` is `$table->float('price')`, so `MetricCaveat::FLOAT_PRECISION` was attached — then a MySQL run showed Laravel 11's `float()` emits a **`double`** and `2500000.49` round-trips exactly, so the caveat came back out and its **absence** is now pinned. The 12× MRR overstatement from unrecognised `plans.duration` spellings is closed on the **read** side: an unrecognised duration goes to a named, visible `Duration not recognised` bucket rather than down the monthly branch at its whole price. **RE-MEASURED 2026-11-30, by driving `forPlatform()` rather than reading it, and four things changed.** (1) The **write** side of the duration defect is now closed too — `H1` was answered and `PlanController::durationRulesForCreate()`/`::durationRulesForUpdate()` enforce the three words. (2) **The "last 30 days" receipts window was wrong at both edges**: `created_at >= $now->subDays(30)` with no upper bound spans **thirty-one** calendar days from a midday instant and admits future-dated rows, which is the identical defect review had already corrected in `PlatformAnalyticsFigures::recentBounds()` — the screen beside this one — so the operator's two 30-day money figures were taken over different windows. `SaasRevenueFigures::recentBounds()` is now the same expression, and the period label is the shared `last :count days` key built from the producer's own constant instead of a literal `30` typed out beside it. (3) **`J27` (14-day grace, 2026-11-30) made the single `lapsed` row a false statement**: `LapsedSubscriptionSellingGuard` lets a merchant inside grace open new orders and refuses one past it, so `in_grace` is now its own counted row taken from `SubscriptionLifecycle::graceDays()`, with the row REASONS chosen by the configuration — with no grace configured nothing is restricted, so the "past the grace period" wording would be the opposite of the truth. **No money figure moved**: whether grace counts toward MRR is a commercial rule and the screen states the question. (4) **The separation was stated on only one of the two screens** — `platform/analytics.blade.php` said nothing about the platform's own revenue — and now both state it, bilingually, with a link each way. (5) **NEITHER FIGURE WAS DOCUMENTED, AND THE MERCHANT HALF OF THE SAME SEPARATION HAD BEEN DOCUMENTED SINCE PHASE 05 — closed 2026-11-30.** `PHASE-05-METRIC-DEFINITIONS.md` defined **§1 Gross merchandise value**, the merchant side of this very separation, and carried **no section for MRR or ARR at all**, while the two sibling operator presenter figures (§18 Popular Plan, §19 Popular Coupon) each had one on exactly the ground that would cover these — they read platform subscription records rather than §11 rule 1's three money records. So the money figures at the centre of this requirement were the most conspicuous undocumented figures on the operator surface, and `ANA-008` was open against them by omission rather than by argument. **§20 (MRR) and §21 (ARR) now exist**, registered in `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` so the registration is itself ratcheted, and §1 points at §20 while §20 points back at §1 — **the separation stated from both sides in the document, the same two-sidedness the screens had just been given**. And the screen gained the half `ANA-008` names first: a *Where these figures come from* block rendering a **source sentence per figure**, built by the producer and never by the view, naming `plans.price`, `plans.duration`, `users.plan_expire_date` and `plan_orders`. That is the **first rendered source statement in this product** — `ANA-008` (d)'s "not one rendered string" is now false — and it carries a real `ANA-007` omission beside the figure most open to being misread: **MRR reads no payment record at all**, so a merchant who has never settled an invoice contributes their whole monthly price. The standard reading of MRR is unchanged; it is now SAID, next to the number, with the collected figure named as a different figure off a different table. (d) stays open as written because it says *merchant-reachable* and this screen is operator-only.
- **Implementation:** `app/Services/SaasRevenueFigures.php` (`forPlatform()`, `subscriptions()`, `receipts()`, `recentBounds()`, `buckets()` — `forPlatform()` is where each figure's `source` sentence is built); `app/Support/Saas/SubscriptionLifecycle.php` (`graceDays()`, the boundary the figure now shares with the selling door); `resources/views/superadmin/platform_revenue.blade.php` (the figures and the *Where these figures come from* block) and `resources/views/platform/analytics.blade.php` (the other side of the separation); the operator resources screen; `docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md` §1, §20, §21 and their registration in `tests/Unit/Metrics/MetricDefinitionsAreDocumentedTest.php`; `app/Support/Metrics/MetricCaveat.php`
- **Evidence — AND THE PROVENANCE OF EVERY NUMBER IN IT MATTERS HERE, because the branch that wrote this row was terminated mid-task and committed its claims unrun.** The commit said so in its own message (*"No gates were run on this state, no mutation battery was completed"*), so the mutation and MySQL figures below were **assertions, not measurements**, until they were executed on 2026-11-30 and found to be **correct as written** — which is the outcome to record plainly rather than quietly inherit. Measured: `tests/Support/bin/mutate-saas007-boundaries.py` — **13 mutations, 13 caught, 0 survived** (9 for the window, grace and separation work, plus 4 added for the source statements — one of them, no. 13, making the MRR source claim `plan_orders`, because a source statement can be WRONG as well as absent and a wrong one is worse than none); `tests/Support/Security/bin/verify-saas-subscription-buckets-on-mysql.php` — **17 checks, 0 failures on 10.11.14-MariaDB-0ubuntu0.24.04.1**, and it is registered in `run-mysql-verifications.sh` so it stays on the roster (a script off that roster is never re-run). Suite: `php artisan test tests/Feature/Saas` — **250 passed, 2,815 assertions** before the documentation slice and **257 passed, 2,856 assertions** after it. Files: `tests/Feature/Saas/PlatformRevenueFiguresTest.php`, `PlatformRevenueScreenTest.php`, `PlatformResourcesScreenTest.php`, `PlatformRevenueSeparationIsTwoSidedTest.php`, `PlatformRevenueFiguresStateTheirSourceTest.php` and `SubscriptionRenewalTest.php`'s two classifier-agreement cases; `tests/Unit/Metrics/MetricDefinitionsAreDocumentedTest.php` (the §20/§21 registration); `GAP-192` and `GAP-253` in `MASTER-PLAN-GAP-REGISTER.md`; `verify-saas-revenue-on-mysql.php` — the receipts query — **re-run at the final state and 30 checks, 0 failures on the same server**, because this pass added a `source` key to both receipt windows and a harness that bootstraps the producer is the cheapest place for that to go wrong. **47 checks across the two, 0 failures.** The **91 tests** figure is `GAP-192`'s for the original slice and is not re-measured here; the 2026-11-30 additions are **19 cases** — 12 for the window, grace and two-sided separation work, plus 7 for the source statements and the §20/§21 documentation.
- **Gap:** **(a) Missing functionality:** none identified against the requirement's own text. The duration write side is closed (`H1`), and the metric-definition and source halves (`ANA-008`) are closed **for this surface** — §20/§21 plus a rendered source per figure. "No merchant-facing or exportable form" is carried here as an observation and **not** as a gap against this clause: the recovered text asks that platform revenue be separated from merchant sales, and names no audience and no export. **The one thing that is a gap in a NEIGHBOURING requirement rather than this one:** `ANA-008` (d) asks for a source statement on a *merchant-reachable* surface, and this screen is operator-only, so that clause stays open on its own row and is not closed by this work. **(b) Missing verification:** `GAP-253` records that this producer's two `selectRaw` statements are counted by **no** raw-query inventory, and that the blind spot is **115 sites** against 298 visible — about 72%. Classifying them is repo-wide work, not this requirement's. **(c) Owner decision — and it is the whole of what is left besides acceptance:** does a subscription **inside the grace period** count toward MRR? `J27` created that population on 2026-11-30; engineering has taken the conservative half (it is not revenue) and the screen counts it in a named row with the question printed beside it, so a different rule can be seen before it is chosen. The duration vocabulary is answered (`H1`). **(d) Human acceptance:** absent — nobody has looked at either screen, in either language.
- **Responsible:** Phase 06; owner (acceptance, and the duration vocabulary)
- **Next action:** Answer the grace-period question above, and present both screens for acceptance in Arabic and English — **and that is now the whole of what is left on this row**, both halves being the owner's: the engineering claims the terminated branch left unverified were executed on 2026-11-30 and held, and the documentation and source halves are built. Present §20/§21 with the screens, since the screen's source sentences and the document's **Source.** lines are asserted to name the same records and the owner should see both. `plans.duration` is already constrained server-side, and the `MetricCaveat::FLOAT_PRECISION` implication `GAP-192` named has been measured — `orders.final_price` is also a `double`, the caveat's stated basis was corrected and the caveat **retained** on the "migrations are not the schema" ground, with the merchant-facing wording escalated as `J24` — so neither is outstanding. `GAP-253`'s raw-SQL classification stays on its own row.

### `KYC-001` — KYC. Identity verification

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «توثيق الأفراد والشركات.» — *Verification of individuals and companies*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the KYC table, row 1; carried as GAP-194`
- **Owner decisions:** None. `J31` asks which documents are required per subject type and per authority; until it is answered the feature **refuses every upload**.
- **Expected behaviour:** An individual merchant and a company merchant can each be verified, and the product knows which.
- **Actual behaviour:** **The mechanism is built and INERT BY CONSTRUCTION.** `kyc_verifications` and `kyc_documents` exist (`database/migrations/2026_11_26_000100_create_kyc_verifications_table.php`, `..._000200_create_kyc_documents_table.php`), `App\Models\KycVerification` declares `INDIVIDUAL` and `COMPANY` constants and a row answers "has <authority> verified <store>, as an individual or a company, and until when", and eight `kyc.*` routes are declared in `routes/web.php`. **But `config('kyc.document_kinds')` ships EMPTY** — I read `config/kyc.php` in this pass: all six subject×authority lists are `[]` — and an empty list refuses every upload. **So no merchant can be verified today, of either type.** That is deliberate and is the safest default available: identity papers are sensitive personal data under the project's standing safety boundary, so a mechanism collecting them before anybody decided which papers are required would be collecting data nobody asked for. **`GAP-194`'s central claim ("Not located. No KYC or identity-verification surface") is now FALSE and the register records that**; this row exists so the matrix stops saying it by omission.
- **Implementation:** `app/Models/KycVerification.php`, `app/Models/KycDocument.php`; `app/Services/Kyc/` (`KycAccess`, `KycAccessLog`, `KycAuthority`, `KycDocumentStore`, `KycRefusal`, `KycRenewal`, `KycReview`); `app/Http/Controllers/KycVerificationController.php`; `config/kyc.php`
- **Evidence:** `GAP-194` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J31`; `config/kyc.php` and the two migrations read in this pass. The register's **123 tests, 23 mutants, 23 caught** is its figure for the family, not re-measured here.
- **Gap:** **(a) Owner decision — and it is the whole of the gap:** `J31`. Eleven questions follow from one blank; the four that matter most are which documents per subject type **and** per authority, validity periods, who may approve beyond "the platform operator", and **what a lapse costs** — today, measured and asserted, **nothing happens**, and nothing in the product *depends* on a verification: no payment method, no plan. **(b) Missing functionality:** none pending (a). **(c) Missing verification:** the end-to-end path has never run with a real document, because it cannot. **(d) Human acceptance:** absent.
- **Responsible:** owner (`J31`), then Phase 06
- **Next action:** Answer `J31`. Naming one document kind switches the feature on, so it is an owner action, not a config tidy-up.

### `KYC-002` — KYC. Identity verification

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «إدارة الوثائق الخاصة والمراجعات والتجديد وسجلات الوصول.» — *Manage private documents, reviews, renewal and access logs*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the KYC table, row 2; carried as GAP-194`
- **Owner decisions:** None. `J31` covers the renewal and approval policy; **`J32` is a security decision**, not a policy blank, and is the one entry in §K of that kind.
- **Expected behaviour:** Private identity documents are stored, reviewed, renewed when they lapse, and every access to one is logged.
- **Actual behaviour:** **All four limbs have a mechanism.** *Private documents*: a local `kyc` disk rooted at `storage/app/private/kyc` with **no `url` key**, so `Storage::disk('kyc')->url()` throws rather than minting a public address; `KycDocumentStore::assertPrivateRoot()` refuses a root resolving inside `public/`, `uploads/` or `storage/app/public`; stored names are `<store>/<authority>/` plus 64 hex characters from `random_bytes(32)` with **no extension** and nothing of the merchant, kind or time in them. *Reviews*: `App\Services\Kyc\KycReview`, with `kyc.queue`, `kyc.documents.decide` and `kyc.records.decide` routes. *Renewal*: `App\Services\Kyc\KycRenewal` and `App\Console\Commands\ExpireKycVerifications`, signature `kyc:expire`. *Access logs*: `App\Services\Kyc\KycAccessLog` over the existing `audit_logs`, with a `kyc.documents.access-log` route. **The whole family is inert** for `KYC-001`'s reason.
- **Implementation:** `app/Services/Kyc/KycDocumentStore.php`, `KycReview.php`, `KycRenewal.php`, `KycAccessLog.php`, `KycAccess.php`, `KycRefusal.php`; `app/Console/Commands/ExpireKycVerifications.php`; `app/Http/Controllers/KycVerificationController.php`; `config/kyc.php`; `config/filesystems.php` (the `kyc` disk)
- **Evidence:** `GAP-194` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J31`, `J32`; `docs/security/p1-sec-40-apache-deny.conf` (the written, unactivated deny rules); the eight `kyc.*` route declarations and `config/kyc.php` read in this pass
- **Gap:** **(a) A CONTROL THIS DOES NOT HAVE, and it is not a policy blank — `J32`.** Per `P1-SEC-40`'s own live measurement the deployed document root **is the repository root** and `.htaccess` carries no deny rules, with `GET /storage/logs/laravel.log` answering **200** with 3,421,645 bytes. **On that host a directory choice is not a control.** Engineering guarantees the path is unguessable and no URL is ever minted; it cannot refuse a client that already knows the path. Related and separate: encryption at rest under a key **separate from the published `APP_KEY`**, which is in git history and unrotated and is therefore an encoding, not a control (CLAUDE.md §1). **(b) Owner decision:** `J31`'s validity periods, approvers, and what a lapse costs. **(c) Missing functionality:** none pending (a) and (b). **(d) Human acceptance:** absent.
- **Responsible:** owner (`J32`, then `J31`); then Phase 06
- **Next action:** Activate the already-written deny rules at `docs/security/p1-sec-40-apache-deny.conf` — GROUP 2 already refuses `^/storage/(logs|framework|app)`, which covers this root. Do not treat the private disk as sufficient until they are live.

### `KYC-003` — KYC. Identity verification

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «فصل توثيق Store Syria عن توثيق مزودي الدفع والتراخيص الحكومية.» — *Separate Store Syria verification from payment-provider and government-licence verification*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the KYC table, row 3; carried as GAP-194`
- **Owner decisions:** None outstanding for this clause.
- **Expected behaviour:** Store Syria's own verification of a merchant is never confused with a payment provider's or a government licence body's.
- **Actual behaviour:** **The separation is STRUCTURAL rather than procedural, which is the strongest form available.** `kyc_verifications` is unique on `(store_id, authority)`, `authority` is constrained to `{store_syria, payment_provider, government_licence}` via `App\Services\Kyc\KycAuthority`, and **no column anywhere answers "is this store verified" without naming an authority** — the register records that asserted **in all six ordered pairs**, so neither direction can leak into the other. **AND IT HAS NOW BEEN EXERCISED AGAINST REAL VERIFICATIONS, which is what this row was waiting for.** `J31` was answered on 2026-11-30 — *"Store Syria cells only, for now."* — so a document can be stored, and `tests/Feature/Kyc/KycAuthorityAnswersStayApartTest` drives one verification per authority on ONE store end to end through the real doors: all five `company`/`store_syria` kinds stored and approved, the record approved, and the other two authorities asserted UNSUBMITTED **on the table**, with `isCurrent()` read per authority. **The owner's half-answer makes the evidence stronger than the symmetric case this row imagined**, because the three authorities are now configured DIFFERENTLY: `payment_provider` and `government_licence` collect nothing, so they refuse every kind — including the kinds Store Syria collects — with the reason `no_kinds`, against a positive control that accepts the same file and kind on the `store_syria` profile. A stored document also cannot be refiled under another authority (the model's `saving` guard), and the row is re-read from the table after the refusal.
- **Implementation:** `app/Services/Kyc/KycAuthority.php`; `app/Models/KycVerification.php`; `app/Models/KycDocument.php`; `config/kyc.php` (`document_kinds`, two cells filled 2026-11-30 and four deliberately empty); `resources/lang/{en,ar}/kyc.php`; `database/migrations/2026_11_26_000100_create_kyc_verifications_table.php`
- **Evidence:** `tests/Feature/Kyc/KycAuthorityAnswersStayApartTest` (4 tests — the end-to-end separation on one store, the empty-cell refusal keyed on `no_kinds` with a positive control, the refile refusal, and the record-without-documents reading); `tests/Unit/Kyc/KycDocumentKindsDecisionTest` (8 tests — the owner's two lists verbatim and in order, the four empty cells asserted present-and-empty, and a label in both locales for all 8 kinds); `tests/Support/bin/mutate-j30-j31.py` (13 mutations, all caught, one of which exposed `Translator::has()`'s English fallback silently satisfying the Arabic census); `docs/development/phase-6/KYC-DOCUMENT-KINDS-FOR-OWNER-DECISION.md` (the DECIDED block); `GAP-194` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J31`
- **Gap:** **(a) Missing verification:** the behavioural gap this row carried is CLOSED — the separation is now exercised against real verifications, in the asymmetric configuration the owner chose. What remains is the ordered-reading caveat in the note above this group (the id-to-bullet pairing is the register's reading, not the source's own numbering), which no test can resolve. **(b) Missing functionality:** none identified for this clause. One reading is pinned rather than fixed: an authority whose cell is empty can have its RECORD approved with no document, which is `KycAuthority::PAYMENT_PROVIDER`'s own stated posture — Store Syria *records* that verification and does not perform it. **(c) Owner decision:** none for the separation itself. `J31` is answered; validity periods, approvers beyond the operator and the cost of a lapse stay explicitly open in that answer and belong to `KYC-002`. **(d) Human acceptance:** absent — nobody has looked at the two merchant verification screens with the owner's real document list on them.
- **Responsible:** Phase 06 (human acceptance); owner (acceptance)
- **Next action:** Human acceptance of the merchant verification screen with the owner's list rendered, in Arabic and English. No further engineering is owed for the separation itself.

### `MARKET-001` — MARKET. Marketplace

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «سوق للتطبيقات والثيمات والمطورين.» — *A marketplace for apps, themes and developers*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the MARKET table, row 1; carried as GAP-196, GAP-350, GAP-360`
- **Owner decisions:** **2026-11-30 — the developer half is DEFERRED, not merely blocked.** `MARKET-003` (`J33`) was answered *"Defer it explicitly, as a recorded decision."* The developer half was blocked on that row and on nothing else, so it is deferred with it and for its stated reason. The shipped browse-and-install half is unaffected and stays as measured below. **This row keeps `PARTIALLY IMPLEMENTED` rather than moving to `OWNER-APPROVED DEFERRED`**, because only one of its two halves is deferred: the browse-and-install half ships, has had two live defects closed, and still owes human acceptance and the catalogue question. Promoting the whole row on a deferral of half of it would be the silent scope reduction §4.1 forbids.
- **Expected behaviour:** A marketplace exists for apps, for themes and for the developers who supply them.
- **Actual behaviour:** **`GAP-196` read "Not located. No app/theme marketplace" and that was WRONG in the direction that mattered.** Browse and install both shipped: `resources/views/marketplace/` (5 views), `HomeController::Software()`, `::SoftwareDetails()` and `::Pricing()` over `Module::getByStatus(1)`, `GET add-on`, `GET add-on/details/{slug}`, and `POST install-modules` / `theme-addon` / `theme-enable` behind `can:manage-platform-addons`. **The developer-submission half is absent.** Two live defects on the shipped half were closed on 2026-11-26. `GAP-350`: `ModuleController::install()` derived its extract path from the **uploaded filename** and the next statement deleted that directory, so an archive named `LandingPage.zip` **deleted the shipped CMS in one request** — the theme door had already been fixed for this exact shape and the module door had not; the guard now compares the manifest `name` of installed versus incoming, read from the temp copy *before* anything is deleted, so same-name updates still work. A third defect was found reviewing that fix: `add_on_managers.module` is VARCHAR(255) and takes its value from the archive's own manifest while the review register's `subject` was VARCHAR(64), so a 200-character name **installed fine, failed the register INSERT, and no record means trusted**. `GAP-360`: `Utility::BuyMoreTheme()` had `return []` in its catch and **no return on the fall-through**, and two operator views read its keys unguarded, so `GET /addon` and `GET /addon-apps` were **HTTP 500 whenever `ecom-demo.workdo.io` was unreachable**; the shape is now guaranteed, `\Throwable` is caught rather than `\Exception`, and a **6-second timeout** replaces `default_socket_timeout`'s 60.
- **Implementation:** `app/Http/Controllers/ModuleController.php` (`install()`, `enable()`, `remove()`, `Check_Parent_Module()`, `Check_Child_Module()`); `app/Http/Controllers/HomeController.php` (`Software()`, `SoftwareDetails()`, `Pricing()`); `app/Models/Utility.php` (`BuyMoreTheme()`); `resources/views/marketplace/`
- **Evidence:** `GAP-196`, `GAP-350`, `GAP-360` in `MASTER-PLAN-GAP-REGISTER.md`; `docs/development/phase-6/PHASE-06-MARKETPLACE-FINDINGS.md`; `docs/development/phase-6/PHASE-06-THEME-INSTALL-TARGET.md`; the five marketplace views and the three `HomeController` methods confirmed to exist in this pass
- **Gap:** **(a) Missing functionality:** the developer half entirely — no submission, no developer account, no listing a developer controls. **(b) Owner decision:** `J33` (`MARKET-003`) gates it, and the catalogue question is coupled to it: whether to replace the vendored vendor catalogue at all is `MARKET-001`'s own question, and the outbound call to the vendor host is **unchanged**. **(c) Missing verification:** a measurement trap worth knowing — that vendor host **is reachable from this environment**, so the first shape assertion passed for the wrong reason until PHP's `https` stream wrapper was replaced for the duration of one call. **(d) Human acceptance:** absent.
- **Responsible:** the catalogue question is the owner's; the developer half is deferred; the shipped half is Phase 06
- **Next action:** **Not the developer half — that is deferred by the 2026-11-30 decision and must not be built.** What remains open on this row is (1) the catalogue question, which is this row's own and was NOT part of `J33`: whether to replace the vendored vendor catalogue at all, with the outbound call to the vendor host unchanged; and (2) human acceptance of the shipped browse-and-install surface. Do not treat the vendored catalogue as the delivered marketplace — it is a third party's list rendered on an operator screen.

### `MARKET-002` — MARKET. Marketplace

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «مراجعات أمنية وتوافق وإصدارات وصلاحيات.» — *Security, compatibility, versioning and permission reviews*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the MARKET table, row 2; carried as GAP-196, GAP-361`
- **Owner decisions:** None. `J34` asks what review standard an app must meet; it is open.
- **Expected behaviour:** Every app is reviewed for security, for compatibility, for its version and for the permissions it asks for, before it is available.
- **Actual behaviour:** **The review RECORD and the four review inputs are built; the STANDARD does not exist.** The inputs are read **statically — never by running the package** — and the operator screens exist; `module_review_records` carries them (`database/migrations/2026_11_26_000100_create_module_review_records_table.php`). **The pre-existing machinery is weaker than it looks, and I re-measured both halves in this pass.** `ModuleController::Check_Parent_Module()` exists, but **0 of the 70 vendored `module.json` manifests declare `parent_module`**, so it has never fired; `version` is present in **all 70** `module.json` files and **nothing compares two versions** — note that `composer.json` carries neither key, so a census keyed on the wrong manifest file reports zero for both and would be wrong about `version`. And the only way to learn a package's permissions used to be to **run** its seeder, which is `MARKET-004`'s problem as well as this one. **One of the four review inputs is no longer only an input — 2026-12-01.** The role names a package's seeders expect are now read statically by `PackageDeclaration::declaredRoleDependencies()` and ACTED ON: `ModuleSeedGuard` refuses `package:seed` when one is absent, so the fatal `GAP-361` records is unreachable through `enable()`. That is the first thing on this row that REFUSES rather than records, and it is the permission-review input doing it.
- **Implementation:** `app/Http/Controllers/ModuleController.php` (`Check_Parent_Module()`, `Check_Child_Module()`, and the four `package:seed` sites in `enable()`); `app/Support/Modules/ModuleSeedGuard.php` (`missingRoles()`, `seed()`); `app/Support/Modules/PackageDeclaration.php` (`declaredRoleDependencies()`); `app/Support/Modules/ModuleTrust.php`; `database/migrations/2026_11_26_000100_create_module_review_records_table.php`; the 70 `packages/workdo/*/module.json` manifests
- **Evidence:** `GAP-196` and `GAP-361` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J34`; `docs/development/phase-6/PHASE-06-MARKETPLACE-FINDINGS.md`. Measured in this pass: 70 `module.json` files, `parent_module` in **0**, `version` in **70**, `monthly_price: 0` in **70**. **For the seed guard (2026-12-01):** `tests/Feature/Modules/ModuleSeedGuardTest.php` — 14 cases, including the row's own surface driven through `enable()` DIRECTLY rather than over HTTP (CLAUDE.md §1: a handler check behind an `abort()`ing middleware is invisible to an HTTP test), asserting an operator on an install with no `admin` role gets a refusal that names the role, with no `add_on_managers` row and no permission rows written; `tests/Unit/Modules/VendoredSeederRoleLookupCensusTest.php` — 7 cases holding every census figure against the tree in both directions, plus the strip/no-strip difference and a cross-check that drives the production reader over the real tree; **10 mutations, 10 caught, 0 survived** (`tests/Support/bin/mutate-market002-seed-guard.py`), with one further mutation recorded there as a measured expected survivor and its reason.
- **Gap:** **(a) Owner decision:** `J34` — the standard. A record with no standard records an opinion. **(b) Missing functionality:** no version comparison; `parent_module` declared by nothing, so the compatibility check is dead code in practice. **(c) A vendored defect, GUARDED HOST-SIDE 2026-12-01 and still unpatched at source:** `GAP-361` — `packages/workdo/ProductReview/.../PermissionTableSeeder.php` does `Role::where('name','admin')->first()` then calls `hasPermission()` with **no null check**, so `ModuleController::enable()`'s re-enable branch (`Artisan::call('package:seed …')`) was a **fatal error on any install without a role named `admin`**. **It is 36 packages and 38 sites, not one** — measured over all 217 vendored seeder files with comments stripped: 40 literal `Role::where('name', '<literal>')->first()` sites in 38 files, 38 of them unguarded, naming `admin` (35), `super admin` (4) and `company` (1); exactly two test the lookup first, `LandingPage` (which creates the role) and first-party `LynomiaChat`. `App\Support\Modules\ModuleSeedGuard` now fronts all four `package:seed` calls in `enable()`: a static preflight reads whatever role names a package's seeders look up and refuses, naming the missing one, before anything runs, and a `catch (\Throwable)` backstop makes any other seeder failure a refusal rather than a stack trace. It creates no role. **The vendored seeders are untouched** — CLAUDE.md §2 forbids it and no authorisation was given — so the fatal is unreachable through the product's enable path rather than fixed at source, which is why `GAP-361` stays open. `HomeController::ensureLandingPageInstalled()` is the one first-party `package:seed` deliberately outside the guard, because it seeds `LandingPage` on an anonymous first visit and that seeder handles the missing role itself; a census test asserts there is no sixth call site. **(d) Human acceptance:** absent.
- **Responsible:** owner (`J34`, and the vendored patch); Phase 06
- **Next action:** Answer `J34`. **The second half of this line is DISCHARGED — the host-side guard landed 2026-12-01, so a re-enable is no longer fatal** (`ModuleSeedGuard`, 10 mutations all caught). What is left of it is the owner's: authorisation to patch the 38 vendored sites at source, which is the only way `GAP-361` closes rather than becomes unreachable. Then the two pieces of missing functionality in (b): no version comparison, and `parent_module` declared by nothing.

### `MARKET-003` — MARKET. Marketplace

**Status: OWNER-APPROVED DEFERRED**

- **Requirement (original wording / faithful reference):** «أسعار وعوائد للمطورين عند اعتماد نموذجها التجاري.» — *Prices and developer revenue share, once its commercial model is approved*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the MARKET table, row 3; carried as GAP-196`
- **Owner decisions:** **The requirement is itself conditional on an owner approval that has not happened.** `J33` puts it.
- **Expected behaviour:** Once the marketplace's commercial model is approved, apps carry prices and developers receive a revenue share.
- **Actual behaviour:** **Not actionable by the plan's own words, which is why this is a decision and not a gap.** The text reads «عند اعتماد نموذجها التجاري» — *once its commercial model is approved* — and that approval is nowhere in this repository. Measured in this pass: `monthly_price` is present and **`0` in all 70** vendored `module.json` manifests, and `yearly_price` sits beside it. **No pricing model and no revenue split were invented**, and `MARKET-001`'s developer-submission half is blocked on this and on nothing else.
- **Implementation:** `add_on_managers.monthly_price` / `yearly_price` exist and are unused; nothing else is built, deliberately
- **Evidence:** `GAP-196` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J33`; `docs/development/phase-6/PHASE-06-MARKETPLACE-FINDINGS.md`; the 70 manifests measured in this pass
- **Gap:** **(a) Owner decision:** the commercial model — the pricing shape and the revenue split. **This is the whole row.** **(b) Missing functionality:** everything, and correctly so: the requirement's own precondition is unmet, so building would be inventing the approval. **(c) Missing verification:** not applicable. **(d) Human acceptance:** not applicable. **This is NOT recorded as OWNER-APPROVED DEFERRED** — no owner decision defers it; it is waiting on one.
- **Owner decision, 2026-11-30:** **"Defer it explicitly, as a recorded decision."** Put as `J33`/`MARKET-003` in batch four and answered in those words; recorded verbatim in `OWNER-DECISION-PACKAGE.md`'s `DECIDED 2026-11-30 (batch four)` block. **So this is now a deferral with an owner decision behind it, which is the distinction §4.1 insists on:** the row moves `OWNER DECISION REQUIRED` → `OWNER-APPROVED DEFERRED` and is no longer an open question. The three options put were approve a model, decline one, or defer; the owner chose to defer, which settles the *disposition* without settling the commercial model, and the `monthly_price`/`yearly_price` columns stay unused by decision rather than by omission.
- **Responsible:** deferred by owner decision; revisit only on a new owner decision
- **Next action:** None. **Build nothing here** — the requirement's own precondition («عند اعتماد نموذجها التجاري» / *once its commercial model is approved*) is now deliberately unmet, so building would still be inventing the approval. `MARKET-001`'s developer-submission half is deferred **with this row and for this reason**; see its own entry.

### `MARKET-004` — MARKET. Marketplace

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «عدم تنفيذ كود خارجي غير موثوق داخل الإنتاج.» — *Do NOT execute untrusted external code in production (see EX-010)*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the MARKET table, row 4; the same rule as exclusion EX-010, whose per-id mapping the register calls **EXPLICIT**; carried as GAP-348`
- **Owner decisions:** None required; a prohibition. `DECISION-ID-REGISTER.md` §3's `EX-010` verdict was rewritten on 2026-11-26 from *holds vacuously* to **WAS VIOLATED; NOW ENFORCED**.
- **Expected behaviour:** No untrusted externally supplied code executes in production.
- **Actual behaviour:** **This was LIVE AND UNENFORCED, and recorded as holding "vacuously" while it was not.** `ModuleController::install()` extracts an uploaded zip into `packages/workdo/<name>` and writes an `add_on_managers` row with `is_enable = 0`, which reads like a safety. `PackageServiceProvider::loadDynamicAddons()` plucked that column **with no `is_enable` predicate** and handed the result to `loadAddons()`, which calls `$this->app->register($provider)` for every provider the package's own `composer.json` names and registers its migrations — **so the switch gates routes, not execution, and an uploaded package's code ran on every request before anybody reviewed it.** A status-code probe could never have seen it: `DisabledModuleRouteGuard` means a disabled module answers no routes, so every HTTP probe looked correct while the provider ran. **The premise was asserted, not inferred** — a probe package whose `register()` sets a container binding was observed binding with only the install door's own row present. Now enforced by `App\Support\Modules\ModuleTrust` plus `module_review_records`. Three design points worth keeping: `ModuleTrust` reads through the **query builder, not Eloquent**, because it runs while the container is assembling; its model is deliberately **not** `Cachable`, since a cached miss on "has this been reviewed" *is* the execution of unreviewed code; and the failure directions are **asymmetric on purpose** — table absent means trusted (the 70 vendored modules have no row), table present but unreadable means **refused** and logged `critical`. `is_enable` was deliberately not reused: `PHASE-06-DISABLED-APPLICATION-BOUNDARY.md` §3 rightly rejected filtering the loader on it, and none of that reasoning transfers to an unreviewed upload whose migrations are also its code.
- **Implementation:** `app/Support/Modules/ModuleTrust.php`; `app/Providers/PackageServiceProvider.php` (`loadDynamicAddons()`); `app/Http/Controllers/ModuleController.php` (`install()`); `database/migrations/2026_11_26_000100_create_module_review_records_table.php`
- **Evidence:** `GAP-348` in `MASTER-PLAN-GAP-REGISTER.md`; `DECISION-ID-REGISTER.md` §3 `EX-010`; `docs/development/phase-6/PHASE-06-MARKETPLACE-FINDINGS.md` §2; `tests/.../UploadedModuleDoesNotExecuteUntilReviewedTest` (named in the findings document, with its premise case `test_the_loader_does_register_an_installed_package_that_has_no_review_record`)
- **Gap:** **(a) Missing verification — CLOSED 2026-12-01; the sentence that follows is kept as the record of why this row sat where it did.** The register recorded **39 mutations, 36 caught, 3 survivors named**, and three live survivors is incomplete verification by this project's own standard. All three are now closed or dispositioned with their measurements — see the delivery block below — so (a) is no longer what holds this row. **(b) The prohibition names PRODUCTION and production was not measured.** `EX-010` says «في الإنتاج»; everything above was measured in this container. CLAUDE.md §1 records the converse rule — do not infer a feature's absence in production from the absence of its evidence here (`ARCH`) — and it cuts both ways for a control. **(c) Missing functionality:** none identified. **(d) Owner decision:** none for the boundary; `J34` for the standard the review applies, which is `MARKET-002`.
- **Responsible:** Phase 06
- **Delivered 2026-12-01 — ALL THREE NAMED SURVIVORS ARE CLOSED OR DISPOSITIONED, and the three answers are different.**
  **(1) AND (2) — THE TWO `BuyMoreTheme()` GUARDS ARE A PROVED PAIR, not two untested lines.** Each one, mutated ALONE, still survives, and that is now a measured equivalence rather than an open question: drop `is_array($json)` and `$json[$key] = …` against a string, `true` or a number raises an `\Error` the `\Throwable` catch returns `$empty` from, while against `null` the assignment auto-vivifies an array that **equals `$empty`** — so no assertion about the RETURN can tell the two versions apart; narrow the catch and, with the guard in place, nothing in the `try` throws at all (`file_get_contents` is `@`-suppressed, `json_decode` throws only with `JSON_THROW_ON_ERROR`, `stream_context_create` does not throw), so the catch's TYPE is unreachable. **TOGETHER THEY ARE NOT EQUIVALENT, AND THAT PAIR IS WHAT "DEFENCE IN DEPTH" MEANT:** remove the guard AND narrow the catch and the `\Error` escapes the method — HTTP 500 on the three operator screens whose repair §7 records. The combined mutation is now **CAUGHT**, twice, by two new cases in `AddonCatalogueSurvivesTheVendorFeedTest` that drive a payload no existing case did (`5` and `true` decode to an `int` and a `bool`, where the earlier string case could not reach the scalar-assignment `\Error`), one asserting the empty shape and one asserting that **nothing the vendor can send escapes the reader at all** — nine payloads, since the requirement is *no screen 500s* rather than *the array has three keys*.
  **(3) — THE THIRD SURVIVOR WAS NOT UNREACHABLE AND IS NOW CLOSED OUTRIGHT.** §9 called it "one unreachable branch in `PackageDeclaration::declaredPermissions()` (a seeder file that exists but cannot be read)". Measured, including the two ways that do NOT work: a **directory** named `X.php` is matched by `glob()` but `file_get_contents()` returns the empty STRING on this platform, not `false`; and clearing the read bit does nothing because the suite runs as **uid 0**. What does reach it is a **broken symbolic link** named `*.php` — `glob()` matches it and the read returns `false` — and that is on the real upload path, because `install()` extracts an operator-supplied zip and a zip can carry a symlink (a concern this repository already tracks in `RecursiveDeleteDoesNotFollowSymlinksTest`). **The distinction it protects is the one a reviewer depends on:** `declaredPermissions()` answers `null` for *nothing could be read* and `[]` for *a seeder was read and declared nothing*, and without the `continue` an unreadable seeder would set `$read = true` and report `[]` — *reviewed, declares no permissions* — which is the opposite of the truth. Three cases in `PackageDeclarationTest` now hold it, including that the branch **continues** rather than abandoning the package (a readable seeder sorted after an unreadable one must still be read) and the same branch in `declaredRoleDependencies()`, where the consequence is sharper: a seeder that cannot be read would declare no role dependency, so `ModuleSeedGuard`'s preflight would find nothing missing and let `package:seed` run.
  Evidence: `tests/Support/bin/mutate-market004-survivors.py` — **5 mutations, 5 caught, 0 survived**; `php artisan test tests/Feature/Marketplace tests/Feature/Modules tests/Unit/Modules` — **194 passed, 7413 assertions**. The two individually-surviving mutations are recorded in that script as declared, measured, output-equivalent redundancies rather than deleted, because deleting them would lose the record, and a run that prints a survivor every time trains its reader to ignore survivors.
- **Next action:** **The three survivors are DISCHARGED — do not re-run them as open items.** What remains is (b), which is not engineering's to close here: **the prohibition names PRODUCTION** («في الإنتاج») and everything above was measured in this container, so the boundary has to be confirmed on the deployed host. CLAUDE.md §1's converse rule applies — absence of evidence here is not evidence of absence there — and it cuts both ways for a control.

### `MARKET-005` — MARKET. Marketplace

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «تعليق التطبيقات أو سحب صلاحياتها دون إتلاف بيانات التاجر.» — *Suspend apps or withdraw their permissions without destroying merchant data*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the MARKET table, row 5; carried as GAP-196`
- **Owner decisions:** None required.
- **Expected behaviour:** Suspending an app, or taking its permissions away, never destroys the merchant's data.
- **Actual behaviour:** **`GAP-196` records this as having been MISSING VERIFICATION rather than missing functionality — the guarantee already held and nothing asserted it.** I re-measured the three legs of that guarantee in this pass. (1) `app/` contains **0** `Schema::drop`, `dropIfExists` or `migrate:rollback` statements. (2) `packages/workdo/` contains **no module-uninstall hook** — the single `remove()` method a loose grep finds is `ProductCompareController::remove()`, a shopper taking one product off a compare list, not an uninstall. (3) Suspension is one `UPDATE` on `add_on_managers.is_enable`. **And the "withdraw their permissions" limb is real, not notional:** `ModuleController::remove()` wraps `Permission::where('module', $removable->name)->delete()` and the `AddOnManager` row delete in **one `DB::transaction`**, with the directory delete deliberately **outside and after** it, because a filesystem unlink cannot join a database transaction and doing it last means a rolled-back delete never orphans the files. **No merchant data table is touched on any of those paths.**
- **Implementation:** `app/Http/Controllers/ModuleController.php` (`remove()`, `enable()`); `add_on_managers.is_enable`; `app/Models/Permission.php`
- **Evidence:** `GAP-196` in `MASTER-PLAN-GAP-REGISTER.md`; `docs/development/phase-6/PHASE-06-MARKETPLACE-FINDINGS.md`; `docs/development/phase-6/PHASE-06-MODULE-REMOVAL-FINDINGS.md`. Measured in this pass: 0 destructive-schema statements in `app/`, 0 uninstall hooks in `packages/workdo/`, and the transaction body of `remove()` read directly.
- **Gap:** **(a) Missing verification — CLOSED 2026-12-01 by driving the cycle; the sentence that follows is the record of what was open.** One thing I measured and did **not** resolve. `remove()` deletes the module's `Permission` rows irreversibly, and **I did not establish whether a re-install restores them**; «سحب صلاحياتها» (*withdraw its permissions*) is satisfied, but whether that withdrawal is reversible is a separate question this row does not answer, and it is named rather than assumed safe. Plus the ordered-reading caveat in the note above this group. **(b) A distinction the row depends on:** *suspend* (`is_enable = 0`, reversible, and per `GAP-348` it gates **routes**, not execution) and *remove* (irreversible for the module's own rows and files) are different acts, and the requirement's «أو» covers both. **(c) Owner decision:** none. **(d) Human acceptance:** absent.
- **Responsible:** Phase 06
- **Delivered 2026-12-01 — THE CYCLE IS DRIVEN AND THE ANSWER IS IN THREE PARTS, the third of which is a finding this row did not anticipate.**
  **(1) A RE-INSTALL ON ITS OWN RESTORES NOTHING.** `install()` extracts the package and writes the `add_on_managers` row; it **never calls `package:seed`**. So after a remove and a re-install the module is present and its permission rows are still gone. That is the fact the row said was unestablished.
  **(2) `enable()` IS THE RESTORE PATH**, through the package's own seeder — the `package:seed` call `MARKET-002`'s `ModuleSeedGuard` now fronts. With the seeder resolvable the rows return with their `module` value intact, so «سحب صلاحياتها» **is** reversible as to the permissions. The same case doubles as proof that the new guard does not block a legitimate enable.
  **(3) IT IS NOT REVERSIBLE AS TO THE MERCHANT'S GRANT, AND MY FIRST STATEMENT OF THIS WAS WRONG IN THE FLATTERING DIRECTION.** `permission_role.permission_id` carries `onDelete('cascade')`, so deleting an app's permission also strips it from every role that held it — a merchant's own staff role included — and the seeder then recreates the permission as a **new row with a new id**. I asserted "no grant comes back" and the measurement read **one**: the seeder re-grants to the platform `admin` role, exactly as the vendored seeders do. So the finding is sharper than the prediction — **the permission comes back, a PLATFORM grant comes back, and the MERCHANT's assignment does not, with nothing recording that it existed.** The assertion is now by ROLE NAME rather than by count, because a count cannot tell the two apart and that is what made the first form wrong. Whether this is «إتلاف بيانات التاجر» is a product question; it is measured and stated rather than left to a reader's assumption.
  **AND THE WITHDRAWAL'S WIDTH IS ASSERTED IN BOTH DIRECTIONS**, which is the half the requirement is really about: a bystander module's permissions, its install row, its role grant, and the merchant's own role and unrelated grants all have to survive. Three of the seven mutations are **WIDENINGS** for that reason — a test that only checks "the module's own rows went" passes for a handler that deleted everything.
  **ONE OF THOSE WIDENINGS FOUND A REAL WEAKNESS IN MY OWN FIXTURE**, and it is worth recording because the sibling removal file has the same shape: a mutation making `remove()` delete every `created_by = 1` role **SURVIVED**, because Laratrust's `Role` does not list `created_by` in `$fillable`, so `Role::create([… 'created_by' => 1])` silently stored **NULL** (probed and read back). The role the test called "the merchant's" was owned by nobody, so a mutation destroying merchants' roles could not touch it. It is now set by direct assignment with the ownership **asserted as a premise**, and the mutation is caught.
  **THE CYCLE RUNS ON A DISPOSABLE FIXTURE MODULE IN `packages/workdo/`, created and swept by the test** — `remove()` deletes the module's DIRECTORY, so naming a vendored one would delete vendored files, which is exactly why `ModuleRemovalRefusesWhatItCannotRemoveTest` refuses to drive the accept path over the route at all. `git status --porcelain packages/workdo/` is empty after the run, asserted by inspection.
  Evidence: `tests/Feature/Marketplace/RemoveThenReinstallRestoresWhatItCanTest` — **5 tests, 39 assertions**; `tests/Support/bin/mutate-market005-remove-cycle.py` — **7 mutations, 7 caught, 0 survived**; `php artisan test tests/Feature/Marketplace tests/Feature/Modules tests/Unit/Modules` — **194 passed, 7413 assertions**.
- **Next action:** **The cycle is DISCHARGED — do not redo it.** Two things remain and neither is a verification gap: **the owner's**, whether a merchant's lost role assignment counts as «إتلاف بيانات التاجر» and if so whether a removal should record the grants it cascades away so a re-install can offer them back; and **human acceptance**, which is absent.

### `SUPPORT-001` — SUPPORT. Merchant support

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «التذاكر وفرق الدعم وSLA وقاعدة المعرفة والفيديوهات.» — *Tickets, support teams, SLA, knowledge base and videos*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SUPPORT table, row 1; carried as GAP-176, GAP-349`
- **Owner decisions:** None. `GAP-176` records that the teams-and-SLA half needs a **new table**, which CLAUDE.md §2 makes an owner escalation (persistent migration); nothing was migrated for it.
- **Expected behaviour:** Merchants raise tickets; support teams own them against an SLA; a knowledge base and videos answer the rest.
- **Actual behaviour:** **Measured per limb, and it is one of five.** *Tickets*: two desks exist and **neither carries a team, an assignee or an SLA column** — the first-party `support_tickets` table and the vendored `packages/workdo/Helpdesk` one, which has `category_id`/`status_id` and **no `store_id` at all**. *Teams* and *SLA*: absent. *Videos*: no table, model or route anywhere. *Knowledge base*: the only knowledge-base-shaped surface is the per-store storefront FAQ, which is **merchant→shopper, not platform→merchant**, so it answers a different requirement. **`GAP-349` closed a live customer-to-customer disclosure inside a tenant on the ticket path:** `SupportTicketController::conversion_store()` used `$file->getClientOriginalName()` while the six storefront sites all route through `PlatformUploadPolicy::storedName()`, and `P1-SEC-71` had scoped itself to the storefront and left the panel door. **Reproduced rather than argued** — two replies on two *different shoppers'* tickets, each attaching `invoice.pdf`, produced **one file on disk**, so shopper A's reply row then served shopper B's document to A through A's own thread. Both shoppers are customers of the same store, so `StoreScope` cannot help.
- **Implementation:** `app/Http/Controllers/SupportTicketController.php` (`conversion_store()`, `index()`, `ticket_status_change()`); `app/Services/PlatformUploadPolicy.php` (`storedName()`); `database/migrations/2024_01_25_072330_create_support_tickets_table.php`; `packages/workdo/Helpdesk/`
- **Evidence:** `GAP-176` and `GAP-349` in `MASTER-PLAN-GAP-REGISTER.md`; `tests/Feature/Support/MerchantReplyAttachmentNameTest` (3 cases; reverting the fix turns 2 of 3 red — the register's figures)
- **Gap:** **(a) Missing functionality:** support teams, assignees and SLA; videos; a platform→merchant knowledge base. Each of the first three needs a new table. **(b) A structural defect, OPEN:** `support_tickets.ticket_id` **still has no unique index** — the generator now carries entropy, which makes a collision improbable rather than impossible, and the index is the structural fix and the same owner escalation. **(c) Owner decision:** the knowledge base and videos **overlap Phase 03's separately scoped bilingual Documentation Center**, so ask which phase owns them before building either. **(d) Two measured defects left to other owners:** `SupportTicketController::index()` excludes the platform operator by a `type != 'super admin'` string test, which is the shipped audience and part of `D-P6-14`, and `ticket_status_change()` still has **no permission gate**. **(e) Human acceptance:** absent.
- **Responsible:** owner (the new tables, and the Documentation Center boundary); Phase 06
- **Next action:** Put the three new tables and the `ticket_id` unique index to the owner as one migration question; settle the knowledge-base/Documentation-Center boundary before building either.

### `SUPPORT-002` — SUPPORT. Merchant support

**Status: PARTIALLY IMPLEMENTED** *(corrected 2026-11-30 — this row read NOT IMPLEMENTED against a substantially built requirement; see Actual behaviour)*

- **Requirement (original wording / faithful reference):** «مساعدة سياقية وإعلانات للويب وFlutter.» — *Contextual help and announcements, for web and Flutter*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SUPPORT table, row 2; carried as GAP-176`
- **Owner decisions:** None found.
- **Expected behaviour:** Merchants get help in the context they are in, and platform announcements reach them — on the web **and** in the Flutter admin app.
- **Actual behaviour:** **ABSENT on both halves, and I re-measured the load-bearing half in this pass.** `GAP-176` records no announcement table, model, route or view and no contextual-help system. The claim that decides the Flutter half is that `routes/api.php` carries no ticket or help endpoint at all: measured here, a case-insensitive search of `routes/api.php` for `ticket`, `help`, `announce` and `faq` returns **zero** matches. **So the Flutter half has no surface to reach parity with** — this is not a parity defect, it is an absent capability on both clients. The requirement names both explicitly («للويب وFlutter»), so a web-only announcement system would satisfy half of it.
- **Implementation:** None. Nothing implements either clause.
- **Evidence:** `GAP-176` in `MASTER-PLAN-GAP-REGISTER.md`; `routes/api.php` searched in this pass (0 matches for `ticket|help|announce|faq`)
- **THIS ROW WAS FACTUALLY FALSE UNTIL 2026-11-30, in the direction that understates delivery.** It read *"(a) Missing functionality: the whole requirement, both clauses, both clients"* and *"(c) Missing verification: not applicable; there is nothing to verify"*. **Both clauses are built on both clients.** Measured on the integrated tree: contextual help is `app/Support/Help/ContextualHelp.php` + `resources/views/help/index.blade.php` + 2 `merchant.help` route declarations + the `x-ss.contextual-help-link` header control; announcements are `app/Http/Controllers/MerchantAnnouncementController.php` + `app/Support/Help/MerchantAnnouncements.php` + `resources/views/announcements/index.blade.php` + 3 `merchant.announcements` declarations + the `x-ss.announcements-link` header control; **the migration exists** (`2026_11_26_000300_create_platform_maintenance_announcements_table.php`); five test files cover them; and the Flutter half is `lib/view/screen/announcement_screen/announcement_screen.dart` with `test/controllers/announcement_help_sheet_reopen_test.dart`. **This is the SEVENTH instance of the absent-versus-present inversion `CLAUDE.md` §4.1 records** (`EX-010`, `GAP-195`…`GAP-199`, `GAP-197`), and the first in which the error understated rather than overstated what exists — a reader acting on this row would have rebuilt a delivered feature.
- **Gap:** **(a) Missing functionality:** the surface COVERAGE of contextual help, not its mechanism. `ContextualHelp::surfaceForRoute()` answers null for most of the panel and its own docblock records that as expected rather than a defect, so a screen gains help by a one-line addition to `routeSegments()` — the open question is how many of the 334 merchant screens must have it, which the one-line recovered requirement does not say. **(b) Owner decision:** what "contextual" is to mean, i.e. that coverage — the migration question is CLOSED, since the table shipped. **(c) Missing verification:** human acceptance, and the Flutter surfaces have no mobile build or device evidence because no Android SDK exists in any container used so far. **(d) Human acceptance:** not applicable. **This is NOT recorded as OWNER-APPROVED DEFERRED:** no owner decision defers it, and per CLAUDE.md §4.1 an engineering report deferring something is not one.
- **Responsible:** owner (the COVERAGE question only), then Phase 06 for whatever it answers
- **Next action:** Put the coverage question to the owner — how many merchant screens must carry contextual help — and nothing else. **Do not re-scope the mechanism or the migration; both shipped.** Flutter parity for the announcement FEED exists; what has never been possible in any container is a mobile build or device evidence.

### `SUPPORT-003` — SUPPORT. Merchant support

**Status: IMPLEMENTED - VERIFICATION INCOMPLETE**

- **Requirement (original wording / faithful reference):** «مراجعة Support Ticket وHelpdesk الحاليين قبل استبدالهما.» — *Review the existing Support Ticket and Helpdesk modules before replacing them*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SUPPORT table, row 3; carried as GAP-176`
- **Owner decisions:** None. The review's verdict is engineering's and **has not been put to the owner**, which is this row's gap.
- **Expected behaviour:** Both existing ticket desks are reviewed before either is replaced.
- **Actual behaviour:** **The obligation is discharged and nothing was replaced.** `GAP-176` records the review as **SATISFIED 2026-11-25**, with the verdict **KEEP BOTH AND FIX IN PLACE**. It was a real review rather than a reading: **four first-party defects were found by it and closed in the same change** — the merchant reply door `SupportTicketController::conversion_store()` resolved tickets with a bare `SupportTicket::find()` and wrote **cross-tenant replies for a principal that resolves no tenant**, filing the row and its attachment under the *actor's* store; the shopper's ticket list and both order pickers in `AccountProfileController` had **no store predicate from any source**; `ticket_id = time()` gave two shoppers in one second one number; and `SupportTicket::$fillable` declared a column that does not exist. **A fifth was found on 2026-11-26 and closed (`GAP-349`).** The review also caught a test that proved nothing: the case claiming to cover the reply door **posted `description` where the handler validates `reply_description`, so it passed on the open door** — corrected, with a control.
- **Implementation:** No code implements this requirement; it is a process obligation. The review's **consequences** are in `SupportTicketController` and `AccountProfileController`.
- **Evidence:** `GAP-176` in `MASTER-PLAN-GAP-REGISTER.md` (the `SUPPORT-003` verdict and the four defects); `GAP-349`; `tests/Feature/Support/MerchantReplyAttachmentNameTest`
- **Gap:** **(a) Missing verification — why this is not promoted, and it is not about code:** a *review* requirement is discharged by its **verdict being accepted**, and "keep both and fix in place" is an engineering conclusion with no owner decision behind it. Until the owner accepts it, the review exists and its disposition does not. Plus the ordered-reading caveat in the note above this group. **(b) Missing functionality:** none — this requirement asks for a review, not a build. **(c) Owner decision:** accept or reject the verdict. **(d) Human acceptance:** that *is* (a) and (c) here, which is why this row is worth reading closely: for `SUPPORT-003` acceptance is not a formality, it is the requirement.
- **Responsible:** owner (accept the verdict); Phase 06 thereafter
- **Next action:** Put "keep both desks and fix in place" to the owner as a decision. If it is accepted, this row is complete on evidence independent of the pairing; if it is not, the replacement question reopens.

### `SUPPORT-004` — SUPPORT. Merchant support

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «وصول دعم مؤقت ومحدد بموافقة التاجر وسجل تدقيق.» — *Temporary, scoped support access with merchant consent and an audit log*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SUPPORT table, row 4; carried as GAP-197`
- **Owner decisions:** `J30`'s FIRST value is ANSWERED — **"Measure first, then enforce." (2026-11-30)**, which authorises the merchant consent screen and the measurement and **not** enforcement. The other three — duration, scopes, approver count — still ship as placeholders, marked as such in `config/support_access.php` beside their questions.
- **Expected behaviour:** An operator reaching into a merchant's account does so temporarily, within a scope, with that merchant's consent, and leaves an audit trail.
- **Actual behaviour:** **Every adjective of this requirement is a clause, and before this work ONE of four was implemented.** `GAP-197` said no impersonation door existed and **called that absence a security property. It was false, and read as written it told the owner to decline `SUPPORT-004` because building it would add a cross-tenant door** — when the door was already there at `StoreController::LoginWithAdmin()` (with `::ExitAdmin()` and `UserPolicy::impersonate()` beside it), unconstrained by consent, expiry or scope. **`SUPPORT-004` NARROWS an existing unconstrained door; it does not open a new one.** Now built: *temporary* — `expires_at` is NOT NULL and **a null expiry reads as EXPIRED**, with a configured ceiling enforced at creation; *scoped* — one store per grant plus a scope name, and **only a `full` scope admits impersonation**, because `Impersonate::take()` signs the operator in **as** the merchant and no filter in that path could confine the session; *consented* — only the tenant root may consent and `consented_at` is **outside `$fillable`**; *audited* — over the existing `audit_logs` with the grant as subject, eight new action names. Wired into `LoginWithAdmin()` in **both** config modes. **AND THE CONSENT CLAUSE NOW HAS A SURFACE, which is what kept this row partial.** `J30`'s answer (2026-11-30) authorised the merchant-facing screen: `GET /support-access` shows the tenant root every grant against their stores — live and historical — with its stated reason, its scope, its expiry and its use count, and allows or ends it. `consented_at` stays outside `$fillable` and is written only by `SupportAccessGrants::consent()`. **Only the tenant root reaches it**: the platform operator is refused (an operator who could consent would be self-authorising, which is the state this requirement exists to end), a staff member of the tenant is refused (the narrow reading of §5b, which is the reversible one), and a merchant who has demoted their own `type` resolves no tenant at all — `created_by = 1` is not a tenant. An emergency grant is LISTED without a consent control, because `SUPPORT-005` authorises it by approvals *instead of* consent, and the merchant may still end it. **Enforcement is still OFF and nothing in the screen reads it**, asserted as a census over the comment-stripped source of all three new files.
- **Implementation:** `app/Support/SupportAccess/` (`SupportAccessGate.php`, `SupportAccessGrants.php`, `SupportAccessAudit.php`, `SupportAccessScope.php`, **`SupportAccessConsent.php`** — the merchant-side predicate); `app/Models/SupportAccessGrant.php`, `app/Models/SupportAccessApproval.php`; **`app/Http/Controllers/SupportAccessConsentController.php`**; **`resources/views/support_access/consent.blade.php`**; **`app/Console/Commands/SupportAccessGapReport.php`** (`php artisan support:access-gap`); `routes/web.php` (three routes inside the `auth` group, no route-level middleware beyond it); `database/migrations/2026_11_26_000100_create_support_access_grants_tables.php`; `config/support_access.php`; `app/Http/Controllers/StoreController.php` (`LoginWithAdmin()`); `app/Support/Audit/RecordImpersonation.php`
- **Evidence:** `GAP-197` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J30`; `docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`; `tests/Unit/Support/SupportAccessOwnerQuestionsTest.php` (ratchets the four values in **both** directions against the real config), `tests/Feature/Support/SupportAccessGrantStructureTest.php`, `SupportAccessEnforcementTest.php`, `SupportAccessGrantMechanismTest.php`, **`SupportAccessConsentScreenTest.php`** (15 tests — the screen in both directions, consent, withholding, withdrawal after consent, and a refusal keyed on the ROW for the operator, a staff member, another merchant and a demoted merchant, plus a route-table assertion that no middleware answers ahead of the handler), **`SupportAccessGapReportTest.php`** (9 tests, including the premise that `audit_logs.store_id` is NULL on these rows and a read-only census over the command's own source); `tests/Unit/Support/SupportAccessConsentStringsAreTranslatedTest.php` (34 strings, every one with an Arabic entry; ar.json 5418 → 5446 and en.json 5453 → 5481, 0 keys lost, 0 values changed); `tests/Support/bin/mutate-j30-j31.py` (13 mutations, all caught); the real compositing contrast harness `tests/Support/bin/measure-lynomia-merchant-live.cjs --surfaces /support-access`, **APP_DEBUG off**, `.phpdebugbar` excluded by ancestor — 4 combinations (light/dark × en/ltr, ar/rtl), 0 premise failures, **0 contrast findings**, run twice (99 text nodes with grants present, 32 on the empty state); `config/support_access.php` read in this pass — `'enforce' => env('SUPPORT_ACCESS_ENFORCE', false)`
- **Gap:** **(a) Owner decision:** `J30`'s remaining three values (duration, scopes, approver count), and — separately — whether to switch enforcement on. The 2026-11-30 answer is *"measure first, then enforce"*: it authorises the measurement, not the enforcement, so `enforce` is deliberately still `false` and this row must not be read as blocked on engineering for it. **(b) Missing functionality:** enforcement is **OFF by default**, because `true` with an empty grant table would refuse **every** support login on first deploy. The merchant consent screen IS now built; what is still absent is the **operator-facing request and approval UI** — which is also why the merchant screen has no "request access" control, since `request()` admits the store's merchant but nothing would answer such a request. **(c) The migration is NOT applied to production** — two new additive tables, approved for development and isolated database testing only; applying them needs the owner's separate authorisation. **(d) The gap is now COUNTABLE, which it was not before:** in `false` mode every ungranted support login writes a `support_access_ungranted` row, and `php artisan support:access-gap` reads them — rows, distinct merchants, distinct operators, distinct stores, a per-door breakdown and the counterpart consent/use/refusal counts over the same window, with the enforcement mode printed beside them. **The figure still does not exist**, because it lives in the production database and this instrument has never been run against one; a run here describes the fixtures. **(e) Human acceptance:** absent — the consent screen has been measured, not accepted by a person.
- **Responsible:** owner (enforcement, the three remaining values, and the migration); Phase 06 (the operator request/approval UI)
- **Next action:** Run `php artisan support:access-gap --days 30` against the production database once this branch is deployed with `enforce = false`, and put that number to the owner with the remaining three values. Do **not** switch `enforce` to `true` without that decision: the enforcing path already runs in CI in both modes, so it is a config change and not an engineering one.

### `SUPPORT-005` — SUPPORT. Merchant support

**Status: PARTIALLY IMPLEMENTED**

- **Requirement (original wording / faithful reference):** «وصول طوارئ منفصل وبصلاحيات وموافقات أعلى.» — *Separate emergency access, with higher permissions and approvals*. **Per-id text is derivable** (the family's text count equals its id count); the id-to-bullet pairing is the register's ordered reading.
- **Source:** `docs/development/master-plan/DECISION-ID-REGISTER.md §2, the SUPPORT table, row 5; carried as GAP-176, GAP-197`
- **Owner decisions:** `J30`'s enforcement question is answered — **"Measure first, then enforce." (2026-11-30)** — and it changes nothing here: that answer authorises the merchant consent screen and the measurement, and **emergency access is the path that does not ask the merchant**, so neither applies to it. The approver count (**2**, a placeholder) and **who may approve** are both still open, and the second was deliberately not answered: there is no support-lead role in `roles` to name, and inventing one would be inventing an org chart.
- **Expected behaviour:** Emergency access is a **separate** path from ordinary support access, with higher permissions and higher approvals.
- **Actual behaviour:** **Built, and «منفصل» is enforced STRUCTURALLY rather than by policy.** Before this work the clause was absent entirely — there was no second path, so the emergency route *was* the ordinary route, which is exactly what the text forbids. The separation is a **disjoint predicate**: an emergency grant is authorised by N distinct approvals **instead of** merchant consent, with `UNIQUE (grant_id, approver_id)`, **the grantee's own approval never counts**, **one recorded decline is fatal** however many approvals sit beside it, and **a zero requirement refuses rather than self-approving**. The emergency duration ceiling is separate and shorter (`240` minutes against `1440`).
- **Implementation:** `app/Support/SupportAccess/SupportAccessGate.php`, `SupportAccessGrants.php`; `app/Models/SupportAccessApproval.php`; `config/support_access.php` (the `emergency` block)
- **Evidence:** `GAP-197` in `MASTER-PLAN-GAP-REGISTER.md`; `OWNER-DECISION-PACKAGE.md` §K `J30`; `docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`; `tests/Unit/Support/SupportAccessOwnerQuestionsTest.php` and the five `tests/Feature/Support/SupportAccess*` files — of which two are new (2026-11-30) and one carries the separation from the MERCHANT's side: `SupportAccessConsentScreenTest::test_an_emergency_grant_is_shown_without_a_consent_control` asserts the screen lists an emergency grant with **no consent control**, and that a POSTed consent against one records nothing even if the control is forged, so a consent surface cannot collapse the two paths; `::test_the_merchant_may_revoke_an_emergency_grant` asserts the other direction, because the emergency path skips asking the merchant and removing their ability to END it would leave them with no say at all
- **Gap:** **(a) Owner decision:** who may approve. Today the approver is `null`, meaning **any operator but the grantee** — **and there is no support-lead role in `roles` to name, so inventing one would be inventing an org chart.** The approver count of 2 is a placeholder; the *existence* of a bound is enforced, the number is the owner's. **(b) Missing functionality:** «بصلاحيات أعلى» (*higher permissions*) is the limb with the least behind it — the five scopes are derived from existing permission families and an emergency grant differs from an ordinary one by its **approval route and its shorter ceiling**, not by carrying a higher permission set; no elevated permission set exists to grant. **(c)** Enforcement off and the migration not applied to production — both as `SUPPORT-004`. **The "no UI" half has moved**: the merchant now has a surface on which an emergency grant against their store is VISIBLE and endable (built 2026-11-30 under `J30`), which is the part of this clause a merchant can act on. The **operator-facing approval UI is still absent** — `SupportAccessGrants::decide()` is callable and nothing calls it from a screen, so the N-approver rule is enforced in code and exercised only by tests. **(d) Human acceptance:** absent.
- **Responsible:** owner (the approver count, whether a support-lead role should exist, and whether «بصلاحيات أعلى» means an elevated permission set); Phase 06 (the operator approval UI)
- **Next action:** **The elevation question was taken to measurement on 2026-11-30 and ESCALATED rather than built** — `tests/Unit/Support/SupportAccessElevationCeilingTest.php`, and §7 of `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md`. Two measured facts close off both ways engineering could have invented an elevated set. **(1) There is nothing above `full`:** `SupportAccessScope::covers()` makes `full` satisfy every request and `coversImpersonation()` admits `full` alone, because `Impersonate::take()` signs the operator in **as** the merchant — so within a tenant `full` is the maximum of the lattice and a higher scope would have to authorise more than the merchant themselves can do, which is not a support capability. **(2) There is no role or permission to bind an elevation to:** the permission vocabulary holds exactly **two** support names, `Manage Support Ticket` and `Delete Support Ticket`, and both are **merchant-tenant** permissions on the merchant's own helpdesk; `emergency.approver_permission` ships `null` with its reason stated in the config file. So «أعلى» has three readings and this platform can express one — *higher than ORDINARY support access*, which emergency already is structurally (N distinct approvals **instead of** consent, a 240-minute ceiling against 1440, the grantee's own approval never counting, one decline fatal). *A larger slice of the merchant's data* is impossible. ***Platform-level capabilities an emergency responder holds and ordinary support does not* is an org chart and is the OWNER'S.** The cases are pinned so the day a capability above `full` or a platform support role appears, they redden and whoever added it has to decide whether it is this elevation. **Still to build: the operator approval screen** — `SupportAccessGrants::decide()` is callable and nothing calls it from a surface. `enforce` was not touched and stays `false`; `J30`'s measurement half already works (`support:access-gap`, read-only, driven by `SupportAccessGapReportTest`: 9 tests, 46 assertions) and **must never be pointed at production**.

---

## Missing source material

Recorded rather than invented. Each entry names what referenced the absent source.


### 01 Foundation — architecture, security, tenant isolation, permissions,

- The ORIGINAL Phase 01 owner directive itself. docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md §G is titled 'Phase-wide verification (the directive's §9)' and PHASE-01-CLOSURE-EXECUTION.md:293 says 'The requirement's authority is the directive of 2026-10-22' — but no directive document exists anywhere in docs/. A `find docs -iname '*directive*' -o -iname '*master*prompt*'` returns only docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md. So Phase 01 has no verbatim owner prompt on disk, unlike Phase 02; the acceptance criteria doc is the nearest first-party restatement, and §G's ten steps are a paraphrase of a §9 nobody can now read. Several closure statements ('the directive's point', 'the directive forbids two agents editing the same working file', 'Priority order is the directive's') cite a text that cannot be checked.
- A refreshed A–H acceptance assessment at the Phase 01 closure head. The ONLY full A–H matrix on disk is PHASE-01-FINAL-DECISION-REPORT.md §I, and it was written against a ledger of 105 tasks at 48 DONE / 17 READY. The final state is 109 tasks at 82 DONE / 4 PARTIAL / 21 BLOCKED / 2 BACKLOG. Criteria the matrix marks FAIL (B6, C5, D2, E1-partially, F7) were closed or advanced afterwards and the matrix was never re-run, so the only owner-facing statement of 'did Phase 01 meet its acceptance criteria' is materially stale in both directions. The 2026-10-24 CLOSEOUT re-states counts and prerequisites but does not re-assess A–H.
- Evidence that the §G phase-wide verification was ever run as one exercise. Searched: no tests matching *journey*, *EndToEnd* or *E2E* exist anywhere under tests/. G1 and G2 therefore have no implementation at all, and G3-G5 inherit that.
- A recorded owner acceptance of Phase 01. CLAUDE.md §4 says 'engineering complete (2026-10-24), NOT release-ready or accepted' and 14-PHASE-01-ACCEPTANCE-CRITERIA.md says 'Only the owner may approve closing the phase'. No owner acceptance document exists. Meanwhile main HEAD is 4e878b8d 'Merge Phase 2.5 Premium Merchant Experience into main' (2026-11-12), so Phase 01 work has been merged to main without that acceptance.
- A production-side record for any of the 13 (+1) environment observations in PHASE-01-CLOSURE-EXECUTION.md FINAL §2a. The only output committed anywhere is the LaraBug reading taken in a local container, which the closure itself says does not close the criterion.

### 02 Merchant Experience

- The Master Product Plan / Decision Register v1.0 (2026-10-14) — the master prompt §2 names it as the product authority and preserves decision IDs UX-001..UX-014, PRD-001, ORD-001/ORD-009, ARCH-001..ARCH-011, GOV/DATA decisions and exclusions EX-001..EX-012. No file in the repository contains that register: `grep -rl 'UX-014\\|EX-012' docs/` returns no v1.0 source document. The Phase 02 ledger cites those IDs in its Decisions column without a document that defines them, so every 'preserve decision ID X' obligation is traced to a label, not to text.
- docs/design-system/gallery.html and docs/design-system/ADMIN-LAYOUT-ARCHITECTURE.md are named as mandatory discovery inputs (master prompt §3). They were not opened in this pass — their existence was not verified here, so §3 discovery is reported from PHASE-02-REUSE-INVENTORY.md's own claim rather than from the sources.
- No pre-Phase-02 frontend performance measurement exists anywhere. The §6 obligation is a COMPARISON; the only artefact (evidence/performance-baseline/, measured 2026-11-01) is a post-hoc single run, so the 'before' side of the comparison has no source.
- Flutter rendering evidence: no screenshot of any Flutter screen exists in either repository. PHASE-02-WEB-FLUTTER-PARITY.md §6 states 'No screen of this app has been seen rendering, by me or by anything in this container.'

### 2.5 Premium Merchant Experience

- There is NO Phase 2.5 master execution prompt. Phase 02 has `docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md`, which CLAUDE.md calls 'the owner's master execution prompt, verbatim and not to be edited'. Phase 2.5 has no equivalent file. Every Phase 2.5 owner requirement I recovered exists only as a quotation inside an engineering-authored document (PHASE-2.5-DECISION-REGISTER.md D-39..D-42, ACCOUNT-HANDOFF.md §10, PHASE-2.5-DESIGN-PACKAGES.md, PHASE-2.5-OFFICIAL-CLOSURE.md §1 and §12, PHASE-2.5-BLOCKED-DISPOSITIONS.md:10-12).
- The owner's Phase 2.5 CLOSURE directive (c. 2026-11-10) is not stored anywhere. Only its section numbers survive, in PHASE-2.5-OFFICIAL-CLOSURE.md §1 ('§2 start from existing work; §3 preserve every repaired vulnerability; §4 integrate the Composer updates; §5 complete acceptance; §6 final gates; §7 finalise the PRs; §8 this document; §9 update the Phase 03 planning PR') and in PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md ('This answers §5 of the owner's closure directive'). The clause text for §2, §6 and §7 is nowhere quoted.
- The owner's FINAL-ACCEPTANCE directive of 2026-11-11 ('PHASE 2.5 FINAL ACCEPTANCE AND MERGE') is not stored verbatim. PHASE-2.5-OFFICIAL-CLOSURE.md §12 paraphrases its ten tasks in a table and quotes only two sentences (item 6, and the blocked-dispositions sentence). The four 'standing prohibitions' it re-stated are listed by label only.
- The owner's directive of 2026-11-12 that (a) accepted the 24 premium surfaces visually, (b) authorised merging PR #134 and PR #9, and (c) authorised Phase 03 execution is recorded NOWHERE as an owner decision. The Phase 2.5 decision register ends at D-42 (2026-11-04). The acceptance is asserted only in docs/development/PROJECT-STATE.md:40 and :56 and in docs/development/phase-3/PHASE-03-EXECUTION-PREP.md:16 — both engineering-authored, both later, and both contradicted by PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md of the same date, which states 'No design is marked approved, here or anywhere else.'
- There is NO Phase 2.5 coverage audit. Phase 02 has `PHASE-02-COVERAGE-AUDIT-2026-10-25.md`, which CLAUDE.md describes as the A-K requirement-to-row trace ('50 tracked, 23 partial, 31 missing'). Nothing in docs/development/phase-2.5/ traces the Phase 2.5 directives' clauses to matrix rows or ledger rows, so there is no in-repo instrument that would have detected a dropped Phase 2.5 requirement. This matrix had to be reconstructed from scratch.
- No `before/` captures exist for any of the original 24 PREMIUM VERIFIED surfaces, in any of the five backing evidence folders (measured and stated in PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §3.1). Only the later owner-correction round has them: 56 captures for 14 surfaces under evidence/owner-review-2026-11-12/before/.
- No record exists of the 225 REDESIGNED AND VERIFIED surfaces, or of any of the 75 Flutter surfaces, being presented to the owner for visual judgement. The visual acceptance package covers the 24 premium web surfaces only and says a Flutter pass 'is a separate request'.
- `docs/development/phase-2.5/evidence/web-closure-frag-2026-11-10/after/measurements.json` records 6 of the 29 surfaces that directory vouches for; the other 23 surfaces' findings were overwritten by filtered re-runs and are preserved nowhere (stated in PHASE-2.5-ENGINEERING-CLOSURE-REPORT.md §5).
- No evidence artefact closes D-42.2 (the ungated settings writer, and the required investigation-and-report of `WebhookController` and `PixelFieldsController`). I searched the ledger, the closure reports and the acceptance reports and found no measurement or report for it.

### 03 Storefront, Themes, Official Website and Documentation (M0–M7)

- THE PHASE 03 MASTER DIRECTIVE / OWNER BRIEF DOES NOT EXIST IN THE REPO. PHASE-03-FINAL-REPORT.md:7 says 'This is the single report the Phase 03 master directive asks for'; PHASE-03-M5-OFFICIAL-WEBSITE.md:10-13 quotes 'The owner's directive: "Build the official company/platform website using the existing WorkDo LandingPage foundation..."'; PHASE-03-M6-DOCUMENTATION-CENTRE.md:16 cites 'The owner's brief names it as the thing this is not'. There is no PHASE-03-MASTER-EXECUTION-PROMPT.md (Phase 02 has one at docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md). The verbatim original Phase 03 requirements therefore cannot be fully recovered; this matrix is built from PHASE-03-EXECUTION-PREP.md (workstreams 03-A..03-E, milestones, acceptance criteria) plus the two directive fragments quoted inside M5/M6 and the scope line in CLAUDE.md §4.
- THE OWNER-APPROVED SIX-PHASE MASTER PRODUCT PLAN / DECISION REGISTER v1.0 (2026-10-14) IS NOT IN THE REPO. CLAUDE.md §2 and §4 cite it as the scope authority and paraphrase Phase 03 as 'themes, visual editor, shopper experience, checkout UX, SEO, plus a separately scoped Official Website and a bilingual Documentation Center'. grep for 'Master Product Plan' / 'Decision Register' matches only documents citing it, never the plan itself. Three of its named scope items (shopper experience, checkout UX, SEO) have no counterpart in PHASE-03-EXECUTION-PREP.md's workstreams.
- NO PHASE 03 COVERAGE AUDIT. Phase 02 has docs/development/phase-2/PHASE-02-COVERAGE-AUDIT-2026-10-25.md tracing each master-prompt requirement to a ledger row. Phase 03 has no equivalent, so nothing in the repo ever traced the directive requirement-by-requirement.
- NO PHASE 03 DECISION REGISTER. Phases 02 and 2.5 each have one (PHASE-02-DECISION-REGISTER.md, PHASE-2.5-DECISION-REGISTER.md). Phase 03 has none, so owner decisions during Phase 03 are recorded only inline in milestone documents (the only clearly-recorded one is the M4 authorization decision of 2026-11-15).
- NO PHASE 03 TASK LEDGER and no owner-facing acceptance report (Phase 02 has PHASE-02-TASK-LEDGER.md and PHASE-02-ACCEPTANCE-REPORT-AR.md; Phase 2.5 has PHASE-2.5-COVERAGE-MATRIX.md and PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md).

### 05 Marketing & Analytics AND 06 SaaS & Premium Super Admin

- The owner-approved Store Syria Master Product Plan / Decision Register v1.0 (2026-10-14). It has NEVER existed in this repository. It is cited as external authority by seven files; docs/development/MASTER-PLAN-SOURCE-VERIFICATION.md records the full search. Only the six-phase structure survives, quoted verbatim in docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md:85-92.
- The wording of every decision ID the owner required be preserved: UX-001–UX-014, PRD-001, ORD-001, ORD-009, ARCH-001–ARCH-011, the GOV and DATA families (size unknown), and especially the exclusions EX-001–EX-012. Named in PHASE-02-MASTER-EXECUTION-PROMPT.md:100-107 and defined nowhere. The exclusions matter most: without them nobody can distinguish 'never in scope' from 'silently dropped', which is exactly the failure this audit exists to catch.
- ANY Phase 06 source document. docs/development/phase-6/ does not exist on disk and no path matching phase-6 or PHASE-06 has ever been added in git history. Every Phase 06 requirement in this matrix is DERIVED from one sentence in CLAUDE.md §4 and one table row in docs/development/PROJECT-STATE.md:44. (Minor correction to MASTER-PLAN-SOURCE-VERIFICATION.md §1, which calls it an 'empty directory': it is absent entirely.)
- An owner-authored Phase 05 requirements document. docs/development/phase-5/ holds three engineering-authored files (execution plan, metric definitions, reporting-surface inventory). They quote six owner instructions verbatim and those are the highest-authority Phase 05 wording that survives, but the phase's requirement set itself is reconstructed from the plan's §5 prose scope statement, CLAUDE.md §4 and PROJECT-STATE.md §2.
- A recorded owner decision on P4-F128 (settlement vs entitlement, reconciliation) and P4-F046 (webhook.site egress, Benefit capture verification). docs/finance/P4-FINANCIAL-POLICY-DECISION-PACKAGE.md still reads 'Status: AWAITING DECISION' at its head, yet five of its seven items have been implemented — so the decisions for F124, F126, F127, F032 and F145 were taken somewhere this repository does not record.
- A record of the owner review of P4-F134 and P4-F135 that the owner's own instruction requires before coupon-redemption records may be used as authoritative data.
- Issue #137 and Issue #120 themselves. Both are referenced by number in PROJECT-STATE.md; I read the repository's description of them, not the issues.
- An owner approval of docs/development/phase-2.5/PHASE-2.5-BLOCKED-DISPOSITIONS.md. The dispositions schedule three BLOCKED rows into Phases 04 and 06; I found owner acceptance recorded for the 24 Premium visual surfaces but not for these dispositions.

### 04 Commerce (P4-0 .. P4-9)

- THE PHASE 04 OWNER DIRECTIVE DOES NOT EXIST IN THE REPOSITORY. PHASE-04-EXECUTION-PLAN.md cites it twice as authority ('Journey C in the directive', line 64; 'The directive requires the distinction', line 128) and PHASE-04-FINDINGS-REGISTER.md:566 cites 'the Phase 04 directive' for the escalate-to-owner set. `git log --all --diff-filter=A -- docs/development/phase-4/*` shows only three files ever added there (plan, register, final report). The directive is the ONLY source for the six end-to-end journeys and for the fixture-vs-product-defect rule.
- DEFINITIONS OF COMMERCE END-TO-END JOURNEYS A, B, D, E and F. Only 'Journey C' is identifiable (concurrent-checkout overselling, from PHASE-04-EXECUTION-PLAN.md:64). A repo-wide grep for 'Journey [A-F]' returns exactly one hit — that same line. The journey list cannot be reconstructed and must not be invented.
- Store Syria Master Product Plan / Decision Register v1.0 (2026-10-14) — never committed; recorded as such in docs/development/MASTER-PLAN-SOURCE-VERIFICATION.md. The Phase 04 scope wording ('products, multi-warehouse stock, pricing, fulfilment, COD, returns, channels') survives only as the CLAUDE.md §4 DERIVED summary.
- EXCLUSIONS EX-001 .. EX-012 from the Decision Register. Named in docs/development/phase-2/PHASE-02-MASTER-EXECUTION-PROMPT.md:100-107 and defined nowhere. Without them, 'multi-warehouse stock' and 'channels' cannot be told apart from 'deliberately excluded' — exactly the distinction this audit exists to make.
- Owner-authored Phase 04 acceptance criteria. The acceptance clauses in PHASE-04-EXECUTION-PLAN.md §6 were written by engineering during the phase, not by the owner.
- The P4-5 gateway census artefact the plan's own acceptance demands ('the ~30 gateway controllers as a table'). No such table exists in docs/ or tests/ — the nearest artefact is the Phase 01 docs/security/P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md.