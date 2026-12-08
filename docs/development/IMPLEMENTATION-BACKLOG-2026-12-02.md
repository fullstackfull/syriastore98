# Implementation backlog — every phase, both repositories (2026-12-02)

**What this document is.** A reconciliation of the registers that already exist against each other
and against the tree, producing a **dispatchable** list. It is not an audit, not a discovery cycle
and not a governance investigation: no new investigation was opened, no suite was run beyond the
governance ratchets and one focused `--filter`, and every requirement figure below is **quoted from
the file that owns it** rather than recomputed.

**Produced on** branch `claude/w8-backlog`, worktree `/home/user/wt/l3-ana`, at integration tip
`79c331138`.

**How to read a row before you dispatch it.** `PROJECT-STATE.md`'s own rule applies and it is the
rule that has cost the most time this week: **never build a brief from a row's `Gap` or `Next
action` bullet alone.** Whichever field a maintenance pass happened to open is the one that got
revised, and the field most worth distrusting is the one carrying the most **content**. Every row in
**bucket 2** below was therefore read to its end, not triaged on a field.

---

## 0. The figures, and which copy is authoritative

**Do not restate any figure in this section a second time.** Each is asserted against its source by
a named test, and `CLAUDE.md` records what happens to a derived figure that nothing checks — eleven
stale docblocks, per-phase figures wrong by 22 requirements, suite counts drifting three times in a
day. Where a figure is quoted here it is because this document is the consumer; it is not a new
home for it.

| what | where it lives | what asserts it |
|---|---|---|
| requirement statuses and per-phase split | `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` §Totals | `MasterPlanTraceabilityCountsTest` (12 cases) |
| gap register row count and two shapes | `MASTER-PLAN-GAP-REGISTER.md` | `GapRegisterConsistencyTest` (5 cases) |
| declared / decided / open decisions | `OWNER-DECISION-BRIEF-2026-12-01.md` §1 | `OwnerDecisionBriefQuotesMeasuredFiguresTest` (3 cases) |
| gap-vs-matrix agreement | both | `GapRegisterAndTraceabilityAgreeTest` (3 cases) |

**All 23 ratchet cases were executed for this document and passed** (136 assertions), and the full
`tests/Unit/Governance/` suite passes after the corrections in §5 — **141 passed, 1,632
assertions**. So the registers are internally consistent *as of this commit*; what was wrong was
four **unasserted second copies**, listed in §5.

**Counts verified independently, because the brief asked:**

- Gap register: **551 rows** — **185** status-schema (`| gap | requirement | phase | status | … |`)
  plus **366** measured-schema (`| gap | decision id(s) | phase | measured | … |`). Counted by
  schema, matching the register's own header exactly.
- Owner decision package: **174 declared**, **22 provably decided**, **152 genuinely open**;
  sections run **A through AH**. All three confirmed.
- Decision ID register: **181 ids**, **12 `EX-*` exclusions**, **3 texts still missing** (1 from
  `GOV-001`…`GOV-014`, 2 from the 11-id `ARCH` range). **The three missing texts must not be
  invented** and nothing below depends on them.

---

## A. Per phase — requirements, and the four states

Figures are the per-phase table in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, quoted. `CLAUDE.md`
§4 agrees with it for Phases 03, 04 and 05/06 — those three pairs are the ones
`MasterPlanTraceabilityCountsTest::test_the_instruction_file_quotes_the_per_phase_figures` asserts,
and they are current. **Phases 01, 02 and 2.5 carry no asserted figure in `CLAUDE.md`**, which is
exactly where its one stale State label was found (§5, correction 3).

`CLAUDE.md` §4.1 forbids one label, so each phase carries four separate states.

### Phase 01 Foundation — 70 recovered, 23 verified complete, 47 not

| state | reading |
|---|---|
| engineering complete | **yes** (2026-10-24), and it is the oldest of the four claims |
| original requirement coverage | **NO — 47 of 70 open**, the worst ratio of any phase |
| human acceptance | **NOT GIVEN** — `P01-G9`, `P01-G10`, `P01-RP-6` all wait on a person |
| production readiness | **NO** — 13 release prerequisites are environment observations nobody has made, and incident **#120** is a live exposure |

Open, by what holds them: **9 EXTERNALLY BLOCKED** · **7 OWNER DECISION REQUIRED** · 22 partial ·
4 verification-incomplete · 1 not implemented. Named: `P01-A1`, `P01-A3`, `P01-B1`, `P01-B2`,
`P01-B6`, `P01-C1`, `P01-C2`, `P01-D2`, `P01-D4`, `P01-D5`, `P01-E1`, `P01-F7`, `P01-G2`…`P01-G6`,
`P01-G8`, `P01-G9`, `P01-G10`, `P01-LEDGER-{MIG-02,MIG-04,ORD-09,PLT-02,SEC-26,SEC-32}`,
`P01-LEDGER-OWN-{01,02,03,05,06,07,08,09,11}`, `P01-RP-0`…`P01-RP-7`.

**Phase 01 is the phase where almost nothing left is engineering's.** Of its 43 open rows, the
count whose own `Next action` names neither an owner nor an environment is **two**, and both of
those turn out to need production access on reading.

### Phase 02 Merchant Experience — 114 recovered, 100 verified complete, 14 not

| state | reading |
|---|---|
| engineering complete | **no** — 14 requirements open, 12 of them PARTIALLY IMPLEMENTED |
| original requirement coverage | **NO.** `PHASE-02-COVERAGE-AUDIT-2026-10-25.md`: **50 tracked / 23 partial / 31 missing**; all 31 became ledger rows in the same change, so `untracked` is now **0** — tracked is not done |
| human acceptance | **NOT GIVEN** |
| production readiness | **NO** — not authorised to merge or release |

Named open: `P02-B4`, `P02-D9`, `P02-G5`, `P02-I2`, `P02-I4`, `P02-I5`, `P02-K8`, `P02-K15`,
`P02-K17`, `P02-XC-01`, `P02-XC-02`, `P02-XC-05`, `P02-XC-07`.

**`P02-XC-07` is the row that matters for scope preservation**, and it is not a defect — it is the
instruction not to lose the others: *"carry the un-deferred partials (D9/I2, I4/I5, G5, K8-G8/G9,
K13-G4, K17 stages 2–3) into the Phase 2.5 register explicitly, so closing Phase 02 does not retire
them."* Closing Phase 02 without doing that **is** the silent scope reduction §4.1 forbids.

### Phase 02.5 Premium Merchant Experience — 52 recovered, 33 verified complete, 19 not

| state | reading |
|---|---|
| engineering complete | **no** — 19 open, but 33 verified: this phase is well under way |
| original requirement coverage | **NO — 19 of 52 open**, 7 of them OWNER-APPROVED DEFERRED and 2 ACCEPTED OUT OF SCOPE, so **10 are live** |
| human acceptance | **NOT GIVEN, and it is the phase's dominant blocker** — `P2.5-H-03`, `P2.5-H-04`, `P2.5-F-02`, `P2.5-C-03`, `P2.5-E-07` are each one person looking at something |
| production readiness | **NO**, and it **must not be merged into Phase 02** — that scope rule stands |

Named live-open: `P2.5-A-04`, `P2.5-B-02`, `P2.5-C-03`, `P2.5-E-07`, `P2.5-F-02`, `P2.5-F-03`,
`P2.5-G-03`, `P2.5-H-03`, `P2.5-H-04`, `P2.5-I-02`.

**`CLAUDE.md` §4 called this phase "not started" until this document corrected it** — see §5.

### Phase 03 Storefront — 38 recovered, 22 verified complete, 16 not

| state | reading |
|---|---|
| engineering complete | **no** — 16 open, 15 partial + 1 verification-incomplete |
| original requirement coverage | **NO — 16 of 38 open** |
| human acceptance | **NOT GIVEN** — `P03-A-02` (storefront captures), `P03-D-07` (a commissioned human a11y review) |
| production readiness | **NO** |

Named: `P03-A-02`, `P03-A-03`, `P03-A-04`, `P03-B-06`, `P03-C-01`, `P03-C-02`, `P03-C-03`,
`P03-C-05`, `P03-D-03`, `P03-D-04`, `P03-D-07`, `P03-E-02`, `P03-M0-01`, `P03-MP-01`, `CUST-003`,
`CUST-005`.

**Phase 03's residual is overwhelmingly owner CONTENT, not engineering** — published contact
details and approved legal text (`P03-C-03`), marketing copy (`P03-C-05`), a named documentation
owner and release process (`P03-D-04`), a ratification of three decisions (`P03-M0-01`/`J75`).

### Phase 04 Commerce — 48 recovered, 22 verified complete, 26 not

| state | reading |
|---|---|
| engineering complete | **no** — 26 open, including **3 NOT IMPLEMENTED** |
| original requirement coverage | **NO — 26 of 48 open** |
| human acceptance | **NOT GIVEN** — `P04-P9-02`'s security checklist |
| production readiness | **NO** — and `ORD-008`'s migration is authorised for dev/test only; **production execution is NOT authorised** |

Named: `P04-CH-01`, `P04-COD-01`, `P04-FIN-04`, `P04-FL-02`, `P04-GOV-01`, `P04-P1-05`,
`P04-P2-02`, `P04-P2-03`, `P04-P4-02`, `P04-P4-03`, `P04-P5-02`, `P04-P5-04`, `P04-P6-04`,
`P04-P6-05`, `P04-P7-01`, `P04-P8-02`, `P04-P8-03`, `P04-P9-01`, `P04-P9-02`, `INV-006`, `PRD-002`,
`PRD-005`, `ORD-008`.

**Phase 04 is where the money decisions have accumulated.** Five of its open rows say in terms that
engineering may take nothing: `P04-P2-02`, `P04-P4-03`, `P04-P6-04`, `P04-P8-02`, `P04-P5-02`.

### Phases 05 + 06 Marketing & Analytics / SaaS & Super Admin — 64 recovered, 6 verified complete, 58 not

| state | reading |
|---|---|
| engineering complete | **no**, and by a wide margin — 58 open, **4 NOT IMPLEMENTED**, 12 verification-incomplete |
| original requirement coverage | **NO — 58 of 64 open**, the largest single block of open scope in the project |
| human acceptance | **NOT GIVEN** — `P05-16`, `P05-19`, `P06-06`, `SAAS-007`, `ADM-002` |
| production readiness | **NO** |

Named: `P05-01`…`P05-23` less the verified, `P05-MKT-ANA`, `P05-GATE-01`, `P06-01`…`P06-07`,
`ADM-001`, `ADM-002`, `SAAS-001`, `SAAS-002`, `SAAS-005`, `SAAS-007`, `KYC-001`…`KYC-003`,
`OPS-001`…`OPS-003`, `CTRL-001`…`CTRL-004`, `MARKET-001`, `MARKET-002`, `MARKET-004`, `MARKET-005`,
`SUPPORT-001`…`SUPPORT-005`.

**The 58 overstate what is undone, and the register says so per row.** Many of these rows are
`IMPLEMENTED - VERIFICATION INCOMPLETE` whose `Next action` opens with `DONE` or `DISCHARGED` — see
bucket 4. The honest reading is not "58 requirements unbuilt" but "58 requirements not VERIFIED
COMPLETE, of which a named subset is built and merely unrecorded".

---

## B. The open backlog in four buckets

160 open requirement rows (the 386 less `VERIFIED COMPLETE`, `OWNER-APPROVED DEFERRED` and
`ACCEPTED OUT OF SCOPE`). Every row is placed. Nothing is dropped; §C.4 carries what could not be
classified.

**Method, stated because it changes the answer.** The first pass keyed on the `Responsible` field
and produced **47** engineering-actionable candidates, cross-checking `PROJECT-STATE.md`'s own
measurement of 45. **That pass was wrong, and wrong in the dangerous direction.** Reading the rows
showed `Responsible: Phase 04 engineering` on rows whose own `Next action` says *"Nothing
engineering may take"* (`P04-P4-03`) and *"Owner, not engineering"* (`P04-P8-02`) — `P04-P8-02`'s
`Responsible` field even carries its own correction note saying so. The classification below
therefore rests on each row **read to its end**, with **ENGINEERING as the default bucket** (the
safe-set inversion), so a row whose blocker is spelled in a way nobody anticipated lands in the
bucket that gets *worked* rather than the one that gets *excused*.

### Bucket 1 — Decision-blocked: cannot be implemented until the owner answers a named decision

**54 open rows name at least one decision id in their own `Next action`.** The mapping, row → the
decision(s) that unblock it:

| row | decision |
|---|---|
| `P01-C2`, `P01-G4` | `C1` (the derivation seam + warn-only reconciliation → refusal) |
| `P01-D2` | `D-29`, `J110` |
| `P01-D5`, `P01-LEDGER-MIG-02`, `P01-LEDGER-SEC-32`, `P01-RP-2` | `D-15` (the migration prerequisites) |
| `P01-F7` | `J42` (alerting: thresholds, recipients, response targets) |
| `P01-G3`, `P01-G5` | `G2`/`A3`/`E4` — chained on `P01-G2`'s provider sandbox |
| `P01-LEDGER-OWN-02` | `D-10` |
| `P02-I5`, `P02-XC-07` | `I2`/`I4` (one coverage decision) |
| `P2.5-A-04` | `D-43` (the integration/acceptance decision text) |
| `P2.5-E-07` | `D-42` + the `GAP-218` audience question |
| `P03-A-03` | `J52` (stylique's 2.64:1 brand colour — **already put; do not re-put it**) |
| `P03-E-02` | `J15`, `J160` |
| `P03-M0-01` | `J75` (ratify three decisions; `D-44`…`D-46` reserved, **must not be minted**) |
| `CUST-003` | `J36`, `J38` |
| `CUST-005` | `J19` (must a product review require a purchase) |
| `P04-P1-05` | `J74` (overselling — answered; the row's residual is `INV-004`'s unbuilt half) |
| `P04-P4-02`, `P04-P4-03` | `H4` (what may a DELIVERED order become), `J170` |
| `P04-P8-02` | **`S21.4` — the double tax application.** A 2×100.00 basket with 25.00 carriage and one 10% band is charged **267.00 against a correct 245.00**. Changing it alters what every taxed order is charged |
| `P04-P8-03` | `I13` |
| `P04-P2-02` | held entirely by `P04-P2-03` (`P4-F118`, `P4-F120`) |
| `P04-COD-01` | one decision covering both halves: create `cod_collection_events` and build the collection surface, or state that COD settlement stays unavailable |
| `P04-P9-01` | the five remaining journey names (A, B, D, E, F) |
| `P04-P6-05` | whether gateway refunds are in scope at all |
| `INV-006` | the pre-order ↔ `stock_order_status` wiring question |
| `PRD-002` | what the business types are (**inventing a taxonomy would be inventing product**) |
| `PRD-005` | the flexible-bundle and pricing definitions |
| `ORD-008` | the Zid question |
| `P05-01` | `D-N43` |
| `P05-03` | `D-N35`, `D-N36`, `J48`, `J81` |
| `P05-04` | `D-N35`, `J24` |
| `P05-06` | `D-N21`, `D-N22`, `D-N32`, `J131` |
| `P05-07`, `P05-13`, `P05-14` | `D-N32` (+ `D-N33` for `P05-13`, which is additionally schema-blocked) |
| `P05-09`, `P05-20` | `D-N37` (which surface is the supported campaign-management surface) |
| `P05-15` | `D-N38` |
| `P05-16`, `P06-06` | `D-25` |
| `P05-21` | `D-N39` |
| `P05-23`, `P05-GATE-01` | `D-N40` |
| `P06-02`, `SAAS-002` | `J27` (answered — 14 days), `J28`, `J29` |
| `P06-04` | `J72` |
| `P06-07` | financial configuration — reserved by the standing escalation rules |
| `ADM-001` | `J35`, `J48` |
| `SAAS-001` | `H1` (answered), `J29` |
| `SAAS-007` | `J24` |
| `KYC-001` | `J31` — **naming one document kind switches the feature on**, so it is an owner action |
| `KYC-002` | `J83`, `J85` (a cadence, one line) |
| `OPS-001` | `J82` |
| `OPS-003` | what each severity level obliges |
| `CTRL-001` | `J47` |
| `CTRL-003` | `J44` |
| `MARKET-001` | `J33` (not actionable by the plan's own words) |
| `MARKET-002` | `J34`, plus authorisation to patch 38 vendored seeder sites at source |
| `SUPPORT-001` | three new tables + a `ticket_id` unique index, as one migration question |
| `SUPPORT-005` | `J30` |
| `P03-B-06`, `P03-C-01`, `P03-C-03`, `P03-C-05`, `P03-D-04`, `P03-MP-01` | owner content or a scope ruling, named per row in §A |
| `P02-D9`, `P02-G5`, `P02-I2`, `P02-I4`, `P02-K8`, `P02-K17` | owner decisions named per row; `P02-K17` additionally needs a production `tokens:inventory` run |
| `P01-A1`, `P01-B1`, `P01-B2`, `P01-B6`, `P01-E1`, `P01-G6`, `P01-LEDGER-ORD-09`, `P01-RP-0`, `P01-RP-5`, `P01-RP-6`, `P01-LEDGER-OWN-{05,08,09}` | owner decision or owner-supplied business facts, named per row |
| `P2.5-C-03`, `P2.5-F-02`, `P2.5-H-03`, `P2.5-H-04`, `P03-A-02`, `P03-A-04`, `P05-19` | **human acceptance** — a person must look; no measurement substitutes |
| Flutter `G5` | a design decision **across two products**: add four tone tokens to the design system, or collapse the app's nine hues to five (a visible change to a shipped app) |
| Flutter `G6` | the owner's `F58` decision — *"grouping a create screen whose create cannot succeed would be polish over a broken path"* |
| Flutter Syncfusion licence | `syncfusion_flutter_charts` with no `registerLicense` call. **Blocks release of the statistics screen, not engineering** |

**The single most valuable thing in this bucket** is `S21.4` (`P04-P8-02`): it is a live
mis-charge on every taxed order, measured, and it is one ruling.

### Bucket 2 — Independently implementable now (THE DISPATCH BUCKET)

**Eleven items — ten matrix rows plus one Flutter parity-ledger row (`G4`, #4).** No decision
needed, no dependency on another open row. Ordered by value: money-path and tenant-isolation
correctness first, then merchant-facing functional gaps, then UI polish and evidence. Every entry
was read to the end of its row.

**`P04-CH-01` (#11) is also in bucket 4**, because two of its five obligations are already built and
unrecorded. Dispatch it on **obligation 4 only**; obligations 1 and 2 are the owner's.

#### Tenant isolation and security

| # | row | work, in one line | files / methods | size |
|---|---|---|---|---|
| 1 | `P05-09` residual | **Finish the authenticated-route inventory of the three vendored marketing modules.** The delivered manifest classifies only ANONYMOUS module routes; **62 of Marketing's 76 routes were left unread by design**, and a 2026-11-22 adversarial review already found tenancy and authorization defects in Campaigns and Marketing (two on the security queue as `P1-SEC-69`/`P1-SEC-76`, the rest deliberately undescribed until fixed). Also measured and unfixed: **none of BoostSales' 11 routes carries the plan check, and 45 of Campaigns' 81 sit outside its gated group** | reads `packages/workdo/{Campaigns,Marketing,BoostSales}` routes — **do not edit vendored code**; guards go host-side, as the row's own existing fixes did. Reuse the route-manifest tooling the anonymous pass used | **large** |
| 2 | ~~`PRD-005` fixed half~~ **WITHDRAWN 2026-12-05 — DO NOT DISPATCH** | It read *"The unscoped historical READ still renders bundle rows written before the guard"*. **The row refutes it in terms**, and did so the day after this document was written: *"the unscoped READ is CLOSED on both of its surfaces (2026-12-02 storefront, 2026-12-03 merchant list) — what remains is the DATA, not a renderer."* Both containments exist and are named in the row's Evidence — `App\View\Composers\BundleProductStorefrontScope` and `App\DataTables\TenantScopedBundleProductData`, with `BundleProductMerchantListReadTest` (13/136), `BundleProductStorefrontReadTest` (14/87), `BundleProductMemberIdsTest` (11/45) and `BundleProductRawSinksTest` (7/21), nine mutants planned and nine killed. **What remains is stripping the foreign member and parent ids written BEFORE the guard existed, which is a data migration over live rows and is the owner's** — so this entry was not merely stale, it pointed the dispatch bucket at an owner-reserved data operation. This is the hazard §B's own method paragraph warns about, landing in §B: a bullet written from a row's state on one day, in a document that then outlives it. | — | — |

#### Merchant-facing functional gaps

| # | row | work, in one line | files / methods | size |
|---|---|---|---|---|
| 3 | `P05-08` Flutter half | **Carry the `collected` / `retained` money labelling into the admin app.** The definition and all five web surfaces are DISCHARGED; the Flutter change is *specified verbatim* in the row and was explicitly "handed over, not built here". **The `Total Spend` / `total_spend` repointing is bucket 1** — it would change which customers a live saved segment returns and change a key the shipped app reads | `StoreSyria_app98`; web side already pinned by `CustomerMoneySurfacesTest` and `CustomerMoneyFigureCensusTest` | **small–medium** |
| 4 | Flutter `G4` breadth | **Accessibility semantics sweep across the remaining screens.** Re-measured for this document: the gap row's `0 across 198 files` is now **60 across 203**, and **all three controls the row names are already covered** — so dispatch must be on the breadth, not the exemplars. The 60 sites sit in ~20 of 203 files | `StoreSyria_app98` `lib/`; density today in `add_new_product_screen.dart` (10) and `new_coupon_bottomsheet.dart` (7) | **large** |
| 5 | `P04-P7-01` | **Write one disposition per declared-`UNGATED` verdict.** The row is explicit that this is *"a reading of the censuses' own rows and not new engineering"* and that the behavioural censuses, the "every" clause and the population census **must not be re-derived** — all three exist and were verified by execution on 2026-12-01 | the Phase 04 permission censuses named in the row | **medium** |

#### Evidence, harnesses and dispositions

| # | row | work, in one line | files / methods | size |
|---|---|---|---|---|
| 6 | `P02-XC-01` | **Run the frontend performance comparison — its named obstacle is cleared.** The row says the run must be on node `v22.23.5` because the comparison refuses a version difference. **Measured in this container: `node --version` is exactly `v22.23.5`.** **CORRECTED 2026-12-03 — THE NODE HALF IS RIGHT AND *"runnable now"* IS NOT: the harness is not a static measurement.** It logs a merchant in at `/login`, navigates six admin routes four times each, and shells out to `set-preview-state.php`, which `require`s `vendor/autoload.php` and boots the console kernel — so it needs the documented preview instance (`seed-p2dev.php`, `enable-p2dev-modules.php`, `php artisan serve` on 8899) and therefore an installed dependency tree. Measured on `claude/w9-l5-evid`: **no `vendor/` and no `database/p2dev.sqlite`**, so the run was attempted and blocked. **Check `vendor/autoload.php` and a reachable preview instance before dispatching this row as Node-only**; full account in `P02-XC-01`'s 2026-12-03 bullets | `docs/development/phase-2/tools/measure-performance-baseline.cjs`, then `compare-performance-baselines.cjs` against the committed `docs/development/phase-2/evidence/performance-baseline/baseline.json`; regenerate `COMPARISON.md`. Prefer a quiet machine — `loadPerCpu` is disclosed | **small** |
| 7 | `P2.5-I-02` | **Take route 2 — Android emulator in CI.** The row states it *"needs no owner decision"* and costs nothing; route 3 (real devices) is the owner-dependent one. This is also the lever that unblocks the Flutter RTL visual pass (`G1`'s larger half) and `P02-K15` | `StoreSyria_app98` `.github/workflows/ci.yml` (`FLUTTER_VERSION: 3.47.7`) | **medium** |
| 8 | `P2.5-G-03` | **Record the disposition the row's engineering already earned.** *"None for the measurement, and none available for the 85"* — 9 of 94 evidence directories satisfy the requirement and the other 85 **cannot** be fixed because the renders they vouch for no longer exist. Engineering recommends *satisfied going forward, with an enumerated historical exemption*; the row says the disposition is the phase's | the Phase 2.5 evidence register; the ratchet already exists | **small** |
| 9 | `P2.5-F-03` | **Choose among three named options for the one decorative emoji.** *"ENGINEERING IS FINISHED; what remains is the disposition, which is the phase's."* (a) record it as an accepted exception — now safe, because the three conditions are test-enforced rather than asserted; (b) drop the flag, a one-line change; (c) vendor ~250 local SVGs for an `aria-hidden` picture | the flag rendering site; conditions already pinned by test | **small** |
| 10 | `P03-C-02` | ~~**Decide and implement the platform front door.**~~ **TAKEN 2026-12-03. Branch B is implemented** — the landing page now links to the official site, its features and pricing pages and the documentation centre, pushed host-side into the stack the vendored layout renders. **Branch A — should `/` *serve* the official site — stays the owner's**, as the one switch `platform_front_door` already is: flipping its default would replace every installation's configured front page with no operator action. Decision and both branches recorded in `PHASE-03-C-FAMILY-DISPOSITIONS.md` §2.4; `P03-D-01`'s one bounded gap closed with it | the `/` route and the LandingPage content path | **medium** |
| 11 | `P04-CH-01` obligation 4 | **THIS ROW'S PREMISE WAS ONE DAY STALE AND THE CORRECTION IS THE POINT.** It reads *"obligation 4 is the phase's to scope"* and unbuilt; the owner **refused the scope reduction on 2026-12-02** and **all five obligations were built that day**, obligation 4 as `ExternalOrderImport` + `channel_order_imports`. **Nothing was rebuilt.** Re-verified 2026-12-03 and **one real defect found and fixed**: `claim()`'s `catch (QueryException)` was unconditional, so any database error answered *already imported* with no row written — a **silently dropped external order**, since this class is the gate a second importer uses. Now reachable only through a row it has seen. See `P04-CH-01`'s 2026-12-03 entry | per `DECISION-ID-REGISTER.md` §04-G | **large** |

**Two warnings that apply to this whole bucket.** (1) `CLAUDE.md` §3: one `php artisan test`
process per worktree, and a `git merge` into a worktree while a suite runs there corrupts the
measurement just as badly. (2) CI does **not** run on `claude/*` branches — `ci.yml` triggers on
`pull_request` and pushes to `[main, master]` only — so anything that must hold on every push
belongs in the **Unit** suite, not in `ci.yml`.

### Bucket 3 — Environment- or authorisation-blocked

**Checked against `CLAUDE.md` §3's warning before any row was placed here.** That paragraph records
the "needs a real MySQL" premise being wrong in **both** directions, all 21 such rows re-measured
with **not one** engine-blocked, and the premise hiding two live defects and four dead instruments.
So the premise was re-measured in **this** container rather than inherited:

> `which mysqld mariadbd mysql mysqladmin` → nothing · `/usr/sbin/mysqld`, `/usr/sbin/mariadbd` →
> absent · `/var/lib/mysql`, `/etc/mysql` → absent. **No engine here**, matching `CLAUDE.md` §3's
> December measurement. **But `node` IS here at `v22.23.5`** (bucket 2 #6), and `CLAUDE.md` records
> Playwright and the pinned Flutter 3.47.7 as both available.

**The honest consequence, and it cuts against putting rows here.** `P05-17` records being *largely
closed* on 2026-12-01 in a container that **did** have MariaDB 10.11.14 — and its own dated block
says both halves of its earlier "environment-blocked" classification were **wrong**: the engine was
installed and merely stopped, and *"captured" named the wrong instrument* because all three chart
routes return `application/json` carrying a rendered `html` string, so a page capture would have
photographed JSON. **So a MySQL-shaped row is container-dependent, not project-blocked**, and
belongs here only for as long as the container lacks an engine.

| row | what blocks it |
|---|---|
| `P01-G9` | **human acceptance** — re-run the roster on whatever commit is offered for Phase 01 acceptance. A third run exists (`MYSQL-ROSTER-2026-12-01.md`, `failed: 0 skipped: 0`) and the disposition is deliberately unchanged |
| `P01-G10` | acceptance-commit dependent, by construction |
| `P01-RP-0` / incident **#120** | **owner authorisation**, in a named 10-step order, plus the **APP_KEY rotation** (`GAP-030`/`GAP-050`) |
| `P04-FIN-04`, `D-N40` (`P05-23`, `P05-GATE-01`) | a **restored production copy**, which incident #120 forbids bringing here. The row re-confirms this is a **DATA** blocker, **not an engine one**, and says so explicitly so a reader scanning for "needs a real MySQL" does not mis-file it |
| `P05-17` | a **browser capture**, memory-bound (15 GB across eight lanes); this project has already had browser runs and a whole MySQL roster OOM-killed. Schedule it with the worktree to itself. **In this container it is additionally engine-blocked** — the fragment harness needs MySQL |
| `P05-03` / `GAP-151` | an **owner decision on a CI MySQL service** |
| `P01-G2`, `P01-G3`, `P01-G5`, `P01-RP-3`, `P01-D4`, `P04-P5-02` | **one provider sandbox credential per gateway.** `P04-P5-02`: *"Nothing engineering may take without credentials"* |
| `P01-LEDGER-{PLT-02,OWN-01,OWN-03,OWN-07,OWN-11}`, `P01-RP-1`, `P01-RP-4`, `SUPPORT-004` | **read-only observations on production**, which nobody with access has made. Each names its exact statement or script |
| `P01-LEDGER-OWN-06` | the **repository owner** must set branch protection on `main` with the four required checks |
| `P04-P9-02` | a CI run allowed to finish unsuperseded — and **CI does not run on `claude/*` branches at all**, so this needs a PR or a Unit-suite home |
| `P02-K15`, Flutter `G1`'s visual half | **no device, no emulator, no Flutter screenshot.** Unblocked by bucket 2 #7 |
| `MARKET-004` (b) | the prohibition names **PRODUCTION** («في الإنتاج»); everything was measured in this container, so the boundary must be confirmed on the deployed host |

### Bucket 4 — Already done, not recorded as done

**These are the cheap wins, and they are cheap in a specific way: the work landed and the STATUS
did not follow.** Each row's own `Next action` opens with `DONE` or `DISCHARGED` and names its
evidence, while the row still reads open.

| row | status today | what closes it |
|---|---|---|
| `SAAS-005` | IMPLEMENTED - VERIFICATION INCOMPLETE | *"DONE 2026-11-30 — `tests/Feature/Saas/ReactivationFunnelTest.php`, 6 cases, 6 of 6 mutants caught."* **71 routed handlers** reach `User::assignPlan()`, enumerated from the booted route table. No assertion count is quoted on purpose — three cases enumerate over the route table and over `app/`, so the figure moves whenever any lane lands a file |
| `CTRL-004` | IMPLEMENTED - VERIFICATION INCOMPLETE | *"DONE 2026-12-01 — `tests/Unit/Control/DisablePathActorCensusTest.php`, 8 tests, 2,499 assertions, 12 mutants with 11 caught"* |
| `P05-18` | IMPLEMENTED - VERIFICATION INCOMPLETE | *"DONE 2026-12-01 — independent acceptance obtained, with the convergence it asked for applied"* |
| `P06-02` | PARTIALLY IMPLEMENTED | *"DONE 2026-11-30 — `docs/development/phase-6/PHASE-06-SAAS-REMEASUREMENT-2026-11-30.md` §1"* |
| `P06-05` | **NOT IMPLEMENTED** | *"ANSWERED BY MEASUREMENT 2026-11-30 — there is no other branch."* Measured over all **150** local and remote refs in this clone. A `NOT IMPLEMENTED` label on a row answered by measurement is the most misleading state in the matrix |
| `P06-04` | **NOT IMPLEMENTED** | `GAP-174`'s re-key is **EXECUTED** (2026-12-01), so the engineering half is discharged; `J72` governs the rest |
| `P05-14` | PARTIALLY IMPLEMENTED | *"ALL FOUR buildable counterparts are built (2026-11-24): `devices`, `profit`, `visits`, `sources`. Nothing further here"* |
| `P05-02` | PARTIALLY IMPLEMENTED | *"THE EVIDENCE SCRIPT THIS ASKED FOR IS DELIVERED — do not rebuild it."* All four artefacts verified present 2026-12-01, two executed: `verify-p0502-inline-chart-money-on-mysql.php` (registered in `run-mysql-verifications.sh`), `InlineMoneyAccumulationCensusTest` (5 passed, 40 assertions) |
| `P02-XC-05` | IMPLEMENTED - VERIFICATION INCOMPLETE | *"DISCHARGED as written"* — modules enabled in a run and their routes censused by `route-census.php` + `RouteCensusGateTest` |
| `P03-E-02` | PARTIALLY IMPLEMENTED | *"NONE FOR ENGINEERING. Do NOT write the targets document — it exists, it is ratcheted, and a hand-rewrite will redden"* the guard |
| `P03-D-03` | PARTIALLY IMPLEMENTED | *"NONE FOR ENGINEERING. Do NOT add a code article or a renderer test — both exist."* A lane dispatched from the superseded bullet would have written a second copy |
| `P03-M0-01` | PARTIALLY IMPLEMENTED | the decision record **exists and is ratcheted**; `Phase03DecisionProvenanceTest` reddens on a hand-rewrite. Only `J75` remains |
| `P05-20` | PARTIALLY IMPLEMENTED | *"DISCHARGED — the inventory exists and is ratcheted"*; only `D-N37` remains |
| `P04-P5-04` | PARTIALLY IMPLEMENTED | **both engineering halves discharged** — the first-party egress 2026-11-26, the Benefit capture verification before 2026-12-02 — *"and this field was the last place still dispatching them"* |
| `P04-P1-05` | IMPLEMENTED - VERIFICATION INCOMPLETE | the artefact half is discharged; it exists under **`P04-EV-02`**'s id, which is why nobody linked it back. **Only the artefact path finds it — grepping the requirement id finds nothing** |
| `P04-CH-01` | **NOT IMPLEMENTED** | ~~obligations **3** and **5** are built, 2026-12-01; the label understates delivery by two of five~~ — **STALE BY THREE OBLIGATIONS. ALL FIVE ARE BUILT** (1, 2 and 4 on 2026-12-02, after the owner refused the scope reduction; 4 re-verified and a fail-open guard fixed 2026-12-03). The label understates delivery by **five of five**, and re-terming it is the integrator's because the per-status totals are asserted |
| `P01-A3` | PARTIALLY IMPLEMENTED | *"DISCHARGED — the 11 are dispositioned per row and the set is ratcheted."* **The integrator deliberately DECLINED to promote it**, and that reasoning should be preserved rather than re-reached: eleven rows being *dispositioned* is not eleven rows *carrying* `queue_refs`. The engineering residual is nil **and** the requirement is unmet — two different facts one label cannot carry |
| `MARKET-004` | IMPLEMENTED - VERIFICATION INCOMPLETE | the three mutation survivors are discharged; only the production-boundary half (b) remains |
| `MARKET-005` | IMPLEMENTED - VERIFICATION INCOMPLETE | *"The cycle is DISCHARGED — do not redo it"* |
| `P02-D9`, `P02-I2`, `P02-I4` | PARTIALLY IMPLEMENTED | the **engineering halves are DISCHARGED (2026-12-01)**; what remains is the `I2`/`I4`/`I5` coverage decision |
| `P05-04`, `P05-05`, `P05-06`, `P05-15`, `P05-19` | PARTIALLY IMPLEMENTED | each carries a **named partial discharge** — `P05-19`'s *"(2) is DONE and ratcheted"*, `P05-15`'s *"(1), (2), (4-product) and (5) are DISCHARGED"*, and so on. **Dispatch only against the residual each row names** |

**How to act on this bucket, and the warning that goes with it.** A status change here moves
figures that **five documents** duplicate and that `MasterPlanTraceabilityCountsTest` asserts in
both directions — `CLAUDE.md` §4, `PROJECT-STATE.md`, the matrix's four summaries, the gap register
and the owner brief. Recompute with
`docs/development/tools/resync-traceability-summaries.py --write` rather than by hand; the matrix
records nine ratcheted figures in five documents moving with a single promotion, *and the ratchets
are what named all nine*. **This is the integrator's action, not a lane's** — which is also why
this document changed no status.

**And `P01-A3` is the standing counter-example: not every row in this bucket should be promoted.**
Promoting a row because "nothing further is engineering's" is the silent scope reduction §4.1
forbids.

---

## C. Flutter (`StoreSyria_app98`) — its own backlog and the parity ledger

**Toolchain, measured.** `.github/workflows/ci.yml` pins `FLUTTER_VERSION: 3.47.7` and
`INFO_CEILING: '248'`, documented in that file as *"RATCHET at 248: may fall, never rise."*
**The ceiling must not be raised.** `pubspec.lock` **is committed** (`git ls-files pubspec.lock`).
`CLAUDE.md` §3 records the whole app verifying on that toolchain with the lockfile byte-identical.

### C.1 Open Flutter items

| item | state | bucket |
|---|---|---|
| `G4` accessibility breadth | **PARTLY CLOSED** — 60 semantics sites across 203 `lib/` files; all three controls the gap row names are covered; the breadth remains | **2** (#4) |
| `P05-08` Flutter half | specified verbatim, handed over, not built | **2** (#3) |
| Android emulator in CI (`P2.5-I-02` route 2) | needs no owner decision | **2** (#7) |
| `G1` RTL **visual** pass | layout measured; no screen of this app has ever been seen rendering | **3** — unblocked by #7 |
| `P02-K15` RTL/LTR visual verification | same blocker | **3** |
| `G5` order-status colour divergence | both sides internally consistent, both above AA, both name the status in text; what is lost is colour recognition across surfaces | **1** — a design decision across two products |
| `G6` product-editor grouping | app's `add_new_product_screen.dart` is one flat run; three of the six fields the web grouped exist here too | **1** — owner `F58` |
| Syncfusion charts licence | `syncfusion_flutter_charts` with **no `registerLicense` call anywhere**; without a key it renders a licence banner in release builds | **1** — vendor licence, an owner decision; blocks release of that screen, not engineering |
| `P02-K17` token lifetime / refresh path | needs a production `tokens:inventory` run **and** a new `api/admin` route — an owner-reserved contract addition. **Three app-side paths force a logout, not one** | **1** + **3** |
| `CTRL-003` announcements to app-only merchants | **DISCHARGED 2026-12-02** | **4** |

### C.2 Laravel ↔ Flutter parity: where one side shipped and the other did not

**This is the class the parity ledger exists for, and neither repository's CI can see it.**

- **`G10` is the worked example and it is CLOSED** — `P1-SEC-46` made `api/admin/viewproduct` omit
  `cost_price` for a principal without `Manage Products`; the server half shipped to Laravel `main`
  in PR #124 while Flutter still rendered the row, and `formatPriceRaw(null)` returns an **empty
  string**, so it drew a labelled blank reading to a merchant as *"this product costs nothing"*.
  Found by diffing the two repositories by hand. **The gap worth carrying forward is the method, not
  the fix:** nothing in either pipeline asks *"does the client still render every field this
  response may omit under a permission?"*, and the Contract suite pins paths and parameters, **not
  which keys a response omits**.
- **`G8` / `G9` — web ahead, app behind, and the reason differs.** `orders.order_source` and
  `order_notes.created_by` are both recorded server-side for every order and note created from now
  on. `order_source` **does** reach the app, because three handlers serialise whole `Order` models;
  `AddOrderNote` returns an explicit key list and deliberately was not extended. Both sit under
  `P02-K8`, whose residual is **two owner decisions, each one additive response key**.
- **`ORD-008` fulfilment stage — COMPLETE IN BOTH DIRECTIONS, and the record was the problem.**
  `PROJECT-STATE.md` carried *"Flutter cannot SET the fulfilment stage, only read it"* as an open
  item; it is **struck as FALSE** and described there as *"the most expensive stale line in this
  document — it misdirected two assignments in opposite directions"*, first telling a lane the write
  was impossible, then sending the same lane to build a screen that already existed. The route
  (`POST api/admin/orders/fulfilment-stage`), `updateFulfilmentStageUrl`, `updateFulfilmentStage()`
  and `_moveFulfilmentStage` all exist, with 18 passing cases. **Nothing is owed. Run what a row
  names before building against it.**
- **`G3`, `G7` — closed, and `G7` is worth knowing about** because the app's own
  `outOfStockThreshold` had **two writers** and was therefore 0 on every path with no cache,
  i.e. exactly when the threshold changes; a product read *"Out of stock"* on the list and
  *"In Stock"* on the detail one tap apart. Fixed and pinned.

### C.3 The parity method gap, which no row owns

**There is no automated check that a response-key change on one side reaches the other.** `G10` was
caught by a hand diff; the Contract suite (74 cases) pins paths and parameters, not omitted keys.
This is not a requirement row in any register and is therefore invisible to every count in §A. It
belongs in §C.4 as much as here, and it is the highest-leverage *process* item in this document.

### C.4 Unclassified — needs a decision rather than being dropped

`CLAUDE.md` §4.1 forbids silently reducing scope, so nothing is dropped. These five could not be
placed in buckets 1–4 honestly:

1. **The parity method gap above (§C.3).** Real, measured, consequential, and owned by no row in
   either repository. Needs a decision on where it lives before it can be dispatched.
2. **`P05-MKT-ANA`** — status **`MEASURED, NONE VERIFIED COMPLETE`**, a **ninth** status outside the
   matrix's own eight-term controlled vocabulary. It is why the owner brief counts **387** rows
   where the matrix's status table sums to **386**: both figures are asserted, of different sets.
   Its next action is *"do not let the measured statuses harden into acceptance"*, which is a
   standing instruction, not a work item. **Needs a disposition on whether a one-row status should
   exist at all.**
3. **`P04-GOV-01`, `P04-FL-02`** — both resolve to *"covered by"* another row (`P04-FL-02`: *"Covered
   by `P04-P4-03`"*), and `PROJECT-STATE.md` records `P04-FL-02`'s own **`Gap` as false** while its
   `Next action` is accurate. These are **re-key or merge candidates**, not work, and a lane
   dispatched at either would find nothing to do.
4. **`P01-LEDGER-SEC-26`'s `GAP-480`** — its repair is explicitly *sequenced AFTER* a branch
   operation. A dependency on a git action is neither a decision nor an environment.
5. **The four `Next action` rows the discharge ratchet cannot see.** `ORD-008`, `P05-17`, `P05-19`
   (and `P06-08`, already complete) carry **two** `Next action` bullets.
   `DischargedNextActionsStayDischargedTest` reads only the **final** bullet — deliberately, because
   each discharge entry *quotes* the sentence it replaces — so **a live earlier bullet in these rows
   is unguarded**. `PROJECT-STATE.md` names this hole and says a live residual was hiding in it.
   Needs a decision on whether the gate should cover both.

---

## D. Honest totals

**Exact counts, no percentages, no samples.**

- **386 requirement rows** in the matrix; **+20** recovered 2026-11-16 and held in the gap register
  at `COVERAGE NOT ASSESSED` = **406 known**. See §0 — the split is asserted and not restated here.
- **160 open rows** by the reading in §B (the 386 less `VERIFIED COMPLETE`, `OWNER-APPROVED
  DEFERRED` and `ACCEPTED OUT OF SCOPE`). The owner brief's **161** is the same set plus
  `P05-MKT-ANA`'s ninth-status row.

**The four buckets, counted — and they are NOT a clean partition, which is stated rather than
smoothed over.** The matrix's own hardest-won lesson is that *a selection is not a partition* and
that a five-figure list summing correctly is not a list that has not moved. So: every one of the 160
open rows is placed, the bucket sets were checked against the open set programmatically (no row
named below is closed or misspelled), **and exactly two rows carry two blockers**.

| bucket | matrix rows | note |
|---|---|---|
| 1 — decision-blocked | **95** | rows appearing in **no other bucket**; owner decision, owner content, human acceptance or a scope ruling. **Of the 160 open rows, 54 name an explicit decision id in their own `Next action`** — that is a *different* measurement from this 95 and the two must not be conflated: the other 41 are blocked by owner content, acceptance or a scope ruling that carries no id |
| 2 — implementable now | **10** | plus **one Flutter parity-ledger row** (`G4`), which is not a matrix row — so **11 dispatchable items**. Two tenant-isolation/security, three merchant-facing, six evidence and disposition |
| 3 — environment/authorisation | **26** | across eight distinct blockers |
| 4 — done, unrecorded | **27** | each carries a `DONE` or `DISCHARGED` opening while still reading open. **Three are labelled `NOT IMPLEMENTED`** — `P06-04`, `P06-05`, `P04-CH-01` — which is the most misleading state in the matrix |
| 5 — unclassified | **4** | plus the parity method gap (§C.3), which is not a matrix row — so **5 items** |

**95 + 65 = 160.** The two double-counted rows are **`P04-CH-01`** (buckets 2 and 4: obligations 3
and 5 are built and unrecorded, obligation 4 is dispatchable, obligations 1 and 2 are the owner's —
one row, three dispositions) and **`MARKET-004`** (buckets 3 and 4: its three mutation survivors are
discharged, and the remaining half needs the **production** boundary confirmed). **A row with two
blockers is the normal case for a partial, not an anomaly** — and it is why bucket 4 must be
dispatched against the residual each row names rather than promoted wholesale.
- **20 recovered requirements have never been tracked in the matrix at all** — `GAP-182`…`GAP-199`
  plus `GAP-231`/`GAP-232`. **Ten of the eighteen fall in Phases 03 and 04, which are already
  declared engineering-complete.** They are open scope that no per-phase figure in §A counts.
- **3 decision texts are still missing** (1 GOV, 2 ARCH) and **must not be invented**. 64 ids have
  family-level content only.

**The headline, stated plainly because §4.1 requires it even where tests are green.** The required
gates pass and the Feature suite's declared outcome set is empty of failures — and **180 of 386
tracked requirements are not VERIFIED COMPLETE, plus 20 never tracked at all.** The binding
constraint on this project is **not engineering throughput**: of 160 open rows, **11** can be
dispatched to a lane today, **152 owner decisions are genuinely open**, and no phase after 02 is
authorised to merge or release. **Requirements are missing, and this document says so with every
test green.**

**Four states, never one label — the project-level summary:**

| state | reading |
|---|---|
| engineering complete | Phase 01 only, and only as a 2026-10-24 claim that its own 47 open requirements qualify |
| original requirement coverage | **NO, in every phase without exception** |
| human acceptance | **NOT GIVEN anywhere.** No surface built in this project has been accepted by a person |
| production readiness | **NO.** Incident **#120** is a live exposure; the APP_KEY is unrotated and in git history; 13 Phase 01 release prerequisites are observations nobody has made |

---

## E. Corrections made in place by this reconciliation

Four stale figures, each an **unasserted second copy** of something a test already guards
elsewhere. All four were confirmed unasserted before editing, and
`tests/Unit/Governance/` passes after them (141 passed, 1,632 assertions).

1. **`PROJECT-STATE.md`** — the live NEXT EXECUTABLE ACTION block's `requirements` cell read
   *"386 tracked, 205 VERIFIED COMPLETE, 181 not; project-wide 406 known, 205 verified, 201 not"* —
   **stale by one in all four places.** The mechanism is the one that file warns about: the ratchet
   pins the `**Current figures (gate-enforced): …**` sentence *further down the same document*, so
   the asserted copy stayed right while **the copy an incoming session reads first** went stale.
   Corrected, with a note not to restate it a third time.
2. **`MASTER-PLAN-GAP-REGISTER.md` §Totals** — *"181 open gaps out of 350 recovered requirements"*.
   The denominator was stale (requirements have been spliced in twice since) and is **removed, not
   replaced** — the requirement denominator belongs to the matrix's asserted table, and a second
   copy would only rot again. Also recorded: the `18` in that sentence is **correct** as category
   R's row count and is **not** the recovery total, which is twenty — `GAP-231`/`GAP-232` landed in
   the measured-schema rows instead. Two right figures about different sets.
3. **`CLAUDE.md` §4** — the Phase 02.5 row read **"not started"** against 52 tracked requirement
   rows, **33 of them VERIFIED COMPLETE**, and 72 documents under `docs/development/phase-2.5/`.
   This is the same error that table records making for Phases 03–06 until 2026-11-26, **in the one
   row that was left out of the fix** — and it survived because only the 03, 04 and 05/06 pairs are
   asserted. The scope rule (must not be merged into Phase 02) was never the stale part and is kept.
4. **`PHASE-02-WEB-FLUTTER-PARITY.md`** — two corrections:
   - §6 claimed *"`flutter pub get --enforce-lockfile` fails on Flutter 3.41.2 … `pubspec.lock` is
     deliberately not committed"*. **Both clauses false**, and **the document already contradicted
     itself** — its own header reads `exit 0  # blocker B2 CLEARED`. The pin is **3.47.7** and
     `pubspec.lock` **is** committed. Struck with the measurement. **The lesson is about where a
     stale line lives:** a "cannot be verified" list reads as a standing constraint, so it is the
     worst place for a measurement to rot — nobody re-drives an item they have been told is
     impossible.
   - `G4` claimed *"`grep -rn "Semantics(\|semanticLabel" lib` → 0 across 198 files"* with the
     bottom bar, popup menu and password toggle named as unlabelled. Re-measured: **60 across 203**,
     and **all three named controls are covered**. The row as written would have sent a lane to
     build what exists on exactly the controls it names.

**No requirement status was changed by this document, deliberately.** A status change moves figures
that five documents duplicate and that `MasterPlanTraceabilityCountsTest` asserts in both
directions; it is the integrator's action, via
`docs/development/tools/resync-traceability-summaries.py --write`. Bucket 4 names the candidates and
the evidence for each.
