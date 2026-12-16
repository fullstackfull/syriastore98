{{-- PRD-003 — the customisations a shopper can give for ONE product: text, a file, a colour or a
     chosen option.

     WHAT THIS SCREEN REPLACES. `AdditionalFieldInCheckout` and `AdditionalCustomFields` put these
     fields on the CHECKOUT, keyed on `order_id`, with ONE `checkout_attachments` row per order —
     so two personalised products in one basket shared a single answer and a single file, and
     neither vocabulary offered COLOUR at all. A field here belongs to a product, and the shopper's
     answer belongs to a cart line, so two lines in one basket each carry their own.

     NO PRICE FIELD, DELIBERATELY. The customisation price is PRD-004 and belongs to another lane
     (`PRICE-003`). `ProductCustomisationController`'s docblock names the two places the column
     goes when that lane adds it; adding an input here would commit the schema ahead of it.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain
     zero `$slot` references, so the slot shape renders empty chrome at HTTP 200
     (`tests/Unit/Ui/SlotLayoutViewsRenderTest`). --}}
@extends('layouts.app')

@section('page-title', __('Product Customisations'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('product.index') }}">{{ __('Product') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ $product->name }}</li>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-7">
            <x-ss.card :title="__('Customisations')"
                :note="__('What a shopper can tell you, or send you, when they buy this product.')">
                @if ($fields->isEmpty())
                    <x-ss.empty icon="brush" :title="__('No customisations yet')"
                        :body="__('Add one so a shopper can give you an engraving, a colour or a file with their order.')" />
                @else
                    <div class="ss-table-wrap">
                        <table class="table ss-table mb-0">
                            <caption class="visually-hidden">
                                {{ __('The customisations this product offers, what kind each one is, and whether it must be filled in') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Label') }}</th>
                                    <th scope="col">{{ __('Type') }}</th>
                                    <th scope="col">{{ __('Extra charge') }}</th>
                                    <th scope="col">{{ __('Required') }}</th>
                                    <th scope="col">{{ __('Status') }}</th>
                                    <th scope="col">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($fields as $field)
                                    <tr>
                                        <th scope="row">
                                            {{ $field->label }}
                                            @if ($field->help_text)
                                                <span class="d-block ss-muted">{{ $field->help_text }}</span>
                                            @endif
                                        </th>
                                        <td>
                                            {{ $types[$field->type] ?? $field->type }}
                                            @if ($field->optionList() !== [])
                                                <span class="ss-chips d-block mt-1">
                                                    @foreach ($field->optionList() as $option)
                                                        @if ($field->type === \App\Support\Catalogue\CustomisationFieldType::COLOUR)
                                                            {{-- The swatch is NOT the only signal: the
                                                                 label is printed beside it, because
                                                                 colour alone must not carry meaning
                                                                 (WCAG 1.4.1) and two of a merchant's
                                                                 reds are one hue to most readers. --}}
                                                            <span class="ss-chip ss-chip--static">
                                                                <span class="ss-swatch" aria-hidden="true"
                                                                    style="background: {{ $option['value'] }}"></span>
                                                                {{ $option['label'] }}
                                                            </span>
                                                        @else
                                                            <span class="ss-chip ss-chip--static">{{ $option['label'] }}</span>
                                                        @endif
                                                    @endforeach
                                                </span>
                                            @endif
                                        </td>
                                        <td>
                                            {{-- `PRICE-003`. TWO KINDS OF CHARGE AND THEY ARE NOT
                                                 THE SAME SENTENCE: a flat amount on the field
                                                 itself is charged whatever the shopper answers; an
                                                 amount on an OPTION is charged only when that
                                                 option is the one chosen. A merchant reading this
                                                 column has to be able to tell which they set. --}}
                                            @if ($field->hasFlatCharge())
                                                <span class="ss-amount">{{ SetNumberFormat($field->flatCharge()) }}</span>
                                                <span class="d-block ss-muted">{{ __('per item') }}</span>
                                            @elseif ($field->hasPricedOption())
                                                <span class="ss-muted">{{ __('Depends on the option') }}</span>
                                            @else
                                                <span class="ss-muted">{{ __('No charge') }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            {{ $field->isRequired() ? __('Yes') : __('No') }}
                                        </td>
                                        <td>
                                            <x-ss.status-badge :tone="$field->status ? 'success' : 'neutral'"
                                                :label="$field->status ? __('Active') : __('Inactive')" />
                                        </td>
                                        <td>
                                            @permission('Edit Products')
                                                {{-- A DELETE through a real form, never a GET link. --}}
                                                <form method="POST"
                                                    action="{{ route('product-customisation.destroy', [$product->id, $field->id]) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    {{-- The shared confirmation, for the reason recorded on the collection list:
                                                         `ConfirmationDialogContractTest` refuses a new raw `confirm()`, which cannot be
                                                         translated or mirrored. The message is the one a merchant needs to read before
                                                         retiring a field -- past orders keep what was engraved on them. --}}
                                                    <button type="button"
                                                        class="ss-btn ss-btn--danger-quiet ss-btn--sm show_confirm"
                                                        data-confirm-tone="danger"
                                                        data-confirm="{{ __('Delete this customisation?') }}"
                                                        data-text="{{ __('Answers already given on past orders are kept.') }}"
                                                        data-text-yes="{{ __('Delete') }}"
                                                        data-text-no="{{ __('Cancel') }}"
                                                        aria-label="{{ __('Delete :name', ['name' => $field->label]) }}">
                                                        <i class="ti ti-trash" aria-hidden="true"></i>
                                                        <span>{{ __('Delete') }}</span>
                                                    </button>
                                                </form>
                                            @endpermission
                                        </td>
                                    </tr>
                                    @permission('Edit Products')
                                        <tr>
                                            {{-- SIX columns, matching the header. A `colspan` that
                                                 disagrees with the header count is not a cosmetic
                                                 fault: it re-associates every cell below it for a
                                                 screen reader walking the table. --}}
                                            <td colspan="6" class="ss-table__subcell">
                                                <x-ss.advanced-fields
                                                    :title="__('Edit :name', ['name' => $field->label])"
                                                    :fields="[]">
                                                    <form method="POST"
                                                        action="{{ route('product-customisation.update', [$product->id, $field->id]) }}">
                                                        @csrf
                                                        @method('PUT')

                                                        <div class="ss-field">
                                                            <label class="ss-label" for="edit-label-{{ $field->id }}">{{ __('Label') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                                            <input type="text" name="label" id="edit-label-{{ $field->id }}"
                                                                class="ss-input" maxlength="191" value="{{ $field->label }}">
                                                        </div>

                                                        <div class="ss-field">
                                                            <label class="ss-label" for="edit-type-{{ $field->id }}">{{ __('Type') }}</label>
                                                            <select name="type" id="edit-type-{{ $field->id }}" class="ss-select">
                                                                @foreach ($types as $typeValue => $typeLabel)
                                                                    <option value="{{ $typeValue }}" @selected($field->type === $typeValue)>{{ $typeLabel }}</option>
                                                                @endforeach
                                                            </select>
                                                        </div>

                                                        <div class="ss-field">
                                                            <label class="ss-label" for="edit-help-{{ $field->id }}">{{ __('Hint for the shopper') }}</label>
                                                            <input type="text" name="help_text" id="edit-help-{{ $field->id }}"
                                                                class="ss-input" maxlength="255" value="{{ $field->help_text }}">
                                                        </div>

                                                        <div class="ss-field">
                                                            <label class="ss-label" for="edit-maxlength-{{ $field->id }}">{{ __('Longest answer (characters)') }}</label>
                                                            <input type="number" name="max_length" id="edit-maxlength-{{ $field->id }}"
                                                                class="ss-input" min="1" max="65535" value="{{ $field->max_length }}">
                                                        </div>

                                                        <div class="ss-field">
                                                            <label class="ss-label" for="edit-surcharge-{{ $field->id }}">{{ __('Charge for this customisation') }}</label>
                                                            <input type="number" name="surcharge" id="edit-surcharge-{{ $field->id }}"
                                                                class="ss-input" min="0" step="0.01"
                                                                value="{{ $field->hasFlatCharge() ? $field->flatCharge() : '' }}"
                                                                aria-describedby="edit-surcharge-help-{{ $field->id }}">
                                                            <x-ss.field-help for="edit-surcharge-{{ $field->id }}">
                                                                {{ __('Charged once for each item in the basket. Leave empty for no charge.') }}
                                                            </x-ss.field-help>
                                                        </div>

                                                        <fieldset class="ss-choicegroup">
                                                            <legend class="ss-form-legend">{{ __('Options') }}</legend>
                                                            @php $ssOptions = $field->optionList(); @endphp
                                                            @for ($o = 0; $o < max(4, count($ssOptions)); $o++)
                                                                @php $ssOption = $ssOptions[$o] ?? ['value' => '', 'label' => '', 'surcharge' => null]; @endphp
                                                                <div class="ss-choice">
                                                                    <label class="ss-visually-hidden" for="edit-option-value-{{ $field->id }}-{{ $o }}">
                                                                        {{ __('Option :n value', ['n' => $o + 1]) }}
                                                                    </label>
                                                                    <input type="text" class="ss-input"
                                                                        id="edit-option-value-{{ $field->id }}-{{ $o }}"
                                                                        name="options[{{ $o }}][value]" maxlength="64"
                                                                        value="{{ $ssOption['value'] ?? '' }}">
                                                                    <label class="ss-visually-hidden" for="edit-option-label-{{ $field->id }}-{{ $o }}">
                                                                        {{ __('Option :n name', ['n' => $o + 1]) }}
                                                                    </label>
                                                                    <input type="text" class="ss-input"
                                                                        id="edit-option-label-{{ $field->id }}-{{ $o }}"
                                                                        name="options[{{ $o }}][label]" maxlength="191"
                                                                        value="{{ $ssOption['label'] ?? '' }}">
                                                                    <label class="ss-visually-hidden" for="edit-option-surcharge-{{ $field->id }}-{{ $o }}">
                                                                        {{ __('Option :n charge', ['n' => $o + 1]) }}
                                                                    </label>
                                                                    <input type="number" class="ss-input"
                                                                        id="edit-option-surcharge-{{ $field->id }}-{{ $o }}"
                                                                        name="options[{{ $o }}][surcharge]" min="0" step="0.01"
                                                                        value="{{ $ssOption['surcharge'] ?? '' }}"
                                                                        placeholder="{{ __('Extra charge') }}">
                                                                </div>
                                                            @endfor
                                                        </fieldset>

                                                        <div class="ss-field">
                                                            {{-- The hidden `0` companions, for the reason recorded on the
                                                                 create form below: an unticked checkbox posts nothing, so
                                                                 without them neither switch could ever be turned off. --}}
                                                            <input type="hidden" name="required" value="0">
                                                            <x-ss.switch name="required" :id="'edit-required-' . $field->id"
                                                                :label="__('A shopper must fill this in')" :checked="$field->isRequired()" />
                                                            <input type="hidden" name="status" value="0">
                                                            <x-ss.switch name="status" :id="'edit-status-' . $field->id"
                                                                :label="__('Active')" :checked="(bool) $field->status" />
                                                        </div>

                                                        <div class="ss-actionbar mt-3">
                                                            <button type="submit" class="ss-btn ss-btn--primary">{{ __('Save') }}</button>
                                                        </div>
                                                    </form>
                                                </x-ss.advanced-fields>
                                            </td>
                                        </tr>
                                    @endpermission
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ss.card>
        </div>

        <div class="col-xl-5">
            @permission('Edit Products')
                <x-ss.card :title="__('Add a customisation')">
                    <form method="POST" action="{{ route('product-customisation.store', $product->id) }}">
                        @csrf

                        <div class="ss-field">
                            {{-- The marker sits AFTER the label for the reason recorded in
                                 `product_collection/_form.blade.php`: `Form::label()` escapes its
                                 text, so a span inside it would print as literal markup. --}}
                            {!! Form::label('label', __('Label'), ['class' => 'ss-label']) !!}<span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="text" name="label" id="label" class="ss-input" maxlength="191"
                                required placeholder="{{ __('For example: Engraving text') }}">
                        </div>

                        <div class="ss-field">
                            {!! Form::label('type', __('Type'), ['class' => 'ss-label']) !!}
                            {{-- THE VOCABULARY COMES FROM `CustomisationFieldType`, which is the
                                 single list. `AdditionalCustomFields` keeps THREE hand-copied
                                 `$types` arrays — one per handler — and they disagree with each
                                 other; that is the defect this constant exists to not repeat. --}}
                            <select name="type" id="type" class="ss-select" aria-describedby="type-help">
                                @foreach ($types as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-ss.field-help for="type">
                                {{ __('A colour or a choice needs a list of options below. Text and file do not.') }}
                            </x-ss.field-help>
                        </div>

                        <div class="ss-field">
                            {!! Form::label('help_text', __('Hint for the shopper'), ['class' => 'ss-label']) !!}
                            <input type="text" name="help_text" id="help_text" class="ss-input" maxlength="255">
                        </div>

                        <div class="ss-field">
                            {!! Form::label('max_length', __('Longest answer (characters)'), ['class' => 'ss-label']) !!}
                            {{-- CHARACTERS, not bytes. The service counts with `mb_strlen`, so an
                                 Arabic answer is not refused at half the length of an English one. --}}
                            <input type="number" name="max_length" id="max_length" class="ss-input"
                                min="1" max="65535" aria-describedby="max_length-help">
                            <x-ss.field-help for="max_length">
                                {{ __('Leave empty for no limit. Counted in characters, so Arabic and English are limited the same.') }}
                            </x-ss.field-help>
                        </div>

                        <div class="ss-field">
                            {!! Form::label('surcharge', __('Charge for this customisation'), ['class' => 'ss-label']) !!}
                            {{-- `PRICE-003`. PER ITEM, NOT PER ORDER LINE -- two of the same
                                 engraved mug are charged twice. `step="0.01"` so a browser's own
                                 number control does not round a merchant's 2.50 to 3, and `min="0"`
                                 because a customisation that gives money back is a discount and
                                 belongs in the discount stack, not here. The server refuses a
                                 negative regardless; the attribute is the courtesy, not the
                                 control. --}}
                            <input type="number" name="surcharge" id="surcharge" class="ss-input"
                                min="0" step="0.01" aria-describedby="surcharge-help">
                            <x-ss.field-help for="surcharge">
                                {{ __('Charged once for each item in the basket. Leave empty for no charge.') }}
                            </x-ss.field-help>
                        </div>

                        <fieldset class="ss-choicegroup">
                            <legend class="ss-form-legend">{{ __('Options') }}</legend>
                            <p class="ss-help">
                                {{ __('Only for a colour or a choice. Give each option a value and a name the shopper reads.') }}
                            </p>
                            @for ($i = 0; $i < 4; $i++)
                                <div class="ss-choice">
                                    <label class="ss-visually-hidden" for="option-value-{{ $i }}">
                                        {{ __('Option :n value', ['n' => $i + 1]) }}
                                    </label>
                                    <input type="text" class="ss-input" id="option-value-{{ $i }}"
                                        name="options[{{ $i }}][value]" maxlength="64"
                                        placeholder="{{ __('#1f6feb or a value') }}">
                                    <label class="ss-visually-hidden" for="option-label-{{ $i }}">
                                        {{ __('Option :n name', ['n' => $i + 1]) }}
                                    </label>
                                    <input type="text" class="ss-input" id="option-label-{{ $i }}"
                                        name="options[{{ $i }}][label]" maxlength="191"
                                        placeholder="{{ __('Name the shopper reads') }}">
                                    <label class="ss-visually-hidden" for="option-surcharge-{{ $i }}">
                                        {{ __('Option :n charge', ['n' => $i + 1]) }}
                                    </label>
                                    {{-- An amount HERE is charged only when this option is the one
                                         chosen, and it overrides the field's flat amount rather
                                         than adding to it -- see `CustomisationSurcharge`. --}}
                                    <input type="number" class="ss-input" id="option-surcharge-{{ $i }}"
                                        name="options[{{ $i }}][surcharge]" min="0" step="0.01"
                                        placeholder="{{ __('Extra charge') }}">
                                </div>
                            @endfor
                        </fieldset>

                        <div class="ss-field">
                            {{-- The hidden `0` companions are load-bearing: an unchecked checkbox
                                 sends nothing at all, so without them neither switch could ever be
                                 turned back off. --}}
                            <input type="hidden" name="required" value="0">
                            <x-ss.switch name="required" :label="__('A shopper must fill this in')" :checked="false" />
                            <input type="hidden" name="status" value="0">
                            <x-ss.switch name="status" :label="__('Active')" :checked="true" />
                        </div>

                        <div class="ss-actionbar mt-3">
                            <button type="submit" class="ss-btn ss-btn--primary">{{ __('Add') }}</button>
                        </div>
                    </form>
                </x-ss.card>
            @endpermission
        </div>
    </div>
@endsection
