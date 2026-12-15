{{-- PRD-002 — THE MERCHANT'S REUSABLE PRODUCT TEMPLATES, and their store's business type.

     WHAT THIS SCREEN REPLACES, and the honest answer is "nothing a merchant could reach". The
     owner's `J61` authorised the business-type allowlist and the product-template architecture, and
     `App\Support\Catalogue\BusinessTypeRegistry` delivered all of it with no caller in the
     application at all. Templates themselves had no storage, no screen and no route.

     THE TWO CARDS ARE OWNED BY DIFFERENT PEOPLE AND THE SCREEN SAYS SO. The templates are the
     merchant's and they can make as many as they need. The business type is the platform owner's
     list, which ships EMPTY by decision -- "do not invent an authoritative market taxonomy" -- so
     that card renders an honest empty state naming the platform rather than a taxonomy somebody
     made up, and it does not pretend the merchant can fix it.

     NOTHING ON THIS SCREEN IS A PRICE, A NAME OR A BACKORDER CHOICE. The template fields are
     exactly the classification and logistics defaults a shop repeats; `ProductTemplate`'s own
     docblock records the three families that are deliberately absent and why, the backorder radio
     chief among them -- `INV-004` is "prevent selling above available by default", and a template
     that could pre-select "allow" would make overselling a whole catalogue's default from a screen
     that never says the word.

     APPLYING A TEMPLATE IS A LINK TO THE ORDINARY CREATE FORM with `?template=<key>`, so there is
     one write path into `products` and this screen has none. The link is a GET that writes nothing.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain zero
     slot references, so the slot shape renders empty chrome at HTTP 200
     (`tests/Unit/Ui/SlotLayoutViewsRenderTest`). --}}
@extends('layouts.app')

