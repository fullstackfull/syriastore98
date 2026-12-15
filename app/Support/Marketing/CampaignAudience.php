<?php

namespace App\Support\Marketing;

use App\Models\CustomerSegment;
use App\Services\Marketing\ConsentLedger;

/**
 * `P05-09` / `MKT-008` — WHO WILL RECEIVE THIS CAMPAIGN, AND WHO WILL NOT, AND WHY NOT.
 * =================================================================================================
 *
 * The same object answers the PREVIEW and the SEND. That is the whole design: a preview computed by
 * different code from the send is a preview that can be wrong, and a merchant who is shown "412
 * people" and reaches 9 has been lied to by the product. {@see decide()} is called once per contact
 * in both paths, so the number on the screen is the number the loop will use.
 *
 * -------------------------------------------------------------------------------------------------
 * CONSENT IS ENFORCED HERE UNCONDITIONALLY, AND THAT IS A POLICY DECISION WORTH STATING PLAINLY
 * -------------------------------------------------------------------------------------------------
 *
 * {@see \App\Services\Marketing\MarketingSendGate} ships in mode `off`, in which it ALLOWS every
 * marketing message and touches no table. Its own docblock gives the reason and the reason is good:
 * *"production has no consent tables today; an `off` gate must be inert there, not an outage"* — it
 * guards dozens of pre-existing senders, and turning it on by default would stop a receipt.
 *
 * **A CAMPAIGN COMPOSER HAS NO SUCH LEGACY.** It is new in this change; no merchant has ever sent
 * one; nothing in production depends on it reaching anybody. So it does not inherit the `off`
 * default. The rule is the one `RecoveryRelease` already uses and which `ConsentLedgerCensusTest`
 * names as the sanctioned path for an authority rather than a pipeline:
 * `ConsentLedger::stateOf()` and `ConsentState::permitsMarketing()`. An explicit, current `granted`
 * is the only state that receives a campaign, in every mode and every environment.
 *
 * THE GATE IS NOT NAMED OR CALLED FROM THIS CLASS, DELIBERATELY. `ConsentLedgerCensusTest`'s
 * `GATE_CALLERS` list means "a wired send-boundary seam with its own sender census", and the census
 * docblock records that adding `RecoveryRelease` to it would have been the wrong fix *because
 * `decide()` answers ALLOW in `report` mode, which reads as "consent verified" when consent is only
 * being observed*. A campaign audience is exactly that kind of authority. The gate still applies to
 * the campaign's mail independently, at the email seam, where it can only ever make the result
 * STRICTER: the transport is a Mailable classified `MessageClass::Marketing` in
 * {@see MailSenderRegistry}, so with enforcement on, the seam asks the same ledger again. Two
 * independent checks, the narrower of which always wins, and neither can be the only one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE SHIPPED STATE MEANS, SAID OUT LOUD RATHER THAN HIDDEN
 * -------------------------------------------------------------------------------------------------
 *
 * A store that has collected no agreement has an eligible audience of ZERO, and every contact is
 * excluded with `no_consent_recorded`. That is the honest answer and it is what the composer shows:
 * the preview prints the exclusion reasons and the screen links to the shopper preferences page that
 * collects agreement. The alternative — inferring consent from an order or an address on file — is
 * forbidden by `MKT-008` and by the ledger's own docblock (*"consent is never inferred from an
 * order, a registration or an address book"*), and it is the single thing this class must not do.
 *
 * -------------------------------------------------------------------------------------------------
 * A CONTACT IS A HASH, AND TWO CUSTOMERS SHARING AN ADDRESS ARE ONE CONTACT
 * -------------------------------------------------------------------------------------------------
 *
 * Consent belongs to an ADDRESS, not to a row: a household that registered twice agreed once. So
 * the audience is keyed on {@see ContactAddress::hash()} and a second customer carrying an address
 * already seen is excluded as `already_recorded` rather than messaged twice. That also makes the
 * send idempotent against the unique index on (`campaign_id`, `contact_hash`) rather than merely
 * compatible with it.
 */
final class CampaignAudience
{
    public function __construct(private readonly ConsentLedger $ledger)
    {
    }

