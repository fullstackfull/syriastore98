# The view-finder memo: which tests render two themes and measure one

**Date:** 2026-12-06 · **Lane:** A · **Branch:** `claude/p-a-bundles`

> *This document records a census and its dispositions. The ratchet that keeps the result true is
> `Tests\Support\Storefront\ThemeViewFinderMemo`, installed from `Tests\TestCase::setUp()` and read
> in `tearDown()`; the cases that prove it detects anything are
> `tests/Feature/Storefront/ThemeViewFinderMemoGuardTest.php`. Figures here are measured, and the
> command that measured them is given, because nothing asserts a number written in prose.*

## 1. The defect, in one paragraph

`Qirolab\Theme\Theme::set()` → `ThemeViewFinder::setActiveTheme()` → `clearThemes()` +
`registerTheme()` → `Illuminate\View\FileViewFinder::prependLocation()`. `FileViewFinder`
memoises every resolved view name in its own `$views` array, and neither `prependLocation()` nor
`setPaths()` clears that memo. So **the first theme to resolve a view name owns that name for the
rest of the process.** Production never notices: php-fpm builds a container per request and
`laravel/octane` appears zero times in `composer.json`. A PHPUnit test *method* is the opposite —
`Illuminate\Foundation\Testing\TestCase::refreshApplication()` runs once per method, so every
`$this->get()` inside one method shares one finder. **The blast radius is a test method, not a
test file**, which is why a census over files would have been the wrong unit.

It was found by a mutation that should have failed and did not: with greentic's collection slot
removed from greentic's own `main_file.blade.php`, a greentic store's home page still rendered the
slot, because it was rendering **stylique's** `main_file.blade.php`.

## 2. What can be served from the wrong theme

Not only the home page. Measured by listing the three theme view trees:

| View name | greentic | stylique | techzonix |
|---|---|---|---|
| `main_file` | yes | yes | yes |
| `front_end.layouts.app` | yes | yes | yes |
| `front_end.partison.header` | yes | yes | yes |
| `front_end.partison.footer` | yes | yes | yes |
| `components.product-card` | yes | yes | yes |
| `components.product-card-button` | yes | yes | yes |
| `components.search-popup` | yes | yes | yes |
| `components.header-button` | yes | yes | yes |
| `components.blog-card` | yes | yes | yes |
| `front_end.partison.announcement` | yes | — | yes |
| `front_end.common.offer`, `.sale`, `.subscribe` | yes | — | yes |
| `front_end.common.product_slider` | yes | yes | — |
| `front_end.common.menu` | — | yes | yes |
| `front_end.common.service` | — | — | yes |
| `front_end.layouts.app-scaffold`, `front_end.pages.bestseller` | — | yes | — |

Every pair of themes shares the **layout, the header, the footer and the product card**. So a
second storefront render under a different theme does not merely get the wrong home page: it gets
the wrong chrome on every page, and the wrong product card in every listing.

**AND THE PAGE DOES NOT LOOK WRONG.** The layouts build their stylesheet and script URLs from
`$currentTheme`, which `ViewServiceProvider`'s composer sets from the **route's store** — not from
the file that is rendering. A mis-rendered page therefore links
`themes/techzonix/assets/css/main-style.css` while every line of markup around it comes from
greentic's file. This is why the defect survived: the one premise a test would naturally write to
guard against it — *"the theme's own stylesheet path must be in the document"* — cannot detect it.
`StorefrontKeyboardMeasurementTest`'s docblock premise 2 said exactly that, in those words.

## 3. The census

### 3.1 Why it is a runtime census and not a grep

A spelling census was tried and rejected before it was run. The narrowing it buys is nothing: of
the 380 candidate test files, **350** mention a theme name, `theme_id`, `Theme::`, `themes/` or use
a support file that does — because the shared fixture helper `SecurityTestCase::makeStore()` itself
writes `'theme_id' => 'stylique'`. A dangerous-spellings list would also have missed the shape the
coordinator named: a test that switches themes through a fixture rather than a call.

So the population is enumerated the safe-set way and then **measured**. A wildcard view composer
installed from `Tests\TestCase::setUp()` records, for every theme-overridable view a test renders,
the file it resolved to and the theme active at that moment. A test is:

* **in the population** if it resolved any view from a theme tree at all;
* **SUSPECT** if it resolved views for more than one theme in one method;
* **CLEAN** if it rendered one theme, or flushed the memo between renders;
* **WEAKENED** only if a resolution really came from the wrong theme *and* the method's assertions
  depend on the theme — the second half decided by reading the method.

### 3.2 The population

Candidates: every file under `tests/` whose name ends `Test.php` that either makes a request and
mentions a slug (`->slug`, `$slug`, `storeSlug`, `store_slug`) or names a storefront view
(`front_end`, `main_file`) or calls `Theme::set` — **380 files**. Each was run on its own, in one
process, with the recorder in ledger mode:

```
SS_THEME_MEMO_LEDGER=<file> vendor/bin/phpunit <one test file>
```

### 3.3 Is the population complete?

