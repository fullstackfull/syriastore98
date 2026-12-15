# `P03-MP-01` — multilingual SEO: hreflang, locale URLs and tenant-aware sitemaps

**Date:** 2026-12-02 · **Row:** `GAP-117` / `P03-MP-01`
**What this closes:** the two limbs that stood as owner decisions — `J112` (hreflang) and `J113`
(`robots.txt` / tenant-aware sitemaps). It is the companion to
`PHASE-03-GAP-117-STOREFRONT-SEO.md`, which built the other three.

---

## 1. The ruling, verbatim, and what it selects

> **Do not accept permanent single-language search visibility merely because the existing URL
> architecture is inconvenient.** Complete the original Phase 03 multilingual SEO requirements
> using the existing storefront and official-site architecture. Support Arabic and English
> discoverability, correct canonical URLs, valid hreflang where applicable and tenant-aware
> sitemaps. **Preserve existing shared URLs and use a backward-compatible URL strategy.** **Do not
> claim hreflang or robots requirements are automatically irrelevant solely because the host is
> path-based.**

Engineering had recommended accepting that public pages are single-locale to crawlers, and closing
the `robots.txt` limb as *not applicable to a path-based multi-tenant host*. **Both were refused.**

`J112` costed four options. The ruling's constraint leaves exactly one:

| option | what it does | verdict |
|---|---|---|
| 1. per-language **path prefix** `/{lang}/{slug}/…` | the strongest form for search | **refused** — "every storefront route gains a segment, so existing links, any external link a merchant has published, and the per-store sitemap all move" |
| 2. per-language **query parameter** `?lang=ar` | strictly additive | **CHOSEN** — the only form that moves nothing |
| 3. per-language **subdomain** | clean, but the host is shared by every tenant and the platform's own site | not engineering's: an infrastructure and certificate decision |
| 4. **decline** | records one language per store as indexed | **refused** by the ruling's first sentence |

`J113` likewise selects **option 1** — the `Sitemap:` line plus "a platform-level sitemap index
listing each store's sitemap — which does not exist and is a slice, not a line." That slice is §5.

## 2. `J112`'s two objections are the work, and both are built

**(a) "A parameter-only variant is routinely treated as the same page."** True *while the canonical
collapses it*. `StorefrontSeo::canonicalUrl()` dropped every query parameter but a validated
`page`, so the Arabic URL would have carried the English URL's canonical and contradicted the
annotation on its own page. It now carries the locale, and the locale is read **from the URL**, not
from `app()->getLocale()` — which follows the visitor's `LANGUAGE` cookie, so a canonical built from
it would differ between two visitors on one URL.

**(b) "It adds a second source of truth beside the cookie that `ThemeLanguage` would have to be
taught to honour."** Measured, and the objection understated it: there are **three** locale
resolvers on the public surface, each overwriting the last.

| resolver | where it applies | runs |
|---|---|---|
| `SetLocate` | appended to the whole `web` group, so the panel and the operator's screens too | first |
| `ThemeLanguage` | route middleware on the storefront group | after `SetLocate`, overriding it |
| `ViewServiceProvider`'s storefront composer | every storefront view | at **render** time, so on a page it has the last word |

Reverting each site individually reddens a different set of cases: the composer alone → the three
storefront page cases; the middleware alone → the controller-stage case; `SetLocate` alone → the
official site. All three delegate to `App\Support\Seo\PublicLocales::forRequest()`, which is the
shape `ThemeLanguage`'s own docblock demands — *"two guards expressing the SAME rule is defence in
depth; two guards expressing DIFFERENT rules is the defect above."*

## 3. The backward-compatibility proof — driven, not argued

