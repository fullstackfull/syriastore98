<?php

namespace Tests\Unit\Payments;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * WHICH RAILS ATTACH A PLAN ORDER TO THE INTENT THEY CONSUMED — `GAP-1180`, `GAP-841`.
 * =================================================================================================
 *
 * **THE DEFECT THIS EXISTS FOR IS A SENTENCE, AND THAT IS THE POINT.**
 * `TapPaymnetController::planGetTapStatus()`'s docblock claimed *"MEASURED: `attachOrder()` has ONE
 * call site in the whole application (`PaytmPaymentController`)"* and then, two clauses later,
 * called Tap's own call *"a third"* — a figure that did not even agree with itself, and which was
 * carried out of the code into gap-register row `GAP-841`. The real set also holds
 * `PlanPurchaseSettlement::settleInsideTransaction()`, which is production code rather than a
 * comment. Nobody had measured it; a reader auditing which rails report false unreconciled
 * successes would have audited one rail short.
 *
 * **SO THE COUNT LIVES HERE AND NOT IN PROSE.** `CLAUDE.md` records one model-caching figure going
 * stale in eleven `app/` docblocks, none of them asserted, and `§4`'s per-phase requirement counts
 * drifting by 22 for the same reason: *a duplicated figure is only safe if something checks it.*
 * The docblock that used to carry the number now names this file instead.
 *
 * **WHY THE SET MATTERS AT ALL, which is the substantive half the wrong figure was attached to.**
 * `PlanPurchaseIntent::unreconciled()` surfaces `status = consumed AND plan_order_id IS NULL` —
 * *"spent with nothing to show"*, the captured-payment-that-activated-nothing state `J23` asks to be
 * able to see. A rail that consumes an intent and never attaches its order reports **every**
 * successful purchase in that state, so the real cases are lost among them. Cashfree and Mollie do
 * exactly that today. Naming them here is what makes that a measured claim instead of an aside.
 *
 * **COMMENTS ARE STRIPPED BEFORE ANYTHING IS COUNTED.** This census would otherwise be satisfiable
 * — and breakable — by its own subject matter: three of the seven raw `attachOrder(` occurrences in
 * `app/` are docblock prose about the method, one of them the very sentence being corrected. That is
 * the census-reads-comments trap arriving inside the census that documents it, which `CLAUDE.md`
 * records happening eight times.
 *
 * **THE RECOGNISER IS THE SAFE SET, NOT A LIST OF SPELLINGS.** Every first-party PHP file under
 * `app/` is scanned and any that calls the method must be declared below. A new rail that attaches
 * arrives as a failure naming itself, rather than being missed because nobody added it to a list.
 */
final class PlanIntentAttachmentCensusTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Every `app/` file that CALLS `PlanPurchaseIntent::attachOrder()`, with the method it calls
     * from and why that rail attaches.
     *
     * The declaring file is NOT in here: it is listed separately below, because "the method exists"
     * and "a rail calls it" are different facts and collapsing them is how the original figure came
     * to count a declaration as a call site.
     */
    private const CALLERS = [
        'app/Http/Controllers/PaytmPaymentController.php' =>
            'getPaymentStatus() — the first rail to attach, and the one whose independent review '
            . 'established that the attachment must follow assignPlan() so that plan_order_id means '
            . '"this purchase completed" rather than "an order exists".',
        'app/Http/Controllers/TapPaymnetController.php' =>
            'planGetTapStatus() — added with J23\'s binding, after self-review found that a rail '
            . 'which consumes and never attaches drowns unreconciled() in its own successes.',
        'app/Services/Payments/Reconciliation/PlanPurchaseSettlement.php' =>
            'settleInsideTransaction() — the operator-driven settlement of a payment that was '
            . 'captured and never applied; it attaches inside the same transaction as the order.',
        'app/Http/Controllers/XenditPaymentController.php' =>
            'planGetXenditStatus() -- added with GAP-449\'s binding (2026-12-06). It attaches in '
            . 'the same change that gave it an intent to attach to, rather than joining the two '
            . 'rails below: a rail written to consume and not attach reports every success as '
            . 'unreconciled from its first day, and this census is what made that visible before '
            . 'the choice was made.',
        'app/Http/Controllers/ToyyibpayController.php' =>
            'toyyibpayPlanGetPayment() -- added with the Toyyibpay intent+replay binding '
            . '(2026-12-07), mirroring Xendit above: the rail consumes an intent in its success '
            . 'arm, so it must attach the plan order or report every success as unreconciled. The '
            . 'rail itself stays disabled (PLAN_ACTIVATION_TOYYIBPAY=false); the attachment is part '
            . 'of the hardening that is a precondition of ever enabling it, not an activation.',
        'app/Http/Controllers/CashfreeController.php' =>
            'cashfreePaymentSuccess() — GAP-841 (2026-12-19). It consumed an intent via '
            . 'consumeForPlanBinding() and never attached; it now calls attachOrder(\'Cashfree\', '
            . '$cashfreeReference, $order->id) on the successful-assignPlan branch, so the purchase '
            . 'is reconciled rather than reported as unreconciled. Idempotent (whereNull) in the '
            . 'service; tenant-authz review of the change was CLEAN.',
        'app/Http/Controllers/MolliePaymentController.php' =>
            'the return handler — GAP-841 (2026-12-19), the twin of Cashfree above. It now calls '
            . 'attachOrder(\'Mollie\', $mollieReference, $planorder->id) after the session key is '
            . 'cleared on the successful-assignPlan branch, so a Mollie plan purchase is linked to '
            . 'its order rather than drowning unreconciled() in its own successes.',
        'app/Http/Controllers/PaypalPaymentController.php' =>
            'planGetPaymentStatus() -- 2026-12-22. The plan comes from the recorded purchase, and the finished one is tied to its order.',
        'app/Http/Controllers/PaynowController.php' =>
            'planGetPaynowStatus() -- 2026-12-22. The plan comes from the recorded purchase, and the finished one is tied to its order.',
        'app/Http/Controllers/PowertranzPaymentController.php' =>
            'planGetPowertranzStatus() -- 2026-12-22. The plan comes from the recorded purchase, and the finished one is tied to its order.',
        'app/Http/Controllers/CinetPayController.php' =>
            'return_url() -- 2026-12-22. The plan comes from the recorded purchase, and the finished one is tied to its order.',
        'app/Http/Controllers/MyFatoorahController.php' =>
            'paymentCallback() -- 2026-12-22. The plan comes from the recorded purchase, and the finished one is tied to its order.',
    ];

    /** The file that DECLARES the method. Not a rail, and not a call site. */
    private const DECLARES = 'app/Services/PlanPurchaseIntent.php';

    /**
     * Rails that consume an intent for a plan activation and DO NOT attach, with the consequence.
     *
     * This half is the reason the census exists, so it is asserted rather than described: each of
     * these must still call `consumeForPlanBinding()` and must still NOT call `attachOrder()`. If
     * one of them gains the attachment, this fails and the entry is deleted — a removal, which is
     * the direction a one-way ratchet would miss.
     */
    private const CONSUMES_WITHOUT_ATTACHING = [
        // GAP-841 CLOSED 2026-12-19: Cashfree and Mollie were the last two rails here and both now
        // attach (moved into CALLERS above), so this set is empty and no first-party plan rail
        // consumes an intent without attaching its order. A rail that regresses to consume-without-
        // attach is added back here with its consequence, which is the direction the ratchet keeps.
    ];

    private function codeOf(string $relative): string
    {
        /* The shared stripper takes a repository-relative PATH and tokenises PHP, which is what
           makes the three docblock mentions of `attachOrder(` invisible here. */
        return $this->sourceWithoutComments($relative);
    }

    /** @return list<string> every first-party PHP file under `app/` */
    private function appFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app'));

        foreach ($walk as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        sort($found);

        return $found;
    }

    public function test_every_app_file_that_attaches_an_order_is_declared(): void
    {
        $files = $this->appFiles();

        $this->assertGreaterThan(
            500,
            count($files),
            'premise broken: app/ was barely walked, so "no undeclared caller" would be free'
        );

        $calling = [];

        foreach ($files as $relative) {
            if ($relative === self::DECLARES) {
                continue;
            }

            if (preg_match('/attachOrder\s*\(/', $this->codeOf($relative)) === 1) {
                $calling[] = $relative;
            }
        }

        sort($calling);
        $declared = array_keys(self::CALLERS);
        sort($declared);

        $this->assertSame(
            $declared,
            $calling,
            'The set of rails attaching a plan order to its purchase intent has changed. Every one '
            . 'must be declared here with the method it calls from and why — a rail that consumes '
            . 'an intent and never attaches reports every success as unreconciled, which is the '
            . 'claim this census is the measurement for.'
        );
    }

    public function test_the_declaring_file_declares_rather_than_calls(): void
    {
        $code = $this->codeOf(self::DECLARES);

        $this->assertSame(
            1,
            preg_match('/function\s+attachOrder\s*\(/', $code),
            self::DECLARES . ' no longer declares attachOrder(), so the census is keyed on a method '
            . 'that has moved'
        );

        $this->assertSame(
            1,
            preg_match_all('/attachOrder\s*\(/', $code),
            'The declaring file now mentions attachOrder() more than once. If it has acquired an '
            . 'internal CALL, the census above excludes this file and would not see it — split the '
            . 'exclusion before trusting the figure again.'
        );
    }

    public function test_no_rail_consumes_a_plan_intent_without_attaching_its_order(): void
    {
        /* GAP-841 CLOSED 2026-12-19: the set is empty now that Cashfree and Mollie attach. This is
           a positive assertion so the test is not vacuous; the loop below still guards any rail that
           is ever added back to the set (a regression), asserting it really is consume-without-attach
           as declared rather than a stale entry. */
        $this->assertSame(
            [],
            self::CONSUMES_WITHOUT_ATTACHING,
            'A rail is declared as consuming a plan intent without attaching its order. If it has '
            . 'since gained attachOrder(), delete its entry (GAP-841 did this for Cashfree and '
            . 'Mollie); if it is a new regression, it belongs here with its consequence.'
        );

        foreach (self::CONSUMES_WITHOUT_ATTACHING as $relative) {
            $code = $this->codeOf($relative);

            $this->assertSame(
                1,
                preg_match('/consumeForPlanBinding\s*\(/', $code),
                $relative . ': premise broken — this rail no longer consumes a plan purchase '
                . 'intent, so saying it fails to attach one describes nothing'
            );

            $this->assertSame(
                0,
                preg_match('/attachOrder\s*\(/', $code),
                $relative . ' now attaches its plan order, so it no longer reports every successful '
                . 'purchase as unreconciled. Delete its entry here — and from the Tap docblock\'s '
                . 'statement of the residual, which names these two by name.'
            );
        }
    }
}
