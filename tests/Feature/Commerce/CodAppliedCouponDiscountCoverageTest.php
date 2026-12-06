<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `GAP-1401` — THE CASH-ON-DELIVERY CHECKOUT RECORDS NO APPLIED DISCOUNT, AND THAT IS MEASURED HERE
 * RATHER THAN ARGUED FROM THE BRANCH STRUCTURE.
 * =================================================================================================
 *
 * When `applied_discount_amount` was carried to the gateway writers (`P01-C2`, 2026-12-05), four of
 * the seventeen were left on the NULL path ON PURPOSE: `PaymentService::getProductStatus()` and
 * `NMIPayController` assign `$coupon_price` from `$requests_data['coupon_info']['coupon_discount_amount']`
 * on the branch where a `coupon_info` is already present, which is a figure a caller can post
 * (`GAP-413`), and a refund ceiling must not read one. `$ssAppliedCouponDiscount` is therefore
 * assigned only in the sibling `else`, beside that handler's own `apply_coupon()` call.
 *
 * AN INDEPENDENT REVIEW THEN POINTED OUT THE CONSEQUENCE THE CHANGE HAD NOT STATED: on the
 * canonical web checkout that sibling `else` is **unreachable**, because
 * `PaymentController::processOrder()` calls `processCoupon()` first and merges its `coupon_info`
 * into the request before `PaymentService::process()` ever runs. So the four writers do not merely
 * *sometimes* leave the column NULL — on the live route they **always** do, and cash on delivery is
 * the most ordinary web order there is.
 *
 * THIS FILE IS THE MEASUREMENT, in the direction the review called "probable", AND IT FOUND MORE
 * THAN THE REVIEW ASKED FOR. Measured on this tree, same fixture, through
 * `POST {slug}/process-order` with `payment_type=cod`:
 *
 *     no coupon      final_price 245.00   product_price 200.00   tax 20.00   coupon_price  0.00
 *     10% coupon     final_price 223.00   product_price 190.00   tax 18.00   coupon_price 10.00
 *                    order_coupon_details  number 10.00  amount 10.00  final_amount 0.00  applied NULL
 *                    user_coupons.amount   10.00
 *
 * **THE CHARGE IS CORRECT**: 245.00 - 223.00 = 22.00, the money a 10% coupon takes off a 220.00
 * base, and it gets there through the cart's own allocator (which also re-prices the tax, 18.00
 * rather than 20.00). That is worth stating as plainly as the defect, because the first draft of
 * this file asserted `coupon_price == 22.00` as a PREMISE and its failure read exactly like a
 * 12.00 overcharge on the most ordinary web order there is. It is not one.
 *
 * WHAT IS WRONG IS THE RECORD, FOUR TIMES OVER, ON AN ORDER THAT WAS CHARGED RIGHT: `coupon_price`
 * 10.00, `coupon_discount_amount` 10.00, `user_coupons.amount` 10.00 and `coupon_final_amount`
 * 0.00, against 22.00 actually taken off — and `applied_discount_amount` NULL, so
 * `AppliedCouponDiscount::capFor()` caps nothing here and `Order::order_detail()` falls back to
 * `coupon_discount_amount` for the money it prints. A merchant's order screen and the shipped
 * Flutter admin app are told this coupon gave 10.00.
 *
 * WHY IT IS PINNED RATHER THAN FIXED HERE. The figure cannot simply be read from the merged state:
 * that state is `$request->all()`, and on `PaymentController::whatsapp()`'s no-stored-state branch
 * it is the caller's own array with nothing merged over it — which is why `processCoupon()`
 * deliberately carries nothing out (see the note in that method). Establishing it on this path
 * means deriving it inside `PaymentService::getProductStatus()` from a server-priced figure, which
 * is its own slice of work on a money record. When that lands, THIS FILE GOES RED, and its failure
 * message says so.
 */
class CodAppliedCouponDiscountCoverageTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    private const RATE = 10.0;

    /** 2 x 100.00 at 10% tax = a 220.00 coupon base, so a 10% coupon takes 22.00 off. */
    private const MONEY = 22.0;

    /** The same basket with no coupon, pinned so the drop below is a measurement and not a guess. */
    private const CHARGED_WITHOUT_COUPON = 245.0;

    private const CHARGED_WITH_COUPON = 223.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();
    }

    /** @return object{order: object, printed: ?object} */
    private function codCheckoutWithACoupon(): object
    {
        DB::table('coupons')->insert([
            'coupon_name' => 'COD Percent', 'coupon_code' => 'CODPCT', 'coupon_type' => 'percentage',
            'discount_amount' => self::RATE, 'coupon_limit' => 0, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Coupon)->flushCache();

        $this->postTaxedCheckout('cod', ['coupon_code' => 'CODPCT']);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order,
            'premise: the cash-on-delivery checkout wrote no order at all, so nothing below is '
            . 'about the applied-discount column');

        return (object) [
            'order' => $order,
            'printed' => DB::table('order_coupon_details')->where('order_id', $order->id)->first(),
        ];
    }

    /**
     * THE BASELINE, IN ITS OWN CASE because each case gets a fresh database.
     *
     * The drop asserted below is `CHARGED_WITHOUT_COUPON - CHARGED_WITH_COUPON`, and a fixture
     * change that moved either figure would otherwise turn a real finding into a stale arithmetic
     * claim. Two checkouts cannot be driven inside one case: the first consumes the cart, and the
     * second then applies no coupon at all — measured, and it is how the first draft of this file
     * mis-read the charge.
     */
    public function test_premise_the_same_basket_without_a_coupon_is_charged_the_declared_baseline(): void
    {
        $this->postTaxedCheckout('cod');

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order, 'premise: the cash-on-delivery checkout wrote an order');

        $this->assertSame(self::CHARGED_WITHOUT_COUPON, (float) $order->final_price,
            'the no-coupon baseline for this fixture moved, so the 22.00 drop the next case '
            . 'measures is no longer this basket\'s arithmetic. Re-measure both figures before '
            . 'believing anything else in this file.');
    }

    /**
     * THE CHARGE IS RIGHT, AND TWO COLUMNS STILL RECORD THE RATE BESIDE IT.
     *
     * This case read *"every record of it states the rate"* when the cod path established nothing.
     * Three of those records now hold the money -- `applied_discount_amount`,
     * `coupon_final_amount` and `user_coupons.amount`, each in its own case or asserted below --
     * and the two that remain are pinned here rather than corrected, because other readers depend
     * on them: `orders.coupon_price` keeps the configured number by `P4-F135`, and
     * `order_coupon_details.coupon_discount_amount` is request-written on this branch (`GAP-413`),
     * which is why `AppliedCouponDiscount` exists instead of a correction to it.
     */
    public function test_the_cod_charge_is_correct_while_two_columns_still_state_the_rate(): void
    {
        $f = $this->codCheckoutWithACoupon();

        $this->assertSame(self::CHARGED_WITH_COUPON, (float) $f->order->final_price,
            'the charge itself must be right: ' . self::CHARGED_WITHOUT_COUPON . ' without the '
            . 'coupon and ' . self::CHARGED_WITH_COUPON . ' with it, i.e. ' . self::MONEY
            . ' really taken off, through the cart allocator rather than through `$coupon_price`');

        $this->assertNotNull($f->printed,
            'premise: and it must be recorded, or there is no row to carry the applied figure');

        $this->assertSame(self::RATE, (float) $f->order->coupon_price,
            'MEASURED, AND AS OF 2026-12-06 WANTED. `orders.coupon_price` is the LINE-LEVEL '
            . 'COMPONENT of the recorded total, not the applied discount: owner decision `P4-F120` '
            . 'is to leave these three columns alone, because `product_price` and `tax_price` have '
            . 'already absorbed the rest of the discount. THE NAMED ARITHMETIC, which this message '
            . 'carried as the vague "other readers depend on it" until that decision: on this '
            . 'basket product_price is 190.00, tax_price 18.00, delivery_price 25.00 and this '
            . 'column ' . self::RATE . ', and 190 + 18 + 25 - 10 = ' . self::CHARGED_WITH_COUPON
            . ' — the row reconciles. Writing the applied ' . self::MONEY . ' here instead gives '
            . '190 + 18 + 25 - 22 = 211.00 against a charged ' . self::CHARGED_WITH_COUPON . ', so '
            . 'the "fix" would create the symptom. The two named readers of the pair are '
            . '`OrderFinancialService::createForOrder()` (merchandise = product_price - '
            . 'coupon_price = 180.00; it would read 168.00 and understate gross profit by 12.00) '
            . 'and `RefundIntegrityService::howTheTaxWasCharged()` (whose `$excess === $coupon` match '
            . 'would stop holding and report `charge_does_not_decompose`). The authoritative '
            . 'applied figure is `AppliedCouponDiscount::capFor()`, asserted below. Pinned in both '
            . 'directions by `CouponedOrderRecordReconcilesTest`.');

        $this->assertSame(self::RATE, (float) $f->printed->coupon_discount_amount,
            'and so does `order_coupon_details.coupon_discount_amount`, which `Metric::MONEY_COLUMNS` '
            . 'sums as money');

        $redeemed = DB::table('user_coupons')->where('order_id', $f->order->id)->first();

        $this->assertNotNull($redeemed, 'premise: the redemption row exists');

        $this->assertSame(self::MONEY, (float) $redeemed->amount,
            'AND THE REDEMPTION RECORDS THE MONEY, which it did not when this file was written: '
            . 'the rate was recorded there, under-counting every spend cap built on that table by '
            . 'the difference between a rate and the money it came to. `fb6177996` keyed that '
            . 'writer on the applied figure, so establishing the figure on this path carried the '
            . 'correction here with it -- which is the reason to key a writer on a derived value '
            . 'rather than to sweep seventeen call sites a second time.');
    }

    /**
     * AND NOW IT IS ESTABLISHED, FROM THE SERVER'S OWN CART PAYLOAD.
     *
     * This case replaces the tripwire that stood here and asserted NULL. Its instruction was to
     * check the PROVENANCE before believing a figure in this column, because a caller-supplied one
     * lowers a cap and a lower cap withholds less from a refund. The provenance is the whole point
     * of the assertions below, so they are written as three separate claims:
     *
     *   1. the column holds the MONEY (22.00), not the configured rate;
     *   2. it DIFFERS from every figure a caller posted -- `coupon_info.coupon_discount_amount`
     *      arrives as 10.00 and is what `orders.coupon_price` records, so a writer that echoed
     *      the request would read 10.00 here and this assertion would fail;
     *   3. `capFor()` agrees, which is the reader the refund arithmetic actually goes through.
     *
     * Where the figure comes from, measured: `cart_list()` (and `Cart::cart_list_cookie()` for a
     * guest) looks the coupon code up against `coupons` with a `store_id` predicate and prices it
     * with `CouponBasketAllocator` over the basket IT priced, publishing the result as
     * `total_coupon_price`. That is the same figure the charge reflects -- 245.00 - 223.00 -- so
     * the cap can never exceed what the order really lost, which is the one direction
     * `GAP-1401`'s authorisation cares about. The only caller-controlled input is the coupon CODE,
     * which is the shopper's to choose.
     */
    public function test_the_cod_checkout_records_the_money_the_cart_really_took_off(): void
    {
        $f = $this->codCheckoutWithACoupon();

        $this->assertSame(self::MONEY, (float) $f->printed->applied_discount_amount,
            'the cash-on-delivery writer must establish what the cart really took off ('
            . self::MONEY . '), which is the difference between the two charges this file pins');

        $this->assertNotSame(self::RATE, (float) $f->printed->applied_discount_amount,
            'AND IT MUST NOT BE THE POSTED FIGURE. `coupon_info.coupon_discount_amount` arrives '
            . 'from the request as ' . self::RATE . ' on this branch (`GAP-413`), and that is what '
            . '`orders.coupon_price` records. A writer that echoed it would satisfy the assertion '
            . 'above only by coincidence on a fixture where the two agree -- here they differ by '
            . '12.00, which is why this fixture is the one to measure on.');

        $this->assertSame(self::MONEY,
            \App\Support\Commerce\AppliedCouponDiscount::capFor(
                \App\Models\OrderCouponDetail::find($f->printed->id)
            ),
            'and the reader the refund arithmetic goes through must agree, since a cap this method '
            . 'returns as null leaves the configured value in place'
        );
    }

    /**
     * AND THE TOTAL THE COUPON LEFT TO PAY, from the same payload and for the same reason.
     *
     * `coupon_final_amount` was 0.00 on every cash-on-delivery order, so the order screen's own
     * "price" row read zero -- the web twin of what `4a83725fb` closed for the seventeen gateway
     * writers, which take it from `apply_coupon()`'s `final_price`. The cart payload's
     * `final_price` is the same quantity (measured: both 220.00 on this fixture), so this path
     * records the same thing the gateway paths do rather than a second definition of it.
     *
     * ONE BRITTLENESS TO KNOW BEFORE RE-FIXTURING THIS FILE, from an independent review of the
     * change: the two cart builders publish that figure differently —
     * `Api\ApiController::cart_list()` sets `total_coupon_price` RAW while
     * `Cart::cart_list_cookie()` publishes `SetNumber($coupon_price)`. So on the signed-in arm the
     * figure can carry float residue, and the identity below subtracts a raw value from a rounded
     * one under `assertSame`. It is exact on this fixture (two equal lines, a round rate), and
     * immaterial to the cap either way — but a fixture whose per-line coupon shares do not
     * terminate in binary could fail this case for a reason that has nothing to do with the
     * requirement. Round both sides if that happens; do not loosen the identity into an
     * `assertGreaterThan`, which is what would hide a real regression here.
     */
    public function test_the_cod_checkout_records_the_total_the_coupon_left_to_pay(): void
    {
        $f = $this->codCheckoutWithACoupon();

        $left = (float) $f->printed->coupon_final_amount;

        $this->assertGreaterThan(0.0, $left,
            'a recorded coupon must say what it left to pay, or the order screen prints 0.00 as '
            . 'the coupon row\'s price');

        $this->assertSame(
            (float) $f->order->final_price - (float) $f->order->delivery_price,
            $left,
            'AND IT IS THE GATEWAY WRITERS\' OWN DEFINITION, not a second one: `apply_coupon()` '
            . 'publishes `final_price` as the cart\'s `final_price` LESS `total_coupon_price`, and '
            . 'the cart\'s figure carries the tax band -- so what is left to pay is the order\'s '
            . 'own total less carriage, 223.00 - 25.00 = 198.00 here. Asserted as an identity '
            . 'rather than against a constant, because a fixture change would otherwise turn this '
            . 'into a stale arithmetic claim; the first draft of the implementation recorded the '
            . 'cart\'s raw 220.00 instead and this assertion is what refused it.'
        );
    }

    /**
     * AND THE CONSEQUENCE A PERSON SEES: the money printed on a cod order is still the RATE.
     *
     * It was the RATE until the applied figure was established here: `Order::order_detail()` reads
     * `AppliedCouponDiscount::capFor()` and falls back to `coupon_discount_amount`, which on the
     * web writers holds `apply_coupon()`'s configured number -- so 10.00 was printed as the money
     * for a coupon that took 22.00 off, on the most ordinary web order there is. The fallback is
     * still in place for the historical rows the authorisation preserves; this case measures that
     * a NEW cod order no longer needs it.
     */
    public function test_the_printed_money_on_a_cod_order_is_the_money(): void
    {
        $f = $this->codCheckoutWithACoupon();

        $info = \App\Models\Order::order_detail($f->order->id)['coupon_info'] ?? null;

        $this->assertNotNull($info, 'premise: the order detail payload carries the coupon');

        $this->assertSame(SetNumber(self::MONEY), $info['discount_amount'],
            'the person reading their order must see the ' . self::MONEY . ' the coupon took off, '
            . 'not the ' . self::RATE . ' it was configured as. This is the one assertion in this '
            . 'file a shopper would notice.'
        );

        $this->assertStringContainsString('-' . $f->printed->coupon_discount_number . '%',
            (string) $info['discount_string'],
            'the percentage half is already correct here, because it comes from the column that '
            . 'holds the rate rather than from the one that holds the money');
    }
}
