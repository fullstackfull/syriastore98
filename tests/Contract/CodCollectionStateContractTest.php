<?php

namespace Tests\Contract;

use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use App\Support\Orders\CodCollectionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-FL-03` — THE AUTHORITATIVE COD COLLECTION STATE ON THE ORDER-DETAIL ENDPOINT.
 * =================================================================================================
 *
 * THE OWNER'S APPROVAL OF 2026-12-05, verbatim:
 *
 *     "Approve the additive public API change. Expose the authoritative COD collection state through
 *      the existing authorized order-detail endpoint. Use the existing Flutter COD model and
 *      repository integration. Complete the full server-to-client round trip. A merchant must be
 *      able to reopen an order and see its actual recorded collection status. Distinguish pending
 *      evidence, verified collection and settlement where applicable. Preserve tenant isolation and
 *      authorization. Do not expose unnecessary sensitive evidence or collector data. Maintain
 *      backward compatibility with existing clients. Do not introduce a 401 response that
 *      incorrectly forces the shipped app to log out."
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WAS BROKEN, IN THE SHIPPED APP'S OWN WORDS
 * -------------------------------------------------------------------------------------------------
 *
 * The admin app's `OrderController.lastCodCollection` carried this, as a disclosure rather than a
 * TODO: *"`api/admin/vieworder` carries no key about a cash collection ... so there is nothing to
 * re-read and this is forgotten when the app restarts or the merchant opens another order."* So a
 * merchant recorded a collection, closed the order, reopened it, and the app showed a blank form —
 * and the most natural reading of a blank form is that the first attempt did not take. Against the
 * owner's ruling *"an unconfirmed collection may remain pending, but must not be represented as
 * settled"*, a blank form represents a pending collection as nothing at all.
 *
 * -------------------------------------------------------------------------------------------------
 *  A CONTRACT TEST, AND IT ASSERTS THE COMPATIBILITY HALF AS HARD AS THE NEW HALF
 * -------------------------------------------------------------------------------------------------
 *
 * `Ord008StagedOrderIsUnchangedForOldClientsContractTest` is the precedent and its argument applies
 * unchanged: the risk is not in the new code, it is in what the change might have disturbed. So
 * {@see test_not_one_existing_key_of_the_detail_payload_moves} is a WHOLE-PAYLOAD diff between an
 * order with a recorded collection and the same order without one, minus the declared keys — a field
 * list is always short by the one nobody thought of.
 *
 * AND THE DISCLOSURE HALF IS ASSERTED AS AN ABSENCE, which is the half a presence test cannot make:
 * {@see test_the_payload_never_carries_the_evidence_text_or_the_collector_id} drives an order whose
 * evidence and collector id are distinctive strings and asserts they are nowhere in the response
 * BODY — not in the declared keys, not anywhere. The owner's *"do not expose unnecessary sensitive
 * evidence or collector data"* is a claim about the whole response, so it is asserted about the
 * whole response.
 */
class CodCollectionStateContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * The keys `P04-FL-03` adds. Everything else must be byte-identical.
     *
     * WRITTEN OUT AS LITERALS AND NOT DERIVED FROM {@see CodCollectionState::KEYS}, which is the
     * same choice `Ord008StagedOrderIsUnchangedForOldClientsContractTest::ADDED_KEYS` makes and for
     * the same reason: a list derived from the implementation agrees with it by construction, so
     * adding a key to the payload without declaring it here would pass. An unannounced new key on a
     * shipped endpoint is precisely what a cross-repository contract exists to catch.
     *
     * @var list<string>
     */
    private const ADDED_KEYS = [
        'cod_collection_state',
        'cod_collection_state_label',
        'cod_collection_recording_available',
        'cod_collection_settles',
        'cod_collection_settlement_pending_reason',
        'cod_collection_amount',
        'cod_collection_collected_at',
        'cod_collector_type',
        'cod_collector_type_label',
        'cod_collector_attribution',
    ];

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /** @return array<string, mixed> */
    private function viewOrder(User $merchant, $store, Order $order): array
    {
        $token = User::find($merchant->id)->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id);

        /*
         * THE PREMISE, AND IT IS NOT DECORATION. `ApiResponser::error()` answers HTTP **200** with
         * `{status: 0}`, so a refusal is indistinguishable from success by status code alone — and
         * every "nothing changed" assertion below would hold between two identical error payloads.
         */
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'), 'the endpoint refused: ' . $response->json('message'));

        $data = (array) $response->json('data');

        $this->assertArrayHasKey('order_status_text', $data, 'the payload is not the order detail');

        return $data;
    }

    private function orderIn($store, string $paymentType = 'cod', string $paymentStatus = 'Unpaid'): Order
    {
        $product = Product::forceCreate([
            'name' => 'p04fl03-' . uniqid(), 'slug' => 'p04fl03-' . uniqid(),
            'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        return Order::create([
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'order_date' => now(),
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'name' => $product->name,
                'quantity' => 1, 'price' => 100, 'variant_id' => 0,
            ]]),
            'product_id' => (string) $product->id,
            'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 100,
            'payment_type' => $paymentType, 'payment_status' => $paymentStatus,
            'delivered_status' => 4,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /**
     * A merchant-attested collection that settles, recorded through the service that owns the rules.
     *
     * NOT A RAW INSERT. The whole point of the payload is that it reports what the SETTLEMENT RULES
     * say about a real row, so a fixture that bypassed those rules could produce a row they refuse
     * and the test would be asserting about a state the product cannot reach.
     */
    private function recordMerchantCollection(Order $order, User $recorder, array $overrides = []): void
    {
        $ownerId = (int) DB::table('stores')->where('id', $order->store_id)->value('created_by');

        $this->assertGreaterThan(0, $ownerId, 'premise: the order\'s store has an owner');

        $this->assertTrue(
            app(CodCollectionService::class)->record($order, array_merge([
                'collector_type' => 'merchant',
                'collector_id' => $ownerId,
                'amount' => (float) $order->final_price,
                'collected_at' => '2026-12-01 09:00:00',
                'evidence' => 'cash receipt 4471',
                'recorded_by' => (int) $recorder->id,
                'recorded_by_type' => 'user',
            ], $overrides)),
            'the fixture could not record the collection, so every assertion below would be '
            . 'measuring an order with no event'
        );
    }

    private function aCourierOf(Order $order): DeliveryBoy
    {
        return DeliveryBoy::create([
            'name' => 'Courier for store ' . $order->store_id,
            'email' => 'courier-' . $order->store_id . '-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'created_by' => (int) DB::table('stores')->where('id', $order->store_id)->value('created_by'),
            'store_id' => $order->store_id,
        ]);
    }

    private function merchantWithOrderPermission(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Order');
        $this->assertCurrencyRatesIsMigrated();

        return [User::find($merchant->id), $store];
    }

    // =============================================================================================
    //  THE THREE STATES THE OWNER NAMES
    // =============================================================================================

    /**
     * **PENDING EVIDENCE — a COD order with nothing recorded says so, and says the door is open.**
     *
     * The honest answer for an order nobody has collected yet, and it is PRESENT rather than absent:
     * a client reading these keys needs no branch, which is the shape ORD-008's four keys already
     * established on this endpoint.
     */
    #[Test]
    public function test_a_cod_order_with_no_collection_reports_awaiting_collection(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();

        $payload = $this->viewOrder($merchant, $store, $this->orderIn($store));

        $this->assertSame(CodCollectionState::AWAITING_COLLECTION, $payload['cod_collection_state']);
        $this->assertTrue($payload['cod_collection_recording_available'],
            'the state says the collection is outstanding while the recording path reports itself '
            . 'closed, which is the indefinite hold `GAP-1409` names');
        $this->assertFalse($payload['cod_collection_settles']);
        $this->assertNull($payload['cod_collection_amount']);
        $this->assertNull($payload['cod_collection_collected_at']);
        $this->assertNull($payload['cod_collector_type']);
        $this->assertNull($payload['cod_collector_attribution']);
        $this->assertNotSame('', trim((string) $payload['cod_collection_state_label']));
    }

    /**
     * **VERIFIED COLLECTION — recorded, authoritative, and the order may now be marked paid.**
     *
     * `cod_collection_settles` is the key the app branches on, and it carries the SAME vocabulary
     * the recording endpoint already answers with (`Api\CodCollectionRecordingController::store()`'s
     * `settles` / `settlement_pending_reason`), deliberately: a second spelling of the same fact
     * would be a second thing for the client to get wrong.
     */
    #[Test]
    public function test_a_recorded_merchant_collection_reports_a_verified_collection(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();
        $order = $this->orderIn($store);

        $this->recordMerchantCollection($order, $merchant);

        $payload = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(CodCollectionState::COLLECTION_VERIFIED, $payload['cod_collection_state']);
        $this->assertTrue($payload['cod_collection_settles']);
        $this->assertNull($payload['cod_collection_settlement_pending_reason']);
        $this->assertSame('100.00', $payload['cod_collection_amount']);
        $this->assertNotNull($payload['cod_collection_collected_at']);
        $this->assertSame('merchant', $payload['cod_collector_type']);
        $this->assertNotSame('', trim((string) $payload['cod_collector_type_label']));
    }

    /**
     * **PENDING CONFIRMATION — recorded and NOT settling, with the rule that holds it named.**
     *
     * The owner's *"an unconfirmed collection may remain pending, but must not be represented as
     * settled"*. A merchant-entered COURIER collection is exactly that case: it is written into the
     * collector-liability trail and waits for that courier's own confirmation through
     * `Api\CodCourierConfirmationController`.
     *
     * **THE REASON IS DISCLOSED HERE AND NOT AT THE `payment_status` DOOR, AND THE ASYMMETRY IS
     * DELIBERATE.** `CodSettlementRule::refusalForAssertedSettlement()` withholds the reason from a
     * merchant asserting `Paid`, because at THAT door it is information about another principal's
     * conduct. This endpoint is the merchant's own view of their own order's collection, and the
     * recording endpoint already answers the same string to the same principal for the same order —
     * so publishing it here adds no disclosure, and withholding it would leave the app unable to say
     * which confirmation is outstanding.
     */
    #[Test]
    public function test_a_merchant_entered_courier_collection_reports_pending_confirmation(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();
        $order = $this->orderIn($store);

        $this->recordMerchantCollection($order, $merchant, [
            'collector_type' => 'courier',
            'collector_id' => $this->aCourierOf($order)->id,
            'evidence' => 'signed delivery note 4471',
        ]);

        $payload = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(CodCollectionState::PENDING_CONFIRMATION, $payload['cod_collection_state']);
        $this->assertFalse($payload['cod_collection_settles']);
        $this->assertSame(
            CodSettlementRule::REASON_COURIER_NOT_SELF_CONFIRMED,
            $payload['cod_collection_settlement_pending_reason'],
            'the app cannot tell the merchant which confirmation is outstanding'
        );
        $this->assertSame('courier', $payload['cod_collector_type']);
    }

    /**
     * **SETTLEMENT — the collection settles AND the order is recorded paid.**
     *
     * The third fact the owner names, and it is NOT the same as a verified collection: recording a
     * collection is deliberately not a settlement (owner decision `D-06`), so the two have to be
     * distinguishable or the app cannot tell a merchant whether their remaining action is "mark
     * paid" or "nothing".
     */
    #[Test]
    public function test_a_settled_cod_order_reports_settlement_and_not_merely_a_verified_collection(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();
        $order = $this->orderIn($store);

        $this->recordMerchantCollection($order, $merchant);

        /* Through the door, so the status is written the way the product writes it. */
        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ])->assertOk();

        $this->assertSame('Paid',
            (string) DB::table('orders')->where('id', $order->id)->value('payment_status'),
            'premise: the settlement door refused, so this case would be measuring a verified '
            . 'collection twice');

        $payload = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(CodCollectionState::SETTLED, $payload['cod_collection_state']);
        $this->assertTrue($payload['cod_collection_settles']);
    }

    /**
     * **NOT APPLICABLE — a gateway order carries the keys and claims nothing.**
     *
     * Present and honest, not absent: a client that branched on key presence would read a card
     * order's silence as "awaiting collection", which is a statement about cash on an order whose
     * money the gateway already holds.
     */
    #[Test]
    public function test_a_gateway_order_reports_the_state_as_not_applicable(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();

        $payload = $this->viewOrder($merchant, $store, $this->orderIn($store, 'stripe', 'Paid'));

        $this->assertSame(CodCollectionState::NOT_APPLICABLE, $payload['cod_collection_state']);
        $this->assertFalse($payload['cod_collection_settles']);
        $this->assertNull($payload['cod_collection_settlement_pending_reason']);
        $this->assertNull($payload['cod_collector_type']);
    }

    /**
     * **UNAVAILABLE — where the migration has not run, the state says so instead of lying.**
     *
     * Production is this environment: the authorisation of 2026-12-04 says *"No production execution
     * is authorized"*. Without this case the whole unmigrated branch would be deletable with every
     * test green, and a merchant in such an environment would be told their cash collection is
     * "awaiting collection" through a door that cannot record one.
     */
    #[Test]
    public function test_where_the_migration_has_not_run_the_state_reports_the_mechanism_as_unavailable(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();
        $order = $this->orderIn($store);

        Schema::drop(CodCollectionService::TABLE);

        $this->assertFalse(CodSettlementRule::mechanismIsAvailable(), 'premise: the drop took');

        $payload = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(CodCollectionState::UNAVAILABLE, $payload['cod_collection_state']);
        $this->assertFalse($payload['cod_collection_recording_available']);
        $this->assertNull($payload['cod_collector_type']);
    }

    // =============================================================================================
    //  `J410` — WHOSE WORD THE COLLECTOR TYPE IS
    // =============================================================================================

    /**
     * **A CALLER-CHOSEN COLLECTOR TYPE IS REPORTED AS `reported`; A PLATFORM-DERIVED ONE AS
     * `confirmed`.** `J410`, the residual the 2026-12-04 ruling named rather than closed.
     *
     * The register records it in terms: *"a merchant whose courier took the cash can still record it
     * as a `merchant` collection ... so the cost is the accuracy of the collector-liability trail.
     * Detecting it needs a second attestation."* Nothing can detect the mislabelling — but the
     * PROVENANCE of the label is a fact the platform already holds, in
     * `CodCollectionService::DERIVED_COLLECTOR_TYPE_BY_RECORDER`, and until now it had no reader
     * outside `evidencePolicySubjects()`. Publishing it stops the app presenting a self-attested
     * courier collection as a courier confirmation.
     *
     * IT FAILS CLOSED ON `reported`, which is `collectorTypeWasDerived()`'s own direction: an event
     * whose provenance cannot be established is the merchant's word, not the platform's.
     */
    #[Test]
    public function test_the_collector_attribution_distinguishes_a_derived_type_from_a_claimed_one(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();

        /* CLAIMED — the merchant door takes `collector_type` from the request. */
        $claimed = $this->orderIn($store);
        $this->recordMerchantCollection($claimed, $merchant);

        $this->assertSame(
            CodCollectionState::ATTRIBUTION_REPORTED,
            $this->viewOrder($merchant, $store, $claimed)['cod_collector_attribution'],
            'a type the caller chose is reported as the platform\'s own finding'
        );

        /* DERIVED — the pair the courier door writes, neither half read from its caller. */
        $derived = $this->orderIn($store);
        $courier = $this->aCourierOf($derived);

        $this->recordMerchantCollection($derived, $merchant, [
            'collector_type' => 'courier',
            'collector_id' => $courier->id,
            'evidence' => 'waybill 4471',
            'recorded_by' => (int) $courier->id,
            'recorded_by_type' => 'deliveryboy',
        ]);

        $this->assertSame(
            CodCollectionState::ATTRIBUTION_CONFIRMED,
            $this->viewOrder($merchant, $store, $derived)['cod_collector_attribution'],
            'a courier\'s own confirmation is reported as merely claimed'
        );
    }

    // =============================================================================================
    //  COMPATIBILITY, DISCLOSURE AND ISOLATION
    // =============================================================================================

    /**
     * **NOT ONE EXISTING KEY OF THE DETAIL PAYLOAD MOVES WHEN A COLLECTION IS RECORDED.**
     *
     * A whole-payload diff, which is `Ord008StagedOrderIsUnchangedForOldClientsContractTest`'s own
     * method and its reason: a field list is always short by the one nobody thought of. Recording a
     * collection writes `cod_collection_events` and never `orders`, so a shipped client sees exactly
     * the payload it saw before.
     */
    #[Test]
    public function test_not_one_existing_key_of_the_detail_payload_moves(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();
        $order = $this->orderIn($store);

        $before = $this->viewOrder($merchant, $store, $order);

        $this->recordMerchantCollection($order, $merchant);

        $after = $this->viewOrder($merchant, $store, $order);

        $this->assertSame(
            $before['updated_at'] ?? null,
            $after['updated_at'] ?? null,
            'the order row was touched, which this workflow must never do'
        );

        $strippedBefore = array_diff_key($before, array_flip(self::ADDED_KEYS));
        $strippedAfter = array_diff_key($after, array_flip(self::ADDED_KEYS));

        $this->assertSame(
            array_keys($strippedBefore),
            array_keys($strippedAfter),
            'the payload gained or lost a key beyond the declared ten'
        );
        $this->assertEquals(
            $strippedBefore,
            $strippedAfter,
            'a value an existing consumer reads changed when a cash collection was recorded'
        );
    }

    /**
     * **THE DECLARED KEYS ARE EXACTLY THE TEN, AND THE PAYLOAD GAINED NOTHING ELSE.**
     *
     * Both directions. The second half is what catches an undeclared key, which is the thing a
     * cross-repository contract exists for: the Flutter manifest at
     * `tests/Support/ApiContract/manifests/flutter-response-keys-read.json` is a verbatim copy of
     * what the app publishes, and a server key no client knows about is a contract nobody agreed to.
     */
    #[Test]
    public function test_the_added_keys_are_exactly_the_declared_ten(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();
        $order = $this->orderIn($store);

        $withoutCollection = array_keys($this->viewOrder($merchant, $store, $order));

        $this->recordMerchantCollection($order, $merchant);

        $withCollection = array_keys($this->viewOrder($merchant, $store, $order));

        $this->assertSame($withoutCollection, $withCollection,
            'the key SET depends on whether a collection exists, so a client has to branch on '
            . 'presence — which is what makes an absent key read as a claim');

        $present = array_values(array_intersect($withCollection, self::ADDED_KEYS));
        $expected = self::ADDED_KEYS;
        sort($present);
        sort($expected);

        $this->assertSame($expected, $present, 'a declared key is missing from the payload');

        /*
         * AND NOTHING UNDECLARED. Every `cod`-prefixed key in the payload must be in the declared
         * set, so a later addition cannot ship unannounced.
         */
        $codKeys = array_values(array_filter(
            $withCollection,
            static fn ($key) => str_starts_with((string) $key, 'cod_')
        ));
        sort($codKeys);

        $this->assertSame($expected, $codKeys,
            'the payload carries a `cod_`-prefixed key that is not declared here, so the Flutter '
            . 'manifest does not know about it');
    }

    /**
     * **THE EVIDENCE TEXT, THE COLLECTOR ID AND THE RECORDER ID ARE NOWHERE IN THE RESPONSE.**
     *
     * The owner's *"do not expose unnecessary sensitive evidence or collector data"*, asserted about
     * the WHOLE response body rather than about the declared keys — because a leak through a key
     * nobody declared is exactly the leak a key-by-key assertion cannot see.
     *
     * THE FIXTURE VALUES ARE DISTINCTIVE ON PURPOSE. A generic evidence string like `receipt 1`
     * could appear in the payload by coincidence (an order id, a product name), and the assertion
     * would then be measuring the coincidence rather than the leak.
     */
    #[Test]
    public function test_the_payload_never_carries_the_evidence_text_or_the_collector_id(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();
        $order = $this->orderIn($store);

        $secret = 'ZQXJEVIDENCE' . uniqid() . ' 992211';

        $this->recordMerchantCollection($order, $merchant, ['evidence' => $secret]);

        /* PREMISE: the evidence really was stored, so the absence below is a control and not luck. */
        $stored = (string) DB::table(CodCollectionService::TABLE)
            ->where('order_id', $order->id)->value('evidence');
        $this->assertStringContainsString('ZQXJEVIDENCE', $stored, 'premise: the row holds it');

        $token = User::find($merchant->id)->createToken('auth_token')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'));

        $body = (string) $response->getContent();

        $this->assertStringNotContainsString('ZQXJEVIDENCE', $body,
            'the evidence text reached the client. It is free text a merchant types, it is the '
            . 'field settlement is decided on, and the app needs only to know that it exists.');

        foreach (['recorded_by', 'collector_id', 'evidence'] as $column) {
            $this->assertStringNotContainsString(
                'cod_collection_' . $column,
                $body,
                'the payload publishes `' . $column . '`, which the merchant does not need'
            );
        }
    }

    /**
     * **ANOTHER STORE'S MERCHANT CANNOT READ THE COLLECTION STATE, IN EITHER SPELLING.**
     *
     * A new field on a guarded handler is not guarded by implication — the property
     * `Ord008StagedOrderIsUnchangedForOldClientsContractTest` asserts for its own three keys, for
     * the same reason. Both spellings of the attempt, because they fail at different checks: naming
     * the OTHER store's id (refused by `resolveOwnedStore`) and naming one's OWN store with the
     * other store's order id (refused by the `where('store_id', ...)` on the order lookup).
     *
     * AND THE REFUSAL IS `error()`'s HTTP **200** with `{status: 0}`, never a 401: the shipped app
     * force-clears its session on any 401.
     */
    #[Test]
    public function test_another_stores_merchant_cannot_read_the_collection_state(): void
    {
        [$merchantA, $storeA] = $this->merchantWithOrderPermission();
        [$merchantB, $storeB] = $this->merchantWithOrderPermission();

        $orderB = $this->orderIn($storeB);
        $this->recordMerchantCollection($orderB, $merchantB, ['evidence' => 'ZQXJLEAK 992211']);

        /* PREMISE: there really is a state to leak. */
        $this->assertSame(
            CodCollectionState::COLLECTION_VERIFIED,
            $this->viewOrder($merchantB, $storeB, $orderB)['cod_collection_state']
        );

        $token = User::find($merchantA->id)->createToken('auth_token')->plainTextToken;

        foreach ([
            'naming store B' => '/api/admin/vieworder?store_id=' . $storeB->id . '&order_id=' . $orderB->id,
            'naming store A with B\'s order' => '/api/admin/vieworder?store_id=' . $storeA->id . '&order_id=' . $orderB->id,
        ] as $how => $uri) {
            $response = $this->withHeader('Authorization', 'Bearer ' . $token)->getJson($uri);

            $this->assertSame(200, $response->getStatusCode(), $how . ': a 401 would log the app out');
            $this->assertNotSame(1, (int) $response->json('status'), $how . ': another store\'s order was served');
            $this->assertStringNotContainsString('ZQXJLEAK', (string) $response->getContent(), $how);
            $this->assertStringNotContainsString(
                CodCollectionState::COLLECTION_VERIFIED,
                (string) $response->getContent(),
                $how . ': the collection state leaked even though the order did not'
            );
        }

        /* AND THE CONTROL, so the refusals above are the predicate and not a broken endpoint. */
        $own = $this->orderIn($storeA);
        $this->assertSame(
            CodCollectionState::AWAITING_COLLECTION,
            $this->viewOrder($merchantA, $storeA, $own)['cod_collection_state']
        );
    }

    /**
     * **THE SHARED ORDER BUILDER IS UNTOUCHED, SO A SHOPPER'S OWN ORDER PAYLOAD IS UNCHANGED.**
     *
     * `Order::order_detail()` is shared by this admin endpoint, the storefront endpoint
     * (`api/{slug}/order-detail`) and the merchant web order screen — the same method, the same
     * keys. The collection state is added in `ViewOrder` and NOT there, which is where `ORD-008`
     * put its stage and where `order_source` is deliberately kept out. A shopper has no business
     * reading which courier a merchant says took the cash.
     */
    #[Test]
    public function test_the_shared_order_detail_builder_gains_no_cod_key(): void
    {
        [$merchant, $store] = $this->merchantWithOrderPermission();
        $order = $this->orderIn($store);

        $before = (array) Order::order_detail($order->id);

        $this->recordMerchantCollection($order, $merchant);
        (new Order())->flushCache();

        $after = (array) Order::order_detail($order->id);

        $this->assertEquals($before, $after, 'the shared order builder changed shape');

        foreach (self::ADDED_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $after, 'the shared builder gained ' . $key);
        }
    }
}
