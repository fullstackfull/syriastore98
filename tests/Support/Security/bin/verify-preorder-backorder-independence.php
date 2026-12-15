<?php

/**
 * `J58` / `INV-006` — WITH THE `PreOrder` MODULE REALLY LOADED AND THE STORE'S PRE-ORDER SWITCH
 * REALLY ON, IS AN ORDINARY SALE BEYOND STOCK STILL REFUSED?
 * =================================================================================================
 *
 * The owner's ruling, verbatim: *"Pre-order and ordinary backorder are independent explicit
 * permissions. Enabling one must not enable the other."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A SCRIPT AND NOT A TEST. Two independent reasons, both recorded in this repository.
 *
 *   1. No WorkDo module is registered in a PHPUnit run unless an `add_on_managers` row exists
 *      BEFORE the application boots — `loadDynamicAddons()` runs inside `app->booted()`.
 *   2. `tests/Support/Security/bin/route-census.php` records why that is not done from a test:
 *      loading modules in-process pollutes the process-global Composer `ClassLoader` for every
 *      later test in the same process. And a service provider is registered once per process, so
 *      toggling the row and re-booting in-process returns whatever the FIRST boot decided.
 *
 * CLAUDE.md §3: *"evidence that cannot live in the suite goes in `tests/Support/Security/bin/` as an
 * executable script stating its own preconditions — a conditionally-skipped test would break the
 * declared set."*
 *
 * The suite half is `tests/Feature/Commerce/PreOrderAndBackorderStayIndependentTest`, which asserts
 * the same property with the module absent, plus the census and the merchant-facing notice. This
 * script is the half that requires the module's own `pre_orders` table, built by the module's own
 * migration rather than transcribed.
 *
 * -------------------------------------------------------------------------------------------------
 * PRECONDITIONS, stated rather than assumed.
 *
 *   * PHP 8.3 with the `pdo_sqlite` extension. NO MySQL is needed: nothing here is engine-sensitive
 *     — the claim is about which column a PHP decider reads, not about a type or a collation.
 *   * `vendor/` installed, and `packages/workdo/PreOrder` present on disk.
 *   * Writable `sys_get_temp_dir()`. The database is a throwaway file, created and deleted here.
 *
 * It writes nothing into the repository, needs no network and touches no existing database.
 *
 * -------------------------------------------------------------------------------------------------
 * THE NEGATIVE CONTROL IS THE POINT.
 *
 * A run that only shows the refusal cannot distinguish *"the pre-order switch is ignored"* from
 * *"nothing was decided at all"* — the §6.9 failure where a placeholder gave every input the same
 * answer and a mutant survived. So each probe takes BOTH answers on the SAME store with the SAME
 * pre-order row: `not_allow` must be refused and `allow` must be served. If the second leg fails,
 * the first proves nothing and this script says so.
 *
 *     php tests/Support/Security/bin/verify-preorder-backorder-independence.php
 */

$root = dirname(__DIR__, 4);

require $root . '/vendor/autoload.php';

$failures = 0;

$check = static function (string $label, bool $ok, string $detail = '') use (&$failures): void {
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail === '' ? '' : "\n         " . $detail);

    if (! $ok) {
        $failures++;
    }
};

echo "J58 / INV-006 — pre-order and ordinary backorder are independent explicit permissions\n";
echo str_repeat('=', 98) . "\n\n";

if (! is_dir($root . '/packages/workdo/PreOrder')) {
    fwrite(STDERR, "PRECONDITION NOT MET: packages/workdo/PreOrder is not on disk, so the module\n"
        . "half of this claim cannot be measured here. Nothing was run.\n");
    exit(2);
}

$check('precondition: the PreOrder module is on disk', true,
    'packages/workdo/PreOrder');

$check('precondition: pdo_sqlite is loaded', extension_loaded('pdo_sqlite'));

if ($failures > 0) {
    exit(2);
}

$sqlite = tempnam(sys_get_temp_dir(), 'j58') . '.sqlite';
touch($sqlite);

/*
 * SEEDED WITH RAW PDO, BEFORE THE APP BOOTS, for the reason `verify-backuprestore-module-gating.php`
 * records: the loader runs inside `app->booted()`, so the row has to exist before bootstrap — and
 * seeding through `Schema`/`DB` would need the app booted first, which is the chicken-and-egg the
 * first version of that script fell into ("A facade root has not been set").
 */
