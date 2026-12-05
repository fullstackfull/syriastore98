#!/usr/bin/env python3
"""
THE AUDIT READERS THE MERGE INTRODUCED, AND THE SEVEN WAYS THEIR CONTROLS COULD GO SOFT.

`AuditAttributionTest::test_no_audit_reader_exists_without_an_authorization_gate` is a ratchet on
the owner's instruction *"ensure any future audit reader enforces proper authorization"*. It was
GREEN in every branch and RED on the integrated tree: three audit reads arrived from two different
lanes -- `RefundRecordCorrection::corrections()` (`J334`) and two inside `ReferralRewards` (`J37`).
Neither lane could have seen it, which is the whole case for the integration gate.

WHAT THE FIX WAS, and it is two different things because the three sites are two different shapes:

  * `ReferralRewards`'s two reads are inside `private static` methods called only from model
    OBSERVERS -- no principal, no gate, and none belongs there. They were narrowed by `store_id`
    and declared in `INTERNAL_READS_BEHIND_A_PRIVATE_METHOD`, a new exemption whose companion test
    requires the methods to really be private, to really hold a read, to really narrow by store,
    and -- the assertion that makes a per-file skip safe -- requires the file's TOTAL read count to
    equal the count inside the declared methods.
  * `corrections()` is a reader with NO caller in `app/`, so it could not borrow a door's gate:
    `READERS_GATED_BY_A_CALLER` asserts `assertGreaterThan(0, $callersSeen)` precisely so a dead
    reader cannot be waved through. It gates itself, operator-first, and narrows by `store_id`.

Run from the repository root:  python3 tests/Support/bin/mutate-audit-reader-store-scope.py
Static half only:              python3 tests/Support/bin/mutate-audit-reader-store-scope.py --check

TWO OF THE SEVEN AROSE FROM AN INDEPENDENT REVIEW OF THIS FIX, and both are legs that were
*asserted* rather than *measured* before it:

  * 6 is the store predicate on the SECOND `ReferralRewards` read. The roster covered `reverse()`'s
    read and the privacy of `referrerWhoWasPaid()`, and simply assumed the per-chain assertion
    would also catch this one. It is the same assertion that let the first version of mutation 1
    survive when it was body-wide, so assuming it twice was not free.
  * 7 widens `reverse()`'s return type. The exemption's real basis is that NO AUDIT CONTENT LEAVES
    THE CLASS -- `private` is a property of the method, not of the code path, since `reverseFor()`
    and `reverseForOrderId()` are public. The entry now declares each method's return type and the
    test measures it, and this mutation is what proves that leg bites rather than decorates.

IT CALLS `main()`, NOT `run()`, AND THAT IS DELIBERATE. Two existing rosters end with
`sys.exit(run(MUTATIONS))`, so they never consult `argv` and `--check` is accepted and SILENTLY
IGNORED -- a full mutation run executes instead, which is worse than having no flag at all: the
caller believes nothing was written. Measured 2026-12-03, by passing `--check` to both and getting
a complete run.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

REFERRALS = 'app/Support/Referrals/ReferralRewards.php'
CORRECTION = 'app/Services/RefundRecordCorrection.php'
AUDIT_TEST = 'tests/Feature/Audit/AuditAttributionTest.php'
CORRECTION_TEST = 'tests/Feature/Commerce/RefundRecordCorrectionTest.php'

MUTATIONS = [
    Mutation(
        name='1. the reversal idempotence read loses its store predicate',
        path=REFERRALS,
        old="""            ->where('action', self::REVERSED)
            ->where('store_id', $storeId)""",
        new="""            ->where('action', self::REVERSED)""",
        test_file=AUDIT_TEST,
        filter='test_every_internal_audit_read_is_private_and_store_scoped',
    ),
    Mutation(
        name='2. the referrer-recovery read is made reachable from outside the class',
        path=REFERRALS,
        old='    private static function referrerWhoWasPaid(',
        new='    public static function referrerWhoWasPaid(',
        test_file=AUDIT_TEST,
        filter='test_every_internal_audit_read_is_private_and_store_scoped',
    ),
    Mutation(
        name="3. the correction reader's gate is removed, which is the state the merge arrived in",
        path=CORRECTION,
        old="""        if (! UserPolicy::isOperator($actor) && ! $actor->isAbleTo('Manage Order Refund Request')) {
            throw new AuthorizationException(
                'Reading a refund correction trail requires the Manage Order Refund Request permission.'
            );
        }

        return AuditLog::query()""",
        new="""        return AuditLog::query()""",
        test_file=AUDIT_TEST,
        filter='test_no_audit_reader_exists_without_an_authorization_gate',
    ),
    Mutation(
        name='4. the correction reader loses its store predicate',
        path=CORRECTION,
        old="""            ->where('store_id', (int) $refund->getRawOriginal('store_id'))
""",
        new='',
        test_file=CORRECTION_TEST,
        filter='test_the_reader_excludes_a_correction_filed_under_another_store',
    ),
    Mutation(
        name='5. the gate is written isAbleTo-FIRST, which refuses the platform operator',
        path=CORRECTION,
        old="        if (! UserPolicy::isOperator($actor) && ! $actor->isAbleTo('Manage Order Refund Request')) {",
        new="        if (! $actor->isAbleTo('Manage Order Refund Request')) {",
        test_file=CORRECTION_TEST,
        filter='test_the_correction_reader_refuses_a_principal_without_the_permission',
    ),
    Mutation(
        name='6. the referrer-recovery read loses its store predicate',
        path=REFERRALS,
        old="""            ->where('action', self::GRANTED)
            ->where('store_id', $storeId)""",
        new="""            ->where('action', self::GRANTED)""",
        test_file=AUDIT_TEST,
        filter='test_every_internal_audit_read_is_private_and_store_scoped',
    ),
    Mutation(
        name="7. reverse() is widened to hand its caller the audit rows it read",
        path=REFERRALS,
        old='    private static function reverse($order, string $reason): float',
        new='    private static function reverse($order, string $reason): array',
        test_file=AUDIT_TEST,
        filter='test_every_internal_audit_read_is_private_and_store_scoped',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
