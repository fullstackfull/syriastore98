# `CUST-003` «بحث ذكي» — browsing and searching a catalogue without JavaScript

**Date:** 2026-12-06 · **Branch:** `claude/p-a-bundles` · **Row:** `CUST-003`, bullet 3 of nine in
section `03-B` (family-level id; the label is this project's convention, not the plan's statement)

This document covers the **shopper-facing surface** of a row whose two engineering clauses were
already delivered. It adds no search semantics: «مرادفات» as a curated synonym dictionary and
«فلاتر ديناميكية» remain owner decision `J38`, untouched.

---

## 1. What the row already had, confirmed by reading it

Measured before anything was built, because the row is long and three rows in this push had
understated delivery:

- **Search is hardened.** `GAP-351` closed four doors that offered unpublished products;
  `ViewServiceProvider`'s `$search_products`, `HomeController::search_products()` and
  `ApiController::search()` all carry `status = 1`, as `product_page_filter()` already did.
- **The Arabic orthographic half is built.** `products.name_normalised`,
  `App\Support\Search\ArabicSearchText::fold()`, `ProductNameIndex::applyNameFilter()` with its
  parenthesised group, a `saving` observer and a dry-run-by-default backfill. All three shopper-facing
  name-search doors carry it.
- **What is left on the row's own terms is the owner's:** dynamic filters, a synonym dictionary, and
  Persian/Urdu letter variants (`J38`), plus the `status`-predicate population question (`J36`).

**So the row's remaining engineering was not in the search. It was in the surface.**

---

## 2. What was measured, and is new

Four facts, each verified by driving the product rather than by reading it:

1. **`HomeController::product_page()` passed NO products to its view.** The grid was fetched by the
   page's own `$(document).ready` from `{slug}/product-filter`. With scripting off,
   `{slug}/product-list` rendered an empty `div.product_filter` and the heading
   **"All Products (0)"** over a full catalogue.
2. **The header search form carries no `action` and no `method`** — in all three themes — and the
   script that drives it calls `preventDefault()`. With scripting off, submitting a search reloaded
   the same empty page. `techzonix`'s control is not even a form: a `<div id="desktop-search-form">`
   with a `<button type="submit">` inside it.
3. **There is no search results surface in the product at all**, with or without script. The shipped
   script asks `search-product` for the first match and sends the browser to **that product**, or to
   the **404 page** with `?search=`. A shopper looking for "lamp" either lands on one lamp or on an
   error screen.
4. **The fragment's paginator is `<button onclick="product_page_filter(n)">`**, so page 2 was
   unreachable without script even though the handler honours `?page=`.

This is how the defect survived: every existing test of this requirement drives the **handler** or
the **fragment endpoint**, both of which work. Nothing drove the page a shopper opens.

---

## 3. What was built

| Surface | What it does |
|---|---|
| `HomeController::product_page()` | Renders the first page itself by delegating to `product_page_filter()` — the handler that already owns every predicate (`store_id`, `status = 1`, category, brand, price, sort, the shared Arabic fold, the paginator) — and hands the fragment and the count to the view. Re-querying here would be a second copy of a filter set that has already drifted once (`GAP-351`). |
| `HomeController::product_page_filter()` | Honours a search term through `ProductNameIndex::applyNameFilter()`, the predicate the three shipped doors use. Reads `search_product` (the name the header input already carries) and `search` (the key the shipped script puts in a URL on its no-results path). |
| `HomeController::PRODUCT_GRID_PER_PAGE` | The page size, named because two halves of one surface now read it. A second literal `12` would decide two different things — how many products render, and how many pages the shopper is told there are. |
| `front_end/pages/product-list.blade.php` | Prints the fragment and the server's count; carries its own `method="GET"` search form with a **labelled** field, the term shown back, and a named way out (*"Show the whole catalogue instead of :term"*); a `<noscript>` paginator of plain links built with `fullUrlWithQuery`, so a shopper **with** script never sees two paginators. |
| the three theme headers | `#desktop-search-form` now carries `method="GET"` and an action pointing at the catalogue page. `techzonix`'s `<div>` became a `<form>` with the same classes. The script is unchanged and still calls `preventDefault()`, so the scripted behaviour is exactly what it was. |
| `resources/lang/{en,ar}.json` | Two appended keys. `Previous`, `Next`, `Page` and `Pagination Navigation` already existed in both files. |

**The one script line added** is in the page's own filter function: it reads the term from a hidden
field and puts it in the query string it builds. Without it the **first** request the script makes —
on page load — would replace a result set with the whole catalogue.

### What was deliberately not done

- **The mobile search popup is left alone.** It is opened by script (`#search-toggle` toggles a
  `hidden` container) and its input carries **no `name` at all**, so it could not submit anything
  even as a form; converting a container nobody can open without script would be theatre. Recorded
  rather than done.
