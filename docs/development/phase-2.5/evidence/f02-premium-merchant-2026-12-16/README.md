# `P2.5-F-02` — the product catalogue and the stock report, measured before and after

**Run 2026-12-16. `APP_DEBUG=false`** — stated because it is the control, not a number: with the
debug bar on, a contrast harness measures `span.phpdebugbar-badge` at 3.89:1 and the badge COUNT
varies by surface, so a harness that subtracts a constant is wrong on the next screen. The sweep
asserts `.phpdebugbar` is absent from the DOM per cell rather than trusting the file, and that
assertion is in every one of the **24** `.assert.json` sidecars here — 12 before and 12 after, four
combinations for `/product-list` and four each for the stock report's two routes. All 24 name the
debug bar; none of them is a figure to quote, they are the premise for the figures that follow.

**Docroot confirmed through `/proc/<pid>/cwd` before any figure was read**: the `php artisan serve`
process on port 8941 reported `/home/user/wt/premium-merchant`. Two sibling lanes were serving
`/home/user/wt/premium-superadmin` on 8777 and `/home/user/wt/premium-storefront` on 8319 at the
same time, which is exactly the situation in which a figure gets attributed to the wrong worktree.

Fixture: `database/p2dev.sqlite` — `migrate --force` (203 tables), `database/seed-p2dev.php`
(merchant=2, store=1, categories=4, tags=3, products=32, orders=7, refunds=1, billing=7, notes=56,
attributes=2 with 6 options, variants=8, images=6), `enable-p2dev-modules.php`,
`touch storage/installed`. `SESSION_DRIVER=file` and `CACHE_STORE=file` (the fixture has no
`sessions` table). The merchant holds the 14 harness permissions and the 6 finance permissions.

**The fixture reproduces the phase census.** `/product-list` measured **31 page controls, 20
visible, 18 small targets** before the change — the aiming list in
`PHASE-2.5-OPEN-OWNER-DECISIONS-2026-11-30.md` §2 records `31/20` with `18 targets under 44px` for
this surface. Two independent figures agreeing is the premise for believing anything below.
`/stock-report` and `/stock-reports` measured `47/17` and `47/22` against the list's `44/16` and
`44/21`, i.e. three more controls and one more visible in each — the fixture's own data, not a
disagreement about the screen.

Instruments, both of them already in the repository and reused rather than rebuilt:
`docs/development/phase-2.5/tools/measure-merchant-admin-sweep.cjs` (1440x900, four combinations,
`deviceScaleFactor` 1 by construction) and `docs/development/phase-2/tools/set-admin-preview-state.php`.

---

## 1. `/product-list` — the catalogue

Nine composition defects were measured on the rendered page; the view's own header names all nine.
The grid had **no `@else` arm on the cover-image conditional**, so with a nullable column 0 of 11
cards rendered a frame at all; the product name was an **anchor with no destination**; four `<h6>`
per card were **value holders**, so eleven products produced forty-four headings; and the tile was
**three nested host card shells**, thirty-three for eleven products.