@section('page-title', __('Product templates'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('product.index') }}">{{ __('Product') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Product templates') }}</li>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-5">
            <x-ss.card :title="__('Your templates')"
                :note="__('A template fills in the parts of a new product that are the same every time. It does not create anything on its own.')">
                @if (count($templates) === 0)
                    <x-ss.empty icon="layout-grid" :title="__('No templates yet')"
                        :body="__('Save the defaults you repeat on every product, then start each new product from them.')" />
                @else
                    <ul class="list-unstyled mb-0">
                        @foreach ($templates as $key => $template)
                            <li class="border-bottom pb-3 mb-3">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                                    <div>
                                        <div class="fw-semibold">{{ $template->label() }}</div>
                                        <div class="ss-muted">
                                            {{ __('Defaults set: :count', ['count' => $template->statedCount()]) }}
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2">
                                        @permission('Create Product')
                                            <a class="ss-btn ss-btn--primary ss-btn--sm"
                                                href="{{ route('product.create', ['template' => $key]) }}"
                                                aria-label="{{ __('Create a product from :name', ['name' => $template->label()]) }}">
                                                <i class="ti ti-plus" aria-hidden="true"></i>
                                                <span>{{ __('New product from this') }}</span>
                                            </a>
                                        @endpermission

                                        @permission('Edit Products')
                                            {{-- DELETE, never GET: a GET that writes is flipped by an
                                                 image tag on any page a signed-in merchant visits. --}}
                                            <form method="POST"
                                                action="{{ route('product-template.destroy', ['key' => $key]) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit"
                                                    class="ss-btn ss-btn--danger-quiet ss-btn--sm show_confirm"
                                                    data-confirm-tone="danger"
                                                    data-confirm="{{ __('Remove this template?') }}"
                                                    data-text="{{ __('Products already created from it are not changed.') }}"
                                                    data-text-yes="{{ __('Remove') }}"
                                                    data-text-no="{{ __('Cancel') }}"
                                                    aria-label="{{ __('Remove the template :name', ['name' => $template->label()]) }}">
                                                    <i class="ti ti-trash" aria-hidden="true"></i>
                                                    <span>{{ __('Remove') }}</span>
                                                </button>
                                            </form>
                                        @endpermission
                                    </div>
                                </div>

                                {{-- WHAT THE TEMPLATE ACTUALLY SAYS, printed from the merchant's own
                                     catalogue. A default whose row has since been deleted is shown as
                                     gone rather than hidden: a template the merchant cannot see is a
                                     template they cannot correct. No name is ever guessed. --}}
                                <dl class="ss-deflist mb-0 mt-2">
                                    @foreach ([
                                        'category_id' => [__('Category'), 'categories'],
                                        'brand_id' => [__('Brand'), 'brands'],
                                        'label_id' => [__('Label'), 'labels'],
                                        'shipping_id' => [__('Shipping'), 'shippings'],
                                    ] as $field => $pair)
                                        @if ($template->has($field))
                                            @php($row = $choices[$pair[1]]->firstWhere('id', $template->value($field)))
                                            <dt>{{ $pair[0] }}</dt>
                                            <dd>
                                                @if ($row === null)
                                                    <span class="ss-muted">{{ __('No longer in your catalogue') }}</span>
                                                @else
                                                    {{ $row->name }}
                                                @endif
                                            </dd>
                                        @endif
                                    @endforeach

                                    @foreach ([
                                        'tag_ids' => [__('Tags'), 'tags'],
                                        'tax_ids' => [__('Taxes'), 'taxes'],
                                    ] as $field => $pair)
                                        @if ($template->has($field))
                                            <dt>{{ $pair[0] }}</dt>
                                            <dd>
                                                @foreach ($template->value($field) as $memberId)
                                                    @php($row = $choices[$pair[1]]->firstWhere('id', $memberId))
                                                    <span class="ss-chip">
                                                        @if ($row === null)
                                                            {{ __('No longer in your catalogue') }}
                                                        @else
                                                            {{ $row->name }}
                                                        @endif
                                                    </span>
                                                @endforeach
                                            </dd>
                                        @endif
                                    @endforeach

                                    @if ($template->has('tax_status'))
                                        <dt>{{ __('Tax Status') }}</dt>
                                        <dd>{{ __($template->value('tax_status') === 'taxable' ? 'Taxable' : ($template->value('tax_status') === 'shipping_only' ? 'Shipping Only' : 'None')) }}</dd>
                                    @endif

                                    @if ($template->has('status'))
                                        <dt>{{ __('Status') }}</dt>
                                        <dd>{{ $template->value('status') ? __('Published') : __('Draft') }}</dd>
                                    @endif

                                    @if ($template->has('track_stock'))
                                        <dt>{{ __('Stock') }}</dt>
                                        <dd>{{ $template->value('track_stock') ? __('Counted') : __('Not counted') }}</dd>
                                    @endif
                                </dl>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ss.card>

            {{-- ─────────────────────────────────────────────── THE PLATFORM OWNER'S BUSINESS TYPES --}}
            <x-ss.card :title="__('Business type')" class="mt-4"
                :note="__('What kind of shop this is. The platform decides which kinds exist.')">
                @if ($businessTypes === [])
                    <x-ss.empty icon="building-store" :title="__('No business types yet')"
                        :body="__('No business types are configured on this platform yet. Your templates work without one.')" />
                @else
                    @permission('Edit Products')
                        <form method="POST" action="{{ route('product-template.business-type') }}">
                            @csrf
                            <div class="ss-field">
                                <label class="ss-label" for="business_type">{{ __('Business type') }}</label>
                                <select class="ss-input" id="business_type" name="business_type"
                                    aria-describedby="business_type-help">
                                    @foreach ($businessTypes as $type)
                                        <option value="{{ $type }}" @selected($businessType === $type)>
                                            {{ \App\Support\Catalogue\BusinessTypeRegistry::labelFor($type) }}
                                        </option>
                                    @endforeach
                                </select>
                                <x-ss.field-help for="business_type">
                                    {{ __('Choosing a type offers you its suggested template names. It changes nothing a shopper sees.') }}
                                </x-ss.field-help>
                            </div>
                            <div class="ss-actionbar mt-3">
                                <button type="submit" class="ss-btn ss-btn--primary">
                                    <i class="ti ti-device-floppy" aria-hidden="true"></i>
                                    <span>{{ __('Save business type') }}</span>
                                </button>
                            </div>
                        </form>
                    @endpermission
                @endif

                @if ($suggested !== [])
                    <p class="ss-muted mt-3 mb-1">{{ __('Suggested templates for this business type:') }}</p>
                    <ul class="list-unstyled mb-0">
                        @foreach ($suggested as $name)
                            <li><span class="ss-chip">{{ $name }}</span></li>
                        @endforeach
                    </ul>
                @endif
            </x-ss.card>
        </div>

        <div class="col-xl-7">
            @permission('Edit Products')
                <x-ss.card :title="__('Save a template')"
                    :note="__('Choose only what is the same on every product you will create from it. Leave the rest alone and the product form keeps its own defaults.')">
                    <form method="POST" action="{{ route('product-template.store') }}">
                        @csrf

                        <div class="ss-field">
                            <label class="ss-label" for="label">{{ __('Template name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="text" class="ss-input" id="label" name="label" maxlength="120"
                                aria-describedby="label-help">
                            <x-ss.field-help for="label">
                                {{ __('What you will recognise it by — not the name of the products it creates.') }}
                            </x-ss.field-help>
                        </div>

                        <div class="row">
                            <div class="col-md-6 ss-field">
                                <label class="ss-label" for="category_id">{{ __('Category') }}</label>
                                <select class="ss-input" id="category_id" name="category_id">
                                    <option value="">{{ __('Leave to the product form') }}</option>
                                    @foreach ($choices['categories'] as $row)
                                        <option value="{{ $row->id }}">{{ $row->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6 ss-field">
                                <label class="ss-label" for="shipping_id">{{ __('Shipping') }}</label>
                                <select class="ss-input" id="shipping_id" name="shipping_id">
                                    <option value="">{{ __('Leave to the product form') }}</option>
                                    @foreach ($choices['shippings'] as $row)
                                        <option value="{{ $row->id }}">{{ $row->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6 ss-field">
                                <label class="ss-label" for="brand_id">{{ __('Brand') }}</label>
                                <select class="ss-input" id="brand_id" name="brand_id">
                                    <option value="">{{ __('Leave to the product form') }}</option>
                                    @foreach ($choices['brands'] as $row)
                                        <option value="{{ $row->id }}">{{ $row->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6 ss-field">
                                <label class="ss-label" for="label_id">{{ __('Label') }}</label>
                                <select class="ss-input" id="label_id" name="label_id">
                                    <option value="">{{ __('Leave to the product form') }}</option>
                                    @foreach ($choices['labels'] as $row)
                                        <option value="{{ $row->id }}">{{ $row->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6 ss-field">
                                <label class="ss-label" for="tax_status">{{ __('Tax Status') }}</label>
                                <select class="ss-input" id="tax_status" name="tax_status">
                                    <option value="">{{ __('Leave to the product form') }}</option>
                                    <option value="taxable">{{ __('Taxable') }}</option>
                                    <option value="shipping_only">{{ __('Shipping Only') }}</option>
                                    <option value="none">{{ __('None') }}</option>
                                </select>
                            </div>
                        </div>

                        {{-- THE TWO MULTIPLE CHOICES ARE CHECKBOX LISTS AND NOT MULTI-SELECTS, for a
                             reason that is accessibility rather than taste: a native multiple select
                             needs a modifier key to pick a second option and gives no indication that
                             it does, so a merchant on a touch screen can choose exactly one tax and
                             believe that is the limit. Each box also posts nothing when unticked,
                             which is how "this template says nothing about taxes" arrives as the
                             absent key the parser is written for. --}}
                        <fieldset class="ss-field">
                            <legend class="ss-label">{{ __('Tags') }}</legend>
                            @if ($choices['tags']->isEmpty())
                                <p class="ss-muted mb-0">{{ __('You have no tags yet.') }}</p>
                            @else
                                @foreach ($choices['tags'] as $row)
                                    <div class="form-check">
                                        <input type="checkbox" class="form-check-input"
                                            id="tag-{{ $row->id }}" name="tag_ids[]" value="{{ $row->id }}">
                                        <label class="form-check-label" for="tag-{{ $row->id }}">{{ $row->name }}</label>
                                    </div>
                                @endforeach
                            @endif
                        </fieldset>

                        <fieldset class="ss-field">
                            <legend class="ss-label">{{ __('Taxes') }}</legend>
                            @if ($choices['taxes']->isEmpty())
                                <p class="ss-muted mb-0">{{ __('You have no taxes yet.') }}</p>
                            @else
                                @foreach ($choices['taxes'] as $row)
                                    <div class="form-check">
                                        <input type="checkbox" class="form-check-input"
                                            id="tax-{{ $row->id }}" name="tax_ids[]" value="{{ $row->id }}">
                                        <label class="form-check-label" for="tax-{{ $row->id }}">{{ $row->name }}</label>
                                    </div>
                                @endforeach
                            @endif
                        </fieldset>

                        {{-- THE HIDDEN INPUT BEFORE EACH CHECKBOX IS WHAT MAKES A STATED "NO"
                             DIFFERENT FROM SILENCE, and it is the same pair the create form uses.
                             Posting only the checkbox would mean an unticked box said nothing, so a
                             merchant could never save a template that creates DRAFT products. --}}
                        <div class="row">
                            <div class="col-md-6 ss-field">
                                <input type="hidden" name="status" value="0">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="status" name="status" value="1">
                                    <label class="form-check-label" for="status">{{ __('Publish the product straight away') }}</label>
                                </div>
                            </div>
                            <div class="col-md-6 ss-field">
                                <input type="hidden" name="track_stock" value="0">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="track_stock" name="track_stock" value="1">
                                    <label class="form-check-label" for="track_stock">{{ __('Count this product\'s stock') }}</label>
                                </div>
                            </div>
                        </div>

                        <div class="ss-actionbar mt-3">
                            <button type="submit" class="ss-btn ss-btn--primary">
                                <i class="ti ti-device-floppy" aria-hidden="true"></i>
                                <span>{{ __('Save template') }}</span>
                            </button>
                        </div>
                    </form>
                </x-ss.card>
            @endpermission
        </div>
    </div>
@endsection
