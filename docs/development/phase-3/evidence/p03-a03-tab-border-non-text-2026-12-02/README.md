# `P03-A-03` — the active tab's 2px border under **WCAG 1.4.11**, measured and repaired

**Date:** 2026-12-02 · **Branch:** `claude/wip2-store` · **64 product-page loads (32 before, 32 after), 0 premise failures, 12 mutations**

`PHASE-03-BLOCKED-DISPOSITIONS.md` and the `P03-A-03` row both carried this residual in the same
words:

> the active tab's 2px `border-color` still carries the raw brand colour. That is WCAG 1.4.11
> non-text contrast at a 3:1 floor that axe's `color-contrast` rule does not measure and
> **nothing has measured**.

It is measured now. **8 of 32 rows failed; all 8 are stylique, light appearance only, at 2.64:1.**

---

## 1. WHY IT NEEDED A NEW INSTRUMENT, AND WHY 1.4.11 APPLIES AT ALL

**axe measures text.** Its `color-contrast` rule reads a text node's colour against its background
and has no opinion about a border, so the three axe sweeps that drove this component — stylique,
then techzonix and greentic, then the five-store run — were all blind to it by construction. No
existing harness in this repository reads a border either, so
`docs/development/phase-3/tools/verify-non-text-contrast.cjs` was written.

**1.4.11 applies because the border IS the state indicator, and that was measured rather than
assumed.** The markup (`resources/views/front_end/theme_common_table.blade.php`) gives every tab
`md:border-b-2 border-transparent`; the theme supplies the colour on `.active` only. Measured on all
32 rows: the **inactive** tab's `border-bottom-color` is `rgba(0, 0, 0, 0)`. So the 2px underline is
the only geometric difference between the active tab and its siblings, which is exactly what
SC 1.4.11 puts a 3:1 floor on.

**The instrument reads the rendered value, not the declaration — and that mattered.** All three
themes declare `border-color` **without** `!important` while the element carries Tailwind's
`border-transparent`, injected after the theme sheet by the runtime JIT. At equal specificity the
last declaration wins on source order, which is precisely why the `color` on the line above keeps
`!important`. Reading the source would have given no answer; the browser's answer is
`rgb(248, 121, 108)` — the theme declaration wins, `no indicator at all = 0` on all 32 rows. Had it
lost, the finding would have been *worse* (no visible state at all), not better.

## 2. BEFORE — `1-BEFORE-raw-brand-colour.txt`

`APP_DEBUG=false`, `SS_P3_PORT=8921`, settle 900 ms, 4 themed fixture stores × 2 locales × 4
appearance states, product route **discovered** from each store's own `/home`. **32 rows, 0 premise
failures** — every row's rendered appearance derived from the measured backdrop's luminance and
checked against the arm it claims, which is the only way an `auto` row proves it drove the OS arm
(`data-ss-theme` stays the literal `auto`; a first draft compared it to `light`/`dark` and called
four good rows failures).

| theme | border | backdrop | ratio | 3:1 |
|---|---|---|---|---|
| stylique / stylique-2 | `#f8796c` | `#ffffff` | **2.64** | **FAIL** — 8 rows |
| stylique / stylique-2 | `#f8796c` | `#262b33` | 5.38 | pass |
| techzonix | `#9952e0` | `#ffffff` | 4.53 | pass |
| techzonix | `#9952e0` | `#262b33` | **3.14** | pass, by 0.14 |
| greentic | `#39843c` | `#ffffff` | 4.63 | pass |
| greentic | `#39843c` | `#262b33` | **3.08** | pass, by 0.08 |

**8 of 32, one theme, one appearance.** The same six colour/surface pairs produced three AA failures
for the *ink* on 2026-12-01 and produce exactly one here, because the floor is 3:1 and not 4.5:1.

**THE TWO 8s ARE NOT THE SAME 8, AND THE COINCIDENCE IS WORTH NAMING.** T7's residual was also 8 —
axe nodes of *text* contrast, now measured at 0. This is 8 *rows* of *non-text* contrast on the
border of the same element in the same cells, under a different success criterion. A reader meeting
both figures in one week would reasonably assume one is the other.

## 3. THE REPAIR — one `var()` indirection, no brand decision, and two thirds of it is hardening

`border-color` now reads `var(--brand-ink-on-surface, var(--primary-color))` — **the same token the
`color` on the line above already reads.** Not one `--primary-color` declaration is touched in any
theme, so the fills, the buttons and the brand itself are unchanged, and owner question `J52`
remains what it was.

