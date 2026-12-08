<?php

namespace App\Services\Kyc;

use App\Models\KycDocument;
use App\Models\KycVerification;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;

/**
 * KYC-002's REVIEW AND RENEWAL CLAUSES, THE OPERATOR'S HALF — WHO IS VERIFIED, WHAT HAS LAPSED, AND
 * WHAT LAPSES NEXT.
 * =================================================================================================
 *
 * WHY THIS EXISTS, measured 2026-12-06 before writing a line of it. `KycVerificationController@queue`
 * — the only operator screen in the family — reads
 * `whereIn('status', [SUBMITTED, IN_REVIEW])`. So the operator can see what is WAITING and nothing
 * else: not who is verified, not who stopped being verified, not who is about to. Three consequences
 * an operator actually meets, none of them hypothetical:
 *
 *   1. **"Is this merchant verified?" has no screen.** An approved record leaves the queue and is
 *      never shown again on any operator surface. The merchant's own `kyc.index` shows it; the
 *      person who approved it cannot see it afterwards.
 *   2. **A LAPSE IS INVISIBLE, AND IT IS INVISIBLE IN THE DIRECTION THAT MISLEADS.** When the daily
 *      sweep moves an approved record to `expired` it does not re-enter the queue (the queue reads
 *      `submitted`/`in_review`), so a verification the platform relied on silently disappears with
 *      nobody told. `KycRenewal::dueForRenewal()` answers "what lapses soon" and is **per store**,
 *      called only from the merchant's own page — the operator has no platform-wide reader at all.
 *   3. **BETWEEN LAPSE AND SWEEP THE STORED STATUS IS WRONG, and a screen that reads it repeats the
 *      error.** `KycRenewal`'s own docblock makes the point for the gate: `isCurrent()` reads the
 *      stored DATE, so "a record whose expiry passed an hour ago is already not current whether or
 *      not the sweep has run". A SCREEN built on `status` inherits the opposite property — it says
 *      `approved` until a cron job gets round to it. The sweep is scheduled daily (`J85`), so the
 *      window is up to a day in development; in an environment where nothing runs the scheduler it
 *      is unbounded, and this repository cannot say what production runs.
 *
 * SO THIS READER IS DELIBERATELY DATE-FIRST, NOT STATUS-FIRST, and its predicate is the SAME
 * predicate: `lapsed()` reproduces `KycRenewal::sweep()`'s cutoff arithmetic, which agrees with
 * `KycVerification::isCurrent()` on every boundary day (driven in
 * `OperatorSeesTheVerifiedPopulationTest`, both directions, with the grace window at 0 and at 2).
 * A record this reader calls lapsed is one the gate already
 * refuses. **That agreement is the whole value of the class and is why it is asserted rather than
 * argued:** a second expression of "is this still valid" that drifted from the gate's would make the
 * operator's screen and the product's behaviour disagree, which is worse than having no screen.
 *
 * WHAT THIS DOES NOT DO, and the omission is the requirement being respected rather than ducked:
 * nothing happens to a lapsed store. No suspension, no notification, no withdrawn plan. What a
 * lapse COSTS is an owner decision (`D-P6-46`, and `J31`'s own answer left it open), and a reader
 * that acted would be a business rule nobody approved. This class makes the state VISIBLE. That is
 * also why `sweep_is_behind` is reported as a FACT about the records rather than as an alert: it
 * says how many rows the table still calls approved past their expiry, which is a statement about
 * this installation's scheduler and not about any merchant.
 *
 * ------------------------------------------------------------------------------------------------
 *  TENANCY — STATED, NEVER INHERITED
 * ------------------------------------------------------------------------------------------------
 *
 * **EVERY READ HERE IS DELIBERATELY PLATFORM-WIDE AND CARRIES NO `store_id` PREDICATE.** That is
 * legitimate for exactly one principal and this class is reachable from exactly one place: the
 * operator-only `platform/verification` handler, which asks `KycAccess::permitsAnyStore()` —
 * `UserPolicy::isOperator()`, a string comparison on `users.type`, operator-first, never a Laratrust
 * permission (a merchant creates their own roles, so a permission name here would be substantially
 * self-assignable).
 *
 * `KycVerification` and `KycDocument` are **NOT** in `config/tenancy.php`'s `scoped_models` — their
 * own docblocks record why, and `null_tenant => 'open'` is the reason: the scope adds no predicate
 * when no tenant resolves, which is precisely the operator's case. So there is no scope to lean on
 * and none is leaned on. The absence of a predicate here is a decision, written down, and not the
 * global scope quietly declining to add one.
 *
 * **NO REQUEST INPUT REACHES A PREDICATE.** The one argument a caller may pass through from a query
 * string is `$authority`, which is normalised through `KycAuthority` and **dropped unless
 * `isKnown()`** — an allowlist of three constants, not a value compared against itself. There is no
 * store id parameter at all, deliberately: `KycRenewal::sweep()` gives the reason for its own
 * signature, and the same reason applies here. A merchant's view of their own records stays
 * `KycRenewal::dueForRenewal()`, which takes a store id its caller derives from the principal.
 */
