# `CUST-005` «المفضلة» — favourites a shopper can reach without JavaScript

**Date:** 2026-12-06 · **Branch:** `claude/p-a-bundles` · **Row:** `CUST-005`, bullet 5 of nine in
section `03-B` (family-level id; the label is this project's convention, not the plan's statement —
see the row in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`)

This document covers the **favourites** clause only. The *verified reviews* clause stays open on
owner decision `J19` and the *questions* clause was already traced; neither is touched here.

---

## 1. What was measured before anything was built

The instruction was to measure first, and the measurement changed the shape of the work: the data
layer was already there and already hardened, so nothing in this slice re-implements a predicate.

| Asked | Measured |
|---|---|
| Is there a favourites writer, and is it safe? | **Yes.** `WishlistController::product_wishlist()` merges `customer_id` from `auth('customers')` **over** any posted value, compares `customers.store_id` with the route's store, predicates `products.store_id`, has an already-saved branch, writes the activity log and returns the badge count. Nothing here was added to it. |
| Can a shopper save a favourite with scripting off? | **No.** The only control was a bare `<button class="wishbtn-globaly">` on a product **card**, read by one jQuery handler in `public/assets/js/front-theme.js` and posted as JSON. |
| Does the product **detail** page offer one? | **No — none at all.** Zero occurrences of `wish` in `front_end/pages/product-detail.blade.php` or in the three hook stacks it renders. The one page every product has, and the page a shopper reaches from search, a category, a bundle and the complement rail, could not save the product it was about. |
| Does the shopper's own favourites page work with scripting off? | **No.** `front_end/pages/wishlist.blade.php` rendered an **empty** `div.wishlist-table-section` and the table was fetched by a second request. With no script the page showed no products, no empty-state row and no explanation. |
| Is the accessor that decides the saved state correct? | **No — a defect, found here.** See §2. |

So the gap was never the data. It was that **every shopper ACTION on this clause required
JavaScript**, plus one display defect.

---

## 2. The defect: a panel login decided whether a product was a favourite

`Product::getInWhishlistAttribute()` read:

```php
$id = !empty(auth('customers')->user()) ? auth('customers')->user()->id : 0;
if (empty($id)) {
    $id = auth()->user() ? auth()->user()->id : 0;   // the DEFAULT (`web`) guard
}
```

`auth()->user()` is the `web` guard, so for a merchant or staff member browsing their own storefront
while signed into the panel the fallback compared a **User** id against `wishlists.customer_id`,
which holds **Customer** ids. Two unrelated sequences in two tables: a merchant whose user id
happens to equal some shopper's customer id saw that stranger's favourites marked on their own
storefront. Display only, never a write — and wrong in a way nobody would think to look for, which
is why `CLAUDE.md` §1 records the guard trap in the terms it does.

The `web` limb is **removed** rather than narrowed, because every other site that touches one of
these rows asks the `customers` guard and nothing else (`product_wishlist()`, `wishlist()` and
`AccountProfileController::delete_wishlist()`), so that limb could never identify a real owner.

A second correction in the same method: the row's `store_id` is now compared with the product's.
`Wishlist` carries no `StoreScope` and is absent from `config/tenancy.php`'s `scoped_models`, so
nothing adds a tenant predicate for any principal. **This is not a cross-tenant read today** — a
`product_id` implies its store — and the test says so in those words; the predicate is there so a
row that disagrees with its product is not honoured.

---

## 3. What was built

Nothing re-implements a rule. Each surface delegates to the handler that already owns it — the same
shape as `ComplementBasketController`, which was endorsed earlier in this push.

| Surface | What it does |
|---|---|
| `App\Http\Controllers\FavouriteController::toggle()` | The no-script door. Forwards to `WishlistController::product_wishlist()` and converts that handler's JSON envelope into a flash and a redirect, flashing **the writer's own sentence** verbatim. Holds no predicate, no query and no `store_id` of its own. |
| `routes/customer.php` | `POST {storeSlug?}/favourite/toggle` → `favourite.toggle`. A POST with a token, deliberately not another state-changing GET beside `delete-wishlist`. |
| `front_end/partials/favourite-toggle.blade.php` | A real form on the product detail page. Signed out, it is a **link to the store's customer login** rather than a control that will refuse (decision, §5). The accessible name **names the product**. |
| `front_end/pages/wishlist.blade.php` + `HomeController::wishlist()` | The favourites table is rendered by the server, through `WishlistController::wishlist()` — the same handler the script fetches it from — so the two are the same markup by construction and the script replaces an identical table. |
| `front_end/common/wish_list.blade.php` | A per-row remove form beside the shipped jQuery button, which is left exactly as it was. Keyed on the **product**, not the row id, so the writer's own predicates decide ownership. |
| `resources/lang/{en,ar}.json` | Three appended keys, product-naming: sign in to save, save, remove. |

The shipped card buttons are **deliberately not converted.** The single jQuery handler at
`public/assets/js/front-theme.js` (`.wishbtn-globaly`) calls no `preventDefault()`, so wrapping those
buttons in a form would submit the page as well as firing the handler on every card of every
storefront grid. The detail page carries the no-script control instead; the cards keep their
behaviour.

---

## 4. Tests, and the two false readings they caught

`tests/Feature/Storefront/ShopperFavouritesWithoutJavascriptTest` — **16 cases, 166 assertions**,
green. Every refusal is keyed on the writer's own sentence (four refusals and a validator all arrive
as a redirect with an `error` flash) and every refusal has a positive control beside it, so a door
that refused everything could not pass.

Two readings were wrong before they were fixed, and both are worth carrying:

1. **A premise keyed on a product NAME proves nothing about a storefront page.** The header search
   `<datalist>` lists every product of the store on **every** page. The cross-store isolation case
   passed in both directions with the server-rendered fragment removed — "store A's product
   present" because the header names it, "store B's absent" because store A's header does not.
   Everything is now read inside the table container (`favouritesTable()`).
2. **`{slug}/product-list` renders no product cards at all.** `HomeController::product_page()`
   passes no products to its view; the grid is fetched from `{slug}/product-filter`. The accessor
   case was driven over the list page, where there are zero `in_wishlist` attributes for any
   principal, so its refusal half passed for a reason unrelated to the fix. It is now driven over
   the fragment endpoint, where the shipped card really renders — merchant `add`×2, shopper
   `remove`×1 + `add`×1, measured.

Both were found by the mutation roster and by a probe, not by reading the test.

### The mutation roster

`tests/Support/bin/mutate-shopper-favourites-no-script.py` — **9 mutations, ALL CAUGHT.** The roster
is kept live by `tests/Unit/Ci/ShopperFavouritesMutationRosterIsLiveTest`, which runs its `--check`
(every anchor exactly once, every filter a real method) and asserts the roster size.

| # | Mutation | Caught by |
|---|---|---|
| 1 | the accessor falls back to the `web` guard again | `test_a_panel_login_does_not_decide_whether_a_product_is_a_favourite` |
| 2 | the accessor stops comparing the row store with the product store | `test_a_favourite_row_naming_another_store_does_not_mark_the_product` |
| 3 | the door reports success whatever the writer answered | `test_a_shopper_of_another_store_is_refused_here` |
| 4 | the signed-out shopper is offered a dead link | `test_a_signed_out_shopper_is_offered_the_login_instead_of_a_dead_control` |
| 5 | the control can only ever add | the journey |
| 6 | the product page carries no favourite control | `test_the_product_page_offers_a_signed_in_shopper_a_real_form_to_save_the_product` |
| 7 | the favourites page prints no fragment | the journey |
| 8 | the handler hands no fragment to the favourites page | `test_the_favourites_page_does_not_show_another_stores_favourites` |
| 9 | the favourites table row can only ever add | the journey |

Mutations 8 and 9 **survived their first filters**, which is how both false readings above were
found: 8 against the datalist premise, 9 against a removal assertion that posted a hand-written
action and never read the page. The journey now submits **the row's own form** — its action, its
fields, its values — which is what a browser with no script does.

Two harness corrections came out of this and are in `tests/Support/bin/mutate.py`:

- the runner is **overridable** (`TEST_COMMAND` / `command=`), because this worktree's symlinked
  per-package `vendor/` farm makes `php artisan test` fatal before PHPUnit starts, and a roster
  written here would otherwise have had to copy the whole loop;
- the summary line is read in **both runners' spellings**. `vendor/bin/phpunit` prints
  `Tests: …` only on failure and `OK (…)` when green, so every real **survivor** was being reported
  as *"the filter matched NO TEST, so this run proves nothing"* — the one direction a mutation
  harness must not get wrong, since a survivor filed as a vacuous run gets re-pointed instead of
  investigated. Measured on the two live survivors above.

### The criteria the row was given

| Criterion | Evidence |
|---|---|
| A complete journey | `test_a_shopper_saves_sees_and_unsaves_a_favourite_with_no_script`: save from the product page → the page offers to undo → the favourites table lists it with its own remove form → **that form is submitted** → the row is gone → the page says "No records found". |
| All four themes where a change is layout-level | **Not layout-level.** `test_no_theme_overrides_the_views_this_feature_lives_in` asserts no theme root holds a copy of the views this feature lives in, so one copy is the whole product. Asserted rather than assumed, because `front_end/layouts/app.blade.php` exists four times. |
| AR/RTL and EN/LTR | `test_the_arabic_store_renders_the_control_in_arabic_and_rtl` — the Arabic store's control, inside a `dir="rtl"` document, with the Arabic strings. |
| Light and dark | `test_the_control_uses_only_utilities_the_dark_mode_layer_maps` — every colour utility in the new markup is in the fixed set `public/css/storefront-appearance.css` re-points, which is the set the measured 18 contrast failures came from being outside of. |
| A no-JavaScript path | The whole slice. Every control is a `<form method="POST">` or an `<a href>`; no new script was added. |
| Accessible names | Every control names its product (`Save :name to your favourites`, `Remove :name from your favourites`, `Sign in to save :name to your favourites`), because "Add to Wishlist" repeated down a page tells a screen-reader user nothing. |
| No new pricing, stock or order-writer code | None. `test_the_door_is_declared_and_delegates_rather_than_writing` asserts the door's source holds no `DB::`, no `Wishlist::`, no `wishlists`, no `Product::`, no `getStore(` and no `auth('customers')` — it delegates or it does nothing. |

---

## 5. Decisions taken under the Phase 02 working rules

1. **A signed-out shopper gets a link to the store's own customer login, not a favourites control.**
   A favourite belongs to a customer and there is no guest favourites store, so with no script a
   control would be a button that looks live and answers HTTP 401. The accessible name says why.
2. **The shipped card buttons keep their script-only behaviour** (the `preventDefault()` reason in
   §3). The product detail page is where the no-script control lives.
3. **The no-script remove form goes to `favourite.toggle`, not to the shipped `delete-wishlist`
   GET**, and is keyed on the product rather than the row id.

---

## 6. Census and ratchet consequences

- `tests/Unit/Security/UnescapedOutputCensusTest`: the favourites page now prints the rendered
  fragment, so **four figures moved** — Blade files 1,415 → 1,416 (one new partial, which holds no
  raw print), files holding a raw print 504 → 505, sites 2,381 → 2,382, needing a disposition
  378 → 379, and `V` 35 → 36. Disposition **`V`** with a note: the markup is
  `front_end/common/wish_list.blade.php` rendered by `WishlistController::wishlist()`, that view's
  own prints are sites in this census and it holds none, and `HomeController::wishlist()`
  substitutes `''` for anything that is not a string. Safe-by-shape and the `Form::`/`Html::`
  figures did **not** move, which is the census's own confirmation that the new form prints nothing
  raw. `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` updated with the same five figures and a dated
  note.
- `HomeController::wishlist()`'s existing `GAP-286` docblock made two claims that this change makes
  false (*"its `.wishlist-table-section` div is empty"*, *"nothing a visitor sees came from it"*).
  They are **corrected in place with the date and the reason**, not edited away, because the
  reasoning they carry is still why that route stays public.

---

## 7. What is still open on this row

Unchanged by this slice, and named so the row is not read as closed:

- **the *verified reviews* clause** — owner decision `J19`;
- **human acceptance** — Phase 03 has no owner-facing acceptance of this clause;
- **`Wishlist` is still unscoped by the framework.** Its handlers carry their own predicates, which
  this slice measured and now tests, but the model is not in `scoped_models` and this slice did not
  change that: adding it is a tenancy-config decision with a blast radius beyond one requirement.

---

## 8. Paging the favourites list — item 12, built 2026-12-06

**Why this row is this lane's own doing.** §3's change moved the favourites table into the
DOCUMENT so the page works with no script. `WishlistController::wishlist()` answered with the whole
list (`->get()`), so what had been a lazily-fetched fragment became the page itself — and
unbounded, that is the weight of every product a shopper has ever hearted, each row carrying an
image, a price, a stock badge, two buttons and a form.

**The shipped client had already asked for a page.** `front-theme.js`'s `get_wishlist()` appends
`?page=1` to this url and nothing in the handler read it. This is the other half of a contract the
asset has held up all along.

### 8.1 What was built

- `WishlistController::FAVOURITES_PER_PAGE = 12`, the same rate as the catalogue grid's
  `HomeController::PRODUCT_GRID_PER_PAGE`, so the two shopper-facing listings of a store's products
  page at one chosen number rather than two accidental ones.
- `->orderByDesc('id')->paginate(...)`. **Still one builder and still one count:** `paginate()`
  counts over the same query, so `total()` is the same number from the same predicates and §3's
  "one query, not two" paragraph holds — that paragraph is amended in place rather than left to be
  read as stale.
- **`count` stays the TOTAL.** `front-theme.js` sets the header badge `.wishlist-count` from it, so
  a page size there would have made the badge disagree with the list beside it — the precise
  inconsistency §3 was written to avoid.
- **Plain links, not inside `<noscript>`.** They are right for both kinds of shopper: without
  script they are the only way to page; with script they are a full re-render of a page the server
  already renders identically. The catalogue's paginator is in a `<noscript>` because that page has
  a scripted paginator to avoid showing twice; this surface never had one.
- **The links are built from `route('wishlist', …)`, not from the current request.** The fragment
  has two doors — the page (GET) and `wish.list` (the POST the script calls) — so
  `fullUrlWithQuery()` would hand a scripted shopper a pager pointing at a JSON endpoint.
- The `@if` tests `instanceof Paginator` because the signed-out branch of the handler hands the
  view a plain `collect()`; that check is load-bearing, and mutation 7 proves it.

### 8.2 Tests and mutations

Nine cases added to `tests/Feature/Storefront/ShopperFavouritesWithoutJavascriptTest.php` (**24
cases, 249 assertions, green**): one page of rows plus a next link and no previous; the second page
holding the rest with a way back **and the two pages read by NAME** — a paginator ignoring `?page=`
would answer page 1 twice and satisfy both sizes; the complement (three favourites, no pager); the
endpoint's total; the signed-out branch; another store's rows padding neither the pages nor the
total; the Arabic pager, its Arabic accessible name and RTL; and the pager asserted **through the
scripted door**, which is the one a request-built url would have got wrong.

`tests/Support/bin/mutate-item12-favourites-pagination.py` — **7 mutations, ALL CAUGHT**: the whole
list restored, the total turned into a page size, the pager suppressed, the links rebuilt from the
request, the ordering dropped, the store predicate dropped, and the paginator check removed.
