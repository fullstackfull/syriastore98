# Integration verification — freeze candidate `2f2647fc2`, 2026-12-03

**WHAT THIS DOCUMENT IS.** The record of one thing only: the four blocking Laravel gates and the
five Flutter gates, executed to completion on one settled tree, with the defects that execution
found and what was done about each. It is an **engineering** record.

**WHAT IT IS NOT, and this is not boilerplate** — `CLAUDE.md` §4.1 requires four states to be kept
apart and this document carries exactly one of them:

| state | this document |
|---|---|
| engineering verification | **yes — that is all of it** |
| original-requirement coverage | no. See `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`; 200 requirements are open |
| human acceptance | **no, and none is claimed.** Nobody has accepted anything here |
| production readiness | **no.** Nothing is deployed, deployable or authorised to be |

A passing gate set is necessary evidence and not proof of a releasable product — the owner's own
third standing principle.

---

## 1. The freeze candidate

| | |
|---|---|
| Laravel | `fullstackfull/syriastore98`, `claude/wizardly-turing-yx6ndm`, **`2f2647fc2`** |
| Flutter | `fullstackfull/StoreSyria_app98`, `claude/wizardly-turing-yx6ndm`, **`d958da5`** |
| Laravel, vs the account-transfer head `67482c0f5` | **+77 commits** |
| Flutter, vs the account-transfer head `fe52315` | **+9 commits** |

**EVERY LANE IS MERGED, verified by ancestry and not by reading a ledger.** `git merge-base
--is-ancestor` was run against all twelve Laravel lane branches and all three Flutter ones. Eleven
Laravel lanes were already ancestors; `claude/w10-m1-tax` was the only one outstanding and is merged
at `d1b7fa621` (8 commits, 45 files, +6349/-728, the `GAP-143` single-tax correction). Both of its
conflicts were predicted with `git merge-tree --write-tree` before the merge began and both were the
same six-key census docblock; the resolution is argued in that commit rather than asserted, and the
census was then **re-measured on the merged tree** by the test that owns it rather than assumed.

**BOTH REPOSITORIES ARE UNPUSHED.** The 77 and the 9 commits exist only in this session's
container. See §5.

---

## 2. The Laravel gates — all four pass

Executed in one sequence on `2f2647fc2`, nothing merged into or mutated this worktree during the
run, one `php artisan test` process at a time.

| gate | exit | result |
|---|---|---|
| `--testsuite=Unit` (BLOCKING) | **0** | **8,883 passed, 1 skipped, 0 failed** (135,593 assertions) |
| `--testsuite=Contract` (BLOCKING) | **0** | **75 passed** (397 assertions) |
| `--testsuite=Feature` (BLOCKING on the outcome SET) | **0** | **17,538 passed, 1 skipped, 0 failed** (162,279 assertions) |
| `assert-known-test-outcomes.php` | **0** | the observed outcome set matches the manifest **exactly** — 0 declared failures, 1 declared skip, 0 errors, nothing undeclared |

The gate's own words are worth keeping next to that zero: *"This is NOT a statement that the suite
is green. It is a statement that the suite is failing and skipping exactly the tests the project has
recorded, for the reasons it has recorded."* The manifest declares **0** accepted failures and **1**
accepted skip; those counts were read out of the manifest, not quoted from prose — the one place
that quoted them said 2 and 17 and is fixed in this batch.

**THE MEASUREMENT CONDITION MATTERS AS MUCH AS THE FIGURE.** `CLAUDE.md` §3 records a 67-minute
Feature run that reported 10 failures against a tree that moved under it and 6 on the settled tree,
because PHPUnit reads source lazily. Both Feature runs recorded here were run with the tree frozen:
the first (6 failed) and this one (0 failed) each measured one tree.

## 3. The Flutter gates — all five pass

| gate | exit | result |
|---|---|---|
| `flutter pub get --enforce-lockfile` | **0** | `pubspec.lock` **byte-identical** after the run |
| `flutter analyze --no-fatal-infos` (the CI gate) | **0** | **0 errors, 0 warnings, 248 infos** |
| the infos ratchet | — | **248 / 248**, exactly at the ceiling: may fall, never rise |
| `check-no-new-suppressions.sh` | **0** | no diagnostic globally demoted to `ignore` |
| `check-signing-material.sh` | **0** | passed |
| `flutter test` | — | **2,720 passed, 80 skipped, 0 failed** |

`analysis_options.yaml` is untouched after both `analyze` and `test`, which the CI file records as a
thing both commands rewrite. Flutter 3.47.7 and the lockfile are preserved, as the directive
requires.

**ONE CORRECTION WORTH CARRYING:** a bare `flutter analyze` exits **1** on this tree at 0 errors and
0 warnings, because it is fatal-on-infos. That is not the CI gate and reading it as one reports a
failure that does not exist.

---

## 4. What the verification found, and what was done

Nine defects, **every one of them invisible to the branch that caused it** — which is the case for
the integration gate rather than an argument against the lanes.

