#!/usr/bin/env python3
"""
`GAP-214` / `GAP-203` RESIDUAL — THE GATEWAY-RETURN REDEMPTION PRINCIPAL. Mutation roster.
==================================================================================================

`RewardRedemptionGatewayReturnGateTest` was written BEFORE the guard: on the parent commit
`4ac151b9b` its eight A-then-B cases and its eight file-part cases were red and its premises and its
byte-for-byte control were green, which is the first half of this project's TDD rule and is recorded
in the hand-back. This roster is the second half, made repeatable: each entry removes or weakens one
limb and names the case that must notice.

TWO ENTRIES ARE AIMED AT THE STRUCTURAL CENSUS AND NOT AT BEHAVIOUR (M12, M13), because four of the
eight return writers cannot be driven through HTTP in this container -- AuthorizeNet fatals on its
own SDK setup, Khalti and NMI would reach a provider host, and PayU is unrouted -- so no behavioural
case can see the call disappear from one of those four. The census is the bound there and it needs
its own mutant.

M14 IS DELIBERATELY `expected='survives'`, AND SAYING SO IS THE POINT. `! is_scalar($writes)` is the
second operand of a single `if`, and in every configuration this code can reach it answers the same
question as the first: after `adoptStoredCheckoutState()` the request's `customer_id` IS the stored
value, and the one way it can differ -- a multipart file part winning a BLANK merged value -- is
already refused by the file-bag check above. So removing that operand alone changes no outcome. It
is kept because the method is `protected` on a trait, takes a request from eight call sites and one
of them (PayU) never adopts at all; `RewardPointDiscount::for()`'s own docblock records what happens
when three mutually-covering guards are left unpinned, so this one is declared as covered-by-its-
neighbour rather than left to read as an independent control. M5 pins the statement as a whole.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

GUARD = 'app/Http/Controllers/Concerns/GuardsGatewayReturn.php'
PAIEMENTPRO = 'app/Http/Controllers/PaiementProPaymentController.php'
PAYU = 'app/Http/Controllers/PayUPaymentController.php'

TEST = 'tests/Feature/Commerce/RewardRedemptionGatewayReturnGateTest.php'

SWITCHED = 'test_a_shopper_who_returns_as_someone_else_cannot_redeem_the_stored_customers_balance'
ACCRUAL = 'test_a_refused_redemption_leaves_the_order_customer_on_the_accrual_branch'
BYTE_FOR_BYTE = 'test_a_matching_customers_amounts_are_byte_for_byte_what_they_were'
FILE_PART = 'test_a_file_part_named_customer_id_cannot_carry_a_redemption_through_a_return'

MUTATIONS = [
    # ------------------------------------------------------------------ the withdrawal itself
    Mutation(
        name='M1 the guard decides and withdraws nothing (the state comes back whatever it said)',
        path=GUARD,
        old="""        if ($this->returnWritesForTheStoredCustomer($request, $state)) {
            return $state;
        }""",
        new='        if (true) { return $state; }',
        test_file=TEST,
        filter=SWITCHED,
    ),
    Mutation(
        name='M2 the flag is set to `off` instead of REMOVED, so the refusal depends on a listener',
        path=GUARD,
        old="        unset($state[self::REDEMPTION_FLAG_KEY], $state['final_amount_point']);",
        new="        $state[self::REDEMPTION_FLAG_KEY] = 'off';",
        test_file=TEST,
        filter='test_directly_a_different_signed_in_customer_has_the_redemption_withdrawn',
    ),
    Mutation(
        name='M3 `final_amount_point` is left beside a withdrawn redemption',
        path=GUARD,
        old="        unset($state[self::REDEMPTION_FLAG_KEY], $state['final_amount_point']);",
        new='        unset($state[self::REDEMPTION_FLAG_KEY]);',
        test_file=TEST,
        filter='test_directly_the_posted_redemption_total_is_withdrawn_with_the_flag',
    ),
    Mutation(
        name='M4 the request bag keeps its flag, so a query-string copy survives the withdrawal',
        path=GUARD,
        old="        $request->merge([self::REDEMPTION_FLAG_KEY => 'off']);",
        new='        // the bag is left as the caller sent it',
        test_file=TEST,
        filter='test_directly_the_withdrawal_overrides_a_query_string_copy_of_the_flag',
    ),
    Mutation(
        name='M4b the withdrawal is not logged, so a real under-collection leaves no trail',
        path=GUARD,
        old="        Log::warning('Gateway return: the reward redemption was withdrawn, the customer is not the one who initiated.', [",
        new="        Log::debug('', [",
        test_file=TEST,
        filter='test_directly_a_withdrawal_is_logged_with_both_customers',
    ),
    Mutation(
        name='M4c a return that claimed nothing is withdrawn from and logged anyway',
        path=GUARD,
        old="""        if (! array_key_exists(self::REDEMPTION_FLAG_KEY, $state)) {
            return $state;
        }""",
        new='        // every return is treated as a redemption claim',
        test_file=TEST,
        filter='test_directly_a_state_that_claims_no_redemption_is_never_touched',
    ),

    # ------------------------------------------------------------------ the predicate's limbs
    Mutation(
        name='M5 the scalar test is dropped, so a non-scalar id is cast instead of refused',
        path=GUARD,
        old="""        if (! is_scalar($stored) || ! is_scalar($writes)) {
            return false;
        }""",
        new='        // the ids are cast whatever they are',
        test_file=TEST,
        filter='test_directly_a_state_whose_customer_id_is_an_array_is_refused_and_does_not_throw',
    ),
    Mutation(
        name='M6 the positive-id test is dropped, so two guests agree with each other',
        path=GUARD,
        old="""        if (! is_int($storedId) || $storedId < 1) {
            return false;
        }""",
        new='        // any stored id is accepted, including 0',
        test_file=TEST,
        filter='test_directly_a_stored_customer_of_zero_cannot_redeem',
    ),
    Mutation(
        name='M7 `filter_var` relaxed to a cast, so an id that only COERCES to a customer passes',
        path=GUARD,
        old="""        $storedId = filter_var(trim((string) $stored), FILTER_VALIDATE_INT);
        $writesId = filter_var(trim((string) $writes), FILTER_VALIDATE_INT);""",
        new="""        $storedId = (int) trim((string) $stored);
        $writesId = (int) trim((string) $writes);""",
        test_file=TEST,
        filter='test_directly_a_stored_id_that_only_coerces_to_a_customer_cannot_redeem',
    ),
    Mutation(
        name='M8 the comparison always agrees, so the stored customer is never checked',
        path=GUARD,
        old='        return $storedId === $writesId;',
        new='        return true;',
        test_file=TEST,
        filter=SWITCHED,
    ),
    Mutation(
        name='M9 the comparison never agrees, so a legitimate redemption is refused',
        path=GUARD,
        old='        return $storedId === $writesId;',
        new='        return false;',
        test_file=TEST,
        filter=BYTE_FOR_BYTE,
    ),
    Mutation(
        name='M10 the DEFAULT guard decides, so a merchant panel session refuses a shopper redemption',
        path=GUARD,
        old="""        $writes = auth('customers')->check()
            ? auth('customers')->id()
            : (! empty($request->customer_id) ? $request->customer_id : 0);""",
        new="""        $writes = auth()->check()
            ? auth()->id()
            : (! empty($request->customer_id) ? $request->customer_id : 0);""",
        test_file=TEST,
        filter='test_directly_a_merchant_session_is_not_a_shopper_and_decides_nothing',
    ),
    Mutation(
        name='M16 the DRIVER guard decides, so a courier session refuses a shopper redemption',
        path=GUARD,
        old="""        $writes = auth('customers')->check()
            ? auth('customers')->id()""",
        new="""        $writes = auth('deliveryboy')->check()
            ? auth('customers')->id()""",
        test_file=TEST,
        filter='test_directly_a_driver_session_is_not_a_shopper_and_decides_nothing',
    ),
    Mutation(
        name='M11 the file bag is not read, so a multipart part named customer_id carries a redemption',
        path=GUARD,
        old="""        if (array_key_exists('customer_id', $request->allFiles())) {
            return false;
        }""",
        new='        // the file bag is not consulted',
        test_file=TEST,
        filter=FILE_PART,
    ),

    # ------------------------------------------------------------------ the wiring
    Mutation(
        name='M12 PayU stops asking -- no behavioural case can see this one, the census is the bound',
        path=PAYU,
        old="        $requests_data = $this->withdrawRedemptionFromASwitchedPrincipal($request, 'payu', $requests_data);",
        new='        // the unrouted writer stops asking',
        test_file=TEST,
        filter='test_every_gateway_return_writer_withdraws_a_switched_principals_redemption',
    ),
    Mutation(
        name='M13 a driven writer calls the guard and DISCARDS the array it hands back',
        path=PAIEMENTPRO,
        old="            $requests_data = $this->withdrawRedemptionFromASwitchedPrincipal($request, 'paiementpro', $requests_data);",
        new="            $this->withdrawRedemptionFromASwitchedPrincipal($request, 'paiementpro', $requests_data);",
        test_file=TEST,
        filter=ACCRUAL,
    ),

    # ------------------------------------------------- declared equivalent; see the module docstring
    Mutation(
        name='M14 only the `$writes` operand of the scalar test is dropped (covered by its neighbour)',
        path=GUARD,
        old='        if (! is_scalar($stored) || ! is_scalar($writes)) {',
        new='        if (! is_scalar($stored)) {',
        test_file=TEST,
        filter='test_directly_a_state_whose_customer_id_is_an_array_is_refused_and_does_not_throw',
        expected='survives',
    ),
    Mutation(
        name='M15 the positive-id test keeps only `< 1` -- the GUEST half is covered by the comparison',
        path=GUARD,
        old='        if (! is_int($storedId) || $storedId < 1) {',
        new='        if ($storedId < 1) {',
        test_file=TEST,
        filter='test_directly_a_guest_state_with_no_customer_cannot_redeem',
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
