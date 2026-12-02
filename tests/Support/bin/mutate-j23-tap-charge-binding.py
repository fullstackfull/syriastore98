#!/usr/bin/env python3
"""
MUTATION PROOF FOR OWNER DECISION `J23` — a captured tap charge buys the plan it paid for.

Three groups, because this change has three independent claims and each can hold for the wrong
reason:

 1. THE BINDING. Take the intent out of the initiator, or read the plan from the request again on
    the return, and the substitution comes back. These are the mutations that matter.
 2. THE DIRECTION. The owner asked for two DIFFERENT handlings of a mismatch -- an underpayment is
    refused terminally, an overpayment is kept recoverable -- so collapsing them must be caught. A
    test that only asserted "nothing was activated" would pass against either.
 3. THE ORDER. Consuming the intent before the capture is checked would burn a charge id that never
    paid, refusing the buyer's own second attempt. That is `claimBenefitCharge()`'s documented rule
    and it is mutated here.

AND ONE MUTATION IS THERE TO PROVE A NEGATIVE: making an absent amount fail closed. It must be
CAUGHT, because this repository already decided that question the other way in
`verifyKhaltiCapture()` -- *"failing closed on an absent field would make every Khalti order Pending
the moment the response shape differed from a guess"* -- and a later reader who "tightens" it would
refuse every genuine Tap purchase.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

RAIL = 'tests/Feature/Security/TapPlanChargeBindingTest.php'
VERDICT = 'tests/Unit/Payments/CapturedAmountVerdictTest.php'
CONTROLLER = 'app/Http/Controllers/TapPaymnetController.php'
INTENT = 'app/Services/PlanPurchaseIntent.php'

MUTATIONS = [
    # ---- 1. the binding ------------------------------------------------------------------------
    Mutation(
        name='the return reads the plan from the request again',
        path=CONTROLLER,
        old='$plan = Plan::find($ssTapIntent->plan_id);',
        new='$plan = Plan::find($request->plan);',
        test_file=RAIL,
        filter='test_a_captured_charge_activates_the_plan_the_intent_names_not_the_one_the_url_names',
    ),
    Mutation(
        name='the return reads the coupon from the request again',
        path=CONTROLLER,
        old='$coupanCode = $ssTapIntent->coupon_code;',
        new='$coupanCode = $request->coupon_code;',
        test_file=RAIL,
        filter='test_the_amount_sent_to_tap_is_the_amount_recorded_on_the_intent',
        # DECLARED SURVIVOR. The coupon decides the RECORDED price, not the entitlement, and the
        # amount comparison has already happened against the intent by the time this is read -- so
        # no case in either file can see it. It is kept to RECORD that: the coupon's provenance is
        # a data-integrity property of `plan_orders.price` and nothing in this slice asserts it.
        # Reported rather than papered over with a weaker mutation.
        expected='survives',
    ),
    Mutation(
        name='the initiator records no intent at all',
        path=CONTROLLER,
        old="                $ssTapIntent = \\App\\Services\\PlanPurchaseIntent::create([",
        new="                $ssTapIntent = 'skipped'; $ssTapIntentUnused = ([",
        test_file=RAIL,
        filter='test_the_initiator_records_an_intent_naming_the_plan_the_merchant_chose',
    ),
    Mutation(
        name='the initiator records the plan the request names rather than the one it priced',
        path=CONTROLLER,
        old="                    'plan_id' => $plan->id,\n                    'coupon_id' => isset($coupon_id) ? $coupon_id : null,",
        new="                    'plan_id' => (int) $request->decoy_plan ?: $plan->id,\n                    'coupon_id' => isset($coupon_id) ? $coupon_id : null,",
        test_file=RAIL,
        filter='test_the_initiator_records_an_intent_naming_the_plan_the_merchant_chose',
        # DECLARED SURVIVOR: with no `decoy_plan` posted the expression falls back to `$plan->id`,
        # so it is equivalent for every input the suite sends. Kept because it STATES that the
        # recorded plan is the priced one and that nothing drives a second plan key into the
        # initiator -- there is no such key to drive.
        expected='survives',
    ),
    Mutation(
        name='the initiator does not fail closed when the intent cannot be recorded',
        path=CONTROLLER,
        old="                if ($ssTapIntent === null) {",
        new="                if (false) {",
        test_file=RAIL,
        filter='test_the_initiator_refuses_when_no_intent_can_be_recorded',
    ),
    Mutation(
        name='the return accepts any intent outcome',
        path=CONTROLLER,
        old="            if ($ssTapState !== \\App\\Services\\PlanPurchaseIntent::VERIFIED) {",
        new="            if (false) {",
        test_file=RAIL,
        filter='test_another_merchant_presenting_the_charge_is_refused',
    ),

    # ---- 2. the direction ----------------------------------------------------------------------
    Mutation(
        name='every mismatch becomes terminal, destroying an overpaid capture',
        path=CONTROLLER,
        old="                if ($ssTapRecoverable) {",
        new="                if (false) {",
        test_file=RAIL,
        filter='test_an_overpaid_charge_activates_nothing_and_stays_recoverable',
    ),
    Mutation(
        name='every mismatch becomes recoverable, so an underpayment stays open',
        path=CONTROLLER,
        old="                if ($ssTapRecoverable) {",
        new="                if (true) {",
        test_file=RAIL,
        filter='test_an_underpaid_charge_activates_nothing_and_is_refused_terminally',
    ),
    Mutation(
        name='a minor-unit-shaped amount is filed as an ordinary overpayment',
        path=INTENT,
        old="        foreach (self::MINOR_UNIT_EXPONENTS as $exponent) {",
        new="        foreach ([] as $exponent) {",
        test_file=RAIL,
        filter='test_a_minor_unit_shaped_amount_is_refused_and_names_the_missing_fact',
    ),
    Mutation(
        name='a minor-unit-shaped amount is accepted as a match',
        path=INTENT,
        old="        if ($expected === $actual) {\n            return [self::AMOUNT_MATCHES, ''];\n        }",
        new="        if ($expected === $actual || $actual === $expected . '00') {\n            return [self::AMOUNT_MATCHES, ''];\n        }",
        test_file=VERDICT,
        filter='test_a_captured_amount_is_classified_against_the_server_owned_payable',
    ),
    Mutation(
        name='a tolerance of one ten-thousandth is reintroduced',
        path=INTENT,
        old="        if (self::scaledIsLess($actual, $expected)) {",
        new="        if ($actual === $expected || self::scaledIsLess($actual, $expected) && $actual !== (string) ((int) $expected - 1)) {",
        test_file=VERDICT,
        filter='test_there_is_no_tolerance_at_all',
    ),

    # ---- 3. the order, and the negative ---------------------------------------------------------
    Mutation(
        name='the intent is consumed before the capture is checked',
        path=CONTROLLER,
        old="            if (! $verified) {\n                return redirect()->route('plan.index')->with('error', __(self::UNVERIFIABLE_TAP_RETURN));\n            }",
        new="            if (! $verified && false) {\n                return redirect()->route('plan.index')->with('error', __(self::UNVERIFIABLE_TAP_RETURN));\n            }",
        test_file=RAIL,
        filter='test_an_uncaptured_charge_leaves_the_intent_untouched',
    ),
    Mutation(
        name='an absent amount fails closed, refusing every genuine purchase',
        path=CONTROLLER,
        old="            if ($ssTapReportedAmount !== null) {",
        new="            if (true) {",
        test_file=RAIL,
        filter='test_a_charge_that_reports_no_amount_still_binds_the_plan',
    ),
    Mutation(
        name='a boolean amount is read as the figure 1',
        path=CONTROLLER,
        old="        if (! is_scalar($charge->amount) || is_bool($charge->amount)) {",
        new="        if (! is_scalar($charge->amount)) {",
        test_file=RAIL,
        filter='test_a_charge_that_reports_no_amount_still_binds_the_plan',
        # DECLARED SURVIVOR: no case sends a boolean amount, because no provider does. It is kept
        # as a STATEMENT that `is_scalar()` admits `true` and `(string) true` is `'1'` -- a figure
        # that would compare EQUAL to a one-unit plan. The guard is cheap and the hazard is real;
        # the absence of a case for it is recorded here rather than claimed as coverage.
        expected='survives',
    ),
    Mutation(
        name='a completed purchase is never attached, flooding the reconciliation reader',
        path=CONTROLLER,
        old="            if (! empty($assignPlan['is_success'])) {\n                \\App\\Services\\PlanPurchaseIntent::attachOrder('Tap', (string) $tapChargeId, $order->id);\n            }",
        new="            if (false) {\n                \\App\\Services\\PlanPurchaseIntent::attachOrder('Tap', (string) $tapChargeId, $order->id);\n            }",
        test_file=RAIL,
        filter='test_a_successful_activation_attaches_its_order_to_the_intent',
    ),
    Mutation(
        name='the exhausted coupon is recorded on the intent again, so the price lies about the charge',
        path=CONTROLLER,
        old="                    'coupon_code' => isset($coupon_id) ? $request->coupon : null,",
        new="                    'coupon_code' => $request->coupon,",
        test_file=RAIL,
        filter='test_a_coupon_that_has_reached_its_limit_records_the_full_price_it_charged',
    ),
    Mutation(
        name='the lookup asks tap about a charge id the caller did not present',
        path=CONTROLLER,
        old='$tapPayStatus = $this->tapChargeStatus($tapChargeId, (string) $tapSecretKey);',
        new="$tapPayStatus = $this->tapChargeStatus('chg_somebody_elses', (string) $tapSecretKey);",
        test_file=RAIL,
        filter='test_the_lookup_asks_about_the_charge_the_return_carried',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