The candidate rule is a static over-approximation, so it was checked from the other side: every
test file **outside** the 380 that makes a request to a hard-coded path of two or more segments was
enumerated (**128 files**), and then filtered to paths shaped like a storefront page
(`<something>/home`, `/product-list`, `/product/…`, `/cart`, `/checkout`, `/collections`, `/login`,
`/shop`, `/blog`, `/wishlist`, `/search`, `/category/…`, `/order-detail`, `/thank…`). **Exactly one
file matched, and its path is `/platform/contact`** — the platform site, whose first segment is a
reserved slug and not a store. So no storefront-rendering test file lies outside the population.

## 4. A known hazard with an unexamined second half

This leak is not new to the repository. `CustomerJourneyTest::onTheAdminSurface()`,
`MerchantJourneyTest` and `JourneyCrossTenantSweepTest` each call
`$this->app['view']->getFinder()->flush()`, and the first carries a long docblock recording
`GAP-265`: `themes/stylique/views/layouts/app.blade.php` once answered to the name the **merchant
panel's** layout uses, so the first admin request after a storefront request resolved the panel's
layout to the theme's file and died on `Undefined variable $store` — `GET /order` answered HTTP 500.
That collision was fixed (the file moved to `front_end/layouts/app-scaffold.blade.php`) and is
ratcheted by `tests/Unit/Ui/ThemeViewsStayInTheStorefrontNamespaceTest`. The docblock then says, in
as many words, that **the leak itself is untouched** and that *"a theme's `front_end.*` and
`components.*` files still bleed into the next request in the same process."*

So the storefront → **admin** direction was found, fixed and ratcheted. The storefront →
**storefront** direction — one theme's chrome served to another theme's page — was written down as
a known property and never examined. That is the shape worth naming: a hazard can be documented,
remediated in one direction, and left wide open in the direction nobody drove.

## 5. The half that generalises beyond these files

**A test can be defended by exactly the wrong check, and the defence reads as diligence.**

`StorefrontKeyboardMeasurementTest`'s file docblock listed three premises. Premise 2 was
*"`Theme::set()` → `prependLocation()` means the active theme's own
`front_end/layouts/app.blade.php` wins over the `resources/views` copy, and there are FOUR copies. A
case that believes it is driving techzonix while stylique rendered is measuring the wrong file, so
the theme's own stylesheet path must be in the document."* Every clause before the "so" is correct,
and the conclusion cannot detect the thing it is for: the layouts build their asset URLs from
`$currentTheme`, which `ViewServiceProvider`'s composer sets from the **route's store**, not from
the file that rendered. A page served from greentic's layout still links
`themes/techzonix/assets/css/main-style.css`. The premise passed on all 36 pages of a matrix in
which greentic and techzonix never rendered at all.

The instrument that *can* say it is a string only that theme's layout carries. `LAYOUT_MARKER` in
that file now holds three, each proved unique by re-differencing the three layout sources on every
run, and the fetch goes through a helper that clears the memo first. The old assertion is kept —
an asset URL naming the wrong theme is a real defect — but it is no longer asked to do this job.

## 6. Dispositions

Every disposition below is a reading of what the recorder measured, not of what a file looks like.
`CLEAN` means the method rendered one effective theme or flushed the memo; `SUSPECT` means it
resolved views for more than one theme in one method; `WEAKENED` additionally means its assertions
or its stated claim depend on the theme.

`theme_id ?: config('theme.active')` is the *effective* theme (`stores.theme_id` is NOT NULL, so a
themeless store carries the empty string and renders stylique), which is why a pair of stores whose
`theme_id` is `''` and `'stylique'` is one theme and not two.

### 6.1 The shapes that keep a test clean, worth copying

1. **A data provider, one theme per case.** `ShopperFavouritesBadgeAcrossThemesTest` and
   `StorefrontKeyboardMeasurementTest::test_every_measured_surface_…` both do this. Each provider
   case is its own test method, so each gets its own application, finder and memo. This is the
   pattern to reach for when a feature has to be checked in all three themes.
2. **A theme-specific marker asserted with a count.**
   `StorefrontSectionOrderRendersTest::test_a_saved_ordering_changes_what_a_shopper_sees_on_techzonix`
   asserts `substr_count($html, $marker) === 1` for nine of techzonix's own section containers. A
   foreign layout would fail it loudly rather than quietly, so the test defends itself.
3. **An assertion that is theme-independent by construction, and says so.**
   `CartStaleLineNoticeRendersTest`'s docblock measures that `front_end/pages/cart-list.blade.php`
   exists exactly once in the tree and concludes that one edit covers all three themes. Such a test
   can render two themes and be unaffected.
4. **A source scan.** Every `tests/Unit/Ui/Storefront*` census reads the theme files from disk and
   renders nothing, so the memo cannot reach it.

### 6.2 Outside the suite

Checked rather than assumed, because a capture is the artefact a finding is written from:

* `tests/Support/bin/render-*.php` and `tests/Browser/render-*.php` — every one that mentions a
  storefront theme at all uses **stylique only**; the two that loop over "themes" mean the light and
  dark appearance, not a storefront theme. Clean.
* The browser harnesses (`check-storefront-keyboard-live.cjs`,
  `measure-storefront-text-contrast-live.cjs`, `check-storefront-section-order-live.cjs`) read HTML
  files written by a data-provider case, one theme per file, and PHP's built-in dev server
  re-initialises per request in any case. Clean — including the 104 weak-indicator findings, which
  come from the per-theme capture and are not affected by anything in this document.

