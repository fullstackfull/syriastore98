<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\PaystackPaymentController;
use App\Models\Plan;
use App\Models\User;
use App\Support\Saas\SubscriptionLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ScansPhpMethods;

/**
 * `GAP-442` — THE FIFTH RAIL. ONE PAYSTACK PLAN PAYMENT RENEWED A SUBSCRIPTION FOR EVER.
 * =================================================================================================
 *
 * **THE DEFECT.** `GAP-1180` closed *"one plan payment renews a subscription for ever"* on the four
 * live rails by putting the two tests into
 * `GuardsPlanActivation::refusePlanActivationReplay()` — `$alreadyHoldsIt`, then the
 * `App\Support\Saas\PaidPeriod` gate. `PaystackPaymentController::getPaymentStatus()` held **its
 * own private copy of the same arm** and was not touched: `if ($paystackSameBuyer &&
 * $paystackSamePlan)` called `$user->assignPlan($plan->id)` **unconditionally** and answered
 * *"Plan activated Successfully."* So the rail that had the guard FIRST — Paystack built the locale
 * sweep the trait later generalised, under `D-12`/`F87` — was the last one still carrying the
 * defect, which is the hazard a second copy of a control exists to produce.
 *
 * **IT WAS ALREADY MEASURED IN THIS REPOSITORY, FIVE WEEKS BEFORE IT WAS FIXED.**
 * `docs/development/phase-2/E14-GATEWAY-MATRIX-2026-10-31.md`, the `PaystackPaymentController`
 * section, *Existing replay protection*, defect 1: *"FREE UNBOUNDED RENEWAL. Same buyer + same
 * plan -> re-runs `assignPlan($plan->id)` and returns `Plan activated Successfully.`. MEASURED:
 * `plan_expire_date` '2020-01-01' -> '2026-12-01' … and again to '2026-12-01' on a second call from
 * a re-expired state, with 0 new `plan_orders` rows."* `GAP-1180`'s own row CITES that measurement
 * and then recorded its next action as *"DONE for the four live rails"*. Nothing connected the
 * citation to the rail it was measured on. This file is what stops that happening again.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH HALF IS DRIVEN, AND WHICH IS NOT. READ THIS BEFORE TRUSTING A PASS.
 * -------------------------------------------------------------------------------------------------
 *
 * `getPaymentStatus()` reaches Paystack with a raw `curl_init()` against a hardcoded
 * `https://api.paystack.co/transaction/verify/...` and the platform's own secret. There is nothing
 * for `Http::fake()` to intercept and no Paystack account is reachable from here, so **the ACCEPT
 * path of the handler cannot be driven at all** — every HTTP drive refuses at the curl. The replay
 * arm sits *inside* `if ($paystackAccepted)`, deliberately (see the handler's own note), so it is
 * downstream of a call this container cannot make.
 *
 * That leaves three instruments, and all three are used rather than one:
 *
 *   1. **THE GUARD'S DECISION IS DRIVEN** — `refusePlanActivationReplay()` is invoked on a real
 *      `PaystackPaymentController` instance, with the canonical `payment_type` the handler passes,
 *      against real `plan_orders`, `plans` and `users` rows, and the money columns are read RAW.
 *      This is a measurement, not a reading: the expiry either moved or it did not.
 *   2. **THE HANDLER'S WIRING IS PINNED IN ITS SOURCE** — comment-stripped and scoped to the one
 *      method, through the shared `ScansPhpMethods` scanner. The decisive assertion is a COUNT:
 *      `getPaymentStatus()` may contain exactly ONE `assignPlan(` call, the first-purchase one.
 *      The defect was literally a second one, so re-introducing it fails here. A source pin is the
 *      strongest instrument available for an undrivable branch, and `PaystackPlanActivationTest`
 *      makes the same argument for the `F87` gate two branches above.
 *   3. **THE HANDLER IS PROVED REACHABLE BY AN ANSWER ONLY IT CAN GIVE** — not by a status code,
 *      and not by reasoning about the middleware stack. `test_the_handler_is_reached_by_a_merchant`
 *      drives the real route with a plan id that names no row, which `getPaymentStatus()` resolves
 *      and refuses with `Plan is deleted.` **above the `try` block that holds the curl**, and
 *      asserts that answer. A 302 from `['auth','xss','setlocate','verified']` and a 302 from the
 *      handler's own arm are the same status and opposite facts. It is deliberately a drive that
 *      cannot reach Paystack: `curl_exec()` DOES have egress in this container through
 *      `https_proxy` (measured 2026-12-02, contradicting `E14`), so a drive that carries into the
 *      verification sends a probe and a bearer header to a third party on every run. The case's own
 *      docblock has that measurement.
 *
 * **WHAT IS NOT CLAIMED.** That money moved, that Paystack was asked anything, or that the arm
 * fires in production. Limbs 2 and 3 together say the call is in the method and the method is
 * reached; limb 1 says what the call then decides.
 *
 * **WHY THE GUARD STAYS BELOW THE VERIFICATION HERE**, against the trait's own advice to call it
 * first. Two reasons, both specific to this rail. (a) A Paystack transaction that is later
 * `reversed` or refunded is still a recorded row: re-verifying on every replay is what refuses a
 * replay of a refunded payment, and moving the guard above the curl would answer from the row
 * instead. (b) Answering a recorded reference without an outbound call and an unrecorded one with
 * one is a timing distinguisher on a reference that is a route parameter — the enumeration oracle
 * `E14` records as closed here. The cost is limb 1 above instead of an HTTP drive, and it is stated
 * rather than traded silently.
 */
