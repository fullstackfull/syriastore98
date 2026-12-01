# `a.alert-link` in dark mode: the measurement that decided the repair (2026-12-01)

**Provenance, and not an owner-decision id.** This closes **finding (b)** of
`docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/README.md`, which recorded it
as *"Not fixed here, and still open — a different colour pair, still out of scope, still recorded
rather than repainted."* The handover called it `J58`; **`J58` is already taken** in
`OWNER-DECISION-PACKAGE.md` by `INV-006` ("does enabling a pre-order imply permitting a
backorder?"), so no id is claimed here. Package ids are the integrator's to assign —
`OwnerDecisionPackageIntegrityTest` exists because two workstreams once drafted the same id in one
hour. This needs none: it is closed, not escalated.

Another lane diagnosed this fully and handed it over because the judgement needed a browser. This
is that judgement, and **the most useful thing in it is a negative**: the obvious repair is inert,
and two of the three candidate undo arms change nothing at all.

Instrument: `docs/development/phase-2.5/tools/measure-alert-link-cascade.cjs` — the compositing
text-node walk, `APP_DEBUG` off and asserted per pass (`.phpdebugbar` roots must be 0), the theme
and direction written server-side and then **observed in the document** rather than assumed, and
the winning rule read out of the browser's own cascade with `CSS.getMatchedStylesForNode`.

## Before and after, all four combinations

| | before | after |
|---|---|---|
| `dark-en` | `#7894c6` on `#d8f4f7` **2.657:1 FAIL** | `#1e6166` on `#d8f4f7` **6.156:1 PASS** |
| `dark-ar` | `#7894c6` on `#d8f4f7` **2.657:1 FAIL** | `#1e6166` on `#d8f4f7` **6.156:1 PASS** |
| `light-en` | `#1e6166` on `#d8f4f7` 6.156:1 PASS | unchanged |
| `light-ar` | `#1e6166` on `#d8f4f7` 6.156:1 PASS | unchanged |

`before.log` exits 1, `after.log` exits 0. The before figures reproduce the handover's 2.66:1 and
6.156:1 exactly, which is what gave confidence that the two harnesses are measuring the same thing.

**Light needed nothing, and the cascade says why:** the winner in light is the vendored theme's own
`.alert-info .alert-link { color: #1e6166 }`. In dark, `custom.css`'s brand-ink anchor arm takes it
with `!important`, while `.alert-info`'s `--bs-alert-bg: #d8f4f7` stays LIGHT in dark — the same
light-surface-in-dark condition `.modal-content` already has recorded.

## THE NEGATIVE: two of three candidate undo arms are INERT

Measured by injecting each candidate into the live page and re-reading the ratio:

| candidate | specificity | dark, before the repair |
|---|---|---|
| **A** undo arm, no `!important` | (0,4,3) | `#7894c6` **2.657:1 — INERT** |
| **B** undo arm, **with** `!important` | (0,4,3) | `#7894c6` **2.657:1 — STILL INERT** |
| **C** undo arm repeating the five exclusions | (0,10,3) | `#24757c` 4.655:1 — wins |

**B is the one worth carrying away.** Adding `!important` is what a developer tries the moment A
does nothing, and it still loses: `!important` against `!important` is decided by **specificity**,
and the host arm is **(0,8,3)** — `:not(.list-group-item.active)` contributes TWO classes, so the
handover's (0,5,3) undercounted it. An inert class reads as a finished repair, and this project has
shipped that twice.

**C works and is still not the repair.** It clears AA, but it needs a ten-class selector repeating
five `:not()`s, and it would paint the link a *different* ink in dark than in light on a background
that is **identical** in both themes — a divergence with no cause.

## The repair, and why it is the one the sheet itself already recommends

One `:not(.alert-link)` on the host arm, in **both twins**. `custom.css` already excludes
`.page-link` and `.list-group-item.active` from that arm rather than undoing them below, and states
the reason in terms:

> this arm is (0,6,3) and carries `!important`: no honest undo arm beats it
>
> The white ink that belongs on that fill is supplied by store-syria-ds.css, which can win once
> this stops shouting.

`.alert-link` is the third member of that family. Excluded, the vendored ink applies in dark too,
at **6.156:1** — better than C's 4.655:1, with **no new rule and no new hex**.

**And no underline is added.** Measured: the link is `font-weight: 700` against surrounding text at
`400`. WCAG 1.4.1 asks for a cue that is not colour; bold is one, it is the vendored design, and
adding an underline would be an unrequested visual change to a surface nobody has been asked about.
The handover suggested one; the measurement says it is not needed.

## How it was measured without touching the shared fixture

`/modules/add` answers **HTTP 403** for the dev merchant, and the fixture database is a SYMLINK
shared with the historical checkout and every other lane's harness — granting a permission to reach
one screen would move a baseline another lane is measuring against right now. So the alert block
from `module/add.blade.php` is **injected into the real `.dash-content`** of a real admin page:
real page, real stylesheets, real load order, real ancestor chain, and the only synthetic thing is
the element the question is about.

The injection has its own premise: `--bs-alert-bg` must resolve to `#d8f4f7` on the injected node,
so an injection that landed somewhere the vendored theme does not reach fails loudly instead of
reading clean. A first draft injected only the ANCHOR into an alert the host surface was expected to
render, and both passes failed with *"no .dash-content .alert.alert-info on /setting"* — the one in
`setting/otp_setting.blade.php` is inside a tab pane that is not in the DOM unless that tab is
active. Hunting for a surface that happens to render an alert makes the measurement depend on
fixture state that has nothing to do with the question.

## A secondary reading the after-run gives for free

With the arm excluded, candidates A and B are **no longer inert** — they would now win at 4.655:1.
That confirms their inertness was caused by the arm and nothing else, which is the cleanest possible
control on the negative above.

## Reproducing

```bash
PORT=8931 docs/development/phase-2.5/tools/serve-dev.sh
node docs/development/phase-2.5/tools/measure-alert-link-cascade.cjs \
     --combos dark-en,light-en,dark-ar,light-ar
```

Exits 1 on any combination below 4.5:1. Pinned in the suite by
`tests/Unit/Ui/AlertLinkInkFollowsTheAlertTest.php`, mutation-proved by
`tests/Support/bin/mutate-alert-link-ink.py` (8 mutations, all caught, each twin reverted
separately).
