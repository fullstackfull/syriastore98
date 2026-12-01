# `GAP-378` — `/platform/approvals` horizontal overflow, closed 2026-12-01

`P06-06` (premium Super Admin UX, Addendum C: *responsive*), on `IAM-003`'s screen.

## What the register said, and what was actually wrong

`GAP-378` measured the figure correctly, bisected it to the screen's own table, and then stopped:

> Its `.table-responsive` wrapper computes `overflow-x: auto` and is 316px wide, **and why it does
> not contain the table is unresolved**; `contain: paint` on the wrapper fixes the figure where
> `overflow-x: hidden` does not.

**The wrapper does contain the table.** What it does not contain is the reject form's
**visually hidden label**. Measured here by toggling one arm at a time at a 390px viewport and
reading `document.documentElement.scrollWidth` (Chromium via Playwright, `APP_DEBUG` off, the
preview fixture built by `database/seed-p2dev.php`):

| arm | `scrollWidth` | verdict |
|---|---|---|
| baseline | **874** (viewport 390 → **+484**) | |
| hide `<caption class="visually-hidden">` | 874 | no change — the captions are innocent |
| table `th`/`td` → `position: static` | 874 | no change — the **sticky headers are innocent** |
| hide `label.visually-hidden` | **390** | **zero** |
| `.table-responsive` → `position: relative` | **390** | **zero**, wrapper still 316/1230 |
| hide `table.ss-table` | 390 | the register's own arm, reproduced |

At 768px the same arms read 886 → 768.

Bootstrap's `.visually-hidden` is `position: absolute` with `auto` offsets, so it resolves against
the nearest **positioned** ancestor, and an absolutely positioned box is not clipped by an
ancestor's `overflow` unless that ancestor is its containing block. `.table-responsive` is
`position: static`, so the label's containing block was outside the scroll container; its static
position sits inside the 735px Decision column at **x = 874**, which **is** the document width.

## It was not an unresolved mystery — it was a rule the next component had not applied

`.ss-visually-hidden`'s own docblock in `public/css/store-syria-ds.css` already records the order
board's 57 escaped labels (+295px, `P2.5-DESIGN-B`) and ends:

> Any new scrolling component holding one of these needs the same.

`.ss-table-wrap` is such a component and did not have `position: relative`. So the remedy needed no
owner decision and no new pattern: it is the one this repository had already chosen and written
down, including the alternative it had already rejected — `contain: paint` zeroes the figure and
clips focus rings and any deliberate overflow with them.

## The fix

1. `public/css/store-syria-ds.css` — `position: relative` on `.ss-table-wrap`, with the
   measurement above recorded beside it.
2. `resources/views/platform/approvals.blade.php` — both tables moved from Bootstrap's
   `.table-responsive` into the design system's `.ss-table-wrap`, which is the wrapper that
   matches the `.ss-table` already inside them.

**Bootstrap's `.table-responsive` is deliberately NOT changed, and a test asserts that it is not.**
It wraps the grids of all 70 vendored modules, whose action dropdowns rely on escaping it, so
making it a containing block would clip them — a far larger regression than the one being fixed.
`.ss-table-wrap` is first party and was used by **ten** views before this change, eleven with this
screen; none of the eleven holds a dropdown, checked before changing it. The count is given both
ways on purpose — a reader counting today gets eleven and would otherwise read the claim as stale.

## Measured after

`tests/Support/bin/measure-operator-nav-responsive.cjs`, unmodified, same fixture, same widths:

| | before | after |
|---|---|---|
| findings | **8** | **0** |
| cells measured | 64 of 64 | 64 of 64 |
| premise failures | 0 | 0 |
| `/platform/approvals` overflow | +484 / +118 / 0 / 0 | **+0 at every width** |
| the other three screens | +0 everywhere | +0 everywhere |
| sidebar reachability | 16 of 16 at every width | 16 of 16 at every width |

Full output: `before-operator-nav-responsive.txt`, `after-operator-nav-responsive.txt`.

Every screen that uses `.ss-table-wrap` was then driven at 390px to check the change is not a
regression anywhere else — overflow **0** on all of them, wrappers still scrolling
(`clientWidth/scrollWidth` 316/1230 on approvals, 316/507 on `platform/site-content`, 316/702 on
`platform/documentation`), `position: relative`, `overflow-x: auto`, and `.phpdebugbar` roots **0**
per page, which is how `APP_DEBUG` off is asserted rather than assumed.

`platform/site-content` and `platform/documentation` also hold tables wider than a phone and were
already at +0, so for them this change is **preventative**, not a repair.

## Ratchets

- `tests/Unit/Ui/ScrollWrapperIsAPositioningContextTest` — **6 cases, 15 assertions** (this read
  "7 cases" in the first draft of this file, the commit message and two register rows — the **7** is
  the mutation count, and the two figures sat one line apart, which is exactly how a duplicated
  number goes wrong here): the positioning context, that
  the wrapper still scrolls, that the rejected `contain: paint` is not used, that the fix is **not**
  generalised onto `.table-responsive`, that this screen keeps the design system's wrapper on both
  tables, and the premise that the measured escapee is still there.
- `tests/Support/bin/mutate-gap378-scroll-wrapper.py` — **7 mutations, 7 caught**.

The source ratchet is worth having because the overflow is **0 at 1024px and above**: nobody
reviewing this screen on a laptop would see the regression if the class were changed back.

## What this does NOT close

Human acceptance. `P06-06` and `PHASE-06-IAM-FAMILY.md` §8 both record that this screen has never
been looked at by a person in Arabic (RTL) or in dark mode. A geometric measurement in four
combinations is not that.