class PaystackPlanReplayRenewalTest extends PlanPaymentTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    /**
     * THE REASONS, NOT THE STATUSES. Every answer out of the replay arm is a 302 to `plan.index`,
     * so a status code cannot tell a grant from a refusal — and a failed outbound call produces the
     * same 302 as well. These are the signals nothing else in the request can emit, and they are
     * the trait's, which is itself part of the claim: Paystack now refuses through the shared guard
     * rather than through a private copy that could drift from it.
     */
    private const PERIOD_ENDED_LOG = 'Plan activation not re-run: the period this payment bought has already ended.';
    private const REFUSAL_LOG = 'Plan activation refused: this provider reference has already activated a plan.';
    private const REACTIVATION_LOG = 'Plan activation re-run for an already-recorded reference from the same buyer.';

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    /** A plan that grants a DATED period. `makePlan()`'s own `Monthly` is `UNDETERMINED`. */
    private function datedPlan(string $price = '499'): Plan
    {
        $plan = $this->makePlan($price);
        $plan->duration = 'Month';
        $plan->save();

        return $plan;
    }

    /** The free plan the login downgrade moves a lapsed merchant onto, shaped as production's is. */
    private function freePlan(): Plan
    {
        $free = $this->makePlan('0');
        $free->duration = 'Unlimited';
        $free->trial_days = null;
        $free->save();

        return $free;
    }

    /**
     * A settled Paystack plan purchase, recorded exactly as `getPaymentStatus()` records one:
     * `txn_id` is the provider reference and `payment_type` the canonical literal.
     */
    private function recordSettledPaystackPurchase(string $reference, int $planId, int $userId, ?string $spelling = null): void
    {
        DB::table('plan_orders')->insert([
            'order_id'       => 'SPENT-' . uniqid(),
            'name'           => 'Earlier buyer',
            'card_number'    => '',
            'card_exp_month' => '',
            'card_exp_year'  => '',
            'plan_name'      => 'Paid Plan',
            'plan_id'        => $planId,
            'price'          => '499',
            'price_currency' => 'USD',
            'payment_type'   => $spelling ?? PaystackPaymentController::PAYMENT_TYPE,
            'payment_status' => 'success',
            'txn_id'         => $reference,
            'receipt'        => '',
            'user_id'        => $userId,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    /**
     * ASK **THIS CONTROLLER'S** REPLAY DECISION WHAT IT ANSWERS.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * THE FIRST FORM OF THIS HELPER INVOKED THE TRAIT METHOD DIRECTLY, AND SIX CASES BELOW THEN
     * PASSED AGAINST THE LIVE DEFECT — 7 passed, 1 failed, on the unfixed controller.
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * `GuardsPlanActivation::refusePlanActivationReplay()` was ALREADY correct: `GAP-1180` fixed it
     * for Cashfree, Mollie, Tap and Paytm. Paystack's defect was that its handler never called it
     * and carried a private copy instead. So a test that reaches for the trait measures the fix
     * that was already there and says nothing about this rail — the project's own wrong-reason
     * list, arrived at from a new direction: not a route that was never reached, but the right
     * question asked of the wrong object.
     *
     * The helper therefore resolves `PaystackPaymentController::paystackReplayAnswer()` — the
     * controller's OWN decision — so reverting this change makes every case below red rather than
     * one. It is `private`, and the accept path of `getPaymentStatus()` cannot be driven in this
     * container (see the class docblock), so it is reached by reflection: the same seam
     * `PaystackPlanActivationTest::test_the_replay_guard_covers_every_locale_spelling` already
     * uses, and the same reason `paystackVerificationOutcome()` was extracted under `D-12`.
     *
     * WHAT THIS STILL DOES NOT PROVE, stated rather than left to be found: that `getPaymentStatus()`
     * asks this method. Re-inlining the old arm in the handler while leaving this one present would
     * pass here. `test_the_handler_routes_its_replay_arm_through_the_shared_guard` is the instrument
     * for that half, and its `assignPlan(` COUNT is what makes it one.
     *
     * @return mixed the redirect the handler would return, or null to carry on
     */
    private function askTheReplayGuard(string $reference, ?Plan $plan, User $user)
    {
        $controller = new PaystackPaymentController();

        $this->assertTrue(
            method_exists($controller, 'paystackReplayAnswer'),
            'PaystackPaymentController::paystackReplayAnswer() is gone. The replay decision for '
            . 'this rail is no longer a drivable seam, so every behavioural case in this file is '
            . 'measuring nothing — which is how this defect survived the very change that closed '
            . 'it on four sibling rails.'
        );

        $method = new \ReflectionMethod($controller, 'paystackReplayAnswer');
        $method->setAccessible(true);

        return $method->invoke($controller, $reference, $plan, $user);
    }

    private function rawExpiry(int $userId): ?string
    {
        /* RAW. `User` is `Cachable`, so an Eloquent read can serve the instance the guard mutated
           rather than the row, and that has produced a false reading in this project before. */
        $value = DB::table('users')->where('id', $userId)->value('plan_expire_date');

        return $value === null ? null : (string) $value;
    }

    /**
     * THE REFUSAL IS ASSERTED BY ITS REASON, AND THE REASON'S EXPLANATION MUST SURVIVE A FAILURE.
     *
     * Mockery's own message names the expectation that was not met and nothing about why it
     * matters, so `$why` is re-thrown with it. The first form of this helper put `$why` on an
     * `assertTrue(true, ...)` underneath, which made it unreachable on exactly the run where
     * somebody needs it: a message that only prints when the test passes.
     */
    private function assertLogged(string $message, string $why): void
    {
        try {
            Log::shouldHaveReceived('warning')
                ->withArgs(fn ($logged, $context = []) => $logged === $message)
                ->atLeast()->once();
        } catch (\Throwable $notLogged) {
            $this->fail(
                'The refusal was not logged as "' . $message . '". ' . $why
                . ' (Mockery: ' . $notLogged->getMessage() . ')'
            );
        }

        /* So a met expectation still counts as an assertion for this case. */
        $this->assertTrue(true);
    }

    /**
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE DEFECT, DRIVEN. A LAPSED MERCHANT CANNOT RENEW ON A SPENT PAYSTACK REFERENCE.
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * The production path, in order: a merchant buys plan X with a genuine Paystack payment; a
     * month later the period lapses; their next login runs
     * `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()` and `assignPlan(1)`, so
     * `users.plan_id` is the free plan **by itself**; re-opening their own old return URL used to
     * find the recorded row, read `same buyer, same plan`, and re-run `assignPlan()` — writing
     * `plan_expire_date` a month out from the REPLAY. Repeatable for ever on one payment, with no
     * second `plan_orders` row, so nothing already in place could see it.
     */
    #[Test]
    public function test_a_lapsed_merchant_cannot_renew_on_a_spent_paystack_reference(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paystack_secret_key' => 'sk_test_not_a_real_key']);

        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan();
        $free = $this->freePlan();

        $reference = 'pay_ref_id' . mt_rand(100000, 999999);
        $this->recordSettledPaystackPurchase($reference, $plan->id, $merchant->id);

        /* The entitlement landed, legitimately, when the order was recorded. */
        $assigned = $merchant->assignPlan($plan->id);
        $this->assertNotEmpty($assigned['is_success'] ?? null,
            'premise broken: the first activation did not take, so there is no paid period to lapse');
        $this->assertNotNull($this->rawExpiry($merchant->id),
            'premise broken: no expiry was written, so there is no paid period for a replay to '
            . 'exceed and this case would pass against any guard at all');

        /* The period lapses, and the login downgrade moves them off the plan. */
        $this->travel(40)->days();

        $this->assertTrue(
            SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade($merchant->fresh()),
            'premise broken: the lifecycle does not call this subscription lapsed, so the login '
            . 'downgrade that manufactures the attacked state would never run'
        );

        $merchant->fresh()->assignPlan($free->id);

        /* THE PRINCIPAL IS RE-READ. `$merchant` still holds the pre-downgrade `plan_id` in memory,
           and passing that instance makes `$alreadyHoldsIt` true — the guard then holds for the
           wrong reason and every money assertion below passes against the defect. Measured on the
           four-rail fix before this one. */
        $acting = $merchant->fresh();

        $this->assertNotSame((int) $plan->id, (int) $acting->plan_id,
            'premise broken: the principal still holds the purchased plan, so this case would '
            . 'measure the fixture rather than the guard');

        $expiryBefore = $this->rawExpiry($merchant->id);
        $planIdBefore = (int) $acting->plan_id;
        $ordersBefore = (int) DB::table('plan_orders')->count();

        $answer = $this->askTheReplayGuard($reference, $plan, $acting);

        $this->assertNotNull($answer,
            'the guard let the replay fall through to the first-purchase path, which writes a '
            . 'SECOND plan order and activates the plan again');

        $this->assertSame(
            $expiryBefore,
            $this->rawExpiry($merchant->id),
            'FREE UNBOUNDED RENEWAL IS LIVE ON PAYSTACK. Re-presenting a spent reference after the '
            . 'paid period ended granted a fresh one: assignPlan() recomputes plan_expire_date from '
            . 'Carbon::now(), so a lapsed merchant who re-opens their own old return URL keeps a '
            . 'paid plan alive for ever on a single payment.'
        );

        $this->assertSame($planIdBefore, (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'the replay moved the entitlement onto the purchased plan again');

        $this->assertSame($ordersBefore, (int) DB::table('plan_orders')->count(),
            'the replay wrote a second plan order');

        $this->assertLogged(self::PERIOD_ENDED_LOG,
            'the refusal is keyed on its REASON. Both answers out of this arm are a 302 to '
            . 'plan.index, so the status cannot tell a grant from a refusal.');
    }

    /**
     * THE OTHER HALF OF THE SAME GATE: a merchant who already holds the plan is answered with the
     * success they earned and NOTHING is written. `$alreadyHoldsIt` is resolved first, so this case
     * never reaches the period arithmetic — which is what makes the expired wording true wherever
     * it is reached.
     */
    #[Test]
    public function test_a_merchant_who_already_holds_the_plan_does_not_have_the_expiry_extended(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paystack_secret_key' => 'sk_test_not_a_real_key']);

        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan();

        $reference = 'pay_ref_id' . mt_rand(100000, 999999);
        $this->recordSettledPaystackPurchase($reference, $plan->id, $merchant->id);

        $merchant->assignPlan($plan->id);
        $this->travel(5)->days();

        $acting = $merchant->fresh();
        $this->assertSame((int) $plan->id, (int) $acting->plan_id,
            'premise broken: the merchant does not hold the purchased plan, so this case would be '
            . 'measuring the period gate instead');

        $expiryBefore = $this->rawExpiry($merchant->id);
        $this->assertNotNull($expiryBefore, 'premise broken: no expiry to extend');

        $answer = $this->askTheReplayGuard($reference, $plan, $acting);

        $this->assertNotNull($answer, 'the replay was not answered by the guard at all');

        $this->assertSame($expiryBefore, $this->rawExpiry($merchant->id),
            'A MERCHANT HOLDING THE PLAN HAD THEIR EXPIRY EXTENDED BY A REPLAY. assignPlan() '
            . 'recomputes it from now, so re-presenting the reference once a period keeps the plan '
            . 'alive for ever.');
    }

    /**
     * THE CONTROL THAT STOPS THE TWO CASES ABOVE PASSING BY REFUSING EVERYTHING.
     *
     * A repair inside the paid period must still land: a merchant whose entitlement genuinely did
     * not land — the `PlanOrder` row is written BEFORE `assignPlan()`, so anything that kills the
     * request between them leaves a row and no entitlement — is why this arm re-runs the activation
     * rather than merely claiming it happened. Without this case, a guard that answered
     * `Your Plan is expired.` to every replay would be green above and would have stranded every
     * real payer whose activation half-finished.
     */
    #[Test]
    public function test_a_repair_inside_the_paid_period_still_lands(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paystack_secret_key' => 'sk_test_not_a_real_key']);

        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan();

        $reference = 'pay_ref_id' . mt_rand(100000, 999999);
        $this->recordSettledPaystackPurchase($reference, $plan->id, $merchant->id);

        /* The row landed; the entitlement did not. */
        $this->assertNull($this->rawExpiry($merchant->id), 'premise: no entitlement yet');
        $this->assertNotSame((int) $plan->id, (int) $merchant->fresh()->plan_id,
            'premise: the merchant does not hold the plan, so a repair is the correct answer');

        $this->travel(3)->days();

        $answer = $this->askTheReplayGuard($reference, $plan, $merchant->fresh());

        $this->assertNotNull($answer, 'the guard did not answer the replay');

        $this->assertSame((int) $plan->id, (int) DB::table('users')->where('id', $merchant->id)->value('plan_id'),
            'THE REPAIR DID NOT LAND. A buyer whose PlanOrder row was written and whose '
            . 'assignPlan() never ran is stranded: every retry is told the plan was activated '
            . 'while it never was.');

        $this->assertNotNull($this->rawExpiry($merchant->id), 'the repair wrote no expiry');

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($logged, $context = []) => $logged === self::REACTIVATION_LOG)
            ->atLeast()->once();
    }

    /**
     * A STRANGER PRESENTING SOMEONE ELSE'S REFERENCE IS REFUSED, AND SO IS THE SAME BUYER NAMING A
     * DEARER PLAN. The lookup is deliberately NOT scoped to the caller — scoping it would let a
     * second account find nothing and activate its own plan on a stranger's payment — so only the
     * ANSWER depends on who asks, and the answer must not congratulate them.
     */
    #[Test]
    public function test_a_reference_already_spent_against_another_buyer_or_plan_is_refused(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paystack_secret_key' => 'sk_test_not_a_real_key']);

        $buyer = $this->makeMerchant();
        $stranger = $this->makeMerchant();
        $cheap = $this->datedPlan('10');
        $dear = $this->datedPlan('499');

        $reference = 'pay_ref_id' . mt_rand(100000, 999999);
        $this->recordSettledPaystackPurchase($reference, $cheap->id, $buyer->id);

        /* A stranger, same plan. */
        $strangerPlanBefore = (int) $stranger->fresh()->plan_id;
        $answer = $this->askTheReplayGuard($reference, $cheap, $stranger->fresh());

        $this->assertNotNull($answer, 'a stranger replaying a recorded reference was not refused');
        $this->assertSame($strangerPlanBefore, (int) DB::table('users')->where('id', $stranger->id)->value('plan_id'),
            'A STRANGER ACTIVATED THEIR OWN PLAN ON SOMEBODY ELSE\'S PAYSTACK PAYMENT.');
        $this->assertNull($this->rawExpiry($stranger->id), 'the stranger was granted an expiry');

        /* The buyer, naming the dearer plan: a substitution attempt, not a retry. */
        $answer = $this->askTheReplayGuard($reference, $dear, $buyer->fresh());

        $this->assertNotNull($answer, 'the substitution was not refused');
        $this->assertNotSame((int) $dear->id, (int) DB::table('users')->where('id', $buyer->id)->value('plan_id'),
            'ONE PAID REFERENCE BOUGHT A DEARER PLAN. The plan id is a route parameter the plans '
            . 'page prints for every card.');

        $this->assertLogged(self::REFUSAL_LOG,
            'the refused replay leaves no trace, so a reference-enumeration attempt is invisible');
    }

    /**
     * AND A FIRST ARRIVAL IS NOT REFUSED. The guard must answer `null` for a reference that has
     * activated nothing, or a genuine Paystack purchase never reaches the order write — which is
     * the direction that breaks the product rather than the one that leaks money, and is exactly
     * how an over-eager guard ships.
     */
    #[Test]
    public function test_a_first_arrival_is_not_refused_by_the_guard(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paystack_secret_key' => 'sk_test_not_a_real_key']);

        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan();

        $this->assertSame(0, (int) DB::table('plan_orders')->count(), 'premise: nothing is recorded');

        $answer = $this->askTheReplayGuard('pay_ref_id' . mt_rand(100000, 999999), $plan, $merchant->fresh());

        $this->assertNull($answer,
            'the guard refused a reference that has activated nothing, so every genuine Paystack '
            . 'plan purchase is now refused');
    }

    /**
     * THE LOCALE SWEEP SURVIVES THE CONVERSION. Paystack built it — `plan_orders.payment_type` was
     * written as `__('Paystack')`, and a row written while the UI was Arabic is invisible to a
     * lookup made while the UI is English, which the CALLER chooses through the language switcher.
     * Routing the arm through the shared guard must not lose that, so a row carrying the historical
     * Arabic spelling is still found.
     */
    #[Test]
    public function test_a_row_written_under_the_historical_arabic_spelling_is_still_found(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paystack_secret_key' => 'sk_test_not_a_real_key']);

        $merchant = $this->makeMerchant();
        $plan = $this->datedPlan();

        $arabic = 'كومة الدفع';
        $this->assertNotSame(PaystackPaymentController::PAYMENT_TYPE, $arabic,
            'premise: the historical spelling really differs from the canonical one');

        $reference = 'pay_ref_id' . mt_rand(100000, 999999);
        $this->recordSettledPaystackPurchase($reference, $plan->id, $merchant->id, $arabic);

        $answer = $this->askTheReplayGuard($reference, $plan, $merchant->fresh());

        $this->assertNotNull($answer,
            'a row written while the UI was Arabic is invisible to the guard, so a merchant can '
            . 'step around it by switching the language switcher to English');
    }

    /**
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE WIRING. THE HANDLER MUST ROUTE ITS REPLAY ARM THROUGH THE SHARED GUARD.
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * The cases above prove what the guard decides. They say nothing about whether the handler asks
     * it — and the defect was precisely a handler that did not. The accept path cannot be driven
     * here, so this is a source assertion, comment-stripped and scoped to the one method through
     * the shared `ScansPhpMethods` scanner: a docblock quoting `assignPlan(` must not satisfy it,
     * and a match elsewhere in the file must not either.
     *
     * THE COUNT IS THE LOAD-BEARING HALF. `getPaymentStatus()` may contain exactly ONE
     * `assignPlan(` call — the first purchase. The defect was a SECOND one in the replay arm, so
     * re-introducing it fails here even if the guard call is left in place beside it.
     */
    #[Test]
    public function test_the_handler_routes_its_replay_arm_through_the_shared_guard(): void
    {
        $body = $this->bodyOfGetPaymentStatus();

        $this->assertStringContainsString('paystackReplayAnswer(', $body,
            'getPaymentStatus() no longer asks the replay decision at all, so Paystack is back to a '
            . 'private copy of an arm that `GAP-1180` fixed in one place for four other rails');

        /*
         * AND THE SEAM ITSELF MUST BE THE SHARED GUARD AND NOTHING ELSE. One line, delegating with
         * the canonical payment_type. A second copy of a money rule is the hazard this whole row
         * exists to record, so the delegation is pinned rather than assumed from its name.
         */
        $seam = $this->bodyOf('paystackReplayAnswer');

        $this->assertStringContainsString('refusePlanActivationReplay(', $seam,
            'the seam no longer delegates to the shared guard, so Paystack has a private copy of '
            . 'the replay arm again — which is `GAP-442` itself');
        $this->assertStringContainsString('self::PAYMENT_TYPE', $seam,
            'the guard must be keyed on the canonical, locale-independent payment_type: a row '
            . 'written while the UI was Arabic is otherwise invisible to an English-locale lookup, '
            . 'and the caller chooses the locale');
        $this->assertStringNotContainsString('assignPlan(', $seam,
            'the seam activates a plan itself rather than delegating the decision');

        $this->assertSame(
            1,
            substr_count($body, 'assignPlan('),
            'THE REPLAY ARM ACTIVATES THE PLAN AGAIN. getPaymentStatus() must hold exactly one '
            . 'assignPlan() call — the first purchase. A second one is `GAP-442`: a merchant who '
            . 'made one genuine Paystack payment re-opens their own return URL and is granted a '
            . 'fresh period, for ever, with no new plan_orders row.'
        );

        /*
         * AND THE ORDER, not merely the presence. A guard placed BELOW the activation it is meant
         * to prevent is not a guard, and both calls would be in the method either way — which is
         * the distinction a bare `assertStringContainsString` pair cannot draw. The trait's own
         * docblock asserts its anchors by order for the same reason.
         */
        $this->assertLessThan(
            strpos($body, 'assignPlan('),
            strpos($body, 'paystackReplayAnswer('),
            'the replay decision is asked AFTER the plan is activated, so it cannot prevent it'
        );
    }

    /**
     * THE HANDLER IS REACHED BY A MERCHANT — PROVED WITHOUT LETTING THE REQUEST REACH PAYSTACK.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE FIRST FORM OF THIS CASE MADE A REAL HTTPS REQUEST TO `api.paystack.co` ON EVERY RUN.
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * It drove the route with a well-formed plan id, which carries execution into
     * `if ($plan) { try { ... curl_exec($ch) ... } }` — a raw `curl_init()` against a hardcoded
     * `https://api.paystack.co/transaction/verify/{$pay_id}` with an `Authorization: Bearer` header.
     * `E14` records that *"in this container `curl_exec` returns false, so every drive lands on the
     * refusal"*, and that is **no longer true of this container**: measured 2026-12-02,
     * `https_proxy` and `HTTPS_PROXY` are both set and a PHP `curl_exec()` to a benign host
     * returned 577 bytes. So the drive was sending a probe and a fake bearer token to a third-party
     * payment provider on every run of this file, and the refusal it asserted was Paystack's own
     * 401 rather than an absent network. That is a claim about a CONTAINER, which is exactly the
     * kind `CLAUDE.md` says to re-measure rather than inherit.
     *
     * WHAT IS DRIVEN INSTEAD. `getPaymentStatus()` resolves the plan FIRST — `Plan::find()` on the
     * decrypted route segment — and its `else` arm answers
     * `redirect()->route('plan.index')->with('error', __('Plan is deleted.'))` **before the `try`
     * block that holds the curl**. So a valid `Crypt::encrypt()` of an id that names no plan row
     * enters the method, proves the middleware stack admitted a type-`admin` merchant, and exits
     * with zero outbound traffic.
     *
     * THE SIGNATURE IS THE HANDLER'S, NOT A STATUS CODE. Every middleware in
     * `['auth','xss','setlocate','verified']` answers a redirect too — to `/login`, to
     * `/email/verify`, or to the dashboard — so a bare 302 is the same status and the opposite fact.
     * A 302 to `plan.index` carrying this handler's own flash can only have come from inside it.
     *
     * WHAT IT PROVES AND WHAT IT DOES NOT: that `getPaymentStatus()` is entered, which is the
     * premise the source pins above depend on. It says nothing about the replay arm, which lives
     * downstream of the verification and cannot be reached from here at all — and that limit is why
     * this file has three instruments instead of one.
     */
    #[Test]
    public function test_the_handler_is_reached_by_a_merchant(): void
    {
        $this->seedSuperAdminCurrency('USD', ['paystack_secret_key' => 'sk_test_not_a_real_key']);

        $merchant = $this->makeMerchant();

        /* An id no plan row carries, so the handler exits above the outbound call. */
        $absentPlanId = ((int) DB::table('plans')->max('id')) + 9999;

        $this->assertSame(
            0,
            (int) DB::table('plans')->where('id', $absentPlanId)->count(),
            'premise broken: the id names a real plan, so the drive would carry on into the raw '
            . 'curl_init() and this test would make an outbound request to a payment provider'
        );

        $response = $this->actingAs($merchant)->get(
            route('plan.paystack', ['pay_id' => 'pay_ref_id404040', 'plan_id' => Crypt::encrypt($absentPlanId)])
        );

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route is gone, so every assertion in this file that depends on it is vacuous');

        $response->assertRedirect(route('plan.index'));
        $response->assertSessionHas('error', __('Plan is deleted.'));

        $this->assertSame(0, (int) DB::table('plan_orders')->count(),
            'a return that resolved no plan wrote a plan order');
        $this->assertNull($this->rawExpiry($merchant->id),
            'a return that resolved no plan granted an entitlement');
    }

    /** The comment-stripped body of `getPaymentStatus()` alone, through the shared scanner. */
    private function bodyOfGetPaymentStatus(): string
    {
        return $this->bodyOf('getPaymentStatus');
    }

    /**
     * One method's body, comment-stripped, through the SHARED scanner.
     *
     * `Tests\Support\ScansPhpMethods` rather than a local brace walk: a second copy of that walk
     * was wrong and passing in this repository (`"a{$x}b"` tokenises as `T_CURLY_OPEN`, so a walk
     * counting `$token === '{'` ends a method inside a string literal — 85 methods truncated).
     * Comment-stripped because a census that reads comments can be satisfied by prose about the
     * thing it measures, and this file's own docblocks name `assignPlan(`.
     */
    private function bodyOf(string $name): string
    {
        foreach ($this->methodsIn('app/Http/Controllers/PaystackPaymentController.php') as $method) {
            if ($method['name'] === $name) {
                return $method['body'];
            }
        }

        $this->fail('PaystackPaymentController::' . $name . '() is gone, so every pin on it is vacuous');
    }
}
