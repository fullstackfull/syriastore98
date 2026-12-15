# GAP-274 — storefront image delivery: the pipeline half

The recovered Phase 03 plan bullet at `master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md:222`
(family `CUST-001`…`CUST-008`) names five obligations: SEO, indexing, performance, **الصور
(images)** and structured data. The SEO/indexing/structured-data ones are `GAP-117`. The images
obligation is `GAP-274`, and it splits in two:

| half | state |
|---|---|
| **markup** — `loading`, `decoding`, `fetchpriority`, honest `alt` | landed `71559a9ca`, and **extended here**: the census it shipped with could not see 30 of the storefront's image tags (below) |
| **pipeline** — responsive widths, a modern format, delivery | **this document** |

---

## 1. What was measured before anything was built

### 1.1 Where storefront product images are actually written

Four writers, all of which end up in the same place, and **the disk is `theme`, not `local` or
`public`**: `config/filesystems.php` gives the `theme` disk the root `base_path('')`, so a stored
path is relative to the repository root and `uploads/` sits beside `index.php`.

| writer | call | stored path |
|---|---|---|
| panel, cover image | `ProductController::store/update` → `Utility::upload_file($request, 'cover_image', …, 'uploads/<store id>')` | `uploads/<store>/<name>` |
| panel, gallery | `ProductController` → `Utility::keyWiseUpload_file(…, 'uploads/<store id>')`, which prefixes `uploads/` **again** | `uploads/uploads/<store>/<name>` |
| admin API | `Api\DashboardController` → the same two helpers | the same two shapes |
| importer | `Utility::upload_woo_file()` → `SafeRemoteFetch` + `ImportedImage::storedName()` | `uploads/<store>/<name>` |
| CSV import | writes `products.cover_image_path` from a spreadsheet cell, **with no uploader at all** | whatever the cell holds, held to `StoredPathPolicy` |

That last row is why the generation point is a model hook rather than an uploader hook: one writer
never touches an uploader.

### 1.2 What the storefront renders them at

Measured in Chromium against the real storefront — all three themes, both directions, with the
theme's runtime Tailwind JIT loaded (CLAUDE.md §6: a box measured without it is measured against a
cascade no shopper sees). Captured through the real routes, and for the product list through the
real `{slug}/product-filter` JSON that the page's own jQuery puts into `.product_filter`.

| element | 360 | 414 | 768 | 1024 | 1280 | 1536 | 1920 |
|---|---|---|---|---|---|---|---|
| product detail, main image | 294 | 348 | 670 | 446 | 574 | 702 | 702 |
| product detail, thumbnail | 87 | 105 | 155 | 99 | 131 | 163 | 163 |
| product card cover | 328 | 382 | 358 | 355 | 288 | 352 | 352 |

CSS pixels. The columns are **not monotonic** and that is real: the product page becomes two
columns at `lg` (1024), so its main image gets *narrower* than it was at 768, and the card grid goes
to three columns at `xl`. Identical in `ar` and `en` — the RTL storefront is a mirror, not a
different grid — which is why one `sizes` constant serves both.

### 1.3 Nothing already serves a resized copy

Zero `srcset` in any view or theme (the only two hits in the tree are inside
`swiper-bundle.min.js`); no `intervention`, `Image::make`, `imagewebp` or `->resize(` anywhere in
`app/`; no image library in `composer.json`.

### 1.4 What this host's `gd` can do

`imagewebp()` exists and `gd_info()['WebP Support']` is true. **`imageavif()` does not exist**, so
AVIF is out of scope here — a host rebuild, not an engineering decision. `exif` is loaded, which
matters (§3.2).

---

## 2. What was built

### 2.1 `App\Services\ImageVariants` — the generator

Bundled `gd` only. Given a stored original it writes narrower **WebP** copies into
`<the original's directory>/variants/`, named
`<reduced stem>-<8 hex of sha1(stored path)>-<width>w.webp`.

