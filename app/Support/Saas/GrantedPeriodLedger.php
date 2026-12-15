<?php

namespace App\Support\Saas;

/**
 * WHICH PLAN PERIODS THIS REQUEST HAS ALREADY GRANTED — the single-point defence against a DOUBLE
 * APPLICATION of owner ruling `J28`.
 * =================================================================================================
 *
 * **WHAT WENT WRONG, AND IT NEEDED NO ATTACKER.** `J28` made `User::assignPlan()` measure a
 * SAME-PLAN renewal from the expiry already stored when that expiry is still in the future, so a
 * merchant's unused paid days survive an early renewal. That is owner-approved and correct. But ten
 * handlers called `assignPlan()` **twice in one basic block, on the same subject and the same plan,
 * for one purchase** — `assignPlan()`, then `PlanOrder::create(...)`, then `assignPlan()` again.
 * Before `J28` both calls wrote `now() + 1 period`, so the second was a harmless no-op and the
 * shape was invisible. After it, the second call finds a same-plan assignment whose expiry is in
 * the future — the one the first call just wrote — and anchors on it. One legitimate activation
 * granted two periods.
 *
 * The ten call sites are repaired by deletion, which is the smallest correct change. **This class
 * is the other half**: it protects the sites that were fixed, any site the census missed, and the
 * next person to write two calls — who would otherwise re-open a money defect with no symptom but
 * a generous date on an operator screen.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE RULE IS DELIBERATELY NARROW: *THE EXPIRY THIS SCOPE ITSELF WROTE*
 * -------------------------------------------------------------------------------------------------
 *
 * Not "one grant per subject per scope", and the difference is a money decision in the OTHER
 * direction. This records the `(subject, plan) => expiry` that each grant actually stored, and
 * `RenewalAnchor::preservedPaidThrough()` refuses to preserve a held expiry only when it is
 * **exactly a value this scope wrote for that same pair**. So:
 *
 *   - two calls for one purchase: the second reads back precisely what the first wrote, the guard
 *     fires, and the anchor falls back to `now()` — the pre-`J28` answer for that one call, which
 *     grants nothing extra;
 *   - a renewal onto an expiry somebody ELSE moved (the operator by hand, another process, a
 *     repair): no ledger entry matches, so `J28` applies in full and the unused days are preserved.
 *     `OnePurchaseGrantsOnePeriodTest::test_a_grant_onto_an_expiry_this_scope_did_not_write_still_accumulates`
 *     is the pin that stops this widening into "never accumulate twice", which would silently
 *     reverse an owner ruling.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY IT IS A CONTAINER-SCOPED OBJECT AND NOT A `static`, AND NOT THE CACHE
 * -------------------------------------------------------------------------------------------------
 *
 * A `static` array would survive **between** the boundaries that matter: between Octane requests,
 * between queued jobs, and between TESTS in one PHPUnit process. CLAUDE.md records three measured
 * false readings from exactly that shape under `CACHE_STORE=array`. The consequence here is not a
 * flaky test, it is the same money defect inverted: a worker that granted a merchant's renewal in
 * job 1 would refuse their genuine renewal in job 9,000, and the merchant would lose the days
 * `J28` exists to preserve.
 *
 * The cache is wrong for that reason and one more — it is shared across processes, so one
 * merchant's purchase would constrain another request's.
 *
 * `AppServiceProvider` binds this with `$this->app->scoped()`, which is forgotten by:
 *
 *   - `Illuminate\Queue\QueueServiceProvider`'s `resetScope` callback (`forgetScopedInstances()`)
 *     between queued jobs;
 *   - Laravel Octane between requests and tasks;
 *   - every test, each of which builds a fresh application.
 *
 * Under ordinary PHP-FPM the container is per-request anyway, so there is nothing to forget.
 *
 * **AND A CONSOLE RUN IS THE ONE PLACE WITH NO BOUNDARY, WHICH IS WHY THE RECONCILER WAS CHECKED.**
 * `php artisan` holds one container for the whole command, so a command granting the same
 * `(subject, plan)` twice would see the guard fire on the second. The only unattended `assignPlan()`
 * caller is `Services\Payments\Reconciliation\PlanPurchaseSettlement::settle()`, which makes ONE
 * call per settlement — and its own `entitlementHasMovedOn()` already REFUSES a second settlement
 * for the same purchaser in the same run (`newerOrder`: the first settlement's own
 * `plan_orders` row is newer than the second intent and carries a different `order_id`, which that
 * method's docblock lists verbatim as *"two captured intents of one purchaser both settled"*). So
 * the case the console's missing boundary would expose is already closed one layer up, and this
 * guard cannot under-grant there.
 *
 * `GuardsPlanActivation`'s replay repair passes an explicit `CarbonInterface` anchor, and
 * `RenewalAnchor::forAssignment()` returns an explicit anchor before consulting the preserved
 * expiry at all, so that path never reaches this guard either. It is still RECORDED, because the
 * expiry it writes must not become the anchor of a later call in the same scope.
 */
