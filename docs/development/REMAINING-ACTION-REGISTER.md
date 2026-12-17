# Remaining-action register

**Opened 2026-12-13** under the owner's FULL PRODUCT COMPLETION directive §9, which asks for *"a
concise remaining-action register"* and, in the same breath, for **no further assessment exercise**.
So this file records only what is already known from existing evidence. It is a dispatch sheet, not
an audit, and nothing in it was measured for the purpose of writing it.

It supersedes nothing. `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` stays the matrix,
`MASTER-PLAN-GAP-REGISTER.md` stays the gap register, and
`docs/development/PROJECT-STATE.md` stays the handoff.

---

## 1. Held on a human, and on nobody else

| # | Action | Who |
|---|---|---|
| H1 | Work `.github/SECURITY-DIFF-REVIEW.md` against its 18-item pack, then add `SECURITY-DIFF-REVIEW: completed` on its own line to the body of the OPEN pull request to `main` | a person, not an assistant |
| H2 | An **independent** financial review against its pack | a second person |

**THE PR NUMBER IN H1 MOVES AND THIS TABLE NAMED A MERGED ONE — READ THE OPEN PR, NOT THIS CELL.**
Measured 2026-12-16: **#144 is merged** (`merged_at` 2026-12-15, by `fullstackfull`) and so is
**#153**, which was this same branch and whose merge commit `3ca855bd1` is an ancestor of `main`.
The live pull request is **#154**, opened 2026-12-16 from `claude/admiring-goldberg-74e7u4` @
`27226c8d2` onto `main` with the eight commits that sit above it. **Both #144 and #153 were merged by
the owner with ZERO standalone `SECURITY-DIFF-REVIEW: completed` lines in their bodies** — recorded
as a fact about what happened, not as a precedent an assistant may follow: §1's rule binds
assistants and the owner is not an assistant. H1 and H2 are therefore still open, and the pack
counts below are the thing to re-read.

**Measured 2026-12-13** on PR #144 at head `16428c50a` (`state=open`, `merged=false`,
`mergeable=true`, `mergeable_state=unstable`): **0 reviews**, **0** standalone unfenced
`SECURITY-DIFF-REVIEW: completed` lines, security pack **18 unticked / 0 ticked**, financial pack
**12 unticked / 0 ticked**. That is an anchored reading, not a standing fact — re-read the PR
rather than quoting this line. **AND IT IS NOW THREE DAYS STALE IN EVERY FIELD, WHICH IS THE
PARAGRAPH'S OWN POINT ARRIVING: that PR is merged, and the financial pack is no longer 12.** The
2026-12-16 reading is in the cell above and the pack counts are read from the files, not from here
— `FINAL-FINANCIAL-REVIEW-EVIDENCE.md` gained `GAP-1425` and `GAP-1426` that day. No
assistant may tick either, record either, or merge past either. These two gates are the whole of what
holds the `main` merge; the automated checks are a separate question and are measured at the head,
never quoted from a document.

---

## 2. Outside this container, by the owner's own boundaries

Each of these is blocked by something no amount of engineering here reaches. They are **not**
backlog and must not be re-dispatched to a lane.

**THIS SECTION AND §2.1 ARE THE REQUIREMENT-ID-KEYED HALF OF THE OWNER'S REGISTER.** The other half
is `OWNER-DECISION-PACKAGE.md`, keyed by decision topic, holding decisions engineering raised that
have no matrix row. Searching *that* file for a requirement id finds nothing — measured 2026-12-16 —
so a reader arriving with `P01-F7` or `P01-RP-5` in hand belongs here, and a reader asking "what
money decisions are outstanding" belongs there. Neither is a subset of the other and neither is being
merged into the other.

| id | what it needs |
|---|---|
| `GOV-120` / `P1-SEC-40` / #120 | a deployment. The deny rules are armed **in the repository** and proved on real Apache and nginx; arming is not deploying, and conflating the two is a recorded past error. The exposed database dump must not be accessed or imported. |
| `GAP-030` / `GAP-050` | owner authorisation **and** production access, to rotate `APP_KEY` |
| `P04-FIN-04` / `D-N40` | a restored production copy, which #120 forbids bringing here |
| `P01-G9`, `GAP-232` capture, `P2.5-G-03` capture (if it resolves to one) | human acceptance |
| `GOV-137` | the post-Phase-06 audit, which §1 of the directive stops |
| `P05-03` / `GAP-151` | an owner decision on a CI MySQL service |
| `P05-08` repoint | would change a live saved segment's membership **and** a public API key the shipped Flutter app reads. Resolved **additively** instead — `collected` and `retained` ship beside the order-value figure on five surfaces and the Flutter model parses all eight ledger keys. Do not repoint. |
| `J24` | the `FLOAT_PRECISION` caveat withdrawal. Its stated basis is measured-refuted (`$table->float()` emits a MySQL `double`; `2500000.49` round-trips exactly), and a caveat that overstates is its own trustworthiness defect — but it changes what a financial report claims about itself, so it belongs in the financial review pack (H2), not in a lane commit. |

### 2.1 The eight that are still `OWNER DECISION REQUIRED`, and what each needs

**Nine until `P01-LEDGER-OWN-05` closed later on 2026-12-13.** Its limb (b), `pint`, was the only
one left, and it was decided under the delegation against adoption: a repo-wide reformat moves
nearly every line in `app/` at once, the citation census measured 147 hard-stale citations in 104
test files and 1,364 in 112 documents *before* anybody reformatted, several ratchets are still keyed
on a line inside a REQUIRED CI job, and the whitespace would cost the human security reviewer their
signal. What would change the decision is written into the row so it is not re-argued from scratch.

**`J24` is NOT one of the eight and must not be dispatched to a lane, which is a correction to an
earlier reading of it, including mine.** The `MetricCaveat::FLOAT_PRECISION` wording looks like an
owner taste question and is not: the row's own *"what would settle it outright"* is
`SHOW CREATE TABLE orders` **on production**. If that column is a real `FLOAT` there, the error is
the control's (`999999.99` -> `1000000`) and a re-wording written today to the measured magnitude
would UNDERSTATE on the very column it describes. So the sentence stays byte-identical, in the
conservative direction, and the blocker is production access — §2's kind of boundary, not §2.1's.

Fourteen on 2026-12-13 morning, **nine** by the evening, eight after that. Five were resolved under the owner's
delegation and their rows say how: `P05-01` (`D-N43` answered and built), `P2.5-C-03` (the brand-hue
disposition ratified), `P06-04` and `P06-05` (re-termed, because their own measured fields already
said nothing waited on the owner) and `P04-P9-01` (re-cast by the fallback its own Next action
prescribed). The nine below are not backlog either — each needs something this container does not
hold, so **do not dispatch one to a lane**:

| id | what it needs, and from whom |
|---|---|
| `P01-F7` | **where an alert goes** — an address, a distribution list, a webhook or a paging account, with thresholds stated against it. Engineering's five parts are closed. A fabricated destination is worse than none, because it reads as alerting while delivering nowhere. |
| `P01-LEDGER-OWN-02` | the owner re-rates `D7`/`D-10` against the anonymous-HTTP retrieval finding and decides rotation order relative to deploying the deny rules |
| `P01-LEDGER-OWN-05` | **(b) the `pint` adoption decision only.** (c) is discharged, and the Phase 02 browser suite's fixture is ordinary engineering and is dispatched to Lane B. |
| `P01-LEDGER-OWN-08` | the owner states scrub vs purge and the notification decision; rehearsal needs a restored copy |
| `P01-LEDGER-OWN-09` | merchant rotation guidance, plus a read-only production access-log check |
| `P01-RP-0` | the whole #120 production sequence, in order, authorised |
| `P01-RP-5` | the true wallet balances, the COD collection record and the historical product costs. **No invented historical financial values** — the owner said so, and three live financial-integrity defects rest on real numbers nobody here has. |
| `P01-RP-6` | the owner's explicit acceptance of a revenue-affecting behaviour change. Human acceptance; the closeout says it "is not waived". |
| `P05-10` | **the decision half only, and it is now largely overtaken.** The owner's 2026-12-13 pricing ruling names `applied_discount_amount` as the authoritative monetary value, which is exactly the "no coupon figure can be made authoritative" blocker — so the report IS buildable and is dispatched to Lane H. What stays the owner's is the recorded `F134`/`F135` review itself. |

**Standing, and not negotiable by any lane:** no production deployment, no production migration, no
production credential rotation, no destructive production backfill, no second pricing engine, no
invented historical financial values, no weakening or quarantining of a test or a security control,
no fabricated human acceptance, no force-push, no history rewrite. WorkDo vendor boundaries hold
(`packages/workdo/`, first-party `LynomiaChat` excepted). Main integration is not authorization to
deploy.

---

## 3. Dispatched — eleven implementation lanes

One git worktree each, so no two `php artisan test` processes share a `storage/`. Each lane commits
locally and **does not push**; Lane L merges into `claude/admiring-goldberg-74e7u4`, the only branch
authorized to push.

| lane | worktree | assignment |
|---|---|---|
| A Foundation / security | `wt/a-foundation` | `P01-SEC-13` (prepared-not-applied migration; SQLite's type affinity is what hid it, so verify on a real MariaDB), Sanctum token lifetime without a new 401 on a client path, the work queue's engineering-ready hardening |
| B Merchant experience | `wt/b-merchant` | Phase 02 partials |
| C Premium merchant + Flutter | `wt/c-premium-flutter`, `wt-flutter/c-premium` | Phase 2.5 partials (33 of 52 verified), `P2.5-G-03` |
| D Storefront / themes / website / docs | `wt/d-storefront` | **`PRICE-006`** shopper price explanation across storefront, cart and checkout; `GAP-190`/`CUST-003` dynamic filters |
| E Catalogue / pricing / inventory / orders | `wt/e-catalogue` | **`PRICE-007`** remainder (`coupon_final_amount`, `user_coupons.amount`), `GAP-186` `PRICE-002` tier and price lists, `GAP-183`, `GAP-185`, `GAP-182` default clause |
| F Payments / refunds / integrations | `wt/f-payments` | Phase 04 payment, refund, COD and returns partials |
| G Marketing / loyalty / segments | `wt/g-marketing` | Phase 05 partials, `GAP-191` `MKT-005` VIP and referral tiers |
| H Analytics / reports / dashboards | `wt/h-analytics` | `P05-03`…`P05-06`, `P05-23`, `D-N35` (five defined metrics that reach no surface), `GAP-192` |
| I SaaS / Super Admin / platform ops | `wt/i-saas` | **`ADM-001`** command dashboard and decision queue, `GAP-232`, `GAP-195`, `GAP-198`, `GAP-199` |
| J Support / marketplace / IAM / compliance | `wt/j-support` | `P06-03` against `SUPPORT-001`…`005`, `GAP-197` fourth clause, `GAP-196` `MARKET-003` submission portal, `GAP-194` |
| K Laravel–Flutter parity | `wt/k-parity`, `StoreSyria_app98` | admin API parity, additively only; the Contract suite is blocking |

**Second batches, dispatched 2026-12-13 as each lane reported.** A lane that reports is resumed with
its context rather than replaced, so it keeps what it measured:

| lane | second batch |
|---|---|
| C | the Phase 06 OPERATOR surfaces it measured as the remaining design-system debt (`plans/*`, `marketplace/pricing`, `store/index`, `superadmin/dashboard`) plus `P06-01`, `P06-02`, `P06-06`. Phase 2.5 is **exhausted for merchant scope**, measured: the one merchant-scope candidate left, `product/list`'s `card-header-right`, is not dead markup — 38 CSS declarations across three stylesheets |
| D | the thirteen remaining Phase 03 rows: `P03-A-03`, `A-04`, `B-06`, `C-01`, `C-02`, `C-03`, `C-05`, `D-03`, `D-04`, `D-07`, `E-02`, `M0-01`, `MP-01` |
| I | `SAAS-001`, `SAAS-002`, `SAAS-007`, `OPS-001`. Its parked items stay parked and were right to be: `CTRL-003`/`J44` would invent the owner's five policy texts, `OPS-003`'s `D2` forbids picking a value |

**The Flutter repository is deliberately one merge behind.** Lane C's `4598467` is not merged, because
lane K holds `/home/user/StoreSyria_app98` with uncommitted work and `claude/admiring-goldberg-74e7u4`
is checked out there. Merging into a checkout a lane is working in is the corruption CLAUDE.md §3
records. It merges once lane K reports; the Flutter branch is otherwise exactly `origin/main`.

Added to the lanes after the first dispatch, each because nothing else would have found it: Lane B
the Phase 02 browser-suite fixture (`P01-LEDGER-OWN-05`); Lane H `P05-10`'s coupon-redemption
report, now unblocked by the owner's pricing ruling, and `D-N35`'s five surface-less metrics; Lane D
`GAP-190`'s dynamic filters; Lane E `GAP-186`'s tier and price lists; Lane J `MARKET-003`'s
submission portal; Lane G `MKT-005`'s tiers; Lane I `ADM-001`'s unreachable half. `J24` — the
`FLOAT_PRECISION` withdrawal — is reserved to the integrator for the financial review pack, because
it changes what a financial report claims about itself.

### 3.0 Third dispatch — 2026-12-13, when B, E and G ran out of their own families

Three lanes reported every row in their families discharged of ENGINEERING residual (B: 11 Phase 02
partials all parked on `D-29.7`, Arabic linguistic acceptance, `J53` or owner-reserved Flutter
response keys; E: every Phase 04 partial on an owner or acceptance residual; G: the Phase 05
marketing set). Rather than let three strong lanes idle, each was re-cut onto work no running lane
holds, with the slices written out so two lanes cannot build the same thing:

| Lane | Second slice | Why it is not a collision |
|---|---|---|
| B | `P01-G2`, `P01-G4`, `P01-G6`, `P01-LEDGER-SEC-32`, `P01-RP-2`, `P01-D2`, `P01-G10` | Phase 01 is the largest partial bucket (19 + 4 verification-incomplete) and lane A alone cannot finish it quickly. Lane A was told the same split in the same round and asked to say so if it had already started one of B's seven. |
| E | `P04-FL-02`, `P04-GOV-01`, `P04-P2-03`, `P04-P6-04`, `P04-P9-02`, `CHAN-001`, `P04-CH-01`, `P04-COD-01`, and the `PRICE-007` remainder (`coupon_final_amount`, `user_coupons.amount`) | The Phase 04 rows its first batch never reached; `P04-CH-01`/`COD-01` are verification-incomplete in the same family. |
| G | `GAP-188`, `189`, `192`…`196`, `199`, `231`, `232`, plus the aggregate matrix row `MEASURED, NONE VERIFIED COMPLETE` (the eighteen recovered MKT/ANA ids) | §3.1's twenty minus the five lane E closed, the one lane D holds, its own `GAP-191` and lane J's two. The aggregate row is marketing/analytics, i.e. G's own family. |

`P01-G5` and `P01-G9` were withheld from both Phase 01 lanes: `G5` is owner ruling `J53` whose
reconciliation is the integrator's, `G9` is human acceptance. The three recovered texts (1 GOV,
2 ARCH) that were never found stay unfound — a lane that invents one has made the register worse.

### 3.1 The twenty recovered requirements