**The ladder is 160, 320, 480, 768, 1280**, derived from §1.2 rather than from a convention: the
real demand is 87–702 CSS px, which on a 2× display is 174–1404 device px. 160 serves the thumbnail
at 1×, 320 the thumbnail at 2× and the narrowest card, 480 every card at 1× and the main image on a
phone, 768 the main image at 1024 and every card at 2×, 1280 the main image at 2×. Each rung is at
most 2× the one below, so the candidate a browser picks is never more than one rung wider than it
needs. Five rungs and not six because the files are a storage cost and 1280 already serves 1404
device px within 10%.

A rung **wider** than the original is never written, so a 600px original gets three variants and a
150px one gets none.

### 2.2 The original is never touched

Not overwritten, not deleted, not renamed, and **no stored path changes** — a merchant's own content
already references it. The storefront's `<img src>` is still the original.

### 2.3 `<picture>` + `<source type="image/webp">`, and why not `srcset` on the `<img>`

`srcset` candidates carry no format negotiation: a browser that cannot decode WebP would still pick
one and show nothing. A `<source type="image/webp">` is skipped by exactly those browsers, so the
`<img>`'s own `src` stays the fallback — the original, in its original format, which is what a
browser gets today. One mechanism delivers both the modern format and the responsive widths, and
only one extra file per rung is stored.

The `<img>` elements are **unchanged**: `loading`, `decoding` and `fetchpriority` from the markup
half still govern the fetch, because inside a `<picture>` the `<img>` is still the element that
loads. An image with no variants emits no `<source>` at all, so the page renders exactly as before.

A `<picture>` wrapper was checked for collateral before it was used: no storefront stylesheet has a
`> img` child selector or a positional pseudo-class on `img`, and the only JS that reaches for the
element (`swiper-bundle`) uses `.find("img")`, a descendant search.

**Eight tags in five files** are delivered this way: the product detail page's two main images and
two thumbnails, and the product card's cover in **all four copies** (`resources/views/components`
plus one per theme). All four, because `FileViewFinder::find()` memoises by view name, so under
php-fpm whichever store a worker serves first fixes which copy every later store in that process
renders.

### 2.4 Generation point: the model, not the mechanism

`App\Observers\ProductImageVariantObserver`, registered in `AppServiceProvider::boot()` on
`Product` and `ProductImage`.

**Rejected: on demand.** A route that resizes on first request needs a public route, a cache, a cap
on the widths a stranger may ask for (or an anonymous visitor makes the server resize a
40-megapixel image at 400 arbitrary widths), and an answer for a cold cache during a traffic spike.
Bigger decision, and it adds an attack surface where this adds none.

**Rejected: inside the uploaders.** `Utility::upload_file()`, `keyWiseUpload_file()`,
`multi_upload_file()` and `upload_woo_file()` carry *every* upload the platform takes — payment
receipts, KYC documents, invoice marks, ticket attachments, PDFs. Four functions, and they are not
the only writers (§1.1).

**Chosen: the two columns a storefront product image is ever stored in.** Every writer goes through
Eloquent to put a value there, so two hooks cover the panel, the admin API, both importers and the
next writer somebody adds. It is also where the value has *already* been held to
`StoredPathPolicy` (which runs on `saving`).

`created` **and** `saved` are both needed, and `wasRecentlyCreated` is not a substitute for either —
measured: after an insert Laravel's `performInsert()` never calls `syncChanges()`, so `wasChanged()`
is false on a new row; and `wasRecentlyCreated` stays true on that *instance* for the rest of its
life, so `wasChanged(…) || wasRecentlyCreated` fires on every later save of the same object. A test
caught exactly that.

### 2.5 Measured effect

On a 1600×1200 synthetic photographic JPEG (gradients plus noise; a real photograph compresses
differently):

| | bytes |
|---|---|
| original JPEG q85 | 477,716 |
| 160w WebP | 1,562 |
| 320w WebP | 5,864 |
| 480w WebP | 20,156 |
| 768w WebP | 64,514 |
| 1280w WebP | 205,862 |
| **all five together** | **297,958 — 62% of the original** |

