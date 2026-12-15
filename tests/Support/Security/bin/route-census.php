<?php

/**
 * P1-SEC-04 -- the resolved route table WITH EVERY MODULE LOADED, as JSON on stdout.
 *
 * Why a separate process: the test suite is structurally blind to module routes (no WorkDo module loads unless a test inserts an
 * add_on_managers row), and loading modules in-process pollutes the process-global Composer ClassLoader for every later test
 * (PackageServiceProvider::loadAddons adds PSR-4 prefixes; ResidualTenancyExposureTest's count moved from 23 to 21 once). This script
 * boots its own application on an in-memory SQLite database, migrates the host schema, loads all modules through the production loader
 * and prints one row per route+verb. tests/Feature/Security/RouteCensusGateTest runs it and judges the rows.
 *
 * Preconditions (stated, not assumed): `php` with pdo_sqlite, AND `storage/installed`.
 *
 * THE SECOND ONE WAS NOT STATED AND COSTS A DIAGNOSIS EVERY TIME. Three Auth controllers guard their constructors with the WorkDo
 * installer check -- `if (!file_exists(storage_path() . "/installed")) { header('location:install'); die; }` -- and
 * `Router::gatherRouteMiddleware()` INSTANTIATES a route's controller to collect its middleware. So on the `register` route this script
 * used to stop dead mid-loop and print NOTHING, with exit code 0: the same silent-success failure `tests/bootstrap.php` LAYER 0b records
 * for the suite, which is why the suite creates the marker and a standalone run of this script does not have one. `storage/` is
 * gitignored, so a fresh worktree or container has no marker and the only symptom was an empty stdout, which reads as a JSON-encoding
 * problem. It now refuses with a message naming the real cause.
 *
 *   php tests/Support/Security/bin/route-census.php > census.json
 *
 * Row: method, uri, action, module (null for a host route -- derived from the ACTION namespace, so a route whose handler is a CLOSURE
 * reads as a host route), action_file (where a closure handler is DEFINED, relative to the repository root; null for every other
 * handler, and the only way to tell which module declared a closure route), action_exists (whether the controller method exists -- null
 * for a closure or for a class that declares its own __call; derived above the loop), middleware (class names / aliases as resolved),
 * authenticated (a route-level authentication middleware is present), name.
 */

$root = dirname(__DIR__, 4);

/*
 * REFUSE RATHER THAN DIE SILENTLY. Without this marker `gatherRouteMiddleware()` reaches an Auth controller's constructor, which calls
 * `die`, and this script exits 0 having printed nothing -- indistinguishable from a JSON-encoding failure, and measured costing a
 * diagnosis in a fresh worktree. The suite's own bootstrap creates the marker (tests/bootstrap.php LAYER 0b), so a run under PHPUnit
 * always has one; this is the standalone path. It is NOT created here: creating a file the production code reads as "this installation is
 * complete" is the suite's documented, test-only decision, not an evidence script's to take.
 */
if (! file_exists($root . '/storage/installed')) {
    fwrite(STDERR, "REFUSED: storage/installed is absent.\n"
        . "Three Auth controllers `die` in their constructors without it, and gatherRouteMiddleware() instantiates a route's\n"
        . "controller -- so this script would stop mid-table and print nothing with exit code 0. Run the suite once (its\n"
        . "bootstrap creates the marker, see tests/bootstrap.php LAYER 0b) or `touch storage/installed`.\n");
    exit(2);
}

foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    fwrite(STDERR, "REFUSED: this script only runs against sqlite :memory:.\n");
    exit(2);
}

Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);

$modules = array_map('basename', glob($root . '/packages/workdo/*', GLOB_ONLYDIR));
sort($modules);

$provider = new App\Providers\PackageServiceProvider($app);
$loadAddons = new ReflectionMethod($provider, 'loadAddons');
$loadAddons->setAccessible(true);

$failed = [];

foreach ($modules as $module) {
    try {
        $loadAddons->invoke($provider, [$module]);
    } catch (Throwable $e) {
        $failed[] = $module . ': ' . substr($e->getMessage(), 0, 120);
    }
}

$authMiddleware = static function (string $name): bool {
    return in_array($name, ['auth', 'custom.auth'], true)
        || str_starts_with($name, 'auth:')
        || $name === Illuminate\Auth\Middleware\Authenticate::class
        || str_starts_with($name, Illuminate\Auth\Middleware\Authenticate::class . ':')
        || str_ends_with($name, '\\CustomAuth')
        || str_ends_with($name, '\\EnsureCustomerAuthenticated');
};

