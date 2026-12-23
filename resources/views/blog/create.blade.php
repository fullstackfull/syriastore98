{{ Form::open(['route' => 'blog.store', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}

@if (isset(auth()->user()->currentPlan) && auth()->user()->currentPlan->enable_chatgpt == 'on')
    <div class="mb-1 d-flex justify-content-end">
        <a href="#" class="btn btn-primary me-2 ai-btn btn-badge" data-size="lg" data-ss-panel-open="ai-generate"
            data-ss-panel-url="{{ route('generate', ['blog']) }}" data-bs-toggle="tooltip" data-bs-placement="top"
            title="{{ __('Generate') }}" data-title="{{ __('Generate Content With AI') }}">
            <i class="ti ti-wand"></i> {{ __('Generate with AI') }}
        </a>
    </div>
@endif

<div class="row">
    <div class="form-group col-md-6">
        {!! Form::label('title', __('Title'), ['class' => 'form-label']) !!}<span class="ss-label__required" aria-hidden="true">*</span>
        {!! Form::text('title', old('title'), ['class' => 'form-control', 'required' => 'required', 'id' => 'title', 'aria-describedby' => 'title-help']) !!}
        <x-ss.field-help for="title" />
    </div>
    <div class="form-group col-md-6">
        {{ Form::label('slug', __('Slug'), ['class' => 'form-label']) }}
        {{ Form::text('slug', null, ['class' => 'form-control', 'id' => 'slug', 'aria-describedby' => 'slug-help']) }}
        <x-ss.field-help for="slug" />
    </div>
    <div class="form-group col-md-12">
        {!! Form::label('short_description', __('Short Description'), ['class' => 'form-label']) !!}<span class="ss-label__required" aria-hidden="true">*</span>
        {!! Form::text('short_description', old('short_description'), [
            'class' => 'form-control',
            'required' => 'required',
            'id' => 'short_description', 'aria-describedby' => 'short_description-help']) !!}
        <x-ss.field-help for="short_description" />
    </div>
    <div class="form-group col-md-12">
        {!! Form::label('content', __('Content'), ['class' => 'form-label']) !!}
        {!! Form::textarea('content', old('content'), ['class' => 'form-control  summernote-simple-product', 'rows' => 1, 'id' => 'content']) !!}
    </div>
    <div class="form-group col-md-6">
        {!! Form::label('category_id', __('Category'), ['class' => 'form-label']) !!}
        {!! Form::select('category_id', $blogCategoryList, old('category_id'), [
            'class' => 'form-control select category',
            'data-role' => 'tagsinput',
            'id' => 'category_id',
            'name' => 'category_id',
            'placeholder' => __('Select Option'), 'aria-describedby' => 'category_id-help']) !!}
        <x-ss.field-help for="category_id" />
    </div>

    <div class="form-group col-md-5">
        {!! Form::label('upload_cover_image', __('Cover Image'), ['class' => 'form-label']) !!}
        <label for="upload_cover_image" class="image-upload bg-primary pointer w-100">
            <i class="px-1 ti ti-upload"></i> {{ __('Choose File Here') }}
        </label>
        <input type="file" name="cover_image" id="upload_cover_image" class="ss-visually-hidden">
    </div>
</div>

<div class="pb-0 modal-footer">
    <input type="button" value="{{__('Cancel')}}" class="btn btn-secondary btn-badge" data-bs-dismiss="modal">
    <input type="submit" value="{{__('Create')}}" class="btn btn-primary btn-badge mx-1">
</div>
{!! Form::close() !!}

