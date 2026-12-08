<?php

namespace App\Support\Storefront;

use App\Models\Blog;
use App\Models\Page;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Http\Request;

/**
 * WHAT THIS PARTICULAR STOREFRONT PAGE IS ABOUT.  `P03-MP-01`, the per-page limb.
 * =================================================================================================
 *
 * THE REQUIREMENT. The owner-approved Master Product Plan, Phase 03 section `03-B` — تجربة العميل,
 * decision family `CUST-001`…`CUST-008`, last bullet (`master-plan/
 * MASTER-PRODUCT-PLAN-v1.0-BASE.md:222`): *"تحسين SEO والفهرسة والأداء والصور والبيانات المنظمة"* —
 * improve SEO, indexing, performance, images and structured data. `GAP-117` built the canonical
 * URL, the robots directive and the two JSON-LD nodes; `GAP-118` / `P03-MP-02` wired the merchant's
 * STORE-WIDE SEO meta into the `<head>`. Neither built the per-PAGE half, which is where almost all
 * of a shop's search text actually lives.
 *
 * MEASURED BEFORE THIS CLASS EXISTED, on a real rendered page of a real store:
 *
 *   * `<title>` is `yield('page-title')` in all four copies of `front_end/layouts/app.blade.php`,
 *     and every storefront view sets a STATIC generic string into it. So the detail page of every
 *     product of every store on the platform titled itself `Products`; the listing the same; home
 *     `Home Page`; the blog `Blog Page`; collections `Collections Page`. **The store's own name
 *     appeared in no `<title>` on the entire storefront**, which is the single most-read line of a
 *     search result.
 *   * `og:url` and `twitter:url` were `route('landing_page', $slug)` on EVERY page, because `$slug`
 *     was the only argument the layout passed. A shopper sharing a product link published the
 *     shop's front door instead of the product — a share that goes to the wrong place.
 *   * `og:type` was the literal `website` on a product page.
 *   * `<meta name="description">` was the store's one configured description on every page of the
 *     catalogue, and the product's own text reached nothing.
 *   * `pages.page_meta_title`, `page_meta_description` and `page_meta_keywords` are COLLECTED from
 *     the merchant — `resources/views/page/{create,edit}.blade.php` label them Meta Title / Meta
 *     Description / Meta Keywords and `PageController::store()` / `::update()` write all three —
 *     and were read back by NOTHING. That is `GAP-118`'s defect shape exactly, one level down.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RULE, AND IT IS DELIBERATELY NARROW.
 *
 * The store's configured meta remains the DEFAULT for every page. `P03-MP-02` asserts that on
 * twelve pages and not one of those assertions moves: a page with no subject of its own goes on
 * carrying the store's title and description exactly as before. What changes is that a page WITH a
 * subject — a product, a blog article, a merchant-written CMS page — carries that subject's own
 * title, description, share image and `og:type`; that `og:url` is this page's URL rather than the
 * shop's front door; and that the `<title>` ELEMENT names the page and the store on every page,
 * because there a generic string was the only thing that ever existed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE COMES FROM THE ROUTE AND THE SUBJECT CARRIES AN EXPLICIT `store_id`. THAT IS THE WHOLE
 * TENANCY CONTROL AND NOTHING ELSE IS.
 *
 * CLAUDE.md: `Product` and `Category` carry `StoreScope` and are ABSENT from
 * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the
 * scope adds **no predicate for any principal** — while `getGlobalScopes()` still answers
 * `[StoreScope]`, which is why checking *that* asks the wrong question. `Page` and `Blog` have no
 * scope at all. So a subject resolved by slug alone would publish store A's product name, its
 * description and its image inside store B's `<head>` the moment two stores shared a slug — and a
 * crawler would then republish it. Two stores both having `shipping`, `about-us` or a product
 * called the same thing is the ORDINARY case here, not an exotic one: `HomeController::customPage()`
 * carries its own header recording that the missing `store_id` predicate on exactly that table was
 * a live cross-tenant leak.
 *
 * AND NOT FROM THE GUARD. `getCurrentStore()` and `auth()->user()` read the DEFAULT (`web`) guard;
 * storefront routes sit in the `web` group with a session cookie path of `/`, so a visitor who also
 * holds a merchant panel login is a populated web-guard principal on EVERY storefront request,
 * other merchants' storefronts included. `forRequest()` reads `storeSlug` off the matched route and
 * nothing else, which is the same control `StorefrontSeo` and `ViewServiceProvider`'s composer use.
 *
 * NOTHING HERE READS REQUEST INPUT. The subject's identity is a ROUTE parameter in every case. A
 * predicate built from `$request->whatever` would only compare the caller's own two values, which
 * CLAUDE.md records as having produced four separate defects.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PAGE URL IS NOT RECOMPUTED HERE. It is `StorefrontSeo::canonicalUrl()`, delegated rather than
 * restated, so the `og:url` a shopper shares and the `rel=canonical` a crawler reads cannot
 * disagree about what this page's address is — including the locale that `P03-MP-01(a)`'s
 * `?lang=` parameter puts on it. Two controls expressing the same rule in two places is how the
 * canonical and the `hreflang` annotation nearly shipped contradicting each other.
 *
 * ESCAPING IS THE CALLER'S, AND IT ALREADY EXISTS. Every value returned from this class is
 * merchant-written free text that ends up inside a quoted HTML attribute or an element's text.
 * `metaKeywordSetting()` runs `e()` over each of its values (`GAP-118` added it after a stored
 * apostrophe put an event handler on three elements), and `storefrontPageTitle()` is printed with
 * `{{ }}`. This class returns PLAIN TEXT and never markup, so there is exactly one escaping site
 * per sink and no value reaches a sink unescaped.
 */
