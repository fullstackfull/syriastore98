<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Services\PaymentVerificationService;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use App\Support\Metrics\UnpaidOrders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-263 / OWNER DECISION I15 — THE TWO RELAY CHANNELS SETTLE ALIKE, MEASURED ON THE ORDER ROW
 * AND ON THE MERCHANT'S WALLET.
 * =================================================================================================
 *
 * DECIDED 2026-11-30. The owner's words, verbatim: **"Add telegram to the carve-out."** So
 * `telegram` joins `PaymentVerificationService::OFFLINE_PAYMENT_TYPES` and a Telegram order is born
 * `Paid`, exactly as a WhatsApp order already was.
 *
 * THIS FILE USED TO ASSERT THE OPPOSITE, and that is the point of it. Before the decision it pinned
 * the asymmetry — `POST {slug}/whatsapp` → `Paid`, `POST {slug}/telegram` → `Pending`, from one
 * basket through one writer — and its own instruction was *"when I15 is taken, INVERT the
 * expectation that moves; do not relax it"*. The three expectations that moved are inverted here and
 * the two premises are kept, so the record of which direction the behaviour changed in is the diff
 * of this file rather than a sentence about it.
 *
 * WHAT IS NEW, AND IT IS THE DELIVERABLE RATHER THAN THE LIST ENTRY. The old file asserted each
 * channel against a literal, which is a pair of independent pins: a later change could move one and
 * leave the other, and only one case would go red with nothing saying the two had come apart. Every
 * money case below now drives BOTH channels in one test and asserts the two measurements EQUAL
 * each other **as well as** equal to the value the decision names. A drift between the relays is
 * then a failure of the equality — the assertion is about the pair, not about two numbers that
 * happen to agree.
 *
 * WHY THE PAIR IS THE RIGHT UNIT. `routes/customer.php` points BOTH uris at
 * `PaymentController::whatsapp()`, so there is exactly one writer, one `resolveOrderPaymentStatus()`
 * call and one `payment_type` read. The only thing that can separate the two channels is membership
 * of the constant, which is asserted as a premise. That is also why this is not a widening of the
 * no-unverified-`Paid` directive: a settle-by-arrangement relay is not a gateway payment. There is
 * no Telegram payment API in this platform at all — `PaymentService::process()`'s `telegram` arm
 * renders `payment/telegram.blade.php`, which posts the basket back to `route('user.telegram')` and
 * makes the server send the order text to the merchant's own bot
 * (`PaymentController::sendTelegramOrderMessage()`). Nothing captures money and nothing ever
 * confirms a capture, so "unverified" is this type's normal state rather than a failure, which is
 * precisely what `OFFLINE_PAYMENT_TYPES` means. The gateway directive governs the `$verification
 * === null` branch further down the same method, and no telegram order ever reaches it.
 *
 * AND TELEGRAM IS NOT HYPOTHETICAL — CHECKED RATHER THAN ASSUMED. `Setting::paymentList()` publishes
 * it as a merchant-enablable payment method (`$Setting_array[22]['name'] = 'telegram'`, gated on
 * `is_telegram_enabled`), `App\Payments\PaymentTypeLabel` carries its label, and
 * `resources/views/payment/telegram.blade.php` posts the checkout to `route('user.telegram')`. A
 * merchant who switches it on takes real orders down this path, which is why the decision moves real
 * money: it credits merchant wallets for orders that were previously `Pending`.
 *
 * THE FIGURES THE DECISION MOVES, to the cent, for one 100.00 basket:
 *
 *                                        before          after
 *     orders.payment_status              Pending         Paid
 *     store_order_financials status      pending         paid
 *     store_order_financials.paid_amount 0.00            100.00
 *     store_order_financials.remaining   100.00          0.00
 *     store_wallets.available_balance    0.00            100.00
 *     UnpaidOrders, all three buckets    0.00            0.00    (unchanged — see below)
 *     ...its unclassified-pending count  1 row           0 rows
 *
 * The last two lines are the reporting seam, and they are asserted because the metric is the only
 * other thing in `app/` that reads a payment type to decide whether money is outstanding. A
 * `Pending` telegram row appeared in NONE of `UnpaidOrders`' three buckets — its type is neither a
 * COD spelling nor `bank_transfer` — and showed up only in that metric's own
 * `pending_with_unclassified_payment_type` disclosure, which is exactly what that disclosure exists
 * for. So 100.00 of outstanding money was visible to a merchant in no bucket at all; after the
 * decision it is a wallet credit instead. `UnpaidOrders` keys on `COD_PAYMENT_TYPES` and a literal
 * `bank_transfer` and NOT on `OFFLINE_PAYMENT_TYPES`, so its three buckets read 0.00 either way;
 * that is asserted rather than assumed, because "the buckets did not move" is only evidence if
 * something looked.
 *
 * REFUND IS THE OTHER SEAM AND IT WAS ALREADY ALIGNED: `RefundIntegrityService::
 * OFFLINE_PAYMENT_TYPES` has listed `telegram` all along, so `resolveRefundStatus('telegram')`
 * already answered `Refunded`. `RefundIntegrityTest::
 * test_the_offline_list_agrees_with_the_payment_verification_seam` asserts that the payment list is
 * a subset of the refund list, and the new entry satisfies it unchanged.
 *
 * ONE PROPERTY OF THE WRITER WORTH KNOWING WHILE READING THESE FIGURES, and it is a fact about the
 * fixture below rather than a claim: `tenant()` writes three `settings` rows — `stock_management`,
 * `out_of_stock_threshold` and `notification` — and **no `is_telegram_enabled` row at all**, so the
 * store under test has never switched Telegram on, and the order is written and credited all the
 * same. `PaymentController::whatsapp()` gates on neither the store's enabled flag nor
 * `getValidPaymentTypes()` (comment-stripped search of the whole method: no `is_whatsapp_enabled`,
 * no `is_telegram_enabled`, no `getValidPaymentTypes`, no `validate(`). That is the pre-existing
 * shape of this writer for BOTH relays and it is not what I15 decided, so nothing here asserts it;
 * it is recorded because the wallet figures below are reachable without the merchant having offered
 * the channel, and a reader comparing those figures should know it. Carried to the owner as a lead.
 *
 * EVERY ASSERTION READS THE RAW `orders`, `store_order_financials` AND `store_wallets` ROWS, because
 * `Order` is `Cachable` and the suite runs under `CACHE_STORE=array`.
 *
 * @see \App\Services\PaymentVerificationService::OFFLINE_PAYMENT_TYPES
 * @see \App\Http\Controllers\PaymentController::whatsapp()
 */
class TelegramOrderPaymentStatusTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The one basket every case places, in both channels. */
    private const BASKET = 100.00;

    /** A merchant, a store, a plan, the settings the writer reads, and a geography. */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'tg-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('countries')->insertOrIgnore([
            'id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('states')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cities')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$merchant, $store];
    }

    private function productIn($store): Product
    {
        return Product::forceCreate([
            'name' => 'tg-' . uniqid(), 'slug' => 'tg-' . uniqid(),
            'product_stock' => 50, 'track_stock' => 1, 'variant_product' => 0,
            'price' => self::BASKET, 'sale_price' => self::BASKET,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function guestCart($store, Product $product): string
    {
        $sid = 'tg-cookie-' . uniqid();

        Cart::forceCreate([
            'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => self::BASKET, 'store_id' => $store->id,
            'cookie_session_id' => $sid,
        ]);

        return $sid;
    }

    private function billing(): array
    {
        return [
            'firstname' => 'A', 'lastname' => 'B', 'email' => 'a@b.test',
            'billing_user_telephone' => '123', 'billing_address' => 'x',
            'billing_postecode' => '1', 'billing_country' => '101',
            'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
            'delivery_address' => 'x', 'delivery_postcode' => '1',
            'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ];
    }

    /**
     * Place one order down `POST {slug}/<channel>` and return its raw row.
     *
     * The `payment_type` goes through the SESSION state, not the posted body, because that is what
     * the handler reads first (`Session::get('request_data')`) and what `processOrder()` really
     * writes at initiation. Driving the body alone would be testing the fallback.
     *
     * EACH CALL BUILDS ITS OWN TENANT, so the two channels are measured on two stores whose wallets
     * cannot be each other's. A single store would make the wallet equality below satisfiable by one
     * credit landing twice.
     */
    private function placeOrder(string $channel, string $paymentType): ?object
    {
        [, $store] = $this->tenant();
        $product = $this->productIn($store);
        $sid = $this->guestCart($store, $product);

        /*
         * `GAP-389`: the relay writer now refuses a channel the store has never enabled, so a
         * merchant who takes orders down this path is a merchant who switched it on. This file's
         * subject is WHEN the merchant is paid, not whether the channel is offered — the gate's own
         * two directions are `RelayChannelOrderGateTest`'s.
         */
        $this->enableRelayChannel($store, $channel);

        $before = (int) DB::table('orders')->count();

        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => [
                'slug' => $store->slug,
                'store_id' => $store->id,
                'customer_id' => '',
                'payment_type' => $paymentType,
                'shipping_final_price' => 0,
                'tax_price' => 0,
                'cartlist_final_price' => self::BASKET,
                'billing_info' => $this->billing(),
            ]])
            ->post('/' . $store->slug . '/' . $channel, [
                'wts_number' => '123456789',
                'payment_type' => $paymentType,
                'billing_info' => $this->billing(),
            ]);

        $this->assertSame($before + 1, (int) DB::table('orders')->count(),
            'no order was written down /' . $channel . ', so the payment-status assertion would '
            . 'be vacuous — a null row reads as "not Paid" whatever the constant says');

        return DB::table('orders')->orderByDesc('id')->first();
    }

    /*
    |--------------------------------------------------------------------------
    | THE PREMISE: the two channels really are ONE writer
    |--------------------------------------------------------------------------
    */

    /**
     * Without this the comparisons below are two handlers, not one constant, and I15's argument
     * ("the same handler, so the semantics are identical") would be unsupported.
     */
    public function test_premise_both_relay_routes_resolve_to_the_same_handler(): void
    {
        $actions = [];

        foreach (['whatsapp', 'telegram'] as $channel) {
            $route = collect(Route::getRoutes()->getRoutes())->first(
                fn ($r) => $r->uri() === '{storeSlug?}/' . $channel
                    && in_array('POST', $r->methods(), true)
            );

            $this->assertNotNull($route, 'POST {storeSlug?}/' . $channel . ' is not registered');
            $actions[$channel] = $route->getActionName();
        }

        $this->assertSame($actions['whatsapp'], $actions['telegram'],
            'the two relay routes no longer share one handler, so I15\'s premise — that these '
            . 'are the same writer with identical semantics — has changed and the rows must be '
            . 're-measured before this file is trusted');
        $this->assertStringContainsString('PaymentController@whatsapp', $actions['telegram']);
    }

    /**
     * And the constant really is the thing that used to separate them. THIS IS THE INVERTED
     * PREMISE: it read `assertNotContains('telegram', …)` until I15 was decided.
     */
    public function test_premise_the_constant_lists_both_relay_channels(): void
    {
        foreach (['whatsapp', 'telegram'] as $relay) {
            $this->assertContains($relay, PaymentVerificationService::OFFLINE_PAYMENT_TYPES,
                $relay . ' has left OFFLINE_PAYMENT_TYPES. Owner decision I15 (2026-11-30) is '
                . 'that BOTH relays settle by arrangement; removing either one makes its orders '
                . 'Pending again and stops crediting those merchants\' wallets.');
        }

        // The list is lowercase on purpose: resolveOrderPaymentStatus() compares against
        // `strtolower(trim($paymentType))` with a STRICT in_array, so an entry spelled `Telegram`
        // would never match and the decision would be silently inert.
        foreach (PaymentVerificationService::OFFLINE_PAYMENT_TYPES as $type) {
            $this->assertSame(strtolower($type), $type,
                $type . ' is not lowercase, so the strict in_array in resolveOrderPaymentStatus() '
                . 'can never match it and its entry does nothing.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | THE PAIRING — one basket, two routes, ONE outcome
    |--------------------------------------------------------------------------
    */

    /**
     * THE DERIVATION, DRIVEN AS A PAIR. Equality first, then the value: a failure of the equality
     * says the two relays have drifted apart, and a failure of the value says they drifted
     * together in the wrong direction.
     */
    public function test_the_derivation_answers_the_same_status_for_both_relays(): void
    {
        $verifier = new PaymentVerificationService();

        $answers = [];

        foreach (['whatsapp', 'telegram'] as $relay) {
            $answers[$relay] = $verifier->resolveOrderPaymentStatus(
                $relay, null, (string) self::BASKET, self::class
            );
        }

        $this->assertSame($answers['whatsapp'], $answers['telegram'],
            'the two relays no longer derive the same payment status. They are one writer with one '
            . 'arrangement, so whichever one has moved is the defect GAP-263 recorded: '
            . 'whatsapp=' . $answers['whatsapp'] . ' telegram=' . $answers['telegram']);

        $this->assertSame(PaymentVerificationService::STATUS_PAID, $answers['telegram'],
            'both relays derive the same status and it is not Paid, so I15 has been reversed '
            . 'rather than drifted. Owner decision 2026-11-30: "Add telegram to the carve-out."');
    }

    /**
     * THE ORDER ROW, WHICH IS THE PRODUCT RATHER THAN THE FUNCTION. Nothing in this repository
     * wrote an order through `POST {slug}/telegram` and read `orders.payment_status` back until this
     * file did, so the derivation agreeing with the writer is measured and not assumed.
     */
    public function test_both_relays_write_one_basket_as_the_same_payment_status(): void
    {
        $whatsapp = $this->placeOrder('whatsapp', 'whatsapp');
        $telegram = $this->placeOrder('telegram', 'telegram');

        // The premise that the two rows really are the two channels: a writer that ignored the
        // posted type would make the status comparison below a comparison of one thing with itself.
        $this->assertSame('whatsapp', (string) $whatsapp->payment_type);
        $this->assertSame('telegram', (string) $telegram->payment_type,
            'the telegram route did not record telegram as the payment type, so this file is not '
            . 'measuring what I15 is about');

        $this->assertSame(
            (string) $whatsapp->payment_status,
            (string) $telegram->payment_status,
            'ONE WRITER, ONE BASKET, TWO PAYMENT STATUSES. The relays have drifted apart again, '
            . 'which is exactly the defect GAP-263 recorded: whatsapp=' . $whatsapp->payment_status
            . ' telegram=' . $telegram->payment_status
        );

        $this->assertSame('Paid', (string) $telegram->payment_status,
            'a relay order is no longer born Paid. Owner decision I15 (2026-11-30) says both '
            . 'settle by arrangement; INVERT this only on a new decision, and do not relax it.');
    }

    /**
     * AND THE CONSEQUENCE THE DECISION IS ACTUALLY ABOUT: the merchant's wallet, in currency.
     *
     * `payment_status` is not a label — `OrderObserver::created()` →
     * `OrderFinancialService::createForOrder()` credits the store wallet at once for a `paid` row
     * and leaves it alone otherwise. So I15 is a change in WHEN THE MERCHANT IS PAID, measured here
     * to the cent on two separate stores' balances.
     */
    public function test_the_two_relays_credit_the_store_wallet_identically(): void
    {
        /*
         * ASSERTED, NOT BRANCHED ON. `GateFCoverageLedgerTest` caught the first draft of this,
         * which skipped when `store_wallets` was absent: GATE F closed on 2026-11-02, so the
         * condition can no longer be false, and a branch on absence reads as coverage deliberately
         * skipped. It is also a conditional skip, which would break the suite's declared outcome
         * set.
         */
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('store_wallets'),
            'store_wallets is absent, so this case would measure nothing. It is created by '
            . 'database/migrations/2026_11_02_000100_create_store_wallets_table.php.');

        $whatsapp = $this->placeOrder('whatsapp', 'whatsapp');
        $telegram = $this->placeOrder('telegram', 'telegram');

        $this->assertNotSame((int) $whatsapp->store_id, (int) $telegram->store_id,
            'both orders landed in one store, so a single credit would satisfy both figures below');

        $balanceFor = fn ($order) => (float) DB::table('store_wallets')
            ->where('store_id', $order->store_id)->value('available_balance');

        $this->assertEquals($balanceFor($whatsapp), $balanceFor($telegram),
            'the two relays credit the merchant differently for the same arrangement — '
            . 'whatsapp=' . $balanceFor($whatsapp) . ' telegram=' . $balanceFor($telegram)
            . '. This is GAP-263 measured in money, and I15 closed it.');

        $this->assertEquals(self::BASKET, $balanceFor($telegram),
            'a 100.00 relay order no longer credits 100.00 at creation. If a new decision changed '
            . 'that, invert this figure; do not relax it.');

        // The ledger row, not just the balance: a balance moved without a transaction is money
        // with no trail, and `StoreWalletTransaction` is what the finance screen reads.
        $credit = DB::table('store_wallet_transactions')
            ->where('store_id', $telegram->store_id)
            ->where('reference_type', 'order')
            ->where('reference_id', $telegram->id)
            ->first();

        $this->assertNotNull($credit, 'the telegram credit left no wallet transaction behind');
        $this->assertSame('credit', (string) $credit->direction);
        $this->assertEquals(self::BASKET, (float) $credit->amount,
            'the telegram wallet transaction is not the order total to the cent');
        $this->assertEquals(0.00, (float) $credit->balance_before);
        $this->assertEquals(self::BASKET, (float) $credit->balance_after);
    }

    /**
     * THE FINANCIAL RECORD, which is what every later reconciliation question is answered from.
     */
    public function test_a_relay_order_is_recorded_as_settled_in_full_for_both_channels(): void
    {
        $rows = [];

        foreach (['whatsapp', 'telegram'] as $relay) {
            $order = $this->placeOrder($relay, $relay);

            $rows[$relay] = DB::table('store_order_financials')
                ->where('order_id', $order->id)
                ->where('store_id', $order->store_id)
                ->first();

            $this->assertNotNull($rows[$relay],
                'no store_order_financials row was written for the ' . $relay . ' order, so every '
                . 'figure below would be read off null');
        }

        foreach (['payment_status', 'paid_amount', 'remaining_amount'] as $column) {
            $this->assertEquals($rows['whatsapp']->$column, $rows['telegram']->$column,
                'the two relays record ' . $column . ' differently for one basket: '
                . 'whatsapp=' . $rows['whatsapp']->$column . ' telegram=' . $rows['telegram']->$column);
        }

        $this->assertSame('paid', (string) $rows['telegram']->payment_status);
        $this->assertEquals(self::BASKET, (float) $rows['telegram']->paid_amount,
            'the telegram order records a paid amount that is not the customer total to the cent');
        $this->assertEquals(0.00, (float) $rows['telegram']->remaining_amount,
            'the telegram order still records money outstanding although it is recorded Paid');
        $this->assertNotNull($rows['telegram']->paid_at, 'a paid row with no paid_at');
    }

    /**
     * THE REPORTING SEAM. `UnpaidOrders` is the only other thing in `app/` that reads a payment type
     * to decide whether money is outstanding, and this asserts what it answers for a relay order —
     * including the figure that MOVED, which is its unclassified-pending disclosure rather than any
     * of its three buckets.
     */
    public function test_a_relay_order_leaves_no_outstanding_money_in_the_unpaid_metric(): void
    {
        $telegram = $this->placeOrder('telegram', 'telegram');

        $results = (new UnpaidOrders())->all(
            MetricScope::store((int) $telegram->store_id),
            MetricWindow::allTime()
        );

        /*
         * THE THREE BUCKETS READ 0.00 EITHER WAY, and that is asserted rather than assumed because
         * "the buckets did not move" is only evidence if something looked. `UnpaidOrders` keys on
         * `COD_PAYMENT_TYPES` and a literal `bank_transfer`, NOT on `OFFLINE_PAYMENT_TYPES`, so a
         * relay order was never in any of them -- before the decision its 100.00 was outstanding
         * and visible to the merchant in no bucket at all.
         */
        foreach ($results as $subMetric => $result) {
            $this->assertEqualsWithDelta(0.00, $result->total(), 0.001,
                'a settled relay order is awaiting nothing, yet it appears in ' . $subMetric);
        }

        /*
         * AND THE FIGURE THAT MOVED. A `Pending` row whose payment type is neither a COD spelling
         * nor `bank_transfer` is counted here, by design, so that money outside all three buckets
         * is disclosed instead of lost. A telegram order used to be exactly such a row: 1, holding
         * the full 100.00. The decision takes it to 0.
         */
        $this->assertSame(0, $results[UnpaidOrders::GENUINELY_UNPAID]
            ->notes()['pending_with_unclassified_payment_type'],
            'the telegram order is still counted as pending money with an unclassified payment '
            . 'type, so it is outstanding and in none of the three buckets — which is the state '
            . 'I15 closed.');
    }
}
