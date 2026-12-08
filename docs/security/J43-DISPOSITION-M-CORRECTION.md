# `J43` disposition `M` is wrong, and it is wrong in the direction that hides a live finding

**For the integrator, to apply when `ws/p8-j48` merges. Written 2026-11-30 from the branch
`ws/p9-xss`, which cannot edit `ws/p8-j48`.**

---

## 1. What `M` says now, and what is wrong with it

The `J43` output-escaping census on `ws/p8-j48` gives 65 raw-print sites the disposition `M`. Its
text, in two places on that branch, ends with a clause that is false:

- `tests/Unit/Security/UnescapedOutputCensusTest::DISPOSITIONS`, the `'M'` entry:
  *"a VENDORED module sink in packages/workdo/, printing typed text. Not editable here; **renders
  only when the module is activated**"*
- `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` §4, the `M` paragraph: *"These are in
  `packages/workdo/` and must not be edited; a host-side override is the only route, and **each
  module renders only when it is activated**."*

Two separate errors are packed into that clause, and the second is the one that matters.

### 1a. "Activated" is not what makes a module's views render

`PackageServiceProvider::loadDynamicAddons()` plucks the module names out of `add_on_managers` with
**no `is_enable` predicate**. CLAUDE.md states the consequence in as many words — *"`loadDynamicAddons()`
plucks modules with no `is_enable` predicate, so 'disabled' is not containment — a disabled row still
registers every route"* — and `App\Support\Modules\ModuleAvailability`, a first-party class on
`main`, exists precisely because of it. So a module whose row says **disabled** still registers its
provider, its routes and its views; what activation controls is *reachability through the merchant
gates* (`ActivatedModule()`), not whether the view exists or renders.

A disposition that says "renders only when the module is activated" therefore overstates the
containment for **all 65** sites, not only the ones below.

### 1b. `LandingPage` does not need a row at all, and 49 of the 65 `M` sites are its

`App\Providers\PackageServiceProvider::register()` carries

```php
$staticAddons = ['LandingPage', 'LynomiaChat'];
$this->loadAddons($staticAddons);
```

and `loadDynamicAddons()` then force-appends `LandingPage` a second time. So this module's provider,
routes and views resolve **with `add_on_managers` completely empty**. That is not an inference: it is
in CLAUDE.md's *Tests and modules* section, it is ratcheted by
`tests/Unit/Modules/StaticAddonsStayFirstPartyTest`, it is the stated reason
`ModuleAvailability::isDisabled()` fails open on a missing row (*"`LandingPage` owns 275 routes,
MORE THAN ANY OTHER MODULE"*), and `tests/Feature/Security/LandingPageWriteRoutesAreOperatorOnlyTest::test_premise_landing_page_resolves_with_the_add_on_managers_table_empty`
now measures it in both directions — this module's provider and routes present with the table empty,
a non-static module's absent.

Counted from the branch's own inventory (`UnescapedOutputCensusTest::INVENTORY`, parsed, not
estimated):

| module | `M` sites |
|---|---|
| **LandingPage** | **49** |
| EMailBox | 4 |
| Helpdesk | 4 |
| Marketing | 3 |
| Campaigns | 2 |
| PDFVouchers | 1 |
| ProductAffiliate | 1 |
| ProductBarCode | 1 |

**49 of 65.** And all 49 are in views an **anonymous visitor** renders:

| view | `M` sites | reached by |
|---|---|---|
| `layouts/landingpage.blade.php` | 8 | `GET /` — `HomeController::Landing()` whenever `display_landing` is `on`, the seeded default |
| `layouts/custompage.blade.php` | 10 | `GET landing-pages/{slug}` — classified `storefront`, public by design |
| `layouts/pricing.blade.php` | 9 | `GET pricing` — `HomeController::Pricing()`, the not-signed-in branch |
| `layouts/marketplace.blade.php` | 8 | `GET add-on`, `GET pricing` — `HomeController::Software()` / `::Pricing()` |
| `marketplace/index.blade.php` | 14 | `GET add-on/details/{slug}` — `HomeController::SoftwareDetails()`; it `@extends` the layout above |

Every one of those host routes (four distinct ones; `GET pricing` renders two of the views) sits in
`routes/web.php`'s `Route::middleware(['web'])` group and is declared with `->middleware('setlocate')`
or nothing at all:
no `auth`, no module gate, no activation check anywhere on the path. So for the largest group of `M`
sites, activation is not merely an overstatement of the containment — **there is no containment at
all, and no activation state that would create one.**


The per-module and per-view counts in this file come from parsing the branch's own inventory;
the authorization census behind `GAP-391` is
`tests/Support/Security/bin/census-landing-page-authorization.php`, which strips comments through
`token_get_all()` — this module `//`-es out three real permission checks, so a census that read
comments would have reported the opposite.

---

## 2. What `M` should say

