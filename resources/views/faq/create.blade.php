{{ Form::open(['route' => 'faqs.store', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}
<div class="row">
    <div class="form-group col-md-12">
        {!! Form::label('topic', __('Topic'), ['class' => 'form-label']) !!}<span class="ss-label__required" aria-hidden="true">*</span>
        {!! Form::text('topic', old('topic'), ['class' => 'form-control', 'required' => 'required', 'aria-describedby' => 'topic-help']) !!}
        <x-ss.field-help for="topic" />
    </div>
</div>

<div class="pb-0 modal-footer">
    <input type="button" value="{{__('Cancel')}}" class="btn btn-secondary btn-badge" data-bs-dismiss="modal">
    <input type="submit" value="{{__('Create')}}" class="btn btn-primary btn-badge mx-1">
</div>
{!! Form::close() !!}
