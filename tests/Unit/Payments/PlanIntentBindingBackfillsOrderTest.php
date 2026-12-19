<?php

namespace Tests\Unit\Payments;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-841` — A PLAN-PAYMENT RETURN HANDLER THAT VERIFIES AN INTENT MUST BACK-FILL THE ORDER ONTO IT.
 * =================================================================================================
 *
 * A subscription-plan purchase creates a `plan_purchase_intents` row at payment START, before the
 * `PlanOrder` exists (`PlanPurchaseIntent::create(...)`). At the gateway RETURN the handler verifies
 * that intent with `PlanPurchaseIntent::consumeForPlanBinding(...)`, assigns the plan, and must then
 * link the intent to the order it produced with `PlanPurchaseIntent::attachOrder($provider, $ref,
 * $orderId)` — which sets the intent's `plan_order_id` (NULL until then). Without that call the
 * payment is captured and the plan granted, but the intent row stays unlinked, so an operator
 * reconciler / audit cannot tie the money to the plan order.
 *
 * Tap, Xendit and Toyyibpay all do both. `CashfreeController` and `MolliePaymentController` verified
 * the intent (two `consumeForPlanBinding` call sites each) but NEVER called `attachOrder`, so their
 * purchases were unreconciled — exactly `GAP-841`.
 *
 * THE INVARIANT, one-directional: any controller whose source calls `consumeForPlanBinding` MUST
 * also call `PlanPurchaseIntent::attachOrder`. (The reverse does not hold — `PaytmPaymentController`
 * calls `attachOrder` without the intent-binding flow — so the census is not symmetric.) Comments
 * are stripped first: a census that reads comments can be satisfied by prose about the call
 * (CLAUDE.md §3), and these controllers carry long docblocks naming both methods.
 *
 * This is a source census because the plan-payment return flow needs a live gateway SDK + session;
 * driving it would reach a real provider (CLAUDE.md §3's egress hazard). The guard asserts the two
 * calls co-occur in the handler that needs them.
 */
class PlanIntentBindingBackfillsOrderTest extends TestCase
{
    use StripsSourceComments;

    private const CONTROLLER_DIR = 'app/Http/Controllers';

    public function test_every_intent_binding_controller_also_backfills_the_order(): void
    {
        $dir = base_path(self::CONTROLLER_DIR);
        $this->assertDirectoryExists($dir);

        $offenders = [];
        $binders = [];

        foreach (glob($dir . '/*.php') as $file) {
            $relative = self::CONTROLLER_DIR . '/' . basename($file);
            $source = $this->sourceWithoutComments($relative);

            if (! str_contains($source, 'consumeForPlanBinding')) {
                continue;
            }
            $binders[] = basename($file);

            // The handler that verified an intent must also link the resulting order to it.
            if (! str_contains($source, 'PlanPurchaseIntent::attachOrder')) {
                $offenders[] = basename($file);
            }
        }

        // Premise: the invariant is not vacuous — there really are intent-binding controllers.
        $this->assertNotEmpty(
            $binders,
            'no controller calls consumeForPlanBinding — the census premise is gone, investigate'
        );

        $this->assertSame(
            [],
            $offenders,
            "These plan-payment controllers verify a purchase intent (consumeForPlanBinding) but "
            . "never call PlanPurchaseIntent::attachOrder, so the intent's plan_order_id is never "
            . "back-filled and the purchase is unreconciled (GAP-841). Add the attachOrder call on "
            . "the successful-assignPlan branch, as Tap/Xendit/Toyyibpay do: " . implode(', ', $offenders)
        );
    }
}
