<?php

namespace App\Support\Storefront;

use App\Models\Product;
use App\Models\Store;
use Illuminate\Http\Request;

/**
 * THE STOREFRONT'S CANONICAL URL, INDEXING DIRECTIVE AND STRUCTURED DATA.  GAP-117 / P03-MP-01.
 * =================================================================================================
 *
 * THE REQUIREMENT. The owner-approved Master Product Plan, Phase 03 section **03-B — تجربة العميل**
 * (customer experience), decision family `CUST-001`…`CUST-008`, last bullet — verbatim:
 *
 *     docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md:222
 *
 *         - تحسين SEO والفهرسة والأداء والصور والبيانات المنظمة.
 *
 *     "Improve SEO and INDEXING and PERFORMANCE and IMAGES and STRUCTURED DATA."
 *
 * Five obligations. Performance is `P03-E-02`/`GAP-112` and images belong with the theme work;
 * this class is SEO + indexing + structured data, which were never built, dispositioned or
 * reported. Measured before it existed: zero `rel=canonical`, zero `<meta name="robots">`, zero
 * `application/ld+json` and zero `schema.org` anywhere under `resources/views/` or `themes/`, and
 * no sitemap route anywhere.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE COMES FROM THE ROUTE, AND THAT IS THE WHOLE TENANCY CONTROL.
 *
 * CLAUDE.md: `getCurrentStore()` and `auth()->user()` read the DEFAULT (`web`) guard. Storefront
 * routes sit in the `web` group and the session cookie path is `/`, so a visitor who also holds a
 * merchant panel login is a populated web-guard principal on EVERY storefront request — other
 * merchants' storefronts included. Built from the guard, this class would have printed store A's
 * canonical URL and store A's organization name into store B's `<head>` for that visitor, and a
 * crawler would then have published it. `forRequest()` reads `storeSlug` off the matched route and
 * nothing else. The same trap cost GAP-118 a dedicated pair of tests one row earlier.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS DELIBERATELY DOES NOT DO, each a decision rather than an oversight:
 *
 *  - ~~**NO hreflang.**~~ **BUILT 2026-12-02 ON THE OWNER'S RULING, AND THE DEFERRAL'S REASONING
 *    WAS CORRECT ABOUT THE CODE AND WRONG ABOUT THE CONCLUSION.** It said: the language is a
 *    COOKIE (`LanguageController::changeLanquageStore()` is `Cookie::queue('LANGUAGE', …)`, a
 *    session write and `redirect()->back()`), there is no per-language URL, and "an hreflang
 *    annotation must name a distinct URL per language version, so with one URL serving both every
 *    alternate would point at the page itself". Every clause of that is still true of the code as
 *    it was. What followed from it was that giving the storefront a URL-level language dimension
 *    is an owner decision — which is right — and the owner then TOOK that decision and refused the
 *    close:
 *
 *        "Do not accept permanent single-language search visibility merely because the existing
 *         URL architecture is inconvenient. … PRESERVE EXISTING SHARED URLS AND USE A
 *         BACKWARD-COMPATIBLE URL STRATEGY."
 *
 *    The deferral had reasoned only about the option that moves every link (a path segment across
 *    ~75 routes plus a redirect policy). The ruling's constraint selects the ADDITIVE one instead:
 *    `App\Support\Seo\PublicLocales` gives every public page a second address, `?lang=<code>`, that
 *    did not exist before and that leaves the bare URL — its bytes, its handler and its canonical —
 *    exactly as it was. So the per-language URL the deferral correctly said was missing now exists
 *    without anything being moved.
 *
 *    `alternateUrls()` is the annotation and `canonicalUrl()` carries the locale, because the two
 *    controls contradicting each other was the other half of the deferral's warning and is the real
 *    trap. The annotation is only emitted on an indexable page, every `href` is distinct, and
 *    `MultilingualHreflangHeadTest::test_every_advertised_url_really_serves_the_language_it_is_advertised_as`
 *    FETCHES each advertised URL and reads the language out of what comes back — the only
 *    assertion that can tell a working annotation from a decorative one.
 *
 *  - ~~**NO `Product` structured data.**~~ **BUILT 2026-11-30, and the reason it was deferred was
 *    half right.** The deferral said: "a marked-up price that disagrees with the displayed one is
 *    a commercial misrepresentation rather than a markup bug … it needs the price to come from ONE
 *    place first." The hazard is real; the premise was not. The displayed price DOES come from one
 *    place — `front_end/hooks/product_price.blade.php` (**one copy**; no theme overrides it, and
 *    `Product::getProductPrice()` renders exactly that view) — and it is
 *    `Product::ProductPrice($slug, $id, $variant_id, $base)` over the hook's own two-branch choice
 *    of `$base`. So `productStructuredData()` calls the SAME method with the SAME base, and the
 *    agreement is ASSERTED rather than assumed:
 *    `StorefrontProductStructuredDataTest::test_the_marked_up_price_is_the_price_the_shop_displays`
 *    parses the figure out of the rendered `.product_final_price` and compares it. A change to the
 *    hook's branch reddens that test instead of silently publishing a different price. The money
 *    path itself is NOT touched — nothing in `product_price.blade.php`, `Product::ProductPrice()`
 *    or any controller changed — which is the other half of why this is safe to build here.
 *
 *    A **variant** product gets a `Product` node with **no `offers`**, because the hook's
 *    `variant_product != 0` arm renders a literal zero (the real figure arrives by AJAX once a
 *    variant is chosen). Marking up that zero, or a recomputed min/max range the first paint does
 *    not show, would be the very misrepresentation the deferral was protecting against.
 *
 *  - **NO `robots.txt` change.** `public/robots.txt` is the vendored allow-all and sits at the
 *    HOST root, shared by every tenant's storefront and by the platform's own website, so its
 *    contents (and the `Sitemap:` line that would make the per-store sitemaps discoverable
 *    without Search Console) are a platform-operator decision, not a per-store one.
 *
 * The census-trap sentinel `census-trap-name-in-a-comment-only` is in this comment on purpose:
 * `StorefrontSeoRouteCensusTest` proves the route census reads the ROUTER and not this file's
 * source text, because CLAUDE.md records six measured cases of a census satisfied — or broken —
 * by prose about the thing it measures.
 */
