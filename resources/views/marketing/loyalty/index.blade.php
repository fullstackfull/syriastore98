@extends('layouts.app')

@section('page-title')
    {{ __('Loyalty points') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('marketing.overview') }}">{{ __('Marketing') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Loyalty points') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        MKT-005 -- THE MERCHANT'S LOYALTY RULES AND WHAT THE PROGRAMME HAS DONE.

        THE FIRST CARD IS WHETHER IT PAYS ANYBODY, for the reason the referral screen's first card
        exists: every figure below is zero for a store with no rule, and a merchant reading zeros
        cannot tell "nobody has earned anything yet" from "this is switched off".

        AND WHERE THE VENDORED ADD-ON IS INSTALLED THE FORM IS DISABLED AND SAYS WHY. One authority
        at a time is the design decision of the slice; a merchant who found a form that saved and
        then did nothing would have no way to discover that.
    --}}

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">
                        @if ($summary['enabled'])
                            {{ __('Your loyalty programme is on') }}
                        @else
                            {{ __('Your loyalty programme is off') }}
                        @endif
                    </h2>

                    <p class="ss-muted">
                        @if ($summary['enabled'])
                            {{ __('A customer earns :points points for every unit they spend on an order you have been paid for. Each point is worth :value when they spend it.', [
                                'points' => $programme->pointsPerUnit,
                                'value' => currency_format_with_sym($programme->pointValue, $storeId),
                            ]) }}
                        @else
                            {{ __('Nobody is earning points. Your customers are not shown a points balance while this is off.') }}
                        @endif
                    </p>

                    @if ($vendoredInstalled)
                        <p class="ss-stat__hint">
                            {{ __('The reward club point add-on is installed for this store and manages points itself. Two things keeping one balance would disagree, so this programme stays off while that add-on is in place.') }}
                        </p>
                    @endif

                    <p class="ss-stat__hint">
                        {{ __('Points are taken back automatically if the order they came from is cancelled, returned, refunded, stops being paid for, or has part of it exchanged for something cheaper. A customer who has already spent them keeps the difference.') }}
                    </p>

                    <p class="ss-stat__hint">
                        {{ __('Points never expire.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-3">{{ __('What has happened') }}</h2>

                    <div class="row g-3">
                        <div class="col-sm-6 col-lg-3">
                            <div class="ss-stat">
                                <p class="ss-stat__label">{{ __('Customers with points') }}</p>
                                <p class="ss-stat__value ss-num">{{ number_format($summary['members']) }}</p>
                                <p class="ss-stat__hint">{{ __('Anyone who has ever earned.') }}</p>
                            </div>
                        </div>

                        <div class="col-sm-6 col-lg-3">
                            <div class="ss-stat">
                                <p class="ss-stat__label">{{ __('Points earned') }}</p>
                                <p class="ss-stat__value ss-num">{{ number_format($summary['earned'], 2) }}</p>
                                <p class="ss-stat__hint">{{ __('Before anything spent or taken back.') }}</p>
                            </div>
                        </div>

                        <div class="col-sm-6 col-lg-3">
                            <div class="ss-stat">
                                <p class="ss-stat__label">{{ __('Points spent') }}</p>
                                <p class="ss-stat__value ss-num">{{ number_format($summary['redeemed'], 2) }}</p>
                                <p class="ss-stat__hint">
                                    {{ trans_choice('{0}No discount code has been taken out yet.|{1}One discount code has been taken out.|[2,*]:count discount codes have been taken out.', $summary['redemptions'], ['count' => number_format($summary['redemptions'])]) }}
                                </p>
                            </div>
                        </div>

                        <div class="col-sm-6 col-lg-3">
                            <div class="ss-stat">
                                <p class="ss-stat__label">{{ __('Points outstanding') }}</p>
                                <p class="ss-stat__value ss-num">{{ number_format($summary['outstanding'], 2) }}</p>
                                <p class="ss-stat__hint">
                                    {{ __('Worth :value if every customer spent them today.', ['value' => currency_format_with_sym($summary['outstanding_value'], $storeId)]) }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <p class="ss-stat__hint mt-3">
                        {{ __('Points taken back after a cancellation, a return, a refund, an exchange or an unpaid order: :points.', ['points' => number_format($summary['reversed'], 2)]) }}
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
                    <p class="ss-muted">{{ __('These decide what a customer earns and what it is worth. Changing them does not change points already earned.') }}</p>

                    <form method="POST" action="{{ route('marketing.loyalty.store') }}" novalidate>
                        @csrf

                        <div class="form-check mb-4">
                            <input class="form-check-input" type="checkbox" value="1" name="enabled" id="loyalty-enabled"
                                   @checked($programme->enabled) @disabled($vendoredInstalled)>
                            <label class="form-check-label" for="loyalty-enabled">
                                {{ __('Give my customers loyalty points') }}
                            </label>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6 col-lg-4">
                                <label class="form-label" for="loyalty-points-per-unit">{{ __('Points earned per unit spent') }}</label>
                                <input class="form-control ss-num" type="number" step="0.01" min="0" max="{{ $maxPointsPerUnit }}"
                                       id="loyalty-points-per-unit" aria-describedby="loyalty-points-per-unit-help" name="points_per_unit"
                                       value="{{ $programme->pointsPerUnit }}" @disabled($vendoredInstalled)>
                                <p class="ss-stat__hint" id="loyalty-points-per-unit-help">
                                    {{ __('Counted on what the customer actually paid, after any discount.') }}
                                </p>
                            </div>

                            <div class="col-md-6 col-lg-4">
                                <label class="form-label" for="loyalty-point-value">{{ __('What one point is worth') }}</label>
                                <input class="form-control ss-num" type="number" step="0.01" min="0" max="{{ $maxPointValue }}"
                                       id="loyalty-point-value" aria-describedby="loyalty-point-value-help" name="point_value"
                                       value="{{ $programme->pointValue }}" @disabled($vendoredInstalled)>
                                <p class="ss-stat__hint" id="loyalty-point-value-help">{{ __('In your shop currency.') }}</p>
                            </div>
                        </div>

                        {{--
                            `MKT-002` -- SIMPLE BY DEFAULT ON THE LOYALTY RULES.

                            TWO NUMBERS DECIDE THE PROGRAMME a merchant is actually choosing: how many
                            points a purchase earns, and what a point is worth. Those two, multiplied,
                            ARE the discount rate -- everything else below shapes how the balance may
                            be spent, and all three ship with a working value. A merchant switching
                            loyalty on should be able to read two fields and press Save.

                            THEY ARE NOT HIDDEN FROM ANYONE WHO HAS TOUCHED THEM. The section renders
                            OPEN when any of the three differs from this product's default, so a
                            merchant who set a 20% ceiling last month finds it where they left it
                            rather than behind a control they have to discover. Decided on the server
                            from the stored programme, so there is no flash of the closed state and no
                            JavaScript in a form that has none.

                            NO `required` ANYWHERE IN THIS FORM, so the component's standing rule about
                            a `required` control inside a closed `<details>` has nothing to bite on
                            here: the form carries `novalidate` and the bounds are enforced by
                            `LoyaltyProgramme::readBoundedFloat()` on the server. The min/max
                            attributes stay for the stepper UI.

                            `fields` NAMES THE THREE REQUEST KEYS, which makes the open-on-error path
                            correct the day the controller flashes a bag. It does not today --
                            `LoyaltyProgrammeController::store()` refuses with
                            `->with('error', $validator->errors()->first())` -- and saying so is the
                            honest version rather than claiming a merchant sees it.
                        --}}
                        @php
                            $ssLoyaltyAdvancedInUse =
                                (int) $programme->minRedeemPoints !== \App\Support\Loyalty\LoyaltyProgramme::DEFAULT_MIN_REDEEM
                                || (int) $programme->maxOrderSharePercent !== \App\Support\Loyalty\LoyaltyProgramme::DEFAULT_MAX_ORDER_SHARE
                                || (int) $programme->couponDays !== \App\Support\Loyalty\LoyaltyProgramme::DEFAULT_COUPON_DAYS;
                        @endphp

                        <x-ss.advanced-fields class="mt-3"
                            :title="__('How points may be spent')"
                            :hint="__('Sensible values are already set. Change them only if you want a different minimum balance, a different share of an order, or a different life for a discount code.')"
                            :open="$ssLoyaltyAdvancedInUse"
                            :fields="['min_redeem_points', 'max_order_share', 'coupon_days']">
                            <div class="row g-3">
                                <div class="col-md-6 col-lg-4">
                                    <label class="form-label" for="loyalty-min-redeem">{{ __('Points needed before a customer can spend them') }}</label>
                                    <input class="form-control ss-num" type="number" step="1" min="1" max="{{ $maxMinRedeem }}"
                                           id="loyalty-min-redeem" aria-describedby="loyalty-min-redeem-help" name="min_redeem_points"
                                           value="{{ $programme->minRedeemPoints }}" @disabled($vendoredInstalled)>
                                    <p class="ss-stat__hint" id="loyalty-min-redeem-help">{{ __('They spend their whole balance at once.') }}</p>
                                </div>

                                <div class="col-md-6 col-lg-4">
                                    <label class="form-label" for="loyalty-max-share">{{ __('Most of an order points may pay for') }}</label>
                                    <div class="input-group">
                                        <input class="form-control ss-num" type="number" step="1" min="1" max="100"
                                               id="loyalty-max-share" aria-describedby="loyalty-max-share-help" name="max_order_share"
                                               value="{{ $programme->maxOrderSharePercent }}" @disabled($vendoredInstalled)>
                                        <span class="input-group-text">%</span>
                                    </div>
                                    <p class="ss-stat__hint" id="loyalty-max-share-help">{{ __('A discount code carries a minimum basket so this holds at checkout.') }}</p>
                                </div>

                                <div class="col-md-6 col-lg-4">
                                    <label class="form-label" for="loyalty-coupon-days">{{ __('Days a discount code stays valid') }}</label>
                                    <input class="form-control ss-num" type="number" step="1" min="1" max="{{ $maxCouponDays }}"
                                           id="loyalty-coupon-days" aria-describedby="loyalty-coupon-days-help" name="coupon_days"
                                           value="{{ $programme->couponDays }}" @disabled($vendoredInstalled)>
                                    <p class="ss-stat__hint" id="loyalty-coupon-days-help">{{ __('Counted from the day the customer takes it out.') }}</p>
                                </div>
                            </div>
                        </x-ss.advanced-fields>

                        <div class="mt-4">
                            <button type="submit" class="btn ss-btn ss-btn--primary" @disabled($vendoredInstalled)>
                                {{ __('Save my loyalty rules') }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
