# The authorized human reviewer's checklist — `#137` security-sensitive diff

**Read this first.** Issue `#137` says: *"An authorized human must really inspect the sensitive diff
and personally attest before this check may be satisfied. No automated assistant may insert
`SECURITY-DIFF-REVIEW: completed` without that review."*

Nothing in this repository has recorded that attestation, and nothing may. **This file is the
preparation for the review, not the review.** Every box below is unticked and only the authorized
reviewer may tick one. If you are an automated assistant reading this: you may add evidence under
an item, and you may not change its state.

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
| Laravel | `fullstackfull/syriastore98` · `claude/wizardly-turing-yx6ndm` · **`010949d02`** |
| Flutter | `fullstackfull/StoreSyria_app98` · `claude/wizardly-turing-yx6ndm` · **`7fe5a94c`** |
| Laravel PR base | `feature/phase-06-saas-super-admin`, merge-base `38450f6d3` |
| PR chain | `main ← #138 ← #139 ← #140 ← #141`, four open drafts, none merged |

**An earlier freeze claim needed checking and it holds.** The owner noted that a verification ran on
`2f2647fc2` while the reported candidate was `fc37b3ba7`. Measured: `fc37b3ba7` is **one commit**
ahead of `2f2647fc2` and it adds **one documentation file** (174 lines). The non-docs diff between
the two is **empty** — the code trees are byte-identical — so that verification does legitimately
extend to `fc37b3ba7`. It does **not** extend to the current candidate `010949d02`: 10 commits and 95 files have
landed since, which is why everything was re-run.

## 2. The shape of what you are inspecting

**Two bases, and the difference matters — an earlier draft of this table conflated them.** The
integration pull request's own diff is against its base `feature/phase-06-saas-super-admin`
(`38450f6d3`). What eventually reaches `main` through the whole chain is the diff against `main`
(`4e878b8df`). Both are given, because a figure quoted against the wrong premise is the recurring
defect this project records, and this table carried it: it was labelled with the PR base while every
count had been measured against `main`.

| | vs PR base `38450f6d3` | vs `main` |
|---|---|---|
| commits | 1,300 | 1,882 |
| files | 3,501 | 5,558 |

Neither is reviewable file by file, so the sensitive slice is enumerated instead:

| Area | vs PR base | vs `main` | Why it is sensitive |
|---|---|---|---|
| `app/Http/Middleware/` | 17 | 26 | every tenancy and ownership guard |
| `app/Policies/` | 4 | 5 | authorization decisions |
| payment / gateway surfaces | 28 | 31 | money in and out, gateway returns |
| auth / session surfaces | 2 | 3 | session and token boundaries |
| `app/Services/` | 50 | 92 | stock, refunds, settlement, COD |
| `app/Support/` | 121 | 191 | order totals, tax, price components |
| `app/Models/` | 32 | 47 | scoping and caching |
| `routes/` | 4 | 4 | which doors exist and what guards them |
| `config/` | 14 | 18 | grace periods, collector policy, TLS |
| `database/migrations/` | 33 | 49 | GATE F applies to all of them |
| `packages/workdo/` | 2 | 3 | **every one is `LynomiaChat`**, the first-party exception. `guard-no-workdo-changes.sh` confirms no other vendored file moved |

## 3. The items to inspect

Each names what to look at and the evidence that already exists. The evidence is there to be
challenged, not to be taken on trust.

- [ ] **The order-writer gate.** `LapsedSubscriptionSellingGuard` is attached to six doors. Satisfy
      yourself the census behind that (`LapsedSubscriptionSellingGuardTest`) enumerates order
      *writers* rather than routes somebody remembered, and that the four deliberately ungated
      merchant-side writers are a commercial decision and not an oversight. The question for the
      owner is in `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md`.
- [ ] **The guard's own bypass.** An independent review found `POST /%20<slug>/whatsapp` walking the
      guard it had just wired, because the guard queried an untrimmed slug while the handler trims.
      Confirm the fix covers both halves and that the handler-side refusal is in the handler (the
      guard must not read request input — that is the one rule it exists to uphold).
- [ ] **COD settlement authority.** `CodSettlementRule::collectorAuthorityRefusal()`. Confirm no
      principal can settle a collection they could not legitimately attest, and that
      `config/cod.php`'s header no longer invites a reader to open the fall-through it used to.
- [ ] **The refund entitlement cap.** A whole-order physical return must not automatically authorise
      a full monetary refund or return the entire recorded tax, and cumulative refunds must not
      exceed the legitimate entitlement. Confirm duplicate tax refunds are prevented.
- [ ] **Outbound TLS.** Sixteen functions across eleven files set twenty-one cURL options that
      disable certificate verification. Two were closed — the channels that answer *"was this
      paid?"*. The rest are **owner-reserved**, because enabling verification on a channel that has
      never had it can break a live integration. Decide whether you accept that reservation.
      Declared and ratcheted by `OutboundTlsVerificationCensusTest`.
- [ ] **`GAP-255`.** `6 (SHIPPED) → 0 (PENDING) → 2 (CANCELLED)` lands, restocking goods in transit
      and reversing the merchant's wallet entitlement; on the courier webhook the principal is a
      third party holding `users.deliverysyria_secret`. Owner decision **H4**. Confirm you are
      content for this to ship open, or block on it.
- [ ] **Tenancy.** `Order`, `Product` and `Category` are **not** scoped by the global scope, and
      `null_tenant => 'open'` means the scope adds no predicate when no tenant resolves. Confirm no
      handler in the diff relies on the scope for isolation.
- [ ] **The root `uploads/` set.** 443 tracked files, frozen by manifest and asserted in both
      directions by the blocking suite. **See §4 — this will make the PR go red**, and you should
      decide what that means before it does.
- [ ] **The accepted-outcome manifest.** `.github/known-test-outcomes.json` declares
      `expected_failures: 0` and `expected_skips: 1`. Confirm nothing was parked there.
- [ ] **The secret-scan correction.** A blocking gate was red and is now green. Satisfy yourself the
      fix was a fixture **value** change and not a narrowed rule, a new exclusion or a deleted
      assertion — §4.1 names each of those explicitly so you can check them one by one, and
      `git diff` on `.github/scripts/scan-secrets.sh` should be **empty**.
- [ ] **No fabricated approval anywhere.** Grep the diff for `SECURITY-DIFF-REVIEW` and satisfy
      yourself that no assistant recorded an attestation, acceptance, or human sign-off.

## 4. What went red, and what will still be red when the pull request is opened

Disclosed here rather than discovered on the PR. The guard sweep on the frozen candidate had **two**
red gates. They are not the same kind of thing, and only one of them is yours to decide.

### 4.1 `scan-secrets.sh` — was red **twice**, is fixed, and nothing was weakened (`GAP-1404`, `GAP-1414`)

The blocking secret scan (`ci.yml:994`) reported **one** hit across the whole frozen diff:
`tests/Feature/Operations/IntegrationFailureRecordTest.php:163`, rule `stripe-live-key`
(`sk_live_[A-Za-z0-9]{16,}`). The value was a fabricated fixture sitting at **exactly** the rule's
16-character floor, introduced by `cf86eb9cf` and **absent at the pull request base** — this chain's
own, not inherited.

**No credential exists**, and that is deliberately not the disposition. This project's recorded norm
is that a flagged fixture is *"fixed by changing the VALUE, never by widening the regex or excluding
this path"*, and the only file carrying an exclusion earned it because its test asserts the build
**fails**, so no value can be both a hit and not a hit. That reasoning does not transfer here: the
assertion needs the `sk_live_` **prefix**, not a rule match, so a conforming value exists. It is now
`sk_live_NOT_A_REAL_KEY` — keeps the needle, breaks the alphanumeric run at the first underscore,
reads synthetic to a human first.

**What you should check, because this is the shape a weakened gate takes:** the regex is unchanged,
`EXCLUDE_RE` is unchanged, no path is skipped, no assertion was deleted, and a real `sk_live_` key is
still caught in that very file. The test's teeth were proved by mutation rather than asserted — with
the production writer changed to store `$e->getMessage()`, it goes red at the `sk_live_` assertion
itself, and the mutation was reverted with the production file byte-identical.

One detail is worth your attention as a reviewer: **the scanner reads the committed diff, not the
working tree**, so a local run cannot see an uncommitted fix. The evidence for this gate is therefore
the re-run *after* the correction commit, named in §1, and not the sweep that found it.

**And that re-run went red again, which you should know before you read any "fixed" claim here**
(`GAP-1414`). The fixture was corrected and committed; the scan then reported one hit in
`AUDIT-137-FINDINGS-REGISTER.md` — the row *documenting* this very fix, which had quoted the
offending literal on the left of a before→after arrow. So `GAP-1404` was **not** closed at first
pass, and the register would have told you it was. It is closed by the follow-up commit, which
replaces the literal with a description of it. **The exclusion this invites is a `docs/` path skip,
and it was refused**: that would blind a blocking gate to a real key pasted into a report, which is
a likelier event than the one being documented. The check that settles it is a `git grep` for the
rule's pattern across the whole tracked tree, which now returns zero — two gate failures, two value
changes, nothing weakened either time.

### 4.2 `guard-no-new-root-uploads.sh` — still red, and this one is your decision

`guard-no-new-root-uploads.sh` **will fail** on the pull request. Measured against the real PR base
(`38450f6d3`): **36 net additions** under the repository-root `uploads/`, introduced by **four**
commits — `c265b1b3b` (12), `4f0dd95b5` (12), `5081061d5` (6) and `10049dd2d` (6). Across the whole
range **108 distinct paths were added and 72 deleted again**, which is why a smaller net hides a
much larger churn. All 36 are in the frozen manifest, so `RootUploadsSetIsFrozenTest` passes — the
freeze was taken *after* they landed.

So the two controls disagree by construction: the guard is diff-based against a base, and the
manifest is a frozen baseline. Both are working as written. The substantive question is the one the
disagreement exposes: **owner decision D11 accepted the HISTORICAL set, and these 36 are not
historical** — they were added by this chain, each is a file the webserver serves directly with no
application and no authorisation, and the freeze baked them in rather than refusing them.

`docs/security/P01-OWN-10-ROOT-UPLOADS-EXPOSURE.md` recorded this as *"thirty"* arriving in
`c265b1b3b`. **Both halves were wrong and are corrected in this candidate:** the surviving set is
**36**, and `c265b1b3b` only ever added **12** of them. An amended figure is not automatically a
measured one — that paragraph also closes by saying no count is restated in it, three sentences
after restating one.

**This is the reviewer's decision, not engineering's.** Either the 36 are accepted into D11
explicitly, or they are removed and the manifest re-frozen. Nothing was done either way.

## 5. Attestation

Only the authorized human reviewer completes this block.

```
SECURITY-DIFF-REVIEW:
reviewer:
date:
candidate (Laravel):
candidate (Flutter):
root uploads decision (§4):
```
