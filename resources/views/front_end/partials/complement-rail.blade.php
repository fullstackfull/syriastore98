{{--
    `PRD-005` CLAUSE (iii) — WHAT GOES WITH WHAT THE SHOPPER IS ALREADY HOLDING.
    =============================================================================================

    One shared partial, included by the cart page and the checkout summary, which are the two
    surfaces a shopper buys from. The product page has had the merchant's suggestions since
    `PRD-005`'s first slice (`front_end/pages/complementary-products.blade.php`); this is the half
    that was missing, and the reason it matters is that a suggestion on the page of the product the
    shopper has ALREADY decided to buy is a suggestion arriving a decision too early.

    ONE PARTIAL AND NOT TWO, for the reason the availability notice beside it records: the same
    shopper reaches both surfaces, and a shop that suggests something in the basket and forgets it
    at checkout reads as a contradiction. `GAP-241`'s own first fix was a key added on one arm only.

    ---------------------------------------------------------------------------------------------
    IT ADDS THROUGH THE SHOP'S ONE BASKET WRITER.

    Each card is a real form posting `product_id` and `qty` to `complement.add`, which forwards to
    `CartController::product_cartlist()` — the same writer the product page's own button calls over
    AJAX. So the quantity parser, the `P4-F003` store comparison, the explicit `products.store_id`
    predicate, every stock and variant refusal and the guest cookie are that writer's, once. This
    view invents no basket concept, and it works with JavaScript switched off.

    ---------------------------------------------------------------------------------------------
    AN UNSELLABLE SUGGESTION IS SHOWN WITH ITS REASON AND NO ADD BUTTON.

    `ComplementSuggestions` decides that, through `SaleAvailability` — so a suggestion the merchant
    HAS permitted beyond stock (`INV-006`) is still offerable, and the page never refuses a sale
    the engine allows. An item sold in several options says so and links to its page, because
    `product_cartlist()` refuses a variant product with no variant chosen and a one-click add could
    not satisfy it. Nothing is silently dropped: a shopper shown three of four items reads the
    fourth as never having existed (`BundleBasket` §5(b), the same decision).

    ---------------------------------------------------------------------------------------------
    COLOURS ARE DESIGN-SYSTEM CLASSES OR UTILITIES THE DARK LAYER MAPS.

    The storefront loads the Tailwind runtime JIT CDN, so a utility is injected after the theme
    stylesheet and wins on source order, and `public/css/storefront-appearance.css` re-points only
    a FIXED set of them for dark mode — a utility outside that set stays light on a dark page while
    passing every light-mode check, which is how 18 contrast failures survived a stylesheet that
    had already been fixed. `.ss-badge` carries `--ss-*` pairs with explicit values in every theme
    block. `mt-*`, `mb-*`, `gap-*` and `py-*` are block-axis or symmetric spacing: not colours and
    not direction-sensitive, so RTL needs nothing of its own here.

    NO DIRECTIVE NAME AND NO COMMENT DELIMITER IS SPELLED IN THIS COMMENT. Measured three times in
    this lane as two HTTP 500s and nine RISKY tests: the compiler stores raw blocks and pushes
    before it strips comments, and it compiles a directive wherever it appears — a comment and a
    `<script>` block included. `CLAUDE.md` §1 records the trap; say what a directive does.
--}}
@php
    $ssRailLines = $response->data->product_list ?? [];
    $ssRail = \App\Support\Commerce\ComplementSuggestions::forBasket($store ?? null, $ssRailLines);
@endphp

@if (!empty($ssRail))
    <section class="mt-6 mb-4" data-ss-section="complement-rail">
        <h2 class="text-lg font-bold text-gray-900 mb-1">{{ __('Complete your order') }}</h2>
        <p class="text-sm text-gray-600 mb-3">{{ __('This store suggests these to go with what is in your basket.') }}</p>

        <ul class="grid grid-cols-1 sm:grid-cols-2 gap-4 list-none p-0 m-0">
            @foreach ($ssRail as $ssSuggestion)
                @php
                    $ssSuggestedProduct = $ssSuggestion['product'];
                @endphp
                <li class="border border-gray-200 rounded-md p-3 bg-white"
                    data-ss-complement="{{ $ssSuggestedProduct->id }}"
                    @if ($ssSuggestion['reason'] !== '') data-ss-complement-reason="{{ $ssSuggestion['reason'] }}" @endif>
                    <div class="flex items-start gap-3">
                        <div class="h-16 w-16 flex-shrink-0 border border-gray-200 rounded-md bg-gray-100">
                            {{-- The image is DECORATIVE here: the product's name is the link right
                                 beside it, so alt text would make a screen reader read the same
                                 name twice. An empty alt on a decorative image is the rule the
                                 design system's own guidance gives. --}}
                            <a href="{{ url($store->slug . '/product/' . $ssSuggestedProduct->slug) }}" tabindex="-1" aria-hidden="true">
                                <picture>
                                {{-- GAP-274 second half: the <img> is UNCHANGED; the <source> offers
                                     narrower WebP copies when they exist and is an empty string when
                                     they do not. --}}
                                {!! storefront_webp_source($ssSuggestedProduct->cover_image_path ?? null, \App\Support\Storefront\StorefrontImageSizes::COMPLEMENT_THUMBNAIL, $store->id ?? null) !!}
                                <img loading="lazy" decoding="async" src="{{ storefront_image($ssSuggestedProduct->cover_image_path ?? null) }}" alt=""
                                     class="h-full w-full object-contain rounded-md">
                                </picture>
                            </a>
                        </div>

                        <div class="flex-grow">
                            <h3 class="font-medium text-gray-900 m-0">
                                <a href="{{ url($store->slug . '/product/' . $ssSuggestedProduct->slug) }}" class="hover:text-primary">
                                    {{ $ssSuggestedProduct->name }}
                                </a>
                            </h3>

                            @if (!empty($ssSuggestion['because']))
                                <p class="text-sm text-gray-600 mt-1 mb-0">
                                    {{ __('Goes with your :name', ['name' => $ssSuggestion['because']]) }}
                                </p>
                            @endif

                            <p class="font-bold text-gray-900 mt-1 mb-0">
                                {!! \App\Models\Product::getProductPrice($ssSuggestedProduct, $store) !!}
                            </p>

                            @if ($ssSuggestion['offerable'])
                                {{-- A REAL FORM, so the rail works with no script, and the button
                                     NAMES the product: several of these are on one page, and
                                     "Add to basket" four times over tells a screen-reader user
                                     nothing about which one they are on. --}}
                                <form method="POST" action="{{ route('complement.add', $store->slug) }}" class="mt-2">
                                    @csrf
                                    <input type="hidden" name="product_id" value="{{ $ssSuggestedProduct->id }}">
                                    <input type="hidden" name="variant_id" value="0">
                                    <input type="hidden" name="qty" value="1">
                                    <button type="submit" class="btn-primary">
                                        {{ __('Add :name to basket', ['name' => $ssSuggestedProduct->name]) }}
                                    </button>
                                </form>
                            @else
                                <p class="mt-2 mb-0" role="status">
                                    <span class="ss-badge ss-badge--warning">{{ __('Unavailable') }}</span>
                                    <span class="text-sm text-gray-700">{{ $ssSuggestion['message'] }}</span>
                                </p>
                            @endif
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif
