<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\Tax;
use App\Models\TaxMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1398` — THE MERCHANT'S OWN TILL CHARGED THE TAX BAND TWICE, AND `GAP-143` (a) DID NOT REACH
 * IT.
 * =================================================================================================
 *
 * Owner ruling `docs/development/OWNER-RULINGS-2026-12-03.md` §1 Q1, APPROVED: *"Correct the
 * duplicated and compounded tax calculation across **every affected checkout path**."* A till sale
 * is a checkout path: a shopper is standing at the counter and is charged this figure.
 *
 * Q4: *"Record and fix additional distinct findings independently."* This is its own row, its own
 * test and its own commit, because it is a different code path with a different writer and it was
 * found after `GAP-143` (a) landed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFECT, IN THE TWO LINES THAT CAUSE IT
 * -------------------------------------------------------------------------------------------------
 * `ProductController::addToCart()` prices a till line with `getProductActualPrice($product)`, which
 * is `Product::ProductPrice()` — the engine that EMBEDS the merchant's band unless the inclusive
 * pair is set. It then derives the band AGAIN from that figure and adds it:
 *
 *     $productprice = getProductActualPrice($product);      // 110.00 for a 100.00 product at 10%
 *     $amount = $method->tax_rate * $productprice / 100;    // 11.00, derived from the GROSS
 *     $subtotal = $productprice + $tax_price;               // 121.00
 *
 * and `PosController::store()` writes exactly that:
 *
 *     $pos->final_price = ($loopPrice + $tax_amount - (float) $discount) ?? $price;
 *
 * where `$loopPrice` is `Σ orignal_price x quantity` — already gross — and `$tax_amount` is
 * `Σ $value['tax']`, the second application. **MEASURED 2026-12-03** through
 * `GET addToCart/{id}/pos_{store}` twice and then `POST pos/data/store`, 2 x 100.00 at 10%:
 *
 *                              product_price   tax_price   final_price   reconciles
 *     before this fix                 220.00       22.00        242.00   yes
 *     after  this fix                 200.00       20.00        220.00   yes
 *
 * THE RECONCILING ROW WAS THE WRONG ONE, which is the same lesson `GAP-143` records: the till's
 * components added up perfectly while the shopper was overcharged 22.00.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE `GAP-143` (a) CENSUS MISSED IT
 * -------------------------------------------------------------------------------------------------
 * That census read `$order->final_price = …` right-hand sides. The till's writer is
 * `$pos->final_price`. `CLAUDE.md`: *"when a census hunts for something dangerous, enumerate the
 * safe set instead"* — a list of dangerous spellings is always short by the one nobody thought of,
 * and here the unthought-of spelling was the variable's NAME. Re-run as *every assignment to
 * anything named `final_price` anywhere in `app/`*, comment-stripped, it is 450 assignments of
 * which 6 mention a tax term: this one, `GAP-1397`, and four dead locals.
 */
class PosTillSingleTaxApplicationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private $merchant;

    private $store;

    private $product;

    private $tax;

    /** @param array<string,string> $taxOptions */
    private function seedTill(float $unit, float $rate, array $taxOptions = []): void
    {
        Mail::fake();
        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        $ref = 'pos' . random_int(100000, 999999);

        /* NEITHER STORE 1 NOR ITS OWNER'S USER ID — see SeedsTaxedCheckoutFixture for why. */
        $this->makeStore($this->makeMerchant());

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->assertGreaterThan(1, (int) $this->store->id, 'premise: the store under test is not store 1');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $this->merchant->id,
                'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        foreach ($taxOptions as $name => $value) {
            DB::table('tax_options')->insert([
                'name' => $name, 'value' => $value, 'store_id' => $this->store->id,
                'created_by' => $this->merchant->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        /* MINTED: `tax_methods` carries foreign keys on the jurisdiction columns. The till does NOT
           filter by jurisdiction at all — it walks `Tax::tax_methods()` — but a method row whose
           ids do not resolve would not insert. */
        $country = (int) DB::table('countries')->insertGetId(
            ['name' => 'POS-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $state = (int) DB::table('states')->insertGetId(
            ['name' => 'POS-ST-' . $ref, 'country_id' => $country, 'created_at' => now(), 'updated_at' => now()]);
        $city = (int) DB::table('cities')->insertGetId(
            ['name' => 'POS-CT-' . $ref, 'country_id' => $country, 'state_id' => $state,
                'created_at' => now(), 'updated_at' => now()]);

        $this->tax = Tax::forceCreate(['name' => 'POS VAT', 'store_id' => $this->store->id]);
        TaxMethod::forceCreate([
            'name' => 'POS band', 'tax_rate' => (string) $rate, 'tax_id' => $this->tax->id,
            'country_id' => $country, 'state_id' => $state, 'city_id' => $city,
            'priority' => '1', 'store_id' => $this->store->id,
        ]);
        (new Tax)->flushCache();
        (new TaxMethod)->flushCache();

        $this->product = Product::forceCreate([
            'name' => 'POS product', 'slug' => 'pos-' . $ref,
            'price' => $unit, 'sale_price' => $unit, 'product_stock' => 500, 'track_stock' => 1,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
            'tax_id' => (string) $this->tax->id,
        ]);
        (new Product)->flushCache();

        $this->grantPermission($this->merchant, 'Create Pos');

        $inclusivePair = ($taxOptions['price_type'] ?? null) === 'inclusive'
            && ($taxOptions['shop_price'] ?? null) === 'including';

        $this->assertSame(
            $inclusivePair ? round($unit, 2) : round($unit * (1 + $rate / 100), 2),
            round((float) Product::ProductPrice($this->store->slug, $this->product->id, 0), 2),
            'premise: the engine embeds the band in the till line price (or, for an inclusive '
                . 'store, does not), which is what makes a second application possible'
        );
    }

    /**
     * The till session as the merchant's own screen builds it: `addToCart` once per unit, exactly as
     * the POS front end calls it (there is no quantity argument on that route).
     *
     * @return array<string,mixed> the session line
     */
    private function ringUp(int $units): array
    {
        $key = 'pos_' . $this->store->id;
        $line = [];

        for ($i = 0; $i < $units; $i++) {
            $response = $this->actingAs($this->merchant)
                ->withSession(array_filter(['current_store' => $this->store->id, $key => $line ?: null]))
                ->get(route('pos.add.to.cart', [
                    'id' => $this->product->id,
                    'session' => $key,
                ]));

            $this->assertNotSame(404, $response->status(),
                'premise: the till add-to-cart route exists and accepted this store\'s own product. '
                . 'Body: ' . substr((string) $response->getContent(), 0, 300));
            $this->assertSame(200, $response->status(),
                'premise: addToCart answered 200. Body: '
                . substr((string) $response->getContent(), 0, 300));

            $line = (array) session($key, []);
            $this->assertNotSame([], $line, 'premise: the till session now holds a line');
        }

        return (array) reset($line);
    }

    /** Ring the sale up and read the stored row RAW — `Order` is `Cachable`. */
    private function sell(array $line, float $discount = 0.0): ?object
    {
        $key = 'pos_' . $this->store->id;

        $response = $this->actingAs($this->merchant)
            ->withSession([
                'current_store' => $this->store->id,
                $key => [$line['id'] => $line],
                'new_pos_id_' . $this->store->id => 'POS-' . uniqid(),
            ])
            ->post(route('pos.data.store'), [
                'store_id' => $this->store->id,
                'customer_id' => 0,
                'price' => '0',
                'discount' => $discount,
                'payment_type' => 'cash',
            ]);

        $this->assertNotSame(404, $response->status(), 'premise: the POS sale route exists');
        $this->assertNotSame(500, $response->status(),
            'the till sale crashed: ' . substr((string) $response->getContent(), 0, 300));

        return DB::table('orders')->where('store_id', $this->store->id)->orderByDesc('id')->first();
    }

    /**
     * PREMISE: THE TILL LINE IS PRICED BY THE ENGINE AND THE SESSION IS REACHED.
     *
     * Without this, every figure below could be read off a line that was never added — failure
     * modes 2 and 3 of the project skill at once.
     */
    public function test_premise_the_till_prices_a_line_through_the_engine(): void
    {
        $this->seedTill(100.00, 10.0, ['price_type' => 'exclusive', 'shop_price' => 'exclusive']);

        $line = $this->ringUp(1);

        $this->assertSame(110.00, round((float) $line['orignal_price'], 2),
            'premise: the till unit price is the engine\'s gross figure, band included. Read: '
            . var_export($line['orignal_price'], true));
    }

    /**
     * THE TILL LINE TOTAL APPLIES THE BAND ONCE.
     *
     * `total_orignal_price` is what the cashier's cart row shows and what `PosController::store()`
     * sums into the sale. For one 100.00 unit at 10% it is 110.00, not 121.00.
     */
    public function test_the_till_line_total_applies_the_band_once(): void
    {
        $this->seedTill(100.00, 10.0, ['price_type' => 'exclusive', 'shop_price' => 'exclusive']);

        $line = $this->ringUp(1);

        $this->assertSame(110.00, round((float) $line['total_orignal_price'], 2),
            'THE TILL ADDS THE BAND TO A PRICE THAT ALREADY CONTAINS IT. Measured 121.00 before '
            . 'this fix on a 100.00 product at 10%. Read: '
            . var_export($line['total_orignal_price'], true));

        $this->assertSame(10.00, round((float) $line['tax'], 2),
            'the tax recorded on the line must be the APPLICABLE tax contained in the charge '
            . '(10.00), not a second derivation from the gross (11.00). Read: '
            . var_export($line['tax'], true));
    }

    /**
     * AND ON A SECOND UNIT, because the quantity-increment branch of `addToCart()` is a SEPARATE
     * copy of the arithmetic — `$price = orignal_price * quantity` and then `+ $tax_price` again —
     * so fixing only the first-add branch would leave every real sale of two or more wrong.
     */
    public function test_the_band_is_applied_once_on_the_quantity_increment_branch(): void
    {
        $this->seedTill(100.00, 10.0, ['price_type' => 'exclusive', 'shop_price' => 'exclusive']);

        $line = $this->ringUp(2);

        $this->assertSame(2, (int) $line['quantity'], 'premise: two units were rung up');

        $this->assertSame(220.00, round((float) $line['total_orignal_price'], 2),
            'the increment branch adds the band a second time. Measured 242.00 before this fix. '
            . 'Read: ' . var_export($line['total_orignal_price'], true));
    }

    /**
     * THE SALE THE MERCHANT RECORDS: the charge is single-banded and the row reconciles under the
     * ruled `net_base` representation — `product_price` net, `tax_price` the applicable tax.
     */
    public function test_the_till_sale_charges_once_and_reconciles(): void
    {
        $this->seedTill(100.00, 10.0, ['price_type' => 'exclusive', 'shop_price' => 'exclusive']);

        $row = $this->sell($this->ringUp(2));

        $this->assertNotNull($row, 'premise: the till wrote an order');

        $this->assertSame(220.00, round((float) $row->final_price, 2),
            'THE TILL CHARGED THE BAND TWICE. Measured 242.00 before this fix on 2 x 100.00 at '
            . '10%. Row: ' . json_encode($row));

        $this->assertSame(20.00, round((float) $row->tax_price, 2),
            'the recorded tax must be the applicable 20.00, not 22.00. Row: ' . json_encode($row));

        $this->assertSame(200.00, round((float) $row->product_price, 2),
            'owner ruling §1 Q2: `product_price` is the NET merchandise value before separately '
            . 'recorded tax. Row: ' . json_encode($row));

        $reconciled = (new \App\Services\OrderTotalReconciler())->reconcile([
            'product_price' => $row->product_price,
            'tax_price' => $row->tax_price,
            'delivery_price' => $row->delivery_price,
            'coupon_price' => $row->coupon_price,
        ], $row->final_price);

        $this->assertTrue($reconciled['matches'],
            'the till row does not reconcile against its own components: ' . json_encode($reconciled));
    }

    /**
     * A TILL DISCOUNT IS STILL TAKEN OFF, ONCE, AND THE PAYABLE CANNOT GO NEGATIVE — `J18`.
     *
     * **THIS CASE'S DOCBLOCK AND ITS MERCHANDISE ASSERTION WERE BOTH WRONG, AND THE SECOND HID A
     * LIVE DEFECT IN A RECORDED MONEY COLUMN FOR AS LONG AS THE FIRST STOOD.**
     *
     * It said *"`PosController::store()` already clamps the discount to the subtotal"*. It does not.
     * The clamp `if ($request->discount <= $mainsubtotal)` is in `create()`, a DIFFERENT method;
     * `store()` reads `$discount = $request->discount` with no clamp at all, and the only bound on
     * the payable is its own `max(0.0, ...)`. The claim named a control that is not on this path —
     * and because the claim read as settled, the assertion below was written as *"the recorded
     * merchandise must never be negative"*, which is the floor `productPriceFor()` applies anyway
     * and therefore could not fail for any argument this writer could pass.
     *
     * **WHAT IT WAS HIDING, now asserted exactly.** `store()` passed `$loopPrice` — the basket
     * BEFORE the discount — as `OrderPriceComponents::productPriceFor()`'s first argument, whose
     * name is `$totalOwedForBasket` and whose body is `total - tax - delivery + coupon`. So the
     * coupon was added back to a figure it had never been taken off, and the recorded merchandise
     * came out one whole discount too high: 220 - 20 - 0 + 50 = **250.00** beside a 220.00 basket
     * and a 170.00 payable. 250.00 is not a merchandise value, and `orders.product_price` is read
     * as merchandise by merchant reports, by the reward accrual and by the Flutter client — so a
     * discounted till sale also accrued points on an inflated base. All fourteen other writers pass
     * the PAYABLE. The row could not reconcile either: 250 + 20 + 0 - 50 = 220 against a
     * `final_price` of 170, i.e. this writer violated owner ruling §1 Q2 on every discounted sale.
     *
     * Found by the independent review of `P01-C1`'s reconciler seam, which made the disagreement
     * observable. Future sales only; nothing is backfilled.
     */
    public function test_a_till_discount_is_taken_once_and_cannot_make_the_sale_negative(): void
    {
        $this->seedTill(100.00, 10.0, ['price_type' => 'exclusive', 'shop_price' => 'exclusive']);

        $row = $this->sell($this->ringUp(2), 50.00);

        $this->assertNotNull($row, 'premise: the till wrote an order');
        $this->assertSame(170.00, round((float) $row->final_price, 2),
            'a 50.00 till discount on a 220.00 single-banded sale leaves 170.00. Row: '
            . json_encode($row));
        $this->assertSame(50.00, round((float) $row->coupon_price, 2),
            'premise: the discount is recorded as `coupon_price`, so the assertion below is about '
            . 'what the merchandise column does with it.');

        // THE MERCHANDISE IS THE BASKET NET OF TAX -- 200.00 -- AND NOT THE BASKET PLUS THE
        // DISCOUNT BACK. The old assertion here was `assertGreaterThanOrEqual(0.0, ...)`, which
        // `productPriceFor()`'s own floor guarantees, so it passed on 250.00.
        $this->assertSame(200.00, round((float) $row->product_price, 2),
            'A DISCOUNTED TILL SALE RECORDED MERCHANDISE ABOVE ITS OWN GROSS BASKET. '
            . '`PosController::store()` passed `$loopPrice` -- the pre-discount basket -- where '
            . '`productPriceFor()` expects the PAYABLE, so `+ $couponPrice` added the discount to a '
            . 'figure it was never taken off. Row: ' . json_encode($row));

        // AND THE ROW RECONCILES, which is the same claim stated through the instrument the owner's
        // ruling binds it to -- so this half fails on any future regression that keeps the columns
        // individually plausible while they no longer add up.
        $reconciled = (new \App\Services\OrderTotalReconciler())->reconcile([
            'product_price' => $row->product_price,
            'tax_price' => $row->tax_price,
            'delivery_price' => $row->delivery_price,
            'coupon_price' => $row->coupon_price,
        ], $row->final_price);

        $this->assertTrue($reconciled['matches'],
            'a DISCOUNTED till row does not reconcile against its own components, so this writer '
            . 'still violates owner ruling §1 Q2 on every discounted sale: ' . json_encode($reconciled));
    }

    /**
     * AN INCLUSIVE STORE IS UNTOUCHED — the ruling's *"Preserve explicit inclusive-price
     * behaviour"*. The merchant declared the typed price final, so the till charges it and
     * discloses the contained tax.
     */
    public function test_an_inclusive_till_charges_the_typed_price_and_discloses_the_tax(): void
    {
        $this->seedTill(100.00, 10.0, [
            'price_type' => 'inclusive', 'shop_price' => 'including', 'checkout_price' => 'including',
        ]);

        $row = $this->sell($this->ringUp(2));

        $this->assertNotNull($row, 'premise: the till wrote an order');
        $this->assertSame(200.00, round((float) $row->final_price, 2),
            'an inclusive till must charge the typed price. Row: ' . json_encode($row));
        $this->assertSame(18.18, round((float) $row->tax_price, 2),
            'the tax CONTAINED in a 200.00 inclusive charge at 10% is 18.18, and it must be '
            . 'disclosed rather than added or left at 0.00. Row: ' . json_encode($row));
        $this->assertSame(181.82, round((float) $row->product_price, 2),
            'and the net merchandise is the remainder. Row: ' . json_encode($row));
    }

    /**
     * ZERO MOVEMENT FOR A STORE WITH NO BAND, which is the overwhelming majority of till sales.
     */
    public function test_an_untaxed_till_sale_is_unchanged(): void
    {
        $this->seedTill(100.00, 0.0, ['price_type' => 'exclusive', 'shop_price' => 'exclusive']);

        $row = $this->sell($this->ringUp(2));

        $this->assertNotNull($row, 'premise: the till wrote an order');
        $this->assertSame(200.00, round((float) $row->final_price, 2),
            'a 0% band must leave the till sale at goods only. Row: ' . json_encode($row));
        $this->assertSame(0.00, round((float) $row->tax_price, 2), 'and record no tax');
    }
}