final class KycRoster
{
    /** How many rows a list on the screen may hold. The same bound the review queue uses. */
    public const LIMIT = 200;

    private function __construct()
    {
    }

    /**
     * THE OPERATOR'S PICTURE OF THE WHOLE PLATFORM, as of a moment.
     *
     * `$asOf` is injectable because a date-dependent reader that can only be measured "now" is a
     * harness that reads differently on the 1st of the month; CLAUDE.md records a money check that
     * failed against correct behaviour for exactly that reason.
     *
     * @return array{
     *     as_of: Carbon,
     *     notice_days: int,
     *     grace_days: int,
     *     authority: string|null,
     *     per_authority: array<string, array{current:int, awaiting:int, lapsed:int, expired:int, rejected:int}>,
     *     current: Collection<int, KycVerification>,
 *     lapsed: Collection<int, KycVerification>,
     *     lapsing: Collection<int, KycVerification>,
     *     lapsed_documents: int,
     *     sweep_is_behind: int
     * }
     */
    public static function forOperator(?DateTimeInterface $asOf = null, ?string $authority = null): array
    {
        $at = $asOf ? Carbon::instance(Carbon::parse($asOf)) : Carbon::instance(now());
        $only = is_string($authority) && KycAuthority::isKnown($authority)
            ? KycAuthority::normalise($authority)
            : null;

        $cutoff = self::cutoff($at);
        $notice = self::noticeDays();

        /*
         * THE VERIFIED LIST IS NAMED AND NOT ONLY COUNTED, because "is this merchant verified?" was
         * the first of the three questions with no screen and a figure does not answer it. Bounded
         * like every other list here; the authority filter is the operator's way of narrowing it.
         *
         * A record with NO expiry date is current forever by `isCurrent()`'s own rule, so it
         * belongs in this list and in no other — which is why the null is excluded from the two
         * date-bounded queries below rather than left to SQL's three-valued logic to drop quietly.
         */
        $current = self::approved($only)
            ->where(function ($query) use ($cutoff): void {
                $query->whereNull('expires_on')->orWhere('expires_on', '>=', $cutoff);
            })
            ->orderBy('store_id')
            ->limit(self::LIMIT)
            ->get();

        $lapsed = self::approved($only)
            ->whereNotNull('expires_on')
            ->where('expires_on', '<', $cutoff)
            ->orderBy('expires_on')
            ->limit(self::LIMIT)
            ->get();

        $lapsing = self::approved($only)
            ->whereNotNull('expires_on')
            ->where('expires_on', '>=', $cutoff)
            ->where('expires_on', '<=', $at->copy()->addDays($notice)->toDateString())
            ->orderBy('expires_on')
            ->limit(self::LIMIT)
            ->get();

        return [
            'as_of' => $at,
            'notice_days' => $notice,
            'grace_days' => self::graceDays(),
            'authority' => $only,
            'per_authority' => self::perAuthority($at, $only),
            'current' => $current,
            'lapsed' => $lapsed,
            'lapsing' => $lapsing,
            'lapsed_documents' => self::lapsedDocumentCount($only, $cutoff),
            'sweep_is_behind' => self::approved($only)
                ->whereNotNull('expires_on')
                ->where('expires_on', '<', $cutoff)
                ->count(),
        ];
    }

