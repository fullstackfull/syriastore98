#!/usr/bin/env python3
"""
`GAP-1112` / `GAP-1009` — DOES ANYTHING NOTICE IF THE REFUND SETTING GOES BACK TO BEING PER-USER?
=================================================================================================

The fix is four lines in one `foreach`: the row `OrderRefundController::updateStatus()` resolves
stopped being `(store_id, user_id, name)` and became the row every reader of
`order_refund_settings` answers with — `(store_id, name)` at the HIGHEST id — and a principal for
whom no store resolves is refused instead of writing a row with a null `store_id`.

Four lines with a page of prose around them is the shape this project's own skill names as the one a
vacuous test passes, so every piece is taken back out, one at a time, and the case that is supposed
to say so is run.

 K1   the key goes back to `(store_id, user_id, name)` — the pre-fix state. Three cases must see it:
      the row count, the stuck inspection switch, and the first-saver-cannot-change-it case.

 K2   THE PLAUSIBLE WRONG FIX, and the reason this roster exists at all. The key becomes
      `(store_id, name)` at the LOWEST id — `first()` without the ordering, which is what
      "key the writer on the same pair as the reader" reads as if the duplicates are forgotten.
      **It survived every case this slice first wrote**, because with that key in place no save ever
      creates a second row, so the lowest and the highest id are the same row and the two readings
      cannot disagree. They disagree on exactly one population — a store that ALREADY holds rows the
      old writer left — which is the population `GAP-1112`'s own note says blocks the naive fix. The
      case was added because this arm survived, and only that case kills it.

 K3   the `name` predicate is dropped, so one row serves every setting name.

 S1   the empty-store refusal is removed — the state in which one merchant's switches are shown on
      every principal's Settings screen for whom no store resolves.

 S2   the store predicate is dropped from the lookup, so a save lands on whichever store holds the
      highest-id row for that name.

 S3   the created row is written with a null `store_id`.

 U1   `user_id` is left as the previous saver, so `UserDeletionSafety` guards a user who no longer
      decides the setting.

 EQ1  a DECLARED SURVIVOR: `orderByDesc('id')->first()` written as `orderBy('id')->get()->last()`,
      which is the readers' own spelling and the same row. It must survive, or the cases are pinned
      to a spelling rather than to the row.

Run it from the repository root: `python3 tests/Support/bin/mutate-gap1112-gap1009-per-store-refund-setting.py`
(`--check` for the static half, which is what `RefundSettingRosterIsLiveTest` calls in the suite.)

It is a script and not a test for the reason every mutation harness here is: it rewrites tracked
source files, and a test that did that would be a test that can leave the tree dirty.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CONTROLLER = 'app/Http/Controllers/OrderRefundController.php'
CASES = 'tests/Feature/Commerce/RefundSettingIsPerStoreTest.php'

# ── the anchors, each verified to occur exactly once by the harness before it writes ─────────────

LOOKUP = """                $order_refunds = OrderRefundSetting::where('store_id', $storeId)
                    ->where('name', $key)
                    ->orderByDesc('id')
                    ->first();"""

STORE_GUARD = """            if (empty($storeId)) {
                /* See the method docblock: a row with a null `store_id` is read by no gate and by
                   every store whose own resolution is null. Refused, not defaulted. */
                return redirect()->back()->with('error', __('Permission denied.'));
            }
