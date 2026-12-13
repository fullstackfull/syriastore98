<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `P01-C2` -- A COUPON THAT IS PRINTED IS A COUPON THAT IS CHARGED.
 *
 * The requirement is one sentence and it is about two different columns. `orders.coupon_price` is
 * what the checkout really took off the payable; `order_coupon_details.coupon_discount_amount` is
 * what the order STATES it took off, and it is the figure the merchant's order screen, the
 * invoice, the `user_coupons` redemption row and every coupon report read. The requirement is that
 * those two agree, on every writer.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS DRIVEN AND NOT CENSUSED
 * -------------------------------------------------------------------------------------------------
 * The subtraction is written three different ways across the writers and the provenance of the
 * printed figure is four call frames away from the write, so no source scan settles it. Measured
 * instead, through the real doors, in both directions.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS FOUND, AND WHY `P1-ORD-02` DID NOT ALREADY CLOSE IT
 * -------------------------------------------------------------------------------------------------
 * `PaymentController::processCoupon()` carries `P1-ORD-02`'s fix: the posted `coupon_info` is
 * discarded and the server's own `apply_coupon()` answer is merged back over it, so the stored
 * checkout state carries the server's figures and the gateway returns print them. Its own docblock
 * states the mechanism the fix depends on:
 *
 *     "A DECLINED COUPON NOW MEANS NO COUPON: ... and `coupon_info` is an EMPTY ARRAY -- never the
 *      caller's. The empty array matters as much as the refusal: the caller's own `coupon_info` is
 *      still sitting in the request, and returning nothing here would let the merge in processOrder
 *      leave it in place, which is the very defect the short-circuit removal closes."
 *
 * **AND THE METHOD'S FIRST STATEMENT DOES EXACTLY THAT.** Its `empty($request['coupon_code'])`
 * early return -- the no-coupon case, i.e. the overwhelming majority of checkouts -- returns
 * `cartlist_final_price` and `coupon_price` and NO `coupon_info` key at all, so
 * `$request->merge((array) $couponData)` in `processOrder()` leaves the caller's posted
 * `coupon_info` untouched. `$request->except('attachment','payment_receipt')` then carries it into
 * the stored checkout state, and every gateway return writes
 * `$coupon_data['coupon_discount_amount'] ?? 0` straight out of it.
 *
 * So the figure a shopper types travels into `order_coupon_details` and `user_coupons` on a
 * checkout that applied no coupon -- the same falsified financial record `P1-ORD-02` measured at
 * 99999, reached through the one branch its fix did not touch, because the fix was written inside
 * the coupon branch and this return happens above it.
 *
 * THE CHARGE IS NOT AFFECTED, and that is stated plainly rather than left for a reader to assume:
 * `prepareFinalRequestData()` prices the payable server-side and `orders.coupon_price` is written
 * from the server's `$coupon_price`, which is 0 here. What diverges is the RECORD -- which is
 * precisely what `P01-C2` is about, and what the four foot assertions below pin.
 */
class PrintedCouponIsTheChargedCouponTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /**
     * The forged figures, chosen so that NOTHING in the fixture can produce them by arithmetic.
     *
     * The basket is 2 x 100.00 at 10% with 25.00 of carriage, so every honest figure on this
     * checkout is in the tens or low hundreds. 99999.00 cannot be a rounding, a tax band or a
     * carriage line, so an assertion that finds it has found the caller's own number and not a
     * derivation that happens to agree.
     */
    private const FORGED_DISCOUNT = 99999.00;

    private const FORGED_FINAL = 0.01;

    /**
     * @param  int  $couponId  the id the forgery NAMES.
     *
     * **WHY A REAL ID AND NOT 0.** `GAP-410` gates both writes on `if ($Coupon)`, where `$Coupon`
     * is the store-scoped resolution of `$coupon_data['coupon_id']` -- so a forgery naming nothing
     * writes no row and the first version of this file read that as a pass. A coupon CODE is
     * public (it is advertised), and its id is handed to the storefront by `cart_list()` and
     * `apply_coupon()` in `coupon_info.coupon_id`, so naming a real one costs an attacker nothing.
     * That is the reachable case and it is the one driven here.
     *
     * @return array<string,mixed>
     */
    private function forgedCouponInfo(int $couponId = 0): array
    {
        return [
            'coupon_id' => $couponId,
            'coupon_name' => 'FORGED',
            'coupon_code' => 'FORGED',
            'coupon_discount_type' => 'flat',
            'coupon_discount_number' => self::FORGED_DISCOUNT,
            'coupon_discount_amount' => self::FORGED_DISCOUNT,
            'coupon_final_amount' => self::FORGED_FINAL,
        ];
    }

    private function seedBasket(): void
    {
        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();
    }

    /**
     * A GENUINE, APPLICABLE 10.00 FLAT COUPON in the store under test, and its id.
     *
     * `coupon_expiry_date` IS LOAD-BEARING AND NOT A DETAIL: `apply_coupon()` re-resolves the row
     * with `whereDate('coupon_expiry_date', '>=', today)` and then refuses on
     * `empty($coupon_expiry_date)`, so a NULL expiry -- the column is nullable and the schema
     * default -- is treated as EXPIRED, not as "no expiry". A fixture that left it NULL had its
     * coupon declined, and the first run of this file read that as a printing failure.
     */
    private function seedRealCoupon(): int
    {
        $id = (int) DB::table('coupons')->insertGetId([
            'coupon_name' => 'C2 Ten', 'coupon_code' => 'C2TEN', 'coupon_type' => 'flat',
            'discount_amount' => 10.0, 'coupon_limit' => 0, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Coupon)->flushCache();

        return $id;
    }

    /**
     * PREMISE. Without this the two tests below would be satisfied by a checkout that never ran.
     *
     * Keyed on the state's own money field rather than on a status code: `process-order` answers a
     * redirect for a refusal and a view for the gateway form, and `ApiResponser::error()` answers
     * HTTP 200, so no status distinguishes "the state was stored" from "the checkout refused".
     */
    public function test_premise_a_gateway_checkout_stores_a_server_priced_state(): void
    {
        $this->seedBasket();

        $this->postTaxedCheckout('khalti', ['coupon_code' => '']);

        $stored = session('request_data');

        $this->assertIsArray($stored,
            'premise: POST {slug}/process-order stored no checkout state, so every assertion in '
            . 'this file about what that state carries would be vacuous');
        $this->assertArrayHasKey('cartlist_final_price', $stored,
            'premise: the stored state carries the server-priced payable');
        $this->assertGreaterThan(0.0, (float) $stored['cartlist_final_price'],
            'premise: the stored payable is a real figure');
    }

    /**
     * THE DEFECT, AT THE SOURCE.
     *
     * A checkout that applies NO coupon must not carry a coupon into its own stored state.
     */
    public function test_a_posted_coupon_info_does_not_survive_a_couponless_checkout(): void
    {
        $this->seedBasket();

        $this->postTaxedCheckout('khalti', [
            'coupon_code' => '',
            'coupon_info' => $this->forgedCouponInfo($this->seedRealCoupon()),
        ]);

        $stored = session('request_data');
        $this->assertIsArray($stored, 'premise: a checkout state was stored');

        $carried = $stored['coupon_info'] ?? null;

        $this->assertTrue(
            $carried === null || $carried === [] || $carried === '',
            'THE CALLER\'S OWN `coupon_info` REACHED THE STORED CHECKOUT STATE on a checkout that '
            . 'applied no coupon. `processCoupon()`\'s `empty($request[\'coupon_code\'])` early '
            . 'return omits the `coupon_info` key, so `processOrder()`\'s '
            . '`$request->merge((array) $couponData)` leaves the posted array in place and '
            . '`$request->except(...)` stores it. Every gateway return then writes '
            . '`$coupon_data[\'coupon_discount_amount\'] ?? 0` out of it into '
            . '`order_coupon_details` and `user_coupons`. Carried: '
            . var_export($carried, true));
    }

    /**
     * THE `cartlist`-NESTED ARM, WHICH THIS ROW LEFT *"UNKNOWN ON PURPOSE"* UNTIL 2026-12-13.
     *
     * Every gateway return and `PaymentService::getProductStatus()` read the caller-reachable
     * `coupon_info` through a second arm when the top-level key is empty:
     *
     *     if (!empty($requests_data['coupon_code'])) { ... }
     *     elseif (!empty($requests_data['cartlist']['coupon_code'])) { ... }
     *
     * The row recorded that arm as undriven. **It is unreachable on THIS door, and the reason is
     * worth pinning rather than reasoning about**: `prepareFinalRequestData()` merges
     * `['cartlist' => $cartlist]`, the array `getCartData()` built from `Cart::cart_list_cookie()`
     * or `ApiController::cart_list()`, so the caller's whole `cartlist` is REPLACED -- not merged
     * key by key -- before `$request->except(...)` stores the state. The sentinel below is what
     * makes that a measurement: a key no server cart ever produces is posted inside `cartlist`, and
     * its absence from the stored state is replacement rather than agreement.
     *
     * **THE ARM IS REACHABLE ELSEWHERE AND WAS A LIVE DEFECT THERE**: `PaymentController::whatsapp()`
     * has no `prepareFinalRequestData()` in front of it, and
     * `Tests\Feature\Commerce\RelayCouponPrintedFigureTest` drives it. So this case records which
     * door the arm is closed on, and that one is closed by a different mechanism.
     */
    public function test_a_cartlist_nested_coupon_info_does_not_survive_this_door(): void
    {
        $this->seedBasket();
        $this->bindConfirmingKhalti();

        $couponId = $this->seedRealCoupon();

        $this->postTaxedCheckout('khalti', [
            'coupon_code' => '',
            'cartlist' => [
                'coupon_code' => 'C2TEN',
                'coupon_info' => $this->forgedCouponInfo($couponId),
                'ss_forgery_sentinel' => 'a key no server cart produces',
            ],
        ]);

        $stored = session('request_data');
        $this->assertIsArray($stored, 'premise: a checkout state was stored');
        $this->assertIsArray($stored['cartlist'] ?? null,
            'premise: the stored state carries no `cartlist` at all, so this case measures nothing.');

        $this->assertArrayNotHasKey('ss_forgery_sentinel', $stored['cartlist'],
            'THE CALLER\'S OWN `cartlist` REACHED THE STORED CHECKOUT STATE. '
            . '`prepareFinalRequestData()` is supposed to replace the whole sub-array with the '
            . 'server-built cart; a surviving sentinel means it merges, and then every '
            . '`elseif (!empty($requests_data[\'cartlist\'][\'coupon_code\']))` arm in the gateway '
            . 'returns is reading request bytes.');

        $nested = $stored['cartlist']['coupon_info'] ?? null;
        $nestedFigure = is_array($nested) ? ($nested['coupon_discount_amount'] ?? null) : null;

        $this->assertNotEquals(self::FORGED_DISCOUNT, $nestedFigure,
            'the forged nested figure survived into the stored state: ' . var_export($nestedFigure, true));

        $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/order-khalti', [
            'token' => 'c2-cartlist-token', 'amount' => 1,
        ]);

        $detail = DB::table('order_coupon_details')->where('coupon_id', $couponId)->first();

        if ($detail !== null) {
            $this->assertNotEqualsWithDelta(self::FORGED_DISCOUNT, (float) $detail->coupon_discount_amount, 0.005,
                'the `cartlist`-nested arm printed the caller\'s figure on the Khalti return.');
        }
    }

    /**
     * THE SAME DEFECT AT THE COLUMN THE REQUIREMENT NAMES -- driven all the way to the row.
     *
     * The Khalti return is the writer driven here because it is the one storefront return that
     * reaches `new Order()` in this environment with a confirming verifier bound, and its coupon
     * block is the shape all seven share (`$coupon_data['coupon_discount_amount'] ?? 0`).
     */
    public function test_the_printed_coupon_equals_the_charged_coupon_on_the_khalti_return(): void
    {
        $this->seedBasket();
        $this->bindConfirmingKhalti();

        $couponId = $this->seedRealCoupon();

        $this->postTaxedCheckout('khalti', [
            'coupon_code' => '',
            'coupon_info' => $this->forgedCouponInfo($couponId),
        ]);

        $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/order-khalti', [
            'token' => 'c2-printed-coupon-' . uniqid(),
            'amount' => 24500,
        ]);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order,
            'premise: the Khalti return wrote no order, so the printed-versus-charged comparison '
            . 'would be vacuous');

        $printed = DB::table('order_coupon_details')->where('order_id', $order->id)->first();

        $charged = (float) ($order->coupon_price ?? 0);

        $this->assertSame(0.0, $charged,
            'premise: this checkout applied no coupon, so the CHARGED deduction is 0 -- if it is '
            . 'not, the fixture is applying a coupon and this case is measuring something else');

        /*
         * TWO ACCEPTABLE OUTCOMES, ONE REQUIREMENT. A couponless checkout may print no coupon row
         * at all, or print one stating a zero discount; what it may not do is print a discount it
         * did not take. Both arms are therefore checked against `$charged`, which the premise
         * above has already pinned at 0.
         */
        $this->assertSame(
            $charged,
            $printed === null ? 0.0 : (float) $printed->coupon_discount_amount,
            'THE ORDER PRINTS A DISCOUNT IT NEVER TOOK. `orders.coupon_price` is '
            . $charged . ' and `order_coupon_details.coupon_discount_amount` is '
            . ($printed === null ? 'absent' : (string) $printed->coupon_discount_amount)
            . '. This row is what the merchant\'s order screen, the invoice and every coupon '
            . 'report read.');

        /*
         * AND THE REDEMPTION ROW, which is the half a reader would not expect to be affected:
         * `user_coupons.amount` is written from the SAME `$coupon_data['coupon_discount_amount']`
         * expression, so the forgery landed in the table every coupon cap counts as well.
         *
         * THIS PAIR IS WHAT KEEPS THE CASE NON-VACUOUS AFTER THE FIX. With no row written, an
         * assertion about a row's contents is satisfied by nothing; asserting that the posted
         * figure appears in NEITHER table fails against the vulnerable code (measured: 99999 in
         * both) and passes against the fixed code, and it cannot be satisfied by the order never
         * being written, because the premise above asserts the order exists.
         */
        $this->assertSame(0, DB::table('order_coupon_details')
            ->where('order_id', $order->id)
            ->where('coupon_discount_amount', self::FORGED_DISCOUNT)->count(),
            'the posted figure ' . self::FORGED_DISCOUNT . ' was printed on the order');

        $this->assertSame(0, DB::table('user_coupons')
            ->where('order_id', $order->id)
            ->where('amount', self::FORGED_DISCOUNT)->count(),
            'the posted figure ' . self::FORGED_DISCOUNT . ' was recorded as a REDEMPTION in '
            . '`user_coupons`, which is the table every coupon limit and per-user cap counts');
    }

    /**
     * THE OTHER DIRECTION, so the fix cannot be "print nothing".
     *
     * A REAL coupon, resolved and granted by the server, must still be printed -- and printed at
     * the figure that was charged.
     */
    public function test_a_real_coupon_is_still_printed_and_at_the_charged_figure(): void
    {
        $this->seedBasket();
        $this->bindConfirmingKhalti();

        $couponId = $this->seedRealCoupon();

        $this->postTaxedCheckout('khalti', [
            'coupon_code' => 'C2TEN',
            'coupon_info' => $this->forgedCouponInfo($couponId),
        ]);

        $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/order-khalti', [
            'token' => 'c2-real-coupon-' . uniqid(),
            'amount' => 23500,
        ]);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order, 'premise: the Khalti return wrote an order');

        $charged = (float) ($order->coupon_price ?? 0);

        $this->assertSame(10.0, $charged,
            'premise: the server granted the 10.00 flat coupon, so the CHARGED deduction is 10.00. '
            . 'If it is 0 the coupon was declined and this case proves nothing about printing.');

        $printed = DB::table('order_coupon_details')->where('order_id', $order->id)->first();

        $this->assertNotNull($printed,
            'A GRANTED COUPON WAS NOT PRINTED AT ALL. The order charged ' . $charged
            . ' less and states no coupon, so no report, invoice or redemption cap can see it -- '
            . 'which is the opposite failure from the forged-figure one and just as wrong.');

        $this->assertSame($charged, (float) $printed->coupon_discount_amount,
            'THE PRINTED FIGURE IS NOT THE CHARGED ONE on a legitimate coupon. Charged '
            . $charged . ', printed ' . $printed->coupon_discount_amount
            . ' -- and the posted forgery was ' . self::FORGED_DISCOUNT . '.');
    }

    /**
     * A KHALTI VERIFIER THAT CONFIRMS.
     *
     * `D-13` moved the Khalti verification above the cart read, so a return that binds no verifier
     * stops at the payment and never reaches the order writer -- which would make every row above
     * vacuous. The double makes the fixture a LEGITIMATE PAID return, which is the only kind that
     * should reach a writer; the canned response carries no `amount` because
     * `verifyKhaltiCapture()` treats a 200 with no amount as verified, so the double is
     * independent of whatever total the fixture prices.
     *
     * NO PACKET LEAVES EITHER WAY: `Tests\Support\Security\StrayOutboundCall` refuses every raw
     * transfer. The double is bound so these cases REACH the writer, not to suppress egress.
     */
    private function bindConfirmingKhalti(): void
    {
        $this->app->instance(\App\Khalti\Khalti::class, new class extends \App\Khalti\Khalti
        {
            public function __construct()
            {
            }

            public function verifyPayment($secret, $token, $amount)
            {
                return ['status_code' => 200, 'data' => ['idx' => 'c2-printed-coupon-double']];
            }
        });
    }
}
