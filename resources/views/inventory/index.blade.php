{{--
    `INV-002` / `INV-009` — HOW MANY UNITS DO I REALLY HAVE?

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape: `layouts/app.blade.php` is the
    WorkDo layout and contains zero `$slot` references, so a view in that shape renders perfect
    chrome, HTTP 200 and an EMPTY content area. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it
    because the failure is otherwise invisible.

    THE FOUR FIGURES, AND WHY THEY ARE FOUR AND NOT THREE:

        Recorded   `products.product_stock` exactly as stored. The ONLY figure the sale gate reads.
                   It can be NEGATIVE and it is shown as it really is, because that is the merchant's
                   only signal that the shop oversold.
        Available  `max(0, recorded - held)` — `INV-009` «عدم اعتبار المخزون السالب متاحاً للبيع
                   الفوري», now less `INV-002`'s reservation ledger. With no holds that is
                   `max(0, recorded)` exactly as before, and the held figure is printed in the
                   same cell whenever it is not zero, because it is the whole explanation of
                   why available is lower than recorded.
        Reserved   units promised to orders that have not left. A FLOOR, never a guess: see below.
        On hand    recorded + reserved — the units physically still in the shop (الفعلية).

    NOTHING IS COMPUTED IN THIS VIEW. Every number comes out of `$rows[...]['figures']`, which is
    `App\Support\Commerce\InventoryQuantities`. A figure computed here would be a SECOND source of
    truth for a quantity a merchant reorders against, and once two numbers can disagree something
    has to reconcile them — the parallel inventory engine `ARCH-002` and `EX-002` forbid.

    NOTHING ON THIS SCREEN MOVES ANY COLUMN. It is a GET and the controller declares no other verb.

    RESERVED IS A FLOOR AND THE SCREEN SAYS SO WHEN IT IS. `orders.delivered_status` carries an order
    state, a payment state and an order type in one column (`ORD-003`), so values 7 and 8 cannot say
    whether an order's goods have left. Those orders are counted in `undetermined_orders` and left
    OUT of the reserved figure, and the row then prints the caveat. Printing a guess instead would be
    the thing `App\Support\Orders\OrderStateDimensions` exists to prevent.

    `ss-num` on every figure so it stays left-to-right on an Arabic page.

    THE TEST SEAMS are `data-ss-inventory-figure="<product>-<variant>-<name>"`. A page with several
    variants, a paginator and four figures per row has the same small integers all over it, and an
    assertion on a bare number is satisfied by any of them.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Stock levels') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Stock levels') }}</li>
