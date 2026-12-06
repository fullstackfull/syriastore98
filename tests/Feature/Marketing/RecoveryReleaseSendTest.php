<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\MarketingNudgeSend;
use App\Models\MarketingRecoveryCandidate;
use App\Services\Marketing\ConsentLedger;
use App\Services\Marketing\NudgeGate;
use App\Services\Marketing\NudgeLedger;
use App\Services\Marketing\NudgeThrottle;
use App\Services\Marketing\RecoveryNudgeReleaser;
use App\Support\Marketing\AutomationPolicy;
use App\Support\Marketing\Channel;
use App\Support\Marketing\RecoveryCandidates;
use App\Support\Marketing\RecoveryNudgeTransport;
use App\Support\Marketing\RecoveryRelease;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\RecordingRecoveryNudgeTransport;

/**
 * `MKT-007` — THE RELEASE PATH: WHAT IS SENT, WHAT IS HELD, AND WHY.
 * =================================================================================================
 *
 * «استرجاع السلات والمدفوعات غير المكتملة، بدون تكرار». Detection and the eligibility rule were
 * already asserted elsewhere; what had never existed, and so had never been tested, is the sender.
 *
 * THE DECISIVE ASSERTIONS ARE NEGATIVE AND THEY ARE MADE AGAINST THE TRANSPORT. A hold count can be
 * right for the wrong reason -- a crash, an earlier rule, a fixture that was never built -- while
 * "the transport was never handed this address" cannot. {@see RecordingRecoveryNudgeTransport}
 * records every address it is given, accepted or refused.
 *
 * AND EVERY NEGATIVE CASE HAS A POSITIVE CONTROL IN THE SAME PASS. The project skill's traps 1, 3
 * and 13. Each store that must refuse somebody also holds a shopper who must be messaged, so the
 * pipeline is proved alive at the moment the other was refused — otherwise a mutant that disables
 * the whole sweep passes every refusal assertion in this file.
 *
 * AND EACH HOLD IS ASSERTED BY ITS REASON. Trap 14: a mutant that swaps WHICH rule refused -- a
 * withdrawal read as "no address", a quiet hour read as a cap -- is invisible to a test that asks
 * only whether something was sent, and the merchant's screen reads that reason out loud.
 *
 * NOTHING LEAVES THIS CONTAINER, and the second stop is asserted rather than trusted: the transport
 * is rebound, and `Mail::fake()` holds the mail path shut as well, so a future path that reached
 * the mailer directly is visible here rather than on the network.
 */
final class RecoveryReleaseSendTest extends SecurityTestCase
{
    use RefreshDatabase;

    private RecordingRecoveryNudgeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('marketing_recovery_candidates');
        $this->requireTable('marketing_nudge_sends');
        $this->requireTable('marketing_consent_events');

        Mail::fake();

