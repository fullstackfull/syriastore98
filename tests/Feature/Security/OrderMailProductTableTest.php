<?php

namespace Tests\Feature\Security;

use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Utility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-005` — THE ORDER MAIL'S PRODUCT TABLE: ONE UNSCOPED READ AND THREE LIVE DEFECTS.
 * =================================================================================================
 *
 * `Utility::replaceVariables()` builds `{cart_table}` — the product list in the `Order Created`
 * mail and its siblings — by looping `orders.product_json` and reading each row's product back out
 * of the database. UNLIKE the favourites block beside it, THIS BLOCK IS LIVE: it runs whenever
 * `$order->product_json` is set, which is every order mail.
 *
 * WHAT WAS MEASURED, in the order it matters:
 *
 * 1. **The quantity column was empty in every order mail.** The loop read `$item->qty`; all three
 *    writers of `product_json` store `quantity`. On PHP 8.3 that is a warning evaluating to `''`,
 *    so the mail rendered a Quantity heading above blank cells — a defect no status assertion and
 *    no "does the mail send" test can see, and the kind this project's own notes call worse than a
 *    crash because nothing reports it.
 *
 * 2. **The price fallback was dead by operator precedence.** `'<td>' . $item->final_price ??
 *    $item->price . '</td>'` parses as `('<td>' . $item->final_price) ?? (…)`, and a string is
 *    never null, so `?? $item->price` could not run. A row carrying only `price` printed nothing.
 *
 * 3. **The product read carried no store predicate** — the item the lane was asked to take.
 *    `Product` registers `StoreScope` and is absent from `config/tenancy.php`'s `scoped_models`, so
 *    the scope adds no predicate for ANY principal: another store's product id resolved to that
 *    store's product and its NAME went into this store's customer's email, and a deleted product
 *    resolved to null and was dereferenced.
 *
 * 4. A stray `</td>` before every `</tr>`.
 *
 * THE FIX IS NOT ONLY A PREDICATE, AND THAT IS THE POINT: `product_json` already carries `name`,
 * `quantity`, `price`, `final_price` and `image` for every row, because it IS the historical record
 * of what was bought. So the line is built from the record and the product row is consulted only
 * for the picture — which means a receipt stops depending on a mutable catalogue to say what a
 * customer purchased.
 *
 * THE TRAPS THIS SUITE IS BUILT AROUND:
 *
 * - **A blank cell contains none of the strings a "does not contain" assertion looks for.** Every
 *   case here asserts the cell CONTENT, and the structural one counts rows.
 * - **Neither store is id 1 and neither owner is user 1.**
 * - **The two stores' products carry the same name stem**, so a name assertion cannot pass by
 *   reading the right store's row for the wrong reason.
 * - `replaceVariables()` resolves its order through `Crypt::decrypt()`, so the fixture encrypts a
 *   real id rather than passing one — a plain id throws there and the whole method would be
 *   measuring an exception path.
 */
class OrderMailProductTableTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private Product $ownProduct;

    private Product $foreignProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTenant('om-burn-one');
        $this->makeTenant('om-burn-two');

        $this->storeA = $this->makeTenant('om-store-a');
        $this->storeB = $this->makeTenant('om-store-b');

        $this->ownProduct = $this->product($this->storeA, 'Brass lamp');
        $this->foreignProduct = $this->product($this->storeB, 'Brass lamp');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    private function makeTenant(string $slug): Store
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return $store;
    }

    private function product(Store $store, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name . ' of ' . $store->slug,
            'slug' => Str::slug($name) . '-' . $store->id,
            'price' => 50.00,
            'product_stock' => 3,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function order(Store $store, array $lines): Order
    {
        return Order::forceCreate([
            'product_order_id' => 'OM-' . uniqid(),
            'order_date' => now()->toDateString(),
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => json_encode($lines),
            'product_id' => implode(',', array_column($lines, 'product_id')),
            'product_price' => 50.0,
            'final_price' => 50.0,
            'payment_status' => 'Paid',
            'delivered_status' => 0,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** The `{cart_table}` as the mailer renders it. */
    private function table(Store $store, Order $order): string
    {
        return Utility::replaceVariables(
            '{cart_table}',
            ['app_name' => $store->name],
            $store,
            Crypt::encrypt($order->id)
        );
    }

    /** The cells of one row, trimmed — the oracle a "does not contain" assertion cannot be. */
    private function cells(string $table): array
    {
        $rows = [];

        if (preg_match_all('#<tr>(.*?)</tr>#s', $table, $matches)) {
            foreach ($matches[1] as $row) {
                if (str_contains($row, '<th')) {
                    continue;
                }

                preg_match_all('#<td>(.*?)</td>#s', $row, $cellMatches);
                $rows[] = array_map('trim', $cellMatches[1]);
            }
        }

        return $rows;
    }

    // ---------------------------------------------------------------------------------------------
    // cases
    // ---------------------------------------------------------------------------------------------

    /**
     * THE QUANTITY A CUSTOMER BOUGHT IS IN THE MAIL.
     *
     * The headline defect, and it is asserted on the CELL rather than on the document: `'2'`
     * appears in a price, a date and an id, so `assertStringContainsString('2', $html)` would have
     * passed against the blank column this case exists to close.
     */
    #[Test]
    public function test_the_quantity_column_carries_the_quantity(): void
    {
        $order = $this->order($this->storeA, [[
            'product_id' => $this->ownProduct->id,
            'name' => 'Brass lamp of om-store-a',
            'quantity' => 3,
            'price' => 50.0,
            'final_price' => 150.0,
        ]]);

        $rows = $this->cells($this->table($this->storeA, $order));

        $this->assertCount(1, $rows, 'the table does not hold exactly one product row');
        $this->assertSame('Brass lamp of om-store-a', $rows[0][1]);
        $this->assertSame('3', $rows[0][2], 'the quantity cell is empty — the loop reads a key no '
            . 'writer of product_json stores');
        $this->assertSame('150', $rows[0][3]);
    }

    /**
     * AND A ROW WITH NO `final_price` FALLS BACK TO `price`.
     *
     * The precedence defect. `('<td>' . $item->final_price) ?? …` can never take its right-hand
     * side, so this cell was empty for any row that carried only a unit price — which is what
     * `OrderStatusUnknownValueTest`'s own fixture shape looks like.
     */
    #[Test]
    public function test_a_row_with_only_a_unit_price_still_prices_the_line(): void
    {
        $order = $this->order($this->storeA, [[
            'product_id' => $this->ownProduct->id,
            'name' => 'Brass lamp of om-store-a',
            'qty' => 2,
            'price' => 33.0,
        ]]);

        $rows = $this->cells($this->table($this->storeA, $order));

        $this->assertCount(1, $rows);
        $this->assertSame('2', $rows[0][2], 'the older `qty` spelling is no longer read, so a row '
            . 'written by a path that uses it lost its quantity');
        $this->assertSame('33', $rows[0][3], 'the price fallback is dead — a row carrying only '
            . '`price` printed an empty cell');
    }

    /**
     * ANOTHER STORE'S PRODUCT ID DOES NOT PUT ANOTHER STORE'S PRODUCT NAME IN THIS MAIL.
     *
     * The assigned item. The payload's own `name` is deliberately absent from this line, so the
     * ONLY way a name can appear is the product read — which is what makes this case about the
     * predicate rather than about the record.
     */
    #[Test]
    public function test_another_stores_product_id_names_nothing_in_this_stores_mail(): void
    {
        $order = $this->order($this->storeA, [[
            'product_id' => $this->foreignProduct->id,
            'quantity' => 1,
            'final_price' => 50.0,
        ]]);

        $table = $this->table($this->storeA, $order);

        $this->assertStringNotContainsString('om-store-b', $table,
            'another store\'s product name reached this store\'s customer');
        $this->assertSame([], $this->cells($table),
            'a line that cannot be named in this store still rendered a row');

        // AND THE OTHER DIRECTION: store B's own mail names it, so the case above is not passing
        // because the product read was broken altogether.
        $ownOrder = $this->order($this->storeB, [[
            'product_id' => $this->foreignProduct->id,
            'quantity' => 1,
            'final_price' => 50.0,
        ]]);

        $this->assertSame(
            'Brass lamp of om-store-b',
            $this->cells($this->table($this->storeB, $ownOrder))[0][1] ?? null
        );
    }

    /**
     * A DELETED PRODUCT IS STILL A LINE ON THE RECEIPT.
     *
     * The deliberate non-decision: a receipt that silently loses a row is worse than one naming a
     * product the merchant has removed, so the payload's `name` carries the line and the product is
     * only consulted for the picture. Before this change the same row dereferenced null and
     * rendered blank cells with a PHP warning.
     */
    #[Test]
    public function test_a_deleted_product_is_still_named_from_the_orders_own_record(): void
    {
        $order = $this->order($this->storeA, [[
            'product_id' => $this->ownProduct->id,
            'name' => 'Brass lamp of om-store-a',
            'quantity' => 1,
            'final_price' => 50.0,
            'image' => 'https://cdn.example.test/lamp.png',
        ]]);

        Product::where('id', $this->ownProduct->id)->delete();

        $rows = $this->cells($this->table($this->storeA, $order));

        $this->assertCount(1, $rows, 'the line vanished from the receipt when the merchant deleted '
            . 'the product');
        $this->assertSame('Brass lamp of om-store-a', $rows[0][1]);
        $this->assertSame('1', $rows[0][2]);
        $this->assertStringContainsString('https://cdn.example.test/lamp.png', $rows[0][0],
            'the record\'s own image was not used when the product row was gone');
    }

    /** AND THE MARKUP IS WELL FORMED — the stray `</td>` is gone. */
    #[Test]
    public function test_each_row_has_exactly_four_cells(): void
    {
        $order = $this->order($this->storeA, [
            [
                'product_id' => $this->ownProduct->id,
                'name' => 'Brass lamp of om-store-a',
                'quantity' => 1,
                'final_price' => 50.0,
            ],
            [
                'product_id' => $this->ownProduct->id,
                'name' => 'Brass lamp of om-store-a',
                'quantity' => 4,
                'final_price' => 200.0,
            ],
        ]);

        $table = $this->table($this->storeA, $order);
        $rows = $this->cells($table);

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $this->assertCount(4, $row, 'a row does not have four cells, so the table is malformed');
        }

        $this->assertSame(
            substr_count($table, '<td>'),
            substr_count($table, '</td>'),
            'the row markup emits an unbalanced number of cell tags'
        );
    }
}
