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
php artisan migrate:fresh --seed --force
php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
php docs/development/phase-3/tools/seed-storefront-fixture.php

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

1. **The axe sweep covers 2 of the 5 fixture stores.** `seed-storefront-fixture.php` refuses to seed
   a store whose images are not already at `uploads/<store_id>/p3fixt`. The committed folders are
   ids **2, 5 and 6** — the ids an earlier run happened to assign — and a clean `migrate` +
   `seed-p2dev.php` assigns **2, 3, 4, 5**. So two stores cannot be seeded without writing into
   tracked `uploads/`, which owner Decision 11 protects, and **the fixture is not reproducible from
   a clean database.** That is a finding about the evidence base of every Phase 03 browser figure.
2. **Checkout's order summary is in no capture and cannot be.**
   `public/assets/js/front-theme.js` replaces `.checkout_page_cart` wholesale from an AJAX response;
   the server-rendered panel is **0 bytes of inner HTML**, measured. The captures cover the checkout
   **form**, not the summary, and a cart line would not change them.

Neither is a pass. Both are written down because an instrument's blind spot that nobody records
becomes a clean bill of health.
