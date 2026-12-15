#!/usr/bin/env python3
"""
PROVE THE DRIVER ROSTER'S COMPOSITION IS ASSERTED AND NOT MERELY DESCRIBED (P2.5-F-02).

A composition redesign is the easiest kind of work to claim and the hardest to pin: "the hierarchy
is better now" is not a measurement. So every structural claim the redesign makes is reverted on
purpose, and each revert is a shape the screen really had before:

  1-2. THE HEADING. Mutation 1 puts the name back in an `<h4>` below the card's first heading;
       mutation 2 drops the `<bdi>`, which is what put a Latin name at the opposite edge from its
       own label in Arabic.

  3. THE EMPTY GRID CELL. Mutation 3 moves the create tile's column back outside its permission,
     which is what gave a merchant holding only `Manage Deliveryboy` an empty quarter-width column.

  4-5. THE INFORMATION. Mutation 4 reads an optional column directly again, which is HTTP 500 on an
     environment missing it; mutation 5 renders the absent phone as a blank instead of wording it.

  6. THE MERCHANT'S COLOUR AS BODY INK. Mutation 6 puts `text-primary` back on the driver's name,
     so legibility depends on a colour the merchant picked.

  7. THE AVATAR. Mutation 7 makes it a link to the raw upload again, which is an unnamed link in
     every card.

  8. THE VISIBLE ACTION. Mutation 8 takes Edit out of the footer, so the roster is a dots menu
     again.

  9. AN AUTHORISATION MOVES. Mutation 9 widens the Edit gate to the manage permission -- a security
     change that would arrive inside a design change, which is the one thing a composition slice
     must not be able to do quietly.

    python3 tests/Support/bin/mutate-p25-f02-deliveryboy-roster.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

UNIT = 'tests/Unit/Ui/DeliveryBoyRosterCompositionTest.php'
HTTP = 'tests/Feature/Merchant/DeliveryBoyRosterRendersTest.php'
VIEW = 'resources/views/deliveryboy/index.blade.php'

MUTATIONS = [
    Mutation(
        name='1. the name goes back below the card heading as an h4',
        path=VIEW,
        old='<h2 class="ss-card__title h6 mb-1 text-truncate text-capitalize">',
        new='<h4 class="mt-2">',
        test_file=UNIT,
        filter='test_the_card_heading_is_the_driver_name_and_the_type_is_a_badge',
    ),
    Mutation(
        name='2. the name loses its bidi isolation',
        path=VIEW,
        old='<bdi>{{ $deliveryboy->name }}</bdi>',
        new='{{ $deliveryboy->name }}',
        test_file=HTTP,
        filter='test_the_roster_renders_its_redesigned_card_in_both_directions_and_schemes',
    ),
    Mutation(
        name='3. the create tile\'s column moves back outside its permission',
        path=VIEW,
        old="@permission('Create DeliveryBoy')\n                <div class=\"col-12 col-md-6 col-xl-3\">",
        new="<div class=\"col-12 col-md-6 col-xl-3\">\n                @permission('Create DeliveryBoy')",
        test_file=UNIT,
        filter='test_a_merchant_without_the_create_permission_gets_no_empty_grid_cell',
    ),
    Mutation(
        name='4. an optional column is read directly again',
        path=VIEW,
        old="$ssContact = data_get($deliveryboy, 'contact');",
        new='$ssContact = $deliveryboy->contact;',
        test_file=UNIT,
        filter='test_the_roster_reports_the_two_facts_a_merchant_assigns_on',
    ),
    Mutation(
        name='5. the absent phone number renders as a blank instead of a sentence',
        path=VIEW,
        old="<span class=\"ss-muted\">{{ __('Not provided') }}</span>",
        new='',
        test_file=HTTP,
        filter='test_the_roster_renders_its_redesigned_card_in_both_directions_and_schemes',
    ),
    Mutation(
        name='6. the driver name is painted in the merchant\'s own colour again',
        path=VIEW,
        old='<h2 class="ss-card__title h6 mb-1 text-truncate text-capitalize">',
        new='<h2 class="ss-card__title h6 mb-1 text-truncate text-capitalize text-primary">',
        test_file=UNIT,
        filter='test_no_driver_name_is_painted_in_the_merchant_s_own_colour',
    ),
    Mutation(
        name='7. the avatar becomes a link to the raw upload again',
        path=VIEW,
        old='<img src="{{ asset($deliveryboy->profile_image) }}" alt="">',
        new='<a href="{{ asset($deliveryboy->profile_image) }}" target="_blank"><img src="{{ asset($deliveryboy->profile_image) }}"></a>',
        test_file=UNIT,
        filter='test_the_avatar_is_decoration_and_not_an_unnamed_link_to_an_upload',
    ),
    Mutation(
        name='8. Edit goes back behind the dots menu',
        path=VIEW,
        old='class="ss-btn ss-btn--secondary ss-btn--sm"',
        new='class="dropdown-item"',
        test_file=UNIT,
        filter='test_the_primary_action_is_visible_and_the_destructive_ones_are_not',
    ),
    Mutation(
        name='9. the Edit gate is widened to the manage permission',
        path=VIEW,
        old="@permission('Edit Deliveryboy')",
        new="@permission('Manage Deliveryboy')",
        test_file=UNIT,
        filter='test_the_redesign_moved_no_authorisation',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
