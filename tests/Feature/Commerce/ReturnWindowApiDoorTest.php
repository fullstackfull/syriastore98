<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE RETURN WINDOW AT THE **SECOND** SHOPPER DOOR.  OWNER DECISION 10.  `P04-RET-02`. `P4-F154`.
 * =================================================================================================
 *
 * `POST api/{slug}/product-return` -> `Api\ApiController::product_return()` is the storefront and
 * app return door, and until this file it consulted NO window. `ReturnWindowDoorTest` drives the
 * web one (`AccountProfileController::order_refund_request()`), whose docblock said
 *
 *   > *"THIS IS THE ONE PLACE IT IS ENFORCED, and the choice is deliberate. This is the shopper's
 *   > own door -- the only one that creates an `order_refunds` row from a shopper's request"*
 *
 * **THE PREMISE IS TRUE AND THE CONCLUSION DOES NOT FOLLOW**, which is why this file exists rather
 * than a correction to a sentence. This door creates no `order_refunds` row -- it does something
 * LARGER: `Order::product_return()` credits `products.product_stock` and subtracts the returned
 * line from `orders.return_price` and `orders.final_price`, inside a transaction, with no window
 * consulted anywhere on the path (measured: `ReturnWindowPolicy` appeared **zero** times in
 * `Api/ApiController.php` and in `Order::performProductReturn()`). So a merchant who configured a
 * 14-day window was bounded on the website and unbounded on the API the storefront and the shipped
 * app actually call -- the same shape as `P4-F151` (`sale_items`) and `P4-F153`
 * (`coupon_limit_x_item`): a setting that is fully configurable and read by one of its two readers.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE DECISIONS THIS FILE PINS (lane autonomy, business-workflow defaults)
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **THE WINDOW BINDS THE SHOPPER ARM OF THIS DOOR AND NOT THE PANEL ARM.** Carried unchanged
 *    from the web door's reasoning: *"A merchant marking a late return ... is NOT gated: accepting
 *    one is a merchant's prerogative, and refusing it there would be a new restriction on the
 *    merchant dressed as a customer protection."* This door admits both, so the arm is decided from
 *    the AUTHENTICATED PRINCIPAL through the shared `resolveStoreCustomer()` predicate and never
 *    from request input. `test_the_merchants_own_token_is_not_bounded_by_the_window` is the control,
 *    and it is the case that makes the gate's placement load-bearing rather than incidental.
 *
 * 2. **AN UNSTATED REASON IS DISCRETIONARY, SO THE WINDOW APPLIES.** This door posts no reason
 *    today. *"Every uncertainty favours the shopper"* governs evidence about the ORDER -- no
 *    snapshot, no delivery date -- not a claim the shopper never made: a statutory exemption
 *    attaches to a STATED reason, and the web door requires one. Reading a missing reason as
 *    protected would have made this whole fix a no-op, which is the one outcome that cannot be
 *    right, because the setting would then be unenforceable by simply posting to the other door.
 *    A shopper returning defective goods states the reason and is exempt exactly as on the web,
 *    which `test_a_statutory_reason_is_exempt_at_this_door_too` drives.
 *
 * 3. **THE FIELD IS `return_reason`, AND THE WEB DOOR'S `refund_reason` IS HONOURED AS AN ALIAS.**
 *    Two spellings are normally a smell; here the alias is MONOTONE IN THE SHOPPER'S FAVOUR and
 *    that is the whole justification: a reason can only be protected or not, a non-protected reason
 *    behaves exactly like none, so the alias can only ever turn a refusal into a permission and
 *    never the reverse. A client that already speaks the web door's vocabulary must not be treated
 *    as having stated nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW EACH CASE AVOIDS PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * `ApiResponser::error()` answers **HTTP 200 with `status: 0`**, and so does every other refusal on
 * this path -- `Order not found.`, `You do not have permission...`, `The product has not been
 * delivered...`, `The product has already been returned.`. A status assertion therefore cannot tell
 * this gate from any of them, and a 302 cannot arise here at all. So every refusal is keyed on the
 * window's OWN SENTENCE (`ReturnWindowPolicy::MESSAGE_CLOSED` with its interpolated date) and every
 * acceptance is keyed on the three WRITES, read raw because `Order` and `Product` are `Cachable`.
 * Each negative case is paired with a positive control differing in exactly the field it is about.
 */