So an image's stored footprint goes from 1× to about 1.6×. Against that: a product card whose box
measures 288 px used to download the whole original and now downloads the 320w WebP — **477,716 →
5,864 bytes, 99% less** — and a product list shows twelve of them.

Confirmed in Chromium after the change, reading `img.currentSrc`:

* the rendered box widths are **identical** to §1.2 in every theme and both directions, so the
  `<picture>` wrapper changed no layout;
* the browser picks the right rung: a 288 px card box takes `320w`, a 358 px box takes `480w`, a
  670 px main image takes `768w`;
* an unwrapped image (the header logo) still loads its original.

---

## 3. Two ways a naive resize produces a visibly wrong picture

Both are handled, and both are the kind of thing that only shows up on a merchant's real photograph.

### 3.1 Animation

`gd` decodes one frame. Because the `<source>` makes the variant the copy that paints, generating
one for an animated GIF or WebP would silently stop a merchant's animation. An animated source is
skipped and keeps its original only.

### 3.2 EXIF orientation

A browser rotates a JPEG according to its EXIF `Orientation` tag (`image-orientation: from-image`
is the CSS default). `gd` does not read it and `imagewebp()` writes no EXIF, so a phone photo saved
as orientation 6 displays upright from the original and **sideways** from an unrotated variant —
a regression caused by this feature. The tag is read and applied, and when it swaps the axes the
*displayed* width is what the no-upscale rule compares against.

---

## 4. Tenancy and the confinement

A variant path must land inside the same store's folder; a name that traversed out of it would be a
new door into another tenant's files. Nothing is re-derived:

1. `StoredPathPolicy::isSafe()` for the string — the three roots uploads live under, the refusal of
   `..`, `.`, an empty segment, a control byte and a backslash, and the doubled `uploads/` peeled;
2. a store-folder shape check, because `isSafe()` short-circuits on a null store id and so does not
   answer it — `uploads/0/`, `uploads/007/`, `uploads/profile/` and a loose file directly in
   `uploads/` all get no variant;
3. when the owning store is known, the folder must be **that** store's. This is deliberately
   **tighter** than `StoredPathPolicy`, which also admits another store of the same owner: a variant
   is written for a model whose `store_id` is known, so it never needs a sibling's folder, and
   refusing one keeps the derivation free of a database query;
4. `StoredUpload::resolve()` for the filesystem — `realpath()` resolves `..` and symlinks the way
   the operating system does, and refuses anything that is not a regular file inside
   `base_path('uploads')`;
5. the variant directory is built from the **resolved** original's directory, and after `mkdir` its
   own `realpath()` must be exactly that directory plus `/variants`. A `variants` symlink pointing
   elsewhere is refused by the same comparison that admits the real thing, and the final `rename`
   target is built from the verified path rather than from the stored string.

`variants/` is a name no uploader writes: every writer puts the file directly in the directory it
was handed, and `UploadedFile::getClientOriginalName()` is `basename()`'d by Symfony, so a client
cannot introduce a path separator.

**Every URL is percent-encoded per segment and then escaped.** Not habit: `srcset` separates a URL
from its width descriptor by whitespace and candidates by commas, `StoredPathPolicy` deliberately
refuses neither a space nor a quote (real upload names carry them, and refusing them once broke a
product save *after* its file had been written), and `get_file()` answers a bare `url($path)`. An
unencoded directory segment with a space splits one candidate into two — malformed markup with
nothing HTML-special in it, which an escaping assertion alone cannot see.

**A memory budget, because this is the one failure here a `try`/`catch` cannot contain.** Exceeding
`memory_limit` is a fatal error, so a large enough source would take the whole product save down
rather than skipping the picture — and the platform's upload ceiling does not bound the pixel count
(2048 KB by default, and a heavily compressed JPEG of that size can be tens of megapixels). Three
`gd` copies at 4 bytes per pixel are budgeted against the remaining limit.

---

## 5. The markup half's census could not see 30 tags

Found while building this, and fixed here because it is the same row.

