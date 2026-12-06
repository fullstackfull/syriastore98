# `J15` / `GAP-300` — the two-tone storefront focus indicator

**Owner ruling: 2026-12-06. Built the same day. The real-browser capture is held for the
consolidated stage; everything below that is called measured was executed.**

---

## 1. What was decided, and what it replaced

`J15` asked the owner to choose between three remedies for one measured defect: the storefront's
focus ring is a single fixed colour (`--ss-focus-ring`), the storefront has brand-coloured bars, and
**104 of 2,136 focus stops** therefore fall below WCAG 1.4.11's 3:1 — 76 of them on techzonix's
purple utility bar at **1.02:1**.

The owner ruled for **the two-tone indicator**, with three conditions:

1. **Re-point the ratchet deliberately and record the authority in the test itself.** The pinning
   assertion that forbade a `box-shadow` in the focus layer existed precisely so that this remedy
   could not be taken on an engineering slice's authority. It is **replaced, not deleted**, by an
   assertion of the new contract, and the superseded assertion is quoted in place with the date and
   the authority — so a reader in three months cannot conclude that a slice weakened a guard.
2. **`public/css/store-syria-ds.css` belongs to the premium-UI lane.** It is not touched. The two
   new tones are declared in `public/css/storefront-keyboard.css`, which is this lane's file, and
   they are declared as `var(--token, literal)` fallbacks so that the day the design system adopts
   them the layer takes the system's values without an edit.
3. **Measure it, do not assert it.** The 104 is a real-browser figure, so the capture is held for
   the consolidated stage with everybody else's. The **harness** was extended now, so that capture
   is a run rather than a build — §4, which is also where the two things that extension found are
   recorded.

**The engineering recommendation in the decision package was PER-THEME RING TOKENS, and the ruling
went the other way. One measured fact supports the ruling over the recommendation and it belongs
here rather than buried:** the recommendation's own cost section said per-theme tokens *"do not fix
12 of the 104"* — the greentic checkout close control is our ring on a **third-party widget's white
panel**, which no token of ours can reach. A two-tone indicator does not depend on knowing what is
behind it, so it covers those 12 as well. The ruled option is strictly larger in coverage than the
recommended one, and that is now the record.

---

## 2. The arithmetic, in full, because the whole case rests on it

**Why no single colour can work.** Contrast is symmetric and monotonic in luminance, so one tone
must clear 3:1 against every surface a ring lands on. Measured against the three brand colours each
theme declares as `--primary-color`:

| the colour a band is drawn on | colour | `--ss-focus-ring` (`#4f77c0`) | `max(inner, outer)` |
|---|---|---|---|
| techzonix utility bar | `#9952e0` | **1.02:1** | 4.53:1 |
| greentic search/newsletter bar | `#39843c` | **1.04:1** | 4.63:1 |
| stylique swiper arrow | `#f8796c` | **1.68:1** | 7.08:1 |

Computed here, 2026-12-06, and the fourth column is the two-tone answer to the third. `J15` records
stylique's failing stop as **2.64:1** rather than 1.68 — that is the harness's reading against the
surface that stop is really painted on, which is the whole subject of `GAP-300`; the third column is
the ring against the coral itself. Both are below 3:1 and nothing here turns on which.

**Why a fixed PAIR can.** WCAG 2.2's Focus Appearance understanding states the mechanism: where an
indicator is drawn in two colours that contrast **3:1 with each other**, at least one of them
contrasts with whatever is behind it. The pair chosen is

```
--ss-focus-ring-inner: #ffffff
--ss-focus-ring-outer: #0b1220
```

- the pair against each other: **18.72:1**
- against each brand colour, `max(inner, outer)`: techzonix **4.53**, greentic **4.63**,
  stylique **7.08**
- and the general claim, swept rather than argued: over a **64³ = 262,144-point** sample of the RGB
  cube (step 4 on each channel), the worst `max(inner, outer)` is **4.33:1**, at `#f01040`. No
  background a merchant can configure leaves the indicator below 3:1.

**A FIRST CANDIDATE WAS REJECTED BY THIS SWEEP, which is the reason the sweep is in the test.** The
first pair tried was the existing ring token plus near-black — ring inside, dark outside. It reads
fine on all three brand bars and its worst case over the same sweep is **2.05:1**, at `#201ce0`, a
saturated blue. It would have shipped a remedy that fails on a colour no theme happens to use today
and any merchant may choose tomorrow. The arithmetic refused it before a browser ever saw it.

---

## 3. What was built

`public/css/storefront-keyboard.css`, in the general `:focus-visible` rule:

```
0–2px   inner tone   box-shadow spread = --ss-focus-offset
2–4px   the token    outline, drawn at --ss-focus-offset with --ss-focus-width
4–6px   outer tone   box-shadow spread = offset + width * 2, painted beneath the first
```

Three bands, two of them new, with the design system's own ring still between them — so the
storefront's identity is unchanged and the visibility no longer depends on the surface.

Four details that are decisions, each recorded in the file's own header:

