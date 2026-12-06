<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\CustomerSegmentMember;
use App\Services\Marketing\CampaignSender;
use App\Services\Marketing\ConsentLedger;
use App\Support\Marketing\CampaignAudience;
use App\Support\Marketing\CampaignOutcome;
use App\Support\Marketing\CampaignStatus;
use App\Support\Marketing\Campaigns;
use App\Support\Marketing\Channel;
use App\Support\Marketing\ContactAddress;
use App\Support\Marketing\CampaignTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\RecordingCampaignTransport;

/**
 * `P05-09` / `MKT-008` — THE SEND PATH: CONSENT IS HONOURED, NOT MERELY RECORDED.
 * =================================================================================================
 *
 * THE DECISIVE ASSERTION IN THIS FILE IS NEGATIVE AND IT IS ASSERTED AGAINST THE TRANSPORT, not
 * against a count. "The screen said 3 excluded" can be right for the wrong reason; "the transport
 * was never handed that address" cannot. {@see RecordingCampaignTransport} records every address it
 * is given, accepted or refused, so an exclusion that leaked would show up as an extra entry.
 *
 * AND EVERY NEGATIVE CASE HAS A POSITIVE CONTROL IN THE SAME FIXTURE. The project skill's traps 1,
 * 3 and 13: a refusal assertion is satisfied by a handler that never ran, a premise that was never
 * met, or a fixture an earlier request consumed. So each store in these tests holds BOTH a consenting
 * contact and a non-consenting one, and the consenting one must arrive — which proves the pipeline
 * was alive at the moment the other was refused.
 *
 * AND EACH EXCLUSION IS ASSERTED BY ITS REASON, not by its count. Trap 14: "nothing was sent" is
 * also what a crash, an earlier rule or a missing fixture produces, and a mutant that changes WHICH
 * rule refuses — withdrawn read as no-consent, say — is invisible to a test that asks only whether.
 *
 * NOTHING LEAVES THIS CONTAINER. Two independent stops, and the test asserts the second as a premise
 * rather than trusting it: the transport is rebound to a recording fake, and `Mail::fake()` holds the
 * mail path shut as well so a future code path that reached the mailer directly would be visible
 * here instead of on the network.
 */
final class CampaignSendTest extends SecurityTestCase
{
    use RefreshDatabase;

    private RecordingCampaignTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('marketing_campaigns');
        $this->requireTable('marketing_consent_events');

        /*
         * BOTH STOPS, AND `Mail::fake()` IS NOT BELT AND BRACES HERE -- it is the assertion in
         * `test_premise_no_mail_path_is_live_in_this_test` below. A test that only rebound the
         * transport would pass while a second, unnoticed sender mailed from the same request.
         */
        Mail::fake();

        $this->transport = new RecordingCampaignTransport();
        $this->app->instance(CampaignTransport::class, $this->transport);
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(): array
    {
        return $this->makeTenant();
    }

