<?php

namespace App\Support\Saas;

use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\User;

/**
 * WHAT PERIOD DID THIS ACCOUNT'S OWN SETTLED PAYMENT BUY? — `SAAS-002` (c).
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFECT THIS EXISTS FOR, AND IT WAS A RECORDED OPEN CLAUSE RATHER THAN AN UNKNOWN.
 * -------------------------------------------------------------------------------------------------
 *
 * `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()` answered **true** for a recurring
 * plan whose `plan_expire_date` recorded nothing, because the expression it replaced — `new
 * \DateTime('')`, which is *now* — did. `SAAS-002`'s traceability row carried the consequence as an
 * open clause: *"one behaviour is deliberately preserved and unexamined ... repairing such a row is
 * a separate question"*.
 *
 * **LEAVING IT OPEN COST A PAYING MERCHANT THEIR WHOLE SUBSCRIPTION, AND THE DOWNGRADE IS NOT A
 * FLAG.** `assignPlan(1)` nulls the expiry, cuts `active_module` to plan 1's, and deactivates every
 * storefront and staff seat past plan 1's allowance. A merchant who had paid for a year lost all of
 * it at their next login because of a column — and afterwards the row no longer held the date that
 * would have explained it, so nothing on any screen could tell them why.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION, TAKEN UNDER THE PHASE 06 LANE'S DELEGATED AUTHORITY OVER SUBSCRIPTION BEHAVIOUR.
 * -------------------------------------------------------------------------------------------------
 *
 * **A blank expiry is not evidence that a period ended; the account's own settled `plan_orders` row
 * is evidence of which period it bought.** So the lifecycle predicate consults this class when the
 * column records nothing, and decides on the SAME boundary it already applied. A row with no such
 * evidence is still a downgrade, exactly as before.
 *
 * **WHY NOT A CONFIGURABLE POLICY.** Merchants do not legitimately differ about whether a blank
 * column should cost them their subscription, so a setting here would be a way of not deciding.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS CLASS WRITES NOTHING, AND THAT IS A DESIGN CONSTRAINT RATHER THAN A STYLE CHOICE.
 * -------------------------------------------------------------------------------------------------
 *
 * **THE FIRST VERSION OF THIS SLICE PERSISTED THE RECONSTRUCTED DATE INTO `users.plan_expire_date`,
 * AND A CENSUS REFUSED IT — CORRECTLY.**
 * `ReactivationFunnelTest::test_the_subscription_expiry_column_is_written_only_inside_assign_plan`
 * asserts that the four writers of that column are all inside `User::assignPlan()`, because
 * `SAAS-005` holds only while every path that can restore or extend a subscription goes through
 * that one method — a writer outside it is a restoration path nothing guards. A persisted date
 * derived from an old payment is exactly such a path.
 *
 * The answer was not to declare an exception. It was that **the persistence was never the point**:
 * what the merchant needed was not to be downgraded, and a pure derivation delivers that with no
 * new writer, no second restoration path, no log line and nothing to bound — it cannot drift,
 * cannot run twice to different effect, and the census stays as strong as it was. Writing it to
 * `assignPlan()` instead would have been worse than either: that method computes a FRESH period
 * from the renewal anchor, so it would have granted a new month rather than stated the one already
 * bought.
 *
 * **THE RESIDUAL, STATED RATHER THAN HIDDEN:** the column stays blank, so every other reader of it
 * — the revenue classifier, the merchant's billing screen, the admin app's plan screen — still sees
 * a row with no expiry and says so (`SubscriptionLifecycle::NO_EXPIRY` is the state for it). Only
 * the downgrade decision consults this evidence. Making those surfaces consult it too is a wider
 * change than this slice, and it is a DISPLAY question, not a money one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT MAKES IT SAFE: IT CANNOT CLAIM TIME NOBODY BOUGHT.
 * -------------------------------------------------------------------------------------------------
 *
 * Four bounds, each of which refuses rather than guesses:
 *
 *   1. **Merchants only, and only a column that records NOTHING.** A stored value that is
 *      unreadable rather than absent is a different fact — `'1999-99-99'` is something somebody
 *      wrote, and `SubscriptionLifecycle::EXPIRY_UNREADABLE` exists to say so.
 *   2. **Only a `PaidPeriod::DATED` plan.** `OPEN_ENDED` (`Unlimited`) and `UNDETERMINED` (a
 *      `duration` none of the three `assignPlan()` recognises — `'Monthly'` is a real value in this
 *      schema) yield no date, so this class answers null. That is also why this slice stays outside
 *      `GAP-1193`'s territory, which is about a repair that re-grants an `UNDETERMINED` plan's
 *      modules once per login for ever.
 *   3. **Only a SETTLED payment for THIS plan, by THIS account.** `SubscriptionInvoices::isSettled()`
 *      is the single authority on which of this application's `payment_status` spellings mean paid,
 *      and `PaidPeriod::anchorFrom()` answers null rather than `now()` for a row whose `created_at`
 *      is absent, zero-dated or not a date — because falling back to now would silently treat an
 *      imported row as bought this instant, which GRANTS a period.
 *   4. **The answer may be in the PAST, and it is still the answer.** The caller then downgrades —
 *      on the evidence, as a genuine lapse rather than as a blank row. A class that answered only
 *      dates favouring the merchant would be choosing an outcome rather than stating a fact.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND THE PRINCIPAL.
 * -------------------------------------------------------------------------------------------------
 *
 * The predicate is `plan_orders.user_id = $user->getKey()` — the ACCOUNT, taken from the `User`
 * object the caller already holds, never from request input, and never from `plan_orders.store_id`,
 * which is a nullable column the WorkDo plan checkout does not always write. A subscription is
 * bought by an account; `App\Support\Saas\QuotaScope` records the same distinction on the quota
 * side, and `tests/Feature/Tenancy/RawQueryTenancyInventoryTest`'s `plan_orders` row carries the
 * argument.
 */
