<?php

namespace App\Support\Storefront;

use App\Models\Store;
use App\Support\Seo\PublicLocales;

/**
 * WHAT A SEARCH ENGINE CAN SEE OF ONE STORE, IN TERMS A MERCHANT CAN ACT ON.
 * =================================================================================================
 *
 * `P03-MP-01` / `GAP-117`. The SEO and indexing halves of the owner-approved Phase 03 bullet at
 * `master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md:222` were built with one gap named in the row's own
 * engineering remainder and left open: **"no merchant-facing surface"**. Everything the platform
 * now publishes about a store — its canonical URLs, its `robots` verdict, its sitemap, its
 * `hreflang` annotations — was invisible to the merchant who owns the store, in a product whose
 * SEO settings tab offered a meta title, keywords, a description and an image and nothing else.
 *
 * THAT IS NOT A COSMETIC GAP, AND TWO OF THE FOUR FACTS BELOW FAIL SILENTLY BY DESIGN:
 *
 *  - **The sitemap is discoverable by SUBMISSION.** `GAP-117`'s own cell says so. The URL a
 *    merchant must paste into Search Console appeared nowhere in the product.
 *  - **A deactivated store serves its whole storefront at HTTP 200 and `noindex` on every page.**
 *    Measured: `ActiveTheme`'s `abort('403')` is commented out. So a merchant whose store is
 *    deactivated sees a working shop and is dropped from the index with no symptom they can see.
 *  - **A `default_language` that is not a well-formed language tag publishes NO language versions
 *    at all.** `PublicLocales::alternates()` fails closed, on purpose — an `hreflang` that is not a
 *    language tag makes a crawler discard the whole annotation — and its own docblock records that
 *    the merchant's settings form assigns `$request->default_language` to the column "with no
 *    validation and no allowlist anywhere on that path". Before this panel, that cost the store
 *    both of its language versions "in the quiet direction where nothing fails and nobody is told".
 *  - **The document is capped, not paged**, at `StorefrontSeo::SITEMAP_MAX_URLS`. A catalogue past
 *    the cap is truncated, which is the safe failure and is still a fact the merchant should know.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY FIGURE IS DERIVED, NONE IS RESTATED. This class computes nothing of its own: the verdict
 * comes from `StorefrontSeo::robotsDirectiveFor()`, the counts from
 * `StorefrontSitemapContents` (the same predicates the document is built from), the language
 * ladder from `PublicLocales::effectiveDefault()` and the annotation set from
 * `PublicLocales::alternates()`. A panel that re-derived any of them would be a second copy of a
 * figure, which is the hazard CLAUDE.md records — and here it would be a second copy that tells the
 * merchant something the crawler does not see.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE IS HANDED IN, NEVER RESOLVED HERE.
 *
 * CLAUDE.md: `getCurrentStore()` and `auth()->user()` read the DEFAULT (`web`) guard. For a panel
 * screen that is the right source and the caller uses it; for anything on the storefront it answers
 * for the merchant's OWN store on a request to somebody else's shop. Keeping the resolution at the
 * call site means this class cannot be the thing that gets it wrong, and `Store` is not a scoped
 * model (`config/tenancy.php`), so there is no global scope to fall back on either.
 */
final class StorefrontVisibility
{
    /**
     * `$cap` IS A SEAM, NOT A FEATURE. It defaults to the production ceiling and production never
     * passes it. It exists because the truncation facts below are otherwise unassertable: proving
     * that `isTruncated()` ever answers true, or that the counts honour the cap, needs more rows
     * than `StorefrontSeo::SITEMAP_MAX_URLS`, and manufacturing fifty thousand of them in a fixture
     * is the kind of evidence that costs more than it proves. A mutation that swapped
     * `publishedCounts()` for `availableCounts()` survived the whole battery until this existed,
     * because the two are equal for every store below the cap.
     */
    private function __construct(
        private readonly Store $store,
        private readonly ?int $cap = null,
    ) {
    }

    public static function for(Store $store, ?int $cap = null): self
    {
        return new self($store, $cap);
    }

    /** The store this summary is about, so a view can name it rather than assume it. */
    public function store(): Store
    {
        return $this->store;
    }

    // ---------------------------------------------------------------------------------------------
    // indexing
    // ---------------------------------------------------------------------------------------------

