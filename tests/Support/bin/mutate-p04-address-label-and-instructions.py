#!/usr/bin/env python3
"""
P4-F097 / P4-F098 -- is `StorefrontAddressLabelTest` load-bearing in every piece?

The failing-first run showed 6 of 8 cases red against unmodified source. That proves the fix as a
whole is load-bearing. It does not prove each piece is, and this fix has five, in three files:

  M1  the `address_type -> type` write removed. The finding's own half.
  M2  the `instructions -> delivery_instructions` write removed. The other half.
  M3  the `has()` guard turned into an unconditional write. Proves the guard is not noise: an
      update that sends neither key would wipe a stored label and stored instructions.
  M4  the card heading put back to `$address->address_type`. The view half a write-only fix leaves
      broken, and the one that reads as "fixed" if you only look at the column.
  M5  the edit form's option test put back to the loose `==` against the WRONG attribute. This is
      the subtlest: `null == '0'` is false in PHP 8, so the symptom is not a wrong `selected` but
      NO `selected` at all, and the browser's own fallback hides it behind the right answer.

Every one is expected to be CAUGHT. A survivor here means the corresponding half of the fix has no
guard and the next tidy-up can remove it unnoticed.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/AccountProfileController.php'
CARD = 'resources/views/front_end/pages/address.blade.php'
FORM = 'resources/views/front_end/pages/address-form.blade.php'
TEST = 'tests/Feature/Commerce/StorefrontAddressLabelTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the address_type -> type write removed',
        path=CONTROLLER,
        old="""            if ($request->has('address_type')) {
                $data['type'] = (int) $request->input('address_type');
            }""",
        new="""            if (false) {
                $data['type'] = (int) $request->input('address_type');
            }""",
        test_file=TEST,
        filter='test_the_label_and_the_instructions_a_shopper_chooses_are_stored_on_create',
    ),
    Mutation(
        name='M2 the instructions -> delivery_instructions write removed',
        path=CONTROLLER,
        old="""            if ($request->has('instructions')) {
                $data['delivery_instructions'] = $request->input('instructions');
            }""",
        new="""            if (false) {
                $data['delivery_instructions'] = $request->input('instructions');
            }""",
        test_file=TEST,
        filter='test_the_label_and_the_instructions_are_stored_on_update',
    ),
    Mutation(
        name='M3 the posted column spelling allowed to win over the form name',
        path=CONTROLLER,
        old="""            if ($request->has('address_type')) {
                $data['type'] = (int) $request->input('address_type');
            }""",
        new="""            if ($request->has('address_type') && ! $request->has('type')) {
                $data['type'] = (int) $request->input('address_type');
            }""",
        test_file=TEST,
        filter='test_the_map_does_not_let_the_post_name_the_owner_or_the_store',
    ),
    Mutation(
        name='M4 the card heading put back to the attribute the model does not have',
        path=CARD,
        old="""<h3 class="font-medium text-lg mb-2">{{ $address->type_label }}</h3>""",
        new="""<h3 class="font-medium text-lg mb-2">{{ $address->address_type }}</h3>""",
        test_file=TEST,
        filter='test_the_address_card_shows_the_label_and_not_a_blank_heading',
    ),
    Mutation(
        name='M5 the edit form back to a loose compare against the wrong attribute',
        path=FORM,
        old="""<option value="1" {{ isset($address) && (int) $address->type === 1 ? 'selected' : '' }}>Work</option>""",
        new="""<option value="1" {{ isset($address) && $address->address_type == '1' ? 'selected' : '' }}>Work</option>""",
        test_file=TEST,
        filter='test_the_edit_form_reopens_on_the_label_the_shopper_chose',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
