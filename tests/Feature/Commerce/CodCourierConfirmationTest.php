<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\HomeController;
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
 * `J270` — THE AUTHORIZED COURIER CONFIRMATION SURFACE, DRIVEN THROUGH ITS OWN DOOR.
 * =================================================================================================
 *
 * OWNER RULING, 2026-12-03: *"Collector identity: approve option D as the target policy, using the
 * actual assigned courier or delivery company as part of identity resolution. ... **Where required,
 * implement the missing authorized courier confirmation surface.** ... Never trust a caller-selected
 * collector type as authority. ... Prevent replay, duplicate collection, cross-tenant attribution
 * and collector-type substitution."*
 *
 * `api/admin/cod-collection-confirm` is that surface. This file drives it with real Sanctum tokens
 * because the defect class it exists to avoid is **only** visible through the middleware:
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY A TOKEN AND NOT `actingAs`
 * -------------------------------------------------------------------------------------------------
 * `custom.auth` resolves a Sanctum token and logs its owner into the guard matching the TOKENABLE
 * CLASS — `Customer` → `customers`, `User` → `web`, `DeliveryBoy` → `deliveryboy`. So **a merchant's
 * and a shopper's token both PASS that middleware while `auth('deliveryboy')` stays null**, and
 * CLAUDE.md records thirty-one handlers defeated by exactly that, each shaped
 * `if (! auth('x')->user()) { $id = $request->some_id; }`. A test that drove only a courier's token
 * would prove nothing about the trap: a courier takes the SAFE branch. So the merchant and the
 * customer are driven too, and each must be refused while writing nothing.
 *
 * `actingAs($boy, 'deliveryboy')` would additionally make `deliveryboy` the DEFAULT guard and hide
 * the whole question, which is the same mistake `PlatformUploaderDoorsTest` records for shoppers.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TABLE IS MIGRATED (2026-12-04, `P04-COD-01`), SO EACH CASE ASSERTS IT RATHER THAN BUILDS IT
 * -------------------------------------------------------------------------------------------------
 * Until 2026-12-04 `cod_collection_events` existed in no environment and each case that needed it
 * ran the GATE F draft inside its own transaction. The table now has a real, discoverable migration
 * (`database/migrations/2026_12_04_000100_create_cod_collection_events_table.php`), so
 * `RefreshDatabase` builds it for the whole suite and running the draft again raises *"table
 * cod_collection_events already exists"*.
 *
 * The calls were kept and turned into an assertion rather than deleted, because the mechanism being
 * AVAILABLE is the shared premise of every case here: `CodSettlementRule::mechanismIsAvailable()`
 * is keyed on this table, and without it this door answers `MESSAGE_MECHANISM_UNAVAILABLE_FOR_A_COURIER`
 * to everything — so "the door refused the unassigned courier" would pass by refusing for the wrong
 * reason. That is the shape this file's own docblock calls a test passing for the wrong reason.
 *
 * ONE CASE DELIBERATELY DROPS THE TABLE: `test_the_door_reports_the_absent_mechanism_rather_than_blaming_the_courier`.
 * The 2026-12-04 authorisation says *"No production execution is authorized"*, so production is the
 * unmigrated environment and that sentence is live product behaviour there.
 *
 * @see \App\Http\Controllers\Api\CodCourierConfirmationController
 * @see \Tests\Unit\Commerce\CodCollectorAuthorityTest  the same rule, every refusal by name
 * @see \Tests\Feature\Commerce\CodSettlementWorkflowTest  the merchant-side door
 */
final class CodCourierConfirmationTest extends SecurityTestCase
{
    /*
     * `RefreshDatabase` IS LOAD-BEARING, AND ITS ABSENCE WAS NOT A SILENT PASS ONLY BECAUSE setUp()
     * ASSERTS THE TWO MONEY TABLES EXIST. Without the trait no migration runs, `store_wallets` is
     * absent, and every wallet assertion here would have compared 0.00 against 0.00 and passed --
     * fourteen green tests measuring nothing. The premise turned that into fourteen red ones.
     *
     * It is also what builds `cod_collection_events` for every case here, from the live migration;
     * and what lets the one case that measures the UNMIGRATED environment drop the table inside its
     * own transaction and have it rolled back.
     */
    use RefreshDatabase;
    /* The live, discoverable migration, promoted 2026-12-04 under `P04-COD-01`. */
    private const MIGRATION = 'database/migrations/2026_12_04_000100_create_cod_collection_events_table.php';

