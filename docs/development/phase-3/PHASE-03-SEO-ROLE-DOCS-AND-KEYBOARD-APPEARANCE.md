# Phase 03 — product structured data, role-based documentation, and the keyboard measurement's missing appearance

**Date:** 2026-11-30 · **Branch:** `wk/store` · **Requirements:** `P03-MP-01`, `P03-B-06`,
`P03-A-04`, `P03-D-02`, `P03-D-03`, `P03-D-04`

This document records one work package against four Phase 03 requirements. Three of the four were
**already further advanced than the traceability matrix's original wording says** — each of those
rows carries a dated reconciliation note above the original text, and reading only the original
text would have produced duplicate work. What was measured as genuinely missing, and what was
built, is below; what is an owner decision is in §6 and nowhere else.

---

## 0. What was found already built, before anything was written

| Requirement | The matrix's original wording | What is actually on the branch |
|---|---|---|
| `P03-MP-01` | "SEO WAS DROPPED FROM THE PLAN AND NEVER TRACKED… no sitemap route anywhere, no rel=canonical, no hreflang, no application/ld+json" | **Reconciled 2026-11-26.** `StorefrontSeo` emits a route-derived `rel=canonical`, a fail-closed per-route `robots` directive with a CI-blocking route census, and `Organization` JSON-LD; `SitemapController` serves a per-store sitemap at a route declared in `routes/web.php`. Three omissions were recorded deliberately: `Product` structured data, `hreflang`, `robots.txt`. |
| `P03-B-06` | "NOTHING READS IT BACK FOR RENDERING… a merchant drags sections, gets 'Order change successfully.' and the shop renders unchanged" | **Advanced 2026-11-26.** `app/Support/Theme/StorefrontSectionOrder.php` plus a `@push`/`@stack` sequence in all three `main_file.blade.php`. The engineering option this task names is **done**. What remains is owner decision `I18`. |
| `P03-A-04` | "KEYBOARD OPERATION is not measured anywhere" | **Measured.** `StorefrontKeyboardMeasurementTest` captures 3 themes × 2 locales × 5 surfaces with the landed path, the theme and the direction asserted per capture; `tests/Support/bin/check-storefront-keyboard-live.cjs` drives them in real Chromium. `GAP-300`…`GAP-302` are its findings. |
| `P03-D-03` | "the corpus contains zero code blocks" | **Closed by `GAP-106`.** `products/import-from-a-file` carries a fenced CSV block in both locales and `DocumentationRenderer::isolateCode()` isolates every code run's direction. |
| `P03-D-04` | "NOT ESTABLISHED… no author, owner, reviewer or status field" | **Advanced 2026-11-26.** `DocumentationStatus`, a CI-gated status census, an operator editorial screen, and the written process in `PHASE-03-DOCS-EDITORIAL-WORKFLOW.md` §3. What remains is owner decision `I19` (the names). |
| `P03-D-02` | "THERE IS NO TROUBLESHOOTING CATEGORY OR ARTICLE, and there are no role-separated tracks" | **Still true**, re-measured: `grep -rli troubleshoot resources/docs/` returned nothing and the front-matter parser had no audience, role or reader field. This is the content half of this package. |

So this package's new engineering is: the two closable omissions of `P03-MP-01`, the whole of
`P03-D-02`, and the appearance dimension `P03-A-04`'s harness did not have.

---

## 1. `P03-MP-01` — `Product` structured data

### 1.1 The deferral's premise was measurable, and it was wrong

`StorefrontSeo`'s header recorded, in good faith:

> A `Product` block is only useful with `offers`, and a marked-up price that disagrees with the
> displayed one is a commercial misrepresentation rather than a markup bug. The displayed price is
> assembled in `HomeController::product_detail` from `products.price`/`sale_price`, the
> `product_variants` min/max and any live `FlashSale`, and reproducing that arithmetic here would
> create a second source of truth that silently drifts. It needs the price to come from ONE place
> first.

The hazard is real. The premise is not. **Measured:**

- `front_end/hooks/product_price.blade.php` is a **single file**. `find themes resources/views
  -path '*front_end/hooks/product_price.blade.php'` returns one path; no theme overrides it, and
  `Product::getProductPrice()` renders exactly that view.
- Its final figure is `Product::ProductPrice($slug, $id, $variant_id, $base)` — one static method,
  which is where tax, the flash sale and the currency conversion already live.
- The only thing the hook decides for itself is `$base`: a three-rung ladder between
  `sale_price` and `price`.

