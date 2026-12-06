<?php

namespace App\Services\Kyc;

use App\Models\KycVerification;
use DateTimeInterface;

/**
 * KYC-002's RENEWAL CLAUSE, AS A SCREEN MAY STATE IT. THE ONE PLACE A STATUS BECOMES A VERDICT.
 * =================================================================================================
 *
 * WHAT THIS IS FOR. `kyc_verifications.status` is a stored string and `expires_on` is a stored
 * date, and THEY GO OUT OF STEP BY DESIGN. `KycVerification::isCurrent()` reads the DATE, so no
 * authorization answer ever waits for a scheduled command to become correct; `KycRenewal::sweep()`
 * writes `expired` into the STATUS on a daily pass, so the state is visible and the lapse is
 * auditable. Between a lapse and the next sweep the two disagree, and the pessimistic one is right.
 *
 * THE DEFECT THAT PRODUCED THIS CLASS, MEASURED. `resources/views/kyc/index.blade.php` painted the
 * STATUS: a green **Approved** badge with *"Valid until <a date in the past>"* in muted grey under
 * it, on a record `isCurrent()` already called lapsed. The merchant was told they were verified and
 * were not, and the operator's queue -- `submitted` + `in_review` only -- never listed the record
 * at all, so the lapse was invisible from both sides. Neither half was a lie anybody wrote: each
 * screen read a column honestly and nothing in the product turned two columns into one answer.
 *
 * WHY ONE CLASS RATHER THAN A HELPER IN EACH VIEW. CLAUDE.md, earned on a sibling lane the same
 * week: *two guards that make each other untestable are not twice as safe* -- an eligibility rule
 * expressed both in a service method and in the query feeding it let a mutation inverting it
 * SURVIVE, because each covered for the other. A view comparing `$record->expires_on` to `now()`
 * for its badge colour while `isCurrent()` decided the gate is exactly that shape. So:
 *
 *   - `of()` is the ONLY thing that converts a record into what a screen may say, and
 *   - it reaches its answer by ASKING `isCurrent()`, so there is exactly ONE expiry rule, and
 *   - `verifiesToday()` is DERIVED from `of()` rather than being a second rule beside it.
 *
 * `LapsedVerificationNeverReadsAsApprovedTest::test_the_screen_asks_the_standing_rather_than_comparing_dates`
 * forbids a date comparison in either Blade, because a convention is not a control.
 *
 * PESSIMISTIC ON ANYTHING IT DOES NOT RECOGNISE. `status` is a string column -- the vocabulary is
 * enforced at the model's `saving` hook, not by the schema (an `ALTER TABLE` on a live table is an
 * owner escalation here), so a row written by a migration, a seeder or a future status can carry a
 * value this reader has never seen. It answers `NONE`, never `CURRENT`: an unknown state is not an
 * approval. `KycStatusVocabularyTest` pins the vocabulary; this class survives it being widened.
 *
 * IT WRITES NOTHING AND LOGS NOTHING. Rendering a screen must not change a record, and a log line
 * on a read path would put one row per page view into `audit_logs` and need a destination-and-reader
 * entry in the observability inventory for an event that is not a lapse but a LOOK at one. The
 * sweep already logs the transition (`KycAccessLog::VERIFICATION_EXPIRED`), which is the event.
 *
 * WHAT IT DELIBERATELY DOES NOT DO: decide what a lapse COSTS. Nothing in the product depends on a
 * verification -- no payment method, no plan -- and that is `J31`'s open limb, an owner decision.
 * This class makes the state honest on screen; it grants and withdraws nothing.
 */
final class KycStanding
{
    /** No record, or one nobody has submitted yet. Also the answer for a status we cannot read. */
    public const NONE = 'none';

    /** Submitted or in review: the merchant is waiting on the operator. */
    public const PENDING = 'pending';

    public const REJECTED = 'rejected';

    /** Approved AND still good today, by `KycVerification::isCurrent()` and nothing else. */
    public const CURRENT = 'current';

    /**
     * THE STATE THAT HAD NO NAME: the stored status says `approved` and the stored date has passed.
     *
     * Distinct from `EXPIRED` on purpose. `EXPIRED` is a record the sweep has caught up with;
     * `LAPSED` is the same product state before it has, and a merchant seeing it should read
     * "renew" rather than "something went wrong". Both answer `false` to `verifiesToday()`.
     */
    public const LAPSED = 'lapsed';

    /** The sweep has written the lapse into the status. */
    public const EXPIRED = 'expired';

    /**
     * Ordered from "nothing here" to "it has run out", which is the order a screen's label map and
     * its tone map are read in. A set comparison in both directions pins it.
     */
    public const ALL = [
        self::NONE,
        self::PENDING,
        self::REJECTED,
        self::CURRENT,
        self::LAPSED,
        self::EXPIRED,
    ];

    private function __construct()
    {
    }

    /**
     * What may a screen say about this record?
     *
     * @param  KycVerification|null  $record  null means the store has no record for that authority
     */
    public static function of(?KycVerification $record, ?DateTimeInterface $asOf = null): string
    {
        if (! $record instanceof KycVerification) {
            return self::NONE;
        }

        switch ((string) $record->status) {
            case KycVerification::APPROVED:
                // THE ONE EXPIRY RULE IN THE PRODUCT. Not re-implemented here.
                return $record->isCurrent($asOf) ? self::CURRENT : self::LAPSED;

            case KycVerification::EXPIRED:
                return self::EXPIRED;

            case KycVerification::REJECTED:
                return self::REJECTED;

            case KycVerification::SUBMITTED:
            case KycVerification::IN_REVIEW:
                return self::PENDING;

            case KycVerification::UNSUBMITTED:
            default:
                return self::NONE;
        }
    }

    /**
     * Is this authority's verification good TODAY?
     *
     * DERIVED FROM `of()`, deliberately. Written as its own comparison it would be a second rule
     * that could drift from the first, which is the shape that let a sibling lane's mutation live.
     */
    public static function verifiesToday(?KycVerification $record, ?DateTimeInterface $asOf = null): bool
    {
        return self::of($record, $asOf) === self::CURRENT;
    }

    /**
     * Does this standing mean the approval has run out, whether or not the sweep has caught up?
     *
     * The two states a renewal screen groups together, named once so a view does not spell the pair
     * out and get it wrong when a seventh standing arrives.
     */
    public static function hasRunOut(string $standing): bool
    {
        return $standing === self::LAPSED || $standing === self::EXPIRED;
    }

    /**
     * The design-system tone for a standing.
     *
     * `warning` and not `danger` for a lapse: the merchant has not done anything wrong and the
     * action is a renewal. `danger` is the operator's refusal. The dot plus the text carries the
     * meaning in `<x-ss.status-badge>`, so the tone is never the only signal (WCAG 1.4.1).
     */
    public static function tone(string $standing): string
    {
        return match ($standing) {
            self::CURRENT => 'success',
            self::LAPSED, self::EXPIRED => 'warning',
            self::REJECTED => 'danger',
            self::PENDING => 'info',
            default => 'neutral',
        };
    }
}