    private const PATH = '/api/admin/cod-collection-confirm';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['store_wallets', 'store_order_financials'] as $table) {
            $this->assertTrue(Schema::hasTable($table),
                $table . ' is absent, so every money assertion in this file would be vacuous.');
        }
    }

    private function assertTheMechanismIsMigrated(): void
    {
        $this->assertFileExists(base_path(self::MIGRATION),
            'the collection-events migration is gone, so the surface this ruling asked for has lost '
            . 'the table it writes to. Every case here would then be refused with '
            . '`MESSAGE_MECHANISM_UNAVAILABLE_FOR_A_COURIER` instead of by the rule it is about, '
            . 'while still passing. That is a bigger finding than anything in this file.');

        $this->assertTrue(Schema::hasTable(CodCollectionService::TABLE),
            'the migration exists and the table does not, so `RefreshDatabase` is not running it. '
            . 'Laravel globs `database/migrations/*_*.php` NON-recursively, which is why the GATE F '
            . 'draft under `_gate_f_pending/` never ran.');
    }

    /**
     * A merchant, their store, a COD order of 250.00, and a courier of that store ASSIGNED to it.
     *
     * @return array{0: User, 1: Store, 2: Order, 3: DeliveryBoy}
     */
    private function assignedCodOrder(array $overrides = []): array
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
            'return_status' => 0,
        ], $overrides));

        $courier = $this->courierOf($store, $merchant);

        $order->deliveryboy_id = $courier->id;
        $order->save();

        return [User::find($merchant->id), $store, $order, $courier];
    }

    private function courierOf(Store $store, User $owner): DeliveryBoy
    {
        return DeliveryBoy::create([
            'name' => 'Courier ' . $this->uniqueFixtureRef(),
            'email' => 'courier-' . $this->uniqueFixtureRef() . '@example.test',
            'contact' => '0100000000',
            'password' => bcrypt('secret'),
            'created_by' => $owner->id,
            'store_id' => $store->id,
        ]);
    }

    /** The body a courier posts. The reference carries a digit run, which the `J270` floor wants. */
    private function confirmation(Order $order, array $overrides = []): array
    {
        return array_merge([
            'order_id' => $order->id,
            'amount' => (float) $order->final_price,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'signed delivery note 4471',
        ], $overrides);
    }

    /**
     * NOT NAMED `withToken()`: Laravel's own `TestCase::withToken()` is PUBLIC, and a private
     * override of it is a PHP fatal error at class-load time rather than a test failure -- the
     * whole run dies with "Access level ... must be public" and measures nothing. Renamed, and the
     * reason recorded, because the next helper on this class is one keystroke from the same trap.
     */
    private function asTheHolderOf($tokenable)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $tokenable->createToken('auth_token')->plainTextToken
        );
    }

    private function storedEvents(Order $order): array
    {
        return DB::table(CodCollectionService::TABLE)->where('order_id', $order->id)->get()->all();
    }

    private function walletBalance(Store $store): float
    {
        return round((float) DB::table('store_wallets')->where('store_id', $store->id)->value('available_balance'), 2);
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * PREMISE: the route exists and is not anonymous. If it answered 200 to nobody, every refusal
     * below would be measuring `custom.auth` rather than this handler.
     */
    #[Test]
    public function test_premise_the_surface_exists_and_refuses_an_anonymous_caller(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, , $order] = $this->assignedCodOrder();

        $response = $this->postJson(self::PATH, $this->confirmation($order));

        $this->assertNotSame(200, $response->status(),
            'the courier confirmation surface answered an anonymous caller. `custom.auth` must '
            . 'refuse a missing bearer token before the handler runs.');

        $this->assertSame([], $this->storedEvents($order), 'and it wrote a collection event.');
    }

    // =============================================================================================
    //  THE AUTHORIZED PATH
    // =============================================================================================

    /**
     * **THE ASSIGNED COURIER CONFIRMS THEIR OWN COLLECTION, AND IT SETTLES.** This is the surface
     * the ruling asked for, and the case that makes every refusal below meaningful.
     *
     * THE STORED ROW IS READ AND ITS ATTRIBUTION ASSERTED, not merely its existence: the whole
     * point of the ruling is that the row says WHO attested, so a row written with the wrong
     * `recorded_by_type` would settle nothing and a test asserting only `status: true` would miss
     * it.
     */
    #[Test]
    public function test_the_assigned_courier_confirms_their_own_collection(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, $store, $order, $courier] = $this->assignedCodOrder();

        $response = $this->asTheHolderOf($courier)->postJson(self::PATH, $this->confirmation($order));

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('status'),
            'the assigned courier was refused. Body: ' . substr((string) $response->getContent(), 0, 400));

        $events = $this->storedEvents($order);

        $this->assertCount(1, $events, 'the confirmation reported success and wrote no row.');

        $this->assertSame('courier', $events[0]->collector_type);
        $this->assertSame((int) $courier->id, (int) $events[0]->collector_id);
        $this->assertSame((int) $courier->id, (int) $events[0]->recorded_by,
            'the courier is both collector and recorder on this door; that identity is what the '
            . 'settlement rule reads as self-confirmation.');
        $this->assertSame('deliveryboy', $events[0]->recorded_by_type,
            'the recorder KIND was not written, so this event is attributable to nobody and '
            . 'settles nothing — see CodCollectionService::RECORDER_TYPES.');
        $this->assertSame((int) $store->id, (int) $events[0]->store_id,
            'the store was not taken from the ORDER. A store_id from anywhere else is the '
            . 'cross-tenant attribution the ruling says to prevent.');
    }

    /**
     * AND THE CREDIT FOLLOWS, which is the half that proves the ruling's *"No wallet credit or
     * financial settlement without authoritative evidence"* has an authoritative path at all. A
     * surface that recorded and never settled would be the locked door `J57` refused.
     */
    #[Test]
    public function test_a_courier_confirmation_lets_the_merchants_credit_complete(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, $store, $order, $courier] = $this->assignedCodOrder();

        $this->assertSame(0.00, $this->walletBalance($store), 'premise: nothing is credited yet.');

        $this->asTheHolderOf($courier)->postJson(self::PATH, $this->confirmation($order))->assertOk();

        /*
         * THE SETTLEMENT IS DRIVEN THROUGH THE PRODUCT'S OWN WRITER, not by calling the service:
         * `orders.payment_status` moves to `Paid`, `OrderObserver::updated()` fires, and the credit
         * guard asks `CodSettlementRule::refusalForCredit()`. That is the path a merchant's screen
         * takes, and it is where a missing `deliveryboy_id` in the guard's own projection made
         * every legitimate courier credit fail — found by four red cases, not by reading.
         */
        $settling = Order::find($order->id);
        $settling->payment_status = 'Paid';
        $settling->save();

        $this->assertSame(250.00, $this->walletBalance($store),
            'the credit never arrived after an authoritative courier confirmation, so the ruling '
            . 'has no settling path and the surface is decorative.');
    }

    // =============================================================================================
    //  THE TRAP: `custom.auth` PASSES A NON-COURIER TOKEN
    // =============================================================================================

    /**
     * **A MERCHANT'S TOKEN PASSES `custom.auth` AND MUST STILL BE REFUSED, WITH NOTHING WRITTEN.**
     *
     * This is the defect class CLAUDE.md records thirty-one instances of. A merchant holding
     * `Manage Order` on this very order is used deliberately: the refusal must come from the door's
     * principal, not from a missing permission, so a reader cannot mistake it for an authorization
     * accident.
     */
    #[Test]
    public function test_a_merchants_token_cannot_confirm_a_courier_collection(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, , $order] = $this->assignedCodOrder();

        $response = $this->asTheHolderOf($merchant)->postJson(self::PATH, $this->confirmation($order));

        $this->assertSame(0, (int) $response->json('status'),
            'a merchant token confirmed a courier collection. `custom.auth` logs a `User` into the '
            . '`web` guard, so it passes the middleware while `auth(\'deliveryboy\')` stays null — '
            . 'and a handler with an input fallback would have taken the attacker-controlled '
            . 'branch. Body: ' . substr((string) $response->getContent(), 0, 400));

        $this->assertSame([], $this->storedEvents($order),
            'and it wrote an event attributed to a courier who confirmed nothing.');
    }

    /** AND SO DOES A SHOPPER'S, which is the third tokenable class `custom.auth` recognises. */
    #[Test]
    public function test_a_customers_token_cannot_confirm_a_courier_collection(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, $store, $order] = $this->assignedCodOrder();

        $customer = Customer::create([
            'name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'type' => 'customer',
        ]);

        $response = $this->asTheHolderOf($customer)->postJson(self::PATH, $this->confirmation($order));

        $this->assertSame(0, (int) $response->json('status'),
            'a shopper confirmed a cash collection. Body: '
            . substr((string) $response->getContent(), 0, 400));

        $this->assertSame([], $this->storedEvents($order), 'and it wrote an event.');
    }

    // =============================================================================================
    //  IDENTITY IS THE ORDER'S ASSIGNMENT, NOT THE CALLER'S WORD
    // =============================================================================================

    /**
     * A COURIER CANNOT CONFIRM AN ORDER THAT IS NOT THEIRS, and the answer is the same sentence an
     * unresolvable order gets — so this door is not an order-id oracle over every store's orders.
     */
    #[Test]
    public function test_a_courier_cannot_confirm_another_couriers_order(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, $store, $order] = $this->assignedCodOrder();

        $otherCourier = $this->courierOf($store, $merchant);

        $response = $this->asTheHolderOf($otherCourier)->postJson(self::PATH, $this->confirmation($order));

        $this->assertSame(0, (int) $response->json('status'),
            'a courier of the same store confirmed an order assigned to a different courier.');
        $this->assertSame(__('Order not found.'), (string) $response->json('message'),
            'the refusal distinguished a foreign order from a missing one, which turns this door '
            . 'into an existence oracle.');
        $this->assertSame([], $this->storedEvents($order), 'and it wrote an event.');
    }

    /** AND AN ORDER ASSIGNED TO NOBODY RESOLVES FOR NOBODY. */
    #[Test]
    public function test_an_unassigned_order_cannot_be_confirmed(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, , $order, $courier] = $this->assignedCodOrder();

        $unassign = Order::find($order->id);
        $unassign->deliveryboy_id = null;
        $unassign->save();

        $response = $this->asTheHolderOf($courier)->postJson(self::PATH, $this->confirmation($order));

        $this->assertSame(0, (int) $response->json('status'),
            'a courier confirmed an order assigned to nobody, so the assignment is not the '
            . 'resolver the ruling requires.');
        $this->assertSame([], $this->storedEvents($order), 'and it wrote an event.');
    }

    /**
     * A COURIER OF ANOTHER STORE IS REFUSED EVEN WHEN THE ASSIGNMENT SAYS OTHERWISE. *"Prevent ...
     * cross-tenant attribution."*
     *
     * THE ASSIGNMENT IS FABRICATED ON PURPOSE — the assign door should never write it, and this
     * door does not assume that. What refuses it is
     * `CodCollectionService::collectorDoesNotBelongToThisStore()`, which resolves the courier
     * against `delivery_boys` for the ORDER's own store, so the two checks are independent and
     * either alone would hold.
     */
    #[Test]
    public function test_a_courier_of_another_store_is_refused_even_when_assigned(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, , $order] = $this->assignedCodOrder();

        $outsider = $this->makeMerchant();
        $outsiderStore = $this->makeStore($outsider, ['default_language' => 'en']);
        $foreignCourier = $this->courierOf($outsiderStore, $outsider);

        $fabricate = Order::find($order->id);
        $fabricate->deliveryboy_id = $foreignCourier->id;
        $fabricate->save();

        $response = $this->asTheHolderOf($foreignCourier)->postJson(self::PATH, $this->confirmation($order));

        $this->assertSame(0, (int) $response->json('status'),
            'a courier employed by another store recorded a collection against this store\'s '
            . 'order. Body: ' . substr((string) $response->getContent(), 0, 400));
        $this->assertSame([], $this->storedEvents($order), 'and it wrote an event.');
    }

    // =============================================================================================
    //  THE DOOR TAKES NO COLLECTOR IDENTITY FROM ITS CALLER
    // =============================================================================================

    /**
     * **POSTING A COLLECTOR TYPE AND A COLLECTOR ID CHANGES NOTHING.** *"Never trust a
     * caller-selected collector type as authority."*
     *
     * The handler reads neither, so substitution is not refused here — it is unexpressible. Driven
     * rather than reasoned about, because "the handler does not read it" is exactly the claim a
     * docblock can assert while the code does the opposite.
     */
    #[Test]
    public function test_a_posted_collector_identity_is_ignored(): void
    {
        $this->assertTheMechanismIsMigrated();

        [$merchant, , $order, $courier] = $this->assignedCodOrder();

        $this->asTheHolderOf($courier)->postJson(self::PATH, $this->confirmation($order, [
            'collector_type' => 'merchant',
            'collector_id' => $merchant->id,
            'recorded_by' => $merchant->id,
            'recorded_by_type' => 'user',
            'store_id' => 999999,
        ]))->assertOk();

        $events = $this->storedEvents($order);

        $this->assertCount(1, $events);
        $this->assertSame('courier', $events[0]->collector_type,
            'a posted `collector_type` reached the stored row. That is the substitution `J410` '
            . 'reported, arriving through the surface built to answer it.');
        $this->assertSame((int) $courier->id, (int) $events[0]->collector_id,
            'a posted `collector_id` reached the stored row.');
        $this->assertSame('deliveryboy', $events[0]->recorded_by_type,
            'a posted `recorded_by_type` reached the stored row, so a courier could have '
            . 'attributed their entry to the merchant panel.');
        $this->assertNotSame(999999, (int) $events[0]->store_id,
            'a posted `store_id` reached the stored row.');
    }

    // =============================================================================================
    //  REPLAY, AMOUNT AND EVIDENCE
    // =============================================================================================

    /**
     * A REPLAYED CONFIRMATION IS REFUSED AND LEAVES ONE EVENT. *"Prevent replay, duplicate
     * collection."* The draft's unique index on `order_id` is what enforces it, and the door
     * reports it rather than answering HTTP 500 — which is what it did before that guard existed.
     */
    #[Test]
    public function test_a_replayed_confirmation_records_one_collection(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, $store, $order, $courier] = $this->assignedCodOrder();

        $this->asTheHolderOf($courier)->postJson(self::PATH, $this->confirmation($order))->assertOk();

        $replay = $this->asTheHolderOf($courier)->postJson(self::PATH, $this->confirmation($order));

        $replay->assertOk();
        $this->assertSame(0, (int) $replay->json('status'),
            'the second confirmation of the same collection reported success.');

        $this->assertCount(1, $this->storedEvents($order),
            'a replay wrote a second collection event against one order.');

        $settling = Order::find($order->id);
        $settling->payment_status = 'Paid';
        $settling->save();

        $this->assertSame(250.00, $this->walletBalance($store),
            'the replay credited the merchant twice, or destroyed the first credit.');
    }

    /** A SHORT COLLECTION IS NOT A SETTLEMENT, and the refusal names the amount. */
    #[Test]
    public function test_a_short_collection_is_refused_by_name(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, , $order, $courier] = $this->assignedCodOrder();

        $response = $this->asTheHolderOf($courier)
            ->postJson(self::PATH, $this->confirmation($order, ['amount' => 240.00]));

        $this->assertSame(0, (int) $response->json('status'),
            'a courier confirmed 240.00 against a 250.00 order and it was accepted.');
        $this->assertStringContainsString('does not settle the order total',
            (string) $response->json('message'),
            'the refusal did not name the amount, so a merchant cannot tell a short collection '
            . 'from a missing signature — and a mutant that changes WHICH rule refuses is '
            . 'invisible to a test that reads only the status.');
        $this->assertSame([], $this->storedEvents($order));
    }

    /**
     * AND ARBITRARY TEXT IS NOT EVIDENCE. *"Do not treat arbitrary non-empty text as sufficient
     * proof of settlement."* Refused at the WRITE, because the unique index means a junk event
     * would occupy the order's only slot for ever.
     */
    #[Test]
    public function test_evidence_with_no_traceable_reference_is_refused_at_the_write(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, , $order, $courier] = $this->assignedCodOrder();

        $response = $this->asTheHolderOf($courier)
            ->postJson(self::PATH, $this->confirmation($order, ['evidence' => 'collected in cash']));

        $this->assertSame(0, (int) $response->json('status'),
            '"collected in cash" was accepted as proof a collection happened.');
        $this->assertStringContainsString('traceable reference', (string) $response->json('message'),
            'the refusal did not say what is wanted, so the courier cannot fix their own entry — '
            . 'and the slot would have been taken by text nobody can look anything up with.');
        $this->assertSame([], $this->storedEvents($order),
            'and it occupied the order\'s one event slot, which the unique index makes permanent.');
    }

    /**
     * A NON-COD ORDER HAS NO CASH TO COLLECT, which keeps this surface from asserting that cash
     * changed hands on an order a gateway already settled.
     */
    #[Test]
    public function test_a_gateway_order_has_no_cash_collection_to_confirm(): void
    {
        $this->assertTheMechanismIsMigrated();

        [, , $order, $courier] = $this->assignedCodOrder(['payment_type' => 'stripe']);

        $response = $this->asTheHolderOf($courier)->postJson(self::PATH, $this->confirmation($order));

        $this->assertSame(0, (int) $response->json('status'),
            'a courier recorded a cash collection against a card order.');
        $this->assertStringContainsString('not cash on delivery', (string) $response->json('message'));
        $this->assertSame([], $this->storedEvents($order));
    }

    // =============================================================================================
    //  AND THE GATE F SENTENCE
    // =============================================================================================

    /**
     * WHERE THE MIGRATION HAS NOT RUN THE DOOR SAYS SO, naming GATE F — not "your event is
     * invalid", which would be a lie, and not success, which would be worse.
     *
     * **THE TABLE IS DROPPED HERE, AND UNTIL 2026-12-04 IT WAS SIMPLY NEVER CREATED.** The case
     * that preceded this one asserted the table was absent and said in its own message: *"If the
     * owner has promoted it, invert this case naming the promotion rather than deleting it."*
     * `P04-COD-01` promoted it, so the premise is inverted in exactly that way: the table is
     * dropped inside this test's transaction to reproduce an environment whose migrations have not
     * been run — which the 2026-12-04 authorisation (*"No production execution is authorized"*)
     * makes production's real state, not a contrivance.
     */
    #[Test]
    public function test_the_door_reports_the_absent_mechanism_rather_than_blaming_the_courier(): void
    {
        Schema::drop(CodCollectionService::TABLE);

        $this->assertFalse(CodSettlementRule::mechanismIsAvailable(),
            'premise: the rule still reports the mechanism as available after its table was '
            . 'dropped, so this case would be measuring the migrated state instead of the '
            . 'unmigrated one.');

        [, , $order, $courier] = $this->assignedCodOrder();

        $response = $this->asTheHolderOf($courier)->postJson(self::PATH, $this->confirmation($order));

        $response->assertOk();
        $this->assertSame(0, (int) $response->json('status'));
        /*
         * AND IT IS THE DRIVER-FACING WORDING, NOT THE PANEL ONE. F7 of the 2026-12-03 review: the
         * panel sentence names GATE F, "the owner" and a pending migration, and this door answers a
         * courier's phone. Asserted in both directions below, because the two constants differ by
         * audience only and a refactor collapsing them would otherwise be silent.
         */
        $this->assertSame(
            (string) __(CodSettlementRule::MESSAGE_MECHANISM_UNAVAILABLE_FOR_A_COURIER),
            (string) $response->json('message'),
            'the courier was told their confirmation was invalid when the truth is that this '
            . 'platform has nowhere to store it. The sentence names GATE F so a courier and an '
            . 'operator both read it as the one remaining owner act rather than as a bug.'
        );
    }
}
