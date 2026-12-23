@extends('layouts.app')

@section('page-title')
  {{ __('Product') }}
@endsection

@php
  $logo = asset(Storage::url('uploads/profile/'));
@endphp

@section('breadcrumb')
  <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('product.index') }}">{{ __('Product') }}</a></li>
  <li aria-current="page" class="ss-breadcrumb__item">{{ __('Create') }}</li>
@endsection
@section('action-button')
  <div class=" text-end d-flex all-button-box justify-content-md-end justify-content-center">
    <a href="#" class="btn btn-badge btn-primary" id="submit-all" data-title="{{ __('Create Product') }}" data-toggle="tooltip"
      title="{{ __('Create Product') }}">
      <i class="ti ti-plus drp-icon"></i> <span class="ms-2 me-2">{{ __('Save') }}</span> </a>
  </div>
@endsection
@php
  $plan = \App\Models\Plan::find(\Auth::user()->plan_id);
  $stock_management = \App\Models\Utility::GetValueByName('stock_management');
  $low_stock_threshold = \App\Models\Utility::GetValueByName('low_stock_threshold');
  /* P2-03-4 / F75. THE UPLOAD RULES THE SERVER WILL ACTUALLY APPLY, so the editor can state them
     instead of accepting anything and letting the save refuse it. `UploadLimits` reads the same
     platform settings `Utility::upload_file()` reads and then takes the MINIMUM against PHP's own
     `upload_max_filesize` -- which is what a merchant really hits. Measured in this container:
     the setting says 2 GB, PHP allows 2 MB per file and 8 MB per request, and the Dropzone was
     advertising its own 256 MB default. Three numbers, none of them the real one. */
  $ssUpload = \App\Services\UploadLimits::forStore();

  /* PRD-002. The defaults of the reusable product template the merchant opened this form from, or
     an empty array. `?? []` because this view is rendered only by `ProductController::create()`
     today and a second caller that forgets the variable must open an ordinary blank form rather
     than a 500.

     EVERY READ BELOW IS `array_key_exists` AND NEVER `??`, which is the whole point of the pair:
     a template that says "create it as a draft" stores a real `false`, and `?? null` cannot tell
     that apart from a template that says nothing about publishing at all. The same distinction
     `App\Support\Catalogue\ProductTemplate` refuses to blur on the way in. */
  $ssTpl = $templateDefaults ?? [];
