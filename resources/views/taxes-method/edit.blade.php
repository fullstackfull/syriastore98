{{Form::model($tax_method, array('route' => array('taxes-method.update', $tax_method->id), 'method' => 'PUT', 'enctype' => 'multipart/form-data')) }}

<div class="row">
    <div class="form-group col-md-6">
        {!! Form::label('name', __('Name'), ['class' => 'form-label']) !!}
        {!! Form::text('name', null, ['class' => 'form-control', 'aria-describedby' => 'name-help']) !!}
        <x-ss.field-help for="name" />
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('tax_rate', __('Rate %'), ['class' => 'form-label']) !!}
        {!! Form::number('tax_rate', null, ['class' => 'form-control', 'min' => '0', 'step' => '0.10']) !!}
    </div>
    <div class="form-group list_height_css col-md-12">
        <label>{{ __('Country') }}</label>
        {!! Form::label('country_id', __(''), ['class' => 'form-label']) !!}
        {!! Form::select('country_id', $country_option, null, [
            'class' => 'form-control country_change', 'aria-describedby' => 'country_id-help']) !!}
        <x-ss.field-help for="country_id" />
    </div>
    <div class="form-group list_height_css col-md-12">
        <label>{{ __('State') }}</label>
        <div class="state">
            {!! Form::select('state_id', $state_option, null, [
                'class' => 'form-control state_name state_chage',
                'placeholder' => __('Select State'),
                'data-select' => 0, 'aria-describedby' => 'state_id-help']) !!}
            <x-ss.field-help for="state_id" />
        </div>
    </div>
    <div class="form-group list_height_css col-md-12">
        <label>{{ __('City') }}</label>
        <div class="city">
            {!! Form::select('city_id', $city_option, null, [
                'class' => 'form-control city_name city_chage',
                'placeholder' => __('Select City'),
                'data-select' => 0,
            ]) !!}
        </div>
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('priority', __('Priority'), ['class' => 'form-label']) !!}
        {!! Form::number('priority', 0, ['class' => 'form-control', 'aria-describedby' => 'priority-help']) !!}
        <x-ss.field-help for="priority" context="tax-rule" />
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('', __('Shipping'), ['class' => 'form-label']) !!}
        <div class="form-check">
            <input class="form-check-input" type="checkbox" value="{{ $setting['enable_shipping'] ?? 'on' }}" @if(isset($tax_method['enable_shipping']) && $tax_method['enable_shipping'] === 'on') checked @endif name="enable_shipping" id="flexCheckDefault">
            <label class="form-check-label" for="flexCheckDefault">
                {{ __('Tax rate also gets applied to shipping.') }}
            </label>
        </div>
    </div>
    <div class="modal-footer pb-0">
        <input type="button" value="{{__('Cancel')}}" class="btn btn-badge btn-secondary" data-bs-dismiss="modal">
        <input type="submit" value="{{__('Update')}}" class="btn btn-badge btn-primary mx-1">
    </div>
</div>
{!! Form::close() !!}
<script>
    $(document).on('change', '.country_change', function(e) {
        var country_id = $(this).val();
        var data = {
            country_id: country_id
        }
        $.ajax({
            url: '{{ route('shipping-states.list') }}',
            method: 'POST',
            data: data,
            context: this,
            success: function(response) {
                $('#loader').fadeOut();
                $(this).closest('.row').find('.state_chage').html('').show();
                $(this).closest('.row').find('.nice-select.state_chage').remove();
                var state = $(this).closest('.row').find('.state_chage').attr('data-select');

                // P1-SEC-80: state names become <option> NODES (text), never concatenated markup.
                var $stateSelect = $(this).closest('.row').find('.state_chage').empty();
                $.each(response, function(i, item) {
                    $stateSelect.append($('<option>').val(i).text(item));
                });
                $(this).closest('.row').find('.state_chage').val(state);

                /* A new country invalidates the city as well as the state. Without this the city select kept
                   its old choice while the state went back to "Select State", so the form posted a city with no
                   state. The state's own change handler repopulates it when a state is pre-selected (edit). */
                $(this).closest('.row').find('.nice-select.city_chage').remove();
                $(this).closest('.row').find('.city_chage').html('<option value="0">{{ __('Select City') }}</option>').show();

                if (state != 0) {
                    $(this).closest('.row').find('.state_chage').trigger('change');
                }
                $('select').niceSelect();
            }
        });
    });
    $(document).on('change', '.state_chage', function(e) {
        var state_id = $(this).val();
        var data = {
            state_id: state_id
        };
        $.ajax({
            url: '{{ route('cities.list') }}',
            method: 'POST',
            data: data,
            context: this,
            success: function(response) {
                $('#loader').fadeOut();
                $(this).closest('.row').find('.city_chage').html('').show();
                $(this).closest('.row').find('.nice-select.city_chage').remove();
                var city = $(this).closest('.row').find('.city_chage').attr('data-select');

                // P1-SEC-80: city names become <option> NODES (text), never concatenated markup.
                var $citySelect = $(this).closest('.row').find('.city_chage').empty();
                $.each(response, function(i, item) {
                    $citySelect.append($('<option>').val(i).text(item));
                });
                $(this).closest('.row').find('.city_chage').val(city);
                if (city != 0) {
                    $(this).closest('.row').find('.city_chage').trigger('change');
                }
            }
        });
    });
</script>