- **`!important` on the shadow.** The storefront loads the Tailwind runtime JIT CDN, so a utility is
  injected after this stylesheet and wins on source order at equal specificity. A non-important
  `box-shadow` here is a declaration that sometimes does not paint — which is exactly how 18
  contrast failures survived a stylesheet that had already been fixed (`CLAUDE.md` §6).
- **`box-shadow: none !important` in the `forced-colors: active` arm.** Windows High Contrast throws
  away author colours; a shadow that survived would paint a band the system did not choose.
  `Highlight` alone is the whole indicator in that mode, as it was before the pair existed.
- **The skip link keeps its single inset ring.** It is drawn on its own fill with a negative offset,
  a surface we own and have measured; a three-band ring on a 2px-inset control would overlap itself.
- **Tokens with literal fallbacks**, per condition 2 above.

---

## 4. The harness — and the two things extending it found

`tests/Support/bin/check-storefront-keyboard-live.cjs` read the indicator as **one band**: the
outline if there was one, a box-shadow otherwise. Every one of the 104 findings is that single band.
Left alone, it would have found the same token at the same 1.02:1 after the remedy as before it, and
printed **the same 104** — a measurement that cannot see the fix, which is worse than no measurement
because it is believed, and it would have been believed by the one run nobody repeats by hand.

It now reads **every band**, ordered by outer edge so adjacency is real, and a stop is weak only if
neither rule holds: (1) some band clears 3:1 against the surface it is painted on — the old rule,
unchanged, which is still the whole test for a one-band indicator; or (2) two **adjacent** bands
clear 3:1 against each other. A stop that passes only by (2) is counted and printed under its own
heading, never folded into a silent pass — the same discipline as the roving radio groups. Both
floors are printed per page and per appearance (`minRing`, `minBand`), because printing only the
first would hide the remedy and printing only the second would erase the evidence for it.

**(a) A LATENT PARSE DEFECT, FIXED.** The old box-shadow branch handed the whole computed
declaration to a bare digit scan, so `rgb(11, 18, 32) 0px 0px 0px 6px` gave it seven numbers: it
took `11,18,32` as the colour and the fourth number — the `0px` x-offset — as the **alpha**, and
then called a fully opaque ring `invisible`. A stop whose only indicator is a box-shadow would have
been reported as having **no indicator at all**. It never bit, because every measured stop also
carries an outline and that branch returns first. It would have bitten the first theme to drop the
outline, and this remedy is the first change in the file's history to put a box-shadow on every
focus stop in the storefront.

**(b) THE ARITHMETIC HALF IS NOW EXERCISED BY THE SUITE**, not inspected.
`tests/Unit/Ci/StorefrontKeyboardBandReadingIsLiveTest.php` hands the real file the computed strings
Chromium produces and asserts what it answers, including the **negative control**: the pre-remedy
single-band shape on techzonix purple must still come out below 3:1 with no rescuing pair, so a
verdict change that made a figure smaller cannot have made the original defect invisible.
Re-implementing the band parse in PHP to avoid running node would have been the second-copy hazard
`CLAUDE.md` §3 records; the test depends on node and FAILS rather than skips without it, following
`PerformanceComparabilityIsReachableTest`.

---

## 4.1 THE SELECTOR LIST WAS CHECKED BEFORE THE COLOUR, on another lane's measured defect

A lane working on the platform site measured this, 2026-12-06, and it lands directly here: **a focus
rule's selector list is as likely to be the defect as its colour.** The site-wide `:focus-visible`
rule there covered `a`, `button`, `summary` and `[tabindex]` — every interactive element **except
`<input>`, `<select>` and `<textarea>`, none of which carries a `tabindex`** — so the search field
drew the **user agent's own ring at 1.15:1 in dark mode** while a `<button>` one element away read
7.60:1. Six findings; the fix was three element names.

Three properties of that defect, and what each one did here:

1. **Light mode passed by luck** (a near-black UA ring on a near-white surface reaches about 10:1),
   so a single-appearance check would have cleared it. The two-tone pair built here is
   **appearance-independent by construction** — fixed white and fixed near-black, not tokens that
   change with the appearance — and the sweep in §2 covers every background, so both appearances are
   covered by the same arithmetic rather than by two runs of it.
2. **The rule's comment claimed completeness**, which is what made the hole invisible to every
   reader who checked the rule against its own documentation. The storefront layer's comment
   carried the same sentence — *"everything a pointer can also activate"* — and **no longer does.**
   The claim now lives in a test that enumerates and compares, and the comment points at it.
3. **A ring that does not paint is worse than a ring with poor contrast.** So the selector list was
   checked first: 4.33:1 on an element the rule never matches is worth nothing.