@endsection

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('What you hold, what is already promised to orders, and what is actually left to sell. Nothing on this screen changes a stock figure.') }}
        </p>

        @if ($warehousesInstalled)
            <p class="ss-stat__hint">
                {{ __('This screen answers how many units you have. For where those units sit, see your warehouses.') }}
                <a class="ss-link" href="{{ route('warehouses.stock') }}">{{ __('Where your stock is') }}</a>
            </p>
        @endif

        {{-- INV-006. THE WAY IN TO THE BACKORDER POLICY, from the screen that answers the question
             a merchant is holding when they want it: this one says a product is out, and the policy
             screen says whether it may still be sold and when it comes back. The link is the whole
             reason that screen is not a service layer -- `J62`'s bundle engine shipped with no
             route and `BusinessTypeRegistry` with no caller, and no census here can ask about a
             screen nothing links to. `Manage Products` is what that screen itself requires, so the
             link is gated on nothing narrower; this screen already asks for the same name. --}}
        <p class="ss-stat__hint">
            {{ __('What happens when a product runs out is a choice you make once for the shop, and a date you can promise per product.') }}
            <a class="ss-link" href="{{ route('backorder-policy.index') }}">{{ __('Backorder policy') }}</a>
        </p>
        {{-- INV-002 — THE WAY IN TO RESERVED STOCK. Same reasoning as the line above: a ledger with
             no door is a set of rows a merchant cannot see or end, and this is the screen they are
             already on when they notice that what is free is less than what they have. --}}
        <p class="ss-stat__hint">
            {{ __('Units you have promised to somebody are reserved, so you can see what is really free to sell.') }}
            <a class="ss-link" href="{{ route('stock-hold.index') }}">{{ __('Reserved stock') }}</a>
        </p>
        {{-- INV-003 — THE WAY IN TO THE ARITHMETIC. Same reasoning as the two lines above, and the
             sharpest case of it: this screen says a figure is 7 and that one is where a merchant who
             knows it should be 9 goes to fix it. A door nothing links to is a feature nobody can
             reach -- `DeliveredScreenReachabilityTest` refuses one, and `J62`'s bundle engine
             shipped with no route at all. `Manage Products` is what that screen's READ requires and
             is what this screen already asks for, so the link is gated on nothing narrower; its own
             write forms are shown only to a principal entitled to write. --}}
        <p class="ss-stat__hint">
            {{ __('If the shelf and the record disagree, count the shelf or write off what is gone.') }}
            <a class="ss-link" href="{{ route('stocktake.index') }}">{{ __('Stocktake and adjustments') }}</a>
        </p>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Your products')">
            @if (count($products) > 0)
                <div class="table-responsive">
                    <table class="table ss-table">
                        <caption class="ss-visually-hidden">{{ __('Stock levels, product by product') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Product') }}</th>
                                <th scope="col">{{ __('On hand') }}</th>
                                <th scope="col">{{ __('Promised to orders') }}</th>
                                <th scope="col">{{ __('Available to sell') }}</th>
                                <th scope="col">{{ __('Recorded stock') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($products as $product)
                                @php
                                    $row = $rows[$product->id] ?? ['product' => null, 'variants' => []];
                                    $f = $row['product'];
                                @endphp
                                <tr>
                                    <th scope="row">
                                        {{ $product->name }}

                                        {{-- INV-006. THE PROMISED DATE SITS IN THE NAME CELL AND NOT
                                             IN A COLUMN OF ITS OWN, for a measured reason: the three
                                             arms below carry `colspan="4"`, so a fifth column would
                                             have to be counted in three places and a later arm would
                                             be the one that forgot. It is a fact about the product
                                             rather than a quantity anyway, and the quantities are
                                             what the columns are for.

                                             It is printed only where a promise exists -- which
                                             `BackorderPromises::promises()` answers only for a date
                                             that has not passed, so a stale promise simply stops
                                             appearing with no sweep and no migration. --}}
                                        @if (isset($promises[$product->id]))
                                            <span class="ss-stat__hint"
                                                  data-ss-backorder-promise="{{ $product->id }}">{{ __('Backorders allowed; available from :date', ['date' => $promises[$product->id]]) }}</span>
                                        @endif

                                        @if ($product->variant_product)
                                            <span class="ss-stat__hint">
                                                {{ __('Sold in variants, which hold their own stock. The figures on this line are the product\'s own.') }}
                                            </span>
                                        @endif

                                        {{-- INV-003 — THE WAY IN TO THE STOCK HISTORY, from the
                                             screen a merchant is already on when they ask why a
                                             figure is what it is. Same reasoning as the two links
                                             above: `J62`'s bundle engine shipped with no route and
                                             `BusinessTypeRegistry` with no caller, and no census
                                             here can ask about a screen nothing links to. It asks
                                             for no narrower permission than this screen already
                                             does -- `inventory.history` is the same handler class
                                             and the same `Manage Products` name. --}}
                                        <span class="ss-stat__hint">
                                            <a class="ss-link"
                                               data-ss-history-link="{{ $product->id }}"
                                               href="{{ route('inventory.history', $product->id) }}">{{ __('Why is this figure what it is?') }}</a>
                                        </span>
                                    </th>

                                    @if ($f === null)
                                        <td colspan="4"><span class="ss-muted">{{ __('No figures.') }}</span></td>
                                    @elseif (! $f['tracked'])
                                        {{-- `products.track_stock = 0` is the merchant saying DO NOT COUNT this
                                             product's units. Its availability is decided by `stock_status`, never
                                             by `product_stock`, and printing `0 available` for one would make in
                                             the display layer the mistake `BackorderPolicy::permitsOversell()`'s
                                             untracked clause exists to avoid in the engine. --}}
                                        <td colspan="4">
                                            <span class="ss-muted"
                                                  data-ss-inventory-figure="{{ $product->id }}-0-untracked">{{ __('You have chosen not to count this product\'s units, so there is no stock figure to show.') }}</span>
                                        </td>
                                    @else
                                        <td>
                                            <span class="ss-num"
                                                  data-ss-inventory-figure="{{ $product->id }}-0-on_hand">{{ $f['on_hand'] }}</span>
                                        </td>

                                        <td>
                                            <span class="ss-num"
                                                  data-ss-inventory-figure="{{ $product->id }}-0-reserved">{{ $f['reserved'] }}</span>

                                            @if ($f['undetermined_orders'] > 0)
                                                <span class="ss-stat__hint">
                                                    {{ __('At least this many. :count of your orders record a payment state or an order type in the column that would otherwise say whether the goods have left, so their units are not counted here.', ['count' => $f['undetermined_orders']]) }}
                                                </span>
                                            @endif
                                        </td>

                                        <td>
                                            <span class="ss-num"
                                                  data-ss-inventory-figure="{{ $product->id }}-0-available">{{ $f['available'] }}</span>

                                            @if ($f['held'] > 0)
                                                {{-- `INV-002`. PRINTED IN THE AVAILABLE CELL AND NOT AS A
                                                     FIFTH COLUMN, for the reason the name cell above gives:
                                                     three arms of this table carry `colspan="4"`. It also
                                                     belongs here on the merits -- this figure is the whole
                                                     explanation of why available is lower than recorded, which
                                                     is the one question a merchant asks at this cell. --}}
                                                <span class="ss-stat__hint"
                                                      data-ss-held-figure="{{ $product->id }}-0">{{ __(':count reserved for something, so not free to sell.', ['count' => $f['held']]) }}</span>
                                            @endif

                                            @if ($f['recorded'] < 0)
                                                {{-- `INV-009`. The recorded figure is shown as it really is in the
                                                     next column and the words here say it is not sellable.
                                                     Clamping the stored figure would hide the signal; calling a
                                                     negative figure available is what the decision forbids. --}}
                                                <span class="ss-stat__hint">
                                                    {{ __('Your recorded stock is below zero, so there is nothing available to sell until you receive more.') }}
                                                </span>
                                            @endif
                                        </td>

                                        <td>
                                            <span class="ss-num"
                                                  data-ss-inventory-figure="{{ $product->id }}-0-recorded">{{ $f['recorded'] }}</span>
                                        </td>
                                    @endif
                                </tr>

                                @foreach ($row['variants'] as $variant)
                                    @php $vf = $variant['figures']; @endphp
                                    <tr>
                                        <th scope="row" class="ps-4">
                                            <span class="ss-stat__hint">{{ $product->name }} —</span>
                                            {{ $variant['label'] }}
                                        </th>

                                        <td>
                                            <span class="ss-num"
                                                  data-ss-inventory-figure="{{ $product->id }}-{{ $variant['id'] }}-on_hand">{{ $vf['on_hand'] }}</span>
                                        </td>

                                        <td>
                                            <span class="ss-num"
                                                  data-ss-inventory-figure="{{ $product->id }}-{{ $variant['id'] }}-reserved">{{ $vf['reserved'] }}</span>

                                            @if ($vf['undetermined_orders'] > 0)
                                                <span class="ss-stat__hint">
                                                    {{ __('At least this many.') }}
                                                </span>
                                            @endif
                                        </td>

                                        <td>
                                            <span class="ss-num"
                                                  data-ss-inventory-figure="{{ $product->id }}-{{ $variant['id'] }}-available">{{ $vf['available'] }}</span>

                                            @if ($vf['held'] > 0)
                                                {{-- `INV-002`. PRINTED IN THE AVAILABLE CELL AND NOT AS A
                                                     FIFTH COLUMN, for the reason the name cell above gives:
                                                     three arms of this table carry `colspan="4"`. It also
                                                     belongs here on the merits -- this figure is the whole
                                                     explanation of why available is lower than recorded, which
                                                     is the one question a merchant asks at this cell. --}}
                                                <span class="ss-stat__hint"
                                                      data-ss-held-figure="{{ $product->id }}-{{ $variant['id'] }}">{{ __(':count reserved for something, so not free to sell.', ['count' => $vf['held']]) }}</span>
                                            @endif

                                            @if ($vf['recorded'] < 0)
                                                <span class="ss-stat__hint">
                                                    {{ __('Your recorded stock is below zero, so there is nothing available to sell until you receive more.') }}
                                                </span>
                                            @endif
                                        </td>

                                        <td>
                                            <span class="ss-num"
                                                  data-ss-inventory-figure="{{ $product->id }}-{{ $variant['id'] }}-recorded">{{ $vf['recorded'] }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="ss-stat__hint">
                    {{ __('Stock is taken from your recorded figure when an order is confirmed, not when a shopper adds something to their basket. So "on hand" is your recorded stock plus whatever is still waiting to go out.') }}
                </p>

                {{-- `->links()` WITH NO VIEW NAME RENDERS LARAVEL'S TAILWIND PAGINATOR, AND THIS ADMIN HAS NO
                     TAILWIND — measured at 1.21:1 in dark mode on the sibling screen, because Bootstrap
                     shares `bg-white` and `border` with Tailwind. `layouts.global-pagination` is the one
                     five other admin screens name; `MerchantAdminPaginatorViewTest` is the census. --}}
                {{ $products->links('layouts.global-pagination') }}
            @else
                <x-ss.empty icon="package" :title="__('You have no products yet.')"
                            :body="__('Once you add products, this screen shows how many units you really have.')" />
            @endif
        </x-ss.card>
    </div>
</div>
@endsection
