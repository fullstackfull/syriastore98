<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `D-L-CAV-2` / `ANA-007`(e) — A REFUND AMOUNT IS LABELLED IN THE ORDER'S CURRENCY, NOT THE STORE'S.
 * =================================================================================================
 *
 * WHERE THIS CAME FROM, BECAUSE IT IS NOT WHERE IT WAS LOOKED FOR. `ANA-007`(e) asked for a
 * decision about the `MetricCaveat` vocabulary: route the bespoke sentences through it, or declare
 * the figures classes the single source and delete what nothing references. Measuring the premise
 * refuted both options — **17 of the 18 constants are attached to a figures class and 17 are named
 * by a test** — and left exactly ONE constant without a subject: `REFUND_AMOUNT_UNCONVERTED`,
 * whose own docblock records the schema fact that `order_refunds.refund_amount` carries no currency
 * column.
 *
 * Following that one constant to the surface it was written for is what found this. `refund_amount`
 * reaches a merchant in exactly ONE place — the JSON `OrderRefundController::updateFinalPrice()`
 * answers, which `refund_details.blade.php` writes straight into the refunded-amount cell — and it
 * was formatted with `currency_format_with_sym($amount, getCurrentStore())`: **the STORE's
 * currency, on an amount belonging to an ORDER whose own currency is loaded and in scope two lines
 * above.** So a refund on a €90 order was shown to the merchant as `$90.00`.
 *
 * THAT IS A WRONG LABEL, NOT AN UNDISCLOSED ONE, which is why the repair is a formatter and not a
 * caveat. `order_currency_format_with_sym($amount, $order->id)` already exists and already prefers
 * the order's stored `currency_symbol`/`currency_code` snapshot over the current store's setting --
 * the function this codebase wrote precisely so a completed order does not change its currency when
 * a merchant changes a setting. Nothing was invented here and no amount moves.
 *
 * NO FIGURE'S VALUE CHANGES, AND FOR A SINGLE-CURRENCY STORE NOTHING CHANGES AT ALL. Both
 * formatters read `getAdminAllSetting(null, $storeId)` for separators, decimals, symbol position
 * and spacing, and `findOrderInCurrentStore()` guarantees `$order->store_id === getCurrentStore()`,
 * so the SETTINGS are identical by construction. The only difference is which currency is named,
 * and the two differ only for an order carrying a snapshot the store's setting does not match.
 * `test_a_single_currency_store_sees_exactly_what_it_saw_before` asserts that half, so this change
 * cannot be read as a re-denomination of anybody's figures.
 *
 * WHY THE EXISTING TESTS COULD NOT SEE IT, and it is the one-sided-fixture shape rather than an
 * oversight: `RefundSettlementCarriesTheTaxTest` drives this very handler through
 * `screenWouldPost()` and takes the figure back out with
 * `preg_replace('/[^0-9.]/', '', $figure)` — the client's own arithmetic, which strips the symbol.
 * A test that reads only the digits is green on every currency symbol there is, and no fixture in
 * the suite gave an order a currency its store did not share.
 */
