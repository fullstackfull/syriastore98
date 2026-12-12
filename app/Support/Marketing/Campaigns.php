<?php

namespace App\Support\Marketing;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `P05-09` — THE CAMPAIGN STORE. EVERY READ AND EVERY WRITE CARRIES A STORE PREDICATE.
 * =================================================================================================
 *
 * A raw query-builder repository -- `DB::table`, written without its call parens here because
 * CLAUDE.md records eight censuses satisfied or broken by prose about the thing they measure --
 * and NOT an Eloquent model, for three reasons and in that order:
 *
 *   1. **CLAUDE.md forbids adding a file to `app/Models/` without editing a paragraph in CLAUDE.md
 *      itself**, because `ClaudeMdCachableModelClaimTest` asserts that directory's contents and its
 *      cached/uncached split against the prose. `ReferralRewards` made the same choice on the same
 *      grounds and recorded it.
 *   2. **A global scope would be inert where it matters.** `config/tenancy.php` has
 *      `null_tenant => 'open'`, so a scope adds NO predicate when no tenant resolves — and the
 *      scheduler command that sends due campaigns resolves none. A model would therefore have
 *      needed an explicit predicate at every call site anyway, which is what this class is.
 *   3. **The `Cachable` trait would be a hazard here.** A campaign's counts are written and then
 *      read on the screen the merchant is already looking at; CLAUDE.md records four measured false
 *      readings from that trait, one of them in `CustomerSegment::customers()` in this same feature.
 *
 * SO THE TENANT CHECK IS AN EXPLICIT COLUMN COMPARISON, WRITTEN ONCE PER STATEMENT, HERE.
 * `CampaignSendTest` drives two stores and asserts that no method answers about the other, in
 * both directions — including the one shape that matters most, `find()` with a FOREIGN id, which
 * must answer null rather than a row.
 *
 * -------------------------------------------------------------------------------------------------
 * `$storeId` IS ALWAYS A PARAMETER AND NEVER READ FROM THE REQUEST OR THE SESSION
 * -------------------------------------------------------------------------------------------------
 *
 * Every method takes the store as an argument, and the ONE place it is resolved is the controller's
 * `OperatorStoreSelection::reportStoreId()`. CLAUDE.md: *"a tenant predicate built from
 * caller-supplied input is not a tenant check — it only compares the caller's own two values"*, and
 * *"`getCurrentStore()` reads the DEFAULT guard"*, which answers for a merchant even on a storefront
 * request. A class that read either would be the fifth instance of a defect this project has already
 * had four of.
 *
 * -------------------------------------------------------------------------------------------------
 * `available()` EXISTS BECAUSE THE TABLES ARE A DEVELOPMENT MIGRATION
 * -------------------------------------------------------------------------------------------------
 *
 * Same posture as `ReferralRewards::available()` and `LoyaltyLedger::available()`: no production
 * migration is authorised, so every entry point asks whether the structure is there and the feature
 * is simply absent where it is not — a screen that says so, not a 500. A `Schema::hasTable()` per
 * request is one cheap query against the connection's own schema cache.
 */
final class Campaigns
{
    public const TABLE = 'marketing_campaigns';

    public const RECIPIENTS_TABLE = 'marketing_campaign_recipients';

    /** A subject and a body long enough to be a real message and short enough not to be an attack. */
    public const MAX_NAME = 160;

    public const MAX_SUBJECT = 200;

    public const MAX_BODY = 20000;

