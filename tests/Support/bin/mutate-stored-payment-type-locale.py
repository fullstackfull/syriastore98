#!/usr/bin/env python3
"""Mutation roster: a stored `payment_type` is locale-independent, and the carrier pin is live.

=================================================================================================
WHAT THESE MUTATIONS PROTECT
=================================================================================================

Two slices, one roster, because they share an instrument
(`Tests\\Support\\Commerce\\PaymentTypeColumnWrites`) and a reader needs both measurements in one
place.

SLICE 1 -- every write of a `payment_type` COLUMN stores the canonical literal, so the identifier
does not depend on whichever language the buyer was using. 51 sites were converted, all of them
writing `plan_orders`. M1-M8 attack the conversion and the census that ratchets it; M9-M10 attack
the consequence (`plans/receipt.blade.php`'s Stripe arm, the third of three comparisons that F153
corrected two of) and the measurement that keeps a general read-side map off the table.

SLICE 2 -- `ApiController::place_order()` discarded the carrier the shopper chose. **CORRECTED
2026-12-14 under owner authorisation (`GAP-1423`), so M11 WAS INVERTED RATHER THAN DELETED.** It
used to APPLY the correction and require the pin to go red; the correction is now the baseline, so
mutating to it proved nothing and the roster said so -- `anchor appears 0 times`, which is the fifth
way a mutation run lies, caught by `StoredPaymentTypeMutationRosterIsLiveTest` in the required Unit
suite rather than by anyone reading the diff. M11 now REVERTS the correction and requires the drive
case to go red, which is the same control pointing the other way: without it the drive could rot
into a test that passes because nothing can move it.

=================================================================================================
NOTHING HERE IS DECLARED `survives`, AND TWO ENTRIES ONCE WERE -- WRONGLY
=================================================================================================

M12 and M13 were first declared `expected='survives'` on the argument that
`PlaceOrderRecordsTheChosenCarrierTest` cannot reach `OrderShippingMethod::idForStore()` while the
undefined-variable defect stands. The roster answered `WRONGLY-CAUGHT` for both. The argument was
right about the HANDLER and wrong about the TEST: the pin asserts the guard's answer directly as a
premise, so the ownership control is live today rather than dormant. Both entries are now plain
`caught` and carry what the re-reading found -- CLAUDE.md's rule is to re-read the equivalence
argument, not to flip the flag.

M9 SURVIVED its first run too, and the fix was a new test input rather than a weaker mutation; the
case it drives carries that measurement.
"""
import sys

