{!! Form::open(['route' => 'stores.store', 'method' => 'post', 'enctype' => 'multipart/form-data', 'autocomplete' => 'off']) !!}

    @if((auth()->user()->type == 'super admin') && (!empty($setting['chatgpt_key'])))
        <div class="d-flex justify-content-end">
            <a href="#" class="ss-btn ss-btn--secondary ss-btn--sm ai-btn" data-size="lg" data-ss-panel-open="ai-generate" data-ss-panel-url="{{ route('generate',['store']) }}" data-bs-toggle="tooltip" data-bs-placement="top" title="{{ __('Generate') }}" data-title="{{ __('Generate Content With AI') }}">
                <i class="ti ti-wand"></i> {{ __('Generate with AI') }}
            </a>
        </div>
    @endif

    @if((auth()->user()->type == 'admin') && $plan && ($plan->enable_chatgpt == 'on'))
        <div class="d-flex justify-content-end">
            <a href="#" class="ss-btn ss-btn--secondary ss-btn--sm ai-btn" data-size="lg" data-ss-panel-open="ai-generate" data-ss-panel-url="{{ route('generate',['store']) }}" data-bs-toggle="tooltip" data-bs-placement="top" title="{{ __('Generate') }}" data-title="{{ __('Generate Content With AI') }}">
                <i class="ti ti-wand"></i> {{ __('Generate with AI') }}
            </a>
        </div>
    @endif

    <div class="row">
        <div class="form-group col-md-12">
            {!! Form::label('storename', __('Store Name'), ['class' => 'form-label']) !!}
            {!! Form::text('storename', null, ['class' => 'form-control', 'id' => 'storename', 'placeholder' =>__('Enter Store Name'), 'required' => 'true']) !!}
        </div>

        @if (auth()->user()->type == 'super admin')
            <div class="form-group col-md-12">
                {!! Form::label('name', __('Name'), ['class' => 'form-label']) !!}
                {!! Form::text('name', null, ['class' => 'form-control','id'=>'name','placeholder'=>__('Enter Name'), 'required' => 'true', 'aria-describedby' => 'name-help']) !!}
                <x-ss.field-help for="name" />
            </div>
            <div class="form-group col-md-12">
                {!! Form::label('email', __('Email'), ['class' => 'form-label']) !!}
                {!! Form::email('email', null, ['class' => 'form-control','id'=>'email','placeholder' =>__('Enter Email'), 'required' => 'true', 'aria-describedby' => 'email-help']) !!}
                <x-ss.field-help for="email" />
            </div>
            <div class="form-group col-md-12">
                {!! Form::label('password', __('Password'), ['class' => 'form-label']) !!}
                {{Form::password('password',array('class'=>'form-control','id'=>'password','placeholder' =>__('Enter Password'), 'required' => 'true','aria-describedby'=>'password-help'))}}
                <x-ss.field-help for="password" />
            </div>
        @endif

        <div class="modal-footer pb-0">
            <input type="button" value="{{__('Cancel')}}" class="btn btn-badge btn-secondary" data-bs-dismiss="modal">
            <input type="submit" value="{{__('Create')}}" class="ss-btn ss-btn--primary mx-1">
        </div>
    </div>
{!! Form::close() !!}
