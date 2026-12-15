<?php

namespace Tests\Feature\Commerce;

use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use App\Services\StockHolds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `INV-002` — THE ADMIN API **PLACE** DOOR: `POST api/admin/stock-holds`.
 * =================================================================================================
 *
 * The third door of the slice. The read door shows what is held and the release door ends one; this
 * one is how a promise gets made from the phone at all, and without it the app can only ever
 * *report* on holds a merchant made at a desk.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIVE PROPERTIES THIS FILE EXISTS TO HOLD
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **TEN REFUSAL REASONS, EACH ITS OWN SENTENCE.** Every one is HTTP 200 with `status: 0`, so
 *      the status distinguishes none of them and the words are the whole answer — a sharper version
 *      of the web twin's argument, where a 302 at least differs from a 200. Driven as a MATRIX whose
 *      sentences are asserted mutually distinct, so two reasons collapsing onto one sentence fails
 *      even if both arms still "refuse". NINE of the ten are driven here; the tenth is named in
 *      {@see test_the_ledger_absent_refusal_is_not_drivable_here} with the reason.
 *
 *   2. **THE STORE AND THE OWNER COME FROM THE PRINCIPAL.** `store_id` is resolved from the
 *      authenticated user; a `store_id` in the BODY selects nothing, asserted rather than inferred
 *      from which accessor the handler happens to use. `held_by` is the principal's id, so the
 *      ledger records who really placed the hold and not whoever the caller named.
 *
 *   3. **THE PRODUCT IS CONFINED BY THE SERVICE, AND "NOT YOURS" STAYS DISTINCT FROM "NO SUCH".**
 *      `StockHolds::lockedTarget()` reads the product with no store filter and compares `store_id`
 *      itself — the ask-about-the-row rule. The handler adds no pre-check, which is deliberate: see
 *      property 5.
 *
 *   4. **NO 401 ON ANY PATH**, and the `custom.auth` trap is driven with a merchant, a shopper AND a
 *      driver token, because a `Customer` token takes the safe branch and proves nothing.
 *
 *   5. **THE HANDLER OPENS NO TRANSACTION, AND THAT IS LOAD-BEARING.** `place()` takes a
 *      `lockForUpdate()` as its transaction's FIRST statement and sums the other holds PLAIN
 *      afterwards, so under REPEATABLE READ that sum sees the latest committed version. An outer
 *      transaction here would make `place()`'s a savepoint and let any plain read in this handler
 *      pin the snapshot BEFORE the lock — the shape measured writing 8 redemptions of a coupon
 *      capped at 1, more than the unguarded code. Wrapping a stock write in a transaction READS as
 *      a safety improvement and is the regression, so the absence is asserted by source census.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS SUITE CANNOT MEASURE
 * -------------------------------------------------------------------------------------------------
 *
 * **THE RACE FOR THE LAST UNIT.** `lockForUpdate()` compiles to NOTHING on SQLite and each
 * `:memory:` connection is its own database, so a race test here passes identically against an
 * implementation with the lock removed. That half is already instrumented on a real engine by
 * `tests/Support/Security/bin/verify-inv002-stock-holds-on-mysql.php` §G1–G3, which drives the
 * unguarded read-then-write and REQUIRES it to oversell, drives the service, and keeps a positive
 * control so that a too-tight version refusing every second holder could not pass. This door adds
 * no new availability decision of its own — it passes the request to that same service — so the
 * engine evidence is reused rather than duplicated.
 */
class Inv002StockHoldPlaceDoorTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const PATH = 'api/admin/stock-holds';

    private const CONTROLLER = 'app/Http/Controllers/Api/StockHoldApiController.php';

    /** The envelope this door answers with, exactly. */
    private const ENVELOPE = ['ledger_installed', 'store_id', 'locale', 'hold', 'line'];

    /** @return array{merchant: User, store: Store} */
    private function merchant(bool $permitted = true): array
    {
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

    private function variant(int $storeId, int $productId, int $stock, string $label): int
    {
        return DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'store_id' => $storeId,
            'variant' => $label,
            'sku' => 'sku-' . $this->uniqueFixtureRef(),
            'stock' => $stock,
            'price' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A request body that would SUCCEED, so each refusal case changes exactly one field. */
    private function body(int $productId, array $overrides = []): array
    {
        return array_merge([
            'product_id' => $productId,
            'quantity' => 3,
            'holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
            'holder_id' => 'walk-in-' . $this->uniqueFixtureRef(),
            'expires_at' => now()->addDays(5)->format('Y-m-d'),
        ], $overrides);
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
            'email' => 'placedriver' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'contact' => '0100000000',
            'created_by' => $store->created_by,
            'store_id' => $store->id,
        ]);
    }

    private function customerIn(Store $store): \App\Models\Customer
    {
        return \App\Models\Customer::forceCreate([
            'first_name' => 'Place',
            'last_name' => 'Probe',
            'email' => 'placeprobe' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);
    }

    private function ledger(): array
    {
        return DB::table('product_stock_holds')->orderBy('id')->get()->map(
            static fn ($row): array => (array) $row
        )->all();
    }

    // ───────────────────────────────────────────────────────────── THE ROUTE, BEFORE ANYTHING ELSE

    /**
     * THE PREMISE, AND IT CARRIES A SECOND CLAIM: `GET` AND `POST` SHARE THIS URI.
     *
     * CLAUDE.md's replacement rule is per method+URI, so the two do not collide — but that is worth
     * ASSERTING rather than assuming, because a declaration that collapsed them would silently drop
     * one door's middleware and the surviving route would answer both verbs with one handler.
     */
    public function test_both_doors_on_this_uri_survive_with_their_own_actions_and_middleware(): void
    {
        $seen = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() !== 'api/admin/stock-holds') {
                continue;
            }

            foreach ($route->methods() as $verb) {
                if ($verb === 'HEAD') {
                    continue;
                }

                $seen[$verb] = [
                    'action' => $route->getActionName(),
                    'middleware' => $route->gatherMiddleware(),
                ];
            }
        }

        $this->assertSame(['GET', 'POST'], array_keys($seen),
            'the two doors on this URI are no longer one GET and one POST');

        $this->assertSame(
            'App\Http\Controllers\Api\StockHoldApiController@index',
            $seen['GET']['action']
        );
        $this->assertSame(
            'App\Http\Controllers\Api\StockHoldApiController@place',
            $seen['POST']['action'],
            'the POST on this URI is answered by the read handler, so one declaration replaced the other'
        );

        foreach (['GET', 'POST'] as $verb) {
            foreach (['custom.auth', 'AdminApiLog'] as $required) {
                $this->assertContains($required, $seen[$verb]['middleware'],
                    $verb . ' lost ' . $required);
            }
        }
    }

    // ───────────────────────────────────────────────────────────────── THE HAPPY PATH

    public function test_a_permitted_merchant_places_a_hold(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $response = $this->bearer($this->tokenFor($merchant))
            ->postJson(self::PATH, $this->body($product, ['quantity' => 4, 'note' => 'Collecting Friday']));

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame('Stock reserved.', $response->json('message'));

        $payload = $response->json('data');
        $this->assertSame(self::ENVELOPE, array_keys($payload));
        $this->assertSame($store->id, $payload['store_id']);
        $this->assertSame($product, $payload['hold']['product_id']);
        $this->assertSame(4, $payload['hold']['quantity']);
        $this->assertSame('Collecting Friday', $payload['hold']['note']);

        /* THE FIGURES COME BACK IN THE SAME RESPONSE, so the app repaints without a second call. */
        $this->assertSame(10, $payload['line']['recorded']);
        $this->assertSame(4, $payload['line']['held']);
        $this->assertSame(6, $payload['line']['available']);
        $this->assertSame(0, $payload['line']['over_committed']);

        $row = DB::table('product_stock_holds')->where('store_id', $store->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(4, (int) $row->quantity);
        $this->assertNull($row->released_at);
        $this->assertSame(4, StockHolds::heldFor($store->id, $product));
    }

    /**
     * THE OWNER IS THE PRINCIPAL, NOT THE BODY.
     *
     * A caller-supplied `held_by` would make the ledger a record of whoever the caller NAMED — and
     * the column is the only thing that says which member of staff made the promise.
     */
    public function test_the_owner_is_the_authenticated_principal_and_never_the_body(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $stranger = $this->makeMerchant();

        $this->bearer($this->tokenFor($merchant))->postJson(
            self::PATH,
            $this->body($product, ['held_by' => $stranger->id])
        )->assertStatus(200);

        $this->assertSame(
            (int) $merchant->id,
            (int) DB::table('product_stock_holds')->where('store_id', $store->id)->value('held_by'),
            'the body chose who owns the hold'
        );
    }

    /**
     * RE-PLACING THE SAME JUSTIFICATION REPLACES THE HOLD; IT DOES NOT DOUBLE IT.
     *
     * `place()` is an `updateOrInsert` on the unique key, and the headroom excludes this holder's
     * own existing row — so a merchant correcting a note or a quantity is not refused for stock they
     * already hold, and the units are not counted twice.
     */
    public function test_re_placing_the_same_justification_replaces_rather_than_duplicates(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $token = $this->tokenFor($merchant);
        $body = $this->body($product, ['quantity' => 4]);

        $this->bearer($token)->postJson(self::PATH, $body)->assertStatus(200);

        $second = $this->bearer($token)->postJson(
            self::PATH,
            array_merge($body, ['quantity' => 9, 'note' => 'More than before'])
        );

        $this->assertSame(1, $second->json('status'), 'the merchant was refused for stock they held');
        $this->assertSame(9, $second->json('data.hold.quantity'));

        $this->assertSame(
            1,
            DB::table('product_stock_holds')->where('store_id', $store->id)->count(),
            'the second request wrote a second row for the same justification'
        );
        $this->assertSame(9, StockHolds::heldFor($store->id, $product));
    }

    /** The stored expiry is the END of the day a merchant named, and the response says so. */
    public function test_the_response_reports_the_stored_expiry_and_not_the_string_sent(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $day = now()->addDays(5)->format('Y-m-d');

        $payload = $this->bearer($this->tokenFor($merchant))
            ->postJson(self::PATH, $this->body($product, ['expires_at' => $day]))
            ->json('data');

        $this->assertSame($day . ' 23:59:59', $payload['hold']['expires_at'],
            'a date-only expiry must become the end of that day, or the hold ends as the day begins');
    }

    // ───────────────────────────────────────────────────────────────── WHO MAY OPEN IT

    public function test_a_merchant_without_the_permission_is_refused_without_a_401(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant(permitted: false);
        $product = $this->product($store->id, 10);

        $response = $this->bearer($this->tokenFor($merchant))
            ->postJson(self::PATH, $this->body($product));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $this->ledger(), 'a refused caller placed a hold');
    }

    /**
     * THE READ PERMISSION ALONE DOES NOT OPEN THIS DOOR.
     *
     * `Manage Products` opens the read door. If it opened this one, any merchant who could LOOK at
     * the ledger could fill it — and the web twin asks `Edit Products` for exactly this action, so
     * the two doors would have disagreed about the same job.
     */
    public function test_the_read_permission_alone_does_not_open_the_place_door(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant(permitted: false);
        $this->grantPermission(User::find($merchant->id), 'Manage Products');
        Cache::forget('admin_details');

        $product = $this->product($store->id, 10);
        $reader = User::find($merchant->id);

        $this->assertTrue($reader->isAbleTo('Manage Products'), 'premise: they hold the READ ability');
        $this->assertFalse($reader->isAbleTo('Edit Products'), 'premise: and not the write one');

        $response = $this->bearer($this->tokenFor($reader))->postJson(self::PATH, $this->body($product));

        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $this->ledger());
    }

    public function test_a_customer_token_passes_custom_auth_and_is_still_refused(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $response = $this->bearer($this->tokenFor($this->customerIn($store)))
            ->postJson(self::PATH, $this->body($product));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $this->ledger());
    }

    /**
     * THE TRAP A CUSTOMER TOKEN CANNOT TEST. `custom.auth` logs a token's owner into the guard
     * matching the TOKENABLE CLASS, so a driver's token passes it while `auth('web')` stays null.
     */
    public function test_a_driver_token_passes_custom_auth_and_is_still_refused(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $response = $this->bearer($this->tokenFor($this->driverIn($store)))
            ->postJson(self::PATH, $this->body($product));

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $this->ledger(), 'a driver token placed a merchant hold');
    }

    public function test_the_handler_never_answers_401(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $this->bearer($this->tokenFor($this->driverIn($store)))
            ->postJson(self::PATH, $this->body($product))
            ->assertStatus(200);

        $this->assertStringNotContainsString(
            '401',
            $this->sourceWithoutComments(base_path(self::CONTROLLER)),
            'the controller names 401; the shipped Flutter app force-clears its session on one'
        );
    }

    // ──────────────────────────────── PROPERTY 1: TEN REASONS, TEN SENTENCES, ONE PER FACT

    /**
     * THE REFUSAL MATRIX. Nine reasons, each changing exactly ONE field of a body that would
     * otherwise succeed, and every sentence asserted MUTUALLY DISTINCT.
     *
     * The distinctness is the real assertion. Each arm on its own only proves "it refused", and all
     * nine are HTTP 200 with `status: 0` — so two reasons quietly collapsing onto one sentence would
     * leave every individual arm green while the merchant lost the ability to tell *"that is not
     * your product"* from *"you do not have that many free"*.
     */
    public function test_nine_refusal_reasons_each_get_their_own_sentence(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $withVariants = $this->product($store->id, 10, 'Matrix');
        $this->variant($store->id, $withVariants, 4, 'Large');

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $foreignProduct = $this->product($strangerStore->id, 50, 'Theirs');

        $token = $this->tokenFor($merchant);

        $cases = [
            'malformed (no quantity)' => $this->body($product, ['quantity' => null]),
            'malformed (no product)' => $this->body($product, ['product_id' => null]),
            'unknown holder type' => $this->body($product, ['holder_type' => 'not-a-type']),
            'a holder type the merchant may not place' => $this->body($product, [
                'holder_type' => StockHolds::HOLDER_CART_LINE,
            ]),
            'unknown product' => $this->body($product, ['product_id' => 99000333]),
            'another store\'s product' => $this->body($foreignProduct),
            'unknown variant' => $this->body($withVariants, ['variant_id' => 99000444]),
            'not enough free' => $this->body($product, ['quantity' => 11]),
            'no expiry' => $this->body($product, ['expires_at' => null]),
            'an expiry already past' => $this->body($product, [
                'expires_at' => now()->subDay()->format('Y-m-d'),
            ]),
            'an expiry too far ahead' => $this->body($product, [
                'expires_at' => now()->addDays(StockHolds::MAX_DAYS + 5)->format('Y-m-d'),
            ]),
        ];

        $sentences = [];

        foreach ($cases as $label => $body) {
            $response = $this->bearer($token)->postJson(self::PATH, $body);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $label . ' was not refused');
            $this->assertSame([], $response->json('data'), $label . ' returned a payload');

            $sentences[$label] = (string) $response->json('message');
            $this->assertNotSame('', $sentences[$label], $label . ' refused with no sentence');
        }

        /* THE TWO HOLDER-TYPE ARMS SHARE A SENTENCE ON PURPOSE -- both mean "choose what the units
           are for" and a merchant acts identically on either -- so they are compared as a pair and
           excluded from the distinctness set rather than silently inflating it. */
        $this->assertSame(
            $sentences['unknown holder type'],
            $sentences['a holder type the merchant may not place'],
            'the two holder-type refusals should read alike; a merchant acts the same way on both'
        );
        unset($sentences['a holder type the merchant may not place']);

        /* THE TWO MALFORMED ARMS LIKEWISE. */
        $this->assertSame(
            $sentences['malformed (no quantity)'],
            $sentences['malformed (no product)']
        );
        unset($sentences['malformed (no product)']);

        $this->assertCount(
            count($sentences),
            array_unique(array_values($sentences)),
            'two refusal reasons collapsed onto one sentence, and since every one of them is a 200 '
                . 'with status 0, the merchant can no longer tell them apart at all: '
                . json_encode($sentences, JSON_UNESCAPED_UNICODE)
        );

        $this->assertSame([], $this->ledger(), 'a refused request wrote a hold');
    }

    /**
     * THE TENTH REASON IS NOT DRIVABLE HERE, AND SAYING SO IS BETTER THAN COVERING NINE QUIETLY.
     *
     * `LEDGER_UNAVAILABLE` fires when `product_stock_holds` does not exist. The migration runs in
     * this suite, so the table is always present and no request can reach that branch; dropping the
     * table mid-test would break `RefreshDatabase`'s own bookkeeping. What IS asserted here is that
     * the branch exists, is reached before anything else, and has its own sentence in the one
     * vocabulary — and the service-level behaviour is covered where the table can be absent.
     */
    public function test_the_ledger_absent_refusal_is_not_drivable_here(): void
    {
        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('product_stock_holds'),
            'premise: the ledger exists in this suite, which is WHY the branch is undrivable'
        );

        $source = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        $this->assertStringContainsString('StockHolds::available()', $source,
            'the ledger-absent branch has gone, so an installation without the table would answer '
                . 'a misleading refusal instead of saying the feature is unavailable');

        $this->assertNotSame(
            StockHolds::refusalPhrase(StockHolds::LEDGER_UNAVAILABLE),
            StockHolds::refusalPhrase(StockHolds::UNKNOWN_PRODUCT),
            'the undrivable reason must still have a sentence of its own'
        );
    }

    // ───────────────────────────────── PROPERTY 2: THE STORE COMES FROM THE PRINCIPAL

    /**
     * A `store_id` IN THE BODY SELECTS NOTHING.
     *
     * Asserted rather than inferred from which accessor the handler uses. `Request::__get` reads
     * `all()` BEFORE route parameters and `input()` reads the body, so "the tenancy selector is a
     * query parameter" is a property that one careless accessor change would silently reverse —
     * and the reversal would be invisible, because the happy path would still work.
     */
    public function test_a_store_id_in_the_body_cannot_select_a_store(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $ownProduct = $this->product($store->id, 10);

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);

        /*
         * THE CASE IS BUILT SO THE TWO OUTCOMES ARE OPPOSITE, WHICH TOOK A SECOND ATTEMPT.
         *
         * The body names the STRANGER's store and the product is the merchant's OWN. So if the body
         * were honoured the store would resolve to the stranger's and this request would be refused
         * with *"that product is not in your store"*; if the body is ignored the store is the
         * merchant's own and the hold is PLACED. One assertion, two unambiguous readings.
         *
         * **THE FIRST VERSION OF THIS CASE WAS WRONG IN A WAY WORTH RECORDING**: it tried to make
         * the merchant own two stores with no `current_store`, so that NOTHING would resolve unless
         * a parameter said which, and set the column with
         * `DB::table('users')->update(['current_store' => null])` — a RAW write on `User`, which is
         * `Cachable`. The Eloquent read then served the pre-write row, a store resolved anyway, and
         * the case failed against correct code with the product refusal. That is CLAUDE.md's
         * measured raw-write-then-Eloquent-read hazard, met in a fixture rather than in product
         * code. This version needs no write at all.
         */
        $response = $this->bearer($this->tokenFor($merchant))->postJson(
            self::PATH,
            $this->body($ownProduct, ['store_id' => $strangerStore->id])
        );

        $this->assertSame(1, $response->json('status'),
            'a store_id in the BODY selected the stranger\'s store, so the merchant\'s own product '
                . 'was refused as foreign');
        $this->assertSame($store->id, $response->json('data.store_id'));

        $this->assertSame(
            $store->id,
            (int) DB::table('product_stock_holds')->value('store_id'),
            'the hold was written into the store the BODY named'
        );
    }

    /** A query `store_id` outside the caller's own stores resolves nothing. */
    public function test_naming_another_tenants_store_resolves_nothing(): void
    {
        ['merchant' => $merchant] = $this->merchant();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $foreignProduct = $this->product($strangerStore->id, 50, 'Theirs');

        $response = $this->bearer($this->tokenFor($merchant))->postJson(
            self::PATH . '?store_id=' . $strangerStore->id,
            $this->body($foreignProduct)
        );

        $this->assertSame(0, $response->json('status'));
        $this->assertSame('No store is selected.', $response->json('message'));
        $this->assertSame([], $this->ledger());
    }

    /**
     * ANOTHER STORE'S PRODUCT IS REFUSED *AS* ANOTHER STORE'S — the ask-about-the-row rule, and the
     * reason the handler adds no product pre-check of its own.
     */
    public function test_a_foreign_product_and_a_missing_product_are_different_sentences(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $foreign = $this->product($strangerStore->id, 50, 'Theirs');

        $token = $this->tokenFor($merchant);

        $refusedForeign = $this->bearer($token)->postJson(self::PATH, $this->body($foreign));
        $refusedMissing = $this->bearer($token)->postJson(self::PATH, $this->body(99000555));

        $this->assertSame('That product is not in your store.', $refusedForeign->json('message'));
        $this->assertSame('That product no longer exists.', $refusedMissing->json('message'));
        $this->assertSame([], $this->ledger(), 'a hold was placed on another store\'s product');
    }

    /** Staff of the tenant place a hold in their employer's store. */
    public function test_a_staff_member_of_the_tenant_places_a_hold_in_their_employers_store(): void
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

        $payload = $this->bearer($this->tokenFor(User::find($staff->id)))
            ->postJson(self::PATH, $this->body($product))->json('data');

        $this->assertSame($store->id, $payload['store_id']);
        $this->assertSame(
            (int) $staff->id,
            (int) DB::table('product_stock_holds')->where('store_id', $store->id)->value('held_by')
        );
    }

    /**
     * THE PLATFORM OPERATOR MUST NAME A STORE BEFORE WRITING ANYTHING.
     *
     * `getCurrentStore()` answers a literal `1` for an operator with no `current_store`, and store 1
     * is a real merchant's — the measured reason the WEB door has no operator limb at all. This
     * handler never calls it, so the write cannot land in a tenant they did not choose.
     */
    public function test_the_operator_must_name_a_store_before_placing_anything(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
        Cache::forget('admin_details');
        $token = $this->tokenFor(User::find($operator->id));

        $unnamed = $this->bearer($token)->postJson(self::PATH, $this->body($product));

        $this->assertSame(0, $unnamed->json('status'));
        $this->assertSame('No store is selected.', $unnamed->json('message'));
        $this->assertSame([], $this->ledger());

        $named = $this->bearer($token)->postJson(
            self::PATH . '?store_id=' . $store->id,
            $this->body($product)
        );

        $this->assertSame(1, $named->json('status'));
    }

    // ──────────────────────────────────── HOSTILE SHAPES, AND THE TRIMMED HOLDER ID

    /**
     * A HOSTILE PARAMETER SHAPE IS A REFUSAL, NEVER A 500.
     *
     * `StockHolds::expiry()` ends in `Carbon::parse((string) $raw)`, and `(string)` on an array does
     * not produce a date — so an array there would have been an HTTP 500 where a refusal belongs.
     */
    public function test_hostile_body_shapes_are_refused_rather_than_crashing(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $token = $this->tokenFor($merchant);

        $shapes = [
            ['product_id' => ['x']],
            ['quantity' => ['x']],
            ['quantity' => '3abc'],
            ['quantity' => -4],
            ['quantity' => 0],
            ['holder_id' => ['x']],
            ['holder_id' => ''],
            ['holder_id' => str_repeat('a', 65)],
            ['holder_type' => ['merchant_commitment']],
            ['expires_at' => ['2027-01-01']],
            ['expires_at' => 'not-a-date'],
            ['note' => ['x']],
            ['variant_id' => ['x']],
        ];

        foreach ($shapes as $override) {
            $response = $this->bearer($token)->postJson(self::PATH, $this->body($product, $override));

            $response->assertStatus(200, 'shape ' . json_encode($override) . ' was not a 200');
            $this->assertNotSame(
                500,
                $response->getStatusCode(),
                'shape ' . json_encode($override) . ' crashed'
            );
        }

        /*
         * AN ARRAY EXPIRY IS THE *NO EXPIRY* REFUSAL, NOT THE MALFORMED ONE -- which is the half a
         * "not a 500" assertion cannot make, and the half that makes the handler's `is_scalar`
         * guard load-bearing rather than defensive. Without it the array reaches
         * `StockHolds::expiry()`, where `(string) $raw` raises inside the `try` and
         * `catch (\Throwable)` answers MALFORMED -- still a 200, still not a crash, but the
         * merchant is told to "give a product, a quantity and what the units are for" about a
         * request that named all three and only failed to carry a usable date.
         *
         * Measured: a mutant removing the guard SURVIVED this case until this assertion existed.
         */
        $arrayExpiry = $this->bearer($token)->postJson(
            self::PATH,
            $this->body($product, ['expires_at' => ['2027-01-01']])
        );
        $this->assertSame(0, $arrayExpiry->json('status'));
        $this->assertSame(
            StockHolds::refusalPhrase(StockHolds::NO_EXPIRY),
            $arrayExpiry->json('message'),
            'an unusable date is answered with the MALFORMED sentence, which names the wrong problem'
        );
        $this->assertNotSame(
            StockHolds::refusalPhrase(StockHolds::MALFORMED),
            $arrayExpiry->json('message')
        );

        /* A NOTE THAT IS AN ARRAY IS DROPPED, NOT A REFUSAL -- it decides nothing. The others above
           are refusals; this one asserts the request still succeeds with no note. The DOOR no longer
           guards this: `StockHolds::note()` is its one normaliser, and a mutant proved a second
           `is_string` in the handler changed nothing. So this case now covers the service's guard
           through the door rather than the door's own copy of it. */
        $withArrayNote = $this->bearer($token)->postJson(
            self::PATH,
            $this->body($product, ['note' => ['x']])
        );
        $this->assertSame(1, $withArrayNote->json('status'));
        $this->assertNull($withArrayNote->json('data.hold.note'));
    }

    /**
     * A TRAILING SPACE ON THE HOLDER ID MUST NOT REFUSE A REQUEST THAT WAS ACCEPTED.
     *
     * `place()` TRIMS the holder id before writing. The first draft of this handler passed the raw
     * input to the service and the raw input to `liveHold()`, so a trailing space wrote the row
     * under the trimmed key and then failed to read it back — answering a refusal AFTER the hold had
     * been placed, which is the worst possible pairing of outcome and message.
     */
    public function test_a_holder_id_with_surrounding_space_still_reads_its_own_row_back(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $response = $this->bearer($this->tokenFor($merchant))->postJson(
            self::PATH,
            $this->body($product, ['holder_id' => '  walk-in-spaced  '])
        );

        $this->assertSame(1, $response->json('status'),
            'the row was written under the trimmed key and then not found');
        $this->assertSame('walk-in-spaced', $response->json('data.hold.holder_id'));
        $this->assertSame(
            'walk-in-spaced',
            (string) DB::table('product_stock_holds')->where('store_id', $store->id)->value('holder_id')
        );

        /*
         * THE PREMISE, AND IT IS THE REASON THIS CASE CANNOT CLAIM CREDIT FOR THE HANDLER'S TRIM.
         * `TrimStrings` is GLOBAL middleware, so the handler never saw the spaces this case sent:
         * the assertions above would hold with the handler's own `trim()` deleted, and a mutant
         * that deleted it SURVIVED the roster. What is really asserted here is end-to-end -- the
         * stored key is canonical, so one justification is one row under the unique key -- and the
         * handler keeps its trim for an in-process caller, which `liveHold()` does not do for it.
         *
         * If this assertion ever fails, the framework default moved and the handler's trim became
         * the only thing standing between a merchant and a hold placed under a key nothing reads.
         */
        $global = (new \ReflectionClass(app(\Illuminate\Contracts\Http\Kernel::class)))
            ->getProperty('middleware');
        $global->setAccessible(true);

        $this->assertContains(
            \Illuminate\Foundation\Http\Middleware\TrimStrings::class,
            $global->getValue(app(\Illuminate\Contracts\Http\Kernel::class)),
            'TrimStrings left the global stack, so this case now DOES depend on the handler trimming'
        );
    }

    // ────────────────────────── PROPERTY 5: NO TRANSACTION, AND ONE REFUSAL VOCABULARY

    /**
     * THE HANDLER OPENS NO TRANSACTION OF ITS OWN, AND NOTHING AT RUNTIME CAN SAY SO.
     *
     * `place()`'s transaction takes a `lockForUpdate()` FIRST and sums the other holds plain
     * afterwards, so under REPEATABLE READ that sum reads the latest committed version. An outer
     * `DB::transaction()` here would turn `place()`'s into a savepoint and let ANY plain read in
     * this controller pin the snapshot BEFORE the lock — the shape CLAUDE.md records writing 8
     * redemptions of a coupon capped at 1, MORE than the unguarded code.
     *
     * **ASSERTED AS AN ABSENCE BY SOURCE CENSUS BECAUSE `lockForUpdate()` COMPILES TO NOTHING ON
     * SQLITE**: no case in this suite could fail for it, and the change that would introduce it
     * reads as a safety improvement.
     */
    public function test_the_handler_opens_no_transaction_of_its_own(): void
    {
        $source = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        foreach (['DB::transaction', 'beginTransaction', 'DB::commit', 'lockForUpdate'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source,
                'the controller names ' . $forbidden . '. An outer transaction around '
                    . 'StockHolds::place() pins the REPEATABLE READ snapshot before its lock and '
                    . 'reintroduces oversell; the locking belongs to the service alone.');
        }

        /* AND THE SERVICE STILL HAS IT, so this is a statement about WHERE the lock lives rather
           than about there being none. */
        $this->assertStringContainsString(
            'lockForUpdate()',
            $this->sourceWithoutComments(base_path('app/Services/StockHolds.php')),
            'the service lost its lock, so nothing holds the product row while the headroom is read'
        );
    }

    /**
     * ONE REFUSAL VOCABULARY FOR BOTH DOORS.
     *
     * The ten sentences were a `match` in `StockHoldController::answer()`. A second copy in the API
     * is how a merchant's phone and their browser come to describe one refusal differently, which is
     * worse than either describing it badly — the same argument, and the same fix, as the
     * holder-type phrases in the read slice.
     */
    public function test_the_refusal_vocabulary_has_one_source(): void
    {
        $web = $this->sourceWithoutComments(base_path('app/Http/Controllers/StockHoldController.php'));
        $api = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        foreach ([$web, $api] as $source) {
            $this->assertStringContainsString('StockHolds::refusalPhrase(', $source);
        }

        /* NEITHER DOOR SPELLS A SENTENCE OUT. Checked against the service's own answers, so a new
           reason added there cannot be quietly re-worded at a door. */
        foreach ([
            StockHolds::UNKNOWN_PRODUCT,
            StockHolds::FOREIGN_PRODUCT,
            StockHolds::UNKNOWN_VARIANT,
            StockHolds::NOT_ENOUGH_AVAILABLE,
            StockHolds::NO_EXPIRY,
            StockHolds::EXPIRY_IN_THE_PAST,
            StockHolds::EXPIRY_TOO_FAR_AHEAD,
            StockHolds::LEDGER_UNAVAILABLE,
        ] as $outcome) {
            $sentence = StockHolds::refusalPhrase($outcome);

            foreach ([$web => 'the web door', $api => 'the API door'] as $source => $which) {
                $this->assertStringNotContainsString($sentence, $source,
                    $which . ' spells out "' . $sentence . '" instead of reading the one vocabulary');
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────── LANGUAGE

    /**
     * THE REFUSAL AND THE LABEL ARRIVE IN THE MERCHANT'S LANGUAGE, with the English premise first so
     * a case that passed because both locales render the same string cannot.
     */
    public function test_the_refusal_and_the_label_are_served_in_the_merchants_language(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);
        $token = $this->tokenFor($merchant);

        $english = $this->bearer($token)->postJson(self::PATH, $this->body($product, ['quantity' => 11]));
        $this->assertSame('You do not have that many units free to reserve.', $english->json('message'),
            'premise: the English sentence is this string, so a difference below is a translation');

        $arabic = $this->bearer($token)->postJson(
            self::PATH . '?lang=ar',
            $this->body($product, ['quantity' => 11])
        );

        $this->assertSame(0, $arabic->json('status'));
        $this->assertNotSame($english->json('message'), $arabic->json('message'),
            'the refusal was not translated');

        $placed = $this->bearer($token)->postJson(
            self::PATH . '?lang=ar',
            $this->body($product, ['quantity' => 2])
        );

        $this->assertSame('ar', $placed->json('data.locale'));
        $this->assertNotSame(
            'A promise I have made to a customer',
            $placed->json('data.hold.holder_type_label'),
            'the holder label was not translated'
        );
        $this->assertSame(
            StockHolds::HOLDER_MERCHANT_COMMITMENT,
            $placed->json('data.hold.holder_type'),
            'the STABLE holder type must never be translated -- a release call sends it back'
        );
    }
}