    private function __construct()
    {
    }

    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasTable(self::RECIPIENTS_TABLE);
    }

    /**
     * ONE PAGE OF A STORE'S CAMPAIGNS, newest first.
     *
     * Paginated, because `CustomerSegmentController::show()` records the reason: a real store's list
     * is not a page. The page NUMBER comes from Laravel's own resolver, so nothing here reads the
     * request either.
     */
    public static function page(int $storeId, int $perPage = 20): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * ONE CAMPAIGN OF THIS STORE, or null.
     *
     * THE ID IS CAST WITH `FILTER_VALIDATE_INT` AND NOT `(int)`. The project skill is explicit:
     * `is_numeric` accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to row 5, so a
     * strict parse is the only one that asks the same question the engine will. A value that is not
     * an integer is not an id and answers null here rather than becoming `0`.
     */
    public static function find(int $storeId, mixed $id): ?object
    {
        $parsed = self::parseId($id);

        if ($parsed === null) {
            return null;
        }

        return DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('id', $parsed)
            ->first();
    }

    public static function parseId(mixed $id): ?int
    {
        $parsed = filter_var($id, FILTER_VALIDATE_INT);

        return ($parsed === false || $parsed <= 0) ? null : $parsed;
    }

    /**
     * CREATE A DRAFT.
     *
     * `store_id` and `created_by` are arguments rather than part of `$attributes`, so no caller can
     * pass a tenant in with the message. That is the same reason `CustomerSegment::$fillable` names
     * neither: *"a fillable `store_id` is one mass-assignment away from a merchant placing a segment
     * in another tenant"*.
     */
    public static function createDraft(
        int $storeId,
        int $createdBy,
        string $name,
        string $subject,
        string $body,
        ?int $segmentId,
        ?string $segmentName,
    ): int {
        $now = now();

        return (int) DB::table(self::TABLE)->insertGetId([
            'store_id' => $storeId,
            'created_by' => $createdBy,
            'name' => mb_substr($name, 0, self::MAX_NAME),
            'channel' => Channel::Email->value,
            'subject' => mb_substr($subject, 0, self::MAX_SUBJECT),
            'body' => mb_substr($body, 0, self::MAX_BODY),
            'segment_id' => $segmentId,
            'segment_name_at_send' => $segmentName === null ? null : mb_substr($segmentName, 0, self::MAX_NAME),
            'status' => CampaignStatus::Draft->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * SCHEDULE, or move a schedule.
     *
     * Returns false when the row is not this store's or is no longer editable — the SAME answer for
     * both, deliberately: a merchant of store A must not be able to tell a store-B campaign id from
     * a nonexistent one, and a handler that distinguished them would be an enumeration oracle.
     */
    public static function schedule(int $storeId, int $id, \DateTimeInterface $at): bool
    {
        return DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('id', $id)
            ->whereIn('status', [CampaignStatus::Draft->value, CampaignStatus::Scheduled->value])
            ->update([
                'status' => CampaignStatus::Scheduled->value,
                'scheduled_at' => $at,
                'updated_at' => now(),
            ]) > 0;
    }

    public static function cancel(int $storeId, int $id): bool
    {
        return DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('id', $id)
            ->whereIn('status', [CampaignStatus::Draft->value, CampaignStatus::Scheduled->value])
            ->update([
                'status' => CampaignStatus::Cancelled->value,
                'scheduled_at' => null,
                'updated_at' => now(),
            ]) > 0;
    }

    /**
     * TAKE OWNERSHIP OF A SEND, OR LOSE THE RACE.
     *
     * A CONDITIONAL `UPDATE` AND NOT A READ-THEN-WRITE. The scheduler command and the merchant's own
     * Send button can fire within the same second, and a `select` followed by an `update` has a
     * window between them in which both see `scheduled`. Here the engine decides: the statement
     * carries the expected status in its own `WHERE`, so exactly one of two concurrent callers gets
     * a non-zero row count and the other is told no.
     *
     * This is the `NudgeLedger::reserve()` shape, and it is why `Sending` is a state rather than a
     * label — see {@see CampaignStatus}.
     */
    public static function claimForSending(int $storeId, int $id): bool
    {
        return DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('id', $id)
            ->whereIn('status', [CampaignStatus::Draft->value, CampaignStatus::Scheduled->value])
            ->update([
                'status' => CampaignStatus::Sending->value,
                'started_at' => now(),
                'updated_at' => now(),
            ]) > 0;
    }

    /**
     * RECORD THE RESULT. The counts come from the rows the same run wrote, counted here rather than
     * accumulated in PHP, so the stored figure and the rows cannot disagree even if the loop threw
     * part way.
     */
    public static function finish(int $storeId, int $id): void
    {
        $counts = self::countsFor($storeId, $id);

        DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('id', $id)
            ->update([
                'status' => CampaignStatus::Sent->value,
                'finished_at' => now(),
                'eligible_count' => $counts['eligible'],
                'sent_count' => $counts[CampaignOutcome::SENT],
                'excluded_count' => $counts[CampaignOutcome::EXCLUDED],
                'failed_count' => $counts[CampaignOutcome::FAILED],
                'updated_at' => now(),
            ]);
    }

    /**
     * THE RECIPIENT ROWS, COUNTED BY OUTCOME.
     *
     * `eligible` IS NOT A FOURTH OUTCOME. It is "the contacts we were willing to message", i.e. sent
     * plus failed — a transport failure was eligible and did not arrive. Deriving it rather than
     * storing a separate tally means the arithmetic cannot drift from the rows.
     *
     * @return array{eligible: int, sent: int, excluded: int, failed: int}
     */
    public static function countsFor(int $storeId, int $id): array
    {
        $sent = self::countByOutcome($storeId, $id, CampaignOutcome::SENT);
        $failed = self::countByOutcome($storeId, $id, CampaignOutcome::FAILED);

        return [
            'eligible' => $sent + $failed,
            CampaignOutcome::SENT => $sent,
            CampaignOutcome::EXCLUDED => self::countByOutcome($storeId, $id, CampaignOutcome::EXCLUDED),
            CampaignOutcome::FAILED => $failed,
        ];
    }

    /**
     * ONE INDEXED COUNT, AND NOT A `GROUP BY` WITH A RAW PROJECTION.
     *
     * The obvious form of `countsFor()` is a raw projection of the outcome and a count, grouped by
     * outcome, and it was written that way first -- the method name is deliberately not spelled with
     * its call parens here, because CLAUDE.md records eight censuses satisfied or broken by prose
     * about the thing they measure, and this is a comment about a raw-query census. `tests/Feature/Tenancy/BuilderRawQueryVisibilityTest`
     * censuses every raw call site under `app/` and `packages/` and pins the totals, and CLAUDE.md
     * records what happens next: *"`tests/Feature/Tenancy` is in no lane's per-slice set"*, so a
     * raw projection added here reddens a REQUIRED gate on somebody else's merge two merges later.
     * Three and five bounded `COUNT(*)`s over `(store_id, campaign_id)` and `outcome`, both indexed,
     * are cheaper to read and add nothing to that census.
     */
    private static function countByOutcome(int $storeId, int $id, string $outcome): int
    {
        return DB::table(self::RECIPIENTS_TABLE)
            ->where('store_id', $storeId)
            ->where('campaign_id', $id)
            ->where('outcome', $outcome)
            ->count();
    }

    /**
     * WHY THE EXCLUDED WERE EXCLUDED, grouped.
     *
     * @return array<string, int> reason => count, highest first
     */
    public static function exclusionReasonsFor(int $storeId, int $id): array
    {
        $out = [];

        /*
         * THE CLOSED SET IS ITERATED, which is the safe-set form CLAUDE.md argues for: a `GROUP BY
         * reason` would faithfully report a reason string nobody has written a sentence for, and the
         * screen would print a raw key at a merchant. Every reason the sender can write is a member
         * of `EXCLUSION_REASONS`, which is iterated rather than grouped-over, so iterating the set
         * cannot silently drop one -- and a reason added to the enum without a label surfaces as a
         * blank rather than reaching a screen as a raw key.
         */
        foreach (CampaignOutcome::EXCLUSION_REASONS as $reason) {
            $count = DB::table(self::RECIPIENTS_TABLE)
                ->where('store_id', $storeId)
                ->where('campaign_id', $id)
                ->where('outcome', CampaignOutcome::EXCLUDED)
                ->where('reason', $reason)
                ->count();

            if ($count > 0) {
                $out[$reason] = $count;
            }
        }

        arsort($out);

        return $out;
    }

    /** One page of the per-recipient record. Masked addresses only — the table stores no others. */
    public static function recipientPage(int $storeId, int $id, int $perPage = 50): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return DB::table(self::RECIPIENTS_TABLE)
            ->where('store_id', $storeId)
            ->where('campaign_id', $id)
            ->orderBy('outcome')
            ->orderBy('id')
            ->paginate($perPage);
    }

    /**
     * RECORD ONE RECIPIENT, ONCE.
     *
     * `insertOrIgnore` AND THE UNIQUE INDEX TOGETHER. A re-run of an interrupted send must not
     * message anybody twice, and the sender asks this BEFORE handing anything to the transport: a
     * row that already exists means this contact was dealt with, so the send is skipped. That makes
     * the index the duplication control rather than the sender's own bookkeeping, which is the
     * `MKT-007` requirement — *"without duplication"* — implemented the way `NudgeLedger` does it.
     *
     * @return bool true when this call created the row, false when one already existed
     */
    public static function recordRecipient(
        int $storeId,
        int $campaignId,
        ?int $customerId,
        string $contactHash,
        ?string $contactMask,
        string $outcome,
        ?string $reason,
        bool $sent = false,
    ): bool {
        $now = now();

        return DB::table(self::RECIPIENTS_TABLE)->insertOrIgnore([
            'store_id' => $storeId,
            'campaign_id' => $campaignId,
            'customer_id' => $customerId,
            'channel' => Channel::Email->value,
            'contact_hash' => $contactHash,
            'contact_mask' => $contactMask,
            'outcome' => $outcome,
            'reason' => $reason,
            'sent_at' => $sent ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]) > 0;
    }

    /**
     * THE CAMPAIGNS WHOSE SCHEDULE HAS COME, ACROSS EVERY STORE.
     *
     * THE ONE METHOD WITH NO STORE PREDICATE, and it is the scheduler's own entry point. It returns
     * the `store_id` of each row so the caller sends per tenant with that tenant's value; it does
     * not read a tenant from anywhere, because a console command resolves none. `CampaignSendTest`
     * asserts that the rows it returns carry their own store and that the sender uses that value
     * rather than a resolved one.
     *
     * @return Collection<int, object>
     */
    public static function due(\DateTimeInterface $now, int $limit = 50): Collection
    {
        return DB::table(self::TABLE)
            ->where('status', CampaignStatus::Scheduled->value)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', $now)
            ->orderBy('scheduled_at')
            ->limit($limit)
            ->get();
    }
}
