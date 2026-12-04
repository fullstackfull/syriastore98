@extends('layouts.app')

@section('page-title')
    {{ __('Channel rules') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('merchant.channels') }}">{{ __('Sales channels') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Channel rules') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        P04-CH-01 OBLIGATION 1 -- «كتالوج مركزي مع قواعد ظهور ونشر وتسعير حسب القناة».

        THE THREE RULES ARE THREE SEPARATE COLUMNS AND ARE KEPT SEPARATE HERE, because the plan
        names three things: «ظهور» (may the channel show it at all), «نشر» (is it published) and
        «تسعير» (at what price). Folding visibility into publication would silently answer a
        question the plan asks twice.

        THE GOVERNANCE DIRECTION IS WHAT THE WORD «مركزي» (CENTRAL) MEANS, and it is stated on the
        page rather than only in the engine: a channel rule may WITHHOLD a product the central
        catalogue publishes, and may NOT publish one the catalogue does not sell. ARCH-002 and
        EX-002 forbid a second catalogue, so the merchant is told that their own product screen
        remains the authority -- otherwise they would reasonably expect this screen to be able to
        put a draft product on a channel.

        THE PRICE COLUMN SHOWS BOTH FIGURES ON PURPOSE. A merchant setting a channel price needs to
        see the catalogue price it replaces -- the override REPLACES the base rather than adjusting
        it, and a screen that showed only one number would leave that ambiguous.

        AN EMPTY PRICE BOX CLEARS THE OVERRIDE and the field help says so. A ZERO is refused, which
        is owner decision J17's rule: a stored zero in a price column is the ambiguity that decision
        settled, and the failure direction is goods leaving at nothing.

        NO DIRECTION IS PINNED and every sentence this view says itself is `__()`. The product name
        is the merchant's own text, printed through Blade `{{ }}`.
    --}}

    @php
        $publicationLabels = [
            'published' => __('Published'),
            'withheld' => __('Withheld'),
        ];
    @endphp

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h2 class="h5 mb-1">{{ $channel['name'] }}</h2>

                <p class="ss-muted mb-2">{{ $channel['code'] }}</p>

                <div class="mb-2">
                    <x-ss.status-badge :tone="$channel['is_enabled'] ? 'success' : 'neutral'"
                                       :label="$channel['is_enabled'] ? __('Enabled') : __('Disabled')" />
                    <x-ss.status-badge :tone="$channel['is_ready'] ? 'success' : 'warning'"
                                       :label="$channel['is_ready'] ? __('Ready') : __('Not ready')" />
                </div>

                @unless ($channel['is_enabled'] && $channel['is_ready'])
                    <div class="ss-alert ss-alert--warning mb-2" role="status">
                        {{ __('This channel publishes nothing while it is disabled or not ready. The rules you set here are kept and take effect when you turn it on.') }}
                    </div>
                @endunless

                <p class="ss-muted mb-0">
                    {{ __('Your product screen stays the authority. A channel rule can hold a product back from this channel, but it cannot put a product on sale that your catalogue does not sell.') }}
                </p>
            </x-ss.card>
        </div>
    </div>

    @if (session('error'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--danger mb-3" role="alert">{{ session('error') }}</div>
            </div>
        </div>
    @endif

    @if (session('success'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--success mb-3" role="status">{{ session('success') }}</div>
            </div>
        </div>
    @endif

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h3 class="h6 mb-2">{{ __('Your catalogue on this channel') }}</h3>

                @if (empty($products))
                    <x-ss.empty :title="__('No products yet')"
                                :body="__('Add a product to your catalogue first. A channel can only show products your store already sells.')" />
                @else
                    @foreach ($products as $product)
                        <div class="ss-panel mb-3">
                            <div class="mb-2">
                                <span class="fw-semibold">{{ $product['name'] }}</span>

                                @if ((int) $product['status'] !== 1)
                                    <x-ss.status-badge tone="warning"
                                                       :label="__('Not sold by your catalogue')" />
                                @endif
                            </div>

                            <p class="ss-muted mb-2">
                                {{ __('Your catalogue price: :price', ['price' => $product['central_price'] ?? __('not for sale')]) }}
                                &middot;
                                {{ __('This channel charges: :price', ['price' => $product['channel_price'] ?? __('nothing — it is not published here')]) }}
                            </p>

                            <form method="POST"
                                  action="{{ route('merchant.channels.rules.save', $channel['id']) }}"
                                  class="row g-2">
                                @csrf
                                <input type="hidden" name="product_id" value="{{ $product['id'] }}">

                                <div class="col-md-4">
                                    <label class="form-label" for="ss-pub-{{ $product['id'] }}">
                                        {{ __('Publication on this channel') }}
                                    </label>
                                    <select class="form-control" id="ss-pub-{{ $product['id'] }}"
                                            name="publication_state">
                                        @foreach ($publicationStates as $state)
                                            <option value="{{ $state }}"
                                                @selected(($product['rule']['publication_state'] ?? 'withheld') === $state)>
                                                {{ $publicationLabels[$state] ?? $state }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label" for="ss-price-{{ $product['id'] }}">
                                        {{ __('Price on this channel') }}
                                    </label>
                                    <input class="form-control" id="ss-price-{{ $product['id'] }}"
                                           name="price_override" inputmode="decimal"
                                           value="{{ $product['rule']['price_override'] ?? '' }}"
                                           aria-describedby="ss-price-{{ $product['id'] }}-help">
                                    <x-ss.field-help for="ss-price-{{ $product['id'] }}">
                                        {{ __('Leave empty to charge your catalogue price. A channel price must be greater than zero.') }}
                                    </x-ss.field-help>
                                </div>

                                <div class="col-md-4 d-flex flex-column justify-content-end">
                                    {{-- The hidden zero: an unchecked box submits nothing, and the
                                         pair makes "not visible" an explicit value. --}}
                                    <input type="hidden" name="is_visible" value="0">
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="checkbox" value="1" name="is_visible"
                                               id="ss-visible-{{ $product['id'] }}"
                                               @checked(($product['rule']['is_visible'] ?? 1))>
                                        <label class="form-check-label" for="ss-visible-{{ $product['id'] }}">
                                            {{ __('Visible on this channel') }}
                                        </label>
                                    </div>

                                    <button type="submit" class="btn btn-primary">{{ __('Save rule') }}</button>
                                </div>
                            </form>
                        </div>
                    @endforeach
                @endif

                <span class="d-none" data-ss-marker="ss-channel-rules-end">ss-channel-rules-end</span>
            </x-ss.card>
        </div>
    </div>
@endsection
