# `P03-A-03` — product detail and checkout, measured for the first time

**Date:** 2026-12-01 · **Branch:** `wk/store`

The matrix row for `P03-A-03` records that *"product detail and checkout — the two highest-value
shopper surfaces — were never captured, never contrast-checked, never axe-scanned and never
UX-validated in Phase 03."* This directory is the measurement. The analysis is
`../../PHASE-03-BLOCKED-DISPOSITIONS.md` §2.1–§2.2; this file says only how to reproduce it and
what each run's preconditions were.

## Files

| file | what it is |
|---|---|
| `keyboard-7-surfaces-84-pages.txt` | the full keyboard / focus-indicator run: 7 surfaces × 3 themes × 2 locales × 2 appearances |
| `keyboard-control-5-surfaces-product-seeded.txt` | the **control**: the original 5 surfaces with the product fixture seeded, which is what separates "the two new surfaces" from "the fixture now has a catalogue" |
| `axe-BEFORE-the-fixes-by-route.txt` | axe over 96 loads with the per-route tally — **104 nodes** |
| `axe-BEFORE-the-fixes-detail.txt` | the same run with `--detail`, so each violating node's markup and measured contrast ratio is on the record |
| `axe-AFTER-the-fixes.txt` | the same command after the second slice — **8 nodes**, all of them stylique's brand colour |

## Reproducing the keyboard run

Needs `php` and Playwright; serves the captures itself, so no dev server.

```
node tests/Support/bin/check-storefront-keyboard-live.cjs
```

It regenerates its own captures by running `StorefrontKeyboardMeasurementTest` with
`SS_STOREFRONT_HTML_DIR` set, so the captures cannot drift from the test that asserts their
premises. **That test is where the two new surfaces were added** — `SURFACES` now carries a `path`
as well as a filename label, because `page.product` is `{storeSlug}/product/{product_slug}` and a
`/` cannot go in a filename.

The control run is the same command with the two new rows removed from `SURFACES`. It is **not** the
committed `keyboard-appearance-2026-11-30` baseline: that one was measured against stores with **no
products at all**, and the difference between the two is the point of keeping both.

Two knobs, both off for the figures here:

- `SS_SF_ONLY=<substring>` narrows to captures whose filename matches, and the run prints that it
  did. Used to attribute each new surface separately.
- `SS_SF_FREEZE_CAROUSEL=1` stops Swiper autoplay. **Off** for the published figure, because the
  measurement must be of the page as a shopper gets it. With it on, exactly one number moves
  (order-inversions 79 → 80), which is how the artefact's size was bounded.

## Reproducing the axe run — and its four preconditions

```
# 1. a dev database. `migrate:fresh --seed` WORKS AGAIN AS OF 2026-12-01 -- it used to fail on
#    SQLite at DatabaseSeeder (`stores.theme_id` is NOT NULL with no default and the seeder
#    inserted a store without it; MySQL's lax mode accepted '' and SQLite refused), plus three
#    MySQL-only `SET FOREIGN_KEY_CHECKS` statements in `Utility`. Both are fixed on dev and
#    `tests/Feature/Setup/CleanDatabaseSeedsTest` pins it, so the two-step workaround this file
#    used to carry is no longer needed.
APP_ENV=local php artisan migrate:fresh --seed --force
APP_ENV=local php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
APP_ENV=local php docs/development/phase-3/tools/seed-storefront-fixture.php
#   ^^^^^^^^^^^^^^ NOT OPTIONAL, and its absence is why this recipe used to produce only three of
#   the five declared stores while all three commands exited 0. There is no `.env`, so APP_ENV
#   defaults to `production`; `seed-p2dev.php:15` refuses outside local/testing and it is the only
#   creator of `damascus-textiles` and `aleppo-soap`; and `tinker --execute` prints the exception
#   and exits 0. Measured 2026-12-01. The fixture tool now refuses an incomplete set and says so.

# 2. the dev symlinks, or every theme stylesheet 404s (`artisan serve` serves public/ only)
ln -s ../themes public/themes ; ln -s ../uploads public/uploads    # both gitignored

# 3. a server on a port NO OTHER WORKTREE is using, with APP_KEY set (there is no .env)
php artisan serve --host=127.0.0.1 --port=<yours>

# 4. axe-core, which is not a committed dependency
npm install --no-save axe-core@4.10.2

SS_AXE_PATH=<...>/axe-core/axe.min.js SS_P3_PORT=<yours> \
  SS_P3_STORES="damascus-textiles,aleppo-soap" \
  node docs/development/phase-3/tools/verify-a11y-matrix.cjs --detail
```

