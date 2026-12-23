@extends('layouts.app')

@section('page-title')
    {{ __('Price Lists') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Price Lists') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        PRICE-002 / GAP-186 -- the merchant surface for first-party price lists.

        A price list sets a per-product BASE PRICE for this store, optionally for one customer
        segment. It REPLACES the base price when it applies -- the sale price and any flash sale do
        not stack on top of it -- which is `DiscountStackPolicy::LAYER_PRICE_LIST` (priority 1). The
        rows here are read on the money path by `PriceListReader` inside the one pricing engine, so a
        price set here is the price a matching shopper is charged at the cart, at checkout and in the
        order total.

        OFF BY DEFAULT: with no row, every product is priced exactly as before.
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
                    <h2 class="h5 mb-1">{{ __('Your price lists') }}</h2>

                    <p class="ss-muted">
                        {{ __('A price list sets a product\'s price for this store, or for one customer group. It replaces the base price — the sale price and a flash sale do not apply on top of it.') }}
                    </p>

                    @if (count($rows) > 0)
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">{{ __('Your price lists') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Product') }}</th>
                                        <th scope="col">{{ __('Customer group') }}</th>
                                        <th scope="col">{{ __('Market') }}</th>
                                        <th scope="col">{{ __('Price') }}</th>
                                        <th scope="col">{{ __('Priority') }}</th>
                                        <th scope="col">{{ __('Active') }}</th>
                                        <th scope="col">{{ __('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr>
                                            <th scope="row">{{ $productNames[$row->product_id] ?? __('Unknown product') }}</th>
                                            <td>
                                                @if ($row->customer_group_id)
                                                    {{ $segmentNames[$row->customer_group_id] ?? __('Unknown group') }}
                                                @else
                                                    {{ __('All customers') }}
                                                @endif
                                            </td>
                                            <td>
                                                @if (($row->market_id ?? null))
                                                    {{ $marketNames[(int) $row->market_id] ?? __('Unknown market') }}
                                                @else
                                                    {{ __('All markets') }}
                                                @endif
                                            </td>
                                            <td>
                                                <form method="POST" action="{{ route('price-lists.update', $row->id) }}"
                                                      class="d-inline-flex align-items-center gap-2">
                                                    @csrf
                                                    @method('PUT')
                                                    @php
                                                        /*
                                                         * THE ROW'S OWN MARKET IS ALWAYS AN OPTION, EVEN WHEN IT IS WITHDRAWN,
                                                         * and this is a money repair rather than a nicety. `$markets` is
                                                         * `MarketDirectory::activeForStore()`, so a row pointing at a market the
                                                         * merchant has unticked matched NO rendered option; a non-multiple
                                                         * `<select>` then submits its first one, "All markets", and saving the
                                                         * row's PRICE silently turned a regional rate into the store-wide rate.
                                                         * Found by an independent review of the markets axis; the controller's
                                                         * `has()` sentinel is the control and this is the usability half, so the
                                                         * merchant can still SEE and re-point the row.
                                                         */
                                                        $ssRowMarketId = (int) ($row->market_id ?? 0);
                                                        $ssRowMarketListed = $ssRowMarketId > 0 && $markets->contains(
                                                            fn ($market): bool => (int) $market->id === $ssRowMarketId
                                                        );
                                                    @endphp
                                                    @if (count($markets) > 0 || $ssRowMarketId > 0)
                                                        <label class="ss-visually-hidden" for="market_{{ $row->id }}">{{ __('Market') }}</label>
                                                        <select class="form-control" style="max-width:10rem" id="market_{{ $row->id }}" name="market_id">
                                                            <option value="">{{ __('All markets') }}</option>
                                                            @if ($ssRowMarketId > 0 && ! $ssRowMarketListed)
                                                                {{-- Withdrawn, so it is not in the active list. Named as withdrawn
                                                                     rather than shown as an ordinary choice: the merchant is
                                                                     looking at a row whose market no longer prices anything. --}}
                                                                <option value="{{ $ssRowMarketId }}" selected>
                                                                    {{ __(':market (withdrawn)', ['market' => $marketNames[$ssRowMarketId] ?? __('Unknown market')]) }}
                                                                </option>
                                                            @endif
                                                            @foreach ($markets as $market)
                                                                <option value="{{ $market->id }}" {{ $ssRowMarketId === (int) $market->id ? 'selected' : '' }}>{{ $market->name }}</option>
                                                            @endforeach
                                                        </select>
                                                    @endif
                                                    <label class="ss-visually-hidden" for="price_{{ $row->id }}">{{ __('Price') }}</label>
                                                    <input class="form-control ss-num" style="max-width:9rem" type="number"
                                                           step="0.0001" min="0.0001" id="price_{{ $row->id }}"
                                                           name="unit_price" value="{{ rtrim(rtrim(number_format((float) $row->unit_price, 4, '.', ''), '0'), '.') }}" required>
                                                    <label class="ss-visually-hidden" for="priority_{{ $row->id }}">{{ __('Priority') }}</label>
                                                    <input class="form-control ss-num" style="max-width:5rem" type="number"
                                                           id="priority_{{ $row->id }}" name="priority" value="{{ (int) $row->priority }}">
                                                    <span class="form-check">
                                                        {{-- AN UNTICKED CHECKBOX POSTS NOTHING, so without this companion the
                                                             handler's `$data['is_active'] ?? true` read an absent key as "active"
                                                             and UNTICKING THIS BOX DID NOTHING — the row stayed active and the
                                                             merchant had no way to pause a price from this screen. The hidden
                                                             field posts `0`; a ticked box posts `1` after it and wins. Fixes the
                                                             defect without moving the handler's documented default, which still
                                                             governs a request that mentions the field not at all. --}}
                                                        <input type="hidden" name="is_active" value="0">
                                                        <input class="form-check-input" type="checkbox" value="1"
                                                               id="active_{{ $row->id }}" name="is_active" {{ (int) $row->is_active === 1 ? 'checked' : '' }}>
                                                        <label class="form-check-label ss-visually-hidden" for="active_{{ $row->id }}">{{ __('Active') }}</label>
                                                    </span>
                                                    <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Save') }}</button>
                                                </form>
                                            </td>
                                            <td><span class="ss-num">{{ (int) $row->priority }}</span></td>
                                            <td>{{ (int) $row->is_active === 1 ? __('Yes') : __('No') }}</td>
                                            <td>
                                                <form method="POST" action="{{ route('price-lists.destroy', $row->id) }}"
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
                    @else
                        <p>{{ __('You have no price lists yet.') }}</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('New price list') }}</h2>

                    @if (count($products) === 0)
                        <p class="ss-muted">{{ __('Add a published product before you set a price list.') }}</p>
                    @else
                        <form method="POST" action="{{ route('price-lists.store') }}" class="mt-2">
                            @csrf

                            <div class="row g-2 align-items-end">
                                <div class="col-sm-4">
                                    <label class="ss-field__label" for="pl_product">{{ __('Product') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                    <select class="form-control" id="pl_product" name="product_id" required>
                                        @foreach ($products as $product)
                                            <option value="{{ $product->id }}">{{ $product->name }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="col-sm-3">
                                    <label class="ss-field__label" for="pl_group">{{ __('Customer group') }}</label>
                                    <select class="form-control" id="pl_group" aria-describedby="pl_group-help" name="customer_group_id">
                                        <option value="">{{ __('All customers') }}</option>
                                        @foreach ($segments as $segment)
                                            <option value="{{ $segment->id }}">{{ $segment->name }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                @if (count($markets) > 0)
                                    <div class="col-sm-3">
                                        <label class="ss-field__label" for="pl_market">{{ __('Market') }}</label>
                                        <select class="form-control" id="pl_market" aria-describedby="pl_market-help" name="market_id">
                                            <option value="">{{ __('All markets') }}</option>
                                            @foreach ($markets as $market)
                                                <option value="{{ $market->id }}">{{ $market->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif

                                <div class="col-sm-2">
                                    <label class="ss-field__label" for="pl_price">{{ __('Price') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                    <input class="form-control ss-num" type="number" step="0.0001" min="0.0001"
                                           id="pl_price" name="unit_price" required>
                                </div>

                                <div class="col-sm-1">
                                    <label class="ss-field__label" for="pl_priority">{{ __('Priority') }}</label>
                                    <input class="form-control ss-num" type="number" id="pl_priority" name="priority" value="0">
                                </div>

                                <div class="col-sm-2">
                                    <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Create') }}</button>
                                </div>
                            </div>

                            <div class="form-check mt-2">
                                {{-- The same companion as the row form above, for the same measured reason. --}}
                                <input type="hidden" name="is_active" value="0">
                                <input class="form-check-input" type="checkbox" value="1" id="pl_active" name="is_active" checked>
                                <label class="form-check-label" for="pl_active">{{ __('Active') }}</label>
                            </div>

                            <p class="ss-muted mt-2" id="pl_group-help">
                                {{ __('A customer group is one of your customer segments. Leave it as “All customers” for a price everyone in your store pays. A group price is charged only to a signed-in customer who is a member of that segment.') }}
                            </p>

                            @if (count($markets) > 0)
                                <p class="ss-muted" id="pl_market-help">
                                    {{ __('A market is a region a shopper chooses in your storefront. Leave it as “All markets” for a price that applies everywhere you sell. When two prices could apply, a customer group wins over a market — so a price you agreed with a group is never replaced by a regional one.') }}
                                </p>
                            @else
                                <p class="ss-muted">
                                    {{ __('You have not named any markets yet, so every price here applies everywhere you sell. Add a market to set a different price for a region.') }}
                                </p>
                            @endif
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
