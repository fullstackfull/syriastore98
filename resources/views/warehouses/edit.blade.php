{{--
    `P04-P4-02` / `INV-001` — EDIT ONE OF THIS STORE'S WAREHOUSES.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape — `layouts/app.blade.php` `@yield`s
    and holds zero `$slot` references, so the component shape renders perfect chrome, HTTP 200 and an
    empty content area. See `warehouses/index.blade.php`'s header for the whole set of rules this
    screen follows (not Tailwind, bilingual by construction, `ss-num` on every figure).

    `$warehouse` ARRIVES ALREADY PROVEN TO BE THIS STORE'S. `WarehouseController::edit()` resolves it
    through `WarehouseInventory::ownsWarehouse()` and answers "not found" otherwise, so nothing here
    re-asks the question — and nothing here may, because this view has no store to ask about.

    THERE IS NO WAY TO CLEAR THE DEFAULT FLAG, AND THAT IS DELIBERATE. The default warehouse holds
    the derived remainder (`product_stock − Σ(named allocations)`), so a store with allocations and
    no default would have nowhere for it to live and the breakdown would stop summing to the
    authoritative total. A merchant who wants a different default sets it on the OTHER warehouse,
    which demotes this one inside the service's own transaction. So the checkbox below is only ever
    offered when this warehouse is NOT already the default.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Edit warehouse') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('warehouses.index') }}">{{ __('Warehouses') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ $warehouse['name'] }}</li>
@endsection

@section('content')
<div class="row">
    <div class="col-xl-8 col-12">
        <x-ss.card :title="$warehouse['name']">
            <form method="POST" action="{{ route('warehouses.update', $warehouse['id']) }}">
                @csrf
                @method('PUT')

                <div class="mb-3">
                    {{-- The design system's required marker; `aria-hidden` because the control's own
                         `required` attribute is what announces the constraint. --}}
                    <label class="form-label" for="warehouse-name">{{ __('Name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                    <input class="form-control" type="text" id="warehouse-name" name="name"
                           maxlength="255" value="{{ $warehouse['name'] }}" required
                           aria-describedby="name-help">
                    <x-ss.field-help for="name" context="warehouse" />
                </div>

                <div class="mb-3">
                    <label class="form-label" for="warehouse-code">{{ __('Code') }}</label>
                    <input class="form-control" type="text" id="warehouse-code" name="code"
                           maxlength="64" value="{{ $warehouse['code'] }}"
                           aria-describedby="code-help">
                    <x-ss.field-help for="code" context="warehouse" />
                </div>

                <div class="mb-3">
                    <label class="form-label" for="warehouse-address">{{ __('Address') }}</label>
                    <input class="form-control" type="text" id="warehouse-address" name="address"
                           maxlength="255" value="{{ $warehouse['address'] }}">
                </div>

                <div class="mb-3">
                    <label class="form-label" for="warehouse-priority">{{ __('Order of use') }}</label>
                    <input class="form-control ss-num" type="number" id="warehouse-priority" name="priority"
                           value="{{ $warehouse['priority'] }}" min="0" max="9999" step="1"
                           aria-describedby="warehouse-priority-help">
                    <x-ss.field-help for="warehouse-priority">
                        {{ __('Order of use decides which warehouse is picked first when an order is fulfilled. A lower number is preferred.') }}
                    </x-ss.field-help>
                </div>

                {{-- The hidden field is what makes an unticked box mean "out of service": an
                     unchecked checkbox posts nothing at all. See the same pair on the create form. --}}
                <div class="form-check mb-2">
                    <input type="hidden" name="is_active" value="0">
                    <input class="form-check-input" type="checkbox" value="1" id="warehouse-active"
                           name="is_active" @checked($warehouse['is_active'])>
                    <label class="form-check-label" for="warehouse-active">{{ __('In use') }}</label>
                </div>

                <p class="ss-stat__hint">
                    {{ __('A warehouse that is out of service keeps everything recorded at it and is skipped when an order is fulfilled.') }}
                </p>

                @if ($warehouse['is_default'])
                    <p class="mb-3">
                        <x-ss.status-badge tone="brand" :label="__('Default')" />
                        <span class="ss-stat__hint">
                            {{ __('This is your default warehouse. It holds every unit you have not placed somewhere else. To move the default, set it on another warehouse.') }}
                        </span>
                    </p>
                @else
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" value="1" id="warehouse-default"
                               name="is_default">
                        <label class="form-check-label" for="warehouse-default">{{ __('Make this the default warehouse') }}</label>
                    </div>
                @endif

                <div class="d-flex gap-2">
                    <button type="submit" class="ss-btn ss-btn--primary">{{ __('Save') }}</button>
                    <a class="ss-btn ss-btn--secondary" href="{{ route('warehouses.index') }}">{{ __('Cancel') }}</a>
                </div>
            </form>
        </x-ss.card>
    </div>
</div>
@endsection
