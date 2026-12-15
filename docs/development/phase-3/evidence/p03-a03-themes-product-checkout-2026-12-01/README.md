# `P03-A-03` — product detail and checkout on **techzonix** and **greentic**

**Date:** 2026-12-01 · **Branch:** `claude/wip2-store` · **20 captures, 3 axe runs, 1 mutation run**

The 2026-12-01 work on this row measured and photographed `/product/{slug}` and `/checkout` — on
the two fixture stores that render **stylique** and **stylique-2**. The row named the residual
plainly: *"greentic and techzonix product and checkout pages are still un-photographed"*, and the
axe sweep that reported **104 nodes → 8** had never loaded either theme's product page.

This directory is that residual, closed. **And widening the sweep by two themes found a defect the
narrow one could not see**, which is the same shape as widening it by two surfaces did a day
earlier.

---

## 1. THE FINDING: the product tab strip fails on ALL THREE themes, each in a different appearance

`verify-a11y-matrix.cjs`, axe-core 4.10.2, tags `wcag2a/wcag2aa/wcag21a/wcag21aa`, `APP_DEBUG=false`,
**96 page loads** (2 stores × 2 locales × 4 appearance states × 4 fixed routes + the discovered
product route + `/checkout`). 0 loads rendered the wrong appearance or direction; every combination
yielded a product route to scan.

`axe-BEFORE-the-tab-strip-fix.txt`:

| theme | node | colour on surface | ratio | which appearances |
|---|---|---|---|---|
| techzonix | `button.tab-button` | `#9952e0` on `#262b33` | **3.14:1** | `dark`, `auto/os-dk` — **4 nodes** |
| greentic | `button.tab-button` | `#39843c` on `#262b33` | **3.07:1** | `dark`, `auto/os-dk` — **4 nodes** |

and the committed stylique run (`../p03-a03-product-checkout-2026-12-01/axe-AFTER-the-fixes.txt`)
reports the same component the other way round:

| stylique | `button.tab-button` | `#f8796c` on `#ffffff` | **2.64:1** | `light`, `auto/os-lt` — **8 nodes** |
|---|---|---|---|---|

**SO THE 8 REMAINING NODES WERE NEVER "STYLIQUE'S BRAND COLOUR IN LIGHT MODE".** They were one
component, `button.tab-button.active`, failing on **every theme** — in LIGHT where the brand is too
light for white, and in DARK where it is too dark for the dark card. The failing direction flips by
theme because each brand colour sits on a different side of the surfaces, so a sweep that covered
one theme family saw exactly half the defect and reported the half it saw as the whole.

That is the same overclaim shape as M2's *"no axe-detectable violation on any of the 160 loads"*,
one level out: a figure true of the stores somebody happened to seed. It had already reached an
owner question — `J52` put **8 nodes on one theme** to the owner as a brand decision. The real
figure is **24 across three themes in two opposite directions**, and `J52`'s entry has been
corrected.

## 2. THE FIX, and why it took no new decision

Each theme already declares `--brand-ink-on-surface` — the brand colour **deepened for light text
and lightened for dark** — with both appearance arms, and the shared appearance layer already reads
it for `.text-primary`, `.btn-outline` and `.border-[var(--primary-color)]`. stylique even applies
the token **ten lines above the defect**:

```
.collection-sec ul li .tab-btn.active { color: var(--brand-ink-on-surface, …); }   M2-E, fixed
.tab-button.active                    { color: var(--primary-color) !important; }  NOT fixed
```

`.tab-btn` is the **home page's** collection tabs, on a route M2 scanned. `.tab-button` is the
**product page's** tab strip, on a route nothing scanned until 2026-12-01. Two components, nearly
the same class name, ten lines apart in one file, and only the one on a scanned route was fixed.
**That is the entire mechanism of this defect** — it is not a colour nobody checked, it is a
repair that stopped at the edge of the measurement.

So the repair points the tab strip at the token the theme already declares, in all three themes:

```css
color: var(--brand-ink-on-surface, var(--primary-color)) !important;
```

**No brand colour changes and no fill changes.** Predicted from the shipped tokens and then
measured: stylique light 2.64 → **4.98:1**, techzonix dark 3.14 → **5.59:1**, greentic dark 3.07 →
**5.05:1**; the arms that already passed stay passing (stylique dark 5.28:1, techzonix light 5.31:1,
greentic light 5.12:1).

`!important` is **kept**, and that is not tidiness: the markup carries `text-gray-500`, a Tailwind
utility the runtime JIT CDN injects into the document *after* this stylesheet, so an unweighted
declaration loses on **source order** at equal specificity — and source order is a property of the
rendered document that no source test can see.

**Driven, same command, same fixture:** `axe-AFTER-the-tab-strip-fix.txt` —
*"no violations of the rules axe can automate"*, 8 → **0**, and no rule that was not touched moved.

