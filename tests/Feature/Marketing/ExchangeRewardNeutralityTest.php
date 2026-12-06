<?php

namespace Tests\Feature\Marketing;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `MKT-006` / `RET-003` — AN EXCHANGE IS THE THIRD WAY AN ORDER'S MONEY MOVES, AND NO REWARD LIMB
 * WATCHES IT. THIS FILE SAYS WHY THAT IS CURRENTLY RIGHT, AND EXACTLY WHERE IT IS NOT.
 * =================================================================================================
 *
 * A cancellation, a return and a refund each take a reward back; the refund half was closed by
 * `LoyaltyReversalReachesTheRefundChainTest`. **An exchange is a fourth event and nothing in the
 * reward path can see it.** This file was written to answer whether that is a defect, by reading the
 * settlement rather than guessing, and the answer has three parts.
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
 * **WHAT IS MISSING IS A SEAM, NOT A RULE AND NOT A FIGURE.** The figure is already computed and
 * stored — {@see test_the_figure_a_points_adjustment_would_need_is_already_stored} asserts every
 * column of it, so the gap cannot be mistaken for missing data. There is simply nowhere a reward
 * limb may attach: `order_exchanges` has no model (and `CLAUDE.md` forbids this workstream adding
 * one), the service dispatches no event, and the only call sites are inside
 * `app/Services/OrderExchange.php`, which another workstream owns. **The one-line seam that would
 * close it is an event — or a direct call — at the point `OrderExchange::storeSettlement()` writes
 * `SETTLEMENT_SETTLED` for `DIRECTION_REFUND`**, carrying the store, the original order id and the
 * settled `difference`. Given that, the limb is `LoyaltyProgramme`-side and small.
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
            'an exchange moved the loyalty balance. Nothing in the exchange settlement can reach a '
            . 'reward limb, so a movement here means a limb was added without this file being '
            . 'read — or the exchange has started writing `orders` or `order_refunds`.'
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
            'the exchange service now dispatches something. That is the seam this file names as '
            . 'missing, so this is good news rather than a regression — but the reward limbs must '
            . 'be considered in the same change, because a settled refund-direction difference is '
            . 'the event the loyalty adjustment has been waiting for.'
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

    /** THE FIGURE A POINTS ADJUSTMENT WOULD NEED IS ALREADY STORED, so the gap is a seam only. */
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

    /*
     * =============================================================================================
     * Fixture — the J41 delivered order, plus the two rewards it has already paid
     * =============================================================================================
     */

    /**
     * A DELIVERED, PAID order with one line returned, whose shopper has EARNED POINTS and whose
     * referrer has been PAID A COMMISSION.
     *
     * The order shape is `J41OrderExchangeTest::delivered()`'s, because that is the shape the
     * exchange engine is known to accept and a fixture of my own would be a second answer to
     * "what does a recordable exchange look like": two lines so the return stays PARTIAL (a
     * one-line view is a whole-order return and the engine then adds shipping and tax), 200.00
     * returned, 50.00 untouched, 20.00 delivery, 10.00 tax, `final_price` 280.00 and a
     * `store_order_financials` row carrying the paid-amount bound.
     *
     * @return array{merchant: User, store_id: int, order: Order, returned: Product, replacement: Product, shopper: Customer, referrer: Customer}
     */
    private function deliveredOrderThatPaidBothRewards(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = User::find($merchant->id);
        $this->grantPermission($merchant, 'Manage Order');

        $storeId = (int) $store->id;

        $returned = $this->product($storeId, (int) $merchant->id, 'Returned scarf', 100, 7);
        $replacement = $this->product($storeId, (int) $merchant->id, 'Replacement scarf', 130, 5);
        $other = $this->product($storeId, (int) $merchant->id, 'Untouched hat', 50, 7);

        $referrerCode = random_int(100000, 999999);
        $referrer = $this->customer($storeId, $referrerCode, 0);
        $shopper = $this->customer($storeId, random_int(100000, 999999), $referrerCode);

        $order = new Order();
        $order->store_id = $storeId;
        $order->customer_id = $shopper->id;
        $order->delivered_status = 1;
        $order->payment_type = 'stripe';
        $order->payment_status = 'Paid';
        $order->delivery_price = 20;
        $order->tax_price = 10;
        $order->final_price = 280;
        $order->product_json = json_encode([
            [
                'product_id' => $returned->id, 'variant_id' => 0, 'qty' => 2,
                'final_price' => 200, 'name' => 'Returned scarf', 'return' => 1,
            ],
            [
                'product_id' => $other->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 50, 'name' => 'Untouched hat',
            ],
        ]);
        $order->save();

        $this->assertTrue(
            Schema::hasTable('store_order_financials'),
            'PREMISE FAILED: the GATE F ledger table is missing, so the entitlement bound falls '
            . 'back to `orders.final_price` and the exchange credit measures a different arm.'
        );

        DB::table('store_order_financials')->updateOrInsert(['order_id' => $order->id], [
            'paid_amount' => 280,
            'customer_total' => 280,
            'currency_code' => 'USD',
            'payment_status' => 'paid',
            'updated_at' => now(),
        ]);

        /* THE TWO REWARDS, GRANTED THROUGH THE REAL SERVICES so that "it did not move" is a
           statement about a reward that exists. */
        DB::table('affiliate_settings')->insertOrIgnore([
            'percentage' => 10, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
            'store_id' => $storeId, 'created_by' => $merchant->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(
            28.0,
            ReferralRewards::grantFor(
                DB::table('orders')->where('id', $order->id)->first(),
                $shopper
            ),
            'PREMISE FAILED: no commission was granted, so every "the commission did not move" '
            . 'assertion is satisfied by a balance that was always zero.'
        );

        LoyaltyProgramme::saveFor($storeId, (int) $merchant->id, true, 1.0, 0.01, 100, 50, 90);

        $this->assertSame(
            280.0,
            LoyaltyProgramme::earnForOrder($storeId, (int) $shopper->id, (int) $order->id, 280.0),
            'PREMISE FAILED: the order earned no points.'
        );

        /*
         * THE MERCHANT IS SIGNED IN ON THE `web` GUARD. `OrderPolicy::allow()` falls through to
         * `sameStore()`, which reads `getCurrentStore()` — the DEFAULT guard — so a direct-call
         * test with nobody signed in has every exchange refused as `not_authorised`.
         * `J41OrderExchangeTest`'s own fixture records measuring exactly that.
         */
        $merchant->current_store = $storeId;
        $merchant->save();
        $this->actingAs($merchant->fresh());

        return [
            'merchant' => $merchant->fresh(),
            'store_id' => $storeId,
            'order' => $order,
            'returned' => $returned,
            'replacement' => $replacement,
            'shopper' => $shopper,
            'referrer' => $referrer,
        ];
    }

    /** @return array{0: string, 1: mixed, 2: string|null} */
    private function recordExchange(array $f, string $replacementPrice): array
    {
        return OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => $replacementPrice,
            'units' => 2,
        ], $f['merchant']);
    }

    private function customer(int $storeId, int $code, int $usedCode): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'exch-' . uniqid('', true) . '@example.test',
            'password' => 'x',
            'store_id' => $storeId,
            'created_by' => 1,
            'status' => 1,
            'affiliate_code' => $code,
            'used_affiliate_code' => $usedCode,
            'commission_amount' => 0,
        ]);
    }

    private function product(int $storeId, int $createdBy, string $name, $price, int $stock): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => $price,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => $stock,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => \App\Support\Commerce\BackorderPolicy::NOT_ALLOW,
            'store_id' => $storeId,
            'created_by' => $createdBy,
        ]);
    }

    private function commissionOf(Customer $customer): float
    {
        return (float) DB::table('customers')->where('id', $customer->id)->value('commission_amount');
    }

    /** The whole row, so a column this file does not know about is compared too. */
    private function rawOrder(int $orderId): array
    {
        return (array) DB::table('orders')->where('id', $orderId)->first();
    }
}
