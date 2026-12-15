# `P03-A-04` — the storefront keyboard defect set was 232 findings, and 232 of them were the instrument

2026-12-01, on `wk/store`, by `tests/Support/bin/check-storefront-keyboard-live.cjs` in real
Chromium with `APP_DEBUG` off, no egress (288 off-origin requests aborted) and the runtime Tailwind
JIT's injected-rule count asserted per page as a premise. 84 pages = 2 appearances × 3 themes ×
2 locales × 7 surfaces. **2854 checks, 0 premise/structural failures, in every run below.**

## The four runs, and every figure is from a committed transcript

Each run turns on ONE more correction. Every correction has a negative control that turns it back
off and a positive control that proves it still detects, both listed in §3.

| # | file | settle | columns | viewport-fixed | end-state | no-ind | **weak** | **order** | **unreached** |
|---|---|---|---|---|---|---|---|---|---|
| 1 | `1-NEGATIVE-CONTROL-every-rule-off.txt` | off | off | off | off | **48** | **144** | **80** | 0 |
| 2 | `2-settle-corrected-columns-off.txt` | **on** | off | off | on | 0 | **104** | 80 | 4 |
| 3 | `3-columns-on-viewport-fixed-off.txt` | on | **on** | off | on | 0 | 104 | **6** | 0 |
| 4 | `4-AFTER-every-rule-on.txt` | on | on | **on** | on | 0 | 104 | **0** | **0** |

Run 1 reproduces the **published baseline exactly** — `no-indicator 48`, `weak-indicator 144`,
`order-inversions 80`. That is what makes the rest attributable: the figures moved because the
instrument changed, and the storefront source did not change at all in this slice.

**Final defect set: `no-indicator 0`, `weak-indicator 104`, `offscreen 0`, `nameless 0`,
`order-inversions 0`, `click-only 0`, `unreached 0`.** The 104 are a single open owner decision,
`J15` / `GAP-300`, and nothing else is open.

**Conformant, counted and printed separately, never folded into the findings line:**
`roving-radio-group-members 12`, `grid-column-advances 68`, `replaced-nodes 0`,
`left-the-tab-order 4`, `viewport-fixed-ends 12`.

## 1. The settle: 152 → 104, and the earlier correction was a HALF of a half

The first correction, earlier the same day, re-read a stop only when the first read showed **no
visible indicator** — because the artefact it was chasing animated from `outline-none`'s
transparent. There is a third way it presents, and it reads as a perfectly ordinary opaque colour.

`5-CASCADE-PROVENANCE-stylique-cart.txt` is the measurement, on
`storefront-cart-stylique-en`, dark, `button "Search"`, one press, three reads of the **same**
element:

```
unfocused              outline: none   3px  rgb(11, 18, 31)     offset 0
immediately after Tab  outline: solid  3px  rgb(11, 18, 31)     offset 0     <- what was measured
600 ms later           outline: solid  2px  rgb(104, 203, 225)  offset 2px   <- what is painted
```

`outline-style` is a **discrete** property, so it flips to `solid` in the same tick;
`outline-width`, `outline-color` and `outline-offset` are animatable, and stylique's `.btn-primary`
carries `transition: all 0.5s`. The same-tick read therefore saw the focused state's STYLE with the
unfocused state's WIDTH, COLOUR and OFFSET — `medium` (3px), `currentcolor` and `0`, the **initial
values** — which is why the ring read as the element's own text colour and measured 1.32:1 against
the page. `rgb(104, 203, 225)` is `--ss-cyan-400`, **8.27:1** on that surface: the design system's
dark ring, landing exactly as declared.

**Two things were wrong, and the second made the first unfixable on its own.** The condition, and
the bound: it was `min(duration + 32ms, 400)` and stylique **declares 0.5s**, so the cap sat *below*
the element's own transition. A cap that truncates the thing it is waiting for cannot be rescued by
a better condition. It is now 1200ms (`SS_SF_SETTLE_CAP`).

