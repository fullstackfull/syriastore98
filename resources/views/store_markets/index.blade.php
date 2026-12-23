@extends('layouts.app')

@section('page-title')
    {{ __('Markets') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Markets') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        PRICE-002 -- the merchant surface for the markets a store sells into.

        A market is a REGION THE SHOPPER CHOOSES, not their delivery country and not a separate
        storefront. That is what makes the same basket cost the same on the product page and at the
        checkout (J18): one server-side resolver, `ShopperMarket::current()`, answers both, and it
        reads only the shopper's choice and this store's default -- never an address, which the
        catalogue page does not have.

        ONE CURRENCY. A market selects WHICH RATE APPLIES inside the store's single configured
        currency; it does not quote a second currency.

        A price row with no market applies in EVERY market, which is what every price a merchant set
        before this screen existed is -- so naming a market changes no existing charge.
    --}}

    @if (session('success'))
        <div class="ss-alert ss-alert--success" role="status">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="ss-alert ss-alert--danger" role="alert">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
        <div class="ss-alert ss-alert--danger" role="alert">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('Your markets') }}</h2>

                    <p class="ss-muted">
                        {{ __('A market is a region you sell into. Shoppers choose one in your storefront, and a price list can set a different price for each. Your default market is the one a shopper is priced in before they choose.') }}
                    </p>

                    @if (count($markets) > 0)
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">{{ __('Your markets') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Market') }}</th>
                                        <th scope="col">{{ __('Handle') }}</th>
                                        <th scope="col">{{ __('Prices set') }}</th>
                                        <th scope="col">{{ __('Default') }}</th>
                                        <th scope="col">{{ __('Active') }}</th>
                                        <th scope="col">{{ __('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($markets as $market)
                                        <tr>
                                            <th scope="row">
                                                <form method="POST" action="{{ route('store-markets.update', $market->id) }}"
                                                      class="d-inline-flex align-items-center gap-2">
                                                    @csrf
                                                    @method('PUT')
                                                    <label class="ss-visually-hidden" for="market_name_{{ $market->id }}">{{ __('Market') }}</label>
                                                    <input class="form-control" style="max-width:14rem" type="text"
                                                           id="market_name_{{ $market->id }}" name="name"
                                                           maxlength="120" value="{{ $market->name }}" required>
                                                    <span class="form-check">
                                                        <input class="form-check-input" type="checkbox" value="1"
                                                               id="market_active_{{ $market->id }}" name="is_active"
                                                               {{ (int) $market->is_active === 1 ? 'checked' : '' }}>
                                                        <label class="form-check-label ss-visually-hidden" for="market_active_{{ $market->id }}">{{ __('Active') }}</label>
                                                    </span>
                                                    <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Save') }}</button>
                                                </form>
                                            </th>
                                            <td><code>{{ $market->code }}</code></td>
                                            <td><span class="ss-num">{{ (int) ($priceCounts[(int) $market->id] ?? 0) }}</span></td>
                                            <td>
                                                @if ((int) $market->is_default === 1)
                                                    {{ __('Default market') }}
                                                @else
                                                    <form method="POST" action="{{ route('store-markets.default', $market->id) }}"
                                                          style="display:inline">
                                                        @csrf
                                                        @method('PUT')
                                                        <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Make default') }}</button>
                                                    </form>
                                                @endif
                                            </td>
                                            <td>{{ (int) $market->is_active === 1 ? __('Yes') : __('No') }}</td>
                                            <td>
                                                <form method="POST" action="{{ route('store-markets.destroy', $market->id) }}"
                                                      style="display:inline">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Delete') }}</button>
                                                </form>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <p class="ss-muted mt-2">
                            {{ __('Deleting a market does not delete the prices you set for it. Those prices start applying in every market instead, so nothing a customer was quoted disappears.') }}
                        </p>
                    @else
                        <p>{{ __('You have no markets yet. Without one, every price you set applies everywhere you sell — which is how your store prices today.') }}</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('New market') }}</h2>

                    <form method="POST" action="{{ route('store-markets.store') }}" class="mt-2">
                        @csrf

                        <div class="row g-2 align-items-end">
                            <div class="col-sm-4">
                                <label class="ss-field__label" for="market_name">{{ __('Market') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control" type="text" id="market_name" aria-describedby="market-names-help" name="name" maxlength="120" required>
                            </div>

                            <div class="col-sm-4">
                                <label class="ss-field__label" for="market_code">{{ __('Handle') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control" type="text" id="market_code" aria-describedby="market-names-help" name="code" maxlength="40" required>
                            </div>

                            <div class="col-sm-4">
                                <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Create') }}</button>
                            </div>
                        </div>

                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" value="1" id="market_default" name="is_default">
                            <label class="form-check-label" for="market_default">{{ __('Make this the default market') }}</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" value="1" id="market_is_active" name="is_active" checked>
                            <label class="form-check-label" for="market_is_active">{{ __('Active') }}</label>
                        </div>

                        <p class="ss-muted mt-2" id="market-names-help">
                            {{ __('The market name is what shoppers see. The handle is a short, stable key — letters, numbers and hyphens — used when prices are imported or exported, so keep it even if you rename the market.') }}
                        </p>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
