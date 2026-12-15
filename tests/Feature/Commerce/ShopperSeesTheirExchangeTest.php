<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `RET-003` / `RET-004` / `RET-007` -- THE SHOPPER'S OWN VIEW OF AN EXCHANGE.
 * ==========================================================================
 *
 * The three requirements, from `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `04-F` block:
 *
 *     RET-003  تنفيذ الاستبدال عبر طلب جديد مرتبط.
 *              Carry out an exchange through a new linked order
 *     RET-004  معالجة فروق السعر والشحن والدفع.
 *              Account for price, shipping and payment differences
 *     RET-007  الحفاظ على الطلب الأصلي وسجل البيع دون محو.
 *              Keep the original order and the sales record without erasing it
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SHOPPER COULD NOT SEE ANY OF IT, AND WHY THAT FOLLOWED FROM THE RULING RATHER THAN FROM A
 * BUG.
 *
 * Owner ruling `J41` (2026-12-02) records exchanges as auditable operations linked to the original
 * delivered order and forbids reopening that order. `App\Services\OrderExchange` honours the second
 * clause in the strongest available way: no statement in it writes `orders`, not even `updated_at`,
 * and it creates no second order row -- one would be a second sale in `GrossMerchandiseValue`,
 * `Customer::total_spend()`, `OrderExport`, `ReportController` and six more revenue readers.
 *
 * The consequence is that nothing a shopper reads moves when their goods are swapped. Measured
 * before this change: `front_end/sections/order_return_list.blade.php` and
 * `front_end/sections/order_detail.blade.php` contained no reference to `order_exchanges` or to
 * `OrderExchange`, and the only two views in the tree that did were both on the MERCHANT side. So a
 * shopper whose returned item had been replaced saw their refund request and nothing else: no
 * replacement item, no units, and -- when the replacement cost more -- no statement anywhere that
 * they owed a difference. `RET-004` is "account for price, shipping and payment differences"; the
 * difference was accounted for in the record and stated to one of the two parties.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE PINS, AND THE SHAPE OF ASSERTION IT AVOIDS.
 *
 * Each case drives the real route (`GET {storeSlug}/order-return-list`) as a real signed-in shopper
 * and reads the rendered HTML out of the JSON envelope. Every NEGATIVE case carries a POSITIVE
 * CONTROL in the same render, because a "the foreign name is absent" assertion passes just as well
 * when the screen rendered nothing at all -- which is the shape `.claude/agents/tenant-authz-
 * reviewer.md` lists eighth and the shape that made two cases of this feature's merchant-side tests
 * pass vacuously on their first draft.
 *
 * THE EXCHANGE IS ALWAYS WRITTEN THROUGH THE ENGINE, never inserted as a row. A hand-built
 * `order_exchanges` row can carry a combination the service would refuse to write, and a reader
 * test that renders one proves the view works against data that cannot occur.
 *
 * ORACLES FOR "NOTHING WAS WRITTEN" ARE RAW `DB::table()` READS. `Order` is `Cachable` and this
 * project has three recorded false readings from asserting through a model after a write.
 */
class ShopperSeesTheirExchangeTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const OPERATOR = 9701;
    private const STORE_A = 9711;
    private const STORE_B = 9712;
    private const SHOPPER_A = 9721;
    private const SHOPPER_B = 9722;
    private const SHOPPER_OTHER_STORE = 9723;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        /* `XSS::handle()`'s updater gate would otherwise send a `super admin` to
           `LaravelUpdater::welcome` under `RefreshDatabase`, and a case would photograph a 302 to
           /update rather than reaching the handler. */
        $this->satisfyUpdaterGate();

        DB::table('users')->insert([
            'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op-shopexch@example.test',
            'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
            'current_store' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([self::STORE_A => 'store-a-shopexch', self::STORE_B => 'store-b-shopexch'] as $id => $slug) {
            DB::table('stores')->insert([
                'id' => $id, 'name' => 'Store ' . $id, 'email' => $slug . '@example.test',
                'theme_id' => '1', 'slug' => $slug,
                'created_by' => self::OPERATOR, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([
            self::SHOPPER_A => ['Ada', self::STORE_A],
            self::SHOPPER_B => ['Bo', self::STORE_A],
            self::SHOPPER_OTHER_STORE => ['Cy', self::STORE_B],
        ] as $id => [$name, $storeId]) {
            DB::table('customers')->insert([
                'id' => $id, 'first_name' => $name, 'last_name' => 'Buyer',
                'email' => strtolower($name) . '-shopexch@example.test', 'store_id' => $storeId,
                'password' => bcrypt('not-a-real-credential'), 'status' => 1,
                'billable_id' => self::OPERATOR, 'billable_type' => User::class,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Cache::flush();

        parent::tearDown();
    }

    /** @return array<int, array{0: string}> */
    public static function directions(): array
    {
        return [['en'], ['ar']];
    }

    // =============================================================================================
    //  WHAT THE SHOPPER NOW SEES
    // =============================================================================================

    /**
     * `RET-003` AND `RET-004`: the replacement item, the units and the money difference reach the
     * shopper who is owed it, in both reading directions.
     */
    #[DataProvider('directions')]
    public function test_a_shopper_sees_the_replacement_item_and_the_difference(string $locale): void
    {
        app()->setLocale($locale);

        $returned = $this->makeProduct(self::STORE_A, 'ReturnedWidget', 200);
        $replacement = $this->makeProduct(self::STORE_A, 'ReplacementWidget', 130);
        $order = $this->deliveredReturnedOrder($returned, self::SHOPPER_A, self::STORE_A);
        $this->seedRefund($order, self::STORE_A, (int) $returned->id);
        $this->recordExchange($order, $returned, $replacement, '130');

        $html = $this->returnsList(self::SHOPPER_A, 'store-a-shopexch');

        $this->assertStringContainsString(
            'ReplacementWidget',
            $html,
            'the shopper must be told WHICH item replaced the one they returned'
        );
        $this->assertStringContainsString(
            '70.00',
            $html,
            'RET-004: the price difference must be stated to the shopper, not only recorded'
        );
        $this->assertStringContainsString(
            __('The difference is owed back to you.'),
            $html,
            'a cheaper replacement leaves the shopper owed money and the screen must say so, in '
                . 'the locale being rendered (' . $locale . ')'
        );
    }

    /**
     * `RET-004`, THE DIRECTION THAT COSTS THE SHOPPER MONEY, AND THE ONE SENTENCE THAT MUST NEVER
     * APPEAR.
     *
     * A replacement dearer than the credit leaves the shopper owing the difference. The project's
     * standing rule is that an unconfirmed collection may remain pending but must never be
     * represented as settled -- so the screen states the debt and does NOT state a settlement.
     *
     * Driven in English only, because the assertion that the word "Settled." is absent is a
     * substring assertion and "Not settled yet." differs from it by one letter's case.
     */
    #[Test]
    public function test_a_shopper_who_owes_a_difference_is_told_so_and_is_never_told_it_is_settled(): void
    {
        app()->setLocale('en');

        $returned = $this->makeProduct(self::STORE_A, 'CheapReturned', 200);
        $replacement = $this->makeProduct(self::STORE_A, 'DearReplacement', 260);
        $order = $this->deliveredReturnedOrder($returned, self::SHOPPER_A, self::STORE_A);
        $this->seedRefund($order, self::STORE_A, (int) $returned->id);
        $this->recordExchange($order, $returned, $replacement, '260');

        $html = $this->returnsList(self::SHOPPER_A, 'store-a-shopexch');

        $this->assertStringContainsString('DearReplacement', $html, 'premise: the exchange rendered');
        $this->assertStringContainsString(
            '60.00',
            $html,
            'the amount the shopper owes must be stated'
        );
        $this->assertStringContainsString(
            'You owe the difference.',
            $html,
            'RET-004: the shopper must be told that the difference is theirs to pay'
        );

        $state = (string) DB::table('order_exchanges')->where('store_id', self::STORE_A)->value('settlement_state');
        $this->assertNotSame(
            'settled',
            $state,
            'premise: this case is only meaningful while the collection is NOT settled'
        );
        $this->assertStringNotContainsString(
            'Settled.',
            $html,
            'an unconfirmed collection must never be represented to the shopper as settled. '
                . 'Stored state: ' . $state
        );
        $this->assertStringContainsString(
            'Not settled yet.',
            $html,
            'and the screen must say what is true instead, rather than printing nothing'
        );
    }

    /**
     * `RET-007`: reading this screen changes neither the order nor the exchange record.
     *
     * The whole raw `orders` row and the whole raw `order_exchanges` row are compared, so a write
     * to any column -- `updated_at` included -- fails here.
     */
    #[Test]
    public function test_the_screen_writes_nothing_to_the_order_or_the_exchange(): void
    {
        $returned = $this->makeProduct(self::STORE_A, 'UntouchedReturned', 200);
        $replacement = $this->makeProduct(self::STORE_A, 'UntouchedReplacement', 130);
        $order = $this->deliveredReturnedOrder($returned, self::SHOPPER_A, self::STORE_A);
        $this->seedRefund($order, self::STORE_A, (int) $returned->id);
        $this->recordExchange($order, $returned, $replacement, '130');

        $orderBefore = (array) DB::table('orders')->where('id', $order->id)->first();
        $exchangeBefore = (array) DB::table('order_exchanges')->where('store_id', self::STORE_A)->first();

        $html = $this->returnsList(self::SHOPPER_A, 'store-a-shopexch');

        $this->assertStringContainsString(
            'UntouchedReplacement',
            $html,
            'premise: the exchange must have rendered, or this case proves only that a blank page '
                . 'writes nothing'
        );

        $this->assertSame(
            $orderBefore,
            (array) DB::table('orders')->where('id', $order->id)->first(),
            'RET-007: rendering a shopper their own return must not write to the order'
        );
        $this->assertSame(
            $exchangeBefore,
            (array) DB::table('order_exchanges')->where('store_id', self::STORE_A)->first(),
            'and must not write to the exchange record either'
        );
    }

    // =============================================================================================
    //  WHOSE EXCHANGE IT IS
    // =============================================================================================

    /**
     * ONE SHOPPER'S EXCHANGE IS NOT ON ANOTHER'S LIST, in the same store.
     *
     * The handler's customer predicate (`$ownOrderIds`) is what bounds this, and it predates the
     * exchange read -- `P1-ORD-07` put it there after this screen listed every refund in the store.
     * The exchange read borrows it rather than rebuilding it, so this case is the assertion that it
     * really is borrowed.
     */
    #[Test]
    public function test_one_shoppers_exchange_is_not_on_another_shoppers_list(): void
    {
        $returnedA = $this->makeProduct(self::STORE_A, 'AdaReturned', 200);
        $replacementA = $this->makeProduct(self::STORE_A, 'AdaReplacement', 130);
        $orderA = $this->deliveredReturnedOrder($returnedA, self::SHOPPER_A, self::STORE_A);
        $this->seedRefund($orderA, self::STORE_A, (int) $returnedA->id);
        $this->recordExchange($orderA, $returnedA, $replacementA, '130');

        $returnedB = $this->makeProduct(self::STORE_A, 'BoReturned', 200);
        $replacementB = $this->makeProduct(self::STORE_A, 'BoReplacement', 150);
        $orderB = $this->deliveredReturnedOrder($returnedB, self::SHOPPER_B, self::STORE_A);
        $this->seedRefund($orderB, self::STORE_A, (int) $returnedB->id);
        $this->recordExchange($orderB, $returnedB, $replacementB, '150');

        $html = $this->returnsList(self::SHOPPER_B, 'store-a-shopexch');

        /* THE POSITIVE CONTROL. Without it, an empty render satisfies the assertion below. */
        $this->assertStringContainsString(
            'BoReplacement',
            $html,
            'premise: this shopper must see their OWN exchange, or the absence below proves nothing'
        );
        $this->assertStringNotContainsString(
            'AdaReplacement',
            $html,
            'one shopper must not see another shopper\'s exchange'
        );
    }

    /**
     * ANOTHER STORE'S EXCHANGE IS NOT ON THIS STORE'S LIST.
     *
     * `Product` carries `StoreScope` but is ABSENT from `config/tenancy.php`'s `scoped_models`, so
     * the scope adds no predicate for any principal and the replacement-name lookup is bounded only
     * by the `where('store_id', ...)` written out in the handler. This case is what asserts it.
     */
    #[Test]
    public function test_another_stores_exchange_is_not_on_this_stores_list(): void
    {
        $mineReturned = $this->makeProduct(self::STORE_A, 'MineReturned', 200);
        $mineReplacement = $this->makeProduct(self::STORE_A, 'MineReplacement', 130);
        $mineOrder = $this->deliveredReturnedOrder($mineReturned, self::SHOPPER_A, self::STORE_A);
        $this->seedRefund($mineOrder, self::STORE_A, (int) $mineReturned->id);
        $this->recordExchange($mineOrder, $mineReturned, $mineReplacement, '130');

        $foreignReturned = $this->makeProduct(self::STORE_B, 'ForeignReturned', 200);
        $foreignReplacement = $this->makeProduct(self::STORE_B, 'ForeignReplacement', 130);
        $foreignOrder = $this->deliveredReturnedOrder($foreignReturned, self::SHOPPER_OTHER_STORE, self::STORE_B);
        $this->seedRefund($foreignOrder, self::STORE_B, (int) $foreignReturned->id);
        $this->recordExchange($foreignOrder, $foreignReturned, $foreignReplacement, '130');

        $html = $this->returnsList(self::SHOPPER_A, 'store-a-shopexch');

        $this->assertStringContainsString(
            'MineReplacement',
            $html,
            'premise: this store\'s own exchange must render, or the absence below proves nothing'
        );
        $this->assertStringNotContainsString(
            'ForeignReplacement',
            $html,
            'another store\'s exchange must not appear on this store\'s returns list'
        );
    }

    /**
     * A SHOPPER WALKING ANOTHER STORE'S SLUG SEES THAT STORE'S EXCHANGES NOT AT ALL.
     *
     * The slug IS caller-supplied, and the exchange read takes its store from it -- `getStore($slug)`
     * rather than `getCurrentStore()`, because the latter reads the DEFAULT `web` guard, which is
     * null for a shopper and answers for the MERCHANT of a shopper who also holds a panel login. So
     * the question this case asks is whether the slug alone buys anything, and the answer must be
     * no: the orders are bounded by `customer_id` as well, which a slug cannot change.
     *
     * CLAUDE.md records four separate defects from a tenant predicate built out of caller-supplied
     * input, on the grounds that such a predicate "only compares the caller's own two values". This
     * read is not one of those -- the second value is the signed-in customer's own id -- and this
     * case is what says so rather than the paragraph above it.
     */
    #[Test]
    public function test_a_shopper_walking_another_stores_slug_sees_no_exchanges_of_that_store(): void
    {
        $mineReturned = $this->makeProduct(self::STORE_A, 'WalkMineReturned', 200);
        $mineReplacement = $this->makeProduct(self::STORE_A, 'WalkMineReplacement', 130);
        $mineOrder = $this->deliveredReturnedOrder($mineReturned, self::SHOPPER_A, self::STORE_A);
        $this->seedRefund($mineOrder, self::STORE_A, (int) $mineReturned->id);
        $this->recordExchange($mineOrder, $mineReturned, $mineReplacement, '130');

        $foreignReturned = $this->makeProduct(self::STORE_B, 'WalkForeignReturned', 200);
        $foreignReplacement = $this->makeProduct(self::STORE_B, 'WalkForeignReplacement', 130);
        $foreignOrder = $this->deliveredReturnedOrder($foreignReturned, self::SHOPPER_OTHER_STORE, self::STORE_B);
        $this->seedRefund($foreignOrder, self::STORE_B, (int) $foreignReturned->id);
        $this->recordExchange($foreignOrder, $foreignReturned, $foreignReplacement, '130');

        /* THE POSITIVE CONTROL IS THE SAME SHOPPER ON THEIR OWN SLUG, so a refusal that happens to
           blank every render is distinguished from the store predicate doing its work. */
        $this->assertStringContainsString(
            'WalkMineReplacement',
            $this->returnsList(self::SHOPPER_A, 'store-a-shopexch'),
            'premise: this shopper sees their own exchange on their own store'
        );

        $walked = $this->returnsList(self::SHOPPER_A, 'store-b-shopexch');

        /*
         * AND A SECOND POSITIVE CONTROL, ON THE WALKED SLUG ITSELF. The one above is the same
         * shopper on a DIFFERENT render, which proves the predicate works somewhere else rather
         * than proving this render drew anything: without a same-slug control the two exclusions
         * below are satisfied by store B's page being empty for any reason at all, and
         * `returnsList()`'s 200 assertion does not distinguish an empty rows area from a page
         * that rendered nothing but its own table header.
         *
         * THE OBVIOUS INSTRUMENT DOES NOT WORK HERE, and it is worth saying why so nobody adds
         * it back: `shopper-exchange-none` is the empty cell of a ROW, so a shopper with no
         * orders on this store produces no rows and therefore no marker. Measured -- the
         * assertion was written, run, and was red against correct behaviour. Driving store B's
         * OWN shopper on store B's slug is the control that actually holds: it proves the slug
         * renders exchange rows, so SHOPPER_A seeing none there is the customer predicate and
         * not an empty page.
         */
        $this->assertStringContainsString(
            'WalkForeignReplacement',
            $this->returnsList(self::SHOPPER_OTHER_STORE, 'store-b-shopexch'),
            'premise: store B\'s own shopper cannot see their own exchange on store B\'s slug, '
                . 'so that page renders no exchange rows for anybody and the exclusions below '
                . 'prove nothing'
        );

        $this->assertStringNotContainsString(
            'WalkForeignReplacement',
            $walked,
            'the slug must not reveal another store\'s exchange'
        );
        $this->assertStringNotContainsString(
            'WalkMineReplacement',
            $walked,
            'and it must not carry this shopper\'s own exchange into another store\'s screen either'
        );
    }

    /**
     * A RETURN WITH NO EXCHANGE SHOWS NO EXCHANGE FIGURES -- and still shows the return.
     *
     * The positive control is the refund's own marker, so a case that renders the row but no
     * exchange is distinguished from one that renders nothing.
     */
    #[Test]
    public function test_a_return_with_no_exchange_shows_no_exchange_figures(): void
    {
        $returned = $this->makeProduct(self::STORE_A, 'NeverSwapped', 200);
        $this->makeProduct(self::STORE_A, 'UnusedReplacement', 130);
        $order = $this->deliveredReturnedOrder($returned, self::SHOPPER_A, self::STORE_A);
        $this->seedRefund($order, self::STORE_A, (int) $returned->id);

        $html = $this->returnsList(self::SHOPPER_A, 'store-a-shopexch');

        $this->assertStringContainsString(
            (string) $order->product_order_id,
            $html,
            'premise: the return itself must still be listed'
        );

        /*
         * THE POSITIVE CONTROL HAS TO DEPEND ON THE FEATURE, AND THE FIRST ONE HERE DID NOT.
         *
         * `product_order_id` renders whether or not this screen knows anything about exchanges, so
         * with it as the only premise this case passed against a tree where the whole exchange
         * column was absent -- measured on the revert run, 6 of 7 red and this one green. The
         * placeholder cell is the assertion that distinguishes "this return has no exchange" from
         * "this screen cannot show one", which are the same HTML to a reader looking for an
         * absence and opposite facts.
         */
        $this->assertStringContainsString(
            'shopper-exchange-none',
            $html,
            'premise: the exchange column must be present and EMPTY for this return. Without this '
                . 'the case below passes against a screen that has no exchange column at all'
        );

        $this->assertStringNotContainsString(
            'UnusedReplacement',
            $html,
            'no exchange was recorded, so no replacement item may be shown'
        );
        $this->assertStringNotContainsString(
            'The difference is owed back to you.',
            $html,
            'and no money difference may be stated for a return that was refunded, not exchanged'
        );
    }

    // =============================================================================================
    //  FIXTURES
    // =============================================================================================

    /**
     * The real route, driven as production drives it: the `customers` guard holds the shopper and
     * the DEFAULT guard stays `web` with nobody in it.
     *
     * `actingAs($customer, 'customers')` alone also makes `customers` the DEFAULT guard, which
     * makes `auth()->user()` the customer and `getCurrentStore()` answer for a customer id as if it
     * were a merchant's. In production a shopper has no `web` user. That difference is exactly what
     * this handler's store resolution depends on, so hiding it would hide the thing being tested.
     */
    private function returnsList(int $customerId, string $slug): string
    {
        $shopper = Customer::withoutGlobalScopes()->findOrFail($customerId);

        $this->actingAs($shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        $response = $this->get('/' . $slug . '/order-return-list');

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'the shopper returns list must render. Landed: ' . $response->getStatusCode()
                . ' ' . ($response->headers->get('Location') ?? '')
        );

        $html = (string) $response->json('html');

        $this->assertNotSame(
            '',
            $html,
            'premise: the handler must have rendered the section view into its JSON envelope'
        );

        return $html;
    }

    private function makeProduct(int $storeId, string $name, float $price): Product
    {
        $product = new Product();
        $product->forceFill([
            'name' => $name, 'track_stock' => 1, 'stock_order_status' => 'not_allow',
            'price' => $price, 'product_stock' => 50, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => self::OPERATOR,
        ]);
        $product->save();

        return $product;
    }

    /**
     * A DELIVERED order of this shopper whose single line is flagged returned -- the only shape an
     * exchange can be recorded against. `return => 1` is what `Order::product_return()` stamps and
     * what `OrderExchange::returnedLine()` reads. The line carries a `name` because every real
     * order line does and this screen renders `$matching_product['name']`.
     */
    private function deliveredReturnedOrder(Product $product, int $customerId, int $storeId): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . strtoupper(uniqid('', false)), 'order_date' => now(),
            'customer_id' => $customerId, 'is_guest' => 0,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 200, 'name' => $product->name, 'return' => 1,
            ]]),
            'product_id' => (string) $product->id,
            'final_price' => 200, 'product_price' => 200, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 1, 'store_id' => $storeId,
            'delivery_date' => now(),
        ]);
        $order->save();

        return $order;
    }

    private function seedRefund(Order $order, int $storeId, int $productId): void
    {
        DB::table('order_refunds')->insert([
            'order_id' => $order->id, 'store_id' => $storeId,
            'refund_status' => 'Processing', 'refund_reason' => 'Other',
            'custom_refund_reason' => 'did not fit',
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'return_price' => 200, 'quantity' => 1],
            ]),
            'product_refund_price' => 200,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Through the ENGINE, so no case here can pass against a row the service would not write.
     *
     * The merchant records the exchange and then stops being signed in, which is the real sequence:
     * the shopper's own browse must not depend on a merchant session existing.
     */
    private function recordExchange(Order $order, Product $returned, Product $replacement, string $price): void
    {
        $operator = User::withoutGlobalScopes()->find(self::OPERATOR);

        Auth::login($operator);

        [$state, , $reason] = OrderExchange::record($order, [
            'product_id' => $returned->id,
            'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => $price,
            'units' => 1,
        ], $operator);

        Auth::logout();

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'premise: the exchange must have been recorded, or every assertion is vacuous. Reason: '
                . $reason
        );
    }
}
