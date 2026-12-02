<?php

namespace App\Support\Saas;

use App\Models\Plan;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * WHICH MOMENT A NEWLY GRANTED PLAN PERIOD IS MEASURED FROM — owner ruling `J28`, `GAP-1193`.
 * =================================================================================================
 *
 * **THE RULING, VERBATIM (2026-12-02).** *"The owner has already approved preserving unused paid
 * subscription time. Implement renewal against the valid existing paid expiry when it remains in
 * the future, rather than discarding the remaining entitlement. Preserve the approved financial
 * safeguards."*
 *
 * **WHAT SHIPPED BEFORE IT.** `User::assignPlan()` wrote `Carbon::now()->addMonths(1)` (or
 * `addYears(1)`) with no reference to the value already stored, so a merchant with 20 days left who
 * renewed early received one month from today and the 20 days went: they paid for two months and
 * got one month and ten days. Worse on a yearly plan, where five months could go at once.
 * `tests/Feature/Saas/SubscriptionRenewalTest` pinned that in three directions as a MEASUREMENT
 * rather than an endorsement, and those three pins are now revised with their old reasoning kept
 * verbatim beside the new expectation.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION TABLE, AND EVERY ROW OF IT IS DRIVEN
 * -------------------------------------------------------------------------------------------------
 *
 * | the assignment                                        | measured from              |
 * |-------------------------------------------------------|----------------------------|
 * | an explicit `CarbonInterface` anchor was passed       | that moment                |
 * | same plan, stored expiry readable and not yet passed  | that expiry (`J28`)        |
 * | same plan, stored expiry passed, unreadable or absent | `now()`                    |
 * | a DIFFERENT plan, whatever the stored expiry          | `now()` — see below        |
 * | no resolvable plan                                    | `now()`                    |
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A DIFFERENT PLAN DOES NOT ACCUMULATE, AND WHY THAT IS NOT THIS CLASS'S DECISION TO MAKE
 * -------------------------------------------------------------------------------------------------
 *
 * The ruling speaks of *renewal* and of *"the valid existing paid expiry"* — the expiry of the plan
 * being renewed. Carrying a remainder onto a DIFFERENT plan is a separate commercial question in
 * both directions: on an upgrade it hands the merchant a stretch of the dearer plan bought at the
 * cheaper plan's price, and on a downgrade a *floor* at the old expiry would stop an operator
 * shortening a subscription at all. CLAUDE.md §2 reserves "material changes to prices/payments/
 * stock/business rules" to the owner, so the conservative half ships — a different plan recomputes
 * from `now()`, byte-identical to the behaviour before `J28` — and the question is escalated.
 * `SubscriptionRenewalTest::test_a_change_to_a_different_plan_still_recomputes_from_today` is the
 * pin that will have to be revised if the answer is "carry it over".
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAME-PLAN TEST READS THE SUBJECT'S *PREVIOUS* `plan_id`, AND ONE CALLER USED TO DESTROY IT
 * -------------------------------------------------------------------------------------------------
 *
 * `User::assignPlan()` sets `$this->plan_id = $plan->id` at the top of its own body, so the held id
 * has to be captured BEFORE that line — which is why this class is handed `$heldPlanId` and
 * `$heldExpiry` as values instead of being given the `User` and reading them itself. A hidden
 * ordering requirement on a money path is the kind of trap this repository keeps recording.
 *
 * **AND THE VALUE CAN BE A LIE IF A CALLER WRITES IT FIRST.** Measured 2026-12-02 across `app/` and
 * `packages/`: of **99** `->assignPlan(` invocations with a variable receiver, exactly **ONE** wrote
 * the receiver's own `plan_id` beforehand — `PlanRequestController::acceptRequest()`, which did
 * `$user->plan_id = $plan_request->plan_id; $user->save();` three lines above the call. That made
 * the same-plan test TRUE for every accepted plan request, including a genuine plan CHANGE, so an
 * operator accepting a merchant's request to move from plan A to plan B would have handed them
 * A's remainder on top of B's period. The redundant write is gone — `assignPlan()` sets and saves
 * `plan_id` itself, so nothing else changed — and
 * `tests/Unit/Saas/RenewalAnchorPremiseTest::test_no_caller_writes_the_subjects_plan_id_before_assigning`
 * is the census that stops a new caller reintroducing it. The other 36 sites that look like this
 * under a naive grep write `$order->plan_id` or `$planorder->plan_id`: the **PlanOrder's** column,
 * not the subject's. A census keyed on `->plan_id\s*=` reports 37 where there is 1.
 *
 * -------------------------------------------------------------------------------------------------
 * THE EXPLICIT ANCHOR IS DELIBERATELY NOT A TYPED PARAMETER, AND THAT IS A SAFEGUARD
 * -------------------------------------------------------------------------------------------------
 *
 * `GAP-1193` asks for *"an optional anchor, so the ONE writer can be told which moment to measure
 * from"*: the replay guard repairs a stranded activation and must grant the period the payment
 * actually bought, without writing `users.plan_expire_date` itself (a second writer, which
 * `ReactivationFunnelTest::test_the_subscription_expiry_column_is_written_only_inside_assign_plan`
 * refuses by name under `SAAS-005`).
 *
 * **TWELVE LIVE CALL SITES ALREADY PASS A SECOND ARGUMENT TO `assignPlan()` AND PHP IGNORES IT.**
 * Measured: `BankTransferController` and `PlanRequestController` pass a plan `duration`;
 * `Mercado`, `Skrill`, `Paytm`, `Flutterwave`, `NMIPay`, `Easebuzz`, `Razorpay` and `Xendit` pass
 * `$request->payment_frequency`; `PaymentWall` passes `$request->paymentwall_payment_frequency`;
 * and `SSLCommerz` passes FOUR arguments. Nine of the twelve take the value straight off the HTTP
 * request. A user-defined PHP function accepts extra arguments silently, so all twelve have always
 * been no-ops — but a `?CarbonImmutable` in that slot would have fataled those paths, and an
 * untyped one that PARSED strings would have accepted `'2099-01-01'` from a query string and minted
 * entitlement from request bytes, which CLAUDE.md §1 names as a defect class of its own.
 *
 * So the anchor is honoured for a real `CarbonInterface` INSTANCE and for nothing else. HTTP input
 * is never an object, so the legacy slot cannot reach this. Every shape actually passed today, plus
 * the attacker-shaped date string, is driven by
 * `SubscriptionRenewalTest::test_a_legacy_positional_second_argument_cannot_become_the_anchor`.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *
 * It writes nothing and it reads no principal. It does not decide WHETHER a renewal is legitimate —
 * that is `GuardsPlanActivation::refusePlanActivationReplay()`, and the two answer different
 * questions: the guard decides whether a grant happens at all, this decides the moment an already
 * legitimate grant is measured from. A refused replay never reaches here.
 *
 * It also computes no expiry. The duration arithmetic stays in `User::assignPlan()`'s four arms,
 * with `App\Support\Saas\PaidPeriod::endsAt()` as the independent second copy that
 * `PaidPeriodAgreesWithAssignPlanTest` holds to the same answer. Moving the arithmetic here would
 * have collapsed those two expressions into one and made that agreement test tautological.
 *
 * -------------------------------------------------------------------------------------------------
 * AND IT REFUSES TO ACCUMULATE ONTO AN EXPIRY THE SAME REQUEST WROTE — the `J28` DOUBLE GRANT
 * -------------------------------------------------------------------------------------------------
 *
 * **THE RULING WAS BEING APPLIED TWICE, and the shape that did it had been harmless for years.**
 * Ten handlers called `assignPlan()` TWICE in one basic block, on the same subject and the same
 * plan, for ONE purchase: `assignPlan()`, then `PlanOrder::create(...)`, then `assignPlan()` again.
 * Before `J28` both calls wrote `now() + 1 period` and the second was a no-op. After it, the second
 * call finds a same-plan assignment whose expiry is in the future — the one the FIRST call just
 * wrote — and anchors on it. **A merchant completing a first, legitimate activation received two
 * periods**, with no attacker, no replay and no symptom but a generous date.
 *
 * The censuses that guard `J28` could not see it. The question asked was *"can a caller FORGE the
 * same-plan test?"* — `RenewalAnchorPremiseTest::test_no_caller_writes_the_subjects_plan_id_before_assigning`
 * looks for a `->plan_id =` write BEFORE the call. A second call needs no such write: the first
 * call does it, legitimately, as `assignPlan()`'s own first statement. Nobody asked *"does a caller
 * call twice?"*.
 *
 * So `$alreadyGrantedInThisScope` is honoured here, and `App\Support\Saas\GrantedPeriodLedger` is
 * where the answer comes from — a container-**scoped** object, never a `static` and never the cache,
 * for reasons that are a money decision in both directions and are set out in that class. The rule
 * is NARROW on purpose: the refusal fires only when the held expiry is **exactly a value this scope
 * wrote for this same (subject, plan) pair**. A renewal onto an expiry somebody else moved still
 * accumulates in full, because widening this into "never accumulate twice" would silently reverse
 * an owner ruling.
 *
 * **IT IS A VALUE, NOT A CONTAINER LOOKUP, and that is the same decision as `$heldPlanId`.** This
 * class reads no principal, resolves nothing and boots nothing; `RenewalAnchorPremiseTest` is a
 * plain `TestCase` with no application, and `Container::getInstance()` inside here would hand it
 * whichever app an earlier booted test left behind — a `static` that survives between tests,
 * arriving by the back door in the very guard built to avoid one.
 */
