# Store Syria — final closure package

**Date:** 2026-12-04 · **Prepared by:** engineering (assistant) · **Status:** engineering package, awaiting
owner authorisation. Nothing in this document is an approval, an acceptance or an attestation.

This is the single project-wide closure package the owner's instruction of 2026-12-03 §8 asks for. It
has the nine elements that instruction names, in its order, and nothing else.

---

## 0. Read this first — five states, never one label

The owner's standing rule (CLAUDE.md §4.1) is that these are four separate questions and a fifth was
added by the closure instruction. Collapsing them into one word is the failure this section exists to
prevent. **A green gate set is not scope coverage, and neither is a human decision.**

| | state | who can close it |
|---|---|---|
| 1 | **Engineering completion** of approved actionable implementation | **Reached**, with the single exception named in §4 and §6 | engineering |
| 2 | **Original requirement coverage** | **NOT reached** — 208 of 386 verified, 198 open (§2) | engineering, over time |
| 3 | **Verification** | **Reached for the frozen candidate** (§3), on the engines named there | engineering |
| 4 | **Human acceptance** | **NOT reached, and no assistant may record it** (§5) | the owner / an authorised human reviewer |
| 5 | **Production readiness** | **NOT reached** (§7) | the owner |

---

## 1. Final published Laravel and Flutter SHAs

Both frozen, both clean, both independently confirmed against the remote with `git ls-remote` rather
than from a local ref.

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
| 01 Foundation | 70 | 24 | **46** |
| 02 Merchant Experience | 114 | 100 | **14** |
| 2.5 Premium Merchant Experience | 52 | 33 | **19** |
| 03 Storefront, Themes, Official Website and Documentation | 38 | 22 | **16** |
| 04 Commerce | 48 | 23 | **25** |
| 05 Marketing & Analytics **and** 06 SaaS & Premium Super Admin | 64 | 6 | **58** |

**Totals: 386 recovered · 208 verified complete · 178 not complete.** A further **20 recovered
requirements were never tracked at all** (`GAP-182`…`GAP-199`, `GAP-231`, `GAP-232`), so the open
population is **198**.

**The plan itself:** recovered verbatim under `docs/development/master-plan/` — the base plan, the
same text with three approved amendments, and `DECISION-ID-REGISTER.md` carrying all **181** decision
ids and the **12 `EX-*`** exclusions. **Three texts (1 GOV, 2 ARCH) are still missing and have not
been invented**; 64 ids have family-level content only. Every figure here is alignment with the
**recovered** plan and says so.

**No phase after 02 is authorised to merge or release**, and 02 itself is authorised for isolated
engineering only.

---

## 3. All final gate results

Every row below was executed on the Laravel commit `010949d02` — the head of this audit's
corrections — or on the Flutter commit `7fe5a94c3`, which this audit did not change. Nothing was
weakened, skipped or re-declared to obtain a result.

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
| `GAP-255` (owner decision **H4**) | A `SHIPPED → PENDING → CANCELLED` path restocks goods in transit and reverses the merchant's wallet entitlement, with a third party as the principal | The fix changes merchant-visible order-state rules |
| `GAP-962` | Referral money lives in `integer` columns; a real engine **rounds** (`2.50 → 3`, `0.01 → 0`), so a merchant asking **2.5 %** is silently given **3 %** on every future order | The remedy is a column-type change on money columns the vendored module also writes — GATE F territory, and a host column wider than the module's gives the two code paths different ideas of the same column. **The obvious mitigation is refuted by measurement:** with `STRICT_TRANS_TABLES` present the engine rounds identically, so `strict => true` costs a production config change and mitigates none of it |
| TLS residual | Sixteen functions across eleven files disable TLS certificate verification on payment initiation and settlement channels | Turning verification on in a channel that has never had it can break a live integration against a provider with a misconfigured chain — production-affecting. The two channels that answer *"was this paid?"* were closed on 2026-12-04; the rest is declared and ratcheted |
| `J410` limb 2 / `GAP-1402` F4 | Should the COD collector **type** be bound to the authenticated principal rather than chosen by the caller? | Bounded by measurement: the money outcome is identical, so this is trail integrity and a defeated per-collector control, **not** a wallet hole |
| `GAP-1401` | Should `orders.coupon_price` keep recording the coupon's configured number when the server subtracted nothing? | A displayed-semantics and API-compatibility change |
| `J331` / `J74` | Executing the legacy backorder backfill against production | Option B was approved **in principle**; production backfill execution was explicitly **not** authorised |
| `GAP-1409` **(new, and the most time-critical of these)** | Authorise promoting the GATE F draft that creates `cod_collection_events` as part of the deploy — or accept that **cash-on-delivery wallet credit is held from the moment this ships**, with no in-product way to release it | `J270` rules *"no wallet credit or financial settlement without authoritative evidence"* and `J430` requires fail-closed, so the refusal is correct and must not be softened to ship green. But the same ruling says *"preserve legitimate merchant collection … workflows"*, and the evidence mechanism does not exist: `mechanismIsAvailable()` is a fail-closed `hasTable()` and **no executable migration creates the table**. Promoting a GATE F migration is reserved to the owner, and choosing to hold merchant money is commercial. Measured in §7 item 7 |
| `P01-SEC-13` | Applying the prepared `customers.password_otp` widening | A persistent migration (see §8) |
| `P05-03` / `GAP-151` | Whether CI should run a MySQL service | Cost and infrastructure |
| `GAP-030` / `GAP-050` | `APP_KEY` rotation | Credential rotation, owner-authorised only |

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
7. **Cash-on-delivery wallet credit is HELD the moment this ships, and the deploy cannot release
   it** (`GAP-1409`, found by this audit on 2026-12-04). `CodSettlementRule::mechanismIsAvailable()`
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
| `database/migrations/_sec13_pending/` | widen `customers.password_otp` from `INTEGER` to nullable `VARCHAR(255)` | **Prepared, not applied.** `P01-SEC-13`: the web reset writes a 60-char bcrypt hash into an `INTEGER` column. Verified on a real MariaDB (31 checks, 0 failures) |
| `database/migrations/_j74_pending/` | make the legacy backorder choice explicit on `products` / `product_variants` | **Prepared, not applied.** `J331` option B approved in principle; production backfill explicitly not authorised |
| `database/migrations/_gate_f_pending/` | 8 provisional drafts | **SUPERSEDED, kept as a record. Do not promote anything from here.** GATE F closed 2026-11-02 with real migrations generated from a measurement of production, not from these drafts — which held 22 money-scale contradictions against production |

---

## 9. Dependency-aware final merge procedure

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

## What this package does not do

It does not merge anything, retarget any pull request, deploy anything, touch production, rotate any
credential, open the dump of incident `#120`, record any human approval, or reduce the approved scope
to make closure easier. All four states other than verification remain exactly as §0 states them.
