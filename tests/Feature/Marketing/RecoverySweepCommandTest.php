<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\MarketingRecoveryCandidate;
use App\Services\Marketing\ConsentLedger;
use App\Support\Marketing\AutomationPolicy;
use App\Support\Marketing\Channel;
use App\Support\Marketing\RecoveryCandidates;
use App\Support\Marketing\RecoveryNudgeTransport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\RecordingRecoveryNudgeTransport;

/**
 * `MKT-007` — THE SWEEP ITSELF: `marketing:release-recovery-nudges`.
 *
 * {@see RecoveryReleaseSendTest} drives the releaser directly, one store at a time. This drives the
 * COMMAND, which is the thing the scheduler runs, and the difference is the part that has gone wrong
 * in this codebase before: a console caller resolves NO tenant and `null_tenant => 'open'` means a
 * global scope adds no predicate at all, so a command that took its store from anywhere but the
 * row would mail every tenant's shoppers under one store's name.
 *
 * TWO TENANTS IN EVERY CASE, because with one store a missing predicate is invisible -- the
 * canonical false reading in this project's own record.
 */
final class RecoverySweepCommandTest extends SecurityTestCase
{
    use RefreshDatabase;

    private RecordingRecoveryNudgeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('marketing_recovery_candidates');
        $this->requireTable('marketing_nudge_sends');

        Mail::fake();

        $this->transport = new RecordingRecoveryNudgeTransport();
        $this->app->instance(RecoveryNudgeTransport::class, $this->transport);
    }

    private function shopper($store, string $label): Customer
    {
        $customer = Customer::forceCreate([
            'first_name' => 'Sweep',
            'last_name' => 'Fixture',
            'email' => $label . '-' . $this->uniqueFixtureRef() . '@example.test',
            'store_id' => $store->id,
            'status' => 1,
        ]);

        app(ConsentLedger::class)->grant(
            (int) $store->id, Channel::Email, (string) $customer->email, 'test_fixture', [], (int) $customer->id
        );

        return $customer;
    }

    private function enable($store, bool $on = true): void
    {
        $enabled = [];

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            $enabled[$kind] = $on && $kind === RecoveryCandidates::KIND_BASKET;
        }

        AutomationPolicy::saveFor((int) $store->id, 1, $enabled, 72, null, null, 20, CarbonImmutable::parse('2026-01-01 00:00:00'));
    }

    private function candidate($store, int $customerId): MarketingRecoveryCandidate
    {
        $row = new MarketingRecoveryCandidate();
        $row->store_id = (int) $store->id;
        $row->kind = RecoveryCandidates::KIND_BASKET;
        $row->subject_type = 'cart';
        $row->subject_id = random_int(1000, 99999);
        $row->customer_id = $customerId;
        $row->detected_at = CarbonImmutable::parse('2026-06-01 10:00:00');
        $row->send_state = MarketingRecoveryCandidate::STATE_HELD;
        $row->held_reason = MarketingRecoveryCandidate::HELD_CONSENT_OFF;
        $row->save();

        return $row;
    }

    public function test_the_sweep_says_so_when_no_store_has_enabled_it(): void
    {
        [, $store] = $this->makeTenant();
        $this->candidate($store, (int) $this->shopper($store, 'quiet')->id);

        $this->artisan('marketing:release-recovery-nudges')
            ->expectsOutputToContain('No store has enabled recovery automation')
            ->assertExitCode(0);

        $this->assertSame([], $this->transport->addresses());
        Mail::assertNothingSent();
    }

    public function test_the_sweep_sends_each_tenants_candidate_under_its_own_store(): void
    {
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        $shopperA = $this->shopper($a, 'tenant-a');
        $shopperB = $this->shopper($b, 'tenant-b');

        $this->enable($a);
        $this->enable($b);

        $this->candidate($a, (int) $shopperA->id);
        $this->candidate($b, (int) $shopperB->id);

        $this->artisan('marketing:release-recovery-nudges')->assertExitCode(0);

        $byAddress = [];

        foreach ($this->transport->sent as $entry) {
            $byAddress[$entry['address']] = $entry['store_id'];
        }

        $this->assertSame((int) $a->id, $byAddress[(string) $shopperA->email] ?? null);
        $this->assertSame((int) $b->id, $byAddress[(string) $shopperB->email] ?? null);
        $this->assertCount(2, $byAddress);
        Mail::assertNothingSent();
    }

    public function test_the_sweep_leaves_a_store_that_has_not_enabled_it_alone(): void
    {
        [, $on] = $this->makeTenant();
        [, $off] = $this->makeTenant();

        $shopperOn = $this->shopper($on, 'enabled');
        $shopperOff = $this->shopper($off, 'disabled');

        $this->enable($on);
        $this->enable($off, false);

        $this->candidate($on, (int) $shopperOn->id);
        $untouched = $this->candidate($off, (int) $shopperOff->id);

        $this->artisan('marketing:release-recovery-nudges')->assertExitCode(0);

        $this->assertSame([(string) $shopperOn->email], $this->transport->addresses(),
            'a store that never switched automation on had its shoppers messaged');
        $this->assertTrue($untouched->fresh()->isHeld());
    }

    public function test_the_sweep_reports_what_each_store_did(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopper($store, 'reported');
        $this->enable($store);
        $this->candidate($store, (int) $shopper->id);

        /*
         * THE OUTPUT IS THE ONLY WINDOW ON A SWEEP NOBODY WATCHES. A command whose sole output is a
         * total is indistinguishable from one that is silently refusing everything -- which is the
         * state this feature spent a release in, and the reason the per-store line names the pass
         * outcome rather than just a count.
         */
        $this->artisan('marketing:release-recovery-nudges')
            ->expectsOutputToContain('store ' . $store->id . ': ran, sent 1')
            ->expectsOutputToContain('1 sent across 1 store(s)')
            ->assertExitCode(0);
    }
}
