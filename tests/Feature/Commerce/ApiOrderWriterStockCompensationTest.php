<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * D-13 RESIDUAL — THE THREE ORDER WRITERS THAT HAD NO COMPENSATION, AND THE FALSE CLAIM THAT THEY
 * WERE COVERED.
 * =================================================================================================
 *
 * D-13 fixed four gateway return handlers: a failure between the stock loop and the order write
 * left the inventory consumed with no order to claim it, so each one was wrapped in a guard that
 * gives the stock back unless the order had already been written. `GatewayStockDecrementRoutingTest`
 * ratchets those four.
 *
 * ITS COMMENT THEN SAID the remaining authorised writers *"reach this property through
 * `OrderWriteTransactionTest`, whose data provider covers them and not these."* **That was not
 * true, and I wrote it.** `OrderWriteTransactionTest::writers()` has exactly three rows —
 * `PaymentController::getProductStatus`, `PaymentService::getProductStatus` and
 * `PaymentController::whatsapp`. `AuthorizeNetPaymnetController::getOrderPaymentStatus`,
 * `PayUPaymentController::getProductStatus`, `Api\ApiController::place_order` and
 * `Api\ApiController::ordersave` appear in neither file. All four decrement stock through
 * `decrementStockOrFail()` and all four wrote the order afterwards with nothing to undo the loop —
 * the same defect, in four more places, behind a sentence asserting it was already handled.
 *
 * That is the costliest kind of error in this repository: not an open hole, but an open hole with a
 * note on it saying it was closed. A reviewer reading the ratchet had no reason to look.
 *
 * WHY THESE TWO ARE THE ONES DRIVEN END TO END
 * -------------------------------------------------------------------------------------------------
 * All four are now wrapped. Only `place-order` and `order-save` can be DRIVEN here: they are
 * storefront API routes that this suite already exercises with a real Sanctum token and a real
 * cart. AuthorizeNet needs a live Authorize.Net SDK response and PayU needs a valid salted hash;
 * neither can be faked in this environment, so for those two the evidence is the source ratchet in
 * `GatewayStockDecrementRoutingTest` and that limit is stated there rather than implied.
 *
 * SO THIS FILE IS DELIBERATELY NOT A SOURCE SCAN. The ratchet proves the guard is present; this
 * proves it WORKS — the stock figure comes back, through the real route, with the real middleware,
 * on the writers every mobile and storefront client actually calls.
 */
final class ApiOrderWriterStockCompensationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const OPENING_STOCK = 50;

    protected function setUp(): void
    {
        parent::setUp();

        // Both writers mail the customer and the store owner on success.
        Mail::fake();
    }

    /** @return array<string, array{0: string}> */
    public static function apiOrderWriters(): array
    {
        return [
            'place-order' => ['place-order'],
            'order-save' => ['order-save'],
        ];
    }

    /**
     * THE DEFECT. A failure during the order write must give back the stock the loop consumed.
     *
     * The injection is at `Order::creating`, which is after the stock loop and before the row
     * exists — exactly the window D-13 describes. Without the guard the shopper has no order, the
     * merchant has no sale, and the goods are off the shelf; and because this is the storefront
     * API, it is reachable with an ordinary COD checkout and no payment gateway at all.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_a_failure_during_the_order_write_gives_the_stock_back(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();

        \App\Models\Order::creating(static function (): void {
            throw new \RuntimeException('simulated failure during the order write');
        });

        $this->withoutExceptionHandling();

        $threw = null;
        try {
            $this->placeOrder($path, $store, $customer, $shippingId);
        } catch (\Throwable $e) {
            $threw = $e;
        }

        /* THE PREMISE, and without it the stock assertion below passes for the wrong reason: the
           injection really fired, and it fired after the loop rather than before it. A fixture
           that never reached the order write would leave the stock untouched too. */
        $this->assertNotNull($threw,
            'the injected failure never reached the order write, so this case proves nothing about '
            . 'compensation — re-check the fixture before trusting the assertion below');

        /*
         * AND IT MUST BE *THE* INJECTED FAILURE, which the independent review is right that
         * `assertNotNull` alone does not establish. An EARLIER throw gives the identical three
         * observations — non-null, zero orders, stock at 50 — except that the stock is 50 because it
         * was never taken, not because it came back. That path is reachable here rather than
         * theoretical: both writers resolve the platform admin as
         * `User::where('type','admin')->first()`, the LOWEST-id admin and not necessarily this
         * fixture's merchant, then dereference `$plan->shipping_method`. If the plan does not
         * resolve, that throws before the stock loop. Naming the message closes it inside this case
         * instead of leaning on the separate happy-path control.
         */
        $this->assertSame('simulated failure during the order write', $threw->getMessage(),
            'something OTHER than the injected failure threw, so the stock figure below is '
            . 'measuring a loop that never ran rather than a restore that did');
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'an order row survived the injected failure, so the window under test is not the one '
            . 'D-13 describes');

        $this->assertSame(self::OPENING_STOCK, $this->stockOf($product),
            "`$path` consumed the stock and then lost the order, leaving the inventory gone with "
            . 'nothing to claim it. The handler must give the decrements back when the order write '
            . 'fails (D-13 residual).');
    }

    /**
     * THE THIRD WINDOW, AND THE ONLY ONE THAT TELLS THE TWO GATE SPELLINGS APART.
     * =============================================================================================
     *
     * The two cases that bracket this one are both satisfied by the OLD gate, and that is not a
     * criticism of them -- it is a fact about where they inject:
     *
     *   - the case above throws from `Order::creating`, BEFORE `Model::performInsert()` sets
     *     `exists`, so `$order->exists` is false and both spellings restore;
     *   - the case below throws after the commit, when the row really is there, so both
     *     spellings decline to restore.
     *
     * Between them sits the window P4-F026 opened by adding a transaction: the insert has run,
     * `exists` is true, and then the boundary ROLLS THE ROW AWAY. `Model::performInsert()` sets
     * `exists` and nothing ever unsets it, so the old gate answers "an order claims these goods"
     * about a row that no longer exists, declines the give-back, and leaves the shopper with
     * neither the order nor the stock -- an undersell on the commonest failure path inside a
     * transaction, invisible to every other case in this file.
     *
     * `Order::created` is the injection, because `performInsert()` sets `exists` at the statement
     * before it fires. It is also not a contrived probe: `OrderObserver::created()` catches
     * `\Exception` but NOT `\Throwable`, so a `TypeError` in
     * `OrderFinancialService::createForOrder()` reaches here in production exactly this way --
     * the same real failure that the D-13 fix's own first attempt turned into an oversell.
     *
     * MEASURED BOTH WAYS before this was written: with the gate spelled
     * `|| (isset($order) && $order instanceof \App\Models\Order && $order->exists)` this case
     * fails on both writers and the other four pass; with `|| $this->orderRowSurvived($order ??
     * null)` all six pass.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_a_failure_after_the_insert_but_inside_the_transaction_gives_the_stock_back(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();

        $fired = false;

        \App\Models\Order::created(static function () use (&$fired): void {
            $fired = true;

            throw new \RuntimeException('simulated failure after the insert, inside the boundary');
        });

        $this->withoutExceptionHandling();

        $threw = null;
        try {
            $this->placeOrder($path, $store, $customer, $shippingId);
        } catch (\Throwable $e) {
            $threw = $e;
        }

        /* THE PREMISES. Without the first, an earlier throw gives the identical three readings.
           Without the second, this case would also pass against a handler with no transaction at
           all that simply never inserted. */
        $this->assertTrue($fired,
            'the injection never reached `Order::created`, so the insert never ran and this case '
            . 'is measuring a loop that stopped earlier rather than a row that was rolled back');

        $this->assertSame('simulated failure after the insert, inside the boundary',
            $threw?->getMessage(),
            'something other than the injected failure threw');

        /* THE TRANSACTION ITSELF. Before P4-F026 this row COMMITTED -- the insert was durable the
           moment `save()` returned and the throw from `created` could not undo it. */
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            "`$path` left an order row behind after a throw inside the write boundary, so the five "
            . 'row writes are not one transaction');

        $this->assertSame(self::OPENING_STOCK, $this->stockOf($product),
            "`$path` kept the stock consumed although the order was rolled away. The gate is "
            . 'answering from `$order->exists`, which a rollback does not clear, instead of from '
            . 'the table.');
    }

    /**
     * THE OTHER HALF OF THE RULE, and it is not symmetry for its own sake.
     *
     * Once the order EXISTS it claims its goods. Giving the stock back then would put the shopper's
     * items on the shelf for someone else while their paid order stands — overselling by way of a
     * safety net. The guard is gated on `$ssOrderWritten` for exactly that reason, and this case is
     * what stops a future simplification from dropping the gate and "fixing" D-13 into an
     * oversell.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_a_failure_after_the_order_is_written_keeps_the_stock_consumed(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();

        /*
         * THE INJECTION POINT MOVED WITH P4-F026, AND IT HAD TO.
         *
         * This case used to throw from `Order::created`, which WAS post-write while these two
         * handlers had no transaction: the insert was already durable when the event fired, so the
         * rule being tested -- "an order that exists claims its goods" -- applied. Once the five
         * row writes became one transaction, `created` fires INSIDE the boundary, the throw rolls
         * the order away, and the right answer flips: the stock must come back. Keeping the old
         * injection would not have measured a weaker version of this rule, it would have measured
         * the opposite one, and the case's own premise assertion caught that on the first run.
         *
         * `TransactionCommitted` is the honest replacement. It is dispatched by
         * `Connection::commit()` AFTER `PDO::commit()` has returned, so a listener that throws
         * there is a failure that genuinely follows a durable write -- and it is also the exact
         * window that `$ssOrderWritten` alone cannot see, because the flag is assigned by the
         * statement after `DB::commit()` and that statement is never reached. What stops the
         * oversell is the gate's second limb, `orderRowSurvived()`, asking the table.
         *
         * GATED ON AN ORDER ROW BEING VISIBLE, not merely on "the first commit", because the
         * stock service commits before the order write and would otherwise take the throw --
         * which is the earlier-throw trap the case above spends a paragraph on.
         */
        $fired = false;

        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Database\Events\TransactionCommitted::class,
            function () use (&$fired): void {
                if ($fired || (int) DB::table('orders')->count() === 0) {
                    return;
                }

                $fired = true;

                throw new \RuntimeException('simulated failure after the order write');
            }
        );

        $this->withoutExceptionHandling();

        try {
            $this->placeOrder($path, $store, $customer, $shippingId);
        } catch (\Throwable $e) {
            // expected
        }

        $this->assertTrue($fired,
            'the post-commit injection never fired, so this case is not measuring a failure after '
            . 'a durable write -- re-check the probe before trusting the assertions below');

        /*
         * THE PREMISE OF THIS CASE IS THAT A ROW COMMITTED, and nothing asserted it until the
         * independent review pointed that out. Without this line the case is also satisfied by an
         * order that was never written at all.
         */
        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'no order row committed, so this case is not measuring "a failure AFTER the order was '
            . 'written" — the injection fired too early and the assertion below proves nothing');

        $this->assertSame(self::OPENING_STOCK - 2, $this->stockOf($product),
            "`$path` gave the stock back although the order had already been written. An order "
            . 'that exists claims its goods; returning them oversells the same units to the next '
            . 'shopper while this order stands.');
    }

    /**
     * THE PREMISE OF BOTH CASES ABOVE: the fixture really moves stock on the happy path.
     *
     * If this checkout decremented nothing — a missing `stock_management` row, a plan that fails to
     * resolve, a cart the handler does not find — then "the stock came back" and "the stock never
     * left" are the same observation and both cases are vacuous. This is the control.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_the_fixture_really_decrements_on_a_successful_order(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();

        $this->placeOrder($path, $store, $customer, $shippingId);

        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            "`$path` wrote no order on the happy path, so neither failure case above is measuring "
            . 'the window it claims to measure');
        $this->assertSame(self::OPENING_STOCK - 2, $this->stockOf($product),
            "`$path` moved no stock on the happy path, so the compensation cases above cannot "
            . 'distinguish a restored decrement from one that never happened');
    }

    // =============================================================================== the basket

    /**
     * A CHECKOUT THAT FAILS LEAVES THE BASKET AS IT WAS, AND PRESSING AGAIN WORKS.
     *
     * Both writers emptied the basket line by line in their stock loop, before the order was written.
     * The goods were given back when the write failed; the basket was not. The shopper was left with
     * an error, no order and nothing to order again.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_a_failed_checkout_leaves_the_basket_as_it_was_and_can_be_repeated(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();
        $this->addToBasket($store, $customer);

        $before = $this->basketOf($customer);
        $this->assertCount(2, $before, 'the fixture has no two-line basket');

        $failing = true;

        \App\Models\Order::created(static function () use (&$failing): void {
            if ($failing) {
                throw new \RuntimeException('simulated failure after the insert, inside the boundary');
            }
        });

        $this->placeOrder($path, $store, $customer, $shippingId)->assertStatus(500);

        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count());
        $this->assertSame(self::OPENING_STOCK, $this->stockOf($product));
        $this->assertSame($before, $this->basketOf($customer),
            "`$path` failed, and the shopper has neither an order nor the basket it was to be made from");

        $failing = false;

        $this->assertSame(1, (int) $this->placeOrder($path, $store, $customer, $shippingId)->json('status'),
            'the same basket could not be ordered again after the failure');
        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count());
        $this->assertSame(self::OPENING_STOCK - 2, $this->stockOf($product));
        $this->assertSame([], $this->basketOf($customer), 'an ordered basket is still in the basket');
    }

    /**
     * THE SAME FOR A REFUSAL HALF-WAY THROUGH THE LINES: a product that is deleted while the checkout
     * runs. The first line was already taken out of the basket when the second one was refused.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_a_refusal_at_the_second_line_leaves_the_whole_basket_and_can_be_repeated(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();
        $this->addToBasket($store, $customer);

        $before = $this->basketOf($customer);
        $deleted = null;

        // The lines are read newest first, so the first stock movement belongs to the added product.
        DB::connection()->beforeExecuting(function (string $sql) use (&$deleted, $product): void {
            if ($deleted === null && str_starts_with($sql, 'update "products" set "product_stock"')) {
                $deleted = (array) DB::table('products')->where('id', $product->id)->first();
                DB::table('products')->where('id', $product->id)->delete();
            }
        });

        $answer = $this->placeOrder($path, $store, $customer, $shippingId);

        $this->assertNotNull($deleted, 'the checkout took no stock, so nothing was refused half-way');
        $answer->assertStatus(200);
        $this->assertSame(0, (int) $answer->json('status'));
        $this->assertSame('Product not found .', $answer->json('data.message'));
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count());
        $this->assertSame($before, $this->basketOf($customer),
            "`$path` refused the second line and threw the first one out of the basket");

        // The product is back, and the shopper presses again at once.
        DB::table('products')->insert($deleted);
        (new Product)->flushCache();

        $again = $this->placeOrder($path, $store, $customer, $shippingId);

        $this->assertSame(1, (int) $again->json('status'),
            'the refused checkout kept its claim, so the next one was taken for a duplicate: '
            . $again->json('data.message'));
        $this->assertSame([], $this->basketOf($customer));
    }

    /**
     * A BASKET LINE IS ORDERED ONCE.
     *
     * Two checkouts can read the same basket before either has written its order: the intake claim
     * only stops two that are alike, and the same basket sent with another payment method is not. What
     * the other checkout leaves behind is staged here -- the lines are gone when this one is about to
     * write -- and the real race is in `verify-checkout-basket-once-on-mysql.php`.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_a_line_that_left_the_basket_in_the_meantime_is_not_ordered_again(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();
        $gone = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$gone, $customer): void {
            if (! $gone && str_starts_with($sql, 'update "products" set "product_stock"')) {
                $gone = true;
                DB::table('carts')->where('customer_id', $customer->id)->delete();
            }
        });

        $answer = $this->placeOrder($path, $store, $customer, $shippingId);

        $this->assertTrue($gone, 'the checkout took no stock, so nothing was staged');
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            "`$path` ordered a line that another checkout had already taken out of the basket");
        $answer->assertStatus(200);
        $this->assertSame(0, (int) $answer->json('status'));
        $this->assertSame('Your cart has changed. Please review it and try again.', $answer->json('data.message'));
        $this->assertSame(self::OPENING_STOCK, $this->stockOf($product), 'the refusal kept the goods');

        // And the refusal holds nothing back: a new basket can be ordered at once.
        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 2, 'price' => 20.00, 'store_id' => $store->id,
        ]);

        $this->assertSame(1, (int) $this->placeOrder($path, $store, $customer, $shippingId)->json('status'));
        $this->assertSame(self::OPENING_STOCK - 2, $this->stockOf($product));
    }

    /**
     * ONLY THE LINES OF THIS ORDER GO: another shopper's line for the same product stays, and so does
     * this shopper's own basket in another store.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_an_order_takes_only_its_own_lines_out_of_the_baskets(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();
        [, $otherStore] = $this->makeTenant();

        $neighbour = Customer::forceCreate([
            'first_name' => 'Next', 'last_name' => 'Shopper', 'email' => 'next-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $line = ['product_id' => $product->id, 'variant_id' => 0, 'qty' => 1, 'price' => 10.00];
        $stay = [
            DB::table('carts')->insertGetId($line + ['customer_id' => $neighbour->id, 'store_id' => $store->id]),
            DB::table('carts')->insertGetId($line + ['customer_id' => $customer->id, 'store_id' => $otherStore->id]),
        ];
        (new Cart)->flushCache();

        $this->assertSame(1, (int) $this->placeOrder($path, $store, $customer, $shippingId)->json('status'));
        $this->assertSame($stay, DB::table('carts')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * The name a shopper wants on a cup reaches the merchant's order screen. Only the web checkouts
     * handed it over; an order from an app left it on a basket line that was gone.
     *
     * @dataProvider apiOrderWriters
     */
    public function test_what_the_shopper_asked_for_moves_from_the_basket_to_the_order(string $path): void
    {
        [$store, $customer, $product, $shippingId] = $this->checkout();
        $field = \App\Models\ProductCustomisation::forceCreate([
            'store_id' => $store->id, 'product_id' => $product->id, 'type' => 'text', 'label' => 'Name on the cup',
            'required' => 0, 'position' => 1, 'status' => 1, 'max_length' => 40,
        ]);
        $line = (int) DB::table('carts')->where('customer_id', $customer->id)->value('id');
        \App\Services\ProductCustomisations::record($store->id, $product->id, $line, [$field->id => 'Omar']);
        $this->assertCount(1, \App\Services\ProductCustomisations::forCart($store->id, $line), 'premise: the answer is on the basket line');

        $this->placeOrder($path, $store, $customer, $shippingId);

        $order = (int) DB::table('orders')->where('store_id', $store->id)->value('id');
        $this->assertGreaterThan(0, $order);
        $this->assertSame(['Omar'], \App\Services\ProductCustomisations::forOrder($store->id, $order)->pluck('value')->all());
    }

    // ============================================================================== the fixture

    /** A second line in the basket, for a product of the same store. */
    private function addToBasket($store, Customer $customer): Product
    {
        $product = Product::forceCreate([
            'name' => 'd13-second-' . uniqid(), 'slug' => 'd13-second-' . uniqid(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 5.00, 'sale_price' => 5.00,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 5.00, 'store_id' => $store->id,
        ]);

        return $product;
    }

    /** The shopper's basket as the table holds it: `Cart` is both cached and scoped. */
    private function basketOf(Customer $customer): array
    {
        return DB::table('carts')->where('customer_id', $customer->id)->orderBy('id')->get()
            ->map(fn ($line) => (array) $line)->all();
    }

    /**
     * A store with stock management ON, a customer, a two-unit cart and a shipping row.
     *
     * @return array{0: \App\Models\Store, 1: Customer, 2: Product, 3: int}
     */
    private function checkout(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'd13-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        /* Several handlers read the platform admin through `Cache::remember('admin_details', ...)`,
           so without this they see the pre-fixture User. */
        Cache::forget('admin_details');

        foreach ([
            'stock_management' => 'on',
            'out_of_stock_threshold' => '0',
            'notification' => '[]',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('countries')->insertOrIgnore([
            'id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('states')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cities')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'D13', 'last_name' => 'Shopper',
            'email' => 'd13-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'd13-' . uniqid(), 'slug' => 'd13-' . uniqid(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 10.00, 'sale_price' => 10.00,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 2, 'price' => 20.00, 'store_id' => $store->id,
        ]);

        return [$store, $customer, $product, $shippingId];
    }

    private function placeOrder(string $path, $store, Customer $customer, int $shippingId)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('d13')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/' . $path, [
            'customer_id' => $customer->id,
            'billing_info' => [
                'firstname' => 'D13', 'lastname' => 'Shopper', 'email' => 'd13@example.test',
                'billing_user_telephone' => '555111222',
                'billing_address' => 'Street', 'billing_postecode' => '11111',
                'billing_country' => 'Testland', 'billing_state' => 'Teststate',
                'billing_city' => 'Testcity', 'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => 'Testland', 'delivery_state' => 'Teststate',
                'delivery_city' => 'Testcity',
            ],
            'payment_type' => 'cod',
            'delivery_id' => $shippingId,
            'method_id' => $shippingId,
        ]);
    }

    /** Read through the table, NOT the model: `Product` is `Cachable`. */
    private function stockOf(Product $product): int
    {
        return (int) DB::table('products')->where('id', $product->id)->value('product_stock');
    }
}
