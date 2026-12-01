<?php

namespace Tests\Feature\Security;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * P4-F038 / P4-F039 — `api/admin/status-change` TOLD ITS CALLER TWO UNTRUE THINGS.
 * =================================================================================================
 *
 * TWO OF THE UNDISPOSED PHASE 04 FINDINGS, DRIVEN TOGETHER BECAUSE THEY ARE ONE RESPONSE BODY.
 *
 *   `P4-F038`  a refused status change is reported as a success envelope
 *   `P4-F039`  the status label is one rung too far up the ladder (4 -> 'pickedup', 5 -> 'shipped',
 *              6 -> 'delivered')
 *
 * **BOTH REPRODUCED, and the second is worse than it was written.** `Api\DashboardController::statusChange()`
 * ended `if ($responce) { return $this->success($responce); }`, and `$responce` is whatever
 * `Order::order_status_change()` returned — which on a refusal is a NON-EMPTY array
 * `['status' => 'error', 'message' => …]`. A non-empty array is truthy, so the caller was told
 * `{"status":1,"message":"successfull"}` over a move the state machine had just refused.
 *
 * And the label block was a SECOND COPY of a map that already exists on the model, with the top
 * three rungs shifted one place up:
 *
 *       delivered_status   the handler said   the model says   the writer reaches it by
 *       4                  pickedup           Confirmed        delivered=confirmed
 *       5                  shipped            Picked Up        delivered=pickedup
 *       6                  delivered          Shipped          delivered=shipped
 *
 * So the API said an order had been PICKED UP when it had only been confirmed, SHIPPED when it had
 * only been picked up, and **DELIVERED when it had only been shipped** — the single worst of the
 * three, because `delivered` is the rung the return window and the COD settlement hang off.
 *
 * IT WAS ALSO TWO VOCABULARIES IN ONE FIELD, which the finding does not say and which is the reason
 * the drift was invisible: 0, 1 and 2 were translated display phrases (`__('Pending')`,
 * `__('Delivered')`, `__('Cancel')`) while 4, 5 and 6 were bare lower-case machine words. A reader
 * comparing `'pickedup'` against `__('Picked Up')` does not see two spellings of one thing; they
 * see a key beside a label and assume both are intended.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS WAS FIXED RATHER THAN PINNED
 * -------------------------------------------------------------------------------------------------
 *
 * A change to an `api/admin` response body is a contract question, and this workstream escalates
 * those rather than deciding them. It was measured first, and the measurement was already in the
 * repository before this task: `FulfilmentStateMachine::wordOf()`'s docblock records a census of
 * the shipped admin app — *"the app's only status endpoint is `/orders/update-status`
 * (`base_api.dart:143`) — the INTEGER door, which never reaches this writer — and `grep` for a
 * `delivered` request key across the whole app finds only translation strings. So the shipped app
 * does not call the word door at all."* Re-checked here three ways: `status-change` is absent from
 * `tests/Support/ApiContract/manifests/flutter-endpoints.json` (whose only order-status entry is
 * `updateOrderStatusUrl` -> `/orders/update-status`); no Blade, first-party JS or other controller
 * posts to it; and the tests that name it assert refusals, not labels.
 *
 * With no consumer, keeping an endpoint that reports a refusal as a success is the worse choice.
 * The lie is the contract today.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE MODEL'S ACCESSOR AND NOT `OrderStatusContract`
 * -------------------------------------------------------------------------------------------------
 *
 * `App\Support\Api\OrderStatusContract` is the API's own status vocabulary and was the obvious
 * candidate. It is NOT used here, on purpose: its `label()` calls `delivered_status` 2
 * **Cancelled**, where this endpoint has always said **Cancel**. No finding asks for that, and
 * F154's own recorded policy for this family is that an existing field *"keeps its exact current
 * value and semantics"* and new vocabulary arrives as new fields. So the fix delegates to
 * `Order::getDeliveredStatusStringAttribute()` — the map the merchant's own screens render — which
 * changes 4, 5 and 6 and leaves 0, 1, 2 and 8 byte-identical. A consumer that wants to BRANCH on
 * the status should read F154's `order_status_key`, not any human phrase.
 *
 * The `delivered_status == 8` branch is kept beside the delegation deliberately: the accessor has
 * no branch for 8, so delegating the whole label would silently relabel a pre-order **Pending** —
 * the same class of defect as the one being fixed, one rung down. That is asserted below, because
 * it is the mistake the tidier version of this fix makes.
 *
 * Three copies of that map existed; this removes one. The third is
 * `Order::getDeliveredStatusStringAttribute_backup()`, dead code still carrying the `Comfirmed`
 * misspelling, and it is left alone — deleting dead code in the Order model is not this finding.
 */
