<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\HomeController;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\CodCollectionService;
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
 *      write is preserved — see `test_while_the_mechanism_is_unavailable_the_column_write_is_preserved`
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
     * Create `cod_collection_events` by running the OWNER-RECONCILED DRAFT, not by typing columns.
     *
     * This is what makes the "after GATE F" cases a measurement of the real mechanism. It is also
     * the only thing in this file that touches schema, and it touches it for the duration of one
     * test's transaction only — `RefreshDatabase` rolls it back.
     */
    private function promoteTheDraftForThisTestOnly(): void
    {
        $this->assertFileExists(base_path(self::DRAFT),
            'the draft migration is gone, so the owner-approved mechanism has lost its '
            . 'implementation path. That is a bigger finding than anything in this file.');

        $migration = require base_path(self::DRAFT);
        $migration->up();

        $this->assertTrue(Schema::hasTable(CodCollectionService::TABLE),
            'the draft ran and the table is still absent.');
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

    /** The four approved fields, in the shape `CodCollectionService` enforces. */
    private function approvedEvent(Order $order, array $overrides = []): array
    {
        return array_merge([
            'collector_type' => 'courier',
            'collector_id' => 7,
            'amount' => (float) $order->final_price,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'signed delivery note 4471',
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
     */
    #[Test]
    public function test_the_withheld_credit_is_logged_with_its_reason(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        $lines = [];
        \Illuminate\Support\Facades\Log::listen(function ($message) use (&$lines) {
            $lines[] = [(string) $message->level, (string) $message->message, (array) $message->context];
        });

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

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
        $this->promoteTheDraftForThisTestOnly();

        [$merchant, $store, $order] = $this->codOrder();

        $this->actingAs($merchant)->post('/cod-collection', array_merge(
            ['order_id' => $order->id],
            $this->approvedEvent($order)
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
        $this->promoteTheDraftForThisTestOnly();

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
    }

    /**
     * **AND WHILE IT IS UNAVAILABLE THE COLUMN WRITE IS PRESERVED. THAT IS `J20`, NOT AN OMISSION.**
     *
     * `J20` (2026-11-29) ruled on the adjacent question and its words are in
     * `markFinancialAsPaid()`: *"NOTHING IS REFUSED AT THE DOOR ... a genuine late payment on a
     * settled order HAS to stay recordable, because refusing it is the regression the settled-order
     * echo fix exists to close. What is withheld is the WALLET CREDIT."*
     *
     * The same applies here with one extra reason: while `cod_collection_events` has no table, a
     * merchant has NO route to record a collection, so refusing the column write would remove a
     * legitimate action and leave nothing in its place. `OWNER-DECISION-PACKAGE.md`'s `J57` entry
     * measured that trade and called it "a worse product than the hole". The money harm is closed
     * by the credit gate above, which needs no table.
     */
    #[Test]
    public function test_while_the_mechanism_is_unavailable_the_column_write_is_preserved(): void
    {
        $this->assertFalse(Schema::hasTable(CodCollectionService::TABLE),
            'premise: the mechanism is unavailable in this test. If the migration has been '
            . 'promoted, this case is obsolete and the one above it is the live contract.');

        [$merchant, , $order] = $this->codOrder();

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame('Paid', $this->storedPaymentStatus($order),
            'the door refused the column write while a merchant had no route to record a '
            . 'collection. That removes a legitimate action and replaces it with nothing — which '
            . 'is the closure-by-disablement the owner refused in J57.');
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
        $this->promoteTheDraftForThisTestOnly();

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
     */
    #[Test]
    public function test_a_legacy_event_that_does_not_settle_the_order_refuses_the_credit(): void
    {
        $this->promoteTheDraftForThisTestOnly();

        [$merchant, $store, $order] = $this->codOrder();

        DB::table(CodCollectionService::TABLE)->insert([
            'order_id' => (int) $order->id,
            'store_id' => $store->id,
            'collector_type' => 'courier',
            'collector_id' => 7,
            /* 240.00 against a 250.00 order: a PARTIAL collection, which this product has no record
               shape for and must never read as settlement. */
            'amount' => 240.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'signed delivery note 4471',
            'recorded_by' => null,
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
        $this->promoteTheDraftForThisTestOnly();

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
        $this->promoteTheDraftForThisTestOnly();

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
        $this->promoteTheDraftForThisTestOnly();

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
         * `test_the_recording_door_refuses_legibly_while_the_table_is_absent` is the control that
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
        $this->promoteTheDraftForThisTestOnly();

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
        $this->promoteTheDraftForThisTestOnly();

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
     * AND WHILE THE MECHANISM IS UNAVAILABLE THE DOOR SAYS SO rather than reporting success it did
     * not achieve. The route exists, is authorised, and refuses with the gate's name in it — which
     * is what makes the remaining owner act legible instead of a silent no-op.
     */
    #[Test]
    public function test_the_recording_door_refuses_legibly_while_the_table_is_absent(): void
    {
        $this->assertFalse(Schema::hasTable(CodCollectionService::TABLE), 'premise: no table.');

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
            . 'bug rather than as the one remaining owner act.');
    }
}
