#!/usr/bin/env python3
"""
R08 -- two requests on one order: does a test notice when a lock or the retry behind it is taken away?

MySQL ends one of two transactions that block each other, and SQLite, which the suite runs on, neither
blocks nor has row locks. `LostTransactionTest` stages both, so every place that has to act on them is
broken here in turn:

  * a catch block that logs an error and goes on keeps a lost transaction to itself;
  * a transaction is not run again, or run again on models that still hold the lost attempt;
  * a row that is decided on is read without a lock, or before it is locked.

The anchors are looked up by file and method, so a moved line keeps its entry and a removed one stops
the script. The races themselves need a real server: `verify-order-move-concurrency-on-mysql.php` and
`verify-reward-concurrency-on-mysql.php`.

Run from the repository root: all of it (about half an hour), `--check`, or a share such as `1/3`.
"""

import os
import sys
from itertools import starmap

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import mutate  # noqa: E402
from mutate import Mutation, main  # noqa: E402

mutate.TEST_COMMAND = ['vendor/bin/phpunit', '--stop-on-failure']

TEST = 'tests/Feature/Commerce/LostTransactionTest.php'

SAME_END = 'test_the_order_ends_up_the_same_whichever_write_mysql_refuses'
WHOLE_ORDER = 'test_a_new_order_is_written_whole_or_not_at_all'
KEPT_ORDER = 'test_a_new_order_is_not_thrown_away_over_its_bookkeeping'
STEP = 'test_a_step_tells_its_caller_that_the_transaction_is_gone'
LOCKS = 'test_a_door_locks_what_it_decides_on'

RETRY = 'app/Support/Database/RetriedTransaction.php'
OBSERVER = 'app/Observers/OrderObserver.php'
BADGE = 'app/Support/Commerce/VerifiedPurchaseReversal.php'
REFERRALS = 'app/Support/Referrals/ReferralRewards.php'
LEDGER = 'app/Support/Loyalty/LoyaltyLedger.php'
POINTS = 'app/Support/Loyalty/LoyaltyProgramme.php'
CLUB_POINTS = 'app/Support/Loyalty/RewardPointReversal.php'
STOCK = 'app/Services/ProductStockService.php'
WAREHOUSE = 'app/Services/WarehouseInventory.php'
REVERSAL = 'app/Services/OrderEntitlementReversal.php'
MONEY = 'app/Services/OrderFinancialService.php'
WALLET = 'app/Services/StoreWalletProvisioning.php'
CAPTURE = 'app/Services/GatewayReference.php'
RETURNS = 'app/Services/ReturnWindowPolicy.php'
MOVEMENTS = 'app/Services/StockMovement.php'
BASKET = 'app/Http/Controllers/Concerns/AppliesCartStockChanges.php'
CONSENT = 'packages/workdo/LynomiaChat/src/app/Observers/CheckoutConsentObserver.php'
ORDER = 'app/Models/Order.php'
EXCHANGE = 'app/Services/OrderExchange.php'
REPLACEMENT = 'app/Services/OrderReplacement.php'
REFUNDS = 'app/Http/Controllers/OrderRefundController.php'
COUPON = 'app/Services/CouponRedemptionGuard.php'
COUPON_USE = 'app/Services/CouponRedemptionRecorder.php'
CURRENCY = 'app/Services/StoreCurrencyChange.php'
ENTITLEMENTS = 'app/Support/Saas/PlanEntitlements.php'
API = 'app/Http/Controllers/Api/ApiController.php'


def without(name, path, method, text, case, nth=0, new=''):
    """Break the nth line of `method` that holds `text`, comments not counted. The lines around it tell it apart."""
    lines = open(path).read().split('\n')
    start = next(i for i, line in enumerate(lines) if f'function {method}(' in line)
    found = [i for i in range(start, len(lines))
             if text in lines[i] and not lines[i].lstrip().startswith(('*', '/*', '//'))][nth]
    broken = lines[found].replace(text, new)
    around = slice(found - 5, found + 6)

    return (
        name,
        path,
        '\n'.join(lines[around]),
        '\n'.join(lines[found - 5:found] + ([broken] if broken.strip() else []) + lines[found + 1:found + 6]),
        TEST,
        case,
    )


def kept_quiet(path, method, case):
    error = next(line.split('rethrowIfLost(')[1] for line in _from(path, method) if 'rethrowIfLost(' in line)
    prefix = '' if 'use App\\Support\\Database\\RetriedTransaction;' in open(path).read() else '\\App\\Support\\Database\\'

    return without(f'{os.path.basename(path)[:-4]}::{method}() keeps a lost transaction to itself', path, method,
                   f'{prefix}RetriedTransaction::rethrowIfLost({error}', case)


def _from(path, method):
    source = open(path).read()

    return source[source.index(f'function {method}('):].split('\n')


def unlocked(path, method, nth=0, case=LOCKS):
    return without(f'{os.path.basename(path)[:-4]}::{method}() reads without its lock ({nth + 1})', path, method,
                   '->lockForUpdate()', case, nth)