So the price already comes from one place. What was missing was not a refactor but an **asserted
agreement**, and that is what was built:
`StorefrontProductStructuredDataTest::test_the_marked_up_price_is_the_price_the_shop_displays`
parses the number out of the rendered `.product_final_price` element and compares it to
`offers.price`. If the hook's ladder is ever changed, that test fails instead of the markup
quietly telling a crawler a different price.

**No money path was touched.** Not the hook, not `Product::ProductPrice()`, not a controller. The
whole change is in `StorefrontSeo`, which is read-only over the catalogue.

**The cost, stated rather than left to be discovered.** `ProductPrice()` reads `Tax`, `TaxMethod`,
`TaxOption` and `FlashSale`, so the block adds **one** such call per product page — on a page that
already makes that call for the displayed price and again for each of the twenty related products
the controller loads. It is a read, it is on an indexable page only (a `noindex` product page
returns before the call), and the structured data is not emitted on any other route. Page weight
and query count on the storefront are `P03-E-02` / `GAP-112`, which this package does not touch
and does not claim to have improved.

### 1.2 What the node claims, and what it deliberately does not

| Claimed | Why |
|---|---|
| `name`, `url` | The url is the page's own canonical, so the node cannot point a crawler elsewhere. |
| `description` | `strip_tags`, trimmed, capped at 500 characters. |
| `offers.price`, `priceCurrency`, `availability`, `url` | The price is the displayed one (§1.1). The currency is the store's own `defult_currancy`, defaulted and format-checked to three letters — a hard-coded code would have marked a Syrian store's prices up as dollars. |

| **Not** claimed | Why |
|---|---|
| `offers` on a **variant** product | The hook's `variant_product != 0` arm renders a literal **zero**; the real figure arrives by AJAX when a shopper picks a variant. Marking up that zero, or a `product_variants` min/max range the first paint does not show, is the misrepresentation the deferral was protecting against. The node keeps its name and url. |
| `aggregateRating`, `review` | `products.average_rating` is a column the merchant's own data writes, nothing here can establish that it summarises genuine reviews, and the detail view's rating block is **commented out** — Google's policy requires the rating to be visible on the page. A review snippet is the most abused rich result there is. |
| `sku`, `gtin`, `brand` | No populated identifier column for ordinary products. A wrong identifier is worse than an absent one. |

### 1.3 The second finding: an unpublished product was invited into the index

`HomeController::product_detail()` resolves its product with `where('slug', …)->where('store_id',
…)` and **no `status` predicate**, so an unpublished product keeps a live, publicly reachable
detail page — and `page.product`'s membership of `StorefrontSeo::INDEXABLE_ROUTES` served it
`<meta name="robots" content="index, follow">`. Meanwhile `SitemapController` filters `status = 1`.
**The two surfaces of one feature disagreed:** the sitemap withheld the URL while the page invited
the crawler in. A merchant who unpublishes a product has withdrawn it from their shop; a search
engine that goes on publishing it is the product contradicting them.

`product_type` is withheld on the same argument: every host storefront **listing** filters it to
null and `product_detail` does not, so module-owned kinds are reachable by direct URL only.

**This changes no query.** That read is one of the 26 the open `J36` owner decision covers
(`CUST-003`), and an order already placed must still resolve its product after the merchant
unpublishes it. One meta attribute moves, and the structured data follows it because the node is
only emitted on an indexable page.

### 1.4 The sitemap's last two enumerations

`SitemapController`'s own header had already retracted its stated reason for omitting
`page.article` and `page.custom` as false, and recorded the real position: articles were "a
straightforward addition. Nothing blocks it but the work"; custom pages had been blocked on a live
cross-tenant leak in `customPage()` which is now closed. Both are now enumerated, each with an
explicit `store_id` predicate — `Blog` and `Page` carry no global scope and are absent from
`config/tenancy.php`'s `scoped_models`, exactly like `Product` and `Category` — and custom pages
mirror the handler's own `page_status = 1` so the sitemap cannot advertise a page the handler
refuses.

---

## 2. `P03-D-02` — a troubleshooting category, and role-based how-tos as a structure

### 2.1 The two halves

The plan's `03-D` asks for a centre "with categories, **role-based how-tos**, onboarding,
**troubleshooting** and merchant/employee workflows". Those two were absent.

**Troubleshooting** is content: `resources/docs/{en,ar}/06-troubleshooting/`, four articles and a
category file per locale.

| Article | Audience | Why that role |
|---|---|---|
| `start-here` | `everyone` | Four triage questions. Everybody needs them before they need anything else. |
| `the-shop-does-not-look-right` | `owner` | Every remedy in it — publishing a theme, restoring a version, changing what a product is — is a change only the shop's owner can make. |
| `a-colleague-cannot-reach-a-screen` | `staff` | Written for the person who hit the wall, not the person who can move it; it ends by naming exactly what to ask the owner for. |
| `an-import-or-export-failed` | `owner` | Importing changes prices and stock for many products at once. |

