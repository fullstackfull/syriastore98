#!/usr/bin/env python3
"""
MUTATION PROOF for `P2.5-F-02`'s STAFF-ROSTER redesign (`/users`).

Three instruments cover the screen and each is attacked here:

  - `tests/Unit/Ui/StaffRosterCompositionTest`  -- the composition and the gate set, over source;
  - `tests/Feature/Merchant/StaffRosterRendersTest` -- the real route, four combinations plus the
    empty-state leg, because a screen whose only coverage is a source census can render BLANK at
    HTTP 200 (measured twice in this repository);
  - `tests/Unit/Ui/StaffCardAccessibleNamesTest` -- the accessible-name model, which the redesign
    EDITED. Two of its assertions were re-pointed at the new composition, so two mutants exist
    purely to prove that file still bites after being edited: an edited test that has stopped
    measuring is indistinguishable from one that passes.

THE MUTANT THAT MATTERS MOST IS THE AUTHORISATION ONE. A composition change is exactly the kind of
change under which a permission gate can move without anyone noticing, because the diff is large and
visual. `AN AUTHORISATION IS WIDENED INSIDE A DESIGN CHANGE` swaps the deletion gate for the edit
gate -- the shape that would let a colleague who may edit a user delete one -- and the gate-set
assertion must refuse it.

Run from the repository root:
  python3 tests/Support/bin/mutate-p25-f02-staff-roster.py            # full run
  python3 tests/Support/bin/mutate-p25-f02-staff-roster.py --check    # anchors/filters only
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

VIEW = 'resources/views/users/index.blade.php'
CONTROLLER = 'app/Http/Controllers/UserController.php'

COMPOSITION = 'tests/Unit/Ui/StaffRosterCompositionTest.php'
RENDERS = 'tests/Feature/Merchant/StaffRosterRendersTest.php'
NAMES = 'tests/Unit/Ui/StaffCardAccessibleNamesTest.php'

C_SHELL = 'test_the_card_is_a_design_system_card_and_not_the_host_shell'
C_NAME = 'test_the_name_is_the_card_title_and_is_not_painted_in_the_merchants_colour'
C_STATE = 'test_the_sign_in_state_is_a_status_badge_rather_than_an_inference_from_a_verb'
C_FACTS = 'test_the_card_answers_what_a_staff_roster_is_for'
C_ACTIONS = 'test_edit_is_a_visible_control_and_the_rest_stay_behind_the_menu'
C_TILE = 'test_the_create_tile_cannot_leave_an_empty_grid_cell'
C_GATES = 'test_the_authorisation_this_screen_carries_is_unchanged'
C_COST = 'test_the_role_display_costs_one_query_rather_than_one_per_card'

R_CARD = 'test_the_roster_renders_its_redesigned_card_in_both_directions_and_schemes'
R_EMPTY = 'test_the_same_route_with_no_colleagues_still_says_something'

N_KEBAB = 'test_the_actions_kebab_is_named_and_names_the_staff_member'
N_AVATAR = 'test_the_avatar_image_has_a_real_alt_and_names_the_staff_member'

MUTATIONS = [
    # ---- the composition, over source ---------------------------------------------------------
    Mutation(
        name='THE CARD GOES BACK TO THE HOST SHELL it was redesigned out of',
        path=VIEW,
        old='<article class="ss-card h-100 d-flex flex-column">',
        new='<article class="card card-inner h-100 d-flex flex-column">',
        test_file=COMPOSITION,
        filter=C_SHELL,
    ),
    Mutation(
        name="THE NAME IS PAINTED IN THE MERCHANT'S OWN COLOUR AGAIN (about 2:1 on some swatches)",
        path=VIEW,
        old='<h2 class="ss-card__title h6 mb-1 text-truncate text-capitalize">',
        new='<h2 class="ss-card__title h6 mb-1 text-truncate text-capitalize text-primary">',
        test_file=COMPOSITION,
        filter=C_NAME,
    ),
    Mutation(
        name='THE SIGN-IN STATE GOES BACK TO BEING INFERRED FROM THE VERB IN THE MENU',
        path=VIEW,
        old="                            <x-ss.status-badge\n"
            "                                :tone=\"$ssLoginOn ? 'success' : 'neutral'\"\n"
            "                                :label=\"$ssLoginOn ? __('Sign-in enabled') : __('Sign-in disabled')\" />",
        new='',
        test_file=COMPOSITION,
        filter=C_STATE,
    ),
    Mutation(
        name='THE ROLE -- the fact the roster exists for -- IS DROPPED FROM THE CARD',
        path=VIEW,
        old="<dt class=\"ss-deflist__key\">{{ __('Role') }}</dt>",
        new='',
        test_file=COMPOSITION,
        filter=C_FACTS,
    ),
    Mutation(
        name="THE HOST'S `.text-success` RETURNS to the sign-in item (1.80:1 in the light scheme)",
        path=VIEW,
        old="<span class=\"ms-2\">{{ __('Enable login for :name', ['name' => $user->name]) }}</span>",
        new="<span class=\"ms-2 text-success\">{{ __('Enable login for :name', ['name' => $user->name]) }}</span>",
        test_file=COMPOSITION,
        filter=C_ACTIONS,
    ),
    Mutation(
        name="THE CREATE TILE'S GRID COLUMN LEAVES ITS GATE, so a merchant without `Create User` "
             'gets an empty quarter-width cell',
        path=VIEW,
        old="        @permission('Create User')\n        <div class=\"col-12 col-md-6 col-xl-3\">",
        new="        <div class=\"col-12 col-md-6 col-xl-3\">\n        @permission('Create User')",
        test_file=COMPOSITION,
        filter=C_TILE,
    ),
    # ---- the one a design change is most likely to do by accident -----------------------------
    Mutation(
        name='AN AUTHORISATION IS WIDENED INSIDE A DESIGN CHANGE: the deletion gate becomes the '
             'edit gate',
        path=VIEW,
        old="@permission('Delete User')",
        new="@permission('Edit User')",
        test_file=COMPOSITION,
        filter=C_GATES,
    ),
    Mutation(
        name='THE EAGER LOAD IS REMOVED, so the role costs one query PER CARD',
        path=CONTROLLER,
        old="User::with('roles')->where('created_by'",
        new="User::where('created_by'",
        test_file=COMPOSITION,
        filter=C_COST,
    ),
    # ---- the rendered page, which a source census cannot see ----------------------------------
    Mutation(
        name='THE RENDERED CARD LOSES ITS BIDI ISOLATION, so an Arabic name beside an e-mail '
             'reorders',
        path=VIEW,
        old='<bdi>{{ $user->name }}</bdi>',
        new='{{ $user->name }}',
        test_file=RENDERS,
        filter=R_CARD,
    ),
    Mutation(
        name='THE EMPTY STATE SAYS NOTHING: a store with no colleagues renders a blank page at '
             'HTTP 200 again',
        path=VIEW,
        old=":title=\"__('No team members yet')\"",
        new=':title="\'\'"',
        test_file=RENDERS,
        filter=R_EMPTY,
    ),
    # ---- the accessible-name file, which this change EDITED ------------------------------------
    # Both of these passed before the redesign and must still fail when broken afterwards: an
    # edited test that has quietly stopped measuring looks exactly like one that passes.
    Mutation(
        name="THE KEBAB LOSES ITS NAME, leaving Chromium to compute the Tabler glyph's Private-Use "
             'codepoint (the original measured defect)',
        path=VIEW,
        old="aria-label=\"{{ __('Actions for :name', ['name' => $user->name]) }}\"",
        new='',
        test_file=NAMES,
        filter=N_KEBAB,
    ),
    Mutation(
        name='THE AVATAR IS GIVEN `alt=""` -- correct markup for decoration and wrong here, and the '
             'plausible wrong repair the original finding invited',
        path=VIEW,
        old="alt=\"{{ __('Profile photo of :name', ['name' => $user->name]) }}\"",
        new='alt=""',
        test_file=NAMES,
        filter=N_AVATAR,
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
