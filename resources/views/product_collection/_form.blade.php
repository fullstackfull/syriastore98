{{-- PRD-006 — the one form both the create and the edit screen render.

     ONE PARTIAL AND NOT TWO COPIES. The sibling catalogue screens ship create.blade.php and
     edit.blade.php as near-duplicates, and that is how `AdditionalCustomFields` ended up with
     THREE hand-copied type vocabularies that disagree with each other — the measured defect
     PRD-003 exists to repair. A field added here appears on both screens or on neither.

     THE WHOLE FORM IS WRAPPED IN `data-ss-theme="light"` ONLY INSIDE A MODAL, and this form is a
     full page rather than a modal, so it is NOT wrapped: the host's Bootstrap modal keeps a white
     `.modal-content` even in dark mode, which is why `category/create.blade.php:45` pins its
     children to the light tokens. A page has no such parent, and forcing light here would give a
     dark-mode merchant a white form on a dark page — the inverse of the defect that rule fixes.

     Expects: $collection (null on create), $products, $chosen, $kinds, $sorts, $ruleFields,
     $ruleOperators, $ruleOperatorLabels, $ruleReferences. --}}

@php
    $existingRules = $collection ? (array) ($collection->rules ?? []) : [];
    // A blank row so the form is usable with no JavaScript at all. Server-side `CollectionRule::clean()`
    // drops it, so an untouched blank row costs nothing.
    $ruleRows = $existingRules === [] ? [['field' => '', 'operator' => '', 'value' => '']] : $existingRules;
@endphp

