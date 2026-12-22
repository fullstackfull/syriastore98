{{--
    `P04-P4-02` / `INV-001` — THE MERCHANT'S STOCK LOCATIONS. «مستودع افتراضي واحد مع إمكانية تعدد
    المستودعات.» / *one default warehouse, with multi-warehouse capability*.

    `P2.5-F-02`, THE PREMIUM MERCHANT PASS — THE PLACES ARE NOW A TILE GRID, NOT A TABLE.
    A warehouse is an object a merchant recognises by its name and its one-or-two facts, which is
    the catalogue-tile shape `product/list.blade.php` already settled: one card per place, the name
    a real link to its own edit screen, the default and in-use states as badges beside the name, and
    the code and order-of-use as a design-system definition list. The premium composition reuses the
    `.ssp-tiles` grid and `.ssp-tile` internals from `store-syria-premium-merchant.css` — no new CSS,
    and every value in that sheet is a design-system token — so the dark theme follows the token flip
    with nothing restated here. `WarehouseIndexCompositionTest` pins the composition and each of its
    assertions is proved to bite by `tests/Support/bin/mutate-p25-f02-premium-merchant.py`.

    NOTHING ABOUT THE DATA, THE FORMS OR THE AUTHORISATION MOVED. The add form, its hidden `is_active`
    field, the destroy form and its confirmation contract, and the not-installed notice are
    byte-for-byte what they were; only the list's chrome changed. The confirmation button keeps its
    own `data-confirm`/`data-text`/`data-text-yes`/`data-text-no`, because `public/js/custom.js`
    substitutes HARDCODED ENGLISH for any it does not find — `ConfirmationDialogContractTest` refuses
    a trigger without them.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references — it `@yield`s — so a view in the
    component shape renders perfect chrome, HTTP 200 and an EMPTY content area, measured in all four
    language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on that shape
    because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`, which the layout loads on every admin page; `@vite` appears in
    zero views and there is no build, so a utility class written here would simply not paint.

    BILINGUAL BY CONSTRUCTION: every string goes through `__()` and the direction comes from the
    layout's own `dir`. No hard-coded direction and no directional margin, so the page mirrors with
    the locale. `WarehouseScreensRenderBilinguallyTest` renders it both ways and
    `WarehouseStringsAreTranslatedTest` asserts every string here has an Arabic entry — a missing one
    is the quietest possible failure, because `__()` falls back to the ENGLISH key and the Arabic
    page renders perfectly, in the right direction, in the wrong language.

    THE DEFAULT WAREHOUSE'S OWN FIGURE IS NOT ON THIS SCREEN, and that is the design rather than an
    omission: it is the REMAINDER, `product_stock − Σ(named allocations)`, computed per product. It
    lives on the stock screen, which has a product to compute it for. This screen is the places.

    `ss-num` ON EVERY FIGURE so a number stays left-to-right on an Arabic page.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Warehouses') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Warehouses') }}</li>
@endsection

@push('css')
    @include('layouts.includes.store-syria-premium')
@endpush

@section('content')
<div class="ss-scope">
    <div class="row mb-4">
        <div class="col-12">
            <p class="ss-muted">
                {{ __('A warehouse is a place your stock sits. One of them is the default, which holds whatever you have not placed somewhere else.') }}
            </p>

            @if (! $installed)
                {{--
                    THE DIMENSION IS NOT INSTALLED HERE, AND THE SCREEN SAYS SO.

                    The migration is development-and-test only until an owner runs it, so
                    `WarehouseInventory::available()` is false in production and every service entry
                    point answers its empty value. An empty list with no explanation would be a
                    confident lie about a store that has no warehouses; a redirect would be a menu item
                    that goes nowhere for no stated reason.
                --}}
                <div class="ss-scope ss-alert ss-alert--warning" role="status">
                    <div class="ss-alert__content">
                        {{ __('Warehouses are not available on this installation yet. Ask your administrator to enable them.') }}
                    </div>
                </div>
            @endif
        </div>
    </div>

    @if (count($warehouses) === 0)
        <x-ss.empty icon="building-warehouse"
                    :title="__('No warehouses yet')"
                    :body="__('The first one you add becomes your default, and it holds whatever you have not placed somewhere else.')" />
    @else
        {{-- ONE CARD PER PLACE, WRITTEN ONCE. The grid's column count comes from the available
             width (`.ssp-tiles`), so a tile cannot disagree with its neighbours the way four fixed
             Bootstrap column steps could. --}}
        <div class="ssp-tiles">
            @foreach ($warehouses as $warehouse)
                <article class="ss-card ssp-tile">
                    <div class="ss-card__header">
                        <div class="ssp-tile__ident">
                            {{-- THE FRAME IS ALWAYS PRESENT, so every tile's name starts at the same
                                 inline offset — the ragged-grid defect the catalogue tile records.
                                 Decorative: the warehouse's name is the next thing read and is the
                                 card's heading, so the glyph is hidden from assistive technology. --}}
                            <span class="ssp-media ssp-media--empty" aria-hidden="true">
                                <i class="ti ti-building-warehouse"></i>
                            </span>

                            <div class="ssp-tile__text">
                                {{-- THE NAME IS THE CLICK TARGET, a real anchor to the same edit
                                     screen the visible Edit button points at — the door and its gate
                                     are unchanged. `<bdi>` isolates a Latin name inside an Arabic
                                     paragraph. --}}
                                <h2 class="ss-card__title h6 mb-0 ssp-tile__name">
                                    <a class="ssp-tile__link" href="{{ route('warehouses.edit', $warehouse['id']) }}">
                                        <bdi>{{ $warehouse['name'] }}</bdi>
                                    </a>
                                </h2>

                                <div class="ssp-tile__meta">
                                    @if ($warehouse['is_default'])
                                        <x-ss.status-badge tone="brand" :label="__('Default')" />
                                    @endif

                                    <x-ss.status-badge
                                        :tone="$warehouse['is_active'] ? 'success' : 'neutral'"
                                        :label="$warehouse['is_active'] ? __('In use') : __('Out of service')" />

                                    @if ($warehouse['address'])
                                        <x-ss.chip :interactive="false" :label="$warehouse['address']" />
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="ss-card__body">
                        {{-- THE FACTS ARE A DEFINITION LIST, KEY BEFORE VALUE — the design system's
                             own grammar, so a merchant reads what a figure is before the figure. --}}
                        <dl class="ss-deflist">
                            <dt class="ss-deflist__key">{{ __('Code') }}</dt>
                            <dd class="ss-deflist__val">{{ $warehouse['code'] ?? __('Not set') }}</dd>

                            <dt class="ss-deflist__key">{{ __('Order of use') }}</dt>
                            <dd class="ss-deflist__val"><span class="ss-num">{{ $warehouse['priority'] }}</span></dd>
                        </dl>
                    </div>

                    <div class="ss-card__footer">
                        <span class="d-flex gap-1">
                            <a href="{{ route('warehouses.edit', $warehouse['id']) }}"
                               class="ss-btn ss-btn--secondary ss-btn--sm">
                                <i class="ti ti-edit" aria-hidden="true"></i>
                                <span>{{ __('Edit') }}</span>
                            </a>

                            <form method="POST" action="{{ route('warehouses.destroy', $warehouse['id']) }}"
                                  class="d-inline">
                                @csrf
                                @method('DELETE')
                                {{--
                                    `show_confirm` WITH ITS OWN `data-confirm`.
                                    `public/js/custom.js` binds one delegated handler to that class
                                    and substitutes HARDCODED ENGLISH — "Are you sure?", "Yes", "No" —
                                    for any attribute it does not find, which is how four screens asked
                                    an Arabic merchant in English. `ConfirmationDialogContractTest`
                                    refuses a trigger without the attribute.
                                --}}
                                <button type="button"
                                        class="ss-btn ss-btn--danger-quiet ss-btn--sm show_confirm"
                                        data-confirm="{{ __('Remove this warehouse?') }}"
                                        data-text="{{ __('Any units recorded here go back to the default warehouse. Your stock figures do not change.') }}"
                                        data-text-yes="{{ __('Yes') }}"
                                        data-text-no="{{ __('No') }}"
                                        aria-label="{{ __('Remove warehouse :name', ['name' => $warehouse['name']]) }}">
                                    <i class="ti ti-trash" aria-hidden="true"></i>
                                    <span>{{ __('Remove') }}</span>
                                </button>
                            </form>
                        </span>
                    </div>
                </article>
            @endforeach
        </div>

        <p class="ss-stat__hint">
            {{ __('Order of use decides which warehouse is picked first when an order is fulfilled. A lower number is preferred.') }}
        </p>
    @endif

    <div class="row mt-4">
        <div class="col-12">
            <x-ss.card :title="__('Add a warehouse')">
                <form method="POST" action="{{ route('warehouses.store') }}">
                    @csrf

                    <div class="row g-2">
                        <div class="col-md-4 mb-3">
                            {{-- The design system's required marker, `aria-hidden` because what announces
                                 the constraint to assistive technology is the control's own `required`
                                 attribute (`RequiredFieldMarkerTest`). --}}
                            <label class="form-label" for="warehouse-name">{{ __('Name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="text" id="warehouse-name" name="name"
                                   maxlength="255" placeholder="{{ __('e.g. Damascus depot') }}" required
                                   aria-describedby="name-help">
                            <x-ss.field-help for="name" context="warehouse" />
                        </div>

                        <div class="col-md-2 mb-3">
                            <label class="form-label" for="warehouse-code">{{ __('Code') }}</label>
                            <input class="form-control" type="text" id="warehouse-code" name="code" maxlength="64"
                                   aria-describedby="code-help">
                            <x-ss.field-help for="code" context="warehouse" />
                        </div>

                        <div class="col-md-4 mb-3">
                            <label class="form-label" for="warehouse-address">{{ __('Address') }}</label>
                            <input class="form-control" type="text" id="warehouse-address" name="address" maxlength="255">
                        </div>

                        <div class="col-md-2 mb-3">
                            <label class="form-label" for="warehouse-priority">{{ __('Order of use') }}</label>
                            <input class="form-control ss-num" type="number" id="warehouse-priority"
                                   name="priority" value="0" min="0" max="9999" step="1">
                        </div>
                    </div>

                    {{--
                        THE HIDDEN FIELD IS NOT DECORATION. An unchecked checkbox posts NOTHING, so
                        without it the handler could never tell "the merchant cleared this box" from
                        "this form does not have the field" — and `WarehouseController::store()` reads
                        the key's value rather than its presence. The hidden input always posts, so the
                        two readings cannot diverge.
                    --}}
                    <div class="form-check mb-2">
                        <input type="hidden" name="is_active" value="0">
                        <input class="form-check-input" type="checkbox" value="1" id="warehouse-active"
                               name="is_active" checked>
                        <label class="form-check-label" for="warehouse-active">{{ __('In use') }}</label>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" value="1" id="warehouse-default"
                               name="is_default">
                        <label class="form-check-label" for="warehouse-default">{{ __('Make this the default warehouse') }}</label>
                    </div>

                    <p class="ss-stat__hint">
                        {{ __('Your first warehouse is the default whether you tick this or not: the default is where every unit you have not placed elsewhere is counted, so your store always needs exactly one.') }}
                    </p>

                    <button type="submit" class="ss-btn ss-btn--primary">{{ __('Add warehouse') }}</button>
                </form>
            </x-ss.card>
        </div>
    </div>

    <div class="row mt-2">
        <div class="col-12">
            <p>
                <a class="ss-link" href="{{ route('warehouses.stock') }}">{{ __('See where your stock is') }}</a>
            </p>
        </div>
    </div>
</div>
@endsection