@endphp
@section('content')
  {{-- P2-03-3. `data-ss-dirty-track` opts this form into StoreSyriaDS.wireDirtyTracking, which
     arms on the first real input (not on focus) and is what reveals the unsaved-changes marker in
     the action bar below. `ss-has-actionbar` is the scroll offset the sticky bar needs so it
     cannot cover a focused field -- WCAG 2.2 "Focus Not Obscured". --}}
{{ Form::open(['route' => 'product.store', 'method' => 'post', 'id' => 'choice_form', 'enctype' => 'multipart/form-data', 'data-ss-dirty-track' => true, 'class' => 'ss-has-actionbar']) }}

  {{-- The validation summary complements the inline field errors; it never replaces them, and
       StoreSyriaDS moves focus here after a failed submit. --}}
  <x-ss.error-summary :errors="$errors" class="mb-3" />

  {{-- PRD-002. THE MERCHANT IS TOLD WHICH TEMPLATE FILLED THIS FORM IN, and that they may change
       any of it. A form that silently arrives with a category and a tax already chosen is a form
       whose merchant cannot tell a template from a bug -- and the one thing they must know is that
       nothing is locked: the values below are ordinary form values and `store()` is the same
       writer it always was. The name is the merchant's own text and prints through `{{ }}`. --}}
  @if (($templateLabel ?? null) !== null)
    <div class="alert alert-info" role="status">
      {{ __('Filled in from your template :name. Change anything you like before saving.', ['name' => $templateLabel]) }}
    </div>
  @endif

  <div class="row product-page-info">
    <div class="col-md-12">
      <div class="row">
        <div class="col-lg-7 col-md-12 col-12">
          <div class="border rounded">
            <h5 class="mb-0 p-3 border-bottom">{{__('Main Informations')}}</h5>
            <div class="card-body">
              <div class="product-info-top p-3 border-bottom">
                <div class="row row-gap">
                  <div class="col-12">
                    {!! Form::label('name', __('Name'), ['class' => 'form-label']) !!}<span class="ss-text-danger">*</span>
                    {!! Form::text('name', null, ['class' => 'form-control name']) !!}
                  </div>
                  <div class="col-12 parmalink " style =  "display: none; ">
                    {!! Form::label('slug', __('parmalink'), ['class' => 'form-label col-md-3']) !!}
                    <div class="d-flex flex-wrap gap-3">
                      <input class="input-group-text col-12"  readonly id="basic-addon2" value="{{ $link }}">
                      {!! Form::text('slug', null, ['class' => 'form-control slug col-12', 'aria-describedby' => 'slug-help']) !!}
                      {{-- P2-06-10: this field carried `data-bs-toggle=tooltip, title='Sku or Slug'` --
                           a hover-only restatement of its own label, associated with nothing. --}}
                      <x-ss.field-help for="slug">{{ __("Part of the product's web address. Leave it blank and it is generated from the name.") }}</x-ss.field-help>
                    </div>
                  </div>
                  <div class="col-sm-6 col-12">
                    <label for="category_id" class="form-label">{{ __('Category') }}</label><span class="ss-text-danger">*</span>
                    <select name="category_id" class="form-control" data-role="tagsinput" id="category_id">
                        <option value="">{{ __('Select Category') }}</option>
                        @foreach ($categoryTree as $category)
                            <option value="{{ $category['id'] }}"
                                @selected(array_key_exists('category_id', $ssTpl) && (int) $ssTpl['category_id'] === (int) $category['id'])>{!! $category['name'] !!}</option>
                        @endforeach
                    </select>
                  </div>
                  <div class="col-sm-6 col-12">
                    {!! Form::label('tag_id', __('Tags'), ['class' => 'form-label']) !!}<span class="ss-label__required" aria-hidden="true">*</span>
                    <select name ="tag_id[]" class="select2 form-control" id="tag_id" multiple required>
                      @foreach ($tag as $key => $t)
                        <option value="{{ $key }}"
                          @selected(in_array((int) $key, array_map('intval', $ssTpl['tag_ids'] ?? []), true))>{{ $t }}</option>
                      @endforeach
                    </select>
                  </div>
                  {{-- P2-03-8. The six fields a merchant sets once for the whole catalogue,
                         behind one disclosure. NOTHING MOVED OUT OF THE FORM and no name, value
                         or validation rule changed -- a closed <details> still submits what is
                         inside it, which is why this is a <details> and not a hidden div or a
                         disabled fieldset. `tag_id[]` is NOT in here: it carries `required`, and
                         a required control inside a closed <details> is hidden from the
                         browser's own constraint UI. That rule is a GUARD, not a bug report --
                         this editor posts by AJAX from `#submit-all` and has no native submit
                         path, so constraint validation never runs here today; see the component
                         for the full reasoning. `tag_id[]` moves up beside Category, where it
                         belongs anyway -- both are classification. --}}
                  <div class="col-12">
                    <x-ss.advanced-fields
                        :title="__('Advanced options')"
                        :hint="__('Taxes, brand, label, shipping and weight. These are usually set once for the whole catalogue.')"
                        :fields="['tax_id[]', 'tax_status', 'brand_id', 'label_id', 'shipping_id', 'product_weight']">
                      <div class="row row-gap">
                      <div class="col-md-6 col-12 switch-width">
                        {{ Form::label('tax_id', __('Taxs'), ['class' => ' form-label']) }}
                        <select name="tax_id[]" data-role="tagsinput" id="tax_id" multiple>
                          @foreach ($Tax as $Key => $tax)
                            <option value={{ $Key }}
                              @selected(in_array((int) $Key, array_map('intval', $ssTpl['tax_ids'] ?? []), true))>
                              {{ $tax }}</option>
                          @endforeach
                        </select>
                      </div>
                      <div class="col-md-6 col-12">
                        {!! Form::label('', __('Tax Status'), ['class' => 'form-label']) !!}
                        {{-- This `id` is 'tax_id', which DUPLICATES the tax multiselect above:
                             invalid HTML, `getElementById` returns only the first, and
                             `Form::label('tax_id', __('Taxs'))` labels the wrong one. It is
                             already recorded as P3-06 in P2-03-3-RECONNAISSANCE.md and
                             deliberately NOT fixed here. Giving it a unique
                             id was tried and MEASURED: the duplicate is what has been keeping
                             Choices.js OFF this control, so a unique id makes Choices take it
                             over -- display:none on the native select, options moved into the
                             widget. The submitted value is unaffected (verified: FormData still
                             carries `tax_status=taxable`), but a field changing from a bare
                             native select to a Choices widget is a VISIBLE change to a control,
                             and this slice's contract is that nothing about a field changes
                             except where it sits. It wants its own slice with screenshots in
                             both directions. --}}
                        {!! Form::select('tax_status', $Tax_status, array_key_exists('tax_status', $ssTpl) ? $ssTpl['tax_status'] : null, [
                            'class' => 'form-control',
                            'data-role' => 'tagsinput',
                            'id' => 'tax_id', 'aria-label' => __('Tax Status'),
                        ]) !!}
                      </div>
                      <div class=" col-sm-6 col-12" data_val='0'>
                        {!! Form::label('brand-dropdown', __('Brand'), ['class' => 'form-label']) !!}
                        <span>
                          {!! Form::select('brand_id', $brands, array_key_exists('brand_id', $ssTpl) ? $ssTpl['brand_id'] : null, [
                              'class' => 'form-control',
                              'data-role' => 'tagsinput',
                              'id' => 'brand-dropdown',
                          ]) !!}
                        </span>
                      </div>
                      <div class=" col-sm-6 col-12" data_val='0'>
                        {!! Form::label('label-dropdown', __('Label'), ['class' => 'form-label']) !!}
                        <span>
                          {!! Form::select('label_id', $labels, array_key_exists('label_id', $ssTpl) ? $ssTpl['label_id'] : null, [
                              'class' => 'form-control',
                              'data-role' => 'tagsinput',
                              'id' => 'label-dropdown',
                          ]) !!}
                        </span>
                      </div>
                      <div class="col-sm-6 col-12">
                        {!! Form::label('shipping_id', __('Shipping'), ['class' => 'form-label']) !!}
                        {!! Form::select('shipping_id', $Shipping, array_key_exists('shipping_id', $ssTpl) ? $ssTpl['shipping_id'] : null, [
                            'class' => 'form-control',
                            'data-role' => 'tagsinput',
                            'id' => 'shipping_id',
                        ]) !!}
                      </div>
                      <div class="col-sm-6 col-12 product-weight">
                        {!! Form::label('product_weight', __('Weight(Kg)'), ['class' => 'form-label ']) !!}
                        {!! Form::number('product_weight', null, ['class' => 'form-control', 'min' => '0', 'step' => '0.01', 'aria-describedby' => 'product_weight-help']) !!}
                        <x-ss.field-help for="product_weight">{{ __('Used to work out shipping. Leave blank if your shipping does not depend on weight.') }}</x-ss.field-help>
                      </div>
                      </div>
                    </x-ss.advanced-fields>
                  </div>
                  <div class="col-md-6 col-12 product_price product-weight">
                    {!! Form::label('price', __('Price'), ['class' => 'form-label']) !!}<span class="ss-text-danger">*</span>
                    {!! Form::number('price', null, ['class' => 'form-control', 'min' => '0', 'step' => '0.01']) !!}
                  </div>
                  <div class="col-md-6 col-12 product-weight">
                    {!! Form::label('sale_price', __('Sale Price'), ['class' => 'form-label']) !!}<!--<span class="ss-text-danger">*</span>-->
                    {!! Form::number('sale_price', null, ['class' => 'form-control', 'min' => '0', 'step' => '0.01', 'aria-describedby' => 'sale_price-help']) !!}
                    <x-ss.field-help for="sale_price">{{ __('The discounted price customers pay. It must be lower than the price.') }}</x-ss.field-help>
                  </div>
                 {{-- ANA-006(c). THIS COLUMN IS NOT `product-weight`, AND THAT IS THE WHOLE UI
                      HALF OF THE FIX. Variant mode hides every `product-weight` column, which is
                      right for price and sale price -- a variant product's money lives per
                      variant -- and was wrong for cost, which lives once on the parent row and is
                      what the inventory valuation reads for every variant. The field was hidden
                      from exactly the merchants whose cost it records. The required marker and
                      the `required` attribute are dropped by the variant toggle, because the rule
                      on that branch is `nullable`: see ProductController::update(). --}}
                <div class="col-md-6 col-12 product-cost">
    {!! Form::label('cost_price', __('Cost Price'), ['class' => 'form-label']) !!}
    <span class="ss-text-danger cost-price-required">*</span>
    {!! Form::number('cost_price', null, [
        'class' => 'form-control',
        'id' => 'cost_price',
        'min' => '0',
        'step' => '0.01',
        'required' => true,
        'aria-describedby' => 'cost_price-help',
    ]) !!}
    <x-ss.field-help for="cost_price">{{ __('What the item costs you, and never shown to customers. On a product with variants it applies to every variant.') }}</x-ss.field-help>
</div>
                
                
                </div>
              </div>
              <div class="product-stock-div p-3 pb-0">
                  <h4>{{ __('Product Stock') }}</h4>
                  <div class="row form-group row-gap">
                    @if ($stock_management == 'on')
                      <div class=" col-md-6 col-12">
                        <div class="product-stock-top d-flex ">
                        <div class="form-check form-switch">
                          <input type="hidden" name="track_stock" value="0">
                          <input type="checkbox" class="form-check-input enable_product_stock" name="track_stock"
                            @checked(array_key_exists('track_stock', $ssTpl) && $ssTpl['track_stock'])
                            id="enable_product_stock" value="1">
                          <label class="form-check-label" for="enable_product_stock"></label>
                        </div>
                        {!! Form::label('', __('Stock Management'), ['class' => 'form-label']) !!}
                      </div>
                    </div>
                    @else
                      <div class="col-md-6 col-12 product_stock">
                        {!! Form::label('', __('Stock Management'), ['class' => 'form-label']) !!}<br>
                        <label name="trending" value=""><small>Disabled in <a
                              href="{{ route('setting.index') . '#Brand_Setting ' }}"> store
                              setting</a></small></label>
                      </div>
                    @endif
                  </div>
                  <div class="row row-gap">
                      <div class="col-12 stock_stats">
                        <x-ss.choice-group name="stock_status" :legend="__('Stock Status:')"
                          :hint="__('This is what customers see on the product page. It does not change the quantity you hold.')">
                        <div class="col-mb-9 d-flex flex-wrap row-gap">
                          <div class="form-check form-check-inline">
                            <input class="form-check-input code" type="radio" id="in_stock" value="in_stock"
                              name="stock_status" checked="checked">
                            <label class="form-check-label" for="in_stock">
                              {{ __('In Stock') }}
                            </label>
                          </div>
                          <div class="form-check form-check-inline">
                            <input class="form-check-input code" type="radio" id="out_of_stock" value="out_of_stock"
                              name="stock_status">
                            <label class="form-check-label" for="out_of_stock">
                              {{ __('Out of stock') }}
                            </label>
                          </div>
                          <div class="form-check form-check-inline">
                            <input class="form-check-input code" type="radio" id="on_backorder" value="on_backorder"
                              name="stock_status">
                            <label class="form-check-label" for="on_backorder">
                              {{ __('On Backorder') }}
                            </label>
                          </div>
                        </div>
                        </x-ss.choice-group>
                      </div>
                    </div>
                   </div>
                   <div class="product-stock-top-inner px-3">
                  @if ($stock_management == 'on')
                    <div class="row row-gap" id="options">
                      <div class="col-md-6 col-12 product_stock">
                        {!! Form::label('product_stock', __('Stock'), ['class' => 'form-label']) !!}
                        {!! Form::number('product_stock', null, ['class' => 'form-control productStock']) !!}
                      </div>
                      <div class="col-md-6 col-12">
                        {!! Form::label('low_stock_threshold', __('Low stock threshold'), ['class' => 'form-label']) !!}
                        {!! Form::number('low_stock_threshold', $low_stock_threshold, ['class' => 'form-control', 'min' => '0', 'aria-describedby' => 'low_stock_threshold-help']) !!}
                        <x-ss.field-help for="low_stock_threshold">{{ __('The product list shows Low stock at or below this number. Leave 0 to use the store default.') }}</x-ss.field-help>
                      </div>
                      <div class="col-12 mb-3">
                        {{-- `J58` / `INV-006`: pre-order and ordinary backorder are INDEPENDENT explicit
                             permissions, and that was invisible here. The third sentence says so, because a
                             merchant who switches the PreOrder module's store-level setting on had no way to
                             learn from this form that this per-product choice still governs an ordinary sale.
                             Pinned in source and rendered by PreOrderAndBackorderStayIndependentTest, and
                             carried by ChoiceGuidanceCoverageTest::INSTRUCTIONS for the length and Arabic
                             ratchets. The Arabic of the second sentence used to read the pre-order term for
                             "backorders", which denied the independence outright on the Arabic form. --}}
                        <x-ss.choice-group name="stock_order_status" :legend="__('Allow BackOrders:')"
                          :hint="__('Decide what happens when this product runs out of stock.') . ' ' . __('Allowing backorders means customers can still order and pay for it.') . ' ' . __('Pre-orders are a separate setting. Turning them on does not allow backorders here.')">
                        <div class="form-check m-1">
                          <input type="radio" id="not_allow" value="not_allow" name="stock_order_status"
                            class="form-check-input code" checked="checked">
                          <label class="form-check-label" for="not_allow">{{ __('Do Not Allow') }}</label>
                        </div>
                        <div class="form-check m-1">
                          <input type="radio" id="notify_customer" value="notify_customer" name="stock_order_status"
                            class="form-check-input code">
                          <label class="form-check-label"
                            for="notify_customer">{{ __('Allow, But notify customer') }}</label>
                        </div>
                        <div class="form-check m-1">
                          <input type="radio" id="allow" value="allow" name="stock_order_status"
                            class="form-check-input code">
                          <label class="form-check-label" for="allow">{{ __('Allow') }}</label>
                        </div>
                        </x-ss.choice-group>
                      </div>
                    </div>
                  @endif
                  @stack('addCartQuantityControlFilds')
                    </div>
                    <div class="product-stock-bottom p-3 pb-0 border-top">
                    <div class="col-12">
                    <h5 class="mb-3">{{ __('Main Informations') }}</h5>
                    <div class="card">
                      <div class="card-body ms-2">
                        <div class="row row-gap align-items-center">
                          <div class="col-xl-3 col-lg-6 col-sm-6 col-12">
                            <div class="stock-main-opts align-items-center d-flex">
                            <div class="form-check form-switch">
                              <input type="hidden" name="variant_product" value="0">
                              <input type="checkbox" class="form-check-input enable_product_variant" name="variant_product"
                                id="enable_product_variant" value="1">
                              <label class="form-check-label" for="enable_product_variant"></label>
                            </div>
                            {!! Form::label('enable_product_variant', __('Display Variants'), ['class' => 'form-label']) !!}
                            </div>
                          </div>
                          <div class="col-xl-3 col-lg-6 col-sm-6 col-12">
                          <div class="stock-main-opts align-items-center d-flex">
                            <div class="form-check form-switch">
                              <input type="hidden" name="trending" value="0">
                              <input type="checkbox" class="form-check-input" name="trending" id="trending_product"
                                value="1">
                              <label class="form-check-label" for="trending_product"></label>
                            </div>
                            {!! Form::label('trending_product', __('Trending'), ['class' => 'form-label']) !!}
                          </div>
                              </div>
                          <div class="col-xl-3 col-lg-6 col-sm-6 col-12">
                          <div class="stock-main-opts align-items-center d-flex">
                            <div class="form-check form-switch">
                              <input type="hidden" name="status" value="0">
                              <input type="checkbox" class="form-check-input" name="status" id="status" value="1"
                                @checked(array_key_exists('status', $ssTpl) && $ssTpl['status'])>
                              <label class="form-check-label" for="status"></label>
                            </div>
                            {!! Form::label('status', __('Display Product'), ['class' => 'form-label']) !!}
                              </div>
                          </div>
                          <div class="col-xl-3 col-lg-6 col-sm-6 col-12">
                          <div class="stock-main-opts align-items-center d-flex">
                            <div class="form-check form-switch">
                              <input type="hidden" name="custom_field_status" value="0">
                              <input type="checkbox" class="form-check-input" name="custom_field_status"
                                id="enable_custom_field" value="1">
                              <label class="form-check-label" for="enable_custom_field"></label>
                            </div>
                            {!! Form::label('enable_custom_field', __('Custom  Field'), ['class' => 'form-label']) !!}
                              </div>
                          </div>
                        </div>

                      </div>
                    </div>
                    </div>

                  </div>
                  
                </div>
              </div>
          
            <div class="product-image-sec border rounded mb-4 mt-4">
            <h5 class="mb-3 p-3 border-bottom">{{ __('Product Image') }}</h5>
            <div class="card p-3 pt-0">
              <div class="card-body">
                <div class="row row-gap">
                  <div class="col-12">
                      {{ Form::label('sub_images', __('Upload Product Images'), ['class' => 'form-label f-w-800']) }}<span class="ss-text-danger">*</span>
                        <div class="dropzone dropzone-multiple" data-toggle="dropzone1" data-dropzone-url="http://"
                            data-dropzone-multiple>
                            <!-- Dropzone message with icon -->
                            <div class="dz-message d-flex flex-column mb-2">
                                <img src="{{ asset('assets/images/notification/upload_icon.png') }}" alt="Upload Icon" style="width: 50px; height: 50px; margin:0 auto 10px;">
                                {{-- P2-03-4: this string was hardcoded English and is now translated. --}}
                                <span>{{ __('Drop files here to upload') }}</span>
                                {{-- P2-03-4 / F75: state what the SERVER accepts. `aria-describedby` on the
                                     dropzone points here, so the rules are announced rather than only seen. --}}
                                <span class="ss-upload-hint ss-upload-hint--on-light" id="ss-gallery-upload-hint" data-ss-upload-hint>
                                    @if (!empty($ssUpload['extensions']))
                                        {{ __('Accepted formats') }}: {{ strtoupper(implode(', ', $ssUpload['extensions'])) }}.
                                    @endif
                                    {{ __('Up to :size per file', ['size' => $ssUpload['max_label']]) }}.
                                    {{ __('Up to :total for all files together', ['total' => $ssUpload['request_max_label']]) }}.
                                </span>
                            </div>

                            <div class="fallback">
                                <div class="custom-file">
                                    <input type="file" name="file" id="dropzone-1" class="custom-file-input"
                                          onchange="document.getElementById('dropzone').src = window.URL.createObjectURL(this.files[0])"
                                          multiple>
                                    <img id="dropzone" src="" width="20%" class="mt-2" />
                                    <label class="custom-file-label" for="customFileUpload">{{ __('Choose file') }}</label>
                                </div>
                            </div>

                            <ul class="dz-preview dz-preview-multiple list-group list-group-lg list-group-flush">
                                <li class="list-group-item px-0">
                                    <div class="row align-items-center">
                                        <div class="col-auto">
                                            <div class="avatar">
                                                <img class="rounded" src="" alt="Image placeholder" data-dz-thumbnail>
                                            </div>
                                        </div>
                                        <div class="col">
                                            <h6 class="text-sm mb-1" data-dz-name>...</h6>
                                            <p class="small text-muted mb-0" data-dz-size></p>
                                        </div>
                                        <div class="col-auto">
                                            <a href="#" class="dropdown-item btn-badge" data-dz-remove>
                                                <i class="ti ti-trash"></i>
                                            </a>
                                        </div>
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-12">
                      <label for="cover_image" class="form-label">{{ __('Upload Cover Image') }}</label><span class="ss-text-danger">*</span>
                      {{-- P2-03-4 / F75: `accept` filters the OS picker to what the server will take, so an
                           unsupported file is not chosen in the first place. It is the server's own configured
                           list, verbatim -- narrowing it here would newly block a `pdf` or `csv` that works
                           today. An empty value means nothing is configured, which correctly imposes nothing. --}}
                      <input type="file" name="cover_image" id="cover_image" class="form-control custom-input-file"
                        @if (!empty($ssUpload['accept'])) accept="{{ $ssUpload['accept'] }}" @endif
                        aria-describedby="ss-cover-upload-hint"
                        onchange="document.getElementById('upcoverImg').src = window.URL.createObjectURL(this.files[0]);"
                        multiple>
                      <span class="ss-upload-hint" id="ss-cover-upload-hint" data-ss-upload-hint>
                          @if (!empty($ssUpload['extensions']))
                              {{ __('Accepted formats') }}: {{ strtoupper(implode(', ', $ssUpload['extensions'])) }}.
                          @endif
                          {{ __('Up to :size per file', ['size' => $ssUpload['max_label']]) }}.
                      </span>
                      <img id="upcoverImg" src="" width="20%" class="mt-2" />
                    </div>

                  <div class=" col-12" id="downloadable-product-div">
                      <div class="choose-file">
                        <label for="downloadable_product" class="form-label">{{ __('Downloadable Product') }}</label>
                        {{-- `accept` from UploadLimits, the SAME source the gallery upload already uses: the
                             picker must advertise what the server will actually take. Without it this field
                             offered every file type and the save then refused most of them -- F75's defect
                             shape, one field over. See F190 for what the server's list does NOT contain. --}}
                        <input type="file" class="form-control" name="downloadable_product" id="downloadable_product"
                          {{-- F190: the field's OWN list, from the same config the server validates against.
                               Falls back to the platform list while the F217 gate holds this field off,
                               because that is then what the server really uses. --}}
                          accept="{{ \App\Support\UploadRules::accept('downloadable_product', $ssUpload['accept']) }}"
                          onchange="document.getElementById('downloadable_product').src = window.URL.createObjectURL(this.files[0]);"
                          multiple>
                        <div class="invalid-feedback">{{ __('invalid form file') }}</div>
                      </div>
                  </div>
                  <div class="col-md-6 col-12" id="preview_type">
                    {{ Form::label('preview_type', __('Preview Type'), ['class' => 'form-label']) }}
                    {{ Form::select('preview_type', $preview_type, null, ['class' => 'form-control font-style', 'id' => 'preview_type']) }}
                  </div>
                  <div class=" col-md-6 col-12" id="preview-video-div">
                      <div class="choose-file">
                        <label for="preview_video" class="form-label">{{ __('Preview Video') }}</label>
                        {{-- See the downloadable field above. F190: on a default install this list holds no
                             video format at all, so this field cannot accept the thing it is named for. --}}
                        <input type="file" class="form-control" name="preview_video" id="preview_video"
                          {{-- F190: .mp4,.webm,.mov -- the only types the server accepts here. It used to
                               advertise the platform IMAGE list, so every file the picker offered was
                               refused and the ones that work were not offered. --}}
                          accept="{{ \App\Support\UploadRules::accept('preview_video', $ssUpload['accept']) }}"
                          onchange="document.getElementById('preview_video').src = window.URL.createObjectURL(this.files[0]);"
                          multiple>
                        <div class="invalid-feedback">{{ __('invalid form file') }}</div>
                      </div>
                  </div>

                  <div class=" col-md-6 col-12 ml-auto d-none" id="preview-iframe-div">
                    {{ Form::label('preview_iframe', __('Preview iFrame'), ['class' => 'form-label']) }}
                    {{ Form::textarea('preview_iframe', null, ['class' => 'form-control font-style', 'rows' => 2]) }}
                  </div>

                  <div class=" col-md-6 col-12" id="video_url_div">
                    {{ Form::label('video_url', __('Video URL'), ['class' => 'form-label']) }}
                    {{ Form::text('video_url', null, ['class' => 'form-control font-style']) }}
                  </div>
                </div>
              </div>

          
            </div>
          </div> 
          <div class="card border">
                <div class="card-body p-3 pb-0 ">
                  <div class="row row-gap">
                    <div class="col-md-12">
                      {!! Form::label('attribute_id', __('Product Attribute'), ['class' => 'form-label']) !!}
                      {!! Form::select('attribute_id[]', $ProductAttribute, null, [
                          'class' => 'form-control attribute_option attribute_option_data',
                          'multiple' => 'multiple',
                          'data-role' => 'tagsinput',
                          'id' => 'attribute_id',
                      ]) !!}
                      <small>{{ __('Choose Existing Attribute') }}</small>
                    </div>
                    <div class="attribute_options" id="attribute_options">
                    </div>
                    <div class="attribute_combination" id="attribute_combination">
                    </div>
                  </div>
                </div>
              </div> 
             
        </div>
        
        <div class="col-lg-5 col-12">
          <div class="product-info-right border mb-4 rounded">
            <h5 class="mb-0 p-3 border-bottom">{{ __('About product') }}</h5>
            <div class="card p-3 pb-0">
              <div class="card-body">
                <div class="form-group">
                  {{ Form::label('description', __('Product Description'), ['class' => 'form-label']) }}
                  {{ Form::textarea('description', null, ['class' => 'form-control  summernote-simple-product', 'rows' => 1, 'placeholder' => __('Product Description'), 'id' => 'description']) }}
                </div>
                <div class="form-group">
                  {{ Form::label('specification', __('Product Specification'), ['class' => 'form-label']) }}
                  {{ Form::textarea('specification', null, ['class' => 'form-control  summernote-simple-product', 'rows' => 1, 'placeholder' => __('Product Specification'), 'id' => 'specification']) }}
                </div>
                <div class="form-group">
                  {{ Form::label('detail', __('Product Details'), ['class' => 'form-label']) }}
                  {{ Form::textarea('detail', null, ['class' => 'form-control  summernote-simple-product', 'rows' => 1, 'placeholder' => __('Product Details'), 'id' => 'detail']) }}
                </div>
              </div>
            </div>
          </div>
          <div class="product-price-info border rounded mb-4" style="display: none" id="custom_value">
            <div class="price-info-title p-3 border-bottom d-flex align-items-center  justify-content-between">
                <h5 class="mb-0">{{__('Custom Field')}}</h5>
                <a href="javascript:;" data-repeater-create class="custom_field_repeater btn-badge btn-sm btn btn-light-primary">
                        <i class="ti ti-plus"></i>
                      </a>
            </div>
            <div class="card-body p-3">
                  <div id="custom_field_repeater_basic">
                    <!--begin::Form group-->
                      <div data-repeater-list="custom_field_repeater_basic">
                        <div data-repeater-item>
                          <div class="row">
                            <div class="col-md-6">
                              {!! Form::label('custom_field', __('Field'), ['class' => 'form-label']) !!}
                              {!! Form::text('custom_field', null, ['class' => 'form-control', 'placeholder' => __('Enter Custom Field')]) !!}
                            </div>
                            <div class="col-md-5">
                              {!! Form::label('answer', __('Value'), ['class' => 'form-label']) !!}
                              {!! Form::text('custom_value', null, ['id' => 'answer', 'rows' => 2, 'class' => 'form-control','placeholder' => __('Enter Custom Value')]) !!}

                            </div>
                            <div class="col-md-1">
                              <label></label>
                              <a href="javascript:;" data-repeater-delete class="btn field-trash-btn btn-sm btn-light-danger mt-3 mt-md-8 btn-badge"  data-bs-toggle="tooltip" title="{{__('Delete')}}" aria-label="{{__('Delete')}}">
                                  <i class="ti ti-trash"></i>
                              </a>
                            </div>
                          </div>
                        </div>
                      </div>
                      {{-- `J61` / `PRD-002`: the product-template region. Renders NOTHING while the
                           owner-supplied business-type allowlist is empty, which is its shipped state.
                           See the partial's own note and BusinessTypeTemplateSurfaceTest. --}}
                      @include('product.partials.business-type-template')
                      @stack('CustomFieldsView')
                    <!--end::Form group-->

                    <!--begin::Form group-->
                    <!-- <div class="form-group mt-2 mb-0">
                      <a href="javascript:;" data-repeater-create class="btn-badge btn-sm btn btn-light-primary">
                        <i class="ti ti-plus"></i>
                      </a>
                    </div> -->
                    <!--end::Form group-->
                  </div>
            </div>
          </div>
          @stack('addsizeguidefields')
          @stack('addwholesalefields')
          @stack('ProductPageSetting')
        </div>
        
        <!-- <div class="col-12"> -->
          <!-- <div class="row"> -->
            <!-- <div class="col-md-6 col-12"> -->
              
            <!-- </div> -->
           
           
          <!-- </div> -->
        <!-- </div> -->
      </div>
    </div>
  </div>


  {{--
      P2-03-3 -- STICKY SAVE.

      MEASURED, not assumed. The only Save on this screen is `#submit-all`, an anchor in the page
      header OUTSIDE this form. Scrolled to the bottom of the create form it sits at

          1440px   page 2172px, viewport 900   ->  Save at y = -1175   off-screen
           390px   page 4161px, viewport 900   ->  Save at y = -3131   off-screen

      so a merchant who has just filled the form cannot see or reach it without scrolling back to
      the top -- over three thousand pixels on a phone.

      THIS BUTTON DOES NOT SUBMIT. `create.blade.php` binds ~120 lines of FormData assembly to
      `#submit-all`'s click, and a second handler would be a second submit path to keep in step.
      `data-ss-click-proxy` clicks the existing control instead, so there is exactly one
      implementation and a change to it reaches both controls.
  --}}
  <x-ss.actionbar :label="__('Save or discard your changes')">
    {{-- P2.5-WAVE-33. This was `class="btn btn-primary ss-btn"` -- Bootstrap's variant beside the
         design system's BASE, with no `ss-btn--primary`. `.ss-btn` is an explicit reset that
         declares `background: transparent`, and store-syria-ds.css loads LAST of the five admin
         sheets, so it wiped `.btn-primary`'s fill while `.btn-primary`'s white `color` survived.
         The action bar is `--ss-surface`: #ffffff light, #262b33 dark. MEASURED at 1440x1000:

             light   "Save"  #ffffff on #ffffff  = 1.00:1   <- the SAVE action, invisible
             dark    "Save"  #ffffff on #262b33  = 14.23:1

         Legible in one theme and absent in the other is why this survived a stylesheet read.
         `.btn btn-primary` are dropped rather than kept: `.ss-btn`'s own comment says it must not
         inherit Bootstrap's button metrics, the JS hook here is the attribute
         `[data-ss-click-proxy]` and not `.btn`, and the other ~236 `.ss-btn` renderings in the
         tree carry no `.btn`. --}}
    <a href="#" class="ss-btn ss-btn--primary"
       data-ss-click-proxy="#submit-all"
       data-title="{{ __('Create Product') }}">
      <i class="ti ti-device-floppy" aria-hidden="true"></i>
      <span class="ms-2 me-2">{{ __('Save') }}</span>
    </a>
  </x-ss.actionbar>

  {!! Form::close() !!}
@endsection

@push('custom-script')
  <script src="{{ asset('js/jquery-ui.min.js') }}"></script>
  <script src="{{ asset('js/repeater.js') }}"></script>


  <script>
    $(document).ready(function() {
      // tag
      $('.select2').select2({
        tags: true,
        createTag: function(params) {
          var term = $.trim(params.term);
          if (term === '') {
            return null;
          }
          return {
            id: term,
            text: term,
            newTag: true
          };
        }
      });

      var link = $('.slug').val();
      var focusOutCalled = false;

      // permalink
      $('.name').on('focusout', function() {
        var nameval = $(this).val();
        if (!focusOutCalled) {
          $.ajax({
            url: "{{ route('get.slug') }}",
            type: 'POST',
            data: {
              'value': nameval
            },
            dataType: 'json',
            success: function(response) {
              $('#loader').fadeOut();
              $('.slug').val(response.result);
              $('.parmalink').show();
              focusOutCalled = true;
            },
            error: function(error) {
              $('#loader').fadeOut();
            }
          });
        }


      });

      //stock
      $('#options').hide();
      $('.stock_stats').show();
      $(document).on("change", "#enable_product_stock", function() {
        $('#options').prop('checked', false);
        if ($(this).prop('checked')) {
          $('.stock_stats').hide();
          $('#options').show();
        } else {
          $('.stock_stats').show();
          $('#options').hide();
        }

      });

      // prview video
      $("#preview_type").change(function() {
        $(this).find("option:selected").each(function() {
          var optionValue = $(this).attr("value");
          if (optionValue == 'Video Url') {

            $('#video_url_div').removeClass('d-none');
            $('#video_url_div').addClass('d-block');

            $('#preview-iframe-div').addClass('d-none');
            $('#preview-iframe-div').removeClass('d-block');

            $('#preview-video-div').addClass('d-none');
            $('#preview-video-div').removeClass('d-block');

          } else if (optionValue == 'iFrame') {
            $('#video_url_div').addClass('d-none');
            $('#video_url_div').removeClass('d-block');

            $('#preview-iframe-div').removeClass('d-none');
            $('#preview-iframe-div').addClass('d-block');

            $('#preview-video-div').addClass('d-none');
            $('#preview-video-div').removeClass('d-block');

          } else if (optionValue == 'Video File') {

            $('#video_url_div').addClass('d-none');
            $('#video_url_div').removeClass('d-block');

            $('#preview-iframe-div').addClass('d-none');
            $('#preview-iframe-div').removeClass('d-block');

            $('#preview-video-div').removeClass('d-none');
            $('#preview-video-div').addClass('d-block');
          }
        });
      }).change();
    });
    $(document).on("change", "#enable_custom_field", function() {
      $('#custom_value').hide();
      $('.custom_field').hide();
      if ($(this).prop('checked') == true) {
        $('#custom_value').show();
        $('.custom_field').show();
      }
    });
    
    $('#custom_field_repeater_basic').repeater({
                initEmpty: false,
                defaultValues: {
                    'text-input': 'foo'
                },
                show: function () {
                    $(this).slideDown();
                },
                hide: function (deleteElement) {
                    // Check if there is more than one field before allowing deletion
                    if ($('#custom_field_repeater_basic [data-repeater-item]').length > 1) {
                        $(this).slideUp(deleteElement);
                    } else {
                        // Show an error message if attempting to delete the last field
                        show_toastr('Error', 'At least one field is required.', 'error');
                    }
                }
        });

        // Manually add a new item when the "Add More" button is clicked
        $('.custom_field_repeater').on('click', function (e) {
                e.preventDefault();

                // Clone the last repeater item, clear its values, and append it to the repeater list
                var $repeaterList = $('#custom_field_repeater_basic [data-repeater-list]');
                var $items = $repeaterList.children();
                var index = $items.length;

                // Clone the last item
                var $newItem = $items.last().clone();

                // Clear input values and update name attributes with new index
                $newItem.find('input, select, textarea').each(function () {
                    var $input = $(this);

                    // Clear the value
                    $input.val('');

                    // Update the name attribute
                    var name = $input.attr('name');
                    if (name) {
                        // Replace the index inside square brackets
                        var updatedName = name.replace(/\[\d+\]/, '[' + index + ']');
                        $input.attr('name', updatedName);
                    }
                });
                // Append the new item to the repeater list
                $repeaterList.append($newItem);
            });
        $('.deleteRecord').on('click', function() {
            var id = $(this).data("id");
            $.ajax({

                url: '{{ route('products.file.detele', '__product_id') }}'.replace('__product_id', id),
                type: 'DELETE',
                data: {
                    id: id,
                },
                success: function(data) {
                    $('#loader').fadeOut();
                    $('.delete_img_' + id).hide();
                    if (data.success) {
                        show_toastr('success', data.success, 'success');
                    }
                }

            });
        });
  </script>


  <script>
    // display variant hide show
    $(document).on("change", "#enable_product_variant", function() {
      $('.product-price-div').show();
      $('.product-stock-div').show();
      $('.product-weight').show();
      $('.cost-price-required').show();                 // ANA-006(c)
      $('#cost_price').attr('required', 'required');     // ANA-006(c)
      $('#use_for_variation').addClass("d-none");
      $('.product_price input').prop('readOnly', false);
      $('.product_discount_amount input').prop('readOnly', false);
      $('.product_discount_type input').prop('readOnly', false);
      $('.attribute_options_datas').hide();

      if ($(this).prop('checked') == true) {
        $('.product-price-div').hide();
        $('.product-stock-div').hide();
        $('.product-weight').hide();
        // ANA-006(c). The cost column is `product-cost` and stays visible; only the asterisk and
        // the `required` attribute go, because the variant rule is `nullable`.
        $('.cost-price-required').hide();
        $('#cost_price').removeAttr('required');
        $("#use_for_variation").removeClass("d-none");
        $('.product_price input').prop('readOnly', true);
        $('.product_discount_amount input').prop('readOnly', true);
        $('.product_discount_type input').prop('readOnly', true);
        $('.attribute_options_datas').show();

      }
    });



    $(document).on('change', '#attribute_id', function() {
      $('#attribute_options').html("<h3 class='d-none'>Variation</h3>");
      var selectedOptions = $("#attribute_id option:selected");
      selectedOptions.each(function() {
        var optionValue = $(this).val();
        var optionText = $(this).text();

        add_more_choice_option(optionValue, optionText);

        var attribute_id = optionValue;

        $.ajax({
          url: '{{ route('products.attribute_option') }}',
          type: 'POST',
          data: {
            "attribute_id": attribute_id,
            "_token": "{{ csrf_token() }}",
          },
          success: function(data) {
            $('#loader').fadeOut();
            $('.attribute').empty();
            $.each(data, function(key, value) {
              $('.attribute_options_datas').empty();

              $(".attribute").append($('<option class="option-item">').val(key).text(value)); // P1-SEC-80: an attribute option's name is text
            });

            var multipleCancelButton = new Choices('#attribute' + attribute_id, {
              removeItemButton: true,
            });
          }
        });
      });
    });



    function update_attribute() {
      var variant_val = $('.attribute option:selected')
        .toArray().map(item => item.text).join();
      if (variant_val == '') {
        return;
      }
      $.ajax({
        type: "POST",
        url: '{{ route('products.attribute_combination') }}',
        data: $('#choice_form').serialize() + '&_token=' + $('meta[name="csrf-token"]').attr('content'),
        success: function(data) {
          $('#loader').fadeOut();
          $('#attribute_combination').html(data);
          if (data.length > 1) {
            $('#quantity').hide();
          } else {
            $('#quantity').show();
          }


        }
      });
    }
    $(document).on("change", ".attribute_option_data", function() {
      var inputValue = $('.attribute_option_data').val();
      if (inputValue != []) {
        var b = $('.attribute_option_data').closest('.parent-clase').find('.input-options');
        var enableVariationValue = b.data('enable-variation');
        var dataid = b.attr('data-id');
        $('.enable_variation_' + dataid).on('change', function() {
          if ($('.enable_variation_' + dataid).prop('checked') == true) {
            $('.attribute_combination').show();
            update_attribute();
          } else {
            $('.attribute_options_datas').empty();
          }
        });
        if ($('.enable_variation_' + dataid).prop('checked') != true) {
          $('.attribute_options_datas').empty();
        }

      }
    });

    $(document).on("change", "#enable_product_variant", function() {
      if ($(this).prop('checked') == true) {

        $(document).on('change', '.attribute', function() {
          var b = $(this).closest('.parent-clase').find('.input-options');
          var enableVariationValue = b.data('enable-variation');
          var dataid = b.attr('data-id');
          if ($('.enable_variation_' + dataid).prop('checked') == true) {
            update_attribute();
          }
        });
        var b = $(this).closest('.parent-clase').find('.input-options');
        var enableVariationValue = b.data('enable-variation');
        var dataid = b.attr('data-id');
        if ($('.enable_variation_' + dataid).prop('checked') == true) {
          update_attribute();
        }
      }
    });

    $(document).on('change', '#attribute_id', function() {
      $('#attribute_options').html("<h3 class='d-none'>Variation</h3>");
      $.each($("#attribute_id option:selected"), function() {
        add_more_choice_option($(this).val(), $(this).text());
      });
    });
  </script>

  {{-- Dropzones  --}}
  <script>
    var Dropzones = function() {
      var e = $('[data-toggle="dropzone1"]'),
        t = $(".dz-preview");

      var CSRF_TOKEN = $('meta[name="csrf-token"]').attr('content');
      e.length && (Dropzone.autoDiscover = !1, e.each(function() {
        var e, a, n, o, i;
        e = $(this), a = void 0 !== e.data("dropzone-multiple"), n = e.find(t), o = void 0, i = {
          url: "{{ route('product.store') }}",
          headers: {
            'x-csrf-token': CSRF_TOKEN,
          },
          thumbnailWidth: null,
          thumbnailHeight: null,
          previewsContainer: n.get(0),
          previewTemplate: n.html(),
          maxFiles: 10,
          parallelUploads: 10,
          /* P2-03-4 / F75. maxFilesize is MEGABYTES in Dropzone and its default is 256, which was
             128x the real per-file ceiling. addRemoveLinks lets a merchant take a queued file back
             out -- before this there was no way to undo a mistaken drop except reloading the page
             and losing the rest of the form. */
          maxFilesize: {{ max(1, (int) round($ssUpload['max_kb'] / 1024)) }},
          addRemoveLinks: true,
          dictRemoveFile: @json(__('Remove')),
          dictFileTooBig: @json(__('That file is too large. The maximum is :max.', ['max' => $ssUpload['max_label']])),
          dictInvalidFileType: @json(__('That file type is not accepted.')),
          autoProcessQueue: false,
          uploadMultiple: true,
          /* P2-03-4 / F75. WAS `a ? null : "image/*"`, and this element carries
             `data-dropzone-multiple`, so it took the `null` branch and accepted ANY file type while
             the server refuses everything outside its configured list. Now both branches advertise
             the server's own list; the fallback keeps the original intent when nothing is set. */
          acceptedFiles: @json($ssUpload['accept'] !== '' ? $ssUpload['accept'] : 'image/*'),
          success: function(file, response) {
            if (response.flag == "success") {
              show_toastr('success', response.msg, 'success');
              window.location.href = "{{ route('product.create') }}";
            } else {
              show_toastr('Error', response.msg, 'error');
            }
          },
          error: function(file, response) {
            // Dropzones.removeFile(file);
            if (response.error) {
              show_toastr('Error', response.error, 'error');
            } else {
              show_toastr('Error', response, 'error');
            }
          },
          init: function() {
            var myDropzone = this;

            this.on("addedfile", function(e) {
              !a && o && this.removeFile(o), o = e
            })
          }
        }, n.html(""), e.dropzone(i)
      }))
    }()

    /* RE-ENTRANCY IS GUARDED BY `ssSaveInFlight`, NOT by `disabled`. `#submit-all` is an
       `<a href="#">` (line 17), and the `disabled` CONTENT ATTRIBUTE IS NOT DEFINED FOR AN
       ANCHOR -- nothing reads it. The jQuery handler below still fires on every click, and the
       sticky action-bar Save reaches this same handler through `data-ss-click-proxy`, which
       `StoreSyriaDS.wireClickProxy()` serves with an unconditional `target.click()` and no
       disabled or aria-disabled test. Measured: the attribute is written at seven sites in this
       file and read at none. Nothing downstream de-duplicates either -- `ProductController`'s
       store rules carry no `unique` on name/slug/sku, `Product::slugs()` appends `-1` on
       collision, and `products.slug` has no unique index -- so a second click persists a second
       product, re-uploads the cover image and gallery, and is charged again against the tenant's
       storage limit. Same latch and same reasoning as product/edit.blade.php. */
    var ssSaveInFlight = false;

    $('#submit-all').on('click', function() {
      if (ssSaveInFlight) { return; }

      $('#submit-all').attr('disabled', true);
      var fd = new FormData();

      var file = document.getElementById('cover_image').files[0];
      var preview_video = document.getElementById('preview_video').files[0];

      var downloadable_product = document.getElementById('downloadable_product').files[0];
      var inputs = $(".downloadable_product_variant");
      var downloadable_product_variant = [];
      for (var i = 0; i < inputs.length; i++) {
        var files = $(inputs[i]).prop('files');
        var dataValue = $(inputs[i]).data('value');
        downloadable_product_variant.push({
          key: dataValue,
          file: files
        });
        if (files && files.length > 0) {
          for (var j = 0; j < files.length; j++) {
            fd.append(dataValue, files[j]);
          }
        }
      }
      // Append Summernote content to FormData
      fd.append('description', $('#description').summernote('code'));
      fd.append('specification', $('#specification').summernote('code'));
      fd.append('detail', $('#detail').summernote('code'));
      if (file) {
        fd.append('cover_image', file);
      }
      if (preview_video) {
        fd.append('preview_video', preview_video);
      }
      if (downloadable_product) {
        fd.append('downloadable_product', downloadable_product);
      }



      var files = $('[data-toggle="dropzone1"]').get(0).dropzone.getAcceptedFiles();
      $.each(files, function(key, file) {
        fd.append('product_image[' + key + ']', $('[data-toggle="dropzone1"]')[0].dropzone
          .getAcceptedFiles()[key]); // attach dropzone image element
      });

      var other_data = $('#choice_form').serializeArray();

      $.each(other_data, function(key, input) {
        fd.append(input.name, input.value);
      });

      var checkCartQuantityModule = "{{ module_is_active('CartQuantityControl') ? 'yes' : 'no' }}";

      if (checkCartQuantityModule == 'yes') {

        var cartQuantityValidationCheck = $(".cartQuantityValidationCheck").val();
        if (cartQuantityValidationCheck == 'false') {
          show_toastr('Error', 'Please correct the error message before submitting the form.');
          return false;
        } else {
          /* THE LATCH IS SET WHERE THE REQUEST IS ISSUED, NOT AT THE TOP OF THE HANDLER, AND
             THAT IS A FIX RATHER THAN A STYLE CHOICE. Three exits sit between the entry check
             and this request: the `return false` just above, and two unguarded dereferences that
             can throw -- `document.getElementById('cover_image').files[0]` and the dropzone's
             `getAcceptedFiles()`. Setting the latch early leaves every one of them wedged at
             true for the life of the page, and Save then looks alive and does nothing, because
             the disabled attribute on an anchor has never had an effect. Everything between the
             check and here is synchronous, so no second click can interleave and the guard loses
             nothing by being set later.

             The scrim is raised here too: the four response callbacks below already called
             `fadeOut()` and nothing ever showed it, so during a multipart upload the merchant had
             no feedback at all -- which is what makes the second click natural. `.css` and not
             `.fadeIn()`, because jQuery restores a div's default block display, which beats the
             flex the loader wrapper needs for its spinner to centre. loader.css and its RTL twin
             are linked per direction by the layout, so there is no stylesheet edit here. */
          ssSaveInFlight = true;
          $('#loader').css('display', 'flex');

          $.ajax({
            url: "{{ route('product.store') }}",
            headers: {
              'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            },
            data: fd,
            contentType: false,
            processData: false,
            type: 'POST',
            success: function(data) {
              ssSaveInFlight = false;
              $('#loader').fadeOut();
              if (data.flag == "success") {
                $('#submit-all').attr('disabled', true);
                /* RE-SET ACROSS THE NAVIGATION, deliberately unlike product/edit.blade.php, which clears
                   once at the top of `success` and leaves it clear. This branch navigates, and a click
                   landing in that window posts a SECOND create -- the duplicate this guard exists for.
                   `#submit-all` is a focusable anchor, so Enter reaches the handler even under the scrim.
                   Nothing between the top-of-callback clear and this line yields to the event loop. The
                   clear still happens first so that a throw in show_toastr or applyFormErrors on the
                   failure path below can never leave Save permanently dead. */
                ssSaveInFlight = true;

                /* P2-03-4 / F75. THE SUCCESS BRANCH NAVIGATES IMMEDIATELY AND SHOWED `data.msg`
                   NOWHERE, so the server's own warning -- "These images were not uploaded: ..." --
                   was appended to a message nothing displayed. Measured: a refused gallery image
                   produced no toast and no text on either page.
                   `edit.blade.php` already solved this by handing the message to
                   `product/index.blade.php` through localStorage (`success_msg`, read at
                   index.blade.php:67 and list.blade.php:169), so the same mechanism is used here
                   rather than a second one invented beside it. */
                try { localStorage.setItem('success_msg', data.msg); } catch (e) { /* private mode */ }

                /* A SAVE IS NOT A LOSS OF WORK, and the DS dirty tracker cannot know that here: it clears
                   `data-ss-dirty` only on the form's `submit` event, which this editor never fires -- it
                   posts a hand-built FormData by ajax. So the DS `beforeunload` armed the browser's
                   leave-site dialog on EVERY successful create, while loader.js raised the full-viewport
                   scrim on the same event with nothing left to lower it. A merchant who answered "stay" --
                   the natural answer, having been shown no confirmation -- was left on a bricked page whose
                   product already existed. Clearing the flag makes this navigation really end the page. */
                $('#choice_form').attr('data-ss-dirty', 'false');

                window.location.href = "{{ route('product.index') }}" + '?id=1';

              } else {
                show_toastr('Error', data.msg, 'error');
                /* F70. The toast says WHAT is wrong; this says WHERE. It marks each failed
                   field, writes the message beside it, OPENS the collapsed section the field
                   lives in, and builds the summary -- none of which the server-rendered
                   path could do, because this save never re-renders the page.
                   The strings are passed in because store-syria-ds.js has no translator;
                   omit them and an Arabic merchant reads English. */
                if (window.StoreSyriaDS && data.errors) {
                    StoreSyriaDS.applyFormErrors(data.errors, {
                        form: '#choice_form',
                        needsAttentionText: @json(__('Needs attention')),
                        titleText: @json(__('Please correct the highlighted fields'))
                    });
                }
                $('#submit-all').attr('disabled', false);
              }
            },
            error: function(data) {
              ssSaveInFlight = false;
              $('#loader').fadeOut();
              $('#submit-all').attr('disabled', false);
              // Dropzones.removeFile(file);
              if (data.error) {
                show_toastr('Error', data.error, 'error');
              } else {
                show_toastr('Error', data, 'error');
              }
            },
          });
        }
      } else {
        /* The default branch -- the one that runs when CartQuantityControl is not enabled, i.e.
           the ordinary case. Same latch-at-the-request-site reasoning as the branch above. */
        ssSaveInFlight = true;
        $('#loader').css('display', 'flex');

        $.ajax({
          url: "{{ route('product.store') }}",
          headers: {
            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
          },
          data: fd,
          contentType: false,
          processData: false,
          type: 'POST',
          success: function(data) {
            ssSaveInFlight = false;
            $('#loader').fadeOut();
            if (data.flag == "success") {
              $('#submit-all').attr('disabled', true);
              /* RE-SET ACROSS THE NAVIGATION, deliberately unlike product/edit.blade.php, which clears
                 once at the top of `success` and leaves it clear. This branch navigates, and a click
                 landing in that window posts a SECOND create -- the duplicate this guard exists for.
                 `#submit-all` is a focusable anchor, so Enter reaches the handler even under the scrim.
                 Nothing between the top-of-callback clear and this line yields to the event loop. The
                 clear still happens first so that a throw in show_toastr or applyFormErrors on the
                 failure path below can never leave Save permanently dead. */
              ssSaveInFlight = true;
              

              /* P2-03-4 / F75. THE DEFAULT SAVE PATH. There are TWO near-identical AJAX calls
                 here, chosen by `module_is_active('CartQuantityControl')`, and THIS is the `else`
                 -- the one that runs when that module is not enabled, which is the ordinary case.
                 The first version of this fix patched only the other one and measured nothing:
                 the server's warning was in the response (asserted separately as B1) and the
                 merchant still saw no toast, because this branch navigated away without
                 displaying `data.msg` at all.
                 `edit.blade.php` had the same pair and the pre-existing `success_msg` write was
                 likewise on the module-only branch, so by default an edit save showed the
                 merchant nothing either. Both defaults now carry the message. */
              try { localStorage.setItem('success_msg', data.msg); } catch (e) { /* private mode */ }
              /* A SAVE IS NOT A LOSS OF WORK, and the DS dirty tracker cannot know that here: it clears
                 `data-ss-dirty` only on the form's `submit` event, which this editor never fires -- it
                 posts a hand-built FormData by ajax. So the DS `beforeunload` armed the browser's
                 leave-site dialog on EVERY successful create, while loader.js raised the full-viewport
                 scrim on the same event with nothing left to lower it. A merchant who answered "stay" --
                 the natural answer, having been shown no confirmation -- was left on a bricked page whose
                 product already existed. Clearing the flag makes this navigation really end the page. */
              $('#choice_form').attr('data-ss-dirty', 'false');

              window.location.href = "{{ route('product.index') }}" + '?id=1';

            } else {
              show_toastr('Error', data.msg, 'error');
              /* F70. The toast says WHAT is wrong; this says WHERE. It marks each failed
                 field, writes the message beside it, OPENS the collapsed section the field
                 lives in, and builds the summary -- none of which the server-rendered
                 path could do, because this save never re-renders the page.
                 The strings are passed in because store-syria-ds.js has no translator;
                 omit them and an Arabic merchant reads English. */
              if (window.StoreSyriaDS && data.errors) {
                  StoreSyriaDS.applyFormErrors(data.errors, {
                      form: '#choice_form',
                      needsAttentionText: @json(__('Needs attention')),
                      titleText: @json(__('Please correct the highlighted fields'))
                  });
              }
              $('#submit-all').attr('disabled', false);
            }
          },
          error: function(data) {
            ssSaveInFlight = false;
            $('#loader').fadeOut();
            $('#submit-all').attr('disabled', false);
            // Dropzones.removeFile(file);
            if (data.error) {
              show_toastr('Error', data.error, 'error');
            } else {
              show_toastr('Error', data, 'error');
            }
          },
        });
      }

    });
  </script>
@endpush