#!/usr/bin/env python3
"""
R08 -- a merchant or a shopper presses twice: does a test notice when the second look at the row is taken away?

Every door below decides again on what is stored once it is this request's turn. Each arm removes one of those
decisions. That the turns really come one after the other needs a server with row locks:
`verify-merchant-double-click-on-mysql.php`.

Run from the repository root: all of it (about three minutes), `--check`, or a share such as `1/3`.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import mutate  # noqa: E402
from mutate import Mutation, main  # noqa: E402

mutate.TEST_COMMAND = ['vendor/bin/phpunit', '--stop-on-failure']

DECIDED = 'tests/Feature/Saas/PlanDecidedOnceTest.php'
PLACE = 'tests/Feature/Saas/TwoRequestsForTheLastPlaceTest.php'
FREE = 'tests/Feature/Security/PlanThatCostsNothingTest.php'
TAKEN = 'tests/Feature/Commerce/CouponTakenMeanwhileTest.php'
MONEY = 'tests/Feature/Commerce/ApiCurrencyWriterMatchesTheWebWriterTest.php'
RELAY = 'tests/Feature/Commerce/RelayCouponWriterTenancyTest.php'
DRIVER = 'tests/Feature/Security/DeliveryCommissionIdempotencyTest.php'

REQUESTS = 'app/Http/Controllers/PlanRequestController.php'
TRANSFERS = 'app/Http/Controllers/BankTransferController.php'
GUARD = 'app/Http/Controllers/Concerns/GuardsPlanActivation.php'
LIMITS = 'app/Support/Saas/PlanEntitlements.php'
STORAGE = 'app/Support/Storage/StorageUsage.php'
WEB = 'app/Services/PaymentService.php'
RELAYED = 'app/Http/Controllers/PaymentController.php'
COUPONS = 'app/Services/CouponRedemptionGuard.php'
CURRENCY = 'app/Services/StoreCurrencyChange.php'
ORDERS = 'app/Http/Controllers/OrderController.php'
APP = 'app/Http/Controllers/Api/DashboardController.php'

MUTATIONS = [
    Mutation('a plan request is decided on what was read first', REQUESTS,
             'return RetriedTransaction::run(function () use ($id, $response) {\n            '
             '$plan_request = PlanRequest::disableCache()->whereKey($id)->lockForUpdate()->first();\n',
             '$plan_request = PlanRequest::find($id);\n\n        '
             'return RetriedTransaction::run(function () use ($id, $response, $plan_request) {\n', DECIDED, 'test_a_plan_request_accepted_twice_gives_one_period_and_one_order'),
    Mutation('an approved transfer is approved again', TRANSFERS,
             "            if ($order->payment_status === 'Approved') {\n"
             "                return redirect()->back()->with('error', __('This order has already been approved.'));",
             "            if (false) {\n"
             "                return redirect()->back()->with('error', __('This order has already been approved.'));",
             DECIDED, 'test_a_transfer_approved_twice_gives_one_period'),
    Mutation('an approved transfer is rejected', TRANSFERS,
             "            if ($order->payment_status === 'Approved') {\n"
             "                return redirect()->back()->with('error', __('An approved order cannot",
             "            if (false) {\n"
             "                return redirect()->back()->with('error', __('An approved order cannot",
             DECIDED, 'test_a_transfer_that_was_approved_is_not_rejected'),
    Mutation('a second transfer is not looked for again', TRANSFERS,
             '                    if ($this->transferIsWaiting($user, $plan->id)) {\n                        return __(',
             '                    if (false) {\n                        return __(',
             DECIDED, 'test_a_transfer_sent_twice_waits_once'),
    Mutation('the coupon of a transfer is not counted again', TRANSFERS,
             'if ($coupon !== null && ! $this->planCouponHasAUseLeft($coupon)) {', 'if (false) {',
             DECIDED, 'test_the_last_use_of_a_coupon_is_not_sent_with_two_transfers'),
    Mutation('the coupon of a transfer is not recorded', TRANSFERS,
             '                    $this->recordPlanCouponRedemption($coupon, $user, $orderID);\n', '',
             DECIDED, 'test_a_coupon_is_taken_off_and_counted_once'),
    Mutation('the coupon of a free plan is not counted again', GUARD,
             'if ($coupon !== null && ! $this->planCouponHasAUseLeft($coupon)) {', 'if (false) {',
             FREE, 'test_a_coupon_used_up_by_somebody_else_meanwhile_gives_nothing'),
    Mutation('the places of a plan are not counted again', LIMITS,
             'if (! $this->allowsOneMore($quota, $used)) {\n                return false;',
             'if (false) {\n                return false;',
             PLACE, 'test_the_last_place_goes_to_only_one_of_two_requests'),
    Mutation('the address of a new store is not chosen again', LIMITS,
             'if ($finish !== null) {', 'if (false) {',
             PLACE, 'test_two_stores_of_one_name_made_at_once_get_two_addresses'),
    Mutation('an upload is added to an old figure', STORAGE,
             'User::disableCache()->whereKey($accountId)->lockForUpdate()->first()', 'User::find($accountId)',
             PLACE, 'test_an_upload_is_added_to_the_figure_as_it_stands_now'),
    Mutation('the web checkout does not ask for the coupon again', WEB,
             'if ($ssCouponGone = app(\\App\\Services\\CouponRedemptionGuard::class)->refusalForDiscountedOrder(',
             'if (false && $ssCouponGone = app(\\App\\Services\\CouponRedemptionGuard::class)->refusalForDiscountedOrder(',
             TAKEN, 'test_the_last_use_of_a_coupon_discounts_one_order'),
    Mutation('the WhatsApp order does not ask for the coupon again', RELAYED,
             'if ($ssCouponGone = app(\\App\\Services\\CouponRedemptionGuard::class)->refusalForDiscountedOrder(',
             'if (false && $ssCouponGone = app(\\App\\Services\\CouponRedemptionGuard::class)->refusalForDiscountedOrder(',
             TAKEN, 'test_the_last_use_of_a_coupon_discounts_one_order'),
    Mutation('a shopper who used the coupon already gets it again', COUPONS,
             '            self::USER_SPENT => __("Sorry,', '            -1 => __("Sorry,',
             TAKEN, 'test_a_shopper_uses_a_coupon_as_often_as_it_allows'),
    Mutation('a refused coupon is counted as used', RELAYED,
             "if (!empty($requests_data['coupon_info']) && $order_array['coupon']['status']) {",
             "if (!empty($requests_data['coupon_info'])) {",
             RELAY, 'test_a_coupon_that_took_nothing_off_is_not_recorded_as_used'),
    Mutation('the currency of a store is not read again', CURRENCY,
             'return RetriedTransaction::run(function () use ($storeId, $to, $saveSettings): bool {\n'
             "            DB::table('stores')->where('id', $storeId)->lockForUpdate()->value('id');\n\n"
             '            $from = self::currentCurrency($storeId, toChange: true);\n',
             '$from = self::currentCurrency($storeId);\n\n        '
             'return RetriedTransaction::run(function () use ($storeId, $to, $saveSettings, $from): bool {\n',
             MONEY, 'test_a_second_click_does_not_convert_the_amounts_once_more'),
    Mutation('the panel gives an order to a driver as it was read first', ORDERS,
             'abort_unless($order->reloadForUpdate(), 404);\n', '\n',
             DRIVER, 'test_an_assignment_that_was_saved_meanwhile_keeps_its_commission'),
    Mutation('the app gives an order to a driver as it was read first', APP,
             'if (! $order->reloadForUpdate()) {\n                    return false;', 'if (false) {\n                    return false;',
             DRIVER, 'test_an_assignment_that_was_saved_meanwhile_keeps_its_commission'),
    Mutation('the panel gives an order that is gone to a driver', ORDERS,
             'abort_unless($order->reloadForUpdate(), 404);\n', '$order->reloadForUpdate();\n',
             DRIVER, 'test_an_order_that_was_deleted_meanwhile_is_not_there_any_more'),
    Mutation('the app gives an order that is gone to a driver', APP,
             'if (! $order->reloadForUpdate()) {\n                    return false;',
             '$order->reloadForUpdate();\n                if (false) {\n                    return false;',
             DRIVER, 'test_an_order_that_was_deleted_meanwhile_is_not_there_any_more'),
]

PART, OF = 0, 1

if __name__ == '__main__':
    arguments = sys.argv[1:]

    if arguments and '/' in arguments[0]:
        PART, OF = (int(number) for number in arguments.pop(0).split('/'))
        PART -= 1

    sys.exit(main(MUTATIONS[PART::OF], arguments))
