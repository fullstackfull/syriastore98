#!/usr/bin/env python3
"""
`P02-D9` / `P02-I2` / `P02-I5` — PROVE `ResidualFormFieldHelpTest` CATCHES THE DEFECTS IT NAMES.

This project's TDD rule is stricter than the vendored skill's: after the fix passes, revert it and
confirm the test fails again. The six mutations below are the six ways this slice could be wrong
while looking right in a screenshot, and every one of them has a precedent in this repository:

  1. THE REFERENCE IS GONE. `aria-describedby` removed from one control. The hint is still on the
     page and still looks like help; the control's accessible description is empty.

  2. THE REFERENCE IS ON THE WRONG CONTROL. The scoping mutant, and the one
     `ChoiceGuidanceCoverageTest` says a census most needs to catch: `aria-describedby=
     "discount_amount-help"` moved onto `minimum_spend`, which leaves the string present in the
     page and the discount field describing nothing. A test that searched the whole document would
     pass.

  3. THE HINT ELEMENT IS GONE AND THE REFERENCE REMAINS. A dangling `aria-describedby` — worse
     than silence, because a reader announces neither the hint nor a fallback.

  4. THE HINT RESTATES THE LABEL. The acceptance names this case explicitly ("NOT A TOOLTIP ONLY",
     and the `title="Sku or Slug"` tooltip that said nothing). A hint of `__('Name')` satisfies
     every association assertion.

  5. THE ARABIC IS THE ENGLISH. Deleting one `ar.json` entry makes `__()` fall back to the English
     key, so the Arabic screen renders in English with nothing red anywhere else.

  6. THE UNASSOCIATED HINT COMES BACK. `category/create.blade.php` shipped a
     `<small class="ss-field__hint d-block">` with the design system's hint CLASS and no `id`. It
     photographs identically to real help, which is why its absence is asserted by name.

Blade views are mutated here, so the harness's mtime restore and `view:clear` matter: a stale
compiled view would make a mutation read as CAUGHT when the test never saw it (mutate.py, way 3).

    python3 tests/Support/bin/mutate-p02i2-residual-field-help.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

TEST = 'tests/Feature/Merchant/ResidualFormFieldHelpTest.php'

MUTATIONS = [
    Mutation(
        name='1. the category select stops referencing its help',
        path='resources/views/category/create.blade.php',
        old='class="form-select select2"\n                aria-describedby="parent_id-help">',
        new='class="form-select select2">',
        test_file=TEST,
        filter='test_every_helped_control_references_its_help_on_its_own_tag',
    ),
    # ---------------------------------------------------------------------------------------
    # THE FIRST FORM OF THIS MUTATION SURVIVED, AND IT WAS THE MUTATION THAT WAS WRONG RATHER THAN
    # THE TEST. It only ADDED `aria-describedby="discount_amount-help"` to `minimum_spend` and left
    # the discount field's own reference in place, so the discount field still pointed at its help
    # and the test was right to pass. "The id appears on another element" is a defect only when the
    # control it belongs to has LOST it, so the mutation has to MOVE the attribute -- which is what
    # this does in one edit: the input gives it up and a `<span>` that is not a control takes it.
    #
    # THAT IS THE SHAPE THE SCOPING EXISTS FOR. After it, the page still contains the string
    # `aria-describedby="discount_amount-help"`, the hint element is still there, and the hint is
    # still referenced -- so `test_no_help_element_on_these_screens_is_an_orphan` and
    # `test_every_help_element_is_really_on_the_page` both stay GREEN, correctly. Only the case
    # that reads the control's OWN tag can see it, which is `ChoiceGuidanceCoverageTest`'s point:
    # an assertion that asks whether the attribute appears anywhere in the view passes while it
    # sits on something else. `CLAUDE.md` section 3's rule for a surviving mutant is to ask what
    # input would make the two behaviours disagree, not to weaken the test.
    # ---------------------------------------------------------------------------------------
    Mutation(
        name='2. the discount reference moves off the control onto a non-control element',
        path='resources/views/coupon/create.blade.php',
        old="'step' => '0.01', 'aria-describedby' => 'discount_amount-help']) }}\n        <x-ss.field-help for=\"discount_amount\">",
        new="'step' => '0.01']) }}\n        <span aria-describedby=\"discount_amount-help\"></span>\n        <x-ss.field-help for=\"discount_amount\">",
        test_file=TEST,
        filter='test_every_helped_control_references_its_help_on_its_own_tag',
    ),
    Mutation(
        name='3. the attribute-option hint element is removed, the reference left behind',
        path='resources/views/attribute_option/edit.blade.php',
        old="        <x-ss.field-help for=\"terms\">{{ __('One value a customer can choose for this attribute, such as Medium or Red. Add one option for each value you sell.') }}</x-ss.field-help>\n",
        new='',
        test_file=TEST,
        filter='test_every_help_element_is_really_on_the_page',
    ),
    Mutation(
        name="4. the attribute hint restates its label instead of explaining it",
        path='resources/views/attributes/create.blade.php',
        old="{{ __('What the customer chooses between, such as Size or Color. You add the values themselves as options afterwards.') }}",
        new="{{ __('Name') }}",
        test_file=TEST,
        filter='test_the_help_says_something_the_label_does_not',
    ),
    Mutation(
        name='5. one Arabic entry is dropped, so that screen reads in English',
        path='resources/lang/ar.json',
        old='    "The last day the coupon works. Customers cannot use it after this date.": "آخر يوم يعمل فيه الكوبون. لا يمكن للعملاء استخدامه بعد هذا التاريخ.",\n',
        new='',
        test_file=TEST,
        filter='test_every_sentence_is_on_a_screen_and_in_both_languages',
    ),
    Mutation(
        name='6. the unassociated <small> hint is restored beside the real one',
        path='resources/views/category/create.blade.php',
        old='        <x-ss.field-help for="parent_id">',
        new='        <small class="ss-field__hint d-block">{{ __(\'Assign a parent category to create a hierarchy.\') }}\n        </small>\n        <x-ss.field-help for="parent_id">',
        test_file=TEST,
        filter='test_the_unassociated_category_hint_is_gone',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
