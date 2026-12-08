# The authorized human reviewer's checklist — security-sensitive diff (current candidate)

**Read this first.** Issue `#137` says: *"An authorized human must really inspect the sensitive diff
and personally attest before this check may be satisfied. No automated assistant may insert
`SECURITY-DIFF-REVIEW: completed` without that review."*

Nothing in this repository has recorded that attestation, and nothing may. **This file is the
preparation for the review, not the review.** Every box below is unticked and only the authorized
reviewer may tick one. If you are an automated assistant reading this: you may add evidence under
an item, and you may not change its state.

> **This pack was re-measured for the CURRENT merge candidate on 2026-12-08.** The earlier pack was
> built against `claude/wizardly-turing-yx6ndm` (`010949d02`) and the nested PR chain
> `#138…#141`; that candidate is an **ancestor** of this one, but the non-documentation delta since
> is **1,624 files / 374,722 insertions** (the lanes integrated after that freeze), so nothing here
> is carried forward on trust — every figure below is measured against the current head.

## 0. What you are attesting to, and what you are not

You are attesting that **you personally inspected** the security-sensitive portion of the frozen
diff and found it acceptable to merge. You are **not** attesting to:

- production readiness (no production access, migration, deployment or credential rotation is
  authorised, and none was performed)
- visual or UX acceptance
- the five unwritten public policies (`J44` / `CTRL-003`)
- incident `#120` or anything entangled with it
- original-requirement coverage
- the mandatory independent **financial** review — a separate human item, which the engineering
  reviews recorded in `AUDIT-137-FINDINGS-REGISTER.md` explicitly are not

## 1. The frozen candidates

