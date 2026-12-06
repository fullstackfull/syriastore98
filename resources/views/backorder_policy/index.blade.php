{{-- INV-006 — THE BACKORDER POLICY: one default for the shop, and a date per product.

     WHAT THIS SCREEN CANNOT DO IS THE FIRST THING IT SAYS. The default applies to products created
     from here on and the date is information about an already-permitted sale. Nothing here changes
     whether a sale is allowed: that is `BackorderPolicy::permitsOversell()`, read by the stock
     service and the payment guard, and neither reads anything this screen writes. A screen that
     could retroactively permit overselling across a catalogue would be a live stock-rule change,
     which the owner reserves.

     THE LIST HOLDS ONLY THE PRODUCTS THAT ALREADY PERMIT A BACKORDER. A date on a product that
     refuses one would be a promise about a sale that will not happen, and offering the field would
     imply the date grants something.

     THE WORD IS BACKORDER AND NOT PRE-ORDER, which is the owner's `J58` and not a preference:
     `products.stock_order_status` is the backorder permission, while this panel's "Pre Order" is an
     ORDER STATUS with its own Kanban group. `SaleAvailability::backorderLineLabel()` carries the
     measurement.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain zero
     slot references, so the slot shape renders empty chrome at HTTP 200. --}}
@extends('layouts.app')

@section('page-title', __('Backorder policy'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('inventory.index') }}">{{ __('Stock levels') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Backorder policy') }}</li>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-4">
            <x-ss.card :title="__('What new products start with')"
                :note="__('The choice a new product begins with when nobody states one — on the web form, in the app, or over the API.')">
                @permission('Edit Products')
                    <form method="POST" action="{{ route('backorder-policy.default') }}">
                        @csrf
                        <fieldset class="ss-field">
                            <legend class="ss-label">{{ __('Allow BackOrders:') }}</legend>

                            {{-- THE THREE WORDS COME FROM `BackorderPolicy::CHOICES` and are not
                                 re-spelled here. A fourth literal for the column that decides
                                 whether a shop can oversell is how two vocabularies drift. --}}
                            @foreach ($choices as $choice)
                                <div class="form-check">
                                    <input type="radio" class="form-check-input"
                                        id="choice-{{ $choice }}" name="choice" value="{{ $choice }}"
                                        @checked($storeDefault === $choice)>
                                    <label class="form-check-label" for="choice-{{ $choice }}">
                                        @if ($choice === \App\Support\Commerce\BackorderPolicy::NOT_ALLOW)
                                            {{ __('Do not allow') }}
                                        @elseif ($choice === \App\Support\Commerce\BackorderPolicy::NOTIFY_CUSTOMER)
                                            {{ __('Allow, But notify customer') }}
                                        @else
                                            {{ __('Allow') }}
                                        @endif
                                    </label>
                                </div>
                            @endforeach
                        </fieldset>

                        <x-ss.field-help for="choice-{{ \App\Support\Commerce\BackorderPolicy::NOT_ALLOW }}">
                            {{ __('This does not change the products you already have. Each product keeps its own choice.') }}
                        </x-ss.field-help>

                        <div class="ss-actionbar mt-3">
                            <button type="submit" class="ss-btn ss-btn--primary">
                                <i class="ti ti-device-floppy" aria-hidden="true"></i>
                                <span>{{ __('Save default') }}</span>
                            </button>
                        </div>
                    </form>
                @else
                    <dl class="ss-deflist mb-0">
                        <dt>{{ __('Allow BackOrders:') }}</dt>
                        <dd>
                            @if ($storeDefault === \App\Support\Commerce\BackorderPolicy::NOT_ALLOW)
                                {{ __('Do not allow') }}
                            @elseif ($storeDefault === \App\Support\Commerce\BackorderPolicy::NOTIFY_CUSTOMER)
                                {{ __('Allow, But notify customer') }}
                            @else
                                {{ __('Allow') }}
                            @endif
                        </dd>
                    </dl>
                @endpermission
            </x-ss.card>
        </div>

        <div class="col-xl-8">
            <x-ss.card :title="__('When each one comes back')"
                :note="__('Only the products you already allow backorders on. A date tells a shopper what they are waiting for; it does not change what may be sold.')">
                @if ($products->total() === 0)
                    <x-ss.empty icon="calendar-time" :title="__('No products allow backorders')"
                        :body="__('Set a product to allow backorders on its own page, and it will appear here for a date.')" />
                @else
                    <div class="ss-table-wrap">
                        <table class="table ss-table mb-0">
                            <caption class="visually-hidden">
                                {{ __('Every product that allows backorders, and the date you have promised it back for') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Product') }}</th>
                                    <th scope="col">{{ __('Allow BackOrders:') }}</th>
                                    <th scope="col">{{ __('Available from') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($products as $product)
                                    <tr>
                                        <th scope="row">{{ $product->name }}</th>
                                        <td>
                                            @if ($product->stock_order_status === \App\Support\Commerce\BackorderPolicy::NOTIFY_CUSTOMER)
                                                <span class="ss-badge ss-badge--info">{{ __('Allow, But notify customer') }}</span>
                                            @else
                                                <span class="ss-badge ss-badge--info">{{ __('Allow') }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            @permission('Edit Products')
                                                {{-- ONE FORM PER ROW. A single form over the whole
                                                     table would post every date on every save, so
                                                     one bad day would refuse the row the merchant
                                                     had just corrected along with every other. --}}
                                                <form method="POST"
                                                    action="{{ route('backorder-policy.promise', ['product' => $product->id]) }}"
                                                    class="d-flex flex-wrap gap-2 align-items-center">
                                                    @csrf
                                                    <label class="visually-hidden"
                                                        for="available-from-{{ $product->id }}">
                                                        {{ __('The date :name is available from', ['name' => $product->name]) }}
                                                    </label>
                                                    {{-- CLEARING THE FIELD REMOVES THE PROMISE, which
                                                         is why there is no separate remove button:
                                                         two ways to express one thing is two things
                                                         to keep in step. --}}
                                                    <input type="date" class="ss-input"
                                                        id="available-from-{{ $product->id }}"
                                                        name="available_from"
                                                        value="{{ $promises[$product->id] ?? '' }}"
                                                        min="{{ now()->format('Y-m-d') }}"
                                                        max="{{ now()->addDays(\App\Services\Commerce\BackorderPromises::HORIZON_DAYS)->format('Y-m-d') }}">
                                                    <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">
                                                        <i class="ti ti-device-floppy" aria-hidden="true"></i>
                                                        <span>{{ __('Save') }}</span>
                                                    </button>
                                                </form>
                                            @else
                                                @if (isset($promises[$product->id]))
                                                    {{ $promises[$product->id] }}
                                                @else
                                                    <span class="ss-muted">{{ __('No date') }}</span>
                                                @endif
                                            @endpermission
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-3">
                        {{ $products->withQueryString()->links('layouts.global-pagination') }}
                    </div>
                @endif
            </x-ss.card>
        </div>
    </div>
@endsection
