@props(['product', 'store'])

    {{-- `relative` ADDED FOR MKT-010. greentic was the one theme whose product card never called
         `Product::actionLinks()`, so its quick-view / compare / PDF / CSV buttons did not exist at
         all -- the parity gap `GAP-220` records. The other two themes place the hook inside an
         already-`absolute` container, so this card needs a containing block of its own.

         SAFE: the only absolutely-positioned descendant that existed (the label badge) sits inside
         the inner `div.relative` below and still resolves to that one. --}}
    <div
        class="bg-white product-card rounded-lg shadow-lg overflow-hidden transition duration-300 group flex flex-col border border-gray-100 h-full relative">
        {!! \App\Models\Product::productSalesPage( $store->slug, $product->id, false) !!}

        {{-- GAP-220 RTL, THE REMAINING HALF, NOW DONE IN ALL THREE THEMES AT ONCE.

             This container used to carry the PHYSICAL inset, deliberately: the other two themes
             carried it too, and mirroring greentic alone would have been a different layout rather
             than a fix. All three now carry the LOGICAL one, so that reason is spent.

             MEASURED in Chromium, not taken from Tailwind's documentation -- the storefront loads
             the RUNTIME JIT (`themes/greentic/assets/js/tailwind.js`), so whether a logical utility
             produces a rule at all is a property of THAT bundled copy. Before: computed
             `right: 16px` in both directions, 17px from the card's right edge in Arabic as well,
             sitting over the mirrored content. --}}
        <div class="absolute top-4 end-4 z-10">
            {!! \App\Models\Product::actionLinks( $store, $product) !!}
        </div>
        
        <a href="{{ route('page.product', [$store->slug, $product->slug]) }}" class="relative">
            <div class="h-60 relative overflow-hidden product-img p-3">
                {{-- GAP-274: the <img> gains the loading policy the markup half gave the other 46
                     tags -- this file is outside the trees that census reads, which is how it kept
                     both the browser default and a shipped demo alt that announced every product in
                     the catalogue as one named onion. --}}
                <picture>
                {!! storefront_webp_source($product->cover_image_path, \App\Support\Storefront\StorefrontImageSizes::PRODUCT_CARD, $product->store_id) !!}
                <img src="{{ storefront_image($product->cover_image_path) }}" alt="{{ $product->name }}"
                    loading="lazy" decoding="async"
                    class="w-full h-full object-contain group-hover:scale-105 transition duration-500">
                </picture>
                @if(isset($product->label) && !empty($product->label))
                    {{-- MKT-010(c), 2026-12-13: `start-4`, not `left-4`.

                         THE SAME CARD'S RAIL WAS MIRRORED AND THIS BADGE WAS MISSED, which is the
                         half a clause written about "the conversion rail" does not cover. The
                         product label sits opposite the rail: in English top-left against the
                         rail's top-right, and in Arabic both must swap. `left-4` keeps it
                         physically left in both directions, so in Arabic the label and the
                         mirrored rail end up on the SAME side of the card.

                         A ratchet that forbids one physical inset on a card while permitting the
                         other is incoherent, so `ConversionRailLogicalInsetTest` refuses both and
                         this is changed with the fallback copy's rail in one commit. --}}
                    <div class="absolute top-4 start-4 flex flex-col gap-2">
                        <span class="bg-accent text-white text-xs font-bold px-2 py-1 rounded-md shadow-sm">{{ optional($product->label)->name ?? '' }}</span>
                    </div>
                @endif
            </div>
        </a>
        <div class="p-4 flex flex-col justify-between flex-1 gap-4">
            <div class="flex flex-col">
                @include('front_end.hooks.product_rating')
                <h3
                    class="font-semibold text-gray-800 mb-2 group-hover:text-primary transition-colors text-lg line-clamp-1">
                    <a href="{{ route('page.product', [$store->slug, $product->slug]) }}" class="hover:text-primary transition">{{ $product->name }}</a>
                </h3>
                <p class="text-sm text-gray-600 line-clamp-2">{!! strip_tags($product->description) !!}</p>
            </div>
            <div
                class="flex justify-between items-center mt-auto border-t border-gray-100 pt-3 gap-1">
                <div class="flex flex-wrap gap-1 items-center">
                    @if($product->variant_product == 0)
                        {!! \App\Models\Product::getProductPrice($product, $store) !!}
                    @else
                        <span class="product_final_price">{{ __('In Variant') }}</span>
                    @endif
                </div>
                <div class="flex gap-2">
                    <button aria-label="{{ $product->in_whishlist ? __('Remove from Wishlist') : __('Add to Wishlist') }}" class="wishlist-btn wishbtn-globaly {{ $product->in_whishlist ? 'active' : ''}} h-8 w-8 md:h-10 md:w-10 md:text-base text-sm flex items-center justify-center bg-gray-100 hover:bg-gray-200 text-gray-600 hover:text-rose-500 p-2 rounded-full transition-all duration-200 border border-gray-200" 
                        product_id="{{ $product->id }}"
                        in_wishlist="{{ $product->in_whishlist ? 'remove' : 'add' }}">
                        <i class="fas fa-heart"></i>
                    </button>
                    {!! \App\Models\Product::ProductcardButton($store->slug, $product) !!}
                    <button aria-label="{{ __('Add to Cart') }}" class="addtocart-btn btn addcart-btn-globaly cart-btn h-8 w-8 md:h-10 md:w-10 md:text-base text-sm flex items-center justify-center bg-primary hover:bg-primary-dark text-white p-2 rounded-full transition-all duration-200 shadow-sm hover:shadow"
                        product_id="{{ $product->id }}" variant_id="0">
                        <i class="fas fa-shopping-cart"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>
