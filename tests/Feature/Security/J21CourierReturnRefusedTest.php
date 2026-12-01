<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\FulfilmentStateMachine as SM;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * `J21` — THE COURIER MAY NOT DECLARE A RETURN.  OWNER DECISION, 2026-11-30.
 * =================================================================================================
 *
 * THE RULING, verbatim from `docs/development/OWNER-DECISION-PACKAGE.md`'s *DECIDED 2026-11-30
 * (batch six)* table: **"No — the courier may not declare a return."** Its authorising sentence is
 * *"Remove `return` from the `DeliveryBoy`'s permitted transitions out of `STATE_SHIPPED`"*, and the
 * reason given with it is that *"a return credits stock and reverses the merchant's entitlement"*
 * while *"no vocabulary rule and no permission applies to a `DeliveryBoy` on that path — a third
 * party to the merchant, admitted with no permission at all, holding a Sanctum token that never
 * expires."* The cost is named in the decision and accepted by the owner: *"a genuine doorstep
 * refusal has no path and the courier must contact the merchant."* The decision also forbids the
 * alternative it declined — *"do not build an intermediate claim state"* — so nothing here records
 * a courier's return claim anywhere.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THREE DOORS AND NOT ONE ROW OF A MATRIX
 * -------------------------------------------------------------------------------------------------
 *
 * `FulfilmentStateMachine::PERMITTED` is the ORDER's vocabulary, shared by every principal: editing
 * `PERMITTED[STATE_SHIPPED]` would take `return` away from the MERCHANT too, and the owner narrowed
 * the COURIER. So the rule is a principal rule — `FulfilmentStateMachine::refusalForDriver()`, the
 * exact shape `refusalForShopper()` already has for the other third-party principal — and it is
 * asked at each door where a `DeliveryBoy` can reach a return. Measured on `355e932a6`, before the
 * rule existed, there are exactly three:
 *
 *   `POST api/admin/status-change`          `DashboardController::statusChange` — `delivered=return`
 *                                           through the shared writer: `delivered_status` 6 -> 3,
 *                                           `return_status` 0 -> 1, `return_date` stamped.
 *   `POST api/{slug}/order-status-change`   `ApiController::order_status_change` — identical row
 *                                           effect; the shopper is already narrowed here and the
 *                                           driver was not.
 *   `POST api/{slug}/product-return`        `ApiController::product_return` — the LINE-level return,
 *                                           and the more expensive one: it CREDITS
 *                                           `products.product_stock` and SUBTRACTS the line from
 *                                           `orders.final_price`.
 *
 * TWO DOORS THAT LOOK LIKE A FOURTH AND ARE NOT, measured rather than assumed, so a later reader
 * does not re-open them: `DashboardController::updateStatus` (`api/admin/orders/update-status`, the
 * endpoint the shipped Flutter app actually calls) refuses a non-`User` outright — `! $actor
 * instanceof User` answers 403 before its `case 3` arm — and `OrderController::order_status_change`
 * (the web panel) calls `$this->authorize('updateStatus', $order)`, an `OrderPolicy` ability that
 * takes a `User`. Neither admits a `DeliveryBoy` at all. `Api\DeliverySyriaOrderController` DOES
 * write `delivered_status = 3`, but its principal is whoever holds the merchant's
 * `deliverysyria_secret` — not a `DeliveryBoy` — and the decision's own words name the
 * `DeliveryBoy`; extending a narrowing to a different principal by analogy is exactly what that
 * entry's *"Why it is yours"* row reserves to the owner. It is reported, not changed.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE REFUSAL IS NOT SCOPED TO `STATE_SHIPPED`
 * -------------------------------------------------------------------------------------------------
 *
 * The ruling is *"the courier may not declare a return"*; the sentence beside it names the state the
 * question was asked about. A refusal scoped to `6 -> return` alone is one request away from the
 * same row, and this codebase has measured that composition twice already (`2 -> 0 -> 1` and
 * `1 -> 0 -> 2` on the courier webhook): `PERMITTED[STATE_SHIPPED]` holds `delivered`, and
 * `PERMITTED[STATE_DELIVERED]` holds `return`, so a driver refused `6 -> return` would land
 * `6 -> delivered -> return` instead. `test_the_two_hop_composition_is_refused_as_well` drives that
 * pair, and `test_a_driver_cannot_declare_a_return_out_of_delivered` drives the one-hop version.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THIS FILE AVOIDS PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * READ RAW. `Order` and `Product` are `Cachable` and the suite runs under `CACHE_STORE=array`, so
 * every state assertion goes through `DB::table()`.
 *
 * KEYED ON THE REASON, NOT THE STATUS. Each refusal asserts the exact message and asserts that it
 * is NOT `Order not found.` — the ownership refusal — because a permission refusal reading as "no
 * such order" would mean the gate never ran and the driver never reached it.
 *
 * AND EVERY REFUSAL HAS A CONTROL BESIDE IT. The merchant, the platform operator and the driver's
 * own legitimate words are driven on byte-identical fixtures: a gate that refused everybody would
 * satisfy every hostile case in this file and break the product, which is the failure mode this
 * project has shipped twice.
 */
