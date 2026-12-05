{{--
    `P04-P4-02` / `INV-001` / `INV-009` — WHERE THIS STORE'S UNITS ARE.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape — see `warehouses/index.blade.php`'s
    header for that and for the rest of the rules this screen follows.

    THE ONE THING TO UNDERSTAND BEFORE EDITING THIS FILE:

        Σ(the figures in a product's row) === products.product_stock

    and the DEFAULT warehouse's figure is **not stored anywhere**. It is
    `product_stock − Σ(named allocations)`, computed by `WarehouseInventory::breakdownFor()`. A
    figure printed here that came from anywhere else would be a SECOND SOURCE OF TRUTH for the
    sellable total — it could disagree with `product_stock`, and once two numbers can disagree
    something has to reconcile them, which is the parallel inventory engine `ARCH-002` «عدم تكرار
    محركات المنتجات والمخزون والطلبات والتسعير.» and `EX-002` forbid. So every number in the
    breakdown comes out of `$breakdowns[$product->id]` and nothing is computed in this view.
    `WarehouseScreenTest::test_the_breakdown_screen_sums_to_the_authoritative_total` reads the two
    figures off the rendered markup for exactly that reason, which is what
    `data-ss-warehouse-quantity` is for — it is a test seam, deliberately, and not styling.

    NOTHING ON THIS SCREEN MOVES `products.product_stock`. That column is the only one
    `ProductStockService`'s conditional `UPDATE ... WHERE product_stock >= ?` names, and it is the
    whole oversell control on this platform. This screen answers *where the units are*, never
    *whether they may be sold* — which is why it cannot change what a shopper is charged or whether
    an order is accepted.

    `INV-009` «عدم اعتبار المخزون السالب متاحاً للبيع الفوري.» The default's figure CAN be negative,
    when a merchant has allocated more than the product holds. It is shown AS IT REALLY IS, because
    it is the merchant's only signal that an allocation is wrong, and the word beside it says it is
    not available to sell. Clamping the figure would hide the signal; calling a negative figure
    available is what the decision forbids.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Where your stock is') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('warehouses.index') }}">{{ __('Warehouses') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Where your stock is') }}</li>
@endsection

@section('content')
@php
    // The named warehouses a figure may be set for. The DEFAULT is excluded because its figure is
    // the derived remainder: a row FOR it would sit inside the sum that derives it, and the
    // breakdown would then come to `total - (that row)`. The service refuses such a write with its
    // own outcome constant; not offering it is the same rule, said earlier.
    $allocatable = array_values(array_filter($warehouses, fn ($w) => ! $w['is_default']));
@endphp

<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('This is a record of where your units sit. It does not change how many you have, and it is never what decides whether something can be sold.') }}
        </p>

        @if (! $installed)
            <div class="ss-scope ss-alert ss-alert--warning" role="status">
                <div class="ss-alert__content">
                    {{ __('Warehouses are not available on this installation yet. Ask your administrator to enable them.') }}
                </div>
            </div>
        @elseif (count($warehouses) === 0)
            <div class="ss-scope ss-alert ss-alert--info" role="status">
                <div class="ss-alert__content">
                    {{ __('You have no warehouses yet, so all of your stock is simply in stock.') }}
                    <a class="ss-link" href="{{ route('warehouses.index') }}">{{ __('Add a warehouse') }}</a>
                </div>
            </div>
        @endif
    </div>
</div>

