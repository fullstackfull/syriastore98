<?php

namespace Tests\Feature\Commerce;

use App\Models\AddOnManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `P01-C2` ITEM (d) — THE DEPOSIT A SHOPPER IS CHARGED USED THE COUPON'S CONFIGURED RATE, AND THE
 * ARITHMETIC IS PINNED HERE TO THE CENT.
 * =================================================================================================
 *
 * THE DEFECT, MEASURED BEFORE THE FIX through `POST {slug}/process-order` with `payment_type=cod`,
 * the `PartialPayments` module active and a 10% per-product deposit rule — 2 x 100.00 at 10%
 * exclusive tax, 25.00 carriage, a 10% coupon:
 *
 *                          coupon_option = with_deposit        the default (halving) branch
 *     deposit charged      55.00  ->  43.00                    38.50  ->  32.50
 *     second payment      198.00  -> 198.00                   214.50  -> 208.50
 *     TOTAL COLLECTED     253.00  -> 241.00                   253.00  -> 241.00
 *
 * **12.00 per order, in both configurations**, which is the figure
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P01-C2` row names: *"the deposit QUOTED (which uses
 * the cart's money) and the deposit CHARGED disagree — 12.00 on this fixture. A live charge
 * defect."* The coupon really took **22.00** off the 220.00 coupon base — the figure
 * `CouponBasketAllocator` applied, recorded on this very order as
 * `order_coupon_details.applied_discount_amount = 22.00`, and the figure
 * `Api\ApiController::cart_list()` shows the shopper at checkout. `ManageDeposit()` was handed
 * **10.00**: the rate.
 *
 * THE INVARIANT IS WHAT THE CASES ASSERT, not a remembered constant. Both configurations must
 * collect `base + tax + carriage - applied discount` in total, because the coupon is one discount
 * and may be taken off once:
 *
 *     220.00 + 18.00 + 25.00 - 22.00 = 241.00
 *
 * That holds on BOTH branches after the fix and on NEITHER before it, which is why both are driven:
 * `with_deposit` moves the whole error onto the deposit leg, the default branch halves it across
 * the two legs, and a fix that corrected only one leg would pass a test that watched only the
 * other.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID THE FIVE WAYS THIS FILE COULD PASS FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *  1. **The branch might not run at all.** `order_partial_payments` is written only inside the
 *     partial-payment arm, so every case asserts rows there. Without them the deposit is just the
 *     plain arm's total and nothing here is about a deposit.
 *  2. **`ManageDeposit()` might have thrown.** `PaymentService::resolvePartialPaymentDeposit()`
 *     catches and falls back to the server subtotal, so a crash and a correct computation would
 *     both look plausible. The 10% per-product rule makes them different numbers: the module's
 *     answer is built from 22.00 and the fallback is 220.00, which no case tolerates.
 *  3. **The module might not be loaded.** No WorkDo module loads in a test run without an
 *     `add_on_managers` row, and `module_is_active()` resolves through the STORE OWNER'S PLAN on a
 *     route carrying a slug — so the plan's `modules` column is set and `ModuleFacade::has()` is
 *     asserted as a premise.
 *  4. **`PartialPayments` is `Cachable`.** A raw insert into `partial_payments` leaves the module's
 *     own Eloquent read serving the pre-write (empty) answer, which sends it down its
 *     "no per-product rule" limb and returns the SUBTOTAL — measured in
 *     `PartialPaymentDepositSourceTest`, and the reason for the `flushCache()` below.
 *  5. **A right total could be reached by a wrong record.** The narrowness case asserts that
 *     `orders.coupon_price`, `order_coupon_details.coupon_discount_number` and
 *     `coupon_discount_amount` still read **10.00** — the rate — because seventeen display sites
 *     print that figure with a `%` and an independent financial review refused a correction that
 *     moved them.
 *
 * REVERTED AND RE-RUN: with `PartialPaymentDepositCoupon::componentFor()` returning its
 * `$handlerFigure` unconditionally, `test_the_deposit_leg_takes_the_applied_discount_and_not_the_rate`
 * reads 55.00 against 43.00 and `test_the_default_branch_splits_the_applied_discount_across_both_legs`
 * reads 38.50 against 32.50.
 */
class PartialPaymentDepositCouponBasisTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /** The coupon's configured value: a PERCENTAGE, so 10.00 is a rate and not money. */
    private const RATE = 10.0;

    /** 2 x 100.00 at 10% exclusive tax = a 220.00 coupon base, so 10% of it is 22.00. */
    private const BASE = 220.0;

    private const APPLIED = 22.0;

    /** The band and the carriage as the cart re-prices them once the coupon is in. */
    private const TAX = 18.0;

    private const CARRIAGE = 25.0;

    /** `base + tax + carriage - applied`: what the two legs must collect between them. */
    private const TOTAL_OWED = 241.0;

    /** 10% of the 220.00 line, which is the module's own per-product rule. */
    private const DEPOSIT_BEFORE_COMPONENTS = 22.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTaxedCheckout(100.00, 2, 10.0, self::CARRIAGE, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
    }

    /**
     * The module, through the PRODUCTION loader and its own migrations.
     *
     * Enabling it any other way would prove something about the harness rather than about the
     * application; this follows `PartialPaymentDepositSourceTest`.
     */
    private function enablePartialPayments(): void
    {
        AddOnManager::create([
            'module' => 'PartialPayments', 'name' => 'Partial Payments',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'partial-payments',
        ]);
        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['PartialPayments']);

        $this->assertTrue(\App\Facades\ModuleFacade::has('PartialPayments'),
            'premise: the module is registered with the loader. Without the add_on_managers row no '
            . 'WorkDo module loads in a test run, so the deposit arm does not exist.');

        foreach (glob(base_path('packages/workdo/PartialPayments/src/database/migrations/*.php')) ?: [] as $file) {
            $migration = require $file;
            if (is_object($migration) && method_exists($migration, 'up')) {
                $migration->up();
            }
        }

        $this->assertTrue(Schema::hasTable('order_partial_payments'),
            'premise: the module table exists, so the row this file reads as its liveness signal '
            . 'is not swallowed by a missing table.');

        /* `module_is_active()` resolves through the STORE OWNER'S PLAN on any route that carries a
           slug, so without this the arm is unreachable and every figure below would be the plain
           arm's total. */
        DB::table('plans')->where('id', $this->ssMerchant->plan_id)->update(['modules' => 'PartialPayments']);
        Cache::forget('admin_details');
    }

    /** @param  array<string,string>  $extra  store settings beyond the deposit basics */
    private function configureDeposit(array $extra = []): void
    {
        foreach (array_merge([
            'enable_partial_payment' => 'on',
            'deposit_selection' => 'pay_deposit',
            'deposit_type' => 'percent',
            'deposit_amount' => '10',
            'force_deposit' => 'on',
        ], $extra) as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $this->ssMerchant->id, 'store_id' => $this->ssStore->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        DB::table('partial_payments')->insert([
            'product_id' => $this->ssProduct->id,
            'enable_deposit' => 'on', 'force_deposit' => 'on',
            'deposit_type' => 'percent', 'deposit_amount' => 10,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* See trap 4 on the class: a raw insert leaves the module's own read serving the empty
           answer, which returns the SUBTOTAL and makes the fallback indistinguishable from a
           correct computation. */
        (new \Workdo\PartialPayments\app\Models\PartialPayments)->flushCache();
    }

    private function seedPercentageCoupon(): void
    {
        DB::table('coupons')->insert([
            'coupon_name' => 'Deposit Percent', 'coupon_code' => 'DEPPCT',
            'coupon_type' => 'percentage', 'discount_amount' => self::RATE,
            'coupon_limit' => 0, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'store_id' => $this->ssStore->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Coupon)->flushCache();
    }

    /**
     * Drive the checkout and return the deposit leg, the pending leg and the order.
     *
     * @return object{order: object, deposit: float, pending: float, printed: ?object}
     */
    private function depositCheckout(array $checkoutExtra = []): object
    {
        $this->primeTaxedCheckout();
        $this->postTaxedCheckout('cod', $checkoutExtra);

        $order = DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order,
            'premise: the checkout wrote no order at all, so nothing below is about a deposit');

        $legs = DB::table('order_partial_payments')
            ->where('order_id', $order->product_order_id)->get();

        $this->assertCount(2, $legs,
            'premise: the PARTIAL-PAYMENT arm is the one that ran and wrote both legs. That table '
            . 'is written only inside it, so without two rows some other arm priced this order and '
            . 'every figure below is about the wrong thing (trap 1 on the class).');

        $deposit = (float) $legs->firstWhere('payment', 'Deposit')->payment_amount;
        $pending = (float) $legs->firstWhere('payment', 'Second Payment')->payment_amount;

        $this->assertSame(round($deposit, 2), round((float) $order->final_price, 2),
            'premise: `orders.final_price` IS the deposit on this arm (GAP-1395), so the two must '
            . 'agree or the leg this file measures is not the charge the order records.');

        $this->assertNotSame(round(self::BASE, 2), round($deposit, 2),
            'premise: the deposit is the module\'s own figure and not `resolvePartialPaymentDeposit()`\'s '
            . 'catch-limb fallback to the server subtotal (trap 2 on the class).');

        return (object) [
            'order' => $order,
            'deposit' => $deposit,
            'pending' => $pending,
            'printed' => DB::table('order_coupon_details')->where('order_id', $order->id)->first(),
        ];
    }

    /**
     * THE DEFECT, ON THE BRANCH THAT PUTS THE WHOLE COUPON ON THE DEPOSIT LEG.
     *
     * `coupon_option = with_deposit` makes `ManageDeposit()` do `$deposit_price -= $coupon_price`
     * once, with nothing taken off the pending leg — so the deposit is the entire error and the
     * figure is unambiguous. MEASURED 55.00 before the fix and 43.00 after it.
     *
     * The expectation is BUILT from the components rather than written as 43.00, so a fixture
     * change that moved the band or the carriage fails as an arithmetic disagreement instead of
     * silently re-describing a different scenario.
     */
    public function test_the_deposit_leg_takes_the_applied_discount_and_not_the_rate(): void
    {
        $this->enablePartialPayments();
        $this->configureDeposit(['coupon_option' => 'with_deposit']);
        $this->seedPercentageCoupon();

        $result = $this->depositCheckout(['coupon_code' => 'DEPPCT']);

        $this->assertSame(
            round(self::DEPOSIT_BEFORE_COMPONENTS - self::APPLIED + self::TAX + self::CARRIAGE, 2),
            round($result->deposit, 2),
            'the deposit must subtract the 22.00 the basket really lost, not the coupon\'s 10.00 '
            . 'configured rate. Before the fix this read 55.00 — a 12.00 overcharge on every such '
            . 'order, and 12.00 more than the figure cart_list() quoted the shopper.'
        );

        $this->assertSame(43.00, round($result->deposit, 2),
            'and the same figure stated absolutely, so the components and the charge cannot drift '
            . 'together into agreement');

        $this->assertSame(round(self::TOTAL_OWED, 2), round($result->deposit + $result->pending, 2),
            'the two legs between them collect base + tax + carriage - applied discount. 253.00 '
            . 'before the fix: the coupon was taken off at its rate, so the shopper paid 12.00 for '
            . 'a discount they had been granted.'
        );
    }

    /**
     * THE DEFAULT BRANCH, WHERE THE ERROR IS SPLIT — so a one-leg fix cannot pass this file.
     *
     * With none of `tax_option` / `shipping_option` / `coupon_option` set to `with_deposit` or
     * `with_future_payment`, the module halves all three components and takes the half-coupon off
     * BOTH legs. MEASURED 38.50 / 214.50 before the fix and 32.50 / 208.50 after it — the same
     * 12.00 in total, arriving as 6.00 on each leg.
     */
    public function test_the_default_branch_splits_the_applied_discount_across_both_legs(): void
    {
        $this->enablePartialPayments();
        $this->configureDeposit();
        $this->seedPercentageCoupon();

        $result = $this->depositCheckout(['coupon_code' => 'DEPPCT']);

        $half = static fn (float $v): float => round($v / 2, 2);

        $this->assertSame(
            round(self::DEPOSIT_BEFORE_COMPONENTS - $half(self::APPLIED) + $half(self::TAX) + $half(self::CARRIAGE), 2),
            round($result->deposit, 2),
            'the deposit leg takes HALF the applied 22.00, i.e. 11.00. Before the fix it took half '
            . 'of the 10.00 rate and read 38.50.'
        );

        $this->assertSame(32.50, round($result->deposit, 2),
            'stated absolutely as well, for the reason the sibling case gives');

        $this->assertSame(208.50, round($result->pending, 2),
            'and the pending leg takes the other half. 214.50 before the fix — the leg a deposit-only '
            . 'correction would have left wrong.'
        );

        $this->assertSame(round(self::TOTAL_OWED, 2), round($result->deposit + $result->pending, 2),
            'the same invariant as the sibling case: one coupon, taken off once, 241.00 in total');
    }

    /**
     * NARROWNESS, WHICH IS THE WHOLE SAFETY ARGUMENT FOR THE FIX.
     *
     * An independent financial review refused overriding `coupon_info.coupon_discount_amount` at
     * `PaymentController::processCoupon()` because seventeen display sites build
     * `'-' . coupon_discount_amount . '%'`, two of them inside `whatsapp()` — a message a customer
     * reads, where `-10%` is TRUE. So this case asserts that the rate is still recorded as the rate
     * on the same order whose deposit now uses the money: a correction that moved these columns
     * would be the refused change wearing this one's clothes.
     */
    public function test_the_printed_rate_and_the_recorded_columns_are_untouched(): void
    {
        $this->enablePartialPayments();
        $this->configureDeposit(['coupon_option' => 'with_deposit']);
        $this->seedPercentageCoupon();

        $result = $this->depositCheckout(['coupon_code' => 'DEPPCT']);

        $this->assertSame(43.00, round($result->deposit, 2),
            'premise: this is the corrected order, so the columns below are being read on the row '
            . 'whose deposit really did change');

        $this->assertSame(round(self::RATE, 2), round((float) $result->order->coupon_price, 2),
            '`orders.coupon_price` still records the coupon\'s headline figure (P4-F120). It feeds '
            . 'display and is not the deposit basis.');

        $this->assertNotNull($result->printed, 'premise: the coupon detail row exists');

        $this->assertSame(round(self::RATE, 2), round((float) $result->printed->coupon_discount_number, 2),
            '`coupon_discount_number` is the configured percentage and must stay printable as `-10%`');

        $this->assertSame(round(self::RATE, 2), round((float) $result->printed->coupon_discount_amount, 2),
            '`coupon_discount_amount` unchanged: the review named this column by name');

        $this->assertSame(round(self::APPLIED, 2), round((float) $result->printed->applied_discount_amount, 2),
            'and the applied figure the deposit now uses is the one already recorded here by '
            . '`AppliedCouponDiscount::fromServerCart()` — so the deposit basis and the financial '
            . 'record agree rather than being two independent derivations.'
        );
    }

    /**
     * THE CONTROL: WITH NO COUPON THE FIX CHANGES NOTHING.
     *
     * Without this case every figure above could be produced by a change that subtracted 22.00
     * from any deposit. It also pins the no-coupon arithmetic, so the coupon's contribution to the
     * cases above is a difference between two measured runs and not a single reading.
     */
    public function test_a_basket_with_no_coupon_is_charged_exactly_as_before(): void
    {
        $this->enablePartialPayments();
        $this->configureDeposit(['coupon_option' => 'with_deposit']);

        $result = $this->depositCheckout();

        $bandOnTheWholeBasket = 20.0;

        /* The module reads the cart line's TAXED price (2 x 110.00), which is also the coupon base,
           so the per-product rule and the coupon work off one number. Stated as a premise because
           every expectation in this file is built on it. */
        $this->assertSame(
            round(self::RATE * self::BASE / 100, 2),
            round(self::DEPOSIT_BEFORE_COMPONENTS, 2),
            'premise: the 10% per-product rule on the 220.00 taxed line is 22.00, which is what the '
            . 'module charges before components');

        $this->assertSame(
            round(self::DEPOSIT_BEFORE_COMPONENTS + $bandOnTheWholeBasket + self::CARRIAGE, 2),
            round($result->deposit, 2),
            'with no coupon there is nothing to subtract and the band is the undiscounted 20.00, so '
            . 'the deposit is 67.00 — identical before and after the fix, which is what makes the '
            . 'coupon cases attributable to the coupon.'
        );

        $this->assertSame(0.0, round((float) $result->order->coupon_price, 2),
            'premise: no coupon was applied, so this case is the control it claims to be');

        $this->assertNull($result->printed,
            'premise: and no coupon detail row was written, so no applied figure existed to use');
    }
}