    /**
     * ONE COLUMN PER AUTHORITY, BECAUSE `KYC-003` FORBIDS THE CONFLATION.
     *
     * A single "verified stores" figure would be the exact conflation that requirement rules out:
     * Store Syria's own verification, a payment provider's and a government licence body's are three
     * different answers and no column anywhere in this schema answers "is this store verified"
     * without naming an authority. Every authority gets a row even when it holds nothing, so an
     * authority that collects no documents reads as a deliberate zero rather than as an absence.
     *
     * `current` is DERIVED, not counted: the table's `approved` minus the rows whose expiry has
     * passed. So the figure is the one the gate would give, not the one the stored status gives.
     *
     * @return array<string, array{current:int, awaiting:int, lapsed:int, expired:int, rejected:int}>
     */
    private static function perAuthority(Carbon $at, ?string $only): array
    {
        $cutoff = self::cutoff($at);
        $rows = [];

        foreach (KycAuthority::ALL as $authority) {
            if ($only !== null && $authority !== $only) {
                continue;
            }

            $approved = self::approved($authority)->count();
            $lapsed = self::approved($authority)
                ->whereNotNull('expires_on')
                ->where('expires_on', '<', $cutoff)
                ->count();

            $rows[$authority] = [
                'current' => max(0, $approved - $lapsed),
                'awaiting' => KycVerification::query()
                    ->where('authority', $authority)
                    ->whereIn('status', [KycVerification::SUBMITTED, KycVerification::IN_REVIEW])
                    ->count(),
                'lapsed' => $lapsed,
                'expired' => KycVerification::query()
                    ->where('authority', $authority)
                    ->where('status', KycVerification::EXPIRED)
                    ->count(),
                'rejected' => KycVerification::query()
                    ->where('authority', $authority)
                    ->where('status', KycVerification::REJECTED)
                    ->count(),
            ];
        }

        return $rows;
    }

    /** Approved records, optionally for one authority. No store predicate: see the class docblock. */
    private static function approved(?string $authority)
    {
        $query = KycVerification::query()->where('status', KycVerification::APPROVED);

        if ($authority !== null) {
            $query->where('authority', KycAuthority::normalise($authority));
        }

        return $query;
    }

    /** Approved DOCUMENTS past their expiry — the same arithmetic, on the other table. */
    private static function lapsedDocumentCount(?string $authority, string $cutoff): int
    {
        $query = KycDocument::query()
            ->where('status', KycDocument::APPROVED)
            ->whereNotNull('expires_on')
            ->where('expires_on', '<', $cutoff);

        if ($authority !== null) {
            $query->where('authority', KycAuthority::normalise($authority));
        }

        return $query->count();
    }

    /**
     * THE LAPSE BOUNDARY, AND IT IS A COPY OF `KycRenewal::sweep()`'s ON PURPOSE.
     *
     * Reproduced rather than imported because `sweep()` keeps its cutoff in a local variable, and a
     * screen computing a DIFFERENT boundary from the gate is the defect this class exists to avoid.
     * `OperatorSeesTheVerifiedPopulationTest::test_the_roster_and_the_gate_agree_on_every_boundary_day`
     * drives the two against each other on the day before, the day of and the day after expiry, at
     * grace 0 and 2, so the day one of them changes the other says so.
     */
    private static function cutoff(Carbon $at): string
    {
        return $at->copy()->subDays(self::graceDays())->startOfDay()->toDateString();
    }

    private static function graceDays(): int
    {
        return max(0, (int) config('kyc.expiry_grace_days', 0));
    }

    private static function noticeDays(): int
    {
        return max(0, (int) config('kyc.renewal_notice_days', 30));
    }

    /**
     * A MACHINE STATUS, IN THE READER'S LANGUAGE.
     *
     * The review queue printed `$document->status` raw, so an Arabic operator read the English word
     * `approved` on an otherwise Arabic page. The two models' status vocabularies are closed
     * constant lists, so every value can be translated and the completeness ASSERTED in both
     * locales — which is the difference from `KycAuthority::kindLabel()`, whose vocabulary is
     * owner-configured and therefore needs a humanising fallback.
     *
     * The fallback here is the MACHINE NAME unchanged rather than a humanised one, deliberately: a
     * humanised fallback is indistinguishable from a translation to anybody reading English, which
     * is the trap `resources/lang/en/kyc.php`'s own header records. A raw `in_review` on the screen
     * is visibly untranslated and gets reported.
     */
    public static function statusLabel(string $status): string
    {
        $key = 'kyc.status.' . $status;

        return Lang::has($key) ? (string) __($key) : $status;
    }
}
