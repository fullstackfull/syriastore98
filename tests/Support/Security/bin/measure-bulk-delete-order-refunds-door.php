#!/usr/bin/env php
<?php

/**
 * `GAP-1229` — WHO MAY BULK-DELETE AN `order_refunds` ROW, AND WHAT DELETING ONE RE-OPENS.
 * =================================================================================================
 *
 * WHY THIS IS A SCRIPT AND NOT A TEST. Every figure below measures the CURRENT, UNCHANGED
 * behaviour, the defect included. A PHPUnit test asserting it would PIN THE DEFECT AS CORRECT, and
 * `.github/known-test-outcomes.json` declares an EMPTY `expected_failures` set which its own README
 * forbids using as a parking spot. Same convention and same reasoning as
 * `measure-foreign-product-cart-read.php`. The remedy is a behaviour change on a shipped surface and
 * is proposed to the owner rather than landed, so nothing here is ratcheted yet.
 *
 * PRECONDITIONS: run from the repository root with the configuration `php artisan test` uses. It
 * migrates a throwaway in-memory SQLite database, creates its own two tenants, and writes nothing
 * outside them.
 *
 *     php tests/Support/Security/bin/measure-bulk-delete-order-refunds-door.php
 *
 * -------------------------------------------------------------------------------------------------
 * THE CLAIM, FROM AN INDEPENDENT REVIEW OF THE REFUND/EXCHANGE GUARD
 *
 * `App\Http\Middleware\BulkDeleteTenantGuard` maps `'order-refunds' => App\Models\OrderRefund`, and
 * its `FINANCIAL_RECORDS` constant holds only `'plan-order'`. So `order-refunds` is in none of
 * `FINANCIAL_RECORDS`, `PLATFORM_GLOBAL` or `PERMISSIONS`: a merchant session may bulk-delete its
 * own refund rows with **no permission check at all**, scoped only to its tenant.
 *
 * That matters because the whole no-double-payment argument rests on `order_refunds` holding one row
 * per order, enforced by a raw `exists()` on `order_id` in
 * `AccountProfileController::order_refund_request()`. Delete the settled row and the creation guard
 * no longer sees it: a new `Processing` row, approve, pay again. `paid_amount` is deliberately
 * preserved by `OrderEntitlementReversal` (`P4-F124`), so the entitlement ceiling has not shrunk
 * either.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE SECTIONS MEASURE
 *
 *   A  the three list memberships, read off the booted class rather than off the source
 *   B  reachability: the route's existence with `add_on_managers` empty and with a row, and the
 *      middleware the module's own group declares
 *   C  the door driven: a merchant holding NO delete permission, its own refund row, and the
 *      cross-tenant control
 *   D  what deleting the row re-opens at the storefront's creation guard
 *
 * Section C composes the guard with the vendored controller directly rather than over HTTP, and that
 * is stated because CLAUDE.md records the opposite error: a handler-level check behind an
 * `abort()`ing middleware is invisible to an HTTP test. Here the middleware is the control under
 * measurement, so it is run explicitly and its answer is read. HTTP reachability for a sibling type
 * is established by `BulkDeleteTestimonialTenancyTest`, which drives `/bulk-delete` through the full
 * stack; section B re-measures the two mechanisms that test documents.
 */

use App\Http\Middleware\BulkDeleteTenantGuard;
use App\Models\AddOnManager;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';

putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';

$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
config(['cache.default' => 'array']);

echo "GAP-1229 — the bulk-delete door over order_refunds\n";
echo str_repeat('=', 82), "\n\n";

Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);

$fail = 0;
$say = static function (string $label, $got, $expected = null) use (&$fail) {
    $ok = $expected === null || $got === $expected;
    if (! $ok) {
        $fail++;
    }
    printf("  %-62s %s%s\n", $label, var_export($got, true), $ok ? '' : '   <== UNEXPECTED');
};

// ───────────────────────────────────────────────────────────── A. THE THREE LIST MEMBERSHIPS

echo "A. WHICH LISTS `order-refunds` IS IN\n\n";

$map = (new ReflectionClass(BulkDeleteTenantGuard::class))->getConstant('MODEL_MAP');

