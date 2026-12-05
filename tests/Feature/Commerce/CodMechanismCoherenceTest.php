<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\HomeController;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1409` / `P04-COD-01` — RECORDING AND ENFORCEMENT ARE ONE SWITCH, IN BOTH POSITIONS.
 * =================================================================================================
 *
 * THE OWNER'S AUTHORISATION OF 2026-12-05, verbatim and in the clause this file exists for:
 *
 *     "Recording and settlement enforcement must become available coherently. Do not introduce a
 *      condition that silently releases unverified merchant credit or indefinitely holds legitimate
 *      money without an available recording path."
 *
 * That sentence names TWO failure modes, and they point in OPPOSITE directions. Every other COD
 * test in this tree drives one scenario and asserts what happens in it. This file asserts that the
 * two failure modes are **unreachable**, which is a different claim and needs the switch driven in
 * both positions inside one case:
 *
 *   - **SILENT RELEASE** — enforcement off while credit flows. A COD order reaching a wallet credit
 *     with no authoritative collection event. The owner's word is *silently*: the test therefore
 *     asserts the WALLET, not the refusal string, because a refusal that is logged and then
 *     credited anyway satisfies every assertion made about the refusal.
 *   - **INDEFINITE HOLD** — enforcement on while recording is impossible. Money held for want of an
 *     event in an environment where no door can write one. This is `J57`'s closure-by-disablement,
 *     and `GAP-1409` recorded its live form in terms: *"deploying this candidate HOLDS the wallet
 *     credit on every cash-on-delivery order, and nothing in the deploy can release it."*
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE EXISTING SUITE CANNOT MAKE THIS CLAIM, STATED RATHER THAN ASSUMED
 * -------------------------------------------------------------------------------------------------
 *
 * `CodSettlementWorkflowTest` has both halves as separate cases:
 * `test_where_the_migration_has_not_run_the_column_write_is_preserved` drives the unmigrated side
 * and `test_once_the_mechanism_is_available_the_door_refuses_an_unevidenced_settlement` the migrated
 * one. **Neither says the two are the SAME switch.** A change that gated the door on one predicate
 * and the recording surface on another — a config flag, an environment variable, a second
 * `hasTable()` on a different table — would leave both of those cases green and would open exactly
 * the condition the owner forbids. The invariant is about the RELATIONSHIP between the two gates,
 * so it has to be asserted as one.
 *
 * AND IT IS ASSERTED AS BEHAVIOUR, NOT AS SOURCE. A test that read `CodSettlementRule`'s source for
 * the string `mechanismIsAvailable` would pass on a file that contains the call and ignores its
 * answer — the census-reads-prose trap CLAUDE.md records eight times. Each position of the switch is
 * driven through a real door with a real wallet read.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DROP IS THE ONLY WAY TO REACH THE UNMIGRATED STATE, AND IT IS SAFE HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `php artisan migrate` ran this table in development on 2026-12-05 and `RefreshDatabase` runs it in
 * every test, so the suite's default is now the MIGRATED state. Production and every environment
 * whose migrations have not been run is the other one — the authorisation says *"No production
 * execution is authorized"* — so the unmigrated half is still live behaviour and still needs
 * driving. `Schema::drop()` inside the per-test transaction is how `CodSettlementWorkflowTest`
 * already reaches it; `RefreshDatabase` rolls it back.
 *
 * @see \App\Services\CodSettlementRule::mechanismIsAvailable()  the single predicate
 * @see \App\Services\CodCollectionService::isAvailable()        which it delegates to
 */
class CodMechanismCoherenceTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * A merchant holding `Manage Order`, their store, and one unpaid COD order for 250.00.
     *
     * The same shape `CodSettlementWorkflowTest::codOrder()` builds, and 250.00 for its reason: an
     * amount assertion against a zero total is vacuous.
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

    /** RAW, because `Order` and the wallet models are `Cachable`. */
    private function walletBalance(Store $store): float
    {
        return round((float) DB::table('store_wallets')->where('store_id', $store->id)->value('available_balance'), 2);
    }

    private function storedPaymentStatus(Order $order): string
    {
        return (string) DB::table('orders')->where('id', $order->id)->value('payment_status');
    }

    /**
     * The one shape a merchant panel may attest and get settled — `J270`.
     *
     * The collector is the store's own owner, which
     * `CodCollectionService::collectorDoesNotBelongToThisStore()` resolves against
     * `stores.created_by`, and the evidence carries a digit run because
     * `CodSettlementRule::evidenceCarriesATraceableReference()` requires one.
     */
    private function approvedMerchantEvent(Order $order, User $recorder): array
    {
        $ownerId = (int) DB::table('stores')->where('id', $order->store_id)->value('created_by');

        $this->assertGreaterThan(0, $ownerId, 'premise: the order\'s store has an owner, whom the '
            . 'merchant-side collection rule resolves the collector against.');

        return [
            'collector_type' => 'merchant',
            'collector_id' => $ownerId,
            'amount' => (float) $order->final_price,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'cash receipt 4471',
            'recorded_by' => (int) $recorder->id,
            'recorded_by_type' => 'user',
        ];
    }

    // =============================================================================================
    //  THE INVARIANT
    // =============================================================================================

    /**
     * **THE TWO GATES ANSWER THE SAME PREDICATE, IN BOTH OF ITS POSITIONS.**
     *
     * Driven rather than read: in each position the RECORDING door is asked whether it can write and
     * the SETTLEMENT door is asked whether it refuses, and the two answers must agree.
     *
     * The forbidden combination is the fourth row and it is the one with no test of its own
     * anywhere: enforcement ON with recording OFF, i.e. money held with no path to release it.
     */
    #[Test]
    public function test_recording_and_enforcement_are_the_same_switch_in_both_positions(): void
    {
        /* MIGRATED — the suite's default since 2026-12-04, and development's since 2026-12-05. */
        $this->assertTrue(Schema::hasTable(CodCollectionService::TABLE),
            'premise: `RefreshDatabase` is not running the collection-events migration, so the '
            . 'migrated half below would measure the unmigrated state twice.');

        $this->assertTrue(CodSettlementRule::mechanismIsAvailable(), 'the predicate itself');

        [$merchant, , $order] = $this->codOrder();

        $recordingIsAvailable = app(CodCollectionService::class)->isAvailable();
        $enforcementRefuses = CodSettlementRule::refusalForAssertedSettlement($order, 'Paid') !== null;

        $this->assertTrue($recordingIsAvailable, 'migrated: the recording path must be open');
        $this->assertTrue($enforcementRefuses,
            'migrated: the settlement door must refuse an unevidenced COD order. Recording is open '
            . 'and enforcement is off — that is the SILENT RELEASE the owner forbids.');

        /* AND THE RECORDING DOOR REALLY WRITES, so "available" is not a claim about a dead path. */
        $this->assertTrue(
            app(CodCollectionService::class)->record($order, $this->approvedMerchantEvent($order, $merchant)),
            'migrated: `isAvailable()` answered true and the write still failed, so the path the '
            . 'refusal above points a merchant at does not exist.'
        );

        /* UNMIGRATED — production, and every environment whose migrations have not been run. */
        Schema::drop(CodCollectionService::TABLE);

        $this->assertFalse(CodSettlementRule::mechanismIsAvailable(),
            'premise: the predicate still reports the mechanism as available after its table was '
            . 'dropped. If `isAvailable()` has started caching, clear that cache here rather than '
            . 'deleting this half.');

        [, , $unmigratedOrder] = $this->codOrder();

        $this->assertFalse(app(CodCollectionService::class)->isAvailable(),
            'unmigrated: the recording path reports itself open with no table to write to');

        $this->assertNull(
            CodSettlementRule::refusalForAssertedSettlement($unmigratedOrder, 'Paid'),
            'unmigrated: the settlement door refuses for want of an event that NO door in this '
            . 'environment can write. That is the INDEFINITE HOLD the owner forbids and `J57`\'s '
            . 'closure-by-disablement: the refusal names a remedy the merchant cannot reach.'
        );
    }

    /**
     * **DIRECTION ONE — NOTHING SILENTLY RELEASES UNVERIFIED MERCHANT CREDIT.**
     *
     * The assertion is the WALLET and not the refusal string, which is the owner's own word
     * *silently*: a rule that returns a refusal and then credits anyway satisfies every assertion
     * made about the refusal, and the money is what the merchant sees.
     *
     * DRIVEN THROUGH THE REAL DOOR, because `OrderObserver::updated()` →
     * `OrderFinancialService::syncFromOrder()` → `markFinancialAsPaid()` is the chain that used to
     * raise the balance, and asserting the rule alone would not exercise it.
     */
    #[Test]
    public function test_an_unevidenced_cod_order_releases_no_credit_through_the_real_door(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        $before = $this->walletBalance($store);

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame($before, $this->walletBalance($store),
            'the store wallet rose for a cash-on-delivery order with no recorded collection. That '
            . 'is unverified merchant credit, released by a door that reported success.');

        $this->assertNotSame('Paid', $this->storedPaymentStatus($order),
            'and the order was represented as settled, which the owner\'s ruling forbids for an '
            . 'unconfirmed collection: it *"may remain pending, but must not be represented as '
            . 'settled"*.');
    }

    /**
     * **DIRECTION TWO — LEGITIMATE MONEY IS NEVER HELD WITH NO WAY TO RELEASE IT.**
     *
     * The same order, the same door, one recorded collection in between. The hold must be
     * CLEARABLE by the merchant's own authorised action and nothing else — no operator step, no
     * migration, no support ticket.
     *
     * THE PAIR IS THE CLAIM. Either case alone is satisfiable by a broken implementation: refuse
     * everything always passes the first, and credit everything always passes this one.
     */
    #[Test]
    public function test_a_recorded_collection_releases_the_held_credit_with_no_operator_step(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        /* PREMISE: the money really is held, so the release below is a release and not a no-op. */
        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertNotSame('Paid', $this->storedPaymentStatus($order), 'premise: the hold');

        $held = $this->walletBalance($store);

        /* THE MERCHANT'S OWN AUTHORISED ACTION, through the service the two doors share. */
        $this->assertTrue(
            app(CodCollectionService::class)->record($order, $this->approvedMerchantEvent($order, $merchant)),
            'the merchant could not record the collection the refusal told them to record'
        );

        (new Order())->flushCache();

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame('Paid', $this->storedPaymentStatus($order),
            'the order stayed unpaid after its collection was recorded with full evidence, so the '
            . 'merchant has no route to the money at all — the closure-by-disablement `J57` '
            . 'refused, arriving through the gate rather than through a disabled door.');

        $this->assertGreaterThan($held, $this->walletBalance($store),
            'the status moved and the wallet did not, so the credit is held after an authoritative '
            . 'collection was recorded. Nothing in the product can release it.');
    }
}
