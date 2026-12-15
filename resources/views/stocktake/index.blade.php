{{-- INV-003 — STOCKTAKE AND ADJUSTMENTS: the only screen whose purpose is the stock figure itself.

     WHAT MAKES THIS SCREEN DIFFERENT FROM EVERY OTHER WRITER OF THE FIGURE is that it is the only
     one a merchant opens in order to change it. An order takes units, the product page sets a
     number while something else is being edited, an importer overwrites a catalogue -- here the
     figure IS the task, which is why each line carries both operations and why each says in words
     what it means.

     THE TWO OPERATIONS ARE NOT THE SAME OPERATION, and the screen says so rather than offering one
     box. A COUNT says "the shelf holds seven" and is only meaningful against the figure the
     merchant was shown, so it travels with that figure and is refused if a sale moved it. An
     ADJUSTMENT says "two of these were damaged", which is true whatever the column currently
     reads. Collapsing them would mean either refusing a correct write-off because of an unrelated
     sale, or silently putting a just-sold unit back on the shelf.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain zero
     slot references, so the slot shape renders perfect chrome with an EMPTY content area at HTTP
     200 -- invisible to a status assertion. `SlotLayoutViewsRenderTest` fails on it. --}}
@extends('layouts.app')

@section('page-title', __('Stocktake and adjustments'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('inventory.index') }}">{{ __('Stock levels') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Stocktake and adjustments') }}</li>
@endsection

@section('content')
    <div class="row">
        <div class="col-12">
            <x-ss.card :title="__('Make the recorded figure match the shelf')">
                <p class="ss-stat__hint">
                    {{ __('Count what is really there, or write off what is damaged or lost. Both change the figure your shop sells from, and both are recorded so you can see later what happened and why.') }}
                </p>

                {{-- SAID, NOT IMPLIED: this screen changes the sellable figure, which is the one
                     thing a merchant must understand before using it. The reserved-stock screen
                     says the opposite about itself, and the difference between the two is exactly
                     what a merchant needs to know. --}}
                <p class="ss-stat__hint">
                    {{ __('Unlike reserved stock, a change here is immediate and affects what shoppers can buy.') }}
                    <a class="ss-link" href="{{ route('stock-hold.index') }}">{{ __('Reserved stock') }}</a>
                </p>

                @unless ($recordInstalled)
                    {{-- SAID, NOT IMPLIED. The record's table is development-and-test only, so on an
                         installation without it the figure still changes and nothing is written
                         down -- and "no history yet" is a different fact from "this installation
                         keeps no history". --}}
                    <div class="alert alert-info" role="status">
                        <strong>{{ __('Stock history is not available on this installation') }}</strong>
                        <div>{{ __('Your changes will still be applied, but they will not be listed in the stock history.') }}</div>
                    </div>
                @endunless
            </x-ss.card>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <x-ss.card :title="__('Your products')">
                @if (count($products) > 0)
                    <div class="table-responsive">
                        <table class="table ss-table">
                            <caption class="ss-visually-hidden">{{ __('Count or adjust the stock figure, product by product') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Product') }}</th>
                                    <th scope="col">{{ __('Recorded stock') }}</th>
                                    <th scope="col">{{ __('Promised') }}</th>
                                    <th scope="col">{{ __('Available to sell') }}</th>
                                    <th scope="col">{{ __('I counted') }}</th>
                                    <th scope="col">{{ __('Adjust by') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($products as $product)
                                    @php($line = $rows[$product->id]['product'])
                                    @include('stocktake.partials.line', [
                                        'key' => 'p' . $product->id,
                                        'productId' => $product->id,
                                        'variantId' => 0,
                                        'name' => $product->name,
                                        'line' => $line,
                                        'adjustmentReasons' => $adjustmentReasons,
                                        'mayWrite' => $mayWrite,
                                    ])

                                    @foreach ($rows[$product->id]['variants'] as $variant)
                                        @include('stocktake.partials.line', [
                                            'key' => 'v' . $variant['id'],
                                            'productId' => $product->id,
                                            'variantId' => $variant['id'],
                                            'name' => $product->name . ' — ' . $variant['label'],
                                            'line' => $variant['figures'],
                                            'adjustmentReasons' => $adjustmentReasons,
                                            'mayWrite' => $mayWrite,
                                        ])
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    {{-- THE PAGINATOR VIEW IS NAMED, NEVER BARE. A bare `->links()` renders
                         `pagination::tailwind` and the merchant admin has NO Tailwind build, while
                         Bootstrap's own `bg-white` still paints -- measured at 1.21:1 in dark mode
                         on another admin screen. `MerchantAdminPaginatorViewTest` caught this view
                         with a bare call on the day it was written. --}}
                    {{ $products->links('layouts.global-pagination') }}
                @else
                    <p class="ss-stat__hint">{{ __('You have no products yet, so there is nothing to count.') }}</p>
                @endif
            </x-ss.card>
        </div>
    </div>
@endsection
