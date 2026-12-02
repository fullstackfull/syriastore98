<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\FulfilmentStateMachine as SM;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `H4` — THE PENDING WAYPOINT THAT RESTOCKED GOODS IN TRANSIT. BOTH INTEGER DOORS.
 * =================================================================================================
 *
 * OWNER RULING `H4`, verbatim:
 *
 *     "Refuse invalid status targets and preserve backward-compatible legitimate integrations.
 *      Verify state-transition integrity and independent financial/security review."
 *
 * and `J57`'s second sentence, which names this half: *"Prevent inappropriate wallet credit **and
 * stock restocking for goods still in transit**."*
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WAS OPEN, QUOTED FROM THE CODE THAT RECORDED IT
 * -------------------------------------------------------------------------------------------------
 * `FulfilmentStateMachine::FORWARD_ONLY`'s docblock had already measured it and left it as an owner
 * question rather than taking it:
 *
 *     "`6 (SHIPPED) -> 0 -> 2 (CANCELLED)` LANDS. Hop 1 is permitted -- 6 is not forward-only and
 *      `cancel` is not the word asked about -- and hop 2 is permitted because `PERMITTED[PENDING]`
 *      holds `cancel`. So a cancel is reachable out of every in-flight state, restoring stock for
 *      goods IN TRANSIT and reversing the merchant's wallet entitlement, while the one-step
 *      `6 -> 2` is refused by `MESSAGE_CANCEL_REFUSED`. On the courier webhook that principal is a
 *      THIRD PARTY: whoever holds the merchant's `deliverysyria_secret`."
 *
 * The two `case 2` arms restock unconditionally once the old status is Pending, and the admin
 * door's own comment says *"The guard above means this only ever runs from Pending"* — true, and
 * defeated by a waypoint that makes the old status genuinely Pending.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS FILE MEASURES
 * -------------------------------------------------------------------------------------------------
 *   - the FIVE from-states the register names — 4 Confirmed, 5 Picked Up, 6 Shipped, 7 Partially
 *     Paid, 8 Pre Order — on BOTH doors, one by one, as a one-hop `-> 0` and as the two-hop
 *     `-> 0 -> 2` that was the exploit;
 *   - the GOODS, through a real product with a real `product_json` line, because a status
 *     assertion alone would not notice a restock;
 *   - and a wall of controls, because every refusal here must be the TARGET rule and not the
 *     fixture, the validator, the credential or an unrelated guard.
 *
 * `1` (Delivered), `2` (Cancelled) and `3` (Return) are **not** in scope: `FORWARD_ONLY` closed the
 * first on decision `H2` and `refusalForLeaving()` closes the other two. They are driven here as
 * controls so a reader can see which rule answers for which row.
 *
 * -------------------------------------------------------------------------------------------------
 *  BACKWARD COMPATIBILITY IS ASSERTED AND NOT CLAIMED
 * -------------------------------------------------------------------------------------------------
 * The shipped Flutter admin app offers `[0, 1, 2, 3, 4, 5, 6]` as delivery-status write targets
 * (`payment_status_bottom_sheet.dart`, `const statusIds`), and it fills `delivered_status` with the
 * order's own stored value on a payment-only change. So the two requests a real client makes that
 * this change could have broken are (a) an ECHO of `0` on a Pending order — the commonest request
 * that endpoint receives — and (b) the ordinary forward progression. Both are driven below.
 *
 * @see \App\Support\Orders\FulfilmentStateMachine::UNWRITABLE_TARGETS
 * @see \App\Support\Orders\FulfilmentStateMachine::refusalForTargetState()
 * @see \Tests\Feature\Security\DeliverySyriaOrderTransitionTest  the webhook's other transitions
 * @see \Tests\Feature\Commerce\ApiOrderStatusTransitionTest      the admin door's other transitions
 */
