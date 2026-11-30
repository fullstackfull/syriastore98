<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\PlanCoupon;
use App\Models\PlanOrder;
use App\Models\PlanUserCoupon;
use App\Models\User;
use App\Support\Operator\OperatorPlanRankings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * J48 — THE OPERATOR'S TWO RANKING CARDS MIRROR `F257`.
 * =================================================================================================
 *
 * **OWNER DECISION, 2026-11-29 — `J48`, "Approve Mirror F257":**
 *
 *   > Exclude cancelled orders while retaining valid orders regardless of payment status. Apply the
 *   > equivalent documented eligibility rule to Popular Plan purchases without inventing
 *   > subscription states. Disclose excluded orphan records clearly rather than silently dropping
 *   > them.
 *
 * `F257` is the merchant dashboard's *Order value*, decided 2026-11-01 (`bbc712a6d`): the figure
 * excludes `delivered_status = 2` (cancelled) and counts **every other order regardless of
 * `payment_status`**. That commit also pinned what it deliberately did NOT do —
 * *"RETURNS ARE STILL INCLUDED, AND THAT IS PINNED AS A NON-DECISION"* — because *"F257 names
 * CANCELLED orders and nothing else, so excluding returns would be inventing the next decision."*
 *
 * `GAP-231` (`8cb288150`) had narrowed both operator rankings to **settled** purchases, which is
 * strictly broader than the one exclusion the owner had approved: it also dropped `pending`,
 * `failed` and `rejected`. That narrowing is **overruled** by `J48`. This file is what the old
 * `OperatorDashboardRankingsCountSettledOnlyTest` became; every case it carried is still here,
 * with the four that encoded the overruled rule inverted and three cases added.
 *
 * =================================================================================================
 *  WHAT "CANCELLED" MEANS FOR A PLAN PURCHASE: NOTHING, MEASURED — SO NOTHING IS EXCLUDED.
 * =================================================================================================
 *
 * The owner's words are *"without inventing subscription states"*. `plan_orders` carries no
 * lifecycle column at all — no `delivered_status`, no `status`, no `cancelled_at`. Its three
 * migrations (`create_plan_orders_table`, `add_is_refund_to_plan_orders_table`, and
 * `create_order_gateway_references_table`, which only reads it) are the whole schema, and the two
 * candidate counterparts are both the wrong shape:
 *
 *   - **`payment_status`** is the payer's settlement, the exact dimension `F257` ruled irrelevant.
 *     `PlanOrderSettledStatusCensusTest` classifies all eight spellings the application writes —
 *     `success`, `succeeded`, `approved`, `pending`, `rejected`, `failed`, `fail`, `pandding` —
 *     and **not one of them means cancelled**. `rejected` is the operator refusing an uploaded
 *     bank-transfer receipt: a payment outcome, not a cancelled purchase.
 *   - **`is_refund`** is `PlanController::refund` sending the money back. That is the counterpart
 *     of a RETURN (`delivered_status = 3`), and `F257` explicitly kept returns. Excluding it here
 *     would be inventing the next decision in the exact words that commit used to refuse it.
 *
 * So the eligibility rule lands as: **every plan purchase counts, whatever its payment status**,
 * and the cancellation exclusion is a no-op with nothing to exclude. `test_premise_*` below is the
 * tripwire: the day a real cancellation state is added to `plan_orders`, that case reddens and
 * somebody applies `F257`'s exclusion to it rather than discovering the gap from a wrong figure.
 *
 * =================================================================================================
 *  THE ONE EXCLUSION THAT REMAINS, AND IT IS DISCLOSED RATHER THAN SILENT.
 * =================================================================================================
 *
 * `plan_user_coupons.order` is a STRING against `plan_orders.order_id` with no foreign key, so a
 * redemption can name an order that does not exist. Such a row is not an unpaid purchase — it is
 * not a purchase at all, and it cannot be ranked against the purchases that are. It is therefore
 * excluded from `Popular Coupon` and **counted on the screen in both languages**, which is the
 * owner's third sentence. Measured on the `J48` fixture: one coupon with 7 such rows was ranked
 * SECOND on the platform and then vanished with nothing on the screen saying so.
 */
