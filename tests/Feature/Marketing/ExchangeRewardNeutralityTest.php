<?php

namespace Tests\Feature\Marketing;

use App\Models\AuditLog;
use App\Services\OrderExchange;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\BuildsARewardedDeliveredOrder;
use Tests\Support\StripsSourceComments;

/**
 * `MKT-006` / `RET-003` — RECORDING AN EXCHANGE MOVES NO REWARD, AND THIS FILE SAYS WHY THAT IS
 * RIGHT. SETTLING ITS REFUND DIFFERENCE DOES, AND THAT LIVES NEXT DOOR.
 * =================================================================================================
 *
 * **READ THIS FIRST, BECAUSE THE FILE'S SUBJECT NARROWED ON 2026-12-06.** It was written when
 * nothing in the reward path could see an exchange AT ALL, to answer whether that was a defect. The
 * answer had three parts, and the part that was a defect is now built: `GAP-964` and
 * {@see ExchangeDifferenceLoyaltyReversalTest} take loyalty points back when a provider genuinely
 * settles a refund-direction difference. What this file still owns is everything that must NOT
 * move — which is most of it, and which is now MORE load-bearing than before, because a reward limb
 * exists in that service and the next one could be attached anywhere.
 *
 * A cancellation, a return and a refund each take a reward back; the refund half was closed by
 * `LoyaltyReversalReachesTheRefundChainTest`. An exchange is a fourth event, and the three parts of
 * the answer were:
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE EXCHANGE SETTLEMENT ACTUALLY DOES TO THE MONEY — measured, not inferred
 * -------------------------------------------------------------------------------------------------
 *
 * Tokeniser census over `app/Services/OrderExchange.php`, comments stripped, asserted below in both
 * directions by {@see test_the_exchange_settlement_cannot_reach_any_reward_limb_and_here_is_why}:
 *
 *   `table('orders')`   **0**   `Order::`  **0**   — nothing writes the delivered order
 *   `order_refunds`     **2**, both READS            — no refund row is ever created
 *   `event(` / `dispatch(`  **0**                    — no event seam
 *   `order_exchanges` written by raw `DB::table`     — no model, so no Eloquent observer
 *
 * That is deliberate and is the owner's `J41`: *"Do not reopen the delivered order"*, because
 * `orders.final_price` is read as revenue by eight separate consumers and a second order or an
 * altered total would inflate every one of them. The money moves on a SEPARATE rail — the refund
 * direction through `RefundDriverRegistry` against the original capture, the collect direction
 * through `exchange_payment_requests` (`J330`) — and the only record of settlement is
 * `order_exchanges.settlement_state`.
 *
 * **AND THE AMOUNT IS SIGNED THE WAY THE ENGINE NEEDS, NOT THE WAY A READER EXPECTS.**
 * `difference` is `(quoted + replacement shipping) - (credit + shipping credit)`, so it is
 * **NEGATIVE when the merchant owes the customer**, and `settleRefundDifference()` takes `abs()` of
 * it. This file's first draft asserted the opposite and measured -160.00. It is recorded because a
 * points adjustment built on the unsigned figure would move a shopper's balance the wrong way —
 * which is a defect no status assertion anywhere would catch.
 *
 * **SO ALL FOUR REWARD LIMBS ARE STRUCTURALLY UNREACHABLE FROM AN EXCHANGE**, and that is the first
 * thing this file pins: not as a census, but by driving a real exchange through
 * `OrderExchange::record()` over an order that has ALREADY earned points and ALREADY paid a
 * commission, and reading both afterwards.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE THAT IS THE RIGHT ANSWER: THE REFERRAL COMMISSION, AND A COLLECTED DIFFERENCE
 * -------------------------------------------------------------------------------------------------
 *
 * **THE COMMISSION IS VALUE-NEUTRAL UNDER AN EXCHANGE AND MUST NOT MOVE.** It is one reward per
 * ORDER for having introduced a customer who bought, and after an exchange that customer still
 * bought: the goods were swapped, the order stands, and the referrer did nothing to undo.
 * `MKT-006` reverses *"on cancellation and refund"* — neither has happened to the order.
 *
 * **A COLLECTED DIFFERENCE GRANTS NO ADDITIONAL POINTS, and that is a decision recorded here rather
 * than an omission.** When the replacement costs more, the shopper pays the difference and it would
 * be arguable that they have spent more. They earn nothing further, for three reasons in order of
 * weight: `MKT-005` earns ONE idempotent ledger row per order (`alreadyEarned()` refuses a second
 * by construction, which {@see test_a_collected_difference_grants_no_further_points} drives); a
 * fresh award is a GRANT and `MKT-006` speaks only of reversal, so awarding here would be inventing
 * a reward rule rather than applying one; and the collected difference is money for a *replacement*
 * item, which the merchant's points-per-unit-spent rule was never told to price. A merchant who
 * wants it can lower the threshold or raise the rate; nothing here is irreversible.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE IT IS **NOT** THE RIGHT ANSWER, AND THE EXACT MISSING PIECE
 * -------------------------------------------------------------------------------------------------
 *
 * **THE REFUND DIRECTION IS A REAL GAP.** When the replacement costs less, money genuinely goes
 * back to the shopper for goods they returned — which is *"refund"* in `MKT-006`'s own word — while
 * the points earned on the original value stay on their balance in full.
 *
 * **AND UNLIKE THE COMMISSION, THE CORRECT FIGURE IS NOT AN INVENTED PROPORTION.** This is the
 * distinction that matters, because `J37` forbids inventing a monetary share and `J381` is open for
 * exactly that reason on the commission: the referral log holds ONE commission per order with no
 * per-line basis, so any share of it would be made up. Loyalty is different — the points were
 * earned as `pointsPerUnit × value`, a LINEAR function of the money, so the points answering to a
 * known refunded amount are `LoyaltyProgramme::pointsFor($difference)` evaluated by the merchant's
 * own stored rule. Nothing is apportioned. A bound is still needed (the rate can have changed since
 * the order earned, so the adjustment must not exceed what that order actually earned), and that is
 * the same shape as the clamp `reverseForOrder()` already applies at the balance.
 *
 * **WHAT WAS MISSING WAS A SEAM, NOT A RULE AND NOT A FIGURE — AND IT IS NOW BUILT (`GAP-964`).**
 * The figure was already computed and stored; {@see test_the_figure_a_points_adjustment_would_need_is_already_stored}
 * still asserts every column of it, because the limb now reads those columns and a change to any of
 * them is a change to a money path. **THE ATTACHMENT POINT THIS FILE ORIGINALLY NAMED WAS WRONG,
 * and the correction is kept here because it is the useful part:** it said
 * `OrderExchange::storeSettlement()`, which is the SHARED writer — no direction, no difference and
 * no order id in its signature, serving `SETTLEMENT_NOT_REQUIRED`, `SETTLEMENT_AWAITING_PROVIDER`
 * and `SETTLEMENT_REFUND_REJECTED` as well as settled, so a limb there OVER-fires on three states
 * where no money moved; and the collect-settled path writes its own guarded update without going
 * through it, so it would UNDER-fire as well. The one expression meaning *refund direction,
 * genuinely settled, and nothing else* is `settleRefundDifference()`'s `isGenuineSettlement()` arm,
 * and that is where the one statement went. `order_exchanges` still has no model and the service
 * still dispatches no event — both asserted below, and both still the right shape.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE CASE THAT EARNS THIS FILE'S KEEP: A LATENT OVER-REVERSAL
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderRefundObserver` now reverses the WHOLE order's points when an `order_refunds` row reaches
 * `STATE_REFUNDED`. An exchange difference is PARTIAL by definition. So if a future change routes
 * the exchange refund direction through `order_refunds` — the obvious-looking simplification, since
 * that is the platform's other refund record — a 10.00 difference on a 280.00 order would take back
 * every point the order earned, silently and for every store.
 * {@see test_an_exchange_writes_no_refund_row_so_the_refund_reversal_cannot_over_fire} fails on that
 * change rather than letting it ship, which is the whole reason this file is in the reward suite
 * and not in the exchange suite.
 */
