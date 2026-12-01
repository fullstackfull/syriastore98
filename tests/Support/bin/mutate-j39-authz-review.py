#!/usr/bin/env python3
"""
THE MANDATORY AUTHORIZATION REVIEW OF `wk/money` — MUTATIONS FOR ITS THREE FINDINGS, ITS NIT AND
THE TWO CENSUS CORRECTIONS THAT FELL OUT OF THEM.

TWENTY-SEVEN one-change mutations, 26 CAUGHT and ONE DECLARED SURVIVOR, each applied alone, run, and
reverted byte-for-byte by `tests/Support/bin/mutate.py` (which also restores mtime and clears
compiled Blades, because three earlier runs in this repository lied for want of that).

THIS DOCSTRING SAID "NINETEEN ... 18 CAUGHT" ON ITS FIRST RUN, AGAINST A LIST OF TWENTY. That is
`F8` of the second independent financial review happening again in the file written to record its
lesson -- a figure is only safe if something checks it -- so the count is now asserted against this
script's own mutation LIST by
`RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_real_mutation_count`, the same
place the batch-five figure is held. It is recorded rather than quietly corrected because the
mistake is the argument for the ratchet.

THE DECLARED SURVIVOR IS AN ATTRIBUTION CONTROL AND IT MUST SURVIVE. `X3` removes `GAP-390`'s
mismatch guard. If the cross-store case reddened on that, the case would be measuring the mismatch
guard rather than tenancy -- which is exactly what the FIRST version of that case did, and the
mutation harness is how that was found rather than shipped. So a CAUGHT here would be the failure:
its SURVIVAL is the evidence that the cross-store case attributes its refusal to tenancy.

GROUPED BY THE FINDING THEY ATTACK.

  FIX 1  `show()` HAD NO PERMISSION CHECK (F1-a..c). (F1-a) is the revert: the guard is gone and
         the refund-entitlement breakdown is readable by a within-tenant principal refused every
         door that can act on it. (F1-b) weakens it to a bare login check, which is what a reader
         who thought the middleware was enough would write. (F1-c) leaves the guard in place and
         drops its `return`, so the refusal is computed and thrown away -- the shape no status-code
         assertion can see.

  FIX 2  THE RAW `===` ON `users.type` (F2-a..d), AND THE FAILURE DIRECTION IS REFUSAL. (F2-a) is
         the revert. (F2-b) lower-cases without trimming and (F2-c) trims without lower-casing:
         each passes ONE of the two spellings the policy accepts, which is why both are driven.
         (F2-d) drops the operator limb entirely, leaving `isAbleTo()` -- which alone refuses the
         platform operator, there being no super-admin bypass in this application.

  FIX 3  THE FALSE MONEY PREMISE (F3-a..d). (F3-a) restores it to `RefundPolicy`'s docblock, where
         an owner deferral rested on it. (F3-b) makes the wallet debit really read
         `orders.final_price`, i.e. makes the premise TRUE -- the one change that would turn the
         `shiping_deduct` toggle into a refund AMOUNT decision after all. (F3-c) changes the
         `order_paid` transaction the figure comes from and (F3-d) renames `amountToReverse()`, so
         the census cannot pass by covering nothing.

         ONE MUTATION WAS WITHDRAWN AS MEANINGLESS RATHER THAN RECORDED AS A SURVIVOR: an earlier
         `F3-b` hid `final_price` in a `/* */` comment, which `sourceWithoutComments()` strips by
         design. It tested the harness, not the code. That is written down because a survivor list
         is only honest if it says which entries were never valid mutations.

  THE NIT  THE FIXED `substr(..., 6000)` WINDOW (N1-N2). (N1) is the revert. (N2) is the PLAUSIBLE
         WRONG FIX -- widening the window to 12,000 -- which stops truncating `RefundStock()` and
         overruns `CancelRefundStatus()` further. Both directions are real on this controller:
         measured with comments stripped, `CancelRefundStatus` is 4,580 characters (overrun 1,420,
         into `restorationPlan()`), `RefundStock` 9,604 and `RefundAmonut` 9,325 (truncation 3,604
         and 3,325), and `show()` overruns by 1,102 into `updateStatus()`.

  THE EXTRA CASE  ANOTHER STORE'S REAL REFUND ROW (X1b, X2d, X3). (X1b) drops BOTH tenant controls
         -- the explicit `where('store_id', $storeId)` and `OrderRefund`'s `StoreScope`. Either one
         alone is caught by the other, which is why only the pair is driven and why that is stated
         rather than hidden: `null_tenant => 'open'` means the scope adds no predicate at all for a
         principal that resolves no tenant, so the explicit predicate is not redundant. (X2d) does
         the same at the call site inside `RefundAmonut()`. (X3) is the attribution control above.

  THE THIRD REVIEW'S CONDITIONS (K1-K3, P1-P4). (K1) is CONDITION 2's pre-fix state: without
         `charge_shape` on the settled payload a withheld tax and a zero-rated order are
         byte-identical in `audit_logs`. (K2) and (K3) are the two ways a key can be PRESENT and
         useless -- a constant, and a read of a source that does not exist -- which is why the case
         asserts the two shapes DISAGREE rather than merely that the key is populated.

         (P1) IS THE MOST IMPORTANT MUTATION IN THIS FILE. It applies the reviewer's own suggested
         gate for `GAP-398`(A), and the pin REDDENS -- which is the whole point of pinning an open
         owner decision: the behaviour cannot be changed by a quiet edit, and the test names the
         decision rather than a number to resync. (P2) drops the completion entirely, so the pin
         cannot pass by measuring nothing. (P3) applies one of `GAP-398`(B)'s candidate remedies and
         the other pin reddens for the same reason. (P4) gives the refund screen an editable amount
         input, which is what would make (A) reachable by an ordinary merchant instead of by a
         hand-crafted POST -- the premise that keeps the row non-blocking, asserted rather than
         assumed.

  THE CENSUSES  (C1-C4). (C1) and (C2) drop the `store_id` predicate from `J39`-b's ledger read and
         are caught INDEPENDENTLY by the service-layer census and the per-table census -- which is
         the evidence that those two ratchets detect an unscoped raw read rather than merely
         counting. (C3) reverts the wallet-caller detector to comments-only, restoring the false
         positive a method name in a `Log::warning` payload's `reason` produced. (C4) is the
         over-correction: stripping `T_STRING` as well loses a REAL call, so the fix cannot be
         "strip more until it goes green".

Run it from the repository root: `python3 -I tests/Support/bin/mutate-j39-authz-review.py`.
"""

