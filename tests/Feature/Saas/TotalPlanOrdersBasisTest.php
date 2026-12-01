<?php

namespace Tests\Feature\Saas;

use App\Models\PlanOrder;
use App\Support\Operator\OperatorPlanRankings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `ADM-001` — `Total Plan Orders`: THE BASIS, AND THE FIGURES EITHER WAY.
 * =================================================================================================
 *
 * `ADM-001`'s next action: *"give `PlanOrder::total_orders()` and `Plan::most_purchese_plan()` a
 * `payment_status` predicate or a stated basis, as the merchant metric layer already requires."*
 *
 * `most_purchese_plan()` already had one — owner decision `J48` (2026-11-29, *"Mirror `F257`"*)
 * delegated it to `OperatorPlanRankings::popularPlan()`, which carries the derivation and the
 * tripwire. `PlanOrder::total_orders()` did **not**: it was `return PlanOrder::count();`, a bare
 * row count sitting beside two cards whose basis is documented. That asymmetry is what `GAP-231`
 * recorded and what this closes.
 *
 * =================================================================================================
 *  THE FIGURES. MEASURED, BOTH WAYS, ON ONE FIXTURE — AND THE POINT IS THAT ONE OF THEM IS THE SAME
 * =================================================================================================
 *
 * `J48`'s own measurement is the warning this file was written against. On a fixture of 5 coupons
 * and 30 redemptions, narrowing `Popular Coupon` to settled purchases made the card print a
 * **different** coupon, took the leader's count from **12 to 5**, moved **all five** positions, and
 * made one coupon with **7** redemptions **disappear** because its rows named no existing order —
 * a second, larger exclusion that nothing on the screen distinguished from "unpaid".
 *
 * So this file measures `Total Plan Orders` under both rules rather than asserting the one that
 * ships. On a fixture of **9** plan orders across the eight `payment_status` spellings the
 * application writes:
 *
 *   - **BEFORE and AFTER the change: 9.** The shipped figure is unchanged, because `J48` keeps
 *     every purchase whatever its payment status and a plan purchase has no cancellation state.
 *   - **Under a settled-only basis: 4.** `success`, `succeeded`, `approved` and one more — a
 *     **56% understatement** of how many subscriptions the platform has sold, and the figure
 *     `GAP-231` would have produced had its reading survived.
 *   - **Under an `is_refund = 0` basis: 8.** One more candidate counterpart, rejected by `J48` for
 *     being the counterpart of a RETURN, which `F257` kept on purpose.
 *
 * **The change is therefore a no-op on the number and not a no-op on the product**: the basis is
 * now stated once, beside the two cards that share it, so a later narrowing has to disagree with
 * `J48` in one visible place instead of in three separate methods. The two rejected bases are
 * driven here so the size of that disagreement is on the record rather than available to be
 * rediscovered.
 *
 * AND THE SCREEN SAYS WHAT IT COUNTS, which is the other half of `ADM-001`'s ask. The disclosure
 * under the card row names all three cards and their basis in both languages; the last case pins
 * that it still names this one, because a figure whose basis lives only in a docblock is a figure
 * the operator reads as something else.
 */
final class TotalPlanOrdersBasisTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * The eight spellings the application writes into `plan_orders.payment_status`, plus one row
     * whose status is NULL.
     *
     * TAKEN FROM `PlanOrderSettledStatusCensusTest`'s classification rather than invented: that
     * census is what established there are eight and that **not one means cancelled**. A fixture
     * that used three made-up spellings could not tell a settled-only rule from the shipped one in
     * the way that matters.
     *
     * @var array<int, array{status: string, refunded: int}>
     */
    private const PURCHASES = [
        ['status' => 'success', 'refunded' => 0],
        ['status' => 'succeeded', 'refunded' => 0],
        ['status' => 'approved', 'refunded' => 0],
        ['status' => 'Approved', 'refunded' => 0],
        ['status' => 'pending', 'refunded' => 0],
        ['status' => 'rejected', 'refunded' => 0],
        ['status' => 'failed', 'refunded' => 0],
        ['status' => 'pandding', 'refunded' => 1],
        /*
         * AN EMPTY STATUS, NOT A NULL ONE -- MEASURED, and the reason is a schema fact worth
         * recording: `plan_orders.payment_status` is NOT NULL on this schema, so the engine
         * refuses a null row outright. The ninth case is therefore the empty string, which is
         * still a spelling outside the eight the application writes and which a settled-only rule
         * drops just as silently.
         */
        ['status' => '', 'refunded' => 0],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget('admin_details');
    }

    /**
     * REAL `users` AND `stores` ROWS, because `plan_orders` has foreign keys into both and the
     * suite ENFORCES them. Measured: hard-coding `user_id => 1` failed with "FOREIGN KEY
     * constraint failed" under `RefreshDatabase` on SQLite, which is the opposite of the
     * affinity-is-loose assumption -- so a fixture built on invented ids never reaches the figure
     * it is for.
     */
    private function seedPurchases(): void
    {
        $operator = $this->makePlatformAdmin();
        $merchant = $this->makeMerchant(['created_by' => $operator->id]);
        $store = $this->makeStore($merchant);

        $n = 0;

        foreach (self::PURCHASES as $purchase) {
            $n++;

            // Written through Eloquent: `PlanOrder` is `Cachable`, so a raw insert would leave the
            // model's own reads serving a pre-write result for the rest of the test.
            $order = PlanOrder::create([
                'order_id' => 'ADM001-' . $n . '-' . $this->uniqueFixtureRef(),
                'plan_name' => 'ADM-001 plan',
                'plan_id' => 1,
                'price' => 10,
                'payment_type' => 'STRIPE',
                // NOT NULL on this schema with no default, both of them -- measured by the
                // engine refusing the insert twice, once per column, rather than guessed.
                'price_currency' => 'usd',
                'txn_id' => 'ADM001-TXN-' . $n,
                'payment_status' => $purchase['status'],
                'user_id' => $merchant->id,
                'store_id' => $store->id,
            ]);

            if ($purchase['refunded'] === 1) {
                // `is_refund` is outside `$fillable`, so it is written after the create.
                $order->is_refund = 1;
                $order->save();
            }
        }
    }

    /** The settled-only basis `GAP-231` had applied, spelled as `SettledPlanOrders` resolves it. */
    private function settledOnlyCount(): int
    {
        $settled = ['success', 'succeeded', 'approved'];

        return (int) DB::table('plan_orders')
            ->get(['payment_status'])
            ->filter(fn ($row) => in_array(strtolower((string) $row->payment_status), $settled, true))
            ->count();
    }

    public function test_premise_the_fixture_carries_every_spelling_and_an_unset_one(): void
    {
        $this->seedPurchases();

        $this->assertSame(
            9,
            (int) DB::table('plan_orders')->count(),
            'premise: nine purchases were written. Every figure below is read against this fixture.'
        );

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->where('payment_status', '')->count(),
            'premise: one row has an EMPTY payment status. A settled-only rule drops it silently, '
            . 'and a fixture without one cannot tell "unpaid" from "unknown". It is empty rather '
            . 'than null because the column is NOT NULL on this schema -- measured, by the engine '
            . 'refusing the insert.'
        );

        $this->assertSame(
            1,
            (int) DB::table('plan_orders')->where('is_refund', 1)->count(),
            'premise: one purchase was refunded. `is_refund` is the second candidate counterpart '
            . 'J48 rejected, and without a refunded row the case below could not see it.'
        );
    }

    /**
     * THE SHIPPED FIGURE, and the before/after this change produces.
     */
    public function test_the_card_counts_every_purchase_whatever_its_payment_status(): void
    {
        $this->seedPurchases();

        $this->assertSame(
            9,
            (int) PlanOrder::total_orders(),
            'THE SHIPPED FIGURE MOVED. J48 keeps every purchase whatever its payment status, and a '
            . 'plan purchase has no cancellation state, so all nine count. A change here is a '
            . 'change to what the operator dashboard means.'
        );

        $this->assertSame(
            9,
            OperatorPlanRankings::totalPlanOrders(),
            'the delegate and the model method disagree, which is the drift this delegation exists '
            . 'to prevent'
        );
    }

    /**
     * THE TWO REJECTED BASES, DRIVEN — so the size of the disagreement is on the record.
     *
     * CLAUDE.md's ninth way a test passes for the wrong reason is a fixture that cannot tell two
     * readings apart. These two cases are what make the one above mean something: without them,
     * "9" is satisfied by any rule that happens to keep every fixture row.
     */
    public function test_a_settled_only_basis_would_understate_the_platforms_sales_by_more_than_half(): void
    {
        $this->seedPurchases();

        $settled = $this->settledOnlyCount();

        $this->assertSame(
            4,
            $settled,
            'the settled-only figure moved; the comparison below is against a number this fixture '
            . 'no longer produces'
        );

        $this->assertGreaterThan(
            $settled,
            (int) PlanOrder::total_orders(),
            'THE SHIPPED FIGURE IS NO LONGER BROADER THAN THE SETTLED-ONLY ONE, which means the '
            . 'narrowing J48 overruled has come back. Measured on this fixture: 9 against 4 -- a '
            . '56% understatement of how many subscriptions the platform has sold, dropping '
            . 'pending, failed, rejected and the row with no status at all.'
        );
    }

    public function test_an_is_refund_basis_would_also_differ_and_is_the_other_rejected_counterpart(): void
    {
        $this->seedPurchases();

        $notRefunded = (int) DB::table('plan_orders')->where('is_refund', '!=', 1)->count();

        $this->assertSame(
            8,
            $notRefunded,
            'the refunded-excluded figure moved; this fixture no longer separates the two readings'
        );

        $this->assertNotSame(
            $notRefunded,
            (int) PlanOrder::total_orders(),
            'THE SHIPPED FIGURE NOW AGREES WITH AN `is_refund` EXCLUSION, so one of the two bases '
            . 'J48 rejected has been applied. A refund is the counterpart of a RETURN, which F257 '
            . 'kept on purpose; excluding it would be inventing the next decision in the same '
            . 'words that commit used to refuse doing so.'
        );
    }

    /**
     * The basis is stated once, in the class the two sibling cards already read.
     */
    public function test_the_model_method_delegates_rather_than_carrying_a_second_copy_of_the_rule(): void
    {
        $source = $this->sourceWithoutComments('app/Models/PlanOrder.php');

        $this->assertStringContainsString(
            'OperatorPlanRankings::totalPlanOrders()',
            $source,
            'THE MODEL METHOD NO LONGER DELEGATES. The three cards sit beside each other on one '
            . 'screen and the whole reason `Plan::most_purchese_plan()` was delegated is that a '
            . 'rule written twice drifts. A predicate written here instead is a second copy.'
        );

        /*
         * SCOPED TO THE METHOD, NOT THE FILE. `payment_status` is legitimately in
         * `PlanOrder::$fillable`, so a file-wide absence assertion failed against correct code --
         * CLAUDE.md's "scope the search to the block too": an assertion over a whole file answers
         * "does this string exist anywhere", which is not the question.
         */
        $start = strpos($source, 'public static function total_orders(');
        $this->assertNotFalse($start, 'premise: the method is still spelled this way');
        $method = substr($source, $start, (int) strpos($source, '}', $start) - $start);

        $this->assertStringNotContainsString(
            'payment_status',
            $method,
            'A `payment_status` PREDICATE HAS BEEN WRITTEN INTO THE MODEL. That is the dimension '
            . 'F257 ruled irrelevant and J48 overruled GAP-231 for applying. If the owner has '
            . 'since decided otherwise, it belongs in OperatorPlanRankings with the decision '
            . 'quoted, not here.'
        );
    }

    /**
     * AND THE SCREEN SAYS WHAT IT COUNTS — the other half of `ADM-001`'s ask.
     *
     * Blade comments are stripped before the search. CLAUDE.md §3 records a Blade comment
     * satisfying a census it was explaining, and this view's own comment block spells the card
     * names out at length.
     */
    public function test_the_dashboard_states_this_cards_basis_on_the_screen(): void
    {
        $view = $this->sourceWithoutComments('resources/views/superadmin/dashboard.blade.php');

        $this->assertStringContainsString(
            "__('Total Plan Orders')",
            $view,
            'premise: the card is still on this screen under this label'
        );

        $this->assertMatchesRegularExpression(
            '/Total Plan Orders.{0,200}whatever its payment status/s',
            $view,
            'THE SCREEN NO LONGER SAYS WHAT THIS CARD COUNTS. `ADM-001` asks for a predicate or a '
            . 'stated basis, and J48\'s measurement is the reason the basis has to be on the '
            . 'SCREEN and not only in a docblock: on its own fixture a different rule printed a '
            . 'different leader, moved all five positions and made a coupon with seven '
            . 'redemptions vanish, with nothing on the screen distinguishing that exclusion.'
        );
    }
}
