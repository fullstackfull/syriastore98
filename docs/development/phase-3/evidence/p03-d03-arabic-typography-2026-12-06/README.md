# `P03-D-03` — the mechanical half of "preserve correct Arabic typography"

**2026-12-06.** `P03-D-03` is *"Preserve correct Arabic typography, RTL layout, navigation, code
samples and English LTR reading direction."* RTL layout and navigation are closed by M7's 44 loads;
the code-sample limb was closed on 2026-12-02. The typography limb had been left entirely to *"a
native-speaker judgement that has not been made"* — and part of it is not a judgement.

This directory holds two measurements. **One found a real asymmetry. The other refuted the claim I
came here with**, and the refutation is the more valuable of the two.

## 1. What was found: `text-transform: uppercase` lands in one language only

Three classes in `public/css/store-syria-platform.css` carried the Latin small-caps-with-tracking
treatment: `.ss-ps-eyebrow`, `.ss-ps-toc__title`, `.ss-ps-pager__label`. Measured in real Chromium
on the Arabic and English renders of the documentation index and an article
(`probe-01-before.txt`):

| class | Arabic text | `toUpperCase()` changes it | English text | changes it |
|---|---|---|---|---|
| `.ss-ps-eyebrow` | «الوثائق» | **no** | "Documentation" | yes |
| `.ss-ps-toc__title` | «في هذه الصفحة» | **no** | "On this page" | yes |
| `.ss-ps-pager__label` | «السابق» | **no** | "Previous" | yes |

Arabic has no case, so the transform is a measured no-op there and real in English. In English these
labels were small caps with tracking; in Arabic, small muted text. The stylesheet carried **zero**
`[dir="rtl"]` rules, so nothing was compensating — the asymmetry was simply unstated.

## 2. What was refuted: the tracking was never harming the Arabic

The reason I opened those rules is the better-known complaint: that `letter-spacing` breaks Arabic
cursive joining. **It does not, in this engine, with this text.**
`probe-04-letter-spacing-is-not-applied-to-arabic.cjs` — one document, one method, two scripts, so a
width that will not move is read beside one that does:

| `letter-spacing` | computed | Arabic «الوثائق» | Latin "Documentation" |
|---|---|---|---|
| `0` | `normal` | 33.55 | 80.72 |
| `0.01em` | `0.12px` | 33.55 | 82.28 |
| `0.04em` | `0.48px` | 33.55 | 86.95 |
| `0.5em` | `6px` | 33.55 | 158.72 |
| `2em` | `24px` | **33.55** | 392.72 |

The computed value is the one that was set in every row, for both elements. At `2em` — twenty-four
pixels a character — the Arabic does not move by a hundredth of a pixel, while the Latin control
grows by a factor of nearly five. Chromium applies no letter-spacing inside a cursive run.

The probe was built this way because the first reading looked like an instrument fault and might
have been one: a sweep on the real page reported one constant width, which is either a fact about
the engine or a broken measurement. A Latin control in the same `evaluate` is the only thing that
separates those two, and it moves.

**The practical consequence runs the other way from the lead.** A reader who sweeps Arabic tracking
across the product on the premise that it harms joining would be changing Latin rendering for an
Arabic reason. Nothing else in this repository said so; now this does.

## 3. The change, and why it is not an RTL undo

`text-transform: none` and `letter-spacing: 0.01em` on all three classes, in **both** languages.

`[dir="rtl"] { text-transform: none; letter-spacing: 0 }` is the obvious repair, and
`store-syria-ds.css`'s `.ss-table thead th` **had exactly that rule and removed it** — because the
same question had been answered the other way on the DataTables side, and *"either answer is
defensible; BOTH ANSWERS IN ONE PRODUCT IS NOT"*. Its two reasons both apply here: the treatment
already carries `--ss-fg-muted`, `--ss-weight-semibold` and `--ss-text-xs`, so these labels are
unmistakably labels with no help from case at all — which makes case the part to drop rather than
the part to keep — and an RTL undo *"would preserve the asymmetry in miniature through
`letter-spacing` alone"*. `0.01em` is the residual that rule settled on, and matching it is the
point.

So the tracking reduction is a **Latin-side consistency change with an Arabic origin**, and the
measured effect is on English: the English eyebrow narrows (`probe-02-after.txt`). The Arabic is
unchanged, which §2 is why.

`tests/Unit/Ui/PlatformSiteArabicTypographyTest` pins all three halves — no case transform, the
design system's residual tracking, and **no direction-specific rule appearing later**, because
that is the instinct a future reader will have and it is the thing the design system decided
against. Comments are stripped before every assertion: the fix's own comment quotes
`letter-spacing: 0.04em`, `text-transform: uppercase` and `[dir="rtl"]` as the things it removed, so
an unstripped read passes against a full revert. Proved by reverting — all three directions red.

## A caveat about the widths in this directory

The Arabic eyebrow reads **55.06px in one run and 64.48px in another, on the same commit**, because
the page probe races the self-hosted Arabic webfont. Widths here are comparable **only within a
single page load**, which is why `probe-04` sweeps one element inside one `evaluate` and why no
width is quoted across runs. `probe-03-tracking-sweep.txt` is kept for that reason: its numbers are
internally consistent and differ from `probe-01`/`probe-02`, which is the race, not a change.

## What this does not claim

It does not close `P03-D-03`'s typography limb. Whether the Arabic *reads* correctly — the wording,
the register, the line breaking, whether a term is the one a Syrian merchant would use — is a
native-speaker judgement, and **human linguistic acceptance of the Arabic in the documentation
centre remains outstanding and is not claimed anywhere.** What is closed is the part a browser can
decide: no treatment on these surfaces now lands in one language and not the other.
