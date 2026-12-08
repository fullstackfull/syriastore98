# `P03-A-03` — product detail and checkout, photographed

**Date:** 2026-12-01 · **Branch:** `wk/store` · **16 captures**

On 2026-12-01 the two surfaces `P03-A-03` names were **measured** for the first time — axe, focus
indicators, tab order, contrast — and the coverage matrix generated later the same day made the
remaining gap visible: that work produced **HTML captures and run logs, not pictures**, so the row's
word *"captured"* meant the harness's HTML. These are the pictures.

## What is here

**2 stores × 2 surfaces × 2 locales × 2 appearances = 16 captures**, desktop viewport.

| | |
|---|---|
| stores | `damascus-textiles` (stylique), `aleppo-soap` (stylique-2) |
| surfaces | `/product/{slug}` and `/checkout` |
| product instances | `silk-wall-hanging`, `p3fixt-black-seed` — **discovered** from each store's own home page, not hard-coded |
| locales | `ar` (RTL), `en` (LTR) |
| appearances | `light`, `dark` |
| premise failures | **0 of 16** |

`storefront-matrix-damascus-textiles.json` and `storefront-matrix-aleppo-soap.json` hold the
per-row record: the HTTP status, the `dir`, the resolved appearance, the theme that actually
rendered, the stylesheet count and the byte count.

## The premises each capture had to satisfy

`storefront-matrix.cjs` refuses to call a row evidence unless it passes all of them, which matters
because **three of the four ways a storefront capture lies answer HTTP 200**:

- not the login form when a customer was signed in;
- not the merchant admin;
- not a redirect to a different store — every row records the store the page **actually resolved
  to**, because a storefront route takes its store from the URL;
- not blank;
- and the appearance **read back** (`data-ss-theme`), so a dark run that silently rendered light
  cannot report the light answer twice. The harness records `APPEARANCE DID NOT TAKE` as a premise
  failure rather than a note.

`APP_DEBUG=false` on the server, and the document root was verified before the run by `curl -I` on
`themes/stylique/assets/css/main-style.css` returning **`text/css`** and not `text/html` — with the
wrong root every stylesheet returns 200 as HTML, parses to zero rules, and a completely unstyled
page photographs as a styled one.

## TWO BLIND SPOTS, NAMED SO THE PICTURES ARE NOT READ AS THE WHOLE PAGE

### 1. Checkout's order summary is in none of these captures and cannot be

`public/assets/js/front-theme.js` replaces `.checkout_page_cart` **wholesale** from an AJAX
response, and the server-rendered panel is **0 bytes of inner HTML** — measured. So these eight
checkout pictures show the checkout **form** (20 inputs, 13 buttons, 1 select, 1 textarea) and
**not** the order summary. A cart line would not change them. **A reader looking at a checkout
capture is not looking at the whole page**, and no amount of re-running this harness will change
that; capturing the summary needs a browser that has completed the AJAX round-trip against a
non-empty cart, which is a different instrument.

### 2. These cover 2 of the 5 fixture stores, and the reason is a constraint rather than an oversight

`seed-storefront-fixture.php` refuses to seed a store whose images are not already at
`uploads/<store_id>/p3fixt`. The committed folders are ids **2, 5 and 6** — the ids an *earlier* run
happened to assign — while a clean `migrate` + `seed-p2dev.php` assigns **2, 3, 4, 5**. So two of
the five stores cannot be seeded without writing into tracked `uploads/`, which **owner Decision 11
protects**, and that was not done. **The phase-3 storefront fixture is therefore not reproducible
from a clean database**, which is a finding about the evidence base of every Phase 03 browser figure
and not only these sixteen.

