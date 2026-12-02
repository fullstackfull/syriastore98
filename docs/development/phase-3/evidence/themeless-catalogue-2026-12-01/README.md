# `p3fixt-no-theme` gets a catalogue — the fixture task M2 recorded as next

**2026-12-01.** `PHASE-03-M2-PREMIUM-STOREFRONTS.md` records giving the themeless fixture store a
catalogue as the next fixture task. This is that task, with the before and after measured on the
five-store accessibility matrix rather than argued.

---

## 1. What was wrong, and why it read as a pass

`p3fixt-no-theme` was created in M1 to exercise `theme_id = ''`. It was given a customer, a logo and
per-store copy — and **no products, categories or brands**.

Measured before this change, on the matrix as it now stands (232 loads over 6 routes):

- its **8 combinations** (2 locales × 4 appearance states) × `/home` and `/product-list` =
  **16 of 232 loads rendering an empty grid**, and
- **8 combinations yielded no product link from `/home` at all** — the harness printed every one by
  name — so its product-detail row was **skipped in every one of them**. The sweep covered **5
  routes for this store where it covered 6 for the other four.**

```
  !! 8 combination(s) yielded NO product link from /home, so product detail was NOT scanned
     for them (not a pass, a gap in this run):
     fallback/en/light   fallback/en/dark   fallback/en/auto/os-lt   fallback/en/auto/os-dk
     fallback/ar/light   fallback/ar/dark   fallback/ar/auto/os-lt   fallback/ar/auto/os-dk
```

**THE FAILURE MODE IS THAT IT READS AS A PASS.** Every product card, price, badge, rating, discount
ribbon and out-of-stock state the other four stores exercise was simply absent from a fifth of the
sweep, and an empty grid cannot fail a rule about a product card. So coverage going **down** moves
the finding count **down** with it — the reassuring direction. The harness did print the skipped
combinations, and printed them for a month.

## 2. What was added

A stationery catalogue: **3 categories, 2 brands, 8 products**, every slug prefixed `p3fixt-nt-`.

The prefix is not decoration. The seeder's product lookup is `where('slug', ...)` with **no store
predicate**, because `Product` is absent from `config/tenancy.php`'s `scoped_models` — so a slug
shared with another store's row would make the tool **update that store's row** instead of creating
its own. One zero-stock row is kept, as every other spec does, because an out-of-stock card is a
state the storefront has to render.

13 synthetic tiles, committed under `fixtures/media/by-slug/p3fixt-no-theme/p3fixt/` and staged by
the seeder into `uploads/<resolved id>/p3fixt/`, which is gitignored. `git ls-files uploads/ | wc -l`
is **443**, unchanged.

**`make-fixture-tiles.py` is committed with them.** The first three tile sets had no generator, so
the only way to add a store's catalogue was to produce images by an unrecorded means — the artefact
exists and nobody can re-derive it. It does **not** claim to reproduce the committed three byte for
byte, and says why: measured, `aleppo-soap`'s tiles are noisy (its most common pixel covers 32,400
of 360,000) where the other two are flat (341,042), so at least two different producers made the
committed tree.

## 3. Two corrections to the record, both measured here

**The store id is 3 in a rebuilt fixture, not 4.** The M2 record and several handoff notes call this
store "id 4". A fixture rebuilt by `migrate` + `seed-p2dev.php` + `seed-storefront-fixture.php`
assigns 1 `damascus-textiles`, 2 `aleppo-soap`, **3 `p3fixt-no-theme`**, 4 `p3fixt-homs-tech`,
5 `p3fixt-latakia-green`. **Ids are not stable across rebuilds** — which is exactly why the committed
media tree is slug-keyed and staged at `uploads/<resolved id>/`, and why anything naming this store
should name its slug.

**It does not add a fifth theme.** `config('theme.active')` is `stylique`, so an empty `theme_id`
does **not** reach the `resources/views` fallback — measured on this fixture, the page loads
`themes/stylique/assets/...`. The harness still labels the row `fallback`, which is the label and not
the render. So the claim this change supports is "16 empty-grid loads became 16 populated ones",
which is smaller and different from "a fifth theme is now covered".

## 4. After — measured on the matrix, and one line in it is the whole point

[`axe-4rules-with-catalogue.txt`](axe-4rules-with-catalogue.txt), same instrument, same port, same
`APP_DEBUG=false`:

```
  240 page load(s) over 40 store/locale/appearance combinations
  every combination yielded a product detail route to scan
    asked for 4 rule(s); 0 produced findings, 4 clean
```