**MEASURED, AND THE STOREFRONT HAS NO HOLE OF THAT SHAPE.** 36 pages (3 themes × 2 languages × 6
surfaces), 2.4 MB of markup: 1,546 anchors, 516 buttons, 282 inputs, 42 selects, 6 textareas, 84
labels, and **zero** elements of any kind the rule does not match — no `<iframe>`, `<video>`,
`<area>`, `<object>`, `<embed>`, `[contenteditable]` or ARIA widget role anywhere in the matrix. The
rule already listed the three form controls; the newsletter field among the 104 findings is itself
evidence that the ring paints on inputs, since it was measured *contrasting badly* rather than
missing.

Two things were done anyway, because "no hole today" is not the same claim as "no hole":

- the **seven remaining natively-focusable element names** (`area`, `iframe`, `object`, `embed`,
  `audio`, `video`, `[contenteditable]`) were added to the list — seven names are cheaper than the
  defect;
- and `StorefrontKeyboardMeasurementTest::test_every_keyboard_stop_the_storefront_renders_matches_this_focus_rule()`
  **enumerates the safe set rather than hunting the dangerous one** (`CLAUDE.md` §3): it takes the
  focusable definition from the live harness's own string so the two instruments cannot disagree
  about what a stop is, **reads the selector list out of the stylesheet** rather than restating it —
  a second copy of a list is the hazard a second copy of a figure is, and it is the copy that would
  have agreed with the comment — and treats anything unmatched as a finding **by default**, which is
  how a `role="switch"` added next month is caught by a list nobody updated. The enumeration totals
  are asserted too, because a census that enumerated nothing would report a clean sweep.

### And the forced-colors arm was a subset, which only mattered once the tones existed

Windows High Contrast throws away author colours — but a **`box-shadow` is the one part of this
indicator that survives**. The `@media (forced-colors: active)` arm therefore sets
`box-shadow: none`, and that only helps the selectors it lists. It listed **8** against the paint
rule's **21**. Until the tones existed the mismatch was harmless, which is why it was there: an
element matching the paint rule and not the arm kept an outline whose colour forced-colors overrides
anyway. Adding the pair turned a tidy subset into a defect that would have shown a band the system
did not choose, to exactly the users most likely to be running that mode. The arm now carries the
same list, and
`test_the_forced_colors_arm_covers_every_selector_that_paints_a_tone()` compares the two lists read
out of the file so it cannot drift again. **This is the same shape as the harness parse defect in
§4: a latent inconsistency waiting for the change that makes it matter — and both were found by
looking at the mechanism rather than the colour, which is the platform lane's lesson doing its
work.**

**Falsified both ways.** Mutation 7 of the roster removes `input:focus-visible` — the platform-site
hole exactly — and the census is **CAUGHT**. Mutation 8 removes `textarea:focus-visible` and is
declared `expected='survives'`: probed directly, all six textareas in the matrix carry
`class="form-input"`, which the same rule matches by class, so the mutation is genuinely equivalent
on today's markup. It is kept rather than deleted, because a theme shipping a textarea with any
other class (`front_end/sections/payment_list` already uses `form-control`) makes it start being
caught — which the harness reports as loudly as a survivor.

---

## 5. Evidence

| claim | where |
|---|---|
| the two tones, the three bands, the forced-colors arm, the authority | `public/css/storefront-keyboard.css` (header section *THE INDICATOR IS TWO-TONE*) |
| the contract, the pair, the per-theme figures, the 64³ sweep | `StorefrontKeyboardMeasurementTest::test_the_focus_layer_declares_the_authorised_two_tone_indicator()` |
| what the superseded assertion asserted and why | the same file, in place, dated |
| the band reading, the negative control, the parse fix | `tests/Unit/Ci/StorefrontKeyboardBandReadingIsLiveTest.php` |
| the declared remainder is still **104** against the committed transcript | `StorefrontKeyboardMeasurementTest::test_the_declared_remainder_matches_the_committed_harness_transcript()` |
| the selector list covers every keyboard stop the storefront renders | the same file, `test_every_keyboard_stop_the_storefront_renders_matches_this_focus_rule()` |
| the forced-colors arm suppresses the tones wherever they paint | the same file, `test_the_forced_colors_arm_covers_every_selector_that_paints_a_tone()` |
| nine mutations, eight CAUGHT and one declared equivalent | `tests/Support/bin/mutate-two-tone-focus-indicator.py` (roster size asserted) |

**The 104 is deliberately NOT changed.** It is a real-browser figure and the remedy has not been
captured in a browser yet. Changing it from the arithmetic would be the "fill the row in from
memory" failure the declaration exists to prevent. When the consolidated capture runs, re-run the
harness and replace the count with what it reports — and expect the `two-tone-indicators`
conformant line to carry what moved.

Runs, 2026-12-06: `StorefrontKeyboardMeasurementTest` 18/288 · `StorefrontKeyboardLayerTest` 22/132
· `StorefrontDarkModeLayerTest` 15/41 · `StorefrontKeyboardOperabilityTest` 36/186 ·
`FocusIndicatorRestorationTest` 7/37 · `StorefrontKeyboardBandReadingIsLiveTest` 5/37 · the two-tone
mutation roster 9 mutations, 8 CAUGHT and 1 declared survivor, ALL AS DECLARED.
