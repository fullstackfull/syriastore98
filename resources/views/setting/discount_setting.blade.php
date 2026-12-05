@php
    $ssStackingMode = $setting[\App\Support\Commerce\DiscountStackPolicy::SETTING]
        ?? \App\Support\Commerce\DiscountStackPolicy::DEFAULT_MODE;

    if (! in_array($ssStackingMode, \App\Support\Commerce\DiscountStackPolicy::MODES, true)) {
        $ssStackingMode = \App\Support\Commerce\DiscountStackPolicy::DEFAULT_MODE;
    }
@endphp
{{--
    Discount rules, on the design system. `PRICE-004` / `PRICE-005` / owner ruling `J18`.

    THE RADIO GROUP IS `<x-ss.choice-group>`, NOT A HAND-ROLLED FIELDSET, and the difference was
    measured rather than assumed. The first version of this panel wrote its own `<fieldset>`,
    `<legend>` and `aria-describedby` -- correct markup, and `MerchantGuidanceCoverageTest` still
    went red: that census lists the views whose grouped radios are NOT yet on the component, so
    hand-rolling the same markup would have LENGTHENED the list of views awaiting the design
    system and lowered its adoption floor by one. The component emits the identical structure
    (`fieldset` + `legend` + `aria-describedby="<name>-group-help"`), so nothing about what a
    screen reader announces changed; what changed is that this panel is now counted as adopting
    it. `:hint` is passed in the QUOTED `:hint="__('...')"` form -- the component's own docblock
    records that an unquoted one arrives as boolean `true` and renders the digit 1 as the group's
    description, which satisfies every association check and says nothing.

    THE STORED VALUE IS RE-VALIDATED HERE TOO. The panel must not render with neither radio
    selected for a store whose row holds something unrecognised: a form posted from that state
    would refuse, and the merchant would see a refusal for a value they never chose. The engine
    (`DiscountStackPolicy::modeFor()`) already falls back the same way, so the screen and the
    charge agree about what an unreadable row means.

    BILINGUAL: every string goes through `__()`, and the layout is the two-column grid the sibling
    tabs use, so the panel mirrors correctly under RTL without a direction-specific rule.
--}}
<div class="ss-card" id="Discount_Setting">
    {{ Form::open(['route' => 'discount.settings', 'method' => 'POST']) }}

    <div class="ss-card__header">
        <div class="ss-page-header__text">
            <h2 class="ss-card__title">{{ __('Discount Rules') }}</h2>
            <p class="ss-page-header__subtitle">
                {{ __('How your discounts combine when more than one applies to the same product.') }}
            </p>
        </div>
    </div>

    <div class="ss-card__body">
        <x-ss.choice-group name="discount_stacking"
                           :legend="__('When more than one discount applies')"
                           :hint="__('Your discounts are ranked: a price list or quantity tier first, then a flash sale, then a product sale price, then a pricing rule, and a coupon last. This setting decides whether the lower-ranked ones still apply once a higher-ranked one has.')">

            <div class="ss-choice">
                <input type="radio" class="ss-choice__input" id="discount_stacking_stack_all"
                       name="discount_stacking"
                       value="{{ \App\Support\Commerce\DiscountStackPolicy::STACK_ALL }}"
                       aria-describedby="discount_stacking_stack_all-help"
                       @checked($ssStackingMode === \App\Support\Commerce\DiscountStackPolicy::STACK_ALL)>
                <label class="ss-choice__label" for="discount_stacking_stack_all">
                    {{ __('Combine every discount that applies') }}
                </label>
            </div>
            <p class="ss-field__hint" id="discount_stacking_stack_all-help">
                {{ __('Each discount comes off the price the one before it left. A product at 100 with a sale price of 80 and a 10% flash sale is sold at 72, and a coupon then comes off that. This is what your store does today.') }}
            </p>

            <div class="ss-choice">
                <input type="radio" class="ss-choice__input" id="discount_stacking_highest_only"
                       name="discount_stacking"
                       value="{{ \App\Support\Commerce\DiscountStackPolicy::HIGHEST_PRIORITY_ONLY }}"
                       aria-describedby="discount_stacking_highest_only-help"
                       @checked($ssStackingMode === \App\Support\Commerce\DiscountStackPolicy::HIGHEST_PRIORITY_ONLY)>
                <label class="ss-choice__label" for="discount_stacking_highest_only">
                    {{ __('Apply only the highest-ranked discount') }}
                </label>
            </div>
            <p class="ss-field__hint" id="discount_stacking_highest_only-help">
                {{ __('Only the highest-ranked discount applies and the rest are held back. The same product is sold at 90: the flash sale outranks the sale price, so the 10% comes off 100 and not off 80, and a coupon is not applied to that product at all. The rank decides, never the largest or the smallest figure.') }}
            </p>
        </x-ss.choice-group>

        {{-- The one consequence a merchant needs stated before they change it. --}}
        <div class="ss-alert ss-alert--info" role="note">
            {{ __('Changing this changes what shoppers are charged for products carrying more than one discount. Shoppers pay more under the second option than under the first.') }}
        </div>
    </div>

    <div class="ss-card__footer ss-card__footer--end">
        <button type="submit" class="ss-btn ss-btn--primary btn-submit">{{ __('Save Changes') }}</button>
    </div>
    {{ Form::close() }}
</div>
