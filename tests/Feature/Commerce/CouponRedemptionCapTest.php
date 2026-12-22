<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Services\CouponRedemptionGuard;
use App\Services\CouponRedemptionRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `P04-P2-02` — THE COUPON CAP AS A DECISION, AND THE HALF OF IT THIS ENGINE CAN HOLD.
 * =================================================================================================
 *
 * Every coupon cap in this application is a COUNT on `user_coupons`: `coupons.coupon_limit` through
 * `Coupon::applyUsageLimit()`, `coupons.coupon_limit_user` through `Coupon::usesByCustomer()`. The
 * row that makes either true is INSERTed later, by `CouponRedemptionRecorder::record()`, inside the
 * order writer's transaction. Nothing made the read and the write one decision, and neither
 * `user_coupons` nor `order_coupon_details` carries a unique index of any kind.
 *
 * **WHAT THIS FILE IS NOT.** It is **not** the evidence that the cap was overspendable, and it
 * cannot be: this suite runs on SQLite `:memory:`, which is a single writer and compiles
 * `lockForUpdate()` to nothing, so the losing branch of a contended redemption is unreachable here
 * and a sequential "redeem twice" test passes against the unfixed code. That evidence is
 * `tests/Support/Security/bin/verify-coupon-redemption-cap-on-mysql.php`, which drives 8 concurrent
 * processes against a real MariaDB. **Measured there: 8 redemptions against `coupon_limit = 1`, 8
 * against `coupon_limit_user = 1`, and 8 `order_coupon_details` rows for ONE order — and exactly 1
 * of each with the guard in place.**
 *
 * **AND THE REFUSAL BRANCH IS UNREACHABLE SEQUENTIALLY ON PURPOSE.** `apply_coupon()`'s preview and
 * `CouponRedemptionGuard::claim()` count the same rows of the same table, so in a single-threaded
 * request they cannot disagree — which is the preview/charge agreement the codebase has already
 * paid for twice. A refusal happens only when a rival commits between them. So the route cases
 * below drive the handler's half of that branch — the rollback, the message, no order written —
 * through a stand-in guard, and say so rather than implying the race is being tested.
 *
 * WHAT IS GENUINELY DECIDABLE HERE, and is therefore what this file holds:
 *
 *   1. the guard's four verdicts, including the two traps the cap vocabulary carries
 *      (`coupon_limit = 0` means NO limit, and an order must not be refused by its own redemption);
 *   2. its tenant predicate — another store's code is not a coupon here;
 *   3. the handler wiring: a refused claim writes NO order and answers a translated message with no
 *      new 401 and no new 500 on a path the shipped Flutter app calls;
 *   4. the exact minor-unit arithmetic the recorder writes;
 *   5. a structural ratchet on **which reads are locking**, because the one thing a later reader is
 *      most likely to do is delete `lockForUpdate()` from a COUNT as redundant beside an explicit
 *      row lock. On a real engine that single edit restores the overspend — measured, 7 of 8 — and
 *      no SQLite test can fail for it.
 */
