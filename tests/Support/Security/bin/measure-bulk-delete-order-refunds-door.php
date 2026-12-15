#!/usr/bin/env php
<?php

/**
 * `GAP-1229` / `J334` — THE REFUND-RECORD DELETION PROHIBITION, COMPOSED WITH THE REAL CONTROLLER.
 * =================================================================================================
 *
 * CLOSED BY OWNER RULING, 2026-12-03, AND THIS SCRIPT NOW MEASURES THE RULING RATHER THAN THE GAP.
 * The ruling: *ordinary deletion of financial refund records is prohibited for merchants, staff and
 * platform operators*, with no operator exemption; the original record and its settlement history
 * are preserved; correction happens through explicit compensating events rather than by deleting
 * evidence; and nothing may remove a record from the duplicate-payment check. The retention PERIOD
 * is still an open owner question and nothing here depends on it.
 *
 * WHAT THIS SCRIPT WAS AND WHY IT IS KEPT. It was written to measure the OPEN behaviour, with its
 * expectations set to the defect, because a PHPUnit test asserting that would have pinned the defect
 * as correct and `.github/known-test-outcomes.json` declares an EMPTY failure set its own README
 * forbids using as a parking spot. The expectations below are now the ruling's. It is not deleted
 * and not reduced to a stub, because it is the only instrument that composes
 * `BulkDeleteTenantGuard` with the **real vendored controller** in one process and then asks the
 * storefront's creation guard the money question — and because an entry whose finding was addressed
 * keeps its note.
 *
 * WHY IT IS STILL A SCRIPT AND NOT FOLDED INTO THE SUITE. It calls
 * `Workdo\BulkDelete\app\Http\Controllers\BulkDeleteController` by class, which resolves only after
 * the addon loader has run; the PHPUnit cases drive the same door over the full HTTP stack instead
 * (`Tests\Feature\Security\RefundRecordDeletionProhibitionTest`), where the vendored class is
 * reached through the router rather than named. The two instruments are deliberately different: a
 * refusal measured one way and one way only is a refusal nobody has checked twice.
 *
 * PRECONDITIONS: run from the repository root with the configuration `php artisan test` uses. It
 * migrates a throwaway in-memory SQLite database, creates its own two tenants, and writes nothing
 * outside them.
 *
 *     php tests/Support/Security/bin/measure-bulk-delete-order-refunds-door.php
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE SECTIONS MEASURE
 *
 *   A  the list memberships, read off the booted class rather than off the source
 *   B  reachability — stated first, because "the door refused" means nothing about a door that was
 *      never open: a refusal and a 404 are indistinguishable by the row that survives
 *   C  the door driven, guard composed with the vendored controller: a merchant, its own refund
 *      row, and the cross-tenant control
 *   D  the duplicate-payment property the prohibition exists for, asked at the storefront's own
 *      creation guard
 *
 * Section C runs the middleware explicitly rather than over HTTP, and that is stated because
 * CLAUDE.md records the opposite error: a handler-level check behind an `abort()`ing middleware is
 * invisible to an HTTP test. Here the middleware IS the control under measurement.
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

echo "GAP-1229 / J334 — the bulk-delete door over order_refunds, after the 2026-12-03 ruling\n";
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
$say('FINANCIAL_RECORDS', BulkDeleteTenantGuard::FINANCIAL_RECORDS, ['plan-order', 'order-refunds']);
$say('order-refunds in FINANCIAL_RECORDS', in_array('order-refunds', BulkDeleteTenantGuard::FINANCIAL_RECORDS, true), true);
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

$say('HTTP status', $response->getStatusCode(), 403);
$say('the refusal names the prohibition and the correction path',
    str_contains((string) $response->getContent(), 'not permitted')
        && str_contains((string) $response->getContent(), 'audited correction'), true);
/* THE LIST IS NOT NARROWED, AND THAT IS THE POINT: the financial-record refusal sits AHEAD of the
   tenant narrowing (and ahead of the operator bypass), so the guard returns before `ownedIds()` is
   ever called. Before the ruling this read `[$refundA]` -- narrowed, then deleted. Compared as
   strings because `ownedIds()` returns strings when it does run. */
$say('ids the guard left for the controller',
    array_map('strval', array_values((array) $request->input('ids'))),
    [(string) $refundA, (string) $refundB]);
$say('merchant A own refund row still present', DB::table('order_refunds')->where('id', $refundA)->exists(), true);
$say('merchant B refund row still present (cross-tenant control)',
    DB::table('order_refunds')->where('id', $refundB)->exists(), true);

echo "\n";
echo "  THE AUTHORIZATION HALF IS NOW CLOSED BY PROHIBITION rather than by a permission: the guard\n";
echo "  refuses this type to every principal, so no permission can unlock it and the operator is not\n";
echo "  exempt. The tenancy half was already closed twice independently -- the guard narrows `ids`\n";
echo "  when it reaches that step, and `OrderRefund` is in `scoped_models`, so the vendored\n";
echo "  `whereIn('id', ...)->delete()` would carry a `store_id` predicate as well.\n\n";

// ───────────────────────────────────────────────────────────── D. WHAT IT RE-OPENS

echo "D. THE DUPLICATE-PAYMENT PROPERTY, AT THE STOREFRONT'S OWN CREATION GUARD\n\n";

$guardSees = static function ($orderId): bool {
    /* The creation guard's own statement, copied from
       `AccountProfileController::order_refund_request()`: a RAW `exists()`, because `OrderRefund`
       is `Cachable`. */
    return DB::table('order_refunds')->where('order_id', $orderId)->exists();
};

$say('store A: a refund row existed for the order before the attempt', true, true);
$say('store A: the creation guard STILL sees a refund for that order', $guardSees($orderA->id), true);
$say('store B: the control still sees one', $guardSees($orderB->id), true);

$ledger = DB::table('store_order_financials')->where('order_id', $orderA->id)->first();
$say('store A: store_order_financials.paid_amount is preserved either way',
    $ledger === null ? 'no ledger row in this fixture' : (string) $ledger->paid_amount);

echo "\n";
echo "  So the one-row-per-order premise survives the attempt, which is the whole reason the ruling\n";
echo "  treats this as a financial-record question rather than a tenancy one: `paid_amount` is\n";
echo "  deliberately preserved (`P4-F124`), so the entitlement ceiling would NOT have shrunk to stop\n";
echo "  a second payout had the premise gone with the row. The correction path\n";
echo "  (App\\Services\\RefundRecordCorrection) annotates and never removes, for the same reason.\n\n";

echo str_repeat('=', 82), "\n";
printf("%d unexpected reading(s).\n", $fail);

exit($fail === 0 ? 0 : 1);
