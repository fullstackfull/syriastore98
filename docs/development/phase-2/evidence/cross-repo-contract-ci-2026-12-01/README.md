# The cross-repo contract CI step — measured, and it needs a credential decision

**Date:** 2026-12-01 · **Branch:** `wk/store` · **Scope:** measurement, not design. **No workflow
file was changed.**

`tests/Support/ApiContract/manifests/flutter-response-keys-read.json` is a **verbatim** copy of the
`response_keys_read` block the Flutter repository publishes, with no key list in the generator or
the test — deliberately, because the authority lives in the other repository. Its own
`_staleness_direction` field says:

> **UNSAFE.** This records what the client READS, so an out-of-date copy leaves a newly-read key
> unprotected and nothing in this repository can detect that. The sibling endpoint manifest went
> stale by three endpoints.

**The conclusion is that a CI step in this repository needs a credential this repository does not
have, and granting one is an owner decision. §3 is the cheaper alternative that needs none, and §4
says what each option fails to catch.**

---

## 1. What was measured

### The copy is in sync **right now**, and the commit pointer is not

Both artefacts were read and compared directly — the sibling repository is checked out at
`/home/user/StoreSyria_app98`:

| | |
|---|---|
| `response_keys_read` here | 4 path entries |
| `response_keys_read` in `StoreSyria_app98/test/contract/client-endpoints.json` | 4 path entries |
| content | **IDENTICAL** |
| `_source_commit` recorded here | `f5dbcea867dcb3aad5417f233b6719c632f82d7b` |
| the sibling's actual `HEAD` | `7025ef10b229d8f767032657b84efbcf4ee98a08` |
| the pointer | **BEHIND** |

**That split is the most useful thing in this document.** The content is correct and the recorded
source commit is stale, because the sibling has moved on for unrelated reasons. So:

- **a check keyed on `_source_commit == sibling HEAD` would be RED right now while the copy is
  perfectly correct**, and it would go red again on every Flutter commit that touches anything
  else. It is a false-alarm generator, and this project's own history says a gate that is red for
  reasons nobody can act on gets switched off;
- a check keyed on **content** is the only one that answers the question the manifest asks.

### This repository's CI has no second-repo pattern and no credential for one

Counted per file, because a first draft of this table said **9** checkouts in `ci.yml` by counting
grep lines across all three workflows — the kind of figure this project keeps measuring drift in,
so it is broken out:

| workflow | `actions/checkout` | carrying `repository:` | `secrets.*` |
|---|---|---|---|
| `ci.yml` | **8** | **0** | **1** — `secrets.GITHUB_TOKEN`, passed to `gitleaks/gitleaks-action` for *this* repository |
| `security-attestation.yml` | 2 | **0** | 1 |
| `security-attestation-push.yml` | 1 | **0** | 0 |
| **total** | **11** | **0** | **2** |

`ci.yml`'s workflow-level permissions: **`contents: read`**.

So there is no existing pattern to copy, and the only token in play is the automatic one.

### Why the automatic token cannot do it

`secrets.GITHUB_TOKEN` is an installation token **scoped to the repository running the workflow**.
It is not a user credential and cannot be widened by a `permissions:` block to reach a *different*
private repository — `permissions:` narrows what the token may do to its own repository, it does not
extend its reach. This is a platform property rather than something measured in this container, and
it is stated as such; what was measured here is the three facts in the table above.

Checking out `StoreSyria_app98` from this repository's CI therefore requires one of:

| mechanism | what must be stored as a secret here | notes |
|---|---|---|
| **fine-grained PAT** | the token | scoped to one repository, read-only contents; expires, so it needs rotating |
| **GitHub App installation token** | app id + private key | the app must be installed on *both* repositories; the token is minted per run and expires in an hour |
| **deploy key** | the private half of an SSH keypair | the public half goes on `StoreSyria_app98`; read-only; does not expire, so it is the one that is forgotten |

**All three are credentials this repository does not have, and I did not arrange one.** Which to
grant, and whether to grant any, is an owner decision about credential scope — the kind of thing a
lane must not arrange for itself.

**One thing I could not measure:** whether a suitable secret is *already* configured on the
repository. Repository secrets are not readable from a checkout, by design. Only someone with
repository settings access can answer that, and if one already exists this whole question collapses
to §5.

### The reverse direction has the identical constraint

Measured in `StoreSyria_app98/.github/workflows/ci.yml`:

- workflow-level permissions: **`contents: read`**;
- references to this repository (`syriastore98`, `response_keys_read`): **0**.

So "let the Flutter repository's CI assert the Laravel copy" needs a credential too — granted in the
other direction. It is not a way around the decision. It does have one real advantage, in §4.

---

## 2. What the step would actually assert, concretely

So the owner is deciding about a real check rather than an aspiration. Given a checkout of
`StoreSyria_app98` at `$SIBLING`:

```
php tests/Support/ApiContract/bin/generate-flutter-response-keys-read.php "$SIBLING"
git diff --exit-code tests/Support/ApiContract/manifests/flutter-response-keys-read.json
```

