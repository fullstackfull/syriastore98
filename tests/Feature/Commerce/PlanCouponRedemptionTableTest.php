<?php

namespace Tests\Feature\Commerce;

use App\Models\Coupon;
use App\Models\Plan;
use App\Models\PlanCoupon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * A PLAN COUPON IS NOT A STOREFRONT COUPON — three plan-payment handlers resolved an operator's
 * plan-coupon id against the shopper-facing `coupons` table and spent an unrelated store's
 * allowance with it.
 * =================================================================================================
 *
 * FOUND BY AN INDEPENDENT REVIEW (the `tenant-authz-reviewer` on the coupon-cap slice, finding
 * `F-2`). Recorded here rather than in that slice because the remedy is at these three writers and
 * not at the cap: the cap faithfully counts the rows it is given, and `apply_coupon()`'s preview
 * counts the identical rows and refuses first, so the guard's own branch is never reached.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE SHAPE, IDENTICAL IN ALL THREE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `SspayController::SspayPlanGetPayment()` and `ToyyibpayController::toyyibpayPlanGetPayment()`
 * resolve a **`PlanCoupon`** from the route's coupon CODE and then overwrite
 * `$request['coupon_id']` with its id. Two hundred lines later, in the success arm, they did
 *
 *     $coupons = Coupon::find($request->coupon_id);   // the STOREFRONT table
 *     $userCoupon = new UserCoupon();                 // the STOREFRONT redemption table
 *
 * `PlanCoupon` and `Coupon` are separate tables that both start at id 1, so the collision is
 * ordinary rather than exotic — and `user_coupons.coupon_id` carries a FOREIGN KEY to `coupons.id`,
 * which means the row that lands is **guaranteed** to point at a real storefront coupon rather than
 * at nothing.
 *
 * **WHAT IT COSTS, AND IT IS A MONEY PATH.** Every coupon cap in this application is a count on
 * `user_coupons`: `Coupon::coupon_uses()` and `::UsesCouponCount()` both count by `coupon_id`
 * alone. So a merchant redeeming an operator-issued PLAN coupon spends some unrelated store's
 * shopper-facing allowance. With `coupon_limit = 1` that store's coupon then reads as fully
 * redeemed for every shopper and `apply_coupon()` refuses it — a discount campaign killed by a
 * SaaS subscription purchase in another tenant. The same row also writes a `users.id` into
 * `user_coupons.user_id`, a column the storefront compares against `customers.id`, and a uniqid
 * STRING into `order_id`, which is an `unsignedBigInteger`.
 *
 * **AND THE REQUEST THEN DIED AFTER THE INSERT HAD COMMITTED.** `App\Models\Coupon` has no
 * `used_coupon()` method — that method is `PlanCoupon`'s — so the next line threw
 * `BadMethodCallException`, which the handler's own `catch (Exception $e)` turned into a flash
 * error on `plan.index`. The merchant paid, `assignPlan()` had already run, they were shown a raw
 * *"Call to undefined method"* message, and the bogus row persisted with nothing reporting it.
 *
 * **`PaymentWallPaymentController` IS WRONG AT BOTH STAGES AND HARDER.** Its initiator resolves the
 * code with `Coupon::whereRaw('BINARY `code` = ?')->where('is_active','1')`, and the `coupons`
 * table has **neither column** — it has `coupon_code` and `status` — so on MySQL that is
 * *"Unknown column 'code'"* and the plan-coupon feature was not merely wrong there but
 * **unusable**: any coupon at all produced a 500. Its recording block additionally assigned
 * `$userCoupon->order`, which is not a column on `user_coupons` (it is `PlanUserCoupon`'s), so
 * that value was silently dropped.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE REMEDY, AND WHY NO NEW TABLE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The plan-coupon system **already has its own redemption table**: `plan_user_coupons`, whose
 * `coupon_id` is foreign-keyed to `plan_coupons` and whose `order` column is the `PlanOrder`
 * reference. `PlanCoupon::used_coupon()` counts exactly that table, and twenty-eight other
 * plan-payment controllers already write to it. So the three outliers join them — no migration,
 * no new concept, and `PlanCouponDetailDataTable` (the operator's redemption report) starts
 * showing these three gateways' redemptions, which it never could before.
 *
 * ONE SHARED RECORDER, not three copies: `GuardsPlanActivation::recordPlanCouponRedemption()`,
 * beside the `planCouponForRecording()` resolution the trait already owned.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * NO EGRESS, AND THE INSTRUMENT IS SPLIT FOR ONE OF THE THREE — SAID PLAINLY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md §3: this container has real outbound egress and a lane has already sent a fabricated
 * credential to a live payment provider. **Sspay and Toyyibpay are driven end to end with no
 * outbound call at all** — their plan returns read `status_id` from the query string and talk to
 * nobody, which is itself why `config/payments.php` fails them closed; the test enables the
 * provider locally, exactly as `PlanPaymentPostureTest` pins the shipped default.
 *
 * **PaymentWall's RECORDING block cannot be driven and this file does not pretend to drive it.**
 * It sits behind `\Paymentwall_Charge`, a class that does not exist in this environment (no
 * paymentwall package is required), so the arm is unreachable without inventing a provider SDK.
 * Its INITIATOR is driven for real, because the resolution defect is there too and the discount it
 * applies is observable. The recording block is held by a source assertion plus the shared
 * recorder's own behavioural cases, and the docblock on that case says so rather than implying a
 * drive.
 */
class PlanCouponRedemptionTableTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private const CODE = 'PLANSAVE50';

    private $merchant;
    private Plan $plan;
    private PlanCoupon $planCoupon;
    private Coupon $collidingStorefrontCoupon;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $store] = $this->makeTenant();

        /* The NOT NULL set is wider than `$fillable`; the shape is `PlanOrderRailTest::makePlan()`'s. */
        $this->plan = Plan::create([
            'name' => 'Growth ' . $this->uniqueFixtureRef(),
            'price' => 100,
            'duration' => 'Month',
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 2,
            'storage_limit' => 100,
            'themes' => '',
            'trial' => 0,
            'trial_days' => 0,
        ]);

        $this->planCoupon = PlanCoupon::create([
            'name' => 'Half off a plan',
            'code' => self::CODE,
            'discount' => 50,
            'limit' => '2',
            'description' => 'fixture',
        ]);

        /*
         * THE COLLISION, BUILT DELIBERATELY: a STOREFRONT coupon whose id equals the plan coupon's.
         * Both tables start at 1, so this is the ordinary case rather than a contrived one — and
         * `user_coupons.coupon_id` is foreign-keyed to `coupons.id`, so without a row here the
         * defective insert would have been refused by the database instead of landing.
         */
        DB::table('coupons')->insert([
            'id' => $this->planCoupon->id,
            'coupon_name' => 'Shopper discount',
            'coupon_code' => 'SHOPPER10',
            'coupon_type' => 'percentage',
            'coupon_limit' => 1,
            'discount_amount' => 10,
            'status' => 1,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->collidingStorefrontCoupon = Coupon::withoutGlobalScopes()
            ->findOrFail($this->planCoupon->id);

        /*
         * THE PLATFORM OPERATOR'S CURRENCY. Both handlers read
         * `getSuperAdminAllSetting()['CURRENCY_NAME']` with no `isset()`, so without this the
         * success arm is an `ErrorException: Undefined array key` and a 500 -- which would have
         * read as "the coupon row is absent" rather than "the handler never got there". The
         * helper memoises the operator through `Cache::remember('super_admin_details')`, so the
         * key is forgotten after the fixture, per CLAUDE.md §1.
         */
        $operator = $this->makePlatformAdmin();
        \Illuminate\Support\Facades\DB::table('settings')->insert([
            ['name' => 'CURRENCY_NAME', 'value' => 'USD', 'store_id' => $operator->current_store,
             'created_by' => $operator->id, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'CURRENCY', 'value' => '$', 'store_id' => $operator->current_store,
             'created_by' => $operator->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        \Illuminate\Support\Facades\Cache::forget('super_admin_details');
        \Illuminate\Support\Facades\Cache::forget('admin_details');

        $this->satisfyUpdaterGate();
    }

    private function planRedemptions(): array
    {
        return DB::table('plan_user_coupons')->get()->map(fn ($r) => [
            'user_id' => (int) $r->user_id,
            'coupon_id' => (int) $r->coupon_id,
            'order' => (string) $r->order,
        ])->all();
    }

    private function storefrontRedemptions(): int
    {
        return DB::table('user_coupons')->count();
    }

    /** The reference the handler minted for the plan purchase, read back from the row it wrote. */
    private function planOrderReference(): ?string
    {
        $value = DB::table('plan_orders')->orderByDesc('id')->value('order_id');

        return $value === null ? null : (string) $value;
    }

    private function driveReturn(string $route, string $provider)
    {
        config(['payments.plan_activation.' . $provider => true]);

        $query = '?status_id=1';

        // Toyyibpay now binds the plan to a server-recorded PlanPurchaseIntent keyed on the billcode
        // (GAP-449 pattern), so a return without a matching intent is refused before the success
        // arm. Seed one and echo its reference as the return's `billcode`, exactly as a real return
        // carries it. Sspay has no such binding and is driven unchanged.
        if ($provider === 'toyyibpay') {
            $billcode = 'TPB-' . \Illuminate\Support\Str::random(12);
            \App\Services\PlanPurchaseIntent::create([
                'provider' => 'Toyyibpay',
                'reference' => $billcode,
                'user_id' => $this->merchant->id,
                'plan_id' => $this->plan->id,
                'coupon_id' => $this->planCoupon->id ?? null,
                'coupon_code' => self::CODE,
                'expected_amount' => '50',
                'currency' => 'USD',
            ]);
            $query .= '&billcode=' . $billcode;
        }

        return $this->actingAs($this->merchant)->get(
            route($route, [$this->plan->id, 50, self::CODE]) . $query
        );
    }

    // =============================================================================================
    // §A — the two handlers that CAN be driven end to end.
    // =============================================================================================

    #[DataProvider('drivenProviders')]
    public function test_a_plan_coupon_redemption_lands_in_the_plan_table(string $route, string $provider): void
    {
        $this->driveReturn($route, $provider);

        $reference = $this->planOrderReference();
        $this->assertNotNull($reference,
            'REACHABILITY: the handler minted a PlanOrder, so the success arm really ran. A bare '
            . 'redirect is also what the `auth`/`xss`/`setlocate`/`verified` stack answers with.');

        $this->assertSame(
            [[
                'user_id' => (int) $this->merchant->id,
                'coupon_id' => (int) $this->planCoupon->id,
                'order' => $reference,
            ]],
            $this->planRedemptions(),
            'THE REDEMPTION BELONGS IN `plan_user_coupons`, keyed on the PLAN coupon and on the '
            . 'PlanOrder reference -- which is what `PlanCoupon::used_coupon()` counts and what '
            . 'the operator\'s own redemption report reads.'
        );
    }

    /**
     * THE DEFECT, STATED AS THE HARM: an unrelated store's shopper coupon keeps its allowance.
     *
     * Before the fix this read 1, and with `coupon_limit = 1` the coupon was then fully redeemed
     * for every shopper of that store.
     */
    #[DataProvider('drivenProviders')]
    public function test_an_unrelated_stores_coupon_allowance_is_not_spent(string $route, string $provider): void
    {
        $this->driveReturn($route, $provider);

        $this->assertSame(0, $this->storefrontRedemptions(),
            'A SaaS plan purchase must write no row at all in the storefront redemption table.');
        $this->assertSame(0, $this->collidingStorefrontCoupon->coupon_uses(),
            'Every coupon cap in this application counts `user_coupons` by `coupon_id` alone, so a '
            . 'row written against the colliding id spends this store\'s whole allowance.');
    }

    /**
     * THE SECOND DEFECT: the request used to die AFTER the insert had committed.
     *
     * `Coupon` has no `used_coupon()`, so the line after the insert threw and the handler's own
     * `catch` flashed *"Call to undefined method"* at a merchant who had just paid. Keyed on the
     * MESSAGE, because the error and the success paths land on the same route.
     */
    #[DataProvider('drivenProviders')]
    public function test_the_redemption_does_not_leave_the_request_dying_after_the_insert(string $route, string $provider): void
    {
        $response = $this->driveReturn($route, $provider);

        $response->assertRedirect(route('plan.index'));
        $this->assertStringNotContainsStringIgnoringCase(
            'undefined method',
            (string) session('error') . (string) session('success'),
            'The handler must not reach a method that does not exist on the model it resolved.'
        );
        $this->assertNull(session('error'), 'No flash error at all on a successful redemption.');
    }

    /** The limit is enforced on the PLAN coupon's own redemptions, and deactivates it. */
    public function test_the_plan_coupon_is_deactivated_once_its_limit_is_reached(): void
    {
        $this->driveReturn('plan.sspay.callback', 'sspay');
        $this->assertSame(1, (int) $this->planCoupon->fresh()->is_active,
            'Limit 2, one redemption: still active.');

        $this->driveReturn('plan.toyyibpay.callback', 'toyyibpay');
        $this->assertCount(2, $this->planRedemptions());
        $this->assertSame(0, (int) $this->planCoupon->fresh()->is_active,
            'Limit 2, two redemptions: the coupon closes. Counted on `plan_user_coupons`, which is '
            . 'what `PlanCoupon::used_coupon()` reads -- before the fix the count came from a table '
            . 'the plan coupon never had a row in, so the limit could never be reached and the '
            . 'coupon stayed open for ever.');
    }

    /** A return carrying no coupon records no redemption and still buys the plan. */
    public function test_a_return_with_no_coupon_records_nothing(): void
    {
        config(['payments.plan_activation.sspay' => true]);

        $this->actingAs($this->merchant)
            ->get(route('plan.sspay.callback', [$this->plan->id, 100, 0]) . '?status_id=1');

        $this->assertNotNull($this->planOrderReference());
        $this->assertSame([], $this->planRedemptions());
        $this->assertSame(0, $this->storefrontRedemptions());
    }

    /** A failed or pending return records no redemption, because no money moved. */
    public function test_a_failed_return_records_no_redemption(): void
    {
        config(['payments.plan_activation.sspay' => true]);

        $this->actingAs($this->merchant)->get(
            route('plan.sspay.callback', [$this->plan->id, 50, self::CODE]) . '?status_id=3'
        );

        $this->assertSame([], $this->planRedemptions());
        $this->assertSame(0, $this->storefrontRedemptions());
    }

    public static function drivenProviders(): array
    {
        return [
            'sspay' => ['plan.sspay.callback', 'sspay'],
            'toyyibpay' => ['plan.toyyibpay.callback', 'toyyibpay'],
        ];
    }

    // =============================================================================================
    // §B — PaymentWall. Its INITIATOR is driven; its recording block is held from source.
    // =============================================================================================

    /**
     * The PaymentWall initiator resolves a PLAN coupon code, which it could not do before.
     *
     * Driven for real, and the signature is the FREE-PLAN branch's own message: a 100%% plan coupon
     * takes the price to zero, which that branch answers with *"Plan successfully upgraded."* and a
     * `PlanOrder` of type `Manually`. That arm sits ABOVE `\Paymentwall_Charge`, so this case makes
     * no outbound call and needs no provider SDK — the same technique CLAUDE.md §3 prescribes for
     * driving a gateway handler.
     *
     * BEFORE THE FIX the lookup was `Coupon::whereRaw('BINARY `code` = ?')->where('is_active','1')`
     * and `coupons` has neither column, so this was *"Unknown column 'code'"* on MySQL and a syntax
     * error on SQLite — the coupon arm of a PaymentWall plan purchase could not be reached at all.
     */
    public function test_the_paymentwall_initiator_resolves_a_plan_coupon(): void
    {
        config(['payments.plan_activation.paymentwall' => true]);

        $this->planCoupon->update(['discount' => 100]);

        $response = $this->actingAs($this->merchant)->post(
            route('plan.pay.with.paymentwall', [
                \Illuminate\Support\Facades\Crypt::encrypt($this->plan->id),
            ]),
            ['coupon' => self::CODE, 'paymentwall_payment_frequency' => 'month']
        );

        $response->assertOk();
        $this->assertStringContainsString('Plan successfully upgraded.', $response->getContent(),
            'REACHABILITY: only the free-plan branch emits this, and reaching it proves the PLAN '
            . 'coupon resolved and its 100%% discount was applied to the plan price.');
    }

    /** And an unknown code is still refused there, so the resolution did not simply go away. */
    public function test_the_paymentwall_initiator_still_refuses_an_unknown_code(): void
    {
        config(['payments.plan_activation.paymentwall' => true]);

        $this->actingAs($this->merchant)->post(
            route('plan.pay.with.paymentwall', [
                \Illuminate\Support\Facades\Crypt::encrypt($this->plan->id),
            ]),
            ['coupon' => 'NO-SUCH-CODE']
        )->assertRedirect();

        $this->assertSame('This coupon code is invalid or has expired.', session('error'));
    }

    /**
     * PaymentWall's RECORDING block, held from source because it cannot be driven.
     *
     * It is inside `if ($charge->isSuccessful() ...)`, behind `\Paymentwall_Charge`, which does not
     * exist in this environment. So this case states what the source must say and the shared
     * recorder's cases above state what it does. Said plainly rather than dressed up as a drive.
     */
    public function test_no_plan_payment_controller_writes_a_storefront_redemption(): void
    {
        foreach ([
            'app/Http/Controllers/SspayController.php',
            'app/Http/Controllers/ToyyibpayController.php',
            'app/Http/Controllers/PaymentWallPaymentController.php',
        ] as $file) {
            $source = $this->sourceWithoutComments($file);

            $this->assertStringNotContainsString('new UserCoupon', $source,
                $file . ' records a PLAN coupon redemption. `user_coupons` is the storefront table '
                . 'and its caps are counted by `coupon_id` alone, so a row there spends an '
                . 'unrelated store\'s allowance.');
            /*
             * THE SAFE SET, ENUMERATED -- not a list of dangerous spellings, which CLAUDE.md §3
             * records as always short by the one nobody thought of. A first draft asserted the
             * absence of the literal `Coupon::find(` and FAILED ON THE FIX, because
             * `PlanCoupon::find(` contains it: the dangerous spelling was a substring of the safe
             * one. Every coupon class named statically in these three files must be a PLAN one.
             */
            preg_match_all('/(\w*Coupon)::/', $source, $matches);
            $this->assertSame(
                [],
                array_values(array_diff(array_unique($matches[1]), ['PlanCoupon', 'PlanUserCoupon'])),
                $file . ' must resolve a plan coupon, not a storefront `Coupon`: `plan_coupons` and '
                . '`coupons` both start at id 1, and `user_coupons.coupon_id` is foreign-keyed to '
                . '`coupons.id`, so a collision lands on a REAL storefront coupon.'
            );
            $this->assertStringContainsString('recordPlanCouponRedemption', $source,
                $file . ' must use the shared recorder rather than a fourth copy of the block.');
        }
    }

    // =============================================================================================
    // §C — the shared recorder itself.
    // =============================================================================================

    public function test_the_recorder_writes_one_row_and_counts_the_plan_table(): void
    {
        $probe = new PlanCouponRecorderProbe();

        $this->assertTrue($probe->record($this->planCoupon, $this->merchant, 'REF-1'));
        $this->assertSame(
            [['user_id' => (int) $this->merchant->id, 'coupon_id' => (int) $this->planCoupon->id, 'order' => 'REF-1']],
            $this->planRedemptions()
        );
        $this->assertSame(1, $this->planCoupon->fresh()->used_coupon());
    }

    public function test_the_recorder_refuses_a_missing_coupon_or_reference(): void
    {
        $probe = new PlanCouponRecorderProbe();

        $this->assertFalse($probe->record(null, $this->merchant, 'REF-1'));
        $this->assertFalse($probe->record($this->planCoupon, $this->merchant, ''));
        $this->assertFalse($probe->record($this->planCoupon, null, 'REF-1'));
        $this->assertSame([], $this->planRedemptions());
    }

    /**
     * A redemption past the limit is RECORDED and reported, never silently dropped.
     *
     * The money has already moved by the time this runs — the capture is upstream — so refusing to
     * record would hide a discount the merchant really received. The cap belongs at the initiator,
     * which checks it before the charge; this end tells the truth and says so in the log.
     */
    public function test_a_redemption_past_the_limit_is_recorded_and_warned_about(): void
    {
        $this->planCoupon->update(['limit' => '1']);
        $probe = new PlanCouponRecorderProbe();

        $probe->record($this->planCoupon, $this->merchant, 'REF-1');
        $this->assertSame(0, (int) $this->planCoupon->fresh()->is_active);

        \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()
            ->withArgs(fn ($message) => str_contains($message, 'beyond its limit'));

        $this->assertTrue($probe->record($this->planCoupon->fresh(), $this->merchant, 'REF-2'));
        $this->assertCount(2, $this->planRedemptions());
    }
}

/** Exposes the trait's protected recorder. The trait is the unit under test here, not a controller. */
class PlanCouponRecorderProbe
{
    use \App\Http\Controllers\Concerns\GuardsPlanActivation;

    public function record($coupon, $user, string $reference): bool
    {
        return $this->recordPlanCouponRedemption($coupon, $user, $reference);
    }
}
