<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\TapPaymnetController;
use App\Models\PlanOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ONE PROVIDER REFERENCE, ONE PLAN ACTIVATION — for the three providers whose reference is in
 * hand BEFORE the outbound verification call.
 * =============================================================================================
 *
 * THE DEFECT, measured 2026-10-31 on three verified-but-unbound plan returns.
 *
 * `GuardsPlanActivation` already states the rule and already has the mechanism — Paystack
 * (D-12/F87) refuses a replayed reference under every shipped spelling of `payment_type`. The
 * trait's own docblock records why it is not called more widely: *"WHERE NO PROVIDER TRANSACTION
 * IDENTIFIER IS AVAILABLE, this is not called and no claim of idempotency is made. Only two of
 * the fifteen forgeable handlers read one that is identifiable without guessing a field name off
 * the wire."*
 *
 * That limit is real for a field buried in a provider's response body. It does **not** apply to
 * these three, where the reference is the very value the handler uses to CALL the provider, read
 * straight off the request or the session before any network traffic:
 *
 *   `BenefitPaymentController::call_back`        `$request->tap_id`  (used at :165)
 *   `CashfreeController::cashfreePaymentSuccess` `$request->order_id` (used at :206)
 *   `MolliePaymentController::getPaymentStatus`  `session('mollie_payment_id')` (used at :179)
 *
 * Each verified the payment and then activated whatever plan the caller named, any number of
 * times. Benefit and Cashfree recorded `txn_id = ''`, so a replay was not even *visible* in
 * `plan_orders` afterwards. Mollie recorded `$payment->id` honestly and nothing looked at it —
 * and its single-use clean-up, `session()->forget('mollie_payment_id')` at `:256`, is
 * **unreachable**: every branch above it returns (`:242`, `:247`, `:253`), so one paid Mollie
 * payment stayed spendable for as long as the session lived.
 *
 * WHAT THIS CLOSES AND WHAT IT DOES NOT. It closes *replay* — presenting one real payment again,
 * for the same plan or a dearer one. It does **not** close a single substitution: paying for the
 * cheapest plan once and naming an expensive one on the first return still succeeds, because the
 * only field that could tell those apart is the captured amount, and the trait deliberately
 * declines a blind amount comparison: *"a verified provider may legitimately post an amount back
 * in minor units, and a blind comparison would refuse real payments on a live integration."*
 * That half is recorded as F228 for an owner decision, not re-decided here.
 *
 * WHY THE GUARD RUNS BEFORE THE OUTBOUND CALL, and why that is what makes this testable at all.
 * No payment provider is reachable from this container — Benefit and Cashfree use a raw
 * `GuzzleHttp\Client` and Mollie its own SDK, none of which `Http::fake()` intercepts. A guard
 * placed after the verification could not be driven here, and a test that drove it would be
 * measuring the network failure. Placed first, the refusal is reached with no traffic at all, so
 * every case below is a real measurement of the real route. **It is also the better placement on
 * its own merits:** a known-spent reference should not cost an outbound call.
 *
 * THE LOOKUP IS NOT SCOPED TO THE CALLER, and `test_a_reference_spent_by_another_account_is_still
 * _refused` is why: scoping it would let a second account present the same reference, find
 * nothing, and have its own plan activated on a stranger's payment. One reference, one
 * activation, whoever presents it.
 */
class PlanActivationReplayGuardTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    /**
     * ASK NOBODY WHETHER THE CHARGE WAS CAPTURED — THE ONE RAIL HERE THAT REACHED A LIVE PROVIDER.
     *
     * `App\Package\Payment::getCharge()` is a raw `curl_init()` on `api.tap.company`, constructed
     * with `new` inside `TapPaymnetController`. `TapPaymnetController::tapChargeStatus()` exists
     * precisely so a test can replace it — its own docblock says so, and sets the rule this
     * follows: *"no property, no setter and NO production container binding, so the only way to
     * replace it is to subclass — which is what a test double does and what nothing in production
     * does."* Binding the SUBCLASS in the container is how a route-dispatched controller is given a
     * double; Laravel resolves the controller through `Container::make()`.
     *
     * **ONLY THE FIRST-ARRIVAL CASE REACHES IT**, which is a measurement: every other case seeds a
     * prior `plan_orders` row, so the guard answers above the lookup, and a zero-egress probe over
     * this class recorded exactly one attempt. It is bound only here so that a future case which
     * reaches the provider fails loudly in `Tests\Support\Security\StrayOutboundCall` instead of
     * being absorbed by a blanket double in `setUp()`.
     *
     * `false` IS A REAL ANSWER FROM THAT METHOD — `getCharge()` returns it for a null id — and
     * `TapChargeCapture::isCaptured()` is default-deny, so the handler lands in its own named
     * refusal (`UNVERIFIABLE_TAP_RETURN`) rather than in the `catch` that a thrown provider error
     * would reach. That is the handler's own error handling, which is what this case measures, and
     * it is a cleaner landing than the unhandled 401 the live call really produced.
     */
    private function doubleTapsChargeLookup(): void
    {
        $this->app->bind(TapPaymnetController::class, fn () => new class extends TapPaymnetController
        {
            protected function tapChargeStatus(string $chargeId, string $secretKey)
            {
                return false;
            }
        });
    }

    /**
     * The three, as `[route name, canonical payment_type, how the reference arrives]`.
     *
     * **WHAT THIS SET IS AND IS NOT A MEASUREMENT OF — stated 2026-12-02 after an independent
     * review read "DONE for the four live rails" off `GAP-1180` and could not find the fourth.**
     * Every `GAP-1180` and `GAP-1193` case here runs over Cashfree, Mollie and Tap. **Paytm is
     * NOT in this provider set**, and its only case in this file
     * (`test_paytm_refuses_a_transaction_id_that_already_activated_a_plan`) drives the
     * DIFFERENT-plan refusal, never the same-plan repair arm. Benefit is out by owner decision
     * `D-33`, explained below.
     *
     * So the four-rail claim is true of the **shared trait**, which all four include, and it was
     * not a measurement on Paytm. Two cases were added to close that: the one above for the
     * same-plan arm on Paytm specifically
     * (`test_paytm_a_replayed_reference_grants_no_time_while_the_paid_time_is_live`), written
     * separately rather than by adding Paytm to this provider set because its return is a signed
     * POST with its own body and checksum rather than a GET carrying a query parameter — it does
     * not fit the `[route, type, how]` shape at all.
     *
     * **AND ON PAYTM THE GUARD IS LARGELY UNREACHABLE FOR A MODERN PURCHASE, which is a good
     * thing and worth knowing before anyone keys a claim on it.**
     * `PaytmPaymentController::getPaymentStatus()` short-circuits ABOVE the guard whenever a
     * `PlanPurchaseIntent` for the reference is `CONSUMED`, owned by this user and carries a
     * `plan_order_id`, answering "you already have it" from the server's own record with no
     * entitlement write. A purchase made through the normal flow writes such an intent, so the
     * guard's same-plan arm is reached on Paytm only for a reference with no consumed intent
     * behind it — a legacy or hand-made `plan_orders` row. The Paytm case below therefore writes
     * no intent on purpose, which is also what makes it a measurement of the guard rather than of
     * the short-circuit.
     */
    public static function providers(): array
    {
        return [
            /*
             * BENEFIT IS NO LONGER IN THIS LIST, by owner decision D-33 (2026-10-31).
             *
             * It is DEFERRED out of Phase 02, and `RefusesDeferredGateway` now refuses a PAID
             * activation on it before the replay guard is reached -- so for a paid plan the guard
             * is unreachable by design, and four cases here failed when the deferral landed. That
             * is the deferral working, not a regression: the refusal is earlier and stronger than
             * the one these cases assert.
             *
             * Removing it rather than switching it to a free plan is deliberate. A zero-price
             * Benefit plan does reach the guard, but it is not the case these cases are about --
             * they exist to prove a REPLAYED PAID REFERENCE cannot activate twice, and on a free
             * plan there is no payment to replay. Keeping it with a free plan would be a case that
             * passes while measuring something else.
             *
             * `DeferredGatewayFailClosedTest` is where Benefit's behaviour is asserted now. When
             * D-33's future integration task restores it, this entry comes back.
             */
            'Cashfree' => ['cashfreePayment.success', 'Cashfree', 'query:order_id'],
            'Mollie'   => ['plan.mollie', 'Mollie', 'session:mollie_payment_id'],

            /*
             * TAP ADDED 2026-12-01, and it is the FOURTH rail rather than a new case shape.
             *
             * `GAP-440` closed Tap's FREE-ACTIVATION arm (the verification sat inside
             * `isset($request->tap_id)`, so deleting one query parameter skipped it). The replay
             * half was left open and recorded as *"waits on owner question `B1`"* -- and TWO
             * independent reviews of that fix refuted that reason by reading this very trait:
             * `refusePlanActivationReplay()`'s refusal arms never call `assignPlan()` at all, and
             * its same-buyer arm calls it only `if (! $alreadyHoldsIt)`, so no arm can reset or
             * extend an expiry. `B1` is a property of `assignPlan()` on a NEW genuine purchase and
             * is not implicated. The real blocker was narrower and was in the handler, not with
             * the owner: `$order->txn_id = time()` was overwritten by `$order->txn_id = ''` three
             * lines later, so no reference was recorded for any guard to key on -- the identical
             * defect `BenefitPaymentController`'s own comment records having had.
             */
            'Tap'      => ['plan.get.tap.status', 'Tap', 'query:tap_id'],
        ];
    }

    private function seedProviderSettings(): void
    {
        $this->seedSuperAdminCurrency('USD', [
            'benefit_secret_key' => 'sk_test_not_a_real_key',
            'mollie_api_key'     => 'test_not_a_real_key',
            'cashfree_mode'      => 'sandbox',
            // Tap's replay guard runs ABOVE the outbound call, so a replay is refused with or
            // without this key. It is seeded so the FIRST-arrival case gets past the key check and
            // actually reaches the verification it is supposed to fail at.
            'tap_secret_key'     => 'sk_test_not_a_real_key',
        ]);
    }

    /** Drive the provider's return with the given reference. */
    private function callReturn(string $route, string $how, string $reference, int $planId, $user)
    {
        [$kind, $field] = explode(':', $how, 2);

        $test = $this->actingAs($user);

        if ($kind === 'session') {
            $test = $test->withSession([$field => $reference]);

            return $test->get(route($route, Crypt::encrypt($planId)));
        }

        return $test->get(route($route, [$field => $reference, self::planParameterFor($route) => $planId]));
    }

    /**
     * WHICH QUERY PARAMETER CARRIES THE PLAN, PER RAIL. Not cosmetic: `TapPaymnetController`
     * reads `$request->plan` while the others read `plan_id`, and passing the wrong name gives
     * `Plan::find(null)` -- a NULL plan, which makes the guard's `$samePlan` false and would have
     * turned every Tap case here into a pass that measured nothing.
     */
    private static function planParameterFor(string $route): string
    {
        return $route === 'plan.get.tap.status' ? 'plan' : 'plan_id';
    }

    /**
     * THE DISTINGUISHER, AND THE REASON THIS FILE WAS REWRITTEN ONCE BEFORE IT WORKED.
     *
     * Every "no second plan order" assertion below passed against the UNGUARDED code on the first
     * run — 12 of 12 — because no payment provider is reachable from this container, so the
     * handler's outbound call fails, lands in its own catch, and writes nothing. The tests were
     * measuring the network failure. That is the exact shape CLAUDE.md names: a test that passes
     * for the wrong reason, and the owner's rule *"do not accept tests that pass because the
     * tested route was never reached"*.
     *
     * A refusal the network failure CANNOT produce is the guard's own log line. So every case
     * asserts it, and an absent guard fails on this before it fails on anything else.
     */
    public const REFUSAL_LOG = 'Plan activation refused: this provider reference has already activated a plan.';

    /** The same buyer returning to the same plan is the ORDINARY case, so it is info, not warning. */
    public const REACTIVATION_LOG = 'Plan activation re-run for an already-recorded reference from the same buyer.';

    private function assertTheGuardRefused(string $paymentType): void
    {
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => $message === self::REFUSAL_LOG)
            ->atLeast()->once();
    }

    private function assertTheGuardReactivated(string $paymentType): void
    {
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context = []) => $message === self::REACTIVATION_LOG)
            ->atLeast()->once();
    }

    /**
     * THE REFUSAL OF A REPLAY WHOSE PAID PERIOD HAS ENDED — keyed on the reason, not the status.
     *
     * Both answers out of this arm are a 302 to `plan.index`, so the status cannot tell a grant
     * from a refusal. The line is the only signal the network failure cannot produce, which is the
     * same argument `REFUSAL_LOG` is asserted under above.
     */
    public const PERIOD_ENDED_LOG = 'Plan activation not re-run: the period this payment bought has already ended.';

    /**
     * AND THE MERCHANT IS TOLD THE TRUTH — added 2026-12-02 from an independent review.
     *
     * This helper asserted the log line ALONE, so a change that kept the gate and flashed
     * `Plan activated Successfully.` would have passed it: the merchant would have been told their
     * plan was activated while holding nothing, which is the exact lie the trait's own docblock
     * argues against (*"Telling them 'Plan activated Successfully.' would be a plain lie about an
     * entitlement they do not hold"*). The negative twin
     * (`test_a_merchant_holding_a_renewed_plan_is_not_told_it_expired`) does pin the message, so
     * the pair pinned ONE direction only.
     *
     * Three assertions now, and the third is the one that was missing: the success flash must be
     * ABSENT, not merely different. A handler that set both would satisfy the first two.
     */
    private function assertTheGuardRefusedAnEndedPeriod(string $paymentType): void
    {
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => $message === self::PERIOD_ENDED_LOG)
            ->atLeast()->once();

        $this->assertSame(
            'Your Plan is expired.',
            session('error'),
            $paymentType . ': the refusal did not reach the merchant as the expiry message. It is '
            . 'the operative fact for them, it is the message the login downgrade already gives '
            . 'for the same condition, and it is present in both language files -- a new English '
            . 'literal would render raw to an Arabic merchant.'
        );

        $this->assertNull(
            session('success'),
            $paymentType . ': the merchant was ALSO told the plan was activated. The gate held and '
            . 'the flash lied: they hold no entitlement. This assertion exists because the helper '
            . 'used to key on the log line alone, so a success flash beside a correct refusal '
            . 'would have passed.'
        );
    }

    /**
     * NEITHER LINE WAS EMITTED.
     *
     * `Log::shouldNotHaveReceived('warning', [self::REFUSAL_LOG])` CANNOT FAIL and was the first
     * version of this: the guard calls `Log::warning($message, $context)` with two arguments, so a
     * one-element args expectation never matches and the assertion is free. Found by independent
     * review. Mockery has no negative `withArgs`, so the spy's own calls are inspected instead.
     */
    private function assertTheGuardStayedSilent(string $paymentType): void
    {
        foreach (['warning' => self::REFUSAL_LOG, 'info' => self::REACTIVATION_LOG] as $level => $line) {
            try {
                Log::shouldHaveReceived($level)
                    ->withArgs(fn ($message, $context = []) => $message === $line)
                    ->atLeast()->once();
                $emitted = true;
            } catch (\Throwable $e) {
                $emitted = false;
            }

            $this->assertFalse(
                $emitted,
                $paymentType . ': the guard emitted its ' . $level . ' line for a reference it has '
                . 'never seen.'
            );
        }
    }

    private function recordSpentReference(string $paymentType, string $reference, int $planId, int $userId): PlanOrder
    {
        return PlanOrder::create([
            'order_id'       => 'SPENT-' . uniqid(),
            'name'           => 'Earlier buyer',
            'card_number'    => '',
            'card_exp_month' => '',
            'card_exp_year'  => '',
            'plan_name'      => 'Paid Plan',
            'plan_id'        => $planId,
            'price'          => '499',
            'price_currency' => 'USD',
            'payment_type'   => $paymentType,
            'payment_status' => 'success',
            'txn_id'         => $reference,
            'receipt'        => '',
            'user_id'        => $userId,
        ]);
    }

    /**
     * THE DEFECT, DRIVEN: a reference already recorded against a plan order must not activate a
     * second one.
     *
     * @dataProvider providers
     */
    public function test_a_replayed_provider_reference_writes_no_second_plan_order(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();
        $cheap = $this->makePlan('10');
        $dear = $this->makePlan('499');

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($paymentType, $reference, $cheap->id, $merchant->id);

        $before = (int) DB::table('plan_orders')->count();
        $planBefore = $merchant->fresh()->plan_id;

        // The same reference, now naming the EXPENSIVE plan.
        $this->callReturn($route, $how, $reference, $dear->id, $merchant);

        $this->assertSame(
            $before,
            (int) DB::table('plan_orders')->count(),
            $paymentType . ': a replayed provider reference wrote a second plan order.'
        );

        $this->assertSame(
            $planBefore,
            $merchant->fresh()->plan_id,
            $paymentType . ': a replayed provider reference activated a plan.'
        );

        $this->assertTheGuardRefused($paymentType);
    }

    /**
     * AND IT MUST NOT MATTER WHO PRESENTS IT. The row belongs to another account entirely.
     *
     * @dataProvider providers
     */
    public function test_a_reference_spent_by_another_account_is_still_refused(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $stranger = $this->makeMerchant();
        $attacker = $this->makeMerchant();
        $dear = $this->makePlan('499');

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($paymentType, $reference, $dear->id, $stranger->id);

        $before = (int) DB::table('plan_orders')->count();

        $this->callReturn($route, $how, $reference, $dear->id, $attacker);

        $this->assertSame(
            $before,
            (int) DB::table('plan_orders')->count(),
            $paymentType . ': a reference spent by another account activated this one\'s plan.'
        );

        $this->assertNull(
            $attacker->fresh()->plan_id,
            $paymentType . ': the attacker was given a plan on a stranger\'s payment.'
        );

        $this->assertTheGuardRefused($paymentType);
    }

    /**
     * THE REFUSAL MUST BE RECOGNISED UNDER EVERY SHIPPED SPELLING OF `payment_type`.
     *
     * The handlers record `__('Benefit')`, `__('Cashfree')`, `__('Mollie')`, so the stored value
     * is whatever the buyer's locale translated it to. A lookup on the English spelling alone
     * misses a row written by an Arabic-locale buyer, and the replay goes through.
     *
     * @dataProvider providers
     */
    public function test_the_refusal_holds_when_the_earlier_row_used_a_translated_payment_type(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();
        $cheap = $this->makePlan('10');
        $dear = $this->makePlan('499');

        /*
         * THE SPELLING IS PINNED HERE, NOT READ FROM `ar.json`.
         *
         * This used to be `trans($paymentType, [], 'ar')`, and the premise below correctly
         * refused to let the case pass vacuously if the key went missing. It then did go missing:
         * P2.5-SET-03 removed 32 mistranslated brand names, because `Paystack` was rendering as
         * `كومة الدفع` ("payment pile") and a merchant could not find the gateway. This test went
         * red, which is exactly what it was built to do, and it caught a real regression — the
         * guard derived its lookup set from the same files, so the set silently shrank.
         *
         * The fix on both sides is to stop asking a presentation file what a HISTORICAL row says.
         * A `plan_orders` row holds the spelling that was current when it was written; that is a
         * fact about the past, and `GuardsPlanActivation::HISTORICAL_SPELLINGS` is now where the
         * application records it. The literal below is the same string, so this case still drives
         * a genuinely different spelling through the guard — it simply no longer depends on a file
         * whose job is to change.
         */
        $historical = [
            'Paystack' => 'كومة الدفع',
            'Cashfree' => 'نقدية',
            'Mollie' => '(مولي)',
            'Benefit' => 'الميزة',
            // Read off `GuardsPlanActivation::HISTORICAL_SPELLINGS`, not invented: the trait
            // already carried `'Tap' => ['اضغط']` before this rail was guarded, and `ar.json` no
            // longer carries a `Tap` key at all -- which is exactly what "historical" means here,
            // a spelling the language files dropped while `plan_orders` rows still hold it.
            'Tap' => 'اضغط',
        ];

        $this->assertArrayHasKey(
            $paymentType,
            $historical,
            $paymentType . ' has no pinned historical Arabic spelling in this test, so the case '
            . 'cannot measure the locale sweep. Add it here AND to '
            . 'GuardsPlanActivation::HISTORICAL_SPELLINGS — do not let it pass vacuously.'
        );

        $translated = $historical[$paymentType];

        $this->assertNotSame(
            $paymentType,
            $translated,
            $paymentType . ' is pinned to itself, so a canonical-only lookup would pass this case.'
        );

        // Recorded against the CHEAP plan, presented against the DEAR one: a genuine refusal, so
        // the warning line is the right signal rather than the same-buyer re-activation.
        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($translated, $reference, $cheap->id, $merchant->id);

        $before = (int) DB::table('plan_orders')->count();

        $this->callReturn($route, $how, $reference, $dear->id, $merchant);

        $this->assertSame(
            $before,
            (int) DB::table('plan_orders')->count(),
            $paymentType . ': a row stored under the ' . $translated . ' spelling did not stop the '
            . 'replay. The lookup must cover every shipped locale.'
        );

        $this->assertTheGuardRefused($paymentType);
    }

    /**
     * THE SAME BUYER RETURNING TO THE SAME PLAN GETS THE SUCCESS THEY ALREADY EARNED.
     *
     * A refusal is right for a substituted plan and for a stranger; it is wrong for the buyer who
     * paid, refreshed the confirmation page, and is asking about the plan they already own. They
     * are answered with success and nothing is written — no second row, no second `assignPlan()`.
     *
     * THIS CASE WAS ADDED BECAUSE A BITE TEST FOUND IT MISSING. Deleting the `$samePlan &&
     * $sameBuyer` branch from `refusePlanActivationReplay()` left all thirteen other cases green,
     * so that branch was carrying behaviour nothing measured.
     *
     * @dataProvider providers
     */
    public function test_the_same_buyer_returning_to_the_same_plan_is_answered_with_success(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($paymentType, $reference, $plan->id, $merchant->id);

        $before = (int) DB::table('plan_orders')->count();

        $response = $this->callReturn($route, $how, $reference, $plan->id, $merchant);

        $response->assertRedirect(route('plan.index'));

        $this->assertSame(
            'Plan activated Successfully.',
            session('success'),
            $paymentType . ': the buyer who already paid for this plan was refused rather than '
            . 'answered with the success they earned.'
        );

        $this->assertSame(
            $before,
            (int) DB::table('plan_orders')->count(),
            $paymentType . ': answering the same buyer wrote a second plan order. The idempotent '
            . 'answer must RE-RUN the activation, not record a second sale.'
        );

        /*
         * AND THE ENTITLEMENT MUST BE REPAIRED, NOT MERELY CLAIMED.
         *
         * The fixture buyer has a recorded plan ORDER and no `plan_id` — exactly the state a
         * request killed between the row and `assignPlan()` leaves behind. The first version of
         * this guard answered "Plan activated Successfully." and did nothing, which would have
         * stranded that buyer on every retry. `PaystackPaymentController:341-367` had already
         * decided the opposite and written out why; independent review caught that the shared
         * helper contradicted it.
         */
        $this->assertSame(
            $plan->id,
            (int) $merchant->fresh()->plan_id,
            $paymentType . ': the buyer was told the plan was activated while it was not. The '
            . 'guard must re-run assignPlan() for the same buyer and the same plan.'
        );

        $this->assertTheGuardReactivated($paymentType);
    }

    /**
     * BUT A BUYER WHO ALREADY HOLDS THE PLAN GETS NO SECOND MONTH.
     *
     * The twin of the case above, and the one it was missing. Found by independent review.
     *
     * `User::assignPlan()` recomputes `plan_expire_date` from `Carbon::now()`
     * (`User.php:250-257`) rather than from the paid-for period, so re-running it for a buyer who
     * ALREADY has the plan does not repair anything — it **extends the expiry**. The provider body
     * that reaches these handlers is signed by the provider and delivered through the buyer's own
     * browser, so the buyer holds a replayable copy: re-presenting it once a month kept a paid
     * plan alive indefinitely on one payment. Not a substitution — the guard pins the plan — but
     * the same loss by a slower route, and the "no second plan order" assertion above cannot see
     * it, because no second order is written.
     *
     * The guard now re-runs `assignPlan()` only when `$user->plan_id !== $planId`, which separates
     * the two cases exactly: the stranded buyer above is still repaired, and this one is answered
     * without a write.
     *
     * `duration = 'Month'` because that is the only shape in which the expiry moves at all
     * (`'Month'`, `'Year'`, `'Unlimited'` — the shared fixture's `'Monthly'` matches none, so
     * without this the assertion could not fail however broken the guard was). Whether production
     * stores `'Month'` is a separate open question; the guard is pinned here in the shape where
     * the hole is real.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * ITS PREMISE PINS THE ONE STATE IN WHICH THE GUARD HELD. Revised 2026-12-02, `GAP-1180`; the
     * reasoning above is kept verbatim because all of it is still true.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * This case travels 31 days forward and LEAVES `users.plan_id` SET, so `$alreadyHoldsIt` is
     * true and the guard refuses for the only reason it then knew how to refuse. Production does
     * not hold that state: a lapsed merchant's next login runs
     * `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()` and `assignPlan(1)`, which
     * moves `plan_id` off the purchased plan — and the guard then re-ran `assignPlan()` and granted
     * a fresh month on the month-old reference. So this case was green against a live free-renewal
     * defect, which is the shape CLAUDE.md names: *a test that pins the one state in which the code
     * was right.*
     *
     * It is kept rather than rewritten — a held plan must still not be extended, and that is a real
     * property — and `test_a_lapsed_buyer_cannot_renew_on_a_reference_whose_period_has_ended` below
     * adds the state it could not reach. Found by independent review, not by a failure.
     *
     * @dataProvider providers
     */
    public function test_a_buyer_who_already_holds_the_plan_does_not_have_it_extended(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');
        $plan->duration = 'Month';
        $plan->save();

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($paymentType, $reference, $plan->id, $merchant->id);

        /* THIS is the difference from the case above: the entitlement already landed. */
        $assigned = $merchant->assignPlan($plan->id);
        $this->assertNotEmpty($assigned['is_success'] ?? null, 'premise broken: the first activation did not take');

        $expiryBefore = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');
        $this->assertNotNull($expiryBefore,
            'premise broken: no expiry was set, so an extension cannot be detected and this case '
            . 'would pass against any guard at all');

        /* A month later, the same reference. */
        $this->travel(31)->days();
        $response = $this->callReturn($route, $how, $reference, $plan->id, $merchant);

        $response->assertRedirect(route('plan.index'));

        $this->assertSame(
            $expiryBefore,
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $paymentType . ': RE-PRESENTING A SPENT REFERENCE EXTENDED THE PLAN. assignPlan() '
            . 'recomputes plan_expire_date from now, so a buyer re-POSTing a body they already '
            . 'hold keeps a paid plan alive forever on one payment.'
        );

        $this->assertSame(
            $plan->id,
            (int) $merchant->fresh()->plan_id,
            $paymentType . ': the guard took the plan away from a buyer who holds it'
        );
    }

    /**
     * AND A BUYER WHOSE PERIOD HAS LAPSED CANNOT RENEW ON THE SAME REFERENCE — `GAP-1180`.
     * =============================================================================================
     *
     * THE STATE THE TWIN ABOVE COULD NOT REACH, AND IT IS THE ONE PRODUCTION PRODUCES.
     *
     * `test_a_buyer_who_already_holds_the_plan_does_not_have_it_extended` travels 31 days forward
     * and leaves `users.plan_id` SET, so `$alreadyHoldsIt` is true and the guard holds for the one
     * reason the guard was written to hold. The real sequence drops `plan_id` on the way past the
     * expiry: `AuthenticatedSessionController::store()` runs
     * `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade($user)` on a lapsed merchant's
     * next login and calls `$user->assignPlan(1)`. From there `plan_id` is the free plan, so
     * `$alreadyHoldsIt` is FALSE, the same-buyer arm re-ran `assignPlan()`, and
     * `User::assignPlan()` recomputes `plan_expire_date` from `Carbon::now()` — **a fresh month on
     * a month-old charge id, repeatable for ever on one payment.**
     *
     * NOTHING ELSE COULD SEE IT. No second `plan_orders` row is written, so the "no second order"
     * assertions are satisfied; the guard sits above the outbound call, so the capture predicate
     * never runs; no intent is touched, so `unreconciled()` reports nothing. Entitlement moves and
     * no money does.
     *
     * THE DISCRIMINATOR, and it is the one the guard was missing: *did the entitlement never land*
     * versus *did it land and then expire*. `plan_id` cannot tell those apart. The recorded order's
     * own `created_at` can — the period that payment bought runs from it, and once that period has
     * ended there is nothing left to repair. `App\Support\Saas\PaidPeriod` computes it from the
     * plan's duration, and `PaidPeriodAgreesWithAssignPlanTest` is what stops that computation
     * drifting from `assignPlan()`'s own.
     *
     * WHY THIS IS NOT `J28`, which authorises a renewal policy that PRESERVES paid time. A valid
     * renewal is a NEW payment carrying a NEW provider reference, so it never reaches this arm at
     * all: `test_a_first_arrival_is_not_refused_by_the_guard` is the control for that. This case is
     * one payment presented twice.
     *
     * @dataProvider providers
     */
    public function test_a_lapsed_buyer_cannot_renew_on_a_reference_whose_period_has_ended(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();

        $plan = $this->makePlan('499');
        $plan->duration = 'Month';
        $plan->save();

        /*
         * The downgrade target, shaped as production's plan 1 is: free, `Unlimited`, no trial days,
         * so `assignPlan()` writes a NULL expiry — which is exactly the state a lapsed merchant is
         * left in by the login downgrade, and the state in which `$alreadyHoldsIt` is false.
         */
        $free = $this->makePlan('0');
        $free->duration = 'Unlimited';
        $free->trial_days = null;
        $free->save();

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($paymentType, $reference, $plan->id, $merchant->id);

        /* The entitlement landed, legitimately, on the day the order was recorded. */
        $assigned = $merchant->assignPlan($plan->id);
        $this->assertNotEmpty($assigned['is_success'] ?? null, 'premise broken: the first activation did not take');

        $paidThrough = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');
        $this->assertNotNull(
            $paidThrough,
            'premise broken: no expiry was written, so there is no paid period for a replay to '
            . 'exceed and this case would pass against any guard at all'
        );

        /* The period lapses. */
        $this->travel(40)->days();

        $this->assertTrue(
            \App\Support\Saas\SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade($merchant->fresh()),
            'premise broken: the lifecycle does not call this subscription lapsed, so the login '
            . 'downgrade that produces the attacked state would never run'
        );

        /* …and the next login downgrades them, which is what makes `plan_id` differ. */
        $merchant->fresh()->assignPlan($free->id);

        $this->assertNotSame(
            $plan->id,
            (int) $merchant->fresh()->plan_id,
            'premise broken: the downgrade left plan_id on the purchased plan, so $alreadyHoldsIt '
            . 'would be true and the guard would hold for the wrong reason'
        );

        $planIdAfterDowngrade = (int) $merchant->fresh()->plan_id;
        $expiryAfterDowngrade = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');
        $before = (int) DB::table('plan_orders')->count();

        /*
         * THE PRINCIPAL IS RE-READ, AND THE FIRST VERSION OF THIS CASE PASSED FOR WANT OF IT.
         *
         * `actingAs($merchant)` installs THAT INSTANCE on the guard, so `\Auth::user()` inside the
         * handler answered with the pre-downgrade object whose `plan_id` was still the purchased
         * plan — `$alreadyHoldsIt` was true, nothing was written, and all three money assertions
         * below held against the defect. Measured: 3 cases, 30 assertions, failing only on the
         * missing log line. Production re-loads the session's user from the row on every request,
         * so the fresh instance is the faithful one; the premise assertion is what stops this
         * decaying back.
         */
        $acting = $merchant->fresh();

        $this->assertNotSame(
            $plan->id,
            (int) $acting->plan_id,
            'premise broken: the principal this request authenticates as still holds the purchased '
            . 'plan, so $alreadyHoldsIt would be true and this case would measure the fixture '
            . 'rather than the guard'
        );

        $response = $this->callReturn($route, $how, $reference, $plan->id, $acting);

        $response->assertRedirect(route('plan.index'));

        $this->assertSame(
            $before,
            (int) DB::table('plan_orders')->count(),
            $paymentType . ': the replay wrote a second plan order'
        );

        /*
         * THE MONEY ASSERTION, read raw. `User` is `Cachable`, so an Eloquent read can serve the
         * instance the handler mutated rather than the row.
         */
        $this->assertSame(
            $expiryAfterDowngrade,
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $paymentType . ': RE-PRESENTING A SPENT REFERENCE AFTER THE PAID PERIOD ENDED GRANTED A '
            . 'FRESH ONE. assignPlan() recomputes plan_expire_date from now, so a lapsed merchant '
            . 'who re-opens their own old return URL keeps a paid plan alive for ever on one payment.'
        );

        $this->assertSame(
            $planIdAfterDowngrade,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            $paymentType . ': the replay re-granted the paid plan to a merchant whose period for it '
            . 'had ended'
        );

        $this->assertTheGuardRefusedAnEndedPeriod($paymentType);
    }

    /**
     * A REPAIR INSIDE THE PAID PERIOD STILL LANDS — AND THE CAP THIS CASE USED TO ASSERT WAS
     * WITHDRAWN BY A CONTROL, NOT BY A CHANGE OF MIND.
     * =============================================================================================
     *
     * WHAT IT ASSERTED, AND THE REASONING IS KEPT VERBATIM BECAUSE ALL OF IT WAS TRUE:
     *
     *   > *"AND A REPAIR WHILE THE PERIOD IS STILL RUNNING GRANTS THAT PERIOD, NOT A FRESH ONE.
     *   > The other half of `GAP-1180`, and without it the gate above is only most of the fix. A
     *   > replay is answered by re-running `assignPlan()`, which anchors the expiry at
     *   > `Carbon::now()` — so a repair twenty days into a monthly period wrote an expiry twenty
     *   > days past what the payment bought. That is not an attack on its own account (the buyer
     *   > did pay), but it is the same free-time leak at a smaller scale, and it is reachable
     *   > deliberately: a merchant who moves to another plan makes `$alreadyHoldsIt` false while
     *   > the first plan's period is still live, so each switch-and-replay collects the remainder
     *   > again."*
     *
     * WHY IT IS GONE. The cap wrote `users.plan_expire_date` from the guard, and
     * `tests/Feature/Saas/ReactivationFunnelTest::test_the_subscription_expiry_column_is_written_only_inside_assign_plan()`
     * refused that by name in the required Feature slice: `SAAS-005` holds because every path that
     * can restore or extend a subscription goes through `User::assignPlan()`, and *"a writer outside
     * that method is a restoration path NOTHING guards."* Its census asserts the writer set is
     * exactly `['app/Models/User.php' => 4]`. Declaring the guard there would have been a false
     * statement in a subscription control, so the cap was removed instead — and the mutation
     * evidence that the cap worked is not an argument for keeping a second writer.
     *
     * The residual the quoted paragraph describes is recorded as `GAP-1193`: bounded by the gate at
     * ONE period, costing the merchant the plan they moved to, and needing a deliberate plan change
     * per use — not the repeatable free renewal, and not fixable without giving `assignPlan()` an
     * anchor, which is a change to every one of its twenty-plus callers.
     *
     * **AND THE CAP IS BACK, 2026-12-02, BY THE ROUTE `GAP-1193` NAMED.** Owner ruling `J28` gave
     * `User::assignPlan()` an optional anchor — *"so the ONE writer can be told which moment to
     * measure from"* — and `refusePlanActivationReplay()` now passes `$ssPaidFrom`, the moment the
     * platform recorded the payment. So the quoted paragraph above is live again and the assertion
     * it used to carry is restored here, **with no second writer**: the expiry census still reads
     * exactly `['app/Models/User.php' => 4]`, all four writes still inside `assignPlan()`, and the
     * trait still writes nothing. That is the difference between this form and the withdrawn one,
     * and it is the whole reason `GAP-1193` said the fix belonged in `J28`'s slice.
     *
     * The case is renamed from `test_a_repair_inside_the_paid_period_still_lands` because it now
     * asserts both halves: the repair still LANDS (the half that was kept when the cap went) and it
     * grants only the period that was PAID FOR (the half that came back).
     *
     * WHAT THIS CASE PINS is therefore the half that must not be lost in either direction: a
     * stranded buyer INSIDE the period their payment bought is still repaired. Without it, a future
     * tightening of the gate could refuse every repair and nothing would say so — which is the
     * failure mode the gate's own unmeasurable-anchor leg was written to avoid.
     *
     * TWENTY DAYS, NOT ONE, is kept from the withdrawn form for a different reason: it puts the
     * repair deep inside the period rather than on its first day, so the gate is genuinely being
     * asked a question whose answer could go either way — and it makes the cap VISIBLE, because the
     * capped expiry and the recompute-from-now answer are twenty days apart.
     *
     * @dataProvider providers
     */
    public function test_a_repair_inside_the_paid_period_grants_only_the_period_that_was_paid_for(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();

        $plan = $this->makePlan('499');
        $plan->duration = 'Month';
        $plan->save();

        $reference = 'REF-' . strtoupper(uniqid());
        $order = $this->recordSpentReference($paymentType, $reference, $plan->id, $merchant->id);

        $paidThrough = \Carbon\CarbonImmutable::parse($order->created_at)->addMonths(1)->isoFormat('YYYY-MM-DD');

        $this->assertNull(
            DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'premise broken: the fixture buyer already holds a plan, so this would not be the '
            . 'stranded-buyer repair this case is about'
        );

        $this->travel(20)->days();

        $this->assertFalse(
            \App\Support\Saas\SubscriptionLifecycle::expiryDateHasPassed($paidThrough),
            'premise broken: the period the payment bought has already ended at this point, so the '
            . 'gate would refuse and this case would measure the lapsed path'
        );

        $response = $this->callReturn($route, $how, $reference, $plan->id, $merchant->fresh());

        $response->assertRedirect(route('plan.index'));

        $this->assertSame(
            'Plan activated Successfully.',
            session('success'),
            $paymentType . ': the stranded buyer was refused rather than repaired, INSIDE the '
            . 'period their payment bought'
        );

        $this->assertSame(
            $plan->id,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            $paymentType . ': the repair did not land, so a buyer whose entitlement really failed '
            . 'has no way to recover it'
        );

        /*
         * THE CAP, RESTORED. `$paidThrough` is the recorded order's own `created_at` plus the
         * plan's duration -- the period the payment bought -- and twenty days have passed, so the
         * recompute-from-now answer would be twenty days further out. Asserted as the exact date
         * rather than as an inequality so a half-applied anchor cannot pass.
         */
        $this->assertSame(
            $paidThrough,
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $paymentType . ': THE REPAIR GRANTED A FRESH PERIOD INSTEAD OF THE ONE THAT WAS PAID '
            . 'FOR. assignPlan() anchors at Carbon::now() unless it is told otherwise, so a repair '
            . 'twenty days into a monthly period writes an expiry twenty days past what the '
            . 'payment bought -- and a merchant who moves to another plan can collect that '
            . 'remainder again on every switch-and-replay (GAP-1193).'
        );

        $this->assertNotSame(
            \Carbon\CarbonImmutable::now()->addMonths(1)->isoFormat('YYYY-MM-DD'),
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $paymentType . ': the expiry is the recompute-from-now answer, so the anchor was not '
            . 'read at all'
        );
    }


    /**
     * A REPLAY GRANTS NO TIME AT ALL WHILE THE MERCHANT'S PAID TIME IS STILL LIVE — `J28` safety.
     * =============================================================================================
     *
     * **THE STATE THE EXISTING TWIN CANNOT REACH, AND OWNER RULING `J28` IS WHY IT NOW MATTERS.**
     * `test_a_buyer_who_already_holds_the_plan_does_not_have_it_extended` travels **31 days**
     * forward before replaying, so by then the merchant's monthly expiry has PASSED: it measures a
     * held plan whose paid time is gone. This case replays at **20 days**, with the expiry still in
     * the future, and that is the one state in which the `J28` accumulation branch is live —
     * `App\Support\Saas\RenewalAnchor` preserves unused paid time for a SAME-PLAN assignment whose
     * expiry has not passed, and this replay IS a same-plan assignment of a plan with live time.
     *
     * So if the accumulating branch were ever reached from the replay guard, this is the case that
     * would catch it: the merchant would gain a whole further month on a payment already spent,
     * which is `GAP-1180`'s defect back in a worse form — it used to RESET the expiry (a loss for a
     * live merchant, which is why nobody exploited it) and would now ADD to it, making the replay
     * profitable and repeatable.
     *
     * **IT HOLDS BECAUSE THE GUARD NEVER GETS THAT FAR, NOT BECAUSE THE ANCHOR IS KIND.** A buyer
     * who holds the plan satisfies `$ssAlreadyHoldsIt`, so `assignPlan()` is not called at all:
     * success, no write, no period arithmetic. The second line of defence is
     * `RenewalAnchor::explicitAnchor()` winning over the preserved expiry
     * (`RenewalAnchorPremiseTest::test_an_explicit_anchor_wins_over_a_preserved_expiry`), so even a
     * future caller that reached the repair arm holding the plan would be bounded rather than
     * extended. Two independent reasons, asserted separately, because a case that rests on one of
     * them silently stops measuring if the other changes.
     *
     * @dataProvider providers
     */
    public function test_a_replayed_reference_grants_no_time_while_the_merchants_paid_time_is_live(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');
        $plan->duration = 'Month';
        $plan->save();

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($paymentType, $reference, $plan->id, $merchant->id);

        $assigned = $merchant->assignPlan($plan->id);
        $this->assertNotEmpty($assigned['is_success'] ?? null, 'premise broken: the first activation did not take');

        $expiryBefore = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');
        $this->assertNotNull($expiryBefore, 'premise broken: no expiry was set');

        /* TWENTY days, not 31: the paid period must still be RUNNING at the replay, which is the
           whole difference from the twin and the only state J28's accumulation can apply in. */
        $this->travel(20)->days();

        $this->assertFalse(
            \App\Support\Saas\SubscriptionLifecycle::expiryDateHasPassed($expiryBefore),
            'PREMISE BROKEN: the merchant\'s paid time has already lapsed at the moment of the '
            . 'replay, so this case has become a second copy of '
            . 'test_a_buyer_who_already_holds_the_plan_does_not_have_it_extended and no longer '
            . 'measures the J28 accumulation branch at all.'
        );
        $this->assertSame(
            $plan->id,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'premise broken: the merchant no longer holds the plan, so the same-plan branch this '
            . 'case exists to probe cannot be reached'
        );

        $response = $this->callReturn($route, $how, $reference, $plan->id, $merchant->fresh());

        $response->assertRedirect(route('plan.index'));

        $this->assertSame(
            $expiryBefore,
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $paymentType . ': A REPLAY MOVED THE EXPIRY OF A MERCHANT WHOSE PAID TIME WAS STILL '
            . 'LIVE. Under J28 a same-plan assignment with an unexpired expiry ACCUMULATES, so a '
            . 'replay reaching assignPlan() here would add a whole further month to a payment '
            . 'already spent -- repeatable, and profitable in a way the pre-J28 reset never was. '
            . 'The guard must answer a held plan with success and no write.'
        );

        $this->assertNotSame(
            \Carbon\CarbonImmutable::parse($expiryBefore)->addMonths(1)->isoFormat('YYYY-MM-DD'),
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $paymentType . ': the expiry is exactly one accumulated period further out, which is '
            . 'the J28 branch firing on a replay'
        );
    }

    /**
     * MEASURED: A REPLAY IS UNBOUNDED WHERE THE PLAN GRANTS NO DATED PERIOD — recorded, not fixed.
     * =============================================================================================
     *
     * **A MEASUREMENT, NOT AN ENDORSEMENT**, in the same shape `SubscriptionRenewalTest` used to
     * carry `J28` before the owner ruled. Found by an independent review of the `GAP-1180`
     * remediation, 2026-12-02.
     *
     * The period gate reads:
     *
     *     $ssUnmeasurable = $ssPeriodKind === PaidPeriod::DATED && $ssPaidFrom === null;
     *     $ssPeriodEnded  = $ssPaidThrough !== null && SubscriptionLifecycle::expiryDateHasPassed($ssPaidThrough);
     *
     * `PaidPeriod::endsAt()` answers null for `OPEN_ENDED` **and** for `UNDETERMINED`, so
     * `$ssPaidThrough` is null and **both flags read FALSE at any distance in time from the
     * purchase**. The repair therefore re-runs `assignPlan()` without any bound for those two
     * kinds — and `J28`'s anchor cannot bound it either, because neither kind writes a dated
     * expiry for an anchor to measure.
     *
     * **WHY THAT IS NOT HARMLESS, WHICH IS THE PART THE TRAIT'S OWN DOCBLOCK GETS WRONG.** It
     * argues *"`assignPlan()` grants no dated expiry in either case, so a repair cannot leak
     * time"*. True of `plan_expire_date` and false of the rest of what `assignPlan()` writes:
     * `plan_id`, `active_module`, the `userActiveModule` rows, and `is_active` on sub-users and on
     * `Store` rows inside the new allowance. An `UNDETERMINED` plan writes no expiry at all, so
     * `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()` is true for that merchant at
     * their next login and `plan_id` moves off the plan again — which makes this arm reachable once
     * per login, for ever, on one old payment.
     *
     * **`UNDETERMINED` IS A REAL SHAPE AND THIS FILE'S OWN FIXTURE IS ONE.**
     * `PlanPaymentTestCase::makePlan()` defaults to `duration => 'Monthly'`, every other case here
     * overwrites it with `'Month'`, and `LegacyPlanDurationLosesTheEntitlementTest` exists because
     * such rows lose the entitlement by themselves. `plans.duration` is nullable free text with no
     * validation on legacy rows (`H1` re-admits a row's own historical word).
     *
     * **BOTH KINDS IN ONE CASE, DELIBERATELY.** A case for either alone passes against code that
     * answers the same way to both — the identical reasoning the gate's own two-legged
     * unmeasurable/ended case was written under.
     *
     * **WHY IT IS RECORDED RATHER THAN CLOSED HERE.** Refusing an `UNDETERMINED` repair changes
     * WHETHER a stranded buyer is remedied, and
     * `test_an_order_with_no_usable_timestamp_refuses_only_where_a_period_is_granted` currently
     * pins that question as settled the other way, with a reasoned docblock
     * (*"Refusing here would take a remedy from a buyer whose entitlement really did fail, for no
     * gain at all"*). Overturning it trades a module/seat leak against taking a remedy from a real
     * victim, which is a billing-policy call and not a guard's. `J28`'s anchor is about WHICH
     * MOMENT a dated period runs from and cannot reach a plan that has none. Carried as the
     * residual of `GAP-1193`.
     *
     * @dataProvider providers
     */
    public function test_a_replay_is_unbounded_where_the_plan_grants_no_dated_period(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();

        $kinds = [
            \App\Support\Saas\PaidPeriod::UNDETERMINED => ['duration' => 'Monthly', 'trial_days' => null],
            \App\Support\Saas\PaidPeriod::OPEN_ENDED   => ['duration' => 'Unlimited', 'trial_days' => null],
        ];

        foreach ($kinds as $expectedKind => $attributes) {
            $merchant = $this->makeMerchant();
            $plan = $this->makePlan('499');
            $plan->duration = $attributes['duration'];
            $plan->trial_days = $attributes['trial_days'];
            $plan->save();

            $this->assertSame(
                $expectedKind,
                \App\Support\Saas\PaidPeriod::kindOf($plan->fresh()),
                'premise broken: this plan shape is not the ' . $expectedKind . ' kind, so the case '
                . 'is measuring a different branch of the gate than it claims'
            );

            $reference = 'REF-' . strtoupper(uniqid());
            $this->recordSpentReference($paymentType, $reference, $plan->id, $merchant->id);

            $expiryBefore = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');

            /* FAR past any period such a plan could plausibly have granted. The point is that
               distance in time changes nothing for these two kinds. */
            $this->travel(400)->days();

            $response = $this->callReturn($route, $how, $reference, $plan->id, $merchant->fresh());
            $response->assertRedirect(route('plan.index'));

            $this->assertSame(
                $plan->id,
                (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
                $paymentType . ' / ' . $expectedKind . ': MEASURED EXPECTATION. The gate is inert '
                . 'for this plan kind -- both of its flags read false because PaidPeriod::endsAt() '
                . 'answers null -- so the repair re-grants the plan 400 days after the purchase. '
                . 'If this now REFUSES, the gate has been bounded for the undated kinds: that is '
                . 'the change GAP-1193 records as an open question, so revise this case with its '
                . 'reasoning kept rather than deleting it, and revise '
                . 'test_an_order_with_no_usable_timestamp_refuses_only_where_a_period_is_granted '
                . 'in the same change.'
            );

            $this->assertSame(
                $expiryBefore,
                DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
                $paymentType . ' / ' . $expectedKind . ': a DATED expiry appeared for a plan kind '
                . 'that grants none, so this case is no longer measuring the undated branch'
            );
        }
    }

    /**
     * AND A MERCHANT WHO RENEWED LEGITIMATELY IS NOT TOLD THEIR LIVE PLAN HAS EXPIRED.
     * =============================================================================================
     *
     * THE REGRESSION THE FIRST FORM OF THE `GAP-1180` FIX WOULD HAVE SHIPPED, found by reviewing it
     * before committing. The period gate was asked ABOVE the `$alreadyHoldsIt` test, so a merchant
     * holding a live plan who re-opened an OLD bookmark was refused with `Your Plan is expired.`:
     * the OLD order's period really has ended, and that says nothing whatever about the entitlement
     * the merchant's LATER payment bought. The gate is now asked only of a buyer who does NOT hold
     * the plan, which is also what makes the refusal's wording true wherever it is reached.
     *
     * THE FIXTURE IS THE WHOLE POINT: the recorded order is old enough that its period has elapsed,
     * AND the merchant holds the plan with a live expiry. Without the second half this case would
     * be the lapsed-buyer case; without the first it would not reach the gate at all.
     *
     * @dataProvider providers
     */
    public function test_a_merchant_holding_a_renewed_plan_is_not_told_it_expired(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();

        $plan = $this->makePlan('499');
        $plan->duration = 'Month';
        $plan->save();

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($paymentType, $reference, $plan->id, $merchant->id);

        /* The first purchase, on the day the order was recorded. */
        $merchant->assignPlan($plan->id);

        /* Long enough for THAT period to have elapsed… */
        $this->travel(40)->days();

        /* …and then a legitimate renewal, which re-runs assignPlan and leaves a live expiry. */
        $merchant->fresh()->assignPlan($plan->id);

        $liveExpiry = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');

        $this->assertNotNull($liveExpiry, 'premise broken: the renewal wrote no expiry');
        $this->assertFalse(
            \App\Support\Saas\SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade($merchant->fresh()),
            'premise broken: the renewed subscription reads as lapsed, so this is the lapsed case '
            . 'rather than the live one'
        );

        $acting = $merchant->fresh();

        $this->assertSame(
            $plan->id,
            (int) $acting->plan_id,
            'premise broken: the principal does not hold the plan, so the gate would be asked and '
            . 'this case would measure the lapsed path'
        );

        /* The OLD bookmark, whose own period ended ten days ago. */
        $response = $this->callReturn($route, $how, $reference, $plan->id, $acting);

        $response->assertRedirect(route('plan.index'));

        $this->assertNotSame(
            'Your Plan is expired.',
            session('error'),
            $paymentType . ': A MERCHANT WITH A LIVE, RENEWED PLAN WAS TOLD IT HAD EXPIRED. The '
            . 'period gate must be asked only of a buyer who does not hold the plan — the recorded '
            . 'order\'s own period says nothing about what a later payment bought.'
        );

        $this->assertSame(
            $liveExpiry,
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $paymentType . ': the replay moved the expiry of a live, renewed plan'
        );

        $this->assertSame(
            $plan->id,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            $paymentType . ': the replay took the plan away from a merchant who holds it'
        );
    }

    /**
     * A DATED PLAN WHOSE RECORDED ORDER HAS NO USABLE TIMESTAMP FAILS CLOSED; AN UNDATED PLAN DOES
     * NOT. `GAP-1180`, and the two look identical until you ask what `assignPlan()` would grant.
     *
     * `plan_orders.created_at` is nullable, and an imported or hand-inserted row can carry nothing.
     * On a plan that grants a dated period the period then cannot be measured at all, and the
     * alternative to refusing is an unbounded free renewal keyed on a row whose age is unknown — so
     * that case refuses. On a plan that grants NO dated period (`Unlimited`, or a `duration` none of
     * the three `assignPlan()` recognises, of which `'Monthly'` is a real one in this schema) there
     * is no time to leak, so the repair still happens.
     *
     * BOTH HALVES IN ONE CASE, because the pair is the claim: a test for either alone would pass
     * against code that answered the same way to both, which is what the first form of the fix did.
     *
     * @dataProvider providers
     */
    public function test_an_order_with_no_usable_timestamp_refuses_only_where_a_period_is_granted(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();

        foreach ([
            ['Month', false, 'a monthly plan grants a dated period, so an unmeasurable order must not be repaired'],
            ['Monthly', true, 'an unrecognised duration grants no dated period, so the repair must still happen'],
        ] as [$duration, $repairExpected, $why]) {
            $merchant = $this->makeMerchant();
            $plan = $this->makePlan('499');
            $plan->duration = $duration;
            $plan->save();

            $reference = 'REF-' . strtoupper(uniqid());
            $order = $this->recordSpentReference($paymentType, $reference, $plan->id, $merchant->id);

            /*
             * RAW, because Eloquent always writes a timestamp: the hazard is a row that did not
             * come from Eloquent, which is the only way this state exists.
             *
             * AND THE RAW WRITE IS VISIBLE TO THE GUARD ONLY BECAUSE THE GUARD DISABLES THE CACHE.
             * `PlanOrder` composes `Cachable`, and CLAUDE.md records three measured false readings
             * from exactly this shape — a `DB::table()` write leaving Eloquent reads serving the
             * pre-write row for the rest of the test under `CACHE_STORE=array`.
             * `existingPlanOrderForProviderTxn()` reads through `PlanOrder::disableCache()`, which
             * its own docblock explains as an idempotency requirement; that is what makes this
             * fixture measure the nulled column instead of the cached one.
             */
            DB::table('plan_orders')->where('id', $order->id)->update(['created_at' => null]);

            $this->assertNull(
                DB::table('plan_orders')->where('id', $order->id)->value('created_at'),
                'premise broken: the fixture order still carries a timestamp'
            );

            $this->assertNull(
                DB::table('users')->where('id', $merchant->id)->value('plan_id'),
                'premise broken: the buyer already holds a plan, so the gate would not be asked'
            );

            $this->callReturn($route, $how, $reference, $plan->id, $merchant->fresh());

            $landed = DB::table('users')->where('id', $merchant->id)->value('plan_id');

            if ($repairExpected) {
                $this->assertSame(
                    $plan->id,
                    (int) $landed,
                    $paymentType . ' / ' . $duration . ': ' . $why
                );
            } else {
                $this->assertNull(
                    $landed,
                    $paymentType . ' / ' . $duration . ': ' . $why
                );
            }
        }
    }

    /**
     * THE POSITIVE CONTROL, and without it every case above is satisfied by a handler that
     * refuses everything.
     *
     * With no prior row the guard must not fire. What happens next is the provider call — so the
     * measurement is that the handler got PAST the guard and into its own error handling, not that
     * it activated a plan.
     *
     * **"WHICH CANNOT SUCCEED FROM THIS CONTAINER" WAS IN THAT SENTENCE AND WAS FALSE.** Measured
     * 2026-12-05 with a zero-egress probe: the Tap arm of this very case POSTed to
     * `https://api.tap.company/v2/charges/REF-…` carrying `authorization: Bearer
     * sk_test_not_a_real_key` on every run of the required Feature gate. The container has egress
     * (CLAUDE.md §3), and the same measurement found three more in `PlanActivationRailguardTest`.
     * `doubleTapsChargeLookup()` is what makes the sentence true for this file.
     *
     * @dataProvider providers
     */
    public function test_a_first_arrival_is_not_refused_by_the_guard(
        string $route,
        string $paymentType,
        string $how
    ): void {
        $this->seedProviderSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        /*
         * BOUND BEFORE THE REQUEST, AND THIS CALL IS WHAT MAKES THE DOCBLOCK ABOVE TRUE.
         *
         * `doubleTapsChargeLookup()` was WRITTEN AND NEVER CALLED on the branch this was recovered
         * from, so *"`doubleTapsChargeLookup()` is what makes the sentence true for this file"* was
         * itself false: measured 2026-12-05 on the recovered tree, the Tap arm of this case still
         * opened `https://api.tap.company/v2/charges/REF-…` (`app/Package/Payment.php:169`) on
         * every run. The shim refused the packet, so nothing left the container, but the ATTEMPT is
         * the defect and `Tests\Support\Security\StrayOutboundCall` is what said so.
         *
         * UNCONDITIONAL rather than keyed on `$paymentType`, because the binding is inert for the
         * other two arms -- neither dispatches `TapPaymnetController` -- and a condition here would
         * be a second place that has to learn about a new Tap-reaching arm. The helper's own
         * docblock keeps the narrower rule that matters: it is bound in THIS case only, not in
         * `setUp()`, so a future case that reaches a provider fails by name rather than being
         * absorbed.
         */
        $this->doubleTapsChargeLookup();

        $response = $this->callReturn($route, $how, 'REF-' . strtoupper(uniqid()), $plan->id, $merchant);

        // Past the guard means the outbound call was attempted and failed, which these handlers
        // turn into an error redirect (or, with no catch on the path, a 500). Either proves the
        // guard did not short-circuit a genuine first arrival. What it must NOT be is the
        // idempotent success the replay path returns.
        $this->assertNotSame(
            'Plan activated Successfully.',
            session('success'),
            $paymentType . ': a FIRST arrival was answered with the already-activated success. The '
            . 'guard is firing on a reference it has never seen.'
        );

        $this->assertTheGuardStayedSilent($paymentType);
    }

    /**
     * MOLLIE'S SINGLE-USE CLEAN-UP MUST NOT BE UNREACHABLE CODE.
     *
     * `session()->forget('mollie_payment_id')` existed and never ran: it sits after an if/else in
     * which every branch returns. The durable guard above is the real control, but a session key
     * that is never cleared is the defect that made the replay reachable in the first place, and a
     * structural assertion is the only honest one available — the success path needs a live Mollie
     * API and this container has none, which is stated rather than papered over.
     */
    /**
     * MOLLIE'S SINGLE-USE CLEAN-UP MUST RUN, AND ONLY ONCE THE ENTITLEMENT EXISTS.
     *
     * The original defect was placement: `session()->forget('mollie_payment_id')` sat after an
     * if/else in which every branch returned, so it never executed and one paid Mollie payment
     * stayed spendable for the life of the session.
     *
     * The FIRST FIX moved it above `assignPlan()`, and that traded one defect for a worse one —
     * Mollie's payment id lives in the session and nowhere else, so a failed `assignPlan()` would
     * leave the buyer with no key, no entitlement, and no path to claim a plan they had paid for.
     * Independent review caught it. So the requirement has two sides and both are asserted.
     *
     * THE FIRST VERSION OF THIS TEST COULD NOT FAIL IN THE DIRECTION IT CLAIMED. It anchored on
     * the FIRST `->save(` in the file, which is `$userCoupon->save()` at line 82 in a different
     * method — so `assertGreaterThan(82, $forgetLine)` was true for any placement anywhere in
     * `getPaymentStatus`, and the failure message would have reported line 82 as "the PlanOrder
     * save". Also found by that review. The anchor is now `assignPlan`, which is the thing the
     * clean-up must actually follow.
     *
     * It is a structural assertion and labelled as one: the success path needs a live Mollie API
     * and this container has none.
     */
    public function test_mollies_session_clear_runs_only_after_a_successful_activation(): void
    {
        $tokens = $this->codeTokensOf('app/Http/Controllers/MolliePaymentController.php');
        $count = count($tokens);

        /*
         * THE BLOCK, NOT A LINE NUMBER — AND IT TOOK THREE GOES TO GET THIS ANCHOR RIGHT.
         *
         * v1 anchored on the first `->save(` in the file, which is `$userCoupon->save()` at :82 in
         * a different method, so the assertion was true for any placement anywhere (found by
         * independent review). v2 anchored on the first `assignPlan`, which is :96 in the
         * free-plan branch of `planPayWithMollie` — so a bite that moved the clean-up back above
         * the real `assignPlan` at :275 STILL PASSED. Same mistake, one occurrence over.
         *
         * The requirement is not "after some line". It is "inside the block that only runs when
         * the entitlement exists". So this finds the `is_success` test whose block contains the
         * success message, walks its braces, and requires the clean-up to be in there.
         */
        $blockStart = null;
        $blockEnd = null;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING
                || ! str_contains($token[1], 'is_success')
            ) {
                continue;
            }

            // Walk forward to this test's opening brace, then to its matching close.
            $depth = 0;
            $open = null;

            for ($j = $i; $j < $count; $j++) {
                if ($tokens[$j] === '{') {
                    if ($open === null) {
                        $open = is_array($tokens[$j]) ? $tokens[$j][2] : null;
                        $openIndex = $j;
                    }
                    $depth++;
                } elseif ($tokens[$j] === '}') {
                    $depth--;

                    if ($depth === 0 && isset($openIndex)) {
                        $candidateStart = $openIndex;
                        $candidateEnd = $j;

                        $holdsSuccess = false;

                        for ($k = $candidateStart; $k <= $candidateEnd; $k++) {
                            if (is_array($tokens[$k]) && $tokens[$k][0] === T_CONSTANT_ENCAPSED_STRING
                                && str_contains($tokens[$k][1], 'Plan activated Successfully.')
                            ) {
                                $holdsSuccess = true;
                            }
                        }

                        if ($holdsSuccess) {
                            $blockStart = $candidateStart;
                            $blockEnd = $candidateEnd;
                        }

                        unset($openIndex);

                        break;
                    }
                }
            }

            if ($blockStart !== null) {
                break;
            }
        }

        $this->assertNotNull(
            $blockStart,
            'MolliePaymentController no longer has an $assignPlan[\'is_success\'] block containing '
            . 'the activation success message. If the shape changed, re-anchor this assertion — do '
            . 'not delete it.'
        );

        $forgetIndex = null;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_array($token) && $token[0] === T_STRING && $token[1] === 'forget'
                && isset($tokens[$i + 2]) && is_array($tokens[$i + 2])
                && $tokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING
                && str_contains($tokens[$i + 2][1], 'mollie_payment_id')
            ) {
                $forgetIndex = $i;
            }
        }

        $this->assertNotNull(
            $forgetIndex,
            'MolliePaymentController no longer clears mollie_payment_id at all. One paid Mollie '
            . 'payment id left in the session is one reusable plan activation — the original '
            . 'defect, which was that this call sat after an if/else whose every branch returned.'
        );

        $this->assertTrue(
            $forgetIndex > $blockStart && $forgetIndex < $blockEnd,
            'session()->forget(\'mollie_payment_id\') is OUTSIDE the successful-activation block. '
            . 'Before it, a failed assignPlan() leaves the buyer with no key, no plan, and no way '
            . 'to claim a payment they made — Mollie\'s payment id lives in the session and nowhere '
            . 'else. After the block, it never runs at all, which is the defect this started as.'
        );
    }

    /**
     * THE GUARD'S KEY AND THE RECORDED `txn_id` MUST BE THE SAME VARIABLE.
     *
     * THIS CASE EXISTS BECAUSE THE FIX SHIPPED WRONG ONCE. The Cashfree arm was keyed on
     * `$request->get('order_id')` — the id this server mints and publishes in the return URL —
     * while recording `$respons->cf_payment_id`, cashfree's own payment id. Two different values,
     * so the guard looked for a row that is never written and **the Cashfree arm protected
     * nothing**, while its three data-provider cases passed on a hand-seeded shape production
     * never produces. Independent review found it; a count assertion never could.
     *
     * The repair was structural rather than careful: each handler hoists its reference into ONE
     * local, passes that local to the guard, and writes that same local to `txn_id`. This asserts
     * that shape, so the mismatch cannot come back silently in any of the three.
     */
    public function test_each_guarded_handler_records_the_very_reference_it_keys_on(): void
    {
        /*
         * THE HANDLER SET IS DERIVED, NOT LISTED -- CHANGED 2026-12-01 BECAUSE THE LIST HAD
         * ALREADY GONE WRONG IN THE DIRECTION THAT MATTERS.
         *
         * It was four hard-coded paths. `TapPaymnetController` was guarded on 2026-12-01 and was
         * NOT added, so this census -- the one assertion whose whole job is "the guard is keyed on
         * a value the handler really records" -- did not look at the new rail. MEASURED: with the
         * Tap guard in place and `$order->txn_id` put back to `''`, the entire file stayed green
         * at 23 passed. The guard was decorative and nothing said so.
         *
         * That is CLAUDE.md's two-axis census trap on the RECOGNISER axis: the safe set was right
         * ("a handler that records the reference it keys on") and the recogniser was a known list,
         * which is always short by the rail nobody thought of. Inverted: every controller that
         * CALLS the guard is in scope by default, so the next rail arrives already measured and a
         * new `refusePlanActivationReplay()` call cannot be added without this running on it.
         */
        $handlers = [];

        foreach ((array) glob(base_path('app/Http/Controllers/*.php')) as $path) {
            $relative = 'app/Http/Controllers/' . basename((string) $path);
            $tokens = $this->codeTokensOf($relative);

            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'refusePlanActivationReplay') {
                    continue;
                }

                // The canonical provider is the call's first argument, a constant string.
                for ($j = $i + 1; $j < count($tokens); $j++) {
                    if ($tokens[$j] === ')') {
                        break;
                    }

                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_CONSTANT_ENCAPSED_STRING) {
                        $handlers[$relative] = trim($tokens[$j][1], "'\"");
                        break 2;
                    }
                }
            }
        }

        /*
         * PREMISE, so a scanner that finds nothing cannot read as "every handler is correct".
         * The four that were hard-coded here must still be found, and Tap must now be among them.
         *
         * CINETPAY, KHALTI AND XENDIT ADDED 2026-12-02 when `GAP-440`'s last three rails took this
         * guard. They are added to the PREMISE, not to a hard-coded handler set: the discovery walk
         * above already found them by itself, and the premise is what stops the walk silently
         * finding nothing. That ordering is the whole point of the 2026-12-01 change recorded
         * above — the rail arrives already measured, and the premise says which rails a reader may
         * assume were measured.
         */
        foreach ([
            'Benefit', 'Cashfree', 'Mollie', 'Paytm', 'Tap', 'CinetPay', 'Khalti', 'Xendit',
        ] as $expected) {
            $this->assertContains(
                $expected,
                array_values($handlers),
                $expected . ' calls refusePlanActivationReplay() but this census did not discover '
                . 'it, so the scan below is measuring less than it claims. Either the call moved '
                . 'out of app/Http/Controllers/*.php or the token walk is broken.'
            );
        }

        foreach ($handlers as $file => $provider) {
            $tokens = $this->codeTokensOf($file);
            $count = count($tokens);

            $keyVariable = null;
            $recordedVariables = [];

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];

                if (! is_array($token)) {
                    continue;
                }

                // The guard call: refusePlanActivationReplay('<Provider>', $theKey, ...)
                if ($token[0] === T_STRING && $token[1] === 'refusePlanActivationReplay') {
                    $args = [];

                    for ($j = $i + 1; $j < $count; $j++) {
                        $next = $tokens[$j];

                        if ($next === ')') {
                            break;
                        }

                        if (is_array($next) && $next[0] === T_VARIABLE) {
                            $args[] = $next[1];
                        }
                    }

                    // $this is not an argument; the first VARIABLE after it is the reference.
                    $args = array_values(array_filter($args, static fn ($v) => $v !== '$this'));
                    $keyVariable = $args[0] ?? null;
                }

                // Any assignment whose target is ->txn_id
                if ($token[0] === T_STRING && $token[1] === 'txn_id'
                    && isset($tokens[$i - 1]) && is_array($tokens[$i - 1])
                    && $tokens[$i - 1][0] === T_OBJECT_OPERATOR
                ) {
                    $seen = [];

                    for ($j = $i + 1; $j < $count && $j < $i + 24; $j++) {
                        $next = $tokens[$j];

                        if ($next === ';') {
                            break;
                        }

                        if (is_array($next) && $next[0] === T_VARIABLE) {
                            $seen[] = $next[1];
                        }
                    }

                    if ($seen !== []) {
                        $recordedVariables[] = $seen;
                    }
                }
            }

            $this->assertNotNull(
                $keyVariable,
                $provider . ': no refusePlanActivationReplay() call found, or its reference is not '
                . 'a local variable. Pass the reference as ONE local so the recorded value cannot '
                . 'drift away from the looked-up one.'
            );

            $this->assertNotEmpty(
                $recordedVariables,
                $provider . ': no txn_id assignment reads a variable at all.'
            );

            $recordsTheKey = false;

            foreach ($recordedVariables as $seen) {
                if (in_array($keyVariable, $seen, true)) {
                    $recordsTheKey = true;
                }
            }

            $this->assertTrue(
                $recordsTheKey,
                $provider . ': the guard is keyed on ' . $keyVariable . ' and no txn_id assignment '
                . 'writes it. A guard that looks up a value the handler never records protects '
                . 'nothing — which is exactly how the Cashfree arm shipped broken once.'
            );
        }
    }

    /* ============================================================================================
     * PAYTM — THE FOURTH PROVIDER, ADDED AFTER A SCRATCH PROBE MEASURED IT RATHER THAN REASONED
     * ABOUT IT.
     *
     * Paytm is the one provider in this family whose verification is genuinely cryptographic:
     * `PaytmWalletProvider::response()` AES-verifies `CHECKSUMHASH` against the server-held
     * merchant key and throws on a mismatch. It was left out of the first pass for that reason.
     * Executing it changed the answer twice:
     *
     *   MEASURED: replaying the identical signed body wrote TWO plan orders, both carrying
     *   `txn_id = 'PAYTMTXN-0001'`. The checksum stays valid on a re-POST, so cryptography is no
     *   defence against replay — and because the reference IS recorded, the same guard the other
     *   three now use catches it.
     *
     *   MEASURED: with `paytm_merchant_key` ABSENT from settings, `paymentConfig()` (:31) passes
     *   `''` as the key, so the checksum degrades to a hash over a key the caller knows too. A
     *   forged `TXN_SUCCESS` body signed with the empty key activated a 499 plan: one order,
     *   `payment_status = 'success'`, no payment anywhere. That is a free paid plan on any
     *   installation that has not configured Paytm — which is every installation that does not use
     *   it.
     *
     * The replay guard runs AFTER the checksum here, not before. The other three guard first
     * because the reference is what they are about to spend an outbound call on; Paytm's check is
     * local and free, so verifying first costs nothing and denies a probe the chance to learn
     * which transaction ids exist.
     * ========================================================================================= */

    private const PAYTM_KEY = 'test_merchant_key_not_real';

    /** A Paytm return body, checksummed with the given key the way the real gateway would. */
    private function paytmBody(array $overrides = [], ?string $key = self::PAYTM_KEY): array
    {
        $body = array_merge([
            'MID' => 'MERCH123',
            'ORDERID' => '2026-10-31-paytm',
            'TXNAMOUNT' => '499.00',
            'CURRENCY_CODE' => 'INR',
            'STATUS' => 'TXN_SUCCESS',
            'RESPCODE' => '01',
            'RESPMSG' => 'Txn Success',
            'TXNID' => 'PAYTMTXN-' . strtoupper(uniqid()),
            'BANKTXNID' => 'BNK-1',
            'PAYMENTMODE' => 'CC',
        ], $overrides);

        // The vendor library is pulled in by a bare `require` at the top of PaytmWalletProvider,
        // so touching the class first lets the autoloader run it before getChecksumFromArray().
        class_exists(\Anand\LaravelPaytmWallet\Providers\PaytmWalletProvider::class);

        $body['CHECKSUMHASH'] = getChecksumFromArray($body, (string) $key);

        return $body;
    }

    private function paytmReturn(array $body, int $planId, $user)
    {
        return $this->actingAs($user)->post('/plan-paytm-payment/' . Crypt::encrypt($planId), $body);
    }

    /**
     * AN UNCONFIGURED MERCHANT KEY MUST REFUSE, NOT VERIFY AGAINST THE EMPTY STRING.
     *
     * MEASURED BEFORE THE FIX: one plan order, `payment_status = 'success'`, price 499, and the
     * plan assigned — from a body this test minted itself, with no Paytm account involved.
     */
    public function test_paytm_refuses_a_return_when_no_merchant_key_is_configured(): void
    {
        // Deliberately NO paytm_merchant_key row.
        $this->seedSuperAdminCurrency('USD');
        $plan = $this->makePlan('499');
        $merchant = $this->makeMerchant();

        $this->paytmReturn($this->paytmBody([], ''), $plan->id, $merchant);

        $this->assertSame(
            0,
            (int) DB::table('plan_orders')->count(),
            'Paytm activated a plan with no merchant key configured. The checksum was computed '
            . 'over the empty string, which the caller knows too, so it proved nothing.'
        );

        $this->assertNull(
            $merchant->fresh()->plan_id,
            'Paytm assigned a paid plan on a self-signed return.'
        );
    }

    /**
     * AND THE CONFIGURED CASE MUST STILL WORK — otherwise the test above is satisfied by a handler
     * that refuses everything, which is how this whole family of guards passes for nothing.
     */
    public function test_paytm_still_activates_a_correctly_checksummed_return(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paytm_merchant_key' => self::PAYTM_KEY]);
        $plan = $this->makePlan('499');
        $merchant = $this->makeMerchant();

        /*
         * F229 / D-31 WIDENED WHAT "CORRECTLY" MEANS HERE, and this fixture is the difference.
         *
         * This case used to need only a well-checksummed body. It now needs two more things,
         * because the owner's instruction is that *"a valid checksum by itself is not sufficient
         * proof of a successful payment"*:
         *
         *   1. A RECORDED INTENT. The server decides what is being bought before the buyer
         *      leaves, and the return reads the plan from that record rather than from the
         *      `Crypt` route parameter -- which is forgeable, since `APP_KEY` is in git history.
         *      Without an intent there is nothing the payment can be matched against, so the
         *      activation refuses.
         *   2. A PROVIDER CONFIRMATION. The return asks Paytm directly, server to server. That
         *      call is unreachable from this container, so the verifier is bound to a double that
         *      answers VERIFIED with the figures the intent expects. **The double is the only way
         *      this path is testable at all**: the SDK's transport is `callAPI()`, a global using
         *      curl, which `Http::fake()` cannot intercept -- which is exactly why
         *      `PaytmTransactionVerifier` exists as a seam rather than being inlined.
         *
         * The ASSERTION is unchanged: a legitimate purchase must still activate. What changed is
         * that "legitimate" now includes the provider agreeing and the server having said in
         * advance what it was selling.
         */
        $reference = \App\Services\PlanPurchaseIntent::create([
            'provider' => 'Paytm',
            'user_id' => $merchant->id,
            'plan_id' => $plan->id,
            'expected_amount' => '499.00',
            'currency' => 'USD',
        ]);

        $this->assertNotNull($reference, 'premise: the purchase intent was not recorded');

        $this->app->instance(\App\Services\PaytmTransactionVerifier::class, new class extends \App\Services\PaytmTransactionVerifier {
            public function verify(string $reference): array
            {
                return [
                    'state' => \App\Services\PaytmTransactionVerifier::VERIFIED,
                    'amount' => '499.00',
                    'currency' => 'USD',
                    'txn_id' => 'PAYTM-CONFIRMED',
                    'reason' => '',
                ];
            }
        });

        $this->paytmReturn($this->paytmBody(['ORDERID' => $reference]), $plan->id, $merchant);

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->count(),
            'A correctly checksummed Paytm return, with a recorded intent and a provider that '
            . 'confirms the payment, no longer activates the plan. The refusal is too wide.'
        );

        $this->assertSame(
            \App\Services\PlanPurchaseIntent::CONSUMED,
            DB::table('plan_purchase_intents')->where('reference', $reference)->value('status'),
            'the intent was not consumed by the activation it authorised, so the same payment '
            . 'could be presented again'
        );
    }

    /**
     * A REPLAYED PAYTM TRANSACTION ID IS REFUSED.
     *
     * THE FIRST VERSION OF THIS CASE POSTED THE SAME BODY TWICE AND PASSED AGAINST THE UNGUARDED
     * HANDLER — and it was right to be suspicious, because a scratch probe doing exactly that had
     * MEASURED two rows. The difference is the clock. `$orderID = time()` at
     * `PaytmPaymentController::getPaymentStatus()` and `plan_orders.order_id` is UNIQUE, so two posts inside the
     * same second collide on the constraint and the second is swallowed by the handler's own
     * catch; the probe's two posts happened to straddle a second boundary (`order_id` 1793436424
     * then 1793436425) and both landed. So a double-post test measures **what second it ran in**,
     * and the unique index is not a replay control: it keys on a per-call `time()`, not on
     * anything the provider said.
     *
     * Seeding the spent reference instead is deterministic and measures the guard itself, which is
     * what the other three providers' cases do.
     */
    /**
     * PAYTM, SAME PLAN, PAID TIME STILL LIVE — the arm this file never drove on this rail.
     * =============================================================================================
     *
     * `providers()` explains why Paytm is not in the shared provider set and why the guard is
     * reached here only for a reference with no consumed intent behind it. This case is the
     * fourth rail's copy of
     * `test_a_replayed_reference_grants_no_time_while_the_merchants_paid_time_is_live`: under owner
     * ruling `J28`, a same-plan assignment with an unexpired expiry ACCUMULATES, so a replay that
     * reached `assignPlan()` here would hand the merchant a further month on a spent payment.
     *
     * NO `PlanPurchaseIntent` IS WRITTEN, deliberately — see `providers()`. With one, the
     * controller's own refresh short-circuit answers first and this case would measure that
     * instead of the guard.
     */
    public function test_paytm_a_replayed_reference_grants_no_time_while_the_paid_time_is_live(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paytm_merchant_key' => self::PAYTM_KEY]);
        $plan = $this->makePlan('499');
        $plan->duration = 'Month';
        $plan->save();
        $merchant = $this->makeMerchant();

        $body = $this->paytmBody();
        $this->recordSpentReference('Paytm', (string) $body['TXNID'], $plan->id, $merchant->id);

        $assigned = $merchant->assignPlan($plan->id);
        $this->assertNotEmpty($assigned['is_success'] ?? null, 'premise broken: the first activation did not take');

        $expiryBefore = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');
        $this->assertNotNull($expiryBefore, 'premise broken: no expiry was set');

        $ordersBefore = (int) DB::table('plan_orders')->count();

        $this->travel(20)->days();

        $this->assertFalse(
            \App\Support\Saas\SubscriptionLifecycle::expiryDateHasPassed($expiryBefore),
            'PREMISE BROKEN: the paid time has lapsed by the replay, so the J28 accumulation '
            . 'branch cannot apply and this case measures nothing it claims to'
        );

        $this->paytmReturn($body, $plan->id, $merchant->fresh());

        $this->assertSame(
            $expiryBefore,
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            'Paytm: A REPLAYED SIGNED BODY MOVED THE EXPIRY OF A MERCHANT WHOSE PAID TIME WAS '
            . 'STILL LIVE. A valid checksum stays valid on a re-POST, and under J28 a same-plan '
            . 'assignment with live time accumulates, so reaching assignPlan() here adds a month '
            . 'per replay on one payment.'
        );

        $this->assertSame(
            $ordersBefore,
            (int) DB::table('plan_orders')->count(),
            'Paytm: the replay wrote a second plan order'
        );
    }

    public function test_paytm_refuses_a_transaction_id_that_already_activated_a_plan(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paytm_merchant_key' => self::PAYTM_KEY]);
        $cheap = $this->makePlan('10');
        $dear = $this->makePlan('499');
        $merchant = $this->makeMerchant();

        $body = $this->paytmBody();
        $this->recordSpentReference('Paytm', (string) $body['TXNID'], $cheap->id, $merchant->id);

        $before = (int) DB::table('plan_orders')->count();

        // The same transaction, now presented against the dearer plan.
        $this->paytmReturn($body, $dear->id, $merchant);

        $this->assertSame(
            $before,
            (int) DB::table('plan_orders')->count(),
            'A Paytm transaction id that already activated a plan activated a second one. A valid '
            . 'checksum stays valid on a re-POST, so cryptography is no defence against replay.'
        );

        $this->assertNotSame(
            $dear->id,
            (int) $merchant->fresh()->plan_id,
            'A replayed Paytm transaction upgraded the buyer to the dearer plan.'
        );

        $this->assertTheGuardRefused('Paytm');
    }

    /** @return array<int,array{0:int,1:string,2:int}|string> the file's tokens, comments dropped */
    private function codeTokensOf(string $relativePath): array
    {
        $source = (string) file_get_contents(base_path($relativePath));

        return array_values(array_filter(
            token_get_all($source),
            fn ($t) => ! (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true))
        ));
    }
}
