<?php

namespace App\Support\Saas;

use App\Models\Plan;
use Carbon\CarbonImmutable;

/**
 * THE PERIOD A PLAN'S PRICE BUYS, MEASURED FROM THE MOMENT IT WAS BOUGHT — `GAP-1180`.
 * =================================================================================================
 *
 * **THE DEFECT THIS EXISTS FOR.** `GuardsPlanActivation::refusePlanActivationReplay()`'s
 * same-plan/same-buyer arm re-runs `User::assignPlan()` to repair an activation that never landed,
 * and it decided "never landed" from `users.plan_id` alone. That cannot tell *the entitlement never
 * landed* from *it landed and has since expired*: a lapsed merchant is downgraded to the free plan
 * on their next login (`AuthenticatedSessionController::store()` →
 * `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade()` → `assignPlan(1)`), so `plan_id`
 * stops matching and the arm re-ran. `assignPlan()` recomputes `plan_expire_date` from
 * `Carbon::now()`, so **one Tap/Cashfree/Mollie/Paytm charge id re-presented once a month kept a
 * paid plan alive indefinitely** — entitlement moving with no money, no second `plan_orders` row,
 * no outbound call and no intent write, so nothing already in place could see it. Measured on three
 * rails: `plan_expire_date` NULL → a date one month after the replay.
 *
 * **THE DISCRIMINATOR IS THE RECORDED ORDER'S OWN TIMESTAMP, and that is not an invented
 * tolerance.** `plan_orders.created_at` is when the platform recorded the payment, so the period
 * that payment bought runs from there. Once it has ended there is nothing left to repair and a
 * grant would be a free renewal; while it is still running, a repair may legitimately be needed and
 * must not reach past the period that was paid for. Both halves are one question — *what did this
 * payment buy, and from when* — which is what this class answers. No window, no epsilon, no
 * per-currency table.
 *
 * **IT IS A SECOND COPY OF `assignPlan()`'s DATE RULE, AND THAT IS THE RISK.** This codebase's own
 * record is that a duplicated figure is safe only when something checks it
 * (eleven stale docblocks carrying one model-caching count, and the per-phase requirement figures
 * that drifted by 22). So the duplication is asserted rather than trusted:
 * `tests/Unit/Saas/PaidPeriodAgreesWithAssignPlanTest` drives `User::assignPlan()` itself over every
 * duration shape and requires the column it writes to equal what `endsAt()` computes from the same
 * anchor. If `assignPlan()`'s arithmetic is ever changed, that test fails and says so, rather than
 * this class quietly disagreeing on a money path.
 *
 * **`J28` HAS NOW LANDED AND THE AGREEMENT TEST STAYED GREEN, WHICH IS THE OUTCOME THIS PARAGRAPH
 * WAS WRITTEN FOR** (owner ruling, 2026-12-02). The ruling changed *which moment* `assignPlan()`
 * measures from — a same-plan renewal now runs from the merchant's own unexpired expiry — and
 * changed the ARITHMETIC not at all: the four duration arms are untouched and still read
 * `addMonths(1)`, `addYears(1)` and `addDays(trial_days)` off whatever anchor they are given. That
 * is why the agreement holds, and it is why the arms were deliberately NOT moved into this class or
 * into `RenewalAnchor`: collapsing the two expressions into one would make the agreement test
 * tautological and this whole paragraph worthless.
 *
 * **AND `assignPlan()` DID TAKE AN ANCHOR AFTER ALL.** This paragraph used to argue against it —
 * *"it is called from more than twenty gateway returns ... giving it a new parameter is a change to
 * every one of those paths for the benefit of one guard"* — and the objection turned out to be
 * answerable rather than decisive: the anchor is OPTIONAL, so not one of the 99 existing call sites
 * changed, and `GAP-1193`'s residual (a replay repair measured from the replay instead of from the
 * purchase) could not be closed any other way without a second writer of
 * `users.plan_expire_date`, which `SAAS-005` forbids. The agreement test is still the cheaper way
 * to hold two expressions to one answer; it was never an alternative to the parameter.
 *
 * **ONE THING THE OBJECTION WAS RIGHT ABOUT, AND IT NEARLY BIT.** Twelve of those call sites
 * already pass a second argument that PHP silently ignores — nine of them straight off the HTTP
 * request — so the anchor is honoured only as a `Carbon\CarbonInterface` instance. See
 * `App\Support\Saas\RenewalAnchor`.
 *
 * **WHAT THIS CLASS DOES NOT DO.** It writes nothing, it reads no principal, and it answers nothing
 * about whether a renewal *should* accumulate — that is `J28`, a billing rule, now ruled on and
 * implemented in `App\Support\Saas\RenewalAnchor`, with
 * `tests/Feature/Saas/SubscriptionRenewalTest` carrying the revised pins and the verbatim reasoning
 * of the three it replaced.
 */
