<?php

/**
 * THE CUSTOMER APP BUYS SOMETHING FROM THIS SERVER, WITH NOTHING FAKED ON EITHER SIDE.
 *
 * The app's own tests answer it with a stand-in store, and the server's tests post what the server
 * expects; neither notices when the two disagree. This builds a throwaway MariaDB database with the
 * real migrations, puts one shop in it, serves it with `artisan serve`, and runs
 * `mobile/white-label/test_e2e` (the app's real repositories, controller and checkout screen)
 * against it. The rows left behind are then compared with what the app showed. After it, two
 * shoppers buy from the same shop's web checkout in a browser (`web-checkout-journey.cjs`).
 *
 *   MYSQL_SOCK=/run/mysqld/mysqld.sock MYSQL_USER_NAME=root php tests/Support/bin/run-customer-app-journey.php
 *
 * `JOURNEY=app` or `JOURNEY=web` runs one half. Needs `flutter` on PATH, `node` with Playwright and a local MariaDB/MySQL. It creates and drops a database called
 * `customer_app_journey_<pid>` and touches no other; it never reads `.env`'s database. Mail is
 * written to `storage/logs/laravel.log`. It fails, never skips, when something it needs is missing.
 */

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\Tax;
use App\Models\TaxMethod;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

const PASSWORD = 'first-password-1';

$root = dirname(__DIR__, 3);
$socket = getenv('MYSQL_SOCK') ?: '/run/mysqld/mysqld.sock';
$user = getenv('MYSQL_USER_NAME') ?: 'root';
$pass = getenv('MYSQL_PASS') ?: '';
$database = 'customer_app_journey_' . getmypid();
$port = 20000 + getmypid() % 20000;
$work = sys_get_temp_dir() . '/' . $database;
mkdir($work, 0700);

$admin = new PDO("mysql:unix_socket=$socket", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$server = null;
register_shutdown_function(function () use (&$server, $admin, $database, $work) {
    if (is_resource($server)) {
        // `artisan serve` starts a second process; end its whole group, which is ours alone.
        posix_kill(-proc_get_status($server)['pid'], SIGTERM);
        proc_close($server);
    }
    $admin->exec("DROP DATABASE IF EXISTS `$database`");
    if (getenv('KEEP_LOGS')) {
        echo "logs kept in $work\n";
    } else {
        array_map('unlink', glob("$work/*"));
        rmdir($work);
    }
});

$environment = [
    'APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    'APP_URL' => "http://127.0.0.1:$port",
    'DB_CONNECTION' => 'mysql', 'DB_SOCKET' => $socket, 'DB_HOST' => 'localhost', 'DB_DATABASE' => $database,
    'DB_USERNAME' => $user, 'DB_PASSWORD' => $pass, 'DB_URL' => '',
    'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'database', 'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'log', 'LOG_CHANNEL' => 'single',
];
foreach ($environment as $name => $value) {
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

require "$root/vendor/autoload.php";
$app = require "$root/bootstrap/app.php";
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== $database) {
    exit("[FAIL] the application is not using the throwaway database\n");
}

echo "migrating $database ...\n";
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    exit("[FAIL] migrate\n" . Artisan::output());
}

/* One shop. The operator is made first: several readers take the first user for the platform's own. */
$account = fn (string $type, string $email) => User::forceCreate(['name' => $type, 'email' => $email, 'type' => $type,
    'password' => bcrypt('x'), 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now()]);
$account('super admin', 'operator@example.test');
$merchant = $account('admin', 'merchant@example.test');
$merchant->plan_id = DB::table('plans')->insertGetId(['name' => 'Journey', 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
    'shipping_method' => 'on', 'created_at' => now(), 'updated_at' => now()]);
$store = Store::create(['name' => 'متجر الرحلة', 'email' => 'shop@example.test', 'theme_id' => 'stylique', 'slug' => 'journey',
    'created_by' => $merchant->id, 'is_active' => 1, 'default_language' => 'ar']);
$merchant->current_store = $store->id;
$merchant->save();

foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]', 'is_cod_enabled' => 'on',
    'MAIL_DRIVER' => 'log', 'MAIL_HOST' => '', 'MAIL_PORT' => '', 'MAIL_ENCRYPTION' => '', 'MAIL_USERNAME' => '',
    'MAIL_PASSWORD' => '', 'MAIL_FROM_ADDRESS' => 'shop@example.test', 'MAIL_FROM_NAME' => 'Shop'] as $name => $value) {
    DB::table('settings')->insert(['name' => $name, 'value' => $value, 'store_id' => $store->id, 'created_by' => $merchant->id,
        'created_at' => now(), 'updated_at' => now()]);
}