**Role-based** is structure, not voice: a new optional front-matter field `audience`, with the
product's own roles (`owner`, `staff`, `everyone`), rendered as a chip on the article **and in the
category listing**, in the reader's own language.

### 2.2 Why the defaults lean the opposite way to `status`'s

`DocumentationStatus::WHEN_UNRECOGNISED` is `draft`: an unintelligible publication state must
withhold the page, because publishing something unapproved is the expensive mistake.

Audience is a **label and not a gate** — nothing in the application filters a read by it — so the
expensive mistake is reversed: a typo in a field that was never about access must not remove a
working help page from a reader. Both defaults are therefore `everyone`, and the strictness lives
in CI instead: `DocumentationAudienceTest` requires every file that declares the key to declare a
**recognised** value, requires the two locales of one article to **agree**, and requires the
troubleshooting category to carry **more than one role in both locales**. That last assertion is
the one the requirement is really about — four owner articles would satisfy "a troubleshooting
category exists" and would be precisely the state the row complained about.

### 2.3 Two mutations that survived, and what each exposed

Content is harder to falsify than code, so each row of
`tests/Support/bin/mutate-p03-d02-docs-roles.py` takes something this change added **away**. Two
survived the first run, and both were in this package rather than in the product:

1. **`isNamed()` mutated to accept `everyone`** survived, because `labelKeyFor('everyone')` is
   `null` and `__(null)` renders an **empty chip** — a styled, bordered box with nothing in it,
   which an assertion of the form "neither named label appears" cannot see. The case now asserts
   that an `everyone` article draws **no chip at all**.
2. **"Remove the code fence, keep the indentation"** survived, because CommonMark renders a
   four-space **indented** block as `<pre><code>` too, so the direction isolation still applied and
   the mutation had removed nothing. The row now removes the CSV heading line itself. Read the
   renderer, not the source — the same lesson `DocumentationCorpusLinkTest` learned.

### 2.4 Delivery, not existence

`TroubleshootingRoleBadgesRenderTest` drives the real routes in both locales and asserts the
document direction per case, because an Arabic case that silently rendered LTR would report the
LTR answer twice. It asserts, among other things, that **the documentation index carries a real
anchor to `/platform/docs/troubleshooting`** — the brief's rule that a screen reachable only by
typing its URI is not delivered, which this project has shipped as "delivered" twice.

It also re-proves `P03-D-03`'s clause on the new article rather than assuming it from the one
`GAP-106` added: the CSV heading line is almost entirely neutral characters, so inside an Arabic
page the bidirectional algorithm is free to lay its segments out right-to-left and a reader who
copied the reordered line would get something that does not parse. Both the `<pre>` and its
`<code>` must carry `dir="ltr"`, asserted on the served document.

---

## 3. `P03-A-04` — the appearance the keyboard measurement did not have

### 3.1 The gap in the instrument

`check-storefront-keyboard-live.cjs` measured **one appearance**, and nothing said so.
`front_end/partials/appearance.blade.php` writes `data-ss-theme="auto"` when a shopper has chosen
nothing, `auto` means "follow `prefers-color-scheme`", and Playwright's default context is
**light**. So `GAP-300`'s "32 of 534 focus stops below WCAG 1.4.11's 3:1" is a **light-mode**
figure.

That matters because of `GAP-300`'s own reusable finding: the focus layer's recorded "4.44:1 /
8.27:1" was true **against the page background only** — one surface — and that is how 32 failures
sat behind a documented pass. Measuring one of two appearances and reporting the number without
the word "light" is the same mistake one level up.

### 3.2 What the dark row sets, and why both knobs

- `colorScheme: 'dark'` on the browser context — the real `prefers-color-scheme` signal, which is
  what the design system's `auto` arm **and Tailwind's own media-based `dark:` utilities** respond
  to. The runtime JIT injects those utilities, so a context left light would keep painting the
  light ones.
- `data-ss-theme="dark"` on the root after load — the **explicit** arm, the one a shopper who used
  the appearance toggle gets. `storefront-appearance.css` and `store-syria-ds.css` each declare the
  two arms separately, so setting both measures the state a dark-OS shopper who also chose dark is
  in and leaves no arm unexercised across the two rows.

### 3.3 The premise, because a dark run that renders light reads as "dark is clean"

The harness now records the **composited body background** per capture per appearance and reports a
structural FAILURE for any capture whose two rows are equal. That is the `GAP-272` shape — "dark
passes throughout" — caught by the instrument rather than by a reader.