**`SS_P3_STORES` IS THE ONE LINE ABOVE THAT WILL NOT REPRODUCE, AND IT IS KEPT VERBATIM ON PURPOSE.**
It is what this run used. `damascus-textiles` and `aleppo-soap` come from `seed-p2dev.php`; a clean
database gives `my-store`, `stylique`, `p3fixt-no-theme`, `p3fixt-homs-tech` and
`p3fixt-latakia-green` instead, so a reader reproducing this names those. See residual 1 — the
fixture is reproducible as of 2026-12-01 and this capture set is still a dated record of the stores
that existed when it was taken.

All four environment variables are **new on this branch**, and each replaced something that made the
harness unrunnable outside one particular checkout:

- `SS_P3_PORT` / `SS_SF_BASE` — the base URL was hard-coded to `127.0.0.1:8899`. Parallel worktrees
  share a host, and a lane measured 8899 and got **another worktree's dev server**, so every figure
  it produced described a different checkout. Both harnesses now print the base they used.
- `SS_AXE_PATH` — axe's path was an absolute path into `/home/user/syriastore98`, so a worktree
  aborted with exit 2 even when axe was installed on the box.
- `SS_P3_STORES` — see below. A narrowed run says so in its first line.

## The premises this run checked before trusting a number, and why each one

| premise | how it was checked | what it prevents |
|---|---|---|
| the page is the page | HTTP 200, never a 3xx, plus a marker only that surface carries | a followed redirect is also a page; four committed evidence images elsewhere in this project are photographs of the dashboard |
| the document root is right | `curl -I` on `themes/stylique/assets/css/main-style.css` → **`200` and `text/css`** | with the wrong root every stylesheet returns 200 as `text/html`, parses to **zero rules**, and a completely unstyled page reports "0 contrast failures" |
| the appearance applied | `data-ss-theme` read back per load; 0 mismatches over 96 loads | a dark sweep that silently rendered light reports the light answer twice and reads as "dark is clean" |
| the direction applied | `dir` on `<html>` per load | an Arabic capture that rendered LTR is an LTR reading under another name |
| `APP_DEBUG` is off | set to `false` on the server and in the capture test | with it on a harness measures `span.phpdebugbar-badge` at 3.89:1 and the badge count varies by surface, so subtracting a constant is wrong on the next one |
| Tailwind really injected | asserted per capture | every storefront layout loads the runtime JIT CDN and injects 270–294 rules inline; a colour measured without it is measured against a cascade no shopper sees |

## The two residuals, stated here as well as in the dispositions

