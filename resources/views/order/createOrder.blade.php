@extends('layouts.app')

@section('page-title')
    {{ __('Create Order') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('order.index') }}">{{ __('Orders') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Create Order') }}</li>
@endsection

@section('action-button')
    <div class="text-end">
        <a href="{{ route('order.index') }}" class="btn btn-sm btn-primary">
            <i class="ti ti-arrow-left"></i> {{ __('Back') }}
        </a>
    </div>
@endsection

@section('content')
<div class="row">
    <div class="col-sm-12">
        <div class="card">
            <div class="card-header">
                <h5>{{ __('Order Information') }}</h5>
            </div>
            <div class="card-body">
                {{ Form::open(['route' => 'order.store', 'method' => 'POST', 'id' => 'order-form']) }}
                @csrf

                {{-- F271. Every field's `invalid-feedback` is `display:none` until its control
                     carries `is-invalid` (style.css:3297, :3320), and none of them did -- so a
                     refused submit bounced the merchant back to a form that looked untouched and
                     said nothing. The summary is the second half: a failing field below the fold
                     is still invisible even once it is marked. --}}
                <x-ss.error-summary :errors="$errors" class="mb-3" />

                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {{ Form::label('customer_id', __('Customer'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            <select name="customer_id" id="customer_id" class="form-control select2 @error('customer_id') is-invalid @enderror" required>
                                <option value="">{{ __('Select Customer') }}</option>
                                @foreach($customers as $customer)
                                    <option value="{{ $customer->id }}" 
                                        {{ (isset($preselectedCustomer) && $preselectedCustomer->id == $customer->id) ? 'selected' : '' }}>
                                        {{ $customer->first_name }} {{ $customer->last_name }} ({{ $customer->email }})
                                    </option>
                                @endforeach
                            </select>
                            @error('customer_id')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="form-group">
                            {{ Form::label('payment_type', __('Payment Type'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{-- GAP-060 / WS I4. The instruction is bound to the control with
                                 `aria-describedby`, which is the half the component cannot do for
                                 itself -- `x-ss.field-help` only owns the id. A `<select>` is ONE
                                 control in the accessibility tree however many options it holds,
                                 so this is the single-field pattern and not the fieldset one. --}}
                            <select name="payment_type" class="form-control select2 @error('payment_type') is-invalid @enderror"
                                aria-describedby="payment_type-help" required>
                                <option value="">{{ __('Select Payment Method') }}</option>
                                @foreach($activePaymentMethods as $key => $name)
                                    <option value="{{ $key }}">{{ $name }}</option>
                                @endforeach
                            </select>
                            <x-ss.field-help for="payment_type">{{ __('Record how the customer is paying. Set the payment status below once the money has reached you.') }}</x-ss.field-help>
                            @error('payment_type')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="form-group">
                            {{ Form::label('payment_status', __('Payment Status'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{-- GAP-060 / WS I4. "You can change this later on the order page" is
                                 verified, not reassurance: `order/view.blade.php` carries a
                                 `payment_status` select on the same two values. The instruction
                                 deliberately does NOT claim reports count a paid order -- CLAUDE.md
                                 records that ReportController has no payment_status predicate at
                                 all, so that sentence would have been false. --}}
                            <select name="payment_status" class="form-control @error('payment_status') is-invalid @enderror"
                                aria-describedby="payment_status-help" required>
                                <option value="Unpaid">{{ __('Unpaid') }}</option>
                                <option value="Paid">{{ __('Paid') }}</option>
                            </select>
                            <x-ss.field-help for="payment_status">{{ __('Choose Paid only if the money has already reached you. You can change this later on the order page.') }}</x-ss.field-help>
                            @error('payment_status')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>

                    {{-- `ORD-007`: «الطلبات اليدوية من الهاتف والدردشة ونقطة البيع» — the plan names
                         three channels and the column could tell apart only the till. This is where
                         the other two become sayable.

                         `Order::MANUAL_CHANNELS` AND NOT `Order::SOURCES`, read from the model so
                         the options cannot drift from the validator's `Rule::in`. The wider list
                         holds `storefront` and `pos`, each written by a path that OBSERVED what it
                         records; offering either here would let a typed order claim a provenance
                         nobody witnessed.

                         NO EMPTY OPTION. The default is the first value, `manual`, which is
                         "Entered manually" — exactly what every order from this form recorded
                         before this field existed. A blank option would offer the absence as a
                         choice, and `order_source`'s own docblock refuses that for NULL. --}}
                    <div class="col-md-6">
                        <div class="form-group">
                            {{ Form::label('order_source', __('How this order came in'), ['class' => 'form-label']) }}
                            <select class="form-select{{ $errors->has('order_source') ? ' is-invalid' : '' }}"
                                    id="order_source" name="order_source">
                                @foreach (\App\Models\Order::MANUAL_CHANNELS as $ssChannel)
                                    <option value="{{ $ssChannel }}"
                                        @selected(old('order_source', \App\Models\Order::SOURCE_MANUAL) === $ssChannel)>{{ \App\Models\Order::orderSourceLabel($ssChannel) }}</option>
                                @endforeach
                            </select>
                            @error('order_source')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>

                    <div class="col-md-12">
                        <div class="form-group">
                            {{ Form::label('additional_note', __('Additional Note'), ['class' => 'form-label']) }}
                            {{ Form::textarea('additional_note', null, ['class' => 'form-control' . ($errors->has('additional_note') ? ' is-invalid' : ''), 'rows' => 2, 'placeholder' => __('Optional note...')]) }}
                            @error('additional_note')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                </div>

                <hr>
                {{-- F271. `id="products"` SO THE SUMMARY'S LINK LANDS SOMEWHERE. The validator's
                     `products` rule has no form control of its own -- it is about the whole
                     repeated section -- so the summary rendered an eleventh link to `#products`
                     and the browser had nothing to scroll to. The live harness counted 11 links
                     and 10 resolving; this heading is the target. `tabindex="-1"` lets the link
                     move focus here without adding a tab stop, the same reason the summary itself
                     carries it. --}}
                <h6 class="mb-3" id="products" tabindex="-1">{{ __('Products') }}</h6>

                <div id="products-container">
                    <div class="product-item row mb-3 p-3 border rounded">
                        <div class="col-md-4">
                            <label class="form-label" for="ss-order-product-0">{{ __('Product') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <!-- لاحظ هنا الكلاس product-select-temp لمنع تعارض القالب -->
                            <select name="products[0][product_id]" id="ss-order-product-0" class="form-control product-select-temp" required>
                                <option value="">{{ __('Select Product') }}</option>
                                @foreach($products as $product)
                                    <option value="{{ $product->id }}" data-price="{{ $product->price }}">
                                        {{ $product->name }} - {{ number_format($product->price, 2) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="ss-order-qty-0">{{ __('Quantity') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="number" name="products[0][quantity]" id="ss-order-qty-0" class="form-control product-qty" min="1" value="1" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="ss-order-price-0">{{ __('Price') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="number" name="products[0][price]" id="ss-order-price-0" class="form-control product-price" step="0.01" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="ss-order-subtotal-0">{{ __('Subtotal') }}</label>
                            <input type="text" id="ss-order-subtotal-0" class="form-control product-subtotal" readonly>
                        </div>
                        <div class="col-md-1 d-flex align-items-end">
                            <button type="button" class="btn btn-danger btn-sm remove-product"
                                    aria-label="{{ __('Remove this product from the order') }}">
                                <i class="ti ti-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <button type="button" class="btn btn-sm btn-success mb-3" id="add-product">
                    <i class="ti ti-plus"></i> {{ __('Add Product') }}
                </button>

                <hr>
                <h6 class="mb-3">{{ __('Billing Information') }}</h6>

                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {{ Form::label('first_name', __('First Name'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::text('first_name', null, ['class' => 'form-control' . ($errors->has('first_name') ? ' is-invalid' : ''), 'required' => 'required']) }}
                            @error('first_name')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            {{ Form::label('last_name', __('Last Name'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::text('last_name', null, ['class' => 'form-control' . ($errors->has('last_name') ? ' is-invalid' : ''), 'required' => 'required']) }}
                            @error('last_name')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            {{ Form::label('email', __('Email'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::email('email', null, ['class' => 'form-control' . ($errors->has('email') ? ' is-invalid' : ''), 'required' => 'required']) }}
                            @error('email')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            {{ Form::label('telephone', __('Phone'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::text('telephone', null, ['class' => 'form-control' . ($errors->has('telephone') ? ' is-invalid' : ''), 'required' => 'required']) }}
                            @error('telephone')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                    <div class="col-md-12">
                        <div class="form-group">
                            {{ Form::label('address', __('Address'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::text('address', null, ['class' => 'form-control' . ($errors->has('address') ? ' is-invalid' : ''), 'required' => 'required']) }}
                            @error('address')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {{ Form::label('city', __('City'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::text('city', null, ['class' => 'form-control' . ($errors->has('city') ? ' is-invalid' : ''), 'required' => 'required']) }}
                            @error('city')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {{ Form::label('state', __('State'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::text('state', null, ['class' => 'form-control' . ($errors->has('state') ? ' is-invalid' : ''), 'required' => 'required']) }}
                            @error('state')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {{ Form::label('country', __('Country'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::text('country', null, ['class' => 'form-control' . ($errors->has('country') ? ' is-invalid' : ''), 'required' => 'required']) }}
                            @error('country')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {{ Form::label('postcode', __('Postcode'), ['class' => 'form-label']) }}
                            {{ Form::text('postcode', null, ['class' => 'form-control' . ($errors->has('postcode') ? ' is-invalid' : '')]) }}
                            @error('postcode')
                                <span class="invalid-feedback" role="alert"><strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                    </div>
                </div>

                <hr>
                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group">
                            {{ Form::label('delivery_price', __('Delivery Price'), ['class' => 'form-label']) }}
                            {{ Form::number('delivery_price', 0, ['class' => 'form-control', 'step' => '0.01', 'id' => 'delivery_price']) }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {{ Form::label('tax_price', __('Tax Price'), ['class' => 'form-label']) }}
                            {{ Form::number('tax_price', 0, ['class' => 'form-control', 'step' => '0.01', 'id' => 'tax_price']) }}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {{ Form::label('final_price', __('Final Price'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
                            {{ Form::number('final_price', 0, ['class' => 'form-control', 'step' => '0.01', 'id' => 'final_price', 'required' => 'required']) }}
                        </div>
                    </div>
                </div>

                <div class="text-end mt-3">
                    {{ Form::submit(__('Create Order'), ['class' => 'btn btn-primary']) }}
                    <a href="{{ route('order.index') }}" class="btn btn-secondary">{{ __('Cancel') }}</a>
                </div>

                {{ Form::close() }}
            </div>
        </div>
    </div>
</div>

@push('custom-styles')
<style>
    /* 1. حل مشكلة التداخل مع القائمة الجانبية */
    .card {
        position: relative;
        z-index: 10;
        background-color: #ffffff;
    }

    /* 2. ضمان ظهور حاوية Select2 فوق كل عناصر القالب */
    .select2-container {
        z-index: 99999 !important;
        width: 100% !important;
    }
    
    /* 3. مطابقة تصميم الحقل مع Bootstrap تماماً */
    .select2-container--default .select2-selection--single {
        border: 1px solid #d2d6da !important;
        border-radius: 0.375rem !important;
        height: calc(1.5em + 0.75rem + 2px) !important;
        padding: 0.375rem 0.75rem !important;
        display: flex !important;
        align-items: center !important;
        background-color: #ffffff !important;
    }

    .select2-container--default .select2-selection--single .select2-selection__rendered {
        line-height: 1.5 !important;
        padding-left: 0 !important;
        color: #67748e !important;
        width: 100% !important;
    }

    .select2-container--default .select2-selection--single .select2-selection__arrow {
        height: 100% !important;
        right: 10px !important;
        top: 0 !important;
    }

    /* 4. الحل السحري للتداخل: رفع القائمة المنسدلة فوق كل شيء */
    .select2-dropdown {
        z-index: 100000 !important;
        border: 1px solid #d2d6da !important;
        border-radius: 0.375rem !important;
        box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05) !important;
        background-color: #ffffff !important;
    }

    .select2-results__option {
        padding: 8px 12px !important;
        font-size: 0.875rem !important;
    }

    .select2-container--default .select2-results__option--highlighted[aria-selected] {
        background-color: #2152ff !important;
        color: #ffffff !important;
    }
</style>
@endpush

@push('custom-script')
{{--
    P1-SEC-80. The product options used to be written INTO the template literal below with Blade `{{ }}`. That escapes HTML, not JavaScript: a product named with a backtick and `${` ran as code
    on this page, with no tag in it. The options are real markup in a <template> now (Blade escapes them for the context they are in), and the script reads that markup back with
    `.innerHTML`, which never puts a product name into the SCRIPT.
--}}
<template id="ss-product-options">
    <option value="">{{ __('Select Product') }}</option>
    @foreach($products as $product)
        <option value="{{ $product->id }}" data-price="{{ $product->price }}">{{ $product->name }} - {{ number_format($product->price, 2) }}</option>
    @endforeach
</template>
<script>
    let productIndex = 1;

    $(window).on('load', function() {
        setTimeout(function() {
            // 1. تحويل العنصر الأول من temp إلى product-select وتهيئته
            $('.product-select-temp').each(function() {
                $(this).removeClass('product-select-temp').addClass('product-select');
                if ($(this).hasClass('select2-hidden-accessible')) {
                    $(this).select2('destroy');
                }
                $(this).select2({
                    placeholder: "{{ __('Select Product') }}",
                    allowClear: true,
                    width: '100%',
                    dropdownParent: $(document.body), // يمنع القص والتداخل
                    language: {
                        noResults: function() { return "{{ __('No products found') }}"; }
                    }
                });
            });

            // 2. تهيئة القوائم الأخرى (Customer و Payment)
            $('#customer_id, select[name="payment_type"]').each(function() {
                if ($(this).hasClass('select2-hidden-accessible')) {
                    $(this).select2('destroy');
                }
                $(this).select2({
                    placeholder: $(this).attr('placeholder') || "{{ __('Select an option') }}",
                    allowClear: true,
                    width: '100%',
                    dropdownParent: $(document.body)
                });
            });
        }, 300);
    });

    // إضافة منتج جديد
    $('#add-product').on('click', function() {
        const html = `
            <div class="product-item row mb-3 p-3 border rounded bg-light">
                <div class="col-md-4">
                    <label class="form-label" for="ss-order-product-${productIndex}">{{ __('Product') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                    <select name="products[${productIndex}][product_id]" id="ss-order-product-${productIndex}" class="form-control product-select" required>
                        ${document.getElementById('ss-product-options').innerHTML}
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="ss-order-qty-${productIndex}">{{ __('Quantity') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                    <input type="number" name="products[${productIndex}][quantity]" id="ss-order-qty-${productIndex}" class="form-control product-qty" min="1" value="1" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="ss-order-price-${productIndex}">{{ __('Price') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                    <input type="number" name="products[${productIndex}][price]" id="ss-order-price-${productIndex}" class="form-control product-price" step="0.01" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="ss-order-subtotal-${productIndex}">{{ __('Subtotal') }}</label>
                    <input type="text" id="ss-order-subtotal-${productIndex}" class="form-control product-subtotal" readonly>
                </div>
                <div class="col-md-1 d-flex align-items-end">
                    <button type="button" class="btn btn-danger btn-sm remove-product"
                            aria-label="{{ __('Remove this product from the order') }}">
                        <i class="ti ti-trash"></i>
                    </button>
                </div>
            </div>
        `;

        $('#products-container').append(html);

        // تهيئة العنصر الجديد
        setTimeout(function() {
            var $newSelect = $('#products-container .product-select').last();
            if ($newSelect.hasClass('select2-hidden-accessible')) {
                $newSelect.select2('destroy');
            }
            $newSelect.select2({
                placeholder: "{{ __('Select Product') }}",
                allowClear: true,
                width: '100%',
                dropdownParent: $(document.body)
            });
        }, 100);

        productIndex++;
        calculateTotal();
    });

    // حذف منتج
    $(document).on('click', '.remove-product', function() {
        $(this).closest('.product-item').remove();
        calculateTotal();
    });

    // حساب الإجمالي الفرعي
    $(document).on('change input', '.product-qty, .product-price', function() {
        const row = $(this).closest('.product-item');
        const qty = parseFloat(row.find('.product-qty').val()) || 0;
        const price = parseFloat(row.find('.product-price').val()) || 0;
        row.find('.product-subtotal').val((qty * price).toFixed(2));
        calculateTotal();
    });

    // تعيين السعر تلقائياً
    $(document).on('change', '.product-select', function() {
        const price = $(this).find(':selected').data('price');
        if (price) {
            $(this).closest('.product-item').find('.product-price').val(price);
            $(this).closest('.product-item').find('.product-qty').trigger('change');
        }
    });

    // حساب الإجمالي النهائي
    function calculateTotal() {
        let total = 0;
        $('.product-subtotal').each(function() {
            total += parseFloat($(this).val()) || 0;
        });
        const delivery = parseFloat($('#delivery_price').val()) || 0;
        const tax = parseFloat($('#tax_price').val()) || 0;
        $('#final_price').val((total + delivery + tax).toFixed(2));
    }

    $('#delivery_price, #tax_price').on('input', calculateTotal);
    setTimeout(calculateTotal, 400);
</script>
@endpush
@endsection