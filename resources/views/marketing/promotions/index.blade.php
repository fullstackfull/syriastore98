@extends('layouts.app')

@section('page-title')
    {{ __('Buy and get free') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('marketing.overview') }}">{{ __('Marketing') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Buy and get free') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        MKT-003 -- THE MERCHANT'S BUY-X-GET-Y PROMOTION.

        THREE CARDS, AND THE MIDDLE ONE IS THE POINT. The state card says whether anything is being
        given away; the WORKED EXAMPLE is computed by the allocator that will charge the basket, so
        a merchant cannot be shown a promise the checkout will not keep; the form takes the rules.

        THE EXAMPLE IS THE VARIANT CASE DELIBERATELY -- one product in three sizes at unequal prices
        -- because "BOGO does not apply to variant products at all" is what this requirement row
        said for a year, and the first thing a merchant will want to know is whether sizes count
        together.
    --}}

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">
                        @if ($rule->givesAnythingAway() && ! $standsDown)
                            {{ __('Your promotion is on') }}
                        @else
                            {{ __('Your promotion is off') }}
                        @endif
                    </h2>

                    <p class="ss-muted">
                        @if ($rule->givesAnythingAway() && ! $standsDown)
                            {{ $rule->sentence() }} &mdash;
                            {{ __('the cheapest qualifying item is the free one, and :scope.', ['scope' => __($scopes[$rule->scope])]) }}
                        @else
                            {{ __('Nothing is being given away. Your customers pay the full price for every item.') }}
                        @endif
                    </p>

                    @if ($standsDown)
                        <p class="ss-stat__hint">
                            {{ __('This store has product pricing rules of its own, and they decide its discounts. Two sets of rules discounting one basket would disagree, so this promotion stays off while those rules are in place.') }}
                        </p>
                    @endif

                    <p class="ss-stat__hint">
                        {{ __('A free item is taken off before any discount code, so a code applies to what is left to pay.') }}
                    </p>

                    <p class="ss-stat__hint">
                        {{ __('At most :units items are given away in one basket, however large it is.', ['units' => $rule->maxFreeUnits]) }}
                    </p>
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('What a customer would get') }}</h2>
                    <p class="ss-muted">{{ __('One shirt in three sizes, worked out by the same rules that price a real basket.') }}</p>

                    <div class="table-responsive">
                        <table class="table ss-table align-middle">
                            <caption class="ss-visually-hidden">
                                {{ __('An example basket and what this promotion takes off it') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Item') }}</th>
                                    <th scope="col" class="text-end">{{ __('Price') }}</th>
                                    <th scope="col" class="text-end">{{ __('Taken off') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($example['lines'] as $line)
                                    <tr>
                                        <th scope="row" class="fw-normal">{{ $line['label'] }}</th>
                                        <td class="text-end ss-num">
                                            {{ currency_format_with_sym($line['price'], $storeId) ?? SetNumberFormat($line['price']) }}
                                        </td>
                                        <td class="text-end ss-num">
                                            @if ($line['free'] > 0)
                                                &minus; {{ currency_format_with_sym($line['free'], $storeId) ?? SetNumberFormat($line['free']) }}
                                            @else
                                                <span class="ss-muted">&mdash;</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <p class="ss-stat__hint">
                        @if ($example['free_units'] > 0)
                            {{ trans_choice('{1} One item free, :total off this basket.|[2,*] :count items free, :total off this basket.', $example['free_units'], [
                                'total' => currency_format_with_sym($example['total'], $storeId) ?? SetNumberFormat($example['total']),
                            ]) }}
                        @else
                            {{ __('Nothing would be given away on this basket. Three items do not reach one group under your current rules.') }}
                        @endif
                    </p>
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('Your rules') }}</h2>
                    <p class="ss-muted">{{ __('These decide what a customer is charged. Changing them does not change an order that has already been placed.') }}</p>

                    <form method="POST" action="{{ route('marketing.promotions.store') }}" novalidate>
                        @csrf

                        <div class="form-check mb-4">
                            <input class="form-check-input" type="checkbox" value="1" name="enabled" id="bogo-enabled"
                                   @checked($rule->enabled) @disabled($standsDown)>
                            <label class="form-check-label" for="bogo-enabled">
                                {{ __('Give an item away when a customer buys enough') }}
                            </label>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6 col-lg-4">
                                <label class="form-label" for="bogo-buy-qty">{{ __('Items a customer has to buy') }}</label>
                                <input class="form-control ss-num" type="number" step="1" min="1" max="{{ $maxBuyQty }}"
                                       id="bogo-buy-qty" aria-describedby="bogo-buy-qty-help" name="buy_qty" value="{{ $rule->buyQty }}" @disabled($standsDown)>
                                <p class="ss-stat__hint" id="bogo-buy-qty-help">{{ __('Counted in items, not in orders.') }}</p>
                            </div>

                            <div class="col-md-6 col-lg-4">
                                <label class="form-label" for="bogo-free-qty">{{ __('Items they get free') }}</label>
                                <input class="form-control ss-num" type="number" step="1" min="1" max="{{ $maxFreeQty }}"
                                       id="bogo-free-qty" aria-describedby="bogo-free-qty-help" name="free_qty" value="{{ $rule->freeQty }}" @disabled($standsDown)>
                                <p class="ss-stat__hint" id="bogo-free-qty-help">{{ __('The cheapest qualifying items are the free ones.') }}</p>
                            </div>
                        </div>

                        {{--
                            `MKT-002` -- SIMPLE BY DEFAULT ON THE PROMOTION.

                            "BUY TWO, GET ONE FREE" IS TWO NUMBERS, and those two are the promotion a
                            merchant is deciding. The other two controls answer questions a merchant
                            only asks once they have one running: whether two sizes of the same shirt
                            count as two items, and where their own ceiling on one basket sits. Both
                            ship with a working value -- `product` scope and ten free units -- so the
                            ordinary promotion is complete without opening this at all.

                            IT OPENS ITSELF WHEN EITHER IS NOT THIS PRODUCT'S DEFAULT, for the same
                            reason the loyalty and coupon sections do: a merchant who narrowed the scope
                            to a single variant, or capped a basket at two free units, must find that
                            decision where they left it. A money rule in force and out of sight is the
                            failure, not the extra click. From the server, so no flash of the closed
                            state and no JavaScript in a form that has none.

                            NO `required` HERE EITHER -- the bounds are `BogoRule::readBoundedInt()`'s
                            on the server and the validator's at the door, so nothing in this section
                            can leave a closed `<details>` hiding a control the browser is refusing to
                            submit.

                            `standsDown` STILL DISABLES EVERY CONTROL INSIDE. The vendored pricing
                            engine owning this store is not a reason to hide the rule -- a merchant
                            has to be able to READ what their promotion would be -- so the section
                            renders as usual and its controls arrive `disabled`, exactly as the two
                            above it do.
                        --}}
                        @php
                            $ssBogoAdvancedInUse = $rule->scope !== \App\Support\Promotions\BogoRule::DEFAULT_SCOPE
                                || (int) $rule->maxFreeUnits !== \App\Support\Promotions\BogoRule::DEFAULT_MAX_FREE_UNITS;
                        @endphp

                        <x-ss.advanced-fields class="mt-3"
                            :title="__('How the free items are chosen')"
                            :hint="__('Which items count as the same thing, and your own ceiling on one basket. The usual answers are already set.')"
                            :open="$ssBogoAdvancedInUse"
                            :fields="['scope', 'max_free_units']">
                            <div class="row g-3">
                                <div class="col-md-6 col-lg-4">
                                    <label class="form-label" for="bogo-scope">{{ __('Which items count together') }}</label>
                                    <select class="form-select" id="bogo-scope" aria-describedby="bogo-scope-help" name="scope" @disabled($standsDown)>
                                        @foreach ($scopes as $value => $label)
                                            <option value="{{ $value }}" @selected($rule->scope === $value)>{{ __($label) }}</option>
                                        @endforeach
                                    </select>
                                    <p class="ss-stat__hint" id="bogo-scope-help">{{ __('By default two sizes of one shirt count as two items.') }}</p>
                                </div>

                                <div class="col-md-6 col-lg-4">
                                    <label class="form-label" for="bogo-max-free-units">{{ __('Most items free in one basket') }}</label>
                                    <input class="form-control ss-num" type="number" step="1" min="1" max="{{ $maxMaxFreeUnits }}"
                                           id="bogo-max-free-units" aria-describedby="bogo-max-free-units-help" name="max_free_units"
                                           value="{{ $rule->maxFreeUnits }}" @disabled($standsDown)>
                                    <p class="ss-stat__hint" id="bogo-max-free-units-help">{{ __('Your limit on one basket. There is always a limit.') }}</p>
                                </div>
                            </div>
                        </x-ss.advanced-fields>

                        <div class="mt-4">
                            <button type="submit" class="btn ss-btn ss-btn--primary" @disabled($standsDown)>
                                {{ __('Save my promotion') }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
