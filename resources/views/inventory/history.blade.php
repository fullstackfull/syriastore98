{{--
    `INV-003` — WHY IS THIS 7 AND NOT 9: one product's stock history.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape: `layouts/app.blade.php` is the
    WorkDo layout and contains zero `$slot` references, so a view in that shape renders perfect
    chrome, HTTP 200 and an EMPTY content area. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it
    because the failure is otherwise invisible.

    THREE THINGS THIS SCREEN DOES NOT DO, each of them deliberate:

      * IT PRINTS NO RUNNING TOTAL AND NO BALANCE. Not a column of them, not a footer. D-15 forbids
        inferring stock from anything but `products.product_stock`, and a running figure here would
        be that inference wearing a merchant-friendly costume -- the merchant would reconcile the
        last row against the product's figure and raise a ticket about whichever disagreed. The
        product's own figure is printed ONCE, at the top, labelled as the authoritative one.
      * IT COMPUTES NOTHING. Every row comes out of `App\Support\Commerce\StockHistory`, which
        interleaves two records and normalises them. A figure computed here would be a second
        source for a quantity a merchant acts on.
      * IT DOES NOT TREAT AN ABSENT RECORD AS AN ABSENT EVENT. Both tables are
        development-and-test only, so on an installation without them the screen says so in terms.
        `StockMovement`'s three-state reader exists to keep that distinction and a screen that
        quietly printed "nothing happened" would undo the whole design.

    MOVEMENTS AND CORRECTIONS ARE PRINTED DIFFERENTLY ON PURPOSE. A movement has a direction and a
    quantity (an order took three); a correction has a before and an after (somebody set it to
    seven). They are never flattened into one signed number, because that number is the thing
    somebody would add up.

    NO PHYSICAL DIRECTION anywhere: the page is rendered RTL for Arabic and LTR for English from the
    same markup, so `ss-num` keeps a figure left-to-right and nothing here says left or right.

    THE TEST SEAMS are `data-ss-history-kind` on each row and `data-ss-history-sentence` on the
    sentence cell, because a page of small integers makes an assertion on a bare number satisfiable
    by any of them.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Stock history') }}
@endsection

@section('breadcrumb')
    {{-- `ss-breadcrumb__link` IS NOT DECORATION: without it the anchor keeps the host theme's own
         brand colour instead of the token redefined per theme, which is a contrast failure in dark
         mode on three of the four themes. Caught by `BreadcrumbContractTest` on this very file. --}}
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('inventory.index') }}">{{ __('Stock levels') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Stock history') }}</li>
@endsection

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <h2 class="ss-heading-2">{{ __('Stock history for :product', ['product' => $product->name]) }}</h2>

        <p class="ss-muted">
            {{ __('Every recorded change to this product\'s stock, newest first. This is a record of what happened, not a running total.') }}
        </p>

        {{-- THE AUTHORITATIVE FIGURE, PRINTED ONCE AND LABELLED. It is the answer to "what is it
             now"; the table below answers "how did it get there". Printing it per row as a running
             balance is the thing this screen refuses to do. --}}
        <p class="ss-stat__hint" data-ss-history-recorded="{{ $product->id }}">
            {{ __('Recorded stock right now') }}:
            <span class="ss-num">{{ (int) $product->product_stock }}</span>
            <span class="ss-muted">{{ __('This figure on your product is the only authoritative one.') }}</span>
        </p>

        @unless ($recordsAvailable['movements'] && $recordsAvailable['corrections'])
            {{-- ABSENCE OF EVIDENCE, SAID AS ABSENCE OF EVIDENCE. Never "nothing happened". --}}
            <p class="ss-alert ss-alert--warning" data-ss-history-unavailable="1">
                @unless ($recordsAvailable['movements'])
                    {{ __('The record of order movements is not installed here, so this screen cannot show what orders took or gave back. That is not the same as nothing having happened.') }}
                @endunless
                @unless ($recordsAvailable['corrections'])
                    {{ __('The record of set figures is not installed here, so this screen cannot show what was typed or imported. That is not the same as nothing having happened.') }}
                @endunless
            </p>
        @endunless
    </div>
</div>

