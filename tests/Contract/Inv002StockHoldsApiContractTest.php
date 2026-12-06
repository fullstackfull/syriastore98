<?php

namespace Tests\Contract;

use App\Models\User;
use App\Services\StockHolds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-002` — THE SHAPE REPO B WILL PARSE FOR HELD STOCK, PINNED FIELD BY FIELD AND TYPE BY TYPE.
 * =================================================================================================
 *
 * `GET api/admin/stock-holds` is new, so nothing is installed against it yet — and that is exactly
 * when the contract is worth writing down. The admin app reads keys through helpers that do not
 * throw on a missing one: a server-side rename yields a ZERO or an empty list rather than an error,
 * so a merchant sees "0 held" on a store with five units promised and nobody is told anything.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS PINNED, AND WHY EACH ONE WOULD BE INVISIBLE WITHOUT THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **`over_committed` IS PART OF THE CONTRACT, NOT AN EXTRA.** `available` is
 *      `max(0, recorded - held)`, so it CLAMPS: *"0 free"* and *"nothing is promised"* are one
 *      reading. An app that received `available` alone could not tell them apart at all, which is
 *      why this is a contract property rather than a nicety. Pinned on a line where the clamp has
 *      actually fired, so the case cannot pass on a quiet store.
 *
 *   2. **THE TYPES.** Every figure is a JSON INTEGER, `tracked` / `exists` / `reserved_agrees` /
 *      `held_agrees` / `ledger_installed` / `lines_truncated` are JSON BOOLEANS, and
 *      `over_committed_sentence` is a STRING or NULL. `result.dart` records the measurement behind
 *      this: 132 of 353 rows red across 25 of 32 response models from a server sending a type the
 *      model did not expect.
 *
 *   3. **`holder_type` IS A STABLE MACHINE STRING AND `holder_type_label` IS NOT.** The app must
 *      round-trip the type, never the label, or a release would name a holder type that exists in
 *      no vocabulary. Pinned by driving the same request in two languages and asserting the type
 *      does not move while the label does.
 *
 *   4. **THE ENVELOPE IS `status: 1`, AND EVERY REFUSAL IS A 200 WITH `status: 0`.** CLAUDE.md: the
 *      shipped app **forces a logout on any 401**, so *"the refusal is not a 401"* is a contract
 *      property and not an implementation detail. Driven here with a driver's token, which passes
 *      `custom.auth` because the middleware matches the TOKENABLE CLASS.
 *
 *   5. **`lines` AND `holds` ARE JSON ARRAYS, NEVER OBJECTS.** `ShipmentPayload::forOrder()`
 *      measured the hazard this avoids: `json_encode` of a PHP array keyed `'0'`, `'1'` emits an
 *      ARRAY and one keyed `'0'`, `'2'` emits an OBJECT, so a client would receive two different
 *      JSON types from one endpoint depending on which rows happened to be present. The key travels
 *      as `line_key` INSIDE each entry.
 *
 * @see \App\Http\Controllers\Api\StockHoldApiController
 * @see \App\Support\Api\StockHoldPayload
 * @see docs/development/phase-4/PHASE-04-INV-002-STOCK-HOLDS-API-CONTRACT.md
 */
class Inv002StockHoldsApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PATH = 'api/admin/stock-holds';

    /** The envelope keys, exactly. A new one is additive; a RENAMED one empties a screen. */
    private const ENVELOPE = [
        'ledger_installed', 'store_id', 'locale', 'holds', 'holds_count', 'lines',
        'over_committed_lines', 'over_committed_units', 'lines_truncated',
    ];

    /** One line's keys, exactly. */
    private const LINE = [
        'line_key', 'product_id', 'variant_id', 'name',
        'recorded', 'available', 'held', 'over_committed', 'reserved', 'on_hand',
        'undetermined_orders', 'tracked', 'exists',
        'reserved_agrees', 'held_agrees', 'over_committed_sentence',
    ];

    /** The RELEASE door's envelope keys, exactly. */
    private const RELEASE_ENVELOPE = [
        'ledger_installed', 'store_id', 'locale', 'hold',
        'released', 'already_released', 'released_at', 'line',
    ];

    /** One hold's keys, exactly. */
    private const HOLD = [
        'id', 'line_key', 'product_id', 'variant_id', 'name', 'quantity',
        'holder_type', 'holder_type_label', 'holder_id', 'expires_at', 'note',
    ];

    /** @return array{0: User, 1: int, 2: int} merchant, store id, product id */
    private function scenario(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Products');
        Cache::forget('admin_details');

        $product = DB::table('products')->insertGetId([
            'name' => 'Contract Kettle',
            'slug' => 'contract-kettle-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => 10,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame('', StockHolds::place([
            'store_id' => $store->id,
            'product_id' => $product,
            'variant_id' => StockHolds::NO_VARIANT,
            'quantity' => 5,
            'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'holder_id' => 'order-9001',
            'expires_at' => now()->addDays(3)->format('Y-m-d'),
            'note' => 'Collecting Friday',
        ]));

        /* THE CLAMP MUST HAVE FIRED, or the `over_committed` assertions below would be satisfied by
           a store where nothing is promised past the shelf -- the quiet reading that looks identical
           to the clamped one, which is the whole reason this endpoint exists. Written the way a
           catalogue edit writes it: absolutely, and without touching the ledger. */
        DB::table('products')->where('id', $product)->update(['product_stock' => 2]);

        return [User::find($merchant->id), (int) $store->id, (int) $product];
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    // =============================================================================================

    public function test_the_envelope_carries_exactly_these_keys(): void
    {
        [$merchant, $storeId] = $this->scenario();

        $response = $this->bearer($merchant)->getJson(self::PATH);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        /*
         * THE TOP LEVEL IS MEASURED TOO, because the contract document would otherwise describe a
         * response the app does not receive. `ApiResponser::success()` merges a meaningless
         * top-level `max_price` into EVERY envelope it builds -- its `isset($max_price)` test is
         * true for the parameter's own default -- so it is present here as it is on every other
         * `api/admin/*` success response. Asserted so the document can say it is not part of this
         * contract and be right about what is on the wire.
         */
        $this->assertEqualsCanonicalizing(
            ['max_price', 'status', 'message', 'data'],
            array_keys($response->json())
        );

        $payload = $response->json('data');

        $this->assertSame(self::ENVELOPE, array_keys($payload));
        $this->assertSame($storeId, $payload['store_id']);
        $this->assertIsBool($payload['ledger_installed']);
        $this->assertIsBool($payload['lines_truncated']);
        $this->assertIsInt($payload['holds_count']);
        $this->assertIsInt($payload['over_committed_lines']);
        $this->assertIsInt($payload['over_committed_units']);
        $this->assertIsString($payload['locale']);
    }

    public function test_every_line_carries_the_nine_figures_with_their_types(): void
    {
        [$merchant, , $product] = $this->scenario();

        $payload = $this->bearer($merchant)->getJson(self::PATH)->json('data');

        $this->assertIsArray($payload['lines']);
        $this->assertArrayHasKey(0, $payload['lines'], 'the list must be a JSON array, not an object');

        $line = $payload['lines'][0];

        $this->assertSame(self::LINE, array_keys($line));

        foreach ([
            'product_id', 'variant_id', 'recorded', 'available', 'held', 'over_committed',
            'reserved', 'on_hand', 'undetermined_orders',
        ] as $integer) {
            $this->assertIsInt($line[$integer], $integer . ' must be a JSON integer');
        }

        foreach (['tracked', 'exists', 'reserved_agrees', 'held_agrees'] as $boolean) {
            $this->assertIsBool($line[$boolean], $boolean . ' must be a JSON boolean');
        }

        $this->assertSame($product . ':0', $line['line_key']);
        $this->assertSame($product, $line['product_id']);
        $this->assertIsString($line['name']);
    }

    /**
     * THE CLAMP HAS FIRED AND THE PAYLOAD STILL EXPLAINS THE READING. This is property 1, and it is
     * the one assertion in this file that would still pass with `over_committed` absent if the
     * scenario had not performed the correction above — hence the premise inside it.
     */
    public function test_a_clamped_available_arrives_with_the_figure_that_explains_it(): void
    {
        [$merchant, , $product] = $this->scenario();

        $payload = $this->bearer($merchant)->getJson(self::PATH)->json('data');
        $line = $payload['lines'][0];

        $this->assertSame(0, $line['available'], 'the premise: the clamp must have fired');
        $this->assertSame(5, $line['held']);
        $this->assertSame(2, $line['recorded']);
        $this->assertSame(3, $line['over_committed']);
        $this->assertIsString($line['over_committed_sentence']);
        $this->assertSame(1, $payload['over_committed_lines']);
        $this->assertSame(3, $payload['over_committed_units']);

        /* AND NULL -- NOT '' AND NOT A MISSING KEY -- WHERE THERE IS NOTHING TO EXPLAIN. An app that
           printed an empty banner would be worse than one that printed nothing. */
        DB::table('products')->where('id', $product)->update(['product_stock' => 20]);

        $quiet = $this->bearer($merchant)->getJson(self::PATH)->json('data.lines.0');

        $this->assertSame(0, $quiet['over_committed']);
        $this->assertNull($quiet['over_committed_sentence']);
        $this->assertSame(15, $quiet['available']);
    }

    public function test_every_hold_carries_the_stable_type_and_a_translated_label(): void
    {
        [$merchant] = $this->scenario();

        $english = $this->bearer($merchant)->getJson(self::PATH)->json('data');

        $this->assertIsArray($english['holds']);
        $this->assertSame(self::HOLD, array_keys($english['holds'][0]));
        $this->assertSame(StockHolds::HOLDER_ORDER_FULFILMENT, $english['holds'][0]['holder_type']);
        $this->assertIsInt($english['holds'][0]['quantity']);
        $this->assertIsInt($english['holds'][0]['id']);
        $this->assertSame('order-9001', $english['holds'][0]['holder_id']);
        $this->assertSame('Collecting Friday', $english['holds'][0]['note']);
        /* THE FORMAT IS PINNED, not merely the type, because repo B has to PARSE it: a client
           written against `2026-12-09T00:00:00Z` on a server that sends `2026-12-09 00:00:00`
           throws on every row. Measured on this suite's SQLite and asserted by pattern rather than
           by one literal date, so the case does not expire. */
        $this->assertIsString($english['holds'][0]['expires_at']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $english['holds'][0]['expires_at'],
            'the expiry format moved; repo B parses it'
        );

        $arabic = $this->bearer($merchant)->getJson(self::PATH . '?lang=ar')->json('data');

        $this->assertSame(
            StockHolds::HOLDER_ORDER_FULFILMENT,
            $arabic['holds'][0]['holder_type'],
            'the machine value moved with the language, so a release would name an unknown type'
        );
        $this->assertNotSame(
            $english['holds'][0]['holder_type_label'],
            $arabic['holds'][0]['holder_type_label'],
            'the label did not move with the language, so nothing is translated'
        );
    }

    /**
     * THE REFUSAL IS A 200 WITH `status: 0`. A 401 here would force-clear the app's session, which
     * is why this is a contract property. Driven with a driver's token, which PASSES `custom.auth`.
     */
    public function test_a_refusal_is_a_two_hundred_with_status_zero_and_never_a_401(): void
    {
        [, $storeId] = $this->scenario();

        $driver = \App\Models\DeliveryBoy::forceCreate([
            'name' => 'Contract Driver',
            'email' => 'contractdriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => 1,
            'store_id' => $storeId,
        ]);

        $response = $this->bearer($driver)->getJson(self::PATH . '?store_id=' . $storeId);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertIsString($response->json('message'));
        $this->assertSame([], $response->json('data'));
    }

    /**
     * AND THE FIGURES ARE PRESENT ON A QUIET STORE TOO, so a client needs no branch. The keys are
     * the contract; a store with nothing held is the common case on this platform today, since no
     * door places a cart-side hold.
     */
    public function test_a_store_with_nothing_held_returns_the_same_shape(): void
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Manage Products');
        Cache::forget('admin_details');

        $product = DB::table('products')->insertGetId([
            'name' => 'Quiet Kettle',
            'slug' => 'quiet-kettle-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => 4,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = $this->bearer(User::find($merchant->id))
            ->getJson(self::PATH . '?product_id=' . $product)
            ->json('data');

        $this->assertSame(self::ENVELOPE, array_keys($payload));
        $this->assertSame([], $payload['holds']);
        $this->assertSame(0, $payload['holds_count']);
        $this->assertSame(self::LINE, array_keys($payload['lines'][0]));
        $this->assertSame(0, $payload['lines'][0]['held']);
        $this->assertSame(0, $payload['lines'][0]['over_committed']);
        $this->assertSame(4, $payload['lines'][0]['available']);
    }

    // ══════════════════════════════════════════════════════ THE WRITE DOOR, SAME SHAPES

    /** The hold id of the scenario's own hold, read back raw. */
    private function holdId(int $storeId): int
    {
        $id = DB::table('product_stock_holds')->where('store_id', $storeId)->value('id');

        $this->assertNotNull($id, 'the scenario hold was not written');

        return (int) $id;
    }

    private function releasePath(int $holdId): string
    {
        return self::PATH . '/' . $holdId . '/release';
    }

    /**
     * THE RELEASE ENVELOPE, EXACTLY — AND ITS `hold` AND `line` ARE THE *SAME* SHAPES THE READ DOOR
     * PUBLISHES.
     *
     * Asserted against the same two constants, which is the property the admin app depends on: one
     * parser for a hold and one for a line, whichever door answered. A release that invented its own
     * flattened shape would have been the obvious thing to write and would have doubled repo B's
     * model code.
     */
    public function test_the_release_envelope_and_its_nested_shapes_are_pinned(): void
    {
        [$merchant, $storeId] = $this->scenario();
        $this->grantPermission(User::find($merchant->id), 'Edit Products');
        Cache::forget('admin_details');

        $response = $this->bearer(User::find($merchant->id))
            ->postJson($this->releasePath($this->holdId($storeId)));

        $response->assertStatus(200);
        $this->assertSame(
            ['max_price', 'status', 'message', 'data'],
            array_keys($response->json())
        );
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame(self::RELEASE_ENVELOPE, array_keys($payload));
        $this->assertSame(self::HOLD, array_keys($payload['hold']));
        $this->assertSame(self::LINE, array_keys($payload['line']));

        $this->assertIsBool($payload['released']);
        $this->assertIsBool($payload['already_released']);
        $this->assertIsBool($payload['ledger_installed']);
        $this->assertIsInt($payload['store_id']);
        $this->assertIsString($payload['locale']);
        $this->assertIsString($payload['released_at']);
        $this->assertMatchesRegularExpression(
            '/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/',
            $payload['released_at'],
            'released_at must be the same format as expires_at, which repo B parses with one parser'
        );
    }

    /**
     * A RETRIED RELEASE IS A SUCCESS WITH THE SAME KEYS — the contract property, not an
     * implementation detail.
     *
     * A client that force-logs-out on a 401 and shows a red banner on `status: 0` would do the
     * wrong thing twice if a double-tap were a refusal. The two calls differ in two booleans and in
     * the MESSAGE; nothing else about the shape moves.
     */
    public function test_a_retried_release_is_a_success_with_the_same_keys(): void
    {
        [$merchant, $storeId] = $this->scenario();
        $this->grantPermission(User::find($merchant->id), 'Edit Products');
        Cache::forget('admin_details');

        $path = $this->releasePath($this->holdId($storeId));
        $owner = User::find($merchant->id);

        $first = $this->bearer($owner)->postJson($path);
        $second = $this->bearer($owner)->postJson($path);

        foreach ([$first, $second] as $response) {
            $response->assertStatus(200);
            $this->assertSame(1, $response->json('status'));
            $this->assertSame(self::RELEASE_ENVELOPE, array_keys($response->json('data')));
            $this->assertSame(self::HOLD, array_keys($response->json('data.hold')));
            $this->assertSame(self::LINE, array_keys($response->json('data.line')));
        }

        $this->assertTrue($first->json('data.released'));
        $this->assertFalse($first->json('data.already_released'));
        $this->assertFalse($second->json('data.released'));
        $this->assertTrue($second->json('data.already_released'));

        /* THE STAMP DOES NOT MOVE ON A RETRY, so "when did that end?" stays answerable. */
        $this->assertSame($first->json('data.released_at'), $second->json('data.released_at'));
        $this->assertNotSame($first->json('message'), $second->json('message'));
    }

    /**
     * THE WRITE DOOR'S REFUSALS ARE 200 + `status: 0` TOO, driven with a driver's token.
     *
     * The same owner-level constraint as the read door: the shipped app force-clears its session on
     * any 401, so a driver's token touching a stock endpoint must not log a merchant out.
     */
    public function test_a_refused_release_is_a_two_hundred_with_status_zero(): void
    {
        [$merchant, $storeId] = $this->scenario();
        $hold = $this->holdId($storeId);

        $store = \App\Models\Store::find($storeId);

        $driver = \App\Models\DeliveryBoy::forceCreate([
            'name' => 'Contract Driver',
            'email' => 'contractdriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);

        $response = $this->bearer($driver)->postJson($this->releasePath($hold));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'));

        $this->assertNull(
            DB::table('product_stock_holds')->where('id', $hold)->value('released_at'),
            'a refused caller released the hold'
        );
    }
}