**This settle is NOT one-sided and the code says so rather than implying otherwise.** The earlier
one could only remove a finding. This one replaces the measured colour, so it can move a ratio
either way — which is correct, because the landed colour is the one the shopper sees. A ring that is
visible at t=0 and **gone** once the transition lands is a real defect, and this re-read is what
would catch it; the old condition skipped that stop entirely. Both halves are counted:
**48 rescued** (looked blank, had a ring) and **276 recoloured** (looked fine, had a *different*
ring).

### How the cascade provenance was found, including the probe being broken twice

`SS_SF_EXPLAIN=2` lists every author rule in the document that matches the focused element and
declares an outline, with the sheet it came from, plus the token values, the media state and the
inline style. It was wrong twice and a **positive control** caught both:

- `getPropertyValue('outline')` returned the empty string. A shorthand whose value contains `var()`
  is stored as a *pending-substitution value*: Chromium returns `''` for the shorthand **and** its
  longhands. Reading `rule.cssText` instead is immune.
- Chromium gives **every** `CSSStyleRule` a `cssRules` list (CSS nesting), empty for a flat rule but
  **truthy** — so `if (rule.cssRules) { walk(); return; }` recursed into nothing and skipped the
  rule's own declarations, for all 3,200 rules in the document.

Both reported *"0 of 17 stops matched an author outline rule"* on a page that loads a five-rule
focus stylesheet. The probe prints `PROBE CONTROL <page>: N of M stops matched >= 1 author outline
rule` on every page for exactly this reason: a probe that says *"no rule paints this ring"* and a
probe that cannot read rules at all produce the same output.

## 2. Order inversions: 80 → 0, and 68 of them were one CSS grid

The footer of greentic and techzonix is `grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4`, so at the
1440px viewport this harness drives it is **four columns**. The instrument had only a vertical axis.

```
a "Social media" -> a "(555) 123-4567"     y 701 -> 648     x 184..200 -> 1080..1189
```

The boxes do not overlap horizontally by a single pixel and the move is forward on the reading axis.
Finishing one grid column and starting the next at its top **is** reading order; a checker with only
a y-coordinate calls every multi-column layout broken, and this one did, on every page with a footer,
in both directions. It had then been dispositioned as *"a layout decision: the footer column
order"* — which would have sent somebody to re-order a correct footer.

The test is now **"same column, or a backward column"**, and both halves are kept: a move up
*inside* a column is reported, and a move up into a column that is **behind** the current one on the
reading axis is reported. That second case is the genuine defect this rule must not swallow, because
on the vertical axis alone it is indistinguishable from the footer.

The remaining 12 (6 Arabic, reported; 6 English, which the column rule had already excused) are the
floating WhatsApp panel's close control at `x 1412..1428` on a 1440px viewport — pinned to the
viewport's right edge by the widget's own `position: fixed`. **A figure that changes sign with the
page direction while the markup is identical is the instrument, not the page:** the same jump read
as a column advance in LTR and an inversion in RTL purely because the reading axis flips while the
widget does not move. `fixed` is excused; **`sticky` is not**, because a sticky header is in flow and
its controls are part of reading order.

**Named and not changed:** the widget sits on the **right** in a right-to-left page, where the
leading edge is the right and a floating action button conventionally sits on the leading side. That
is a visual-design question about a vendored third-party widget, not a keyboard one.

## 3. `unreached`: 4 → 0, and the previous pass's hypothesis is REFUTED, not confirmed

The previous pass reasoned, from *one lost stamp plus one unstamped stop on greentic home in every
run*, that Swiper was **re-creating** the node, and sized a `WeakMap` identity scheme as the remedy.
Two measurements settle it, and the first says a `WeakMap` could never have worked anyway — a
re-created node is a *different* node, so a map keyed on identity cannot follow it.

```
replaced-nodes      0      document.contains(originalNode) is TRUE for all four
end state           div "Next slide"  tabindex="-1"  class="swiper-button-next swiper-button-disabled"
```

