{{ Form::open(['route' => 'coupon.store', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}

@if (isset(auth()->user()->currentPlan) && auth()->user()->currentPlan->enable_chatgpt == 'on')
    <div class="mb-1 d-flex justify-content-end">
        <a href="#" class="btn btn-primary me-2 ai-btn btn-badge" data-size="lg" data-ss-panel-open="ai-generate"
            data-ss-panel-url="{{ route('generate', ['coupan']) }}" data-bs-toggle="tooltip" data-bs-placement="top"
            title="{{ __('Generate') }}" data-title="{{ __('Generate Content With AI') }}">
            <i class="ti ti-wand"></i> {{ __('Generate with AI') }}
        </a>
    </div>
@endif


<div class="row">
    <div class="form-group col-md-12">
        {{ Form::label('coupon_name', __('Name'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
        {{ Form::text('coupon_name', old('coupon_name'), ['class' => 'form-control font-style', 'required' => 'required']) }}
    </div>

    <div class="form-group col-md-12">
        {{-- `for="category"`, NOT `for="coupon_type"`: the select carries an explicit
             `'id' => 'category'`, which getIdAttribute() returns ahead of the field name, and ten
             JavaScript references drive the fixed-product-discount toggle from `#category`. --}}
        {!! Form::label('category', __('Type'), ['class' => 'form-label']) !!}
        {!! Form::select(
            'coupon_type',
            ['percentage' => __('Percentage'), 'flat' => __('Flat'), 'fixed product discount' => __('Fixed product discount')],
            old('coupon_type'),
            ['class' => 'form-control', 'id' => 'category'],
        ) !!}
    </div>
    <div class="form-group col-md-6 format">
        {!! Form::label('applied_product', __('Products'), ['class' => 'form-label']) !!}
        {!! Form::select('applied_product[]', $product, old('applied_product'), [
            'class' => 'form-control select2',
            'id' => 'applied_product',
            'multiple',
            'data-role' => 'tagsinput',
        ]) !!}
    </div>

    <div class="form-group col-md-6 format">
        {!! Form::label('exclude_product', __('Exclude products'), ['class' => 'form-label']) !!}
        {!! Form::select('exclude_product[]', $product, old('applied_product'), [
            'class' => 'form-control select2',
            'id' => 'exclude_product',
            'multiple',
            'data-role' => 'tagsinput',
        ]) !!}
    </div>

    <div class="form-group col-md-6 format">
        {!! Form::label('applied_categories', __('Product categories'), ['class' => 'form-label']) !!}
        {!! Form::select('applied_categories[]', $category, old('applied_categories'), [
            'class' => 'form-control select2',
            'id' => 'applied_categories',
            'multiple',
            'data-role' => 'tagsinput',
        ]) !!}
    </div>
    <div class="form-group col-md-6 format">
        {!! Form::label('exclude_categories', __('Exclude categories'), ['class' => 'form-label']) !!}
        {!! Form::select('exclude_categories[]', $category, old('exclude_categories'), [
            'class' => 'form-control select2',
            'id' => 'exclude_categories',
            'multiple',
            'data-role' => 'tagsinput',
        ]) !!}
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
        {{ Form::number('discount_amount', old('discount_amount'), ['class' => 'form-control', 'required' => 'required', 'min' => '1', 'max' => '100', 'step' => '0.01', 'aria-describedby' => 'discount_amount-help']) }}
        <x-ss.field-help for="discount_amount">{{ __('For Percentage this is a share of the order between 1 and 100. For the other types it is an amount: it may equal the minimum spend but must stay below the maximum spend.') }}</x-ss.field-help>
    </div>
    <div class="form-group col-md-6">
        {{-- P02-D9 / P02-I2 -- three numeric limits sit in this column (`coupon_limit`,
             `coupon_limit_user`, `coupon_limit_x_item`) and on the EDIT screen this one is
             labelled just `Limit`. The label cannot say which of the three counts what. --}}
        {{ Form::label('coupon_limit', __('Usage limit per coupon'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
        {{ Form::number('coupon_limit', old('coupon_limit'), ['class' => 'form-control', 'min' => '1', 'required' => 'required', 'aria-describedby' => 'coupon_limit-help']) }}
        <x-ss.field-help for="coupon_limit">{{ __('How many times this coupon may be used in total, by everyone together. The next field limits one customer.') }}</x-ss.field-help>
    </div>
    <div class="form-group col-md-6 format">
        {{ Form::label('coupon_limit_x_item', __('Limit usage to X items'), ['class' => 'form-label']) }}
        {{ Form::number('coupon_limit_x_item', old('coupon_limit_x_item'), ['class' => 'form-control', 'min' => '1']) }}
    </div>
    <div class="form-group col-md-6">
        {{-- P02-D9 / P02-I2 -- a date field whose meaning (inclusive last day, not first
             day refused) is not in its label. --}}
        {{ Form::label('coupon_expiry_date', __('Expiry Date'), ['class' => 'form-label']) }}<span class="ss-label__required" aria-hidden="true">*</span>
        {{ Form::date('coupon_expiry_date', old('coupon_expiry_date'), ['class' => 'form-control', 'required' => 'required', 'placeholder' => __('Select Date'), 'aria-describedby' => 'coupon_expiry_date-help']) }}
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
            <div class="m-1 form-check">
                <input type="radio" id="manual_code" value="manual" name="icon-input" class="form-check-input code"
                    checked="checked">
                <label class="form-check-label" for="manual_code">{{ __('Manual') }}</label>
            </div>
            <div class="m-1 form-check">
                <input type="radio" id="auto_code" value="auto" name="icon-input" class="form-check-input code">
                <label class="form-check-label" for="auto_code">{{ __('Auto Generate') }}</label>
            </div>
        </div>
    </x-ss.choice-group>
    </div>
    <div class="form-group col-md-12">
        {{-- P2.5-WAVE-25. THE ONLY FIELD IN THIS FORM WITH NO LABEL, and it is the coupon code --
             the one value the merchant hands to a customer. Every other field here uses
             `Form::label`; this one carried a PLACEHOLDER only, and a placeholder is not a label:
             it disappears the moment anything is typed, it is not announced as the field's name,
             and it fails WCAG 2.2 SC 3.3.2 and 4.1.2. MEASURED by opening the modal at 320px and
             listing every control with no label[for], no aria-label and no wrapping label -- this
             was the single real one; the other two the sweep flagged were `<input type="submit">`
             and `<input type="button">`, which ARE named, by their `value`. --}}
        {{ Form::label('auto-code', __('Coupon Code'), ['class' => 'form-label']) }}
        <div class="row">
            <div class="col-md-10" id="code_text">
                <input class="form-control" name="coupon_code" type="text" id="auto-code"
                    placeholder="{{ __('Generate Code') }}">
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
            {!! Form::checkbox('status', 1, 1, ['class' => 'form-check-input input-primary', 'id' => 'customCheckdef1']) !!}
            <label class="form-check-label" for="customCheckdef1">{{ __('Status') }}</label>
        </div>
    </div>
    {{--
        `MKT-002` -- SIMPLE BY DEFAULT, ADVANCED WHEN NEEDED, ON THE COUPON FORM.

        WHAT WAS HERE. One flat grid: every control a merchant sets on EVERY coupon sat with
        exactly the same weight as the five they set on a handful of them. A merchant making the
        ordinary thing -- ten percent off, a hundred uses, expires at the end of the month -- read
        past two spend ceilings, a per-customer limit and two exclusion switches to reach the
        Create button.

        WHICH FIELDS ARE ADVANCED, AND THE RULE BEHIND THE CHOICE: a field is advanced when the
        coupon is complete and correct without the merchant touching it. The three numbers are
        blank-is-fine -- no spend limits, no per-customer cap -- and the two switches arrive
        PRE-SET by this form (`Form::checkbox(..., 1)`, so both are checked on a fresh coupon).
        Every one of the five changes WHO can use the coupon rather than what it does, which is
        the line this section is drawn along.

        A CLOSED SECTION THEREFORE POSTS EXACTLY WHAT THE OPEN ONE DID, which is the invariant that
        makes collapsing these two safe at all: a closed `<details>` submits its controls, so a
        merchant who never opens it saves the same `sale_items` and `free_shipping_coupon` the flat
        grid saved. Had this section been built with `disabled`, or by moving the fields out, those
        two values would have silently flipped on every coupon made after the change -- which is
        why `MarketingProgressiveDisclosureTest` drives the real route and reads the stored row
        rather than asserting the markup.

        EVERY `required` CONTROL STAYS OUTSIDE, which is the component's own standing rule: a
        `required` field inside a closed `<details>` is hidden from the browser's constraint UI, so
        Chrome refuses to submit and logs an unfocusable-control error -- a Create button that does
        nothing, with no message anywhere. `coupon_name`, `discount_amount`, `coupon_limit` and
        `coupon_expiry_date` all carry it. THIS FORM HAS A NATIVE SUBMIT (`<input type="submit">`,
        not the product editor's AJAX button), so unlike there the hazard is LIVE here and the rule
        is not a guard: it is the thing standing between this section and a dead button.

        AND THE `.format` FIELDS STAY OUTSIDE TOO, for a different reason. The products, categories
        and `coupon_limit_x_item` controls are revealed by this view's own jQuery only for the
        `fixed product discount` type -- progressive disclosure already, by a second mechanism.
        Putting them inside this one would mean a merchant choosing that type is shown nothing,
        because the fields they need would appear inside a section that is closed.

        THE SPEND GUARD OPENS THIS SECTION BEFORE IT MOVES FOCUS. `coupon/partials/spend-rule-guard`
        refuses a submit and focuses the field at fault, and two of the five fields here ARE that
        field -- so without that change the refusal would name a control the merchant cannot see and
        focus would silently go nowhere (`culprit.focus()` on a hidden field throws, and the guard
        swallows it by design). The guard was changed in the same commit as this section.

        `fields` IS DECLARED AND THE SERVER-SIDE OPEN-ON-ERROR PATH IS LATENT, which is the honest
        version: `CouponController::store()` refuses with `redirect()->back()->with('error', ...)`
        and never calls `withErrors()`, so `$errors` is empty on every render of this form. The
        declaration costs nothing and is already correct for the day that changes.
    --}}
    <div class="col-12">
        <x-ss.advanced-fields
            :title="__('Who can use it, and limits')"
            :hint="__('Spend limits, a per-customer cap and two exclusions. Leave them all alone for a coupon anyone can use once the basics above are met.')"
            :fields="['minimum_spend', 'maximum_spend', 'coupon_limit_user', 'sale_items', 'free_shipping_coupon']">
            <div class="row">
                {{-- GAP-525 -- THESE TWO FIELDS GOVERN A SERVER RULE AND SAID NOTHING ABOUT IT.
                     `CouponController` refuses `discount_amount >= minimum_spend` and
                     `maximum_spend <= discount_amount`, and -- because `ConvertEmptyStringsToNull`
                     makes a blank field `null`, and `null <= $discount` is TRUE in PHP 8 -- a BLANK
                     maximum spend with a minimum spend set is refused outright. Measured by driving
                     the route (`CouponSpendGuardAgreesWithTheServerTest`). A merchant could not have
                     guessed that, and the form told them only after it had thrown their input
                     away. --}}
                <div class="form-group col-md-6">
                    {{ Form::label('minimum_spend', __('Minimum spend'), ['class' => 'form-label']) }}
                    {{ Form::number('minimum_spend', old('minimum_spend'), ['class' => 'form-control', 'aria-describedby' => 'minimum_spend-help']) }}
                    <x-ss.field-help for="minimum_spend">{{ __('The order total a customer must reach before this coupon applies. Leave it empty to apply no spend limits at all. If you set one, the discount must not be more than it.') }}</x-ss.field-help>
                </div>
                <div class="form-group col-md-6">
                    {{ Form::label('maximum_spend', __('Maximum spend'), ['class' => 'form-label']) }}
                    {{ Form::number('maximum_spend', old('maximum_spend'), ['class' => 'form-control', 'aria-describedby' => 'maximum_spend-help']) }}
                    <x-ss.field-help for="maximum_spend">{{ __('The highest order total this coupon applies to. Leave it empty for no maximum. A maximum of zero is not a limit and is refused; if you set one, the discount must be less than it.') }}</x-ss.field-help>
                </div>

                <div class="form-group col-md-6">
                    {{ Form::label('coupon_limit_user', __('Usage limit per user'), ['class' => 'form-label']) }}
                    {{ Form::number('coupon_limit_user', old('coupon_limit_user'), ['class' => 'form-control', 'min' => '1']) }}
                </div>

                <div class="form-group col-md-6">
                    <div class="form-check form-switch">
                        <input type="hidden" name="sale_items" value="0">
                        {!! Form::checkbox('sale_items', 1, 1, ['class' => 'form-check-input input-primary', 'id' => 'coupon_sale_items']) !!}
                        <label class="form-check-label" for="coupon_sale_items">{{ __('Exclude sale items') }}</label>
                    </div>
                </div>
                <div class="form-group col-md-6">
                    <div class="form-check form-switch">
                        <input type="hidden" name="free_shipping_coupon" value="0">
                        {!! Form::checkbox('free_shipping_coupon', 1, 1, [
                            'class' => 'form-check-input input-primary',
                            'id' => 'customCheckdef2',
                        ]) !!}
                        <label class="form-check-label" for="customCheckdef2">{{ __('Free Shipping Status') }}</label>
                    </div>
                </div>
            </div>
        </x-ss.advanced-fields>
    </div>

    <div class="pb-0 modal-footer">
        <input type="button" value="{{__('Cancel')}}" class="btn btn-secondary btn-badge" data-bs-dismiss="modal">
        <input type="submit" value="{{__('Create')}}" class="btn btn-primary btn-badge mx-1">
    </div>
</div>
@include('coupon.partials.spend-rule-guard')
{!! Form::close() !!}


<script>
    $(document).ready(function() {
        $('.format').hide();
        $("#category").change(function() {
            if ($("#category").val() == "fixed product discount") {
                $('.format').show();
            } else {
                $('.format').hide();
            }
        });

        // GAP-525. The submit guard that used to be spelled here -- and in coupon/edit.blade.php,
        // differently -- is `coupon/partials/spend-rule-guard.blade.php`, included inside the form
        // above. It applies CouponSpendRule's contract instead of restating its own boundary.
    });

    $(document).ready(function() {
        $(document).on('change', '#category', function() {
            var selectedType = $(this).val();
            if (selectedType != 'percentage') {
                // Remove min and max attributes
                $('.discount_amount').removeAttr('min');
                $('.discount_amount').removeAttr('max');
            } else {
                // Add min and max attributes
                $('.discount_amount').attr({
                    'min': '1',
                    'max': '100'
                });
            }
        });
    });
</script>
