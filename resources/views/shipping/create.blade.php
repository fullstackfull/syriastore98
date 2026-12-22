{{ Form::open(['route' => 'shipping.store', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}

@if (isset(auth()->user()->currentPlan) && auth()->user()->currentPlan->enable_chatgpt == 'on')
    <div class="mb-1 d-flex justify-content-end">
        <a href="#" class="btn btn-primary me-2 ai-btn btn-badge" data-size="lg" data-ss-panel-open="ai-generate"
            data-ss-panel-url="{{ route('generate', ['shipping']) }}" data-bs-toggle="tooltip" data-bs-placement="top"
            title="{{ __('Generate') }}" data-title="{{ __('Generate Content With AI') }}">
            <i class="ti ti-wand"></i> {{ __('Generate with AI') }}
        </a>
    </div>
@endif

<div class="row">
    <div class="form-group col-md-12">
        {!! Form::label('name', __('Name'), ['class' => 'form-label']) !!}<span class="ss-label__required" aria-hidden="true">*</span>
        {!! Form::text('name', null, ['class' => 'form-control', 'required' => 'required', 'aria-describedby' => 'name-help']) !!}
        <x-ss.field-help for="name" />
    </div>
    <div class="form-group col-md-12">
        {!! Form::label('description', __('Description'), ['class' => 'form-label']) !!}<span class="ss-label__required" aria-hidden="true">*</span>
        {!! Form::textarea('description', null, [
            'class' => 'form-control autogrow',
            'required' => 'required',
            'rows' => '3', 'aria-describedby' => 'description-help']) !!}
        <x-ss.field-help for="description" />
    </div>
    <div class="pb-0 modal-footer">
        <input type="button" value="{{__('Cancel')}}" class="btn btn-badge btn-secondary" data-bs-dismiss="modal">
        <input type="submit" value="{{__('Create')}}" class="btn btn-badge btn-primary mx-1">
    </div>
</div>
{!! Form::close() !!}
