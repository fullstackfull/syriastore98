#!/usr/bin/env python3
"""
`P02-I4` / `P02-I5` — PROVE `MerchantChoiceInstructionResidualTest` CATCHES WHAT IT CLAIMS.

The file makes four claims, and each one has a way of being satisfied for the wrong reason:

  1. THE SAFE SET IS REALLY DESCRIBED. Removing the instruction's binding from an inline fieldset
     leaves the sentence on the screen and takes it out of the accessible description — the shape
     this requirement is about. (`storage_setting`, the group this slice closed.)

  2. THE COMPONENT LIMB IS NOT THE LOOSER ONE. An UNQUOTED `:hint` compiles to `'hint' => true`,
     so the component emits `aria-describedby`, the reference RESOLVES, and the description is the
     digit `1`. That exact state shipped on `product/edit.blade.php` and was green for a month, so
     the component limb must refuse it.

  3. THE RESIDUAL IS A SET IN BOTH DIRECTIONS. A group that gains an instruction must be moved out
     of the exception list rather than quietly carried in it — and `currency_space` is the one that
     must NOT be closed, so the mutation that "closes" it has to be caught.

  4. "NOTHING RENDERS THESE VIEWS" IS A CENSUS, SO IT MUST FAIL WHEN SOMETHING DOES. The two
     `order/` views are reclassified as dead; a `view('order.create')` anywhere must redden it. The
     mutation is applied to a real caller rather than a stub, because that is the change that would
     actually happen.

    python3 tests/Support/bin/mutate-p02i4-choice-instruction-residual.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

TEST = 'tests/Unit/Ui/MerchantChoiceInstructionResidualTest.php'

MUTATIONS = [
    # -------------------------------------------------------------------------------------------
    # 1 WAS A DIFFERENT MUTATION AND THE SLICE THAT WROTE IT WAS WRONG, WHICH IS WORTH KEEPING.
    #
    # It began as "unbind the storage-driver instruction from its fieldset", because this slice had
    # GIVEN `setting/storage_setting` an instruction -- and
    # `SettingsChoiceGroupGuidanceTest::test_the_two_groups_whose_behaviour_is_broken_carry_no_
    # instruction` went red, by name. That test is an earlier analysis talking: `Utility::
    # upload_file()` reads the driver from `Setting::where('created_by', 1)`, the OPERATOR's rows
    # with no store predicate, so a merchant's choice is never read and the sentence was a false
    # statement. The instruction was reverted and the group moved into the residual with that
    # reason. CLAUDE.md's rule held exactly as written: the red test was the ruling, and the fix
    # was the error.
    #
    # So the mutation that matters here is the INVERSE -- "close" the group and be caught.
    # -------------------------------------------------------------------------------------------
    Mutation(
        name='1. storage_setting is "closed" with an instruction for a control that does nothing',
        path='resources/views/setting/storage_setting.blade.php',
        old='        <fieldset class="ss-field">\n            <legend class="ss-label">{{ __(\'Storage Driver\') }}</legend>',
        new='        <fieldset class="ss-field" aria-describedby="storage_setting-group-help">\n            <legend class="ss-label">{{ __(\'Storage Driver\') }}</legend>',
        test_file=TEST,
        filter='test_the_residual_is_exactly_the_groups_named_with_their_reasons',
    ),
    Mutation(
        name='2. the store-address hint is unquoted, so the component describes the digit 1',
        path='resources/views/AppSetting/index.blade.php',
        old=':hint="__(\'How customers reach this store. Store Link needs nothing from you; a custom domain or a sub domain needs its DNS pointed at the server first.\')"',
        new=':hint= + HINT +',
        test_file=TEST,
        filter='test_every_described_group_names_and_describes_itself',
    ),
    Mutation(
        name='3. currency_space is "closed" with an instruction it must not have',
        path='resources/views/setting/currency_setting.blade.php',
        old='''                <fieldset class="ss-field">
                    <legend class="ss-label">{{ __('Currency Symbol Space') }}</legend>''',
        new='''                <fieldset class="ss-field" aria-describedby="currency_space-group-help">
                    <legend class="ss-label">{{ __('Currency Symbol Space') }}</legend>''',
        test_file=TEST,
        filter='test_the_residual_is_exactly_the_groups_named_with_their_reasons',
    ),
    Mutation(
        name='4. a real caller renders one of the two dead views',
        path='app/Http/Controllers/OrderController.php',
        old="        return view('order.grid', compact('orders'));",
        new="        return view('order.create', compact('orders'));",
        test_file=TEST,
        filter='test_the_two_order_views_are_still_rendered_by_nothing',
    ),
    Mutation(
        name='5. a dead view stops being the coupon form, so "stale copy" would be stale',
        path='resources/views/order/create.blade.php',
        old="{{ Form::open(['route' => 'coupon.store', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}",
        new="{{ Form::open(['route' => 'order.store', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}",
        test_file=TEST,
        filter='test_the_two_dead_views_are_stale_copies_of_the_coupon_form',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
