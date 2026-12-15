<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\DeliveryBoy;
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
 * `P04-COD-01` — THE **ADMIN API** DOOR A MERCHANT RECORDS A CASH COLLECTION THROUGH.
 * =================================================================================================
 *
 * WHAT THIS FILE IS ABOUT, IN ONE SENTENCE: a merchant using the shipped Flutter admin app can now
 * record that the cash for a COD parcel was collected, and then settle the order — which before
 * 2026-12-04 they could do in a browser and not in the app, and which from 2026-12-04 they must do
 * before the app will let them mark the order paid at all.
 *
 * WHY THE DOOR EXISTS AT ALL. `P04-COD-01` migrated `cod_collection_events` under the owner's
 * authorisation of 2026-12-04: *"Development and test preparation of the COD collection-evidence
 * table and surface is authorized. No production execution is authorized."*
 * `CodSettlementRule::mechanismIsAvailable()` is keyed on that table, so the migration flipped BOTH
 * payment-status doors from permissive to requiring an authoritative collection event — including
 * `Api\DashboardController::updateStatus()`, which the shipped app calls. The recording surface was
 * a `routes/web.php` door needing a session cookie, so the gate would have told an app merchant to
 * record the collection in an app with nowhere to record it: the locked door owner ruling `J57`
 * refuses in terms. `Ord008FulfilmentStageApiDoorTest` is the precedent for closing that kind of
 * gap, and the same owner language authorised it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE THREE PRINCIPALS A `custom.auth` DOOR REALLY ADMITS
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: `custom.auth` logs a token's owner into whichever guard matches the TOKENABLE CLASS —
 * `Customer`→`customers`, `User`→`web`, `DeliveryBoy`→`deliveryboy`. So a shopper's and a driver's
 * token both PASS the middleware while `\Auth::user()` stays null, and a handler shaped
 * `if (! auth('x')->user()) { $id = $request->some_id; }` takes the attacker-controlled branch:
 * thirty-one measured handlers. **A customer-token probe alone cannot test the trap** — a
 * `Customer` may take the safe branch for an unrelated reason — so both are driven here, each
 * asserting that nothing was written.
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY REFUSAL IS KEYED ON ITS REASON, NEVER ON A STATUS CODE
 * -------------------------------------------------------------------------------------------------
 *
 * `ApiResponser::error()` answers HTTP **200** with `{status: 0}`, so on this surface the status
 * code tells almost nothing apart: a missing order, an unmigrated table and all of
 * `CodCollectionService`'s field refusals are the same 200. Each case below keys on the SENTENCE.
 *
 *     `status: 0` + a named-field sentence        `CodCollectionService::rejectionReason()`
 *     `status: 0` + 'Order not found.'            the missing row
 *     `status: 0` + MESSAGE_MECHANISM_UNAVAILABLE no migration in this environment
 *     HTTP 403 + `status: 'error'`                `OrderPolicy::recordCashCollection`, or a
 *                                                 principal that is not a `User` at all
 *
 * **AND NEVER A 401, ON ANY PATH.** The shipped app force-clears its session on any 401, so a 401
 * here would sign a merchant out of the whole app. Asserted on every refusal.
 *
 * @see \App\Http\Controllers\Api\CodCollectionRecordingController
 * @see \Tests\Feature\Commerce\CodSettlementWorkflowTest  the same workflow on the web door
 * @see \Tests\Feature\Commerce\CodCourierConfirmationTest the courier's own confirmation
 */
