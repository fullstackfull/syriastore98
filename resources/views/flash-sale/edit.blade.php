{{ Form::model($flashsale, ['route' => ['flash-sale.update', $flashsale->id], 'method' => 'PUT', 'enctype' => 'multipart/form-data']) }}
<div class="row">
    <div class="form-group col-md-12">
        {!! Form::label('name', __('Name'), ['class' => 'form-label']) !!}
        {!! Form::text('name', null, ['class' => 'form-control', 'required', 'aria-describedby' => 'name-help']) !!}
        <x-ss.field-help for="name" />
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('start_date', __('Start Date'), ['class' => 'form-label']) !!}
        {!! Form::date('start_date', null, ['class' => 'form-control', 'required']) !!}
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('end_date', __('End Date'), ['class' => 'form-label']) !!}
        {!! Form::date('end_date', null, ['class' => 'form-control', 'required']) !!}
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('start_time', __('Start Time'), ['class' => 'form-label']) !!}
        {!! Form::time('start_time', null, ['class' => 'form-control', 'required']) !!}
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('end_time', __('End Time'), ['class' => 'form-label']) !!}
        {!! Form::time('end_time', null, ['class' => 'form-control', 'required']) !!}
    </div>

    <div class="form-group col-md-6">
        {!! Form::label('discount_type', __('Discount Type'), ['class' => 'form-label']) !!}
        {!! Form::select(
            'discount_type',
            ['' => __('Select Discount Type'), 'percentage' => __('Percentage'), 'flat' => __('Flat')],
            null,
            ['class' => 'form-control', 'required',],
        ) !!}
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('discount_amount', __('Discount Amount'), ['class' => 'form-label']) !!}
        {!! Form::number('discount_amount', null, ['class' => 'form-control', 'min' => '0', 'step' => '0.01','required']) !!}
    </div>

        <div class="form-group col-md-12">
            <small>{{ __('Note: Override this discount if Sale is set  in another flash deal.') }}</small>
        </div>
        <div class="col-md-12 d-flex justify-content-between align-items-center">
            {{-- NOT a <label>: this heads the condition repeater and names no single control, so a
             `for` could only ever dangle. A <span>, not a <p> -- custom.css:4685 scopes
             `.modal-content p:not([class^="ss-"])` to grey-600 at (0,4,3) and beats the
             .form-label rule at :4670 (0,3,2), so a <p class="form-label"> would render two
             contrast tiers lighter than every sibling caption. Mirrored at rtl-custom.css:4677. --}}
        <span class="form-label mb-0">{{ __('Apply this Campaign when these conditions are matched:') }}</span>
            <a href="#" class="btn btn-sm btn-primary newfield" id="add-field-btn" title="{{ __('Add New Field') }}">
                <i class="ti ti-plus"></i>
            </a>
        </div>
        <input type="hidden" id="flashsaleId" value="{{ $flashsale->id }}">
        <div class="add_list repeater-container" id="repeater-container">
            <div class="">
                @if (!empty($sale_condition))
                    {{-- F267. `json_decode(null)` RETURNS NULL, and `@foreach (null)` is fatal.
                         `flash_sale_conditions.condition` is a nullable longText, so any sale
                         whose condition row exists but carries no JSON -- or whose stored JSON is
                         malformed, which `json_decode` also answers with null -- made this form
                         answer 500 instead of opening. The guard above only tests that the ROW is
                         present (`!empty($sale_condition)`), which is a different question from
                         whether its one meaningful column holds anything. --}}
                    @foreach (json_decode($sale_condition->condition) ?: [] as $index => $item)
                        <input type="hidden" class="condition_option_value" value="{{ $item->condition_option }}">
                        <div class="mt-2 row filter-row filter-css form-group-container"
                            data-id="form-group-container{{ $index }}">
                            <div class="col-md-4">
                                <div class="btn-box">
                                    {{-- P2.5 a11y -- THE CREATE MODAL HAS THESE LABELS AND THE EDIT MODAL DID NOT.
                                         `flash-sale/create.blade.php:68,84` carries `aria-label` on both condition selects; this
                                         file, which renders the same three controls, carried none. Measured by driving the edit
                                         modal: `select[name=fields[0][condition_option]]` and `select[name=fields[0][condition]]`
                                         reported as unlabelled in all four language/direction/theme combinations.
                                    
                                         A select with no accessible name is read as "combo box" and nothing else, and these two
                                         decide WHICH PRODUCTS a flash sale applies to. The same translation keys the create modal
                                         already uses are reused here, so no new string enters the language files. --}}
                                    {!! Form::select(
                                        'fields[' . $index . '][condition_option]',
                                        App\Models\FlashSale::$options,
                                        $item->condition_option ?? null,
                                        [
                                            'class' => 'form-control condition_option',
                                            'id' => 'condition_option_' . $index,
                                            'aria-label' => __('Condition Option'),
                                            'placeholder' => __('Select Option'),
                                        ],
                                    ) !!}
                                </div>
                            </div>
                            @if ($item->condition_option != 0)
                                <div class="mr-2 col-xl-3 col-lg-2 col-md-6 col-sm-12 col-12">
                                    <div class="btn-box condition condition_value">
                                        @if ($item->condition_option == 3)
                                            {!! Form::select(
                                                'fields[' . $index . '][condition]',
                                                App\Models\FlashSale::$price_condition,
                                                $item->condition ?? null,
                                                [
                                                    'class' => 'form-control',
                                                    'aria-label' => __('Condition'),
                                                    'placeholder' => __('Select Option'),
                                                ],
                                            ) !!}
                                        @else
                                            {!! Form::select(
                                                'fields[' . $index . '][condition]',
                                                App\Models\FlashSale::$condition,
                                                $item->condition ?? null,
                                                [
                                                    'class' => 'form-control',
                                                    'aria-label' => __('Condition'),
                                                    'placeholder' => __('Select Option'),
                                                ],
                                            ) !!}
                                        @endif
                                    </div>
                                </div>
                                @if (!empty($item->conditionlist))
                                    @php
                                        $value = implode(',', $item->conditionlist);
                                        $idsArray = explode(',', $value);

                                        $selected_data = $idsArray;
                                        $store_id = getCurrentStore();
                                        $store = \App\Models\Store::find($store_id);

                                        if ($item->condition_option == 1) {
                                            $option = \App\Models\Product::where('store_id', getCurrentStore())
                                                ->get()
                                                ->pluck('name', 'id')
                                                ->toArray();
                                            $get_datas = \App\Models\Product::whereIn('id', $idsArray)
                                                ->get()
                                                ->pluck('name', 'id')
                                                ->toArray();
                                        } elseif ($item->condition_option == 2) {
                                            $option = \App\Models\Category::where('store_id', getCurrentStore())
                                                ->get()
                                                ->pluck('name', 'id')
                                                ->toArray();
                                            $get_datas = \App\Models\Category::whereIn('id', $idsArray)
                                                ->get()
                                                ->pluck('name', 'id')
                                                ->toArray();
                                        }
                                    @endphp
                                    <div class="mr-2 col-xl-4 col-lg-2 col-md-6 col-sm-12 col-12">
                                        <div class="btn-box emp_div">
                                            @if ($item->condition_option == 3)
                                                {{ Form::text('fields[' . $index . '][conditionlist][]', $item->conditionlist[0] ?? null, ['class' => 'form-control', 'required']) }}
                                            @elseif ($item->condition_option == 1 || $item->condition_option == 2)
                                                <select name="fields[{{ $index }}][conditionlist][]"
                                                    data-role="tagsinput" id="options_id_{{ $index }}" multiple
                                                    class="attribute_option_data">
                                                    @foreach ($option as $id => $f)
                                                        <option @if (in_array($f, $get_datas)) selected @endif
                                                            value="{{ $id }}">
                                                            {{ $f }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            @endif
                                        </div>
                                    </div>
                                @else
                                    <div class="mr-2 col-xl-4 col-lg-2 col-md-6 col-sm-12 col-12">
                                        <div class="btn-box emp_div">
                                            {{ Form::select('fields[' . $index . '][conditionlist][]', [], null, ['class' => 'sub form-control select project_select multi-select', 'id' => 'options_id_' . $index, 'multiple' => ' ', 'required' => 'required', 'aria-label' => __('Condition Value'), 'placeholder' => __('Select Option')]) }}
                                        </div>
                                    </div>
                                @endif
                            @else
                                <div class="mr-2 col-xl-3 col-lg-2 col-md-6 col-sm-12 col-12">
                                    <div class="btn-box condition condition_value">
                                    </div>
                                </div>
                                <div class="mr-2 col-xl-4 col-lg-2 col-md-6 col-sm-12 col-12">
                                    <div class="btn-box emp_div">
                                    </div>
                                </div>
                            @endif
                            <div class="ml-auto form-group col-md-1 text-end">
                                <button type="button" class="btn btn-sm btn-danger delete-icon">
                                    <i class="py-1 text-white ti ti-trash" data-bs-toggle="tooltip" title="{{ __('Delete') }}"></i>
                                </button>
                            </div>
                        </div>
                    @endforeach
                @else
                    {{-- P2.5 a11y -- THIS BRANCH IS THE ONE A NEW SALE RENDERS, AND IT HAD NO
                         LABELS EITHER. The populated branch above was labelled first and the
                         finding did not move, because a flash sale with no stored conditions
                         falls here instead -- which is the state every newly created sale is in.
                         Two `Form::select` calls for the same three controls, in two branches of
                         one file, and only one was ever fixed. --}}
                    @for ($i = 0; $i <= 0; $i++)
                        <div class="mt-2 row filter-row filter-css form-group-container"
                            data-id="form-group-container{{ $i }}">
                            <div class="col-md-4">
                                <div class="btn-box">
                                    {!! Form::select('fields[' . $i . '][condition_option]', App\Models\FlashSale::$options, null, [
                                        'class' => 'form-control condition_option',
                                        'id' => 'condition_option_' . $i, // Added unique ID
                                        'aria-label' => __('Condition Option'),
                                        'placeholder' => __('Select Option'),
                                    ]) !!}
                                </div>
                            </div>
                            <div class="mr-2 col-xl-3 col-lg-2 col-md-6 col-sm-12 col-12">
                                <div class="btn-box condition">
                                    {!! Form::select('fields[' . $i . '][condition]', App\Models\FlashSale::$condition, null, [
                                        'class' => 'form-control',
                                        'aria-label' => __('Condition'),
                                        'placeholder' => __('Select Option'),
                                    ]) !!}
                                </div>
                            </div>
                            <div class="mr-2 col-xl-4 col-lg-2 col-md-6 col-sm-12 col-12">
                                <div class="btn-box emp_div">
                                    {{ Form::select('fields[' . $i . '][conditionlist][]', [], null, ['class' => 'sub form-control select project_select multi-select', 'id' => 'options_id_' . $i, 'multiple' => ' ', 'required' => 'required', 'aria-label' => __('Condition Value'), 'placeholder' => __('Select Option')]) }}
                                </div>
                            </div>
                            <div class="ml-auto form-group col-md-1 text-end">
                                <button type="button" class="btn btn-sm btn-danger disabled delete-icon">
                                    <i class="py-1 text-white ti ti-trash" data-bs-toggle="tooltip" title="{{ __('Delete') }}"></i>
                                </button>
                            </div>
                        </div>
                    @endfor
                @endif
            </div>
        </div>
        <div class="pb-0 modal-footer">
            <input type="button" value="{{__('Cancel')}}" class="btn btn-badge btn-secondary" data-bs-dismiss="modal">
            <input type="submit" value="{{__('Update')}}" class="btn btn-badge btn-primary mx-1">
        </div>
    </div>
    {!! Form::close() !!}

    {{-- F16: these were `asset('public/...')`, which doubles the docroot segment and 404s.
         The files exist and answer 200 at the unprefixed path. --}}
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/daterangepicker.css') }}">
    <script src="{{ asset('assets/js/plugins/daterangepicker.js') }}"></script>
    <script src="{{ asset('js/jquery-ui.min.js') }}"></script>

    <script>
        $(document).ready(function() {

        });
        $(document).on('change', '.condition_option', function(e) {
            var id = $(this).val();

            var dataId = $(this).closest('.form-group-container').data('id');
            var match = dataId.match(/\d+/);
            if (match) {
                var index = parseInt(match[0], 10);
                var data = {
                    id: id,
                };
            }

            $.ajax({
                url: '{{ route('get.options') }}',
                method: 'POST',
                data: data,
                context: this,
                success: function(response) {
                    $('#loader').fadeOut();
                    if (response.message == 'campaign for shop') {
                        $(this).parent().parent().parent().find(".condition").empty();
                        $(this).parent().parent().parent().find(".emp_div").empty();
                    } else if (response.message == 'campaign for price') {
                        var num = Math.floor(Math.random() * 90000) + 10000;
                        var slect_ids = 'options_id_' + index;

                        var slect_divs = $(this).parent().parent().parent().find(
                            '.condition');
                        $(slect_divs).empty();

                        var emp_selcts = `<select class="form-control" id=""  required="required" name="fields[${index}][condition]">
                        </select>`;
                        $(slect_divs).html(emp_selcts);

                        var options = $(this).parent().parent().parent().find('.condition')
                            .find('.form-control');
                        $.each(response.condition, function(i, item) {
                            $(options).append($('<option>').val(i).text(item)); // P1-SEC-80: a DOM node, not concatenated markup
                        });

                        var num = Math.floor(Math.random() * 90000) + 10000;
                        var slect_ids = 'options_id_' + index;

                        var slect_div = $(this).parent().parent().parent().find('.emp_div');
                        $(slect_div).empty();

                        var emp_selct =
                            `<input type="text" class="form-control" required="required" name="fields[${index}][conditionlist][]">`;

                        $(slect_div).html(emp_selct);

                    } else {
                        var num = Math.floor(Math.random() * 90000) + 10000;
                        var slect_ids = 'options_id_' + index;

                        var slect_divs = $(this).parent().parent().parent().find(
                            '.condition');
                        $(slect_divs).empty();

                        var emp_selcts = `<select class="form-control" id=""  required="required" name="fields[${index}][condition]">
                        </select>`;
                        $(slect_divs).html(emp_selcts);

                        var options = $(this).parent().parent().parent().find('.condition')
                            .find('.form-control');

                        $.each(response.condition, function(i, item) {
                            $(options).append($('<option>').val(i).text(item)); // P1-SEC-80: a DOM node, not concatenated markup
                        });

                        var num = Math.floor(Math.random() * 90000) + 10000;
                        var slect_ids = 'options_id_' + index;

                        var slect_div = $(this).parent().parent().parent().find('.emp_div');
                        $(slect_div).empty();

                        var emp_selct =
                            `<select class="form-control select project_select multi-select" id="` +
                            slect_ids + `" multiple="" required="required" name="fields[${index}][conditionlist][]">
                            </select>`;

                        $(slect_div).html(emp_selct);

                        var option = $(this).parent().parent().parent().find('.emp_div')
                            .find('.project_select');

                        $.each(response.product, function(i, item) {
                            $(option).append($('<option>').val(item.id).text(item.name)); // P1-SEC-80: a product name is text
                        });
                        $('[id^="options_id_"]').each(function() {
                            new Choices(this, {
                                removeItemButton: true,
                            });
                        });
                    }
                }
            });
        });
    </script>
    <script>
        if ($(".multi-select").length > 0) {
            $($(".multi-select")).each(function(index, element) {
                var id = $(element).attr('id');
                var multipleCancelButton = new Choices(
                    '#' + id, {
                        removeItemButton: true,
                    }
                );
            });
        }
    </script>
    <script>
        $(document).ready(function() {

            var lastFormGroupContainer = $('.form-group-container').last();
            var dataId = lastFormGroupContainer.data('id');
            var numericPart = dataId.match(/\d+/);
            if (numericPart !== null) {
                let plusFieldIndex = numericPart[0];
                lastFormGroupContainer.find('.option').addClass('d-none');
            }
            let plusFieldIndex = numericPart[0];

            function addNewField(index) {
                plusFieldIndex++;

                const newContainer = $(".repeater-container").find(".form-group-container").last().clone();
                const newContainer1 = $(".repeater-container").find(".form-group-container");

                newContainer.attr("data-id", "form-group-container" + plusFieldIndex);

                newContainer.find('.condition_option').attr('id', 'condition_option_' + plusFieldIndex).attr('name',
                    'fields[' + plusFieldIndex +
                    '][condition_option]').val('');

                newContainer.find('.condition').attr('name', 'fields[' + plusFieldIndex + '][condition]');
                newContainer.find('.project_select').attr('name', 'fields[' + plusFieldIndex + '][conditionlist][]')
                    .val('');

                newContainer.find('.delete-icon').removeClass('disabled');
                newContainer.find('.delete-icon').removeClass('d-none');

                $(".repeater-container").append(newContainer);
            }

            $("#add-field-btn").on("click", function() {
                addNewField(plusFieldIndex);
            });

            $(document).on("click", ".delete-icon:not(.disabled)", function() {
                var container = $(this).closest('.form-group-container');
                if (container.attr("id") !== "form-group-container0") {
                    container.remove();
                }
            });
        });
    </script>
