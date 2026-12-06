<?php

namespace Tests\Feature\Marketing;

use App\Services\OrderExchange;
use App\Services\Payments\Collections\ExchangeCollectionOutcome;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\BuildsARewardedDeliveredOrder;
use Tests\Support\Marketing\FakeExchangeRefundDriver;

/**
 * `GAP-964` — A SETTLED EXCHANGE REFUND DIFFERENCE TAKES BACK THE POINTS THAT ANSWER TO IT.
 * =================================================================================================
 *
 * `ExchangeRewardNeutralityTest` established, by driving real exchanges, that no reward limb can see
 * an exchange at all, and named the one place where that is the WRONG answer: when the replacement
 * costs less, money genuinely goes back to the shopper for goods they returned, while the points
 * earned on the original value stayed on their balance in full. This file is that limb.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR DECISIONS THE BEHAVIOUR RESTS ON, each with the case that holds it
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **IT FIRES ON A GENUINE PROVIDER SETTLEMENT AND ON NOTHING ELSE.** Not on recording the
 *    exchange, not on a refund the rail could not attempt, not on a provider that merely accepted,
 *    and not in the collect direction. The seam is inside
 *    `OrderExchange::settleRefundDifference()`'s `isGenuineSettlement()` arm, which is the only
 *    expression in the service that means *refund direction, genuinely settled, and nothing else*:
 *    `storeSettlement()` is shared with three non-settled states (so a limb there would OVER-fire)
 *    and the collect-settled path does not go through it at all (so it would UNDER-fire too).
 *    {@see test_only_a_genuine_provider_settlement_moves_the_points} drives all four states, and
 *    {@see test_a_settled_collection_moves_nothing} drives the direction that bypasses the writer.
 *
 * 2. **LINEAR, BOUNDED, NOT APPORTIONED.** The figure is the merchant's own stored rule applied to
 *    the settled difference, because this programme's earning rule is itself linear in money; it is
 *    then bounded by what the order actually earned, because the rate is a `settings` row that can
 *    change. {@see test_the_points_taken_back_are_the_rule_applied_to_the_settled_difference} and
 *    {@see test_a_rate_raised_after_the_order_earned_cannot_take_back_more_than_it_earned}.
 *
 * 3. **IDEMPOTENT ON THE EXCHANGE, NOT ON THE ORDER** — and that distinction is the whole of why
 *    `LoyaltyProgramme::reverseForOrder()` had to stop refusing outright when any adjusting row
 *    exists. Three things may now take points back from one order: this limb, a second exchange on
 *    the same order, and a later full refund. An order-keyed guard would have let the FIRST of them
 *    block the other two, stranding points on a balance for an order whose money had gone back.
 *    {@see test_a_settlement_recorded_twice_moves_the_points_once},
 *    {@see test_a_second_exchange_on_the_same_order_takes_its_own_points} and
 *    {@see test_a_later_full_refund_takes_the_rest_and_not_nothing}.
 *
 * 4. **IT CANNOT FAIL THE SETTLEMENT IT RUNS INSIDE**, because by then a provider has moved a
 *    customer's money. {@see test_the_settlement_still_stands_when_the_ledger_write_fails}.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT MAKES THESE ASSERTIONS NON-VACUOUS
 * -------------------------------------------------------------------------------------------------
 *
 * Every case runs on the shared `J41` fixture, whose premises are asserted inside it: the order
 * earned **280.00 points** and paid a **28.00 commission** before anything here happens, so "the
 * balance moved by 160" and "the commission did not move" are statements about rewards that exist.
 * The settlement is REAL — `RefundOutcome::settled()` throws without a provider reference, and the
 * service reads a CONFIRMED capture row for itself — and the provider is a LOCAL fake, because this
 * container has real egress and `CLAUDE.md` records a fabricated credential reaching a live payment
 * provider from a test written on the opposite assumption.
 *
 * THE FIGURES ARE THE ENGINE'S, MEASURED: the returned line's credit on this fixture is exactly
 * 200.00, so a 40.00 replacement puts `difference` at **−160.00** — negative because the stored
 * column is `(quoted + replacement shipping) − (credit + shipping credit)` and the merchant owes —
 * and `settleRefundDifference()` is handed `abs()` of it. {@see test_the_sign_of_the_stored_figure}
 * asserts the sign and that the balance went DOWN, because a limb built on the signed column would
 * move a shopper's balance the wrong way and no status assertion anywhere would catch it.
 */
final class ExchangeDifferenceLoyaltyReversalTest extends SecurityTestCase
{
    use BuildsARewardedDeliveredOrder;
    use RefreshDatabase;

    /** The refund direction on this fixture: the returned line's credit is 200.00. */
    private const CHEAPER_REPLACEMENT = '40.00';

    private const DIFFERENCE = 160.0;

