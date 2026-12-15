<?php

namespace Tests\Feature\Commerce;

use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use App\Services\StockHolds;
use App\Support\Commerce\InventoryQuantities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `INV-002` — THE ADMIN API **WRITE** DOOR: ENDING ONE HOLD, DRIVEN THROUGH THE REAL ROUTE.
 * =================================================================================================
 *
 * The read door shipped first and made the gap it left obvious: a merchant whose phone can show
 * what is held, to whom and until when, and which cannot end any of it, has been shown a problem
 * and given no button. The web screen was the only place a hold could be released.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIVE PROPERTIES THIS FILE EXISTS TO HOLD
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **A SECOND RELEASE SUCCEEDS.** A double-tap on a phone is the ordinary case, not an error,
 *      and a refusal there teaches a merchant to distrust the button. So an already-released hold
 *      answers `status: 1` with the SAME key set, `released: false`, `already_released: true` and
 *      the EARLIER `released_at`. Asserted in both directions, because "idempotent" is also what a
 *      door looks like when it silently did nothing the first time.
 *
 *   2. **THE IDEMPOTENCE KEY IS THE ROW'S OWN STATE AND NO CLIENT TOKEN IS ACCEPTED.** Asserted by
 *      source census: the handler names no `Idempotency-Key`, no `idempotency` input and nothing
 *      from the request but `store_id`, `lang` and the ROUTE's hold id. A caller-supplied
 *      idempotency token is a caller-supplied identifier, which is the shape thirty-one measured
 *      defects in this codebase share.
 *
 *   3. **TENANCY ON EVERY ID THAT ARRIVES FROM REQUEST INPUT**, and the hold id is read as a METHOD
 *      ARGUMENT. `Request::__get` reads `all()` BEFORE route parameters, so a posted `hold` key
 *      would win over the path segment and the handler would authorise one row while releasing
 *      another — {@see test_a_posted_hold_key_cannot_redirect_the_release} posts another store's
 *      hold id as a body key and reads the ledger back raw.
 *
 *   4. **NOTHING IS WRITTEN BEFORE THE DECISION.** A refusal inside a transaction cannot undo an
 *      autocommit side effect that preceded it, so the ORDERING is a property and not a comment:
 *      {@see test_a_refused_release_writes_nothing} drives all four refusals and asserts the ledger
 *      is byte-identical afterwards.
 *
 *   5. **NO 401 ON ANY PATH.** The shipped Flutter app force-clears its session on one, so a 401
 *      here would log a merchant out of the whole app because a driver's token touched a stock
 *      endpoint. Every refusal is HTTP 200 with `status: 0`, and a customer-token probe alone
 *      proves nothing — a `Customer` token takes the safe branch of the `custom.auth` trap, so a
 *      merchant's, a shopper's AND a driver's token are each driven.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS SUITE CANNOT MEASURE, SAID RATHER THAN IMPLIED
 * -------------------------------------------------------------------------------------------------
 *
 * **THE CONCURRENCY HALF.** The release is one conditional `UPDATE … WHERE released_at IS NULL`, so
 * the row can be stamped exactly once however many requests race — but SQLite is single-writer and
 * `lockForUpdate()` compiles to NOTHING on it, so no case in this file can fail for a concurrency
 * defect. The instrument for that half is
 * `tests/Support/Security/bin/verify-stock-hold-release-idempotence-on-mysql.php`, which drives
 * eight concurrent releases against a real MariaDB and keeps two deliberately broken shapes as
 * permanent controls.
 *
 * Every read-back here goes through raw `DB::table()`. `Product` and `Category` are absent from
 * `config/tenancy.php`'s `scoped_models`, and an Eloquent read in a test body answers against
 * whichever tenant happens to be resolved — the false reading CLAUDE.md records a cart test getting.
 */
class Inv002StockHoldReleaseDoorTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const CONTROLLER = 'app/Http/Controllers/Api/StockHoldApiController.php';

    /** The envelope this door answers with, exactly. */
    private const ENVELOPE = [
        'ledger_installed', 'store_id', 'locale', 'hold',
        'released', 'already_released', 'released_at', 'line',
    ];

    private function path(int $holdId): string
    {
        return 'api/admin/stock-holds/' . $holdId . '/release';
    }

    /** @return array{merchant: User, store: Store} */
    private function merchant(bool $permitted = true): array
    {
        /* A DECOY TENANT IN EVERY CASE: with one store on the platform a handler that lost its
           predicate entirely would still answer correctly. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        if ($permitted) {
            $this->grantPermission(User::find($merchant->id), 'Edit Products');
        }

        Cache::forget('admin_details');

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    private function product(int $storeId, int $stock, string $name = 'Kettle'): int
    {
        return DB::table('products')->insertGetId([
            'name' => $name . '-' . $this->uniqueFixtureRef(),
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => $stock,
            'stock_order_status' => 'not_allow',
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Places a hold THROUGH THE SERVICE and returns its row id.
     *
     * Through the writer rather than by raw insert, so the fixture cannot invent a row
     * `StockHolds::place()` would have refused — the premise every case here rests on.
     */
    private function hold(int $storeId, int $productId, int $quantity = 3, array $overrides = []): int
    {
        $outcome = StockHolds::place(array_merge([
            'store_id' => $storeId,
            'product_id' => $productId,
            'variant_id' => StockHolds::NO_VARIANT,
            'quantity' => $quantity,
            'holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
            'holder_id' => 'walk-in-' . $this->uniqueFixtureRef(),
            'expires_at' => now()->addDays(5)->format('Y-m-d'),
        ], $overrides));

        $this->assertSame('', $outcome, 'the fixture hold was refused: ' . $outcome);

        $id = DB::table('product_stock_holds')
            ->where('store_id', $storeId)
            ->where('product_id', $productId)
            ->orderByDesc('id')
            ->value('id');

        $this->assertNotNull($id, 'the fixture hold was not written');

        return (int) $id;
    }

    /** The whole ledger, raw, for the before/after comparison property 4 rests on. */
    private function ledger(): array
    {
        return DB::table('product_stock_holds')->orderBy('id')->get()->map(
            static fn ($row): array => (array) $row
        )->all();
    }

    private function bearer(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    private function tokenFor(object $owner): string
    {
        return $owner->createToken('auth_token')->plainTextToken;
    }

    private function driverIn(Store $store): DeliveryBoy
    {
        return DeliveryBoy::forceCreate([
            'name' => 'Driver ' . $this->uniqueFixtureRef(),
            'email' => 'driver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);
    }

    private function customerIn(Store $store): \App\Models\Customer
    {
        return \App\Models\Customer::forceCreate([
            'first_name' => 'Hold',
            'last_name' => 'Probe',
            'email' => 'holdrelease' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);
    }

    // ───────────────────────────────────────────────────────────── THE ROUTE, BEFORE ANYTHING ELSE

    /**
     * THE PREMISE: every other case drives this URL.
     *
     * KEYED ON `getActionName()`, the verb set and the gathered middleware — never on a line —
     * because a later declaration for the same method+URI REPLACES the earlier one and silently
     * drops its middleware. The GET sibling is asserted here too, so a change that collapsed the
     * two onto one URI could not pass.
     */
    public function test_the_release_route_is_declared_once_as_a_post_inside_the_admin_group(): void
    {
        $seen = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() !== 'api/admin/stock-holds/{hold}/release') {
                continue;
            }

            $seen[] = [
                'action' => $route->getActionName(),
                'methods' => $route->methods(),
                'middleware' => $route->gatherMiddleware(),
            ];
        }

        $this->assertCount(1, $seen, 'the release route is declared more than once, so the earlier '
            . 'declaration and its middleware are silently dead');

        $this->assertSame(
            'App\Http\Controllers\Api\StockHoldApiController@release',
            $seen[0]['action']
        );

        /* POST AND NOTHING ELSE. A GET would be a state-changing GET, which
           `StateChangingGetInventoryTest` refuses outright. */
        $this->assertSame(['POST'], $seen[0]['methods']);

        foreach (['custom.auth', 'AdminApiLog'] as $required) {
            $this->assertContains($required, $seen[0]['middleware']);
        }

        /*
         * THE ROUTE ADDS NO NAME OF ITS OWN: what `getName()` answers is the GROUP's `as('admin.')`
         * prefix and nothing after it, which is what every sibling in this group looks like. Worth
         * asserting rather than assuming, because an unnamed route inside a named group is NOT
         * nameless — a first draft of this case asserted null and read `'admin.'`. A named GET
         * *web* route is what would have required a `ContextualHelp` entry and a help guide; this
         * is a POST on the API, so neither applies.
         */
        $this->assertSame(
            'admin.',
            collect(Route::getRoutes())->first(
                static fn ($r): bool => $r->uri() === 'api/admin/stock-holds/{hold}/release'
            )->getName()
        );
    }

    // ───────────────────────────────────────────────────────────────── WHO MAY OPEN IT

    public function test_a_permitted_merchant_ends_the_hold(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $this->assertSame(4, StockHolds::heldFor($store->id, $product), 'premise: the hold counts');

        $response = $this->bearer($this->tokenFor($merchant))->postJson($this->path($hold));

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');
        $this->assertSame(self::ENVELOPE, array_keys($payload));
        $this->assertTrue($payload['released']);
        $this->assertFalse($payload['already_released']);
        $this->assertNotNull($payload['released_at']);
        $this->assertSame($store->id, $payload['store_id']);
        $this->assertSame($hold, $payload['hold']['id']);

        /* READ BACK RAW: the row is STAMPED, not deleted — "the hold was released" and "there was
           never a hold" are different facts a merchant may have to ask about. */
        $row = DB::table('product_stock_holds')->where('id', $hold)->first();
        $this->assertNotNull($row, 'the row was deleted rather than stamped');
        $this->assertNotNull($row->released_at);

        $this->assertSame(0, StockHolds::heldFor($store->id, $product), 'the units are free again');
    }

    public function test_a_merchant_without_the_permission_is_refused_without_a_401(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant(permitted: false);
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $response = $this->bearer($this->tokenFor($merchant))->postJson($this->path($hold));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));

        $this->assertNull(
            DB::table('product_stock_holds')->where('id', $hold)->value('released_at'),
            'a refused caller ended the hold anyway'
        );
    }

    /**
     * THE READ PERMISSION IS NOT THE WRITE PERMISSION.
     *
     * `Manage Products` opens the read door. If it also opened this one, every merchant who could
     * LOOK at the ledger could empty it — and the web twin asks `Edit Products` for exactly this
     * action, so the two doors would have disagreed about the same job.
     */
    public function test_the_read_permission_alone_does_not_open_the_write_door(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant(permitted: false);
        $this->grantPermission(User::find($merchant->id), 'Manage Products');
        Cache::forget('admin_details');

        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $reader = User::find($merchant->id);
        $this->assertTrue($reader->isAbleTo('Manage Products'), 'premise: they hold the READ ability');
        $this->assertFalse($reader->isAbleTo('Edit Products'), 'premise: and not the write one');

        $response = $this->bearer($this->tokenFor($reader))->postJson($this->path($hold));

        $this->assertSame(0, $response->json('status'));
        $this->assertNull(DB::table('product_stock_holds')->where('id', $hold)->value('released_at'));
    }

    public function test_a_customer_token_passes_custom_auth_and_is_still_refused(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $shopper = $this->customerIn($store);

        $response = $this->bearer($this->tokenFor($shopper))->postJson($this->path($hold));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertNull(DB::table('product_stock_holds')->where('id', $hold)->value('released_at'));
    }

    /**
     * THE TRAP A CUSTOMER TOKEN CANNOT TEST.
     *
     * `custom.auth` logs a token's owner into the guard matching the TOKENABLE CLASS, so a driver's
     * token PASSES the middleware on an `api/admin` route while `auth('web')` stays null. A
     * `Customer` token takes the safe branch of that shape; a `DeliveryBoy` one is the probe.
     */
    public function test_a_driver_token_passes_custom_auth_and_is_still_refused(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $driver = $this->driverIn($store);

        $response = $this->bearer($this->tokenFor($driver))->postJson($this->path($hold));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertNull(
            DB::table('product_stock_holds')->where('id', $hold)->value('released_at'),
            'a driver token ended a merchant hold'
        );
    }

    /**
     * NO 401, ON ANY PATH — asserted at the route AND by source census.
     *
     * The route half: an unauthenticated POST is refused by `custom.auth` with the status the
     * MIDDLEWARE chooses, which is the pre-existing family behaviour this slice must not change.
     * The handler half: `401` appears nowhere in the controller's comment-stripped source, so no
     * branch this slice added can emit one.
     */
    public function test_the_handler_never_answers_401(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        /* A BEARER TOKEN IS PRESENT AND BELONGS TO A NON-MERCHANT, which is the only shape that
           reaches the handler at all; the middleware answers before it for a missing token. */
        $driver = $this->driverIn($store);
        $this->bearer($this->tokenFor($driver))->postJson($this->path($hold))->assertStatus(200);

        $source = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        $this->assertStringNotContainsString('401', $source,
            'the controller names 401; the shipped Flutter app force-clears its session on one');
    }

    // ───────────────────────────────────────────────── PROPERTY 1: A SECOND RELEASE SUCCEEDS

    /**
     * THE DOUBLE-TAP. Both calls succeed; only the first one did anything.
     *
     * The second response's `released_at` must be the FIRST call's stamp, not a fresh one: a door
     * that re-stamped the row on every retry would make "when did that end?" unanswerable, and the
     * re-stamp is invisible to a test that only checks the status.
     */
    public function test_a_second_release_of_the_same_hold_succeeds_and_changes_nothing(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);
        $token = $this->tokenFor($merchant);

        $first = $this->bearer($token)->postJson($this->path($hold));
        $this->assertSame(1, $first->json('status'));
        $this->assertTrue($first->json('data.released'));

        $stamp = DB::table('product_stock_holds')->where('id', $hold)->value('released_at');
        $this->assertNotNull($stamp);

        $second = $this->bearer($token)->postJson($this->path($hold));

        /* A SUCCESS, NOT A REFUSAL. A double-tap is the ordinary case. */
        $second->assertStatus(200);
        $this->assertSame(1, $second->json('status'));

        $payload = $second->json('data');
        $this->assertSame(self::ENVELOPE, array_keys($payload), 'the retry answers a different shape');
        $this->assertFalse($payload['released'], 'the retry claimed to have ended it');
        $this->assertTrue($payload['already_released']);

        $this->assertSame(
            $stamp,
            DB::table('product_stock_holds')->where('id', $hold)->value('released_at'),
            'the retry RE-STAMPED released_at, so the merchant can no longer tell when it ended'
        );
        $this->assertSame((string) $stamp, $payload['released_at']);
    }

    /** The two booleans are complements, which the table's unique key is what guarantees. */
    public function test_released_and_already_released_are_never_both_true(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);
        $token = $this->tokenFor($merchant);

        foreach ([1, 2] as $attempt) {
            $payload = $this->bearer($token)->postJson($this->path($hold))->json('data');

            $this->assertNotSame(
                $payload['released'],
                $payload['already_released'],
                'attempt ' . $attempt . ' answered both or neither'
            );
        }
    }

    /**
     * THE RETRY'S SENTENCE IS ITS OWN, so a merchant is not told twice that stock was released.
     *
     * Both are a success, so the status cannot carry the difference and the words have to.
     */
    public function test_the_retry_says_the_reservation_had_already_ended(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);
        $token = $this->tokenFor($merchant);

        $first = $this->bearer($token)->postJson($this->path($hold));
        $second = $this->bearer($token)->postJson($this->path($hold));

        $this->assertSame('Stock released.', $first->json('message'));
        $this->assertSame('That reservation had already ended.', $second->json('message'));
        $this->assertNotSame($first->json('message'), $second->json('message'));
    }

    /**
     * A LAPSED HOLD IS ENDED FOR REAL, not reported as already over.
     *
     * A hold whose `expires_at` has passed counts against nothing — every active read filters it
     * out — but its `released_at` is still NULL, so the row is live as far as the UNIQUE key is
     * concerned and the merchant cannot place the same justification again until it is stamped.
     * That is exactly the row a merchant presses Release on after leaving the page open.
     */
    public function test_a_lapsed_but_unreleased_hold_is_stamped_rather_than_reported_as_over(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        /* LAPSED BY A RAW WRITE, because `place()` refuses a past expiry — which is the point: this
           state arrives by the passage of time and no door can create it. */
        DB::table('product_stock_holds')->where('id', $hold)
            ->update(['expires_at' => now()->subDay()]);

        $this->assertSame(0, StockHolds::heldFor($store->id, $product),
            'premise: a lapsed hold already counts against nothing');
        $this->assertNull(
            DB::table('product_stock_holds')->where('id', $hold)->value('released_at'),
            'premise: and is nonetheless unreleased'
        );

        $payload = $this->bearer($this->tokenFor($merchant))
            ->postJson($this->path($hold))->json('data');

        $this->assertTrue($payload['released'], 'a lapsed row was reported as already ended');
        $this->assertNotNull(
            DB::table('product_stock_holds')->where('id', $hold)->value('released_at')
        );
    }

    // ───────────────────────────────────────────── PROPERTY 3: TENANCY ON EVERY REQUEST ID

    /**
     * ANOTHER STORE'S HOLD IS REFUSED *AS* ANOTHER STORE'S, and the test is keyed on the REASON.
     *
     * Both refusals are HTTP 200 with `status: 0`, so the status can say neither — and a merchant
     * told "no such reservation" about a row sitting in somebody else's shop goes looking for
     * something they will never find.
     */
    public function test_another_stores_hold_and_a_missing_hold_are_different_sentences(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $strangerProduct = $this->product($strangerStore->id, 10, 'Theirs');
        $foreign = $this->hold($strangerStore->id, $strangerProduct, 6);

        $this->assertSame(6, StockHolds::heldFor($strangerStore->id, $strangerProduct),
            'premise: the foreign hold really was written and counts in ITS store');

        $token = $this->tokenFor($merchant);

        $refusedForeign = $this->bearer($token)->postJson($this->path($foreign));
        $refusedMissing = $this->bearer($token)->postJson($this->path(99000111));

        $this->assertSame(0, $refusedForeign->json('status'));
        $this->assertSame(0, $refusedMissing->json('status'));

        $this->assertSame('That reservation is not in your store.', $refusedForeign->json('message'));
        $this->assertSame('That reservation no longer exists.', $refusedMissing->json('message'));
        $this->assertNotSame($refusedForeign->json('message'), $refusedMissing->json('message'));

        $this->assertNull(
            DB::table('product_stock_holds')->where('id', $foreign)->value('released_at'),
            'another store\'s hold was ended'
        );
        $this->assertSame(6, StockHolds::heldFor($strangerStore->id, $strangerProduct));
    }

    /**
     * THE POSTED BODY KEY CANNOT REDIRECT THE RELEASE.
     *
     * `Request::__get` reads `all()` BEFORE route parameters, so `$request->hold` would resolve to
     * the BODY key when both exist. The handler takes the id as a method argument. The body here
     * names another store's hold, so a handler reading the body would both cross a tenant and
     * release a row the path never named — two defects in one request.
     */
    public function test_a_posted_hold_key_cannot_redirect_the_release(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $own = $this->hold($store->id, $product, 4);

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $strangerProduct = $this->product($strangerStore->id, 10, 'Theirs');
        $foreign = $this->hold($strangerStore->id, $strangerProduct, 6);

        $payload = $this->bearer($this->tokenFor($merchant))
            ->postJson($this->path($own), ['hold' => $foreign, 'holdId' => $foreign])
            ->json('data');

        $this->assertSame($own, $payload['hold']['id'], 'the body key chose the row');

        $this->assertNotNull(
            DB::table('product_stock_holds')->where('id', $own)->value('released_at'),
            'the path\'s own hold was not released'
        );
        $this->assertNull(
            DB::table('product_stock_holds')->where('id', $foreign)->value('released_at'),
            'the BODY key redirected the release into another store'
        );
    }

    /**
     * A `store_id` IN THE REQUEST IS A SELECTOR, NEVER A PREDICATE.
     *
     * Naming another tenant's store resolves no store at all, so the hold id is never even looked
     * up — the refusal is the store one and the foreign row is untouched.
     */
    public function test_naming_another_tenants_store_resolves_nothing(): void
    {
        ['merchant' => $merchant] = $this->merchant();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $strangerProduct = $this->product($strangerStore->id, 10, 'Theirs');
        $foreign = $this->hold($strangerStore->id, $strangerProduct, 6);

        $response = $this->bearer($this->tokenFor($merchant))
            ->postJson($this->path($foreign) . '?store_id=' . $strangerStore->id);

        $this->assertSame(0, $response->json('status'));
        $this->assertSame('No store is selected.', $response->json('message'));
        $this->assertNull(
            DB::table('product_stock_holds')->where('id', $foreign)->value('released_at')
        );
    }

    /** Staff of the tenant release their employer's hold — the store comes from the tenant root. */
    public function test_a_staff_member_of_the_tenant_releases_their_employers_hold(): void
    {
        ['merchant' => $owner, 'store' => $store] = $this->merchant();

        $staff = $this->makeMerchant([
            'type' => 'staff',
            'created_by' => $owner->id,
            'current_store' => $store->id,
        ]);
        $this->grantPermission(User::find($staff->id), 'Edit Products');
        Cache::forget('admin_details');

        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $payload = $this->bearer($this->tokenFor(User::find($staff->id)))
            ->postJson($this->path($hold))->json('data');

        $this->assertTrue($payload['released']);
        $this->assertSame($store->id, $payload['store_id']);
    }

    /**
     * THE PLATFORM OPERATOR WRITES ONLY INTO A STORE THEY NAMED.
     *
     * `getCurrentStore()` answers a literal `1` for an operator with no `current_store`, and store 1
     * is a real merchant's store — the measured reason the WEB door has no operator limb at all.
     * This handler never calls it, so an operator who names nothing resolves nothing and the write
     * cannot land in a tenant they did not choose.
     */
    public function test_the_operator_must_name_a_store_before_releasing_anything(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
        Cache::forget('admin_details');
        $token = $this->tokenFor(User::find($operator->id));

        $unnamed = $this->bearer($token)->postJson($this->path($hold));

        $this->assertSame(0, $unnamed->json('status'), 'an operator naming no store released a hold');
        $this->assertSame('No store is selected.', $unnamed->json('message'));
        $this->assertNull(
            DB::table('product_stock_holds')->where('id', $hold)->value('released_at')
        );

        $named = $this->bearer($token)->postJson($this->path($hold) . '?store_id=' . $store->id);

        $this->assertSame(1, $named->json('status'));
        $this->assertTrue($named->json('data.released'));
    }

    /** The two permission limbs admit the operator alike, so they cannot drift apart. */
    public function test_the_two_permission_limbs_admit_the_operator_alike(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
        Cache::forget('admin_details');
        $token = $this->tokenFor(User::find($operator->id));

        /* Neither ability is granted to this principal, so `isAbleTo()` alone would refuse both
           doors — which is the trap: there is no super-admin bypass on this platform. */
        $this->assertFalse(User::find($operator->id)->isAbleTo('Manage Products'));
        $this->assertFalse(User::find($operator->id)->isAbleTo('Edit Products'));

        $read = $this->bearer($token)->getJson('api/admin/stock-holds?store_id=' . $store->id);
        $write = $this->bearer($token)->postJson($this->path($hold) . '?store_id=' . $store->id);

        $this->assertSame(1, $read->json('status'), 'the READ door refused the operator');
        $this->assertSame(1, $write->json('status'), 'the WRITE door refused the operator');
    }

    // ────────────────────────────────── PROPERTY 4: NOTHING IS WRITTEN BEFORE THE DECISION

    /**
     * EVERY REFUSAL LEAVES THE LEDGER BYTE-IDENTICAL.
     *
     * A refusal inside a transaction cannot undo an autocommit side effect that preceded it, so the
     * ordering of the writes against the decision is a property to TEST and not a comment to write.
     * All four refusal shapes are driven and the whole table is compared before and after.
     */
    public function test_a_refused_release_writes_nothing(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant(permitted: false);
        $product = $this->product($store->id, 10);
        $own = $this->hold($store->id, $product, 4);

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $strangerProduct = $this->product($strangerStore->id, 10, 'Theirs');
        $foreign = $this->hold($strangerStore->id, $strangerProduct, 6);

        $before = $this->ledger();
        $this->assertCount(2, $before, 'premise: two holds exist to be left alone');

        $unpermitted = $this->tokenFor($merchant);
        $driver = $this->tokenFor($this->driverIn($store));

        /* (a) no permission  (b) a non-merchant principal  (c) another store's row
           (d) no such row — in that order, which is the order the handler refuses in. */
        $this->bearer($unpermitted)->postJson($this->path($own));
        $this->bearer($driver)->postJson($this->path($own));

        $this->grantPermission(User::find($merchant->id), 'Edit Products');
        Cache::forget('admin_details');
        $permitted = $this->tokenFor(User::find($merchant->id));

        $this->bearer($permitted)->postJson($this->path($foreign));
        $this->bearer($permitted)->postJson($this->path(99000222));

        $this->assertSame($before, $this->ledger(),
            'a refused release changed the ledger, so something was written before the decision');
    }

    // ───────────────────────────────────── THE FIGURES COME BACK, AND THE CLAMP STAYS EXPLAINED

    /**
     * THE RESPONSE CARRIES THE REFRESHED LINE, so the app repaints without a second call — and
     * `available` is never published without `over_committed` beside it.
     */
    public function test_the_response_carries_the_refreshed_figures_for_that_line(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 4);

        $payload = $this->bearer($this->tokenFor($merchant))
            ->postJson($this->path($hold))->json('data');

        $line = $payload['line'];

        foreach (['recorded', 'available', 'held', 'over_committed', 'reserved', 'on_hand',
            'undetermined_orders', 'tracked', 'exists', 'reserved_agrees', 'held_agrees',
            'over_committed_sentence', 'line_key', 'product_id', 'variant_id', 'name'] as $key) {
            $this->assertArrayHasKey($key, $line, 'the released line is missing ' . $key);
        }

        $this->assertSame($product, $line['product_id']);
        $this->assertSame(10, $line['recorded']);
        $this->assertSame(0, $line['held'], 'the hold was not reflected in the figures');
        $this->assertSame(10, $line['available']);
        $this->assertSame(0, $line['over_committed']);
        $this->assertNull($line['over_committed_sentence']);
    }

    /**
     * THE OVER-COMMITTED CASE: releasing is what FIXES it, and the figure must say so.
     *
     * `available` clamps at zero, so before the release both "0 free" and the magnitude are the only
     * way a merchant can tell an over-committed store from an empty one. After the release the
     * magnitude must be gone — and a door that reported the pre-release figures would tell the
     * merchant the problem is still there.
     */
    public function test_releasing_clears_the_over_commitment_and_the_payload_says_so(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $hold = $this->hold($store->id, $product, 8);

        /* THE IMPORTER SHAPE: a catalogue write sets the stock column absolutely, so a merchant
           correcting 10 down to 2 with 8 promised now holds more than they have. */
        DB::table('products')->where('id', $product)->update(['product_stock' => 2]);

        $before = InventoryQuantities::forProduct(
            $store->id,
            $product,
            InventoryQuantities::NO_VARIANT
        );
        $this->assertSame(0, (int) $before['available'], 'premise: the clamp is silent');
        $this->assertSame(6, (int) $before['over_committed'], 'premise: and 6 units past the shelf');

        $payload = $this->bearer($this->tokenFor($merchant))
            ->postJson($this->path($hold))->json('data');

        $this->assertTrue($payload['released']);
        $this->assertSame(0, $payload['line']['over_committed'], 'the release did not clear it');
        $this->assertNull($payload['line']['over_committed_sentence']);
        $this->assertSame(2, $payload['line']['available']);
    }

    // ─────────────────────────────────────────────────────────────── LANGUAGE, AND THE SOURCE

    /**
     * THE SENTENCE AND THE LABEL ARRIVE IN THE MERCHANT'S LANGUAGE, with the English premise first
     * so a case that passed because both locales render the same string cannot.
     */
    public function test_the_outcome_and_the_label_are_served_in_the_merchants_language(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $first = $this->hold($store->id, $product, 4);
        $token = $this->tokenFor($merchant);

        $english = $this->bearer($token)->postJson($this->path($first));
        $this->assertSame('Stock released.', $english->json('message'));
        $this->assertSame(
            'A promise I have made to a customer',
            $english->json('data.hold.holder_type_label'),
            'premise: the English label is this string, so a difference below is a translation'
        );

        $arabic = $this->bearer($token)->postJson($this->path($first) . '?lang=ar');

        $this->assertSame('ar', $arabic->json('data.locale'));
        $this->assertSame('هذا الحجز كان قد انتهى بالفعل.', $arabic->json('message'));
        $this->assertNotSame(
            $english->json('data.hold.holder_type_label'),
            $arabic->json('data.hold.holder_type_label'),
            'the label was not translated'
        );
    }

    /**
     * NO CLIENT-SUPPLIED IDEMPOTENCY TOKEN, AND NO SECOND IDENTIFIER FROM THE REQUEST.
     *
     * The decision rests on the row's own `released_at`, which the server owns. A caller-supplied
     * idempotency key is a caller-supplied identifier, and this codebase's single most productive
     * defect shape is a handler that takes its target from request input. Asserted by census over
     * comment-stripped source, because a header this handler never reads leaves no runtime trace.
     */
    public function test_the_handler_accepts_no_idempotency_token_and_no_other_request_id(): void
    {
        $source = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        foreach (['Idempotency', 'idempotency', 'X-Request-Id', 'header(' ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source,
                'the handler reads ' . $forbidden . ' from the request; the idempotence key is the '
                . 'row\'s own released_at and no client value may choose it');
        }

        /* THE ONLY REQUEST KEYS EITHER DOOR READS. A new one would be a new identifier to confine
           and would have to be argued for here.

           SCOPED TO TWO FILES SINCE 2026-12-15, AND THE REASON IS A MEASURED NEAR-MISS RATHER THAN
           NEATNESS. This census read `self::CONTROLLER` alone. When the warehouse WRITE doors
           became a second consumer of this controller's `locale()`, its body moved to
           `AdminApiStore::locale()` -- and the `query('lang')` read went with it, so the census
           measured THREE keys and went red reporting that a parameter had DISAPPEARED. The honest
           reading is the opposite of relaxing the list: the parameter is still read, just not in a
           file this census was looking at, and a census keyed on one file cannot tell "no longer
           read" from "read somewhere I do not scan". A list shortened to match would have left the
           `lang` reader uncovered in a file nothing here scans -- which is this repository's
           safe-set lesson arriving in the instrument instead of the product. Both files are scanned
           now, so moving a reader between them changes nothing and ADDING one anywhere still
           fails. */
        $source .= $this->sourceWithoutComments(base_path('app/Support/Api/AdminApiStore.php'));

        preg_match_all("/query\\('([a-z_]+)'\\)/", $source, $matches);
        $keys = array_values(array_unique(array_map('strval', $matches[1])));
        sort($keys);
        $this->assertSame(
            ['lang', 'limit', 'product_id', 'store_id'],
            $keys,
            'a new request parameter appeared; every id from request input needs its own tenancy case'
        );

        /*
         * THE HOLD ID IS NOT READ FROM THE REQUEST AT ALL.
         *
         * **SPELLED EXACTLY, BECAUSE THE FIRST VERSION WAS A PREFIX AND CAUGHT THE WRONG THING.**
         * It forbade `input('hold` — which is a prefix of `input('holder_type'` and
         * `input('holder_id'`, both of which the PLACE door legitimately reads — so adding that
         * door turned this census red against correct code. A truncated needle is the same class of
         * mistake as a dangerous-spellings list: it matches by accident rather than by meaning.
         */
        foreach (['$request->hold', "input('hold')", 'input("hold")', "query('hold')"] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source,
                'the hold id is read from the request as ' . $forbidden . '; it is a route parameter');
        }

        /*
         * AND THE BODY KEYS THE POST DOORS READ, PINNED THE SAME WAY AS THE QUERY KEYS ABOVE.
         *
         * Added when the place door arrived: every identifier that reaches a handler from request
         * input needs its own tenancy case, so the SET is stated and a new one has to be argued for
         * here. `store_id` is deliberately NOT among them — the tenancy selector is a query
         * parameter on all three doors, and `Inv002StockHoldPlaceDoorTest` drives a body `store_id`
         * to prove it selects nothing.
         */
        preg_match_all("/input\\('([a-z_]+)'\\)/", $source, $bodyKeys);
        $body = array_values(array_unique(array_map('strval', $bodyKeys[1])));
        sort($body);

        $this->assertSame(
            ['expires_at', 'holder_id', 'holder_type', 'note', 'product_id', 'quantity', 'variant_id'],
            $body,
            'the set of body keys the doors read has changed; each id from request input needs its '
                . 'own tenancy case, and store_id must not be among them'
        );
    }

    /**
     * THE RELEASE GOES THROUGH THE ONE KEYED PATH, not a second one of its own.
     *
     * `StockHolds::release()` is what `releaseConsumed()` calls after a sale and what the web button
     * calls. A handler that wrote `released_at` itself would be a second writer of the column, and
     * the two would eventually disagree about what ending a hold means.
     */
    public function test_the_handler_writes_nothing_to_the_ledger_itself(): void
    {
        $source = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        $this->assertStringContainsString('StockHolds::release($storeId,', $source,
            'the handler no longer uses the one keyed release path');

        /*
         * **A DANGEROUS-SPELLINGS LIST IS ALWAYS SHORT BY ONE, AND THIS ONE WAS ALSO LONG BY ONE.**
         * The first draft forbade `released_at' =>` and went red against correct code: that string
         * is the RESPONSE key this door publishes, which is the opposite of a ledger write. What is
         * actually forbidden is naming the TABLE or issuing an UPDATE or DELETE from a controller;
         * the stamp itself may only be written by `StockHolds::release()`.
         */
        foreach (['product_stock_holds', '->update(', '->delete('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source,
                'the controller writes the ledger directly: ' . $forbidden);
        }
    }
}
