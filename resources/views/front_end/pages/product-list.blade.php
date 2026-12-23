@extends('front_end.layouts.app')
@section('page-title')
{{ __('Products') }}
@endsection

@section('content')
@if ($themeSettings['product_list_banner_status'] && $themeSettings['product_list_banner_status'] == '1')
<!-- Common Banner Section -->
<section class="banner-section relative lg:py-16 py-10 bg-cover bg-center" style="background-image: url('{{ get_file($themeSettings['product_list_banner_image'] ?? '') }}');">
    <div class="md:container w-full mx-auto px-4">
    <div class="text-center relative z-[2]">
        <h2 class="text-[26px] sm:text-4xl lg:text-5xl font-bold mb-4 capitalize">{{ $themeSettings['product_list_banner_title'] ?? __('Product List') }}</h2>
    </div>
    </div>
</section>
@endif
<section class="py-10 lg:py-20">
    <div class="md:container w-full mx-auto px-4">
        <div class="flex flex-col lg:flex-row gap-5 xl:gap-8">
            <!-- Sidebar Filters -->
            <div id="mobile-filter"
                class="fixed top-0 left-0 w-80 max-w-full h-full lg:z-0 z-[31] transform -translate-x-full transition-transform duration-300 ease-in-out lg:relative lg:translate-x-0 lg:w-1/4 lg:h-auto lg:sticky lg:top-10">

                <div class="bg-white p-4 md:p-6 lg:rounded-lg border lg:h-auto h-full overflow-y-auto">
                    <div class="flex justify-between items-center mb-4 md:mb-6 border-b pb-3">
                        <h2 class="font-bold text-lg md:text-xl">{{ __('Filters')}}</h2>
                        <button id="filter-close" class="text-gray-500 hover:text-black text-2xl lg:hidden block">
                            &times;
                        </button>
                    </div>

                {{-- `CUST-003` / ITEM 11 — THE FILTER PANEL IS A REAL `method="GET"` FORM.
                     =====================================================================
                     MEASURED BEFORE THIS: the panel was not inside a form at all. Its boxes
                     carried `name="categories[]"` and `name="dietary_preferences[]"` and nothing
                     ever submitted them; "Apply Filters" was a `<button>` with a click handler
                     that rebuilt a query string and fetched the grid by AJAX. With scripting off
                     the whole sidebar was decoration -- every box tickable, nothing applied -- on
                     the one surface a shopper narrows a catalogue from.

                     THE FORM CHANGES NOTHING FOR A SHOPPER WITH SCRIPT. The Apply button is now a
                     `type="submit"` and its existing handler cancels the submission, so the
                     scripted path is the same AJAX refresh it was; with no script the same button
                     submits the same fields to the same handler. One control, two paths, which is
                     why there is no second `<noscript>` button to drift out of step.

                     THE TERM AND THE SORT TRAVEL WITH IT. The search form above is a separate
                     form, so a filter submission would otherwise drop a shopper's search; the
                     hidden field below carries it. The sort `<select>` sits in the products header
                     and cannot move there, so it joins this form by its HTML5 `form` attribute --
                     and it needed a `name`, which it never had.

                     WHAT IS STILL SCRIPT-ONLY, AND IS NOT `J38`: CHANGING the price band. The
                     slider has no `name`, so dragging it submits nothing without script. AMENDED
                     IN PLACE: this paragraph used to end "the form submits the catalogue's own
                     maximum, which narrows nothing", and that was true only because
                     `$selected_max_price` reached this view from nowhere.
                     `HomeController::product_page()` now passes it, so a band already in the url
                     is rendered by the three readers below and carried by the hidden field through
                     the next submission -- a no-script shopper KEEPS a price band they arrived
                     with, and only setting a new one still needs script. A no-script price control
                     is a UI decision (two number fields, or a submit beside the slider) and is
                     recorded in the slice document rather than taken here. `J38`'s dynamic filters and
                     synonyms remain untouched and are a different question: this is the panel the
                     product already has, made to work without script. --}}
                <form method="GET" action="{{ route('page.product-list', $slug) }}"
                      id="ss-catalogue-filter-form" data-ss-section="catalogue-filters">

                    <input type="hidden" name="search_product" value="{{ $ssSearchTerm ?? '' }}">

                    <!-- Categories -->
                    <div class="mb-4 md:mb-6">
                        <h3 class="font-semibold mb-2 md:mb-3">{{ __('Categories')}}</h3>
                        <div class="space-y-1 md:space-y-2">
                            @foreach ($filter_tag as $category)
                            <div class="checkbox flex items-center">
                                <input type="checkbox" id="category-{{ $category->id }}" name="categories[]"
                                    value="{{ $category->id }}"
                                    class="rounded text-primary focus:ring-primary ltr:mr-2 rtl:ml-2 product_tag"
                                    {{ in_array($category->id, $category_ids ?? []) ? 'checked' : '' }} />
                                <label for="category-{{ $category->id }}">{{ $category->name }}</label>
                            </div>
                            @endforeach
                        </div>
                    </div>

                    <!-- Price Range -->
                    @php
                    $price_step = ($max_price - $min_price) / 5;
                    @endphp
                    <div class="mb-4 md:mb-6">
                        <h3 class="font-semibold mb-2 md:mb-3" id="priceRangeLabel">{{ __('Price Range') }}</h3>
                        {{-- M2-E a11y: the slider had no accessible name (axe label, critical). It is
                             labelled by the heading above it, which is already translated. --}}
                        {{-- `$selected_max_price` IS NOW REALLY SET. This expression has always
                             read it, and no handler ever assigned it, so the slider came back at
                             the catalogue ceiling on every reload and a shared filter URL lost its
                             price band silently. `HomeController::product_page()` supplies it,
                             clamped into the catalogue's own range by the no-JavaScript
                             slider-restore block in that method (the `Item 11` slice). --}}
                        <input type="range" aria-labelledby="priceRangeLabel" min="{{ $min_price }}" max="{{ $max_price }}"
                            value="{{ $selected_max_price ?? $max_price }}" step="1" class="w-full accent-primary"
                            id="priceRangeSlider" />
                        <div class="flex justify-between mt-1 md:mt-2 text-sm text-gray-600">
                            <span id="min_price_select"
                                class="min_price_select">{{ currency_format_with_sym($min_price, $store->id) }}</span>
                            <span id="max_price_select" class="max_price_select"><span
                                    id="sliderValue">{{ currency_format_with_sym($selected_max_price ?? $max_price, $store->id) }}</span></span>
                        </div>
                    </div>
                    {{-- BOTH BOUNDS, because the price predicate is a `whereBetween` and the
                         scripted path sends both keys. MEASURED: with only `max_price` submitted,
                         `whereBetween('price', [null, 70])` rejected every row and a no-script
                         submission of this panel answered an EMPTY catalogue -- the hidden field
                         below is always submitted, so that was EVERY submission. The handler's own
                         fallback is the other half of the repair
                         (`HomeController::product_page_filter()`); this field is what makes the
                         two paths send the same thing. --}}
                    <input type="hidden" name="min_price" value="{{ $min_price }}">
                    <input type="hidden" name="max_price" max="{{ $selected_max_price ?? $max_price }}" id="maxPriceInput"
                        value="{{ $selected_max_price ?? $max_price }}">


                    <!-- Dietary Preferences -->
                    <div class="mb-4 md:mb-6">
                        <h3 class="font-semibold mb-2 md:mb-3">{{ __('Brands') }}</h3>
                        <div class="space-y-1 md:space-y-2">
                            @foreach ($brands as $preference)
                            <div class="checkbox flex items-center">
                                <input type="checkbox" id="diet_{{ $preference->id }}" name="dietary_preferences[]"
                                    value="{{ $preference->id }}"
                                    class="rounded text-primary focus:ring-primary ltr:mr-2 rtl:ml-2 dietary_filter product_brand"
                                    {{ in_array($preference->id, $brand_select ?? []) ? 'checked' : '' }} />
                                <label for="diet_{{ $preference->id }}">{{ $preference->name }}</label>
                            </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- CUST-003 «فلاتر ديناميكية» -- THE MERCHANT'S OWN ATTRIBUTES AS FACETS.

                         The three widgets above (categories, price, brands) were the whole filter
                         set on every theme, whatever the merchant had configured in
                         `product_attributes`. These blocks are computed from THIS store's
                         published catalogue by `App\Support\Storefront\ProductFacets::forStore()`,
                         which is why there is no "no filters configured" state to render: an
                         attribute with fewer than two distinct published terms is not returned at
                         all, so an empty `$facets` simply renders nothing and the panel looks
                         exactly as it did before.

                         `<fieldset>`/`<legend>` AND NOT A HEADING PLUS CHECKBOXES. A screen reader
                         announces the group name with every option inside it; a sibling `<h3>` is
                         read once and then each checkbox is read bare. `P03-A-04`'s own axe run
                         closed 48 `label` findings on this storefront, so an unnamed control here
                         would be a regression against a measured baseline.

                         THE ID CARRIES THE OPTION'S INDEX AND NEVER THE TERM. A term is merchant
                         text -- `M/L`, `قطن 100%`, `Red / Blue` -- and an id holding a space or a
                         slash cannot be addressed by `label[for]` reliably nor by a CSS selector
                         at all. The term travels in `value`, where it belongs. --}}
                    @foreach ($facets ?? [] as $facet)
                        <fieldset class="mb-4 md:mb-6 ss-facet" data-facet-id="{{ $facet['id'] }}">
                            <legend class="font-semibold mb-2 md:mb-3">{{ $facet['name'] }}</legend>
                            <div class="space-y-1 md:space-y-2">
                                @foreach ($facet['options'] as $index => $option)
                                    {{-- PAIRED `@php` AND NOT THE ONE-LINE FORM, and that is not
                                         a style choice: `storePhpBlocks()` ignores which form
                                         opened a block, so a one-line directive in a file that
                                         also holds paired blocks -- this one has two -- pairs a
                                         later `@endphp` with an assignment far above it. Measured
                                         here: the one-line form compiled this template to PHP
                                         that fails with *unexpected token "endif"* 300 lines
                                         below, inside an unrelated `module_is_active` block.
                                         `CLAUDE.md` records the mechanism. --}}
                                    @php
                                        $facetInputId = 'facet-' . $facet['id'] . '-' . $index;
                                    @endphp
                                    <div class="checkbox flex items-center">
                                        <input type="checkbox" id="{{ $facetInputId }}"
                                            name="facet[{{ $facet['id'] }}][]"
                                            value="{{ $option['term'] }}"
                                            class="rounded text-primary focus:ring-primary ltr:mr-2 rtl:ml-2 ss-facet-option"
                                            {{ in_array($option['term'], ($facet_selections[$facet['id']] ?? []), true) ? 'checked' : '' }} />
                                        <label for="{{ $facetInputId }}">{{ $option['term'] }}
                                            <span class="text-gray-500 text-sm">({{ $option['count'] }})</span>
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                        </fieldset>
                    @endforeach

                    {{-- AVAILABILITY. Decided by `App\Support\Commerce\SaleAvailability`, the one
                         decider the product page's own badge reads, so this control and that badge
                         cannot disagree. Spelling it as a SQL clause would have been a second
                         vocabulary for whether a shop may oversell. --}}
                    <div class="mb-4 md:mb-6">
                        <div class="checkbox flex items-center">
                            <input type="checkbox" id="ss-in-stock" name="in_stock" value="1"
                                class="rounded text-primary focus:ring-primary ltr:mr-2 rtl:ml-2"
                                {{ !empty($in_stock_only) ? 'checked' : '' }} />
                            <label for="ss-in-stock" class="font-semibold">{{ __('In stock only') }}</label>
                        </div>
                    </div>

                    {{-- RATING. The control existed in `front_end/common/product/filter.blade.php`,
                         which is `@include`d by nothing, so it has never been on a page and nothing
                         applied it. Here it is, and `HomeController::product_page_filter()` answers
                         it through `StorefrontProductQuery::applyRating()`.

                         EACH OPTION CARRIES VISIBLE TEXT. The dead view's five options were star
                         glyphs and nothing else: no accessible name, and `P03-A-03` records
                         exactly that class of finding on this storefront. The glyphs are kept as
                         decoration and marked `aria-hidden`.

                         "EXACTLY N STARS" AND NOT "N AND UP", because that is what the predicate
                         does -- `ROUND(average_rating) = N`, the same question the Flutter app's
                         filter asks. A label promising "and up" would describe a different
                         query. --}}
                    <fieldset class="mb-4 md:mb-6">
                        <legend class="font-semibold mb-2 md:mb-3">{{ __('Rating') }}</legend>
                        <div class="space-y-1 md:space-y-2">
                            @foreach ([5, 4, 3, 2, 1] as $stars)
                                <div class="checkbox flex items-center">
                                    <input type="radio" id="ss-rating-{{ $stars }}" name="rating"
                                        value="{{ $stars }}"
                                        class="text-primary focus:ring-primary ltr:mr-2 rtl:ml-2 ss-rating"
                                        {{ (int) ($selected_rating ?? 0) === $stars ? 'checked' : '' }} />
                                    <label for="ss-rating-{{ $stars }}">
                                        <span aria-hidden="true" class="text-yellow-400">{{ str_repeat('★', $stars) }}{{ str_repeat('☆', 5 - $stars) }}</span>
                                        <span class="ltr:ml-1 rtl:mr-1">{{ $stars === 1 ? __('1 star') : __(':count stars', ['count' => $stars]) }}</span>
                                    </label>
                                </div>
                            @endforeach
                        </div>
                    </fieldset>

                    <button type="submit" class="btn-primary w-full btn checkout-btn" id="product_filter_btn">
                        {{ __('Apply Filters')}}
                    </button>
                </form>


                    {{-- CLEARING THE PANEL IS A NAVIGATION, NOT A SCRIPT. An anchor to the clean
                         listing works with JavaScript off, is keyboard-reachable for free, and
                         leaves the shopper with a URL that no longer describes a filter -- which
                         is the state the controls will come back in, now that the restore is
                         server-side. A button that unchecked everything would leave the old query
                         string in the address bar. --}}
                    <a href="{{ route('page.product-list', $slug) }}"
                        class="block w-full text-center mt-3 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-100">
                        {{ __('Clear all filters') }}
                    </a>
                {{-- `PRD-006` «وربطها بالثيمات». `CollectionSlot::SHOP_SIDEBAR`, labelled *"Shop
                     page, sidebar"*, which is the one slot whose surface is narrow -- so the
                     partial is asked for its `list` layout rather than the product-card grid the
                     three page bodies use. Inside the filter card and after the form, so it
                     scrolls with the drawer on mobile instead of sitting outside its scroll area.

                     NOT INSIDE THE FORM. A link inside `#ss-catalogue-filter-form` would sit among
                     the filter controls a shopper is about to submit; the slot is navigation, not a
                     filter, and the form is what `product_filter_btn` posts.

                     Renders nothing at all unless this store has a placement in this slot. --}}
                @include('front_end.partials.collection-slot', [
                    'ssSlot' => \App\Support\Catalogue\CollectionSlot::SHOP_SIDEBAR,
                    'ssSlotLayout' => 'list',
                    'ssSlotLimit' => 6,
                ])
                </div>
            </div>

            <!-- Products Content -->
            <div class="w-full lg:w-3/4">
                <!-- Products Header -->
                <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center mb-6 gap-4 border-b pb-5">
                    <div class="flex items-center gap-3">
                        <button id="filter-icon" aria-label="{{ __('Filter') }}"
                            class="p-2 px-3 bg-primary/10 text-primary border border-primary rounded lg:hidden block">
                            <i class="fa-solid fa-filter"></i>
                        </button>

                        {{-- `CUST-003` -- the count was the literal 0 until the script answered, so a
                             shopper with scripting off read "All Products (0)" over a full catalogue.
                             It is the SERVER's count now; the script replaces this span with the same
                             number on its first request. --}}
                        <h2 class="font-bold text-xl md:text-2xl">{{ __('All Products')}} (<span class="product_count">{{ $ssGridCount ?? 0 }}</span>)</h2>
                    </div>

                    <div class="flex flex-1 gap-3 sm:justify-end w-full">
                        <!-- View Toggle -->
                        <div class="flex border rounded-md overflow-hidden">
                            {{-- M2-E a11y: the two layout toggles were icon-only with no name (axe button-name).
                                 `aria-pressed` is correct here and NOT on the appearance control: these two are
                                 binary, that one cycles light/dark/auto. --}}
                            <button id="grid-view-btn" aria-label="{{ __('Grid View') }}" aria-pressed="true" class="view-toggle p-1 px-3 active">
                                <i class="fas fa-th-large"></i>
                            </button>
                            <button id="list-view-btn" aria-label="{{ __('List View') }}" aria-pressed="false" class="view-toggle p-1 px-3 sm:block hidden">
                                <i class="fas fa-list"></i>
                            </button>
                        </div>

                        <div class="relative max-w-[190px] w-full">
                            {{-- `CUST-003` / ITEM 11 — `name` and `form`: this select had NEITHER, so
                                 a sort choice existed only inside the script's own query string and
                                 could not survive a plain submission or a reload. --}}
                            <select class="block w-full border rounded-md focus:outline-none focus:ring-primary focus:border-primary filter_product select2"
                                id="filter_product" name="filter_product" form="ss-catalogue-filter-form">
                                <option value="all"  {{ empty($filter_product) || (!empty($filter_product) && $filter_product == 'all') ? 'selected="selected"' : '' }}>{{ __('All') }}</option>
                                <option value="manual">{{ __('Featured') }}</option>
                                <option value="best-selling"
                                    {{ !empty($filter_product) && $filter_product == 'best-selling' ? 'selected="selected"' : '' }}>
                                    {{ __('Best selling') }}
                                </option>
                                <option value="title-ascending"> {{ __('Alphabetically, A-Z')}} </option>
                                <option value="title-descending"> {{ __('Alphabetically, Z-A')}} </option>
                                <option value="price-ascending"> {{ __('Price, low to high')}} </option>
                                <option value="price-descending"> {{ __('Price, high to low')}} </option>
                                <option value="created-ascending"> {{ __('Date, old to new')}} </option>
                                <option value="created-descending"> {{ __('Date, new to old')}} </option>
                            </select>
                        </div>
                    </div>
                </div>

                {{-- `CUST-003` «بحث ذكي» -- SEARCHING THIS CATALOGUE WITHOUT JAVASCRIPT.
                     =====================================================================
                     MEASURED: the header's search form carries NO `action` and NO `method` in all
                     three themes, and the script that drives it calls `preventDefault()`, so with
                     scripting off submitting it reloaded the same page. The shipped script does not
                     search either -- it asks `search-product` for the first match and sends the
                     browser to THAT PRODUCT, or to the 404 page; there is no results surface at all.
                     This is one, on the page that already owns the catalogue's filters, so the term
                     travels in the URL and the server answers it through the same predicate the
                     three shipped doors use (`ProductNameIndex::applyNameFilter()` -- the shared
                     Arabic fold, not a second one).

                     A plain `method="GET"` form: no token, nothing written, and a result a shopper
                     can bookmark, send, or reload. The hidden field below it keeps the term in the
                     script's own filter requests, which rebuild the query string from scratch. --}}
                <form method="GET" action="{{ route('page.product-list', $slug) }}"
                      class="flex flex-wrap items-end gap-3 mb-6" data-ss-section="catalogue-search">
                    <div class="flex-1 min-w-[200px]">
                        <label for="ss-catalogue-search" class="block text-sm font-medium text-gray-700 mb-1">
                            {{ __('Search this store') }}
                        </label>
                        <input type="search" id="ss-catalogue-search" name="search_product"
                               value="{{ $ssSearchTerm ?? '' }}"
                               class="w-full border border-gray-300 rounded-md px-3 py-2 text-gray-900"
                               data-ss-catalogue-search="1">
                    </div>
                    <button type="submit"
                            class="inline-flex items-center gap-2 border border-gray-200 bg-white text-gray-700 rounded-md px-3 py-2 text-sm font-medium"
                            data-ss-catalogue-search-submit="1">
                        {{ __('Search this store') }}
                    </button>
                    @if (!empty($ssSearchTerm))
                        <a href="{{ route('page.product-list', $slug) }}"
                           class="inline-flex items-center gap-2 text-sm font-medium text-gray-700"
                           data-ss-catalogue-search-clear="1">
                            {{ __('Show the whole catalogue instead of :term', ['term' => $ssSearchTerm]) }}
                        </a>
                    @endif
                </form>

                <input type="hidden" id="ss_search_term" value="{{ $ssSearchTerm ?? '' }}">

                {{-- `CUST-003` -- THE GRID IS SERVER-RENDERED and the script still replaces it with
                     the same markup; `HomeController::product_page()` records why the fragment comes
                     from `product_page_filter()` rather than from a second query here. The class
                     stays, because the script keys on it. --}}
                <!-- Products List - Grid View by default -->
                <div class="product_filter">
                    {!! $ssGridHtml ?? '' !!}
                </div>

                @if (($ssGridPages ?? 0) > 1)
                    {{-- `CUST-003` -- PAGING WITHOUT JAVASCRIPT.
                         The fragment's own paginator is `<button onclick="product_page_filter(n)">`,
                         so with scripting off page 2 was unreachable from the page even though the
                         handler honours `?page=`. These are plain links, inside `<noscript>` so a
                         shopper WITH script keeps exactly the paginator they have today and never
                         sees two. `fullUrlWithQuery` carries the search term and every filter
                         already in the URL, so a narrowed result set stays narrowed across pages. --}}
                    <noscript>
                        <nav class="flex justify-center items-center gap-3 md:mt-8 mt-5"
                             aria-label="{{ __('Pagination Navigation') }}" data-ss-section="catalogue-pages">
                            @if (($ssGridPage ?? 1) > 1)
                                <a href="{{ request()->fullUrlWithQuery(['page' => ($ssGridPage ?? 1) - 1]) }}"
                                   class="border border-gray-200 bg-white text-gray-700 rounded-md px-3 py-2 text-sm font-medium"
                                   data-ss-catalogue-page="previous">{{ __('Previous') }}</a>
                            @endif

                            <span class="text-sm text-gray-700" data-ss-catalogue-page="current">
                                {{ __('Page') }} {{ $ssGridPage ?? 1 }} / {{ $ssGridPages }}
                            </span>

                            @if (($ssGridPage ?? 1) < $ssGridPages)
                                <a href="{{ request()->fullUrlWithQuery(['page' => ($ssGridPage ?? 1) + 1]) }}"
                                   class="border border-gray-200 bg-white text-gray-700 rounded-md px-3 py-2 text-sm font-medium"
                                   data-ss-catalogue-page="next">{{ __('Next') }}</a>
                            @endif
                        </nav>
                    </noscript>
                @endif
                
            </div>
        </div>
    </div>
</section>

@endsection
@push('page-script')
<script>
var isPreOrderModuleActive = {{ module_is_active('PreOrder') ? 'true' : 'false' }};
var storeSlug = '{{ $slug ?? '' }}';

$(document).ready(function() {
    let urlParams = new URLSearchParams(window.location.search);

    // `CUST-003` -- TWO RESTORES REMOVED HERE, and they are the price half of the same defect as
    // the `#tag_`/`#brand_` prefixes below. `#min_price_select` and `#max_price_select` are
    // `<span>` elements: jQuery's `.val()` writes the `value` PROPERTY, which a span does not
    // render, so re-opening a filtered url never showed the band it named -- measured, in every
    // theme, since the control was a span. The server renders both figures and the slider from
    // `$selected_max_price` now, which is one source rather than a script that silently did
    // nothing. `#filter_product` is a real `<select>` and its restore stays.
    $('#filter_product').val(urlParams.get('filter_product'));

    /* THE CLIENT-SIDE RESTORE IS GONE, AND IT NEVER WORKED.
     *
     *   it looked for   #tag_<id>      and   #brand_<id>
     *   the markup has  #category-<id> and   #diet_<id>
     *
     * Both selectors matched nothing, in every theme and both languages, so a reloaded or shared
     * filter URL came back with every control cleared -- while this same function then read those
     * cleared controls and asked the server for an UNFILTERED listing. The address bar described a
     * filter the page was not applying.
     *
     * The `checked` attributes are now rendered by the server from values validated against this
     * store (`HomeController::product_page()`), which fixes the shared link, works with
     * JavaScript off, and cannot drift from the markup again because there is no second selector
     * to keep in step.
     */

    let initialPage = urlParams.get('page') || 1;
    product_page_filter(initialPage);

    // Initialize price range slider
    const priceRangeSlider = document.getElementById('priceRangeSlider');
    const sliderValue = document.getElementById('sliderValue');
    const maxPriceInput = document.getElementById('maxPriceInput');
    
    // Update the displayed price when slider changes
    priceRangeSlider.addEventListener('input', function() {
        const value = this.value;
        // Make an AJAX call to get formatted price
        $.ajax({
            url: '{{ route("format.price") }}',
            type: 'POST',
            data: {
                _token: '{{ csrf_token() }}',
                price: value,
                store_id: '{{ $store->id }}'
            },
            success: function(response) {
                sliderValue.textContent = response.formatted_price;
                maxPriceInput.value = value;
            }
        });
    });

  
    // Add change event listener to the slider
    priceRangeSlider.addEventListener('change', function () {
        const currentPage = new URLSearchParams(window.location.search).get('page') || 1;
        product_page_filter(currentPage);
    });
});

$(document).on('click', '#product_filter_btn', function(e) {
    // `CUST-003` / ITEM 11 -- the button is a real `type="submit"` now, so the scripted path must
    // cancel the submission it would otherwise ALSO perform. Without this the browser navigates
    // and the AJAX refresh is thrown away mid-flight.
    e.preventDefault();

    let page = $('.page-item.active .page-link').text() || 1;
    product_page_filter(page);
});



$(".filter_product").change(function() {
    product_page_filter(1);
});

/* A facet, the rating and the availability toggle re-filter on change, like the sort control
 * beside them and unlike the category and brand boxes, which wait for Apply. Delegated, because
 * the panel is rendered by the server and the handler is bound before it in the document. */
$(document).on('change', '.ss-facet-option, .ss-rating, #ss-in-stock', function() {
    product_page_filter(1);
});

function product_page_filter(page) {
    let product_tag = [];
    let product_brand = [];

    $('.product_tag:checked').each(function() {
        product_tag.push($(this).val());
    });

    $('.product_brand:checked').each(function() {
        product_brand.push($(this).val());
    });

    let min_price = $('#priceRangeSlider').attr('min') || '';
    let max_price = $('#priceRangeSlider').val() || '';
    let filter_product = $('#filter_product').val() || 'all';

    // `CUST-003`: the server answered this page with a search term, and this function rebuilds the
    // query string from scratch -- so without this line the first filter request would silently
    // drop the term and replace a result set with the whole catalogue.
    let search_product = $('#ss_search_term').val() || '';

    let queryParams = new URLSearchParams({
        page,
        product_tag: product_tag.join(','),
        product_brand: product_brand.join(','),
        min_price,
        max_price,
        filter_product: filter_product,
        search_product,
    });

    /* CUST-003. The three new controls, appended rather than put in the object literal above:
     * `URLSearchParams`'s constructor takes one value per key, and an attribute facet is
     * `facet[<id>][]` with as many values as the shopper ticked. `append` is what carries a
     * repeated key, and `ProductFacets::selections()` is what validates every one of them against
     * this store before any of it reaches a query. */
    $('.ss-facet-option:checked').each(function() {
        queryParams.append($(this).attr('name'), $(this).val());
    });

    let rating = $('.ss-rating:checked').val();
    if (rating) {
        queryParams.append('rating', rating);
    }

    if ($('#ss-in-stock').prop('checked')) {
        queryParams.append('in_stock', '1');
    }

    let queryString = queryParams.toString();

    history.replaceState(null, null, '?' + queryString);

    $.ajax({
        url: '{{ route("product.page.filter", $slug) }}?' + queryString,
        type: 'GET',
        success: function(response) {
            $('.product_filter').html(response.html);
            $('.product_count').html(response.product_count);

            if (isPreOrderModuleActive === true) {
                handlePreOrderOutOfStock();
            }
            
            @if(module_is_active('SkipCart'))
                @php
                    $enable_skip_cart = \App\Models\Utility::GetValueByName('enable_skip_cart', $store->id);
                    $checkout_setting = \App\Models\Utility::GetValueByName('skip_cart_checkout_setting', $store->id);
                @endphp
                @if(isset($enable_skip_cart) && $enable_skip_cart == 'on')
                    setTimeout(() => {
                        @if($checkout_setting != 'sticky_cart')
                            $('.addcart-btn-globaly').remove();
                        @else
                            $('.cartDrawer').hide();
                            $('div').removeClass('.overlay .cart-overlay');
                        @endif
                    }, 100);
                    
                    // Reinitialize SkipCart event handlers for AJAX content
                    initSkipCartHandlers();
                @endif
            @endif
        },
        error: function(xhr, status, error) {
            $('.product_filter').html(
                '<div class="alert alert-danger">Error loading products. Please try again.</div>');
            console.error('AJAX error:', error, xhr.responseText);
        }
    });
}

function handlePreOrderOutOfStock() {
    $.ajax({
        url: `{{ url('/${storeSlug}/preordersetting/out-of-stock-products') }}`,
        method: 'GET',
        success: function(stockResponse) {
            const {
                outOfStockProductIds,
                buttonName,
                message: preOrderNote
            } = stockResponse;

            $('.addtocart-btn').each(function() {
                const button = $(this);
                const productId = parseInt(button.attr('product_id'));

                if (outOfStockProductIds.includes(productId)) {
                    button.attr('order_type', 'pre_order');
                    button.find('span').text(buttonName);

                    if (!button.prev('.note-after-button').length) {
                        $('<span class="note-after-button" style="color:red;font-size:12px;margin-top:5px;display:block;">' +
                                preOrderNote + '</span>')
                            .insertBefore(button);
                    }

                    if (button.hasClass('quick-checkout-button') || button.hasClass(
                            'checkout-button')) {
                        button.remove();
                    }
                }
            });
        },
        error: function(xhr, status, error) {
            console.error('PreOrder stock check failed:', error);
        }
    });
}

$(document).on("click", "#list-view-btn", function (e) {
  e.preventDefault();
   $('#products-container').removeClass('grid-view');
   $('#products-container').addClass('list-view');
   $('#products-container').removeClass('grid', 'grid-cols-1', 'sm:grid-cols-2', 'lg:grid-cols-3', 'gap-4', 'md:gap-6');
   $('#products-container').addClass('space-y-5', 'xl:space-y-6');
    $('#list-view-btn').addClass('active');
    $('#grid-view-btn').removeClass('active');
});

$(document).on("click", "#grid-view-btn", function (e) {
  e.preventDefault();
    $('#products-container').removeClass('list-view');
    $('#products-container').addClass('grid-view');
    $('#products-container').removeClass('space-y-5', 'xl:space-y-6');
    $('#products-container').addClass('grid', 'grid-cols-1', 'sm:grid-cols-2', 'lg:grid-cols-3', 'gap-4', 'md:gap-6');
    $('#grid-view-btn').addClass('active');
    $('#list-view-btn').removeClass('active');
});

@if(module_is_active('SkipCart'))
    @php
        $enable_skip_cart = \App\Models\Utility::GetValueByName('enable_skip_cart', $store->id);
        $button_link = \App\Models\Utility::GetValueByName('skip_cart_button_link', $store->id);
    @endphp
    @if(isset($enable_skip_cart) && $enable_skip_cart == 'on')
        function initSkipCartHandlers() {
            // Remove existing handlers to prevent duplicates
            $('.product_filter').off('click', '.one-click-checkout');
            $('.product_filter').off('click', '.on-page-checkout');
            
            // One-click checkout handler
            $('.product_filter').on('click', '.one-click-checkout', function(e) {
                var product_id = $(this).attr('product_id');
                var variant_id = $(this).attr('variant_id');
                var qty = 1;
                
                $.ajax({
                    url: ProductCart,
                    method: 'POST',
                    data: { product_id: product_id, variant_id: variant_id, qty: qty },
                    success: function(response) {
                        $('.cart-header .count').html(response.data.count);
                        if (response.status == 0) {
                            show_toastr('Error', response.data.message, 'error');
                        } else {
                            @if($button_link == 'cart_page')
                                window.location.href = '{{ route('page.cart', $slug) }}';
                            @else
                                window.location.href = '{{ route('checkout', $slug) }}';
                            @endif
                        }
                        get_cartlist();
                    }
                });
            });
            
            // On-page checkout handler
            $('.product_filter').on('click', '.on-page-checkout', function(e) {
                e.preventDefault();
                var product_id = $(this).attr('product_id');
                var variant_id = $(this).attr('variant_id');
                
                $.ajax({
                    url: "{{ route('skip.cart.empty') }}",
                    method: 'POST',
                    data: { _token: '{{ csrf_token() }}', customer_id: '{{ Auth::guard('customers')->id() }}' },
                    success: function(response) {
                        if (response.status == 'success') {
                            $.ajax({
                                url: ProductCart,
                                method: 'POST',
                                data: { product_id: product_id, variant_id: variant_id, qty: 1 },
                                success: function(response) {
                                    if (response.status != 0) {
                                        var modalUrl = $('.on-page-checkout').attr('data-url');
                                        $.ajax({
                                            url: modalUrl,
                                            method: 'GET',
                                            success: function(modalContent) {
                                                $('#commanModel .modal-title').html('{{ __('Checkout View') }}');
                                                $('#commanModel .modal-body').html(modalContent);
                                                $("#commanModel").modal('show');
                                            }
                                        });
                                    }
                                    get_cartlist();
                                }
                            });
                        }
                    }
                });
            });
        }
    @endif
@endif
</script>
@endpush