final class StorefrontSeo
{
    /**
     * Storefront pages that ARE a store's public content, so a crawler is invited in.
     *
     * Every name here is asserted to be a real storefront GET route by
     * `StorefrontSeoRouteCensusTest::test_every_indexable_route_is_a_storefront_get_page`.
     *
     * @var array<int,string>
     */
    public const INDEXABLE_ROUTES = [
        'landing_page',
        'page.product-list',
        'page.product',
        'collections',
        'collections.all',
        'brands.all',
        'page.about',
        'page.faq',
        'page.blog',
        'page.article',
        'page.contact_us',
        'privacy_page',
        'page.custom',
    ];

    /**
     * Storefront pages deliberately kept out of the index: per-visitor state (a basket, a
     * wishlist, an account), credential forms, checkout and gateway legs, JSON/partial endpoints
     * that are not pages at all, the error page, and search/filter result URLs — an unbounded
     * query-shaped URL space whose indexing is pure crawl waste.
     *
     * This list exists so that a route has to be RULED ON rather than merely absent: the default
     * for an unlisted route is `noindex` (see `robotsDirectiveFor`), and the census turns the
     * blocking Unit gate red until a new storefront route appears in one list or the other.
     *
     * @var array<int,string>
     */
    public const WITHHELD_ROUTES = [
        // per-visitor state
        'page.cart',
        'cart.list.sidebar',
        'wishlist',
        'delete.wishlist',
        'reward.list',
        // `marketing.membership.show` is per-CUSTOMER rather than per-visitor, which is a stronger
        // reason for the same verdict: `MembershipController@show` resolves the signed-in shopper
        // first and renders that one customer's tier and point balance, so there is no page here
        // for a crawler to have. Withheld on the same ground as `reward.list` beside it, and the
        // route is classified rather than left out -- an unclassified storefront GET is what
        // `StorefrontSeoRouteCensusTest` refuses, and it refused this one on 2026-12-13.
        'marketing.membership.show',
        // credentials
        'customer.login',
        'customer.register',
        'customer.password.request',
        'customer.password.reset',
        'customer.password.otp.form',
        'customer.password.otp.reset.form',
        // account
        'my-account.index',
        'my-account.create',
        // GAP-268. `my-account.show`, `my-account.edit`, `my-account.update` and
        // `my-account.destroy` WERE HERE and are gone, because the routes are gone:
        // `AccountProfileController` never defined any of those four methods, so each was an
        // HTTP 500 for a signed-in shopper and the resource is now `->only(['index', 'create',
        // 'store'])` (routes/customer.php). `show` and `edit` were the two that had been
        // classified; `update` and `destroy` are not GET routes and were never in this census.
        // Removing them is not a relaxation -- `test_no_classified_route_name_is_stale` REQUIRES
        // it, and failed on exactly these two names until they were deleted.
        'address',
        'address-form',
        'edit.address.form',
        'delete.addressbook',
        'order',
        'order.details',
        'order.page.filter',
        'order.return.list',
        /*
         * `P04-RET-03` -- the two account PAGES added for `order.return.list` and `reward.list`,
         * which until then were JSON fragments with no document to open them from. Withheld for
         * the same reason as `order` and `my-account.index` two lines up: a signed-in shopper's own
         * returns, exchanges and reward balance are per-visitor state behind
         * `EnsureCustomerAuthenticated`, so a crawler gets a login redirect and indexing the URL
         * would publish nothing but that.
         */
        'returns',
        'rewards',
        'order.refund',
        'customer.order',
        'support.ticket',
        'add.support.ticket',
        'get.support.ticket',
        'reply.support.ticket',
        'destroy.ticket',
        'paid.download',
        'marketing.preferences.show',
        'marketing.unsubscribe.show',
        // checkout and gateway legs
        'checkout',
        'payment.process',
        'paymentlist',
        'additionalnote',
        'order.complete',
        'order.get.authorizenet.status',
        'product-order.pay.with.nmi',
        'store.payment.cinetpay',
        'store.payment.cinetpay.return',
        'store.payment.easebuzz',
        'store.payment.paiementpro',
        'store.payment.status',
        'store.get.Powertranz.status',
        /*
         * AN UNPUBLISHED THEME DRAFT. `theme-draft/{storeSlug}/{version}/preview` renders the
         * storefront layout for a version the merchant has NOT published, so this block runs on it
         * — and indexing it would publish a store's unreleased design and split its canonical.
         * Found by the route census, not by reading: its URI does not BEGIN with the slug, so the
         * census's first derivation (first segment is a parameter) missed it. That is the whole
         * argument for keying the census on the `storeSlug` parameter instead.
         */
        'theme.draft.preview',
        // search, filters and other non-pages
        'search.product',
        'product.page.filter',
        'blogs.filter.view',
        'question',
        'more_question',
        'track.order',
        'theme.404',
        // machine-readable, so the robots meta never renders for it anyway
        'storefront.sitemap',
    ];