`tests/Feature/Seo/MultilingualUrlBackwardCompatibilityTest`, over a route set **derived from the
router** (a GET route carrying `storeSlug` whose other parameters are optional, plus the official
site's declared pages; the derivation is asserted non-empty so nothing passes on an empty set):

| property | how it is measured |
|---|---|
| no published URL changes destination | the matched **controller action** is identical with and without the parameter, for every URL in the set |
| no published URL changes status | the HTTP status is identical for both spellings, and `assertNotSame(404)` separately, so a route that disappeared cannot satisfy it by agreeing with itself |
| no redirect is introduced | the locale URL answers 200 with no `Location` header |
| **an indexed URL keeps its identity** | the bare URL's `rel=canonical` is byte-identical to what it was: `PublicLocales::withLocale()` is the identity function for the default locale, and `canonicalUrl()` returns early rather than parse-and-rebuild |
| tracking parameters still dropped | `utm_*` and `fbclid` are absent from the canonical; this did not become "keep every parameter" |
| a paginated URL keeps its page | `?page=2&lang=ar` canonicalises to itself, in a fixed order |
| no locale **segment** appears | a ratchet fails the build if any public route acquires a path parameter named for a locale, so option 1 stays unbuilt |
| a merchant's submitted sitemap keeps its addresses | every `<loc>` is still the bare URL; the locale lives only in the `xhtml:link` annotations beside it |

Nothing in `routes/` changed its URI. No internal link is rewritten. No cookie is written.

## 4. The rendered head, Arabic and English

Asserted on the **parsed DOM** of the real response, never on source — a census over source is a
census of a different document, and `strip_tags()` on these pages has already inverted an absence
assertion once.

An English store's `/{slug}/home`:

```
<link rel="canonical"  href="…/{slug}/home">
<link rel="alternate"  hreflang="en"        href="…/{slug}/home">
<link rel="alternate"  hreflang="ar"        href="…/{slug}/home?lang=ar">
<link rel="alternate"  hreflang="x-default" href="…/{slug}/home">
<meta name="robots"    content="index, follow">
```

An Arabic store's is the mirror image: `ar` on the bare URL, `en` on `?lang=en`, `x-default` bare.
A store whose default is a third language gets that language on the bare URL plus both of `ar` and
`en` as parameters — so `x-default` is always the address that existed before this work.

**The centrepiece assertion is not that the URLs differ.**
`MultilingualHreflangHeadTest::test_every_advertised_url_really_serves_the_language_it_is_advertised_as`
**fetches every href the page publishes and reads `<html lang>` out of the document that comes
back**, for both stores and for three official-site pages. That is the only check that can tell a
working annotation from a decorative one — `J112`'s whole objection was decorative annotations —
and it is also the check that proves the three resolvers really honour the URL. Four cases in that
file **passed before the feature existed**, on an empty set; each now asserts the set's size first.

Also asserted: reciprocity (every language version publishes the same set); visitor-independence
(the cookie does not move the set); each version's canonical is the href that names it; a withheld
or inactive store's page publishes nothing; and a visitor holding **another merchant's** panel
session still gets this store's URLs — the alternate set is a third place a store's URL could reach
another store's head, after the canonical and the organization name.

## 5. Tenant-aware sitemaps, from one shared root file

`J113` measured the constraint correctly and it is the shape of the answer rather than an obstacle:
a crawler fetches `robots.txt` from the **origin root and nowhere else**, so `host/{slug}/robots.txt`
would be "a route that returns a file no crawler ever requests", and one file governs every tenant
**and** the platform's own marketing site. A `Sitemap:` directive takes exactly **one** absolute
URL. The construct that lets one shared file speak for many tenants is therefore a sitemap
**index**.

| URL | what it is |
|---|---|
| `GET /robots.txt` | the previous allow-all, **byte-for-byte in effect**, plus `Sitemap: host/sitemap.xml` |
| `GET /sitemap.xml` | a `<sitemapindex>`: the official site's sitemap, then one per active store |
| `GET /platform/sitemap.xml` | the official site's own `<urlset>`, every entry carrying its `ar`/`en`/`x-default` `xhtml:link`s |
| `GET /{slug}/sitemap.xml` | unchanged `<loc>` values, now with the same annotations |

Four decisions worth reading before changing any of it:

1. **`public/robots.txt` had to be deleted, and that is a precondition rather than a tidy-up.** The
   standard `try_files $uri $uri/ /index.php` serves `public/` before the application, so the file
   would shadow the route silently and the only symptom would be a missing `Sitemap:` directive. A
   test fails if the file comes back, which is a real risk on a vendored tree.
2. **`robots.txt` runs no middleware and reads no database.** A crawler treats a 5xx `robots.txt` as
   *disallow everything* for a period, so a dynamic file that could fail with the application would
   turn an outage into a de-indexing of every tenant at once. `withoutMiddleware('web')` also
   excludes `SetLocate`, whose anonymous path reads the operator row. The test **counts the
   queries** (0) and asserts the **effective** middleware list is empty — not
   `Route::gatherMiddleware()`, which returns the *declared* list and reads `["web"]` either way.
   The first draft of that case asked the wrong accessor and failed against correct code.
3. **Access is unchanged, deliberately.** `J113`: editing the shared file changes crawler behaviour
   "for every tenant and for the platform's own marketing site … No Phase 03 requirement authorises
   that." The ruling authorised discoverability, not a crawl policy, so **no `Disallow` rule is
   introduced** — asserted as a property (no `Disallow` with a non-empty path), not by comparing one
   string. Indexability stays per route in `StorefrontSeo::robotsDirectiveFor()`, default `noindex`.
4. **The index lists only stores whose sitemap really answers.** `SitemapController::show()` looks
   its store up `->where('is_active', 1)` and 404s otherwise, so the index uses the same predicate —
   and the test **fetches every member** rather than trusting that the two agree. An index naming a
   404 is reported by a crawler against the whole host.

`/platform/sitemap.xml` is declared **inside the `platform` prefix group**, not at the foot of
`routes/web.php`. The first draft put it there and measured a **404**: it is two segments, and
`StorefrontSitemapRoute`'s `{storeSlug}/sitemap.xml` is declared above it and matches it with
`storeSlug = 'platform'`. Probed through the real router — `match('/platform/sitemap.xml')` answered
`storefront.sitemap`. That is the identical ordering hazard the `platform` group's own header pins
for `/platform/faq`.

## 6. Why the locale set is `ar` and `en`

`Utility::languages()` is the product's language list and is the wrong source twice over: it reads
`auth()`, so it answers differently for a visitor, a merchant and the operator, and it reads the
operator's `disable_lang` setting. An hreflang set must be a function of the URL and the content,
never of who is asking.

`ar` and `en` are the two languages this product ships **content** for: the official site's copy and
the documentation corpus are bilingual by requirement, and `DocumentationLibrary::LOCALES` is
independently `['en', 'ar']` — a test asserts the two sets agree, so a third language added to the
corpus cannot leave the annotation silently incomplete. The other thirteen `resources/lang`
directories translate chrome only.

**On a storefront the merchant's own copy is not translated** — product names, descriptions and
custom pages are stored once, in whatever language the merchant wrote them, and only the chrome
follows the locale. That is a recognised language-version shape (translate the template, keep the
primary content in one language), and it is what makes an Arabic-reading shopper's navigation,
labels, forms and text direction a real alternate. It is **not** a claim that the products are
described in two languages, and nothing emitted here claims that.

The official site's `x-default` is **not** `config('platform.default_language')`, and that took
measuring: `SetLocate`'s ladder for a visitor with no session and no cookie — every crawler —
reaches the **super admin's own `language` row** before `'en'`. So the platform's crawler-facing
language is a stored value an operator can change, and `PublicLocales::officialSiteDefault()` reads
the same cached row. The test **moves that row** and asserts the page and the annotation still
agree.

## 7. The gate — what is deliberately NOT locale-addressable

`SetLocate` runs on the entire `web` group, so without a route gate a query parameter would
re-language the merchant panel and the operator's screens. `PublicLocales::isPublicSeoRoute()` is
the whole surface: the storefront routes already classified **indexable**, plus the official site's
own public pages. Three panel routes and the storefront basket are driven through the middlewares
directly and keep their locale; mutating the gate to admit every route reddens seven cases.

`platform.docs.search` is off the surface on purpose, for the reason `search.product` is withheld on
the storefront: a search URL is an unbounded, query-shaped address space, so giving it language
versions multiplies crawl waste instead of reach. It is served exactly as before.

## 7A. The official site's crawl policy and structured data — added 2026-12-06 (`(b)`/`(c)`)

**MEASURED BEFORE A LINE WAS WRITTEN, over eight rendered pages in both locales.** Every public
page of the official site and the documentation centre carried a `rel=canonical`, `hreflang` for
`en`/`ar`/`x-default`, a per-page `<title>`, a per-page `<meta name="description">` and a `robots`
directive. **Two things were not there.**

### 7A.1 `(c)` Zero structured data on the platform's own site

`application/ld+json` occurred **zero** times on all eight pages. The storefront's half shipped with
`GAP-117` — `StorefrontSeo::render()` emits `Organization` and `Product` — so the company's own
marketing site and its bilingual documentation centre were the one public surface with no
machine-readable identity at all. `App\Support\Seo\PlatformSiteStructuredData` is the missing half:

| route | published |
|---|---|
| `platform.home` | `Organization`, `WebSite` (with the documentation `SearchAction`) |
| `platform.docs.category` | `BreadcrumbList` |
| `platform.docs.article` | `TechArticle`, `BreadcrumbList` |
| the other seven pages | nothing |

**`TechArticle` rather than `Article`**, because schema.org defines it as the how-to/procedural
type and that is what this corpus is. **`FAQPage` was rejected** — it makes claims about
question-and-answer pairs these documents are not written as.

**NOTHING IS INVENTED, AND THE ABSENCES ARE THE DECISION.** `Organization` carries `name` and `url`
and stops. A postal address, a telephone number, an email, a founding date and a `logo` are all
fields a crawler would publish as fact, and all of them are **owner content this installation has
not been given** — `P03-C-03` records published contact details as owed, and `contact.blade.php`
says so on the page rather than showing a placeholder. A `contactPoint` assembled from nothing would
be a fabricated legal fact in the one form an aggregator repeats without reading the page. The test
asserts the key set as an **exact literal** rather than checking four named fields are absent,
because `schema.org/Organization` has dozens and a dangerous-spellings list is always short by one.

`inLanguage` follows the **body**, not the request: `DocumentationLibrary::article()` serves English
for an untranslated article and the page says so, so an annotation taken from the request would tell
a consumer that English text is Arabic.

### 7A.2 `(b)` The documentation search was an indexable crawl trap

`PlatformSiteSeo`'s own docblock calls that URL *"an unbounded query-shaped address space"* and
withholds `hreflang` from it for exactly that reason — and the layout then served it
`<meta name="robots" content="index,follow">`, because the directive was a **literal**. Withholding
the multiplier while keeping the invitation leaves `?q=order`, `?q=orders` and `?q=ORDER` as three
indexable addresses with thin duplicated content and, by that same design, **no canonical to
collapse them onto**. `PlatformSiteSeo::robotsDirectiveForCurrentRequest()` is the missing half.

`noindex,follow` and **not** `noindex,nofollow`: the page's entire content is links to articles that
*are* indexed, so `follow` is what makes it useful to a crawler at all.

**KEYED ON `PublicLocales::PLATFORM_SITE_ROUTES`, the same list the canonical and the language
versions read.** Three facts that must agree are read from one place, so a page added to the list
becomes indexable, canonical and bilingual in one edit, and a page left off it gets none of the
three. Measured first: exactly **eleven** views `@extends('platform.layout')` and exactly **one** —
the documentation search — is not on that list, so this directive changes one page.

### 7A.3 The raw print, and why this went the opposite way from its sibling

`PlatformSiteSeo::headLinksForCurrentRequest()`'s docblock records this ratchet asking it for a
classification, and the honest answer there was to **remove** the raw print because it *"did not
need to be raw at all"*. **This one does.** The content of a `<script>` element is raw text, so a
character reference inside it is never decoded: `{{ $json }}` would put `&quot;` where a `"` belongs
and every consumer would read invalid JSON — a block that claims an identity and publishes nothing.

So the safety is made **structural** instead of delegated. `PlatformSiteStructuredData::ENCODING`
hex-escapes `<`, `>`, `&`, `'` and `"` wherever they occur in **data**; the only `"` left are the
encoder's own structural ones, which are inert in a raw-text element, and a closing script tag
cannot form. `Census::safeShapes()` carries the class on that basis — pinned to
`forCurrentRequest()` alone, not `render()` — and the claim is proved by **executing** the builder
with a payload, the way the `Form::`/`Html::` shape is proved. Census movement, measured in one
pass: `scannableFiles` 503 → 504, sites 2,380 → 2,381, safe by shape 2,003 → 2,004; **the 377
dispositions, the Blade-file count and the `Form::`/`Html::` figure all unchanged.**

### 7A.4 One existing safeguard was SHARPENED, which in a diff looks like loosening one

`PlatformDocsArticleRenderTest::test_the_code_block_content_is_escaped_and_not_rendered_as_markup`
asserted `'<script'` appears **nowhere** on an article page. That was a true and convenient proxy
while the site emitted no script at all; the claim it is about is *"nothing the RENDERER produces
can be a script"*. It now asserts that inside `<article class="ss-ps-prose">` — the one element
`{!! $html !!}` fills — **and** keeps a page-level accounting: every `<script` on the document is
one of the JSON-LD blocks, and there are exactly as many as the builder publishes for an article.
A smuggled script element anywhere on the page still fails, which a bare "scope it to the body"
rewrite would have stopped catching. **Proved rather than argued**: the roster's *"an unrelated
script element is smuggled into the layout"* mutation is CAUGHT.

### 7A.5 Evidence

`tests/Unit/Seo/PlatformSiteStructuredDataTest` (15 cases, 239 assertions) ·
`tests/Feature/Seo/PlatformSiteStructuredDataRenderTest` (10 cases, 252 assertions — every page of
the layout driven over HTTP in both locales, every block through `json_decode`) ·
`tests/Support/bin/mutate-p03mp01-platform-structured-data.py` (**20 mutations, 18 caught, 2
declared survivors**, exit 0).

**THREE SURVIVORS IN THE FIRST RUN AND ALL THREE WERE INSTRUMENT PROBLEMS, NOT A REASON TO WEAKEN
A MUTATION.** (1) *"An article publishes no block at all"* was a **no-op**: `[] ?: X` evaluates to
`X`, so the mutated tree behaved identically and green was the correct answer — before believing a
survivor, check the mutation changed anything. (2) The `inLanguage` mutation survived **188
assertions**, because every shipped article exists in both languages, so the request locale and the
body locale never disagree and a sweep over that population measures one thing many times. The case
was rebuilt around a **created** counter-example — an English-only article requested in Arabic,
written and deleted by the test — and the old sweep is kept beside it as the premise it really was,
with the same mutation filed against it as a **declared survivor** so it cannot be mistaken for the
measurement again. (3) The breadcrumb hole-guard is **unreachable from the corpus** — every name is
a translated literal, a category title with the slug as its fallback, or an article title that the
parser refuses to leave empty, and every URL is a `route()` over a resolved article — so no test can
distinguish `return null` from `continue`. Declared, with the reason, and the guard kept: the trail
gains a level the day the corpus gains sub-categories, and a `continue` there would publish a
hierarchy missing a level, which is a wrong claim rather than a smaller one.

## 8. Omissions, bounds and residuals — named, not hidden

1. **A parameter-addressed variant is the weakest of the three forms.** A path prefix or a subdomain
   is generally weighted more strongly than a query parameter. That is the known cost of the
   backward-compatible strategy the ruling's constraint selected, and it is the honest trade: the
   Arabic half goes from *not separately indexable at all* to *indexable at a parameter address*,
   without moving a single published URL.
2. **Internal links are not rewritten.** A page reached as `?lang=ar` goes on emitting bare links,
   so a human who clicks one returns to the store's default language, and a crawler reaches the
   Arabic set through the sitemap annotations and each page's own head rather than by following
   links. Rewriting them would touch every link-emitting view in four theme trees; it is also the
   one thing that would start changing which addresses a merchant's pages point at. **No cookie is
   written either**, because `SetLocate` reads that same `LANGUAGE` cookie for the panel, so one
   storefront link would re-language the merchant's own admin on their next request.
3. **The sitemap index is capped, not paged.** The protocol caps one index at 50,000 members, so a
   platform with more active stores than `StorefrontSeo::SITEMAP_MAX_URLS` truncates — the honest
   failure of the two, rather than emitting an invalid document. A paged index is the follow-up and
   is recorded in `GAP-117`'s own engineering-remainder list, which already names this bound.
4. ~~**`page.custom` and `page.article` are still absent from the per-store sitemap**, unchanged from
   the earlier slice: they live in module tables that load in no test run.~~ **BOTH ARE IN THE
   DOCUMENT, AND THE REASON GIVEN HERE WAS FALSE WHEN IT WAS WRITTEN** (corrected 2026-12-05 by
   reading `SitemapController`). `App\Models\Page` and `App\Models\Blog` are HOST models, both
   imported by `HomeController`, and `SitemapController`'s own header had already retracted the
   module-table claim as false and recorded what really blocked `page.custom`: a live cross-tenant
   leak in `HomeController::customPage()`, since closed. `articlesOf()` and `customPagesOf()` ship.
   A lane dispatched from this bullet would have built the second copy of something already built —
   the `GAP-305` mis-dispatch shape — which is why the superseded text is struck rather than
   deleted. The predicates now live in `App\Support\Storefront\StorefrontSitemapContents`, read by
   both the document and the merchant's own panel.
5. ~~**The case-folding duplicate-URL case still needs a real MySQL.** `Store::where('slug', …)` runs
   under the column's collation, so `/SEO-STORE-A/home` resolves the same store on MySQL and 404s
   on this suite's SQLite. The canonical normalisation is what fixes it; the proof is not a test
   that would pass here for the wrong reason.~~ **CLOSED 2026-12-06 — MEASURED ON MariaDB
   10.11.14, 21 checks, 0 failed.** The residual was right about the engine and right to refuse a
   SQLite test, so its text is struck rather than deleted: it is the reason the evidence has the
   shape it has. `tests/Support/Security/bin/verify-storefront-canonical-case-folding-on-mysql.php`
   measures the premise first — `stores.slug` lands under a `_ci` collation on a freshly migrated
   server, `Store::where('slug', 'SEO-STORE-A')` resolves the row stored as `seo-store-a`, and the
   router matches `GET /SEO-STORE-A/home` as `landing_page` binding the visitor's own spelling — so
   the duplicate address is shown to EXIST before anything is claimed about collapsing it. It then
   drives all four published addresses on that duplicate: `canonicalUrl()`, the `hreflang` set, the
   `?lang=ar` and `?page=2` forms, and the `og:url` that `metaKeywordSetting()` really prints
   (which is `StorefrontPageMeta::pageUrl()`, i.e. the canonical). Every one carries the stored
   slug, and store B's duplicate canonicalises to B — the canonical is not a constant. Registered
   in the roster runner, so the completeness ratchet in
   `MysqlVerificationRosterIsCompleteTest` covers it.

   **THE CHECK THAT EARNS THE SCRIPT IS THE MECHANISM CONTROL, AND THE MUTATION RUN SAYS WHY.**
   "The canonical is the STORED slug" and "the canonical is `strtolower()` of the requested slug"
   are indistinguishable on every row the product can write, because all three writers of
   `stores.slug` emit lower case — `User::slugs()` on the mint path, `Str::slug()` in
   `Api\DashboardController`'s store-settings endpoint, and `regex:/^[a-z0-9-]+$/` in
   `AppSettingController::ThemeSettings()` (the method is ThemeSettings, not store -- six citations
   across the repository named the wrong one). So the script inserts one row whose slug holds upper case
   DIRECTLY, as a probe and not as a claim that a merchant can create one. Measured: deleting
   `StorefrontSeo::urlWithoutLocale()`'s `$parameters['storeSlug'] = $this->store->slug;` fails 10
   of the 21 checks; replacing it with `strtolower()` of the requested slug fails **exactly that
   one**.

   **THE PREMISE OF THAT PROBE CHANGED ON 2026-12-13, AND IT MAKES D3 STRONGER RATHER THAN WEAKER.**
   The `P1-SEC-99` writer census measured a FOURTH writer of `stores.slug` — the vendored Marketing
   business-card save, `Workdo\Marketing\app\Http\Controllers\StoreController::updatedata()` — which
   assigned `$request->slug` with no
   character rule of any kind. So "a row whose slug holds upper case is not something a merchant can
   create" is false: it is reachable through a merchant screen. The host-side rule added for that
   finding refuses a reserved slug, one that is not a single path segment, and an absent or empty
   one, and deliberately NOT a character grammar — that decides the public identity space and is
   P1-SEC-99's open limb. The writer set is listed once, on `Store::RESERVED_SLUGS`' docblock.

   **AND IT MEASURED A BOUND IT DOES NOT CLOSE (check D4).** `stores.slug` has no unique index, and
   under this collation two rows whose slugs differ only in case BOTH satisfy one
   `where('slug', …)`, which every resolver answers with `->first()` — lowest id wins, so one
   merchant's address would serve the other's shop. Normalising the canonical cannot help: those are
   two different stores, not two addresses for one. On SQLite they are two independently reachable
   stores, so the suite cannot see the hazard at all. The remedy is uniqueness, which needs an audit
   of live data before an index can be added, and that is already recorded at the store-settings
   writer in `Api\DashboardController` — not done here, and not re-decided here.
6. **A junk `default_language` publishes no alternates, and the reason it had to be handled is a
   measurement of the WRITER, not of this code.** `SettingController`'s settings writer is
   `$default_language = $request->has('default_language') ? $request->default_language : 'en';`
   assigned straight to a plain nullable `string` column, with no validation anywhere on that
   path — so a merchant can store any bytes they can post, and the store's own language is
   published as an `hreflang` **attribute value**. An `hreflang` that is not a well-formed language
   tag makes a crawler discard the **whole** annotation, so one junk setting would have silently
   cost that store both language versions. `PublicLocales::isLanguageTag()` fails closed: no
   alternates, canonical unchanged. Found by reading the input source, not by a failing test.
7. **A SEPARATE, PRE-EXISTING DEFECT MEASURED WHILE WRITING THAT CASE, AND REPORTED RATHER THAN
   FIXED — NOW FIXED, AND THE LAST SENTENCE OF THIS BULLET WAS WRONG IN THE DIRECTION THAT
   MATTERS (2026-12-05).** It read *"it is reachable by a merchant through a form that validates
   nothing, and it takes down only their own shop"*. Measured through rendered pages: it needs no
   form at all. `GET /change-language-store/a!` is the storefront's own language switch — anonymous,
   a GET, no CSRF token — and it wrote its route parameter straight into the session and a
   1440-minute cookie, which `SetLocate` reads on **every request of the `web` group**. One such GET
   then answered **500** on `/{slug}/home`, on `/`, on `/login` and on `/{slug}/sitemap.xml`, so a
   visitor was locked out of the whole platform until the cookie expired, and a GET can be fired at
   any visitor from any third-party page — a signed-in merchant's entire panel included. Closed by
   `App\Support\Localization\SafeLocale` at the three locale resolvers plus `SetLocate`, and by a
   refusal in all three switch handlers;
   `tests/Feature/Storefront/StorefrontLocaleOutageTest` and
   `tests/Unit/Localization/SafeLocaleTest` hold it (36 cases / 101 assertions, measured on the settled tree), with a 10-mutation battery at
   `tests/Support/bin/mutate-s-front-locale-outage.py`, 8 caught and 2 declared. The WRITERS are
   still unvalidated, deliberately — see this bullet's own superseded text and §8.6: the rule
   applied is "validate where it is PRINTED", and the merchant is now TOLD about a junk language by
   the new visibility panel rather than silently losing their annotations. The original measurement
   of the stored-column half, kept verbatim: Probed against a rendered page: `'en'` 200, `'english'` 200, `'fr'` 200,
   `'xx-YY-zz'` 200, `'not a language!!'` **500**. The view composer has always called
   `App::setLocale($store->default_language)` with the raw column value, so this predates this
   work; it is reachable by a merchant through a form that validates nothing, and it takes down
   only their own shop. It is not fixed here because every candidate fix changes which language
   some store serves on every request, and none of it is asked for by this requirement.
8. ~~**ONE OWNER QUESTION IS RAISED AND NOT TAKEN, and it is NOT YET LODGED IN THE PACKAGE — see
   below.** The index publishes the roster of active stores at a well-known URL. No page becomes
   reachable that was not already public, but the *list* becomes enumerable in one request, and
   whether a merchant or the operator may exclude a store needs a stored flag — a persistent
   migration, which is the owner's to authorise. Nothing is blocked; option 1 ships.~~
   **DECIDED AND BUILT 2026-12-06. THE QUESTION WAS REAL; THE BLOCKER IT NAMED WAS NOT.** The
   bullet is struck rather than deleted because its *reasoning* is the thing worth keeping: it
   assumed the stored flag had to be a **column**, and a persistent migration genuinely is the
   owner's to authorise. A `settings` row keyed `(name, store_id)` is the mechanism this product
   already uses for every per-store preference, so **nothing in the schema changes** and the
   feature was never owner-blocked at all. A lane reading only the last sentence would have left an
   approved-scope capability permanently unbuilt behind an authorisation nobody needed to give.

   **THE DECISION, IN THREE PARTS, each on the merits.** (1) **The merchant decides.** A store's
   presence in a public directory is a commercial choice; the operator already holds `is_active`,
   which removes the store from the index *and* closes the shop. An operator-side per-store
   exclusion is a moderation tool no approved requirement asks for, so it is not built.
   (2) **Default LISTED** — absence of a row means listed, so no existing store moves, no index
   member disappears and no backfill is needed. (3) **It is an exclusion from the INDEX and nothing
   else.** The store's own `/{slug}/sitemap.xml` keeps answering (a merchant may have submitted
   that address directly, and 404ing it would break their submission) and every page keeps the
   `robots` verdict `StorefrontSeo::robotsDirectiveFor()` gives it. **This is not `noindex`, and a
   merchant who believed it was would be badly misled** — so the panel says so in words, in both
   languages, and two tests drive the real routes to prove both halves.

   **THE OPERATOR IS REFUSED BY THE SAME PREDICATE THAT SCOPES A MERCHANT TO THEIR OWN STORES, not
   by a branch.** `getCurrentStore()` returns the hardcoded literal `1` for a `super admin` with no
   `current_store` — the SEO tab's own comment in `SettingController` records it — so a door built
   on it alone would have let an operator landing on the settings screen unlist **store 1's** shop,
   written as that merchant's own setting. The door requires the store row to exist and to have
   been created by the caller's own **merchant** tenant root (`UserPolicy::merchantTenantRoot()`,
   `P1-SEC-66`), which answers null for the operator. One decision point, and a special case that
   cannot be forgotten in a later edit.

   Built: `App\Support\Storefront\StorefrontDirectoryListing`,
   `App\Http\Controllers\Storefront\StorefrontDirectoryListingController`, the predicate in
   `PlatformSitemapController::activeStores()`,
   `StorefrontVisibility::isListedInPlatformDirectory()`, the control in the SEO tab's
   `storefront_visibility` panel, 12 translation keys in each catalogue. Evidence:
   `tests/Feature/Seo/PlatformDirectoryListingTest` (18 cases / 116 assertions),
   `tests/Feature/Settings/DirectoryListingPanelTest` (7 cases / 41 assertions),
   `tests/Support/bin/mutate-i-directory-listing.py` (13 mutations, 12 caught, 1 documented
   equivalent). **Four of the thirteen survived the first run and all four were findings**, which is
   recorded in that harness's header: a case that read its expectations from the constant under
   test could not see the constant shrink; the ownership mutant was pointed at the wrong case and
   exposed a missing one (a `current_store` naming another tenant's store); and one case read green
   against pages made `noindex` because **`noindex, follow` contains `index, follow`** — a substring
   assertion satisfied by the exact misunderstanding the panel's wording exists to prevent.

   **WHAT IS STILL THE OWNER'S, narrowed rather than closed:** whether the PLATFORM may list a
   store the merchant has excluded (it does not), and whether the operator should get a moderation
   override. Neither blocks anything shipped.

   **AND THE PARAGRAPH BELOW IS KEPT AS A PROCESS NOTE, NOT AS AN OPEN ITEM.** Its "entry ready to
   paste" was for the question as originally framed — *may a store be excluded, and who decides* —
   which engineering has now answered and built. What is left for the package is the narrowed pair
   in the paragraph above (a platform override, and an operator moderation override), neither of
   which blocks anything shipped. The note on the ratcheted count is still exactly right and is why
   this lane lodges nothing itself.

   **Why it is not in `OWNER-DECISION-PACKAGE.md` yet, and this is a process note worth keeping:**
   the package's declared-decision count is ratcheted by
   `OwnerDecisionBriefQuotesMeasuredFiguresTest::test_the_brief_quotes_the_packages_own_declared_decided_and_open_counts`,
   so lodging an entry requires moving that figure in the brief — and a figure two lanes can move
   in the same hour is the integrator's to own, not a lane's. The entry is written out in full in
   this lane's report, ready to paste, and **no id is claimed here** so that nothing in this
   document points at a heading that does not exist.

## 9. Evidence

| file | cases |
|---|---|
| `tests/Unit/Seo/PublicLocalesTest` | 41 — the parse, the URL algebra, the alternate set, the gate, reachability both ways |
| `tests/Feature/Seo/MultilingualUrlBackwardCompatibilityTest` | 12 — the backward-compatibility proof |
| `tests/Feature/Seo/MultilingualLocaleResolutionTest` | 10 — all three resolvers, the gate, the cookie |
| `tests/Feature/Seo/MultilingualHreflangHeadTest` | 17 — the rendered head on both surfaces |
| `tests/Feature/Seo/PlatformSitemapIndexAndRobotsTest` | 17 — `robots.txt`, the index, both `<urlset>`s |
| `tests/Feature/Storefront/StorefrontSeoIndexingTest` | the case that pinned the old refusal, rewritten to pin the new contract |

Blocking gates, re-run on the settled tree after everything below: **`--testsuite=Unit` 8,464
passed, 0 failed, 1 skipped (117,997 assertions)** and **`--testsuite=Contract` 74 passed**. The
`Security` suite is 8,422 passed with **one** failure that is **not this slice's**: see §11.

Mutation and revert evidence: three mutants of `PublicLocales` (6, 6 and 7 cases killed); the
canonical locale reverted (4 cases); the hreflang emission reverted on both surfaces at once (13
cases); each of the three resolvers reverted individually (3, 1 and 1 cases, each a different one).
Every file restored by checksum afterwards.


## 10. Three blocking censuses had something to say, and one was right about code that should go

Added after §9's gates were first run, because the resolutions are part of the design rather than
paperwork.

1. **`UnescapedOutputCensusTest`** found the platform layout's `{!! … !!}` as the 2,355th raw print
   in `resources/views`, with no disposition. Three ways out existed and only one is honest.
   Declaring a "safe shape" for `PlatformSiteSeo`, or adding an inventory entry, would both have
   been **true** statements — every value went through `e()` — and both would have moved that
   census's five measured totals and the documents that quote them, for a print that did not need
   to be raw. Returning a `Htmlable` and printing it with `{{ }}` would have rendered the same
   markup while making the census **blind** to it, because `e()` returns a `Htmlable`'s markup
   unescaped; that is evading a ratchet, which is the one move CLAUDE.md names as out of bounds.
   So `PlatformSiteSeo` hands the layout **structured values** and the layout loops with `{{ }}`:
   no raw print, the escaping is Blade's own and visible in the template, and the census's totals
   are untouched because nothing was added to count. The storefront side was never a new site — its
   block is appended to a string the four layouts already print raw.
2. **`NoAccidentalDuplicateRouteDeclarationsTest`** saw `GET sitemap.xml` declared twice as a
   literal. Classified as the same prefix-blind false positive that file already records for
   `GET pricing`, with both anchors cited by controller method and route name — and the proof that
   it is benign is the *other* direction of that same file: "the set of duplicates in the built
   table is the measured one" stays green, so neither declaration takes the other's method+URI
   slot.
3. **`DocumentationCorpusLinkTest`** used `/robots.txt` as an acceptance fixture for *"a real file
   at the document root"*, so deleting `public/robots.txt` turned an acceptance case into a
   rejection case — which would have read as a regression in the link validator rather than as a
   consequence of this change. The validator resolves an **asset** by file existence under
   `public/` **by design** (its own neighbouring case measured that resolving an asset against the
   route table answers "no" for every asset there has ever been), so the instrument is right and
   the *example* was wrong: the fixture now names `favicon.ico`. Measured: the corpus links neither
   path, so no shipped article changed meaning.

## 11. One failing test on this branch is NOT this slice's, and it is reported rather than touched

`Sec26NoPrincipalSettingsBagTest::test_every_no_argument_caller_is_accounted_for` is **red at the
branch tip `2c9cf7423`, before this lane's first commit.** `app/Support/Appearance/PanelAppearance.php`
carries one no-argument `getAdminAllSetting()` call after comment stripping and the census's
declared map does not list it. Proven by replaying the census's own tokenizer-stripped grep against
`git show 2c9cf7423:app/Support/Appearance/PanelAppearance.php`, which answers **1**. Introduced by
`d63a9878d` (*GAP-663*), the same day, by another lane.

It is not fixed here because classifying that entry means deciding whether that call site can serve
the lowest-id merchant's settings to a principal who should not see them — which is the question the
census exists to force, and it belongs to whoever wrote the call.

**A note on how it was nearly misattributed.** The two census failures this slice *did* cause were
first observed in a `Security` run whose tree moved under it: the routes were declared while the
suite was running, so the analytics census printed `PASS` inline against the pre-edit tree and
`FAILED` in the end-of-run summary. That is CLAUDE.md's mixed-tree measurement in its own-edits
form rather than its merge form. Both were re-verified individually on the settled tree before being
believed, and the pre-existing one was traced to its commit rather than assumed.

---

## 12. 2026-12-06 — an `hreflang` that named a language the page was not in (lane I)

`J112`'s rule was *"a language version that is not really a version is worse than no tag"*, and §4's
head satisfied it for every surface this document measured. **One surface it did not measure can
hold a URL in two languages and content in one**, and that is the documentation centre:
`DocumentationLibrary::article()` falls back across locales on purpose, so an English-only article is
served — correctly, with a notice — at its Arabic address. `PublicLocales::alternates()` is
**route-shaped**: it knows a URL has two addressable forms and nothing about whether the corpus holds
both. So the `<head>` and the official sitemap both advertised `hreflang="ar"` for a page in English.

**Measured as a red test before anything was changed**, against a one-language fixture, because the
shipped corpus is paired and cannot exhibit it: 67 files in each locale with identical ids. That
pairing is now a premise assertion rather than a convention — the sitemap's own comment had been
relying on it in prose (*"the article ids are shared across the pair"*).

What changed, and it is small by design:

| | |
|---|---|
| `PublicLocales::alternates()` | takes an optional locale filter; `null` means every locale, which is what every other caller still passes |
| `DocumentationLibrary::localesHolding()` | the deliberate opposite of `article()` — **no fallback**, and `published()` rather than `all()`, so a DRAFT counterpart is not a language version |
| `PlatformSiteSeo::localesWithContent()` | answers `null` for every route but `platform.docs.article`, because every other official-site page is `__()` keys in both catalogues and the question does not arise |
| `PlatformSitemapController::official()` | entries became a `URL => locales` map, so each one's alternates are its own |

**A lone `x-default` is emitted as nothing**, since it names an address and claims no language — one
tag duplicating the canonical is the shape `J112` rejects.

**A category page is deliberately NOT filtered**, and the reason is the schema: `published()` already
drops a category with no published articles in a locale, so a category page that renders has content
in it.

**Evidence.** `tests/Feature/Seo/UntranslatedArticleLanguageVersionsTest` — 8 cases / 25 assertions,
including both directions through a real request and an unpublished-counterpart case.
`tests/Support/bin/mutate-mp01-untranslated-alternates.py` — 8 mutations, 0 survivors.
**One survived its first run and the lesson is reusable:** hardcoding the filter to `['en']` passed
every assertion, because the only Arabic-first case drove `alternates()` **directly with an array it
was handed** — a mechanism test cannot see the wiring. Closed by an Arabic-only fixture driven
through a page. §8's residual list is unchanged; this is a defect that list did not contain.
