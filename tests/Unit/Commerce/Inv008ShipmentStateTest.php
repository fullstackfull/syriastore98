<?php

namespace Tests\Unit\Commerce;

use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\ShipmentState;
use Tests\TestCase;

/**
 * `INV-008` — THE SHIPMENT STATE VOCABULARY, ITS MACHINE, AND THE TWO DERIVED ANSWERS.
 *
 * No database. {@see ShipmentState} is a pure decision class so that the arithmetic that bounds a
 * shipment and the reconciliation that keeps the order status honest can both be driven without a
 * schema — the same split `FulfilmentStage` / `OrderFulfilment` already uses.
 */
class Inv008ShipmentStateTest extends TestCase
{
    public function test_the_recorded_states_are_exactly_four_and_the_vocabulary_does_not_grow_silently(): void
    {
        $this->assertSame(
            ['draft', 'dispatched', 'delivered', 'cancelled'],
            ShipmentState::RECORDED
        );
    }

    public function test_only_a_cancelled_shipment_releases_its_units(): void
    {
        /*
         * THE SINGLE MOST LOAD-BEARING FACT IN THE WHOLE SLICE. A `draft` consumes remaining
         * quantity, so two merchants drafting the same units cannot both be right; only a
         * cancellation gives them back.
         */
        $this->assertTrue(ShipmentState::commitsUnits(ShipmentState::DRAFT));
        $this->assertTrue(ShipmentState::commitsUnits(ShipmentState::DISPATCHED));
        $this->assertTrue(ShipmentState::commitsUnits(ShipmentState::DELIVERED));
        $this->assertFalse(ShipmentState::commitsUnits(ShipmentState::CANCELLED));

        // AND AN UNRECOGNISED STATE COMMITS, which is the fail-closed direction: a row somebody
        // else wrote must reduce the headroom rather than widen it.
        $this->assertTrue(ShipmentState::commitsUnits('something_else'));
        $this->assertTrue(ShipmentState::commitsUnits(null));
    }

    public function test_the_machine_moves_forward_and_refuses_everything_else(): void
    {
        $this->assertNull(ShipmentState::refusalFor(ShipmentState::DRAFT, ShipmentState::DISPATCHED));
        $this->assertNull(ShipmentState::refusalFor(ShipmentState::DRAFT, ShipmentState::CANCELLED));
        $this->assertNull(ShipmentState::refusalFor(ShipmentState::DISPATCHED, ShipmentState::DELIVERED));
        $this->assertNull(ShipmentState::refusalFor(ShipmentState::DISPATCHED, ShipmentState::CANCELLED));

        // A delivered or cancelled shipment is terminal: a parcel that reached the customer is not
        // un-dispatched, and a cancelled one is re-recorded as a new shipment rather than revived.
        $this->assertNotNull(ShipmentState::refusalFor(ShipmentState::DELIVERED, ShipmentState::DISPATCHED));
        $this->assertNotNull(ShipmentState::refusalFor(ShipmentState::CANCELLED, ShipmentState::DRAFT));
        $this->assertNotNull(ShipmentState::refusalFor(ShipmentState::DELIVERED, ShipmentState::CANCELLED));

        // Skipping dispatch would record a delivery nobody shipped.
        $this->assertNotNull(ShipmentState::refusalFor(ShipmentState::DRAFT, ShipmentState::DELIVERED));

        // No move at all, and a state outside the vocabulary.
        $this->assertNotNull(ShipmentState::refusalFor(ShipmentState::DRAFT, ShipmentState::DRAFT));
        $this->assertNotNull(ShipmentState::refusalFor(ShipmentState::DRAFT, 'posted'));
        $this->assertNotNull(ShipmentState::refusalFor('posted', ShipmentState::DISPATCHED));
    }

    public function test_targets_from_a_state_are_exactly_the_moves_the_machine_permits(): void
    {
        // The screen draws these, so the two must be derived from one rule -- `P4-F033` found five
        // hand-written control lists on the order screen, four of whose buttons could only refuse.
        $this->assertSame([ShipmentState::DISPATCHED, ShipmentState::CANCELLED], ShipmentState::targetsFrom(ShipmentState::DRAFT));
        $this->assertSame([ShipmentState::DELIVERED, ShipmentState::CANCELLED], ShipmentState::targetsFrom(ShipmentState::DISPATCHED));
        $this->assertSame([], ShipmentState::targetsFrom(ShipmentState::DELIVERED));
        $this->assertSame([], ShipmentState::targetsFrom(ShipmentState::CANCELLED));
        $this->assertSame([], ShipmentState::targetsFrom('posted'));
    }