final class GrantedPeriodLedger
{
    /**
     * `subject|plan` => every `plan_expire_date` value this scope has written for that pair.
     *
     * A LIST RATHER THAN THE LATEST VALUE. Three calls in one scope would otherwise let the second
     * call's write displace the first's, and a fourth reading back the first would accumulate. The
     * set is bounded by the number of grants in one request, which is one.
     *
     * @var array<string, array<string, true>>
     */
    private array $granted = [];

    /** Record that this scope wrote `$expiry` as `$subjectKey`'s expiry for plan `$planId`. */
    public function record(mixed $subjectKey, mixed $planId, mixed $expiry): void
    {
        $this->granted[self::pair($subjectKey, $planId)][self::expiry($expiry)] = true;
    }

    /** Did this scope write exactly `$expiry` for this `(subject, plan)` pair? */
    public function wroteExpiry(mixed $subjectKey, mixed $planId, mixed $expiry): bool
    {
        return isset($this->granted[self::pair($subjectKey, $planId)][self::expiry($expiry)]);
    }

    /**
     * How many `(subject, plan)` pairs this scope has granted to — for a premise assertion, so a
     * test can tell "the guard did not fire" from "nothing was ever recorded".
     */
    public function pairsGranted(): int
    {
        return count($this->granted);
    }

    /**
     * THE PAIR KEY, CAST TO STRINGS ON PURPOSE. `users.plan_id` is read back from the database as a
     * string at some sites and held as an int at others, and `plans.id` likewise, so `7` and `'7'`
     * must key the same entry or the guard silently misses. A null or absent id keys a distinct
     * bucket rather than colliding with plan 0 — the same hazard `RenewalAnchor` guards against
     * when it refuses to read a blank held id as "plan 0".
     */
    private static function pair(mixed $subjectKey, mixed $planId): string
    {
        return self::scalar($subjectKey) . '|' . self::scalar($planId);
    }

    /**
     * THE EXPIRY KEY IS THE RAW STORED VALUE, NOT A PARSED DATE, and that is the point: the guard
     * asks whether the bytes now in the column are the bytes this scope put there. Parsing would
     * make `'2026-12-16'` and `'2026-12-16 00:00:00'` the same key, which is a looser claim than
     * "this scope wrote this". A null expiry (an `Unlimited` plan) keys its own bucket and is
     * harmless: `RenewalAnchor` never preserves an unreadable expiry anyway.
     */
    private static function expiry(mixed $expiry): string
    {
        return $expiry === null ? "\0null" : self::scalar($expiry);
    }

    private static function scalar(mixed $value): string
    {
        if ($value === null) {
            return "\0null";
        }

        return is_scalar($value) ? (string) $value : "\0" . gettype($value);
    }
}
