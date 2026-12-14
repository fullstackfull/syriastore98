<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `GAP-1417` — WHAT `orders.coupon_price` IS SOURCED FROM ON THE TWO COUPON ARMS OF
 * `PaymentService::getProductStatus()`, AND WHY IT IS NOT RE-SOURCED.
 * =================================================================================================
 *
 * `GAP-1417` raised that both arms assign `$coupon_price` from the CALLER's own payload —
 * `coupon_info.coupon_discount_amount` on the top-level arm, `cartlist.coupon_info.coupon_final_amount`
 * on the `cartlist`-nested one — and recorded that the question could not be answered because
 * **"NO SUCH MEASUREMENT EXISTS FOR THIS COLUMN"**. The sibling correction at the seventeen
 * `order_coupon_details` writers was available precisely because it moved nothing: that fallback
 * was measured hard-wired 0.00 on every path reaching it. This file is that missing measurement for
 * THIS column, and it comes out the other way.
 *
 * THE QUESTION, EXACTLY: on an honest path — where the caller posts what the server would itself
 * compute — is the figure each arm records IDENTICAL to the server's own `apply_coupon()` answer?
 * If it is, taking the column off request input moves nothing on an honest order and is a pure
 * security fix. If it is not, re-sourcing re-bases `orders.product_price` through
 * {@see \App\Support\Commerce\OrderPriceComponents}, which is a material financial semantics change
 * and `CLAUDE.md` §2's escalate set.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ANSWER: **NOT IDENTICAL, ON BOTH ARMS.** MEASURED ON THIS TREE, ON THE FIXTURE BELOW
 * (2 x 100.00 of goods, 10% exclusive tax, 25.00 carriage — a 220.00 gross coupon base).
 * -------------------------------------------------------------------------------------------------
 *
 *   TOP-LEVEL ARM, `POST {slug}/process-order` with `payment_type=cod`:
 *
 *     percentage coupon, 10   server apply_coupon() `amount` 22.00   recorded coupon_price 10.00
 *                             product 190.00  tax 18.00  delivery 25.00  final 223.00
 *                             DIVERGENCE 12.00 — the arm records the CONFIGURED RATE. That is not
 *                             an accident and it is stated in the repository already: the
 *                             `D-28` / `P4-F150` note at `Api\ApiController::apply_coupon()` says
 *                             *"`coupon_discount_amount` IS THE COUPON'S CONFIGURED VALUE, WHICH
 *                             FOR `coupon_type = 'percentage'` IS A RATE"*, and names this very
 *                             pair — `coupon_discount_amount` 10.00 beside `amount` 22.00
 *     flat coupon, 50.00      server apply_coupon() `amount` 50.00   recorded coupon_price 50.00
 *                             DIVERGENCE 0.00 — identical, because a flat coupon's configured value
 *                             and its applied money are the same number
 *
 *   `cartlist`-NESTED ARM, the handler driven directly with a server-built `cartlist`:
 *
 *     one line (220.00)       server apply_coupon() `amount` 22.00   recorded coupon_price 198.00
 *                             product 376.00  tax 20.00  delivery 25.00  final 223.00
 *                             DIVERGENCE 176.00
 *     two lines (220 + 44)    applied discount 26.40                 recorded coupon_price 198.00
 *                             product 411.60                         final 262.60
 *                             DIVERGENCE 171.60
 *
 *   `coupon_final_amount` IS NOT A DISCOUNT AT ALL, and the two-line case is what proves it rather
 *   than suggests it: `Api\ApiController::cart_list()` fills that key from `$final_price`, the
 *   variable its per-line coupon loop leaves behind, so it is ONE LINE's price after that line's
 *   share of the coupon — 198.00 on both baskets, while the discount moved from 22.00 to 26.40.
 *
 * -------------------------------------------------------------------------------------------------
 * SO RE-SOURCING MOVES `product_price` ON HONEST ORDERS, AND THE DELTA IS MEASURED RATHER THAN
 * CALCULATED. The candidate change — both arms sourcing from the server's applied figure, the way
 * {@see \App\Http\Controllers\PaymentController::whatsapp()} does — was applied to this tree, run,
 * and reverted:
 *
 *     top-level, percentage   coupon_price 10.00 -> 22.00    product_price 190.00 -> 202.00
 *     top-level, flat         coupon_price 50.00 -> 50.00    product_price unchanged
 *     nested, one line        coupon_price 198.00 -> 22.00   product_price 376.00 -> 200.00
 *
 * `final_price` did not move on any of them: `OrderPriceComponents` derives `product_price` from the
 * other four and the total is computed before it is called, so a change here cannot move a charge —
 * it moves what the ROW SAYS the charge was made of. `orders.product_price` is read by merchant
 * reports, by the vendored reward accrual and by the shipped Flutter client.
 *
 * THAT IS WHY NOTHING WAS CHANGED. `P4-F120`'s owner decision of 2026-12-06 settled what this column
 * means — *"`orders.coupon_price` is the line-level component, not the total"* — and a +12.00 move in
 * `product_price` on every honest percentage-coupon cash-on-delivery order is the re-basing that
 * decision refused. The measurement is the deliverable; the change is the owner's.
 *
 * -------------------------------------------------------------------------------------------------
 * AND ONE FINDING THE GAP ROW DID NOT STATE: THE NESTED ARM IS UNREACHABLE ON THE ONLY ROUTE THAT
 * REACHES THIS HANDLER, SO ITS 176.00 DIVERGENCE IS NOT ON ANY SHIPPED ORDER.
 * -------------------------------------------------------------------------------------------------
 * `PaymentService::process()` has exactly one caller, `PaymentController::processPayment()`, and
 * `PaymentController::prepareFinalRequestData()` replaces the caller's `cartlist` with the
 * SERVER-built cart payload before it runs. `Api\ApiController::cart_list()` copies the posted
 * `coupon_code` into that payload verbatim, so `cartlist.coupon_code` — the `elseif`'s own gate — is
 * identically the top-level `coupon_code` the preceding `if` tests. Measured in both directions
 * below: a coupon posted leaves both `'PCT10'` (the top-level arm fires), none posted leaves both
 * NULL (neither fires). There is no honest value of `coupon_code` that is empty for one gate and
 * not the other. `Cart::cart_list_cookie()`, the guest builder, publishes no `coupon_info` key at
 * all, which closes the inner `if` a second independent way.
 *
 * NEITHER ARM IS REQUEST-WRITABLE TODAY, EITHER, and that is worth stating because the row reads as
 * though it were: `PaymentController::processCoupon()` discards the posted `coupon_info` and merges
 * the server's own, and `prepareFinalRequestData()` replaces `cartlist`. `WebCheckoutCouponRedemptionTest`
 * pins that containment with three mutants. What is left here is a REPRESENTATION question — a rate
 * recorded where money was applied — which is `P4-F120`'s subject and not a security defect.
 *
 * **IF ANY CASE IN THIS FILE GOES RED, SOMEBODY CHANGED WHAT THIS COLUMN IS SOURCED FROM.** That is
 * an owner decision under `CLAUDE.md` §2 (*material changes to prices*), not a test to repair. Each
 * failure message says so.
 */
class CouponPriceSourceDivergenceTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /** The coupon's configured value for the percentage case: ten per cent, not ten units. */
    private const RATE = 10.0;

    /** What a 10% coupon really takes off this fixture's 220.00 gross base. */
    private const APPLIED = 22.0;

    /** What the top-level arm records instead, on this fixture. */
    private const RECORDED_TOP_LEVEL = 10.0;

    /** A flat coupon, whose configured value and applied money are the same number. */
    private const FLAT = 50.0;

    /**
     * The one cart line's price after its share of the coupon, which `cart_list()` leaves in
     * `coupon_info.coupon_final_amount` and the nested arm records as if it were a discount.
     */
    private const LINE_LEFTOVER = 198.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();
    }

    private function seedCoupon(string $code, string $type, float $amount): void
    {
        DB::table('coupons')->insert([
            'coupon_name' => 'Source ' . $code, 'coupon_code' => $code, 'coupon_type' => $type,
            'discount_amount' => $amount, 'coupon_limit' => 0, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Coupon)->flushCache();
    }

    /**
     * THE SERVER'S OWN ANSWER FOR THIS BASKET, from the method both arms' sibling `else` branches
     * call. Safe to call before the checkout: `Api\ApiController::apply_coupon()` performs no
     * writes of any kind, which `PaymentController::processCoupon()`'s own note records and which
     * is why removing that method's short-circuit could not double-consume a coupon.
     *
     * @return array<string,mixed>
     */
    private function serverAnswerFor(string $code, float $subTotal): array
    {
        $request = \Illuminate\Http\Request::create('/measure', 'POST', [
            'coupon_code' => $code,
            'sub_total' => $subTotal,
            'customer_id' => $this->ssShopper->id,
            'slug' => $this->ssStore->slug,
        ]);

        $this->actingAs($this->ssShopper, 'customers');
        $this->app['auth']->shouldUse('web');

        $answer = (new \App\Http\Controllers\Api\ApiController)
            ->apply_coupon($request, $this->ssStore->slug);

        return json_decode(json_encode($answer->getData()->data), true);
    }

    /** `getCartData()`'s own cast: the top level an array, every nested value a stdClass. */
    private function serverCartWithCoupon(string $code): array
    {
        $request = \Illuminate\Http\Request::create('/measure', 'POST', [
            'coupon_code' => $code,
            'customer_id' => $this->ssShopper->id,
            'slug' => $this->ssStore->slug,
        ]);

        $this->actingAs($this->ssShopper, 'customers');
        $this->app['auth']->shouldUse('web');

        return (array) (new \App\Http\Controllers\Api\ApiController)
            ->cart_list($request, $this->ssStore->slug)->getData()->data;
    }

    /**
     * The `cartlist`-nested arm, driven by calling the handler directly.
     *
     * DIRECTLY AND NOT THROUGH THE ROUTE, for the reason the reachability cases measure: the
     * route cannot reach this arm, so an HTTP test of it would be a test of the top-level arm
     * wearing the wrong name. Every value handed in is the server's own — the cart payload comes
     * from `cart_list()` and the carriage and tax from that payload — and the ONLY thing this does
     * that the route does not is leave the top-level `coupon_code` out, which is exactly the state
     * the `elseif` exists for.
     */
    private function driveNestedArm(array $cart): ?object
    {
        $request = \Illuminate\Http\Request::create('/' . $this->ssStore->slug . '/measure', 'POST', [
            'slug' => $this->ssStore->slug,
            'store_id' => $this->ssStore->id,
            'customer_id' => $this->ssShopper->id,
            'payment_type' => 'cod',
            'method_id' => $this->ssMethod->id,
            'billing_address_id' => $this->ssAddress->id,
            'billing_info' => $this->taxedBillingInfo(),
            'cartlist' => $cart,
            'cartlist_final_price' => $cart['total_sub_price'] ?? 0,
            'coupon_price' => 0,
            'shipping_final_price' => $this->ssShip,
            'tax_price' => $cart['total_tax_price'] ?? 0,
        ]);

        (new \App\Services\PaymentService)->getProductStatus($request, $this->ssStore->slug, $cart);

        return DB::table('orders')->where('store_id', $this->ssStore->id)->orderByDesc('id')->first();
    }

    /**
     * `OrderPriceComponents`' identity, asserted from the row itself rather than restated as a
     * figure: `product + tax + delivery - coupon === final`. It holds in every case below, which is
     * the whole reason a change to `coupon_price` cannot be made in isolation.
     */
    private function assertRowReconciles(object $order, string $where): void
    {
        $this->assertEqualsWithDelta(
            (float) $order->final_price,
            (float) $order->product_price + (float) $order->tax_price
                + (float) $order->delivery_price - (float) $order->coupon_price,
            0.01,
            $where . ': the recorded row does not reconcile, so the premise of this whole file — '
            . 'that moving coupon_price moves product_price one for one — is not what is being '
            . 'measured. product ' . $order->product_price . ' tax ' . $order->tax_price
            . ' delivery ' . $order->delivery_price . ' coupon ' . $order->coupon_price
            . ' final ' . $order->final_price
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE TOP-LEVEL ARM
    |--------------------------------------------------------------------------
    */

    /** THE MEASUREMENT GAP-1417 ASKED FOR: a percentage coupon, on the live web checkout. */
    public function test_the_top_level_arm_records_the_rate_where_the_server_applied_money(): void
    {
        $this->seedCoupon('SRCPCT', 'percentage', self::RATE);

        $server = $this->serverAnswerFor('SRCPCT', 220.00);

        $this->assertEqualsWithDelta(self::APPLIED, (float) ($server['amount'] ?? 0), 0.005,
            'premise: the server\'s own apply_coupon() answer for this basket is the 22.00 a 10% '
            . 'coupon takes off 220.00 gross. Without this the divergence below is not a '
            . 'divergence. amount came out ' . var_export($server['amount'] ?? null, true));

        $this->assertEqualsWithDelta(self::RATE, (float) ($server['coupon_info']['coupon_discount_amount'] ?? -1), 0.005,
            'premise: and the key THIS ARM READS off that same answer is the configured RATE, not '
            . 'the money — which is what the D-28 / P4-F150 note at apply_coupon() states. '
            . 'coupon_info.coupon_discount_amount came out '
            . var_export($server['coupon_info']['coupon_discount_amount'] ?? null, true));

        $this->postTaxedCheckout('cod', ['coupon_code' => 'SRCPCT']);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)->orderByDesc('id')->first();
        $this->assertNotNull($order, 'premise: the cash-on-delivery checkout wrote an order');

        $this->assertEqualsWithDelta(self::RECORDED_TOP_LEVEL, (float) $order->coupon_price, 0.005,
            'GAP-1417, TOP-LEVEL ARM: orders.coupon_price records the coupon\'s CONFIGURED RATE '
            . '(10.00) where the server applied 22.00 of money — a divergence of 12.00 on this '
            . 'fixture. THIS IS THE SHIPPED BEHAVIOUR AND IT IS DELIBERATE: P4-F120 settled that '
            . 'this column is the line-level component and not the total. If this case is red, '
            . 'the column has been re-sourced, product_price has moved from 190.00 to 202.00 on '
            . 'every honest percentage-coupon order, and that is an owner decision under '
            . 'CLAUDE.md section 2 — not a test to repair. coupon_price came out '
            . var_export($order->coupon_price, true));

        $this->assertGreaterThan(0.005,
            abs((float) ($server['amount'] ?? 0) - (float) $order->coupon_price),
            'the two figures AGREE, which would mean re-sourcing this arm moves nothing and the '
            . 'security fix GAP-1417 asked about is available. That is the good outcome, but it '
            . 'contradicts this file\'s measurement and the whole refusal rests on it — re-read '
            . 'the docblock before changing anything.');

        $this->assertRowReconciles($order, 'top-level arm');
    }

    /**
     * THE OTHER DIRECTION, AND IT IS WHY THE REFUSAL IS ABOUT PERCENTAGE COUPONS SPECIFICALLY.
     *
     * A flat coupon's configured value IS its applied money, so this arm already records the
     * server's figure for one whole coupon type. A reader who met only the case above would
     * conclude the column is always wrong; it is wrong for one type.
     */
    public function test_the_top_level_arm_agrees_with_the_server_on_a_flat_coupon(): void
    {
        $this->seedCoupon('SRCFLAT', 'flat', self::FLAT);

        $server = $this->serverAnswerFor('SRCFLAT', 220.00);

        $this->postTaxedCheckout('cod', ['coupon_code' => 'SRCFLAT']);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)->orderByDesc('id')->first();
        $this->assertNotNull($order, 'premise: the cash-on-delivery checkout wrote an order');

        $this->assertEqualsWithDelta(self::FLAT, (float) ($server['amount'] ?? 0), 0.005,
            'premise: the server applied the whole 50.00 of a flat coupon to this basket');

        $this->assertEqualsWithDelta((float) ($server['amount'] ?? 0), (float) $order->coupon_price, 0.005,
            'a FLAT coupon\'s recorded coupon_price already IS the server\'s applied figure, so '
            . 'this coupon type moves nothing either way. If this is red the agreement has broken '
            . 'and a flat-coupon order now records something the server did not apply. '
            . 'coupon_price ' . var_export($order->coupon_price, true)
            . ' against apply_coupon amount ' . var_export($server['amount'] ?? null, true));

        $this->assertRowReconciles($order, 'top-level arm, flat coupon');
    }

    /*
    |--------------------------------------------------------------------------
    | THE `cartlist`-NESTED ARM
    |--------------------------------------------------------------------------
    */

    /** The nested arm records a TOTAL LEFT TO PAY in a column that is subtracted as a discount. */
    public function test_the_nested_arm_records_a_line_total_where_the_server_applied_money(): void
    {
        $this->seedCoupon('SRCPCT', 'percentage', self::RATE);

        $server = $this->serverAnswerFor('SRCPCT', 220.00);
        $cart = $this->serverCartWithCoupon('SRCPCT');
        $nested = (array) ($cart['coupon_info'] ?? []);

        $this->assertEqualsWithDelta(self::APPLIED, (float) ($cart['total_coupon_price'] ?? 0), 0.005,
            'premise: the server-built cart payload applied 22.00 to this basket. total_coupon_price '
            . 'came out ' . var_export($cart['total_coupon_price'] ?? null, true));

        $this->assertEqualsWithDelta(self::LINE_LEFTOVER, (float) ($nested['coupon_final_amount'] ?? -1), 0.005,
            'premise: and the key THIS ARM READS off that payload is 198.00 — the line\'s price '
            . 'AFTER the coupon, not the coupon. coupon_final_amount came out '
            . var_export($nested['coupon_final_amount'] ?? null, true));

        $order = $this->driveNestedArm($cart);
        $this->assertNotNull($order, 'premise: the handler wrote an order on this arm');

        $this->assertEqualsWithDelta(self::LINE_LEFTOVER, (float) $order->coupon_price, 0.005,
            'GAP-1417, NESTED ARM: orders.coupon_price records 198.00 — a total left to pay — '
            . 'where the server applied 22.00, a divergence of 176.00, and product_price is '
            . 're-based to 376.00 to keep the row reconciling. NOT A LIVE DEFECT: the two reachability '
            . 'cases below measure that no route can reach this arm. If this is red the column '
            . 'has been re-sourced (product_price 376.00 -> 200.00), which is an owner decision. '
            . 'coupon_price came out ' . var_export($order->coupon_price, true));

        $this->assertGreaterThan(0.005,
            abs((float) ($server['amount'] ?? 0) - (float) $order->coupon_price),
            'the nested arm AGREES with the server, which contradicts this file\'s measurement');

        $this->assertRowReconciles($order, 'nested arm');
    }

    /**
     * THE PROOF THAT `coupon_final_amount` IS A PER-LINE LEFTOVER AND NOT A BASKET FIGURE.
     *
     * `cart_list()` fills it from `$final_price`, the local its per-line coupon loop leaves behind.
     * On a second line the applied discount moves and this key does not, which no single-line
     * fixture can show — and it is the difference between "the wrong quantity" and "an arbitrary
     * one".
     */
    public function test_the_nested_arms_figure_does_not_follow_the_basket(): void
    {
        $this->seedCoupon('SRCPCT', 'percentage', self::RATE);

        $second = \App\Models\Product::forceCreate([
            'name' => 'Source second', 'slug' => 'source-second-' . random_int(100000, 999999),
            'price' => 40.00, 'sale_price' => 40.00, 'product_stock' => 500, 'track_stock' => 1,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->ssStore->id, 'created_by' => $this->ssStore->created_by,
            'tax_id' => (string) $this->ssTax->id,
        ]);
        \App\Models\Cart::forceCreate([
            'customer_id' => $this->ssShopper->id, 'product_id' => $second->id,
            'variant_id' => 0, 'qty' => 1, 'price' => 40.00, 'store_id' => $this->ssStore->id,
        ]);
        (new \App\Models\Cart)->flushCache();
        (new \App\Models\Product)->flushCache();

        $cart = $this->serverCartWithCoupon('SRCPCT');
        $nested = (array) ($cart['coupon_info'] ?? []);

        $this->assertEqualsWithDelta(26.40, (float) ($cart['total_coupon_price'] ?? 0), 0.005,
            'premise: a second 40.00 line moves the applied discount from 22.00 to 26.40. '
            . 'total_coupon_price came out ' . var_export($cart['total_coupon_price'] ?? null, true));

        $this->assertEqualsWithDelta(self::LINE_LEFTOVER, (float) ($nested['coupon_final_amount'] ?? -1), 0.005,
            'GAP-1417: the applied discount moved to 26.40 and coupon_final_amount DID NOT MOVE — '
            . 'still 198.00, one line\'s price after its own share. So this key is not the '
            . 'basket\'s discount, not the basket\'s net and not a figure about the order at all. '
            . 'It came out ' . var_export($nested['coupon_final_amount'] ?? null, true));

        $order = $this->driveNestedArm($cart);
        $this->assertNotNull($order, 'premise: the handler wrote an order on this arm');

        $this->assertEqualsWithDelta(self::LINE_LEFTOVER, (float) $order->coupon_price, 0.005,
            'and the order records that per-line leftover as its discount on a two-line basket too');

        $this->assertRowReconciles($order, 'nested arm, two lines');
    }

    /*
    |--------------------------------------------------------------------------
    | REACHABILITY — WHY THE NESTED ARM'S 176.00 IS NOT ON ANY SHIPPED ORDER
    |--------------------------------------------------------------------------
    */

    /**
     * Drive the live checkout and hand back the request the order writer was given.
     *
     * The spy is a subclass of the real service bound into the container, so the real controller
     * builds the request and the real handler still runs — only what it was handed is recorded on
     * the way past.
     *
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function requestHandedToTheWriter(array $extra = []): array
    {
        $spy = new class extends \App\Services\PaymentService {
            /** @var array<int,array<string,mixed>> */
            public static array $handed = [];

            public function getProductStatus($request, $slug, $response)
            {
                self::$handed[] = $request->all();

                return parent::getProductStatus($request, $slug, $response);
            }
        };

        $spy::$handed = [];
        $this->app->instance(\App\Services\PaymentService::class, $spy);

        $this->postTaxedCheckout('cod', $extra);

        $handed = $spy::$handed[0] ?? null;

        $this->assertNotNull($handed,
            'premise: the live route reached the order writer at all, so what it handed it is '
            . 'what this case is about');

        return $handed;
    }

    /**
     * DIRECTION ONE: with a coupon posted, BOTH gates hold it, so the top-level `if` wins and the
     * `elseif` is never evaluated.
     *
     * Two cases and not one, each with its own database: the first checkout consumes the cart, and
     * a second in the same case applies no coupon at all — which is how the sibling
     * `CodAppliedCouponDiscountCoverageTest` mis-read its own charge once.
     */
    public function test_the_live_route_hands_both_coupon_gates_the_same_posted_value(): void
    {
        $this->seedCoupon('SRCPCT', 'percentage', self::RATE);

        $handed = $this->requestHandedToTheWriter(['coupon_code' => 'SRCPCT']);

        $this->assertSame('SRCPCT', $handed['coupon_code'] ?? null,
            'premise: the top-level coupon_code survives to the handler');

        $this->assertSame('SRCPCT', $handed['cartlist']['coupon_code'] ?? null,
            'GAP-1417: prepareFinalRequestData() replaced cartlist with the SERVER-built payload, '
            . 'and cart_list() copies the posted coupon_code into it verbatim — so the elseif\'s '
            . 'gate holds the SAME value the preceding if tested. With a coupon posted the '
            . 'top-level arm fires and the nested one cannot. cartlist.coupon_code came out '
            . var_export($handed['cartlist']['coupon_code'] ?? null, true));
    }

    /** DIRECTION TWO, and the one that makes the arm unreachable rather than merely rare. */
    public function test_a_coupon_less_checkout_shuts_both_coupon_gates_together(): void
    {
        $handed = $this->requestHandedToTheWriter();

        $this->assertEmpty($handed['coupon_code'] ?? null,
            'premise: no coupon was posted, so the top-level gate is shut');

        $this->assertArrayHasKey('cartlist', $handed,
            'premise: the handler was still handed a server-built cartlist, so the nested gate '
            . 'was readable at all');

        $this->assertEmpty($handed['cartlist']['coupon_code'] ?? null,
            'GAP-1417: and the nested gate is shut by the SAME absence, which is what makes the '
            . 'nested arm unreachable rather than merely rare. If this is red, something now '
            . 'fills cartlist.coupon_code independently of the posted one and the nested arm\'s '
            . 'measured 176.00 divergence has become live. cartlist.coupon_code came out '
            . var_export($handed['cartlist']['coupon_code'] ?? null, true));
    }

    /**
     * THE SECOND, INDEPENDENT REASON THE NESTED ARM'S INNER BRANCH CANNOT FIRE FOR A GUEST:
     * `Cart::cart_list_cookie()` publishes no `coupon_info` key at all, so `$coupon_info` is null
     * and control falls to the sibling `else`, which prices the coupon with `apply_coupon()`
     * itself. Measured as a KEY SET rather than a value, which is the question.
     */
    public function test_the_guest_cart_builder_publishes_no_coupon_info_at_all(): void
    {
        $this->seedCoupon('SRCPCT', 'percentage', self::RATE);

        $payload = json_decode(json_encode(\App\Models\Cart::cart_list_cookie([
            'coupon_code' => 'SRCPCT',
            'slug' => $this->ssStore->slug,
            'cart' => json_encode([[
                'product_id' => $this->ssProduct->id, 'variant_id' => 0,
                'qty' => $this->ssQty, 'price' => $this->ssUnit,
            ]]),
        ], $this->ssStore->id)), true);

        $data = (array) ($payload['data'] ?? $payload);

        $this->assertArrayHasKey('coupon_code', $data,
            'premise: the guest builder does publish the coupon CODE, so the key set this case '
            . 'reads is the real one');

        $this->assertArrayNotHasKey('coupon_info', $data,
            'GAP-1417: the guest cart builder publishes no coupon_info, so the nested arm\'s inner '
            . 'branch cannot fire for a guest and its apply_coupon() sibling runs instead. If this '
            . 'is red the guest path now carries that array and the nested arm has a second way in.');
    }
}
