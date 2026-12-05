{{-- PRD-005 — the products a merchant says go WITH this one («منتجات مكملة»).

     WHAT THIS SCREEN REPLACES — and the honest answer is "nothing, for the merchant". The only
     "goes together" surface in the product is `packages/workdo/FrequentlyProduct`'s strip, whose
     members are `inRandomOrder()` over the same category and re-rolled on every page view. The
     merchant's only control there is a COUNT. So the shop front asserted a relationship between
     products that nothing recorded. Here the merchant states it, and the storefront prints what
     they stated.

     NO PRICE AND NO QUANTITY ANYWHERE ON THIS SCREEN, DELIBERATELY. A complementary product is a
     suggestion the shopper buys as an ordinary line at its ordinary price. Bundle pricing is
     `PRICE-003` and what a *flexible* bundle is are both owner decisions on this requirement's own
     matrix row; an input here would commit the schema ahead of them.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain
     zero `$slot` references, so the slot shape renders empty chrome at HTTP 200
     (`tests/Unit/Ui/SlotLayoutViewsRenderTest`). --}}
@extends('layouts.app')

@section('page-title', __('Complementary Products'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('product.index') }}">{{ __('Product') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ $product->name }}</li>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-7">
            <x-ss.card :title="__('Complementary products')"
                :note="__('The products you tell shoppers go with this one. They appear on its page in this order.')">
                @if ($chosen === [])
                    <x-ss.empty icon="puzzle" :title="__('No complementary products yet')"
                        :body="__('Add one so a shopper looking at this product is offered what goes with it.')" />
                @else
                    <form method="POST" action="{{ route('product-complement.reorder', $product->id) }}">
                        @csrf
                        <div class="ss-table-wrap">
                            <table class="table ss-table mb-0">
                                <caption class="visually-hidden">
                                    {{ __('The products suggested alongside this one, the order they appear in, and whether each is on sale') }}
                                </caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Product') }}</th>
                                        <th scope="col">{{ __('Status') }}</th>
                                        <th scope="col">{{ __('Order') }}</th>
                                        <th scope="col">{{ __('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($chosen as $row)
                                        <tr>
                                            <th scope="row">
                                                {{-- A ROW WHOSE TARGET DOES NOT RESOLVE IS SHOWN, NOT HIDDEN.
                                                     `ProductComplements::chosenFor()` LEFT JOINs with the store
                                                     predicate on the join, so a deleted product -- or a historical
                                                     row naming another tenant's -- arrives here with a null name.
                                                     Hiding it would leave a row only this screen can clear with no
                                                     way to clear it. The name is never guessed. --}}
                                                @if ($row['name'] === null)
                                                    <span class="ss-muted">{{ __('This product is no longer available') }}</span>
                                                @else
                                                    {{ $row['name'] }}
                                                @endif
                                            </th>
                                            <td>
                                                {{-- STATUS IS NOT DECORATION HERE: an unpublished product is
                                                     stored but NOT shown to a shopper, so a merchant who cannot
                                                     see this would think the suggestion was broken. --}}
                                                @if ($row['status'] === 1)
                                                    <span class="ss-badge ss-badge--success">{{ __('Shown') }}</span>
                                                @else
                                                    <span class="ss-badge ss-badge--info">{{ __('Not shown to shoppers') }}</span>
                                                @endif
                                            </td>
                                            <td>
                                                <label class="ss-visually-hidden" for="position-{{ $row['product_id'] }}">
                                                    {{ __('Position of :name', ['name' => $row['name'] ?? __('this product')]) }}
                                                </label>
                                                <input type="number" class="ss-input"
                                                    id="position-{{ $row['product_id'] }}"
                                                    name="positions[{{ $row['product_id'] }}]"
                                                    value="{{ $row['position'] }}" min="0" max="65535">
                                            </td>
                                            <td>
                                                @permission('Edit Products')
                                                    {{-- DELETE, never GET: a GET that writes is flipped by an
                                                         `<img src>` on any page a signed-in merchant visits. --}}
                                                    <button type="submit" form="remove-{{ $row['product_id'] }}"
                                                        class="ss-btn ss-btn--danger-quiet ss-btn--sm show_confirm"
                                                        data-confirm-tone="danger"
                                                        data-confirm="{{ __('Remove this complementary product?') }}"
                                                        data-text="{{ __('The product itself is not changed. Only the suggestion is removed.') }}"
                                                        data-text-yes="{{ __('Remove') }}"
                                                        data-text-no="{{ __('Cancel') }}"
                                                        aria-label="{{ __('Remove :name', ['name' => $row['name'] ?? __('this product')]) }}">
                                                        <i class="ti ti-trash" aria-hidden="true"></i>
                                                        <span>{{ __('Remove') }}</span>
                                                    </button>
                                                @endpermission
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        @permission('Edit Products')
                            <div class="ss-actionbar mt-3">
                                <button type="submit" class="ss-btn ss-btn--primary">
                                    <i class="ti ti-arrows-sort" aria-hidden="true"></i>
                                    <span>{{ __('Save order') }}</span>
                                </button>
                            </div>
                        @endpermission
                    </form>

                    {{-- THE REMOVE FORMS SIT OUTSIDE THE REORDER FORM AND ARE REFERENCED BY `form=`.
                         A form cannot be nested inside another form -- the parser closes the outer one
                         at the inner `<form>` and every control after that point leaves the reorder
                         submission. `form="…"` is how a button in one form submits another, and it is
                         what keeps both actions on one screen. --}}
                    @permission('Edit Products')
                        @foreach ($chosen as $row)
                            <form id="remove-{{ $row['product_id'] }}" class="d-none"
                                method="POST"
                                action="{{ route('product-complement.destroy', [$product->id, $row['product_id']]) }}">
                                @csrf
                                @method('DELETE')
                            </form>
                        @endforeach
                    @endpermission
                @endif
            </x-ss.card>
        </div>

        <div class="col-xl-5">
            @permission('Edit Products')
                <x-ss.card :title="__('Add a complementary product')">
                    @if ($candidates === [])
                        <x-ss.empty icon="package" :title="__('Nothing left to add')"
                            :body="__('Every other product in your store is already suggested here, or this is your only product.')" />
                    @else
                        <form method="POST" action="{{ route('product-complement.store', $product->id) }}">
                            @csrf

                            <div class="ss-field">
                                <label class="ss-label" for="complement_product_id">{{ __('Product') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                {{-- THE OPTIONS ARE THIS STORE'S OWN PRODUCTS, from
                                     `ProductComplements::candidatesFor()`, which names `store_id`
                                     and excludes this product and anything already chosen. The
                                     handler does NOT trust that: it re-asks whether the posted id
                                     names a row of this store, because a `<select>` is a
                                     suggestion to the browser and not a constraint on the post. --}}
                                <select name="complement_product_id" id="complement_product_id" class="ss-select"
                                    aria-describedby="complement_product_id-help" required>
                                    @foreach ($candidates as $id => $name)
                                        <option value="{{ $id }}">{{ $name }}</option>
                                    @endforeach
                                </select>
                                <x-ss.field-help for="complement_product_id">
                                    {{ __('Up to :count complementary products, shown on this product\'s page in the order above.', ['count' => $maximum]) }}
                                </x-ss.field-help>
                            </div>

                            <div class="ss-actionbar mt-3">
                                <button type="submit" class="ss-btn ss-btn--primary">
                                    <i class="ti ti-plus" aria-hidden="true"></i>
                                    <span>{{ __('Add') }}</span>
                                </button>
                            </div>
                        </form>
                    @endif
                </x-ss.card>
            @endpermission
        </div>
    </div>
@endsection
