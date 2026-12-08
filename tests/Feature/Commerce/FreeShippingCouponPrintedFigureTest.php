<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `P01-C2`, THE FREE-SHIPPING RESIDUAL — THE OTHER HALF OF THE ROW'S OWN NEXT ACTION.
 * =================================================================================================
 *
 * The row asked for *"the percentage and free-shipping coupon types"* to be driven against the same
 * printed-equals-charged equality. `PercentageCouponPrintedFigureTest` is the first; this is the
 * second, and it exists as its own file because **`free_shipping_coupon` is not a `coupon_type` at
 * all** and a reader who assumed it was would look for it in the wrong place.
 *
 * `coupons.free_shipping_coupon` is a separate INTEGER FLAG (`2023_12_29_092412_create_coupons_table`
 * declares it `default(0)`; the merchant sets it with a checkbox in `coupon/create.blade.php`), and
 * it selects between two PARALLEL STRUCTURES inside `Api\ApiController::apply_coupon()` —
 * `if ($coupon->free_shipping_coupon == 0) { … } else { … }`. So a coupon carries a type AND the
 * flag, and the flagged arm has its own copy of the eligibility gates and of the flat / percentage /
 * fixed-product arithmetic.
 *
 * THAT IS THE WHOLE REASON THIS CASE IS NOT REDUNDANT. A reader could reasonably expect a
 * free-shipping coupon to take nothing off the goods — it waives carriage — and conclude that
 * "printed equals charged" is trivially 0 = 0. It is not: the flagged arm computes a monetary
 * discount too, by the same rules, gated additionally on a shipping method existing whose cost is
 * below the subtotal. A free-shipping percentage coupon therefore has exactly the rate-versus-money
 * divergence the percentage file measured, reached through a second copy of the code.
 *
 * MEASURED HERE SO THE ROW'S CLAIM IS A MEASUREMENT AND NOT AN ARGUMENT FROM THE SHARED
 * DERIVATION, which is what its `Gap` paragraph said was missing.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE MEASUREMENT REFUTED THE OBVIOUS EXPECTATION, WHICH IS THE REASON TO KEEP THIS FILE
 * -------------------------------------------------------------------------------------------------
 * These two cases were written expecting the percentage file's defect to appear here too, and they
 * passed **before** any fix — a test passing for an unestablished reason, which the project's own
 * revert-and-confirm-red rule exists to catch. Measured on the flagged arm with the fix removed:
 *
 *     session shipping_method   "1"        charged coupon_price   22.00
 *     printed coupon_discount_amount  22.00   <- ALREADY THE MONEY
 *     printed coupon_discount_number  10.00
 *     printed coupon_final_amount      0.00
 *
 * The cause is in `apply_coupon()`'s own tail: the flagged arm falls through to a block that
 * OVERWRITES the key it had just set from the coupon row —
 * `$coupon_array['coupon_discount_amount'] = $response->data->total_coupon_price` — i.e. with the
 * money the recomputed cart allocated. The unflagged arm never reaches it. **So the two arms
 * disagree about what `coupon_info.coupon_discount_amount` means**, and a reader who generalised
 * from either one would be wrong about the other. That divergence is the finding; the equalities
 * below are now characterisation of behaviour that is correct by accident rather than by design,
 * and they are kept so that a change to either arm has to come past them.
 *
 * What this file measures about the FIX is `applied_discount_amount`, which is NULL on both arms
 * until a writer establishes it — the one column `AppliedCouponDiscount` will read, and the only
 * assertion here that was red before the change.
 */
class FreeShippingCouponPrintedFigureTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    private const RATE = 10.0;

    protected function setUp(): void
    {
        parent::setUp();

        /* The same basket as the percentage file: 2 x 100.00 at 10% tax with 25.00 of carriage, so
           the coupon base is 220.00 and the shipping method's 25.00 cost is below it — which is the
           flagged arm's own extra gate (`$shippingMethod->cost < $spendBaseline`). */
        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();
    }

    private function seedFreeShippingCoupon(string $type): void
    {
        DB::table('coupons')->insert([
            'coupon_name' => 'C2 Ship', 'coupon_code' => 'C2SHIP', 'coupon_type' => $type,
            'discount_amount' => self::RATE, 'coupon_limit' => 0, 'status' => 1,
            'free_shipping_coupon' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Coupon)->flushCache();
    }

    private function bindConfirmingKhalti(): void
    {
        $this->app->instance(\App\Khalti\Khalti::class, new class extends \App\Khalti\Khalti
        {
            public function __construct()
            {
            }

            public function verifyPayment($secret, $token, $amount)
            {
                return ['status_code' => 200, 'data' => ['idx' => 'c2-free-shipping-double']];
            }
        });
    }

    /** @return object{order: object, printed: ?object, redeemed: ?object} */
    private function checkout(string $type): object
    {
        $this->bindConfirmingKhalti();
        $this->seedFreeShippingCoupon($type);

        $this->postTaxedCheckout('khalti', ['coupon_code' => 'C2SHIP']);

        $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/order-khalti', [
            'token' => 'c2-ship-' . uniqid(),
            'amount' => 20000,
        ]);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order, 'premise: the Khalti return wrote an order');

        return (object) [
            'order' => $order,
            'printed' => DB::table('order_coupon_details')->where('order_id', $order->id)->first(),
            'redeemed' => DB::table('user_coupons')->where('order_id', $order->id)->first(),
        ];
    }

    /**
     * THE FLAGGED ARM'S PERCENTAGE CASE — the one where the rate and the money differ.
     *
     * Asserted as an EQUALITY between two columns rather than against a hand-computed constant, and
     * that is deliberate: the flagged arm's carriage handling could legitimately change what the
     * coupon base is, and a constant would then fail for a reason that has nothing to do with the
     * requirement. The requirement is that the two agree, whatever the arithmetic came to — plus a
     * premise that the figure is not zero, without which the equality is satisfied by a declined
     * coupon.
     */
    public function test_a_free_shipping_percentage_coupon_prints_what_it_charged(): void
    {
        $f = $this->checkout('percentage');

        $charged = (float) ($f->order->coupon_price ?? 0);

        $this->assertGreaterThan(0.0, $charged,
            'premise: the flagged arm must have granted a monetary discount too. If this is 0 the '
            . 'coupon was declined or the flag suppresses the discount entirely, and either way '
            . 'the equality below would be a vacuous 0 = 0 -- which is exactly the wrong reading a '
            . 'reader of this flag is likely to make.');

        $this->assertNotNull($f->printed, 'a granted coupon must be printed at all');

        $this->assertSame($charged, (float) $f->printed->coupon_discount_amount,
            'the free-shipping arm printed ' . $f->printed->coupon_discount_amount
            . ' against a charge of ' . $charged . '. It is a SECOND COPY of the discount '
            . 'arithmetic inside `apply_coupon()`, so the percentage fix reaching it is a '
            . 'measurement and not an inference.');

        $this->assertSame($charged, (float) $f->redeemed->amount,
            '`user_coupons.amount` is what every spend cap counts');

        $this->assertSame(self::RATE, (float) $f->printed->coupon_discount_number,
            'and the rate is still in the column that holds the rate');

        $this->assertSame($charged, (float) $f->printed->applied_discount_amount,
            'AND THE APPLIED DISCOUNT IS RECORDED ON THIS ARM TOO. This is the assertion the fix '
            . 'moves: `$ssAppliedCouponDiscount` is carried from this handler\'s own '
            . '`apply_coupon()` call to its `order_coupon_details` writer, so the refund ceiling '
            . 'and the order screen have a server-derived figure instead of NULL. The three '
            . 'equalities above passed before the change as well -- see this file\'s docblock.');
    }

    /**
     * AND THE FLAT CASE ON THE SAME ARM, so "printed equals charged" is not satisfied only where
     * the two numbers happen to be equal by construction.
     */
    public function test_a_free_shipping_flat_coupon_prints_what_it_charged(): void
    {
        $f = $this->checkout('flat');

        $charged = (float) ($f->order->coupon_price ?? 0);

        $this->assertSame(self::RATE, $charged,
            'premise: a 10.00 flat coupon takes 10.00 off, on this arm as on the other');

        $this->assertNotNull($f->printed, 'a granted coupon must be printed at all');

        $this->assertSame($charged, (float) $f->printed->coupon_discount_amount);
        $this->assertSame($charged, (float) $f->redeemed->amount);
        $this->assertSame($charged, (float) $f->printed->applied_discount_amount,
            'a flat coupon on the flagged arm records the applied figure as well, and here the '
            . 'three columns agree because the configured value and the money coincide -- which is '
            . 'precisely why the percentage case above is the one that proves anything');
    }
}
