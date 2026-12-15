#!/usr/bin/env python3
"""
MUTATION PROOF for the five findings the independent review of `GAP-962`'s lane F work raised.

The lane's own roster (`mutate-gap962-f2-affiliate-rate-guard.py`) proves the rate guard refuses.
It could not see any of these, because each is a defect in the FIX rather than in the product:

  `F-1`  the refusal was a `ValidationException`, which stops the write and tells the merchant
         NOTHING on this surface -- the layout renders two flash keys, both toasts, and an error
         bag reaches neither. Two mutations: back to `->validate()`, and the flash moved to a key
         the layout does not render. The second is the one that matters, because it is what a
         later "tidy-up" would do without knowing the layout only reads two keys.

  `F-3`  the `decimal(15,2)` bound was built with a float cast, which renders `10000000000000` --
         ONE CENT ABOVE the column. The existing 17-nines case is refused either way, so only the
         exact-boundary case can see it; the mutation puts the cast back.

  `F-4`  pass 2 applied in `TARGETS` order, so an interruption after the first untransacted
         `ALTER` left `percentage` decimal with `commission` still `int` -- the one half state that
         over-debits a referrer. Three mutations: the sort removed, and two comparators that are
         wrong in the two ways a comparator usually is (everything equal, and the two narrowing
         columns equal to each other).

  `F-6`  the narrowing was described by its RANGE only, while the rule also newly refuses a
         negative and a non-numeric value on a bilingual surface. The mutation removes the
         sentence from each docblock, because a claim nothing asserts is a claim that decays.

  `F-7`  `ProductAffiliateController::store()`, the only writer of the commission rule, asked for
         no permission at all. Five mutations, and three of them are aimed at ways the new guard
         could be wrong rather than absent: the limbs reversed (which locks the operator out
         instead of tightening anything), the scope widened to every route, and the registration
         moved after the rate guard so that an unauthorised principal is told which bound their
         value missed instead of being refused.

  Two more drive the RENDERED page, because `assertSee('999.99')` on a real merchant screen could
  in principle be satisfied by the chrome. If either guard stands down and those cases stay green,
  they were reading the layout rather than the refusal.

Run: `python3 tests/Support/bin/mutate-gap962-f-review-fixes.py` from the repository root, or
`--check` for the anchors and filters alone.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

RANGE_TEST = 'tests/Feature/Marketing/AffiliateRateRangeGuardTest.php'
SCHEMA_TEST = 'tests/Feature/Marketing/ReferralPrecisionSchemaGuardTest.php'
PERMISSION_TEST = 'tests/Feature/Marketing/AffiliateSettingsPermissionGuardTest.php'
RENDERED_TEST = 'tests/Feature/Marketing/AffiliateRefusalReachesTheMerchantTest.php'

RANGE_GUARD = 'app/Http/Middleware/AffiliateRateRangeGuard.php'
PERMISSION_GUARD = 'app/Http/Middleware/AffiliateSettingsPermissionGuard.php'
SCHEMA = 'app/Support/Referrals/ReferralPrecisionSchema.php'
MIGRATION = 'database/migrations/2026_12_04_000100_widen_referral_money_columns_to_decimal.php'
BOOTSTRAP = 'bootstrap/app.php'

MUTATIONS = [
    # ---- F-1 -----------------------------------------------------------------------------------
    Mutation(
        name='F-1 a. the refusal goes back to throwing a ValidationException nobody renders',
        path=RANGE_GUARD,
        old="""            $validator = Validator::make($request->all(), $rules, [], $names);

            if ($validator->fails()) {
                return redirect()->back()->with('error', $validator->errors()->first());
            }
""",
        new="""            Validator::make($request->all(), $rules, [], $names)->validate();
