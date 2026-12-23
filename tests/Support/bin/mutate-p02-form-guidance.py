#!/usr/bin/env python3
"""
`P02-D9` / `P02-I2` / `P02-I4` / `P02-I5` -- the mutation group for the merchant form-guidance
coverage decision of 2026-12-01.

Every row is a REVERT of something this change added, never an invented defect, and each is named
for the sentence it is evidence for.

THE COVERAGE RATCHET

  1. A GUIDED VIEW LOSES ITS HINT -- the `<x-ss.field-help>` goes from `tag/create`. The view is
     still in the measured form set and still declared GUIDED, so the set-equality assertion is
     satisfied; only "offers a description some control points at" can see it.
  2. THE HINT STAYS, THE ASSOCIATION GOES -- the control's `aria-describedby` is removed. This is
     the shape `P02-I5` is about: the sentence is on the page, visible, and reachable by nobody
     using a screen reader. A census that counted hints would pass this.
  3. THE ASSOCIATION STAYS, THE HINT GOES -- the dangling direction, which is worse than silence
     because the accessible description is empty while the markup looks complete.
  4. A VIEW IS DROPPED FROM `GUIDED` -- the declared set no longer equals the measured set. This is
     the mutation for "a new merchant form cannot land without help text": a view in neither list
     fails exactly as a dropped one does.
  5. A VIEW IS MOVED FROM `GUIDED` TO `AWAITING` WITHOUT LOSING ITS GUIDANCE -- the lowered-bar
     move. Nothing about the markup changes, so no association assertion moves; the counts do.

THE REGISTRY

  6. AN EMPTY-SLOT CALLER NAMES AN UNREGISTERED FIELD -- `for="name"` becomes `for="nmae"`. The
     component renders NOTHING for an unregistered field, so the control's `aria-describedby`
     dangles with no markup to show it. Six such references existed at one point while this slice
     was being built and no markup-level check could see them.
  7. A SENTENCE LOSES ITS ARABIC -- the key is removed from `ar.json`. An `aria-describedby` target
     in English on a bilingual admin names the control in one language for every merchant.
  8. THE ARABIC IS THE ENGLISH STRING -- the shape a careless sweep produces, and it passes a
     key-presence check. Only the "ar is the English string" arm sees it.

THE REFERENCE'S PLACE

 10. THE REFERENCE MOVES FROM THE CONTROL TO ITS LABEL -- which is not an invented defect: the
     sweep that added 54 views DID this to `taxes/create.blade.php`, because the script read the
     view's RAW source and matched `Form::text('name', ...)` inside a Blade COMMENT that explains
     an earlier label fix. A label does not carry a control's accessible description, so the hint
     was on the page and unreachable. Caught by the rendered test first, then ratcheted over every
     guided view.

 11. A PER-ROW FIELD POINTS AT AN ID NOTHING PRINTS -- found 2026-12-22 on the shipment and the
     customisation forms: `...-help-{{ $key }}` against the component's `...-{{ $key }}-help`.

THE COMPONENT

  9. THE REGISTRY WINS OVER THE SLOT -- the component ignores a slot that was given. Every bespoke
     sentence the earlier slices wrote (the product editor's five, the order screens', the
     settings tabs') is replaced by the generic one or by nothing. `ContextualFieldHelpTest`
     asserts the actual PHRASES, which is what catches it.

NOT MUTATED, AND SAID RATHER THAN LEFT AS A GAP:

  - The component's `@elseif ($ssFieldHelpSentence !== null)` could be mutated to `@else`, which
    would render an EMPTY `<p>` carrying the id for an unregistered field -- the dangling defect
    wearing the fix's clothes. No test catches it, because mutation 6's assertion makes the
    precondition impossible: no caller may name an unregistered field. The guard is the ratchet,
    not a render-time check, and that is a deliberate choice recorded here rather than a hole.
  - `MerchantFormCensus`'s POST arm and its "any dotted literal that resolves to a view file" rule
    are asserted as PREMISES (`test_premise_the_census_reads_the_panel_and_finds_its_forms` names
    two settings tabs), so reverting either reddens that case. They are premises rather than
    mutations because reverting them SHRINKS the subject set, and the set-equality assertion then
    fails on 28 declared views that are no longer measured -- which is the same signal.

Run: python3 tests/Support/bin/mutate-p02-form-guidance.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

RATCHET = 'tests/Feature/Ui/MerchantFormGuidanceCoverageTest.php'
EXISTING = 'tests/Feature/Merchant/ContextualFieldHelpTest.php'

TAG = 'resources/views/tag/create.blade.php'
CATEGORY = 'resources/views/category/create.blade.php'
COMPONENT = 'resources/views/components/ss/field-help.blade.php'
AR = 'resources/lang/ar.json'

BOUND = 'test_every_guided_view_carries_guidance_bound_to_a_control'
DANGLING = 'test_no_guided_view_points_at_a_description_that_is_not_there'
SET = 'test_every_merchant_form_view_is_guided_or_declared_awaiting'
COUNTS = 'test_every_awaiting_entry_states_a_reason'
REGISTRY = 'test_no_empty_slot_caller_names_an_unregistered_field'
LANG = 'test_every_registry_sentence_ships_in_both_languages'

TAXES = 'resources/views/taxes/create.blade.php'

# The reference on the CONTROL (correct) and on the LABEL (the sweep's own mistake).
TAXES_ON_CONTROL = '''            {!! Form::label('name', __('Name'), ['class' => 'form-label']) !!}
            {!! Form::text('name', null, ['class' => 'form-control', 'aria-describedby' => 'name-help']) !!}'''

TAXES_ON_LABEL = '''            {!! Form::label('name', __('Name'), ['class' => 'form-label', 'aria-describedby' => 'name-help']) !!}
            {!! Form::text('name', null, ['class' => 'form-control']) !!}'''

MUTATIONS = [
    Mutation(
        name='1. a guided view loses its hint',
        path=TAG,
        old='        <x-ss.field-help for="name" />\n',
        new='',
        test_file=RATCHET,
        filter=BOUND,
    ),
    Mutation(
        name='2. the hint stays, the association goes (the P02-I5 shape)',
        path=TAG,
        old=", 'aria-describedby' => 'name-help'])",
        new='])',
        test_file=RATCHET,
        filter=BOUND,
    ),
    Mutation(
        name='3. the association stays, the hint goes (the dangling direction)',
        path=CATEGORY,
        old='        <x-ss.field-help for="name" />\n',
        new='',
        test_file=RATCHET,
        filter=DANGLING,
    ),
    Mutation(
        name='4. a view is dropped from GUIDED',
        path=RATCHET,
        old="        'resources/views/tag/create.blade.php',\n",
        new='',
        test_file=RATCHET,
        filter=SET,
    ),
    Mutation(
        name='5. a guided view is moved to AWAITING with its guidance intact (the lowered bar)',
        path=RATCHET,
        old="    private const GUIDED_COUNT = 117;",
        new="    private const GUIDED_COUNT = 116;",
        test_file=RATCHET,
        filter=COUNTS,
    ),
    Mutation(
        name='6. an empty-slot caller names an unregistered field',
        path=TAG,
        old='<x-ss.field-help for="name" />',
        new='<x-ss.field-help for="nmae" />',
        test_file=RATCHET,
        filter=REGISTRY,
    ),
    Mutation(
        name='7. a sentence loses its Arabic',
        path=AR,
        old='    "The heading a reader sees first. Keep it short enough to read in a list.": "العنوان الذي يراه القارئ أولًا. اجعله قصيرًا بما يكفي لقراءته داخل قائمة.",\n',
        new='',
        test_file=RATCHET,
        filter=LANG,
    ),
    Mutation(
        name='8. the Arabic is the English string',
        path=AR,
        old='"The heading a reader sees first. Keep it short enough to read in a list.": "العنوان الذي يراه القارئ أولًا. اجعله قصيرًا بما يكفي لقراءته داخل قائمة."',
        new='"The heading a reader sees first. Keep it short enough to read in a list.": "The heading a reader sees first. Keep it short enough to read in a list."',
        test_file=RATCHET,
        filter=LANG,
    ),
    Mutation(
        name='11. a per-row field points at an id nothing prints (it shipped this way)',
        path='resources/views/order/partials/shipments.blade.php',
        old='aria-describedby="ss-shipment-line-{{ $ssLineKey }}-help"',
        new='aria-describedby="ss-shipment-line-help-{{ $ssLineKey }}"',
        test_file=RATCHET,
        filter=DANGLING,
    ),
    Mutation(
        name='10. the reference moves from the control to its label',
        path=TAXES,
        old=TAXES_ON_CONTROL,
        new=TAXES_ON_LABEL,
        test_file=RATCHET,
        filter='test_no_guided_view_hangs_its_only_reference_on_a_label',
    ),
    Mutation(
        name='9. the registry wins over a slot that was given',
        path=COMPONENT,
        old="    $ssFieldHelpSentence = trim((string) $slot) === ''\n        ? \\App\\Support\\Ui\\FieldGuidance::for($for, $context)\n        : null;",
        new="    $ssFieldHelpSentence = \\App\\Support\\Ui\\FieldGuidance::for($for, $context);\n    $slot = new \\Illuminate\\View\\ComponentSlot('');",
        test_file=EXISTING,
        filter='test_the_help_says_something_the_label_does_not',
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