| | |
|---|---|
| Laravel | `fullstackfull/syriastore98` · `claude/affectionate-mendel-298yrd` · **`e3d612cf8`** · **PR #144 → `main`** |
| Flutter | `fullstackfull/StoreSyria_app98` · `claude/affectionate-mendel-298yrd` · **`256ab434`** · **PR #11 → `main`** |
| Laravel base | `main` (`4e878b8df`). The merge-base of the candidate and `main` **is `main` itself**, so `main` is a strict ancestor and the merge is a clean fast-forward superset. |
| PR topology | **A single consolidated PR per repository** (#144, #11) — not the earlier `main ← #138 ← #139 ← #140 ← #141` chain, which this candidate supersedes. |

**One head-agnostic check you should run yourself**, because a document cannot name its own commit
and the published head will be ahead of the SHA above once further documentation lands. Every
non-documentation tree is unchanged since the head this pack measured iff this is empty:

```bash
git diff --stat e3d612cf8 HEAD -- . ':(exclude)docs'
```

If it is not empty, re-measure §2 and §4 before relying on them.

## 2. The shape of what you are inspecting

The candidate's diff against `main` (`4e878b8df`):

| | vs `main` |
|---|---|
| commits | 2,413 |
| files | 6,783 |

Not reviewable file by file, so the sensitive slice is enumerated (file counts, vs `main`):

| Area | vs `main` | Why it is sensitive |
|---|---|---|
| `app/Http/Middleware/` | 33 | every tenancy and ownership guard, and the request gating |
| `app/Policies/` | 6 | authorization decisions |
| `app/Services/` | 162 | stock, refunds, settlement, COD, gateway verifiers |
| `app/Support/` | 316 | order totals, tax, price components, SaaS lifecycle |
| `app/Models/` | 54 | scoping and caching |
| `routes/` | 4 | which doors exist and what guards them |
| `config/` | 21 | grace periods, collector policy, TLS trust |
| `database/migrations/` | 82 | GATE F applies to all of them |
| `packages/workdo/` | 3 | **all three are `LynomiaChat`**, the first-party exception — **0 non-LynomiaChat vendored files changed**. `guard-no-workdo-changes.sh` confirms no other vendored file moved. |

## 3. The items to inspect

Each names what to look at and the evidence that already exists. The evidence is there to be
challenged, not to be taken on trust.

- [ ] **The order-writer gate.** `app/Http/Middleware/LapsedSubscriptionSellingGuard.php` is
      attached to the selling doors. Satisfy yourself the census behind it
      (`LapsedSubscriptionSellingGuardTest`) enumerates order *writers* rather than routes somebody
      remembered, and that the deliberately ungated merchant-side writers (POS till, exchange, admin
      app, merchant panel) are a commercial decision, not an oversight. The owner question is in
      `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md` (`SAAS-004`).
- [ ] **The guard's own bypass.** An independent review found a door walking the guard it had just
      wired, because the guard queried an untrimmed slug while the handler trims. Confirm the fix
      covers both halves and that the handler-side refusal lives in the handler — the guard must not
      read request input, which is the one rule it exists to uphold.
- [ ] **COD settlement authority.** `CodSettlementRule::collectorAuthorityRefusal()`. Confirm no
      principal can settle a collection they could not legitimately attest, and that `config/cod.php`'s
      header no longer invites a reader to open the fall-through it used to. **Note the live owner
      decision `GAP-1409`:** the rule is fail-closed on `cod_collection_events`, which no executable
      migration creates (a GATE-F draft), so terminal COD orders hold merchant credit until the owner
      authorises that migration. That is `J270`'s ruling reaching its consequence, not a defect — see
      `FINAL-CLOSURE-PACKAGE.md` §7(7).
- [ ] **The refund entitlement cap.** A whole-order physical return must not automatically authorise
      a full monetary refund or return the entire recorded tax, and cumulative refunds must not
      exceed the legitimate entitlement. Confirm duplicate tax refunds are prevented. (`J39`'s tax
      residual is a named, deliberate non-extension: a full return caps at goods + shipping.)
- [ ] **Outbound TLS.** This was **owner-reserved and is now resolved in the candidate.** Per the
      owner's 2026-12-04 ruling, every **first-party** site now verifies certificates
      (`CURLOPT_SSL_VERIFYPEER` true + `CURLOPT_SSL_VERIFYHOST` 2, or Guzzle `verify => true`); the
      two channels that answer *"was this paid?"* and two further CoinGate sites found by independent
      review were closed. `OutboundTlsVerificationCensusTest` ratchets `app/` in both directions.
      **Residual, named for you, not fixed here:** twelve **vendored** sites in
      `packages/workdo/{Campaigns,Donation,LotteryPrizes}` (four providers each) that CLAUDE.md §2
      forbids editing, and one declared first-party site `WebuzoDomainService::request` (a control
      panel, not a payment/settlement channel; verification on by default). See
      `AUDIT-137-FINDINGS-REGISTER.md` TLS residual row.
- [ ] **`GAP-255`.** `6 (SHIPPED) → 0 (PENDING) → 2 (CANCELLED)` lands, restocking goods in transit
      and reversing the merchant's wallet entitlement; on the courier webhook the principal is a
      third party holding `users.deliverysyria_secret`. Owner decision **H4**. Confirm you are
      content for this to ship open, or block on it.
- [ ] **Tenancy.** `Order`, `Product` and `Category` are **not** scoped by the global scope, and
      `null_tenant => 'open'` means the scope adds no predicate when no tenant resolves. Confirm no
      handler in the diff relies on the scope for isolation.
- [ ] **The root `uploads/` set.** D11 was **resolved under owner authorization on 2026-12-08**:
      the 36 measured-non-merchant test artefacts were removed and the **407** historical merchant
      uploads are frozen by manifest and asserted in both directions by `RootUploadsSetIsFrozenTest`.
      See §4.2 — the guard is now green against `main`. Satisfy yourself the 36 removed were residue
      (one 695-byte fixture blob, 18 under the doubled `uploads/uploads/2/` path) and that the 407
      baseline is untouched.
- [ ] **The accepted-outcome manifest.** `.github/known-test-outcomes.json` currently declares
      `expected_failures: {}` and `expected_skips: {}` — **zero of each**. Confirm nothing was parked
      there. (One seed-dependent Feature-test flake surfaced this session — `OperatorDecisionQueueTest`
      asserting a raw Faker name against Blade-escaped HTML — and was **fixed at the source**, not
      parked: the merge-base regression gate was green throughout, and the fix was bite-verified both
      directions. It is the only test-behaviour change in the most recent commits.)
- [ ] **The secret-scan result.** Three hits, all false positives — §4.1 names each so you can
      confirm it one by one. Satisfy yourself none is a credential and that the scanner was not
      weakened (`git diff` on `.github/scripts/scan-secrets.sh` should be **empty** against `main`).
- [ ] **No fabricated approval anywhere.** Grep the diff for `SECURITY-DIFF-REVIEW` and satisfy
      yourself that no assistant recorded an attestation, acceptance, or human sign-off.

## 4. What went red, and what will still be red when the pull request is opened

Disclosed here rather than discovered on the PR. Of the engineering-owned required gates, all are
green on the candidate **except** the two below (and a single seed-flake already fixed, noted in §3).
Neither of these two is cleared by a push; both are a human's to decide.

### 4.1 `scan-secrets.sh` — three false positives, scanner NOT weakened

The blocking secret scan reported **three** hits across the candidate's added lines, all rule
`generic-assigned-secret` (`password|secret|…` `=>`/`=`/`:` then a 12+-char quoted string):

| file:line | matched text | why it is a false positive |
|---|---|---|
| `app/Http/Controllers/Api/DashboardController.php:6771` | `['MAIL_PASSWORD' => 'mail_password']` | a **setting-name → request-key mapping** passed to `GatewayCredentialWrite::writes()`; the RHS `mail_password` is a field name, not a value |
| `app/Support/Payments/GatewayCredentialWrite.php:81` | `['MAIL_PASSWORD' => 'mail_password']` in a **docblock** | prose explaining the mapping above — a comment, not code, and not a value |
| `resources/views/superadmin/operator_staff.blade.php:105` | `'password' => 'operator_staff_password'` | a **form field → HTML id** mapping for the error-summary component; the RHS is a DOM id |

**Why these are NOT fixed by changing the value, and why the scanner was NOT touched.** The recorded
norm is *"fix a flagged fixture by changing the VALUE, never by widening the regex or excluding the
path."* That remedy does not apply: these RHS strings are **functional names** (a request key, an
HTML id) whose text cannot change without breaking the behaviour they wire. The scanner's exclusion
list is pinned in both directions by `SecretScannerCoverageTest` and was left untouched; the regex
and `EXCLUDE_RE` are unchanged. So the correct disposition is a **reviewer-confirmed false positive**,
not a weakening of a blocking security gate immediately before merge. Confirm each line above is a
name-mapping and not a credential. (One cosmetic improvement is available and deliberately deferred:
the docblock at `GatewayCredentialWrite.php:81` need not spell the needle — rephrasing it would drop
one of the three without changing the gate outcome; it is left for a non-merge-critical change.)

