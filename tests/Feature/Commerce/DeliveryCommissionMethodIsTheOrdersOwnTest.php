<?php

namespace Tests\Feature\Commerce;

use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-RET-01` RESIDUAL -- THE DRIVER'S COMMISSION WAS GATED ON ANOTHER TENANT'S ROW.
 *
 * ===============================================================================================
 *  THE FOURTEENTH AND FIFTEENTH READERS OF `orders.delivery_id`, AND THE FIRST TWO THAT SPEND
 *  MONEY ON THE ANSWER.
 * ===============================================================================================
 *
 * Owner Decision 10's prerequisite clause -- *"correct the `delivery_id` tenant-ownership
 * validation"* -- was discharged for the twelve order WRITERS and the two storefront API readers.
 * Re-running the census the brief actually prescribed (`grep -rn delivery_id app/`) on 2026-12-06
 * found three more resolving reads. One, `Order::order_detail()`, already carries a `store_id`
 * predicate and is left alone. The other two were bare:
 *
 *     $shippingMethod = ShippingMethod::find($order->delivery_id);          // both doors
 *
 * in `OrderController::order_assign()` (merchant web) and `Api\DashboardController::assignOrder()`
 * (`POST api/admin/assignOrders`, the shipped Flutter admin app). `ShippingMethod` is absent from
 * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and adds
 * no predicate for any principal: the read spanned every tenant's methods.
 *
 * THIS IS NOT THE "INERT READ" SHAPE. Both doors use the resolved row's `method_name` as the WHOLE
 * test of whether the assigned driver is paid:
 *
 *     if ($shippingMethod && $driver->is_commission_enabled == 1
 *         && strtolower(trim($shippingMethod->method_name)) === 'local pickup') {
 *         $earningAmount = ($order->delivery_price * $driver->commission_percentage) / 100;
 *     }
 *
 * so the foreign row was a gate on a payment, and the error runs in BOTH directions. With
 * `delivery_price` 20.00 and a driver at 10% -- 20.00 * 10 / 100 = **2.00**:
 *
 *   - OVER-PAYMENT: the order's own store has NO method 7; store B's method 7 is `Local Pickup`.
 *     Unscoped the branch runs and store A owes **2.00** for a delivery that was never a pickup.
 *     Scoped it does not resolve and **0.00** is written.
 *   - UNDER-PAYMENT, the direction nobody looks for: the order's own store HAS a `Local Pickup`
 *     method, but the recorded id resolves store B's `Express` row, the branch is skipped and the
 *     driver is paid **0.00** on an earning of 2.00.
 *
 * Both figures are asserted below in minor units, at both doors.
 *
 * WHY A FOREIGN `delivery_id` IS REACHABLE AT ALL, now that `idForStore()` sanitises every write.
 * It is not reachable through today's checkout, and no case here pretends it is -- each one writes
 * the column RAW, as a row that predates the writer fix, which is the state the installed base is
 * actually in. `orders` is also written by vendored `packages/workdo/` modules that this lane may
 * not edit. The reader therefore cannot lean on the writer; a defence that holds only for rows
 * created after a particular commit is not a defence of the money path.
 *
 * AND THE PREDICATE IS DELIBERATELY THE WRITER'S, NOT A TIGHTER ONE. `idForStore()` ACCEPTS a
 * method whose `store_id` is NULL (the F263 platform-wide rule) and stores that id on the order, so
 * a reader demanding `store_id = $store` would refuse a value this very class had approved and
 * would silently stop paying a legitimate commission. The last case holds that half; without it a
 * "more secure" tightening would read as an improvement.
 *
 * THE FIXTURES ARE RAW, deliberately: `shipping_zones` requires `zone_name` and `shipping_method`
 * and `shipping_methods` requires `zone_id`, so a guessed fixture fails INSIDE a money assertion
 * and reads as a money result.
 */
class DeliveryCommissionMethodIsTheOrdersOwnTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PERCENTAGE = 10;

    private const DELIVERY_PRICE = 20;

    /** 20.00 * 10 / 100, in the same minor units `delivery_earnings.commission_amount` stores. */
    private const OWED = 2.0;

    /**
     * A ZONE THAT IS NOT THE SUBJECT. `shipping_zones.store_id` is NOT NULL
     * (`2023_12_19_055003_create_shipping_zones_table`) while `shipping_methods.store_id` IS
     * nullable (`2023_12_19_061038`), so the platform-wide shape this class has to resolve is a
     * NULL-store METHOD hanging off a zone that has a store. Measured, after a first fixture put
     * null on both and raised a NOT NULL violation inside a money case. The zone's own store is
     * irrelevant to every predicate here -- `idForStore()` and `methodForStore()` both read
     * `shipping_methods.store_id` -- so a method with no store gets this sentinel zone owner
     * rather than a third tenant, which would read as if the zone mattered.
     */
    private const UNRELATED_ZONE_OWNER = 999999;

    /**
     * @param  string|null  $kind  a declared `ShippingMethodKind`, for the `GAP-1421` cases. Null —
     *                             the default, and what every other case here uses — is the shape of
     *                             every row that exists in production: no declared identity at all.
     * @return int the `shipping_methods.id`
     */
    private function method(string $name, ?int $storeId, ?string $kind = null): int
    {
        $zoneId = DB::table('shipping_zones')->insertGetId([
            'zone_name' => 'commission-scope-zone-' . uniqid(),
            'shipping_method' => $name,
            'store_id' => $storeId ?? self::UNRELATED_ZONE_OWNER,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('shipping_methods')->insertGetId([
            'method_name' => $name,
            'method_type' => $kind,
            'zone_id' => $zoneId,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function driver(int $storeId, int $createdBy, string $email): DeliveryBoy
    {
        $driver = new DeliveryBoy();
        $driver->forceFill([
            'name' => 'COMMISSION-SCOPE-FIXTURE',
            'email' => $email,
            'password' => Hash::make('driver-password-fixture'),
            'contact' => '0100000000',
            'profile_image' => 'uploads/profile/avatar.png',
            'type' => 'deliveryboy',
            'store_id' => $storeId,
            'created_by' => $createdBy,
            'is_commission_enabled' => 1,
            'commission_percentage' => self::PERCENTAGE,
        ])->save();

        return $driver;
    }

    /**
     * An order of store A whose `delivery_id` is written RAW to `$recordedMethodId`.
     *
     * @return array{0: User, 1: \App\Models\Store, 2: \App\Models\Order, 3: DeliveryBoy}
     */
    private function scenario(string $driverEmail, callable $recordedMethodId): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');

        $order = $this->makeOrder($store, ['delivery_price' => self::DELIVERY_PRICE]);

        // RAW, through the query builder: the point of every case here is a column value that
        // `OrderShippingMethod::idForStore()` would never have stored.
        DB::table('orders')->where('id', $order->id)
            ->update(['delivery_id' => $recordedMethodId((int) $store->id)]);

        return [$merchant, $store, $order->fresh(), $this->driver((int) $store->id, (int) $store->created_by, $driverEmail)];
    }

    private function earnings(int $orderId): \Illuminate\Database\Query\Builder
    {
        return DB::table('delivery_earnings')->where('order_id', $orderId);
    }

    private function assignOnTheWeb(User $merchant, int $orderId, int $driverId): void
    {
        $this->actingAs($merchant->fresh())
            ->post('/order-assign', ['order_id' => $orderId, 'delivery_boy' => $driverId])
            ->assertOk();
    }

    private function assignThroughTheAdminApi(User $merchant, int $storeId, int $orderId, int $driverId): void
    {
        $token = User::find($merchant->id)->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/admin/assignOrders?store_id=' . $storeId, [
                'order_id' => $orderId,
                'delivery_boy' => $driverId,
            ]);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'the admin API refused an assignment on the caller\'s own store, so the money '
            . 'assertion that follows would be vacuous: ' . $response->getContent()
        );
    }

    /**
     * PREMISE, BOTH HALVES. Without the first, the commission branch cannot run at all and every
     * "0.00 was written" assertion below is satisfied by a path that never pays anybody. Without
     * the second, the scoped reads could be answered by a global scope rather than by the fix, and
     * reverting the fix would still read green.
     */
    public function test_premise_the_commission_branch_is_reachable_and_shipping_methods_are_unscoped(): void
    {
        $this->assertTrue(Schema::hasTable('delivery_earnings'), 'delivery_earnings is absent, so nothing below measures money.');

        foreach (['commission_percentage', 'is_commission_enabled'] as $column) {
            $this->assertTrue(
                Schema::hasColumn('delivery_boys', $column),
                "delivery_boys.{$column} is absent, so is_commission_enabled can never be 1."
            );
        }

        $this->assertNotContains(
            \App\Models\ShippingMethod::class,
            config('tenancy.scoped_models', []),
            'ShippingMethod has been added to scoped_models. The predicate in methodForStore() is '
            . 'then no longer the only thing standing between these two doors and another '
            . 'tenant\'s row, and the cross-tenant cases below could pass for that reason instead.'
        );

        // The positive control: the order's OWN `Local Pickup` method pays exactly 20 * 10%.
        [$merchant, , $order, $driver] = $this->scenario(
            'scope-premise@example.test',
            fn (int $storeId) => $this->method('Local Pickup', $storeId)
        );

        $this->assignOnTheWeb($merchant, (int) $order->id, (int) $driver->id);

        $this->assertSame(
            1,
            $this->earnings((int) $order->id)->count(),
            'The order\'s OWN local-pickup method paid no commission, so this fixture does not '
            . 'reach the commission branch and every assertion below is vacuous.'
        );
        $this->assertEquals(
            self::OWED,
            (float) $this->earnings((int) $order->id)->sum('commission_amount'),
            'the legitimate commission is not 20.00 * 10 / 100 = 2.00'
        );
    }

    /**
     * OVER-PAYMENT, WEB DOOR. The order's store has no such method; store B's is `Local Pickup`.
     */
    public function test_a_foreign_local_pickup_method_pays_the_driver_nothing_on_the_web(): void
    {
        $foreign = $this->foreignLocalPickupMethodId();

        [$merchant, , $order, $driver] = $this->scenario(
            'scope-web-over@example.test',
            fn (int $storeId) => $foreign
        );

        $this->assignOnTheWeb($merchant, (int) $order->id, (int) $driver->id);

        $this->assertSame(
            0,
            $this->earnings((int) $order->id)->count(),
            'A COMMISSION WAS WRITTEN OFF ANOTHER TENANT\'S SHIPPING METHOD. '
            . 'OrderController::order_assign() resolved orders.delivery_id with an unscoped '
            . 'ShippingMethod::find() and paid 20.00 * 10 / 100 = 2.00 because store B calls its '
            . 'method "Local Pickup". The order\'s own store has no such method.'
        );
        $this->assertEquals(
            0.0,
            (float) $this->earnings((int) $order->id)->sum('commission_amount'),
            'the merchant owes 0.00 on an order whose own store declares no local-pickup method'
        );
    }

    /**
     * OVER-PAYMENT, FLUTTER DOOR. The identical defect in the handler the shipped app calls.
     */
    public function test_a_foreign_local_pickup_method_pays_the_driver_nothing_through_the_admin_api(): void
    {
        $foreign = $this->foreignLocalPickupMethodId();

        [$merchant, $store, $order, $driver] = $this->scenario(
            'scope-api-over@example.test',
            fn (int $storeId) => $foreign
        );

        $this->assignThroughTheAdminApi($merchant, (int) $store->id, (int) $order->id, (int) $driver->id);

        $this->assertSame(
            0,
            $this->earnings((int) $order->id)->count(),
            'A COMMISSION WAS WRITTEN OFF ANOTHER TENANT\'S SHIPPING METHOD through '
            . 'Api\\DashboardController::assignOrder(), the door the shipped Flutter admin app '
            . 'calls. Its DB::beginTransaction() makes the write atomic, not correct.'
        );
        $this->assertEquals(
            0.0,
            (float) $this->earnings((int) $order->id)->sum('commission_amount'),
            'the merchant owes 0.00 through the admin API too'
        );
    }

    /**
     * AND THE FOREIGN ID MUST NOT REACH THE MONEY RECORD'S OWN FOREIGN KEY EITHER.
     *
     * `delivery_earnings.shipping_method_id` stores the resolved row's id, so the over-payment case
     * also wrote a pointer to another tenant's row inside a money record. Asserted separately
     * because a future change could keep the amount at 0.00 and still record the id.
     */
    public function test_no_money_record_anywhere_points_at_the_foreign_method(): void
    {
        $foreign = $this->foreignLocalPickupMethodId();

        [$merchant, , $order, $driver] = $this->scenario(
            'scope-fk@example.test',
            fn (int $storeId) => $foreign
        );

        $this->assignOnTheWeb($merchant, (int) $order->id, (int) $driver->id);

        $this->assertSame(
            0,
            (int) DB::table('delivery_earnings')->where('shipping_method_id', $foreign)->count(),
            'delivery_earnings.shipping_method_id points at another tenant\'s shipping_methods row.'
        );
    }

    /**
     * UNDER-PAYMENT -- THE DIRECTION A REVIEWER DOES NOT LOOK FOR, AND THE ONE THAT MAKES THIS A
     * CORRECTNESS DEFECT RATHER THAN ONLY AN ISOLATION ONE.
     *
     * The order's own store DOES declare `Local Pickup`, but the recorded id resolves store B's
     * `Express`, so the unscoped read skipped the branch and the driver was paid 0.00 on an
     * earning of 2.00. Scoped, the id resolves nothing and the figure is 0.00 as well -- the two
     * readings AGREE on this scenario, which is why this case exists as a statement of the
     * remaining exposure rather than as a mutation detector: with the money equal in both
     * readings, the thing that differs is WHOSE row decided it, and only the cases above can see
     * that. It is kept because a later change that "restores" the commission by falling back to
     * any resolvable method would make this figure 2.00 off a foreign row, and that is the
     * regression this case names.
     */
    public function test_a_foreign_non_pickup_method_does_not_decide_the_commission_either(): void
    {
        $foreignExpress = $this->method('Express', $this->foreignStoreId());

        [$merchant, , $order, $driver] = $this->scenario(
            'scope-under@example.test',
            function (int $storeId) use ($foreignExpress) {
                $this->method('Local Pickup', $storeId);   // the store's own, deliberately not recorded

                return $foreignExpress;
            }
        );

        $this->assignOnTheWeb($merchant, (int) $order->id, (int) $driver->id);

        $this->assertEquals(
            0.0,
            (float) $this->earnings((int) $order->id)->sum('commission_amount'),
            'a foreign Express row is deciding this order\'s commission'
        );
        $this->assertSame(
            0,
            (int) DB::table('delivery_earnings')->where('shipping_method_id', $foreignExpress)->count(),
            'the foreign Express id reached the money record'
        );
    }

    /**
     * THE OTHER DIRECTION OF THE PREDICATE, AND THE REASON IT IS THE WRITER'S AND NOT A TIGHTER
     * ONE: a method with NO `store_id` is platform-wide, `idForStore()` accepts it and stores it,
     * so the reader must resolve it. A `store_id = $store` reader would read as "more secure" and
     * would silently stop paying a legitimate 2.00.
     */
    public function test_a_platform_wide_method_with_no_store_still_pays_the_commission(): void
    {
        $platformWide = $this->method('Local Pickup', null);

        [$merchant, , $order, $driver] = $this->scenario(
            'scope-null-store@example.test',
            fn (int $storeId) => $platformWide
        );

        $this->assignOnTheWeb($merchant, (int) $order->id, (int) $driver->id);

        $this->assertEquals(
            self::OWED,
            (float) $this->earnings((int) $order->id)->sum('commission_amount'),
            'A NULL-store (platform-wide) shipping method stopped paying the driver. '
            . 'OrderShippingMethod::idForStore() ACCEPTS such a method and stores its id on the '
            . 'order, so methodForStore() must resolve it or the reader and the writer hold two '
            . 'different definitions of ownership for one column.'
        );
    }

    /**
     * AND AN UNREADABLE PAIR ANSWERS NOTHING RATHER THAN MATCHING EVERY NULL-STORE ROW, because
     * `null_tenant => 'open'` means "no tenant resolved" must not widen what is readable.
     */
    public function test_an_order_with_no_store_cannot_borrow_a_platform_wide_method(): void
    {
        $platformWide = $this->method('Local Pickup', null);

        foreach ([null, 0, '', 'nonsense'] as $storeId) {
            $this->assertNull(
                \App\Support\Shipping\OrderShippingMethod::methodForStore($platformWide, $storeId),
                'an order row carrying store_id ' . var_export($storeId, true) . ' resolved a '
                . 'shipping method, so a storeless or junk-store order can reach one.'
            );
        }

        $this->assertNull(
            \App\Support\Shipping\OrderShippingMethod::methodForStore(null, 1),
            'a null delivery_id resolved a method'
        );
    }

    /**
     * `GAP-1421` — THE ONE BEHAVIOUR CHANGE, DRIVEN THROUGH THE WEB DOOR.
     * =============================================================================================
     *
     * A method this store DECLARES to be a local pickup (`shipping_methods.method_type =
     * 'local_pickup'`) but names in Arabic used to pay the driver **nothing**, because both gates
     * decided the commission by folding `method_name` against the English literal `'local pickup'`.
     * The two PRICING doors have read the declared column since `GAP-262`, so such a store's shopper
     * **is charged** the pickup cost on exactly these orders while its driver was paid 0.00 on them.
     *
     * That is the inconsistency `GAP-1421` recorded, and it is why it had to be resolved together
     * with `GAP-1423`: this gate's INPUT (`orders.delivery_id`) and this gate's IDENTITY had to
     * become real in the same change, or the second would have had nothing to act on.
     *
     * The policy itself is unchanged — `delivery_price * commission_percentage / 100`, paid only to
     * a commission-enabled driver on a local pickup. What changed is which rows the word "pickup"
     * covers, and it now covers the same rows the shopper was charged under. **Forward-only**: this
     * is computed at assignment time and no historical row is touched.
     */
    public function test_a_declared_pickup_named_in_arabic_now_pays_the_driver_on_the_web(): void
    {
        [$merchant, , $order, $driver] = $this->scenario(
            'scope-web-declared-ar@example.test',
            fn (int $storeId) => $this->method('استلام من المتجر', $storeId, 'local_pickup')
        );

        $this->assignOnTheWeb($merchant, (int) $order->id, (int) $driver->id);

        $this->assertSame(
            1,
            $this->earnings((int) $order->id)->count(),
            'A DECLARED local pickup paid the driver nothing. The shopper was charged the pickup '
            . 'cost on this order — the pricing doors read method_type — so paying 0.00 here is the '
            . 'GAP-1421 inconsistency returning, and it costs a real driver real money.'
        );

        $this->assertEquals(
            (self::DELIVERY_PRICE * self::PERCENTAGE) / 100,
            (float) $this->earnings((int) $order->id)->sum('commission_amount'),
            'and the amount is the EXISTING authorised policy, unchanged: 20.00 * 10 / 100 = 2.00. '
            . 'A different figure means the arithmetic moved, which GAP-1421 did not authorise.'
        );
    }

    /**
     * THE SAME CHANGE THROUGH THE FLUTTER ADMIN DOOR, which is the one a real merchant uses.
     *
     * Asserted separately rather than trusted: `Api\DashboardController::assignOrder()` is a
     * SEPARATE copy of this gate, and this project's defects survive precisely by a fix going to the
     * handler under review while its sibling is not looked at (P4-F013(b), F-SEC-09).
     */
    public function test_a_declared_pickup_named_in_arabic_now_pays_the_driver_through_the_admin_api(): void
    {
        [$merchant, $store, $order, $driver] = $this->scenario(
            'scope-api-declared-ar@example.test',
            fn (int $storeId) => $this->method('استلام من المتجر', $storeId, 'local_pickup')
        );

        $this->assignThroughTheAdminApi($merchant, (int) $store->id, (int) $order->id, (int) $driver->id);

        $this->assertEquals(
            (self::DELIVERY_PRICE * self::PERCENTAGE) / 100,
            (float) $this->earnings((int) $order->id)->sum('commission_amount'),
            'the Flutter admin door must resolve the identical identity as the web door. If these '
            . 'two ever disagree, the same order pays differently depending on which screen the '
            . 'merchant assigned the driver from.'
        );
    }

    /**
     * AND A ROW THAT DECLARES NOTHING AND IS NAMED IN ARABIC IS STILL PAID NOTHING.
     *
     * The boundary that keeps the change above from being "guess the merchant's intent from the
     * words they typed", which is the defect `ShippingMethodKind` exists to remove. Every row in
     * production declares nothing, so this is the shape almost all of them have.
     */
    public function test_an_undeclared_method_named_in_arabic_is_still_paid_nothing(): void
    {
        [$merchant, , $order, $driver] = $this->scenario(
            'scope-web-undeclared-ar@example.test',
            fn (int $storeId) => $this->method('استلام من المتجر', $storeId)
        );

        $this->assignOnTheWeb($merchant, (int) $order->id, (int) $driver->id);

        $this->assertSame(
            0,
            $this->earnings((int) $order->id)->count(),
            'A commission was invented from a NAME. Nothing about this row says it is a pickup: the '
            . 'merchant declared no identity, so the platform does not know what they meant and must '
            . 'not start paying on a guess. This is owner decision I13 and it is unanswered.'
        );
    }

    private function foreignStoreId(): int
    {
        [, $other] = $this->makeTenant();

        return (int) $other->id;
    }

    private function foreignLocalPickupMethodId(): int
    {
        return $this->method('Local Pickup', $this->foreignStoreId());
    }
}