"""

SAVER = """                    $order_refunds->user_id = $usr->id;"""

CREATED_ROW = """                    $status = OrderRefundSetting::create([
                        'name' => $key,
                        'user_id' => $usr->id,
                        'is_active' => $value,
                        'store_id' => $storeId,
                    ]);"""

# ── the replacements ─────────────────────────────────────────────────────────────────────────────

PER_USER_KEY = """                $order_refunds = OrderRefundSetting::where('store_id', $storeId)
                    ->where('user_id', $usr->id)
                    ->where('name', $key)
                    ->first();"""

LOWEST_ID_KEY = """                $order_refunds = OrderRefundSetting::where('store_id', $storeId)
                    ->where('name', $key)
                    ->orderBy('id')
                    ->first();"""

NO_NAME_KEY = """                $order_refunds = OrderRefundSetting::where('store_id', $storeId)
                    ->orderByDesc('id')
                    ->first();"""

NO_STORE_KEY = """                $order_refunds = OrderRefundSetting::where('name', $key)
                    ->orderByDesc('id')
                    ->first();"""

READERS_SPELLING = """                $order_refunds = OrderRefundSetting::where('store_id', $storeId)
                    ->where('name', $key)
                    ->orderBy('id')
                    ->get()
                    ->last();"""

MUTATIONS = [
    # ── THE KEY ──────────────────────────────────────────────────────────────────────────────────
    Mutation(
        'K1-a  the key goes back to (store_id, user_id, name) -- the row count',
        CONTROLLER, LOOKUP, PER_USER_KEY,
        CASES, 'test_two_staff_of_one_store_do_not_make_two_rows_for_one_setting_name',
    ),
    Mutation(
        'K1-b  the key goes back to (store_id, user_id, name) -- the stuck inspection switch',
        CONTROLLER, LOOKUP, PER_USER_KEY,
        CASES, 'test_the_owner_can_switch_the_inspection_policy_back_off_after_staff_have_saved_the_tab',
    ),
    Mutation(
        'K1-c  the key goes back to (store_id, user_id, name) -- the first saver owns it for good',
        CONTROLLER, LOOKUP, PER_USER_KEY,
        CASES, 'test_the_last_save_of_the_store_is_the_one_every_reader_answers_with',
    ),
    Mutation(
        'K1-d  the key goes back to (store_id, user_id, name) -- the J371 confirmation marker',
        CONTROLLER, LOOKUP, PER_USER_KEY,
        CASES, 'test_the_shipping_policy_confirmation_follows_the_last_save_of_the_store',
    ),
    Mutation(
        'K2  THE PLAUSIBLE WRONG FIX: keyed on (store_id, name) at the LOWEST id',
        CONTROLLER, LOOKUP, LOWEST_ID_KEY,
        CASES, 'test_a_merchants_save_reaches_the_gate_on_a_store_that_already_holds_duplicate_rows',
    ),
    Mutation(
        'K3  the `name` predicate is dropped, so one row serves every setting name',
        CONTROLLER, LOOKUP, NO_NAME_KEY,
        CASES, 'test_two_staff_of_one_store_do_not_make_two_rows_for_one_setting_name',
    ),

    # ── THE STORE ────────────────────────────────────────────────────────────────────────────────
    Mutation(
        'S1  the empty-store refusal is removed',
        CONTROLLER, STORE_GUARD, '',
        CASES, 'test_a_principal_with_no_resolvable_store_cannot_write_a_store_less_policy_row',
    ),
    Mutation(
        'S2  the store predicate is dropped from the lookup',
        CONTROLLER, LOOKUP, NO_STORE_KEY,
        CASES, 'test_a_save_by_one_store_does_not_move_another_stores_policy',
    ),
    Mutation(
        'S3  the created row is written with a null store_id',
        CONTROLLER, CREATED_ROW, """                    $status = OrderRefundSetting::create([
                        'name' => $key,
                        'user_id' => $usr->id,
                        'is_active' => $value,
                        'store_id' => null,
                    ]);""",
        CASES, 'test_a_save_by_one_store_does_not_move_another_stores_policy',
    ),

    # ── THE SAVER ────────────────────────────────────────────────────────────────────────────────
    Mutation(
        'U1  `user_id` is left as the previous saver',
        CONTROLLER, SAVER, '',
        CASES, 'test_a_merchants_save_reaches_the_gate_on_a_store_that_already_holds_duplicate_rows',
    ),

    # ── THE DECLARED SURVIVOR ────────────────────────────────────────────────────────────────────
    Mutation(
        'EQ1  the readers\' own spelling of the same row -- MUST SURVIVE',
        CONTROLLER, LOOKUP, READERS_SPELLING,
        CASES, 'test_the_last_save_of_the_store_is_the_one_every_reader_answers_with',
        expected='survives',
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(main(MUTATIONS))