$say('MODEL_MAP has order-refunds', array_key_exists('order-refunds', $map), true);
$say('  and it maps to', $map['order-refunds'] ?? null, \App\Models\OrderRefund::class);
$say('FINANCIAL_RECORDS', BulkDeleteTenantGuard::FINANCIAL_RECORDS, ['plan-order']);
$say('order-refunds in FINANCIAL_RECORDS', in_array('order-refunds', BulkDeleteTenantGuard::FINANCIAL_RECORDS, true), false);
$say('order-refunds in PLATFORM_GLOBAL', in_array('order-refunds', BulkDeleteTenantGuard::PLATFORM_GLOBAL, true), false);
$say('order-refunds in PERMISSIONS', array_key_exists('order-refunds', BulkDeleteTenantGuard::PERMISSIONS), false);
$say('order-refunds in CUSTOMER_KEYED', in_array('order-refunds', BulkDeleteTenantGuard::CUSTOMER_KEYED, true), false);
$say('order_refunds table has store_id', \Illuminate\Support\Facades\Schema::hasColumn('order_refunds', 'store_id'), true);
$say('OrderRefund is in config tenancy.scoped_models', in_array(\App\Models\OrderRefund::class, config('tenancy.scoped_models'), true), true);

echo "\n";

// ───────────────────────────────────────────────────────────── B. REACHABILITY

echo "B. IS THE VENDORED ADDON REACHABLE AT ALL\n\n";

$routeFor = static function (): ?\Illuminate\Routing\Route {
    foreach (Route::getRoutes() as $r) {
        if ($r->uri() === 'bulk-delete' && in_array('POST', $r->methods(), true)) {
            return $r;
        }
    }

    return null;
};

$say('add_on_managers rows at boot', (int) DB::table('add_on_managers')->count(), 0);
$say('POST bulk-delete exists with the table EMPTY', $routeFor() !== null, false);
$say('BulkDelete is in PackageServiceProvider $staticAddons',
    str_contains(file_get_contents($root . '/app/Providers/PackageServiceProvider.php'), "'BulkDelete'"), false);

/* The production loader, exactly as `BulkDeleteTestimonialTenancyTest::enableModule()` drives it.
   `Module::find()` is `Cache::rememberForever`, so the cache is flushed before the row is read --
   CLAUDE.md's trap, met rather than read about. */
AddOnManager::create([
    'module' => 'BulkDelete',
    'name' => 'Bulk Delete',
    'monthly_price' => 0,
    'yearly_price' => 0,
    'is_enable' => 1,
    'package_name' => 'bulk-delete',
]);
Cache::flush();

$provider = new \App\Providers\PackageServiceProvider($app);
$loadAddons = new ReflectionMethod($provider, 'loadAddons');
$loadAddons->setAccessible(true);
$loadAddons->invoke($provider, ['BulkDelete']);

$route = $routeFor();

$say('POST bulk-delete exists WITH an add_on_managers row', $route !== null, true);
$say('  its declared middleware', $route === null ? null : $route->middleware(),
    ['auth', 'web', 'PlanModuleCheck:BulkDelete']);
$say('  the guard is on the resolved stack',
    $route === null ? null : in_array(BulkDeleteTenantGuard::class, Route::gatherRouteMiddleware($route), true), true);

echo "\n";
echo "  So reachability needs TWO rows, not one: `add_on_managers` makes the module LOADABLE and a\n";
echo "  `userActiveModule` row for the owner makes it REACHABLE past `PlanModuleCheck`. Neither is\n";
echo "  a permission. A `-guest`-style reading of `is_enable` is also wrong here: `loadDynamicAddons()`\n";
echo "  plucks modules with no `is_enable` predicate, so a DISABLED row still registers the route.\n\n";

// ───────────────────────────────────────────────────────────── C. THE DOOR DRIVEN

echo "C. A MERCHANT WITH NO DELETE PERMISSION, AND ITS OWN REFUND ROW\n\n";