    private const EARNED = 280.0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('loyalty_point_transactions');
        $this->requireTable(OrderExchange::TABLE);
    }

    /*
     * =============================================================================================
     * The rule
     * =============================================================================================
     */

    /** THE POINTS TAKEN BACK ARE THE MERCHANT'S OWN RULE APPLIED TO THE SETTLED DIFFERENCE. */
    public function test_the_points_taken_back_are_the_rule_applied_to_the_settled_difference(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $shopper = (int) $f['shopper']->id;

        $this->assertSame(
            self::EARNED,
            LoyaltyProgramme::balanceFor($f['store_id'], $shopper),
            'PREMISE FAILED: the order earned no points, so every figure below is about nothing.'
        );

        [$state, , $reason] = $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'the exchange was refused: ' . $reason);

        $row = $this->exchangeRowFor((int) $f['order']->id);

        $this->assertSame(
            OrderExchange::SETTLEMENT_SETTLED,
            (string) $row->settlement_state,
            'PREMISE FAILED: the refund rail did not settle, so this case is measuring the state '
            . 'that is SUPPOSED to move nothing. The capture reference and the driver binding in '
            . '`settleTheRefundDifference()` are the two halves that make a settlement reachable.'
        );
        $this->assertSame(OrderExchange::DIRECTION_REFUND, (string) $row->direction);

        $this->assertSame(
            16000,
            FakeExchangeRefundDriver::$seen['minor'] ?? null,
            'PREMISE FAILED: the provider was asked to refund something other than 160.00, so the '
            . 'points figure below is being compared against the wrong money.'
        );

        /* THE RULE: 1.0 points per unit, so 160.00 refunded is 160 points. */
        $this->assertSame(
            self::EARNED - self::DIFFERENCE,
            LoyaltyProgramme::balanceFor($f['store_id'], $shopper),
            'the balance is not what the merchant\'s own rule says it should be after 160.00 went '
            . 'back. `pointsFor()` is the one place that arithmetic lives.'
        );

        $adjustments = $this->adjustmentsOn($f['store_id'], (int) $f['order']->id);

        $this->assertCount(1, $adjustments, 'exactly one adjusting row should answer one settlement.');
        $this->assertSame(-160.0, (float) $adjustments[0]->points_delta);
        $this->assertSame(
            LoyaltyProgramme::exchangeReason((int) $row->id),
            (string) $adjustments[0]->reason,
            'the row must name the exchange it answers to. That marker IS the idempotency key, and '
            . 'it is what the shopper\'s panel reads to call this an exchange rather than a '
            . 'reversal.'
        );
        $this->assertSame(
            LoyaltyLedger::ADJUST,
            (string) $adjustments[0]->kind,
            'an exchange difference is an adjustment, not an expiry and not a redemption.'
        );
        $this->assertSame(
            self::EARNED,
            (float) $adjustments[0]->balance_before,
            'the ledger must record the balance it actually moved from.'
        );
        $this->assertSame(120.0, (float) $adjustments[0]->balance_after);

        /* AND THE ORDER'S OWN EARN ROW IS UNTOUCHED: the grant happened and the ledger is
           append-only, so the history must still show both movements. */
        $this->assertSame(
            self::EARNED,
            (float) DB::table('loyalty_point_transactions')
                ->where('order_id', $f['order']->id)
                ->where('kind', LoyaltyLedger::EARN)
                ->sum('points_delta'),
            'the earn row was rewritten instead of being adjusted. The ledger is append-only.'
        );

        $this->assertSame(
            28.0,
            $this->commissionOf($f['referrer']),
            'a settled exchange difference moved the referral commission. That is a separate, '
            . 'standing decision: the commission is one reward per ORDER for introducing a '
            . 'customer who bought, and after an exchange that customer still bought.'
        );
    }

    /** THE SIGN. The stored figure is negative when the merchant owes, and the balance goes DOWN. */
    public function test_the_sign_of_the_stored_figure(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $row = $this->exchangeRowFor((int) $f['order']->id);

        $this->assertLessThan(
            0.0,
            (float) $row->difference,
            'PREMISE FAILED: the stored difference is no longer negative in the refund direction, '
            . 'so the convention this limb was built against has changed. Re-measure before '
            . 'believing any figure in this file.'
        );

        $this->assertLessThan(
            self::EARNED,
            LoyaltyProgramme::balanceFor($f['store_id'], (int) $f['shopper']->id),
            'the balance did not FALL. A limb reading the signed column instead of the amount the '
            . 'caller passes would credit the shopper for a refund they received.'
        );

        $this->assertSame(
            -160.0,
            (float) $this->adjustmentsOn($f['store_id'], (int) $f['order']->id)[0]->points_delta,
            'the ledger delta must be negative: this is points leaving a balance.'
        );
    }

    /**
     * ONLY A GENUINE PROVIDER SETTLEMENT MOVES ANYTHING — all four states the service can reach in
     * the refund direction, with the settled one as the instrument control.
     *
     * This is decision 1, and it is the case that would have caught the attachment point this slice
     * first chose: a limb on `storeSettlement()` fires for every one of these states.
     */
    public function test_only_a_genuine_provider_settlement_moves_the_points(): void
    {
        /* (a) NO RAIL AT ALL — the registry is empty, which is its measured default. */
        $f = $this->deliveredOrderThatPaidBothRewards();
        $this->recordExchange($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(
            OrderExchange::SETTLEMENT_REFUND_UNAVAILABLE,
            (string) $this->exchangeRowFor((int) $f['order']->id)->settlement_state,
            'PREMISE FAILED: with no driver registered the refund cannot be attempted at all.'
        );
        $this->assertSame(
            self::EARNED,
            LoyaltyProgramme::balanceFor($f['store_id'], (int) $f['shopper']->id),
            'points were taken back for a refund no provider was ever asked to make.'
        );

        /* (b) ACCEPTED BUT NOT CONFIRMED. */
        $g = $this->deliveredOrderThatPaidBothRewards();
        $this->settleTheRefundDifference($g, self::CHEAPER_REPLACEMENT, 'pending');

        $this->assertSame(
            OrderExchange::SETTLEMENT_AWAITING_PROVIDER,
            (string) $this->exchangeRowFor((int) $g['order']->id)->settlement_state,
            'PREMISE FAILED: a pending outcome must not be recorded as settled.'
        );
        $this->assertSame(
            self::EARNED,
            LoyaltyProgramme::balanceFor($g['store_id'], (int) $g['shopper']->id),
            'points were taken back for a refund the provider had merely accepted. The money has '
            . 'not moved, so neither may the points.'
        );
        $this->assertSame(
            [],
            $this->adjustmentsOn($g['store_id'], (int) $g['order']->id),
            'an adjusting row was written for an unconfirmed refund.'
        );

        /* (c) AN EVEN SWAP settles nothing because nothing is owed. */
        $h = $this->deliveredOrderThatPaidBothRewards();
        $this->settleTheRefundDifference($h, '200.00');

        $this->assertSame(
            OrderExchange::DIRECTION_EVEN,
            (string) $this->exchangeRowFor((int) $h['order']->id)->direction,
            'PREMISE FAILED: a replacement priced at the credit must be the even direction. The '
            . 'credit on this fixture is 200.00; if that has changed, every price here is wrong.'
        );
        $this->assertSame(
            self::EARNED,
            LoyaltyProgramme::balanceFor($h['store_id'], (int) $h['shopper']->id),
            'points were taken back for an exchange in which no money moved either way.'
        );

        /* (d) THE CONTROL: the same fixture, the same helper, a confirming provider. Without this
           leg every assertion above is satisfied by a limb that does nothing at all. */
        $i = $this->deliveredOrderThatPaidBothRewards();
        $this->settleTheRefundDifference($i, self::CHEAPER_REPLACEMENT);

        $this->assertSame(
            self::EARNED - self::DIFFERENCE,
            LoyaltyProgramme::balanceFor($i['store_id'], (int) $i['shopper']->id),
            'INSTRUMENT FAILED: a genuinely settled refund difference moved no points, so the '
            . 'three absences above prove nothing.'
        );
    }

    /**
     * A SETTLED COLLECTION MOVES NOTHING — the direction that does NOT go through the shared writer.
     *
     * `settleCollectionFrom()` writes `SETTLEMENT_SETTLED` with its own guarded update, so this is
     * the half a state-keyed limb would have missed and a direction-blind one would have fired on.
     * The standing decision is that a collected difference grants no further points; this asserts
     * that it takes none back either.
     */
    public function test_a_settled_collection_moves_nothing(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        [$state, , $reason] = $this->recordExchange($f, '260.00');

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'the exchange was refused: ' . $reason);

        $row = $this->exchangeRowFor((int) $f['order']->id);

        $this->assertSame(
            OrderExchange::DIRECTION_COLLECT,
            (string) $row->direction,
            'PREMISE FAILED: a dearer replacement must be the collect direction.'
        );

        $settled = OrderExchange::settleCollectionFrom(
            $f['store_id'],
            (int) $row->id,
            ExchangeCollectionOutcome::settled('pi_PROVIDER_COLLECTION_1', 'stripe', 6000, 'USD')
        );

        $this->assertSame(
            OrderExchange::SETTLEMENT_SETTLED,
            $settled,
            'PREMISE FAILED: the collection did not settle, so this case is not driving the path '
            . 'it names. Without a settled collect row the absence below is free.'
        );

        $this->assertSame(
            self::EARNED,
            LoyaltyProgramme::balanceFor($f['store_id'], (int) $f['shopper']->id),
            'a settled COLLECTION moved the points. Money came IN from the shopper; taking points '
            . 'back would be the wrong direction, and granting more is the separate standing '
            . 'decision `ExchangeRewardNeutralityTest` records.'
        );
        $this->assertSame([], $this->adjustmentsOn($f['store_id'], (int) $f['order']->id));
    }

    /*
     * =============================================================================================
     * The bounds
     * =============================================================================================
     */

    /** A RATE RAISED AFTER THE ORDER EARNED CANNOT TAKE BACK MORE THAN THE ORDER EARNED. */
    public function test_a_rate_raised_after_the_order_earned_cannot_take_back_more_than_it_earned(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $shopper = (int) $f['shopper']->id;

        /*
         * A SECOND ORDER'S POINTS FIRST, AND THAT IS WHAT MAKES THIS CASE MEASURE ANYTHING. With
         * only this order's 280 on the balance, the balance clamp inside `takeBack()` reaches the
         * same answer as the grant bound, so removing the bound entirely SURVIVED — measured, by
         * this file's own mutation roster. Two guards that make each other untestable are not twice
         * as safe: a balance of 380 against a grant of 280 is the only shape that tells them apart.
         */
        $this->earnOnASecondOrder($f, 100.0);

        /* Ten points per unit, set AFTER the order earned at one. The unbounded figure would be
           1,600 points for a 160.00 difference on an order that earned 280. */
        LoyaltyProgramme::saveFor($f['store_id'], (int) $f['merchant']->id, true, 10.0, 0.01, 100, 50, 90);

        $this->assertSame(
            1600.0,
            LoyaltyProgramme::forStore($f['store_id'])->pointsFor(self::DIFFERENCE),
            'PREMISE FAILED: the raised rate did not take, so the clamp below is not under test.'
        );
        $this->assertSame(
            380.0,
            LoyaltyProgramme::balanceFor($f['store_id'], $shopper),
            'PREMISE FAILED: the balance must exceed what THIS order granted, or the balance clamp '
            . 'masks the grant bound and this case passes whichever one is missing.'
        );

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(
            100.0,
            LoyaltyProgramme::balanceFor($f['store_id'], $shopper),
            'the grant bound did not hold: more points were taken back than this order ever '
            . 'earned, so the second order\'s points paid for the first order\'s exchange.'
        );

        $adjustments = $this->adjustmentsOn($f['store_id'], (int) $f['order']->id);

        $this->assertCount(1, $adjustments);
        $this->assertSame(
            -self::EARNED,
            (float) $adjustments[0]->points_delta,
            'the adjustment must be bounded by what the order earned (280), not by the rule '
            . 'applied to the difference (1,600) and not by the balance (380).'
        );
    }

    /** A SHOPPER WHO HAS ALREADY SPENT MOST OF THE POINTS IS NOT DRIVEN NEGATIVE. */
    public function test_a_shopper_who_already_spent_the_points_is_not_driven_negative(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $shopper = (int) $f['shopper']->id;

        /* 200 of the 280 spent, through the ledger's own door, so 80 remain against a 160 claim. */
        LoyaltyLedger::observe(
            storeId: $f['store_id'],
            customerId: $shopper,
            kind: LoyaltyLedger::REDEEM,
            delta: -200.0,
            balanceBefore: self::EARNED,
            balanceAfter: 80.0,
            source: LoyaltyProgramme::SOURCE,
            orderId: null,
            reason: 'Turned into a discount code',
        );

        $this->assertSame(
            80.0,
            LoyaltyProgramme::balanceFor($f['store_id'], $shopper),
            'PREMISE FAILED: the redemption did not land, so the clamp is not under test.'
        );

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(
            0.0,
            LoyaltyProgramme::balanceFor($f['store_id'], $shopper),
            'a negative balance is a debt with no mechanism to collect it. The reversal takes what '
            . 'remains.'
        );

        $row = $this->adjustmentsOn($f['store_id'], (int) $f['order']->id)[0];

        $this->assertSame(-80.0, (float) $row->points_delta);
        $this->assertStringContainsString(
            'short by 80',
            (string) $row->reason,
            'the shortfall must be recorded where it can be read: the merchant is owed an '
            . 'explanation for the 80 points that could not come back.'
        );
        $this->assertTrue(
            LoyaltyProgramme::isExchangeReversal((string) $row->reason),
            'the shortfall note must not cost the row its exchange marker, or a second settlement '
            . 'would take the points again.'
        );
    }

    /**
     * THE REMAINDER IS THE ORDER'S OWN GRANT, NOT THE SHOPPER'S BALANCE.
     *
     * The balance is a clamp, not the basis. A shopper who earned on a SECOND order has a balance
     * that could afford a bigger reversal of the first — and taking it would debit points the
     * second order granted, which nothing refunded. This is the case the `headroomOn()` arithmetic
     * exists for, and the only one in this file where the balance and the grant disagree.
     */
    public function test_the_remainder_is_the_orders_own_grant_and_not_the_shoppers_balance(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $shopper = (int) $f['shopper']->id;

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(120.0, LoyaltyProgramme::balanceFor($f['store_id'], $shopper));

        /* A SECOND, UNRELATED ORDER EARNS 100 — through the real earn path. */
        $this->earnOnASecondOrder($f, 100.0);

        $this->assertSame(220.0, LoyaltyProgramme::balanceFor($f['store_id'], $shopper));

        /* THE FIRST ORDER IS NOW REFUNDED IN FULL. It is owed its remaining 120 and no more. */
        $this->assertSame(
            120.0,
            LoyaltyProgramme::reverseForOrderId(
                (int) $f['order']->id,
                'This order was refunded',
                $f['store_id']
            ),
            'the reversal took a figure the first order never granted. The balance can afford 220; '
            . 'the grant is 280 and 160 of it has already gone back.'
        );

        $this->assertSame(
            100.0,
            LoyaltyProgramme::balanceFor($f['store_id'], $shopper),
            'the second order\'s points were taken for the first order\'s refund.'
        );
    }

    /**
     * A DIFFERENCE TOO SMALL TO BE WORTH A POINT MOVES NOTHING, EVEN AT AN EXTREME RATE.
     *
     * The guard is on the MONEY, not only on the resulting points: at 1,000 points per unit a
     * fifth of a cent would otherwise write a four-point movement into a money-adjacent ledger.
     */
    public function test_a_sub_epsilon_difference_moves_nothing(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        LoyaltyProgramme::saveFor($f['store_id'], (int) $f['merchant']->id, true, 1000.0, 0.01, 100, 50, 90);

        $this->assertSame(
            4.0,
            LoyaltyProgramme::forStore($f['store_id'])->pointsFor(0.004),
            'PREMISE FAILED: the rate did not take, so an unguarded limb would move nothing here '
            . 'anyway and this case would pass for the wrong reason.'
        );

        $this->assertSame(
            0.0,
            LoyaltyProgramme::reverseForExchangeDifference((int) $f['order']->id, 1, 0.004, $f['store_id']),
            'a fifth of a cent moved points.'
        );
        $this->assertSame([], $this->adjustmentsOn($f['store_id'], (int) $f['order']->id));
    }

    /*
     * =============================================================================================
     * Idempotency, and the three claims on one order
     * =============================================================================================
     */

    /** A SETTLEMENT RECORDED TWICE MOVES THE POINTS ONCE. */
    public function test_a_settlement_recorded_twice_moves_the_points_once(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $shopper = (int) $f['shopper']->id;

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $row = $this->exchangeRowFor((int) $f['order']->id);

        $this->assertSame(120.0, LoyaltyProgramme::balanceFor($f['store_id'], $shopper));

        /* THE SAME SETTLEMENT AGAIN, through the same entry point the service calls. There is no
           second public door to a refund settlement today -- the retry story needs a webhook this
           application does not have -- so the limb's own idempotency is what has to hold. */
        $this->assertSame(
            0.0,
            LoyaltyProgramme::reverseForExchangeDifference(
                (int) $f['order']->id,
                (int) $row->id,
                self::DIFFERENCE,
                $f['store_id']
            ),
            'a repeated settlement took points a second time.'
        );

        $this->assertSame(120.0, LoyaltyProgramme::balanceFor($f['store_id'], $shopper));
        $this->assertCount(1, $this->adjustmentsOn($f['store_id'], (int) $f['order']->id));
    }

    /**
     * A SECOND EXCHANGE ON THE SAME ORDER TAKES ITS OWN POINTS.
     *
     * The idempotency key is the EXCHANGE, not the order, and this is the case that says so. An
     * order-keyed guard — the obvious one, and the one `reverseForOrder()` used to apply — would
     * silently skip every exchange after the first.
     */
    public function test_a_second_exchange_on_the_same_order_takes_its_own_points(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $shopper = (int) $f['shopper']->id;

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $first = $this->exchangeRowFor((int) $f['order']->id);

        $this->assertSame(120.0, LoyaltyProgramme::balanceFor($f['store_id'], $shopper));

        /* A DIFFERENT EXCHANGE ID, 40.00 of difference, on the same order. */
        $this->assertSame(
            40.0,
            LoyaltyProgramme::reverseForExchangeDifference(
                (int) $f['order']->id,
                (int) $first->id + 1000,
                40.0,
                $f['store_id']
            ),
            'a second exchange on the same order took nothing. Its points are its own.'
        );

        $this->assertSame(80.0, LoyaltyProgramme::balanceFor($f['store_id'], $shopper));
        $this->assertCount(2, $this->adjustmentsOn($f['store_id'], (int) $f['order']->id));
    }

    /**
     * THE MARKER'S TERMINATOR. Exchange 1 is not mistaken for exchange 12.
     *
     * `exchangeReason()` ends with a full stop precisely because the shortfall note may follow it,
     * making the idempotency test a PREFIX test — and a prefix test on a bare number would read the
     * row written for exchange 12 as the row for exchange 1.
     */
    public function test_one_exchange_is_not_mistaken_for_another_whose_id_starts_the_same(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $orderId = (int) $f['order']->id;

        $this->assertSame(
            'Refund difference settled on exchange 1.',
            LoyaltyProgramme::exchangeReason(1),
            'the marker changed shape. Every stored row carries the old one, so a change here is a '
            . 'change to an idempotency key that is already in production data.'
        );
        $this->assertTrue(LoyaltyProgramme::isExchangeReversal(LoyaltyProgramme::exchangeReason(12)));
        $this->assertFalse(LoyaltyProgramme::isExchangeReversal('This order was refunded'));
        $this->assertFalse(LoyaltyProgramme::isExchangeReversal(null));

        /* The row for exchange 12 exists. Exchange 1 must still be able to take its own points. */
        LoyaltyLedger::observe(
            storeId: $f['store_id'],
            customerId: (int) $f['shopper']->id,
            kind: LoyaltyLedger::ADJUST,
            delta: -10.0,
            balanceBefore: self::EARNED,
            balanceAfter: 270.0,
            source: LoyaltyProgramme::SOURCE,
            orderId: $orderId,
            reason: LoyaltyProgramme::exchangeReason(12),
        );

        $this->assertSame(
            20.0,
            LoyaltyProgramme::reverseForExchangeDifference($orderId, 1, 20.0, $f['store_id']),
            'exchange 1 was refused because exchange 12 had already run. The terminator in the '
            . 'marker is what keeps those two apart.'
        );

        $this->assertSame(
            0.0,
            LoyaltyProgramme::reverseForExchangeDifference($orderId, 12, 20.0, $f['store_id']),
            'exchange 12 ran twice.'
        );

        $this->assertCount(2, $this->adjustmentsOn($f['store_id'], $orderId));
    }

    /**
     * A LATER FULL REFUND TAKES THE REST, AND NOT NOTHING.
     *
     * THIS IS THE CASE THAT JUSTIFIES CHANGING `reverseForOrder()`. Its idempotency used to be a
     * refusal — any adjusting row on the order and it took nothing — which was correct while a
     * reversal could only ever be the whole order. With a partial adjustment possible, that
     * refusal would have stranded 120 points on the balance of an order that was refunded in full.
     */
    public function test_a_later_full_refund_takes_the_rest_and_not_nothing(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $shopper = (int) $f['shopper']->id;

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(
            120.0,
            LoyaltyProgramme::balanceFor($f['store_id'], $shopper),
            'PREMISE FAILED: the exchange adjustment did not land, so "the rest" is the whole.'
        );

        $this->assertSame(
            120.0,
            LoyaltyProgramme::reverseForOrderId(
                (int) $f['order']->id,
                'This order was refunded',
                $f['store_id']
            ),
            'the full refund took nothing because the exchange had already taken part. The '
            . 'remainder is what it is owed.'
        );

        $this->assertSame(0.0, LoyaltyProgramme::balanceFor($f['store_id'], $shopper));

        $adjustments = $this->adjustmentsOn($f['store_id'], (int) $f['order']->id);

        $this->assertCount(2, $adjustments, 'both movements belong in the history, separately.');
        $this->assertSame(-160.0, (float) $adjustments[0]->points_delta);
        $this->assertSame(-120.0, (float) $adjustments[1]->points_delta);
        $this->assertSame('This order was refunded', (string) $adjustments[1]->reason);

        /* AND A THIRD CLAIM TAKES NOTHING: the order's grant is exhausted. */
        $this->assertSame(
            0.0,
            LoyaltyProgramme::reverseForOrderId((int) $f['order']->id, 'This order was refunded'),
            'a second full reversal took points that were no longer there. Idempotency became '
            . 'arithmetic, and arithmetic has to answer this case too.'
        );
        $this->assertCount(2, $this->adjustmentsOn($f['store_id'], (int) $f['order']->id));
    }

    /** AND THE OTHER ORDER: a full refund first leaves a settled exchange nothing to take. */
    public function test_an_exchange_after_a_full_refund_takes_nothing(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $shopper = (int) $f['shopper']->id;

        $this->assertSame(
            self::EARNED,
            LoyaltyProgramme::reverseForOrderId(
                (int) $f['order']->id,
                'This order was refunded',
                $f['store_id']
            ),
            'PREMISE FAILED: the full reversal took nothing, so there is no "already taken" state.'
        );

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(0.0, LoyaltyProgramme::balanceFor($f['store_id'], $shopper));
        $this->assertCount(
            1,
            $this->adjustmentsOn($f['store_id'], (int) $f['order']->id),
            'the exchange wrote a second adjusting row for points that had already gone back.'
        );
        $this->assertSame(
            OrderExchange::SETTLEMENT_SETTLED,
            (string) $this->exchangeRowFor((int) $f['order']->id)->settlement_state,
            'and the settlement still stands: the refund happened whatever the points did.'
        );
    }

    /*
     * =============================================================================================
     * Tenancy, and the two things a caller may not choose
     * =============================================================================================
     */

    /** A CALLER CANNOT AIM THE DEBIT AT ANOTHER STORE, AND CANNOT CHOOSE THE SHOPPER AT ALL. */
    public function test_a_caller_cannot_choose_the_store_or_the_shopper(): void
    {
        $parameters = array_map(
            fn (\ReflectionParameter $p) => $p->getName(),
            (new \ReflectionMethod(LoyaltyProgramme::class, 'reverseForExchangeDifference'))
                ->getParameters()
        );

        $this->assertSame(
            ['orderId', 'exchangeId', 'refunded', 'storeId'],
            $parameters,
            'THE SHOPPER IS NOT A PARAMETER, DELIBERATELY. This debits a person\'s balance; a '
            . 'caller that names whose balance is debited is the defect an independent review '
            . 'found in `ReferralRewards::reverseFor()`. The pair is derived from the order row.'
        );

        $f = $this->deliveredOrderThatPaidBothRewards();
        [, $otherStore] = $this->makeTenant();

        $this->assertSame(
            0.0,
            LoyaltyProgramme::reverseForExchangeDifference(
                (int) $f['order']->id,
                1,
                self::DIFFERENCE,
                (int) $otherStore->id
            ),
            'a caller claiming another store debited this store\'s shopper. The claim is COMPARED '
            . 'against the order\'s own store, not discarded: discarding it would turn an attempt '
            . 'to aim a debit at another tenant into a successful foreign debit.'
        );

        $this->assertSame(
            self::EARNED,
            LoyaltyProgramme::balanceFor($f['store_id'], (int) $f['shopper']->id),
            'the foreign claim moved points anyway.'
        );
        $this->assertSame([], $this->adjustmentsOn($f['store_id'], (int) $f['order']->id));

        /* THE CONTROL: no claim at all is not a refusal, which is the documented degradation path
           for a caller that does not know the store. */
        $this->assertSame(
            self::DIFFERENCE,
            LoyaltyProgramme::reverseForExchangeDifference((int) $f['order']->id, 1, self::DIFFERENCE),
            'INSTRUMENT FAILED: with no store claimed the reversal must still run off the order '
            . 'row, or the refusal above is not about the claim.'
        );
    }

    /** AN ORDER WITH NO SHOPPER MOVES NOTHING, AND THE SETTLEMENT STILL STANDS. */
    public function test_a_guest_order_moves_nothing(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        /* Raw, because `Order` is a cached model and this is a fixture mutation the production
           read (itself raw) must see. */
        DB::table('orders')->where('id', $f['order']->id)->update(['customer_id' => 0]);

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(
            OrderExchange::SETTLEMENT_SETTLED,
            (string) $this->exchangeRowFor((int) $f['order']->id)->settlement_state,
            'PREMISE FAILED: the settlement did not happen, so nothing was asked of the limb.'
        );
        $this->assertSame(
            [],
            $this->adjustmentsOn($f['store_id'], (int) $f['order']->id),
            'an adjusting row was written for an order with no shopper to debit.'
        );
    }

    /*
     * =============================================================================================
     * The catch — it cannot fail the settlement it runs inside
     * =============================================================================================
     */

    /**
     * THE SETTLEMENT STILL STANDS WHEN THE LEDGER WRITE FAILS.
     *
     * By the time this limb runs, a provider has moved a customer's money. Points bookkeeping must
     * never be able to roll that back or turn it into an error. Driven by making the ledger write
     * genuinely fail — the `reason` column the movement needs is renamed away — rather than by
     * mocking the programme, so the catch is the real one.
     */
    public function test_the_settlement_still_stands_when_the_ledger_write_fails(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        DB::statement('ALTER TABLE loyalty_point_transactions RENAME COLUMN reason TO reason_gone');

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $row = $this->exchangeRowFor((int) $f['order']->id);

        /* AND NOTHING IS REPORTED AS MOVED. Asserted on the return while the column is still
           missing, because the service discards it: a limb answering 160 for a row it could not
           write would put a figure on a merchant's screen that the table contradicts. */
        $this->assertSame(
            0.0,
            LoyaltyProgramme::reverseForExchangeDifference(
                (int) $f['order']->id,
                (int) $row->id + 1,
                self::DIFFERENCE,
                $f['store_id']
            ),
            'a movement that could not be written was reported as points taken back.'
        );

        $this->assertSame(
            OrderExchange::SETTLEMENT_SETTLED,
            (string) $row->settlement_state,
            'A FAILED POINTS WRITE FAILED THE SETTLEMENT. The refund has been paid; the platform '
            . 'must still record it.'
        );
        $this->assertSame(
            'stripe',
            (string) $row->settlement_rail,
            'the rail and the provider reference must still be stored.'
        );
        $this->assertNotNull($row->settlement_reference);

        DB::statement('ALTER TABLE loyalty_point_transactions RENAME COLUMN reason_gone TO reason');

        $this->assertSame(
            0.0,
            (float) DB::table('loyalty_point_transactions')
                ->where('order_id', $f['order']->id)
                ->where('kind', LoyaltyLedger::ADJUST)
                ->sum('points_delta'),
            'a movement that could not be written must not be reported as one.'
        );
    }

    /** AND THE SETTLEMENT STILL STANDS WHEN THE ORDER CANNOT BE READ AT ALL. */
    public function test_the_settlement_still_stands_when_the_order_cannot_be_read(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        [$state, , $reason] = $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'the exchange was refused: ' . $reason);

        $row = $this->exchangeRowFor((int) $f['order']->id);

        /*
         * THE WHOLE TABLE, NOT A COLUMN. A renamed COLUMN does not make this read throw on SQLite:
         * an unrecognised double-quoted identifier resolves as a STRING LITERAL there, which is how
         * an earlier version of this case passed while proving nothing (`CLAUDE.md` now records
         * it). The read is `select * from orders`, so the table itself has to go.
         */
        DB::statement('ALTER TABLE orders RENAME TO orders_unreadable');

        try {
            $this->assertSame(
                0.0,
                LoyaltyProgramme::reverseForExchangeDifference(
                    (int) $f['order']->id,
                    (int) $row->id + 1,
                    40.0,
                    $f['store_id']
                ),
                'an unreadable order must answer 0.0 rather than throwing into a settled refund.'
            );
        } finally {
            DB::statement('ALTER TABLE orders_unreadable RENAME TO orders');
        }
    }

    /**
     * A SECOND, UNRELATED PAID ORDER FOR THE SAME SHOPPER, EARNING THROUGH THE REAL PATH.
     *
     * Used by the two cases where the balance and one order's grant must DISAGREE — the only shape
     * in which the grant bound and the balance clamp can be told apart.
     */
    private function earnOnASecondOrder(array $f, float $total): int
    {
        $shopper = (int) $f['shopper']->id;

        $second = (int) DB::table('orders')->insertGetId([
            'store_id' => $f['store_id'],
            'customer_id' => $shopper,
            'delivered_status' => 1,
            'payment_type' => 'stripe',
            'payment_status' => 'Paid',
            'final_price' => $total,
            'product_json' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            $total,
            LoyaltyProgramme::earnForOrder($f['store_id'], $shopper, $second, $total),
            'PREMISE FAILED: the second order earned nothing, so the balance and this order\'s '
            . 'grant still agree and the case using this fixture is not testing the difference.'
        );

        return $second;
    }

    /*
     * =============================================================================================
     * The surfaces — a shopper and a merchant are told, in both languages
     * =============================================================================================
     */

    /** THE SHOPPER'S HISTORY CALLS IT AN EXCHANGE, NOT A REVERSAL — in English and in Arabic. */
    public function test_the_shoppers_history_names_the_exchange(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $movements = LoyaltyProgramme::historyFor($f['store_id'], (int) $f['shopper']->id);

        $this->assertNotSame([], $movements, 'PREMISE FAILED: the panel would render nothing.');

        $adjusting = array_values(array_filter(
            $movements,
            fn ($m) => (string) $m->kind === LoyaltyLedger::ADJUST
        ));

        $this->assertCount(1, $adjusting);
        $this->assertTrue(
            LoyaltyProgramme::isExchangeReversal($adjusting[0]->reason),
            'the panel reads this predicate to decide what to call the row. The reason column is '
            . 'machine English and is never printed.'
        );

        /* THE LABEL ITSELF, THROUGH THE TRANSLATOR, in both directions. */
        $rendered = [];

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $rendered[$locale] = __('Adjusted for an exchange');
        }

        app()->setLocale('en');

        $this->assertSame('Adjusted for an exchange', $rendered['en']);
        $this->assertNotSame(
            $rendered['en'],
            $rendered['ar'],
            'the Arabic for the exchange history label is missing, so an Arabic shopper reads '
            . 'English in the one column that explains why their points moved.'
        );
        $this->assertNotSame('', trim($rendered['ar']));
        $this->assertMatchesRegularExpression(
            '/\p{Arabic}/u',
            $rendered['ar'],
            'the Arabic entry contains no Arabic script.'
        );
    }

    /**
     * AND THE SHOPPER'S PANEL RENDERS IT — the page, not the predicate.
     *
     * A PREDICATE ASSERTION IS NOT A RENDERED PAGE, and this file's mutation roster measured the
     * difference: replacing the view's branch with `@elseif (false)` left
     * {@see test_the_shoppers_history_names_the_exchange} green, because that case asks the
     * programme and the catalogues rather than the storefront. This one drives the real page as the
     * shopper, so the row a person actually reads is what is asserted.
     *
     * `asAShopper()` AND NOT `actingAs(..., 'customers')`, per `CLAUDE.md`: making `customers` the
     * default guard hides the storefront's own store resolution.
     */
    public function test_the_shoppers_panel_renders_the_exchange_row(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        $this->settleTheRefundDifference($f, self::CHEAPER_REPLACEMENT);

        $this->app['auth']->forgetGuards();
        $this->actingAs($f['shopper'], 'customers');
        $this->app['auth']->shouldUse('web');

        $response = $this->get('/' . $f['store']->slug . '/my-account');

        $response->assertOk();
        $response->assertSee('Your points history');
        $response->assertSee('120.00');
        $response->assertSee('Adjusted for an exchange');
        $response->assertSee('Earned on an order');
        $response->assertSee(
            'Points are taken back if an order is cancelled, returned, refunded, stops being paid '
            . 'for, or if part of it is exchanged for something cheaper.',
            false
        );
    }

    /** THE MERCHANT'S SCREEN NAMES AN EXCHANGE AMONG THE CAUSES — in English and in Arabic. */
    public function test_the_merchant_screen_names_an_exchange_among_the_causes(): void
    {
        $causes = [
            'Points are taken back automatically if the order they came from is cancelled, returned, refunded, stops being paid for, or has part of it exchanged for something cheaper. A customer who has already spent them keeps the difference.',
            'Points taken back after a cancellation, a return, a refund, an exchange or an unpaid order: :points.',
            'Points are taken back if an order is cancelled, returned, refunded, stops being paid for, or if part of it is exchanged for something cheaper. Points never expire.',
        ];

        $merchant = file_get_contents(base_path('resources/views/marketing/loyalty/index.blade.php'));
        $shopper = file_get_contents(base_path('resources/views/front_end/pages/account.blade.php'));

        foreach ($causes as $i => $cause) {
            $this->assertStringContainsString(
                $cause,
                $i === 2 ? $shopper : $merchant,
                'a surface no longer states the exchange among the causes of a reversal. A '
                . 'merchant and a shopper who see "cancelled, returned, refunded" and then watch '
                . 'points move on an exchange have been told something untrue.'
            );

            foreach (['en', 'ar'] as $locale) {
                $catalogue = json_decode(
                    file_get_contents(base_path('resources/lang/' . $locale . '.json')),
                    true
                );

                $this->assertArrayHasKey(
                    $cause,
                    $catalogue,
                    'the ' . $locale . ' catalogue has no entry for a sentence the screens render, '
                    . 'so one language shows the raw key.'
                );
                $this->assertNotSame('', trim((string) $catalogue[$cause]));
            }
        }

        $arabic = json_decode(file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ($causes as $cause) {
            $this->assertNotSame(
                $cause,
                $arabic[$cause],
                'the Arabic entry is the English sentence, so the Arabic screen is untranslated.'
            );
        }

        $this->assertArrayHasKey('Adjusted for an exchange', $arabic);
        $this->assertNotSame('Adjusted for an exchange', $arabic['Adjusted for an exchange']);
    }
}