**ALL THREE THEMES ARE CHANGED AND ONLY ONE WAS FAILING. That is deliberate, and it is the lesson of
the defect this component already produced.** The ink failure was a repair that stopped at the edge
of its measurement: `.tab-btn.active` was fixed in M2-E and `.tab-button.active`, ten lines below in
the same file, was not. Leaving techzonix at 3.14 and greentic at **3.08** — margins of 0.14 and
0.08 — behind a property *no rule measures* is the same trap with a timer on it. Both are labelled
as hardening rather than defect fixes, in the stylesheet comments and in the mutation names.

**AFTER — `2-AFTER-the-ink-token.txt`: 32 rows, below 3:1 = 0, premise failures = 0.**

| theme | light | dark |
|---|---|---|
| stylique | `#db1f0a` **4.99** | `#f87668` **5.27** |
| techzonix | `#8f40dd` **5.32** | `#bd8eeb` **5.58** |
| greentic | `#367c39` **5.12** | `#4cae4f` **5.06** |

**Two instruments agree to the second decimal.** Those six browser figures are identical to the
arithmetic computed from the shipped tokens alone — which is what `StorefrontProductTabStripInkTest`
does, and is why a palette edit that leaves the pointer intact still reddens.

**THIS IS A VISIBLE LIGHT-MODE CHANGE ON stylique AND IT IS SAID RATHER THAN IMPLIED.** The active
tab's underline goes from coral `#f8796c` to the deepened `#db1f0a`. That is the point: the old
colour was the failure. techzonix's and greentic's underlines change too, by less, for the hardening
reason above.

## 4. Pinned so it cannot come back

| | |
|---|---|
| `tests/Unit/Ui/StorefrontProductTabStripInkTest.php` | **13 cases, 64 assertions** (was 7 / 34). Two new: the border clears **3:1** in both appearances per theme, computed from each theme's own tokens; and the border and the ink **read the same token** — because the arithmetic alone would pass a border pointed at some *other* colour that happens to clear 3:1, leaving one component indicating one state in two colours. Red before the fix: 1 arithmetic failure (stylique/light 2.64:1) + 3 same-token failures. |
| `tests/Support/bin/mutate-p03-a03-product-tab-strip-ink.py` | **12 mutations, 11 caught, 1 declared survivor** (`3-mutations.txt`). Each theme's border reverted separately, and **which case catches it is declared per mutation**: stylique by the arithmetic (it was below the floor), techzonix and greentic by the same-token case (they were above it, so the arithmetic *cannot* catch them). Plus one mutation that keeps the border pointing at a token and gives that token a failing value, so the arithmetic is proved to be the thing catching stylique rather than the same-token case shadowing it. |
| the declared survivor | unchanged: dropping `!important` from the **ink**, which no source test can see. |

**The battery's anchors had to move with the repair and that is recorded in the script**: `REPAIRED`
used to include the `border-color: var(--primary-color);` line, so every existing mutation would have
failed to *apply* rather than failed to be caught — and `mutate.py` reports an unapplied mutation as
an error, not a survivor. A battery with stale anchors is indistinguishable from one that passes.

## 5. What this does NOT close

- **Human visual acceptance** of the new underline colour. That is `P03-A-02`, the owner's, and no
  Phase 03 surface has had it. Nothing here asks for a brand decision, but a person has still not
  looked at the result.
- **No picture.** The tab strip is below the fold in a 1440×900 capture, which `P03-A-03`'s own
  evidence already records; the repair is evidenced by the computed border colour on 64 loads, not
  by a screenshot that does not contain the component.
- **`p3fixt-no-theme` is not in these 32 rows** — it has no catalogue, so there is no product page
  to measure. Its catalogue is another lane's.
- ~~**Other brand-coloured borders are not measured.** This instrument reads
  `.tab-button.active` only.~~ **MEASURED LATER THE SAME DAY — see §7.** Leaving a named, cheap,
  in-scope measurement undone while the instrument was running would have been the same mistake
  this component already produced, so the instrument was widened instead of the note left standing.

## 6. Reproducing it

```
# the fixture — all five stores; see evidence/p03-fixture-store-set-2026-12-01/README.md §3
APP_ENV=local php artisan migrate:fresh --seed --force
APP_ENV=local php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
APP_ENV=local php docs/development/phase-3/tools/seed-storefront-fixture.php

touch storage/installed
PORT=<a port no other worktree is using> docs/development/phase-2.5/tools/serve-dev.sh

SS_P3_PORT=<yours> node docs/development/phase-3/tools/verify-non-text-contrast.cjs --detail
python3 tests/Support/bin/mutate-p03-a03-product-tab-strip-ink.py
```

