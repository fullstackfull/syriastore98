<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\OrderFollowUpApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\OrderFulfilment;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\OrderFollowUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-009` — WHO MAY READ THE "NEEDS FOLLOW-UP" CENTRE FROM THE PHONE, AND WHAT TRAVELS.
 * =================================================================================================
 *
 * `GET api/admin/order-follow-up` is the admin-API door onto the follow-up centre the web panel
 * renders ({@see \App\Http\Controllers\OrderFollowUpController::index()}) — every order waiting on the
 * merchant, grouped by WHY. The reasons engine, the superset query and the two refusals to invent a
 * rule are all pinned by `OrderFollowUpCentreTest` against the web screen; this file asks only the
 * questions an HTTP test on the ADMIN API can: *who gets through `custom.auth`, which store a
 * principal resolves, that the store is never taken as a widening predicate, that another store's
 * orders never appear, that the reasons travel with their headings and next steps, and that NO money
 * travels* — because a `Customer`'s and a `DeliveryBoy`'s token both PASS `custom.auth` while
 * `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_order_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_centre} — the positive control.
 *   - {@see test_a_foreign_stores_orders_never_appear} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, asserted to be anything but 401.
 * READ ONLY: this door mints no row and writes no order column.
 */
class OrderFollowUpApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/order-follow-up';

    private User $merchantA;
    private User $merchantB;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private int $storeA;
    private int $storeB;

    /** @var \App\Models\Store */
    private $storeAModel;

    /** @var \App\Models\Store */
    private $storeBModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeAModel = $storeA;
        $this->storeA = (int) $storeA->id;

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeBModel = $storeB;
        $this->storeB = (int) $storeB->id;

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, OrderFollowUpApiController::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_centre(): void
    {
        // One order of each shape the engine names, so the positive control proves the door reads
        // the SAME authority the web screen does, not a second rule.
        $pending = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
            'product_order_id' => 'A-PENDING',
        ]);
        $return = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::STATE_DELIVERED,
            'payment_status' => 'Paid',
            'return_status' => OrderFollowUp::RETURN_REQUEST_PENDING,
            'product_order_id' => 'A-RETURN',
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);

        $orders = collect($response->json('data.orders'));
        $this->assertSame(2, $orders->count(), 'both waiting orders are listed');

        $pendingRow = $orders->firstWhere('id', (int) $pending->id);
        $this->assertNotNull($pendingRow);
        $this->assertSame('A-PENDING', $pendingRow['reference']);
        $this->assertContains(
            OrderFollowUp::AWAITING_CONFIRMATION,
            array_column($pendingRow['reasons'], 'key')
        );

        $returnRow = $orders->firstWhere('id', (int) $return->id);
        $this->assertNotNull($returnRow);
        $this->assertContains(
            OrderFollowUp::RETURN_REQUESTED,
            array_column($returnRow['reasons'], 'key')
        );

        // The per-page counts agree with the rows.
        $this->assertSame(1, $response->json('data.counts.' . OrderFollowUp::AWAITING_CONFIRMATION));
        $this->assertSame(1, $response->json('data.counts.' . OrderFollowUp::RETURN_REQUESTED));
    }

    public function test_a_staff_member_with_manage_order_is_admitted(): void
    {
        $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
        ]);

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
    }

    public function test_a_staff_member_without_manage_order_is_refused(): void
    {
        $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
        ]);

        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.orders'), 'a refusal must carry no orders');
    }

    // ---- the tenancy control: another store's orders never appear -------------------------------

    public function test_a_foreign_stores_orders_never_appear(): void
    {
        $mine = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
            'product_order_id' => 'MINE',
        ]);
        $foreign = $this->makeOrder($this->storeBModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
            'product_order_id' => 'FOREIGN',
        ]);

        $this->assertTrue(
            OrderFollowUp::needsFollowUp($foreign->fresh()),
            'the premise: the foreign order really does need follow-up, so its absence below is the '
            . 'tenancy predicate and not the reason engine.'
        );

        $response = $this->bearer($this->merchantA)->getJson(self::URI);
        $response->assertOk();

        $ids = array_column($response->json('data.orders'), 'id');
        $this->assertContains((int) $mine->id, $ids);
        $this->assertNotContains((int) $foreign->id, $ids,
            "store B's order reached store A. `Order` is in no scoped_models list, so the "
            . 'where(store_id) is the whole control.');
    }

    // ---- the permission is STORE-SCOPED: a per-store role does not reach a sibling store ---------

    public function test_a_staff_permissioned_in_one_store_cannot_read_a_sibling_store(): void
    {
        // Merchant A owns a SECOND store. The staff member's granted role is scoped to store A (its
        // `store_id` is the staff's `current_store`, which is A). Naming store A2 resolves — A2 is
        // the SAME merchant's store, so `AdminApiStore` finds it — but the permission does not cover
        // A2. The web twin refuses this through `MerchantPermissions::allows(..., A2)`; the
        // store-UNAWARE `isAbleTo()` would have admitted it, which is the finding this case pins.
        $storeA2 = $this->makeStore($this->merchantA);

        $this->makeOrder($storeA2, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
            'product_order_id' => 'A2-PENDING',
        ]);

        // PREMISE: the staff's global `isAbleTo` IS true (so this case would FAIL — admit — against
        // the store-unaware check), while the store-scoped grant does NOT cover A2.
        $this->assertTrue(
            $this->staffWithPermission->isAbleTo(OrderFollowUpApiController::PERMISSION),
            'the premise: the staff member holds Manage Order globally, or the store-unaware check '
            . 'this case guards against would already refuse them and prove nothing.'
        );

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI . '?store_id=' . $storeA2->id);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.orders'), "a sibling store's orders must not leak to a per-store role");
    }

    // ---- caller-supplied store_id cannot widen the tenant set -----------------------------------

    public function test_a_foreign_store_id_in_the_query_resolves_nothing(): void
    {
        $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
        ]);

        // Merchant B names store A in the selector. The selector only selects among B's own stores,
        // so it resolves nothing: no_store.
        $response = $this->bearer($this->merchantB)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the operator's refusal -----------------------------------------------------------------

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
        ]);

        $response = $this->bearer($this->operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    public function test_an_operator_naming_a_store_reads_its_centre(): void
    {
        $order = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
        ]);

        $response = $this->bearer($this->operator)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $this->assertContains((int) $order->id, array_column($response->json('data.orders'), 'id'));
    }

    // ---- the token-boundary trap ----------------------------------------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-ordfu@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-ordfu@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- a healthy order is not listed ----------------------------------------------------------

    public function test_a_healthy_order_is_not_listed(): void
    {
        $healthy = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::STATE_SHIPPED,
            'payment_status' => 'Paid',
            'product_order_id' => 'HEALTHY',
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);
        $response->assertOk();

        $this->assertNotContains(
            (int) $healthy->id,
            array_column($response->json('data.orders'), 'id'),
            'a shipped-and-paid order is not waiting on the merchant; the centre is not the order list.'
        );
    }

    // ---- a row carries every reason that applies, with its heading and next step -----------------

    public function test_a_row_carries_every_reason_with_a_heading_and_a_next_step(): void
    {
        // Partially paid AND the payment column says paid AND a return is pending: three reasons.
        $order = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::STATE_PARTIALLY_PAID,
            'payment_status' => 'Paid',
            'return_status' => OrderFollowUp::RETURN_REQUEST_PENDING,
            'product_order_id' => 'MULTI',
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);
        $response->assertOk();

        $row = collect($response->json('data.orders'))->firstWhere('id', (int) $order->id);
        $this->assertNotNull($row);

        $keys = array_column($row['reasons'], 'key');
        // Returned in the engine's declared urgency order, most urgent first.
        $this->assertSame(
            [
                OrderFollowUp::PAYMENT_CONTRADICTS,
                OrderFollowUp::RETURN_REQUESTED,
                OrderFollowUp::PARTIALLY_PAID,
            ],
            $keys,
            'the reasons must travel in OrderFollowUp::REASONS order so the app and the server cannot '
            . 'disagree about which is most urgent.'
        );

        // Each reason carries a server-composed heading and a one-line next step, not a raw key.
        foreach ($row['reasons'] as $reason) {
            $this->assertNotSame($reason['key'], $reason['label'], 'a reason printed its raw key as a heading');
            $this->assertNotSame('', $reason['guidance'], 'a reason carried no next step');
            $this->assertSame(OrderFollowUp::label($reason['key']), $reason['label']);
            $this->assertSame(OrderFollowUp::guidance($reason['key']), $reason['guidance']);
        }
    }

    // ---- the headings follow ?lang= -------------------------------------------------------------

    public function test_the_reason_headings_follow_the_requested_language(): void
    {
        $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
        ]);

        $en = $this->bearer($this->merchantA)->getJson(self::URI . '?lang=en');
        $ar = $this->bearer($this->merchantA)->getJson(self::URI . '?lang=ar');

        $en->assertJsonPath('data.locale', 'en');
        $ar->assertJsonPath('data.locale', 'ar');

        $enLabel = $en->json('data.orders.0.reasons.0.label');
        $arLabel = $ar->json('data.orders.0.reasons.0.label');
        $this->assertIsString($enLabel);
        $this->assertIsString($arLabel);
        $this->assertNotSame($enLabel, $arLabel,
            'the reason heading did not change with the language, so the server-side translation is '
            . 'not keyed on ?lang= (the admin API runs no SetLocate).');
    }

    // ---- NO MONEY travels on this door ----------------------------------------------------------

    public function test_no_money_key_travels_on_the_envelope(): void
    {
        $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::STATE_PARTIALLY_PAID,
            'payment_status' => 'Unpaid',
            'final_price' => 9999,
        ]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);
        $response->assertOk();

        foreach ($response->json('data.orders') as $row) {
            foreach (['price', 'final_price', 'total', 'amount', 'currency', 'currency_code', 'paid', 'value'] as $money) {
                $this->assertArrayNotHasKey($money, $row, "a follow-up row carried a money key `$money`");
            }
        }
    }

    // ---- an awaiting-preparation row is surfaced through the real stage table --------------------

    public function test_a_confirmed_order_nobody_has_picked_is_awaiting_preparation(): void
    {
        if (! OrderFulfilment::available()) {
            $this->markTestSkipped('ORD-008 order_fulfilment_stages is not in this schema.');
        }

        $waiting = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
            'payment_status' => 'Paid',
            'product_order_id' => 'WAITING',
        ]);
        $underWay = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
            'payment_status' => 'Paid',
            'product_order_id' => 'UNDERWAY',
        ]);
        $this->assertTrue(
            (new OrderFulfilment)->record($this->storeA, $underWay->id, FulfilmentStage::PICKED, $this->merchantA->id),
            'the ORD-008 stage was not recorded, so the negative half of this case would pass wrongly.'
        );

        $response = $this->bearer($this->merchantA)->getJson(self::URI);
        $response->assertOk();

        $ids = array_column($response->json('data.orders'), 'id');
        $this->assertContains((int) $waiting->id, $ids, 'a confirmed order nobody has picked is waiting.');
        $this->assertNotContains((int) $underWay->id, $ids, 'an order already picked is being worked on.');

        $waitingRow = collect($response->json('data.orders'))->firstWhere('id', (int) $waiting->id);
        $this->assertContains(OrderFollowUp::AWAITING_PREPARATION, array_column($waitingRow['reasons'], 'key'));
    }

    // ---- READ ONLY: a GET mutates no order and mints no row -------------------------------------

    public function test_the_read_writes_nothing(): void
    {
        $order = $this->makeOrder($this->storeAModel, [
            'delivered_status' => FulfilmentStateMachine::PENDING,
            'payment_status' => 'Unpaid',
        ]);

        $ordersBefore = (int) DB::table('orders')->where('store_id', $this->storeA)->count();
        $statusBefore = DB::table('orders')->where('id', $order->id)->value('delivered_status');

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame(
            $ordersBefore,
            (int) DB::table('orders')->where('store_id', $this->storeA)->count(),
            'a read of the centre minted or removed an order row'
        );
        $this->assertSame(
            $statusBefore,
            DB::table('orders')->where('id', $order->id)->value('delivered_status'),
            'a read of the centre changed an order status — a GET must write nothing'
        );
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