$tenant = static function (string $label): array {
    $owner = User::factory()->create([
        'type' => 'admin',
        'created_by' => 1,
        'is_active' => 1,
        'email_verified_at' => now(),
    ]);

    $store = Store::create([
        'name' => 'Store ' . $label . '-' . uniqid(),
        'email' => 'g1230-' . $label . '-' . uniqid() . '@example.test',
        'theme_id' => 'stylique',
        'slug' => 'g1230-' . $label . '-' . uniqid(),
        'created_by' => $owner->id,
        'is_active' => 1,
    ]);

    $owner->current_store = $store->id;
    $owner->save();

    $order = new Order();
    $order->store_id = $store->id;
    $order->delivered_status = 1;
    $order->payment_type = 'stripe';
    $order->payment_status = 'Paid';
    $order->final_price = 280;
    $order->product_json = json_encode([]);
    $order->save();

    $refundId = (int) DB::table('order_refunds')->insertGetId([
        'order_id' => $order->id,
        'store_id' => $store->id,
        'refund_status' => 'Refunded',
        'refund_reason' => 'measured',
        'product_refund_id' => json_encode([]),
        'product_refund_price' => '200',
        'refund_amount' => 200,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return [User::find($owner->id), $store, $order, $refundId];
};

[$ownerA, $storeA, $orderA, $refundA] = $tenant('a');
[$ownerB, $storeB, $orderB, $refundB] = $tenant('b');

$say('merchant A holds Delete Support Ticket (a control permission)',
    $ownerA->isAbleTo('Delete Support Ticket'), false);
$say('merchant A holds any refund permission',
    $ownerA->isAbleTo('Manage Order Refund Request'), false);

Auth::login($ownerA);

$request = Request::create('/bulk-delete', 'POST', [
    'type' => 'order-refunds',
    'ids' => [$refundA, $refundB],
]);
$request->setLaravelSession($app['session.store']);

/*
 * THE ROUTE MUST BE BOUND, AND THE FIRST RUN OF THIS SCRIPT PROVED IT THE EXPENSIVE WAY.
 *
 * `BulkDeleteTenantGuard::isBulkDeleteRoute()` asks `$request->route()` and the guard is INERT when
 * it answers null -- which is what a bare `Request::create()` answers. The first run therefore read
 * HTTP 200, `ids` NOT narrowed (`[1, 2]` straight through), store B's row still present, and would
 * have been written up as "the guard does not narrow and only the global scope protects the other
 * tenant". Both halves wrong: the guard was never armed. It was caught because the narrowing was
 * asserted against an EXPECTED value rather than printed -- CLAUDE.md's rule that a measurement with
 * no expectation cannot fail, applied to a measuring instrument rather than to a test.
 */
$request->setRouteResolver(static fn () => $route);

$response = (new BulkDeleteTenantGuard())->handle($request, static function (Request $r) {
    return (new \Workdo\BulkDelete\app\Http\Controllers\BulkDeleteController())->bulkDelete($r);
});

$say('HTTP status', $response->getStatusCode());
/* `ownedIds()` returns STRINGS (`array_map('strval', ...)`), deliberately, so the check asks the
   database the same coercing question the delete will. Compared as strings for that reason. */
$say('ids the guard left for the controller',
    array_map('strval', array_values((array) $request->input('ids'))), [(string) $refundA]);
$say('merchant A own refund row still present', DB::table('order_refunds')->where('id', $refundA)->exists(), false);
$say('merchant B refund row still present (cross-tenant control)',
    DB::table('order_refunds')->where('id', $refundB)->exists(), true);

echo "\n";
echo "  THE TENANCY HALF IS CLOSED, TWICE: the guard replaced `ids` with the caller's own rows, and\n";
echo "  `OrderRefund` is in `scoped_models`, so the vendored `whereIn('id', ...)->delete()` carries a\n";
echo "  `store_id` predicate as well. WHAT IS OPEN IS AUTHORIZATION: no permission was held and the\n";
echo "  row is gone. Every other merchant-data type on this door asks one (`PERMISSIONS`, 26 entries).\n\n";

// ───────────────────────────────────────────────────────────── D. WHAT IT RE-OPENS

echo "D. WHAT THE DELETED ROW RE-OPENS AT THE STOREFRONT'S CREATION GUARD\n\n";

$guardSees = static function ($orderId): bool {
    /* The creation guard's own statement, copied from
       `AccountProfileController::order_refund_request()`: a RAW `exists()`, because `OrderRefund`
       is `Cachable`. */
    return DB::table('order_refunds')->where('order_id', $orderId)->exists();
};

$say('store A: a refund row existed for the order before the delete', true, true);
$say('store A: the creation guard now sees a refund for that order', $guardSees($orderA->id), false);
$say('store B: the control still sees one', $guardSees($orderB->id), true);

$ledger = DB::table('store_order_financials')->where('order_id', $orderA->id)->first();
$say('store A: store_order_financials.paid_amount survives the delete',
    $ledger === null ? 'no ledger row in this fixture' : (string) $ledger->paid_amount);

echo "\n";
echo "  So the one-row-per-order premise is removable by the party the row is evidence against, with\n";
echo "  no permission, and `paid_amount` is deliberately preserved (`P4-F124`) so the entitlement\n";
echo "  ceiling does not shrink with it. That is the money consequence, and it is why this is a\n";
echo "  financial-record question rather than a tenancy one.\n\n";

echo str_repeat('=', 82), "\n";
printf("%d unexpected reading(s).\n", $fail);

exit($fail === 0 ? 0 : 1);