Replace the clause in both places. Suggested text, which says what is true for all 65 and does not
have to be re-verified per module:

> `M` — a VENDORED module sink in `packages/workdo/`, printing typed text. Not editable here; a
> host-side override (`resources/views/vendor/<namespace>/…`) is the only route. **Containment is
> per site and is NOT "the module is activated": `loadDynamicAddons()` has no `is_enable`
> predicate, so a disabled module still registers its views, and `LandingPage` and `LynomiaChat`
> are in `PackageServiceProvider::register()`'s `$staticAddons` and resolve with `add_on_managers`
> empty. 49 of these 65 sites are `LandingPage`'s and render for an ANONYMOUS visitor on `GET /`,
> `GET pricing`, `GET add-on` and `GET add-on/details/{slug}`.**

And in `J43-OUTPUT-ESCAPING-CENSUS.md` §4, the `M` paragraph's last clause should name the writer
instead of the renderer, because that is where the `LandingPage` 49 are now controlled:

> …a host-side override is the only route. **These sites are not gated by activation (see
> `docs/security/J43-DISPOSITION-M-CORRECTION.md`). For the 49 `LandingPage` sites the control is
> the WRITER, not the renderer: `GAP-391` made every one of that module's 258 unclassified routes
> `operator` in `App\Support\ModuleRouteManifest`, so only the platform operator can put text into
> these rows. That is an authorization control over who may write platform content, NOT an escaping
> control, and the escaping question for these sites stays open with the rest of `M`.**

---

## 3. Why this is worth a file rather than a line in a commit message

A ratcheted census is read as a settled answer. `UnescapedOutputCensusTest` asserts the figures in
both directions, so a reader has every reason to treat its disposition text as measured — and this
disposition contradicts a **first-party class in the same repository** (`ModuleAvailability`, whose
docblock names `LandingPage` and its 275 routes for exactly this reason) and the project's own
instruction file. A wrong disposition in a ratcheted census is worse than no census: it converts "we
have not looked at this" into "we looked, and it is contained."

It is also the specific sentence that would have stopped `GAP-391` being found. `GAP-391` is 258
unclassified routes — every writer in the module, plus the reads that disagreed with them — on the
module that owns 49 of these 65 sinks; anybody triaging `M` by its own text would have concluded
that an unactivated module cannot render them and moved on.

---

## 4. What this file does NOT claim

- It does not say the `M` sites should be escaped. Whether these 65 — or any of the 144 raw prints
  `J43` counts across every disposition — get an output allowlist is `J43`'s own open question and
  the owner's to settle; nothing here pre-empts it.
- It does not say the other 16 `M` sites (EMailBox, Helpdesk, Marketing, Campaigns, PDFVouchers,
  ProductAffiliate, ProductBarCode) are anonymously reachable. They were **not** measured here. What
  is measured is that the REASON given for all 65 is wrong; each of those 16 needs its own
  containment statement, or none.

  **CLOSED 2026-11-30 — `docs/security/J43-DISPOSITION-M-CONTAINMENT.md`.** The sixteen were read
  site by site, with eleven of the statements driven
  (`tests/Feature/Security/VendoredModuleRawPrintContainmentTest`). **Fourteen are contained** —
  four shadowed by the host's own Helpdesk override views, two outgoing mail bodies, two
  within-tenant notes behind a `store-row:` ownership rule, three IMAP bodies with one possible
  reader each, two operator-written landing sections of the same shape as the 49, and one sink with
  no column and no writer. **Two had no containment at all**, both the one-view-printing-raw-what-its-siblings-escape shape
  this census had already found three times: `Marketing`'s `theme2` card page printing
  `stores.industry` as markup on an unauthenticated route, and `ProductBarCode`'s stored barcode
  COLOUR, which the package's own builder writes into a `style` attribute on the storefront cart.
  Both are fixed in that change **without editing `packages/workdo/`** and re-dispositioned `E`, so
  **`M` is 63, not 65**, and the figure the J43 decision turns on is **142, not 144**. One adjacent
  authorization finding is withheld under the owner's publication rule — `P1-SEC-94 §d`.
- It does not change any figure. The counts stay 65 `M` of 378 dispositions; only the sentence that
  explains them changes. (**The figure DID move later, and not because of this file**: the
  containment review above fixed two of the sixteen, so the inventory now reads 63 `M` of 378. The
  sentence here records what THIS document did.)

---

## 5. Applying it

1. Edit the `'M'` entry of `UnescapedOutputCensusTest::DISPOSITIONS` and the `M` paragraph of
   `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` §4 with the text in §2.
2. Nothing else moves: the disposition CODE is unchanged, so every count and every
   `UnescapedOutputCensusTest` assertion stays as it is.
3. Check `§8`'s row for `M` as well — on `ws/p8-j48` it reads *"read, not executed"*, which is
   accurate and needs no change.