`StorefrontImageDeliveryTest`'s roots were `themes/<t>/views/front_end` and
`resources/views/front_end`. The three themes keep their **home page** at
`themes/<t>/views/main_file.blade.php` and their **cards** at `themes/<t>/views/components/`, both
one level *above* `front_end`. So 30 tags were never read, the census's own premise (`>= 40`) was
satisfied by the 45 it could see, and:

* **every product card** — rendered on every listing, every slider and the similar-products row of
  every product page — was invisible. techzonix's and greentic's copies carried **no loading policy
  at all**, plus a shipped demo `alt` announcing every product in the catalogue as
  "Ultra HD Smart Watch Pro" and "Fresh Organic Onion";
* techzonix's blog card did the same with "5G Technology", greentic's with
  "Seasonal Eating: Why It Matters…", and greentic's home page with "Vegetables" and
  "Organic Pantry Staples";
* all three theme home pages (22 tags) were unread.

`Fresh Organic Onion` was **already on the census's false-alt list and the test was green**, because
the file that carries it was outside the roots. The list was not wrong; it was unenforced.

The roots are now each theme's whole `views` directory (storefront by construction — a theme renders
nothing else) plus the one storefront component in the fallback tree that carries an image. 74 tags.
Five false alts fixed and enforced; `loading="lazy" decoding="async"` added to the four cards and
the three blog cards.

**11 tags are recorded as undecided, by file and exact count**, in
`LOADING_POLICY_UNDECIDED`: `themes/techzonix/views/main_file.blade.php` (9) and
`themes/stylique/views/main_file.blade.php` (2). Not a relaxation — those tags were outside the
census entirely until now, the count is asserted exactly so the list can only shrink, and adding a
tenth silent image to techzonix's home page fails the test. They are deferred rather than set to
`lazy` because the home page is the one storefront surface whose LCP element has **not** been
measured (`/{storeSlug}` answered 404 in the capture harness), and `loading="lazy"` on the element
that paints largest delays it by a round trip — which is the reason "lazy everything" was rejected
as a performance defect when the markup half was written. greentic's home page is absent from the
list because all six of its tags already declare a policy.

---

## 6. Blocked, and on whom

| what | why it is blocked | who decides |
|---|---|---|
| **AVIF** | `imageavif()` does not exist in this PHP build — measured. Nothing to engineer until the build changes | infrastructure / owner |
| **A CDN** | infrastructure: a host, a cache policy, a cost. The variants are plain files under `uploads/`, so a CDN in front of them needs no application change | owner |
| **Backfilling images already uploaded** | a write over live merchant data across every tenant. Designed, not run: iterate `products.cover_image_path` and `product_images.image_path` in store order, call `ImageVariants::generate()` per row (idempotent, skips what exists, never touches an original), with a per-store rate limit and a dry-run count first. Until it runs, an older image simply has no `<source>` and renders as it does today | owner |
| **Remote storage (`s3` / `wasabi`)** | the bytes are not on this filesystem, so `gd` cannot read them without a download, and writing variants back costs egress and storage decisions. Such an installation gets no variants and renders exactly as today | owner |
| **The remaining storefront image tags** | each needs its own measured `sizes`; an invented figure makes the page *heavier* than before | engineering, next slice |

**2026-12-13 (`P03-A-03`, lane D) — FIVE OF THOSE SIXTY-EIGHT ARE DONE, AND THE REASON THEY
COULD BE IS A DISTINCTION THIS TABLE DID NOT DRAW.** The row above is about a box whose width
is a fraction of a viewport: unknowable without loading the page, which is why the three
measured constants each carry four breakpoints and a `vw` tail and why two of their columns are
NON-MONOTONIC. The cart journey's thumbnails are not that. Each declares ONE Tailwind width
that holds at every breakpoint — `h-20 w-20` on the cart page, the checkout panel and the
wishlist line, `w-20 ... p-3` in the slide-out drawer, `h-16 w-16` on the complement rail — so
the figure is READ OFF THE MARKUP rather than estimated, and `sizes` is stated in `rem`,
the same unit the Tailwind class is built from, so it cannot drift with the root font-size.
Under Tailwind's `box-sizing: border-box` the drawer's `p-3` comes OUT of its `w-20`, which is
why that one surface has its own narrower figure instead of sharing the other three's.

