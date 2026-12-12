{{--
    OWNER DECISION `J61` (`PRD-002`) — THE PRODUCT-TEMPLATE REGION.

    The ruling: *"Authorize a configurable business-type allowlist and associated product-template
    architecture. Do not invent an authoritative market taxonomy. Preserve extensibility and
    explicit owner configuration."*

    SO THIS RENDERS NOTHING AT ALL WHILE THE ALLOWLIST IS EMPTY — not a disabled control, not an
    empty select, not a "no templates configured" notice. An empty select is a promise the product
    cannot keep, and a notice about missing configuration is an operator's problem shown to a
    merchant who cannot act on it. `config/business_types.php`'s `types` is empty by the owner's
    explicit decision, so on every shipped screen today this file emits only whitespace.

    `BusinessTypeTemplateSurfaceTest` asserts BOTH directions on the real rendered page, in English
    and Arabic: nothing while the list is empty, and a working region once a type is configured.
    Without the second half, a region that rendered nothing unconditionally would satisfy the first.

    THREE CONDITIONS, ALL OF THEM, and each one is its own case:
      1. the owner has configured at least one business type;
      2. THIS store has chosen one that is still on the list (`forStore()` re-validates on every
         read, so a type the owner has since removed answers null); and
      3. that type offers at least one template.

    NO `store_id` COMES FROM THE REQUEST. The store is `getCurrentStore()`, the same resolver the
    enclosing form's own controller used, and the registry compares the stored value against the
    OWNER'S list rather than against another caller-supplied value.

    THE FIELD NAMES ARE OFFERED, NOT APPLIED. Selecting a template prefills nothing on the server:
    the control is a hint to the merchant about which attributes their line of business uses, and
    `products.custom_field` / `product_attributes` remain the only things that store an attribute.
    A template that silently wrote attributes would be a commercial rule, and `J61` authorises an
    architecture, not a rule.

    VERIFIED AND DELIBERATELY LEFT INERT (lane wave4-loyalty, 2026-12-12). A delegated slice
    considered client-side seeding of these field names into the create/edit form's custom-field
    rows. It was withdrawn to honour the 2026-12-12 wave-3 disposition
    (`docs/development/MASTER-PLAN-WAVE-3-DISPOSITION-2026-12-12.md`): the owner business-type names
    deliberately write nothing (the §2 boundary above), and `PRD-002`'s product-form PRE-FILL is
    already delivered by the MERCHANT-authored template apply step
    (`ProductController::create()` filling the form from `ProductTemplates::forKey()`). The
    business-type half stays an architecture that offers names, not a rule that seeds them.
--}}
@php
    $ssBusinessType = \App\Support\Catalogue\BusinessTypeRegistry::forStore(getCurrentStore());
    $ssTemplates = \App\Support\Catalogue\BusinessTypeRegistry::templatesFor($ssBusinessType);
@endphp

@if ($ssBusinessType !== null && $ssTemplates !== [])
    <div class="col-12 mb-3" data-ss-business-type="{{ $ssBusinessType }}">
        {{--
            A PLAIN `<label>` RATHER THAN `{!! Form::label(…) !!}`, which is what the fields around
            it use. Two reasons, and the second one is measured.

            It escapes through Blade's `{{ }}` instead of being a raw print, which is the direction
            `NoRawShortEchoInPanelViewsTest` and `UnescapedOutputCensusTest` exist to push. And it
            keeps this file out of `UnescapedOutputCensusTest`'s scannable set entirely: with the
            `Form::label` version, adding this partial moved that census's `bladeFiles`,
            `scannableFiles` AND `sites` figures plus its safe-by-shape distribution — four numbers
            in another lane's ratchet — where this version moves only the Blade file count. Fewer
            raw prints is the better change on its own merits; the smaller ratchet footprint is the
            second reason, not the first.

            The rendered output is identical, `aria-describedby` included.
        --}}
        <label for="business_type_template" class="form-label"
               aria-describedby="business_type_template-help">{{ __('Product template') }}</label>

        <select name="business_type_template" id="business_type_template" class="form-control">
            <option value="">{{ __('No template') }}</option>
            @foreach ($ssTemplates as $ssTemplate)
                <option value="{{ $ssTemplate }}"
                        data-ss-template-fields="{{ implode(',', array_map(
                            static fn ($ssField) => \App\Support\Catalogue\BusinessTypeRegistry::fieldLabel($ssField),
                            \App\Support\Catalogue\BusinessTypeRegistry::templateFields($ssBusinessType, $ssTemplate)
                        )) }}">
                    {{ \App\Support\Catalogue\BusinessTypeRegistry::fieldLabel($ssTemplate) }}
                </option>
            @endforeach
        </select>

        <x-ss.field-help for="business_type_template">{{ __('A template lists the attributes merchants in your line of business usually fill in. It changes nothing on its own.') }}</x-ss.field-help>
    </div>
@endif
