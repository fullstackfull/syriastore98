<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderExchange;
use App\Services\Payments\Refunds\RefundDriver;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\Payments\Refunds\RefundOutcome;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J41` / `RET-003` / `RET-004` — EXCHANGES AS AUDITABLE OPERATIONS AGAINST A DELIVERED ORDER.
 *
 * The owner's ruling of 2026-12-02, verbatim:
 *
 *   *"Implement exchanges as auditable operations linked to the original delivered order. Do not
 *   reopen the delivered order. Use the actual original refundable amount and the explicitly quoted
 *   replacement price. Any difference must be collected or refunded through approved financial
 *   rails. No fabricated settlement or double inventory movement. Obtain independent financial
 *   review before integration."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT EXISTED BEFORE, AND WHY IT COULD NOT BE REUSED — one exact fact, measured by `GAP-365`
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `orders.replaced_order_id`, its UNIQUE index and `OrderReplacement::cancelAndReplace()` look like
 * an exchange. **`Order::performProductReturn()` refuses unless `delivered_status == 1`, and
 * `cancelAndReplace()` refuses when `delivered_status != 0`. No order can be both.** That column
 * serves `ORD-006` — correct an order before it ships — and merely shares a name with this problem.
 * `test_premise_the_existing_replacement_machinery_refuses_a_delivered_order` drives it, so the
 * reason this slice built a new mechanism cannot decay into an assumption.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE SIX CLAUSES OF THE RULING, AND WHICH CASE ASSERTS EACH
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   *"linked to the original delivered order"*  — `test_an_exchange_is_linked_to_the_delivered_order`
 *   *"Do not reopen the delivered order"*       — `test_the_delivered_order_is_not_reopened_or_modified_at_all`
 *   *"the actual original refundable amount"*   — `test_the_credit_is_the_entitlement_engines_own_figure`
 *                                                 and `test_an_unpaid_order_credits_nothing_because_the_engine_says_so`
 *   *"the explicitly quoted replacement price"* — `test_a_replacement_price_must_be_explicitly_quoted`
 *   *"collected or refunded through approved rails"* / *"no fabricated settlement"*
 *                                               — the four `test_*settlement*` cases
 *   *"no double inventory movement"*            — `test_the_exchange_moves_the_replacement_once_and_restocks_nothing`
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE ARITHMETIC IS NOT THIS SLICE'S, AND THE TEST IS BUILT TO MAKE THAT FALSIFIABLE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * *"Use the actual original refundable amount"* names an existing engine:
 * `RefundIntegrityService::refundEntitlementLimit()` owns the ceiling, the paid-amount bound, the
 * tax rule and the reconstruction of an order total that a line return wrote DOWN. A second
 * computation here would be a second answer to one question, and this repository's refund work
 * records what that costs.
 *
 * So the credit is asserted **against the engine's own output computed in the test**, not against a
 * literal — and separately against a literal where the fixture makes the figure unambiguous, because
 * an assertion only ever compared with the engine would pass if both were wrong in the same way.
 * `test_an_unpaid_order_credits_nothing_because_the_engine_says_so` is the discriminating case: a
 * delivered COD order with `paid_amount` 0.00 has a 200.00 line and an entitlement of **0.00**, so
 * any implementation that priced the credit off the line rather than off the engine would credit
 * 200.00 and the case says so.
 */
class J41OrderExchangeTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(
            Schema::hasTable(OrderExchange::TABLE),
            'premise: the ' . OrderExchange::TABLE . ' migration must have run'
        );
    }

    // ══════════════════════════════════════════════════════════════════════════════ FIXTURE

    /**
     * A merchant, a store whose id is nobody else's, two products, and a DELIVERED order whose
     * first line has been RETURNED through the real door.
     *
     * The figures are chosen so that no two are equal and none is zero by accident:
     *
     *   returned line   product A, 2 units at 100.00 each = 200.00
     *   second line     product B, 1 unit  at  50.00      =  50.00   (keeps the return PARTIAL)
     *   delivery         20.00
     *   tax              10.00
     *   final_price     280.00, and `store_order_financials.paid_amount` 280.00
     *
     * The second line matters and is not padding: with only one line, every unit on the order would
     * have come back and `RefundIntegrityService` would add shipping AND tax to the credit — a
     * different (and correct) answer for a different question. A partial return is the ordinary
     * exchange, so it is the fixture.
     *
     * @return array{merchant:User, store_id:int, order:Order, returned:Product, other:Product, replacement:Product}
     */
    private function delivered(array $overrides = []): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $merchant = User::find($merchant->id);
        $this->grantPermission($merchant, 'Manage Order');

        $returned = $this->product($store->id, $merchant->id, 'Returned scarf', 100, 7);
        $other = $this->product($store->id, $merchant->id, 'Untouched hat', 50, 7);
        $replacement = $this->product($store->id, $merchant->id, 'Replacement scarf', 130, 5);

        $order = new Order();
        $order->store_id = $store->id;
        $order->delivered_status = 1;
        $order->payment_type = $overrides['payment_type'] ?? 'stripe';
        $order->payment_status = $overrides['payment_status'] ?? 'Paid';
        $order->delivery_price = 20;
        $order->tax_price = 10;
        $order->final_price = 280;
        $order->product_json = json_encode([
            [
                'product_id' => $returned->id, 'variant_id' => 0, 'qty' => 2,
                'final_price' => 200, 'name' => 'Returned scarf',
                /* RETURNED THROUGH THE LINE-RETURN DOOR: `return => 1`, `qty` and `final_price`
                   LEFT ALONE. That door writes no counter and does not zero `qty` — the stock
                   clamp and `restorationPlan`'s bound are both built on that record — so a
                   predicate asking "was this line returned" must READ the flag. A fixture that
                   zeroed `qty` would be testing the other door. */
                'return' => 1,
            ],
            [
                'product_id' => $other->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 50, 'name' => 'Untouched hat',
            ],
        ]);
        $order->save();

        /*
         * THE PRESENCE OF THE TABLE IS ASSERTED, NOT BRANCHED ON. This block used to be wrapped in
         * `if (Schema::hasTable('store_order_financials'))`, written while the table had no
         * migration. GATE F closed on 2026-11-02 and
         * `database/migrations/2026_11_02_000400_create_store_order_financials_table.php` runs
         * under `RefreshDatabase`, so that condition could no longer be false -- and a dead
         * condition reads as coverage deliberately skipped: if the migration were ever reverted,
         * this fixture would silently stop writing the ledger row, the entitlement bound would
         * fall back to `orders.final_price`, and every `paid_amount` override below -- including
         * the part-paid cases this file exists to measure -- would quietly measure the wrong arm
         * while staying green. Asserting presence is the shape `GateFCoverageLedgerTest::
         * test_no_test_creates_or_branches_on_a_gate_f_money_table` permits.
         */
        $this->assertTrue(
            Schema::hasTable('store_order_financials'),
            'the GATE F ledger table is missing, so this fixture cannot set the paid-amount bound '
            . 'and every `paid_amount` override in this file would measure the '
            . '`orders.final_price` fallback arm instead. Expected '
            . 'database/migrations/2026_11_02_000400_create_store_order_financials_table.php to '
            . 'have run.'
        );

        /*
         * `updateOrInsert` AND NOT `insert`: `OrderFinancialService` already writes a ledger row
         * for a saved order, and `store_order_financials.order_id` is UNIQUE -- a first draft
         * of this fixture used `insert()` and the engine refused it. That is worth a sentence
         * because it also means the entitlement bound is LIVE for every order in this file,
         * not only for the ones this fixture writes a row for.
         */
        DB::table('store_order_financials')->updateOrInsert(['order_id' => $order->id], [
            /*
             * ONLY THE FOUR COLUMNS THIS FIXTURE IS ABOUT. `wallet_id` and `store_id` are left
             * to whatever `OrderFinancialService` wrote: `wallet_id` carries a foreign key to
             * `store_wallets`, so a fixture that set it to 0 was refused by the engine. The
             * figures the entitlement bound reads are `paid_amount` and `payment_status`.
             */
            'paid_amount' => $overrides['paid_amount'] ?? 280,
            'customer_total' => 280,
            'currency_code' => 'USD',
            /* The column is `payment_status`, an ENUM of six words, and
               `RefundIntegrityService::LEDGER_STATES_THAT_RECORD_A_PAYMENT` is the two that
               mean money arrived. Named rather than guessed: a first draft of this fixture
               wrote `payment_state` and SQLite refused it, which is the cheap half of the
               lesson -- on MySQL an unknown ENUM value would have been coerced instead. */
            'payment_status' => $overrides['payment_state'] ?? 'paid',
            'updated_at' => now(),
        ]);

        /*
         * THE MERCHANT IS SIGNED IN ON THE `web` GUARD, AND THAT IS NOT DECORATION.
         *
         * `OrderPolicy::allow()` falls through to `sameStore()`, which compares the order's
         * `store_id` with **`getCurrentStore()`** -- a helper that reads `auth()->user()`, i.e. the
         * DEFAULT guard. In a direct-call test with nobody signed in it answers null and the policy
         * refuses every merchant, which is what the first run of this file measured: 20 red cases
         * all reading `not_authorised`. Over HTTP the kernel establishes the session, so this is
         * the direct-call equivalent of a real request rather than a tightening -- the guard is
         * `web`, which IS the production default (CLAUDE.md's warning is about `actingAs` on the
         * `customers` guard, which silently makes a shopper the tenant resolver).
         *
         * The operator leg of `test_a_stranger_cannot_record_an_exchange_and_the_operator_can`
         * passes WITHOUT this, because `isPlatformAdmin()` short-circuits before `sameStore()` --
         * which is the operator-first ordering this codebase requires, visible as a behaviour
         * difference rather than as a comment.
         */
        $this->actingAs($merchant);

        return [
            'merchant' => $merchant,
            'store_id' => (int) $store->id,
            'order' => $order,
            'returned' => $returned,
            'other' => $other,
            'replacement' => $replacement,
        ];
    }

    private function product($storeId, $createdBy, string $name, $price, int $stock): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => $price,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => $stock,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => \App\Support\Commerce\BackorderPolicy::NOT_ALLOW,
            'store_id' => $storeId,
            'created_by' => $createdBy,
        ]);
    }

    private function stockOf($productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('product_stock');
    }

    /** @return object|null */
    private function exchangeRow($orderId)
    {
        return DB::table(OrderExchange::TABLE)->where('original_order_id', $orderId)->first();
    }

    /**
     * The whole `orders` row, raw.
     *
     * `Order` is `Cachable`, so an Eloquent read can serve an instance from before a write and a
     * "nothing changed" assertion would hold whether or not anything did. The row in the table is
     * the only thing that answers *"was the delivered order reopened"*.
     *
     * @return array<string, mixed>
     */
    private function rawOrder($orderId): array
    {
        return (array) DB::table('orders')->where('id', $orderId)->first();
    }

    // ══════════════════════════════════════════════════════════════════════════════ PREMISES

    /**
     * THE EXISTING REPLACEMENT MACHINERY CANNOT SERVE A DELIVERED ORDER.
     *
     * This is why a new mechanism exists at all, and it is asserted rather than cited so that the
     * day somebody widens `OrderReplacement` this file says the question has changed.
     */
    public function test_premise_the_existing_replacement_machinery_refuses_a_delivered_order(): void
    {
        $f = $this->delivered();

        $this->assertSame(
            \App\Services\OrderReplacement::REFUSED_ALREADY_DISPATCHED,
            \App\Services\OrderReplacement::eligibility($f['order']),
            'OrderReplacement now accepts a delivered order. If that is deliberate, the exchange '
            . 'mechanism and it must be reconciled rather than left as two answers.'
        );
    }

    // ══════════════════════════════════════════════════════════════════════════════ THE LINK

    public function test_an_exchange_is_linked_to_the_delivered_order(): void
    {
        $f = $this->delivered();

        [$state, $exchange, $reason] = OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'refused: ' . $reason);
        $this->assertNotNull($exchange);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertNotNull($row, 'an exchange that records nothing is not auditable');
        $this->assertSame((int) $f['order']->id, (int) $row->original_order_id);
        $this->assertSame($f['store_id'], (int) $row->store_id, 'the store must come from the ORDER');
        $this->assertSame((int) $f['returned']->id, (int) $row->product_id);
        $this->assertSame((int) $f['replacement']->id, (int) $row->replacement_product_id);
        $this->assertSame((int) $f['merchant']->id, (int) $row->created_by, 'the actor must be recorded');
    }

    /**
     * **THE DELIVERED ORDER IS NOT TOUCHED — ASSERTED COLUMN BY COLUMN, RAW.**
     *
     * *"Do not reopen the delivered order"* is the clause with the most ways to be violated by
     * accident: `delivered_status`, `final_price`, `product_json`, `replaced_order_id`,
     * `payment_status` and `updated_at` are each one careless assignment away. Comparing the WHOLE
     * row means a column this test does not know about is covered too.
     */
    public function test_the_delivered_order_is_not_reopened_or_modified_at_all(): void
    {
        $f = $this->delivered();
        $before = $this->rawOrder($f['order']->id);

        [$state, , $reason] = OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'refused: ' . $reason);

        $this->assertSame(
            $before,
            $this->rawOrder($f['order']->id),
            'the delivered order changed. Every column is compared, so the diff names which one.'
        );

        $this->assertSame(
            1,
            (int) $this->rawOrder($f['order']->id)['delivered_status'],
            'and it is still DELIVERED, which is the clause stated as a value rather than as a diff'
        );

        $this->assertSame(
            0,
            Order::withoutGlobalScopes()->where('replaced_order_id', $f['order']->id)->count(),
            'no replacement ORDER may be created: that is ORD-006\'s mechanism, it reopens nothing '
            . 'here, and a second orders row would be a second sale in every revenue figure that '
            . 'reads orders.final_price'
        );
    }

    // ══════════════════════════════════════════════════════════════════════════════ THE MONEY

    /**
     * THE CREDIT IS THE ENGINE'S FIGURE, COMPARED BOTH WAYS.
     *
     * Against the engine (so a change in the engine moves both together, which is the point) AND
     * against the literal the fixture makes unambiguous (so the two cannot be wrong in the same
     * way). The fixture's returned line is 200.00, the return is PARTIAL — the second line still
     * carries a unit — so the engine withholds shipping and tax, and 200.00 is the whole credit.
     */
    public function test_the_credit_is_the_entitlement_engines_own_figure(): void
    {
        $f = $this->delivered();

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit($f['order']);

        $this->assertSame(
            200.0,
            round((float) $entitlement['limit'], 2),
            'premise: the engine must answer 200.00 for this fixture, or the comparison below is '
            . 'against a figure this test does not understand'
        );
        $this->assertSame(
            0.0,
            round((float) $entitlement['tax'], 2),
            'premise: a PARTIAL return withholds the tax, which is why the fixture has a second line'
        );

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(200.0, round((float) $row->original_refundable, 2));
        $this->assertSame(
            round((float) $entitlement['limit'], 2),
            round((float) $row->original_refundable, 2),
            'the recorded credit must BE the engine\'s figure, not a number that happens to match it'
        );
        $this->assertSame(
            $entitlement['basis'],
            $row->entitlement_basis,
            'the engine\'s own provenance must be recorded, or a reviewer cannot tell which question '
            . 'produced the credit'
        );
        $this->assertSame($entitlement['bound'], $row->entitlement_bound);
    }

    /**
     * **THE DISCRIMINATING CASE.** A delivered, unpaid COD order: the line is still 200.00 and the
     * entitlement is 0.00, because `RefundIntegrityService` bounds the credit by
     * `store_order_financials.paid_amount` under the owner's `J39`-b (*"Clamp against what was
     * actually paid"*).
     *
     * Any implementation that priced the credit off the line, the catalogue or `final_price` would
     * record 200.00 here. Without this case, every other money assertion in this file would pass for
     * such an implementation.
     */
    public function test_an_unpaid_order_credits_nothing_because_the_engine_says_so(): void
    {
        $f = $this->delivered([
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'paid_amount' => 0,
            'payment_state' => 'unpaid',
        ]);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit($f['order']);

        $this->assertSame(
            0.0,
            round((float) $entitlement['limit'], 2),
            'premise: the engine must clamp an unpaid order to 0.00, or this case is not the '
            . 'discriminating one it claims to be'
        );

        [$state, , $reason] = OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'refused: ' . $reason);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(
            0.0,
            round((float) $row->original_refundable, 2),
            'the credit was priced off something other than the entitlement engine'
        );
        $this->assertSame(
            130.0,
            round((float) $row->difference, 2),
            'with nothing refundable the customer owes the whole quoted replacement price'
        );
        $this->assertSame(OrderExchange::DIRECTION_COLLECT, $row->direction);
    }

    /** The quoted price is the merchant's and is never defaulted from the catalogue. */
    public function test_a_replacement_price_must_be_explicitly_quoted(): void
    {
        foreach ([null, '', 'abc', [], '-5'] as $quoted) {
            $f = $this->delivered();

            [$state, $exchange, ] = OrderExchange::record($f['order'], [
                'product_id' => $f['returned']->id,
                'variant_id' => 0,
                'replacement_product_id' => $f['replacement']->id,
                'replacement_variant_id' => 0,
                'replacement_price' => $quoted,
                'units' => 2,
            ], $f['merchant']);

            $this->assertSame(
                OrderExchange::REFUSED_NO_QUOTED_PRICE,
                $state,
                'a replacement price of ' . var_export($quoted, true) . ' was accepted. The ruling '
                . 'says "the explicitly quoted replacement price", and falling back to the '
                . 'catalogue would be this code deciding which price an exchange carries — one of '
                . 'the three values J41\'s own entry called "none inferable".'
            );
            $this->assertNull($exchange);
            $this->assertNull($this->exchangeRow($f['order']->id), 'a refusal must write nothing');
            $this->assertSame(5, $this->stockOf($f['replacement']->id), 'and must move no stock');
        }
    }

    /**
     * THE CATALOGUE PRICE IS NOT USED EVEN WHEN IT IS AVAILABLE.
     *
     * The replacement product's own `price` is 130.00 in the fixture, so a case quoting 130.00 could
     * not tell "the quote was used" from "the catalogue was read". This quotes 177.00 — a figure
     * nothing else in the fixture holds — so the recorded price can only have come from the quote.
     */
    public function test_the_quoted_price_and_not_the_catalogue_price_is_recorded(): void
    {
        $f = $this->delivered();

        $this->assertSame(
            130.0,
            round((float) DB::table('products')->where('id', $f['replacement']->id)->value('price'), 2),
            'premise: the catalogue price must differ from the quote below'
        );

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '177.00',
            'units' => 2,
        ], $f['merchant']);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(177.0, round((float) $row->replacement_price, 2));
        $this->assertSame(-23.0, round((float) $row->difference, 2), '177.00 - 200.00');
        $this->assertSame(OrderExchange::DIRECTION_REFUND, $row->direction);
    }

    /** All three directions, from one fixture, so the sign convention cannot be half-right. */
    public function test_the_three_directions_follow_the_sign_of_the_difference(): void
    {
        $cases = [
            '200.00' => [0.0, OrderExchange::DIRECTION_EVEN],
            '260.00' => [60.0, OrderExchange::DIRECTION_COLLECT],
            '150.00' => [-50.0, OrderExchange::DIRECTION_REFUND],
        ];

        foreach ($cases as $quoted => [$difference, $direction]) {
            $f = $this->delivered();

            OrderExchange::record($f['order'], [
                'product_id' => $f['returned']->id,
                'variant_id' => 0,
                'replacement_product_id' => $f['replacement']->id,
                'replacement_variant_id' => 0,
                'replacement_price' => $quoted,
                'units' => 2,
            ], $f['merchant']);

            $row = $this->exchangeRow($f['order']->id);

            $this->assertSame($difference, round((float) $row->difference, 2), 'quoted ' . $quoted);
            $this->assertSame($direction, $row->direction, 'quoted ' . $quoted);
        }
    }

    // ══════════════════════════════════════════════════════════════════════════════ THE STOCK

    /**
     * **TWO MOVEMENTS, NOT FOUR.** *"No ... double inventory movement."*
     *
     * The returned unit's restock belongs to the RETURN door — `Order::product_return()`, subject to
     * `J40`'s eligibility — and the exchange must not credit it a second time. The replacement unit
     * leaves once. So across the pair there is exactly one `IN` (the return door's, which already
     * ran in the fixture's history) and one `OUT` (this one).
     */
    public function test_the_exchange_moves_the_replacement_once_and_restocks_nothing(): void
    {
        $f = $this->delivered();

        $returnedBefore = $this->stockOf($f['returned']->id);
        $replacementBefore = $this->stockOf($f['replacement']->id);

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(
            $returnedBefore,
            $this->stockOf($f['returned']->id),
            'the exchange credited the RETURNED product. That is the return door\'s movement — and '
            . 'under J40 it may be withheld by an inspection — so crediting it here is the second '
            . 'movement the ruling forbids, and it would bypass the eligibility gate as well.'
        );

        $this->assertSame(
            $replacementBefore - 2,
            $this->stockOf($f['replacement']->id),
            'the replacement units must leave exactly once: 2 ordered, 2 off the shelf'
        );
    }

    /** A replayed exchange is one exchange, and moves no second set of units. */
    public function test_a_replayed_exchange_is_refused_and_moves_nothing(): void
    {
        $f = $this->delivered();

        $payload = [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ];

        [$first] = OrderExchange::record($f['order'], $payload, $f['merchant']);
        $this->assertSame(OrderExchange::EXCHANGED, $first);

        $afterFirst = $this->stockOf($f['replacement']->id);

        [$second, $exchange, ] = OrderExchange::record($f['order'], $payload, $f['merchant']);

        $this->assertSame(OrderExchange::REFUSED_ALREADY_EXCHANGED, $second);
        $this->assertNull($exchange);
        $this->assertSame(
            1,
            DB::table(OrderExchange::TABLE)->where('original_order_id', $f['order']->id)->count(),
            'two rows for one returned line'
        );
        $this->assertSame(
            $afterFirst,
            $this->stockOf($f['replacement']->id),
            'the replay took a second set of replacement units off the shelf'
        );
    }

    /** No replacement stock, no exchange — and nothing recorded, because the goods cannot be sent. */
    public function test_an_exchange_is_refused_when_the_replacement_is_out_of_stock(): void
    {
        $f = $this->delivered();

        Product::query()->whereKey($f['replacement']->id)->update(['product_stock' => 1]);

        [$state, , ] = OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::REFUSED_REPLACEMENT_UNAVAILABLE, $state);
        $this->assertNull(
            $this->exchangeRow($f['order']->id),
            'an exchange recorded for goods that cannot be shipped is a promise the merchant cannot '
            . 'keep, and the row would carry a money difference for it'
        );
        $this->assertSame(1, $this->stockOf($f['replacement']->id), 'and the one unit stays put');
    }

    // ══════════════════════════════════════════════════════════════════════════════ SETTLEMENT

    /**
     * **NO FABRICATED SETTLEMENT.** An exchange owing money to a customer records the gateway's own
     * cause and **no reference**.
     *
     * **THIS CASE'S PREMISE WAS `[]` AND IT WAS A MEASUREMENT, NOT A DESIGN — INVERTED 2026-12-06
     * WHEN `P04-P6-05` REGISTERED THE FIRST REFUND DRIVER.** The old premise read *"the refund rail
     * must be empty, or this case is measuring a configured driver"*, which is the right instinct
     * and the wrong assertion to leave standing: it names a condition of the whole product where it
     * meant a condition of this ORDER. It is now asserted as what it is — the SET the production
     * registry holds, read from the registry itself — and the claim below is UNCHANGED and stronger
     * for it, because the fixture's order is a stripe order with **no capture reference recorded**,
     * which is the state most contract-bearing gateways' orders are still in. A driver existing is
     * not evidence that it can be called.
     *
     * **THE SENTENCE HERE NAMED A COUNT AND WENT STALE FOUR TIMES** — it read *"exactly two rails,
     * `stripe` and `braintree`"* while the array beside it held six, because every rail after the
     * second re-pointed the array and left the prose. The count is gone deliberately: the array IS
     * the statement, and `RefundIntegrityService::gatewayRequirements()` makes the same point about
     * its own note ("which is why no count of rails is written in this sentence").
     */
    public function test_a_refund_due_records_the_rails_own_reason_and_never_a_settlement(): void
    {
        $f = $this->delivered();

        $this->assertSame(
            ['stripe', 'braintree', 'mollie', 'xendit', 'authorizenet', 'midtrans', 'iyzipay'],
            app(RefundDriverRegistry::class)->paymentTypes(),
            'premise: the PRODUCTION registry has exactly these rails. If this grows, the '
            . 'gateway a new rail serves needs its own case here — and if it shrinks to [], the '
            . 'refund rail has been lost and `P04-P6-05` has regressed.'
        );

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '150.00',
            'units' => 2,
        ], $f['merchant']);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(OrderExchange::DIRECTION_REFUND, $row->direction);
        $this->assertSame(OrderExchange::SETTLEMENT_REFUND_UNAVAILABLE, $row->settlement_state);
        $this->assertSame(
            RefundDriverRegistry::NO_CAPTURE_REFERENCE,
            $row->settlement_rail,
            'the reason must be the registry\'s own cause for THIS gateway (stripe: the refund '
            . 'contract is here, the capture reference is not), so a merchant is told something '
            . 'they can act on rather than "unsupported"'
        );
        $this->assertNull(
            $row->settlement_reference,
            'a settlement reference with no provider call is a fabricated settlement'
        );
    }

    /** An even swap needs no rail at all, and must not be reported as awaiting one. */
    public function test_an_even_swap_requires_no_settlement(): void
    {
        $f = $this->delivered();

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '200.00',
            'units' => 2,
        ], $f['merchant']);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(OrderExchange::SETTLEMENT_NOT_REQUIRED, $row->settlement_state);
        $this->assertNull($row->settlement_rail);
        $this->assertNull($row->settlement_reference);
    }

    /**
     * MONEY OWED **TO** THE MERCHANT IS RECORDED AS DUE AND NOTHING IS CLAIMED COLLECTED, AND THE
     * ROW NAMES WHICHEVER RAIL REALLY EXISTS.
     *
     * **THIS CASE USED TO ASSERT THAT THERE WAS NO RAIL AT ALL, AND THAT WAS A MEASUREMENT RATHER
     * THAN A DESIGN.** Nothing first-party in this application could charge a customer for an amount
     * owed on an already-delivered order: the `PartialPayments` module's `pending_payment` checkout
     * is a VENDORED table driven by the shopper at checkout, and `cod_collection_events` records
     * cash a courier already took rather than requesting any. Whether an exchange should therefore
     * be REFUSED was raised with the owner as `J330`, and **the owner ruled on 2026-12-05 to build
     * the rail** (*"Approve option C as the product completion target"*). So
     * `App\Services\ExchangeDifferenceCollection` exists, and `settlement_rail` — whose documented
     * meaning is *"the rail that settled it, or the reason there is none"* — now names it.
     *
     * **BOTH WORLDS ARE DRIVEN, which is what makes this stronger than the single assertion it
     * replaces.** The rail is gated on its own table, and that migration is development-and-test
     * only, so an installation without it must behave exactly as this case originally measured. A
     * case asserting one of the two would leave the other free to drift — and the half that would
     * drift silently is the one where a money row tells a merchant the platform cannot do something
     * it can.
     *
     * **WHAT DID NOT CHANGE IS THE ONLY THING THAT MATTERS COMMERCIALLY:** `settlement_state` is
     * `collection_due` in both worlds and `settlement_reference` is null in both. Naming a rail is
     * not collecting anything, and the ruling says so in terms — *"Do not treat an obligation as
     * collected merely because it was recorded."*
     */
    public function test_a_collection_due_names_the_rail_that_exists_and_claims_nothing(): void
    {
        $f = $this->delivered();

        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable(\App\Services\ExchangeDifferenceCollection::TABLE),
            'premise: this half of the case is about an installation that HAS the collection rail'
        );

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '260.00',
            'units' => 2,
        ], $f['merchant']);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(OrderExchange::DIRECTION_COLLECT, $row->direction);
        $this->assertSame(OrderExchange::SETTLEMENT_COLLECTION_DUE, $row->settlement_state);
        $this->assertSame(OrderExchange::RAIL_PLATFORM_COLLECTION_REQUEST, $row->settlement_rail);
        $this->assertNull($row->settlement_reference);
        $this->assertSame(60.0, round((float) $row->difference, 2));

        /* ─────────── AND THE INSTALLATION THAT HAS NOT RUN THE MIGRATION, which must be exactly
             what this case measured before the ruling. A second exchange is needed because one
             line can only be exchanged once -- the unique index -- so this drives the other
             returned line of the same order. */
        \Illuminate\Support\Facades\Schema::drop(\App\Services\ExchangeDifferenceCollection::TABLE);

        $second = $this->delivered();

        OrderExchange::record($second['order'], [
            'product_id' => $second['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $second['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '260.00',
            'units' => 2,
        ], $second['merchant']);

        $withoutTheRail = $this->exchangeRow($second['order']->id);

        $this->assertSame(OrderExchange::DIRECTION_COLLECT, $withoutTheRail->direction);
        $this->assertSame(OrderExchange::SETTLEMENT_COLLECTION_DUE, $withoutTheRail->settlement_state);
        $this->assertSame(
            OrderExchange::RAIL_NO_PLATFORM_COLLECTION,
            $withoutTheRail->settlement_rail,
            'with no collection rail installed the row must still say so, which is what it said '
                . 'before J330 and is still true of such an installation'
        );
        $this->assertNull($withoutTheRail->settlement_reference);
    }

    /**
     * **THE RAIL IS REAL, NOT ASPIRATIONAL** — driven with a driver registered through the
     * registry's own seam, the one `GatewayRefundRailTest` uses.
     *
     * Two directions in one case, because they are the two halves of *"no fabricated settlement"*:
     * a provider that CONFIRMS produces `settled` with the provider's own reference, and a provider
     * that merely ACCEPTS produces `awaiting` with no settlement claimed. A test that drove only the
     * first would pass for an implementation that wrote `settled` for any non-error answer.
     */
    public function test_a_configured_rail_settles_only_on_the_providers_own_confirmation(): void
    {
        $f = $this->delivered();

        /* The capture reference the driver must be handed. Written as the gateway return would
           write it, so the exchange has to READ it rather than invent one. */
        DB::table(\App\Services\GatewayReference::TABLE)->insert([
            'store_id' => $f['store_id'],
            'gateway' => 'stripe',
            'reference' => 'ch_PROVIDER_CAPTURE_1',
            'order_id' => $f['order']->id,
            'capture_state' => \App\Services\GatewayReference::CONFIRMED,
            'bound_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app->bind(RefundDriverRegistry::class, fn () => new class extends RefundDriverRegistry {
            protected function drivers(): array
            {
                return ['stripe' => J41FakeStripeRefundDriver::class];
            }
        });

        J41FakeStripeRefundDriver::$answer = 'settled';
        J41FakeStripeRefundDriver::$seen = [];

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '150.00',
            'units' => 2,
        ], $f['merchant']);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(OrderExchange::SETTLEMENT_SETTLED, $row->settlement_state);
        $this->assertSame('re_PROVIDER_REFUND_1', $row->settlement_reference);
        $this->assertSame(
            'ch_PROVIDER_CAPTURE_1',
            J41FakeStripeRefundDriver::$seen['capture'] ?? null,
            'the driver must be handed the PROVIDER\'s own capture reference out of '
            . 'order_gateway_references, never an order id and never an encrypted one'
        );
        $this->assertSame(
            5000,
            J41FakeStripeRefundDriver::$seen['minor'] ?? null,
            'the difference owed is 50.00, and a refund API takes minor units'
        );

        /* The second half: ACCEPTED is not SETTLED. */
        $g = $this->delivered();
        DB::table(\App\Services\GatewayReference::TABLE)->insert([
            'store_id' => $g['store_id'],
            'gateway' => 'stripe',
            'reference' => 'ch_PROVIDER_CAPTURE_2',
            'order_id' => $g['order']->id,
            'capture_state' => \App\Services\GatewayReference::CONFIRMED,
            'bound_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        J41FakeStripeRefundDriver::$answer = 'pending';

        OrderExchange::record($g['order'], [
            'product_id' => $g['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $g['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '150.00',
            'units' => 2,
        ], $g['merchant']);

        $pendingRow = $this->exchangeRow($g['order']->id);

        $this->assertSame(
            OrderExchange::SETTLEMENT_AWAITING_PROVIDER,
            $pendingRow->settlement_state,
            'a provider that ACCEPTED a refund without confirming it has not settled it. '
            . 'RefundOutcome::PENDING is "common, and not settlement".'
        );
        $this->assertNull(
            $pendingRow->settlement_reference,
            'a pending refund has no settlement reference to record'
        );
    }

    /**
     * A CONFIGURED DRIVER WITH NO CAPTURE REFERENCE IS STILL NOT A SETTLEMENT.
     *
     * This is the measured state of all ten gateways whose refund contract is in this repository:
     * the contract is here and the capture identifier is not. A driver called with nothing to name
     * would either fail at the provider or refund the wrong charge, so it is not called at all.
     */
    public function test_a_configured_driver_is_not_called_without_a_capture_reference(): void
    {
        $f = $this->delivered();

        $this->app->bind(RefundDriverRegistry::class, fn () => new class extends RefundDriverRegistry {
            protected function drivers(): array
            {
                return ['stripe' => J41FakeStripeRefundDriver::class];
            }
        });

        J41FakeStripeRefundDriver::$answer = 'settled';
        J41FakeStripeRefundDriver::$seen = [];

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '150.00',
            'units' => 2,
        ], $f['merchant']);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame([], J41FakeStripeRefundDriver::$seen, 'the driver must not have been called');
        $this->assertSame(OrderExchange::SETTLEMENT_REFUND_UNAVAILABLE, $row->settlement_state);
        $this->assertSame(RefundDriverRegistry::NO_CAPTURE_REFERENCE, $row->settlement_rail);
        $this->assertNull($row->settlement_reference);
    }

    // ══════════════════════════════════════════════════════════════════ THE ENTITLEMENT IS A POT

    /**
     * **ONE RETURNED LINE CANNOT BE PAID TWICE — ONCE AS A REFUND AND AGAIN AS AN EXCHANGE CREDIT.**
     *
     * This case exists because the lane's own review of its own diff found the door. The refund
     * surface knows nothing about `order_exchanges`, and `RefundIntegrityService` reads neither —
     * so an exchange that credited the line's full value against a replacement, after a refund had
     * already paid that value in cash, would hand the customer the goods AND the money.
     *
     * MEASURED BEFORE THE FIX, on this fixture: a 200.00 line, a 200.00 refund recorded `Refunded`,
     * then an exchange — credit **200.00**, so the customer received 200.00 in cash and a 130.00
     * replacement for a 200.00 line. Total given back **330.00** against a 280.00 order.
     *
     * THE FIX IS A BOUND AND NOT A REFUSAL, which matters: the order's refundable entitlement is a
     * POT, and refunds and exchange credits both draw from it. So `creditAlreadyCommitted()` sums
     * both, and the exchange credits what is LEFT. An exchange after a full refund credits 0.00 and
     * is still a real operation — the customer owes the whole quoted replacement price, which is
     * exactly what they should owe when they have already been paid for the goods.
     *
     * **IT CAN ONLY EVER REDUCE A CREDIT, NEVER RAISE ONE**, which is what keeps it inside this
     * lane's authority: no refund figure moves, and no customer is paid more than before.
     *
     * **THE OTHER ORDERING IS NOT CLOSED HERE AND IS RECORDED AS `GAP-1004`.** An exchange recorded
     * FIRST does not reduce what the refund door will then pay, because that would change a refund
     * amount — reserved to the owner in this project even as a conservative tightening, the same
     * disposition `GAP-398` records for the same engine.
     */
    public function test_a_refund_already_paid_consumes_the_entitlement_an_exchange_could_credit(): void
    {
        $f = $this->delivered();

        DB::table('order_refunds')->insert([
            'order_id' => $f['order']->id,
            'store_id' => $f['store_id'],
            'refund_status' => RefundIntegrityService::STATUS_SETTLED,
            'refund_reason' => 'wrong size',
            /* THE PRODUCTION SHAPE: a JSON array of entries, which is what
               `AccountProfileController::order_refund_request()` writes and what
               `OrderRefundController::updateRefundStatus()` refuses a refund without. A bare
               numeric string -- which these fixtures used until an independent review found it --
               is a value no writer produces and the approval path rejects, so the attribution
               filter could never be exercised by it. */
            'product_refund_id' => json_encode([
                ['product_refund_id' => $f['returned']->id, 'return_price' => '200', 'quantity' => 2],
            ]),
            'product_refund_price' => '200',
            'refund_amount' => 200,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$state, , $reason] = OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'refused: ' . $reason);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(
            0.0,
            round((float) $row->original_refundable, 2),
            'the exchange credited goods a settled refund had already paid for in cash. Before the '
            . 'bound this was 200.00, so the customer got 200.00 AND a replacement for the same line.'
        );
        $this->assertSame(
            130.0,
            round((float) $row->difference, 2),
            'with the entitlement spent the customer owes the whole quoted replacement price'
        );
        $this->assertSame(OrderExchange::DIRECTION_COLLECT, $row->direction);
    }

    /** A refund that was REJECTED or is still PENDING has paid nothing and consumes nothing. */
    public function test_a_refund_that_paid_nothing_consumes_no_entitlement(): void
    {
        foreach (['Pending', 'Cancel'] as $status) {
            $f = $this->delivered();

            DB::table('order_refunds')->insert([
                'order_id' => $f['order']->id,
                'store_id' => $f['store_id'],
                'refund_status' => $status,
                'refund_reason' => 'wrong size',
                /* THE PRODUCTION SHAPE: a JSON array of entries, which is what
               `AccountProfileController::order_refund_request()` writes and what
               `OrderRefundController::updateRefundStatus()` refuses a refund without. A bare
               numeric string -- which these fixtures used until an independent review found it --
               is a value no writer produces and the approval path rejects, so the attribution
               filter could never be exercised by it. */
            'product_refund_id' => json_encode([
                ['product_refund_id' => $f['returned']->id, 'return_price' => '200', 'quantity' => 2],
            ]),
                'product_refund_price' => '200',
                'refund_amount' => 200,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            OrderExchange::record($f['order'], [
                'product_id' => $f['returned']->id,
                'variant_id' => 0,
                'replacement_product_id' => $f['replacement']->id,
                'replacement_variant_id' => 0,
                'replacement_price' => '130.00',
                'units' => 2,
            ], $f['merchant']);

            $this->assertSame(
                200.0,
                round((float) $this->exchangeRow($f['order']->id)->original_refundable, 2),
                'a refund in state ' . $status . ' has paid the customer nothing, so it must not '
                . 'reduce the credit. A bound that counted every refund row would short every '
                . 'customer whose request was refused.'
            );
        }
    }

    /**
     * **A REFUND FOR GOODS THE CUSTOMER STILL HAS MUST NOT REDUCE THE CREDIT FOR GOODS THEY
     * RETURNED.** The figure that made the first bound wrong was 150.00.
     *
     * The first form of the committed-credit bound summed EVERY paid refund on the order, and the
     * two figures it subtracted were not of the same thing: the whole-order entitlement counts only
     * RETURNED goods, while an unfiltered refund sum counts money paid for goods the customer still
     * has. MEASURED on this fixture: a 50.00 refund recorded against the untouched hat gave a
     * credit of **150.00** where 200.00 is owed for the returned scarf, and turned the difference
     * from -70.00 into -20.00 -- the customer asked for 50.00 they do not owe.
     *
     * This is the direction the double-payout fix opened, so it is driven beside it rather than
     * trusted to the same reasoning.
     */
    public function test_a_refund_for_goods_the_customer_still_has_does_not_reduce_the_credit(): void
    {
        $f = $this->delivered();

        DB::table('order_refunds')->insert([
            'order_id' => $f['order']->id,
            'store_id' => $f['store_id'],
            'refund_status' => RefundIntegrityService::STATUS_SETTLED,
            'refund_reason' => 'goodwill on the hat',
            /* THE OTHER LINE, which carries no `return` flag and no counter. */
            'product_refund_id' => json_encode([
                ['product_refund_id' => $f['other']->id, 'return_price' => '50', 'quantity' => 1],
            ]),
            'product_refund_price' => '50',
            'refund_amount' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $row = $this->exchangeRow($f['order']->id);

        $this->assertSame(
            200.0,
            round((float) $row->original_refundable, 2),
            'a refund for the UNRETURNED line reduced the credit for the returned one. Before the '
            . 'bound was made commensurable this was 150.00, so the customer was asked for 50.00 '
            . 'they do not owe.'
        );
        $this->assertSame(-70.0, round((float) $row->difference, 2));
    }

    /**
     * AN UNATTRIBUTABLE REFUND COUNTS AGAINST THE CREDIT, AND THAT ASYMMETRY IS A DECISION.
     *
     * An empty, non-numeric or multi-valued `product_refund_id` cannot be matched to a line. The
     * two ways of being wrong are not equally bad: not counting it risks paying for the same goods
     * twice, and counting it asks a customer for money they may not owe on a screen a merchant
     * reads before acting. Money leaving is the worse direction.
     */
    public function test_an_unattributable_refund_is_counted_against_the_credit(): void
    {
        foreach (['', 'not-an-id', '7,8'] as $named) {
            $f = $this->delivered();

            DB::table('order_refunds')->insert([
                'order_id' => $f['order']->id,
                'store_id' => $f['store_id'],
                'refund_status' => RefundIntegrityService::STATUS_SETTLED,
                'refund_reason' => 'unclear',
                'product_refund_id' => $named,
                'product_refund_price' => '200',
                'refund_amount' => 200,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            OrderExchange::record($f['order'], [
                'product_id' => $f['returned']->id,
                'variant_id' => 0,
                'replacement_product_id' => $f['replacement']->id,
                'replacement_variant_id' => 0,
                'replacement_price' => '130.00',
                'units' => 2,
            ], $f['merchant']);

            $this->assertSame(
                0.0,
                round((float) $this->exchangeRow($f['order']->id)->original_refundable, 2),
                'a refund whose product_refund_id is ' . var_export($named, true) . ' was ignored. '
                . 'It cannot be attributed, and the two ways of being wrong are not equally bad: '
                . 'ignoring it risks paying for the same goods twice.'
            );
        }
    }

    /**
     * A negative or junk `refund_amount` cannot raise a credit — **AND THE REASON IS NOT THE ONE
     * THIS CASE FIRST CLAIMED, which a surviving mutant refuted.**
     *
     * The first form of this case said *"each row is floored at 0.00 for exactly this reason"*.
     * Removing that per-row `max(0.0, ...)` floor leaves this case **GREEN**, so the floor is not
     * what protects the credit. What protects it is the OUTER clamp: `$credit` is
     * `min(per-line entitlement, remaining)`, and an inflated `remaining` can only ever make the
     * per-line entitlement the binding bound — which is the figure the customer is owed. The two
     * behaviours cannot disagree about `$credit`, which is why no input kills that mutant.
     *
     * The floor stays as defence in depth (it keeps `committed` itself a meaningful figure for any
     * later reader), and the survived mutant is recorded here rather than papered over with a
     * weaker mutation — CLAUDE.md's rule is to ask what input would make the two behaviours
     * disagree, and here the honest answer is that none would.
     */
    public function test_a_negative_refund_amount_cannot_raise_the_credit(): void
    {
        $f = $this->delivered();

        DB::table('order_refunds')->insert([
            'order_id' => $f['order']->id,
            'store_id' => $f['store_id'],
            'refund_status' => RefundIntegrityService::STATUS_SETTLED,
            'refund_reason' => 'bad data',
            /* THE PRODUCTION SHAPE: a JSON array of entries, which is what
               `AccountProfileController::order_refund_request()` writes and what
               `OrderRefundController::updateRefundStatus()` refuses a refund without. A bare
               numeric string -- which these fixtures used until an independent review found it --
               is a value no writer produces and the approval path rejects, so the attribution
               filter could never be exercised by it. */
            'product_refund_id' => json_encode([
                ['product_refund_id' => $f['returned']->id, 'return_price' => '200', 'quantity' => 2],
            ]),
            'product_refund_price' => '-500',
            'refund_amount' => -500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(
            200.0,
            round((float) $this->exchangeRow($f['order']->id)->original_refundable, 2),
            'a negative refund_amount raised the credit above the entitlement. The protection is '
            . 'the outer min() against the per-line entitlement, not the per-row floor -- see the '
            . 'note on this case.'
        );
    }


    /** Another store's refund row cannot reduce this store's exchange credit. */
    public function test_another_stores_refund_does_not_consume_this_orders_entitlement(): void
    {
        $f = $this->delivered();

        DB::table('order_refunds')->insert([
            'order_id' => $f['order']->id,
            'store_id' => $f['store_id'] + 991,
            'refund_status' => RefundIntegrityService::STATUS_SETTLED,
            'refund_reason' => 'wrong size',
            /* THE PRODUCTION SHAPE: a JSON array of entries, which is what
               `AccountProfileController::order_refund_request()` writes and what
               `OrderRefundController::updateRefundStatus()` refuses a refund without. A bare
               numeric string -- which these fixtures used until an independent review found it --
               is a value no writer produces and the approval path rejects, so the attribution
               filter could never be exercised by it. */
            'product_refund_id' => json_encode([
                ['product_refund_id' => $f['returned']->id, 'return_price' => '200', 'quantity' => 2],
            ]),
            'product_refund_price' => '200',
            'refund_amount' => 200,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(
            200.0,
            round((float) $this->exchangeRow($f['order']->id)->original_refundable, 2),
            'a refund row filed under another store reduced this order\'s credit, so the bound\'s '
            . 'read is not store-scoped'
        );
    }

    // ══════════════════════════════════════════════════════════════════════════════ REFUSALS

    /** An order that is not delivered has nothing to exchange, and must not be moved to delivered. */
    public function test_an_undelivered_order_cannot_be_exchanged(): void
    {
        $f = $this->delivered();
        Order::withoutGlobalScopes()->whereKey($f['order']->id)->update(['delivered_status' => 0]);
        $order = Order::withoutGlobalScopes()->find($f['order']->id);

        [$state, , ] = OrderExchange::record($order, [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::REFUSED_NOT_DELIVERED, $state);
        $this->assertSame(
            0,
            (int) $this->rawOrder($f['order']->id)['delivered_status'],
            'and the order must not have been moved to delivered to make the exchange possible'
        );
    }

    /**
     * A LINE THAT WAS NEVER RETURNED CANNOT BE EXCHANGED, AND THE PREDICATE IS A **READ**.
     *
     * The second line of the fixture carries `qty => 1` and no `return` flag. An implementation
     * that asked "is `qty` zero" instead of "is the flag set" would answer the same for both lines
     * of an order the OTHER return door had emptied, and the opposite for this one.
     */
    public function test_a_line_that_was_never_returned_cannot_be_exchanged(): void
    {
        $f = $this->delivered();

        [$state, , ] = OrderExchange::record($f['order'], [
            'product_id' => $f['other']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '60.00',
            'units' => 1,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::REFUSED_LINE_NOT_RETURNED, $state);
        $this->assertNull($this->exchangeRow($f['order']->id));
    }

    /** A product the order does not carry is refused rather than filed as junk under a tenant. */
    public function test_a_product_that_is_not_on_the_order_is_refused(): void
    {
        $f = $this->delivered();

        [$state, , ] = OrderExchange::record($f['order'], [
            'product_id' => 999001,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::REFUSED_LINE_NOT_ON_ORDER, $state);
    }

    /**
     * **ANOTHER STORE'S PRODUCT CANNOT BE THE REPLACEMENT.**
     *
     * `Product` is absent from `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()`
     * short-circuits and `Product::find($id)` reaches EVERY tenant's catalogue — the S19 stock
     * drain. The store predicate has to be written here, from the ORDER's own `store_id`, and the
     * stock assertion is read raw so a `Cachable` instance cannot hide a real decrement.
     */
    public function test_another_stores_product_cannot_be_the_replacement(): void
    {
        $f = $this->delivered();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $foreign = $this->product($strangerStore->id, $stranger->id, 'Foreign scarf', 130, 9);

        [$state, , ] = OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $foreign->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::REFUSED_REPLACEMENT_FOREIGN, $state);
        $this->assertSame(
            9,
            $this->stockOf($foreign->id),
            'another tenant\'s stock was decremented for this store\'s exchange'
        );
        $this->assertSame(
            0,
            DB::table(OrderExchange::TABLE)->count(),
            'and no row may be written naming a foreign product'
        );
    }

    /**
     * AUTHORIZATION IS ASKED, AND THE OPERATOR IS ADMITTED FIRST.
     *
     * Laratrust's `permissions_as_gates` is false and there is no super-admin bypass, so
     * `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR. `OrderPolicy::updateStatus` tests
     * `isPlatformAdmin` first, which is why this operation reuses it rather than inventing a
     * permission — an exchange against a delivered order is a change to that order's state in every
     * sense a merchant cares about, and two gates would drift.
     *
     * The refusal is keyed on the REASON (the named state), not on a status code: a gateless
     * implementation's own "not found" branch would produce a refusal too, and the two are opposite
     * facts.
     */
    public function test_a_stranger_cannot_record_an_exchange_and_the_operator_can(): void
    {
        $f = $this->delivered();

        $stranger = User::find($this->makeMerchant()->id);
        $this->makeStore($stranger);

        $payload = [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ];

        [$refused, , ] = OrderExchange::record($f['order'], $payload, $stranger);

        $this->assertSame(OrderExchange::REFUSED_NOT_AUTHORISED, $refused);
        $this->assertSame(0, DB::table(OrderExchange::TABLE)->count());
        $this->assertSame(5, $this->stockOf($f['replacement']->id));

        [$nobody, , ] = OrderExchange::record($f['order'], $payload, null);
        $this->assertSame(OrderExchange::REFUSED_NOT_AUTHORISED, $nobody);

        $operator = User::find($this->makeMerchant()->id);
        $operator->type = 'super admin';
        $operator->save();

        [$admitted, , $reason] = OrderExchange::record($f['order'], $payload, $operator);

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $admitted,
            'the platform operator was refused: ' . $reason . '. isAbleTo() alone refuses them, so '
            . 'the operator limb must be tested FIRST.'
        );
    }

    /** The exchange is attributed in the audit log, which is what "auditable" means here. */
    public function test_an_exchange_writes_an_audit_entry(): void
    {
        $f = $this->delivered();

        OrderExchange::record($f['order'], [
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $f['merchant']);

        $this->assertSame(
            1,
            DB::table('audit_logs')->where('action', 'order.exchange')->count(),
            'an operation the ruling calls "auditable" with no audit entry is a row in a table'
        );
    }
}