$country = DB::table('countries')->insertGetId(['name' => 'سوريا']);
$state = DB::table('states')->insertGetId(['name' => 'دمشق', 'country_id' => $country]);
$city = DB::table('cities')->insertGetId(['name' => 'المزة', 'country_id' => $country, 'state_id' => $state]);

$tax = Tax::forceCreate(['name' => 'ضريبة', 'store_id' => $store->id]);
TaxMethod::forceCreate(['name' => 'ضريبة ١٠٪', 'tax_rate' => '10', 'tax_id' => $tax->id, 'country_id' => $country, 'state_id' => $state,
    'city_id' => $city, 'priority' => '1', 'store_id' => $store->id]);

$product = fn (string $name, string $slug, float $price, int $stock, int $variants) => Product::forceCreate(['name' => $name,
    'slug' => $slug, 'price' => $price, 'sale_price' => $price, 'product_stock' => $stock, 'track_stock' => 1,
    'variant_product' => $variants, 'status' => 1, 'stock_status' => 'in_stock', 'tax_id' => (string) $tax->id,
    'store_id' => $store->id, 'created_by' => $merchant->id]);
$lamp = $product('مصباح مكتب', 'lamp', 100, 5, 0);
$shirt = $product('قميص', 'shirt', 40, 0, 1);
$book = $product('كتاب', 'book', 30, 9, 0);
foreach (['أبيض' => [40, 3], 'أسود' => [55.5, 2]] as $option => [$price, $stock]) {
    $variants[$option] = ProductVariant::forceCreate(['product_id' => $shirt->id, 'variant' => $option, 'sku' => $option,
        'price' => $price, 'variation_price' => $price, 'stock' => $stock, 'stock_order_status' => 'not_allow',
        'stock_status' => 'in_stock', 'variation_option' => 'manage_stock', 'store_id' => $store->id])->id;
}

$zone = ShippingZone::create(['zone_name' => 'دمشق', 'country_id' => $country, 'state_id' => $state, 'shipping_method' => '1',
    'store_id' => $store->id]);
foreach (['توصيل سريع' => 15, 'توصيل عادي' => 5] as $name => $cost) {
    // Without a declared type a name of the merchant's own ships free of charge (owner decision I13).
    ShippingMethod::forceCreate(['method_name' => $name, 'method_type' => 'local_pickup', 'zone_id' => $zone->id, 'cost' => $cost, 'calculation_type' => 'fixed',
        'shipping_requires' => '1', 'store_id' => $store->id]);
}
Coupon::forceCreate(['coupon_name' => 'مرة واحدة', 'coupon_code' => 'ONCE', 'coupon_type' => 'percentage', 'discount_amount' => 10,
    'coupon_limit' => 1, 'coupon_limit_user' => 1, 'coupon_expiry_date' => now()->addDays(5)->toDateString(), 'status' => 1,
    'free_shipping_coupon' => 0, 'store_id' => $store->id]);

Coupon::forceCreate(['coupon_name' => 'الموقع', 'coupon_code' => 'WEB', 'coupon_type' => 'flat', 'discount_amount' => 3,
    'coupon_limit' => 5, 'coupon_limit_user' => 5, 'coupon_expiry_date' => now()->addDays(5)->toDateString(), 'status' => 1,
    'free_shipping_coupon' => 0, 'store_id' => $store->id]);
$shopper = Customer::forceCreate(['first_name' => 'سامر', 'last_name' => 'نجار', 'email' => 'web@example.test', 'mobile' => '0991',
    'password' => bcrypt(PASSWORD), 'store_id' => $store->id, 'status' => 1]);
DeliveryAddress::forceCreate(['customer_id' => $shopper->id, 'store_id' => $store->id, 'full_name' => 'سامر نجار', 'phone' => '0991',
    'title' => 'المنزل', 'address' => 'شارع النصر', 'postcode' => 1234, 'default_address' => 1, 'type' => 0, 'country_id' => $country,
    'state_id' => $state, 'city_id' => $city]);