    /**
     * EVERY CONTACT THIS CAMPAIGN WOULD TOUCH, each with its decision.
     *
     * `$limit` BOUNDS THE WALK AND IS NOT A PAGE. The preview needs the whole audience counted, so
     * it passes the real bound; a store with more customers than the bound is told the figure is a
     * floor rather than shown a number that silently means "the first N". A screen that cannot say
     * which of those it is showing is the `MKT-007` honesty problem in another feature.
     *
     * @return list<array{customer_id: int, contact_hash: string, contact_mask: ?string, address: ?string, outcome: string, reason: ?string}>
     */
    public function resolve(int $storeId, ?int $segmentId, int $limit = 10000): array
    {
        $query = $this->customerQuery($storeId, $segmentId);

        if ($query === null) {
            return [];
        }

        $seen = [];
        $out = [];

        /*
         * `orderBy('customers.id')` AND `chunk` SO THE WALK IS BOUNDED IN MEMORY AS WELL AS IN
         * ROWS. A store's customer table is not a page, and the preview and the send both walk the
         * whole audience; `get()` on a quarter of a million rows is how a merchant screen becomes a
         * 500 that only the largest tenant ever sees.
         */
        $query->orderBy('customers.id')
            ->select(['customers.id', 'customers.email'])
            ->chunk(500, function ($customers) use ($storeId, &$seen, &$out, $limit): ?bool {
                foreach ($customers as $customer) {
                    if (count($out) >= $limit) {
                        return false;
                    }

                    $decision = $this->decide($storeId, (int) $customer->id, $customer->email, $seen);

                    $seen[$decision['contact_hash']] = true;
                    $out[] = $decision;
                }

                return null;
            });

        return $out;
    }

    /**
     * ONE CONTACT'S DECISION. THE ONLY PLACE THE RULES ARE WRITTEN.
     *
     * The order is the order of certainty: an address that cannot be used is not a consent question
     * at all; a contact already seen in this walk is a duplicate whatever their consent says; and
     * only then is the ledger asked. Each refusal names its own rule, so a test can assert WHICH
     * rule refused rather than only that something did — the project skill's trap 14.
     *
     * `$seen` IS PASSED BY VALUE ON PURPOSE. This method decides; it does not mutate the caller's
     * bookkeeping. The walk records what it has seen, which keeps this function pure and testable
     * one contact at a time.
     *
     * @param  array<string, true>  $seen
     * @return array{customer_id: int, contact_hash: string, contact_mask: ?string, address: ?string, outcome: string, reason: ?string}
     */
    public function decide(int $storeId, int $customerId, ?string $rawAddress, array $seen = []): array
    {
        $normalised = ContactAddress::normalise(Channel::Email, $rawAddress);

        if ($normalised === null) {
            /*
             * NO USABLE ADDRESS MEANS NO HASH, and a row still has to be recordable — the unique
             * index needs a value and the merchant needs to see that this customer was skipped. The
             * key is derived from the CUSTOMER rather than from an address, prefixed so it can never
             * collide with a real contact hash (which is 64 hex characters from `hash('sha256')`).
             */
            return [
                'customer_id' => $customerId,
                'contact_hash' => self::addresslessKey($storeId, $customerId),
                'contact_mask' => null,
                'address' => null,
                'outcome' => CampaignOutcome::EXCLUDED,
                'reason' => CampaignOutcome::REASON_ADDRESS_UNUSABLE,
            ];
        }

        $hash = ContactAddress::hash($storeId, Channel::Email, $normalised);
        $mask = ContactAddress::mask(Channel::Email, $normalised);

        if (isset($seen[$hash])) {
            return [
                'customer_id' => $customerId,
                'contact_hash' => $hash,
                'contact_mask' => $mask,
                'address' => $normalised,
                'outcome' => CampaignOutcome::EXCLUDED,
                'reason' => CampaignOutcome::REASON_ALREADY_RECORDED,
            ];
        }

        $state = $this->ledger->stateOf($storeId, Channel::Email, $normalised);

        if (! $state->permitsMarketing()) {
            return [
                'customer_id' => $customerId,
                'contact_hash' => $hash,
                'contact_mask' => $mask,
                'address' => $normalised,
                'outcome' => CampaignOutcome::EXCLUDED,
                'reason' => match ($state) {
                    ConsentState::Withdrawn => CampaignOutcome::REASON_WITHDRAWN,
                    ConsentState::Suppressed => CampaignOutcome::REASON_SUPPRESSED,
                    default => CampaignOutcome::REASON_NO_CONSENT,
                },
            ];
        }

        /*
         * THE PROJECTION SAYS YES; NOW ASK THE EVIDENCE. `MKT-008`, owner ruling of 2026-12-06.
         *
         * THE SECOND READ IS ONLY REACHED ON THE `granted` PATH, which is what keeps it affordable:
         * a withdrawn, suppressed or never-recorded contact is already out by the branch above, and
         * the fold runs over one contact's own events on the index built for exactly that
         * (`mce_store_contact_index`). A store whose contacts all agreed through the product pays
         * one short indexed read each; a store with no agreements pays nothing.
         *
         * AND IT IS ASKED HERE AS WELL AS AT THE SEAM ON PURPOSE. `MarketingSendGate` asks the same
         * question when the mail is handed to the mailer, so a divergence between this walk and that
         * gate would be a preview that disagrees with the send -- which the class docblock above
         * names as the trap this whole arrangement exists to avoid. One rule, asked twice, with the
         * same answer.
         */
        if ($this->ledger->affirmativeGrant($storeId, Channel::Email, $normalised) === null) {
            return [
                'customer_id' => $customerId,
                'contact_hash' => $hash,
                'contact_mask' => $mask,
                'address' => $normalised,
                'outcome' => CampaignOutcome::EXCLUDED,
                'reason' => CampaignOutcome::REASON_NO_CONSENT_EVIDENCE,
            ];
        }

        return [
            'customer_id' => $customerId,
            'contact_hash' => $hash,
            'contact_mask' => $mask,
            'address' => $normalised,
            'outcome' => CampaignOutcome::SENT,
            'reason' => null,
        ];
    }

