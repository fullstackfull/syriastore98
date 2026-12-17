# Store Syria — consolidated engineering completion report

**Date:** 2026-12-17 · **Laravel head:** `84d152ee7` (`claude/admiring-goldberg-74e7u4`) ·
**Flutter head:** `f307771` (`claude/admiring-goldberg-74e7u4`)

> **PUBLICATION STATE IN THIS REPORT IS SUPERSEDED (account transfer, 2026-12-17, later the same day).**
> §6's table still reads *"Laravel remote tip `a5e864f02` — 86 commits behind"* and *"Flutter … four
> commits unpushed"*, and §10's risk table still carries **P1 — *"Both repositories refuse `git push`
> with HTTP 403"***. Those were true of the heads and the hour they name, and they are kept for that
> reason — but **every one of them is now false**: GitHub was reconnected, the owner authorised the
> push, and **both repositories are fully published with zero unpushed commits** (Laravel
> `20afc50d3`, Flutter `f307771`, both verified by `git ls-remote`). **Nothing in this report is
> evidence about publication state any more; read `docs/development/PROJECT-STATE.md`'s top block
> instead.** Every ENGINEERING figure below is unaffected — each is anchored to a named head, which
> is why the heads are named.

**FOUR heads are named in this report and conflating them would make several figures wrong, so every
figure says which one it belongs to.** In order:

| head | what it is | what was measured on it |
|---|---|---|
| `5e540e55c` | the parent of the CI fix-forward | the FIRST gate run — Feature **red**, 6 failed (§4.1) |
| `e3f096473` | the CI fix-forward itself (§4.1) | Unit and Contract green; Feature not re-run here |
| `6a158b969` | the integration head after the Phase 2.5 and report-defect lanes | gate run 5: Unit, Contract **and** the full Feature suite with the outcome gate |
| `ec14ea114` | the harness-root sweep (`GAP-1433`) | gate 6's first pre-merge Unit and Contract |
| `84d152ee7` | **the final head this report describes** (`GAP-1434`) | gate run 6: Unit and Contract pre-merge, Feature and the outcome gate after the merge |

**`84d152ee7` is two commits ahead of `6a158b969` and the merge into the integration branch is a
fast-forward**, so the tree gate 6 measured before the merge is byte-identical to the tree after it —
verified with `git diff`, 0 changed files, rather than assumed. That is the only reason a Unit figure
taken in a lane worktree may be quoted as a figure for the integration head.

The commits after `84d152ee7` — this report and the closure documents — change documents only, which
is checked mechanically before they are applied rather than asserted.

This is the single consolidated report the owner's final engineering-completion directive asks for.
It is written to be falsifiable: every figure in it was measured on the head named above, and where a
figure is quoted from a document that document is named so it can be checked. **Nothing in it records
a human gate as passed, and nothing in it claims a production action was taken.**

---

## 1. The headline, stated before the detail

**Engineering did not finish the product. It finished what this container is authorised and able to
execute, and the remainder is named row by row.** Specifically:

- **The requirement matrix moved by one: `220 → 221` VERIFIED COMPLETE, and the arithmetic is a
  promotion, a demotion and a re-promotion rather than a single step.** `P03-C-01` was promoted on
  **pre-existing** `D-21` evidence, not on new engineering. `P2.5-A-03` was then **demoted** from
  VERIFIED COMPLETE to PARTIALLY IMPLEMENTED on 2026-12-17, because the premise its verification rested
  on — *"PENDING is 0"* in the Phase 2.5 coverage matrix — stopped being true when four surfaces left
  BLOCKED; and it was **re-promoted the same day** once the four-combination capture pass that the
  demotion identified as the residual was actually executed and PENDING returned to 0. **It is the first
  row in the matrix's reconciliation chain to move twice in one day in opposite directions, and both
  halves were true when they were written.** The demotion is not dressed up as a win and the
  re-promotion is not dressed up as new scope: the screens became *renderable* three weeks earlier
  without anybody telling the matrix, which is what §4.2 measures, and the capture pass is what closed
  it. The matrix's own reconciliation cells record the round trip.
- The work this execution actually produced was **defect closure and instrument repair**, which lives
  in a different ledger — `MASTER-PLAN-GAP-REGISTER.md` — and in the test suites. **Its row count is
  not restated here:** this line said **619** and four rows were added on the day it was published
  (`GAP-1430`, `GAP-1435`, `GAP-1436`, `GAP-1437`). The register states its own total, and
  `GapRegisterConsistencyTest` asserts it; a second copy here would be an unguarded duplicate, which
  is the hazard this report spends §4.2 describing.
- **173 of 394 requirements are still not VERIFIED COMPLETE.** Of those, **39 are explicitly deferred,
  blocked, owner-decision or out-of-scope**, and **134 are the engineering-shaped remainder** (111
  PARTIALLY IMPLEMENTED + 23 IMPLEMENTED — VERIFICATION INCOMPLETE).
- **The one red check on the published PR is the H1 human gate**, which is red by design and must stay
  red until a human signs it. **The LOCAL Feature gate, however, was genuinely red when it was run,
  and saying so is the point of this bullet:** on `5e540e55c` it exited 1 with **6 failed**, and the
  known-outcome gate refused. Both clusters were diagnosed and fixed forward in `e3f096473` —
  §4.1 — without weakening a test, a census or a baseline, and with nothing added to
  `.github/known-test-outcomes.json`, whose own error text forbids exactly that.

A reader who wants one sentence: *the blocking suites' measured results are in §4 and are reported
there whatever they say — the first Feature run was red and was diagnosed and fixed forward — the
defect register moved substantially, the requirement matrix moved from 220 verified to 221 through a
promotion, a demotion and a re-promotion, and 134 requirement rows remain engineering work that this
execution did not reach.*

**That sentence deliberately does not assert the gate result, and the reason is the whole discipline
of this document: it was written BEFORE the re-run finished.** A summary claiming "the suites pass"
drafted ahead of the measurement is indistinguishable, on the page, from one written after — and this
project has a recorded instance of exactly that costing a withdrawn figure. §4 carries the numbers and
the exit codes; this paragraph carries none.

---

## 2. Requirement counts, before and after