Swiper's `updateNavigation()` takes the arrow **out of the tab order** when the slider has no next
slide, and the enumeration ran before that pass. So the node is right where it was, Tab was right,
and the enumeration was early. The same reading holds with the autoplay control both ways
(`SS_SF_FREEZE_CAROUSEL=1`), which is why stopping the autoplay had changed nothing.

`stampTabbables()` already refuses `tabindex="-1"`, a disabled control, an `aria-hidden` or `inert`
subtree and anything not rendered. The correction applies **those same tests** at the end of the
walk instead of only before it. It is not a new exclusion; it is the existing one, not run early.

## 4. Every rule has a negative AND a positive control

A rule that only ever removes findings is indistinguishable from an exclusion, and a correction with
no negative control is indistinguishable from the instrument getting quieter. So:

| rule | negative control (must restore the old figure) | positive control (must still detect) |
|---|---|---|
| settle | `SS_SF_NO_SETTLE=1` → 48 / 144, measured | `SS_SF_SELFTEST=1`, rings really killed → `no-indicator 34`, `click-only 2` on one capture |
| columns | `SS_SF_NO_COLUMNS=1` → 2 of 2 on `cart-greentic-en`, column-advances 0 | `SS_SF_ORDER_SELFTEST=1` injects a reversal **inside one column** → still reported as *"SAME COLUMN … focus going backwards up one column"*, while the footer still reads as an advance |
| viewport-fixed | `SS_SF_NO_FIXED=1` → 2 of 2 on `checkout-greentic-ar`, viewport-fixed-ends 0 | — the rule names which end is fixed and prints its computed `position` |
| end-state | `SS_SF_NO_ENDSTATE=1` → `unreached 4`, left-the-tab-order 0 on `home-greentic` | `SS_SF_TRAP=1` injects a **visible, tabbable, self-blurring** link → reported as UNREACHED with `tabindex=0 visibility=visible` in the note |

**The first version of the end-state positive control was wrong and is recorded rather than
quietly replaced.** It set `tabindex="-1"` on a stamped link — which is not a keyboard trap, it is a
control *leaving* the tab order, the very case the end-state rule is meant to excuse. The control and
the rule tested the same case from opposite sides, so one of them had to be wrong. The self-blurring
link passes every test the enumeration applies, stays visible and in the tab order, and still cannot
hold focus.

## 5. What is left, and what this does NOT close

- **`weak-indicator 104` is wholly `J15` / `GAP-300`**, and the by-subject tally says so:
  76 on techzonix's purple utility bar `rgb(153,82,224)` (**1.02:1** light, 2.42:1 dark) —
  `a "Shop now"` 28, `a "Shop Now"` 20, `button "AR"` 14, `button "EN"` 14; 12 the greentic
  checkout close control, cyan-400 on the widget's **white** panel (**1.87:1**, dark only); 8 the
  Swiper arrows; 8 the newsletter field and button on greentic's green bar. One ring colour cannot
  clear 3:1 against three brand colours at once.
- **Engineering must not take the remedy.** `J15` asks the owner to choose between a second ring
  tone, an outline-plus-shadow pair and per-theme ring tokens, and
  `StorefrontKeyboardMeasurementTest` asserts that the focus layer declares **no `box-shadow`**
  precisely so that a two-tone ring cannot be built on an engineering slice's authority. Nothing in
  `public/css/storefront-keyboard.css`, `themes/` or `resources/views/front_end/` changed here.
- **`J15`'s own figures were produced by the same-tick instrument and are corrected in its entry.**
  The owner was being asked to choose a remedy against numbers that were partly an artefact.
- **One viewport**, 1440×900. Nothing here speaks for the mobile layouts, where the off-canvas menu
  and the collapsed header change the tab order by construction.
- **Human accessibility review** remains a separate owner item (`P03-D-07`), and INP is a field
  metric deferred to Phase 05. `P03-A-04` is **not** promotable on this slice.
