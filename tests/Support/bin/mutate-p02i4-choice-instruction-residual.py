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

  5. THE PREMISE OF A DELETION HAS TO BE CHECKED LIKE ANY OTHER CLAIM. The two views were DELETED
     on 2026-12-06 (`GAP-523`) on the ground that the coupon form they were stale copies of is the
     real screen and already carries the fixes they lacked. "The original is fine" is a claim about
     a file that still exists, so mutation 5 breaks it and mutation 6 reintroduces the exact
     accessibility defect the copies carried.

ONE CLAIM OF THAT FILE IS NOT MUTATED HERE, AND SAYING SO IS THE POINT. `assertFileDoesNotExist`
on the two deleted views cannot be expressed as a `Mutation`: this harness replaces text inside an
existing file and has nowhere to put "create `resources/views/order/create.blade.php`". It was
proved BY HAND instead, on 2026-12-06: restoring one file with `git show <sha>^:<path>` and
running the test gives

    resources/views/order/create.blade.php is back. It was DELETED on 2026-12-06 (GAP-523) ...

and the file was removed again afterwards. An unexpressible mutation that is quietly dropped is how
a roster comes to look complete; one that is named and measured by hand is a gap a reader can see.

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
    # BOTH 1 AND 3 WERE DEAD ANCHORS ON 2026-12-06, AND THE WAY THEY DIED IS WORTH THE NOTE.
    # Each used to "close" a group that was deliberately silent, and be caught by the residual set.
    # `J182` then closed `storage_setting` for real (the control moved to the operator's panel,
    # where the sentence is true) and `GAP-528` closed `currency_space` by fixing the two money
    # formatters -- so both groups now carry the very `aria-describedby` these mutations used to
    # ADD, the anchors matched nothing, and `--check` reported two survivors on a green test. The
    # mutations are INVERTED to match: unbind a group that is now in the safe set. Neither change
    # is lane K's work; they are two exception entries that left correctly and took their
    # mutations' premises with them, which is exactly the decay `--check` exists to surface.
    Mutation(
        name='1. the storage-driver instruction is unbound from its fieldset',
        path='resources/views/setting/storage_setting.blade.php',
        old='        <fieldset class="ss-field" aria-describedby="storage_setting-group-help">',
        new='        <fieldset class="ss-field">',
        test_file=TEST,
        filter='test_every_described_group_names_and_describes_itself',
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
        name='3. the currency-space instruction is unbound from its fieldset',
        path='resources/views/setting/currency_setting.blade.php',
        old='''                <fieldset class="ss-field" aria-describedby="currency_space-group-help">
                    <legend class="ss-label">{{ __('Currency Symbol Space') }}</legend>''',
        new='''                <fieldset class="ss-field">
                    <legend class="ss-label">{{ __('Currency Symbol Space') }}</legend>''',
        test_file=TEST,
        filter='test_every_described_group_names_and_describes_itself',
    ),
    Mutation(
        name='4. a real caller renders one of the two dead views',
        path='app/Http/Controllers/OrderController.php',
        old="        return view('order.grid', compact('orders'));",
        new="        return view('order.create', compact('orders'));",
        test_file=TEST,
        filter='test_the_two_order_views_are_still_rendered_by_nothing',
    ),
    # -------------------------------------------------------------------------------------------
    # 5 WAS RETARGETED ON 2026-12-06, AND THE RETARGETING IS THE DELETION'S OWN EVIDENCE.
    #
    # It used to mutate `resources/views/order/create.blade.php` -- one of the two dead views --
    # so that it stopped posting to a coupon route, proving the "stale copy" half of the old
    # `test_the_two_dead_views_are_stale_copies_of_the_coupon_form`. That file is now deleted, so
    # the anchor is dead and `--check` says so rather than the mutation silently passing.
    #
    # The case it proved was CONVERTED rather than deleted (the deletion rests on the coupon form
    # being the real screen), so the mutation moves with it: break the premise on the file that
    # still exists.
    # -------------------------------------------------------------------------------------------
    Mutation(
        name='5. the coupon form stops posting to a coupon route, so "the original" is not it',
        path='resources/views/coupon/create.blade.php',
        old="{{ Form::open(['route' => 'coupon.store', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}",
        new="{{ Form::open(['route' => 'order.store', 'method' => 'post', 'enctype' => 'multipart/form-data']) }}",
        test_file=TEST,
        filter='test_the_coupon_form_those_two_copied_is_the_live_screen',
    ),
    # The defect the two deleted copies carried, put back on the file that is still rendered. If
    # this survives, "deleting them cost nothing" is unsupported -- the original would have the
    # same empty label, and the two copies were not stale after all.
    Mutation(
        name='6. the coupon form regains the empty form-check label the copies carried',
        path='resources/views/coupon/edit.blade.php',
        old='<label class="form-check-label" for="customCheckdef1">{{ __(\'Status\') }}</label>',
        new='<label class="form-check-label"></label>',
        test_file=TEST,
        filter='test_the_coupon_form_those_two_copied_is_the_live_screen',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