> **SUPERSEDED 2026-12-01/02 — THE FIXTURE'S STORE SET IS REPRODUCIBLE AND THE PARAGRAPH ABOVE IS
> KEPT AS THE RECORD OF WHAT WAS BELIEVED.** The cause was never the fixture: with no `.env` present
> `APP_ENV` falls back to `production`, `database/seed-p2dev.php:15` correctly refuses, and
> `php artisan tinker --execute` prints that exception and **exits 0** — so the recipe reported
> success having created neither `damascus-textiles` nor `aleppo-soap`. With `APP_ENV=local` on the
> documented sequence a clean database produces **all five** declared stores, and
> `seed-storefront-fixture.php` now **refuses** an incomplete set instead of printing "skipped" and
> exiting 0. `docs/development/phase-3/evidence/p03-fixture-store-set-2026-12-01/`.

The **media** half of that paragraph was fixed on 2026-12-01 as well — the committed tree is keyed by
**slug** and staged at `uploads/<the id that store has in THIS database>/`, so no id an earlier run
happened to assign is encoded anywhere, and nothing is written into tracked `uploads/` (owner
Decision 11 untouched; the tracked count is **443**, unchanged). **These sixteen captures still cover
2 of the 5 stores and are not regenerated** — they are a dated record — but that is now a property of
*this* run rather than of the fixture.

The two stores here are the two that seed, and they render **stylique** and **stylique-2** — so
**greentic and techzonix are not represented in this set**. Their product and checkout pages are
still un-photographed. Said plainly rather than left to be inferred from the store names.

## Reproducing it

```
# 1. dev database + fixture (migrate:fresh --seed works again as of 2026-12-01)
APP_ENV=local php artisan migrate:fresh --seed --force
APP_ENV=local php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
APP_ENV=local php docs/development/phase-3/tools/seed-storefront-fixture.php
#   ^^^^^^^^^^^^^^ NOT OPTIONAL, and its absence is why this recipe used to produce only three of
#   the five declared stores while all three commands exited 0. There is no `.env`, so APP_ENV
#   defaults to `production`; `seed-p2dev.php:15` refuses outside local/testing and it is the only
#   creator of `damascus-textiles` and `aleppo-soap`; and `tinker --execute` prints the exception
#   and exits 0. Measured 2026-12-01. The fixture tool now refuses an incomplete set and says so.

# 2. the dev symlinks, or every theme stylesheet 404s (`artisan serve` serves public/ only)
ln -s ../themes public/themes ; ln -s ../uploads public/uploads      # both gitignored

# 3. a server on a port NO OTHER WORKTREE is using, with APP_KEY set (there is no .env)
php artisan serve --host=127.0.0.1 --port=<yours>

# 4. discover each store's product slug from its own home page, then capture
node docs/development/phase-3/tools/storefront-matrix.cjs \
  --base http://127.0.0.1:<yours> --store damascus-textiles \
  --out <this directory> --paths /product/<discovered>,/checkout --viewports desktop
```

**The product slug is discovered, never hard-coded.** A fixture slug written into a command is a
line citation by another name: it goes stale the moment the catalogue changes, and a stale slug
makes `product_detail()` answer **302** — which the harness correctly refuses as a premise failure,
but only after somebody has wasted the run.

**One browser at a time, on a port no other worktree is using.** A lane previously measured port
8899 and got **another worktree's dev server**, so every figure it produced described a different
checkout of this repository.

## How these reach the coverage matrix, and what that proved

`docs/development/phase-3/PHASE-03-COVERAGE-MATRIX.md` is generated by
`tools/build-coverage-matrix.py` from the captures on disk. When this directory appeared the
generator **reported it as undeclared and failed its own test** rather than absorbing it silently or
dropping it — which is the behaviour the declared-convention design exists to produce. It was then
declared in `DIRECTORIES`, and the matrix's §3 now carries `product` and `checkout` rows for both
stores with no hand-editing of the document.

**That also caught a defect in the matrix itself.** Its §1.1 carried a hand-written sentence saying
`product` and `checkout` were *"not among"* the captured surfaces, beside a surface count that
updated itself — so the moment these captures landed the generated document contradicted its own
table. The bullet is now derived. **A generated document must not carry hand-written claims about
its own data**, which is the staleness class this project closed in the traceability matrix on the
same day, reappearing one layer down.
