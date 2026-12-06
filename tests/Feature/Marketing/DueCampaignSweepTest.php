<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Services\Marketing\ConsentLedger;
use App\Support\Marketing\CampaignStatus;
use App\Support\Marketing\Campaigns;
use App\Support\Marketing\CampaignTransport;
use App\Support\Marketing\Channel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\RecordingCampaignTransport;

/**
 * `P05-09` — `marketing:send-due-campaigns`: THE SCHEDULE FIRES, AND ONLY FOR WHAT IS DUE.
 *
 * THE CASES THAT MATTER HERE ARE THE MULTI-TENANT ONES, because this is the only entry point in the
 * feature that resolves no tenant: `Campaigns::due()` is the one method with no store predicate, and
 * a command that read `getCurrentStore()` would answer for the DEFAULT `web` guard with nobody signed
 * in (CLAUDE.md §1) and send every store's campaign under store 1's name. So two tenants are driven
 * at once and each message is asserted to carry its own store.
 *
 * AND THE NEGATIVE: a campaign that is NOT due must not go, which is the whole point of a schedule.
 * A test that only drove a due one would pass against a command that sent everything.
 *
 * NOTHING LEAVES THIS CONTAINER: the transport is rebound and `Mail::fake()` is asserted.
 */
final class DueCampaignSweepTest extends SecurityTestCase
{
    use RefreshDatabase;

    private RecordingCampaignTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('marketing_campaigns');
        $this->requireTable('marketing_consent_events');

        Mail::fake();

        $this->transport = new RecordingCampaignTransport();
        $this->app->instance(CampaignTransport::class, $this->transport);
    }

    private function consentingCustomer($store, string $email): void
    {
        $customer = Customer::forceCreate([
            'first_name' => 'Due',
            'last_name' => 'Fixture',
            'email' => $email,
            'store_id' => $store->id,
            'status' => 1,
        ]);

        app(ConsentLedger::class)->grant((int) $store->id, Channel::Email, $email, 'test_fixture', [], (int) $customer->id);
    }

    private function scheduled($store, string $name, \DateTimeInterface $at): int
    {
        $id = Campaigns::createDraft((int) $store->id, 1, $name, $name, $name, null, null);

        /*
         * WRITTEN THROUGH THE REPOSITORY'S OWN SCHEDULER rather than by a raw update, so the fixture
         * cannot put the row into a state the product cannot reach. `schedule()` refuses a row that
         * is not the store's or is not editable, which is also a premise worth having.
         */
        $this->assertTrue(Campaigns::schedule((int) $store->id, $id, $at), 'the fixture could not schedule');

        return $id;
    }

    public function test_premise_the_command_is_registered_and_the_schedule_names_it(): void
    {
        $this->artisan('marketing:send-due-campaigns')->assertExitCode(0);

        $this->assertStringContainsString(
            "Schedule::command('marketing:send-due-campaigns')",
            (string) file_get_contents(base_path('routes/console.php')),
            'the command exists but nothing runs it, so a scheduled campaign would never go'
        );
    }

    public function test_a_due_campaign_is_sent_and_a_future_one_is_not(): void
    {
        [, $store] = $this->makeTenant();

        $this->consentingCustomer($store, 'due@example.test');

        $due = $this->scheduled($store, 'Due now', now()->subMinute());
        $later = $this->scheduled($store, 'Due later', now()->addDay());

        $this->artisan('marketing:send-due-campaigns')->assertExitCode(0);

        $this->assertSame(CampaignStatus::Sent->value, (string) Campaigns::find((int) $store->id, $due)->status);
        $this->assertSame(CampaignStatus::Scheduled->value, (string) Campaigns::find((int) $store->id, $later)->status,
            'a campaign that is not due yet was sent, so the schedule means nothing');

        $this->assertSame(['due@example.test'], $this->transport->acceptedAddresses());
        $this->assertSame(1, DB::table(Campaigns::RECIPIENTS_TABLE)->where('campaign_id', $due)->count());
        $this->assertSame(0, DB::table(Campaigns::RECIPIENTS_TABLE)->where('campaign_id', $later)->count());

        Mail::assertNothingSent();
    }

    public function test_each_tenants_campaign_is_sent_with_its_own_store(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->consentingCustomer($storeA, 'a@example.test');
        $this->consentingCustomer($storeB, 'b@example.test');

        $this->scheduled($storeA, 'A', now()->subMinute());
        $this->scheduled($storeB, 'B', now()->subMinute());

        $this->artisan('marketing:send-due-campaigns')->assertExitCode(0);

        $byAddress = [];

        foreach ($this->transport->sent as $entry) {
            $byAddress[$entry['address']] = [$entry['store_id'], $entry['store_name']];
        }

        $this->assertSame([(int) $storeA->id, (string) $storeA->name], $byAddress['a@example.test'] ?? null,
            'store A\'s recipient was sent under the wrong store');
        $this->assertSame([(int) $storeB->id, (string) $storeB->name], $byAddress['b@example.test'] ?? null,
            'store B\'s recipient was sent under the wrong store');

        $this->assertCount(2, $this->transport->sent, 'a tenant\'s campaign reached the other tenant\'s customer');
    }

    public function test_a_draft_is_never_swept(): void
    {
        [, $store] = $this->makeTenant();

        $this->consentingCustomer($store, 'draft@example.test');

        $draft = Campaigns::createDraft((int) $store->id, 1, 'Draft', 'S', 'B', null, null);

        $this->artisan('marketing:send-due-campaigns')->assertExitCode(0);

        $this->assertSame(CampaignStatus::Draft->value, (string) Campaigns::find((int) $store->id, $draft)->status);
        $this->assertSame([], $this->transport->addresses(), 'an unscheduled draft was sent by the sweep');
    }

    public function test_a_cancelled_schedule_is_never_swept(): void
    {
        [, $store] = $this->makeTenant();

        $this->consentingCustomer($store, 'cancelled@example.test');

        $id = $this->scheduled($store, 'Cancelled', now()->subMinute());

        $this->assertTrue(Campaigns::cancel((int) $store->id, $id));

        $this->artisan('marketing:send-due-campaigns')->assertExitCode(0);

        $this->assertSame(CampaignStatus::Cancelled->value, (string) Campaigns::find((int) $store->id, $id)->status);
        $this->assertSame([], $this->transport->addresses(), 'a cancelled campaign was sent by the sweep');
    }

    public function test_running_the_sweep_twice_sends_nothing_twice(): void
    {
        [, $store] = $this->makeTenant();

        $this->consentingCustomer($store, 'once@example.test');

        $this->scheduled($store, 'Once', now()->subMinute());

        $this->artisan('marketing:send-due-campaigns')->assertExitCode(0);
        $this->artisan('marketing:send-due-campaigns')->assertExitCode(0);

        $this->assertCount(1, $this->transport->addresses(), 'the second sweep messaged somebody again');
    }
}
