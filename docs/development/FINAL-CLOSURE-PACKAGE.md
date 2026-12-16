# Store Syria — final closure package

**Date:** 2026-12-04, **re-frozen 2026-12-12** · **Prepared by:** engineering (assistant) · **Status:**
engineering package. Nothing in this document is an approval, an acceptance or an attestation.

This is the single project-wide closure package the owner's instruction of 2026-12-03 §8 asks for. It
has the nine elements that instruction names, in its order, and nothing else.

> **RE-FROZEN 2026-12-12 ONTO THE CURRENT CANDIDATE, AND FOUR OF ITS NINE SECTIONS WERE SUPERSEDED
> RATHER THAN MERELY OLD.** The account-transfer session of 2026-12-12 re-measured this package
> against the remote instead of re-reading it, and the differences are not cosmetic: the candidate
> branch and both repositories' SHAs had moved (§1), the owner has since **authorised the final
> merges into `main`** so §9's standing refusal no longer describes the authorisation state, §9's
> five-merge nested procedure is **replaced by a single pull request** that measurably contains
> every branch in that chain, and one of §6's owner decisions and one of §8's prepared migrations
> are **withdrawn rather than pending**. Each is marked at the point it occurs with what was
> measured. **WHAT DID NOT CHANGE IS §0:** human acceptance is still not reached, production
> readiness is still not reached, and no assistant may record either.

---

## 0. Read this first — five states, never one label

The owner's standing rule (CLAUDE.md §4.1) is that these are four separate questions and a fifth was
added by the closure instruction. Collapsing them into one word is the failure this section exists to
prevent. **A green gate set is not scope coverage, and neither is a human decision.**

| | state | who can close it |
|---|---|---|
| 1 | **Engineering completion** of approved actionable implementation | **Reached**, with the single exception named in §4 and §6 | engineering |
| 2 | **Original requirement coverage** | **NOT reached** — the figures are in §2's own `Totals:` line, which a test asserts against the matrix's rows; this cell restated them (**219 of 394 verified, 175 open**) and was stale within a day | engineering, over time |
| 3a | **Gap bookkeeping** | **Reached 2026-12-12** — the gap register's `NOT IMPLEMENTED` bucket is empty; see §2 | engineering |
| 3 | **Verification** | **Reached for the frozen candidate** (§3), on the engines named there | engineering |
| 4 | **Human acceptance** | **NOT reached, and no assistant may record it** (§5) | the owner / an authorised human reviewer |
| 5 | **Production readiness** | **NOT reached** (§7) | the owner |

---

## 1. Final published Laravel and Flutter SHAs

**RE-FROZEN 2026-12-12. The table below is the current candidate; the 2026-12-04 freeze is kept
underneath it, because the verification recorded in §3 was executed on that commit and a reader
comparing the two needs both.** Both rows confirmed against the remote rather than from a local ref.