final class RenewalAnchor
{
    /**
     * The moment `User::assignPlan()` should measure the period it is about to grant from.
     *
     * @param  Plan|null  $plan        the plan being assigned
     * @param  mixed      $heldPlanId  the subject's `plan_id` BEFORE this assignment
     * @param  mixed      $heldExpiry  the subject's `plan_expire_date` BEFORE this assignment
     * @param  mixed      $measureFrom an explicit anchor; honoured only as a `CarbonInterface`
     * @param  CarbonImmutable  $now   passed in, never read from the clock — see `explicitAnchor()`
     * @param  bool  $alreadyGrantedInThisScope  did THIS request already write `$heldExpiry` for
     *                                           this subject and plan? From `GrantedPeriodLedger`
     */
    public static function forAssignment(
        ?Plan $plan,
        mixed $heldPlanId,
        mixed $heldExpiry,
        mixed $measureFrom,
        CarbonImmutable $now,
        bool $alreadyGrantedInThisScope = false
    ): CarbonImmutable {
        $explicit = self::explicitAnchor($measureFrom);

        if ($explicit !== null) {
            return $explicit;
        }

        return self::preservedPaidThrough($plan, $heldPlanId, $heldExpiry, $now, $alreadyGrantedInThisScope)
            ?? $now;
    }

