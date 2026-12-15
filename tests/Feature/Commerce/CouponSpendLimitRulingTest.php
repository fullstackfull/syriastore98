<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\User;
use App\Support\Commerce\CouponSpendRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER RULINGS `J180` AND `J181`, 2026-12-03 — THE SPEND LIMITS, ON ALL FOUR SURFACES.
 * =================================================================================================
 *
 * The two questions were put to the owner in `docs/development/OWNER-DECISION-PACKAGE.md` §AJ and
 * answered in `docs/development/OWNER-RULINGS-2026-12-03.md` §3–§4. They are implemented together
 * because the ruling says so ("Complete together with `J181`") and because they meet in one
 * expression: `App\Support\Commerce\CouponSpendRule`.
 *
 * `J181` — option B approved:
 *   - a blank or absent maximum spend means **NO MAXIMUM**;
 *   - **zero must never mean unlimited** — stated as an absolute;
 *   - a **positive** value is the explicitly configured ceiling;
 *   - a nonsensical zero ceiling is rejected with a clear validation message;
 *   - **client validation, server validation, persistence and coupon eligibility** must agree;
 *   - historical values must **not be reinterpreted silently**.
 *
 * `J180` — the configured discount may **equal** the minimum eligible spend. A zero-payable
 * checkout is supported only through the existing authorized financial rules, and must never
 * produce a negative payable total, a fabricated payment capture, a wallet credit or unintended
 * free shipping.
 *
 * ------------------------------------------------------------------------------------------------
 * **WHY THE THREE STATES OF THE MAXIMUM ARE EACH DRIVEN SEPARATELY, IN BOTH DIRECTIONS.** Before
 * this ruling the two readings of `0` could not be told apart by any test in the suite, because the
 * only input anybody drove was `0` in BOTH columns at once
 * (`MultiLineCouponArithmeticTest`'s zero-limit case, since renamed and split by this slice) — and with a non-negative
 * basket, "a minimum of zero" and "no minimum" give the same answer for every basket there is. So
 * the rows that bite are the ones where the two readings DISAGREE: a maximum of `0` against a
 * basket worth something. `null`, `0` and a positive value are therefore three separate rows here,
 * and the minimum column is held constant while the maximum moves.
 *
 * **AND THE SAVE SIDE AND THE ELIGIBILITY SIDE ARE DIFFERENT QUESTIONS WITH DIFFERENT INPUTS.** On
 * the save side a blank field is `null` because `ConvertEmptyStringsToNull` is global, so the
 * fixtures post `''` and let the middleware do its half — writing `null` would measure a payload no
 * browser sends. On the eligibility side the value comes out of the COLUMN, so the fixtures write
 * the column directly with `DB::table()` and read it back the same way.
 */
final class CouponSpendLimitRulingTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Three 40.00 lines. Subtotal 120.00. */
    private const LINE = 40.00;

    private const SUBTOTAL = 120.00;

    /** A `Local pickup` shipping method's cost, used for the free-shipping negative. */
    private const SHIPPING = 10.00;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    // =============================================================================================
    //  FIXTURES
    // =============================================================================================

    /**
     * A merchant who may write coupons, and their store.
     *
     * @return array{0: User, 1: \App\Models\Store}
     */
    private function merchantTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        foreach (['Manage Coupon', 'Create Coupon', 'Edit Coupon'] as $permission) {
            $this->grantPermission(User::find($merchant->id), $permission);
        }

        return [User::find($merchant->id), $store];
    }

    /**
     * A store a shopper can check out of, with the plan's shipping method on or off.
     *
     * @return array{0: User, 1: \App\Models\Store}
     */
    private function shopperTenant(string $shippingMethod = 'off'): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'csl-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => $shippingMethod,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        // Several handlers read the platform admin through Cache::remember('admin_details', ...).
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $n => $v) {
            DB::table('settings')->insert(['name' => $n, 'value' => $v, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        (new \App\Models\Setting)->flushCache();

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'S', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'D', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'D', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return [$merchant, $store];
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'A', 'last_name' => 'B',
            'email' => 'csl-' . $this->uniqueFixtureRef() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    /** @param int $lines DISTINCT products, one `carts` row each. */
    private function basketFor($store, Customer $customer, int $lines = 3): void
    {
        for ($i = 0; $i < $lines; $i++) {
            $product = Product::forceCreate([
                'name' => 'p', 'slug' => 'p-' . $this->uniqueFixtureRef() . '-' . $i,
                'product_stock' => 50, 'track_stock' => 0, 'variant_product' => 0,
                'price' => self::LINE, 'sale_price' => self::LINE,
                'status' => 1, 'stock_status' => 'in_stock',
                'store_id' => $store->id, 'created_by' => $store->created_by,
            ]);
            Cart::forceCreate([
                'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
                'qty' => 1, 'price' => self::LINE, 'store_id' => $store->id,
            ]);
        }
    }

    /**
     * A STORED coupon, written straight into the column.
     *
     * `DB::table()` ON PURPOSE for the maximum/minimum columns, because they are not in
     * `Coupon::$fillable` and a mass-assigned fixture lands with them null — which is the one value
     * these cases must be able to distinguish from `0`.
     */
    private function storedCoupon($store, string $code, array $overrides = []): int
    {
        return (int) DB::table('coupons')->insertGetId($overrides + [
            'coupon_name' => $code, 'coupon_code' => $code,
            'coupon_type' => 'flat', 'discount_amount' => 50.00,
            'coupon_limit' => 1000, 'coupon_limit_user' => 1000,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'sale_items' => 0, 'status' => 1,
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Post one coupon at the real merchant route and return what the server said.
     *
     * @return array{error:string,success:string,saved:?object}
     */
    private function save(User $merchant, $store, array $row): array
    {
        $this->seq++;
        $ref = $this->uniqueFixtureRef() . '-' . $this->seq;
        $code = 'CODE' . strtoupper(substr(md5($ref), 0, 10));

        $response = $this->actingAs($merchant)
            ->from(route('coupon.index'))
            ->post(route('coupon.store'), [
                'coupon_name' => 'Coupon ' . $ref,
                'coupon_code' => $code,
                'coupon_type' => $row['type'] ?? 'flat',
                'discount_amount' => $row['discount'],
                'minimum_spend' => $row['min'],
                'maximum_spend' => $row['max'],
                'coupon_limit' => '10',
                'coupon_expiry_date' => '2030-01-01',
                /* The three switches' hidden `0` companions: `coupons.sale_items` and
                   `free_shipping_coupon` are NOT NULL, so a payload without them 500s on the
                   insert. The real form ships a hidden input beside each switch. */
                'status' => '1', 'sale_items' => '0', 'free_shipping_coupon' => '0',
            ]);

        $response->assertRedirect(route('coupon.index'));

        $session = $response->getSession();
        $error = (string) $session->get('error');

        /* THE PREMISE. Without it a permission refusal is scored as a spend refusal and every row
           below is fiction -- the shape CLAUDE.md records as "the handler was never reached". */
        $this->assertStringNotContainsString('Permission denied', $error,
            'the probe hit the permission branch, not the spend branch');

        return [
            'error' => $error,
            'success' => (string) $session->get('success'),
            'saved' => DB::table('coupons')->where('coupon_code', $code)->first(),
        ];
    }

    /** The signed-in cart reader, over HTTP, as the storefront and the web checkout reach it. */
    private function cartList($store, Customer $customer, string $code): array
    {
        $token = $customer->createToken('t')->plainTextToken;

        return (array) ($this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', [
                'customer_id' => $customer->id, 'coupon_code' => $code,
            ])->json('data') ?? []);
    }

    /** `POST api/{slug}/apply-coupon` — the shopper-facing eligibility answer. */
    private function applyCoupon($store, Customer $customer, string $code): array
    {
        $token = $customer->createToken('t')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/apply-coupon', [
                'customer_id' => $customer->id, 'coupon_code' => $code,
            ]);

        $this->assertNotSame(404, $response->status(),
            'premise: the apply-coupon route exists. A message assertion is satisfied by a 404.');

        return (array) ($response->json() ?? []);
    }

    /**
     * A shopper signed in the way production signs one in.
     *
     * `actingAs($customer, 'customers')` also calls `shouldUse('customers')`, so `auth()->user()`
     * -- the DEFAULT guard, which `getCurrentStore()` reads -- becomes the Customer and a tenant
     * resolves for a shopper. Putting `web` back is what CLAUDE.md's `asAShopper()` does and what
     * makes the storefront legs below measure production's scope rather than a tighter one.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /** The shipped web checkout, COD. Returns the stored order, read without the global scopes. */
    private function checkout($store, Customer $customer, string $code, ?int $methodId = null): ?Order
    {
        $body = [
            'slug' => $store->slug, 'store_id' => $store->id, 'customer_id' => $customer->id,
            'payment_type' => 'cod', 'coupon_code' => $code,
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => $customer->email,
                'billing_user_telephone' => '123', 'billing_address' => 'x', 'billing_postecode' => '1',
                'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
                'billing_company_name' => '', 'delivery_address' => 'x', 'delivery_postcode' => '1',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ];

        if ($methodId !== null) {
            $body['method_id'] = $methodId;
            $body['delivery_id'] = $methodId;
        }

        $this->asAShopper($customer)->post('/' . $store->slug . '/process-order', $body);

        return Order::withoutGlobalScopes()->where('store_id', $store->id)->latest('id')->first();
    }

    // =============================================================================================
    //  1. `J181` — THE THREE STATES OF THE MAXIMUM, ON THE SERVER'S SAVE PATH
    // =============================================================================================

    /**
     * THE RULING'S HEADLINE. A merchant who sets a minimum and leaves the maximum blank can save.
     *
     * This was the refusal `J181` was raised about: `ConvertEmptyStringsToNull` makes the blank
     * field `null` and `null <= $discount` is TRUE in PHP 8.3, so the save was refused with a
     * message about a limit the merchant never set.
     */
    public function test_a_blank_maximum_spend_now_saves_and_means_no_maximum(): void
    {
        [$merchant, $store] = $this->merchantTenant();

        $result = $this->save($merchant, $store, ['discount' => '5', 'min' => '10', 'max' => '']);

        $this->assertSame('', $result['error'],
            'a coupon with a minimum spend and a BLANK maximum was refused: ' . $result['error']);
        $this->assertStringContainsString('Coupon successfully created.', $result['success'],
            'the save neither refused nor succeeded, so something else answered');

        /* PERSISTENCE, which is one of the four surfaces the ruling names. A blank maximum must
           land as NULL and not as 0 -- the whole point of the ruling is that those two differ. */
        $this->assertNotNull($result['saved'], 'premise: the row was written');
        $this->assertNull($result['saved']->maximum_spend,
            'a blank maximum spend persisted as ' . var_export($result['saved']->maximum_spend, true)
            . ' rather than NULL, so "blank" and "zero" are the same row in the database and the '
            . 'ruling cannot be honoured by any reader.');
    }

    /** A positive maximum is the configured ceiling, and the discount must stay below it. */
    public function test_a_positive_maximum_spend_is_still_the_configured_ceiling(): void
    {
        [$merchant, $store] = $this->merchantTenant();

        $below = $this->save($merchant, $store, ['discount' => '5', 'min' => '10', 'max' => '100']);
        $this->assertSame('', $below['error'], 'a discount below both limits was refused');

        $at = $this->save($merchant, $store, ['discount' => '5', 'min' => '10', 'max' => '5']);
        $this->assertStringContainsString('Maximum spend', $at['error'],
            'a discount equal to the maximum spend is refused, which this ruling does not change');
    }

    /**
     * "ZERO MUST NEVER MEAN UNLIMITED", and the save path is where a new ambiguous row would be
     * born. A zero ceiling is refused with a message that says what to do instead.
     */
    public function test_a_zero_maximum_spend_is_refused_with_a_reason_that_names_it(): void
    {
        [$merchant, $store] = $this->merchantTenant();

        $result = $this->save($merchant, $store, ['discount' => '5', 'min' => '10', 'max' => '0']);

        $this->assertNotSame('', $result['error'], 'a maximum spend of 0 was accepted');
        $this->assertSame(
            __('A maximum spend of zero is not a limit. Enter a maximum spend above zero, or leave it empty for no maximum.'),
            $result['error'],
            'the zero ceiling was refused by something other than its own rule, so the merchant is '
            . 'not told what the problem is: ' . $result['error']);
        $this->assertNull($result['saved'], 'the ambiguous row was written anyway');
    }

    /**
     * AND THROUGH EVERY DOOR, NOT ONLY THE ONE THE RULE USED TO GUARD.
     *
     * The shipped gate is `$couponType !== 'percentage' && isset($request->minimum_spend)`, so a
     * blank MINIMUM or a `percentage` type skipped the whole rule. Either would still have written
     * a `maximum_spend` of 0 — a new ambiguous row, created after the ruling that forbids the
     * reading. The zero-ceiling test is therefore asked FIRST and for every type.
     *
     */
    #[DataProvider('zeroCeilingDoors')]
    public function test_no_door_writes_a_new_zero_maximum_row(string $label, array $row): void
    {
        [$merchant, $store] = $this->merchantTenant();

        $result = $this->save($merchant, $store, $row);

        $this->assertNotSame('', $result['error'],
            'the ' . $label . ' door accepted a maximum spend of 0');
        $this->assertNull($result['saved'],
            'the ' . $label . ' door wrote a coupon whose maximum_spend is 0, which the ruling says '
            . 'may never be read as unlimited and whose intent nothing can recover');
    }

    /** @return array<string,array{0:string,1:array<string,string>}> */
    public static function zeroCeilingDoors(): array
    {
        return [
            'blank minimum' => ['blank minimum', ['discount' => '5', 'min' => '', 'max' => '0']],
            'percentage type' => ['percentage type', ['type' => 'percentage', 'discount' => '10', 'min' => '10', 'max' => '0']],
            'fixed product discount' => ['fixed product discount', ['type' => 'fixed product discount', 'discount' => '5', 'min' => '10', 'max' => '0']],
            'negative maximum' => ['negative maximum', ['discount' => '5', 'min' => '10', 'max' => '-5']],
        ];
    }

    // =============================================================================================
    //  2. `J180` — A DISCOUNT EQUAL TO THE MINIMUM SPEND
    // =============================================================================================

    #[DataProvider('discountAgainstMinimum')]
    public function test_the_discount_may_now_equal_the_minimum_spend(string $discount, bool $refused): void
    {
        [$merchant, $store] = $this->merchantTenant();

        $result = $this->save($merchant, $store, ['discount' => $discount, 'min' => '50', 'max' => '100']);

        if ($refused) {
            $this->assertStringContainsString('Minimum spend', $result['error'],
                'a discount of ' . $discount . ' against a minimum spend of 50 was accepted');

            return;
        }

        $this->assertSame('', $result['error'],
            'a discount of ' . $discount . ' against a minimum spend of 50 was refused: '
            . $result['error'] . '. J180 allows a discount EQUAL to the minimum eligible spend.');
        $this->assertNotNull($result['saved'], 'the accepted coupon was not written');
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function discountAgainstMinimum(): array
    {
        return [
            'discount below the minimum' => ['49', false],
            'discount EQUAL to the minimum' => ['50', false],
            'discount above the minimum' => ['51', true],
        ];
    }

    // =============================================================================================
    //  3. `J181` — ELIGIBILITY READS THE SAME THREE STATES
    // =============================================================================================

    /** A NULL maximum is no ceiling: a basket of any size qualifies. */
    public function test_a_null_maximum_spend_puts_no_ceiling_on_the_basket(): void
    {
        [, $store] = $this->shopperTenant();
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);
        $this->storedCoupon($store, 'NOCEIL', ['maximum_spend' => null]);

        $data = $this->cartList($store, $customer, 'NOCEIL');

        $this->assertEqualsWithDelta(self::SUBTOTAL, (float) ($data['total_final_price'] ?? -1), 0.005,
            'Premise: a 120.00 basket.');
        $this->assertEqualsWithDelta(50.0, (float) ($data['total_coupon_price'] ?? -1), 0.005,
            'a coupon with no maximum spend was refused on a 120.00 basket');
    }

    /**
     * A STORED ZERO IS NOT AN UNLIMITED CEILING. This is the half of the ruling that bites at
     * eligibility, and before it a `maximum_spend` of 0 was read as "no limit" by both readers.
     */
    public function test_a_stored_zero_maximum_is_not_read_as_unlimited(): void
    {
        [, $store] = $this->shopperTenant();
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);
        $this->storedCoupon($store, 'ZEROMAX', ['maximum_spend' => 0]);

        $data = $this->cartList($store, $customer, 'ZEROMAX');

        /* THE PREMISE. An empty product_list also reports total_coupon_price = 0 with HTTP 200, so
           without this the assertion below would pass against a broken fixture. */
        $this->assertEqualsWithDelta(self::SUBTOTAL, (float) ($data['total_final_price'] ?? -1), 0.005,
            'Premise: a 120.00 basket was priced.');
        $this->assertEqualsWithDelta(0.0, (float) ($data['total_coupon_price'] ?? -1), 0.005,
            'a coupon whose maximum_spend is 0 discounted a 120.00 basket by '
            . ($data['total_coupon_price'] ?? '?') . '. The owner ruled that zero must NEVER mean '
            . 'unlimited.');
        $this->assertEqualsWithDelta(self::SUBTOTAL, (float) ($data['total_sub_price'] ?? -1), 0.005,
            'the payable was reduced by a coupon the basket does not qualify for');
    }

    /** And the shopper is told WHY, in a reason only this rule gives. */
    public function test_apply_coupon_names_the_zero_ceiling_rather_than_a_limit_nobody_set(): void
    {
        [, $store] = $this->shopperTenant();
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);
        $this->storedCoupon($store, 'ZEROMAX2', ['maximum_spend' => 0]);

        $payload = $this->applyCoupon($store, $customer, 'ZEROMAX2');

        $this->assertSame(0, (int) ($payload['status'] ?? -1),
            'apply-coupon granted a coupon whose maximum spend is 0: ' . json_encode($payload));

        /*
         * `data.message`, NOT the top-level one. `ApiResponser::error()` puts the caller's array in
         * `data` and leaves `message` at the literal `'fail'` unless a second argument is passed,
         * so the top-level key cannot carry a reason -- and an assertion against it would have
         * failed for the wrong reason while the handler was right. Measured by reading the payload
         * rather than by reading the trait.
         */
        $this->assertSame(
            __('This coupon has no usable maximum spend, so it cannot be applied. Ask the store to correct it.'),
            (string) ($payload['data']['message'] ?? ''),
            'the refusal does not name the real reason. CLAUDE.md records this exact family: the '
            . 'two arms of this gate used to emit each other\'s message, so a basket under the '
            . 'minimum was told about a maximum that was never set. Payload: '
            . json_encode($payload));
    }

    /**
     * SCOPE GUARD, AND IT IS THE REASON THE MINIMUM COLUMN IS LEFT ALONE.
     *
     * `J181` is about the MAXIMUM. A `minimum_spend` of 0 is not ambiguous: a basket subtotal is
     * never negative, so "no floor" and "a floor of zero" answer identically for every basket that
     * exists. Changing it would be an unruled business change, so it is pinned as unchanged — and
     * pinned on a basket worth something, which is where the two readings would differ if they did.
     */
    public function test_a_zero_minimum_spend_still_means_no_minimum(): void
    {
        [, $store] = $this->shopperTenant();
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);
        $this->storedCoupon($store, 'ZEROMIN', ['minimum_spend' => 0, 'maximum_spend' => null]);

        $data = $this->cartList($store, $customer, 'ZEROMIN');

        $this->assertEqualsWithDelta(50.0, (float) ($data['total_coupon_price'] ?? -1), 0.005,
            'a coupon with minimum_spend = 0 was refused. The ruling is about the MAXIMUM; nothing '
            . 'authorises changing what a zero minimum means.');
    }

    /** A positive ceiling still refuses a basket above it, and still admits one below. */
    public function test_a_positive_maximum_still_bounds_the_basket_in_both_directions(): void
    {
        [, $store] = $this->shopperTenant();
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);
        $this->storedCoupon($store, 'CAP50', ['maximum_spend' => 50]);
        $this->storedCoupon($store, 'CAP500', ['maximum_spend' => 500]);

        $above = $this->cartList($store, $customer, 'CAP50');
        $this->assertEqualsWithDelta(0.0, (float) ($above['total_coupon_price'] ?? -1), 0.005,
            'a coupon capped at 50.00 of spend discounted a 120.00 basket');

        $within = $this->cartList($store, $customer, 'CAP500');
        $this->assertEqualsWithDelta(50.0, (float) ($within['total_coupon_price'] ?? -1), 0.005,
            'a coupon capped at 500.00 of spend was refused on a 120.00 basket');
    }

    // =============================================================================================
    //  4. `J180` — THE FOUR NEGATIVES OF A ZERO-PAYABLE CHECKOUT
    // =============================================================================================

    /**
     * NEGATIVE ONE: the payable total is never below zero, at the boundary and beyond it.
     *
     * `J180` makes "spend 120, save 120" configurable, so the zero-payable order is now a product
     * state rather than an accident. The over-the-boundary row is kept beside it because the floor
     * is what makes both safe and a test of the boundary alone cannot see a missing floor.
     *
     */
    #[DataProvider('zeroPayableDiscounts')]
    public function test_a_zero_payable_order_is_never_a_negative_one(float $discount, float $expectedFinal): void
    {
        [, $store] = $this->shopperTenant();
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);
        $this->storedCoupon($store, 'ZEROPAY', [
            'discount_amount' => $discount, 'minimum_spend' => self::SUBTOTAL, 'maximum_spend' => null,
        ]);

        $order = $this->checkout($store, $customer, 'ZEROPAY');

        $this->assertNotNull($order, 'Premise: the COD checkout wrote an order.');
        $this->assertGreaterThanOrEqual(0.0, (float) $order->final_price,
            'orders.final_price is ' . $order->final_price . ' on a 120.00 basket with a '
            . $discount . ' coupon. A negative payable total is forbidden by the ruling.');
        $this->assertEqualsWithDelta($expectedFinal, (float) $order->final_price, 0.005,
            'orders.final_price is ' . $order->final_price . ', expected ' . $expectedFinal);
    }

    /** @return array<string,array{0:float,1:float}> */
    public static function zeroPayableDiscounts(): array
    {
        return [
            'discount equal to the basket' => [120.00, 0.00],
            'discount larger than the basket' => [500.00, 0.00],
        ];
    }

    /**
     * NEGATIVES TWO AND THREE: no fabricated capture and no wallet credit.
     *
     * A zero payable is exactly where "there is nothing to collect, so call it paid" gets written.
     * Owner decision D-06 already forbids it for COD, and `resolveOrderPaymentStatus()` has no
     * zero-total arm — so this case pins the absence rather than adding a guard, in the direction
     * that a later "optimisation" would break.
     */
    public function test_a_zero_payable_order_is_not_recorded_paid_and_credits_no_wallet(): void
    {
        [, $store] = $this->shopperTenant();
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);
        $this->storedCoupon($store, 'ZEROPAY2', [
            'discount_amount' => self::SUBTOTAL, 'minimum_spend' => self::SUBTOTAL, 'maximum_spend' => null,
        ]);

        $walletsBefore = DB::table('store_wallets')->sum('available_balance');

        $order = $this->checkout($store, $customer, 'ZEROPAY2');

        $this->assertNotNull($order, 'Premise: the COD checkout wrote an order.');
        $this->assertEqualsWithDelta(0.0, (float) $order->final_price, 0.005,
            'Premise: this order really is zero-payable; otherwise the three absences below are '
            . 'about an ordinary order.');

        $this->assertNotSame('paid', strtolower(trim((string) $order->payment_status)),
            'a zero-payable COD order was recorded as PAID, which is a capture nobody made. Owner '
            . 'decision D-06: COD becomes Paid only when collection is verified.');

        $this->assertSame(0, (int) DB::table('store_wallet_transactions')->count(),
            'a zero-payable order wrote a wallet movement. No money arrived.');
        $this->assertEqualsWithDelta((float) $walletsBefore,
            (float) DB::table('store_wallets')->sum('available_balance'), 0.005,
            'a merchant wallet balance moved on a zero-payable order.');

        /*
         * THE FINANCIAL RECORD, ASSERTED PRESENT RATHER THAN ASKED ABOUT.
         *
         * This read `if (Schema::hasTable('store_order_financials'))`, and
         * `GateFCoverageLedgerTest::test_no_test_creates_or_branches_on_a_gate_f_money_table`
         * refuses that: GATE F closed on 2026-11-02, so the condition can no longer be false and
         * a branch on it reads as coverage deliberately skipped -- the whole body would vanish in
         * silence if the table were ever renamed, which is exactly when these three assertions
         * matter most. Caught by the required Unit gate, not by me, and the baseline worktree is
         * what proved the failure was mine: seven of the eight Unit failures on this tree are also
         * on `HEAD` untouched, and this one was not.
         *
         * The row count is pinned at the MEASURED 1 for the same reason. A `foreach` over an empty
         * result asserts nothing and passes, so without this line the two claims below would read
         * as green on a path that had stopped writing a financial record at all.
         */
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('store_order_financials'),
            'the store_order_financials table is absent; '
            . 'database/migrations/2026_11_02_000400_create_store_order_financials_table.php '
            . 'creates it and GATE F closed on 2026-11-02.');

        $financials = DB::table('store_order_financials')->where('order_id', $order->id)->get();

        $this->assertCount(1, $financials,
            'the zero-payable COD checkout wrote ' . $financials->count() . ' financial record(s) '
            . 'where 1 was measured. The two assertions below walk this set, so a change here '
            . 'decides whether they assert anything at all.');

        foreach ($financials as $row) {
            $this->assertNotSame('paid', strtolower(trim((string) $row->payment_status)),
                'the order financial record calls a zero-payable COD order paid.');
            $this->assertEqualsWithDelta(0.0, (float) $row->paid_amount, 0.005,
                'the order financial record claims ' . $row->paid_amount . ' was collected.');
        }
    }

    /**
     * NEGATIVE FOUR: the goods going to zero does not make the carriage free.
     *
     * `free_shipping_coupon` is a SEPARATE column and a separate branch of `apply_coupon`. The
     * danger a zero-payable order introduces is that a reader starts treating "nothing to pay for
     * the goods" as "nothing to pay", so the shipping charge is asserted on a store whose plan has
     * shipping ON and a `Local pickup` method with a real cost. With shipping off the charge is 0
     * whatever happens, and the case would pass vacuously.
     */
    public function test_a_zero_payable_order_still_charges_the_shipping_it_owes(): void
    {
        [, $store] = $this->shopperTenant('on');
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);
        $this->storedCoupon($store, 'ZEROSHIP', [
            'discount_amount' => self::SUBTOTAL, 'minimum_spend' => self::SUBTOTAL,
            'maximum_spend' => null, 'free_shipping_coupon' => 0,
        ]);

        /* `Local pickup` IS LOAD-BEARING: `CartController::get_shipping_method()` picks the cost
           arm by comparing `method_name` with three hardcoded English names and charges 0 for any
           other value (GAP-262). A name the handler honours is what makes the charge exist. */
        $zone = ShippingZone::create([
            'zone_name' => 'csl zone', 'country_id' => 101, 'state_id' => 1,
            'shipping_method' => '1', 'store_id' => $store->id,
        ]);

        $method = ShippingMethod::create([
            'method_name' => 'Local pickup', 'zone_id' => $zone->id, 'cost' => self::SHIPPING,
            'calculation_type' => 'fixed', 'shipping_requires' => '1', 'store_id' => $store->id,
        ]);
        (new ShippingMethod)->flushCache();

        $order = $this->checkout($store, $customer, 'ZEROSHIP', (int) $method->id);

        $this->assertNotNull($order, 'Premise: the COD checkout wrote an order.');
        $this->assertEqualsWithDelta(self::SHIPPING, (float) $order->delivery_price, 0.005,
            'orders.delivery_price is ' . $order->delivery_price . ' where the selected method '
            . 'costs ' . self::SHIPPING . '. Premise AND finding: with it at 0 this case cannot '
            . 'tell free shipping from no shipping.');
        $this->assertEqualsWithDelta(self::SHIPPING, (float) $order->final_price, 0.005,
            'orders.final_price is ' . $order->final_price . '. The goods are fully discounted, so '
            . 'the payable is the carriage -- not zero. A coupon that is not a free-shipping coupon '
            . 'must not deliver free shipping.');
    }

    // =============================================================================================
    //  5. PERCENTAGE AND FIXED STAY DISTINGUISHED
    // =============================================================================================

    /**
     * The ruling's last clause. A `percentage` discount of 100 is the whole basket; a `flat`
     * discount of 100 is 100.00 of it. The two must not be conflated by a zero-payable path, so
     * the case drives both types on the same basket with the same NUMBER and asserts they differ.
     */
    public function test_a_percentage_discount_and_a_flat_discount_of_the_same_number_differ(): void
    {
        [, $store] = $this->shopperTenant();
        $customer = $this->shopper($store);
        $this->basketFor($store, $customer);

        $this->storedCoupon($store, 'PCT100', [
            'coupon_type' => 'percentage', 'discount_amount' => 100, 'maximum_spend' => null,
        ]);
        $this->storedCoupon($store, 'FLAT100', [
            'coupon_type' => 'flat', 'discount_amount' => 100, 'maximum_spend' => null,
        ]);

        $percentage = $this->cartList($store, $customer, 'PCT100');
        $flat = $this->cartList($store, $customer, 'FLAT100');

        $this->assertEqualsWithDelta(self::SUBTOTAL, (float) ($percentage['total_coupon_price'] ?? -1), 0.005,
            '100% of a 120.00 basket is 120.00, not ' . ($percentage['total_coupon_price'] ?? '?'));
        $this->assertEqualsWithDelta(100.0, (float) ($flat['total_coupon_price'] ?? -1), 0.005,
            'a flat 100.00 coupon on a 120.00 basket is 100.00, not '
            . ($flat['total_coupon_price'] ?? '?'));
        $this->assertNotEqualsWithDelta(
            (float) ($percentage['total_coupon_price'] ?? 0),
            (float) ($flat['total_coupon_price'] ?? 0), 0.005,
            'the two types produced the same discount from the same number, so this case cannot '
            . 'tell a percentage from a fixed amount and the ruling\'s last clause is untested');
    }

    // =============================================================================================
    //  6. THE RULE IS IN ONE PLACE, AND THE THREE STATES ARE NAMED THERE
    // =============================================================================================

    /**
     * THE SHARED EXPRESSION, ASKED DIRECTLY. The two eligibility readers and the save path all
     * route through `CouponSpendRule`, so a unit-level reading of the three states is what stops
     * one of them growing its own copy -- which is the defect `GAP-525` was.
     *
     */
    #[DataProvider('maximumStates')]
    public function test_the_shared_rule_names_the_three_states_of_the_maximum($stored, string $expected): void
    {
        $this->assertSame($expected, CouponSpendRule::maximumState($stored),
            'the shared rule reads ' . var_export($stored, true) . ' as something other than '
            . $expected);
    }

    /** @return array<string,array{0:mixed,1:string}> */
    public static function maximumStates(): array
    {
        return [
            'null is no maximum' => [null, CouponSpendRule::MAXIMUM_NONE],
            'blank is no maximum' => ['', CouponSpendRule::MAXIMUM_NONE],
            'zero is not a ceiling' => [0, CouponSpendRule::MAXIMUM_NOT_A_CEILING],
            'string zero is not a ceiling' => ['0', CouponSpendRule::MAXIMUM_NOT_A_CEILING],
            'zero point zero is not a ceiling' => [0.0, CouponSpendRule::MAXIMUM_NOT_A_CEILING],
            'a negative is not a ceiling' => [-5, CouponSpendRule::MAXIMUM_NOT_A_CEILING],
            'text is not a ceiling' => ['abc', CouponSpendRule::MAXIMUM_NOT_A_CEILING],
            'a positive integer is the ceiling' => [100, CouponSpendRule::MAXIMUM_CEILING],
            'a positive string is the ceiling' => ['100', CouponSpendRule::MAXIMUM_CEILING],
        ];
    }

    /**
     * AND `null <= $x` IS THE DEFECT CLASS, SO IT IS ASSERTED AS A PREMISE RATHER THAN BELIEVED.
     *
     * The whole of `J181` exists because PHP 8.3 evaluates `null <= '5'` as TRUE, which turned a
     * blank field into a refusal. If that ever stops being true the rule below is being read
     * against a language this file does not describe.
     */
    public function test_the_php_comparison_this_ruling_turns_on_still_behaves_as_recorded(): void
    {
        $this->assertTrue(null <= '5',
            'premise: `null <= \'5\'` is TRUE in this PHP. That is why a blank maximum spend used '
            . 'to refuse the save.');
        $this->assertFalse('10' > '10',
            'premise: a loose comparison of two equal numeric strings is not "greater". J180 rests '
            . 'on it.');
    }
}
