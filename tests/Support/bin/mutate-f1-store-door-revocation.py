#!/usr/bin/env python3
"""
F1, SECOND ROUND -- the door a real shopper uses, plus the review's three corrections.

The first round closed `password_change()`, which no view posts to. This covers
`AccountProfileController::store()`, which the shipped account page does post to.

  M1  the revocation removed from store(). The finding, on the live door.
  M2  the trigger narrowed to the password alone. `email` is the address every recovery flow
      trusts, and store() writes it -- so a password-only trigger leaves whoever has just moved
      the recovery address holding every session.
  M3  the trigger made unconditional. This is the fix a password-shaped reading produces, and it
      signs a shopper out of their phone for editing their own surname.
  M4  an explicit logout() added after the revocation. This exists to prove the CORRECTED
      session-survival case can fail at all: its first version asserted 200 on a route declared
      OUTSIDE the authenticated group, which renders for anonymous visitors, so it could catch
      nothing. It now asserts the guard.

All four are expected to be CAUGHT.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

WEB = 'app/Http/Controllers/AccountProfileController.php'
TEST = 'tests/Feature/Security/PasswordChangeRevokesOtherSessionsTest.php'

STORE_REVOKE = """        if ($customer->wasChanged('password') || $customer->wasChanged('email')) {
            $customer->forceFill(['remember_token' => \\Illuminate\\Support\\Str::random(60)])->save();
            $customer->tokens()->delete();
        }"""

MUTATIONS = [
    Mutation(
        name='M1 the revocation removed from the live account door',
        path=WEB,
        old=STORE_REVOKE,
        new='        /* removed */',
        test_file=TEST,
        filter='test_the_account_form_revokes_every_session_when_the_password_changes',
    ),
    Mutation(
        name='M2 the trigger narrowed to the password alone, leaving an email change unrevoked',
        path=WEB,
        old="        if ($customer->wasChanged('password') || $customer->wasChanged('email')) {",
        new="        if ($customer->wasChanged('password')) {",
        test_file=TEST,
        filter='test_the_account_form_revokes_every_session_when_the_email_changes',
    ),
    Mutation(
        name='M3 the trigger made unconditional -- a surname edit signs the shopper out of their phone',
        path=WEB,
        old="        if ($customer->wasChanged('password') || $customer->wasChanged('email')) {",
        new='        if (true) {',
        test_file=TEST,
        filter='test_a_profile_only_save_revokes_nothing',
    ),
    Mutation(
        name='M4 an explicit logout() after the revocation -- proves the corrected session case can fail',
        path=WEB,
        old="""        $customer->tokens()->delete();

        return redirect()->back()->with('success', __('Password update succefully.'));""",
        new="""        $customer->tokens()->delete();
        auth('customers')->logout();

        return redirect()->back()->with('success', __('Password update succefully.'));""",
        test_file=TEST,
        filter='test_the_shoppers_own_browser_session_survives_the_change',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
