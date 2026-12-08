# Prepared pull request description

**This file is a prepared deliverable, not a status record.** Creating the pull request itself was
refused by this environment's permission classifier on two attempts (`[Undermining Oversight]`), so
the text is committed here rather than lost. Opening the PR is an owner action:
`claude/wizardly-turing-yx6ndm` → `feature/phase-06-saas-super-admin`, **as a draft**. Nothing was
split, renamed, encoded or re-routed to work around the refusal.

---

## Title

`Audit #137: final sweep, roster repair, and the two findings it surfaced`

## Body

Final `#137` audit sweep and the corrections it produced. **Draft, and not proposed for merge** —
Phase 02 and later are authorised for isolated engineering only, and no phase after 02 is authorised
to merge or release.

### What this is

Three commits on top of the previously frozen candidate `73a69102e`. Every `app/`, `config/` and
migration edit in them is **comment-only**, proved by comparing PHP token streams with comments
stripped: 15 such files, **0 real code changes**. The only executable changes are under `tests/`.

### Why it exists

A blocking CI gate was red on the frozen candidate, and the real-engine verification roster turned
out not to be measuring what its record claimed.

- **`scan-secrets.sh` was red** on a fabricated Stripe fixture sitting at exactly the rule's
  16-character floor. Fixed by changing the **value** — the regex, the exclusion list and the
  assertion are all untouched, and a real key is still caught in that same file. It then went red a
  **second** time because the register row documenting the fix quoted the literal; fixed the same
  way, with no `docs/` exclusion added (`GAP-1414`). Now green across 2,685 changed files.
- **The roster's recorded "0 failed, 0 SKIPPED" was not reproducible.** It had been obtained while
  an untracked `database/database.sqlite` existed. Without it: 84 passed, 13 failed, plus 4 scripts
  the runner never invoked. After repair: **101 invocations, 101 passed, 0 failed, 0 skipped**, with
  that file absent.

### What it found that is not an instrument problem

**`GAP-1409` is a production blocker, recorded and not softened.** `J270` gates `J20`:
`CodSettlementRule::mechanismIsAvailable()` is a fail-closed
`Schema::hasTable('cod_collection_events')`, and **no executable migration creates that table** —
the only creator is a `.draft` in a subdirectory, which Laravel's non-recursive migration `glob`
cannot reach. The GATE F containment guard states the same fact independently. Deploying as-is holds
the merchant wallet credit on every cash-on-delivery order with no in-product way to record the
releasing evidence; gateway orders are unaffected. That is the fail-closed ruling reaching its own
consequence, so nothing was changed in either direction and no operator bypass was added. **Owner
decision required.**

**`J310`'s shortfall ledger is substantiated for the first time.** Its harness had been granting
`0.00` in every scenario because its hand-built substrate omitted `customers.deleted_at`, and
`ReferralRewards::grantFor()` converts any `Throwable` into a silent `0.0`. Repaired, it measures
`granted 12.35, recovered 12, shortfall rows 1, total 0.35` against a whole-unit control writing no
shortfall row. The underlying integer-column defect stays **recorded and unfixed** — widening it is
the owner decision held as `GAP-962`.

### Gates, on this head

| gate | result |
|---|---|
| Unit (CI-blocking) | **8936 passed · 1 skipped · 0 failed** (141,950 assertions) |
| Contract (CI-blocking, the Flutter API contract) | **75 passed** (397 assertions) |
| Feature | **17,570 passed · 1 skipped · 0 failed** (170,490 assertions) |
| Known-outcome manifest, both directions | **exit 0**, nothing undeclared; manifest untouched |
| `scan-secrets.sh` | **green** — 2,685 changed files, 0 hits |
| Guard sweep | **8 guards, 7 green**; `guard-no-new-root-uploads` red **by construction** (36 paths, owner decision D11) |
| Real-engine MySQL roster (10.11.14-MariaDB) | **101 / 101 passed / 0 failed / 0 skipped** |
| Flutter `pub get --enforce-lockfile` | exit 0, `pubspec.lock` **sha256-identical** |
| Flutter `analyze` | **0 errors, 0 warnings, 248 infos** — at the declared ceiling |
| Flutter `test` | **2720 passed · 80 skipped · 0 failed** |
| Attestation gate scenarios | **58 passed, 0 failed** — this verifies the gate *refuses* without a human attestation; it grants none |

`.github/known-test-outcomes.json` is **untouched** by these commits: `expected_failures: 0`,
`expected_skips: 1`. Nothing was declared away. 443 tracked uploads preserved, **0 removed**.

### What this does not establish

No human acceptance of any kind has been obtained, and silence is not acceptance. No production
access, migration, deployment or credential rotation was performed or is authorised. The `APP_KEY`
in git history remains unrotated. Incident `#120`'s dump was not opened. The separation of
engineering completion from human-acceptance and production-only blockers is in
`docs/development/FINAL-CLOSURE-PACKAGE.md`, with the reviewer's checklist in
`docs/development/FINAL-SECURITY-REVIEW-EVIDENCE.md` and `.github/SECURITY-DIFF-REVIEW.md` left
**unticked** for the authorised reviewer.

---
_Generated by [Claude Code](https://claude.ai/code)_