final class AdminApiStatusChangeAnswersTruthfullyTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THE LADDER, AS THE WORD DOOR IS ACTUALLY WALKED: the status word a caller sends, the
     * `delivered_status` the writer lands on, and the phrase the model gives that state.
     *
     * Every one of these is permitted FROM PENDING by `FulfilmentStateMachine::PERMITTED`, so each
     * case below is one real, accepted transition out of a fresh order rather than a hand-set
     * column. The expectations are re-measured against the model by the first premise.
     */
    private const LADDER = [
        'confirmed' => [4, 'Confirmed'],
        'pickedup' => [5, 'Picked Up'],
        'shipped' => [6, 'Shipped'],
        'delivered' => [1, 'Delivered'],
    ];

    private function merchantWithAnOrder(int $deliveredStatus = 0): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        return [$merchant->fresh(), $store, $this->makeOrder($store, ['delivered_status' => $deliveredStatus])];
    }

    private function drive($merchant, int $orderId, string $delivered)
    {
        $token = $merchant->createToken('auth_token')->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/admin/status-change', [
                'id' => $orderId,
                'delivered' => $delivered,
            ]);
    }

    private function storedStatus(int $orderId): int
    {
        return (int) DB::table('orders')->where('id', $orderId)->value('delivered_status');
    }

    private function label($response): string
    {
        return (string) ($response->json()['data']['order_status'] ?? '');
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE MODEL DEFINES THE LADDER THIS FILE ASSERTS, measured rather than copied from its author's
     * belief. If the model's map moves, this says so BEFORE any case below reports the handler as
     * wrong — which is the failure mode of a test that carries its own copy of the thing it checks.
     */
    #[Test]
    public function test_premise_the_model_defines_the_ladder_this_file_asserts(): void
    {
        [, $store] = $this->makeTenant();

        foreach (self::LADDER as $word => [$status, $phrase]) {
            $order = $this->makeOrder($store, ['delivered_status' => $status]);

            $this->assertSame(
                $phrase,
                (string) Order::withoutGlobalScopes()->findOrFail($order->id)->delivered_status_string,
                sprintf(
                    'PREMISE: the model now labels delivered_status %d something other than "%s". '
                    . 'The handler is asserted against the MODEL, so change the table in this file '
                    . 'only after reading why the model changed.',
                    $status,
                    $phrase
                )
            );
        }
    }

    /**
     * THE CONTRACT PREMISE, because fixing a published response body rested on it. If the shipped
     * app ever starts calling the word door, these labels become a contract and the next change to
     * them belongs to the owner, not to a lane.
     */
    #[Test]
    public function test_premise_the_shipped_app_does_not_call_the_word_door(): void
    {
        $manifest = (string) file_get_contents(
            base_path('tests/Support/ApiContract/manifests/flutter-endpoints.json')
        );

        $this->assertStringNotContainsString(
            'status-change',
            $manifest,
            'THE SHIPPED APP NOW CALLS THE WORD DOOR. Its response body is therefore a contract and '
            . 'the labels this file asserts are part of it: a further change to them needs the '
            . 'owner. The P4-F038/P4-F039 fix was taken BECAUSE no client called this endpoint.'
        );

        $this->assertStringContainsString(
            '/orders/update-status',
            $manifest,
            'PREMISE: the app\'s order-status door is the INTEGER endpoint. If that entry is gone, '
            . 'the census this fix rests on has to be redone from the app, not from this manifest.'
        );
    }

    // =============================================================================================
    //  P4-F038 — a refusal must not be dressed as a success
    // =============================================================================================

    #[Test]
    public function test_a_refused_transition_is_not_reported_as_success(): void
    {
        /* Delivered is forward-only: the machine refuses a move back to confirmed. */
        [$merchant, , $order] = $this->merchantWithAnOrder(1);

        $response = $this->drive($merchant, $order->id, 'confirmed');
        $body = $response->json();

        $this->assertNotSame(1, $body['status'] ?? null, sprintf(
            "P4-F038: a REFUSED status change was reported as a success envelope.\n\n"
            . "The handler ended `if (\$responce) { return \$this->success(\$responce); }`, and on a "
            . "refusal `\$responce` is the NON-EMPTY array ['status' => 'error', 'message' => …] — "
            . "which is truthy. So the caller was told the move happened.\n\nBody: %s",
            json_encode($body)
        ));

        $this->assertSame('error', $body['data']['status'] ?? null,
            'the refusal the engine gave must still reach the caller in the body, so a client can '
            . 'show WHY the move was refused rather than only that it was.');

        $this->assertSame(1, $this->storedStatus($order->id),
            'the refused transition moved the order anyway, which is a materially worse finding '
            . 'than the one this case was written for.');
    }

    /**
     * THE CONTROL THAT THE FIX IS NOT SIMPLY AN INVERTED ENVELOPE. A fix that refuses everything
     * passes the case above and breaks the product.
     */
    #[Test]
    public function test_a_permitted_transition_is_still_reported_as_success(): void
    {
        [$merchant, , $order] = $this->merchantWithAnOrder(0);

        $response = $this->drive($merchant, $order->id, 'confirmed');

        $this->assertSame(1, $response->json()['status'] ?? null,
            'a PERMITTED transition is no longer reported as success, so the P4-F038 fix is too '
            . 'wide: it answers the legitimate case the way it answers the refused one.');

        $this->assertSame(4, $this->storedStatus($order->id),
            'premise: `confirmed` writes delivered_status 4, which every label case depends on.');
    }

    // =============================================================================================
    //  P4-F039 — the label must name the rung the order is actually on
    // =============================================================================================

    #[Test]
    public function test_a_confirmed_order_is_not_reported_as_picked_up(): void
    {
        [$merchant, , $order] = $this->merchantWithAnOrder(0);

        $response = $this->drive($merchant, $order->id, 'confirmed');

        $this->assertSame(4, $this->storedStatus($order->id), 'premise: the move landed on confirmed.');

        $this->assertSame('Confirmed', $this->label($response), sprintf(
            "P4-F039: the response labelled a CONFIRMED order \"%s\".\n\n"
            . 'The handler carried a second copy of the model\'s map with the top three rungs '
            . 'shifted up, so a merchant who confirmed an order was told it had been picked up.',
            $this->label($response)
        ));
    }

    /**
     * THE WHOLE LADDER, EACH RUNG REACHED BY A REAL ACCEPTED TRANSITION rather than by setting the
     * column. Every failure is collected so one run names every wrong rung instead of stopping at
     * the first — the three were wrong together and should be reported together.
     */
    #[Test]
    public function test_every_rung_is_labelled_as_the_model_labels_it(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $merchant = $merchant->fresh();

        $wrong = [];

        foreach (self::LADDER as $word => [$status, $phrase]) {
            $order = $this->makeOrder($store, ['delivered_status' => 0]);

            $response = $this->drive($merchant, $order->id, $word);
            $stored = $this->storedStatus($order->id);
            $returned = $this->label($response);

            if ($stored !== $status) {
                $wrong[] = sprintf(
                    'PREMISE BROKEN: delivered=%s landed on %d, not the %d this file expects',
                    $word,
                    $stored,
                    $status
                );

                continue;
            }

            if ($returned !== $phrase) {
                $wrong[] = sprintf(
                    'delivered=%s landed on %d, which the model calls "%s", and the API said "%s"',
                    $word,
                    $stored,
                    $phrase,
                    $returned
                );
            }
        }

        $this->assertSame([], $wrong, sprintf(
            "The API named %d of %d order states something other than what the model calls them:\n"
            . "  %s\n\nEvery label must come from the model's own map, which is what the merchant's "
            . 'screens render.',
            count($wrong),
            count(self::LADDER),
            implode("\n  ", $wrong)
        ));
    }

    /**
     * THE PRE-ORDER RUNG, which the tidier version of this fix breaks. The model's accessor has no
     * branch for `delivered_status == 8`, so handing it the whole label relabels a pre-order
     * `Pending`.
     */
    #[Test]
    public function test_a_pre_order_is_not_relabelled_as_pending(): void
    {
        /* `cancel` is the one word a PRE-ORDER does not permit, so the row stays on 8 and the
           label is read off a state the accessor has no branch for. `return` would NOT do: a
           pre-order may be returned, and the order would move to 3. */
        [$merchant, , $order] = $this->merchantWithAnOrder(8);

        $response = $this->drive($merchant, $order->id, 'cancel');

        $this->assertSame(8, $this->storedStatus($order->id),
            'PREMISE: this case needs an order that is still a pre-order when the label is read. '
            . 'The transition it drives was supposed to be refused.');

        $this->assertSame('Pre Order', $this->label($response),
            'a pre-order was labelled "' . $this->label($response) . '". The model\'s accessor has '
            . 'no branch for delivered_status 8, so the handler must keep its own: delegating the '
            . 'whole label silently calls a pre-order Pending.');
    }
}
