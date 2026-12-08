@php
    use App\Support\Commerce\DiscountStackPolicy as SsStack;

    /*
     * `PRICE-002` / `PRICE-003` -- owner Decision 4: *"Make the selected policy visible and
     * understandable."*
     *
     * THE REGIME IS READ FROM THE ENGINE, NOT DERIVED FROM `$setting` A SECOND TIME.
     * `SsStack::regimeFor()` and `storedModeFor()` answer from the one read `modeFor()` answers
     * from, so this panel cannot announce a policy the engine is not applying -- which is the
     * failure a second derivation produces and which this codebase has already paid for at the
     * coupon preview (P1-ORD-01 review item (A): "applied successfully" with a discount of 0.00).
     *
     * `getCurrentStore()` is the authenticated principal's own current store, never a `store_id`
     * from the request -- `CLAUDE.md` §1.
     */
    $ssStoreId = getCurrentStore();
    $ssRegime = SsStack::regimeFor($ssStoreId);
    $ssIsCompat = $ssRegime === SsStack::REGIME_LEGACY_COMPATIBILITY;

    /*
     * THE RADIO IS PRESELECTED ON THE EFFECTIVE MODE, i.e. what the store is CHARGING -- 
     * `modeFor()`, which is `STACK_ALL` for a store in the compatibility regime. Preselecting the
     * NEW-configuration default instead would show a merchant a control set to a rule their
     * shoppers are not being charged under, which is the one thing this panel must not do. The
     * new default is offered in the notice below instead, where it can say that saving is what
     * makes it take effect.
     */
    $ssStackingMode = SsStack::modeFor($ssStoreId);

    $ssLabels = [
        SsStack::STACK_ALL => __('Combine every discount that applies'),
        SsStack::HIGHEST_PRIORITY_ONLY => __('Apply only the highest-ranked discount'),
    ];

    /* The declared priority, in the engine's own order -- `PRIORITY` through `declaredOrder()`,
       so the list a merchant reads is the list the rule consults. */
    $ssLayerNames = [
        SsStack::LAYER_PRICE_LIST => __('A price list or quantity tier'),
        SsStack::LAYER_FLASH_SALE => __('A flash sale campaign'),
        SsStack::LAYER_SALE_PRICE => __('A product sale price'),
        SsStack::LAYER_PRICING_RULE => __('A pricing rule'),
        SsStack::LAYER_COUPON => __('A coupon'),
    ];
    $ssDeclaredOrder = SsStack::declaredOrder(SsStack::LAYERS);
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

    THE STORED VALUE IS NOT RE-VALIDATED HERE ANY MORE -- IT IS ASKED FOR. The panel used to
    repeat `in_array(..., MODES)` itself, which is a second copy of the rule that decides what an
    unreadable row means. It now calls `modeFor()` and `regimeFor()`, so there is one answer: the
    radio shows what the store is CHARGING and the notice says whether anybody chose it. A store
    whose row holds something unrecognised therefore renders with the compatibility radio selected
    AND is told it is on the compatibility policy, rather than rendering with neither selected (a
    form posted from that state refuses, and the merchant sees a refusal for a value they never
    chose).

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
        {{--
            THE ACTIVE POLICY, STATED BEFORE THE CONTROL THAT CHANGES IT -- owner Decision 4's
            *"make the selected policy visible and understandable"*. Three facts, because a
            merchant cannot act on fewer: WHICH rule is in force, WHETHER anybody chose it, and
            what it does to a basket.
        --}}
        <div class="ss-alert {{ $ssIsCompat ? 'ss-alert--warning' : 'ss-alert--info' }}" role="status">
            <div class="ss-alert__content">
                <p class="ss-alert__title">
                    {{ __('Active rule') }}:
                    {{ $ssLabels[$ssStackingMode] ?? $ssStackingMode }}
                    <span class="ss-badge {{ $ssIsCompat ? 'ss-badge--warning' : 'ss-badge--brand' }}">
                        {{ $ssIsCompat ? __('Legacy compatibility') : __('Your choice') }}
                    </span>
                </p>
                <p class="ss-alert__body">
                    @if ($ssIsCompat)
                        {{ __('Nobody has chosen a discount rule for this store yet, so it keeps the behaviour it has always had: every discount that applies is combined. Your shoppers\' prices have not changed.') }}
                        {{ __('For a store being set up today we recommend applying only the highest-ranked discount. Choose it below and save to make it take effect.') }}
                    @else
                        {{ __('This rule was chosen for your store and is what your shoppers are charged under.') }}
                    @endif
                </p>
            </div>
        </div>

        {{--
            AND THE PRIORITY ITSELF, NUMBERED. Owner Decision 4 asks for *"deterministic explicit
            priorities"*; a priority a merchant cannot read is not explicit to them. The list is
            rendered FROM `DiscountStackPolicy::declaredOrder(LAYERS)`, so it is the order the rule
            consults and cannot drift from it.
        --}}
        <div class="ss-field">
            <p class="ss-label">{{ __('Your discount ranking, highest first') }}</p>
            <ol class="ss-field__hint">
                @foreach ($ssDeclaredOrder as $ssLayer)
                    <li>{{ $ssLayerNames[$ssLayer] ?? $ssLayer }}</li>
                @endforeach
            </ol>
        </div>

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
                {{ __('Each discount comes off the price the one before it left. A product at 100 with a sale price of 80 and a 10% flash sale is sold at 72, and a coupon then comes off that. This is the behaviour every store had before this setting existed.') }}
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
            {{ __('Orders already placed are not recalculated.') }}
        </div>
    </div>

    <div class="ss-card__footer ss-card__footer--end">
        <button type="submit" class="ss-btn ss-btn--primary btn-submit">{{ __('Save Changes') }}</button>
    </div>
    {{ Form::close() }}
</div>
