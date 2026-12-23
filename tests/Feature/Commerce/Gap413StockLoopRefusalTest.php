<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use ReflectionMethod;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `GAP-413` (1) — STOCK CONSUMED, NO ORDER, HTTP 500, ON THE `cod` / `bank_transfer` WRITER.
 * =================================================================================================
 *
 * `PaymentService::getProductStatus()` is the order writer `process()` dispatches to for the two
 * payment types that take no money at checkout. Its stock loop sits ABOVE
 * `DB::beginTransaction()`, and `restoreStockDecrements()` is reached only from THAT transaction's
 * `catch` — so a refusal inside the loop returned with the earlier lines of the same basket already
 * decremented and nothing to give them back.
 *
 * TWO INDEPENDENT DEFECTS ON THE SAME RETURNS, and this file drives both:
 *
 *  (a) **THE REFUSAL COULD NOT REFUSE.** `$this->error()` answers a `JsonResponse`, and the
 *      `cod`/`bank_transfer` arm of `PaymentController::processPayment()` does
 *      `new RedirectResponse($response->getTargetUrl())`. `JsonResponse` has no such method, so
 *      `Macroable::__call` raises `BadMethodCallException` and the shopper gets HTTP 500 instead of
 *      the message. The same defect on the guest coupon-cap return was fixed in this file by
 *      changing it to `redirect()->back()->with('error', ...)` with the message string unchanged;
 *      that is the remedy copied here, so no shopper-visible text and no translation key moves.
 *
 *  (b) **THE STOCK WAS NEVER GIVEN BACK.** The remedy is the one seven sibling handlers already
 *      carry and `GatewayStockDecrementRoutingTest` already pins for them:
 *      `$this->restoreStockDecrements($appliedStockChanges);` immediately before every in-loop
 *      exit. That test reads `app/Http/Controllers/` only, which is exactly why this writer — the
 *      live web `process-order` rail, in `app/Services/` — was never covered by it.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WAS MEASURED ABOUT REACHABILITY, because the fix's shape depends on it
 * -------------------------------------------------------------------------------------------------
 *
 * The method holds **SEVEN** `$this->error()` returns, not six (the docblock at
 * `CRASH 2 — THE REFUSAL ITSELF` said six while its own breakdown enumerated 3 + 1 + 3; the
 * breakdown's total is the right one). Counted with `token_get_all()`, so the paragraph's own prose
 * about them is not counted.
 *
 *   * THREE ARE DEAD: the `if ($stockFailure = $this->decrementStockOrFail(..., false))` sites.
 *     With `$rejectOnShortfall = false` **every** return path of that method answers `null` —
 *     measured here by driving it against a product at zero stock, not read off the source.
 *   * TWO ARE REACHABLE ONLY BY A RACE: both cart readers DROP a line whose product or variant row
 *     is gone (`Cart::cart_list_cookie()`, `ApiController::cart_list()`), and `foreignBasketLines()`
 *     refuses a variant belonging to another product above the loop. So the two
 *     `'Product not found .'` exits need the row to vanish BETWEEN the priced basket and the loop —
 *     a merchant deleting a product while a shopper checks out. That is the window this file drives.
 *   * TWO ARE EFFECTIVELY UNREACHABLE: `'Please fill proper product json field .'` needs a priced
 *     line with `product_id` 0 or empty, which both readers drop for the same reason
 *     (`Product::find(0)` is null); and `'Somthing went wrong.'` sits after `DB::commit()`, whose
 *     `catch` rethrows, so `$order` and `$OrderBillingDetail` are both set by the time it is tested.
 *
 * All seven are repaired, because (a) is a property of the CALLER's arm rather than of any one
 * refusal: a `JsonResponse` returned from this method is a 500 wherever it comes from.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS FILE DELIBERATELY DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 *
 * Nothing about concurrency. `lockForUpdate()` compiles to nothing on SQLite and `Cache::lock` is
 * process-local under `CACHE_STORE=array`, so no Feature test here can fail for a contention
 * reason. And nothing about the uncompensated window for a THROW: `PaymentService` is one of the
 * nine writers `PreTransactionStockGiveBackTest` counts as still carrying F192's gap, that count is
 * asserted, and closing it is a separate decision. This file closes the `return` paths only.
 */
final class Gap413StockLoopRefusalTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    private const WRITER = 'app/Services/PaymentService.php';

    private const OPENING_STOCK = 50;

    /** The product id the loop took units from before the window was opened, or null. */
    private ?int $ssTakenFrom = null;

    /*
     * ---------------------------------------------------------------------------------------------
     * THE DRIVEN CASE — the live web rail, not a proxy
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE CONTROL. Without it every assertion below is satisfied by a checkout that never ran.
     *
     * The same two-line basket, nothing deleted: an order is written and BOTH lines are taken off
     * the shelf. Read RAW, because `Product` is `Cachable` and an Eloquent read can serve the
     * pre-write row.
     */
    public function test_premise_the_two_line_basket_completes_and_takes_stock_from_both_lines(): void
    {
        [$store, $customer, $first, $second] = $this->checkout();

        $response = $this->postCheckout($store, $customer);

        $this->assertNotSame(500, $response->status(),
            'the fixture itself 500s, so the refusal case below would be measuring the same crash');
        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'the fixture wrote no order, so this rail never reached its writer and every assertion '
            . 'about a refusal on it would pass vacuously');

        $this->assertSame(self::OPENING_STOCK - 1, $this->rawStock($first),
            'the first line was not decremented, so there is no stock for a later refusal to lose');
        $this->assertSame(self::OPENING_STOCK - 1, $this->rawStock($second),
            'the second line was not decremented');
    }

    /**
     * THE DEFECT, BOTH HALVES, IN ONE REQUEST.
     *
     * One basket, two lines. The moment the loop takes the first line's units off the shelf, the
     * OTHER line's product row is deleted — which is precisely the window the refusal needs, and
     * the only one it has: both cart readers drop a line whose row is already gone, so a stale
     * basket cannot reach the loop at all.
     *
     * Three things are asserted and each is a different finding:
     *
     *   * the shopper gets the REFUSAL and not a 500 — defect (a);
     *   * the first line's stock is back where it started, read RAW — defect (b);
     *   * no order row exists, so the refusal really did abandon the checkout rather than write a
     *     short order.
     *
     * And the premise that the loop was entered at all is asserted from the observed `UPDATE`,
     * because "stock unchanged" is also what a request refused ABOVE the loop produces — the exact
     * reading that made the first version of `PreTransactionStockGiveBackTest` pass for the wrong
     * reason.
     */
    public function test_a_line_whose_product_vanishes_mid_loop_refuses_and_gives_the_stock_back(): void
    {
        [$store, $customer, $first, $second] = $this->checkout();

        $this->deleteTheOtherProductOnTheFirstDecrement($first, $second);

        $response = $this->postCheckout($store, $customer);

        $this->assertNotNull($this->ssTakenFrom,
            'no line was decremented at all, so the stock loop was never entered and this case is '
            . 'measuring a refusal somewhere above it');

        $taken = (int) $this->ssTakenFrom === (int) $first->id ? $first : $second;

        $this->assertNotSame(500, $response->status(),
            'the refusal is still a JsonResponse handed to `getTargetUrl()`: the shopper gets a '
            . 'BadMethodCallException instead of the message. GAP-413 (1)(a).');
        $this->assertSame(302, $response->status(),
            'the refusal did not come back as a redirect the storefront can follow');
        $response->assertSessionHas('error', 'Product not found .');

        $this->assertSame(self::OPENING_STOCK, $this->rawStock($taken),
            'the refusal left the earlier line of the same basket decremented: '
            . '`restoreStockDecrements()` did not run above the transaction. Stock consumed, no '
            . 'order. GAP-413 (1)(b).');

        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'the refusal still wrote an order');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE REACHABILITY MEASUREMENT the fix's shape rests on
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE THREE `$stockFailure` EXITS ARE DEAD, DRIVEN RATHER THAN READ.
     *
     * `decrementStockOrFail()` is called three times in this writer and all three pass
     * `$rejectOnShortfall = false`. Under that flag every return path of the method answers `null`:
     * applied, nothing-to-decrement, and the forced oversell. So the `if ($stockFailure = ...)`
     * body cannot execute — which is why no give-back is added in front of those three, and adding
     * one would be a FIFTH give-back that returns the same units twice.
     *
     * Measured against a product at zero stock, the one input that makes the service refuse at all.
     */
    public function test_the_stock_failure_exits_are_dead_while_the_shortfall_flag_is_false(): void
    {
        [, $store] = $this->makeTenant();

        $empty = Product::forceCreate([
            'name' => 'gap413-empty-' . $this->uniqueFixtureRef(),
            'slug' => 'gap413-empty-' . $this->uniqueFixtureRef(),
            'product_stock' => 0, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 10.0, 'sale_price' => 10.0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        /* THE PREMISE FIRST, because the call itself moves this figure: with the flag `false` the
           service FORCES the shortfall through, so after it the column reads -3 and asserting the
           premise afterwards measures the opposite of what it says. */
        $this->assertSame(0, (int) DB::table('products')->where('id', $empty->id)->value('product_stock'),
            'premise: the product under test holds no stock, so there is a shortfall to refuse');

        $service = app(PaymentService::class);
        $method = new ReflectionMethod($service, 'decrementStockOrFail');
        $method->setAccessible(true);

        $applied = [];
        $answer = $method->invokeArgs($service, [&$applied, 'product', $empty, 3, false]);

        $this->assertNull($answer,
            'decrementStockOrFail() answered a refusal payload with $rejectOnShortfall = false, so '
            . 'the three `if ($stockFailure = ...)` exits in getProductStatus() are NOT dead and '
            . 'the classification this fix rests on is wrong. Re-derive it before trusting the '
            . 'give-back accounting below.');

        /*
         * AND THE REFUSAL REALLY WAS REACHED rather than the call quietly doing nothing: the flag
         * sends it down the FORCED arm, which oversells deliberately (`Log::critical`, "order kept,
         * stock oversold") and records the decrement so a later give-back can return it. Without
         * this the `assertNull` above would also be satisfied by the "nothing to decrement" exit,
         * which is a different branch and would not prove the shortfall arm answers null.
         */
        $this->assertSame(-3, (int) DB::table('products')->where('id', $empty->id)->value('product_stock'),
            'the shortfall was not forced through, so `assertNull` above passed on the '
            . '"nothing to decrement" branch instead of the refusal one');
        $this->assertSame(
            [['kind' => 'product', 'id' => $empty->id, 'store_id' => $store->id, 'quantity' => 3]],
            $applied,
            'the forced decrement was not recorded in the accumulator, so a give-back would have '
            . 'nothing to return'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE RATCHET — stated on the writer's own comment-stripped body
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * NO `$this->error()` SURVIVES IN THIS WRITER, because its caller stringifies a redirect.
     *
     * This is defect (a) stated as a property rather than as a list of sites: every return of
     * `getProductStatus()` is handed to the `cod`/`bank_transfer` arm, which calls `getTargetUrl()`
     * on it. A `JsonResponse` from ANY of them is a `BadMethodCallException`, so the safe set is
     * "no `$this->error()` at all" rather than "not these six".
     *
     * Comments are dropped by token type, so the method's own long paragraph about
     * `return $this->error(['message' => __('This coupon has expired.')]);` cannot satisfy or break
     * it — the census-reads-comments trap `CLAUDE.md` §3 records eight times.
     */
    public function test_the_writer_hands_its_caller_no_json_response(): void
    {
        $body = $this->writerBody();

        $this->assertSame(0, substr_count($body, '$this->error('),
            'getProductStatus() still answers `$this->error()` somewhere. Every one of its returns '
            . 'reaches `new RedirectResponse($response->getTargetUrl())` in '
            . 'PaymentController::processPayment()\'s cod/bank_transfer arm, and JsonResponse has '
            . 'no getTargetUrl() -- so that path is a 500 and the refusal never reaches the shopper.');
    }

    /**
     * EVERY IN-LOOP EXIT GIVES BACK WHAT THE BASKET ALREADY TOOK — counted, and counted at FIVE.
     *
     * Five is the whole set for this writer: three in the stock loop, one in the transaction's
     * own `catch`, and since 2026-12-22 one for a coupon that somebody else took meanwhile, which
     * returns from the transaction and so never meets the `catch`. A SIXTH would mean the same decrements can be returned twice, which ADDS stock
     * that was never taken — the opposite error and the harder one to notice, which is the reason
     * `PreTransactionStockGiveBackTest` counts the sibling writer's four rather than flooring them.
     *
     * The three in-loop ones are asserted as ADJACENT PAIRS on whitespace-collapsed source, so a
     * give-back that drifts away from the return it belongs to fails here rather than passing a
     * count.
     */
    public function test_every_in_loop_refusal_gives_back_what_it_took(): void
    {
        $body = $this->writerBody();
        $flat = (string) preg_replace('/\s+/', ' ', $body);

        $this->assertSame(5, substr_count($body, '$this->restoreStockDecrements($appliedStockChanges)'),
            'the number of stock give-backs in getProductStatus() has changed. Five is the whole '
            . 'set: three in-loop refusals, the spent coupon and the transaction catch. A sixth can return the same '
            . 'decrements twice, which adds stock that was never taken.');

        foreach ([
            "'Product not found .'" => 2,
            "'Please fill proper product json field .'" => 1,
        ] as $message => $expected) {
            $this->assertSame($expected, substr_count($flat, 'back()->with(\'error\', ' . $message . ')'),
                'the in-loop refusal ' . $message . ' is no longer a redirect carrying that exact '
                . 'message, or a site was added or lost. The message text is pinned deliberately: '
                . 'GAP-413 repairs how this writer refuses and what it gives back, never what it says.');

            $this->assertSame(
                $expected,
                substr_count(
                    $flat,
                    '$this->restoreStockDecrements($appliedStockChanges); return redirect()->'
                    . 'back()->with(\'error\', ' . $message . ')'
                ),
                'an in-loop refusal (' . $message . ') is not immediately preceded by its '
                . 'give-back, so a basket whose earlier lines were already decremented loses them: '
                . 'stock consumed, no order. GAP-413 (1)(b).'
            );
        }

        /*
         * AND THE THREE DECREMENT SITES STILL PASS `false`, which is the premise of the "dead"
         * classification above AND of the give-back accounting: with `true` the service gives the
         * stock back itself before answering, so a fourth in-loop give-back would be the fifth.
         */
        $this->assertSame(3, substr_count($flat, ', $qtyy, false)'),
            'getProductStatus() no longer makes exactly three decrementStockOrFail() calls with '
            . '$rejectOnShortfall = false. The three `$stockFailure` exits are dead only while that '
            . 'flag is false, and the give-back count of four is derived from it.');
    }

    // ------------------------------------------------------------------ fixture

    /** `getProductStatus()`'s body with comments dropped by token type. */
    private function writerBody(): string
    {
        foreach ($this->methodsIn(self::WRITER) as $method) {
            if ($method['name'] === 'getProductStatus') {
                return $method['body'];
            }
        }

        $this->fail('PaymentService no longer declares getProductStatus(), so this census is '
            . 'measuring nothing');
    }

    /**
     * Delete the product of whichever line the loop has NOT yet reached, the instant it takes the
     * first line's units.
     *
     * `DB::listen` fires after the statement completes and the stock loop runs OUTSIDE any
     * transaction, so the delete stands. `Product` is `Cachable` and the cart reader has already
     * warmed `Product::find()` for both lines, so the model cache is flushed too — without that the
     * loop's own lookup serves the pre-delete row and the window never opens.
     *
     * WHICH line is deleted is decided from the observed EFFECT and not from the fixture's
     * insertion order, nor from the statement's bindings. The priced basket's order is the cart
     * reader's, and measured here it is the REVERSE of the insertion order — and the first version
     * of this helper took the id from `end($query->bindings)`, which on this statement is the
     * QUANTITY: `decrementProductStock()` compiles a hold-aware conditional update whose bindings
     * run `[updated_at, id, qty, store_id, line_key, now, …, qty]`. It therefore deleted the line
     * that had just been decremented, the loop found the other one present, and the checkout
     * COMPLETED — 302 to `order-complete`, one order, assertions passing on a case that was
     * measuring nothing. So the table is asked which line has lost units instead.
     */
    private function deleteTheOtherProductOnTheFirstDecrement(Product $first, Product $second): void
    {
        DB::listen(function ($query) use ($first, $second) {
            if ($this->ssTakenFrom !== null || ! str_contains(strtolower($query->sql), 'update "products"')) {
                return;
            }

            /* A conditional UPDATE can affect zero rows, which is a refusal and not a decrement, so
               the window is opened only once a line has really lost units. */
            $taken = $this->rawStock($first) < self::OPENING_STOCK
                ? $first
                : ($this->rawStock($second) < self::OPENING_STOCK ? $second : null);

            if ($taken === null) {
                return;
            }

            $this->ssTakenFrom = (int) $taken->id;

            $victim = (int) $taken->id === (int) $first->id ? $second : $first;

            DB::table('products')->where('id', $victim->id)->delete();
            (new Product)->flushCache();
        });
    }

    private function rawStock(Product $product): int
    {
        return (int) DB::table('products')->where('id', $product->id)->value('product_stock');
    }

    /**
     * The live web checkout door, as a signed-in shopper.
     *
     * `actingAs($c, 'customers')` also calls `shouldUse('customers')`, which makes `auth()->user()`
     * — the DEFAULT guard, the one `getCurrentStore()` reads — the Customer. In production the
     * default guard is `web` with nobody in it, so it is put back (`CLAUDE.md` §1,
     * `PlatformUploaderDoorsTest::asAShopper()`).
     */
    private function postCheckout($store, Customer $customer)
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this->post('/' . $store->slug . '/process-order', [
            'slug' => $store->slug,
            'customer_id' => $customer->id,
            'payment_type' => 'cod',
            'billing_info' => [
                'firstname' => 'Gap', 'lastname' => 'Shopper', 'email' => $customer->email,
                'billing_user_telephone' => '555111222',
                'billing_address' => 'Street', 'billing_postecode' => '11111',
                'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
                'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ]);
    }

    /**
     * A store whose id is neither 1 nor its owner's, a shopper, and a TWO-LINE basket.
     *
     * Two lines is the whole point: with one line there is nothing for a refusal to have already
     * taken, and the defect is invisible.
     *
     * @return array{0: \App\Models\Store, 1: Customer, 2: Product, 3: Product}
     */
    private function checkout(): array
    {
        Mail::fake();

        /* Several handlers memoise the platform admin for an hour and CACHE_STORE=array outlives a
           fixture, so a store created after the first request would be invisible. */
        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        /* NEITHER STORE 1 NOR ITS OWNER'S USER ID: `getCurrentStore()` hands some principals the
           literal 1, so on a fixture where those are one number a handler resolving the wrong one
           would still answer correctly. */
        $this->makeStore($this->makeMerchant());
        $this->makeMerchant();

        [$merchant, $store] = $this->makeTenant();

        $this->assertGreaterThan(1, (int) $store->id, 'premise: the store under test is not store 1');
        $this->assertNotSame((int) $store->id, (int) $store->created_by,
            'premise: the store id is not its owner\'s user id either');

        $planId = (int) DB::table('plans')->insertGetId([
            'name' => 'gap413-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        (new User)->flushCache();
        Cache::forget('admin_details');

        foreach ([
            'stock_management' => 'on',
            'out_of_stock_threshold' => '0',
            'notification' => '[]',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new Setting)->flushCache();

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $customer = Customer::forceCreate([
            'first_name' => 'Gap', 'last_name' => 'Shopper',
            'email' => 'gap413-' . $this->uniqueFixtureRef() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $first = $this->line($store, $customer, 'first');
        $second = $this->line($store, $customer, 'second');

        (new Cart)->flushCache();

        $this->assertSame(2, (int) DB::table('carts')->where('store_id', $store->id)->count(),
            'premise: the basket under test holds two lines');

        return [$store, $customer, $first, $second];
    }

    private function line($store, Customer $customer, string $which): Product
    {
        $product = Product::forceCreate([
            'name' => 'gap413-' . $which . '-' . $this->uniqueFixtureRef(),
            'slug' => 'gap413-' . $which . '-' . $this->uniqueFixtureRef(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100.00, 'sale_price' => 100.00, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 100.00, 'store_id' => $store->id,
        ]);

        return $product;
    }
}
