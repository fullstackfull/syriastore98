<?php

namespace App\Support\Saas;

use App\Models\Plan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SAAS-002 — THE MERCHANT'S OWN CANCELLATION: STATED, DATED, AND REVERSIBLE.
 * =================================================================================================
 *
 * `SAAS-002` is «الترقيات والتخفيضات والتجديد وفترات السماح». Upgrades and downgrades run through
 * `User::assignPlan()`, renewal and grace are built — and a merchant who simply wanted to STOP had
 * no mechanism at all. Measured: there is no auto-renewal in this product (no stored card, no
 * recurring charge, no billing job), so the only way to stop was to stop paying and discover the
 * consequences at the next login, when `AuthenticatedSessionController::store()` downgrades a
 * lapsed account to plan 1.
 *
 * **THIS CLASS STOPS NO CHARGE AND MUST NOT BE DESCRIBED AS DOING SO.** There is none to stop. It
 * records a decision, dates it, says what it will cost in the free plan's own figures, and lets the
 * merchant undo it. The alternative — a "cancel" button that silently did nothing but set a flag —
 * would be worse than none, because it would imply a billing effect that does not exist.
 *
 * -------------------------------------------------------------------------------------------------
 * END OF TERM, NEVER IMMEDIATE. THE MONEY ARGUMENT IS THE SAME ONE `J28` WAS RAISED ABOUT.
 * -------------------------------------------------------------------------------------------------
 *
 * `effectiveAt()` is the merchant's own `plan_expire_date` at the moment they cancel: the last day
 * they have paid for. Ending service on the day of the request would destroy paid-for time, which
 * is the defect `J28` identified in renewal arithmetic, inverted — there a renewal threw away
 * unused days, here a cancellation would. Nothing is refunded and nothing is deleted
 * (`SAAS-006`), so the merchant loses neither money nor data by deciding early.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SUBJECT IS ALWAYS THE TENANT ROOT, AND THE ACTOR IS RECORDED SEPARATELY.
 * -------------------------------------------------------------------------------------------------
 *
 * A subscription belongs to the account that pays for it, so `cancel()` takes the owner. A staff
 * member with the permission may take the decision, and `cancelled_by` records who did — a support
 * conversation about "I never cancelled this" is unanswerable from a boolean.
 *
 * -------------------------------------------------------------------------------------------------
 * A RAW `DB::table()` REPOSITORY, for the reasons `SubscriptionInvoices` gives: a narrow surface
 * that cannot be amended by accident, and `app/Models/` is a censused directory whose contents are
 * asserted against a shared instruction file.
 */
final class SubscriptionCancellations
{
    private function __construct()
    {
    }

    /**
     * The live cancellation for an account, or null.
     *
     * The most recent row that has not been resumed. Ordered by id and not by `requested_at`,
     * because two decisions taken in one second must still have an order, and the key is the only
     * total order the table has.
     *
     * @return array<string, mixed>|null
     */
    public static function current(mixed $ownerId): ?array
    {
        $id = filter_var($ownerId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return null;
        }

        $row = DB::table('subscription_cancellations')
            ->where('user_id', $id)
            ->whereNull('resumed_at')
            ->orderByDesc('id')
            ->first();

        return $row === null ? null : (array) $row;
    }

    public static function isCancelled(mixed $ownerId): bool
    {
        return self::current($ownerId) !== null;
    }

    /**
     * Record that this account will not renew.
     *
     * IDEMPOTENT: an account that already holds a live cancellation gets that one back, so a
     * double-submitted form writes one record rather than two decisions.
     *
     * @return array<string, mixed>|null  null only when there is no account to record it for
     */
    public static function cancel(?User $owner, ?User $actor = null, ?string $reason = null): ?array
    {
        if (! $owner instanceof User) {
            return null;
        }

        $ownerId = (int) $owner->getKey();

        $live = self::current($ownerId);

        if ($live !== null) {
            return $live;
        }

        $plan = Plan::find($owner->plan_id);
        $now = CarbonImmutable::now();

        DB::table('subscription_cancellations')->insert([
            'user_id' => $ownerId,
            'cancelled_by' => $actor instanceof User ? (int) $actor->getKey() : null,
            'plan_id' => $plan === null ? null : (int) $plan->id,
            'plan_name' => $plan === null ? null : mb_substr((string) $plan->name, 0, 191),
            'requested_at' => $now->format('Y-m-d H:i:s'),
            'effective_at' => self::effectiveAt($owner),
            'reason' => self::clipReason($reason),
            'resumed_at' => null,
            'resumed_by' => null,
            'created_at' => $now->format('Y-m-d H:i:s'),
            'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);

        return self::current($ownerId);
    }

    /**
     * Withdraw a cancellation: the merchant changed their mind.
     *
     * The row is UPDATED rather than deleted, which is the one write this class makes to an
     * existing row and is why `resumed_at` exists: a decision reversed is two facts, and deleting
     * the first would leave the account looking as though it had never been cancelled.
     *
     * Returns true when a live cancellation was withdrawn, false when there was none — so a caller
     * can tell "undone" from "there was nothing to undo", which are opposite facts behind the same
     * redirect.
     */
    public static function resume(?User $owner, ?User $actor = null): bool
    {
        if (! $owner instanceof User) {
            return false;
        }

        $live = self::current($owner->getKey());

        if ($live === null) {
            return false;
        }

        $now = CarbonImmutable::now();

        $updated = DB::table('subscription_cancellations')
            ->where('id', $live['id'])
            ->whereNull('resumed_at')
            ->update([
                'resumed_at' => $now->format('Y-m-d H:i:s'),
                'resumed_by' => $actor instanceof User ? (int) $actor->getKey() : null,
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ]);

        return $updated > 0;
    }

    /**
     * Every decision this account has taken, newest first — for the billing screen's history.
     *
     * @return list<array<string, mixed>>
     */
    public static function historyFor(mixed $ownerId, int $limit = 10): array
    {
        $id = filter_var($ownerId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return [];
        }

        return DB::table('subscription_cancellations')
            ->where('user_id', $id)
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();
    }

    /**
     * The day service ends for an account cancelling now: the last day it has paid for.
     *
     * NULL IS A FACT and not a missing value: an `Unlimited` plan writes no `plan_expire_date`
     * (`User::assignPlan()`'s third arm sets it to null), so there is no day on which anything
     * changes. Writing `now()` there would make the product claim an end date nobody agreed to.
     *
     * The date is read through `SubscriptionLifecycle::readableExpiryDate()` — the existing reader,
     * which is where this codebase's tolerance for the column's real shapes lives (an empty string,
     * a zero date, a value that is not a date). A second parser here would be a second answer.
     */
    public static function effectiveAt(?User $owner): ?string
    {
        if (! $owner instanceof User) {
            return null;
        }

        $expiry = SubscriptionLifecycle::readableExpiryDate($owner->plan_expire_date);

        return $expiry?->format('Y-m-d');
    }

    private static function clipReason(?string $reason): ?string
    {
        $value = trim((string) $reason);

        return $value === '' ? null : mb_substr($value, 0, 500);
    }
}