<div class="row">
    <div class="ss-field col-md-8">
        {{-- THE MARKER SITS AFTER THE LABEL, NOT INSIDE ITS TEXT: `Form::label()` escapes its text
             unless a fourth argument says otherwise, so a `<span>` inside would print as literal
             markup. `RequiredFieldMarkerTest` judges one field wrapper at a time and refuses a
             `required` control whose block carries no `ss-label__required`, because a required
             field with no visible marker is only discoverable by submitting the form and reading
             the browser's own refusal, which is not translated. --}}
        {!! Form::label('name', __('Name'), ['class' => 'ss-label']) !!}<span class="ss-label__required" aria-hidden="true">*</span>
        {!! Form::text('name', $collection->name ?? null, [
            'class' => 'ss-input',
            'required' => 'required',
            'maxlength' => 191,
            'placeholder' => __('Enter collection name'),
        ]) !!}
    </div>

    <div class="ss-field col-md-4">
        {!! Form::label('kind', __('Type'), ['class' => 'ss-label']) !!}
        {!! Form::select('kind', $kinds, $collection->kind ?? \App\Support\Catalogue\CollectionKind::MANUAL, [
            'class' => 'ss-select',
            'id' => 'collection-kind',
            'aria-describedby' => 'kind-help',
        ]) !!}
        <x-ss.field-help for="kind">
            {{ __('A manual collection holds the products you pick. A smart collection holds whatever matches its rules.') }}
        </x-ss.field-help>
    </div>

    <div class="ss-field col-md-12">
        {!! Form::label('description', __('Description'), ['class' => 'ss-label']) !!}
        {!! Form::textarea('description', $collection->description ?? null, [
            'class' => 'ss-textarea',
            'rows' => 2,
        ]) !!}
    </div>

    <div class="ss-field col-md-6">
        {!! Form::label('product_sort', __('Order products by'), ['class' => 'ss-label']) !!}
        {!! Form::select('product_sort', $sorts, $collection->product_sort ?? null, ['class' => 'ss-select']) !!}
    </div>

    <div class="ss-field col-md-6">
        {{-- The hidden `0` companion is load-bearing: an unchecked checkbox sends NOTHING, so
             without it a merchant could never turn a collection off again. --}}
        {!! Form::hidden('status', 0) !!}
        <x-ss.switch name="status" :label="__('Active')" :checked="$collection ? (bool) $collection->status : true" />
    </div>
</div>

{{-- ------------------------------------------------------------------------------------------ --}}
{{-- MANUAL: the product picker                                                                  --}}
{{-- ------------------------------------------------------------------------------------------ --}}

<fieldset class="ss-choicegroup mt-3" id="collection-manual">
    <legend class="ss-form-legend">{{ __('Products in this collection') }}</legend>

    @if ($products->isEmpty())
        <p class="ss-muted mb-0">{{ __('This store has no products to add yet.') }}</p>
    @else
        {{-- A multiple <select> and not a list of checkboxes: a catalogue can run to hundreds of
             products and a checkbox list of that length is unusable with a keyboard. The `size`
             keeps it from collapsing to a one-line control that hides the current selection. --}}
        {!! Form::select('products[]', $products, $chosen, [
            'class' => 'ss-select',
            'multiple' => 'multiple',
            'size' => 10,
            'id' => 'collection-products',
            'aria-describedby' => 'collection-products-help',
        ]) !!}
        <p class="ss-help" id="collection-products-help">
            {{ __('The order you pick them in is the order they appear, when the collection is ordered manually.') }}
        </p>
    @endif
</fieldset>

{{-- ------------------------------------------------------------------------------------------ --}}
{{-- SMART: the rules                                                                            --}}
{{-- ------------------------------------------------------------------------------------------ --}}

<fieldset class="ss-choicegroup mt-3" id="collection-smart">
    <legend class="ss-form-legend">{{ __('Rules') }}</legend>

    <div class="ss-field">
        {!! Form::label('rule_match', __('Match'), ['class' => 'ss-label']) !!}
        {!! Form::select(
            'rule_match',
            [
                \App\Support\Catalogue\CollectionRule::MATCH_ALL => __('All of these rules'),
                \App\Support\Catalogue\CollectionRule::MATCH_ANY => __('Any of these rules'),
            ],
            $collection->rule_match ?? \App\Support\Catalogue\CollectionRule::MATCH_ALL,
            ['class' => 'ss-select'],
        ) !!}
    </div>

    <div class="ss-table-wrap">
        <table class="table ss-table mb-0">
            <caption class="visually-hidden">
                {{ __('Each rule is a product field, a comparison and a value') }}
            </caption>
            <thead>
                <tr>
                    <th scope="col">{{ __('Field') }}</th>
                    <th scope="col">{{ __('Comparison') }}</th>
                    <th scope="col">{{ __('Value') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($ruleRows as $i => $rule)
                    <tr>
                        <td>
                            {!! Form::label("rules[$i][field]", __('Field'), ['class' => 'ss-visually-hidden']) !!}
                            {!! Form::select(
                                "rules[$i][field]",
                                ['' => __('— none —')] + $ruleFields,
                                $rule['field'] ?? '',
                                ['class' => 'ss-select ss-select--sm'],
                            ) !!}
                        </td>
                        <td>
                            {!! Form::label("rules[$i][operator]", __('Comparison'), ['class' => 'ss-visually-hidden']) !!}
                            {{-- EVERY operator is offered and the SERVER decides which belong to
                                 the chosen field. `CollectionRule::cleanOne()` drops an operator
                                 the field does not declare, so a hand-built POST gains nothing
                                 from a longer list here — and a list filtered only in JavaScript
                                 would be a validation claim this form cannot keep. --}}
                            {!! Form::select(
                                "rules[$i][operator]",
                                ['' => __('— none —')] + $ruleOperatorLabels,
                                $rule['operator'] ?? '',
                                ['class' => 'ss-select ss-select--sm'],
                            ) !!}
                        </td>
                        <td>
                            {!! Form::label("rules[$i][value]", __('Value'), ['class' => 'ss-visually-hidden']) !!}
                            {!! Form::text("rules[$i][value]", $rule['value'] ?? '', [
                                'class' => 'ss-input',
                                'maxlength' => 191,
                            ]) !!}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @foreach ($ruleReferences as $field => $rows)
        @if ($rows->isNotEmpty())
            {{-- THE ID REFERENCE LIST, so a merchant can find the number a rule needs without
                 leaving the page. ONLY THIS STORE'S ROWS ARE HERE: the controller filters each
                 list on `store_id`, because `Category` is registered with `StoreScope` and is NOT
                 in `config/tenancy.php`'s `scoped_models`, so nothing else would. --}}
            <details class="mt-2">
                <summary>{{ __('Reference') }}: {{ $ruleFields[$field] ?? $field }}</summary>
                <dl class="ss-dl">
                    @foreach ($rows as $id => $label)
                        <dt class="ss-num">{{ $id }}</dt>
                        <dd>{{ $label }}</dd>
                    @endforeach
                </dl>
            </details>
        @endif
    @endforeach
</fieldset>