**No new generation point was needed**: these five render `products.cover_image_path` and
`product_images.image_path`, whose variants `ProductImageVariantObserver` already writes. And
the gain is the largest on the ladder, because `WIDTHS` starts at **160** and every one of these
boxes is 64–80 CSS px: before this, a browser downloaded the merchant's original upload,
whatever its dimensions, to paint an 80px square **on every line of the basket**.

`App\Support\Storefront\StorefrontImageSizes::{LINE,DRAWER,COMPLEMENT}_THUMBNAIL`;
`StorefrontPictureSourceTest` 6 -> 7 cases (its `WRAPPED` map 5 -> 10 views, and a new case
pinning the three figures as LITERALS and against the Tailwind class each was read off);
`StorefrontResponsiveImageRendersTest` 15 -> 18 cases / 371 assertions, driving the three cart
panels in BOTH directions through the handler that renders them in production.
`mutate-p03-a03-storefront-image-sources.py` 14 -> 22 mutations, 21 caught, 1 declared
equivalent. **Two mutations survived their first run and both were holes in the new
instruments**: the rendered case built its expectation by reading the constant under test, so
`5rem -> 92vw` moved both sides at once and stayed green; and the "no variants, no `<source>`"
mutation was genuinely equivalent, because the helper has a SECOND early return after the loop
— it is kept as a declared survivor and a non-equivalent mutation was added beside it.

~~**Still not done, and named rather than counted**: `order_list_filter.blade.php` renders the
same `h-20 w-20` line thumbnail on the customer's own order list and is deliberately left out —
its view is handed only `storeSlug` and `orders`, and adding `$store` to that `compact()` means
inserting a line in `AccountProfileController`, which moves every `AccountProfileController.php:<n>`
citation below it.~~ **DONE THE SAME DAY, AND BOTH HALVES OF THAT REASON WERE MEASURED FALSE.**
(1) `ViewServiceProvider`'s storefront composer is keyed on `front_end.pages.*`, under which this
view resolves, and it already shares BOTH `store` and `slug` — which is why the view's existing
`route('page.product', [$slug, …])` works at all. The `$store` was there the whole time. (2)
`order_page_filter()` already holds `$store` in a local on its own second line
(`Store::where('slug', $storeSlug)->firstOrFail()`), and `compact()` takes another name on an
EXISTING line, so the explicit pass is `1 insertion(+), 1 deletion(-)` — zero line delta, no
citation moved. It is passed explicitly anyway, so the fragment does not depend on the composer
resolving a route parameter on an AJAX endpoint.

**AND THE STORE ID ON THAT WRAP TURNED OUT TO BE A TENANCY CONTROL RATHER THAN A LOOKUP DETAIL,
WHICH A MUTATION FOUND AND THE FIRST COMMENT GOT WRONG.** Dropping `$store->id` left the ordinary
rendered case green with 12 assertions: `ImageVariants::existing($path, null)` still finds this
store's own variants, because with no store id `candidates()` asks only *"is this A store folder"*
rather than *"is it THIS store's"* (`StoredPathPolicy::isSafe()` short-circuits on a null for the
same reason). For an honest path the two are indistinguishable. What they do not share is a path
naming ANOTHER tenant's uploads folder — and `product_json` is precisely where that matters: a
stored JSON blob written at checkout, not a validated column, and `order_refund_request` once
rewrote it from request input (`CustomerAccountBoundaryTest` carries that record). With the id
passed, `candidates()` refuses the foreign folder and the helper returns an empty string — no
`<source>`, the `<img>` rendering a foreign path exactly as it always has. With a null it would
publish a `srcset` of another merchant's files.
`StorefrontResponsiveImageRendersTest::test_an_order_line_naming_another_tenants_upload_is_offered_no_source`
asserts that, with both premises driven first: the foreign variants really are on disk, and the
same files really ARE found when no store id is given.

