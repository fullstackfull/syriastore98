{{--
    P2-06-10 / WS D9 + I2 — CONTEXTUAL FIELD HELP, attached to the field it is about.

    ACCEPTANCE: "help attached to the field it is about via `aria-describedby`, in both languages,
    NOT A TOOLTIP ONLY". The last clause is the point. `product/create.blade.php:61` already
    carried `'data-bs-toggle' => 'tooltip', 'title' => __('Sku or Slug')` on the slug field — which
    is a tooltip, needs a hover or a long-press to reach, says nothing a merchant did not already
    know from the label, and is not associated with the input for assistive technology. This
    renders help that is on the page, in the reading order, and bound to its control.

    THE ASSOCIATION IS THE WHOLE JOB, so this component only owns one half of it: the `id`. The
    caller must put `aria-describedby="<for>-help"` on the control, and
    `ContextualFieldHelpTest` fails on any help element whose id nothing references and on any
    `aria-describedby` that points at nothing — an orphan hint is decoration and a dangling
    reference is worse than silence, because a screen reader announces neither.

    A `<p>`, NOT a `<div>`: it is a sentence. That also puts it in the host-override-defence list in
    `store-syria-ds.css` (`.ss-field__hint`), because the host's dark stylesheet forces every
    paragraph to #808191 with `!important` and the hint would otherwise sit at 3.42:1.

    -----------------------------------------------------------------------------------------------
     THE EMPTY-SLOT FORM, ADDED FOR THE D9/I2/I4/I5 COVERAGE DECISION
    -----------------------------------------------------------------------------------------------

    `<x-ss.field-help for="name" />` with no slot resolves its sentence from
    `App\Support\Ui\FieldGuidance`, which carries ONE sentence per FIELD rather than one per form.
    `name` is on 43 of the merchant forms that had no help; a bespoke sentence for each would be
    three hundred strings in two languages, and the failure mode of a help sweep is FILLER -- a
    hint that restates the label costs a merchant a line of reading and gives nothing back.

    `context="currency"` selects an override where the generic sentence would be WRONG rather than
    merely vague (a warehouse name no shopper sees, an ISO currency code that is not a free
    choice). The context is passed by the CALLER and not inferred from the view path, because
    inside a component render `$__env->getPath()` is the COMPONENT'S path, not the caller's -- a
    path-keyed override would have matched nothing and served the generic sentence everywhere,
    silently, since a sentence is still rendered.

    AND AN UNREGISTERED FIELD RENDERS NOTHING RATHER THAN AN EMPTY PARAGRAPH. An empty `<p>` with
    the id a control's `aria-describedby` points at is the dangling-reference defect wearing the
    fix's clothes: the markup looks complete and the accessible description is empty. Rendering
    nothing leaves the reference dangling VISIBLY, which is what
    `MerchantFormGuidanceCoverageTest` fails on -- so a typo in `for` is a red build rather than a
    silent loss.
--}}
@props(['for', 'context' => null])

@php
    /*
     * THE SLOT WINS, AND IT IS RENDERED AS THE SLOT -- `{{ $slot }}`, not a string.
     * `ComponentSlot` is `Htmlable`, so `e($slot)` returns its html unescaped; casting it to a
     * string first would make `{{ }}` escape it and every existing caller's `&` would become
     * `&amp;` on the page. The slot path is therefore left exactly as it was: 28 cases across
     * `ContextualFieldHelpTest`, `ChoiceGroupGuidanceTest` and `ChoiceGuidanceCoverageTest` pass
     * unchanged against it, which is how the first cast was caught.
     */
    $ssFieldHelpSentence = trim((string) $slot) === ''
        ? \App\Support\Ui\FieldGuidance::for($for, $context)
        : null;
@endphp

@if (trim((string) $slot) !== '')
    <p class="ss-field__hint" id="{{ $for }}-help" data-ss-field-help="{{ $for }}">{{ $slot }}</p>
@elseif ($ssFieldHelpSentence !== null)
    <p class="ss-field__hint" id="{{ $for }}-help" data-ss-field-help="{{ $for }}">{{ __($ssFieldHelpSentence) }}</p>
@endif