    /**
     * Routes whose content really is split across pages, so `?page=N` is part of the URL's
     * identity and must survive into the canonical.
     *
     * Measured, not guessed: `HomeController::product_page` ends in `->paginate(12)` (line 1377)
     * and `HomeController::blog_page` in `->paginate(6)` (line 1221). `collections.all` and
     * `brands.all` are the same `product_page` action under different URIs. Google's guidance is
     * that a paginated page self-canonicalises; collapsing page 2 onto page 1 would ask a crawler
     * to discard every product after the twelfth.
     *
     * @var array<int,string>
     */
    public const PAGINATED_ROUTES = [
        'page.product-list',
        'collections.all',
        'brands.all',
        'page.blog',
    ];

    /**
     * The sitemaps spec's per-document ceiling: 50,000 URLs.
     *
     * "A sitemap INDEX is not built" stood here until 2026-12-05 and was stale: `GET /sitemap.xml`
     * has been a `<sitemapindex>` over every active store since the `J113` ruling was built. What
     * is still true is narrower and is what the sentence should have said — a per-store document
     * past this cap is TRUNCATED rather than PAGED, so the overflow is simply not listed.
     * `StorefrontVisibility::isTruncated()` now tells the merchant when that is happening to them.
     */
    public const SITEMAP_MAX_URLS = 50000;

    private function __construct(
        private readonly Store $store,
        private readonly ?string $routeName,
        /** @var array<string,mixed> */
        private readonly array $routeParameters,
        private readonly ?int $page,
        /**
         * The locale THE URL NAMES, or null when it names none.
         *
         * IT COMES FROM THE URL AND NOT FROM `app()->getLocale()`, and the difference is the whole
         * reason it is a constructor argument rather than a call in `canonicalUrl()`. The resolved
         * locale also follows the visitor's `LANGUAGE` cookie, so a canonical built from it would
         * DIFFER BETWEEN TWO VISITORS ON THE SAME URL — one page with two canonicals, which is the
         * one thing a canonical cannot survive. Keyed on the URL, the canonical is a function of
         * the address and the store and of nothing about who is asking.
         */
        private readonly ?string $addressedLocale,
    ) {
    }

    /**
     * The SEO facts for a storefront request, or null when this is not one.
     *
     * Null rather than a default is deliberate: a console render, a panel page or any view that
     * happens to match the storefront layout's composer patterns must emit NOTHING, because a
     * canonical URL or an organization block naming the wrong store is worse than none at all.
     */
    public static function forRequest(?Request $request = null): ?self
    {
        $request ??= request();
        $route = $request?->route();

        if ($route === null) {
            return null;
        }

        // THE ROUTE, NOT THE GUARD. See the class docblock.
        $slug = $route->parameter('storeSlug');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $store = Store::where('slug', $slug)->first();

        if (! $store) {
            return null;
        }

        return new self(
            $store,
            $route->getName(),
            $route->parameters(),
            self::pageNumberOf($request),
            \App\Support\Seo\PublicLocales::forRequest($request)
        );
    }

    /**
     * Which language this store's BARE URL serves.
     *
     * `PublicLocales::effectiveDefault()` is `ThemeLanguage`'s own steps 3 and 4, expressed once:
     * the store's `default_language`, then the platform default. Not restated here, because the
     * canonical, the alternate set and the three locale resolvers must agree about which locale
     * needs no parameter — and CLAUDE.md records what a duplicated rule costs.
     */
    public function defaultLocale(): string
    {
        return \App\Support\Seo\PublicLocales::effectiveDefault($this->store->default_language);
    }