### 3.4 The measurement — and dark is WORSE, on the theme that ships as active

```
node tests/Support/bin/check-storefront-keyboard-live.cjs
1798 checks on 60 pages (2 appearances x 30 captures).
0 premise/structural failure(s), of which 0 are captures that did not re-theme.
180 off-origin request(s) aborted.
FINDINGS  no-indicator=0  weak-indicator=83  offscreen-focus=0  nameless=0
          order-inversions=52  click-only=0  unreached=4
```

**Per appearance**, which is the split that did not exist before:

| appearance | pages | focus stops | no-indicator | **weak indicator (<3:1)** | offscreen | nameless | order inversions | click-only | unreached | worst ring |
|---|---|---|---|---|---|---|---|---|---|---|
| light | 30 | 646 | 0 | **33** | 0 | 0 | 26 | 0 | 2 | 1.00:1 |
| dark | 30 | 646 | 0 | **50** | 0 | 0 | 26 | 0 | 2 | 1.13:1 |

**Per theme**, because the totals hide a reversal:

| theme | weak, light | weak, dark | worst ring, light | worst ring, dark |
|---|---|---|---|---|
| **stylique** (the theme `config/theme.php` ships as active) | **2** | **28** | 2.64:1 ar / 2.84:1 en (home only) | 1.13:1 |
| greentic | 3 | 2 | 1.03:1 (home) | 2.47:1 |
| techzonix | 28 | 20 | 1.00:1 | 2.42:1 |
| total | 33 | 50 | 1.00:1 | 1.13:1 |

**The finding.** stylique is all but clean in light — two stops on the home page's coral arrow,
nothing on cart, collections, login or product-list — and **fails on all five surfaces in dark**
(cart 2, collections 2, home 4, login 3, product-list 3, per language). greentic goes slightly the
other way (3 → 2) and techzonix improves (28 → 20). So "dark" is not uniformly better or worse: it
is worse **overall** and much worse on the **default** theme, which is what a single combined
figure would have hidden, and it is the direction nobody would have guessed from `GAP-095`'s
recorded "the ring token measures 4.44:1 light / **8.27:1 dark**" — that figure is the ring against
the page background, and §3.1 is why a per-surface reading disagrees with it.

**What is unchanged by appearance, which is itself a result.** `no-indicator`, `nameless`,
`offscreen-focus` and `click-only` are **0 in both** appearances, so the engineering half of
`GAP-095` holds in dark as well as light. Order inversions are **26 in each**, element for element
— so `GAP-301` is a per-theme LAYOUT property and not an appearance one, exactly as it is already
recorded not to be an RTL one.

### 3.5 Uncertainty, stated rather than rounded away

1. **The light figure moved from 32 to 33, and the page moved under it.** `GAP-300` recorded 32 of
   **534** focus stops; this run reads 33 of **646**. The storefront gained 112 focus stops between
   the two runs (other workstreams' controls), so the two figures are not of the same page and the
   one-stop difference is not an instrument change. Neither number is wrong; only the second is
   current.
2. **ONE APPARENT DIRECTION ASYMMETRY, RE-MEASURED AND REFUTED — IT IS RUN VARIANCE.** The run
   above reports weak-indicator **2** for greentic home in Arabic/light and **1** in English/light,
   with every other row identical across the two languages, which reads like an RTL-only defect. A
   narrowed re-run of the same four captures (`SS_SF_ONLY=home-greentic`) reports **1** for
   Arabic/light. So greentic's home page varies by **±1 between runs**, and the asymmetry was a
   flake rather than a finding. **The cause is §3.6's, and §3.6's box now records what it turned out
   to be:** a rotating carousel changes what is focusable while the walk is in progress — measured
   2026-12-01 as Swiper taking its own arrow out of the tab order, not as a re-created node. **greentic home's figures are therefore precise to ±1 and the
   other four surfaces are stable**, which is the bound a reader needs before treating any single
   greentic-home number as a defect count. The weak stop itself is stable and real: the newsletter
   email input, whose ring is drawn on the **green brand bar** — `rgb(79,119,192)` on
   `rgb(57,132,60)` = **1.04:1** light, `rgb(104,203,225)` on the same bar = **2.47:1** dark (the
   same ring reads 7.60:1 against the element, which is `GAP-300`'s surface-specificity in one
   line). **That stop survives the 2026-12-01 instrument correction** and is one of the 8 greentic
   newsletter findings in the final 104, so it is one of the readings this section got right.
3. **`unreached = 2` per appearance is the `GAP-302` residual, and its CATEGORY has changed.** All
   four findings (2 appearances × 2 languages, greentic home only) are now `div "Next slide"` —
   **with a name**. `nameless` is **0** in both appearances, so the half of `GAP-302` that was
   "reachable by keyboard but carrying no accessible name" is **refuted**: Swiper's own a11y module
   does supply `aria-label="Next slide"`, and the earlier reading of 2 nameless controls was the
   harness measuring before that module had run — which is precisely the doubt `GAP-302` recorded
   rather than asserting. What remains is a different question in a different category, and §3.6
   is the measurement that answers it.
4. **Two appearances, not three.** The dark row sets both the media signal and the explicit
   attribute (§3.2), so the state measured is "a dark-OS shopper who also chose dark". A shopper on
   a **light** OS who chooses dark exercises the same `[data-ss-theme="dark"]` rules but not the
   `prefers-color-scheme` arm; `StorefrontDarkModeLayerTest` pins the two arms to declare the same
   values, so that combination is covered by a unit assertion rather than by this run.
5. **One viewport.** 1440×900, as the earlier run. Nothing here speaks for the mobile layouts,
   where the off-canvas menu and the collapsed header change the tab order by construction.

### 3.6 `GAP-302` — its stated next action, carried out

`GAP-302` recorded a residual of 2 "honestly uncertain" findings and named the two possibilities:
*"as likely a dynamic-DOM timing artefact of the harness as a product defect"*, with the next
action *"Re-measure after Swiper's a11y module has run (wait on the `aria-label` rather than on
load), and only then decide whether anything is wrong."* Both halves were measured.

