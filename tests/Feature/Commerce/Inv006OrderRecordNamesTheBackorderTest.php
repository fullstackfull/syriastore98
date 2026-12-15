<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Commerce\BackorderPolicy;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-006` — THE ORDER RECORD SAYS WHICH LINES WERE SOLD BEYOND AVAILABLE STOCK.
 * =================================================================================================
 *
 *     INV-006  الطلب المسبق الاختياري والصريح.     optional and EXPLICIT pre-order
 *     INV-004  منع البيع فوق المتاح افتراضياً.      prevent selling above available by default
 *
 * «صريح» — EXPLICIT — is a property of the whole sale and not of one screen. The product page says
 * it (`ShopperIsToldWhatTheyAreBuyingTest`) and the basket and checkout summary say it again
 * (`CartTellsTheShopperAboutStockTest`). THIS FILE IS THE THIRD PLACE: the order record itself,
 * where the merchant and their packer read what was sold.
 *
 * THE WORD IS **BACKORDER**, NEVER «PRE-ORDER», AND THAT IS THE OWNER'S `J58` AND NOT A
 * PREFERENCE. `products.stock_order_status` is the BACKORDER permission; `orders.order_status = 8`
 * is this panel's "Pre Order", an ORDER TYPE with its own Kanban group and two filters. A first
 * draft of this slice shipped `__('Pre-order')` on the line badge, which is both halves of the
 * conflation `J58` removed from the admin. {@see \App\Support\Commerce\SaleAvailability::backorderLineLabel()}
 * carries the measurement.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED BEFORE THIS EXISTED, AND WHY IT IS AN OPERATIONS DEFECT RATHER THAN A LABEL.
 *
 * `Api\ApiController::place_order()` builds `orders.product_json` from `$cartlist['product_list']`
 * verbatim, so the `availability` key the cart slice added is ALREADY STORED on every line of every
 * order placed since. **Nothing read it.** The merchant's order screen and the picking and packing
 * list both printed a backordered line exactly like a line on the shelf — so a packer was sent to
 * find a unit that does not exist, found nothing, and had no way to tell a stock error from a sale
 * the merchant deliberately accepted beyond stock. The data was there and the record was silent.
 *
 * THE FIRST CASE BELOW IS THAT PREMISE, DRIVEN END TO END over the real `place-order` route rather
 * than asserted from source: if `product_json` ever stops carrying the key, the two screen cases
 * would go on passing against a fixture while the product showed nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * BACKWARD COMPATIBILITY IS A CASE, NOT A HOPE. Every order placed BEFORE the cart slice has no
 * `availability` key at all, and `orders.product_json` is historical data that must not be
 * rewritten. A legacy line must therefore render exactly as it did — no marker, and no claim that
 * it was in stock either, because the record does not say.
 */
class Inv006OrderRecordNamesTheBackorderTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const MARKER = 'data-ss-line-backorder';

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $this->store] = $this->makeTenant();

        foreach (['Show Order', 'Manage Order'] as $permission) {
            $this->grantPermission(User::find($this->merchant->id), $permission);
        }

        $this->merchant = User::find($this->merchant->id);
    }

    // =============================================================================================
    // (1) THE PREMISE — the order record really carries the state, placed over the real route
    // =============================================================================================

    /**
     * A REAL CHECKOUT OF A PRE-ORDER LINE AND AN ON-THE-SHELF LINE, and `product_json` says which
     * was which.
     *
     * Driven over `POST /api/{slug}/place-order` because that is the storefront's own order writer
     * and the only thing that proves the cart's label survives into the record. A fixture built by
     * hand would prove that the screen can render a key, not that any order ever has one.
     */
    public function test_a_placed_order_records_the_availability_of_every_line(): void
    {
        $this->countStock();

        $shelf = $this->product('Lamp on the shelf', 5, BackorderPolicy::NOT_ALLOW);
        $backordered = $this->product('Lamp to order', 0, BackorderPolicy::NOTIFY_CUSTOMER);

        $order = $this->placeOrderFor([$shelf, $backordered]);

        $lines = collect(json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'),
            true
        ))->keyBy('product_id');

        $this->assertCount(2, $lines, 'the premise: both lines were ordered.');
        $this->assertSame(
            SaleAvailability::IN_STOCK,
            $lines[$shelf->id]['availability'] ?? null,
            'INV-006: the order record does not say the shelf line was in stock.'
        );
        $this->assertSame(
            SaleAvailability::BACKORDER,
            $lines[$backordered->id]['availability'] ?? null,
            'INV-006: the order record does not say this line was sold beyond available stock, so '
            . 'nothing downstream — the order screen, the packing list, a report — can say it '
            . 'either.'
        );
    }

    // =============================================================================================
    // (2) THE MERCHANT'S ORDER SCREEN
    // =============================================================================================

    /** The backordered line is marked on the order detail screen, and the shelf line is not. */
    public function test_the_order_screen_marks_the_backorder_line_and_only_that_line(): void
    {
        $order = $this->orderWithLines([
            ['product_id' => 11, 'name' => 'Lamp on the shelf', 'availability' => SaleAvailability::IN_STOCK],
            ['product_id' => 22, 'name' => 'Lamp to order', 'availability' => SaleAvailability::BACKORDER],
        ]);

        $html = $this->orderScreen($order);
        $rows = $this->rowsOf($html);

        $this->assertStringContainsString(self::MARKER, $rows['Lamp to order'],
            'INV-006: the order screen does not say this line was a backorder, so a merchant '
            . 'reading the order cannot tell it apart from one that is on the shelf.');
        $this->assertStringNotContainsString(self::MARKER, $rows['Lamp on the shelf'],
            'a line that WAS in stock is marked as a backorder, which is worse than silence.');
        $this->assertStringContainsString(__('Backorder'), $html);
    }

    /** The packer reads the picking list, and that is where the marker matters operationally. */
    public function test_the_picking_and_packing_list_marks_the_backorder_line(): void
    {
        $order = $this->orderWithLines([
            ['product_id' => 11, 'name' => 'Lamp on the shelf', 'availability' => SaleAvailability::IN_STOCK],
            ['product_id' => 22, 'name' => 'Lamp to order', 'availability' => SaleAvailability::BACKORDER],
        ]);

        $html = $this->orderScreen($order);
        $slip = strstr($html, 'id="ss-packing-slip"');

        $this->assertNotFalse($slip, 'the premise: the picking and packing list must be on the page.');
        $slip = (string) strstr($slip, '</table>', true);

        $this->assertStringContainsString(self::MARKER, $slip,
            'INV-006: the picking list does not mark the backordered line, so the packer walks the '
            . 'warehouse looking for a unit that is not there and cannot tell that from a stock '
            . 'error.');
        $this->assertSame(1, substr_count($slip, self::MARKER),
            'exactly one of the two lines is a backorder.');
    }

    /**
     * A LINE FROM BEFORE THE CART SLICE HAS NO `availability` KEY AND MUST RENDER AS IT DID.
     *
     * `orders.product_json` is historical data. Reading a missing key as anything other than
     * "the record does not say" would put a claim on an old order that nobody ever recorded.
     */
    public function test_a_legacy_line_with_no_recorded_availability_is_not_marked(): void
    {
        $order = $this->orderWithLines([
            ['product_id' => 11, 'name' => 'Ordered before this existed'],
        ]);

        $html = $this->orderScreen($order);

        $this->assertStringContainsString('Ordered before this existed', $html, 'the premise');
        $this->assertStringNotContainsString(self::MARKER, $html,
            'a legacy line was marked. The record does not say what its availability was, and '
            . 'inventing one is a claim about history.');
    }

    /** An unrecognised stored value is not a backorder either — only the one word marks. */
    public function test_an_unrecognised_stored_value_does_not_mark_the_line(): void
    {
        $order = $this->orderWithLines([
            ['product_id' => 11, 'name' => 'Odd line', 'availability' => 'something_else'],
            ['product_id' => 22, 'name' => 'Empty line', 'availability' => ''],
        ]);

        $this->assertStringNotContainsString(self::MARKER, $this->orderScreen($order));
    }

    /** The panel is bilingual, and the marker is a translated word rather than a colour. */
    public function test_the_marker_renders_in_both_languages(): void
    {
        $order = $this->orderWithLines([
            ['product_id' => 22, 'name' => 'Lamp to order', 'availability' => SaleAvailability::BACKORDER],
        ]);

        foreach (['en' => 'Backorder', 'ar' => 'طلب خلفي'] as $language => $expected) {
            $this->merchant->language = $language;
            $this->merchant->save();

            $html = $this->orderScreen($order);

            $this->assertSame(
                $language === 'ar',
                (bool) preg_match('~<html[^>]*dir="rtl"~', $html),
                $language . ': the document direction is wrong.'
            );
            $this->assertStringContainsString($expected, $html, $language . ': the marker wording');
        }
    }

    // =============================================================================================

    private function countStock(): void
    {
        Setting::forceCreate([
            'name' => 'stock_management', 'value' => 'on',
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
        ]);
    }

    private function product(string $name, int $stock, string $backorder): Product
    {
        return Product::withoutEvents(fn () => Product::forceCreate([
            'name' => $name, 'slug' => 'p-' . uniqid(),
            'price' => 100.00, 'sale_price' => 100.00,
            'product_stock' => $stock, 'track_stock' => 1, 'variant_product' => 0,
            'stock_order_status' => $backorder,
            'status' => 1, 'trending' => 0, 'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
        ]));
    }

    /** @param  list<Product>  $products */
    private function placeOrderFor(array $products): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Inv', 'last_name' => 'Six',
            'email' => 'inv006-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $this->store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        foreach ($products as $product) {
            Cart::forceCreate([
                'customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => 0,
                'qty' => 1, 'price' => 100.00, 'store_id' => $this->store->id,
            ]);
        }

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $shopper->createToken('t')->plainTextToken,
        ])->postJson('/api/' . $this->store->slug . '/place-order', [
            'customer_id' => $shopper->id,
            'payment_type' => 'cod',
            'billing_info' => [
                'firstname' => 'Inv', 'lastname' => 'Six', 'email' => 'inv006@example.test',
                'billing_user_telephone' => '555111222',
                'billing_address' => 'Street', 'billing_postecode' => '11111',
                'billing_country' => 101, 'billing_state' => 1,
                'billing_city' => 1, 'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => 101, 'delivery_state' => 1, 'delivery_city' => 1,
            ],
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'the premise: the checkout was refused — ' . (string) $response->json('data.message'));

        $order = Order::where('store_id', $this->store->id)->latest('id')->first();
        $this->assertNotNull($order, 'the premise: no order row was written.');

        return $order;
    }

    /**
     * An order whose `product_json` is exactly the given lines.
     *
     * `makeOrder()` and then a RAW update of the one column, with the model cache flushed: the
     * screen reads the order through `Order::order_detail()`, and `Order` is `Cachable`.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function orderWithLines(array $lines): Order
    {
        $lines = array_map(static fn (array $l) => $l + [
            'variant_id' => 0, 'variant_name' => '', 'qty' => 1, 'quantity' => 1,
            'price' => 100, 'orignal_price' => 100, 'final_price' => 100,
        ], $lines);

        $order = $this->makeOrder($this->store, [
            'product_json' => json_encode($lines),
            'product_id' => implode(',', array_column($lines, 'product_id')),
        ]);

        return $order;
    }

    private function orderScreen(Order $order): string
    {
        $response = $this->actingAs($this->merchant)
            ->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $response->getStatusCode(),
            'the order screen did not render, so no assertion about its contents means anything.');

        return (string) $response->getContent();
    }

    /**
     * The order-items table split into one chunk per line, keyed by the line's name.
     *
     * Scoped to the table rather than searched over the whole document, because the same marker
     * appears in the packing list further down the page: an assertion over the whole body would
     * answer "does this string exist anywhere", which is the census trap `CLAUDE.md` records.
     *
     * @return array<string, string>
     */
    private function rowsOf(string $html): array
    {
        $table = strstr($html, "{$this->itemsHeading()}", false);
        $this->assertNotFalse($table, 'the premise: the order items table must be on the page.');

        $table = (string) strstr((string) $table, '</table>', true);
        $chunks = array_slice(preg_split('~<tr[\s>]~', $table) ?: [], 1);
        $rows = [];

        foreach ($chunks as $chunk) {
            if (preg_match('~>([^<]*Lamp[^<]*)<~', $chunk, $m)) {
                $rows[trim($m[1])] = $chunk;
            }
        }

        $this->assertNotEmpty($rows, 'no line rows were found, so this guard measured nothing.');

        return $rows;
    }

    private function itemsHeading(): string
    {
        return 'Items from Order';
    }
}