Both figures are read from `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s own asserted status table
(`MasterPlanTraceabilityCountsTest`), not restated from a summary.

| status | directive's figure (before) | measured on the final head (after) | delta |
|---|---|---|---|
| VERIFIED COMPLETE | 220 | **221** | **+1** |
| PARTIALLY IMPLEMENTED | 112 | **111** | **−1** |
| IMPLEMENTED — VERIFICATION INCOMPLETE | 23 | **23** | 0 |
| OWNER-APPROVED DEFERRED | 18 | **18** | 0 |
| EXTERNALLY BLOCKED | 10 | **10** | 0 |
| OWNER DECISION REQUIRED | 8 | **8** | 0 |
| ACCEPTED OUT OF SCOPE | 3 | **3** | 0 |
| NOT IMPLEMENTED | 0 | **0** | 0 |
| **total** | **394** | **394** | 0 |

**THE DENOMINATOR WAS RE-DERIVED ON THIS HEAD RATHER THAN INHERITED, AND IT THREW UP A DISCREPANCY
THAT TURNED OUT NOT TO BE ONE — which is worth writing down, because the next reader will suspect the
same thing.** Counting with the recogniser the asserted test actually uses
(`/^\*\*Status: ([^*]+)\*\*/m`, not a plain grep — a plain grep over this document returns 296 for
`VERIFIED COMPLETE` because it matches prose and legend lines, and returns **0** for
`IMPLEMENTED — VERIFICATION INCOMPLETE` because the status is spelled with a **hyphen**, not an
em-dash) the matrix holds **395 heading rows and 395 status cells**, one-to-one. The eight published
statuses account for exactly **394** of them. The 395th is `P05-MKT-ANA`, carrying a ninth status,
`MEASURED, NONE VERIFIED COMPLETE`.

**It is excluded on purpose, by a named and enforced convention, and this report is not reopening it.**
`MasterPlanTraceabilityCountsTest` declares an `AGGREGATE_ROWS` constant whose docblock reads *"Rows
that are summaries rather than requirements, so they are not counted … Each must be justified here by
name"*, and the justification given is that the eighteen MKT/ANA decision texts *"were unavailable
when the matrix was built (gap register category R)"*. The headline total is then **computed** from
the vocabulary rather than typed, so the 394 cannot drift from the table. That is the mirror of the
convention `DerivedPhase06RowsDiscloseTheirAggregateTest` enforces for `P06-04`/`P06-05`, where the
aggregates' obligations *do* have their own rows and the resulting double count is disclosed instead.
So: **suspicion raised, checked, refuted.** The 394 is sound and no figure above changes.

**What IS true, and belongs here because §2 of the directive forbids reducing scope quietly:** behind
that one excluded row sit **eighteen owner-recovered decision texts** (`MKT-001`…`MKT-010`,
`ANA-001`…`ANA-010`, less `MKT-005` and `MKT-006` which are traced under `P05-11`), and they have
**no individual rows** — a scan for `MKT-nnn` and `ANA-nnn` headings in the matrix finds **zero**. **Seventeen of
the eighteen are measured PARTIALLY IMPLEMENTED**; the eighteenth, `ANA-010`, is a prohibition that is
machine-verified and deliberately *not* counted as verified. So a reader who reads "173 are not
verified" as the whole open set is short by **seventeen measured-partial owner decision texts**. They
are tracked, measured and evidenced (`PHASE-05-MKT-ANA-MEASUREMENT-2026-11-17.md`, each verdict
challenged by two opposed adversarial passes) — they are simply not in the published arithmetic. The
honest total of open, measured, owner-recovered obligations on this head is therefore **173 + 17 =
190**, and that is the number to carry into any completeness judgement.

**One cosmetic staleness found in passing and not fixed:** that same `AGGREGATE_ROWS` docblock says
the rows are *"not counted in the 350"* — a figure the document has long since left behind at 394.
Nothing reads it; it is a comment, and the test computes its total rather than quoting one. It is
named here rather than edited because the tree was frozen for the Feature run at the time, and because
this project's rule for a drifting figure in a comment is to delete the copy rather than chase it.

**The directive's own observation about `PROJECT-STATE.md`'s stale 218 was correct, and it has been
corrected** — that bullet now carries no restated figure at all, because
`MatrixVerifiedFigureIsNotRestatedTest` refuses a second copy of it. The figure had been stale twice
(218, and 209 of 406 before that) in the first sentence a transferred session reads.

**Zero NOT IMPLEMENTED does not establish completion, and this report does not treat it as doing so.**
The directive said this and it is worth repeating with the reason: a row leaves NOT IMPLEMENTED as
soon as any implementation exists, which is a long way from verified.

**THIS TABLE IS A DATED SNAPSHOT AND IS NOT GUARDED BY ANYTHING — stated here because every stale
figure this project has recorded began as an unguarded copy.** `MatrixVerifiedFigureIsNotRestatedTest`
forbids a second copy of the verified figure, but it iterates a map **keyed by repository-relative
path**, so a document it does not list is not scanned, and this report is not listed. It was left
unlisted deliberately: that ratchet checks a document against *today's* figure, and a dated report is
supposed to go on stating the figure of its own date — listing it would make the ratchet red the day
the matrix next moves, which is the opposite of what it is for. **So the live figure is the one
asserted sentence in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, which
`MasterPlanTraceabilityCountsTest` checks against the matrix's own rows. If this table and that
sentence ever disagree, the sentence is right and this table is old.**

---

## 3. Phase-by-phase status

Figures from the same document's per-phase table, which is asserted against `CLAUDE.md` §4 in both
directions.

| phase | requirements | verified complete | not complete | engineering state |
|---|---|---|---|---|
| 01 Foundation | 70 | 26 | **44** | engineering complete 2026-10-24; **not release-ready, not accepted** |
| 02 Merchant Experience | 114 | 103 | **11** | owner-authorised isolated engineering; not authorised to merge or release |
| 2.5 Premium Merchant Experience | 52 | 34 | **18** | engineering under way; must not be merged into Phase 02. **34 again as of 2026-12-17**, having been 33 for part of that day — see §4.2 for the round trip |
| 03 Storefront, Themes, Website, Docs | 38 | 23 | **15** | engineering under way on the branch |
| 04 Commerce | 55 | 28 | **27** | engineering under way on the branch |
| 05 Marketing & Analytics + 06 SaaS & Super Admin | 65 | 7 | **58** | engineering under way; **the largest remaining block** |
| **total** | **394** | **221** | **173** | |

**Phase 05/06's 58 is the largest honest gap in the product and this report does not minimise it.**
It is not 58 absent features — most of those rows carry substantial implementation and a named
residual — but it is 58 rows that nobody has verified complete, and the directive's stop condition is
not met for them.

---

## 4. Automated verification — measured on `84d152ee7`, the final head

| gate | result |
|---|---|
| `php artisan test --testsuite=Unit` | 1 skipped, 10854 passed (434817 assertions), 764.36s, exit 0 |
| `php artisan test --testsuite=Contract` | 214 passed (1751 assertions), 30.84s, exit 0 — the shipped Flutter admin contract |
| `php artisan test --testsuite=Feature` | 22866 passed (324236 assertions), 5083.45s, exit 0 |
| `assert-known-test-outcomes.php` | exit 0 — the observed outcome set matches the manifest exactly -- 0 declared failures, 0 declared skips, 0 errors, and nothing undeclared. |

**HOW GATE 6 WAS SPLIT ACROSS TWO WORKTREES, AND WHY THAT IS NOT A SHORTCUT.** `84d152ee7` is two
commits ahead of the integration head `6a158b969`, so merging it is a **fast-forward** and the tree is
the same before and after. Unit and Contract were therefore measured in the lane worktree
`/home/user/wt/p25-pending` *before* the merge, and Feature and the outcome gate in the main checkout
*after* it. **The identity of the two trees was verified, not assumed** — `git diff` between the lane
head and the post-merge head reports 0 changed files — and the two suites that ran before the merge
are the two whose input is source code that did not move. The alternative was to serialise a 16-minute
Unit run behind an 89-minute Feature run for no gain. Each run had its own worktree, so the one
`php artisan test` per worktree rule holds for both, and nothing merged into either worktree while its
suite was running.

**A PREDICTION FOR THE UNIT DELTA, WRITTEN BEFORE THAT RUN FINISHED.** Gate 5 measured Unit at
**10,846 passed** on `6a158b969`. `ec14ea114` adds exactly two test files' worth of cases — five in
the new `HarnessToolsDeriveTheirRepositoryRootTest` and three in `StripsSourceCommentsTest`, whose
method count goes 9 → 12 — and changes one trait in a way measured to have **zero existing callers**
on the affected branch. So Unit should read **10,854**. If it reads anything else, the trait change
did more than it claims and the discrepancy is the finding rather than the figure.

**IT READ 10,854.** Measured on `ec14ea114`: 1 skipped, **10,854 passed, 434,811 assertions, 719.39s,
exit 0** — and Contract **214 passed, 1,751 assertions, 28.66s, exit 0**, unchanged, which is what an
unchanged API has to look like.

**A SECOND PREDICTION, FOR THE COMMIT AFTER IT, BECAUSE IT IS THE OPPOSITE SHAPE AND THAT IS THE
USEFUL PART.** `84d152ee7` (`GAP-1434`) adds **six assertions inside an existing test method** and no
new method, so the test count must NOT move while the assertion count must: Unit should read
**10,854 passed / 434,817 assertions**. This project's instruction file records both halves of that
pairing biting — a test count that did not move once hid 615 new assertions, and twelve new
assertions once carried a corrected claim behind an unchanged test count — so neither number is
evidence alone. §4's table carries what was actually measured.

**IT HELD, ON BOTH NUMBERS.** Measured on `84d152ee7` in `/home/user/wt/p25-pending`, nothing merging
into it: `Tests: 1 skipped, 10854 passed (434817 assertions)`, 764.36s, exit 0 — the predicted test
count and the predicted assertion count, exactly. Contract on the same head read **214 passed / 1,751
assertions**, which is *unmoved* from `ec14ea114`, and that is the cross-check rather than a second
measurement of the same thing: `GAP-1434` touches no file under `tests/Contract/`, so a Contract
figure that had moved would have meant something unexplained had come in with the merge. Two
predictions were written before their runs in this session and both held; the value is not the
accuracy but that writing the expected delta down first converts a figure from something read off a
log into something that can be wrong out loud.

**AND THE MERGE ITSELF WAS VERIFIED, NOT ASSUMED, WHICH IS WHAT LETS THE UNIT AND CONTRACT FIGURES BE
CARRIED FORWARD FROM A DIFFERENT WORKTREE.** The post-merge script refuses anything but a
fast-forward, re-reads `HEAD` afterwards and aborts unless it equals the lane head, and then records
`git diff --name-only lane/harness-roots-run | wc -l`. It logged `Updating 6a158b969..84d152ee7`,
`Fast-forward`, 92 files changed / 609 insertions / 98 deletions, `HEAD=84d152ee7…` and
**`TREE_IDENTICAL_TO_PRE_MERGE_MEASUREMENT=0 changed files`**. So the tree the blocking suites were
measured on and the tree the integration candidate now holds are byte-identical, and the two figures
are a measurement of *this* head rather than of a tree that merely preceded it. Without that last
check, "Unit was green on the lane branch" and "Unit is green on the candidate" are two different
claims that look like one.

The reading on the PARENT head `5e540e55c` is kept beside it, because the pair is the evidence and
either alone would mislead: Unit **10,818 passed · 1 skipped · 0 failed · 432,866 assertions ·
629.66s · exit 0**, Contract **214 passed · 1,751 assertions · 24.64s · exit 0**, Feature **6 failed ·
22,854 passed · 323,792 assertions · 3,986.51s · exit 1**, outcome gate **exit 1**.

**A PREDICTION WRITTEN BEFORE THE RE-RUN, so that it can be wrong in public.** `e3f096473` adds no
test case and removes none — it changes four asserted NUMBERS, corrects two pins' enumerated
substitution lists, and edits comments. So Feature should read **22,860 passed** (the same
`22,854 + 6` total, with the six failures converted rather than removed), Unit should be unchanged at
10,818, and Contract unchanged at 214. If any of those three moves, the change did more than it
claims and the discrepancy is the finding, not the figure.

**TWO OF THE THREE ARE IN AND BOTH HELD.** Measured on `e3f096473`, same worktree, nothing merging
into it: Unit **1 skipped, 10,818 passed, 432,866 assertions, 617.03s, exit 0** — the test count, the
assertion count and the skip all identical to the parent head, which is what "adds no case and removes
none" has to look like; and Contract **214 passed, 1,751 assertions, 25.90s, exit 0**, likewise
identical. The only figure that moved is Unit's duration, 629.66s → 617.03s, which is the machine
rather than the suite. Feature's figure is in §4's table and the prediction stands or falls there.

**Both blocking suites were cross-checked against the previous recorded head before their figures
were written here**, which is this project's rule after a pass count once reconciled over a base that
was itself wrong:

- **Contract, two independent directions.** Declared `function test` methods over `tests/Contract/`
  went **200 → 208** between `dc13f2f70` and this head, and the measured suite went **206 → 214** —
  the same **+8**, from one new file (`Gap1045ReleaseNotesAndFeaturesContractTest`, the two new
  `api/admin` doors). The constant six-case offset is `ProductTaxonomyContractTest`, whose naming
  convention grep does not match: `208 + 6 = 214`.
- **Unit.** `10,675 → 10,818` tests and `404,259 → 432,866` assertions across 74 commits and 24 new
  test files — **both numbers moved together**, which is the ordinary direction and the one this
  project's instruction file says is least likely to hide something. The **duration fell**, 939s to
  630s, and that is an artefact of the machine rather than the suite: the 939s reading was taken with
  ten lanes competing for one memory cgroup; this one ran alone.

**THE GATES MEASURED THIS REPORT'S PARENT, NOT THE COMMIT THAT CONTAINS THIS REPORT, and that is a
property of documents rather than a shortcut.** The four gates above ran on `e3f096473` with the tree
frozen; the §4.2 slice, this report and the three closure documents are further commits on top of it.
**They change documents and one generator tool, and nothing under `app/`, `routes/`, `config/`,
`database/`, `resources/`, `themes/`, `packages/` or `tests/`** — checked mechanically, not asserted,
before the documents were applied.

That leaves one thing the word "documents" would hide: `docs/development/phase-2.5/tools/build-coverage-matrix.py`
is **executed** by `Phase25CoverageMatrixTailSurvivesTest`, so it is a tool, not prose, and the gate
figures are not a measurement of it. The answer was not to argue about the category but to re-run the
suite that contains that test — **the whole blocking Unit suite was re-run on the final head**, which
is ten minutes and removes every question about which census reads which file, together with the
Feature document tests (`tests/Feature/Documentation`, `tests/Feature/Platform`, `tests/Feature/Seo`,
`Ord008PickListTest`). Those re-runs are reported with the commit.

**A FULL FEATURE RE-RUN WAS TAKEN ON THE FINAL HEAD, and this paragraph used to say the opposite.**
An earlier draft of this report read *"a full 89-minute Feature re-run on the final head was NOT taken,
and no figure here is presented as though it were"* — true when it was written, and replaced rather
than quietly deleted because the correction is the useful part. §4's Feature figure and its outcome
gate are measurements of `84d152ee7` itself, taken after the fast-forward merge, in the main checkout,
with nothing merging into it for the duration.

**AND A SECOND FEATURE RUN WAS STOPPED ON PURPOSE, WHICH IS A DECISION AND NOT AN OMISSION.** Gate 5
had its own Feature suite running in the main checkout on `6a158b969`, 11,088 cases green and 0 red at
the moment it was stopped, roughly 48% of the way through. It was stopped for three measured reasons,
in this order. (a) `git diff --name-only 6a158b969 84d152ee7` restricted to `app/`, `routes/`,
`resources/`, `config/`, `database/`, `tests/Feature/`, `tests/Contract/`, `packages/`, `themes/` and
`public/` returns **zero** files in every one of those ten paths — the two intervening commits move 79
harness `.cjs` tools, one `.py`, one `.sh`, three documents and four files under `tests/Unit` and
`tests/Support` — so the Feature-relevant content of the two trees is identical and gate 6's run is a
measurement of the same thing on a strictly later head. (b) It sat on gate 6's critical path: the
post-merge script's step 2 waits for every `artisan test` to clear the machine before it will merge,
so leaving it alive would have pushed the authoritative run about 35 minutes later for no new
information. (c) `CLAUDE.md`'s own memory rule — *choose first: stop your own most redundant run* —
names exactly this case, and the alternative is letting the kernel choose. **The honest part is that
this is a run that will not appear in any log as finished**, so a reader reconciling the gate table
against the process history would otherwise find a Feature run that vanished at 11,088 green. It did
not fail and it did not pass; it was stopped, by me, with the reasons above measured beforehand rather
than reconstructed after.

**THE EARLIER DRAFT OF THIS PARAGRAPH DECLINED TO UPDATE `CLAUDE.md` §3, AND THAT DECISION WAS
REVERSED ON A MEASUREMENT.** It read: *"these figures were not added to `CLAUDE.md` §3's chain of
measurements … adding a fifteenth 'IT IS NOW …' sentence would have required compressing text the
ratchet's docblock names as uncompressible."* The reasoning looked sound and the premise was wrong.
`ClaudeConfigurationTest` ratchets **lines**, not characters (`assertLessThan(310, count(explode("\n",
$claudeMd)))`), and §3's measurement chain is a **single 11.7k-character line**, so a dated sentence
appends to it at a cost of **zero new lines**. Nothing had to be compressed; the obstacle was imagined.

So the entry was appended, and declining would have been the worse error of the two available. The
figures §3 carried were **Unit 10,675 / Contract 206 / Feature 22,086** — every one of them stale
against this head, and stale in the direction that misleads an operator: a lane reading 939s for Unit
budgets 16 minutes for a run that now takes about 13 in a lane worktree, and a lane reading 206 for
Contract under-counts the shipped Flutter contract by eight cases. §3 is not a *copy* of a figure kept
somewhere else — it **is** the project's dated, head-anchored record, and every prior measurement in
this project was appended to exactly that chain. The *"delete the copy, do not update it"* rule
governs a figure **restated in a second place**, which is the opposite situation.

The appended sentence names the head, dates itself, carries all four gate figures, states the
two-worktree split and the `0 changed files` check that makes it legitimate, records both predictions
and that both held, and ends by telling the reader to re-measure rather than quote. The appender
itself refuses to run if any `php artisan test` is live, if `CLAUDE.md` already names the head, if the
line count changes at all, or if the file is at 310 lines — and the first of those guards was
exercised for real, refusing while the Feature suite was still running.

---

## 4.1 The Feature gate was red, and what it was red about

Reported here in full because a report that only quotes the green run is the shape this project's
instruction file warns about most.

On `5e540e55c` the Feature suite exited **1** with **6 failed / 22,854 passed**, and
`assert-known-test-outcomes.php` exited **1**, refusing six undeclared failures. Two clusters:

| cluster | files | cause |
|---|---|---|
| four raw-query censuses | `BuilderRawQueryVisibilityTest`, `OwnedPathRawQueryInventoryTest`, `RawQueryTenancyInventoryTest` (×2) | **this session's own commit `47f2e9594`** added two `DB::` statements to `ModuleStorefrontInputGuard::ownPendingPayoutRequest()` |
| two vendored-view pins | `HelpdeskStoredXssTest`, `MarketingAppointmentListCellEscapingTest` | **`fb852e105` (GAP-642)** corrected three translation keys in two override views |

**The first cluster is the hazard CLAUDE.md names, arriving on the person who wrote the warning
down.** That lane verified Feature/Commerce, Feature/Security, Contract and **Unit**/Tenancy — but
not **Feature**/Tenancy, which the instruction file calls the directory in no lane's per-slice set.
It landed on the integrator two merges later, exactly as recorded.

**One of the two new statements is gone rather than counted**, because the same guard already held the
answer: `priceQuote()`'s own comment in that file says a `DB::table('stores')` there *"was measured
moving `RawQueryTenancyInventoryTest`'s app total by one and reddening four assertions across three
files — a real cost for a lookup the host already had."* The payout read was
`DB::table('stores')->where('id', $customer->store_id)->value('id')` — a round-trip returning the
value it was given. Removing it left **one** genuine new site, recorded in all four places
(`app/` 591→592, sum 636→637, `transaction_orders` 1→2, per-table total 389→390, owned-path count
54→55). In both table rows the **second** figure — sites with no store discriminator — is unchanged,
which is the only half that can indicate a defect.

**The second cluster was a real i18n fix, not drift.** `Attacbhments` and
`Description filed is required.` resolve in **neither** `en.json` nor `ar.json`, so each printed the
raw English key in both locales. Every behavioural assertion in both files was green throughout; only
the structural pins moved. Both pins keep full force — the marketing one gains a fifth enumerated
substitution and still asserts each `$from` occurs exactly once in the vendored file, and the helpdesk
one corrects the **vendored** side rather than reverting the override, because on the override side
the string occurs twice and the two differ only in leading whitespace. Proved by mutation: changing
the already-correct occurrence fails the pin, reverting restores it byte-for-byte.

**Three things found while verifying, each recorded rather than quietly fixed.**

1. **My first account of the fail-open was wrong, and an independent review caught it.** I wrote that
   `where('store_id', null)` *"matches no row"*. It does not — the builder rewrites a two-argument
   null into `whereNull`, so the old predicate compiled to `store_id IS NULL` over a column both
   migrations declare `->nullable()`. Measured on the booted container rather than re-read:
   `where('req_user_id', 7)->where('store_id', null)` compiles to
   `... where "req_user_id" = ? and "store_id" is null` with one binding. The honest claim is
   therefore **never looser wherever the handler is alive**, not "strictly stricter" — one sub-case
   runs the other way and costs nothing because that principal's request fatals in the handler's own
   `Store::find()`. The guard's docblock had stated the `whereNull` behaviour correctly all along,
   four lines above where my draft contradicted it.
2. **A raw grep over that guard answers ELEVEN raw statements where there are NINE**, because two
   hits are the text ``DB::table('stores')`` inside prose explaining why there is no such statement
   there — including the comment this change itself adds. The census strips comments with
   `token_get_all()` and was never fooled; my verification grep was. The comment-reading hazard,
   inside the verification of a census about it.
3. **Two line citations were already pointing at a bare `{` and a comment line before this change**,
   and this change moved them further. They are cited by **method** now. Their claims were true the
   whole time; only the keys had rotted, which is the worse failure mode — it sends a reader to the
   wrong place to verify a correct statement.

Nothing was added to `.github/known-test-outcomes.json`. Its own error text forbids exactly that:
*"Do NOT add it ... to get green — that file records failures the owner has accepted with a named
root cause, not a list of things currently broken."*

---

## 4.2 The last slice: a blocker that had quietly stopped existing, and what it cost

Executed on 2026-12-17 while the gate above was running, in its own worktree. It is reported in its
own section because its result runs the opposite way from every other lane's: **it took a verified
requirement away.**

`PHASE-2.5-COVERAGE-MATRIX.md` carried four surfaces as **BLOCKED** with *"REMEDIATION: a MySQL dev
fixture"* and the explicit rider *"no design work is owed until it can be rendered"*. The cause was
real when it was written: `ReportController` built raw SQL out of MySQL-only functions and the Phase
2.5 fixture is SQLite, so the 2026-11-10 sweep got HTTP 500 from all four in all four combinations.

**That controller was rewritten to portable builder calls on 2026-12-01 and nobody told the matrix.**
Measured over `app/Http/Controllers/ReportController.php` with comments stripped by `token_get_all()`:

| needle | raw grep | comment-stripped |
|---|---:|---:|
| `MONTH(` | 8 | **0** |
| `YEAR(` | 3 | **0** |
| `DATE_FORMAT(` | 1 | **0** |
| `DAYNAME(` | 1 | **0** |
| `SUBSTRING_INDEX` | 7 | **0** |

Both columns are quoted because the gap between them *is* the finding: every raw hit is now prose
**about** the constructs the file used to contain — the generator's own blocker comment among them —
so a census that reads comments would have reported this blocker alive on all five needles. And the
routes do not merely lack the constructs, they **answer**: `ChartReportsSuiteReachabilityTest` drives
the three chart routes and `TopSalesReportSuiteReachabilityTest` drives `/top-all-reports`, all
`assertOk`, on SQLite.

**The matrix is GENERATED, so the fix went into the generator, not the document.** The four entries
were *removed* from `BLOCKED_SURFACES` rather than re-worded, and the rows fall through to PENDING:
**BLOCKED 10 → 6, PENDING 0 → 4**, total still 295, the other four buckets unmoved, `--check` green.

**Then the consequence nobody would have gone looking for.** `P2.5-A-03`'s own **Expected behaviour**
is *"All 295 inventoried surfaces carry a terminal state; the matrix is generated, not hand-edited,
and refuses to run if the surface count moves."* The second clause still holds exactly. The first does
not — PENDING is explicitly **not** a terminal state, the generator's header says so in as many words,
and four surfaces now carry it. So the row was demoted **VERIFIED COMPLETE → PARTIALLY IMPLEMENTED**,
which is why the matrix in §2 finishes where it started.

**The reading that would have avoided the demotion is recorded in the row rather than suppressed.**
The requirement's quoted wording is a completion *criterion* — *"Phase 2.5 cannot be presented for
acceptance while PENDING is above zero"* — and one could argue the row verifies that the criterion
exists and is mechanically enforced, which it does, and which this very change demonstrates, since a
row whose blocker vanished moved into PENDING instead of being quietly marked done. **That reading was
rejected because taking it would mean rewriting an Expected-behaviour line to match a new reality,
which is what manufacturing completion looks like from the inside.**

Three smaller things, each recorded rather than quietly fixed:

1. **There were FIVE stale claims, not four.** A fifth note blamed `order_product_reports` for building
   `MONTH()`; that method now holds zero of it. **The row does not move, and that is exactly why the
   count was wrong** — it was already PENDING, so the stale blocker never appeared in any tally. A
   wrong reason on a row that happens to be in the right state is invisible to every count of it.
2. **The generator's orphan audit was short by two dicts.** It checked `VERIFIED`, `OUT_OF_SCOPE` and
   `DUPLICATE_OF` for keys matching no inventory row and did not check `BLOCKED_SURFACES` — so a
   blocker naming a renamed screen would have printed nothing and read as *no blocker at all*. Both it
   and the new `PENDING_REASONS` now join that check.
3. **Six line citations in the generator's comment were stale and are deleted, not re-pointed** —
   `:202-216`, `:720`, `:985-1205`, `:2814`, `:2826`, `:2883`, against a file whose four handlers now
   declare at 115, 1048, 1773 and 3960.

**Reconciled in every live place the figure is stated**, four of which are ratcheted:
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` (headline, project-wide sentence, summary table, per-phase
row, reconciliation block, the row itself), `PROJECT-STATE.md`, `FINAL-CLOSURE-PACKAGE.md` and
`CLAUDE.md`. **Seven dated Phase 2.5 wave reports were deliberately NOT touched** — they state
10 BLOCKED / 0 PENDING as of their own dates and are correct for those dates — with one exception:
`PHASE-2.5-BLOCKED-DISPOSITIONS.md`, whose *title* names the figure and which a reader opens in order
to act, got a dated superseding note above an unchanged body.

**THE RESIDUAL WAS THEN EXECUTED, AND IT IS THE MOST PRODUCTIVE THING IN THIS SECTION.** The residual
named above was *a four-combination capture pass (ar/en × light/dark) on the four surfaces* — no owner
decision, no production access, no external dependency, so the directive's stop condition did not
permit leaving it. It was taken, in this order, and each step is a commit:

| commit | what it did |
|---|---|
| `b2963f62c` | the demotion: four surfaces BLOCKED → PENDING, `P2.5-A-03` VERIFIED COMPLETE → PARTIALLY IMPLEMENTED |
| `eab162c84` | the capture pass ran — **and the harness recorded browser exceptions while still reporting the rows clean**, which is a defect in the instrument, fixed before its output was believed |
| `aaf103013` | **eight uncaught exceptions on five merchant report pages**, behind HTTP 200 and a correct body (`GAP-1430`); five Blade views fixed |
| `72a5e2c34` | PENDING 4 → **0**, `P2.5-A-03` **re-promoted** against the same Expected behaviour it was demoted against |
| `6a158b969` | `GAP-1431` (one date reader for every chart arm) and `GAP-1432` (the evidence census that cannot see a record under another name) |

**So a demotion that read as a loss is what produced eight real defects.** The four screens had been
unrenderable, so nobody had ever looked at them; the moment the stale blocker was corrected and a
capture pass was actually attempted, five pages threw uncaught exceptions that a status-code
assertion and a body assertion both read as healthy. **That is the argument for not dressing the
demotion up**, and it is the second time in this report that the instrument was wrong in the
direction of reporting clean — §4.1's census-reading grep was the first.

`P2.5-A-03` is therefore **VERIFIED COMPLETE again**, and it is the first row in the matrix's
reconciliation chain to move twice in one day in opposite directions. By the matrix header's own rule
Phase 2.5 may still not be presented for acceptance — human visual approval is §8's `O4` — but it is
no longer blocked on anything this container can execute.

---

## 4.3 The Flutter side, verified in place on the pinned SDK

**The premise this session started with was wrong, and it was wrong in the direction that silently
drops half the product from the evidence.** The working assumption was that the pinned Flutter SDK
was not installed in this container, so the admin app could be committed but not verified. It is
installed, at `/root/flutter`: `Flutter 3.47.7 • channel stable • revision abaf9c5237 • Dart 3.13.5`,
and `git -C /root/flutter describe --tags` answers `3.47.7`, which is the pin. So the whole app was
verified in place rather than taken on trust. `CLAUDE.md` already recorded the SDK as installable; it
was this session that had stopped checking.

| check | result |
|---|---|
| `flutter --version` | `3.47.7` / `abaf9c5237` / Dart `3.13.5` — **matches the pin** |
| `flutter pub get --enforce-lockfile` | exit 0, `pubspec.lock` byte-identical afterwards |
| `flutter analyze` | **0 errors, 0 warnings, 248 infos** |
| `.github/scripts/check-no-new-suppressions.sh` | exit 0 — after the ceiling was tightened, see below |
| `flutter test -j 2` | **`All tests passed!` — 3,471 passed, 80 skipped, 0 failed**, 5m08s, exit 0 |

**The 248 is not a remembered number, it is an enforced ceiling, and it was counted with CI's own
recogniser rather than a lookalike.** `.github/workflows/ci.yml` carries `INFO_CEILING: '248'` with
the comment *"RATCHET at 248: may fall, never rise"*, and the step counts with
`grep -c '^ *info • '`. The census here used that exact expression, which matters because this
project has been bitten repeatedly by a second instrument that recognises the same thing slightly
differently. 248 against a ceiling of 248 is green with zero slack: the app is exactly at its limit,
so the next informational issue fails that build. The 248 break down as 91 `unnecessary_this`, 87
`prefer_const_constructors`, 27 `deprecated_member_use`, 12 `use_super_parameters` and 31 across
twelve smaller rules.

**ONE REAL FINDING, AND THE INSTRUMENT REPORTED IT ITSELF.** The companion suppression ratchet passed
*and printed its own instruction*:

    analyzer ignore directives in lib/: 38 (ceiling 43)
    ::notice::Suppression count fell to 38. Lower IGNORE_CEILING to 38 so the ratchet keeps holding.

The count had fallen to 38 while the ceiling stayed at 43, so **five new `// ignore:` directives could
have landed in `lib/` without the build saying a word** — which is the one thing that file exists to
prevent. That is a loose control, not a passing one, and a reader who sees only `exit 0` never learns
it. Fixed in Flutter commit **`0138da35f`**: `IGNORE_CEILING` 43 → 38, measured in both the working
tree and the committed tree (`git grep` at `HEAD`) first, 38 in both. Then falsified, because a
ratchet that cannot go red is not a ratchet: a bare `// ignore: unnecessary_this` appended to
`lib/main.dart` took the count to 39 and the script exited **1** with *"Suppression count rose from 38
to 39. An analyzer finding was hidden instead of fixed"*; removing it restored the file
byte-identical (`cmp -s` clean) and the script returned to exit 0. Under the old ceiling that 39th
suppression passed silently. **The only edit narrows a ceiling — no control is weakened and no
application code changed.**

**THE 80 SKIPS WERE ATTRIBUTED, NOT ACCEPTED, BECAUSE AN UNEXPLAINED SKIP IS WHAT A MISSING BRANCH
LOOKS LIKE.** Parsing the run's own progress counter file by file attributes all 80 and sums to
exactly 80: 25 `list_cards_golden_test`, 20 `shared_controls_golden_test`, 13
`shared_states_golden_test`, 8 `customer_card_golden_test`, 7 `screen_golden_test`, 4
`transaction_card_golden_test`, 3 `status_badge_golden_test`. Every one is a golden-image case skipped
through `markTestSkipped(goldenSkipReason(...))` because that surface and combination has no captured
golden in this container, so the reason travels into the run output — a mechanism the repository's own
comments say was built after an adversarial review found eight cases skipping *silently*. **The part
worth stating is which files contributed ZERO:** `test/security/release_signing_test.dart` and
`test/security/ios_release_hardening_test.dart` hold five `markTestSkipped('not a git work tree')`
guards between them and **none of them fired**, so the release-signing and iOS-hardening cases really
executed rather than quietly standing down. A first census attempt here hit this project's
comments-are-not-code trap in its own small way — grepping for `skip:` returned prose from docblocks
*about* how `skip` is typed and zero real declarations — so the figure above comes from the run, not
from the source.

**What this does not establish.** A green `flutter test` is unit and widget coverage plus goldens that
exist; it is not a device run, not a store build, and not visual acceptance. The uncaptured goldens
stay uncaptured here for the memory reason already in the deferred register, and human visual approval
is deferred by the owner's own instruction.

**A SECOND FINDING ON THE FLUTTER SIDE, AND IT IS THE ONE A READER OF THE ARCHITECTURE GRAPH WOULD
HAVE BEEN MISLED BY — RAISED *AND FIXED* (`GAP-1436`, commit `f307771`).** `graphify-out/` recorded
source SHA `256ab434e`, built 2026-12-12. Its counts were *correct for that SHA* — checked rather
than assumed, `git ls-tree -r --name-only 256ab434e -- lib` gives exactly the 215 first-party Dart
files it claims — so the report did not rot; the tree moved past it, by **210 commits**. The
endpoints it was silent about were real and were this execution's own deliveries: warehouses, stock
holds, stocktake, order pick lists, membership tiers, release notes, merchant feature availability
and priced order customisations. A reader tracing any of them against that graph found nothing and
could conclude the client half was never built.

**And the instruction for fixing it pointed at nothing.** The Flutter `CLAUDE.md` said to *"regenerate
it from the build steps recorded in `GRAPH_REPORT.md`"*. That report carries a **Tool** line and a
**Method** line and **no build steps**, and no generator was committed anywhere in the repository —
`tool/`, `scripts/` and `.github/scripts/` held nothing graph-related and no committed
`.dart`/`.py`/`.sh`/`.js`/`.cjs` file mentioned `graphify` or `graph.json`. **This is the identical
defect the Laravel side already recorded and fixed by committing its generator under
`docs/architecture/tools/`**, arriving in the sibling repository that was left out of that fix — the
same shape as the phase table in §3 that read "not started" for four phases because one row was
missed.

**The fix.** `tool/graph/build_graph.py` is committed and writes all three artifacts from `lib/` with
no network, no Dart SDK and no `pub`. Output is **deterministic** — re-running on an unchanged tree
is byte-identical in all three files, measured — and `tool/graph/viewer_template.html` holds the
offline viewer with a data placeholder, so the viewer is reviewed as committed source rather than
regenerated as output; it was extracted from the 2026-12-12 `graph.html` and round-trips to it
byte-for-byte. At `badbf70` the graph is **252** files / **507** classes / **110** endpoints /
**362** nodes / **1,226** edges (1,116 import + 110 calls) / **35** packages.

**It was validated by rebuilding the OLD artifact's own tree, and that is the part worth copying.**
Against `256ab434e` the generator reproduces the 2026-12-12 artifact exactly on file count (**215**),
class count (**437**), import edges (**969**), package count (**35**) and every per-kind count, and
differs only by finding **more** — there is **no** field on which the old artifact holds something
the generator misses. Two corrections fell out, each verified against source, and each is a hazard
this project records elsewhere arriving inside a tool:

1. **`api/admin/base_url` is really called** — `NetworkHttps.getRequest(API.imageBaseUrl)` in
   `dashboard_repository.dart` — and was excluded by a rule keyed on the constant's **name**.
   Fragments are now selected by **shape**, because a dangerous-name list is always short by the name
   nobody thought of.
2. **Twenty clause values across nineteen nodes** (14 `with`, 4 `extends`, 2 `implements`) were
   dropped because the old scan read only the **first line** of a declaration header, and Dart wraps
   them: `class CategoryController extends GetxController` / `implements StoreAware {` lost its
   `implements`, and `AppShimmerState` lost `SingleTickerProviderStateMixin`.

**AND THE DRIFT FIGURE THIS REPORT CARRIED UNTIL THE REBUILD WAS WRONG, IN THE WAY THIS PROJECT
RECORDS MOST OFTEN: it conflated three quantities under one name.** It read *"distinct `API.<field>`
endpoint references **93 → 130**"*. The `93` was the old artifact's resolved endpoint **path** count
— itself one short of the real **94** at its own SHA, by correction (1) — and the `130` was the
number of **constants declared** in `base_api.dart` at HEAD, which is neither a reference count nor a
path count. Measured properly, `256ab434e` → `badbf70`: Dart files **215 → 252**, distinct
`API.<field>` **references** **112 → 129**, resolved endpoint **paths** **94 → 110**, declared
constants **113 → 130**. Three of those four move by a similar amount, which is exactly why one
careless label could stand in for any of them — and the wrong one had already reached this report,
the Flutter `CLAUDE.md` and the artifact's own banner before the rebuild caught it. Name the
quantity, or quote none.

**Two claims about the artifacts are now measured rather than asserted.** Sanitization: the generator
scans the bytes it is about to write for URL schemes, hosts, absolute machine paths, private-key
banners, API-key assignments and bearer literals and **aborts rather than writing** on any hit, so
`GRAPH_REPORT.md`'s "Scan result" section is a measurement; independently re-checked at **zero** on
every pattern in both artifacts. Offline-ness: Chromium loading `graph.html` from `file:` issues
**1** request, **zero** non-`file:` requests, zero console or page errors, with the canvas painted
and the sidebar counts matching the embedded data.

**What is still open here, and it is cosmetic.** With 362 nodes the force layout sits off-centre and
labels crowd. The viewer shell was deliberately left byte-unchanged from 2026-12-12 so the
regeneration diff stays reviewable, so that is recorded rather than changed. **Nothing asserts the
graph's counts** — no test reads the artifacts — so re-measure rather than quoting them.

**AND FIXING ONE GRAPH MADE ME LOOK AT THE OTHER, WHICH TURNED OUT TO HAVE A DIFFERENT AND SUBTLER
VERSION OF THE SAME DEFECT (`GAP-1437`, measured AND fixed).** `docs/architecture/graphify-out/` in
the Laravel repository records source commit `b74cff460`, *Generated 2026-12-12*. `HEAD` is **410
commits** later; first-party PHP under `app/`, `routes/`, `config/` and `database/` has gone **1,401
→ 1,458**, and **217** `app/**.php` files have changed. Unlike the Flutter side its generator **is**
committed — and, measured rather than assumed, it **runs**: in a throwaway detached worktree, so the
frozen integration tree was never touched, `build-graph.py` exits 0 (`stripped=1179 failed=0`,
**2,247 nodes / 5,000 edges**) and `generate-viewer.py` exits 0 — a byte count is not quoted, because the payload embeds
`meta.source_branch` and the figure therefore differs between branches on the same commit — both outputs
carrying zero `https?://`, zero absolute machine paths and zero `APP_KEY`. Against the published
**2,180 / 4,828** that is **+67 nodes and +172 edges**.

**But a faithful re-run leaves the artifact set contradicting itself, silently, and that is the real
defect.** `git status` after running *both* generators shows only `graph.json` and `graph.html`
modified. `GRAPH_REPORT.md` is **hand-maintained by instruction** — the tools' own README says
*"Then update `../graphify-out/GRAPH_REPORT.md` — in particular its **source commit**"*. So after a
correct re-run the report still states `b74cff460`, *Generated 2026-12-12*, **Nodes: 2180 · Edges:
4828 · 719 nodes on a money path** and a full category/edge-type breakdown, beside data that now
says otherwise, with no error and no warning. **That is worse than the Flutter case, not better:**
there the instruction pointed at nothing, so nobody could act on it and the artifacts at least
stayed internally consistent; here someone who does exactly what the README says ends up with a
*worse* artifact than they started with, because a report that contradicts its own data still reads
as authoritative. It is this project's most-recorded hazard — a figure that must be hand-copied
drifts — arriving inside the tool built to prevent it.

**Fixed, and the shape of the fix is the part worth recording.** The report has ten sections and
most are hand-written *analysis* — §0 *Reproducing it*, *Why this and not Graphify*, §5 *The L12
consolidation surfaces*, §7 *Limitations (honest)*, §8 *Sanitization*, §9 *Flutter admin app*.
Generating the whole file, as the Flutter generator does, would **destroy that prose**, so that
design was deliberately not copied. `build-graph.py` now splices **five** regions between
`<!-- GENERATED:… -->` markers — provenance, §2 *Counts*, §3's config facts, §3's `Cachable` count
and §4 *Highest-degree nodes* — and leaves every other line byte-for-byte. §3's count is a
*separate* marker pair from its config facts, because the "NOT scoped" paragraph and the
measured-correction blockquote sit between them and one pair spanning both would have generated over
hand-written analysis.

**The renderer was falsified against the hand-written report before it was wired in**, region by
region, comparing the multiset of every number it contains: §2 reproduces all **44** figures exactly
(21 category counts, 6 kinds, 7 edge types, 5 route stats), §3 reproduces `open` / `true` / the
**11** scoped models, the `Cachable` sentence reproduces **78 of 127**, and the degree table
reproduces all ten rows including the `Order` / `Plan` tie at 90. Exactly **three** differences
remained, each intended: a full ISO timestamp in place of a date-only string; the Branch cell's hand
annotation moved below the table, where it is plainly hand-maintained; and two figures restated a
second time *outside* their own region deleted rather than updated — the `78` the `Cachable`
sentence gave twice in one sentence, and the `192` that §4's closing paragraph restated from the
table one line above it. **That second deletion earned itself immediately:** on the current tree
`App\Models\User` has *also* reached degree 192 and `Controller` (264) has overtaken
`Illuminate\Database\Eloquent\Model` (250), so the restated number was already no longer unique
to `CustomAuth`.

**Three further proofs, because "it generates something" is not the claim.** A prose-only diff —
both versions with their generated regions stripped — leaves exactly **three hunks**, the three
declared edits, across 196 → 202 hand-written lines, so no analysis moved. The marker guard runs
*before any write* and was falsified four ways: a missing marker, a duplicated marker and an
inverted pair each exit 1 with `graph.json` **unchanged** by md5, so a refusal cannot leave the
half-updated artifact set this finding is about; an absent report exits 0 with a stated reason; the
unmutated control splices five regions. And one property is **not** determinism and was **not**
introduced here — `meta.generated` is a fresh UTC stamp on every run and always was, so an unchanged
tree yields a 2-byte `graph.json` diff and a one-line report diff, unlike the Flutter generator,
which is byte-stable. An "unchanged" short-circuit was therefore left out rather than written as a
branch that could never fire.

**`CLAUDE.md` §5 moved with it, by deletion.** Its *"2,180 nodes / 4,828 edges"*, the `b74cff460`
SHA and the *"1,121 of 1,129 first-party PHP files"* ratio are **deleted, not updated** (zero line
delta against the <310 ratchet); the durable half of that sentence is kept — which files declare no
class, and that `helper.php` is a money path outside the graph. **No new test, deliberately:** an
assertion would re-implement the renderer in PHP, which is the second-copy-of-an-algorithm hazard
this project records, and after this change nothing restates the figures anywhere — the report's
figures are generated from the very data they describe, so they cannot disagree with it. Generation
removes the drift class more completely than a check on a hand-copy would. **What this does not
fix, stated so it is not read as more than it is:** every *prose* claim in the report is still
hand-written and can still go stale — §3's "Order, Product, Category and Store are NOT scoped",
§5's L12 surface list, §7's limitations — and the README's hand-update instruction is replaced by a
paragraph recording why it was one. Verified: `tests/Unit/Governance` **246 passed / 2,953
assertions, exit 0** (its recorded base) and `tests/Unit/Ci` + `tests/Unit/Tenancy` green, all
measured in a worktree at the same commit, so the frozen tree running the Feature gate was never
touched.

**One more authorized-but-not-taken action, recorded so the choice is the owner's and not silently
mine.** 178 of the 248 analyzer infos are purely mechanical (`unnecessary_this` 91,
`prefer_const_constructors` 87) and `dart fix --apply` would clear them, after which `INFO_CEILING`
could be ratcheted down the same way the suppression ceiling just was. The ratchet's own rule permits
it (*may fall, never rise*). It was not done: that is 178 edits across a **shipped** client at the
moment an integration candidate is being handed over, and the owner's directive defers visual
acceptance, so there is no one who can look at the result. The remaining 27 `deprecated_member_use`
are the only ones carrying real forward-compatibility risk and are the better first target. Scope,
risk and method are stated here so the decision can be taken deliberately rather than inherited.

---

## 5. What was actually built, fixed or retired

Full narrative with evidence per lane is `FINAL-CLOSURE-PACKAGE.md` §12.8; the register dispositions
are `REMAINING-ACTION-REGISTER.md` §3.8–§3.8f. Summarised here so this report stands alone:

**Defects with a measurable user consequence, fixed.** A refusal that could not refuse and took the
basket's stock with it (HTTP 500 after the decrement, no order written). A per-store refund setting
written per *user*, so one store held two conflicting rows per name and the gate answered with the
earlier saver's value permanently. Four calls passing arguments to a zero-parameter helper — PHP
discarded them silently at every error level — one of which was a money formatter, so a store's own
decimal places, separator and symbol position were never read. A vendored auction order that could be
driven backwards out of a terminal state, contained **host-side** with `packages/workdo/` untouched. A
same-tenant payout door where deleting an *approved* request made the remaining entitlement **larger**.
Install and update wizards that spoke English to a merchant who had chosen Arabic (118 of 129 keys).
A shipped session driver pointing at a table nothing creates. A route naming a handler that does not
exist, and a handler returning a view that does not exist. First-party strings in neither `en.json`
nor `ar.json`. One real WCAG AA failure on the exchange cell shipped with the owner's ruling.

**Rows that were already built and were retired rather than rebuilt — three of them.** `GAP-921`
(four channel screens, built 2026-12-04), `GAP-1003` (the merchant exchange control, built the same
day and called missing for twelve days), and one of `GAP-1045`'s three surfaces. In each case the
lane's own first measurement stopped it, and the register row was corrected with the evidence that
retires it. **This is a result, not a non-result**, and it is the directive's *"do not repeatedly
audit or rebuild completed functionality"* arriving as a measurement instead of an instruction.

**Instruments that could not see what they claimed to measure.** A raw-SQL census keyed on the arrow
spelling, so `Model::whereRaw(` never reached it (`app/` builder-raw **107 → 161**). Eighteen per-rail
payment verification markers that were prose nothing checked, four of them measurably wrong. Two
percentage computations that disagreed on 34 of 90 grid pairs. Ten mutation harnesses with a
hard-coded worktree root, each unrunnable anywhere, each still quoting its last score. Twenty
mutation arms measuring nothing behind a clean exit code. A shared mutation driver that graded arms
without ever taking a clean-source baseline. Fifty-five documents that do not render for the reader.
**Three stale `ModuleRouteManifest` figures**, now ratcheted against the booted constant rather than
restated.

**A verified requirement taken away, which is the one result here that runs backwards.** Four Phase
2.5 surfaces were BLOCKED on a database-engine cause that had silently stopped existing three weeks
earlier; correcting that moved them to PENDING, which falsified the premise `P2.5-A-03` was verified
on, so that row was demoted. The matrix therefore finishes where it started. **§4.2.**

**Published functionality.** Two `api/admin` doors (`merchant-release-notes`, `my-features`) plus
their Flutter screens, each gated on exactly its web twin's predicate; per-delivery webhook
idempotency for `/zid/events`, stated as **dormant until a provider actually sends a key** rather than
claimed as active protection.

**The closing wave, which is the one that found defects by looking where nobody could look before.**
Correcting the stale Phase 2.5 blocker (§4.2) made four merchant report surfaces renderable for the
first time, and the capture pass that followed produced:

- **Eight uncaught exceptions on five merchant report pages** (`GAP-1430`), every one behind
  **HTTP 200 and a correct response body** — so neither a status assertion nor a body assertion could
  see them. Five Blade views fixed.
- **A capture harness that recorded those exceptions and still reported the rows clean.** The
  instrument was fixed before its output was believed, which is the second instrument in this report
  to have been wrong in the direction of reporting clean.
- **Eight per-arm date computations replaced by one reader** (`GAP-1431`). `App\Support\Reports\CalendarPeriod`
  is now the single date-window reader for every chart arm in `ReportController`, pinned by a test
  keyed on the **safe set** — the arms that go through the reader — rather than on a list of the
  spellings a hand-rolled computation might use.
- **An evidence census that could not see a record stored under another filename** (`GAP-1432`).
  Measured: of 98 evidence directories, **81** registered as having no record, of which **27 hold a
  `render-matrix.json`** and **7 hold a differently-named one**; only 47 genuinely hold no JSON. Two
  candidate widenings of the *reader* were simulated and **both rejected** — one manufactures
  completeness for eight genuine under-recorders by counting language/theme rows instead of surfaces.
  **The harness was fixed to write the record the census asks for, rather than the census taught to
  accept whatever it finds.**
- **82 harness tools that named one checkout by absolute path** (`GAP-1433`), three of them pointing
  at a worktree that no longer exists, so those probes could not run anywhere. All now derive their
  root. The ratchet is a **safe-set** census for the reason this report keeps returning to: a literal
  grep over the obvious spelling found 81 sites, and the inverted census found **7 more in 4 files**
  that the grep structurally could not see.
- **The census that guards whether a register row reaches its reader was blind to 151 of them across
  39 documents** (`GAP-1434`) — and this one is listed last because it is the clearest instance of the
  pattern the rest of this section keeps describing. Its recogniser was anchored on a bare `^|`, so a
  row whose first cell is a backticked id went unchecked the moment the LINE was wrapped: **70** behind
  a blockquote prefix, **72** behind emphasis, **9** behind leading whitespace, worst in
  `PROJECT-STATE.md` (**22**) and the gap register (**14**) — the two documents a transferred session
  reads first. **The fix has two halves and the first alone is worse than the defect:** a wrapped line
  pasted raw into the one-column synthetic table that the check builds *terminates* that table, so
  every row after it also yields no cell — measured at **at least 690 rows across 10 documents, this
  register's entire 618 among them.** One genuine defect was found among the 151 and **repaired rather
  than declared**, by copying in the source table's own header.

---

## 6. Integration state and commit hashes

Measured on `84d152ee7`, before the commits that carry this report. **The closure commits sit above that head and
every "behind" figure in this table is correspondingly larger; THE TOTAL IS DELIBERATELY NOT GIVEN
HERE, because a figure that counts its own publication is wrong again the moment it is committed.
`git rev-list --count origin/claude/admiring-goldberg-74e7u4..HEAD` is the authority. The commits
are named instead:** `893c89ff1` (the architecture generator, the
§3 gate entry, the §5 figure deletion and four register rows) and `e8d98f959` (this report and the
three closure documents). **THIS PARAGRAPH WAS WRONG TWICE BEFORE IT WAS RIGHT, AND BOTH
FAILURES ARE THE SAME ONE.** Its first draft said *one* commit, written when only the report commit
was foreseen; the generator work was then published ahead of it, making the true figure **two**. The
correction to *two* named the right commits and quoted **88** — and the commit that CARRIED that
correction made it **89**. So the figure was wrong, then wrong again by exactly the act of fixing it.
That is the self-counting-table hazard the sentence was warning about, arriving twice inside the
sentence that warns about it, and the resolution is this project’s own standing rule for a duplicated
figure: **delete the copy, do not update it.** Nothing restates the count now, so nothing can go stale
when the next commit lands.

| | |
|---|---|
| Laravel branch | `claude/admiring-goldberg-74e7u4` @ **`84d152ee7`**, worktree clean |
| Laravel remote tip | `a5e864f02` — **86 commits behind**, 605 files, +47,525 / −6,389 |
| Laravel `main` | `43489a874`, untouched |
| Flutter branch | `claude/admiring-goldberg-74e7u4` @ **`f307771`**, worktree clean, **four commits unpushed** (`origin/…` is `7de7448b2`) |
| Flutter `main` | `861085b15`, **four commits behind** HEAD; `origin/main` is an ancestor of HEAD, so the fast-forward is clean |
| open PR | **#154** onto `main`, head `a5e864f02` |

**NOTHING IN THIS SESSION REACHED GITHUB, and the reason is measured rather than assumed.** A `git
push` of either branch is refused 403. The token's own permission block, read once per repository,
is `{"admin":false,"maintain":false,"pull":true,"push":false,"triage":false}` on **both**
`fullstackfull/syriastore98` and `fullstackfull/StoreSyria_app98`, and `main` reports
`protected: false`. So this is a **pull-only installation**, not branch protection, not a network
failure and not a rejected non-fast-forward — the three things a 403 on push is usually mistaken for.
The remedy is a human one and is in §8. **No history was rewritten and nothing was force-pushed to
work around it.**

**Every local `lane/*` branch is an ancestor of the Laravel head** — re-verified on this head with
`git merge-base --is-ancestor` over every one, **0 stranded**, so no lane's work is lost if the branch
is pushed as it stands. The count is deliberately not restated here: `git branch --list 'lane/*'` is
the authority, and an earlier draft of this paragraph carried a figure that no longer matched the
branch list.

---

## 7. GitHub CI, read rather than assumed

Read on 2026-12-17 against the **real remote head**, which is `a5e864f02` — **not** the integration
head this report measures, because the push is refused (see §8, P1). PR **#154** is `open`,
`mergeable: true`, `mergeable_state: unstable`, 11 commits / 33 changed files **as GitHub sees it**.

**13 check runs: 12 success, 1 failure.**

| conclusion | check |
|---|---|
| **failure** | **Security-sensitive diff: human checklist** — the H1 gate, **red by design** |
| success | Tests (REQUIRED — real suites, PayHere excluded and NOT fixed) |
| success | Tests (REQUIRED — real suites, clean install from composer.lock) |
| success | Merge-base regression gate (new failures only) |
| success | MySQL verifications (the real-engine roster — no suite duplicated) |
| success | Secret scan |
| success | Static checks (no vendor needed) |
| success | Browser checks (rendered pages: focus, keyboard, RTL, overflow, dark layout) |
| success | Capture-assertion gate (evidence shows the surface it claims) |
| success | Dependency advisories (composer audit) |
| success | Is the PayHere blocker still there? (report) |
| success | Security-sensitive diff: human approval |
| success | Security-sensitive diff: push report (non-blocking) |

### 7.1 The same gates on the PUSHED head `614e9c235` — and the table above is NOT stale

**READ THIS BEFORE QUOTING §7's TABLE EITHER WAY.** That table is an ANCHORED measurement of
`a5e864f02`, the remote head at the time, and it is still accurate for that head. The push then
landed 86 commits and the gates were re-read on the new remote head `614e9c235`, where they are
**different** — so the table is neither stale nor a standing fact, and a reader who quotes it as
"CI is green" is quoting the wrong commit. This subsection exists because the first draft of this
paragraph was written as a CORRECTION of §7, on the belief that its `| success | MySQL
verifications |` row had become false. It had not: the row is true of `a5e864f02`, and the honest
action is to add the later reading beside it rather than to edit a measurement out from under its
own anchor.

Read on 2026-12-17 against `614e9c235`, then re-read once the queue drained: **13 check runs —
8 success, 2 failure, 3 still in_progress** (both REQUIRED `Tests` jobs and the Merge-base
regression gate, which carry the 89-minute Feature suite). The first reading of this line said
*7 success … 1 queued (Browser checks)*; Browser checks then completed **success**, so the
figure is quoted from the later read and the earlier one is kept here because the difference is
a queue draining, not a result changing. **Of the ten that completed, exactly one is a genuine
automated failure, and this commit fixes it.**

| conclusion | check | disposition |
|---|---|---|
| **failure** | **Security-sensitive diff: human checklist** | **Red BY DESIGN** — the H1 gate. Its own log says to add `SECURITY-DIFF-REVIEW: completed` to the PR description, which **no assistant may do** |
| **failure** | **MySQL verifications** | **A REAL FAILURE, now fixed.** `verify-report-chart-bodies-on-mysql`: 15 checks / 4 failed, `ErrorException: foreach() argument must be of type array\|object, null given` — `GAP-1438` |
| success | Secret scan · Static checks · Capture-assertion gate · Dependency advisories · PayHere blocker report · Security-sensitive diff: human approval · Security-sensitive diff: push report | |

**WHY THE ROSTER PASSED ON THE EARLIER HEAD AND FAILED ON THIS ONE, measured rather than assumed:**
the harness is **byte-identical** at both heads (`git diff` reports no change) and present in both
(added by `46143c792`, an ancestor of `a5e864f02`), and `ReportController` holds the same **8** bare
`json_decode($order['product_json'], true)` sites at both. What moved is which rows reach those
loops: `6a158b969` (`GAP-1431`, one date reader for every chart arm) and `d76a555ba` (`P05-02(1)`,
the inline money accumulations) land in between. So the defect was latent on the earlier head and
reachable on this one — which is the honest reading, and not "a new defect was introduced by the
push".

**AND THE ROSTER'S OWN `success` ON BOTH HEADS WAS PARTLY UNEARNED — `GAP-1439`.**
`verify-dashboard-top-sales-scope-on-mysql` was dying at check **6 of 13** on both, and the roster
printed `PASS` for it in CI while printing `FAIL` for the identical crash locally. The harness exits
**0** (a bootstrapped exception handler renders the throwable instead of killing the process), so the
runner's log scan is the only instrument — and the banner's shape depends on which renderer is
installed, `nunomaduro/collision` being `require-dev`. Both halves are fixed and ratcheted; see the
register row. **The consequence for this document is the one worth carrying: a green roster line is
evidence that the runner found nothing it can recognise, which is not the same as evidence that
every harness measured something.**

**The directive's item 7 is discharged and the answer is that there was nothing to fix.** It cites two
failed REQUIRED `Tests` jobs in run `49790842719`, at the blocking Feature outcome-set gate. **Both
REQUIRED `Tests` jobs are `success` on the current head**, so that run is historical; the failures it
names were fixed before this execution began. **There are ZERO automated CI failures to fix forward.**
No test, security control or failure baseline was weakened to reach that state — the Feature
outcome-set gate still asserts the outcome *set* in both directions, and both declared sets in
`.github/known-test-outcomes.json` are still **empty**.

**THAT SENTENCE IS ABOUT GITHUB AND MUST NOT BE READ AS "NOTHING WAS RED".** The same gate, run
LOCALLY on the integration head, *was* red — 6 undeclared failures, §4.1 — and was fixed forward.
GitHub could not see it because GitHub has never seen the tree. The two statements are about two
different trees and both are true; a reader who takes only the first has the more comfortable half.
**This is exactly why §4 names the head each figure belongs to.**

**Two checks share a name prefix and must not be read as one.** `Security-sensitive diff: human
approval` is `success` and `Security-sensitive diff: human checklist` is `failure`. Only the second is
H1. A reader skimming for "Security-sensitive diff" and finding a green one would conclude the human
gate is satisfied; it is not, and no assistant may satisfy it.

**What GitHub cannot show.** The whole unpushed range described in §6 — its commit, file and line
counts are stated there once and are deliberately not restated here — is **not on GitHub**. Every
check run above was computed against a tree that predates every lane in this execution. The green above is therefore
evidence about `a5e864f02`; the evidence about `ec14ea114` is §4's local measurement, which is the
whole reason §4 names the worktree conditions it was taken under.

---

## 8. Deferred register — human, production, owner and external

**None of these were attempted and none may be recorded as done by any assistant.** They are the
owner's own deferral list from the directive, with this execution's specifics attached.

| # | item | exact blocker |
|---|---|---|
| H1 | Security-sensitive diff review | a human adds the standalone PR-body line on #154. `.github/SECURITY-DIFF-REVIEW.md` holds **0** checkbox markers. The CI check is **red by design** |
| H2 | Independent financial review | `docs/development/FINAL-FINANCIAL-REVIEW-EVIDENCE.md` holds **19 unticked / 4 ticked**. Scope: pricing engine, midtrans rail, loyalty spend |
| P1 | **Both repositories refuse `git push` with HTTP 403** | reads succeed, writes do not; ten lanes hit it independently, and it was **re-measured on 2026-12-17 against the Flutter repository specifically** rather than inherited from the Laravel measurement — `git push -u origin claude/admiring-goldberg-74e7u4` returns `fatal: unable to access 'https://github.com/fullstackfull/StoreSyria_app98/': The requested URL returned error: 403`, exit 128, with `origin/…` still at `7de7448b2`. So the blocker is the token, not one repository or one branch. A human reconnects GitHub for the organisation and confirms the Claude GitHub App has **write** permission on both repositories. Until then PR #154 shows `a5e864f02` and none of this work is visible on GitHub. **Nothing was force-pushed and no history was rewritten to work around it** |
| P2 | Flutter `main` fast-forward | `861085b15` → `f307771`, clean, left to the owner; blocked by the same 403 for the branch push |
| P3 | `price_lists` production migration | production migration — owner |
| P4 | APP_KEY rotation / incident #120 | credential rotation and an exposed dump this container must not touch |
| P5 | midtrans go-live (`J261`), `SUPPORT-004` enforcement flip | production configuration — owner |
| P6 | `(store_id, name)` UNIQUE KEY on the refund settings table | a production migration. The duplicate rows found by `gap-perstore` are left **in place and inert**; the reconciliation SQL is recorded, validated against a throwaway MariaDB, and **run nowhere else** |
| O1 | 8 OWNER DECISION REQUIRED rows | `P01-F7`, `P01-LEDGER-OWN-{02,08,09}`, `P01-RP-{0,5,6}`, `P05-10` |
| O2 | 10 EXTERNALLY BLOCKED rows | `P01-LEDGER-OWN-{01,03,06,07,11}`, `P01-LEDGER-PLT-02`, `P01-LEDGER-SEC-26`, `P01-RP-{1,3,4}` |
| O3 | the exchange variant-picker limb | reachable from **no screen**; exposing or fencing it is a money-path behaviour choice, so it is the owner's |
| O4 | human visual and functional acceptance | automated visual verification was done (contrast measured in Chromium with `APP_DEBUG` off); **human approval is not and cannot be self-attested** |

---

## 9. Genuinely unfinished engineering, with its blocker

Stated plainly, because the directive's stop condition requires it and because "no lanes left" is not
the same as "nothing left".

| what | why it is unfinished |
|---|---|
| **134 requirement rows** (111 PARTIALLY IMPLEMENTED + 23 IMPLEMENTED — VERIFICATION INCOMPLETE) | not blocked by a human, a production action or an external dependency. **This is work, and it was not reached.** The largest concentration is Phase 05/06 (58 of 65 rows not verified) |
| exchange has **zero** `api/admin` / Flutter parity | no door and no screen; scoped, not built |
| ~~**4** rows in `PHASE-2.5-COVERAGE-MATRIX.md` still name "a MySQL dev fixture" as the remediation~~ | **CLOSED 2026-12-17 — §4.2.** There were FIVE stale claims, not four, and the fifth was invisible to every count because its row was already PENDING. Residual: a four-combination capture pass on the four surfaces, which is engineering and is listed in the row above |
| ~~`DocumentationTablesReachTheReaderTest`'s `ROW_ID_LINE` is blind to **77 register rows in 15 documents**~~ **CLOSED 2026-12-17 (`GAP-1434`, `84d152ee7`)** — and the figure was wrong: **151 rows across 39 documents**, an undercount by 74 and 24. The reasoning below was also wrong about the cost of a naive widening, by a factor of fifteen — it is **at least 690** false defects, not 46, because an un-normalised wrapped line terminates the synthetic table and condemns every row after it. Both halves were implemented, three falsifications run, and the one genuine defect among the 151 repaired rather than declared. **Kept struck through rather than deleted, because the correction is the useful part** | **MEASURED 2026-12-17, replacing the vague sentence this row used to carry.** The pattern is anchored `^\| \`id\``, so a row whose first cell is a backticked id is invisible when the line is wrapped: **46** behind a blockquote prefix (`> | \`id\` |`), **28** behind bold (`| **\`id\`** |`), **3** behind leading whitespace. The two worst are `MASTER-PLAN-GAP-REGISTER.md` (14) and `PROJECT-STATE.md` (13) — the two documents a transferred session reads first. **"A two-token widening" is what this row said until the consumer was read, and that was wrong — recorded here because the correction is the useful part.** `literalIdsIn()` does not test the matched lines directly: it assembles them, RAW, into a synthetic `| x |\n|---|\n…` table, renders that, and compares each id's cell against the real document's cells. So a widened recogniser that admitted `> | \`id\` |` would paste a blockquote line into the middle of a synthetic table, where it renders as no `<td>` at all — and all 46 blockquoted rows would be reported as NOT reaching the reader when every one of them does. **The widening has to be paired with normalising the captured line before the synthetic is built, or the instrument manufactures 46 defects.** The fix was deliberately NOT taken here: it makes the gate check 77 more rows, it can legitimately go red, and reddening the blocking suite in the last hour of an integration candidate is a worse trade than recording the figure precisely. **A measured blind spot with a known fix is the honest state; it is not fixed.** A note on how the figure itself was nearly misreported: the first attempt subtracted one pattern's total from the other's, and the two sets are NOT nested — the answer came out **−440**, which is why the number above is a count of the difference set rather than a difference of counts |
| ~~unpinned third-party assets with no SRI in `layouts/app.blade.php` and `partision/footerlink.blade.php`~~ **CLOSED 2026-12-17** | The three off-origin assets in the shared chrome now carry Subresource Integrity: leaflet CSS was UNVERSIONED (`unpkg.com/leaflet/dist`) and is pinned to `@1.9.4`, and both `pickadate.js/3.5.3` scripts gained `integrity="sha384-…"` + `crossorigin`, each hash computed from the exactly-served bytes. `OffOriginAssetHostCensusTest` gained two guards: the three tags must carry a well-formed `sha384` integrity + `crossorigin` (shape asserted, the hash not duplicated), and the leaflet URL must stay version-pinned. This is a BOUNDED fix of the two named files, not SRI across the whole chrome — vendoring every off-origin reference is still the owner-level `POLICY_DECISION` that same census measures and leaves open. |
| line citations in `tests/Feature/Security` docblocks | **the inherited "5 stale" figure is UNVERIFIED and is not repeated as fact.** Measured on this head: **306 citations resolve to a real file and NONE is past end-of-file.** Past-EOF is the only staleness a mechanical check can see; a citation pointing at the wrong line of a real file reads as perfectly fine, and this project records that as the worst variant (12 of 13 stale in one census while every claim was still true). Two attempts to measure it here failed on the instrument rather than the data — first by resolving paths against the repository root when they are relative to `app/Http/Controllers/`, then by a character class that dropped the directory from every `*.blade.php`. The standing remedy is the convention already adopted: **cite the method, not the line** |
| **81** dead mutation arms across **41** harnesses, **55** unresolvable entries across **23** (300 scripts, 3,523 arms) | measured debt, asserted as a CEILING plus set equality on register membership, so it cannot grow silently. **Not a place to park a new one** |
| ~~the **Flutter architecture graph has no committed generator**, so it cannot be regenerated~~ **CLOSED 2026-12-17 (`GAP-1436`, `f307771`)** | `tool/graph/build_graph.py` is now committed, the graph is regenerated at the current head, and the generator was validated by rebuilding `256ab434e`'s own tree — it reproduces the 2026-12-12 artifact on every count and differs only by finding more (one omitted endpoint, twenty dropped declaration clauses). Residual is **cosmetic only**: the force layout crowds at 362 nodes. |
| ~~the **Laravel architecture graph is 410 commits stale and its generator emits 2 of its 3 artifacts** (`GAP-1437`)~~ **CLOSED 2026-12-17** | measured 2026-12-17 in a throwaway worktree: the generator RUNS (exit 0, 2,247 nodes / 5,000 edges vs the published 2,180 / 4,828; zero schemes, paths or `APP_KEY` in the output), but `GRAPH_REPORT.md` is hand-maintained by the tools' own README, so a faithful re-run publishes a report contradicting its own data. **Fixed**: `build-graph.py` now splices five measured regions of `GRAPH_REPORT.md` between `<!-- GENERATED:… -->` markers, validating them before it writes anything, and the artifacts were regenerated (**2,247 / 5,000 / 740**). The renderer was falsified region by region against the hand-written report (every figure reproduced; three intended differences), a prose-only diff shows exactly three hunks, and the guard refuses four mutation shapes with `graph.json` untouched. `CLAUDE.md` §5's restatement is deleted, not updated. Residual: the report's PROSE sections stay hand-written and can still go stale. |
| **178 of the 248 Flutter analyzer infos are mechanically fixable and were not fixed** | `unnecessary_this` 91 + `prefer_const_constructors` 87; `dart fix --apply` would clear them and `INFO_CEILING` could then ratchet down, which the ratchet's own *may fall, never rise* rule permits. **Not a blocker and not a requirement — a deliberate judgement:** 178 edits across a shipped client at handover, with visual acceptance deferred by the owner, so no one can look at the result. The 27 `deprecated_member_use` carry the only real forward-compatibility risk and are the better first target |

---

## 10. What this report does not claim

- It does not claim the product is complete. It claims that **the authorised engineering lanes of this
  execution were carried out, verified and integrated locally**, and names what remains. The lane count
  is deliberately not restated — §5 and `FINAL-CLOSURE-PACKAGE.md` §12.8 are the authority, and an
  earlier draft of this line carried a figure the lane list had already outgrown.
- It does not claim either human gate is satisfied. Both are open and **no assistant may tick either**.
- It does not claim anything was deployed, migrated, rotated or backfilled in production.
- It does not claim the Feature suite's green is proof of release readiness. Green CI is necessary
  evidence and not proof — the owner's own standing principle.
- Where a figure here could drift, it is either asserted by a test or says which document it came
  from. **No figure in this report is restated from another figure in this report.**
