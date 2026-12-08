{{--
    SEARCH ENGINE VISIBILITY — the merchant-facing half of `P03-MP-01` / `GAP-117`.
    =============================================================================================

    That row's engineering remainder read "no merchant-facing surface". Everything the platform
    publishes about a store -- its sitemap, its `robots` verdict, its language versions -- was
    invisible to the merchant who owns it, and two of those fail SILENTLY:

      - the sitemap is discoverable by SUBMISSION, and the URL to submit appeared nowhere;
      - a deactivated store serves a working shop at HTTP 200 with `noindex` on every page, because
        `ActiveTheme`'s `abort('403')` is commented out -- measured;
      - a `default_language` that is not a well-formed language tag publishes NO language versions
        at all, by design (`PublicLocales::alternates()` fails closed), and the settings form that
        writes that column validates nothing.

    EVERY FIGURE COMES FROM `$ssVisibility` (`App\Support\Storefront\StorefrontVisibility`), which
    derives all of them from the classes that build the real document. Nothing here recomputes a
    count, a URL or a verdict: a panel with its own `where()` clauses would tell the merchant
    something the crawler does not see, which is the duplicated-figure hazard CLAUDE.md records.

    IT WAS READ-ONLY ON PURPOSE, AND IT IS STILL READ-ONLY FOR EVERY FACT IT WAS WRITTEN FOR. The
    original rule stands and is worth keeping in the reader's hands: each fact above is a
    consequence of a setting the merchant already controls somewhere else -- the store's active
    flag, its language, its catalogue -- so a second control for any of THOSE would be a second
    source of truth. The panel explains; the existing screens decide.

    ONE CONTROL WAS ADDED ON 2026-12-06 AND IT IS THE EXCEPTION THAT PROVES THE RULE: the platform
    store directory (`P03-MP-01` §8 bullet 8). No other screen decides it, because before this it
    was not decidable at all -- every active store was listed in `GET /sitemap.xml` and the bullet
    recorded the honest cost, that the ROSTER of the platform's merchants is enumerable in one
    request. So this is the FIRST control for that fact rather than a second one, which is the
    distinction the paragraph above was really making. The decision, and why it needed no migration
    and no owner authorisation, is on `App\Support\Storefront\StorefrontDirectoryListing`.

    THE MUTED CLASS IS `.ss-muted`, NOT `ss-text-muted`. The first draft of this file used the
    second, which does not exist in `store-syria-ds.css` -- a class name pretending to be a rule,
    so the breakdown would simply have rendered at body colour. Found by
    `tests/Unit/Ui/MutedTextClassExistsTest`, a repository-wide census, in a full `--testsuite=Unit`
    run and by nothing in this slice's own test selection; that test exists because the same
    invented name measured 1.1:1 in dark mode on another screen.

    RTL: no physical-direction utility is used. The two layout classes are `.ss-deflist` (a grid)
    and `.ss-alert`, both of which the design system already mirrors, and every value that is a URL
    carries `dir="ltr"` so an Arabic page does not reorder the parts of an address -- a URL is not
    Arabic text and a bidirectional reordering of one makes it unreadable and uncopyable.
--}}
@php
    $ssCounts = $ssVisibility->publishedCounts();
    $ssCountLabels = [
        'pages' => __('Store pages'),
        'categories' => __('Categories'),
        'products' => __('Products'),
        'articles' => __('Articles'),
        'custom_pages' => __('Custom pages'),
    ];
@endphp

