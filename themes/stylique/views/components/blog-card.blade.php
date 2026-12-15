@props(['blog', 'store', 'themeSettings'])

<div class="h-full flex flex-col bg-white rounded-lg overflow-hidden shadow-md hover:shadow-lg transition-shadow duration-300">
    <div class="relative">
        <a href="{{ route('page.article', [$store->slug, $blog->slug]) }}">
            {{-- GAP-274: outside the trees the markup half's census reads. The alt stays as it is --
                 generic and HONEST, unlike techzonix's, which named an article. --}}
            <picture>
            {{-- GAP-274 final half: measured `sizes`, shared with the other two themes' cards. The
                 `width="400" height="400"` stays: it is the aspect-ratio hint that stops the card
                 reflowing, and it is not what `sizes` means -- this card measures 485 wide at 1536. --}}
            {!! storefront_webp_source($blog->cover_image_path, \App\Support\Storefront\StorefrontImageSizes::BLOG_CARD, $store->id ?? null) !!}
            <img src="{{ storefront_image($blog->cover_image_path) }}"
            width="400" height="400" alt="Blog post image" loading="lazy" decoding="async" class="w-full h-60 object-cover object-top"/>
            </picture>
        </a>
    </div>
    <div class="h-full flex flex-col">
    <div class="p-4 pb-0 flex-1">
        <div class="flex items-center text-gray-500 text-sm mb-2">
        <i class="far fa-calendar-alt ltr:mr-2 rtl:ml-2"></i>
        <span>{{ \Carbon\Carbon::parse($blog->created_at)->format('M d, Y') }}</span>
        <span class="mx-2">•</span>
        <span>{{ $blog->category->name ?? '' }}</span>
        </div>
        <h3 class="font-bold text-xl mb-2">{{ $blog->title }}</h3>
        <p class="text-gray-600 mb-4 line-clamp-2">
        {!! $blog->short_description !!}
        </p>
    </div>
    <div class="p-4 pt-0">
        <a href="{{ route('page.article', [$store->slug, $blog->slug]) }}" class="text-primary font-medium hover:underline">
    {{ $themeSettings['blog_button_text'] ?? __('Read More') }}
        </a>
    </div>
    </div>
</div>