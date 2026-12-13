#!/usr/bin/env python3
"""
MUTATIONS FOR `SUPPORT-004`'s FOURTH CLAUSE — THE SCOPED SUPPORT CONSOLE.

Every clause of this surface's authorisation, its two tenant predicates, its audit write and its
display ceiling, each deleted in turn. The whole suite passed on its FIRST run, which is exactly the
state this project treats as unproven: a test that has never been red has not been shown to measure
anything. So each mutation names the one case that should go red, and the harness rejects an anchor
that does not match and a filter that selects nothing.

WHY EACH ONE IS HERE RATHER THAN BEING OBVIOUS:

 C1  The `grantee_id` clause is the ONLY thing between operator A and a grant issued to operator B.
     Both principals pass `PlatformOperatorOnly` and both pass `SupportAccessQueue::permits()`, so
     neither the middleware nor the gate can supply it.
 C2  `grantIsActive()` carries revocation, expiry, consent, the kind ceiling and scope coverage. It
     is deleted once and its absence is asserted on the REVOKED case, because a surface that
     resolved authorisation once would keep serving after the merchant ended the access.
 C3  The served-slice test is what makes `settings` refused by name rather than rendered empty.
 T4  The orders predicate. `Order` is in neither `scoped_models` nor registered with `StoreScope`,
     so nothing else in the ORM would refuse.
 T5  The customers predicate, which is a DIFFERENT query from T4's -- one case proves one query.
 T6  `whereNull('deleted_at')`: `DB::table()` never reaches the model layer, so without it the
     console shows support people the merchant cannot see on their own screen.
 A7  The audit write. The mechanism's promise is "a merchant gets a list rather than a yes".
 A8  One `door` value for all three slices, which is the shape that tells a merchant only that
     support read *something* -- `slice` is not in `SupportAccessTrail::SHOWN_DETAILS` and would be
     dropped.
 L9  The row ceiling, whose absence makes "showing the newest 50 of 53" a false sentence.
 P10 The grantee filter on the INDEX, which is a second copy of C1's question in the service rather
     than the controller, and is the one that decides what the operator is OFFERED.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CONTROLLER = 'app/Http/Controllers/SupportAccessConsoleController.php'
CONSOLE = 'app/Support/SupportAccess/SupportAccessConsole.php'
TEST = 'tests/Feature/Saas/SupportAccessScopedConsoleTest.php'

MUTATIONS = [
    Mutation(
        name='C1 any operator may open any operator\'s grant',
        path=CONTROLLER,
        old='        if ((int) $row->grantee_id !== (int) $operator->id) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_grant_issued_to_another_operator_is_refused_and_says_so',
    ),
    Mutation(
        name='C2 the gate is not re-asked, so a revoked grant keeps serving',
        path=CONTROLLER,
        old='        if (! SupportAccessGate::grantIsActive($row, $slice)) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_revoked_grant_is_refused',
    ),
    Mutation(
        name='C3 a settings grant is served instead of refused by name',
        path=CONTROLLER,
        old='        if (! SupportAccessConsole::servesSlice($slice)) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_a_settings_slice_is_refused_with_its_own_sentence',
    ),
    Mutation(
        name='T4 the orders slice reads every store\'s orders',
        path=CONSOLE,
        old="""            self::SLICE_ORDERS => DB::table('orders')
                ->where('store_id', $storeId)""",
        new="""            self::SLICE_ORDERS => DB::table('orders')
                ->whereNotNull('id')""",
        test_file=TEST,
        filter='test_an_orders_grant_opens_the_orders_page_and_shows_only_that_stores_orders',
    ),
    Mutation(
        name='T5 the customers slice reads every store\'s shoppers',
        path=CONSOLE,
        old="""            self::SLICE_CUSTOMERS => DB::table('customers')
                ->where('store_id', $storeId)""",
        new="""            self::SLICE_CUSTOMERS => DB::table('customers')
                ->whereNotNull('id')""",
        test_file=TEST,
        filter='test_a_customers_grant_opens_the_customers_page_and_shows_only_that_stores_shoppers',
    ),
    Mutation(
        name='T6 removed shoppers are shown to support',
        path=CONSOLE,
        old="                ->whereNull('deleted_at')",
        new="                ->whereNotNull('id')",
        test_file=TEST,
        filter='test_a_removed_shopper_is_not_shown_on_the_customers_page',
    ),
    Mutation(
        name='A7 reading a slice records nothing on the merchant\'s trail',
        path=CONTROLLER,
        old="""        SupportAccessGrants::recordUse($row, $operator, [
            'door' => SupportAccessConsole::DOORS[$slice],
        ]);""",
        new='        // the use is not recorded',
        test_file=TEST,
        filter='test_opening_a_slice_records_a_use_the_merchant_can_read',
    ),
    Mutation(
        name='A8 one door value for every slice, so the trail says only "something"',
        path=CONTROLLER,
        old="            'door' => SupportAccessConsole::DOORS[$slice],",
        new="            'door' => 'impersonation',",
        test_file=TEST,
        filter='test_each_slice_opened_is_its_own_line_on_the_merchants_trail',
    ),
    Mutation(
        name='L9 the row ceiling is not applied, so the stated cut is false',
        path=CONSOLE,
        old='        $rows = $query->limit(self::ROW_LIMIT)->get()->all();',
        new='        $rows = $query->get()->all();',
        test_file=TEST,
        filter='test_a_truncated_slice_says_how_many_rows_there_really_are',
    ),
    Mutation(
        name='P10 the index offers every operator\'s grants, not the signed-in one\'s',
        path=CONSOLE,
        old="            ->where('grantee_id', $operator->id)",
        new="            ->whereNotNull('grantee_id')",
        test_file=TEST,
        filter='test_the_index_lists_only_the_signed_in_operators_own_grants',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
