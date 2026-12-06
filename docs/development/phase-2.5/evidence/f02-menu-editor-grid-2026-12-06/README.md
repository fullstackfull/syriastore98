# `P2.5-F-02` — the menu editor's three unclosed divs, measured before and after

**Run 2026-12-06. `APP_DEBUG=false` and `DEBUGBAR_ENABLED=false`** — stated because it is the
control, not a number: the debug bar measures `span.phpdebugbar-badge` at 3.89:1 and the badge COUNT
varies by surface, so a harness that subtracts a constant is wrong on the next screen. The harness
asserts `.phpdebugbar` is absent from the DOM rather than trusting the file, and that assertion is
in every one of the 8 sidecars.

**Docroot confirmed through `/proc/<pid>/cwd` before any figure was read**: the `php artisan serve`
process on port 8217 reported `/home/user/wt/j-modroutes`. A sibling harness's docblock records a
run that measured another worktree's code and reported it as this one's.

Fixture: `database/p2dev.sqlite` — `migrate` (229 migrations), `seed-p2dev.php`,
`enable-p2dev-modules.php`, one `Menu` row for store 1, and the merchant holding **`Manage Menu`,
`Edit Menu`, `Delete Menu` and NOT `Create Menu`**, so these are the edit-only branch in both
states. `SESSION_DRIVER=file` and `CACHE_STORE=file` (the fixture has no `sessions` table).

## What a merchant was getting

`menu/edit.blade.php` emitted three fewer `</div>` than `<div`. The source is balanced 65/65 — the
closers live in branches that are never emitted — so **no source census can see this**, and the
rendered page returns HTTP 200 and looks nearly right, so **no status assertion and no screenshot
eyeball can see it either**. The browser repairs it, and the bill goes to the merchant:

| viewport | content panel BEFORE | content panel AFTER | gain |
|---|---|---|---|
| 1440 | 598 × 191 | 821 × 366 | **+223px, +37%** |
| 1200 | 356 × 191 | 499 × 327 | +143px, +40% |
| 1024 | 391 × 191 | 545 × 300 | +154px, +39% |
| 768 | 236 × 212 | 339 × 327 | +103px, **+44%** |

The three were an orphaned right-hand column — `<div class="col-xxl-9 col-lg-7 col-md-6 cat-view">`
opened OUTSIDE the `@if ($menu == '')` branch that holds its content and its closer, a condition
that compares a model to a string and can never be true — and the section's two outermost closers,
for `col-xl-12` and its own `row`. Because the parser pairs closers LIFO, the stack dump of the
rendered page named `dash-container` and `dash-content`: **two elements this view does not contain**,
which is how the defect looked like shared chrome. Four other admin screens (`/dashboard`,
`/product`, `/order`, `/profile`) measured **balanced on the same shell**, which is what refuted
that and kept this out of `D-25`'s reserved scope.

**The outer column did not move.** Its painted box is identical before and after at all four widths
— 821×366 at 1440, 499×327 at 1200, 545×300 at 1024, 339×327 at 768, same x and y — and
`scrollWidth` never exceeded the viewport in any leg. What changed is that the content stopped being
a CHILD of the orphan (`nestedCatViews` 1 → 0) and became the column itself. So the repair is not a
re-layout; it recovers a quarter of the editor's width that the browser's error recovery had been
quietly charging.

`col-sm-9` was also not the picker column's complement and never had been: that column is
`col-xxl-3 col-lg-5 col-md-6`, so 6+9 and 5+9 both overflow a 12-column row. The live content column
now carries the widths the dead branch's own newer markup declares.

## The four combinations

Eight captures, `<surface>__<light|dark>-<lang>.png`, each with a `P2.5-B-02` `.assert.json`
sidecar. `verify-capture-assertions.php`: **8 captures, 8 sidecars, 8 judged, 0 findings, 4
theme-pairs formed, PASS.**

**The pair count is the part that matters, and the first run of this evidence set did NOT have it.**
The names were `after-light-ltr` and so on, which do not parse as the convention, so the theme-pair
floor formed **0 pairs from 8 sidecars** and the tool said so in terms: *"A zero finding count here
would be a rule that never ran, not a clean evidence base."* That is the fourth capture condition
arriving against this very directory — a clean reading of a rule that never ran.

