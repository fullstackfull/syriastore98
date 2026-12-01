<?php

namespace Tests\Unit\Security;

use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\OrderStateChangeAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "THE ASSIGNED DRIVER", AS ONE PREDICATE.  `J21`'s shared half.
 * =================================================================================================
 *
 * `J21` ("No -- the courier may not declare a return", owner, 2026-11-30) needs each door to know
 * whether the caller is the COURIER of the order in front of it. That fact was already limb 1 of
 * `OrderStateChangeAuthorization::allows()`; it is now the named method
 * `callerIsAssignedDriver()`, which `allows()` itself calls, so there is ONE spelling and the
 * authorization limb and the vocabulary gate cannot come to disagree about who the courier is.
 *
 * WHY THIS FILE EXISTS, AND IT IS A FINDING ABOUT THE CHANGE RATHER THAN A FORMALITY. Extracting the
 * limb created a method whose ASSIGNMENT COMPARISON nothing in the repository could see fail. The
 * three doors resolve ownership FIRST -- `resolveChangeableOrder()` and `resolveViewableOrder()`
 * both refuse a driver whose id is not in `orders.deliveryboy_id` -- so dropping
 * `(int) $order->deliveryboy_id === (int) $boy->id` from this method leaves every HTTP case green:
 * a foreign driver still gets `Order not found.` from the resolver, for a different reason. Measured
 * by trying exactly that mutation (`J21/13` in `tests/Support/bin/mutate-j21-p25k04.py`) and finding
 * no test to catch it. So the predicate is driven HERE, where no resolver stands in front of it.
 *
 * THE GUARD IS LOGGED IN THE WAY `CustomAuth` DOES IT -- `auth('deliveryboy')->login($tokenable)`,
 * leaving the DEFAULT guard alone. `actingAs($driver, 'deliveryboy')` would make `deliveryboy` the
 * default guard, which is not what a real request looks like and is the shape `CLAUDE.md` records as
 * hiding a defect.
 */
class J21AssignedDriverLimbTest extends TestCase
{
    use RefreshDatabase;

    private function merchantAndStore(): array
    {
        $merchant = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);

        $store = Store::create([
            'name' => 'J21 Store', 'email' => 'j21-limb-' . uniqid() . '@example.test',
            'theme_id' => 'stylique', 'slug' => 'j21-limb-' . uniqid(),
            'created_by' => $merchant->id, 'is_active' => 1,
        ]);

        return [$merchant, $store];
    }

    private function driver(User $merchant, Store $store): DeliveryBoy
    {
        return DeliveryBoy::forceCreate([
            'name' => 'Driver', 'email' => 'j21-limb-drv-' . uniqid() . '@example.test',
            'password' => bcrypt('driver-password-not-a-credential'),
            'created_by' => $merchant->id, 'store_id' => $store->id,
        ]);
    }

    /** An order-shaped value, so this file needs no `orders` row and no fixture skip. */
    private function orderCarrying(?int $deliveryboyId, int $storeId): object
    {
        return (object) ['id' => 1, 'store_id' => $storeId, 'deliveryboy_id' => $deliveryboyId];
    }

    public function test_the_assigned_driver_is_recognised(): void
    {
        [$merchant, $store] = $this->merchantAndStore();
        $driver = $this->driver($merchant, $store);

        auth('deliveryboy')->login($driver);

        $this->assertTrue(
            OrderStateChangeAuthorization::callerIsAssignedDriver(
                $this->orderCarrying((int) $driver->id, (int) $store->id)
            ),
            'The courier named in `orders.deliveryboy_id` was not recognised as the assigned driver, '
            . 'so `allows()` limb 1 refuses every driver on the platform and the J21 gate never '
            . 'fires for the principal it is about.'
        );
    }

    /**
     * THE ASSIGNMENT COMPARISON ITSELF. Without it, "is a driver signed in" and "is this order's
     * courier" become the same question, and `allows()` -- the predicate four order doors share --
     * admits any driver to any order.
     */
    public function test_a_driver_who_is_not_this_orders_courier_is_not_recognised(): void
    {
        [$merchant, $store] = $this->merchantAndStore();
        $mine = $this->driver($merchant, $store);
        $theirs = $this->driver($merchant, $store);

        auth('deliveryboy')->login($mine);

        $order = $this->orderCarrying((int) $theirs->id, (int) $store->id);

        $this->assertFalse(
            OrderStateChangeAuthorization::callerIsAssignedDriver($order),
            'A driver was recognised as the courier of an order assigned to a DIFFERENT driver. '
            . 'The doors\' own resolvers refuse that caller first, so this widening is invisible to '
            . 'an HTTP test -- which is why it is driven here.'
        );

        $this->assertFalse(
            OrderStateChangeAuthorization::allows($order),
            '`allows()` -- the predicate api/admin/status-change, api/{slug}/order-cancel and both '
            . 'storefront order doors share -- admitted a driver to another driver\'s order.'
        );
    }

    public function test_an_unassigned_order_has_no_courier(): void
    {
        [$merchant, $store] = $this->merchantAndStore();
        $driver = $this->driver($merchant, $store);

        auth('deliveryboy')->login($driver);

        foreach ([null, 0] as $value) {
            $this->assertFalse(
                OrderStateChangeAuthorization::callerIsAssignedDriver(
                    $this->orderCarrying($value, (int) $store->id)
                ),
                'An order whose `deliveryboy_id` is ' . var_export($value, true) . ' resolved a '
                . 'courier. `0` is the column\'s own default for an unassigned order.'
            );
        }
    }

    public function test_nobody_signed_in_is_not_a_courier(): void
    {
        [$merchant, $store] = $this->merchantAndStore();
        $driver = $this->driver($merchant, $store);

        $this->assertFalse(
            OrderStateChangeAuthorization::callerIsAssignedDriver(
                $this->orderCarrying((int) $driver->id, (int) $store->id)
            ),
            'The predicate answered true with no `deliveryboy` session at all.'
        );
    }

    public function test_an_absent_order_has_no_courier(): void
    {
        [$merchant, $store] = $this->merchantAndStore();
        auth('deliveryboy')->login($this->driver($merchant, $store));

        $this->assertFalse(OrderStateChangeAuthorization::callerIsAssignedDriver(null),
            'A null order resolved a courier, so a door that lost its row would run the J21 gate '
            . 'against nothing.');
    }

    /**
     * AND A `User` IS NEVER A COURIER. The merchant and the platform operator reach these doors on
     * the `web` guard; if this predicate saw them, the J21 refusal would reach the merchant and the
     * operator, which is the opposite of the decision.
     */
    public function test_a_panel_user_is_not_a_courier(): void
    {
        [$merchant, $store] = $this->merchantAndStore();
        $driver = $this->driver($merchant, $store);

        auth()->login($merchant);

        $this->assertFalse(
            OrderStateChangeAuthorization::callerIsAssignedDriver(
                $this->orderCarrying((int) $driver->id, (int) $store->id)
            ),
            'A `User` on the `web` guard was recognised as the order\'s courier, so the J21 gate '
            . 'would refuse the merchant and the platform operator a return.'
        );
    }
}
