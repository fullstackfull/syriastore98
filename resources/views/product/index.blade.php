@extends('layouts.app')

@section('page-title')
    {{ __('Product') }}
@endsection
@php
    $logo = asset(Storage::url('uploads/profile/'));
    $admin = getAdminAllSetting();
@endphp
@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Product') }}</li>
@endsection

@section('action-button')
    {{-- PRD-002. THE ENTRY POINT TO THE TEMPLATE SCREEN, and it is deliberately OUTSIDE the
         `Create Product` block below rather than inside it. That block gates the whole toolbar on
         the permission to create a product, and `Manage Products` is what the template screen
         itself requires -- a merchant who may read the catalogue but not add to it may still read
         their templates, and burying the link inside the other permission would have made the
         screen unreachable for exactly the principal whose permission it checks.

         A SEPARATE `div` AND NOT A SIBLING ANCHOR, because the block below is one flex row and an
         anchor outside it would wrap badly on a narrow screen. Both rows are right-aligned.

         The link matters as much as the handler: `J62`'s bundle engine shipped with no route at all
         and `BusinessTypeRegistry` with no caller, and no census here can ask about a screen that
         nothing links to -- `DeliveredScreenReachabilityTest` finds routes that name only each
         other. `ProductTemplateScreenTest` asserts this anchor by rendering this view. --}}
    @permission('Manage Products')
    <div class="text-end gap-1 d-flex all-button-box justify-content-md-end justify-content-center mb-2">
        <a href="{{ route('product-template.index') }}" class="btn btn-sm btn-primary"
            data-bs-toggle="tooltip" title="{{ __('Product templates') }}"
            aria-label="{{ __('Product templates') }}">
            <i class="ti ti-layout-grid-add" aria-hidden="true"></i>
        </a>
    </div>
    @endpermission

    @permission('Create Product')
    <div class="text-end gap-1 d-flex all-button-box justify-content-md-end justify-content-center">
        @if (module_is_active('ImportExport'))
            @permission('product import')
                @include('import-export::import.button', ['module' => 'product'])
            @endpermission
            @permission('product export')
                @include('import-export::export.button', ['module' => 'product'])
            @endpermission
        @endif

        @if (module_is_active('HubSpot'))
            @permission('hubspot manage')
                @include('hub-spot::product.button', ['module' => 'product'])
            @endpermission
        @endif


        <a href="{{ route('product.list') }}" data-bs-toggle="tooltip" data-bs-original-title="{{ __('Grid View') }}" class="btn btn-sm btn-primary btn-icon " aria-label="{{ __('Grid View') }}">
            <i class="ti ti-layout-grid"></i>
        </a>

        <a href="{{ route('product.create') }}" class="btn btn-sm btn-primary" data-title="{{ __('Create New Product') }}"
            data-bs-toggle="tooltip" title="{{ __('Add New Product') }}" aria-label="{{ __('Create New Product') }}">
            <i class="ti ti-plus"></i>
        </a>
    </div>
    @endpermission
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-12">
            {{-- P2-03-2. ABOVE the table, because it changes what the table shows: a control
                 that alters a list belongs where the eye arrives before the rows, not below
                 them. It is a plain GET form — see the partial for why that needs no script. --}}
            @include('product.partials.filters')

            <x-datatable :dataTable="$dataTable" />

            {{-- P2-03-6: ONE panel for the whole list, filled per row — the same arrangement
                 the orders list uses, so the focus-return bookkeeping has one id to key on. --}}
            <x-ss.panel id="ss-product-preview-panel"
                        :title="__('Product preview')"
                        :loading-text="__('Loading product…')"
                        :error-text="__('This product could not be loaded.')" />
        </div>
    </div>
@endsection
@push('custom-script')
<script>
    $(document).ready(function() {
        var successMsg = localStorage.getItem('success_msg');
        if (successMsg) {
            show_toastr('Success', successMsg, 'success');
            localStorage.removeItem('success_msg');
        }
    });
</script>
@endpush