    /** The markup for the current request, or '' when there is nothing to say. */
    public static function markupForCurrentRequest(): string
    {
        return self::forRequest()?->render() ?? '';
    }

    /**
     * FAIL CLOSED. An unclassified or unnamed route is withheld, because a new private page
     * silently entering the search index is the expensive direction of this mistake. The other
     * direction — a new content page silently never indexed — is caught by
     * `StorefrontSeoRouteCensusTest`, which reddens the blocking Unit gate instead.
     *
     * `follow` is kept in both verdicts: a withheld page's LINKS are still worth following, and
     * `nofollow` on a basket page would cut the crawler off from whatever the basket links to.
     */
    public static function robotsDirectiveFor(?string $routeName, bool $storeIsActive): string
    {
        if ($routeName !== null && $storeIsActive && in_array($routeName, self::INDEXABLE_ROUTES, true)) {
            return 'index, follow';
        }

        return 'noindex, follow';
    }

    /**
     * `?page=N` when, and only when, N is a page number.
     *
     * `FILTER_VALIDATE_INT` and not `is_numeric`: the tenancy skill records that `is_numeric`
     * accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to 5, so neither agrees
     * with the other. Here the consequence is only a wrong canonical, but the parse is the same
     * one and there is no reason to use the loose test.
     */
    private static function pageNumberOf(Request $request): ?int
    {
        $raw = $request->query('page');

        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }

        $page = filter_var($raw, FILTER_VALIDATE_INT);

