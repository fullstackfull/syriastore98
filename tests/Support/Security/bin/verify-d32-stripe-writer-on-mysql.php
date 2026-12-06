<?php

/**
 * D-32 — PROVE THE API STRIPE WRITER'S PRESERVE-ON-EMPTY AGAINST A REAL MySQL SERVER.
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. `Api\DashboardController::StripePayment()` persists
 * with `insert ... ON DUPLICATE KEY UPDATE` -- MySQL syntax. On the Feature suite's SQLite that
 * statement THROWS after the permission gate, so the suite cannot exercise the persistence at all
 * (`AdminApiSettingsSecretsTest`'s own note records this). A test that needs MySQL would have to
 * SKIP where there is none, and `.github/known-test-outcomes.json` declares the exact skip set, so
 * a conditionally-skipped test would turn the known-outcome gate red. Evidence that must run
 * outside the suite lives in a bin/ script that states its own preconditions -- the convention set
 * by verify-sec13-migration-on-mysql.php.
 *
 * The READ half is proved IN the suite (`D32StripeSecretApiMaskTest`); a GET persists nothing, so
 * SQLite exercises it fully. This script is the WRITER half, the one that pairs with masking:
 * masking the read means a client re-saving without retyping the secret posts an empty box, and the
 * old line `$post['stripe_secret'] = !empty($request->stripe_secret) ? ... : ''` would then BLANK a
 * live key. Both halves had to change together; this proves the writer half end to end on the
 * engine production runs.
 *
 * WHAT IT ESTABLISHES, by driving the REAL route through the REAL middleware stack:
 *   1. a save on an ENABLED gateway whose masked secret box is EMPTY keeps the stored secret
 *      (the data-loss case), while a public field posted in the SAME request DOES change
 *      (the positive control: a no-op save would "preserve" the secret too, and prove nothing);
 *   2. a save that TYPES a new secret replaces the stored one (or "blank keeps" becomes "never
 *      changes");
 *   3. switching the gateway OFF clears the secret -- the explicit, named removal path stays
 *      distinct from an omitted/empty field on an enabled gateway;
 *   4. the secret value never appears in the response body of either the write or the read.
 *
 * REVERT-PROOF. Restore the writer's old line and item 1 fails: the stored key becomes ''.
 *
 * HOW TO RUN. Point it at any throwaway MySQL you control. It creates and drops its own database
 * and touches nothing else. On this container, MariaDB authenticates root by unix socket:
 *
 *   D32_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   D32_MYSQL_DATABASE=d32_verify \
 *   D32_MYSQL_USERNAME=root D32_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-d32-stripe-writer-on-mysql.php
 *
 * or with D32_MYSQL_HOST / D32_MYSQL_PORT instead of a socket.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE and refuses a database name that does not contain 'd32' or 'verify'.
 *
 * NO REAL CREDENTIAL APPEARS. Every value is an obvious invention.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$failures = [];
$checks = 0;

function ok(string $what): void
{
    global $checks;
    $checks++;
    echo "  PASS  {$what}\n";
}
function bad(string $what, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    $failures[] = $what . ($detail !== '' ? " -- {$detail}" : '');
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}
function is_same($expected, $actual, string $what): void
{
    if ($expected === $actual) {
        ok($what);
    } else {
        bad($what, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

// Obvious inventions. None is a real key.
const STORED_SECRET = 'sk_live_D32_STORED_not_real';
const TYPED_SECRET  = 'sk_live_D32_ROTATED_not_real';
const STORED_PUB    = 'pk_live_D32_pub';

$socket = getenv('D32_MYSQL_SOCKET') ?: '';
$host = getenv('D32_MYSQL_HOST') ?: '127.0.0.1';
$port = (int) (getenv('D32_MYSQL_PORT') ?: 3306);
$database = getenv('D32_MYSQL_DATABASE') ?: 'd32_verify';
$username = getenv('D32_MYSQL_USERNAME') ?: 'root';
$password = getenv('D32_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

if (! str_contains($database, 'd32') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "Refusing: database name '{$database}' contains neither 'd32' nor 'verify'.\n");
    exit(2);
}

$baseConn = [
    'driver' => 'mysql',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    'username' => $username,
    'password' => $password,
];
if ($socket !== '') {
    $baseConn['unix_socket'] = $socket;
} else {
    $baseConn['host'] = $host;
    $baseConn['port'] = $port;
}

// 1) Create the throwaway database, connecting with no schema selected.
$serverConn = $baseConn + ['database' => ''];
config(['database.connections.d32_server' => $serverConn]);
try {
    DB::connection('d32_server')->statement("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\Throwable $e) {
    fwrite(STDERR, "Could not create database: {$e->getMessage()}\n");
    exit(2);
}

// 2) Point the default connection at it and migrate the real schema.
config(['database.default' => 'mysql']);
config(['database.connections.mysql' => $baseConn + ['database' => $database]]);
DB::purge('mysql');

echo "D-32 Stripe API writer verification on {$database}\n";
echo "Migrating the real schema (this builds the production tables)...\n";
$migrateExit = Artisan::call('migrate', ['--force' => true]);
if ($migrateExit !== 0) {
    fwrite(STDERR, "migrate failed (exit {$migrateExit}):\n" . Artisan::output() . "\n");
    DB::connection('d32_server')->statement("DROP DATABASE IF EXISTS `{$database}`");
    exit(2);
}

$exitCode = 0;
try {
    // 3) A merchant who is their own tenant root (type `admin`: creatorId() === id), and a store
    //    they own. `StoreSettingsAccess::permits()` admits the tenant owner with no role rows.
    $merchant = User::forceCreate([
        'name' => 'D32 Merchant', 'email' => 'd32-merchant-' . uniqid() . '@example.test',
        'password' => bcrypt('x'), 'type' => 'admin', 'created_by' => 1, 'default_language' => 'en',
    ]);
    $store = Store::create([
        'name' => 'D32 Store', 'email' => 'd32-store-' . uniqid() . '@example.test',
        'slug' => 'd32-store-' . uniqid(), 'theme_id' => 'stylique',
        'created_by' => $merchant->id, 'is_active' => 1, 'default_language' => 'en',
    ]);
    $merchant->current_store = $store->id;
    $merchant->save();

    $seed = function (array $rows) use ($store, $merchant): void {
        foreach ($rows as $name => $value) {
            DB::table('settings')->updateOrInsert(
                ['name' => $name, 'store_id' => $store->id],
                ['value' => $value, 'created_by' => $merchant->id, 'updated_at' => now(), 'created_at' => now()],
            );
        }
    };
    // `settings` has no unique key on (name, store_id) (P1-SEC-27), so a save APPENDS a row and the
    // effective value is the NEWEST (the app's readers `pluck`, which is last-wins = highest id).
    // Read back the same way, or the oldest row masks what a save actually did.
    $storedSecret = fn () => DB::table('settings')->where('store_id', $store->id)->where('name', 'stripe_secret')->orderByDesc('id')->value('value');
    $storedNamed = fn (string $n) => DB::table('settings')->where('store_id', $store->id)->where('name', $n)->orderByDesc('id')->value('value');

    $seed([
        'CURRENCY' => '$', 'CURRENCY_NAME' => 'USD', 'is_stripe_enabled' => 'on',
        'publishable_key' => STORED_PUB, 'stripe_secret' => STORED_SECRET, 'stripe_unfo' => 'Pay by card',
    ]);
    is_same(STORED_SECRET, $storedSecret(), 'premise: a secret is stored before the first save');

    $token = $merchant->createToken('d32')->plainTextToken;

    config(['app.debug' => true]);
    // The API is driven statelessly with a bearer token. Keep session/cache off the DB so the
    // harness does not depend on a `sqlite` session connection (absent on a fresh checkout) --
    // this mirrors the suite's own array stores and has nothing to do with the behaviour measured.
    // The session manager may already have been resolved as a singleton bound to the `database`
    // driver, so drop the resolved instances to force a rebuild from the new config.
    config(['session.driver' => 'array', 'cache.default' => 'array']);
    $app->forgetInstance('session');
    $app->forgetInstance('session.store');
    $app->forgetInstance(\Illuminate\Session\SessionManager::class);
    $drive = function (string $uri, string $method, array $body) use ($app, $token) {
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $request = Illuminate\Http\Request::create(
            $uri, $method, $body, [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json'],
        );
        $response = $kernel->handle($request);
        if ($response->getStatusCode() >= 500) {
            fwrite(STDERR, "  [500 body] " . substr((string) $response->getContent(), 0, 600) . "\n");
        }
        // Reset any guard/container state the request left behind between drives.
        auth()->forgetGuards();
        return $response;
    };

    $base = ['store_id' => $store->id, 'CURRENCY' => '$', 'CURRENCY_NAME' => 'USD'];

    // ------- Scenario 1: ENABLED, empty secret box, a public field changed (positive control) -------
    $r1 = $drive('/api/admin/stripe-payment', 'POST', $base + [
        'is_stripe_enabled' => 'on', 'publishable_key' => STORED_PUB,
        'stripe_secret' => '', 'stripe_unfo' => 'Pay by card or wallet',
    ]);
    is_same(200, $r1->getStatusCode(), 'scenario 1: the save was admitted (200)');
    is_same('Pay by card or wallet', $storedNamed('stripe_unfo'),
        'scenario 1 positive control: the public description actually changed (the save ran)');
    is_same(STORED_SECRET, $storedSecret(),
        'scenario 1: an empty secret box on an enabled gateway KEPT the stored key');

    // ------- Scenario 2: ENABLED, a new secret typed -> replace -------
    $r2 = $drive('/api/admin/stripe-payment', 'POST', $base + [
        'is_stripe_enabled' => 'on', 'publishable_key' => STORED_PUB,
        'stripe_secret' => TYPED_SECRET, 'stripe_unfo' => 'Pay by card or wallet',
    ]);
    is_same(200, $r2->getStatusCode(), 'scenario 2: the save was admitted (200)');
    is_same(TYPED_SECRET, $storedSecret(), 'scenario 2: a typed secret replaced the stored one');

    // ------- Scenario 2b: ENABLED, empty box AGAIN right after a rotation -> keep the ROTATED
    // value, not a stale earlier one. THIS IS THE CACHE VECTOR (review Finding 1): the preserve
    // read must come off the table, because the raw-insert writers never flush the Cachable
    // `Setting` model. With a model read, scenario 2's own preserve-read cached the pre-rotation
    // secret under that query key, and this empty save would resolve('', <stale STORED>) and
    // resurrect the OLD key as the new newest. These drives share one process, so the array cache
    // persists across them exactly as `CACHE_STORE=database` persists across requests in prod.
    $r2b = $drive('/api/admin/stripe-payment', 'POST', $base + [
        'is_stripe_enabled' => 'on', 'publishable_key' => STORED_PUB,
        'stripe_secret' => '', 'stripe_unfo' => 'Pay by card or wallet',
    ]);
    is_same(200, $r2b->getStatusCode(), 'scenario 2b: the save was admitted (200)');
    is_same(TYPED_SECRET, $storedSecret(),
        'scenario 2b: an empty save right after a rotation KEPT the rotated secret, not a stale earlier one (cache vector)');

    // ------- Scenario 3: gateway switched OFF -> explicit clear -------
    $r3 = $drive('/api/admin/stripe-payment', 'POST', $base + [
        'is_stripe_enabled' => 'off', 'publishable_key' => STORED_PUB,
        'stripe_secret' => '', 'stripe_unfo' => 'Pay by card or wallet',
    ]);
    is_same(200, $r3->getStatusCode(), 'scenario 3: the save was admitted (200)');
    is_same('', (string) $storedSecret(), 'scenario 3: switching the gateway OFF cleared the secret (explicit removal)');

    // ------- Scenario 4: the secret value is never echoed in a response body -------
    $leakedWrite = str_contains((string) $r2->getContent(), TYPED_SECRET)
        || str_contains((string) $r1->getContent(), STORED_SECRET);
    if ($leakedWrite) {
        bad('scenario 4: a write response body contained a secret value');
    } else {
        ok('scenario 4: no write response body contained a secret value');
    }

    // Re-seed and read back through the masked GET to confirm the read half agrees on MySQL too.
    // Append fresh rows (not updateOrInsert): the table is append-only and the reader takes the
    // NEWEST, so a fresh row is what the GET must see. Flush the model cache because the scenario
    // writes went in raw (DB::insert), which does not invalidate the Cachable layer.
    DB::table('settings')->insert([
        ['name' => 'stripe_secret', 'value' => STORED_SECRET, 'store_id' => $store->id, 'created_by' => $merchant->id, 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'is_stripe_enabled', 'value' => 'on', 'store_id' => $store->id, 'created_by' => $merchant->id, 'created_at' => now(), 'updated_at' => now()],
    ]);
    (new \App\Models\Setting())->flushCache();
    $read = $drive('/api/admin/get-stripe-payment?store_id=' . $store->id, 'GET', []);
    is_same(200, $read->getStatusCode(), 'read: get-stripe-payment answered the owner');
    $readBody = json_decode((string) $read->getContent(), true);
    is_same('', (string) ($readBody['data']['stripe_secret'] ?? 'MISSING'), 'read: the secret is masked to ""');
    is_same(true, (bool) ($readBody['data']['stripe_secret_set'] ?? false), 'read: stripe_secret_set reports a secret IS stored');
    if (str_contains((string) $read->getContent(), STORED_SECRET)) {
        bad('read: the secret value appeared in the GET body');
    } else {
        ok('read: the secret value never appeared in the GET body');
    }
} catch (\Throwable $e) {
    bad('uncaught exception', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $exitCode = 2;
} finally {
    // Always drop the throwaway database.
    try {
        DB::connection('d32_server')->statement("DROP DATABASE IF EXISTS `{$database}`");
    } catch (\Throwable $e) {
        fwrite(STDERR, "warning: could not drop {$database}: {$e->getMessage()}\n");
    }
}

echo "\n{$checks} checks, " . count($failures) . " failed.\n";
if ($failures) {
    echo "FAILURES:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit($exitCode ?: 1);
}
exit($exitCode);
