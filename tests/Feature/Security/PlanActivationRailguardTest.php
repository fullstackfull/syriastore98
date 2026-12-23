<?php

namespace Tests\Feature\Security;

use App\Khalti\Khalti;
use App\Models\PlanOrder;
use App\Services\CinetPayTransactionVerifier;
use App\Services\PlanPurchaseIntent;
use App\Support\Saas\SubscriptionLifecycle;
use App\Xendit\ApiRequestor as XenditApiRequestor;
use App\Xendit\Exceptions\ApiException as XenditApiException;
use App\Xendit\HttpClient\ClientInterface as XenditHttpClient;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE THREE REMAINING UNGUARDED PLAN RETURNS — `GAP-440`'s family, closed. `J28` is why now.
 * =================================================================================================
 *
 * **WHY THIS IS URGENT TODAY AND WAS NOT YESTERDAY.** Replaying an unguarded plan return called
 * `User::assignPlan()`, which recomputed the expiry from `Carbon::now()` — so a replay RESET a live
 * merchant's expiry and *cost* them their remaining paid time. The defect was self-harming, which
 * is why `GAP-440` could sit open as a structural finding.
 *
 * Owner ruling `J28` landed on 2026-12-02. `App\Support\Saas\RenewalAnchor` now anchors a SAME-PLAN
 * assignment on the stored expiry when that expiry is still in the future, so the identical replay
 * **adds** a period instead of resetting one. The dormant surface became a profitable one on every
 * rail that lacks the guard, and the three rails below were all of them.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THESE THREE ARE, AND WHY THE SHARED GUARD FITS THEM
 * -------------------------------------------------------------------------------------------------
 *
 * `GuardsPlanActivation::refusePlanActivationReplay()` needs one thing: a provider reference in hand
 * BEFORE the outbound verification. All three have one, and it is the very value each is about to
 * ask the provider about:
 *
 *   `CinetPayController::return_url`              `$request->transaction_id`
 *   `KhaltiPaymnetController::planGetKhaltiStatus` `$request->payload['token']`
 *   `XenditPaymentController::planGetXenditStatus` `session('invoice')['id']`
 *
 * **AND ALL THREE DESTROYED THAT REFERENCE BEFORE STORING IT** — CinetPay and Khalti wrote
 * `$order->txn_id = time()` and then overwrote it with `''` three lines later, Xendit wrote `''`
 * outright. That is the identical defect that kept Tap open while its guard would have been
 * decorative (`PlanActivationReplayGuardTest`'s own census records measuring the Tap guard green
 * with `txn_id` back at `''`). A guard keyed on a value the handler never records protects nothing,
 * so each handler now records the reference it keys on, and
 * `PlanActivationReplayGuardTest::test_each_guarded_handler_records_the_very_reference_it_keys_on`
 * — which DERIVES its handler set from every file calling the guard — is what holds it there.
 *
 * -------------------------------------------------------------------------------------------------
 * NO SECOND GUARD WAS WRITTEN, DELIBERATELY
 * -------------------------------------------------------------------------------------------------
 *
 * A private copy of the arm is what produced this family's sharpest member: Paystack had its own
 * and it was the one without the bound, and `OzowController`/`SenangPayController` each carry a
 * bare *"already recorded -> report success"* copy that strands a buyer whose entitlement never
 * landed. All three rails here call the SHARED method, so the period gate, the different-plan
 * refusal, the cross-account refusal, the `J28` anchor and the locale sweep over `payment_type` all
 * arrive together and cannot drift apart.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS DOES NOT CLOSE, STATED SO THE PASS IS NOT OVER-READ
 * -------------------------------------------------------------------------------------------------
 *
 *   * **An undated plan is still unbounded — AND THE GUARD MAKES THAT ARM REACHABLE ON THESE THREE
 *     RAILS WITHOUT A PROVIDER CALL, WHICH IS A CONSEQUENCE OF THE FIX AND IS STATED RATHER THAN
 *     GLOSSED.** `PaidPeriod::endsAt()` answers null for `OPEN_ENDED` and `UNDETERMINED`, so the
 *     guard's period limb cannot fire for those two kinds. Before this change a replay had to get
 *     PAST the outbound verification to reach `assignPlan()`; after it, the guard's repair arm
 *     grants the entitlement with no provider call at all, bounded only by a prior `plan_orders`
 *     row for that exact reference and by the buyer not holding the plan.
 *
 *     **It is still a net reduction, and the arithmetic matters.** Before: a replay wrote a SECOND
 *     plan order and re-granted the plan, on an undated plan and a dated one alike. After: no
 *     second order ever, a hard bound on a DATED plan (the anchor), and on an undated plan the
 *     same re-grant the verified replay already produced — minus the order row. So nothing widened
 *     except WHICH preconditions the undated re-grant needs, and the one it loses (a live provider)
 *     was never a bound on a genuinely paid reference.
 *
 *     That residual is `GAP-1193`'s, measured by
 *     `PlanActivationReplayGuardTest::test_a_replay_is_unbounded_where_the_plan_grants_no_dated_period`,
 *     and it now reaches eight rails rather than five. Not resolved here: refusing an undated
 *     repair is a change to WHETHER a stranded buyer is remedied, which is a billing decision.
 *   * **Substitution survives.** None of the three binds the provider's reference to the plan or to
 *     the amount, so paying once for the cheapest plan and naming the dearest on the FIRST return
 *     still succeeds. `F228`/`J5`, and the trait declines a blind amount comparison on purpose.
 *   * **An EMPTY reference is not refused, and the bound is the handler's own crash rather than a
 *     check.** `(string) null` is `''`, and `existingPlanOrderForProviderTxn()` reads `''` as
 *     "not found", so an arrival carrying no reference would record `txn_id = ''` again. Measured
 *     on each rail, it cannot reach the order write: CinetPay's POST to the provider with a null
 *     `transaction_id` cannot answer `code == '00'` and a failed curl makes `$response_body['code']`
 *     raise; Khalti's `verifyPayment()` with a null token cannot answer HTTP 200, so
 *     `verifyKhaltiCapture()` says `unverifiable` and the handler refuses; Xendit's
 *     `Invoice::retrieve($session['id'])` raises on a null session before the write. So the empty
 *     case is unreachable TODAY by three different mechanisms, none of which is a check — and a
 *     non-empty-string refusal is deliberately NOT added, because the Tap precedent that did add
 *     one was a different shape (there an absent id SKIPPED the verification; here it cannot).
 *   * **Khalti's replay premise was never established** (`CAVEAT-440-KHALTI`): its gate is Khalti's
 *     *confirm* endpoint (`payment/verify/`), which may itself refuse an already-consumed token, and
 *     nothing in this container can read that contract. The guard is applied on the rail's
 *     STRUCTURE — a reference in hand, an unrecorded reference, `assignPlan()` on the far side —
 *     and the Khalti case below is therefore evidence about this application, not about Khalti.
 */
class PlanActivationRailguardTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    /**
     * `ApiRequestor::$_httpClient` IS PROCESS-STATIC, so a double left there outlives this class.
     *
     * Unlike the container bindings, which `RefreshDatabase` and a fresh application discard
     * between tests, Xendit's transport is a `private static` the SDK memoises on first use. A
     * double left in it would silently answer for every later Xendit test in the same PHPUnit
     * process -- the stalest kind of false green, and on a payment verification the direction that
     * says "paid". `null` restores the default, because `_httpClient()` rebuilds on a falsy value.
     */
    protected function tearDown(): void
    {
        XenditApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    /**
     * REPLACE EACH RAIL'S TRANSPORT AT ITS OWN SEAM, SO THE TEST DOES NOT CALL A PAYMENT PROVIDER.
     * =============================================================================================
     *
     * **THIS IS NOT HYGIENE. IT STOPPED FOUR LIVE HTTPS REQUESTS PER RUN OF THE REQUIRED GATE.**
     * Measured 2026-12-05 with a zero-egress probe over the five plan-rail Security classes, before
     * any of this existed:
     *
     *   `api-checkout.cinetpay.com/v2/payment/check`  <- this file, CinetPay arm, `apikey` in the body
     *   `khalti.com/api/v2/payment/verify/`           <- this file, Khalti arm, `Authorization: Key …`
     *   `api.xendit.co/v2/invoices/REF-…`             <- this file, Xendit arm, HTTP basic `auth` with the key
     *   `api.tap.company/v2/charges/REF-…`            <- `PlanActivationReplayGuardTest`, `Bearer sk_test_…`
     *
     * Each carried a fabricated credential out of the container. All 147 tests passed with and
     * without the answers, so not one was load-bearing. CLAUDE.md §3 records the same class of
     * incident reaching `api.paystack.co`.
     *
     * **ONLY THIS CASE NEEDS IT**, and that is a measurement rather than an assumption: every other
     * case here seeds a prior `plan_orders` row, so `refusePlanActivationReplay()` answers above the
     * outbound call and the probe recorded exactly one attempt per rail across the whole class. It
     * is bound per case rather than in `setUp()` deliberately -- if a future change makes another
     * case reach a provider, `Tests\Support\Security\StrayOutboundCall` fails it by name and
     * somebody reads it, which a blanket double in `setUp()` would hide.
     *
     * **EACH DOUBLE ANSWERS "NOT PAID", WHICH PRESERVES WHAT THIS CASE MEASURES.** The case is the
     * positive control for the guard: *the handler got PAST the guard and into its own failure
     * handling* -- never that it activated a plan. A double that said PAID would turn the control
     * into an end-to-end activation test, which is a different claim and belongs with
     * `test_a_real_khalti_purchase_records_the_reference_and_the_replay_repairs_it_at_the_payment`.
     *
     * **AND IT IS WHY THE RECORDED REMEDY COULD NOT BE USED.** CLAUDE.md §3 says to choose an input
     * refused BEFORE the outbound call. Here that is precisely the thing this case exists to prove
     * does not happen, so the rails had to become doubleable instead. Two already were
     * (`app(Khalti::class)`, `ApiRequestor::setHttpClient()`); CinetPay was not, and
     * {@see \App\Services\CinetPayTransactionVerifier} is the seam added for it -- which also
     * retires this file's own note that CinetPay *"opens a raw `curl` handle inside the
     * controller"* and cannot be doubled.
     */
    private function doubleTheRailsTransport(string $provider): void
    {
        if ($provider === 'CinetPay') {
            /* CinetPay's own documented code for a transaction it does not know about. The
               handler reads `$response_body['code']` and takes its error branch on anything but
               `'00'`. */
            $this->app->instance(CinetPayTransactionVerifier::class, new class extends CinetPayTransactionVerifier
            {
                public function check(array $data)
                {
                    return '{"code":"627","message":"TRANSACTION_NOT_FOUND","description":"the test harness does not pay"}';
                }
            });

            return;
        }

        if ($provider === 'Khalti') {
            /* `verifyKhaltiCapture()` classifies ANY non-200, non-zero status as REJECTED, so the
               handler refuses the capture -- the shape the real class answers with for a token
               Khalti will not confirm. */
            $this->app->instance(Khalti::class, new class extends Khalti
            {
                public function verifyPayment($secret, $token, $amount)
                {
                    return ['status_code' => 404, 'data' => null];
                }
            });

            return;
        }

        if ($provider === 'Xendit') {
            /* THE SOCKET IS REPLACED AND NOTHING ELSE IS. `GuzzleClient::_executeRequest()` turns
               a Xendit error response into exactly this exception, so throwing it here is what the
               rail really does today for an invoice id Xendit has never issued -- which is what
               every reference in this file is. `Invoice::retrieve()` has no `catch` above it, so
               the handler's behaviour is unchanged; only the packet is gone. */
            XenditApiRequestor::setHttpClient(new class implements XenditHttpClient
            {
                public function sendRequest($method, string $url, array $defaultHeaders, $params)
                {
                    throw new XenditApiException('DATA_NOT_FOUND: invoice not found', 404, 'DATA_NOT_FOUND');
                }
            });

            return;
        }

        $this->fail('PREMISE: rail `' . $provider . '` has no transport double, so this case would '
            . 'reach a live payment provider. Add one at that rail\'s seam -- see this method\'s '
            . 'docblock -- and never by choosing an input the guard refuses, which is the one thing '
            . 'this case must not do.');
    }

    /**
     * The three rails. The canonical `payment_type` is also the guard's first argument, so this is
     * the key the refusal is keyed on as well as the label.
     */
    public static function rails(): array
    {
        return [
            'CinetPay' => ['CinetPay'],
            'Khalti' => ['Khalti'],
            'Xendit' => ['Xendit'],
        ];
    }

    /**
     * Settings the three handlers read before they reach the guard.
     *
     * `Xendit_api_key` is load-bearing rather than cosmetic: `planGetXenditStatus()` reads
     * `$admin_payment_setting['Xendit_api_key']` on its SECOND statement with no `isset()`, so
     * without it the handler raises "Undefined array key" before any guard could run and every
     * case here would measure that instead. CinetPay's two keys are read with `isset()` ternaries
     * and are seeded only so the first-arrival control reaches the outbound call it is meant to
     * fail at.
     */
    private function seedRailSettings(): void
    {
        $this->seedSuperAdminCurrency('USD', [
            'Xendit_api_key' => 'xnd_development_not_a_real_key',
            'cinet_pay_site_id' => '000000',
            'cinet_pay_api_key' => 'not_a_real_key',
            'khalti_secret_key' => 'test_secret_key_not_real',
        ]);
    }

    /**
     * Drive the rail's return with the given reference.
     *
     * Written as a `match` per rail rather than as the `[route, type, how]` tuple
     * `PlanActivationReplayGuardTest::providers()` uses, because none of the three fits it: Khalti
     * is a POST whose reference is NESTED inside a `payload` array and whose plan arrives
     * `Crypt::encrypt`ed, and Xendit's reference is nested inside a session array. Forcing them
     * into that shape is how a case ends up passing a plan parameter under the wrong name — which
     * that file records costing it every Tap assertion at once.
     */
    private function callReturn(string $provider, string $reference, int $planId, $user)
    {
        $test = $this->actingAs($user);

        return match ($provider) {
            'CinetPay' => $test->get(route('plan.cinetpay.return', [
                'transaction_id' => $reference,
                'plan_id' => $planId,
            ])),
            'Khalti' => $test->post(route('plan.get.khalti.status'), [
                'payload' => ['token' => $reference],
                'plan_id' => Crypt::encrypt($planId),
            ]),
            'Xendit' => $test->withSession(['invoice' => ['id' => $reference]])
                ->get(route('plan.xendit.status', ['plan' => $planId])),
        };
    }

    /**
     * THE REFUSAL IS ASSERTED BY ITS REASON, NEVER BY ITS STATUS.
     *
     * Every answer out of these handlers is a 302 to `plan.index` — a grant, a different-plan
     * refusal, an ended period and the handler's own *"Transaction Unsuccesfull"* arm all look
     * identical to `assertRedirect`. The log lines are the only signals a failed outbound call
     * cannot produce, which is the same argument `PlanActivationReplayGuardTest` records twelve of
     * its own cases once passing under. The constants are read from that class rather than copied,
     * so a reworded contract moves both files at once.
     */
    private function assertTheGuardRefused(string $provider): void
    {
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => $message === PlanActivationReplayGuardTest::REFUSAL_LOG)
            ->atLeast()->once();
    }

    /**
     * THE SAME BUYER, THE SAME PLAN, ALREADY HELD — the guard's ordinary arm.
     *
     * **THIS ASSERTION IS WHY THE `J28` CASE IS NOT VACUOUS, AND IT WAS ADDED AFTER MEASURING THAT
     * IT WAS.** The first form of `test_a_replayed_reference_grants_no_time_while_the_merchants_
     * paid_time_is_live` asserted only that the expiry had not moved, and it PASSED on Khalti
     * against the unguarded handler — because `Khalti::verifyPayment()` cannot reach khalti.com
     * from this container, so `verifyKhaltiCapture()` answers `unverifiable`, the handler refuses,
     * and the expiry does not move. The test was measuring the network failure, which is the exact
     * shape CLAUDE.md names and which `PlanActivationReplayGuardTest` records twelve of its own
     * cases once doing. The guard's `info` line is the one signal a failed outbound call cannot
     * produce.
     */
    private function assertTheGuardReactivated(string $provider): void
    {
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context = []) => $message === PlanActivationReplayGuardTest::REACTIVATION_LOG)
            ->atLeast()->once();

        $this->assertSame(
            'Plan activated Successfully.',
            session('success'),
            $provider . ': a buyer who already holds the plan was not answered with the success '
            . 'they already earned. Refusing them is as much a defect as admitting a replay.'
        );
    }

    private function assertTheGuardRefusedAnEndedPeriod(string $provider): void
    {
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => $message === PlanActivationReplayGuardTest::PERIOD_ENDED_LOG)
            ->atLeast()->once();

        $this->assertSame(
            'Your Plan is expired.',
            session('error'),
            $provider . ': the refusal did not reach the merchant as the expiry message, which is '
            . 'the operative fact for them and is present in both language files.'
        );

        $this->assertNull(
            session('success'),
            $provider . ': the merchant was ALSO told the plan was activated while holding no '
            . 'entitlement.'
        );
    }

    /**
     * NEITHER GUARD LINE WAS EMITTED.
     *
     * `Log::shouldNotHaveReceived('warning', [$line])` CANNOT FAIL — the guard calls
     * `Log::warning($message, $context)` with TWO arguments, so a one-element args expectation
     * never matches and the assertion is free. That exact mistake is recorded in
     * `PlanActivationReplayGuardTest`; Mockery has no negative `withArgs`, so the spy's own calls
     * are inspected instead.
     */
    private function assertTheGuardStayedSilent(string $provider): void
    {
        $lines = [
            'warning' => PlanActivationReplayGuardTest::REFUSAL_LOG,
            'info' => PlanActivationReplayGuardTest::REACTIVATION_LOG,
            'warning#period' => PlanActivationReplayGuardTest::PERIOD_ENDED_LOG,
        ];

        foreach ($lines as $key => $line) {
            $level = explode('#', $key)[0];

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
                $provider . ': the guard emitted its ' . $level . ' line for a reference it has '
                . 'never seen.'
            );
        }
    }

    private function recordSpentReference(string $paymentType, string $reference, int $planId, int $userId): PlanOrder
    {
        if ($paymentType === 'CinetPay') {
            // It takes the plan from the purchase that was written down, and a spent payment has a spent purchase.
            PlanPurchaseIntent::create([
                'provider' => 'CinetPay', 'reference' => $reference, 'user_id' => $userId, 'plan_id' => $planId,
                'expected_amount' => '499', 'currency' => 'USD',
            ]);
            PlanPurchaseIntent::consumeForPlanBinding('CinetPay', $reference, $userId, $reference);
        }

        return PlanOrder::create([
            'order_id' => 'SPENT-' . uniqid(),
            'name' => 'Earlier buyer',
            'card_number' => '',
            'card_exp_month' => '',
            'card_exp_year' => '',
            'plan_name' => 'Paid Plan',
            'plan_id' => $planId,
            'price' => '499',
            'price_currency' => 'USD',
            'payment_type' => $paymentType,
            'payment_status' => 'success',
            'txn_id' => $reference,
            'receipt' => '',
            'user_id' => $userId,
        ]);
    }

    /** A plan whose period is DATED, which is the only kind the guard's period limb can measure. */
    private function datedPlan(string $price = '499')
    {
        $plan = $this->makePlan($price);
        $plan->duration = 'Month';
        $plan->save();

        return $plan;
    }

    /**
     * THE DEFECT, DRIVEN: a reference already spent on a plan order must not activate a second one.
     *
     * @dataProvider rails
     */
    public function test_a_replayed_provider_reference_writes_no_second_plan_order(string $provider): void
    {
        $this->seedRailSettings();
        $merchant = $this->makeMerchant();
        $cheap = $this->datedPlan('10');
        $dear = $this->datedPlan('499');

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($provider, $reference, $cheap->id, $merchant->id);

        $before = (int) DB::table('plan_orders')->count();

        // The DEAR plan is named against a reference already spent on the CHEAP one: a different
        // plan, so the guard's refusal arm rather than its same-buyer arm.
        $response = $this->callReturn($provider, $reference, $dear->id, $merchant);

        $response->assertRedirect(route('plan.index'));

        $this->assertSame(
            $before,
            (int) DB::table('plan_orders')->count(),
            $provider . ': a replayed provider reference wrote a second plan order.'
        );

        $this->assertNotSame($dear->id, (int) $merchant->fresh()->plan_id, $provider . ': the dear plan was given for the price of the cheap one.');

        if ($provider === 'CinetPay') {
            // It does not read the plan in the address any more, so this is the ordinary reload of the cheap purchase.
            $this->assertSame($cheap->id, (int) $merchant->fresh()->plan_id);

            return;
        }

        $this->assertTheGuardRefused($provider);
    }

    /**
     * AND THE LOOKUP IS NOT SCOPED TO THE CALLER.
     *
     * Scoping it would let a second account present a stranger's reference, find nothing, and have
     * its own plan activated on somebody else's payment. One reference, one activation, whoever
     * presents it.
     *
     * @dataProvider rails
     */
    public function test_a_reference_spent_by_another_account_is_still_refused(string $provider): void
    {
        $this->seedRailSettings();
        $firstBuyer = $this->makeMerchant();
        $attacker = $this->makeMerchant();
        $plan = $this->datedPlan('499');

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($provider, $reference, $plan->id, $firstBuyer->id);

        $before = (int) DB::table('plan_orders')->count();

        $response = $this->callReturn($provider, $reference, $plan->id, $attacker);

        $response->assertRedirect(route('plan.index'));

        $this->assertSame(
            $before,
            (int) DB::table('plan_orders')->count(),
            $provider . ': a second account activated a plan on a stranger\'s payment reference.'
        );

        $this->assertNull(
            DB::table('users')->where('id', $attacker->id)->value('plan_expire_date'),
            $provider . ': the attacker was granted a dated subscription period.'
        );

        $this->assertTheGuardRefused($provider);
    }

    /**
     * THE `J28` CASE — THE ONE THAT MADE THIS URGENT.
     * =============================================================================================
     *
     * The merchant holds the plan with time still to run. Before `J28` a replay here RESET their
     * expiry to `now() + 1 month`, costing them the remainder; since `J28`
     * `App\Support\Saas\RenewalAnchor` measures a same-plan assignment from the stored expiry when
     * it is still in the future, so the same replay ADDS a month. Repeat monthly on one payment and
     * the subscription never ends.
     *
     * TWENTY days, not 31: the paid period must still be RUNNING at the replay, and the premise
     * assertions below say so — a case that travels past the expiry measures the lapsed path and
     * cannot see the accumulation branch at all.
     *
     * IT HOLDS FOR TWO INDEPENDENT REASONS AND BOTH ARE ASSERTED. The buyer holds the plan, so the
     * guard answers success with no `assignPlan()` call; and even a future caller reaching the
     * repair arm while holding the plan is bounded, because an explicit anchor wins over a
     * preserved expiry (`RenewalAnchorPremiseTest::test_an_explicit_anchor_wins_over_a_preserved_expiry`).
     *
     * @dataProvider rails
     */
    public function test_a_replayed_reference_grants_no_time_while_the_merchants_paid_time_is_live(string $provider): void
    {
        $this->seedRailSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan('499');

        $reference = 'REF-' . strtoupper(uniqid());
        $this->recordSpentReference($provider, $reference, $plan->id, $merchant->id);

        $assigned = $merchant->assignPlan($plan->id);
        $this->assertNotEmpty(
            $assigned['is_success'] ?? null,
            'premise broken: the first activation did not take, so there is no live paid time to '
            . 'protect and this case measures nothing.'
        );

        $expiryBefore = DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');
        $this->assertNotNull($expiryBefore, 'premise broken: no dated expiry was written');

        $this->travel(20)->days();

        $this->assertFalse(
            SubscriptionLifecycle::expiryDateHasPassed($expiryBefore),
            'PREMISE BROKEN: the paid time has already lapsed at the moment of the replay, so the '
            . 'J28 accumulation branch is not live and this case no longer measures it.'
        );
        $this->assertSame(
            $plan->id,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'premise broken: the merchant no longer holds the plan, so the same-plan branch this '
            . 'case exists to probe cannot be reached.'
        );

        $response = $this->callReturn($provider, $reference, $plan->id, $merchant->fresh());

        $response->assertRedirect(route('plan.index'));

        $this->assertSame(
            $expiryBefore,
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $provider . ': A REPLAY MOVED THE EXPIRY OF A MERCHANT WHOSE PAID TIME WAS STILL LIVE. '
            . 'Under J28 a same-plan assignment with an unexpired expiry ACCUMULATES, so a replay '
            . 'reaching assignPlan() here adds a whole further month to a payment already spent — '
            . 'repeatable, and profitable in a way the pre-J28 reset never was.'
        );

        $this->assertNotSame(
            CarbonImmutable::parse($expiryBefore)->addMonths(1)->isoFormat('YYYY-MM-DD'),
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $provider . ': the expiry is exactly one accumulated period further out, which is the '
            . 'J28 branch firing on a replay.'
        );

        $this->assertTheGuardReactivated($provider);
    }

    /**
     * THE PREMISE THE WHOLE SLICE RESTS ON — MEASURED HERE RATHER THAN QUOTED FROM `J28`'s LANE.
     * =============================================================================================
     *
     * Every case above asserts that a replay moves NOTHING. That is only interesting if a replay
     * reaching `User::assignPlan()` would move something, and since 2026-12-02 it would: a
     * same-plan assignment whose stored expiry is still in the future is measured FROM that expiry,
     * so it ADDS a period. Before `J28` it was measured from `now()`, so the same call RESET the
     * expiry and the replay cost the merchant time — self-harming, and the reason `GAP-440` could
     * sit open as a structural finding for a day.
     *
     * **WHY A PREMISE CASE AND NOT A CITATION.** A negative result ("nothing moved") decays the
     * moment the premise behind it changes, and this one changed under the rails without any of
     * their files being touched. `SubscriptionRenewalTest` and `RenewalAnchorPremiseTest` pin the
     * policy; this pins the one fact THIS file's negatives depend on, so if `J28` is ever revised
     * the file says so here instead of all six cases quietly becoming tautologies.
     *
     * **WHAT IS AND IS NOT MEASURED, STATED SO THE SLICE IS NOT OVER-READ.** This drives
     * `assignPlan()` DIRECTLY. The composition — a replayed return reaching that call — cannot be
     * driven end to end on any of the three rails in this container: CinetPay opens a raw `curl`
     * handle, Xendit calls a vendor SDK static, and Khalti (the one that CAN be doubled) truncates
     * on the unguarded `PlanCoupon::whereRaw('BINARY `code` = ?')` before `assignPlan()` is
     * reached, which `GAP-440` records. So the chain is: this case plus each handler's own
     * `assignPlan($plan->id)` on its success path establish the HAZARD, and the six cases above
     * establish that the guard stops the replay before the success path. Saying which half is
     * driven is the point.
     */
    public function test_the_premise_a_same_plan_assignment_with_live_time_adds_a_period(): void
    {
        $this->seedRailSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan('499');

        $first = $merchant->assignPlan($plan->id);
        $this->assertNotEmpty($first['is_success'] ?? null, 'premise: the first assignment took');

        $expiryAfterFirst = (string) DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');
        $this->assertNotSame('', $expiryAfterFirst, 'premise: a dated plan wrote a dated expiry');

        // Ten days in, with the paid period still running — the only state J28's accumulation
        // branch applies in, and the state a merchant replaying their own return URL is in.
        $this->travel(10)->days();

        $this->assertFalse(
            SubscriptionLifecycle::expiryDateHasPassed($expiryAfterFirst),
            'premise: the first period must still be running, or this measures the lapsed path'
        );

        /*
         * THE REQUEST BOUNDARY, AND WITHOUT IT THIS CASE MEASURES THE WRONG GUARD.
         *
         * `App\Support\Saas\GrantedPeriodLedger` is bound with `$this->app->scoped()` and keys on
         * the exact `(subject, plan) => expiry` value THIS SCOPE wrote. The grant above wrote one,
         * and a PHPUnit test method is a single scope -- Laravel's HTTP kernel does not forget
         * scoped instances between two requests of one test method, only Octane and the queue
         * worker do. So without this call the second grant reads back precisely what the first
         * wrote, the no-double-period guard fires, and `RenewalAnchor` falls back to `now()`: the
         * case then measures that guard rather than `J28`'s accumulation, and reads as though the
         * owner ruling had regressed. In production the two grants are separate requests with a
         * fresh ledger. This is the call the queue worker makes between jobs.
         */
        app()->forgetScopedInstances();

        $second = $merchant->fresh()->assignPlan($plan->id);
        $this->assertNotEmpty($second['is_success'] ?? null, 'premise: the second assignment took');

        $expiryAfterSecond = (string) DB::table('users')->where('id', $merchant->id)->value('plan_expire_date');

        $this->assertSame(
            CarbonImmutable::parse($expiryAfterFirst)->addMonths(1)->isoFormat('YYYY-MM-DD'),
            $expiryAfterSecond,
            'THE PREMISE OF THIS WHOLE FILE HAS CHANGED. A same-plan assignment with live paid '
            . 'time no longer ACCUMULATES, so a replay reaching assignPlan() would no longer be '
            . 'profitable and the six cases above have become weaker statements than they read as. '
            . 'Re-read J28 (App\\Support\\Saas\\RenewalAnchor) before touching anything here.'
        );

        /*
         * `Carbon::now()` AND NOT `CarbonImmutable::now()`, AND THIS IS NOT A STYLE CHOICE.
         *
         * `Carbon\Traits\Test` declares `protected static $testNow;` INSIDE THE TRAIT, so `Carbon`
         * and `CarbonImmutable` each hold their own. Laravel's `travelTo()` calls
         * `Carbon::setTestNow()` only, so after `$this->travel(10)->days()` above,
         * `CarbonImmutable::now()` is still reading the WALL CLOCK. The first form of this
         * assertion used it and therefore compared against T0 + 1 month rather than against
         * T0 + 10 days + 1 month -- it would have passed under the pre-J28 reset, which is the
         * behaviour it claims to exclude. CLAUDE.md records the same trap, and `assignPlan()` reads
         * `Carbon::now()`, so that is the clock to compare against.
         *
         * `CarbonImmutable::parse(...)` above is unaffected: it parses a fixed string and calls no
         * `now()` at all.
         */
        $this->assertNotSame(
            Carbon::now()->addMonths(1)->isoFormat('YYYY-MM-DD'),
            $expiryAfterSecond,
            'the second assignment measured from TODAY, which is the pre-J28 reset. That is the '
            . 'behaviour under which a replay COST the merchant time rather than gaining them any, '
            . 'and it is the reason this surface was tolerable before 2026-12-02.'
        );
    }

    /**
     * AND A LAPSED BUYER CANNOT RENEW ON A SPENT REFERENCE.
     *
     * The login downgrade moves `users.plan_id` off a lapsed plan by itself, so *"does the buyer
     * hold the plan"* cannot tell *never landed* from *landed and expired*. The guard's second limb
     * reads the recorded order's own `created_at`: a period that has elapsed is refused outright
     * with `PERIOD_ENDED_LOG`, which is a DIFFERENT message from the replay refusal precisely so a
     * test can tell the two apart.
     *
     * @dataProvider rails
     */
    public function test_a_lapsed_buyer_cannot_renew_on_a_reference_whose_period_has_ended(string $provider): void
    {
        $this->seedRailSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan('499');

        $reference = 'REF-' . strtoupper(uniqid());
        $order = $this->recordSpentReference($provider, $reference, $plan->id, $merchant->id);

        // The payment was recorded 70 days ago, so the month it bought is long gone.
        DB::table('plan_orders')->where('id', $order->id)->update([
            'created_at' => Carbon::now()->subDays(70)->toDateTimeString(),
        ]);

        // The merchant does NOT hold the plan: exactly the state the login downgrade manufactures.
        $this->assertNull(
            DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'premise broken: the merchant already holds a plan, so the repair arm is not reached.'
        );

        $response = $this->callReturn($provider, $reference, $plan->id, $merchant);

        $response->assertRedirect(route('plan.index'));

        $this->assertNull(
            DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            $provider . ': a reference whose paid period has elapsed granted a fresh period. That '
            . 'is a free renewal, repeatable once per login for ever on one payment.'
        );

        $this->assertNotSame(
            $plan->id,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            $provider . ': the entitlement was re-granted on an elapsed payment.'
        );

        $this->assertTheGuardRefusedAnEndedPeriod($provider);
    }

    /**
     * THE POSITIVE CONTROL. Without it every case above is satisfied by a handler that refuses
     * everything — and on a payment return, refusing a merchant who really paid is as much a defect
     * as admitting a replay.
     *
     * With no prior row the guard must not fire. What happens next is the outbound provider call,
     * so the measurement is that the handler got PAST the guard and into its own failure handling
     * — never that it activated a plan.
     *
     * **THIS SENTENCE USED TO READ "which cannot succeed from this container" AND THAT WAS FALSE.**
     * The container has egress (CLAUDE.md §3), and this case really did POST to
     * `api-checkout.cinetpay.com`, `khalti.com` and `api.xendit.co` on every run of the required
     * gate, each with a fabricated credential. `doubleTheRailsTransport()` is what makes the
     * sentence true, and it answers "not paid" precisely so that what this case measures is
     * unchanged.
     *
     * @dataProvider rails
     */
    public function test_a_first_arrival_is_not_refused_by_the_guard(string $provider): void
    {
        $this->seedRailSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan('499');

        /*
         * BOUND BEFORE THE REQUEST, AND THIS CALL IS WHAT MAKES THE DOCBLOCK ABOVE TRUE.
         *
         * `doubleTheRailsTransport()` was WRITTEN AND NEVER CALLED on the branch this was
         * recovered from, so the sentence *"`doubleTheRailsTransport()` is what makes the sentence
         * true"* was false in the only way that matters: measured 2026-12-05 on the recovered tree,
         * this case still opened `https://khalti.com/api/v2/payment/verify/`
         * (`app/Khalti/Khalti.php:37`) on every run and the CinetPay arm never reached its own
         * post-verification branch. A private helper nobody invokes is indistinguishable from a
         * comment -- the shim refused the packet, so nothing left the container, but the attempt
         * is the defect and `Tests\Support\Security\StrayOutboundCall` is what said so.
         */
        $this->doubleTheRailsTransport($provider);

        $this->callReturn($provider, 'REF-' . strtoupper(uniqid()), $plan->id, $merchant);

        $this->assertNotSame(
            'Plan activated Successfully.',
            session('success'),
            $provider . ': a FIRST arrival was answered with the already-activated success, so the '
            . 'guard is firing on a reference it has never seen.'
        );

        $this->assertNotSame(
            'Your Plan is expired.',
            session('error'),
            $provider . ': a FIRST arrival was refused as an elapsed period.'
        );

        $this->assertTheGuardStayedSilent($provider);

        /*
         * THE POSITIVE HALF, AND IT IS ONLY ASSERTABLE NOW THAT THE TRANSPORT IS DOUBLED.
         *
         * Everything above is a negative: three things that did NOT happen, all of which are also
         * satisfied by a handler that raised before the guard, or by one that 500'd at the
         * outbound call -- which is what the CinetPay arm really did, every run, after a 45-second
         * timeout or a live answer from CinetPay. With the provider's answer in hand the arm can
         * name the branch it landed in, which is the one signal that says the handler passed the
         * guard AND ran its own verification logic.
         *
         * CINETPAY ONLY, because the three rails do not share a refusal: Khalti's lands in
         * `GuardsGatewayReturn`'s wording and Xendit's `Invoke::retrieve()` has no `catch` above
         * it at all, so there is no common flash to assert and a shared one would be a lie about
         * two of the three. `Transaction Unsuccesfull` (the handler's own spelling) is reachable
         * only after `getPaymentStatus()` has answered.
         */
        if ($provider === 'CinetPay') {
            $this->assertSame(
                'Transaction Unsuccesfull',
                session('error'),
                'CinetPay: the handler did not land in its own post-verification branch, so this '
                . 'case is asserting three absences about a request that never got that far. '
                . 'Before the verification was moved behind a container seam this was not '
                . 'observable at all -- the arm reached CinetPay itself.'
            );
        }
    }

    /**
     * END TO END ON THE ONE RAIL WHOSE PROVIDER CAN BE DOUBLED — AND IT IS THE CASE THAT PROVES
     * THE GUARD IS NOT DECORATIVE.
     * =============================================================================================
     *
     * Every case above seeds the prior `plan_orders` row by hand, so none of them can tell whether
     * a REAL first purchase records the reference the guard looks up. That is exactly how the Tap
     * guard once measured green while `txn_id` was back at `''` — the guard was keyed on a value
     * the handler never stored.
     *
     * `KhaltiPaymnetController` resolves its provider from the container (`app(Khalti::class)`),
     * which is the only one of the three that can be doubled: CinetPay opens a raw `curl` handle
     * inside the controller and Xendit calls a vendor SDK static. So this rail carries the
     * behavioural evidence for all three, and the STRUCTURAL evidence for all three is
     * `PlanActivationReplayGuardTest::test_each_guarded_handler_records_the_very_reference_it_keys_on`,
     * whose handler set is derived from every file that calls the guard.
     *
     * -------------------------------------------------------------------------------------------
     * WHAT THE FIRST ARRIVAL ACTUALLY DOES ON SQLITE, AND IT IS NOT A DEFECT OF THIS TEST
     * -------------------------------------------------------------------------------------------
     *
     * `planGetKhaltiStatus()` writes the plan order and then runs
     * `PlanCoupon::whereRaw('BINARY `code` = ?')` **unguarded** — not behind any
     * `if ($request->coupon_code)` — before it reaches `assignPlan()`. `BINARY` is MySQL syntax;
     * SQLite answers `near "`code`": syntax error`; this method has no `catch`. So the order row
     * lands, the entitlement never does, and the request is a 500. `GAP-440` records exactly this
     * artefact and counts 61 such predicates across `app/`.
     *
     * **THAT IS NOT A LIMITATION HERE — IT IS THE STRANDED-BUYER STATE THE REPAIR ARM EXISTS FOR,
     * ARRIVING FOR FREE.** A `plan_orders` row with no entitlement behind it is precisely what the
     * guard's `! $ssAlreadyHoldsIt` branch is written to remedy, and this case therefore measures
     * the one thing no hand-seeded case can: a real purchase, a real recorded reference, and a
     * replay that repairs it **anchored at the payment** rather than at the replay. The expiry
     * half for a merchant who DOES hold the plan is measured by
     * `test_a_replayed_reference_grants_no_time_while_the_merchants_paid_time_is_live` above.
     */
    public function test_a_real_khalti_purchase_records_the_reference_and_the_replay_repairs_it_at_the_payment(): void
    {
        $this->seedRailSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan('499');

        $token = 'KHALTI-TOKEN-' . strtoupper(uniqid());

        $this->app->instance(Khalti::class, new class extends Khalti
        {
            public function verifyPayment($secret, $token, $amount)
            {
                // What the real class returns on a confirmed capture: HTTP 200 and the amount it
                // was asked about, which `verifyKhaltiCapture()` requires to answer `verified`.
                return ['status_code' => 200, 'data' => ['amount' => $amount]];
            }
        });

        $this->callReturn('Khalti', $token, $plan->id, $merchant);

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->count(),
            'premise broken: the doubled first purchase did not write exactly one plan order, so '
            . 'the replay below is not a replay of anything.'
        );

        $this->assertSame(
            $token,
            (string) DB::table('plan_orders')->value('txn_id'),
            'THE HANDLER DID NOT RECORD THE REFERENCE THE GUARD KEYS ON, so the guard looks up a '
            . 'value that is not in the table and protects nothing. This is the Tap defect: '
            . '`$order->txn_id = time()` overwritten by `$order->txn_id = \'\'`.'
        );

        $this->assertSame(
            $plan->id,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'A confirmed payment gives its plan in the same request.'
        );

        // The buyer whose payment was recorded and whose plan never arrived. Until 2026-12-22 the handler's own
        // coupon query made one here, because SQLite does not run it; a failure between the two writes still can.
        $merchant->newQuery()->whereKey($merchant->id)->update(['plan_id' => null, 'plan_expire_date' => null]);

        $paidAt = (string) DB::table('plan_orders')->value('created_at');

        // Twenty days on. The period the payment bought is still RUNNING, so the repair is
        // legitimate -- and `J28`'s anchor must measure it from the PAYMENT, not from the replay.
        $this->travel(20)->days();

        $this->callReturn('Khalti', $token, $plan->id, $merchant->fresh());

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->count(),
            'the replay of a REAL purchase wrote a second plan order.'
        );

        $this->assertTheGuardReactivated('Khalti');

        $this->assertSame(
            $plan->id,
            (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'the repair did not land: a buyer who really paid and whose entitlement never arrived '
            . 'must still be remedied. Refusing too much is as much a defect as refusing too '
            . 'little, and on a payment return it means a merchant who paid gets nothing.'
        );

        $this->assertSame(
            CarbonImmutable::parse($paidAt)->addMonths(1)->isoFormat('YYYY-MM-DD'),
            (string) DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            'the repair granted a period measured from the REPLAY rather than from the payment. '
            . '`GAP-1193`/`J28`: the repair arm passes the recorded order\'s own `created_at` to '
            . '`assignPlan()` as an explicit anchor, so it can only ever grant LESS than today '
            . 'would. Twenty days of the month the merchant paid for have already elapsed and the '
            . 'grant must reflect that.'
        );

        // `Carbon::now()`, not `CarbonImmutable::now()`: the two classes keep separate test-now
        // stores and `travel()` moves only Carbon's, so CarbonImmutable would read the wall clock
        // here and this assertion would compare against the wrong instant. See the note in
        // test_the_premise_a_same_plan_assignment_with_live_time_adds_a_period().
        $this->assertNotSame(
            Carbon::now()->addMonths(1)->isoFormat('YYYY-MM-DD'),
            (string) DB::table('users')->where('id', $merchant->id)->value('plan_expire_date'),
            'the repair granted a FRESH month from the replay, which is the free renewal '
            . '`GAP-1180` closed.'
        );
    }
}
