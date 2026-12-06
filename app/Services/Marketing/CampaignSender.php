<?php

namespace App\Services\Marketing;

use App\Models\Store;
use App\Support\Marketing\CampaignAudience;
use App\Support\Marketing\CampaignOutcome;
use App\Support\Marketing\CampaignStatus;
use App\Support\Marketing\Campaigns;
use App\Support\Marketing\CampaignTransport;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `P05-09` — THE SEND LOOP. ONE DECISION PER CONTACT, ONE ROW PER CONTACT, ONE RECORD AT THE END.
 * =================================================================================================
 *
 * WHAT IT GUARANTEES, and each clause is asserted by a test rather than asserted here:
 *
 *   1. **An excluded contact is never handed to the transport.** The audience decides; this class
 *      only records what the audience said and sends to the rest. `CampaignConsentExclusionTest`
 *      drives a withdrawn contact and asserts the transport was handed NOTHING for them — the
 *      exclusion is provable from the transport's own record, not only from a count on a screen.
 *   2. **Nobody is messaged twice, including across a re-run.** The recipient row is written BEFORE
 *      the transport is called, through `insertOrIgnore` against a unique index on
 *      (`campaign_id`, `contact_hash`). If the row already exists this contact was dealt with by an
 *      earlier run and is skipped. That makes the database the duplication control rather than this
 *      loop's own bookkeeping, which is how `NudgeLedger` does it and what `MKT-007`'s *"without
 *      duplication"* means.
 *   3. **Two concurrent senders cannot both send.** `Campaigns::claimForSending()` is a conditional
 *      `UPDATE` carrying the expected status in its own `WHERE`, so the scheduler firing while a
 *      merchant clicks Send gives exactly one winner.
 *   4. **A transport failure is not a consent outcome and does not stop the campaign.** The row is
 *      corrected to `failed` with `transport_failed`, the loop continues, and the merchant's screen
 *      says in words that this is not a refusal.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ROW IS WRITTEN BEFORE THE SEND, AND THE ORDER IS THE DECISION
 * -------------------------------------------------------------------------------------------------
 *
 * The other order — send, then record — loses the record whenever the process dies between the two,
 * and the next run then sends the same message again. Writing first can only ever mean a recorded
 * `sent` whose message did not leave, which the transport's own answer corrects in the same
 * iteration. Choosing "a possible duplicate message" over "a possibly optimistic log line" is the
 * wrong way round for a promotional send to a real person, so it is written first. CLAUDE.md's own
 * example of the opposite ordering — a post-commit insert that threw after the commit, leaving a
 * half-written order at HTTP 500 — is what this avoids.
 *
 * -------------------------------------------------------------------------------------------------
 * NO TRANSACTION AROUND THE LOOP, DELIBERATELY
 * -------------------------------------------------------------------------------------------------
 *
 * A transaction spanning ten thousand sends would hold a write lock for the length of an SMTP
 * conversation per recipient, and a rollback could not unsend anything anyway — so it would buy a
 * tidier log at the price of the one thing that must not happen, a second message. Each recipient
 * row is its own atomic unit, which is exactly the granularity the unique index enforces.
 *
 * -------------------------------------------------------------------------------------------------
 * IT TAKES THE STORE AS AN ARGUMENT AND READS NO SESSION
 * -------------------------------------------------------------------------------------------------
 *
 * The console command sends for many tenants in one run, so a class that resolved a tenant from
 * `getCurrentStore()` (the DEFAULT `web` guard — CLAUDE.md §1) would send every store's campaign
 * with store 1's name, or crash. The store id comes from the campaign row itself.
 */
final class CampaignSender
{
    public function __construct(
        private readonly CampaignAudience $audience,
        private readonly CampaignTransport $transport,
    ) {
    }

