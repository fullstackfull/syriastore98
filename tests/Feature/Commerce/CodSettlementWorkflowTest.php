<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\HomeController;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use App\Support\Metrics\UnpaidOrders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J57` — THE APPROVED COD COLLECTION AND SETTLEMENT WORKFLOW, BUILT AND DRIVEN.
 * =================================================================================================
 *
 * OWNER RULING, `J57`, verbatim:
 *
 *     "COD payment settlement must not be represented as completed without authoritative
 *      cash-collection evidence. Complete the approved collection and settlement workflow rather
 *      than declaring the functionality complete through a disabled door alone. Prevent
 *      inappropriate wallet credit and stock restocking for goods still in transit. Do not invent
 *      the exact cash-collection event or accounting policy where it is not already approved.
 *      Present that narrow decision separately."
 *
 * The owner REFUSED the engineering recommendation ("state that COD settlement stays unavailable
 * and say so in-source"), which is why this file exists rather than a comment.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WAS MISSING, AND IT WAS NOT THE RULE
 * -------------------------------------------------------------------------------------------------
 * The owner's decision of 2026-10-24 is already in this tree, quoted verbatim in
 * {@see \App\Services\CodCollectionService}: Delivered must never settle a COD order, and
 * settlement requires *"a separate verified cash collection event, recording the collector
 * (merchant, courier or delivery company), collection amount, time and supporting evidence"*.
 * `PaymentVerificationService::codMayBeSettled()` is that rule and it was already correct.
 *
 * **NOTHING ASKED IT.** Measured before this change: `codMayBeSettled` had ZERO callers in `app/`.
 * So the rule was a published predicate with no door and no credit consulting it, and a merchant
 * holding `Manage Order` moved a `cod`/`Unpaid` order to `Paid` in one request —
 * `OrderObserver::updated()` → `OrderFinancialService::syncFromOrder()` →
 * `markFinancialAsPaid()` → **the store wallet rose**. Credited for a parcel whose cash nobody
 * had recorded collecting.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE THREE PARTS THIS FILE DRIVES
 * -------------------------------------------------------------------------------------------------
 *   1. **THE RECORDING SURFACE.** `CodCollectionController::store()` — the door a merchant uses to
 *      record a verified collection. Behind `Manage Order` through `OrderPolicy`, so it is
 *      operator-first and tenant-scoped, and it derives the order from the authenticated
 *      principal's store rather than from request input.
 *   2. **THE CREDIT GATE.** `App\Services\CodSettlementRule`, read inside
 *      `markFinancialAsPaid()` — where BOTH callers of the credit inherit it, which is `J20`'s own
 *      lesson applied. A COD order with no authoritative collection event does not credit the
 *      wallet.
 *   3. **THE DOOR GATE.** Once the approved mechanism is AVAILABLE, the two payment-status doors
 *      require an event instead of taking a merchant's word. While it is unavailable the column
 *      write is preserved — see `test_where_the_migration_has_not_run_the_column_write_is_preserved`
 *      for why that is `J20` and not an omission.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE POST-GATE-F HALF IS MEASURED, NOT ASSERTED, AND THE SCHEMA IS NOT FABRICATED
 * -------------------------------------------------------------------------------------------------
 * `cod_collection_events` is declared by no live migration; it is the draft
 * `database/migrations/_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft`,
 * and promoting it is a persistent migration on a money path, i.e. the owner's act and not this
 * lane's.
 *
 * So the cases that need the table **run the draft's own `up()`** rather than calling
 * `Schema::create()` with columns typed out here. That matters for the reason
 * `SecurityTestCase::assertCurrencyRatesIsMigrated()` records: a `Schema::create()` in a test is a
 * fabricated schema, and a suite green against one is worse than a red one. Running the draft
 * means these cases also prove the draft actually supports the workflow — if a column, a type or
 * the unique index is wrong, this file says so before anybody promotes it.
 *
 * @see \App\Services\CodSettlementRule
 * @see \App\Services\CodCollectionService
 * @see \App\Services\PaymentVerificationService::codMayBeSettled()
 * @see \App\Http\Controllers\CodCollectionController::store()
 * @see \Tests\Feature\Commerce\CodPaidAfterCreationTest  the pin this inverts
 */
final class CodSettlementWorkflowTest extends SecurityTestCase
{
    use RefreshDatabase;

    /* The live, discoverable migration, promoted 2026-12-04 under `P04-COD-01`. */
    private const MIGRATION = 'database/migrations/2026_12_04_000100_create_cod_collection_events_table.php';

    /* The superseded GATE F draft, still parked as the historical record of what was reconciled. */
    private const DRAFT = 'database/migrations/_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['store_wallets', 'store_order_financials', 'store_wallet_transactions'] as $table) {
            $this->assertTrue(Schema::hasTable($table),
                $table . ' is absent, so every money assertion in this file would be vacuous. '
                . 'GATE F closed on 2026-11-02 and declares it.');
        }
    }

    /**
     * **THE TABLE IS NOW BUILT BY A REAL MIGRATION, SO THIS ASSERTS RATHER THAN CREATES.**
     *
     * Until 2026-12-04 this method was `promoteTheDraftForThisTestOnly()` and it ran the GATE F
     * draft's own `up()` inside each test's transaction, because `cod_collection_events` was
     * declared by no discoverable migration. `P04-COD-01` promoted it
     * (`database/migrations/2026_12_04_000100_create_cod_collection_events_table.php`), so
     * `RefreshDatabase` now builds the table for every case in the suite and creating it again
     * raises *"table cod_collection_events already exists"*.
     *
     * **THE METHOD IS KEPT, AND THE EIGHTEEN CALL SITES WITH IT, FOR A REASON THAT IS NOT INERTIA.**
     * Each of those cases is only meaningful if the mechanism is really available -- that is their
     * shared premise, and `CodSettlementRule::mechanismIsAvailable()` is keyed on exactly this
     * table. Deleting the calls would make eighteen cases silently vacuous the day somebody
     * reverted the migration: the door gate answers null while the mechanism is unavailable, so
     * *"the door refuses an unevidenced settlement"* would pass by never refusing anything. So the
     * promotion became an assertion in place, which is the one shape that cannot decay.
     *
     * IT ALSO STILL CHECKS THE MIGRATION FILE, not just the table, for the reason
     * `SecurityTestCase::assertCurrencyRatesIsMigrated()` records: a table a test typed is a
     * fabricated schema, and a suite green against one is worse than a red one.
     */
    private function assertTheMechanismIsMigrated(): void
    {
        $this->assertFileExists(base_path(self::MIGRATION),
            'the collection-events migration is gone. `CodSettlementRule::mechanismIsAvailable()` '
            . 'is keyed on this table, so without it every case that calls this method stops '
            . 'measuring a refusal and starts measuring an absence -- while still passing.');

        $this->assertTrue(Schema::hasTable(CodCollectionService::TABLE),
            'the migration exists and the table does not, so `RefreshDatabase` is not running it. '
            . 'Check it is discoverable: Laravel globs `database/migrations/*_*.php` '
            . 'NON-recursively, which is why the GATE F draft under `_gate_f_pending/` never ran.');
    }

    /**
     * A merchant holding `Manage Order`, their store with a provisioned wallet, and one COD order.
     *
     * `final_price` is 250.00 and is the figure a collection has to match, because settlement is
     * "the cash collected equals what is owed" and an amount assertion against 0 is vacuous.
     *
     * @return array{0: User, 1: Store, 2: Order}
     */
    private function codOrder(array $overrides = []): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $store->id;
        $merchant->save();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');

        $order = $this->makeOrder($store, array_merge([
            'delivered_status' => HomeController::ORDER_STATUS_PENDING,
            'payment_status' => 'Unpaid',
            'payment_type' => 'cod',
            'final_price' => 250.00,
            'product_price' => 250.00,
            'product_json' => '[]',
            'return_status' => 0,
        ], $overrides));

        return [User::find($merchant->id), $store, $order];
    }

    /** RAW. `Order` and the wallet models are read raw because `Order` is `Cachable`. */
    private function walletBalance(Store $store): float
    {
        return round((float) DB::table('store_wallets')->where('store_id', $store->id)->value('available_balance'), 2);
    }

    private function storedPaymentStatus(Order $order): string
    {
        return (string) DB::table('orders')->where('id', $order->id)->value('payment_status');
    }

    /**
     * A COURIER THE ORDER'S OWN STORE REALLY EMPLOYS, created on demand and reused.
     *
     * `collector_id` USED TO BE THE LITERAL `7` IN EVERY EVENT HERE, AND THAT WAS THE WHOLE OF THE
     * FINDING `refusalFor()`'s collector resolution closes: nothing resolved the id against any
     * table, so `7` named nobody and the collector-liability trail the owner's 2026-10-24 decision
     * asks to preserve recorded a courier who does not exist. Every case that records a collection
     * now names a real `delivery_boys` row of the order's store, which is a fixture STRENGTHENING:
     * against the old fixture an existence rule could be deleted and this file would not notice.
     */
    private function aCourierOf(Order $order): DeliveryBoy
    {
        $existing = DeliveryBoy::withoutGlobalScopes()
            ->where('store_id', $order->store_id)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $ownerId = (int) DB::table('stores')->where('id', $order->store_id)->value('created_by');

        return DeliveryBoy::create([
            'name' => 'Courier for store ' . $order->store_id,
            'email' => 'courier-' . $order->store_id . '-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'created_by' => $ownerId,
            'store_id' => $order->store_id,
        ]);
    }

    /**
     * The four approved fields, in the shape `CodCollectionService` enforces.
     *
     * **A COURIER COLLECTION ENTERED BY A MERCHANT, WHICH SINCE `J270` RECORDS BUT DOES NOT
     * SETTLE** -- and that is the point of keeping it, not a defect in it. The owner's ruling of
     * 2026-12-03 requires a courier collection to be *"confirmation attributable to the
     * authenticated and authorized courier actually assigned to the order"*, so this event is
     * written into the collector-liability trail and reads as PENDING:
     * `CodSettlementRule::REASON_COURIER_NOT_SELF_CONFIRMED`. Every case here that asserts a
     * REFUSAL or a successful RECORDING is unaffected and keeps using it.
     *
     * A CASE THAT ASSERTS A CREDIT MUST USE {@see self::approvedMerchantEvent()} INSTEAD. Do not
     * "fix" such a case by making this helper settle again: that would be reverting the ruling
     * inside a fixture, which is the shape this project records as a test passing for the wrong
     * reason. `CodCollectorAuthorityTest` drives the courier path properly, through the courier's
     * own door.
     */
    private function approvedEvent(Order $order, array $overrides = []): array
    {
        return array_merge([
            'collector_type' => 'courier',
            'collector_id' => $this->aCourierOf($order)->id,
            'amount' => (float) $order->final_price,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'signed delivery note 4471',
        ], $overrides);
    }

    /**
     * THE SAME FIELDS FOR THE COLLECTOR THE MERCHANT PANEL MAY ACTUALLY ATTEST. `J270`.
     *
     * *"Merchant-collected: authorized merchant-side collection confirmation with traceable
     * evidence reference."* The collector is the store's own owner, which
     * `CodCollectionService::collectorDoesNotBelongToThisStore()` resolves against `stores
     * .created_by`, and the recorder kind is written by the door as the literal `'user'` -- so this
     * is the one shape a merchant posting to `/cod-collection` can get settled, and it is what the
     * owner authorises.
     *
     * THE EVIDENCE CARRIES A DIGIT RUN, which the traceable-reference floor requires
     * ({@see \App\Services\CodSettlementRule::evidenceCarriesATraceableReference()}).
     */
    private function approvedMerchantEvent(Order $order, array $overrides = []): array
    {
        $ownerId = (int) DB::table('stores')->where('id', $order->store_id)->value('created_by');

        $this->assertGreaterThan(0, $ownerId, 'premise: the order\'s store has an owner, whom the '
            . 'merchant-side collection rule resolves the collector against. Without one every '
            . 'case below would be measuring a fixture fault.');

        return array_merge([
            'collector_type' => 'merchant',
            'collector_id' => $ownerId,
            'amount' => (float) $order->final_price,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'cash receipt 4471',
        ], $overrides);
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * PREMISE: the approved rule really is the one being asked. If `codMayBeSettled()` were to
     * start answering true without an event, every refusal below would pass for the wrong reason.
     */
    #[Test]
    public function test_premise_the_approved_rule_refuses_a_cod_order_with_no_event(): void
    {
        [, , $order] = $this->codOrder();

        $this->assertFalse(
            app(\App\Services\PaymentVerificationService::class)->codMayBeSettled($order, null),
            'PREMISE: the owner-approved predicate now settles a COD order with NO collection '
            . 'event. That is the 2026-10-24 decision reversed, and it is a bigger finding than '
            . 'anything in this file.'
        );
    }

    /**
     * PREMISE: the door still moves the wallet for an order the rule has nothing to say about.
     *
     * Without this, every "the wallet did not move" assertion below is satisfied by a door that
     * moves no money for anybody — the first of the skill's seventeen ways a test passes for the
     * wrong reason.
     */
    #[Test]
    public function test_premise_the_same_door_still_credits_a_gateway_order(): void
    {
        [$merchant, $store, $order] = $this->codOrder(['payment_type' => 'stripe']);

        $this->assertSame(0.00, $this->walletBalance($store), 'premise: nothing credited yet.');

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame(250.00, $this->walletBalance($store),
            'PREMISE: the panel door no longer credits a GATEWAY order either, so the COD '
            . 'refusals below say nothing about COD. Whatever gate was added is too wide: `J57` '
            . 'and the 2026-10-24 decision are about CASH ON DELIVERY.');
    }

    // =============================================================================================
    //  PART 2 — THE CREDIT GATE. This is the money half of `J57` and it is live TODAY.
    // =============================================================================================

    /**
     * **INVERTS `CodPaidAfterCreationTest`'s measured finding.** A merchant's bare assertion no
     * longer credits the wallet for cash nobody recorded collecting.
     *
     * Driven through the real panel route, with the real observer and the real financial service,
     * and the wallet read raw.
     */
    #[Test]
    public function test_a_bare_paid_on_a_cod_order_credits_nothing(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        $this->assertSame(0.00, $this->walletBalance($store), 'premise: nothing credited yet.');

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame(0.00, $this->walletBalance($store),
            'J57: a COD order with no authoritative cash-collection evidence CREDITED the store '
            . 'wallet. The owner ruled that COD settlement must not be represented as completed '
            . 'without such evidence, and the 2026-10-24 decision says Delivered "must never, by '
            . 'itself, mark COD as Paid or credit a merchant wallet".');
    }

    /** Every spelling of cash on delivery, because measuring one arm proves nothing about the other. */
    #[Test]
    public function test_the_credit_gate_covers_every_cash_on_delivery_spelling(): void
    {
        foreach (['cod', 'COD', 'cash_on_delivery', '  cod  '] as $spelling) {
            [$merchant, $store, $order] = $this->codOrder(['payment_type' => $spelling]);

            $this->actingAs($merchant)->post('/order-payment-status', [
                'order_id' => $order->id,
                'payment_status' => 'Paid',
            ])->assertOk();

            $this->assertSame(0.00, $this->walletBalance($store),
                sprintf('payment_type %s was credited with no collection event. The gate reads '
                    . 'PaymentVerificationService::isCashOnDelivery(), which normalises every '
                    . 'spelling the platform recognises.', json_encode($spelling)));
        }
    }

    /**
     * AND THE REFUSAL IS RECONSTRUCTIBLE. A withheld credit that leaves no trace is indistinguishable
     * from a credit that never ran, which is what made `GAP-257` survive.
     *
     * **RE-POINTED ON 2026-12-04, AND THE REASON IS A REAL CHANGE IN THE PRODUCT RATHER THAN A
     * TEST REPAIR.** This case used to drive `/order-payment-status` and read the log the CREDIT
     * writes. That worked only because the door let the column reach `Paid`, which fired
     * `OrderObserver::updated()` and took the credit as far as its own refusal. Now that
     * `cod_collection_events` is migrated the DOOR refuses first, so the credit is never attempted
     * from that route and the line this case asserts is never written -- the case failed with *"the
     * credit was withheld with no log line"* against a product that had just got STRICTER.
     *
     * So the two layers are now asserted where each one is actually reached:
     *
     *   - **the door's log** -- `test_the_refused_settlement_is_logged_at_the_door_with_its_reason`,
     *     below;
     *   - **the credit's log** -- here, on the CREATION path, which is where a COD credit is still
     *     genuinely attempted and withheld (`OrderObserver::created()` ->
     *     `OrderFinancialService::createForOrder()`). That path has no door in front of it: a
     *     module writer or a future COD-statement importer creating a `cod` + `Paid` row reaches
     *     the credit directly, which is the whole reason the guard lives at the credit and not
     *     only at the doors.
     *
     * **THE CREDIT GUARD IS NOW A SECOND LINE OF DEFENCE WITH NO MERCHANT DOOR REACHING IT, AND
     * THAT IS WORTH STATING RATHER THAN QUIETLY LOSING.** `J20`'s lesson is that a rule written in
     * one caller is bypassable through another; the door gate and the credit gate read the same
     * `CodSettlementRule`, so they cannot drift, and the credit one keeps answering for every
     * writer that is not one of the two doors.
     */
    #[Test]
    public function test_the_withheld_credit_is_logged_with_its_reason(): void
    {
        $lines = [];
        \Illuminate\Support\Facades\Log::listen(function ($message) use (&$lines) {
            $lines[] = [(string) $message->level, (string) $message->message, (array) $message->context];
        });

        /* The listener is armed BEFORE the order exists, because the credit is attempted by
           `OrderObserver::created()` -- i.e. during this call and not after it. */
        [, $store, $order] = $this->codOrder(['payment_status' => 'Paid']);

        $this->assertSame(0.00, $this->walletBalance($store),
            'premise: the credit really was withheld, so the log assertion below is about a '
            . 'refusal and not about a credit that quietly succeeded.');

        $matched = array_values(array_filter($lines, static fn ($l) => str_contains(
            $l[1], 'Refused to credit a cash-on-delivery order'
        )));

        $this->assertNotEmpty($matched,
            'the credit was withheld with no log line, so an operator cannot tell a refusal from '
            . 'an observer that never ran. Lines seen: ' . json_encode(array_column($lines, 1)));

        $this->assertSame((int) $order->id, (int) ($matched[0][2]['order_id'] ?? 0),
            'the refusal names the order it refused.');
        $this->assertArrayHasKey('reason', $matched[0][2],
            'the refusal names WHY, so a reader can tell "no event recorded" from "the recorded '
            . 'event does not settle this order".');
    }

    /**
     * **AND THE DOOR'S OWN REFUSAL IS LOGGED TOO, WHICH IS THE LAYER A MERCHANT NOW MEETS.**
     * `P04-COD-01`, 2026-12-04.
     *
     * The merchant sees a sentence that deliberately does NOT name the reason -- which courier is
     * assigned, whether they have confirmed, is another principal's conduct and
     * `refusalForAssertedSettlement()` says so in terms. The operator answering *"why can I not
     * mark this paid"* therefore has nothing to go on unless the door records it, so this is the
     * same argument as the case above, one layer out.
     *
     * THE REASON IS ASSERTED AS A FIELD AND NOT AS A SENTENCE: `CodSettlementRule`'s reason
     * constants are an enumeration and the merchant-facing message is a two-way collapse of them
     * (`RECORDED_BUT_NOT_AUTHORITATIVE` -> "pending", everything else -> "evidence required"), so
     * the log is the only place the specific reason survives.
     */
    #[Test]
    public function test_the_refused_settlement_is_logged_at_the_door_with_its_reason(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, , $order] = $this->codOrder();

        $lines = [];
        \Illuminate\Support\Facades\Log::listen(function ($message) use (&$lines) {
            $lines[] = [(string) $message->level, (string) $message->message, (array) $message->context];
        });

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame('Unpaid', $this->storedPaymentStatus($order),
            'premise: the door really refused, so the log assertion below is about a refusal.');

        $matched = array_values(array_filter($lines, static fn ($l) => str_contains(
            $l[1], 'COD settlement refused'
        )));

        $this->assertNotEmpty($matched,
            'the door refused a merchant\'s settlement and recorded nothing. The merchant is shown '
            . 'a sentence that withholds the reason on purpose, so with no log line an operator '
            . 'cannot answer their question at all. Lines seen: '
            . json_encode(array_column($lines, 1)));

        $this->assertSame((int) $order->id, (int) ($matched[0][2]['order_id'] ?? 0),
            'the refusal names the order it refused.');

        $this->assertSame('cod', (string) ($matched[0][2]['payment_type'] ?? ''),
            'the refusal names the payment type, which is what tells an operator reading the log '
            . 'that this was the COD rule and not one of the three refusals above it in the same '
            . 'handler.');

        $this->assertSame('Paid', (string) ($matched[0][2]['new_payment_status'] ?? ''),
            'the refusal names the transition that was asked for.');
    }

    // =============================================================================================
    //  PART 1 + 3 — THE WORKFLOW, DRIVEN END TO END AGAINST THE OWNER-RECONCILED SCHEMA
    // =============================================================================================

    /**
     * **THE WHOLE WORKFLOW.** Record a verified collection through the merchant's own door, then
     * settle — and the wallet moves.
     *
     * This is what "complete the approved collection and settlement workflow" means, and it is a
     * measurement rather than a claim: the table comes from the draft, the event goes through the
     * recording route, and the credit comes out of the real financial service.
     */
    #[Test]
    public function test_a_recorded_verified_collection_settles_the_order_and_credits_the_wallet(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, $store, $order] = $this->codOrder();

        /*
         * A MERCHANT-SIDE COLLECTION, AND IT CHANGED FROM A COURIER ONE FOR THE OWNER'S `J270`
         * RULING RATHER THAN TO MAKE THIS CASE PASS. A merchant posting a COURIER collection is
         * now recorded and left PENDING -- *"An unconfirmed collection may remain pending, but must
         * not be represented as settled"* -- so the credit this case measures is only available
         * through the collector the merchant panel may attest. The courier path is driven properly,
         * through the courier's own door, by `CodCollectorAuthorityTest`.
         */
        $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedMerchantEvent($order)
        ))->assertOk()->assertJson(['status' => true]);

        $this->assertSame(1, (int) DB::table(CodCollectionService::TABLE)
            ->where('order_id', $order->id)->where('store_id', $store->id)->count(),
            'the recording door wrote no event, so the settlement below would be measuring the '
            . 'absence of a gate rather than the presence of a workflow.');

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame('Paid', $this->storedPaymentStatus($order),
            'the door refused a COD settlement that IS supported by a verified collection event. '
            . 'The gate must require evidence, not refuse COD.');

        $this->assertSame(250.00, $this->walletBalance($store),
            'a verified, full-amount, evidenced collection did not credit the merchant. The gate '
            . 'is refusing the thing the owner approved as the settlement trigger.');
    }

    /**
     * ONCE THE MECHANISM IS AVAILABLE, THE DOOR REQUIRES THE EVENT rather than taking a merchant's
     * word for it — which is the half that stops the recording surface being optional.
     */
    #[Test]
    public function test_once_the_mechanism_is_available_the_door_refuses_an_unevidenced_settlement(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, $store, $order] = $this->codOrder();

        $response = $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ]);

        $response->assertOk();

        $this->assertSame('Unpaid', $this->storedPaymentStatus($order),
            'with the approved mechanism AVAILABLE, a merchant still moved a COD order to Paid '
            . 'with no collection event. The merchant now has a route to record one, so there is '
            . 'no capability to preserve here.');

        $this->assertSame(0.00, $this->walletBalance($store), 'and nothing was credited.');

        $this->assertFalse((bool) $response->json('status'),
            'the refusal must be visible to the caller in this door\'s own envelope.');

        /*
         * AND THE SENTENCE IS THE RIGHT ONE FOR THIS REASON -- `J270`, 2026-12-03. With NOTHING
         * recorded, *"Record the cash collection before marking this order paid"* is exactly the
         * action the merchant should take. The sibling case below measures the other sentence, for
         * a collection that IS recorded; before the ruling this door gave this one for both, which
         * told a merchant to do the thing they had just done.
         *
         * NO CATALOGUE ENTRY EXISTS FOR EITHER SENTENCE, so `__()` answers with the key and the
         * envelope carries the constant verbatim -- asserted rather than assumed, because adding
         * an `en.json` entry later would change this reading without changing the code.
         */
        $this->assertSame(CodSettlementRule::MESSAGE_EVIDENCE_REQUIRED, $response->json('message'),
            'the door refused a settlement with no collection event, but did not tell the merchant '
            . 'to record one. This door\'s envelope is what the order detail page shows.');
    }

    /**
     * AND A COLLECTION THAT IS RECORDED BUT NOT YET CONFIRMED GETS THE OTHER SENTENCE. `J270`.
     *
     * THE DEFECT THIS CLOSES, which the ruling created and which is invisible to a status-code
     * assertion. After 2026-12-03 a merchant may record a COURIER's collection -- *"An unconfirmed
     * collection may remain pending, but must not be represented as settled"* keeps the
     * collector-liability trail open -- and the settlement is then refused until that courier
     * confirms it themselves. The door's single sentence said *"Record the cash collection before
     * marking this order paid"*, i.e. it told the merchant to repeat the action they had just
     * completed successfully. A refusal a merchant cannot act on is the same defect as no refusal.
     *
     * DRIVEN THROUGH BOTH REAL ROUTES, not through the rule class: the recording door writes
     * `recorded_by_type` as its own literal and the payment door selects the sentence, so a unit
     * assertion on the enumeration (`CodCollectorAuthorityTest`) cannot see either half.
     *
     * THE MONEY HALF IS ASSERTED TOO. The point of the pending state is that it is NOT settled, so
     * a nicer sentence arriving with a credit would be far worse than the sentence it replaced.
     */
    #[Test]
    public function test_a_recorded_but_unconfirmed_collection_is_refused_as_pending_not_as_missing(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, $store, $order] = $this->codOrder();

        // A merchant recording the COURIER's collection: written, and left pending on purpose.
        $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order)
        ))->assertOk()->assertJson(['status' => true]);

        $this->assertSame(1, (int) DB::table(CodCollectionService::TABLE)
            ->where('order_id', $order->id)->count(),
            'premise: the event really was recorded. If the recording door had refused it, the '
            . 'sentence below would be the no-event one and this case would pass for the wrong '
            . 'reason -- which is exactly the shape this file warns about elsewhere.');

        $response = $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ]);

        $response->assertOk();

        $this->assertSame(CodSettlementRule::MESSAGE_CONFIRMATION_PENDING, $response->json('message'),
            'the door told a merchant to record a cash collection they HAD just recorded. The '
            . 'refusal is correct -- the courier has not confirmed it -- but the sentence names an '
            . 'action that is already done, so the merchant has no way to act on it.');

        $this->assertFalse((bool) $response->json('status'), 'and it is still a refusal.');

        $this->assertSame('Unpaid', $this->storedPaymentStatus($order),
            'a collection recorded by somebody other than the courier who took the cash settled '
            . 'the order. *"No wallet credit or financial settlement without authoritative '
            . 'evidence."*');

        $this->assertSame(0.00, $this->walletBalance($store),
            'and nothing was credited. A clearer sentence arriving together with a credit would be '
            . 'worse than the vague sentence it replaced.');
    }

    /**
     * **AND WHERE THE MIGRATION HAS NOT BEEN EXECUTED THE COLUMN WRITE IS STILL PRESERVED. THAT IS
     * `J20`, NOT AN OMISSION — AND IT IS PRODUCTION'S STATE TODAY.**
     *
     * `J20` (2026-11-29) ruled on the adjacent question and its words are in
     * `markFinancialAsPaid()`: *"NOTHING IS REFUSED AT THE DOOR ... a genuine late payment on a
     * settled order HAS to stay recordable, because refusing it is the regression the settled-order
     * echo fix exists to close. What is withheld is the WALLET CREDIT."*
     *
     * The same applies with one extra reason: where `cod_collection_events` does not exist a
     * merchant has NO route to record a collection, so refusing the column write would remove a
     * legitimate action and leave nothing in its place. `OWNER-DECISION-PACKAGE.md`'s `J57` entry
     * measured that trade and called it "a worse product than the hole". The money harm is closed
     * by the credit gate above, which needs no table.
     *
     * **THE TABLE IS DROPPED HERE ON PURPOSE, AND THIS IS NOT A CONTRIVANCE.** `P04-COD-01`
     * migrated the table on 2026-12-04 under an authorisation that says, verbatim, *"No production
     * execution is authorized"* — so production, and every environment whose migrations have not
     * been run, IS this environment. Without this case that behaviour would have no coverage at
     * all the moment the suite started migrating the table, and the branch in
     * `refusalForAssertedSettlement()` that answers null while the mechanism is unavailable would
     * be deletable with every test still green. The drop is inside the per-test transaction and
     * `RefreshDatabase` rolls it back.
     *
     * RENAMED from `test_while_the_mechanism_is_unavailable_...`, because "while" said the
     * mechanism was unavailable everywhere and it is now unavailable only where the migration has
     * not run.
     */
    #[Test]
    public function test_where_the_migration_has_not_run_the_column_write_is_preserved(): void
    {
        Schema::drop(CodCollectionService::TABLE);

        $this->assertFalse(CodSettlementRule::mechanismIsAvailable(),
            'premise: the rule still reports the mechanism as available after its table was '
            . 'dropped, so this case would be measuring the migrated state twice. '
            . '`mechanismIsAvailable()` reads `Schema::hasTable()` through '
            . '`CodCollectionService::isAvailable()`; if it has started caching, this case needs '
            . 'to clear that cache rather than be deleted.');

        [$merchant, , $order] = $this->codOrder();

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame('Paid', $this->storedPaymentStatus($order),
            'the door refused the column write in an environment where a merchant has no route to '
            . 'record a collection. That removes a legitimate action and replaces it with nothing '
            . '— the closure-by-disablement the owner refused in `J57` — and it is what a '
            . 'production database would do on the day the gate was deployed without the '
            . 'migration.');
    }

    /**
     * **A COD ORDER CAN STILL BE MOVED BACK TO `Unpaid`, EVEN ONCE THE MECHANISM IS AVAILABLE.**
     *
     * ADDED BY THE INDEPENDENT REVIEW, which found that nothing caught a mutation removing the
     * door gate's `Paid`-only guard. Without that guard the gate also judges the REVERSE
     * transition, and a COD order wrongly marked paid could never be corrected — a merchant locked
     * out of fixing their own mistake, which is the opposite of what `J57` asks for.
     */
    #[Test]
    public function test_a_cod_order_can_still_be_moved_back_to_unpaid(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, , $order] = $this->codOrder(['payment_status' => 'Paid']);

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Unpaid',
        ])->assertOk();

        $this->assertSame('Unpaid', $this->storedPaymentStatus($order),
            'the gate refused the REVERSE transition, so a COD order wrongly marked paid cannot be '
            . 'corrected. The rule speaks about asserting SETTLEMENT; `Unpaid` asserts the absence '
            . 'of it and needs no evidence.');
    }

    /**
     * **AN EVENT THAT DOES NOT SETTLE THE ORDER REFUSES THE CREDIT, AND THE ROW IS WRITTEN RAW ON
     * PURPOSE.**
     *
     * ADDED BY THE INDEPENDENT REVIEW. The recording door already refuses a short or over
     * collection, so no such row can arrive through the product — which is exactly why nothing
     * caught a mutation removing this leg of the rule, and why the leg still matters: it guards
     * rows that predate the rule, and rows a future COD-statement importer writes (section 04-D
     * bullet 8, blocked under `D-15`).
     *
     * The insert is raw and deliberately bypasses `CodCollectionService`'s write rules, because
     * reproducing a legacy row is the scenario and the service is what refuses it today.
     *
     * **THE RECORDER-LESS VARIANT OF THIS ROW IS NO LONGER WRITABLE AT ALL, AND THAT IS A SCHEMA
     * FACT FOUND BY THIS CASE.** Until 2026-12-04 this fixture carried `'recorded_by' => null`,
     * which the GATE F draft's nullable column accepted. `P04-COD-01`'s migration makes
     * `recorded_by` and `recorded_by_type` `NOT NULL`, so the insert now raises an integrity
     * violation -- i.e. a collection attributable to NOBODY cannot be stored, which is what
     * `CodCollectionService::rejectionReason()` already refused at the door and what
     * `CodSettlementRule::collectorAuthorityRefusal()` refuses at the credit. Three layers, and
     * this case keeps the only one of them that a raw write can reach.
     *
     * So the row below names a real recorder. The scenario is unchanged: what makes it a legacy row
     * is that the AMOUNT does not settle the order, not that nobody entered it.
     */
    #[Test]
    public function test_a_legacy_event_that_does_not_settle_the_order_refuses_the_credit(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, $store, $order] = $this->codOrder();

        DB::table(CodCollectionService::TABLE)->insert([
            'order_id' => (int) $order->id,
            'store_id' => $store->id,
            'collector_type' => 'courier',
            'collector_id' => $this->aCourierOf($order)->id,
            /* 240.00 against a 250.00 order: a PARTIAL collection, which this product has no record
               shape for and must never read as settlement. */
            'amount' => 240.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'signed delivery note 4471',
            /* A real recorder, because the column is NOT NULL since `P04-COD-01`. The docblock
               above records what this used to be and why the change is the schema working. */
            'recorded_by' => (int) $merchant->id,
            'recorded_by_type' => 'user',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            \App\Services\CodSettlementRule::REASON_EVENT_DOES_NOT_SETTLE,
            \App\Services\CodSettlementRule::refusalForCredit($order),
            'a recorded collection of 240.00 was read as settling a 250.00 order. The reason is '
            . 'asserted and not merely "it refused": a mutant that changes WHICH rule refuses is '
            . 'invisible to a test that asks only whether.'
        );

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame(0.00, $this->walletBalance($store),
            'and the wallet moved on a partial collection.');
    }

    /**
     * **THE MERCHANT'S SCREEN MUST NOT REPORT A REFUSAL AS A SUCCESS.** Found by the independent
     * review of this change, not by its tests.
     *
     * `order_payment_status` answers HTTP 200 for a refusal as well as for a write — deliberately,
     * because a 401 force-logs-out the shipped app and a 409 is a contract change — and the order
     * detail page's `#payment_status` handler had **no `error` callback and no `data.status`
     * check**, passing `'success'` unconditionally. So the refusal sentence would have appeared in
     * a GREEN toast while the select kept showing `Paid` and the column stayed `Unpaid`: P1-PLT-08's
     * defect in the mirror, where that one showed the merchant nothing and this one would have
     * confirmed something that did not happen.
     *
     * ASSERTED ON THE SOURCE, with Blade comments stripped so the paragraph above cannot satisfy
     * it — this project's censuses have been satisfied by prose about the thing they measure eight
     * times. The branch's BEHAVIOUR needs a browser, which is this file's own limit and is stated
     * rather than implied.
     */
    #[Test]
    public function test_the_order_screen_reports_a_refused_payment_status_as_an_error(): void
    {
        $view = (string) file_get_contents(base_path('resources/views/order/view.blade.php'));
        $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $view);

        $handler = strstr($code, "on('change', '#payment_status'");
        $this->assertNotFalse($handler,
            'the `#payment_status` change handler is gone from the order detail page, so this '
            . 'assertion measures nothing. If the control moved, re-point this case.');

        $handler = substr($handler, 0, (int) strpos($handler, "on('change', '#delivery_boy'"));

        $this->assertStringContainsString('data.status === false', $handler,
            'the payment-status handler does not read `data.status`, so the J57 refusal -- HTTP 200 '
            . 'with `status: false` -- is shown to the merchant as a SUCCESS carrying the refusal '
            . 'sentence. Answer it as an error, as the sibling `#delivery_boy` handler does.');

        $this->assertStringContainsString('error: function', $handler,
            'the payment-status handler has no `error` callback, so the 403 the policy throws '
            . 'shows the merchant nothing -- P1-PLT-08, which the sibling handler already fixed.');

        $this->assertStringContainsString('data-ss-last-value', $code,
            'the select no longer carries its stored value, so the reset on a refusal cannot put it '
            . 'back on the FIRST refusal and the merchant is left believing a status the column does '
            . 'not hold.');
    }

    // =============================================================================================
    //  THE RECORDING DOOR'S OWN RULES
    // =============================================================================================

    /**
     * THE FOUR APPROVED FIELDS ARE EACH REQUIRED, AND EACH REFUSAL NAMES ITS OWN REASON.
     *
     * Keyed on the REASON and not on the status, because "no event was written" is also what a
     * crash, a validator and a missing table produce — the fourteenth of the skill's seventeen.
     */
    #[Test]
    public function test_the_recording_door_refuses_an_event_missing_any_approved_field(): void
    {
        $this->assertTheMechanismIsMigrated();

        $cases = [
            'collector_type' => ['collector_type' => 'warehouse'],
            'collector_id' => ['collector_id' => 0],
            'amount' => ['amount' => 0],
            'collected_at' => ['collected_at' => ''],
            'evidence' => ['evidence' => '   '],
        ];

        foreach ($cases as $field => $override) {
            [$merchant, $store, $order] = $this->codOrder();

            $response = $this->actingAs($merchant)->post('/cod-collection', array_merge(
                ['order_id' => $order->id],
                $this->approvedEvent($order, $override)
            ));

            $this->assertFalse((bool) $response->json('status'),
                sprintf('an event with a bad `%s` was accepted.', $field));

            $this->assertStringContainsString($field, (string) $response->json('message'),
                sprintf('the refusal for `%s` does not name the field, so a merchant cannot tell '
                    . 'which of the four the event is missing — and nor can a mutant that changes '
                    . 'WHICH rule refuses rather than whether.', $field));

            $this->assertSame(0, (int) DB::table(CodCollectionService::TABLE)
                ->where('order_id', $order->id)->count(),
                sprintf('a refused `%s` still wrote an event row.', $field));

            /*
             * THE CONTROL, after every refusal: the same fixture with the field put back IS
             * accepted. Without it a refusal assertion holds whatever the rule does — the
             * thirteenth way a test passes for the wrong reason.
             */
            [$merchant2, , $order2] = $this->codOrder();

            $this->actingAs($merchant2)->post('/cod-collection', array_merge(
                ['order_id' => $order2->id],
                $this->approvedEvent($order2)
            ))->assertJson(['status' => true], sprintf(
                'the control for `%s` was refused too, so this fixture cannot record an event at '
                . 'all and the refusal above measured nothing.', $field));

            unset($store);
        }
    }

    /**
     * A SHORT COLLECTION IS NOT A SETTLEMENT. Partial collection is a concept this product does
     * not have — the draft's own unique index on `order_id` says so in terms — so an amount that
     * does not settle the order must be refused rather than written as if it were a full one.
     */
    #[Test]
    public function test_a_collection_that_does_not_settle_the_order_is_refused(): void
    {
        $this->assertTheMechanismIsMigrated();

        foreach (['short' => 249.00, 'over' => 251.00] as $label => $amount) {
            [$merchant, , $order] = $this->codOrder();

            $response = $this->actingAs($merchant)->post('/cod-collection', array_merge(
                ['order_id' => $order->id],
                $this->approvedEvent($order, ['amount' => $amount])
            ));

            $this->assertFalse((bool) $response->json('status'),
                sprintf('a %s collection of %.2f against a 250.00 order was recorded.', $label, $amount));

            $this->assertSame(0, (int) DB::table(CodCollectionService::TABLE)
                ->where('order_id', $order->id)->count(),
                sprintf('a %s collection wrote a row.', $label));
        }
    }

    /**
     * THE RECORDING DOOR IS TENANT-SCOPED, AND `Order` IS NOT IN `scoped_models` SO THE GLOBAL
     * SCOPE IS NOT THE CHECK.
     *
     * A merchant naming ANOTHER store's order id must record nothing — and the predicate must be
     * the authenticated principal's store, never a `store_id` the caller also supplies.
     */
    #[Test]
    public function test_a_merchant_cannot_record_a_collection_against_another_stores_order(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$attacker, , ] = $this->codOrder();
        [, $victimStore, $victimOrder] = $this->codOrder();

        $response = $this->actingAs($attacker)->post('/cod-collection', array_merge(
            ['order_id' => $victimOrder->id, 'store_id' => $victimStore->id],
            $this->approvedEvent($victimOrder)
        ));

        /*
         * 403 EXACTLY, AND NOT `assertContains([403, 404])` -- WHICH IS HOW THIS CASE PASSED
         * BEFORE THE ROUTE EXISTED. A 404 is what a MISSING ROUTE answers, so admitting it made
         * the assertion satisfiable by the absence of the thing under test: the skill's second way
         * a test passes for the wrong reason, met in this very file. The policy's refusal is 403
         * (`Illuminate\Auth\Access\AuthorizationException` from `$this->authorize()`), and
         * `test_the_recording_door_refuses_legibly_where_the_migration_has_not_run` is the control that
         * the route is reachable at all.
         */
        $this->assertSame(403, $response->status(),
            'a merchant reached another store\'s order through the collection door. Expected the '
            . 'policy\'s 403; got ' . $response->status() . ' ' . $response->getContent());

        $this->assertSame(0, (int) DB::table(CodCollectionService::TABLE)
            ->where('order_id', $victimOrder->id)->count(),
            'an event was recorded against another store\'s order.');
    }

    /** AND A COLLECTION IS ONLY MEANINGFUL FOR A COD ORDER. */
    #[Test]
    public function test_the_recording_door_refuses_a_non_cod_order(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, , $order] = $this->codOrder(['payment_type' => 'stripe']);

        $response = $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order)
        ));

        $this->assertFalse((bool) $response->json('status'),
            'a cash-collection event was recorded against a card order. "Cash on delivery" is '
            . 'what the 2026-10-24 decision is about; an event elsewhere records a collection '
            . 'that did not happen.');
    }

    /**
     * WITHOUT THE PERMISSION, NOTHING. Keyed on the refusal the POLICY produces, not on "no row
     * was written" — which a 404, a validator or a missing table would also satisfy.
     */
    #[Test]
    public function test_the_recording_door_refuses_a_merchant_without_manage_order(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, $store, $order] = $this->codOrder();

        $outsider = $this->makeMerchant();
        $outsider->current_store = $store->id;
        $outsider->save();

        $response = $this->actingAs(User::find($outsider->id))->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order)
        ));

        $this->assertSame(403, $response->status(),
            'a merchant holding no `Manage Order` ability recorded a cash collection. Got '
            . $response->status());

        $this->assertSame(0, (int) DB::table(CodCollectionService::TABLE)
            ->where('order_id', $order->id)->count(), 'and it wrote a row.');
    }

    /**
     * AND WHERE THE MIGRATION HAS NOT RUN THE DOOR SAYS SO rather than reporting success it did
     * not achieve. The route exists, is authorised, and refuses with the gate's name in it — which
     * is what makes the remaining act legible instead of a silent no-op.
     *
     * **THE TABLE IS DROPPED FOR THIS CASE, FOR THE REASON `test_where_the_migration_has_not_run_the_column_write_is_preserved`
     * GIVES:** the 2026-12-04 authorisation says *"No production execution is authorized"*, so
     * production is exactly this environment and this sentence is live product behaviour there.
     * Deleting the case because the suite now migrates the table would have left
     * `MESSAGE_MECHANISM_UNAVAILABLE` and the `isAvailable()` branch of
     * `CodCollectionController::store()` with no coverage at all, in the window where they are the
     * only thing a production merchant would see.
     *
     * THE 404 ASSERTION IS KEPT AND IS NOT REDUNDANT: it is this file's control that
     * `/cod-collection` is a real route, and two other cases cite it as such.
     */
    #[Test]
    public function test_the_recording_door_refuses_legibly_where_the_migration_has_not_run(): void
    {
        Schema::drop(CodCollectionService::TABLE);

        $this->assertFalse(CodSettlementRule::mechanismIsAvailable(),
            'premise: the mechanism still reports as available after its table was dropped, so '
            . 'this case would be measuring the migrated state instead of the unmigrated one.');

        [$merchant, , $order] = $this->codOrder();

        $response = $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order)
        ));

        $this->assertNotSame(404, $response->status(),
            'the recording route does not exist, so the workflow has no entry point and every '
            . '"it was refused" assertion in this file is satisfied by a missing route.');

        $this->assertFalse((bool) $response->json('status'),
            'the door reported success while it could not store anything.');

        $this->assertStringContainsString('GATE F', (string) $response->json('message'),
            'the refusal does not name the gate, so a merchant and an operator both read it as a '
            . 'bug rather than as the one remaining act.');
    }

    // =============================================================================================
    //  THE EIGHT FINDINGS OF THE POST-MERGE REVIEW
    // =============================================================================================

    /**
     * FINDING 8 — RECORDED RATHER THAN FIXED, AND THE RECORD IS MEASURED SO IT CANNOT DECAY.
     *
     * The `#payment_status` handler on `resources/views/order/view.blade.php` reads
     * `data.status === false`, which is what makes the `J57` refusal — HTTP 200 with
     * `status: false` — reach the merchant as an error. **The sibling `#delivery_boy` handler has an
     * `error:` callback but no `data.status` check at all**, and the review asked whether that is
     * the same defect one surface over. It is not, TODAY, and this case pins the two facts that
     * make it not:
     *
     *   1. `OrderController::order_assign()` answers its one in-band refusal as **HTTP 403**, so
     *      the `error:` callback is what runs and the merchant sees the refusal. There is no live
     *      green-toast-on-refusal.
     *   2. Its vocabulary is the STRINGS `'success'` and `'error'`, not booleans. So the defect
     *      returns the moment that handler grows an HTTP-200 refusal — **and a check copied from
     *      the payment-status handler would be VACUOUS when it did**, because
     *      `data.status === false` never matches the string `'error'`.
     *
     * KEPT AS A PREMISE PIN AND NOT AS A CHANGE. Adding a `data.status` check to a handler whose
     * endpoint cannot send one would be dead code, which is the shape CLAUDE.md records as "a check
     * that can never disagree with the one before it is a trap, not depth". If this case goes red
     * because `order_assign` started refusing with a 200, the fix is a check matching THAT
     * handler's own shape.
     */
    #[Test]
    public function test_the_delivery_boy_handler_is_safe_only_because_its_endpoint_refuses_with_403(): void
    {
        $view = (string) file_get_contents(base_path('resources/views/order/view.blade.php'));
        $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $view);

        $handler = strstr($code, "on('change', '#delivery_boy'");

        $this->assertNotFalse($handler,
            'the `#delivery_boy` change handler is gone from the order detail page. If the control '
            . 'moved, re-point this case rather than deleting it.');

        $handler = substr($handler, 0, (int) strpos($handler, 'function myFunction'));

        $this->assertStringContainsString('error: function', $handler,
            'the delivery-boy handler has lost its `error` callback, so the 403 its endpoint '
            . 'answers now shows the merchant nothing -- P1-PLT-08 returning.');

        /*
         * AND THE ENDPOINT. Driven, because "it answers 403" is a claim about a handler and the
         * whole point of this case is that the view is safe only while that claim holds.
         *
         * THE REFUSAL DRIVEN IS THE HANDLER'S OWN -- a merchant who holds `Manage Order` on their
         * own order naming a driver of somebody else's store -- and NOT the policy's. That matters:
         * `authorize('assign', ...)` throws an `AuthorizationException`, whose 403 carries
         * Laravel's own body and no `status` key at all, so a case driven through the policy would
         * assert nothing about the vocabulary this view has to match. Found by a red run of the
         * first version of this case.
         */
        [$merchant, , $order] = $this->codOrder();
        [, , $otherStoresOrder] = $this->codOrder();

        $refusal = $this->actingAs($merchant)->postJson(route('order.assign'), [
            'order_id' => $order->id,
            'delivery_boy' => $this->aCourierOf($otherStoresOrder)->id,
        ]);

        $this->assertNotSame(200, $refusal->status(),
            'OrderController::order_assign() now refuses IN BAND with HTTP 200. The '
            . '`#delivery_boy` handler has no `data.status` check, so that refusal is being shown '
            . 'to the merchant as a GREEN SUCCESS toast -- which is exactly the defect the '
            . '`#payment_status` handler was fixed for. Add a check matching THIS endpoint\'s own '
            . 'shape: its vocabulary is the strings `success`/`error`, so a `data.status === false` '
            . 'copied from the sibling handler would be vacuous.');

        $this->assertSame(403, $refusal->status(),
            'expected the assignment guard\'s 403; got ' . $refusal->status());

        $this->assertSame('error', $refusal->json('status'),
            'the refusal\'s `status` is no longer the string `error`. The two handlers on this page '
            . 'use DIFFERENT vocabularies -- booleans for payment status, strings here -- and that '
            . 'difference is why a copied check would not work.');
    }

    /**
     * FINDING 1 — THE HANDLER'S `(int)` CAST DEFEATED THE SERVICE'S OWN STRICT PARSE.
     *
     * `collector_id` is validated only `['present']`, and the handler built the event with
     * `(int) $validated['collector_id']`. `(int) ['99']` is **1** and `(int) '7abc'` is **7**, so a
     * posted array recorded collector id 1 and trailing garbage recorded collector 7 — both
     * ACCEPTED, with a false id written into the collector-liability trail the owner's 2026-10-24
     * decision asks to preserve.
     *
     * `amount` was passed UNCAST on the adjacent line and so was genuinely protected
     * (`is_numeric([])` is false). The asymmetry was one character wide, and
     * `CodCollectionService::rejectionReason()`'s own docblock claimed the protection existed,
     * naming the array shape specifically.
     *
     * DRIVEN THROUGH THE REAL DOOR, because the rule was never the broken half:
     * `CodCollectionEventRulesTest::test_the_collector_id_parse_refuses_what_a_cast_would_coerce`
     * is the service-level control and passes either way. Only the door can show the cast.
     *
     * ---------------------------------------------------------------------------------------------
     *  THE FIRST FORM OF THIS CASE COULD NOT TELL WHICH RULE REFUSED, AND ITS ONE WORKING LEG
     *  WORKED BY AN ACCIDENT OF IDS
     * ---------------------------------------------------------------------------------------------
     * An independent review of this change refused it, and the refusal was right twice over. The
     * case posted the literals `['99']`, `'7abc'` and `'7.5'` and asserted only: not 404, `status`
     * false, the message contains `collector_id`, no event row.
     *
     *   1. **BOTH RULES SAY `collector_id`.** With the cast restored, `(int) '7abc'` is `7`,
     *      `rejectionReason()` passes it, and `collectorDoesNotBelongToThisStore()` refuses it as
     *      *"collector_id 7 is not a courier of the store this order belongs to"* -- which contains
     *      `collector_id` just as the parse refusal does. So two of the three legs PASSED with the
     *      defect restored, which is CLAUDE.md's fourteenth way a test passes for the wrong reason
     *      (a refusal asserted without its reason) and the ninth (a mutant that changes WHICH rule
     *      refuses is invisible to a test that asks only whether).
     *   2. **AND THE LEG THAT DID FAIL FAILED BY AN ID ACCIDENT.** `(int) ['99']` is `1` -- one,
     *      whatever the array holds -- and `aCourierOf()` creates the first `delivery_boys` row of
     *      the run, so under `RefreshDatabase` that courier IS id 1. The leg therefore depended on
     *      a fixture id, which is exactly what
     *      `test_a_merchant_collector_must_name_a_user_of_the_orders_store` refuses to do twelve
     *      methods below -- in this same file, for this same finding.
     *
     * SO THE CASE IS BUILT RATHER THAN WRITTEN. Every posted value is DERIVED from a courier the
     * order's own store really employs, so the value `(int)` would produce names a real collector
     * of the right store and the restored cast makes the door **succeed** rather than refuse for
     * the neighbouring reason; the premise that the collision really is built is asserted; and the
     * refusal's own SENTENCE is asserted to be the parse rule's and not the ownership rule's, in
     * both directions. Measured by restoring the cast: all three legs red on the status assertion.
     */
    #[Test]
    public function test_a_posted_collector_id_is_judged_and_not_coerced(): void
    {
        $this->assertTheMechanismIsMigrated();

        /*
         * `(int)` OF A NON-EMPTY ARRAY IS `1`, WHATEVER IT CONTAINS, so the array shape can only
         * collide with a real courier when that courier's id is 1. That is why this shape is FIRST:
         * `delivery_boys` is empty at the start of a `RefreshDatabase` method and `aCourierOf()` is
         * the only thing in this file that writes it, so the first courier created here is id 1.
         * The premise below asserts that rather than trusting it, and names what to do if it ever
         * stops holding -- an unasserted id accident is what this case is being rebuilt to remove.
         */
        foreach ([
            'a posted array' => static fn (int $id): array => [(string) $id],
            'trailing garbage' => static fn (int $id): string => $id . 'abc',
            'a decimal' => static fn (int $id): string => $id . '.5',
        ] as $label => $shape) {
            [$merchant, , $order] = $this->codOrder();
            $ownCourier = $this->aCourierOf($order);

            $posted = $shape((int) $ownCourier->id);
            $coerced = (int) $posted;

            $this->assertTrue(
                DeliveryBoy::withoutGlobalScopes()
                    ->whereKey($coerced)
                    ->where('store_id', $order->store_id)
                    ->exists(),
                sprintf(
                    'PREMISE NOT BUILT for %s: `(int)` of the posted value is %d, and no courier '
                    . 'with that id belongs to this order\'s store -- so a restored `(int)` cast '
                    . 'would be refused by `collectorDoesNotBelongToThisStore()` and this leg '
                    . 'would measure the NEIGHBOURING rule instead of the cast. Give this shape a '
                    . 'fixture whose courier id really is %d (for the array shape that means id 1, '
                    . 'because `(int)` of any non-empty array is 1).',
                    $label, $coerced, $coerced
                )
            );

            $response = $this->actingAs($merchant)->post('/cod-collection', array_merge(
                ['order_id' => $order->id],
                $this->approvedEvent($order, ['collector_id' => $posted])
            ));

            $this->assertNotSame(404, $response->status(),
                'the recording route does not exist, so this refusal is a missing route.');

            $this->assertFalse((bool) $response->json('status'), sprintf(
                'a `collector_id` posted as %s was accepted, naming courier %d -- which this '
                . 'store really employs, so the value LOOKS legitimate once a `(int)` cast has '
                . 'coerced it. That is the finding: the cast turns an unparseable value into a '
                . 'real collector id and the service never sees what it is documented to refuse.',
                $label, $coerced
            ));

            $message = (string) $response->json('message');

            $this->assertStringContainsString('collector_id', $message,
                sprintf('the refusal for %s does not name `collector_id`, so it cannot be told '
                    . 'from its neighbours.', $label));

            /*
             * THE SENTENCE, NOT JUST THE FIELD. These are the two rules' own words, and both
             * contain `collector_id`: `rejectionReason()` answers "collector_id must identify
             * WHICH <type> collected the cash" and `collectorDoesNotBelongToThisStore()` answers
             * "collector_id <n> is not a courier of the store this order belongs to". Only the
             * first one means the posted value never reached a cast.
             */
            $this->assertStringContainsString('must identify WHICH', $message, sprintf(
                'the refusal for %s is not the strict-parse rule\'s sentence. Got: "%s". A '
                . 'refusal from the ownership rule means the value WAS coerced to an integer '
                . 'first and then judged -- the defect, wearing a refusal.', $label, $message
            ));

            $this->assertStringNotContainsString('is not a courier of the store', $message, sprintf(
                'the refusal for %s came from `collectorDoesNotBelongToThisStore()`, i.e. the '
                . 'posted value was coerced to an integer and then failed the ownership check. '
                . 'That is the neighbouring rule answering for this one.', $label
            ));

            $this->assertSame(0, (int) DB::table(CodCollectionService::TABLE)
                ->where('order_id', $order->id)->count(),
                sprintf('a `collector_id` posted as %s wrote an event row anyway.', $label));
        }

        // THE CONTROL: the same fixture with a real courier id IS accepted, so the refusals above
        // are attributable to the value and not to a door that refuses everything.
        [$merchant2, , $order2] = $this->codOrder();

        $this->actingAs($merchant2)->post('/cod-collection', array_merge(
            ['order_id' => $order2->id],
            $this->approvedEvent($order2)
        ))->assertJson(['status' => true],
            'the control was refused, so this case measured nothing.');
    }

    /**
     * FINDING 3 — `OrderFinancialService::createForOrder()` IS A THIRD WALLET-CREDIT WRITER AND DID
     * NOT CONSULT THE RULE.
     *
     * `CodSettlementRule`'s class docblock listed *"three readers, one definition"* and
     * `createForOrder()` was not among them — so the omission was in the file claiming
     * completeness. Credit sites, by grepping the column: `markFinancialAsPaid()` (asks the rule,
     * and BOTH its callers inherit it), `createForOrder()`'s `if ($paymentStatus === 'paid')`
     * branch (**did not ask**), and `StoreFinanceController`'s two `manual_deposit` arms, which
     * are the deliberate route `J20` and `J57` both nominate and are untouched.
     *
     * THE SHAPE IS THE ONE THE RULE EXISTS TO PREVENT even though no shipped door reaches it today
     * — `OrderController::store()` and `Api\DashboardController::createOrderViaApi()` both refuse
     * `cod` + `Paid`, `PaymentVerificationService::resolveOrderPaymentStatus()` returns Pending
     * unconditionally for COD, `PosController` hard-codes `POS`, and `OrderReplacement` and
     * `Api\ApiController::ordersave` write `Unpaid`. Every one of those is a DOOR-LEVEL validator,
     * i.e. the control is "one caller deep", twice; a third creation door — the COD-statement
     * importer named in `DECISION-ID-REGISTER.md` §04-D bullet 8 — would inherit nothing.
     *
     * DRIVEN THROUGH `OrderObserver::created()`, i.e. the real path, by creating the order the way
     * a module writer would.
     */
    #[Test]
    public function test_an_order_created_cod_and_paid_credits_no_wallet(): void
    {
        [, $store, $order] = $this->codOrder(['payment_status' => 'Paid']);

        $this->assertSame(0.00, $this->walletBalance($store),
            'the wallet was credited at creation for a COD parcel whose cash nobody has recorded '
            . 'collecting. That is the literal condition the owner\'s 2026-10-24 decision forbids: '
            . '"Delivered must never, by itself, mark COD as Paid or credit a merchant wallet."');

        $financial = DB::table('store_order_financials')->where('order_id', $order->id)->first();

        $this->assertNotNull($financial,
            'no financial record was written at all, so this case cannot tell a refused credit '
            . 'from a lost one -- `P4-F032` is the defect where the record went missing entirely.');

        /*
         * TWO ASSERTIONS AND NOT ONE, because they pin two independent claims and an exact-value
         * assertion alone would let the money one be weakened by a spelling change. The first is
         * the MONEY claim -- whatever the row says, it must not say `paid`. The second is the
         * REPORTING claim, which an independent review of this change found false when the row
         * read `unpaid`; see
         * `test_the_withheld_creation_row_is_reported_as_awaiting_collection` for the whole
         * argument and for the both-directions bucket measurement.
         */
        $this->assertNotSame('paid', (string) $financial->payment_status,
            'the financial row reads `paid` while no money entered the wallet. A row reading '
            . '`paid` with an unfunded `paid_amount` would make `markFinancialAsUnpaid()` and '
            . '`OrderEntitlementReversal::amountToReverse()` later DEBIT a credit that was never '
            . 'made -- both fall back to `paid_amount` -- and it would also foreclose the credit '
            . 'for ever, because `syncFromOrder()` only calls `markFinancialAsPaid()` when the '
            . 'row is NOT already `paid`.');

        $this->assertSame('pending', (string) $financial->payment_status,
            'the financial row reads `' . $financial->payment_status . '`. `pending` is what the '
            . 'ordinary COD creation path writes (`D-06`: COD checkout records the order '
            . '`Pending`), it is what `Support\\Metrics\\UnpaidOrders`\' '
            . '`awaiting_cod_collection` sub-metric reads, and it satisfies the credit path\'s '
            . 'only precondition identically -- `markFinancialAsPaid()` returns early on exactly '
            . '`paid`. `unpaid` reported this parcel as an order nobody intends to pay for.');

        $this->assertSame(0.0, (float) $financial->paid_amount);
        $this->assertSame(
            round((float) $financial->customer_total, 2),
            round((float) $financial->remaining_amount, 2),
            'the whole order total is still outstanding, which is what an uncollected COD parcel is.'
        );
        $this->assertNull($financial->paid_at);

        $this->assertSame(0, (int) DB::table('store_wallet_transactions')
            ->where('store_id', $store->id)->where('type', 'order_paid')->count(),
            'an `order_paid` ledger entry was written for an unevidenced COD collection.');
    }

    /**
     * AND THE WITHHELD ROW LANDS IN THE SUB-METRIC FOR AN UNCOLLECTED PARCEL, NOT IN THE ONE FOR
     * BAD DEBT.
     * =============================================================================================
     *
     * FOUND BY AN INDEPENDENT REVIEW OF THIS CHANGE. `createForOrder()`'s own disclosure said the
     * withheld row *"keeps the row inside `Support\Metrics\UnpaidOrders`, which is the truthful
     * place for an uncollected parcel"* -- true of the CLASS and false of the SUB-METRIC. §3 splits
     * three facts on purpose and that class's own docblock says why: *"A COD order waiting on a
     * courier, a bank transfer waiting on a human, and an order nobody intends to pay for are three
     * different business facts with three different responses. One number over the three tells a
     * merchant their receivables are at risk when most of it is cash in a bag."*
     *
     * `AWAITING_COD_COLLECTION` is `payment_status = 'pending'` AND a COD payment type;
     * `GENUINELY_UNPAID` is `payment_status = 'unpaid'`. The refusal wrote `unpaid`, so the one row
     * the guard exists to describe was reported as the thing the metric exists to keep it out of.
     *
     * `pending` IS NOT A NEW VALUE AND NOT A WIDER CHANGE. It is what the SAME order gets when its
     * creator writes the honest status: COD checkout records `orders.payment_status` as `Pending`
     * (owner decision `D-06`), `normalizePaymentStatus()` maps that to `pending`, and the row lands
     * in `AWAITING_COD_COLLECTION`. Writing `pending` here makes the withheld-credit row agree with
     * the ordinary COD creation path instead of disagreeing with it.
     *
     * AND IT SATISFIES THE ONLY PRECONDITION THE CREDIT PATH HAS, which is the half that must not
     * regress: `markFinancialAsPaid()` returns early only when the row is **exactly** `paid`, and
     * `syncFromOrder()` calls it only when the row is NOT `paid` -- so the self-completing staging
     * the method above drives is reached from `pending` exactly as it is from `unpaid`.
     * `test_the_withheld_creation_credit_completes_once_a_collection_is_recorded` is the control
     * for that and runs on the same value.
     *
     * THE BUCKET IS ASSERTED IN BOTH DIRECTIONS, because an assertion on the COD bucket alone is
     * satisfied by a metric that counts everything, and one on the unpaid bucket alone by a row
     * that fell out of all three.
     */
    #[Test]
    public function test_the_withheld_creation_row_is_reported_as_awaiting_collection(): void
    {
        [, $store, $order] = $this->codOrder(['payment_status' => 'Paid']);

        $financial = DB::table('store_order_financials')->where('order_id', $order->id)->first();

        $this->assertNotNull($financial,
            'premise: no financial row at all, so every figure below is vacuous.');
        $this->assertSame(0.00, $this->walletBalance($store),
            'premise: the credit really was withheld, so this is the row under discussion.');
        $this->assertSame(250.00, round((float) $financial->remaining_amount, 2),
            'premise: the whole order total is outstanding, so a sub-metric summing '
            . '`remaining_amount` has 250.00 to report and a zero would be ambiguous.');

        $results = (new UnpaidOrders())->all(
            MetricScope::store((int) $store->id),
            MetricWindow::allTime()
        );

        $this->assertEqualsWithDelta(
            250.00,
            $results[UnpaidOrders::AWAITING_COD_COLLECTION]->total(),
            0.001,
            'an uncollected COD parcel is reported as `' . $financial->payment_status . '` and so '
            . 'appears nowhere in `awaiting_cod_collection`. §3 exists to stop a merchant reading '
            . 'cash in a courier\'s bag as receivables at risk, and this is the one row the `J57` '
            . 'guard creates.'
        );

        $this->assertEqualsWithDelta(
            0.00,
            $results[UnpaidOrders::GENUINELY_UNPAID]->total(),
            0.001,
            'the withheld COD row is reported as `genuinely_unpaid`, i.e. as an order nobody '
            . 'intends to pay for. The cash is uncollected, not refused.'
        );

        $this->assertSame(
            0,
            (int) $results[UnpaidOrders::AWAITING_COD_COLLECTION]
                ->notes()['pending_with_unclassified_payment_type'],
            'the row is at `pending` with a payment type the metric cannot classify, so it is in '
            . 'none of the three and only the disclosure count can see it. `isCashOnDelivery()` '
            . 'and this metric read the SAME constant under the same lower-and-trim, so a row the '
            . 'refusal fired on must classify.'
        );
    }

    /**
     * AND THE SAME BRANCH STILL CREDITS A GATEWAY ORDER AT CREATION.
     *
     * The direction that would make the guard a regression rather than a control: a card order's
     * money really is in the platform's hands when it is marked paid, and `refusalForCredit()`
     * answers null for everything that is not cash on delivery. Without this case the one above
     * passes just as well against a branch that credits nothing at all.
     */
    #[Test]
    public function test_an_order_created_paid_on_a_gateway_still_credits_at_creation(): void
    {
        [, $store, $order] = $this->codOrder([
            'payment_type' => 'stripe',
            'payment_status' => 'Paid',
        ]);

        $this->assertSame(250.00, $this->walletBalance($store),
            'a gateway order created `Paid` no longer credits the wallet at creation, so the COD '
            . 'guard has caught every payment type instead of cash on delivery.');

        $financial = DB::table('store_order_financials')->where('order_id', $order->id)->first();

        $this->assertSame('paid', (string) $financial->payment_status);
        $this->assertSame(250.00, round((float) $financial->paid_amount, 2));
        $this->assertNotNull($financial->paid_at);
    }

    /**
     * AND THE WITHHELD CREDIT IS STILL REACHABLE ONCE THE COLLECTION IS RECORDED.
     *
     * THIS IS THE ARGUMENT FOR WRITING THE ROW NOT-`paid` RATHER THAN `paid`, and it is a
     * measurement rather than an argument. `syncFromOrder()` calls `markFinancialAsPaid()` only
     * when the financial row is NOT already `paid`, so a row written `paid` with no credit behind
     * it is a dead end the merchant can never recover from. Written not-`paid` the credit stays
     * REACHABLE, which is what this case measures and all it measures.
     *
     * ---------------------------------------------------------------------------------------------
     *  TWO CLAIMS THAT STOOD HERE WERE TOO STRONG, AND AN INDEPENDENT REVIEW REFUSED BOTH
     * ---------------------------------------------------------------------------------------------
     * **"THE EXISTING PATH COMPLETES ITSELF THE MOMENT A VERIFIED COLLECTION EXISTS" IS FALSE FOR
     * THE STATE THE CREATION GUARD CREATES.** `OrderObserver::updated()` returns unless
     * `wasChanged('payment_status')`, and `CodCollectionController::store()` writes **no order
     * column at all** -- and in the only state this guard fires in, `orders.payment_status` is
     * already `Paid`. So recording a collection fires nothing: the merchant must post `Unpaid` and
     * then `Paid` again for `markFinancialAsPaid()` to be reached. Reachable, not self-completing.
     *
     * **AND "DRIVES IT END TO END" WAS FALSE OF THIS CASE.** The line below calls `syncFromOrder()`
     * from the TEST BODY, so what is measured is that the SERVICE completes -- which is the claim
     * worth making, and is not the claim that the product does. The call is deliberately left in
     * place and labelled, because removing it would leave the case asserting 0.00 and passing
     * whether or not the credit is reachable at all.
     *
     * **WHAT CLOSING THE GAP WOULD TAKE, recorded rather than taken:** a write of an ORDER column
     * from the recording door, so the observer fires -- i.e. a new order-column write on a money
     * path, which is not this lane's and is why this case says what it measures instead.
     *
     * NO CREDIT IS LOST BY THE GUARD, THEREFORE. What is lost is an unevidenced one, and what is
     * added is a two-request detour this docblock now states.
     */
    #[Test]
    public function test_the_withheld_creation_credit_completes_once_a_collection_is_recorded(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, $store, $order] = $this->codOrder(['payment_status' => 'Paid']);

        $this->assertSame(0.00, $this->walletBalance($store), 'premise: nothing was credited.');

        /* A MERCHANT-SIDE COLLECTION, for the `J270` reason given at the sibling case above. */
        $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedMerchantEvent($order)
        ))->assertJson(['status' => true], 'premise: the collection was recorded.');

        $this->assertSame(0.00, $this->walletBalance($store),
            'recording the collection credited the wallet by itself. If that is now true the '
            . 'docblock above is stale and this case should drive the product instead of the '
            . 'service -- which would be the better case, so invert this rather than delete it.');

        /*
         * CALLED FROM THE TEST BODY, AND THAT IS THE WHOLE LIMIT OF WHAT THIS CASE CLAIMS. The
         * product reaches this method only through `OrderObserver::updated()`, which returns
         * unless `payment_status` changed -- and the recording door writes no order column, while
         * the order is already `Paid` in the state this guard fires in. So this measures that the
         * SERVICE completes once an event exists, not that a merchant recording a collection sets
         * it off. See the docblock.
         */
        app(\App\Services\OrderFinancialService::class)->syncFromOrder(Order::find($order->id));

        $this->assertSame(250.00, $this->walletBalance($store),
            'the credit never arrived after a verified collection was recorded, so the guard has '
            . 'not withheld the credit -- it has destroyed it.');

        $this->assertSame('paid', (string) DB::table('store_order_financials')
            ->where('order_id', $order->id)->value('payment_status'));
    }

    /**
     * FINDING 2 — A `courier` COLLECTOR MUST NAME A `delivery_boys` ROW OF THE ORDER'S OWN STORE.
     *
     * `rejectionReason()` checked membership in `COLLECTOR_TYPES` and a positive integer and
     * nothing else; nothing resolved the id against `delivery_boys`, `users` or the order's store.
     * The draft migration's own prose said the opposite — *"Deliberately NOT a foreign key … The
     * integrity rule is enforced in the service"* — and there was no such rule.
     *
     * THIS IS THE EXISTENCE-AND-TENANCY HALF ONLY, AND THE AUTHORISATION HALF IS NOW ANSWERED.
     * Whether a merchant may self-attest a COURIER's collection was deferred to owner question
     * `J270`, ruled on 2026-12-03: they may still RECORD it -- which is what this case drives, and
     * it stays permitted -- but it no longer SETTLES, because the ruling requires a courier
     * collection to be confirmed by the assigned courier themselves. The settlement half is
     * `CodSettlementRule::collectorAuthorityRefusal()` and is measured by
     * `CodCollectorAuthorityTest`; this case is unchanged by the ruling precisely because recording
     * and settling are two doors.
     */
    #[Test]
    public function test_a_courier_collector_must_name_a_delivery_boy_of_the_orders_store(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, , $order] = $this->codOrder();
        [, , $otherStoresOrder] = $this->codOrder();
        $foreignCourier = $this->aCourierOf($otherStoresOrder);

        $this->assertNotSame((int) $order->store_id, (int) $foreignCourier->store_id,
            'premise: the two couriers belong to different stores.');

        foreach ([
            'another store\'s courier' => (int) $foreignCourier->id,
            'a courier id nobody holds' => 987654,
        ] as $label => $collectorId) {
            $response = $this->actingAs($merchant)->post('/cod-collection', array_merge(
                ['order_id' => $order->id],
                $this->approvedEvent($order, ['collector_type' => 'courier', 'collector_id' => $collectorId])
            ));

            $this->assertFalse((bool) $response->json('status'), sprintf(
                'a collection was recorded naming %s. The event is written through `DB::table()`, '
                . 'so no Eloquent global scope can see it and the predicate has to be explicit.',
                $label
            ));

            $this->assertStringContainsString('collector_id', (string) $response->json('message'),
                sprintf('the refusal for %s does not name the field.', $label));

            $this->assertSame(0, (int) DB::table(CodCollectionService::TABLE)
                ->where('order_id', $order->id)->count(),
                sprintf('%s still wrote an event row.', $label));
        }

        // AND THE STORE'S OWN COURIER IS STILL ACCEPTED -- the direction that would make the
        // workflow inert, which is the closure-by-disablement `J57` refused in terms.
        $ownCourier = $this->aCourierOf($order);

        $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order, ['collector_type' => 'courier', 'collector_id' => $ownCourier->id])
        ))->assertJson(['status' => true],
            'the order\'s own courier was refused, so the new predicate has closed the approved '
            . 'workflow rather than the hole.');

        $this->assertSame(1, (int) DB::table(CodCollectionService::TABLE)
            ->where('order_id', $order->id)->where('collector_id', $ownCourier->id)->count(),
            'the accepted collection names the courier that was posted.');
    }

    /**
     * FINDING 2, THE `merchant` LIMB — THE ID MUST NAME A USER OF THE ORDER'S STORE'S OWN TENANT.
     *
     * `created_by = 1` IS NOT A TENANT, so the staff limb is only consulted when the store's owner
     * is a type-`admin` merchant root — `UserPolicy::tenantRootIsAMerchant()`, the same rule that
     * closed the account-takeover `UserPolicy::sameTenant()` records. Otherwise only the owner
     * themselves qualifies, which is why an operator-owned store cannot fan out to every merchant
     * on the platform.
     */
    #[Test]
    public function test_a_merchant_collector_must_name_a_user_of_the_orders_store(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, $store, $order] = $this->codOrder();
        [$otherMerchant, , ] = $this->codOrder();

        $this->assertNotSame((int) $merchant->id, (int) $otherMerchant->id, 'premise: two tenants.');

        /*
         * THE `created_by` COLLISION, BUILT EXPLICITLY RATHER THAN RELIED ON.
         *
         * The first draft of the predicate asked `where('created_by', $ownerId)`, which admits
         * every merchant on the platform whenever the owner is user 1 -- because `makeMerchant()`
         * creates every merchant with `created_by = 1`, exactly as the installer does. That draft
         * was caught by this case only because, under `RefreshDatabase`, the first fixture merchant
         * HAPPENS to be user 1. A case that depends on an accident of ids is the ninth way a test
         * passes for the wrong reason, so the dangerous row is now constructed: a type-`admin` user
         * whose `created_by` really is the order owner's id, and who is therefore the root of their
         * OWN tenant by `User::creatorId()` and nobody else's collector.
         */
        $foreignRootCreatedByTheOwner = $this->makeMerchant(['created_by' => $merchant->id]);

        $this->assertSame((int) $merchant->id, (int) $foreignRootCreatedByTheOwner->created_by,
            'premise: the hostile row\'s `created_by` IS the order owner\'s id.');
        $this->assertSame((int) $foreignRootCreatedByTheOwner->id,
            (int) $foreignRootCreatedByTheOwner->creatorId(),
            'premise: and it is still rooted in its OWN tenant, because `creatorId()` answers '
            . '`$this->id` for a type-`admin` row whatever its `created_by` says. That is the '
            . 'difference a `created_by` predicate cannot see.');

        foreach ([
            'another store\'s merchant' => (int) $otherMerchant->id,
            'a tenant root whose `created_by` is the order owner' => (int) $foreignRootCreatedByTheOwner->id,
            'a user id nobody holds' => 987654,
        ] as $label => $collectorId) {
            $response = $this->actingAs($merchant)->post('/cod-collection', array_merge(
                ['order_id' => $order->id],
                $this->approvedEvent($order, ['collector_type' => 'merchant', 'collector_id' => $collectorId])
            ));

            $this->assertFalse((bool) $response->json('status'), sprintf(
                'a `merchant` collection was recorded naming %s.', $label
            ));
            $this->assertStringContainsString('collector_id', (string) $response->json('message'));
            $this->assertSame(0, (int) DB::table(CodCollectionService::TABLE)
                ->where('order_id', $order->id)->count(),
                sprintf('%s still wrote an event row.', $label));
        }

        // The store's OWNER is accepted.
        $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order, ['collector_type' => 'merchant', 'collector_id' => $merchant->id])
        ))->assertJson(['status' => true],
            'the store\'s own owner was refused as a `merchant` collector, which closes the '
            . 'approved workflow rather than the hole.');

        // And so is a staff member that owner created -- a second order, because the draft schema
        // permits exactly one event per order.
        [$secondMerchant, $secondStore, $secondOrder] = $this->codOrder();
        $secondStaff = $this->makeStaff($secondMerchant, ['current_store' => $secondStore->id]);

        $this->assertSame((int) $secondMerchant->id, (int) $secondStaff->creatorId(),
            'premise: the staff member is rooted in the order owner\'s tenant, which is what '
            . '`User::creatorId()` answers and what the predicate asks.');

        $this->actingAs($secondMerchant)->post('/cod-collection', array_merge(
            ['order_id' => $secondOrder->id],
            $this->approvedEvent($secondOrder, [
                'collector_type' => 'merchant',
                'collector_id' => $secondStaff->id,
            ])
        ))->assertJson(['status' => true],
            'a staff member of the order\'s own tenant was refused as a `merchant` collector.');
    }

    /**
     * FINDING 2, DECLARED RATHER THAN CLOSED — `delivery_company` HAS NO TABLE.
     *
     * The draft migration says so in terms: *"the three collector types live in three different
     * tables (`users`, `delivery_boys`, and a delivery-company table that does not exist yet)"*.
     * There is nothing to resolve a `delivery_company` id against, so it keeps the positive-integer
     * check and this case RECORDS that, in both directions, so the gap is a measured statement
     * rather than an omission somebody has to notice.
     *
     * INVERT THIS CASE when a delivery-company table arrives; do not delete it.
     */
    #[Test]
    public function test_a_delivery_company_collector_is_still_only_a_positive_integer(): void
    {
        $this->assertTheMechanismIsMigrated();

        $this->assertFalse(Schema::hasTable('delivery_companies'),
            'a `delivery_companies` table now exists, so the one collector type this workflow '
            . 'cannot resolve has somewhere to resolve against. Give `delivery_company` the same '
            . 'existence predicate the other two have and INVERT this case.');

        [$merchant, , $order] = $this->codOrder();

        $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order, ['collector_type' => 'delivery_company', 'collector_id' => 424242])
        ))->assertJson(['status' => true],
            'a `delivery_company` collection naming an arbitrary positive integer was refused. '
            . 'That id is unverifiable by design -- there is no table -- and refusing it would '
            . 'remove the only way to record a delivery company\'s collection at all.');

        // The shape rule still applies to it, so the type is not a hole in the parse.
        [$merchant2, , $order2] = $this->codOrder();

        $this->actingAs($merchant2)->post('/cod-collection', array_merge(
            ['order_id' => $order2->id],
            $this->approvedEvent($order2, ['collector_type' => 'delivery_company', 'collector_id' => 0])
        ))->assertJson(['status' => false],
            'a `delivery_company` collector id of 0 was accepted, so the positive-integer rule is '
            . 'not being applied to the one type that has nothing else.');
    }

    /**
     * FINDING 5 — THE ENDPOINT *IS* AN EXISTENCE ORACLE OVER `orders.id`, AND `findOrFail` IS NOT
     * WHAT PREVENTS IT.
     *
     * The controller's docblock claimed the same answer for a non-existent and for another store's
     * order *"is what stops this endpoint being an existence oracle"*. Its own validator
     * contradicts it: `'order_id' => [..., 'exists:orders,id']` is a raw rule with no tenant
     * predicate, so the three answers are **different** — 422 from the validator, 403 from the
     * policy, 200 from the handler.
     *
     * THE BEHAVIOUR IS LEFT AS IT IS and the sentence is corrected. It discloses existence of a
     * sequential integer and nothing else: no contents, no money, no names. The sibling
     * `order_payment_status` has the identical shape, so collapsing the two answers here would be
     * a local inconsistency rather than a fix, and `exists:` is what gives a merchant who mistypes
     * an id a 422 instead of a 404 page.
     *
     * THIS CASE EXISTS SO THE CORRECTED SENTENCE IS MEASURED. If somebody later collapses the
     * answers deliberately, this is the case that has to be inverted, with the decision named.
     */
    #[Test]
    public function test_the_order_id_validator_distinguishes_a_missing_order_from_a_foreign_one(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, , $ownOrder] = $this->codOrder();
        [, , $foreignOrder] = $this->codOrder();

        $absentId = ((int) DB::table('orders')->max('id')) + 50_000;
        $this->assertSame(0, (int) DB::table('orders')->where('id', $absentId)->count(),
            'premise: no order carries the id used for the non-existent case.');

        $missing = $this->actingAs($merchant)->postJson('/cod-collection', array_merge(
            ['order_id' => $absentId],
            $this->approvedEvent($ownOrder)
        ));

        $this->assertSame(422, $missing->status(),
            'a non-existent order id no longer answers 422 from the `exists:orders,id` rule. If '
            . 'that rule was deliberately replaced with a tenant-aware one, invert this case and '
            . 'name the decision.');

        $foreign = $this->actingAs($merchant)->postJson('/cod-collection', array_merge(
            ['order_id' => $foreignOrder->id],
            $this->approvedEvent($foreignOrder)
        ));

        $this->assertSame(403, $foreign->status(),
            'another store\'s order no longer answers the policy\'s 403.');

        $own = $this->actingAs($merchant)->postJson('/cod-collection', array_merge(
            ['order_id' => $ownOrder->id],
            $this->approvedEvent($ownOrder)
        ));

        $this->assertSame(200, $own->status());
        $this->assertTrue((bool) $own->json('status'),
            'the caller\'s own order was refused, so the three answers above cannot be compared.');

        $this->assertNotSame($missing->status(), $foreign->status(),
            'the two answers are now identical, so the endpoint is no longer an oracle -- which '
            . 'means the controller docblock\'s CORRECTED sentence is itself now wrong. Re-point '
            . 'it and invert this case.');
    }

    /**
     * FINDING 7 — `max:65535` COUNTED CHARACTERS AGAINST A 65535-**BYTE** COLUMN.
     *
     * Laravel's `max` on a string is `Str::length()`, i.e. characters. The draft column is `text`
     * = 65,535 BYTES, and Arabic is this product's primary language at ~2 bytes per character, so
     * evidence beyond ~32k characters truncated silently on MySQL under `strict => false`. The
     * limit is now 16,000 characters, which cannot exceed the column even at utf8mb4's worst case
     * of 4 bytes per character (16,000 x 4 = 64,000 < 65,535).
     */
    #[Test]
    public function test_evidence_longer_than_the_byte_safe_limit_is_refused_at_the_door(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, , $order] = $this->codOrder();

        /*
         * THE REFERENCE PREFIX IS LOAD-BEARING SINCE `J270`, AND ITS ABSENCE MADE THIS CASE MEASURE
         * THE WRONG RULE. The owner's 2026-12-03 ruling added a traceable-reference floor at the
         * write door, so 16,000 Arabic characters carrying no digits are refused for having no
         * REFERENCE -- and the control below, which asserts the 16,000 limit is where it is
         * claimed, failed against correct behaviour. Both strings now open with a four-digit
         * reference and are padded to the exact character counts this case is about, so the only
         * thing that differs between them is LENGTH.
         */
        $tooLong = $this->actingAs($merchant)->postJson('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order, ['evidence' => '4471' . str_repeat('ب', 19_996)])
        ));

        $this->assertSame(422, $tooLong->status(),
            'evidence of 20,000 characters was accepted. In Arabic that is 40,000 bytes and the '
            . 'old `max:65535` admitted up to 65,535 CHARACTERS -- 131,070 bytes against a 65,535 '
            . 'byte `text` column, which MySQL truncates silently under `strict => false`.');

        $this->assertSame(0, (int) DB::table(CodCollectionService::TABLE)
            ->where('order_id', $order->id)->count(), 'and it wrote a row.');

        // THE CONTROL, at the limit: 16,000 characters IS accepted, so the bound is where it is
        // claimed to be rather than anywhere smaller.
        [$merchant2, , $order2] = $this->codOrder();

        $atTheLimit = $this->actingAs($merchant2)->postJson('/cod-collection', array_merge(
            ['order_id' => $order2->id],
            $this->approvedEvent($order2, ['evidence' => '4471' . str_repeat('ب', 15_996)])
        ));

        $this->assertSame(200, $atTheLimit->status(),
            'evidence of exactly 16,000 characters was refused by the validator, so the limit is '
            . 'tighter than the one documented.');
        $this->assertTrue((bool) $atTheLimit->json('status'));
    }

    /**
     * THE PLATFORM OPERATOR RECORDS AGAINST THE **ORDER'S** STORE, NOT AGAINST STORE 1.
     *
     * THE CASE THE SUITE DID NOT HAVE, and the reason it did not is worth keeping: `XSS::handle()`
     * redirects a `super admin` to the updater whenever any migration is pending, and under
     * `RefreshDatabase` the module migrations have no rows — so a naive operator case asserts a
     * non-200 and PASSES without the handler ever running. `satisfyUpdaterGate()` is what makes
     * this a measurement of `OrderPolicy::recordCashCollection()` rather than of the updater gate.
     *
     * WHAT IT ASSERTS. `isPlatformAdmin()` returns true before `sameStore()` is consulted, so the
     * operator may record against any store's order — deliberate, matching the sibling order doors.
     * The write is safe because `record()` takes `'store_id' => $order->store_id` rather than
     * `getCurrentStore()`, which for an operator with an empty `current_store` is the hardcoded
     * literal **1**. That literal is exactly what `P4-F031` was: an operator's implicit store 1.
     * So the fixture's store id is deliberately not 1, and the assertion is on the row's
     * `store_id`.
     */
    #[Test]
    public function test_the_platform_operator_records_against_the_orders_own_store(): void
    {
        $this->assertTheMechanismIsMigrated();
        $this->satisfyUpdaterGate();

        /*
         * A DISCARDED TENANT FIRST, SO THE STORE UNDER TEST CANNOT BE STORE 1. Under
         * `RefreshDatabase` the first store created takes id 1, and store 1 is the literal
         * `getCurrentStore()` hands an operator with no current store -- so a fixture that lands
         * there makes "the order's store" and "the wrong answer" ONE number and every wrong-folder
         * mutant survives. `PlatformUploaderDoorsTest::aStoreWhoseIdIsNobodyElses()` records the
         * same hazard, measured.
         */
        $this->codOrder();

        [, $store, $order] = $this->codOrder();

        $operator = $this->makePlatformAdmin(['current_store' => null]);

        $this->assertNotSame(1, (int) $store->id,
            'premise: the order\'s store is not store 1. If it were, a `getCurrentStore()`-derived '
            . 'write and an order-derived one would be the same number and this case could not '
            . 'tell them apart -- the ninth way a test passes for the wrong reason.');

        $this->assertSame(1, (int) getCurrentStore($operator->id),
            'premise: `getCurrentStore()` answers the hardcoded literal 1 for an operator with no '
            . 'current store (app/Helper/helper.php). That is the value a wrong write would use.');

        $response = $this->actingAs($operator)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order)
        ));

        $this->assertNotSame(302, $response->status(),
            'the operator was redirected, which is the `xss` updater gate rather than this door. '
            . 'satisfyUpdaterGate() is supposed to have settled that; without it this case asserts '
            . 'a non-200 and passes while the handler never runs.');

        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $this->assertTrue((bool) $response->json('status'),
            'the platform operator was refused. `isPlatformAdmin()` is consulted before '
            . '`sameStore()`, matching the sibling order doors.');

        $row = DB::table(CodCollectionService::TABLE)->where('order_id', $order->id)->first();

        $this->assertNotNull($row, 'no event row was written at all.');

        $this->assertSame((int) $store->id, (int) $row->store_id,
            'the event was written against store ' . (int) $row->store_id . ' and the order '
            . 'belongs to store ' . (int) $store->id . '. A `getCurrentStore()`-derived write '
            . 'would put an operator\'s collection in store 1 -- which is `P4-F031` exactly.');

        $this->assertSame((int) $operator->id, (int) $row->recorded_by,
            '`recorded_by` must be the operator who typed the event in, so a forged attribution '
            . 'is still attributable to somebody.');
    }
}
