<?php

namespace App\Services\Kyc;

use App\Models\KycVerification;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * `D-29` — WHAT A LAPSED VERIFICATION COSTS: MONEY CANNOT LEAVE, AND NOTHING ELSE CHANGES.
 * =================================================================================================
 *
 * THE RULING, 2026-12-06, in its load-bearing part: *a lapsed or expired KYC verification restricts
 * WITHDRAWALS, not selling. Per-authority, configurable, with notice and a grace period.* A store
 * with a lapsed document keeps trading and keeps accruing; it cannot withdraw until it re-verifies.
 * The reason is recorded with the decision rather than invented here: financial correctness is the
 * interest KYC actually serves, and blocking selling would punish the merchant's shoppers for a
 * date on a document.
 *
 * Until this existed the answer was *nothing happens*, measured and asserted — `KycRenewal`'s own
 * docblock said so — which made the operator's roster a figure nobody could act on.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE CENTRAL RULE: A LAPSE IS NOT AN ABSENCE, AND GETTING THAT BACKWARDS LOCKS OUT THE PLATFORM
 * ------------------------------------------------------------------------------------------------
 *
 * **A lapse is a verification that WAS valid and stopped being.** `approved` with its expiry past,
 * or `expired`. A store with **no record**, or one that is `unsubmitted`, `submitted` or
 * `in_review`, is **not restricted** — the platform never told it that document was required.
 *
 * That is not a softening of the ruling; it is what makes the ruled default shippable. Four of the
 * six `config('kyc.document_kinds')` cells are deliberately EMPTY, so **no store can ever be
 * verified for `payment_provider` or `government_licence`** — if "not verified" counted as a lapse,
 * the three `true`s the ruling asked for would have blocked **every withdrawal on the platform** on
 * the day they shipped, for a verification nobody has decided to collect. Both halves are driven in
 * `WithdrawalIsRefusedAfterAVerificationLapsesTest`.
 *
 * ------------------------------------------------------------------------------------------------
 *  ONE DATE ARITHMETIC, REUSED — THE GATE'S
 * ------------------------------------------------------------------------------------------------
 *
 * `KycVerification::isCurrent()` is the question, called per record. It reads the stored DATE and
 * the configured grace window, so this restriction, the operator's roster figure and the renewal
 * sweep cannot disagree about which day a verification stopped counting — and a missed sweep cannot
 * GRANT a withdrawal, because nothing here reads the stored status to decide that a record is still
 * valid. `KycRoster` was built on the same predicate and `OperatorSeesTheVerifiedPopulationTest`
 * already drives it against the gate on three boundary days at grace 0 and 2; this class adds no
 * third expression of it, deliberately, because that is the drift the roster's own docblock warns
 * about.
 *
 * The one place the stored status IS read is the other direction: `EXPIRED` restricts on its own,
 * whatever the dates say, because the sweep writes that only after the dates said so and a record
 * an operator rejected or expired by hand must not be rescued by a null `expires_on`.
 *
 * ------------------------------------------------------------------------------------------------
 *  TENANCY — STATED, AND THE STORE IS THE CALLER'S PRINCIPAL
 * ------------------------------------------------------------------------------------------------
 *
 * Every read here carries an explicit `store_id` predicate and **the id is a required argument**;
 * `KycVerification` is not in `config/tenancy.php`'s `scoped_models`, so with `null_tenant =>
 * 'open'` the global scope would add nothing for any principal and there is nothing to lean on.
 *
 * **THE CALLER MUST DERIVE THAT ID FROM THE AUTHENTICATED PRINCIPAL AND NEVER FROM REQUEST INPUT**
 * — a predicate built from a caller-supplied `store_id` only compares the caller's own two values,
 * which CLAUDE.md records as four separate defects. At the withdrawal door the id comes from
 * `getCurrentStore()` (the merchant's own `current_store`), which the handler had already resolved
 * and already refused when empty, and for the operator path from the WITHDRAWAL ROW's own
 * `store_id`. A non-positive id returns "not restricted" rather than "restricted", and that is the
 * safe direction here precisely because this class cannot see who is asking: a service that refused
 * on a missing id would turn every unauthenticated or mis-wired call into a money refusal the
 * merchant cannot clear by re-verifying. The id's provenance is the CALLER's invariant, and the
 * test drives the real door rather than this method.
 */
final class KycWithdrawalRestriction
{
    private function __construct()
    {
    }

    /**
     * The authorities whose lapsed verification is currently blocking withdrawals for this store.
     *
     * Empty means nothing is blocking. One entry per authority, in `KycAuthority::ALL` order so the
     * message a merchant reads is stable between requests.
     *
     * @return Collection<int, KycVerification>
     */
    public static function lapsedFor(int $storeId, ?DateTimeInterface $asOf = null): Collection
    {
        if ($storeId <= 0) {
            return new Collection();
        }

        $at = $asOf ? Carbon::instance(Carbon::parse($asOf)) : Carbon::instance(now());

        /*
         * EVERY RECORD FOR THE STORE, AND THE DECISION IS `restricts()`'s ALONE.
         *
         * A `whereIn('status', [APPROVED, EXPIRED])` here read better and was REMOVED on measurement:
         * with it, the "an absence is not a lapse" rule lived in two places, and the mutation that
         * deletes either one SURVIVED — each guard covered for the other, so nothing in the suite
         * was actually asserting the rule that stops the ruled default pausing every withdrawal on
         * the platform. Two guards that make each other untestable are worse than one that is
         * driven. There are at most three records per store (one per authority, unique), so the
         * narrower query bought nothing either.
         */
        return KycVerification::query()
            ->where('store_id', $storeId)
            ->get()
            ->filter(static fn (KycVerification $record): bool => self::restricts($record, $at))
            ->sortBy(static fn (KycVerification $record): int => array_search(
                (string) $record->authority,
                KycAuthority::ALL,
                true
            ) ?: 0)
            ->values();
    }

    /** Does a lapse block money leaving this store's wallet right now? */
    public static function blocks(int $storeId, ?DateTimeInterface $asOf = null): bool
    {
        return self::lapsedFor($storeId, $asOf)->isNotEmpty();
    }

    /**
     * ONE RECORD'S CONTRIBUTION, so the rule is in one place and readable.
     *
     * `EXPIRED` restricts unconditionally; `APPROVED` restricts only once `isCurrent()` says it has
     * stopped being current. **EVERY OTHER STATUS IS AN ABSENCE AND RETURNS FALSE HERE** —
     * `unsubmitted`, `submitted`, `in_review` and `rejected` are states in which the platform has
     * never told the store that document was required, and four of the six document-kind cells are
     * deliberately empty, so treating any of them as a lapse would pause every withdrawal on the
     * platform. This method is the ONLY place that rule lives, deliberately: see `lapsedFor()`.
     */
    private static function restricts(KycVerification $record, Carbon $at): bool
    {
        if (! self::enabledFor((string) $record->authority)) {
            return false;
        }

        if ((string) $record->status === KycVerification::EXPIRED) {
            return true;
        }

        return (string) $record->status === KycVerification::APPROVED
            && ! $record->isCurrent($at);
    }

    /**
     * Is the restriction switched on for this authority?
     *
     * Per-authority and configurable, as ruled. An authority absent from the map defaults to
     * **true**: the ruled default is the restricting one, and a new authority appearing in
     * `KycAuthority::ALL` without a config entry must not silently cost nothing.
     */
    public static function enabledFor(string $authority): bool
    {
        $map = (array) config('kyc.restrictions.withdrawals', []);
        $key = KycAuthority::isKnown($authority) ? KycAuthority::normalise($authority) : $authority;

        return (bool) ($map[$key] ?? true);
    }

    /**
     * THE NOTICE BEFORE THE CLIFF — what is still valid today and stops being soon.
     *
     * The ruling asks for notice *"before the cliff, not at it"*, so this answers for records that
     * are STILL CURRENT: a merchant warned on the day it stops is not warned. The window is
     * `kyc.renewal_notice_days`, the same one `KycRenewal::dueForRenewal()` reads for documents, and
     * the currency question is the gate's own `isCurrent()` — no third reading of either.
     *
     * A record whose restriction is switched off never produces a notice, because the notice's whole
     * content is what will stop working.
     *
     * @return Collection<int, KycVerification>
     */
    public static function lapsingSoonFor(int $storeId, ?DateTimeInterface $asOf = null): Collection
    {
        if ($storeId <= 0) {
            return new Collection();
        }

        $at = $asOf ? Carbon::instance(Carbon::parse($asOf)) : Carbon::instance(now());
        $deadline = $at->copy()->addDays(max(0, (int) config('kyc.renewal_notice_days', 30)));

        return KycVerification::query()
            ->where('store_id', $storeId)
            ->where('status', KycVerification::APPROVED)
            ->whereNotNull('expires_on')
            ->orderBy('expires_on')
            ->get()
            ->filter(static fn (KycVerification $record): bool => self::enabledFor((string) $record->authority)
                && $record->isCurrent($at)
                && ! $record->isCurrent($deadline))
            ->values();
    }

    /**
     * The merchant-facing sentence, naming the authority and the date.
     *
     * Built here rather than in a view because two surfaces say it — the finance screen and the
     * verification screen — and a second copy of a money refusal's wording is how one of them comes
     * to say something the door does not do.
     */
    public static function refusalMessage(int $storeId, ?DateTimeInterface $asOf = null): string
    {
        $names = self::lapsedFor($storeId, $asOf)
            ->map(static fn (KycVerification $record): string => KycAuthority::label((string) $record->authority))
            ->all();

        /* The Arabic comma, chosen in PHP rather than as a translation key: a key of `', '` would
           render as itself when missing, which is correct in English and wrong in Arabic with no
           error anywhere. */
        $glue = app()->getLocale() === 'ar' ? '، ' : ', ';

        return __('Withdrawals are paused because a verification has expired: :kinds. Upload a current document on the verification screen. Selling, orders and payments into your balance are unaffected.', [
            'kinds' => $names === [] ? __('Store Syria verification') : implode($glue, $names),
        ]);
    }
}
