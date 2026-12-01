#!/usr/bin/env python3
"""
MUTATION PROOF FOR THE TILL'S CUSTOMER/ADDRESS FIX (PosController::tillCustomerAndAddress).

Run from the repository root:  python3 tests/Support/bin/mutate-pos-customer-address.py

The fix replaced three hand-copied pairs of statements with one shared predicate, and it changed
four things. Each mutation below removes exactly ONE of them and names the case that must notice.
The point of doing it one at a time is that the four defects interact: the null dereference (M3,
M4) is what REFUTED the reported cross-tenant read, so a run that applied several at once could not
tell which control was doing the work.

  M1  the store comes from the request again   CAUGHT   by the operator case
  M2  the address is matched on `id` again     CAUGHT   by the panel case
  M2b the same, asserted on the stored sale    SURVIVED declared equivalent, see below
  M3  the null customer is not short-circuited CAUGHT   by the mistyped-name case
  M4  `create()`'s guard is `isset()` again    SURVIVED declared equivalent, see below
  M5  the sale records the ADDRESS id again    CAUGHT   by the sale case
  M7  an unpredicated read, `find()` spelling  CAUGHT   by the WIDENED census
  M8  ... `firstWhere()`, a spelling nobody
      ever wrote a ratchet for                 CAUGHT   by the WIDENED census
  M9  the owner taken from `request()->`       CAUGHT   by the widened census, ON THE SECOND TRY

SEVEN CAUGHT, TWO DECLARED SURVIVORS, AND A TENTH CHANGE WITHDRAWN BY THIS SCRIPT. Each survivor is
kept in the list with its diagnosis so a later reader meets the finding instead of re-deriving it.

  M9   AND IT SURVIVED THE FIRST RUN, WHICH IS THE MOST USEFUL RESULT IN THIS SCRIPT. The widened
       census's "the owner may not come from request input" case matched only `$request`, and this
       mutation used `request()->customer_id` -- the helper-function form, which is live elsewhere
       in this codebase. So my own census was short by exactly the spelling `CLAUDE.md` section 3
       warns about, in the case written to enforce that very rule. The pattern now covers both
       forms, M9 is CAUGHT, and it is kept so the gap cannot reopen.

  M2b  EQUIVALENT GIVEN M5's FIX. Once the sale writes `$customer->id`, the shape of the ADDRESS
       lookup cannot change what the sale records -- so the stored-row case can only ever catch M5.
       M2 is caught by the PANEL case, which is where the address lookup's shape is observable.
       Kept because "the sale case does not watch the address lookup" is worth knowing before
       somebody deletes the panel case as redundant.

  M4   A GENUINE EQUIVALENT MUTANT, and the measurement corrected my own reasoning. I changed
       `create()`'s guard from `isset($customer_detail)` to `!empty($customer_detail)` believing a
       null customer would now enter the `else` branch and dereference `$customer_detail->name`.
       **`isset()` is FALSE for null**, so the two expressions agree for every value
       `tillCustomerAndAddress()` can return -- a `Customer`, or null. The edit is kept because it
       matches the sibling guard in `printView()`, which already read `!empty()`, and because it
       is the correct expression if the helper ever returns `0` or `''`; it is NOT part of the fix
       and nothing can observe it. Said plainly rather than left looking load-bearing.

  WITHDRAWN: a tenth change, `$details['store']['name'] ?? ''` at the four sites that read it. Added
  on the belief that a null store would otherwise raise an undefined-key warning on the walk-in
  branch my null guard newly reaches. Mutated against BOTH the mistyped-name case and the operator
  case: it SURVIVED both, because a merchant and an operator always resolve a store, and the only
  principal who does not (`current_store = null`) dies two expressions later anyway -- `$store` is
  null, `$store['city'] = ...` silently converts it to an ARRAY, and `$store->address` raises
  `Attempt to read property "address" on array`. So the guard was not load-bearing, nothing could
  observe it, and it was REVERTED rather than kept as noise in a controller other work may touch.
  The `$store['city']` defect it was shadowing is pre-existing, is named in the test file, and is
  deliberately not repaired here.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

POS = 'app/Http/Controllers/PosController.php'
TEST = 'tests/Feature/Security/PosCustomerAddressTenancyTest.php'
CENSUS = 'tests/Unit/Security/DeliveryAddressReadsArePredicatedTest.php'

MUTATIONS = [
    Mutation(
        name='POSADDR/M1 the store comes from $request->store_id again',
        path=POS,
        old="""        $storeId = getCurrentStore();

        if (empty($name) || empty($storeId)) {""",
        new="""        $storeId = request()->store_id;

        if (empty($name) || empty($storeId)) {""",
        test_file=TEST,
        filter='test_the_operator_till_composes_this_stores_shopper_not_another_stores',
    ),
    Mutation(
        name='POSADDR/M2 the address is matched on `id` against the customer key again',
        path=POS,
        old="DeliveryAddress::where('customer_id', $customer->id)->where('store_id', $storeId)->first(),",
        new="DeliveryAddress::where('id', $customer->id)->where('store_id', $storeId)->first(),",
        test_file=TEST,
        filter='test_the_till_panel_shows_the_address_the_customer_actually_has',
    ),
    Mutation(
        name='POSADDR/M2b the same mutation, against the stored sale',
        path=POS,
        old="DeliveryAddress::where('customer_id', $customer->id)->where('store_id', $storeId)->first(),",
        new="DeliveryAddress::where('id', $customer->id)->where('store_id', $storeId)->first(),",
        test_file=TEST,
        filter='test_a_till_sale_does_not_record_an_address_id_as_its_customer',
    ),
    Mutation(
        name='POSADDR/M3 a customer that matches nothing is no longer short-circuited',
        path=POS,
        old="""        if ($customer === null) {
            return [null, null];
        }""",
        new="""        if (false) {
            return [null, null];
        }""",
        test_file=TEST,
        filter='test_a_name_that_matches_no_customer_is_not_a_server_error',
    ),
    Mutation(
        name="POSADDR/M4 create()'s guard is isset() again, which is true for a NULL customer",
        path=POS,
        old="                if (!empty($details['customer']) || !empty($customer_detail)) {",
        new="                if (!empty($details['customer']) || isset($customer_detail)) {",
        test_file=TEST,
        filter='test_a_name_that_matches_no_customer_is_not_a_server_error',
    ),
    Mutation(
        name='POSADDR/M5 the sale records the ADDRESS id as its customer again',
        path=POS,
        old="                    $purchased_products->customer_id = isset($customer->id) ? $customer->id : '';",
        new="                    $purchased_products->customer_id = isset($cust_details->id) ? $cust_details->id : '';",
        test_file=TEST,
        filter='test_a_till_sale_does_not_record_an_address_id_as_its_customer',
    ),
    # ---------------------------------------------------------------------------------------------
    # THE WIDENED RATCHET'S OWN FALSIFICATION. `DeliveryAddressReadsArePredicatedTest` was scoped to
    # two files, which is why it could not see the three PosController sites. These two prove the
    # widened census sees `app/` and that it catches a spelling nobody has written -- which is the
    # whole point of enumerating the SAFE set instead of hunting for dangerous ones.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='POSADDR/M7 the widened census must see an unpredicated read in PosController',
        path=POS,
        old="            DeliveryAddress::where('customer_id', $customer->id)->where('store_id', $storeId)->first(),",
        new="            DeliveryAddress::find($customer->id),",
        test_file=CENSUS,
        filter='test_every_address_statement_in_the_application_names_an_owner',
    ),
    Mutation(
        name='POSADDR/M8 ... including a spelling no ratchet was written for',
        path=POS,
        old="            DeliveryAddress::where('customer_id', $customer->id)->where('store_id', $storeId)->first(),",
        new="            DeliveryAddress::firstWhere('store_id', $storeId),",
        test_file=CENSUS,
        filter='test_every_address_statement_in_the_application_names_an_owner',
    ),
    Mutation(
        name='POSADDR/M9 and the owner may not come from the request',
        path=POS,
        old="            DeliveryAddress::where('customer_id', $customer->id)->where('store_id', $storeId)->first(),",
        new="            DeliveryAddress::where('customer_id', request()->customer_id)->first(),",
        test_file=CENSUS,
        filter='test_no_address_statement_takes_its_owner_from_request_input',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