        return ($page !== false && $page > 1) ? $page : null;
    }

    /**
     * The one URL that represents this page.
     *
     * Built from the route NAME and its parameters rather than echoed from `url()->current()`,
     * which matters in two measured ways:
     *
     *  1. THE SLUG IS NORMALISED TO `stores.slug`. `Store::where('slug', $raw)` runs under the
     *     column's collation, which is case-insensitive on MySQL (`utf8mb4_*_ci`) and for ASCII
     *     on SQLite — so `/SEO-STORE-A/home` resolves the same store and renders the same page as
     *     `/seo-store-a/home`. Two URLs, one page: exactly the duplicate-content split a
     *     canonical exists to collapse. Echoing the request would have preserved it.
     *  2. EVERY QUERY PARAMETER IS DROPPED except a validated `page`. `utm_*`, `fbclid`, `gclid`
     *     and the storefront's own filter parameters do not change which page this is.
     *
     * It also keeps the canonical in agreement with the `og:url` that `metaKeywordSetting()`
     * already emits through `route('landing_page', $slug)`; a canonical that disagreed with the
     * page's own og:url is its own defect.
     *
     * Null when the route cannot be rebuilt (an unnamed route, or one whose parameters no longer
     * satisfy `route()`), because a wrong canonical is worse than none.
     */
    public function canonicalUrl(): ?string
    {
        $url = $this->urlWithoutLocale();

        if ($url === null) {
            return null;
        }

        /*
         * THE LOCALE, WHEN THE URL NAMES ONE.  `P03-MP-01(a)`, the owner's ruling on `J112`.
         *
         * `J112`'s objection to the locale parameter was that *"a parameter-only variant is
         * routinely treated as the same page"* — which is true precisely while the canonical
         * collapses it. Before this block the canonical dropped EVERY query parameter but a
         * validated `page`, so `?lang=ar` would have been told its canonical is the English URL
         * and the `hreflang` annotation naming it would have contradicted the canonical on the
         * very same page. Two controls disagreeing is worse than either being absent.
         *
         * THE EARLY RETURN IS LOAD-BEARING, not a micro-optimisation: when the URL names no
         * locale the canonical is returned with its bytes untouched, so every URL that exists
         * today keeps the exact canonical it had before this work. That is the property
         * `MultilingualUrlBackwardCompatibilityTest::test_the_bare_urls_canonical_is_what_it_was_before_this_work`
         * asserts, and routing the string through a parse-and-rebuild would have put it at the
         * mercy of `http_build_query`'s encoding choices for no gain.
         */
        if ($this->addressedLocale === null) {
            return $url;
        }

        return \App\Support\Seo\PublicLocales::withLocale(
            $url,
            $this->addressedLocale,
            $this->defaultLocale()
        );
    }

    /**
     * THIS PAGE'S URL IDENTITY WITH NO LOCALE ON IT — the address that existed before this work,
     * and the one every language version is derived from.
     *
     * Separated from `canonicalUrl()` so the alternate set and the canonical cannot disagree about
     * what "this page" is: both start here, and `PublicLocales::alternates()` adds the locale to
     * exactly the string `canonicalUrl()` would have returned for the default language.
     */
    private function urlWithoutLocale(): ?string
    {
        if ($this->routeName === null) {
            return null;
        }

        $parameters = $this->routeParameters;
        $parameters['storeSlug'] = $this->store->slug;

        try {
            $url = route($this->routeName, $parameters);
        } catch (\Throwable) {
            return null;
        }

        if ($this->page !== null && in_array($this->routeName, self::PAGINATED_ROUTES, true)) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'page=' . $this->page;
        }

        return $url;
    }

    /**
     * EVERY LANGUAGE VERSION OF THIS PAGE, keyed by the `hreflang` value that names it.
     * `P03-MP-01(a)`, the owner's ruling on `J112`.
     *
     * ONLY ON AN INDEXABLE PAGE, which is the rule the `Organization` block already follows: a
     * page a crawler is told to ignore has no language versions worth announcing, and annotating
     * one would put the block on the one surface a crawler is told not to read.
     *
     * THE SET IS A FUNCTION OF THE URL AND THE STORE AND OF NOTHING ELSE. Not of
     * `app()->getLocale()`, which follows the visitor's `LANGUAGE` cookie — a set built from that
     * would publish a different annotation to different fetchers of one URL, and an `hreflang`
     * annotation has to be reciprocal to be read at all. Asserted by
     * `MultilingualHreflangHeadTest::test_the_visitors_cookie_does_not_change_the_published_set`
     * and `::test_every_language_version_of_a_page_publishes_the_same_set`.
     *
     * @return array<string,string>
     */
    public function alternateUrls(): array
    {
        if (! $this->isIndexable()) {
            return [];
        }

        $url = $this->urlWithoutLocale();

        if ($url === null) {
            return [];
        }

        return \App\Support\Seo\PublicLocales::alternates($url, $this->defaultLocale());
    }

    /**
     * The product this request is about, or null when it is not a product page.
     *
     * `where('store_id', …)` IS THE WHOLE TENANCY CONTROL AND NOTHING ELSE IS.  CLAUDE.md:
     * `Product` carries `StoreScope` and is **absent from `config/tenancy.php`'s
     * `scoped_models`**, so `StoreScope::isActiveFor()` short-circuits and the scope adds NO
     * predicate for any principal — while `getGlobalScopes()` still answers `[StoreScope]`, which
     * is why checking *that* asks the wrong question. A bare `Product::where('slug', …)->first()`
     * here would have published store A's product name, price and availability inside store B's
     * `<head>` the moment two stores shared a product slug, and a crawler would then have
     * republished it. The same scope hole is the S19 cross-tenant stock drain.
     *
     * The slug comes from the ROUTE parameter, the store from `forRequest()`'s route parameter —
     * neither from the guard, and neither from request input.
     *
     * Memoised with a sentinel rather than `?? null`, so a page whose product does not exist does
     * not re-query on every caller (`robotsDirective()` and `render()` both ask).
     */
    private bool $productResolved = false;

    private ?Product $resolvedProduct = null;

    private function product(): ?Product
    {
        if ($this->productResolved) {
            return $this->resolvedProduct;
        }

        $this->productResolved = true;

        if ($this->routeName !== 'page.product') {
            return null;
        }

        $slug = $this->routeParameters['product_slug'] ?? null;

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $this->resolvedProduct = Product::where('slug', $slug)
            ->where('store_id', $this->store->id)
            ->first();

        return $this->resolvedProduct;
    }

    /**
     * A product page is only this store's public content while the product itself is.
     *
     * MEASURED: `HomeController::product_detail()` resolves its product with
     * `where('slug', …)->where('store_id', …)` and **no `status` predicate**, so an UNPUBLISHED
     * product keeps a live, publicly reachable detail page — which `page.product`'s membership of
     * `INDEXABLE_ROUTES` was serving as `index, follow`. `SitemapController` filters `status = 1`,
     * so the two halves of the same feature disagreed: the sitemap withheld the URL while the page
     * invited the crawler in. A merchant who unpublishes a product has withdrawn it from their
     * shop, and a search engine that goes on publishing it is the product contradicting them.
     *
     * `product_type` is the same argument. EVERY host storefront listing filters it to null
     * (`HomeController`'s product_page, search and category reads, and `SitemapController` with
     * them); `product_detail` does not, so module-owned kinds are reachable by direct URL only. A
     * robots directive must claim what the shop claims.
     *
     * THIS CHANGES NO QUERY. It is deliberately not a `status` predicate on the read: that read is
     * one of the 26 the open `J36` owner decision covers (`CUST-003`), and an order already placed
     * must still resolve its product after the merchant unpublishes it. One meta attribute moves.
     *
     * A MISSING product is withheld too: `product_detail` answers `redirect()->back()` for one,
     * and a redirect that has been followed renders some other page — which must not be canonical
     * or indexed under this URL.
     *
     * `=== null` AND NOT `empty()`, matching the storefront's own `where('product_type', null)`,
     * which compiles to `is null` and does NOT match the empty STRING. `SitemapController`'s own
     * header records the consequence: the ImportExport module writes `'' `for a product with no
     * declared type, so such a product is already invisible on the shop's own list and absent from
     * the sitemap. Indexing it here would be the one surface claiming a product the shop hides.
     * Both behaviours are inherited, not introduced, and are recorded rather than diverged from.
     */
    private function productPageIsPublicContent(): bool
    {
        $product = $this->product();

        return $product !== null
            && (int) $product->status === 1
            && $product->product_type === null;
    }

    public function robotsDirective(): string
    {
        $storeIsActive = (int) $this->store->is_active === 1;

        if ($this->routeName === 'page.product' && ! $this->productPageIsPublicContent()) {
            return 'noindex, follow';
        }

        return self::robotsDirectiveFor($this->routeName, $storeIsActive);
    }

    public function isIndexable(): bool
    {
        return $this->robotsDirective() === 'index, follow';
    }

    /**
     * The "البيانات المنظمة" half: who this shop is and what this site is, in schema.org terms.
     *
     * Only on an indexable page — a page withheld from the index has no reason to describe itself
     * to a crawler, and emitting it there would be the only place the block appeared on a page a
     * crawler is told to ignore.
     *
     * TWO NODES IN ONE `@graph`, AND THAT IS A DIFFERENT DECISION FROM THE `Product` BLOCK'S.
     * `productStructuredData()` is emitted as a SEPARATE `<script>` deliberately, so that one
     * malformed product cannot take the store's own block down with it. These two cannot fail
     * independently of each other — both are built from `$this->store` and from nothing else — and
     * putting them in one graph buys the thing two floating nodes cannot express: `WebSite`
     * `publisher` referencing the `Organization` by `@id`, which is the relationship a crawler
     * actually reads. One block also keeps every existing `assertCount(1, …)` premise on the
     * non-product surfaces measuring what it was written to measure.
     *
     * `logo` is deliberately absent from the `Organization`: the only per-store image the product
     * stores for this purpose is the merchant's SEO `metaimage`, which is a social share card and
     * not an organization logo, and misusing it would publish a wrong claim about the brand.
     *
     * NO `potentialAction` / `SearchAction` ON THE `WebSite`, AND IT WAS MEASURED RATHER THAN
     * ASSUMED. A `SearchAction` names a URL template a crawler may send a searcher to, so it needs
     * a landable results PAGE. This storefront has none: `search.product`
     * (`HomeController::search_products`) reads `$request->product` and answers
     * `response()->json($return)` — a typeahead endpoint, not a page — and `page.product-list`
     * (`product_page`) reads no search term at all. Claiming the action would hand a crawler a URL
     * that returns JSON to a human, which is the same class of wrong claim this file already
     * refuses for `aggregateRating` and `sku`. If a results page is ever built, this is the one
     * place to add it.
     *
     * `inLanguage` IS DERIVED FROM `alternateUrls()` AND NOT RESTATED. The languages this node
     * claims and the `hreflang` set the same page advertises have to be the same answer, and
     * CLAUDE.md records what a duplicated rule costs. That also inherits `alternates()`'s
     * fail-closed behaviour for free: a store whose `default_language` is not a well-formed
     * language tag advertises no alternates, so this node claims no languages rather than claiming
     * a junk one.
     *
     * @return array<string,mixed>|null
     */
    public function structuredData(): ?array
    {
        if (! $this->isIndexable()) {
            return null;
        }

        $home = route('landing_page', $this->store->slug);
        $name = (string) $this->store->name;

        $organisation = [
            '@type' => 'Organization',
            '@id' => $home . '#organization',
            'name' => $name,
            'url' => $home,
        ];

        $site = [
            '@type' => 'WebSite',
            '@id' => $home . '#website',
            'name' => $name,
            'url' => $home,
            'publisher' => ['@id' => $home . '#organization'],
        ];

        $languages = array_values(array_diff(array_keys($this->alternateUrls()), ['x-default']));

        if ($languages !== []) {
            $site['inLanguage'] = $languages;
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => [$organisation, $site],
        ];
    }

    /**
     * THE JSON-LD BLOCK IS A SCRIPT BODY, WHICH IS A DIFFERENT SINK FROM AN ATTRIBUTE.
     *
     * `e()` — the escaping GAP-118 put on the neighbouring `<meta>` values one row earlier — is
     * the WRONG tool inside `<script>`: the HTML parser does not decode entities there, so an
     * HTML-escaped `</script>` would reach the JSON parser as the literal text `&lt;/script&gt;`
     * (invalid data), while a RAW `</script>` in a store's name would close the element and spill
     * the remainder into the document as markup. `stores.name` is merchant-supplied through three
     * writers (`User::slugs()`, `AppSettingController::ThemeSettings()` and the Flutter store-settings
     * update), so this is reachable input and not a hypothetical.
     *
     * `JSON_HEX_TAG` is the load-bearing flag: it encodes `<` and `>` as `<` / `>`,
     * which is valid JSON that decodes back to the original string and that no HTML parser can
     * read as a tag, a comment opener or a script-data escape. `JSON_HEX_AMP|APOS|QUOT` are
     * defence in depth. `JSON_UNESCAPED_UNICODE` keeps Arabic store names legible rather than
     * turning every letter into an escape; it is safe precisely because `<` is already hexed.
     */
    private function structuredDataJson(): ?string
    {
        $data = $this->structuredData();

        if ($data === null) {
            return null;
        }

        return self::jsonFor($data);
    }

    /**
     * One structured-data node, encoded for a `<script>` body. See `structuredDataJson()`'s
     * docblock for why each flag is here; this is that encoder, reached by both node builders so
     * the `Product` block cannot be given weaker escaping than the `Organization` one.
     *
     * @param array<string,mixed> $data
     */
    private static function jsonFor(array $data): ?string
    {
        $json = json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        return $json === false ? null : $json;
    }

    /**
     * THE "STRUCTURED DATA" HALF FOR THE THING THE SHOP SELLS.  P03-MP-01.
     *
     * Only on an indexable product page, which — see `productPageIsPublicContent()` — means a
     * product that exists, in this store, published, and of the kind the shop's own list shows.
     *
     * THE PRICE IS THE SAME CALL THE PAGE MAKES, NOT A SECOND COMPUTATION OF IT.
     * `front_end/hooks/product_price.blade.php` is the single copy that renders every storefront
     * price (`Product::getProductPrice()` renders exactly that view; no theme overrides it —
     * measured). Its final figure is `Product::ProductPrice($slug, $id, $variant_id, $base)`, and
     * `$base` is its own two-branch choice:
     *
     *     is_sale_enable set and true                     ->  sale_price ?? price
     *     sale_price non-empty AND sale_price < price     ->  sale_price
     *     otherwise                                       ->  price
     *
     * `basePriceFor()` is that ladder and nothing else, and the agreement is ASSERTED by
     * `StorefrontProductStructuredDataTest::test_the_marked_up_price_is_the_price_the_shop_displays`,
     * which parses the number out of the rendered `.product_final_price`. Tax, flash sales and
     * currency conversion are inside `ProductPrice()`, so none of that is duplicated here — which
     * is precisely the "one source of truth" condition `GAP-117` set before this block could ship.
     *
     * NO `offers` FOR A VARIANT PRODUCT. The hook's `variant_product != 0` arm renders a literal
     * zero; the real figure arrives by AJAX when a shopper picks a variant. A crawler reading the
     * first paint sees no price, so the markup claims none. An `AggregateOffer` built from the
     * `product_variants` min/max would be a price the page does not show.
     *
     * NO `aggregateRating` AND NO `review`. `products.average_rating` is a column a merchant's own
     * data writes to and nothing here can establish that it summarises genuine reviews; Google's
     * policy requires the rating to be visible on the page, and the detail view's rating block is
     * COMMENTED OUT in `front_end/pages/product-detail.blade.php`. A review snippet is the single
     * most abused rich result and is not worth claiming on an unverified column.
     *
     * NO `sku`, `gtin` OR `brand`. `products` has no SKU column that is populated for ordinary
     * products, and a wrong identifier is worse than an absent one.
     *
     * @return array<string,mixed>|null
     */
    public function productStructuredData(): ?array
    {
        if ($this->routeName !== 'page.product' || ! $this->isIndexable()) {
            return null;
        }

        $product = $this->product();

        if ($product === null) {
            return null;
        }

        $node = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => (string) $product->name,
            'url' => $this->canonicalUrl() ?? route('page.product', [$this->store->slug, $product->slug]),
        ];

        $description = trim(strip_tags((string) ($product->description ?? '')));

        if ($description !== '') {
            $node['description'] = mb_substr($description, 0, 500);
        }

        /* A variant product's first paint shows no price, so no offer is claimed. */
        if ((int) ($product->variant_product ?? 0) !== 0) {
            return $node;
        }

        /*
         * `PRICE-002` / `GAP-186` — THE JSON-LD OFFER HONOURS THE STORE-WIDE PRICE LIST.
         *
         * The `basePriceFor()` call below passes a NON-EMPTY 4th arg, which bypasses
         * `Product::ProductPrice()`'s price-list gate, so without this the meta/JSON-LD offer would
         * advertise the base price while the cart charges the list price. A JSON-LD offer is a PUBLIC,
         * potentially-cacheable price for crawlers, so it must carry the STORE-WIDE list and never one
         * shopper's segment rate — `AUDIENCE_STORE_WIDE` forces that. When a store-wide list governs
         * this (already non-variant) line, price it through the identical engine path with no base
         * override, consistent with the POS till; otherwise the existing `basePriceFor()` call runs
         * byte-for-byte.
         */
        $price = \App\Support\Commerce\PriceListReader::storeWideApplies((int) $this->store->id, (int) $product->id)
            ? Product::ProductPrice(
                $this->store->slug,
                $product->id,
                $product->variant_id ?? 0,
                0,
                Product::AUDIENCE_STORE_WIDE
            )
            : Product::ProductPrice(
                $this->store->slug,
                $product->id,
                $product->variant_id ?? 0,
                self::basePriceFor($product)
            );

        if (! is_numeric($price)) {
            return $node;
        }

        $node['offers'] = [
            '@type' => 'Offer',
            'url' => $node['url'],
            'priceCurrency' => $this->currencyCode(),
            'price' => number_format((float) $price, 2, '.', ''),
            'availability' => $this->availabilityFor($product),
        ];

        return $node;
    }

    /**
     * The hook view's own choice of base price, copied as a ladder rather than re-derived.
     *
     * `is_sale_enable` is NOT a column: `Product::productSalesTag()` decorates list rows with it,
     * and `isset()` is therefore the hook's own test and is kept as such. On the detail page the
     * controller passes an undecorated model, so the second branch is the live one — which is why
     * the test drives both a sale-priced and a sale-free product.
     */
    private static function basePriceFor(Product $product): float
    {
        if (isset($product->is_sale_enable) && $product->is_sale_enable == true) {
            return (float) ($product->sale_price ?? $product->price);
        }

        if (! empty($product->sale_price) && $product->sale_price < $product->price) {
            return (float) $product->sale_price;
        }

        return (float) $product->price;
    }

    /**
     * Availability, mirroring the ONE condition the page itself prints.
     *
     * `front_end/pages/product-detail.blade.php` shows "Out of Stock" for
     * `track_stock == 0 && stock_status == 'out_of_stock'` and the in-stock block otherwise. The
     * markup follows that exactly: a crawler reading `InStock` off a page that says the opposite
     * would be reading a contradiction, and `products.product_stock` is not what the page consults
     * on this branch.
     */
    private function availabilityFor(Product $product): string
    {
        $outOfStock = (int) ($product->track_stock ?? 0) === 0
            && (string) ($product->stock_status ?? '') === 'out_of_stock';

        return $outOfStock ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock';
    }

    /**
     * The store's own ISO currency code.
     *
     * `defult_currancy` (the vendored spelling) is the key every money formatter in this
     * application reads, via `getAdminAllSetting(null, $store_id)`; its documented default is
     * `USD`. A hard-coded code here would mark up a Syrian store's prices as dollars.
     */
    private function currencyCode(): string
    {
        $settings = getAdminAllSetting(null, $this->store->id);
        $code = strtoupper(trim((string) ($settings['defult_currancy'] ?? '')));

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : 'USD';
    }

    /**
     * The `<head>` block, printed by `metaKeywordSetting()` — the only seam called by all FOUR
     * copies of `front_end/layouts/app.blade.php`.
     *
     * `e()` on the two attribute values. `route()` percent-encodes, so neither can currently
     * carry a quote, but an unescaped interpolation into a single- or double-quoted attribute is
     * the exact shape of the defect GAP-118 found in the function this output is appended to, and
     * relying on a caller's encoding is how that one survived.
     */
    public function render(): string
    {
        $lines = [];

        $canonical = $this->canonicalUrl();

        if ($canonical !== null) {
            $lines[] = '<link rel="canonical" href="' . e($canonical) . '">';
        }

        /* THE LANGUAGE VERSIONS. `e()` on both attributes for the same reason the canonical has it:
           `route()` percent-encodes, so neither can currently carry a quote, but an unescaped
           interpolation into a quoted attribute is the exact shape of the defect GAP-118 found in
           the function this output is appended to, and relying on a caller's encoding is how that
           one survived. */
        foreach ($this->alternateUrls() as $hreflang => $href) {
            $lines[] = '<link rel="alternate" hreflang="' . e($hreflang) . '" href="' . e($href) . '">';
        }

        $lines[] = '<meta name="robots" content="' . e($this->robotsDirective()) . '">';

        $json = $this->structuredDataJson();

        if ($json !== null) {
            $lines[] = '<script type="application/ld+json">' . $json . '</script>';
        }

        /* A SECOND BLOCK RATHER THAN AN `@graph`. Both are valid and crawlers read either, but a
           separate element means the `Organization` node on a product page is byte-identical to
           the one on every other page — so a single malformed `Product` node cannot take the
           store's own block down with it, and the existing `assertCount(1, …)` premises on the
           non-product surfaces keep measuring what they were written to measure. */
        $productJson = ($node = $this->productStructuredData()) === null ? null : self::jsonFor($node);

        if ($productJson !== null) {
            $lines[] = '<script type="application/ld+json">' . $productJson . '</script>';
        }

        return "\n" . implode("\n", $lines) . "\n";
    }
}
