<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-P4-03` — THE THIRD MERCHANT ORDER SURFACE, AND THE ONE DOOR THAT ASSIGNS
 * `delivered_status` WITHOUT ASKING THE MACHINE.
 * =================================================================================================
 *
 * WHAT THE ROW SAYS IS CLOSED, AND WHERE IT IS NOT. `P04-P4-03` records P4-F033's UI half as
 * closed because *"both surfaces now intersect their own affordances with
 * `FulfilmentStateMachine::permits()`"* -- and `OrderBoardOffersOnlyPermittedMovesTest`'s own
 * docblock names those two surfaces: the ORDER BOARD (`order/kanban.blade.php` +
 * `order/partials/kanban-card.blade.php`) and the ORDER DETAIL page (`order/view.blade.php`).
 *
 * There is a THIRD. `GET orders/order_view/{id}` -> `OrderController::show()` renders
 * `order/order_show.blade.php`, the quick-view modal, which carries its own `Delivered` control;
 * that control POSTs to `POST update-order-status/{id}` (`order.order_status_update`) ->
 * `OrderController::updateStatus()`. **No test in the repository drove that route** -- measured by
 * grep for the route name across `tests/` before this file existed -- and both halves were
 * hand-written integer comparisons rather than questions put to the machine:
 *
 *   - the view gated the control on `$order['order_status'] == 0`, while the matrix permits
 *     `delivered` out of 0, 4, 5, 6, 7 and 8. Five legitimate moves were hidden, which is the
 *     standard the other two surfaces are held to inverted: *"0 permitted controls lost or added"*.
 *   - the handler wrote `delivered_status = 1` behind `if ($order->delivered_status == 0)` and, for
 *     every other value INCLUDING THE TWO TERMINAL ONES, saved nothing and answered HTTP 200 with
 *     `"Order Status change successfully."` -- which the view's own JS renders unconditionally as
 *     *"Status Updated Successfully!"*. A merchant pressing it on a CANCELLED order was told the
 *     order had been delivered. Nothing had changed, and nothing said so.
 *
 * THE MACHINE'S OWN DOCBLOCK IS THE STANDARD BEING APPLIED HERE, not an invented one.
 * {@see FulfilmentStateMachine::refusalForTargetState()} says, verbatim: *"COMPOSE ALL THREE AT
 * EVERY DOOR THAT ASSIGNS `delivered_status` ITSELF"*, and gives the composition. This door
 * assigns it itself and composed none of the three.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS NOT AN AUTHORIZATION FINDING, AND WHAT IT IS INSTEAD
 * -------------------------------------------------------------------------------------------------
 *
 * The door is behind `OrderPolicy::updateStatus` and every principal it admits -- the store owner,
 * tenant staff holding the ability, the operator -- may legitimately change an order's status. What
 * no rule governed is the STATE it could produce and the SENTENCE it returned, which is why the fix
 * is in the handler and the view rather than in a gate. It is the same reasoning the row records
 * for the shared writer's `== 'cancel'` defect: *"all three of those principals may legitimately
 * change an order's status. What no rule governed is the STATE they could produce."*
 *
 * No illegal state was reachable TODAY -- `0 -> 1` is permitted, so the hand-written guard happened
 * to agree with the matrix on the one transition it performed. The defect is that it agreed by
 * coincidence: a narrowing of `PERMITTED[PENDING]`, which is an owner decision this row already
 * carries two of, would be bypassed here in silence.
 *
 * -------------------------------------------------------------------------------------------------
 * BOTH LANGUAGES, WHICH IS A PROPERTY OF WHICH SENTENCE IS USED
 * -------------------------------------------------------------------------------------------------
 *
 * The two refusals reachable at this door are `MESSAGE_SETTLED` and `MESSAGE_NOT_PERMITTED`, and
 * both go through `__()` and both have `ar.json` entries -- so an Arabic merchant reads the refusal
 * in Arabic. That is asserted below rather than assumed, in both languages, because the machine's
 * other established pair (`MESSAGE_CANCEL_REFUSED`, `MESSAGE_RETURN_REFUSED`) are deliberately
 * returned as RAW literals for a shipped client contract, and a door that reached those would
 * answer an Arabic merchant in English. This one cannot: the word it asks about is `delivered`.
 */
class OrderQuickViewDeliveredDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * Every value `orders.delivered_status` is known to hold, plus one outside the vocabulary.
     *
     * 99 is `OrderBoardOffersOnlyPermittedMovesTest`'s own choice and for its reason:
     * `FulfilmentStateMachine::stateOf()` answers null for it, which the machine documents as "as
     * movable as it is today", so a census over 0..8 alone could not tell a fix that respects that
     * from one that strands those rows.
     */
    private const STATUSES = [0, 1, 2, 3, 4, 5, 6, 7, 8, 99];

    private User $merchant;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->language = 'en';
        $this->merchant->save();

        $this->grantPermission(User::find($this->merchant->id), 'Manage Order');
        $this->grantPermission(User::find($this->merchant->id), 'Show Order');

        $this->merchant = User::find($this->merchant->id);
    }

    // =============================================================================================
    //  FIXTURES AND READERS
    // =============================================================================================

    private function orderAt($status, string $ref): Order
    {
        return $this->makeOrder($this->store, [
            'product_order_id' => $ref,
            'delivered_status' => $status,
            'payment_status' => 'Unpaid',
            'is_guest' => 0,
            'customer_id' => 0,
        ]);
    }

    /** The stored row, read RAW: `Order` is `Cachable`, so an Eloquent read can serve a stale one. */
    private function storedRow(int $id): ?object
    {
        return DB::table('orders')->where('id', $id)->first(['delivered_status', 'delivery_date']);
    }

    private function modalHtml(Order $order): string
    {
        $response = $this->actingAs($this->merchant)
            ->get(route('order.order_view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $response->status(), sprintf(
            'premise: the quick-view modal for the order at delivered_status %s rendered. Every '
            . '"the control is absent" assertion below would pass against a redirect.',
            var_export($order->delivered_status, true)
        ));

        return (string) $response->getContent();
    }

    /**
     * Whether the modal draws the Delivered control, scoped to the CONTROL and not to the page.
     *
     * CLAUDE.md's rule: an assertion over a whole rendered page answers "does this string exist
     * anywhere". The control is the only element carrying `delivered-button-status`, and the
     * `$(".delivered-button-status").click` handler in the same file carries the same literal --
     * so the class name alone is in the markup on every render. The anchor is matched instead.
     */
    private function modalOffersDelivered(Order $order): bool
    {
        return (bool) preg_match('/<a[^>]*class="[^"]*delivered-button-status/', $this->modalHtml($order));
    }

    /** @return array<string, mixed> */
    private function pushDelivered(Order $order): array
    {
        $response = $this->actingAs($this->merchant)
            ->post(route('order.order_status_update', ['id' => $order->id]));

        $this->assertSame(200, $response->status(), sprintf(
            'premise: the door answered at all for the order at delivered_status %s. This door has '
            . 'always answered 200 and its caller shows a toast on 2xx alone, so a new status code '
            . 'would be a silent screen rather than a refusal.',
            var_export($order->delivered_status, true)
        ));

        return (array) $response->json();
    }

    /** What the machine says about marking this row delivered, composed as its docblock prescribes. */
    private function machineRefusal($rawFrom): ?string
    {
        return FulfilmentStateMachine::refusalForLeaving($rawFrom)
            ?? FulfilmentStateMachine::refusalForTargetState($rawFrom, FulfilmentStateMachine::STATE_DELIVERED)
            ?? FulfilmentStateMachine::refusalFor($rawFrom, FulfilmentStateMachine::DELIVERED);
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    public function test_premise_this_is_a_third_surface_the_closed_ui_half_does_not_cover(): void
    {
        $covered = (string) file_get_contents(
            base_path('tests/Feature/Merchant/OrderBoardOffersOnlyPermittedMovesTest.php')
        );

        $this->assertStringContainsString('order/kanban.blade.php', $covered,
            'premise: the closed UI half names the board');
        $this->assertStringContainsString('order/view.blade.php', $covered,
            'premise: the closed UI half names the detail page');
        $this->assertStringNotContainsString('order_show.blade.php', $covered,
            'premise: and it does NOT name the quick-view modal, which is why this file exists. If '
            . 'that test grows to cover it, fold these cases in rather than keeping two.');

        $this->assertFileExists(base_path('resources/views/order/order_show.blade.php'));
    }

    public function test_premise_the_machine_permits_delivered_out_of_more_than_pending(): void
    {
        foreach ([0, 4, 5, 6, 7, 8] as $from) {
            $this->assertNull($this->machineRefusal($from), sprintf(
                'premise: the matrix permits `delivered` out of %d, so a control hidden there is a '
                . 'lost workflow rather than a safe narrowing',
                $from
            ));
        }

        foreach ([2, 3] as $from) {
            $this->assertNotNull($this->machineRefusal($from), sprintf(
                'premise: the matrix refuses every move out of the terminal state %d',
                $from
            ));
        }
    }

    // =============================================================================================
    //  THE VIEW -- 0 PERMITTED CONTROLS LOST, 0 REFUSED CONTROLS OFFERED
    // =============================================================================================

    public function test_the_modal_offers_the_delivered_control_exactly_where_the_machine_permits_it(): void
    {
        foreach (self::STATUSES as $status) {
            $order = $this->orderAt($status, 'QV-' . $status);

            /* The echo is not a target: an order already at Delivered needs no Delivered control,
               which is the rule the shipped app's own `targetsFrom()` applies. */
            $expected = $status !== 1 && $this->machineRefusal($status) === null;

            $this->assertSame($expected, $this->modalOffersDelivered($order), sprintf(
                $expected
                    ? 'the machine permits `delivered` out of %d and the modal hid the control, so '
                      . 'a merchant cannot take a move the server would accept'
                    : 'the machine refuses `delivered` out of %d (or it is the echo) and the modal '
                      . 'offered the control anyway',
                $status
            ));
        }
    }

    // =============================================================================================
    //  THE DOOR -- GOVERNED, NOT ASSIGNED
    // =============================================================================================

    public function test_the_door_marks_delivered_from_every_state_the_machine_permits(): void
    {
        foreach ([0, 4, 5, 6, 7, 8, 99] as $status) {
            $order = $this->orderAt($status, 'MOVE-' . $status);

            $payload = $this->pushDelivered($order);
            $row = $this->storedRow($order->id);

            $this->assertSame('success', $payload['status'] ?? null, sprintf(
                'the machine permits `delivered` out of %d, so the door must perform it and say so',
                $status
            ));
            $this->assertSame(1, (int) $row->delivered_status, sprintf(
                'the stored row did not move to Delivered out of %d. Measured RAW, because `Order` '
                . 'is `Cachable`.',
                $status
            ));
            $this->assertNotNull($row->delivery_date, sprintf(
                'delivery_date was not stamped out of %d, and it is not decoration: '
                . '`Order::getDeliveryDateAttribute()` answers null without it and '
                . '`ReturnWindowPolicy` runs the return clock off it, so an unstamped delivery is '
                . 'an order whose return window never starts',
                $status
            ));
        }
    }

    public function test_the_door_refuses_a_settled_order_with_the_machines_own_sentence(): void
    {
        foreach ([2, 3] as $status) {
            $order = $this->orderAt($status, 'SETTLED-' . $status);

            $payload = $this->pushDelivered($order);
            $row = $this->storedRow($order->id);

            $this->assertSame('error', $payload['status'] ?? null, sprintf(
                'the door answered a terminal order (%d) as a success. Its caller shows a toast on '
                . 'any 2xx, so this is a merchant being told a settled order was delivered.',
                $status
            ));
            $this->assertSame(
                (string) __(FulfilmentStateMachine::MESSAGE_SETTLED),
                $payload['message'] ?? null,
                'the refusal must be the machine\'s own sentence, so one ruling is not worded twice'
            );
            $this->assertSame($status, (int) $row->delivered_status,
                'a refused push must leave the stored row exactly as it was');
            $this->assertNull($row->delivery_date,
                'a refused push must stamp no delivery date');
        }
    }

    public function test_the_door_never_answers_success_for_a_move_it_did_not_make(): void
    {
        foreach (self::STATUSES as $status) {
            $order = $this->orderAt($status, 'HONEST-' . $status);
            $before = $this->storedRow($order->id);

            $payload = $this->pushDelivered($order);
            $after = $this->storedRow($order->id);

            $moved = (int) $before->delivered_status !== (int) $after->delivered_status;
            $claimed = ($payload['status'] ?? null) === 'success';

            /* The echo is the one case where nothing moves and nothing is wrong: an order already
               at Delivered is already where the push would put it. */
            if ($status === 1) {
                $this->assertTrue($claimed, 'a push on an already-delivered order is satisfied, not refused');
                $this->assertSame(1, (int) $after->delivered_status, 'and it must not move anywhere else');
                $this->assertSame($before->delivery_date, $after->delivery_date,
                    'and it must NOT re-stamp delivery_date. `ReturnWindowPolicy` runs the return '
                    . 'clock off that stamp, so a second press of Delivered would push every '
                    . 'shopper\'s return deadline later -- which is why the write is behind an echo '
                    . 'check rather than unconditional.');
                continue;
            }

            $this->assertSame($moved, $claimed, sprintf(
                'the door claimed %s for the order at %d while the stored row %s. A success toast '
                . 'over an unchanged row is how a merchant loses a workflow without being told.',
                $claimed ? 'success' : 'a refusal',
                $status,
                $moved ? 'moved' : 'did not move'
            ));
        }
    }

    public function test_the_refusal_reads_in_arabic_for_an_arabic_merchant(): void
    {
        $catalogue = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertIsArray($catalogue, 'premise: ar.json decoded');
        $this->assertArrayHasKey(FulfilmentStateMachine::MESSAGE_SETTLED, $catalogue,
            'premise: the sentence this door returns has an Arabic entry. Without one `__()` '
            . 'answers with the key, i.e. English.');

        $this->merchant->language = 'ar';
        $this->merchant->save();
        $this->merchant = User::find($this->merchant->id);

        $order = $this->orderAt(2, 'AR-SETTLED');
        $payload = $this->pushDelivered($order);

        $this->assertSame($catalogue[FulfilmentStateMachine::MESSAGE_SETTLED], $payload['message'] ?? null,
            'an Arabic merchant read the refusal in English. `ThemeLanguage` resolves the locale '
            . 'from `users.language`, so the sentence has to come back through `__()`.');

        $this->merchant->language = 'en';
        $this->merchant->save();
        $this->merchant = User::find($this->merchant->id);

        $english = $this->pushDelivered($this->orderAt(2, 'EN-SETTLED'));

        $this->assertSame(FulfilmentStateMachine::MESSAGE_SETTLED, $english['message'] ?? null,
            'and an English merchant still reads the English, byte for byte');
    }

    // =============================================================================================
    //  WHAT MUST NOT CHANGE
    // =============================================================================================

    public function test_the_response_keeps_the_three_keys_it_has_always_carried(): void
    {
        $order = $this->orderAt(0, 'KEYS-0');
        $payload = $this->pushDelivered($order);

        foreach (['delivered_status', 'delivery_date', 'message'] as $key) {
            $this->assertArrayHasKey($key, $payload, sprintf(
                'this door has always answered with `%s`; `status` is additive and these stay',
                $key
            ));
        }
    }

    public function test_a_foreign_tenants_order_is_refused_at_this_door(): void
    {
        $otherOwner = $this->makeMerchant();
        $otherStore = $this->makeStore($otherOwner, ['default_language' => 'en']);

        $foreign = $this->makeOrder($otherStore, [
            'product_order_id' => 'FOREIGN-0',
            'delivered_status' => 0,
            'is_guest' => 0,
            'customer_id' => 0,
        ]);

        $response = $this->actingAs($this->merchant)
            ->post(route('order.order_status_update', ['id' => $foreign->id]));

        $this->assertSame(403, $response->status(),
            '`OrderPolicy::updateStatus` must still refuse another tenant\'s order. `Order` is in '
            . 'no `scoped_models` list, so nothing but the policy stands between this door and '
            . 'every store\'s order book.');

        $this->assertSame(0, (int) $this->storedRow($foreign->id)->delivered_status,
            'and the foreign row must be untouched');
    }
}