| | before | after |
|---|---|---|
| host `.card` shells, rendered | **33** | **0** |
| design-system `.ss-card`, rendered | 0 | **11** |
| cards with a media frame | 0 of 11 | **11 of 11** |
| headings per card | 4 (`<h6>`, all value holders) | **1** (`<h2>`, the product's name) |
| the name is a working link | no (`<a>` with no destination) | **yes** |
| page controls, all / visible | 31 / **20** | 42 / **42** |
| small-target findings, 4 combinations | 72 | 72 |
| **of those, below the WCAG 2.5.8 AA 24px floor** | **44** | **0** |
| contrast findings | 0 | 0 |
| nameless controls | 0 | 0 |

**THE TOTAL THAT DID NOT MOVE IS THE POINT.** 72 before and 72 after. What changed is what those 72
are: before, 44 of them were the per-card kebab at **20x20**, which is under SC 2.5.8's own AA
floor; after, the kebab is **73x44** and absent from the list entirely, and the 44 findings that
replaced it are the new visible Edit control at 71x32 — above the AA floor, below the owner's
stricter 44px floor, which is an open owner decision (§8 of the open-decisions document, 4,293
findings phase-wide) and not this lane's to settle unilaterally. A reader comparing only the totals
would see a screen that had not changed.

**The 116 figure that an earlier hand probe produced for this surface was wrong** and is recorded
here because the error is instructive: it counted the eleven inline title links as small targets.
SC 2.5.8 exempts a target whose activation area is in a sentence or a block of text, and the
project's own sweep applies that exemption. A probe written beside the instrument rather than
using it disagreed with it by 44 findings.

RTL is where this surface's subtlest defect lived. The title used Bootstrap's `.text-truncate`,
which puts the ellipsis at the inline-END — in an RTL paragraph that is the LEFT — so every Arabic
capture read `...ven Panel No. 24`: the **beginning** of each Latin product name removed. In
English the names fitted and the class did nothing, so it was invisible in LTR. Replaced by
wrapping (`.ssp-tile__name`), following this repository's settled precedent on
`order/grid.blade.php`, whose own note says any truncation reintroduces the collision for ids that
differ in their final character. Re-measured: `truncated: 0` in all four combinations.

Geometry, all four combinations, `APP_DEBUG` off:

```
light ltr en  tiles=11 perRow=4 kebab=73x44 truncated=0 media=56x56
dark  ltr en  tiles=11 perRow=4 kebab=73x44 truncated=0 media=56x56
light rtl ar  tiles=11 perRow=4 kebab=73x44 truncated=0 media=56x56
dark  rtl ar  tiles=11 perRow=4 kebab=73x44 truncated=0 media=56x56
```

### The tile title's ink, which this evidence corrects rather than claims

The stylesheet first said the tile title "is not painted blue". Measured, that was true in one
theme out of two:

```
light   the `color: inherit` wins          -> rgb(26,29,35)    = --ss-fg
dark    it is overridden                   -> rgb(120,148,198) = --ss-brand-ontext-dark
```

The dark value comes from the host-override arm in `public/css/custom.css` that lifts every
`.dash-content` anchor to the brand ink for contrast; its specificity is (0,9,3) and it is
flagged, so nothing keyed on a single class can reach it. **It is not fought, and the reason is a
measurement rather than a preference**: `/customer-grid`, the premium card grid this tile follows,
renders its own `a.ss-card__title` at **exactly those two inks in exactly those two themes**, so
matching it is consistency with the settled pattern and an undo arm here would make this the only
card grid in the product whose title ink diverges in dark. The declaration still earns its place —
appending a control anchor with no class into the same heading reads `rgb(51,93,168)` in light and
`rgb(120,148,198)` in dark, so it is load-bearing in light and inert in dark. Neither value is a
contrast failure; the sweep reports 0 contrast findings in all four combinations.

---

## 2. `/stock-report` and `/stock-reports` — one view, two of the sixty-one surfaces

The layout was a sticky quarter-page rail of three stacked pills beside the tables. The cost was
not cosmetic.

| | before | after |
|---|---|---|
| rail | 268 x 183, sticky | **1145 x 54**, in flow |
| table scroll container | 803px | **1143px** |
| table natural width | 905px | 1143px |
| **clipped horizontally** | **102px** | **0px** |
| host card shells inside panes | 3 (the view's own) | **0** |
| design-system cards inside panes | 0 | **3** |
| stray grid row inside a card | 1 (pane one only) | 0 |
| panes stating their own rule | 0 | **3** |
| exactly one tab selected | 1 | 1 |
| English quantity header | `Stock Quntity` | `Stock Quantity` |

Measured in light-LTR and dark-RTL alike. The last of the five columns is the **pinned action
column** — the one a merchant reaches for — and it was cut off on every view of this screen, in
both themes and both directions, while a status code, a contrast sweep, a control census and an
accessible-name census all read straight through it. The three remaining `.card` elements inside
the panes after the change are DataTables' own `dataTables_processing card` overlays, injected by
the library; the view itself contributes none.

The three panes are now one loop. They had drifted: pane one carried an extra full-width column
wrapper **and** a stray `<div class="row mt-3 g-0">` around its table body that the other two did
not, so the first tab's table was inset differently from the other two. One loop cannot drift.

Each pane now states the rule that puts a product in it, read from `lowStockRows()`,
`outOfStockRows()` and `mostStockedRows()`. Those predicates are genuinely subtle — the handler
comments record a measured defect in which one product read LOW on the catalogue, was ABSENT from
this report and read OUT in the next tab.

`Stock Quntity` was corrected in all three headers. Measured first: **all sixteen locale files
already carry BOTH keys**, so no locale falls back to an English literal. Arabic was already
identical for the two spellings (`كمية المخزون`), which is why the before captures show correct
Arabic and incorrect English on the same screen.

### A latent defect the redesign removed, which nothing could have found from the rendered page

The rail defaulted to the low-stock tab when the session key was absent and the panes defaulted to
**nothing**, so in that state the first tab announced itself selected and no table showed at all.
`StockReport()` always writes the key, so the state is unreachable through the product and the
existing pairing test (`StockReportTabsTest`) could not see it. The active tab is now resolved once
above both loops, so the two halves read the same value by construction.

---

## What is NOT here

**A count on each stock tab.** It was the obvious addition and it is the expensive one: the only
figure that would AGREE with its table comes from calling the same row builder, and each of the
three loads the store's whole catalogue into PHP, issues a variant query per variant product and
resolves a category per row — so three counts on page load would double a cost the screen already
pays three times over its data endpoints. Restating the predicate cheaply in SQL is how the
three-answers-for-one-row defect above was born. Expensive-and-true or cheap-and-wrong; a report
screen does not get the second. Recorded as a deferral with that blocker, not dropped.

**Human visual approval.** Nobody has looked at either screen with human eyes. The two Arabic
strings added for the catalogue and the three rule sentences added for the stock report have had no
native Arabic reader. Both are stated in the views' own headers so the next reader meets them there.

## Files

- `before/product_list__{light,dark}-{en,ar}.png` and `after/` — 4 combinations each
- `before/stock_report{,s}__{light,dark}-{en,ar}.png` and `after/` — 4 combinations each per route
- `before/measurements.json`, `after/measurements.json` — the catalogue sweep, with per-cell
  `.assert.json` sidecars asserting `debugbarRoots == 0`
- `before/measurements-stock.json`, `after/measurements-stock.json` — the stock report sweep

## Four existing guards fired on this pass, and what was done about each

A composition redesign walks straight into assertions written by earlier slices. All four were
treated as findings, not as obstacles; none was weakened to get green.

1. **`PanelSurfaceTranslationCensusTest`** — the three new stock-report rule sentences rendered in
   **English on an Arabic merchant's screen**. Found independently by a browser probe before the
   suite reported it and fixed in `ar.json` and `en.json`; the census then agreed. The Arabic has
   had no native reader, which is stated in the view.
2. **`ProductGridBadgeContrastTest::test_the_stock_rule_in_the_view_is_byte_identical`** — **the
   change was reverted, not the test.** The redesign had lifted the out-of-stock threshold
   comparison into a named `$ssThreshold`, which reads better. That test's docblock records why it
   is keyed byte-identically: the shipped Flutter app's `lib/core/stock/stock_state.dart`
   implements `<=` **citing that exact view line**, and its own parity test pins it in ten cases. A
   composition change does not get to edit a contract with a shipped client. The expression is
   written out in full again, and the view now says why it must stay that way.
3. **`StockReportPredicateTest::test_every_stock_tab_pins_its_action_column_to_the_visible_edge`**
   — it counted `ss-dt-card-body` **three times in the source**, and its own docblock gives the
   reason: *"two of the three were a copy of the first and a fix applied to one is easy to miss on
   the others"*. This redesign removed that reason by folding the three panes into one loop, so a
   source count of 3 would now fail against markup that is **more** correct than what it was
   written for. Moved to counting the **rendered page**, where it must still be 3 — a stronger
   instrument, since that is what the browser receives and what the CSS selector must match.
4. **`ProductGridBadgeContrastTest::test_the_decorative_add_product_icon_chip_was_left_alone`** — a
   scope control asserting the host `<div class="bg-primary proj-add-icon">` survived an earlier
   **contrast** slice untouched. It held, and its premise then expired: this is an authorised
   layout change. Re-pointed at the property it was actually about — the Add tile's icon mark
   stays decorative, carrying no text and hidden from assistive technology — plus a negative
   assertion that the host chip does not come back beside the design-system tile.

Both re-pointed assertions and the reverted contract line are mutation-proved, because a
re-pointed assertion that no longer bites is a guard deleted with extra steps.

## The catalogue grid's interiors were 30px out of alignment, measured

With the tiles rendered, every name box is 45px — the name is not the cause — while the meta row
is 30px on most cards and 60px on the one card per row whose category name pushes the stock badge
onto a second line. **Every row had exactly one card whose fact list began 30px below its
neighbours'.** Reserving the slot takes the spread to **0 in all three rows**, re-measured. The
cost is stated rather than hidden: on a row where no card happens to wrap, every card grows by
30px — so the reservation is scoped to the multi-column arm, and below the grid's one-column
breakpoint, where there is no neighbour to align with, a phone pays nothing.

Pinned in CI by `tests/Unit/Ui/ProductCatalogueTileCompositionTest`,
`tests/Unit/Ui/StockReportCompositionTest`, `tests/Unit/Ui/PremiumMerchantStylesheetScopeTest` and
`tests/Unit/Ui/PremiumMerchantMutationRosterIsLiveTest`; every assertion in the first three is
proved to bite individually by `tests/Support/bin/mutate-p25-f02-premium-merchant.py` — **31
entries, 31 CAUGHT**, of which five guard the four points above.

One entry was first filed as a declared survivor on an equivalence argument about my own test that
was simply false; the harness answered `WRONGLY-CAUGHT` and refused the run, and the reasoning was
deleted rather than the flag flipped. That is the same failure as the stylesheet comment corrected
earlier on this page — a claim in prose that the measurement contradicts — caught the same way.
