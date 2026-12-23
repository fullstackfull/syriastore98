<div class="bg-gray-50 border md:p-6 p-4 rounded-lg shadow-sm sticky top-[20px]">
    <h2 class="font-bold text-xl mb-6">{{ __('Order Summary') }}: <span class="checkout-cartcount">[{{ $response->data->cart_total_product }}]</span></h2>

    {{-- THE SAME NOTICE, AND THIS IS THE PLACE IT MATTERS MOST: this block is the last thing a
         shopper reads before paying, so a line that vanished without explanation is a trust
         failure here rather than a cosmetic one. Same shared partial as the cart page, so the two
         cannot drift. See GAP-241 / GAP-245. --}}
    @include('front_end.partials.cart-unavailable-notice')
    {{-- `J62` / `PRD-005` clause (ii): every bundle in the basket, re-validated
         against the merchant's CURRENT definition, with a one-click remove. Renders
         nothing when the basket holds no bundle, and nothing where
         `carts.bundle_selection` has not been created. --}}
    @include('front_end.partials.cart-bundle-notice')

    <!-- Order Items -->
    <div class="space-y-4 mb-6">
        @if (!empty($response->data->cart_total_product))
            @foreach ($response->data->product_list as $product)
                <div class="flex items-start gap-3 pb-3 border-b">
                    <input type="hidden" id="product_id" value="{{ $product->product_id }}" >
                    <input type="hidden" id="product_qty" value="{{ $product->qty }}">
                    <div class="h-20 w-20 flex-shrink-0 border bg-gray-100 rounded-lg">
                        <a href="{{ route('page.product', [$slug, getProductSlug($product->product_id)]) }}">
                            <picture>
                            {{-- GAP-274 second half: the <img> is UNCHANGED; the <source> offers
                                 narrower WebP copies when they exist and is an empty string when
                                 they do not. --}}
                            {!! storefront_webp_source($product->image, \App\Support\Storefront\StorefrontImageSizes::LINE_THUMBNAIL, $store->id ?? null) !!}
                            <img loading="lazy" decoding="async" src="{{ storefront_image($product->image) }}" alt="cart-image" class="h-full w-full object-contain rounded-lg">
                            </picture>
                        </a>
                    </div>
                    <div class="flex-grow">
                        <h3 class="font-medium mb-1"><a href="{{ route('page.product', [$slug, getProductSlug($product->product_id)]) }}">{{ $product->name }}</a></h3>
                        <p class="text-sm text-gray-500">
                            @if ($product->variant_id != 0)
                            {!! \App\Models\ProductVariant::variantlist($product->variant_id) !!}
                            @endif
                        </p>
                        <p class="text-sm text-gray-500">{{ $product->qty . ' x ' . currency_format_with_sym($product->final_price / $product->qty, $store->id) }}</p>
                        {{-- `INV-006`: the LAST screen before payment. If the note is anywhere, it
                             has to be here. --}}
                        @include('front_end.partials.cart-line-availability')
                        @include('front_end.partials.cart-line-bundle')
                        @include('front_end.partials.cart-line-customisation')
                    </div>
                    <div class="price">
                        {!! \App\Models\Product::ManageCheckoutPrice($product, $store) !!}
                    </div>
                </div>
            @endforeach
        @else
            <div class="flex items-start gap-3 pb-3 border-b">
                {{ __('You have no items in your shopping cart.') }}
            </div>
        @endif
    </div>

    <!-- Shipping -->
    @if(isset($plan) && $plan->shipping_method == 'on')
        <div class="pb-4 mb-4 border-b">
            <div class="flex">
                {{-- @if(auth('customers')->user())
                    <div class="chnage_address">
                        <a href="{{ route('my-account.index',$slug) }}">{{ __('Change Address')}}</a>
                    </div>
                @endif --}}

                <div class="shiping-type">
                    <h5 id="shipping_lable" class="d-none font-semibold mb-4 text-lg">{{__('Select Shipping')}}</h5>
                    <div class="radio-group change_shipping space-y-3" id="shipping_location_content" >

                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- `PRD-005` clause (iii): the same suggestions as the cart page, from the same partial, so
         the two surfaces cannot drift. Last chance to add something that goes with the order --
         and still an offer, so it carries no urgency and no pre-ticked anything. --}}
    @include('front_end.partials.complement-rail')

    <!-- Coupon Code -->
    <div class="pb-4 mb-4 border-b">
        <div class="flex">
            <input class="p-2 form-input ltr:rounded-tr-none rtl:rounded-tl-none  ltr:rounded-br-none rtl:rounded-bl-none coupon_code" aria-label="{{ __('Enter coupon code') }}" placeholder="{{ __('Enter coupon code') }}" name="coupon" type="text" value="">
            <a class="bg-primary hover:bg-primary-dark text-white px-4 py-2 ltr:rounded-r-md rtl:rounded-l-md transition checkout-btn apply_coupon">
                {{ __('Apply') }}
            </a>
        </div>
    </div>

    <!-- Order Totals -->
    <div class="space-y-2 mb-6">
        <div class="flex justify-between">
            <span>{{ __('Subtotal') }}</span>
            <input type="hidden" value="{{  $response->data->final_price ?? ($response->data->sub_total ?? 0) }}" id="subtotal">
            <span class="font-semibold subtotal">{{  currency_format_with_sym(($response->data->final_price ?? ($response->data->sub_total ?? 0)), $store->id) ?? SetNumberFormat($response->data->final_price ?? ($response->data->sub_total ?? 0)) }}</span>
        </div>
        @if(isset($plan) && $plan->shipping_method == 'on')
            <div class="flex justify-between">
                <span>{{ __('Shipping') }}</span>
                <span class="CURRENCY"></span> <span class="font-semibold shipping_final_price shipping_test_price"> {{ currency_format_with_sym(0, $store->id) ?? SetNumberFormat(0) }} </span>
            </div>
        @endif
        @stack('clubPointPriceShow')
        {{--
            MKT-003 -- THE PROMOTION, SAID WHERE THE SHOPPER PAYS.

            SHOWN ONLY WHEN IT TOOK SOMETHING OFF. A permanent "Promotion 0.00" row on every basket
            is noise that teaches a shopper to stop reading the total, and this project also records
            the opposite failure: a figure that moves with no line to explain it reads as a pricing
            mistake. `total_bogo_price` is additive -- `total_coupon_price` below is still the COUPON
            alone -- and `total_final_price` already has the promotion taken off.

            THIS IS A SAVINGS LINE, NOT A SUBTRACTION, AND THE MINUS FORM WAS WITHDRAWN AFTER BEING
            MEASURED. The `Subtotal` row above prints `final_price`, which the promotion has ALREADY
            been taken off: rendered with a leading minus this column read
            `Subtotal 200.00 / Promotion -100.00 / Total 200.00` on a real three-unit basket, i.e. a
            shopper adding it up finds themselves overcharged by exactly the discount. Printing the
            pre-promotion figure in `Subtotal` instead would need `get_shipping_data`'s `sub_total`
            to move with it -- `front-theme.js` rewrites `.subtotal` from that response on every
            shipping change, so the column would go incoherent again on the first refresh -- and that
            figure is on live screens this slice has no business moving. So the saving is STATED
            rather than subtracted, which is coherent on every refresh path and tells the shopper
            exactly what the promotion gave them.
        --}}
        @if (($response->data->total_bogo_price ?? 0) > 0)
            <div class="flex justify-between">
                <span>
                    {{ __('Promotion') }}
                    @if (! empty($response->data->bogo_sentence))
                        <span class="text-sm opacity-75">({{ $response->data->bogo_sentence }})</span>
                    @endif
                </span>
                <span class="font-semibold bogo_amount_currency">{{ __('You saved') }} {{ currency_format_with_sym(($response->data->total_bogo_price ?? 0), $store->id) ?? SetNumberFormat($response->data->total_bogo_price ?? 0) }}</span>
            </div>
        @endif
        <input type="hidden" value="{{ $response->data->total_coupon_price ?? 0 }}" id="coupon_amount">
        <div class="flex justify-between">
            <span>{{ __('Coupon') }}</span>
            <span class="font-semibold discount_amount_currency"> - {{ currency_format_with_sym(($response->data->total_coupon_price ?? 0), $store->id) ?? SetNumberFormat($response->data->total_coupon_price ?? 0) }} </span>
        </div>
        <div class="flex justify-between tax-line">
            <span>{{ __('Tax') }}</span>
            <span @if (isset($plan) && $plan->shipping_method == 'on') class="CURRENCY" @else class="" @endif></span>
            <span class="font-semibold final_tax_price"> {{ currency_format_with_sym(($response->data->tax_price ?? 0), $store->id) ?? SetNumberFormat($response->data->tax_price ?? 0) }} </span>
        </div>
        <div class="flex justify-between text-lg font-bold pt-2 border-t">
            <span>{{ __('Total') }}</span>
            <span class="text-primary-dark final_amount_currency shipping_total_price" final_total="{{ $response->data->total_sub_price  }}">{{ currency_format_with_sym(($response->data->total_sub_price ?? 0), $store->id) ?? SetNumberFormat($response->data->total_sub_price) }}</span>
        </div>

        {{--
            `PRICE-006` (owner ruling 2026-12-13) -- HOW THAT TOTAL IS MADE UP, on the last screen
            before payment. The same partial and the same service call as the cart page and the
            cart sidebar, so the three can never show different breakdowns of the same basket.

            BELOW the total and not above it, deliberately: the total is what the shopper came to
            this column for, and a breakdown that pushes it down the page makes the important
            figure harder to find. It is a collapsed `<details>` for the same reason.

            IT DOES NOT MOVE THE TOTAL, AND IT CANNOT GO STALE BEHIND ONE. Two separate
            properties, and the second needed work rather than a claim.

            Nothing in the partial carries `.subtotal`, `.final_tax_price`,
            `.discount_amount_currency`, `.shipping_total_price` or `.final_amount_currency`, so
            `getshippingdata()` cannot rewrite a figure inside it -- that is the first property,
            and it is why this panel cannot corrupt the column it sits in.

            But `getshippingdata()` does not re-render this view either: it rewrites those spans
            IN PLACE. Measured by reading `public/assets/js/front-theme.js` -- `checkout_html_2`
            is swapped only by `get_cartlist()`, not by the shipping handler. A panel rendered
            once would therefore have kept stating the old delivery charge beside a total the
            shopper had just watched change. So `CartController::get_shipping_method()` returns
            `price_breakdown_html` built from the figures that response publishes, and the script
            replaces `.ss-pricebreak-slot` with it. Where those figures and the rows disagree the
            service returns no rows and the slot empties, which is the honest answer.
        --}}
        {{-- THE SLOT. `getshippingdata()` replaces the contents of this element with the panel
             the server re-renders for the new delivery charge, so the breakdown and the total
             above it are always the same server computation. An empty slot is a valid state:
             it means the service could not reconcile the rows against the new payable and
             declined to show a breakdown at all. --}}
        <div class="ss-pricebreak-slot">
            @include('front_end.partials.price-breakdown')
        </div>
    </div>

    @include('front_end.hooks.checkout_list')
    <!-- Terms -->
    {{-- <div class="md:mb-6 mb-4">
        <div class="checkbox flex items-start gap-2">
            <input type="checkbox" id="terms"
                class="rounded border-gray-300 text-primary focus:ring-primary mt-1"
                required />
            <label for="terms" class="flex-1 text-s                        m">
                I agree to the <a href="terms-condition.html"
                    class="text-primary hover:underline">Terms & Conditions</a>, <a
                    href="privacy-policy.html" class="text-primary hover:underline">Privacy
                    Policy</a>, and <a href="shipping-return.html"
                    class="text-primary hover:underline">Refund Policy</a>
            </label>
        </div>
    </div> --}}

    <!-- Checkout Button -->
    {{-- <input type="hidden" class="payment_type payment_types" id="payment_type" name="payment_type" value="{{ old('payment_type') }}"> --}}
    <input type="hidden" class="method_id" id="method_id" name="method_id" value="{{ old('method_id') }}">
    <button class="btn-primary w-full continue-btn place_order_submit payfast_form" id="payfast_form" type="submit">
        {{ $themeSettings['checkout_button'] ?? __('Complete Order') }}
    </button>

    <!-- Security Information -->
    {{-- <div class="flex items-center justify-center mt-4 text-sm text-gray-500">
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
            stroke-linejoin="round" class="h-4 w-4 mr-2 flex-shrink-0">
            <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
            <path d="M7 11V7a5 5 0 0 1 10 0v4" />
        </svg>
        Secure checkout - Your data is protected
    </div> --}}
</div>