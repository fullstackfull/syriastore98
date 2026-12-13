# Human review checklist for security-sensitive diffs

This checklist is mandatory for any change that a CI job flags as touching a sensitive path, and
it exists because of a specific, real incident rather than as a formality.

## What happened

Phase 2 of the Store Syria x Lynomia integration overwrote a file that implemented a channel
configuration audit trail — the control that records a credential rotation by the *names* of the
keys that moved and never by their values. The replacement was an unrelated validation. The audit
emitter ceased to exist.

Nothing failed. The request still returned `200`. Every test the feature shipped with passed,
including the ones exercising the validation that had replaced the audit. The only symptom
anywhere in the system was two red examples in a suite the feature had no reason to run.

Two further defects of the same family were then found **by reading the diff**, with no failing
test anywhere: a webhook signing secret became mutable through the API (silently disabling the
delivery signature, and leaving no audit row because the audited column set excluded it), and a
rate limiter inherited from a shared middleware group was destroying merchant events because the
upstream sender never retries.

The common shape: **a widened surface, an existing control written against the narrower one, and
no loud failure.** Automated tests cannot see this. They assert that the new code works, and the
new code does work. Only a human asking "what did this remove?" finds it.

## When this checklist applies

The `sensitive-diff-review` CI job flags a pull request when the diff touches any of:

- `**/Audit*`, `**/audit/**` — audit and compliance surfaces
- `**/Middleware/**`, `routes/**`, `bootstrap/app.php` — authorization and request gating
- `**/Policies/**`, `**/*Permission*`, `**/*Role*` — authorization
- `**/Billing*`, `**/*Entitlement*`, `**/*Seat*`, `**/*Plan*` — entitlement and quota
- `**/*Signature*`, `**/*Secret*`, `**/*Credential*`, `**/*Token*` — provider credentials
- `**/config/**` — configuration defaults that act as controls
- `**/Providers/**`, `**/*RateLimiter*`, `**/*Throttle*` — rate limits and service bindings
- `**/database/migrations/**` — schema changes that relax a constraint
- `packages/workdo/LynomiaChat/src/app/**` — the integration's own services, jobs and controllers
- `.github/**` — the gates themselves

## The evidence prepared for the current candidate

This file is the standing process and says nothing about any particular diff. The
candidate-specific pack — the frozen SHAs, the sensitive slice enumerated by area against **both**
bases, its unticked inspection items with the evidence to challenge against each, and the two CI
gates that went red — one fixed by a fixture value change, one expected to STAY red on a decision
that is the reviewer's and not engineering's — is
`docs/development/FINAL-SECURITY-REVIEW-EVIDENCE.md`. **This sentence used to count the items
("eleven"), and the count went stale as rounds were added to the pack; it is deliberately not a
number now, because a figure duplicated outside the thing it describes is only safe if something
checks it, and nothing checks this one.** Read it
alongside this checklist. It is preparation for the review and **is not the review**: every box in
it is unticked and no assistant may tick one.

## The checklist

Answer each in the pull request description. "N/A" is a valid answer; silence is not.

1. **What does this diff REMOVE or NARROW?** List every deleted line that implemented behaviour,
   not just the added ones. `git diff --stat` ordered by deletions is the fastest way in.
2. **Did any file in this diff already exist and do something else?** If a path was overwritten
   rather than extended, show that the previous behaviour is preserved somewhere, or say
   explicitly that it was deliberately dropped and why.
3. **What existing control assumed the surface you widened was narrow?** If a parameter, route,
   permission or column became reachable where it was not, name the controls written against the
   old reach and show each still holds.
4. **Is any audit, logging or compliance emission removed, skipped, or made conditional?**
5. **Does any failure become silent?** A control that stops running while the response stays
   `2xx` is the exact failure mode this checklist exists for.
6. **Is method-resolution order involved?** In the Lynomia fork, a plain module prepended into a
   concern lands *ahead* of it, but an `ActiveSupport::Concern` prepended into another concern is
   registered as a dependency and *included* — which can land it *behind* the method it meant to
   override. Converting one into the other silently stops the override.
7. **Was the change verified by removing it?** For a control, delete the enforcement, watch a test
   fail, and put it back. A test that passes with the control removed is not testing the control.
8. **Does the merge-base regression gate report zero new failures?** A green feature suite is not
   the same claim.

## How a human records that this checklist is done

**This section is the operational step the file omitted until 2026-12-12.** The eight questions
above said to answer them "in the pull request description" and never named the line the CI gate
actually looks for, so a reviewer who had done the whole review had to find the string in
`.github/scripts/flag-sensitive-diff.sh` to record it. The line is:

```
SECURITY-DIFF-REVIEW: completed
```

Add it to the pull request **description**, on a line of its own. Four properties, each of them a
deliberate construction of `flag-sensitive-diff.sh` rather than an accident, and each the reason a
near-miss does not count:

- **The body is normalised and matched with `grep -qxF`**, so the WHOLE line must be the marker and
  nothing else. Indentation is fine. Backticks around it are not, a `>` blockquote is not, prose
  containing it is not — *including a sentence that denies it* — and words before or after it are
  not. That is not pedantry: a substring match once let the gate's own red warning, which QUOTED
  the marker while reporting the diff as unacknowledged, satisfy the gate (`P1-SEC-53`).
- **A fenced block does not count either**, which is why the line is quoted inside one above. The
  normaliser skips fenced regions precisely so that documenting the marker — as this section does —
  cannot acknowledge anything. `tests/Unit/Ci/SensitiveDiffGateTest::test_the_marker_must_BE_a_line_not_appear_in_one`
  drives that case by name, so the property is ratcheted and this paragraph cannot quietly become
  untrue.
- **It must be in the pull request body, not in a commit message and not in a review comment.** A
  push has no body to acknowledge, and the acknowledgement source on a push used to be
  `git log --format=%B base..HEAD` — i.e. the committer's own text, which is the author attesting to
  their own diff. A push therefore cannot be acknowledged at all.
- **Editing the description re-runs the gate.** `security-attestation.yml` takes
  `types: [opened, synchronize, reopened, edited]` for exactly this reason: without `edited`, a
  reviewer who added the line watched the check stay red, and the only ways past were a cosmetic
  commit or merging through a red required check. Do not add a commit to make the gate notice.

**Only the human reviewer may add this line, and only after working the eight questions above
against the candidate pack.** No assistant may add it, on anyone's behalf or at anyone's
instruction, and no assistant may tick a box in
`docs/development/FINAL-SECURITY-REVIEW-EVIDENCE.md`. The marker is a statement that a person read
the diff; written by anything else it is a statement about nothing, and the gate it satisfies is
the one control standing between a sensitive diff and `main`.

## What this checklist is not

It is not a substitute for the owner reconciling `.github/known-test-outcomes.json`, and ticking
these boxes does not accept any inherited failure.
