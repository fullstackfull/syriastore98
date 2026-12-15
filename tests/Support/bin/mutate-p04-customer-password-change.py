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

CURRENT = """        $customer = $this->shopper($store);

        if (! $customer instanceof Customer) {
            return redirect()->back()->with('error', __('Please login to continue.'));
        }

        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {
            return redirect()->back()->with('error', __("Old Password Does not match!"));
        }

        #Update the new Password
        Customer::whereId($customer->id)->update([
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
        old="""        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {
            return redirect()->back()->with('error', __("Old Password Does not match!"));
        }

        #Update the new Password
        Customer::whereId($customer->id)->update([""",
        new="""        #Update the new Password
        Customer::whereId($customer->id)->update([""",
        test_file=TEST,
        filter='test_a_wrong_old_password_is_still_refused',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
