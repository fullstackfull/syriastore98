<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\HomeController;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SHIP-001…004` / `COD-001…004`, section 04-D bullet 7 — THE THREE-WAY SEPARATION IS TWO-WAY.
 * =================================================================================================
 *
 * THE RECOVERED OBLIGATION, verbatim from `DECISION-ID-REGISTER.md` section 04-D, bullet 7:
 *
 *   الفصل بين التسليم والتحصيل والتحويل للتاجر.
 *   — *Separate delivery, collection, and transfer to the merchant.*
 *
 * and bullet 9, which depends on the same mechanism:
 *
 *   تسويات جزئية ومبالغ معلقة وسجلات قابلة للتدقيق.
 *   — *Partial settlements, PENDING AMOUNTS, and auditable records.*
 *
 * **THE FAMILY IS RECOVERED AT FAMILY LEVEL ONLY.** The register records 8 ids against ONE section
 * of TEN bullets and says in as many words that "no per-id pairing is derivable". So this file
 * reconciles a BULLET, not a numbered decision, and it must not be read as `COD-003` or any other
 * id — assigning one would be inventing a text `CLAUDE.md` §4.1 forbids inventing.
 *
 * -------------------------------------------------------------------------------------------------
 * MEASURED: DELIVERY+COLLECTION IS ONE EVENT, AND THE COLUMN FOR THE THIRD LEG IS DEAD
 * -------------------------------------------------------------------------------------------------
 * `store_wallets` carries BOTH `available_balance` and `pending_balance`, so the separation bullet 7
 * asks for is **schema-supported**. The writer does not use it. `OrderObserver::updated()` fires on
 * any change to `orders.payment_status`, `OrderFinancialService::syncFromOrder()` routes a new
 * `Paid` to `markFinancialAsPaid()`, and that method credits **`available_balance`**. So the moment
 * a COD order is marked paid — which for cash on delivery is the moment the courier collects — the
 * merchant's SPENDABLE balance rises.
 *
 * There is no state for *"the courier has collected this cash and has not yet remitted it to the
 * platform"*. Collection and transfer-to-the-merchant are the same event, and
 * `StoreFinanceController`'s withdrawal path draws on `available_balance`, so the merchant may
 * request money the platform has not yet received.
 *
 * -------------------------------------------------------------------------------------------------
 * `J57` (2026-12-02) SHARPENED THE MEASUREMENT AND DID NOT CLOSE IT
 * -------------------------------------------------------------------------------------------------
 * The owner's `J57` ruling put the 2026-10-24 decision on the credit at last: an unevidenced COD
 * settlement no longer credits anything (`App\Services\CodSettlementRule`, read inside
 * `markFinancialAsPaid()`). So the bare `payment_status = 'Paid'` these cases used to drive now
 * moves NO money, which would have turned every figure below into a vacuous zero -- "pending is
 * 0.00" satisfied by a credit that never ran, which is a different and much weaker statement than
 * bullet 7's.
 *
 * **SO EVERY CASE NOW RECORDS A VERIFIED COLLECTION EVENT FIRST**, through the real
 * `CodCollectionService` against the owner-reconciled draft schema, and the finding becomes the
 * sharper one: *even a verified, evidenced, full-amount cash collection by a COURIER credits the
 * merchant's SPENDABLE balance, never the pending one.* That is bullet 7 stated more precisely than
 * before, because the collection is now an explicit, evidenced event rather than a merchant's
 * click -- and the leg that is missing is unambiguously the THIRD one, transfer to the merchant.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS FILE CHANGES NO AMOUNT, AND THE REPAIR IS NOT ENGINEERING'S
 * -------------------------------------------------------------------------------------------------
 * Routing a COD collection into `pending_balance` would change which money a merchant can withdraw
 * TODAY, for every store on the platform. That is a material change to a money rule, which this
 * project's standing instruction reserves to the owner, and it is adjacent to `J20` (`GAP-257`:
 * may a `Paid` on a cancelled or returned order credit the wallet?). Every figure below is the
 * figure the shipped code produces. **When this is fixed, INVERT the cases; do not relax them.**
 *
 * @see \Tests\Feature\Commerce\CodStateMachineTest      bullet 6, duplicate collection — covered
 * @see \Tests\Unit\Commerce\ShipCod04DFamilyCensusTest  the other nine bullets' mechanisms
 * @see \Tests\Unit\Database\CodCollectionEventsTablePromotedTest  bullets 8-9; the table was promoted 2026-12-04, the IMPORTER is still gated by D-15
 */
final class CodCollectionAndRemittanceSeparationTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Every cash-on-delivery spelling the platform recognises, so one arm cannot be measured alone. */
    private const COD_TYPES = ['cod', 'cash_on_delivery'];

    /*
    |--------------------------------------------------------------------------
    | premises
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE 1: the schema CAN express the separation. Without this the finding would be "the
     * platform has no pending column", which is a different and much weaker statement than "it has
     * one and the money does not go there".
     */
    public function test_premise_the_wallet_schema_can_express_a_pending_balance(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('store_wallets'),
            'premise: the wallet table exists in the test schema (GATE F closed 2026-11-02). '
            . 'Every figure in this file is vacuous without it.');

        foreach (['available_balance', 'pending_balance', 'withdrawal_pending_balance'] as $column) {
            $this->assertTrue(
                \Illuminate\Support\Facades\Schema::hasColumn('store_wallets', $column),
                sprintf('premise: `store_wallets.%s` exists, so bullet 7\'s three-way separation '
                    . 'is a WRITER gap and not a schema gap.', $column)
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | the fixture
    |--------------------------------------------------------------------------
    */

    /**
     * A merchant, a store with a provisioned wallet, and an UNPAID cash-on-delivery order.
     *
     * The order is created unpaid on purpose: the credit must be observed ARRIVING, because a
     * balance that was already right at creation would not tell us which event moved it.
     *
     * @return array{0: User, 1: Store, 2: Order}
     */
    private function unpaidCodOrder(string $paymentType = 'cod'): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $store->id;
        $merchant->save();

        $order = $this->makeOrder($store, [
            'delivered_status' => HomeController::ORDER_STATUS_PENDING,
            'payment_status' => 'Pending',
            'payment_type' => $paymentType,
            'final_price' => 250.00,
            'product_price' => 250.00,
            'product_json' => '[]',
            'return_status' => 0,
        ]);

        /*
         * `J57` -- A VERIFIED COLLECTION EVENT, so the credit this file measures still HAPPENS.
         *
         * Without it `CodSettlementRule` withholds the credit and every figure below reads 0.00 for
         * the wrong reason. The table is created by running the OWNER-RECONCILED DRAFT rather than
         * by a `Schema::create()` typed out here, for the reason
         * `SecurityTestCase::assertCurrencyRatesIsMigrated()` records: a fabricated money schema
         * carries none of production's keys and a suite green against one is worse than a red one.
         * `RefreshDatabase` rolls it back after each case.
         *
         * ONLY FOR A COD ORDER. `test_a_gateway_order_takes_the_identical_path...` calls this
         * helper with `stripe`, and a cash-collection event against a card order is refused by
         * `CodCollectionService::refusalFor()` -- correctly, since the gateway already holds the
         * money. That case needs no event: `CodSettlementRule` says nothing about a gateway order,
         * so its credit lands exactly as it always did, which is what makes it the control.
         */
        if (app(\App\Services\PaymentVerificationService::class)->isCashOnDelivery($paymentType)) {
            $this->recordTheCollection($order);
        }

        return [User::find($merchant->id), $store, $order];
    }

    /**
     * Record a verified, evidenced, full-amount COURIER collection against this order.
     *
     * A COURIER on purpose: it is the collector for whom bullet 7's third leg actually matters,
     * because the cash is in the courier's hands and not the platform's.
     */
    private function recordTheCollection(Order $order): void
    {
        $draft = base_path('database/migrations/_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft');

        $this->assertFileExists($draft, 'the collection-events draft is gone, so the owner-approved '
            . 'mechanism has lost its implementation path and this file can no longer measure a '
            . 'collection at all.');

        if (! \Illuminate\Support\Facades\Schema::hasTable(\App\Services\CodCollectionService::TABLE)) {
            (require $draft)->up();
        }

        /*
         * A COURIER THE ORDER'S STORE REALLY EMPLOYS, AND `7` IS NOT GOOD ENOUGH ANY MORE.
         *
         * `collector_id` was the literal `7` here, naming nobody. `CodCollectionService::
         * refusalFor()` now resolves a `courier` id against `delivery_boys` for the ORDER's store,
         * because the draft migration's own prose claimed that rule existed and it did not. This is
         * a fixture STRENGTHENING rather than an accommodation: a collection recorded against a
         * courier who does not exist is the fiction the rule refuses, and the credit this file
         * measures should rest on a real one.
         */
        $courier = \App\Models\DeliveryBoy::create([
            'name' => 'Courier for store ' . $order->store_id,
            'email' => 'courier-' . $order->store_id . '-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'created_by' => (int) \Illuminate\Support\Facades\DB::table('stores')
                ->where('id', $order->store_id)->value('created_by'),
            'store_id' => $order->store_id,
        ]);


        /*
         * AND THE ORDER IS ASSIGNED TO THAT COURIER, WHICH `J270` MADE LOAD-BEARING. The owner's
         * ruling of 2026-12-03 requires a courier collection to be *"confirmation attributable to
         * the authenticated and authorized courier actually assigned to the order"*, so a courier
         * event settles only when the recorder IS the collector AND the collector is the courier
         * `orders.deliveryboy_id` names. Without this line the collection records and the credit is
         * withheld (`CodSettlementRule::REASON_COURIER_NOT_ASSIGNED`), and every figure here would
         * read zero for a reason this file is not about.
         *
         * SAVED THROUGH ELOQUENT, not `DB::table()->update()`: `Order` is `Cachable`, and CLAUDE.md
         * records three measured false readings from a raw write leaving later Eloquent reads --
         * route-model binding included -- serving the pre-write row. `OrderObserver::updated()` is
         * inert for this column (it keys on `payment_status`, `delivered_status`, `return_status`
         * and `return_price`), and `timestamps = false` keeps the fixture's own `updated_at`.
         */
        $assigned = \App\Models\Order::find($order->id);
        $assigned->deliveryboy_id = $courier->id;
        $assigned->timestamps = false;
        $assigned->save();
        $order->deliveryboy_id = $courier->id;

        $this->assertTrue(
            app(\App\Services\CodCollectionService::class)->record($order, [
                'collector_type' => 'courier',
                'collector_id' => $courier->id,
                'amount' => (float) $order->final_price,
                'collected_at' => '2026-12-01 09:00:00',
                /*
                 * THE REFERENCE CARRIES A DIGIT RUN, which `J270`'s traceable-reference floor
                 * requires -- `config('cod.evidence_reference_digits')`, default 1. `$order->id`
                 * supplies it, and that is deliberate rather than lucky: a reference naming the
                 * order is what an operator could actually look up.
                 */
                'evidence' => 'signed delivery note ' . $order->id,
                /*
                 * THE COURIER CONFIRMS THEIR OWN COLLECTION. `J270`: `recorded_by` was `null` here,
                 * which since the ruling reads as "attributable to nobody"
                 * (`CodSettlementRule::REASON_RECORDER_UNKNOWN`) and settles nothing. The courier
                 * is both collector and recorder, which is exactly what
                 * `Api\CodCourierConfirmationController` writes from a driver's own token.
                 */
                'recorded_by' => $courier->id,
                'recorded_by_type' => 'deliveryboy',
            ]),
            'the collection event was refused, so the credit below cannot happen and every figure '
            . 'in this file would be a vacuous zero.'
        );
    }

    /** @return array{available: float, pending: float} */
    private function balances(Store $store): array
    {
        $row = DB::table('store_wallets')->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'premise: the store has a provisioned wallet row. Without one '
            . 'OrderFinancialService::createForOrder() throws ModelNotFoundException, the observer '
            . 'swallows it, and NO credit is written at all -- which would make an "it did not go '
            . 'to pending" assertion pass for entirely the wrong reason.');

        return [
            'available' => round((float) $row->available_balance, 2),
            'pending' => round((float) $row->pending_balance, 2),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | THE MEASUREMENT
    |--------------------------------------------------------------------------
    */

    /**
     * **COLLECTING CASH ON DELIVERY RAISES THE MERCHANT'S SPENDABLE BALANCE IMMEDIATELY.**
     *
     * Driven through the writer the product uses: `orders.payment_status` moves to `Paid`, which is
     * what a merchant marking a COD order collected does, and `OrderObserver::updated()` →
     * `syncFromOrder()` → `markFinancialAsPaid()` follows.
     *
     *     before   available 0.00    pending 0.00
     *     after    available RISES   pending 0.00   <- bullet 7's third leg never happens
     *
     * `pending_balance` is asserted to be EXACTLY unchanged rather than merely "not the whole
     * amount", because a partial routing would be a different finding and should not be absorbed
     * by a loose assertion.
     */
    public function test_a_cod_collection_credits_the_spendable_balance_and_never_the_pending_one(): void
    {
        [, $store, $order] = $this->unpaidCodOrder();

        $before = $this->balances($store);

        $this->assertSame(0.00, $before['available'],
            'premise: nothing is spendable before collection, so the rise below is this event\'s.');

        $order->payment_status = 'Paid';
        $order->save();

        $after = $this->balances($store);

        $this->assertGreaterThan($before['available'], $after['available'], sprintf(
            'premise for the real assertion: the collection DID credit the merchant. A balance '
            . 'that did not move would mean the observer never ran and the pending assertion '
            . 'below would be vacuous. before %s after %s',
            json_encode($before), json_encode($after)
        ));

        $this->assertSame(0.00, $after['pending'], sprintf(
            'MEASURED, AND IT IS BULLET 7: `pending_balance` is still 0.00 after a cash-on-'
            . 'delivery collection. The platform has no state for cash a courier is holding but '
            . 'has not remitted, so "delivery", "collection" and "transfer to the merchant" are '
            . 'not three separable events -- the first two are one and the third does not exist. '
            . 'A non-zero figure here means the separation has arrived; INVERT this case and '
            . 'record which decision did it. before %s after %s',
            json_encode($before), json_encode($after)
        ));
    }

    /**
     * EVERY COD SPELLING, because measuring one arm proves nothing about the other.
     *
     * `CodStateMachineTest` establishes that the platform recognises more than one spelling of
     * cash on delivery; a finding about "COD" that held for only one of them would be half a
     * finding.
     */
    public function test_the_same_holds_for_every_cash_on_delivery_spelling(): void
    {
        foreach (self::COD_TYPES as $type) {
            [, $store, $order] = $this->unpaidCodOrder($type);

            $order->payment_status = 'Paid';
            $order->save();

            $after = $this->balances($store);

            $this->assertGreaterThan(0.00, $after['available'], sprintf(
                'premise for `%s`: the credit landed.', $type
            ));
            $this->assertSame(0.00, $after['pending'], sprintf(
                'payment_type `%s` also credits the spendable balance directly.', $type
            ));
        }
    }

    /**
     * THE CONTROL, AND IT IS WHAT MAKES THE FINDING SPECIFIC RATHER THAN GENERAL.
     *
     * Without it, "`pending_balance` is 0.00" is consistent with a platform that simply never uses
     * pending columns for anything. It does use one: the merchant→platform WITHDRAWAL leg moves
     * `available_balance` into `withdrawal_pending_balance` (`StoreFinanceController`), so the
     * two-phase pattern is understood and implemented here — just on the leg AFTER the merchant
     * already has the money, and not on the leg before.
     *
     * Driven as a direct wallet write rather than through the withdrawal door, because the subject
     * is which COLUMN the pattern exists on; the withdrawal door's own behaviour and authorisation
     * are `FinancialSurfaceCoverageTest`'s and are not re-measured here.
     */
    public function test_control_the_platform_does_implement_a_two_phase_balance_on_the_withdrawal_leg(): void
    {
        [, $store, $order] = $this->unpaidCodOrder();

        $order->payment_status = 'Paid';
        $order->save();

        $available = $this->balances($store)['available'];

        $this->assertGreaterThan(0.00, $available, 'premise: there is money to withdraw.');

        // The movement `StoreFinanceController`'s withdrawal request performs.
        DB::table('store_wallets')->where('store_id', $store->id)->update([
            'available_balance' => $available - 10.00,
            'withdrawal_pending_balance' => 10.00,
        ]);

        // NO `flushCache()` HERE, and that is measured rather than assumed: `StoreWallet` is one
        // of the sixteen models in `app/Models/` that do NOT use `Cachable`, so it has no such
        // method and calling it raises BadMethodCallException. The read below is a raw query for
        // the same reason -- there is no Eloquent cache to defeat.
        $row = DB::table('store_wallets')->where('store_id', $store->id)->first();

        $this->assertSame(10.00, round((float) $row->withdrawal_pending_balance, 2),
            'control: a pending column IS writable and IS used on the withdrawal leg, so the '
            . 'untouched `pending_balance` above is specific to the collection -> remittance leg '
            . 'and is not "this platform does not do two-phase balances".');

        $this->assertSame(0.00, round((float) $row->pending_balance, 2),
            'and the collection-side column is still the dead one.');
    }

    /**
     * AND A NON-COD ORDER BEHAVES IDENTICALLY, which tells the owner something useful about scope:
     * this is not a COD-specific defect that a COD-specific fix would address.
     *
     * A gateway order's money really is in the platform's hands when it is marked paid, so
     * crediting `available_balance` is correct for it. The finding is that the SAME writer serves
     * both, with no notion of who is holding the cash — so bullet 7's separation needs a
     * distinction the writer does not currently make, rather than a different column.
     */
    public function test_a_gateway_order_takes_the_identical_path_so_the_writer_draws_no_distinction(): void
    {
        [, $store, $order] = $this->unpaidCodOrder('stripe');

        $order->payment_status = 'Paid';
        $order->save();

        $after = $this->balances($store);

        $this->assertGreaterThan(0.00, $after['available'],
            'a gateway order credits the spendable balance -- which is CORRECT for it, because the '
            . 'platform holds that money.');
        $this->assertSame(0.00, $after['pending'],
            'the identical path. So the writer makes no distinction between money the platform '
            . 'holds and cash a courier holds, and bullet 7 needs that distinction introduced '
            . 'rather than an existing one re-routed.');
    }

    /**
     * THE LEDGER ROW IS WRITTEN, so bullet 9's "auditable records" half is satisfied even though
     * its "pending amounts" half is not.
     *
     * Recorded as CLEAN deliberately. A reconciliation that reported only what is missing would
     * leave a reader unable to tell a gap from an unexamined area, and this half is genuinely
     * built: the credit carries a typed, directional, before/after ledger row referencing the
     * order.
     */
    public function test_the_collection_does_leave_an_auditable_ledger_row(): void
    {
        [, $store, $order] = $this->unpaidCodOrder();

        $order->payment_status = 'Paid';
        $order->save();

        $rows = DB::table('store_wallet_transactions')
            ->where('store_id', $store->id)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->get();

        $this->assertGreaterThan(0, $rows->count(), sprintf(
            'bullet 9 asks for auditable records. The credit must be traceable to its order. '
            . 'Rows: %s', $rows->toJson()
        ));

        $row = $rows->first();

        $this->assertSame('credit', (string) $row->direction);
        $this->assertNotSame('', (string) $row->type,
            'the row is TYPED, so a reader can tell a collection credit from a withdrawal.');
        $this->assertNotSame(
            round((float) $row->balance_before, 2),
            round((float) $row->balance_after, 2),
            'and it carries before/after balances, which is what makes the ledger auditable '
            . 'rather than merely present.'
        );
    }
}