final class ExchangeRewardNeutralityTest extends SecurityTestCase
{
    use BuildsARewardedDeliveredOrder;
    use RefreshDatabase;
    use StripsSourceComments;

    private const SERVICE = 'app/Services/OrderExchange.php';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('loyalty_point_transactions');

        $this->assertTrue(
            Schema::hasTable(OrderExchange::TABLE),
            'PREMISE FAILED: the ' . OrderExchange::TABLE . ' migration has not run, so every '
            . 'exchange below is refused before it starts and every "the reward did not move" '
            . 'assertion is satisfied by an exchange that never happened.'
        );
    }

    /*
     * =============================================================================================
     * Driving a real exchange over an order that has already paid both rewards
     * =============================================================================================
     */

    /**
     * NO REWARD MOVES WHEN AN EXCHANGE IS RECORDED — driven, with both rewards proved present first.
     *
     * The premise assertions are the instrument here. "The commission is unchanged" and "the points
     * are unchanged" are both satisfied by a fixture that never granted either, which is the
     * vacuous reading this project keeps finding; so each is asserted to be non-zero BEFORE the
     * exchange and compared with its own earlier value afterwards.
     */
    public function test_recording_an_exchange_moves_no_reward_at_all(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        $pointsBefore = LoyaltyProgramme::balanceFor($f['store_id'], (int) $f['shopper']->id);
        $commissionBefore = $this->commissionOf($f['referrer']);
        $orderBefore = $this->rawOrder((int) $f['order']->id);

        $this->assertSame(280.0, $pointsBefore, 'PREMISE FAILED: the order earned no points.');
        $this->assertSame(28.0, $commissionBefore, 'PREMISE FAILED: no commission was granted.');

        [$state, , $reason] = $this->recordExchange($f, '80.00');

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'the exchange was refused: ' . $reason);

        $this->assertSame(
            $pointsBefore,
            LoyaltyProgramme::balanceFor($f['store_id'], (int) $f['shopper']->id),
            'RECORDING an exchange moved the loyalty balance. `GAP-964`\'s limb answers to a '
            . 'provider\'s genuine settlement, and no driver is registered in this case, so the '
            . 'refund rail cannot settle at all: a movement here means a limb fires on the ROW '
            . 'rather than on the money — or the exchange has started writing `orders` or '
            . '`order_refunds`. See ExchangeDifferenceLoyaltyReversalTest for the settled case.'
        );

        $this->assertSame(
            [],
            DB::table('loyalty_point_transactions')
                ->where('store_id', $f['store_id'])
                ->where('kind', LoyaltyLedger::ADJUST)
                ->get()
                ->all(),
            'an exchange wrote a loyalty reversal row.'
        );

        $this->assertSame(
            $commissionBefore,
            $this->commissionOf($f['referrer']),
            'an exchange moved the referral commission. The commission is one reward per ORDER for '
            . 'introducing a customer who bought, and after an exchange that customer still '
            . 'bought: the goods were swapped and the order stands.'
        );

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists(),
            'an exchange recorded a commission reversal.'
        );

        $this->assertSame(
            $orderBefore,
            $this->rawOrder((int) $f['order']->id),
            'the delivered order changed. `J41` forbids reopening it, and the reward limbs on '
            . '`OrderObserver` watch two of its columns — so a write here is both a ruling '
            . 'violation and a reward event nobody designed.'
        );
    }

    /**
     * THE LATENT OVER-REVERSAL. An exchange must write no `order_refunds` row.
     *
     * `OrderRefundObserver` reverses the WHOLE order's points on `STATE_REFUNDED`, and an exchange
     * difference is partial by definition. Routing the exchange refund through `order_refunds` is
     * the obvious-looking simplification — it is the platform's other refund record — and it would
     * take every point a 280.00 order earned for a 10.00 difference, silently, for every store.
     *
     * BOTH LEGS OF THE EXCHANGE ARE DRIVEN, because the refund direction is the one that would
     * plausibly acquire such a row and the collect direction is the control.
     */
    public function test_an_exchange_writes_no_refund_row_so_the_refund_reversal_cannot_over_fire(): void
    {
        /*
         * ALL THREE DIRECTIONS, and the prices are chosen against the engine's own credit rather
         * than guessed: the returned line's entitlement on this fixture is 200.00, so 40.00 is the
         * refund direction, 200.00 is `even` and 260.00 is the collect direction. A first draft
         * called 200.00 "collect" and the engine answered `even`, which is the measurement behind
         * these three numbers.
         */
        foreach ([
            '40.00' => 'refund direction',
            '200.00' => 'even direction',
            '260.00' => 'collect direction',
        ] as $price => $leg) {
            $f = $this->deliveredOrderThatPaidBothRewards();

            [$state, , $reason] = $this->recordExchange($f, (string) $price);

            $this->assertSame(
                OrderExchange::EXCHANGED,
                $state,
                'the ' . $leg . ' exchange was refused: ' . $reason
            );

            $this->assertSame(
                0,
                DB::table('order_refunds')->where('order_id', $f['order']->id)->count(),
                'the ' . $leg . ' of an exchange created an `order_refunds` row. '
                . '`OrderRefundObserver` reverses the WHOLE order\'s points when such a row '
                . 'reaches `STATE_REFUNDED`, and an exchange difference is PARTIAL — so this '
                . 'would take back every point the order earned for a fraction of its value. If '
                . 'the exchange must now record a refund row, the loyalty and referral limbs on '
                . 'that observer need a predicate that can tell an exchange difference from a '
                . 'whole-order refund BEFORE this is allowed to pass.'
            );
        }
    }

    /** A COLLECTED DIFFERENCE GRANTS NO FURTHER POINTS — the decision, and the mechanism behind it. */
    public function test_a_collected_difference_grants_no_further_points(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        [$state, , $reason] = $this->recordExchange($f, '260.00');

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'the exchange was refused: ' . $reason);

        $row = DB::table(OrderExchange::TABLE)
            ->where('original_order_id', $f['order']->id)
            ->first();

        $this->assertNotNull($row);

        $this->assertSame(
            OrderExchange::DIRECTION_COLLECT,
            (string) $row->direction,
            'PREMISE FAILED: this leg must be the one where the customer OWES, or it is not '
            . 'measuring the collect direction at all.'
        );

        $this->assertCount(
            1,
            DB::table('loyalty_point_transactions')
                ->where('store_id', $f['store_id'])
                ->where('kind', LoyaltyLedger::EARN)
                ->get()
                ->all(),
            'a collected difference awarded a second earn row. One idempotent row per order is '
            . '`MKT-005`\'s rule and a fresh award would be inventing a reward rule, not applying '
            . 'one — `MKT-006` speaks only of reversal.'
        );

        $this->assertTrue(
            LoyaltyProgramme::alreadyEarned($f['store_id'], (int) $f['order']->id),
            'the refusal of a second award must be structural rather than incidental: '
            . '`alreadyEarned()` is what makes it so, and it is asserted here so that a change '
            . 'making the earn path non-idempotent reddens beside the decision it would break.'
        );
    }

    /*
     * =============================================================================================
     * Why it cannot reach a limb — the reasons, so the behaviour above cannot change silently
     * =============================================================================================
     */

    /**
     * THE CENSUS, IN BOTH DIRECTIONS, over comment-stripped source.
     *
     * The behaviour cases above would still pass if the exchange acquired an `orders` write that
     * happened to leave the reward columns alone, or an event nothing listens to YET. These are the
     * four structural facts the neutrality rests on, each with a positive control so an empty read
     * cannot satisfy the assertion.
     */
    public function test_the_exchange_settlement_cannot_reach_any_reward_limb_and_here_is_why(): void
    {
        $source = $this->sourceWithoutComments(base_path(self::SERVICE));

        $this->assertNotSame('', $source, 'PREMISE FAILED: the service source could not be read.');

        $this->assertStringContainsString(
            "DB::table(self::TABLE)",
            $source,
            'PREMISE FAILED: the service no longer writes `order_exchanges` through the query '
            . 'builder, so this census is measuring a file that has been restructured and every '
            . 'absence below is an absence in the wrong place.'
        );

        $this->assertSame(
            0,
            substr_count($source, "table('orders')") + substr_count($source, 'Order::'),
            'the exchange service now reaches the `orders` table. `J41` forbids reopening the '
            . 'delivered order, AND both loyalty limbs plus both referral limbs on `OrderObserver` '
            . 'fire on an `orders` write — so this is a reward event as well as a ruling '
            . 'violation. Re-measure which columns move before deciding what the rewards owe.'
        );

        $this->assertSame(
            0,
            substr_count($source, 'event(') + substr_count($source, 'dispatch('),
            'the exchange service now dispatches something. `GAP-964` attached the loyalty limb '
            . 'as a direct CALL inside `settleRefundDifference()`\'s genuine-settlement arm, which '
            . 'is the only expression in this file meaning "refund direction, settled, and nothing '
            . 'else". An EVENT is a different shape: every listener fires for every state the '
            . 'dispatch site reaches, so whoever added one has to say which states, and the reward '
            . 'limbs must be re-read in the same change.'
        );

        /*
         * `order_refunds` IS READ AND MUST NOT BE WRITTEN, which is a sharper claim than its
         * absence: the service legitimately counts existing refund rows against the credit
         * (`REFUSED_REFUND_IN_FLIGHT`), so a bare occurrence census would have to allow them and
         * would then allow an insert too. Statement-shaped instead.
         */
        foreach (["->insert(", "->insertGetId(", "->updateOrInsert("] as $write) {
            foreach (explode(';', $source) as $statement) {
                if (str_contains($statement, "order_refunds") && str_contains($statement, $write)) {
                    $this->fail(
                        'the exchange service now writes `order_refunds` ("' . $write . '"). See '
                        . 'test_an_exchange_writes_no_refund_row_so_the_refund_reversal_cannot_over_fire: '
                        . 'the loyalty reversal on that observer takes the WHOLE order\'s points.'
                    );
                }
            }
        }

        $this->assertFileDoesNotExist(
            base_path('app/Models/OrderExchange.php'),
            'an `OrderExchange` model now exists, so there IS an observer seam and the missing '
            . 'half this file names can be built. Note `CLAUDE.md`\'s standing cost first: a new '
            . 'file in `app/Models/` requires an edit to the caching census paragraph.'
        );
    }

    /**
     * THE FIGURE THE POINTS ADJUSTMENT READS IS STORED, AND EVERY COLUMN OF IT IS ASSERTED.
     *
     * Written when the adjustment did not exist, to prove the gap was a seam rather than missing
     * data. It is kept now that `GAP-964` is built, with a sharper purpose: these five columns are
     * a money path's inputs, and a change to any of them changes what a shopper's balance does.
     */
    public function test_the_figure_a_points_adjustment_would_need_is_already_stored(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();

        [$state, , $reason] = $this->recordExchange($f, '40.00');

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'the exchange was refused: ' . $reason);

        $row = DB::table(OrderExchange::TABLE)
            ->where('original_order_id', $f['order']->id)
            ->first();

        $this->assertNotNull($row);

        $this->assertSame(
            OrderExchange::DIRECTION_REFUND,
            (string) $row->direction,
            'PREMISE FAILED: a cheaper replacement must put the difference in the direction where '
            . 'the merchant owes the customer, or this case is not about the gap it names.'
        );

        foreach (['store_id', 'original_order_id', 'difference', 'direction', 'settlement_state'] as $column) {
            $this->assertTrue(
                Schema::hasColumn(OrderExchange::TABLE, $column),
                sprintf(
                    'the exchange row no longer carries `%s`. A loyalty adjustment for a settled '
                    . 'refund-direction difference needs the store, the original order and the '
                    . 'amount; this assertion exists so the claim "the figure is already there, '
                    . 'only the seam is missing" cannot decay into prose.',
                    $column
                )
            );
        }

        /*
         * THE SIGN CONVENTION IS THE ENGINE'S AND IS MEASURED, NOT ASSUMED. `difference` is
         * `(quoted + replacement shipping) - (credit + shipping credit)`, so it is **NEGATIVE when
         * the merchant owes the customer** and `settleRefundDifference()` is handed `abs()` of it.
         * A first draft of this case asserted it was positive and read -160.00, which is why the
         * convention is written down here rather than left to the next reader to rediscover: a
         * points adjustment built on the unsigned figure would move the balance the wrong way.
         */
        $this->assertLessThan(
            0.0,
            (float) $row->difference,
            'the stored difference is no longer negative in the refund direction, so either the '
            . 'sign convention has changed or this leg is not the refund direction. A points '
            . 'adjustment reading this column would move the balance the wrong way.'
        );

        $refunded = abs((float) $row->difference);

        $this->assertGreaterThan(
            0.0,
            $refunded,
            'the stored difference is zero, which would make the gap unmeasurable.'
        );

        /*
         * AND THE ARITHMETIC OF THE ADJUSTMENT IS AVAILABLE TODAY, which is the second half of
         * "only the seam is missing": the points answering to that amount come from the merchant's
         * own stored rule, linear and unapportioned, which is exactly why this is NOT `J381`.
         */
        $wouldAdjust = LoyaltyProgramme::forStore($f['store_id'])->pointsFor($refunded);

        $this->assertGreaterThan(
            0.0,
            $wouldAdjust,
            'the programme answers no points for the stored difference, so even with a seam there '
            . 'would be nothing to move. Re-read `pointsFor()` before believing the gap.'
        );

        $this->assertLessThanOrEqual(
            LoyaltyProgramme::balanceFor($f['store_id'], (int) $f['shopper']->id),
            $wouldAdjust,
            'the adjustment this fixture would make exceeds the balance it would come from. The '
            . 'bound named in this file\'s docblock (never more than the order earned) is not '
            . 'optional, and a fixture where it already binds is the wrong one to reason from.'
        );
    }

}