- **The fragment's own paginator is untouched.** It is shared with the AJAX path, where the
  `onclick` is correct.
- **No filter was made dynamic** and no synonym dictionary was added. `J38`.

---

## 4. Tests

`tests/Feature/Storefront/ShopperCatalogueSearchWithoutJavascriptTest` — **19 cases**, green.
Browsing, the server's count, the unpublished product, cross-store isolation in both directions, the
term narrowing the grid, both URL keys on the page and on the fragment endpoint, a term that matches
nothing, the stored Arabic fold reached **through this door**, the form's shape and accessible name,
the term shown back and the way out, paging without script (asserting the `<noscript>` element
itself), the term surviving a page change, all three theme headers, the one-copy claim, Arabic/RTL
with a non-Latin-letters assertion so a missing translation cannot pass by equality, the dark-mode
mapped-utility set read **out of the layer**, and the one script line.

`tests/Support/bin/mutate-catalogue-search-no-script.py` — **9 mutations, ALL CAUGHT**, kept live by
`tests/Unit/Ci/ShopperFavouritesMutationRosterIsLiveTest`.

**One mutation survived its first filter and was the most useful result in the set.** Removing
`?? $request->get('search')` from `product_page_filter()` changed nothing the page does, because
`product_page()` resolves both keys itself and merges the result in before delegating — so the page
kept working while the **endpoint** quietly stopped honouring half its input. The suite now drives
the fragment endpoint separately (`test_the_fragment_endpoint_honours_both_search_keys`) and the
roster has two mutations where it had one. Two readers of one key need two tests.

Two premises were wrong before they were fixed, both worth carrying:

- **A product name is in every storefront page**, via the header search `<datalist>`. Everything is
  read inside `div.product_filter`.
- **`product_id="` occurs twice per card**, so a substring count of a full page reads 24 where the
  page size is 12. Counted over the card element instead.

### The criteria the row was given

| Criterion | Evidence |
|---|---|
| A complete journey | Open the catalogue → see products and a real count → type a term → submit a plain GET → see a narrowed grid with the term shown back → page through it with the term intact → clear it and get the whole catalogue. Every step is driven. |
| All four themes where a change is layout-level | The header **is** layout-level and there are three theme copies; all three are changed and asserted (`test_all_three_theme_headers_can_submit_a_search_without_script`). The catalogue page and its fragment have **one** copy each, asserted (`test_no_theme_overrides_the_views_this_slice_lives_in`). |
| AR/RTL and EN/LTR | `test_the_arabic_store_renders_the_search_control_in_arabic_and_rtl`, including an assertion that the Arabic label really holds Arabic letters. |
| Light and dark | `test_the_search_control_uses_only_utilities_the_dark_mode_layer_maps`, with the mapped set read out of `public/css/storefront-appearance.css` rather than restated, and scoped to the two blocks this slice added. |
| A no-JavaScript path | The whole slice. |
| Accessible names | The field has a `<label for>`; the paginator is a `<nav aria-label>`; the way out names the term it is leaving. |
| No new pricing, stock or order-writer code | None. The only new query predicate is the shared `applyNameFilter()` call. |

---

## 5. Decisions taken under the Phase 02 working rules

1. **The results surface is the catalogue page, not a new route.** It already owns the filters, the
   count, the paginator and the fragment; a second surface would be a second filter set.
2. **The no-script paginator lives in `<noscript>`** so the scripted UI is byte-identical to today's.
3. **The mobile search popup stays script-only** (§3) and is recorded as a remaining gap rather than
   half-converted.
4. **The search term's URL key is `search_product`**, the name the header input already carries, with
   `search` accepted as well because the shipped script already produces it.

---

## 6. Census consequences

`tests/Unit/Security/UnescapedOutputCensusTest`: the catalogue page now prints the fragment, so
`scannableFiles` 505 → 506, `sites` 2,382 → 2,383, `unsafe` 379 → 380 and `V` 36 → 37 — while
`bladeFiles` **stands still at 1,416**, because no view was added. Disposition **`V`** with a note.
Worth reading beside the favourites slice: one added a view and moved four figures from a different
file; this one added no view and moved four. `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` carries
the same figures and a dated note.

---

## 7. What is still open on this row

- **`J38`** — dynamic filters, a curated synonym dictionary, Persian/Urdu letter variants. Untouched,
  and nothing here should be read as having started them.
- **`J36`** — the `status`-predicate population across the other storefront product reads.
- **The mobile search popup** — script-only, and its input has no `name` (§3).
- **The owner-run migration and backfill** for `products.name_normalised`: still unapplied in
  production, which this slice does not change. The predicate omits the folded limb entirely when
  the column is absent, so nothing degrades meanwhile.
- **Human acceptance** — absent; Phase 03 has no owner-facing acceptance of this clause.
