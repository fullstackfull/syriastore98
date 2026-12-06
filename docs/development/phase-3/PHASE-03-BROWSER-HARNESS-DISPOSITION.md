# Phase 03 — the browser harnesses: manual-by-design, and anchored

**Decision taken 2026-12-06 under lane engineering authority. It discharges the second limb of
`P03-A-02`'s `Next action`; the first limb — owner visual acceptance — is not engineering's and
remains outstanding and unclaimed.**

`P03-A-02`'s next action reads: *"Put the Phase 03 storefront captures in front of the owner for
visual acceptance in the Phase 2.5 shape, and decide whether the harnesses become CI gates or are
declared manual-by-design."* This document is the decision. Its `Status:` term is deliberately not
moved: the row stays `IMPLEMENTED - VERIFICATION INCOMPLETE` while the human half is open.

---

## 1. The decision

**The committed browser harnesses are MANUAL-BY-DESIGN. None becomes a CI gate.** In exchange,
**none may be an orphan**: every harness is anchored either to a committed PHPUnit test that
asserts in source what the harness measures in a browser, or to a declaration saying why it has
none.

The rule is enforced, in three axes, by
`tests/Unit/Governance/BrowserHarnessOwnershipTest`. It is a Unit test, so it runs in the
blocking suite.

## 2. What was measured first

Measured 2026-12-06 over `tests/Support/bin/*.cjs`, population derived from a glob rather than
listed:

| | |
|---|---|
| harnesses committed | **20** |
| referenced by any file under `.github/` | **0** |
| naming at least one committed PHPUnit test that exists | **16** |
| naming none, now declared `MANUAL_ONLY` with a reason | **4** |
| naming a test class that does **not** exist | **1 — found by this work and fixed** |

The pass counts of the harnesses themselves are deliberately not quoted here. They are in each
harness's own evidence directory, and a figure restated in a second place is a figure that goes
stale in one of them.

## 3. Why manual, and why that is not laziness

1. **Every one of them needs Chromium, a served application, and in three cases a seeded store set
   or a MySQL fixture.** A required gate standing on three environment preconditions goes red for
   reasons that are not the code's, and a gate that goes red for the wrong reason stops being read.
2. **The failure mode is already on this repository's record.** `CLAUDE.md` §3 documents four
   scripts sitting on the MySQL roster *"asserting nothing"* — each printing a skip or a
   precondition banner against a running server, one of them announcing *"SKIP: no MySQL
   reachable"* while the runner was handing it a socket. **A conditionally-skipping CI job is worse
   than a manual tool, because it reads as green.** Promoting these without solving that first
   would reproduce it twenty times.
3. **What a harness measures has no source form.** Composited contrast, a computed focus ring, the
   document's sequential focus navigation starting point, tab order under `position: sticky` — none
   of it can be asserted from a file. So a harness cannot be replaced by a PHPUnit test. What *can*
   be asserted is its source-level premise, and that is what keeps a manual tool honest between
   runs: the stylesheet still carries the rule, the view still carries the marker, the route still
   answers 200.

## 4. The three axes, and what each one caught

**Axis 1 — no dead citation.** Every `*Test` name a harness mentions must resolve to a committed
class. This found exactly one, in a harness committed hours earlier by the same lane:
`check-platform-docs-keyboard-live.cjs` cited `PlatformAssetsAreLocalTest` against a real
`PlatformSiteAssetsAreLocalTest`.

> **The way it was wrong is the reason the failure message offers near-matches.** A census keyed on
> *"this name is not in the index"* cannot distinguish a safeguard that was never built from a
> citation with a typo in it, **and it reports the first.** Acting on that first reading, a
> replacement test was most of the way written — and the original briefly overwritten — before
> `git status` showed `M` rather than `??` on a file that was supposed to be new. The hint costs
> four lines of `levenshtein()`.
>
> **And the correction then tripped the axis that found it**, because the sentence recording the
> wrong name contains the wrong name. Comments are *not* stripped here, and that is argued rather
> than overlooked: the citation lives in prose and there is nothing else to read. So a name
> mentioned as history is declared, in `CITATIONS_THAT_ARE_HISTORY`, with its reason — one line,
> and the record survives.

**Axis 2 — every harness has an anchor.** 16 name an owning test. The other four are declared,
each with the reason it has none; the declared set is the safe side, so a twenty-first harness with
no owner and no declaration fails by default rather than waiting for somebody to notice. The
declaration is also checked in the other direction: a `MANUAL_ONLY` entry whose harness *does* name
an owning test fails, because a reason outliving the thing it was written for is how a safeguard
becomes decoration.

The four, and why each has no single owning test:

| harness | why |
|---|---|
| `measure-lynomia-merchant-live.cjs` | `GAP-179`: a surface sweep across locale and appearance, not one class's assertion set. Six committed tests cite it in the other direction. |
| `measure-payment-document-mode.cjs` | `J197`: rendering mode, document direction and the box model at two widths — browser facts with no source form. |
| `measure-report-chart-bodies-live.cjs` | `P05-17`: the three chart routes answer 500 on SQLite and 200 on MySQL, so no test in this suite reaches them at all. |
| `verify-contrast-harness-settles.cjs` | META: its subject is another harness's settle premise, which five green runs cannot establish. |

**Axis 3 — the decision is asserted in both directions.** No file under `.github/` names a harness;
measured at zero for all twenty. **This is not a prohibition.** It is the requirement that promoting
a manual tool to a required gate be deliberate — this document and that declaration moved in the
same change — rather than a line added to a workflow.

## 5. What would change the decision

A harness should become a gate when all three hold, and not before:

1. its preconditions are **present or installable** on the CI runner, and the job **fails** rather
   than skips when they are not — the skip is the whole hazard;
2. it is **deterministic** across runs on the same commit. `verify-contrast-harness-settles.cjs`
   exists because one harness was not, and its verdict was stable while its **coverage** was
   not — *"not passed having measured nothing, but passed having measured less, undetectably"*;
3. its runtime is bounded enough not to push the blocking suites past the point where people stop
   waiting for them.

Until then, each harness is run by hand when its surface changes, and its output lands in a dated
evidence directory that names the instrument, the settings used (`APP_DEBUG` among them) and the
negative control that makes a zero worth reading.

## 6. Residual

- **Owner visual acceptance of the Phase 03 surfaces has not happened** and engineering cannot
  supply it. That is the first limb of `P03-A-02`'s next action and it stays open.
- **Human linguistic acceptance of the Arabic** on these surfaces likewise remains outstanding and
  unclaimed, by standing owner decision.
