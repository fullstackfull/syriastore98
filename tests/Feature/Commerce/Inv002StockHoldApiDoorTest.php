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
 * `INV-002` — THE ADMIN API READ DOOR FOR HELD STOCK, DRIVEN THROUGH THE REAL ROUTE.
 * =================================================================================================
 *
 * The gap, measured before the door was written: `held`, `available` and `over_committed` occur
 * ZERO times in `Api\DashboardController`, so the admin API published `products.product_stock` and
 * nothing else. On a store with holds the browser showed one number and the phone a bigger one.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR PROPERTIES THIS FILE EXISTS TO HOLD
 * -------------------------------------------------------------------------------------------------
 *
 *   1. `over_committed` IS IN THE SAME PAYLOAD AS `available`, ALWAYS. `available` clamps at zero
 *      and is therefore silent — "0 free" and "nothing promised" are one reading — so a door
 *      publishing the clamp alone would be worse than no door. Asserted in BOTH directions: the
 *      over-committed store gets the magnitude and the sentence, and the quiet store gets the keys
 *      with zero and a null sentence rather than no keys at all.
 *   2. ONE ENGINE, READ TWICE. Every figure is copied out of
 *      `InventoryFigures::forLine()` → `InventoryQuantities::forProduct()`. A source census over
 *      the two new files asserts that neither computes an availability of its own, because a second
 *      basis is how a reservation ledger starts disagreeing with itself and no runtime test can see
 *      it while the two copies happen to agree.
 *   3. THE STORE COMES FROM THE PRINCIPAL. A `store_id` in the query string can only SELECT among
 *      the stores the principal owns; outside that set it resolves nothing. `product_id` is
 *      confined by an explicit comparison after an UNFILTERED read, so "not yours" and "no such
 *      product" stay different sentences.
 *   4. NO 401 FROM THE HANDLER, ON ANY PATH. The shipped Flutter app force-clears its session on
 *      any 401, so a refusal that answered 401 would log a merchant out of the whole app because a
 *      driver's token touched a stock endpoint. Every refusal is asserted as HTTP 200 + `status: 0`.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE TOKEN KINDS, BECAUSE A CUSTOMER-TOKEN PROBE CANNOT TEST THE TRAP
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` logs a token's owner into the guard matching the TOKENABLE CLASS, so a `Customer`'s
 * and a `DeliveryBoy`'s token both PASS it on an `api/admin` route while `auth('web')` stays null.
 * A `Customer` token takes the SAFE branch of the shape that produced thirty-one measured defects
 * here, so a merchant, a customer AND a driver token are all driven.
 *
 * -------------------------------------------------------------------------------------------------
 * THE LEDGER IS READ FROM THE RAW TABLE
 * -------------------------------------------------------------------------------------------------
 *
 * `product_stock_holds` has no Eloquent model, and `Product` is outside `config/tenancy.php`'s
 * `scoped_models` so an Eloquent read in a test body answers against whichever tenant happens to be
 * resolved — the false reading CLAUDE.md records a cart test getting.
 */
class Inv002StockHoldApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const PATH = 'api/admin/stock-holds';

    private const CONTROLLER = 'app/Http/Controllers/Api/StockHoldApiController.php';

    private const PAYLOAD = 'app/Support/Api/StockHoldPayload.php';

    /** The nine figures `InventoryQuantities::forProduct()` answers with. */
    private const FIGURES = [
        'recorded', 'available', 'held', 'over_committed', 'reserved',
        'on_hand', 'undetermined_orders', 'tracked', 'exists',
    ];

    /** @return array{merchant: User, store: Store} */
    private function merchant(bool $permitted = true): array
    {
        /* A DECOY TENANT EXISTS IN EVERY CASE. With one store on the platform a handler that lost
           its predicate entirely would still answer correctly, which is how a tenancy test passes
           for the wrong reason. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        if ($permitted) {
            $this->grantPermission(User::find($merchant->id), 'Manage Products');
        }

        Cache::forget('admin_details');

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    /** See `StockHoldLedgerTest::product()` for why this is a raw insert. */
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

    /** Places a hold through the service, so the test cannot invent a row the writer would refuse. */
    private function hold(int $storeId, int $productId, int $quantity, array $overrides = []): void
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
            'email' => 'holdprobe' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function lineFor(array $payload, int $productId, int $variantId = 0): array
    {
        foreach ((array) ($payload['lines'] ?? []) as $line) {
            if ((int) $line['product_id'] === $productId && (int) $line['variant_id'] === $variantId) {
                return $line;
            }
        }

        $this->fail('no line for product ' . $productId . ' variant ' . $variantId);
    }

    // ───────────────────────────────────────────────────────────── THE ROUTE, BEFORE ANYTHING ELSE

    /**
     * THE PREMISE: every other case here drives a URL, so a route that moved would make them all
     * measure a 404 or a different handler.
     *
     * KEYED ON `getActionName()` AND NOT ON A LINE, because CLAUDE.md records that a later
     * declaration for the same method+URI REPLACES the earlier one and silently drops its
     * middleware — so the thing worth asserting is which action answers, and with what.
     */
    public function test_the_route_is_declared_once_inside_the_admin_group_with_the_family_middleware(): void
    {
        $seen = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() !== self::PATH) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $seen[$method . ' ' . $route->uri()] = [
                    'action' => $route->getActionName(),
                    'middleware' => $route->gatherMiddleware(),
                ];
            }
        }

        /*
         * **RE-POINTED 2026-12-06 WHEN THE PLACE DOOR TOOK A POST ON THIS SAME URI.** This asserted
         * that the URI carried ONLY a GET, which was true of a one-door slice and is the wrong
         * claim now: the replacement rule CLAUDE.md records is per method+URI, so a `GET` and a
         * `POST` on one path are two routes and neither shadows the other. What this case must hold
         * is the narrower thing it was always for — that THIS door is still a GET answered by
         * `index()` with its own middleware, and that exactly one GET is declared.
         *
         * The pair is asserted together, in both directions, by
         * `Inv002StockHoldPlaceDoorTest::test_both_doors_on_this_uri_survive_with_their_own_actions_and_middleware`,
         * which is where a collapse of the two onto one handler would be caught.
         */
        $this->assertArrayHasKey('GET ' . self::PATH, $seen, 'the read door is no longer a GET');

        $this->assertSame(
            1,
            count(array_filter(array_keys($seen), static fn (string $k): bool => str_starts_with($k, 'GET '))),
            'this URI carries more than one GET, so one declaration has replaced another'
        );

        $this->assertSame(
            ['App\Http\Controllers\Api\StockHoldApiController@place'],
            array_values(array_map(
                static fn (array $r): string => $r['action'],
                array_diff_key($seen, ['GET ' . self::PATH => true])
            )),
            'an unexpected verb answers this URI; only the place door shares it'
        );

        $this->assertSame(
            'App\Http\Controllers\Api\StockHoldApiController@index',
            $seen['GET ' . self::PATH]['action']
        );

        foreach (['custom.auth', 'AdminApiLog'] as $middleware) {
            $this->assertContains(
                $middleware,
                $seen['GET ' . self::PATH]['middleware'],
                $middleware . ' is missing, and every sibling in this group carries it'
            );
        }
    }

    // ───────────────────────────────────────────────────────────────────── WHO MAY OPEN THE DOOR

    public function test_a_permitted_merchant_token_is_served_the_figures(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);
        $this->hold($f['store']->id, $product, 4);

        $response = $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame((int) $f['store']->id, $payload['store_id']);
        $this->assertTrue($payload['ledger_installed']);
        $this->assertSame(1, $payload['holds_count']);

        $line = $this->lineFor($payload, $product);

        $this->assertSame(10, $line['recorded']);
        $this->assertSame(4, $line['held']);
        $this->assertSame(6, $line['available']);
        $this->assertSame(0, $line['over_committed']);
    }

    /**
     * THE PERMISSION IS REAL. A merchant without `Manage Products` is refused — and the refusal is a
     * 200 with `status: 0`, which is property 4.
     */
    public function test_a_merchant_without_the_permission_is_refused_without_a_401(): void
    {
        $f = $this->merchant(permitted: false);
        $this->product($f['store']->id, 5);

        $response = $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'));
    }

    /**
     * A CUSTOMER'S TOKEN PASSES `custom.auth` AND IS STILL REFUSED. It is the safe branch of the
     * trap, which is exactly why it cannot be the only probe.
     */
    public function test_a_customer_token_passes_custom_auth_and_is_still_refused(): void
    {
        $f = $this->merchant();
        $this->product($f['store']->id, 5);
        $customer = $this->customerIn($f['store']);

        $response = $this->bearer($this->tokenFor($customer))->getJson(self::PATH);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
    }

    /**
     * AND A DRIVER'S. `custom.auth` logs a `DeliveryBoy` token into the `deliveryboy` guard, so
     * `auth('web')` is null and a handler that fell back to request input would serve them.
     */
    public function test_a_driver_token_passes_custom_auth_and_is_still_refused(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 5);
        $this->hold($f['store']->id, $product, 2);
        $driver = $this->driverIn($f['store']);

        $response = $this->bearer($this->tokenFor($driver))
            ->getJson(self::PATH . '?store_id=' . $f['store']->id);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'), 'a driver token read a store\'s held stock');
    }

    /**
     * THE PLATFORM OPERATOR READS A STORE THEY NAME, AND `isAbleTo()` IS NOT WHAT LETS THEM IN.
     *
     * There is no super-admin bypass on this platform: `isAbleTo()` alone REFUSES the operator, so
     * a gate that asked it first and stopped would lock them out of their own platform. The
     * operator here holds no role at all, which is what makes this case drive the operator limb rather
     * than the permission.
     */
    public function test_the_platform_operator_reads_a_store_they_name(): void
    {
        $f = $this->merchant(permitted: false);
        $product = $this->product($f['store']->id, 12);
        $this->hold($f['store']->id, $product, 5);

        $operator = $this->makeMerchant(['type' => 'super admin']);

        $payload = $this->bearer($this->tokenFor(User::find($operator->id)))
            ->getJson(self::PATH . '?store_id=' . $f['store']->id)
            ->json('data');

        $this->assertSame((int) $f['store']->id, $payload['store_id']);
        $this->assertSame(5, $this->lineFor($payload, $product)['held']);
    }

    /**
     * AND AN OPERATOR WHO NAMES NO STORE IS REFUSED RATHER THAN SERVED STORE 1.
     *
     * This is the measured hazard `StockHoldController` records for the web door: `getCurrentStore()`
     * answers a literal `1` for a `super admin` who has chosen nothing, and store 1 is a real
     * merchant's store — so a silent default here would be a door into one tenant's figures rather
     * than a convenience.
     */
    public function test_an_operator_who_names_no_store_is_refused_rather_than_served_store_one(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 12);
        $this->hold($f['store']->id, $product, 5);

        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => 1]);

        $response = $this->bearer($this->tokenFor(User::find($operator->id)))->getJson(self::PATH);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'));
    }

    /**
     * THE ONLY 401 ON THIS PATH IS `custom.auth`'s, FOR A MISSING TOKEN, AND NO HANDLER PATH CAN
     * PRODUCE ONE.
     *
     * The middleware's 401 is the family contract every sibling route already has and is what the
     * app expects when its token is gone. The assertion that matters is the second one: the handler
     * itself names no 401 anywhere, so no refusal it chooses can sign a merchant out.
     */
    public function test_the_handler_never_answers_401(): void
    {
        $this->getJson(self::PATH)->assertStatus(401);

        $source = $this->sourceWithoutComments(self::CONTROLLER);

        $this->assertStringNotContainsString('401', $source);
        $this->assertStringNotContainsString(
            '401',
            $this->sourceWithoutComments(self::PAYLOAD)
        );
    }

    // ─────────────────────────────────────────────── PROPERTY 1: THE CLAMP IS SILENT, SO SAY MORE

    /**
     * STOCK 2, PROMISED 5. `available` clamps to 0 — which reads exactly like "nothing is promised"
     * — so the magnitude and the sentence must be in the same payload or the door is worse than
     * nothing.
     */
    public function test_a_clamped_available_still_reports_how_far_past_the_shelf_the_promises_go(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);
        $this->hold($f['store']->id, $product, 5);

        /* THE CORRECTION THAT CREATES THE DISAGREEMENT, written the way a catalogue edit writes it:
           absolutely, and without touching the ledger. That is the importer disposition this figure
           exists to make visible. */
        DB::table('products')->where('id', $product)->update(['product_stock' => 2]);

        $payload = $this->bearer($this->tokenFor($f['merchant']))
            ->getJson(self::PATH)
            ->json('data');

        $line = $this->lineFor($payload, $product);

        $this->assertSame(2, $line['recorded']);
        $this->assertSame(5, $line['held']);
        $this->assertSame(0, $line['available'], 'the clamp');
        $this->assertSame(3, $line['over_committed'], 'the figure the clamp threw away');
        $this->assertNotNull($line['over_committed_sentence']);
        $this->assertStringContainsString('3 more units are promised', $line['over_committed_sentence']);

        $this->assertSame(1, $payload['over_committed_lines']);
        $this->assertSame(3, $payload['over_committed_units']);
    }

    /**
     * THE OTHER DIRECTION, WHICH IS THE HALF THAT KEEPS THE FIRST ONE HONEST: a line with nothing
     * promised past the shelf carries the keys with zero and a NULL sentence, not no keys. A client
     * that had to branch on a key's absence would print an empty banner.
     */
    public function test_a_line_that_is_not_over_committed_still_carries_the_keys(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);
        $this->hold($f['store']->id, $product, 4);

        $line = $this->lineFor(
            $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH)->json('data'),
            $product
        );

        $this->assertSame(0, $line['over_committed']);
        $this->assertNull($line['over_committed_sentence']);
    }

    /**
     * ALL NINE FIGURES ON EVERY LINE, including on a store where nothing is held at all — the
     * installation this platform actually ships, since no door places a cart-side hold.
     */
    public function test_every_line_carries_all_nine_figures_even_with_nothing_held(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 7);

        $payload = $this->bearer($this->tokenFor($f['merchant']))
            ->getJson(self::PATH . '?product_id=' . $product)
            ->json('data');

        $this->assertSame(0, $payload['holds_count']);

        $line = $this->lineFor($payload, $product);

        foreach (self::FIGURES as $figure) {
            $this->assertArrayHasKey($figure, $line, $figure . ' is missing from a line');
        }

        $this->assertSame(7, $line['recorded']);
        $this->assertSame(0, $line['held']);
        $this->assertSame(7, $line['available']);
        $this->assertSame(0, $line['over_committed']);
        $this->assertTrue($line['tracked']);
        $this->assertTrue($line['exists']);
    }

    /** THE TWO AGREEMENT BOOLEANS REACH THE CLIENT, so an app can say when two readers disagree. */
    public function test_the_agreement_checks_are_published(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 9);
        $this->hold($f['store']->id, $product, 3);

        $line = $this->lineFor(
            $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH)->json('data'),
            $product
        );

        $this->assertTrue($line['reserved_agrees']);
        $this->assertTrue($line['held_agrees']);
    }

    // ───────────────────────────────────────────────────────── PROPERTY 2: ONE ENGINE, READ TWICE

    /**
     * THE CENSUS THAT NO RUNTIME CASE CAN REPLACE: a second availability basis passes every test
     * for as long as the two copies agree, and the day they diverge the merchant is looking at a
     * figure with two values.
     *
     * ENUMERATE THE SAFE SET rather than hunting for dangerous spellings: every one of the nine
     * figures must be COPIED out of `$figures[...]` in the payload class, and the engine must be
     * the only thing the controller asks for a figure.
     */
    public function test_neither_new_file_computes_an_availability_of_its_own(): void
    {
        $payload = $this->sourceWithoutComments(self::PAYLOAD);

        foreach (self::FIGURES as $figure) {
            /*
             * TWO HALVES, AND BOTH ARE NEEDED. The first says the figure is READ from the engine's
             * answer, the second that it is PUBLISHED under its own name. Keyed on two substrings
             * rather than on one exact expression, because `over_committed` is hoisted into a local
             * so the sentence below it can name the magnitude -- and a census insisting on a single
             * spelling fails on a correct file, which is the dangerous-spellings mistake one level
             * down from the one this case exists to catch.
             */
            $this->assertStringContainsString(
                '$figures[\'' . $figure . '\']',
                $payload,
                $figure . ' is not read out of the engine\'s answer'
            );

            $this->assertStringContainsString(
                "'" . $figure . "' =>",
                $payload,
                $figure . ' is not published under its own name'
            );
        }

        /* AND NOTHING ELSE IS READ FROM IT: every `$figures[...]` lookup names one of the nine or
           one of the two agreement booleans, so a tenth figure cannot arrive silently under a name
           no door documents. */
        preg_match_all('/\$figures\[\'([a-z_]+)\'\]/', $payload, $found);

        $this->assertSame(
            [],
            array_diff(
                array_unique($found[1]),
                array_merge(self::FIGURES, ['reserved_agrees', 'held_agrees'])
            )
        );

        $controller = $this->sourceWithoutComments(self::CONTROLLER);

        /* THE SUBTRACTION AND THE CLAMP LIVE IN `InventoryQuantities::availableUnits()`, which
           `StockHoldLedgerTest` asserts by census has no second copy. Neither new file may name
           either one. */
        foreach ([self::CONTROLLER, self::PAYLOAD] as $file) {
            $source = $this->sourceWithoutComments($file);

            $this->assertStringNotContainsString('availableUnits', $source);
            $this->assertStringNotContainsString('max(0,', $source);
            $this->assertStringNotContainsString("'available' => max", $source);
        }

        /*
         * AND THE ENGINE IS WHAT THE CONTROLLER ASKS. FIVE call sites: the held lines, the named
         * product's own line, its variants' -- and, since 2026-12-06, the released line and the
         * placed line the two WRITE doors answer with.
         *
         * 3 -> 4 -> 5, by the release door and then the place door, and this ratchet is why the
         * number is STATED rather than bounded: it fired on each slice that added a caller, which
         * is exactly the moment a reader should be made to confirm that the new caller went through
         * the engine instead of computing an availability beside it. `>= 3` would have let a
         * hand-rolled sixth through in silence.
         */
        $this->assertSame(
            5,
            substr_count($controller, 'InventoryFigures::forLine('),
            'the controller stopped asking the one engine for its figures'
        );
    }

    /**
     * THE ONE VOCABULARY. The four holder-type phrases were spelled out in the Blade; a second copy
     * in the API payload is how a merchant's phone and their browser describe one hold differently.
     */
    public function test_the_holder_vocabulary_has_one_source(): void
    {
        $blade = preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents(base_path('resources/views/stock_hold/index.blade.php'))
        );

        $this->assertStringContainsString('StockHolds::holderPhrase(', $blade);

        foreach ([
            'An order waiting to be fulfilled',
            'A promise I have made to a customer',
            'A basket',
            'An order awaiting payment',
        ] as $phrase) {
            $this->assertStringNotContainsString(
                $phrase,
                $blade,
                'the screen spells a holder phrase of its own again'
            );
            $this->assertStringNotContainsString(
                $phrase,
                $this->sourceWithoutComments(self::PAYLOAD),
                'the payload spells a holder phrase of its own'
            );
        }

        /* AND THE DEFAULT LIMB NO LONGER CLAIMS SOMETHING IT CANNOT SUPPORT. The Blade's `@else`
           described every unrecognised holder type as an unpaid order — a false statement about
           somebody's money rather than a missing one. */
        $this->assertSame('An order awaiting payment', StockHolds::holderPhrase(StockHolds::HOLDER_UNPAID_ORDER));
        $this->assertSame('Another commitment', StockHolds::holderPhrase('something_nobody_declared'));
    }

    // ──────────────────────────────────────────── PROPERTY 3: THE STORE COMES FROM THE PRINCIPAL

    /**
     * ANOTHER STORE'S ID RESOLVES NOTHING, and the hold really is there to be read — both halves,
     * because an "it is not in the payload" assertion passes when the fixture never existed.
     */
    public function test_another_tenants_store_id_resolves_nothing(): void
    {
        $mine = $this->merchant();

        $other = $this->makeMerchant();
        $theirStore = $this->makeStore($other);
        $theirProduct = $this->product($theirStore->id, 20, 'Theirs');
        $this->hold($theirStore->id, $theirProduct, 6);

        $this->assertSame(
            1,
            DB::table('product_stock_holds')->where('store_id', $theirStore->id)->count(),
            'the foreign hold was never written, so the absence below proves nothing'
        );

        $response = $this->bearer($this->tokenFor($mine['merchant']))
            ->getJson(self::PATH . '?store_id=' . $theirStore->id);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'));

        /* AND WITHOUT THE PARAMETER THEY SEE THEIR OWN STORE AND ONLY IT. */
        $payload = $this->bearer($this->tokenFor($mine['merchant']))->getJson(self::PATH)->json('data');

        $this->assertSame((int) $mine['store']->id, $payload['store_id']);
        $this->assertSame(0, $payload['holds_count']);
        $this->assertSame([], $payload['lines']);
    }

    /**
     * A FOREIGN PRODUCT IS REFUSED AS FOREIGN, NOT AS MISSING — keyed on the REASON, because both
     * refusals are HTTP 200 with `status: 0` and a status code cannot tell two opposite facts apart.
     */
    public function test_a_foreign_product_and_a_missing_product_are_different_sentences(): void
    {
        $mine = $this->merchant();

        $other = $this->makeMerchant();
        $theirStore = $this->makeStore($other);
        $theirProduct = $this->product($theirStore->id, 20, 'Theirs');

        $token = $this->tokenFor($mine['merchant']);

        $foreign = $this->bearer($token)->getJson(self::PATH . '?product_id=' . $theirProduct);

        $foreign->assertStatus(200);
        $this->assertSame(0, $foreign->json('status'));
        $this->assertSame('That product belongs to another store.', $foreign->json('message'));

        $missing = $this->bearer($token)->getJson(self::PATH . '?product_id=99999999');

        $missing->assertStatus(200);
        $this->assertSame(0, $missing->json('status'));
        $this->assertSame('Product not found.', $missing->json('message'));
    }

    /**
     * NO MERCHANT TENANT ROOT, NO STORE — `P1-SEC-66`'s shape. `creatorId()` alone answers the
     * OPERATOR's id for a user rooted at the platform, which would have selected the operator's
     * stores; `merchantTenantRoot()` requires the root to be a type-`admin` row and answers null.
     */
    public function test_a_principal_rooted_at_the_platform_resolves_no_store(): void
    {
        /*
         * THE FIXTURE IS THE WHOLE CASE, AND THE FIRST VERSION OF IT PROVED NOTHING. It gave the
         * rootless user `created_by => 1`, which under `RefreshDatabase` is the DECOY MERCHANT --
         * a type-`admin` row -- so `merchantTenantRoot()` resolved happily and the case passed by
         * selecting a tenant that simply owned no matching store. The mutation roster found it:
         * degrading `merchantTenantRoot()` to `creatorId()` survived, and so did removing the
         * fail-closed limb.
         *
         * So the root here is a NON-ADMIN user who nonetheless owns a store. That is the shape
         * `P1-SEC-66` is about: `creatorId()` would hand back that root's id and select its store,
         * while `merchantTenantRoot()` requires the root to be a type-`admin` row and answers null.
         * The store exists and is reachable by the wrong predicate, which is what makes the refusal
         * mean something.
         */
        $this->merchant();

        $notAMerchant = User::factory()->create([
            'type' => 'staff',
            'created_by' => 2,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);

        $theirStore = $this->makeStore($notAMerchant);

        $rootless = User::factory()->create([
            'type' => 'staff',
            'created_by' => $notAMerchant->id,
            'current_store' => $theirStore->id,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);

        $this->grantPermission(User::find($rootless->id), 'Manage Products');

        $this->assertNull(
            \App\Policies\UserPolicy::merchantTenantRoot(User::find($rootless->id)),
            'the fixture has a merchant tenant root, so the refusal below would mean nothing'
        );
        $this->assertSame(
            (int) $notAMerchant->id,
            (int) User::find($rootless->id)->creatorId(),
            'and `creatorId()` must name the non-merchant root, or the two predicates agree here'
        );

        $response = $this->bearer($this->tokenFor(User::find($rootless->id)))
            ->getJson(self::PATH . '?store_id=' . $theirStore->id);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $response->json('data'));
    }

    /** A STAFF MEMBER OF THE TENANT READS THEIR EMPLOYER'S STORE: the limb that must still work. */
    public function test_a_staff_member_of_the_tenant_reads_their_employers_store(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 8);
        $this->hold($f['store']->id, $product, 2);

        $staff = $this->makeStaff($f['merchant'], ['current_store' => $f['store']->id]);
        $this->grantPermission(User::find($staff->id), 'Manage Products');

        $payload = $this->bearer($this->tokenFor(User::find($staff->id)))
            ->getJson(self::PATH . '?store_id=' . $f['store']->id)
            ->json('data');

        $this->assertSame((int) $f['store']->id, $payload['store_id']);
        $this->assertSame(2, $this->lineFor($payload, $product)['held']);
    }

    /**
     * A HOSTILE SHAPE IS A REFUSAL AND NOT A 500. `?store_id[]=1` makes `query()` an ARRAY, and
     * `(string)` on an array is a TypeError — an HTTP 500 where a refusal belongs.
     */
    public function test_hostile_parameter_shapes_are_refused_rather_than_crashing(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 4);
        $this->hold($f['store']->id, $product, 1);

        $token = $this->tokenFor($f['merchant']);

        foreach ([
            '?store_id[]=' . $f['store']->id,
            '?product_id[]=' . $product,
            '?limit[]=5',
            '?product_id=0',
            '?product_id=5abc',
            '?limit=-20',
            '?lang=../../etc/passwd',
        ] as $query) {
            $response = $this->bearer($token)->getJson(self::PATH . $query);

            $this->assertNotSame(500, $response->getStatusCode(), $query . ' crashed the door');
            $this->assertSame(200, $response->getStatusCode(), $query);
        }

        /*
         * AND A LOCALE THE APPLICATION DOES NOT SHIP IS NOT ADOPTED. `trans()` resolves
         * `lang_path("{$locale}.json")`, so an accepted `zz` would make every label fall back to its
         * own key and the merchant would read the English source string in place of a phrase. The
         * file's existence is what refuses it; the two-letter pattern above it is what makes a
         * traversal unrepresentable in the first place.
         */
        $zz = $this->bearer($token)->getJson(self::PATH . '?lang=zz')->json('data');

        $this->assertSame('en', $zz['locale']);
        $this->assertSame('A promise I have made to a customer', $zz['holds'][0]['holder_type_label']);
    }

    // ───────────────────────────────────────────────────────────────── WHAT THE MERCHANT CAN SEE

    /**
     * THE LIVE HOLDS, WITH THE STABLE TYPE AND A LABEL. The label is for the screen; the type is
     * what a release call must send back, and a client that round-tripped the label would send a
     * holder type that exists in no vocabulary.
     */
    public function test_the_live_holds_are_listed_with_both_the_type_and_its_label(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10, 'Teapot');
        $this->hold($f['store']->id, $product, 3, [
            'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'holder_id' => 'order-4821',
            'note' => 'Collecting Thursday',
        ]);

        $payload = $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH)->json('data');

        $this->assertCount(1, $payload['holds']);

        $hold = $payload['holds'][0];

        $this->assertSame($product, $hold['product_id']);
        $this->assertSame(3, $hold['quantity']);
        $this->assertSame(StockHolds::HOLDER_ORDER_FULFILMENT, $hold['holder_type']);
        $this->assertSame('An order waiting to be fulfilled', $hold['holder_type_label']);
        $this->assertSame('order-4821', $hold['holder_id']);
        $this->assertSame('Collecting Thursday', $hold['note']);
        $this->assertStringContainsString('Teapot', $hold['name']);
        $this->assertNotNull($hold['expires_at']);
    }

    /**
     * A LAPSED HOLD IS NOT LIVE. Expiry is honoured in `StockHolds::activeFor()` and nowhere else,
     * which is what makes "no cron" true rather than aspirational — so the door must show it gone.
     */
    public function test_a_lapsed_hold_is_neither_listed_nor_counted(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);
        $this->hold($f['store']->id, $product, 4);

        DB::table('product_stock_holds')
            ->where('store_id', $f['store']->id)
            ->update(['expires_at' => now()->subDay()]);

        $payload = $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH)->json('data');

        $this->assertSame(0, $payload['holds_count']);
        $this->assertSame([], $payload['lines']);

        /* THE ROW IS STILL THERE: the door reports it as not live, it does not delete it. */
        $this->assertSame(1, DB::table('product_stock_holds')->where('product_id', $product)->count());
    }

    /**
     * ONE ENTRY PER LINE, HOWEVER MANY HOLDS SHARE IT. The ledger is unique on the justification,
     * not on the product, so a line repeated in `lines` would make the two aggregates count the
     * same over-commitment twice.
     */
    public function test_a_line_appears_once_however_many_holds_share_it(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);
        $this->hold($f['store']->id, $product, 2, ['holder_id' => 'first']);
        $this->hold($f['store']->id, $product, 3, [
            'holder_id' => 'second',
            'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
        ]);

        $payload = $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH)->json('data');

        $this->assertSame(2, $payload['holds_count']);
        $this->assertCount(1, $payload['lines']);
        $this->assertSame(5, $payload['lines'][0]['held'], 'the line carries the SUM of both holds');
    }

    /**
     * A NAMED PRODUCT PUBLISHES ITS VARIANTS' OWN LINES. A variant sells from
     * `product_variants.stock` and its order lines carry its own `variant_id`, so its figures are a
     * different dimension and do not come to the product's.
     */
    public function test_a_named_products_variants_each_get_their_own_line(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10, 'Mug');
        $small = $this->variant($f['store']->id, $product, 4, 'Small');
        $large = $this->variant($f['store']->id, $product, 6, 'Large');

        /* A SECOND PRODUCT IN THE SAME STORE, WITH A VARIANT OF ITS OWN. Without it a read that had
           lost its `product_id` predicate would return the same three rows and this case would pass
           on a handler that published another product's variant figures under this heading. */
        $neighbour = $this->product($f['store']->id, 99, 'Plate');
        $this->variant($f['store']->id, $neighbour, 99, 'Dinner');

        $payload = $this->bearer($this->tokenFor($f['merchant']))
            ->getJson(self::PATH . '?product_id=' . $product)
            ->json('data');

        $this->assertCount(3, $payload['lines']);
        $this->assertSame(10, $this->lineFor($payload, $product)['recorded']);
        $this->assertSame(4, $this->lineFor($payload, $product, $small)['recorded']);
        $this->assertSame(6, $this->lineFor($payload, $product, $large)['recorded']);
        $this->assertStringContainsString('Small', $this->lineFor($payload, $product, $small)['name']);
    }

    /**
     * A HOLD WHOSE PRODUCT IS GONE IS STILL REPORTED, AND `exists` IS HOW THE APP KNOWS.
     *
     * The ledger joins nothing by design, so deleting a product leaves its holds behind — and the
     * merchant has to be able to see them, because those are promises to named people. The web
     * screen falls back to the line key for the same reason. **The figures then say something that
     * must not be mistaken for a stock reading:** `recorded` 0, `exists` false, and
     * `over_committed` equal to the whole held quantity. That last one is correct and is why
     * `exists` is in the payload at all: an app that printed the sentence without checking `exists`
     * would tell a merchant to receive stock for a product that no longer exists.
     */
    public function test_a_hold_whose_product_was_deleted_is_still_reported(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10, 'Doomed');
        $this->hold($f['store']->id, $product, 4);

        DB::table('products')->where('id', $product)->delete();

        $payload = $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH)->json('data');

        $this->assertSame(1, $payload['holds_count']);
        $this->assertSame($product . ':0', $payload['holds'][0]['name'], 'the line key is the fallback');

        $line = $this->lineFor($payload, $product);

        $this->assertFalse($line['exists']);
        $this->assertFalse($line['tracked']);
        $this->assertSame(0, $line['recorded']);
        $this->assertSame(4, $line['held']);
        $this->assertSame(4, $line['over_committed']);
    }

    /**
     * A HOLD ON A VARIANT GETS ITS OWN LINE, WITH THE VARIANT'S OWN RECORDED FIGURE.
     *
     * The variant dimension is where a holds list goes wrong quietly: a payload that keyed the line
     * on `product_id` alone would print the PRODUCT's stock beside the VARIANT's held units, and
     * both numbers would look plausible. The product's own line must not appear at all here,
     * because nothing is held on it.
     */
    public function test_a_hold_on_a_variant_is_a_line_of_its_own(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 50, 'Shirt');
        $small = $this->variant($f['store']->id, $product, 6, 'Small');

        $this->hold($f['store']->id, $product, 4, ['variant_id' => $small]);

        $payload = $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH)->json('data');

        $this->assertSame(1, $payload['holds_count']);
        $this->assertSame($small, $payload['holds'][0]['variant_id']);
        $this->assertCount(1, $payload['lines'], 'the product itself holds nothing, so it has no line');

        $line = $this->lineFor($payload, $product, $small);

        $this->assertSame(6, $line['recorded'], 'the PRODUCT\'s 50 would also look plausible here');
        $this->assertSame(4, $line['held']);
        $this->assertSame(2, $line['available']);
        $this->assertSame(0, $line['over_committed']);
        $this->assertSame($product . ':' . $small, $line['line_key']);
    }

    /**
     * ARABIC, WITH A POSITIVE ENGLISH PREMISE FIRST — otherwise a locale case passes when the
     * phrase it looks for is simply absent from both languages.
     */
    public function test_the_labels_and_the_sentence_are_served_in_the_merchants_language(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);
        $this->hold($f['store']->id, $product, 5, [
            'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
        ]);
        DB::table('products')->where('id', $product)->update(['product_stock' => 1]);

        $token = $this->tokenFor($f['merchant']);

        $english = $this->bearer($token)->getJson(self::PATH)->json('data');

        $this->assertSame('An order waiting to be fulfilled', $english['holds'][0]['holder_type_label']);
        $this->assertStringContainsString(
            'more units are promised',
            $this->lineFor($english, $product)['over_committed_sentence']
        );

        $arabic = $this->bearer($token)->getJson(self::PATH . '?lang=ar')->json('data');

        $this->assertSame('ar', $arabic['locale']);
        $this->assertSame(
            __('An order waiting to be fulfilled', [], 'ar'),
            $arabic['holds'][0]['holder_type_label']
        );
        $this->assertNotSame(
            $english['holds'][0]['holder_type_label'],
            $arabic['holds'][0]['holder_type_label'],
            'the Arabic label is the English one, so nothing was translated'
        );
        $this->assertNotSame(
            $this->lineFor($english, $product)['over_committed_sentence'],
            $this->lineFor($arabic, $product)['over_committed_sentence']
        );
    }

    /**
     * AND THE PRINCIPAL'S OWN `users.language` IS THE DEFAULT, because a merchant who set the panel
     * to Arabic must not be handed English by an app that sent no `lang`.
     */
    public function test_an_arabic_merchant_needs_no_lang_parameter(): void
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $merchant->language = 'ar';
        $merchant->save();
        $this->grantPermission(User::find($merchant->id), 'Manage Products');

        $product = $this->product($store->id, 10);
        $this->hold($store->id, $product, 2);

        $payload = $this->bearer($this->tokenFor(User::find($merchant->id)))
            ->getJson(self::PATH)
            ->json('data');

        $this->assertSame('ar', $payload['locale']);
        $this->assertSame(
            __('A promise I have made to a customer', [], 'ar'),
            $payload['holds'][0]['holder_type_label']
        );
    }

    // ────────────────────────────────────────────────────────────────── IT IS A READ, AND ONLY ONE

    /**
     * OPENING THE DOOR CHANGES NOTHING. A read door that wrote would be the thing nobody looks for
     * — and `lockForUpdate()` compiles to nothing on SQLite, so a write here would be silent.
     */
    public function test_reading_the_door_writes_nothing(): void
    {
        $f = $this->merchant();
        $product = $this->product($f['store']->id, 10);
        $this->hold($f['store']->id, $product, 4);

        $before = [
            'holds' => DB::table('product_stock_holds')->orderBy('id')->get()->toArray(),
            'products' => DB::table('products')->orderBy('id')->get()->toArray(),
        ];

        $this->bearer($this->tokenFor($f['merchant']))->getJson(self::PATH)->assertStatus(200);

        $this->assertEquals($before['holds'], DB::table('product_stock_holds')->orderBy('id')->get()->toArray());
        $this->assertEquals($before['products'], DB::table('products')->orderBy('id')->get()->toArray());
    }

    /** `limit` IS HONOURED AND BOUNDED, and `lines_truncated` says when the client should ask narrower. */
    public function test_the_limit_is_honoured_and_bounded(): void
    {
        $f = $this->merchant();

        for ($i = 0; $i < 4; $i++) {
            $product = $this->product($f['store']->id, 10);
            $this->hold($f['store']->id, $product, 1);
        }

        $token = $this->tokenFor($f['merchant']);

        $two = $this->bearer($token)->getJson(self::PATH . '?limit=2')->json('data');

        $this->assertSame(2, $two['holds_count']);
        $this->assertCount(2, $two['lines']);
        $this->assertFalse($two['lines_truncated']);

        $all = $this->bearer($token)->getJson(self::PATH . '?limit=1000')->json('data');

        $this->assertSame(4, $all['holds_count'], 'the ceiling must not reduce a real answer');
    }
}