final class RefundAmountCarriesTheOrdersCurrencyTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The amount the handler is asked to format, chosen so no separator question is in play. */
    private const AMOUNT = 90.0;

    public function test_the_premise_that_the_refunds_table_has_no_currency_column(): void
    {
        /*
         * The whole slice rests on this: if `order_refunds` ever gains a currency column, the
         * order's snapshot stops being the only available answer and this file's reasoning has to
         * be re-done rather than merely re-run.
         */
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('order_refunds', 'currency_code'),
            'order_refunds now has a currency_code column, so a refund amount no longer has to '
            . 'borrow its currency from the order. Re-read D-L-CAV-2 before changing anything.');
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('order_refunds', 'refund_amount'),
            'order_refunds has no refund_amount column, so this file is measuring nothing.');
    }

    public function test_a_refund_is_labelled_in_the_currency_of_its_own_order(): void
    {
        [$merchant, $store] = $this->merchantWhoCanRefund();

        $this->setStoreSymbol($store, 'USD', '$');
        $order = $this->orderIn($store, 'EUR', '€');
        $refund = $this->refundFor($order);

        $body = $this->formatThrough($merchant, $order, $refund);

        $this->assertStringContainsString('€', $body,
            'the refund on a EUR order is not labelled in EUR. The order carries its own currency '
            . 'snapshot and it is loaded two lines above the formatter, so naming the store\'s '
            . 'currency instead states a figure in a currency the money was never in.');
        $this->assertStringNotContainsString('$', $body,
            'the refund on a EUR order is labelled with the STORE\'s symbol. That is the defect: '
            . 'not a missing disclosure but a wrong one, which a merchant cannot detect by reading '
            . 'the screen.');
    }

    public function test_a_single_currency_store_sees_exactly_what_it_saw_before(): void
    {
        /*
         * THE OTHER DIRECTION, AND THE ONE THAT MAKES THIS SAFE TO SHIP. For the ordinary case --
         * an order in the store's own currency -- the two formatters must agree character for
         * character, because both read the same store's settings for everything except which
         * currency is named. Asserting it against `currency_format_with_sym()` itself rather than
         * against a literal is what keeps this true when a merchant changes separators or symbol
         * position: a literal would pin today's settings instead of the equivalence.
         */
        [$merchant, $store] = $this->merchantWhoCanRefund();

        $this->setStoreSymbol($store, 'USD', '$');
        $order = $this->orderIn($store, 'USD', '$');
        $refund = $this->refundFor($order);

        $this->actingAs($merchant, 'web');
        $expected = currency_format_with_sym(self::AMOUNT, $store->id);

        $this->assertSame($expected, $this->formatThrough($merchant, $order, $refund),
            'a store whose order is in its own currency now reads something different from what '
            . 'the previous formatter produced, so this change is a re-denomination rather than a '
            . 'corrected label.');
    }

    public function test_an_order_with_no_currency_snapshot_falls_back_to_the_store(): void
    {
        /*
         * The old rows. `order_currency_format_with_sym()` has an explicit branch for an order
         * carrying neither `currency_symbol` nor `currency_code`, and it returns to the store's
         * setting -- which is the only answer available and is what the handler did for every
         * order before this change. Asserted so the repair cannot be read as having made those
         * rows worse.
         */
        [$merchant, $store] = $this->merchantWhoCanRefund();

        $this->setStoreSymbol($store, 'USD', '$');
        $order = $this->orderIn($store, null, null);
        $refund = $this->refundFor($order);

        $this->actingAs($merchant, 'web');

        $this->assertSame(
            currency_format_with_sym(self::AMOUNT, $store->id),
            $this->formatThrough($merchant, $order, $refund),
            'an order with no currency snapshot no longer falls back to the store\'s setting, so '
            . 'rows written before currency recording lost the only label they can have.'
        );
    }

    public function test_the_handler_still_refuses_a_principal_who_may_not_manage_refunds(): void
    {
        /*
         * The gate is not this slice's subject and is asserted anyway, because the change is inside
         * the handler and a formatter edit that moved a line past `canManageRefunds()` would be
         * invisible to every case above -- all three sign in as a merchant who holds the
         * permission. Keyed on the REASON rather than on a status: a 403 from the gate and a 404
         * from a missing row are different facts.
         */
        [, $store] = $this->merchantWhoCanRefund();

        $order = $this->orderIn($store, 'EUR', '€');
        $refund = $this->refundFor($order);

        [$stranger] = $this->makeTenant();
        $stranger->current_store = $store->id;
        $stranger->save();
        Cache::forget('admin_details');

        $this->actingAs(User::find($stranger->id), 'web');

        $response = (new OrderRefundController())->updateFinalPrice(
            Request::create('/', 'POST', ['finalPrice' => self::AMOUNT, 'refundId' => $refund->id]),
            $order->id
        );

        $this->assertSame(403, $response->getStatusCode(),
            'a merchant without `Manage Order Refund Request` reached the refund formatter.');
        $this->assertStringNotContainsString('€', (string) $response->getContent(),
            'the refusal carried a formatted amount, so the refused principal learned the figure.');
    }

    // ------------------------------------------------------------------------------- fixtures

    /** @return array{0: User, 1: Store} */
    private function merchantWhoCanRefund(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->save();

        Cache::forget('admin_details');

        return [User::find($merchant->id), $store];
    }

    /**
     * The store's own currency setting, written through the model so no `Cachable` read is stale.
     *
     * `getAdminAllSetting()` memoises, so the cache is cleared here rather than hoped about: a
     * setting written after the first read in the same request is otherwise invisible.
     */
    private function setStoreSymbol(Store $store, string $code, string $symbol): void
    {
        foreach ([
            'defult_currancy' => $code,
            'defult_currancy_symbol' => $symbol,
            'site_currency_symbol_name' => 'symbol',
            'site_currency_symbol_position' => 'pre',
        ] as $name => $value) {
            Setting::updateOrCreate(
                ['name' => $name, 'store_id' => $store->id],
                ['value' => $value, 'created_by' => $store->created_by ?? 1]
            );
        }

        Cache::flush();
    }

    /**
     * An order, then its currency snapshot written RAW.
     *
     * `Order::booted()`'s `creating` hook stamps the store's code whenever `currency_code` is
     * `empty()`, so a fixture cannot choose one through the model -- and the no-snapshot case
     * cannot be created through it at all. `Order` is `Cachable`, so the raw write is followed by
     * `flushCache()` and then by a premise assertion off the raw table: without the flush every
     * Eloquent read, route-model binding included, serves the pre-write row for the rest of the
     * test and the case passes for the wrong reason.
     */
    private function orderIn(Store $store, ?string $code, ?string $symbol): Order
    {
        /*
         * THE ORDER'S ID MUST NOT EQUAL ITS STORE'S, AND A MUTATION IS WHY THIS IS HERE.
         *
         * `order_currency_format_with_sym($amount, $order->store_id)` -- the plausible wrong fix,
         * passing the store id to a formatter that takes an ORDER id -- SURVIVED the first version
         * of this file, because the first order in a one-store fixture has id 1 and the store has
         * id 1, so `Order::find($order->store_id)` found the right order by coincidence. Burning
         * ids until the two differ is what makes the case able to tell the two apart; the premise
         * below asserts it rather than trusting the count.
         *
         * AND THE FIRST VERSION OF THIS LOOP SKIPPED EXACTLY THE COLLIDING CASE. It was guarded by
         * `Order::max('id') !== null`, which is true for every table EXCEPT an empty one -- and an
         * empty table is the only state in which the next order takes id 1 and collides with the
         * first store. The guard switched the padding off in the one case it exists for, so all
         * four behavioural cases failed on the premise. `(int) null` is 0, so no guard is needed:
         * the next id is `max + 1` whether or not a row exists.
         */
        $padded = 0;

        while (((int) Order::max('id')) + 1 <= (int) $store->id) {
            $this->assertLessThan(100, ++$padded,
                'the padding loop is not advancing the order id, so it would never terminate.');

            Order::create([
                'product_order_id' => 'PAD-' . strtoupper($this->uniqueFixtureRef()),
                'order_date' => now()->subDay(),
                'customer_id' => 0,
                'product_json' => json_encode([]),
                'product_price' => 0, 'coupon_price' => 0, 'delivery_price' => 0, 'tax_price' => 0,
                'final_price' => 0,
                'payment_type' => 'cod', 'payment_status' => 'Paid', 'delivered_status' => 1,
                'store_id' => $store->id,
                'created_by' => $store->created_by,
            ]);
        }

        $order = Order::create([
            'product_order_id' => 'REF-' . strtoupper($this->uniqueFixtureRef()),
            'order_date' => now()->subDay(),
            'customer_id' => 0,
            'product_json' => json_encode([]),
            'product_price' => self::AMOUNT,
            'coupon_price' => 0, 'delivery_price' => 0, 'tax_price' => 0,
            'final_price' => self::AMOUNT,
            'payment_type' => 'cod', 'payment_status' => 'Paid', 'delivered_status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        \Illuminate\Support\Facades\DB::table('orders')->where('id', $order->id)->update([
            'currency_code' => $code,
            'currency_symbol' => $symbol,
        ]);
        (new Order)->flushCache();

        $row = \Illuminate\Support\Facades\DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame($code, $row->currency_code,
            'premise failed: the order does not carry the currency code this case is about');
        $this->assertSame($symbol, $row->currency_symbol,
            'premise failed: the order does not carry the currency symbol this case is about');

        $this->assertNotSame((int) $order->id, (int) $store->id,
            'premise failed: the order id equals the store id, so a formatter handed the STORE id '
            . 'would find this order anyway and every case here would be blind to that mistake.');

        return $order->fresh();
    }

    private function refundFor(Order $order): OrderRefund
    {
        return OrderRefund::forceCreate([
            'order_id' => $order->id,
            'store_id' => $order->store_id,
            'refund_status' => 'Processing',
            'refund_reason' => 'measured',
            'refund_amount' => self::AMOUNT,
        ]);
    }

    /** The handler's own JSON `refund_amount`, as the page's script reads it. */
    private function formatThrough(User $merchant, Order $order, OrderRefund $refund): string
    {
        $this->actingAs($merchant, 'web');

        $response = (new OrderRefundController())->updateFinalPrice(
            Request::create('/', 'POST', ['finalPrice' => self::AMOUNT, 'refundId' => $refund->id]),
            $order->id
        );

        $this->assertSame(200, $response->getStatusCode(),
            'the handler refused: ' . $response->getContent());

        $body = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($body);
        $this->assertArrayHasKey('refund_amount', $body,
            'the handler no longer answers a `refund_amount`, which is the key the screen writes '
            . 'into the refunded-amount cell.');

        return trim(strip_tags((string) $body['refund_amount']));
    }
}
