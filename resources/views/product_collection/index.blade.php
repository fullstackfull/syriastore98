{{-- PRD-006 — the merchant's list of product collections.

     A PLAIN SERVER-RENDERED TABLE AND NOT A DataTable, deliberately. The sibling catalogue lists
     (`product_brand`, `product_label`) use `<x-datatable>`, which fetches over ajax; a collection
     list is short — a shop has a handful of collections, not a catalogue of them — and a
     server-rendered table is the thing a Feature test can read. The design system's
     `.ss-table-wrap` is the wrapper and not Bootstrap's `.table-responsive`, which is `GAP-378`:
     both scroll a wide table and only one is a positioning context, so a visually hidden label
     inside the Bootstrap wrapper escaped the scroll container and pushed the document sideways by
     484px at 390px. `tests/Unit/Ui/ScrollWrapperIsAPositioningContextTest` asserts it.

     EVERY STRING GOES THROUGH `__()` and has a key in BOTH `resources/lang/en.json` and
     `resources/lang/ar.json`. `ProductCollectionLanguageKeyTest` asserts both files, in both
     directions, because a missing Arabic key renders the English source silently. --}}
@extends('layouts.app')

@section('page-title', __('Product Collections'))

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Product Collections') }}</li>
@endsection

@section('action-button')
    @permission('Create Product')
        <div class="text-end gap-1 d-flex all-button-box justify-content-md-end justify-content-center">
            {{-- A visible <span> is the accessible name and there is NO `aria-label`: a control
                 named by its own visible text must not also carry one, because the two drift
                 (WCAG 2.5.3). And no bare `title`: Bootstrap 5.1.3 moves it to
                 `data-bs-original-title` and blanks it on tooltip init, which left the sibling
                 lists' primary action named by a Tabler private-use glyph. --}}
            <a href="{{ route('product-collection.create') }}" class="ss-btn ss-btn--primary ss-btn--sm">
                <i class="ti ti-plus" aria-hidden="true"></i>
                <span>{{ __('Add Collection') }}</span>
            </a>
        </div>
    @endpermission
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-12">
            <x-ss.card :title="__('Product Collections')"
                :note="__('A manual collection is a list you arrange yourself. A smart collection is a rule your catalogue is matched against.')">
                @if ($collections->isEmpty())
                    <x-ss.empty icon="layout-grid" :title="__('No collections yet')"
                        :body="__('Group products into a collection, then place that collection on your storefront.')" />
                @else
                    <div class="ss-table-wrap">
                        <table class="table ss-table mb-0">
                            <caption class="visually-hidden">
                                {{ __('Your product collections, with how each one selects its products and where it appears') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Name') }}</th>
                                    <th scope="col">{{ __('Type') }}</th>
                                    <th scope="col">{{ __('Products') }}</th>
                                    <th scope="col">{{ __('Status') }}</th>
                                    <th scope="col">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($collections as $collection)
                                    <tr>
                                        {{-- `<th scope="row">` and not `<td>`: the name is this row's
                                             header, which is what lets a screen reader announce which
                                             collection a cell belongs to. --}}
                                        <th scope="row">
                                            {{ $collection->name }}
                                            @if ($collection->description)
                                                <span class="d-block ss-muted">{{ $collection->description }}</span>
                                            @endif
                                        </th>
                                        <td>{{ $kinds[$collection->kind] ?? $collection->kind }}</td>
                                        <td>
                                            @if ($collection->isSmart())
                                                {{-- A smart collection's membership is a QUERY, so a
                                                     stored count would be a number that is wrong as
                                                     soon as a product changes. Say what it is
                                                     instead of printing a figure nobody can trust. --}}
                                                <span class="ss-muted">{{ __('By rule') }}</span>
                                            @else
                                                <span class="ss-num">{{ $collection->products_count }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            <x-ss.status-badge :tone="$collection->status ? 'success' : 'neutral'"
                                                :label="$collection->status ? __('Active') : __('Inactive')" />
                                        </td>
                                        <td>
                                            <div class="ss-product-actions">
                                                @permission('Edit Products')
                                                    <a href="{{ route('product-collection.edit', $collection->id) }}"
                                                        class="ss-btn ss-btn--ghost ss-btn--sm">
                                                        <i class="ti ti-pencil" aria-hidden="true"></i>
                                                        <span>{{ __('Edit') }}</span>
                                                    </a>
                                                @endpermission
                                                @permission('Delete Products')
                                                    {{-- A DELETE through a real form, never a GET
                                                         link: four handlers on these catalogue
                                                         screens used to write a column from query
                                                         input on a GET, so an `<img src>` on any
                                                         page a signed-in merchant visited flipped a
                                                         row with no token and no click. --}}
                                                    <form method="POST"
                                                        action="{{ route('product-collection.destroy', $collection->id) }}"
                                                        class="d-inline">
                                                        @csrf
                                                        @method('DELETE')
                                                        {{-- THE SHARED CONFIRMATION, not a raw browser dialog. `ConfirmationDialogContractTest`
                                                             freezes the four `confirm()` calls that remain in the admin and refuses a new one:
                                                             the browser's own dialog cannot be translated beyond the message, cannot be read
                                                             in the merchant's direction, and paints its buttons in the host OS's language.
                                                             `.show_confirm` reads these data attributes and submits the closest form on
                                                             confirmation (`public/js/custom.js`), and `data-confirm-tone="danger"` selects the
                                                             button pairing measured at 8.83:1 in dark mode rather than the default 1.04:1. --}}
                                                        <button type="button"
                                                            class="ss-btn ss-btn--danger-quiet ss-btn--sm show_confirm"
                                                            data-confirm-tone="danger"
                                                            data-confirm="{{ __('Delete this collection?') }}"
                                                            data-text="{{ __('The products themselves are not deleted.') }}"
                                                            data-text-yes="{{ __('Delete') }}"
                                                            data-text-no="{{ __('Cancel') }}"
                                                            aria-label="{{ __('Delete :name', ['name' => $collection->name]) }}">
                                                            <i class="ti ti-trash" aria-hidden="true"></i>
                                                            <span>{{ __('Delete') }}</span>
                                                        </button>
                                                    </form>
                                                @endpermission
                                            </div>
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
@endsection