/* The server, in a process group of its own. What it logs from here on is what this run caused. */
$log = "$root/storage/logs/laravel.log";
touch($log);
$before = filesize($log);
$logged = fn (): string => (string) file_get_contents($log, offset: $before);
$server = proc_open(['setsid', PHP_BINARY, '-r',
    'pcntl_exec(PHP_BINARY, ["artisan", "serve", "--no-reload", "--host=127.0.0.1", "--port=' . $port . '"]);'],
    [['file', '/dev/null', 'r'], ['file', "$work/serve.txt", 'w'], ['file', "$work/serve.txt", 'a']], $pipes, $root,
    $environment + ['PATH' => getenv('PATH'), 'HOME' => $work, 'PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 100 && ! @file_get_contents("http://127.0.0.1:$port/api/v1/journey/config"); $i++) {
    usleep(200000);
}
if ($i === 100) {
    exit("[FAIL] the server did not answer\n" . file_get_contents("$work/serve.txt"));
}

$only = getenv('JOURNEY');
$failed = 0;
$check = function (string $what, mixed $expected, mixed $actual) use (&$failed) {
    $same = is_float($expected) ? abs($expected - (float) $actual) < 0.005 : $expected === $actual;
    $failed += $same ? 0 : 1;
    echo ($same ? '[ok] ' : '[FAIL] ') . $what . ($same ? '' : ': expected ' . json_encode($expected) . ', found ' . json_encode($actual)) . "\n";
};

if ($only !== 'web') {
    echo "the app is shopping ...\n";
    $app = proc_open(['flutter', 'test', '--no-pub', '--reporter', 'expanded', 'test_e2e'], [1 => STDOUT, 2 => STDERR], $pipes,
        "$root/mobile/white-label", ['STORE_SYRIA_URL' => "http://127.0.0.1:$port", 'STORE_SYRIA_SLUG' => 'journey',
            'STORE_SYRIA_MAIL' => $log, 'STORE_SYRIA_MAIL_FROM' => (string) $before, 'STORE_SYRIA_SEEN' => "$work/seen.json"] + getenv());
    $check("the app's journey", 0, proc_close($app));

    /* What the app showed against what the shop holds. */
    $seen = json_decode((string) @file_get_contents("$work/seen.json"), true) ?: [];
    $orders = DB::table('orders')->orderBy('id')->get();
    $check('the shop holds the two orders the app placed', array_map('intval', $seen['orders'] ?? []), $orders->pluck('id')->map(intval(...))->all());
    foreach ($orders as $i => $order) {
        $check("order $i: the total the app showed is the total recorded", (float) ($seen['totals'][$i] ?? -1), (float) $order->final_price);
        $check("order $i: belongs to this shop", (int) $store->id, (int) $order->store_id);
        $check("order $i: cash on delivery, unpaid", ['cod', 'Unpaid'], [$order->payment_type, $order->payment_status]);
    }
    $check('the note reached the merchant', 'اترك الطلب عند الباب', $orders[0]->additional_note ?? null);
    $check('the first order is cancelled, the second is not', [true, false],
        $orders->map(fn ($o) => (int) $o->delivered_status === 2)->all());
    $check('the lamps are back in stock after the cancel', 5, (int) DB::table('products')->where('id', $lamp->id)->value('product_stock'));
    $check('the black shirt was taken from stock, the white one was not', [3, 1],
        [(int) DB::table('product_variants')->where('id', $variants['أبيض'])->value('stock'),
            (int) DB::table('product_variants')->where('id', $variants['أسود'])->value('stock')]);
    $check('the single-use coupon is counted once', 1, DB::table('user_coupons')->count());
}

if ($only !== 'app') {
    echo "the browser is shopping ...\n";
    $last = (int) DB::table('orders')->max('id');
    $used = DB::table('user_coupons')->count();
    $web = proc_open(['node', 'tests/Support/bin/web-checkout-journey.cjs'], [1 => STDOUT, 2 => STDERR], $pipes, $root,
        ['JOURNEY_URL' => "http://127.0.0.1:$port", 'JOURNEY_EMAIL' => $shopper->email, 'JOURNEY_PASSWORD' => PASSWORD,
            'JOURNEY_PRODUCT' => (string) $book->id] + getenv());
    $check("the browser's journey", 0, proc_close($web));

    $orders = DB::table('orders')->where('id', '>', $last)->orderBy('id')->get();
    // 30 + 10 % tax + delivery, less the coupon the first shopper used.
    $check('both orders are charged what the page said', [[35.0, 5.0], [48.0, 15.0]],
        $orders->map(fn ($o) => [round((float) $o->final_price, 2), round((float) $o->delivery_price, 2)])->all());
    $check('each order belongs to who placed it', ['web@example.test', 'guest@example.test'],
        $orders->map(fn ($o) => DB::table('customers')->where('id', $o->customer_id)->value('email'))->all());
    $check('two books left the stock', 7, (int) DB::table('products')->where('id', $book->id)->value('product_stock'));
    $check('the coupon is counted once', $used + 1, DB::table('user_coupons')->count());
}

$check('nothing in the server log is an error', 0, preg_match_all('/\.(ERROR|CRITICAL|EMERGENCY):/', $logged()));

echo $failed ? "\n$failed FAILED\n" : "\nall checks passed\n";
exit($failed ? 1 : 0);
