@php
    /*
     * GAP-262 -- WHICH FORM A METHOD GETS IS DECIDED BY ITS KIND, NOT BY ITS NAME.
     *
     * These three buttons used to compare $shippingMethod['method_name'] -- free text the merchant
     * typed into the zone form's tags input -- against the same English literals the storefront
     * priced by. So a merchant whose method is named in Arabic got NO edit button at all: they
     * could not set its cost, configure its free-shipping condition, or do anything with it, while
     * the storefront quoted it at zero and they absorbed the carrier's charge.
     *
     * That is the merchant-side half of GAP-262, and it is why fixing only the two pricing doors
     * would have been a fix nobody could use: a method must be configurable in the language its
     * owner named it in. ShippingMethodKind::of() answers from the stable method_type column and
     * falls back to a deterministic read-time map over the platform's own four names, so every row
     * that exists today keeps exactly the button it has now.
     *
     * A method whose kind is UNKNOWN still gets no button, exactly as before -- there is no form
     * for a kind the application does not understand, and inventing one would be a product decision
     * rather than this repair.
     */
    $ssMethodKind = \App\Support\Shipping\ShippingMethodKind::of($shippingMethod);
@endphp
<span class="d-flex gap-1 justify-content-end">
@if ($ssMethodKind === \App\Support\Shipping\ShippingMethodKind::FLAT_RATE)
    <button aria-label="{{ __('Edit Shipping Method') }}" class="ss-btn ss-btn--sm ss-btn--icon ss-btn--ghost" data-url="{{ route('shipping-method.edit', $shippingMethod['id']) }}"
        data-size="lg" data-ajax-popup="true" data-title="{{ __('Edit Shipping Method') }}"  data-bs-toggle="tooltip"
        title="{{ __('Edit') }}"> <i class="ti ti-pencil" aria-hidden="true"></i>
    </button>
@elseif($ssMethodKind === \App\Support\Shipping\ShippingMethodKind::FREE_SHIPPING)
    <button aria-label="{{ __('Edit Shipping Method') }}" class="ss-btn ss-btn--sm ss-btn--icon ss-btn--ghost" data-url="{{ route('free-shipping.edit', $shippingMethod['id']) }}"
        data-size="md" data-ajax-popup="true" data-title="{{ __('Edit Shipping Method') }}"  data-bs-toggle="tooltip"
        title="{{ __('Edit') }}"> <i class="ti ti-pencil" aria-hidden="true"></i>
    </button>
@elseif($ssMethodKind === \App\Support\Shipping\ShippingMethodKind::LOCAL_PICKUP)
    <button aria-label="{{ __('Edit Shipping Method') }}" class="ss-btn ss-btn--sm ss-btn--icon ss-btn--ghost" data-url="{{ route('local-shipping.edit', $shippingMethod['id']) }}"
        data-size="md" data-ajax-popup="true" data-title="{{ __('Edit Shipping Method') }}"  data-bs-toggle="tooltip"
        title="{{ __('Edit') }}"> <i class="ti ti-pencil" aria-hidden="true"></i>
    </button>
@endif
</span>
