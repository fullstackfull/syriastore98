<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `P01-C2`, THE PERCENTAGE RESIDUAL — A PERCENTAGE COUPON PRINTED THE RATE WHERE THE MONEY GOES.
 * =================================================================================================
 *
 * `PrintedCouponIsTheChargedCouponTest` closed the forged-figure half of `P01-C2` and proved the
 * requirement on a **flat** coupon. A flat coupon hides this defect perfectly, because its
 * configured number and the money it takes off are the same number — so "printed equals charged"
 * is satisfied by writing either one.
 *
 * ON A PERCENTAGE COUPON THEY ARE NOT THE SAME NUMBER, AND THE WEB CHECKOUT WROTE THE WRONG ONE.
 * Measured on this fixture (2 x 100.00 at 10% tax with 25.00 carriage, a 10% coupon) through
 * `POST {slug}/process-order` -> `POST {slug}/order-khalti`, before the fix:
 *
 *     orders.coupon_price                            22.00   <- the money really taken off
 *     order_coupon_details.coupon_discount_amount    10.00   <- the RATE, in the money column
 *     order_coupon_details.coupon_final_amount        0.00   <- and the total left to pay, absent
 *     user_coupons.amount                            10.00   <- the redemption every cap counts
 *     Order::order_detail() coupon_info              {"discount_string":"-10% for all products",
 *                                                     "discount_string2":"( -0 USD)",
 *                                                     "discount_amount":"10.00","price":"0.00"}
 *
 * So the merchant's order screen, the invoice and the shipped Flutter app were all told that a
 * coupon which took 22.00 off had taken **nothing** off, with a bare `10.00` beside it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CHANGE FIXES AND WHAT IT DELIBERATELY LEAVES ALONE — READ THIS BEFORE THE CASES
 * -------------------------------------------------------------------------------------------------
 * A FIRST ATTEMPT OVERRODE `coupon_info.coupon_discount_amount` IN
 * `PaymentController::processCoupon()` — the one chokepoint every web gateway return reads — so
 * that the money reached the stored row through the existing writers. An independent financial
 * review refused it, and it was right to: that key is not read only by the writers.
 *
 *   - `PaymentService::getProductStatus():2865` and `NMIPayController:563` read it **as
 *     `$coupon_price` itself**, which `PartialPaymentsController::ManageDeposit()` then subtracts
 *     from a DEPOSIT (`$deposit_price -= $coupon_price`). On this fixture the deposit charged on a
 *     cod / bank-transfer partial-payment checkout would have fallen by 12.00. **A change to what
 *     a shopper is charged is an owner escalation, not something to land inside a "record the
 *     right figure" fix** — and it is now a named finding rather than a side effect.
 *   - `PaymentController:5071` and `PaiementProPaymentController:1264` put
 *     `coupon_final_amount` into `user_coupons.amount`, so filling that key would have written the
 *     post-coupon SUBTOTAL (~198.00) into a money column where the discount belongs.
 *   - seventeen display sites build `'-' . coupon_discount_amount` and append `'%'`, two of them
 *     inside `whatsapp()`, i.e. in a message a customer reads. They print `-10%` today, which is
 *     TRUE; the override would have made them print `-22%`.
 *
 * So the figure is carried in a column of its own instead, which is what `GAP-1401` added it for:
 * `order_coupon_details.applied_discount_amount`, server-derived, absent from `$fillable` and from
 * every `forceFill()`, and NULL when no writer established it. Nothing that reads
 * `coupon_info`, `coupon_discount_amount`, `coupon_final_amount`, `user_coupons.amount` or any of
 * the seventeen strings changes at all. STILL OPEN AND NOT CLAIMED HERE: `coupon_final_amount` is
 * written as 0.00 on this path (so `coupon_info['price']` reads 0.00), `user_coupons.amount`
 * records the rate, and the seventeen immediate payloads still label money with `%` on the API
 * writer's rows. Each is a writer defect with its own next step; none is fixed by this change.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE IT CAME FROM, AND WHY NOTHING CHANGES IN `apply_coupon()`
 * -------------------------------------------------------------------------------------------------
 * `Api\ApiController::apply_coupon()` answers `coupon_info.coupon_discount_amount` as the coupon's
 * **configured** number for every type but `fixed product discount` — its own docblock says so in
 * terms: *"the PERCENT for a percentage coupon. A 10% coupon on a 300.00 basket reports 10, having
 * taken off 30."* The money is a different key, `amount`. `PaymentController::processCoupon()` took
 * the money for the CHARGE (`$coupon_price = $apply_coupon['amount']`) and then passed
 * `coupon_info` through untouched, so every web gateway return wrote the rate into the money
 * column.
 *
 * `apply_coupon()` IS A PUBLIC ENDPOINT THE FLUTTER AND LYNOMIA CLIENTS CALL, so its response shape
 * is not changed here. Each gateway return has ALREADY re-derived the money for its own charge, as
 * `$coupon_price = $apply_coupon['amount']` from its own `apply_coupon()` call — thirteen of the
 * seventeen writers sit in such a method — so the figure did not have to be derived anywhere. It
 * had to be CARRIED, and it now is, in `$ssAppliedCouponDiscount`.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE CONVENTION THIS ALIGNS WITH IS NOT INVENTED HERE
 * -------------------------------------------------------------------------------------------------
 * `App\Services\CouponRedemptionRecorder` — the API checkout's writer — already writes the MONEY
 * into `coupon_discount_amount` (*"FROM THE SERVER'S ARITHMETIC: what it actually took off"*) and
 * the configured value into `coupon_discount_number`. `App\Support\Metrics\CouponRedemption` and
 * `Metric::MONEY_COLUMNS` both sum `coupon_discount_amount` as money. So the money convention was
 * already the authoritative one and the web writers were the outlier.
 *
 * WHICH MEANS `Order::order_detail()` WAS WRONG FOR *BOTH* PATHS, in opposite directions, and that
 * is fixed with it: its percentage arm derived the money as
 * `coupon_final_amount * coupon_discount_amount / 100` and printed the RATE from
 * `coupon_discount_amount`. On a web-written row that produced `-10%` and `-0`; on an API-written
 * row it produced `-22%` and `198 * 22 / 100`. It now prints the rate from
 * `coupon_discount_number` — a rate under BOTH conventions — and the money from
 * `AppliedCouponDiscount::capFor()`, falling back to `coupon_discount_amount` when no writer
 * established it, which is today's printed value byte for byte on every historical row.
 *
 * That the two columns mean those two things is not asserted here for the first time:
 * `2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details`'s own docblock already
 * says `coupon_discount_number` is *"a RATE, not money"* and `coupon_discount_amount` is *"nearly
 * right"* money. This change makes the web writers and the reader agree with that.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE TWIN OF THE READER IS VENDORED AND IS DELIBERATELY NOT FIXED
 * -------------------------------------------------------------------------------------------------
 * `packages/workdo/AuctionProduct/.../AuctionProductOrder.php` carries a verbatim copy of the old
 * block, `coupon_final_amount * coupon_discount_amount / 100` included. It is NOT changed: editing
 * vendored `packages/workdo/` is forbidden by the project's standing rules (first-party
 * `LynomiaChat` excepted), and silently patching a vendor file to make a figure agree is the
 * shortcut those rules exist to prevent. It is recorded rather than left unstated, with its
 * reachability: `AuctionProduct` is a DYNAMIC addon — `PackageServiceProvider::register()`'s
 * `$staticAddons` is only `['LandingPage', 'LynomiaChat']` — so the twin renders only in an
 * installation that has activated the Auction Product module, and only for auction orders.
 */
class PercentageCouponPrintedFigureTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /**
     * The basket is 2 x 100.00, so the coupon base is 220.00 once the 10% tax is on it and the
     * server's 10% coupon takes 22.00 off. 22.00 and 10.00 are both unmistakable and they are
     * DIFFERENT, which is the whole reason this file exists beside the flat one.
     */
    private const CHARGED = 22.0;

    private const RATE = 10.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();
    }

    /**
     * A GENUINE, APPLICABLE 10% COUPON.
     *
     * `coupon_expiry_date` is load-bearing for the same reason the flat file records: `apply_coupon()`
     * refuses an empty expiry as EXPIRED rather than as "no expiry", and a fixture that left it NULL
     * has its coupon declined — which would make every assertion below vacuous.
     */
    private function seedPercentageCoupon(): int
    {
        $id = (int) DB::table('coupons')->insertGetId([
            'coupon_name' => 'C2 Percent', 'coupon_code' => 'C2PCT', 'coupon_type' => 'percentage',
            'discount_amount' => self::RATE, 'coupon_limit' => 0, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Coupon)->flushCache();

        return $id;
    }

    /**
     * A KHALTI VERIFIER THAT CONFIRMS, so the return reaches the order writer at all.
     *
     * `D-13` moved the verification above the cart read, so a return that binds no verifier stops
     * at the payment and every assertion below would be vacuous. No packet leaves either way:
     * `Tests\Support\Security\StrayOutboundCall` refuses every raw transfer, and the double exists
     * to REACH the writer rather than to suppress egress.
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
                return ['status_code' => 200, 'data' => ['idx' => 'c2-percentage-double']];
            }
        });
    }

    /** @return object{order: object, printed: ?object, redeemed: ?object} */
    private function checkoutWithTheCoupon(): object
    {
        $this->bindConfirmingKhalti();
        $this->seedPercentageCoupon();

        $this->postTaxedCheckout('khalti', ['coupon_code' => 'C2PCT']);

        $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/order-khalti', [
            'token' => 'c2-percentage-' . uniqid(),
            'amount' => 20000,
        ]);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order,
            'premise: the Khalti return wrote no order, so every comparison below is vacuous');

        $this->assertSame(self::CHARGED, (float) ($order->coupon_price ?? 0),
            'premise: the server must have granted the 10% coupon and charged ' . self::CHARGED
            . ' less. If this is 0 the coupon was declined and this file proves nothing; if it is '
            . self::RATE . ' the CHARGE itself has taken the rate, which is a different and worse '
            . 'defect than the one under test.');

        return (object) [
            'order' => $order,
            'printed' => DB::table('order_coupon_details')->where('order_id', $order->id)->first(),
            'redeemed' => DB::table('user_coupons')->where('order_id', $order->id)->first(),
        ];
    }

    public function test_the_applied_discount_is_recorded_as_the_money_that_was_charged(): void
    {
        $f = $this->checkoutWithTheCoupon();

        $this->assertNotNull($f->printed,
            'a granted coupon must be printed at all, or no report, invoice or redemption cap can '
            . 'see it');

        $this->assertNotNull($f->printed->applied_discount_amount,
            'THE ORDER RECORDS NO APPLIED DISCOUNT AT ALL. `orders.coupon_price` is ' . self::CHARGED
            . ' and `order_coupon_details.applied_discount_amount` is NULL, so nothing in this '
            . 'record says what the coupon took off: `coupon_discount_amount` holds the RATE on '
            . 'this path, `coupon_final_amount` is 0.00, and `AppliedCouponDiscount::capFor()` '
            . 'reads NULL as "not established" and caps no refund.');

        $this->assertSame(self::CHARGED, (float) $f->printed->applied_discount_amount,
            'and it must be the money, not the rate: ' . self::CHARGED . ' was charged and '
            . $f->printed->applied_discount_amount . ' was recorded');

        $this->assertSame(self::CHARGED,
            \App\Support\Commerce\AppliedCouponDiscount::capFor(
                \App\Models\OrderCouponDetail::find($f->printed->id)
            ),
            'and it must reach the one reader of it, which is what caps a refund entitlement');
    }

    /**
     * THE RATE IS NOT LOST, AND THE MONEY COLUMN IS DELIBERATELY NOT TOUCHED.
     *
     * This case states the convention this path really writes, as a measurement rather than as an
     * endorsement: `coupon_discount_number` and `coupon_discount_amount` BOTH hold the configured
     * 10 here. The second of those is the one `Metric::MONEY_COLUMNS` sums as money, and it is
     * wrong — but four other readers of the same figure make correcting it a charge change and a
     * record change, named in this file's docblock. Asserting it here means a later change that
     * does correct it has to come past this case and restate the claim, instead of moving a money
     * column with nothing noticing.
     */
    public function test_the_rate_is_recorded_in_the_number_column_and_the_money_column_still_holds_it_too(): void
    {
        $f = $this->checkoutWithTheCoupon();

        $this->assertSame(self::RATE, (float) $f->printed->coupon_discount_number,
            '`coupon_discount_number` is the coupon\'s configured value — 10 for a 10% coupon — '
            . 'and it is what the screen prints the PERCENTAGE from');

        $this->assertSame('percentage', (string) $f->printed->coupon_discount_type);

        $this->assertSame(self::RATE, (float) $f->printed->coupon_discount_amount,
            'MEASURED, NOT WANTED: this column still receives `apply_coupon()`\'s configured '
            . 'number on the web path. It is read as `$coupon_price` by `PaymentService` and '
            . '`NMIPayController` — and so by `PartialPaymentsController::ManageDeposit()`, which '
            . 'subtracts it from a DEPOSIT — so changing it moves a charge and is an owner '
            . 'escalation. If this case fails, that escalation is what the change needs.');
    }

    /**
     * AND THE TOTAL LEFT TO PAY, which was 0.00 and is why the order screen's "price" row read zero.
     *
     * `coupon_final_amount` was written from `$coupon_data['coupon_final_amount']` — a cart key this
     * path does not set — so every web order recorded 0.00 and `coupon_info['price']` printed it.
     * It now takes `$apply_coupon['final_price']`, the same quantity
     * `Services\CouponRedemptionRecorder` is passed on the API checkout, so the two checkouts agree
     * about what this column means.
     *
     * **THE CHECK THIS CASE DEMANDED BEFORE IT COULD CHANGE HAS BEEN DONE.** It previously asserted
     * 0.00 as a tripwire, and said: *"if this is no longer 0.00 the writer was changed: check
     * `user_coupons.amount` at `PaymentController::getProductStatus()` and
     * `PaiementProPaymentController`, which read this very key, before believing the change is
     * safe."* Those two sites read `$coupon_data['coupon_final_amount']` — the REQUEST/stored-state
     * key, not this column — so filling the column cannot reach them; and since `P01-C2`'s
     * redemption fix they take the server-derived discount whenever one was established, so the
     * fallback is only live on paths that establish neither figure. Nothing writes the post-coupon
     * subtotal into a discount column.
     *
     * Asserted as a RANGE and against the stored row rather than as a hand-computed constant: the
     * exact post-coupon figure depends on the carriage and tax arithmetic this fixture prices, and
     * pinning it would make this case fail on an unrelated shipping change. What it may not be is
     * zero, which is the defect, and it must not be the DISCOUNT either — a subtotal and a discount
     * in the same column is how the first attempt at `P01-C2` went wrong.
     */
    public function test_the_total_left_to_pay_is_recorded(): void
    {
        $f = $this->checkoutWithTheCoupon();

        $this->assertGreaterThan(0.0, (float) $f->printed->coupon_final_amount,
            '`coupon_final_amount` is the total the coupon left to pay and it was written as 0.00 '
            . 'from a cart key this path does not set, so the order screen\'s "price" row read '
            . '0.00 for every web order');

        $this->assertGreaterThan(self::CHARGED, (float) $f->printed->coupon_final_amount,
            'and it must be a TOTAL, not the discount: ' . self::CHARGED . ' here would mean the '
            . 'discount had been written into the column that holds what is left to pay');

        $info = \App\Models\Order::order_detail($f->order->id)['coupon_info'] ?? null;

        $this->assertSame(SetNumber((float) $f->printed->coupon_final_amount), $info['price'],
            'and the order screen\'s "price" row is that column, which is the reader this fixes');
    }

    /**
     * THE REDEMPTION ROW, which is what every coupon limit and per-user cap counts.
     *
     * `user_coupons.amount` took `$coupon_data['coupon_discount_amount']` at fifteen of the
     * seventeen writers and `['coupon_final_amount']` at the other two, so on the unflagged arm it
     * recorded the RATE — 10.00 against 22.00 given away. Nothing in `app/` SUMS that column
     * (every coupon cap is a `count()`: `Coupon::usesByCustomer`, `UsesCouponCount`,
     * `PerUsesCouponCount`), so no cap and no charge moves when it becomes the money; what changes
     * is that `Api\DashboardController`'s coupon-redemption list, which returns these rows whole,
     * stops understating every redemption it reports.
     *
     * It takes the same server-derived figure as the `order_coupon_details` writer beside it, and
     * falls back to today's expression when none was established — so the cod path, where nothing
     * is established, keeps exactly the figure it has.
     */
    public function test_the_redemption_records_the_money_that_was_given(): void
    {
        $f = $this->checkoutWithTheCoupon();

        $this->assertNotNull($f->redeemed, 'premise: the redemption row exists');

        $this->assertSame(self::CHARGED, (float) $f->redeemed->amount,
            '`user_coupons.amount` recorded ' . $f->redeemed->amount . ' against a discount of '
            . self::CHARGED . ', so every report built on this table understates what the store '
            . 'gave away by the difference between a rate and the money it came to');
    }

    /**
     * AND THE PAYLOAD A HUMAN AND THE SHIPPED FLUTTER APP ACTUALLY READ.
     *
     * `Order::order_detail()` is the SAME method behind the merchant's order screen and the order
     * detail the admin app renders, so this is the assertion that says the figures reach a person.
     */
    public function test_the_order_detail_payload_states_the_rate_and_the_money(): void
    {
        $f = $this->checkoutWithTheCoupon();

        $info = \App\Models\Order::order_detail($f->order->id)['coupon_info'] ?? null;

        $this->assertNotNull($info, 'premise: the order detail payload carries the coupon');

        $this->assertSame('C2PCT', $info['code']);

        /*
         * THE EXPECTED STRINGS ARE BUILT FROM THE STORED ROW, NOT HAND-FORMATTED. The first draft
         * wrote `SetNumber(10)` -- "10.00" -- and failed against a perfectly correct "-10%",
         * because these two strings are built by raw concatenation of a float column. Formatting is
         * this method's business and not this case's; what the case is about is WHICH COLUMN each
         * figure comes from, so each expectation is that column's own value.
         */
        $this->assertStringContainsString(
            '-' . $f->printed->coupon_discount_number . '%',
            (string) $info['discount_string'],
            'the percentage must be the coupon\'s RATE, from `coupon_discount_number`. Printed: '
            . $info['discount_string']
        );

        $this->assertStringContainsString(
            '-' . $f->printed->applied_discount_amount . ' ',
            (string) $info['discount_string2'],
            'and the money beside it must be what was really taken off -- the applied discount -- '
            . 'not a figure derived by dividing one of these columns by 100, which printed '
            . '"( -0 USD)" here. Printed: ' . $info['discount_string2']
        );

        $this->assertSame(SetNumber(self::CHARGED), $info['discount_amount'],
            '`discount_amount` is read as money by clients');
    }
}
