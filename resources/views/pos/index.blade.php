@extends('layouts.app')
@php $currency_icon = \App\Models\Utility::GetValueByName('CURRENCY', getCurrentStore()); @endphp

@section('page-title', __('POS'))
@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('POS') }}</li>
@endsection
@push('css')
<style>
    .pos-product-text{
        display: -webkit-box;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 1;
        overflow: hidden;
    }
</style>
@endpush
@section('content')
    {{--
        POS till — Phase 2.5 P2.5-F-02 composition slice.

        WHY THE HOST `card` VEHICLE STAYS HERE, against the usual rule that a
        merchant surface moves onto `.ss-card`. Three measured POS layout rules
        require the host class names, so converting the two panel shells would
        silently drop geometry rather than restyle it:

          * `public/assets/css/style.css` `.product-tab-wrp .card` — the panel
            box-shadow;
          * the same file's `.product-tab-wrp .sop-card.billing-table.card:not(.table-card) .table tr td:first-child`
            — the cart table's first-column padding, which needs BOTH
            `.sop-card.billing-table` and `.card` on one element;
          * its `@media (max-width: 991px)` rule for
            `.product-tab-wrp .sop-card.billing-table .card-body` — the mobile
            padding, which needs `.card-body`.

        That agrees with the two censuses that already exempt this file by name
        (`EveryTableIsOnATableVehicleTest`, `MerchantResidualTablesUseDesignSystemTest`).
        So this slice composes the parts that are NOT load-bearing for host
        geometry — the tax chip, the discount field, the money figures, the two
        actions — and repairs the measured defects.

        MEASURED BEFORES, each re-resolved across the real admin load order
        (style[-dark|-rtl].css -> custom.css|rtl-custom.css -> store-syria-a11y.css
        -> store-syria-ds.css) with the WINNING declaration named. Reading a
        candidate off the declaration that merely mentions the class is not a
        before; it was wrong three times on this branch before this view, and
        here it was wrong in the direction that understates.

        1. THE QUANTITY STEPPER. The `-` and `+` carried `bg-primary`, whose
           `background-color: var(--theme-color)` never painted anything: the
           winner is `.product-tab-wrp .carttable .quantity.buttons_added .minus`
           in `style.css` at specificity (0,5,0), which sets
           `background-color: var(--third-color)` — the merchant's brand at 15%
           alpha — and beats both `custom.css`'s `.carttable .quantity.buttons_added .minus`
           (0,4,0) `#ffffff` and `.bg-primary` (0,1,0). The only `color`
           declaration that matches any `.minus`/`.plus` in the whole loaded set
           is `.bg-primary`'s `var(--bs-white)`. So the glyph was WHITE on a 15%
           brand tint. Measured over `--bs-card-bg` in each scheme, across the
           ten shipped `--third-color` presets read from `style.css`:
             light (#ffffff):  10 of 10 below 4.5:1, range 1.12:1 – 1.28:1
             dark  (#292A33):  10 of 10 pass, range 10.72:1 – 13.31:1
           i.e. in light mode the till's increment controls were invisible on
           every preset. Repaired in `public/css/store-syria-ds.css` rather than
           here, because the row markup has a SECOND builder (see residual R1):
           a rule at (0,6,0) keyed on `.carttable.ss-pos-cart`, so it reaches
           rows appended by AJAX too. After: `--ss-fg` on `--ss-surface` =
           16.88:1 light, 11.81:1 dark; border `--ss-border-strong` 3.38:1 light
           and 3.68:1 dark, against the host's `#efefef` hairline at 1.15:1 on
           white (a WCAG 1.4.11 non-text failure in light, invisible in dark).

        2. THE TAX CHIP. `badge badge-primary` resolves to `custom.css`'s
           `.badge-primary { color:#10B77F; background-color:#E9FFDF }` —
           hard-coded, byte-identical in `custom.css` and `rtl-custom.css`, and
           not restated in either dark sheet, so the same pale green on pale
           green in both schemes: 2.45:1, failing 4.5:1 and 3:1 alike. Now
           `<x-ss.status-badge tone="brand">`: 5.89:1 light, 7.18:1 dark.

        3. THREE BARE ENGLISH STRINGS, untranslatable in an Arabic store:
           `<th> Image</th>`, `<th>Action</th>` and `<span>Discount in our
           product</span>`. The third was also the discount field's only visible
           text while being a `<span>` — so the `required` discount input had NO
           accessible name at all. It is now a real `<label for="discount">`.

        4. HEADING ORDER. `layouts/app.blade.php` emits the page `<h1>` from
           `@section('page-title')`, so the two `<h3>` section titles skipped a
           level and the six `<h6>` money figures skipped three. The titles are
           `<h2>`; the money figures are not headings at all now — they are
           `.ss-deflist__key`/`__val` pairs, which is what they always were.

        5. THE TWO SEARCH FIELDS were named only by `placeholder`, which is not
           an accessible name once a value is typed. Each now has a
           visually-hidden `<label for>`; the ids the script block binds to
           (`#searchproduct`, `#searchproductsku`) are unchanged.

        6. A NULL PRODUCT WAS A 500 ON THE TILL. `Product::find($details['id'])`
           can answer null for a product deleted while it sat in the session
           cart, and `$product->product_type` was dereferenced on the next line.

        7. THE SUB TOTAL COUNTED LINES THE GUARD REJECTED. `$total` accumulated
           BEFORE `@if (getCurrentStore() == $product->store_id)`, so a line the
           store check refused still moved the displayed Sub Total and Total.
           The guard is now an `@continue` ahead of the accumulation. (The
           session key is per-store, so no live cross-tenant path is claimed —
           only that the check sat after the use, which is fail-open ordering.)

        8. THE EMPTY STATE ASKED THE WRONG QUESTION. "No Data Found.!" was shown
           when the SESSION was empty, so a cart whose every line the store
           guard rejected rendered an empty table with no empty state. It now
           counts the rows actually drawn.

        9. NINE DEAD CLASSES, each measured as having zero declarations across
           every stylesheet the admin layout loads — not just `style.css`, which
           is a narrower question and answers differently — and each confirmed
           absent from this view's own 608-line script block and from
           `public/js/`: `button-list`, `text-left`, `rounded-right`, `pr-4`,
           `b-bottom`, `catgory-pad`, `rounded-circle-sale`, `hover-shadow-lg`,
           `cart-summary-table`. FOUR MORE are dead in CSS and were KEPT because
           the script block binds to them — `no-found`, `totalamount`,
           `discount_price`, `btn-empty` — which is why "no declarations" is not
           on its own a licence to delete. `pos-product-text` is likewise kept:
           it is declared in this view's own `@push('css')` block and applied by
           `CategoryController`'s PHP-built category buttons.

       10. THE TWO ACTION BUTTONS ARE A COMPOSITION MOVE, NOT A CONTRAST FIX, and
           saying otherwise would have been the fourth false "before" this
           method has caught on this branch. `btn btn-danger` and
           `btn btn-primary` are BOTH already repaired by the project:
           `store-syria-ds.css` carries
           `:root:not([data-ss-theme="dark"]) .btn-danger { color: var(--ss-danger-fg) !important }`
           plus a dark counterpart, and `custom.css` applies `--ss-on-brand` to
           `.btn-primary`. So no contrast defect is claimed for either. They move
           to `.ss-btn--danger-quiet` and `.ss-btn--primary` for the DS vehicle
           and for action hierarchy — a destructive secondary should not shout as
           loudly as PAY — and the afters are measured so the move is provably
           not a regression: Empty Cart 6.54:1 light / 7.48:1 dark (hover 8.09:1
           / 9.06:1), PAY 6.42:1 light / 7.92:1 dark.

       11. ZERO NEW TRANSLATION KEYS. All six strings this slice needs — Image,
           Action, Customer, Discount, Decrease quantity, Increase quantity —
           already exist in BOTH `resources/lang/en.json` and `ar.json`, so
           neither catalogue is touched.

       ONE BEHAVIOUR CHANGE, stated rather than buried: the PAY button's
       `disabled` state was keyed on the SESSION holding entries and is now keyed
       on `$ssDrawnLines`, the count of rows actually drawn. A cart whose every
       line the store guard rejects now disables PAY instead of offering it, which
       is the same correction as before 8 and consistent with the empty state.
       The server-side checks are untouched.

        MEASURED RESIDUALS, not fixed here and not claimed fixed:

          R1. `ProductController` builds the appended cart row as a concatenated
              PHP string, and it has already diverged from this Blade row in
              three ways: its delete button has no accessible name, it drops
              `data-text-yes`/`data-text-no`, and it closes the row with
              `</td></td>` where `</tr>` belongs. The stepper repair above was
              deliberately put in the stylesheet, keyed on a class on the cart
              container, so that it covers those rows as well; the accessible
              names added below cannot, and the AJAX-appended row therefore
              still has an unnamed delete button and unnamed `-`/`+`. A slice
              that owns the controller should reconcile the two builders.
          R2. The per-row delete button keeps the host `btn btn-sm btn-danger`
              on purpose. Restyling only the Blade one would put two different
              button styles in one cart, because of R1.

        No visual capture was taken and no pixel was measured for this view; the
        contrast figures above are computed from the resolved declarations. No
        claim is made of human linguistic or visual acceptance of the Arabic or
        the English copy.
    --}}
    <div class="container-fluid px-2">
        <?php $lastsegment = request()->segment(count(request()->segments())) . '_' . getCurrentStore(); ?>
        <div class="mt-2 row product-tab-wrp">
            <div class="card-header p-2">
                <div class="row align-items-center">
                    <div class="col-md-4">
                        <h2 class="ss-card__title mb-0 p-2">{{ __('Product Section') }}</h2>
                    </div>
                </div>
            </div>
            <div class="category-wrp">
                <div class="row">
                    <div class="col-lg-8 col-12">
                        <div class="mb-4">
                            <div class="row form-row m-0 pro-cat" id="categories-listing">
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-4 col-12">
                        <div class="search-bar-left">
                            <form class="mb-0">
                                <div class="row gap-1">
                                    <div class="col-12 ">
                                        <div class="search-btn d-flex gap-2" style="justify-content: flex-end;">
                                            <div class="input-group">
                                                <label for="searchproduct"
                                                    class="ss-visually-hidden">{{ __('Search Product') }}</label>
                                                <div class="input-group-prepend">
                                                    <span class="input-group-text"><i class="ti ti-search"
                                                            aria-hidden="true"></i></span>
                                                </div>
                                                <input id="searchproduct" type="text"
                                                    data-url="{{ route('search.products') }}"
                                                    placeholder="{{ __('Search Product') }}"
                                                    class="form-control">
                                            </div>
                                            <div class="input-group">
                                                <label for="searchproductsku"
                                                    class="ss-visually-hidden">{{ __('Search by SKU') }}</label>
                                                <div class="input-group-prepend">
                                                    <span class="input-group-text"><i class="ti ti-search"
                                                            aria-hidden="true"></i></span>
                                                </div>
                                                <input id="searchproductsku" type="text"
                                                    data-url="{{ route('search.products.sku') }}"
                                                    placeholder="{{ __('Search by SKU') }}"
                                                    class="form-control">
                                            </div>
                                            @stack('AddBarcodeSearch')
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl-7 col-12">
                <div class="sop-card card mb-0">
                    <div class="card-body p-3">
                        <div class="right-content">
                            <div class="product-body-nop">
                                <div class="form-row row" id="product-listing">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-5 col-12 ps-lg-0">
                <div class="sop-card billing-table card m-0 h-100">
                    <div class="card-header p-2">
                        <div class="row">
                            <div class="col-md-6">
                                <h2 class="ss-card__title mb-0 p-2">{{ __('Billing Section') }}</h2>
                            </div>
                            <div class="col-md-6">
                                {{-- VISIBLE, not visually hidden, and the reason is a ratchet
                                     finding rather than taste. This select was already
                                     `required` and had NO label at all, so
                                     `RequiredFieldMarkerTest`'s detector could not see it:
                                     giving it a hidden label made it detectable and the test
                                     then reported it unmarked. A `.ss-label__required` beside a
                                     HIDDEN label is a bare red asterisk attached to nothing, so
                                     the field gets a real visible name instead. `.ss-label-line`
                                     wraps both because a sibling span in a column flex container
                                     drops to its own row -- the design system records that
                                     measurement beside the rule. --}}
                                <span class="ss-label-line"><label for="customer"
                                        class="ss-label">{{ __('Customer') }}</label><span
                                        class="ss-label__required" aria-hidden="true">*</span></span>
                                {{ Form::select('customer_id', $customers, '', ['class' => 'form-control select customer_select', 'id' => 'customer', 'required' => 'required']) }}
                                {{ Form::hidden('vc_name_hidden', '', ['id' => 'vc_name_hidden']) }}
                                <input type="hidden" id="store_id" value="{{ getCurrentStore() }}">
                            </div>
                        </div>
                    </div>
                    <div class="card-body carttable ss-pos-cart cart-product-list carttable-scroll d-flex flex-column h-100 justify-content-between"
                        id="carthtml">
                        @php
                            $total = 0;
                            $ssDrawnLines = 0;
                            $ssCartLines = session($lastsegment);
                            $ssCartLines = is_array($ssCartLines) ? $ssCartLines : [];
                        @endphp
                        <div class="table-responsive">
                            <table class="table pos-table">
                                <thead>
                                    <tr>
                                        <th>{{ __('Image') }}</th>
                                        <th>{{ __('Name') }}</th>
                                        <th class="text-center">{{ __('QTY') }}</th>
                                        <th>{{ __('Tax') }}</th>
                                        <th class="text-center">{{ __('Price') }}</th>
                                        <th class="text-center">{{ __('Sub Total') }}</th>
                                        <th>{{ __('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody id="tbody">
                                    @foreach ($ssCartLines as $id => $details)
                                        @php $product = \App\Models\Product::find($details['id'] ?? null); @endphp
                                        {{-- Before 7: the store guard used to sit AFTER $total had already
                                             been moved by this line. Before 6: $product can be null. --}}
                                        @continue(!$product || getCurrentStore() != $product->store_id)
                                        @php
                                            if ($product->product_type === 'digital') {
                                                // Force refresh digital product image from database
                                                $digitalImage = \Workdo\DigitalProduct\app\Models\DigitalProductImage::where('product_id', $product->id)->first();
                                                if ($digitalImage && !empty($digitalImage->image_path)) {
                                                    $image_url = $digitalImage->image_path;
                                                } else {
                                                    // Always use correct path regardless of what's in cover_image_path
                                                    $digitalFiles = ['ebook.jpg', 'course.jpg', 'photos.jpg', 'software.jpg', 'templates.jpg'];
                                                    $fileIndex = ($product->id - 1) % count($digitalFiles);
                                                    $image_url = 'storage/uploads/digital_products/' . $digitalFiles[$fileIndex];
                                                }
                                            } else {
                                                $image_url = !empty($product->cover_image_path)
                                                    ? $product->cover_image_path
                                                    : 'default.jpg';
                                            }
                                            $total = $total + (float) $details['total_orignal_price'];
                                            $ssDrawnLines++;
                                            $Tax = \App\Models\Tax::where('id', $product->tax_id)->get();
                                        @endphp
                                        <tr data-product-id="{{ $id }}"
                                            id="product-id-{{ $id }}">
                                            <td class="cart-images">
                                                <img alt="" src="{{ get_file($image_url) }}"
                                                    class="card-image avatar shadow">
                                            </td>
                                            <td class="name"><bdi>{{ $details['name'] }}</bdi></td>
                                            <td>
                                                <span class="quantity buttons_added">
                                                    <input type="button" value="-" class="minus"
                                                        aria-label="{{ __('Decrease quantity') }}">
                                                    <input type="number" step="1" min="1"
                                                        max="" name="quantity" title="{{ __('Quantity') }}"
                                                        class="input-number" data-url="{{ url('update-cart/') }}"
                                                        data-id="{{ $id }}" size="4"
                                                        value="{{ $details['quantity'] }}" style="width:50px;">
                                                    <input type="button" value="+" class="plus"
                                                        aria-label="{{ __('Increase quantity') }}">
                                                </span>
                                            </td>

                                            <td>
                                                @if (isset($tax_option['price_type']) &&
                                                        $tax_option['price_type'] != 'inclusive' &&
                                                        (isset($tax_option['shop_price']) && $tax_option['shop_price'] != 'including'))
                                                    @foreach ($Tax as $key1 => $value1)
                                                        @php
                                                            $ssRates = [];
                                                            foreach ($value1->tax_methods() as $methods) {
                                                                $ssRates[] = $methods->tax_rate . '%';
                                                            }
                                                        @endphp
                                                        <x-ss.status-badge tone="brand"
                                                            :label="trim($value1->name . ' ' . implode(' ', $ssRates))" />
                                                        <br>
                                                    @endforeach
                                                @else
                                                    --
                                                @endif
                                            </td>

                                            <td class="price text-center">
                                                {{ currency_format_with_sym($details['orignal_price'], getCurrentStore()) }}
                                            </td>

                                            <td class="text-center">
                                                <span
                                                    class="total_orignal_price">{{ currency_format_with_sym($details['total_orignal_price'], getCurrentStore()) }}</span>
                                            </td>
                                            <td>
                                                {!! Form::open([
                                                    'method' => 'DELETE',
                                                    'class' => 'mb-0',
                                                    'route' => ['remove-from-cart'],
                                                    'id' => 'delete-form-' . $id,
                                                ]) !!}
                                                <button type="button" class="show_confirm btn btn-sm btn-danger"
                                                    aria-label="{{ __('Delete') }}"
                                                    data-confirm="{{ __('Are You Sure?') }}"
                                                    data-text="{{ __('This action can not be undone. Do you want to continue?') }}"
                                                    data-text-yes="{{ __('Yes') }}"
                                                    data-text-no="{{ __('No') }}">
                                                    <i class="ti ti-trash" data-bs-toggle="tooltip"
                                                        title="{{ __('Delete') }}" aria-hidden="true"></i>
                                                </button>
                                                <input type="hidden" name="session_key"
                                                    value="{{ $lastsegment }}">
                                                <input type="hidden" name="id"
                                                    value="{{ $id }}">
                                                {!! Form::close() !!}
                                            </td>
                                        </tr>
                                    @endforeach
                                    @if ($ssDrawnLines === 0)
                                        <tr class="text-center no-found">
                                            <td colspan="7">{{ __('No Data Found.!') }}</td>
                                        </tr>
                                    @endif
                                </tbody>
                            </table>
                        </div>

                        <div class="total-section mt-3">
                            <div class="row align-items-center">
                                <div class="col-xxl-6 col-12">
                                    <div class="left-inner d-flex ss-field">
                                        <span class="ss-label-line"><label for="discount"
                                                class="ss-label">{{ __('Discount') }}</label><span
                                                class="ss-label__required" aria-hidden="true">*</span></span>
                                        {{ Form::number('discount', null, ['class' => 'ss-input discount', 'id' => 'discount', 'required' => 'required', 'placeholder' => __('Discount')]) }}
                                        {{ Form::hidden('discount_hidden', '', ['id' => 'discount_hidden']) }}
                                    </div>
                                </div>
                                <div class="col-xxl-6 col-12">
                                    <div class="right-inner d-flex justify-content-between ">
                                        <div class="billing-price d-flex justify-content-between">
                                            <span class="ss-deflist__key">{{ __('Sub Total') }} :</span>
                                            <span class="ss-deflist__val subtotal_price" id="displaytotal">
                                                {{ currency_format_with_sym($total, getCurrentStore()) ?? SetNumberFormat($total) }}
                                            </span>
                                        </div>

                                        <div class="d-flex justify-content-between">
                                            <span class="ss-deflist__key">{{ __('Total') }} :</span>
                                            <span class="ss-deflist__val totalamount">
                                                {{ currency_format_with_sym($total, getCurrentStore()) ?? SetNumberFormat($total) }}
                                            </span>
                                        </div>
                                    </div>
                                    <div class="billing-price d-flex justify-content-between">
                                        <span class="ss-deflist__key">{{ __('You are saving') }} :</span>
                                        <p class="ss-deflist__val discount_price" id="discounttotal">
                                            {{ currency_format_with_sym(0, getCurrentStore()) ?? SetNumberFormat($total) }}
                                        </p>
                                    </div>

                                    <div class="pt-3 d-flex" id="btn-pur">

                                        <div class="tab-content d-flex btn-empty justify-content-between gap-2 w-100 d-flex align-items-center">
                                            {!! Form::open(['method' => 'post', 'route' => ['empty-cart'], 'id' => 'delete-form-emptycart']) !!}
                                            <a href="#" class="ss-btn ss-btn--danger-quiet show_confirm m-0"
                                                data-confirm="{{ __('Are You Sure?') }}"
                                                data-text="{{ __('This action can not be undone. Do you want to continue?') }}"
                                                data-text-yes="{{ __('Yes') }}"
                                                data-text-no="{{ __('No') }}">{{ __('Empty Cart') }}
                                            </a>
                                            <input type="hidden" name="session_key" value="{{ $lastsegment }}"
                                                id="empty_cart">
                                            {!! Form::close() !!}

                                            @permission('Create Pos')
                                                <button type="button" class="ss-btn ss-btn--primary h-100"
                                                    data-pos-ajax-popup="true" data-size="xl" data-align="centered"
                                                    data-url="{{ route('pos.create') }}"
                                                    data-title="{{ __('POS Invoice') }}"
                                                    @if ($ssDrawnLines > 0) @else disabled="disabled" @endif>
                                                    {{ __('PAY') }}
                                                </button>
                                            @endpermission
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('custom-script')
    <script>
        $.ajaxSetup({
            headers: {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            }
        });

        function formatCurrency(price) {
            var currencySymbol = "{{ $currency_icon }}";
            return currencySymbol + addCommas(price);
        }

        $(document).ready(function() {
            $("#vc_name_hidden").val($('.customer_select').val());
            $("#discount_hidden").val($('.discount').val());

            $(function() {
                getProductCategories();

            });

            if ($('#searchproduct').length > 0) {
                var url = $('#searchproduct').data('url');
                var store_id = $("#store_id").val();
                searchProducts(url, '', '0', store_id);
            }
            // if ($('#searchproductsku').length > 0) {
            //     var url = $('#searchproductsku').data('url');
            //     var store_id = $("#store_id").val();
            //     searchProductsSku(url, '', '0', store_id);
            // }
            $('.customer_select').change(function() {
                $("#vc_name_hidden").val($(this).val());
            });

            $(document).on('click', '#clearinput', function(e) {
                var IDs = [];
                $(this).closest('div').find("input").each(function() {
                    IDs.push('#' + this.id);
                });
                $(IDs.toString()).val('');
            });

            $(document).on('keyup', 'input#searchproduct', function() {
                var url = $(this).data('url');
                var value = this.value.trim();
                var cat = $('.cat-active').children().data('cat-id');
                var store_id = $("#store_id").val();
                //if (value.length > 3) {
                    searchProducts(url, value, cat, store_id);
                //}
            });
            $(document).on('keyup', 'input#searchproductsku', function() {
                var url = $(this).data('url');
                var value = this.value.trim();
                var cat = $('.cat-active').children().data('cat-id');
                var store_id = $("#store_id").val();
                //if (value.length > 3) {
                    searchProductsSku(url, value, cat, store_id);
                //}
            });


            function searchProducts(url, value, cat_id, store_id = '0') {
                var session_key = $('#empty_cart').val();
                $.ajax({
                    type: 'GET',
                    url: url,
                    data: {
                        'search': value,
                        'cat_id': cat_id,
                        'store_id': store_id,
                        'session_key': session_key
                    },
                    success: function(data) {
                        $('#loader').fadeOut();
                        $('#product-listing').html(data.html);
                        // Check if exactly one product is found
                        let productCount = $(".toacart").length;
                        if (data.code === 200 && productCount === 1 && !data.in_cart) {
                            $(".toacart").first().trigger("click"); // Auto-add product to cart
                        }
                    }
                });
            }

            function searchProductsSku(url, value, cat_id, store_id = '0') {
                var session_key = $('#empty_cart').val();
                $.ajax({
                    type: 'GET',
                    url: url,
                    data: {
                        'search': value,
                        'cat_id': cat_id,
                        'store_id': store_id,
                        'session_key': session_key
                    },
                    success: function(data) {
                        $('#loader').fadeOut();
                        $('#product-listing').html(data.html);
                        // Check if exactly one product is found
                        let productCount = $(".toacart").length;
                        if (data.code === 200 && productCount === 1 && !data.in_cart) {
                            $(".toacart").first().trigger("click"); // Auto-add product to cart
                        }
                    }
                });
            }

            function getProductCategories() {
                $.ajax({
                    type: 'GET',
                    url: '{{ route('product.categories') }}',
                    success: function(data) {
                        $('#loader').fadeOut();
                        $('#categories-listing').html(data.html);
                    }
                });
            }

            // Select each category button and add a click event
            $(document).on('click', '#categories-listing .btn', function() {
                // Remove 'active' class from all buttons
                $('#categories-listing .btn').removeClass('active');

                // Add 'active' class to the clicked button
                $(this).addClass('active');
            });

            $(document).on('click', '.toacart', function() {
                var sum = 0
                $.ajax({
                    url: $(this).data('url'),
                    success: function(data) {
                        $('#loader').fadeOut();

                        if (data.code == '200') {

                            $('#displaytotal').text(formatCurrency(data.product
                                .total_orignal_price));
                            $('.totalamount').text(formatCurrency(data.product
                                .total_orignal_price));

                            if ('carttotal' in data) {
                                $.each(data.carttotal, function(key, value) {
                                    $('#product-id-' + value.id +
                                        ' .total_orignal_price').text(
                                        formatCurrency(
                                            value.total_orignal_price));
                                    sum += value.total_orignal_price;
                                });
                                $('#displaytotal').text(formatCurrency(sum));

                                $('.totalamount').text(formatCurrency(sum));

                                $('.discount').val('');
                            }

                            $('#tbody').append(data.carthtml);
                            $('.no-found').addClass('d-none');
                            $('.carttable #product-id-' + data.product.id +
                                ' input[name="quantity"]').val(data.product.quantity);
                            $('#btn-pur button').removeAttr('disabled');
                           // $('.btn-empty button').addClass('btn-clear-cart');

                        }
                    },
                    error: function(data) {
                        $('#loader').fadeOut();
                        data = data.responseJSON;
                        show_toastr('{{ __('Error') }}', data.error, 'error');
                    }
                });
            });





            $(document).on('change keyup', '#carthtml input[name="quantity"]', function(e) {
                e.preventDefault();
                var ele = $(this);
                var sum = 0;
                var quantity = ele.closest('span').find('input[name="quantity"]').val();
                var discount = $('.discount').val();
                var session_key = $('#empty_cart').val();
                if (quantity != 0 && quantity != null) {
                    $.ajax({
                        url: ele.data('url'),
                        method: "patch",
                        data: {
                            id: ele.attr("data-id"),
                            quantity: quantity,
                            discount: discount,
                            session_key: session_key
                        },
                        success: function(data) {
                            $('#loader').fadeOut();
                            if (data.code == '200') {

                                if (quantity == 0) {
                                    ele.closest(".row").hide(250, function() {
                                        ele.closest(".row").remove();
                                    });
                                    if (ele.closest(".row").is(":last-child")) {
                                        $('#btn-pur button').attr('disabled', 'disabled');
                                        $('.btn-empty button').removeClass('btn-clear-cart');
                                    }
                                }

                                $.each(data.product, function(key, value) {
                                    sum += value.total_orignal_price;
                                    $('#product-id-' + value.id +
                                        ' .total_orignal_price').text(
                                        formatCurrency(value.total_orignal_price));
                                });

                                $('#displaytotal').text(formatCurrency(sum));
                                if (discount <= sum) {
                                    $('.totalamount').text(data.discount);
                                } else {
                                    $('.totalamount').text(formatCurrency(0));
                                }
                            }
                        },
                        error: function(data) {
                            $('#loader').fadeOut();
                            data = data.responseJSON;
                            show_toastr('{{ __('Error') }}', data.error, 'error');
                        }
                    });
                }
            });

            $(document).on('click', '.remove-from-cart', function(e) {
                e.preventDefault();

                var ele = $(this);
                var sum = 0;

                if (confirm('{{ __("Are you sure?") }}')) {
                    ele.closest(".row").hide(250, function() {
                        ele.closest(".row").parent().parent().remove();
                    });
                    if (ele.closest(".row").is(":last-child")) {
                        $('#btn-pur button').attr('disabled', 'disabled');
                        $('.btn-empty button').removeClass('btn-clear-cart');
                    }
                    $.ajax({
                        url: ele.data('url'),
                        method: "DELETE",
                        data: {
                            id: ele.attr("data-id"),

                        },
                        success: function(data) {
                            $('#loader').fadeOut();
                            if (data.code == '200') {

                                $.each(data.product, function(key, value) {
                                    sum += value.total_orignal_price;
                                    $('#product-id-' + value.id +
                                        ' .total_orignal_price').text(addCommas(
                                        value.total_orignal_price));
                                });

                                $('#displaytotal').text(addCommas(sum));

                                show_toastr('success', data.success, 'success')
                            }
                        },
                        error: function(data) {
                            $('#loader').fadeOut();
                            data = data.responseJSON;
                            show_toastr('{{ __('Error') }}', data.error, 'error');
                        }
                    });
                }
            });

            $(document).on('click', '.btn-clear-cart', function(e) {
                e.preventDefault();

                if (confirm('{{ __("Remove all items from cart?") }}')) {

                    $.ajax({
                        url: $(this).data('url'),
                        data: {
                            session_key: session_key
                        },
                        success: function(data) {
                            location.reload();
                        },
                        error: function(data) {
                            $('#loader').fadeOut();
                            data = data.responseJSON;
                            show_toastr('{{ __('Error') }}', data.error, 'error');
                        }
                    });
                }
            });

            $(document).on('click', '.btn-done-payment', function(e) {
                e.preventDefault();
                var ele = $(this);

                $.ajax({
                    url: ele.data('url'),

                    method: 'GET',
                    data: {
                        vc_name: $('#vc_name_hidden').val(),
                        warehouse_name: $('#warehouse_name_hidden').val(),
                        discount: $('#discount_hidden').val(),
                    },
                    beforeSend: function() {
                        ele.remove();
                    },
                    success: function(data) {
                        $('#loader').fadeOut();
                        if (data.code == 200) {
                            show_toastr('success', data.success, 'success')
                        }

                    },
                    error: function(data) {
                        $('#loader').fadeOut();
                        data = data.responseJSON;
                        show_toastr('{{ __("Error") }}', data.error, 'error');
                    }

                });

            });

            $(document).on('click', '.category-select', function(e) {
                var cat = $(this).data('cat-id');
                var white = 'text-white';
                var dark = 'text-dark';
                $('.category-select').find('.tab-btns').removeClass('btn-primary')
                $(this).find('.tab-btns').addClass('btn-primary')
                $('.category-select').parent().removeClass('cat-active');
                $('.category-select').find('.card-title').removeClass('text-white').addClass('text-dark');
                $('.category-select').find('.card-title').parent().removeClass('text-white').addClass(
                    'text-dark');
                $(this).find('.card-title').removeClass('text-dark').addClass('text-white');
                $(this).find('.card-title').parent().removeClass('text-dark').addClass('text-white');
                $(this).parent().addClass('cat-active');
                var url = '{{ route('search.products') }}'
                var store_id = $('#store_id').val();
                searchProducts(url, '', cat, store_id);
            });




            $(document).on('keyup', '.discount', function() {
                var discount = $('.discount').val();
                var total = $('#displaytotal').text();
                var maintotal = parseFloat(total.replace("$", "").replace(",", ""))
                if (discount <= maintotal) {
                    $("#discount_hidden").val(discount);
                } else {
                    $("#discount_hidden").val(maintotal);
                }
                $.ajax({
                    url: "{{ route('cartdiscount') }}",
                    method: 'POST',
                    data: {
                        discount: discount,
                    },
                    success: function(data) {
                        $('#loader').fadeOut();
                        if (discount <= maintotal) {
                            $('.totalamount').text(data.total);
                            $('.discount_price').text(data.discount);
                        } else {
                            $('.totalamount').text(addCommas(0));
                            $('.discount_price').text(addCommas(0));
                        }
                    },
                    error: function(data) {
                        $('#loader').fadeOut();
                        data = data.responseJSON;
                        show_toastr('{{ __("Error") }}', data.error, 'error');
                    }
                });
                var price = {{ $total }}
                var total_amount = price - discount;
                $('.totalamount').text(total_amount);
            });
        });


        // Product Variant script

        $(document).on('change', '.variant-selection', function() {
            var variants = [];
             var session_key = "{{ $lastsegment }}";
            $(".variant-selection").each(function(index, element) {
                if (element.value != '' && element.value != undefined) {
                    var el_val = element.value;
                    variants.push(el_val);
                }
            });
            if (variants.length > 0) {

                $.ajax({
                    url: '{{ route('get.products.variant.quantity') }}',
                    data: {
                        "_token": $('meta[name="csrf-token"]').attr('content'),
                        variants: variants.join('-'),
                        product_id: $('#product_id').val(),
                        session_key: session_key
                    },

                    success: function(data) {
                        $('#loader').fadeOut();
                        if (data.variant_id == 0) {
                            $('.variant_stock1').addClass('d-none');
                            $('.variation_price1').html('Please Select Variants');
                            // $('#variant_qty').val('0');
                        } else {
                            var qty = 'Price : ' + data.price;
                            var amount = 'QTY : ' + data.quantity;
                            $('.variation_price1').html(qty);
                            $('#variant_id').val(data.variant_id);
                            // $('#variant_qty').val(data.quantity);
                            $('.variant_qty').html(amount);
                            $('.variant_stock1').removeClass('d-none');
                            if (data.quantity != 0) {
                                $('.variant_stock1').html('In Stock');
                                $(".variant_stock1").css({
                                    "backgroundColor": "#C2FFA5",
                                    "color": "#58A336"
                                });
                            } else {
                                $(".variant_qty").css({
                                    "color": "rgb(253 58 110)"
                                });
                                $('.variant_qty').html('Out Of Stock');
                            }
                        }
                    }
                });
            }
        });


        $(document).on('click', '.toacartvariant', function() {

            var sum = 0;
            var id = $(this).attr('data-id');
            var session_key = "{{ $lastsegment }}";
            var variants = [];
            $(".variant-selection").each(function(index, element) {
                variants.push(element.value);
            });

            if (jQuery.inArray('0', variants) != -1) {
                show_toastr('Error', "{{ __('Please select all option.') }}", 'error');
                return false;
            }

            var variation_ids = $('#variant_id').val();

            $.ajax({
                url: '{{ route('pos.add.to.cart', ['__product_id', 'session_key', 'variation_id']) }}'
                    .replace('__product_id', id).replace('session_key', session_key).replace('variation_id',
                        variation_ids ?? 0),
                data: {
                    "_token": "{{ csrf_token() }}",
                    variants: variants.join('-'),
                },
                success: function(data) {
                    $('#loader').fadeOut();
                    if (data.code == '200') {

                        $('#displaytotal').text(formatCurrency(data.product.total_orignal_price));
                        $('.totalamount').text(formatCurrency(data.product.total_orignal_price));

                        if ('carttotal' in data) {
                            $.each(data.carttotal, function(key, value) {
                                $('#product-id-' + value.id + ' .total_orignal_price').text(
                                    formatCurrency(value.total_orignal_price));
                                sum += value.total_orignal_price;
                            });
                            $('#displaytotal').text(formatCurrency(sum));

                            $('.totalamount').text(formatCurrency(sum));

                            $('.discount').val('');
                        }

                        $('#tbody').append(data.carthtml);
                        $('.no-found').addClass('d-none');
                        $('.carttable #product-id-' + data.product.id + ' input[name="quantity"]').val(
                            data.product.quantity);
                        $('#btn-pur button').removeAttr('disabled');
                       // $('.btn-empty button').addClass('btn-clear-cart');

                    }
                },
                error: function(data) {
                    $('#loader').fadeOut();
                    data = data.responseJSON;
                    show_toastr('{{ __('Error') }}', data.error, 'error');
                }
            });
        });

        $(document).on('click', '.add_to_cart_variant', function() {
            $('#commonModal').modal('hide');
        });
    </script>
    <script>
        var site_currency_symbol_position = '{{ \App\Models\Utility::getValByName('site_currency_symbol_position') }}';
        var site_currency_symbol = '{{ \App\Models\Utility::getValByName('site_currency_symbol') }}';
    </script>


    <script>
        var filename = $('#filename').val()

        function saveAsPDF() {
            var element = document.getElementById('printableArea');
            var opt = {
                margin: 0.3,
                filename: filename,
                image: {
                    type: 'jpeg',
                    quality: 1
                },
                html2canvas: {
                    scale: 4,
                    dpi: 72,
                    letterRendering: true
                },
                jsPDF: {
                    unit: 'in',
                    format: 'A2'
                }
            };
            html2pdf().set(opt).from(element).save();
        }

        $(document).on('click', '.payment-done-btn', function(e) {
            $('.modal-dialog').removeClass('modal-xl');
            e.preventDefault();
            var ele = $(this);
            $.ajax({
                url: "{{ route('pos.data.store') }}",
                method: 'POST',
                data: {
                    vc_name: $('#vc_name_hidden').val(),
                    store_id: $('#store_id').val(),
                    discount: $('#discount_hidden').val(),
                    price: $('.totalamount').text(),
                },
                beforeSend: function() {
                    ele.remove();
                },
                success: function(data) {
                console.log(data,'data')
                    $('#loader').fadeOut();
                    if (data.code == 200) {
                        $('#carthtml').load(document.URL + ' #carthtml');
                        show_toastr('success', data.success, 'success')
                    }

                    if (data.code == 404) {
                        $('#carthtml').load(document.URL + ' #carthtml');
                    }
                },
                error: function(data) {
                    $('#loader').fadeOut();
                    data = data.responseJSON;
                    show_toastr('{{ __('Error') }}', data.error, 'error');
                }

            });
        });

        $(document).on('click', 'a[data-pos-ajax-popup="true"], button[data-pos-ajax-popup="true"], div[data-pos-ajax-popup="true"]', function () {

            var title = $(this).data('title');
            var size = ($(this).attr('data-size') == '') ? 'md' : $(this).attr('data-size');
            var url = $(this).data('url');
            $("#commonModal .modal-title").text(title); /* P1-SEC-80 round 4: a title is text */
            $("#commonModal .modal-dialog").removeClass('modal-lg').removeClass('modal-md').removeClass('modal-sm');
            $("#commonModal .modal-dialog").addClass('modal-' + size);

            $.ajax({
                url: url,
                success: function (data) {
                    $('#commonModal .modal-body').html('');
                    $('#commonModal .modal-body').html(data.html);
                    $("#commonModal").modal('show');
                    $('#loader').fadeOut();
                },
                error: function (data) {
                    data = data.responseJSON;
                }
            });

        });
    </script>
@endpush