    /**
     * The explicit anchor, or null when the second argument is anything else at all.
     *
     * `instanceof CarbonInterface` is the whole safeguard, and it is an enumerated SAFE SET rather
     * than a list of dangerous spellings — CLAUDE.md §3's rule. A string, an array, an integer
     * timestamp and null are all ignored BY DEFAULT, so the shape nobody thought of is ignored too.
     */
    public static function explicitAnchor(mixed $measureFrom): ?CarbonImmutable
    {
        return $measureFrom instanceof CarbonInterface
            ? CarbonImmutable::instance($measureFrom)
            : null;
    }

    /**
     * The paid-through instant `J28` preserves, or null when there is nothing to preserve.
     *
     * Public because it is the ruling's condition stated once: a reader asking "would this
     * assignment accumulate?" gets the answer from the same expression `forAssignment()` uses,
     * rather than from a second reading of it.
     *
     * THE BOUNDARY IS `SubscriptionLifecycle`'S, NOT A LOCAL COMPARISON. An expiry dated TODAY has
     * not passed — the expiry date is the last day of service — so it is preserved, and
     * `anchor->addMonths(1)` then equals what `now()->addMonths(1)` would have written. That makes
     * the boundary day a no-op rather than a cliff, which is the direction the project's own
     * five-way disagreement about this boundary cost a merchant a paid day at login.
     *
     * IT CAN NEVER RETURN A MOMENT BEFORE `$now`, which is the property that makes `J28` safe to
     * apply unconditionally on the same-plan path: a preserved expiry has not passed, so
     * `expiry + period >= now + period` and a renewal can only ever move the expiry outward.
     *
     * **"UNCONDITIONALLY" WAS TOO STRONG BY EXACTLY ONE CONDITION, and it cost a live money
     * regression.** That property is what makes a renewal safe; it says nothing about a SECOND
     * renewal of the same purchase, which moves the expiry outward twice. `$alreadyGrantedInThisScope`
     * is that one condition, and it is tested FIRST because the three tests below are all about the
     * state this assignment is replacing, while this one is about what this request has already
     * done. See the class docblock.
     */
    public static function preservedPaidThrough(
        ?Plan $plan,
        mixed $heldPlanId,
        mixed $heldExpiry,
        CarbonImmutable $now,
        bool $alreadyGrantedInThisScope = false
    ): ?CarbonImmutable {
        if ($alreadyGrantedInThisScope) {
            return null;
        }

        if (! $plan instanceof Plan) {
            return null;
        }

        /* A blank held id is not "plan 0": `users.plan_id` is nullable and `(int) null === 0`
           would compare equal to a plan whose id was 0. Asked explicitly so the cast below cannot
           invent a match. */
        if ($heldPlanId === null || $heldPlanId === '' || (int) $heldPlanId !== (int) $plan->id) {
            return null;
        }

        $held = SubscriptionLifecycle::readableExpiryDate($heldExpiry);

        if ($held === null) {
            return null;
        }

        return SubscriptionLifecycle::expiryDateHasPassed($held->format('Y-m-d'), $now)
            ? null
            : $held;
    }
}