class J21CourierReturnRefusedTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The refusal all three doors already answer for a principal who may not change the order. */
    private const REFUSED = 'You do not have permission to perform this action.';

    /** The ownership refusal, which must NOT be what the new gate answers. */
    private const NOT_YOURS = 'Order not found.';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::forget('admin_details');
    }

    // ---------------------------------------------------------------------------------------------
    //  FIXTURES
    // ---------------------------------------------------------------------------------------------

    private function productIn(Store $store, User $owner, int $stock): Product
    {
        return Product::forceCreate([
            'name' => 'j21-' . uniqid(), 'slug' => 'j21-' . uniqid(),
            'product_stock' => $stock, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 50, 'sale_price' => 50, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $owner->id,
        ]);
    }

    /**
     * A PAID order of the merchant's store carrying one returnable line, in the state given.
     *
     * `payment_status = 'Paid'` is load-bearing for the same reason it is in
     * `Gap277StorefrontOrderStatePermissionTest`: `OrderObserver::created` writes a
     * `store_order_financials` row, so the entitlement half of a return is observable.
     */
    private function orderAt(Store $store, Product $product, int $state, int $qty = 2): Order
    {
        return $this->makeOrder($store, [
            'customer_id' => 0,
            'is_guest' => 1,
            'payment_status' => 'Paid',
            'delivered_status' => $state,
            'product_price' => 100,
            'final_price' => 100,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'variant_id' => 0, 'qty' => $qty, 'final_price' => 50,
            ]]),
        ]);
    }

    private function driverFor(User $merchant, Store $store): DeliveryBoy
    {
        return DeliveryBoy::forceCreate([
            'name' => 'Driver', 'email' => 'j21-drv-' . uniqid() . '@example.test',
            'password' => bcrypt('driver-password-not-a-credential'),
            'created_by' => $merchant->id, 'store_id' => $store->id,
        ]);
    }

    /** @return array{0: User, 1: Store, 2: DeliveryBoy, 3: Product} */
    private function tenantWithDriver(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $driver = $this->driverFor($merchant, $store);
        $product = $this->productIn($store, $merchant, 5);

        return [$merchant, $store, $driver, $product];
    }

    private function assignTo(Order $order, DeliveryBoy $driver): Order
    {
        $order->deliveryboy_id = $driver->id;
        $order->save();

        return $order;
    }

    private function token($principal): string
    {
        return $principal->createToken('j21')->plainTextToken;
    }

    // ---------------------------------------------------------------------------------------------
    //  THE THREE DOORS
    // ---------------------------------------------------------------------------------------------

    /** `POST api/admin/status-change` — the word door the driver app's own route block declares. */
    private function adminStatusChange($orderId, $word, string $bearer)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $bearer])
            ->postJson('/api/admin/status-change', ['id' => $orderId, 'delivered' => $word]);
    }

    /** `POST api/{slug}/order-status-change` — the storefront word door. */
    private function storefrontStatusChange(Store $store, $orderId, $word, string $bearer)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $bearer])
            ->postJson('/api/' . $store->slug . '/order-status-change', [
                'order_id' => $orderId,
                'order_status' => $word,
            ]);
    }

    /** `POST api/{slug}/product-return` — the line-level return door. */
    private function productReturn(Store $store, $orderId, $productId, string $bearer)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $bearer])
            ->postJson('/api/' . $store->slug . '/product-return', [
                'order_id' => $orderId,
                'product_id' => $productId,
                'variant_id' => 0,
            ]);
    }

    // ---------------------------------------------------------------------------------------------
    //  RAW READS
    // ---------------------------------------------------------------------------------------------

    private function row(Order $order): object
    {
        return DB::table('orders')->where('id', $order->id)->first();
    }

    private function stockOf(Product $product): int
    {
        return (int) DB::table('products')->where('id', $product->id)->value('product_stock');
    }

    private function financialStateOf(Order $order): ?string
    {
        $value = DB::table('store_order_financials')->where('order_id', $order->id)->value('payment_status');

        return $value === null ? null : (string) $value;
    }

    /**
     * The row is exactly where it was: no state, no return marker, no stamp, no stock, no money.
     */
    private function assertTheReturnDidNotHappen(Order $order, Product $product, int $state, int $stock, string $because): void
    {
        $fresh = $this->row($order);

        $this->assertSame($state, (int) $fresh->delivered_status,
            $because . ' -- orders.delivered_status is now ' . var_export($fresh->delivered_status, true) . '.');
        $this->assertSame(0, (int) $fresh->return_status,
            $because . ' -- orders.return_status is now ' . var_export($fresh->return_status, true)
            . ', which is what the web Approve/Reject controls are gated on.');
        $this->assertNull($fresh->return_date, $because . ' -- orders.return_date was stamped.');
        $this->assertSame($stock, $this->stockOf($product),
            $because . ' -- products.product_stock moved, so the goods were credited on the courier\'s word.');
        $this->assertSame('100.00', number_format((float) $fresh->final_price, 2, '.', ''),
            $because . ' -- orders.final_price is now ' . var_export($fresh->final_price, true)
            . ', so the merchant\'s entitlement moved on the courier\'s word.');
        $this->assertSame('0.00', number_format((float) $fresh->return_price, 2, '.', ''),
            $because . ' -- orders.return_price is now ' . var_export($fresh->return_price, true)
            . '. That is the column `SettledOrderRule`\'s wider test reads, so it is asserted beside '
            . '`delivered_status`: the line-level return moves this one and not that one.');
    }

    private function assertRefusedWithTheReason($response, int $expectedStatus, string $because): void
    {
        $this->assertNotSame(404, $response->getStatusCode(),
            $because . ' -- the route answered 404, so nothing below is evidence about the handler.');
        $this->assertNotSame(401, $response->getStatusCode(),
            $because . ' -- a 401 force-clears the session in the shipped Flutter app, so it is not '
            . 'an available refusal shape on any door under /api.');
        $this->assertSame($expectedStatus, $response->getStatusCode(),
            $because . ' -- the door answered ' . $response->getStatusCode() . ' and its established '
            . 'refusal for an unpermitted caller is ' . $expectedStatus . '. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $message = (string) ($response->json('message') ?? '');

        $this->assertNotSame(self::NOT_YOURS, $message,
            $because . ' -- the answer was the OWNERSHIP refusal, so this driver never reached the '
            . 'vocabulary gate and the case is measuring the wrong control.');
        $this->assertSame(self::REFUSED, $message,
            $because . ' -- expected ' . self::REFUSED . ' and got ' . var_export($response->json('message'), true) . '.');
    }

    // =============================================================================================
    //  PREMISES -- without these, every refusal below holds whether or not a gate exists
    // =============================================================================================

    /**
     * THE DRIVER REALLY REACHES ALL THREE DOORS, and `delivered` proves it rather than `return`.
     *
     * The decision's own measurement is that the driver is *"admitted with no permission at all"*.
     * If a driver were refused by the resolver or by `custom.auth`, the hostile cases would pass
     * against a door the principal cannot reach.
     */
    public function test_the_premise_an_assigned_driver_is_admitted_to_the_word_doors(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();

        $viaAdmin = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);
        $response = $this->adminStatusChange($viaAdmin->id, SM::DELIVERED, $this->token($driver));

        $this->assertSame(200, $response->getStatusCode(),
            'api/admin/status-change refused the assigned driver a DELIVERED: '
            . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(SM::STATE_DELIVERED, (int) $this->row($viaAdmin)->delivered_status,
            'Premise: the assigned driver could not mark their own parcel delivered through '
            . 'api/admin/status-change, so this file is not measuring a reachable door. Carrying the '
            . 'parcel IS the authorization and that must keep working -- J21 removes ONE word.');

        $viaStorefront = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);
        $storefront = $this->storefrontStatusChange($store, $viaStorefront->id, SM::DELIVERED, $this->token($driver));

        $this->assertSame(1, (int) $storefront->json('status'),
            'api/{slug}/order-status-change refused the assigned driver a DELIVERED: '
            . var_export($storefront->json('message'), true));
        $this->assertSame(SM::STATE_DELIVERED, (int) $this->row($viaStorefront)->delivered_status,
            'Premise: the storefront word door did not admit the assigned driver.');
    }

    /**
     * AND THE WRITER WOULD HAVE ACCEPTED THE RETURN, driven with the store OWNER's token on
     * byte-identical fixtures, at all three doors. So a driver refusal below is the J21 gate and not
     * the state machine, a validator or a swallowed crash.
     *
     * This is also the *"the grant stays"* control for the MERCHANT: `PERMITTED[STATE_SHIPPED]` is
     * not edited, so the merchant's return out of SHIPPED must still land.
     */
    public function test_the_premise_the_same_return_still_lands_for_the_store_owner(): void
    {
        [$merchant, $store, , $product] = $this->tenantWithDriver();

        $viaAdmin = $this->orderAt($store, $product, SM::STATE_SHIPPED);
        $admin = $this->adminStatusChange($viaAdmin->id, SM::RETURNED, $this->token($merchant));

        $this->assertSame(200, $admin->getStatusCode(), 'Body: ' . substr((string) $admin->getContent(), 0, 300));
        $this->assertSame(SM::STATE_RETURN, (int) $this->row($viaAdmin)->delivered_status,
            'Premise: the store owner\'s own RETURN did not land through api/admin/status-change, so '
            . 'every driver refusal in this file would hold whether or not a gate exists. Body: '
            . substr((string) $admin->getContent(), 0, 300));
        $this->assertSame(1, (int) $this->row($viaAdmin)->return_status,
            'Premise: the owner\'s return did not set return_status, which the web controls read.');

        $viaStorefront = $this->orderAt($store, $product, SM::STATE_SHIPPED);
        $storefront = $this->storefrontStatusChange($store, $viaStorefront->id, SM::RETURNED, $this->token($merchant));

        $this->assertSame(1, (int) $storefront->json('status'),
            'Premise: the owner\'s RETURN was refused at api/{slug}/order-status-change: '
            . var_export($storefront->json('message'), true));
        $this->assertSame(SM::STATE_RETURN, (int) $this->row($viaStorefront)->delivered_status,
            'Premise: the owner\'s return did not land at the storefront word door.');

        $delivered = $this->orderAt($store, $product, SM::STATE_DELIVERED);
        $line = $this->productReturn($store, $delivered->id, $product->id, $this->token($merchant));

        $this->assertSame(1, (int) $line->json('status'),
            'Premise: the owner\'s LINE return was refused at api/{slug}/product-return: '
            . var_export($line->json('message'), true));
        $this->assertSame(7, $this->stockOf($product),
            'Premise: the owner\'s line return did not credit the stock, so the stock assertions '
            . 'below cannot tell a refusal from a no-op.');
    }

    // =============================================================================================
    //  THE RULING -- `api/admin/status-change`
    // =============================================================================================

    public function test_a_driver_cannot_declare_a_return_at_the_admin_word_door(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();
        $order = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);

        $this->assertSame('paid', $this->financialStateOf($order),
            'Premise: store_order_financials must record `paid`, or the entitlement half of this '
            . 'case is unobservable.');

        $because = 'J21: the assigned COURIER declared goods returned through '
            . 'api/admin/status-change (delivered=return) on an order in SHIPPED. The owner ruled '
            . '"No -- the courier may not declare a return"';

        $this->assertRefusedWithTheReason(
            $this->adminStatusChange($order->id, SM::RETURNED, $this->token($driver)),
            403,
            $because
        );

        $this->assertTheReturnDidNotHappen($order, $product, SM::STATE_SHIPPED, 5, $because);
    }

    public function test_a_driver_cannot_declare_a_return_out_of_delivered(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();
        $order = $this->assignTo($this->orderAt($store, $product, SM::STATE_DELIVERED), $driver);

        $because = 'J21: the assigned COURIER declared goods returned out of DELIVERED, which '
            . '`PERMITTED[STATE_DELIVERED]` admits as a transition. The ruling is about the '
            . 'courier declaring a return, not about one from-state';

        $this->assertRefusedWithTheReason(
            $this->adminStatusChange($order->id, SM::RETURNED, $this->token($driver)),
            403,
            $because
        );

        $this->assertTheReturnDidNotHappen($order, $product, SM::STATE_DELIVERED, 5, $because);
    }

    /**
     * AND THE TWO-HOP VERSION, which is why the rule is not scoped to one from-state. `6 ->
     * delivered` is a legitimate driver action and still lands; the `return` that used to follow it
     * does not.
     */
    public function test_the_two_hop_composition_is_refused_as_well(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();
        $order = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);

        $hopOne = $this->adminStatusChange($order->id, SM::DELIVERED, $this->token($driver));

        $this->assertSame(200, $hopOne->getStatusCode(), 'Body: ' . substr((string) $hopOne->getContent(), 0, 300));
        $this->assertSame(SM::STATE_DELIVERED, (int) $this->row($order)->delivered_status,
            'Premise: hop one (the driver\'s own legitimate DELIVERED) did not land, so hop two '
            . 'proves nothing about the composition.');

        $because = 'J21: a courier refused `6 -> return` reached the identical row through '
            . '`6 -> delivered -> return`, which is the composition this codebase has already '
            . 'measured twice on the courier webhook';

        $this->assertRefusedWithTheReason(
            $this->adminStatusChange($order->id, SM::RETURNED, $this->token($driver)),
            403,
            $because
        );

        $this->assertTheReturnDidNotHappen($order, $product, SM::STATE_DELIVERED, 5, $because);
    }

    // =============================================================================================
    //  THE RULING -- `api/{slug}/order-status-change`
    // =============================================================================================

    public function test_a_driver_cannot_declare_a_return_at_the_storefront_word_door(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();
        $order = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);

        $because = 'J21: the assigned COURIER declared goods returned through '
            . 'api/{slug}/order-status-change, where the SHOPPER is already narrowed by GAP-135 and '
            . 'the driver was not';

        $response = $this->storefrontStatusChange($store, $order->id, SM::RETURNED, $this->token($driver));

        /* This door's refusal shape is HTTP 200 with `status: 0` -- owner decision H3, preserved. */
        $this->assertRefusedWithTheReason($response, 200, $because);
        $this->assertSame(0, (int) $response->json('status'), $because . ' -- the request was accepted.');

        $this->assertTheReturnDidNotHappen($order, $product, SM::STATE_SHIPPED, 5, $because);
    }

    // =============================================================================================
    //  THE RULING -- `api/{slug}/product-return`, the line-level return
    // =============================================================================================

    /**
     * THE MOST EXPENSIVE OF THE THREE. `Order::product_return()` credits `products.product_stock`
     * and subtracts the returned line from `orders.final_price` in one request.
     */
    public function test_a_driver_cannot_declare_a_line_return(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();
        $order = $this->assignTo($this->orderAt($store, $product, SM::STATE_DELIVERED), $driver);

        $because = 'J21: the assigned COURIER declared one line returned through '
            . 'api/{slug}/product-return, which CREDITS products.product_stock and SUBTRACTS the '
            . 'line from orders.final_price -- the two effects the ruling names as its reason';

        $response = $this->productReturn($store, $order->id, $product->id, $this->token($driver));

        $this->assertRefusedWithTheReason($response, 200, $because);
        $this->assertSame(0, (int) $response->json('status'), $because . ' -- the request was accepted.');

        $this->assertTheReturnDidNotHappen($order, $product, SM::STATE_DELIVERED, 5, $because);
    }

    // =============================================================================================
    //  CONTROLS -- the narrowing is ONE WORD for ONE PRINCIPAL
    // =============================================================================================

    /**
     * EVERY OTHER WORD THE DRIVER COULD SAY STILL LANDS. The decision removes `return`; a gate that
     * took the driver's progression words with it would take the driver app offline, which is the
     * failure this project has shipped twice.
     */
    public function test_the_drivers_other_words_are_untouched(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();

        foreach ([
            SM::CONFIRMED => SM::STATE_CONFIRMED,
            SM::PICKED_UP => SM::STATE_PICKED_UP,
            SM::SHIPPED => SM::STATE_SHIPPED,
            SM::DELIVERED => SM::STATE_DELIVERED,
        ] as $word => $state) {
            $order = $this->assignTo($this->orderAt($store, $product, SM::PENDING), $driver);

            $response = $this->adminStatusChange($order->id, $word, $this->token($driver));

            $this->assertSame(200, $response->getStatusCode(),
                'The assigned driver was refused `' . $word . '`, which J21 does not touch. Body: '
                . substr((string) $response->getContent(), 0, 300));
            $this->assertSame($state, (int) $this->row($order)->delivered_status,
                'The assigned driver\'s `' . $word . '` did not land. J21 removes exactly one word '
                . 'from the courier\'s vocabulary; this gate is too tight, which is a defect and '
                . 'not a fix.');
        }
    }

    /** AND THE DRIVER'S CANCEL, which is a different word on the same door. */
    public function test_the_drivers_cancel_is_untouched(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();
        $order = $this->assignTo($this->orderAt($store, $product, SM::PENDING), $driver);

        $response = $this->adminStatusChange($order->id, SM::CANCEL, $this->token($driver));

        $this->assertSame(200, $response->getStatusCode(), 'Body: ' . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(SM::STATE_CANCELLED, (int) $this->row($order)->delivered_status,
            'The assigned driver\'s `cancel` was refused. J21 is about `return` only; whether a '
            . 'courier may cancel is a separate question and is not this decision.');
    }

    /**
     * THE PLATFORM OPERATOR KEEPS THE RETURN. `isAbleTo()` refuses the operator in this codebase, so
     * a gate written without an operator limb locks them out of their own platform -- and the
     * operator reaches this door through the `web` guard, not the `deliveryboy` one, so the driver
     * rule must not see them at all.
     */
    public function test_the_platform_operator_keeps_the_return(): void
    {
        [$merchant, $store, , $product] = $this->tenantWithDriver();
        $operator = $this->makePlatformAdmin();
        $order = $this->orderAt($store, $product, SM::STATE_SHIPPED);

        $response = $this->adminStatusChange($order->id, SM::RETURNED, $this->token($operator));

        $this->assertSame(200, $response->getStatusCode(), 'Body: ' . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(SM::STATE_RETURN, (int) $this->row($order)->delivered_status,
            'The platform operator was refused a RETURN. The J21 rule is scoped to the '
            . '`deliveryboy` guard; if it reaches a `User` it is wrong in the direction that locks '
            . 'the operator out.');
    }

    /**
     * A STAFF MEMBER HOLDING `Manage Order` KEEPS THE RETURN. The merchant's own tenant is not the
     * courier, and the decision affirms nothing about it.
     */
    public function test_tenant_staff_holding_the_order_permission_keep_the_return(): void
    {
        [$merchant, $store, , $product] = $this->tenantWithDriver();
        $staff = $this->makeStaff($merchant, ['current_store' => $store->id]);
        $this->grantPermission(User::find($staff->id), 'Manage Order');
        $order = $this->orderAt($store, $product, SM::STATE_SHIPPED);

        $response = $this->adminStatusChange($order->id, SM::RETURNED, $this->token(User::find($staff->id)));

        $this->assertSame(200, $response->getStatusCode(), 'Body: ' . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(SM::STATE_RETURN, (int) $this->row($order)->delivered_status,
            'Tenant staff holding `Manage Order` were refused a RETURN. J21 narrows the COURIER.');
    }

    /**
     * THE SHOPPER'S OWN REFUSAL IS UNCHANGED, and it keeps its OWN sentence. `refusalForShopper()`
     * answers `This action is not available.`; if a shopper started getting the driver's wording the
     * two rules would have been merged, which is not what the decision says.
     */
    public function test_the_shopper_rule_is_unchanged(): void
    {
        [$merchant, $store, , $product] = $this->tenantWithDriver();

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'J21',
            'email' => 'j21-cust-' . uniqid() . '@example.test',
            'password' => bcrypt('shopper-password-not-a-credential'),
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $order = $this->orderAt($store, $product, SM::STATE_SHIPPED);
        $order->customer_id = $customer->id;
        $order->is_guest = 0;
        $order->save();

        $response = $this->storefrontStatusChange($store, $order->id, SM::RETURNED, $this->token($customer));

        $this->assertSame(0, (int) $response->json('status'),
            'The shopper\'s GAP-135 narrowing stopped refusing a `return`.');
        $this->assertSame('This action is not available.', (string) $response->json('message'),
            'The shopper refusal changed wording. `refusalForShopper()` and the J21 driver rule are '
            . 'separate rules for separate principals and each keeps its own already-translated '
            . 'sentence.');
    }
    // =============================================================================================
    //  THE HANDLERS, CALLED DIRECTLY -- the `GAP-307` discipline
    // =============================================================================================

    /**
     * EVERY CASE ABOVE DRIVES HTTP, AND AN HTTP CASE CANNOT SEE A HANDLER CHECK THAT A MIDDLEWARE
     * ANSWERS FIRST.
     *
     * `PlanController::planDisable` ADMITTED a `Customer` typed `super admin` -- 200, plan disabled
     * -- behind a gate whose HTTP tests were all green, because the middleware answered 403 and the
     * handler was never reached, so the route returned 403 whether or not the handler checked
     * anything (`GAP-307`, two independent instances on 2026-11-26). These three doors carry
     * `custom.auth`, which `abort()`s a request with no bearer token BEFORE the handler runs. So
     * the J21 gate is asked for here with NO middleware in the path at all: the controller is
     * resolved from the container and its method invoked, which is the only way to observe that the
     * refusal is the HANDLER's own.
     *
     * AND IT IS A DIFFERENT QUESTION FROM `J21CourierReturnDoorCensusTest::test_the_premise_the_
     * doors_authorization_is_in_the_handler`, not a duplicate of it: that case reads the booted
     * router and asserts WHICH middleware the routes carry, so it notices an `abort()`ing gate
     * ARRIVING. This one does not care what the stack is, because there is no stack.
     *
     * The driver is put into the `deliveryboy` guard directly, which is what `custom.auth` does for
     * a `DeliveryBoy`-tokenable token -- and `auth('customers')` stays null throughout, which is
     * the trap a customer-token probe cannot reach.
     */
    public function test_the_handlers_themselves_refuse_a_courier_when_called_directly(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();

        $this->actingAs($driver, 'deliveryboy');

        $this->assertNull(auth('customers')->user(),
            'Premise: `auth(\'customers\')` must be null for a driver, or this case is driving the '
            . 'shopper branch and not the courier one.');
        $this->assertNotNull(auth('deliveryboy')->user(),
            'Premise: the driver is not in the `deliveryboy` guard, so `callerIsAssignedDriver()` '
            . 'answers false and every refusal below would hold for the wrong reason.');

        $api = app(\App\Http\Controllers\Api\ApiController::class);
        $dashboard = app(\App\Http\Controllers\Api\DashboardController::class);

        /* 1 -- `DashboardController::statusChange`, invoked with no middleware in the path. */
        $wordOrder = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);
        $because = 'J21, called directly: `DashboardController::statusChange` admitted a courier\'s '
            . '`return` when invoked without its middleware, so the HTTP case for this door is '
            . 'photographing something else -- the `GAP-307` failure mode';

        $response = $dashboard->statusChange(new \Illuminate\Http\Request([
            'id' => $wordOrder->id,
            'delivered' => SM::RETURNED,
        ]));

        $this->assertSame(403, $response->getStatusCode(), $because . '. Body: ' . $response->getContent());
        $body = json_decode((string) $response->getContent(), true) ?: [];
        $this->assertNotSame(self::NOT_YOURS, (string) ($body['message'] ?? ''),
            $because . ' -- the answer was the OWNERSHIP refusal, so the handler never reached the '
            . 'vocabulary gate and a 403 here would mean the opposite of what it looks like.');
        $this->assertSame(self::REFUSED, (string) ($body['message'] ?? ''), $because . '.');
        $this->assertTheReturnDidNotHappen($wordOrder, $product, SM::STATE_SHIPPED, 5, $because);

        /* 2 -- `ApiController::order_status_change`, the storefront word door. */
        $storefrontOrder = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);
        $because = 'J21, called directly: `ApiController::order_status_change` admitted a courier\'s '
            . '`return` when invoked without its middleware';

        $response = $api->order_status_change(new \Illuminate\Http\Request([
            'order_id' => $storefrontOrder->id,
            'order_status' => SM::RETURNED,
        ]), $store->slug);

        $body = json_decode((string) $response->getContent(), true) ?: [];
        $this->assertSame(0, (int) ($body['status'] ?? -1), $because . '. Body: ' . $response->getContent());
        $this->assertNotSame(self::NOT_YOURS, (string) ($body['message'] ?? ''),
            $because . ' -- the OWNERSHIP refusal answered, so the gate was never reached.');
        $this->assertSame(self::REFUSED, (string) ($body['message'] ?? ''), $because . '.');
        $this->assertTheReturnDidNotHappen($storefrontOrder, $product, SM::STATE_SHIPPED, 5, $because);

        /* 3 -- `ApiController::product_return`, the LINE-level return and the expensive one. */
        $lineOrder = $this->assignTo($this->orderAt($store, $product, SM::STATE_DELIVERED), $driver);
        $because = 'J21, called directly: `ApiController::product_return` credited stock and '
            . 'reduced the merchant\'s entitlement on a courier\'s word when invoked without its '
            . 'middleware -- the two effects the ruling names as its reason';

        $response = $api->product_return(new \Illuminate\Http\Request([
            'order_id' => $lineOrder->id,
            'product_id' => $product->id,
            'variant_id' => 0,
        ]), $store->slug);

        $body = json_decode((string) $response->getContent(), true) ?: [];
        $this->assertSame(0, (int) ($body['status'] ?? -1), $because . '. Body: ' . $response->getContent());
        $this->assertNotSame(self::NOT_YOURS, (string) ($body['message'] ?? ''),
            $because . ' -- the OWNERSHIP refusal answered, so the gate was never reached.');
        $this->assertSame(self::REFUSED, (string) ($body['message'] ?? ''), $because . '.');
        $this->assertTheReturnDidNotHappen($lineOrder, $product, SM::STATE_DELIVERED, 5, $because);
    }

    /**
     * AND THE DIRECT CALL HAS ITS CONTROL TOO: the same three handlers, invoked the same way, admit
     * the DRIVER'S OWN LEGITIMATE WORD and the MERCHANT'S return.
     *
     * Without this, a handler that refused everybody when called directly -- a container resolution
     * failure, a guard that answers for nobody outside an HTTP request -- would satisfy every
     * assertion in the case above while proving nothing about J21.
     */
    public function test_the_direct_call_still_admits_the_words_it_should(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();

        $dashboard = app(\App\Http\Controllers\Api\DashboardController::class);

        /* The driver's own DELIVERED, which J21 does not touch. */
        $this->actingAs($driver, 'deliveryboy');
        $progress = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);

        $response = $dashboard->statusChange(new \Illuminate\Http\Request([
            'id' => $progress->id,
            'delivered' => SM::DELIVERED,
        ]));

        $this->assertSame(SM::STATE_DELIVERED, (int) $this->row($progress)->delivered_status,
            'Called directly, the handler refused the assigned driver a DELIVERED. Carrying the '
            . 'parcel IS the authorization and J21 removes ONE word, so the refusals in the case '
            . 'above would be a handler that refuses everybody. Body: ' . $response->getContent());

        /* And the merchant's RETURN, which J21 must leave alone. */
        auth('deliveryboy')->logout();
        $this->actingAs(User::find($merchant->id), 'web');
        $merchantOrder = $this->orderAt($store, $product, SM::STATE_SHIPPED);

        $response = $dashboard->statusChange(new \Illuminate\Http\Request([
            'id' => $merchantOrder->id,
            'delivered' => SM::RETURNED,
        ]));

        $this->assertSame(SM::STATE_RETURN, (int) $this->row($merchantOrder)->delivered_status,
            'Called directly, the handler refused the STORE OWNER a RETURN. J21 narrows the '
            . 'COURIER; a rule that reaches a `User` is wrong in the direction that breaks the '
            . 'product. Body: ' . $response->getContent());
    }
}
