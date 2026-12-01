# `P03-A-04` — the checkout order-note textarea had no accessible name

> **SUPERSEDED IN ONE COLUMN, LATER THE SAME DAY, AND SAID HERE RATHER THAN LEFT TO BE FOUND.**
> Every `no-indicator = 48` and `weak-indicator = 144` figure below is a **same-tick** read of the
> focus state and both are wrong: the harness read the computed style in the same tick as the Tab
> press, which is the start of a `transition-all duration-300`, so all 48 were an artefact and 8
> further stops were uncounted. Re-measured with the transition settled: **no-indicator 0,
> weak-indicator 152**, in
> [`../p03-a04-focus-transition-2026-12-01/`](../p03-a04-focus-transition-2026-12-01/README.md),
> four runs with a positive control.
>
> **The `nameless` and `unreached` results below are UNAFFECTED** — they are what this document is
> about, they were measured with the same instrument in both directions, and the settle touches
> only the focus-visibility read. The figures are kept as written because they are what the runs
> said; the correction is a pointer, not a rewrite.

**Measured:** 2026-12-01 · **Branch:** `wk/store` · **Instrument:**
`tests/Support/bin/check-storefront-keyboard-live.cjs` in real Chromium (Playwright), captures from
`tests/Feature/Storefront/StorefrontKeyboardMeasurementTest`.

Both runs are the same command on the same fixture, before and after one two-attribute change:

```
PLAYWRIGHT=playwright SS_SF_FREEZE_CAROUSEL=1 \
  node tests/Support/bin/check-storefront-keyboard-live.cjs
```

`SS_SF_FREEZE_CAROUSEL=1` is declared because greentic's home carousel re-creates its slide DOM
while the Tab walk is in progress, which moves `order-inversions` between 79 and 80 run to run and
is an instrument artefact rather than a defect. Every other category is identical with it on or
off, and the harness prints that it was narrowed.

## The two runs

| finding category | BEFORE | AFTER |
|---|---|---|
| no focus indicator at all | 48 | 48 |
| weak focus indicator (<3:1) | 144 | 144 |
| offscreen focus | 0 | 0 |
| **no accessible name** | **12** | **0** |
| tab-order inversion | 80 | 80 |
| click-only (not focusable) | 0 | 0 |
| tabbable but never reached | 16 | 16 |

**THE ARITHMETIC CLOSES AND THAT IS WHAT THE TABLE IS FOR.** One category moved, by exactly the 12
findings the fix addresses — 3 themes × 2 locales × 2 appearances, i.e. every checkout page in the
matrix — and no untouched category moved at all. 2842 checks on 84 pages, 0 premise failures, in
both runs.

## What the defect was, and why only one of two instruments saw it

`resources/views/front_end/pages/checkout.blade.php`, step 5 (*Order Notes*): a `<label>` with no
`for` beside a `<textarea>` with no `id`. **The words were already there and already translated** —
*"Add Comments About Your Order"* — so what was missing was the association, not the copy.

**axe reported nothing here**, and that is not an axe bug: its `label` rule asks whether a control
has *any* accessible name, and a `placeholder` counts as a weak one. The field carries
`placeholder="{{ __('Description') }}"`, so axe saw a named control while a screen-reader shopper
heard the single word *"Description"* with nothing about the order. The keyboard harness resolves a
name from `aria-label`, `aria-labelledby`, `<label for>`, a wrapping `<label>`, text content, an
`<img alt>`, an `<svg><title>` and `title` — and falls back to `placeholder` for `<input>` only —
so it read the name as empty.

**Two instruments disagreed about one control and the stricter one was describing the product.**
That is the mirror image of the correction recorded in
`PHASE-03-BLOCKED-DISPOSITIONS.md` §2.1d, where a *source* census and a *browser* disagreed and the
browser was right. The rule that survives both is: when two instruments disagree, find out which one
is describing what the shopper gets — not which one gives the smaller number.

## The fix, and why `for`/`id` rather than `aria-label`

`for="order-notes"` on the label, `id="order-notes"` on the textarea. An `aria-label` would have
given a screen-reader user a name and given a pointer user nothing; associating the visible text
also makes the label clickable, which is the same reasoning the quantity-field fix recorded.

## Pinned, and proved load-bearing in each half

`tests/Unit/Ui/StorefrontAccessibleNamesTest::test_each_named_field_carries_an_id_a_label_points_at`,
data set *"order note textarea, checkout"* — written first and **red against unmodified source**
(`Failed asserting that '<textarea class="form-input" name="payment_comment" …>' matches PCRE
pattern "{\bid\s*=\s*["']order\-notes}"`), green after.

`tests/Support/bin/mutate-p03-a04-order-note-label.py` — **3 mutations, 3 caught**: the `id`
removed, the `for` removed, and the `for` re-pointed at another real id in the same view. The third
was filed as a *declared survivor* and the harness refused the declaration, which is the
both-directions check working: the argument beside it was wrong and was corrected rather than the
flag being flipped.

## The second slice — the radio-group reading, settled by measurement

The *"What this run does NOT say"* paragraph below was written before this slice and its last
sentence named the next step. It was taken.

