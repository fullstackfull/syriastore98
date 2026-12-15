#!/usr/bin/env python3
"""
`P4-F093` — MUTATIONS FOR THE MERCHANT REFUND-REQUEST NOTIFICATION.

TEN one-change mutations, 10 CAUGHT, each applied alone, run, and reverted byte-for-byte by
`tests/Support/bin/mutate.py`.

THE DEFECT. A shopper's refund request wrote an `order_refunds` row with
`refund_status = 'Processing'` and produced NO merchant signal: no `store_notifications` row, no
bell entry, no push, no badge. The merchant found out by opening the refund list on their own
initiative, while `StoreNotificationService::orderCreated()` notifies on the comparable
shopper-initiated event in the same service.

WHAT EACH GROUP ATTACKS.

  THE REVERT (1). (R1) removes the call. That is the measured pre-fix state: the refund row lands
         and the feed stays empty.

  THE POSITION (2-3), which is where the correctness of this change actually lives. (M2) moves the
         call ABOVE the `null` guard, so a concurrent-update refusal — nothing written —
         nevertheless announces a request. (M3) moves it INSIDE the attachment loop, which saves
         the refund once per uploaded file, so the merchant gets one bell entry per image.

  THE TENANT (4-5). (M4) takes the `store_id` from the caller's route store instead of the refund
         row, which is the shape CLAUDE.md records as having produced four defects: a predicate
         built from caller input is not a tenant check. (M5) addresses the notification to the
         shopper's own id rather than the store owner's, so the merchant's feed holds a row nobody
         can read.

  THE MONEY BOUNDARY (6-7), and this is the one that matters most for review. (M6) adds the
         requested subtotal to the payload and (M7) adds the order's `final_price`. Both are what
         "matching `orderCreated()`'s pattern" would produce, and both are refused: what a refund
         request is worth is the OPEN OWNER DECISION `GAP-398` / `J49`, answerable only by
         `RefundIntegrityService` on the path the independent reviews read. A figure in a bell
         notification is a second, un-reviewed answer that a merchant reads as what they owe.

  THE ADDRESSING (8-10). (M8) changes the type, which the web bell and the API feed both drop
         silently when it names no permission — a notification written on every request and seen by
         nobody, i.e. the same outcome as the gap with more code. (M9) gates it on `Manage Order`,
         routing a claim against the merchant's money to staff who cannot open the refund list.
         (M10) points `reference_id` at the ORDER instead of the refund, so the merchant cannot
         open the request that was actually made.

Run it from the repository root: `python3 -I tests/Support/bin/mutate-p4f093-refund-notification.py`.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/AccountProfileController.php'
SERVICE = 'app/Services/StoreNotificationService.php'
PERMISSIONS = 'app/Http/Controllers/MerchantNotificationController.php'

TEST = 'tests/Feature/Commerce/RefundRequestNotifiesMerchantTest.php'

NOTIFIES = 'test_a_shopper_refund_request_notifies_the_merchant'
ONCE = 'test_a_refund_request_with_attachments_still_notifies_once'
TENANT = 'test_another_stores_merchant_is_not_notified'
GATED = 'test_the_notification_type_is_gated_on_the_refund_permission'
NO_MONEY = 'test_the_notification_carries_no_money_figure'

CALL = ('        app(\\App\\Services\\StoreNotificationService::class)'
        '->refundRequested($order_refund, $order);')

NULL_GUARD = """        if ($order_refund === null) {
            return redirect()->back()->with('error', __('This order was just updated. Please review it and try again.'));
        }"""

ATTACHMENT_SAVE = """                $order_refund->attachments    =  json_encode($data);
                $order_refund->save();"""

STORE_FROM_REFUND = "                'store_id' => $refund->store_id,\n                'user_id' => $this->getStoreOwnerId((int) $refund->store_id),"

MUTATIONS = [
    # ---- THE REVERT ---------------------------------------------------------------------------
    Mutation(
        'R1  the notification call is removed (the measured pre-fix state)',
        CONTROLLER, CALL, '',
        TEST, NOTIFIES,
    ),

    # ---- THE POSITION -------------------------------------------------------------------------
    Mutation(
        'M2  the call moves ABOVE the null guard, announcing a request that was never written',
        CONTROLLER, NULL_GUARD + '\n', CALL + '\n' + NULL_GUARD + '\n',
        TEST, NOTIFIES,
    ),
    Mutation(
        'M3  the call moves INSIDE the attachment loop: one bell entry per uploaded file',
        CONTROLLER, ATTACHMENT_SAVE, ATTACHMENT_SAVE + '\n' + CALL,
        TEST, ONCE,
    ),

    # ---- THE TENANT ---------------------------------------------------------------------------
    Mutation(
        "M4  the store_id comes from the caller's route store instead of the refund row",
        CONTROLLER, CALL,
        ('        $order_refund->store_id = (int) ($order_refund->store_id ?: 0);\n'
         '        app(\\App\\Services\\StoreNotificationService::class)'
         '->refundRequested(tap(clone $order_refund, static function ($r) use ($request) {\n'
         '            $r->store_id = (int) $request->input(\'store_id\', $r->store_id);\n'
         '        }), $order);'),
        TEST, TENANT,
    ),
    Mutation(
        'M5  the notification is addressed to the shopper rather than the store owner',
        SERVICE, STORE_FROM_REFUND,
        "                'store_id' => $refund->store_id,\n                'user_id' => $order->customer_id,",
        TEST, NOTIFIES,
    ),

    # ---- THE MONEY BOUNDARY -------------------------------------------------------------------
    Mutation(
        'M6  the requested subtotal is added to the payload (GAP-398 / J49 is the owner\'s)',
        SERVICE, "                    'refund_id' => $refund->id,",
        "                    'refund_id' => $refund->id,\n                    'product_refund_price' => $refund->product_refund_price,",
        TEST, NO_MONEY,
    ),
    Mutation(
        "M7  the order's final_price is added, which is what copying orderCreated() produces",
        SERVICE, "                    'refund_id' => $refund->id,",
        "                    'refund_id' => $refund->id,\n                    'final_price' => $order->final_price,",
        TEST, NO_MONEY,
    ),

    # ---- THE ADDRESSING -----------------------------------------------------------------------
    Mutation(
        'M8  the type is renamed, so both the bell and the API feed drop it silently',
        SERVICE, "                'type' => 'refund_requested',",
        "                'type' => 'refund_asked',",
        TEST, NOTIFIES,
    ),
    Mutation(
        "M9  it is gated on `Manage Order`, routing a money claim past the refund permission",
        PERMISSIONS, "        'refund_requested' => 'Manage Order Refund Request',",
        "        'refund_requested' => 'Manage Order',",
        TEST, GATED,
    ),
    Mutation(
        'M10 reference_id points at the ORDER, so the merchant cannot open the request made',
        SERVICE, "                'reference_id' => $refund->id,",
        "                'reference_id' => $order->id,",
        TEST, NOTIFIES,
    ),
]

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
