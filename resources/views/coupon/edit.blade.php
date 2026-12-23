{{Form::model($coupon, array('route' => array('coupon.update', $coupon->id), 'method' => 'PUT', 'enctype' => 'multipart/form-data')) }}

@if (isset(auth()->user()->currentPlan) && auth()->user()->currentPlan->enable_chatgpt == 'on')
<div class="d-flex justify-content-end mb-1">
    <a href="#" class="btn btn-primary me-2 ai-btn btn-badge" data-size="lg" data-ss-panel-open="ai-generate" data-ss-panel-url="{{ route('generate',['coupan']) }}" data-bs-toggle="tooltip" data-bs-placement="top" title="{{ __('Generate') }}" data-title="{{ __('Generate Content With AI') }}">
        <i class="ti ti-wand"></i> {{ __('Generate with AI') }}
    </a>
</div>
@endif
<div class="row">
    <div class="form-group col-md-12">
        {{ Form::label('coupon_name', __('Name'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
        {{ Form::text('coupon_name', null, ['class' => 'form-control font-style', 'required' => 'required']) }}
    </div>

    <div class="form-group col-md-12">
        {{-- `for="category"` because the select's explicit `'id' => 'category'` wins in
             getIdAttribute(); ten JS references depend on it. --}}
        {!! Form::label('category', __('Type'), ['class' => 'form-label']) !!}
        {!! Form::select('coupon_type', ['percentage' => __('Percentage'), 'flat' => __('Flat'), 'fixed product discount' => __('Fixed product discount')], null, ['class' => 'form-control','id' => 'category']) !!}
    </div>
    <div class="form-group col-md-6 format">
        {!! Form::label('applied_product', __('Products'), ['class' => 'form-label']) !!}
        {!! Form::select('applied_product[]', $product, $applied_product, ['class' => 'form-control select2','id' => 'applied_product', 'multiple','data-role'=>'tagsinput']) !!}
    </div>

    <div class="form-group col-md-6 format">
        {!! Form::label('exclude_product', __('Exclude products'), ['class' => 'form-label']) !!}
        {!! Form::select('exclude_product[]', $product, $exclude_product, ['class' => 'form-control select2','id' => 'exclude_product', 'multiple','data-role'=>'tagsinput']) !!}
    </div>

    <div class="form-group col-md-6 format">
        {!! Form::label('applied_categories', __('Product categories'), ['class' => 'form-label']) !!}
        {!! Form::select('applied_categories[]', $category, $applied_categories,['class' => 'form-control select2','id' => 'applied_categories', 'multiple','data-role'=>'tagsinput']) !!}
    </div>
    <div class="form-group col-md-6 format">
        {!! Form::label('exclude_categories', __('Exclude categories'), ['class' => 'form-label']) !!}
        {!! Form::select('exclude_categories[]', $category, $exclude_categories,['class' => 'form-control select2','id' => 'exclude_categories', 'multiple','data-role'=>'tagsinput']) !!}
    </div>
    <div class="form-group col-md-6">
        {{-- P02-D9 / P02-I2 -- THE HELP STATES THE SERVER'S RULE, AND THE SERVER AND THIS VIEW'S
             OWN JAVASCRIPT DO NOT AGREE ON THE BOUNDARY. `CouponController::store()` refuses when
             `$discountAmount >= $minimumSpend` for any non-percentage type; the script at the foot
             of this file prevents submission only when `discountAmount > minimumSpend`. So a
             discount EQUAL to the minimum spend passes the client check and is refused by the
             server with `Discount amount is bigger than Minimum spend`. The sentence says "below",
             which is the server's rule, because the server is what decides. The `min`/`max` of
             1..100 the script toggles is the percentage case and was stated nowhere either. --}}
        {{ Form::label('discount_amount', __('Discount'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
        {{ Form::number('discount_amount', null, ['class' => 'form-control discount_amount', 'required' => 'required', 'min' => '1', 'max' => '100', 'step' => '0.01', 'aria-describedby' => 'discount_amount-help']) }}
        <x-ss.field-help for="discount_amount">{{ __('For Percentage this is a share of the order between 1 and 100. For the other types it is an amount: it may equal the minimum spend but must stay below the maximum spend.') }}</x-ss.field-help>
    </div>
    <div class="form-group col-md-6">
        {{-- P02-D9 / P02-I2 -- three numeric limits sit in this column (`coupon_limit`,
             `coupon_limit_user`, `coupon_limit_x_item`) and on the EDIT screen this one is
             labelled just `Limit`. The label cannot say which of the three counts what. --}}
        {{ Form::label('coupon_limit', __('Limit'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
        {{ Form::number('coupon_limit', null, ['class' => 'form-control', 'min' => '1', 'required' => 'required', 'aria-describedby' => 'coupon_limit-help']) }}
        <x-ss.field-help for="coupon_limit">{{ __('How many times this coupon may be used in total, by everyone together. The next field limits one customer.') }}</x-ss.field-help>
    </div>
    <div class="form-group col-md-6 format">
        {{ Form::label('coupon_limit_x_item', __('Limit usage to X items'), ['class' => 'form-label']) }}
        {{ Form::number('coupon_limit_x_item', null, ['class' => 'form-control', 'min' => '1']) }}
    </div>
    <div class="form-group col-md-6">
        {{-- P02-D9 / P02-I2 -- a date field whose meaning (inclusive last day, not first
             day refused) is not in its label. --}}
        {{ Form::label('coupon_expiry_date', __('Expiry Date'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
        {{ Form::date('coupon_expiry_date', null, ['class' => 'form-control', 'required' => 'required', 'placeholder' => __('Select Date'), 'aria-describedby' => 'coupon_expiry_date-help']) }}
        <x-ss.field-help for="coupon_expiry_date">{{ __('The last day the coupon works. Customers cannot use it after this date.') }}</x-ss.field-help>
    </div>
    <div class="form-group">
    {{-- GAP-060 / WS I4 + I5. THE FIELDSET PATTERN, not the single-field one, and the product
         editor's own component makes the distinction: the thing being described is the SET, and a
         description hung off one radio is announced only when a reader happens to land on it.

         WHAT WAS HERE: two radios in a bare `<div class="d-flex radio-check">` with NO group name
         of any kind -- no legend, no label, not even an empty one. A screen reader announced
         "Manual, radio button 1 of 2" with nothing to say what was being chosen, and nothing on
         the screen said what either option does.

         `name="coupon_code_mode"` IS THE GROUP'S identifier, NOT the radios'. The inputs keep
         `name="icon-input"`, which is what gets posted; the component uses its `name` prop only
         for `data-ss-choicegroup` and the instruction's id. Renaming the radios would be a
         functional change for a cosmetic reason.

         THE LEGEND IS DELIBERATELY NOT "Coupon Code": that is the LABEL of the text input directly
         below, and two controls announcing the same name is the defect this component removes
         rather than a second one to introduce. --}}
    <x-ss.choice-group name="coupon_code_mode" :legend="__('How to set the code')"
        :hint="__('Choose Manual to type your own coupon code, or Auto Generate to have one created for you.')">
        <div class="d-flex radio-check">
            <div class="form-check m-1">
                <input type="radio" id="manual_code" value="manual" name="icon-input" class="form-check-input code"
                    checked="checked">
                <label class="form-check-label" for="manual_code">{{ __('Manual') }}</label>
            </div>
            <div class="form-check m-1">
                <input type="radio" id="auto_code" value="auto" name="icon-input" class="form-check-input code">
                <label class="form-check-label" for="auto_code">{{ __('Auto Generate') }}</label>
            </div>
        </div>
    </x-ss.choice-group>
    </div>
    <div class="form-group col-md-12">
        {{-- P2.5 a11y -- THE CREATE VIEW HAS THIS LABEL AND THE EDIT VIEW DID NOT.
             `coupon/create.blade.php:121` carries `Form::label('auto-code', __('Coupon Code'))`,
             added by an earlier sweep whose own comment calls it "the single real one" -- and the
             sweep only looked at create. The edit form carried a PLACEHOLDER and nothing else.

             A placeholder is not an accessible name: it disappears the moment a merchant types,
             and neither WCAG nor the ARIA practices accept it as a label. The modal harness used
             to count one, which is why this stayed invisible; it no longer does, and this was the
             ONLY field in the whole modal set that depended on it. --}}
        {{ Form::label('auto-code', __('Coupon Code'), ['class' => 'form-label']) }}
        <div class="row">
            <div class="col-md-10" id="code_text">
                {{ Form::text('coupon_code', null, ['class' => 'form-control', 'required' => 'required', 'id' => 'auto-code', 'placeholder' => __('Generate Code')]) }}
            </div>
            <div class="col-md-2" id="autogerate_button">
                <a href="#" class="btn btn-primary" id="code-generate"><i class="ti ti-history"></i></a>
            </div>
        </div>
    </div>
    <div class="form-group col-md-4">
        {{-- THE id RENAME CAME FIRST, AND IT IS NOT COSMETIC. `customCheckdef1` was on BOTH
             this switch and the sale-items one below, in one document. A `for` pointing at a
             duplicated id resolves to the FIRST match, so making the "Exclude sale items"
             caption clickable while the duplicate stood would have toggled "Status" instead:
             an accessibility fix introducing a functional bug invisible to any
             for-resolves assertion. Captions now live inside the already-associated
             `.form-check-label`, which is the shape category/create.blade.php:123 ships. --}}
        <div class="form-check form-switch">
            <input type="hidden" name="status" value="0">
            {!! Form::checkbox('status', 1, null, ["class" => "form-check-input input-primary", "id" => "customCheckdef1"]) !!}
            <label class="form-check-label" for="customCheckdef1">{{ __('Status') }}</label>
        </div>
    </div>
    {{--
        `MKT-002` -- THE SAME SECTION AS `coupon/create.blade.php`, WITH ONE DIFFERENCE THAT MATTERS.

        The reasoning for which five fields are advanced, why every `required` control stays
        outside, why the `.format` fields stay outside, and why a closed `<details>` still posts
        what the flat grid posted, is written once, in the create view's own docblock. This is the
        edit twin and the choice is deliberately identical: two forms for one object that disclose
        different fields would teach a merchant two shapes for the same coupon.

        THE DIFFERENCE: THIS ONE OPENS ITSELF WHEN THE COUPON ALREADY USES IT. "Advanced when
        needed" cuts both ways -- a merchant who set a minimum spend last month and comes back to
        change it must not have to guess which section it is behind, and a value that is in force
        but out of sight is the silent-narrowing failure this project records for filter bars. So
        the section is rendered `open` when ANY of the three numbers is stored, and closed when the
        coupon is the ordinary kind. From the server, with no JavaScript, so there is no flash of
        the closed state.

        THE TWO SWITCHES DO NOT OPEN IT, and that is a decision rather than an oversight. They are
        never null -- `sale_items` and `free_shipping_coupon` are `0` or `1` on every row -- so
        "is it set?" has no answer for them that could distinguish a coupon from any other; keying
        the open state on `== 1` would open the section for most coupons in the table and make the
        disclosure pointless. The three numbers are nullable and therefore say something.
    --}}
    @php
        $ssCouponAdvancedInUse = ($coupon->minimum_spend !== null && $coupon->minimum_spend !== '')
            || ($coupon->maximum_spend !== null && $coupon->maximum_spend !== '')
            || ($coupon->coupon_limit_user !== null && $coupon->coupon_limit_user !== '');
    @endphp
    <div class="col-12">
        <x-ss.advanced-fields
            :title="__('Who can use it, and limits')"
            :hint="__('Spend limits, a per-customer cap and two exclusions. Leave them all alone for a coupon anyone can use once the basics above are met.')"
            :open="$ssCouponAdvancedInUse"
            :fields="['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon']">
            <div class="row">
                {{-- GAP-525 -- THESE TWO FIELDS GOVERN A SERVER RULE AND SAID NOTHING ABOUT IT. See
                     coupon/create.blade.php for the measurement; the rule is the same on both verbs,
                     because `store()` and `update()` now refuse through one `CouponSpendRule`. --}}
                <div class="form-group col-md-6">
                    {{ Form::label('minimum_spend', __('Minimum spend'), ['class' => 'form-label']) }}
                    {{ Form::number('minimum_spend', null, ['class' => 'form-control', 'aria-describedby' => 'minimum_spend-help']) }}
                    <x-ss.field-help for="minimum_spend">{{ __('The order total a customer must reach before this coupon applies. Leave it empty to apply no spend limits at all. If you set one, the discount must not be more than it.') }}</x-ss.field-help>
                </div>
                <div class="form-group col-md-6">
                    {{ Form::label('maximum_spend', __('Maximum spend'), ['class' => 'form-label']) }}
                    {{ Form::number('maximum_spend', null, ['class' => 'form-control', 'aria-describedby' => 'maximum_spend-help']) }}
                    <x-ss.field-help for="maximum_spend">{{ __('The highest order total this coupon applies to. Leave it empty for no maximum. A maximum of zero is not a limit and is refused; if you set one, the discount must be less than it.') }}</x-ss.field-help>
                </div>

                <div class="form-group col-md-6">
                    {{ Form::label('coupon_limit_user', __('Usage limit per user'), ['class' => 'form-label']) }}
                    {{ Form::number('coupon_limit_user', null, ['class' => 'form-control', 'min' => '1']) }}
                </div>

                <div class="form-group col-md-6">
                    <div class="form-check form-switch">
                        <input type="hidden" name="sale_items" value="0">
                        {!! Form::checkbox('sale_items', 1, null, ["class" => "form-check-input input-primary", "id" => "coupon_sale_items"]) !!}
                        <label class="form-check-label" for="coupon_sale_items">{{ __('Exclude sale items') }}</label>
                    </div>
                </div>
                <div class="form-group col-md-6">
                    <div class="form-check form-switch">
                        <input type="hidden" name="free_shipping_coupon" value="0">
                        {!! Form::checkbox('free_shipping_coupon', 1, null, ["class" => "form-check-input input-primary", "id" => "customCheckdef2"]) !!}
                        <label class="form-check-label" for="customCheckdef2">{{ __('Free Shipping Status') }}</label>
                    </div>
                </div>
            </div>
        </x-ss.advanced-fields>
    </div>

    <div class="modal-footer pb-0">
        <input type="button" value="{{__('Cancel')}}" class="btn btn-badge btn-secondary" data-bs-dismiss="modal">
        <input type="submit" value="{{__('Update')}}" class="btn btn-badge btn-primary  mx-1">
    </div>
</div>
@include('coupon.partials.spend-rule-guard')
{!! Form::close() !!}
<script>
    if ($("#category").val() != "fixed product discount") {
        $('.format').hide();
    }
</script>
<script>
    $(document).ready(function () {
        $("#category").change(function () {
            var ff = $("#category").val()
            if ($("#category").val() == "fixed product discount") {
                $('.format').show();
            } else {
                $('.format').hide();
            }
        });

        // GAP-525. See coupon/create.blade.php: the guard is now the shared
        // `coupon/partials/spend-rule-guard.blade.php`, included inside the form above. This copy
        // and that one had the SAME defect and were edited separately, which is the argument for
        // there being one.
  });

    $(document).ready(function() {
        $('#category').on('change', function() {
            var selectedType = $(this).val();
            if (selectedType != 'percentage') {
                // Remove min and max attributes
                $('.discount_amount').removeAttr('min');
                $('.discount_amount').removeAttr('max');
            } else {
                // Add min and max attributes
                $('.discount_amount').attr({'min': '1', 'max': '100'});
            }
        });
    });
</script>