**The naming half is REFUTED.** `nameless` is **0** across all 60 pages in both appearances, and
the element the residual now names is `div "Next slide"` — **with** the label. Swiper's a11y module
does supply it, and the earlier reading of two nameless controls was the harness measuring before
that module had run. That is exactly the doubt `GAP-302` recorded rather than asserting, and it was
the right doubt.

**The autoplay half is REFUTED TOO, by a control run rather than by argument.** A new opt-in knob
stops every Swiper instance's autoplay after load; the same four greentic-home captures were
measured with it off and on:

```
SS_SF_ONLY=home-greentic                            unreached=4   (2 appearances x 2 locales)
SS_SF_ONLY=home-greentic SS_SF_FREEZE_CAROUSEL=1    unreached=4
```

Identical. So the residual is not autoplay-dependent.

**What it most likely IS, and it is an identity question rather than a keyboard one.** The
arithmetic is the same on every greentic home page, in every run and both appearances:
`tabbable = 28`, `stops = 28`, `unreached = 1`, **and exactly one stop lands on an element the
enumeration never stamped**. One stamp missing and one unstamped stop, every time, is what a
**re-created element** looks like: the enumeration writes its stamp attribute, Swiper replaces the
node (its loop mode duplicates slides and its observer re-renders on init and resize, neither of
which autoplay drives), and the walk then reaches the new node — which has no stamp — while the
old stamp is reported as never reached. The element itself passes every test the enumeration
applies: it carries a `tabindex` that is not `-1`, it is rendered, and it is not inside an
`aria-hidden` subtree.

**So `GAP-302`'s category changes and its count does not.** It is no longer "two controls with no
accessible name"; it is "one stamp per greentic home page lost to a re-created node", most
consistent with an instrument identity artefact and **not** reproducible as a missing name. What
would settle it for good is an identity scheme that survives re-creation — a DOM path or a
`WeakMap` keyed on the node rather than an attribute written into it — which is named here rather
than built, because the finding it would resolve is 1 of 646 stops on one surface of one theme and
the other 645 are unaffected. `packages/workdo/` is vendored, so even if it were real the remedy
would be a host-side name on the wrapper.