/**
 * A refund driver that answers whatever the test tells it to, and records what it was handed.
 *
 * Declared in this file rather than in `tests/Support` because it exists only to drive the two
 * halves of *"no fabricated settlement"*, and `RefundDriverRegistry`'s own docblock explains why the
 * class is not `final` and `drivers()` is the seam: the key/name agreement guard is the one thing
 * standing between a refund and the WRONG PROVIDER'S API, and with the map sealed no test could
 * drive it.
 */
class J41FakeStripeRefundDriver implements RefundDriver
{
    public static string $answer = 'settled';

    /** @var array<string, mixed> */
    public static array $seen = [];

    public function paymentType(): string
    {
        return 'stripe';
    }

    public function supportsPartialRefund(): bool
    {
        return true;
    }

    public function refund(
        string $captureReference,
        int $amountInMinorUnits,
        string $currencyCode,
        string $idempotencyKey
    ): RefundOutcome {
        self::$seen = [
            'capture' => $captureReference,
            'minor' => $amountInMinorUnits,
            'currency' => $currencyCode,
            'idempotency' => $idempotencyKey,
        ];

        return self::$answer === 'settled'
            ? RefundOutcome::settled('re_PROVIDER_REFUND_1', $amountInMinorUnits, $currencyCode)
            : RefundOutcome::pending('accepted, not confirmed');
    }
}
