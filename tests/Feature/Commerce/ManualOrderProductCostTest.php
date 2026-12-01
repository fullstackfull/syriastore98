<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\Store;
use App\Models\StoreWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F029` — THE WRITER SAYS `quantity`, THE COSTING READS `qty`, SO EVERY MERCHANT-SIDE ORDER
 * REPORTS ITS FULL REVENUE AS PROFIT.
 * =================================================================================================
 *
 * `OrderFinancialService::calculateProductCost()` read the line quantity as `$item->qty` and
 * skipped any line whose quantity was `<= 0`. The three MERCHANT-side order writers key it
 * `quantity` and write no `qty` at all:
 *
 *       OrderController::store()                   the manual order screen
 *       Api\DashboardController::createOrderViaApi()  the admin Flutter app
 *       PosController::store()                     the till
 *
 * So every line of such an order contributed 0, `store_order_financials.product_cost` was written
 * as 0, and `gross_profit` became the whole of `product_amount - discount_amount` — which the
 * merchant's finance screen prints verbatim. **The STOREFRONT writer keys `qty`**, which is why the
 * asymmetry was invisible from the shop and why the one existing positive control passes:
 * `GateFActivatedSurfacesTest::test_the_stores_own_product_is_still_costed` drives a `qty` line and
 * is green. This file is its deliberate mirror, so the suite states the asymmetry instead of
 * covering half of it.
 *
 * -------------------------------------------------------------------------------------------------
 * POS IS ZEROED ONE STEP EARLIER AND BY A DIFFERENT MECHANISM, WHICH IS WHY IT IS A SEPARATE CASE
 * -------------------------------------------------------------------------------------------------
 *
 * The till's `product_json` is a JSON **object**, not a list: the session cart is keyed by product
 * id (`ProductController`'s `pos_` session cart), so `json_decode()` without `true` yields a
 * `stdClass` and `is_iterable()` is **false** — the service returns 0 before any quantity is read.
 * **A `quantity`-key fallback alone does not fix POS**, which the reviewer of this finding called
 * out and which the case below holds separately so a half-fix cannot read as a whole one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS IS AND IS NOT. IT IS A REPORT, NOT A PAYMENT.
 * -------------------------------------------------------------------------------------------------
 *
 * `product_cost` and `gross_profit` are reporting columns. The merchant's wallet credit is computed
 * from `customer_total`, not from either of them, so **nothing about when a payment is received or
 * what a customer is charged moves here** — which is what keeps this inside a lane's remit rather
 * than the independent financial reviewer's.
 *
 * AND IT IS SILENT IN TODAY'S DATA, which is worth stating so the severity is not overread:
 * `docs/GATE-F-RECONCILIATION-ITEMS.md` measured the production snapshot and **0 of 89 zero-cost
 * rows would change** even under a both-keys-tolerant recompute, because 36 of 45 products carry
 * `cost_price = 0`. The defect is real in code and starts mis-reporting profit the moment a
 * merchant enters costs.
 *
 * TWO EXISTING TESTS LOOK LIKE THEY DEPEND ON THE ZERO AND DO NOT — checked before touching the
 * service, because changing a figure two suites assert would be the expensive way to find out.
 * `FinancialSurfaceCoverageTest` writes `product_json = '[]'`, so its zero is an empty line set and
 * its comment is accurate; `GateFReconciliationReportTest::codOrder()` keys `qty`, the storefront
 * spelling, so its R3 arithmetic is untouched.
 */
final class ManualOrderProductCostTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const UNIT_COST = 30.00;

    private function walletFor(Store $store): void
    {
        StoreWallet::create([
            'store_id' => $store->id,
            'currency_code' => 'USD',
            'available_balance' => 0,
            'pending_balance' => 0,
            'total_income' => 0,
            'total_withdrawn' => 0,
        ]);
    }

    private function productIn(Store $store, float $costPrice = self::UNIT_COST): Product
    {
        return Product::forceCreate([
            'name' => 'cost-' . uniqid(),
            'slug' => 'cost-' . uniqid(),
            'product_stock' => 10,
            'track_stock' => 1,
            'variant_product' => 0,
            'price' => 100,
            'sale_price' => 100,
            'cost_price' => $costPrice,
            'stock_status' => 'in_stock',
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** Raw, because the question is what is in the table. */
    private function financialFor($orderId)
    {
        return DB::table('store_order_financials')->where('order_id', $orderId)->first();
    }

    // =============================================================================================
    //  PREMISES — each of these, unasserted, is a way this file passes for the wrong reason
    // =============================================================================================

    #[Test]
    public function test_premise_the_costing_schema_is_present(): void
    {
        $this->assertTrue(Schema::hasColumn('products', 'cost_price'),
            'PREMISE: `products.cost_price` is not declared, so every unit cost is null and every '
            . 'case below would read 0 whatever the key mismatch did.');
        $this->assertTrue(Schema::hasTable('store_order_financials'),
            'PREMISE: the P&L table is not declared, so no financial row exists to assert against.');
    }

    /**
     * A FINANCIAL ROW IS WRITTEN WITH OR WITHOUT A PRE-EXISTING WALLET — AND THE FINDING SAID
     * OTHERWISE, SO IT IS MEASURED RATHER THAN REPEATED.
     *
     * `P4-F029` asks for a premise asserting that WITHOUT a `StoreWallet` the row is absent:
     * *"`createForOrder()` throws `ModelNotFoundException` into `OrderObserver::created()`'s catch
     * and NO financial row is written at all, so a 'product_cost is 0' assertion would be
     * vacuous."* **Measured here: it is written.** `OrderFinancialService` calls
     * `StoreWalletProvisioning::ensure()`, which opens one, so there is no vacuous-zero hazard to
     * guard against.
     *
     * The case is kept pointing the other way because the hazard it describes is real IF that
     * provisioning is ever removed: every case below would then assert a zero against an absent
     * row rather than a wrong figure, and would pass. So this asserts the row EXISTS without a
     * wallet, and says plainly what to do if it ever stops.
     */
    #[Test]
    public function test_premise_a_financial_row_is_written_even_with_no_wallet_opened_first(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->productIn($store);

        $order = $this->makeOrder($store, [
            'payment_status' => 'succeeded',
            'final_price' => 300,
            'product_json' => json_encode([['product_id' => $product->id, 'quantity' => 3, 'price' => 100]]),
        ]);

        $this->assertNotNull($this->financialFor($order->id),
            'PREMISE: no financial row was written without a wallet opened first, which is what '
            . '`P4-F029` predicted and this tree refutes — `OrderFinancialService` provisions one '
            . 'through `StoreWalletProvisioning::ensure()`. If that provisioning has been removed, '
            . 'EVERY case below becomes vacuous: they would assert a zero `product_cost` against a '
            . 'row that does not exist. Give each of them an explicit wallet before trusting it.');

        $this->assertNotNull(
            StoreWallet::where('store_id', $store->id)->first(),
            'the financial row exists but no wallet was opened for the store, so the two are no '
            . 'longer provisioned together and the row references a wallet id that is not there.'
        );
    }

    #[Test]
    public function test_premise_the_fixture_product_really_carries_a_cost(): void
    {
        [, $store] = $this->makeTenant();

        $this->assertEqualsWithDelta(
            self::UNIT_COST,
            (float) Product::withoutGlobalScopes()->findOrFail($this->productIn($store)->id)->cost_price,
            0.01,
            'PREMISE: the fixture product carries no cost, so a zero `product_cost` would be '
            . 'correct and this file would prove nothing.'
        );
    }

    // =============================================================================================
    //  THE DEFECT — the merchant-side line shape
    // =============================================================================================

    #[Test]
    public function test_a_merchant_side_line_keyed_quantity_is_costed(): void
    {
        [, $store] = $this->makeTenant();
        $this->walletFor($store);
        $own = $this->productIn($store);

        $order = $this->makeOrder($store, [
            'payment_status' => 'succeeded',
            'price' => 300,
            'final_price' => 300,
            'product_price' => 300,
            /* `quantity`, which is what all three merchant-side writers emit. */
            'product_json' => json_encode([['product_id' => $own->id, 'quantity' => 3, 'price' => 100]]),
        ]);

        $financial = $this->financialFor($order->id);

        $this->assertNotNull($financial, 'no financial row was written for the order.');

        $this->assertEqualsWithDelta(90.0, (float) $financial->product_cost, 0.01,
            'P4-F029: a line keyed `quantity` — which is what `OrderController::store()`, '
            . '`createOrderViaApi()` and the till all write — was costed at 0. The service read '
            . '`$item->qty` and skipped the line as zero-quantity. 30.00 x 3 = 90.00.');

        $this->assertEqualsWithDelta(210.0, (float) $financial->gross_profit, 0.01,
            'the reported gross profit is the full revenue, because the cost it should subtract '
            . 'was zero. This is the figure the merchant finance screen prints verbatim.');
    }

    /** THE CONTROL: the storefront spelling must keep working. The fix is a tolerance, not a swap. */
    #[Test]
    public function test_the_storefront_line_keyed_qty_is_still_costed(): void
    {
        [, $store] = $this->makeTenant();
        $this->walletFor($store);
        $own = $this->productIn($store);

        $order = $this->makeOrder($store, [
            'payment_status' => 'succeeded',
            'final_price' => 300,
            'product_json' => json_encode([['product_id' => $own->id, 'qty' => 3, 'price' => 100]]),
        ]);

        $this->assertEqualsWithDelta(90.0, (float) $this->financialFor($order->id)->product_cost, 0.01,
            'the STOREFRONT spelling stopped being costed, so the fix replaced one key with the '
            . 'other instead of tolerating both. `GateFActivatedSurfacesTest` asserts this too; a '
            . 'failure here means that test is about to go red as well.');
    }

    /**
     * BOTH KEYS ON ONE LINE, because a tolerance has to decide which wins and the answer must not
     * depend on PHP's object-property order. `qty` is the established spelling and the one the
     * storefront writes, so it wins.
     */
    #[Test]
    public function test_a_line_carrying_both_keys_prefers_the_established_one(): void
    {
        [, $store] = $this->makeTenant();
        $this->walletFor($store);
        $own = $this->productIn($store);

        $order = $this->makeOrder($store, [
            'payment_status' => 'succeeded',
            'final_price' => 300,
            'product_json' => json_encode([
                ['product_id' => $own->id, 'qty' => 3, 'quantity' => 99, 'price' => 100],
            ]),
        ]);

        $this->assertEqualsWithDelta(90.0, (float) $this->financialFor($order->id)->product_cost, 0.01,
            'a line carrying BOTH keys resolved to the `quantity` value. The tolerance must prefer '
            . '`qty`, which is the established spelling and the storefront\'s; otherwise which '
            . 'figure a merchant sees depends on key order in a JSON blob.');
    }

    /** A genuinely zero or absent quantity is still skipped — the tolerance must not invent a 1. */
    #[Test]
    public function test_a_line_with_no_quantity_at_all_is_still_skipped(): void
    {
        [, $store] = $this->makeTenant();
        $this->walletFor($store);
        $own = $this->productIn($store);

        $order = $this->makeOrder($store, [
            'payment_status' => 'succeeded',
            'final_price' => 300,
            'product_json' => json_encode([
                ['product_id' => $own->id, 'price' => 100],
                ['product_id' => $own->id, 'quantity' => 0, 'price' => 100],
            ]),
        ]);

        $this->assertEqualsWithDelta(0.0, (float) $this->financialFor($order->id)->product_cost, 0.01,
            'a line with no quantity, or a zero one, was costed. The service skips those on '
            . 'purpose; a tolerance that defaults to 1 would invent cost out of a malformed line.');
    }

    // =============================================================================================
    //  THE TILL — a different cause, held separately so a half-fix cannot read as a whole one
    // =============================================================================================

    /**
     * The till's cart is keyed by product id, so its `product_json` decodes to a `stdClass` and
     * `is_iterable()` refuses it before any quantity is read. This case therefore still fails after
     * a key-tolerance-only fix, which is exactly why it is its own case.
     */
    #[Test]
    public function test_a_till_order_whose_lines_are_an_object_is_costed(): void
    {
        [, $store] = $this->makeTenant();
        $this->walletFor($store);
        $own = $this->productIn($store);

        $order = $this->makeOrder($store, [
            'payment_status' => 'succeeded',
            'final_price' => 200,
            /* An OBJECT keyed by product id, which is the shape `PosController::store()` encodes. */
            'product_json' => json_encode([
                (string) $own->id => ['product_id' => $own->id, 'quantity' => 2, 'orignal_price' => 100],
            ]),
        ]);

        $this->assertEqualsWithDelta(60.0, (float) $this->financialFor($order->id)->product_cost, 0.01,
            'P4-F029, the till half: `product_json` is a JSON OBJECT keyed by product id, so '
            . '`json_decode()` yields a stdClass and `is_iterable()` returns false — the service '
            . 'gives up before reading a single quantity. A `quantity`-key fallback does not reach '
            . 'this; the decode has to accept both shapes. 30.00 x 2 = 60.00.');
    }

    /** And an object-shaped blob must not break the cross-tenant exclusion P1-SEC-44 installed. */
    #[Test]
    public function test_an_object_shaped_blob_still_refuses_a_foreign_product(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->walletFor($storeA);
        $foreign = $this->productIn($storeB, 77.00);

        $order = $this->makeOrder($storeA, [
            'payment_status' => 'succeeded',
            'final_price' => 200,
            'product_json' => json_encode([
                (string) $foreign->id => ['product_id' => $foreign->id, 'quantity' => 2, 'orignal_price' => 100],
            ]),
        ]);

        $this->assertEqualsWithDelta(0.0, (float) $this->financialFor($order->id)->product_cost, 0.01,
            'accepting the object shape let another store\'s confidential `cost_price` into this '
            . 'store\'s P&L. P1-SEC-44 excludes a foreign line; widening the decode must not widen '
            . 'that.');
    }
}