from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/OrderRefundController.php'
POLICY = 'app/Services/RefundPolicy.php'
REVERSAL = 'app/Services/OrderEntitlementReversal.php'
INTEGRITY = 'app/Services/RefundIntegrityService.php'
VIEW = 'resources/views/order/refund_details.blade.php'

FIGURE = 'tests/Feature/Commerce/RefundSettlementCarriesTheTaxTest.php'
BELONGS = 'tests/Feature/Commerce/RefundBelongsToTheOrderTest.php'
SERVICE_CENSUS = 'tests/Feature/Tenancy/ServiceLayerRawQueryInventoryTest.php'
TABLE_CENSUS = 'tests/Feature/Tenancy/RawQueryTenancyInventoryTest.php'

PERMISSION = 'test_the_refund_screen_refuses_a_principal_without_the_refund_permission'
SPELLING = 'test_the_operator_is_not_locked_out_by_the_spelling_of_their_type'
PREMISE = 'test_premise_the_entitlement_reversal_amount_does_not_come_from_the_order_total'
WINDOW = 'test_premise_the_method_window_is_bounded_by_the_method'
CROSS_STORE = 'test_another_stores_real_refund_row_is_refused_at_the_settlement_door'
DETECTOR = 'test_the_caller_detector_reads_code_and_not_prose'

