<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `Order::order_detail()` MUST REPORT THE MONEY THE ORDER RECORDS, TO THE CENT.
 * =================================================================================================
 *
 * WHAT THIS IS ABOUT, said first. `SetNumber()`'s STRING branch is
 * `preg_match('/\d+/', $number, $m); $number = (float) $m[0];` -- it takes the FIRST RUN OF DIGITS
 * and throws the rest away. Measured directly against the shipped helper:
 *
 *     SetNumber(57.5)        -> "57.50"     a float is fine
 *     SetNumber('57.50')     -> "57.00"     the cents are gone
 *     SetNumber('0.99')      -> "0.00"      anything under one unit becomes nothing
 *     SetNumber('-5.00')     -> "5.00"      THE SIGN FLIPS: a credit becomes a charge
 *     SetNumber('1,234.56')  -> "1.00"      a grouped figure collapses to its first digit
 *
 * AND `orders.product_json` IS FULL OF STRINGS. Both cart readers write each line's `final_price`
 * and `total_orignal_price` with `SetNumber()`/`number_format()`, so they are 2-decimal STRINGS by
 * the time `json_encode()` stores them -- `Cart::cart_list_cookie()` and
 * `Api\ApiController::cart_list()`, the only two writers. `Order::order_detail()` then reads that
 * JSON back and passes those same strings through `SetNumber()` a SECOND time.
 *
 * So the read path loses the cents of every line whose price is not a whole number of currency
 * units, on the surface the Flutter admin app and the shopper's own order screen both read. It is
 * not a rounding difference: 0.99 is reported as 0.00.
 *
 * FOUND WHILE BUILDING `PRICE-003` (the personalisation surcharge, 2026-12-16), which is why the
 * surcharge arithmetic in both cart readers uses `number_format($x, 2, '.', '')` and NOT
 * `SetNumber()` -- a surcharge of 7.50 on a line of 50.00 would have been re-formatted to 57.00 and
 * the shopper's receipt would have disagreed with their bill by half a unit.
 *
 * ---------------------------------------------------------------------------------------------
 * WHAT IS FIXED HERE AND WHAT IS DELIBERATELY NOT
 *
 * `SetNumber()` ITSELF IS NOT TOUCHED. It has 210 call sites in `app/` and 45 more inside vendored
 * `packages/workdo/`, and its string branch is presumably there to cope with some caller that hands
 * it a currency-prefixed value; changing the helper would change every one of those at once, which
 * is a material change to money formatting across the whole product and belongs to an owner-level
 * review rather than to a slice. What is fixed is the READ PATH measured here: `order_detail()`
 * casts to float before formatting, so the value it reports is the value the order records.
 *
 * THE OTHER MEASURED SITES ARE RECORDED AND NOT SWEPT, for the same reason a census is inverted
 * rather than extended: `Api\ApiController`'s three re-formats of `$cart_array['original_price']`,
 * `['final_price']` and `['total_tax_price']` are the same shape on the same kind of input, and a
 * sweep of them needs its own driven evidence per surface rather than a shared assumption.
 */
class OrderDetailMoneyPrecisionTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The exact behaviour this file exists for, asserted on the helper itself. */
    #[Test]
    public function test_premise_the_helper_really_does_truncate_a_string(): void
    {
        $this->assertSame('57.50', SetNumber(57.5), 'premise: a float is already mis-formatted, so '
            . 'the string branch is not what this file is about.');
        $this->assertSame('57.00', SetNumber('57.50'),
            'premise: the string branch no longer truncates, so this whole file is stale -- check '
            . 'whether `SetNumber()` was repaired and delete the workaround in `order_detail()`.');
        $this->assertSame('0.00', SetNumber('0.99'));
        $this->assertSame('5.00', SetNumber('-5.00'),
            'premise: the sign no longer flips. See above.');
    }

    /**
     * THE READ PATH REPORTS THE CENTS THE ORDER RECORDS.
     *
     * The line is written exactly as the cart readers write it -- a 2-decimal STRING -- because
     * that is the input the defect needs and a float would pass either way.
     */
    #[Test]
    public function test_a_line_priced_in_cents_is_reported_with_its_cents(): void
    {
        $order = $this->orderWithLinePrices('57.50', '61.25');

        $line = $this->firstLineOf($order);

        $this->assertSame('57.50', (string) $line['final_price'],
            'the order reports ' . json_encode($line['final_price'] ?? null) . ' for a line it '
            . 'records as 57.50. The cents are dropped by `SetNumber()`\'s string branch, on the '
            . 'payload the Flutter admin app and the shopper\'s order screen both read.');

        $this->assertSame('61.25', (string) $line['total_orignal_price'],
            'the line\'s original price lost its cents as well: '
            . json_encode($line['total_orignal_price'] ?? null));
    }

    /** A SUB-UNIT PRICE IS NOT REPORTED AS NOTHING -- the worst arm, and a separate one. */
    #[Test]
    public function test_a_sub_unit_price_is_not_reported_as_zero(): void
    {
        $order = $this->orderWithLinePrices('0.99', '0.99');

        $line = $this->firstLineOf($order);

        $this->assertSame('0.99', (string) $line['final_price'],
            'a 0.99 line is reported as ' . json_encode($line['final_price'] ?? null)
            . '. Everything below one currency unit becomes nothing.');
    }

    /**
     * A FLOAT IS UNCHANGED, which is the no-regression direction.
     *
     * Most of this payload's history is floats, and a repair that re-formatted them differently
     * would move figures on every order ever placed. 100 stays "100.00" exactly as before.
     */
    #[Test]
    public function test_a_whole_number_and_a_float_are_formatted_exactly_as_before(): void
    {
        $order = $this->orderWithLinePrices(100, 120.5);

        $line = $this->firstLineOf($order);

        $this->assertSame('100.00', (string) $line['final_price']);
        $this->assertSame('120.50', (string) $line['total_orignal_price']);
    }

    /** The POS arm is the same block twice over, so it is asserted too. */
    #[Test]
    public function test_the_pos_arm_reports_the_same_cents(): void
    {
        $order = $this->orderWithLinePrices('57.50', '61.25', 'POS');

        $line = $this->firstLineOf($order);

        $this->assertSame('57.50', (string) $line['final_price'],
            'the POS arm of the same method still truncates: '
            . json_encode($line['final_price'] ?? null));
    }

    // ---------------------------------------------------------------------------------------

    private function orderWithLinePrices($final, $original, string $paymentType = 'cod'): Order
    {
        [$merchant, $store] = $this->makeTenant();

        $product = Product::forceCreate([
            'name' => 'precision-' . uniqid(),
            'slug' => 'precision-' . uniqid(),
            'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        return Order::create([
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'order_date' => now(),
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => json_encode([[
                'product_id' => $product->id,
                'name' => $product->name,
                'qty' => 1,
                'quantity' => 1,
                'price' => 100,
                'variant_id' => 0,
                'final_price' => $final,
                'total_orignal_price' => $original,
            ]]),
            'product_id' => (string) $product->id,
            'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 57.5,
            'payment_type' => $paymentType, 'payment_status' => 'paid', 'delivered_status' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /** @return array<string, mixed> */
    private function firstLineOf(Order $order): array
    {
        $detail = Order::order_detail($order->id);

        $this->assertIsArray($detail, 'order_detail() answered nothing for an order that exists');

        /* `order_detail()` publishes the rebuilt lines under `product` -- read off the real
           answer rather than guessed, because a wrong key here reads exactly like a dropped list. */
        $lines = $detail['product'] ?? null;

        if (! is_array($lines)) {
            $this->fail('order_detail() returned no readable line list. Keys: '
                . json_encode(array_keys($detail)));
        }

        return (array) $lines[0];
    }
}