MUTATIONS = list(starmap(Mutation, [
    # ------------------------------------------------------------------ the error is passed on
    kept_quiet(OBSERVER, 'created', SAME_END),
    kept_quiet(OBSERVER, 'bindPendingGatewayClaim', WHOLE_ORDER),
    kept_quiet(OBSERVER, 'updated', SAME_END),
    kept_quiet(BADGE, 'reassessForOrder', SAME_END),
    kept_quiet(BADGE, 'reassessForOrderId', SAME_END),
    kept_quiet(REFERRALS, 'grantFor', STEP),
    kept_quiet(REFERRALS, 'reverseFor', SAME_END),
    kept_quiet(REFERRALS, 'reverseForOrderId', SAME_END),
    kept_quiet(LEDGER, 'observe', SAME_END),
    kept_quiet(POINTS, 'earnForOrder', SAME_END),
    kept_quiet(POINTS, 'reverseForOrder', SAME_END),
    kept_quiet(POINTS, 'reverseForOrderId', SAME_END),
    kept_quiet(POINTS, 'reverseForExchangeDifference', STEP),
    kept_quiet(POINTS, 'redeemFor', STEP),
    kept_quiet(CLUB_POINTS, 'reverseFor', SAME_END),
    kept_quiet(CLUB_POINTS, 'reverseForOrderId', SAME_END),
    kept_quiet(STOCK, 'releaseConsumedHolds', STEP),
    kept_quiet(STOCK, 'sourceFromWarehouse', STEP),
    kept_quiet(WAREHOUSE, 'sourceFrom', STEP),
    kept_quiet(REVERSAL, 'reverseOrLog', SAME_END),
    kept_quiet(CAPTURE, 'recordBoundCapture', STEP),
    kept_quiet(RETURNS, 'captureForOrder', SAME_END),
    kept_quiet(MOVEMENTS, 'record', SAME_END),
    kept_quiet(MOVEMENTS, 'attributeToOrder', WHOLE_ORDER),
    kept_quiet(BASKET, 'attributeStockEvidenceTo', WHOLE_ORDER),
    kept_quiet(CONSENT, 'created', WHOLE_ORDER),

    # ------------------------------------------------------------------ and the work is done again
    without('one attempt only', RETRY, 'repeat', 'self::ATTEMPTS', SAME_END, new='1'),
    without('the stored values are not put back', RETRY, 'run', '$model->setRawAttributes($stored, true);', SAME_END),
    without('the changed values are not put back', RETRY, 'run', '$model->setRawAttributes($now);', SAME_END),
    without('a lock waited for too long is never passed on', RETRY, 'rethrowIfLost', 'self::$repeats || ', SAME_END),
    without('a lock waited for too long is always passed on', RETRY, 'rethrowIfLost', 'self::$repeats ||', KEPT_ORDER, new='true ||'),
    without('a deadlock is passed on only where it is repeated', RETRY, 'rethrowIfLost', 'self::$repeats ||', WHOLE_ORDER,
            new='self::$repeats &&'),
    without("the merchant's money is taken back in one attempt", REVERSAL, 'reverse', '}, 3);', SAME_END, new='});'),
    without('the money row of a new order has one attempt', MONEY, 'createForOrder', '}, 3);', SAME_END, new='});'),
    without('money is marked as paid in one attempt', MONEY, 'markFinancialAsPaid', '}, 3);', SAME_END, new='});'),
    without('money is marked as unpaid in one attempt', MONEY, 'markFinancialAsUnpaid', '}, 3);', SAME_END, new='});'),

    # ------------------------------------------------------------------ the rows a decision rests on
    unlocked(ORDER, 'reloadForUpdate'),
    unlocked(RETRY, 'forOrder'),
    without('a line is returned on what was read before the lock', ORDER, 'product_return',
            "forOrder((int) $date['order_id'], ", LOCKS, new='run('),
    unlocked(REPLACEMENT, 'cancelAndReplace'),
    unlocked(REFUNDS, 'requestHasNotMoved'),
    unlocked(EXCHANGE, 'record'),
    unlocked(REFERRALS, 'grantFor'),
    unlocked(REFERRALS, 'reverse'),
    without('LoyaltyProgramme::balanceFor() reads without its lock', POINTS, 'balanceFor',
            '$movements->lockForUpdate()', LOCKS, new='$movements'),
    unlocked(CLUB_POINTS, 'debit'),
    unlocked(REVERSAL, 'reverse', 0),
    unlocked(REVERSAL, 'reverse', 1),
    unlocked(MONEY, 'markFinancialAsPaid', 0),
    unlocked(MONEY, 'markFinancialAsPaid', 1),
    unlocked(MONEY, 'markFinancialAsUnpaid', 0),
    unlocked(MONEY, 'markFinancialAsUnpaid', 1),
    unlocked(WALLET, 'ensure'),
    unlocked(COUPON, 'claim'),
    unlocked(COUPON, 'totalUses'),
    unlocked(COUPON, 'userUses', 0),
    unlocked(COUPON, 'userUses', 1),
    unlocked(COUPON_USE, 'record', 0),
    unlocked(COUPON_USE, 'record', 1),
    unlocked(CURRENCY, 'apply'),
    unlocked(CURRENCY, 'currentCurrency'),
    unlocked(ENTITLEMENTS, 'saveOneMore'),
]))

PART, OF = 0, 1

if __name__ == '__main__':
    arguments = sys.argv[1:]

    if arguments and '/' in arguments[0]:
        PART, OF = (int(number) for number in arguments.pop(0).split('/'))
        PART -= 1

    sys.exit(main(MUTATIONS[PART::OF], arguments))