# `show()`'s guard, anchored together with the `try` that follows it so the anchor is unique --
# `index()` carries the same two lines.
SHOW_GUARD = """        if (! $this->canManageRefunds()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        try {
            $id = Crypt::decrypt($id);"""

OPERATOR_LIMB = 'if (\\App\\Policies\\UserPolicy::isOperator($user)) {'

LEDGER_READ = """            $rows = \\Illuminate\\Support\\Facades\\DB::table('store_order_financials')
                ->where('order_id', $orderId)
                ->where('store_id', $storeId)"""

LEDGER_READ_UNSCOPED = """            $rows = \\Illuminate\\Support\\Facades\\DB::table('store_order_financials')
                ->where('order_id', $orderId)"""

BRACE_WINDOW = """        $open = strpos($source, '{', $at);
        $this->assertNotFalse($open, "PREMISE: {$method}() has no opening brace, so it cannot be bounded.");

        $depth = 0;
        $length = strlen($source);

        for ($i = $open; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($source, $at, $i - $at + 1);
                }
            }
        }

        $this->fail("PREMISE: {$method}()'s braces do not balance, so no window over it is "
            . 'trustworthy. Read the file rather than widening a window.');"""

STRIPPED_TOKENS = ('in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, '
                   'T_ENCAPSED_AND_WHITESPACE], true)')

AUDIT_SHAPE = "            'charge_shape' => (string) ($entitlement['charge_shape'] ?? ''),"

COMPLETION_GATE = ('        if ($amount > 0 && $wholeOrder && $tax > 0 '
                   '&& $chargeShape === self::CHARGE_TAX_ON_TOP) {')

EVERY_LINE_EMPTY = """            if ($remaining === null || $remaining > 0) {
                $everyLineEmpty = false;
            }"""

HIDDEN_PRICE_INPUT = ('<input type="hidden" value="{{ $data[\'return_price\'] }}" '
                      'class="product_refund_price">')

REFUND_AMONUT_HEAD = """    public function RefundAmonut(Request $request, $id)
    {
        if (!$this->canManageRefunds()) {
            return $this->refundDenied('Permission denied.', 403);
        }

        $order = $this->findOrderInCurrentStore($id);
        $order_refund = $this->findRefundInCurrentStore($request->refundId);"""

MISMATCH_GUARD = """        if ((int) $order_refund->order_id !== (int) $order->id) {
            return $this->refundDenied('Refund request not found.', 404);
        }"""