final class InTransitCancelWaypointTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const WEBHOOK = '/api/delivery-syria/orders/update-status';

    private const SECRET = 'h4-courier-secret-not-a-real-credential';

    /** The five from-states `FORWARD_ONLY`'s docblock names as still open. */
    private const IN_FLIGHT = [
        SM::STATE_CONFIRMED,
        SM::STATE_PICKED_UP,
        SM::STATE_SHIPPED,
        SM::STATE_PARTIALLY_PAID,
        SM::STATE_PRE_ORDER,
    ];

    private User $merchant;

    private Store $store;

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // The courier secret lives on the row that CREATED the store: `DeliverySyriaCredential`
        // matches `users.deliverysyria_secret` and then joins `stores.created_by`.
        $this->merchant = $this->makeMerchant(['deliverysyria_secret' => self::SECRET]);
        $this->store = $this->makeStore($this->merchant);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();
        $this->merchant = $this->merchant->fresh();
        $this->grantPermission(User::find($this->merchant->id), 'Manage Order');
        $this->merchant = User::find($this->merchant->id);
    }

    // =============================================================================================
    //  PREMISES — every refusal below is vacuous without these
    // =============================================================================================

    /**
     * PREMISE: the two doors are reachable and a LEGITIMATE transition still lands on each.
     *
     * Without this, "the row did not move" is satisfied by a 403, a 404, a dead credential or a
     * validator — the first three of the skill's seventeen.
     */
    #[Test]
    public function test_premise_a_legitimate_forward_transition_still_lands_on_both_doors(): void
    {
        $viaWebhook = $this->orderAt(SM::STATE_CONFIRMED);
        $this->pushWebhook($viaWebhook, SM::STATE_SHIPPED)->assertOk();
        $this->assertSame(SM::STATE_SHIPPED, $this->statusOf($viaWebhook),
            'PREMISE: the webhook can no longer move a confirmed order to shipped. The target rule '
            . 'is too wide — it must speak only about PENDING as a target.');

        $viaAdmin = $this->orderAt(SM::STATE_CONFIRMED);
        $this->pushAdmin($viaAdmin, SM::STATE_SHIPPED)->assertOk()->assertJson(['success' => true]);
        $this->assertSame(SM::STATE_SHIPPED, $this->statusOf($viaAdmin),
            'PREMISE: the admin door can no longer move a confirmed order to shipped.');
    }

    /**
     * PREMISE: a cancel FROM PENDING still lands and still restocks, on both doors.
     *
     * This is the behaviour the fix must not touch, and it is also what makes the two-hop cases
     * below meaningful: the second hop is refused because the FIRST one no longer happens, not
     * because cancelling stopped working.
     */
    #[Test]
    public function test_premise_a_cancel_from_pending_still_lands_and_still_restocks(): void
    {
        foreach (['webhook', 'admin'] as $door) {
            [$order, $product] = $this->orderWithStock(SM::PENDING, 3, 4);

            $response = $door === 'webhook'
                ? $this->pushWebhook($order, SM::STATE_CANCELLED)
                : $this->pushAdmin($order, SM::STATE_CANCELLED);

            $response->assertOk();

            $this->assertSame(SM::STATE_CANCELLED, $this->statusOf($order),
                'PREMISE (' . $door . '): a cancel from PENDING was refused. H4 is about the '
                . 'waypoint, not about cancellation.');

            $this->assertSame(7, $this->stockOf($product),
                'PREMISE (' . $door . '): a legitimate cancel from Pending no longer credits '
                . 'stock, so every "stock did not move" assertion below would pass for the wrong '
                . 'reason. Expected 4 + 3.');

            $this->assertSame(1, $this->reversalCount($order),
                'PREMISE (' . $door . '): a legitimate cancel from Pending no longer writes the '
                . 'entitlement reversal, so `reversalCount()` is a counter that can only ever read '
                . 'zero and every "the entitlement was not reversed" assertion below is vacuous.');
        }
    }

    /**
     * PREMISE: the machine itself still permits `cancel` out of Pending and out of nowhere else, so
     * closing PENDING as a target really is sufficient.
     */
    #[Test]
    public function test_premise_cancel_is_permitted_out_of_pending_alone(): void
    {
        $this->assertNull(SM::refusalFor(SM::PENDING, SM::CANCEL),
            'premise: cancel out of Pending is permitted.');

        foreach (self::IN_FLIGHT as $from) {
            $this->assertNotNull(SM::refusalFor($from, SM::CANCEL), sprintf(
                'premise: the one-step cancel out of %d is refused, which is why the waypoint was '
                . 'the whole exploit. If a direct cancel is now permitted out of an in-flight '
                . 'state, this file measures the wrong thing.', $from
            ));
        }
    }

    // =============================================================================================
    //  THE WEBHOOK FIRST — the surface whose principal is a THIRD PARTY
    // =============================================================================================

    /**
     * **ALL FIVE IN-FLIGHT FROM-STATES, ONE HOP, ON THE COURIER WEBHOOK.**
     *
     * Before this change every one of these answered HTTP 200 `{"success":true}` and wrote
     * `delivered_status = 0`. The refusal is 409 — the code this endpoint already uses for a state
     * conflict (decision `H3`: the webhook keeps 409, the admin door keeps 200) — carrying
     * `MESSAGE_NOT_PERMITTED`, which `H2` already put on this path, so no client sees a new string.
     */
    #[Test]
    public function test_the_webhook_refuses_pending_as_a_target_from_every_in_flight_state(): void
    {
        foreach (self::IN_FLIGHT as $from) {
            $order = $this->orderAt($from);

            $response = $this->pushWebhook($order, SM::PENDING);

            $response->assertStatus(409);

            $this->assertSame(SM::MESSAGE_NOT_PERMITTED, $response->json('message'), sprintf(
                'the refusal out of %d is not the machine\'s own sentence, so a client matching on '
                . 'it would see a string H2 did not already ship. Got: %s',
                $from, json_encode($response->json('message'))
            ));

            $this->assertSame($from, $this->statusOf($order), sprintf(
                'delivered_status %d was moved to PENDING over the courier webhook. Whoever holds '
                . 'this merchant\'s deliverysyria_secret could then cancel the order and be '
                . 'credited the stock of goods their own company is carrying.', $from
            ));
        }
    }

    /**
     * **AND THE TWO-HOP EXPLOIT, WITH THE GOODS READ.** This is the measurement `FORWARD_ONLY`'s
     * docblock recorded and could not close.
     */
    #[Test]
    public function test_the_webhook_two_hop_cancel_no_longer_restocks_goods_in_transit(): void
    {
        foreach (self::IN_FLIGHT as $from) {
            [$order, $product] = $this->orderWithStock($from, 3, 4);

            $this->pushWebhook($order, SM::PENDING)->assertStatus(409);

            /*
             * THE SECOND HOP IS DRIVEN ANYWAY. Asserting only that hop 1 failed would leave the
             * exploit untested: what matters is that the row cannot reach a cancellation, and a
             * future change that made hop 1 a silent no-op answering 200 would pass a hop-1-only
             * assertion while hop 2 still landed.
             */
            $second = $this->pushWebhook($order, SM::STATE_CANCELLED);

            $this->assertSame($from, $this->statusOf($order), sprintf(
                'the %d -> 0 -> 2 waypoint still lands on the webhook. Second hop answered %d %s',
                $from, $second->status(), (string) $second->getContent()
            ));

            $this->assertSame(4, $this->stockOf($product), sprintf(
                'STOCK WAS CREDITED FOR GOODS IN TRANSIT out of delivered_status %d: 4 -> %d. '
                . 'restoreCancelledOrderStock() ran on a cancellation the one-step rule refuses.',
                $from, $this->stockOf($product)
            ));

            $this->assertSame(0, $this->reversalCount($order), sprintf(
                'the merchant\'s wallet entitlement was reversed for an order out of %d that is '
                . 'still in transit.', $from
            ));
        }
    }

    // =============================================================================================
    //  THE ADMIN API DOOR — the same rule, the same five states
    // =============================================================================================

    #[Test]
    public function test_the_admin_door_refuses_pending_as_a_target_from_every_in_flight_state(): void
    {
        foreach (self::IN_FLIGHT as $from) {
            $order = $this->orderAt($from);

            $response = $this->pushAdmin($order, SM::PENDING);

            /*
             * HTTP 200 WITH `success: false`, NOT 409 AND NOT 401. This handler's three existing
             * refusals all use that shape, the shipped Flutter admin app force-clears its session
             * on any 401, and decision `H3` keeps each door in its own client's envelope until a
             * coordinated release.
             */
            $response->assertOk()->assertJson(['success' => false]);

            $this->assertSame(SM::MESSAGE_NOT_PERMITTED, $response->json('message'), sprintf(
                'the refusal out of %d is not the machine\'s own sentence. Got: %s',
                $from, json_encode($response->json('message'))
            ));

            $this->assertSame($from, $this->statusOf($order), sprintf(
                'delivered_status %d was moved to PENDING through the admin API.', $from
            ));
        }
    }

    #[Test]
    public function test_the_admin_door_two_hop_cancel_no_longer_restocks_goods_in_transit(): void
    {
        foreach (self::IN_FLIGHT as $from) {
            [$order, $product] = $this->orderWithStock($from, 3, 4);

            $this->pushAdmin($order, SM::PENDING)->assertOk()->assertJson(['success' => false]);

            $second = $this->pushAdmin($order, SM::STATE_CANCELLED);

            $this->assertSame($from, $this->statusOf($order), sprintf(
                'the %d -> 0 -> 2 waypoint still lands on the admin door. Second hop answered %d %s',
                $from, $second->status(), (string) $second->getContent()
            ));

            $this->assertSame(4, $this->stockOf($product), sprintf(
                'STOCK WAS CREDITED FOR GOODS IN TRANSIT out of delivered_status %d: 4 -> %d.',
                $from, $this->stockOf($product)
            ));

            $this->assertSame(0, $this->reversalCount($order), sprintf(
                'the wallet entitlement was reversed for an in-transit order out of %d.', $from
            ));
        }
    }

    // =============================================================================================
    //  BACKWARD COMPATIBILITY — the two requests a real client actually makes
    // =============================================================================================

    /**
     * **AN ECHO OF `0` ON A PENDING ORDER IS UNTOUCHED, AND IT IS THE COMMONEST REQUEST THE ADMIN
     * ENDPOINT RECEIVES.**
     *
     * The shipped app declares `paymentStatus` as a required field and fills `delivered_status`
     * with the order's own stored value on a payment-only change, so every payment edit on a
     * Pending order posts `delivered_status = 0`. This is why the rule is NOT in either validator:
     * a validator cannot tell an echo from a transition, because it does not know the stored value.
     */
    #[Test]
    public function test_an_echo_of_pending_on_a_pending_order_is_not_refused(): void
    {
        $order = $this->orderAt(SM::PENDING, ['payment_type' => 'stripe', 'payment_status' => 'Unpaid']);

        $response = $this->postJson('/api/admin/orders/update-status', [
            'product_order_id' => $order->product_order_id,
            'delivered_status' => SM::PENDING,
            'payment_status' => 'Paid',
        ], $this->adminHeaders());

        $response->assertOk()->assertJson(['success' => true]);

        $this->assertSame('Paid', (string) $this->row($order)->payment_status,
            'a payment edit on a PENDING order was refused because the app echoed '
            . 'delivered_status = 0. That is the commonest request this endpoint receives and the '
            . 'reason the target rule is asked after the echo is dropped, not in the validator.');

        $this->assertSame(SM::PENDING, $this->statusOf($order), 'and the row stayed Pending.');
    }

    /** The courier's own retry of the status it already pushed still answers 200, not 409. */
    #[Test]
    public function test_a_courier_retry_of_the_current_status_is_still_idempotent(): void
    {
        foreach ([SM::PENDING, SM::STATE_SHIPPED] as $status) {
            $order = $this->orderAt($status);

            $this->pushWebhook($order, $status)
                ->assertOk()
                ->assertJson(['success' => true]);

            $this->assertSame($status, $this->statusOf($order),
                'a retry moved the row. Delivery Syria retries deliveries, and this endpoint\'s '
                . 'only idempotency is its same-status early return.');
        }
    }

    /**
     * EVERY *OTHER* TARGET OUT OF EVERY IN-FLIGHT STATE STILL BEHAVES AS THE MACHINE SAYS.
     *
     * The withdrawn alternative — adding 4..8 to `FORWARD_ONLY` — would have refused `7` and `8`
     * out of an in-flight row, values `P2-07-12` deliberately widened the admin endpoint to accept.
     * This case is what distinguishes the two fixes, so a later "simplification" to the blanket
     * form fails here rather than passing.
     */
    #[Test]
    public function test_the_other_targets_out_of_an_in_flight_state_are_unchanged(): void
    {
        foreach (self::IN_FLIGHT as $from) {
            foreach ([SM::STATE_DELIVERED, SM::STATE_CONFIRMED, SM::STATE_PICKED_UP,
                SM::STATE_SHIPPED, SM::STATE_PARTIALLY_PAID, SM::STATE_PRE_ORDER] as $to) {
                if ($to === $from) {
                    continue;
                }

                $order = $this->orderAt($from);

                $this->pushAdmin($order, $to)->assertOk()->assertJson(['success' => true], sprintf(
                    'delivered_status %d -> %d is now refused. H4 closes PENDING as a target and '
                    . 'nothing else; refusing 7 or 8 here is the FORWARD_ONLY over-reach that was '
                    . 'drafted and withdrawn once already.', $from, $to
                ));

                $this->assertSame($to, $this->statusOf($order), sprintf('%d -> %d did not land.', $from, $to));
            }
        }
    }

    /**
     * AND THE THREE STATES THAT WERE ALREADY CLOSED STILL ARE, BY THEIR OWN RULES — so a reader can
     * see which rule answers for which row and this change is not credited with their work.
     */
    #[Test]
    public function test_the_already_closed_from_states_are_still_closed_by_their_own_rules(): void
    {
        $expected = [
            SM::STATE_DELIVERED => SM::MESSAGE_NOT_PERMITTED,  // FORWARD_ONLY, decision H2
            SM::STATE_CANCELLED => SM::MESSAGE_SETTLED,        // refusalForLeaving(), TERMINAL
            SM::STATE_RETURN => SM::MESSAGE_SETTLED,           // refusalForLeaving(), TERMINAL
        ];

        foreach ($expected as $from => $sentence) {
            $order = $this->orderAt($from);

            $response = $this->pushWebhook($order, SM::PENDING);
            $response->assertStatus(409);

            $this->assertSame($sentence, $response->json('message'), sprintf(
                'the refusal out of %d changed sentence. It must still come from the rule that '
                . 'owned it — H2\'s FORWARD_ONLY for 1, refusalForLeaving() for 2 and 3 — because '
                . 'refusalForTargetState() is composed AFTER refusalForLeaving() and BEFORE '
                . 'refusalFor(), and the ordering is what keeps each refusal attributable.',
                $from
            ));

            $this->assertSame($from, $this->statusOf($order), sprintf('%d moved.', $from));
        }
    }

    // =============================================================================================
    //  THE MACHINE'S OWN TRUTH TABLE — unit-level, so the rule is pinned apart from the doors
    // =============================================================================================

    #[Test]
    public function test_the_target_rule_speaks_only_about_pending(): void
    {
        $this->assertSame([SM::PENDING], SM::UNWRITABLE_TARGETS,
            'UNWRITABLE_TARGETS has changed. Every other value in this column is a target some '
            . 'door is authorised to write: 1, 2 and 3 end a lifecycle, 4-6 are the progression, '
            . 'and 7/8 are the two non-fulfilment values P2-07-12 widened the admin endpoint for.');

        foreach (array_keys(SM::matrix()) as $from) {
            foreach (array_keys(SM::matrix()) as $to) {
                $refusal = SM::refusalForTargetState($from, $to);

                if ($to === SM::PENDING && $from !== SM::PENDING) {
                    $this->assertSame(SM::MESSAGE_NOT_PERMITTED, $refusal,
                        sprintf('%d -> 0 is not refused by the target rule.', $from));
                } else {
                    $this->assertNull($refusal, sprintf(
                        '%d -> %d is refused by the TARGET rule, which must speak only about '
                        . 'PENDING. Whatever else should refuse it belongs in refusalFor() or '
                        . 'refusalForLeaving().', $from, $to
                    ));
                }
            }
        }
    }

    /**
     * AN UNRECOGNISED FROM-STATE STAYS AS MOVABLE AS IT IS TODAY, which is the machine's own
     * established convention and not an exemption invented here.
     *
     * `Api\ApiController` writes the literal `-` into this column for a storefront order placed
     * without a status, and stranding rows that shipped code creates would be a new defect in place
     * of a fix. Such a row casts to `0` at both doors, so a push of `0` reads as an echo there and
     * never reaches this predicate in any case.
     */
    #[Test]
    public function test_an_unrecognised_from_state_is_not_governed_by_the_target_rule(): void
    {
        foreach (['-', '', 'nonsense', 9, -1, null, true] as $raw) {
            if ($raw === null) {
                // `stateOf(null)` is PENDING by the machine's own definition, so null is the
                // echo case rather than the unrecognised one.
                $this->assertNull(SM::refusalForTargetState($raw, SM::PENDING),
                    'null reads as PENDING, so PENDING -> PENDING is an echo and admitted.');

                continue;
            }

            $this->assertNull(SM::refusalForTargetState($raw, SM::PENDING), sprintf(
                'a row holding %s is now stranded out of PENDING. The machine answers null for an '
                . 'unrecognised from-state everywhere else; a third rule disagreeing with that is '
                . 'the drift this single definition exists to prevent.', json_encode($raw)
            ));
        }
    }

    // =============================================================================================
    //  fixtures
    // =============================================================================================

    private function orderAt(int $deliveredStatus, array $overrides = []): Order
    {
        return $this->makeOrder($this->store, array_merge([
            'product_order_id' => 'H4-' . (++$this->counter) . '-' . $this->uniqueFixtureRef(),
            'delivered_status' => $deliveredStatus,
            'return_status' => 0,
            'product_json' => '[]',
            'payment_type' => 'stripe',
            'payment_status' => 'Paid',
        ], $overrides));
    }

    /**
     * An order at `$from` holding one line of `$qty`, against a product whose stock is `$stock`.
     *
     * @return array{0: Order, 1: Product}
     */
    private function orderWithStock(int $from, int $qty, int $stock): array
    {
        $product = Product::forceCreate([
            'name' => 'h4-' . $this->uniqueFixtureRef(),
            'slug' => 'h4-' . $this->uniqueFixtureRef(),
            'price' => 100,
            'sale_price' => 100,
            'product_stock' => $stock,
            'track_stock' => 1,
            'variant_product' => 0,
            'stock_status' => 'in_stock',
            'status' => 1,
            'store_id' => $this->store->id,
            'created_by' => $this->store->created_by,
        ]);

        $order = $this->orderAt($from, [
            'product_json' => json_encode([[
                'product_id' => $product->id,
                'name' => $product->name,
                'qty' => $qty,
                'price' => 100,
                'variant_id' => 0,
            ]]),
            'product_id' => (string) $product->id,
            'product_price' => 100,
            'final_price' => 100,
        ]);

        return [$order, $product];
    }

    /** The courier's own push, through the real route with the real credential. */
    private function pushWebhook(Order $order, int $status)
    {
        return $this->postJson(
            self::WEBHOOK,
            ['product_order_id' => $order->product_order_id, 'status' => $status],
            ['X-Platform' => 'deliverysyria', 'Authorization' => 'Bearer ' . self::SECRET]
        );
    }

    /**
     * The admin API door, as the shipped app calls it.
     *
     * `payment_status` IS SENT, because the shipped app sends it on every call and fills it with
     * the order's own stored value — so the request under test is the request a real client makes,
     * and the echo path (`P4-F145`) is exercised rather than bypassed.
     */
    private function pushAdmin(Order $order, int $status)
    {
        return $this->postJson('/api/admin/orders/update-status', [
            'product_order_id' => $order->product_order_id,
            'delivered_status' => $status,
            'payment_status' => (string) $this->row($order)->payment_status,
        ], $this->adminHeaders());
    }

    /** @return array<string, string> */
    private function adminHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->merchant->createToken('h4')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    /** RAW. `Order` is `Cachable`, so an Eloquent read here can serve the pre-write row. */
    private function row(Order $order): object
    {
        return DB::table('orders')->where('id', $order->id)->first();
    }

    private function statusOf(Order $order): int
    {
        return (int) $this->row($order)->delivered_status;
    }

    /** Through Eloquent: the restore path flushes the Cachable cache, a raw read would not see it. */
    private function stockOf(Product $product): int
    {
        return (int) Product::withoutGlobalScopes()->find($product->id)->product_stock;
    }

    /**
     * How many wallet movements the entitlement reversal wrote for this order.
     *
     * THE TABLE'S PRESENCE IS ASSERTED AND NOT BRANCHED ON. A first version of this helper
     * returned 0 when `store_wallet_transactions` was absent, and `GateFCoverageLedgerTest` reds
     * exactly that: GATE F closed on 2026-11-02, so the condition can no longer be false and a
     * branch on it is dead code that reads as coverage deliberately skipped -- here it would have
     * made every "the entitlement was not reversed" assertion below satisfiable by a missing table.
     */
    private function reversalCount(Order $order): int
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('store_wallet_transactions'),
            '`store_wallet_transactions` is absent, so the entitlement-reversal assertions in this '
            . 'file would be vacuous. It is created by '
            . 'database/migrations/2026_11_02_000200_create_store_wallet_transactions_table.php.');

        /*
         * ONLY THE REVERSAL'S OWN ROW, AND THAT WAS A RED TEST RATHER THAN A CHOICE. A first
         * version counted every transaction for the order and read 1 against an expected 0 -- the
         * fixture's own `order_paid` CREDIT, written when the order was created `Paid`. The type
         * and the direction are both named so the assertion cannot be satisfied, or broken, by the
         * credit that put the money there in the first place.
         *
         * THE DIRECTION ALONE, NOT THE TYPE. `OrderEntitlementReversal::TRANSACTION_TYPES` is
         * private, so naming `order_cancelled` here would be a second copy of a constant this test
         * cannot read -- the duplicated-figure hazard in miniature. The direction is enough,
         * because the only debit any door writes against an order is the reversal, and
         * `test_premise_a_cancel_from_pending_still_lands_and_still_restocks` asserts that a
         * LEGITIMATE cancel does produce one, so this counter is a live instrument rather than a
         * zero that is always right.
         */
        return (int) DB::table('store_wallet_transactions')
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->where('direction', 'debit')
            ->count();
    }
}
