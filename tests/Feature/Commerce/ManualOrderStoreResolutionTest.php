<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderController;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F031` AND `P4-F059` — TWO DEFECTS IN ONE HANDLER, AND THEY ARE NOT ONE DEFECT.
 * =================================================================================================
 *
 * THE CHEAPER STORY WAS CHECKED AND DOES NOT HOLD. `P4-F029`, `P4-F031` and `P4-F059` all live in
 * `OrderController::store()`, and the address-field cluster earlier today turned out to be one
 * defect wearing several row numbers — so the same question was asked here. **The answer is no:**
 * three distinct causes share one handler.
 *
 *   `P4-F029`   a key mismatch between the writer (`quantity`) and the costing (`qty`). Closed in
 *               `OrderFinancialService`, in `ManualOrderProductCostTest`. Reporting only.
 *   `P4-F031`   an operator who has chosen no store writes the order, the stock decrement and the
 *               money rows into **fallback store 1**. A tenancy defect.
 *   `P4-F059`   the handler refuses every UNTRACKED product, so on a default-configured store the
 *               manual order screen cannot be used at all. A correctness defect.
 *
 * One fixture drives all three, which is the real saving; one fix would not have closed them.
 *
 * -------------------------------------------------------------------------------------------------
 * `P4-F031` — THE FALLBACK STORE IS A LITERAL `1`
 * -------------------------------------------------------------------------------------------------
 *
 * `getCurrentStore()` answers `1` for a `super admin` whose `current_store` is empty — the literal
 * is in the helper, with the comment *"Default store for super admin"*. `store()` takes `$storeId`
 * from it and writes the order, the `order_notes` row, the stock decrement and (when `Paid`) the
 * financial rows against that id. **So an operator who has selected no merchant silently acts
 * inside whichever tenant happens to own store 1.**
 *
 * THE REMEDY THE FINDING NAMES IS A NO-OP, AND ITS OWN REVIEWER SAYS SO. `resolvedCurrentStoreId()`
 * exists in this controller and answers *"does the resolved store EXIST"* —
 * `empty($storeId) || getStoreById($storeId) === null`. For an unselected operator on any
 * deployment where store 1 exists, which is the entire finding, it returns 1 and refuses nothing.
 * The predicate that answers Owner Decision 7's question is the one
 * `StoreFinanceController::operatorHasChosenNoStore()` uses: operator **and** `current_store`
 * empty — the same `empty()` on the same column the helper branches on, so it cannot disagree with
 * the fallback.
 *
 * IT IS WRITTEN OUT HERE RATHER THAN SHARED, DELIBERATELY. `StoreFinanceController` is held by
 * another lane under re-review, so extracting its private helper would mean editing their file. The
 * duplication is two expressions and is documented at both ends; collapsing it is a tidy-up for
 * whoever holds that file next.
 *
 * THE REGRESSION SURFACE IS NAMED, because Decision 7's second clause asks for it:
 * `OrderActionPermissionCensusTest::test_the_operator_can_still_create_an_order()` posts as a
 * platform admin **with `current_store` set** and asserts the row count rises. A SELECTED operator
 * must keep working, and the case below asserts that from this side too.
 *
 * -------------------------------------------------------------------------------------------------
 * `P4-F059` — THE SCREEN REFUSES WHAT THE SHIPPED DEFAULT PRODUCES
 * -------------------------------------------------------------------------------------------------
 *
 * Both stock arms call `decrementProductStock($product, $qty, false, true)` — `requireAvailability:
 * true` — and throw when nothing was applied. **The service knows nothing about `track_stock`**: it
 * adds one predicate, `product_stock >= $qty`. So the refusal comes from the COLUMN being 0, which
 * on a default store it is for every simple product, and the merchant is told *"insufficient
 * stock"* for a product whose stock nobody is counting. A premise case below drives both directions
 * of that, because this file's first draft had the mechanism wrong.
 *
 * AND IT IS WIDER THAN "a merchant who does not track stock", which is the reviewer's correction
 * and the reason this matters: `stock_management` ships as `'off'`, and with it off the product form
 * renders neither the `track_stock` switch nor the `product_stock` field — so `ProductController`
 * writes `track_stock = 0` for **every simple product** on such a store, with no merchant decision.
 * On a default-configured store the manual order screen refuses every simple-product line.
 *
 * THE FIX IS THE SIBLING'S OWN SHAPE, NOT A NEW RULE. `Api\DashboardController::createOrderViaApi()`
 * wraps both of its decrement arms in `if ($product->track_stock == 1)`. The web writer is the only
 * one of the two that does not, so this closes a divergence rather than inventing a policy — and no
 * stock can be lost by skipping a decrement on a product whose stock is not maintained.
 *
 * WHAT IS **NOT** DONE HERE, and is an owner question rather than an omission: neither admin writer
 * honours the store's `stock_management` setting at all (the word appears zero times in both files);
 * only the storefront and payment writers do. Turning that on would change merchant-visible stock
 * behaviour, so it is raised rather than inferred.
 */
final class ManualOrderStoreResolutionTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Drive the HANDLER, as `OrderStoreOwnershipTest` does: a gate behind an aborting middleware
     *  is invisible to an HTTP test, and this handler's refusals are flashes, not statuses. */
    private function callStore(array $products, array $overrides = [])
    {
        $payload = array_merge([
            'customer_id' => $overrides['customer_id'] ?? 1,
            'products' => $products,
            'payment_type' => 'POS',
            'payment_status' => 'Paid',
            'delivery_price' => 0,
            'tax_price' => 0,
            'final_price' => array_sum(array_map(
                static fn ($line) => $line['price'] * $line['quantity'],
                $products
            )),
            'first_name' => 'Merchant',
            'last_name' => 'Tester',
            'email' => 'buyer@example.test',
            'telephone' => '0100000000',
            'address' => '1 Test Street',
            'city' => 'Damascus',
            'state' => 'Damascus',
            'country' => 'SY',
            'postcode' => '0000',
        ], $overrides);

        $request = Request::create('/order', 'POST', $payload);
        $request->setLaravelSession(app('session.store'));

        return (new OrderController())->store($request);
    }

    private function line(int $productId, int $qty, float $price = 100.0): array
    {
        return ['product_id' => $productId, 'quantity' => $qty, 'price' => $price];
    }

    private function errorFrom($response): ?string
    {
        $session = $response->getSession();

        return $session !== null && $session->has('error') ? (string) $session->get('error') : null;
    }

    private function productIn(Store $store, array $attributes = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'name' => 'p-' . uniqid(),
            'slug' => 'p-' . uniqid(),
            'track_stock' => 1,
            'stock_order_status' => 'not_allow',
            'price' => 100,
            'product_stock' => 10,
            'variant_product' => 0,
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ], $attributes));
        $product->save();

        return $product;
    }

    private function customerIn(Store $store): int
    {
        return (int) DB::table('customers')->insertGetId([
            'first_name' => 'Buyer', 'last_name' => 'One',
            'email' => 'buyer' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id, 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function orderCount(): int
    {
        return (int) DB::table('orders')->count();
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE FALLBACK IS REAL AND IT IS A LITERAL. Without this, the `P4-F031` cases below could pass
     * because the operator resolved no store at all rather than because they were refused.
     */
    #[Test]
    public function test_premise_an_unselected_operator_resolves_the_literal_store_one(): void
    {
        $operator = $this->makePlatformAdmin(['current_store' => null]);
        [, $storeOne] = $this->makeTenant();

        $this->assertSame(1, (int) $storeOne->id,
            'PREMISE: the first fixture store is not id 1, so the literal-1 fallback does not point '
            . 'at it and these cases measure something else. RefreshDatabase is expected to make '
            . 'the first insert id 1.');

        $this->actingAs($operator);

        $this->assertSame(1, (int) getCurrentStore(),
            'PREMISE: `getCurrentStore()` no longer answers the literal 1 for an operator with no '
            . 'current_store. If the helper was fixed, `P4-F031` is closed at the source and these '
            . 'cases should be re-read rather than kept.');
    }

    /**
     * THE SERVICE DOES NOT KNOW ABOUT `track_stock` AT ALL, AND MEASURING THAT CORRECTED THIS
     * FILE'S OWN ACCOUNT OF THE DEFECT.
     *
     * The first draft of this premise asserted *"the service refuses an untracked product"*. It
     * does not. With `requireAvailability: true` it adds one predicate — `product_stock >= $qty` —
     * and `track_stock` appears nowhere in `ProductStockService`. Both directions are driven below,
     * and the second is what refuted the draft: an UNTRACKED product with stock on the column is
     * decremented quite happily.
     *
     * SO THE MECHANISM OF `P4-F059` IS `product_stock = 0`, NOT `track_stock = 0` — which is the
     * reviewer's correction (a) arriving from the other end. On a default store `stock_management`
     * is off, the product form renders neither field, and `ProductController` writes BOTH columns
     * at 0; the refusal then comes from `0 >= 2` being false. `track_stock` is how the CALLER
     * decides whether to ask at all, which is exactly why the gate belongs in the writer — where
     * the API twin already puts it — and not in the service.
     */
    #[Test]
    public function test_premise_the_service_refuses_on_the_stock_column_and_ignores_track_stock(): void
    {
        [, $store] = $this->makeTenant();
        $service = app(\App\Services\ProductStockService::class);

        $atZero = $this->productIn($store, ['track_stock' => 0, 'product_stock' => 0]);

        $this->assertFalse(
            (bool) $service->decrementProductStock($atZero, 1, false, true)['applied'],
            'PREMISE: a product with ZERO stock is no longer refused under `requireAvailability`, '
            . 'so the `P4-F059` cases below measure a refusal that no longer exists.'
        );

        $withStock = $this->productIn($store, ['track_stock' => 0, 'product_stock' => 4]);

        $this->assertTrue(
            (bool) $service->decrementProductStock($withStock, 2, false, true)['applied'],
            'PREMISE: the service now refuses an UNTRACKED product even when the column has stock, '
            . 'i.e. it has learned about `track_stock`. That would make the caller-side gate this '
            . 'file asserts redundant — re-read both before changing either.'
        );
    }

    // =============================================================================================
    //  P4-F031
    // =============================================================================================

    #[Test]
    public function test_an_operator_who_chose_no_store_cannot_create_an_order(): void
    {
        $operator = $this->makePlatformAdmin(['current_store' => null]);
        [, $storeOne] = $this->makeTenant();
        $product = $this->productIn($storeOne);
        $customerId = $this->customerIn($storeOne);

        $before = $this->orderCount();

        $this->actingAs($operator);
        $response = $this->callStore([$this->line($product->id, 2)], ['customer_id' => $customerId]);

        $this->assertSame($before, $this->orderCount(), sprintf(
            "P4-F031: an operator with no store selected created an order in FALLBACK STORE 1.\n\n"
            . '`getCurrentStore()` answers the literal `1` for a `super admin` whose `current_store` '
            . 'is empty, and `store()` writes the order, the note, the stock decrement and the money '
            . "rows against it. Owner Decision 7 forbids exactly this.\n\nFlash: %s",
            var_export($this->errorFrom($response), true)
        ));

        $this->assertNotNull($this->errorFrom($response),
            'the write was refused but the operator was told nothing, so they cannot tell a refusal '
            . 'from a silent failure. The refusal must say to select a store.');
    }

    #[Test]
    public function test_an_operator_who_chose_no_store_does_not_decrement_store_ones_stock(): void
    {
        $operator = $this->makePlatformAdmin(['current_store' => null]);
        [, $storeOne] = $this->makeTenant();
        $product = $this->productIn($storeOne);
        $customerId = $this->customerIn($storeOne);

        $this->actingAs($operator);
        $this->callStore([$this->line($product->id, 2)], ['customer_id' => $customerId]);

        $this->assertSame(10, (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'P4-F031: the refused write still took store 1\'s stock. The refusal must come BEFORE '
            . 'the transaction, not inside it.');
    }

    #[Test]
    public function test_an_operator_who_chose_no_store_writes_no_financial_rows(): void
    {
        $operator = $this->makePlatformAdmin(['current_store' => null]);
        [, $storeOne] = $this->makeTenant();
        $product = $this->productIn($storeOne);
        $customerId = $this->customerIn($storeOne);

        $this->actingAs($operator);
        $this->callStore([$this->line($product->id, 2)], ['customer_id' => $customerId]);

        $this->assertSame(0, (int) DB::table('store_order_financials')->count(),
            'P4-F031: the refused write still produced a P&L row against store 1. The payload '
            . 'asserts `Paid`, which is what reaches the money tables.');
    }

    /**
     * THE REGRESSION SURFACE OWNER DECISION 7 ASKS FOR: *"preserve authorized operator behavior
     * after selecting a real store"*. A SELECTED operator must still be able to create an order.
     */
    #[Test]
    public function test_an_operator_who_selected_a_store_can_still_create_an_order(): void
    {
        [, $store] = $this->makeTenant();
        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);
        $product = $this->productIn($store);
        $customerId = $this->customerIn($store);

        $before = $this->orderCount();

        $this->actingAs($operator);
        $response = $this->callStore([$this->line($product->id, 2)], ['customer_id' => $customerId]);

        $this->assertSame($before + 1, $this->orderCount(), sprintf(
            'a SELECTED operator can no longer create an order, so the `P4-F031` fix is too wide: '
            . "it refuses the authorised case Owner Decision 7 requires to keep working.\nFlash: %s",
            var_export($this->errorFrom($response), true)
        ));
    }

    /** And an ordinary merchant, who resolves their own store and never reaches the fallback. */
    #[Test]
    public function test_a_merchant_can_still_create_an_order(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $product = $this->productIn($store);
        $customerId = $this->customerIn($store);

        $before = $this->orderCount();

        $this->actingAs($merchant->fresh());
        $response = $this->callStore([$this->line($product->id, 2)], ['customer_id' => $customerId]);

        $this->assertSame($before + 1, $this->orderCount(), sprintf(
            "the ordinary merchant path broke, which no finding asked for.\nFlash: %s",
            var_export($this->errorFrom($response), true)
        ));
    }

    // =============================================================================================
    //  P4-F059
    // =============================================================================================

    #[Test]
    public function test_an_untracked_product_can_be_ordered_from_the_manual_screen(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        /* What `ProductController` writes on a default store: `stock_management` is off, so the
           form renders neither switch and both columns land at 0. */
        $untracked = $this->productIn($store, ['track_stock' => 0, 'product_stock' => 0]);
        $customerId = $this->customerIn($store);

        $before = $this->orderCount();

        $this->actingAs($merchant->fresh());
        $response = $this->callStore([$this->line($untracked->id, 2)], ['customer_id' => $customerId]);

        $this->assertSame($before + 1, $this->orderCount(), sprintf(
            "P4-F059: the manual order screen refused an UNTRACKED product.\n\n"
            . 'Both stock arms pass `requireAvailability: true` and throw when nothing was applied, '
            . 'and the service refuses a product whose stock is not maintained — so the merchant is '
            . 'told "insufficient stock" for a product nobody is counting. `stock_management` ships '
            . "OFF, so this is EVERY simple product on a default store.\n\nFlash: %s",
            var_export($this->errorFrom($response), true)
        ));
    }

    /** The order still records the line it was given, so the fix is not "skip the product". */
    #[Test]
    public function test_the_untracked_line_is_still_recorded_on_the_order(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $untracked = $this->productIn($store, ['track_stock' => 0, 'product_stock' => 0]);
        $customerId = $this->customerIn($store);

        $this->actingAs($merchant->fresh());
        $this->callStore([$this->line($untracked->id, 2)], ['customer_id' => $customerId]);

        $order = DB::table('orders')->orderByDesc('id')->first();

        $this->assertNotNull($order, 'no order was written at all.');
        $this->assertStringContainsString((string) $untracked->id, (string) $order->product_json,
            'the order was created without the line it was asked for, so the fix dropped the '
            . 'product rather than skipping its stock.');
    }

    /** AND A TRACKED SHORTFALL IS STILL REFUSED. This is the rule the fix must not widen past. */
    #[Test]
    public function test_a_tracked_product_with_too_little_stock_is_still_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $tracked = $this->productIn($store, ['track_stock' => 1, 'product_stock' => 1]);
        $customerId = $this->customerIn($store);

        $before = $this->orderCount();

        $this->actingAs($merchant->fresh());
        $this->callStore([$this->line($tracked->id, 5)], ['customer_id' => $customerId]);

        $this->assertSame($before, $this->orderCount(),
            'a TRACKED product with insufficient stock was accepted, so the `P4-F059` fix removed '
            . 'the availability rule instead of scoping it to products that have one. '
            . '`OrderStoreOwnershipTest` asserts this too; a failure here means that suite is '
            . 'about to go red as well.');
    }

    /**
     * THE SHORTFALL CASE ABOVE PASSES FOR TWO REASONS AND ONLY ONE OF THEM IS THE GATE — so this
     * case isolates the other, and a mutation is what found that out.
     *
     * `ProductStockService` applies its availability predicate when
     * `mustNotOversell($product) || $requireAvailability`, and `mustNotOversell()` is
     * `stock_order_status === 'not_allow'` — the fixture default. So the case above would still
     * refuse the shortfall even with `requireAvailability` dropped to `false`: measured, as a
     * SURVIVING mutation of exactly that shape, which is the dangerous wrong fix for `P4-F059`
     * (let everything through instead of gating on `track_stock`, and a TRACKED product may then
     * oversell).
     *
     * With BACKORDER ALLOWED, `mustNotOversell()` is false and `requireAvailability` is the only
     * thing refusing — which is the rule this writer's own comment says it preserves
     * (*"`requireAvailability: true` preserves this writer's unconditional refusal"*), and which
     * `OrderStoreOwnershipTest::test_a_shortfall_is_refused_even_when_the_product_allows_backorder`
     * pins from the other side.
     */
    #[Test]
    public function test_a_shortfall_is_still_refused_when_the_product_allows_backorder(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $tracked = $this->productIn($store, [
            'track_stock' => 1,
            'product_stock' => 1,
            'stock_order_status' => 'allow',
        ]);
        $customerId = $this->customerIn($store);

        $before = $this->orderCount();

        $this->actingAs($merchant->fresh());
        $this->callStore([$this->line($tracked->id, 5)], ['customer_id' => $customerId]);

        $this->assertSame($before, $this->orderCount(),
            'a tracked product that ALLOWS BACKORDER was oversold from the manual screen. This is '
            . 'the only case in which `requireAvailability: true` is the thing doing the refusing — '
            . '`mustNotOversell()` covers the default `not_allow` fixture either way — so a '
            . '`P4-F059` fix that dropped the flag instead of gating on `track_stock` is caught '
            . 'HERE and nowhere else.');

        $this->assertSame(1, (int) DB::table('products')->where('id', $tracked->id)->value('product_stock'),
            'the oversell took the stock negative or to zero.');
    }

    #[Test]
    public function test_a_tracked_product_still_has_its_stock_decremented(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $tracked = $this->productIn($store, ['track_stock' => 1, 'product_stock' => 10]);
        $customerId = $this->customerIn($store);

        $this->actingAs($merchant->fresh());
        $this->callStore([$this->line($tracked->id, 3)], ['customer_id' => $customerId]);

        $this->assertSame(7, (int) DB::table('products')->where('id', $tracked->id)->value('product_stock'),
            'a TRACKED product stopped being decremented, so the fix skipped the decrement for '
            . 'everything rather than only for products whose stock is not maintained.');
    }

    /** And an untracked product's stock is NOT moved — there is nothing to move. */
    #[Test]
    public function test_an_untracked_products_stock_is_left_alone(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $untracked = $this->productIn($store, ['track_stock' => 0, 'product_stock' => 4]);
        $customerId = $this->customerIn($store);

        $this->actingAs($merchant->fresh());
        $this->callStore([$this->line($untracked->id, 2)], ['customer_id' => $customerId]);

        $this->assertSame(4, (int) DB::table('products')->where('id', $untracked->id)->value('product_stock'),
            'an UNTRACKED product\'s stock column moved. Skipping the availability rule must also '
            . 'skip the write: a column nobody maintains must not start drifting negative.');
    }
}