MUTATIONS = [
    # ---- FIX 1 -------------------------------------------------------------------------------
    Mutation(
        'F1-a  show() loses its permission guard entirely (the pre-fix state)',
        CONTROLLER, SHOW_GUARD,
        """        try {
            $id = Crypt::decrypt($id);""",
        FIGURE, PERMISSION,
    ),
    Mutation(
        'F1-b  show()\'s guard is weakened to a bare login check',
        CONTROLLER, SHOW_GUARD,
        SHOW_GUARD.replace('! $this->canManageRefunds()', '! auth()->check()'),
        FIGURE, PERMISSION,
    ),
    Mutation(
        'F1-c  the guard fires and its refusal falls through (the `return` dropped)',
        CONTROLLER, SHOW_GUARD,
        SHOW_GUARD.replace(
            "return redirect()->back()->with('error', __('Permission denied.'));",
            "redirect()->back()->with('error', __('Permission denied.'));"),
        FIGURE, PERMISSION,
    ),

    # ---- FIX 2 -------------------------------------------------------------------------------
    Mutation(
        'F2-a  the raw === on users.type is back (the pre-fix state)',
        CONTROLLER, OPERATOR_LIMB,
        'if ($user->type === \\App\\Policies\\UserPolicy::PLATFORM_ADMIN) {',
        FIGURE, SPELLING,
    ),
    Mutation(
        'F2-b  lower-cased without trimming: passes CASE, fails PAD SPACE',
        CONTROLLER, OPERATOR_LIMB,
        'if (strtolower((string) $user->type) === \\App\\Policies\\UserPolicy::PLATFORM_ADMIN) {',
        FIGURE, SPELLING,
    ),
    Mutation(
        'F2-c  trimmed without lower-casing: passes PAD SPACE, fails CASE',
        CONTROLLER, OPERATOR_LIMB,
        'if (trim((string) $user->type) === \\App\\Policies\\UserPolicy::PLATFORM_ADMIN) {',
        FIGURE, SPELLING,
    ),
    Mutation(
        'F2-d  the operator limb is dropped, leaving isAbleTo() to refuse the operator',
        CONTROLLER,
        """        if (\\App\\Policies\\UserPolicy::isOperator($user)) {
            return true;
        }

        return $user->isAbleTo('Manage Order Refund Request');""",
        "        return $user->isAbleTo('Manage Order Refund Request');",
        FIGURE, SPELLING,
    ),

    # ---- FIX 3 -------------------------------------------------------------------------------
    Mutation(
        'F3-a  the false premise is restored to RefundPolicy\'s docblock',
        POLICY, 'amountToReverse()',
        '`final_price` is the figure `OrderEntitlementReversal::reverse()` then takes',
        FIGURE, PREMISE,
    ),
    Mutation(
        'F3-b  the wallet debit\'s fallback really reads orders.final_price',
        REVERSAL, '(float) $financial->paid_amount,', '(float) $financial->final_price,',
        FIGURE, PREMISE,
    ),
    Mutation(
        'F3-c  the primary figure stops being the order_paid wallet transaction',
        REVERSAL, "->where('type', 'order_paid')", "->where('type', 'order_settled')",
        FIGURE, PREMISE,
    ),
    Mutation(
        'F3-d  amountToReverse() is renamed, so the census would cover nothing',
        REVERSAL, 'private function amountToReverse(', 'private function amountToReverseFigure(',
        FIGURE, PREMISE,
    ),

    # ---- THE NIT -----------------------------------------------------------------------------
    Mutation(
        'N1  methodBody() goes back to the fixed 6000-character window',
        BELONGS, BRACE_WINDOW, '        return substr($source, $at, 6000);',
        BELONGS, WINDOW,
    ),
    Mutation(
        'N2  the window is WIDENED to 12000 instead of bounded (the plausible wrong fix)',
        BELONGS, BRACE_WINDOW, '        return substr($source, $at, 12000);',
        BELONGS, WINDOW,
    ),

    # ---- THE EXTRA CASE ----------------------------------------------------------------------
    Mutation(
        'X1b BOTH tenant controls go: the predicate and OrderRefund\'s StoreScope',
        CONTROLLER,
        """        return OrderRefund::where('id', $refundId)
            ->where('store_id', $storeId)
            ->first();""",
        """        return OrderRefund::withoutGlobalScopes()->where('id', $refundId)
            ->first();""",
        BELONGS, CROSS_STORE,
    ),
    Mutation(
        'X2d RefundAmonut() resolves the refund with no tenancy at all, at the call site',
        CONTROLLER, REFUND_AMONUT_HEAD,
        REFUND_AMONUT_HEAD.replace(
            '$this->findRefundInCurrentStore($request->refundId)',
            "\\App\\Models\\OrderRefund::withoutGlobalScopes()->where('id', $request->refundId)->first()"),
        BELONGS, CROSS_STORE,
    ),
    Mutation(
        'X3  GAP-390\'s mismatch guard is removed  [DECLARED SURVIVOR: attribution control]',
        CONTROLLER, MISMATCH_GUARD, '',
        BELONGS, CROSS_STORE,
    ),

    # ---- THE CENSUSES ------------------------------------------------------------------------
    Mutation(
        'C1  J39-b\'s ledger read loses its store_id predicate (service-layer census)',
        INTEGRITY, LEDGER_READ, LEDGER_READ_UNSCOPED,
        SERVICE_CENSUS, 'test_the_service_layer_raw_query_census_is_exactly_this',
    ),
    Mutation(
        'C2  the same, caught independently by the per-table census',
        INTEGRITY, LEDGER_READ, LEDGER_READ_UNSCOPED,
        TABLE_CENSUS, 'test_the_per_table_raw_query_exposure_is_exactly_this',
    ),
    Mutation(
        'C3  the wallet-caller detector reverts to comments-only (the false positive returns)',
        SERVICE_CENSUS, STRIPPED_TOKENS, 'in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)',
        SERVICE_CENSUS, DETECTOR,
    ),
    Mutation(
        'C4  T_STRING is stripped as well, so a REAL call is lost (the over-correction)',
        SERVICE_CENSUS, STRIPPED_TOKENS,
        STRIPPED_TOKENS.replace('T_ENCAPSED_AND_WHITESPACE]', 'T_ENCAPSED_AND_WHITESPACE, T_STRING]'),
        SERVICE_CENSUS, DETECTOR,
    ),

    # ---- CONDITION 2 OF THE THIRD REVIEW: the settled row says HOW the tax was charged ------
    Mutation(
        'K1  the charge_shape key is removed from the settled payload (the pre-fix state)',
        CONTROLLER, AUDIT_SHAPE, '',
        FIGURE, 'test_the_settled_audit_row_says_how_the_tax_was_charged',
    ),
    Mutation(
        'K2  the key is present but CONSTANT, so it discriminates nothing',
        CONTROLLER, AUDIT_SHAPE, "            'charge_shape' => 'tax_charged_on_top_of_the_lines',",
        FIGURE, 'test_the_settled_audit_row_says_how_the_tax_was_charged',
    ),
    Mutation(
        'K3  the key reads a source that does not exist and is always empty',
        CONTROLLER, AUDIT_SHAPE, "            'charge_shape' => (string) ($entitlement['no_such_key'] ?? ''),",
        FIGURE, 'test_the_settled_audit_row_says_how_the_tax_was_charged',
    ),

    # ---- CONDITION 1 / `GAP-398` (A): the PIN must redden on the owner's open decision -------
    Mutation(
        "P1  the reviewer's suggested gate is applied: cents(amount) >= cents(goods + shipping)",
        INTEGRITY, COMPLETION_GATE,
        '        if ($amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP\n'
        "            && $this->cents($amount) >= $this->cents((float) ($entitlement['goods'] ?? 0) "
        "+ (float) ($entitlement['shipping'] ?? 0))) {",
        FIGURE, 'test_pin_a_partial_payout_on_a_whole_order_return_still_receives_the_whole_tax',
    ),
    Mutation(
        'P2  the completion is dropped altogether',
        INTEGRITY, COMPLETION_GATE, '        if (false) {',
        FIGURE, 'test_pin_a_partial_payout_on_a_whole_order_return_still_receives_the_whole_tax',
    ),

    # ---- `GAP-398` (B): and the OTHER pin on the same open decision -------------------------
    Mutation(
        'P3  $everyLineEmpty is loosened to refunded_qty >= qty (one of the candidate remedies)',
        INTEGRITY, EVERY_LINE_EMPTY,
        """            $returnedAll = isset($line['refunded_qty'], $line['qty'])
                && is_numeric($line['refunded_qty']) && is_numeric($line['qty'])
                && (float) $line['refunded_qty'] >= (float) $line['qty'];

            if (! $returnedAll && ($remaining === null || $remaining > 0)) {
                $everyLineEmpty = false;
            }""",
        FIGURE, 'test_pin_a_storefront_path_whole_return_is_not_a_whole_order_return',
    ),
    Mutation(
        'P4  the refund screen grows an editable amount input (what makes GAP-398 reachable)',
        VIEW, HIDDEN_PRICE_INPUT,
        '<input type="text" name="refund_amount" value="{{ $data[\'return_price\'] }}" '
        'class="product_refund_price">',
        FIGURE, 'test_premise_the_refund_screen_has_no_editable_amount_input',
    ),
]

# `X3` must SURVIVE: see the docstring. It is the one entry whose survival is the evidence.
DECLARED_SURVIVORS = ['X3']

if __name__ == '__main__':
    print(__doc__)
    sys.exit(run(MUTATIONS))
