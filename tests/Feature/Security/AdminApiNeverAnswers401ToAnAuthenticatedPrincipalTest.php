<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * OWNER RULING [2026-12-06] — NO ADMIN-API HANDLER ANSWERS 401 TO AN AUTHENTICATED PRINCIPAL.
 * =================================================================================================
 *
 * THE RULE, AND WHY THE STATUS CODE IS THE DEFECT RATHER THAN THE REFUSAL. A request that reaches
 * any handler in the `api/admin` group has passed `custom.auth`, which refuses a missing, unknown,
 * expired or suspended bearer token with its OWN 401 first. So the principal is AUTHENTICATED, and
 * a handler refusing it is giving an AUTHORIZATION answer. 401 is wrong on the facts — and here it
 * is actively harmful: the shipped Flutter admin app maps ANY 401 onto `_handleUnauthorized()`,
 * which clears preferences and forces a re-login, so one stray call made with the wrong principal
 * signed a real user out of the whole app mid-task.
 *
 * `custom.auth` logs a token's owner into the guard matching its TOKENABLE CLASS — `Customer` into
 * `customers`, `DeliveryBoy` into `deliveryboy` — so `auth()->user()`, the DEFAULT `web` guard,
 * stays null for both while the request is fully authenticated. Every converted limb was shaped
 * `if (! auth()->user()) { … 401 }`.
 *
 * **`custom.auth`'s OWN 401 IS CORRECT AND IS PINNED HERE, NOT SWEPT.** A request with no token at
 * all must still get it, and the app's logout on that is the DESIRED outcome for a client whose
 * token is gone. `test_a_request_with_no_token_at_all_is_still_refused_by_the_middleware` is that
 * half, and it is deliberately a separate method with no `withHeader()` call anywhere in it,
 * because `withHeader()` PERSISTS on the TestCase and an earlier principal's token leaking into an
 * "anonymous" request is a false reading this lane has already produced once.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO INSTRUMENTS, BECAUSE EACH HAS A BLIND SPOT THE OTHER COVERS — AND THE LAST SITE NEEDED BOTH
 * -------------------------------------------------------------------------------------------------
 *
 * Measured while this slice was written, and this is the whole argument for the file's shape:
 *
 *   A SOURCE CENSUS over `Api\DashboardController` alone found **20** limbs. A list-based count
 *   written days earlier had said 19 — `currency()`, `dashboard()` and `ChangeStore()` have the
 *   identical shape and had simply been missed.
 *
 *   A BEHAVIOURAL DRIVE of every `api/admin/*` route with an authenticated shopper token found
 *   **23**: three more live in `StoreFinanceController` (the wallet doors), which no census scoped
 *   to the file somebody is looking at can see.
 *
 *   NEITHER FOUND THE 24TH. `Api\DeliveryBoyApiController::refuseUnlessOperatorOwns()` answered 401
 *   to the same principal on FIVE routes the shipped app calls, and it sits BELOW each handler's
 *   `store_id` validator — so a drive that posts no `store_id` reads 400 and never reaches it, and
 *   it is in a third file. The drive below therefore sends a REAL `store_id` on every request, and
 *   the census below is scoped by the ROUTER rather than by a list of files.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THE SCOPE IS DERIVED, SO THE TWENTY-FIFTH CANNOT ARRIVE IN A FILE NOBODY LISTED
 * -------------------------------------------------------------------------------------------------
 *
 * The census does not name files. It reads the booted router, takes every controller that serves an
 * `api/admin/*` route, and scans **every method of that controller** — except methods bound to a
 * route OUTSIDE the admin group. That exception is what keeps `Api\ApiController`'s thirty
 * storefront 401s out of scope (its handlers are `api/{slug}/…` doors; CLAUDE.md records that
 * surface as called by no client in either repository, and it is a separate workstream's question),
 * while PRIVATE HELPERS — which belong to no route at all — stay IN scope. That is not a detail:
 * the 24th site was a private helper, and a scope keyed on route methods would have missed it.
 *
 * KEYED BY `file::method() => count`, NEVER BY LINE. CLAUDE.md's convention, and the count rather
 * than a statement because `logouto()`'s three 401s sit on three lines whose text is the bare
 * token `401` — a statement key would collapse three distinct citations into one and quietly
 * loosen the claim to "this method contains at least one". The count is asserted in BOTH
 * directions, so a NEW 401 inside an already-declared method fails too.
 */
class AdminApiNeverAnswers401ToAnAuthenticatedPrincipalTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    /**
     * Every 401 that may remain inside an admin-API controller, with the reason it is not the
     * defect this file hunts. `file::method() => [count, reason]`.
     *
     * TWO REASONS ONLY, and both were read rather than assumed:
     *
     *   AUTHENTICATION — the branch is about the CREDENTIAL itself, which is what 401 means.
     *   `logouto()` is reached by a client asking to revoke a token and answers 401 for a missing
     *   `Authorization` header, a malformed `id|value` token, and a token whose hash does not
     *   match. None of the three has a principal.
     *
     *   NOT A STATUS CODE AT ALL — `ApiResponser::error($data, $message = 'fail', $code = 200)`
     *   takes the code THIRD, and these sites pass 401 SECOND. The wire is HTTP **200** with
     *   `message: 401`, so the shipped app's `case 401:` never fires. They are left alone
     *   deliberately: correcting the argument position would be a real wire change for the courier
     *   client, which is a separate decision, and pretending they are 401s would be wrong too.
     */
    private const DECLARED = [
        'app/Http/Controllers/Api/DashboardController.php::logouto()' => [
            3,
            'authentication: a missing Authorization header, a malformed token, and a token whose '
            . 'hash does not match. No principal has resolved, which is what 401 is for.',
        ],
        'app/Http/Controllers/Api/DashboardController.php::deliveryHome()' => [
            1,
            '401 passed as error()\'s SECOND argument, so the wire is HTTP 200 with message: 401. '
            . 'Not a status code; correcting the argument position is a courier-client wire change.',
        ],
        'app/Http/Controllers/Api/DashboardController.php::deliveryTransaction()' => [
            1,
            'the same second-argument shape as deliveryHome(); wire 200.',
        ],
        'app/Http/Controllers/DeliveryBoyNotificationController.php::registerDevice()' => [
            1,
            'the same second-argument shape; wire 200. Driver-guard door.',
        ],
        'app/Http/Controllers/DeliveryBoyNotificationController.php::getNotifications()' => [
            1,
            'the same second-argument shape; wire 200.',
        ],
        'app/Http/Controllers/DeliveryBoyNotificationController.php::markAsRead()' => [
            1,
            'the same second-argument shape; wire 200.',
        ],
        'app/Http/Controllers/DeliveryBoyNotificationController.php::markAllAsRead()' => [
            1,
            'the same second-argument shape; wire 200.',
        ],
    ];

    /** The drive is only evidence if it really reached most of the surface. */
    private const ROUTES_FLOOR = 120;

    /*
    |--------------------------------------------------------------------------
    | INSTRUMENT A — the behavioural drive
    |--------------------------------------------------------------------------
    */

    public function test_no_admin_api_route_answers_401_to_an_authenticated_shopper_token(): void
    {
        $this->assertNoRouteAnswers401('customer');
    }

    public function test_no_admin_api_route_answers_401_to_an_authenticated_driver_token(): void
    {
        /*
         * THE SECOND PRINCIPAL IS NOT A DUPLICATE. A `Customer` token takes one branch of
         * `custom.auth` and a `DeliveryBoy` token another, and the driver surface has handlers that
         * refuse a `User` and admit a driver — so a limb that is skipped for one principal can be
         * taken by the other. CLAUDE.md records that driving only one of them proves nothing.
         */
        $this->assertNoRouteAnswers401('driver');
    }

    private function assertNoRouteAnswers401(string $principal): void
    {
        Storage::fake('public');

        $f = $this->fixture();
        $offenders = [];
        $throttled = [];
        $driven = 0;

        foreach ($this->adminRouteCalls() as [$method, $uri]) {
            /* The rate limiter lives in the cache; without this the last fifth of the surface
               answers 429 and is never reached, which reads exactly like a clean sweep. */
            Cache::flush();
            $this->flushHeaders();

            $token = $this->freshToken($f, $principal);
            $query = (str_contains($uri, '?') ? '&' : '?') . 'store_id=' . $f['store']->id;

            try {
                $response = $this->withHeader('Authorization', 'Bearer ' . $token)
                    ->json($method, '/' . $uri . $query, ['store_id' => (string) $f['store']->id]);
                $status = $response->getStatusCode();
            } catch (\Throwable $e) {
                /* An exception is not a 401 and is not this file's question. A handler that throws
                   on a shopper token is somebody else's row; recording it as a pass here would be
                   dishonest, so it is counted as driven and left alone. */
                $driven++;
                continue;
            }

            $driven++;

            if ($status === 429) {
                $throttled[] = $method . ' ' . $uri;
            }

            if ($status === 401) {
                $offenders[] = $method . ' /' . $uri;
            }
        }

        $this->assertGreaterThanOrEqual(self::ROUTES_FLOOR, $driven, sprintf(
            'only %d admin-API calls were driven, below the floor of %d. Either the surface has '
            . 'been split up — in which case lower the floor deliberately — or this drive has '
            . 'stopped seeing its subject, which reads exactly like a clean sweep.',
            $driven,
            self::ROUTES_FLOOR
        ));

        $this->assertSame([], $throttled,
            'these calls were rate-limited rather than answered, so the assertion below never '
            . 'reached their handlers: ' . implode(', ', $throttled));

        $this->assertSame([], $offenders, sprintf(
            "these admin-API routes answered 401 to an AUTHENTICATED %s token. The request passed "
            . "`custom.auth`, so this is an authorization answer wearing an authentication status "
            . "code — and the shipped Flutter app force-clears its session on any 401, so each one "
            . "signs a real user out of the whole app:\n  %s",
            $principal,
            implode("\n  ", $offenders)
        ));
    }

    /**
     * THE HALF THAT MUST NOT MOVE: no token at all is still the middleware's 401.
     *
     * Its own method, with no `withHeader()` call anywhere in it — `withHeader()` writes
     * `$this->defaultHeaders`, which persists for the rest of the test method, and that is exactly
     * how this lane once read 403 as "the anonymous answer" and concluded a change had removed the
     * middleware.
     */
    public function test_a_request_with_no_token_at_all_is_still_refused_by_the_middleware(): void
    {
        foreach ([
            ['GET', 'api/admin/customerlist'],
            ['GET', 'api/admin/Top_orders'],
            ['POST', 'api/admin/updateproduct'],
            ['GET', 'api/admin/deliveryboysIndex'],
            ['GET', 'api/admin/wallet/transactions'],
        ] as [$method, $uri]) {
            $response = $this->json($method, '/' . $uri);

            $this->assertSame(401, $response->getStatusCode(),
                $method . ' /' . $uri . ' no longer answers 401 to a request carrying NO token. '
                . 'That 401 is `custom.auth`\'s and it is correct: narrowing the middleware would '
                . 'be the real regression, because the shipped app\'s logout on it is the desired '
                . 'outcome for a client whose token is gone.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | INSTRUMENT B — the source census, scoped by the router
    |--------------------------------------------------------------------------
    */

    public function test_every_401_left_in_an_admin_api_controller_is_declared_with_a_reason(): void
    {
        $found = $this->censusOfAdminControllers();
        $declared = [];

        foreach (self::DECLARED as $key => [$count, $reason]) {
            $declared[$key] = $count;
            $this->assertNotSame('', trim($reason), $key . ' is declared with no reason');
        }

        ksort($found);
        ksort($declared);

        $this->assertSame($declared, $found, sprintf(
            "the 401 census over the admin API's own controllers disagrees with what is declared.\n"
            . "FOUND:    %s\nDECLARED: %s\n\nAn UNDECLARED site is the defect this file exists for: "
            . "a handler answering 401 to a principal that passed `custom.auth` signs a real user "
            . "out of the shipped app. A DECLARED site that is gone means the declaration is "
            . "vouching for nothing and should be deleted.",
            json_encode($found),
            json_encode($declared)
        ));
    }

    /**
     * THE CENSUS CAN STILL SEE A 401 — a detector that cannot fire is not a detector.
     *
     * Built at run time OUTSIDE the repository rather than written down, so that this very file
     * cannot be what the census is reading, and so that no census that walks `app/` ever scans the
     * fixture.
     */
    public function test_the_census_fires_on_a_401_in_a_method_and_not_on_one_in_a_comment(): void
    {
        $path = sys_get_temp_dir() . '/lane-n-401-fixture-' . getmypid() . '.php';

        file_put_contents($path, "<?php\nclass F {\n"
            . "    public function withOne() {\n        return response()->json([], 401);\n    }\n"
            . "    public function onlyProse() {\n        /* a comment about a 401 answer */\n"
            . "        return response()->json([], 403);\n    }\n}\n");

        try {
            $sites = $this->sitesIn($path);

            $this->assertSame([$path . '::withOne()' => 1], $sites,
                'the detector either missed a real 401 in a method body or counted one that exists '
                . 'only in a comment — the census failure CLAUDE.md records eight times over');
        } finally {
            @unlink($path);
        }
    }

    /** The controllers the router really binds to `api/admin/*`, so no file is named by hand. */
    public function test_the_census_scope_comes_from_the_router_and_is_not_empty(): void
    {
        $scope = $this->adminControllerScope();

        $this->assertNotEmpty($scope);

        foreach (['Api/DashboardController.php', 'StoreFinanceController.php',
            'Api/DeliveryBoyApiController.php'] as $expected) {
            $this->assertTrue(
                (bool) array_filter(array_keys($scope), fn ($file) => str_ends_with($file, $expected)),
                $expected . ' is no longer in the router-derived scope. All three held a converted '
                . 'site, so losing one would make this census silently narrower.'
            );
        }

        /* AND THE STOREFRONT'S OWN HANDLERS ARE OUT, for the reason the class docblock gives. */
        $apiController = 'app/Http/Controllers/Api/ApiController.php';
        if (isset($scope[$apiController])) {
            $this->assertNotContains('place_order', $scope[$apiController],
                '`ApiController::place_order()` is a storefront door bound to `api/{slug}/…`; if it '
                . 'is in scope then thirty storefront 401s are, and this census has quietly become '
                . 'a different one');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The machinery
    |--------------------------------------------------------------------------
    */

    /** @return list<array{0: string, 1: string}> every admin route as [method, uri] */
    private function adminRouteCalls(): array
    {
        $calls = [];

        foreach (RouteFacade::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/admin/')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                /* A route parameter gets a plausible id; the question is the status code, and a
                   handler that cannot find row 1 still must not answer 401. */
                $calls[] = [$method, (string) preg_replace('/\{[^}]+\}/', '1', $route->uri())];
            }
        }

        return $calls;
    }

    /**
     * Methods IN SCOPE per controller file: every method of a controller that serves an admin
     * route, minus the methods bound to routes outside the admin group.
     *
     * @return array<string, list<string>> file => the method names NOT in scope are removed
     */
    private function adminControllerScope(): array
    {
        $adminMethods = [];
        $otherMethods = [];

        foreach (RouteFacade::getRoutes() as $route) {
            $action = $route->getActionName();

            if (! str_contains($action, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $action, 2);
            $file = $this->fileOf($class);

            if ($file === null) {
                continue;
            }

            if (str_starts_with($route->uri(), 'api/admin/')) {
                $adminMethods[$file][$method] = true;
            } else {
                $otherMethods[$file][$method] = true;
            }
        }

        $scope = [];

        foreach (array_keys($adminMethods) as $file) {
            $names = [];

            foreach ($this->methodsIn($file) as $method) {
                if (isset($otherMethods[$file][$method['name']])
                    && ! isset($adminMethods[$file][$method['name']])) {
                    continue;
                }

                $names[] = $method['name'];
            }

            $scope[$file] = $names;
        }

        return $scope;
    }

    /** @return array<string, int> `file::method()` => the number of 401 sites in its CODE */
    private function censusOfAdminControllers(): array
    {
        $found = [];

        foreach ($this->adminControllerScope() as $file => $methods) {
            foreach ($this->sitesIn($file) as $key => $count) {
                $method = (string) preg_replace('/^.*::|\(\)$/', '', $key);

                if (! in_array($method, $methods, true)) {
                    continue;
                }

                $found[$key] = $count;
            }
        }

        return $found;
    }

    /**
     * Every 401 in a file's CODE, counted per enclosing method.
     *
     * COMMENTS ARE STRIPPED WITH THE TOKENIZER, because `Api\DashboardController` carries roughly
     * forty comment lines discussing the force-logout rule, several quoting the historic defective
     * condition verbatim. A census that read them would be measuring the explanation of the fix.
     *
     * @return array<string, int>
     */
    private function sitesIn(string $file): array
    {
        $lines = explode("\n", $this->sourceWithoutComments($file));
        $counts = [];

        foreach ($lines as $index => $line) {
            if (preg_match('/\b401\b/', $line) !== 1) {
                continue;
            }

            $method = $this->enclosingMethodAt($file, $index + 1);
            $key = $file . '::' . ($method === null ? '(file scope)' : $method . '()');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    /** A class's repository-relative file, or null when it is not first-party `app/` code. */
    private function fileOf(string $class): ?string
    {
        if (! str_starts_with($class, 'App\\')) {
            return null;
        }

        $relative = 'app/' . str_replace('\\', '/', substr($class, strlen('App\\'))) . '.php';

        return is_file($this->repositoryRoot() . '/' . $relative) ? $relative : null;
    }

    /* ------------------------------------------------------------------ fixtures */

    /** @return array{merchant: User, store: Store, customer: int, driver: int} */
    private function fixture(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $customer = DB::table('customers')->insertGetId([
            'first_name' => 'Ruling', 'last_name' => 'Shopper',
            'email' => 'ruling-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver',
            'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            /* `delivery_boys.created_by` is NOT NULL with no model default. */
            'created_by' => $store->created_by,
        ]);

        return [
            'merchant' => User::findOrFail($merchant->id),
            'store' => $store,
            'customer' => (int) $customer,
            'driver' => (int) $driver->id,
        ];
    }

    /**
     * A FRESH TOKEN PER CALL, and it is not belt-and-braces.
     *
     * `api/admin/adminlogin` is one of the routes driven, and `login()` ends with
     * `$user->tokens()->delete()`. A probe that minted one token up front read 401 for the whole
     * surface after that route was reached — i.e. it measured its own dead token and would have
     * reported 131 offenders.
     */
    private function freshToken(array $f, string $principal): string
    {
        if ($principal === 'driver') {
            return DeliveryBoy::withoutGlobalScopes()->findOrFail($f['driver'])
                ->createToken('ruling')->plainTextToken;
        }

        /* `Customer` IS in `scoped_models` and really filters, so a plain find() would answer
           against whichever tenant happens to be resolved rather than against the table. */
        return Customer::withoutGlobalScopes()->findOrFail($f['customer'])
            ->createToken('ruling')->plainTextToken;
    }
}
