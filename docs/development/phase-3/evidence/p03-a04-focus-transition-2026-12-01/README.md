# `P03-A-04` — all 48 "missing focus indicators" were a same-tick read of a 300 ms transition

> **SUPERSEDED THE SAME DAY, AND NOT BY A LITTLE.** Everything below is correct about the mechanism
> it found and **wrong about the size of it**: the settle it introduced fires only when the first
> read shows NO VISIBLE indicator, and the artefact has a **third** presentation that reads as an
> ordinary opaque colour. Its `weak-indicator = 152` is therefore still a census of ring START
> colours, and the per-element bound it describes (`capped at 400 ms`) sits **below** stylique's
> declared `transition: all 0.5s`. Re-measured with the condition and the cap both corrected:
> **weak-indicator 104**, `order-inversions` **0** (68 grid column advances, 12 viewport-fixed
> ends) and `unreached` **0** (the Swiper arrow left the tab order during the walk). The four runs,
> the negative control that reproduces 48 / 144 / 80 with every rule switched back off, and the
> positive control for each rule are in
> [`../p03-a04-instrument-truth-2026-12-01/`](../p03-a04-instrument-truth-2026-12-01/README.md).
> The figures below are kept as written: they are what that run said.


**Measured:** 2026-12-01 · **Branch:** `wk/store` · **Instrument:**
`tests/Support/bin/check-storefront-keyboard-live.cjs` in real Chromium (Playwright), 84 pages,
`SS_SF_FREEZE_CAROUSEL=1` declared.

## The reading that started it

The product-detail tab strip (`resources/views/front_end/theme_common_table.blade.php`) carries
Tailwind's `transition-all duration-300`, so `outline-color` is **animated** from `outline-none`'s
transparent to the focus layer's ring. Same page, same press, two reads:

```
immediately after Tab   outline: solid 2px rgba(0, 0, 0, 0)     <- transparent
600 ms later            outline: solid 2px rgb(79, 119, 192)    <- --ss-blue-500, as declared
```

So the ring **is** painted, `public/css/storefront-keyboard.css`'s
`button:focus-visible { … !important }` **is** winning the cascade against the runtime JIT's
`outline-none`, and the harness — which read the computed style in the same tick as the press — was
reporting `no-indicator` for controls whose markup is correct.

## The four runs, in order

| | `no-indicator` | `weak-indicator` | rescued by the settle |
|---|---|---|---|
| **1** same-tick read (the published figure) | **48** | 144 | — |
| **2** settle only when the colour is ABSENT — a half-fix | **32** | 152 | 15 |
| **3** settle when the colour is absent **or** invisible | **0** | **152** | **46** |
| **4** positive control: rings really killed | **104** | 6 | **0** |

**EVERY ONE OF THE 48 WAS AN ARTEFACT.** 16 were the WhatsApp widget's close control, whose
`outline` property is absent mid-transition; 32 were the four product-detail tabs, whose outline is
present and **transparent** mid-transition. `weak-indicator` 144 → 152 is the other side of the
same correction: 8 stops that previously had *no* measurable ring now have a measurable one that is
weak, so they moved category rather than appearing from nowhere.

**RUN 2 IS KEPT BECAUSE IT IS THE INSTRUCTIVE ONE.** Keying the settle on `!indicatorColour(…)`
handled one of the two ways the artefact presents and left the other untouched — a half-fix that
read as a result (48 → 32 looks like progress) until the by-subject tally showed that the group
which moved was the close control and the tab strip had not budged. An `outline-color` animating
from transparent computes as `rgba(0, 0, 0, 0)`, which **parses**, so `indicatorColour` returns an
object with `invisible: true` rather than `null`. The condition is now `!colour || colour.invisible`.

**RUN 4 IS WHY THIS IS NOT THE INSTRUMENT GETTING QUIETER.** With the self-test's kill stylesheet
injected (`outline: 2px solid transparent !important` at `html body <sel>:focus-visible`, which is
specific enough to beat the focus layer), the same code reports **104** `no-indicator` findings on
four pages and rescues **0**. A genuinely absent ring is still reported. `SELF-TEST: the run must
NOT be clean. OK — it reported findings.`

## Why the settle is shaped the way it is

- **One-sided.** It re-reads only when the first read shows no *visible* indicator, so it can
  remove an artefact and can never invent or soften a finding. A control that already paints a ring
  is never re-read.
- **Bounded by the element's own declaration.** It waits that element's `transition-duration` plus a
  frame, capped at **400 ms** — a longer declared transition means the shopper waits longer than a
  focus indicator should take, which is a finding in its own right rather than something to wait
  out, and an uncapped wait × ~250 presses × 84 pages is a run nobody will re-run.
- **Only properties that can carry an indicator.** `all`, `outline*`, `box-shadow`, a border or a
  background. A `transition-property: color` is ignored: a text-colour fade cannot turn an absent
  ring into a present one.
- **Counted and printed on its own line.** A silent correction to an instrument is
  indistinguishable from the instrument getting quieter.

## What this changes downstream

- `P03-A-04`'s defect set: `no-indicator` **48 → 0**, `weak-indicator` **144 → 152**.
- `PHASE-03-PERFORMANCE-TARGETS.md` **T8**'s "Current state: 144 findings" → **152**, and the
  target is still being failed. The correction does not move T8 from fail to pass; it moves 48
  findings out of one category and 8 into another.
- **No product code changed in this slice.** The storefront's focus layer was already correct; what
  was wrong was the measurement of it.

## The near-miss worth recording

A quick Playwright probe was what first suggested the tab strip had *no* ring at all — it read
Chromium's default `outline: auto 1px rgb(16,16,16)`. That was an artefact of the probe, which did
not rewrite the captures' absolute `http://localhost/...` asset URLs the way the harness does, so it
measured a page with **none of the first-party stylesheets loaded**. Had that reading been acted on,
the "fix" would have been to strip `focus:outline-none` from eleven views that the keyboard layer
already covers by design. CLAUDE.md's *"a quick colour probe is NOT the instrument"* came within one
step of a second entry — twice in one slice, in opposite directions.