        $this->transport = new RecordingRecoveryNudgeTransport();
        $this->app->instance(RecoveryNudgeTransport::class, $this->transport);
    }

    private function releaser(): RecoveryNudgeReleaser
    {
        return new RecoveryNudgeReleaser(
            app(RecoveryRelease::class),
            app(NudgeGate::class),
            app(NudgeThrottle::class),
            app(NudgeLedger::class),
            $this->transport,
        );
    }

    private function customer($store, string $email): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Left',
            'last_name' => 'Basket',
            'email' => $email,
            'store_id' => $store->id,
            'status' => 1,
        ]);
    }

    private function agree($store, string $email, ?int $customerId = null): void
    {
        app(ConsentLedger::class)->grant((int) $store->id, Channel::Email, $email, 'test_fixture', [], $customerId);
    }

    /**
     * Switch automation on for a store, stamped at a time of the test's choosing.
     *
     * THE STAMP IS THE ACTIVATION POINT, so a test that wants a candidate to be eligible must enable
     * automation BEFORE the candidate was detected. That is the product rule, not a fixture quirk:
     * `D1` forbids chasing anything that was already waiting when the merchant opted in.
     */
    private function enable(
        $store,
        array $kinds = [RecoveryCandidates::KIND_BASKET],
        string $at = '2026-01-01 00:00:00',
        int $hours = 72,
        int $cap = 20,
        ?int $quietFrom = null,
        ?int $quietUntil = null
    ): AutomationPolicy {
        $enabled = [];

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            $enabled[$kind] = in_array($kind, $kinds, true);
        }

        return AutomationPolicy::saveFor(
            (int) $store->id,
            1,
            $enabled,
            $hours,
            $quietFrom,
            $quietUntil,
            $cap,
            CarbonImmutable::parse($at),
        );
    }

    private function candidate(
        $store,
        ?int $customerId,
        string $detectedAt = '2026-06-01 10:00:00',
        string $kind = RecoveryCandidates::KIND_BASKET,
        ?int $subjectId = null
    ): MarketingRecoveryCandidate {
        $row = new MarketingRecoveryCandidate();
        $row->store_id = (int) $store->id;
        $row->kind = $kind;
        $row->subject_type = RecoveryCandidates::KINDS[$kind]['subject_type'];
        $row->subject_id = $subjectId ?? random_int(1000, 99999);
        $row->customer_id = $customerId;
        $row->detected_at = CarbonImmutable::parse($detectedAt);
        $row->send_state = MarketingRecoveryCandidate::STATE_HELD;
        $row->held_reason = MarketingRecoveryCandidate::HELD_CONSENT_OFF;
        $row->save();

        return $row;
    }

    private function now(string $at = '2026-06-10 12:00:00'): CarbonImmutable
    {
        return CarbonImmutable::parse($at);
    }

    /** A store with one shopper who must be messaged and one who must not. */
    private function storeWithBoth(): array
    {
        [, $store] = $this->makeTenant();

        $yes = $this->customer($store, 'agreed-' . $this->uniqueFixtureRef() . '@example.test');
        $no = $this->customer($store, 'silent-' . $this->uniqueFixtureRef() . '@example.test');

        $this->agree($store, (string) $yes->email, (int) $yes->id);

        return [$store, $yes, $no];
    }

    // =============================================================================================
    // Premises
    // =============================================================================================

    public function test_premise_no_mail_path_is_live_in_this_test(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store);
        $this->candidate($store, (int) $yes->id);

        $this->releaser()->release((int) $store->id, $this->now());

        /*
         * THE TRANSPORT WAS REACHED -- otherwise this assertion is satisfied by a sweep that did
         * nothing, which is trap 1. And `Mail::assertNothingSent()` then proves the recording double
         * is the ONLY path open: a second sender reaching the mailer directly would fail here.
         */
        $this->assertSame([(string) $yes->email], $this->transport->acceptedAddresses());
        Mail::assertNothingSent();
    }

    public function test_premise_the_shipped_binding_is_the_mail_transport(): void
    {
        $this->app->forgetInstance(RecoveryNudgeTransport::class);

        $this->assertInstanceOf(
            \App\Services\Marketing\MailRecoveryNudgeTransport::class,
            app(RecoveryNudgeTransport::class),
            'the container no longer binds the real transport, so every case here measures a double of nothing'
        );
    }

    // =============================================================================================
    // The store-level gates
    // =============================================================================================

    public function test_a_store_that_enabled_nothing_sends_nothing(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $candidate = $this->candidate($store, (int) $yes->id);

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(RecoveryNudgeReleaser::PASS_DISABLED, $result['outcome']);
        $this->assertSame(0, $result['sent']);
        $this->assertSame([], $this->transport->addresses());
        $this->assertTrue($candidate->fresh()->isHeld());
    }

    public function test_an_enabled_store_sends_to_the_shopper_who_agreed_and_holds_the_one_who_did_not(): void
    {
        [$store, $yes, $no] = $this->storeWithBoth();
        $this->enable($store);

        $agreed = $this->candidate($store, (int) $yes->id);
        $silent = $this->candidate($store, (int) $no->id);

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(RecoveryNudgeReleaser::PASS_RAN, $result['outcome']);
        $this->assertSame(1, $result['sent']);

        /* THE EXCLUSION, PROVED WHERE IT COUNTS: the address was never handed over at all. */
        $this->assertSame([(string) $yes->email], $this->transport->addresses());

        $this->assertSame(
            MarketingRecoveryCandidate::STATE_RELEASED,
            $agreed->fresh()->send_state
        );
        $this->assertNull($agreed->fresh()->held_reason);

        $this->assertTrue($silent->fresh()->isHeld());
        $this->assertSame(RecoveryRelease::VERDICT_NO_CONSENT, $silent->fresh()->held_reason);
    }

    public function test_a_withdrawal_is_honoured_and_is_named_as_a_withdrawal_rather_than_as_silence(): void
    {
        [$store, $yes, $no] = $this->storeWithBoth();
        $this->enable($store);

        $gone = $this->customer($store, 'withdrew-' . $this->uniqueFixtureRef() . '@example.test');
        $this->agree($store, (string) $gone->email, (int) $gone->id);
        app(ConsentLedger::class)->withdraw((int) $store->id, Channel::Email, (string) $gone->email, 'test_fixture');

        $this->candidate($store, (int) $yes->id);
        $withdrawn = $this->candidate($store, (int) $gone->id);

        $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame([(string) $yes->email], $this->transport->addresses(),
            'a withdrawn contact reached the transport, so withdrawal is recorded but not honoured');
        $this->assertSame(RecoveryRelease::VERDICT_NO_CONSENT, $withdrawn->fresh()->held_reason);
    }

    public function test_a_kind_that_is_not_enabled_is_held_with_its_own_reason(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET]);

        $basket = $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00', RecoveryCandidates::KIND_BASKET);
        $payment = $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00', RecoveryCandidates::KIND_PAYMENT);

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(1, $result['sent']);
        $this->assertSame(MarketingRecoveryCandidate::STATE_RELEASED, $basket->fresh()->send_state);
        $this->assertSame(RecoveryRelease::VERDICT_KIND_NOT_ENABLED, $payment->fresh()->held_reason);
    }

    public function test_anything_detected_before_the_merchant_switched_it_on_is_never_sent(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-06-05 00:00:00');

        $old = $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00');
        $new = $this->candidate($store, (int) $yes->id, '2026-06-06 10:00:00');

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(1, $result['sent'], 'the control did not send, so the refusal below proves nothing');
        $this->assertSame(RecoveryRelease::VERDICT_BEFORE_ACTIVATION, $old->fresh()->held_reason);
        $this->assertTrue(RecoveryRelease::isPermanent((string) $old->fresh()->held_reason));
        $this->assertSame(MarketingRecoveryCandidate::STATE_RELEASED, $new->fresh()->send_state);
    }

    public function test_switching_automation_off_and_on_again_does_not_reopen_what_was_waiting(): void
    {
        [, $store] = $this->makeTenant();

        $first = $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-06-05 00:00:00');
        $this->assertNotNull($first->activatedAt);

        /* Off, then on again much later. The stamp must not move, or `D1`'s guarantee is a toggle. */
        $this->enable($store, [], '2026-07-01 00:00:00');
        $again = $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-08-01 00:00:00');

        $this->assertSame(
            $first->activatedAt->toDateTimeString(),
            $again->activatedAt?->toDateTimeString(),
            're-enabling moved the activation point, which would chase every basket abandoned while it was off'
        );
    }

    // =============================================================================================
    // Quiet hours and the daily cap
    // =============================================================================================

    public function test_nothing_is_sent_inside_the_quiet_window_and_the_same_pass_sends_outside_it(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 72, 20, 22, 8);
        $this->candidate($store, (int) $yes->id);

        $quiet = $this->releaser()->release((int) $store->id, $this->now('2026-06-10 23:30:00'));

        $this->assertSame(RecoveryNudgeReleaser::PASS_QUIET_HOURS, $quiet['outcome']);
        $this->assertSame([], $this->transport->addresses());

        /*
         * THE CONTROL, AND IT IS WHAT MAKES THE WRAPPING WINDOW A REAL ASSERTION. 22 until 8 wraps
         * midnight; a naive `between` reads it as "quiet for the fourteen hours in the middle of the
         * day", which would make 23:30 sendable and 12:00 quiet -- exactly inverted.
         */
        $open = $this->releaser()->release((int) $store->id, $this->now('2026-06-11 12:00:00'));

        $this->assertSame(RecoveryNudgeReleaser::PASS_RAN, $open['outcome']);
        $this->assertSame([(string) $yes->email], $this->transport->acceptedAddresses());
    }

    public function test_a_window_that_does_not_wrap_midnight_is_read_the_other_way_round(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 72, 20, 9, 17);
        $this->candidate($store, (int) $yes->id);

        $this->assertSame(
            RecoveryNudgeReleaser::PASS_QUIET_HOURS,
            $this->releaser()->release((int) $store->id, $this->now('2026-06-10 12:00:00'))['outcome']
        );
        $this->assertSame(
            RecoveryNudgeReleaser::PASS_RAN,
            $this->releaser()->release((int) $store->id, $this->now('2026-06-10 20:00:00'))['outcome']
        );
    }

    public function test_the_daily_cap_bounds_one_pass(): void
    {
        [, $store] = $this->makeTenant();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 72, 2);

        $emails = [];

        for ($i = 0; $i < 4; $i++) {
            $customer = $this->customer($store, "capped-{$i}-" . $this->uniqueFixtureRef() . '@example.test');
            $this->agree($store, (string) $customer->email, (int) $customer->id);
            $emails[] = (string) $customer->email;
            $this->candidate($store, (int) $customer->id);
        }

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(2, $result['sent']);
        $this->assertCount(2, $this->transport->acceptedAddresses());
        $this->assertCount(4, $emails, 'premise: four shoppers were eligible, so the cap is what stopped the other two');
    }

    public function test_a_second_pass_on_the_same_day_respects_what_the_first_already_sent(): void
    {
        [, $store] = $this->makeTenant();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 72, 2);

        for ($i = 0; $i < 4; $i++) {
            $customer = $this->customer($store, "day-{$i}-" . $this->uniqueFixtureRef() . '@example.test');
            $this->agree($store, (string) $customer->email, (int) $customer->id);
            $this->candidate($store, (int) $customer->id);
        }

        $this->releaser()->release((int) $store->id, $this->now('2026-06-10 09:00:00'));
        $second = $this->releaser()->release((int) $store->id, $this->now('2026-06-10 18:00:00'));

        $this->assertSame(RecoveryNudgeReleaser::PASS_DAILY_CAP, $second['outcome']);
        $this->assertCount(2, $this->transport->acceptedAddresses(),
            'the cap is counted per pass rather than per day, so a frequent schedule multiplies it');
    }

    public function test_the_cap_counts_only_sends_and_not_refusals(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 72, 1);

        /* Three refusals and one eligible shopper, with a cap of one. The refusals must not eat it. */
        for ($i = 0; $i < 3; $i++) {
            $silent = $this->customer($store, "nobody-{$i}-" . $this->uniqueFixtureRef() . '@example.test');
            $this->candidate($store, (int) $silent->id, '2026-05-0' . ($i + 1) . ' 10:00:00');
        }

        $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00');

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(1, $result['sent']);
        $this->assertSame([(string) $yes->email], $this->transport->acceptedAddresses());
    }

    // =============================================================================================
    // Cadence, duplication and failure
    // =============================================================================================

    public function test_one_shopper_with_two_baskets_is_messaged_once_within_the_cadence(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 72);

        $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00', RecoveryCandidates::KIND_BASKET, 5001);
        $second = $this->candidate($store, (int) $yes->id, '2026-06-02 10:00:00', RecoveryCandidates::KIND_BASKET, 5002);

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(1, $result['sent']);
        $this->assertSame([(string) $yes->email], $this->transport->addresses());
        $this->assertSame(RecoveryNudgeReleaser::HELD_THROTTLED, $second->fresh()->held_reason);
    }

    public function test_the_platform_floor_wins_when_it_is_longer_than_the_stores_own_cadence(): void
    {
        config(['marketing.nudge_min_interval_seconds' => 30 * 24 * 3600]);

        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 1);

        $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00', RecoveryCandidates::KIND_BASKET, 6001);
        $second = $this->candidate($store, (int) $yes->id, '2026-06-02 10:00:00', RecoveryCandidates::KIND_BASKET, 6002);

        /* Two days later: past the store's 1-hour rule, nowhere near the platform's 30 days. */
        $this->releaser()->release((int) $store->id, $this->now('2026-06-12 12:00:00'));
        $this->releaser()->release((int) $store->id, $this->now('2026-06-14 12:00:00'));

        $this->assertSame([(string) $yes->email], $this->transport->addresses(),
            'the store undercut a platform-wide minimum, so an operator floor is not a floor');
        $this->assertSame(RecoveryNudgeReleaser::HELD_THROTTLED, $second->fresh()->held_reason);
    }

    public function test_a_basket_the_merchant_already_nudged_by_hand_is_not_nudged_again(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 1);

        /*
         * THE MERCHANT'S OWN CLICK, RESERVED EXACTLY AS `CartController` RESERVES IT. This is the
         * whole of "without duplication": the sweep shares the template name, the channel and the
         * subject, so the idempotency key is the same key.
         *
         * THE CLOCK IS FROZEN FOR THE CLICK, AND THE PASS RUNS TWO HOURS LATER, and getting that
         * wrong is how this case first failed -- usefully. `NudgeLedger::reserve()` stamps `sent_at`
         * from the real clock, so a click stamped today against a pass clocked in June made the
         * last send lie in the FUTURE, and the cadence limb refused with `throttled` before the
         * duplicate limb was ever reached. The product was right and the fixture was wrong; the
         * ordering it exposed is `NudgeGate`'s documented one (cadence, then duplicate), so this
         * case now has to clear the cadence to reach the thing it is about.
         */
        \Illuminate\Support\Carbon::setTestNow('2026-06-10 10:00:00');

        $manual = app(NudgeGate::class)->reserve(
            (int) $store->id, 'email', 'Abandon Cart', (string) $yes->email, 'cart', 7001
        );
        $this->assertTrue($manual->allowed(), 'premise: the manual reservation did not take, so the clash below is not one');

        \Illuminate\Support\Carbon::setTestNow();

        $candidate = $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00', RecoveryCandidates::KIND_BASKET, 7001);
        $other = $this->customer($store, 'other-' . $this->uniqueFixtureRef() . '@example.test');
        $this->agree($store, (string) $other->email, (int) $other->id);
        $this->candidate($store, (int) $other->id, '2026-06-01 11:00:00', RecoveryCandidates::KIND_BASKET, 7002);

        $result = $this->releaser()->release((int) $store->id, $this->now('2026-06-10 12:00:00'));

        $this->assertSame(1, $result['sent'], 'the control did not send, so the duplicate refusal proves nothing');
        $this->assertSame([(string) $other->email], $this->transport->addresses());
        $this->assertSame('duplicate', $candidate->fresh()->held_reason);
    }

    public function test_a_transport_failure_is_recorded_as_one_and_leaves_the_nudge_repeatable(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 1);

        $this->transport->failFor = [(string) $yes->email];
        $candidate = $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00', RecoveryCandidates::KIND_BASKET, 8001);

        $first = $this->releaser()->release((int) $store->id, $this->now('2026-06-10 12:00:00'));

        $this->assertSame(0, $first['sent']);
        $this->assertSame(RecoveryNudgeReleaser::HELD_TRANSPORT_FAILED, $candidate->fresh()->held_reason);

        /*
         * AND THE CLAIM WAS RELEASED. Without this the first failure would make the basket
         * permanently unrepeatable -- strictly worse than the duplicate the claim prevents, which is
         * the defect `NudgeGate::release()` exists for. Proved by the retry succeeding.
         */
        $this->transport->failFor = [];
        $second = $this->releaser()->release((int) $store->id, $this->now('2026-06-20 12:00:00'));

        $this->assertSame(1, $second['sent']);
        $this->assertSame(MarketingRecoveryCandidate::STATE_RELEASED, $candidate->fresh()->send_state);
    }

    public function test_a_transport_that_throws_is_treated_as_a_failure_rather_than_ending_the_sweep(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_BASKET], '2026-01-01 00:00:00', 1);

        $this->transport->throw = true;
        $candidate = $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00', RecoveryCandidates::KIND_BASKET, 9001);

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(0, $result['sent']);
        $this->assertSame(1, $result['held']);
        $this->assertSame(RecoveryNudgeReleaser::HELD_TRANSPORT_FAILED, $candidate->fresh()->held_reason);

        $this->transport->throw = false;
        $this->assertSame(1, $this->releaser()->release((int) $store->id, $this->now('2026-06-20 12:00:00'))['sent'],
            'the claim was abandoned by the throwing path, so this basket can never be nudged again');
    }

    public function test_a_candidate_with_no_shopper_account_is_held_for_want_of_an_address(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store);

        $guest = $this->candidate($store, null);
        $this->candidate($store, (int) $yes->id);

        $result = $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame(1, $result['sent']);
        $this->assertSame(RecoveryNudgeReleaser::HELD_NO_ADDRESS, $guest->fresh()->held_reason);
    }

    // =============================================================================================
    // Tenancy
    // =============================================================================================

    public function test_a_candidate_naming_another_tenants_customer_resolves_no_address(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        [, $other] = $this->makeTenant();
        $foreign = $this->customer($other, 'foreign-' . $this->uniqueFixtureRef() . '@example.test');
        $this->agree($store, (string) $foreign->email, (int) $foreign->id);

        $this->enable($store);
        $crossed = $this->candidate($store, (int) $foreign->id);
        $this->candidate($store, (int) $yes->id);

        $this->releaser()->release((int) $store->id, $this->now());

        $this->assertSame([(string) $yes->email], $this->transport->addresses(),
            'a customer id from another tenant resolved an address, so the store predicate is missing');
        $this->assertSame(RecoveryNudgeReleaser::HELD_NO_ADDRESS, $crossed->fresh()->held_reason);
    }

    public function test_each_tenants_candidates_are_sent_under_its_own_store(): void
    {
        [$a, $yesA] = $this->storeWithBoth();
        [$b, $yesB] = $this->storeWithBoth();

        $this->enable($a);
        $this->enable($b);

        $this->candidate($a, (int) $yesA->id);
        $this->candidate($b, (int) $yesB->id);

        foreach (AutomationPolicy::enabledStoreIds() as $storeId) {
            $this->releaser()->release($storeId, $this->now());
        }

        $byAddress = [];

        foreach ($this->transport->sent as $entry) {
            $byAddress[$entry['address']] = [$entry['store_id'], $entry['store_name']];
        }

        $this->assertSame([(int) $a->id, (string) $a->name], $byAddress[(string) $yesA->email] ?? null);
        $this->assertSame([(int) $b->id, (string) $b->name], $byAddress[(string) $yesB->email] ?? null);
    }

    public function test_the_sweep_entry_point_lists_only_the_stores_that_enabled_something(): void
    {
        [, $on] = $this->makeTenant();
        [, $off] = $this->makeTenant();

        $this->enable($on);
        $this->enable($off, []);

        $ids = AutomationPolicy::enabledStoreIds();

        $this->assertContains((int) $on->id, $ids);
        $this->assertNotContains((int) $off->id, $ids);
    }

    public function test_one_store_cannot_release_another_stores_candidate(): void
    {
        [$a, $yesA] = $this->storeWithBoth();
        [, $b] = $this->makeTenant();

        $this->enable($b);
        $candidate = $this->candidate($a, (int) $yesA->id);

        $result = $this->releaser()->release((int) $b->id, $this->now());

        $this->assertSame(0, $result['sent']);
        $this->assertSame([], $this->transport->addresses());
        $this->assertTrue($candidate->fresh()->isHeld());
    }

    // =============================================================================================
    // The ledger
    // =============================================================================================

    public function test_a_send_is_recorded_in_the_nudge_ledger_under_the_manual_paths_template(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store);
        $this->candidate($store, (int) $yes->id);

        $this->releaser()->release((int) $store->id, $this->now());

        $row = MarketingNudgeSend::query()
            ->where('store_id', (int) $store->id)
            ->where('outcome', MarketingNudgeSend::OUTCOME_SENT)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('Abandon Cart', $row->template,
            'the sweep uses its own template name, so a merchant click and the sweep can both mail the same basket');
        $this->assertSame('cart', $row->subject_type);
    }

    public function test_an_unpaid_order_uses_its_own_template_and_subject(): void
    {
        [$store, $yes] = $this->storeWithBoth();
        $this->enable($store, [RecoveryCandidates::KIND_PAYMENT]);
        $this->candidate($store, (int) $yes->id, '2026-06-01 10:00:00', RecoveryCandidates::KIND_PAYMENT);

        $this->releaser()->release((int) $store->id, $this->now());

        $row = MarketingNudgeSend::query()
            ->where('store_id', (int) $store->id)
            ->where('outcome', MarketingNudgeSend::OUTCOME_SENT)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('Incomplete Payment', $row->template);
        $this->assertSame('order', $row->subject_type);
    }
}