**`every combination yielded a product detail route to scan`** is the sentence this task was for.
Before it, the same harness printed eight combinations by name and said *"not a pass, a gap in this
run"*. And the load count moved **232 → 240**: those eight loads are the themeless store's product
detail, which the sweep had been skipping.

**THIS RUN IS NOT A CLEAN FIVE-STATE SWEEP AND MUST NOT BE READ AS ONE.** It also reported:

```
  !! 6 load(s) did not render the appearance or direction asked for. Every number below is
     about the WRONG state and must not be reported as a pass:
     stylique/en/dark/{home,product-list,cart,login,product/…,checkout}: asked for dark, page says auto
```

so the harness exited 1, correctly. One store's explicit-**dark** English combination fell back to
`auto` across all six of its routes — the harness learns the per-store storage key from a first
visit to `/home` and writes the preference into `localStorage`; if that visit does not yield the key
the write is skipped and the page resolves `auto`. Three other lanes were driving Chromium on this
box at the time, and the dev server is single-threaded. **The two sweeps taken immediately before
this one, on the same tree, reported "every load rendered the appearance and text direction it was
asked for"** — so the structural claim (all four rules 0 in every state) rests on
`../landmark-heading-2026-12-01/axe-4rules-after.txt`, which is clean on all 232, and this run
carries the product-route claim and nothing about dark on `damascus-textiles`.

The honest pair is therefore: **the four rules are 0 across a clean 232-load sweep**, and **the
product route is reachable for every combination across a 240-load sweep whose six
`stylique/en/dark` loads were in `auto`.** Neither is quoted as the other.

## 4b. And the populated fixture found a WCAG AA failure — `GAP-620`

[`axe-wcag-with-catalogue.txt`](axe-wcag-with-catalogue.txt) is the first WCAG-tag sweep over the
whole six-route matrix, and it is **CLEAN on its premises**: 240 loads, every combination yielding a
product-detail route, **every load rendering the appearance and direction it was asked for**.

```
    rule (impact)                       rows  nodes  where
    color-contrast (serious)              20     20  stylique/en/light stylique/en/auto/os-lt …
  BY ROUTE -- nodes per rule per page
    color-contrast       /product/{slug}=20
```

**All 20 are on `/product/{slug}` and none on any other route** — which is exactly why M2's headline
claim (*"no axe-detectable WCAG 2.0 or 2.1 A/AA violation on any of the 160 loads"*) is true and does
not cover this: its 160 loads were 4 routes, product detail not among them.

Probed ([`gap-620-product-tab-contrast.md`](gap-620-product-tab-contrast.md),
[`probe-product-tab-contrast.cjs`](probe-product-tab-contrast.cjs)): it is
`button[data-tab="product_description_tab"]`, the active product-detail tab, at **2.64:1 — `#f8796c`
on `#ffffff`, 16px**, against the 4.5:1 floor. **Theme-specific and light-only, measured both ways:**
the three `stylique`-rendering stores each report it, `techzonix` and `greentic` report 0, and under
an OS that says dark all three report 0.

**Neither this catalogue nor the landmark slice caused it.** The colour is the theme's primary on a
tab button, untouched by either change; the fixture only stopped hiding four of the twenty, by making
product detail reachable for the fifth store. The remedy is a **visible** change and therefore the
owner's — filed as `GAP-620` rather than taken here.

See also [`seeder-and-render.md`](seeder-and-render.md) for the seeder output and the per-store
product-link counts.

`/product-list` reads **0 product links for every store**, including the two that were never empty —
that grid is fetched over ajax, so the raw document carries no product anchor on any of the five. It
is not a property of this catalogue. **`/home` is the column that discriminates**, and
`p3fixt-no-theme` now matches its siblings at 8.

## 5. The ratchet

`StorefrontThemeCoverageTest::test_every_store_the_accessibility_matrix_drives_has_a_catalogue`
reads the harness's `STORES` list and the seeders, so a sixth store added to the matrix fails until
it is stocked too.

**It found a fact by failing.** The first draft asked "is this slug in `$CATALOGUES`" and reported a
false finding against `damascus-textiles`, which holds **32 products** — it is store 1, stocked by
`database/seed-p2dev.php`, a different and older seeder. Adding it to an exception list would have
been the wrong repair: it is not an exception, it is a second seeder, so the test asks whether
**some committed seeder** stocks the slug.

`tests/Support/bin/mutate-storefront-landmarks.py` carries the matching mutant
(*"the themeless store loses its catalogue again"*), **CAUGHT**.