""",
        test_file=RANGE_TEST,
        filter='test_the_refusal_travels_by_the_only_channel_the_merchant_layout_renders',
    ),
    Mutation(
        name='F-1 b. the reason is flashed to a key the merchant layout does not render',
        path=RANGE_GUARD,
        old="return redirect()->back()->with('error', $validator->errors()->first());",
        new="return redirect()->back()->with('warning', $validator->errors()->first());",
        test_file=RANGE_TEST,
        filter='test_the_refusal_names_the_rate_field',
    ),
    # ---- F-3 -----------------------------------------------------------------------------------
    Mutation(
        name='F-3. the wide bound is cast from the float again, one cent above the column',
        path=RANGE_GUARD,
        old="return ReferralPrecisionSchema::limitLiteralFor($target['precision'], $target['scale']);",
        new="return (string) ReferralPrecisionSchema::limitFor($target['precision'], $target['scale']);",
        test_file=RANGE_TEST,
        filter='test_a_payout_minimum_one_cent_above_the_column_is_refused',
    ),
    # ---- F-4 -----------------------------------------------------------------------------------
    Mutation(
        name='F-4 a. pass 2 applies in TARGETS order again',
        path=MIGRATION,
        old='foreach (ReferralPrecisionSchema::applyOrder($present) as $target) {',
        new='foreach ($present as $target) {',
        test_file=SCHEMA_TEST,
        filter='test_the_migrations_second_pass_applies_in_that_order',
    ),
    Mutation(
        name='F-4 b. the comparator ranks everything equally, so the order is TARGETS order',
        path=SCHEMA,
        old="""        if (! self::narrows($target)) {
            return 0;
        }

        return $target['table'] === 'affiliate_settings' && $target['column'] === 'percentage' ? 2 : 1;""",
        new='        return 0;',
        test_file=SCHEMA_TEST,
        filter='test_no_prefix_of_the_apply_order_can_configure_a_rate_the_log_column_cannot_hold',
    ),
    Mutation(
        name='F-4 c. the two rate columns rank equally, so the configurable one can go first',
        path=SCHEMA,
        old="        return $target['table'] === 'affiliate_settings' && $target['column'] === 'percentage' ? 2 : 1;",
        new='        return 1;',
        test_file=SCHEMA_TEST,
        filter='test_no_prefix_of_the_apply_order_can_configure_a_rate_the_log_column_cannot_hold',
    ),
    # ---- F-6 -----------------------------------------------------------------------------------
    Mutation(
        name='F-6 a. the migration stops naming what else the rule refuses',
        path=MIGRATION,
        old=' * signed, so `-5` is storable today — and any **non-numeric** value, including the comma decimal\n',
        new='',
        test_file=RANGE_TEST,
        filter='test_the_rule_also_newly_refuses_a_negative_and_a_non_numeric_rate',
    ),
    Mutation(
        name='F-6 b. the rule stops refusing a negative rate',
        path=RANGE_GUARD,
        old="            $rules[$field] = 'numeric|min:0|max:' . $limit;",
        new="            $rules[$field] = 'numeric|max:' . $limit;",
        test_file=RANGE_TEST,
        filter='test_a_negative_rate_is_refused',
    ),
    # ---- F-7 -----------------------------------------------------------------------------------
    Mutation(
        name='F-7 a. the permission guard stands down and passes every request through',
        path=PERMISSION_GUARD,
        old="""        if (! $request->routeIs(self::GUARDED_ROUTES)) {
            return $next($request);
        }
""",
        new="""        return $next($request);
""",
        test_file=PERMISSION_TEST,
        filter='test_a_merchant_without_the_permission_cannot_write_the_commission_rate',
    ),
    Mutation(
        name='F-7 b. the limbs are reversed, which locks the platform operator out',
        path=PERMISSION_GUARD,
        old="""        if (UserPolicy::isOperator($user)) {
            return $next($request);
        }

        if (! $user->isAbleTo(self::PERMISSION)) {
            return $this->deny($request);
        }""",
        new="""        if (! $user->isAbleTo(self::PERMISSION)) {
            return $this->deny($request);
        }

        if (UserPolicy::isOperator($user)) {
            return $next($request);
        }""",
        test_file=PERMISSION_TEST,
        filter='test_the_platform_operator_is_admitted_without_holding_the_permission',
    ),
    Mutation(
        name='F-7 c. the scope widens to every route in the product',
        path=PERMISSION_GUARD,
        old='        if (! $request->routeIs(self::GUARDED_ROUTES)) {',
        new='        if (false) {',
        test_file=PERMISSION_TEST,
        filter='test_it_is_inert_on_every_other_route',
    ),
    Mutation(
        name='F-7 d. the registration is removed, so nothing runs the permission guard',
        path=BOOTSTRAP,
        old="        $middleware->appendToGroup('web', \\App\\Http\\Middleware\\AffiliateSettingsPermissionGuard::class);\n",
        new='',
        test_file=PERMISSION_TEST,
        filter='test_the_guard_is_appended_to_the_web_group_before_the_rate_guard',
    ),
    Mutation(
        name='F-7 e. the refusal stops naming the permission, so no assertion can identify it',
        path=PERMISSION_GUARD,
        old="        $message = __('Permission denied') . ' (' . self::PERMISSION . ')';",
        new="        $message = __('Permission denied');",
        test_file=PERMISSION_TEST,
        filter='test_a_merchant_without_the_permission_cannot_write_the_commission_rate',
    ),
    # ---- the rendered page, for both guards ------------------------------------------------------
    Mutation(
        name='rendered a. the rate guard stands down, so no toast reaches the merchant page',
        path=RANGE_GUARD,
        old="""        if (! $request->routeIs(self::GUARDED_ROUTES)) {
            return $next($request);
        }
""",
        new="""        return $next($request);
""",
        test_file=RENDERED_TEST,
        filter='test_an_out_of_range_rate_is_rendered_as_a_toast_on_the_page_the_merchant_returns_to',
    ),
    Mutation(
        name='rendered b. the permission guard stands down, so the dashboard carries no reason',
        path=PERMISSION_GUARD,
        old="""        if (! $request->routeIs(self::GUARDED_ROUTES)) {
            return $next($request);
        }
""",
        new="""        return $next($request);
""",
        test_file=RENDERED_TEST,
        filter='test_a_principal_without_the_permission_is_told_which_permission_refused_them',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