1. **The axe sweep covers 2 of the 5 fixture stores — and the FIXTURE half of this is FIXED as of
   2026-12-01, while the EVIDENCE half stands as dated.** Two separate statements, kept apart
   because only one of them changed.

   **What was wrong.** `seed-storefront-fixture.php` refused to seed a store whose images were not
   already at `uploads/<store_id>/p3fixt`, and the committed folders were ids **2, 5 and 6** — the
   ids an earlier run happened to assign. So the fixture was not reproducible from a clean database.

   **What was measured on 2026-12-01, driving it rather than reading it.** A clean `migrate` +
   `db:seed` issues stores **1 `my-store`** and **2 `stylique`**; the fixture then creates **3, 4,
   5**; and the seeder refused with its own message, *"store `p3fixt-homs-tech` (id 4) needs its
   images at `uploads/4/p3fixt`"*. **`aleppo-soap` does not exist on a clean database at all** — it
   comes from `seed-p2dev.php`, so one of the two stores this sweep covered is a dev-fixture
   artefact rather than something a fresh environment produces.

   **The fix, and why it is not a policy change.** The id keying was forced by `StoredPathPolicy`
   (P1-SEC-28): a path **stored on a row** must begin with the owning store's numeric folder, and
   the fixture's first draft was correctly refused for using a slug there. But the **committed
   source** is a different question. It is now keyed by slug — `fixtures/media/by-slug/<store
   slug>/p3fixt/` — and `stageFixtureMedia()` copies it to `uploads/<the id that store has in THIS
   database>/p3fixt/`, so the stored path is unchanged and the policy is satisfied exactly as
   before. Nothing is added or removed under tracked `uploads/`, so owner Decision 11 and
   `RootUploadsSetIsFrozenTest` are untouched. `.gitignore`'s rule moved from three specific ids to
   `/uploads/*/p3fixt/` for the same reason — seeding a clean environment had left `?? uploads/4/`
   untracked and *unignored*, one `git add -A` from being committed back into the served root.
   Driven after the change: **26 tiles copied, 0 refusals, both theme stores seeded 3 categories /
   2 brands / 8 products**, `aleppo-soap` reported and skipped.

   **WHAT IS NOT FIXED, AND IS NOT GOING TO BE: THE CAPTURES IN THIS DIRECTORY NAME STORES A CLEAN
   DATABASE DOES NOT PRODUCE.** `damascus-textiles` and `aleppo-soap` are `seed-p2dev.php`'s, so
   this run **is not reproducible store-for-store** — a reader following the commands above gets
   `p3fixt-homs-tech` and `p3fixt-latakia-green` instead. That is deliberate: this evidence is a
   dated record of a measurement that happened, and regenerating it until the names matched would
   be inventing a measurement rather than reporting one. **Future captures will name the
   clean-database stores, and that is a gain rather than a discrepancy to hide.**

> **SUPERSEDED 2026-12-01/02 — THE FIXTURE'S STORE SET IS REPRODUCIBLE AND THE PARAGRAPH ABOVE IS
> KEPT AS THE RECORD OF WHAT WAS BELIEVED.** The cause was never the fixture: with no `.env` present
> `APP_ENV` falls back to `production`, `database/seed-p2dev.php:15` correctly refuses, and
> `php artisan tinker --execute` prints that exception and **exits 0** — so the recipe reported
> success having created neither `damascus-textiles` nor `aleppo-soap`. With `APP_ENV=local` on the
> documented sequence a clean database produces **all five** declared stores, and
> `seed-storefront-fixture.php` now **refuses** an incomplete set instead of printing "skipped" and
> exiting 0. `docs/development/phase-3/evidence/p03-fixture-store-set-2026-12-01/`.

   **The conclusion is unchanged and now rests on the reason that was always the real one:** these
   captures are not regenerated because rewriting which stores a dated measurement was about would
   be inventing a measurement — which holds whether or not the stores can be recreated. What is no
   longer true is the premise that they *could not* be. A reader following the commands above now
   gets `damascus-textiles` and `aleppo-soap`, so this run **is** reproducible store-for-store.
2. **Checkout's order summary is in no capture and cannot be.**
   `public/assets/js/front-theme.js` replaces `.checkout_page_cart` wholesale from an AJAX response;
   the server-rendered panel is **0 bytes of inner HTML**, measured. The captures cover the checkout
   **form**, not the summary, and a cart line would not change them.

Neither is a pass. Both are written down because an instrument's blind spot that nobody records
becomes a clean bill of health.