> **BUILT 2026-12-01, AND IT REFUTED THE PARAGRAPH ABOVE RATHER THAN CONFIRMING IT. `unreached` IS
> NOW 0.** Two things were wrong in it, and the second is the interesting one.
>
> **The remedy it named could not have worked.** A `WeakMap` keyed on the node cannot follow a
> re-created element, because a re-created element is a *different* node — the map would miss it for
> exactly the reason the attribute stamp did. The question that separates the two facts is
> `document.contains(originalNode)`.
>
> **And the node was never re-created.** Measured, all four findings, both appearances:
> `replaced-nodes` **0** — the node is right where it was. What HAS changed by the end of the walk
> is its own state:
>
> ```
> div "Next slide"   tabindex="-1"   class="swiper-button-next swiper-button-disabled"
> ```
>
> Swiper's `updateNavigation()` takes the arrow **out of the tab order** when the slider has no next
> slide, and the enumeration ran before that pass. So Tab was right and the enumeration was early —
> the same shape as the closed language dropdown's `display:none` links and the roving radios, and
> the same remedy: `stampTabbables()` already refuses `tabindex="-1"`, a disabled control, an
> `aria-hidden` or `inert` subtree and anything not rendered, so those **same tests** are now
> applied at the END of the walk as well as before it. It is not a new exclusion; it is the existing
> one, not run early. The reading holds with `SS_SF_FREEZE_CAROUSEL=1` both ways, which is why §3.6's
> autoplay control had correctly found no difference.
>
> `SS_SF_NO_ENDSTATE=1` restores the old behaviour (`unreached 4`) and `SS_SF_TRAP=1` injects a
> visible, tabbable, **self-blurring** link that must still be reported, so the excuse cannot widen
> into swallowing a real trap. Full account:
> [`evidence/p03-a04-instrument-truth-2026-12-01/`](evidence/p03-a04-instrument-truth-2026-12-01/README.md)
> §3.

---

## 4. `P03-B-06` — verified, not re-built

