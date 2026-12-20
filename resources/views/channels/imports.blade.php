@extends('layouts.app')

@section('page-title')
    {{ __('Channel orders') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('merchant.channels') }}">{{ __('Sales channels') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Channel orders') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        P04-CH-01 / CHAN-004 -- OBLIGATION 4's MERCHANT SURFACE.

        «استيراد الطلبات الخارجية دون تكرار» -- importing external orders without duplication.

        TWO LISTS, AND THE SECOND IS WHAT MAKES THE OBLIGATION COMPLETE. The ledger says which
        external orders were seen and what each became. The exceptions list says which LINES an
        import could not match -- and a screen with only the ledger would show a merchant that an
        order arrived and never tell them why it has not become an order. An unmatched line is held
        and surfaced here, never dropped: a dropped line writes an order whose total disagrees with
        what the shopper paid.

        NO PARTIAL ORDER IS EVER WRITTEN, so a held order has no local order id at all. That is why
        the ledger's "Became" column reads as an ABSENCE rather than as a zero -- the same rule
        `Order::SOURCES` gives for a NULL source: giving the absence a name would let it be read as
        something somebody established.

        OBLIGATION 3 IS NOT HERE AND MUST NOT BE, as on the channel list: `ChannelOrderConflicts`
        reads `zid_orders`, whose `store_id` is ZID's identifier and not a tenant's, so there is no
        column to write an ownership predicate against (owner decision J294).

        COLOUR CARRIES NOTHING ALONE. Every state is an `x-ss.status-badge`, whose dot is not
        decoration (WCAG 1.4.1): a waiting line differs from a finished one by a WORD.

        NO DIRECTION IS PINNED: no `ml-`/`mr-`/`ps-`/`pe-`, no `text-left`, no `dir`. The layout
        forces `dir="rtl"` for an Arabic principal and this mirrors with it; `mb-*` is block
        direction and is safe.

        THE CHANNEL'S OWN STRINGS -- a SKU, a product title, a shop name, an order reference -- are
        THIRD-PARTY TEXT and print through Blade `{{ }}`, which is the control and not a
        convenience. Everything this view says itself is `__()` and declared in both language files.
    --}}

    @php
        $reasonLabels = [
            'unknown_sku' => __('This code is not one of your products'),
            'no_identifier' => __('The channel sent no code at all'),
            'not_sold' => __('That product is no longer sold here'),
        ];
    @endphp

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h2 class="h5 mb-1">{{ __('Orders from :channel', ['channel' => $channel['name']]) }}</h2>

                <p class="ss-muted mb-0">
                    {{ __('Orders placed on this channel become real orders in your store, with their stock taken off your catalogue. The same order is never brought in twice.') }}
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

    @if (session('warning'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--warning mb-3" role="alert">{{ session('warning') }}</div>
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

    @if (! $importsAvailable)
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--info mb-3" role="status">
                    {{ __('Order import is not installed in this environment, so nothing can be brought in here yet.') }}
                </div>
            </div>
        </div>
    @endif

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h3 class="h6 mb-2">{{ __('Bring in new orders') }}</h3>

                @if (! $inboundCapable)
                    {{--
                        A MISSING CAPABILITY IS NOT A MISSING SETTING, and the two must not look
                        alike: there is nothing the merchant can configure that would make this
                        work, so the panel offers no button rather than a button that always
                        refuses. `ChannelOrderFetcher::INBOUND_CAPABILITY` is where the per-channel
                        answer is declared, and it is a statement about this platform's clients and
                        not about the provider.
                    --}}
                    <div class="ss-alert ss-alert--info mb-0" role="status">
                        {{ __('This platform cannot yet read orders from this kind of channel. You can still see anything it has already sent, below.') }}
                    </div>
                @else
                    <p class="ss-muted mb-2">
                        {{ __('This asks the channel for its recent orders. You can press it as often as you like: an order already brought in is recognised and left alone.') }}
                    </p>

                    <form method="POST" action="{{ route('merchant.channels.imports.fetch', $channel['id']) }}">
                        @csrf
                        <button type="submit" class="btn btn-primary" @disabled(! $importsAvailable)>
                            {{ __('Bring in new orders') }}
                        </button>
                    </form>
                @endif
            </x-ss.card>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h3 class="h6 mb-2">{{ __('Lines waiting for you') }}</h3>

                <p class="ss-muted mb-2">
                    {{ __('An order whose lines this store could not recognise is held, not dropped. Say which of your products each line is and the order can be finished.') }}
                </p>

                @if (empty($exceptions))
                    <x-ss.empty :title="__('Nothing is waiting')"
                                :body="__('Every line of every order brought in from this channel matched one of your products.')" />
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table">
                            <caption class="ss-muted">
                                {{ __('Lines from this channel that could not be matched, oldest first.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Order reference at the channel') }}</th>
                                    <th scope="col">{{ __('What the channel called it') }}</th>
                                    <th scope="col">{{ __('Code') }}</th>
                                    <th scope="col">{{ __('Quantity') }}</th>
                                    <th scope="col">{{ __('Why it is waiting') }}</th>
                                    <th scope="col">{{ __('Which of your products is it?') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($exceptions as $line)
                                    <tr>
                                        <th scope="row">{{ $line['external_order_id'] }}</th>
                                        <td>{{ $line['external_name'] ?? '' }}</td>
                                        <td>
                                            @if (($line['external_sku'] ?? null) === null)
                                                {{-- AN ABSENCE, RENDERED AS ONE. The channel sent no code, which is
                                                     the `no_identifier` reason in the next column; a dash is this
                                                     project's idiom for an absent value and it needs no colour. --}}
                                                <span aria-hidden="true">&mdash;</span>
                                                <span class="visually-hidden">{{ __('No code') }}</span>
                                            @else
                                                {{ $line['external_sku'] }}
                                            @endif
                                        </td>
                                        <td>{{ $line['quantity'] }}</td>
                                        <td>
                                            <x-ss.status-badge tone="warning"
                                                               :label="$reasonLabels[$line['reason']] ?? __('Waiting for you')" />
                                        </td>
                                        <td>
                                            <form method="POST"
                                                  action="{{ route('merchant.channels.imports.resolve', $channel['id']) }}"
                                                  class="d-flex gap-2 align-items-end flex-wrap">
                                                @csrf
                                                <input type="hidden" name="exception_id" value="{{ $line['id'] }}">

                                                <div>
                                                    <label class="visually-hidden"
                                                           for="ss-import-line-{{ $line['id'] }}">
                                                        {{ __('Which of your products is it?') }}
                                                    </label>
                                                    <select class="form-select" name="product_id"
                                                            id="ss-import-line-{{ $line['id'] }}" required>
                                                        <option value="">{{ __('Choose a product') }}</option>
                                                        @foreach ($products as $product)
                                                            <option value="{{ $product['id'] }}">{{ $product['name'] }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>

                                                <button type="submit" class="btn btn-secondary">{{ __('Save') }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ss.card>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h3 class="h6 mb-2">{{ __('External orders claimed from a channel') }}</h3>

                <p class="ss-muted mb-2">
                    {{ __('Every order a channel sends is claimed once. A second arrival of the same order is recognised and not imported again.') }}
                </p>

                @if (empty($imports))
                    <x-ss.empty :title="__('No external orders yet')"
                                :body="__('When a connected channel sends an order, it is listed here with the reference the channel used.')" />
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table">
                            <caption class="ss-muted">
                                {{ __('External orders this store has claimed, oldest first.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Channel') }}</th>
                                    <th scope="col">{{ __('Channel shop') }}</th>
                                    <th scope="col">{{ __('Order reference at the channel') }}</th>
                                    <th scope="col">{{ __('Became') }}</th>
                                    <th scope="col">{{ __('First claimed') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($imports as $import)
                                    <tr>
                                        <th scope="row">{{ $import['channel_code'] }}</th>
                                        <td>{{ $import['channel_store_id'] }}</td>
                                        <td>{{ $import['external_order_id'] }}</td>
                                        <td>
                                            @if (($import['local_id'] ?? null) === null)
                                                <x-ss.status-badge tone="warning"
                                                                   :label="__('Seen, not finished')" />
                                            @else
                                                <x-ss.status-badge tone="success"
                                                                   :label="__('Order :id', ['id' => $import['local_id']])" />
                                            @endif
                                        </td>
                                        <td>{{ $import['first_seen_at'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <span class="d-none" data-ss-marker="ss-channel-import-screen-end">ss-channel-import-screen-end</span>
            </x-ss.card>
        </div>
    </div>
@endsection