final class CodCollectionApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/orders/cod-collection';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['store_wallets', 'store_order_financials'] as $table) {
            $this->assertTrue(Schema::hasTable($table),
                $table . ' is absent, so every money assertion in this file would be vacuous.');
        }

        $this->assertTrue(Schema::hasTable(CodCollectionService::TABLE),
            'cod_collection_events is absent, so this door would answer '
            . 'MESSAGE_MECHANISM_UNAVAILABLE to everything and every case here would pass by '
            . 'being refused for the wrong reason. The migration is '
            . 'database/migrations/2026_12_04_000100_create_cod_collection_events_table.php.');
    }

    /**
     * A merchant holding `Manage Order`, their store with a provisioned wallet, and one COD order
     * of 250.00 — the figure a collection has to match, because settlement is "the cash collected
     * equals what is owed" and an amount assertion against 0 is vacuous.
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
            'payment_status' => 'Unpaid',
            'payment_type' => 'cod',
            'final_price' => 250.00,
            'product_price' => 250.00,
            'product_json' => '[]',
        ], $overrides));

        return [User::find($merchant->id), $store, $order];
    }

    private function asUser(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $user->createToken('auth_token')->plainTextToken
        );
    }

    /** The merchant-collected shape, which is the one a merchant may attest on their own word. */
    private function merchantCollection(Store $store, Order $order, array $overrides = []): array
    {
        $ownerId = (int) DB::table('stores')->where('id', $store->id)->value('created_by');

        $this->assertGreaterThan(0, $ownerId,
            'premise: the order\'s store has an owner, whom the merchant-side collection rule '
            . 'resolves the collector against. Without one every case here measures a fixture '
            . 'fault rather than the rule.');

        return array_merge([
            'order_id' => $order->id,
            'collector_type' => 'merchant',
            'collector_id' => $ownerId,
            'amount' => 250.00,
            'collected_at' => '2026-12-01 09:00:00',
            /* A DIGIT RUN, which the traceable-reference floor requires —
               CodSettlementRule::evidenceCarriesATraceableReference(). */
            'evidence' => 'cash receipt 4471',
        ], $overrides);
    }

    private function storedEvents(Order $order): array
    {
        return DB::table(CodCollectionService::TABLE)
            ->where('order_id', $order->id)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();
    }

    private function walletBalance(Store $store): float
    {
        return round((float) DB::table('store_wallets')
            ->where('store_id', $store->id)
            ->value('available_balance'), 2);
    }

    private function storedPaymentStatus(Order $order): string
    {
        return (string) DB::table('orders')->where('id', $order->id)->value('payment_status');
    }

    // =============================================================================================
    //  THE WHOLE POINT: WHAT A MERCHANT CAN NOW DO FROM THE APP
    // =============================================================================================

    /**
     * **RECORD THE COLLECTION, THEN SETTLE — BOTH OVER THE API, END TO END.**
     *
     * This is the case the endpoint exists for, and it is deliberately the long one: the second
     * half (`orders/update-status` succeeding) is what proves the first half produced
     * AUTHORITATIVE evidence rather than merely a row. A test that stopped at `status: 1` would
     * pass against a door that wrote an event the settlement rule then refuses — which is exactly
     * what a merchant-entered COURIER collection does, and is the next case.
     */
    #[Test]
    public function test_a_merchant_records_a_collection_over_the_api_and_can_then_settle(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        $this->assertSame(0.00, $this->walletBalance($store), 'premise: the wallet starts empty.');

        $record = $this->asUser($merchant)
            ->postJson(self::URI, $this->merchantCollection($store, $order));

        $record->assertOk();

        $this->assertSame(1, (int) $record->json('status'),
            'the recording was refused: ' . (string) $record->json('data.message'));

        $this->assertTrue((bool) $record->json('data.settles'),
            'the event was recorded but does not settle the order, so the merchant is no better '
            . 'off than before. Reason given: '
            . var_export($record->json('data.settlement_pending_reason'), true));

        $this->assertNull($record->json('data.settlement_pending_reason'),
            'a settling event still named a pending reason, so a client cannot tell the two cases '
            . 'apart.');

        $events = $this->storedEvents($order);

        $this->assertCount(1, $events, 'exactly one event was written.');

        $this->assertSame((int) $merchant->id, (int) $events[0]['recorded_by'],
            'the event was attributed to somebody other than the authenticated principal. '
            . '`recorded_by` must come from the session and never from the request: a '
            . 'caller-supplied value lets a merchant attribute their own entry to somebody else, '
            . 'which breaks the collector-liability trail the owner\'s 2026-10-24 decision keeps.');

        $this->assertSame('user', (string) $events[0]['recorded_by_type'],
            'the recorder KIND was not the literal this door writes. `J410`: a merchant posting '
            . '`recorded_by_type=deliveryboy` would self-attest a COURIER confirmation, and the '
            . '`users` and `delivery_boys` id spaces collide so nothing downstream could tell.');

        $this->assertSame((int) $store->id, (int) $events[0]['store_id'],
            'the event was filed under a store other than the order\'s own. The write takes '
            . '`store_id` from `$order->store_id` after the policy has vouched for the order, '
            . 'never from request input.');

        /* AND NOW THE SETTLEMENT, through the door the shipped app already calls. */
        $settle = $this->asUser($merchant)->postJson('/api/admin/orders/update-status', [
            'product_order_id' => $order->product_order_id,
            'delivered_status' => (int) $order->delivered_status,
            'payment_status' => 'Paid',
            'note' => '',
        ]);

        $settle->assertOk();

        $this->assertTrue((bool) $settle->json('success'),
            'the settlement was refused although an authoritative collection had just been '
            . 'recorded through the platform\'s own door. Body: ' . $settle->getContent());

        $this->assertSame('Paid', $this->storedPaymentStatus($order),
            'the order did not reach `Paid` with authoritative evidence in hand. The gate must '
            . 'refuse an UNEVIDENCED settlement, not every settlement — closure by disablement is '
            . 'what owner ruling `J57` refused.');

        $this->assertSame(250.00, $this->walletBalance($store),
            'the merchant was not credited for cash they are recorded as having collected. That is '
            . 'the other half of `J57`: the wallet is withheld for want of evidence, so evidence '
            . 'must release it.');
    }

    /**
     * **AND A MERCHANT-ENTERED *COURIER* COLLECTION RECORDS WITHOUT SETTLING — THE OWNER'S OWN
     * WORDING, NOT A SOFTENING.**
     *
     * `J270`, 2026-12-03: *"An unconfirmed collection may remain pending, but must not be
     * represented as settled."* So the row exists — a merchant reporting what a courier told them
     * is legitimate and the liability trail keeps it — and the money does not move until that
     * courier confirms through their own door.
     *
     * THE REASON IS ASSERTED BY NAME. A case that only checked "the wallet did not move" would
     * also pass if the door had refused the write outright, which is the opposite behaviour and
     * would close a merchant's only way to report a courier's collection.
     */
    #[Test]
    public function test_a_merchant_entered_courier_collection_is_recorded_but_does_not_settle(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        $courier = DeliveryBoy::forceCreate([
            'name' => 'Courier',
            'email' => 'courier-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'store_id' => $store->id,
            /* `delivery_boys.created_by` is NOT NULL with no model default. */
            'created_by' => $store->created_by,
        ]);

        $response = $this->asUser($merchant)->postJson(self::URI, $this->merchantCollection($store, $order, [
            'collector_type' => 'courier',
            'collector_id' => $courier->id,
            'evidence' => 'signed delivery note 4471',
        ]));

        $response->assertOk();

        $this->assertSame(1, (int) $response->json('status'),
            'a merchant could not record what a courier told them, which removes a legitimate '
            . 'action. The owner kept this recordable on purpose. Refusal: '
            . (string) $response->json('data.message'));

        $this->assertCount(1, $this->storedEvents($order),
            'the pending collection left no row, so the collector-liability trail has a gap '
            . 'exactly where the owner asked it be kept.');

        $this->assertFalse((bool) $response->json('data.settles'),
            'a collection the assigned courier has not confirmed was reported as settling. '
            . '*"must not be represented as settled."*');

        $this->assertSame(
            CodSettlementRule::REASON_COURIER_NOT_SELF_CONFIRMED,
            (string) $response->json('data.settlement_pending_reason'),
            'the pending reason is not the self-confirmation one, so either another rule refused '
            . 'first — in which case this case is not measuring `J270` — or the reason vocabulary '
            . 'has changed and a client branching on it is now wrong.'
        );

        $this->assertSame('Unpaid', $this->storedPaymentStatus($order));
        $this->assertSame(0.00, $this->walletBalance($store),
            'an unconfirmed collection credited the wallet.');
    }

    /**
     * **A POSTED `recorded_by_type` AND `recorded_by` ARE IGNORED. THIS IS `J410` ITSELF.**
     *
     * OWNER RULING, 2026-12-03: *"Collector identity and type must be derived from authoritative
     * authenticated identity, assignment and authorized collection context. Caller-selected
     * strings must not determine which security or evidence policy applies."*
     *
     * **ADDED BECAUSE THE FIRST VERSION OF THIS FILE DID NOT CATCH THE DEFECT.** Three mutations
     * were applied to the handler and ALL THREE SURVIVED a green run of the ten cases around this
     * one: `'recorded_by_type' => $request->input('recorded_by_type', 'user')`,
     * `'recorded_by' => $request->input('recorded_by', $actor->id)`, and the `instanceof User`
     * limb replaced by `if (false)`. Every case posted a body with neither key, so each mutant's
     * DEFAULT answered and the assertions held. A fixture that never sends the hostile value
     * cannot test a rule about hostile values -- which is this project's own recorded failure mode,
     * and it arrived in the file written to close exactly this defect class.
     *
     * WHY EACH HALF MATTERS, SEPARATELY:
     *
     *   `recorded_by_type` SELECTS WHICH EVIDENCE POLICY APPLIES. `CodSettlementRule`'s
     *   `collectorAuthorityRefusal()` reads it to tell a courier's own self-confirmation from a
     *   merchant's report of one, and `CodCollectionService::collectorTypeWasDerived()` reads it to
     *   decide whether the collector type was derived from authenticated context or merely claimed.
     *   A merchant posting `recorded_by_type=deliveryboy` with their own id as `collector_id` would
     *   therefore manufacture a courier self-confirmation and settle the order -- and the `users`
     *   and `delivery_boys` id spaces COLLIDE, so nothing downstream could detect it.
     *
     *   `recorded_by` IS THE LIABILITY TRAIL. The owner's 2026-10-24 decision requires the actual
     *   collector and recorder be recorded; a caller-supplied value lets a merchant attribute their
     *   own entry to a member of staff.
     *
     * THE POSTED VALUES ARE PLAUSIBLE AND NOT ABSURD, on purpose: a real `delivery_boys` row of
     * this store and a real `users` row of it, so the write would succeed if the keys were read.
     * A nonsense value could be refused by a validator for the wrong reason and prove nothing.
     */
    #[Test]
    public function test_a_posted_recorder_identity_is_ignored_in_favour_of_the_session(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        $courier = DeliveryBoy::forceCreate([
            'name' => 'Courier',
            'email' => 'courier-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $order->deliveryboy_id = $courier->id;
        $order->save();

        $staff = $this->makeMerchant();
        $staff->current_store = $store->id;
        $staff->save();

        $this->assertNotSame((int) $merchant->id, (int) $staff->id,
            'premise: the posted recorder id differs from the session one. If they were equal this '
            . 'case could not tell a handler that reads the session from one that reads the '
            . 'request -- which is exactly how the first version of it passed against the mutant.');

        $response = $this->asUser($merchant)->postJson(self::URI, $this->merchantCollection($store, $order, [
            /* The collector really is the assigned courier, so the only thing standing between
               this request and a manufactured COURIER SELF-CONFIRMATION is the recorder kind. */
            'collector_type' => 'courier',
            'collector_id' => $courier->id,
            'evidence' => 'signed delivery note 4471',
            'recorded_by_type' => 'deliveryboy',
            /*
             * `$staff->id` AND NOT `$courier->id`, AND THAT IS NOT A STYLE CHOICE -- THE FIRST
             * VERSION OF THIS CASE POSTED THE COURIER'S ID AND THE MUTANT SURVIVED.
             *
             * `delivery_boys.id` and `users.id` are two unrelated sequences that both start at 1,
             * so in this fixture the courier's id and the merchant's id are BOTH 1: the hostile
             * value and the honest value were the same number, and
             * `assertSame($merchant->id, $events[0]['recorded_by'])` could not tell a handler that
             * reads the session from one that reads the request. That is the id-space collision
             * this very file's docblock warns about, arriving inside the test written to catch it.
             *
             * `$staff` is a real `users` row of this store with a DIFFERENT id, so the two answers
             * are distinguishable and a handler reading the request fails here.
             */
            'recorded_by' => $staff->id,
        ]));

        $response->assertOk();

        $this->assertSame(1, (int) $response->json('status'),
            'premise: the event was recorded, so the assertions below are about WHAT was recorded '
            . 'rather than about a refusal. Refusal: ' . (string) $response->json('data.message'));

        $events = $this->storedEvents($order);
        $this->assertCount(1, $events);

        $this->assertSame('user', (string) $events[0]['recorded_by_type'],
            'THE POSTED `recorded_by_type` WAS WRITTEN. This door\'s principal is always a `users` '
            . 'row -- the `instanceof User` limb refuses everything else -- so the literal is the '
            . 'only honest value, and reading the request here hands `J410` straight back: the '
            . 'caller chooses which evidence policy applies to their own event.');

        $this->assertSame((int) $merchant->id, (int) $events[0]['recorded_by'],
            'THE POSTED `recorded_by` WAS WRITTEN, so a merchant can attribute their own entry to '
            . 'somebody else and the collector-liability trail the owner asked to be kept names '
            . 'the wrong principal.');

        $this->assertFalse((bool) $response->json('data.settles'),
            'the manufactured courier self-confirmation SETTLED the order. This is the whole harm: '
            . 'with the recorder kind read from the request, `collectorAuthorityRefusal()` sees a '
            . 'courier confirming their own collection and releases the wallet.');

        $this->assertSame(
            CodSettlementRule::REASON_COURIER_NOT_SELF_CONFIRMED,
            (string) $response->json('data.settlement_pending_reason'),
            'the event was judged by the wrong rule.'
        );

        $this->assertSame(0.00, $this->walletBalance($store),
            'and the wallet moved on a collection no courier has confirmed.');

        /*
         * AND THE STAFF MEMBER IS NAMED NOWHERE, which is the second half of the attribution
         * claim: asserting the merchant's id alone would also pass if the handler wrote a
         * constant.
         */
        $this->assertNotSame((int) $staff->id, (int) $events[0]['recorded_by']);
    }

    // =============================================================================================
    //  THE `custom.auth` TRAP — BOTH PRINCIPALS, BECAUSE ONE PROVES NOTHING
    // =============================================================================================

    /**
     * A SHOPPER'S TOKEN PASSES THE MIDDLEWARE AND IS STILL REFUSED, writing nothing.
     *
     * Not a hypothetical principal: `POST api/{slug}/register` is declared with `['APILog']` and no
     * auth and ends in `createToken()`, so two unauthenticated requests mint a token that passes
     * `custom.auth`. Abilities are decorative here — CLAUDE.md records that `CheckAbilities` is
     * imported in `routes/api.php` and never used, and every token carries `['*']`.
     */
    #[Test]
    public function test_a_shopper_token_passes_the_middleware_and_is_still_refused(): void
    {
        [, $store, $order] = $this->codOrder();

        $customer = Customer::forceCreate([
            'first_name' => 'Parcel',
            'last_name' => 'Buyer',
            'email' => 'buyer-' . uniqid() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
        ]);

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $customer->createToken('auth_token')->plainTextToken
        )->postJson(self::URI, $this->merchantCollection($store, $order));

        $this->assertNotSame(1, (int) $response->json('status'),
            'a shopper recorded a cash collection on a merchant\'s order.');

        $this->assertSame(403, $response->getStatusCode(),
            'expected the policy\'s 403. Got ' . $response->getStatusCode() . ' '
            . $response->getContent());

        $this->assertNotSame(401, $response->getStatusCode(),
            'a 401 force-logs-out the shipped app.');

        $this->assertSame([], $this->storedEvents($order));
    }

    /**
     * THE SECOND HALF OF THE SAME TRAP. A `DeliveryBoy` lands in the `deliveryboy` guard, and
     * `OrderPolicy::recordCashCollection` is type-hinted `User` — so a driver is never its actor
     * and the refusal has to come from this handler establishing that there IS a `User` first.
     *
     * AND THE DRIVER IS ASSIGNED TO THIS VERY ORDER, which is the strongest form: they have a
     * genuine relationship to it and their own door through which to confirm a collection
     * ({@see \App\Http\Controllers\Api\CodCourierConfirmationController}). What they may not do is
     * write an event through the MERCHANT's door, where `recorded_by_type` is the literal `'user'`
     * — that would file a courier's confirmation as a merchant's entry and the ids collide.
     */
    #[Test]
    public function test_a_driver_token_passes_the_middleware_and_is_still_refused(): void
    {
        [, $store, $order] = $this->codOrder();

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver',
            'email' => 'driver-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $order->deliveryboy_id = $driver->id;
        $order->save();

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $driver->createToken('auth_token')->plainTextToken
        )->postJson(self::URI, $this->merchantCollection($store, $order));

        $this->assertNotSame(1, (int) $response->json('status'),
            'a driver recorded a collection through the merchant door, which files it as a '
            . 'merchant entry.');

        $this->assertSame(403, $response->getStatusCode(),
            'expected 403. Got ' . $response->getStatusCode() . ' ' . $response->getContent());

        $this->assertNotSame(401, $response->getStatusCode());

        $this->assertSame([], $this->storedEvents($order));
    }

    /**
     * **THE `instanceof User` LIMB IS LOAD-BEARING, AND ONLY A DIRECT CALL CAN SHOW IT.**
     *
     * ADDED BECAUSE A MUTATION SURVIVED. Replacing the limb with `if (false)` left the two
     * token cases above GREEN, and the reason is instructive rather than a test fault: over an
     * HTTP route `custom.auth` logs a `Customer` into the `customers` guard, so `\Auth::user()`
     * -- the `web` guard -- is **null**, and `Gate::forUser(null)->allows()` refuses anyway
     * because `canBeCalledWithUser()` defers to `methodAllowsGuests()` and
     * `OrderPolicy::recordCashCollection(User $actor, ...)` is non-nullable. So both paths give
     * 403 and the HTTP cases cannot discriminate.
     *
     * WHAT THE LIMB REALLY GUARDS is the `GAP-307` shape: a request on which the DEFAULT guard is
     * `customers`. Then `\Auth::user()` returns a `Customer`, `canBeCalledWithUser()` answers
     * true, and `$policy->recordCashCollection($customer, $order)` is a **TypeError and an HTTP
     * 500** -- not a refusal. CLAUDE.md records that `actingAs($c, 'customers')` makes `customers`
     * the default guard and hides the question, and that a handler-level check behind middleware is
     * invisible to an HTTP test, so the handler is called DIRECTLY here. The same limb in
     * `updateFulfilmentStage()` carries this reasoning in its own comment and nothing drove it.
     *
     * THE ASSERTION IS THE STATUS AND THE ABSENCE OF A ROW, because what distinguishes the two
     * implementations is a clean 403 versus an exception -- and an exception leaves the row in
     * exactly the state a "nothing was written" assertion demands, which is why that assertion
     * alone would not catch it.
     */
    #[Test]
    public function test_a_non_user_principal_on_the_default_guard_is_refused_cleanly(): void
    {
        [, $store, $order] = $this->codOrder();

        $customer = Customer::forceCreate([
            'first_name' => 'Parcel',
            'last_name' => 'Buyer',
            'email' => 'buyer-' . uniqid() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
        ]);

        /* MAKES `customers` THE DEFAULT GUARD, which is the whole point of this case. */
        $this->actingAs($customer, 'customers');

        $this->assertInstanceOf(Customer::class, \Auth::user(),
            'premise: the default guard really resolves a `Customer`. If it does not, this case '
            . 'measures the same thing the HTTP cases do and the limb is still undriven.');

        $request = \Illuminate\Http\Request::create(self::URI, 'POST',
            $this->merchantCollection($store, $order));

        $response = app(\App\Http\Controllers\Api\CodCollectionRecordingController::class)
            ->store($request, app(CodCollectionService::class));

        $this->assertSame(403, $response->getStatusCode(),
            'a non-`User` principal on the default guard was not refused cleanly. A TypeError from '
            . '`OrderPolicy::recordCashCollection(User $actor, ...)` would be an HTTP 500, which is '
            . 'an implementation fault wearing a guard\'s clothes -- and it leaves no row either, '
            . 'so a row-count assertion cannot tell them apart. Got '
            . $response->getStatusCode() . ' ' . $response->getContent());

        $this->assertSame([], $this->storedEvents($order));
    }

    // =============================================================================================
    //  TENANCY AND PERMISSION
    // =============================================================================================

    /**
     * ANOTHER STORE'S ORDER IS REFUSED, AND NOTHING SUPPLIES THAT BUT THE POLICY.
     *
     * `Order` is **not** in `config/tenancy.php`'s `scoped_models`, so `Order::find()` reaches
     * every tenant's orders and no global scope narrows it — `null_tenant => 'open'` means it
     * would add no predicate even if it were registered. `OrderPolicy::recordCashCollection` is
     * the only control on the row, and a posted `store_id` is no part of it: this endpoint accepts
     * none at all, and one is posted here to prove it changes nothing.
     */
    #[Test]
    public function test_a_merchant_cannot_record_against_another_stores_order(): void
    {
        [$attacker, , ] = $this->codOrder();
        [, $victimStore, $victimOrder] = $this->codOrder();

        $response = $this->asUser($attacker)->postJson(self::URI, array_merge(
            $this->merchantCollection($victimStore, $victimOrder),
            ['store_id' => $victimStore->id]
        ));

        $this->assertSame(403, $response->getStatusCode(),
            'a merchant reached another store\'s order through the API collection door. Expected '
            . 'the policy\'s 403; got ' . $response->getStatusCode() . ' '
            . $response->getContent());

        $this->assertSame([], $this->storedEvents($victimOrder),
            'an event was recorded against another store\'s order.');
    }

    /** WITHOUT `Manage Order`, NOTHING — keyed on the 403 the policy produces. */
    #[Test]
    public function test_a_staff_member_without_manage_order_is_refused(): void
    {
        [, $store, $order] = $this->codOrder();

        $outsider = $this->makeMerchant();
        $outsider->current_store = $store->id;
        $outsider->save();

        $response = $this->asUser(User::find($outsider->id))
            ->postJson(self::URI, $this->merchantCollection($store, $order));

        $this->assertSame(403, $response->getStatusCode(),
            'a principal holding no `Manage Order` ability recorded a cash collection. Got '
            . $response->getStatusCode());

        $this->assertSame([], $this->storedEvents($order));
    }

    // =============================================================================================
    //  THE SERVICE'S OWN RULES REACH THE CALLER, AND NOTHING IS COERCED ON THE WAY
    // =============================================================================================

    /**
     * **A SHORT COLLECTION IS REFUSED AND THE SENTENCE SAYS WHY.**
     *
     * 240.00 against a 250.00 order is a PARTIAL collection, which this product has no record
     * shape for and must never read as settlement. Keyed on the sentence rather than on `status`,
     * because every refusal on this surface is the same 200.
     */
    #[Test]
    public function test_a_collection_that_does_not_settle_the_order_is_refused_by_name(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        $response = $this->asUser($merchant)->postJson(self::URI,
            $this->merchantCollection($store, $order, ['amount' => 240.00]));

        $response->assertOk();

        $this->assertSame(0, (int) $response->json('status'));

        $this->assertStringContainsString('amount', (string) $response->json('data.message'),
            'the refusal does not name the field, so a merchant cannot tell a short collection '
            . 'from a bad collector id. The named sentence is `CodCollectionService`\'s and the '
            . 'door must not stand a validator in front of it. Got: '
            . (string) $response->json('data.message'));

        $this->assertSame([], $this->storedEvents($order));
    }

    /**
     * **A POSTED `collector_id` IS JUDGED AND NOT COERCED.**
     *
     * The same one-character finding the web door carried: a `(int)` cast before the service sees
     * the value makes `collector_id[]=99` arrive as the integer **1** and `7abc` as **7**, both
     * ACCEPTED, writing a false id into the collector-liability trail. The service's rule is
     * `filter_var(..., FILTER_VALIDATE_INT)`, which answers false for both — but only if nothing
     * casts first, and a service-level test passes either way, so only a door-level case can find
     * it.
     */
    #[Test]
    public function test_a_posted_collector_id_is_judged_and_not_coerced(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        foreach ([
            'an array' => ['99'],
            'trailing garbage' => '7abc',
            'a negative' => -1,
            'zero' => 0,
        ] as $label => $value) {
            $response = $this->asUser($merchant)->postJson(self::URI,
                $this->merchantCollection($store, $order, ['collector_id' => $value]));

            $this->assertSame(0, (int) $response->json('status'), sprintf(
                'a %s collector_id was accepted. Body: %s', $label, $response->getContent()));

            $this->assertSame([], $this->storedEvents($order), sprintf(
                'a %s collector_id wrote a row.', $label));
        }
    }

    /**
     * **A REPLAY IS A REFUSAL AND NOT A SECOND COLLECTION.** *"Prevent replay, duplicate
     * collection."*
     *
     * Two guarantees in one case: the service re-asks its rules, and the migrated table carries a
     * UNIQUE key on `order_id` — so even a write that got past the rules could not land twice.
     * Asserted by counting rows, because `status: 0` alone would also be satisfied by the door
     * refusing the FIRST request.
     */
    #[Test]
    public function test_a_replayed_recording_is_refused_and_writes_no_second_row(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        $first = $this->asUser($merchant)
            ->postJson(self::URI, $this->merchantCollection($store, $order));

        $this->assertSame(1, (int) $first->json('status'),
            'premise: the first recording landed, so the replay below is a replay. Refusal: '
            . (string) $first->json('data.message'));

        $second = $this->asUser($merchant)
            ->postJson(self::URI, $this->merchantCollection($store, $order, [
                'amount' => 250.00,
                'evidence' => 'cash receipt 9999',
            ]));

        $second->assertOk();

        $this->assertSame(0, (int) $second->json('status'),
            'the replay was accepted: ' . $second->getContent());

        $this->assertCount(1, $this->storedEvents($order),
            'a second collection row exists for one order. Partial collection is a concept this '
            . 'product does not have, so two rows is two full settlements.');

        $this->assertSame('cash receipt 4471', (string) $this->storedEvents($order)[0]['evidence'],
            'the replay OVERWROTE the first event\'s evidence, which is worse than accepting it: '
            . 'the record of what actually happened is gone.');
    }

    /**
     * **A FAILED WRITE MUST NOT CLAIM A COLLECTION THAT IS NOT THERE.**
     *
     * All three COD doors mapped EVERY `record()` failure to *"This order already has a recorded
     * cash collection"*. For a replay that sentence is true, and the replay is the designed cause
     * -- but it is not the only one `record()` returns false for, and the others are money paths:
     * a merchant who reads it stops chasing cash that was never recorded, and the row they are
     * told exists is not there to be found by anybody auditing later.
     *
     * THE CASE THAT SEPARATES THE TWO, and the reason it is worth a test rather than an argument:
     * the unique index is on `order_id` ALONE while `verifiedCollectionForOrder()` reads
     * `order_id` AND `store_id`. So an event row carrying this order's id under a DIFFERENT store
     * -- a cross-store data fault, exactly what that `store_id` predicate exists to catch -- makes
     * the insert fail while this store genuinely has no collection. The old mapping answered
     * "already recorded" there, which was false in the one situation where being told the truth
     * matters most.
     *
     * Both directions in one case: the sibling above pins the REPLAY wording, this pins that the
     * wording is not given when it would be untrue. Asserting only "the message differs" would
     * pass if the door started answering a stack trace, so the positive half is asserted too.
     */
    #[Test]
    public function test_a_write_that_fails_for_another_reason_does_not_claim_a_recorded_collection(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        /* A SECOND REAL STORE, so the row below is a data fault and not a dangling reference. */
        $otherMerchant = $this->makeMerchant();
        $otherStore = $this->makeStore($otherMerchant, ['default_language' => 'en']);

        DB::table(CodCollectionService::TABLE)->insert([
            'order_id' => $order->id,
            'store_id' => $otherStore->id,
            'collector_type' => 'merchant',
            'collector_id' => (int) $otherMerchant->id,
            'amount' => 250.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'cash receipt 1234',
            'recorded_by' => (int) $otherMerchant->id,
            'recorded_by_type' => 'user',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $collections = app(CodCollectionService::class);

        $this->assertNull($collections->verifiedCollectionForOrder((int) $order->id, $store->id),
            'premise: this store DOES have a collection for the order, so the case below would be '
            . 'measuring an ordinary replay rather than the cross-store fault it is about.');

        $response = $this->asUser($merchant)
            ->postJson(self::URI, $this->merchantCollection($store, $order));

        $response->assertOk();

        $this->assertSame(0, (int) $response->json('status'),
            'premise: the write succeeded, so there is no failure message to judge. '
            . 'Body: ' . $response->getContent());

        $this->assertNotSame(
            (string) __('This order already has a recorded cash collection.'),
            (string) $response->json('data.message'),
            'the door told the merchant this order already has a recorded cash collection. It '
            . 'does not -- the only row carrying this order id belongs to another store, which is '
            . 'why the write failed. A merchant who believes that sentence stops looking for cash '
            . 'nobody has recorded.'
        );

        $this->assertNotSame('', trim((string) $response->json('data.message')),
            'the door refused with no message at all, which is not an improvement on the wrong one.');

        /* AND THE TRUE CASE STILL READS TRUE, so this is not "stop saying it" but "say it when it holds". */
        [$merchant2, $store2, $order2] = $this->codOrder();

        $this->asUser($merchant2)->postJson(self::URI, $this->merchantCollection($store2, $order2));

        $replay = $this->asUser($merchant2)
            ->postJson(self::URI, $this->merchantCollection($store2, $order2));

        $this->assertSame(
            (string) __('This order already has a recorded cash collection.'),
            (string) $replay->json('data.message'),
            'a genuine replay no longer says so. The fix was meant to narrow this sentence to the '
            . 'case where it is true, not to remove it. Got: ' . (string) $replay->json('data.message')
        );
    }

    // =============================================================================================
    //  THE UNMIGRATED ENVIRONMENT, WHICH IS PRODUCTION UNTIL THE OWNER RUNS THE MIGRATION
    // =============================================================================================

    /**
     * **WHERE THE MIGRATION HAS NOT RUN, THIS DOOR SAYS SO** rather than reporting a success it did
     * not achieve or blaming the merchant's event.
     *
     * The 2026-12-04 authorisation says *"No production execution is authorized"* in terms, so
     * production is this environment and this sentence is live product behaviour there. The table
     * is dropped inside the test's transaction and `RefreshDatabase` rolls it back.
     */
    #[Test]
    public function test_where_the_migration_has_not_run_the_door_says_so(): void
    {
        [$merchant, $store, $order] = $this->codOrder();

        Schema::drop(CodCollectionService::TABLE);

        $this->assertFalse(CodSettlementRule::mechanismIsAvailable(),
            'premise: the rule still reports the mechanism as available after its table was '
            . 'dropped, so this case would be measuring the migrated state instead.');

        $response = $this->asUser($merchant)
            ->postJson(self::URI, $this->merchantCollection($store, $order));

        $response->assertOk();

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so every "it was refused" assertion in this file is '
            . 'satisfied by a missing route.');

        $this->assertSame(0, (int) $response->json('status'));

        $this->assertSame(
            (string) __(CodSettlementRule::MESSAGE_MECHANISM_UNAVAILABLE),
            (string) $response->json('data.message'),
            'the door blamed the merchant\'s event for the platform having nowhere to store it. '
            . 'Got: ' . (string) $response->json('data.message')
        );

        $this->assertNotSame(401, $response->getStatusCode());
    }

    // =============================================================================================
    //  AND THE ROUTE IS WHERE THE SHIPPED APP'S BASE URL POINTS
    // =============================================================================================

    /**
     * THE ROUTE IS INSIDE THE `admin` PREFIX GROUP AND CARRIES `custom.auth`.
     *
     * CLAUDE.md: the admin app's base URL is `api/admin/<x>`, and everything outside that group is
     * the STOREFRONT API which no client calls — so a door declared in the wrong group is a door
     * the app cannot reach, and nothing else in this file would notice: every case above builds its
     * URI from the same constant.
     *
     * AND `custom.auth` IS ASSERTED TOO, because a later declaration of the same method+URI
     * REPLACES an earlier one and silently drops its middleware. Without the middleware this
     * handler's `\Auth::user()` is null for every caller and the door answers 403 to everybody —
     * which the refusal cases above would read as success.
     */
    #[Test]
    public function test_the_route_is_declared_in_the_admin_group_with_custom_auth(): void
    {
        $route = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->first(static fn ($r) => $r->uri() === ltrim(self::URI, '/')
                && in_array('POST', $r->methods(), true));

        $this->assertNotNull($route,
            'POST ' . self::URI . ' is not declared. If it moved, re-point this file\'s URI '
            . 'constant; if it was removed, a merchant using the shipped app has no way to record '
            . 'a cash collection and the settlement gate becomes a locked door.');

        $this->assertContains('custom.auth', $route->gatherMiddleware(),
            'the route lost `custom.auth`, so no token is resolved, `\\Auth::user()` is null for '
            . 'every caller and this door refuses everybody with 403. Check for a later '
            . 'declaration of the same method+URI: the last one wins and takes its own middleware '
            . 'with it.');

        $this->assertSame(
            [\App\Http\Controllers\Api\CodCollectionRecordingController::class, 'store'],
            [$route->getAction('controller') ? explode('@', $route->getAction('controller'))[0] : null,
             $route->getActionMethod()],
            'the route no longer points at this door\'s handler.'
        );
    }
}
