@extends('layouts.app')

@section('page-title')
    {{ __('Referral programme') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('marketing.overview') }}">{{ __('Marketing') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Referral programme') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        MKT-005 -- WHAT THE REFERRAL PROGRAMME HAS ACTUALLY DONE.

        READ-ONLY, AND THE SCREEN SAYS WHERE THE RULE IS SET. The percentage lives in a table the
        vendored affiliate module owns and edits; a second editor here would be two authorities for
        one row. So this reports.

        THE FIRST CARD IS WHETHER THE PROGRAMME CAN PAY AT ALL, because every figure below is zero
        for a store with no rule and a merchant reading zeros has no way to tell "nobody has
        referred anybody" from "this is switched off".
    --}}

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">
                        @if ($summary['enabled'])
                            {{ __('Your referral programme is on') }}
                        @else
                            {{ __('Your referral programme is off') }}
                        @endif
                    </h2>

                    <p class="ss-muted">
                        @if ($summary['enabled'])
                            {{ __('A customer who shares their link earns :percentage% of what the person they introduced spends, once that order is paid for.', ['percentage' => $summary['percentage']]) }}
                        @else
                            {{ __('Nobody earns anything for introducing a customer. Your customers are not shown a referral link while this is off.') }}
                        @endif
                    </p>

                    @if (! $summary['substrate'])
                        <p class="ss-stat__hint">
                            {{ __('The referral feature is not installed for this store, so there is nothing to switch on. Ask whoever manages your subscription.') }}
                        </p>
                    @elseif (! $summary['enabled'])
                        <p class="ss-stat__hint">
                            {{ __('The reward percentage is set on the affiliate settings screen. Set one and switch it on there, and your customers will see their referral link on their account page.') }}
                        </p>
                    @else
                        <p class="ss-stat__hint">
                            {{ __('The percentage and the minimum payout are set on the affiliate settings screen, not here.') }}
                            @if (! empty($summary['minimum_payout']))
                                {{ __('A customer may request a payout once they have earned :amount.', ['amount' => currency_format_with_sym($summary['minimum_payout'], $storeId)]) }}
                            @endif
                        </p>
                    @endif

                    <p class="ss-stat__hint">
                        {{ __('A reward is taken back automatically if the order it came from is cancelled or refunded.') }}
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
                                <p class="ss-stat__label">{{ __('Customers with a link') }}</p>
                                <p class="ss-stat__value ss-num">{{ number_format($summary['referrers']) }}</p>
                                <p class="ss-stat__hint">{{ __('Able to refer somebody.') }}</p>
                            </div>
                        </div>

                        <div class="col-sm-6 col-lg-3">
                            <div class="ss-stat">
                                <p class="ss-stat__label">{{ __('Customers who were introduced') }}</p>
                                <p class="ss-stat__value ss-num">{{ number_format($summary['referred']) }}</p>
                                <p class="ss-stat__hint">{{ __('Signed up through somebody\'s link.') }}</p>
                            </div>
                        </div>

                        <div class="col-sm-6 col-lg-3">
                            <div class="ss-stat">
                                <p class="ss-stat__label">{{ __('Rewards earned') }}</p>
                                <p class="ss-stat__value ss-num">{{ number_format($summary['rewards']) }}</p>
                                <p class="ss-stat__hint">{{ __('One per paid order that came from a link.') }}</p>
                            </div>
                        </div>

                        <div class="col-sm-6 col-lg-3">
                            <div class="ss-stat">
                                <p class="ss-stat__label">{{ __('Commission granted') }}</p>
                                <p class="ss-stat__value ss-num">{{ currency_format_with_sym($summary['granted'], $storeId) }}</p>
                                <p class="ss-stat__hint">
                                    @if (! empty($summary['granted_is_partial']))
                                        {{ __('Of the most recent rewards. Your full history is longer than this screen reads.') }}
                                    @else
                                        {{ __('Before anything taken back.') }}
                                    @endif
                                </p>
                            </div>
                        </div>
                    </div>

                    <p class="ss-stat__hint mt-3">
                        {{ trans_choice('{0}Nothing has been taken back.|{1}One reward has been taken back after a cancellation or refund.|[2,*]:count rewards have been taken back after a cancellation or refund.', $summary['reversals'], ['count' => number_format($summary['reversals'])]) }}
                        {{ __('The amounts are in the audit trail, with the order each one came from.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('The most recent rewards') }}</h2>

                    @if ($rewards === [])
                        <p class="mb-0">{{ __('No reward has been earned yet.') }}</p>
                    @else
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">{{ __('The most recent rewards') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Order') }}</th>
                                        <th scope="col">{{ __('Code used') }}</th>
                                        <th scope="col">{{ __('Order total') }}</th>
                                        <th scope="col">{{ __('Rate') }}</th>
                                        <th scope="col">{{ __('Commission') }}</th>
                                        <th scope="col">{{ __('When') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rewards as $reward)
                                        <tr>
                                            <th scope="row" class="ss-num">#{{ $reward->order_id }}</th>
                                            {{-- The code and never the referrer's name or e-mail: this
                                                 screen is a report on a programme, not a customer list,
                                                 and the customer list is one click away for a merchant
                                                 who needs the person. --}}
                                            <td class="ss-num">{{ $reward->affiliate_code }}</td>
                                            <td class="ss-num">{{ currency_format_with_sym((float) ($reward->final_price ?? 0), $storeId) }}</td>
                                            <td class="ss-num">{{ (float) ($reward->commission ?? 0) }}%</td>
                                            <td class="ss-num">
                                                {{ currency_format_with_sym(
                                                    \App\Support\Referrals\ReferralRewards::commissionOn(
                                                        (float) ($reward->final_price ?? 0),
                                                        (float) ($reward->commission ?? 0)
                                                    ),
                                                    $storeId
                                                ) }}
                                            </td>
                                            <td>
                                                {{ $reward->created_at ? \App\Models\Utility::dateFormat($reward->created_at) : __('Unknown') }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <p class="ss-stat__hint mt-2">
                            {{ __('A reward that has been taken back still appears here, with the reversal recorded separately. That is deliberate: a log that erases its own entries cannot answer what happened.') }}
                        </p>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