**2026-12-13, SAME DAY, SAME LANE (`P03-A-03` third slice) — SIX MORE, AND THIS TIME THE MARKUP
WAS THE EASY HALF.** The three themes' home pages each paint a fixed box from a column
`ProductImageVariantObserver` never looked at: greentic a category icon (`md:w-14 ... h-10 w-10`),
a brand logo (`md:h-20 md:w-20 h-12 w-12`) and a reviewer avatar (`w-12 h-12`); techzonix a
category icon (`h-16 w-16 ... p-3`) and a reviewer avatar (`w-16 h-16`); stylique a reviewer
avatar (`w-12 h-12`). Same derivation as the five cart surfaces — one declared Tailwind width per
box, two where the box has a `md:` arm, stated in `rem` — and two of them are the border-box case
again, techzonix's icon losing `1.5rem` of its `4rem` to `p-3`.

**THE PART THAT WAS NOT MARKUP: those five columns had NO GENERATION POINT AT ALL.**
`categories.image_path`, `categories.icon_path`, `product_brands.logo`, `blogs.cover_image_path`
and `testimonials.avatar` were never hooked — only the two product columns were — so a `<picture>`
wrap over any of them would have been **a page that renders perfectly and delivers nothing**:
`storefront_webp_source()` answers an EMPTY STRING when a path has no variants, so the markup
ratchet passes, the generation tests pass (they only ever drove products), and the feature is
simply off. `App\Observers\StorefrontImageVariantObserver` is the sibling hook for those four
models, registered in `AppServiceProvider` beside the product one and keyed on
`StorefrontImageVariantObserver::COLUMNS` so a model registered without a column fails a test
instead of generating nothing. Same event pair and the same reason: `performInsert()` never calls
`syncChanges()`, so `wasChanged()` is false on a new row and a `saved`-only hook would cover
nothing a merchant has just uploaded.

A THEME-**SETTING** IMAGE IS STILL NOT COVERED and that is a decision, not an omission: a logo,
favicon, hero slide or offer banner is a `settings` row rather than a model, so there is no
Eloquent event to hang this on, and `StorefrontImageFallbackTest`'s standing disposition already
treats those as branding rather than catalogue content.

A BOUND STATED RATHER THAN LEFT TO BE FOUND: `ImageVariants::WIDTHS` starts at **160**, so a
2.5rem icon is served by a rung about four times wider than it needs at 1x. That is still far
less than the merchant's original upload, which is what it downloads today, so the wrap is a large
improvement and not the right one; making it right means a narrower rung, which is a change to the
LADDER shared with every other surface and pinned by
`ImageVariantPathTest::test_the_ladder_is_the_measured_one_and_is_ascending`. Not taken on this
slice's authority. For the same arithmetic one step further, stylique's header category icon
(`width="18"`) is deliberately NOT wrapped: the smallest rung is nine times its box.

`StorefrontImageVariantObserverTest` — 10 cases / 72 assertions — drives the whole chain in the
order a defect would hide in: the binding asked of the **event dispatcher** rather than of the
provider's source; the column map pinned as literals AND checked against `Schema`; `gd` really
writing the rungs for every column of all four models; the `saved` guard; the confinement when a
row's path names another tenant's folder; and the rendered home page of all three themes, with the
view finder's memo cleared between them, asserting 3 / 2 / 1 WebP sources. `StorefrontPictureSourceTest`
7 cases / 54 -> 78 assertions (`WRAPPED` 10 -> 13 views, the allowlist 6 -> 11 constants).
`mutate-p03-a03-storefront-image-sources.py` 22 -> 33 mutations, 32 caught, 1 declared equivalent.

**THREE MUTATIONS SURVIVED THEIR FIRST RUN AND ALL THREE WERE WORTH THE RUN:**

