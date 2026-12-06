#!/usr/bin/env python3
r"""
`MKT-006` / `RET-003` — MUTATIONS FOR "AN EXCHANGE MOVES NO REWARD, AND HERE IS WHY".

THE QUESTION THIS ROSTER ASKS. An exchange is the third way an order's money comes undone, and no
reward limb watches it. `ExchangeRewardNeutralityTest` asserts that this is currently CORRECT and
structural -- nothing in `app/Services/OrderExchange.php` writes `orders`, creates an
`order_refunds` row or dispatches an event -- so every one of its cases is an assertion that
something did NOT happen. **A suite of absences is exactly the suite that passes when the
instrument is broken**, which is why a roster is not optional here: each mutation makes the thing
happen and watches a named case go red.

THE HEADLINE IS MUTATION 1, AND IT IS A LATENT DEFECT RATHER THAN A HYPOTHETICAL.
`OrderRefundObserver` now reverses the WHOLE order's loyalty points when an `order_refunds` row
reaches `STATE_REFUNDED`. An exchange difference is PARTIAL by definition. Routing the exchange
refund direction through `order_refunds` is the obvious-looking simplification -- it is the
platform's other refund record -- and it would take every point a 280.00 order earned for a 10.00
difference, silently, for every store. Mutation 1 performs that change and must be CAUGHT.

THE MUTATED FILE IS ANOTHER WORKSTREAM'S. `OrderExchange` and its suites belong to the fulfilment
lane; nothing here edits it, and the harness restores every file it touches. It is mutated rather
than mocked because the claim being measured is about THAT file's behaviour: a mock would prove only
that this roster can write a mock.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

EXCHANGE = 'app/Services/OrderExchange.php'
PROGRAMME = 'app/Support/Loyalty/LoyaltyProgramme.php'
REFERRALS = 'app/Support/Referrals/ReferralRewards.php'

NEUTRALITY = 'tests/Feature/Marketing/ExchangeRewardNeutralityTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The latent over-reversal
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the exchange records its difference as an `order_refunds` row (the dangerous simplification)',
        path=EXCHANGE,
        old="                $difference = round(($quoted + $replacementShipping) - ($credit + $shippingCredit), 2);",
        new="                $difference = round(($quoted + $replacementShipping) - ($credit + $shippingCredit), 2);\n"
            "                if ($difference < 0) {\n"
            "                    \\Illuminate\\Support\\Facades\\DB::table('order_refunds')->insert([\n"
            "                        'order_id' => $original->id,\n"
            "                        'refund_status' => 'Processing',\n"
            "                        'refund_reason' => 'Other',\n"
            "                        'store_id' => $storeId,\n"
            "                        'created_at' => now(),\n"
            "                        'updated_at' => now(),\n"
            "                    ]);\n"
            "                }",
        test_file=NEUTRALITY,
        filter='test_an_exchange_writes_no_refund_row_so_the_refund_reversal_cannot_over_fire',
    ),
    Mutation(
        name='2. the same change, seen by the census rather than by the behaviour',
        path=EXCHANGE,
        old="                $difference = round(($quoted + $replacementShipping) - ($credit + $shippingCredit), 2);",
        new="                \\Illuminate\\Support\\Facades\\DB::table('order_refunds')->insert(['order_id' => 0]);\n"
            "                $difference = round(($quoted + $replacementShipping) - ($credit + $shippingCredit), 2);",
        test_file=NEUTRALITY,
        # TWO INSTRUMENTS FOR ONE HAZARD, DELIBERATELY: the behaviour case can only see a row that
        # a RECORDABLE exchange writes, so an insert on a path this fixture does not reach would be
        # invisible to it. The statement census sees the write wherever it is.
        filter='test_the_exchange_settlement_cannot_reach_any_reward_limb_and_here_is_why',
    ),
    # ---------------------------------------------------------------------------------------------
    # Reopening the delivered order, which is a reward event as well as a ruling violation
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='3. the exchange writes the delivered order down by the difference',
        path=EXCHANGE,
        old="                $direction = self::directionOf($difference);",
        new="                $direction = self::directionOf($difference);\n"
            "                \\Illuminate\\Support\\Facades\\DB::table('orders')\n"
            "                    ->where('id', $original->id)\n"
            "                    ->update(['final_price' => 120]);",
        test_file=NEUTRALITY,
        filter='test_recording_an_exchange_moves_no_reward_at_all',
    ),
    Mutation(
        name='4. and the census half of the same claim',
        path=EXCHANGE,
        old="                $direction = self::directionOf($difference);",
        new="                $direction = self::directionOf($difference);\n"
            "                \\Illuminate\\Support\\Facades\\DB::table('orders')->where('id', 0)->update(['tax_price' => 1]);",
        test_file=NEUTRALITY,
        filter='test_the_exchange_settlement_cannot_reach_any_reward_limb_and_here_is_why',
    ),
    Mutation(
        name='5. the exchange dispatches an event, which is the missing seam arriving',
        path=EXCHANGE,
        old="                $currency = self::currencyOf($original);",
        new="                $currency = self::currencyOf($original);\n"
            "                event('order-exchange.recorded');",
        test_file=NEUTRALITY,
        # THIS ONE IS GOOD NEWS IF IT EVER FIRES IN EARNEST, and the case says so in its message:
        # a settled refund-direction difference is the event the loyalty adjustment is waiting for.
        # It is CAUGHT so that the seam cannot appear without the reward question being asked.
        filter='test_the_exchange_settlement_cannot_reach_any_reward_limb_and_here_is_why',
    ),
    # ---------------------------------------------------------------------------------------------
    # The figure, and its sign
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="6. the difference's sign is flipped, so an adjustment would move the balance the wrong way",
        path=EXCHANGE,
        old="                $difference = round(($quoted + $replacementShipping) - ($credit + $shippingCredit), 2);",
        new="                $difference = round(($credit + $shippingCredit) - ($quoted + $replacementShipping), 2);",
        test_file=NEUTRALITY,
        filter='test_the_figure_a_points_adjustment_would_need_is_already_stored',
    ),
    Mutation(
        name='7. the stored difference is zeroed, so the gap becomes unmeasurable',
        path=EXCHANGE,
        old="                    'difference' => $difference,",
        new="                    'difference' => 0,",
        test_file=NEUTRALITY,
        filter='test_the_figure_a_points_adjustment_would_need_is_already_stored',
    ),
    # ---------------------------------------------------------------------------------------------
    # The decision about the collect direction, and the instrument's own premises
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='8. the earn path stops being idempotent, so the no-second-award decision loses its mechanism',
        path=PROGRAMME,
        old="    public static function alreadyEarned(int $storeId, int $orderId): bool\n    {",
        new="    public static function alreadyEarned(int $storeId, int $orderId): bool\n    {\n        return false;",
        test_file=NEUTRALITY,
        filter='test_a_collected_difference_grants_no_further_points',
    ),
    Mutation(
        name='9. INSTRUMENT CONTROL: no commission is granted, so "it did not move" would be vacuous',
        path=REFERRALS,
        old="    public static function grantFor($order, $buyer): float\n    {",
        new="    public static function grantFor($order, $buyer): float\n    {\n        return 0.0;",
        test_file=NEUTRALITY,
        # THE PREMISE ASSERTIONS ARE THE REASON THIS FILE MEASURES ANYTHING. Every reward case here
        # asserts an absence of movement, which a fixture that granted nothing satisfies perfectly.
        # This mutation removes the grant and the PREMISE must fail -- if it did not, the whole file
        # would be green against an order with no rewards on it.
        filter='test_recording_an_exchange_moves_no_reward_at_all',
    ),
    Mutation(
        name='10. INSTRUMENT CONTROL: no points are earned, the other half of the same premise',
        path=PROGRAMME,
        old="            $points = $programme->pointsFor($orderTotal);",
        new="            $points = 0.0;",
        test_file=NEUTRALITY,
        filter='test_recording_an_exchange_moves_no_reward_at_all',
    ),
    # ---------------------------------------------------------------------------------------------
    # A control on the census itself
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='11. the forbidden spellings appear in a COMMENT in the exchange service',
        path=EXCHANGE,
        old="    public const TABLE = 'order_exchanges';",
        new="    /* table('orders') Order:: event( dispatch( */\n    public const TABLE = 'order_exchanges';",
        test_file=NEUTRALITY,
        filter='test_the_exchange_settlement_cannot_reach_any_reward_limb_and_here_is_why',
        # MUST SURVIVE. The census reads comment-stripped source, and this file's own prose names
        # every spelling it forbids many times over -- the trap `CLAUDE.md` records eight instances
        # of. If this is CAUGHT, the census is reading comments and there is a ninth.
        expected='survives',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
