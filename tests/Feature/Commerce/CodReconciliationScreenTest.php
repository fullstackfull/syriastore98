<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\CodCollectionService;
use App\Services\CodReconciliationReport;
use App\Support\Orders\CodCollectionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-COD-01` — THE CASH-ON-DELIVERY RECONCILIATION SCREEN: THE TOTALS, THE TENANT BOUNDARY AND
 * THE GATE.
 * =================================================================================================
 *
 * WHAT WAS MISSING, AND IT IS A MEASUREMENT AND NOT A JUDGEMENT. Before this slice every reader of
 * `cod_collection_events` in `app/` was per order — the order-detail partial, the two API doors,
 * the credit guard, the state projection. There was no aggregate and no list, so the question the
 * owner's 2026-10-24 decision records an amount and a time FOR — *is the cash I am holding the cash
 * my orders say I should be holding* — had no surface. `J57` refused exactly that shape of
 * incompleteness: *"Complete the approved collection and settlement workflow rather than declaring
 * the functionality complete through a disabled door alone."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIXTURE IS FOUR ORDERS IN FOUR DIFFERENT STATES, WITH FOUR DIFFERENT AMOUNTS
 * -------------------------------------------------------------------------------------------------
 * Every figure on the screen is a sum, so a fixture whose rows share an amount cannot tell a
 * correct sum from several wrong ones — the skill's ninth trap ("the test cannot tell the two
 * readings apart"). The amounts are deliberately distinct and non-round:
 *
 *     awaiting   no event                          250.00
 *     pending    a courier event a merchant typed  130.00   (J270: recorded, does not settle)
 *     verified   a merchant event, order Unpaid    410.00
 *     settled    a merchant event, order Paid       70.50
 *
 * so `awaiting_amount`, `pending_amount`, `verified_amount` and `settled_amount` are four numbers
 * that cannot be confused with each other or with the 860.50 total.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE WAYS THIS FILE COULD PASS FOR THE WRONG REASON, EACH CLOSED BY A NAMED CASE
 * -------------------------------------------------------------------------------------------------
 *  1. **The screen might refuse everybody**, in which case "another store's cash is absent" holds
 *     either way. Every refusal case is paired with a POSITIVE CONTROL: the same route, driven by a
 *     principal who IS admitted, landing on the reconciliation screen. `CLAUDE.md` records that a
 *     flash message cannot name which middleware answered — after translation the guard's and
 *     `PlanModuleCheck`'s refusals are the same bytes — so the discriminator is the control and not
 *     the message.
 *  2. **The states might all collapse to one.** `test_the_four_states_are_four_different_amounts`
 *     asserts each bucket separately AND that the four amounts are distinct, so a report that put
 *     every order in one bucket would fail rather than produce a plausible total.
 *  3. **The report might classify by its own SQL rather than by the shared projection.**
 *     `test_the_report_agrees_with_the_order_screens_own_state` asks
 *     `CodCollectionState::fields()` directly for each fixture order and asserts the report's
 *     `state` equals it. A second definition of settlement is the thing this slice must not add.
 */
class CodReconciliationScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/cod-reconciliation';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(Schema::hasTable(CodCollectionService::TABLE),
            'premise: the collection table exists in this run, so the report has something to '
            . 'total. Without it every figure below would be the unavailable state and the file '
            . 'would measure nothing.');
    }

    /**
     * A merchant holding `Manage Order`, with their store selected.
     *
     * IDEMPOTENT ON PURPOSE. `SecurityTestCase::grantPermission()` reuses the user's role and calls
     * `givePermission()` unconditionally, which on a second call for the SAME permission violates
     * `permission_role`'s unique index -- an exception, not a failed assertion, so the case it
     * happens in reports a database error rather than what it was measuring. Several cases here
     * need the merchant twice (once to build the fixture, once to drive the positive control), so
     * the grant is asked for only when it is not already held.
     */
    private function merchantOf(Store $store): User
    {
        $merchant = User::find($store->created_by);
        $merchant->current_store = $store->id;
        $merchant->save();

        if (! \App\Services\MerchantPermissions::allows($merchant, 'Manage Order', $store->id)) {
            $this->grantPermission($merchant, 'Manage Order');
        }

        return User::find($merchant->id);
    }

    private function codOrder(Store $store, float $amount, string $paymentStatus = 'Unpaid'): Order
    {
        return $this->makeOrder($store, [
            'payment_type' => 'cod',
            'payment_status' => $paymentStatus,
            'final_price' => $amount,
            'product_price' => $amount,
            'product_json' => '[]',
            'order_date' => now()->subDay()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * A merchant-collected event, which settles — the shape `CodSettlementWorkflowTest` calls
     * `approvedMerchantEvent`, written through the SERVICE so the four approved rules are what put
     * the row there rather than a raw insert this file invented.
     */
    private function recordMerchantCollection(Order $order, ?float $amount = null): void
    {
        $ownerId = (int) DB::table('stores')->where('id', $order->store_id)->value('created_by');

        $recorded = app(CodCollectionService::class)->record($order, [
            'collector_type' => 'merchant',
            'collector_id' => $ownerId,
            'amount' => $amount ?? (float) $order->final_price,
            'collected_at' => now()->subHours(3)->format('Y-m-d H:i:s'),
            'evidence' => 'cash receipt ' . $order->id,
            'recorded_by' => $ownerId,
            'recorded_by_type' => 'user',
        ]);

        $this->assertTrue($recorded,
            'premise: the collection was written through the service, so the row the report reads '
            . 'satisfies the owner-approved rules rather than being a raw insert this test invented. '
            . 'Refusal reason: ' . (string) app(CodCollectionService::class)->writeFailureMessage($order));
    }

    /**
     * A COURIER event entered by the merchant: recorded, and under `J270` it does NOT settle.
     *
     * Kept because it is the one shape that produces `pending_confirmation`, which is a bucket on
     * the screen. Written raw, because the service's own rule refuses a courier collection a
     * merchant typed — the report must still total the row, and that is the point of the bucket.
     */
    private function recordUnconfirmedCourierCollection(Order $order): void
    {
        $courierId = (int) DB::table('delivery_boys')->insertGetId([
            'name' => 'Courier ' . $order->id,
            'email' => 'courier-' . $order->id . '-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'created_by' => (int) DB::table('stores')->where('id', $order->store_id)->value('created_by'),
            'store_id' => $order->store_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table(CodCollectionService::TABLE)->insert([
            'order_id' => $order->id,
            'store_id' => $order->store_id,
            'collector_type' => 'courier',
            'collector_id' => $courierId,
            'amount' => (float) $order->final_price,
            'collected_at' => now()->subHours(2)->format('Y-m-d H:i:s'),
            'evidence' => 'driver handover note ' . $order->id,
            'recorded_by' => (int) DB::table('stores')->where('id', $order->store_id)->value('created_by'),
            'recorded_by_type' => 'user',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The four-state fixture.
     *
     * @return array{0: Store, 1: User, 2: array<string, Order>}
     */
    private function fourStateStore(): array
    {
        [, $store] = $this->makeTenant();
        $merchant = $this->merchantOf($store);

        $orders = [
            'awaiting' => $this->codOrder($store, 250.00),
            'pending' => $this->codOrder($store, 130.00),
            'verified' => $this->codOrder($store, 410.00),
            'settled' => $this->codOrder($store, 70.50, 'Paid'),
        ];

        $this->recordUnconfirmedCourierCollection($orders['pending']);
        $this->recordMerchantCollection($orders['verified']);
        $this->recordMerchantCollection($orders['settled']);

        return [$store, $merchant, $orders];
    }

    private function report(Store $store): array
    {
        return app(CodReconciliationReport::class)->forStore(
            $store->id,
            now()->subDays(7)->format('Y-m-d'),
            now()->format('Y-m-d'),
        );
    }

    // =============================================================================================
    //  THE TOTALS
    // =============================================================================================

    #[Test]
    public function test_the_four_states_are_four_different_amounts(): void
    {
        [$store, , ] = $this->fourStateStore();

        $totals = $this->report($store)['totals'];

        $this->assertSame(4, $totals['orders'],
            'premise: all four cash-on-delivery orders are in the window and in the report');
        $this->assertSame(860.50, $totals['orders_amount'],
            '250.00 + 130.00 + 410.00 + 70.50 — the whole of this store\'s cash-on-delivery '
            . 'exposure in the window');

        $this->assertSame(1, $totals['awaiting']);
        $this->assertSame(250.00, $totals['awaiting_amount'],
            'the parcel with no collection record. This money is not the merchant\'s yet, and it is '
            . 'the one figure a merchant must never see folded into a "collected" total.');

        $this->assertSame(1, $totals['pending']);
        $this->assertSame(130.00, $totals['pending_amount'],
            'a courier collection the merchant typed: recorded, and under `J270` not settling, so it '
            . 'is its own bucket rather than counted as verified');

        $this->assertSame(1, $totals['verified']);
        $this->assertSame(410.00, $totals['verified_amount'],
            'collected and able to settle, but the order is still Unpaid — so the money is in the '
            . 'merchant\'s hand and not in their wallet');

        $this->assertSame(1, $totals['settled']);
        $this->assertSame(70.50, $totals['settled_amount'],
            'the only figure on the screen that has reached a balance');

        $this->assertSame(
            [250.00, 130.00, 410.00, 70.50],
            [$totals['awaiting_amount'], $totals['pending_amount'], $totals['verified_amount'], $totals['settled_amount']],
            'and the four are DISTINCT, deliberately: with equal amounts a report that put every '
            . 'order in one bucket would produce a plausible-looking total and this file could not '
            . 'tell the two readings apart'
        );
    }

    #[Test]
    public function test_the_recorded_cash_is_the_sum_of_the_collection_records_and_not_of_the_orders(): void
    {
        [$store, , ] = $this->fourStateStore();

        $totals = $this->report($store)['totals'];

        $this->assertSame(610.50, $totals['recorded_amount'],
            '130.00 + 410.00 + 70.50 — the three orders that HAVE a record. The 250.00 awaiting '
            . 'collection contributes nothing, which is the difference between "what I am owed" and '
            . '"what has been handed over".');

        $this->assertSame(0.0, $totals['variance_amount'],
            'and nothing to reconcile: `CodCollectionService::refusalFor()` refuses an amount that '
            . 'does not settle the order total, so at the moment of recording the two agree by '
            . 'construction. A non-zero figure here means an order moved afterwards.');
    }

    /**
     * THE VARIANCE IS A REAL FINDING, DRIVEN BY THE THING THAT REALLY CAUSES IT.
     *
     * `Order::performProductReturn()` lowers `final_price` after the fact, so the cash on a
     * recorded collection can stop matching what the order is now worth. The screen's last figure
     * exists for that row and this case produces it the way production does — by changing the
     * ORDER after the event is written, not by writing a mismatched event, which the service
     * refuses.
     */
    #[Test]
    public function test_an_order_reduced_after_its_cash_was_recorded_shows_as_a_difference(): void
    {
        [, $store] = $this->makeTenant();
        $this->merchantOf($store);

        $order = $this->codOrder($store, 200.00);
        $this->recordMerchantCollection($order);

        /* RAW, and the model cache flushed after it: `Order` is `Cachable`, so an Eloquent read
           would serve the pre-write row and the variance would read 0.00 for the wrong reason —
           three measured false readings in this codebase. */
        DB::table('orders')->where('id', $order->id)->update(['final_price' => 188.00]);
        (new Order)->flushCache();

        $report = $this->report($store);
        $row = $report['rows'][0];

        $this->assertSame(188.00, $row['owed'], 'premise: the order total really was reduced');
        $this->assertSame(200.00, $row['recorded'], 'premise: the collection record is untouched');

        $this->assertSame(12.00, $row['variance'],
            'the merchant is holding 12.00 more cash than this order is now worth — the row to look '
            . 'at before banking a driver\'s bag. Zero here would mean the screen cannot see a '
            . 'return at all.');

        $this->assertSame(12.00, $report['totals']['variance_amount'],
            'and it reaches the total, which is the figure the screen actually shows');

        /* THE TWO TOTALS MUST COME FROM THE TWO DIFFERENT SOURCES, AND ONLY A DIVERGED ORDER CAN
           SHOW IT. `CodCollectionService::refusalFor()` refuses an event whose amount does not
           settle the order total, so in every OTHER scenario in this file `recorded` and `owed`
           are equal by construction and a report that summed the order totals into
           `recorded_amount` would read exactly right. Measured: summing `$owed` there instead of
           `$recorded` passed all fourteen cases before these two assertions existed, which is the
           "green for the wrong reason" shape this project's TDD rule exists to catch. Here the
           two figures are 12.00 apart, so each one names its own source. */
        $this->assertSame(200.00, $report['totals']['recorded_amount'],
            'the cash total is the sum of the COLLECTION RECORDS — 200.00 was handed over and the '
            . 'record of that has not changed, so this figure must not follow the order down to '
            . '188.00; it is what the merchant is holding');

        $this->assertSame(188.00, $report['totals']['orders_amount'],
            'while the order total is what the orders are worth NOW — 188.00 after the return. The '
            . 'difference between these two totals IS the variance above, so a report that read '
            . 'both from one column would show a 0.00 variance and hide the return.');
    }

    // =============================================================================================
    //  THE ONE DEFINITION
    // =============================================================================================

    /**
     * THE REPORT MUST NOT BE A SECOND DEFINITION OF SETTLEMENT.
     *
     * `CodSettlementRule::refusalForCredit()` asks five questions, three of which — authoritative
     * evidence, an evidence reference, and `J270` collector attribution — are not expressible in a
     * SQL join at all. A reconciliation screen that disagreed with the order screen about which
     * parcels are settled would be worse than no screen, so this case asks the shared projection
     * directly and requires equality.
     */
    #[Test]
    public function test_the_report_agrees_with_the_order_screens_own_state(): void
    {
        [$store, , $orders] = $this->fourStateStore();

        $rows = collect($this->report($store)['rows'])->keyBy('order_id');

        foreach ($orders as $bucket => $order) {
            $fresh = (object) (array) DB::table('orders')->where('id', $order->id)->first();
            $expected = CodCollectionState::fields($fresh);

            $this->assertArrayHasKey($order->id, $rows->all(),
                'premise: the ' . $bucket . ' order is in the report at all');

            $this->assertSame($expected['cod_collection_state'], $rows[$order->id]['state'],
                'the report\'s state for the ' . $bucket . ' order must be the shared projection\'s, '
                . 'not a second classification of its own');

            $this->assertSame($expected['cod_collection_state_label'], $rows[$order->id]['state_label'],
                'and the merchant-facing sentence is the same one the order screen shows');
        }
    }

    #[Test]
    public function test_a_non_cash_order_is_not_in_the_report_at_all(): void
    {
        [, $store] = $this->makeTenant();
        $this->merchantOf($store);

        $cod = $this->codOrder($store, 99.00);
        $card = $this->makeOrder($store, [
            'payment_type' => 'stripe',
            'payment_status' => 'Paid',
            'final_price' => 500.00,
            'product_json' => '[]',
            'order_date' => now()->subDay()->format('Y-m-d H:i:s'),
        ]);

        $report = $this->report($store);

        $this->assertSame([$cod->id], array_column($report['rows'], 'order_id'),
            'only the cash-on-delivery order. A card order has no cash to collect, and counting it '
            . 'would tell the merchant they were owed 500.00 they had already been paid.');

        $this->assertSame(99.00, $report['totals']['orders_amount'],
            'and the card order\'s 500.00 is nowhere in the totals');

        $this->assertNotNull(DB::table('orders')->where('id', $card->id)->first(),
            'premise: the card order exists, so its absence from the report is a filter and not a '
            . 'missing fixture');
    }

    // =============================================================================================
    //  THE TENANT BOUNDARY
    // =============================================================================================

    /**
     * `Order` IS NOT IN `config/tenancy.php`'s `scoped_models`, so the `store_id` predicate in the
     * report is the ONLY tenant check — the global scope adds no predicate for any principal and
     * `null_tenant => 'open'` means it would add none anyway.
     */
    #[Test]
    public function test_another_stores_cash_is_not_in_this_merchants_reconciliation(): void
    {
        [$mineStore, $merchant, ] = $this->fourStateStore();

        [, $theirStore] = $this->makeTenant();
        $this->merchantOf($theirStore);
        $theirOrder = $this->codOrder($theirStore, 999.99);
        $this->recordMerchantCollection($theirOrder);

        $report = $this->report($mineStore);

        $this->assertNotContains($theirOrder->id, array_column($report['rows'], 'order_id'),
            'another store\'s cash-on-delivery order reached this merchant\'s reconciliation');

        $this->assertSame(860.50, $report['totals']['orders_amount'],
            'and the foreign 999.99 is not in the total either — a figure, not merely a row, which '
            . 'is what a merchant would act on');

        $this->assertSame(
            1,
            (int) DB::table(CodCollectionService::TABLE)->where('store_id', $theirStore->id)->count(),
            'premise: the foreign collection really was written, so its absence above is the '
            . 'predicate working and not an empty fixture'
        );
    }

    #[Test]
    public function test_a_report_with_no_store_totals_nothing_rather_than_everything(): void
    {
        [$store, , ] = $this->fourStateStore();

        $report = app(CodReconciliationReport::class)->forStore(null);

        $this->assertSame([], $report['rows'],
            'a null store must not mean "every store". Laravel compiles `where(store_id, null)` to '
            . '`IS NULL`, so a report that passed the null through would answer with the orders '
            . 'carrying no store rather than refusing.');

        $this->assertSame(0, $report['totals']['orders']);
        $this->assertSame(0.0, $report['totals']['orders_amount']);

        $this->assertSame(4, $this->report($store)['totals']['orders'],
            'POSITIVE CONTROL: the same report with a store answers four, so the empty answer above '
            . 'is about the missing store and not about a report that never works');
    }

    // =============================================================================================
    //  THE DOOR
    // =============================================================================================

    #[Test]
    public function test_the_screen_shows_the_merchant_their_own_figures(): void
    {
        [, $merchant, ] = $this->fourStateStore();

        $response = $this->actingAs($merchant)->get(self::URI);

        $this->assertSame(200, $response->status(),
            'premise: the route exists and the merchant is admitted. A 404 would satisfy every '
            . 'absence assertion in this file.');

        $body = preg_replace('/\s+/', ' ', $response->getContent());

        $this->assertStringContainsString('Cash collection reconciliation', $body,
            'the screen rendered its own heading, so the layout handed the content through — a view '
            . 'in the `<x-app-layout>` slot shape renders perfect chrome and an EMPTY content area '
            . 'at HTTP 200');

        foreach (['250.00', '130.00', '410.00', '70.50'] as $amount) {
            $this->assertStringContainsString($amount, $body,
                'the ' . $amount . ' figure is on the page. Asserted against the RAW body with '
                . 'whitespace collapsed rather than through `strip_tags()`, which the merchant '
                . 'layout\'s inline scripts turn into an absence-inverting filter.');
        }
    }

    /**
     * REFUSED WITHOUT `Manage Order`, WITH A POSITIVE CONTROL.
     *
     * The permission is the one the RECORDING door already asks
     * (`OrderPolicy::recordCashCollection()`), and not a new name: a permission no row exists for
     * can be held by no role, which is a permanent 403 until somebody seeds it.
     */
    #[Test]
    public function test_a_colleague_without_manage_order_is_refused_and_a_permitted_one_is_not(): void
    {
        [$store, , ] = $this->fourStateStore();

        $colleague = $this->makeMerchant();
        $colleague->current_store = $store->id;
        $colleague->created_by = $store->created_by;
        $colleague->type = 'staff';
        $colleague->save();

        $refused = $this->actingAs(User::find($colleague->id))->get(self::URI);

        $this->assertSame(302, $refused->status(), 'the unpermitted colleague is redirected away');
        $this->assertStringNotContainsString(
            'Cash collection summary',
            (string) $refused->getContent(),
            'and is shown none of the figures'
        );

        $permitted = $this->actingAs($this->merchantOf($store))->get(self::URI);

        $this->assertSame(200, $permitted->status(),
            'POSITIVE CONTROL: the same route and the same store admit a principal holding `Manage '
            . 'Order`. Without this the refusal above is also what a broken route answers, and '
            . 'CLAUDE.md records that a flash message cannot tell you which middleware answered.'
        );
    }

    /**
     * `P4-F031`'S SHAPE ON A READ: AN OPERATOR WHO HAS CHOSEN NO MERCHANT.
     *
     * `getCurrentStore()` answers the literal `1` for a `super admin` with an empty
     * `current_store` — its own comment says "Default store for super admin" — so without the
     * handler's first limb the platform operator would be shown whichever tenant owns store 1 and
     * told it was a reconciliation. On a cash report that is a cross-tenant disclosure of money.
     */
    #[Test]
    public function test_an_operator_who_has_chosen_no_store_is_refused_and_a_selected_one_is_not(): void
    {
        [$store, , ] = $this->fourStateStore();

        $operator = $this->makeMerchant(['type' => 'super admin']);
        $operator->current_store = null;
        $operator->save();

        $refused = $this->actingAs(User::find($operator->id))->get(self::URI);

        $this->assertSame(302, $refused->status(),
            'the unselected operator is redirected rather than shown store 1\'s cash');
        $this->assertStringNotContainsString('Cash collection summary', (string) $refused->getContent());

        /*
         * NO PERMISSION GRANT. `MerchantPermissions::names()` answers the WILDCARD for an operator,
         * so a `super admin` already holds every permission -- `isAbleTo()` alone is what refuses
         * them in this codebase, which is why the handler's gate is operator-first. Granting one
         * here would also hit `permission_role`'s unique index through the shared role.
         */
        $operator->current_store = $store->id;
        $operator->save();

        $selected = $this->actingAs(User::find($operator->id))->get(self::URI);

        $this->assertSame(200, $selected->status(),
            'POSITIVE CONTROL and owner decision 7\'s second clause: a SELECTED operator keeps '
            . 'working. A guard that refused them as well would be a lockout dressed as a fix.');
        $this->assertStringContainsString('250.00', preg_replace('/\s+/', ' ', $selected->getContent()),
            'and sees the figures of the store they chose: 250.00 is the "still to collect" total '
            . 'of the four-state fixture, so the screen is reporting that store and not the '
            . 'fallback store 1');
    }

    // =============================================================================================
    //  THE WINDOW AND THE CAP
    // =============================================================================================

    #[Test]
    public function test_a_reversed_window_is_swapped_rather_than_answering_nothing(): void
    {
        [$store, , ] = $this->fourStateStore();

        $report = app(CodReconciliationReport::class)->forStore(
            $store->id,
            now()->format('Y-m-d'),
            now()->subDays(7)->format('Y-m-d'),
        );

        $this->assertSame(4, $report['totals']['orders'],
            '`whereBetween` with the bounds the wrong way round matches NOTHING, and an empty '
            . 'reconciliation reads as "no cash-on-delivery orders" — a false statement about '
            . 'money. Swapping is the only answer that cannot mislead.');

        $this->assertSame(now()->subDays(7)->format('Y-m-d'), $report['from'],
            'and the window it reports is the swapped one, so the screen does not claim a period it '
            . 'did not measure');
    }

    #[Test]
    public function test_an_unreadable_date_falls_back_to_the_default_window(): void
    {
        [$store, , ] = $this->fourStateStore();

        $report = app(CodReconciliationReport::class)->forStore($store->id, '+1 year', 'yesterday');

        $this->assertSame(now()->subDays(CodReconciliationReport::DEFAULT_WINDOW_DAYS)->format('Y-m-d'), $report['from'],
            '`strtotime()` would accept `+1 year` and `yesterday`; the window accepts `Y-m-d` only '
            . 'and only if it round-trips, which is the same lesson as the collection table\'s own '
            . 'COLLECTED_AT_EARLIEST constants — a parseable date is not a storable one');
        $this->assertSame(now()->format('Y-m-d'), $report['to']);

        $this->assertSame(4, $report['totals']['orders'],
            'and the default window still contains the fixture, so the fallback produces a usable '
            . 'screen rather than an error page on a read-only surface');
    }

    /**
     * PAST THE CAP THE REPORT REFUSES TO TOTAL, WHICH IS THE WHOLE POINT.
     *
     * A partial sum on a cash reconciliation is the one output this report must never produce
     * quietly: a merchant reading a total that silently omits rows banks the wrong amount. So the
     * cap answers `truncated` with EMPTY totals rather than the first 500 orders' worth.
     */
    #[Test]
    public function test_past_the_cap_nothing_is_totalled_and_the_report_says_so(): void
    {
        [, $store] = $this->makeTenant();
        $this->merchantOf($store);

        $rows = [];
        for ($i = 0; $i <= CodReconciliationReport::MAX_ORDERS; $i++) {
            $rows[] = [
                'product_order_id' => 'cap-' . $i,
                'order_date' => now()->subDay()->format('Y-m-d H:i:s'),
                'payment_type' => 'cod',
                'payment_status' => 'Unpaid',
                'final_price' => 10.00,
                'product_json' => '[]',
                'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('orders')->insert($chunk);
        }

        $this->assertSame(
            CodReconciliationReport::MAX_ORDERS + 1,
            (int) DB::table('orders')->where('store_id', $store->id)->count(),
            'premise: the store really holds one more order than the cap'
        );

        $report = $this->report($store);

        $this->assertTrue($report['truncated'],
            'the report says it could not total this window');
        $this->assertSame(0, $report['totals']['orders'],
            'and totals NOTHING. A partial total is the output that would make a merchant bank the '
            . 'wrong amount, so there is no half answer here.');
        $this->assertSame([], $report['rows']);

        $screen = $this->actingAs($this->merchantOf($store))->get(self::URI);
        $this->assertSame(200, $screen->status());
        $this->assertStringContainsString(
            'Choose a shorter period',
            preg_replace('/\s+/', ' ', $screen->getContent()),
            'and the merchant is told what to do rather than shown a smaller number'
        );
    }

    /**
     * THE UNAVAILABLE STATE IS A DIFFERENT FACT FROM AN EMPTY ONE.
     *
     * `cod_collection_events` is migrated in development and testing only, under the owner's
     * decision 3 of 2026-12-05, so on an environment without it nothing can be recorded at all. An
     * empty table there would read as "nothing has been collected", which is a different and false
     * statement about money.
     */
    #[Test]
    public function test_with_no_collection_table_the_screen_says_so_instead_of_showing_an_empty_one(): void
    {
        [, $store] = $this->makeTenant();
        $merchant = $this->merchantOf($store);
        $this->codOrder($store, 250.00);

        Schema::drop(CodCollectionService::TABLE);

        $this->assertFalse(app(CodReconciliationReport::class)->isAvailable(),
            'premise: the mechanism reads as unavailable, through the SAME switch both write doors '
            . 'ask — a read surface answering a third `Schema::hasTable()` is how three predicates '
            . 'drift apart');

        $response = $this->actingAs($merchant)->get(self::URI);
        $body = preg_replace('/\s+/', ' ', $response->getContent());

        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('is not switched on for this installation', $body,
            'the screen states the mechanism is off');
        $this->assertStringNotContainsString('Cash collection summary', $body,
            'and shows no totals at all, rather than a row of honest-looking zeros');
    }
}
