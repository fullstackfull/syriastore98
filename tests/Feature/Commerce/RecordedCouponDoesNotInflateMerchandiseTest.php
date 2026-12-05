<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Services\OrderTotalReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1401` / `GAP-143` (a) — A DISCOUNT THE SERVER DID NOT SUBTRACT MUST NOT BE ADDED BACK INTO
 * THE RECORDED MERCHANDISE.
 * =================================================================================================
 *
 * FOUND BY THIS LANE'S OWN CORRECTION REDDENING TWO TESTS IT DID NOT TOUCH, which is the honest
 * provenance: `ResidualSafetyCorrectionsTest::test_an_accepted_coupon_cannot_zero_the_order_total`
 * and `::test_the_confirmation_preview_agrees_with_what_order_save_records` both read
 * `orders.product_price` as *"the basket total this order was built from"* — which it WAS before
 * owner ruling §1 Q2 made it net merchandise — and both went red at **107.00** on a 100.00 basket.
 *
 * MEASURED, through `POST api/{slug}/order-save`, one 100.00 product, a `fixed product discount`
 * coupon configured at 7.00, no tax, no carriage:
 *
 *     orders.final_price     100.00    the server's own total: the discount was NOT subtracted
 *     orders.coupon_price      7.00    the coupon's CONFIGURED number, recorded anyway
 *     orders.product_price   107.00    before this fix — merchandise worth more than the goods
 *
 * WHY 107.00 HAPPENED, read from the source rather than guessed at. `ApiController::ordersave()`
 * accepts `apply_coupon()`'s answer when it is positive and not larger than the basket. For this
 * coupon type that answer comes back as the **undiscounted** total, so the guard accepts it, the
 * basket loses nothing, and `$ssCouponChargedDiscount` — *"the discount the basket really loses"*,
 * which that handler already computes — is correctly **0.0**. But `orders.coupon_price` is written
 * from the coupon's configured amount, deliberately (`P4-F135`'s note: *"`orders.coupon_price`
 * KEEPS the configured number"*). `OrderPriceComponents::productPriceFor()` was handed that column,
 * so the identity added back a discount nobody had given.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIX IS TO PASS THE CHARGED DISCOUNT, AND THE ALTERNATIVE WOULD HAVE BEEN WORSE
 * -------------------------------------------------------------------------------------------------
 * The writer now hands the helper `$ssCouponChargedDiscount` instead of `$order->coupon_price`.
 * Nothing else moves: `orders.coupon_price` keeps the configured number, `final_price` is untouched,
 * no charge changes, and on every basket where the coupon really did reduce the total the two
 * figures are the same number so the ruled representation is unchanged.
 *
 * **AND THE ROW THEN DOES NOT RECONCILE, WHICH IS THE POINT RATHER THAN A SIDE EFFECT.** The third
 * assertion below pins it: `100 + 0 + 0 - 7 != 100`, so `OrderTotalReconciler` reports the
 * disagreement. That is the honest state — a recorded discount that was not given IS an
 * inconsistency, and it is pre-existing (the row did not reconcile before this lane either). The
 * rejected alternative was to keep writing 107.00, under which the row reconciles and the only
 * instrument that would ever report the lying component is silenced. A representation that makes a
 * defect invisible is worse than one that makes it visible, and `GAP-1401` records the component
 * question for the owner: either `apply_coupon` must really apply the discount (`S24`) or
 * `coupon_price` must stop recording one that was refused. Neither is inferred here.
 *
 * SQLite, `CACHE_STORE=array`: the row is read back with `DB::table()` because `Order` is
 * `Cachable` and an Eloquent read after the handler's own write can serve a pre-write row.
 */
class RecordedCouponDoesNotInflateMerchandiseTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const GOODS = 100.00;

    private const CONFIGURED_DISCOUNT = 7.00;

    /** @var \App\Models\Store */
    private $store;

    /** @var \App\Models\Customer */
    private $shopper;

    private int $shippingId = 0;

    private function seedOrderableStore(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'coupon-rep-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Through Eloquent: `User` is Cachable, so a raw write leaves the handler reading a stale
        // row, and `admin_details` is a 3600s cache several handlers read the operator through.
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        DB::table('settings')->insert([
            'name' => 'stock_management', 'value' => 'on', 'created_by' => $merchant->id,
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->store = $store;

        $this->shopper = Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'coupon-rep',
            'email' => 'coupon-rep-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'coupon-rep-' . uniqid(), 'slug' => 'coupon-rep-' . uniqid(),
            'product_stock' => 50, 'track_stock' => 0, 'variant_product' => 0,
            'price' => self::GOODS, 'sale_price' => self::GOODS,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $this->shopper->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => self::GOODS, 'store_id' => $store->id,
        ]);

        // `fixed product discount` is the ONE type `apply_coupon()` accepts -- every other is
        // refused by a mispaired `else` (`S24`), so any other type would make this test measure a
        // refusal instead of the representation.
        DB::table('coupons')->insert([
            'coupon_name' => 'Seven off', 'coupon_code' => 'REPSEVEN',
            'coupon_type' => 'fixed product discount',
            'discount_amount' => self::CONFIGURED_DISCOUNT,
            'coupon_limit' => 1000,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'applied_product' => (string) $product->id,
            'exclude_product' => '', 'applied_categories' => '', 'exclude_categories' => '',
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function placeOrderWithTheCoupon(): array
    {
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->shopper->createToken('t')->plainTextToken,
        ])->postJson('/api/' . $this->store->slug . '/order-save', [
            'customer_id' => $this->shopper->id,
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => 'a@b.test',
                'billing_address' => '1 St', 'billing_user_telephone' => '555',
                'billing_postecode' => '11111', 'billing_country' => 'X',
                'billing_state' => 'Y', 'billing_city' => 'Z',
                'delivery_address' => '1 St', 'delivery_postcode' => '11111',
                'delivery_country' => 'X', 'delivery_state' => 'Y', 'delivery_city' => 'Z',
            ],
            'payment_type' => 'cod',
            'delivery_id' => $this->shippingId,
            'method_id' => $this->shippingId,
            'coupon_info' => [
                'coupon_code' => 'REPSEVEN',
                'coupon_discount_type' => 'flat',
                'coupon_discount_number' => (string) self::CONFIGURED_DISCOUNT,
                'coupon_discount_amount' => (string) self::CONFIGURED_DISCOUNT,
                'coupon_final_amount' => '93',
            ],
        ]);

        $this->assertNotSame(404, $response->status(),
            'the order-save route is not where this test thinks it is, so nothing is being measured');

        $row = DB::table('orders')->where('customer_id', $this->shopper->id)->first();

        $this->assertNotNull($row,
            'order-save wrote no row, so this test would pass against a handler that refuses '
            . 'everything. Response: ' . $response->getContent());

        return (array) $row;
    }

    public function test_a_coupon_the_server_did_not_subtract_is_not_added_back_into_the_merchandise(): void
    {
        $this->seedOrderableStore();
        $row = $this->placeOrderWithTheCoupon();

        // PREMISE, and it is the whole reason this case exists: the discount was RECORDED and the
        // total was NOT reduced. If a future fix to `apply_coupon` really applies it, `final_price`
        // becomes 93.00 and this premise fails loudly rather than letting the case below pass for
        // a different reason.
        $this->assertSame(self::GOODS, round((float) $row['final_price'], 2),
            'premise: the server kept its own total, so no discount was charged. final_price '
            . $row['final_price']);
        $this->assertSame(self::CONFIGURED_DISCOUNT, round((float) $row['coupon_price'], 2),
            'premise: the coupon\'s configured number is still recorded, which is the pre-existing '
            . 'behaviour this fix does not change. coupon_price ' . $row['coupon_price']);
        $this->assertSame(0.0, round((float) $row['tax_price'], 2), 'premise: no tax band here');
        $this->assertSame(0.0, round((float) $row['delivery_price'], 2), 'premise: no carriage here');

        // THE CLAIM. 107.00 is the pre-fix value: the identity added back a discount the basket
        // never lost, recording merchandise worth more than the goods.
        $this->assertSame(self::GOODS, round((float) $row['product_price'], 2),
            'product_price is ' . $row['product_price'] . '. 107.00 means the recorded-but-unapplied '
            . 'discount was added back into the merchandise, so the column states a basket worth '
            . 'more than the goods in it.');
    }

    public function test_the_row_reports_its_own_inconsistency_rather_than_hiding_it_in_merchandise(): void
    {
        $this->seedOrderableStore();
        $row = $this->placeOrderWithTheCoupon();

        $reconciliation = app(OrderTotalReconciler::class)->reconcile([
            'product_price' => (float) $row['product_price'],
            'tax_price' => (float) $row['tax_price'],
            'delivery_price' => (float) $row['delivery_price'],
            'coupon_price' => (float) $row['coupon_price'],
        ], (float) $row['final_price']);

        $this->assertFalse($reconciliation['matches'],
            'The row reconciles, which on THIS basket means the merchandise absorbed a discount '
            . 'that was never given: 107.00 - 7.00 = 100.00 balances and says nothing. The '
            . 'disagreement is the honest state and GAP-1401 is the row that carries it.');

        $this->assertNotSame('', trim((string) ($reconciliation['reason'] ?? '')),
            'the reconciler refused the row without saying why, so nothing downstream can report it');
    }
}
