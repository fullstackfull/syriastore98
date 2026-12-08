<?php

namespace App\Support\Marketing;

/**
 * `P05-09` / `MKT-008` — WHAT HAPPENED TO ONE RECIPIENT, AND WHY.
 *
 * THREE OUTCOMES AND A SEPARATE REASON, rather than one flat list of statuses. The distinction is
 * load-bearing for the merchant's screen: `Excluded` is the product working correctly (this person
 * did not agree to hear from you) and `Failed` is the product not working (the mail would not
 * leave). Collapsing them into "not sent" would put a consent refusal and an SMTP outage on the
 * same line, and a merchant reading that line would draw the wrong conclusion both ways.
 *
 * THE REASONS ARE A CLOSED SET because the project skill's trap 14 is a refusal asserted without
 * its reason: "nothing was sent" is also what a crash, an earlier rule or the filesystem produces.
 * Every exclusion this sender writes names the rule that excluded it, and the tests assert the
 * REASON rather than the count — so a mutant that changes WHICH rule refuses, not whether, is still
 * caught.
 */
final class CampaignOutcome
{
    public const SENT = 'sent';

    public const EXCLUDED = 'excluded';

    public const FAILED = 'failed';

    public const OUTCOMES = [self::SENT, self::EXCLUDED, self::FAILED];

    /** No `granted` event exists for this contact. The shipped state of a store that has collected no agreement. */
    public const REASON_NO_CONSENT = 'no_consent_recorded';

    /** The contact unsubscribed, or withdrew agreement on the preferences screen. */
    public const REASON_WITHDRAWN = 'withdrawn';

    /** The address was suppressed — a hard bounce or a complaint. A machine decision, lifted only deliberately. */
    public const REASON_SUPPRESSED = 'suppressed';

    /** `customers.email` is empty, or is not an address this channel can use. */
    public const REASON_ADDRESS_UNUSABLE = 'address_unusable';

    /**
     * TWO CUSTOMER ROWS, ONE ADDRESS. Consent belongs to an address, not to a row, so a household
     * that registered twice agreed once and is messaged once.
     *
     * **IT IS A PREVIEW REASON AND IS NEVER STORED, WHICH IS A MEASURED FACT RATHER THAN AN
     * INTENTION.** A test asserted a stored row carrying it and failed; the reason is the unique
     * index on (`campaign_id`, `contact_hash`). The duplicate's decision carries the SAME hash as
     * the contact it duplicates, so `insertOrIgnore` writes nothing and the campaign keeps exactly
     * one row per contact -- which is what makes the stored counts a count of PEOPLE rather than of
     * customer rows. So the merchant learns about the duplicate where it is useful and harmless,
     * in the preview's reason list, and the stored record does not gain a row that would make
     * `excluded_count` disagree with the number of people left out.
     *
     * `CampaignSendTest::test_two_customers_sharing_an_address_receive_one_message` pins BOTH halves
     * -- the preview reports it, the recipient table does not -- so neither can change silently.
     */
    public const REASON_ALREADY_RECORDED = 'already_recorded';

    /**
     * THE PROJECTION SAYS `granted` AND NO AFFIRMATIVE EVENT STANDS BEHIND IT. `MKT-008`, owner
     * ruling of 2026-12-06.
     *
     * A SEPARATE REASON FROM `no_consent_recorded`, DELIBERATELY, because the two tell a merchant to
     * do two different things. `no_consent_recorded` means nobody ever agreed and the remedy is to
     * ask. This one means something in this store's records CLAIMS agreement that the evidence log
     * cannot account for -- an import, a seeder, a repair script -- and the remedy is to find out
     * where that row came from. Folding it into the other reason would make the second case look
     * like the first and send the merchant to ask people who may already have said yes.
     *
     * See {@see \App\Services\Marketing\ConsentLedger::affirmativeGrant()} for what "affirmative,
     * timestamped and sourced" means and why each half is required.
     */
    public const REASON_NO_CONSENT_EVIDENCE = 'no_affirmative_consent_event';

    /** The transport refused or threw. The message did not leave; this is not a consent outcome. */
    public const REASON_TRANSPORT_FAILED = 'transport_failed';

    /**
     * REASONS THAT MEAN "WE CHOSE NOT TO MESSAGE THIS PERSON", in the order a merchant meets them.
     *
     * Used by the per-campaign summary so the screen can group a hundred exclusions into the three
     * sentences a merchant can act on, and asserted as the complete set by
     * `CampaignOutcomeVocabularyTest` so a new reason cannot arrive without a sentence to explain it.
     */
    public const EXCLUSION_REASONS = [
        self::REASON_NO_CONSENT,
        self::REASON_NO_CONSENT_EVIDENCE,
        self::REASON_WITHDRAWN,
        self::REASON_SUPPRESSED,
        self::REASON_ADDRESS_UNUSABLE,
        self::REASON_ALREADY_RECORDED,
    ];

    private function __construct()
    {
    }

    /**
     * The sentence shown beside an exclusion. ENGLISH SOURCE STRINGS, translated at the point of
     * print — the same convention as {@see CampaignStatus::label()} and `MarketingSection`.
     */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            self::REASON_NO_CONSENT => 'Has not agreed to receive offers from you.',
            /* NAMES WHAT IS WRONG AND WHAT TO DO, because a merchant whose audience shrank is owed
               both. It does not say the person refused -- nobody knows what they did -- and it does
               not quote a rule: it says this store's records do not show them agreeing. */
            self::REASON_NO_CONSENT_EVIDENCE => 'Your records show no dated agreement for this address, so it was left out. If this address came from an import, ask again before including it.',
            self::REASON_WITHDRAWN => 'Asked to stop receiving offers.',
            self::REASON_SUPPRESSED => 'Blocked after a bounce or a complaint.',
            self::REASON_ADDRESS_UNUSABLE => 'Has no usable email address on file.',
            self::REASON_ALREADY_RECORDED => 'Was already recorded on this campaign.',
            self::REASON_TRANSPORT_FAILED => 'The message could not be sent. This is not a consent refusal.',
            default => 'Not sent.',
        };
    }
}