    public function test_the_order_level_fulfilment_is_derived_from_two_figures_and_nothing_else(): void
    {
        $this->assertSame(ShipmentState::ORDER_NOTHING_TO_SHIP, ShipmentState::fulfilmentOf(0, 0));
        $this->assertSame(ShipmentState::ORDER_UNSHIPPED, ShipmentState::fulfilmentOf(3, 0));
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, ShipmentState::fulfilmentOf(3, 1));
        $this->assertSame(ShipmentState::ORDER_PARTIALLY_SHIPPED, ShipmentState::fulfilmentOf(3, 2));
        $this->assertSame(ShipmentState::ORDER_FULLY_SHIPPED, ShipmentState::fulfilmentOf(3, 3));

        /*
         * MORE SHIPPED THAN SHIPPABLE READS AS FULLY SHIPPED AND NOT AS A FIFTH STATE. The engine
         * refuses to create that row, so reaching it means somebody wrote the table by hand or a
         * return was recorded after a dispatch -- and in both cases the parcel really has gone.
         * `reconcile()` is what says so out loud.
         */
        $this->assertSame(ShipmentState::ORDER_FULLY_SHIPPED, ShipmentState::fulfilmentOf(3, 4));

        // Nothing shippable but something shipped: still fully shipped, never "nothing to ship".
        $this->assertSame(ShipmentState::ORDER_FULLY_SHIPPED, ShipmentState::fulfilmentOf(0, 2));
    }

    public function test_reconciliation_names_each_way_the_order_status_and_the_shipments_can_disagree(): void
    {
        // Agreement: confirmed and unshipped.
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(ShipmentState::ORDER_UNSHIPPED, FulfilmentStateMachine::STATE_CONFIRMED, 0, 0)
        );

        // Agreement: shipped and fully shipped.
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(ShipmentState::ORDER_FULLY_SHIPPED, FulfilmentStateMachine::STATE_SHIPPED, 1, 1)
        );

        // The status claims the parcel left and no shipment records it.
        $this->assertSame(
            ShipmentState::RECONCILED_STATUS_CLAIMS_DISPATCH,
            ShipmentState::reconcile(ShipmentState::ORDER_UNSHIPPED, FulfilmentStateMachine::STATE_SHIPPED, 0, 0)
        );
        $this->assertSame(
            ShipmentState::RECONCILED_STATUS_CLAIMS_DISPATCH,
            ShipmentState::reconcile(ShipmentState::ORDER_UNSHIPPED, FulfilmentStateMachine::STATE_PICKED_UP, 0, 0)
        );

        // Delivered while units remain unshipped.
        $this->assertSame(
            ShipmentState::RECONCILED_DELIVERED_WITH_REMAINDER,
            ShipmentState::reconcile(ShipmentState::ORDER_PARTIALLY_SHIPPED, FulfilmentStateMachine::STATE_DELIVERED, 1, 1)
        );

        // Shipments recorded while the order status has not moved off pending.
        $this->assertSame(
            ShipmentState::RECONCILED_STATUS_UNMOVED,
            ShipmentState::reconcile(ShipmentState::ORDER_FULLY_SHIPPED, FulfilmentStateMachine::PENDING, 1, 1)
        );

        /*
         * AND THE CASE THAT CORRECTED THE RULE: A PACKED BOX IS NOT A DISAGREEMENT.
         *
         * Same derived status, same order status, same live count -- and NOTHING HAS DEPARTED,
         * because the parcel is still `draft`. That is an order halfway through being prepared,
         * which is the NORMAL state of every order a merchant has just packed, so flagging it would
         * have put an amber notice on the happy path the moment anybody recorded their first parcel.
         * A notice that fires on the happy path is one nobody reads by the second week, so it would
         * have cost the verdicts that do matter. Found by driving the API door, not by reading the
         * rule.
         */
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(ShipmentState::ORDER_FULLY_SHIPPED, FulfilmentStateMachine::PENDING, 1, 0)
        );
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(
                ShipmentState::ORDER_PARTIALLY_SHIPPED,
                FulfilmentStateMachine::STATE_CONFIRMED,
                2,
                0
            )
        );

        /* One of the two HAS left, and now the pair really disagrees. */
        $this->assertSame(
            ShipmentState::RECONCILED_STATUS_UNMOVED,
            ShipmentState::reconcile(
                ShipmentState::ORDER_PARTIALLY_SHIPPED,
                FulfilmentStateMachine::STATE_CONFIRMED,
                2,
                1
            )
        );

        /*
         * AND THE DEPARTED COUNT CHANGES NOTHING FOR THE OTHER FOUR VERDICTS, which is what stops
         * the new argument quietly becoming a condition on all of them: a closed order with a live
         * parcel is a divergence whether or not that parcel has left (the goods may be on a bench
         * or on a van, and either way the sale was unwound), and a status claiming dispatch with no
         * parcel at all cannot depend on a count that is necessarily zero.
         */
        $this->assertSame(
            ShipmentState::RECONCILED_CLOSED_ORDER,
            ShipmentState::reconcile(ShipmentState::ORDER_UNSHIPPED, FulfilmentStateMachine::STATE_CANCELLED, 1, 0)
        );
        $this->assertSame(
            ShipmentState::RECONCILED_DELIVERED_WITH_REMAINDER,
            ShipmentState::reconcile(ShipmentState::ORDER_PARTIALLY_SHIPPED, FulfilmentStateMachine::STATE_DELIVERED, 1, 0)
        );

        // A closed order with live shipments against it.
        $this->assertSame(
            ShipmentState::RECONCILED_CLOSED_ORDER,
            ShipmentState::reconcile(ShipmentState::ORDER_UNSHIPPED, FulfilmentStateMachine::STATE_CANCELLED, 1, 1)
        );
        $this->assertSame(
            ShipmentState::RECONCILED_CLOSED_ORDER,
            ShipmentState::reconcile(ShipmentState::ORDER_FULLY_SHIPPED, FulfilmentStateMachine::STATE_RETURN, 2, 2)
        );

        /*
         * A CLOSED ORDER WITH NO LIVE SHIPMENT AGREES. A cancelled order whose only shipment was
         * also cancelled is a consistent pair, and reporting a divergence there would make the
         * notice meaningless on exactly the orders a merchant cancels properly.
         */
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(ShipmentState::ORDER_UNSHIPPED, FulfilmentStateMachine::STATE_CANCELLED, 0, 0)
        );

        /*
         * THE LITERAL `-` THAT SHIPPED CODE WRITES INTO `delivered_status`, AND A NULL. Neither is
         * a claim about shipping, so neither can disagree with one. CLAUDE.md records that a
         * `(int)` cast here is the defect: `(int) '-'` is 0, which would make every such order
         * read as "pending" and report a divergence the moment one parcel left.
         */
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(ShipmentState::ORDER_FULLY_SHIPPED, '-', 1, 1)
        );
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(ShipmentState::ORDER_FULLY_SHIPPED, null, 1, 1)
        );

        // `7 partially_paid` and `8 pre_order` are a PAYMENT state and an order TYPE -- neither
        // says anything about shipping, so neither disagrees with a recorded parcel.
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(ShipmentState::ORDER_FULLY_SHIPPED, FulfilmentStateMachine::STATE_PARTIALLY_PAID, 1, 1)
        );
        $this->assertSame(
            ShipmentState::RECONCILED_AGREES,
            ShipmentState::reconcile(ShipmentState::ORDER_FULLY_SHIPPED, FulfilmentStateMachine::STATE_PRE_ORDER, 1, 1)
        );
    }

    public function test_every_reconciliation_code_and_state_has_a_sentence_and_none_is_a_bare_literal(): void
    {
        foreach (ShipmentState::RECONCILIATIONS as $code) {
            $sentence = ShipmentState::reconciliationPhrase($code);

            $this->assertIsString($sentence);
            $this->assertNotSame('', trim($sentence), $code . ' has no sentence');
        }

        foreach (ShipmentState::RECORDED as $state) {
            $this->assertNotSame('', trim(ShipmentState::phraseOf($state)), $state . ' has no phrase');
        }

        foreach (ShipmentState::ORDER_FULFILMENTS as $derived) {
            $this->assertNotSame('', trim(ShipmentState::fulfilmentPhrase($derived)), $derived . ' has no phrase');
        }
    }
}
