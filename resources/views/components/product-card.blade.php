@props(['product', 'store'])

<div class="flex product-card flex-col h-full bg-white rounded-lg overflow-hidden shadow-md hover:shadow-lg transition-shadow duration-300">
        {!! \App\Models\Product::productSalesPage( $store->slug, $product->id, false) !!}
        <div class="relative">
            <a href="{{ url($store->slug . '/product/' . $product->slug) }}">
                {{-- GAP-274: the <img> is UNCHANGED; the <source> offers narrower WebP copies when
                     they exist and is an empty string when they do not. --}}
                <picture>
                {!! storefront_webp_source($product->cover_image_path, \App\Support\Storefront\StorefrontImageSizes::PRODUCT_CARD, $product->store_id) !!}
                <img src="{{ storefront_image($product->cover_image_path) }}"
                width="400" height="400"
                alt="{{ $product->name }}"
                loading="lazy" decoding="async"
                class="w-full h-80 object-cover object-top product-image" />
                </picture>
            </a>
        
            {{-- MKT-010(c) / GAP-220 RTL, 2026-12-13: `end-4`, the LOGICAL inset.

                 THE THREE THEMES WERE FIXED AND THIS COPY WAS NOT. `GAP-220` moved the rail to
                 `end-4` in greentic, techzonix and stylique on the stated ground that "one theme
                 mirroring alone is a different layout rather than a fix" -- and left the FOURTH
                 copy, this one, on the physical `right-4`. `CLAUDE.md` records that a storefront
                 view exists in four copies and that the theme's own wins through `Theme::set()`
                 -> `prependLocation()`, so this is the copy a store resolves when no theme view
                 matches, and it held the wishlist control AND the conversion-action hook at
                 `right: 16px` in both directions.

                 NOT RE-MEASURED IN A BROWSER HERE, and saying so matters: whether `end-4` emits a
                 rule at all is a property of the theme's BUNDLED Tailwind runtime JIT, which the
                 three themes' own comments record measuring in Chromium (`end-*` ->
                 `inset-inline-end`). This change makes the fourth copy agree with them.
                 `ConversionRailLogicalInsetTest` is the ratchet, over all four copies. --}}
            <div class="absolute top-4 end-4">
                <button aria-label="{{ $product->in_whishlist ? __('Remove from Wishlist') : __('Add to Wishlist') }}" class="wishlist-btn wishbtn-globaly {{ $product->in_whishlist ? 'active' : ''}} relative flex bg-white rounded p-2 border" 
                        product_id="{{ $product->id }}"
                        in_wishlist="{{ $product->in_whishlist ? 'remove' : 'add' }}">
                        <i class="ti ti-heart text-gray-600"></i>
                    </button>
                    {!! \App\Models\Product::actionLinks( $store, $product) !!}
                </div>
            </div>
        <div class="h-full flex flex-col">
            <div class="p-4 pb-0 flex-1">
                <h3 class="font-medium mb-1 text-lg">
                <a href="{{ url($store->slug . '/product/' . $product->slug) }}">{{ $product->name }}</a>
                </h3>
                <p class="text-gray-500 text-sm mb-2 line-clamp-2">
                {{ Str::limit(strip_tags($product->description), 100) }}
                </p>
            </div>
            <div class="p-4 pt-0 flex justify-between items-center">
                @if ($product->variant_product == 0)
                <div>
                    <span class="font-bold text-lg">
                    {!! \App\Models\Product::getProductPrice($product, $store) !!}
                    </span>
                </div>
                @else
                <span class="font-bold text-lg">
                    <ins>{{ __('In Variant') }}</ins>
                </span>
                @endif
                <button aria-label="{{ __('Add to Cart') }}" class="addtocart-btn btn addcart-btn-globaly bg-[var(--primary-color)] text-white px-3 py-1 rounded hover:bg-opacity-90 transition-colors duration-300"
                tabindex="0"
                product_id="{{ $product->id }}"
                variant_id="0"
                qty="1">
                <span>{{ __('Add to cart') }}</span>
                </button>
                {!! \App\Models\Product::ProductcardButton($store->slug, $product) !!}
            </div>
        </div>
</div>