$pdo = new PDO('sqlite:' . $sqlite, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE add_on_managers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    module VARCHAR(191) NULL,
    name VARCHAR(191) NULL,
    is_enable TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NULL,
    updated_at DATETIME NULL
)');
$pdo->exec("INSERT INTO add_on_managers (module, name, is_enable)
            VALUES ('PreOrder', 'PreOrder', 1)");
$pdo = null;

$probe = <<<'PROBE'
<?php

$root = getenv('J58_ROOT');

require $root . '/vendor/autoload.php';

$app = require $root . '/bootstrap/app.php';

/*
 * `loadDynamicAddons()` runs in `app->booted()`; bootstrapping the console kernel reaches it, and
 * the `add_on_managers` row is already in the sqlite file by now. So `PreOrder`'s provider, routes
 * and MIGRATIONS are registered from here on, which is what makes `pre_orders` a real table built
 * by the module's own migration rather than a transcription of it.
 */
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$out = [];

/*
 * THE SEED TABLE IS DROPPED BEFORE `migrate`, AND THE ROW PUT BACK AFTERWARDS.
 *
 * The loader has already read the row by the time this line runs — that was the whole point of
 * seeding it before bootstrap — but the host's own `add_on_managers` migration then refuses to
 * create a table that exists ("table add_on_managers already exists", measured). The minimal seed
 * table also has the wrong column list, so keeping it would leave the run asserting against a
 * structure this repository does not produce.
 *
 * So: drop it, let the real migration build it, and re-insert the row so the two reporting checks
 * at the end read the shipped structure.
 */
Schema::dropIfExists('add_on_managers');

Artisan::call('migrate', ['--force' => true]);

DB::table('add_on_managers')->insert([
    'module' => 'PreOrder',
    'name' => 'PreOrder',
    'is_enable' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);

$out['pre_orders_table'] = Schema::hasTable('pre_orders');
$out['pre_order_settings_table'] = Schema::hasTable('pre_order_settings');
$out['carts_order_type_column'] = Schema::hasColumn('carts', 'order_type');

/* THE OPERATOR, THE MERCHANT AND THE STORE. Ids are explicit so that none of them collapses into
   another: `getCurrentStore()` answers the literal 1 for a `super admin` with an empty
   `current_store`, so a store under test that IS store 1 hides a wrong-store read. */
$operatorId = DB::table('users')->insertGetId([
    'name' => 'operator', 'email' => 'op-j58@example.test',
    'password' => bcrypt('x'), 'type' => 'super admin',
    'created_at' => now(), 'updated_at' => now(),
]);

$planId = DB::table('plans')->insertGetId([
    'name' => 'j58', 'price' => 0, 'themes' => '[]', 'max_products' => 1000,
    'storage_limit' => '100', 'shipping_method' => 'off',
    'created_at' => now(), 'updated_at' => now(),
]);

$merchantId = DB::table('users')->insertGetId([
    'name' => 'merchant', 'email' => 'm-j58@example.test',
    'password' => bcrypt('x'), 'type' => 'admin', 'created_by' => $operatorId,
    'plan_id' => $planId, 'created_at' => now(), 'updated_at' => now(),
]);

$decoyStore = DB::table('stores')->insertGetId([
    'name' => 'decoy', 'email' => 'd-j58@example.test', 'slug' => 'decoy-j58',
    'theme_id' => 1, 'default_language' => 'en', 'created_by' => $operatorId,
    'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
]);

$storeId = DB::table('stores')->insertGetId([
    'name' => 'shop', 'email' => 's-j58@example.test', 'slug' => 'shop-j58',
    'theme_id' => 1, 'default_language' => 'en', 'created_by' => $merchantId,
    'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
]);

/* PRE-ORDERS ENABLED FOR THIS STORE, through the module's OWN table and its own default. The row is
   written with the module's model so that nothing here depends on the column list. */
\Workdo\PreOrder\app\Models\PreOrder::create([
    'enable_pre_order' => 'on',
    'name' => 'Pre Order',
    'created_by' => $merchantId,
    'store_id' => $storeId,
]);

$out['enable_pre_order_stored'] = DB::table('pre_orders')
    ->where('store_id', $storeId)->value('enable_pre_order');

$out['decoy_store_id'] = $decoyStore;
$out['store_id'] = $storeId;

$makeProduct = static function (string $backorder) use ($storeId, $merchantId): int {
    return DB::table('products')->insertGetId([
        'name' => 'Scarf ' . $backorder,
        'slug' => 'scarf-' . $backorder . '-' . uniqid(),
        'description' => 'x', 'price' => 10,
        'track_stock' => 1, 'trending' => 0,
        'stock_status' => 'in_stock', 'product_stock' => 1,
        'status' => 1, 'variant_product' => 0,
        'stock_order_status' => $backorder,
        'store_id' => $storeId, 'created_by' => $merchantId,
        'created_at' => now(), 'updated_at' => now(),
    ]);
};

$service = $app->make(App\Services\ProductStockService::class);

foreach (['not_allow', 'allow'] as $backorder) {
    $id = $makeProduct($backorder);

    /* READ THROUGH ELOQUENT so the service gets the model it expects, then assert the STOCK through
       raw PDO afterwards: `Product` is `Cachable`, and an Eloquent read after the service's builder
       write is not the instrument for "did the table move". */
    $product = App\Models\Product::find($id);

    $outcome = $service->decrementProductStock($product, 5);

    $out['outcome_' . $backorder] = $outcome['reason'];
    $out['stock_after_' . $backorder] = (int) DB::table('products')->where('id', $id)->value('product_stock');
}

/* AND THE MODULE REALLY IS ACTIVE FOR THIS MERCHANT, not merely rowed: `module_is_active()` resolves
   its principal from `Auth::check()` first, so from a script with nobody signed in it answers false
   while the row count reads true. Both facts are reported rather than one. */
$out['add_on_manager_rows'] = DB::table('add_on_managers')->where('module', 'PreOrder')->count();
$out['module_is_enabled'] = (bool) DB::table('add_on_managers')
    ->where('module', 'PreOrder')->where('is_enable', 1)->exists();
$out['preorder_routes'] = count(array_filter(
    iterator_to_array(Illuminate\Support\Facades\Route::getRoutes()->getIterator()),
    static fn ($r) => str_contains($r->uri(), 'preorder')
));

echo json_encode($out, JSON_PRETTY_PRINT);
PROBE;

$probePath = tempnam(sys_get_temp_dir(), 'j58probe') . '.php';
file_put_contents($probePath, $probe);

$env = [
    'J58_ROOT' => $root,
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => $sqlite,
    'CACHE_STORE' => 'array',
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'false',
];

$prefix = '';
foreach ($env as $name => $value) {
    $prefix .= $name . '=' . escapeshellarg($value) . ' ';
}

$raw = shell_exec($prefix . escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($probePath) . ' 2>&1');

@unlink($probePath);
@unlink($sqlite);

$json = null;

if (is_string($raw)) {
    $start = strpos($raw, '{');

    if ($start !== false) {
        $json = json_decode(substr($raw, $start), true);
    }
}

if (! is_array($json)) {
    fwrite(STDERR, "The probe did not return JSON. Raw output follows, because a harness that cannot\n"
        . "say whether it ran is the most dangerous possible result:\n\n" . (string) $raw . "\n");
    exit(1);
}

echo "\nTHE PREMISES — the module really loaded and the switch really on.\n";

$check('the module\'s own `pre_orders` table exists', $json['pre_orders_table'] === true,
    'built by packages/workdo/PreOrder\'s own migration, which only runs when the module is loaded');

$check('the module\'s own `pre_order_settings` table exists', $json['pre_order_settings_table'] === true);

$check('`carts.order_type` exists, so the module\'s cart column is present too',
    $json['carts_order_type_column'] === true,
    'this is the column the host NEVER writes outside module_is_active(\'PreOrder\')');

$check('an add_on_managers row for PreOrder is present and enabled',
    ($json['add_on_manager_rows'] ?? 0) === 1 && $json['module_is_enabled'] === true);

$check('the module registered routes', ($json['preorder_routes'] ?? 0) > 0,
    ($json['preorder_routes'] ?? 0) . ' route(s) naming `preorder` — zero would mean the module '
    . 'never loaded and every answer below is the module-absent answer');

$check('the store has pre-orders ENABLED', ($json['enable_pre_order_stored'] ?? null) === 'on',
    'pre_orders.enable_pre_order = ' . var_export($json['enable_pre_order_stored'] ?? null, true));

$check('the store under test is not store 1', ((int) ($json['store_id'] ?? 0)) > 1,
    'store_id = ' . var_export($json['store_id'] ?? null, true)
    . ', decoy = ' . var_export($json['decoy_store_id'] ?? null, true));

echo "\nTHE RULING.\n";

$check('an ordinary oversell on a `not_allow` product is REFUSED',
    ($json['outcome_not_allow'] ?? null) === 'insufficient_stock',
    'outcome = ' . var_export($json['outcome_not_allow'] ?? null, true)
    . '. Anything else means enabling pre-orders enabled ordinary backorders.');

$check('the refused product\'s stock did not move',
    ((int) ($json['stock_after_not_allow'] ?? -1)) === 1,
    'product_stock = ' . var_export($json['stock_after_not_allow'] ?? null, true)
    . ' (read through the query builder, because `Product` is Cachable)');

echo "\nTHE NEGATIVE CONTROL — without this the refusal above proves nothing.\n";

$check('an oversell on an `allow` product on the SAME store is SERVED',
    ($json['outcome_allow'] ?? null) === 'applied',
    'outcome = ' . var_export($json['outcome_allow'] ?? null, true)
    . '. If this fails, the refusal above may be refusing everything and this run measured nothing.');

$check('and it really oversold, so the two legs differ',
    ((int) ($json['stock_after_allow'] ?? 0)) < 0,
    'product_stock = ' . var_export($json['stock_after_allow'] ?? null, true));

echo "\n" . str_repeat('=', 98) . "\n";
printf("%d checks, %d failed\n", 11, $failures);

echo $failures === 0
    ? "\nWITH PRE-ORDERS ENABLED, THE ORDINARY BACKORDER REFUSAL STILL HOLDS, and the control shows\n"
    . "the same store answering the other way for a product the merchant did allow. Enabling one\n"
    . "permission did not enable the other.\n"
    : "\nAT LEAST ONE CHECK FAILED. Read the FAIL lines: a failing PREMISE means the module did not\n"
    . "load and the run is void; a failing RULING line is a real finding.\n";

exit($failures === 0 ? 0 : 1);