    /**
     * Is this store's content indexable at all?
     *
     * `landing_page` IS THE PROBE AND THE CHOICE MATTERS: it is the store's own home page and is in
     * `StorefrontSeo::INDEXABLE_ROUTES`, so the only thing that can turn its verdict to `noindex`
     * is the store being inactive. Probing a withheld route (a basket, the checkout) would answer
     * `noindex` for a perfectly healthy store, and probing nothing at all would mean restating the
     * rule here instead of asking the class that owns it.
     */
    public function isIndexable(): bool
    {
        return StorefrontSeo::robotsDirectiveFor('landing_page', (bool) $this->store->is_active)
            === 'index, follow';
    }

    /** The `robots` directive the store's own pages carry, verbatim, so the panel quotes rather than paraphrases. */
    public function robotsDirective(): string
    {
        return StorefrontSeo::robotsDirectiveFor('landing_page', (bool) $this->store->is_active);
    }

    // ---------------------------------------------------------------------------------------------
    // the sitemap
    // ---------------------------------------------------------------------------------------------

    /** The absolute URL a merchant submits to a search engine. */
    public function sitemapUrl(): string
    {
        return route(StorefrontSitemapRoute::NAME, $this->store->slug);
    }

    /**
     * The host-root `robots.txt`, which carries the `Sitemap:` line naming the platform index.
     *
     * It is the platform's, not the store's — one file shared by every tenant and by the official
     * site — which is why the panel shows it as information rather than as something to edit.
     */
    public function robotsUrl(): string
    {
        return route(\App\Http\Controllers\Seo\PlatformSitemapController::ROBOTS_NAME);
    }

    /**
     * The `<sitemapindex>` that lists every active store.
     *
     * "this one included" stood here until 2026-12-06 and is no longer unconditional: a store that
     * asked not to appear in the directory is absent from it. {@see isListedInPlatformDirectory()}.
     */
    public function sitemapIndexUrl(): string
    {
        return route(\App\Http\Controllers\Seo\PlatformSitemapController::INDEX_NAME);
    }

    /**
     * Is this store listed in the platform's public store directory?  `P03-MP-01` §8 bullet 8.
     *
     * DERIVED, NOT RESTATED — the same discipline as every other figure on this panel. The answer
     * comes from `StorefrontDirectoryListing`, which is also what
     * `PlatformSitemapController::activeStores()` reads, so the panel cannot tell a merchant
     * something the published document does not say.
     */
    public function isListedInPlatformDirectory(): bool
    {
        return StorefrontDirectoryListing::isListed((int) $this->store->id);
    }

    /**
     * How many URLs the document publishes, by content kind.
     *
     * @return array<string,int>
     */
    public function publishedCounts(): array
    {
        return StorefrontSitemapContents::publishedCounts($this->store, $this->cap);
    }

    public function publishedTotal(): int
    {
        return array_sum($this->publishedCounts());
    }

    /**
     * Is any content being left out of the document because of the per-document cap?
     *
     * Compared against what the store HAS rather than against the cap, so the answer is "some of
     * your content is not listed" and not "you are near a limit".
     */
    public function isTruncated(): bool
    {
        return array_sum(StorefrontSitemapContents::availableCounts($this->store))
            > $this->publishedTotal();
    }

    /** How many URLs are missing from the document. */
    public function truncatedCount(): int
    {
        return max(
            0,
            array_sum(StorefrontSitemapContents::availableCounts($this->store)) - $this->publishedTotal()
        );
    }

    public function cap(): int
    {
        return StorefrontSitemapContents::cap($this->cap);
    }

    // ---------------------------------------------------------------------------------------------
    // language versions
    // ---------------------------------------------------------------------------------------------

    /** The raw setting, so the merchant is shown what they actually stored rather than its effect. */
    public function storedLanguage(): string
    {
        return (string) ($this->store->default_language ?? '');
    }

    /** Which language the store's BARE URL serves — the platform ladder, not a second copy of it. */
    public function defaultLocale(): string
    {
        return PublicLocales::effectiveDefault($this->store->default_language);
    }

    /**
     * Are language versions being published for this store?
     *
     * False is the silent failure this panel exists to make visible: `alternates()` returns the
     * EMPTY SET for a default that is not a well-formed language tag, so the store loses both of
     * its language versions and nothing anywhere says so.
     */
    public function publishesLanguageVersions(): bool
    {
        return $this->languageVersions() !== [];
    }

    /**
     * Every language version of the store's home page, keyed by its `hreflang` value.
     *
     * Built from `alternates()` itself rather than from `LOCALES`, so what the panel lists is
     * exactly what the `<head>` and every sitemap entry advertise — including the `x-default`
     * entry, and including the empty set when the annotation is withheld.
     *
     * @return array<string,string>
     */
    public function languageVersions(): array
    {
        return PublicLocales::alternates(
            route('landing_page', $this->store->slug),
            $this->defaultLocale()
        );
    }
}