### 4.2 `guard-no-new-root-uploads.sh` — RESOLVED under owner authorization (D11), 2026-12-08

This was previously red by construction: **36 net additions** under the repository-root `uploads/`
that the guard (diff-based against `main`) refused, while they sat inside the frozen manifest. The
owner authorized the D11 resolution on 2026-12-08, and the prepared, precondition-checked resolver
`tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply` was executed:

- The 36 were **measured, not inferred, to be test residue** — one identical **695-byte** generated
  fixture image committed 36 times across four engineering commits (2026-11-27/29), named
  `cover.jpg`/`one.jpg` under the dev fixture's store id, **18 under a doubled `uploads/uploads/2/`
  path**, referenced by nothing but the manifests.
- They were removed with `git rm` (blobs stay reachable in the four commits that added them, so this
  is **recoverable, not a history rewrite and not production-file deletion**), the manifest was
  rewritten from the tree, and the now-empty quarantine file was deleted.
- **All 407 historical merchant uploads are untouched.** `guard-no-new-root-uploads.sh` now goes
  green against `main` because the diff is empty — **not** because anything was exempted; it still
  refuses every future unauthorised root-upload path, and `RootUploadsSetIsFrozenTest` freezes the
  407 baseline in both directions (addition fails, deletion fails).

**Verify:** the guard exits 0 against `main`, `RootUploadsSetIsFrozenTest` is green, and
`git show` on the D11 commit removes only the 36 and rewrites only the manifest/quarantine.

## 5. Attestation

Only the authorized human reviewer completes this block.

```
SECURITY-DIFF-REVIEW:
reviewer:
date:
candidate (Laravel):   fullstackfull/syriastore98@<current head of PR #144 — see §1>
candidate (Flutter):   fullstackfull/StoreSyria_app98@<current head of PR #11>
root uploads (§4.2):   D11 resolved under owner authorization 2026-12-08 (confirm, not decide)
```
