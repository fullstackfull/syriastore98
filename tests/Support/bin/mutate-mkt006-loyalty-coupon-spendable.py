#!/usr/bin/env python3
r"""
`MKT-006` — MUTATIONS FOR "THE REDEEMED POINTS ARE ACTUALLY SPENDABLE".

`mutate-mkt005-loyalty-programme.py` guards the AUTHORITY -- the earn rate, the reversal clamp, the
redemption's transaction. Every one of its assertions stops at the `coupons` row, because that is
where the service's responsibility stops.

THIS ROSTER GUARDS THE SIX COLUMNS THAT DECIDE WHETHER THE ROW IS MONEY. A `coupons` row the
storefront refuses is a shopper's points destroyed, and it looks perfect in every test that reads the
table: the service wrote exactly what it meant to write. So each mutation here changes one column of
the redemption's coupon to a value a careful engineer might plausibly choose, and the question is
whether `tests/Feature/Marketing/LoyaltyCouponIsSpendableTest` -- which drives the real
`POST {slug}/applycoupon` path -- notices.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

SVC = 'app/Support/Loyalty/LoyaltyProgramme.php'
SPEND = 'tests/Feature/Marketing/LoyaltyCouponIsSpendableTest.php'

MUTATIONS = [
    Mutation(
        name="1. the coupon type is a spelling the checkout's arithmetic does not branch on",
        path=SVC,
        old="                    'coupon_type' => 'flat',",
        new="                    'coupon_type' => 'fixed',",
        test_file=SPEND,
        filter='test_a_redeemed_code_applies_and_takes_off_exactly_what_the_points_were_worth',
    ),
    Mutation(
        name='2. the coupon is written inactive, so the lookup cannot find it at all',
        path=SVC,
        old="                    'status' => 1,\n                    'store_id' => $this->storeId,",
        new="                    'status' => 0,\n                    'store_id' => $this->storeId,",
        test_file=SPEND,
        filter='test_the_issued_row_is_shaped_the_way_the_checkout_requires',
    ),
    Mutation(
        name='3. a zero maximum spend is written, which owner ruling J181 refuses on every basket',
        path=SVC,
        old="                    'coupon_limit' => 1,\n                    'coupon_limit_user' => 1,",
        new="                    'maximum_spend' => 0,\n                    'coupon_limit' => 1,\n                    'coupon_limit_user' => 1,",
        test_file=SPEND,
        filter='test_the_issued_row_is_shaped_the_way_the_checkout_requires',
    ),
    Mutation(
        name="4. the share rule is not written, so the coupon may be the whole basket",
        path=SVC,
        old="                    'minimum_spend' => (int) ceil(($value * 100) / max(1, $this->maxOrderSharePercent)),",
        new="                    'minimum_spend' => null,",
        test_file=SPEND,
        filter='test_the_maximum_share_rule_is_enforced_by_the_checkout_and_not_merely_recorded',
    ),
    Mutation(
        name='5. the share bound is rounded DOWN, so the configured share can be exceeded',
        path=SVC,
        old="(int) ceil(($value * 100) / max(1, $this->maxOrderSharePercent))",
        new="(int) floor(($value * 100) / max(1, $this->maxOrderSharePercent))",
        test_file=SPEND,
        # The two bracketing cases cannot see this -- 20.00 at 10% and at 20% both divide evenly --
        # which is why `test_the_structural_minimum_is_rounded_up_on_a_share_that_does_not_divide_evenly`
        # exists and is the filter here.
        filter='test_the_structural_minimum_is_rounded_up_on_a_share_that_does_not_divide_evenly',
    ),
    Mutation(
        name="6. the discount is the POINTS rather than what they are worth",
        path=SVC,
        old="                    'discount_amount' => $value,",
        new="                    'discount_amount' => $points,",
        test_file=SPEND,
        filter='test_a_redeemed_code_applies_and_takes_off_exactly_what_the_points_were_worth',
    ),
    Mutation(
        name="7. the coupon is not bound to the store that issued it",
        path=SVC,
        old="                    'status' => 1,\n                    'store_id' => $this->storeId,\n                ]);",
        new="                    'status' => 1,\n                ]);",
        test_file=SPEND,
        filter='test_a_loyalty_code_from_one_store_is_not_spendable_in_another',
    ),
    Mutation(
        name="8. the merchant's coupon life is ignored and the coupon never expires",
        path=SVC,
        old="                    'coupon_expiry_date' => Carbon::now()->addDays($this->couponDays)->toDateString(),",
        new="                    'coupon_expiry_date' => Carbon::now()->addYears(10)->toDateString(),",
        test_file=SPEND,
        filter='test_a_loyalty_coupon_that_has_run_out_of_time_is_refused',
    ),
    Mutation(
        name='9. the coupon is reusable by the same shopper',
        path=SVC,
        old="                    'coupon_limit_user' => 1,",
        new="                    'coupon_limit_user' => 0,",
        test_file=SPEND,
        filter='test_the_issued_row_is_shaped_the_way_the_checkout_requires',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
