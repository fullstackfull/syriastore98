<?php

/*
|--------------------------------------------------------------------------
| MKT-005 / MKT-006 — referrals. ONE KEY, AND IT IS THE OWNER'S TO ANSWER.
|--------------------------------------------------------------------------
|
| The owner's `J37`, 2026-12-02: "Complete the original approved referral and
| loyalty scope using the existing architecture. Recover approved reward rules
| first. DO NOT INVENT MONETARY REWARD POLICIES."
|
| THE REWARD RULE IS NOT HERE, AND THAT IS NOT AN OMISSION. It is the
| MERCHANT'S, in their own `affiliate_settings` row -- a percentage and a payout
| minimum they set, with `is_enable` defaulting to 0 so that a merchant who has
| not switched a referral programme on does not have one. A percentage in this
| file would be a platform-wide reward policy, which is exactly what `J37`
| forbids, and the recovered plan contains no percentage, threshold, tier or
| currency amount anywhere: `MKT-005` says only «نقاط ولاء وVIP وإحالات مع سجل
| حركات» and `MKT-006` only «عكس المكافآت عند الإلغاء والاسترداد».
|
| WHICH LEAVES EXACTLY ONE MONETARY QUESTION THE PLAN DOES NOT ANSWER.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | May a reversal drive a referrer's balance below zero?
    |--------------------------------------------------------------------------
    |
    | NULL — UNSET. The conservative reading is NO, and it is the owner question
    | `J310`.
    |
    | A referrer can request a payout, so by the time an order is cancelled or
    | refunded the commission may already have left. `MKT-006` says to reverse
    | rewards on cancellation and refund, and says nothing about the case where
    | there is nothing left to reverse. The two answers cost different things:
    |
    |   `true`  -- the balance goes negative. The product is then asserting a
    |              DEBT against a shopper, which is a claim on a person and not
    |              a bookkeeping entry.
    |   unset   -- the reversal clamps at zero. The platform or the merchant
    |              absorbs the difference, and the shortfall is RECORDED in
    |              `audit_logs` under `referral.commission.shortfall` rather
    |              than forgiven in silence.
    |
    | THE DEFAULT IS THE CLAMP because it is the one that asserts nothing
    | against a person, and the shortfall is written down so the decision can be
    | taken with a figure instead of a guess. Neither answer is invented here.
    |
    | A LITERAL CONFIGURATION READ rather than a constant, so an environment can
    | try the other behaviour in development without a code change. It is
    | compared with `=== true`, so no truthy string can switch it on by accident.
    */
    'allow_negative_balance' => env('REFERRALS_ALLOW_NEGATIVE_BALANCE'),

    /*
    |--------------------------------------------------------------------------
    | How many of one referred shopper's orders may a referral be paid for?
    |--------------------------------------------------------------------------
    |
    | NULL -- UNSET, AND UNSET MEANS ONE. The owner question `J380`.
    |
    | THE SECOND MONETARY QUESTION THE PLAN DOES NOT ANSWER, raised by an
    | independent review of `J37`'s build and called the largest money
    | consequence in it. The vendored writer paid ONCE per referred shopper;
    | `J37`'s build replaced that question with a per-ORDER one, and
    | `customers.used_affiliate_code` is permanent -- nothing in the application
    | ever clears it -- so the referrer became entitled to a percentage of
    | EVERY order that shopper ever places, without limit.
    |
    | That is not absurd: a lifetime revenue share is a real affiliate model,
    | and a merchant who wanted it would set a smaller percentage. The objection
    | is that NOBODY CHOSE IT, and the difference is not a percentage -- it is
    | unbounded versus a single payment. `J37` says "Do not invent monetary
    | reward policies", and the recovered plan contains no frequency, cap,
    | window or tier anywhere.
    |
    |   unset        -- once per referred shopper, per store. The frequency the
    |                   product has always had, so it invents nothing.
    |   an integer N -- the first N of that shopper's referred orders.
    |   PHP_INT_MAX  -- every order for ever, which is what shipped before the
    |                   review and is reachable here without a code change.
    |
    | THE DEFAULT IS THE NARROWER READING, and that is a choice rather than an
    | absence: paying too rarely can be corrected by a decision, while paying
    | too often is money already gone -- and `J310`, one key up, exists
    | precisely because the reversal often cannot retrieve it.
    |
    | A ZERO OR UNREADABLE VALUE IS READ AS ONE AND NOT AS ZERO. Zero would
    | write no log row and credit nothing, which looks to a referrer exactly
    | like the programme being broken; a value nobody can parse must not
    | silently switch a reward off. Parsed with `FILTER_VALIDATE_INT`, because
    | `is_numeric` accepts `'5.9'`.
    |
    | THE LOG IS UNAFFECTED. `MKT-005`'s «سجل حركات» still records one row per
    | rewarded order, and the reversal still recomputes its amount from that
    | row; only the PAYMENT frequency is bounded.
    |
    | Measurement, options, cost shapes and a recommendation:
    | `docs/development/phase-5/PHASE-05-J380-REFERRAL-REWARD-FREQUENCY.md`.
    */
    'rewarded_orders_per_referred_customer' => env('REFERRALS_REWARDED_ORDERS_PER_REFERRED_CUSTOMER'),

];
