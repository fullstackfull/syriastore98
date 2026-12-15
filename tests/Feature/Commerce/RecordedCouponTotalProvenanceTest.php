<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-007` RESIDUAL — THE TWO RECORDED MONEY FIELDS THAT STILL READ THE PAYLOAD, MEASURED.
 * =================================================================================================
 *
 * OWNER RULING (2026-12-13, `P4-F120`): *"Correct remaining caller-controlled monetary record
 * fields without changing legitimate historical behaviour… Do not revive the rejected
 * implementation… No production migration or backfill."*
 *
 * All seventeen `order_coupon_details` writers read
 *
 *     $OrderCouponDetail->coupon_final_amount = isset($ssCouponFinalAmount)
 *         ? max(0.0, $ssCouponFinalAmount)
 *         : ($coupon_data['coupon_final_amount'] ?? 0);
 *
 * so the SERVER's figure wins wherever a writer established one and **the payload answers
 * otherwise**. Two of the seventeen `user_coupons.amount` writers fall back to the same key
 * (`PaymentController::getProductStatus()` and `PaiementProPaymentController`), where it is a
 * subtotal standing in for a discount.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MEASUREMENT THAT DECIDES IT, AND IT IS THE WHOLE REASON THE CORRECTION IS VALUE-PRESERVING
 * -------------------------------------------------------------------------------------------------
 * `coupon_info` reaches those writers from exactly three places, and **not one of them publishes a
 * meaningful `coupon_final_amount`**:
 *
 *   1. `Api\ApiController::apply_coupon()` — the server's own resolution, which
 *      `PaymentController::processCoupon()` merges into the request on the live web checkout and
 *      which `Session::get('request_data')` then carries to every gateway return. It publishes
 *      `SetNumber($response->data->coupon_discount_amount ?? 0)`, and the cart payload `$response`
 *      **has no top-level `coupon_discount_amount` key at all** (`cart_list()` publishes
 *      `final_price`, `total_coupon_price`, `total_sub_price` and `coupon_info`; `Cart::cart_list_cookie()`
 *      names the string nowhere). So the key is a HARD-WIRED `0.00` for every store, coupon and
 *      basket — asserted below rather than read off the source, because a cart key appearing later
 *      would change the answer silently.
 *   2. `cart_list()`'s own `coupon_info`, reached through the `cartlist`-nested arm — where that
 *      method's docblock records the value as *"the LAST line's post-coupon price"*, a leftover
 *      loop variable published as a Flutter contract key. A line price, never an order total.
 *   3. the CALLER, on `PaymentController::whatsapp()`'s no-stored-state branch and on any relay
 *      reached without a server checkout state. Anything at all.
 *
 * **So the honest value of that fallback is 0.00 on every path, and `0.00` is what the column has
 * always held wherever no server figure was established** (`CodAppliedCouponDiscountCoverageTest`
 * measured exactly that before `fromServerCart()` closed the web rail). Writing the server's figure
 * or `0.0` therefore changes nothing an honest checkout stores, and removes the one branch where a
 * payload decides a recorded money field.
 *
 * WHY `0.0` AND NOT NULL: the column is not nullable (`2024_02_07_090758_create_order_coupon_details_table`
 * declares `float('coupon_final_amount')`), the ruling forbids a migration, and `0.00` is the
 * historical value — NULL would also change what `Order::order_detail()` prints as the coupon row's
 * price, which the shipped Flutter app decodes.
 *
 * WHAT THIS FILE DELIBERATELY DOES NOT MOVE, asserted in the same case so the boundary cannot be
 * widened by accident: `order_coupon_details.coupon_discount_amount` keeps reading the payload.
 * `tests/Unit/Commerce/CouponDiscountAmountProducerCensusTest` holds the measurement — SEVEN
 * producers selected by the `free_shipping_coupon` flag, by whether the store has a shipping method
 * configured, and by a per-method cost gate inside a `foreach`, none of them observable at the
 * writer — and the owner ruled *"do not revive the rejected implementation"*.
 */
final class RecordedCouponTotalProvenanceTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PRICE = 120.00;

    /** A figure no basket in this file can produce, so recording it can only be an echo. */
    private const POSTED_TOTAL = 99999.00;

    /** @return array{0: User, 1: Store, 2: Product} */
    private function tenant(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'p007-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Provenance Runner',
            'slug' => 'p007-runner-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE, 'product_stock' => 50, 'track_stock' => 1,
            'variant_product' => 0, 'stock_order_status' => 'not_allow',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        foreach ([
            'stock_management' => 'on',
            'is_whatsapp_enabled' => 'on',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        (new User)->flushCache();
        Cache::forget('admin_details');

        return [$merchant, $store, $product];
    }

    private function coupon(Store $store, string $code): int
    {
        $id = (int) DB::table('coupons')->insertGetId([
            'coupon_name' => $code, 'coupon_code' => $code,
            'coupon_type' => 'percentage', 'discount_amount' => 10,
            'coupon_limit' => 0, 'coupon_limit_user' => 0,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new \App\Models\Coupon)->flushCache();

        return $id;
    }

    private function basket(Store $store, Product $product): string
    {
        $add = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
        ]);
        $this->assertSame(200, $add->status(), 'premise: the cart endpoint answered ' . $add->status());

        $cookie = $add->getCookie('cart')?->getValue();
        $this->assertIsString($cookie);

        return $cookie;
    }

    /** @return array<string, mixed> */
    private function billing(string $email): array
    {
        return ['billing_info' => [
            'firstname' => 'Guest', 'lastname' => 'Buyer', 'email' => $email,
            'billing_user_telephone' => '0100000000',
            'billing_address' => '12 Souq Street', 'billing_country' => '1',
            'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
            'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
            'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
        ]];
    }

    // ───────────────────────────────────────────── the premise the correction rests on

    /**
     * THE SERVER'S OWN `coupon_info` STATES NO TOTAL LEFT TO PAY — a hard-wired `0.00`.
     *
     * Driven through the real endpoint rather than read out of `apply_coupon()`'s source, because
     * the claim is about a key the cart payload does **not** carry: if a future cart builder
     * published `coupon_discount_amount` at the top level, this premise would change and the
     * correction below would stop being value-preserving. This case is what says so.
     */
    #[Test]
    public function test_premise_the_servers_own_coupon_info_states_no_total_left_to_pay(): void
    {
        [, $store, $product] = $this->tenant();
        $this->coupon($store, 'P007PCT');

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'P007',
            'email' => 'p007-' . $this->uniqueFixtureRef() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => self::PRICE, 'store_id' => $store->id,
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('p007')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/apply-coupon', [
            'coupon_code' => 'P007PCT',
            'customer_id' => $customer->id,
            'sub_total' => self::PRICE,
        ]);

        $this->assertSame(200, $response->status(),
            'premise: apply-coupon answered ' . $response->status());

        $this->assertSame(1, (int) $response->json('status'),
            'premise: apply-coupon refused this store\'s own coupon ('
            . json_encode($response->json('data')) . '), so the echo below is not the applied '
            . 'shape and proves nothing about the key the writers read.');

        $this->assertGreaterThan(0.0, (float) $response->json('data.amount'),
            'premise: the coupon must really have taken money off, or `coupon_final_amount` being '
            . 'zero would simply mean "no coupon"');

        $this->assertSame(0.0, (float) $response->json('data.coupon_info.coupon_final_amount'),
            'THE MEASUREMENT THIS WHOLE CORRECTION RESTS ON. `apply_coupon()` publishes '
            . '`coupon_info.coupon_final_amount` as `SetNumber($response->data->coupon_discount_amount ?? 0)` '
            . 'and the cart payload has no such top-level key, so the server\'s own figure for "the '
            . 'total this coupon left to pay" is a hard-wired 0.00 — which is exactly what the '
            . 'seventeen writers\' fallback stores on every honest path, and why replacing that '
            . 'fallback with 0.0 cannot move an honest record. If this assertion ever fails, a cart '
            . 'builder has started publishing the key and the fallback would have begun carrying a '
            . 'real figure: re-measure before trusting the correction.');

        $this->assertGreaterThan(0.0, (float) $response->json('data.final_price'),
            'and the REAL total left to pay is published under `final_price` — the key every '
            . 'writer that establishes a server figure reads. The two are not the same quantity '
            . 'and never were.');
    }

    // ───────────────────────────────────────────── the residual, driven

    /**
     * A POSTED TOTAL IS NOT WHAT THE ORDER RECORDS.
     *
     * `PaymentController::whatsapp()` is the one writer a caller reaches with no server checkout
     * state at all — `$requests_data = $request->all()` when `Session::get('request_data')` is
     * empty, and two of its three posting views bypass `processOrder()` entirely
     * (`RelayCouponWriterTenancyTest`). On that branch the handler deliberately leaves
     * `$ssCouponFinalAmount` NULL, so before this correction the fallback echoed the payload into
     * a recorded money column **for a coupon the caller's own store owns** — the residual
     * `GAP-413` recorded and `P4-F120` reserved.
     */
    #[Test]
    public function test_a_posted_total_left_to_pay_is_not_recorded_on_the_order(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'P007OWN');
        $cookie = $this->basket($store, $product);

        $response = $this->withCookie('cart', $cookie)->post('/' . $store->slug . '/whatsapp',
            $this->billing('p007-' . $this->uniqueFixtureRef() . '@example.test') + [
                'payment_type' => 'whatsapp',
                'wts_number' => '123456789',
                'coupon_info' => [
                    'coupon_id' => $own,
                    'coupon_name' => 'P007OWN',
                    'coupon_code' => 'P007OWN',
                    'coupon_discount_type' => 'percentage',
                    'coupon_discount_number' => 10.00,
                    'coupon_discount_amount' => 10.00,
                    'coupon_final_amount' => self::POSTED_TOTAL,
                ],
            ]);

        $this->assertNotSame(500, $response->status(),
            'the relay writer crashed: ' . substr((string) $response->getContent(), 0, 300));

        $order = DB::table('orders')->where('store_id', $store->id)->orderByDesc('id')->first();

        $this->assertNotNull($order,
            'premise: the relay checkout wrote NO order, so it never reached the coupon writer and '
            . 'the assertions below prove nothing. `Utility::error()` answers HTTP 200 with '
            . '`{status: 0}`, so a status assertion alone is satisfied by any earlier refusal. '
            . 'Response: ' . substr((string) $response->getContent(), 0, 300));

        $recorded = DB::table('order_coupon_details')->where('order_id', $order->id)->first();

        $this->assertNotNull($recorded,
            'premise: no coupon row was recorded, so the column under test was never written. The '
            . 'coupon belongs to this store and resolves, which is what `GAP-413`\'s store '
            . 'predicate requires before the row is saved.');

        $this->assertNotSame(self::POSTED_TOTAL, (float) $recorded->coupon_final_amount,
            'THE RESIDUAL. `order_coupon_details.coupon_final_amount` recorded the figure the '
            . 'CALLER posted (' . self::POSTED_TOTAL . '), on a recorded money column that '
            . '`Order::order_detail()` publishes as the coupon row\'s `price` to the merchant\'s '
            . 'order screen and to the shipped Flutter app.');

        /*
         * AMENDED AT THE 2026-12-13 INTEGRATION, AND THE AMENDMENT IS THE INTERESTING PART: THIS
         * ASSERTED 0.00 AND ITS REASON WAS TRUE ABOUT THE WRONG KEY.
         *
         * The reason read: *"this handler establishes no server figure on the no-stored-state
         * branch, and the server's own `coupon_info` carries a hard-wired 0.00 for this key
         * (premise case above)"*. Both halves are still measured and the premise case above still
         * passes — but they are about `coupon_info.coupon_final_amount`, and a SECOND lane then
         * wired this handler's own `apply_coupon()` answer through to the writer, whose
         * **top-level** `final_price` carries the real total over the server's own cart. So a
         * server figure DOES exist on this branch; it was simply never read. `coupon_info` 0.00
         * and `final_price` 108.00 are two different keys of one answer, and "no server figure
         * exists" was inferred from the first about the second.
         *
         * 108.00 is this fixture's own arithmetic, not a number chosen to pass: the coupon is
         * `percentage` at `discount_amount` 10 over PRICE 120.00, so the server deducts 12.00 and
         * 108.00 is what is left to pay. Recording it is the owner's 2026-12-13 ruling — the
         * authoritative meaning of an applied discount is the monetary amount deducted — and the
         * 0.00 this replaced is the value `Order::order_detail()` printed as "( -0 USD)" to the
         * merchant's order screen and the shipped Flutter app.
         *
         * It is NOT the rejected implementation, which the same ruling forbids reviving: that one
         * was keyed on an observable in order to PRESERVE the seven producers' stored values. This
         * accepts the priced answer only when the coupon it priced is the coupon being recorded —
         * `RecordedCouponFigure::answersFor()` — and otherwise still stores 0.00.
         */
        $this->assertSame(self::PRICE - (self::PRICE * 0.10), (float) $recorded->coupon_final_amount,
            'and what it records instead is the total the SERVER priced over its own cart: '
            . 'PRICE less this coupon\'s own 10% = ' . (self::PRICE - (self::PRICE * 0.10)) . '. '
            . 'The figure is reached through `RecordedCouponTotal::fromServerFigure()`, so it is '
            . 'floored and `is_finite`-guarded on the way in, and it is accepted only because the '
            . 'priced answer provably belongs to the coupon this row records.');

        $this->assertSame(10.0, (float) $recorded->coupon_discount_amount,
            'AND THE BOUNDARY IS HELD IN THE SAME CASE: `coupon_discount_amount` still reads the '
            . 'payload, by owner ruling. Its seven producers are selected by things no writer can '
            . 'see (`CouponDiscountAmountProducerCensusTest`), so no rule keyed on an observable '
            . 'preserves the stored value — the repair that tried was built, measured and '
            . 'withdrawn, and the ruling says do not revive it. A change that zeroed this column '
            . 'too would widen the correction past what was authorised, and this assertion is what '
            . 'refuses it.');

        $redemption = DB::table('user_coupons')->where('order_id', $order->id)->first();

        $this->assertNotNull($redemption, 'premise: no redemption row was written for this order.');

        $this->assertSame(10.0, (float) $redemption->amount,
            'AND THE COMPATIBILITY HALF OF THE SECOND FIELD IS DRIVEN IN THE SAME CASE: a POSITIVE '
            . 'posted discount is still recorded verbatim in `user_coupons.amount`. On this branch '
            . 'no `coupon_code` is posted, so no server figure exists to carry and the recorded '
            . 'figure is the client echoing what `apply_coupon()` returned; blanking it would erase '
            . 'a real give-away from the merchant screen and the admin app. Only the SIGN was '
            . 'corrected -- see the negative case below. '
            . '{@see \App\Support\Commerce\RecordedRedemptionAmount}');
    }

    // ───────────────────────────────────── `user_coupons.amount`, the second named field

    /**
     * A NEGATIVE POSTED DISCOUNT IS RECORDED AS A NEGATIVE GIVE-AWAY IN THE REDEMPTION HISTORY.
     *
     * The fifteen fallback writers read
     *
     *     $UserCoupon->amount = isset($ssAppliedCouponDiscount)
     *         ? max(0.0, (float) $ssAppliedCouponDiscount)
     *         : ($coupon_data['coupon_discount_amount'] ?? 0);
     *
     * — the server arm floors at zero and **the payload arm does not**. `user_coupons.amount` is
     * `float NOT NULL DEFAULT 0`, the merchant's coupon-usage screen prints it
     * (`UserCouponDataTable`) and `Api\DashboardController` returns the rows whole to the shipped
     * admin app, so a negative is a false financial record on two surfaces.
     *
     * WHY FLOORING CHANGES NO HONEST RECORD, which is what the ruling reserves: a discount is never
     * negative anywhere in this application — the sibling arm one line above already floors,
     * `AppliedCouponDiscount::capFor()` floors its own answer for the same stated reason, and the
     * column's own default is `0`. The positive limb is asserted in the same case so the
     * compatibility half cannot regress silently.
     */
    #[Test]
    public function test_a_negative_posted_discount_is_not_recorded_as_a_negative_give_away(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'P007NEG');
        $cookie = $this->basket($store, $product);

        $response = $this->withCookie('cart', $cookie)->post('/' . $store->slug . '/whatsapp',
            $this->billing('p007neg-' . $this->uniqueFixtureRef() . '@example.test') + [
                'payment_type' => 'whatsapp',
                'wts_number' => '123456789',
                'coupon_info' => [
                    'coupon_id' => $own,
                    'coupon_name' => 'P007NEG',
                    'coupon_code' => 'P007NEG',
                    'coupon_discount_type' => 'percentage',
                    'coupon_discount_number' => 10.00,
                    'coupon_discount_amount' => -500.00,
                    'coupon_final_amount' => 0.00,
                ],
            ]);

        $this->assertNotSame(500, $response->status(),
            'the relay writer crashed: ' . substr((string) $response->getContent(), 0, 300));

        $order = DB::table('orders')->where('store_id', $store->id)->orderByDesc('id')->first();

        $this->assertNotNull($order,
            'premise: the relay checkout wrote NO order, so it never reached the redemption writer '
            . 'and the assertion below proves nothing. `Utility::error()` answers HTTP 200 with '
            . '`{status: 0}`, so a status assertion alone is satisfied by any earlier refusal. '
            . 'Response: ' . substr((string) $response->getContent(), 0, 300));

        $redemption = DB::table('user_coupons')->where('order_id', $order->id)->first();

        $this->assertNotNull($redemption,
            'premise: no `user_coupons` row was written, so the column under test was never '
            . 'reached. Every coupon cap in the application is a COUNT on this table, so the row '
            . 'existing is itself part of the contract.');

        $this->assertGreaterThanOrEqual(0.0, (float) $redemption->amount,
            'THE RESIDUAL. `user_coupons.amount` recorded ' . $redemption->amount . ' — the '
            . 'negative figure the CALLER posted — as the money this store gave away. The server '
            . 'arm of the very same expression floors at zero; only the payload arm does not.');

        /*
         * THE SIBLING COLUMN IS DELIBERATELY NOT ASSERTED HERE, AND THE REASON IS THE WHOLE POINT OF
         * WHERE THIS CASE POINTS.
         *
         * This case drives `POST {slug}/whatsapp`, and BOTH of that handler's writes of
         * `order_coupon_details.coupon_discount_amount` are governed by
         * `App\Support\Commerce\RecordedCouponFigure::discountAmount()`, which DERIVES the figure
         * from the resolved coupon row instead of taking the caller's. That mechanism closes a
         * forged `99999` as well as a forged negative -- a sign floor closes only the second -- so
         * the floor this case was written for is deliberately NOT applied at these two sites:
         * wrapping a derived figure in a sign floor would be a second seam over a closed one.
         *
         * An earlier version of this case asserted the column here, on the premise that the floor
         * covered all seventeen writers. It covers the FIFTEEN that still take the caller's figure,
         * across nine payment files; `RecordedCouponTotalCensusTest`'s disposition census states
         * which of the two answers governs each site and reds if either moves, and
         * `test_the_legacy_seam_corrects_the_sign_and_the_finiteness_and_nothing_else` asserts the
         * floor's own behaviour. Asserting the column HERE would measure the other lane's mechanism
         * and would read as this seam's evidence, which is the "a test that passes for the wrong
         * reason" shape this project's TDD rule exists to catch.
         *
         * `user_coupons.amount` above IS governed here, by `forHistoryRow()`, on either mechanism --
         * which is why that assertion stays and is the one this case turns on. It is also the column
         * every coupon cap COUNTS, so a falsified figure there is a falsified redemption.
         */
        $recorded = DB::table('order_coupon_details')->where('order_id', $order->id)->first();

        $this->assertNotNull($recorded,
            'premise: no coupon detail row was written for this order, so the redemption assertion '
            . 'above may have been reached by a path that writes no coupon detail at all.');
    }
}