final class OperatorRankingsMirrorF257Test extends SecurityTestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->operator = $this->makePlatformAdmin();
        $this->makeStore($this->operator, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');
    }

    /** `plans.themes` and `plans.storage_limit` are NOT NULL with no default. */
    private function makePlan(string $name): Plan
    {
        return Plan::create([
            'name' => $name . '-' . $this->uniqueFixtureRef(),
            'price' => 49,
            'duration' => 'Month',
            'themes' => '[]',
            'storage_limit' => '100',
        ]);
    }

    private function makePlanOrder(Plan $plan, string $paymentStatus, ?string $orderId = null): PlanOrder
    {
        return PlanOrder::create([
            'order_id' => $orderId ?? ('PO-' . $this->uniqueFixtureRef()),
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'price' => 49,
            'price_currency' => 'USD',
            'txn_id' => 'TX-' . $this->uniqueFixtureRef(),
            'user_id' => $this->operator->id,
            'store_id' => $this->operator->current_store ?? 1,
            'payment_status' => $paymentStatus,
        ]);
    }

    private function makeCoupon(string $name): PlanCoupon
    {
        return PlanCoupon::create([
            'name' => $name . '-' . $this->uniqueFixtureRef(),
            'code' => strtoupper(substr($this->uniqueFixtureRef(), 0, 8)),
            'discount' => 10,
            'limits' => 100,
            'is_active' => 1,
            'created_by' => $this->operator->id,
        ]);
    }

    private function redeem(PlanCoupon $coupon, string $orderId): PlanUserCoupon
    {
        return PlanUserCoupon::create([
            'user_id' => $this->operator->id,
            'coupon_id' => $coupon->id,
            'order' => $orderId,
        ]);
    }

    private function dashboard(?string $language = null): string
    {
        if ($language !== null) {
            $this->operator->language = $language;
            $this->operator->save();
            (new User)->flushCache();
        }

        $response = $this->actingAs(User::find($this->operator->id))->get('/dashboard');
        $response->assertOk();

        $body = (string) $response->getContent();

        $this->assertNotSame('', $body, 'the operator dashboard did not render');

        return $body;
    }

    /* ============================================================ the premise the rule rests on */

    /**
     * THE TRIPWIRE FOR `J48`'s "WITHOUT INVENTING SUBSCRIPTION STATES".
     *
     * The approved rule excludes CANCELLED purchases. It is a no-op here only because a plan
     * purchase has no cancelled state, and that is a claim about the schema and about the status
     * vocabulary — both of which can change. Asked of the live schema rather than of the migration
     * files, because CLAUDE.md records that the migrations are not the schema.
     */
    #[Test]
    public function test_premise_a_plan_purchase_carries_no_cancellation_state(): void
    {
        $columns = Schema::getColumnListing('plan_orders');

        $this->assertNotSame([], $columns, 'PREMISE: plan_orders was not read, so this is vacuous.');

        $lifecycle = array_values(array_filter($columns, fn (string $column) => (bool) preg_match(
            '/cancel|void|revoke|abandon|terminat|expire|delivered_status/i',
            $column
        )));

        $this->assertSame([], $lifecycle, sprintf(
            "`plan_orders` now carries %s, which looks like a cancellation state. J48 approved "
            . "F257's rule — cancelled purchases are EXCLUDED and every other purchase counts "
            . 'whatever its payment status — and the exclusion is currently a no-op only because '
            . 'no such state existed. Apply the exclusion in '
            . 'App\\Support\\Operator\\OperatorPlanRankings and say so on the screen and in '
            . 'PHASE-05-METRIC-DEFINITIONS.md §17/§18, rather than leaving a ruled exclusion '
            . 'unimplemented.',
            implode(', ', $lifecycle)
        ));

        /* AND `is_refund` IS NOT THAT STATE. It exists, it is the operator sending the money back,
           and F257 kept returns on purpose. Asserted so a later reader cannot mistake this case's
           silence about it for an oversight. */
        $this->assertTrue(Schema::hasColumn('plan_orders', 'is_refund'),
            'is_refund has gone. It is the one money-reversal flag on a plan purchase and the '
            . 'reason this file states that F257 kept returns; if it is gone, that reasoning '
            . 'needs rewriting rather than quietly dropping.');
    }

    /**
     * NO CLASSIFIED `payment_status` SPELLING MEANS CANCELLED.
     *
     * The second half of the premise: a cancellation could arrive as a new WORD in the existing
     * column rather than as a new column, and the column is `string(100)` with no enumeration.
     */
    #[Test]
    public function test_premise_no_payment_status_spelling_means_cancelled(): void
    {
        $plan = $this->makePlan('Spellings');

        foreach (['success', 'succeeded', 'Approved', 'pending', 'rejected', 'failed'] as $status) {
            $this->makePlanOrder($plan, $status);
        }

        $stored = PlanOrder::query()->distinct()->pluck('payment_status')->filter()->all();

        $this->assertNotSame([], $stored, 'PREMISE: no spelling was read.');

        foreach ($stored as $spelling) {
            $this->assertDoesNotMatchRegularExpression(
                '/cancel|void|revoke/i',
                (string) $spelling,
                "`plan_orders.payment_status` now stores '{$spelling}', which reads as a "
                . 'cancellation. J48 approved excluding cancelled purchases, so this spelling '
                . 'needs a classification in PlanOrderSettledStatusCensusTest and an exclusion in '
                . 'App\\Support\\Operator\\OperatorPlanRankings.'
            );
        }
    }

    /* ======================================================================== the plan ranking */

    /**
     * THE CASE `GAP-231` NAMED, INVERTED BY `J48`.
     *
     * Was `test_a_plan_whose_purchases_all_failed_does_not_win_popular_plan`. The owner's rule
     * keeps every valid purchase regardless of payment status, so the plan with three purchases
     * outranks the plan with one — the same fixture, the approved answer.
     */
    #[Test]
    public function test_a_plan_bought_three_times_unpaid_outranks_one_bought_once_and_paid(): void
    {
        $many = $this->makePlan('Many');
        $one = $this->makePlan('One');

        foreach (['pending', 'failed', 'pandding'] as $status) {
            $this->makePlanOrder($many, $status);
        }

        $this->makePlanOrder($one, 'succeeded');

        $this->assertSame($many->name, Plan::most_purchese_plan(),
            'Popular Plan is narrowed by payment status. J48 approved F257\'s rule — every valid '
            . 'purchase counts whatever its payment status — so three unpaid purchases outrank '
            . 'one paid purchase, and the card ranks on purchases rather than on receipts.');
    }

    /** A settled purchase is not privileged, and it is not penalised either. */
    #[Test]
    public function test_a_plan_bought_by_bank_transfer_approval_is_counted(): void
    {
        $loser = $this->makePlan('Loser');
        $winner = $this->makePlan('Winner');

        $this->makePlanOrder($loser, 'pending');

        foreach (['Approved', 'Approved'] as $status) {
            $this->makePlanOrder($winner, $status);
        }

        $this->assertSame($winner->name, Plan::most_purchese_plan(),
            'a capitalised `Approved` -- what BankTransferController::orderapprove() writes -- was '
            . 'not counted.');
    }

    /** And the capitalised `Succeeded`, which nine writers store. */
    #[Test]
    public function test_a_plan_with_a_capitalised_succeeded_is_counted_too(): void
    {
        $loser = $this->makePlan('Loser');
        $winner = $this->makePlan('Winner');

        $this->makePlanOrder($loser, 'failed');

        foreach (['Succeeded', 'Succeeded'] as $status) {
            $this->makePlanOrder($winner, $status);
        }

        $this->assertSame($winner->name, Plan::most_purchese_plan());
    }

    /**
     * CASING IS NOT WHAT DECIDES THE RANKING ANY MORE, AND THAT IS WORTH ASSERTING.
     *
     * Rule B derived the settled spellings from the column in PHP precisely because a lower-cased
     * `whereIn` means different things on SQLite and MySQL. Under J48 there is no status predicate
     * at all, so the ranking cannot be engine-dependent for that reason: a plan bought once under
     * EVERY spelling the application writes scores exactly the number of rows, on either engine.
     */
    #[Test]
    public function test_every_spelling_counts_the_same_so_the_ranking_is_not_collation_dependent(): void
    {
        $all = $this->makePlan('All');
        $two = $this->makePlan('Two');

        foreach (['success', 'succeeded', 'Succeeded', 'Approved', 'pending', 'rejected', 'failed'] as $status) {
            $this->makePlanOrder($all, $status);
        }

        $this->makePlanOrder($two, 'success');
        $this->makePlanOrder($two, 'success');

        $this->assertSame($all->name, Plan::most_purchese_plan(),
            'seven purchases in seven spellings did not outrank two purchases in one spelling, so '
            . 'some spellings are still being dropped.');
    }

    /** No purchase anywhere is an empty answer, not the least-bad loser. */
    #[Test]
    public function test_no_purchase_anywhere_ranks_nothing(): void
    {
        $this->makePlan('Unbought');

        $this->assertSame('', Plan::most_purchese_plan(),
            'a plan nobody bought at all was presented as the Popular Plan.');
    }

    /**
     * THE TIE-BREAK SURVIVES THE RULE CHANGE. A ranking with no stable tie-break is a card that
     * flaps between two values on identical data, which is worse than either answer.
     */
    #[Test]
    public function test_a_tie_is_broken_stably_by_the_earliest_order(): void
    {
        $first = $this->makePlan('First');
        $second = $this->makePlan('Second');

        $this->makePlanOrder($first, 'pending');
        $this->makePlanOrder($second, 'succeeded');

        $answers = [];

        for ($i = 0; $i < 4; $i++) {
            $answers[] = Plan::most_purchese_plan();
        }

        $this->assertSame([$first->name, $first->name, $first->name, $first->name], $answers,
            'the tie-break is gone: equal purchase counts no longer resolve to the earliest '
            . 'order, so the card flaps on identical data.');
    }

    /* ====================================================================== the coupon ranking */

    /**
     * THE SECOND CASE `J48` INVERTS. Was
     * `test_a_coupon_redeemed_only_on_unpaid_orders_does_not_win_popular_coupon`.
     */
    #[Test]
    public function test_a_coupon_redeemed_only_on_unpaid_orders_can_win_popular_coupon(): void
    {
        $plan = $this->makePlan('P');
        $unpaid = $this->makeCoupon('Unpaid');
        $paid = $this->makeCoupon('Paid');

        foreach (['pending', 'failed', 'rejected'] as $i => $status) {
            $orderId = 'UNSETTLED-' . $i . '-' . $this->uniqueFixtureRef();
            $this->makePlanOrder($plan, $status, $orderId);
            $this->redeem($unpaid, $orderId);
        }

        $settledOrderId = 'SETTLED-' . $this->uniqueFixtureRef();
        $this->makePlanOrder($plan, 'succeeded', $settledOrderId);
        $this->redeem($paid, $settledOrderId);

        $body = $this->dashboard();

        $this->assertStringContainsString($unpaid->name, $body,
            'Popular Coupon is still narrowed by the payment status of the order a redemption '
            . 'names. J48 approved F257\'s rule: three redemptions against unpaid-but-real orders '
            . 'outrank one against a paid order.');

        $this->assertStringNotContainsString($paid->name, $body);
    }

    /**
     * THE EXCLUSION THAT SURVIVES, AND THE ONLY ONE. A redemption naming an order that does not
     * exist is not a purchase, so it cannot be ranked against purchases.
     */
    #[Test]
    public function test_a_redemption_naming_no_order_at_all_is_still_not_counted(): void
    {
        $plan = $this->makePlan('P');
        $dangling = $this->makeCoupon('Dangling');
        $real = $this->makeCoupon('Real');

        for ($i = 0; $i < 3; $i++) {
            $this->redeem($dangling, 'NO-SUCH-ORDER-' . $i . '-' . $this->uniqueFixtureRef());
        }

        $unpaidOrderId = 'UNPAID-' . $this->uniqueFixtureRef();
        $this->makePlanOrder($plan, 'pending', $unpaidOrderId);
        $this->redeem($real, $unpaidOrderId);

        $body = $this->dashboard();

        $this->assertStringContainsString($real->name, $body,
            'a redemption against a REAL but unpaid order lost to redemptions against no order '
            . 'at all.');

        $this->assertStringNotContainsString($dangling->name, $body,
            'a coupon whose redemptions name no existing order won the ranking. An orphan row is '
            . 'not an unpaid purchase; it is not a purchase.');
    }

    /* ============================================================ the orphan disclosure (J48 #3) */

    /**
     * ORPHANS ARE COUNTED ON THE SCREEN. The owner's third sentence: *"Disclose excluded orphan
     * records clearly rather than silently dropping them."*
     */
    #[Test]
    public function test_the_excluded_orphan_redemptions_are_disclosed_by_count(): void
    {
        $plan = $this->makePlan('P');
        $dangling = $this->makeCoupon('Dangling');
        $real = $this->makeCoupon('Real');

        for ($i = 0; $i < 7; $i++) {
            $this->redeem($dangling, 'NO-SUCH-ORDER-' . $i . '-' . $this->uniqueFixtureRef());
        }

        $orderId = 'REAL-' . $this->uniqueFixtureRef();
        $this->makePlanOrder($plan, 'pending', $orderId);
        $this->redeem($real, $orderId);

        $this->assertSame(7, OperatorPlanRankings::orphanedRedemptionCount(),
            'the orphan count is wrong, so whatever the screen prints is wrong too.');

        $body = $this->dashboard('en');

        $this->assertStringContainsString(
            'name no existing subscription order: 7',
            $body,
            'the seven redemptions excluded for naming no existing order are not disclosed on the '
            . 'screen. Under J48 they are the ONLY exclusion the two rankings make, and the '
            . 'owner ruled they must be disclosed rather than silently dropped.'
        );
    }

    /** Zero is disclosed too: a line that disappears cannot be told from one never built. */
    #[Test]
    public function test_the_orphan_disclosure_states_zero_rather_than_disappearing(): void
    {
        $plan = $this->makePlan('P');
        $real = $this->makeCoupon('Real');

        $orderId = 'REAL-' . $this->uniqueFixtureRef();
        $this->makePlanOrder($plan, 'succeeded', $orderId);
        $this->redeem($real, $orderId);

        $this->assertSame(0, OperatorPlanRankings::orphanedRedemptionCount());

        $this->assertStringContainsString(
            'name no existing subscription order: 0',
            $this->dashboard('en'),
            'the orphan disclosure vanishes when nothing is excluded. A reader then cannot tell '
            . '"nothing was dropped" from "nobody built this", which is the state J48 was ruling '
            . 'against.'
        );
    }

    /**
     * AND IN ARABIC, because `__()` returns its key: an undeclared sentence renders in ENGLISH on
     * the Arabic page, and no "is it non-empty" check can tell those apart.
     */
    #[Test]
    public function test_the_orphan_disclosure_renders_in_arabic(): void
    {
        $dangling = $this->makeCoupon('Dangling');

        foreach ([1, 2, 3] as $i) {
            $this->redeem($dangling, 'NO-SUCH-ORDER-' . $i . '-' . $this->uniqueFixtureRef());
        }

        $body = $this->dashboard('ar');

        $this->assertStringContainsString('لا تُسمّي أي طلب اشتراك موجود: 3', $body,
            'the orphan disclosure rendered in English on the Arabic dashboard, so its key is '
            . 'undeclared in ar.json -- or the count was not substituted into it.');

        $this->assertStringNotContainsString('name no existing subscription order', $body);
    }

    /** It is a visible hint, not a `title` attribute or a screen-reader-only aside. */
    #[Test]
    public function test_the_orphan_disclosure_is_a_visible_design_system_hint(): void
    {
        $dangling = $this->makeCoupon('Dangling');
        $this->redeem($dangling, 'NO-SUCH-ORDER-' . $this->uniqueFixtureRef());

        $body = $this->dashboard('en');

        $this->assertMatchesRegularExpression(
            '/<p[^>]*class="[^"]*\bss-stat__hint\b[^"]*"[^>]*>\s*[^<]*name no existing subscription order/s',
            $body,
            'the orphan disclosure is not a visible ss-stat__hint paragraph, so it is either '
            . 'invisible or it is not carrying the design system\'s hint styling.'
        );

        $this->assertDoesNotMatchRegularExpression(
            '/<p[^>]*class="[^"]*\bss-visually-hidden\b[^"]*"[^>]*>\s*[^<]*name no existing subscription order/s',
            $body,
            'the orphan disclosure is visually hidden, so the reader who needs it cannot see it.'
        );
    }

    /* ======================================================================== ordering/position */

    /**
     * THE `J48` FIXTURE, AND THE WHOLE RANKING RATHER THAN ITS LEADER.
     *
     * `OWNER-DECISION-PACKAGE.md` J48 measured five coupons and 30 redemptions on MariaDB at the
     * production collation and on SQLite: under rule (b) the card printed a DIFFERENT coupon, the
     * leader's count fell 12 -> 5, and ALL FIVE changed position. This is that fixture, scaled to
     * the same shape, asserting the approved order of the whole ranking — because a card that
     * names the right leader for the wrong reason is the failure this question produced twice.
     *
     *   LAUNCH20   12 redemptions   3 paid, 9 unpaid, 0 orphan   -> 12
     *   GHOST5      7 redemptions   all orphan                   -> excluded, disclosed as 7
     *   LOYAL10     5 redemptions   all paid                     ->  5
     *   BANKWIRE    4 redemptions   all `Approved`               ->  4
     *   MIXEDCASE   2 redemptions   all `Succeeded`              ->  2
     */
    #[Test]
    public function test_the_whole_ranking_is_ordered_by_redemptions_against_real_orders(): void
    {
        $plan = $this->makePlan('P');

        $coupons = [];
        $expected = [];

        $fixture = [
            'LAUNCH20' => [['success', 3], ['pending', 5], ['failed', 4]],
            'LOYAL10' => [['succeeded', 5]],
            'BANKWIRE' => [['Approved', 4]],
            'MIXEDCASE' => [['Succeeded', 2]],
        ];

        foreach ($fixture as $label => $groups) {
            $coupons[$label] = $this->makeCoupon($label);
            $total = 0;

            foreach ($groups as [$status, $times]) {
                for ($i = 0; $i < $times; $i++) {
                    $orderId = $label . '-' . $status . '-' . $i . '-' . $this->uniqueFixtureRef();
                    $this->makePlanOrder($plan, $status, $orderId);
                    $this->redeem($coupons[$label], $orderId);
                    $total++;
                }
            }

            $expected[$coupons[$label]->id] = $total;
        }

        $ghost = $this->makeCoupon('GHOST5');
        for ($i = 0; $i < 7; $i++) {
            $this->redeem($ghost, 'NO-SUCH-ORDER-' . $i . '-' . $this->uniqueFixtureRef());
        }

        /* The ranking itself, not just its head: `arsort` would hide a wrong tie-break, so the
           counts are compared as an ordered list keyed by coupon id. */
        $ranked = OperatorPlanRankings::rankedCouponRedemptions();

        $this->assertSame($expected, $ranked, sprintf(
            "the ranking is not ordered by redemptions against real orders.\n  expected %s\n  got      %s",
            json_encode($expected),
            json_encode($ranked)
        ));

        $this->assertSame($coupons['LAUNCH20']->name, OperatorPlanRankings::popularCoupon(),
            'LAUNCH20 has the most redemptions against real orders (12, of which 9 were never '
            . 'paid) and is not the Popular Coupon.');

        $this->assertArrayNotHasKey($ghost->id, $ranked,
            'GHOST5\'s seven orphan rows are in the ranking.');

        $this->assertSame(7, OperatorPlanRankings::orphanedRedemptionCount());
    }
}
