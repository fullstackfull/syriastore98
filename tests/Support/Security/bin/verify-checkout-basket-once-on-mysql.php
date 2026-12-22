<?php

/**
 * CHECKOUTS AT THE SAME INSTANT, ON A REAL MySQL OR MariaDB SERVER.
 * =================================================================================================
 *
 * WHAT WENT WRONG. One basket sent twice, with two payment methods, became two orders: both requests read the basket
 * before either had written its order, and the claim that stops a double click only knows two requests that are alike.
 * And of eight shoppers who had nothing to do with each other, about one in ten was answered with an error: every
 * saved row emptied the cache table from inside the order's transaction, and two such transactions blocked each other.
 *
 * WHY THIS IS NOT IN THE SUITE. SQLite, which the suite runs on, has one writer at a time.
 * `tests/Feature/Commerce/ApiOrderWriterStockCompensationTest.php` shows there what a checkout does when its lines
 * have left the basket in the meantime.
 *
 * WHAT IT DOES. Eight processes, each a booted application with its own connection and with `database` as its cache
 * store, as in production, send a checkout over the HTTP kernel at the same instant. After every round the tables are
 * read. The basket race is first played with the one statement that takes the lines out of the basket turned into one
 * that only looks at them, until a round goes wrong.
 *
 * USAGE (it also runs from `run-mysql-verifications.sh`, and takes about a minute)
 *   CHECKOUT_MYSQL_SOCKET=/run/mysqld/mysqld.sock CHECKOUT_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-checkout-basket-once-on-mysql.php
 *
 *   Over TCP: CHECKOUT_MYSQL_HOST, _PORT and _PASSWORD. CHECKOUT_ROUNDS plays more rounds.
 *
 * It creates and drops its own database and refuses a name without `verify` in it. NEVER point it at a development
 * or production server. No mail and no request leaves this machine.
 */

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Security\MysqlRace;

const SEATS = 8;

require __DIR__ . '/../../../../vendor/autoload.php';

$race = new MysqlRace('CHECKOUT');
$app = $race->boot();

if ($race->isSeat) {
    Mail::fake();
    Http::preventStrayRequests();

    $onlyLooks = false;
    DB::connection()->beforeExecuting(function (&$sql) use (&$onlyLooks) {
        $sql = $onlyLooks ? preg_replace('/^delete from `carts`/', 'select 1 from `carts`', $sql) : $sql;
    });

    $race->serve(function (array $job) use (&$onlyLooks): string {
        $onlyLooks = ! $job['locks'];

        return MysqlRace::post("/api/raced-store/{$job['door']}", $job['body'], ['HTTP_AUTHORIZATION' => "Bearer {$job['token']}"]);
    });
}

// =================================================================================================
//  A shop
// =================================================================================================

$race->check('the real migrations build the database', $app->make(Kernel::class)->call('migrate', ['--force' => true]) === 0);

$now = ['created_at' => now(), 'updated_at' => now()];
$plan = DB::table('plans')->insertGetId(['name' => 'plan', 'price' => 0, 'themes' => '[]', 'storage_limit' => '100', 'shipping_method' => 'off'] + $now);
$owner = User::forceCreate([
    'name' => 'Merchant', 'email' => 'merchant@example.test', 'password' => 'x', 'type' => 'admin', 'created_by' => 1, 'plan_id' => $plan,
]);
$store = (int) Store::forceCreate([
    'name' => 'Raced store', 'slug' => 'raced-store', 'email' => 'store@example.test', 'created_by' => $owner->id, 'theme_id' => 'stylique',
])->id;

foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
    DB::table('settings')->insert(['name' => $name, 'value' => $value, 'created_by' => $owner->id, 'store_id' => $store] + $now);
}

DB::table('store_wallets')->insert(['store_id' => $store] + $now);
DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria'] + $now);
DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101] + $now);
DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1] + $now);
$shipping = (int) DB::table('shippings')->insertGetId(['name' => 'standard', 'slug' => 'standard', 'store_id' => $store] + $now);
DB::table('coupons')->insert([
    'coupon_name' => 'SAVE10', 'coupon_code' => 'SAVE10', 'coupon_type' => 'percentage', 'discount_amount' => 10, 'coupon_limit' => 100000,
    'coupon_limit_user' => 1, 'coupon_expiry_date' => now()->addYear()->toDateString(), 'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store,
] + $now);

