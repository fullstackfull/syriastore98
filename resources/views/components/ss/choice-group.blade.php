{{--
    P2-06-12 / WS I4 + I5 — A GROUP OF CHOICES, named and explained for assistive technology.

    WHY A FIELDSET AND NOT ANOTHER `aria-describedby` ON THE INPUT. P2-06-10 solved the single
    field: one control, one description, `aria-describedby` on the control. A GROUP is a different
    problem — the thing being described is the SET, and a description hung off one radio is
    announced only when the reader happens to land on that radio. `<fieldset>` + `<legend>` is the
    native grouping for exactly this, so the group's name is announced when focus ENTERS the group,
    and `aria-describedby` on the fieldset carries the instruction with it.

    WHAT WAS THERE BEFORE, measured on the product editor: `Form::label('', __('Stock Status:'))`
    — a label with an EMPTY `for` — above a bare `<div>` of radios. A screen reader announced "In
    Stock, radio button 1 of 3" and nothing about what was being chosen. The group name existed
    visually and not programmatically, which is the failure this component exists to remove.

    THE `min-width: 0` RESET IS DEFENSIVE, NOT LOAD-BEARING HERE, and the distinction is recorded
    because the first version of this note claimed the stronger thing. A `<fieldset>` does have an
    implicit minimum content size in every engine, which makes one refuse to shrink inside a flex
    or grid row -- but removing the reset and re-running the live check changed NOTHING on either
    product screen, because both groups sit in block-level Bootstrap columns rather than as
    constrained flex children. So the reset is kept as cheap insurance against a future layout
    change, and the live check's overflow assertion is a guard for that case rather than evidence
    of a bug fixed. Measured by reverting it: 0 of 82 cases failed.

    THE INSTRUCTION IS OPTIONAL BUT THE ASSOCIATION IS NOT: when `hint` is given, the fieldset
    gets `aria-describedby` pointing at it, and `ChoiceGroupGuidanceTest` fails on a hint nothing
    references AND on an `aria-describedby` pointing at nothing. An orphan hint is decoration; a
    dangling reference is worse than silence, because a reader announces neither.

    AND THERE IS A THIRD STATE, WHICH THIS NOTE DID NOT NAME UNTIL 2026-12-01 AND WHICH IS THE ONE
    A READER WOULD NOT THINK TO LOOK FOR: A REFERENCE THAT RESOLVES PERFECTLY TO SOMETHING
    MEANINGLESS.

    Measured on the rendered `/product/{id}/edit` screen. `product/edit.blade.php` carried
    placeholder text left behind by a paused checkpoint -- an UNQUOTED hint attribute, of the shape
    `:hint= + SOMENAME +` -- and Blade compiles that to `'hint' => true`, plus a stray boolean
    attribute named after the placeholder. So:

        @if ($hint)                     is satisfied, because true is truthy
        {{ $hint }}                     prints 1, because that is what a boolean prints
        aria-describedby                is emitted and RESOLVES, to this element
        <p class="ss-field__hint" ...>  contains the single character 1

    There is no syntax error, so `php -l` passes; the page is HTTP 200. The hint is not an orphan
    -- the fieldset references it. The reference does not dangle -- the id is on a real element.
    Both rules above are satisfied, and a screen reader announces the digit 1 as the description of
    the choice.

    SO A CALLER MUST PASS A STRING, AND THE `:` FORM MUST BE QUOTED. `:hint="__('...')"` is the only
    correct shape; anything unquoted is an HTML boolean attribute and arrives here as `true`. This
    component cannot defend itself against that -- a truthiness test is exactly what it needs for
    the optional case -- so the guard is outside it, in two places, and both were added because
    THREE tests pointed at that screen and passed over it:

      - `ChoiceGroupGuidanceTest::test_each_group_instruction_actually_says_something` reads the
        instruction element's OWN text and refuses fewer than 25 characters or anything that is
        only digits and punctuation. Its sibling `..._associated_both_ways` cannot see this state
        by construction: it asks whether the id exists, the reference resolves and nothing dangles,
        and all three are true here.
      - `ChoiceGuidanceCoverageTest`'s `GROUPED` table asserts `:hint="__(` on each enumerated
        group's own block, in the SOURCE. That is the cheap half, and it was green for a month
        because neither product view was in the table.
--}}
@props(['name', 'legend', 'hint' => null])

<fieldset class="ss-choicegroup"
          data-ss-choicegroup="{{ $name }}"
          @if ($hint) aria-describedby="{{ $name }}-group-help" @endif>

    <legend class="ss-choicegroup__legend">{{ $legend }}</legend>

    @if ($hint)
        <p class="ss-field__hint" id="{{ $name }}-group-help">{{ $hint }}</p>
    @endif

    {{ $slot }}
</fieldset>