<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('What happened to this product\'s stock')">
            @if (count($history) > 0)
                <div class="ss-table-wrap">
                    <table class="table ss-table mb-0">
                        <caption class="ss-visually-hidden">{{ __('Recorded stock changes, newest first') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('When') }}</th>
                                <th scope="col">{{ __('Line') }}</th>
                                <th scope="col">{{ __('What happened') }}</th>
                                <th scope="col">{{ __('Where it came from') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($history as $event)
                                <tr data-ss-history-kind="{{ $event['kind'] }}">
                                    <td>
                                        <span class="ss-num">{{ $event['at'] }}</span>
                                    </td>

                                    <td>
                                        @if ($event['variant_id'] === null)
                                            {{ __('This product') }}
                                        @else
                                            {{ __('Variant: :label', ['label' => $variantLabels[$event['variant_id']] ?? ('#' . $event['variant_id'])]) }}
                                        @endif
                                    </td>

                                    <td data-ss-history-sentence="{{ $event['kind'] }}-{{ $event['id'] }}">
                                        @if ($event['kind'] === \App\Support\Commerce\StockHistory::KIND_MOVEMENT)
                                            {{-- A MOVEMENT. `applied` false is NOT a movement that
                                                 happened -- it is an order that asked and was
                                                 refused, and saying "took 3" about it would be a
                                                 record of something that did not occur. --}}
                                            @if (! $event['applied'])
                                                {{ __('An order asked for :count units and the stock was not moved', ['count' => $event['quantity']]) }}
                                            @elseif ($event['direction'] === \App\Services\StockMovement::OUT)
                                                {{ __('An order took :count units', ['count' => $event['quantity']]) }}
                                            @else
                                                {{ __('Units came back: :count', ['count' => $event['quantity']]) }}
                                            @endif
                                        @else
                                            {{-- A CORRECTION. A NULL `before` is "there was no prior
                                                 figure" -- a product being created -- and must not
                                                 be printed as zero. --}}
                                            @if ($event['before'] === null)
                                                {{ __('The figure was set to :after', ['after' => $event['after']]) }}
                                            @else
                                                {{ __('The figure changed from :before to :after', ['before' => $event['before'], 'after' => $event['after']]) }}
                                            @endif
                                        @endif
                                    </td>

                                    <td>
                                        @if ($event['kind'] === \App\Support\Commerce\StockHistory::KIND_MOVEMENT)
                                            @switch ($event['reason'])
                                                @case (\App\Services\StockMovement::REASON_ORDER_PLACE)
                                                    {{ __('An order was placed') }}
                                                    @break
                                                @case (\App\Services\StockMovement::REASON_ORDER_CANCEL)
                                                    {{ __('An order was cancelled') }}
                                                    @break
                                                @case (\App\Services\StockMovement::REASON_ORDER_RETURN)
                                                    {{ __('An order was returned') }}
                                                    @break
                                                @case (\App\Services\StockMovement::REASON_REFUND)
                                                    {{ __('A refund was made') }}
                                                    @break
                                                @default
                                                    {{ __('An order path') }}
                                            @endswitch

                                            @if ($event['order_id'] !== null)
                                                <span class="ss-stat__hint">{{ __('Order #:id', ['id' => $event['order_id']]) }}</span>
                                            @else
                                                {{-- NOT ATTRIBUTED IS A FACT, NOT A GAP. Stock moves
                                                     before the order row exists on every gateway
                                                     path, so an unattributed row is the honest
                                                     record of what happened. --}}
                                                <span class="ss-stat__hint">{{ __('Not linked to an order') }}</span>
                                            @endif
                                        @else
                                            @switch ($event['source'])
                                                @case (\App\Services\StockCorrections::SOURCE_MERCHANT_FORM)
                                                    {{ __('Typed on your product page') }}
                                                    @break
                                                @case (\App\Services\StockCorrections::SOURCE_ADMIN_API)
                                                    {{ __('Sent from your mobile app') }}
                                                    @break
                                                @case (\App\Services\StockCorrections::SOURCE_SHOPIFY_IMPORT)
                                                    {{ __('Written by a Shopify import') }}
                                                    @break
                                                @case (\App\Services\StockCorrections::SOURCE_WOOCOMMERCE_IMPORT)
                                                    {{ __('Written by a WooCommerce import') }}
                                                    @break
                                                {{-- INV-003's OWN DOOR. The four above set a figure
                                                     while doing something else; this one exists to
                                                     correct it, so the merchant is told WHICH of
                                                     the two things they did -- see the event line
                                                     below, which no other source needs. --}}
                                                @case (\App\Services\StockCorrections::SOURCE_STOCKTAKE)
                                                    {{ __('Done on the stocktake screen') }}
                                                    @break
                                                @default
                                                    {{ __('A door that sets the figure') }}
                                            @endswitch

                                            {{-- THE REASON, AND ONLY WHERE THERE IS ONE TO GIVE.
                                                 The `event` column means "what happened at that
                                                 door", and for the stocktake door that is the
                                                 merchant's own answer to *why*: the whole point of
                                                 this screen. The other four sources' events say
                                                 only whether a product or a variant was being
                                                 created or edited, which the line already shows,
                                                 so printing them would be noise. --}}
                                            @switch ($event['event'])
                                                @case (\App\Services\StockCorrections::EVENT_STOCKTAKE_COUNT)
                                                    <span class="ss-stat__hint">{{ __('You counted the shelf') }}</span>
                                                    @break
                                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_DAMAGED)
                                                    <span class="ss-stat__hint">{{ __('Damaged') }}</span>
                                                    @break
                                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_LOST)
                                                    <span class="ss-stat__hint">{{ __('Lost or stolen') }}</span>
                                                    @break
                                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_FOUND)
                                                    <span class="ss-stat__hint">{{ __('Found more than recorded') }}</span>
                                                    @break
                                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_RETURNED)
                                                    <span class="ss-stat__hint">{{ __('Put back on the shelf') }}</span>
                                                    @break
                                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_OTHER)
                                                    <span class="ss-stat__hint">{{ __('Another reason') }}</span>
                                                    @break
                                            @endswitch

                                            @if ($event['note'] !== null)
                                                <span class="ss-stat__hint">{{ $event['note'] }}</span>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="ss-muted" data-ss-history-empty="1">
                    {{ __('Nothing has been recorded for this product yet.') }}
                </p>
            @endif
        </x-ss.card>

        <p class="ss-stat__hint">
            <a class="ss-link" href="{{ route('inventory.index') }}">{{ __('Back to stock levels') }}</a>
        </p>
    </div>
</div>
@endsection
