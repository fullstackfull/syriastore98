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
   error screen. **CORRECTED IN PLACE 2026-12-06, and the correction is the reason §9 exists: "the
   first match" was this document's reading of the code and it was WRONG in two ways.** The handler
   returns every partial match in no imposed order and the script took `response[0]`, so the product
   was arbitrary rather than first-and-exact; and the 404 branch could not fire for a no-result term
   at all, because the handler answers one with a one-element array whose url is `<slug>/error` —
   the live road was the error page, not the 404 page. Both are measured in §9, which RULING D-26
   closed.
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
- ~~**The scripted search ends on an error screen** rather than on a results surface (§2 item 3).~~
  **CLOSED 2026-12-06 by RULING D-26, §9** — which also removed an arbitrary partial-match jump and
  two defects that made one theme's header search unusable.
- ~~**The mobile search popup** — script-only, and its input has no `name` (§3).~~ **CLOSED 2026-12-06, §8.**
- **The owner-run migration and backfill** for `products.name_normalised`: still unapplied in
  production, which this slice does not change. The predicate omits the folded limb entirely when
  the column is absent, so nothing degrades meanwhile.
- **Human acceptance** — absent; Phase 03 has no owner-facing acceptance of this clause.

---

## 8. The mobile search popup — closed 2026-12-06

This was §7's second-to-last open item and it is now converted, on the same terms as the header.