    /**
     * SEND ONE CAMPAIGN. Returns the counts, or null when there was nothing to send.
     *
     * NULL IS NOT AN ERROR AND IS NOT "ZERO". It means this run did not own the send: the row is
     * not this store's, or another run has it, or it is already sent or cancelled. The caller
     * distinguishes the two because a merchant pressing Send on an already-sent campaign must be
     * told that, not shown four zeros.
     *
     * @return array{eligible: int, sent: int, excluded: int, failed: int}|null
     */
    public function send(int $storeId, int $campaignId): ?array
    {
        if (! Campaigns::available()) {
            return null;
        }

        $campaign = Campaigns::find($storeId, $campaignId);

        if ($campaign === null || ! CampaignStatus::tryFromStored($campaign->status)->isSendable()) {
            return null;
        }

        if (! Campaigns::claimForSending($storeId, $campaignId)) {
            return null;
        }

        $storeName = (string) (Store::where('id', $storeId)->value('name') ?? '');

        $segmentId = $campaign->segment_id === null ? null : (int) $campaign->segment_id;

        foreach ($this->audience->resolve($storeId, $segmentId) as $contact) {
            $this->handle($storeId, $campaignId, $storeName, (string) $campaign->subject, (string) $campaign->body, $contact);
        }

        Campaigns::finish($storeId, $campaignId);

        return Campaigns::countsFor($storeId, $campaignId);
    }

    /**
     * ONE CONTACT.
     *
     * THE EXCLUDED BRANCH RETURNS BEFORE THE TRANSPORT EXISTS IN THIS METHOD'S REACH, which is the
     * structural half of guarantee 1: there is no path from an `EXCLUDED` decision to a `send()`
     * call, so the test that asserts the transport saw nothing is asserting a property of the shape
     * and not only of one input.
     *
     * @param  array{customer_id: int, contact_hash: string, contact_mask: ?string, address: ?string, outcome: string, reason: ?string}  $contact
     */
    private function handle(
        int $storeId,
        int $campaignId,
        string $storeName,
        string $subject,
        string $body,
        array $contact,
    ): void {
        if ($contact['outcome'] !== CampaignOutcome::SENT) {
            Campaigns::recordRecipient(
                $storeId,
                $campaignId,
                $contact['customer_id'],
                $contact['contact_hash'],
                $contact['contact_mask'],
                CampaignOutcome::EXCLUDED,
                $contact['reason'],
            );

            return;
        }

        /*
         * CLAIM THE CONTACT FIRST. A `false` here means a row already existed, so an earlier run
         * dealt with this person and nothing more is done -- not even a second row saying so, which
         * would make the counts disagree with the number of people.
         */
        $claimed = Campaigns::recordRecipient(
            $storeId,
            $campaignId,
            $contact['customer_id'],
            $contact['contact_hash'],
            $contact['contact_mask'],
            CampaignOutcome::SENT,
            null,
            true,
        );

        if (! $claimed) {
            return;
        }

        $accepted = false;

        try {
            $accepted = $this->transport->send(
                $storeId,
                (string) $contact['address'],
                $contact['customer_id'],
                $storeName,
                $subject,
                $body,
            );
        } catch (Throwable $e) {
            /*
             * A TRANSPORT THAT THROWS IS A FAILED SEND AND NOT A FAILED CAMPAIGN. The shipped
             * transport catches its own exceptions; a replacement might not, and one recipient's
             * mail server must not end everybody else's campaign.
             */
            try {
                Log::warning('A campaign recipient could not be sent to', [
                    'store_id' => $storeId,
                    'campaign_id' => $campaignId,
                    'exception' => get_class($e),
                ]);
            } catch (Throwable) {
                // A broken log must not change what happens to the campaign.
            }
        }

        if (! $accepted) {
            $this->markFailed($storeId, $campaignId, $contact['contact_hash']);
        }
    }

    /**
     * CORRECT THE ROW THIS RUN WROTE.
     *
     * SCOPED BY STORE AND BY CAMPAIGN AS WELL AS BY HASH. A contact hash is per store by
     * construction, so the store predicate is redundant arithmetic and not redundant discipline:
     * `ConsentLedgerCensusTest`'s note on `withdrawByHash` records that *"a bare hash is NOT a
     * credential"*, and a write keyed on a hash alone is the shape that becomes one.
     */
    private function markFailed(int $storeId, int $campaignId, string $contactHash): void
    {
        \Illuminate\Support\Facades\DB::table(Campaigns::RECIPIENTS_TABLE)
            ->where('store_id', $storeId)
            ->where('campaign_id', $campaignId)
            ->where('contact_hash', $contactHash)
            ->update([
                'outcome' => CampaignOutcome::FAILED,
                'reason' => CampaignOutcome::REASON_TRANSPORT_FAILED,
                'sent_at' => null,
                'updated_at' => now(),
            ]);
    }
}