$race->seat(SEATS);

$product = fn (): int => (int) DB::table('products')->insertGetId([
    'name' => 'Scarf', 'slug' => bin2hex(random_bytes(8)), 'price' => 10, 'sale_price' => 10, 'product_stock' => 50, 'track_stock' => 1,
    'variant_product' => 0, 'status' => 1, 'store_id' => $store, 'created_by' => $owner->id,
] + $now);

/** A shopper with two of each of these products in the basket, and what their app sends to order them. */
$shopper = function (array $products) use ($store, $shipping, $now): array {
    $email = bin2hex(random_bytes(8)) . '@example.test';
    $customer = Customer::withoutGlobalScopes()->find(DB::table('customers')->insertGetId([
        'first_name' => 'A', 'last_name' => 'B', 'email' => $email, 'mobile' => '0999000111', 'password' => 'x', 'store_id' => $store,
        'status' => 1, 'register_type' => 'email',
    ] + $now));

    foreach ($products as $product) {
        DB::table('carts')->insert(['customer_id' => $customer->id, 'product_id' => $product, 'variant_id' => 0, 'qty' => 2, 'price' => 20, 'store_id' => $store] + $now);
    }

    return ['customer' => $customer->id, 'products' => $products, 'token' => $customer->createToken('t')->plainTextToken, 'body' => [
        'customer_id' => $customer->id, 'payment_type' => 'cod', 'delivery_id' => $shipping, 'method_id' => $shipping,
        'billing_info' => [
            'firstname' => 'A', 'lastname' => 'B', 'email' => $email, 'billing_user_telephone' => '0999000111', 'billing_address' => 'Street',
            'billing_postecode' => '11111', 'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
            'delivery_address' => 'Street', 'delivery_postcode' => '11111', 'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ],
    ]];
};

// =================================================================================================
//  The races
// =================================================================================================

$orders = fn (array $job) => DB::table('orders')->where('customer_id', $job['customer']);
$left = fn (array $job): int => DB::table('carts')->where('customer_id', $job['customer'])->count();
$stock = fn (array $job): array => DB::table('products')->whereIn('id', $job['products'])->orderBy('id')->pluck('product_stock')->map(fn ($n) => (int) $n)->all();
$doors = ['place-order', 'order-save']; // the shop's two ways to order over the API

$rounds = max(1, (int) (getenv('CHECKOUT_ROUNDS') ?: 8));

$race->prove('one basket, sent with eight payment methods, becomes one order', $rounds,
    function () use ($shopper, $product, $doors): array {
        $one = $shopper([$product(), $product()]);

        return array_map(
            fn (int $seat): array => array_replace_recursive($one, ['door' => $doors[$seat % 2], 'body' => ['payment_type' => "method {$seat}"]]),
            range(0, SEATS - 1)
        );
    },
    function (array $jobs) use ($orders, $left, $stock): string {
        $found = ['orders' => $orders($jobs[0])->count(), 'lines left in the basket' => $left($jobs[0]), 'stock' => $stock($jobs[0])];

        return $found === ['orders' => 1, 'lines left in the basket' => 0, 'stock' => [48, 48]] ? '' : json_encode($found);
    });

$race->prove('eight shoppers who order the same goods with the same coupon all get their order and their discount', $rounds,
    function () use ($shopper, $product, $doors): array {
        $goods = [$product(), $product()];

        return array_map(
            fn (int $seat): array => ['door' => $doors[$seat % 2]] + array_replace_recursive(
                $shopper($seat % 4 < 2 ? $goods : array_reverse($goods)),
                ['body' => ['coupon_info' => ['coupon_code' => 'SAVE10']]]
            ),
            range(0, SEATS - 1)
        );
    },
    function (array $jobs) use ($orders, $left, $stock): string {
        $found = [
            'orders' => array_map(fn (array $job): int => $orders($job)->where('coupon_price', '>', 0)->count(), $jobs),
            'lines left in the baskets' => array_sum(array_map($left, $jobs)),
            'stock' => $stock($jobs[0]),
        ];

        return $found === ['orders' => array_fill(0, SEATS, 1), 'lines left in the baskets' => 0, 'stock' => [34, 34]] ? '' : json_encode($found);
    },
    control: false);

$race->finish();