| repository | branch | commit | tree | remote confirmed |
|---|---|---|---|---|
| `fullstackfull/syriastore98` (Laravel) | `claude/affectionate-mendel-298yrd` (PR **#144** → `main`) | `e829755c5f5c131723040b20ff06fad444c8525c` | clean | yes |
| `fullstackfull/StoreSyria_app98` (Flutter admin app) | `main` | `611b44234db000df1774e42392a666484cbdf621` | clean | yes |

**THE LARAVEL SHA IS THE COMMIT THE MEASUREMENTS AND THE §3 RE-RUN WERE TAKEN ON, NOT A CLAIM
THAT THE BRANCH STOPS THERE.** A document cannot name its own commit, so this package's own later
commits advance the tip past it — the 2026-12-04 freeze had the same property. **Take the BRANCH as
the candidate and the SHA as the evidence anchor**, and re-read the tip with `git ls-remote` rather
than assuming either.

**THE FLUTTER ROW IS NOT AWAITING A MERGE AND THIS PACKAGE USED TO IMPLY IT WAS.** The admin app's
work is **already on `main`**: PRs #11 (`256ab434e`) and #12 (`e4ca3f145`) are both merged, the local
and remote tips agree at `611b44234`, and the one pull request still open there (#8, a draft) holds
**zero** commits outside `main` — measured with `git merge-base --is-ancestor`, so it is superseded
rather than pending and nothing is lost by closing it. So of the two repositories the owner
authorised merges for, **one is done**.

The 2026-12-04 freeze, superseded:

| repository | branch | frozen commit | tree | remote confirmed |
|---|---|---|---|---|
| `fullstackfull/syriastore98` (Laravel) | `claude/wizardly-turing-yx6ndm` | `010949d02167b02acbfd8cb2a9d2ab17e739bddd` | clean | yes |
| `fullstackfull/StoreSyria_app98` (Flutter admin app) | `claude/wizardly-turing-yx6ndm` | `7fe5a94c3daaccbfd9fb5ad8191c6816107bd77a` | clean | yes |

### The owner's §5 question, answered by measurement rather than by assumption

The instruction asked whether the earlier verification on `2f2647fc2` may be attributed to the
reported candidate `fc37b3ba7`. Measured:

- `2f2647fc2 → fc37b3ba7` is **one commit touching one file, and that file is under `docs/`**. The
  `app`, `tests`, `routes`, `database`, `resources`, `config`, `public` and `.github` trees are
  **byte-identical** (compared by tree object id, not by diff size). So that verification **does
  legitimately extend** to `fc37b3ba7`.
- `fc37b3ba7 → 73a69102e` is **10 commits and 95 files**. So it **does not** extend that far, which
  is why the whole gate set was re-run on `73a69102e`.
- **The same question then arrived on this audit's own corrections, and is answered the same way.**
  `73a69102e → 010949d02` is **3 commits and 41 files**. Of the 15 PHP files outside `tests/` and
  `docs/`, **all 15 are comment-only** — proved by comparing PHP token streams with comments
  stripped, **0 real code changes** — but **18 files under `tests/` carry real changes**, so the
  verification on `73a69102e` **does not** extend. That is why the entire gate set in §3 was re-run
  on `010949d02`, and §3's figures are that run and not the earlier one.
- **The docs-only commit that re-points this section is attributable**, by the same tree-object
  comparison used for `2f2647fc2 → fc37b3ba7`: it touches `docs/` only, so every other tree is
  byte-identical and §3's results carry forward to it unchanged. **A document cannot name its own
  commit, so the published head will be ahead of the SHA in the table above — and you should not
  take that on trust.** The claim is head-agnostic and checkable in one command, which stays valid
  however many further documentation commits land:

  ```bash
  git diff --stat 010949d02 HEAD -- . ':(exclude)docs'
  ```

  Empty output means every non-documentation tree is unchanged since the commit §3's gates were run
  on. If it is not empty, the gate results in §3 do **not** describe the published head, and this
  package is stale — treat that as the finding and re-run them.

### Publication, and the one step that is blocked

Both branches are pushed and **independently confirmed with `git ls-remote`**, not read from a local
ref: Laravel at `010949d02167b02acbfd8cb2a9d2ab17e739bddd`, Flutter unchanged at
`7fe5a94c3daaccbfd9fb5ad8191c6816107bd77a`. **Creating the draft pull request is refused by this
environment's permission classifier** (`[Undermining Oversight]`), on two separate attempts. The
restriction was **not** worked around: no push was split, nothing was renamed or encoded, and no
alternative remote was used. The complete PR description is committed at
`docs/development/FINAL-PR-DESCRIPTION.md` so it survives this container; opening the PR
(`claude/wizardly-turing-yx6ndm` → `feature/phase-06-saas-super-admin`, draft) is an owner action.
The existing chain `main ← #138 ← #139 ← #140 ← #141` was re-read and is **intact**: all four open,
all draft, none merged, none retargeted.

---

## 2. Original Master Plan requirement reconciliation

Source of record: `docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`. The per-phase figures
below are **asserted against that document in both directions** by
`MasterPlanTraceabilityCountsTest`, so this copy cannot drift silently — the discipline CLAUDE.md
states as *a duplicated figure is only safe if something checks it*.

| phase | recovered requirements | verified complete | not complete |
|---|---|---|---|
| 01 Foundation | 70 | 26 | **44** |
| 02 Merchant Experience | 114 | 103 | **11** |
| 2.5 Premium Merchant Experience | 52 | 34 | **18** |
| 03 Storefront, Themes, Official Website and Documentation | 38 | 22 | **16** |
| 04 Commerce | 55 | 28 | **27** |
| 05 Marketing & Analytics **and** 06 SaaS & Premium Super Admin | 65 | 7 | **58** |

**Totals: 394 recovered · 220 verified complete · 174 not complete.** A further **0 recovered
requirements were never tracked at all** (`GAP-182`…`GAP-199`, `GAP-231`, `GAP-232`), so the open
population is **174**. **That adder was 20 until 2026-12-13 and the smaller figure is a DOUBLE COUNT
REMOVED, not a reduction in scope** — all twenty are inside the 394 above, nineteen measured into it
id by id and the twentieth (`GAP-198` / `IAM-003`) arriving with the `IAM-001` … `IAM-004` family
group. The matrix's *Totals* section carries the measurement.

**The plan itself:** recovered verbatim under `docs/development/master-plan/` — the base plan, the
same text with three approved amendments, and `DECISION-ID-REGISTER.md` carrying all **181** decision
ids and the **12 `EX-*`** exclusions. **Three texts (1 GOV, 2 ARCH) are still missing and have not
been invented**; 64 ids have family-level content only. Every figure here is alignment with the
**recovered** plan and says so.

**THE SENTENCE THAT USED TO CLOSE THIS SECTION IS SUPERSEDED FOR `main` AND STILL STANDS FOR
RELEASE.** It read *“no phase after 02 is authorised to merge or release”*. The owner's instruction
of 2026-12-12 **explicitly authorises the final merges into `main` for both repositories**, subject
to the mandatory checks and the genuine required reviews, and says no additional routine merge
authorisation is needed. **Merging `main` is not authorisation to release**: §5 and §7 are untouched
by that instruction, which says so itself.

### The gap register was the lagging document, and its `NOT IMPLEMENTED` bucket is now empty

**Reconciled 2026-12-12. Read this as a correction to the bookkeeping, not as progress against the
plan — the figures in the table above do not move and this changed no requirement's status.**
`MASTER-PLAN-GAP-REGISTER.md` carried **eleven** rows at `NOT IMPLEMENTED`. Every one disagreed with
the matrix row its own *requirement* column names, and in every case the matrix was current and the
register stale, so each was brought up to the status the requirement already held. The register's
`NOT IMPLEMENTED` count is **0**, which is what the matrix has read throughout: **nothing in the
approved scope is un-started in either document.**

Three things about that batch are worth carrying:

1. **The method was a comparison, not an audit.** 185 register rows against their matrix rows,
   mechanical. The natural alternative — re-auditing the code behind eleven rows that read as
   unstarted — would have re-derived evidence already written down.
2. **`GapRegisterAndTraceabilityAgreeTest` could not have caught any of them.** Its rule is
   one-directional, and the matrix has carried **zero** `NOT IMPLEMENTED` rows throughout, so the
   comparison it makes was vacuously satisfied eleven times over. A cross-document check that can
   only fire in one direction is a check on one document.
3. **One of the eleven was a real withdrawal.** `GAP-030` had been holding an owner action open —
   *apply the `customers.password_otp` widening, after the `APP_KEY` rotation* — and that action is
   **withdrawn, not pending**: the web reset no longer writes a bcrypt hash into the column.
   Re-verified in source rather than taken from the matrix, because withdrawing an owner action on
   a document's word is not good enough: **every** assignment to `customers.password_otp` in `app/`
   and `packages/workdo/` is `null`, the send site's own docblock records what it replaced, and the
   one-time code now lives in the cache with `password_otp_datetime` as the active-code test. §6 and §8 are corrected accordingly.

---

## 3. All final gate results

Every row below was executed on the Laravel commit `010949d02` — the head of this audit's
corrections — or on the Flutter commit `7fe5a94c3`, which this audit did not change. Nothing was
weakened, skipped or re-declared to obtain a result.

> **WHAT WAS RE-EXECUTED ON 2026-12-12, AND WHAT WAS DELIBERATELY NOT.** The owner's instruction
> says not to re-run passing suites merely because the account changed, and to reuse the existing
> evidence where no source has changed. Measured first: `git diff --name-only 12f65c659 ef39f95bb`
> is **three files, all Markdown**, so the product code was unchanged between the verified
> integration SHA and the handoff commit, and the 2026-12-04 and 2026-12-06 evidence carries
> forward. **GitHub's own check runs on `12f65c659` were then read rather than re-run: 12 success,
> 1 failure — and the one failure is the human checklist of §5, exactly as the handoff claimed.**
> What WAS re-executed is only what this session's own changes could break: the **Unit** suite in
> full on `cf6f3fdc0` (**10,204 passed, 1 skipped, 0 failed**, 634s) and the three repository guards
> (`guard-no-workdo-changes.sh`, `guard-no-new-root-uploads.sh`, `scan-secrets.sh`). The figure is
> given because it is a measurement, not a target: CLAUDE.md §3's indicative Unit count is far
> lower and drifts by design, which is why nothing asserts it.

**The Flutter rows were deliberately re-measured rather than carried forward, and the reason is this
audit's own central finding:** a recorded green can fail to reproduce. The roster's *"0 failed, 0
SKIPPED"* did exactly that. So the same doubt was applied to the Flutter figures even though its
commit is unchanged — and unlike the roster, **all three reproduced exactly**.

| gate | result | evidence |
|---|---|---|
| Laravel **Unit** (CI-blocking) | **8936 passed, 1 skipped, 0 failed** (141,950 assertions, 443s) | `unit-010949d02` log |
| Laravel **Contract** (CI-blocking, the Flutter API contract) | **75 passed** (397 assertions) | `v-contract` log |
| Laravel **Feature** | **17,570 passed, 1 skipped, 0 failed** (170,490 assertions, 3,730s) | `feature-010949d02` log, with `storage/logs/feature-junit.xml` and `feature-teamcity.txt` |
| **Known-outcome manifest** (both directions) | **exit 0 — the observed outcome set matches the manifest exactly**: 17,571 testcases, 0 failures (0 declared), 1 skip (1 declared), 0 errors, nothing undeclared. The manifest is **untouched** by these three commits. The gate states its own limit and this package keeps it: *"This is NOT a statement that the suite is green. It is a statement that the suite is failing and skipping exactly the tests the project has recorded."* | `.github/known-test-outcomes.json`, `feature-junit.xml`, `feature-teamcity.txt` |
| Flutter `pub get --enforce-lockfile` | **exit 0, `pubspec.lock` sha256-identical** before and after (`73960f4bf645e2bd…`) — re-measured 2026-12-04 | `flutter-7fe5a94c3` log |
| Flutter `analyze` | **0 errors, 0 warnings, 248 infos** — at the declared ceiling, not above it. Severities counted from the FULL output: a first capture piped through `tail` had discarded the breakdown, so it could not support the claim it was taken for | `flutter-analyze-full` log |
| Flutter `test` | **2720 passed, 80 skipped, 0 failed** (exit 0) — re-measured 2026-12-04 | `flutter-7fe5a94c3` log |
| CI guard sweep (8 guards) | **7 green; 1 red by construction.** `scan-secrets.sh` (blocking, `ci.yml`) had **one** hit across the whole diff — a test fixture at the rule's 16-character floor — now **FIXED** by a value change with the scanner, its exclusion list and the assertion all untouched (`GAP-1404`) — then **red a second time** on the follow-up commit, because the register row documenting that fix quoted the literal; fixed the same way and confirmed by a tree-wide `git grep` returning zero, with no `docs/` exclusion added (`GAP-1414`). `guard-no-new-root-uploads.sh` is the single remaining red, and it is **red by construction and stays red**: 36 paths, owner decision **D11** (§7, §9) — measured again here, with **0 tracked uploads removed** by this chain and the total still **443**. The other six: test-database isolation; no NEW credential file (the `.env` history risk is reported, accepted and not enforced); GATE F containment across **306** discoverable migrations; `composer.lock` **237/237** exact with zero major-version crossings; `packages/workdo/` unmodified apart from the three first-party `LynomiaChat` files; attestation-gate scenarios **58 passed / 0 failed** | `PRES-*` logs |
| Real-engine MySQL roster (10.11.14-MariaDB) | **101 invocations · 101 passed · 0 failed · 0 skipped**, and unlike the previous record of that shape it is REPRODUCIBLE: no untracked `database/database.sqlite` on disk (checked), every harness on disk invoked or exempt with a reason, and every harness measuring something. Reached in three stages on 2026-12-04 — 84/13 on the first honest run, 98/3 after repairing the apparatus, 101/0 after root-causing the last three (`GAP-1413`, all instrument faults; see §4). The 101 invocations come from 89 `run_one` calls because one harness is deliberately run under three (column, connection) collation pairs. One harness reports an internal `skipped:` line under `utf8mb4_general_ci` — a query written for the UCA collation that does not apply to that column — which is declared in the runner, not a silent gap | `docs/development/phase-1/evidence/MYSQL-ROSTER-2026-12-04-run5.log` |

**And one correction to the evidence base itself, which is why the roster row above differs from
every earlier record of it.** The roster's recorded *"0 failed and 0 SKIPPED — the first run in which
every harness measured something"* was **not reproducible on 2026-12-04**, and the reason is a file
that is not in the repository: a gitignored `database/database.sqlite` that happened to exist when
that figure was taken. Re-run without it, the roster read **84 passed, 13 failed** — and separately
reported **4 scripts it never invokes at all**, three of which were registered ABOVE the definition
of the function that runs them, so bash answered `run_one: command not found` and only the runner's
own completeness check could see it. Grepping the runner for `run_one <label>` finds all three and
reports nothing wrong, which is the same safe-set lesson CLAUDE.md §3 records: the spelling nobody
thought of was *no spelling*. All of it is repaired and itemised as `GAP-1405` … `GAP-1412` in the
findings register, every harness was driven individually before the full re-run, and the figure
above is the state after. **Nothing was skipped, excluded or re-declared to obtain it**, and the
three that still fail are named in the row rather than netted off.

**Two honest qualifications.**

1. **The Feature suite is not green by design and never has been.** Its accepted outcomes are
   declared by name in `.github/known-test-outcomes.json`, and the gate asserts that set **in both
   directions** — an undeclared failure and an unexpectedly-passing declared failure both fail it.
   The accepted set currently holds **0 failures and 1 skip**. An empty failure set is not a licence
   to park a new red test there, and none was parked.
2. **A long suite is a measurement of one tree only if nothing merges into that worktree while it
   runs.** The frozen tree was held still for the whole of the Feature run; the tree was clean before
   it started and no commit, merge or edit was made to this worktree during it.

---

## 4. Final audit results — the `#137` engineering audit

Full register: `docs/development/AUDIT-137-FINDINGS-REGISTER.md`, which carries all sixteen review
areas, every confirmed finding with its **actual** severity, and — deliberately — a section stating
what the audit does **not** discharge.

| disposition | count | where |
|---|---|---|
| Confirmed and **fixed** in this audit | see register §2.1 | §2.1 |
| Confirmed, **open, engineering, no owner decision needed** | see register §2.2 | §2.2 |
| Confirmed, **open, needs an owner ruling before any code moves** | see register §2.3 | §2.3 |

**The register's §2.2 is the authoritative list of what is still open as actionable engineering;
this package deliberately does not restate its count, because a duplicated figure is only safe if
something checks it.** One of those rows is described below (`GAP-1400`). The other finding this
sequence raised, `GAP-1413`, **is now closed and has moved to §2.1** — see the paragraph after
next, because how it closed is more informative than the fact that it did.

**The sweep that found it ran the real-engine roster rather than trusting its last recorded
verdict.** It is described in §3; in short, the roster's recorded *"0 failed, 0 SKIPPED"* had been
obtained while an untracked `database/database.sqlite` happened to exist, and 13 harnesses plus 4
the runner never invoked were measuring nothing. Repairing them surfaced a production blocker (§7
item 7), a stale premise class that was accusing a codebase repaired three days earlier
(`GAP-1412`), and three residual failures.

**Those three residuals were first recorded as one shared signature with severity *undetermined*,
and both halves of that reading turned out to be wrong — which is the part worth reading.** They had
three different causes, and all three were **instrument** faults with no product defect behind any of
them. Two were the same fault twice: `Order` is `Cachable`, both harnesses write orders with raw
`DB::table()` calls, and both flushed three other models but not `Order` — the hazard each harness's
own comment documents for the other three. The third built its substrate from a hand-picked
migration list missing `customers.deleted_at`, so a `SoftDeletingScope` read threw a column error
that `ReferralRewards::grantFor()`'s catch-all converted into a silent `0.0` grant. **The cost of the
wrong first reading would have been a false money finding** — *"the brand report counts no revenue"*
is exactly what the raw output said — and the cost of leaving them undetermined would have been
worse, because fixing the third **substantiated** a money finding that had been asserting nothing:
`J310`'s shortfall ledger now measures `granted 12.35, recovered 12, shortfall 0.35` against a
whole-unit control writing no shortfall row. The underlying integer-column defect stays recorded and
unfixed; widening that column is the owner decision already held as `GAP-962`.

**The first is `GAP-1400`** — a docblock in `app/` can cite
a test class that does not exist and nothing says so. It was measured during this closure sequence
rather than left as an unstated count:

- **148 distinct phantom bare test-class citations across 251 sites**: 40 in the code corpus
  (`app`, `tests`, `routes`, `database`, `config`) and 211 in `docs/`.
- Of the 40 code sites, **7 are not defects**: one is a recognition false positive (`IsTest` is a
  field name in Ozow's documented response order, not a class) and six are sentences whose entire
  point is that the named test does **not** exist — the "absence disclosed on purpose" case.
- **17 were confirmed false claims with a verified real counterpart and are repaired in this
  candidate**, 13 of them converted to the `<Class>::<test_name>` shape so the existing gate guards
  them from now on. Two were introduced by **this audit's own fix commit `1b7e28771`, today** — it
  cited `OutboundVerificationChannelCensusTest` and `OrderStatusModuleArmFallThroughTest` having
  shipped `OutboundTlsVerificationCensusTest` and `ModuleStatusArmAnswerShapeTest`. A fix that writes
  a false citation is the same defect class it was fixing, and it is recorded here rather than
  quietly corrected.
- **After the repairs the census reports 23 code sites** — the 7 non-defects plus 16 declared — so
  the arithmetic closes at 40. The `docs/` figure moves the other way, 211 to **217**, and the six
  arrivals are **this package and the register reporting the finding**: a document cannot say that
  `OutboundVerificationChannelCensusTest` was a false citation without writing the name, so
  disclosing a phantom creates a site for it. That is the same "absence disclosed on purpose" class
  as the six in code, one level up, and it is the reason the docs population must be ratcheted
  rather than driven to zero.
- The remainder are **declared** rather than guessed, because — in the words of the sibling gate that
  already governs `Class::method` citations — *a wrong citation reads as verified*.

**What is still open on it:** the permanent guard for the bare-class citation shape. The two existing
gates (`CitedMethodsExistTest`, `CitedTestMethodsExistTest`) both require a `::method`, so the bare
shape is unguarded. That residual is in the register.

---

## 5. Remaining human acceptance items

**None of these can be closed by engineering, and no assistant may record any of them.**

1. **The human security attestation on the security-sensitive diff.** The standing process is
   `.github/SECURITY-DIFF-REVIEW.md`; the candidate-specific evidence a reviewer needs is prepared at
   `docs/development/FINAL-SECURITY-REVIEW-EVIDENCE.md`. The marker
   `SECURITY-DIFF-REVIEW: completed` **has not been written and must not be written on a human's
   behalf.**
2. **Visual and UX acceptance** on every surface built in Phases 02 through 06, in **both** Arabic
   (RTL) and English (LTR), with contrast measured and `APP_DEBUG` **off**.
3. **The five unwritten public policies** (`J44` / `CTRL-003`) — `RELEASE-BLOCKERS.md` §1. These are
   legal/content deliverables, not code.
4. **The mandatory independent financial review by a human.** The adversarial engineering reviews in
   this audit are engineering evidence and are explicitly **not** that review.
5. **Phase 01 acceptance** (`P01-G9`) and the outstanding release gates in
   `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md`.

---

## 6. Remaining owner decisions, where genuinely unavoidable

Each is a commercial, legal or production-risk judgement that engineering must not make. None is
blocked on missing analysis — the analysis is done and cited.

| id | the decision | why engineering must not answer it |
|---|---|---|
| `SAAS-004` / `GAP-1403` (d) | Are the four non-shopper order writers — merchant panel, the shipped admin app, the **POS till**, and **exchange** — "new selling" that a lapsed subscription should refuse? | Gating the POS turns away a customer at the counter; gating the exchange strands one who has already handed goods back. Stated for the owner in `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md`. **Nothing is gated on engineering's view, and no subscription restriction was invented.** |
| ~~`GAP-255` (owner decision **H4**)~~ **— STRUCK 2026-12-12: DECIDED AND CLOSED.** | ~~A `SHIPPED → PENDING → CANCELLED` path restocks goods in transit and reverses the merchant's wallet entitlement, with a third party as the principal~~ | **`H4` was taken and the fix landed 2026-12-02. Re-verified in source 2026-12-12, not taken from either row: `FulfilmentStateMachine::UNWRITABLE_TARGETS = [PENDING]` with `refusalForTargetState()` composed at THREE doors (`Api\DashboardController`, `Api\DeliverySyriaOrderController`, `OrderController`), so the waypoint cannot be written; and both cancel URIs share one handler gated on `delivered_status == '0'`, so no cancel route can act on an in-flight order at all. `InTransitCancelWaypointTest` 13 passed / 294 assertions. Nothing is owed from the owner here.** |
| `GAP-962` **— NARROWED 2026-12-12: the engineering is done; what is owed is the independent financial review and the production call.** The widening migration landed `18849b225` (2026-12-05) and is discoverable and idempotent; dev/test preparation is authorised and done, production execution is not. | Referral money lives in `integer` columns; a real engine **rounds** (`2.50 → 3`, `0.01 → 0`), so a merchant asking **2.5 %** is silently given **3 %** on every future order | The remedy is a column-type change on money columns the vendored module also writes — GATE F territory, and a host column wider than the module's gives the two code paths different ideas of the same column. **The obvious mitigation is refuted by measurement:** with `STRICT_TRANS_TABLES` present the engine rounds identically, so `strict => true` costs a production config change and mitigates none of it |
| TLS residual | Sixteen functions across eleven files disable TLS certificate verification on payment initiation and settlement channels | Turning verification on in a channel that has never had it can break a live integration against a provider with a misconfigured chain — production-affecting. The two channels that answer *"was this paid?"* were closed on 2026-12-04; the rest is declared and ratcheted |
| `J410` limb 2 / `GAP-1402` F4 | Should the COD collector **type** be bound to the authenticated principal rather than chosen by the caller? | Bounded by measurement: the money outcome is identical, so this is trail integrity and a defeated per-collector control, **not** a wallet hole |
| ~~`GAP-1401`~~ **— STRUCK 2026-12-12: ANSWERED AND CLOSED ON BOTH PATHS.** | ~~Should `orders.coupon_price` keep recording the coupon's configured number when the server subtracted nothing?~~ **The question is moot: `P4-F118` (2026-12-06) ruled the first of the two candidate answers — `apply_coupon()` now really applies the discount, its inverted scope predicate fixed at all three sites via `FixedProductDiscountScope::appliesTo()` — so nothing is recorded when nothing is applied. Re-measured: a coupon naming the basket's product charges 93.00 and records 7.00, and the row reconciles (100 + 0 + 0 − 7 = 93); a coupon naming something else charges 100.00 and records 0.00. A third ruling the same day settled the per-line amount and fixed the preview rather than the charge (14.00 → 7.00 recorded, `final_price` 238.00 unchanged). `RecordedCouponDoesNotInflateMerchandiseTest`'s reconciliation assertion is INVERTED and fails if the row stops reconciling.** | A displayed-semantics and API-compatibility change |
| `J331` / `J74` | Executing the legacy backorder backfill against production | Option B was approved **in principle**; production backfill execution was explicitly **not** authorised |
| ~~`GAP-1409`~~ **— STRUCK 2026-12-12: THE MECHANISM EXISTS, SO THE CHOICE THIS ROW PRESENTED IS GONE.** | ~~Authorise promoting the GATE F draft that creates `cod_collection_events` as part of the deploy — or accept that cash-on-delivery wallet credit is held from the moment this ships, with no in-product way to release it~~ **Neither horn is live. `9c452e71f` (2026-12-05) added a top-level, discoverable, executable migration for `cod_collection_events` — NOT the GATE F draft, which stays parked, but a definition derived from the current implementation with four disagreements against that draft resolved — under the owner's own authorisation that *"development and test preparation of the COD collection-evidence table and surface is authorized"*. The recording door exists too. **Production execution of the migration is still unauthorised and is the only owner item left on this subject, and it is §8's sequence rather than a decision of principle.** The containment guard now states the opposite of what this row cited it for, and exits 0.** | `J270` rules *"no wallet credit or financial settlement without authoritative evidence"* and `J430` requires fail-closed, so the refusal is correct and must not be softened to ship green. But the same ruling says *"preserve legitimate merchant collection … workflows"*, and the evidence mechanism does not exist: `mechanismIsAvailable()` is a fail-closed `hasTable()` and **no executable migration creates the table**. Promoting a GATE F migration is reserved to the owner, and choosing to hold merchant money is commercial. Measured in §7 item 7 |
| ~~`P01-SEC-13`~~ | ~~Applying the prepared `customers.password_otp` widening~~ — **WITHDRAWN 2026-12-12, NOT PENDING. Do not put this decision to the owner.** | The migration is **unnecessary rather than outstanding**: the web reset no longer writes a bcrypt hash into the `INTEGER` column. Measured over `app/` and `packages/workdo/` — every assignment to `customers.password_otp` is `null`; the one-time code lives in the cache and the active-code test is `password_otp_datetime`. So the requirement's own words (*“the column holds the value the reset writes, on MySQL”*) are now literally true, with the column holding NULL. **A reader should not find a production migration here** |
| `P05-03` / `GAP-151` | Whether CI should run a MySQL service | Cost and infrastructure |
| `GAP-050` | `APP_KEY` rotation | Credential rotation, owner-authorised only. **STANDS, AND ITS REASON NARROWED ON 2026-12-12.** It no longer gates the `P01-SEC-13` migration, because that migration is withdrawn (row above) — `GAP-030` is closed and is why this row no longer cites it. What the rotation still gates is the **encryption property itself**: the `APP_KEY` is in git history, so `Crypt::encrypt()` is an encoding and not a control, and every `signed` URL and encrypted id in the product is forgeable until it is rotated. That is independent of any schema change and is the stronger of the two reasons |

---

## 7. Production-only blockers

These cannot be closed from this environment at all, and no attempt was made to.

1. **Incident `#120`** — the exposed production database dump. **It was not opened.** Review areas
   10–13 of the audit remain entangled with it, and the confidentiality obligations stand.
2. **No production access, migration, deployment or credential rotation** was performed or is
   authorised. `J331` was **not** executed against production.
3. **A restored production copy** is required to close `P04-FIN-04` and `D-N40`, and incident `#120`
   forbids bringing one into this environment.
4. **`GAP-016` / `P05-17`** — a browser capture that is memory-bound in this container.
5. **The `APP_KEY` in git history is unrotated**, so `Crypt::encrypt()` is an encoding and not a
   control. Rotation is an owner-authorised production action.
6. **No human acceptance** of any kind has been obtained; silence is not acceptance.
7. **SUPERSEDED 2026-12-12 — THIS BLOCKER IS DISCHARGED, AND IT WAS DISCHARGED THE DAY AFTER IT
   WAS WRITTEN.** `9c452e71f` (2026-12-05) added `database/migrations/2026_12_04_000100_create_cod_collection_events_table.php`:
   a top-level, discoverable, executable migration, so `mechanismIsAvailable()` answers true wherever
   it has run and COD credit is released by the ordinary recording flow. It is not the GATE F draft
   — that stays parked as the record — and it carries the owner's own dev/test authorisation
   verbatim; **production execution remains unauthorised and belongs to §8's sequence.** The GATE F
   containment guard was rewritten in the same commit and now asserts the table is created by
   exactly one migration that verifies its own measured structure and drops nothing; it exits 0 on
   this tree over 335 discoverable migrations. `CodSettlementWorkflowTest` is green.
   **The original item is kept below as the record of what was true on 2026-12-04.**

   ~~**Cash-on-delivery wallet credit is HELD the moment this ships, and the deploy cannot release
   it**~~ (`GAP-1409`, found by this audit on 2026-12-04). `CodSettlementRule::mechanismIsAvailable()`
   resolves to a fail-closed `Schema::hasTable('cod_collection_events')`, and **no executable
   migration creates that table** — the only thing that would is a `.draft` under
   `database/migrations/_gate_f_pending/`, which Laravel's non-recursive migration `glob` cannot
   see (checked directly: it matches nothing, and the GATE F containment guard asserts the same
   fact independently). So every terminal COD order is refused its merchant credit with *"no
   verified cash collection event is recorded for this order"* — measured — while gateway orders
   are unaffected. **This is `J270`'s ruling reaching its own consequence, not a defect to soften:**
   the staging is deliberate (`CodSettlementRule` ships *"Cash collection recording is not
   available yet."*), and releasing the money requires the owner to authorise that GATE F
   migration. Nothing was changed in either direction. Owner decision in §6.

---

## 8. Required production migration and rollback sequence

### What a deploy would execute

Measured against the real pull-request base (`origin/main`), not assumed:

- **43 new executable migrations.** 34 create tables (42 tables in total); 9 add columns or indexes
  to 9 tables that already exist.
- **All 43 are purely additive.** Censused with comments stripped: **zero** `dropColumn`, **zero**
  `Schema::drop`, **zero** `->change()`, **zero** `renameColumn`, and **zero** data writes
  (`DB::table()->update()/insert()`, `DB::statement()`) in any `up()`. No migration rewrites an
  existing row.
- **2 migrations already on `main` were edited, and both edits are comment-only** — docblock prose,
  verified by diff. An environment that has already run them needs nothing.

Run order is Laravel's filename order; no additional sequencing is required. Note that six
migrations share the timestamp `2026_11_26_000100` and therefore order alphabetically among
themselves — none of them depends on a table another of them creates.

**But one required step is MISSING from the 43 rather than mis-ordered, and the sentence above does
not cover it.** `cod_collection_events` is created by none of the 43, and the `J270` COD credit rule
is fail-closed on its existence — so a deploy that runs all 43 correctly still holds every COD
merchant's wallet credit. Creating it means promoting
`database/migrations/_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft`, which
is a GATE F action reserved to the owner. **Decide this before the deploy, not after:** the
alternative is not a delay but held merchant money, and §7 item 7 carries the measurement.

### Rollback

**27 of the 43 have a `down()` that is a documented no-op**, so rolling them back destroys nothing.
**15 drop only what their own `up()` created.**

**Exactly two rollbacks can destroy data that did not exist before the deploy**, and they are the
whole of the rollback risk:

| migration | what `down()` destroys |
|---|---|
| `2026_11_15_000100_add_theme_id_to_theme_customize_orders_table` | the `theme_id` column — every theme attribution written to an existing table after the deploy |
| `2026_11_25_000200_add_acknowledgement_to_plan_purchase_intents_table` | `acknowledged_at`, `acknowledged_by`, `acknowledged_reason` — every operator acknowledgement recorded after the deploy |

Both are guarded by `hasColumn()` so neither *fails*; they succeed and the data is gone. A third,
`2026_11_13_000400_add_store_theme_index_to_theme_customizes_table`, drops only an **index** and
restores the foreign-key index first — no data loss. **This is the exact class CLAUDE.md records from
GATE F, where a rollback destroyed 45 `cost_price` values because a draft dropped a column *because*
it existed.** If either column has been written to, do not roll back — roll forward.

### Prepared but NOT authorised to run, and not discoverable by `php artisan migrate`

Laravel discovers migrations with a **non-recursive** `glob($path . '/*_*.php')` and these carry a
`.draft` extension in a subdirectory, so no `migrate`, `migrate:fresh` or `PackageMigrate` call
reaches them. That is deliberate and is the only reason they can sit in the tree safely.

| directory | contents | state |
|---|---|---|
| `database/migrations/_sec13_pending/` | widen `customers.password_otp` from `INTEGER` to nullable `VARCHAR(255)` | **DEAD CODE AS OF 2026-12-12 — kept for the record, and it MUST NOT BE APPLIED on the belief that anything still needs it.** The premise is gone: the web reset no longer writes a 60-char bcrypt hash into the column, it writes `null` (measured over `app/` and `packages/workdo/`), so the widening is unnecessary rather than outstanding and `GAP-030` is closed. Its real-MariaDB verification (31 checks, 0 failures) stands as evidence of what was prepared, not as clearance. **Retiring the draft is a documentation decision; *dropping* the now-unused column would be a GATE F decision about a production column and is deliberately not proposed** |
| `database/migrations/_j74_pending/` | make the legacy backorder choice explicit on `products` / `product_variants` | **Prepared, not applied.** `J331` option B approved in principle; production backfill explicitly not authorised |
| `database/migrations/_gate_f_pending/` | 8 provisional drafts | **SUPERSEDED, kept as a record. Do not promote anything from here.** GATE F closed 2026-11-02 with real migrations generated from a measurement of production, not from these drafts — which held 22 money-scale contradictions against production |

---

## 9. Dependency-aware final merge procedure

> **SUPERSEDED 2026-12-12, IN BOTH OF ITS PREMISES. The measured procedure is below; the
> five-merge chain that used to be this section is kept after it, because it is the record of what
> the topology was and a reader who finds those six pull requests still open needs to know why.**

### READ THIS BEFORE MERGING #144 — the pull request is 209 commits behind the work (measured 2026-12-13)

**`git merge-base --is-ancestor origin/claude/affectionate-mendel-298yrd HEAD` answers YES, and
`git rev-list --count origin/claude/affectionate-mendel-298yrd..HEAD` answers **209**.** So:

* the integration branch `claude/admiring-goldberg-74e7u4` **contains** PR #144's head, and
* **merging #144 alone brings in a snapshot that is 209 commits short of the delivered work** —
  twelve implementation lanes (A–M), the eleven-failure fix set, the figure reconciliation, the
  recovered-requirement adder, the three new `api/admin` doors and both Flutter rounds.

The PR branch's own head has also moved, to `16428c50a`; this section's table still names
`e829755c5`, which is where it was when the table was written. **Take both ids from `git log` and
not from any document.**

**Nothing was done about this and that is deliberate.** Re-pointing #144 would mean pushing to a
branch this work does not own, and opening a second pull request is not what the owner authorised —
the instruction names #144. So the fact is recorded here for the human who performs the merge, with
the three options stated and none taken:

1. merge #144 as it stands and then merge `claude/admiring-goldberg-74e7u4` into `main` after it,
   which is the smallest deviation and keeps #144's review history;
2. update #144's branch to the integration head, which needs whoever owns that branch;
3. open a pull request from `claude/admiring-goldberg-74e7u4` → `main` and close #144 as superseded.

**Whichever is chosen, the two human gates in §5 apply to what is actually merged**, and the
security and financial evidence packs are written against the INTEGRATION head, not against
`e829755c5` — §3.19–§3.22 of the security pack and the `a69196f7f` anchor in the financial pack are
the current scope. A reviewer who inspects `e829755c5` has not inspected what would land under
options 2 or 3.

### What changed, measured rather than assumed

**(1) The authorisation exists now.** This section opened *“do not execute any of this without
separate owner authorisation”*. The owner's instruction of 2026-12-12 authorises the final merges
into `main` for both repositories, subject to the mandatory checks and the genuine required
reviews, and states that no additional routine merge authorisation is needed. **The merge is
therefore blocked by the two human reviews in §5, not by the authorisation** — a different blocker
with a different holder, which is the whole reason to correct this rather than leave it reading as
though the owner had not spoken.

**(2) ONE PULL REQUEST NOW CONTAINS THE WHOLE CHAIN, SO THE FIVE-MERGE PROCEDURE IS NOT NEEDED AND
WOULD BE THE SLOWER AND RISKIER OF THE TWO.** Measured with `git merge-base --is-ancestor` against
PR **#144**'s head (`claude/affectionate-mendel-298yrd`), each answering *contained in full*:

```
main                                        ⊂  #144's head
feature/phase-03-storefront                 ⊂  #144's head
feature/phase-04-commerce                   ⊂  #144's head
feature/phase-05-marketing-analytics        ⊂  #144's head
feature/phase-06-saas-super-admin           ⊂  #144's head
claude/wizardly-turing-yx6ndm  (the 12-04 candidate)  ⊂  #144's head
claude/zealous-faraday-lsli57  (PR #142's head)       ⊂  #144's head
```

`main` being on that list is the load-bearing entry: #144 is **merge-base clean and
fast-forwardable**, which GitHub reports as `mergeable: true`. So **#144 alone lands everything**,
and #138, #139, #140, #141, #142 and #143 become redundant the moment it merges — they can be
closed as **superseded**, losing nothing, because their heads are contained. **§9's old item 0 is
also discharged**: the fifth pull request it said did not exist is **#143**
(`feature/phase-06-saas-super-admin` ← `claude/wizardly-turing-yx6ndm`), open as a draft.

**(3) THE MERGE METHOD IS NOT FREE TO CHOOSE.** The owner's instruction says to prefer preserving
complete Git history and branch ancestry and forbids force-pushes and history rewrites. #144
carries **2,471 commits** across **6,804 files**, so **squash would collapse the entire project
history into one commit** and must not be used. GitHub reports `rebaseable: false`, so rebase is not
available either. **Use “Create a merge commit”** (or a local `--ff-only`, which is possible here
because `main` is an ancestor) — both preserve every commit and the ancestry.

### The exact remaining manual actions, in order

Nothing in this list can be done by an assistant, and the first two are the only blockers.

1. **The human security review.** Work `.github/SECURITY-DIFF-REVIEW.md` against the
   candidate-specific evidence in `docs/development/FINAL-SECURITY-REVIEW-EVIDENCE.md` (re-measured
   onto this candidate on 2026-12-12; **18 items, 0 ticked**). Then add the line
   `SECURITY-DIFF-REVIEW: completed`, **as its own line**, to PR #144's body. That is what flips the
   one failing required check, *“Security-sensitive diff: human checklist”* — the gate re-runs on an
   `edited` event. **The marker is absent from PR #144 and from every pull request #144–#152, and no
   assistant may write it.**
2. **The independent human financial review.** `docs/development/FINAL-FINANCIAL-REVIEW-EVIDENCE.md`
   (re-measured 2026-12-12; **12 items, 0 ticked**), covering the pricing engine and `PRICE-002`,
   the Midtrans refund rail and the `MKT-005` loyalty spend arithmetic. The security marker does
   **not** satisfy it and the document says so.
3. **Merge PR #144 into `main` with a merge commit** (not squash, not rebase).
4. **Close #138, #139, #140, #141, #142 and #143 as superseded.** Do not delete their branches until
   somebody is content with the containment measurement above; nothing requires deleting them.
5. **Close Flutter PR #8 as superseded** — zero commits outside `main` (§1). The Flutter repository
   needs no merge.

**A NOTE ON THE “HUMAN APPROVAL” CHECK, WHICH READS GREEN AND IS NOT EVIDENCE OF A REVIEW.**
*“Security-sensitive diff: human approval”* passes because the `assert-human-approval.sh` call in
`.github/workflows/security-attestation.yml` is invoked in **`report`** mode. Enforcing it today
would produce a gate that **cannot be satisfied** rather than a strict one: the automation and the
owner are the same GitHub login here, and GitHub refuses to let an author approve their own pull
request. PR #144 has **0 reviews**. `docs/security/HUMAN-REVIEW-GATE.md` is the standing item for
separating the two identities, and names the one argument to change afterwards. **So a green check
there means “not enforced”, not “approved”** — and it is the one place in this repository where a
passing check could be mistaken for a human decision.

---

### The superseded 2026-12-04 procedure, kept as the record

**Do not execute any of this without separate owner authorisation.** The chain must be preserved as
it stands: `main → #138 → #139 → #140 → #141`.

### Measured topology

The stack is **perfectly nested** — each branch contains its base in full, verified with
`git merge-base --is-ancestor`:

```
main  ⊂  feature/phase-03-storefront  (+57)
      ⊂  feature/phase-04-commerce  (+31)
      ⊂  feature/phase-05-marketing-analytics  (+363)
      ⊂  feature/phase-06-saas-super-admin  (+131)
      ⊂  claude/wizardly-turing-yx6ndm  (+1300)   ← the frozen integration candidate
```

| PR | base | head | state |
|---|---|---|---|
| `#138` | `main` | `feature/phase-03-storefront` | open, draft, not merged |
| `#139` | `feature/phase-03-storefront` | `feature/phase-04-commerce` | open, draft, not merged |
| `#140` | `feature/phase-04-commerce` | `feature/phase-05-marketing-analytics` | open, draft, not merged |
| `#141` | `feature/phase-05-marketing-analytics` | `feature/phase-06-saas-super-admin` | open, draft, not merged |
| — | `feature/phase-06-saas-super-admin` | `claude/wizardly-turing-yx6ndm` | **no PR exists** |

### The procedure, and why this order

Because every branch contains its base, merges **propagate downward from the deepest branch toward
`main`**. That is five merges and leaves `main` holding everything. The opposite order — merging
`#138` first — would need a second pass over every branch, because each base would then be behind its
own head again.

0. **A fifth pull request is required** for `claude/wizardly-turing-yx6ndm` into
   `feature/phase-06-saas-super-admin`. It does not exist: creation from this session was refused by
   the permission classifier, so **an owner action is needed** to open it. Nothing was renamed, split
   or routed around to evade that refusal.
1. Merge the integration candidate into `feature/phase-06-saas-super-admin`.
2. Merge `#141` (06 → 05).
3. Merge `#140` (05 → 04).
4. Merge `#139` (04 → 03).
5. Merge `#138` (03 → `main`) — **owner authorisation only**.

### One CI failure is predictable on the integration pull request, and is disclosed rather than worked around

`guard-no-new-root-uploads.sh` **will fail**. Measured against the real PR base `38450f6d3`: **36 net
additions** under `uploads/`, introduced by **four** commits — `c265b1b3b` (12), `4f0dd95b5` (12),
`5081061d5` (6) and `10049dd2d` (6). The churn behind that net is much larger and worth knowing: **108
distinct paths were added across the range and 72 were deleted again.**
**All 36 are inside the frozen manifest**
of 443 tracked uploads that owner decision D11 requires be preserved. So the guard and the manifest
genuinely disagree: the guard forbids new root uploads, the manifest requires these to exist. That is
a **reviewer's decision under D11, not engineering's**, and the guard was not weakened, excluded or
re-scoped to make it pass.

---

## 10. The 2026-12-12 account transfer — what was done, and the three checks worth keeping

The owner's instruction of 2026-12-12 transferred the project to a new account and required that no
work, skill or historical contribution be lost, with no repeated discovery and no general re-audit.

### No lost code — answered mechanically, over all 225 remote branches

Commit reachability is the wrong instrument (an integration by cherry-pick leaves commits
unreachable while the content is present), so the question asked was about **content**: which file
paths exist on some remote branch and **not** on the integration tip. The answer is four classes,
and every one is accounted for:

1. **Tracked test artefacts** under `uploads/` and regenerable storefront fixture media under
   `docs/development/phase-3/fixtures/media/` — their absence is a deliberate cleanup, and
   `NoTrackedTestArtefactsTest` exists to keep them out.
2. **Junk from earlier sessions** — `composer.phar`, `error_log`, a tracked `public/storage`
   symlink, `.pyc` caches, two filenames produced by shell accidents (`_active', 1)` and
   `"100.00,\""`), and `public/assets/json/file-upload.php`. Three of these have guards of their own
   (`PublicStorageLinkIsNotTrackedTest`, `NoStandalonePhpUnderPublicTest`).
3. **Four files deleted by named commits that state why** — `public/robots.txt` (`60a3afab7`,
   replaced by tenant-aware sitemap generation), `resources/views/order/create.blade.php` and
   `edit.blade.php` (`903a07f83`, *“two dead views go”*), and
   `tests/Unit/Database/CodCollectionEventsStillAbsentTest.php` (`9c452e71f`, a *still-absent* test
   correctly retired when the table it asserted the absence of was created).
4. **A retired feature, and this is the one that looked like lost work.** `origin/p1e/agent2-security`
   carries a 14-file **Chatwoot** integration — six services, two models, a listener, two language
   files, two views and two controllers — absent from the tip. It was **deliberately superseded by
   the approved Store Syria × Lynomia architecture**, and the retirement is recorded at both removal
   sites rather than only in a report: `routes/web.php` names the nine retired routes in place, and
   `EventServiceProvider` explains why `OrderPaymentStatus` is kept with no listeners. The two
   `chatwoot_*` migrations remain, because dropping production tables is GATE F territory.

### Two known security artefacts, with their reach measured for the first time

Neither was opened. Both are already registered findings; what is new is **how far they reach**,
which is the span any history-rewrite remediation has to cover and which no document stated:

| artefact | blob | in `main`'s tree | in #144's tree | remote branches whose tree carries it |
|---|---|---|---|---|
| `storesyria_ecommercego.sql` (incident `#120`) | `d3d42e68` | **no** | **no** | **10 of 225** |
| `.env` (`APP_KEY`, three `DB_*`, one gateway password) | `aa5c75b8`, 1,047 bytes | **no** | **no** | **30 of 225** |

**AND ONE OF THIS PROJECT'S OWN DOCUMENTS IS WRONG ABOUT THE FIRST ROW, IN THE DIRECTION THAT
OVERSTATES THE EXPOSURE.** `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` says in one place that *“the
production dump is still in main's tree”* and in another that *“the file is no longer in main's
current tree (removed by commit 32f562c4)”*. The second is right: `git ls-tree origin/main
storesyria_ecommercego.sql` is **empty**, and `32f562c43` is reachable from both `main` and #144.
The stale claim also cites PR #122 as the thing that *would* remove it, which already happened by
another route. **What is NOT fixed, and is the real finding, is that both blobs remain reachable in
history** — `git cat-file -e 3935dee8:storesyria_ecommercego.sql` still succeeds — so the
remediation is a history rewrite plus credential rotation, both owner actions, and `#120`'s
confidentiality obligations stand. Key names were counted; **no value was read**, which is the
discipline `docs/security/P1-SEC-40-INCIDENT.md` already uses.

### What this session changed

Four commits on `claude/affectionate-mendel-298yrd`, all documentation, generators or tests — **no
application code was touched**, which is why §3's carried-forward evidence still applies:

1. **Both human-review packs re-measured onto this candidate.** Each had been frozen at
   `e3d612cf8` and each names its own staleness check; running the security pack's own check showed
   **179 files / +12,932 / −2,299** of drift, so both were genuinely stale. Seven new unticked
   security items and three new financial ones were added, and **a false claim in the security pack
   was corrected**: it asserted the secret scanner had not been modified, where the diff is **+28
   lines** — a narrowing that is *why* the scan is green, which a reviewer must know.
2. **The Laravel architecture graph refreshed and its generator committed.** The previous report
   told a reader to *“regenerate with the scratchpad build scripts”*, and those scripts were never
   committed, so the instruction was not executable.
3. **The gap register reconciled** — §2.
4. **Two container facts recorded in CLAUDE.md**, both of the class it already warns about: a claim
   about the machine that two accounts had read as a project blocker. `composer install` fails here
   under its own defaults and succeeds with `COMPOSER_MAX_PARALLEL_HTTP=1`; without that, no local
   suite can run at all, which is what made the second of the two sessions unable to verify
   anything locally.

### Tooling, for whoever reads this next

All twelve committed project skills, the `tenant-authz-reviewer` agent, `/tenant-check` and the
protected-paths hook were present and were self-tested in both directions. Two of the three
requested extensions **installed cleanly through the non-interactive `claude plugin` CLI**, which
the previous account had recorded as not installable through the interactive one: *You Should Know*
(`builtin`) and *Handoff* (`v0.2.1`, configured at an 80% threshold). Handoff's hook module was read
before being enabled — one type-only import, no `fetch`, no `child_process`, writes only under
`${HOME}/.claude/handoffs/` — and only that one plugin was taken from its marketplace. **Graphify
was NOT run**: its documentation claims local extraction but does not establish zero egress, and
its hosted MCP and semantic passes are authenticated remote services, so the owner's condition
(*only if local-only operation can be verified*) was not met. **Account-level plugin state lives
outside both repositories and does not transfer**, so the durable GitHub handoff remains the thing
that carries over — which is why this package, not a plugin, is where the state is written down.

---

## 11. The 2026-12-12 final execution — the five named defects, the reconciliation, and why the merge did not happen

**THIS SECTION IS THE ANSWER TO THE OWNER'S FINAL DIRECTIVE** (*"complete any real remaining product
defects … final requirement reconciliation … final merge … deliver the final closure"*). It is
appended rather than folded into §§6–9, because four of those sections previously said the opposite
of what is true now and a reader needs to see which claim replaced which.

### 11.1 The five named defects — four were already fixed and the documents said otherwise

The directive named `GAP-255`, `GAP-962`, `GAP-1401`, `GAP-346`/`GAP-347` and `GAP-1409` as still
unresolved *in the latest financial and closure documents*. That was accurate about the DOCUMENTS
and wrong about the CODE. Each was measured against the merged tree rather than read off a row:

| id | measured state | what was stale |
|---|---|---|
| `GAP-255` | **CLOSED** 2026-12-02 under owner decision `H4`. `FulfilmentStateMachine::UNWRITABLE_TARGETS = [PENDING]` with `refusalForTargetState()` composed at all **three** doors that assign `delivered_status` — the courier webhook included, which is the door whose principal is a third party — and both cancel URIs share one handler gated on `delivered_status == '0'`. `InTransitCancelWaypointTest` **13 passed / 294 assertions** | §6 listed it as an open owner decision; the security and financial packs each asked a human to *"confirm you are content for this to ship open"* |
| `GAP-1409` | **CLOSED** 2026-12-05 by `9c452e71f` — **the day after it was raised.** A top-level, discoverable, executable migration creates `cod_collection_events`; it is **not** the parked GATE F draft but a definition derived from the current implementation with four disagreements against that draft resolved, carrying the owner's dev/test authorisation verbatim | §6, §7 item 7 and both review packs all said *"no executable migration creates that table"*, and cited a guard that had been rewritten in the same commit to say the opposite |
| `GAP-1401` | **CLOSED** on both paths. `P4-F118` (2026-12-06) found `apply_coupon()`'s scope predicate INVERTED; a third ruling that day fixed the **preview** rather than the charge. Re-measured: 93.00 charged, 7.00 recorded, and the row reconciles | §6 put the representation question to the owner; it is moot |
| `GAP-346` | **BOTH findings closed.** `J18` was **answered 2026-12-03** and the repair landed `167b72255` / `f8f1eb3f0`: module ON now charges **72.00**, the control's own figure, and the assertion that pinned 80.00 is **INVERTED** | the register row read *"still owner-gated on `J18`"* for nine days after `J18` was given |
| `GAP-962` | **ENGINEERING DONE** (`18849b225`, 2026-12-05): the widening migration is discoverable, idempotent and partial-run-safe, measured on a real 10.11.14-MariaDB. **Two human items remain** — the independent financial review and the owner's production call | the row's lead word read *"OPEN"* while its own tail already recorded the completion |
| `GAP-347` | **GENUINELY OPEN, AND ACTIONED** — see §11.2 | its census was narrower than the truth: five `PRICE-*` requirements had no matrix row, not two |

**NO PRODUCTION ACTION WAS TAKEN.** Every migration named above is development and test schema
preparation, which the directive authorises in terms; production execution stays unauthorised and
is recorded as the owner's in each place it appears.

**THE REVIEW PACKS MATTERED MORE THAN THE REGISTER HERE, AND THE DIRECTION OF THE ERROR IS THE
POINT.** All four stale premises **overstated** the exposure — they asked the one scarce human pass
to accept defects that are fixed, which would have spent it on the wrong questions and left the
real ones unasked. Each item now carries the superseded sentence verbatim, the measurement that
replaced it, and **what to review instead**: the COD release arithmetic and recording door rather
than a hold that is not there; the exchange and restock arithmetic rather than a decision to block
`GAP-255`; the declared layer priority rather than an engine divergence; per-line coupon semantics
rather than a representation question; the widened decimal scales rather than an acceptance of
integer rounding.

### 11.2 `GAP-347` — six approved pricing requirements that no tracker had ever carried

`PRICE-001`…`PRICE-007` are the seven decisions of §04-E التسعير. Until 2026-12-12 this
matrix carried a section for **one** of them. Six were written, in the shape the four recovered
Phase 04 requirements received on 2026-11-26, every status grounded in evidence that already
existed:

| id | requirement | status |
|---|---|---|
| `PRICE-001` | one central pricing engine | PARTIALLY IMPLEMENTED — the recorded breach is repaired; **two engine bodies** remain behind one seam, which is a vendored-code rewrite the WorkDo boundary reserves |
| `PRICE-003` | prices for variants, customisations and bundles | PARTIALLY IMPLEMENTED — variants and bundles priced; **a customisation carries no price at all**, deliberately, and whether it may is the owner's |
| `PRICE-004` | explicit discount-priority rules | **VERIFIED COMPLETE** — five declared layers, and `LAYERS` is checked against `PRIORITY` so a forgotten layer fails rather than sorting last |
| `PRICE-005` | never auto-pick the lowest price, never auto-stack | **VERIFIED COMPLETE** — and the legacy `STACK_ALL` regime is the owner's **explicit compatibility policy** under Decision 4, not a gap |
| `PRICE-006` | preview the final price and explain it | PARTIALLY IMPLEMENTED — built for the merchant and pinned to the charge; **the shopper gets totals, not an explanation**, which is Phase 03's tree |
| `PRICE-007` | server calculation, stored original price detail | PARTIALLY IMPLEMENTED — both clauses built; **two recorded, non-charging columns** still read the request for a caller's own coupon, open under `P4-F120` |

**THE OPEN POPULATION ROSE BY FOUR AND THAT IS THE CORRECT DIRECTION.** Two promotions against four
requirements that were open the whole time and invisible. A reconciliation that only ever reduced
the open count would be the silent scope reduction §4.1 forbids.

### 11.3 The requirement reconciliation — one label moved, seventeen correctly held

The directive's warning was *"zero NOT IMPLEMENTED rows does not prove that all PARTIALLY
IMPLEMENTED requirements are complete."* Every `PARTIALLY IMPLEMENTED` and
`IMPLEMENTED - VERIFICATION INCOMPLETE` section was swept for the one shape a label can be wrong in
unnoticed. **18 matched, each was read, one moved:** `P01-LEDGER-MIG-04` → `VERIFIED COMPLETE`, both
clauses satisfied and re-verified by execution (67 passed / 167 assertions, both declared outcome
sets empty).

**The seventeen that stayed are tabulated row by row in the matrix**, and the finding is the opposite
of a backlog of mislabelled rows: the open population is open mostly for reasons **not engineering's
to close** — owner decisions on material money, price, stock and public-API behaviour, human
acceptance that `P06-08` rules a measurement cannot substitute for, two environment blockers, and
named engineering with defined scope. Three further rows carried stale **bullets** rather than stale
labels and were corrected in place.

### 11.4 The merge — AUTHORISED, PREPARED, AND NOT PERFORMED

**The owner's authorisation is conditional and the condition is not met.** The directive reads
*"once mandatory checks and genuine reviews are satisfied, merge PR #144 into `main` using a merge
commit"*, alongside *"do not fabricate approvals."* Measured on `e829755c5`:

| gate | required | actual |
|---|---|---|
| human security review | the line `SECURITY-DIFF-REVIEW: completed`, on its own line, in PR #144's body | **0 occurrences** — checked with a CR-stripping, trimming scan, the same comparison the gate makes |
| independent financial review | `FINAL-FINANCIAL-REVIEW-EVIDENCE.md` worked through | **12 items, 0 ticked** |
| GitHub reviews on PR #144 | at least one genuine review | **0** |
| required checks | all green | `mergeable_state` = **`unstable`** — *"Security-sensitive diff: human checklist"* is the failing one, correctly and by design |

**SO THE MERGE DID NOT HAPPEN, AND NOTHING WAS DONE TO MAKE IT POSSIBLE.** No marker was written, no
checkbox ticked, no check disabled, no branch protection bypassed, no review self-attested. The
attestation marker's standalone count is **0** in every live document and in the pull request body,
and remains **2** repo-wide — both in the archived PR #3 files the security pack already discloses.
The two human actions are §9's items 1 and 2, unchanged except that the evidence behind them is now
measured onto this candidate and four of their premises have been corrected.

**WHAT IS DIFFERENT FROM THE 2026-12-12 FREEZE** is only that the blocking list is shorter and more
accurate: four of the eight owner decisions §6 enumerated are struck as decided or discharged, and
`GAP-962` is narrowed to its two human items. **Engineering has nothing left that it is authorised
to do on this candidate.**

---

### 11.5 The last three measurements — including a defect in this package's own handover

Three things were measured after §11.4 was written. Each changes what the next reader should do,
and the first is a real defect in the handover this package depends on.

**(a) THE MANDATORY CHECKLIST DID NOT SAY HOW TO RECORD THAT IT WAS DONE — fixed in `ef3ec2861`.**
Measured: the acknowledgement line occurs **0** times in `.github/SECURITY-DIFF-REVIEW.md`, the
file a human is *required* to work and the file the failing CI job names, and **0** times in the
28 KB `docs/security/HUMAN-REVIEW-GATE.md` that documents the gate's design. **The claim is bounded,
because the generous reading of it is wrong and worth refusing here:** the line IS named in
`flag-sensitive-diff.sh`'s own error output and in §9 item 1 of this package, so it was not
undocumented. What was missing is the one place a reviewer actually ends up — the checklist the CI
error tells them to open. Working its eight questions start to finish left them with no statement
of how to record completion, and sent them back to a CI log or a shell script for the last step of
the one control standing between a sensitive diff and `main`. The checklist now carries a
`## How a human records that this checklist is done` section: the line, quoted inside a fence, and
the four properties that make a near-miss not count — the `grep -qxF` whole-line comparison (so
backticks, a blockquote, surrounding words and *prose that denies it* are all rejected, which is
`P1-SEC-53`, where the gate's own red warning satisfied the gate by quoting the marker); that a
fenced block is rejected too, which is why it is safe to quote there and is driven by name in
`SensitiveDiffGateTest::test_the_marker_must_BE_a_line_not_appear_in_one`; that it must be in the
pull request **body**, because a push has no body and the old push-side source was the author's own
commit text; and that editing the description re-runs the gate, so nobody needs a cosmetic commit.
It also says in terms that only the human reviewer may add it, that no assistant may add it on
anyone's behalf **or at anyone's instruction**, and that no assistant may tick a box in the
evidence pack. **`ef3ec2861`'s own commit message overstates this by one step** — it says the
string *"lived only in `.github/scripts/flag-sensitive-diff.sh`"*, which overlooks §9 item 1 of
this package and the job's error output. The commit is pushed and history is not rewritten here, so
the bounded statement above is the correction of record. Verified with the gate's own normaliser
rather than by inspection: that file yields
**0** standalone unfenced occurrences; the same awk over **every tracked markdown file** finds them
only in the two pre-disclosed `PR3-ATTESTATION-S21.md` / `PR3-DESCRIPTION-ARCHIVE.md` archives; and
`tests/Support/Security/bin/verify-attestation-gate-scenarios.sh` is **58 passed, 0 failed** after
the edit.

**(b) THE ARCHITECTURE GRAPH NEEDS NO REFRESH, AND THAT IS MEASURED RATHER THAN ASSUMED.**
`git diff --name-only b74cff460..HEAD -- app routes config database bootstrap` returns **0 files**.
Everything that has changed since the graph was built is under `docs/`, three files under
`tests/Unit`, and `CLAUDE.md`. The committed Laravel graph (source commit `b74cff460`) therefore
still represents the first-party source exactly, and the next session should **reuse it, not
regenerate it**; its generator is committed at `docs/architecture/tools/`, and the Flutter graph is
on that repository's `main`.

**(c) BOTH BLOCKING SUITES ARE GREEN ON THIS TREE.** `--testsuite=Unit`: **10,204 passed, 1 skipped,
0 failed, 367,191 assertions** in 571.90s. `--testsuite=Contract`: **138 passed, 0 failed, 1,135
assertions** in 17.65s. One integrity note, because that Unit run spanned the edit in (a): the only
file whose *content* changed while it ran was `.github/SECURITY-DIFF-REVIEW.md`, and the single
reference to that path anywhere in `tests/Unit/` is line 12 of a docblock in
`SecurityAttestationWiringTest` — prose, not a read — so the figure is a measurement of one tree,
which is the condition `CLAUDE.md` §3 sets for believing a long run at all. Both of §3's
indicative counts (8,934 and 74) are now low; nothing asserts them, and they are quoted here as
measurements, not restated there as figures.

**THE MERGE GATE, RE-MEASURED ON THE FINAL HEAD `ef3ec2861` AFTER ALL OF THE ABOVE:** PR #144 has
**0** reviews; the live body holds **0** standalone unfenced marker lines under the gate's own
normaliser; the security pack is **18 unticked / 0 ticked** and the financial pack **12 unticked /
0 ticked**; `mergeable` is `true` and `mergeable_state` is **`unstable`**. **That last value is
worth stating precisely, because it is the one that could be misread as permission: `unstable`
means GitHub would let a merge through, not that the merge is authorised.** The owner's condition is
*"once mandatory checks and genuine reviews are satisfied"*, and the reviews are not satisfied. The
absence of a technical block is not the presence of a review, so the merge still did not happen.

---

### 11.6 A BLOCKING CI GATE WAS RED AND EVERY DOCUMENT SAID IT WAS GREEN

**This is the one finding in §11 that was not already known, and it contradicts a sentence this
package, `PROJECT-STATE.md` and `CLAUDE.md` all carried: that the only red check is the human
checklist.** It was found by a safety-net check-in reading the check runs, not by any local suite.

**Measured on `c124d6b66`:** the `Secret scan` check run is **`failure`**, at step 3,
*"Diff screen (no dependencies)"* — which the job's own comment identifies as the **BLOCKING**
layer of the two (*"it only sees changed lines, so it fails exactly when a NEW secret is
introduced"*). The `Gitleaks (full history)` step after it is `skipped`, so the reporting layer
never ran either. Reproduced locally with the job's own invocation,
`.github/scripts/scan-secrets.sh <pull-request-base-sha> .`: **exit 1, one hit**, at
`docs/development/FINAL-SECURITY-REVIEW-EVIDENCE.md:329`.

**The cause, and it is the hazard this repository documents at length.** That line was prose *about
the scanner* which pasted the scanner's own digit-bearing fixture verbatim, in order to show that
`NARROWING 3` had not widened into a hole. A digit is precisely what `NARROWING 3` does not exempt
(`^[a-z]+(_[a-z]+)+$`, anchored and digitless) — that is the entire reason the fixture exists — so
**the sentence demonstrating the narrowing's limit became the one credential-shaped literal the diff
adds.** The sibling line directly above it, which quotes two digitless name-mappings, is correctly
exempt; verified by applying `NARROWING 3`'s own regex to it rather than by reading it. Fixed in
`d619cc709` by citing `tests/Unit/Ci/SecretScannerCoverageTest.php` — which `EXCLUDE_RE` exempts
*because* a coverage test must contain credential-shaped values — and describing the difference in
words. No rule was narrowed, no path excluded, no value invented, and the pack is still **18
unticked / 0 ticked**. Re-run on the committed tree: **exit 0**, *"no credential-shaped literals
added in 4837 changed file(s)"*.

**Two things about this are worth more than the fix.**

**(a) IT WAS INTRODUCED BY `b74cff460`, THE SAME COMMIT WHOSE TEXT REPORTED THE SCAN GREEN.** Three
paragraphs above the offending line, that commit wrote *"The scan is now green (re-run on this
head: … exit 0)"*. **That claim was true when it was measured and false by the time it was
written** — the note broke the gate it was reporting on. It is superseded in place in the pack
rather than deleted. The general rule, which is already in `CLAUDE.md` §3 and earned another
instance here: a measurement taken before an edit is not a measurement of the edit.

**(b) “EVERY AUTOMATED CHECK GREEN” WAS A CLAIM ABOUT `12f65c659`, AND IT WAS STILL BEING QUOTED AS
CURRENT NINE COMMITS LATER.** The claim was never false; it was **stale**, and it was stale in the
direction that matters, because it was the sentence a reader used to conclude that only a human
could move the board. **Local suites could not have caught this**: the Unit, Contract, governance
and Ci suites are all green on this tree, and this gate does not run in any of them — it runs over
`BASE...HEAD`, a thing only CI computes. One practical note for the next person, because it wastes
a cycle otherwise: `scan-secrets.sh` diffs `BASE...HEAD`, so an **uncommitted** fix is invisible to
it and a local re-run fails identically until you commit.

---

### 11.7 THE AUTOMATED HALF OF THE MERGE CONDITION IS NOW SATISFIED, MEASURED ON A SETTLED BOARD

§11.5 and §11.6 were written while CI was queued or running. **This is the first fully settled
board on a current head, and it is the evidence the "mandatory checks" half of the owner's merge
condition rests on.** Read on `dc822f2ed` at 01:57Z on 2026-12-13, when every one of the **13**
check runs had reached `completed`:

| | |
|---|---|
| `success` | **12** |
| `failure` | **1** — `Security-sensitive diff: human checklist` |

The twelve: both REQUIRED Tests jobs (`clean install from composer.lock` and
`PayHere excluded and NOT fixed`), `Merge-base regression gate (new failures only)`,
`Secret scan`, `Static checks`, `Dependency advisories (composer audit)`,
`MySQL verifications (the real-engine roster)`, `Browser checks`, `Capture-assertion gate`,
`Is the PayHere blocker still there? (report)`, `Security-sensitive diff: human approval`, and
`Security-sensitive diff: push report (non-blocking)`.

**Three of those deserve to be named rather than counted.**

**`Secret scan` is green**, which closes §11.6 in CI and not merely locally — the fix in
`d619cc709` is confirmed by the gate itself.

**The `Merge-base regression gate` is green, and it is the most informative result on the board.**
It runs the Feature suite twice, at HEAD and at the base, and reports only failures that are NEW.
It found none. That is the strongest evidence available that this session's eight commits changed no
behaviour, and it agrees with the independent structural measurement in §11.5(b): across
`b74cff460..dc822f2ed`, `git diff --name-only -- app routes config database bootstrap` is **zero
files**.

**Both REQUIRED Tests jobs are green, and they ran the one suite this session never ran locally.**
The Feature suite was reused on the owner's instruction (*"if no source code has changed and
existing required checks remain valid, reuse their evidence"*), so CI is the only place it was
measured on this tree — and its gate asserts the outcome SET in both directions against
`.github/known-test-outcomes.json`, which currently declares **0** expected failures and **0**
expected skips. A green there is therefore a stronger statement than a passing run: it says the
suite's outcomes are exactly the declared empty set, with no undeclared failure and no
unexpectedly-passing declared one.

**WHAT THIS DOES AND DOES NOT CHANGE.** The owner's condition is *"once mandatory checks and genuine
reviews are satisfied"*. **The first clause is now satisfied and measured; the second is not, and
nothing on this board moves it.** The single red check IS the human gate, and it stays red until a
person adds the acknowledgement line themselves. Re-measured at the same moment: PR #144 has **0**
reviews, the body holds **0** standalone unfenced marker lines, the security pack is **18 unticked /
0 ticked**, the financial pack **12 unticked / 0 ticked**, and `main` is still `4e878b8df`. **So the
merge still has not happened, and the list of things standing in its way is now exactly two, both
human, both in §9 items 1 and 2.**

---

## What this package does not do

It does not merge anything, retarget any pull request, deploy anything, touch production, rotate any
credential, open the dump of incident `#120`, record any human approval, or reduce the approved scope
to make closure easier. All four states other than verification remain exactly as §0 states them.
