#!/usr/bin/env python3
"""
`J334` — DOES ANYTHING NOTICE IF THE REFUND-RECORD PROTECTION IS TAKEN BACK OUT?
=================================================================================================

The owner's ruling of 2026-12-03 has two halves, and each half is one or two lines of code with a
great deal of prose around it. That is exactly the shape a vacuous test passes: the prohibition is a
single entry in a constant, and the correction mechanism's whole claim is a NEGATIVE one — that it
changes nothing on the record and hides it from nobody. A test of a negative is satisfied by a door
that does nothing at all.

So each piece is taken back out, one at a time, and the test that is supposed to say so is run.

 P1   the prohibition's constant entry is removed (the pre-ruling state). The merchant, staff and
      operator cases, the refusal's reason, the HTTP case and the duplicate-payment case must all
      go red.

 P2   the prohibition is demoted to a PERMISSION, which is option B of the owner's question and
      the one they did NOT take. It must still be caught, because the party the record is evidence
      against holds that permission.

 P3   the financial check is moved BELOW the operator bypass — the ordering the sibling
      `plan-order` entry was already corrected for once. Only the operator case may notice, which
      is why that case exists separately from the merchant one.

 C1   the correction door's gate is removed entirely.

 C2   the gate is demoted to `isAbleTo()` alone, which in this codebase REFUSES the platform
      operator. This is the lockout direction, and only the operator case can see it.

 C3   the tenant predicate is replaced by an unscoped read.

 C4   the stated-reason requirement is dropped.

 C5   the correction DELETES the record as well as recording the event — i.e. the mechanism becomes
      the thing it replaces, which is the single most important mutation here.

 C6   the correction touches the record's `updated_at`, which would make a settled refund look
      re-settled. Nothing moves and no row disappears, so only the byte-for-byte preservation case
      can see it.

 C7   `OrderRefund` gains `SoftDeletes` — the forbidden implementation, named in the ruling. The
      structural case must catch it even with no `deleted_at` column, because the trait is the
      invitation and the column is the second half.

 C8   the preserved snapshot loses the settled amount, so the event no longer says what the record
      said at the time.

Run it from the repository root: `python3 -I tests/Support/bin/mutate-j334-refund-record-protection.py`

It is a script and not a test for the reason every mutation harness here is: it rewrites tracked
source files, and a test that did that would be a test that can leave the tree dirty.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

GUARD = 'app/Http/Middleware/BulkDeleteTenantGuard.php'
CONTROLLER = 'app/Http/Controllers/OrderRefundController.php'
SERVICE = 'app/Services/RefundRecordCorrection.php'
MODEL = 'app/Models/OrderRefund.php'

PROHIBITION = 'tests/Feature/Security/RefundRecordDeletionProhibitionTest.php'
CORRECTION = 'tests/Feature/Commerce/RefundRecordCorrectionTest.php'

# ── the anchors, each verified to occur exactly once by the harness before it writes ─────────────

CONSTANT = """    public const FINANCIAL_RECORDS = [
        'plan-order',
        'order-refunds',
    ];"""

FINANCIAL_CHECK = """        if (is_string($ssFinancialType) && in_array($ssFinancialType, self::FINANCIAL_RECORDS, true)) {"""

CORRECTION_GATE = """        if (! $actor instanceof \\App\\Models\\User || ! $this->canManageRefunds($actor)) {
            return $this->refundDenied('Permission denied.', 403);
        }"""

TENANT_LOOKUP = """        $refund = $this->findRefundInCurrentStore($id);"""

REASON_GATE = """        if ($reason === null) {
            return $this->refundDenied('A correction must state its reason.', 422);
        }"""

RECORD_RETURN = """        return AuditLog::record(self::ACTION, $refund, $old, $new, $actor);"""

SNAPSHOT_AMOUNT = """            'refund_amount' => (float) $refund->getRawOriginal('refund_amount'),"""

MODEL_TRAIT = """    use HasFactory, Cachable, BelongsToStore;"""

MUTATIONS = [
    # ── THE PROHIBITION ───────────────────────────────────────────────────────────────────────────
    Mutation(
        'P1-a  the prohibition is removed (the pre-ruling state) -- the merchant',
        GUARD, CONSTANT,
        """    public const FINANCIAL_RECORDS = [
        'plan-order',
    ];""",
        PROHIBITION, 'test_a_merchant_cannot_delete_its_own_refund_record',
    ),
    Mutation(
        'P1-b  the prohibition is removed -- the platform operator',
        GUARD, CONSTANT,
        """    public const FINANCIAL_RECORDS = [
        'plan-order',
    ];""",
        PROHIBITION, 'test_the_platform_operator_cannot_delete_a_refund_record_either',
    ),
    Mutation(
        'P1-c  the prohibition is removed -- end to end over HTTP',
        GUARD, CONSTANT,
        """    public const FINANCIAL_RECORDS = [
        'plan-order',
    ];""",
        PROHIBITION,
        'test_over_http_the_refund_record_survives_while_the_same_session_deletes_a_testimonial',
    ),
    Mutation(
        'P1-d  the prohibition is removed -- the duplicate-payment property',
        GUARD, CONSTANT,
        """    public const FINANCIAL_RECORDS = [
        'plan-order',
    ];""",
        PROHIBITION,
        'test_the_duplicate_refund_check_still_refuses_a_second_request_after_a_refused_deletion',
    ),
    Mutation(
        'P2  the prohibition becomes a PERMISSION instead (the owner question\'s option B)',
        GUARD, CONSTANT,
        """    public const FINANCIAL_RECORDS = [
        'plan-order',
    ];

    public const ORDER_REFUNDS_PERMISSION_INSTEAD = 'Manage Order Refund Request';""",
        PROHIBITION,
        'test_a_staff_member_holding_the_refund_permission_cannot_delete_a_refund_record',
    ),
    Mutation(
        'P3  the financial check moves BELOW the operator bypass (the corrected ordering, undone)',
        GUARD, FINANCIAL_CHECK,
        """        if (is_string($ssFinancialType) && in_array($ssFinancialType, self::FINANCIAL_RECORDS, true)
            && ! $this->isOperator($user)) {""",
        PROHIBITION, 'test_the_platform_operator_cannot_delete_a_refund_record_either',
    ),

    # ── THE CORRECTION DOOR ───────────────────────────────────────────────────────────────────────
    Mutation(
        'C1  the correction door loses its gate entirely',
        CONTROLLER, CORRECTION_GATE,
        """        if (! $actor instanceof \\App\\Models\\User) {
            return $this->refundDenied('Permission denied.', 403);
        }""",
        CORRECTION, 'test_a_staff_member_without_the_refund_permission_cannot_record_a_correction',
    ),
    Mutation(
        'C2  the gate is demoted to isAbleTo() alone, which REFUSES the platform operator',
        CONTROLLER, CORRECTION_GATE,
        """        if (! $actor instanceof \\App\\Models\\User || ! $actor->isAbleTo('Manage Order Refund Request')) {
            return $this->refundDenied('Permission denied.', 403);
        }""",
        CORRECTION, 'test_the_platform_operator_can_record_a_correction',
    ),
    Mutation(
        'C3  the tenant predicate becomes an unscoped read',
        CONTROLLER, TENANT_LOOKUP,
        """        $refund = \\App\\Models\\OrderRefund::withoutGlobalScopes()->find((int) $id);""",
        CORRECTION, 'test_a_correction_cannot_reach_another_tenants_refund_record',
    ),
    Mutation(
        'C4  an unexplained correction is accepted',
        CONTROLLER, REASON_GATE,
        """        if ($reason === null) {
            $reason = 'corrected';
        }""",
        CORRECTION, 'test_a_correction_requires_a_stated_reason',
    ),

    # ── THE CORRECTION BECOMES A DELETION, WHICH IS THE WHOLE POINT ───────────────────────────────
    Mutation(
        'C5-a  the correction DELETES the record as well -- the preservation case',
        SERVICE, RECORD_RETURN,
        """        $event = AuditLog::record(self::ACTION, $refund, $old, $new, $actor);
        \\Illuminate\\Support\\Facades\\DB::table('order_refunds')->where('id', (int) $refund->id)->delete();

        return $event;""",
        CORRECTION, 'test_the_correction_writes_only_a_compensating_event',
    ),
    Mutation(
        'C5-b  the correction DELETES the record as well -- the duplicate-payment case',
        SERVICE, RECORD_RETURN,
        """        $event = AuditLog::record(self::ACTION, $refund, $old, $new, $actor);
        \\Illuminate\\Support\\Facades\\DB::table('order_refunds')->where('id', (int) $refund->id)->delete();

        return $event;""",
        CORRECTION, 'test_a_correction_does_not_remove_the_record_from_the_duplicate_refund_check',
    ),
    Mutation(
        'C6  the correction touches the record, so a settled refund looks re-settled',
        SERVICE, RECORD_RETURN,
        """        $refund->touch();

        return AuditLog::record(self::ACTION, $refund, $old, $new, $actor);""",
        CORRECTION, 'test_a_correction_leaves_the_record_and_its_settlement_history_untouched',
    ),
    Mutation(
        'C7  OrderRefund gains SoftDeletes -- the implementation the ruling forbids by name',
        MODEL, MODEL_TRAIT,
        """    use HasFactory, Cachable, BelongsToStore, \\Illuminate\\Database\\Eloquent\\SoftDeletes;""",
        CORRECTION, 'test_the_refund_record_has_no_soft_delete_or_archive_mechanism',
    ),
    Mutation(
        'C8  the preserved snapshot loses the settled amount',
        SERVICE, SNAPSHOT_AMOUNT,
        '',
        CORRECTION, 'test_the_compensating_event_states_the_reason_and_preserves_the_figures',
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