    private function customer($store, string $email): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Camp',
            'last_name' => 'Fixture',
            'email' => $email,
            'store_id' => $store->id,
            'status' => 1,
        ]);
    }

    private function ledger(): ConsentLedger
    {
        return app(ConsentLedger::class);
    }

    private function agree($store, string $email, ?int $customerId = null): void
    {
        $this->ledger()->grant((int) $store->id, Channel::Email, $email, 'test_fixture', [], $customerId);
    }

    private function campaign($store, ?int $segmentId = null): int
    {
        return Campaigns::createDraft(
            (int) $store->id,
            1,
            'Spring offer',
            'Our spring offer',
            "Hello.\n\nThere is 10% off this week.",
            $segmentId,
            $segmentId === null ? null : 'A segment',
        );
    }

    private function sender(): CampaignSender
    {
        return new CampaignSender(app(CampaignAudience::class), $this->transport);
    }

    /**
     * @return array<string, string> contact mask => reason, for every EXCLUDED row of one campaign
     */
    private function exclusions(int $storeId, int $campaignId): array
    {
        $out = [];

        foreach (DB::table(Campaigns::RECIPIENTS_TABLE)
            ->where('store_id', $storeId)
            ->where('campaign_id', $campaignId)
            ->where('outcome', CampaignOutcome::EXCLUDED)
            ->get() as $row) {
            $out[(string) ($row->contact_mask ?? 'none')] = (string) $row->reason;
        }

        return $out;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises. Each of these, if false, makes every assertion below vacuous.
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_no_mail_path_is_live_in_this_test(): void
    {
        [, $store] = $this->tenant();

        $yes = $this->customer($store, 'premise-yes@example.test');
        $this->agree($store, 'premise-yes@example.test', (int) $yes->id);

        $counts = $this->sender()->send((int) $store->id, $this->campaign($store));

        $this->assertNotNull($counts, 'the send did not run, so this premise proves nothing');
        $this->assertSame(1, $counts[CampaignOutcome::SENT], 'the consenting contact did not arrive');

        /*
         * THE POINT: the recording transport saw it and the MAILER did not. A send that reached the
         * mailer would be a second path out of this container, which is what this asserts is absent.
         */
        Mail::assertNothingSent();
    }

    public function test_premise_the_consent_ledger_really_distinguishes_the_three_states(): void
    {
        [, $store] = $this->tenant();

        $this->agree($store, 'granted@example.test');
        $this->ledger()->withdraw((int) $store->id, Channel::Email, 'gone@example.test', 'test_fixture');
        $this->ledger()->suppress((int) $store->id, Channel::Email, 'bounced@example.test', 'test_fixture');

        $audience = app(CampaignAudience::class);

        $this->assertSame(
            CampaignOutcome::SENT,
            $audience->decide((int) $store->id, 1, 'granted@example.test')['outcome'],
            'a granted contact is not eligible, so every exclusion assertion below is meaningless'
        );

        $this->assertSame(
            CampaignOutcome::REASON_WITHDRAWN,
            $audience->decide((int) $store->id, 2, 'gone@example.test')['reason']
        );

        $this->assertSame(
            CampaignOutcome::REASON_SUPPRESSED,
            $audience->decide((int) $store->id, 3, 'bounced@example.test')['reason']
        );

        $this->assertSame(
            CampaignOutcome::REASON_NO_CONSENT,
            $audience->decide((int) $store->id, 4, 'never-asked@example.test')['reason']
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The requirement: an unsubscribed contact is EXCLUDED, provably.
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_contact_who_unsubscribed_is_never_handed_to_the_transport(): void
    {
        [, $store] = $this->tenant();

        $yes = $this->customer($store, 'still-in@example.test');
        $no = $this->customer($store, 'opted-out@example.test');

        $this->agree($store, 'still-in@example.test', (int) $yes->id);

        // Agreed, then changed their mind. The ledger's latest word is what decides.
        $this->agree($store, 'opted-out@example.test', (int) $no->id);
        $this->ledger()->withdraw((int) $store->id, Channel::Email, 'opted-out@example.test', 'test_fixture', [], (int) $no->id);

        $campaignId = $this->campaign($store);

        $counts = $this->sender()->send((int) $store->id, $campaignId);

        $this->assertNotNull($counts);

        // THE NEGATIVE, AGAINST THE TRANSPORT ITSELF.
        $this->assertNotContains('opted-out@example.test', $this->transport->addresses(),
            'a contact who unsubscribed was handed to the campaign transport');

        // THE POSITIVE CONTROL, in the same fixture and the same request: the pipeline was alive.
        $this->assertSame(['still-in@example.test'], $this->transport->acceptedAddresses(),
            'the consenting contact did not arrive, so the exclusion above may be a dead pipeline');

        // AND THE REASON, not just the count.
        $this->assertSame(
            ['o***@example.test' => CampaignOutcome::REASON_WITHDRAWN],
            $this->exclusions((int) $store->id, $campaignId),
            'the exclusion was recorded without the reason it happened for, or under the wrong one'
        );

        $this->assertSame(1, $counts[CampaignOutcome::SENT]);
        $this->assertSame(1, $counts[CampaignOutcome::EXCLUDED]);
        $this->assertSame(0, $counts[CampaignOutcome::FAILED]);
    }

    public function test_a_contact_who_never_agreed_is_excluded_and_the_reason_says_so(): void
    {
        [, $store] = $this->tenant();

        $yes = $this->customer($store, 'agreed@example.test');
        $this->customer($store, 'never-asked@example.test');
        $this->agree($store, 'agreed@example.test', (int) $yes->id);

        $campaignId = $this->campaign($store);

        $this->sender()->send((int) $store->id, $campaignId);

        $this->assertSame(['agreed@example.test'], $this->transport->acceptedAddresses());
        $this->assertSame(
            ['n***@example.test' => CampaignOutcome::REASON_NO_CONSENT],
            $this->exclusions((int) $store->id, $campaignId)
        );
    }

    public function test_a_suppressed_contact_is_excluded_even_after_a_later_agreement(): void
    {
        [, $store] = $this->tenant();

        $yes = $this->customer($store, 'ok@example.test');
        $bad = $this->customer($store, 'complained@example.test');

        $this->agree($store, 'ok@example.test', (int) $yes->id);

        $this->ledger()->suppress((int) $store->id, Channel::Email, 'complained@example.test', 'test_fixture', [], (int) $bad->id);
        // A tick on a form cannot undo a complaint -- `ConsentState::after()`. Driven, not assumed.
        $this->agree($store, 'complained@example.test', (int) $bad->id);

        $campaignId = $this->campaign($store);

        $this->sender()->send((int) $store->id, $campaignId);

        $this->assertNotContains('complained@example.test', $this->transport->addresses());
        $this->assertSame(['ok@example.test'], $this->transport->acceptedAddresses());
        $this->assertSame(
            ['c***@example.test' => CampaignOutcome::REASON_SUPPRESSED],
            $this->exclusions((int) $store->id, $campaignId)
        );
    }

    public function test_a_customer_with_no_usable_address_is_excluded_with_its_own_reason(): void
    {
        [, $store] = $this->tenant();

        $yes = $this->customer($store, 'reachable@example.test');
        $this->agree($store, 'reachable@example.test', (int) $yes->id);

        // Not an address at all. `ContactAddress::normalise()` refuses it, so no hash exists for it.
        $this->customer($store, 'not-an-address');

        $campaignId = $this->campaign($store);

        $this->sender()->send((int) $store->id, $campaignId);

        $this->assertSame(['reachable@example.test'], $this->transport->acceptedAddresses());
        $this->assertSame(
            ['none' => CampaignOutcome::REASON_ADDRESS_UNUSABLE],
            $this->exclusions((int) $store->id, $campaignId),
            'a customer with no usable address was not recorded, or was recorded under a consent reason'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Duplication, failure, and the two things a merchant must not confuse
     * ---------------------------------------------------------------------------------------------
     */

    public function test_two_customers_sharing_an_address_receive_one_message(): void
    {
        [, $store] = $this->tenant();

        // A household that registered twice. Consent belongs to the ADDRESS, not to the row.
        $first = $this->customer($store, 'household@example.test');
        $this->customer($store, 'HOUSEHOLD@example.test');

        $this->agree($store, 'household@example.test', (int) $first->id);

        $campaignId = $this->campaign($store);

        $counts = $this->sender()->send((int) $store->id, $campaignId);

        $this->assertSame(['household@example.test'], $this->transport->acceptedAddresses(),
            'the same address was messaged twice');
        $this->assertSame(1, $counts[CampaignOutcome::SENT]);

        /*
         * ONE ROW, NOT TWO, AND NO STORED `already_recorded`. THIS ASSERTION WAS WRITTEN THE OTHER
         * WAY ROUND AND FAILED, which is the useful half: the duplicate's decision carries the SAME
         * contact hash as the contact it duplicates, so the unique index on
         * (`campaign_id`, `contact_hash`) makes `insertOrIgnore` write nothing. That is the right
         * behaviour -- it keeps `excluded_count` a count of PEOPLE left out rather than of customer
         * rows -- and the constant's docblock now says so instead of implying a row exists.
         */
        $this->assertSame([], $this->exclusions((int) $store->id, $campaignId),
            'a duplicate address produced a second recipient row, so the counts count rows and not people');
        $this->assertSame(1, DB::table(Campaigns::RECIPIENTS_TABLE)->where('campaign_id', $campaignId)->count());
        $this->assertSame(0, $counts[CampaignOutcome::EXCLUDED]);

        /*
         * AND THE OTHER HALF: the merchant is still TOLD, in the preview, which is where the
         * information is useful and where it costs nothing. The audience's own decision carries the
         * reason even though no row does.
         */
        $decisions = app(CampaignAudience::class)->resolve((int) $store->id, null);

        $this->assertSame(
            [CampaignOutcome::REASON_ALREADY_RECORDED],
            array_values(array_filter(array_column($decisions, 'reason'))),
            'the preview cannot tell a merchant that two of their customers share one address'
        );
    }

    public function test_a_transport_failure_is_recorded_as_failed_and_not_as_a_refusal(): void
    {
        [, $store] = $this->tenant();

        $a = $this->customer($store, 'arrives@example.test');
        $b = $this->customer($store, 'bounces@example.test');

        $this->agree($store, 'arrives@example.test', (int) $a->id);
        $this->agree($store, 'bounces@example.test', (int) $b->id);

        $this->transport->failFor = ['bounces@example.test'];

        $campaignId = $this->campaign($store);

        $counts = $this->sender()->send((int) $store->id, $campaignId);

        $this->assertSame(1, $counts[CampaignOutcome::SENT]);
        $this->assertSame(1, $counts[CampaignOutcome::FAILED]);
        $this->assertSame(0, $counts[CampaignOutcome::EXCLUDED],
            'a transport failure was filed as a consent exclusion, which is the one thing these two must not be confused for');

        $failed = DB::table(Campaigns::RECIPIENTS_TABLE)
            ->where('campaign_id', $campaignId)
            ->where('outcome', CampaignOutcome::FAILED)
            ->first();

        $this->assertNotNull($failed);
        $this->assertSame(CampaignOutcome::REASON_TRANSPORT_FAILED, $failed->reason);
        $this->assertNull($failed->sent_at, 'a failed message kept a sent_at, so the record claims it went');
    }

    public function test_a_transport_that_throws_does_not_end_the_campaign(): void
    {
        [, $store] = $this->tenant();

        $a = $this->customer($store, 'one@example.test');
        $b = $this->customer($store, 'two@example.test');

        $this->agree($store, 'one@example.test', (int) $a->id);
        $this->agree($store, 'two@example.test', (int) $b->id);

        $this->transport->throw = true;

        $campaignId = $this->campaign($store);

        $counts = $this->sender()->send((int) $store->id, $campaignId);

        $this->assertNotNull($counts, 'the sender let the transport exception out');
        $this->assertSame(0, $counts[CampaignOutcome::SENT]);
        $this->assertSame(2, $counts[CampaignOutcome::FAILED],
            'the first exception ended the run, so the second recipient was never attempted');
        $this->assertSame(CampaignStatus::Sent->value, (string) Campaigns::find((int) $store->id, $campaignId)->status);
    }

    public function test_a_second_send_of_the_same_campaign_messages_nobody_again(): void
    {
        [, $store] = $this->tenant();

        $a = $this->customer($store, 'once@example.test');
        $this->agree($store, 'once@example.test', (int) $a->id);

        $campaignId = $this->campaign($store);

        $this->sender()->send((int) $store->id, $campaignId);

        $this->assertCount(1, $this->transport->addresses());

        // Already `sent`, so the claim fails and `null` says "this run did not own the send".
        $this->assertNull($this->sender()->send((int) $store->id, $campaignId),
            'a sent campaign was sendable again');
        $this->assertCount(1, $this->transport->addresses(),
            'a second send messaged somebody a second time');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Tenancy
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_campaign_reaches_only_its_own_tenants_customers(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $a = $this->customer($storeA, 'mine@example.test');
        $b = $this->customer($storeB, 'theirs@example.test');

        $this->agree($storeA, 'mine@example.test', (int) $a->id);
        // Store B's contact agreed too -- in STORE B. Consent is per store, and so is the audience.
        $this->agree($storeB, 'theirs@example.test', (int) $b->id);

        $campaignId = $this->campaign($storeA);

        $this->sender()->send((int) $storeA->id, $campaignId);

        $this->assertSame(['mine@example.test'], $this->transport->acceptedAddresses(),
            'a campaign of store A reached a customer of store B');
    }

    public function test_the_other_tenant_cannot_send_this_campaign(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $a = $this->customer($storeA, 'a@example.test');
        $this->agree($storeA, 'a@example.test', (int) $a->id);

        $campaignId = $this->campaign($storeA);

        // Store B naming store A's campaign id: the repository's own predicate must answer nothing.
        $this->assertNull($this->sender()->send((int) $storeB->id, $campaignId));
        $this->assertSame([], $this->transport->addresses());

        // And the campaign is untouched -- not claimed, not left in `sending`.
        $this->assertSame(CampaignStatus::Draft->value, (string) Campaigns::find((int) $storeA->id, $campaignId)->status);
    }

    public function test_a_segment_belonging_to_another_tenant_reaches_nobody(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $a = $this->customer($storeA, 'a-side@example.test');
        $this->agree($storeA, 'a-side@example.test', (int) $a->id);

        $b = $this->customer($storeB, 'b-side@example.test');
        $this->agree($storeB, 'b-side@example.test', (int) $b->id);

        $foreign = new CustomerSegment();
        $foreign->name = 'B side';
        $foreign->kind = CustomerSegment::KIND_STATIC;
        $foreign->store_id = $storeB->id;
        $foreign->created_by = 1;
        $foreign->save();

        CustomerSegmentMember::forceCreate([
            'store_id' => $storeB->id,
            'segment_id' => $foreign->id,
            'customer_id' => $b->id,
            'created_at' => now(),
        ]);

        // Store A's campaign naming store B's segment. The dangerous reading is "no segment, so
        // everyone"; the right one is "no segment, so nobody".
        $campaignId = Campaigns::createDraft((int) $storeA->id, 1, 'X', 'X', 'X', (int) $foreign->id, 'B side');

        $counts = $this->sender()->send((int) $storeA->id, $campaignId);

        $this->assertNotNull($counts);
        $this->assertSame([], $this->transport->addresses(),
            'a campaign naming another tenant\'s segment reached somebody');
        $this->assertSame(0, $counts[CampaignOutcome::SENT]);
    }

    public function test_a_static_segment_narrows_the_audience(): void
    {
        [, $store] = $this->tenant();

        $in = $this->customer($store, 'in-segment@example.test');
        $out = $this->customer($store, 'out-of-segment@example.test');

        $this->agree($store, 'in-segment@example.test', (int) $in->id);
        $this->agree($store, 'out-of-segment@example.test', (int) $out->id);

        $segment = new CustomerSegment();
        $segment->name = 'Chosen few';
        $segment->kind = CustomerSegment::KIND_STATIC;
        $segment->store_id = $store->id;
        $segment->created_by = 1;
        $segment->save();

        CustomerSegmentMember::forceCreate([
            'store_id' => $store->id,
            'segment_id' => $segment->id,
            'customer_id' => $in->id,
            'created_at' => now(),
        ]);

        $campaignId = $this->campaign($store, (int) $segment->id);

        $this->sender()->send((int) $store->id, $campaignId);

        $this->assertSame(['in-segment@example.test'], $this->transport->acceptedAddresses(),
            'the segment did not narrow the audience, so a consenting non-member was messaged');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The record
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_recipient_table_stores_no_address(): void
    {
        [, $store] = $this->tenant();

        $a = $this->customer($store, 'private@example.test');
        $this->agree($store, 'private@example.test', (int) $a->id);

        $campaignId = $this->campaign($store);

        $this->sender()->send((int) $store->id, $campaignId);

        $row = DB::table(Campaigns::RECIPIENTS_TABLE)->where('campaign_id', $campaignId)->first();

        $this->assertNotNull($row);

        foreach ((array) $row as $column => $value) {
            $this->assertNotSame('private@example.test', $value,
                "the recipient row stores the real address in [{$column}], so a campaign report is a mailing list");
        }

        $this->assertSame(
            ContactAddress::hash((int) $store->id, Channel::Email, 'private@example.test'),
            (string) $row->contact_hash,
            'the contact hash is not the consent ledger\'s key, so the two cannot be joined'
        );

        $this->assertSame('p***@example.test', (string) $row->contact_mask);
    }

    public function test_the_stored_counts_agree_with_the_recipient_rows(): void
    {
        [, $store] = $this->tenant();

        $a = $this->customer($store, 'a@example.test');
        $b = $this->customer($store, 'b@example.test');
        $this->customer($store, 'c@example.test');

        $this->agree($store, 'a@example.test', (int) $a->id);
        $this->agree($store, 'b@example.test', (int) $b->id);

        $this->transport->failFor = ['b@example.test'];

        $campaignId = $this->campaign($store);

        $this->sender()->send((int) $store->id, $campaignId);

        $row = Campaigns::find((int) $store->id, $campaignId);

        $counted = Campaigns::countsFor((int) $store->id, $campaignId);

        // A FIGURE STORED TWICE IS ONLY SAFE WHEN SOMETHING CHECKS IT -- CLAUDE.md §4.1, applied to
        // four columns rather than to a document.
        $this->assertSame($counted[CampaignOutcome::SENT], (int) $row->sent_count);
        $this->assertSame($counted[CampaignOutcome::EXCLUDED], (int) $row->excluded_count);
        $this->assertSame($counted[CampaignOutcome::FAILED], (int) $row->failed_count);
        $this->assertSame($counted['eligible'], (int) $row->eligible_count);

        $this->assertSame(1, (int) $row->sent_count);
        $this->assertSame(1, (int) $row->failed_count);
        $this->assertSame(1, (int) $row->excluded_count);
        $this->assertSame(2, (int) $row->eligible_count, 'eligible is sent plus failed: a failure was eligible and did not arrive');
    }

    public function test_the_message_the_transport_is_handed_is_the_one_the_merchant_wrote(): void
    {
        [, $store] = $this->tenant();

        $a = $this->customer($store, 'reader@example.test');
        $this->agree($store, 'reader@example.test', (int) $a->id);

        $this->sender()->send((int) $store->id, $this->campaign($store));

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('Our spring offer', $this->transport->sent[0]['subject']);
        $this->assertSame("Hello.\n\nThere is 10% off this week.", $this->transport->sent[0]['body']);
        $this->assertSame((int) $store->id, $this->transport->sent[0]['store_id']);
        $this->assertSame((string) $store->name, $this->transport->sent[0]['store_name'],
            'the transport was handed the wrong store name, which is the shape a multi-tenant sweep gets wrong');
    }
}
