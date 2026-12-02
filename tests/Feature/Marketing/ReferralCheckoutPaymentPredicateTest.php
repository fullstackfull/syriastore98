<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Services\PaymentVerificationService;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `MKT-005` / `D-06` / `J37` — A REFERRAL COMMISSION IS EARNED BY A PAYMENT, NOT BY AN ORDER.
 * =================================================================================================
 *
 * THIS FILE EXISTS BECAUSE THE WHOLE OF `ReferralRewardsTest` PROVED THE MECHANISM AND NOTHING
 * ABOUT A CHECKOUT. Every case there calls `grantFor()`/`reverseFor()` directly or saves an `Order`
 * model, so the seven call sites' own gate —
 * `auth('customers')->user() && module_is_active('ProductAffiliate')` — was never exercised, and
 * `module_is_active()` answers FALSE from a test body with nobody signed in (CLAUDE.md §1). An
 * independent review named this as the test to write first, and it is the one that found the money
 * defect below.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFECT, MEASURED HERE BEFORE ANYTHING WAS CHANGED (2026-12-02)
 * -------------------------------------------------------------------------------------------------
 *
 * `ReferralRewards::grant()` read `final_price` and nothing else. No limb of it, and no limb of any
 * of the seven call sites, asked about `payment_status`. So a **cash-on-delivery** checkout — which
 * owner decision **D-06** records as `Pending` at creation, *"Do not credit a merchant wallet at
 * order creation"* — credited a referrer a percentage of an order for which **no cash has arrived
 * and may never arrive**.
 *
 * MEASURED ON THE REAL WEB DOOR, `POST {storeSlug}/get-payment-status`
 * (`PaymentController::getProductStatus()`), with a real shopper session and a merchant who has
 * switched a 10% referral programme on:
 *
 *     COD checkout, 250.00 basket   order payment_status = Pending   commission credited = 25.00
 *
 * AND THE REVERSAL CANNOT CLEAN IT UP: `OrderObserver::reverseReferralRewardIfSettled()` fires on a
 * `delivered_status` transition into `FulfilmentStateMachine::TERMINAL`, so a COD order that is
 * simply never collected keeps the commission for ever. The abuse path needs no privilege at all —
 * registration is open, `customers.email` is unique PER STORE only, so one person holds two
 * accounts in one store, arrives on the second with the first's `affiliate_code`, and the
 * self-referral check compares `used_affiliate_code` with the BUYER ROW's own code: row identity,
 * not person identity, so the second account is a legitimate referrer.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE FIX IS, AND WHY IT IS TWO HALVES RATHER THAN ONE REFUSAL
 * -------------------------------------------------------------------------------------------------
 *
 * Refusing an unpaid order would close the defect and silently delete the reward for every COD
 * shopper in the product, which the owner's standing frame forbids (*"Do not achieve closure by
 * silently removing functionality"*). So the commission MOVES to the event that means the money
 * arrived, which is exactly where `D-06` already moved the merchant's own wallet credit:
 *
 *   1. {@see \App\Support\Referrals\ReferralRewards::grant()} refuses an order whose
 *      `payment_status` is not settled — read from the `orders` ROW, not from the object handed in;
 *   2. {@see \App\Observers\OrderObserver::updated()} grants on the `payment_status` TRANSITION,
 *      the same hook that calls `OrderFinancialService::syncFromOrder()`.
 *
 * So a verified gateway still pays at the call site (the row is already `Paid` when it runs), a COD
 * order pays when collection is recorded, and an uncollected COD order pays nobody.
 *
 * THE OBSERVER REALLY SEES EVERY TRANSITION, and that was measured rather than assumed, because a
 * mass update fires no model event: every `payment_status` write in `app/` is
 * `$order->payment_status = …` on a model, with no `Order::where(...)->update()` and no
 * `DB::table('orders')->update()` touching the column anywhere.
 * {@see test_no_builder_update_writes_the_order_payment_status} asserts it, so a future mass update
 * cannot quietly take a grant off the path. **THE SITE COUNT THAT STOOD HERE IS GONE
 * DELIBERATELY** (`GAP-1147`): it said *"63 sites"*, nothing asserted 63, and the same unchecked
 * figure had reached FOUR docblocks on this surface (two in `app/`, two in `tests/`) plus a
 * disposition document, FIVE live copies and not one of them checked -- which is
 * CLAUDE.md's *"a duplicated figure is only safe if something checks it"* in the one family that
 * had already been bitten by it. The CLAIM is the half that matters and the half that is checked.
 */
final class ReferralCheckoutPaymentPredicateTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const BASKET_TOTAL = 250.00;

    private const PERCENTAGE = 10;

    private const REFERRER_CODE = 111111;

    protected function setUp(): void
    {
        parent::setUp();

        // The order writer mails the shopper and the store owner on success.
        Mail::fake();
    }

    /*
     * =============================================================================================
     * THE PREMISES — without these every case below passes against a door it never reached
     * =============================================================================================
     */

    /**
     * THE CHECKOUT REALLY REACHES THE REFERRAL WRITER.
     *
     * Three things have to be true at once and each one fails silently: the shopper must be on the
     * `customers` guard, `module_is_active('ProductAffiliate')` must answer true (which needs an
     * `add_on_managers` row AND the store owner's plan to list the module), and the merchant must
     * have an enabled `affiliate_settings` row. With any one of them false the commission is 0.00
     * for a reason that has nothing to do with payment, and the measurement below would be a
     * fixture reading itself.
     *
     * So this drives a checkout that IS settled and asserts the commission landed.
     */
    public function test_the_premise_a_settled_checkout_reaches_the_referral_writer(): void
    {
        [$store, $referrer, $buyer] = $this->storeWithAReferralProgramme();
        $this->fillBasket($store, $buyer);

        $this->drivePaidCheckout($store, $buyer);

        $order = $this->onlyOrder($store);

        $this->assertSame(
            'Paid',
            (string) $order->payment_status,
            'PREMISE FAILED: the verification record was not redeemed, so this is not a settled '
            . 'checkout and the control below proves nothing.'
        );

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'PREMISE FAILED: a SETTLED checkout credited no commission, so every refusal measured '
            . 'in this file could be a fixture that never reached the referral writer at all.'
        );
    }

    /**
     * NO BUILDER UPDATE WRITES `orders.payment_status`, so the observer hook is a real path.
     *
     * `Order::where(...)->update()` and `DB::table('orders')->...->update()` fire NO Eloquent
     * event, so a single such writer would move an order to Paid with no grant and no trace.
     * Censused over `app/` with comments stripped by the tokenizer, because a docblock quoting the
     * spelling is indistinguishable from code to a text search (CLAUDE.md §3).
     *
     * THE FIRST VERSION OF THIS CENSUS WAS LINE-KEYED AND BLIND TO THE SHAPE IT HUNTED, which is
     * worth recording because it was caught by its own positive control rather than by a reviewer.
     * It asked whether ONE LINE held both `->update(` and `payment_status` — and a builder update
     * is written with the receiver on one line and the payload keys on the next, so
     * `DB::table('orders')->where(...)->update([` / `'payment_status' => 'Paid',` / `])` matched
     * nothing. The exemption for the safe shape never fired either, which is what the control
     * noticed: *an exemption that never matches cannot be told from one that matches everything.*
     * That is CLAUDE.md's "dangerous-spellings list wearing a safe-set costume", one layer in.
     *
     * SO IT IS STATEMENT-BASED AND TABLE-KEYED. Statements are split on `;`, which is coarse but
     * cannot miss a multi-line payload; a statement is reported when it names the `orders` table
     * through a BUILDER (`DB::table('orders')`, or `Order::where`/`Order::query`) and carries a
     * write verb (`update`, `increment`, `decrement`, `upsert`) with `payment_status` in it. A
     * model-instance write — `$order->payment_status = …; $order->save();` or
     * `$order->update([...])` — matches neither, which is the point.
     *
     * AND THE DETECTOR IS VALIDATED ON A FIXTURE BEFORE IT IS BELIEVED, because an absence census
     * over a population of zero is satisfied by a detector that sees nothing at all — and this one
     * already was once. {@see test_the_premise_the_builder_update_detector_can_actually_fail} drives
     * it against four shapes it must catch, multi-line ones included, and four it must not.
     */
    public function test_no_builder_update_writes_the_order_payment_status(): void
    {
        $offenders = [];
        $files = $this->phpFilesUnder(base_path('app'));
        $sawTheColumn = 0;

        foreach ($files as $file) {
            $source = $this->sourceWithoutComments($file);

            if (str_contains($source, 'payment_status')) {
                $sawTheColumn++;
            }

            foreach ($this->builderWritesToTheOrderPaymentStatus($source) as $statement) {
                $offenders[] = str_replace(base_path() . '/', '', $file) . ': ' . $statement;
            }
        }

        $this->assertGreaterThan(
            500,
            count($files),
            'PREMISE FAILED: the scan read ' . count($files) . ' files under `app/`, so the absence '
            . 'asserted below is an absence from almost nothing.'
        );

        $this->assertGreaterThan(
            20,
            $sawTheColumn,
            'PREMISE FAILED: only ' . $sawTheColumn . ' files under `app/` mention `payment_status` '
            . 'in their STRIPPED source. Either the comment stripper ate the code or the column was '
            . 'renamed, and either way this census is looking for a string that is not there.'
        );

        $this->assertSame([], $offenders, sprintf(
            "A builder update writes `orders.payment_status`:\n  %s\n\n"
            . 'A builder update fires NO Eloquent event, so `OrderObserver::updated()` would never '
            . 'see that transition: the order would become Paid and no referral commission would '
            . 'ever be granted for it, silently. Either route the write through a model save, or '
            . 'grant explicitly beside it.',
            implode("\n  ", $offenders)
        ));
    }

    /**
     * THE DETECTOR CAN FAIL, DRIVEN BOTH WAYS. Without this the case above is an absence measured
     * by an instrument nothing has tested — which is exactly how its own first version passed while
     * seeing none of the shape it hunted.
     */
    public function test_the_premise_the_builder_update_detector_can_actually_fail(): void
    {
        $mustCatch = [
            'raw builder, one line' => "DB::table('orders')->where('id', 1)->update(['payment_status' => 'Paid']);",
            'raw builder, payload on later lines' => "DB::table('orders')
    ->where('id', \$id)
    ->update([
        'payment_status' => 'Paid',
    ]);",
            'Eloquent mass update' => "Order::where('store_id', \$s)->update(['payment_status' => 'Paid']);",
            'Eloquent query builder' => "Order::query()->whereKey(\$id)->update(['payment_status' => \$new]);",
        ];

        foreach ($mustCatch as $what => $source) {
            $this->assertNotSame(
                [],
                $this->builderWritesToTheOrderPaymentStatus($source),
                sprintf('the detector does not see a builder update written as "%s"', $what)
            );
        }

        $mustNotCatch = [
            'model property assignment' => "\$order->payment_status = 'Paid';
\$order->save();",
            'model instance update' => "\$order->update(['payment_status' => 'Paid']);",
            'another table entirely' => "DB::table('store_order_financials')->where('id', 1)->update(['payment_status' => 'paid']);",
            'a read, not a write' => "\$paid = DB::table('orders')->where('id', 1)->value('payment_status');",
        ];

        foreach ($mustNotCatch as $what => $source) {
            $this->assertSame(
                [],
                $this->builderWritesToTheOrderPaymentStatus($source),
                sprintf('the detector reports "%s", which is not a builder write to orders.payment_status', $what)
            );
        }
    }

    /**
     * Statements that write `orders.payment_status` through a BUILDER rather than a model.
     *
     * @return list<string>
     */
    private function builderWritesToTheOrderPaymentStatus(string $source): array
    {
        $found = [];

        foreach (explode(';', $source) as $statement) {
            if (! str_contains($statement, 'payment_status')) {
                continue;
            }

            // A write verb, not a read.
            if (! preg_match('/->(update|updateOrInsert|upsert|increment|decrement)\s*\(/', $statement)) {
                continue;
            }

            // The `orders` table, named through a builder. A model INSTANCE names neither.
            $namesOrdersBuilder = preg_match('/DB::table\s*\(\s*[\'"]orders[\'"]/', $statement) === 1
                || preg_match('/\bOrder::(where|query|whereKey|whereIn)\b/', $statement) === 1;

            if (! $namesOrdersBuilder) {
                continue;
            }

            $found[] = trim(preg_replace('/\s+/', ' ', $statement));
        }

        return $found;
    }

    /*
     * =============================================================================================
     * THE DEFECT — `D-06`'s COD ORDER MUST NOT PAY A COMMISSION
     * =============================================================================================
     */

    /**
     * A COD CHECKOUT CREDITS NOTHING, BECAUSE NO CASH HAS ARRIVED.
     *
     * MEASURED BEFORE THE FIX: `payment_status` Pending, commission 25.00 credited.
     */
    public function test_a_cash_on_delivery_checkout_credits_no_commission(): void
    {
        [$store, $referrer, $buyer] = $this->storeWithAReferralProgramme();
        $this->fillBasket($store, $buyer);

        $this->driveCodCheckout($store, $buyer);

        $order = $this->onlyOrder($store);

        $this->assertSame(
            PaymentVerificationService::STATUS_PENDING,
            (string) $order->payment_status,
            'PREMISE FAILED: the COD checkout did not record the order as Pending, so this case is '
            . 'not measuring `D-06` at all.'
        );

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'A referral commission was credited for an order the system itself records as Pending. '
            . 'Owner decision `D-06`: COD orders start unpaid and nothing is credited at order '
            . 'creation. No cash has arrived, the shopper can simply refuse the parcel, and '
            . '`OrderObserver::reverseReferralRewardIfSettled()` fires only on a `delivered_status` '
            . 'transition -- so an uncollected COD order keeps the commission for ever.'
        );

        $this->assertSame(
            0,
            (int) DB::table('affiliate_transactions')->where('order_id', $order->id)->count(),
            'and no log row claims a commission that was not earned'
        );
    }

    /**
     * AND THE REWARD IS NOT DELETED: IT ARRIVES WHEN THE MONEY DOES.
     *
     * This is the half that keeps the fix a fix rather than a removal. The same COD order is then
     * settled the way the product settles one — a `payment_status` write through the model, which
     * is what `OrderController::order_payment_status` and every gateway arm do — and the
     * commission lands then.
     */
    public function test_settling_the_cash_on_delivery_order_credits_the_commission_then(): void
    {
        [$store, $referrer, $buyer] = $this->storeWithAReferralProgramme();
        $this->fillBasket($store, $buyer);

        $this->driveCodCheckout($store, $buyer);

        $order = $this->onlyOrder($store);

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'PREMISE FAILED: the commission was already credited before collection, so this case '
            . 'cannot tell "granted on settlement" from "granted at creation".'
        );

        $model = Order::query()->whereKey($order->id)->first();
        $model->payment_status = PaymentVerificationService::STATUS_PAID;
        $model->save();

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'The commission was not granted when the order was settled, so the payment predicate '
            . 'has DELETED the referral reward for every cash-on-delivery shopper rather than '
            . 'deferring it. The owner forbids closing a requirement by removing functionality.'
        );

        $this->assertSame(
            1,
            (int) DB::table('affiliate_transactions')->where('order_id', $order->id)->count(),
            'and exactly one log row records it'
        );
    }

    /**
     * SETTLING TWICE PAYS ONCE — AND THE MIDDLE STEP NOW REVERSES, WHICH IS `J382`.
     *
     * THIS CASE'S ASSERTION CHANGED ON 2026-12-02 AND THE OLD ONE WAS NOT WRONG, which is why the
     * whole reasoning is kept here rather than replaced with a number. It drove
     * `Paid -> Pending -> Paid` and asserted the balance stayed 25.00: correct for its own purpose
     * (the `$already` predicate is per (store, order), so a re-settlement cannot re-grant) and, as
     * an independent review of the `J37` remediation pointed out, **a photograph of a money defect
     * sitting beside it**. Nothing reversed the transition OUT of settled, so the middle step —
     * `Pending`, an order the system itself records as unpaid — left the commission on the balance.
     * `OrderFinancialService` has had BOTH arms all along; the referral path had one.
     *
     * SO THE SEQUENCE NOW REVERSES ONCE AND DOES NOT PAY AGAIN, and the two halves of that are
     * asserted separately below because they are two different guarantees.
     *
     * AND THE "DOES NOT PAY AGAIN" HALF IS A CHOICE RATHER THAN A CONSEQUENCE, lodged as the owner
     * question `J382`. A merchant who mis-clicks `Unpaid` and corrects it costs the referrer their
     * commission permanently, because `$already` keys on the `affiliate_transactions` row and
     * `MKT-005`'s «سجل حركات» deliberately keeps a reversed row rather than deleting it. The other
     * reading — key `$already` on *a grant that has not been reversed* — was built and refused for
     * a measured reason, which `OrderObserver::reverseReferralRewardIfNoLongerPaid()` carries in
     * full: `SettledOrderRule` reads `delivered_status` and `return_price`, a REFUNDED order moves
     * NEITHER, so a refunded order later marked Paid would re-grant a commission on money that had
     * gone back. The conservative direction is taken because paying too rarely can be corrected by
     * a decision while paying too often is money already gone — the same asymmetry `J380` records.
     *
     * The settled-to-settled control (`Paid -> Completed -> Paid`, which must move nothing at all)
     * lives with the rest of the reversal keying in
     * `ReferralReversalCoversTheLineReturnAndTheUnsettledPaymentTest`.
     */
    public function test_settling_the_order_twice_credits_the_commission_once(): void
    {
        [$store, $referrer, $buyer] = $this->storeWithAReferralProgramme();
        $this->fillBasket($store, $buyer);
        $this->driveCodCheckout($store, $buyer);

        $order = $this->onlyOrder($store);

        $model = Order::query()->whereKey($order->id)->first();
        $model->payment_status = PaymentVerificationService::STATUS_PAID;
        $model->save();

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'PREMISE FAILED: settling the order credited nothing, so the two assertions below '
            . 'are satisfied by a balance that was always zero.'
        );

        foreach (['Pending', PaymentVerificationService::STATUS_PAID] as $status) {
            $model = Order::query()->whereKey($order->id)->first();
            $model->payment_status = $status;
            $model->save();
        }

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'the re-settlement paid the commission a SECOND time, or the middle `Pending` step '
            . 'never took the first one back. `$already` is per (store, order) and the reversal is '
            . 'idempotent on its own trail, so exactly one grant and exactly one reversal is the '
            . 'contract -- see `J382` above for why the re-settlement deliberately does not pay.'
        );

        $this->assertSame(
            1,
            (int) DB::table('affiliate_transactions')->where('order_id', $order->id)->count(),
            '`MKT-005` requires a transaction log, and the reversal must neither delete its own '
            . 'entry nor let a second one be written for one order'
        );

        $this->assertSame(
            1,
            \App\Models\AuditLog::query()
                ->where('action', ReferralRewards::REVERSED)
                ->where('subject_id', $order->id)
                ->count(),
            'the commission was taken back more than once. The clamp holds the balance at zero '
            . 'whatever happens, so the trail is the only assertion that can see a second debit on '
            . 'a referrer who has earned more than this one commission.'
        );
    }

    /**
     * AN ORDER THAT IS CANCELLED RATHER THAN COLLECTED PAYS NOBODY, EVER.
     *
     * The straight line through the defect: place a COD order, never collect it, cancel it. Before
     * the fix this left 25.00 on a balance the reversal could not reach, because the grant had
     * already happened and `Unpaid` is what cancellation writes.
     */
    public function test_an_uncollected_order_that_is_cancelled_never_pays_a_commission(): void
    {
        [$store, $referrer, $buyer] = $this->storeWithAReferralProgramme();
        $this->fillBasket($store, $buyer);
        $this->driveCodCheckout($store, $buyer);

        $order = $this->onlyOrder($store);

        $model = Order::query()->whereKey($order->id)->first();
        $model->delivered_status = \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED;
        $model->payment_status = 'Unpaid';
        $model->save();

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'an uncollected, cancelled COD order left a commission on a referrer balance'
        );
    }

    /*
     * =============================================================================================
     * FIXTURE
     * =============================================================================================
     */

    /**
     * A STORE WHOSE MERCHANT HAS SWITCHED A 10% REFERRAL PROGRAMME ON, plus a referrer and a buyer
     * who arrived with the referrer's code.
     *
     * @return array{0: \App\Models\Store, 1: Customer, 2: Customer}
     */
    private function storeWithAReferralProgramme(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'j37-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'modules' => 'ProductAffiliate',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        /* Several handlers read the platform admin through `Cache::remember('admin_details', ...)`,
           and `module_is_active()` memoises the store owner under `user_by_store_<id>` for an hour
           -- so without both forgets the gate reads the pre-fixture rows. */
        Cache::forget('admin_details');
        Cache::forget('user_by_store_' . $store->created_by);

        /*
         * THE MODULE ROW, AND `Module::find()` IS `Cache::rememberForever` SO THE FORGET IS THE
         * LOAD-BEARING LINE. CLAUDE.md records a helper that inserted the row in `setUp` after
         * something had already called `allModules()`, so nothing anything read ever changed.
         *
         * Inserting the row does NOT load the module's provider: `loadAddons()` ran at boot, long
         * before this. What the row controls is `module_is_active()`, which is the HOST's gate on
         * the seven referral call sites -- exactly the gate this file exists to drive.
         *
         * AND IT IS AN ELOQUENT WRITE, WHICH IS THE LOAD-BEARING DETAIL: the first version of this
         * fixture used `DB::table('add_on_managers')->updateOrInsert()` and the whole file read
         * GREEN AGAINST THE UNFIXED CODE. `AddOnManager` is `Cachable`, so `find()`'s own
         * `AddOnManager::where('module', $name)->first()` served the PRE-WRITE (null) answer and
         * `Cache::rememberForever` then froze a Module object whose `addon` is null -- so
         * `isEnabled()` answered FALSE for the rest of the process and the referral writer was
         * never reached. Measured from inside a real request: `has` true, `isEnabled('X')` true (it
         * takes the argument branch and queries directly), `find('X')->isEnabled()` FALSE,
         * `module_is_active()` FALSE, commission 0.00 -- which is indistinguishable from a working
         * payment predicate. That is CLAUDE.md's raw-write-to-a-Cachable-model trap arriving in the
         * fixture written to catch a money defect, and it is why
         * `test_the_premise_a_settled_checkout_reaches_the_referral_writer` exists at all.
         */
        \App\Models\AddOnManager::updateOrCreate(
            ['module' => 'ProductAffiliate'],
            ['name' => 'ProductAffiliate', 'package_name' => 'product-affiliate', 'is_enable' => 1]
        );
        Cache::forget('ProductAffiliate');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([
            ['countries', ['id' => 101, 'name' => 'Syria']],
            ['states', ['id' => 1, 'name' => 'Damascus', 'country_id' => 101]],
            ['cities', ['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1]],
        ] as [$table, $row]) {
            DB::table($table)->insertOrIgnore($row + ['created_at' => now(), 'updated_at' => now()]);
        }

        DB::table('affiliate_settings')->insert([
            'percentage' => self::PERCENTAGE, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
            'store_id' => $store->id, 'created_by' => $merchant->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $referrer = $this->shopper($store->id, ['affiliate_code' => self::REFERRER_CODE]);
        $buyer = $this->shopper($store->id, [
            'affiliate_code' => 222222,
            'used_affiliate_code' => self::REFERRER_CODE,
        ]);

        return [$store, $referrer, $buyer];
    }

    /** `forceCreate` because these columns are outside `$fillable`; Eloquent because `Customer` is `Cachable`. */
    private function shopper(int $storeId, array $attributes = []): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate(array_merge([
            'first_name' => 'J37', 'last_name' => 'Shopper',
            'email' => 'j37-' . uniqid('', true) . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $storeId, 'status' => 1, 'register_type' => 'email',
            'commission_amount' => 0,
        ], $attributes));
    }

    private function fillBasket($store, Customer $buyer): Product
    {
        $product = Product::withoutEvents(fn () => Product::forceCreate([
            'name' => 'j37-' . uniqid(), 'slug' => 'j37-' . uniqid(),
            'price' => self::BASKET_TOTAL, 'sale_price' => self::BASKET_TOTAL,
            'product_stock' => 50, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'trending' => 0, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]));

        DB::table('carts')->insert([
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
            'customer_id' => $buyer->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $product;
    }

    /** The stored checkout state `PaymentController::getProductStatus()` reads. */
    private function state($store, Customer $buyer, string $paymentType): array
    {
        return [
            'slug' => $store->slug, 'store_id' => $store->id,
            'customer_id' => $buyer->id, 'payment_type' => $paymentType,
            'shipping_final_price' => 0, 'tax_price' => 0,
            'cartlist_final_price' => self::BASKET_TOTAL, 'coupon_info' => null,
            'billing_info' => [
                'firstname' => 'J', 'lastname' => '37', 'email' => 'j37@example.test',
                'billing_user_telephone' => '555111222', 'billing_address' => 'Street',
                'billing_postecode' => '11111', 'billing_country' => '101',
                'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
                'delivery_address' => 'Street', 'delivery_postcode' => '11111',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ];
    }

    private function driveCodCheckout($store, Customer $buyer): void
    {
        $state = $this->state($store, $buyer, 'cod');

        $this->asAShopper($buyer)
            ->withSession(['request_data' => $state])
            ->post('/' . $store->slug . '/get-payment-status', $state);
    }

    /**
     * THE SAME DOOR WITH A REDEEMABLE VERIFICATION IN THE SESSION, which is how a settled gateway
     * checkout reaches it: `resolveOrderPaymentStatus()` answers `Paid` for a type that is not in
     * `ENFORCED_PAYMENT_TYPES` as soon as a record naming that type exists, and a record carrying
     * no `checkout_nonce` skips the nonce comparison (its own docblock says so).
     */
    private function drivePaidCheckout($store, Customer $buyer): void
    {
        $state = $this->state($store, $buyer, 'stripe');

        $this->asAShopper($buyer)
            ->withSession([
                'request_data' => $state,
                PaymentVerificationService::SESSION_KEY => [
                    'payment_type' => 'stripe',
                    'reason' => 'test fixture',
                    'captured_amount' => (string) self::BASKET_TOTAL,
                    'expected_amount' => (string) self::BASKET_TOTAL,
                    'verified_at' => now()->toIso8601String(),
                    'checkout_nonce' => null,
                ],
            ])
            ->post('/' . $store->slug . '/get-payment-status', $state);
    }

    /**
     * A SHOPPER SESSION WITH THE DEFAULT GUARD PUT BACK, which CLAUDE.md records as the difference
     * between a test shopper and a production one: `actingAs($c, 'customers')` also calls
     * `shouldUse('customers')`, so `auth()->user()` starts answering for the customer and
     * `StoreScope` resolves a tenant no real storefront request has.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function onlyOrder($store): object
    {
        $rows = DB::table('orders')->where('store_id', $store->id)->get();

        $this->assertCount(
            1,
            $rows,
            'PREMISE FAILED: the checkout wrote ' . $rows->count() . ' orders, not one, so every '
            . 'assertion about "the order" is reading the wrong row.'
        );

        return $rows->first();
    }

    private function balanceOf(Customer $customer): float
    {
        return (float) DB::table('customers')->where('id', $customer->id)->value('commission_amount');
    }

    /** @return list<string> */
    private function phpFilesUnder(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