    /**
     * A STABLE KEY FOR A CUSTOMER WITH NO ADDRESS. 64 characters so the column's shape is uniform,
     * and prefixed `noaddr:` so it is not hex and therefore cannot be mistaken for — or collide
     * with — a real contact hash. Per store and per customer, so two such customers are two rows.
     */
    public static function addresslessKey(int $storeId, int $customerId): string
    {
        return substr('noaddr:'.hash('sha256', $storeId.'|noaddr|'.$customerId), 0, 64);
    }

    /**
     * THE CUSTOMER QUERY BEHIND AN AUDIENCE.
     *
     * A SEGMENT'S OWN `customers()`, REUSED AND NOT REIMPLEMENTED. That method already carries the
     * store predicate, the static/dynamic split, the `1 = 0` answer for an unconfigured dynamic
     * segment, and — crucially — `disableCache()`, whose absence produced a measured false reading
     * in this very feature (two segments differing only in a numeric bound returned the same rows).
     * A second copy of that query here would be a second copy of all four decisions.
     *
     * A SEGMENT THAT IS NOT THIS STORE'S ANSWERS null, NOT "EVERYONE". The dangerous reading of a
     * missing segment is the one `SegmentDefinition` already refuses for an empty definition: *"no
     * filter, so all customers"*. A campaign whose segment has been deleted since it was composed
     * must reach nobody rather than the whole store.
     */
    private function customerQuery(int $storeId, ?int $segmentId): ?\Illuminate\Database\Eloquent\Builder
    {
        if ($segmentId === null) {
            /*
             * THE WHOLE-STORE AUDIENCE. `disableCache()` for the same reason the segment query uses
             * it: this answer is read on a screen immediately after a consent change, and
             * `Customer` is one of the `Cachable` models whose stale row CLAUDE.md records three
             * measured false readings from.
             */
            return \App\Models\Customer::disableCache()->where('customers.store_id', $storeId);
        }

        $segment = CustomerSegment::forStore($storeId)->where('id', $segmentId)->first();

        return $segment === null ? null : $segment->customers();
    }
}
