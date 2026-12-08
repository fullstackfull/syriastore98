# `P03-D-07` — the documentation centre's keyboard operability, measured in a real browser

**2026-12-06.** 16 pages: four public documentation surfaces × Arabic and English × light and dark.
Instrument: `tests/Support/bin/check-platform-docs-keyboard-live.cjs`, real Chromium via Playwright.
Captures: `tests/Feature/Documentation/PlatformDocsKeyboardMeasurementTest`, which asserts the
landed path, the surface, the direction, the colour scheme and both stylesheets before writing a
single file out.

## Why this run exists

`P03-D-07`'s evidence was an axe run — 0 WCAG A/AA nodes over four surfaces in four combinations —
and the project stated the limit itself (`PHASE-03-M7-INTEGRATION.md` §7: *"Zero axe violations is
not an accessibility pass. axe automates roughly a third of WCAG."*). The row's `Gap` field named
the missing third: *"Keyboard order, focus management and label quality unmeasured, as the project
itself states."* This is that measurement.

## The result

**0 findings across 16 pages** (`run-02-after-the-fix.txt`), after one real defect was found and
fixed in this pass.

| | |
|---|---|
| no focus indicator (WCAG 2.4.7) | 0 |
| focus indicator below 3:1 (WCAG 1.4.11) | 0 — **was 6** |
| focus leaves the visible page (2.4.3/2.4.7) | 0 |
| no accessible name (4.1.2/2.4.4) | 0 |
| tab order against reading order (2.4.3) | 0 |
| visible, tabbable, never reached by Tab | 0 |
| click-only control (2.1.1) | 0 |
| skip link (2.4.1) | 0 |
| off-origin requests | 0 |
| checks | 1,684 |

Per page, 88–111 tabbable elements and the same number of Tab stops — the equality is the
differential that says the walk reached everything the enumeration found.

## The defect this run found, and the fix

`public/css/store-syria-platform.css`'s site-wide focus rule read
`.ss-ps a`, `button`, `summary`, `[tabindex]` — every interactive element on the site **except an
`<input>`, a `<select>` and a `<textarea>`**, none of which carries a `tabindex` because none needs
one. So the documentation search field fell through to the user agent's own ring.

**Measured, dark only:** outline `rgb(16,16,16)` on `rgb(27,31,37)` = **1.15:1**, against WCAG
1.4.11's 3:1 floor, on the three surfaces that render the field, in both languages — 6 findings.
Light mode passed, which is why nothing had caught it: the UA ring is near-black and the light
surface near-white, so it reads about 10:1 there by luck rather than by design. One element away,
the neighbouring `<button>` — which the selector list *did* cover — read **7.60:1**, the design
system's dark ring (`--ss-focus-ring: var(--ss-cyan-400)`) landing exactly as declared.

The fix adds the three element names. No token moves. After it, the dark minimum ring on those
three surfaces is **7.60:1**, and the only cells that changed are the six that were failing.

The sentence above the rule — *"it is identical on every interactive element on the site"* — is what
made this invisible to review, and it is now followed by the measurement instead.

## Two readings that are NOT defects, and how each was settled

**(a) 176 "never reached by Tab" — an instrument artefact, withdrawn.**
`run-00-instrument-artefact-withdrawn.txt`. The skip-link probe ran first, which reads as the
natural order. Pressing Enter on the skip link sets the document's **sequential focus navigation
starting point** to `#ss-ps-main` — the engine behaviour that makes a skip link work on a `<main>`
with no `tabindex`, i.e. the very fact being measured — and the walk's reset is
`document.body.focus()`, which is a no-op because `<body>` is not focusable. So the walk began
inside `main` and reported the skip link, the brand mark and the nine header links as unreachable,
11 on every one of the 16 pages. The probe now runs last, after a reload. A reset that cannot be
trusted is the general shape, so the repair is a fresh document rather than a better reset.

**(b) 48 tab-order inversions — a pinned sticky column, reclassified on a second measurement.**
`.ss-ps-docs__aside` is `position: sticky`, and the shared instrument treats `fixed` only, never
`sticky`, deliberately: a sticky header is in flow, and excusing sticky wholesale *"would hide a
real focus-order defect in exactly the component most likely to have one"*. That is right for a
header and is why this surface needs one more measurement rather than an exemption. The order test
compares `getBoundingClientRect().top + window.scrollY`; once a sticky box pins, that sum is no
longer the element's document position, and Tab scrolls every stop into view.

Measured in both frames on `docs-article-en`:

| | "Your account" | "Staff and what they can do" |
|---|---|---|
| enumeration at `scrollY=0` | y=943 | y=971 |
| during the walk | y=1350 | y=959 |

The whole column is monotone from y=943 to y=2630 across 43 stops at rest. So the DOM order is
correct and the pinned frame is what moved: 4 transitions × the 12 pages that render the column,
and **0 on `index`**, which does not render it.

An inversion is reclassified only when **both** hold: one end is inside a sticky box, **and** the
same two stops are in document order in the scroll-0 frame, which is one layout and therefore the
right frame for a geometric test. A genuine DOM-order inversion inside a sticky column fails the
second condition and is still reported — the defect the shared instrument's comment protects is
kept.

## Controls, so a quiet run can be shown to be quiet for the right reason

| run | control | result |
|---|---|---|
| `run-03-negative-control-no-sticky.txt` | `SS_DOCS_NO_STICKY=1` — treat the sticky column as in flow | reproduces **48** inversions, so the reclassification cannot silently absorb a real finding |
| `run-04-positive-control-rings-killed.txt` | `SS_DOCS_SELFTEST=1` — every focus indicator killed | **1,516** findings, so the instrument really reads focus |
| `run-05-positive-control-focus-trap.txt` | `SS_DOCS_TRAP=1` — a visible, tabbable, self-blurring link injected | reported as unreached. The figure is **1,372**, not 16: the injected link blurs itself, which ends the walk, so every stop after it is unreached too. The control proves the bucket reports; the number is not a page count |

## What this does not claim

It does not claim an accessibility pass. It measures three named things — tab order, focus
management, label quality — with a browser, and the row's remaining item is a human review:
whether a label *describes its control*, whether the sequence makes sense to a reader, and whether
the Arabic is right, are judgements no harness makes. **Human linguistic acceptance of the Arabic in
the documentation centre remains outstanding**, and nothing here is offered in its place.

Nor does it widen to the rest of the platform site. The focus-rule fix is site-wide, and the
contact page's form controls were failing in the same way by the same mechanism; only the four
documentation surfaces are measured here, so that is all this directory vouches for.
