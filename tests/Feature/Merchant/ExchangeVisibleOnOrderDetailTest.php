<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `RET-003` / `RET-004` / `RET-007` — AN EXCHANGE IS VISIBLE ON THE ORDER IT WAS MADE AGAINST.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS A REQUIREMENT AND NOT A NICETY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RET-007` is *"keep the original order and sales record without erasing it"*, and
 * `App\Services\OrderExchange` honours it in the strongest available way: **no statement in it
 * writes `orders`** — not even `updated_at` — because owner ruling `J41` says *"do not reopen the
 * delivered order"* and because a second `orders` row would be a second sale in every revenue
 * reader (`GrossMerchandiseValue`, `Customer::total_spend()`, `OrderExport`, `ReportController`
 * and the rest).
 *
 * **THAT CORRECTNESS HAS A COST, AND THIS FILE IS THE COST BEING PAID.** Because nothing on the
 * order moves, a merchant looking at the order detail screen saw **no sign whatsoever** that goods
 * had been swapped: same status, same total, same lines. The record existed in `order_exchanges`
 * and the only surface that read it was the refund-details screen of that one order. So the
 * requirement to preserve the sales record was met, and the record a human reads did not mention
 * the event — which is the half of `RET-007` that is about a person being able to see what
 * happened, not about a column surviving.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IS ASSERTED, AND WHAT IS DELIBERATELY ASSERTED AS *UNCHANGED*
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The figures, the direction and the settlement state are read from the stored row, so the screen
 * cannot disagree with the record. And the whole raw `orders` row is compared before and after the
 * page is rendered: a read surface that quietly wrote the order would defeat `J41`'s second clause
 * while looking like a display change, and a column nobody thought of is covered too.
 *
 * Both locales, because the admin is bilingual and every label goes through `__()`.
 */
class ExchangeVisibleOnOrderDetailTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 21;
    private const STORE_B = 22;
    private const OPERATOR = 19;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        /* `XSS::handle()`'s updater gate would otherwise send this `super admin` to
           `LaravelUpdater::welcome` under `RefreshDatabase`, and every case would photograph a
           302 to /update instead of reaching the handler. */
        $this->satisfyUpdaterGate();

        DB::table('users')->insert([
            'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op-exchview@example.test',
            'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
            'current_store' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([self::STORE_A => 'store-a-exchview', self::STORE_B => 'store-b-exchview'] as $id => $slug) {
            DB::table('stores')->insert([
                'id' => $id, 'name' => 'Store ' . $id, 'email' => $slug . '@example.test',
                'theme_id' => '1', 'slug' => $slug,
                'created_by' => self::OPERATOR, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('customers')->insert([
            'id' => 1, 'first_name' => 'Swap', 'last_name' => 'Buyer',
            'email' => 'swap-buyer@example.test', 'store_id' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Auth::login(User::withoutGlobalScopes()->find(self::OPERATOR));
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

    #[DataProvider('directions')]
    public function test_a_recorded_exchange_and_its_figures_appear_on_the_order(string $locale): void
    {
        app()->setLocale($locale);

        $returned = $this->makeProduct(['name' => 'OriginalGoods', 'price' => 200]);
        $replacement = $this->makeProduct(['name' => 'ReplacementGoods', 'price' => 130]);
        $order = $this->deliveredOrderWithReturnedLine($returned);

        $this->recordExchange($order, $returned, $replacement, '130.00');

        $html = $this->screen($order);

        $this->assertStringContainsString(
            'order-exchange-record',
            $html,
            "[{$locale}] the order detail screen must show that an exchange was recorded against "
                . 'this order. Nothing on the `orders` row moves (J41), so without this a merchant '
                . 'sees no sign the goods were swapped.'
        );

        /* The REPLACEMENT is named: "an exchange happened" without saying what went out is not a
           record a merchant can act on. */
        $this->assertStringContainsString(
            'ReplacementGoods',
            $html,
            "[{$locale}] the replacement item must be named"
        );

        /* The three figures, from the stored row, so the screen cannot disagree with the record. */
        foreach (['200.00', '130.00', '70.00'] as $figure) {
            $this->assertStringContainsString(
                $figure,
                $html,
                "[{$locale}] the exchange's figure {$figure} must be shown: the difference and its "
                    . 'direction are the whole commercial content of an exchange'
            );
        }
    }

    #[Test]
    public function test_the_screen_reads_the_exchange_and_writes_nothing_to_the_order(): void
    {
        $returned = $this->makeProduct(['name' => 'OriginalGoods', 'price' => 200]);
        $replacement = $this->makeProduct(['name' => 'ReplacementGoods', 'price' => 130]);
        $order = $this->deliveredOrderWithReturnedLine($returned);

        $this->recordExchange($order, $returned, $replacement, '130.00');

        /*
         * THE WHOLE RAW ROW, BEFORE AND AFTER. `J41`'s second clause is *"do not reopen the
         * delivered order"*, and a display surface that wrote the order would defeat it while
         * looking like a display change. Comparing every column covers one nobody thought about —
         * `updated_at` included, which an Eloquent touch would move.
         */
        $before = (array) DB::table('orders')->where('id', $order->id)->first();

        $html = $this->screen($order);

        /*
         * THE PREMISE, so this case measures the FEATURE and not merely a page that happens not to
         * write. Without it the comparison passes trivially against a screen that never read the
         * exchange at all — it did before this slice — and "no column moved" would then be a fact
         * about a missing surface rather than about a read-only one.
         */
        $this->assertStringContainsString(
            'order-exchange-record',
            $html,
            'premise: the page must actually have rendered the exchange, or "it wrote nothing" is '
                . 'a statement about a surface that is not there'
        );

        $after = (array) DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(
            $before,
            $after,
            'rendering the exchange must not write a single column of the order: J41 forbids '
                . 'reopening the delivered order, and `orders.final_price` is read as revenue by '
                . 'nine reporting surfaces'
        );
    }

    #[Test]
    public function test_an_order_with_no_exchange_shows_no_exchange_record(): void
    {
        $returned = $this->makeProduct(['name' => 'OriginalGoods', 'price' => 200]);
        $order = $this->deliveredOrderWithReturnedLine($returned);

        $html = $this->screen($order);

        $this->assertStringNotContainsString(
            'order-exchange-record',
            $html,
            'an order nothing was exchanged on must not claim one'
        );

        /*
         * THE POSITIVE CONTROL. Without it this case passes against a screen that has no exchange
         * surface at all — which it did before this slice, and which is the reviewer rubric's
         * eighth shape. Recording one on the same fixture must make the record appear.
         */
        $replacement = $this->makeProduct(['name' => 'ReplacementGoods', 'price' => 130]);
        $this->recordExchange($order, $returned, $replacement, '130.00');

        $this->assertStringContainsString(
            'order-exchange-record',
            $this->screen($order),
            'premise: recording an exchange on this very fixture must make it appear, or the '
                . 'absence above proves nothing'
        );
    }

    #[Test]
    public function test_another_stores_exchange_is_not_shown_on_this_stores_order(): void
    {
        /*
         * `Order` CARRIES NO TENANT SCOPE and is absent from `config/tenancy.php`'s
         * `scoped_models`, so nothing filters an order read by accident. The store this screen
         * reads exchanges for therefore has to come from the ORDER row the handler resolved, and
         * `OrderExchange::forOrder()` applies its own `store_id` predicate. Two orders carrying
         * the SAME id space, one per store, is the shape that catches a missing predicate.
         */
        $returned = $this->makeProduct(['name' => 'OriginalGoods', 'price' => 200]);
        $replacement = $this->makeProduct(['name' => 'ReplacementGoods', 'price' => 130]);

        $mine = $this->deliveredOrderWithReturnedLine($returned);

        $foreignProduct = $this->makeProduct(['name' => 'ForeignGoods', 'price' => 200, 'store_id' => self::STORE_B]);
        $foreignReplacement = $this->makeProduct(['name' => 'ForeignReplacement', 'price' => 130, 'store_id' => self::STORE_B]);
        $theirs = $this->deliveredOrderWithReturnedLine($foreignProduct, ['store_id' => self::STORE_B]);

        $this->recordExchange($theirs, $foreignProduct, $foreignReplacement, '130.00');

        $html = $this->screen($mine);

        $this->assertStringNotContainsString(
            'ForeignReplacement',
            $html,
            'another store\'s exchange must not appear on this store\'s order'
        );
        $this->assertStringNotContainsString(
            'order-exchange-record',
            $html,
            'and this order records no exchange of its own, so none must be shown'
        );

        /*
         * THE POSITIVE CONTROL, AND IT SEPARATES THE TWO EXPLANATIONS FOR THE ABSENCES ABOVE:
         * "the predicate excluded the other store's row" and "this screen has no exchange surface
         * at all" both satisfy them, and the second was true before this slice. Recording an
         * exchange on MY order must now show MY replacement and still not the foreign one — so the
         * exclusion is attributable to the store predicate rather than to a missing feature.
         */
        $myReplacement = $this->makeProduct(['name' => 'MineReplacement', 'price' => 130]);
        $this->recordExchange($mine, $returned, $myReplacement, '130.00');

        $after = $this->screen($mine);

        $this->assertStringContainsString(
            'MineReplacement',
            $after,
            'premise: my own order\'s exchange must appear, or the two absences above prove nothing'
        );
        $this->assertStringNotContainsString(
            'ForeignReplacement',
            $after,
            'and the other store\'s exchange must still be absent once the surface is live'
        );
        $this->assertSame($replacement->store_id, $returned->store_id, 'premise: fixture stores');
        $this->assertSame(self::STORE_B, (int) $foreignReplacement->store_id, 'premise: the foreign row is store B\'s');
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────

    private function screen(Order $order): string
    {
        $response = $this->get('/order-view/' . Crypt::encrypt($order->id));

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'the order detail screen must render. Landed: ' . $response->getStatusCode()
                . ' ' . ($response->headers->get('Location') ?? '')
        );

        return (string) $response->getContent();
    }

    /** @param array<string, mixed> $attributes */
    private function makeProduct(array $attributes = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'name' => 'Goods', 'track_stock' => 1, 'stock_order_status' => 'not_allow',
            'price' => 200, 'product_stock' => 50, 'variant_product' => 0,
            'store_id' => self::STORE_A, 'created_by' => self::OPERATOR,
        ], $attributes));
        $product->save();

        return $product;
    }

    /**
     * A DELIVERED order whose single line is flagged returned — the only shape an exchange can be
     * recorded against. `return => 1` is what `Order::product_return()` stamps and what
     * `OrderExchange::returnedLine()` reads; `qty` and the money are left alone, as that door
     * leaves them.
     *
     * @param array<string, mixed> $attributes
     */
    private function deliveredOrderWithReturnedLine(Product $product, array $attributes = []): Order
    {
        $storeId = (int) ($attributes['store_id'] ?? self::STORE_A);

        $order = new Order();
        $order->forceFill(array_merge([
            'product_order_id' => 'ORD-' . uniqid('', false), 'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 200, 'name' => $product->name, 'return' => 1,
            ]]),
            'product_id' => (string) $product->id,
            'final_price' => 200, 'product_price' => 200, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 1, 'store_id' => $storeId,
        ], $attributes));
        $order->save();

        return $order;
    }

    /** Through the ENGINE, so no case here can pass against a row the service would not write. */
    private function recordExchange(Order $order, Product $returned, Product $replacement, string $price): void
    {
        [$state, , $reason] = OrderExchange::record($order, [
            'product_id' => $returned->id,
            'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => $price,
            'units' => 1,
        ], User::withoutGlobalScopes()->find(self::OPERATOR));

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'premise: the exchange must have been recorded, or every assertion is vacuous. Reason: '
                . $reason
        );
    }
}
