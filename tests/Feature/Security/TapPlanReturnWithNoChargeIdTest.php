<?php

namespace Tests\Feature\Security;

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * A TAP PLAN RETURN THAT CARRIES NO CHARGE ID MUST NOT ACTIVATE A PAID PLAN (`GAP-440`).
 * =================================================================================================
 *
 * THIS IS A FREE ACTIVATION, NOT A REPLAY, AND IT IS THE REASON THIS FILE EXISTS SEPARATELY FROM
 * `PlanReturnReplayFamilyTest`.
 *
 * `TapPaymnetController::planGetTapStatus()` puts its ENTIRE verification inside one condition:
 *
 *     if (isset($request->tap_id) && $payment_setting['tap_secret_key']) {
 *         … getCharge() … if ($tapPayStatus->status != "CAPTURED") { refuse }
 *     }
 *
 * `Illuminate\Http\Request` defines `__isset()`, so an ABSENT `tap_id` makes the first operand
 * false and `&&` short-circuits — the settings read never happens, so there is no undefined-key
 * error either, and no cURL is attempted. Execution falls straight through to `new PlanOrder` with
 * `payment_status = 'success'` at the plan's own price, and then to `User::assignPlan()`.
 *
 * **So any merchant holding a web session and a verified e-mail can send
 * `GET /plan-get-tap-status?plan=<any paid plan id>` and be given that plan.** No Tap account, no
 * configured `tap_secret_key`, no network egress, and repeatable without limit. The route is
 * `plan.get.tap.status` in the `['auth','xss','setlocate','verified']` group, so it is not
 * anonymous — and a merchant paying nothing for a paid plan is the whole defect.
 *
 * WHY THIS WAS ON THE REGISTER WITH AN EXCUSE THAT IS FALSE FOR THIS HALF. `GAP-326` records the
 * `isset()` observation and then says it was *"read from the code rather than driven, because the
 * cURL cannot be reached from here."* That is true of the arm that HAS a `tap_id` — the `getCharge()`
 * call is a live cURL and cannot be faked — and **false of the arm that does not**, where the
 * short-circuit means no outbound call exists to be unreachable. This file is that half, driven.
 *
 * AND IT DOES NOT WAIT ON OWNER QUESTION `B1`, which is what kept the rest of `GAP-440` unfixed.
 * `B1` asks whether `assignPlan()` should accumulate remaining entitlement rather than reset it, so
 * it governs refusals that take something away from a merchant who really paid. **Refusing a return
 * that carries no charge id takes nothing from anyone**: a Tap return with no `tap_id` did not come
 * from Tap.
 *
 * THE SHAPE IS NOT INVENTED HERE — IT IS ALREADY ADOPTED ON THE SIBLING STOREFRONT ARM.
 * `PaymentController`'s Benefit block is the same rail's storefront twin and its docblock says, of
 * this very handler: *"`Tap`'s reads `if (isset($request->tap_id))`: no id, no lookup, order
 * written. Copying that would leave a verification any shopper defeats by deleting one query
 * parameter from their own return URL -- which is not a weaker control, it is none."* It then says
 * `Tap`'s arm *"is deliberately NOT changed here"*, because that task was a storefront one.
 * **Nobody applied it to the plan arm.** This does.
 *
 * WHAT THIS FILE CANNOT DRIVE, SAID PLAINLY SO THE PASS IS NOT OVER-READ. The arm that carries a
 * `tap_id` is not exercised: `new Payment(...)` is constructed inside the handler and `getCharge()`
 * is a live cURL, so from this container it throws into the handler's own `catch` and refuses. A
 * case driving it would be measuring the network, which is the trap `PlanActivationReplayGuardTest`
 * records against twelve of its own cases. The positive Tap path therefore remains unverified, and
 * that is `GAP-440`'s business, not this file's.
 */
class TapPlanReturnWithNoChargeIdTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    /**
     * Everything `getSuperAdminAllSetting()` needs for the COMPLETION path to be reachable — and
     * deliberately NO `tap_secret_key`, because the defect's whole point is that an unconfigured
     * provider still activates. If seeding the key changed the answer, the short-circuit reading
     * would be wrong and this file would be measuring something else.
     */
    private function seedPlatformCurrencyButNoTapKey(): void
    {
        $this->seedSuperAdminCurrency('USD');
    }

    private function paidPlan(): Plan
    {
        $plan = $this->makePlan('499');
        $plan->duration = 'Month';
        $plan->save();

        return $plan;
    }

    /**
     * THE DEFECT, DRIVEN OVER THE REAL ROUTE: no charge id, no payment, a paid plan granted.
     *
     * Failing-first against the shipped handler; it is the assertion the fix makes true.
     */
    #[Test]
    public function test_a_tap_plan_return_with_no_charge_id_activates_nothing(): void
    {
        $this->seedPlatformCurrencyButNoTapKey();

        /*
         * THE SENTINEL PLAN EXISTS SO THE ENTITLEMENT ASSERTION BELOW CAN FAIL AT ALL.
         *
         * Corrected 2026-12-01 after an independent review of this file. It used to read
         * `makeMerchant(['plan_id' => 1])` and then create the paid plan -- and nothing seeds
         * `plans` (no migration inserts a row, `TestCase` sets no `$seed`, so `RefreshDatabase`
         * never runs `PlansTableSeeder`), so `Plan::create()` took id **1**. The request then
         * named `plan=1` and the assertion compared `users.plan_id` against `1`: the sentinel WAS
         * the value under test, so it held whether the entitlement was granted or refused --
         * including on the MySQL engine where this commit's own harness says it IS granted.
         *
         * Seeding a distinct free plan first pushes the paid plan to a different id, so the two
         * values are now genuinely different and the assertion has a direction.
         */
        $freePlan = $this->makePlan('0');
        $merchant = $this->makeMerchant(['plan_id' => $freePlan->id, 'plan_expire_date' => null]);
        $plan = $this->paidPlan();

        $this->assertNotSame(
            (int) $freePlan->id,
            (int) $plan->id,
            'premise: the plan the merchant starts on and the plan being bought must be different '
            . 'rows, or the entitlement assertion below cannot fail.'
        );

        $this->assertGreaterThan(
            0,
            (float) $plan->price,
            'premise: the plan must cost something, or "activated without paying" is not a claim.'
        );

        $response = $this->actingAs($merchant)->get(
            route('plan.get.tap.status', ['plan' => $plan->id])
        );

        $this->assertSame(
            0,
            (int) DB::table('plan_orders')->count(),
            'A TAP PLAN RETURN CARRYING NO CHARGE ID WROTE A PLAN ORDER. That is a free activation: '
            . 'the entire verification sits inside `isset($request->tap_id)`, so omitting the '
            . 'parameter short-circuits past it with no provider call at all. The refusal belongs '
            . 'above the write, in the shape PaymentController\'s Benefit arm already uses. HTTP '
            . 'answer was ' . $response->status() . '.'
        );

        /*
         * THE ENTITLEMENT HALF IS NOT ASSERTED HERE, AND THE REASON IS A REAL MEASUREMENT RATHER
         * THAN CAUTION — IT IS ALSO WHY THIS DEFECT IS WORSE IN PRODUCTION THAN THIS SUITE CAN
         * SHOW.
         *
         * Measured on the pre-fix handler: the `plan_orders` row IS written, and then
         * `PlanCoupon::whereRaw('BINARY `code` = ?')` THROWS, because `BINARY` is MySQL syntax and
         * SQLite answers `near "`code`": syntax error`. The throw lands in the method's own
         * `catch`, so `assignPlan()` is never reached and `users.plan_id` is unchanged — on SQLite
         * only. On MySQL that raw predicate is valid, the coupon lookup succeeds, and the
         * entitlement IS granted.
         *
         * So asserting `plan_id === 1` here would pass for the SQLite reason and read as though the
         * handler were half-safe. The row is the half this engine can prove; the entitlement half
         * is established on a real MariaDB by
         * `tests/Support/Security/bin/verify-tap-plan-free-activation-on-mysql.php`, which is the
         * convention for evidence that cannot live in the suite. CLAUDE.md's rule — SQLite's type
         * affinity and dialect hide real MySQL defects — cuts in the direction of UNDERSTATING this
         * one.
         */
        $this->assertSame(
            (int) $freePlan->id,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'the merchant was moved off the free plan onto the paid one they never paid for. NOTE: '
            . 'on SQLite this assertion is weak for a SECOND, independent reason — the pre-fix '
            . 'handler threw on a MySQL-only coupon predicate before reaching assignPlan(). If it '
            . 'fails, the entitlement was granted on an engine where that throw did not happen, '
            . 'which is strictly worse than the row count above. It can now at least FAIL, which '
            . 'it could not before 2026-12-01.'
        );
    }

    /**
     * AND THE REFUSAL IS THE HANDLER'S OWN, NOT A SIDE EFFECT OF SOMETHING ELSE BEING WRONG.
     *
     * "Nothing was written" is also what a 403, a missing route, an exception in an unrelated line
     * and a missing fixture produce. CLAUDE.md records that as the commonest way a security
     * assertion passes for the wrong reason, so the destination is asserted rather than the status:
     * a refusal here lands on `plan.index` with a flashed error.
     */
    #[Test]
    public function test_the_refusal_is_the_handlers_own_and_names_a_reason(): void
    {
        $this->seedPlatformCurrencyButNoTapKey();

        /*
         * THE SENTINEL PLAN EXISTS SO THE ENTITLEMENT ASSERTION BELOW CAN FAIL AT ALL.
         *
         * Corrected 2026-12-01 after an independent review of this file. It used to read
         * `makeMerchant(['plan_id' => 1])` and then create the paid plan -- and nothing seeds
         * `plans` (no migration inserts a row, `TestCase` sets no `$seed`, so `RefreshDatabase`
         * never runs `PlansTableSeeder`), so `Plan::create()` took id **1**. The request then
         * named `plan=1` and the assertion compared `users.plan_id` against `1`: the sentinel WAS
         * the value under test, so it held whether the entitlement was granted or refused --
         * including on the MySQL engine where this commit's own harness says it IS granted.
         *
         * Seeding a distinct free plan first pushes the paid plan to a different id, so the two
         * values are now genuinely different and the assertion has a direction.
         */
        $freePlan = $this->makePlan('0');
        $merchant = $this->makeMerchant(['plan_id' => $freePlan->id, 'plan_expire_date' => null]);
        $plan = $this->paidPlan();

        $this->assertNotSame(
            (int) $freePlan->id,
            (int) $plan->id,
            'premise: the plan the merchant starts on and the plan being bought must be different '
            . 'rows, or the entitlement assertion below cannot fail.'
        );

        $response = $this->actingAs($merchant)->get(
            route('plan.get.tap.status', ['plan' => $plan->id])
        );

        $response->assertRedirect(route('plan.index'));

        /*
         * KEYED ON THE HANDLER'S OWN REFUSAL CONSTANT, AND THE FIRST DRAFT OF THIS CASE WAS
         * DEFECTIVE FOR EXACTLY THE REASON THE PROJECT RECORDS.
         *
         * It asserted `assertNotNull(session('error'))` and **passed against the unfixed handler**,
         * because the pre-fix path wrote the order and then threw on a MySQL-only coupon predicate,
         * flashing a PDO message as `error`. "An error was flashed" is therefore not evidence of a
         * refusal — a success on this door is a 302 to the same place, and so is an unrelated
         * exception. Keying on `TapPaymnetController::UNVERIFIABLE_TAP_RETURN` cannot pass against
         * either, so this case now distinguishes the fix from both.
         */
        $this->assertSame(
            __(\App\Http\Controllers\TapPaymnetController::UNVERIFIABLE_TAP_RETURN),
            session('error'),
            'the refusal is not the handler\'s own. If this reads as a database error, the write is '
            . 'still happening and something downstream threw; if it reads as a success, the return '
            . 'was accepted. Either way the verification did not refuse.'
        );
    }

    /**
     * THE PREMISE THAT MAKES BOTH CASES ABOVE MEAN ANYTHING: THE HANDLER IS REACHED AT ALL.
     *
     * If the route 404'd, or the middleware refused the merchant, every assertion above would pass
     * against a handler that was never entered — which is exactly the defect class CLAUDE.md names
     * ("a handler-level check behind an abort()ing middleware is invisible to an HTTP test", and
     * "hitting a route path that does not exist, so the 404 satisfies the assertion").
     *
     * REWRITTEN 2026-12-01 AFTER AN INDEPENDENT REVIEW, AND THE OLD VERSION WAS WRONG IN BOTH
     * HALVES — its prose AND its assertions.
     *
     * It said: *"Driven as a POSITIVE: the same merchant on the same route, asking for a FREE plan,
     * is served."* That became FALSE the moment the fix landed. The refusal returns above
     * `Plan::find()`, so price is never consulted and a free plan is refused too. And it asserted
     * only `!== 404` and `!== 403`, which an `auth` or `verified` middleware 302 also satisfies —
     * so the case passed while the handler was never entered, which is the precise defect class
     * its own docblock quotes CLAUDE.md about.
     *
     * It now asserts the only thing that really establishes entry: the handler's OWN refusal
     * constant in the session. That string is emitted nowhere else in `app/` (asserted below), so
     * reading it back means this handler ran. A 404, a middleware bounce, an unrelated throw and a
     * success all fail it.
     */
    #[Test]
    public function test_premise_the_route_is_reachable_by_this_merchant(): void
    {
        $this->seedPlatformCurrencyButNoTapKey();

        $free = $this->makePlan('0');
        $free->duration = 'Month';
        $free->save();

        $merchant = $this->makeMerchant(['plan_id' => $free->id, 'plan_expire_date' => null]);

        $response = $this->actingAs($merchant)->get(
            route('plan.get.tap.status', ['plan' => $free->id])
        );

        $this->assertNotSame(
            404,
            $response->status(),
            'premise: route plan.get.tap.status did not resolve, so the cases above prove nothing.'
        );

        $this->assertNotSame(
            403,
            $response->status(),
            'premise: the middleware refused this merchant before the handler ran, so the cases '
            . 'above measure the gate and not the handler. Check the updater gate '
            . '(SecurityTestCase::satisfyUpdaterGate) and the `verified` middleware.'
        );

        /*
         * THE ACTUAL PREMISE. Only `TapPaymnetController::planGetTapStatus()` can put this string
         * in the session, so reading it back proves the handler was entered -- which neither of
         * the two assertions above can do on their own.
         */
        $this->assertSame(
            __(\App\Http\Controllers\TapPaymnetController::UNVERIFIABLE_TAP_RETURN),
            session('error'),
            'premise: the handler was never entered. The two assertions above are satisfied by any '
            . 'middleware 302, so without this one the cases above could all be measuring a bounce '
            . 'rather than the control they name.'
        );
    }

    /**
     * AND THE PREMISE ABOVE IS ONLY A PREMISE IF THAT STRING IS THIS HANDLER'S ALONE.
     *
     * If any other handler could flash it, reading it back would stop proving which code ran.
     * Measured over `app/` rather than asserted.
     */
    #[Test]
    public function test_the_refusal_constant_is_emitted_by_nothing_else_in_the_application(): void
    {
        $emitters = [];

        $directory = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));

        foreach ($directory as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());

            if (str_contains($contents, \App\Http\Controllers\TapPaymnetController::UNVERIFIABLE_TAP_RETURN)) {
                $emitters[] = str_replace(base_path() . '/', '', $file->getPathname());
            }
        }

        $this->assertSame(
            ['app/Http/Controllers/TapPaymnetController.php'],
            $emitters,
            'the refusal string is written in more than one place in app/, so keying a premise or a '
            . 'refusal assertion on it no longer identifies which handler ran. Found in: '
            . implode(', ', $emitters)
        );
    }

    /**
     * AND THE DOOR IS NOT ANONYMOUS, which bounds the severity claim rather than inflating it.
     *
     * `GAP-440` must say "any merchant with a session", not "any visitor". Asserted against the
     * real route table rather than trusted, because a later route declaration can replace an
     * earlier one and silently drop its middleware (CLAUDE.md), and because the honest size of a
     * finding is part of the finding.
     */
    #[Test]
    public function test_the_door_requires_a_session_so_the_severity_claim_is_bounded(): void
    {
        $this->seedPlatformCurrencyButNoTapKey();
        $plan = $this->paidPlan();

        $response = $this->get(route('plan.get.tap.status', ['plan' => $plan->id]));

        /*
         * STRENGTHENED 2026-12-01: THE OLD ASSERTION COULD NOT FAIL, and its docblock claimed a
         * measurement it never took.
         *
         * It accepted any 301/302. Post-fix BOTH worlds answer exactly that: with `auth` present a
         * visitor is redirected to login; with `auth` REMOVED the handler runs, `$verified` is
         * false, and the refusal is also a 302. So the case could not distinguish the control from
         * its absence -- and its docblock said *"asserted against the real route table rather than
         * trusted"* while nothing in the method read the route table. Nothing else pinned `auth`
         * here either: `UnauthenticatedRouteBoundaryTest` filters on a controller list that does
         * not name `TapPaymnetController`, and `StateChangingGetInventoryTest` allowlists the path
         * with no middleware assertion. Both halves are now asserted: WHERE it was sent, and WHAT
         * the route table really carries.
         */
        $response->assertRedirect(route('login'));

        $middleware = \Illuminate\Support\Facades\Route::getRoutes()
            ->getByName('plan.get.tap.status')
            ->gatherMiddleware();

        $this->assertContains(
            'auth',
            $middleware,
            'plan.get.tap.status does not carry `auth` in the REAL route table, so this door is '
            . 'anonymous and GAP-440 understates the finding. A later declaration for the same '
            . 'method+URI replaces an earlier one and silently drops its middleware, which is why '
            . 'this is measured rather than read off routes/web.php. Gathered: '
            . implode(', ', array_map('strval', $middleware))
        );

        $this->assertSame(
            0,
            (int) DB::table('plan_orders')->count(),
            'an unauthenticated request wrote a plan order.'
        );
    }
}
