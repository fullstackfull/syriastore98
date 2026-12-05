<?php

namespace Tests\Feature\Metrics;

use App\Support\Metrics\MetricCaveat;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use App\Support\Metrics\NetFinancialReceipts;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P05-03(e) / §6 — "NOT COMPARABLE" IS NOT "DIVERGES", AND `reconcile()` NOW SAYS WHICH.
 * =================================================================================================
 *
 * WHAT P05-03(e) REPORTED, and what is left of it. The row recorded that §6's sentence "the two
 * computations agree" was FALSE for records the application itself writes: after a currency change,
 * one ordinary paid order produced a ledger row in one currency and a wallet movement in another,
 * and the reconciliation disagreed. Re-measured 2026-11-30, the mechanism it blamed is CLOSED —
 * `Api\DashboardController`'s currency handler now goes through `App\Services\StoreCurrencyChange`,
 * the same service the web screen uses, which converts the wallet and stamps its `currency_code`.
 *
 * THE DIVERGENCE IS STILL REACHABLE, BY A DIFFERENT ROUTE THAT NOTHING CAN CLOSE. The movement leg
 * is stamped in the WALLET's currency with a CONVERTED amount (`OrderFinancialService` converts
 * from the ledger row's currency to the wallet's); the status leg is stamped in
 * `store_order_financials.currency_code`, written when the order was created and never converted.
 * So an order created before a currency change and settled after it leaves the two legs
 * denominated differently — permanently, because §11 rule 3 forbids conversion inside a metric, so
 * no shared rule can reconcile them.
 *
 * WHICH IS WHY THIS CHANGE IS A LABEL AND NOT AN ARITHMETIC. §6 states the remedy in its own words:
 * "So 'NOT COMPARABLE' is not 'DIVERGES', and `reconcile()` does not yet tell the two apart. It
 * reports a per-currency difference either way, which is investigable but labels a currency
 * mismatch as a reconciliation defect." This file is that separation. **No figure changes**: the
 * reported value is still the movement record, the divergence map is still computed the same way,
 * and the underlying wallet-versus-display misalignment is still held pending an owner decision.
 * What changes is that a currency mismatch stops being reported as a ledger defect.
 *
 * NOTHING CONSUMES THIS CLASS, and that is stated rather than discovered later:
 * `NetFinancialReceipts` has no caller in `app/` (P05-02(2) / `D-N35`), so this is a correctness
 * repair to a cross-check, not a change to a merchant-visible figure.
 *
 * TWO STORES IN EVERY FIXTURE. `store_order_financials` has no model and `Order` is outside
 * `scoped_models`, so nothing adds a `store_id` predicate for anybody; a one-store fixture would
 * let a leg that forgot its tenant predicate pass every case here.
 */