<div class="ss-card mt-4" id="storefront_visibility">
    <div class="ss-card__header">
        <div class="ss-page-header__text">
            <h2 class="ss-card__title">{{ __('Search Engine Visibility') }}</h2>
            <p class="ss-card__subtitle">
                {{ __('What a search engine can currently see of your storefront.') }}
            </p>
        </div>
    </div>

    <div class="ss-card__body">
        {{-- 1. INDEXING. The badge never carries the meaning alone: the word beside it says the
             same thing, because colour is not available to every reader. --}}
        <h3 class="ss-h6">{{ __('Indexing') }}</h3>

        @if ($ssVisibility->isIndexable())
            <p>
                <span class="ss-badge ss-badge--success">{{ __('Indexable') }}</span>
                {{ __('Search engines are allowed to list your storefront pages.') }}
            </p>
        @else
            <div class="ss-alert ss-alert--warning" role="alert">
                <svg class="ss-alert__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                     stroke-linejoin="round" aria-hidden="true" focusable="false">
                    <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                    <line x1="12" y1="9" x2="12" y2="13"></line>
                    <line x1="12" y1="17" x2="12.01" y2="17"></line>
                </svg>
                <div class="ss-alert__content">
                    <p class="ss-alert__title">{{ __('Your storefront is not being indexed.') }}</p>
                    <p class="ss-alert__body">
                        {{ __('Your store is not active, so every page asks search engines not to list it. Your shop still opens normally, which is why this is easy to miss.') }}
                    </p>
                </div>
            </div>
        @endif

        <dl class="ss-deflist mt-3">
            <dt class="ss-deflist__key">{{ __('Robots directive') }}</dt>
            <dd class="ss-deflist__val"><code dir="ltr">{{ $ssVisibility->robotsDirective() }}</code></dd>
        </dl>

        {{-- 2. THE SITEMAP, and the URL to submit. --}}
        <h3 class="ss-h6 mt-4">{{ __('Sitemap') }}</h3>

        <p>{{ __('Submit this address to a search engine so it can find your pages:') }}</p>

        <dl class="ss-deflist">
            <dt class="ss-deflist__key">{{ __('Your sitemap') }}</dt>
            <dd class="ss-deflist__val">
                <a class="ss-link" dir="ltr" href="{{ $ssVisibility->sitemapUrl() }}"
                   target="_blank" rel="noopener noreferrer">{{ $ssVisibility->sitemapUrl() }}</a>
            </dd>

            <dt class="ss-deflist__key">{{ __('URLs published') }}</dt>
            <dd class="ss-deflist__val">
                {{ $ssVisibility->publishedTotal() }}
                <span class="ss-muted">
                    @foreach ($ssCountLabels as $ssKind => $ssLabel)
                        {{ $ssLabel }}: {{ $ssCounts[$ssKind] ?? 0 }}@if (! $loop->last),@endif
                    @endforeach
                </span>
            </dd>

            <dt class="ss-deflist__key">{{ __('Platform robots file') }}</dt>
            <dd class="ss-deflist__val">
                <a class="ss-link" dir="ltr" href="{{ $ssVisibility->robotsUrl() }}"
                   target="_blank" rel="noopener noreferrer">{{ $ssVisibility->robotsUrl() }}</a>
            </dd>

            <dt class="ss-deflist__key">{{ __('Platform sitemap index') }}</dt>
            <dd class="ss-deflist__val">
                <a class="ss-link" dir="ltr" href="{{ $ssVisibility->sitemapIndexUrl() }}"
                   target="_blank" rel="noopener noreferrer">{{ $ssVisibility->sitemapIndexUrl() }}</a>
            </dd>
        </dl>

        @if ($ssVisibility->isTruncated())
            <div class="ss-alert ss-alert--warning mt-3" role="alert">
                <svg class="ss-alert__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                     stroke-linejoin="round" aria-hidden="true" focusable="false">
                    <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                    <line x1="12" y1="9" x2="12" y2="13"></line>
                    <line x1="12" y1="17" x2="12.01" y2="17"></line>
                </svg>
                <div class="ss-alert__content">
                    <p class="ss-alert__body">
                        {{ __('Your sitemap is full, so :count of your URLs are not listed in it. One sitemap can hold :cap addresses.', ['count' => $ssVisibility->truncatedCount(), 'cap' => $ssVisibility->cap()]) }}
                    </p>
                </div>
            </div>
        @endif

        {{-- 2b. THE PLATFORM STORE DIRECTORY -- the one control on this panel.

             THE WORDING IS THE FEATURE. A merchant reading "do not list my shop" will assume it
             hides their shop from search engines, and it does not: it removes the store from the
             platform's `<sitemapindex>` and NOTHING else. Their own sitemap goes on answering (they
             may have submitted that address directly, and 404ing it would break their submission)
             and every page keeps its `robots` verdict, which the indexing section above states.
             Both halves are asserted by `PlatformDirectoryListingTest`, and both are said here in
             words rather than implied by a toggle's label.

             A HIDDEN `0` PRECEDES THE SWITCH, which is why this is its own small form and not a
             field on the tab's main `meta-seo.settings` post: an unchecked checkbox posts NOTHING,
             so through a blanket "write every posted name" handler the OFF state would have been
             unexpressible. The two inputs share a name and the later one wins in PHP, so the door
             always receives a boolean. --}}
        <h3 class="ss-h6 mt-4">{{ __('Platform store directory') }}</h3>

        @if ($ssVisibility->isListedInPlatformDirectory())
            <p>
                <span class="ss-badge ss-badge--success">{{ __('Listed') }}</span>
                {{ __('Your shop appears in the platform store directory, which search engines read to discover it.') }}
            </p>
        @else
            <p>
                {{-- NO `ss-badge--neutral` MODIFIER EXISTS. The base `.ss-badge` already paints
                     `--ss-neutral-bg` / `--ss-neutral-fg`, so a modifier here would have been an invented
                     class name -- the exact hazard this panel's header records costing a 1.1:1 reading in
                     dark mode. Checked against `store-syria-ds.css`, which carries success, warning,
                     danger, info and brand and no neutral. --}}
                <span class="ss-badge">{{ __('Not listed') }}</span>
                {{ __('Your shop does not appear in the platform store directory.') }}
            </p>
        @endif

        <p class="ss-muted">
            {{ __('This only controls the shared list of shops the platform publishes. Your own sitemap address above keeps working, and your pages are still allowed in search results — so this does not hide your shop.') }}
        </p>

        <form method="POST" action="{{ route('storefront.directory.listing') }}" class="mt-3">
            @csrf
            <input type="hidden" name="store_sitemap_listed" value="0">

            <x-ss.switch
                name="store_sitemap_listed"
                id="store_sitemap_listed"
                :label="__('List my shop in the platform store directory')"
                :checked="$ssVisibility->isListedInPlatformDirectory()" />

            <div class="mt-3">
                <button type="submit" class="ss-btn ss-btn--secondary">{{ __('Save directory choice') }}</button>
            </div>
        </form>

        {{-- 3. LANGUAGE VERSIONS. The silent failure the panel exists for. --}}
        <h3 class="ss-h6 mt-4">{{ __('Language versions') }}</h3>

        @if ($ssVisibility->publishesLanguageVersions())
            <p>
                {{ __('Your storefront tells search engines about these language versions. The address without a language is the one your shop already uses.') }}
            </p>

            <dl class="ss-deflist">
                @foreach ($ssVisibility->languageVersions() as $ssLocale => $ssUrl)
                    <dt class="ss-deflist__key"><span dir="ltr">{{ $ssLocale }}</span></dt>
                    <dd class="ss-deflist__val">
                        <a class="ss-link" dir="ltr" href="{{ $ssUrl }}"
                           target="_blank" rel="noopener noreferrer">{{ $ssUrl }}</a>
                    </dd>
                @endforeach
            </dl>
        @else
            <div class="ss-alert ss-alert--warning" role="alert">
                <svg class="ss-alert__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                     stroke-linejoin="round" aria-hidden="true" focusable="false">
                    <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                    <line x1="12" y1="9" x2="12" y2="13"></line>
                    <line x1="12" y1="17" x2="12.01" y2="17"></line>
                </svg>
                <div class="ss-alert__content">
                    <p class="ss-alert__title">{{ __('No language versions are being published.') }}</p>
                    <p class="ss-alert__body">
                        {{ __('Your store language is saved as ":language", which search engines cannot read as a language. Until it is a language code such as "ar" or "en", neither language version of your shop is announced to them.', ['language' => $ssVisibility->storedLanguage()]) }}
                    </p>
                </div>
            </div>
        @endif
    </div>
</div>
