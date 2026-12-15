<?php

namespace App\Services\Kyc;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * `KYC-002` / `J31`'s SECOND LIMB — HOW LONG A VERIFICATION IS GOOD FOR.
 * =================================================================================================
 *
 * THE DEFECT THIS CLOSES IS THAT NOTHING LAPSED UNLESS SOMEBODY TYPED A DATE. `KycVerification::
 * isCurrent()` answers TRUE for an `approved` record whose `expires_on` is NULL — correctly, since a
 * record with no expiry has not expired — and `KycReview::decideVerification()`'s `$expiresOn` is an
 * OPTIONAL argument the operator fills in on the approve form. So the shipped behaviour was: an
 * approval with the date left blank is permanent. Every renewal and restriction mechanism built on
 * top of it — `KycRenewal::sweep()`, `KycRenewal::dueForRenewal()`, `KycRoster`'s lapse column and
 * `D-29`'s withdrawal restriction — then measures nothing, not because any of them is wrong but
 * because the fact they all read was never written. **MEASURED, not inferred: a red test approves a
 * record with no date, moves the clock a decade and finds it still current.**
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DECISION, TAKEN HERE AND RECORDED RATHER THAN RETURNED (`J31`, validity periods)
 * -------------------------------------------------------------------------------------------------
 *
 * The owner's December directive puts open decisions to engineering, so this is decided on the
 * merits and the merits differ by authority — which is why the setting is keyed by authority and
 * not one number:
 *
 *   `store_syria`        **365 days.** This is Store Syria's OWN check, so the platform both
 *                        performs it and decides how long it trusts it. An annual re-verification is
 *                        the ordinary periodic-review cadence for a standard-risk customer, it is a
 *                        round number a merchant can plan a year around, and a year is short enough
 *                        that a person who has moved, changed name or let a paper expire is caught
 *                        within one cycle.
 *
 *   `payment_provider`   **No platform period.** Store Syria RECORDS this verification and does not
 *                        perform it — `KYC-003`'s whole point, and the reason that authority's
 *                        `document_kinds` cell is deliberately empty. A period invented here would
 *                        expire a record whose authority belongs to somebody else, and the provider
 *                        would still consider the merchant verified. The reviewer may still enter
 *                        the date the provider gave them, and that date governs.
 *
 *   `government_licence` **No platform period.** A licence carries its own expiry ON THE DOCUMENT,
 *                        set by the regime that issued it. Imposing a different one would either
 *                        expire a licence that is still valid or outlive one that is not, and both
 *                        are worse than reading the paper. The reviewer enters it.
 *
 * SO "NO PERIOD" IS A POSITIVE STATEMENT AND NOT A BLANK, and the screens say which of the two it
 * is: *"valid for 12 months after approval"* or *"no periodic renewal — the document's own expiry
 * applies"*. A merchant who cannot tell the difference between a policy and an omission cannot plan.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE REVIEWER'S OWN DATE ALWAYS WINS, AND THAT ORDERING IS THE WHOLE DESIGN
 * -------------------------------------------------------------------------------------------------
 *
 *     an explicit date from the reviewer  >  this authority's period  >  no expiry
 *
 * The reviewer is looking at the document. If they type a date they have read one, and a policy
 * default that overrode it would be the product telling a person who has the evidence that it knows
 * better. The period exists for the OTHER case — the blank field — where the old behaviour was
 * "forever" and the new one is "a year, for the authority whose cycle we own".
 *
 * NOTHING HERE TOUCHES `isCurrent()`, the grace period, or the restriction. It decides ONE value at
 * ONE moment (approval) and writes it to the column every other mechanism already reads, so the
 * merchant's restriction, the operator's roster and the renewal sweep cannot disagree about the day
 * a verification stopped counting. {@see \App\Services\Kyc\KycReview::decideVerification()} is the
 * only caller that writes.
 */
final class KycValidity
{
    private function __construct()
    {
    }

    /**
     * The number of days an approval for this authority is good for, or null for "no platform
     * period". Zero and negatives read as null: a period of no days is not a policy, and treating
     * one as "expires the same day" would silently restrict every withdrawal on a typo.
     */
    public static function daysFor(string $authority): ?int
    {
        if (! KycAuthority::isKnown($authority)) {
            return null;
        }

        $configured = config('kyc.validity_days.' . KycAuthority::normalise($authority));

        if (! is_int($configured) && ! (is_string($configured) && ctype_digit($configured))) {
            return null;
        }

        $days = (int) $configured;

        return $days > 0 ? $days : null;
    }

    /** Does this authority have a platform-imposed renewal cycle at all? */
    public static function hasPeriod(string $authority): bool
    {
        return self::daysFor($authority) !== null;
    }

    /**
     * The expiry an approval taken NOW would carry, or null when this authority has no period.
     *
     * END OF DAY IS NOT APPLIED HERE. The column is a DATE and `isCurrent()` already reads it as
     * `endOfDay()` plus the grace window, so a time here would be thrown away by one reader and
     * could be compared by another — the shape that makes two mechanisms disagree about a boundary.
     */
    public static function expiryFor(string $authority, ?DateTimeInterface $approvedAt = null): ?Carbon
    {
        $days = self::daysFor($authority);

        if ($days === null) {
            return null;
        }

        return Carbon::instance($approvedAt instanceof DateTimeInterface ? $approvedAt : now())
            ->startOfDay()
            ->addDays($days);
    }

    /**
     * The sentence a merchant and a reviewer both read, in their own language.
     *
     * ONE SOURCE FOR BOTH SCREENS, deliberately: the merchant's verification page states the period
     * so they can plan, and the operator's approve form states it so that leaving the date blank is
     * a known choice rather than an accidental "forever". Two copies of this sentence would be two
     * things to keep in step with one config value.
     */
    public static function noticeFor(string $authority): string
    {
        $days = self::daysFor($authority);

        if ($days === null) {
            return (string) __('No periodic renewal. The document\'s own expiry date applies, and a reviewer may record it.');
        }

        if ($days % 365 === 0) {
            $years = intdiv($days, 365);

            return (string) trans_choice(
                '{1} Valid for one year after approval.|[2,*] Valid for :count years after approval.',
                $years,
                ['count' => $years]
            );
        }

        if ($days % 30 === 0) {
            $months = intdiv($days, 30);

            return (string) trans_choice(
                '{1} Valid for one month after approval.|[2,*] Valid for :count months after approval.',
                $months,
                ['count' => $months]
            );
        }

        return (string) trans_choice(
            '{1} Valid for one day after approval.|[2,*] Valid for :count days after approval.',
            $days,
            ['count' => $days]
        );
    }
}