* dropping `icon_path` from `COLUMNS` left every case GREEN, because each built its expectation by
  iterating `COLUMNS` — removing a column removed the assertion about it at the same moment. This
  is the second time this slice met that shape (the first was the rendered case reading the
  constant under test), so the map is now pinned as literals and the generation case iterates a
  literal list of its own.
* replacing `wasChanged($column)` with `true` survived an mtime-based instrument, and the reason is
  worth keeping: `generate()` SKIPS a rung already on disk, so re-running it rewrites nothing and
  the files are byte- and mtime-identical whether or not the guard is there. The waste is a source
  decode per column per save and it leaves no trace. The case now DELETES the rungs first, which is
  the only state in which the two behaviours differ.
* handing `generate()` a NULL store id survived the confinement case **correctly** — `generate()`
  refuses a null store outright, so nothing is written either way. The defence against an unknown
  owner lives in `ImageVariants`, not in the observer, and a mutation aimed at the wrong layer
  reads as a gap in a test rather than as a fact about the code. It is retargeted at the generation
  case, and a mutation that really defeats the confinement — deriving the owner from the PATH
  instead of from the row — was added beside it.
| **A queue** | generation is synchronous because `QUEUE_CONNECTION=database` and nothing confirms a worker runs. Synchronous is bounded (five resizes, only when the path changes) and works with no worker; a queue would make the feature silently inert where none runs | engineering, if a worker is confirmed |

---

### 6.1 Seven line-keyed citations of `order_list_filter.blade.php`, and FIVE OF THEM WERE ALREADY STALE BEFORE THIS SLICE TOUCHED THE FILE

The `<picture>` wrap inserts four lines at `:77`, so everything below it moved by four (the file is
298 lines before and 302 after). **Nothing said so** — none of the seven citations is in any census,
which is the half CLAUDE.md §3 names as the one nobody expects, and which it records a `Log::warning`
moving `2014 -> 2096` for.

**THE FIRST VERSION OF THIS TABLE WAS WRONG, AND IT WAS WRONG IN THE INSTRUCTIVE DIRECTION.** It
computed each "now" figure as `cited + 4`, which assumes the citation was RIGHT before. Measured
against the commit's own parent (`git show HEAD~1:<file>`, then compared line for line), five of the
seven were already stale — by **8 lines**, by **18 lines**, and in one case by a range that did
not contain its subject at all — every one of their CLAIMS still true — the
12-of-13 case CLAUDE.md describes, where a stale citation is worse than a wrong one because it sends
a reader to the wrong place to verify a correct statement.

| where | cited as | what it is about | really at, before | really at, now |
|---|---|---|---|---|
| `app/Http/Controllers/AccountProfileController.php` (the D3 eligibility docblock) | `:173-198` | the `@if ($order->delivered_status == 1)` eligibility block | `:181-205` (**stale by 8**) | **CONVERTED** — keyed on the markup, carries no number |
| `docs/development/phase-4/findings/order-lifecycle.md` | `:161` | the *Contact Support* control | `:179` (**stale by 18**) | `:183` |
| `docs/development/phase-4/findings/order-lifecycle.md` | `:155-200` | "list actions" | a wide range that does contain them | `:159-204` |
| `docs/development/phase-4/findings/refunds-returns.md` (×2) | `:175-183` | the four `__('Refund request …')` messages | `:184-190` (**stale: the range does not contain them at all**) | `:188-194` |
| `docs/development/phase-4/findings/refunds-returns.md` | `:175/177/179` | the three `refund_status` comparisons | `:183/185/187` (**stale by 8**) | `:187/189/191` |
| `docs/development/phase-1/phase-01-tasks.json` | `:173-196` | the same eligibility block | `:181-205` (**stale by 8**) | `:185-209` |
| `docs/development/phase-1/12-PHASE-01-TASK-LEDGER.md` (×2) | `:173-196`, `:173-198` | the same eligibility block | `:181-205` (**stale by 8**) | `:185-209` |

