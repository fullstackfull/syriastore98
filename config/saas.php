<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Grace period after a subscription expires — SAAS-002, SAAS-004
    |--------------------------------------------------------------------------
    |
    | AN OWNER DECISION, AND IT HAS BEEN TAKEN: **14 DAYS** (2026-11-30, `J27`/`SAAS-004`).
    |
    | `SAAS-002` lists "فترات السماح" (grace periods) among the approved subscription decisions and
    | `SAAS-004` makes the restriction of new selling conditional on one: "تقييد البيع الجديد بعد
    | انتهاء فترة السماح" — restrict new selling AFTER the grace period. **Neither text states a
    | length**, which is why this was escalated rather than chosen here.
    |
    | THE MEASUREMENT THAT MADE IT A QUESTION RATHER THAN A GUESS, kept because it is the reason the
    | owner was asked and would be the reason to ask again. Searched as an IDENTIFIER
    | (`grace_period`, `grace_days`, `graceDays`, `gracePeriod`) across `app/`, `database/`,
    | `routes/`, `resources/`, `config/` and `packages/workdo/`: ONE hit, and it is
    | `config/jwt.php`'s unrelated `blacklist_grace_period`. So there was NO existing value in this
    | codebase to infer from. The bare word `grace` is the WRONG search and an earlier draft's
    | "zero times" was false — the vendored WorkDo demo data contains people called Grace.
    |
    | WHAT 14 DOES, stated as the consequence the owner accepted: on the 14th day after
    | `plan_expire_date` a lapsed merchant is still selling; **on the 15th their storefront stops
    | accepting new orders** at the SIX doors `LapsedSubscriptionSellingGuard` is wired to. **THIS
    | SAID THREE UNTIL 2026-12-04**, and the three it did not count were selling on day 15 while the
    | three it did count refused: `POST {storeSlug?}/whatsapp` and `/telegram` (the checkout payment
    | list's relay options, both reaching `PaymentController::whatsapp()`) and
    | `POST api/{slug}/order-save`. They were found by inverting
    | `LapsedSubscriptionSellingGuardTest` from a list of three route URIs onto a census of every
    | method in `app/` that creates an `App\Models\Order`, which is the only instrument that could
    | have seen them.
    | Existing orders, fulfilment, refunds and the merchant panel are untouched, and the ~20 gateway
    | callback controllers are deliberately NOT gated — each continues a checkout that already
    | passed the door, and refusing there would reject a sale after the shopper's money had moved.
    |
    | THIS IS A DEFAULT, NOT A LITERAL, so a deployment may still override it through
    | `SAAS_GRACE_PERIOD_DAYS` without a code change. The safety property is unchanged and still
    | matters more than the figure: anything that is not a whole number of days >= 0 is treated as
    | **unset** rather than as zero, so a typo in an environment file cannot start stopping sales.
    | `App\Support\Saas\SubscriptionLifecycle::graceDays()` is where that is enforced, and
    | `SubscriptionLifecycleTest` drives every unreadable shape.
    |
    | The figure is pinned by
    | `SubscriptionLifecycleTest::test_the_shipped_configuration_names_the_owner_decided_grace_period`
    | and the day boundary either side of it by
    | `::test_the_shipped_grace_period_sells_on_its_last_day_and_not_the_day_after` — which drives
    | the SHIPPED value with no override, because every other grace case in that class sets the
    | config first and is therefore silent about what actually ships.
    |
    */

    'grace_period_days' => env('SAAS_GRACE_PERIOD_DAYS', 14),

];
