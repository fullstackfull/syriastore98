# P2.5-C-03 — the primary action's hue across the two themes

**Disposition taken 2026-12-06. Option (a): accept the theme-dependent primary hue.**
Nothing in `public/css/store-syria-ds.css` changed. The requirement row's status was **not**
promoted; re-terming is the integrator's at reconciliation.

## 1. The question, as it was recorded

D-41 asks that dark-mode contrast be preserved. The open item recorded against it
(`ACCOUNT-HANDOFF.md` §3 "Unresolved — awaiting the owner", item 35, carried into
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`) is narrower than D-41 and is a brand question:

> `--ss-brand` resolves to cyan `#2AC3E5` in dark mode, so the primary action changes hue with the
> theme.

The row's own analysis adds the reason nothing caught it: the brand-token ratchet asks whether each
token lands inside the logo's hue **band**, and both the blue and the cyan do.

The choice offered was *one brand hue for the primary action in both themes*, or an explicit
decision that it may shift.

## 2. What was measured, not argued

Resolved from the sheet's own scopes: light `--ss-brand` = `--ss-blue-600` `#335da8`; dark
`--ss-brand` = `--ss-cyan-500` `#2ac3e5`; dark `--ss-on-brand` = `#04222a`.

**(a) The literal reading of "one hue" — pin `#335da8` into dark — is refused by measurement.**
A filled primary button's boundary is a UI component under WCAG 2.1 1.4.11 and owes 3:1 against the
surface behind it:

| ground | | pinned `#335da8` |
|---|---|---|
| `--ss-bg` | `#1b1f25` | **2.58:1** |
| `--ss-surface` | `#262b33` | **2.22:1** |
| `--ss-surface-sunken` | `#1f232a` | **2.46:1** |
| `--ss-surface-hover` | `#2d323b` | **2.01:1** |
| host chrome dark page | `#292a33` | **2.22:1** |

Five grounds, five failures. The button would be a shape a sighted user infers from its label.

**(b) The same-hue alternative exists, and it is a tint.** The blue ramp was walked whole rather
than sampled; qualifying means 3:1 against all five grounds **and** a label ink (white or the dark
`--ss-on-brand`) at 4.5:1:

| step | | worst ground | best ink | qualifies |
|---|---|---|---|---|
| `--ss-blue-600` (the logo's blue) | `#335da8` | 2.01 | 6.42 (white) | no |
| `--ss-blue-500` | `#4f77c0` | 2.90 | 4.44 (white) | **no — fails both, narrowly** |
| `--ss-blue-400` | `#809ac9` | 4.53 | 5.83 (`#04222a`) | yes |
| `--ss-blue-300` | `#aebcd6` | 6.72 | 8.65 (`#04222a`) | yes |
| 50–200 | | ≥ 8.90 | ≥ 11.46 | yes, and they are tints |

So **"arithmetically impossible" would be too strong and is not claimed.** A same-hue dark primary
is reachable — but only two or more steps lighter than the logo's own blue, i.e. as a tint of the
brand rather than the brand. White cannot sit on it (2.84:1 on blue-400), so it needs the same dark
ink the cyan needs; a merchant does not see "the same blue" either, and both axes are worse than
what is already in the sheet:

| dark primary | worst ground | ink `#04222a` |
|---|---|---|
| `--ss-cyan-500` `#2ac3e5` (in use) | **6.15:1** | **7.92:1** |
| `--ss-blue-400` `#809ac9` (same-hue tint) | 4.53:1 | 5.83:1 |

**(c) The pair is the mark's own two hues, not a drift.** `--ss-brand-gradient` is
`linear-gradient(135deg, var(--ss-blue-600), var(--ss-cyan-600))` — the logo's two anchors, in the
logo's order. Measured hues: the logo's blue **218.5°**, the logo's cyan **190.7°**, and the dark
brand `#2ac3e5` **190.9° — within 0.2° of the logo's own cyan**. The dark primary is the mark's cyan
anchor at the lightness a dark page requires, which is what the sheet's own ramp comment already
said ("cyan therefore does the work it is good at … dark-mode brand … where its surface is dark").

## 3. The decision, and why this way round

Accept the shift. The primary action is the **blue anchor of the brand mark on a light page and the
cyan anchor on a dark one**, each at the step its own ground requires. Grounds, in order:

1. The literal single-hex option fails 1.4.11 on every dark ground (§2a), and D-41's own wording is
   about preserving dark-mode contrast.
2. The reachable same-hue option is a tint that is worse on both axes and is not perceived as the
   same colour anyway (§2b), so it buys the goal's letter and not its substance.
3. The hue pair is the logo's, to a fifth of a degree (§2c).
4. Blast radius, recorded because it is a real cost and not a reason on its own: seven unit files
   encode the cyan's arithmetic, including `SwitchKnobContrastTest`, whose dark-knob repair is
   *forced* by that cyan's luminance. A repaint would have to re-solve each. This did not decide
   the question — §2a did — but it is why a change "for symmetry" would have been expensive as well
   as wrong.

## 4. What is now ratcheted, which is the gap the row named

`tests/Unit/Ui/BrandHuePairAcrossThemesTest.php` — 6 cases, 151 assertions:

- each theme's brand is one of the gradient's two stops (light exactly; dark within 1° of the
  logo's cyan **and** a declared `--ss-cyan-*` step). The hue-band ratchet admits any cyan; this
  refuses an arbitrary third hue arriving as "the dark brand".
- the §2a refusal is re-derived every run, so if the dark surfaces are ever lightened enough for
  the single-hue option to clear 3:1, the test goes **red and says the disposition must be
  re-taken** rather than letting this document quietly go stale.
- the §2b qualifying set is re-derived from the ramp; if a step at or darker than blue-500 ever
  qualifies, the "only as a tint" leg is reported as moved.
- the dark primary in use clears both thresholds on all five grounds.
- two premises: the hues really do differ (else this document describes a sheet that no longer
  exists), and the grounds measured really are the dark scope's own tokens (else a light value
  would be measured and called a dark-mode figure).

Mutation-proved: `tests/Support/bin/mutate-p25-c03-brand-hue-and-f03-tooltip.py`, mutations 1–6,
all CAUGHT.

## 5. Not claimed

No capture was taken and no pixel was measured for this disposition — the arithmetic is over
declared token values. **Nobody has looked at the two themes side by side and accepted the pair
aesthetically**; human visual acceptance is outstanding across Phase 2.5 (P2.5-H-03) and this
document does not touch it. If the owner dislikes the pair on sight, §2b is the costed alternative
and the test will report exactly which leg moves.
