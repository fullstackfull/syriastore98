<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\PlanPurchaseIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

/**
 * WHAT ACTUALLY STOPS A REPLAYED PLAN RETURN — DRIVEN, AND IT IS NOT THE GUARD TRAIT.
 * =================================================================================================
 *
 * `GAP-440` widens `GAP-326` from one rail to five. `GAP-326` is READ rather than driven, and says
 * so: *"read from the code rather than driven, because the cURL cannot be reached from here."* That
 * is true of four of the five. It is **not** true of Powertranz, and this file is the reason that
 * matters more than it sounds.
 *
 * WHY POWERTRANZ IS THE ONE THAT CAN BE DRIVEN. `PowertranzPaymentController` verifies with
 * `Http::withHeaders(...)->post($url, $request->SpiToken)` — Laravel's own HTTP client, which
 * `Http::fake()` intercepts. Every other plan rail reaches its provider through a raw `curl_*` call
 * (CinetPay, Paynow), a vendor SDK (Xendit's `Invoice::retrieve`, Tap's `getCharge`, Khalti's
 * `verifyPayment`) or a Guzzle client built inside the handler (Flutterwave). None of those can be
 * swapped through the container, so for them the census is the only honest instrument.
 *
 * AND THAT MATTERS BECAUSE OF A TRAP `PlanActivationReplayGuardTest` RECORDS AGAINST ITSELF:
 *
 *   > Every "no second plan order" assertion below passed against the UNGUARDED code on the first
 *   > run — 12 of 12 — because no payment provider is reachable from this container, so the
 *   > handler's outbound call fails, lands in its own catch, and writes nothing. The tests were
 *   > measuring the network failure.
 *
 * So a replay test on an unfakeable rail reports "no second order" and means "no first order".
 * Here the fake makes the provider answer, so the first arrival genuinely activates and the second
 * is measured against a real activation. The premise assertions exist for exactly that and must not
 * be removed as noise.
 *
 * **THIS FILE WAS WRITTEN TO PIN A DEFECT AND IT REFUTED ONE INSTEAD. THAT IS THE FINDING.**
 *
 * The census's first pass classified Powertranz as replayable because it calls none of
 * `GuardsPlanActivation`'s four controls — which is true, and is the wrong question. Driven, the
 * replay wrote **one** plan order, not two. The mechanism was then proved rather than assumed, in
 * both directions, by the two cases below: the SAME `OrderIdentifier` twice gives **one** row, two
 * DIFFERENT identifiers give **two**. So the control is
 * `plan_orders.order_id`'s UNIQUE key — `$table->string('order_id', 100)->unique()` in
 * `2023_12_11_102124_create_plan_orders_table` — and Powertranz is outside `GAP-440`'s family
 * because it stores the PROVIDER's identifier there, where five siblings mint their own with
 * `uniqid()` or `time()`.
 *
 * Which makes this the fragile kind of safety, and the cases below are shaped around that:
 *
 *   - IT IS INCIDENTAL. Nothing in the handler says that value is a replay key. Making Powertranz
 *     "consistent" with its five siblings would silently move it into the family.
 *   - IT IS ENGINE BEHAVIOUR, SO SQLITE IS NOT THE PRODUCTION ANSWER. Driven here on SQLite
 *     `:memory:` and separately confirmed on a real MariaDB by
 *     `tests/Support/Security/bin/verify-plan-return-replay-key-on-mysql.php`, because an
 *     idempotency claim that rests on a constraint must be checked on the engine that enforces it.
 *   - IT PRODUCES A SILENT REFUSAL, NOT A DECLINE. The duplicate-key exception lands in the
 *     handler's own `catch`, which redirects with a generic error. A merchant who legitimately
 *     needs a second row for one provider order id would be told nothing useful. That is a
 *     usability residual in the SAFE direction and is recorded, not fixed.
 *
 * WHAT IS STILL A DEFECT AND IS NOT FIXED HERE. The five rails `GAP-440` names mint their own
 * `order_id`, so nothing refuses them. `GAP-326` records that adopting the guards is three calls
 * per rail and waits on owner question `B1` — whether `assignPlan()` should ACCUMULATE remaining
 * entitlement rather than reset it — because a refusal at those doors touches `B1` first. This lane
 * does not decide a business rule on a money path.
 */
class PlanReturnReplayFamilyTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    /** What the real provider returns for a genuinely approved payment. */
    private const APPROVED = [
        'Approved' => true,
        'IsoResponseCode' => '00',
        'OrderIdentifier' => 'PTZ-ORDER-REF-1',
    ];

    private function seedPowertranzSettings(): void
    {
        $this->seedSuperAdminCurrency('USD', [
            'powertranz_mode' => 'sandbox',
            'powertranz_pay_merchant_id' => 'ptz-merchant-not-real',
            'powertranz_pay_processing_password' => 'ptz-password-not-real',
        ]);
    }

    /**
     * Drive the Powertranz plan return exactly as a browser would re-open it: same URL, same
     * `SpiToken`. `Route::any` accepts the GET, which is part of the point — a replay on these
     * rails is a reload, not a crafted request.
     */
    private function arrive(User $merchant, int $planId)
    {
        // Written down when the purchase started; the second time the reference is taken already.
        foreach (['PTZ-ORDER-REF-1', 'PTZ-FIRST', 'PTZ-SECOND'] as $reference) {
            PlanPurchaseIntent::create([
                'provider' => 'PowerTranz', 'reference' => $reference, 'user_id' => $merchant->id, 'plan_id' => $planId,
                'expected_amount' => '499', 'currency' => 'USD',
            ]);
        }

        return $this->actingAs($merchant)->get(
            route('plan.get.Powertranz.status', ['plan_id' => $planId])
            . '?SpiToken=' . urlencode('spi-token-for-one-real-payment')
        );
    }

    /**
     * THE REFUTATION. One approved payment, re-presented, does NOT buy a second subscription.
     *
     * The assertion is deliberately on the row count AND on the reason, because "one row" is also
     * what a crash, a missing fixture and an unreached handler produce — which is why the premises
     * come first and are as load-bearing as the conclusion.
     */
    #[Test]
    public function test_a_replayed_powertranz_return_writes_no_second_plan_order(): void
    {
        Http::fake(['*' => Http::response(self::APPROVED, 200)]);

        $this->seedPowertranzSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->arrive($merchant, $plan->id);

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->count(),
            'premise: the FIRST arrival must genuinely activate, or everything below measures a '
            . 'handler that writes nothing for anybody — the exact failure '
            . 'PlanActivationReplayGuardTest records against twelve of its own cases. If this is '
            . '0, either the provider response is not being faked (check that '
            . 'PowertranzPaymentController still verifies through Laravel\'s Http client and not a '
            . 'raw cURL) or a fixture the completion path reads is missing.'
        );

        $this->assertSame(
            $plan->id,
            (int) $merchant->fresh()->plan_id,
            'premise: the first arrival must have granted the entitlement.'
        );

        /* THE REPLAY. Identical request, identical token, identical provider answer. */
        $this->arrive($merchant, $plan->id);

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->count(),
            'A REPLAYED POWERTRANZ RETURN NOW WRITES A SECOND PLAN ORDER. This rail was refuted as '
            . 'a GAP-440 family member ONLY because it stores the provider\'s OrderIdentifier in '
            . 'the unique plan_orders.order_id column. If that changed — for instance to a minted '
            . '`uniqid()`, matching its five siblings — the rail is now live and needs one of '
            . 'GuardsPlanActivation\'s replay controls. PlanReturnReplayCensusTest::'
            . 'test_powertranz_still_writes_a_payment_constant_order_id should have '
            . 'reddened first and names the change.'
        );

        $this->assertSame(
            self::APPROVED['OrderIdentifier'],
            (string) DB::table('plan_orders')->value('order_id'),
            'the one row does not carry the provider\'s identifier, so the refusal above was not '
            . 'the unique key and the mechanism this file documents is wrong.'
        );
    }

    /**
     * THE MECHANISM, PROVED RATHER THAN ASSUMED — AND THIS IS THE CASE THAT MAKES THE ONE ABOVE
     * MEAN SOMETHING.
     *
     * Without it, "one row" is consistent with a handler that only ever writes once for any reason
     * at all: a session guard, an entitlement check, a stray early return. Two DIFFERENT provider
     * identifiers must give TWO rows. They do, which locates the refusal precisely at the unique
     * key and nowhere else.
     */
    #[Test]
    public function test_two_different_provider_identifiers_do_write_two_rows(): void
    {
        Http::fakeSequence()
            ->push(['Approved' => true, 'IsoResponseCode' => '00', 'OrderIdentifier' => 'PTZ-FIRST'], 200)
            ->push(['Approved' => true, 'IsoResponseCode' => '00', 'OrderIdentifier' => 'PTZ-SECOND'], 200);

        $this->seedPowertranzSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->arrive($merchant, $plan->id);
        $this->arrive($merchant, $plan->id);

        $this->assertSame(
            ['PTZ-FIRST', 'PTZ-SECOND'],
            array_map(
                fn ($value) => (string) $value,
                DB::table('plan_orders')->orderBy('id')->pluck('order_id')->all()
            ),
            'Two genuinely different Powertranz payments no longer write two rows. That breaks the '
            . 'control half of this file: without it, the single row in the replay case above '
            . 'could be produced by anything, and the mechanism would be unlocated. It would also '
            . 'be a real defect in the other direction — a merchant\'s second subscription '
            . 'purchase being silently refused.'
        );
    }

    /**
     * AND THE REFUSAL IS SILENT, WHICH IS A RESIDUAL AND NOT A CONTROL.
     *
     * The duplicate-key exception is swallowed by the handler's own `catch` and answered as a
     * redirect, with no refusal that names a replay. Pinned because the difference matters when the
     * guards in `GAP-440` are eventually adopted: an engine constraint that happens to refuse is
     * not the same as a control that refuses and SAYS WHY, and a reader who saw only the row count
     * would conclude this rail has idempotency in the sense `GuardsPlanActivation` means.
     */
    #[Test]
    public function test_MEASURED_the_engine_refusal_is_answered_as_an_ordinary_redirect(): void
    {
        Http::fake(['*' => Http::response(self::APPROVED, 200)]);

        $this->seedPowertranzSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $this->arrive($merchant, $plan->id);
        $replay = $this->arrive($merchant, $plan->id);

        $replay->assertStatus(302);

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->count(),
            'premise: the replay must have been refused, or this case is measuring a success.'
        );

        /*
         * THE STATUS ALONE PROVES NOTHING HERE and CLAUDE.md says why: a SUCCESS on this door is
         * also a 302. So the pin has to be that a replay is INDISTINGUISHABLE from an ordinary
         * refusal — which means producing a genuine refusal and comparing, not asserting that some
         * invented session key is absent.
         *
         * TWO DRAFTS OF THIS ASSERTION WERE WRONG AND BOTH ARE RECORDED, because they are different
         * mistakes and the second is the subtler one.
         *
         *   1. The first asserted `assertNull(session('replay_refused'))`. **That could not fail**:
         *      nothing in the application ever sets such a key, so it was green by construction —
         *      shape 8 of this repository's own review checklist, "tests that cannot fail".
         *   2. The second produced a third arrival and compared it to the replay — but left the
         *      `Http::fake()` returning APPROVED, **so the "decline" was simply another replay**.
         *      Comparing a replay to a replay is trivially equal, and the docblock claimed it was
         *      comparing against a decline. A vacuous assertion with prose asserting otherwise is
         *      worse than no assertion, because a reader audits the prose.
         *
         * The provider is now re-faked as DECLINED for the third arrival, so the comparison is
         * between two refusals that arise for genuinely different reasons: a duplicate key and a
         * refused payment. They land in the same place today, which is the finding. The day a real
         * replay control is adopted it will carry its own refusal and they will differ.
         */
        Http::fake(['*' => Http::response(['Approved' => false, 'IsoResponseCode' => '05'], 200)]);

        $declined = $this->arrive($merchant, $plan->id);

        $this->assertSame(
            $replay->headers->get('Location'),
            $declined->headers->get('Location'),
            'a replayed Powertranz return no longer lands where a DECLINED one lands. That is what '
            . 'adopting a real control looks like: assert the new control\'s own refusal here '
            . 'instead, and move the rail in PlanReturnReplayCensusTest.'
        );

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->count(),
            'the declined arrival wrote a row, so it was not a refusal and the comparison above is '
            . 'not between two refusals.'
        );
    }

    /**
     * THE CONTROL THAT KEEPS THE FINDING HONEST: THE HANDLER REALLY DOES ASK THE PROVIDER.
     *
     * Without this, every assertion above is consistent with a handler that activates for any
     * arrival at all, and the whole census would be mis-stated — "unguarded against replay" is a
     * much smaller claim than "activates without asking the provider". The census classifies this
     * rail as provider-verified, so that classification is driven here rather than read.
     */
    #[Test]
    public function test_the_rail_is_genuinely_provider_verified_so_the_finding_is_replay_and_not_forgery(): void
    {
        Http::fake([
            '*' => Http::response(['Approved' => false, 'IsoResponseCode' => '05'], 200),
        ]);

        $this->seedPowertranzSettings();
        $merchant = $this->makeMerchant();
        $plan = $this->makePlan('499');

        $planBefore = $merchant->fresh()->plan_id;

        $this->arrive($merchant, $plan->id);

        $this->assertSame(
            0,
            (int) DB::table('plan_orders')->count(),
            'a DECLINED Powertranz response activated a plan. If that is now true the finding is '
            . 'much larger than GAP-440 — it is a free activation rather than a replay — and the '
            . 'provider belongs on config/payments.php\'s fail-closed map immediately.'
        );

        $this->assertSame(
            $planBefore,
            $merchant->fresh()->plan_id,
            'a declined Powertranz response moved the entitlement.'
        );
    }
}
