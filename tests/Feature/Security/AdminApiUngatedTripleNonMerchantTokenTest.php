<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

/**
 * `P04-P7-01` — THE THREE DECLARED-`UNGATED` ROUTES, DRIVEN WITH THE TWO PRINCIPALS NO HARNESS
 * HAD EVER SENT THEM.
 * =================================================================================================
 *
 * `AdminApiRouteBehaviouralCensus2Test` records `productdropdown`, `getActivePaymentMethods` and
 * `indexAllPlan` as `UNGATED` with `TENANT_REFUSED`, and dispositions them as an owner question
 * rather than an engineering one. That verdict rests on a THREE-principal drive: an unpermissioned
 * staff member of the owning store, the store's own owner, and a merchant of another tenant — all
 * three of them `User` rows on the `web` guard.
 *
 * **THE PRINCIPAL THAT DECIDES WHETHER AN `UNGATED` ROUTE IS SAFE TO LEAVE UNGATED IS A PRINCIPAL
 * THAT IS NOT A MERCHANT AT ALL.** `CustomAuth::handle()` resolves a Sanctum token and logs its
 * owner into whichever guard matches the TOKENABLE CLASS — `Customer` into `customers`,
 * `DeliveryBoy` into `deliveryboy`, `User` into `web` — so a shopper's token and a driver's token
 * both PASS `custom.auth` on these merchant routes and reach the handler. CLAUDE.md records that
 * shape as the single most productive defect class in this codebase (five handlers in S16, then
 * twenty-six more in S19): a handler that falls back to `$request->store_id` when its own guard is
 * empty takes the attacker-controlled branch for exactly these two tokens.
 *
 * All three of these handlers resolve their store through the `web` guard — `ProductDropdown` via
 * `resolveOwnedStore()`, which reads `\Auth::user()`, and the other two by testing
 * `auth()->user()` / `Auth::user()` first — so the expected answer is a refusal. **That is a
 * claim, and nothing asserted it.** A single `$request->store_id` fallback added to any of the
 * three would hand a shopper of store A the gateway configuration or the SaaS plan of store B, and
 * every existing case on this surface would stay green, because none of them sends a token that is
 * not a `User`.
 *
 * WHAT THIS FILE IS NOT. It is not a census and it adds no verdict: the three rows stay `UNGATED`
 * in census 2, which is the measurement of the WITHIN-tenant axis and is unchanged by anything
 * here. This file closes the cross-principal axis for the three routes whose disposition is the
 * open half of `P04-P7-01`.
 *
 * THREE TRAPS THIS FILE HAD TO AVOID, ALL OF THEM CLAUDE.md's
 * ----------------------------------------------------------
 *  1. `ApiResponser::error()` ANSWERS HTTP 200. `ProductDropdown` refuses through it, so
 *     `assertStatus(200)` would read the refusal as an admission. Every assertion here is keyed on
 *     the REASON — the refusal message, and the absence of the payload key — never on the status.
 *  2. A REFUSAL AND A MISSING ROW LOOK IDENTICAL. `ProductDropdown` answers `Store not found!` for
 *     a guardless caller AND for a store id that names no row, so a case that only asserted that
 *     message would pass against a fixture with no store at all. Each case therefore asserts the
 *     POSITIVE CONTROL in the same breath: the very same store id, driven with the owner's token,
 *     returns the payload. Without that pairing "nobody got in" cannot be told from "there was
 *     nothing to get in to".
 *  3. THE HANDLER, NOT ONLY THE ROUTE (`GAP-307`). These three routes carry `custom.auth` and
 *     `AdminApiLog`, neither of which `abort()`s a valid token, so the HTTP drive does reach the
 *     handler — but that is a property of today's middleware list, not of the handler. The final
 *     case calls `ProductDropdown()` directly with a `Customer` logged into the `customers` guard,
 *     so the refusal is proved to be the handler's own.
 */