final class ReturnWindowApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PROTECTED_REASON = 'The Product Was Damaged Upon Arrival.';

    private const DISCRETIONARY_REASON = 'The Product is No Longer Needed.';

    /** The returned line's own money, and the qty the restock credits. */
    private const LINE_PRICE = 50.0;

    private const LINE_QTY = 2;

    private const OPENING_STOCK = 5;

    private User $merchant;

    private Store $store;

    private Customer $shopper;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::forget('admin_details');

        [$this->merchant, $this->store] = $this->makeTenant();

        $this->shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'f154-' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $this->store->id, 'status' => 1, 'register_type' => 'email',
            'billable_id' => $this->store->created_by, 'billable_type' => User::class,
        ]);

        $this->product = Product::forceCreate([
            'name' => 'f154-' . uniqid(), 'slug' => 'f154-' . uniqid(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => self::LINE_PRICE, 'sale_price' => self::LINE_PRICE,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->merchant->id,
        ]);
    }

    /**
     * A DELIVERED order the shopper placed themselves, with one returnable line.
     *
     * `is_guest = 0` matters: `resolveMutableOrder()` refuses a customer on an order nobody was
     * signed in to place, so a guest-shaped fixture would be refused by the OWNERSHIP limb and
     * every case here would pass without reaching the window at all.
     *
     * `delivery_date` is what `ReturnWindowPolicy` runs the clock off, and the snapshot row is
     * written by `OrderObserver` on create -- so the fixture sets the date BEFORE insert rather
     * than stamping it afterwards.
     */
    private function order(string $deliveredOn): Order
    {
        return $this->makeOrder($this->store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $this->shopper->id,
            'is_guest' => 0,
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'delivery_date' => $deliveredOn,
            'product_price' => self::LINE_PRICE, 'delivery_price' => 0, 'tax_price' => 0,
            'coupon_price' => 0, 'final_price' => self::LINE_PRICE,
            'product_json' => json_encode([[
                'product_id' => $this->product->id, 'name' => 'Widget', 'variant_id' => 0,
                'qty' => self::LINE_QTY, 'final_price' => self::LINE_PRICE,
            ]]),
        ]);
    }

    private function returnLine(Order $order, string $bearer, array $extra = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $bearer])
            ->postJson('/api/' . $this->store->slug . '/product-return', array_merge([
                'order_id' => $order->id,
                'product_id' => $this->product->id,
                'variant_id' => 0,
            ], $extra));
    }

    private function shopperToken(): string
    {
        return $this->shopper->createToken('f154')->plainTextToken;
    }

    /** Raw, never `fresh()`: `Order` and `Product` are both `Cachable`. */
    private function state(Order $order): array
    {
        $row = (array) DB::table('orders')->where('id', $order->id)->first();

        return [
            'final_price' => (float) $row['final_price'],
            'return_price' => (float) ($row['return_price'] ?? 0),
            'returned_flag' => (int) (json_decode((string) $row['product_json'], true)[0]['return'] ?? 0),
            'stock' => (int) DB::table('products')->where('id', $this->product->id)->value('product_stock'),
        ];
    }

    private function closedSentenceFor(Order $order): string
    {
        $policy = ReturnWindowPolicy::forOrder($order->fresh());

        return (string) __(ReturnWindowPolicy::MESSAGE_CLOSED, ['date' => (string) $policy['closes_on']]);
    }

    /**
     * Refused BY THE WINDOW -- told apart from the five other `status: 0` answers on this path by
     * its sentence, and paired with the assertion that nothing was written.
     */
    private function assertRefusedByTheWindow($response, Order $order, array $before, string $because): void
    {
        $this->assertNotSame(404, $response->getStatusCode(),
            $because . ' -- the route answered 404, so nothing below is evidence about the handler.');
        $this->assertSame(200, $response->getStatusCode(), $because
            . ' -- this door refuses with HTTP 200 and `status: 0`; ' . $response->getStatusCode()
            . ' is a crash or a new contract.');
        $this->assertSame(0, (int) $response->json('status'), $because . ' -- the return was accepted.');
        $this->assertSame($this->closedSentenceFor($order), (string) $response->json('message'), $because
            . ' -- the refusal came from somewhere else on this path. "Order not found." is the '
            . 'ownership limb, "You do not have permission to perform this action." the GAP-277 '
            . 'gate, "The product has not been delivered..." and "The product has already been '
            . 'returned." are Order::performProductReturn()\'s own preconditions -- and all five '
            . 'are HTTP 200 with status 0, which is why this assertion is on the sentence.');

        $this->assertSame($before, $this->state($order), $because
            . ' -- the window refused in words and the writes happened anyway.');
    }

    /** Accepted, and the three writes really landed. */
    private function assertTheReturnWasPerformed($response, Order $order, array $before, string $because): void
    {
        $this->assertSame(200, $response->getStatusCode(), $because . ' -- HTTP '
            . $response->getStatusCode() . '.');
        $this->assertSame(1, (int) $response->json('status'), $because . ' -- refused with '
            . var_export($response->json('message'), true) . '.');

        $after = $this->state($order);

        $this->assertSame($before['stock'] + self::LINE_QTY, $after['stock'], $because
            . ' -- products.product_stock was not credited, so the acceptance is only a message.');
        $this->assertSame(1, $after['returned_flag'], $because . ' -- the line was not flagged returned.');
        $this->assertLessThan($before['final_price'], $after['final_price'], $because
            . ' -- orders.final_price did not move.');
    }

    // =============================================================================================
    //  THE DEFECT, AND ITS CONTROL
    // =============================================================================================

    /**
     * THE FINDING. A shopper's own token, a window that closed 46 days ago, no stated reason:
     * before the fix this answered `status: 1`, took stock 5 -> 7 and `final_price` 50.00 -> 0.00.
     */
    #[Test]
    public function test_a_discretionary_return_is_refused_at_the_api_door_once_the_window_has_closed(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'],
            'premise: the fixture must have a closed window, or this case proves nothing.');

        $before = $this->state($order);

        $this->assertRefusedByTheWindow(
            $this->returnLine($order, $this->shopperToken()),
            $order, $before,
            'A shopper returned a line through api/{slug}/product-return 60 days after delivery, '
            . 'with the merchant\'s window configured at ' . ReturnWindowPolicy::DEFAULT_WINDOW_DAYS
            . ' days'
        );
    }

    /**
     * THE CONTROL IN THE SAME SHAPE, differing in the delivery date alone. Without it, the case
     * above is satisfied by a 404, by the ownership limb, by the GAP-277 gate and by any crash.
     */
    #[Test]
    public function test_the_same_request_inside_the_window_still_performs_the_return(): void
    {
        $order = $this->order(now()->subDays(2)->toDateString());

        $this->assertSame(ReturnWindowPolicy::STATE_OPEN,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: the window is open.');

        $before = $this->state($order);

        $this->assertTheReturnWasPerformed(
            $this->returnLine($order, $this->shopperToken()),
            $order, $before,
            'A shopper returned a line two days after delivery, well inside the window'
        );
    }

    // =============================================================================================
    //  WHAT THE SETTING CANNOT DO
    // =============================================================================================

    /** Decision 10: *"Do not use the setting to remove mandatory rights"* -- at this door too. */
    #[Test]
    public function test_a_statutory_reason_is_exempt_at_this_door_too(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $before = $this->state($order);

        $this->assertTheReturnWasPerformed(
            $this->returnLine($order, $this->shopperToken(), ['return_reason' => self::PROTECTED_REASON]),
            $order, $before,
            'A shopper stated "' . self::PROTECTED_REASON . '" on an order outside the window'
        );
    }

    /** Decision 3: the web door's field name must not read as silence. */
    #[Test]
    public function test_the_web_doors_field_name_is_honoured_as_an_alias(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $before = $this->state($order);

        $this->assertTheReturnWasPerformed(
            $this->returnLine($order, $this->shopperToken(), ['refund_reason' => self::PROTECTED_REASON]),
            $order, $before,
            'A client posted the statutory reason under the web door\'s own field name, refund_reason'
        );
    }

    /** A discretionary reason is NOT an exemption -- otherwise the field is the bypass. */
    #[Test]
    public function test_a_discretionary_reason_is_not_an_exemption(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $before = $this->state($order);

        $this->assertRefusedByTheWindow(
            $this->returnLine($order, $this->shopperToken(), ['return_reason' => self::DISCRETIONARY_REASON]),
            $order, $before,
            'A shopper stated the discretionary reason "' . self::DISCRETIONARY_REASON . '" outside the window'
        );
    }

    /**
     * A SUBSTRING OF A PROTECTED REASON IS NOT ONE. `isStatutoryProtected()` matches exactly, and
     * this door is the one with a free-text field a hostile client fills in.
     */
    #[Test]
    public function test_a_reason_that_merely_contains_a_protected_phrase_is_not_exempt(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $before = $this->state($order);

        $this->assertRefusedByTheWindow(
            $this->returnLine($order, $this->shopperToken(), [
                'return_reason' => 'Other -- ' . self::PROTECTED_REASON,
            ]),
            $order, $before,
            'A shopper posted a free-text reason CONTAINING a protected phrase outside the window'
        );
    }

    /** A non-string reason must not become one, and must not crash the door. */
    #[Test]
    public function test_an_array_reason_is_treated_as_no_reason_and_does_not_crash(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $before = $this->state($order);

        $this->assertRefusedByTheWindow(
            $this->returnLine($order, $this->shopperToken(), [
                'return_reason' => [self::PROTECTED_REASON],
            ]),
            $order, $before,
            'A shopper posted the protected reason as an ARRAY outside the window'
        );
    }

    // =============================================================================================
    //  NO RETROSPECTIVE DENIAL
    // =============================================================================================

    /**
     * *"no retrospective denial of existing legitimate return rights"* -- every order placed before
     * the snapshot table existed has no recorded policy, and must still be returnable.
     */
    #[Test]
    public function test_an_order_with_no_recorded_policy_is_still_returnable_outside_the_window(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        DB::table(ReturnWindowPolicy::TABLE)->where('order_id', $order->id)->delete();

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_RECORDED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'],
            'premise: the snapshot row must really be gone.');

        $before = $this->state($order);

        $this->assertTheReturnWasPerformed(
            $this->returnLine($order, $this->shopperToken()),
            $order, $before,
            'A shopper returned a line on an order whose return terms were never recorded'
        );
    }

    // =============================================================================================
    //  THE PANEL ARM IS NOT BOUNDED -- decision 1, and the case that makes the gate load-bearing
    // =============================================================================================

    /**
     * The merchant's own token on the same closed-window order. Accepting a late return is the
     * merchant's prerogative, so a gate placed above the principal test -- or keyed on the order
     * rather than on the caller -- fails here while every case above still passes.
     */
    #[Test]
    public function test_the_merchants_own_token_is_not_bounded_by_the_window(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: closed window.');

        $before = $this->state($order);

        $this->assertTheReturnWasPerformed(
            $this->returnLine($order, $this->merchant->createToken('f154-panel')->plainTextToken),
            $order, $before,
            'The store owner marked a line returned outside the window, which is their prerogative'
        );
    }

    // =============================================================================================
    //  THE WINDOW DOES NOT REWORD THE DOOR'S ESTABLISHED REFUSALS
    // =============================================================================================

    /**
     * An UNDELIVERED order must keep `Order::performProductReturn()`'s own sentence. `forOrder()`
     * answers `STATE_NOT_DELIVERED` there and `refusalFor()` permits, so the gate must be silent
     * -- a window message here would be a regression in a string the app already shows.
     */
    #[Test]
    public function test_an_undelivered_order_keeps_its_own_refusal(): void
    {
        $order = $this->makeOrder($this->store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $this->shopper->id,
            'is_guest' => 0,
            'payment_status' => 'Paid',
            'delivered_status' => 0,
            'product_price' => self::LINE_PRICE, 'final_price' => self::LINE_PRICE,
            'product_json' => json_encode([[
                'product_id' => $this->product->id, 'name' => 'Widget', 'variant_id' => 0,
                'qty' => self::LINE_QTY, 'final_price' => self::LINE_PRICE,
            ]]),
        ]);

        $response = $this->returnLine($order, $this->shopperToken());

        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame(
            __('The product has not been delivered. Therefore you cannot return the product.'),
            (string) $response->json('message'),
            'the window gate reworded the door\'s established not-delivered refusal.'
        );
    }

    // =============================================================================================
    //  THE PREMISE OF THE WHOLE FILE
    // =============================================================================================

    /**
     * NULL-SAFE BY DEFAULT. Until an owner runs the migration `available()` is false, and this door
     * must behave exactly as it did before this change. Driven by dropping the table, which is the
     * only honest way to reach that state from a migrated test database.
     */
    #[Test]
    public function test_with_no_snapshot_table_the_door_is_unchanged(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        \Illuminate\Support\Facades\Schema::drop(ReturnWindowPolicy::TABLE);
        $this->assertFalse(ReturnWindowPolicy::available(), 'premise: the table is really gone.');

        $before = $this->state($order);

        $this->assertTheReturnWasPerformed(
            $this->returnLine($order, $this->shopperToken()),
            $order, $before,
            'The door must be unchanged where the snapshot table does not exist'
        );
    }
}
