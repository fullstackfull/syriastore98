<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * `P04-P7-01` — THE SIX DECLARED-`UNGATED` ADMIN-API ROUTES, DRIVEN WITH A SHOPPER'S TOKEN AND A
 * DRIVER'S. THE AXIS NO HARNESS HAD SENT THEM.
 *
 * ===============================================================================================
 *  WHY THESE SIX AND WHY THIS AXIS
 * ===============================================================================================
 *
 * `P04-P7-01`'s criterion is *"EVERY order-mutating and money- or PII-bearing admin API route
 * carries a permission check with the operator tested first"*, and its remaining residual is a
 * disposition per declared-`UNGATED` verdict. **These six are the whole of that set**: three in
 * `AdminApiRouteBehaviouralCensus1Test` (`base_url`, `countries`, `get-currency-rates`) and three
 * in `AdminApiRouteBehaviouralCensus3Test` (`changestore`, `currency`, `generatecode`).
 *
 * They are, by definition, the routes on this surface with **no permission limb at all**, so they
 * are exactly where a principal the gate-writers never considered matters most.
 *
 * **AND THE PRINCIPAL THEY HAD NEVER BEEN SENT IS THE ONE `CustomAuth` LETS THROUGH.**
 * `App\Http\Middleware\CustomAuth::handle()` resolves a Sanctum token and logs its owner into the
 * guard matching the **tokenable class** — `Customer` → `customers`, `User` → `web`,
 * `DeliveryBoy` → `deliveryboy`. A shopper's token and a driver's token therefore **PASS**
 * `custom.auth` on a merchant route and reach the handler, while `Auth::user()` (the default `web`
 * guard) is null. CLAUDE.md records a `$request->some_id` fallback behind an empty guard as the
 * single most productive defect class in this codebase — five handlers in S16, twenty-six more in
 * S19 — and `AdminApiUngatedTripleNonMerchantTokenTest` drove that axis on 2026-12-04 for the
 * three OWNER-QUESTION routes. **It does not cover these six**, measured: that file names none of
 * them.
 *
 * ===============================================================================================
 *  WHAT THIS MEASURED, AND IT IS A NEGATIVE RESULT STATED AS ONE
 * ===============================================================================================
 *
 * **No defect was found, and that is the finding.** Each of the six fails closed for a reason this
 * file names and asserts, and the reasons are not the same:
 *
 *   - `changestore` and `currency` ask `Auth::user()` FIRST and answer 401 when it is null, so a
 *     non-`web` token never reaches their store resolution at all. `changestore` is the only
 *     WRITE in the set (`users.current_store`), which is why its row is asserted untouched rather
 *     than only its envelope.
 *   - `generatecode` has no null check of its own and goes straight to
 *     `resolveOwnedStore($request->store_id)` — **the exact shape of the trap** — but that helper
 *     asks `Auth::user()` and returns `null` before it builds any query, so the request-supplied
 *     id is never used. The distinction matters: this route is safe **because of the helper**, so
 *     a future refactor that inlined the lookup would open it, and that is what this case pins.
 *   - `base_url` and `countries` resolve no store and read no tenant data (`countries` serves the
 *     two global `Syria` rows), so admitting a shopper discloses nothing a shopper cannot see.
 *   - `get-currency-rates`' read is deliberately open; its SEEDING write is gated, and the
 *     assertion here is that a non-merchant token seeds nothing.
 *
 * **A NEGATIVE RESULT NEEDS ITS CONTROLS MORE THAN A POSITIVE ONE DOES**, because every assertion
 * below is of the form "the caller left with nothing" and that is also what a broken fixture
 * produces. So: the merchant positive control drives the same URLs and must be admitted; the two
 * token premises assert that each token really authenticates its own guard (otherwise `custom.auth`
 * would be refusing them before the handler and this file would be measuring the middleware); and
 * the 401 shape is asserted for the two routes that answer one, because CLAUDE.md records that the
 * shipped Flutter app **forces a logout on any 401**, so a future change moving one of these
 * refusals onto a path the app calls with a merchant token is a user-visible regression.
 */
class AdminApiUngatedSixNonMerchantTokenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    private Customer $shopper;

    private DeliveryBoy $driver;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $this->store] = $this->makeTenant();

        // The merchant in PRODUCTION shape: registration hands every merchant the single global
        // `admin` role. The positive control is the whole reason the refusals mean anything.
        $this->grantMerchantGlobalRole($this->merchant, ['Manage Products', 'Manage Setting']);
        $this->merchant = User::find($this->merchant->id);

        $this->shopper = Customer::create([
            'name' => 'Probe Shopper',
            'email' => 'probe-shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => Hash::make('Passw0rdProbe1'),
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
            'is_active' => 1,
        ]);

        $this->driver = DeliveryBoy::forceCreate([
            'name' => 'Probe Driver',
            'email' => 'probe-driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => Hash::make('Passw0rdProbe1'),
            'contact' => '0100000099',
            'type' => 'deliveryboy',
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ]);

        // `countries` answers 404 with an empty table, which is a refusal shape indistinguishable
        // from a gate. The row makes its success branch reachable so the verdict is about the gate.
        if (Schema::hasTable('countries')) {
            DB::table('countries')->insert([
                'name' => 'Syria',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * The six, each as the path plus whatever query reaches its handler.
     *
     * `changestore` and `generatecode` are POSTs; the rest are GET-ish (`base_url` is
     * `Route::any`). The verb is part of the route, so it is carried here rather than guessed.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function routes(): array
    {
        return [
            'base_url' => ['get', 'base_url', []],
            'countries' => ['get', 'countries', []],
            'get-currency-rates' => ['get', 'get-currency-rates?store_id=' . $this->store->id, []],
            'currency' => ['post', 'currency', ['store_id' => $this->store->id]],
            'generatecode' => ['post', 'generatecode', ['store_id' => $this->store->id]],
            'changestore' => ['post', 'changestore', ['store_id' => $this->store->id]],
        ];
    }

    private function drive(string $bearer, string $key): \Illuminate\Testing\TestResponse
    {
        [$verb, $path, $payload] = $this->routes()[$key];

        $request = $this->withHeader('Authorization', 'Bearer ' . $bearer);

        return $verb === 'post'
            ? $request->postJson('/api/admin/' . $path, $payload)
            : $request->getJson('/api/admin/' . $path);
    }

    /**
     * PREMISE ONE: each token really authenticates, on its own guard.
     *
     * Without this the refusals below could be `custom.auth` turning the token away before the
     * handler — i.e. this file would be measuring the middleware and claiming to measure the
     * handlers. CLAUDE.md's point is the opposite: these tokens DO get through.
     */
    public function test_premise_both_non_merchant_tokens_really_reach_the_handlers(): void
    {
        $shopperToken = $this->shopper->createToken('shopper-app')->plainTextToken;
        $driverToken = $this->driver->createToken('driver-app')->plainTextToken;

        foreach (['shopper' => $shopperToken, 'driver' => $driverToken] as $who => $token) {
            // `base_url` is the one route in the set that admits anybody authenticated, so a
            // decisive answer there proves the token passed `custom.auth`.
            $response = $this->drive($token, 'base_url');

            $this->assertNotSame(
                401,
                $response->getStatusCode(),
                "the {$who}'s token was refused by custom.auth before reaching any handler, so "
                . 'every refusal in this file would be the middleware\'s and not the handler\'s. '
                . 'CustomAuth dispatches on the TOKENABLE CLASS and must admit this token.'
            );
            $this->assertNotSame(404, $response->getStatusCode(), 'the base_url route must exist');
        }
    }

    /**
     * PREMISE TWO, THE POSITIVE CONTROL: the merchant is admitted to all six.
     *
     * Every assertion below is "the caller left with nothing", which a broken fixture produces as
     * readily as a working guard. On this surface `ApiResponser::error()` answers **HTTP 200** with
     * `{status: 0}`, so a status assertion cannot tell admission from refusal either.
     */
    public function test_premise_the_merchant_is_admitted_to_all_six_routes(): void
    {
        $bearer = $this->merchant->createToken('admin-app')->plainTextToken;

        foreach (array_keys($this->routes()) as $key) {
            $response = $this->drive($bearer, $key);

            $this->assertNotSame(401, $response->getStatusCode(),
                "the owning merchant got a 401 from {$key}, so the refusals below prove nothing — "
                . 'and a 401 on a path the shipped Flutter app calls forces a logout.');

            $body = $response->json();

            $this->assertSame(
                1,
                (int) ($body['status'] ?? 0),
                "the owning merchant was REFUSED by {$key} (status 0), so this route's fixture is "
                . 'broken and its non-merchant cases below are vacuous. Body: '
                . substr((string) $response->getContent(), 0, 300)
            );
        }
    }

    /**
     * THE WRITE IN THE SET. `changestore` is the only one of the six that writes, and what it
     * writes is a tenancy-deciding column: `users.current_store` satisfies every manual tenant
     * filter for its owner (`R4-03` in the handler's own comment).
     *
     * Asserted on the ROW and not on the envelope, through `DB::table()` because `User` is
     * `Cachable` and an Eloquent read would answer from a cache warmed before the drive.
     */
    public function test_neither_non_merchant_token_can_move_any_current_store(): void
    {
        $before = DB::table('users')->pluck('current_store', 'id')->all();

        foreach ([
            'shopper' => $this->shopper->createToken('shopper-app')->plainTextToken,
            'driver' => $this->driver->createToken('driver-app')->plainTextToken,
        ] as $who => $token) {
            $response = $this->drive($token, 'changestore');

            /*
             * 403, NOT 401, AND THIS CASE ASSERTED 401 UNTIL 2026-12-06.
             *
             * Both statuses refuse and neither admits anything, so the effect assertion below is
             * unchanged and is still what this case is FOR. What moved is the status, and the
             * direction it moved in is the one the owner's standing decision requires: the shipped
             * Flutter app force-clears its session on ANY 401, so answering an AUTHORIZATION
             * question with 401 signs a real user out. The principal reaching this limb has passed
             * `custom.auth` -- it IS authenticated; its token simply belongs to another guard by
             * tokenable class, which leaves `auth()->user()` null on `web`. "Authenticated but not
             * permitted" is 403.
             *
             * The handler carries that ruling at `DashboardController::ChangeStore()` and
             * `AdminApiNeverAnswers401ToAnAuthenticatedPrincipalTest` enforces it across the admin
             * API. So this case and that ratchet were in direct contradiction -- one asserting the
             * 401 the other forbids -- and the contradiction is resolved here rather than by
             * weakening either. Keyed on 403 explicitly and not on "not 200", because for this
             * app the difference between the two refusals is user-visible.
             */
            $this->assertSame(
                403,
                $response->getStatusCode(),
                "changestore did not refuse the {$who}'s token with 403. It asks Auth::user() — the "
                . 'default `web` guard — FIRST, and a non-`web` token leaves that null, so the '
                . 'store resolution below it must never be reached. See '
                . 'AdminApiNeverAnswers401ToAnAuthenticatedPrincipalTest for why the refusal is 403 '
                . 'and not 401.'
            );

            $this->assertSame(
                $before,
                DB::table('users')->pluck('current_store', 'id')->all(),
                "A {$who}'S TOKEN MOVED A users.current_store. That column satisfies every manual "
                . 'tenant filter for whoever owns the row, so this is a tenancy bypass and not a '
                . 'preference change.'
            );
        }
    }

    /**
     * `generatecode` IS THE TRAP SHAPE AND IS SAFE BECAUSE OF THE HELPER, WHICH IS WHY IT IS
     * PINNED SEPARATELY.
     *
     * The handler has **no** `Auth::user()` null check of its own: its first statement is
     * `resolveOwnedStore($request->store_id)` — a caller-supplied id, which CLAUDE.md says is not
     * a tenant check on its own. It is safe only because that helper asks `Auth::user()` and
     * returns `null` before building any query. A refactor that inlined the lookup, or a helper
     * that started trusting the id, would open this route and nothing else in the suite would say
     * so.
     */
    public function test_generatecode_refuses_a_non_merchant_token_despite_having_no_null_check(): void
    {
        foreach ([
            'shopper' => $this->shopper->createToken('shopper-app')->plainTextToken,
            'driver' => $this->driver->createToken('driver-app')->plainTextToken,
        ] as $who => $token) {
            $body = $this->drive($token, 'generatecode')->json();

            $this->assertSame(
                0,
                (int) ($body['status'] ?? 1),
                "generatecode served a {$who}'s token. Its only protection is "
                . 'resolveOwnedStore() refusing a null Auth::user() before it uses the '
                . 'request-supplied store_id; if that helper changed, this route is open.'
            );
        }
    }

    /**
     * `currency` IS A SELF-READ AND MUST STAY ONE. Its `UNGATED` verdict in census 3 rests on it
     * reading `$user->current_store` and nothing else, so a non-`web` token has no self to read.
     */
    public function test_currency_refuses_a_non_merchant_token(): void
    {
        foreach ([
            'shopper' => $this->shopper->createToken('shopper-app')->plainTextToken,
            'driver' => $this->driver->createToken('driver-app')->plainTextToken,
        ] as $who => $token) {
            $response = $this->drive($token, 'currency');

            /* 403 rather than 401, for the reason written out at the changestore case above. */
            $this->assertSame(403, $response->getStatusCode(),
                "currency did not refuse the {$who}'s token with 403; it reads the caller's own "
                . 'current_store and a non-`web` token has no caller on that guard. See '
                . 'AdminApiNeverAnswers401ToAnAuthenticatedPrincipalTest for why 403.');

            /*
             * AND THE REFUSAL ITSELF, which this case did not assert at all while it keyed on the
             * status alone. `ApiResponser::error()` answers HTTP 200 with `status: 0` by default,
             * so a future handler that stops setting a status code would still be refusing and
             * this case would have gone red for the wrong reason -- or, worse, a handler that
             * started SERVING this route would answer 200 and the old assertion would have
             * reported a status change rather than a disclosure.
             */
            $this->assertSame(0, (int) ($response->json()['status'] ?? 1),
                "currency SERVED a {$who}'s token. It is an UNGATED self-read, so a principal with "
                . 'no self on the `web` guard must not receive a currency for somebody.');
        }
    }

    /**
     * `get-currency-rates` SEEDS THIRTEEN ROWS ON A GET, AND A NON-MERCHANT TOKEN MUST SEED NONE.
     *
     * Census 1's verdict is "the READ is deliberately open, the WRITE side is gated". That is a
     * statement about an unpermissioned STAFF member; this is the same statement for the two
     * principals it was never made about. Counted on the table, because the envelope is the same
     * either way.
     */
    public function test_no_non_merchant_token_seeds_the_currency_rate_table(): void
    {
        /*
         * ASSERTED, NOT BRANCHED. This was `if (! hasTable()) { $this->fail(...); }`, which is the
         * same guarantee to a reader and a census violation to `GateFCoverageLedgerTest`: that
         * ledger counts the GATE F tables each case ASSERTS, and a branch carrying the check in
         * its condition is invisible to it. The table is declared by
         * `database/migrations/2026_11_02_000700_create_currency_rates_table.php`, so this reads
         * true; it is here because a missing table would make the seeding assertion below pass
         * vacuously against zero rows.
         */
        $this->assertTrue(Schema::hasTable('currency_rates'),
            'currency_rates is absent, so this case cannot measure the seeding write at all and '
            . 'would pass vacuously. GATE F declared the table in '
            . 'database/migrations/2026_11_02_000700_create_currency_rates_table.php.');

        DB::table('currency_rates')->delete();

        foreach ([
            'shopper' => $this->shopper->createToken('shopper-app')->plainTextToken,
            'driver' => $this->driver->createToken('driver-app')->plainTextToken,
        ] as $who => $token) {
            $this->drive($token, 'get-currency-rates');

            $this->assertSame(
                0,
                (int) DB::table('currency_rates')->count(),
                "A {$who}'S TOKEN SEEDED currency_rates through a GET. The read side of this route "
                . 'is deliberately open; the write side is not, and a GET that writes is reachable '
                . 'by anything that can hold a token.'
            );
        }
    }

    /**
     * AND THE TWO THAT GENUINELY ADMIT ANYBODY DISCLOSE NOTHING TENANT-SPECIFIC, which is the
     * disposition itself rather than a refusal.
     *
     * `base_url` and `countries` take no store and no id. `countries` serves the two global `Syria`
     * rows. So "a shopper is admitted" is the correct behaviour for both, and what has to be
     * asserted is that admission costs nothing: no store name, no merchant e-mail, no id of a row
     * belonging to a tenant. Asserted against the fixture's OWN identifying strings, so the case
     * fails if either route ever starts resolving a caller's store.
     */
    public function test_the_two_openly_readable_routes_disclose_nothing_of_any_tenant(): void
    {
        $secrets = [
            (string) $this->store->name,
            (string) $this->merchant->email,
            (string) $this->shopper->email,
            (string) $this->driver->email,
        ];

        foreach ([
            'shopper' => $this->shopper->createToken('shopper-app')->plainTextToken,
            'driver' => $this->driver->createToken('driver-app')->plainTextToken,
            'merchant' => $this->merchant->createToken('admin-app')->plainTextToken,
        ] as $who => $token) {
            foreach (['base_url', 'countries'] as $key) {
                $body = (string) $this->drive($token, $key)->getContent();

                foreach ($secrets as $secret) {
                    if ($secret === '') {
                        continue;
                    }

                    $this->assertStringNotContainsString(
                        $secret,
                        $body,
                        "{$key} disclosed tenant data (\"{$secret}\") to the {$who}. Its UNGATED "
                        . 'verdict rests on it resolving no store and reading no tenant row; if it '
                        . 'now resolves a caller\'s store, it needs a gate rather than a verdict.'
                    );
                }
            }
        }
    }

    /**
     * THE SET ITSELF IS PINNED, so this file cannot silently stop covering the residual it was
     * written for. If a seventh route is declared `UNGATED`, or one of these six is gated and its
     * census case renamed, this case says so and names what to do.
     */
    public function test_the_six_are_still_the_declared_ungated_set(): void
    {
        $census1 = (string) file_get_contents(__DIR__ . '/AdminApiRouteBehaviouralCensus1Test.php');
        $census3 = (string) file_get_contents(__DIR__ . '/AdminApiRouteBehaviouralCensus3Test.php');

        foreach (['base_url', 'countries', 'get_currency_rates'] as $method) {
            $this->assertStringContainsString(
                $method,
                $census1,
                "census 1 no longer names {$method}. If it was GATED, rewrite the case here as a "
                . 'permission case; if it was renamed, follow it. Do not delete the coverage.'
            );
        }

        foreach (['test_UNGATED_changestore', 'test_UNGATED_currency', 'test_UNGATED_generatecode'] as $method) {
            $this->assertStringContainsString(
                $method,
                $census3,
                "census 3 no longer declares {$method}. The same rule applies: a gated route needs "
                . 'its case here rewritten, not removed.'
            );
        }

        $this->assertCount(6, $this->routes(), 'the set this file drives is no longer six routes');
    }
}
