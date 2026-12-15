<?php

namespace Tests\Feature\Marketing;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Product;
use App\Support\Commerce\CouponSpendRule;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-006` — THE REDEEMED POINTS ARE SPENDABLE, PROVED THROUGH THE CHECKOUT THAT EXISTS.
 *
 * `LoyaltyProgramme::redeemFor()` turns a points balance into a single-use `Coupon` row, and its
 * docblock makes a strong claim about why that is the right shape:
 *
 *   > `minimum_spend` CARRIES THE MERCHANT'S MAXIMUM-SHARE RULE, which is what keeps this out of
 *   > the pricing path altogether … the existing checkout refuses it on a smaller basket without
 *   > one line of pricing code changing.
 *
 * THAT CLAIM IS ABOUT CODE THIS SLICE DID NOT WRITE, so until something drove it, it was an
 * argument rather than a measurement. Every loyalty test in this directory stops at the `coupons`
 * row. A row is not money: a coupon the storefront refuses is a shopper's points destroyed, and it
 * would look perfect in every test that reads the table.
 *
 * So this file drives the real path -- `POST {slug}/applycoupon` ->
 * `OrderController::applycoupon()` -> `ApiController::apply_coupon()` -> `Cart::cart_list()` -- with
 * a real product, a real basket and a session shopper, and asserts the figures the shopper is
 * shown.
 *
 * THE FOUR THINGS IT PINS THAT NOTHING ELSE DOES, each one a way the feature could be dead on
 * arrival while the service's own suite stayed green:
 *
 *   1. `'flat'`. `Cart`'s discount arithmetic branches on three literal spellings and silently
 *      does nothing for a fourth; `apply_coupon` has a branch per spelling too. A coupon typed
 *      `'fixed'` would apply and discount ZERO.
 *   2. `status = 1`. `Coupon::findByExactCode()` defaults to `$activeOnly = true`, so a redemption
 *      that forgot the column would produce a code the lookup cannot find at all.
 *   3. `maximum_spend` LEFT NULL. Owner ruling `J181` (`CouponSpendRule::maximumState()`): a stored
 *      ZERO is never "unlimited", it is an unusable ceiling, and the coupon is then REFUSED rather
 *      than guessed. A loyalty coupon written with `'maximum_spend' => 0` -- which is what a
 *      well-meaning "fill in every column" edit produces, and what a changed column default would
 *      produce by itself -- would be refused for EVERY shopper on EVERY basket.
 *   4. The share rule actually binding. `minimum_spend` is only a share limit if the checkout
 *      compares it against the SERVER's subtotal, which is a `P1-ORD-01` fix in that handler and
 *      not a property of the column.
 *
 * MEASURED FIGURES. The basket is one unit of a 100.00 product with no tax and no shipping method
 * in the session, and the handler reports `original_price` 100.00 for it. That figure is asserted
 * in its own premise case rather than assumed by the others, because everything below is read
 * against it.
 */
class LoyaltyCouponIsSpendableTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const BASKET = 100.00;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('loyalty_point_transactions');
        $this->requireTable('coupons');
        $this->requireTable('carts');
    }

    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /**
     * `maxOrderSharePercent` DEFAULTS TO 100 HERE and not to the product default of 50, because
     * most cases below are about the redemption applying at all; the share rule has its own two
     * cases and sets its own value.
     */
    private function programme($store, array $overrides = []): LoyaltyProgramme
    {
        $values = $overrides + [
            'enabled' => true,
            'pointsPerUnit' => 1.0,
            'pointValue' => 0.01,
            'minRedeemPoints' => 100,
            'maxOrderSharePercent' => 100,
            'couponDays' => 90,
        ];

        return LoyaltyProgramme::saveFor(
            (int) $store->id,
            1,
            (bool) $values['enabled'],
            (float) $values['pointsPerUnit'],
            (float) $values['pointValue'],
            (int) $values['minRedeemPoints'],
            (int) $values['maxOrderSharePercent'],
            (int) $values['couponDays'],
        );
    }

    private function shopper($store): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'Spends',
            'email' => 'spend-' . uniqid('', true) . '@example.test',
            'password' => bcrypt('placeholder-password-for-tests-only'),
            'store_id' => $store->id,
            'created_by' => 1,
            'status' => 1,
            'register_type' => 'email',
        ]);
    }

    private function productIn($store): Product
    {
        return Product::forceCreate([
            'name' => 'LOYALTY-SPEND-PRODUCT',
            'slug' => 'loyalty-spend-' . uniqid('', true),
            'description' => 'x',
            'tax_id' => null,
            'product_stock' => 9,
            'track_stock' => 1,
            'variant_product' => 0,
            'stock_status' => 'in_stock',
            'trending' => 0,
            'status' => 1,
            'price' => self::BASKET,
            'sale_price' => self::BASKET,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** One unit of the product, owned by this shopper, in this store. */
    private function basketFor($store, Customer $shopper): Cart
    {
        return Cart::withoutGlobalScopes()->forceCreate([
            'customer_id' => $shopper->id,
            'product_id' => $this->productIn($store)->id,
            'variant_id' => 0,
            'qty' => 1,
            'price' => self::BASKET,
            'store_id' => $store->id,
        ]);
    }

    /** Points, through the earn path, so the balance is real rather than inserted. */
    private function credit($store, Customer $shopper, float $points, int $orderId): void
    {
        LoyaltyProgramme::earnForOrder((int) $store->id, (int) $shopper->id, $orderId, $points);
    }

    private function applyCoupon($store, string $code)
    {
        return $this->postJson('/' . $store->slug . '/applycoupon', ['coupon_code' => $code]);
    }

    private function issuedCoupon(string $code): ?Coupon
    {
        return Coupon::withoutGlobalScopes()->where('coupon_code', $code)->first();
    }

    private function figure($response, string $key): float
    {
        $value = $response->json('data.' . $key);

        $this->assertNotNull($value, "the response carries no [{$key}]: " . json_encode($response->json()));

        return (float) str_replace(',', '', (string) $value);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The premises everything below is read against
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_basket_prices_at_the_product_price_through_the_handler_itself(): void
    {
        /*
         * WITHOUT THIS CASE EVERY FIGURE BELOW IS UNANCHORED. The spend baseline comes from
         * `ApiController::couponSpendBaseline()`, which prices the basket through `cart_list` --
         * taxes, shipping and flash sales all land in it. A control coupon with no thresholds
         * reports what that figure actually is.
         */
        [, $store] = $this->makeTenant();
        $shopper = $this->shopper($store);
        $this->basketFor($store, $shopper);

        Coupon::withoutGlobalScopes()->forceCreate([
            'coupon_name' => 'CONTROL',
            'coupon_code' => 'CONTROL-BASELINE',
            'coupon_type' => 'flat',
            'discount_amount' => 1.00,
            'coupon_limit' => 0,
            'coupon_expiry_date' => Carbon::now()->addYear()->toDateString(),
            'status' => 1,
            'store_id' => $store->id,
        ]);

        $response = $this->asAShopper($shopper)->applyCoupon($store, 'CONTROL-BASELINE');

        $response->assertOk();
        $this->assertSame(1, $response->json('status'), (string) $response->json('message'));
        $this->assertSame(self::BASKET, $this->figure($response, 'original_price'),
            'the basket does not price at the product price, so every figure in this file is read '
            . 'against the wrong baseline');
    }

    public function test_the_issued_row_is_shaped_the_way_the_checkout_requires(): void
    {
        /*
         * THE FOUR COLUMNS FROM THE CLASS DOCBLOCK, asserted on the row, so a change to any of
         * them fails HERE with the reason rather than as an unexplained refusal in the cases below.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 1000.0, 90101);

        $code = LoyaltyProgramme::forStore((int) $store->id)->redeemFor((int) $shopper->id);

        $this->assertIsString($code);

        $coupon = $this->issuedCoupon($code);

        $this->assertNotNull($coupon);
        $this->assertSame('flat', (string) $coupon->coupon_type,
            "`Cart` and `apply_coupon` both branch on this literal; anything else discounts nothing");
        $this->assertSame(1, (int) $coupon->status,
            '`Coupon::findByExactCode()` filters on status by default, so a code with status 0 is '
            . 'not findable at all');

        /*
         * OWNER RULING `J181`, and this is the assertion that matters most on this row: the column
         * must be NULL and not 0. `CouponSpendRule::maximumState(0)` answers
         * `MAXIMUM_NOT_A_CEILING`, and `spendRangeRefusal()` then refuses the coupon outright --
         * every loyalty coupon, every basket, with a message telling the shopper to ask the store
         * to correct a row the store never wrote.
         */
        $this->assertNull($coupon->getAttributes()['maximum_spend'],
            'the redemption wrote a maximum spend; a zero there is an unusable ceiling under J181 '
            . 'and refuses the coupon on every basket');
        $this->assertSame(CouponSpendRule::MAXIMUM_NONE,
            CouponSpendRule::maximumState($coupon->getAttributes()['maximum_spend']));

        $this->assertSame(1, (int) $coupon->coupon_limit, 'single use in the store');
        $this->assertSame(1, (int) $coupon->coupon_limit_user, 'and once for the shopper');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The journey
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_redeemed_code_applies_and_takes_off_exactly_what_the_points_were_worth(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);
        $this->basketFor($store, $shopper);

        // 1,000 points at 0.01 each is 10.00, and the share is 100% here, so the structural
        // minimum spend is 10 -- well under the 100.00 basket.
        $this->credit($store, $shopper, 1000.0, 90201);

        $code = LoyaltyProgramme::forStore((int) $store->id)->redeemFor((int) $shopper->id);

        $this->assertIsString($code);

        $response = $this->asAShopper($shopper)->applyCoupon($store, $code);

        $response->assertOk();
        $this->assertSame(1, $response->json('status'),
            'the loyalty coupon was refused by the checkout: ' . (string) $response->json('message'));

        $this->assertSame(10.00, $this->figure($response, 'coupon_discount_amount'),
            'the discount is not the value of the points that were spent');
        $this->assertSame(self::BASKET, $this->figure($response, 'original_price'));
        $this->assertSame(self::BASKET - 10.00, $this->figure($response, 'final_price'),
            'the shopper is not asked for the discounted figure');

        // And the points really went: the balance is derived, so this reads the ledger's own sum.
        $this->assertSame(0.0, LoyaltyProgramme::balanceFor((int) $store->id, (int) $shopper->id));
    }

    public function test_the_shoppers_history_names_the_code_the_coupon_carries(): void
    {
        /*
         * THE TWO HALVES OF THE JOURNEY MUST AGREE. The shopper sees a history row; the instrument
         * is a coupon row. If the recorded reason named a different code the shopper could not tell
         * which redemption bought which coupon, and a support request would be unanswerable.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 500.0, 90301);

        $code = LoyaltyProgramme::forStore((int) $store->id)->redeemFor((int) $shopper->id);

        $this->assertIsString($code);

        $reasons = DB::table('loyalty_point_transactions')
            ->where('store_id', $store->id)
            ->where('customer_id', $shopper->id)
            ->where('kind', 'redeem')
            ->pluck('reason')
            ->all();

        $this->assertCount(1, $reasons);
        $this->assertStringContainsString($code, (string) $reasons[0]);
        $this->assertNotNull($this->issuedCoupon($code));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The share rule, which is the claim the service makes about code it does not own
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_maximum_share_rule_is_enforced_by_the_checkout_and_not_merely_recorded(): void
    {
        /*
         * 2,000 points at 0.01 is 20.00. A 10% share means the coupon may not be more than a tenth
         * of the basket, so the structural minimum spend is 200 -- and the basket is 100.00. The
         * refusal must come from the CHECKOUT, which is the whole point of writing the rule into
         * the column instead of into the pricing path.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store, ['maxOrderSharePercent' => 10]);
        $shopper = $this->shopper($store);
        $this->basketFor($store, $shopper);
        $this->credit($store, $shopper, 2000.0, 90401);

        $code = LoyaltyProgramme::forStore((int) $store->id)->redeemFor((int) $shopper->id);

        $this->assertIsString($code);
        $this->assertSame(200, (int) $this->issuedCoupon($code)->minimum_spend,
            'ceil((20.00 * 100) / 10); if this is not 200 the case below proves nothing');

        $response = $this->asAShopper($shopper)->applyCoupon($store, $code);

        $response->assertOk();
        $this->assertSame(0, $response->json('status'),
            'a coupon worth a fifth of the basket was applied under a 10% share rule');
        $this->assertStringContainsString('minimum spend', (string) $response->json('data.message'),
            'it was refused for some other reason than the share rule: '
            . json_encode($response->json()));
    }

    public function test_the_structural_minimum_is_rounded_up_on_a_share_that_does_not_divide_evenly(): void
    {
        /*
         * THE TWO CASES EITHER SIDE OF THIS ONE CANNOT SEE THE ROUNDING. 20.00 at 10% is 200 and at
         * 20% is 100 -- both divide evenly, so `ceil` and `floor` agree and a mutation from one to
         * the other survives them both. At 30% the quotient is 66.666..., and the direction is the
         * difference between a coupon that may be 30% of the basket and one that may be 30.3%.
         * `coupons.minimum_spend` is an INTEGER column, so rounding is not optional -- only its
         * direction is, and the share is a merchant's maximum.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store, ['maxOrderSharePercent' => 30]);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 2000.0, 90801);

        $code = LoyaltyProgramme::forStore((int) $store->id)->redeemFor((int) $shopper->id);

        $this->assertIsString($code);
        $this->assertSame(67, (int) $this->issuedCoupon($code)->minimum_spend,
            'ceil((20.00 * 100) / 30) is 67; 66 would let the coupon be 30.3% of the basket, which '
            . 'is more than the merchant allowed');
    }

    public function test_the_same_basket_and_the_same_points_are_admitted_when_the_merchant_allows_the_share(): void
    {
        /*
         * THE OTHER HALF OF THE BRACKET, and it is what stops the case above passing for a reason
         * that has nothing to do with the share: same basket, same points, same code path -- only
         * the merchant's percentage differs. 20.00 at a 20% share is a minimum spend of 100, which
         * the 100.00 basket meets exactly, so this also pins the comparison as `>=` rather than
         * `>` and the rounding as `ceil` on a value that divides evenly.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store, ['maxOrderSharePercent' => 20]);
        $shopper = $this->shopper($store);
        $this->basketFor($store, $shopper);
        $this->credit($store, $shopper, 2000.0, 90501);

        $code = LoyaltyProgramme::forStore((int) $store->id)->redeemFor((int) $shopper->id);

        $this->assertIsString($code);
        $this->assertSame(100, (int) $this->issuedCoupon($code)->minimum_spend);

        $response = $this->asAShopper($shopper)->applyCoupon($store, $code);

        $response->assertOk();
        $this->assertSame(1, $response->json('status'),
            'a basket exactly at the threshold was refused: ' . (string) $response->json('message'));
        $this->assertSame(20.00, $this->figure($response, 'coupon_discount_amount'));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The refusals a bearer instrument needs
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_loyalty_code_from_one_store_is_not_spendable_in_another(): void
    {
        /*
         * `Coupon` CARRIES NO GLOBAL SCOPE AT ALL (CLAUDE.md's table), so the store predicate on
         * this path is `apply_coupon`'s own `where('store_id', ...)` and nothing else. A loyalty
         * code is a bearer instrument: it is readable by whoever holds it, so the only thing
         * keeping it inside the store that issued it is that predicate.
         */
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->programme($storeA);
        $shopperA = $this->shopper($storeA);
        $this->credit($storeA, $shopperA, 1000.0, 90601);

        $code = LoyaltyProgramme::forStore((int) $storeA->id)->redeemFor((int) $shopperA->id);

        $this->assertIsString($code);

        $shopperB = $this->shopper($storeB);
        $this->basketFor($storeB, $shopperB);

        $response = $this->asAShopper($shopperB)->applyCoupon($storeB, $code);

        $response->assertOk();
        $this->assertSame(0, $response->json('status'),
            "another store's loyalty coupon was accepted");
        $this->assertStringContainsString('Invalid coupon code', (string) $response->json('message'));

        // And it is still spendable where it was issued, so the refusal above is the predicate and
        // not a dead code.
        $this->basketFor($storeA, $shopperA);

        $this->assertSame(1, $this->asAShopper($shopperA)->applyCoupon($storeA, $code)->json('status'),
            'the code is refused in its own store too, so the case above measures nothing');
    }

    public function test_a_loyalty_coupon_that_has_run_out_of_time_is_refused(): void
    {
        /*
         * `couponDays` IS A MERCHANT RULE AND THE EXPIRY IS ENFORCED BY THE CHECKOUT. Without this
         * case the column could be written in the wrong format (it is a DATE string built from
         * `Carbon::now()->addDays()`) and nothing would notice until a shopper's coupon outlived
         * its programme.
         *
         * THE CLOCK IS NOT MOVED, AND THAT IS A MEASURED CONSTRAINT RATHER THAN A PREFERENCE. The
         * first version of this case travelled with `Carbon::setTestNow()` and the expired coupon
         * APPLIED -- not a defect in the expiry, but in the instrument: `apply_coupon`'s predicate
         * is
         *
         *     ->whereDate('coupon_expiry_date', '>=', date('Y-m-d'))
         *
         * and `date()` is PHP's global, which `Carbon::setTestNow()` does not touch. A test that
         * travels time cannot observe this handler's expiry AT ALL, in either direction, so it
         * would have read as "expiry is not enforced" on a handler that enforces it. The row is
         * aged instead -- through Eloquent, because `Coupon` is `Cachable` and a raw
         * `DB::table()->update()` would leave the lookup serving the pre-write row.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store, ['couponDays' => 7]);
        $shopper = $this->shopper($store);
        $this->basketFor($store, $shopper);
        $this->credit($store, $shopper, 1000.0, 90701);

        $code = LoyaltyProgramme::forStore((int) $store->id)->redeemFor((int) $shopper->id);

        $this->assertIsString($code);

        // The premise: the merchant's `couponDays` is what the row carries, in the format the
        // predicate compares.
        $this->assertSame(
            Carbon::now()->addDays(7)->toDateString(),
            (string) $this->issuedCoupon($code)->coupon_expiry_date,
            "the redemption did not write the merchant's own coupon life as a Y-m-d date",
        );

        // The control FIRST, on today's date: this exact code, this basket, this shopper, accepted.
        $this->assertSame(1, $this->asAShopper($shopper)->applyCoupon($store, $code)->json('status'),
            'the coupon is refused while still in date, so the refusal below would prove nothing');

        $coupon = $this->issuedCoupon($code);
        $coupon->coupon_expiry_date = Carbon::now()->subDay()->toDateString();
        $coupon->save();

        $response = $this->asAShopper($shopper)->applyCoupon($store, $code);

        $response->assertOk();
        $this->assertSame(0, $response->json('status'), 'an expired loyalty coupon was applied');
        $this->assertStringContainsString('expired', (string) $response->json('data.message'));
    }
}