final class PaidThroughEvidence
{
    /**
     * How many of the account's most recent purchases of this plan are examined for a settled one.
     *
     * A BOUND RATHER THAN A FILTER, because the authority on "settled" is a PHP method over several
     * spellings (`SubscriptionInvoices::isSettled()`), and re-expressing it as a `whereIn` here
     * would be a second copy of a rule that is allowed to change. Fifty is far past any real
     * account's purchase history for one plan and keeps the read bounded on a login path.
     */
    private const EVIDENCE_ROWS = 50;

    /**
     * The date through which this account's own settled payment for its CURRENT plan paid — or null
     * when this row is none of this class's business. Pure: it reads, and it writes nothing.
     *
     * Returns the `Y-m-d` text `users.plan_expire_date` holds, so a caller can compare it
     * lexicographically exactly as it compares the stored column.
     */
    public static function forAccount(?User $user): ?string
    {
        if (! $user instanceof User) {
            return null;
        }

        /*
         * BOUND 0, AND IT IS WHAT KEEPS THE DECIDER USABLE WITHOUT A DATABASE. An account with no
         * persisted row has no purchase history, so there is nothing to read -- and reading anyway
         * would make `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()` require a
         * database, which it never has. `tests/Unit/Saas/SubscriptionLifecycleTest` drives that
         * predicate over in-memory `User` objects with no connection at all, and found this:
         * the first version of this class threw `no such table: plans` there. The Unit suite
         * catching it is the whole argument for this bound existing as a bound rather than as a
         * `try`/`catch`, which would have swallowed a real database failure as "no evidence".
         */
        if (! $user->exists) {
            return null;
        }

        /* Bound 1: merchants only, and only a column that records NOTHING. */
        if (strtolower(trim((string) $user->type)) !== 'admin') {
            return null;
        }

        if (! self::recordsNothing($user->plan_expire_date)) {
            return null;
        }

        /* Bound 2: only a plan that grants a dated period at all. */
        $plan = Plan::find($user->plan_id);

        if (PaidPeriod::kindOf($plan) !== PaidPeriod::DATED) {
            return null;
        }

        /* Bound 3: only a settled payment for THIS plan, by THIS account. */
        $anchor = PaidPeriod::anchorFrom(self::settledPurchaseRecordedAt($user, $plan));

        if ($anchor === null) {
            return null;
        }

        return PaidPeriod::endsAt($plan, $anchor);
    }

    /**
     * When the account last paid for this plan, as the raw stored value — `PaidPeriod::anchorFrom()`
     * is what decides whether it is usable, so nothing is parsed here.
     *
     * NEWEST FIRST AND BY `id`, not by `created_at`: `created_at` is the column that may be absent
     * or zero-dated on an imported row, so ordering by it would put the unusable rows wherever the
     * database happens to sort nulls. The newest settled purchase is the one that bought the
     * current period.
     */
    private static function settledPurchaseRecordedAt(User $user, Plan $plan): mixed
    {
        $purchases = PlanOrder::query()
            ->where('user_id', '=', $user->getKey())
            ->where('plan_id', '=', $plan->id)
            ->orderByDesc('id')
            ->limit(self::EVIDENCE_ROWS)
            ->get();

        foreach ($purchases as $purchase) {
            if (SubscriptionInvoices::isSettled($purchase->payment_status)) {
                return $purchase->created_at;
            }
        }

        return null;
    }

    /**
     * True when the stored expiry records nothing at all.
     *
     * THE SAME READING `SubscriptionLifecycle::normalise()` APPLIES, deliberately — null, the empty
     * string and whitespace are the absence this class answers for. Anything else, readable or not,
     * is a value somebody wrote and is left to speak for itself.
     */
    private static function recordsNothing(mixed $value): bool
    {
        if ($value instanceof \DateTimeInterface) {
            return false;
        }

        if (! is_scalar($value)) {
            return $value === null;
        }

        return trim((string) $value) === '';
    }
}
