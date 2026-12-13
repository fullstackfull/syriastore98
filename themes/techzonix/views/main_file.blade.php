@extends('front_end.layouts.app')
@section('page-title')
    {{ __('Home Page') }}
@endsection

@section('content')

    {{-- GAP-099 / P03-B-06 — THE SAVED SECTION ORDER, WHICH NOTHING ON THE STOREFRONT READ.
         The mechanism and the reasoning are the same in all three themes; the full note is in
         themes/stylique/views/main_file.blade.php. What is theme-specific here:

         `$ssBlocks` AND `$ssOrderable` MOVED TO `StorefrontSectionOrder::SECTIONS` ON
         2026-12-06, because the merchant's reorder screen became a second reader of the
         orderable subset. The values are unchanged and the statement below is still true of
         them; what enforces it is unchanged too (the push census, in both directions).

         `$ssOrderable` IS EXACTLY THE NINE SECTIONS techzonix/home.json DECLARES. Three blocks of
         this page are NOT sections of it and therefore keep their slots whatever the merchant
         saves: the `service` include (techzonix declares `service` as its own PAGE, not a home
         section), the `product_list` module hook anchor, and the `subscribe` strip, whose
         `newsletter_status` belongs to the newsletter page.

         `more_offer` AND `offer` ARE TWO DIFFERENT SECTIONS HERE and both are real: `sale` is gated
         on `more_offer_status` and `offer` on `offer_status` (measured in
         front_end/common/{sale,offer}.blade.php, one conditional each). They are named by the keys
         their gate names, not by their include file names. --}}
    @php
        /* `P03-B-06` — THE SEQUENCE AND ITS ORDERABLE SUBSET COME FROM THE CATALOGUE.
           They were two literals here, which was right while the renderer was their only reader;
           the merchant's reorder screen is a second reader, and a list stated in two places that
           must agree is this repository's most expensive recurring defect. THE TIE TO THE MARKUP
           BELOW IS UNCHANGED -- `StorefrontSectionOrderPermutationTest` compares the catalogue
           against this file's own `@push` names, in both directions, which is what enforced it all
           along. See `App\Support\Theme\StorefrontSectionOrder::SECTIONS` for what the two
           readers used to disagree about and what it cost a merchant. The theme id is a LITERAL
           and not `$currentTheme`: this file belongs to one theme, and a variable here could
           resolve to another theme's list. */
        $ssBlocks = \App\Support\Theme\StorefrontSectionOrder::blocksFor('techzonix', 'home');
        $ssOrderable = \App\Support\Theme\StorefrontSectionOrder::orderableFor('techzonix', 'home');
        $ssSequence = \App\Support\Theme\StorefrontSectionOrder::sequence(
            isset($store) ? (int) $store->id : null,
            $currentTheme ?? '',
            'home',
            $ssBlocks,
            $ssOrderable
        );
    @endphp
    @push('ss-home:slider')
    @if (isset($themeSettings['slider_status']) && $themeSettings['slider_status'] == '1')
    <section class="home-banner-sec py-10 lg:py-24 bg-cover bg-primary/10 relative z-[1] overflow-hidden">
        @if (isset($themeSettings['slider_left_image']) && !empty($themeSettings['slider_left_image']))
        {{-- M2-E a11y: decorative backdrop, empty alt so assistive tech skips it (axe image-alt). --}}
        <img src="{{  get_file($themeSettings['slider_left_image'] ?? '') }}" alt="" class="absolute left-0 top-10 hidden lg:block">
        @endif
        @if (isset($themeSettings['slider_center_image']) && !empty($themeSettings['slider_center_image']))
        <img src="{{  get_file($themeSettings['slider_center_image'] ?? '') }}" alt="" class="absolute right-0 bottom-10 hidden lg:block">
        @endif
        @if (isset($themeSettings['slider_right_image']) && !empty($themeSettings['slider_right_image']))
        <img src="{{  get_file($themeSettings['slider_right_image'] ?? '') }}" alt="" class="absolute right-[50%] -bottom-10 hidden lg:block">
        @endif
        <div class="swiper home-swiper">
            <div class="swiper-wrapper lg:pb-10 pb-16">
                @foreach (json_decode($themeSettings['slider_repeater'],true) as $slider_repeater)
                    <div class="swiper-slide">
                        <div class="container mx-auto px-4">
                            <div class="flex flex-col lg:flex-row items-center">
                                <div class="lg:w-1/2 w-full ltr:xl:pr-12 ltr:lg:pr-8 rtl:xl:pl-12 rtl:lg:pl-8 mb-8 lg:mb-0 text-center lg:text-start">
                                    <h2 class="text-3xl sm:text-4xl lg:text-5xl xl:text-6xl font-medium tracking-tight mb-4 text-gray-900">
                                        {!! $slider_repeater['big_text'] ?? '' !!}
                                    </h2>
                                    <p class="xl:text-xl lg:text-lg text-gray-600 mb-6">
                                        {!! $slider_repeater['content'] ?? '' !!}
                                    </p>
                                    <div class="flex justify-center lg:justify-start gap-4">
                                         <a href="{{ url($slider_repeater['button_link'] ?? '/' . $slug . '/product-list') }}" class="btn-primary">
                                                        {{ $slider_repeater['button_text'] ?? __('Shop Now') }}
                                                    </a>
                                    </div>
                                </div>
                                <div class="lg:w-1/2 w-full">
                                    <div class="lg:max-w-[70%] sm:max-w-[60%] max-w-[90%] w-full mx-auto relative z-[1] p-8">
                                        {{-- M2-E a11y: the slide's backdrop behind the product shot, which carries its own alt. --}}
                                        <img src="{{ get_file($slider_repeater['background_image'] ?? '') }}" alt=""
                                            class="absolute -z-[1] top-[50%] left-[50%]  translate-x-[-50%] translate-y-[-50%] h-full w-full">
                                        <div class="relative pt-[100%]">
                                            <img src="{{ get_file($slider_repeater['image'] ?? '') }}"
                                                class="h-full w-full object-contain absolute top-0 left-0"
                                                alt="main-banner-image">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
            <div
                class="container px-4 arrow-wrapper flex lg:justify-start justify-center gap-3 absolute z-[1] left-[50%] bottom-0 translate-x-[-50%]">
                <div class="swiper-button-prev home-arrow !shadow-none"></div>
                <div class="swiper-button-next home-arrow !shadow-none"></div>
            </div>
        </div>
    </section>
    @endif
    @endpush
    
    @push('ss-home:category')
    @if ($themeSettings['category_status'] && $themeSettings['category_status'] == 1)
    <section class="lg:py-20 py-10">
        <div class="container mx-auto px-4">
            <div class="flex flex-col md:flex-row items-center justify-between gap-2 lg:mb-8 mb-4">
                <h2 class="text-2xl lg:text-3xl font-bold text-gray-900">
                {!! $themeSettings['category_title'] ?? __('Product Categories') !!}
                </h2>
                <a href="{{route('page.product-list', ['storeSlug' => $store->slug])}}" class="text-primary font-medium hover:underline">
                    {{ $themeSettings['category_button_text'] ?? __('View All Categories') }}
                </a>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
                @foreach(collect($categories)->reverse()->take(5) as $category)
                    <div class="card category-item bg-white shadow-sm rounded-lg hover:shadow-md transition-all duration-200">
                        <a href="{{ url($store->slug . '/' . $category->slug) }}"
                        class="p-6 flex flex-col items-center justify-center text-center h-full">
                            <div class="h-16 w-16 rounded-full bg-primary/10 flex items-center justify-center mb-4 p-3">
                                @if($category->icon_path)
                                    <picture>
                                    {{-- GAP-274: the img is UNCHANGED; the source offers narrower WebP copies when they exist, and is an empty string when they do not. --}}
                                    {!! storefront_webp_source($category->icon_path, \App\Support\Storefront\StorefrontImageSizes::CATEGORY_ICON_INSET, $category->store_id ?? null) !!}
                                    <img src="{{ storefront_image($category->icon_path) }}" alt="{{ $category->name }}"
                                        class="h-full w-full object-contain">
                                    </picture>                            
                                @endif
                            </div>
                            <h3 class="font-medium text-gray-900 text-base">{{ $category->name }}</h3>
                        </a>
                    </div>  
                @endforeach
            </div>
        </div>
    </section>
    @endif
    @endpush


    @push('ss-home:collections')
    @if ($themeSettings['collections_status'] && $themeSettings['collections_status'] == 1)
    <section class="lg:pb-20 pb-10">
        <div class="container mx-auto px-4">
            <div class="flex flex-col md:flex-row items-center justify-between gap-2 lg:mb-8 mb-4">
                <h2 class="text-2xl lg:text-3xl font-bold text-gray-900">
                    {!! $themeSettings['collections_title'] ?? __('Our collections') !!}
                </h2>
                <a href="{{route('page.product-list', ['storeSlug' => $store->slug])}}"
                    class="text-primary font-medium hover:underline">
                    {{ $themeSettings['collections_button_text'] ?? __('View All Collection') }}
                </a>
            </div>

            <div class="grid lg:grid-cols-3 sm:grid-cols-2 grid-cols-1 gap-4">
                @foreach ($categories as $index => $category)
                    @if ($index < 5)
                        @php
                            $extraClasses = $index === 1 ? 'lg:row-span-2 lg:col-span-1 sm:pt-24 pt-20' : 'lg:pt-24 pt-20';
                        @endphp
                        <div class="collection-box flex items-end relative z-[1] h-full w-full p-4 {{ $extraClasses }} rounded-lg overflow-hidden">
                            <img src="{{ storefront_image($category->image_path) }}"
                                class="absolute top-0 left-0 h-full w-full z-[-1] object-cover rtl:scale-x-[-1]" alt="collection-image">
                            <div class="content-box">
                                <h3 class="font-medium text-xl mb-3">{{ $category->name }}</h3>
                                <a href="{{ url($store->slug . '/' . $category->slug) }}" class="btn-primary">{{ __('Shop Now') }}</a>
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
        </div>
    </section>
     @endif
    @endpush
    @push('ss-home:logo')
    <!-- Partners Section -->
    @if (!empty($themeSettings['logo_status']) && $themeSettings['logo_status'] == 1)
    <section class="lg:pb-20 pb-10">
        <div class="container mx-auto px-4">
            <h2 class="text-2xl lg:text-3xl font-bold text-gray-900 lg:mb-8 mb-4 md:text-start text-center">
                {!! $themeSettings['logo_title'] ?? __('Trusted By Leading Brands') !!}
            </h2>

            <div class="swiper logo-swiper">
                <div class="swiper-wrapper">
                    @if (!empty($themeSettings['logo_repeater']))
                        @foreach (json_decode($themeSettings['logo_repeater'], true) as $logo)
                            {{-- P03-A-03: a repeater row with no image is not a partner. The card
                                 used to render anyway, with a `?? asset('assets/images/partner-logo-1.png')`
                                 tail that could never fire -- `get_file()` answers '' rather than
                                 null -- against a file this repository does not contain. A theme
                                 setting is deliberately NOT given a product placeholder (that would
                                 override a merchant's branding), so the row is skipped instead,
                                 which is the same guard the three theme headers put on their logo. --}}
                            @continue(empty($logo['image']))
                            <div class="swiper-slide">
                                <a href="#" class="block group transition-all duration-300"
                                   {{-- M2-E: untranslated, and the repeater rows hold only `image`,
                                        so there is no partner name to announce. href="#" too -- see the
                                        note in greentic's copy of this block. --}}
                                   aria-label="{{ __('Brands') }}">
                                    <div
                                        class="card bg-white rounded-lg sm:p-6 p-4 h-24 flex items-center justify-center border transition-all duration-300 hover:border-primary">
                                        <div class="w-full h-full relative">
                                            <img
                                                src="{{ get_file($logo['image']) }}"
                                                alt="{{ $logo['alt_text'] ?? 'Partner Logo' }}"
                                                class="object-contain w-full h-full" />
                                        </div>
                                    </div>
                                </a>
                            </div>
                        @endforeach
                    @endif
                </div>
            </div>
        </div>
    </section>
    @endif
    @endpush

    @push('ss-home:product')
    @if ($themeSettings['product_status'] && $themeSettings['product_status'] == 1)
    <section class="lg:pb-20 pb-10">
        <div class="container mx-auto px-4">
            <div class="flex flex-col md:flex-row items-center justify-between gap-2 lg:mb-8 mb-4">
                <h2 class="text-2xl lg:text-3xl font-bold text-gray-900"
                    id="{{ $themeSettings['product_title'] ?? '' }}_preview">
                    {!! $themeSettings['product_title'] ?? __('New Arrivals') !!}
                </h2>
                <a href="{{ route('page.product-list', ['storeSlug' => $slug]) }}"
                    class="text-primary font-medium hover:underline"
                    id="{{ $themeSettings['product_button_text'] ?? '' }}_preview">
                    {{ $themeSettings['product_button_text'] ?? __('View All Product') }}
                </a>
            </div>
            <div class="swiper product-swiper">
                <div class="swiper-wrapper">
                    @foreach ($all_products as $product)
                        <div class="swiper-slide">
                            <x-product-card :store="$store" :product="$product" />
                        </div>
                    @endforeach
                </div>
                <div class="arrow-wrapper">
                    <div class="swiper-button-next product-arrow"></div>
                    <div class="swiper-button-prev product-arrow"></div>
                </div>
            </div>
        </div>
    </section>
    @endif
    @endpush
    @push('ss-home:more_offer')
    @include('front_end.common.sale')
    @endpush
    @push('ss-home:offer')
    @include('front_end.common.offer')
    @endpush
    @push('ss-home:service')
    @include('front_end.common.service')
    @endpush
    @push('ss-home:product_list')
    @include('front_end.hooks.product_list')
    @endpush

    {{-- `PRD-006` «وربطها بالثيمات» -- THE MERCHANT'S PLACED COLLECTIONS, ON THE HOME PAGE.
    
                 TWO BLOCKS, ONE PER HOME SLOT (`CollectionSlot::HOME_FEATURED` and `HOME_SECONDARY`),
                 rendered by the one shared partial. The partial renders NOTHING unless a merchant
                 really placed a collection in that slot for the theme this page is rendered from, so a
                 store that has placed none gets byte-identical markup to before.
    
                 IN `$ssBlocks` AND NOT IN `$ssOrderable`, which is the same decision `product_list`
                 above records: these are slots a merchant fills from the collections screen rather
                 than theme sections they drag, so they keep fixed positions -- featured straight after
                 the slider, secondary just before the module hook -- whatever ordering is saved. Adding
                 them to the orderable set would also mean teaching the editor screen two new labels,
                 which is a merchant-experience change and not this slice's.
    
                 THE PARTIAL IS SHARED BY ALL THREE THEMES AND BY THE PRODUCT AND SHOP PAGES. A copy
                 per theme is what `CLAUDE.md` records as the four-copies-of-app.blade.php hazard; the
                 only per-theme thing here is WHERE the block sits in that theme's sequence. --}}
    @push('ss-home:collection_featured')
    @include('front_end.partials.collection-slot', ['ssSlot' => \App\Support\Catalogue\CollectionSlot::HOME_FEATURED])
    @endpush
    @push('ss-home:collection_secondary')
    @include('front_end.partials.collection-slot', ['ssSlot' => \App\Support\Catalogue\CollectionSlot::HOME_SECONDARY])
    @endpush
    @push('ss-home:testimonial')
    @if (isset($themeSettings['testimonial_status']) && $themeSettings['testimonial_status'] == 1)
    <section class="lg:pb-20 pb-10">
        <div class="container">
            <h2 class="text-2xl lg:text-3xl font-bold text-gray-900 lg:mb-8 mb-4 md:text-start text-center"
                id="{{$themeSettings['testimonial_title'] ?? '' }}_preview">
                {!! $themeSettings['testimonial_title'] ?? __('What Our Clients Say Sarah Johnson') !!}</h2>

            <div class="swiper testimonial-swiper">
                <div class="swiper-wrapper">
                    @foreach ($testimonials as $testimonial)

                        <div class="swiper-slide">
                            <div class="card lg:p-6 p-4 relative bg-gray-50 h-full">
                                <i class="fas fa-quote-right text-purple-500 quote-icon"></i>

                                <div class="flex items-center mb-4">
                                  
                                    <picture>
                                    {{-- GAP-274: the img is UNCHANGED; the source offers narrower WebP copies when they exist, and is an empty string when they do not. --}}
                                    {!! storefront_webp_source($testimonial->avatar, \App\Support\Storefront\StorefrontImageSizes::REVIEWER_AVATAR_LARGE, $testimonial->store_id ?? null) !!}
                                    <img src="{{ storefront_image($testimonial->avatar, 'images/avatar-placeholder.svg') }}"
                                        alt="User Avatar"
                                        class="w-16 h-16 rounded-full object-cover border-4 border-primary/10">
                                    </picture>

                                    <div class="ltr:ml-4 rtl:mr-4 flex-1">
                                        <h4 class="font-bold text-gray-800 mb-1">
                                        {{ $testimonial->username ?? 'Anonymous' }}
                                    </h4>
                                        <p class="text-primary">
                                        <a href="{{ url($slug . '/product/' . optional($testimonial->ProductData)->slug ?? '#') }}"
                                        class="text-primary hover:underline">
                                            {{ $testimonial->ProductData->name ?? 'Product' }}
                                        </a>    
                                     </p>
                                    </div>
                                </div>
                                {{-- GAP-370 / J43. ESCAPED, and it used to be `{!! !!}` -- the same
                                     defect as stylique's copy of this block, found by the same
                                     census. `Testimonial::description` is a shopper's review text;
                                     this is the store's home page. `themes/greentic` is the
                                     reference. `StorefrontFreeTextEscapingTest` holds it. --}}
                                <p class="text-gray-600 mb-4">"{{ $testimonial->description }}"</p>

                                <div class="flex text-yellow-400">
                                    @for ($i = 0; $i < 5; $i++)
                                        <i
                                            class="fas fa-star {{ $i < $testimonial->rating_no ? 'text-yellow-400' : 'text-gray-300' }}"></i>
                                    @endfor
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="arrow-wrapper">
                    <div class="swiper-button-next testimonial-arrow"></div>
                    <div class="swiper-button-prev testimonial-arrow"></div>
                </div>
            </div>
        </div>
    </section>
    @endif
    @endpush
    @push('ss-home:article')
    @if (isset($themeSettings['article_status']) && $themeSettings['article_status'] == 1)
    <section class="lg:pb-20 pb-10">
        <div class="container mx-auto px-4">
            <div class="flex flex-col md:flex-row items-center justify-between gap-2 lg:mb-8 mb-4">
                <h2 class="text-2xl lg:text-3xl font-bold text-gray-900"
                    id="{{ $themeSettings['article_title'] ?? '' }}_preview">{{ $themeSettings['article_title'] ?? __('Latest Blog Posts') }}</h2>
                <a href="{{ route('page.blog', $store->slug) ?? '#' }}" class="text-primary font-medium hover:underline">{{ $themeSettings['article_button_text'] ?? __('Latest Blog Posts') }}</a>
            </div>
            <div class="swiper blog-swiper">
                <div class="swiper-wrapper">
                    @foreach ($blogs as $blog)
                    <div class="swiper-slide">
                        <x-blog-card :store="$store" :blog="$blog" />
                    </div>
                    @endforeach
                </div>
            </div>
        </div>
    </section>
    @endif
    @endpush
    @push('ss-home:subscribe')
    @include('front_end.common.subscribe')
    @endpush

    {{-- Every block above is emitted here, once, in the merchant's saved order. --}}
    @foreach ($ssSequence as $ssBlock)
        @stack('ss-home:' . $ssBlock)
    @endforeach
@endsection