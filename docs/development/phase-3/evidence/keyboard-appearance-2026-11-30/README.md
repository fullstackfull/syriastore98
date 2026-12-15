# Storefront keyboard operability — both appearances, 2026-11-30

> **ITS FOCUS-VISIBILITY FIGURES ARE SUPERSEDED (2026-12-01).** Every number here was read in the
> **same tick as the Tab press**, which is the start of any transition, so the rings were measured
> at their START colour. `weak-indicator 33 light / 50 dark` and *"stylique 2 -> 28"* are that
> artefact: stylique's `.btn-primary` carries `transition: all 0.5s` and the same-tick read sees the
> focused state's `outline-style` with the unfocused state's INITIAL width, colour and offset.
> Re-measured over a wider page set with the settle corrected: **46 light / 58 dark**, worst
> **1.02:1** light and **1.87:1** dark, and **stylique has none of them**. The `order-inversions`
> and `unreached` figures are superseded too (both now **0**). See
> [`../p03-a04-instrument-truth-2026-12-01/`](../p03-a04-instrument-truth-2026-12-01/README.md),
> whose negative control reproduces these numbers exactly with every correction switched back off.
> Kept as written: they are what these runs said.


Three transcripts, produced by `tests/Support/bin/check-storefront-keyboard-live.cjs` in real
Chromium with `APP_DEBUG` off, no egress (every off-origin request aborted) and the runtime
Tailwind JIT's injected-rule count asserted per page as a premise.

| file | command | what it is |
|---|---|---|
| `full-run-both-appearances.txt` | `node tests/Support/bin/check-storefront-keyboard-live.cjs` | **The published set.** 60 pages = 2 appearances × 3 themes × 2 locales × 5 surfaces. |
| `greentic-home-autoplay-running.txt` | `SS_SF_ONLY=home-greentic node …` | A narrowed re-run, 4 pages. NOT a published figure — the run prints the filter it used. |
| `greentic-home-autoplay-stopped.txt` | `SS_SF_ONLY=home-greentic SS_SF_FREEZE_CAROUSEL=1 node …` | The same four pages with every Swiper autoplay stopped: the control for `GAP-302`. |
| `stylique-home-self-test-positive-control.txt` | `SS_SF_ONLY=home-stylique SS_SF_SELFTEST=1 node …` | The POSITIVE control, re-run after the harness gained the appearance dimension: with a transparent ring and a click-only div injected it must NOT read clean, and it reports no-indicator **76**, click-only **4**. A clean self-test would mean the detectors had stopped detecting. |

The reading of all three, with the per-theme split, the uncertainty and what each run refuted, is
`docs/development/phase-3/PHASE-03-SEO-ROLE-DOCS-AND-KEYBOARD-APPEARANCE.md` §3.

Two things these files say that the headline totals do not:

- **Dark is worse, and most on the default theme.** weak-indicator 33 light / **50 dark**; stylique
  **2 → 28**, greentic 3 → 2, techzonix 28 → 20.
- **The two narrowed runs are identical.** Stopping Swiper's autoplay changes nothing, so the
  `unreached` residual is not an autoplay timing artefact — see §3.6 for what it is instead.