final class PaidPeriod
{
    /** The plan's duration yields a dated expiry, so `endsAt()` answers one. */
    public const DATED = 'dated';

    /** An `Unlimited` plan that is not a free trial: `assignPlan()` writes a NULL expiry. */
    public const OPEN_ENDED = 'open_ended';

    /**
     * The stored duration is none of the three `assignPlan()` recognises, so it leaves
     * `plan_expire_date` AS IT STANDS and no period can be derived.
     *
     * A REAL SHAPE, NOT A DEFENSIVE BRANCH. `plans.duration` is a nullable free-text `string`
     * column with no validation, the shared test fixture writes `'Monthly'`, and
     * `tests/Feature/Saas/LegacyPlanDurationLosesTheEntitlementTest` exists because such a row
     * loses the entitlement outright. A caller must treat this as "no judgement available" rather
     * than as "the period has ended" — answering the latter would refuse a repair that
     * `assignPlan()` would have granted nothing for anyway.
     */
    public const UNDETERMINED = 'undetermined';

    /**
     * Which of the three a plan is, by the same tests `User::assignPlan()` applies and in the same
     * order — including its loose `$plan->price == 0` and its `!empty($plan->trial_days)`, because
     * `plans.price` is a `string` column and `'0' == 0` is what that method actually evaluates.
     */
    public static function kindOf(?Plan $plan): string
    {
        if (! $plan instanceof Plan) {
            return self::UNDETERMINED;
        }

        $duration = (string) ($plan->duration ?? '');

        if ($duration === 'Month' || $duration === 'Year') {
            return self::DATED;
        }

        if ($duration === 'Unlimited') {
            return (isset($plan->trial_days) && ! empty($plan->trial_days) && $plan->price == 0)
                ? self::DATED
                : self::OPEN_ENDED;
        }

        return self::UNDETERMINED;
    }

    /**
     * The expiry this plan grants from `$anchor`, as the `Y-m-d` text the column holds — or null
     * when the plan grants no dated period (`OPEN_ENDED`) or its duration is unrecognised
     * (`UNDETERMINED`). Those two are distinguished by `kindOf()`, not by this return.
     *
     * THE FORMAT IS THE COLUMN'S, not a convenience. `users.plan_expire_date` is
     * `$table->string('plan_expire_date')->nullable()` and `assignPlan()` writes
     * `isoFormat('YYYY-MM-DD')`, so returning the same text lets a caller compare lexicographically
     * — which `SubscriptionLifecycle` documents as correct on MySQL, on SQLite and in PHP, and
     * which cannot throw on a malformed stored value.
     */
    public static function endsAt(?Plan $plan, CarbonImmutable $anchor): ?string
    {
        if (self::kindOf($plan) !== self::DATED) {
            return null;
        }

        $duration = (string) ($plan->duration ?? '');

        if ($duration === 'Month') {
            return $anchor->addMonths(1)->isoFormat('YYYY-MM-DD');
        }

        if ($duration === 'Year') {
            return $anchor->addYears(1)->isoFormat('YYYY-MM-DD');
        }

        /* `Unlimited` + trial days + free, which `kindOf()` has already established. */
        return $anchor->addDays((int) $plan->trial_days)->isoFormat('YYYY-MM-DD');
    }

    /**
     * The anchor to measure a recorded purchase from: the moment the platform wrote the row.
     *
     * A ROW WITH NO USABLE TIMESTAMP ANSWERS NULL RATHER THAN `now()`. `created_at` is nullable in
     * this schema and an imported or hand-inserted row may carry nothing, `'0000-00-00 00:00:00'`
     * (MySQL's zero-date sentinel, which `CarbonImmutable::parse()` turns into a date in 2 BC) or
     * text that is not a date at all. Falling back to `now()` would silently treat such a row as
     * *bought this instant*, which is the direction that grants a period; null lets the caller say
     * "no judgement available" instead. The year test is the one `SubscriptionLifecycle::startOfDay()`
     * already uses, for the same reason.
     *
     * @param  mixed  $recordedAt
     */
    public static function anchorFrom($recordedAt): ?CarbonImmutable
    {
        if ($recordedAt === null || $recordedAt === '') {
            return null;
        }

        try {
            $parsed = CarbonImmutable::parse($recordedAt);
        } catch (\Throwable) {
            return null;
        }

        return $parsed->year > 0 ? $parsed : null;
    }
}