sys.path.insert(0, __import__('os').path.dirname(__import__('os').path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CENSUS_TEST = 'tests/Unit/Localisation/StoredPaymentTypeIsLocaleIndependentTest.php'
RECEIPT_TEST = 'tests/Feature/Security/PlanReceiptLinkSurvivesTheBuyersLanguageTest.php'
CARRIER_TEST = 'tests/Feature/Commerce/PlaceOrderRecordsTheChosenCarrierTest.php'
SCANNER = 'tests/Support/Commerce/PaymentTypeColumnWrites.php'

MUTATIONS = [
    # ---------------------------------------------------------------- slice 1: the conversion
    Mutation(
        name='M1 the Stripe plan write goes back through the translator',
        path='app/Http/Controllers/StripePaymentController.php',
        old="""                            'payment_type' => 'STRIPE',
                            'payment_status' => isset(""",
        new="""                            'payment_type' => __('STRIPE'),
                            'payment_status' => isset(""",
        test_file=CENSUS_TEST,
        filter='test_no_payment_type_column_write_depends_on_the_buyers_language',
    ),
    Mutation(
        name='M2 the same reversion, seen by the RECEIPT consequence rather than by the census',
        path='app/Http/Controllers/StripePaymentController.php',
        old="""                            'payment_type' => 'STRIPE',
                            'payment_status' => isset(""",
        new="""                            'payment_type' => __('STRIPE'),
                            'payment_status' => isset(""",
        test_file=RECEIPT_TEST,
        filter='test_a_card_plan_purchase_keeps_its_invoice_link_in_every_language',
    ),
    Mutation(
        name='M3 the Iyzipay plan write goes back through the translator (the reported site)',
        path='app/Http/Controllers/IyziPayController.php',
        old="$order->payment_type = 'Iyzipay';",
        new="$order->payment_type = __('Iyzipay');",
        test_file=CENSUS_TEST,
        filter='test_no_payment_type_column_write_depends_on_the_buyers_language',
    ),
    Mutation(
        name='M4 a write the reporter did not name -- Sspay, one of three in one file',
        path='app/Http/Controllers/SspayController.php',
        # THREE IDENTICAL WRITES IN ONE FILE, so the anchor carries the line that makes it
        # unique -- `$statuses` is assigned 'Fail', 'pandding' and 'success' in the three arms.
        # `mutate.check()` refuses an anchor that occurs more than once, which is how this was
        # caught rather than silently mutating the first arm and claiming the third.
        old="""                $order->payment_type = 'Sspay';
                $order->payment_status = $statuses;
                $order->receipt = '';
                $order->txn_id = $txnId;
                $order->user_id = $user->id;
                $order->save();
                $assignPlan = $user->assignPlan($plan->id);""",
        new="""                $order->payment_type = __('Sspay');
                $order->payment_status = $statuses;
                $order->receipt = '';
                $order->txn_id = $txnId;
                $order->user_id = $user->id;
                $order->save();
                $assignPlan = $user->assignPlan($plan->id);""",
        test_file=CENSUS_TEST,
        filter='test_no_payment_type_column_write_depends_on_the_buyers_language',
    ),
    # ---------------------------------------------------------------- slice 1: the instrument
    Mutation(
        name='M5 the translator is declared locale-INDEPENDENT, making the census pass vacuously',
        path=SCANNER,
        old="private const LOCALE_INDEPENDENT_CALLS = ['strtolower', 'strtoupper', 'ucfirst', 'trim', 'clip'];",
        new="private const LOCALE_INDEPENDENT_CALLS = ['strtolower', 'strtoupper', 'ucfirst', 'trim', 'clip', '__', 'trans'];",
        test_file=CENSUS_TEST,
        filter='test_the_census_is_not_vacuous',
    ),
    Mutation(
        name='M6 the census stops looking at app/, so it reads clean over nothing',
        path=SCANNER,
        old="private const ROOTS = ['app', 'routes', 'database', 'config'];",
        new="private const ROOTS = ['routes', 'database', 'config'];",
        test_file=CENSUS_TEST,
        filter='test_the_census_is_not_vacuous',
    ),
    Mutation(
        name='M7 the property-write shape stops being recognised',
        path=SCANNER,
        old="if (! preg_match('/->\\s*payment_type\\s*=\\s*([^;]+);/', $line, $matches)) {",
        new="if (! preg_match('/->\\s*payment_type_NOPE\\s*=\\s*([^;]+);/', $line, $matches)) {",
        test_file=CENSUS_TEST,
        filter='test_the_census_is_not_vacuous',
    ),
    Mutation(
        name='M8 the model-write-array shape stops being recognised',
        path=SCANNER,
        old="""        'create', 'insert', 'update', 'fill', 'updateOrCreate', 'firstOrCreate',
        'insertGetId', 'forceFill', 'forceCreate', 'insertOrIgnore',""",
        new="""        'insert', 'update', 'fill', 'updateOrCreate', 'firstOrCreate',
        'insertGetId', 'forceFill', 'forceCreate', 'insertOrIgnore',""",
        test_file=RECEIPT_TEST,
        filter='test_premise_the_write_site_is_a_plan_order_column',
    ),
    # ---------------------------------------------------------------- slice 1: the consequence
    Mutation(
        name='M9 the receipt arm draws the invoice link for every payment type',
        path='resources/views/plans/receipt.blade.php',
        old="@if ($order->receipt != 'free coupon' && $order->payment_type == 'STRIPE')",
        new="@if ($order->receipt != 'free coupon')",
        test_file=RECEIPT_TEST,
        filter='test_a_payment_type_with_no_arm_is_not_given_the_card_invoice_link',
    ),
    Mutation(
        name='M10 zh stops colliding, which is what keeps a general read-side map off the table',
        path='resources/lang/zh.json',
        old='"STRIPE": "子",',
        new='"STRIPE": "条纹支付服务商",',
        test_file=CENSUS_TEST,
        filter='test_a_general_read_side_mapping_back_to_a_gateway_is_ambiguous',
    ),
    # ---------------------------------------------------------------- slice 2: the carrier pin
    Mutation(
        name='M11 the carrier correction is reverted, and the drive must go RED and say so',
        path='app/Http/Controllers/Api/ApiController.php',
        old="idForStore($request['method_id'] ?? 0, $store->id ?? 0, 'ApiController::place_order')",
        new="idForStore($requests_data['method_id'] ?? 0, $store->id ?? 0, 'ApiController::place_order')",
        test_file=CARRIER_TEST,
        filter='test_the_order_records_the_posted_carrier_and_is_still_priced',
        # INVERTED 2026-12-14 when `GAP-1423` landed. The `old` string is unique because
        # `ordersave()`'s twin carries its own method name in the third argument.
    ),
    Mutation(
        name='M12 the ownership guard in idForStore() always answers owned',
        path='app/Support/Shipping/OrderShippingMethod.php',
        old="""        if ($owned) {
            return $methodId;
        }""",
        new="""        if (true) {
            return $methodId;
        }""",
        test_file=CARRIER_TEST,
        filter='test_a_carrier_belonging_to_another_store_must_still_be_refused',
        # DECLARED `survives` ON THE FIRST RUN AND THE DECLARATION WAS WRONG; the roster reported
        # `WRONGLY-CAUGHT` and the argument was re-read rather than the flag flipped.
        #
        # What the argument got right: `place_order()` really cannot reach this guard with a real
        # id, because the value it hands over is constant-folded to 0 and refused one branch
        # earlier. What it missed is that the pin does not only drive the handler -- its PREMISE
        # asserts `idForStore($foreignMethodId, $store->id, ...)` is 0 directly, so the guard is
        # driven whatever the handler does. That is the better outcome: the ownership control is
        # live today and does not have to wait for the correction.
    ),
    Mutation(
        name='M13 the NO_CARRIER sentinel stops being 0',
        path='app/Support/Shipping/OrderShippingMethod.php',
        old='public const NO_CARRIER = 0;',
        new='public const NO_CARRIER = -1;',
        test_file=CARRIER_TEST,
        filter='test_a_carrier_belonging_to_another_store_must_still_be_refused',
        # Also declared `survives` and also wrong, for the same reason as M12: the premise drives
        # `idForStore()` directly and reads its answer, so the constant it returns is asserted even
        # though the handler's own refusal path never reaches it.
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
