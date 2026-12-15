<?php

namespace Tests\Feature\Marketing;

use App\Services\Marketing\ConsentLedger;
use App\Services\Marketing\MarketingSendGate;
use App\Support\Marketing\CampaignOutcome;
use App\Support\Marketing\Channel;
use App\Support\Marketing\ConsentState;
use App\Support\Marketing\ContactAddress;
use App\Support\Marketing\MessageClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\RecordingCampaignTransport;

/**
 * `MKT-008` — A STATUS COLUMN IS NOT A RECORD OF AGREEMENT.
 * =================================================================================================
 *
 * THE OWNER'S RULING OF 2026-12-06, in its own words: *"`enforce` mode gates on an affirmative,
 * timestamped, sourced consent event for that address in that store, not superseded by a withdrawal.
 * A legacy or imported row with no affirmative event does not count."*
 *
 * WHAT WAS ALREADY TRUE, AND WHY THAT WAS NOT ENOUGH. `ConsentState::None` is not consent and never
 * was, so a contact nobody has recorded is already refused and an unsubscribed contact is already
 * refused. What the gate could NOT tell apart was a `granted` written by the product under the
 * contact's lock and a `granted` sitting in the projection with nothing behind it -- an import, a
 * seeder, a repair script. Both read as `granted`, and the gate read the column.
 *
 * SO EVERY CASE HERE DRIVES THE PROJECTION AND THE EVIDENCE APART, which no earlier test did: the
 * projection row is written RAW, exactly as an importer would write it, and the question is whether
 * the send path asks the evidence or the column.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS IS A DECISION ABOUT OUR OWN RECORDS
 * -------------------------------------------------------------------------------------------------
 *
 * It states what this product treats as a record of agreement before it sends on a merchant's
 * behalf. It is not a determination about anybody's obligations and no rule outside this product is
 * its basis.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE NARROWING IS VISIBLE, WHICH THE RULING ASKS FOR SEPARATELY
 * -------------------------------------------------------------------------------------------------
 *
 * *"A merchant whose audience shrinks needs to see how many were excluded and why, in both
 * languages, not a silently smaller send."* `CampaignOutcome::REASON_NO_CONSENT_EVIDENCE` is its own
 * reason rather than a fold into `no_consent_recorded`, because the two remedies differ: one says
 * ask these people, the other says find out where that row came from.
 * {@see self::test_the_merchant_is_told_how_many_were_left_out_and_why_in_both_languages()} drives
 * the composer's own preview.
 */
class ConsentEvidenceGateTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE = 31;

    private const OTHER_STORE = 32;

    private const EMAIL = 'Shopper@Example.com';

    private RecordingCampaignTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('marketing_consent_events');
        $this->requireTable('marketing_contact_states');

        /*
         * NOTHING LEAVES THIS CONTAINER. The screen case below drives a preview, which sends
         * nothing by design -- but a preview that regressed into a send would reach a real mail
         * transport from a machine that has egress, so the mailer is held shut and the campaign
         * transport is a recorder regardless.
         */
        Mail::fake();

        $this->transport = new RecordingCampaignTransport();
        $this->app->instance(\App\Support\Marketing\CampaignTransport::class, $this->transport);
    }

    private function ledger(): ConsentLedger
    {
        return new ConsentLedger();
    }

    private function gate(): MarketingSendGate
    {
        return new MarketingSendGate($this->ledger());
    }

    /**
     * A PROJECTION ROW EXACTLY AS AN IMPORTER WOULD LEAVE IT: a status, a `last_event_id` pointing
     * at nothing, and no event row anywhere. Written through `DB::table()` on purpose -- the point
     * of the case is a row this product's own writer did not produce.
     *
     * `MarketingContactState` is one of the models that is NOT `Cachable` (CLAUDE.md's census names
     * it), so a raw write here is visible to the Eloquent read the gate makes. That is measured by
     * {@see self::test_premise_the_raw_projection_row_is_what_the_gate_reads()} rather than assumed,
     * because the opposite would make every case below pass for the wrong reason.
     */
    private function importedProjection(string $status = 'granted', int $storeId = self::STORE): void
    {
        DB::table('marketing_contact_states')->insert([
            'store_id' => $storeId,
            'channel' => Channel::Email->value,
            'purpose' => ConsentLedger::PURPOSE_MARKETING,
            'address_hash' => ContactAddress::hash(
                $storeId,
                Channel::Email,
                (string) ContactAddress::normalise(Channel::Email, self::EMAIL)
            ),
            'status' => $status,
            'last_event_id' => 999999,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function enforcing(): void
    {
        config(['marketing_consent.enforcement' => MarketingSendGate::MODE_ENFORCE]);
    }

    private function decide(): \App\Services\Marketing\SendDecision
    {
        return $this->gate()->decide(self::STORE, Channel::Email, MessageClass::Marketing, self::EMAIL);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_the_raw_projection_row_is_what_the_gate_reads(): void
    {
        $this->importedProjection();

        $this->assertSame(
            ConsentState::Granted,
            $this->ledger()->stateOf(self::STORE, Channel::Email, self::EMAIL),
            'the raw projection row is not visible to the Eloquent read, so every case below would '
            . 'be measuring an absent row rather than a disagreeing one'
        );

        $this->assertSame(0, (int) DB::table('marketing_consent_events')->count(),
            'premise: there is no evidence at all behind that row');
    }

    public function test_premise_a_grant_recorded_through_the_product_qualifies(): void
    {
        /*
         * THE POSITIVE CONTROL FOR THE WHOLE FILE. If this failed, the new rule would be refusing
         * every real shopper and the refusals below would prove nothing about imports.
         */
        $this->ledger()->grant(self::STORE, Channel::Email, self::EMAIL, 'checkout_checkbox');

        $grant = $this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL);

        $this->assertNotNull($grant);
        $this->assertSame('checkout_checkbox', $grant['source']);
        $this->assertNotNull($grant['occurred_at'], 'record() must stamp the event, or nothing qualifies');

        $this->enforcing();

        $this->assertTrue($this->decide()->send, 'a real opt-in was held, which is a regression and not this rule');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The rule
     * ---------------------------------------------------------------------------------------------
     */

    public function test_an_imported_granted_row_with_no_event_behind_it_does_not_permit_a_send(): void
    {
        $this->importedProjection();

        $this->assertNull($this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL));

        $this->enforcing();

        $decision = $this->decide();

        $this->assertFalse($decision->send, 'the gate sent on a status column with no evidence behind it');
        $this->assertSame(MarketingSendGate::NO_CONSENT_EVIDENCE, $decision->reason,
            'the hold must say WHICH refusal this is: a merchant told "no consent recorded" goes and '
            . 'asks people who may already have agreed');
    }

    public function test_a_grant_superseded_by_a_withdrawal_is_not_an_affirmative_grant(): void
    {
        $this->ledger()->grant(self::STORE, Channel::Email, self::EMAIL, 'checkout_checkbox');
        $this->ledger()->withdraw(self::STORE, Channel::Email, self::EMAIL, 'unsubscribe_link');

        $this->assertNull($this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL),
            'the ruling says "not superseded by a withdrawal", and an earlier grant is still in the log');

        /* AND A FRESH OPT-IN AFTER THE WITHDRAWAL COUNTS AGAIN -- the rule is about the latest
           word, not about whether a withdrawal ever happened. */
        $this->ledger()->grant(self::STORE, Channel::Email, self::EMAIL, 'account_settings');

        $grant = $this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL);

        $this->assertNotNull($grant);
        $this->assertSame('account_settings', $grant['source'],
            'the grant reported must be the one that is in force, not the first one in the log');
    }

    public function test_a_repeated_grant_does_not_move_the_date_of_the_agreement_in_force(): void
    {
        /*
         * WHICH GRANT IS "THE" GRANT, when somebody agrees twice. The fold tracks the event that
         * brought the contact INTO `granted` -- the beginning of the agreement that is in force --
         * and not the most recent `granted` row. A customer who ticked the box at checkout and
         * later re-confirmed on their preferences page agreed in the first place at checkout, and
         * that is the answer a merchant has to be able to give.
         *
         * THIS IS THE CASE THAT MAKES THE TRANSITION CHECK LOAD-BEARING. Taking the latest
         * `granted` row instead would still refuse every imported row and still refuse a
         * withdrawal, so no refusal case can see the difference -- it only shows up here, in what
         * the qualifying grant SAYS.
         */
        $first = $this->ledger()->grant(self::STORE, Channel::Email, self::EMAIL, 'checkout_checkbox');
        $this->ledger()->grant(self::STORE, Channel::Email, self::EMAIL, 'communication_preferences');

        $grant = $this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL);

        $this->assertNotNull($grant);
        $this->assertSame((int) $first->id, $grant['event_id'],
            'the re-confirmation is being reported as the agreement, which dates it later than the '
            . 'customer actually agreed');
        $this->assertSame('checkout_checkbox', $grant['source']);
    }

    public function test_a_grant_written_while_the_contact_is_suppressed_is_not_an_affirmative_grant(): void
    {
        /*
         * A COMPLAINT IS NOT UNDONE BY A CHECKBOX -- `ConsentState::after()` already says so, and
         * this case exists because the FOLD here could have got it wrong in a way the state machine
         * cannot: the granting event is tracked only on a transition INTO `granted`, so a `granted`
         * written under suppression must not be picked up as the one that permits the send.
         */
        $this->ledger()->suppress(self::STORE, Channel::Email, self::EMAIL, 'complaint');
        $this->ledger()->grant(self::STORE, Channel::Email, self::EMAIL, 'checkout_checkbox');

        $this->assertSame(ConsentState::Suppressed, $this->ledger()->stateOf(self::STORE, Channel::Email, self::EMAIL));
        $this->assertNull($this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL));
    }

    public function test_an_event_with_no_source_does_not_count(): void
    {
        $event = $this->ledger()->grant(self::STORE, Channel::Email, self::EMAIL, 'checkout_checkbox');

        /* RAW, because the ledger refuses to let its own evidence be edited -- which is the point:
           only something outside this product could leave a row in this state. */
        DB::table('marketing_consent_events')->where('id', $event->id)->update(['source' => '   ']);

        $this->assertNull($this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL),
            'a grant nobody can trace to a place does not answer "where did they agree?"');
    }

    public function test_an_event_with_no_time_at_all_does_not_count_but_a_created_at_alone_does(): void
    {
        $event = $this->ledger()->grant(self::STORE, Channel::Email, self::EMAIL, 'checkout_checkbox');

        DB::table('marketing_consent_events')->where('id', $event->id)
            ->update(['occurred_at' => null]);

        $grant = $this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL);

        $this->assertNotNull($grant,
            'a row written before `occurred_at` was populated still has a `created_at`, and '
            . 'discarding it would punish the record for this schema\'s history rather than for '
            . 'anything about the agreement');

        DB::table('marketing_consent_events')->where('id', $event->id)
            ->update(['created_at' => null]);

        $this->assertNull($this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL),
            'with no time anywhere, nobody can answer "when did they agree?"');
    }

    public function test_one_stores_agreement_is_not_another_stores(): void
    {
        $this->ledger()->grant(self::OTHER_STORE, Channel::Email, self::EMAIL, 'checkout_checkbox');

        $this->assertNotNull($this->ledger()->affirmativeGrant(self::OTHER_STORE, Channel::Email, self::EMAIL));
        $this->assertNull($this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL),
            'the ruling says "for that address in that store"; the hash is per store, and this is '
            . 'the assertion that keeps it so');
    }

    public function test_another_channels_agreement_is_not_this_channels(): void
    {
        $this->ledger()->grant(self::STORE, Channel::Sms, '+963900000001', 'account_settings');

        $this->assertNull($this->ledger()->affirmativeGrant(self::STORE, Channel::Email, self::EMAIL));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The modes
     * ---------------------------------------------------------------------------------------------
     */

    public function test_nothing_changes_while_enforcement_is_off(): void
    {
        /*
         * THE SHIPPED STATE, AND THE REASON THIS IS NOT A LIVE BEHAVIOUR CHANGE AT THE SEAM.
         * `marketing_consent.enforcement` ships `off`, and `off` returns before any read -- so no
         * merchant's mail stops because of this rule until somebody switches enforcement on.
         */
        config(['marketing_consent.enforcement' => MarketingSendGate::MODE_OFF]);

        $this->importedProjection();

        $decision = $this->decide();

        $this->assertTrue($decision->send);
        $this->assertFalse($decision->wouldHold);
        $this->assertSame('enforcement_off', $decision->reason);
    }

    public function test_report_mode_reports_the_same_refusal_it_would_enforce(): void
    {
        /*
         * `report` EXISTS TO SAY WHAT `enforce` WOULD DO. A weaker rule here would make the report a
         * measurement of something nobody is going to switch on, which is the one thing it must not
         * be: the owner reads it to decide whether enforcement is safe.
         */
        config(['marketing_consent.enforcement' => MarketingSendGate::MODE_REPORT]);

        $this->importedProjection();

        $decision = $this->decide();

        $this->assertTrue($decision->send, 'report mode must not stop a send');
        $this->assertTrue($decision->wouldHold, 'report mode must say that enforcement would have held it');
        $this->assertSame(MarketingSendGate::NO_CONSENT_EVIDENCE, $decision->reason);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What the merchant sees
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_campaign_audience_excludes_it_for_its_own_reason(): void
    {
        $this->importedProjection();

        $audience = new \App\Support\Marketing\CampaignAudience($this->ledger());

        $decision = $audience->decide(self::STORE, 77, self::EMAIL);

        $this->assertSame(CampaignOutcome::EXCLUDED, $decision['outcome']);
        $this->assertSame(CampaignOutcome::REASON_NO_CONSENT_EVIDENCE, $decision['reason']);

        /* THE PREVIEW AND THE SEND ASK THE SAME QUESTION, which is what makes the preview's figures
           the send's own decisions rather than an estimate of them. */
        $this->enforcing();

        $this->assertSame($decision['reason'], $this->decide()->reason,
            'the composer and the seam name the exclusion differently, so one of them is wrong');
    }

    public function test_the_merchant_is_told_how_many_were_left_out_and_why_in_both_languages(): void
    {
        /*
         * THE RULING'S SECOND HALF: *"not a silently smaller send"*. The sentence must exist in both
         * languages and must differ between them -- a key with no Arabic falls back to English and
         * reads as a translation that is simply missing.
         */
        $this->assertContains(CampaignOutcome::REASON_NO_CONSENT_EVIDENCE, CampaignOutcome::EXCLUSION_REASONS,
            'a reason that is not in the exclusion vocabulary is not grouped or counted on the '
            . "campaign's own screen, so a merchant would see a smaller audience and no reason for it");

        $sentence = CampaignOutcome::explain(CampaignOutcome::REASON_NO_CONSENT_EVIDENCE);

        $this->assertNotSame('Not sent.', $sentence, 'the reason has no sentence of its own');

        $english = trans($sentence, [], 'en');
        $arabic = trans($sentence, [], 'ar');

        $this->assertSame($sentence, $english, 'the English source string is not in resources/lang/en.json');
        $this->assertNotSame($english, $arabic,
            'the sentence has no Arabic, so an Arabic-speaking merchant reads English and cannot '
            . 'act on it');

        /* AND IT DOES NOT NAME A RULE OR TELL ANYBODY WHAT THE LAW IS. The ruling is explicit that
           this is a product decision about our own records, so the sentence says what our records
           show and what to do -- it does not cite anything. */
        foreach (['GDPR', 'CAN-SPAM', 'law', 'legal', 'regulation', 'Article', 'قانون', 'لائحة'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $english);
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $arabic);
        }
    }

    public function test_the_preview_screen_counts_the_narrowing_and_names_it_in_both_languages(): void
    {
        /*
         * THE RULING'S SECOND HALF AT THE SCREEN, not at the vocabulary. A merchant whose imported
         * list stops qualifying must read the figure and the reason on the composer BEFORE sending,
         * in whichever language they work in -- "not a silently smaller send".
         *
         * THE CONTROL IS IN THE SAME PREVIEW: one contact who really opted in is counted as
         * eligible in the same request, so a screen that simply refused everybody could not pass.
         */
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Campaigns');
        $merchant->current_store = $store->id;
        $merchant->save();
        $merchant = $merchant->fresh();

        $real = \App\Models\Customer::forceCreate([
            'first_name' => 'Real', 'last_name' => 'Shopper',
            'email' => 'agreed@example.test', 'store_id' => $store->id, 'status' => 1,
        ]);
        $this->ledger()->grant((int) $store->id, Channel::Email, 'agreed@example.test',
            'communication_preferences', [], (int) $real->id);

        \App\Models\Customer::forceCreate([
            'first_name' => 'Imported', 'last_name' => 'Row',
            'email' => self::EMAIL, 'store_id' => $store->id, 'status' => 1,
        ]);
        $this->importedProjection('granted', (int) $store->id);

        $draft = ['name' => 'Spring list', 'subject' => 'Subject line', 'body' => 'Body text'];

        $english = $this->actingAs($merchant)->post('/marketing/campaigns/preview', $draft);

        $english->assertOk();
        $english->assertSee(__('Who is left out, and why'), false);
        $english->assertSee(
            CampaignOutcome::explain(CampaignOutcome::REASON_NO_CONSENT_EVIDENCE),
            false
        );

        /* THE COUNT, not merely the sentence: one excluded and one eligible, both on the screen. */
        $this->assertSame(
            1,
            (int) preg_match(
                '/>\s*1\s*<\/span>\s*&mdash;\s*' . preg_quote(
                    e(CampaignOutcome::explain(CampaignOutcome::REASON_NO_CONSENT_EVIDENCE)),
                    '/'
                ) . '/',
                $english->getContent()
            ),
            'the sentence is on the screen without the figure beside it, so the merchant cannot see '
            . 'HOW MANY the narrowing cost them'
        );
        $english->assertSee(__('Would receive it'), false);

        /*
         * AND IN ARABIC. `SetLocate` re-resolves the locale from `users.language` on every `web`
         * request, so setting the app locale in the test body is overwritten -- the merchant's own
         * stored language is what decides, which is also what a real merchant changes.
         */
        $merchant->language = 'ar';
        $merchant->save();

        $arabic = $this->actingAs($merchant->fresh())->post('/marketing/campaigns/preview', $draft);

        $arabic->assertOk();

        $sentence = trans(CampaignOutcome::explain(CampaignOutcome::REASON_NO_CONSENT_EVIDENCE), [], 'ar');

        $this->assertStringContainsString(
            $sentence,
            $arabic->getContent(),
            'the Arabic merchant reads the English sentence, which is the silent narrowing in '
            . 'another form'
        );

        /* NOTHING WAS SENT BY EITHER PREVIEW. */
        $this->assertSame([], $this->transport->addresses());
        Mail::assertNothingSent();
    }
}