`check-storefront-keyboard-live.cjs` now proves the arrow path before excusing a skipped radio.
For every group with a member Tab never reached, the group's own tab stop is focused and a **real
`ArrowDown` is pressed through the browser**; the stop is excused only when focus lands on a
different member of the same group. Conformant stops are counted and printed under their own
heading, never folded into the `FINDINGS` line and never added to the exit-code sum.

| run | `unreached` | `roving-radio` (conformant) |
|---|---|---|
| full run, `ArrowDown` | **4** | **12** |
| 12 checkout pages only, `ArrowDown` (positive control) | 0 | 12 |
| 12 checkout pages only, press changed to `PageDown` (negative control) | **12** | **0** |

**BOTH DIRECTIONS, WHICH IS WHAT MAKES THIS AN INSTRUMENT CHANGE AND NOT A SMALLER NUMBER.**
`PageDown` is a key no radio group answers; with it the 12 stops go straight back into `unreached`
and nothing is excused. So the classification follows the measurement, not the `type="radio"`
attribute — and a group whose arrow keys ever stop working reappears as a finding rather than
staying excused. That is the danger the guard exists for: a group with a dead arrow path is
reachable in exactly one of its options, which is a keyboard trap, not a conformance.

`checks` moved 2842 → **2854**, which is the 12 arrow-path proofs, one per checkout page. Nothing
else moved: no-indicator 48, weak-indicator 144, offscreen 0, nameless 0, order-inversions 80,
click-only 0.

**AND IT ISOLATED THE FINDING THE RADIOS WERE HIDING.** The four real `unreached` stops are
greentic's home `div "Next slide"` — a Swiper control carrying a tabindex that Tab never reaches,
on all four of that theme's home pages, in both appearances and both locales. It was invisible
while 12 conformant radio stops sat in the same figure. That is the whole argument for classifying
rather than either keeping or dropping the 16.

The harness already had the precedent: it excludes the closed language dropdown's `display:none`
links, which "invented 180 findings". The difference here is that an element in a `display:none`
subtree is unreachable by construction, while a radio group's arrow path is a behaviour — so it
has to be driven.

## The third slice — what `no-indicator=48` actually is, now that the output says so

The detail list under each finding category is capped at 12 lines and the captures are sorted by
name, so **one surface can take the whole list**. `no-indicator` read 48 and the printed 12 were all
`button "×"` on checkout — so checkout is what got investigated, and the per-page table (which
nobody had cross-read) shows 32 of the 48 are somewhere else entirely.

The harness now prints every category **by subject** as well. `keyboard-AFTER-with-by-subject-tally.txt`:

```
  -- every one of the 48, by subject:
       16  button "×"
        4  button "وصف"              4  button "Description"
        4  button "المواصفات"         4  button "Specification"
        4  button "سؤال و جواب"       4  button "Question & Answer"
        4  button "معلومات المتغير"   4  button "Variant Information"
```

**So the 48 are 16 + 32: the checkout `×` control, and the PRODUCT-DETAIL TAB STRIP** — the four
tabs of `resources/views/front_end/theme_common_table.blade.php`, in both locales, on the two themes
whose product pages are in the capture set, in both appearances. The tab strip is also where the
8 remaining `color-contrast` nodes live (`button.tab-button` at 2.64:1), so one component carries
**40 of the storefront's open accessibility findings** and had never been named as such.

Its markup is the reason to look there first: every one of those buttons carries
`focus:outline-none` **and** `outline-none`, Tailwind utilities the runtime JIT injects as
`outline: 2px solid transparent` — which this harness's own docblock already calls out as "present,
inherited, and invisible".

**NOT FIXED HERE, AND THE REASON IS A MEASUREMENT MISTAKE WORTH RECORDING.** A quick Playwright
probe against the same capture read the focused tab button as carrying Chromium's *default* ring
(`outline: auto 1px rgb(16,16,16)`), which would have meant `storefront-keyboard.css`'s
`button:focus-visible … !important` rule does not reach the element at all. That reading was
**wrong, and wrong because of the probe**: the captures contain absolute `http://localhost/...`
asset URLs from `APP_URL`, and the real harness rewrites them to its own
`http://127.0.0.1:<port>` (see its `page.route` handler) while the probe did not — so the probe
measured a page with **none of the first-party stylesheets loaded**. CLAUDE.md says it in one line:
*a quick colour probe is NOT the instrument.* It was nearly a second entry in that list. The fix
for these 48 needs the instrument driven, not a probe, and is left as the next slice with its
subject now named.

## What this run does NOT say

The other six categories are unchanged and remain open on `P03-A-04`. In particular
**`unreached=16` is now known to be mostly an instrument reading rather than a defect**: 12 of the
16 are `input#bank_transfer`, a **radio** in the `payment_setting_id` group, and a browser gives a
radio group ONE tab stop with the arrow keys moving inside it. That is conformant behaviour, and
the harness's enumeration counts every group member as a separate expected stop. Recorded here as
a measured reading rather than silently excluded — the harness has a precedent for this exact
correction (it already drops the `display:none` language-dropdown links, which "invented 180
findings"), and applying it to radios needs the arrow path PROVED before the stop is excused.
**That step was then taken -- see the second slice above, which is why the published figure is now
`unreached=4` with 12 conformant stops reported separately. This paragraph is kept as written
because it is the reading that led to the slice, not a claim about the current state.**