The engineering option this task names ("make the three `main_file.blade.php` templates consume
`ThemeCustomizeOrder`") is **already on the branch** and was verified here rather than rewritten.
What is left is owner decision `I18` (§6) and one engineering question that is **not** engineering's
to answer alone: whether a theme **version** should carry the section ordering.

`ThemePayload` is `array<string, string>` of theme **settings**; ordering lives in
`theme_customize_orders`, keyed on `(store_id, theme_id, page_slug)`. Folding it into the snapshot
changes what "restore an earlier version" **means** to a merchant, which is a product contract and
not a refactor. It is therefore raised in §6 rather than decided.

Worth noting for coherence: the troubleshooting article `the-shop-does-not-look-right` states the
**current** limit truthfully — "it restores the theme's settings, not the order its sections are
arranged in" — so the documentation does not promise the behaviour the product does not have.

---

## 5. Evidence

### 5.1 Suites, with the counts the runs printed

| command | result |
|---|---|
| `php artisan test tests/Feature/Storefront/StorefrontProductStructuredDataTest.php` | **12 passed** (58 assertions) |
| `php artisan test tests/Feature/Storefront/StorefrontSitemapTest.php` | **19 passed** (156 assertions) |
| `php artisan test tests/Feature/Storefront/{StorefrontSeoIndexingTest,StorefrontSeoMetaPerStoreTest,StorefrontSitemapTest}.php tests/Unit/Seo tests/Unit/Ui/StorefrontSeoMetaCallSitesTest.php` | **107 passed** (517 assertions) |
| `php artisan test tests/Feature/Storefront` | **392 passed** (2,304 assertions) |
| `php artisan test tests/Unit/Ui/DocumentationAudienceTest.php` | **57 passed** (167 assertions) |
| `php artisan test tests/Feature/Documentation/TroubleshootingRoleBadgesRenderTest.php` | **12 passed** (60 assertions) |
| `php artisan test tests/Feature/Documentation` | **86 passed** (373 assertions) |
| `php artisan test tests/Unit/Ui/Documentation{CorpusLink,EditorialStatus,ArticleFreshness,ArabicHeadingId,ReleaseLabel,EditorialScreenContract}Test.php tests/Unit/Platform/DocumentationLibraryTest.php` | **262 passed** (1,058 assertions) |
| `php artisan test tests/Unit/Localisation tests/Unit/Security/UnescapedOutputCensusTest.php tests/Feature/Platform/PlatformSiteRoutesTest.php` | **87 passed** (4,917 assertions) |
| `php artisan test tests/Unit/Ui` | **1,721 passed** (13,150 assertions) |
| `php artisan test tests/Unit/Ui/StorefrontSectionOrderPermutationTest.php tests/Feature/Storefront/StorefrontSectionOrderRendersTest.php tests/Feature/Storefront/ThemeCustomizeIsStoreScopedTest.php` | **41 passed** (556 assertions) — `P03-B-06` verified, not re-built |

| `php artisan test tests/Unit/Tenancy tests/Feature/Tenancy` | **519 passed** (2,558 assertions) — two of `/tenant-check`'s three legs |
| `php artisan test tests/Unit/Governance` | **52 passed** (1,044 assertions) |

Zero failures and zero skips in all of them. `.github/known-test-outcomes.json` was not touched and
no ratchet was widened.

**One suite was started and ABANDONED, and that is reported rather than omitted.**
`php artisan test tests/Feature/Security` — the third leg of `/tenant-check` — was running at
roughly 4.6 seconds per test because several other worktrees were running the same suite
concurrently on the same machine, which put the 393-file suite hours away. It was stopped after
**172 passed, 0 failed**. So this package has NOT run that leg to completion, and the integrator's
full Feature run is where it gets covered. Nothing here claims otherwise.

### 5.2 The keyboard run

The figures are §3.4's; the run line is:

```
1798 checks on 60 pages (2 appearances x 30 captures).
0 premise/structural failure(s), of which 0 are captures that did not re-theme.
180 off-origin request(s) aborted.
```

**The positive control was re-run after the harness changed**, because a detector that has stopped
detecting reads as a clean page: `SS_SF_ONLY=home-stylique SS_SF_SELFTEST=1` injects a transparent
ring and a click-only `div` and must NOT read clean — it reports `no-indicator=76`, `click-only=4`.

`APP_DEBUG` was **off** (`StorefrontKeyboardMeasurementTest::setUp()` sets `config(['app.debug' =>
false])`), so nothing in these numbers is `span.phpdebugbar-badge`; 180 off-origin requests were
aborted, so there was no egress and no substituted font changed a measured colour. The runtime
Tailwind JIT's injected-rule count is asserted as a premise per page and read **216–263**, so every
ring colour is read against the cascade a shopper gets.

### 5.3 The chip's contrast, computed rather than browser-measured

The documentation role chip reuses `.ss-ps-tag`, already on five platform pages that M7's
accessibility run measured clean. Its pair is `--ss-fg-muted` on `--ss-surface-sunken`, computed
from the committed tokens:

| appearance | text | background | ratio |
|---|---|---|---|
| light | `#5b5f66` | `#eeeff1` | **5.58:1** |
| dark | `#a7abb2` | `#1f232a` | **6.84:1** |

Both clear 1.4.11's 4.5:1 for text. **Stated as computed, not as measured**, because this run
drove no browser over the platform site: the chip sits inside `.ss-ps-card`, whose own background
is `--ss-surface`, so no parent tints the pair — but a composited reading is still the stronger
instrument and this is not one.

### 5.3 Mutations

| group | rows | caught |
|---|---|---|
| `mutate-p03-mp01-product-ld.py` | 13 | 13 |
| `mutate-p03-d02-docs-roles.py` | 8 | 8 |

Four of those twenty-one reported **SURVIVED** on the first run and each one's cause is recorded in
the script that found it (§2.3 for two of them; the other two are the product cross-tenant case
that passed by insertion order, and the two sitemap cases that asserted on a slug every `<loc>`
carries anyway). None was visible from reading the test.

---

## 6. For the owner — decisions this package deliberately did not take

| id | The question | What was measured, and the recommendation |
|---|---|---|
| **`hreflang` for ar/en** (`P03-MP-01`) | Should the storefront have a per-language URL? | **Not implementable as the storefront stands.** `LanguageController::changeLanquageStore()`'s entire body is a cookie write and a `redirect()->back()`: the language is a **cookie** and one URL serves both languages, so every `hreflang` alternate would point at the page itself and annotate nothing. Giving the storefront a URL-level language dimension is a public-URL-shape change across ~75 routes plus a redirect policy for every existing link. **Recommendation:** decide the shape (`/{storeSlug}/{lang}/…`, or `?lang=`) as a Phase 03 or Phase 04 slice with a redirect policy, or accept that the storefront publishes one URL per page and record `hreflang` as out of scope with that reason. Engineering is small once the shape is chosen; the shape is not engineering's. |
| **`robots.txt` and sitemap discovery** (`P03-MP-01`) | Should `public/robots.txt` change, and should it advertise the per-store sitemaps? | `public/robots.txt` is the vendored allow-all and sits at the **host root**, shared by every tenant's storefront and by the platform's own website. A `Sitemap:` line cannot enumerate every store, so the per-store sitemaps are discoverable by Search Console submission only. **Recommendation:** make `robots.txt` a route that serves one operator-authored policy for the host plus a `Sitemap:` line per **active** store, capped; or leave it and tell merchants to submit their sitemap. Either is a platform-operator decision about what the host claims. |
| **`I18`** (`P03-B-06`) | Align each theme's declared `orders` tokens with its real sections, and does greentic gain the control at all? | Already on the register with exact proposed strings in `PHASE-03-SECTION-ORDERING-STOREFRONT-CONSUMPTION.md` §7. Unchanged by this package: stored rows stay valid either way. |
| **Ordering in a theme version** (`P03-B-05`/`P03-B-06`) | Should restoring an earlier version restore the section ordering too? | Today a version is settings-only, and the new troubleshooting article says so. Folding ordering in changes what a restore means to a merchant. **Recommendation:** decide after `I18`, because what is orderable changes what there is to snapshot. |
| **`I19`** (`P03-D-04`, `P03-D-05`) | Who owns documentation content, who reviews the Arabic, and does the product have releases to name? | Unchanged. The process, the states and the plumbing all ship; only the names are missing. The four new troubleshooting articles are written in the same voice as the corpus and would be the first content a named Arabic reviewer should see. |
| **`GAP-300`** (`P03-A-04`) | The storefront focus ring is one fixed colour on a storefront with brand-coloured bars. | On the register as an owner visual-design decision. This package re-measures it **per appearance** (§3) so the decision is taken against both, rather than against the light figure alone. |
| **`GAP-301`** (`P03-A-04`) | Per-theme footer tab-order inversions: should the DOM follow the visual order, or the visual order the DOM? | On the register. Unchanged here; the figure is re-measured per appearance. |

Nothing in this package writes legal or contact copy, and none of `P03-C-01`, `P03-C-02`,
`P03-C-03`, `P03-C-05`, `P03-A-02`, `P03-D-07`, `P03-E-02` or `P03-M0-01` was touched.

---

## 7. The row edits this package does NOT make, and why

`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` and `MASTER-PLAN-GAP-REGISTER.md` are cross-checked
against each other (`GapRegisterAndTraceabilityAgreeTest`) and their **per-phase totals are
ratcheted into CLAUDE.md §4** (`MasterPlanTraceabilityCountsTest::
test_the_instruction_file_quotes_the_per_phase_figures`). A status change made here in parallel
with seven other workstreams would collide in all three files at once and leave the ratchet
pointing at a figure nobody re-derived.

So the edits are **proposed** here and left to whoever reconciles the branch, who can make them
once and re-derive the totals in the same change:

| document | row | proposed edit |
|---|---|---|
| traceability | `P03-MP-01` | Keep `PARTIALLY IMPLEMENTED`. Add to the reconciliation note: `Product` structured data **built** (and no longer an omission), an unpublished/module-typed product page now **withheld from the index**, and the sitemap now enumerating `page.article` and `page.custom`. The two remaining obligations are the owner items in §6 (`hreflang`, `robots.txt`) plus performance (`GAP-112`) and images (`GAP-274`), which are tracked elsewhere. |
| traceability | `P03-D-02` | `PARTIALLY IMPLEMENTED` → **`VERIFIED COMPLETE`**, with the evidence in §2. Both named absences are closed: a troubleshooting category in both locales, and role-based how-tos as a structure with a CI census that requires more than one role in the category. |
| traceability | `P03-D-03` | `PARTIALLY IMPLEMENTED`: the code-sample clause is closed twice over (`GAP-106`, and again on the new article, asserted on the served DOM in both locales). What keeps the row partial is unchanged — the native Arabic typography review, which is an owner item. |
| traceability | `P03-A-04` | Keep `PARTIALLY IMPLEMENTED`; replace "KEYBOARD OPERATION is not measured anywhere" in the actual-behaviour text, which is stale — it is measured over 60 pages in two appearances. What keeps it partial is `GAP-300`/`GAP-301` (owner) and `GAP-110`'s human review (owner). |
| traceability | `P03-B-06` | Unchanged. The engineering option ships; `I18` is the owner's. Verified here, not re-built: 41 passed (556 assertions). |
| gap register | `GAP-095` | Add the second appearance: the measurement is now 2 × 30 pages, and the "4.44:1 light / 8.27:1 dark" sentence in that row should carry §3.1's correction, because it is the figure `GAP-300` was already partly about. |
| gap register | `GAP-300` | Still **OPEN** and still the owner's. Update the figure: **33 of 646 light, 50 of 646 dark**, per-theme table in §3.4, and the fact that stylique's 2 → 28 is the reason the decision should not be taken on the light number. The matching row in `OWNER-DECISION-PACKAGE.md` **is** updated by this package, because that is the document the owner reads to decide. |
| gap register | `GAP-301` | Still **OPEN** and still the owner's, now with one more fact: 26 inversions in **each** appearance, element for element, so it is a layout property and neither an RTL nor an appearance one. |
| gap register | `GAP-302` | Recategorise per §3.6. Both of its own hypotheses are refuted — the name is present (`nameless=0` over 60 pages) and stopping Swiper's autoplay changes nothing — and what remains is an instrument identity question over 1 of 646 stops, with the remedy named. |
| gap register | new row | The `page.product` indexing finding of §1.3 has no row: an unpublished product's live detail page was served `index, follow` while the sitemap withheld the same URL. Closed here; worth a row so the disagreement between two surfaces of one feature is on the record rather than only in a commit message. |