**And the same run produced a real finding on four captures:** `lang-mismatch: claims ar, the
document read en`. `set-preview-state.php` sets `SITE_RTL` and says nothing about language, so an
"RTL" leg was **English mirrored**, not Arabic. The harness had INFERRED `lang` from text direction;
it now READS `document.documentElement.lang`, and the caller sets the merchant's `language` per leg.
The Arabic legs now carry `lang="ar" dir="rtl"` with 15 Arabic strings in the body. A claim derived
from the same source as the thing it certifies cannot catch the caller getting it wrong — which is
why both halves of this directory's clean verdict were earned by first seeing the tool refuse.

**No linguistic or visual acceptance is claimed for the Arabic legs.** They render in Arabic, in
RTL, with the dark stylesheet the server chose; whether the wording is right is a human judgement
nobody here is entitled to make.

## Instruments

* `docs/development/phase-2.5/tools/measure-menu-editor-grid.cjs` — the recovered DOM, the ancestor
  chain of each `.cat-view`, the painted geometry, and a sidecar per capture. Its premise limb was
  falsified against `/dashboard`: three premises fired (*"landed at … not the editor"*, *"#main-row
  is absent"*, *"no .cat-view column rendered"*) and it refused, while reporting
  `nestedCatViews=0` — a clean-looking zero on a page with no grid at all, which is exactly why the
  premise limb is not optional.
* `tests/Feature/Merchant/MenuEditorLivePathRendersTest` — the two cases that pinned `+3` now assert
  `0`, in both permission branches and all four combinations, **plus structure rather than balance
  alone**: a count of zero is reachable by markup that is balanced and still wrong.
* `tests/Support/bin/mutate-p25-f02-menu-editor.py` — **15 mutants, all as declared** (14 caught, 1
  declared survivor). Three are new: re-orphaning the column, removing the two closers, and
  reverting the content column to `col-sm-9` — the last being precisely the "balanced and still
  wrong" case the superseded comment warned about.

## Addendum, same day — the required gate caught a third thing, and it rewrites the history

`BladeDivBalanceTest` ("no merchant view closes a `<div>` it did not open") went **RED** on this
repair: the view's SOURCE now emitted two more `</div>` than `<div>`. Its docblock names the reason
in one line — *"FIVE WERE REMOVED: coupon/index, faq/create, blog/create, blog-category/index (one
each) and **menu/edit (two)**"*. `P2.5-WAVE-17` removed exactly the two closers this repair put
back.

**Measured instead of argued, by a stack walk of each conditional region:** the big dead
`@if ($menu == '')` branch over-closes by **exactly two** — 20 opens against 22 closes, one stray
closer in its copied picker markup and one before its `@endif`. The live path was short two. **The
file count balanced at 66/66 because the two errors cancelled**, and `WAVE-17` read that file count,
removed two closers that were doing real work, and recorded that the change *"changed no pixel"* —
true of the four other views it touched, and **not true of this one**, where it left `col-xl-12` and
the section's own `row` open so the LAYOUT's closers were consumed closing them.

So the correction is not "add two closers": it is **remove the two strays from the dead branch and
keep the two live ones**. That leaves the dead branch balanced at 20/20, the file at 66/66 and the
rendered page at 0 — all three at once, which is the state no single-document census could have
reported, and the reason both censuses now agree instead of trading places.

**This is the clearest instance on this branch of a census measuring a different document than the
reader gets.** `BladeDivBalanceTest` was GREEN on the broken page and RED on the fixed one, and
acting on it is what broke the page in the first place. Neither census is wrong; each answers its own
question, and only the two together locate the defect. Both are kept, and the dead branch's internal
balance is now what reconciles them.

`EvidenceDirectoriesRecordWhatTheyVouchForTest` also refused this directory, for holding captures
and **no machine-readable record at all** — findings that *"can only be attested"*, which is the
`P2.5-G-03` defect. The harness now writes `measurements.json` **in the same run as the captures**,
merging rather than overwriting, since that test's sibling case catches a filtered re-run recording a
subset of what a directory vouches for. Both capture sets were re-shot on the final source so the
record and the pictures come from one tree.

Required gates after the correction: `tests/Unit/Governance`, `tests/Unit/Security`,
`tests/Unit/Ci`, `tests/Unit/Ui`, `tests/Feature/Tenancy` — **3,789 passed, 1 skipped, 0 failed**
(75,458 assertions). Mutation roster: **15, ALL AS DECLARED.**
