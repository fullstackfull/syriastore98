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
 * `P04-P2-02` / `P4-F064` — THE GUEST PER-USER COUPON RE-CHECK CRASHES THE COD AND BANK-TRANSFER
 * WEB CHECKOUT WHENEVER THE SERVER DECLINES THE CODE.
 * =================================================================================================
 *
 * `PaymentService::getProductStatus()` is the WEB order writer for `cod` and `bank_transfer` — the
 * two payment types that write the order inline rather than handing the shopper to a gateway. It
 * carries a guest-only re-check of `coupon_limit_user`:
 *
 *     if (! auth('customers')->user()) {
 *         if ($request->coupon_code != null) {
 *             $coupon = Coupon::where('id', $request->coupon_info['coupon_id'])
 *                 ->where('store_id', $store->id)->first();
 *             $coupon_email = $coupon->PerUsesCouponCount();
 *
 * **THE REGISTER'S MECHANISM IS HALF WRONG AND THE DEFECT IS REAL, which is why this file records
 * what was measured rather than what was claimed.** The finding reads as though `coupon_info` were
 * caller-supplied, i.e. the `if (! auth('customers')->user()) { $id = $request->some_id; }` shape
 * `CLAUDE.md` §1 names. **For the guest-cap block it is not**, because that block is gated on
 * `$request->coupon_code != null`: `PaymentController::processOrder()` calls `processCoupon()` and
 * then `$request->merge((array) $couponData)`, and `processCoupon()` — under `P1-ORD-02 criterion
 * 2` — **discards the posted `coupon_info` and substitutes the server's own resolution**. Measured
 * with a probe inside the block: a hostile `coupon_info[coupon_id]` never survives to be read, so
 * **the per-user-cap bypass is refuted FOR THAT BLOCK** and
 * `test_a_hostile_coupon_id_cannot_reach_the_guest_recheck_on_this_path` pins it.
 *
 * **AND THAT REFUTATION WAS PUBLISHED HERE AS "REFUTED ON THIS ROUTE", WHICH WAS TOO WIDE BY
 * EXACTLY ONE BRANCH — the independent review found the hole it hid.** `processCoupon()` returns
 * **early, with two keys and no `coupon_info` at all**, when `coupon_code` is EMPTY. The merge then
 * has nothing to overwrite the posted array with, `$request->all()` carries it into
 * `getProductStatus()`, and the ORDER-COUPON WRITER further down was reading it through an unscoped
 * `Coupon::find()`. So a store-A guest posting no code and another store's `coupon_id` wrote a
 * `user_coupons` row against **store B's** coupon — `GAP-413`, reproduced here before it was fixed
 * (`1 is identical to 0` on the `user_coupons` count).
 *
 * **WHY THE WRONG CLAIM SURVIVED REVIEW ONCE: EVERY CASE IN THIS FILE POSTED A `coupon_code`.** The
 * pinning case's own payload is `'coupon_code' => 'F064ONCE'`, so the branch that carries the
 * defect was never driven, and a green file said "refuted" about a route one of whose branches was
 * open. That is the *negative that passes for the wrong reason* — the same shape this lane found
 * three times in its own censuses on the same day, in the one place it was least looked for.
 * `test_a_guest_posting_no_coupon_code_cannot_write_another_stores_coupon` now drives it, so the
 * narrowed claim is the one under test.
 *
 * **WHAT IS LIVE IS THE OTHER HALF, AND IT IS WORSE THAN THE CLAIM.** `processCoupon()`'s refusal
 * arm returns `'coupon_info' => []` — deliberately, so the caller's array cannot survive a declined
 * coupon. That empty array is then merged into the request, and `$request->coupon_code` is still
 * the code the shopper typed. So the block runs with:
 *
 *     $request->coupon_code  = 'WHATEVER-THEY-TYPED'      (non-null, so the branch is entered)
 *     $request->coupon_info  = []                          (the server's refusal)
 *
 * and `[]['coupon_id']` is `Undefined array key "coupon_id"` — a PHP warning that Laravel's error
 * handler raises as an `ErrorException`. **HTTP 500, no order, basket intact, for the ordinary case
 * of a guest typing a coupon code the store does not have or does not qualify them for.** The next
 * line compounds it: `Coupon::where('id', null)` resolves nothing and `$coupon->PerUsesCouponCount()`
 * is a call on null.
 *
 * Three declines are driven separately, because they arrive at the empty array by different routes:
 * a code that matches no coupon in this store, an **expired** coupon, and one whose `minimum_spend`
 * the basket does not meet. The last is the one `processCoupon()`'s own docblock measured when it
 * fixed the sibling crash two statements earlier — the same defect, one method further on, left
 * behind.
 *
 * -------------------------------------------------------------------------------------------------
 * **THE FIX RESOLVES THE COUPON FROM THE CODE, WHICH IS WHAT THE BLOCK IS ABOUT.**
 * `Coupon::findByExactCode()` is the resolver `apply_coupon()` itself uses (store-scoped, exact
 * match, portable — a `BINARY` comparison was MySQL-only and returned 500 on SQLite,
 * `P01-SEC-14 C4`). Using it here means the cap and the discount cannot disagree about which coupon
 * is in play, and it removes the dependence on a key whose emptiness is a legitimate server answer.
 *
 * **WHAT IS DELIBERATELY NOT CHANGED.** A `coupon_code` that resolves to no coupon in this store
 * now skips the block instead of crashing: there is no per-user cap to enforce on a coupon that
 * does not exist, and `processCoupon()` has already decided not to discount it, so the shopper pays
 * full price and gets their order — which is the behaviour a shopper who mistypes a code should
 * get. Refusing the checkout outright would be a new business rule, and this change invents none.
 * `$coupon_price` is read from `coupon_info` further down (`P4-F062`/`P4-F063`), a separate tracked
 * finding, and is not touched.
 *
 * -------------------------------------------------------------------------------------------------
 * **WHAT THIS DOES NOT CLOSE, STATED SO NOBODY READS THE GREEN AS MORE THAN IT IS.** A guest cap
 * has no principal to count on: the only handle is `billing_info.email`, which the shopper types.
 * `Coupon::usesByCustomer()`'s own docblock records this as a known pre-existing property — a
 * shopper posting a different address on each order is never a repeat user — and `P1-ORD-01` fixed
 * it only for the SIGNED-IN arm, where a `user_coupons.user_id` exists to count instead. **Nothing
 * here closes that, and closing it would be a product decision about guest identity rather than a
 * defect fix.** What this change does is make the cap able to fire at all, and make the guest arm's
 * comparison agree with the signed-in arm's.
 *
 * Four properties were checked against the `tenant-authz-reviewer` checklist and are recorded
 * because each could have made this change wrong:
 *
 *  1. `$store` IS A REAL TENANT PREDICATE, **BUT NOT FOR THE REASON THIS LINE FIRST GAVE, AND THE
 *     WRONG REASON WAS THE DANGEROUS HALF** (corrected by the independent review). It said
 *     *"`getStore($slug)` — route-derived"*. It is not: the line immediately above the assignment
 *     is `$slug = !empty($requests_data['slug']) ? $requests_data['slug'] : '';`, so the store is
 *     resolved from **request input**. A later reader checking *"is `$store` server-derived?"*
 *     would find exactly that and conclude the opposite of the truth.
 *
 *     What makes it sound is two things upstream, both of which must be named or the claim is
 *     unverifiable: `PaymentController::processBillingInfo()` **merges the ROUTE store's own slug
 *     over the body's** (`'slug' => $store->slug`) before `processPayment()` dispatches, so on the
 *     reachable path the value in `$requests_data` is the route's; and `basketHasForeignProduct()`
 *     independently refuses a basket naming another store's product, so a slug that somehow
 *     survived would still not price a foreign basket. **Two controls, neither of which is
 *     "`getStore()` reads the route".**
 *  2. `$requests_data['cartlist']` is **server-built**: `prepareFinalRequestData()` puts
 *     `getCartData()`'s own array in it and `Request::merge()` overwrites the key, so a posted
 *     `cartlist[coupon_info][coupon_id]` cannot survive. The `Coupon::find()` two lines on is
 *     therefore not caller-controlled and was deliberately left without a store predicate rather
 *     than widened on suspicion.
 *  3. **No stock has moved when the refusal returns** — the block is above every decrement in this
 *     method, measured, so a refusal cannot leak inventory.
 *  4. **The refusal releases the intake claim**, because the cart rows survive it
 *     (`P4-F026`/`F276`), so a refused shopper is not locked out of their own basket for the
 *     claim's TTL. Driven by
 *     `test_a_checkout_refused_by_the_cap_can_be_corrected_and_completed`, because the old
 *     behaviour THREW and threw down a different release path.
 *
 * EVERY BASKET ASSERTION READS THE RAW TABLE through `withoutGlobalScopes()` where the model is one
 * of the eleven `config/tenancy.php` really scopes.
 */
final class GuestCouponRecheckTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PRICE = 120.00;

    /** @return array{0: User, 1: Store, 2: Product} */
    private function tenant(): array
    {
        $decoy = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);
        $this->makeStore($decoy, ['slug' => 'f064-decoy-a-' . $this->uniqueFixtureRef()]);
        $this->makeStore($decoy, ['slug' => 'f064-decoy-b-' . $this->uniqueFixtureRef()]);

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'f064-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Coupon Test Runner',
            'slug' => 'f064-runner-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE,
            'product_stock' => 50,
            'track_stock' => 1,
            'variant_product' => 0,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        DB::table('settings')->insert([
            'name' => 'stock_management', 'value' => 'on',
            'created_by' => $merchant->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new User)->flushCache();
        Cache::forget('admin_details');

        $this->assertNotSame(1, (int) $store->id, 'premise: the store under test must not be store 1.');

        return [$merchant, $store, $product];
    }

    /** A coupon in a store. `coupon_limit` 0 is the schema default and means "no total limit". */
    private function coupon(Store $store, string $code, ?int $perUser): int
    {
        return DB::table('coupons')->insertGetId([
            'coupon_name' => $code,
            'coupon_code' => $code,
            'coupon_type' => 'flat',
            'discount_amount' => 10,
            'coupon_limit' => 0,
            'coupon_limit_user' => $perUser,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0,
            'status' => 1,
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A PRIOR REDEMPTION BY THIS E-MAIL, built the way `PerUsesCouponCount()` reads it: a
     * `user_coupons` row pointing at an order, and that order's `order_billing_details.email`.
     */
    private function priorUseByEmail(Store $store, int $couponId, string $email): void
    {
        $orderId = (int) $this->makeOrder($store, ['final_price' => self::PRICE])->id;

        DB::table('order_billing_details')->insert([
            'order_id' => $orderId,
            'email' => $email,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /*
         * `user_coupons.user_id` CARRIES A FOREIGN KEY, so the guest's prior use is attributed to a
         * real `customers` row — which is what a guest checkout actually creates
         * (`PaymentController::handleCustomerRegistration()` writes one without logging them in).
         * Measured: `user_id = 0` is refused by the constraint.
         */
        $priorCustomer = Customer::forceCreate([
            'first_name' => 'Prior', 'last_name' => 'Guest',
            'email' => $email,
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        DB::table('user_coupons')->insert(array_filter([
            'coupon_id' => $couponId,
            'user_id' => $priorCustomer->id,
            'order_id' => $orderId,
            'store_id' => \Illuminate\Support\Facades\Schema::hasColumn('user_coupons', 'store_id')
                ? $store->id : null,
            'created_at' => now(), 'updated_at' => now(),
        ], static fn ($v) => $v !== null));
    }

    /** The basket the application itself minted, so the cart and the order endpoint agree. */
    private function basket(Store $store, Product $product): string
    {
        $add = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
        ]);

        $this->assertSame(200, $add->status(), 'premise: the cart endpoint answered ' . $add->status());

        $cookie = $add->getCookie('cart')?->getValue();
        $this->assertIsString($cookie);
        $this->assertNotSame('', $cookie, 'premise: no basket cookie was minted.');

        $this->assertCount(1, Cart::withoutGlobalScopes()->forGuestCookie($cookie)->get(),
            'premise: the minted cookie does not select the basket row. Asserted through '
            . 'withoutGlobalScopes() because Cart IS one of the eleven scoped models.');

        return $cookie;
    }

    /** The address block exactly as `checkout_form.blade.php` names its fields. */
    private function billing(string $email): array
    {
        return [
            'billing_info' => [
                'firstname' => 'Guest', 'lastname' => 'Buyer',
                'email' => $email,
                'billing_user_telephone' => '0100000000',
                'billing_address' => '12 Souq Street', 'billing_country' => '1',
                'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
                'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
                'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
            ],
        ];
    }

    /**
     * Sign a shopper in and PUT THE DEFAULT GUARD BACK.
     *
     * `actingAs($customer, 'customers')` also calls `shouldUse('customers')`, which makes
     * `auth()->user()` — the default guard, which `getCurrentStore()` and `StoreScope`'s tenant
     * resolver both read — answer the CUSTOMER. A storefront test run that way is tighter than
     * production, where the default guard is `web` with nobody in it.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function checkout(Store $store, string $cookie, array $payload)
    {
        return $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/process-order', $payload + ['payment_type' => 'cod']);
    }

    private function orders(Store $store): int
    {
        return (int) DB::table('orders')->where('store_id', $store->id)->count();
    }

    /**
     * THE ORDER A DECLINED COUPON PRODUCES MUST BE AT FULL PRICE.
     *
     * Raised by the independent review: this assertion was made only in the unknown-code case,
     * where both resolvers agree, so the other two decline routes asserted that an order EXISTS
     * and said nothing about what it cost. A fix that wrote the order while honouring a coupon the
     * server had declined would have passed them — the `P4-F062`/`P4-F063` family this change must
     * not join.
     */
    private function assertLastOrderIsFullPrice(Store $store, string $why): void
    {
        $row = (array) DB::table('orders')->where('store_id', $store->id)
            ->orderByDesc('id')->first();

        $this->assertSame(0.0, (float) ($row['coupon_price'] ?? -1),
            $why . ': the order records a coupon discount for a code the server DECLINED');
        $this->assertGreaterThanOrEqual(self::PRICE, (float) ($row['final_price'] ?? 0),
            $why . ': the order was written for less than the basket, so the declined coupon was '
            . 'honoured anyway — final_price ' . var_export($row['final_price'] ?? null, true));
    }

    // ─────────────────────────────────────── the live crash: the server's own refusal, three ways

    /** A code that matches no coupon in this store. The commonest decline there is: a typo. */
    #[Test]
    public function test_a_guest_typing_an_unknown_coupon_code_does_not_crash_the_cod_checkout(): void
    {
        [, $store, $product] = $this->tenant();
        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-unknown-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_code' => 'F064-NO-SUCH-CODE']);

        $this->assertNotSame(500, $response->status(),
            'processCoupon() declined the code and merged `coupon_info => []` into the request, and '
            . 'the guest re-check then read []["coupon_id"] — an Undefined array key, raised as an '
            . 'ErrorException. A guest who mistypes a coupon code gets HTTP 500 and no order.');
        $this->assertSame($before + 1, $this->orders($store),
            'the order was not written. A declined coupon means no discount, not no order — the '
            . 'shopper should pay full price and get their purchase.');

        /*
         * AND AT FULL PRICE, WHICH IS THE ASSERTION THAT MAKES THIS A MONEY TEST RATHER THAN A
         * "DID NOT CRASH" TEST.
         *
         * This is the one behaviour change the fix really makes: a checkout that used to answer
         * HTTP 500 with no order now COMPLETES. So what it completes AT has to be asserted, or a
         * fix that wrote the order while honouring a coupon the server had already declined would
         * pass every other case in this file — and that would be the shopper setting their own
         * discount, which is the `P4-F062`/`P4-F063` family this change must not join.
         */
        $row = (array) DB::table('orders')->where('store_id', $store->id)->orderByDesc('id')->first();

        $this->assertSame(0.0, (float) ($row['coupon_price'] ?? -1),
            'the order records a coupon discount for a code the server DECLINED');
        $this->assertGreaterThanOrEqual(self::PRICE, (float) ($row['final_price'] ?? 0),
            'the order was written for less than the basket, so the declined coupon was honoured '
            . 'anyway: final_price ' . var_export($row['final_price'] ?? null, true));
    }

    /** An EXPIRED coupon: the row exists, in this store, and `apply_coupon()` still declines it. */
    #[Test]
    public function test_a_guest_using_an_expired_coupon_does_not_crash_the_cod_checkout(): void
    {
        [, $store, $product] = $this->tenant();

        $id = $this->coupon($store, 'F064EXPIRED', 1);
        DB::table('coupons')->where('id', $id)
            ->update(['coupon_expiry_date' => now()->subYear()->toDateString()]);

        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-expired-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_code' => 'F064EXPIRED']);

        $this->assertNotSame(500, $response->status(),
            'an expired coupon reaches the same empty-array refusal and the same crash');
        $this->assertSame($before + 1, $this->orders($store));
        $this->assertLastOrderIsFullPrice($store, 'expired coupon');
    }

    /**
     * A `minimum_spend` the basket does not meet — the exact decline `processCoupon()`'s own
     * docblock measured when it fixed the sibling crash two statements earlier. The same defect,
     * one method further on, left behind.
     */
    #[Test]
    public function test_a_guest_below_the_minimum_spend_does_not_crash_the_cod_checkout(): void
    {
        [, $store, $product] = $this->tenant();

        $id = $this->coupon($store, 'F064MINSPEND', 1);

        /*
         * A PREMISE ASSERTION AND NOT A CONDITIONAL SKIP. This read `markTestSkipped()` when the
         * column was absent, which the independent review flagged: a conditionally-skipped test
         * breaks the declared outcome set `.github/known-test-outcomes.json` asserts in both
         * directions, so the shape is wrong even while it is inert. The column is created by a
         * migration and therefore always exists under `RefreshDatabase` — so the honest form is to
         * assert that, and to fail loudly if it ever stops being true.
         */
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('coupons', 'minimum_spend'),
            'premise: coupons.minimum_spend no longer exists, so this decline route cannot be '
            . 'produced and this case must be rewritten rather than skipped.');

        DB::table('coupons')->where('id', $id)
            ->update(['minimum_spend' => self::PRICE * 100]);

        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-minspend-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_code' => 'F064MINSPEND']);

        $this->assertNotSame(500, $response->status(),
            'a shopper who does not qualify for the coupon they typed crashed the checkout');
        $this->assertSame($before + 1, $this->orders($store));
        $this->assertLastOrderIsFullPrice($store, 'minimum spend not met');
    }

    // ───────────────────────────────── the bypass half of the finding, REFUTED and pinned

    /**
     * THE REGISTER'S BYPASS CLAIM DOES NOT HOLD ON THIS ROUTE, AND THAT NEGATIVE IS PINNED SO IT
     * CANNOT DECAY.
     *
     * `processCoupon()` substitutes the server's `coupon_info` for the caller's (`P1-ORD-02`
     * criterion 2) and `processOrder()` merges the result, so a hostile `coupon_info[coupon_id]`
     * naming an uncapped coupon beside a capped `coupon_code` never reaches the guest re-check.
     * Measured with a probe inside the block before this file was written.
     *
     * The assertion is on the OUTCOME the bypass would produce: the capped coupon has been used
     * once already by this e-mail and `coupon_limit_user` is 1, so if the hostile id were read the
     * order would be written. It must not be.
     */
    #[Test]
    public function test_a_hostile_coupon_id_cannot_reach_the_guest_recheck_on_this_path(): void
    {
        [, $store, $product] = $this->tenant();

        $capped = $this->coupon($store, 'F064ONCE', 1);
        $uncapped = $this->coupon($store, 'F064FREE', null);

        $email = 'f064-hostile-' . $this->uniqueFixtureRef() . '@example.test';
        $this->priorUseByEmail($store, $capped, $email);

        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $response = $this->checkout($store, $cookie, $this->billing($email) + [
            'coupon_code' => 'F064ONCE',
            'coupon_info' => ['coupon_id' => $uncapped],
        ]);

        $this->assertNotSame(500, $response->status());
        $this->assertSame($before, $this->orders($store),
            'a guest re-used a coupon whose coupon_limit_user is 1. Either the per-user cap stopped '
            . 'firing, or processCoupon() stopped overwriting the posted coupon_info and the '
            . 'bypass this case refutes has become real.');
    }

    /** The cap fires on an honest repeat too — the positive control for the case above. */
    #[Test]
    public function test_the_per_user_cap_fires_on_an_honest_repeat_redemption(): void
    {
        [, $store, $product] = $this->tenant();

        $capped = $this->coupon($store, 'F064HONEST', 1);
        $email = 'f064-honest-' . $this->uniqueFixtureRef() . '@example.test';
        $this->priorUseByEmail($store, $capped, $email);

        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $response = $this->checkout($store, $cookie, $this->billing($email) + [
            'coupon_code' => 'F064HONEST',
        ]);

        $this->assertNotSame(500, $response->status());
        $this->assertSame($before, $this->orders($store),
            'premise: the per-user cap does not fire at all, so neither of the cases around it '
            . 'measures what it claims');
    }

    /**
     * A REFUSAL MUST NOT BE A DEAD END — raised by applying the `tenant-authz-reviewer` checklist
     * to this change rather than by the finding.
     *
     * The old behaviour THREW, and `processOrder()`'s catch forgets the intake claim. The new
     * behaviour RETURNS a redirect, and the claim is then released by `$ssReleaseClaim()` on the
     * basis that the cart rows are still there (`P4-F026`/`F276`). If that reasoning did not hold,
     * a shopper refused by the per-user cap would be locked out of their own basket for the
     * claim's TTL — a worse product than the crash. So the retry is driven: refused once, then the
     * SAME basket completes without the coupon.
     */
    #[Test]
    public function test_a_checkout_refused_by_the_cap_can_be_corrected_and_completed(): void
    {
        [, $store, $product] = $this->tenant();

        $capped = $this->coupon($store, 'F064RETRY', 1);
        $email = 'f064-retry-' . $this->uniqueFixtureRef() . '@example.test';
        $this->priorUseByEmail($store, $capped, $email);

        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $refused = $this->checkout($store, $cookie, $this->billing($email) + [
            'coupon_code' => 'F064RETRY',
        ]);

        $this->assertNotSame(500, $refused->status());
        $this->assertSame($before, $this->orders($store),
            'premise: the cap did not refuse, so there is nothing to retry after');

        $retried = $this->checkout($store, $cookie, $this->billing($email));

        $this->assertNotSame(500, $retried->status());
        $this->assertSame($before + 1, $this->orders($store),
            'the shopper could not complete the same basket after the cap refused them once, so '
            . 'the refusal left the intake claim held and locked them out of their own checkout');
    }

    /**
     * `GAP-413` — **THE BYPASS IS REAL AFTER ALL, ON THE BRANCH THIS FILE DID NOT DRIVE, AND THE
     * "REFUTED" ABOVE WAS NARROWER THAN ITS NAME.**
     *
     * Found by the independent review of the `P4-F064` fix. The refutation above holds **only when
     * `coupon_code` IS NON-EMPTY**, which is the only case the case above posts. When no
     * `coupon_code` is posted at all, `PaymentController::processCoupon()` returns early with
     * **two keys and no `coupon_info` at all**, so `$request->merge((array) $couponData)` has
     * nothing to overwrite it with and **the caller's posted `coupon_info` survives in the request
     * bag** — `$request->all()` at the top of `getProductStatus()` then carries it into the order's
     * coupon records.
     *
     * So the sibling of the block this file is about — the `order_coupon_details` / `user_coupons`
     * writer — resolved `Coupon::find($coupon_data['coupon_id'])` with **no `coupon_id` guard and
     * no store predicate**, and `Coupon` is not in `config/tenancy.php`'s `scoped_models`, so it
     * reached every tenant's coupons.
     *
     * **WHAT AN ATTACKER CAN AND CANNOT DO, because the bound is the important part.** They CANNOT
     * discount themselves: `$coupon_price` stays 0 on this branch and `final_price` derives from
     * the server-built `total_sub_price`, so no money moves on their own order. What they CAN do is
     * spend **somebody else's store's promotion**: exhaust store B's `coupon_limit` so it reads as
     * used up for every legitimate shopper, and — by setting `billing_info.email` to a named
     * store-B shopper, since `PerUsesCouponCount()` has no store predicate either — consume that
     * shopper's `coupon_limit_user`.
     *
     * The fix is the one already applied to the sibling 70 lines down, plus the store predicate
     * that sibling does not need because its input is server-built.
     */
    #[Test]
    public function test_a_guest_posting_no_coupon_code_cannot_write_another_stores_coupon(): void
    {
        [, $storeA, $productA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $foreign = $this->coupon($storeB, 'F064FOREIGN', 1);

        $cookie = $this->basket($storeA, $productA);
        $before = $this->orders($storeA);

        /* NO `coupon_code`. That is the whole mechanism: with the key absent, `processCoupon()`
           returns early and never overwrites the posted `coupon_info`. */
        $response = $this->checkout($storeA, $cookie, $this->billing(
            'f064-gap409-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => [
            'coupon_id' => $foreign,
            'coupon_name' => 'F064FOREIGN',
            'coupon_code' => 'F064FOREIGN',
            'coupon_discount_type' => 'flat',
            'coupon_discount_number' => '10.00',
            'coupon_discount_amount' => 10,
            'coupon_final_amount' => '110.00',
        ]]);

        $this->assertNotSame(500, $response->status());
        $this->assertSame($before + 1, $this->orders($storeA),
            'premise: the order was not written, so nothing below is about what it recorded.');

        $orderId = (int) DB::table('orders')->where('store_id', $storeA->id)
            ->orderByDesc('id')->value('id');

        $this->assertSame(0, (int) DB::table('user_coupons')->where('coupon_id', $foreign)->count(),
            "a store-A guest consumed store B's coupon: a `user_coupons` row now references it, so "
            . "store B's `coupon_limit` is one closer to spent and, with a store-B shopper's "
            . 'e-mail in `billing_info`, that shopper\'s per-user cap is consumed too. '
            . '`Coupon::find()` has no store predicate and `Coupon` is not in `scoped_models`.');
        $this->assertSame(0, (int) DB::table('order_coupon_details')
            ->where('order_id', $orderId)->where('coupon_id', $foreign)->count(),
            "store A's order records store B's coupon with the caller's own figures");
    }

    /**
     * AND THE SAME ABSENT-`coupon_code` REQUEST MUST STILL PRODUCE AN ORDINARY ORDER — the control
     * without which a fix that refused the whole branch would pass the case above.
     */
    #[Test]
    public function test_a_guest_posting_no_coupon_code_still_orders_at_full_price(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'F064OWN', null);

        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-nocode-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => ['coupon_id' => $own]]);

        $this->assertNotSame(500, $response->status());
        $this->assertSame($before + 1, $this->orders($store),
            'a checkout posting a bare coupon_info and no code stopped producing an order');

        $row = (array) DB::table('orders')->where('store_id', $store->id)->orderByDesc('id')->first();

        $this->assertSame(0.0, (float) ($row['coupon_price'] ?? -1),
            'no coupon_code was posted, so no discount may be recorded whatever coupon_info said');
        $this->assertGreaterThanOrEqual(self::PRICE, (float) ($row['final_price'] ?? 0),
            'the posted coupon_info moved the amount owed');
    }

    /**
     * THE APPLIED BRANCH'S RECORDED FIELDS ARE UNCHANGED BY THE `GAP-413` FIX — ASSERTED, BECAUSE
     * THE FIRST VERSION OF THAT FIX CHANGED THEM AND NOTHING WOULD HAVE SAID SO.
     *
     * `GAP-413` moved `order_coupon_details`' identity fields from the request to the resolved
     * `Coupon` row. On the branch where a coupon really was granted, the request's `coupon_info`
     * IS the server's own — but it is not the raw columns: `apply_coupon()` builds it with
     * `$coupon->coupon_name ?? '-'`, `$coupon->coupon_type ?? 'percentage'` and
     * **`SetNumber($coupon->discount_amount ?? 0)`**.
     *
     * **I SUSPECTED READING THE RAW COLUMN WOULD CHANGE THE RECORD, AND THE MEASUREMENT REFUTED
     * IT — recorded because an unfounded hazard in a comment is the same defect as an
     * over-claimed safety, in the other direction.** This case went red on `'10.00'` against a
     * stored `'10'`, which is the answer:
     * `2024_02_07_090758_create_order_coupon_details_table.php` declares
     * `$table->float('coupon_discount_number')`, so the column **numericises whatever string it is
     * handed** — `'10.00'` and `10` store identically, on MySQL too (`CLAUDE.md`: `float()` emits
     * a `double`). So the formatting cannot reach the record and the raw-column version would have
     * been equivalent.
     *
     * The fix still copies `apply_coupon()`'s expressions, for READABILITY rather than for
     * correctness — a reader comparing the two sites sees the same shape — and this case pins the
     * figures themselves, numerically, which is what the column actually stores.
     */
    #[Test]
    public function test_an_applied_coupon_records_the_same_figures_it_always_did(): void
    {
        [, $store, $product] = $this->tenant();
        $id = $this->coupon($store, 'F064APPLIED', null);

        $cookie = $this->basket($store, $product);

        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-applied-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_code' => 'F064APPLIED']);

        $this->assertNotSame(500, $response->status());

        $orderId = (int) DB::table('orders')->where('store_id', $store->id)
            ->orderByDesc('id')->value('id');
        $detail = DB::table('order_coupon_details')->where('order_id', $orderId)->first();

        $this->assertNotNull($detail,
            'premise: the applied coupon recorded no `order_coupon_details` row at all, so this '
            . 'case cannot see the fields it is about — check the coupon really applied.');

        $coupon = DB::table('coupons')->where('id', $id)->first();

        $this->assertSame($id, (int) $detail->coupon_id);
        $this->assertSame('F064APPLIED', (string) $detail->coupon_name);
        $this->assertSame('F064APPLIED', (string) $detail->coupon_code);
        $this->assertSame('flat', (string) $detail->coupon_discount_type);
        /* NUMERIC, because the column is a `float` and stores a number whatever it is handed —
           see the docblock. Comparing strings here is what made this case red against a correct
           fix. */
        $this->assertEqualsWithDelta((float) $coupon->discount_amount,
            (float) $detail->coupon_discount_number, 0.005,
            'the recorded discount number is no longer the coupon\'s own `discount_amount`, so '
            . 'the GAP-413 fix changed a financial-adjacent record on every APPLIED coupon — which '
            . 'it had no business doing. Its only business was refusing a FOREIGN coupon.');
    }

    /**
     * **THE IDENTITY FIELDS ON THE CALLER-SUPPLIED BRANCH — AND THIS IS A MONEY PATH, NOT TIDYING.**
     *
     * Raised by the independent review, which pointed out that I had **under-claimed my own
     * change**: moving `coupon_name`, `coupon_code`, `coupon_discount_type` and
     * `coupon_discount_number` to the resolved row was described in source as *"for READABILITY,
     * not for correctness"*. It is not. **`coupon_discount_type` and `coupon_discount_number` are
     * inputs to the refund arithmetic** — `Order::returnedAmountOf()` and the return writer read
     * them — so before the change an anonymous visitor could post
     * `coupon_discount_type=percentage` with any `coupon_discount_number` beside their OWN store's
     * `coupon_id` and change what a later return subtracts from `final_price`.
     *
     * **AND NOTHING FAILED IF THOSE FOUR LINES REVERTED**, which is why this case exists: the
     * applied-branch case drives the branch where row and request AGREE, and the foreign-coupon
     * case never reaches the assignments at all. So the half with the refund consequence had no
     * test. This is it: an own-store `coupon_id` with junk identity fields beside it, and the
     * stored row must carry the RESOLVED values.
     *
     * -------------------------------------------------------------------------------------------
     * REBUILT 2026-12-05, AND THE REASON IS THAT `P01-C2` REMOVED THE BRANCH THIS DROVE.
     * -------------------------------------------------------------------------------------------
     * `PaymentController::processCoupon()`'s `empty($request['coupon_code'])` early return used to
     * omit the `coupon_info` key, so `processOrder()`'s `$request->merge((array) $couponData)`
     * left the CALLER'S array in the request and `$request->except(...)` carried it into the
     * stored checkout state. It now returns `'coupon_info' => []`, exactly as the declined branch
     * beside it already did, so **no caller-supplied `coupon_info` reaches any order record** and
     * on the no-code branch there is no `order_coupon_details` row at all.
     *
     * That made this case's own premise -- *"a row was written for an own-store coupon id"* --
     * false, and it failed on the premise rather than on its claim. **The claim is a money claim
     * and must not be lost with the branch**, so the case now measures BOTH halves:
     *
     *   (a) the caller-supplied branch writes NOTHING, which is the stronger form of "the posted
     *       identity fields cannot steer the record";
     *   (b) the APPLIED branch -- a real `coupon_code` with the same junk posted beside it --
     *       still writes a row, and that row still carries the RESOLVED values. Without (b) the
     *       four assignments `GAP-413` added would again have no test, which is the exact gap this
     *       case was created to fill.
     */
    #[Test]
    public function test_posted_identity_fields_cannot_steer_the_recorded_coupon(): void
    {
        [, $store, $product] = $this->tenant();
        $own = $this->coupon($store, 'F064REAL', null);

        $cookie = $this->basket($store, $product);

        /* No `coupon_code`, so `coupon_info` is the CALLER'S — the branch `GAP-413` is about. */
        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-identity-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => [
            'coupon_id' => $own,
            'coupon_name' => 'FORGED-NAME',
            'coupon_code' => 'FORGED-CODE',
            'coupon_discount_type' => 'percentage',
            'coupon_discount_number' => 99.00,
            'coupon_discount_amount' => 0,
            'coupon_final_amount' => 0,
        ]]);

        $this->assertNotSame(500, $response->status());

        $orderId = (int) DB::table('orders')->where('store_id', $store->id)
            ->orderByDesc('id')->value('id');

        $this->assertGreaterThan(0, $orderId,
            'premise: the caller-supplied-branch checkout wrote no order at all, so (a) below '
            . 'would be satisfied by a refused checkout rather than by the fix');

        // (a) NOTHING IS RECORDED FROM THE CALLER'S OWN ARRAY.
        $this->assertNull(
            DB::table('order_coupon_details')->where('order_id', $orderId)->first(),
            'an `order_coupon_details` row was written from a `coupon_info` the CALLER posted on a '
            . 'checkout that named no `coupon_code`, so the server granted no discount and the '
            . 'order states one anyway. `P01-C2`: `processCoupon()` must return an empty '
            . '`coupon_info` on its no-code early return, the way the declined branch beside it '
            . 'already does.'
        );
        $this->assertSame(0, (int) DB::table('user_coupons')->where('coupon_id', $own)->count(),
            'a REDEMPTION was recorded from the caller\'s own array, which is the table every '
            . 'coupon cap and per-user allowance counts');

        /*
         * (b) AND THE APPLIED BRANCH STILL CARRIES THE RESOLVED VALUES, so `GAP-413`'s four
         * assignments keep a live test. Same junk identity fields, now beside a real
         * `coupon_code`: the server resolves the coupon, grants the discount, and the row must
         * describe the coupon the MERCHANT created and not the one the caller described.
         */
        $cookie2 = $this->basket($store, $product);

        $applied = $this->checkout($store, $cookie2, $this->billing(
            'f064-identity-applied-' . $this->uniqueFixtureRef() . '@example.test'
        ) + [
            'coupon_code' => 'F064REAL',
            'coupon_info' => [
                'coupon_id' => $own,
                'coupon_name' => 'FORGED-NAME',
                'coupon_code' => 'FORGED-CODE',
                'coupon_discount_type' => 'percentage',
                'coupon_discount_number' => 99.00,
                'coupon_discount_amount' => 99999.00,
                'coupon_final_amount' => 0.01,
            ],
        ]);

        $this->assertNotSame(500, $applied->status());

        $appliedOrderId = (int) DB::table('orders')->where('store_id', $store->id)
            ->orderByDesc('id')->value('id');

        $this->assertNotSame($orderId, $appliedOrderId,
            'premise: the applied-branch checkout wrote no new order, so every assertion below '
            . 'would be reading the first one');

        $detail = DB::table('order_coupon_details')->where('order_id', $appliedOrderId)->first();

        $this->assertNotNull($detail,
            'premise: a GRANTED coupon was not recorded on the applied branch either, so the '
            . '`P01-C2` fix has taken the redemption with it -- which is `P4-F134`\'s harm and '
            . 'exactly what the GAP-411 pin beside this case warned against');

        $this->assertSame('F064REAL', (string) $detail->coupon_name,
            "the caller's forged coupon NAME was recorded against this store's order");
        $this->assertSame('F064REAL', (string) $detail->coupon_code,
            "the caller's forged coupon CODE was recorded");
        $this->assertSame('flat', (string) $detail->coupon_discount_type,
            'the caller set the recorded DISCOUNT TYPE. That is an input to the refund arithmetic '
            . '(`Order::returnedAmountOf()` and the return writer), so a posted `percentage` '
            . 'changes what a later return subtracts from `final_price` — a money path, not a '
            . 'label.');
        $this->assertEqualsWithDelta(10.0, (float) $detail->coupon_discount_number, 0.005,
            'the caller set the recorded DISCOUNT NUMBER, the other input to that arithmetic');
        $this->assertEqualsWithDelta(10.0, (float) $detail->coupon_discount_amount, 0.005,
            'the caller\'s posted 99999.00 reached the PRINTED discount on the applied branch, '
            . 'where the server granted 10.00 -- `P01-C2`: a coupon that is printed is a coupon '
            . 'that is charged');
    }

    /**
     * `GAP-411` — **THE ROUTE IS CLOSED AND THE HARM IS NOT: AN OWN-STORE COUPON IS RECORDED WITH
     * NO ELIGIBILITY CHECK AT ALL.** Raised by the independent review of the `GAP-413` fix.
     *
     * That fix checks OWNERSHIP, not ELIGIBILITY. The guest cap runs only when a `coupon_code` is
     * posted, so on the no-code branch the resolved coupon is written with **no check of `status`,
     * `coupon_expiry_date`, `coupon_limit`, `minimum_spend` or the flash-sale rule**. So an
     * anonymous visitor can still drive **their own store's** coupon to exhausted one COD order at
     * a time — and, the targeted half, **one single request carrying a named shopper's address in
     * `billing_info` permanently consumes that shopper's per-user allowance**, because
     * `PerUsesCouponCount()` matches on the billing e-mail.
     *
     * **Those are the same two consequences `GAP-413`'s row attributes to the CROSS-TENANT route.**
     * A reader comparing that row's "WHAT IT COST" paragraph against the fixed code would conclude
     * the cost is gone. It is not; only the cross-tenant half is.
     *
     * **PINNED, NOT FIXED.** Refusing an ineligible coupon here means running the eligibility rules
     * on a branch where no discount was granted — i.e. deciding what a `user_coupons` row MEANS
     * when nothing was discounted, which is `P4-F134`/`P4-F135`'s settled subject on the applied
     * branch and an unasked question on this one. **INVERT this case when that is decided; do not
     * delete it**, and do not "fix" it by deleting the write, which would lose the redemption on
     * the applied branch.
     *
     * =========================================================================================
     * INVERTED 2026-12-05, ON THAT INSTRUCTION. `GAP-411` IS CLOSED, AND NOT BY DECIDING THE
     * QUESTION ABOVE — BY REMOVING THE BRANCH THAT ASKED IT.
     * =========================================================================================
     * The question this pin left open was *"what does a `user_coupons` row mean when nothing was
     * discounted"*. `P01-C2` answers it by making the case impossible: a checkout that names no
     * `coupon_code` now carries no `coupon_info` at all, because
     * `PaymentController::processCoupon()`'s no-code early return returns `'coupon_info' => []`
     * instead of omitting the key and leaving the caller's array in the request. So there is no
     * longer a branch on which a coupon is recorded without a discount, and the eligibility rules
     * never have to run where no discount was granted.
     *
     * BOTH HARMS THIS PIN NAMED ARE THEREFORE GONE, and each is asserted below rather than
     * argued: an anonymous visitor can no longer drive their own store's coupon to exhausted one
     * COD order at a time, and one request carrying a named shopper's address can no longer
     * consume that shopper's per-user allowance through `PerUsesCouponCount()`'s e-mail match.
     *
     * AND THE WARNING THE PIN GAVE IS STILL LIVE, SO IT IS ASSERTED HERE TOO rather than trusted:
     * *"do not close it by removing the write: that loses the redemption on the APPLIED branch,
     * which is `P4-F134`"*. The applied branch's redemption is driven by the case above (b) and by
     * `PrintedCouponIsTheChargedCouponTest`; this case adds the narrower control — the SAME
     * coupon, made eligible, still produces a `user_coupons` row — so a future change that closed
     * this one by deleting the write could not pass both halves.
     */
    #[Test]
    public function test_an_ineligible_coupon_is_no_longer_recorded_on_the_no_code_branch(): void
    {
        [, $store, $product] = $this->tenant();

        /* EXPIRED and switched OFF — ineligible twice over. */
        $id = $this->coupon($store, 'F064INELIGIBLE', 1);
        DB::table('coupons')->where('id', $id)->update([
            'coupon_expiry_date' => now()->subYear()->toDateString(),
            'status' => 0,
        ]);

        $cookie = $this->basket($store, $product);

        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-inelig-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_info' => ['coupon_id' => $id]]);

        $this->assertNotSame(500, $response->status());

        $this->assertSame(0, (int) DB::table('user_coupons')->where('coupon_id', $id)->count(),
            'an EXPIRED, DEACTIVATED coupon is recorded as REDEEMED on the no-code branch, which '
            . 'is `GAP-411`: the visitor granted themselves nothing and spent a redemption. One '
            . 'such request per COD order exhausts the coupon, and one carrying a named shopper\'s '
            . 'address spends THAT shopper\'s per-user allowance, because `PerUsesCouponCount()` '
            . 'matches on the billing e-mail.');

        $this->assertSame(0, (int) DB::table('order_coupon_details')
            ->where('coupon_id', $id)->count(),
            'the order PRINTS an expired, deactivated coupon it was not given');

        /* And the shopper still paid full price, so the harm is the ALLOWANCE and not the money. */
        $this->assertLastOrderIsFullPrice($store, 'ineligible coupon on the no-code branch');

        /*
         * THE CONTROL THE PIN ASKED FOR: the same coupon, made ELIGIBLE and applied by code, still
         * records its redemption. Without this, the two assertions above are also satisfied by a
         * change that simply deleted the `UserCoupon` write -- which is the one way of closing
         * `GAP-411` the pin's author explicitly forbade, because it loses `P4-F134`'s redemption
         * on the branch where a discount really was granted.
         */
        DB::table('coupons')->where('id', $id)->update([
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'status' => 1,
        ]);
        (new \App\Models\Coupon)->flushCache();

        $eligibleCookie = $this->basket($store, $product);

        $this->checkout($store, $eligibleCookie, $this->billing(
            'f064-elig-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_code' => 'F064INELIGIBLE', 'coupon_info' => ['coupon_id' => $id]]);

        $this->assertSame(1, (int) DB::table('user_coupons')->where('coupon_id', $id)->count(),
            'THE REDEMPTION IS GONE FROM THE APPLIED BRANCH TOO. `GAP-411` has been closed by '
            . 'deleting the write rather than by removing the no-discount branch, which is what '
            . 'this pin\'s author forbade: every coupon cap is a count on `user_coupons`, so a '
            . 'missing row is a limit that cannot fire (`P4-F134`).');
    }

    // ────────────────────────────────────────────────────────────────────────────── controls

    /**
     * A GUEST WITHIN THE CAP STILL CHECKS OUT WITH THE DISCOUNT. The guard must refuse the second
     * redemption and not the first; a fix that refuses both is a worse product than the crash.
     */
    #[Test]
    public function test_a_guest_redeeming_a_capped_coupon_for_the_first_time_still_orders(): void
    {
        [, $store, $product] = $this->tenant();

        $this->coupon($store, 'F064FIRST', 1);
        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-first-' . $this->uniqueFixtureRef() . '@example.test'
        ) + ['coupon_code' => 'F064FIRST']);

        $this->assertNotSame(500, $response->status());
        $this->assertSame($before + 1, $this->orders($store),
            'a guest redeeming a one-per-customer coupon for the FIRST time was refused, so the '
            . 'guard now refuses everyone');
    }

    /** A guest with no coupon at all never enters the block. */
    #[Test]
    public function test_a_guest_with_no_coupon_still_orders(): void
    {
        [, $store, $product] = $this->tenant();
        $cookie = $this->basket($store, $product);
        $before = $this->orders($store);

        $response = $this->checkout($store, $cookie, $this->billing(
            'f064-nocoupon-' . $this->uniqueFixtureRef() . '@example.test'
        ));

        $this->assertNotSame(500, $response->status());
        $this->assertSame($before + 1, $this->orders($store),
            'the plain guest COD checkout stopped working');
    }

    /**
     * A SIGNED-IN SHOPPER NEVER ENTERS THE BLOCK, and that boundary is asserted rather than
     * assumed: the gate is `! auth('customers')->user()`, and `asAShopper()` is used rather than
     * `actingAs($c, 'customers')` because the latter makes `customers` the DEFAULT guard and hides
     * exactly the kind of guard confusion this file is about.
     */
    #[Test]
    public function test_a_signed_in_shopper_is_not_crashed_by_the_guest_only_recheck(): void
    {
        [, $store, $product] = $this->tenant();

        $email = 'f064-signed-' . $this->uniqueFixtureRef() . '@example.test';

        $shopper = Customer::forceCreate([
            'first_name' => 'Signed', 'last_name' => 'In',
            'email' => $email,
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $response = $this->asAShopper($shopper)
            ->post('/' . $store->slug . '/process-order', $this->billing($email) + [
                'payment_type' => 'cod',
                'coupon_code' => 'F064-NO-SUCH-CODE',
            ]);

        $this->assertNotSame(500, $response->status(),
            'the signed-in arm of the same writer crashed on a declined coupon, so the defect is '
            . 'not guest-only and the fix must cover both');
    }
}