class AdminApiUngatedTripleNonMerchantTokenTest extends SecurityTestCase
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

        // The merchant in PRODUCTION shape. Registration hands every merchant the single global
        // `admin` role, and the positive controls below are the whole reason the refusals mean
        // anything, so the owner must really be admitted.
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

        // A category, so `productdropdown` has something to disclose. Without it the handler's
        // success branch is unreachable and the positive control below could not pass.
        \App\Models\Category::create([
            'name' => 'Probe Category',
            'slug' => 'probe-category-' . $this->uniqueFixtureRef(),
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ]);
    }

    /** @return array<string, string> route key => the query string that reaches the handler */
    private function routes(): array
    {
        return [
            'productdropdown' => 'productdropdown?store_id=' . $this->store->id,
            'getActivePaymentMethods' => 'getActivePaymentMethods?store_id=' . $this->store->id,
            'indexAllPlan' => 'indexAllPlan?store_id=' . $this->store->id,
        ];
    }

    private function drive(string $bearer, string $path): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer ' . $bearer)
            ->getJson('/api/admin/' . $path);
    }

    /**
     * The payload key each route hands an admitted caller. Absence of the key is the refusal
     * signal that survives `error()`'s HTTP 200; presence is the admission signal.
     *
     * @return array<string, callable(array): bool>
     */
    private function discloses(): array
    {
        return [
            // `success(['category' => [...]])` — the store's taxonomy.
            'productdropdown' => static fn (array $body): bool => isset($body['data']['category']),
            // Which gateways the store has switched on.
            'getActivePaymentMethods' => static fn (array $body): bool
                => isset($body['data']['active_methods']),
            // The merchant's SaaS plan, its limits and its expiry.
            'indexAllPlan' => static fn (array $body): bool => array_key_exists('store_id', $body['data'] ?? []),
        ];
    }

    /**
     * THE POSITIVE CONTROL, AND IT IS NOT OPTIONAL. Every refusal case below asserts that a
     * payload did NOT arrive. On a surface where `error()` answers HTTP 200 and "store not found"
     * is the same sentence for a guardless caller and for a store that does not exist, that
     * assertion passes against a broken fixture just as readily as against a working gate. This
     * case proves the same three URLs, with the same store id, really do disclose.
     */
    public function test_the_owner_is_admitted_to_all_three_routes_so_the_refusals_below_mean_something(): void
    {
        $bearer = $this->merchant->createToken('admin-app')->plainTextToken;

        foreach ($this->routes() as $key => $path) {
            $body = $this->drive($bearer, $path)->json();

            $this->assertTrue(
                $this->discloses()[$key]($body ?? []),
                sprintf(
                    'PREMISE: the store\'s own owner was not served `%s`, so every refusal in this '
                    . 'file is measuring a broken fixture rather than a control. Body: %s',
                    $key,
                    mb_substr((string) json_encode($body), 0, 240)
                )
            );
        }
    }

    /**
     * A SHOPPER'S TOKEN REACHES THESE ROUTES AND MUST LEAVE WITH NOTHING.
     *
     * `Customer` is the tokenable class the storefront mints, and `custom.auth` admits it — it
     * logs the shopper into the `customers` guard and calls `$next($request)`, so the 401 that
     * refuses a missing token does not fire here. What stops the shopper is each handler reading
     * the `web` guard, which the shopper is not on.
     */
    public function test_a_shoppers_token_is_refused_by_all_three_routes(): void
    {
        $bearer = $this->shopper->createToken('storefront')->plainTextToken;

        foreach ($this->routes() as $key => $path) {
            $body = $this->drive($bearer, $path)->json();

            $this->assertFalse(
                $this->discloses()[$key]($body ?? []),
                sprintf(
                    'A SHOPPER\'S TOKEN WAS SERVED `%s`. `custom.auth` logs a `Customer` into the '
                    . '`customers` guard and lets the request through, so the only thing between a '
                    . 'shopper and this merchant payload is the handler reading the `web` guard. If '
                    . 'this fails, the handler has acquired a `$request->store_id` fallback and a '
                    . 'shopper of any store can read this one. Body: %s',
                    $key,
                    mb_substr((string) json_encode($body), 0, 240)
                )
            );
        }
    }

    /**
     * AND A DRIVER'S TOKEN, FOR THE SAME REASON AND BY A DIFFERENT GUARD. CLAUDE.md: "A
     * customer-token probe cannot test the trap" — the two tokenable classes land on two different
     * guards, and a handler can be wrong about one and right about the other.
     */
    public function test_a_drivers_token_is_refused_by_all_three_routes(): void
    {
        $bearer = $this->driver->createToken('driver-app')->plainTextToken;

        foreach ($this->routes() as $key => $path) {
            $body = $this->drive($bearer, $path)->json();

            $this->assertFalse(
                $this->discloses()[$key]($body ?? []),
                sprintf(
                    'A DRIVER\'S TOKEN WAS SERVED `%s`. `custom.auth` logs a `DeliveryBoy` into the '
                    . '`deliveryboy` guard and lets the request through. Body: %s',
                    $key,
                    mb_substr((string) json_encode($body), 0, 240)
                )
            );
        }
    }

    /**
     * THE REFUSAL IS THE HANDLER'S OWN, NOT THE ROUTE'S (`GAP-307`).
     *
     * CLAUDE.md: a handler-level check behind an `abort()`ing middleware is invisible to an HTTP
     * test, because the middleware answers and the handler never runs. These three routes carry
     * only `custom.auth` and `AdminApiLog`, and `custom.auth` passes a valid shopper token — so
     * the cases above do reach the handler today. They would stop reaching it the moment a
     * middleware were added, and would then keep passing while proving nothing.
     *
     * `ProductDropdown` is the one driven directly because it is the only one of the three whose
     * refusal is NOT an explicit guard test: it has no `if (! auth()->user())` line at all and
     * refuses only as a consequence of `resolveOwnedStore()` returning null. That makes it the
     * handler whose refusal is most easily lost to a well-meaning edit.
     */
    public function test_productdropdown_refuses_a_shopper_when_called_directly(): void
    {
        auth('customers')->login($this->shopper);

        $this->assertNotNull(auth('customers')->user(),
            'PREMISE: the shopper is not on the `customers` guard, so this case is not driving the '
            . 'handler with the principal it claims to.');
        $this->assertNull(\Auth::user(),
            'PREMISE: the `web` guard is occupied, so a refusal here would say nothing about a '
            . 'shopper-only session.');

        $request = \Illuminate\Http\Request::create(
            '/api/admin/productdropdown',
            'GET',
            ['store_id' => $this->store->id]
        );

        $response = (new \App\Http\Controllers\Api\DashboardController)->ProductDropdown($request);
        $body = json_decode((string) $response->getContent(), true);

        $this->assertFalse(
            isset($body['data']['category']),
            'ProductDropdown() served the store\'s taxonomy to a caller holding only a `customers` '
            . 'session. Called directly, so this is the handler\'s own decision and not a '
            . 'middleware\'s. Body: ' . mb_substr((string) json_encode($body), 0, 240)
        );

        $this->assertSame(
            0,
            $body['status'] ?? null,
            'the handler answered a SUCCESS envelope to a shopper. Keyed on the envelope rather '
            . 'than the HTTP status because `ApiResponser::error()` answers 200.'
        );
    }
}