<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Your products')">
            @if (count($products) > 0)
                <div class="table-responsive">
                    <table class="table ss-table">
                        <caption class="ss-visually-hidden">{{ __('Where your stock is, product by product') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Product') }}</th>
                                <th scope="col">{{ __('In stock') }}</th>
                                <th scope="col">{{ __('Where those units are') }}</th>
                                <th scope="col">{{ __('Action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($products as $product)
                                @php $breakdown = $breakdowns[$product->id] ?? []; @endphp
                                <tr>
                                    <th scope="row">{{ $product->name }}</th>

                                    <td>
                                        {{-- `ss-num` so the figure stays left-to-right on an Arabic
                                             page. This is `products.product_stock` printed as it
                                             stands -- the authoritative total, which this screen
                                             reads and never writes. --}}
                                        <span class="ss-num">{{ (int) $product->product_stock }}</span>

                                        @if ($product->variant_product)
                                            <span class="ss-stat__hint">
                                                {{ __('This product is sold in variants, which hold their own stock. The figure here is the product\'s own.') }}
                                            </span>
                                        @endif
                                    </td>

                                    <td>
                                        @if (count($breakdown) === 0)
                                            <span class="ss-muted">{{ __('In stock, with no place recorded.') }}</span>
                                        @else
                                            <ul class="list-unstyled mb-0">
                                                @foreach ($breakdown as $line)
                                                    <li>
                                                        {{ $line['name'] }}:
                                                        {{--
                                                            THE TEST SEAM. `data-ss-warehouse-quantity`
                                                            carries the warehouse's own id, so an
                                                            assertion about a figure cannot be
                                                            satisfied by the same number appearing
                                                            somewhere else on a page that also prints
                                                            totals, prices and a paginator.
                                                        --}}
                                                        <span class="ss-num"
                                                              data-ss-warehouse-quantity="{{ $line['warehouse_id'] }}">{{ $line['quantity'] }}</span>

                                                        @if ($line['is_default'])
                                                            <span class="ss-stat__hint">{{ __('the default, which holds what is left over') }}</span>
                                                        @endif

                                                        @if (! $line['is_active'])
                                                            <span class="ss-stat__hint">{{ __('out of service') }}</span>
                                                        @endif

                                                        @if ($line['quantity'] < 0)
                                                            {{-- `INV-009`. The figure is shown as it
                                                                 really is and the words say it is
                                                                 not sellable. See the file header. --}}
                                                            <span class="ss-stat__hint">
                                                                {{ __('You have placed more units elsewhere than this product holds, so there is nothing left over to sell from here.') }}
                                                            </span>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif

                                        {{--
                                            `P04-P4-02` GAP (c) — EACH VARIANT'S OWN PLACE.

                                            A variant line sells from `product_variants.stock` and
                                            `ProductStockService` sources it from a `variant_id`-keyed
                                            row, so its breakdown is a DIFFERENT dimension with its
                                            own invariant:

                                                Σ(a variant's figures) === that variant's own stock

                                            which is why the figures here will NOT come to the
                                            product's total above, and must not be expected to. The
                                            list comes out of `WarehouseInventory::breakdownFor()`
                                            with the variant id; nothing is computed in this view,
                                            for the reason the file header gives.

                                            `data-ss-variant-quantity` carries BOTH ids, because a
                                            page with several variants, a product total, prices and
                                            a paginator has the same small integers all over it and
                                            an assertion on a bare number is satisfied by any of them.
                                        --}}
                                        @if (count($variants[$product->id] ?? []) > 0)
                                            <ul class="list-unstyled mb-0 mt-2 ss-stat__hint">
                                                @foreach ($variants[$product->id] as $variant)
                                                    <li>
                                                        <strong>{{ $variant['label'] }}</strong>
                                                        ({{ __('its own stock') }}:
                                                        <span class="ss-num">{{ $variant['stock'] }}</span>)

                                                        @if (count($variant['breakdown']) === 0)
                                                            — <span class="ss-muted">{{ __('In stock, with no place recorded.') }}</span>
                                                        @else
                                                            <ul class="list-unstyled mb-0 ms-3">
                                                                @foreach ($variant['breakdown'] as $line)
                                                                    <li>
                                                                        {{ $line['name'] }}:
                                                                        <span class="ss-num"
                                                                              data-ss-variant-quantity="{{ $variant['id'] }}-{{ $line['warehouse_id'] }}">{{ $line['quantity'] }}</span>

                                                                        @if ($line['is_default'])
                                                                            <span class="ss-stat__hint">{{ __('the default, which holds what is left over') }}</span>
                                                                        @endif

                                                                        @if (! $line['is_active'])
                                                                            <span class="ss-stat__hint">{{ __('out of service') }}</span>
                                                                        @endif

                                                                        @if ($line['quantity'] < 0)
                                                                            {{-- `INV-009`, per variant. See the file header. --}}
                                                                            <span class="ss-stat__hint">
                                                                                {{ __('You have placed more units elsewhere than this variant holds, so there is nothing left over to sell from here.') }}
                                                                            </span>
                                                                        @endif
                                                                    </li>
                                                                @endforeach
                                                            </ul>
                                                        @endif

                                                        @if (count($allocatable) > 0)
                                                            <form method="POST" action="{{ route('warehouses.allocate', $product->id) }}"
                                                                  class="d-flex gap-1 align-items-end ms-3 mt-1">
                                                                @csrf

                                                                {{-- THE DIMENSION, IN THE BODY AND NOT IN THE URL, so the
                                                                     seven warehouse routes stay seven. The handler hands it
                                                                     to the service, whose `totalFor()` looks it up under
                                                                     store + product + id together -- so a tampered value
                                                                     names nothing rather than another tenant's row. --}}
                                                                <input type="hidden" name="variant_id" value="{{ $variant['id'] }}">

                                                                <div>
                                                                    <label class="form-label ss-visually-hidden"
                                                                           for="allocate-warehouse-{{ $product->id }}-{{ $variant['id'] }}">{{ __('Warehouse') }}</label>
                                                                    <select class="form-select form-select-sm"
                                                                            id="allocate-warehouse-{{ $product->id }}-{{ $variant['id'] }}"
                                                                            name="warehouse_id">
                                                                        @foreach ($allocatable as $warehouse)
                                                                            <option value="{{ $warehouse['id'] }}">{{ $warehouse['name'] }}</option>
                                                                        @endforeach
                                                                    </select>
                                                                </div>

                                                                <div>
                                                                    <label class="form-label ss-visually-hidden"
                                                                           for="allocate-quantity-{{ $product->id }}-{{ $variant['id'] }}">{{ __('Units here') }}</label>
                                                                    {{-- `max` is THE VARIANT'S OWN STOCK, not the product's:
                                                                         the service refuses anything above it, and offering a
                                                                         wider box would invite a refusal. --}}
                                                                    <input class="form-control form-control-sm ss-num" type="number"
                                                                           id="allocate-quantity-{{ $product->id }}-{{ $variant['id'] }}"
                                                                           name="quantity" value="0" min="0"
                                                                           max="{{ $variant['stock'] }}" step="1">
                                                                </div>

                                                                <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Save') }}</button>
                                                            </form>
                                                        @endif

                                                        {{-- `INV-003`: the MOVE, beside the SET. `$warehouses` and not
                                                             `$allocatable`, because the default is a legitimate end of a
                                                             move -- see the partial's own note. --}}
                                                        @include('warehouses.partials.transfer-form', [
                                                            'transferWarehouses' => $warehouses,
                                                            'transferVariantId' => $variant['id'],
                                                            'transferMax' => $variant['stock'],
                                                            'transferKey' => $product->id . '-' . $variant['id'],
                                                        ])
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </td>

                                    <td>
                                        @if (count($allocatable) > 0 && ! $product->variant_product)
                                            <form method="POST" action="{{ route('warehouses.allocate', $product->id) }}"
                                                  class="d-flex gap-1 align-items-end">
                                                @csrf

                                                <div>
                                                    <label class="form-label ss-visually-hidden"
                                                           for="allocate-warehouse-{{ $product->id }}">{{ __('Warehouse') }}</label>
                                                    <select class="form-select form-select-sm"
                                                            id="allocate-warehouse-{{ $product->id }}"
                                                            name="warehouse_id">
                                                        @foreach ($allocatable as $warehouse)
                                                            <option value="{{ $warehouse['id'] }}">{{ $warehouse['name'] }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>

                                                <div>
                                                    <label class="form-label ss-visually-hidden"
                                                           for="allocate-quantity-{{ $product->id }}">{{ __('Units here') }}</label>
                                                    <input class="form-control form-control-sm ss-num" type="number"
                                                           id="allocate-quantity-{{ $product->id }}"
                                                           name="quantity" value="0" min="0"
                                                           max="{{ (int) $product->product_stock }}" step="1">
                                                </div>

                                                <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Save') }}</button>
                                            </form>

                                            @include('warehouses.partials.transfer-form', [
                                                'transferWarehouses' => $warehouses,
                                                'transferVariantId' => 0,
                                                'transferMax' => (int) $product->product_stock,
                                                'transferKey' => (string) $product->id,
                                            ])
                                        @elseif ($product->variant_product)
                                            {{-- `P04-P4-02` GAP (c): this used to read "Not on this screen",
                                                 which was true and was the gap. Each variant now carries its
                                                 own box in the column to the left, because the figure belongs
                                                 to the variant's stock and not to the product's. --}}
                                            <span class="ss-muted">{{ __('Set each variant beside its own figures.') }}</span>
                                        @else
                                            <span class="ss-muted">{{ __('Add a second warehouse first') }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="ss-stat__hint">
                    {{ __('A figure you type replaces what that warehouse held before, it does not add to it. The default warehouse always holds the rest, so the figures for one product always come to what you have in stock.') }}
                </p>

                {{-- `->links()` WITH NO VIEW NAME RENDERS LARAVEL'S TAILWIND PAGINATOR, AND THIS ADMIN HAS NO
                     TAILWIND. Measured 2026-12-01 on /warehouses/stock in dark mode: 1.21:1 and 3.07:1,
                     because Bootstrap shares `bg-white` and `border` with Tailwind so the paginator paints
                     a WHITE background in both themes while its text colour comes from the dark cascade.
                     `layouts.global-pagination` is the paginator five other admin screens already name.
                     `MerchantAdminPaginatorViewTest` is the census. --}}
                {{ $products->links('layouts.global-pagination') }}
            @else
                <x-ss.empty icon="package" :title="__('You have no products yet.')"
                            :body="__('Once you add products, this screen shows where their units sit.')" />
            @endif
        </x-ss.card>
    </div>
</div>
@endsection