`GAP-182`…`GAP-199`, `GAP-231`, `GAP-232` were recovered on 2026-11-16 and tracked in the gap
register but **never in the matrix**, so no lane reading the matrix finds them.
**THAT SENTENCE WAS TRUE WHEN WRITTEN AND IS NOW FALSE FOR NINETEEN OF THE TWENTY — MEASURED
2026-12-13 BY THE INTEGRATOR, AND THE DIRECTION OF THE ERROR IS THE DANGEROUS ONE: it reads as more
work than exists, so a lane acting on it would write a matrix section that is already there.** Every
requirement id these twenty rows name was checked against the `### ` headings of
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`. Thirteen are tracked by a section of their own
(`INV-006`, `PRD-002`, `PRD-005`, `ORD-008`, `PRICE-002`, `PRICE-006`, `CUST-003`, `SAAS-007`,
`CUST-005`, `OPS-002`, `SUPPORT-004`, `ADM-001`, `ADM-002`); `PRICE-004` and `PRICE-005` likewise;
`KYC-001`…`KYC-003`, `MARKET-001`…`MARKET-005` and `CTRL-001`…`CTRL-004` each have a section per id;
`CHAN-001`…`CHAN-004` are one **family-level group** section, which is why a per-id grep reports
three of them missing and is wrong; and `MKT-005` is traced under `P05-11`, which the
`P05-MKT-ANA` section states in as many words. **THE RESIDUE IS EXACTLY ONE: `GAP-198` / `IAM-003`.**
`grep -c 'IAM-003'` over the matrix is **0**, and `IAM-001`, `IAM-002` and `IAM-004` are absent too —
the matrix has **no IAM section at all**, so the whole family is invisible to any lane that reads it,
while `SAAS`, `KYC`, `OPS`, `CTRL`, `MARKET` and `SUPPORT` each have one. Handed to lane J, which owns
the IAM family, with the four recovered texts (`DECISION-ID-REGISTER.md:237-240`) and this head's
measurements: `OperatorTwoPersonApprovalTest` + `OperatorApprovalSwitchIsNamedTest` +
`IncidentStateMachineTest` → **54 passed, 423 assertions**. **The consequence for the figures is
separate and is the integrator's:** 19 of the 20 are now counted twice — once inside the matrix's own
population and again in the `Plus 20 recovered` adder — so the adder overstates the open population
by 19 rows and must be re-derived FROM THIS MEASUREMENT once the IAM section lands. It is a double
count being removed, **not** a reduction in scope, and it is written down here so that nobody reads
the smaller project-wide figure as one. **DONE 2026-12-13, LATER THE SAME DAY.** Lane j-support's
`IAM-001` … `IAM-004` family group landed, closing the residue, so the adder was re-derived to **0**
and the project-wide figure from 414/196 to **394 / 218 verified / 176 not** — the matrix's *Totals*
section carries the measurement verbatim and says in its own words that the smaller figure is the
double count going away. Five documents moved with it (`CLAUDE.md`, `PROJECT-STATE.md`, the closure
package, the owner brief and the matrix's own reconciliation table); `tests/Unit/Governance`
202 passed / 2,349 assertions. The gap register keeps all twenty rows: *tracked in the matrix* and
*`COVERAGE NOT ASSESSED` in the register* are different questions and only the first one moved. All twenty are
dispatched above. They were assessed from existing evidence on 2026-12-08
(`MASTER-PLAN-DISPOSITION-2026-12-08.md` §E) and that assessment is **not** repeated here — but its
evidence standard was *"the class exists"*, which is below the owner's completion standard, and
`GAP-188`/`PRICE-006` proves the gap: the register calls it built because `PriceExplanation` exists,
while the owner has since ruled the shopper-facing explanation must be built. So each lane re-reads
its own items against the completion standard rather than inheriting a verdict.

Promoting any of the twenty into the asserted matrix moves `MasterPlanTraceabilityCountsTest` with
it. That edit is Lane L's, once lane evidence lands, and it is deliberately not bundled into the
frozen #144 candidate.

---

## 3.2 The integrator's single figure pass — deferred on purpose, and what is in it

Every lane is told not to touch a status label or a counter, because two lanes moving one asserted
figure in parallel is how branches come to disagree about a number. The cost of that rule is a queue,
and this is the queue. It runs ONCE, after the last lane merge, not in the middle of nine open lanes:

1. **`PRICE-002` has no `###` section in the requirement matrix** while `PRICE-001` and `003`–`007`
   do — a requirement that reads as tracked without being tracked (`GAP-347`'s shape). Raised by
   lane E, which correctly did not do it: splicing one moves four ratcheted figures including
   CLAUDE.md §4's Phase 04 row.
2. **CLAUDE.md §3's `flutter test` figure is stale** — it reads 2,548 passed / 80 skipped; lane K
   measured the baseline before its own change at **3,195 / 80**, and 3,210 / 80 after. Same class as
   the figures §3 already warns about, and nothing asserts it.
3. **`P02-G5` (workspace UI preferences) needs a re-term, not engineering.** Measured here:
   `WorkspacePreferences` keys by employee id AND store id, `layouts/app.blade.php` reads it into
   `data-ss-rail` and the inline bootstrap restores the rail before the sidebar paints, so the
   shared-terminal defect the `Gap` field still describes is gone and the store is a database row
   rather than a browser slot. What the row calls the remaining half — "cross-device persistence" —
   is a **recorded design choice** in that service's own docblock (*"a merchant who collapses the
   rail on a laptop has said nothing about their phone"*), not an absence. Re-term with that
   reasoning quoted, or leave the status and correct the `Gap` field; either way the figures move.
4. **`P02-K8`** — lane K reports its engineering closed and the row now says in terms not to read its
   `PARTIALLY IMPLEMENTED` label as a brief. Same treatment as 3.
5. **The twenty recovered requirements** (§3.1) are promoted into the asserted matrix as lane
   evidence lands; that is what moves `MasterPlanTraceabilityCountsTest`'s published subset.
6. **The gap-register row count** is re-derived FROM THE ROWS once, after the last merge. Two lanes
   each adding one row on the same day each wrote "600 → 601" and the truth was 602; the count is
   never taken from a branch's claim.
7. Then `resync-traceability-summaries.py`, then `MasterPlanTraceabilityCountsTest` until green, then
   the four-suite ratchet set.

**THE PASS RAN ON 2026-12-13 AND SIX OF THE SEVEN ITEMS ARE DONE.** 1 (the `PRICE-002` section, spliced with the wholesale/segment, tier and channel limbs measured BUILT and markets NOT), 2 (CLAUDE.md §3's `flutter test` figure, replaced with *0 failed* and a deliberate refusal to quote a pass count, because the number moved several hundred between two measurements on the same pinned 3.47.7), 3 and 4 (`P02-G5` and `P02-K8` re-termed to `VERIFIED COMPLETE`, neither of them new engineering — both were engineering-closed rows whose stale descriptive fields had outlived their own later bullets), 6 (the register count re-derived from the rows: **605**) and 7 (the resync, then `tests/Unit/Governance` + `tests/Unit/Ci` at **492 passed / 13,100 assertions / 0 failed**). **Item 5 is measured and handed to lane J**, for the reason §3.1 now records: the promotion is one section, not twenty, and the figure consequence is a double count to remove rather than twenty rows to add. **Fourteen dependent figures moved across six documents, every one taken from a measurement rather than from arithmetic on the last one** — which is the rule the pass exists to keep, and the two reds that caught the one time I summed instead (`UnescapedOutputCensusTest`'s Blade count, and the brief's own scan) are the argument for it.

## 3.2b One measured instrument hole, handed to the lane that owns it

**`RowsCarryOneDecisionBulletPerFieldTest` CANNOT SEE A FIELD MARKER THAT CARRIES A QUALIFIER, SO
FOURTEEN ROWS CARRY TWO DECISION BULLETS OF ONE FIELD AND THE CENSUS COUNTS ZERO** (measured
2026-12-13 by the integrator; handed to lane B, which owns the gate). `bulletsOf()` keys on
`^- \*\*<Field>:\*\*` — an exact colon straight after the field name — while the document's own house
style also writes `- **Next action (superseded 2026-12-06):**`, `- **Responsible (restated
2026-12-06):**` and `- **Next action, UPDATED 2026-12-13 — …**`. Both directions are blind:

- **Zero.** `PRD-002`, `PRD-005` and `PRICE-007` read as carrying no `Next action`, and `PRD-005`
  and `SAAS-004` as carrying no `Responsible`. All five do carry them; each was checked by eye.
- **Duplicate, which is the direction that matters.** With the matcher widened to
  `^- \*\*<Field>[^*\n]*\*\*`, fourteen rows gain a second bullet of one field the census has never
  seen: `Gap` on `P04-CH-01`, `INV-006`, `PRD-002`, `PRD-005`, `P05-02`; `Next action` on `PRD-005`,
  `P05-11`, `P05-13`, `P05-14`, `P05-15`, `P05-16`, `P05-18`, `P05-21`, `P05-23`. `PRD-005` visibly
  has two, one dated 2026-12-06 and one *"(earlier, superseded in part)"*.

The parser was replicated exactly before any of this was believed — same heading regex, same
end-at-any-heading rule, same bullet pattern — and it reproduces **393 rows, Gap 288, Responsible
391, Next action 390** to the digit, which is why the widened figures (292 / 392 / 393) are trusted
too. **`MIN_ROWS_CARRYING` is separately slack by about sixty** on two of its three floors
(240/330/330 against those measured values), which is why three genuinely BROKEN markers earlier the
same day were invisible while the census passed; they surfaced only because `CHAN-001 … CHAN-004`'s
premise case happened to read *"actual size 0 matches expected size 1"*, and two of the three were in
censused rows.

**THE FOURTEEN PAIRS ARE THE WORK, NOT THE MATCHER.** Widening it reddens the suite until each pair
is collapsed into one bullet or declared in `DECLARED` with a reason established by reading both
bullets, and that file's own docblock forbids widening a safe set to clear a red run. **Do not raise
the floors while the matcher is narrow** — that would pin a figure wrong by fourteen rows. If lane B
does not take it, it falls to the integrator at the end of the integration.

**CLOSED — AND THIS ENTRY SAID THE OPPOSITE OF THE TRUTH FOR TWO DAYS, WHICH IS WORTH MORE THAN THE
FIX.** Re-measured 2026-12-15 by the integrator at the end of the integration, which is where the
paragraph above sends whoever reads it last. Every half of the hand-off has already been done — by
lane B, which owned the gate:

- **The matcher IS qualifier-aware.** `bulletsOf()` keys on
  `^- \*\*<Field>(?:[:,.;]|\s*[—(\-])[^*\n]*\*\*`, held in a named constant `FIELD_QUALIFIER`, so
  `- **Next action (superseded 2026-12-06):**` and `- **Responsible, UPDATED …:**` are all seen. It
  is a SAFE-SET inversion rather than a spellings list, and its own docblock says why a letter may not
  follow the field name: that is what keeps a hypothetical `- **Gap analysis:**` from reading as a
  `Gap` bullet, *"which a dangerous-spellings list would have let through"*.
- **The narrow matcher was KEPT, not deleted** — `narrowBulletsOf()`, used by exactly one premise
  case, because without it *"the widening above becomes an unfalsifiable claim: nothing would show
  that a plain colon is not enough"*. That is the revert-verification discipline applied to an
  instrument instead of to a fix.
- **The fourteen pairs are gone.** `DECLARED` now holds **two** rows, `P05-17` and `P05-19`, each
  with the quote its governing bullet must carry and a reason read off both bullets; the other twelve
  were collapsed into one bullet apiece. `test_no_row_carries_two_decision_bullets_of_one_field_outside_the_declared_set`
  passes against the widened matcher, which is the assertion this hand-off existed to make possible.
- **The floors were raised AFTER the widening, in that order** — `Gap` 240 → **280**, `Responsible`
  330 → **380**, `Next action` 330 → **380**, `MIN_ROWS` **340** — and the file records the ordering
  as the point: *"Tightening them while the matcher was still narrow would have pinned a figure wrong
  by fifteen rows, so the order mattered: widen, re-measure, then raise."*

**MEASURED, NOT INFERRED FROM A PASS:** `php artisan test
tests/Unit/Governance/RowsCarryOneDecisionBulletPerFieldTest.php` → **11 passed / 88 assertions**, and
the declared set was read out of the source rather than counted by eye.

**WHY THE STALE ENTRY MATTERED.** CLAUDE.md §4 names this failure class in terms — *"a confident,
specific, measured-sounding absence, which converts built work into a dispatch to build it again"* —
and it worked exactly that way here: an integrator looking for the last actionable engineering item
read this section, found a named instrument hole with a count and an owner, and was one step from
re-widening a matcher that had been widened and re-collapsing twelve bullets that were already single.
What stopped it was reading the instrument before believing the register. **A hand-off that names its
own fallback owner needs a closing line from that owner, or the fallback fires twice.**

## 3.3 The seven repository guards, measured on the integration head

Run on `468e7786e` (2026-12-13), so the final gate does not have to re-run them blind. The scripts
live in **`.github/scripts/`**, not `tests/Support/bin/`, and two of them take the REPOSITORY PATH
where the others take a base ref — `guard-no-env-files.sh .` and
`guard-composer-lock-integrity.sh .` against `origin/main` answer *"cd: origin/main: No such file or
directory"* and *"composer.lock not found at origin/main/composer.lock"*, which read like findings
and are an argument error. `guard-gate-f-containment.sh origin/main` is worse: it reports
*"Found only 0 migration files. Expected 200+. The scan is wrong, so this guard would pass without
checking anything. Refusing to pass."* — the guard catching its own blindness, which is the
behaviour to copy, not a defect in the tree.

| Guard | Argument | Result on `468e7786e` |
|---|---|---|
| `scan-secrets.sh` | `origin/main .` | **OK — no credential-shaped literals added in 4,911 changed files.** This is the run that was *killed at its background time limit* in an earlier session and left unmeasured; it does complete, it just takes far longer than a foreground limit allows, so background it and read the file. |
| `guard-gate-f-containment.sh` | `.` | exit 0 — 336 discoverable migrations across both trees, nothing dropped on rollback, `cod_collection_events` created by exactly one migration that verifies its own measured structure, 8 superseded drafts parked and non-runnable. |
| `guard-no-workdo-changes.sh` | `origin/main` | OK — no changes under `packages/workdo/` outside first-party modules. |
| `guard-composer-lock-integrity.sh` | `.` | `vendor/` matches `composer.lock` exactly; nothing crossing a major version. |
| `guard-test-isolation.sh` | `.` | OK — `phpunit.xml` pins the suite to sqlite `:memory:` and the bootstrap is wired. |
| `guard-no-new-root-uploads.sh` | `origin/main` | OK — no file added under `uploads/`. |
| `guard-no-env-files.sh` | `.` | exit 0 **with a warning**: the live `.env` remains reachable at `3c39c160:.env`. Accepted and deferred by the owner, OPEN and not fixed; the guard exits 0 deliberately so an accepted finding does not block development. |

**`flag-sensitive-diff.sh origin/main` exits 1, and that is the gate working rather than a defect.**
It answers *"This diff touches security-sensitive paths. Work through `.github/SECURITY-DIFF-REVIEW.md`
and add the line `SECURITY-DIFF-REVIEW: completed` to the pull request description"* — i.e. the exit
code IS §1's human item. Nobody should "fix" it, and a future reader should not record the branch as
failing a guard on account of it: it will exit 1 until a person works the checklist, by design.

## 3.4 Bounded residuals the lanes handed back, recorded so they are not lost

Each of these arrived in a lane's closing report rather than in a document, which is the shape that
disappears at the next context boundary. None is a blocker; each names what is left and why its lane
stopped there.

- ~~**`GAP-274`, the image boxes whose width is a VIEWPORT FRACTION** (lane D). Blog cards and
  collection tiles are all `w-full`, so a `sizes` figure for them cannot be read off a declared
  Tailwind width the way the five fixed boxes were. **The pipeline half is done** — those columns
  now have variants generated by `StorefrontImageVariantObserver` — so wrapping them needs only the
  figures, from a real-browser measurement rather than a markup read. A bounded next slice, not a
  defect.~~ **DONE 2026-12-15.** The slice was exactly as bounded as this entry says: five wraps,
  three constants, measured in Chromium at eight widths across all three themes, harness committed.
  The entry was right about the method and understated the result — the figures are NOT merely
  unreadable from the markup, they INVERT (608px at 640 against 352px at 768), so a `vw` estimate
  would have been wrong in the expensive direction on every desktop. See the `GAP-274` row.
- **A theme SETTING image is uncovered by decision** (lane D): a logo, favicon, hero or offer banner
  is a `settings` row, not a model, so there is no Eloquent event to hook and the observer cannot
  reach it. Recorded as a boundary rather than a gap.
- **`ImageVariants::WIDTHS` starts at 160**, so a 2.5rem icon is still over-served — by a known rung
  instead of by the merchant's original upload, which is the improvement that was available. A
  narrower rung changes the shared ladder pinned by `ImageVariantPathTest` and was not taken on one
  slice's authority. stylique's `width="18"` header icon is deliberately unwrapped for the same
  arithmetic.
- **`CitedMethodsExistTest` reports EIGHT findings in a lane worktree whose `vendor/` is a symlink**
  (lanes D and E, independently). All eight are vendor short-name collisions in payments/Xendit/Mollie
  files and one Phase 02 document — `ApiRequestor::remoteCall()`, `Payment::canBeRefunded()` ×2,
  `Invoice::getStatus()`, `ApiRequestor::httpClient()`, `Request::searchableColumnIndex()` ×2,
  `Request::proxy()` — and **the count did not move across either lane's commits**, which is how both
  established that none is in their diff. The fix is to qualify those citations, and it belongs with
  whoever next touches the payment gateways.
- **Two Flutter parity items need a NEW SERVER ROUTE and were reported rather than built** (lane K,
  correctly): membership tiers (`customer-segments/{id}/tier` is declared in `routes/web.php` inside
  the panel group and has no `api/admin` door at all) and the pick list (`order.pick_list` is a web
  GET returning a view, keyed on `?orders[]=`). Four sibling order documents exist on the web and the
  app has only the invoice. Adding a route is a public-API decision, not a parity chore.
  **DISPATCHED 2026-12-13 AS LANE M, and the "public-API decision" is DECIDED rather than deferred:**
  both endpoints are ADDITIVE `api/admin` routes that change no existing contract, and the web
  surfaces they mirror already ship, so under the owner's delegated product and architecture
  authority the integrator authorised building them. Brief: mirror each web handler's data and its
  refusals exactly, a Contract test per endpoint (that suite IS the Flutter contract and blocks CI),
  a Feature test per endpoint driving authorization in both directions keyed on the REASON, and the
  Flutter screens with navigation, AR-RTL/EN-LTR, light/dark and error handling.
  **DELIVERED AND MERGED 2026-12-13** (`5ada83016`, `9b95da8f0`, Flutter `49024ae67`). **THE LANE
  BUILT THREE ENDPOINTS, NOT TWO, AND THE INTEGRATOR ACCEPTS THE THIRD.** It added
  `GET api/admin/customer-segments` on its own judgement, having measured first that the string
  `segment` occurs in three files of the app's `lib/` and **in none of them as an identifier**, and
  that no `api/admin` segment route of any kind existed — so the authorised tier endpoint alone
  would have been *a screen whose only caller is a merchant typing a primary key*, which is exactly
  the "hidden or unreachable screen" the owner's completion standard names as not complete. The list
  door mirrors `CustomerSegmentController::index()` (shipped on the web since `MKT-004`), shares the
  same gate, store resolver and refusal sentences, reuses `Api\DashboardController::CustomerList()`'s
  pagination keys, and changes no existing contract, so it falls inside the same delegated authority
  that authorised the other two. Recorded as a decision rather than absorbed silently.
  **The tier WRITE door (POST) was deliberately NOT built, and that reasoning is kept:** the web
  handler records why a blank field means *"clear this"* there — the form is rendered with current
  values in it — so a phone omitting a key would reproduce the very defect `updateTier()` exists to
  correct, a merchant re-saving one field and silently taking a storefront label down. **That is a
  separate decision with its own refusal set and is the one residual this lane leaves.**
  **THAT RESIDUAL IS CLOSED (2026-12-15, `a67724222` + Flutter `96bc67c`), AND THE DECISION THIS
  PARAGRAPH RESERVED WAS TAKEN THE WAY IT FRAMED IT:** the door is a PARTIAL update keyed on `has()`
  -- key existence, not `filled()`, because `""` is how a merchant clears a benefit and `0` is a real
  rank -- so a key the request does not carry is not written and the defect named above cannot occur.
  The published-with-no-name invariant is checked on the MERGED state rather than the request, which
  is deliberately stricter than the web's `required_if`. 8 contract cases, 6 write-door authorization
  cases with a principal per gate limb, three reverted mutations each caught. **The Flutter half
  carried its own finding, found by this project's own guard rather than by review:** the controller
  wrote the server's refusal sentence into a field no view read, so five different refusals -- the
  permission, a foreign segment, a bad type, the invariant, a dropped connection -- all printed one
  generic *"could not save"*. `test/security/denial_not_empty_success_test.dart` calls that a log-only
  handler and its own docblock forbids widening the safe set to admit a new file, so the handler was
  made to report instead.
  **Two mutation findings worth carrying, because 31 green cases did not see either.** Nine mutants
  on the new `index()`; seven caught at once, **two survived the whole file**, both in that gate:
  dropping the OPERATOR limb left 31 green, because the only operator the list cases drove is
  spelled `super admin` and `User::creatorId()` compares `type` with a **case-sensitive `==`**, so
  for that spelling it answers the row's own id and the TENANT-OWNER limb admitted the operator
  instead — the reason-keyed refusal assertion reads identically either way; and dropping the
  tenant-owner limb left 31 green because every merchant those cases admit happened to hold
  `Manage Customer`, so the PERMISSION limb admitted them. A case that drives the principal **only
  each limb admits** now catches both. *A three-limb gate needs a principal per limb, or two of the
  three are unasserted while the suite is green.*
  **And the Flutter suite caught a real accessibility defect rather than the lane shipping it:** the
  new wave control measured `Size(320.0, 44.0)` against the `Size(48, 48)` guideline in all four
  locale/theme combinations, because `44.h` resolves to exactly 44.0 on the harness surface — *a
  `ScreenUtil` height passes on one device and fails the guideline on another*. Fixed to
  `kMinInteractiveDimension`, not suppressed. A second refusal (`fixed_header_above_list_shape_test`,
  80.1dp of list left at text scale 2.0 with a 300dp keyboard) was answered by **fully reverting**
  the file and moving the entry to a screen with no flexible child.

- ~~**`INV-001` / `INV-002` — the warehouse WRITE doors (`allocate`, `transfer`) are deliberately NOT
  published on the admin API, 2026-12-15.**~~ **PUBLISHED LATER THE SAME DAY, AND THIS ENTRY WAS
  WRONG IN THE WAY §4 OF `CLAUDE.md` NAMES.** It is kept whole below, because the correction is only
  legible beside it and because the error is the register's own rather than a lane's. Two things:
  **(1) the harness it asks for ALREADY EXISTED, for both doors** —
  `tests/Support/Security/bin/verify-warehouse-allocation-on-mysql.php` and
  `verify-warehouse-transfer-on-mysql.php` were in this repository when the entry was written, and
  `Api\WarehouseApiController`'s own docblock cited them BY NAME in the same change that wrote this
  paragraph; and **(2) the premise does not reach the conclusion** — a write door implements no
  concurrency, it calls mutators the web panel has used since `INV-001`, so what a new door adds is a
  gate, a store resolution, four coercions and nine sentences, every one of which the SQLite suite
  measures exactly as it measures the web twin's. Re-run on MariaDB 10.11.14 before the doors were
  declared: **18 checks / 0 failures** and **16 checks / 0 failed**, both exit 0, with the row lock
  observed blocking, the conditional decrement affecting zero rows behind a committed writer, the
  derived default never rising, and the unsigned column never storing a negative. **This is exactly
  the shape `CLAUDE.md` §4 warns about** — *a confident, specific, measured-sounding absence, which
  converts built work into a dispatch to build it again* — and it was written by the session that had
  just avoided the same trap on §3.2b, about a hole that had already been fixed. The lesson that
  survives: an entry naming an artefact as missing must name the path it looked at. What IS still
  unpublished, and this part is a real scope decision: **no stocktake and no adjustment**, both of
  which change `products.product_stock` — how many units exist rather than where they are — and are
  therefore a stock business rule and an owner decision.

  **2026-12-15 — THAT LAST CLAUSE IS SPENT: THE OWNER TOOK THE DECISION AND BOTH DOORS ARE
  PUBLISHED.** *"Implement stocktake and stock adjustment in Laravel and Flutter using the existing
  warehouse business rules, permissions and audit history."* The clause above was a correct
  reservation and it is recorded rather than deleted, because a reader who finds
  `GET api/admin/stocktake`, `POST api/admin/stocktake/count` and `POST api/admin/stocktake/adjust`
  needs to know which kind of change put them there — an owner ruling, not an engineering judgement.
  **And the sentence's own premise stayed true throughout, which is why the build was small:**
  `products.product_stock` IS changed by these two writes, and nothing new changes it.
  `Api\StocktakeApiController` holds not one stock write and not one sentence of its own — the gate
  is `StocktakeController::permits()` (the web twin's, promoted to `public static` so the limb ORDER
  lives in one place), the writes are `ProductStockService::applyCountedStock()` and `::adjustStock()`,
  the vocabulary is `StocktakeOutcomes`, the history is `StockCorrections` with the panel's own event
  tokens, and the figures are `InventoryFigures::forLine()`. All of those shipped with the web panel
  on **2026-12-06**; `api/admin` declared no stocktake route at all until this change, measured by
  `route:list --path=api/admin/stocktake` returning nothing before and three after. **The two new
  outcomes are gate outcomes rather than stock outcomes** — `NOT_AUTHORISED` and `NO_STORE`, needed
  because a refusal travels in the same envelope as a success on this API and `outcome` is the only
  discriminator — and both reuse the panel's existing Arabic sentences.
  **Evidence:** `Inv003StocktakeApiContractTest` 14 cases / 113 assertions,
  `Inv003StocktakeApiDoorTest` 21 / 150, three new `AdminApiCensusVerdictCoverageGateTest`
  declarations, manifests 106 → 109 endpoints and 228 → 231 routes; repo B's screen, sheet,
  controller, repository and model with 16 + 22 + 8 widget cases and the client contract 105 → 108.
  **Gap (b) of `P04-P4-02` is thereby closed in full and that row's status does not move** — gap (a)
  (`INV-007`'s override door, `J170`) is still an owner decision about stock accounting, and it is
  the only thing holding `PARTIALLY IMPLEMENTED` there.

  **WHAT THE INDEPENDENT AUTHORIZATION REVIEW FOUND, AND THE TWO FIGURES IT GOT WRONG** (the
  `tenant-authz-reviewer` agent, read-only, given five priority questions and told its findings would
  be CHECKED BY MUTATION rather than accepted — which is the only reason this paragraph can separate
  the three halves):

  * **Clean, and verified rather than taken on trust:** all four caller-controlled ids are stopped by
    a named store-predicated query (`{product}` and `variant_id` by `totalFor()`, both warehouse ids
    by `ownsWarehouse()` on each end BEFORE the transaction opens); `stateAfterWriting()` returns
    nothing `GET api/admin/warehouses` does not already hand the same principal; `data.outcome`
    inherits the service's deliberate ambiguity **because of the limb ORDER** — `ownsWarehouse()` is
    asked before the default-warehouse check, so `REFUSED_DEFAULT_WAREHOUSE` can only ever fire for
    the prober's own default, and a reversed order there WOULD make it a weak oracle; `$product` is a
    method argument, so a posted `product` key cannot move it; there is no route-model binding
    anywhere in the repository (`Route::bind('storeSlug')` only), which matters because a typed
    `Product $product` would have been the S19 shape — `Product` carries a `StoreScope` and is not in
    `scoped_models`. The platform operator CAN set and move any tenant's allocations: re-verified
    here rather than assumed, and it is web parity, not a widening — the API calls
    `WarehouseController::permits()` itself rather than copying it, and `OperatorCapabilityMap`
    contains no warehouse or stock entry for either surface (measured: 0 hits).
  * **FINDING 1, CONFIRMED BY EXECUTION AND THE THIRD INSTANCE OF ONE HAZARD CLASS IN ONE SESSION.**
    `tests/Feature/Security/AdminApiCensusVerdictCoverageGateTest` went **red in exactly the two
    cases named** — `livePaths()` keys on `$route->uri()` with no method, so each new POST is a
    separate undeclared path and the derived-figure assertion was off by exactly 2. A BLOCKING gate,
    in a directory outside this slice's natural test set, reddened by a change that touches no file
    in it: the same shape `CLAUDE.md` §3 records for `tests/Feature/Tenancy`, for
    `UnescapedOutputCensusTest` and for `J21CourierReturnDoorCensusTest`. Fixed by DECLARING both
    doors with their three principals and a dated reason, never by relaxing the gate — 10 passed /
    253 assertions. The same file also held a **fourth copy of the retracted "READ ONLY by decision"
    argument**, in neither the diff that retracted it nor anything that asserts prose; corrected in
    place with the old text quoted.
  * **FINDING 2, MECHANISM CONFIRMED AND BOTH FIGURES WRONG — which is why a review is checked and
    not applied.** `WarehouseStringsAreTranslatedTest::translatableStrings()` matches `__('literal')`
    only, so promoting the refusal sentences to `public const` took them out of the ratchet silently.
    The review said the census fell *"62 → 58"*; **measured, it finds 82, and SIX of the seven
    constants are invisible, not seven** — `REFUSED_NOT_INSTALLED`'s value is also written as a
    literal elsewhere in the same file, which is precisely why a spot-check of one constant would
    have read as clean. Nothing was untranslated (all six were in both language files), so what had
    gone was the ratchet alone. Fixed by reflecting every `REFUSED_` constant into the set — a
    safe-set fix, so a NEW constant joins by existing rather than by being remembered — and the
    anti-vacuity floor raised **50 → 80**, because a floor 32 below the real figure could not notice
    six strings leaving. Proved by deleting one Arabic entry: red, with the sentence named. 5 passed.
  * **The one coverage gap worth a case, and the mutation that settles it.** No write case named
    another tenant's `store_id`; that limb was driven on the READ door only. Added, and measured:
    replacing `forPrincipal()`'s ownership intersection with a bare `where('id', $asked)` reddens
    **only** the new case — the other 21 stay green, every one of them naming a store its own
    principal owns. **The review's reasoning for the case was itself refuted by mutation**: it said
    posting `store_id` in the BODY as well as the query was the discriminating shape, and
    `query('store_id') ?? input('store_id')` left all 22 green, because the query value is present
    and `??` never falls through. The docblock now carries both the claim and its refutation.
  * **Hardening taken:** `outcome` added to `RedactsApiLogFields::LOGGABLE_TEXT` — omitting it was
    the WORSE option, not a smaller good, because the omission form carries the length
    (`[omitted:string(25)]`), so the refusals were already distinguishable by how long their names
    are while the reason itself was unreadable; the sentence is logged via `message` already. A zero
    `warehouse_id` case added, pinning that `0` is refused by OWNERSHIP and not by the coercion,
    which is the distinction a tidy-up to `AdminApiStore::integer()` would silently invert.
  * **Declined, with reasons:** no throttle (consistent with every sibling door, and the refusal
    design gives nothing to enumerate); `available()`'s unmemoised `Schema::hasTable()` calls
    (pre-existing and identical on the web twin). **Recorded as pre-existing, NOT introduced here:**
    `WarehouseInventory::transfer()` resolves `$defaultId` OUTSIDE its transaction, so a concurrent
    change to which warehouse is default could make a transfer treat a non-default as the default —
    bounded today by `breakdownFor()` keying on a single `$defaultId`, out of this change's scope,
    and flagged here so a later reader does not attribute it to the write doors.

  **AND THE DEFECT THE REVIEW DID NOT FIND, WHICH ITS OWN ASIDE LED TO.** The review noted in
  passing that the `api` middleware group has no locale middleware and concluded the Arabic entries
  therefore *"matter for the web twin"*. Followed up and measured, the conclusion was too kind: the
  door BESIDE these (`INV-002`'s stock holds) answers the same caller in Arabic, through its own
  `locale()` resolver, so the warehouse doors were not merely unlocalised — **they were less capable
  than the door next to them on the same API**, and the Flutter write sheet shows the server's
  sentence verbatim, so the English reached the screen. Ten sentences now go through one
  `phrase()`, which translates with `AdminApiStore::locale()`. **The resolver was PROMOTED rather
  than copied**, and that was not tidiness: its original docblock records a mutation that SURVIVED
  because a second reader of `users.language` silently did the same job, so a copy in the second
  controller would have recreated exactly that. The English sentence IS the translation key
  (`ar.json` is keyed by English text and `APP_LOCALE=en`, both asserted in the contract case rather
  than assumed), so the web panel is untouched. Proved by mutation: drop the locale argument and the
  new case fails naming the language.

  **FOURTH CENSUS OUTSIDE THE SLICE SET, SAME SESSION.** The Unit gate then went red at 1 failed /
  10,579 passed on `ProductLineKeySpellingCensusTest` — `stateAfterWriting()`'s payload added one
  `'product_id' =>` and one `'variant_id' =>`, moving a figure quoted in two docblocks. Corrected by
  re-measuring, and **in ONE PASS over all six keys, which is that docblock's own standing
  instruction and the fifth time it has mattered**: the ratchet stops at the first mismatch, so the
  failing run named `product_id` alone while TWO keys had moved (`product_id` 217 -> 218 in 82 -> 83
  files, `variant_id` 101 -> 102 in 42 -> 43). Correcting only the named key would have gone red on
  the next run. ~~The four censuses that fired this session~~ **SIX, AND THE LAST TWO ARRIVED
  AFTER THAT SENTENCE WAS WRITTEN, WHICH IS THE SENTENCE'S OWN LESSON AT WORK.** The Feature slice
  then reddened `WarehouseApiDoorTest`'s surface premise — the FIFTH copy of the retracted "READ
  ONLY is a decision" argument and the only ASSERTED one, found by running the suite rather than by
  reading — and `Inv002StockHoldReleaseDoorTest`'s request-parameter census, which reported that
  `query('lang')` had DISAPPEARED when promoting `locale()` moved its reader out of the single file
  that census scanned. **That one is the most instructive of the six, because the obvious fix is the
  wrong one:** shortening the expected list to the three remaining keys would have PASSED, and would
  have left the `lang` reader uncovered in a file nothing there scans — a census keyed on one file
  cannot tell *"no longer read"* from *"read somewhere I do not scan"*. Widened to both files
  instead, and proved load-bearing by planting a `query('ui_locale')` in the newly scanned file: red.
  So the six are `AdminApiCensusVerdictCoverageGateTest`, `J21CourierReturnDoorCensusTest`, the
  warehouse translation census, `ProductLineKeySpellingCensusTest`, the surface premise and the
  request-parameter census — and **NOT ONE of them was in a file this change edited**, which is the
  whole argument for running the blocking suites on the settled tree rather than a per-slice subset.

  **FINAL STATE, ALL ON ONE TREE:** Unit 10,580 passed / 1 skipped / 0 failed / 399,914 assertions;
  Contract 189 passed / 1,552 assertions; Governance 202 passed / 2,356 assertions; Feature
  Commerce+Security+Merchant **15,269 passed / 0 failed / 228,016 assertions**. That last total is
  UNCHANGED across the fix — 2 failed + 15,267 passed = 15,269 — so a reader comparing totals alone
  would see a suite that had never been red, which is `CLAUDE.md` §3's own warning arriving in the
  paragraph recording it.

  The superseded entry follows.

- **`INV-001` / `INV-002` — [SUPERSEDED, see above] the warehouse WRITE doors (`allocate`,
  `transfer`) are deliberately NOT published on the admin API, 2026-12-15.** The two READ doors are built and the app calls them
  (`GET api/admin/warehouses`, `GET api/admin/warehouses/stock`; `P04-P4-02` gap (b)). The two MOVE
  doors are not, and the reason is a property of this repository's test environment rather than of
  the feature: `WarehouseInventory::allocate()` and the transfer path rest on `lockForUpdate()`,
  which **compiles to nothing on SQLite** (CLAUDE.md §1, measured), so no Feature or Contract test
  here can fail for the concurrency guarantee a published stock-move door would rest on. The web
  panel's equivalents run against MySQL, where the lock is real.
  **WHAT IT WOULD TAKE, stated so the next reader does not have to re-derive it:** a real-engine
  harness under `tests/Support/Security/bin/` in the shape of
  `verify-coupon-redemption-cap-on-mysql.php` — concurrent allocations against one warehouse row,
  asserting that the sum never exceeds the source figure — plus that file's own lesson applied
  before anything is written: **the lock goes on the COUNTS the decision rests on, and the snapshot
  is pinned by whatever the caller read FIRST**, so `lockForUpdate()` on the warehouse row followed
  by plain reads of its allocations is the shape that wrote 8 of 1 in that harness. `apt-get update`
  then `apt-get install -y mariadb-server` brings an engine up in this container (CLAUDE.md §3), so
  this is not environment-blocked — it is unbuilt, and bounded.
  **WHY THIS IS A RESIDUAL AND NOT A GAP IN THE JOURNEY.** The merchant journey §04-B asks for is
  *knowing where the units are*; the web panel keeps the MOVE. A phone that can read the breakdown
  and not move stock is a coherent surface, which is why the reads shipped alone rather than waiting
  for an engine harness. If the writes are later built, `FlutterEndpointManifestTest`'s count moves
  again and its docblock is where that delta belongs.

## 3.5 The five handed-back residuals, each with its disposition

Written 2026-12-13 by the integrator so that §3.4 is not read as five open items. Three are
**deferred with their reason**, one is **refuted by measurement** and one is **dispatched** (above).

- **`CitedMethodsExistTest`'s eight findings DO NOT REPRODUCE on the integration head, and the
  probable cause is the instrument's environment rather than the citations.** Re-run on
  `claude/admiring-goldberg-74e7u4` in a worktree with a REAL `vendor/` directory: **8 passed, 53
  assertions, 0 failed**, including its own detector case (`the detector fires on an absent method
  and not on a present one`), so the census was live and found nothing. Both lanes that reported the
  eight were in a worktree whose `vendor/` was a SYMLINK to the shared one — the same configuration
  lane J measured as making PHP resolve `App\*` and `Tests\*` from a different lane's tree
  altogether. Every worktree now carries a real directory (checked, all eleven). **So the eight
  citations are NOT qualified**, deliberately: qualifying a citation to satisfy a finding that does
  not reproduce is speculative work, and if the finding returns on a clean tree it should be
  measured again rather than inherited from this paragraph.
- ~~**`GAP-274`'s viewport-fraction image boxes: DEFERRED, bounded, with the reason.**~~ **CLOSED
  2026-12-15, and the deferral's own reasoning is what made it cheap to close.** It named the
  instrument (a real-browser measurement, Playwright and Chromium both resolving here), the reason a
  markup read would not do, and the fact that the pipeline half already shipped — so the slice was
  three constants and five wraps rather than a feature. **One thing it did not anticipate:** the
  first measurement run produced no table at all, because `themes/` lives at the project root and
  `artisan serve` therefore served no theme CSS and no runtime Tailwind, which would have given a
  plausible, monotonic, entirely wrong ladder had the harness not gated on a grid computing as a
  grid. `ln -sfn ../themes public/themes` is recorded in the harness command for that reason. This
  was the last item on this list that was engineering rather than an owner decision, a human
  acceptance, production access or a provider credential.
- **The theme SETTING image: a BOUNDARY, not a gap.** A logo, favicon, hero or offer banner is a
  `settings` row rather than a model, so no Eloquent event exists for an observer to hook. Recorded
  as decided, and it stays decided: reaching those would mean a different mechanism, not a wider
  observer.
- **`ImageVariants::WIDTHS` starting at 160: DEFERRED on the merits, not for want of authority.** A
  narrower rung changes the shared ladder pinned by `ImageVariantPathTest`, i.e. every generated
  variant of every image, to stop over-serving a 2.5rem icon by one rung — the icon is already served
  from a generated variant rather than the merchant's original upload, which was the improvement
  that mattered. The integrator holds the authority to change it and is choosing not to on that
  arithmetic.

## 3.6 Cross-lane hazards lane J measured, and what was done about each

- **A worktree `vendor/` that is a SYMLINK makes PHP resolve `App\*` and `Tests\*` from another
  lane's tree.** Lane J found its own worktree pointing at the shared `/home/user/syriastore98/vendor`
  and PHP resolving classes from `/home/user/wt/d-storefront`; it replaced the symlink with a
  hardlink tree (`cp -al`) without touching the shared vendor. **All eleven worktrees re-checked by
  the integrator: every one is a real directory.** This is also the most likely cause of the eight
  citation findings above, which is why that paragraph calls them unreproduced rather than fixed.
- **Importing a mutation roster ran a full mutation pass against the working tree.** Lane J counted
  16 unguarded rosters; the integrator measured **21** on the merged tree (five more arrived with
  later merges) and guarded every one, proving both directions on a real roster: import leaves `git
  status` byte-identical and the roster's constants still importable, and the same roster run for
  real is 7 mutations / 7 caught / exit 0.
- **`app/Helper/helper.php` cited `StoreController.php:1726-1735` with a bare filename** and meant
  the VENDORED `Workdo\Marketing` controller; `app/`'s own `StoreController` holds no
  `Password::defaults` at all, so a reader checking the claim in the obvious file concludes it is
  false. Re-pointed to `::domainsetting()` and `::index()` by method and package path.
- **`tests/Feature/Security` and `tests/Unit/Governance` are in no lane's per-slice set**, which is
  how two operator routes arrived unmapped eight days apart and how a citation to a non-existent
  method survived two green confirmation runs. Both belong in the standard slice set for any Phase 06
  lane, and §4 below now says so.

## 3.7 The independent authorization review of the three new `api/admin` doors

Run on 2026-12-13 against `CustomerSegmentTierApiController` (list + tier detail) and
`OrderPickListApiController`, because CLAUDE.md §6 requires it for *"any handler that reads an id
from request input"*. **Verdict: no cross-tenant hole, no request-derived target, and no code change
recommended.** The eight shapes were each checked against source rather than against the docblocks:
no `if (! auth(<guard>)->user()) { $id = $request->... }` on any guard; every tenant comparison in
SQL (`CustomerSegment::forStore()`, `PickList::forOrders()`, both `PackingSlip` lookups); `store_id`
from the query string able only to SELECT among owned stores; the operator limb first and an operator
who named no store refused rather than defaulted to store `1`, with a decoy tenant burning id 1 so
the two numbers cannot collapse; a mixed-tenant `orders[]` wave refusing with a `refused` COUNT that
is not an existence oracle, since a non-existent id and a foreign id each contribute exactly 1; no
customer rows on either payload; both permission names seeded AND granted, so neither limb is a dead
check; every refusal HTTP 200 + `status: 0`, so no new 401 reaches the Flutter app; and both paths
read-only. It also checked a second-order question the lane had not claimed — `Customer` *is* scoped,
so `customers_count` could have been silently ANDed to zero — and found the scope and the explicit
predicate agree for every principal.

Three findings, all comment-level. Two are taken, in `1049c493a`:

| | Finding | Disposition |
|---|---|---|
| F1 | `routes/api.php` gave a FALSE mechanism: *"Laravel matches the static `customer-segments` ahead of any `{slug}` pattern regardless of order"*. `RouteCollection` matches in **registration order**. | **Corrected.** The conclusion holds for a measured reason instead: of the **82** routes the file registers before the admin group, **every one is a `Route::post`**, so no earlier declaration can match a GET at all. Written as a fact about the file's contents, not a property of the router — a single storefront `Route::get('{slug}/...')` above the group would shadow all three doors, and the door tests could not see it, because they filter `Route::getRoutes()` on the exact URI and so pin the declaration rather than the absence of a pattern outranking it. |
| F3 | `AdminApiStore` claimed *"this class is never weaker"*. | **Qualified.** Too strong by one principal, now named in the docblock: a **staff member** with an empty `current_store` is refused by the web twin, whose fallback keys on `created_by = <their own id>` and so owns no store, and is SERVED by limb 3, which keys on the EMPLOYER. A widening within one tenant, of data they hold the ability for and can reach on the web by selecting a store — not a hole, but not "never weaker". Where it genuinely is narrower (the operator; `current_store` accepted only after the ownership query) the sentence now says which. |
| F2 | `AdminApiLog::terminate()` writes the **entire JSON response body** to the `API_log` channel, and `RedactsApiLogFields::scrubbedResponseBody()` redacts by key name with no size cap — so up to 25 `customer_segments.name` values, and the wave's SKU names and order references, land in the log. | **CLOSED 2026-12-14 on the owner's ruling** — *"use safe, bounded, allowlisted API logging without sensitive response bodies"*. `RedactsApiLogFields` now INVERTS the set: `logSafeFields()` logs a value only when its key is on the allowlist (machine-generated structural tokens — ids, pagination, counts, enumerated outcomes, timestamps), so an unknown key is omitted BY DEFAULT; the credential denial stays on top of it, so a credential key is still named `[REDACTED]` rather than dropped as unknown. Three bounds where there were none: 4096 bytes a line with the truncation stated in the line, 5 described members a collection with the TRUE size reported, and no decode above 256KB. Narrowed on BOTH legs, since the same material travels on the request of every create/update door. **The emission is not removed or made conditional** (`.github/SECURITY-DIFF-REVIEW.md` Q4/Q5) and now carries MORE: route, method, HTTP status, envelope status and message, the principal's guard and row, the duration, and every collection's size. Measured in `tests/Feature/Security/ApiLogPayloadBoundaryTest` (13 cases, both directions, the 25 segment names and the wave's SKUs included); `CredentialSinksTest` updated to assert the stronger behaviour rather than the denylist. **What remains for the human:** retention and access on `storage/logs/api-*.log` itself, which is §3.23's second question and not an engineering one |

The review's third citation — `OrderPickListApiController`'s *"narrower than the web twin's own
guard"* — is **left as written**: read in context it is scoped to an operator who has chosen no
merchant, and for that principal it is narrower. Applying a reviewer's list mechanically would have
replaced a true sentence with a hedge.

### 3.7b The same review on the two warehouse READ doors — 2026-12-15

Run against `Api\WarehouseApiController` (`index`, `stock`) before the commit, for CLAUDE.md §6's
reason. **Verdict: no authorization or cross-tenant hole, and no change to the authorization path.**
Checked against source: `product_id` and `page` are filters INSIDE a set `Product::where('store_id',
$resolved)` has already bounded, never predicates; all three query sites name `store_id` explicitly and
none relies on a global scope (`Product` and `ProductVariant` are in no `scoped_models` list, so there
is no scope to rely on — the handler's own `where` is the whole control, for every principal including
the operator); `Customer` and `DeliveryBoy` extend `Authenticatable` and not `User`, so `instanceof
User` cannot be satisfied by either even before `custom.auth`'s per-tokenable-class login is
considered; every refusal is HTTP 200 + `status: 0`, so no new 401 reaches the shipped app; and
`RedactsApiLogFields` omits `name`, `address`, `sku`, `label`, `warehouse_id` and `total` by allowlist
default, redacts `code`, and lets only structural keys through.

**BOTH FINDINGS WERE IN THE TESTS, AND ONE OF THE TWO WAS REFUTED BY RUNNING THE MUTATION IT
PREDICTED.** The pair is the useful record:

| | Finding | Disposition |
|---|---|---|
| A1 | The operator case cannot isolate limb 1: `makePlatformAdmin()` writes the canonical lowercase `super admin`, for which `creatorId()` returns the user's OWN id, so limb 2 admits it and a mutation deleting limb 1 would survive. | **REFUTED on the consequence, and the reasoning was right.** The mutation was run: deleting limb 1 leaves all 15 cases green and **no test can do better**, because `MerchantPermissions::names()` has its own operator limb and answers `[WILDCARD]` — so limb 3 admits the operator too and limb 1 is a short-circuit, not a distinct authorization decision. A case claiming to pin it would be claiming a behavioural difference that does not exist. Written into the test's docblock as a measured result, with the `'Super Admin'` spelling kept for what it DOES pin: that spelling is admitted at all, which limb 2 refuses. |
| A2 | The permission limb is never driven in the ADMITTING direction: `makeMerchant()` writes `admin`, so limb 2 admits the merchant before `MerchantPermissions::allows()` is reached, and the only case touching limb 3 expects a refusal. | **CONFIRMED and fixed.** Forcing limb 3 to refuse left all 14 original cases green. `test_each_gate_limb_is_driven_by_the_principal_that_alone_admits_it` adds permitted staff of the owning store — the principal only limb 3 admits — and now reddens on that mutation: **1 failed, 14 passed**. It also pins the STORE ARGUMENT, which nothing else did: a door passing `0` or the wrong store would refuse that principal while every other case stayed green, and store-before-permission is the ordering this door exists to get right. |

Four smaller ones taken: the no-token case keyed on **401 + `Unauthenticated.`** instead of
`assertNotSame(1, status)`, which a 404 or a 500 also satisfied; the driver token drives both doors;
`permits()`'s docblock now carries the precondition `public` turned into a contract (limb 2 says
nothing about `$storeId`, so call it only with a store already bounded to the principal); and the
private `integer()` collapsed onto `AdminApiStore::integer()`, whose own docblock had predicted the
second copy. One prose correction: *"no money travels on either door"* was scoped to `data` while the
sentence claimed the whole body — `ApiResponser::success()` puts `max_price => 0` on **every**
envelope on this API — so the absence is now asserted over the raw body AND the platform's constant is
pinned, which is what the Contract suite's 1,456 → 1,468 assertions buy at an unchanged 182 cases.

**THE REVIEW ALSO CORRECTED THE BRIEF IT WAS GIVEN**, which is worth recording: the service is
`App\Services\WarehouseInventory`, not `App\Services\Inventory\WarehouseInventory`. The
controller imports it correctly; the wrong path was in the question, not the code.

## 3.7c The same review on `GAP-366`'s refund-screen variant read — 2026-12-16

Clean on all three axes: no cross-tenant read, no caller-supplied identifier reaching a predicate, no
role or permission widened. The review nevertheless returned **five findings, four of them about the
evidence rather than the code**, and the fourth is the one worth the space.

1. **`GAP-366`'s register cell said "Driven RED FIRST, three cases"; the file holds four.** The cell
   went stale by the change that was citing it: the fourth case exists *because* a store-predicate
   mutation proved the first three did not cover it, so the figure was wrong in the direction that
   understates the evidence.
2. **An operator-visible cost was undisclosed.** The variant lookup now requires the row to belong to
   the order's store, so a platform operator reading a refund screen sees the product name instead
   of the variant name where the two disagree. Correct, and previously unstated.
3. **`ProductVariant`'s scope mechanism was misstated** in the `GAP-366` comment and the register:
   the model carries **no `StoreScope` at all** (absent from `config/tenancy.php` entirely;
   `getGlobalScopes()` answers `[]`), where `Product` carries one that short-circuits and answers
   `[StoreScope]`. Same conclusion, different mechanism — and the wrong mechanism sends the next
   reader to check the wrong thing.
4. **The ratchet could pass with the predicate deleted.** `BareKeyProductReadClassificationTest`
   pinned the disposition on four separable needles, two of which were the predicates themselves.
   Delete the store predicate and rewrite the sibling `Product::where(...)` as
   `Product::query()->where(...)` and the needle set is still satisfied — **reproduced, not
   reasoned**: with both changes applied the old three-needle version reported *1 passed, 114
   assertions*. Replaced by a single chain needle over the whole statement, whitespace-normalised,
   which is RED in both removal scenarios and names the missing chain. Restored: 1 passed / 113
   assertions, one fewer needle carrying strictly more.
5. **A drift warning was suggested and taken.** When the order names a variant the predicate cannot
   resolve, the screen now logs it rather than silently showing the product name — with its row added
   to `P01-OBSERVABILITY-INVENTORY.md`, whose `warning` heading was **re-derived to 461**, not
   adjusted by one, because that test's own message forbids adjusting by the difference.

All five actioned in `1fdc3f420`. Post-fix: `tests/Unit/Tenancy` plus the two named cases **52 passed
/ 12,584 assertions**; `tests/Unit/Governance` + `tests/Unit/Security` **679 passed / 1 skipped /
51,183 assertions, exit 0**.

**The cost of finding (5) is recorded because it bit the same session.** That log line's context keys
reddened `tests/Unit/Metrics/ProductLineKeySpellingCensusTest` — a census in the one directory the
change's own verification did not run — and the red was then **misattributed to another lane** on the
ground that the lane's commits had last touched the census file. `git show 1fdc3f420 -- app/` settled
it: the keys came from this change. **"Who last touched the test" is not "who moved the number."**
Fixed in `65ccf4523` by re-censusing all six keys with the census's own token definition rather than
by arithmetic.

---

## 3.8 Fifth dispatch — 2026-12-16, under the owner's final engineering-completion directive

Five lanes, each in its own worktree under `/home/user/wt/`, each on its own branch from the
integration head, dispatched after a census established that **no `PARTIALLY IMPLEMENTED` or
`IMPLEMENTED — VERIFICATION INCOMPLETE` row carried an independently executable engineering
residual that a running lane did not already own**. That census is the reason the dispatch is
five lanes and not fifteen, and it is recorded here rather than in a report because the next
account will otherwise re-run it:

* All 23 `IMPLEMENTED — VERIFICATION INCOMPLETE` rows were read. Of those, the five whose own
  evidence bullets say the verification is DONE (`P04-CH-01`, `P05-18`, `P05-21`, `SAAS-005`,
  `CTRL-001`) had **already been put to their own evidence** by the 2026-12-16 row-promotion pass
  (`69a187b8d`, "Thirty-two rows put to their own evidence; one promoted"). Re-reading them would
  be the re-audit the directive forbids. The other eighteen are held on human acceptance, an owner
  decision, a sandbox credential or production.
* All 112 `PARTIALLY IMPLEMENTED` rows were read by their LAST `Next action` bullet (111 when the
  pass was taken; `P2.5-A-03` joined them on 2026-12-17 and its residual is a capture pass, not a
  human gate). Twenty-two
  survived a keyword filter for human/owner/production markers; **every one of the twenty-two turned
  out to be owner- or human-blocked too**, in wording the filter did not match ("Owner supplies the
  business facts", "Ask the owner", "put the question to the owner", "Covered by `P04-P4-03`",
  "NONE FOR ENGINEERING"). Two rows named a dependency that looked executable — `P04-P6-04`'s
  `GAP-261` and `P06-05`'s `GAP-174` re-keying — and both resolve to work already closed
  (`GAP-261` FIXED 2026-11-25, re-verified both directions 2026-11-26) or to an owner governance
  question (`GAP-174` / `J72` / `GAP-580`).
* **The executable work that remained was in the GAP register, not in the matrix** — and the figure
  this bullet carried for most of 2026-12-16 was **WRONG BY TWO ORDERS OF MAGNITUDE AND WRONG IN THE
  DIRECTION THAT UNDERSTATES REMAINING WORK, WHICH IS THE ONE THE DIRECTIVE FORBIDS.** It read *"a
  census of all 614 register rows found exactly three whose disposition text opens `OPEN`"*, naming
  `GAP-005`, `GAP-366` and `GAP-374`. Re-measured on `290dcca55` by classifying every row on what its
  disposition cell OPENS with: **123 rows open with `OPEN`.** The three named are real and are among
  them; "exactly three" was not a census of the register, and nothing asserted it.

  **This is the single most serious error of the execution**, because it is the sentence the dispatch
  rested on — the next bullet-point says the dispatch is "five lanes and not fifteen" *because of it*
  — and because a reader would have taken it as evidence that the stop condition in the owner's
  directive §8 was met. It was not. It is recorded here at full strength rather than quietly
  replaced, and the three lanes dispatched off the corrected figure are in §3.8c.

  The 123 classified, with the safe set enumerated rather than the dangerous one (anything a blocker
  pattern does NOT match counts as a candidate, so the residual over-reports rather than under):

  | bucket | rows |
  |---|---|
  | owner decision / not engineering's to decide | 22 |
  | vendored — reported, not edited | 5 |
  | production, restored data, live provider or human acceptance | 8 |
  | deliberately refused, pinned or load-bearing | 10 |
  | record-only, cross-reference or standing-hazard | 12 |
  | **candidate executable, before hand-review** | **66** |

  Hand-reviewing the 66 found genuine, in-scope, independently executable defects, including two
  latent HTTP 500s on shipped routes (`GAP-267`, `GAP-318`), 251 first-party translation keys in
  **neither** `en.json` nor `ar.json` so the Arabic page renders English (`GAP-642`), and one defect
  shape appearing twice — a per-STORE setting written per USER (`GAP-1112`, `GAP-1009`). The
  remainder are owner-blocked on inspection, genuinely large features recorded as phase boundaries
  (`GAP-921`, `GAP-1003`, `GAP-1045`), or instrument and citation debt.

  **AND THEN THE CLASSIFICATION ITSELF WAS HAND-CHECKED, AND IT UNDER-REPORTED — WHICH IS THE SAME
  DIRECTION AS THE ERROR IT WAS CORRECTING.** The two softest buckets were read row by row. Three
  rows had been bucketed as blocked **by patterns that matched words describing something else**:
  `GAP-377` matched `PINNED` from the phrase *"the PINNED ICON BUILD"*, and `GAP-529` and `GAP-1190`
  matched `DELIBERATELY` where that word described a DIFFERENT method's behaviour, not a decision to
  leave the row open. Two more are marked `RECORD ONLY` **by their own authors** and are nonetheless
  live defects: `GAP-1399`, an HTTP 500 on a shipped storefront checkout route for any store with no
  WhatsApp number, and `GAP-1143`, which states that a signed-in shopper can delete any shopper of
  their own store's payout row — the row the referral reversal's clamp reads.

  So the bucket table above is a FLOOR for remaining work and a CEILING for blocked work, and it is
  published with that said rather than as a measurement. The lesson is the one this repository
  records for censuses, arriving at a classification: **a keyword that appears inside a sentence is
  not a statement about that sentence's subject**, which is exactly the comment-census hazard one
  level of abstraction up. A disposition's own author writing `RECORD ONLY` is likewise a judgement
  and not a fact — two of them did not survive being read.

### What each lane was given

| lane | worktree | unit of work | boundary it was given |
|---|---|---|---|
| `premium-merchant` | `/home/user/wt/premium-merchant` | `P2.5-F-02` — the merchant-admin pages below the premium bar | no `themes/`, no `packages/workdo/`, no status promotion |
| `premium-superadmin` | `/home/user/wt/premium-superadmin` | Phase 06 premium Super Admin UX | as above |
| `premium-storefront` | `/home/user/wt/premium-storefront` | three themes, theme editor, official website, bilingual docs centre | as above |
| `chart-money` | `/home/user/wt/chart-money` | `P05-02` clause (1) — 30 inline `+= (float)` money accumulations onto the metric layer | **no figure may move, no second metric layer** |
| `variant-read-classification` | `/home/user/wt/variant-reads` | `P01-E1` residual (1) — the READ half of the ~148 per-site product/variant ownership classifications, plus `GAP-366`'s wrong-key-space variant read | **not** `GAP-366`'s first half (`RefundPolicy::MANAGE_STOCK` at three restock doors changes stock behaviour and is inside the owner's escalation boundary) |

Every lane was told, in the same words, that **GitHub was refusing pushes with HTTP 403**, to commit
locally, to attempt the push exactly once, and to stop on a 403 — no retry, no force, no pull
request. Every lane did exactly that.

### The integrator's own unit of work

`GAP-374` — the only wholly executable OPEN register row — taken by the integrator rather than
dispatched, because it is five one-line predicate moves and the register had already named the
mechanism. Recorded in full in commit `9be942d5a` and in `GAP-374`'s own cell.

### A rule this dispatch earned, for §4

**A mutation harness that never runs the unmutated source cannot tell "every mutation caught" from
"this test can never pass".** `tests/Support/bin/mutate.py`'s shared `run()` applies a mutation, runs
the filtered case and reads RED as CAUGHT. Two lanes hit the consequence on the same day:

* lane `premium-storefront` wrote a `{…}`-delimited PHP pattern holding a bare `}` inside a
  character class; `preg_match()` raised *Unknown modifier `]`* and returned false, the assertion
  was **red on correct source**, and **all 13 mutations read as CAUGHT**. Found by a required
  per-slice suite, not by the battery.
* the integrator's own `GAP-374` harness computed its repository root one directory short, so
  `php artisan test` answered *Could not open input file: artisan* — and its clean-source baseline
  guard reported RED and **refused to mutate**. The guard caught its own author on its first run.

Both new harnesses now run the whole test on unmutated source first and refuse to mutate unless it
is green. **The shared `mutate.py` runner did not, and that non-action was recorded here as
deliberate — then reversed in the same dispatch.** The reasoning for leaving it was that adding a
baseline would redden any battery whose subject is currently red for an unrelated reason, which is a
cross-lane change no single lane can verify. That is a reason to give it to a lane of its own, not a
reason not to do it, and the argument for doing it got stronger twice on the same day: lane
`dead-arms` reached the identical conclusion from the opposite direction (see §3.8b), having never
read this paragraph. Lane `mutate-baseline` owns it.

### The sixth lane, which the dispatch itself produced

While censusing the harness directory for the rule above, the integrator found that **ten harnesses
could not run at all**: each assigned its repository root to the absolute path of a worktree
(`/home/user/wt/{int-khalti,b-inv003,b-entitle,s-front,l9-rec4}`) and all five of those directories
had been deleted. A harness is registered nowhere and executed by no suite, so nothing said so, and
`mutate-gap289-panel-switch-authority.py` is cited as evidence in three documents.

All ten were repaired to compute the root from `__file__` (`c5d5b3510`), with no assertion changed,
and then **every one of them was run** — the first time any of them has measured anything since its
worktree was removed:

| harness | roster | reading |
|---|---|---|
| `mutate-gap289-panel-switch-authority` | 18 / 18 caught | the evidence three documents cite is now real |
| `mutate-inv002-stock-holds` | 35 / 35 caught | |
| `mutate-inv003-stock-corrections` | 16 / 16 caught | |
| `mutate-inv006-backorder-policy` | 14 / 14 caught | |
| `mutate-prd002-product-templates` | 8 / 8 caught | |
| `mutate-s-front-storefront-visibility` | 11 / 11 caught | |
| `mutate-s-front-locale-outage` | 8 caught, 2 survived | both are the harness's own **declared** survivors, with reasons; exit 0 |
| `normalise-j197-payment-views` | n/a | alive, and correctly refused to run without its `<base-ref>` argument — the driver's omission, not the harness's |
| `mutate-inv002-stock-hold-api` | 51 / 55, then **55 / 55** | four `ANCHOR (0 hits)` |
| `mutate-inv003-stocktake` | 23 / 35 | two `ANCHOR (0 hits)` and ten survivors → lane `stocktake-mutants` |

**The four stale anchors were a REFACTOR, not a regression, and the harness is what said so.**
`StockHoldApiController::locale()` delegated its body to `AdminApiStore::locale()` on 2026-12-15,
when the warehouse WRITE doors became its second consumer — a move, deliberately not a copy. The
body in its new home is byte-identical to what the four anchors expect, so the mutations simply
named the old file. Re-hosting them (a TEXT anchor following its statement, which is **not** the
line-key re-pointing CLAUDE.md §3 forbids) took the roster to **55 of 55 caught, 0 survived**.

**The stocktake twelve are NOT yet classified, and the first hypothesis is redundancy rather than a
test gap.** The integrator hand-checked exactly one pair: *"a negative count accepted"* (the
service's `$units >= 0 ? $units : null`) and *"the door's own `< 0` guard"* are two guards on ONE
property, so removing either leaves the other and the named test — which does assert both halves —
still passes. Two further pairs have that shape by name. Lane `stocktake-mutants`
(`/home/user/wt/stocktake-mutants`, branch `lane/stocktake-mutants`) was dispatched to settle each
of the twelve as **defence in depth** (add a combined mutation removing every guard at once),
**an assertion gap** (add the assertion, then revert it and confirm the survivor returns),
**a wrong anchor**, or **a real defect**, and was told in those words that removing a mutation from
a roster to improve a score is not an acceptable outcome.

### A second rule this dispatch earned, for §4

**A dead instrument reports nothing, and nothing reports a dead instrument.** The ten were invisible
to every census in the repository: none is registered, no suite runs one, and the documents citing
their scores go on citing them. `tests/Unit/Governance/MutationHarnessRootsAreComputedTest` now
asserts the zero in both directions, against `tests/Support/bin/audit-harness-roots.py`, which walks
`ast.parse`'s module body rather than matching a regex — this paragraph and the auditor's own
docstring both name five of the dead literals, and a regex would be satisfied by either. Its second
case hands the auditor a fixture holding the offending shape plus two controls (a computed root, and
the same literal inside a docstring and a comment) and requires exactly the offender to be named,
because a census that finds nothing is otherwise indistinguishable from one that cannot run.

Three defects were found **in the repair tooling itself**, all three of the class the repair exists
to catch, and all three are recorded in `c5d5b3510`'s message: a root depth that was a constant
where it is per-directory; an `'import os' not in source` guard that falsely refused a file reading
`import io, os, subprocess, sys, shutil`; and a three-name regex in the ratchet's PHP half, whose
docblock now states that it is a floor rather than a census and says what to write instead.

---

## 3.8b Three later lanes in the same dispatch — 2026-12-16, afternoon

The dispatch above names six lanes. Three more followed from findings the first six produced, which
is why they are recorded separately rather than folded into that table: none was planned, each was
dispatched because a running lane measured something that made it necessary.

| lane | worktree | why it exists | boundary |
|---|---|---|---|
| `premium-cards` | `/home/user/wt/premium-cards` | lane `premium-superadmin` reported 88 operator cards with no `.ss-card__body`; the figure was never verified against a browser | no status promotion; no change to `.ss-card`'s own rules in the design system |
| `dead-arms` | `/home/user/wt/dead-arms` | the ten dead harnesses were found by hand while censusing for another rule; nothing had asked whether the *arms* of the live ones still land | may repair anchors and exit statuses; **may not delete a mutation or weaken the test it drives** |
| `mutate-baseline` | `/home/user/wt/mutate-baseline` | the deliberate non-action above, reversed | cross-lane change to a shared driver: must prove both directions and re-score every dependent roster |

### `premium-cards` — and the figure it corrected

The reported 88 was **wrong in a way worth recording, because it was wrong in the safe direction and
still cost a reader the truth**: that census asked *"does this card have no `.ss-card__body`"*, and 7
of the 88 were padded by another mechanism entirely — Bootstrap `p-3` utilities, or the page's own
stylesheet. The lane re-censused by **inverting to the safe set** (a card is safe if *something*
gives its body padding, whatever that something is), which is CLAUDE.md's standing rule applied to a
figure rather than to a grep, and measured **69 unpadded cards in 27 files**, going to **0 in 0**.
The 144 hand-written `.ss-card` sites across 83 files are unchanged.

It then did what no previous card census had done and **measured the rendered page**: live Chromium,
`APP_DEBUG=false` and `DEBUGBAR_ENABLED=false`, with `.phpdebugbar` root count asserted **zero as a
fatal premise** rather than subtracted as a constant (CLAUDE.md §6 records a harness that subtracted
a constant and was wrong on the next surface). **Before: 212 of 218 card bodies computed
`padding: 0px`. After: 0 of 220.** 144 screenshots retained.

Two existing ratchets fired at it and were **extended, not relaxed** — including two anchors in
`mutate-p25-f02-premium-merchant.py` re-pointed and then proved still to bite.

Verified by the integrator on the merged tree, matching the lane's own figures exactly:
`tests/Unit/Ui` + `tests/Unit/Governance` **2,942 passed / 39,125 assertions**, Contract **206 passed
/ 1,703 assertions** (unchanged), and a Feature subset over the eight suites owning the 27 changed
views **4,210 passed / 79,836 assertions in 1,108 s, exit 0**.

### `dead-arms` — the largest instrument finding of the dispatch

Two censuses, the first over 291 harness scripts and the second over 296 holding **3,492 arms**:

| | harnesses with dead arms | dead arms | unresolvable |
|---|---|---|---|
| before repairs (291 scripts) | 48 | 96 | 32 |
| after repairs (296 scripts, 3,492 arms) | 41 | **82** | 22 |

**The first census was cross-checked by a second instrument sharing no code with it** — the
project's own `mutate.check()` — and the two agreed harness-for-harness and count-for-count. That
cross-check is the reason the 82 can be quoted at all: a census that hunts for a dangerous spelling
is always short by the one nobody thought of, and the only defence that has worked here is a second
instrument built differently.

**20 arms across 9 harnesses were repaired**, each harness then run in full to prove the repaired arm
is CAUGHT rather than merely resolving. **Five harnesses were deliberately not repaired and are named
with reasons, because each needs a claim revised rather than an anchor moved**, and four of the five
sit on money or payment paths where that is a decision and not an edit:

| harness | dead arms | why it is not an anchor move |
|---|---|---|
| `mutate-single-tax-application.py` | 5 | the config keys it mutates were deleted; the claim needs rewriting |
| `mutate-mkt006-loyalty-refund-reversal.py` | 7 | loyalty money |
| `mutate-j37-referral-rewards.py` | 5 | commission money |
| `mutate-p01d2-durable-claim.py` | 4 | payment replay |
| `mutate-p03-mp01-product-ld.py` | 4 | sitemap tenancy |

**A FIGURE HERE NEEDS ITS UNIT, AND THE INTEGRATOR NEARLY PUBLISHED THE WRONG ONE.** Re-measuring
the audit on the integration head to check the lane's figure, the integrator keyed the offender list
on its `path` field and got **40** harnesses against the lane's 41 — and `path` is the *mutated
target*, not the harness; `file` is the harness. Two harnesses mutate the same target, so the wrong
key collapsed them. The lane was right. The measurement was real, taken on the right tree, by the
right instrument, and still wrong, which is this document's recurring lesson arriving at the person
writing it down. The figures on `18990c052`, keyed as the ratchet itself keys them, are **296 scripts
scanned · 3,492 arms examined · 82 dead arms across 41 harnesses · 52 unresolvable entries across 22
harnesses.** What caught it was that `MutationHarnessAnchorsResolveTest`'s second direction — *a
repaired harness must LEAVE the register* — passes against a 41-entry register, which cannot be true
if only 40 harnesses carry a dead arm.

**The 82 and the 22 are the honest remaining exposure and are recorded here, not closed.** They are
measured debt as of 2026-12-16, and `tests/Unit/Governance/MutationHarnessAnchorsResolveTest` asserts
the figure in both directions so it cannot grow silently. A harness is **not** to be added to that
register to park a new dead arm.

### A third rule this dispatch earned, for §4

**A ratchet whose only liveness assertion is an exit status is worthless if the thing it runs cannot
return one.** Twelve rosters called `check(MUTATIONS)` and then fell off the end of `__main__`
without `sys.exit(...)`, so `--check` printed *"anchor appears 0 times … proves NOTHING"* and **exited
0**. Eleven of the twelve are registered in `ShopperFavouritesMutationRosterIsLiveTest`, **whose only
liveness assertion IS that exit status** — so a blocking-suite ratchet could not fail for any of
them, however dead their anchors were. All twelve now return the status, verified by breaking one
anchor on purpose and watching the suite go red.

This is the same shape as the second rule above, one level further out: there, a dead instrument was
reported by nothing; here, the instrument that *was* watching could not see. Both were found by
asking what the watcher would do if the watched thing were broken, which is the only question that
distinguishes a guard from a decoration.

### What the integrator's own first merge then proved

`MutationHarnessAnchorsResolveTest` — committed by `dead-arms` minutes earlier — **caught the
integrator on the very next merge**. Merging `premium-cards` had wrapped
`resources/views/analytics/index.blade.php` in `.ss-card__body` and indented its content by four
spaces, leaving three arms in two harnesses pointing at text that no longer occurs. The auditor read
**85** dead arms against the registered **82** and named both harnesses.

Three anchors re-pointed at the text as it stands, each verified to occur **exactly once** — which
had to be checked rather than assumed, because `ss-table-wrap` occurs four times in that view and
**two of the four are inside a Blade comment explaining the design decision**, which is CLAUDE.md's
comment-census hazard arriving inside the file that documents it.

**And re-pointing the third arm made it scorable for the first time, whereupon it SURVIVED.** Not a
product defect — a suite hole the dead anchor had been hiding.
`MerchantResidualTablesRenderTest::test_the_analytics_tables_are_in_the_design_systems_own_system`
asserts `ss-table` and `ss-table--stack` **per table tag**, but the wrap sits on the parent `<div>`,
so that one claim fell back to `assertStringContainsString('ss-table-wrap', $body)` over the whole
page. The screen renders up to three tables and the view has carried 2–3 live wrap sites since the
roster was written, so stripping one leaves the assertion satisfied by a survivor. Measured against
every commit that has touched the view: **the arm has never been able to bite.**

Closed by strengthening the claim rather than declaring the survivor — a new
`tablesWithoutAncestorClass()` asking the EVERY question beside the existing
`tableHasAncestorWithClass()`'s SOME question, keyed on the table's ancestry and naming the offending
table by its caption. Evidence: clean source 16 passed / 158 assertions; the filtered method
**4 passed / 50 assertions clean and 4 FAILED / 50 assertions mutated**, which is how the change is
shown to have replaced one assertion with one assertion and added no slack; the roster **9 of 9
CAUGHT, 0 stale anchors, exit 0**; the auditor back to **82**. Committed as `18990c052`.

A census for the same whole-page shape elsewhere in `tests/` returns none.

---

---

## 3.8c Sixth dispatch — 2026-12-16, off the corrected open-row figure

Five lanes, dispatched **because §3.8's census figure was corrected from three to 123**, against rows
that hand-review showed to be genuinely executable, in scope, and blocked by nothing but the work.
Every lane was given the same three standing instructions, and the first of them is the one that
matters most here:

1. **Find out whether the row is still true before fixing it.** This register has a documented habit
   of stale `OPEN` rows — `GAP-1409`'s own cell records that it *"STATED THE OPPOSITE FOR SEVEN
   DAYS"* — and twelve lanes have merged since most of these were raised. **A stale row retired with
   the evidence that retires it counts as a result**, and saying so up front is what stops a lane
   inventing work to justify its dispatch.
2. Test-first in the project's stricter form: RED for the stated reason, fix, GREEN, then revert the
   fix and confirm RED again.
3. GitHub is refusing pushes with HTTP 403: commit locally, attempt the push exactly once, stop on a
   403. No retry, no force, no pull request.

| lane | rows | why it is executable, and its boundary |
|---|---|---|
| `gap-doors` | `GAP-267`, `GAP-318`, `GAP-523` | a shipped route and a handler that resolve to **nothing** — `routes/customer.php` names `OrderController::place_order`, which the row says does not exist, and `ProductController::sku_combination()` returns a view that does not exist; plus two merchant views that are stale copies of the coupon form. Told to check whether a LATER route declaration replaces the one it reads, since that silently drops the earlier middleware |
| `gap-bilingual` | `GAP-642` | **251 first-party keys in neither `en.json` nor `ar.json`**, so `__()` returns the key and the Arabic page renders English at HTTP 200. Squarely inside approved ar/en scope. Bounded OUT of the other locales' quality rows (`GAP-640/641/643/644/646/647/648/761/902`), which are not approved scope and several of which sit in vendored files |
| `gap-perstore` | `GAP-1112`, `GAP-1009` | one defect shape twice: a reader keyed on `(store_id, name)` and a writer keyed on `(store_id, user_id, name)`, so a second staff member's write creates a SECOND row and `orderBy('id')` decides which the reader gets. Money-adjacent: independent review required, **no change to what a setting means or to any monetary amount, and no destructive backfill of existing duplicate rows** — those are to be recorded as an owner action with the exact SQL, not run |
| `gap-instruments` | `GAP-844`, `GAP-842`, `GAP-963` | three instruments that cannot see: a raw-SQL census blind to `Model::whereRaw(`, per-rail payment markers asserted only for presence while two were measured stale, and a percentage computed twice with nothing comparing the two. Told to **invert** the first to a safe set rather than lengthen a dangerous-spellings list, and to make no outbound call to a payment provider |
| `gap-live` | `GAP-1143`, `GAP-1399`, `GAP-1190` | the three the classification itself had hidden. `GAP-1143` is treated as a possible authorization hole and carries the warning that **a customer-token probe alone proves nothing**, because a `Customer` token takes the safe branch of exactly the shape at issue; `GAP-1399` is a live HTTP 500 on a shipped checkout route; `GAP-1190` makes an abandoned checkout permanently inflate a needs-human counter |

**Two lanes carry a required independent authorization review** (`gap-perstore`, `gap-live`), by
CLAUDE.md §6's rule that three of the last four packages had a defect found only by that review and
**two of those were in the fix itself**.

### What they found

**All five reported, all five committed, and the dispatch's first instruction paid for itself twice
— once in the direction it was written for and once in the direction it was not.** The engineering
narrative for each lane is in `FINAL-CLOSURE-PACKAGE.md` §12.8 and is deliberately not restated
here; what this register owes is the **disposition of the row**, which is the thing a later reader
will act on.

| row | disposition | what moved in the register |
|---|---|---|
| `GAP-267`, `GAP-318`, `GAP-523` | **still true, fixed** | a route naming a handler that does not exist and a handler returning a view that does not exist, both reachable; two merchant views that were stale copies of the coupon form. Rows struck with the commit |
| `GAP-642` | **still true, fixed** | the first-party keys in neither `en.json` nor `ar.json`, so an Arabic page rendered English at HTTP 200. Row struck; the other-locale rows it was bounded away from (`GAP-640/641/643/644/646/647/648/761/902`) are untouched and stay out of approved scope |
| `GAP-1112`, `GAP-1009` | **still true, fixed, with a residual the lane declined to close** | a per-store setting written per user. The remaining concurrency window — two simultaneous first saves can still create two rows — needs a `UNIQUE KEY`, which is a production migration and therefore an owner action, not a lane's. Recorded with its exact SQL and **run nowhere** |
| `GAP-844`, `GAP-842`, `GAP-963` | **still true, fixed, and every figure in all three rows was stale** | the rows' own numbers were corrected from the re-measurement rather than carried forward: `app/` builder-raw **107 → 161**, derived blind total **158 → 212**, and four of the eighteen per-rail payment markers were measurably wrong |
| `GAP-1143` | **narrowed, then fixed** | the register implied a cross-tenant hole; it is a **same-tenant** one, and the monetary direction was never stated — deleting an *approved* payout makes the remaining entitlement larger, so a shopper can ask again for money already paid. The row now says which |
| `GAP-1399` | **still true; the lane's first fix was wrong and was withdrawn** | the HTTP 500 was real. The refusal first written for it demanded `wts_number` at checkout initiation, a field with **zero** readers in `app/` and one unguarded consumer in a view, belonging to the **second** request by design. Withdrawn on the lane's own evidence after a RED commit it also retracted |
| `GAP-1190` | **still true, fixed** | an abandoned checkout permanently inflated a needs-human counter. The **resolver** was widened, not the counter — no stored figure moves |

**The uncomfortable half, and it is the reason this block names the lane that went wrong rather than
only the rows that were stale.** Four of these seven rows were accurate and three were not, which is
the ratio §3.8c's first instruction was written for. But `GAP-1399` failed in the other direction
entirely: an accurate row, re-measured as instructed, and a wrong fix written anyway. **Verifying
that a row is still true does not verify the fix it leads you to**, and the only thing that caught
it was the lane re-reading its own refusal against the handler's real call order. That is a
discipline, not a gate, and no instrument in this repository would have refused it — the fix's own
test was green for the behaviour it asserted.

### Rows hand-review showed to be executable and which were NOT dispatched, with the reason

| row | why it was left |
|---|---|
| `GAP-377` | two sidebar icons name glyphs the pinned icon build does not carry, one of them visible. Executable and small; left only for want of a lane, and recorded here so it is not mistaken for refused — it was mis-bucketed as such |
| `GAP-529` | `default_currency_format_with_sym($price, $store_id = null)` takes a `$store_id` and ignores it. Executable; it is a money FORMATTER, so it wants the same independent review as `gap-perstore` and belongs with a money lane rather than squeezed into one |
| `GAP-1400` | docblocks in `app/` citing test classes that do not exist. Executable and exactly the citation class this execution has been repairing all day; left as the cheapest remaining item |
| `GAP-1142` | an `integer` balance column truncates every fractional referral credit. A schema change on a money column — executable as a migration, but it changes recorded monetary values, so it belongs to the financial review (H2) and not to a lane |
| `GAP-264` | a merchant with no resolvable store cannot reach the panel at all and the lockout is total. Executable, and high value, but it changes sign-in behaviour for a whole principal class, so it wants its own lane and its own review rather than a share of one |
| `GAP-386`, `GAP-961`, `GAP-925` | a pre-transaction stock-loss window, a referral log with no unique key behind a "one reward per order" claim, and a webhook with no delivery-level idempotency. All three are real and all three are stock or money integrity, so each needs the independent review and none should be bundled |
| `GAP-921`, `GAP-1003`, `GAP-1045`, `GAP-920`, `GAP-924` | genuinely large features — per-channel merchant surfaces, an exchange screen, Flutter parity for three new surfaces, channel resync authority, and the missing Zid-to-merchant ownership column. These are phase-boundary scope, not defects, and the register already says so |

**This table is the honest answer to the owner's §8 stop condition for the gap register**: work
remains, it is named, each item has a reason it was not taken, and none of those reasons is that it
could not be found.

---

## 3.8d Seventh dispatch, and the finding it produced about §3.8c's own figure — 2026-12-16, evening

Three further lanes were dispatched off §3.8c's *"candidate executable"* bucket, against the three
largest rows in it: `GAP-1003` (the exchange operation has a door and no merchant screen),
`GAP-1045` (three platform surfaces with no Flutter parity) and `GAP-921` (no merchant surface for
per-channel visibility, publication or pricing, and none for the import ledger).

**ALL THREE ROWS WERE STALE, AND I DISPATCHED ALL THREE BEFORE MEASURING ANY OF THEM.** The
measurement that should have come first came after, triggered by reading `GAP-1001`'s row for an
unrelated reason, and each lane had to be stopped and redirected mid-flight.

| row | what it says is missing | what is actually on the tree |
|---|---|---|
| `GAP-1003` | "no control a merchant can click"; needs "a replacement product (and variant) picker scoped to the store, and a quoted price field" | `resources/views/order/refund_details.blade.php` carries **both**: `<select class="exchange-replacement">` with the help text *"Only items from this store can be sent as a replacement."*, and `<input type="number" step="0.01" min="0" id="replacement_price_…">` with *"The total for all units being sent, not a per-unit price. It is never taken from the catalogue."* `tests/Feature/Merchant/ExchangeControlRendersTest` covers it in **8 cases**, including a store-scoped picker assertion, a variants exclusion, a bilingual render driven by a locale provider, and a staff-permission refusal. |
| `GAP-1045` | three surfaces have no `api/admin` door and no Flutter screen | **One of the three is fully done on both halves.** `routes/api.php` declares `GET announcements` and `GET help-topics` INSIDE the admin group, under a block headed *"PHASE 06 SUPPORT-002 … THE FLUTTER HALF"* that records this very gap as closed, with `MerchantHelpApiTest` driving all three token kinds; the app has `announcement_screen.dart`, `announcement_model.dart`, `announcement_controller.dart` and keys in both `en.dart` and `ar.dart`. The other two — `merchant-release-notes` and `my-features` — **are genuinely open**, so this row is one-third stale and two-thirds live. |
| `GAP-921` | no merchant surface for per-channel visibility, publication or pricing, and none for the import ledger | `app/Http/Controllers/MerchantChannelController.php` with **ten** `merchant-sales-channels` routes (`index`, `store`, `update`, `rules` GET and POST, `sync-product`, `sync`, `imports` GET and POST, `imports/resolve`), four views (`channels/index`, `rules`, `imports`, `unavailable`), and seven tests including `MerchantChannelScreenTest`, `MerchantChannelImportScreenTest`, `ChannelCataloguePerChannelRulesTest` and `ChannelSyncLedgerTest`, plus a browser harness and a live mutation roster. |

### What this does to §3.8c's figure, and the direction of the error

§3.8c records a corrected open-row census: **123** rows whose disposition text opens `OPEN`, of which
**66** were bucketed *candidate executable*. **That 66 is an upper bound on remaining work and not a
count of it, and this is the correction that says so.** Three of three rows drawn from it were
already built — one fully, one fully, one by a third — so the bucket's error rate on its three
largest members was **100 %**.

**The mechanism is that the census classified rows by their own disposition TEXT.** A row's text
records what was true when the row was written. Nothing in this repository updates a gap row when a
*later* lane builds the thing it describes, so a row goes stale silently and reads exactly like a
live one — same `OPEN`, same prose, same next action. A text census cannot tell the two apart, by
construction. It is the stale-key hazard `CLAUDE.md` records for `file:line` citations, arriving on
a register row instead of a line number, and it is worse here in one specific way: a stale line
citation sends a reader to the wrong place to verify a claim that is still true, whereas a stale gap
row sends a *lane* to rebuild a feature that already works.

**AND THIS ERROR RUNS THE OPPOSITE WAY FROM THE ONE §3.8c WAS WRITTEN TO CORRECT.** That one — "a
census found exactly three open rows" against a real 123 — *understated* remaining work by a factor
of forty. This one *overstates* it. Both were mine, both inside one day, and the pairing is the
honest lesson: **a register figure is not evidence about the product in either direction. The tree
is.** A reader who takes 66 as "66 features to build" is as wrong as a reader who took 3 as "three
things left".

### The rule this earned, for §4

**Measure the row against the tree before dispatching a lane against it — the measurement is the
first half of the work, not a preliminary to it.** The three checks that would have caught all three
rows cost under two minutes each and are all `grep`:

1. does a view, route or controller named in the row's own "what is missing" clause already exist;
2. does a test file whose name contains the feature already exist under `tests/`;
3. for a Flutter-parity row, does the door already sit inside `routes/api.php`'s `admin` group, and
   does a screen already exist under `lib/view/screen/`.

Each redirected lane was given its row's correction and told to **verify my measurement
independently and say which part of it is wrong** rather than accept it — because a brief asserting
"this is already built" is exactly as capable of being stale as the row it replaces, and a lane that
believes the integrator without checking has merely moved the error one step.

### What the three lanes were redirected to

Not cancelled: **reconciliation plus whatever is genuinely absent.** Each was asked to verify the
measurement, run the existing tests and quote real counts, find what remains (for `GAP-1045`, the two
real doors and screens; for the other two, the contrast half of the four-combination obligation,
bilingual key coverage, and whether the mutation discipline has ever been run against the existing
assertions), and append a **dated** correction to its register row that keeps the original reasoning
and says when it was overtaken — never deletes it, on this project's standing rule that an answered
question whose reasoning has been erased cannot be audited.

**Two stale clauses on neighbouring rows were found by the same reading and handed to the lanes:**
`GAP-1001`'s residual (1) still says the `J330` question — may an exchange be recorded while no
approved rail can settle its difference — is open with its id *"reserved and deliberately not written
in this register yet"*, and `GAP-1003`'s next action still says the UI slice waits on it. **The owner
ruled `J330` on 2026-12-05, option C, and the collection rail is built** (`exchange_payment_requests`,
`App\Services\ExchangeDifferenceCollection`, `ExchangeCollectionOutcome::settled()` which throws
without a provider reference, and merchant forms gated on `$ssExchangeMayCollect`). So the brief I
wrote told a lane not to add a refusal *because an owner question was open* when it had been answered
eleven days earlier — a stale premise producing a correct instruction for the wrong reason, which is
the least useful kind of right.

---

## 3.8e The gap register did not render as a table, and every instrument pointed at it was happy — 2026-12-16

Found while reading `GAP-413`'s row for an unrelated reason. `docs/development/MASTER-PLAN-GAP-REGISTER.md`
declares **614** distinct `` | `GAP-nnn` `` rows. Rendered through the product's own
`App\Support\Docs\DocumentationRenderer::html()` and read as a DOM:

| | before | after |
|---|---|---|
| ids reaching a `<td>` | **221** | **614** |
| ids reaching the reader as literal pipe-separated text | **393** | **0** |
| `<tr>` elements | 257 | 653 |
| `<table>` elements | 12 | 14 |

**Sixty-four per cent of the project's gap ledger was not a table.** Two contiguous runs of rows —
19 rows at what was line 681, and **375** at what was line 710 — had no header-and-delimiter pair
above them. CommonMark reads such a run as a paragraph: every `|` stays literal and every row runs
into the next. The repair is **six lines** — a blank line, a header and a `|---|` delimiter, twice.

A separate, smaller instance in the same file: `GAP-413`'s row was split across two physical lines,
the first carrying five pipes and no closing one and the second carrying the row's tail. The renderer
does NOT drop that text — measured, it absorbs the orphan as a one-cell ROW, so the register showed a
wall of prose under the **id** column with the other four columns blank, and `GAP-413`'s own
disposition cell ended mid-sentence. Joined; it is now a single 6-pipe row, and a check for any line
wedged between two table rows now returns empty.

### Why no existing gate could see it, and the rule it confirms

`CLAUDE.md`: *a census over source is a census of a different document than the reader gets — read
the RENDERER.* **Every** instrument this repository points at the register reads its SOURCE —
`GapRegisterConsistencyTest`, `GapRegisterAndTraceabilityAgreeTest`, `CitedGapIdsAreRegisteredTest`,
the Phase 03 and Phase 04 disposition generators, `OwnerDecisionPackageIntegrityTest` — and all of
them parse `^\| ` lines with a regex. Every one was green. **The rows were well-formed; they simply
were not in a table.** A document can satisfy every gate ever written about it and still be
unreadable, and nothing but rendering it and walking the DOM will say so.

**AND I NEARLY REPORTED IT WRONG IN THE OTHER DIRECTION.** My first reading of the orphaned line was
that GFM *terminates* the table there, so the 188 rows below it would render as literal pipes. I
built a fixture and put it through the real converter before writing that down: 5 `<tr>` for the
broken form against 4 for the intact one, and **zero** literal pipes in either. The renderer refuted
the mechanism I was about to publish, and the true defect was both milder in that instance and far
larger elsewhere. That is the same rule arriving twice in ten minutes — once to find the defect, once
to stop a false account of it.

### The ratchet, and the debt it declares honestly

`tests/Unit/Governance/DocumentationTablesReachTheReaderTest` — 3 cases / 6 assertions, 28.6 s. It
renders every markdown file under `docs/` that declares a backticked-id row, walks the `<td>`s, and:

1. asserts the gap register has **zero** ids outside a cell, with a premise guard that it still
   declares more than 600 rows (so the gate cannot quietly start measuring nothing);
2. asserts a **declared set in both directions** — a file absent from `DECLARED_BROKEN` must measure
   zero, and a file present must measure EXACTLY its declared number, so a REPAIR fails the gate
   until its entry is corrected or deleted. The same rule `CitedTestMethodsExistTest` states for its
   own declarations;
3. proves the DETECTOR on a fixture carrying both halves — identical rows with and without a
   delimiter above them. Without this, a detector that answered "nothing is broken" for every input
   would pass the first two cases and read as a clean bill of health.

It uses the product's own renderer rather than a second copy of the CommonMark options, which would
be the duplicated-figure hazard applied to configuration. **One limitation is stated in the file and
not papered over:** the register is also read on GitHub, whose GFM is not byte-identical to this
converter; the structural defect is the same in every GFM implementation, but a difference in some
other detail would be invisible to this gate.

**Revert-checked.** With the inserted headers removed the gate reports **2 failed, 413 of 614 rows
literal**; restored, 3 passed. (413, not 393, because the removal script also matched two
pre-existing legitimate header blocks — the file was then restored byte-for-byte from a copy and
`cmp` confirms it.)

**THE DEBT IT DECLARES: 55 further files under `docs/` hold 110 such ids between them** — the largest
being `IMPLEMENTATION-BACKLOG-2026-12-02.md` (14 of 85), `phase-1/PR3-DESCRIPTION-ARCHIVE.md` (7 of
24), `phase-2/PHASE-02-TEST-EVIDENCE.md` (6 of 66) and **`PROJECT-STATE.md` (5 of 6)**, whose four
affected rows fell out of a blockquote table rather than lacking a header. They were deliberately NOT
repaired in the change that found them: repairing 55 files blind, in the change that discovered the
class, is how a sweep becomes its own defect. They are declared so nothing new joins them silently,
and each is a one-line fix for whoever owns the document.

---

## 3.8f AN ERROR OF MINE, IN THE HAZARD I HAD JUST QUOTED TO THREE LANES — 2026-12-16

To reconcile two disagreeing dead-anchor figures I ran every harness in `tests/Support/bin` with
`--check`, in the **main checkout**, while `php artisan test tests/Feature/Security` was running
**in that same worktree**.

**`--check` is honoured by `mutate.py`'s shared `main()` and ignored by the harnesses that carry
their own loop.** Those ran their mutations for real. `git status` found **six first-party files
modified** — `app/Http/Controllers/Concerns/GuardsGatewayReturn.php`,
`app/Support/Control/FeatureControl.php`, `app/Support/Control/MaintenanceAnnouncements.php`,
`app/Support/Marketing/RecoveryRelease.php`, `app/Support/Orders/FulfilmentStateMachine.php` and
`resources/views/channels/imports.blade.php` — each beside a `.mutation-backup` sibling, plus a
seventh test file with no backup.

**Consequences, both taken rather than argued away.** (1) Every mutated file was restored from git
and every backup deleted; `git status` then showed only my own three legitimate changes and
`find -name '*.mutation-backup'` returned **0**. A Blade was among them, so `php artisan view:clear`
ran — `CLAUDE.md` records compiled Blades as a third cache that reverses mutation results, and the
harnesses were killed mid-run, so a compiled mutant could have outlived the source restore.
(2) **The `tests/Feature/Security` run was killed and discarded rather than reported.** It had been
running for over four minutes across a tree that changed underneath it, and `CLAUDE.md` is explicit
that a run spanning a changing tree measures a MIXTURE and that its failures must be re-verified
individually before being believed. A result from it would not have been a measurement of anything.

**The lesson is not "be careful".** It is that `--check` looked like a read-only flag and is not one
across this population: 21 of the 287 harnesses carry a bespoke loop, and a flag the shared driver
understands is just an unrecognised argument to those. A sweep over a heterogeneous population
inherits the behaviour of its least conformant member. **Run such a sweep in a throwaway worktree,
never in a tree that holds work or a suite** — which is exactly what I had told three lanes that
morning, in the brief that forbids `git stash` for the same reason.

### AND THE FIGURE THAT SENT ME THERE WAS CORRECT — I "CORRECTED" IT WITH AN INCOMPLETE COMMAND

This paragraph previously read *"the figure that sent me there was itself unreproducible"* and
declared the recorded census **wrong**. **That was my error, and it is the more serious of the two
on this page, because it discredited a correct measurement.** The record is kept rather than
rewritten, because a correction whose reasoning has been erased cannot be audited.

The draft and the `PROJECT-STATE.md` block carried *"296 scripts · 3,492 arms · 82 dead arms across
41 harnesses · 52 unresolvable entries across 22 harnesses"*. I re-ran the auditor over
`tests/Support/bin` — the directory the note named — got **292 / 3,484 / 77 / 40 / 43 / 19**, found
that `git ls-tree` gives 293 `.py` files there at both heads, and concluded the figure could not be
reproduced. Then I probed the scope instead of the numbers:

```
tests/Support/bin                                    scanned=292 arms=3484 dead=77 harnesses=40 unresolvable=43/19
tests/Support/bin tests/Support/Security/bin         scanned=296 arms=3492 dead=82 harnesses=41 unresolvable=52/22
tests/Support                                        scanned=  0 arms=   0 dead= 0 harnesses= 0 unresolvable= 0/ 0
tests                                                scanned=  0 arms=   0 dead= 0 harnesses= 0 unresolvable= 0/ 0
```

**Every one of the six numbers reproduces exactly at the two-directory scope.** The figure was right.
What was wrong was the command recorded beside it, which named one of the two directories the
measurement used — and `tests/Support/Security/bin` holds two further `mutate-*.py` harnesses plus
other scripts the auditor counts.

**The third and fourth rows are why a one-directory invocation reads as authoritative and is not:
the auditor does NOT recurse.** Handed `tests/Support` or `tests` it reports **0 scanned, 0 arms, 0
dead arms, exit 0** — a clean bill of health over the whole suite directory, measuring nothing. So
the instrument's failure mode when mis-scoped is SILENCE, not an error, and a narrower scope is
indistinguishable in its output from a cleaner repository. That is the safe-set lesson again: the
thing to enumerate is the directories a census must cover, not the ones somebody happened to type.

**What actually needed fixing, therefore, was the COMMAND and not the FIGURE** — and the general rule
is the one this register already states for citations: record the invocation precisely enough to be
re-run. *"Measured by `audit-harness-anchors.py`"* is not a method; `python3
tests/Support/bin/audit-harness-anchors.py tests/Support/bin tests/Support/Security/bin --json` is.
Both drafts now carry the full command beside the figure.

**One number did move for a real reason, and it is the useful residual:** on this head the
two-directory scope reports the same 82/41, so **nothing I committed today changed the dead-arm
population** — which is the cross-check that the three anchor re-points in `18990c052` neither
created nor hid an offender.

**A third figure still disagrees with both, and the disagreement is informative rather than an
error.** Lane `mutate-baseline`'s sweep used the harnesses' own static `check()` over the **265
shared-run rosters** and reported **96 dead anchors across 50 rosters** — more dead anchors over
fewer scripts than the auditor's 82/41. The explanation is in the auditor's own output: it declares
**52 `unresolvable` entries across 22 harnesses** where it cannot evaluate a roster statically
(`mutate-symbol-keyed-inventories.py` alone accounts for about 22, each *"a Mutation(...) will not
evaluate — NameError"*). So **`audit-harness-anchors.py`'s figure is a FLOOR and says so itself,
while `check()` reads the roster the harness really builds at run time.** Neither number is wrong;
they answer different questions, and quoting either alone as "the dead-arm count" would mislead. The
cross-check that settles the population: `mutate-baseline` independently counted **287 harnesses
besides the driver**, which matches `ls tests/Support/bin/mutate-*.py` exactly.

---

## 4. Rules that cost a lane real time when forgotten

Not advice — each is a measured defect, and the long form is in `CLAUDE.md` §1 and §3.

- A requirement with a model, a migration, a service class, an endpoint, a test, a doc entry or a
  hidden screen is **not complete**. The journey is.
- `isAbleTo()` alone **refuses the platform operator**; `@can()` is always false.
- A handler-level check behind an `abort()`ing middleware is invisible to an HTTP test. Call the
  handler, and key refusals on the **reason** — two 302s can be opposite facts.
- `Product` and `Category` add **no** tenant predicate for any principal; `Coupon` is not scoped at
  all. Eleven models *do* filter, which makes an "it is gone" assertion pass either way — assert
  through `withoutGlobalScopes()`.
- One `php artisan test` process per worktree, and **no `git merge` into a worktree while a suite
  runs there** — PHPUnit reads source lazily and will measure a mixture of trees.
- **A worktree's `vendor/` must be a real directory or a hardlink tree, never a symlink to the
  shared one** — PHP then resolves `App\*` and `Tests\*` from whichever tree last dumped the
  autoloader, which is somebody else's. `cp -al <main>/vendor <worktree>/vendor`.
- **AND `ls -ld vendor` IS NOT A SUFFICIENT CHECK OF THAT RULE — MEASURED 2026-12-14, AFTER THE
  REGISTER ALREADY CLAIMED "every worktree now carries a real directory (checked, all eleven)".**
  A worktree's `vendor/` can be a REAL DIRECTORY that *contains* a farm of symlinked package
  directories. Measured across the eleven: `syriastore98`, `e-catalogue`, `j-support` and
  `f-payments` hold **0** symlinks, while **`g-marketing` and `h-analytics` hold 118 symlinks and
  only 3 real directories** (`composer`, `phpunit`, `bin`). `ls -ld vendor` answers "directory" for
  all six, so the check that was run could not see the difference.
  - **WHAT IT BREAKS IS THE INSTRUMENT, NOT THE RUN.** `RecursiveDirectoryIterator` does not descend
    a symlinked directory without `FOLLOW_SYMLINKS`, so any census that WALKS `vendor/` silently
    builds an EMPTY safe set and then reports CORRECT citations as missing. Two lanes reported
    `CitedMethodsExistTest` red with ~15 citations and called it pre-existing; measured in a tree
    with a real `vendor/` the same test is **8 passed / 53 assertions / exit 0**. This is the
    enumerate-the-safe-set hazard arriving through the filesystem rather than through a regex.
  - **THE FUNCTIONAL HALF IS FINE AND THAT MATTERS FOR TRIAGE**, because the obvious conclusion from
    "118 symlinks" is that the lane's results cannot be trusted. Verified: `vendor/composer` and
    `vendor/autoload.php` are REAL in those trees and `autoload_psr4.php` maps
    `'App\\' => $baseDir . '/app'` with `$baseDir = dirname($vendorDir)`, so first-party `App\*`
    and `Tests\*` resolve to the lane's OWN tree. Their functional results stand; only
    vendor-walking censuses were blinded.
  - **DO NOT "REPAIR" A CITATION A BLINDED CENSUS REPORTS** — `AutoloaderResolvesThisWorktreeTest`'s
    docblock forbids it, and the repair would make a correct citation wrong. Check with
    `find vendor -maxdepth 1 -type l | wc -l`, not with `ls -ld vendor`.
- **`tests/Feature/Security`, `tests/Feature/Tenancy`, `tests/Feature/Operations` and
  `tests/Unit/Governance` belong in every lane's per-slice set.** **`tests/Feature/Operations` was
  added 2026-12-14 on the same kind of evidence as `tests/Feature/Tenancy` below:**
  `IntegrationFailureRailsTest::test_each_rail_is_one_funnel_serving_its_declared_call_sites` pins a
  CALL-SITE COUNT per rail, and its own docblock says *"The counts are asserted below so the claim
  cannot decay."* The `GAP-483` lane added a sixth `recordVerification()` call site, ran
  `tests/Feature/Commerce` and four Unit directories, and the red — *"Failed asserting that 6 is
  identical to 5"* — landed on the integrator two merges later. A lane that adds a CALL SITE to a
  funnelled rail (mail, SMS, OTP, payment verification) should expect to move a count that lives
  here, exactly as a lane that adds a ROUTE moves the censuses below. They are in nobody's today, which is how two operator routes reached
  `PlatformOperatorOnly` unmapped on one axis eight days apart, and how a citation to a method that
  does not exist survived two green confirmation runs of 3,168 and 2,770 tests. Both are cheap; the
  gates they hold are not. **`tests/Feature/Tenancy` was added to this rule on 2026-12-13, and the
  evidence is the cleanest instance yet: THREE ROUTES FROM ONE LANE REDDENED NINE CASES ACROSS FOUR
  FILES IN THREE SLICES**, none of which that lane ran, and all of which arrived on the integrator at
  the end of a 26,000-line Feature run — `AdminApiCensusVerdictCoverageGateTest` (2), the
  `J21CourierReturnDoorCensusTest` driver-reachable ratchet (1), `RouteShadowingTest` (1) and the two
  raw-query censuses (5). The lane's own Unit and Contract suites were green, twice, and could not
  have seen any of it: every one of these gates is a Feature test. A lane that adds a ROUTE should
  expect to move a route-population census, a middleware-count ratchet and a raw-query figure, and
  those live here.
- **A route added behind `PlatformOperatorOnly` needs TWO independent edits** —
  `OperatorCapabilityMap::OPERATOR_SURFACE` and `OperatorAreas::AREAS` — because
  `OperatorAreas::forPath()` answers `null` for an undeclared segment and **null ADMITS**. Skipping
  either leaves the route ungoverned on that axis, silently.
- **A mutation roster must drive its run under `if __name__ == '__main__':`.** Without it, importing
  one rewrites product source and runs a full mutation pass against the working tree.
- Redirect a long run to a file; piping through `tail` buffers the whole run and the wait goes blind.
- The scratchpad is **shared** between lanes. Commit messages go on stdin (`git commit -F -`).
- A census that reads comments can be satisfied, or broken, by prose about the thing it measures.
  Cite the **method**, never the line.
- This container **has** outbound egress. A fabricated bearer token has really reached a live payment
  provider from here.
- A worktree's `vendor/` can stop being its own. Measured in the MAIN checkout on 2026-12-13: a lane
  had run `composer dump-autoload` against a shared `vendor/`, and `ReflectionClass` then resolved a
  first-party class into `wt/d-storefront`, so a new method read as *"Call to undefined method"*.
  Re-measured across all twelve trees afterwards: each boots with its own `basePath()` and resolves
  `App\` to its own `app/`, so no lane result needed re-measuring. A lane reported the opposite
  later the same day; **check it rather than believing or dismissing it**, in either direction.
- **A reconciliation guard that withdraws a figure hides the bug that made it disagree.** PRICE-006's
  breakdown withdraws itself past 0.005 against the server's charge, which is right — and a stray
  `(int)` on the carriage made it withdraw on every fractional-delivery store, i.e. the feature was
  absent rather than wrong, with no error anywhere. Drive a FRACTION through the HANDLER; a
  service-level case that chooses its own float never executes the cast.
- **A TEST FIXTURE IS INVALIDATED BY A LATER TIGHTENING, AND THE FAILURE THEN NAMES THE WRONG THING.**
  Measured 2026-12-13, as two red tests in the required Feature gate 22,030 cases in.
  `PasswordChangeRevokesOtherSessionsTest` posted `mobile => '0000000'`, a placeholder chosen when
  `customers.mobile` had no validation rule at all; `GAP-215` (i) gave it one, and
  `UsablePhoneNumber` strips a leading international `00` **before** counting digits, so seven zeros
  reduce to five and the rule refuses them. `store()` validates the whole submission before writing,
  so an invalid telephone number refused the password and the e-mail too — and the cases failed with
  *"the account form did not change the password"*, which names neither validation nor the number
  and reads as a revocation regression on a security path. **Two things follow.** First, a shared
  fixture helper is a premise of every case that uses it, so assert it against the rule the handler
  actually runs, in its own case, rather than letting four cases discover it through a side effect.
  Second, and worse: one control in that same file was **passing for the wrong reason** — it drives a
  wrong old password, but the `mobile` refusal arrives first and both are a 302 with a flash, so it
  was measuring "a submission the validator rejected revokes nothing". The premise assertion could
  not tell them apart, because no password change happens on either path. Key the refusal on the
  **message**. A tightening three commits away is enough to do this; nothing in the diff that
  tightened the rule touched the test that it broke.