**The six in `docs/` are DISCLOSED AND NOT REWRITTEN, deliberately**, and the measurement above is
the reason rather than an excuse. Each sits inside an *"evidence as first read"* block or a dated
ledger entry — a record of a particular tree on a particular day, which this repository preserves
rather than re-points — and re-pointing would keep the key anyway, which CLAUDE.md calls the wrong
answer: *"A re-pointing tool is the wrong answer anyway: it keeps the key. Convert instead."* Four of
them were not describing this slice's tree even before this slice existed, so "correcting" them to
`cited + 4` would have published a figure that was never true. Only the LIVE citation, in `app/`,
describes current behaviour, so only that one is converted — to the markup the sentence is about.

**And the controller edit that converted it is itself safe, measured rather than assumed:** of the
**115** `AccountProfileController(.php):<n>` citations across `app/`, `docs/`, `tests/` and
`resources/`, **none points below 2365** — the highest is that docblock itself. Which makes the
previous slice's third false claim: it left this view alone partly because an insertion there
*"moves every `AccountProfileController.php:<n>` citation below it"*, and there are none to move.

---

## 7. Found here, not fixed here

* **`Api\DashboardController` sets `$product->store_id = $request->store_id` on the product update
  path.** A product's tenant comes from request input. `StoredPathPolicy` happens to contain the
  blast radius for image paths (it validates the path against that same store id, so a mismatch
  refuses the save), and `ImageVariants` writes only into the folder the path names — so this slice
  adds no exposure. But the line itself is the shape CLAUDE.md §1 records as the source of four
  separate defects, and it is not this row's to fix.
* **`SecurityLogInventoryTest` is red on `int/checkpoint` from other workstreams**: 25 `Log::warning`
  lines in `ProductController`, `WoocomProductController`, `ModuleResourceOwnershipGuard`,
  `Utility`, `PackageServiceProvider`, `RefundIntegrityService`, `StoredUpload` and `ModuleTrust`
  have no entry in `docs/security/P01-OBSERVABILITY-INVENTORY.md`. The two lines this slice adds are
  documented and the `warning` heading re-derived (278 → 280).
* **`<x-product-card>` resolves to one copy per php-fpm process, not per store.** Measured: three
  stores with three different themes rendered in one process all got the *first* store's card. That
  is `FileViewFinder::find()`'s memoisation, already noted against `Theme::set()` in `GAP-117`, and
  it is why the card change had to be made in all four copies.

---

## 8. Evidence

| | |
|---|---|
| `tests/Unit/Media/ImageVariantPathTest` | 22 tests — where a variant may and may not go: the three roots, the doubled prefix, the store folder, 14 refused paths, the collision hash, the name's character set, and that the reader and writer derive the same name |
| `tests/Unit/Media/ImageVariantGenerationTest` | 15 tests — real `gd`, real files under `base_path('uploads')`. Every rung and no upscale, the original untouched byte for byte, idempotency by mtime, JPEG/WebP/GIF sources, a hand-built two-frame GIF skipped with a still control beside it, a hand-built EXIF orientation 6 applied, a recognised-but-undecodable ICO, the memory budget, another store refused, and a `variants` symlink refused |
| `tests/Feature/Storefront/StorefrontResponsiveImageRendersTest` | 15 tests — rendered through the real route, **both directions**, every assertion scoped to one `<picture>` block. Generation at save, every rung offered ascending, the two `sizes` not interchanged, the loading policy intact through the wrap, no `<source>` when there are no variants, a sibling store's folder refused, the cost guarantee, and the encoding/escaping |
| `tests/Unit/Ui/StorefrontPictureSourceTest` | 6 tests — every `<picture>` holds exactly one `<img>`, every `<source>` is built from the same image its `<img>` falls back to, every `sizes` is a measured constant, no call outside a `<picture>`, and the constants' own shape |
| `tests/Unit/Ui/StorefrontImageDeliveryTest` | 7 tests — the markup half's census, widened from 45 tags to 74 |
| `tests/Support/bin/mutate-gap274-pipeline.py` | 39 mutations, **39 caught** |
