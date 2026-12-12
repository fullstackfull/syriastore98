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

    THE FIELD NAMES PRE-FILL THE FORM, CLIENT-SIDE, AND WRITE NOTHING ON THEIR OWN.
    Choosing a template seeds its suggested attribute NAMES into the custom field rows below: the
    `@push`ed script at the foot of this file reads each option's `data-ss-template-fields` and fills
    the merchant's custom-field inputs, leaving the values blank for them to complete.

    OWNER DECISION, 2026-12-12. An EARLIER posture left this inert — selecting a template wrote
    nothing — on the §2 "business-type names write nothing" boundary, with `PRD-002`'s product-form
    pre-fill delivered only by the MERCHANT-authored template apply step (`ProductController::create()`
    filling the form from `ProductTemplates::forKey()`). The owner then authorised resolving
    routine product-shape decisions INCLUDING business-type templates under the autonomous mandate,
    and instructed that work not stay reserved merely because an older document classified it as
    owner-reserved. So the seeding is built, following that merchant-template pre-fill precedent.

    IT IS A FORM PRE-FILL, NOT A SERVER WRITE, WHICH IS WHY IT STILL KEEPS `J61`'s SHAPE.
    `products.custom_field` is still only written by `ProductController::store()`, from the posted
    form the merchant reviews; the seed is ordinary form data they can edit or clear before saving,
    exactly like the merchant-authored `?template=<key>` pre-fill already does for category/tax/brand.
    A template still stores nothing by itself — the platform offers the attribute names its
    configured business types suggest, and the merchant decides.

    ADDITIVE AND NON-DESTRUCTIVE. The script never clears a row or a value the merchant typed, skips
    any attribute name already present, and fills an empty row before adding one. Choosing "No
    template" does nothing at all. Existing products are untouched; this is the create/edit FORM only.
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

        <x-ss.field-help for="business_type_template">{{ __('A template lists the attributes merchants in your line of business usually fill in. Choosing one fills those in below for you to complete; nothing is saved until you save the product.') }}</x-ss.field-help>
    </div>

    {{--
        THE CLIENT-SIDE PRE-FILL. Pushed to `custom-script`, which both the create and the edit view
        stack, so this one copy reaches both forms -- and only when the region above rendered, because
        it is inside the same `@if`.

        NO BLADE INTERPOLATION INSIDE THE SCRIPT, DELIBERATELY. The attribute names are already in the
        DOM (each option's `data-ss-template-fields`, escaped by Blade above), so the script copies
        them from there at runtime rather than being built from server text -- no second escaping
        layer, nothing for `UnescapedOutputCensusTest` to read, and no `@`-directive token the Blade
        compiler could mistake for a directive.

        The body is bracketed by `ss-template-prefill:start`/`:end` so the browser bite-test
        (`tests/Browser/prd002-business-type-prefill.mjs`) can extract and drive the REAL shipped
        script rather than a copy that could drift from it.
    --}}
    @push('custom-script')
        <script>
            /* ss-template-prefill:start */
            jQuery(function ($) {
                $(document).on('change', '#business_type_template', function () {
                    var raw = $(this).find('option:selected').attr('data-ss-template-fields');
                    if (!raw) { return; } /* "No template" or an option with no fields: do nothing. */

                    var fields = raw.split(',').map(function (s) { return $.trim(s); })
                        .filter(function (s) { return s !== ''; });
                    if (!fields.length) { return; }

                    /* Reveal the custom-field section so the seeded rows are visible. */
                    var $toggle = $('#enable_custom_field');
                    if ($toggle.length && !$toggle.prop('checked')) {
                        $toggle.prop('checked', true).trigger('change');
                    }

                    var $list = $('#custom_field_repeater_basic [data-repeater-list]').first();
                    if (!$list.length) { return; }

                    /* Additive: never duplicate a name the merchant (or an earlier seed) already has. */
                    var present = {};
                    $list.find('input[name$="[custom_field]"]').each(function () {
                        var v = $.trim($(this).val());
                        if (v !== '') { present[v.toLowerCase()] = true; }
                    });

                    fields.forEach(function (name) {
                        var low = name.toLowerCase();
                        if (present[low]) { return; }
                        present[low] = true;

                        /* Fill the first empty field-name input before adding a row, so seeding does
                           not leave a blank leading row. */
                        var $empty = $list.find('input[name$="[custom_field]"]').filter(function () {
                            return $.trim($(this).val()) === '';
                        }).first();

                        if ($empty.length) {
                            $empty.val(name).trigger('change');
                            return;
                        }

                        /* Otherwise clone the last item, clear it and reindex its names -- the same
                           mechanism the "Add More" control in the create/edit view uses. */
                        var $items = $list.children();
                        var index = $items.length;
                        var $newItem = $items.last().clone();

                        $newItem.find('input, select, textarea').each(function () {
                            var $input = $(this);
                            $input.val('');
                            var n = $input.attr('name');
                            if (n) { $input.attr('name', n.replace(/\[\d+\]/, '[' + index + ']')); }
                        });

                        $newItem.find('input[name$="[custom_field]"]').val(name);
                        $list.append($newItem);
                    });
                });
            });
            /* ss-template-prefill:end */
        </script>
    @endpush
@endif