final class CouponRedemptionCapTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    /** One product, priced so a 10% coupon is an unambiguous 10.00. */
    private const BASKET = 100.00;

    protected function setUp(): void
    {
        parent::setUp();

        // Both writers mail the shopper and the store owner on success.
        Mail::fake();
    }

    /** @return array<string, array{0: string}> the two writers every storefront and mobile client calls */
    public static function writers(): array
    {
        return [
            'place-order' => ['place-order'],
            'order-save' => ['order-save'],
        ];
    }

    /**
     * A store with everything the two writers dereference, and a shopper with a one-line basket.
     *
     * The same shape as `ApiCouponRedemptionRecordingTest::checkout()`, which is the file that
     * established these writers record at all.
     *
     * @return array{0: \App\Models\Store, 1: Customer, 2: int} store, shopper, shipping id
     */
    private function checkout(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'cap-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'Cap', 'last_name' => 'Shopper',
            'email' => 'cap-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $this->fillBasket($store, $customer);

        return [$store, $customer, $shippingId];
    }

    private function fillBasket($store, Customer $customer): void
    {
        $product = Product::forceCreate([
            'name' => 'cap-' . uniqid(), 'slug' => 'cap-' . uniqid(),
            'product_stock' => 50, 'track_stock' => 1, 'variant_product' => 0,
            'price' => self::BASKET, 'sale_price' => self::BASKET,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => self::BASKET, 'store_id' => $store->id,
        ]);
    }

    /** A genuine 10%-off coupon of this store. */
    private function coupon($store, array $overrides = []): object
    {
        $id = DB::table('coupons')->insertGetId(array_merge([
            'coupon_name' => 'CAP10', 'coupon_code' => 'CAP10-' . strtoupper(substr(uniqid(), -6)),
            'coupon_type' => 'percentage', 'discount_amount' => 10,
            'coupon_limit' => 100, 'coupon_limit_user' => 100,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides));

        return DB::table('coupons')->where('id', $id)->first();
    }

    /**
     * One prior redemption, written RAW because that is what the caps count and what the guard
     * reads. `$email` lands on `order_billing_details`, which is the legacy per-user attribution.
     */
    private function priorRedemption($store, int $couponId, ?int $customerId, ?string $email = null): int
    {
        /*
         * TWO COLUMNS, TWO DIFFERENT ANSWERS FOR "SOMEBODY ELSE", and the schema insists on it:
         * `orders.customer_id` is NOT NULL (so 0), while `user_coupons.user_id` carries a FOREIGN
         * KEY (to `users` on SQLite, re-pointed to `customers` by the MySQL-only 2024_05_29
         * migration) and is NULLABLE -- so 0 is refused there and null is the unattributed
         * redemption. That is exactly the row this case wants: it counts against the TOTAL cap and
         * against nobody's personal allowance.
         */
        $orderId = (int) DB::table('orders')->insertGetId([
            'product_order_id' => 'CAP-PRIOR-' . uniqid(), 'product_json' => json_encode([]),
            'product_price' => self::BASKET, 'delivery_price' => 0, 'tax_price' => 0,
            'coupon_price' => 10.0, 'final_price' => 90.0, 'currency_code' => 'USD',
            'payment_type' => 'cod', 'payment_status' => 'Unpaid',
            'store_id' => $store->id, 'customer_id' => $customerId ?? 0,
            'order_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        if ($email !== null) {
            DB::table('order_billing_details')->insert([
                'order_id' => $orderId, 'email' => $email,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('user_coupons')->insert([
            'user_id' => $customerId, 'coupon_id' => $couponId, 'amount' => 10.0,
            'order_id' => $orderId, 'date_used' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $orderId;
    }

    /** Drive the real route with a real Sanctum token. `coupon_info` carries only the code. */
    private function order(string $path, $store, Customer $customer, int $shippingId, ?string $code = null)
    {
        $body = [
            'customer_id' => $customer->id,
            'billing_info' => [
                'firstname' => 'Cap', 'lastname' => 'Shopper', 'email' => 'cap@example.test',
                'billing_user_telephone' => '555111222',
                'billing_address' => 'Street', 'billing_postecode' => '11111',
                'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
                'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
            'payment_type' => 'cod',
            'delivery_id' => $shippingId,
            'method_id' => $shippingId,
        ];

        if ($code !== null) {
            $body['coupon_info'] = ['coupon_code' => $code];
        }

        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('cap')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/' . $path, $body);
    }

    /**
     * A stand-in guard that always answers one verdict, and COUNTS its calls.
     *
     * The call count matters as much as the verdict: without it a route case passes identically if
     * the handler never consults the guard at all and refuses for some unrelated reason, which is
     * the "passes for the wrong reason" shape this project treats as the dangerous one.
     */
    private function alwaysRefuses(string $verdict): object
    {
        $double = new class($verdict) extends CouponRedemptionGuard
        {
            public int $calls = 0;

            public function __construct(private string $verdict)
            {
            }

            public function claim(
                \App\Models\Store $store,
                ?string $code,
                ?int $customerId = null,
                ?string $email = null,
                ?int $excludeOrderId = null,
            ): string {
                $this->calls++;

                return $this->verdict;
            }
        };

        $this->app->instance(CouponRedemptionGuard::class, $double);

        return $double;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE GUARD'S OWN VERDICTS
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_coupon_within_its_caps_is_claimable(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 2, 'coupon_limit_user' => 2]);

        $this->assertSame(
            CouponRedemptionGuard::OK,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email
            )),
            'a coupon with two of each allowance left refused its first redemption'
        );
    }

    public function test_the_total_cap_refuses_once_its_allowance_is_written(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 1, 'coupon_limit_user' => 0]);

        // Somebody else's redemption -- a different customer, so only the TOTAL cap can refuse.
        $this->priorRedemption($store, (int) $coupon->id, null);

        $this->assertSame(
            CouponRedemptionGuard::TOTAL_SPENT,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email
            )),
            '`coupon_limit = 1` admitted a second redemption'
        );
    }

    public function test_the_per_user_cap_refuses_the_same_shopper_and_not_a_different_one(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 0, 'coupon_limit_user' => 1]);

        $this->priorRedemption($store, (int) $coupon->id, (int) $customer->id);

        $this->assertSame(
            CouponRedemptionGuard::USER_SPENT,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email
            )),
            '`coupon_limit_user = 1` admitted the same shopper twice'
        );

        // THE CONTROL. The cap is per shopper, so a different principal must still be admitted --
        // otherwise this case would also pass for a guard that simply refuses whenever any row
        // exists, which is a total cap wearing a per-user label.
        $other = Customer::forceCreate([
            'first_name' => 'Other', 'last_name' => 'Shopper',
            'email' => 'other-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $this->assertSame(
            CouponRedemptionGuard::OK,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $other->id, $other->email
            )),
            'a per-user cap refused a shopper who has never used the coupon'
        );
    }

    public function test_the_legacy_billing_email_attribution_still_counts_against_the_per_user_cap(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 0, 'coupon_limit_user' => 1]);

        /*
         * A row with NO `user_id` -- the shape `user_coupons` carried before `P1-ORD-01` made the
         * column server-derived -- attributed only by `order_billing_details.email`. The guard must
         * take the HIGHER of the two counts, as `Coupon::usesByCustomer()` does, or an old
         * redemption stops counting and the cap quietly widens for long-standing shoppers.
         */
        $this->priorRedemption($store, (int) $coupon->id, null, strtoupper($customer->email));

        $this->assertSame(
            CouponRedemptionGuard::USER_SPENT,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email
            )),
            'a redemption attributed only by billing e-mail was not counted, so the per-user cap widened'
        );
    }

    /**
     * F-1, INDEPENDENT REVIEW 2026-12-06. The e-mail limb counted JOIN ROWS, so a second
     * `order_billing_details` row for ONE order made one redemption count twice.
     *
     * `order_billing_details` carries no index and no uniqueness of any kind, so two rows for one
     * order are not an exotic state. `Coupon::usesByCustomer()` -- the comparison this limb is
     * required to restate -- takes at most ONE e-mail per redemption row
     * (`PerUsesCouponCount()` ends in `->pluck('email')->first()`), so the preview counts 1 here.
     *
     * AND `coupon_limit_user = 2` IS LOAD-BEARING: at 1, one row and two rows give the same
     * verdict, which is why every other per-user case in this file could not see this. The harm is
     * a refusal the preview did not make -- `claim()` answers `USER_SPENT` after `apply_coupon()`
     * has said "applied successfully", and both writers then roll back the whole ORDER.
     */
    public function test_a_duplicate_billing_row_does_not_multiply_the_per_user_count(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 0, 'coupon_limit_user' => 2]);

        $orderId = $this->priorRedemption($store, (int) $coupon->id, null, strtoupper($customer->email));

        DB::table('order_billing_details')->insert([
            'order_id' => $orderId, 'email' => $customer->email,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(
            2,
            (int) DB::table('order_billing_details')->where('order_id', $orderId)->count(),
            'premise: this case needs two billing rows for the one order'
        );

        $this->assertSame(
            CouponRedemptionGuard::OK,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email
            )),
            'a second billing row for ONE order spent a two-per-shopper allowance, so the guard '
            . 'refused an order the preview had already accepted'
        );
    }

    /**
     * F-1, second arm. `user_coupons.order_id` defaults to 0 with its foreign key commented out,
     * and `order_billing_details.order_id` defaults to 0 as well -- so a redemption row carrying
     * the default joined EVERY tenant's orphaned billing rows, and another store's row could spend
     * this shopper's allowance.
     *
     * The guard must not count it. The preview's own lookup is equally degenerate and has no such
     * exclusion, so it refuses first -- which is the harmless direction: the shopper is told the
     * coupon is unavailable before a discount is shown, rather than losing a whole order after it.
     */
    public function test_an_orphaned_billing_row_cannot_spend_this_shoppers_allowance(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 0, 'coupon_limit_user' => 1]);

        /* A redemption of THIS coupon with no order recorded -- the table's own default. */
        DB::table('user_coupons')->insert([
            'user_id' => null, 'coupon_id' => (int) $coupon->id, 'amount' => 10.0,
            'order_id' => 0, 'date_used' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* Somebody else's orphaned billing row, carrying this shopper's e-mail. */
        DB::table('order_billing_details')->insert([
            'order_id' => 0, 'email' => $customer->email,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(
            CouponRedemptionGuard::OK,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email
            )),
            'an orphaned billing row joined on the default order id spent this shopper allowance'
        );
    }

    public function test_a_zero_total_limit_means_no_limit_and_not_an_exhausted_coupon(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 0, 'coupon_limit_user' => 0]);

        /*
         * `P1-ORD-01`'s trap, and it cost every brand-new coupon once already: `coupon_limit`
         * DEFAULTS to 0 and `Coupon::applyUsageLimit()` reads 0 as "no total limit". A guard that
         * read `uses >= 0` as exhausted would refuse every coupon a merchant ever created.
         */
        $this->priorRedemption($store, (int) $coupon->id, null);
        $this->priorRedemption($store, (int) $coupon->id, null);

        $this->assertSame(
            CouponRedemptionGuard::OK,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email
            )),
            '`coupon_limit = 0` was read as an exhausted coupon rather than as no limit'
        );
    }

    public function test_an_order_is_not_refused_by_its_own_redemption(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 1, 'coupon_limit_user' => 1]);

        $ownOrder = $this->priorRedemption($store, (int) $coupon->id, (int) $customer->id, $customer->email);

        // Without the exclusion a retry of ONE order is refused by the row that order itself wrote,
        // which would turn a safe retry into a lost coupon.
        $this->assertSame(
            CouponRedemptionGuard::OK,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email, $ownOrder
            )),
            'an order was refused by its own redemption, so a retry loses the discount'
        );

        // THE CONTROL: without the exclusion the same state refuses, so the case above is really
        // measuring the exclusion and not an empty table.
        $this->assertSame(
            CouponRedemptionGuard::TOTAL_SPENT,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $store, $coupon->coupon_code, $customer->id, $customer->email
            )),
            'the same state did not refuse without the exclusion, so the exclusion proves nothing'
        );
    }

    public function test_another_stores_coupon_code_is_not_a_coupon_here(): void
    {
        [$storeA, $customerA] = $this->checkout();
        [$storeB] = $this->checkout();

        $foreign = $this->coupon($storeB, ['coupon_limit' => 1]);

        /*
         * `Coupon` is in no `scoped_models` entry and carries no global scope, so NOTHING underneath
         * supplies a tenant predicate -- the guard's own `where('store_id', ...)` is the only thing
         * between a posted code and another merchant's promotion.
         */
        $this->assertSame(
            CouponRedemptionGuard::NO_COUPON,
            DB::transaction(fn () => (new CouponRedemptionGuard())->claim(
                $storeA, $foreign->coupon_code, $customerA->id, $customerA->email
            )),
            "another store's coupon code resolved here, so the guard reaches across tenants"
        );
    }

    public function test_premise_the_guard_knows_whether_it_is_inside_a_transaction(): void
    {
        /*
         * The failure mode of calling `claim()` outside a transaction is not an error: it is a lock
         * taken and released before it protects anything, which no test could otherwise see. The
         * harness measures what that costs; this asserts the guard can tell.
         *
         * **AND THE "OUTSIDE" CASE IS UNOBSERVABLE IN THIS SUITE, which is worth writing down
         * because it is a trap for any transaction-depth assertion here.** `RefreshDatabase` wraps
         * every test in a transaction of its own, so `DB::transactionLevel()` is already 1 before
         * the first line of a test body runs and nothing a test can do short of rolling the
         * fixture back brings it to 0. The first draft of this case asserted `assertFalse(...)` and
         * failed against CORRECT code, which is the useful half of the reading.
         *
         * **AND THE DOCBLOCK USED TO CLAIM MORE THAN THE CASE HELD** (independent review,
         * 2026-12-06): it said *"a method returning `true` unconditionally fails the nested
         * comparison below"*, and it does not. Under `RefreshDatabase` all three assertions below
         * reduce to `true`, so `takesLockInside() { return true; }` passes every one of them. What
         * the three assertions genuinely hold is that the guard AGREES WITH THE CONNECTION at both
         * nesting depths this suite can produce -- which is worth asserting and is not the same
         * claim. The constant is excluded by the fourth assertion instead, which reads the method's
         * own body: a structural check, stated as one rather than dressed as a behavioural one.
         */
        $guard = new CouponRedemptionGuard();

        $this->assertGreaterThan(0, DB::transactionLevel(),
            'RefreshDatabase is no longer wrapping this test, so the reasoning above needs re-measuring');
        $this->assertSame(DB::transactionLevel() > 0, $guard->takesLockInside(),
            'the guard disagreed with the connection about whether a transaction is open');
        $this->assertTrue(
            DB::transaction(fn () => $guard->takesLockInside()),
            'the guard did not see the transaction it was called inside'
        );

        $bodies = [];

        foreach ($this->methodsIn('app/Services/CouponRedemptionGuard.php') as $method) {
            $bodies[$method['name']] = $this->codeOnly($method['body']);
        }

        $this->assertArrayHasKey('takesLockInside', $bodies,
            'the guard no longer declares takesLockInside(), so this premise is measuring nothing');
        $this->assertStringContainsString('DB::transactionLevel()', $bodies['takesLockInside'],
            'takesLockInside() no longer asks the connection, so the three assertions above are satisfied by a constant');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE HANDLER WIRING — driven through the live routes with a stand-in guard, because the real
     * refusal happens only under contention (see the class header)
     * ---------------------------------------------------------------------------------------------
     */

    /** @dataProvider writers */
    public function test_premise_the_writer_creates_a_coupon_order_for_this_basket(string $path): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 100, 'coupon_limit_user' => 100]);

        $this->order($path, $store, $customer, $shippingId, $coupon->coupon_code);

        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            "`{$path}` wrote no order for this fixture, so the refusal cases below would pass vacuously");
        $this->assertSame(1, (int) DB::table('user_coupons')->where('coupon_id', $coupon->id)->count(),
            "`{$path}` recorded no redemption, so there is no cap for the guard to be deciding about");
    }

    /** @dataProvider writers */
    public function test_a_refused_claim_writes_no_order_at_all(string $path): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 100, 'coupon_limit_user' => 100]);

        $double = $this->alwaysRefuses(CouponRedemptionGuard::TOTAL_SPENT);

        $response = $this->order($path, $store, $customer, $shippingId, $coupon->coupon_code);

        $this->assertSame(1, $double->calls,
            "`{$path}` did not consult the guard, so whatever it answered was decided elsewhere");
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            "`{$path}` committed an order whose coupon claim was refused -- the rollback did not happen");
        $this->assertSame(0, (int) DB::table('user_coupons')->where('coupon_id', $coupon->id)->count(),
            'a refused claim still burned the shopper\'s allowance');
        $this->assertSame(0, (int) DB::table('order_coupon_details')->where('coupon_id', $coupon->id)->count(),
            'a refused claim still printed a coupon on an order that was never written');

        /*
         * NO NEW 401 AND NO NEW 500 ON A PATH THE SHIPPED FLUTTER APP CALLS. `ApiResponser::error()`
         * answers HTTP 200 with `status: 0`, and the app forces a logout on ANY 401 -- so a refusal
         * that arrived as 401 would sign the shopper out, and one that arrived as 500 would look
         * like an outage. Asserted, because the refusal is a new branch on a live route.
         */
        $response->assertStatus(200);
        $this->assertSame(0, (int) ($response->json('status') ?? -1),
            'the refusal did not use the error envelope the clients read');
        $this->assertStringContainsString('fully redeemed', (string) $response->json('data.message'),
            'the refusal did not name the exhausted cap');

        /*
         * ── F1. THE THREE THINGS A REFUSAL USED TO KEEP ─────────────────────────────────────────
         *
         * Independent review, 2026-12-06. This case used to end at the line above, and that made it
         * **blind to the defect it looks like it covers**: with `stock_management = 'on'`,
         * `product_stock = 50` and `qty = 1` every assertion above passes identically with the
         * product left at 49, the cart row gone and the intake claim still held. The stock
         * decrements and the 120-second claim happen OUTSIDE and BEFORE the transaction the guard
         * runs in, so `DB::rollBack()` reaches neither of them. The basket was the third until
         * 2026-12-22; it is now emptied inside the transaction and simply stays.
         *
         * Each of the three is asserted against its own figure.
         */
        $this->assertSame(50, (int) DB::table('products')->where('store_id', $store->id)->value('product_stock'),
            'the refusal left the shopper\'s stock decremented: `restoreStockDecrements()` did not run');

        $this->assertSame(1, (int) DB::table('carts')->where('store_id', $store->id)->where('customer_id', $customer->id)->count(),
            'the refusal left the shopper with an empty basket as well as no order');
        $this->assertSame(1, (int) DB::table('carts')->where('store_id', $store->id)->where('customer_id', $customer->id)->value('qty'),
            'the basket was restored with the wrong quantity');

        /*
         * THE CLAIM, AND IT IS THE PART THAT HURT MOST: `storefrontIntakeFingerprint()` excludes the
         * coupon, so a claim left at `'writing'` refuses the shopper's next attempt WITH OR WITHOUT
         * the coupon for the full 120 seconds -- F276's own defect arriving through F276's own
         * mechanism.
         *
         * IT IS READ OUT OF THE CACHE, and until 2026-12-22 that was the only way to see it: the
         * line used to be deleted and put back under a NEW id, the fingerprint names each line by
         * its id, so a retry never met the stale claim and passed against the leak (measured: 26
         * assertions, 0 failures). The line now keeps its id, so the retry below can tell as well.
         */
        $this->assertSame([], $this->heldIntakeClaims(),
            'the refusal left a storefront intake claim at \'writing\', so this shopper\'s next '
            . 'checkout is refused as a duplicate for up to 120 seconds -- with or without the coupon');

        $this->app->forgetInstance(CouponRedemptionGuard::class);

        $this->assertSame(1, (int) $this->order($path, $store, $customer, $shippingId, $coupon->coupon_code)->json('status'),
            'the same basket sent again is an order');
        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count());
    }

    /**
     * Every cache entry still holding the storefront intake claim's `'writing'` marker.
     *
     * Reflection into `ArrayStore::$storage`, deliberately, and only in a test: the claim is a cache
     * key computed from a private trait method, so there is no public way to name it, and the
     * alternative -- re-deriving the fingerprint here -- would assert a copy of the implementation
     * rather than the implementation. Keyed on the VALUE (`'writing'`), which is the safe-set
     * direction: it catches a leaked claim under any key, including one whose shape changes.
     */
    private function heldIntakeClaims(): array
    {
        $store = Cache::store()->getStore();

        if (! $store instanceof \Illuminate\Cache\ArrayStore) {
            $this->fail('CACHE_STORE is no longer the array store, so this assertion cannot read the claim');
        }

        $property = new \ReflectionProperty(\Illuminate\Cache\ArrayStore::class, 'storage');
        $property->setAccessible(true);

        $held = [];

        foreach ((array) $property->getValue($store) as $key => $entry) {
            $value = is_array($entry) ? ($entry['value'] ?? null) : $entry;

            if ($value === 'writing') {
                $held[] = (string) $key;
            }
        }

        return $held;
    }

    /**
     * A CHECK THAT BREAKS DOWN ENDS ITS TRANSACTION LIKE ANY OTHER FAILURE OF THE WRITE.
     *
     * The check waits for the coupon's row, so with a popular coupon it can wait longer than the
     * server allows. It stood between `beginTransaction()` and the `try` that ends the transaction: the
     * goods were then given back INSIDE a transaction nobody finished, and the closing connection took
     * them away again, together with the release of the intake claim.
     *
     * @dataProvider writers
     */
    public function test_a_coupon_check_that_breaks_down_leaves_no_transaction_open(string $path): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 100, 'coupon_limit_user' => 100]);

        $this->app->instance(CouponRedemptionGuard::class, new class extends CouponRedemptionGuard
        {
            public function claim(...$arguments): string
            {
                throw new \RuntimeException('Lock wait timeout exceeded');
            }
        });

        $open = DB::transactionLevel();

        $this->order($path, $store, $customer, $shippingId, $coupon->coupon_code)->assertStatus(500);

        $this->assertSame($open, DB::transactionLevel(),
            "`{$path}` answered with its transaction still open, so whatever it gave back is undone when the connection closes");
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count());
        $this->assertSame(50, (int) DB::table('products')->where('store_id', $store->id)->value('product_stock'));
        $this->assertSame(1, (int) DB::table('carts')->where('customer_id', $customer->id)->count());
        $this->assertSame([], $this->heldIntakeClaims());
    }

    /** @dataProvider writers */
    public function test_the_per_user_refusal_names_the_per_user_cap(string $path): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 100, 'coupon_limit_user' => 100]);

        $this->alwaysRefuses(CouponRedemptionGuard::USER_SPENT);

        $response = $this->order($path, $store, $customer, $shippingId, $coupon->coupon_code);

        $response->assertStatus(200);
        $this->assertStringContainsString('usage limit', (string) $response->json('data.message'),
            'the per-user refusal did not name the per-user cap, so the two caps are indistinguishable to a shopper');
        $this->assertSame(0, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'the per-user refusal committed an order anyway');
    }

    /** @dataProvider writers */
    public function test_a_claim_that_finds_no_coupon_changes_nothing_about_the_order(string $path): void
    {
        [$store, $customer, $shippingId] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_limit' => 100, 'coupon_limit_user' => 100]);

        /*
         * `NO_COUPON` is not a refusal. The recorder already answers null for a code it cannot
         * resolve and the order stands -- so the guard must not turn an unresolvable code into a
         * lost checkout. This is the case that would break if somebody simplified the handler to
         * "refuse unless OK".
         */
        $this->alwaysRefuses(CouponRedemptionGuard::NO_COUPON);

        $this->order($path, $store, $customer, $shippingId, $coupon->coupon_code);

        $this->assertSame(1, (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'a NO_COUPON verdict refused the order, which turns an unresolvable code into a lost checkout');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE ARITHMETIC, IN MINOR UNITS
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_recorder_writes_the_discount_and_the_remainder_in_exact_minor_units(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store, ['coupon_type' => 'flat', 'discount_amount' => 7.33]);

        $orderId = (int) DB::table('orders')->insertGetId([
            'product_order_id' => 'CAP-ARITH-' . uniqid(), 'product_json' => json_encode([]),
            'product_price' => 100.00, 'delivery_price' => 0, 'tax_price' => 0,
            'coupon_price' => 7.33, 'final_price' => 92.67, 'currency_code' => 'USD',
            'payment_type' => 'cod', 'payment_status' => 'Unpaid',
            'store_id' => $store->id, 'customer_id' => $customer->id,
            'order_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $order = new \App\Models\Order();
        $order->id = $orderId;
        $order->product_order_id = 'CAP-ARITH';
        $order->exists = true;

        DB::transaction(fn () => (new CouponRedemptionRecorder())->record(
            $order, $store, $coupon->coupon_code, 7.33, 92.67, (int) $customer->id, 7.33
        ));

        $row = DB::table('order_coupon_details')->where('order_id', $orderId)->first();
        $minor = fn ($value): int => (int) round(((float) $value) * 100);

        $this->assertNotNull($row, 'the recorder wrote no row, so there is no arithmetic to check');
        $this->assertSame(733, $minor($row->coupon_discount_amount), 'the discount is not exactly 7.33');
        $this->assertSame(9267, $minor($row->coupon_final_amount), 'the remainder is not exactly 92.67');
        $this->assertSame(10000, $minor($row->coupon_discount_amount) + $minor($row->coupon_final_amount),
            'the discount and the remainder do not reconstruct the 100.00 basket');
        $this->assertSame(733, $minor($row->applied_discount_amount),
            'the refund-entitlement cap is not exactly the discount that was taken');
        $this->assertSame(733, $minor(DB::table('user_coupons')->where('order_id', $orderId)->value('amount')),
            'the redemption row records a different amount from the detail row');
    }

    public function test_the_recorder_counts_one_order_once_however_often_it_is_called(): void
    {
        [$store, $customer] = $this->checkout();
        $coupon = $this->coupon($store);

        $orderId = (int) DB::table('orders')->insertGetId([
            'product_order_id' => 'CAP-IDEM-' . uniqid(), 'product_json' => json_encode([]),
            'product_price' => 100.00, 'delivery_price' => 0, 'tax_price' => 0,
            'coupon_price' => 10.0, 'final_price' => 90.0, 'currency_code' => 'USD',
            'payment_type' => 'cod', 'payment_status' => 'Unpaid',
            'store_id' => $store->id, 'customer_id' => $customer->id,
            'order_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $order = new \App\Models\Order();
        $order->id = $orderId;
        $order->product_order_id = 'CAP-IDEM';
        $order->exists = true;

        for ($i = 0; $i < 3; $i++) {
            DB::transaction(fn () => (new CouponRedemptionRecorder())->record(
                $order, $store, $coupon->coupon_code, 10.0, 90.0, (int) $customer->id, 10.0
            ));
        }

        /*
         * SEQUENTIAL ONLY, AND THAT IS STATED RATHER THAN LEFT TO BE ASSUMED: this passes against
         * the pre-lock code too, because SQLite is a single writer. It is here so that a change
         * which breaks idempotence OUTRIGHT is caught cheaply; the concurrent half is the harness's.
         */
        $this->assertSame(1, (int) DB::table('order_coupon_details')->where('order_id', $orderId)->count(),
            'three calls for one order wrote more than one detail row');
        $this->assertSame(1, (int) DB::table('user_coupons')->where('order_id', $orderId)->count(),
            'three calls for one order counted more than once against the cap');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE STRUCTURAL RATCHET — which reads are LOCKING
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * A method body with its comments removed.
     *
     * `StripsSourceComments` works on a FILE and these censuses work per METHOD, so the stripping
     * happens here. It is not optional: both classes' docblocks discuss `lockForUpdate()`,
     * `DB::table()` and `Coupon::query()` at length while explaining why each is or is not used, so
     * every assertion below would be satisfiable — or breakable — by the prose about the thing it
     * measures. That is CLAUDE.md §3's comment-census trap, and it would land in the paragraph that
     * warns about it.
     */
    private function codeOnly(string $body): string
    {
        return (string) preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', $body);
    }

    /**
     * EVERY READ WHOSE ANSWER THE DECISION DEPENDS ON IS A LOCKING READ.
     *
     * This is the one property of the fix that no behavioural test on SQLite can hold, and it is
     * also the most likely thing for a later reader to undo, because `lockForUpdate()` on a COUNT
     * looks redundant beside an explicit row lock three lines above it. **It is not: measured on
     * MariaDB 10.11, removing it restores the overspend (7 of 8 children redeemed a
     * `coupon_limit = 1` coupon), because InnoDB's default REPEATABLE READ answers a plain read
     * from the snapshot pinned by the transaction's FIRST consistent read — which happens before
     * the lock exists.** The harness keeps that half-locked shape as a live control; this keeps the
     * source honest between harness runs.
     *
     * Keyed on METHOD NAMES rather than line numbers, per CLAUDE.md §3, and comments are stripped
     * per body — both of these classes' docblocks discuss `lockForUpdate()` at length, so a census
     * reading comments would be satisfied by the prose about the thing it is counting.
     */
    public function test_every_read_the_cap_decision_rests_on_is_a_locking_read(): void
    {
        $expected = [
            'app/Services/CouponRedemptionGuard.php' => [
                // the serialisation point, then the two cap counts (the per-user one counts twice:
                // by principal and by the legacy billing e-mail)
                'claim' => 1,
                'totalUses' => 1,
                'userUses' => 2,
            ],
            'app/Services/CouponRedemptionRecorder.php' => [
                // the same serialisation point, then the idempotence check
                'record' => 2,
            ],
        ];

        foreach ($expected as $file => $perMethod) {
            $bodies = [];

            foreach ($this->methodsIn($file) as $method) {
                $bodies[$method['name']] = $this->codeOnly($method['body']);
            }

            foreach ($perMethod as $name => $count) {
                $this->assertArrayHasKey($name, $bodies,
                    "{$file} no longer declares {$name}(), so this ratchet is measuring nothing");
                $this->assertSame($count, substr_count($bodies[$name], 'lockForUpdate('),
                    "{$file}::{$name}() has {$count} locking read(s) in the design and a different "
                    . 'number in the code. A plain read here answers the pre-lock snapshot under '
                    . 'REPEATABLE READ, which is measured to restore the overspend.');
            }
        }
    }

    /**
     * AND THE LOCK AND THE COUNTS GO THROUGH `DB::table()`, NOT THROUGH THE MODELS.
     *
     * `Coupon`, `UserCoupon` and `OrderCouponDetail` are all `Cachable`. An Eloquent read can be
     * answered from the model cache with no statement reaching the server — and a
     * `SELECT ... FOR UPDATE` served from a cache takes NO LOCK, silently. Under
     * `CACHE_STORE=database` that cache is shared between the very processes the lock serialises.
     */
    /**
     * TWO THINGS THE OCCURRENCE COUNT ABOVE CANNOT SEE, both found by independent review.
     *
     * The ratchet above counts `lockForUpdate(` per method, so it is satisfied by a lock in the
     * WRONG PLACE as long as the number is right — and both of these are exactly that:
     *
     *   - **F2.** Moving `userUses()`'s lock back onto the JOIN keeps the count at two and turns the
     *     lock set into every tenant's `order_billing_details` rows, because that table has no index
     *     and InnoDB locks every row a locking read EXAMINES. Measured on MariaDB; invisible to
     *     SQLite, which has no lock sets to inspect.
     *   - **the Cachable thresholds.** Reading `coupon_limit` back off the Eloquent model keeps
     *     every lock exactly where it is and makes the decision compare the locked row's COUNTS
     *     against a possibly cached row's LIMITS.
     *
     * Both are asserted on the source because neither has a behavioural signature this engine can
     * produce, and both are stated as structural rather than dressed as behavioural.
     */
    public function test_no_lock_sits_on_a_join_and_the_limits_come_off_the_locked_row(): void
    {
        $bodies = [];

        foreach ($this->methodsIn('app/Services/CouponRedemptionGuard.php') as $method) {
            $bodies[$method['name']] = $this->codeOnly($method['body']);
        }

        /*
         * Per STATEMENT, not per method: a method may legitimately hold a locking read AND a join,
         * as `userUses()` now does. What must never happen is both in ONE statement.
         */
        foreach ($bodies as $name => $body) {
            foreach (explode(';', $body) as $statement) {
                if (! str_contains($statement, 'lockForUpdate')) {
                    continue;
                }

                $this->assertStringNotContainsString('->join(', $statement,
                    "CouponRedemptionGuard::{$name}() takes a locking read over a JOIN. "
                    . '`order_billing_details` carries no index and no index can serve '
                    . '`LOWER(TRIM(email))`, so InnoDB examines and therefore LOCKS the whole '
                    . "table -- every tenant's billing rows, held to the caller's commit. Measured "
                    . 'on MariaDB 10.11: the old shape blocked another tenant\'s INSERT, the '
                    . 'narrowed one does not, and both still block the phantom.');
            }
        }

        $this->assertArrayHasKey('claim', $bodies);
        $this->assertStringNotContainsString('$coupon->coupon_limit', $bodies['claim'],
            'claim() reads a cap threshold off the Cachable `Coupon` model again, so its counts are '
            . 'the locked row\'s while its limits may be a cached row\'s. Read both columns from '
            . 'the `DB::table(\'coupons\')` chain that already takes the lock.');
        $this->assertStringContainsString('$ssLocked->coupon_limit', $bodies['claim'],
            'claim() no longer reads its total cap off the locked row');
        $this->assertStringContainsString('$ssLocked->coupon_limit_user', $bodies['claim'],
            'claim() no longer reads its per-user cap off the locked row');
    }

    public function test_the_locking_reads_bypass_the_model_cache(): void
    {
        foreach ([
            'app/Services/CouponRedemptionGuard.php' => ['claim', 'totalUses', 'userUses'],
            'app/Services/CouponRedemptionRecorder.php' => ['record'],
        ] as $file => $methods) {
            $bodies = [];

            foreach ($this->methodsIn($file) as $method) {
                $bodies[$method['name']] = $this->codeOnly($method['body']);
            }

            foreach ($methods as $name) {
                $body = $bodies[$name] ?? '';
                $lines = array_filter(
                    explode("\n", $body),
                    fn (string $line): bool => str_contains($line, 'lockForUpdate(')
                );

                $this->assertNotSame([], $lines,
                    "{$file}::{$name}() takes no lock, so the cache question does not arise and this "
                    . 'ratchet has lost its subject');

                /*
                 * The locking statement is built over several lines, so the query's OPENER is what
                 * carries the builder choice. Every `lockForUpdate()` in these methods belongs to a
                 * chain that starts at a `DB::table(` in the same method.
                 */
                $this->assertStringContainsString('DB::table(', $body,
                    "{$file}::{$name}() takes a lock on a query that is not built with DB::table(). "
                    . 'An Eloquent read of a Cachable model can be served from the cache, which takes '
                    . 'no lock at all and reports no error.');
                $this->assertStringNotContainsString('Coupon::query()', $body,
                    "{$file}::{$name}() locks through an Eloquent builder on a Cachable model");
                $this->assertStringNotContainsString('UserCoupon::', $body,
                    "{$file}::{$name}() counts through an Eloquent builder on a Cachable model");
            }
        }
    }

    /**
     * THE PREMISE THIS WHOLE FILE RESTS ON, ASSERTED SO IT CANNOT DECAY INTO PROSE.
     *
     * The engine under the suite cannot decide the race, so the real-engine harness must exist and
     * must be on the roster. If somebody deletes it, this file silently becomes the only evidence
     * for a property it explicitly cannot establish.
     */
    public function test_premise_the_real_engine_harness_exists_and_is_on_the_roster(): void
    {
        $harness = base_path('tests/Support/Security/bin/verify-coupon-redemption-cap-on-mysql.php');

        $this->assertFileExists($harness,
            'the only instrument that can decide the coupon race is gone, and this file cannot replace it');

        $this->assertStringContainsString(
            'verify-coupon-redemption-cap-on-mysql',
            (string) file_get_contents(base_path('tests/Support/Security/bin/run-mysql-verifications.sh')),
            'the harness is not invoked by the roster runner, so nothing would run it'
        );

        // SQLite really is the engine here -- the reason the harness is needed, stated as a fact
        // about this run rather than as a belief about the configuration.
        $this->assertSame('sqlite', DB::connection()->getDriverName(),
            'this suite is no longer on SQLite, so the header\'s reasoning about what it cannot see needs re-measuring');
    }
}
