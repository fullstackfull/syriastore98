#!/usr/bin/env python3
"""
P4-F102 -- is `CustomerPasswordChangeHandlerTest` load-bearing, and does it refuse the WRONG fix?

Five of six cases were red against unmodified source, so the fix as a whole is load-bearing. What
the mutations add is the thing a revert cannot show: that this file refuses the repairs somebody
would reach for instead.

  M1  the principal taken from the DEFAULT guard again (`auth()->user()`). The original defect.
  M2  THE REPAIR THE TAUTOLOGY INVITES: the branch restored with `||` corrected to `&&`, which
      routes a caller-supplied `type=admin` into the `users` write. A test suite that only checked
      "the shopper's password changes" would call this a fix.
  M3  the store limb dropped -- `auth('customers')->user()` instead of `shopper($store)`. Proves
      the cross-store case is load-bearing and not decoration.
  M4  the old-password check removed. Proves the fix did not buy its green by dropping the
      proof-of-knowledge gate.

Every one is expected to be CAUGHT.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/AccountProfileController.php'
TEST = 'tests/Feature/Security/CustomerPasswordChangeHandlerTest.php'

# THREE OF THESE FOUR ANCHORS WERE DEAD BY 2026-12-16, AND THE PROSE IS WHAT KILLED THEM.
# =================================================================================================
#
# The `F2` slice added a forty-line docblock between the old-password check and the write, and
# changed the write itself to `Customer::withoutGlobalScopes()->whereId(...)`. `CURRENT` spanned
# both, so M1, M2 and M4 matched ZERO times from that day; only M3, which stops at the `Hash::check`
# line, still landed. A full run would have printed three SURVIVED -- i.e. "this test tolerates the
# principal moving back to the default guard, tolerates the `&&` tautology, and tolerates the
# old-password check being deleted" -- which is the most alarming possible reading of a password
# handler and was entirely an artefact of the anchors. Re-pointed verbatim from the file; not one
# assertion, filter or claim changed.
#
# WHY THE ANCHOR IS FORTY-FIVE LINES AND HAS TO BE. M1 and M2 invert "which principal and which
# TABLE", which takes a replacement spanning the resolution AND the write, and the explanatory
# docblock sits between them. Narrowing it to the principal line alone cannot express the claim:
# the `instanceof Customer` guard refuses a `User`, so the handler would never reach the `users`
# write the case is named for. That span is the price of the claim, so this arm WILL go stale again
# the next time that prose is edited -- which is the argument for running the battery as part of any
# change to this handler rather than after it.
CURRENT = """        $customer = $this->shopper($store);

        if (! $customer instanceof Customer) {
            return redirect()->back()->with('error', __('Please login to continue.'));
        }

        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {
            return redirect()->back()->with('error', __("Old Password Does not match!"));
        }

        /*
         * F2 -- `withoutGlobalScopes()`, AS DEFENCE IN DEPTH. THE HARM IT WOULD PREVENT IS NOT
         * REACHABLE ON A REAL REQUEST, AND THE FIRST VERSION OF THIS COMMENT SAID OTHERWISE.
         * =========================================================================================
         *
         * WHAT IS TRUE. `Customer` IS one of the eleven models `config/tenancy.php` really scopes.
         * On a plain shopper request no tenant resolves and `null_tenant => 'open'` adds no
         * predicate; in a DUAL SESSION (`web` holding a merchant, `customers` holding a shopper --
         * one browser can hold both, because registration is open and the guards are separate
         * sessions) `StoreScope` resolves the MERCHANT's store and adds `store_id IN (...)`.
         *
         * WHAT WAS OVERCLAIMED, and the independent review of this change measured it: that a
         * NULL-`store_id` shopper could therefore be loaded and then fail to update, leaving the
         * handler reporting success over a zero-row write. It cannot. `EloquentUserProvider::
         * retrieveById()` goes through `$model->newQuery()`, which APPLIES global scopes, so in
         * that same dual session the row cannot be RETRIEVED either: `shopper($store)` returns null
         * and this handler answers "Please login to continue." Retrieval and write share one
         * predicate set, so there is no principal that can be loaded and then missed.
         *
         * The test that covers this reaches the write only because `actingAs()` installs an
         * in-memory principal with no provider read -- so its mutation shows the line is
         * load-bearing for the TEST, not that a hole was live. Said plainly here because this
         * project has corrected an overclaim of exactly this shape twice before.
         *
         * SO WHY KEEP IT. It is the convention `ownedAddress()` and `ownedTicket()` already follow
         * in this controller: the row is identified by the signed-in principal, so a tenant scope
         * can only ever subtract, and a write that depends on an unrelated guard's session for its
         * predicate is a defect waiting on a change to the provider. It costs nothing and it makes
         * the write's reach independent of who else is signed in.
         */
        #Update the new Password
        Customer::withoutGlobalScopes()->whereId($customer->id)->update([
            'password' => Hash::make($request->new_password)
        ]);"""

# M4 stops one statement earlier than `CURRENT` begins: it removes the proof-of-knowledge gate
# alone, leaving the principal resolution in place.
OLD_PASSWORD_GATE_AND_WRITE = """        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {
            return redirect()->back()->with('error', __("Old Password Does not match!"));
        }

        /*
         * F2 -- `withoutGlobalScopes()`, AS DEFENCE IN DEPTH. THE HARM IT WOULD PREVENT IS NOT
         * REACHABLE ON A REAL REQUEST, AND THE FIRST VERSION OF THIS COMMENT SAID OTHERWISE.
         * =========================================================================================
         *
         * WHAT IS TRUE. `Customer` IS one of the eleven models `config/tenancy.php` really scopes.
         * On a plain shopper request no tenant resolves and `null_tenant => 'open'` adds no
         * predicate; in a DUAL SESSION (`web` holding a merchant, `customers` holding a shopper --
         * one browser can hold both, because registration is open and the guards are separate
         * sessions) `StoreScope` resolves the MERCHANT's store and adds `store_id IN (...)`.
         *
         * WHAT WAS OVERCLAIMED, and the independent review of this change measured it: that a
         * NULL-`store_id` shopper could therefore be loaded and then fail to update, leaving the
         * handler reporting success over a zero-row write. It cannot. `EloquentUserProvider::
         * retrieveById()` goes through `$model->newQuery()`, which APPLIES global scopes, so in
         * that same dual session the row cannot be RETRIEVED either: `shopper($store)` returns null
         * and this handler answers "Please login to continue." Retrieval and write share one
         * predicate set, so there is no principal that can be loaded and then missed.
         *
         * The test that covers this reaches the write only because `actingAs()` installs an
         * in-memory principal with no provider read -- so its mutation shows the line is
         * load-bearing for the TEST, not that a hole was live. Said plainly here because this
         * project has corrected an overclaim of exactly this shape twice before.
         *
         * SO WHY KEEP IT. It is the convention `ownedAddress()` and `ownedTicket()` already follow
         * in this controller: the row is identified by the signed-in principal, so a tenant scope
         * can only ever subtract, and a write that depends on an unrelated guard's session for its
         * predicate is a defect waiting on a change to the provider. It costs nothing and it makes
         * the write's reach independent of who else is signed in.
         */
        #Update the new Password
        Customer::withoutGlobalScopes()->whereId($customer->id)->update([
            'password' => Hash::make($request->new_password)
        ]);"""

MUTATIONS = [
    Mutation(
        name='M1 the principal back on the default guard',
        path=CONTROLLER,
        old=CURRENT,
        new="""        if (!Hash::check($request->old_password, auth()->user()->password)) {
            return redirect()->back()->with('error', __("Old Password Does not match!"));
        }

        User::whereId(auth()->user()->id)->update([
            'password' => Hash::make($request->new_password)
        ]);""",
        test_file=TEST,
        filter='test_the_storefront_password_change_never_writes_a_users_row',
    ),
    Mutation(
        name='M2 the branch restored with the tautology "corrected" to &&',
        path=CONTROLLER,
        old=CURRENT,
        new="""        if (!empty($request->type) && ($request->type != 'admin' && $request->type != 'superadmin')) {
            if (!Hash::check($request->old_password, auth('customers')->user()->password)) {
                return redirect()->back()->with('error', __("Old Password Does not match!"));
            }

            Customer::whereId(auth('customers')->user()->id)->update([
                'password' => Hash::make($request->new_password)
            ]);
        } else {
            if (!Hash::check($request->old_password, auth()->user()->password)) {
                return redirect()->back()->with('error', __("Old Password Does not match!"));
            }

            User::whereId(auth()->user()->id)->update([
                'password' => Hash::make($request->new_password)
            ]);
        }""",
        test_file=TEST,
        filter='test_a_posted_type_cannot_steer_the_handler_at_any_value',
    ),
    Mutation(
        name='M3 the store limb dropped from the principal',
        path=CONTROLLER,
        old="""        $customer = $this->shopper($store);

        if (! $customer instanceof Customer) {
            return redirect()->back()->with('error', __('Please login to continue.'));
        }

        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {""",
        new="""        $customer = auth('customers')->user();

        if (! $customer instanceof Customer) {
            return redirect()->back()->with('error', __('Please login to continue.'));
        }

        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {""",
        test_file=TEST,
        filter='test_a_shopper_of_another_store_is_refused_on_this_storefront',
    ),
    Mutation(
        name='M4 the old-password check removed',
        path=CONTROLLER,
        old=OLD_PASSWORD_GATE_AND_WRITE,
        new="""        #Update the new Password
        Customer::withoutGlobalScopes()->whereId($customer->id)->update([
            'password' => Hash::make($request->new_password)
        ]);""",
        test_file=TEST,
        filter='test_a_wrong_old_password_is_still_refused',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