## 3. The 16 captures

2 stores × 2 surfaces × 2 locales × 2 appearances, desktop viewport, **0 premise failures of 16** — plus the themeless store's 4 checkout cells in §3a, for **20** in this directory, all with 0 premise failures.

| | |
|---|---|
| stores | `p3fixt-homs-tech` (**techzonix**), `p3fixt-latakia-green` (**greentic**), and `p3fixt-no-theme` (checkout only, §3a) |
| surfaces | `/product/{slug}` and `/checkout` |
| product instances | `p3fixt-ht-bank`, `p3fixt-lg-basil` — **discovered** from each store's own home page, not hard-coded |
| theme actually rendered | recorded per row: `techzonix` / `greentic`, never a silent fallback to `config('theme.active')` |

`storefront-matrix-p3fixt-homs-tech.json` and `storefront-matrix-p3fixt-latakia-green.json` hold the
per-row record — HTTP status, `dir`, resolved appearance, the theme that actually rendered, the
stylesheet count and the byte count. Each store's json comes from **its own run**, not from a shared
output directory where the second run would overwrite the first.

### What these pictures do NOT show, said rather than left to be inferred

1. **The tab strip itself is below the fold.** The capture is the 1440×900 viewport, and the
   component this slice fixed sits under the gallery. The pictures are evidence that both themes
   render these two surfaces in all four combinations; the **fix** is evidenced by the two axe runs,
   which read the composited painted colour of that element on every one of the 96 loads.
2. **Checkout's order summary is in none of these captures and cannot be.**
   `public/assets/js/front-theme.js` replaces `.checkout_page_cart` wholesale from an AJAX response
   and the server-rendered panel is 0 bytes — the same blind spot the stylique set records, for the
   same reason, and no re-run of this harness changes it.
3. **Two of the five fixture stores**, as the stylique set was — the other two. Between the two
   directories, four of the five stores now have product and checkout pictures; `p3fixt-no-theme`
   (the `theme_id = ''` store) has neither.

## 3a. The themeless store, scanned the same day — and it SETTLES a documented contradiction

`axe-themeless-store.txt`: `p3fixt-no-theme` over **40 page loads** (1 store × 2 locales × 4
appearance states × `/home`, `/product-list`, `/cart`, `/login`, `/checkout`) —
**no violations of the rules axe can automate.** Product detail was **not** scanned, because that
store has no catalogue and no combination yielded a product link; the harness prints those eight
combinations under their own heading as *"not a pass, a gap in this run"* rather than counting them.

**So all five of the harness's declared stores have now been axe-scanned on these routes** — the
two stylique-family ones in the committed run of 2026-12-01, these two, and the themeless one — but
across **two fixtures on two dates**, not in one five-store run. Said that way because it cannot be
said the other way.

**AND THE THEMELESS STORE DOES NOT DO WHAT THE HARNESS'S OWN DOCBLOCK SAYS IT DOES.**
`storefront-matrix.cjs` §3 warns that a store with an empty `stores.theme_id` *"skips `Theme::set()`
and gets that base layout, so Arabic renders left-to-right with a stylesheet path that exists in no
theme"*. Driven on 12 rows (3 routes × 2 locales × 2 appearances, 0 premise failures): the store
resolves **stylique**, `dir` is `rtl` in Arabic and `ltr` in English on every row, **3** stylesheets
load and **0** are broken. `config('theme.active')` is `stylique`, so the fall-through lands on a
real theme rather than on the base layout — which is what `CLAUDE.md` says and what the M0 fix the
docblock itself mentions did. The warning is a historical statement reading as current state, and
measuring it is cheaper than arguing about it. **A `curl` with a `LANGUAGE` cookie is NOT the
instrument here** and said the opposite: it reports `dir="ltr"` for Arabic on *every* store, themed
ones included, because the locale switch is driven in-browser. One probe, two stores, same wrong
answer — which is the control that showed the probe rather than the product was at fault.

## 4. Reproducing it

```
APP_ENV=local php artisan migrate:fresh --seed --force
APP_ENV=local php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
APP_ENV=local php docs/development/phase-3/tools/seed-storefront-fixture.php
#   ^^^^^^^^^^^^^^ NOT OPTIONAL, and its absence is why this recipe used to produce only three of
#   the five declared stores while all three commands exited 0. There is no `.env`, so APP_ENV
#   defaults to `production`; `seed-p2dev.php:15` refuses outside local/testing and it is the only
#   creator of `damascus-textiles` and `aleppo-soap`; and `tinker --execute` prints the exception
#   and exits 0. Measured 2026-12-01. The fixture tool now refuses an incomplete set and says so.
ln -s ../themes public/themes ; ln -s ../uploads public/uploads     # both gitignored
touch storage/installed                                             # or every route 302s to /install
PORT=<a port no other worktree is using> docs/development/phase-2.5/tools/serve-dev.sh

SS_P3_PORT=<yours> SS_P3_STORES="p3fixt-homs-tech,p3fixt-latakia-green" \
  node docs/development/phase-3/tools/verify-a11y-matrix.cjs --detail

node docs/development/phase-3/tools/storefront-matrix.cjs \
  --base http://127.0.0.1:<yours> --store p3fixt-homs-tech \
  --out <dir> --paths /product/<discovered>,/checkout --viewports desktop
```