**What it was, measured.** Four copies of `components/search-popup.blade.php` (the three themes plus
the `resources/views` fallback). The form had **no `method` and no `action`**, and
`#search-input` had **no `name` at all** — so a submit sent nothing and reloaded whatever page the
shopper was on. The term travelled only in the jQuery handler bound to it
(`front_end/jQueryRoute.blade.php`'s `handleSearch`, one copy, included by all four layouts). The
placeholder was a **hardcoded English string**, the one piece of this component an Arabic shopper
reads before typing, and the input had no accessible name at all.

**What it is now.** A real `method="GET"` form pointing at `page.product-list` for the route's own
store, the term carried in `search_product` (the key `HomeController::product_page()` reads first and
the key the desktop header form already uses), a translated placeholder, and an `aria-label`. The
ids are unchanged, so **the scripted behaviour is byte-identical**: `handleSearch` still binds this
form and this input, still calls `preventDefault()`, and still reads the value by id rather than by
name. A case asserts that, because "byte-identical" is a claim and not a hope.

**WHAT THE CONVERSION DOES NOT BUY, AND THIS IS THE PART THAT MATTERS MORE THAN THE CONVERSION.**
The container ships with Tailwind's `hidden` class and each theme's own vanilla `custom.js` removes
it; the toggle is a `<button>` whose click listener does **not** call `preventDefault()`, so turning
it into a link would both navigate and open the popup. **This surface therefore still needs script
to be seen at all, and converting the form does not make it a no-script path.** The narrow-viewport
no-script path is, and remains, the catalogue page's own search field from §3 — a real GET form on a
page any link reaches. What the conversion fixes is the case where the two independent scripts
disagree (the theme's `custom.js` opens the popup while the jQuery handler is absent or errored),
which today leaves a shopper typing into a control that answers by reloading the page empty; and it
gives the form a destination it never had. A case pins the toggle as a button so that this reasoning
cannot be quietly inverted later.

**One decision taken under §2 of the working rules.** The magnifier beside the field is a
`<button type="button">` that **nothing binds** — it has never done anything when clicked — and it
had no accessible name, so it announced itself to a screen-reader user and then did nothing. It is
now `aria-hidden="true" tabindex="-1"`: a decorative icon, out of the tab order and out of the
accessibility tree. Making it submit would have been a behaviour change this slice promised not to
make; leaving it nameless in the tab order was the worse of the two remaining options.

**And one Arabic correction.** `"Search Products"` — the popup heading, used by these four files and
nowhere else (measured) — read `"منتجات البحث"`, which is "products of the search". It is now
`"البحث في المنتجات"`. The new placeholder key is appended to both `en.json` and `ar.json` without
re-sorting.

### THE FIFTH WAY A TEST OVER THIS SURFACE PASSES FOR THE WRONG REASON, found by a surviving mutation

The first version of the popup case was a `foreach` over the three themes **inside one test
method**. It passed, 25 assertions — and it was measuring greentic three times. `Theme::set()` works
by `prependLocation()`, so the view finder's path list **accumulates within a process** and the
first matching location wins: once greentic's directory is in front, a later request for a techzonix
store still resolves greentic's copy of the component. Probed directly, all three stores rendered
the identical single-line input that only greentic's file contains.

**The proof it mattered, and the reason the roster exists:** mutation 11 strips
`name="search_product"` from **techzonix's** copy, and against the loop it **SURVIVED** — the file
it edited was never rendered. Laravel rebuilds the application between test *methods*, so the case
is now a data provider, one theme per test, and **each theme's own copy is fingerprinted** by
something only that file contains (greentic's `search-results` container, stylique's self-closing
input, techzonix's two-line input tag) — because "the component rendered" and "THIS theme's
component rendered" are different claims and the loop could not tell them apart. With the provider,
mutation 11 is CAUGHT.

### Tests and mutations

Five cases in `tests/Feature/Storefront/ShopperCatalogueSearchWithoutJavascriptTest.php`: the
rendered form per theme (data provider, fingerprinted), all four copies by source including the
dormant fallback, the scripted binding, the toggle-and-fallback-path case, and the Arabic one.
`tests/Support/bin/mutate-catalogue-search-no-script.py` grows **9 → 13** and is ALL CAUGHT: the
destination removed (greentic), the name removed (techzonix), the placeholder reverted to hardcoded
English (stylique), and the toggle turned into a link. The roster size is asserted by
`ShopperFavouritesMutationRosterIsLiveTest`.


---

## 9. The SCRIPTED search path — RULING D-26, built 2026-12-06

**The authority.** The owner ruled on the residual this lane reported: *"change the scripted search
path. Send it to the filtered catalogue, not to the 404 page"* — as *"the one-line redirect to
`page.product-list?search_product=<term>`, in the one copy of `handleSearch` that serves both the
header and the popup"*, with two conditions: **keep the first-exact-match jump** if that is what it
does today, reporting rather than widening it if it is not, and **assert the 404 path is gone** for a
no-result term **in both languages** with the no-script path still working, *"so the two halves
cannot diverge again"*.

### 9.1 The jump was NOT a first-exact-match jump. Reported, and narrowed to the ruled shape

`HomeController::search_products()` returns **every** row matching `name LIKE %term%` through the
shared `ProductNameIndex` fold, in no imposed order, and `handleSearch` took **`response[0].url`**.
So a term matching forty products sent the shopper to whichever row the engine returned first — a
partial match, chosen arbitrarily, presented as *the* answer. The condition's own instruction covers
this case (*"say so and I will rule again; do not silently widen it"*): it is reported here and in
the lane's report, and the jump now fires **only** on an exact name match (trimmed,
case-insensitive, scanning the whole list rather than its head). Nothing was widened; a jump the
ruling did not authorise was removed, and every other term is a result **set** and goes to the
catalogue, which is the only surface that can show a set.

### 9.2 The 404 branch was DEAD, and the live no-result road was worse

The branch the ruling names — `theme.404?search=<term>` — could not fire for the case it was written
for. `search_products()` answers a no-match with a **one-element array** whose `url` is
`<slug>/error`, so `response.length > 0` was true and the shopper landed on the **error page**. Both
roads led away from the products; the 404 branch was reachable only on a transport failure.

### 9.3 The sentinel is why the gate needed a flag

That no-match element's `name` is **the term the shopper typed**. So an exact-name comparison
*matches the sentinel* and hands back the error url — the old behaviour wearing the new gate's
clothes. `search_products()` now marks both branches with an **additive** `found` key (nothing
renamed, nothing removed, the datalist still lists `value.name`), and both scripted paths skip
`found === false`. `front-theme.js`'s `search_data()` carried exactly this defect and is fixed with
the same key, as is the `change` handler that reads `searchData` after a blur.

### 9.4 Two further defects measured on this path, both shopper-facing

| What | Measured | Fixed as |
|---|---|---|
| **techzonix's header search did nothing at all** | `handleSearch('#desktop-search-form', '#desktop-search-input')` is bound in every theme; that theme's input carried `id="product"` only, so the selector matched nothing, `.val()` was `undefined` and `.trim()` threw **after** `preventDefault()` | the `id` added (greentic and stylique already had it), and the handler now returns **before** cancelling the submit when its input is absent, so a future theme with the same omission degrades to the working GET form |
| **typing one character navigated away** | `front-theme.js`'s `$(document).on('input', '.search_input', …)` called back and replaced the page on **every keystroke**, to a product or to the error page. `.search_input` exists on techzonix's header alone, so that theme's search could not be typed into | the `input` handler now only refreshes the datalist; navigation stays on the explicit paths (submit, and picking an option) |

Also fixed on the way: the term was concatenated **raw** into the url, so a term holding `&` or `#`
lost everything after it (`encodeURIComponent`); techzonix's placeholder was the only untranslated
one of the three and read in English on an Arabic storefront; and greentic's `#mobile-search` bar —
which **nothing toggles**, measured across every view and asset, so no shopper has ever seen it — is
now marked `aria-hidden`/`tabindex="-1"` with a translated placeholder and a comment saying why it
is left in place rather than removed.

### 9.5 Tests, and the two ways this slice's own tests passed for the wrong reason

Six cases added to `tests/Feature/Storefront/ShopperCatalogueSearchWithoutJavascriptTest.php` (34
cases, 310 assertions, green): the error url absent from the `handleSearch` block **in both
languages**, keyed on the rendered `/<slug>/error` rather than the route name; the exact-match gate
**executed in node** against five payloads (partial-only, exact-not-first, sentinel, case-and-space,
empty) **and** asserted to be what the handler calls; the endpoint's two `found` branches; the
no-script landing for a no-result term in both languages; the scripted destination asserted to be
**the form's own `action`** rather than a literal, so the two halves are pinned to each other; the
three theme headers enumerated as a safe set; and the datalist handler's body read by a brace walk.

`tests/Support/bin/mutate-d26-catalogue-search-redirect.py` — **8 mutations, ALL CAUGHT**. Three
survived the first run, and all three were defects in the instrument rather than in the code:

1. **The call site.** Restoring `response[0]` **survived** every assertion, because the gate was run
   in isolation. A correct function nobody calls is the same defect as a wrong one; the case now
   asserts the handler calls it and contains no `response[0]`.
2. **and 3. The census-reads-comments trap, twice, in the comments this slice wrote about the
   change** — the techzonix header's comment quotes `` `id="desktop-search-input"` `` and the
   `handleSearch` block's comment names `encodeURIComponent`, so both assertions were satisfied by
   prose while the code was mutated. Blade comments are now stripped, and the
   `encodeURIComponent` assertion is scoped to the function that builds the url.

### 9.6 What is still open on this path

- **The typeahead is still unbounded.** `search_products()` has no `limit`; a store with thousands
  of products answers every keystroke-driven request with the whole matching set. A cap is a UX
  decision and is reported, not taken.
- **`.search_product_globaly` is a dead selector** — it exists in no view in any theme. Left alone;
  removing shipped theme-asset bindings is not this slice's call.
- **greentic and stylique never populate their `<datalist>`**, because their header inputs lack the
  `.search_input` class the populating handler binds. Their `list="products"` therefore resolves to
  an empty datalist. Reported; giving two more themes a live typeahead is a feature decision.

---

## 10. The FILTER PANEL — item 11, built 2026-12-06

**Assigned as:** *"accept the `categories[]` array spellings alongside the comma-joined ones the
handler reads today, wrap the panel in a GET form with a submit, keep the server-rendered `checked`
state it already derives from `$category_ids`"*, and *"keep it distinct from `J38` in the record"*.

**IT IS DISTINCT FROM `J38`, and the line is this:** `J38` is *what filtering should MEAN* — dynamic
filters, a curated synonym dictionary, letter variants. Nothing here changes a predicate's meaning.
This is the panel the product already ships, with the fields it already has, made to work for a
shopper whose browser runs no script. No facet was added, none was renamed, and no new query shape
exists.

### 10.1 What was measured first

| | Measured |
|---|---|
| **The panel was not in a form** | Its boxes carry `name="categories[]"` and `name="dietary_preferences[]"` and nothing on the page submitted them. "Apply Filters" was a bare `<button>` whose only behaviour was a click handler that rebuilt a query string and fetched the grid by AJAX. With scripting off the whole sidebar was decoration: every box tickable, nothing applied |
| **The handler read the other spelling** | `product_page_filter()` `explode(',')`d `product_tag` and `product_brand` — the joined strings the script builds. The markup and the handler had **never** agreed, so even a hand-made `?categories[]=3` was ignored |
| **The checked state came from the route alone** | `$category_ids` was filled from a category slug in the path (`collections/{list}`), so the panel would have returned from every submission with every box **clear** beside a narrowed grid — the filters applied and invisible |
| **The sort select had no `name`** | A sort choice existed only inside the script's query string; it could not survive a submission or a reload |
| **The script's own restore step matched nothing** | `$('#tag_' + id)` and `$('#brand_' + id)`, against boxes that are `#category-{id}` and `#diet_{id}`. Those prefixes exist in **no** theme, so re-opening a filtered url never re-ticked a box — a defect on the *scripted* path, found only because this slice had to agree with it |

### 10.2 What was built

- **`HomeController::ssFilterIds()`** — one normaliser, used by both `product_page()` and
  `product_page_filter()`, accepting the array spelling **and** the joined one and **merging**
  them. Merging rather than preferring, because a submission legitimately carries both: the form
  posts the boxes while the script rebuilds the joined string from the same boxes, and preferring
  one silently drops the other for any url holding both. The literal string `'undefined'` is still
  honoured as "absent" — the shipped script really sends it.
- **The panel is a `method="GET"` form** pointing at `page.product-list`, opened after the panel's
  own header so the `×` close button is not swept into it. **One control, two paths:** the Apply
  button became `type="submit"` and its existing click handler now calls `preventDefault()`, so a
  shopper with script gets exactly the AJAX refresh they had and a shopper without script submits
  the same fields to the same handler. There is deliberately **no second `<noscript>` button** to
  drift out of step.
- **The term and the sort travel with it** — a hidden `search_product` (the search control is a
  separate form, so a filter submission would otherwise discard a shopper's search), and the sort
  `<select>`, which cannot move out of the products header, joins by its HTML5 `form` attribute and
  gained the `name` it never had.
- **The checked state is seeded from the request**, through the same normaliser the filter uses, so
  "what is ticked" and "what was filtered" cannot disagree; arriving by a category or brand slug
  behaves exactly as before.
- **The script's restore prefixes now match the markup.**

### 10.3 What is still script-only, and is NOT `J38`

**The price slider.** It has no `name`; the hidden `max_price` beside it is what the script writes.
With no script the form therefore submits the catalogue's own maximum, which narrows nothing —
**today's behaviour exactly, not a regression**. A no-script price control is a UI decision (two
number fields, or a submit beside the slider) and is recorded here rather than taken. Related and
also left: `$selected_max_price` is never passed to this view, so the slider always renders at the
maximum even when a url names a lower one.

### 10.4 Tests and mutations

`tests/Feature/Storefront/ShopperCatalogueFiltersWithoutJavascriptTest.php` — **19 cases, 80
assertions, green.** The form's method, action and fields; every box counted **inside** the form;
the submit-and-cancel pair asserted on both sides; the term and the sort; the array spelling, the
joined spelling and **both at once**; brands; category-and-brand together; rubbish values including
the literal `undefined`; the cross-store case (`Category` and `Product` are both outside
`scoped_models`, so the handler's own `store_id` is the whole isolation); the ticked state after each
spelling **and the complement** — nothing ticked on an unfiltered catalogue, so the positive cases
cannot pass vacuously; the slug route still ticking its own box; and the Arabic storefront, both as
markup under RTL and as a filter that really narrows.

`tests/Support/bin/mutate-item11-catalogue-filter-panel.py` — **12 mutations, ALL CAUGHT**,
including the pre-slice handler shape in both directions, preferring instead of merging, the form
reverted to a `<div>`, the submit type removed, the cancellation removed, and the store predicate
dropped.

**One premise error worth recording, because it is the fourth way a test over this surface passes
or fails for the wrong reason:** the first draft of the slug case drove `/product-list/<slug>`,
which is not a route — `page.product-list` takes the store slug only, and `collections/{list}` is
the door that reaches `product_page()` with a category. An XPath query over a 404 body reads **zero
ticked boxes**, so the case failed with a message about the checked state while measuring a missing
route.