final class ReconciliationSeparatesNotComparableFromDivergingTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 1;

    private const STORE_B = 2;

    private array $wallets = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([self::STORE_A => 'recon-a', self::STORE_B => 'recon-b'] as $id => $slug) {
            $owner = User::factory()->create([
                'email' => $slug . '-owner@example.test',
                'type' => 'admin',
            ]);

            DB::table('stores')->insert([
                'id' => $id, 'name' => 'Store ' . $id, 'slug' => $slug,
                'email' => $slug . '@example.test', 'theme_id' => 'stylique',
                'created_by' => $owner->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $this->wallets[$id] = DB::table('store_wallets')->insertGetId([
                'store_id' => $id, 'currency_code' => 'USD',
                'available_balance' => 0, 'pending_balance' => 0,
                'withdrawal_pending_balance' => 0, 'total_income' => 0, 'total_withdrawn' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function order(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId(array_merge([
            'product_order_id' => 'RECON-' . uniqid(),
            'product_json' => json_encode([]),
            'product_price' => 0.0, 'delivery_price' => 0.0, 'tax_price' => 0.0,
            'coupon_price' => 0.0, 'final_price' => 100.0,
            'currency_code' => 'USD',
            'payment_type' => 'cod', 'payment_status' => 'Paid',
            'store_id' => self::STORE_A,
            'order_date' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    private function ledgerRow(int $orderId, array $attributes = []): int
    {
        $storeId = (int) ($attributes['store_id'] ?? self::STORE_A);

        return DB::table('store_order_financials')->insertGetId(array_merge([
            'store_id' => $storeId,
            'wallet_id' => $this->wallets[$storeId],
            'order_id' => $orderId,
            'currency_code' => 'USD',
            'product_amount' => 100.0, 'discount_amount' => 0.0,
            'tax_amount' => 0.0, 'shipping_amount' => 0.0,
            'customer_total' => 100.0,
            'product_cost' => 40.0, 'gross_profit' => 60.0,
            'payment_status' => 'paid',
            'paid_amount' => 100.0, 'remaining_amount' => 0.0,
            'paid_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    private function movement(array $attributes = []): int
    {
        $storeId = (int) ($attributes['store_id'] ?? self::STORE_A);

        return DB::table('store_wallet_transactions')->insertGetId(array_merge([
            'store_id' => $storeId,
            'wallet_id' => $this->wallets[$storeId],
            'currency_code' => 'USD',
            'type' => 'order_paid', 'direction' => 'credit', 'amount' => 100.0,
            'balance_before' => 0.0, 'balance_after' => 100.0,
            'reference_type' => 'order', 'reference_id' => null,
            'description' => 'test', 'status' => 'completed',
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    private function reconcile(): array
    {
        return (new NetFinancialReceipts())->reconcile(
            MetricScope::store(self::STORE_A),
            MetricWindow::allTime()
        );
    }

    /** One paid order, both legs in the store's own currency. */
    private function oneConsistentPaidOrder(): void
    {
        $order = $this->order();
        $this->ledgerRow($order);
        $this->movement(['reference_id' => $order]);
    }

    public function test_the_premise_that_one_consistent_paid_order_reconciles_at_all(): void
    {
        $this->oneConsistentPaidOrder();

        $reconciliation = $this->reconcile();

        $this->assertTrue($reconciliation['agrees'], json_encode($reconciliation));
        $this->assertSame([], $reconciliation['divergence']);
        $this->assertEqualsWithDelta(100.0, $reconciliation['movement']['USD'], 0.001);
        $this->assertEqualsWithDelta(100.0, $reconciliation['status']['USD'], 0.001);
    }

    public function test_agreement_in_one_currency_is_reported_as_agreeing_and_not_merely_as_comparable(): void
    {
        $this->oneConsistentPaidOrder();

        $reconciliation = $this->reconcile();

        $this->assertTrue($reconciliation['comparable'],
            'two legs denominated in the same currency are comparable.');
        $this->assertSame(NetFinancialReceipts::STATE_AGREES, $reconciliation['state'],
            'the three-way verdict must name agreement, not merely the absence of a difference.');
    }

    /**
     * A REAL DIVERGENCE, in one currency: a movement the order records cannot account for. This is
     * the state §6 says "must fail the build, not be averaged", and the separation must not weaken
     * it — which is the direction a label-only change is most likely to break.
     */
    public function test_a_difference_within_one_currency_is_still_a_divergence(): void
    {
        $order = $this->order();
        $this->ledgerRow($order);
        $this->movement(['reference_id' => $order]);
        /* A second credit for the same order: money the ledger never recorded arriving. */
        $this->movement(['reference_id' => $order, 'amount' => 25.0, 'balance_before' => 100.0, 'balance_after' => 125.0]);

        $reconciliation = $this->reconcile();

        $this->assertFalse($reconciliation['agrees']);
        $this->assertTrue($reconciliation['comparable'],
            'both legs are in USD, so the two figures ARE comparable — and they disagree.');
        $this->assertSame(NetFinancialReceipts::STATE_DIVERGES, $reconciliation['state']);
        $this->assertEqualsWithDelta(25.0, $reconciliation['divergence']['USD'], 0.001);

        $this->assertTrue(
            (new NetFinancialReceipts())
                ->for(MetricScope::store(self::STORE_A), MetricWindow::allTime())
                ->hasCaveat(MetricCaveat::RECONCILIATION_DIVERGENCE),
            'a genuine divergence must still attach RECONCILIATION_DIVERGENCE.'
        );
    }

    /**
     * THE P05-03(e) SCENARIO, by the route that is still reachable: an order whose ledger row was
     * written before a currency change and whose wallet movement was written after it.
     *
     * The amounts are what the live writers produce — `OrderFinancialService` converts the ledger
     * row's amount into the WALLET's currency — so the two legs hold the same money under two
     * names. Nothing here is a defect in either record.
     */
    private function oneOrderStraddlingACurrencyChange(): void
    {
        $order = $this->order();
        /* Created before the change: the ledger row keeps the old currency, and nothing converts it. */
        $this->ledgerRow($order, ['currency_code' => 'USD', 'paid_amount' => 100.0]);
        /* Settled after it: the movement is stamped in the wallet's new currency, converted. */
        $this->movement(['reference_id' => $order, 'currency_code' => 'EUR', 'amount' => 90.0]);

        DB::table('store_wallets')->where('store_id', self::STORE_A)->update(['currency_code' => 'EUR']);
    }

    public function test_two_legs_in_two_currencies_are_reported_as_not_comparable_rather_than_as_a_defect(): void
    {
        $this->oneOrderStraddlingACurrencyChange();

        $reconciliation = $this->reconcile();

        $this->assertFalse($reconciliation['comparable'],
            'the movement leg is in EUR and the status leg in USD; §11 rule 3 forbids converting '
            . 'either inside a metric, so the two figures cannot be compared at all.');

        $this->assertSame(NetFinancialReceipts::STATE_NOT_COMPARABLE, $reconciliation['state'],
            'this is the state §6 asks to be told apart from a divergence: '
            . json_encode($reconciliation));

        $this->assertFalse($reconciliation['agrees'],
            'incomparable legs must never be reported as agreeing — that would claim a '
            . 'reconciliation nobody performed.');
    }

    public function test_the_currencies_of_both_legs_are_reported_so_the_mismatch_can_be_read(): void
    {
        $this->oneOrderStraddlingACurrencyChange();

        $reconciliation = $this->reconcile();

        $this->assertSame(['EUR'], $reconciliation['currencies']['movement']);
        $this->assertSame(['USD'], $reconciliation['currencies']['status']);
    }

    /**
     * THE WHOLE POINT: a currency mismatch is NOT labelled a ledger defect. §6: "it reports a
     * per-currency difference either way, which is investigable but labels a currency mismatch as a
     * reconciliation defect."
     */
    public function test_a_currency_mismatch_does_not_attach_the_reconciliation_defect_caveat(): void
    {
        $this->oneOrderStraddlingACurrencyChange();

        $result = (new NetFinancialReceipts())
            ->for(MetricScope::store(self::STORE_A), MetricWindow::allTime());

        $this->assertFalse($result->hasCaveat(MetricCaveat::RECONCILIATION_DIVERGENCE),
            'the ledger and the order records do NOT disagree here — they are denominated '
            . 'differently, which is a different fact and has its own caveat.');

        $this->assertTrue($result->hasCaveat(MetricCaveat::RECONCILIATION_NOT_COMPARABLE),
            'an incomparable cross-check must say so rather than say nothing: a figure whose '
            . 'cross-check could not run must not read like one that passed.');
    }

    /** The reported figure is still the movement record, unaveraged, in both states. */
    public function test_the_reported_figure_is_unchanged_by_the_new_label(): void
    {
        $this->oneOrderStraddlingACurrencyChange();

        $result = (new NetFinancialReceipts())
            ->for(MetricScope::store(self::STORE_A), MetricWindow::allTime());

        $this->assertEqualsWithDelta(90.0, $result->byCurrency()['EUR'], 0.001,
            'the figure must still be the movement record and must not be averaged with the '
            . 'status leg or converted.');
    }

    /** A letter-case difference is still not a currency difference (P5-R9 / FIN-SYM-3). */
    public function test_letter_case_is_not_an_incomparable_currency(): void
    {
        $order = $this->order();
        $this->ledgerRow($order);
        $this->movement(['reference_id' => $order, 'currency_code' => 'usd']);

        $reconciliation = $this->reconcile();

        $this->assertTrue($reconciliation['comparable'],
            'a spelling difference was read as two currencies: ' . json_encode($reconciliation));
        $this->assertSame(NetFinancialReceipts::STATE_AGREES, $reconciliation['state']);
    }

    /**
     * A ZERO-ONLY BUCKET ON ONE LEG IS NOT A SECOND CURRENCY. A currency whose rows net to nothing
     * carries no money, and treating it as a denomination would report a store as incomparable for
     * a bucket that says nothing — the over-disclosure that trains a reader to ignore the label.
     */
    public function test_a_currency_bucket_that_nets_to_zero_does_not_make_the_legs_incomparable(): void
    {
        $order = $this->order();
        $this->ledgerRow($order);
        $this->movement(['reference_id' => $order]);

        /* A credit and an equal debit in another currency: present in the rows, zero in the money. */
        $this->movement(['reference_id' => $order, 'currency_code' => 'EUR', 'amount' => 40.0]);
        $this->movement([
            'reference_id' => $order, 'currency_code' => 'EUR', 'amount' => 40.0,
            'direction' => 'debit', 'balance_before' => 140.0, 'balance_after' => 100.0,
        ]);

        $reconciliation = $this->reconcile();

        $this->assertTrue($reconciliation['comparable'], json_encode($reconciliation));
        $this->assertSame(NetFinancialReceipts::STATE_AGREES, $reconciliation['state']);
    }

    /** Store B's records reach none of it — the predicate, not the framework. */
    public function test_another_stores_currency_mismatch_does_not_make_this_store_incomparable(): void
    {
        $this->oneConsistentPaidOrder();

        $foreign = $this->order(['store_id' => self::STORE_B]);
        $this->ledgerRow($foreign, ['store_id' => self::STORE_B, 'currency_code' => 'SYP']);
        $this->movement(['store_id' => self::STORE_B, 'reference_id' => $foreign, 'currency_code' => 'EUR']);

        $reconciliation = $this->reconcile();

        $this->assertTrue($reconciliation['comparable'], json_encode($reconciliation));
        $this->assertSame(NetFinancialReceipts::STATE_AGREES, $reconciliation['state']);
        $this->assertSame(['USD'], $reconciliation['currencies']['movement']);
    }
}