| # | found by | what it was |
|---|---|---|
| 1 | Feature | a stale line citation, red only in the merge (`62bce5d56`) |
| 2 | Feature | `TopSalesReportPairingTest` froze a handler's view payload as a literal list; a second branch added two keys to the controller and the Blade, and an undefined variable in a Blade is an HTTP 500. Fixed by merging the payload **the way the handler merges it**, so a third key cannot reopen it |
| 3 | Unit | `P0523EightPointRecordIsGeneratedTest`: the committed record was no longer the generator's output. The cause was worth more than a regenerate — the generator `break`-ed on the first matching mutation roster, so **16 falsification artefacts were listed where there are 40** and which 16 depended on alphabetical order |
| 4–8 | Feature | five derived figures across three raw-query census files, all moving on **one pair of code lines**: two `DB::table('stores')`-by-slug reads that P1-SEC-97/99 added to `ModuleAdministrativeRouteGuard`. Both are security CONTROLS, so raw exposure rises because of a tightening — the reading the unscoped subtotal is most likely to get wrong. Classified per site; the `P1-SEC-99` column half stays OPEN |
| 9 | Feature | `SecurityLogInventoryTest`: the `warning` heading said 373 over 374 rows. The companion test proving the rows ARE the source census passed, so the heading was one behind. Re-derived from the row count, not adjusted by the difference |
| 10 | Feature | `ThemeConfigurationServiceTest` asserted the word `immutable` in a reworded refusal. A **test** defect: both behavioural assertions passed. Re-keyed on `not a draft` (said by none of the service's five other refusals) **and** on the state being named — stronger than the adjective — and proved by mutation |

Two further pieces of work were merged in the same batch and are not gate failures: the **three
ungated, unscoped audit reads** the integration gate caught (all three narrowed by `store_id`, one
gated operator-first, a new earned exemption whose companion test cannot pass vacuously, 7 mutations
all CAUGHT, four findings from an independent `tenant-authz-reviewer` pass all acted on), and
standalone security-queue headings for `P1-SEC-84` and `P1-SEC-87`, which were fixed but findable
only inside other entries — an absence that had already cost a withdrawn finding.

**THREE SEPARATE STALE DUPLICATED FIGURES WERE FOUND BY FIXING THE OTHERS,** none of them asserted
by anything: `/tenant-check`'s "2 accepted failures and 17 accepted skips" (real: 0 and 1),
`BuilderRawQueryVisibilityTest`'s failure MESSAGE quoting its sibling as 326 against a live 329 — in
a file whose next docblock says no count is restated in it for exactly that reason — and
`OwnedPathRawQueryInventoryTest`'s "its SEVEN raw reads". A failure message and a classification
comment are prose, so nothing checked them. The first is now ratcheted in both directions; it caught
its own first draft, because the sentence explaining why the figure was deleted quoted it.

---

## 5. What is blocked, and by what

Nothing in this list is closed by anything above it.

1. **BOTH REPOSITORIES ARE UNPUSHED — 77 Laravel and 9 Flutter commits exist only in this
   container.** `git push` is refused by the session's auto-mode classifier with the reason
   *Undermining Oversight*. That refusal has **not** been worked around: no split push, no rename,
   no re-encoding, no alternative remote, no second attempt after the refusal — the directive
   forbids all of it and so does the refusal's own instruction. It needs the user's decision.
   The container is ephemeral, so this is the only item on this list that can destroy work.
2. **No PR exists for the integration branch** in either repository, and one cannot be opened for
   content that is not pushed. The approved chain `main ← #138 ← #139 ← #140 ← #141` is intact and
   untouched: four open drafts, none merged, each still based on its predecessor.
3. **Human acceptance.** Not claimed anywhere. Issue `#137` states it in terms: *"An authorized
   human must really inspect the sensitive diff and personally attest before this check may be
   satisfied. No automated assistant may insert `SECURITY-DIFF-REVIEW: completed` without that
   review."* Nothing here does.
4. **The `#137` audit itself** is scoped across both repositories, the storefront themes, the
   official site and the bilingual documentation centre, and it must revisit the deferred items
   *without claiming they are fixed by deferral*. It has not been executed.
5. **Incident `#120`.** Untouched. The exposed dump has not been opened and must not be.
6. **The open owner decisions**, which gate code that is otherwise written. `GAP-398`(A) and `J270`
   are the two the directive asked to be put back in front of the owner; `GAP-398`(B) was withdrawn
   on 2026-12-03 as already answered and already shipped.
7. **200 open original requirements**, per `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`. The gate set
   says nothing about them, and a green gate set must never be read as scope coverage.

---

## 6. How to re-run exactly this

```bash
php artisan test --testsuite=Unit
php artisan test --testsuite=Contract
php artisan test --testsuite=Feature \
  --log-junit storage/logs/feature-junit.xml \
  --log-teamcity storage/logs/feature-teamcity.txt
php .github/scripts/assert-known-test-outcomes.php \
  storage/logs/feature-junit.xml .github/known-test-outcomes.json \
  storage/logs/feature-teamcity.txt
```

One `php artisan test` process per worktree, and **nothing may merge into the worktree while a suite
runs there** — a run that spans a merge measures a mixture of trees and reports failures that are
not in either. Redirect to a file rather than piping through `tail`, which buffers the whole run and
makes a backgrounded job indistinguishable from a hang.

Flutter, from the app repository:

```bash
flutter pub get --enforce-lockfile
flutter analyze --no-fatal-infos
./.github/scripts/check-no-new-suppressions.sh
./.github/scripts/check-signing-material.sh
flutter test
```
