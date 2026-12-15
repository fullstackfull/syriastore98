#!/usr/bin/env python3
"""
F1 / F2 / F3 -- is each piece load-bearing, and does the suite refuse the WRONG fixes?

Failing-first was measured for all three (F1: 4 of 12 red; F2's case is new and its fix was already
in, so a mutation is the ONLY evidence it is load-bearing; F3: 2 of 6 red). What the mutations add
is the thing a revert cannot show: that these tests refuse the repairs somebody would reach for.

  M1  web path: token revocation removed. The original F1 on that door.
  M2  web path: remember_token rotation removed. The second credential.
  M3  web path: revocation moved ABOVE the old-password check, so a wrong guess signs a shopper out
      of every device. Must be caught by the refusal control.
  M4  API path: `keep` forced to null -- which is EXACTLY what `currentAccessToken()` would have
      returned here, since CustomAuth never calls withAccessToken(). This is the regression the
      obvious implementation ships: the caller logged out by their own successful request.
  M5  API path: revocation removed entirely.
  M6  F2: `withoutGlobalScopes()` removed from the web write. The zero-row no-op.
  M7  F3: the default-guard question restored.
  M8  F3: the shopper branch replaced by `'0'` for everyone -- a "fix" that stops the crash and
      silently drops every attribution.

All eight are expected to be CAUGHT.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

WEB = 'app/Http/Controllers/AccountProfileController.php'
API = 'app/Http/Controllers/Api/ApiController.php'
F1TEST = 'tests/Feature/Security/PasswordChangeRevokesOtherSessionsTest.php'
F2TEST = 'tests/Feature/Security/CustomerPasswordChangeHandlerTest.php'
F3TEST = 'tests/Feature/Security/NewsletterSubscribeGuardTest.php'

WEB_REVOKE = """        $customer->forceFill(['remember_token' => \\Illuminate\\Support\\Str::random(60)])->save();
        $customer->tokens()->delete();"""

MUTATIONS = [
    Mutation(
        name='M1 web path: token revocation removed',
        path=WEB,
        old=WEB_REVOKE,
        new="        $customer->forceFill(['remember_token' => \\Illuminate\\Support\\Str::random(60)])->save();",
        test_file=F1TEST,
        filter='test_the_web_change_revokes_every_token_on_the_account',
    ),
    Mutation(
        name='M2 web path: remember_token rotation removed',
        path=WEB,
        old=WEB_REVOKE,
        new='        $customer->tokens()->delete();',
        test_file=F1TEST,
        filter='test_the_web_change_rotates_the_remember_token',
    ),
    Mutation(
        name='M3 web path: revocation moved above the old-password check',
        path=WEB,
        old="""        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {""",
        new="""        $customer->tokens()->delete();

        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {""",
        test_file=F1TEST,
        filter='test_a_refused_web_change_revokes_nothing',
    ),
    Mutation(
        name='M4 API path: keep forced to null -- what currentAccessToken() would have given',
        path=API,
        old='        $keep = $presented?->getKey();',
        new='        $keep = null;',
        test_file=F1TEST,
        filter='test_the_api_change_revokes_the_other_sessions_and_keeps_the_callers_own',
    ),
    Mutation(
        name='M5 API path: revocation removed entirely',
        path=API,
        old="""        $customer->tokens()
            ->when($keep !== null, fn ($query) => $query->where('id', '!=', $keep))
            ->delete();""",
        new='        /* removed */',
        test_file=F1TEST,
        filter='test_the_api_change_revokes_the_other_sessions_and_keeps_the_callers_own',
    ),
    Mutation(
        name='M6 F2: withoutGlobalScopes() removed from the web write',
        path=WEB,
        old="        Customer::withoutGlobalScopes()->whereId($customer->id)->update([",
        new='        Customer::whereId($customer->id)->update([',
        test_file=F2TEST,
        filter='test_a_shopper_whose_row_carries_no_store_still_has_their_password_changed',
    ),
    Mutation(
        name='M7 F3: the default-guard question restored',
        path=WEB,
        old="""        $shopper = auth('customers')->user();
        $newsletter->user_id = $shopper instanceof Customer ? (string) $shopper->id : '0';""",
        new="""        if (auth()->user()) {
            $newsletter->user_id = auth('customers')->user()->id;
        } else {
            $newsletter->user_id = '0';
        }""",
        test_file=F3TEST,
        filter='test_a_panel_only_session_does_not_crash_the_newsletter_form',
    ),
    Mutation(
        name="M8 F3: every subscriber recorded as a guest -- a fix that stops the crash and drops the attribution",
        path=WEB,
        old="        $newsletter->user_id = $shopper instanceof Customer ? (string) $shopper->id : '0';",
        new="        $newsletter->user_id = '0';",
        test_file=F3TEST,
        filter='test_a_signed_in_shopper_is_still_recorded_as_the_owner',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
