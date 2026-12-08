<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\SuperAdminSecurityLogController;
use App\Http\Middleware\PlatformOperatorOnly;
use App\Models\Customer;
use App\Services\Observability\SecurityLogReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;

/**
 * `P01-F7` — THE DOOR ON THE OPERATOR'S SECURITY LOG.
 * =================================================================================================
 *
 * What is behind this door is ONE FILE COVERING EVERY TENANT: store ids, gateway references, order
 * ids, refusal reasons, occasionally a stack frame naming a customer. There is no honest per-tenant
 * view of it, so the only safe admitted set is the platform operator — and this file asserts that
 * set in both directions, because a door that refuses everybody is also a door that refuses nobody
 * who matters.
 *
 * THE HANDLER IS CALLED DIRECTLY, and that is the point of this file rather than a detail of it.
 * `CLAUDE.md` records the trap verbatim: **a handler-level check behind an `abort()`ing middleware
 * is INVISIBLE to an HTTP test** — the middleware answers 403 and the handler is never reached, so
 * the route returns 403 whether or not the handler checks anything. `PlanController::planDisable`
 * admitted a `Customer` typed `super admin` behind a gate whose HTTP tests were green (`GAP-307`),
 * twice in one day. So each refusal here is driven two ways: over HTTP with the route gate
 * disabled, AND by invoking `SuperAdminSecurityLogController::index()` on a bare instance.
 *
 * EXACTLY 403 AND NEVER 401. `assertNotSame(200, …)` would not do: a principal that gets past a
 * gate and then breaks the handler answers **500**, which is not a refusal — it means the principal
 * was ADMITTED and the code behind the door happened to break. And 401 is forbidden outright: repo
 * B's `lib/network/network.dart` maps any 401 to a forced logout, so a new 401 on any path is a
 * user-visible regression (standing owner decision).
 *
 * AND ONE OF THESE CASES WAS WRITTEN TWICE, WHICH IS THE FINDING RATHER THAN A TIDY-UP. The
 * typed-`Customer` cases were green with the handler's `instanceof User` clause REMOVED, because
 * the handler names its guard and a `customers` session is null in `auth('web')`. The refusal was
 * the null, not the class. `test_the_class_clause_refuses_a_non_user_principal_inside_the_web_guard`
 * drives the state the clause is really for, and fails without it.
 *
 * THE TRAVERSAL CASE IS HERE AND NOT ONLY IN THE READER'S OWN TEST, because the controller is where
 * the request value is read: `SecurityLogReaderTest` proves the SERVICE treats a file argument as a
 * selector, and this proves the CONTROLLER hands it one rather than a path it built.
 */
class SecurityLogScreenDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/platform/security-log';

    /**
     * PREMISE. The route gate really is what admits this screen, and disabling it really does
     * disable it — otherwise every case below measures a gate that was never there.
     */
    #[Test]
    public function test_premise_the_route_gate_is_real_and_the_operator_is_admitted(): void
    {
        $merchant = $this->makeMerchant();
        $this->makeStore($merchant);

        $this->assertSame(
            403,
            $this->actingAs($merchant)->get(self::URI)->getStatusCode(),
            'PREMISE: the route gate did not refuse a merchant, so this file is measuring nothing.'
        );

        $operator = $this->makePlatformAdmin();
        $response = $this->actingAs($operator)->get(self::URI);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'PREMISE: the platform operator cannot reach the screen, so every refusal below is '
            . 'satisfied by a screen that is broken for everybody.'
        );

        /* AND IT IS THE RIGHT SCREEN. A status code is not a screen: `CLAUDE.md` records that a
           module gate redirecting to the dashboard answers 200, which a status assertion
           photographs as the page. These two strings are only on this view. */
        $response->assertSee('Security log', false);
        $response->assertSee('This is a reader, not an alert', false);
    }

    #[Test]
    public function test_an_anonymous_visitor_is_not_admitted_and_is_not_told_to_log_out(): void
    {
        $response = $this->get(self::URI);

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertNotSame(
            401,
            $response->getStatusCode(),
            'A 401 on any path is a forced logout in the shipped Flutter app. The middleware passes '
            . 'an anonymous caller to $next so `auth` owns the redirect, which is a 302.'
        );
    }

    #[Test]
    public function test_a_merchant_is_refused_by_the_handler_when_the_route_gate_is_gone(): void
    {
        $merchant = $this->makeMerchant();
        $this->makeStore($merchant);

        $response = $this->withoutMiddleware(PlatformOperatorOnly::class)
            ->actingAs($merchant)
            ->get(self::URI);

        $this->assertSame(
            403,
            $response->getStatusCode(),
            'With the route gate removed the handler admitted a merchant to every tenant\'s log '
            . 'lines. A later declaration of this method+URI would remove that gate silently.'
        );
    }

    #[Test]
    public function test_a_customer_carrying_the_operators_type_is_refused_by_the_handler(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $customer = Customer::create([
            'name' => 'Impostor',
            'email' => 'impostor' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('secret-probe'),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'type' => 'super admin',
        ]);

        $this->assertSame(
            'super admin',
            $customer->fresh()->getAttribute('type'),
            'premise: `type` is fillable on Customer and the value persisted. If that stops being '
            . 'true the shape is unreachable — but delete this case on that evidence, not on the '
            . 'assumption.'
        );

        $response = $this->withoutMiddleware(PlatformOperatorOnly::class)
            ->actingAs($customer, 'customers')
            ->get(self::URI);

        $this->assertSame(
            403,
            $response->getStatusCode(),
            'A Customer row typed `super admin` was not refused by the handler. The principal\'s '
            . 'CLASS must be checked before its `type` means anything; a 500 means it got past the '
            . 'check and broke the handler, which is not a refusal.'
        );
    }

    // =============================================================================================
    //  THE HANDLER, CALLED DIRECTLY — the only way to see a check the middleware hides
    // =============================================================================================

    #[Test]
    public function test_the_handler_itself_refuses_a_merchant_and_a_typed_customer_with_no_middleware_anywhere(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $customer = Customer::create([
            'name' => 'Impostor direct',
            'email' => 'impostor' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('secret-probe'),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'type' => 'super admin',
        ]);

        $controller = new SuperAdminSecurityLogController();

        foreach ([[$merchant, 'web', 'a merchant'], [$customer, 'customers', 'a Customer typed super admin']] as [$principal, $guard, $who]) {
            auth()->guard($guard)->setUser($principal);
            auth()->shouldUse($guard);

            $status = null;

            try {
                $controller->index(Request::create(self::URI), new SecurityLogReader());
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $status = $e->getStatusCode();
            }

            $this->assertSame(
                403,
                $status,
                'The handler itself did not refuse ' . $who . '. This is the check no HTTP test can '
                . 'see, because the route gate answers 403 first whether or not this exists.'
            );

            auth()->forgetGuards();
            auth()->shouldUse('web');
        }
    }

    /**
     * THE CLASS CLAUSE, DRIVEN BY THE STATE IT ACTUALLY DEFENDS — and this case exists because the
     * obvious one PASSED FOR THE WRONG REASON. Removing `! $user instanceof User` from the handler
     * left both typed-`Customer` cases above GREEN: the handler names its guard
     * (`auth('web')->user()`), so a `customers` session is NULL there however it is typed, and the
     * refusal was the null rather than the class. That is the fourth way `CLAUDE.md` records a test
     * passing here, found by mutating the clause rather than by reading it.
     *
     * So the clause is driven against the state it is really for: a non-`User` principal IN the
     * `web` guard, which is what a later change to a bare `auth()->user()` — or any new guard whose
     * provider is not `users` — would produce. `Customer` is `Authenticatable`, so the guard takes
     * it, and without the clause `isOperator()` reads `type = 'super admin'` off it and ADMITS:
     * measured, not argued, and it is a disclosure rather than a 500, because nothing further in
     * this handler touches the principal.
     */
    #[Test]
    public function test_the_class_clause_refuses_a_non_user_principal_inside_the_web_guard(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $customer = Customer::create([
            'name' => 'Impostor in the web guard',
            'email' => 'impostor' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('secret-probe'),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'type' => 'super admin',
        ]);

        auth()->guard('web')->setUser($customer);
        auth()->shouldUse('web');

        $this->assertSame(
            'super admin',
            auth('web')->user()->type,
            'premise: the `web` guard is holding a non-User principal typed `super admin`. If that '
            . 'becomes impossible the clause is unreachable — but delete it on that evidence.'
        );

        $status = null;

        try {
            (new SuperAdminSecurityLogController())
                ->index(Request::create(self::URI), new SecurityLogReader());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $status = $e->getStatusCode();
        }

        $this->assertSame(
            403,
            $status,
            'A non-User principal in the `web` guard reached the log reader. `isOperator()` has no '
            . 'class check of its own — it reads `->type` off whatever it is given — so the clause '
            . 'in this handler is the only thing standing between a `type` column and every '
            . "tenant's log lines."
        );

        auth()->forgetGuards();
    }

    #[Test]
    public function test_control_the_handler_itself_admits_the_operator(): void
    {
        /* Without this, every case above is satisfied by a handler that refuses everybody — which
           is the mutation the refusal assertions cannot distinguish from a correct gate. */
        $operator = $this->makePlatformAdmin();

        auth()->guard('web')->setUser($operator);
        auth()->shouldUse('web');

        $view = (new SuperAdminSecurityLogController())
            ->index(Request::create(self::URI), new SecurityLogReader());

        $this->assertSame('superadmin.security_log', $view->name());
        $this->assertIsArray($view->getData()['records']);
    }

    // =============================================================================================
    //  WHAT THE CONTROLLER DOES WITH REQUEST INPUT
    // =============================================================================================

    #[Test]
    public function test_no_request_value_reaches_the_filesystem_as_a_path(): void
    {
        $operator = $this->makePlatformAdmin();

        $directory = storage_path('framework/testing/security-log-door-' . bin2hex(random_bytes(6)));
        mkdir($directory, 0755, true);

        $outside = dirname($directory) . '/security-log-door-secret-' . bin2hex(random_bytes(4)) . '.log';

        try {
            file_put_contents($directory . '/laravel-2026-12-05.log',
                '[2026-12-05 08:00:00] production.WARNING: ADMITTED-LINE-IN-THE-LOG-DIRECTORY' . "\n");
            file_put_contents($outside,
                '[2026-12-05 08:00:00] production.CRITICAL: SECRET-OUTSIDE-THE-LOG-DIRECTORY' . "\n");

            config()->set('logging.default', 'stack');
            config()->set('logging.channels.stack.channels', ['daily']);
            config()->set('logging.channels.daily.path', $directory . '/laravel.log');

            foreach ([
                '../' . basename($outside),
                $outside,
                '/etc/passwd',
                '....//....//etc/passwd',
            ] as $probe) {
                $response = $this->actingAs($operator)->get(self::URI . '?file=' . urlencode($probe));

                $this->assertSame(
                    200,
                    $response->getStatusCode(),
                    'A hostile `file` value must apply no filter, not raise an error that confirms '
                    . 'what exists: probe ' . $probe
                );

                $response->assertDontSee('SECRET-OUTSIDE-THE-LOG-DIRECTORY', false);
            }

            /* BOTH DIRECTIONS. "Nothing was disclosed" is also what a dead screen discloses. */
            $this->actingAs($operator)
                ->get(self::URI . '?file=laravel-2026-12-05.log')
                ->assertSee('ADMITTED-LINE-IN-THE-LOG-DIRECTORY', false);

            /* An unparseable level and an array-valued filter are a 200 with no filter, not a 500:
               `?level[]=x` makes `input('level')` an ARRAY, and `strtolower()` on one is a
               TypeError — the shape `CustomerGridFilterTest` exists for. */
            $this->actingAs($operator)
                ->get(self::URI . '?level[]=warning&q[]=x&file[]=y')
                ->assertStatus(200);

            $this->actingAs($operator)
                ->get(self::URI . '?level=nonsense')
                ->assertStatus(200);
        } finally {
            @unlink($outside);

            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($directory);
        }
    }

    #[Test]
    public function test_the_screen_is_in_the_operators_navigation_and_names_the_route(): void
    {
        /* `OperatorPlatformNavigationTest` computes this requirement from the route table, so it
           would have caught the omission — but it would have caught it in somebody else's file,
           which is the census-breaks-elsewhere shape `CLAUDE.md` records. Asserted here too so the
           slice that adds the screen owns the assertion that it is reachable. */
        $listener = file_get_contents(base_path('app/Listeners/SuperAdminMenuListener.php'));

        $this->assertStringContainsString("'route' => 'platform.security-log.index'", $listener);
        $this->assertStringContainsString("__('Security log')", $listener);

        /* The title is in BOTH catalogues, so the sidebar and the page read the same words in
           Arabic rather than an English key rendering by accident. */
        foreach (['en', 'ar'] as $locale) {
            $catalogue = json_decode(file_get_contents(base_path('resources/lang/' . $locale . '.json')), true);

            $this->assertArrayHasKey('Security log', $catalogue, $locale . '.json');
            $this->assertNotSame('', trim((string) $catalogue['Security log']));
        }

        $arabic = json_decode(file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertNotSame(
            'Security log',
            $arabic['Security log'],
            "The Arabic catalogue carries the English string, so the sidebar would read English on "
            . 'an Arabic page.'
        );
    }
}