`SS_SETTLE_MS` defaults to **900** and is a knob for a reason: stylique declares
`transition: all 0.5s` and techzonix `transition: border-color 0.3s`, so a computed style read in
the same tick as the load is the *start* of a transition. That artefact produced three different
figures for the focus-ring instrument on 2026-12-01 (144 → 152 → 104); it is not repeated here.

---

## 7. THE SECOND INDICATOR, measured the same day because §5 named it

`4-BOTH-INDICATORS-BEFORE.txt`, `5-BOTH-INDICATORS-AFTER.txt`,
`6-mutations-both-indicators.txt`.

§5 recorded `.thumbnail-slider .swiper-slide-thumb-active .thumb-image` as carrying the raw brand
colour and **not measured by this instrument**. The instrument now takes a declared **set** of
indicators rather than one selector, and both are measured together: **64 rows** (2 indicators × 4
themed stores × 2 locales × 4 appearance states), **0 absent selectors**, **0 premise failures**.

**The gallery thumbnail's border is a state indicator and 1.4.11 sets no minimum thickness**, so its
1px border is in scope exactly as the tab strip's 2px is. It marks which of the product's images is
showing.

| | before | after |
|---|---|---|
| **gallery-thumb** stylique `#f8796c` on `#ffffff` | **2.64** FAIL | `#db1f0a` **4.99** pass |
| **gallery-thumb** stylique on `#262b33` | 5.38 pass | `#f87668` 5.27 pass |
| **gallery-thumb** techzonix | 4.53 / **3.14** pass | 5.32 / 5.58 pass |
| **gallery-thumb** greentic | 4.63 / **3.08** pass | 5.12 / 5.06 pass |
| **tab-strip**, all three | 0 of 32 below 3:1 | 0 of 32 |
| **total** | **8 of 64 below 3:1** | **0 of 64** |

All 8 failures were the gallery thumbnail on the two stylique stores in the light arms — the same
colour, the same cells and the same 2.64:1 as the tab strip's own failure, because it is the same
declaration pattern. The tab strip reads 0 in this run, which re-confirms the earlier repair **in
the same run as the new measurement** rather than across two.

### 7a. THE MUTATION BATTERY FOUND A REAL HOLE IN THE FIRST VERSION OF THIS TEST

`6-mutations-both-indicators.txt`. The first battery ran all six border reverts against the 3:1
arithmetic, and **four of them SURVIVED**: techzonix measured 3.14:1 and greentic 3.08:1, so a
revert to the raw brand colour leaves the ratio **above** the floor and the arithmetic is blind to it
**by construction, not by oversight**. Four survivors on a six-change repair, two thirds of which was
hardening with nothing asserting it.

`test_every_indicator_reads_the_deepened_brand_token` was written in response: the repair's **shape**
is a property too — one component indicating one state reads one colour, and that colour is the token
every theme already declares with both appearance arms. With it, **8 mutations, all 8 caught**, and
each revert is paired with the case that can actually see it: **stylique with the arithmetic** (it
really was below the floor, so this proves the arithmetic is what catches a sub-floor colour), and
the two hardening themes **with the token case** (the only one that can). Pairing everything with the
token case would have hidden which case did the work.

Two further mutations check the two instruments against each other in both directions — the browser
tool dropping the gallery thumbnail, and the browser tool measuring an indicator the source test does
not. Both caught. That pair exists because the reason the thumbnail went unmeasured for a day is
exactly that one instrument knew about it and the other did not.

### 7b. A FALSE POSITIVE IN THIS LANE'S OWN RATCHET, caught on its first run

The set-agreement case read `/active:\s*'([^']+)'/` out of the instrument's list — which also matches
the tail of `inactive:`, so it reported `.tab-button:not(.active)` as an indicator the source test
fails to compute and **failed on a correct list**. A false positive shaped exactly like the drift it
is written to catch. `(?<!in)` fixes it and the lookbehind is commented as load-bearing.

### 7c. Anchoring, which the sibling battery got wrong once

The mutations are anchored on the **selectors**, not the declarations. Both indicators in
`greentic/main-style.css` now sit three lines apart carrying the **identical**
`border-color: var(--brand-ink-on-surface, var(--primary-color));` line, so a declaration anchor is
ambiguous between them: `mutate.py` would rewrite whichever came first and the run would still read
clean. Injecting a competing declaration at the head of the named rule is unambiguous. The sibling
ink battery had the mirror-image problem — its anchor *included* the border line, so after this
repair every one of its mutations would have failed to **apply** rather than failed to be caught.
