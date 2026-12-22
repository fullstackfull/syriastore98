@extends('front_end.layouts.app')
@section('page-title')
    {{ __('Products') }}
@endsection

@section('content')

    @if ($themeSettings['product_page_status'] && $themeSettings['product_page_status'] == '1')

    <section class="lg:pt-20 pt-10 bg-gray-50">
        <div class="md:container w-full mx-auto px-4">
            <div class="bg-white rounded-lg shadow-sm overflow-hidden">
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 p-4 md:p-8">
                    <!-- Product Images -->
                     <div>
                        <!-- Main Image -->
                        <div class="swiper main-image-slider mb-4">
                            <div class="swiper-wrapper">
                                @if (!empty($product->Sub_image($product->id)['data']))
                                    @foreach ($product->Sub_image($product->id)['data'] as $item)
                                    <div class="swiper-slide">
                                        <div class="relative pt-[65%] border bg-gray-100 rounded-lg overflow-hidden">
                                        {{-- GAP-274: the <img> below is UNCHANGED. The <source> offers narrower WebP
                                             copies when they exist and is an empty string when they do not, so a store
                                             whose images predate the variant pipeline renders exactly as before. --}}
                                        <picture>
                                        {!! storefront_webp_source($item->image_path, \App\Support\Storefront\StorefrontImageSizes::PRODUCT_MAIN, $product->store_id) !!}
                                        <img src="{{ storefront_image($item->image_path) }}" alt="{{ $product->name }}"
                                            @if ($loop->first) loading="eager" fetchpriority="high" @else loading="lazy" decoding="async" @endif
                                            class="w-full h-full absolute top-0 left-0 object-contain" />
                                        </picture>
                                        </div>
                                    </div>
                                    @endforeach
                                @else
                                    <div class="swiper-slide">
                                        <div class="relative pt-[65%] border bg-gray-100 rounded-lg overflow-hidden">
                                        <picture>
                                        {!! storefront_webp_source($product->cover_image_path, \App\Support\Storefront\StorefrontImageSizes::PRODUCT_MAIN, $product->store_id) !!}
                                        <img src="{{ storefront_image($product->cover_image_path) }}" alt="{{ $product->name }}"
                                            loading="eager" fetchpriority="high"
                                            class="w-full h-full absolute top-0 left-0 object-contain" />
                                        </picture>
                                        </div>
                                    </div>
                                @endif
                            </div>
                            <!-- Add Navigation -->
                            <div class="arrow-wrapper">
                            <div class="swiper-button-next pdp-arrow">
                            </div>
                            <div class="swiper-button-prev pdp-arrow">
                            </div>
                            </div>
                        </div>
                        <!-- Thumbnail Images -->
                        <div class="swiper thumbnail-slider">
                            <div class="swiper-wrapper">
                                @if (!empty($product->Sub_image($product->id)['data']))
                                    @foreach ($product->Sub_image($product->id)['data'] as $item)
                                    <div class="swiper-slide">
                                        <div
                                        class="relative pt-[90%] thumb-image rounded-lg overflow-hidden border bg-gray-100 cursor-pointer">
                                        <picture>
                                        {!! storefront_webp_source($item->image_path, \App\Support\Storefront\StorefrontImageSizes::PRODUCT_THUMBNAIL, $product->store_id) !!}
                                        <img src="{{ storefront_image($item->image_path) }}" alt="{{ $product->name }}"
                                            loading="lazy" decoding="async"
                                            class="absolute top-0 left-0 w-full h-full object-contain" />
                                        </picture>
                                        </div>
                                    </div>
                                    @endforeach
                                @else
                                <div class="swiper-slide">
                                    <div class="relative pt-[90%] thumb-image rounded-lg overflow-hidden border bg-gray-100 cursor-pointer">
                                    <picture>
                                    {!! storefront_webp_source($product->cover_image_path, \App\Support\Storefront\StorefrontImageSizes::PRODUCT_THUMBNAIL, $product->store_id) !!}
                                    <img src="{{ storefront_image($product->cover_image_path) }}" alt="{{ $product->name }}"
                                        loading="lazy" decoding="async"
                                        class="absolute top-0 left-0 w-full h-full object-contain" />
                                    </picture>
                                    </div>
                                </div>
                                @endif
                            
                            
                            </div>
                        </div>
                    </div>
                    <!-- Product Info -->
                    <div>
                        @if(isset($product->label) && !empty($product->label))
                            <div class="flex items-center mb-3">
                                <span class="bg-primary/10 text-primary text-xs font-bold px-2 py-1 rounded-md mr-2">
                                    {{ ucfirst(optional($product->label)->name ?? '') }}
                                </span>
                            </div>
                        @endif
                        <h2 class="font-bold text-2xl md:text-3xl mb-2">{{ $product->name }}</h2>

                        {{-- <div class="flex flex-wrap items-center gap-2 mb-4">
                            <div class="flex text-yellow-400">
                                @for ($i = 0; $i < 5; $i++)
                                    <i class="fas fa-star {{ $i < $product->average_rating ? 'text-warning' : '' }}"></i>
                                @endfor
                            </div>
                            <span class="text-gray-600 text-sm">{{ $product->average_rating }}.0 /<span>{{ __('5.0') }}</span></span>
                        </div> --}}

                        <div class="md:mb-6 mb-4">
                            <div class="flex items-baseline md:mb-4 mb-2">
                                <span class="font-bold sm:text-3xl text-xl text-primary-dark mr-3 product-price-amount">
                                    {!! \App\Models\Product::getProductPrice($product, $store) !!}
                                </span>
                            </div>
                            {{--
                                `PRICE-006` (owner ruling 2026-12-13) -- HOW THIS PRICE IS MADE UP.

                                DIRECTLY UNDER THE PRICE, because that is the figure it explains; a
                                panel further down the page would be read as being about something
                                else. Collapsed by default, so the page a shopper came to read is
                                unchanged until they ask.

                                EVERY FIGURE IS `App\Services\Commerce\ShopperPriceExplanation`'s,
                                which asks the shipped pricing engine what one unit costs today and
                                withdraws the whole breakdown if its rows do not add up to that
                                answer. `$ssPriceBreakdown` is `[]` for a variant product -- see
                                `HomeController::product_detail()` for why that is correct and not
                                an omission -- and the partial then renders nothing.
                            --}}
                            @include('front_end.partials.price-breakdown', [
                                'ssPriceBreakdown' => $ssPriceBreakdown ?? [],
                            ])
                            {{--
                                `INV-004` / `INV-006` / `INV-009` — THE SHOPPER IS TOLD WHAT THEY ARE BUYING.

                                THIS BLOCK USED TO DECIDE EVERYTHING ON ONE CONDITION:

                                    @if ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')

                                so EVERY product that counts its stock printed "In Stock" -- at
                                `product_stock = 0` and at `-3`. The engine refuses that order
                                (`PaymentController::assertStockAvailable()`, since the owner's `J74`),
                                so the page invited a checkout that fails; a product whose merchant HAD
                                given explicit permission to order beyond stock looked identical to one
                                on the shelf, which is `INV-006`'s «صريح» absent on the shop side; and a
                                negative column was printed as availability, which `INV-009` forbids.

                                `App\Support\Commerce\SaleAvailability` decides the three words and
                                nothing else -- it asks `BackorderPolicy::permitsOversell()` for the
                                permission and `InventoryQuantities::availableUnits()` for the clamp, so
                                there is no second oversell vocabulary and no second clamp in this view.
                                NOTHING HERE REFUSES AN ORDER: the gate is still the conditional
                                `UPDATE ... WHERE product_stock >= ?` and the pre-flight above it.

                                A VARIANT PRODUCT IS LEFT EXACTLY AS IT WAS. Its sellable figure is on
                                the chosen variant's row, and `front-theme.js` already rewrites
                                `.stock_status` from the price endpoint when one is picked. Deciding this
                                label from the PARENT's `product_stock` would mislabel every variant
                                product whose parent reads 0 while its variants hold stock -- a
                                regression in the direction of refusing a sale that is fine. So the
                                neutral in-stock arm is kept for them, and
                                `ShopperIsToldWhatTheyAreBuyingTest::test_a_variant_product_is_unchanged`
                                pins the boundary.

                                `$ssAvailability['sellable']` AND NOT THE STATE decides the button
                                below, so a future fourth state cannot silently remove an add-to-cart.

                                COLOURS: the two arms keep the measured values. `text-green-600`
                                (#16a34a) is 3.30:1 on white against a 4.5:1 floor and `green-700`
                                (#15803d) is 5.02:1 (P03-A-03); the dark value cannot be a utility --
                                a darker green on rgb(38,43,51) is worse, not better -- so it is set in
                                `public/css/storefront-appearance.css`, scoped to this component. The
                                BACKORDER arm reuses the same green pair rather than introducing an
                                amber one: `storefront-appearance.css` re-points a FIXED set of
                                utilities at dark-mode tokens, so `text-amber-700` would have stayed
                                light on a dark page while looking correct in every light-mode check --
                                the exact shape that let 18 contrast failures survive a stylesheet that
                                had already been fixed.
                            --}}
                            {{-- `INV-002`, 2026-12-06: THE PAGE ASKS THE LEDGER, because this is a
                                 page a shopper commits from. ONE query for one row -- a catalogue
                                 listing passes nothing and stays one query per page, which is why
                                 the argument is a figure rather than a lookup inside the predicate.
                                 The store is the ROUTE'S own (`getStore($slug)`), never a request
                                 value: `getCurrentStore()` reads the `web` guard and answers for a
                                 merchant's panel session on a shopper's page. --}}
                            @php
                                $ssAvailability = $product->variant_product
                                    ? ['state' => \App\Support\Commerce\SaleAvailability::IN_STOCK, 'sellable' => true]
                                    : \App\Support\Commerce\SaleAvailability::forRow(
                                        $product,
                                        \App\Support\Commerce\SaleAvailability::storeCountsStock($store),
                                        false,
                                        \App\Services\StockHolds::bindingHeldFor($store->id ?? null, $product->id)
                                    );
                            @endphp
                             {{-- `! sellable` RATHER THAN A STATE LIST, so a state added later is
                                  styled by what it means instead of being quietly mislabelled
                                  green: `HELD_FOR_OTHERS` arrived on 2026-12-06 and would have been
                                  printed as "In Stock" by a `=== OUT_OF_STOCK` test. --}}
                             @if (! ($ssAvailability['sellable'] ?? true))
                                <p class="stock_status_color text-red-600 flex items-center mb-1" product_id="{{ $product->id }}"
                                    variant_id="{{ $product->default_variant_id }}" qty="1">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"
                                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                                        stroke-linejoin="round" class="h-4 w-4 mr-1">
                                        <path d="M22 11.08V12a10 10 0 border-t border-b py-6 mb-6 1-5.93-9.14" />
                                        <path d="m9 11 3 3L22 4" />
                                    </svg>
                                    <span class="stock_status">{{ \App\Support\Commerce\SaleAvailability::label($ssAvailability['state']) }}</span>
                                </p>
                             @else
                                <p class="stock_status_color text-green-700 flex items-center" product_id="{{ $product->id }}"
                                    variant_id="{{ $product->default_variant_id }}" qty="1">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"
                                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                                        stroke-linejoin="round" class="h-4 w-4 mr-1">
                                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14" />
                                        <path d="m9 11 3 3L22 4" />
                                    </svg>
                                    <span class="stock_status">{{ \App\Support\Commerce\SaleAvailability::label($ssAvailability['state']) }}</span>
                                </p>
                            @endif

                            {{-- `INV-006`'s «صريح» in a sentence, not only in a label: a shopper
                                 agreeing to wait must be told they are waiting. `role="status"`
                                 because `front-theme.js` rewrites the label above by AJAX on a
                                 variant change, so a screen-reader user is otherwise never told the
                                 availability changed. `polite`: information, not an interruption. --}}
                            @php $ssAvailabilityNote = \App\Support\Commerce\SaleAvailability::note($ssAvailability['state']); @endphp
                            @if ($ssAvailabilityNote !== '')
                                <p class="text-gray-700 text-sm mt-1" role="status" aria-live="polite"
                                   data-ss-availability="{{ $ssAvailability['state'] }}">{{ $ssAvailabilityNote }}</p>
                            @endif

                            {{-- `INV-006` — THE DATE A PERMITTED BACKORDER IS PROMISED FOR.
                                 The merchant's store-level default and this per-product date were
                                 built into `BackorderPromises`; this is the shopper half its docblock
                                 reserved for the storefront. `promisedArrivalNote()` prints nothing
                                 unless the state is BACKORDER, so a date can never appear on a line
                                 the shop will refuse — the date is information about an
                                 already-permitted sale, never a permission. The store is the ROUTE'S
                                 own (`$store` = `getStore($slug)`), never a request value, and
                                 `BackorderPromises` keys its per-store document on `store_id`
                                 explicitly; a variant product's parent column is not its figure, so
                                 it carries no promise here (the price endpoint's JS owns that line).
                                 Same `text-gray-700 text-sm mt-1` as the note above, so the dark-mode
                                 mapping and the measured contrast are the ones already verified. --}}
                            @php
                                $ssPromisedDate = $product->variant_product
                                    ? null
                                    : \App\Services\Commerce\BackorderPromises::promisedDateFor($store->id ?? null, $product->id);
                                $ssPromisedArrival = \App\Support\Commerce\SaleAvailability::promisedArrivalNote(
                                    $ssAvailability['state'] ?? '',
                                    $ssPromisedDate
                                );
                            @endphp
                            @if ($ssPromisedArrival !== '')
                                <p class="text-gray-700 text-sm mt-1" role="status" aria-live="polite"
                                   data-ss-promised-date="{{ $ssPromisedDate }}">{{ $ssPromisedArrival }}</p>
                            @endif
                        </div>

                        <div class="border-t border-b md:py-6 py-4 md:mb-6 mb-4">
                            {!! $product->description !!}
                        </div>

                        <div class="md:mb-6 mb-4">
                            <form class="variant_form">
                {{-- P03-A-03. THE WHOLE STEPPER WAS UNOPERABLE BY A SCREEN READER.
                     Both buttons held a single `<i>` and nothing else, and the `<input>` between
                     them had no id and no label -- so assistive technology announced "button",
                     an unnamed text field, and "button". axe measured 32 `button-name` and 16
                     `label` nodes here and ZERO on the four routes the Phase 03 sweep scanned,
                     which is why nothing caught it: this surface was never in the sweep.
                     The visible "quantity:" text was already here and already translated; it is
                     now a real `<label for>` rather than an `<h3>`, so the association works for
                     a pointer user as well as a screen-reader user. The two icon-only buttons get
                     `aria-label`, which is the right mechanism for a control with no text, and
                     their icons are marked decorative so the name is not read twice. --}}
                                <div class="mb-5 quantity-wrp quantity-select flex gap-3 items-center">
                                    <label for="product-quantity-{{ $product->id }}" class="font-semibold">{{ __('quantity:') }}</label>
                                    <div class="flex items-center">
                                        <button type="button" aria-label="{{ __('Decrease quantity') }}"
                                            class="quantity-decrement change_price w-10 h-10 bg-gray-100 flex items-center justify-center ltr:rounded-l-md rtl:rounded-r-md border ltr:border-r-0 rtl:border-l-0 border-gray-300 hover:bg-gray-200" data-product="{{ $product->id}}">
                                            <i class="fas fa-minus" aria-hidden="true"></i>
                                        </button>
                                        <input type="text" id="product-quantity-{{ $product->id }}" class="quantity w-14 h-10 border border-gray-300 text-center product-quantity" data-cke-saved-name="quantity"
                                            name="quantity" value="1" min="1" max="10" data-product="{{ $product->id}}">
                                        <button type="button" aria-label="{{ __('Increase quantity') }}"
                                            class="quantity-increment change_price w-10 h-10 bg-gray-100 flex items-center justify-center ltr:rounded-r-md rtl:rounded-l-md border ltr:border-l-0 rtl:border-r-0 border-gray-300 hover:bg-gray-200" data-product="{{ $product->id}}">
                                            <i class="fas fa-plus" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                </div>
                                
                                    @include('front_end.common.product.variant')
                            </form>
                            {{-- `INV-004`: no add-to-cart for something the checkout will refuse. Keyed on
                                 `sellable` and not on the state -- see the availability block above. This
                                 was `track_stock == 0 && stock_status == 'out_of_stock'`, which offered
                                 the button for every stock-counting product at zero and at a negative. --}}
                            {{-- `PRD-003`: AND NO ADD-TO-CART BESIDE A PERSONALISATION FORM THAT
                                 WOULD BYPASS IT. When this product offers customisation fields the
                                 form below is the way to buy it, and this button — which posts
                                 `product_id`/`variant_id`/`qty` off its own ATTRIBUTES and can
                                 carry no field map — would be refused by the writer's `PRD-003`
                                 gate for any required field, so offering it means offering a
                                 control that errors. The module buttons in `card_button`
                                 (QuickCheckout, SkipCart, PreOrder) go with it for the stronger
                                 reason: they bypass the basket entirely, so an item bought through
                                 one would carry no answers at all.

                                 KEYED ON THE OFFER AND NOT ON `required`, deliberately. A product
                                 whose fields are all optional still has a chosen-versus-plain
                                 distinction, and two controls that write different things into one
                                 basket line is how a shopper ends up with the wrong one. --}}
                            @if (! $ssAvailability['sellable'])
                            @elseif (!empty($ssPersonalisation) && !empty($ssPersonalisation['fields']))
                            @else
                            <button class="btn-primary max-w-sm w-full addtocart-btn btn addcart-btn  addcart-btn-globaly price-wise-btn product_var_option" product_id="{{ $product->id }}" variant_id="{{ $product->default_variant_id }}" qty="1">
                                    <i class="fa-solid fa-cart-shopping"></i>
                                   {{ __('Add to cart') }}
                            </button>
                          
                                {!! \App\Models\Product::ProductcardButton($slug, $product) !!}
                            @endif
                            {{-- `CUST-005` «المفضلة» -- saving the product, with or without script.
                                 OUTSIDE the sellable branch above on purpose: wanting to be told
                                 about something that is out of stock is exactly when a shopper
                                 saves it, so the control is offered whether or not the product can
                                 be bought today. The include renders a form for a signed-in
                                 shopper and a link to the store's own login for everybody else;
                                 the page had no favourite control of any kind before this. --}}
                            @include('front_end.partials.favourite-toggle')
                        </div>
                        {{-- `PRD-003` — the shopper's personalisation form, placed where the
                             shopper decides: directly under the add-to-cart region for this
                             product and BEFORE the bundle selector, because filling it in IS
                             buying this product, while a bundle is an alternative way of buying
                             it. The include renders NOTHING when this product offers no
                             customisation field and nothing when `product_customisations` has not
                             been created, so a page without one is byte-identical to the page
                             before this feature existed, and `ShopperPersonalisationFormTest`
                             asserts that in both directions.

                             `INV-004`: AND NOT FOR SOMETHING THE CHECKOUT WILL REFUSE. The same
                             rule the add-to-cart button above is keyed on, and the first version
                             of this include was OUTSIDE it — so an out-of-stock personalisable
                             product offered a filled-in form whose submit the writer then refused
                             on stock, which is the shopper learning by clicking that `INV-004`
                             exists to prevent. Keyed on `sellable` and not on the state, so a
                             future fourth availability state cannot silently re-offer it; a
                             BACKORDER product is sellable and keeps its form, which is `INV-006`'s
                             explicit permission and is the direction a merchant chose. --}}
                        @if ($ssAvailability['sellable'])
                            @include('front_end.pages.product-personalisation')
                        @endif
                        {{-- `J62` / `PRD-005` clause (ii) -- the shopper's bundle selector, placed
                             where the shopper decides: directly under the add-to-cart for the
                             product itself, because a bundle is an alternative way of buying this
                             product and not a recommendation strip. The include renders NOTHING at
                             all when this product has no bundle definition, and nothing when
                             `carts.bundle_selection` has not been created -- so a page without a
                             bundle is byte-identical to the page before this feature existed, and
                             `ShopperBundleSelectorTest` asserts that in both directions. --}}
                        @include('front_end.pages.bundle-selector')
                        <div class="product-hook">
                            @include('front_end.hooks.product_detail_info_button')
                        </div>
                        <div class="flex flex-col sm:flex-row items-start sm:items-center gap-4 text-sm text-gray-600">
                            @include('front_end.common.product.sale_counter')
                        </div>
                    </div>
                </div>

                <!-- Product Tabs -->
                @include('front_end.theme_common_table')
                
            </div>
        </div>
    </section>

    @endif
     {{-- PRD-005 — the merchant's own complementary products, ABOVE the vendored
          "Frequently bought together" strip the hook renders. Order matters: what the merchant
          stated comes before what a random same-category query produced. The include renders
          nothing at all when the merchant has chosen none. --}}
     @include('front_end.pages.complementary-products')
     {{-- `PRD-006` «وربطها بالثيمات». The merchant's own PLACED collection for this slot
          (`CollectionSlot::PRODUCT_RELATED`, labelled *"Product page, goes well with"*), rendered
          by the one shared partial. It goes BELOW the complementary products, which name this
          product specifically, and ABOVE the vendored same-category strip: three statements of
          decreasing specificity, each the merchant's own before anything automatic.

          THE SLOT IS A CONSTANT HERE AND THE STORE IS THE ROUTE'S, and the partial decides the
          theme -- see its header for why a view must not pass `$store->theme_id`. Renders nothing
          at all unless this store has a placement in this slot for the theme being rendered. --}}
     @include('front_end.partials.collection-slot', ['ssSlot' => \App\Support\Catalogue\CollectionSlot::PRODUCT_RELATED])
     @include('front_end.hooks.product_detail_slider')
    {{-- tab section. --}}
    @include('front_end.pages.bestseller')
@endsection