final class StorefrontPageMeta
{
    /**
     * `og:type` by route: a product page is a product, an article is an article, everything else is
     * the site. Not a free-text map — the three values are Open Graph's own vocabulary.
     */
    private const OG_TYPE_BY_ROUTE = [
        'page.product' => 'product',
        'page.article' => 'article',
    ];

    /** A description tag longer than this is truncated by every consumer; so truncate it here. */
    public const MAX_DESCRIPTION = 160;

    private function __construct(
        private readonly Store $store,
        private readonly ?string $routeName,
        /** @var array<string,mixed> */
        private readonly array $routeParameters,
        private readonly ?StorefrontSeo $seo,
    ) {
    }

    /**
     * The per-page facts for a storefront request, or null when this is not one.
     *
     * Null rather than a default, for the same reason `StorefrontSeo::forRequest()` answers null: a
     * console render, a panel page, or any view that happens to match the storefront layout's
     * composer patterns must emit nothing, because a title naming the wrong store is worse than a
     * generic one.
     */
    /**
     * ONE RESOLUTION PER REQUEST, and the memo is not a micro-optimisation.
     *
     * Three sinks ask for these facts on every storefront render -- `storefrontPageTitle()` for the
     * `<title>`, `metaKeywordSetting()` for the twelve meta values, and
     * `extraMarkupForCurrentRequest()` for the keywords tag -- and each resolution is a `stores`
     * read, a `StorefrontSeo` (another `stores` read) and a subject read. Unmemoised that is six
     * extra queries in the `<head>` of every page of every store, on a phase whose own plan bullet
     * names PERFORMANCE beside SEO (`P03-E-02` / `GAP-112`). Measured as 2 rather than 6 with this
     * in place.
     *
     * A `WeakMap` and not a plain static: the key is the Request object, so the entry disappears
     * with the request and a long-lived process (a test run makes thousands) cannot accumulate
     * them or -- worse -- serve one request's store to another's render, which is the shape of
     * every cross-tenant defect in this file's docblock. `spl_object_id` would not do: ids are
     * reused after collection.
     *
     * @var \WeakMap<Request, array{0: self|null}>|null
     */
    private static ?\WeakMap $memo = null;

    public static function forRequest(?Request $request = null): ?self
    {
        $request ??= request();

        if (! $request instanceof Request) {
            return null;
        }

        self::$memo ??= new \WeakMap();

        /* The entry is a one-element ARRAY so that a memoised `null` -- every panel page, every
         * console render -- is distinguishable from "not yet asked". */
        if (isset(self::$memo[$request])) {
            return self::$memo[$request][0];
        }

        $resolved = self::resolve($request);
        self::$memo[$request] = [$resolved];

        return $resolved;
    }

    private static function resolve(Request $request): ?self
    {
        $route = $request->route();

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
            StorefrontSeo::forRequest($request),
        );
    }

    /** Memoised: `documentTitle()`, the three meta accessors and `ogType()` all ask. */
    private bool $subjectResolved = false;

    /** @var array<string,string|null>|null {title, description, image, keywords} */
    private ?array $subject = null;

    /**
     * WHAT THIS PAGE IS ABOUT, or null when the page has no subject of its own.
     *
     * Each arm carries `where('store_id', …)` against the store the ROUTE named. That predicate is
     * the tenancy control; see the class docblock for why no scope supplies one.
     *
     * Deliberately NOT a `status`/`page_status` relaxation and not a new read of anything: each arm
     * repeats the predicate its own storefront handler already uses, so this class can never name a
     * subject the page itself would not serve. `product_detail` has no `status` predicate (one of
     * the 26 reads the open `J36` decision covers, so it is not changed here) and
     * `StorefrontSeo::productPageIsPublicContent()` already answers `noindex` for an unpublished
     * one — a page a crawler is told to ignore still has a title for the shopper looking at it.
     *
     * @return array<string,string|null>|null
     */
    private function subject(): ?array
    {
        if ($this->subjectResolved) {
            return $this->subject;
        }

        $this->subjectResolved = true;

        $this->subject = match ($this->routeName) {
            'page.product' => $this->productSubject(),
            'page.article' => $this->articleSubject(),
            'page.custom'  => $this->customPageSubject(),
            default        => null,
        };

        return $this->subject;
    }

    /** @return array<string,string|null>|null */
    private function productSubject(): ?array
    {
        $slug = $this->routeParameters['product_slug'] ?? null;

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $product = Product::where('slug', $slug)
            ->where('store_id', $this->store->id)
            ->first();

        if ($product === null) {
            return null;
        }

        /* `description` is the long body and `detail` the short one; the storefront detail page
         * shows both. Either is a better description of this page than the store's one-liner, and
         * null for both leaves the store's value in place rather than emitting an empty tag. */
        $text = self::plainText((string) ($product->description ?? '')) !== null
            ? (string) $product->description
            : (string) ($product->detail ?? '');

        return [
            'title'       => self::plainText((string) $product->name),
            'description' => self::summarise($text),
            'image'       => self::absoluteImage($product->cover_image_path ?? null),
            'keywords'    => null,
        ];
    }

    /** @return array<string,string|null>|null */
    private function articleSubject(): ?array
    {
        $slug = $this->routeParameters['slug'] ?? null;

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $article = Blog::where('slug', $slug)
            ->where('store_id', $this->store->id)
            ->first();

        if ($article === null) {
            return null;
        }

        return [
            'title'       => self::plainText((string) $article->title),
            'description' => self::summarise((string) ($article->short_description ?? $article->content ?? '')),
            'image'       => self::absoluteImage($article->cover_image_path ?? null),
            'keywords'    => null,
        ];
    }

    /**
     * THE MERCHANT-WRITTEN ONE, and the reason this limb needed no new column.
     *
     * `pages` already has `page_meta_title`, `page_meta_description` and `page_meta_keywords`; the
     * merchant fills all three in on `page/create` and `page/edit`, `PageController` stores them,
     * and nothing read them. `page_status = 1` matches `customPage()`'s own predicate exactly: an
     * unpublished page 404s, so naming one here would describe a page that does not serve.
     *
     * The merchant's meta title wins over `page_name`, which is the navigation label; falling back
     * to `page_name` means a merchant who filled in no SEO field still gets their own page's name
     * rather than a generic string.
     *
     * @return array<string,string|null>|null
     */
    private function customPageSubject(): ?array
    {
        $slug = $this->routeParameters['page_slug'] ?? null;

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $page = Page::where('page_slug', $slug)
            ->where('store_id', $this->store->id)
            ->where('page_status', 1)
            ->first();

        if ($page === null) {
            return null;
        }

        return [
            'title'       => self::plainText((string) ($page->page_meta_title ?? ''))
                ?? self::plainText((string) ($page->page_name ?? '')),
            'description' => self::summarise((string) ($page->page_meta_description ?? '')),
            'image'       => null,
            'keywords'    => self::plainText((string) ($page->page_meta_keywords ?? '')),
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // what the sinks ask for
    // ---------------------------------------------------------------------------------------------

    /**
     * THE `<title>` ELEMENT'S TEXT.
     *
     * `$sectionTitle` is whatever the view put in its `page-title` section — a static generic
     * string in every storefront view, which is why it is a FALLBACK here and not the answer. The
     * order is: this page's subject, then the view's own label, then the store's configured SEO
     * title, then the store's name; and the store's name is appended unless it is already in there,
     * so `Aleppo Soap House` does not become `Aleppo Soap House | Aleppo Soap House`.
     *
     * NEVER EMPTY. An empty `<title>` is worse than a generic one, and a store that has configured
     * nothing must still get its own name — so the store name is the last resort on both halves.
     */
    public function documentTitle(?string $sectionTitle = null): string
    {
        $subject = $this->subject();

        $head = ($subject['title'] ?? null)
            ?? self::plainText((string) $sectionTitle)
            ?? $this->storeSeoTitle()
            ?? $this->storeName();

        $storeName = $this->storeName();

        if ($storeName === null || $head === $storeName || mb_stripos($head, $storeName) !== false) {
            return $head;
        }

        return $head . ' | ' . $storeName;
    }

    /** This page's own title for the meta tags, or null to keep the store's configured one. */
    public function metaTitle(): ?string
    {
        return $this->subject()['title'] ?? null;
    }

    /** This page's own description, or null to keep the store's configured one. */
    public function metaDescription(): ?string
    {
        return $this->subject()['description'] ?? null;
    }

    /** This page's own share image as an absolute URL, or null to keep the store's. */
    public function metaImage(): ?string
    {
        return $this->subject()['image'] ?? null;
    }

    /** The merchant's own keywords for this page, or null when the page has none. */
    public function metaKeywords(): ?string
    {
        return $this->subject()['keywords'] ?? null;
    }

    /** `product`, `article`, or `website` for everything else. Open Graph's own vocabulary. */
    public function ogType(): string
    {
        if ($this->subject() === null) {
            return 'website';
        }

        return self::OG_TYPE_BY_ROUTE[$this->routeName] ?? 'website';
    }

    /**
     * THIS PAGE'S URL — delegated to `StorefrontSeo::canonicalUrl()` and never recomputed, so the
     * address a shopper shares is the address a crawler is told is canonical, locale parameter
     * included. Null only when that cannot be built, and the caller then keeps its own value.
     */
    public function pageUrl(): ?string
    {
        return $this->seo?->canonicalUrl();
    }

    /**
     * The extra `<meta>` the twelve-tag helper does not have a slot for.
     *
     * Emitted HERE rather than inside `metaKeywordSetting()` on purpose: that function's output is
     * asserted at exactly twelve `<meta>` elements by `MetaKeywordSettingEscapingTest`, whose
     * cases call it directly with no request, and adding a thirteenth unconditionally would have
     * moved a count that test exists to hold. A keywords tag only ever appears on a page whose
     * merchant wrote keywords for it.
     */
    public static function extraMarkupForCurrentRequest(): string
    {
        $keywords = self::forRequest()?->metaKeywords();

        if ($keywords === null) {
            return '';
        }

        return "\n" . '<meta name="keywords" content="' . e($keywords) . '">' . "\n";
    }

    // ---------------------------------------------------------------------------------------------
    // the store's own fallbacks
    // ---------------------------------------------------------------------------------------------

    private function storeName(): ?string
    {
        return self::plainText((string) ($this->store->name ?? ''));
    }

    /**
     * The merchant's configured SEO title for the whole store, read against THE STORE THE ROUTE
     * NAMED. `Utility::GetValueByName($name)` with no store id defaults to `getCurrentStore()`,
     * which answers for a signed-in merchant's OWN store on every storefront request — the trap
     * `GAP-118` documents at the composer. The id is passed explicitly for that reason.
     */
    private function storeSeoTitle(): ?string
    {
        $value = \App\Models\Utility::GetValueByName('metakeyword', $this->store->id);

        return is_scalar($value) ? self::plainText((string) $value) : null;
    }

    // ---------------------------------------------------------------------------------------------
    // text handling. Everything in here is merchant-written and arrives as stored HTML.
    // ---------------------------------------------------------------------------------------------

    /**
     * Plain text, or null when there is none.
     *
     * `html_entity_decode` BEFORE `strip_tags`, and the order matters: a stored `&lt;b&gt;` is not
     * a tag until it is decoded, and a title that still carries `&amp;amp;` would be double-encoded
     * by the caller's `e()`. Arabic codepoints are untouched by either (`ENT_QUOTES | ENT_HTML5`
     * with UTF-8).
     *
     * Whitespace is collapsed because a `page-title` section is Blade output and arrives with the
     * view's own newlines and indentation around it, and `<title>\n    Products\n  </title>` is
     * not the same string as `Products` to any assertion or any crawler.
     */
    private static function plainText(string $raw): ?string
    {
        $text = strip_tags(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    /**
     * A description: plain text, truncated at a word boundary.
     *
     * `mb_*` throughout. An Arabic description cut with `substr` splits a UTF-8 sequence and the
     * attribute then carries a replacement character; and the ceiling is a count of CHARACTERS,
     * because that is what a search result truncates.
     */
    private static function summarise(string $raw): ?string
    {
        $text = self::plainText($raw);

        if ($text === null) {
            return null;
        }

        if (mb_strlen($text) <= self::MAX_DESCRIPTION) {
            return $text;
        }

        $cut = mb_substr($text, 0, self::MAX_DESCRIPTION);
        $lastSpace = mb_strrpos($cut, ' ');

        /* Only break on a space if one is reasonably near the end; a script with no spaces in that
         * window (or one very long word) keeps the hard cut rather than losing most of the text. */
        if ($lastSpace !== false && $lastSpace > (int) (self::MAX_DESCRIPTION * 0.6)) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }

        return rtrim($cut, " \t\n\r\0\x0B.,;:") . '…';
    }

    /**
     * A stored image path as an absolute URL, or null.
     *
     * ABSOLUTE, because `og:image` and `twitter:image` are read OFF-SITE where a relative path
     * resolves against nothing — the same reason `ViewServiceProvider` runs the store's `metaimage`
     * through `get_file()`. That helper ends in `catch (\Throwable) { return ''; }`, a reachable
     * state when the operator has selected remote storage with an unset key, so '' is normalised to
     * null and the store's own image stands in rather than an empty attribute.
     */
    private static function absoluteImage(mixed $path): ?string
    {
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        try {
            $resolved = get_file($path);
        } catch (\Throwable) {
            return null;
        }

        return is_string($resolved) && trim($resolved) !== '' ? $resolved : null;
    }
}