/*
 * DOES THE ROUTE'S CONTROLLER METHOD EXIST? `GAP-268`.
 *
 * A NEW FIELD rather than a change to any existing one, for the reason `action_file` above states: every current consumer's figures stay
 * where they are and the one gate that needs this reads it (`Tests\Feature\Security\RouteCensusGateTest`).
 *
 * WHY IT IS COMPUTED HERE AND NOWHERE ELSE. `tests/Unit/Routing/EveryRouteActionExistsTest` asks this question of the HOST table and says so
 * in its own docblock: the 69 dynamically-loaded WorkDo modules are not in a test run's route table, and loading them in-process pollutes the
 * process-global Composer ClassLoader for every later test. This process HAS loaded all 70 through the production loader, so it is the only
 * place where `method_exists()` can be asked about a module controller at all. Asking it here keeps ONE census of the route table rather than
 * two, which is the hazard CLAUDE.md §3 records.
 *
 * THE PREDICATE IS `EveryRouteActionExistsTest`'S, DELIBERATELY UNCHANGED, INCLUDING ITS CORRECTION. `__call` is examined by who DECLARES it,
 * never by `method_exists($class, '__call')`: `Illuminate\Routing\Controller` declares one, EVERY controller inherits it, and the first
 * version of that test skipped all 1,500 routes on exactly that reading -- green, including on the route it was written for. Laravel's base
 * `__call()` exists precisely to THROW `BadMethodCallException` on a missing controller method, so inheriting it is the opposite of
 * "answers anything". A class with its OWN handler is genuinely unanswerable from here and reads `null`.
 *
 * true  = the method exists.  false = the class or the method does not (an HTTP 500 for any request that reaches it).
 * null  = not applicable: a closure handler, or a class that declares its own `__call`.
 */
$actionExists = static function (string $action): ?bool {
    if ($action === 'Closure' || ! str_contains($action, '@')) {
        return null;
    }

    [$class, $method] = explode('@', $action, 2);

    if (! class_exists($class)) {
        return false;
    }

    if (method_exists($class, '__call')
        && (new ReflectionMethod($class, '__call'))->getDeclaringClass()->getName() !== Illuminate\Routing\Controller::class) {
        return null;
    }

    return method_exists($class, $method);
};

$rows = [];

foreach (Illuminate\Support\Facades\Route::getRoutes() as $route) {
    $middleware = array_map(
        static fn ($m) => is_string($m) ? $m : (is_object($m) ? get_class($m) : 'closure'),
        app('router')->gatherRouteMiddleware($route)
    );
    $action = $route->getActionName();
    $module = preg_match('/^Workdo\\\\([A-Za-z0-9_]+)\\\\/', $action, $m) === 1 ? $m[1] : null;

    /*
     * WHERE A CLOSURE HANDLER IS DEFINED. `$module` above is read off the action's NAMESPACE, and a closure's action name is the bare
     * string `Closure` -- so a route a MODULE declares with a closure reads here as a host route. 67 vendored modules declare exactly
     * one each, in `src/routes/api.php`, all authenticated, and they were therefore in no census's module set at all. This is the only
     * fact that says which file declared one, and it is a NEW FIELD rather than a change to `$module`: every existing consumer's
     * figures stay where they are, and the inventory that needs it reads it (`VendoredMarketingRouteInventory::closureRoutes()`).
     */
    $actionFile = null;

    if ($action === 'Closure') {
        $uses = $route->getAction('uses');

        if ($uses instanceof Closure) {
            $file = (new ReflectionFunction($uses))->getFileName();
            $actionFile = is_string($file) ? ltrim(str_replace($root, '', $file), '/') : null;
        }
    }

    foreach ($route->methods() as $method) {
        if ($method === 'HEAD') {
            continue;
        }

        $rows[] = [
            'method' => $method,
            'uri' => $route->uri(),
            'action' => $action,
            'action_file' => $actionFile,
            'action_exists' => $actionExists($action),
            'module' => $module,
            'name' => $route->getName(),
            'authenticated' => count(array_filter($middleware, $authMiddleware)) > 0,
            'middleware' => $middleware,
        ];
    }
}

usort($rows, static fn ($a, $b) => [$a['uri'], $a['method'], $a['action']] <=> [$b['uri'], $b['method'], $b['action']]);

echo json_encode(['modules' => count($modules), 'load_failures' => $failed, 'routes' => $rows], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