It would fail when, and only when, **regenerating the manifest from the sibling's current
`client-endpoints.json` produces a different `response_keys_read` block from the one committed
here** — i.e. the Flutter app now reads a key this repository's contract test does not protect, or
has stopped reading one it does.

Two properties worth stating because they are what make it cheap:

- **the generator already takes the path** (`$argv[1]`, defaulting to `/home/user/StoreSyria_app98`),
  so no new tool is needed — only a checkout;
- **`_generated_at` and `_source_commit` change on every regeneration**, so a naive
  `git diff --exit-code` over the whole file would fail every single run. The check must compare
  **the `response_keys_read` block alone**, which is the one thing that carries authority. A step
  that diffed the whole file would be red always and ignored within a week.

---

## 3. The cheaper arrangement that needs no credential, and it is not a CI step

`tests/Support/Security/bin/`'s established pattern — *"evidence that cannot live in the suite goes
in `bin/` as an executable script stating its own preconditions"* — fits this exactly. A
`verify-flutter-response-keys-copy.php` would:

- state its precondition: a `StoreSyria_app98` checkout, path given or defaulted;
- regenerate the block in memory and compare it to the committed copy;
- **exit non-zero on any difference, and print the keys added and removed by name**;
- refuse to run rather than pass when the sibling is absent, so absence is never silence.

**Cost: one script, no credential, no workflow change.** It runs in every environment that has both
repositories — which is this container and every developer's machine — and it is exactly the check
§2 describes, minus the CI trigger.

**What it fails to catch: drift at the moment a pull request opens**, because CI has only one
repository and the script cannot run there. It is a gate somebody must choose to run, which is the
same category as the comment the Flutter lane added — better, because it is executable and names
the drifting keys, but still not automatic.

**BUILT 2026-12-01 ON THE INTEGRATOR'S INSTRUCTION:**
`tests/Support/ApiContract/bin/verify-flutter-response-keys-copy.php`.

It was deliberately *not* built when this document was first written, because D was one of the
options being costed. The integrator then made the distinction that unblocked it: **D is the
fallback recommended if no credential is granted, and it does not foreclose B** — a credentialed
job would *wrap* D's comparison rather than replace it. So building D pre-empts nothing, while
building B (the option recommended here) still would.

Mutation-proved in six directions, each by editing the sibling's block and restoring it with a
SHA-256 proving the restore: an identical pair **exits 0** (the one that stops it flagging
everything); a key removed, a key added, and a whole endpoint added are each reported **by name**;
reversed keys with the same set are told apart as *"NO KEY DIFFERS"* **plus** *"ORDER ONLY — no
longer VERBATIM"*; and a missing checkout exits non-zero saying it has **not compared anything**.

**It does not run the generator**, which was the design note worth keeping: the generator *writes*
the manifest, so a verifier that regenerated in place would make the thing it is checking agree
with itself.

---

## 4. The four options, costed, including what each fails to catch

| option | credential? | catches | **fails to catch** |
|---|---|---|---|
| **A. CI job here checks out the sibling** | **yes** — PAT, App, or deploy key | content drift, on the PR that introduces it, automatically | nothing, within its scope. It is the complete answer **and** the one with an owner decision in front of it |
| **B. Flutter CI asserts this copy** | **yes**, granted the other way | the same drift, **at the moment the authority changes** — which is the better moment, because the Flutter PR is where somebody can still fix it | nothing extra. Same decision, better placement, and it puts a check on a repository whose lane would then own a failure about this one |
| **C. publish the block where both can read it** | depends | drift, if both sides check | **adds a third copy**, so now the publishing step can go stale too. And a *public* location would disclose the admin API's read surface, which is a separate decision. Strictly worse than A or B |
| **D. `bin/` script, §3 — BUILT** | **no** | content drift, with the keys named, in any environment holding both repositories; **and order drift**, told apart from a key change | **drift in CI.** Somebody must run it. Not automatic |
| **E. fail on age / commit pointer** | no | a copy nobody has refreshed in N days | **the case that matters** — a Flutter change made yesterday that added a read key leaves the copy fresh and wrong. And it is **RED TODAY** on correct content (§1), so it would be switched off |

**E is measurably the wrong answer**, and that is the one result here that was not predictable from
reading: the commit pointer is already behind while the content is right.

**Engineering's recommendation, which is a recommendation and not a decision:** **B**, because the
obligation belongs where the authority is, and a check that fails on the Flutter PR is a check
somebody can act on. **D** as the thing to do if no credential is granted, since it is strictly
better than a comment and costs nothing but the writing. **C** should not be built.

---

## 5. What this does not claim

The copy being identical today says nothing about tomorrow, and it is **not** evidence that the
arrangement works — the Flutter lane regenerated it hours ago, which is the obligation being met by
hand once. `_staleness_direction` is still UNSAFE and nothing in this repository can detect the
drift it warns about. That is unchanged by this measurement; what has changed is that the options
are now costed and the blocker is named.
