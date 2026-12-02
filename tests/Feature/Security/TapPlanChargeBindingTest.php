<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\TapPaymnetController;
use App\Models\Plan;
use App\Services\PlanPurchaseIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

/**
 * A CAPTURED TAP CHARGE BUYS THE PLAN IT PAID FOR, FOR THE MERCHANT WHO PAID, AT THE AMOUNT SENT.
 * Owner decision `J23` (`GAP-285`, `GAP-440`).
 * =================================================================================================
 *
 * THE OWNER'S WORDS, verbatim:
 *
 *   > *"Bind provider-confirmed payments to the intended plan, merchant, currency and server-owned
 *   > payable amount. Underpayments must never activate a higher entitlement. Unexpected
 *   > overpayments must be recorded and reconciled rather than silently activating an unmatched
 *   > entitlement. Use provider-correct currency precision. Do not invent an arbitrary tolerance."*
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE DEFECT, AND IT IS THE LAST THING LEFT ON THIS RAIL
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `GAP-440` closed Tap's free-activation arm (the verification sat inside `isset($request->tap_id)`)
 * and then its replay arm (the guard above the outbound call plus the recorded `txn_id`). What
 * stayed open is **substitution**, and the handler's own comment said so:
 *
 *   > *"THE CHARGE IS BOUND TO NEITHER THE PLAN NOR THE AMOUNT. `$plan` is `Plan::find($request->plan)`
 *   > — caller-named — and nothing compares the charge's amount or currency with
 *   > `serverOwnedPlanPrice()`. So a merchant who really pays for the CHEAPEST plan can present that
 *   > `CAPTURED` charge and name the DEAREST one."*
 *
 * One real payment, once, for any plan on the platform. Not a replay — the FIRST return.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE BINDING IS THE INTENT, AND THAT IS THIS REPOSITORY'S OWN ESTABLISHED ANSWER
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `PlanPurchaseIntent` already exists and already carries every field `J23` names — plan, purchaser,
 * currency, server-owned expected amount — and Cashfree, Mollie and Paytm already bind to it. The
 * reference is **the tap charge id**, for the reason Cashfree's own comment gives for using its
 * order id: *"the reference has to be the value [the provider] knows, and inventing a second
 * identifier would leave the two to drift."* Tap mints the charge before the buyer leaves, and it is
 * the value the return then asks tap about, so it is provider-attested by construction.
 *
 * **THE AMOUNT COMPARISON IS THE PART CASHFREE DECLINED, AND IT IS SAFE HERE FOR A MEASURED REASON.**
 * That rail's comment says the comparison *"does need a verified response contract, and this project
 * has none for Cashfree."* On THIS rail the outbound side is in the same file: `planPayWithTap()`
 * sends `'amount' => $price` in MAJOR units from the server's own computation, and the intent records
 * that same figure — `test_the_amount_sent_to_tap_is_the_amount_recorded_on_the_intent` asserts the
 * identity rather than assuming it, because if those two ever diverged the return would refuse every
 * genuine payment.
 *
 * **NO TOLERANCE.** The owner's ruling overruled the currency-aware tolerance my own earlier
 * recommendation had proposed. The comparison is `PlanPurchaseIntent`'s exact scaled-integer one at
 * scale 4, which represents three decimals exactly — so BHD needs no special case to be compared
 * CORRECTLY, and no epsilon exists to be tuned.
 *
 * **WHERE `J5` STOPS IT, AND WHAT HAPPENS THERE INSTEAD OF A GUESS.** If tap reports a captured
 * amount in MINOR units, the figure is `payable × 10^exponent` and the exponent is a per-currency
 * fact this repository cannot establish for this provider. Such a figure is refused as
 * `AMOUNT_SCALE_UNRESOLVED` with `J5` named in the recorded reason — not accepted, not filed as an
 * overpayment. `test_a_minor_unit_shaped_amount_is_refused_and_names_the_missing_fact` is that case.
 *
 * **AND AN ABSENT AMOUNT IS NOT A REFUSAL, WHICH IS THIS REPOSITORY'S PRIOR DECISION AND NOT A
 * SOFTENING.** `PaymentVerificationService::verifyKhaltiCapture()` settled the identical question:
 * *"when `amount` IS present it must equal the expected exactly and a mismatch is REJECTED; when it
 * is ABSENT the 200 is accepted on the strength of the primary control. **Failing closed on an
 * absent field would instead make every Khalti order Pending the moment the response shape differed
 * from a guess -- a commercial regression justified by nothing measured.**"* Here the primary control
 * is the intent itself: the plan, the purchaser and the payable all come from it, so substitution is
 * closed with or without the amount. `test_a_charge_that_reports_no_amount_still_binds_the_plan` is
 * that case, and the handler records that the secondary control did not run.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THERE ARE TWO SEAMS, AND WHY THEY ARE NOT SWAPPABLE TRANSPORTS
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `App\Package\Payment::charge()` and `::getCharge()` are raw `curl_init()`, constructed with `new`
 * inside the handler — so `Http::fake()` sees nothing and the whole post-capture path was
 * unreachable from any test. `PlanActivationReplayGuardTest` records what that costs: twelve of its
 * own cases once passed against unguarded code because they were measuring the network failure.
 *
 * So each call is pulled into ONE `protected` method, exactly as GAP-138 did for the Benefit lookup:
 * **no property, no setter and NO production container binding**, so the only way to replace one is
 * to subclass — which is what `bindRecordingController()` does and what nothing in production does.
 * A mutable transport on a payment path would be a worse thing than the defect being fixed.
 *
 * The double RECORDS what production would have asked, and every case asserts those recorded calls,
 * so a leg that reached for the real network would be visible rather than silent.
 */
class TapPlanChargeBindingTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    private const CURRENCY = 'USD';

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    private ?object $recorder = null;

    /**
     * Install the subclass ONCE and carry the answers on the recorder.
     *
     * NOT REBOUND PER ANSWER, and that is a measured trap rather than a style choice.
     * `Illuminate\Routing\Route::getController()` MEMOISES its controller instance on the Route
     * object, and the Router survives from one test request to the next inside a single test — so a
     * second `bind()` is ignored and the second request keeps the first request's double.
     * `BenefitCaptureVerificationTest` records two false readings from exactly that.
     */
    private function recorder(): object
    {
        if ($this->recorder !== null) {
            return $this->recorder;
        }

        $this->recorder = new class {
            /** @var list<array<string, mixed>> payloads passed to the charge creation */
            public array $created = [];

            /** @var list<array{0: string, 1: string}> [chargeId, secretKey] of each status lookup */
            public array $lookups = [];

            /** What the charge creation answers: a charge object, or a Throwable to raise. */
            public mixed $createAnswer = null;

            /** What the status lookup answers. */
            public mixed $statusAnswer = null;
        };

        $recorder = $this->recorder;

        $this->app->bind(TapPaymnetController::class, function () use ($recorder) {
            return new class($recorder) extends TapPaymnetController {
                public function __construct(private object $recorder)
                {
                }

                protected function createTapCharge(array $payload, string $secretKey)
                {
                    $this->recorder->created[] = $payload;

                    if ($this->recorder->createAnswer instanceof \Throwable) {
                        throw $this->recorder->createAnswer;
                    }

                    return $this->recorder->createAnswer;
                }

                protected function tapChargeStatus(string $chargeId, string $secretKey)
                {
                    $this->recorder->lookups[] = [$chargeId, $secretKey];

                    if ($this->recorder->statusAnswer instanceof \Throwable) {
                        throw $this->recorder->statusAnswer;
                    }

                    return $this->recorder->statusAnswer;
                }
            };
        });

        return $this->recorder;
    }

    /** A tap charge object, as `json_decode()` hands it back. */
    private function charge(array $fields): object
    {
        return json_decode((string) json_encode($fields + [
            'id' => 'chg_fixture',
            'object' => 'charge',
            'transaction' => ['url' => 'https://tap.example/pay/chg_fixture'],
        ]));
    }

    private function seedTap(): void
    {
        $this->seedSuperAdminCurrency(self::CURRENCY, ['tap_secret_key' => 'sk_test_not_a_real_key']);
    }

    /** The intent row for a reference, read raw so no scope or cache can answer for the table. */
    private function intentRow(string $reference)
    {
        return DB::table('plan_purchase_intents')->where('reference', $reference)->first();
    }

    private function startCheckout($merchant, Plan $plan, ?string $coupon = null, string $chargeId = 'chg_fixture')
    {
        $recorder = $this->recorder();
        $recorder->createAnswer = $this->charge(['id' => $chargeId]);

        return $this->actingAs($merchant)->post(route('pay.tap.payment'), array_filter([
            'plan_id' => Crypt::encrypt($plan->id),
            'coupon' => $coupon,
        ]));
    }

    private function presentCharge($merchant, $charge, $namedPlanId, string $chargeId = 'chg_fixture')
    {
        $recorder = $this->recorder();
        $recorder->statusAnswer = $charge;

        return $this->actingAs($merchant)->get(route('plan.get.tap.status', [
            'tap_id' => $chargeId,
            'plan' => $namedPlanId,
        ]));
    }

    /*
    |--------------------------------------------------------------------------
    | The initiator records what is being bought, before the buyer can pay
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_the_initiator_records_an_intent_naming_the_plan_the_merchant_chose(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $response = $this->startCheckout($merchant, $plan);

        $this->assertNotSame(404, $response->getStatusCode(), 'the initiator route is gone');

        $intent = $this->intentRow('chg_fixture');

        $this->assertNotNull($intent, 'no purchase intent was recorded, so the return has nothing '
            . 'to bind the charge to -- which is the whole of `J23`');
        $this->assertSame('Tap', $intent->provider);
        $this->assertSame((int) $merchant->id, (int) $intent->user_id, 'the intent names another merchant');
        $this->assertSame((int) $plan->id, (int) $intent->plan_id, 'the intent names another plan');
        $this->assertSame(self::CURRENCY, $intent->currency);
        $this->assertSame(PlanPurchaseIntent::PENDING, $intent->status);
    }

    /**
     * THE FIGURE SENT TO TAP AND THE FIGURE RECORDED ARE ONE FIGURE.
     *
     * This is the assertion that makes the return's comparison safe rather than theatre. If the
     * initiator sent one number and the intent stored another, every genuine payment would be
     * refused on return -- which is worse than the substitution it is meant to stop, and would be
     * invisible from either side alone.
     */
    #[Test]
    public function test_the_amount_sent_to_tap_is_the_amount_recorded_on_the_intent(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499.50');
        $coupon = $this->makeCoupon('TAPHALF', 50);

        $this->startCheckout($merchant, $plan, $coupon->code);

        $recorder = $this->recorder();
        $this->assertCount(1, $recorder->created, 'the charge was not created exactly once');

        $sent = $recorder->created[0]['amount'] ?? null;
        $intent = $this->intentRow('chg_fixture');

        $this->assertNotNull($sent, 'the payload carried no amount');
        $this->assertNotNull($intent);

        [$verdict] = PlanPurchaseIntent::amountVerdict((string) $intent->expected_amount, (string) $sent);

        $this->assertSame(
            PlanPurchaseIntent::AMOUNT_MATCHES,
            $verdict,
            'the amount sent to tap (' . $sent . ') and the amount recorded on the intent ('
            . $intent->expected_amount . ') are different figures, so the return would refuse a '
            . 'genuine payment'
        );

        $this->assertSame(self::CURRENCY, $recorder->created[0]['currency'] ?? null,
            'the currency sent to tap is not the one recorded on the intent');
    }

    /**
     * FAIL CLOSED WHEN THE INTENT CANNOT BE RECORDED — and the refusal is BEFORE the buyer pays.
     *
     * `PlanPurchaseIntent::available()` is false wherever the table is absent, and the migration's
     * own docblock sets the rule: *"every reader must consult `available()` first and refuse when it
     * is false -- never treat a missing table as 'no intent', which would be the inference D-15
     * forbids, on every purchase."*
     *
     * Refusing at INITIATION rather than on the return is `D-33`'s lesson: a refusal on the return
     * lands after the provider may already have captured, so *"the platform had taken their money
     * and given them nothing."* Here the charge object exists at tap but the buyer never reaches the
     * payment page, so no money moves.
     */
    #[Test]
    public function test_the_initiator_refuses_when_no_intent_can_be_recorded(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        Schema::drop('plan_purchase_intents');
        $this->assertFalse(PlanPurchaseIntent::available(), 'premise: the record must be absent');

        $response = $this->startCheckout($merchant, $plan);

        $response->assertRedirect(route('plan.index'));
        $this->assertSame(
            __('Transaction Unsuccesfull'),
            session('error'),
            'the merchant was not refused, so a Tap checkout can start with nothing recording what '
            . 'it is for'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The return: the plan comes from the intent, never from the URL
    |--------------------------------------------------------------------------
    */

    /**
     * THE DEFECT, DRIVEN: paid for the cheap plan, named the dear one, got the CHEAP one.
     */
    #[Test]
    public function test_a_captured_charge_activates_the_plan_the_intent_names_not_the_one_the_url_names(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $cheap = $this->makePlan('10');
        $dear = $this->makePlan('499');

        $this->startCheckout($merchant, $cheap);

        $response = $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 10, 'currency' => self::CURRENCY]),
            $dear->id
        );

        $this->assertNotSame(404, $response->getStatusCode(), 'the return route is gone');

        $order = DB::table('plan_orders')->orderByDesc('id')->first();

        $this->assertNotNull($order, 'the genuine purchase was refused, so this rail no longer works');
        $this->assertSame((int) $cheap->id, (int) $order->plan_id,
            'the DEAR plan named in the URL was recorded, so the substitution still works');
        $this->assertSame((int) $cheap->id, (int) $merchant->fresh()->plan_id,
            'the merchant was given the plan the URL named rather than the one they paid for');
    }

    /**
     * A SUCCESSFUL ACTIVATION ATTACHES ITS ORDER TO THE INTENT — and without this the whole
     * "recorded and reconciled" half of `J23` would be drowned by its own successes.
     *
     * `PlanPurchaseIntent::unreconciled()` surfaces `status = consumed AND plan_order_id IS NULL`
     * as "spent with nothing to show" — the captured-payment-that-activated-nothing state the
     * ruling asks to be able to see. A rail that consumes an intent and never attaches its order
     * reports EVERY successful purchase as unreconciled.
     */
    #[Test]
    public function test_a_successful_activation_attaches_its_order_to_the_intent(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('10');

        $this->startCheckout($merchant, $plan);
        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 10, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $order = DB::table('plan_orders')->orderByDesc('id')->first();
        $intent = $this->intentRow('chg_fixture');

        $this->assertNotNull($order, 'premise: the genuine purchase must complete');
        $this->assertSame(
            (int) $order->id,
            (int) $intent->plan_order_id,
            'the completed purchase is not attached to its intent, so `unreconciled()` reports it '
            . 'as a captured payment that activated nothing -- on every successful purchase'
        );

        $this->assertSame(
            [],
            \App\Services\PlanPurchaseIntent::unreconciled(0)->pluck('reference')->all(),
            'a completed purchase is being reported as needing reconciliation'
        );
    }

    /**
     * A COUPON THAT HAS REACHED ITS LIMIT CHARGES FULL PRICE, AND THE RECORDED PRICE SAYS SO.
     *
     * The initiator's expired-coupon branch sets `$res_data['error']` — a variable NOTHING reads —
     * and then falls through WITHOUT discounting, so the buyer is charged the full price. Recording
     * the code on the intent anyway made the return recompute `serverOwnedPlanPrice()` WITH that
     * coupon (the pricing lookup does not require `is_active`, deliberately), so `plan_orders.price`
     * was the DISCOUNTED figure for a FULL-price charge.
     *
     * Not a new divergence — before `J23` the return read the same code out of the return URL, put
     * there by the initiator from the same variable. It is fixed here rather than carried into the
     * intent. **The charge is unaffected either way**: the comparison uses the intent's
     * `expected_amount`, which is the figure actually sent.
     */
    #[Test]
    public function test_a_coupon_that_has_reached_its_limit_records_the_full_price_it_charged(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('100');

        /* limit 1, already used once, so the initiator's expired branch is the one taken. */
        $coupon = $this->makeCoupon('TAPSPENT', 50, 1);
        DB::table('plan_user_coupons')->insert([
            'user_id' => $this->makeMerchant()->id,
            'coupon_id' => $coupon->id,
            'order' => 'EARLIER',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->startCheckout($merchant, $plan, $coupon->code);

        $recorder = $this->recorder();
        $this->assertSame('100', (string) ($recorder->created[0]['amount'] ?? null),
            'premise: an exhausted coupon must leave the FULL price to be charged');

        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 100, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $order = DB::table('plan_orders')->orderByDesc('id')->first();

        $this->assertNotNull($order, 'the genuine full-price purchase was refused');

        /*
         * COMPARED WITH THE PROJECT'S OWN EXACT COMPARATOR, not with a hand-rolled normaliser.
         * The first form of this assertion did `rtrim(rtrim($price, '0'), '.')` to shrug off
         * trailing zeros -- which turns the INTEGER string `'100'` into `'1'` and failed against
         * a correct recorded price. A money assertion that needs its own string surgery is a money
         * assertion waiting to be wrong; `amountVerdict()` is the comparator the rail itself uses.
         */
        [$verdict] = PlanPurchaseIntent::amountVerdict('100', (string) $order->price);

        $this->assertSame(
            PlanPurchaseIntent::AMOUNT_MATCHES,
            $verdict,
            'the recorded price (' . $order->price . ') is not the full price that was charged, so '
            . 'an exhausted coupon still records a discount it did not give'
        );
    }

    /** THE INTENT IS SPENT by a genuine activation, so the charge cannot buy a second plan. */
    #[Test]
    public function test_a_genuine_activation_consumes_the_intent(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('10');

        $this->startCheckout($merchant, $plan);
        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 10, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $this->assertSame(PlanPurchaseIntent::CONSUMED, $this->intentRow('chg_fixture')->status);
    }

    /*
    |--------------------------------------------------------------------------
    | The amount, in both directions, with the owner's two different handlings
    |--------------------------------------------------------------------------
    */

    /** AN UNDERPAYMENT ACTIVATES NOTHING, and its refusal is terminal: the cause cannot change. */
    #[Test]
    public function test_an_underpaid_charge_activates_nothing_and_is_refused_terminally(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->startCheckout($merchant, $plan);

        $before = (int) DB::table('plan_orders')->count();

        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 10, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $this->assertSame($before, (int) DB::table('plan_orders')->count(),
            'a short payment wrote a plan order');
        $this->assertNull($merchant->fresh()->plan_id, 'a short payment activated an entitlement');

        $intent = $this->intentRow('chg_fixture');
        $this->assertSame(PlanPurchaseIntent::REFUSED, $intent->status,
            'an underpayment is a refusal whose cause cannot change, so the intent closes');
        $this->assertStringContainsString('LESS', (string) $intent->failure_reason,
            'the recorded reason does not say the payment was short');
    }

    /**
     * AN OVERPAYMENT ACTIVATES NOTHING EITHER, and is kept RECOVERABLE for a person.
     *
     * > *"Unexpected overpayments must be recorded and reconciled rather than silently activating an
     * > unmatched entitlement."*
     *
     * So it is not terminal: `recordRecoverableRefusal()` leaves the row `pending` with a reason, in
     * the shape `PlanPurchaseIntent::REFUSED_RECOVERABLE` documents — *"block the activation
     * completely, destroy nothing, and let the recoverable case be recovered."*
     */
    #[Test]
    public function test_an_overpaid_charge_activates_nothing_and_stays_recoverable(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->startCheckout($merchant, $plan);

        $before = (int) DB::table('plan_orders')->count();

        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 999, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $this->assertSame($before, (int) DB::table('plan_orders')->count(),
            'an unmatched amount wrote a plan order');
        $this->assertNull($merchant->fresh()->plan_id, 'an unmatched amount activated an entitlement');

        $intent = $this->intentRow('chg_fixture');
        $this->assertSame(PlanPurchaseIntent::PENDING, $intent->status,
            'an overpayment was closed terminally, destroying a captured payment instead of '
            . 'parking it for a human');
        $this->assertStringContainsString('MORE', (string) $intent->failure_reason,
            'the recorded reason does not say the payment was larger than the payable');
    }

    /**
     * THE `J5` CASE: A MINOR-UNIT-SHAPED AMOUNT IS REFUSED AND NAMES THE MISSING FACT.
     *
     * > `J5`: *"Do not guess BHD precision or stored amount units."*
     */
    #[Test]
    public function test_a_minor_unit_shaped_amount_is_refused_and_names_the_missing_fact(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->startCheckout($merchant, $plan);

        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 49900, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $this->assertNull($merchant->fresh()->plan_id,
            'a figure nobody has verified is the same money activated a plan');

        $intent = $this->intentRow('chg_fixture');
        $this->assertSame(PlanPurchaseIntent::PENDING, $intent->status,
            'a unit-reporting question was closed terminally, destroying a captured payment over a '
            . 'fact nobody has read yet');
        $this->assertStringContainsString('J5', (string) $intent->failure_reason,
            'the recorded reason does not name the owner question that blocks it, so an operator '
            . 'would read this as a payment anomaly');
    }

    /**
     * AN ABSENT AMOUNT IS NOT A REFUSAL — `verifyKhaltiCapture()`'s measured precedent.
     *
     * The plan, the purchaser and the payable all come from the intent, so the substitution this
     * decision is about is closed with or without tap echoing an amount. Failing closed here would
     * refuse every genuine Tap plan purchase the moment the response shape differed from a guess.
     */
    #[Test]
    public function test_a_charge_that_reports_no_amount_still_binds_the_plan(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $cheap = $this->makePlan('10');
        $dear = $this->makePlan('499');

        $this->startCheckout($merchant, $cheap);

        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'currency' => self::CURRENCY]),
            $dear->id
        );

        $this->assertSame((int) $cheap->id, (int) $merchant->fresh()->plan_id,
            'with no amount reported the plan must still come from the intent, and a genuine '
            . 'purchase must still complete');

        /* AND THE OPERATOR IS TOLD the secondary control did not run. */
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context = []) => str_contains(
                (string) $message,
                'the captured amount was not reported'
            ))
            ->atLeast()->once();
    }

    /*
    |--------------------------------------------------------------------------
    | The merchant, and the currency
    |--------------------------------------------------------------------------
    */

    /** A STRANGER'S CHARGE BUYS A STRANGER NOTHING. The merchant binding is the intent's own. */
    #[Test]
    public function test_another_merchant_presenting_the_charge_is_refused(): void
    {
        $this->seedTap();
        $buyer = $this->makeMerchant();
        $stranger = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->startCheckout($buyer, $plan);

        $before = (int) DB::table('plan_orders')->count();

        $this->presentCharge(
            $stranger,
            $this->charge(['status' => 'CAPTURED', 'amount' => 499, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $this->assertSame($before, (int) DB::table('plan_orders')->count(),
            'a stranger\'s return wrote a plan order off another merchant\'s payment');
        $this->assertNull($stranger->fresh()->plan_id,
            'a stranger was given a plan on another merchant\'s payment');
        $this->assertSame(PlanPurchaseIntent::PENDING, $this->intentRow('chg_fixture')->status,
            'a stranger\'s probe consumed the buyer\'s own intent, stranding the buyer');
    }

    /** A CURRENCY THE INTENT DID NOT NAME ACTIVATES NOTHING. */
    #[Test]
    public function test_a_currency_the_intent_did_not_name_is_refused(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->startCheckout($merchant, $plan);

        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 499, 'currency' => 'BHD']),
            $plan->id
        );

        $this->assertNull($merchant->fresh()->plan_id,
            'a charge in another currency activated a plan');
        $this->assertStringContainsString('currency', (string) $this->intentRow('chg_fixture')->failure_reason);
    }

    /*
    |--------------------------------------------------------------------------
    | Ordering: a charge that did not capture must not spend anything
    |--------------------------------------------------------------------------
    */

    /**
     * AN UNCAPTURED CHARGE DOES NOT CONSUME THE INTENT.
     *
     * `claimBenefitCharge()`'s own rule, applied here: *"a charge that is not CAPTURED must not burn
     * its own id, or a shopper who completes the payment on a second attempt would be refused for a
     * charge that never paid for anything."* The capture check therefore runs BEFORE the intent is
     * consumed, and this is the case that fails if the two are reordered.
     */
    #[Test]
    public function test_an_uncaptured_charge_leaves_the_intent_untouched(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->startCheckout($merchant, $plan);

        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'AUTHORIZED', 'amount' => 499, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $intent = $this->intentRow('chg_fixture');

        $this->assertSame(PlanPurchaseIntent::PENDING, $intent->status,
            'an uncaptured charge spent its own intent, so completing the payment on a second '
            . 'attempt would now be refused');
        $this->assertNull($intent->failure_reason,
            'an uncaptured charge recorded a purchase failure, which is a different fact');
        $this->assertNull($merchant->fresh()->plan_id);
    }

    /** A CAPTURED CHARGE WITH NO RECORDED INTENT ACTIVATES NOTHING. */
    #[Test]
    public function test_a_captured_charge_with_no_recorded_intent_activates_nothing(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $before = (int) DB::table('plan_orders')->count();

        /* No checkout was started, so nothing records what this charge was for. */
        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 499, 'currency' => self::CURRENCY]),
            $plan->id
        );

        $this->assertSame($before, (int) DB::table('plan_orders')->count(),
            'a charge no intent names wrote a plan order');
        $this->assertNull($merchant->fresh()->plan_id,
            'a charge no intent names activated a plan');
    }

    /** NO OUTBOUND CALL IS EVER ATTEMPTED, and the lookup asks about the charge in the URL. */
    #[Test]
    public function test_the_lookup_asks_about_the_charge_the_return_carried(): void
    {
        $this->seedTap();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('10');

        $this->startCheckout($merchant, $plan, null, 'chg_fixture');
        $this->presentCharge(
            $merchant,
            $this->charge(['status' => 'CAPTURED', 'amount' => 10, 'currency' => self::CURRENCY]),
            $plan->id,
            'chg_fixture'
        );

        $recorder = $this->recorder();

        $this->assertCount(1, $recorder->lookups, 'the status lookup did not run exactly once');
        $this->assertSame('chg_fixture', $recorder->lookups[0][0],
            'the handler asked tap about a different charge than the one the return carried');
        $this->assertSame('sk_test_not_a_real_key', $recorder->lookups[0][1],
            'the lookup used a credential that is not the platform\'s stored key');
    }
}