**AND ON THIS FIXTURE THE TWO STORES THE PUBLISHED SWEEP USED DO NOT EXIST.** A clean
`migrate:fresh --seed` plus `seed-p2dev.php` issues `my-store` (1) and `stylique` (2); the fixture
then creates `p3fixt-no-theme` (3), `p3fixt-homs-tech` (4) and `p3fixt-latakia-green` (5), and the
seeder prints *"no store with slug damascus-textiles, skipped"* and the same for `aleppo-soap`.
Those two are `seed-p2dev.php` artefacts of an earlier container. So the **stylique** half of this
finding is **not re-measurable here**, and it is not re-measured: it is quoted from the committed
run of 2026-12-01 and confirmed independently by
`tests/Unit/Ui/StorefrontProductTabStripInkTest`, which computes the WCAG ratio from stylique's own
shipped tokens and reproduces **2.64:1** exactly.

*(The fixture's **media** keying was fixed on 2026-12-01 and that half works: the committed tree is
keyed by slug and staged at `uploads/<resolved id>/`, so a clean database seeds both theme stores
with no refusals — measured here, 31 tiles copied, 0 refusals. What is still not reproducible is the
**store set**, which is a different fact and is the one that bites a reader trying to repeat a dated
measurement.)*

> **SUPERSEDED 2026-12-01/02 — THE FIXTURE'S STORE SET IS REPRODUCIBLE AND THE PARAGRAPH ABOVE IS
> KEPT AS THE RECORD OF WHAT WAS BELIEVED.** The cause was never the fixture: with no `.env` present
> `APP_ENV` falls back to `production`, `database/seed-p2dev.php:15` correctly refuses, and
> `php artisan tinker --execute` prints that exception and **exits 0** — so the recipe reported
> success having created neither `damascus-textiles` nor `aleppo-soap`. With `APP_ENV=local` on the
> documented sequence a clean database produces **all five** declared stores, and
> `seed-storefront-fixture.php` now **refuses** an incomplete set instead of printing "skipped" and
> exiting 0. `docs/development/phase-3/evidence/p03-fixture-store-set-2026-12-01/`.

*(So the stylique arm this document quotes rather than re-measures **was** re-measured, on
2026-12-02: one five-store run, **232 page loads, 0 axe nodes**, with a negative control that
reproduces stylique's 4 nodes at 2.64:1 when its repaired declaration is reverted —
`evidence/p03-a03-five-store-axe-2026-12-02/`. The quotation above stays as what this run could
honestly say on its own date.)*

## 5. Pinned so it cannot come back

| | |
|---|---|
| `tests/Unit/Ui/StorefrontProductTabStripInkTest.php` | 7 cases, 34 assertions. Parses each theme's tokens out of its shipped stylesheet, resolves the `var()` chain `.tab-button.active` really declares in each appearance, and runs the WCAG arithmetic — so a palette edit that leaves the pointer intact still fails. Red before the fix on all three themes, reproducing axe's 2.64 / 3.07 / 3.14 from source alone. |
| `tests/Support/bin/mutate-p03-a03-product-tab-strip-ink.py` | **8 mutations, 7 caught, 1 declared survivor** (`mutations.txt`). Each theme is reverted separately, because a repair applied to some of a duplicated set is the failure mode this very defect is an instance of. |
| the declared survivor | dropping `!important`. A source test cannot see source order; `verify-a11y-matrix.cjs` can, and the command is in §4. Recorded rather than papered over. |

## 6. What this row still does NOT close

- **`p3fixt-no-theme`** — the `theme_id = ''` store — now has **4 checkout captures** (§3a's run,
  0 premise failures, `dir` correct in both locales) and still has **no product-detail capture**,
  because it has no catalogue. That is a fixture limit rather than a coverage decision, and it
  cannot be closed without seeding that store a catalogue — which would change a shared fixture
  other dated evidence was taken against.
- **The active tab's 2px `border-color` still carries the raw brand colour.** That is WCAG 1.4.11
  non-text contrast at a 3:1 floor; axe's `color-contrast` rule does not measure it and **nothing
  here has measured it either**. Named so the component is not read as finished.
- **Human visual acceptance** of any of these 16 pictures. That is `P03-A-02`, it is the owner's,
  and no Phase 03 surface has had it.
