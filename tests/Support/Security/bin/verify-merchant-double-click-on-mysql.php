<?php

/**
 * ONE CLICK THAT ARRIVES TWICE, AND ONE LAST PLACE FOR SEVERAL, ON A REAL MySQL OR MariaDB SERVER.
 * =================================================================================================
 *
 * WHAT WENT WRONG. Each of these doors read a row, judged it and wrote it back:
 *   - a store's change of currency converted the prices and the wallet once per click;
 *   - an order given to a driver recorded one commission per click;
 *   - a plan for two stores or two staff accounts let eight more in at once;
 *   - 47 of 48 plan requests that were accepted twice recorded two paid orders, and a bank transfer that was approved
 *     twice could give two months;
 *   - a plan coupon with one use gave several plans, and a shop's coupon with one use discounted eight orders.
 *
 * WHY THIS IS NOT IN THE SUITE. SQLite, which the suite runs on, has one writer at a time and no row locks. The tests of
 * these doors stage the second click by hand (`TwoRequestsForTheLastPlaceTest`, `PlanDecidedOnceTest`,
 * `CouponTakenMeanwhileTest`, `DeliveryCommissionIdempotencyTest`, `ApiCurrencyWriterMatchesTheWebWriterTest`).
 *
 * WHAT IT DOES. Eight processes, each a booted application with its own connection, wait for the same instant and then
 * send the same request through the whole application. After every round the tables are read. Each race is first played
 * with the words `for update` taken out of every statement, until a round goes wrong.
 *
 * USAGE (it also runs from `run-mysql-verifications.sh`, and takes about a minute)
 *   DOUBLECLICK_MYSQL_SOCKET=/run/mysqld/mysqld.sock DOUBLECLICK_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-merchant-double-click-on-mysql.php
 *
 *   Over TCP: DOUBLECLICK_MYSQL_HOST, _PORT and _PASSWORD. DOUBLECLICK_ROUNDS plays more rounds.
 *
 * It creates and drops its own database and refuses a name without `verify` in it. NEVER point it at a development or
 * production server. No mail and no request leaves this machine.
 */

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\PlanCoupon;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Security\MysqlRace;

const SEATS = 8;

require __DIR__ . '/../../../../vendor/autoload.php';

$race = new MysqlRace('DOUBLECLICK');
$app = $race->boot();

if ($race->isSeat) {
    Mail::fake();
    Http::preventStrayRequests();
    $app->make(HttpKernel::class)->bootstrap();

    $race->serve(fn (array $job): string => match (true) {
        isset($job['token']) => MysqlRace::post($job['door'], $job['send'], ['HTTP_AUTHORIZATION' => 'Bearer ' . $job['token']]),
        isset($job['shopper']) => MysqlRace::form('customers', Customer::withoutGlobalScopes()->find($job['shopper']), $job['door'], $job['send']),
        default => MysqlRace::form('web', User::find($job['user']), $job['door'], $job['send'], $job['method'] ?? 'POST'),
    });
}

Artisan::call('migrate', ['--force' => true]);

/* A super admin is sent to the updater while a module has a migration that did not run. */
collect([...glob(base_path('database/migrations/*.php')), ...glob(base_path('packages/workdo/*/src/[Dd]atabase/[Mm]igrations/*.php'))])
    ->map(fn (string $path): string => basename($path, '.php'))->unique()->diff(DB::table('migrations')->pluck('migration'))->chunk(200)
    ->each(fn ($names) => DB::table('migrations')->insert($names->map(fn (string $name): array => ['migration' => $name, 'batch' => 99])->values()->all()));

// -------------------------------------------------------------------------------------------------
//  Who and what there is
// -------------------------------------------------------------------------------------------------

$plan = fn (string $name, int $price): Plan => Plan::forceCreate([
    'name' => $name, 'price' => $price, 'duration' => 'Month', 'themes' => 'stylique', 'max_stores' => 2, 'max_products' => -1, 'max_users' => 2,
    'storage_limit' => 100, 'shipping_method' => 'off', 'is_disable' => 1,
]);
$small = $plan('Small', 0);
$gold = $plan('Gold', 30);
$may = array_map(fn (string $name) => Permission::firstOrCreate(['name' => $name], ['display_name' => $name]), ['Manage Order', 'Create User']);

/** A merchant with a store and a member of staff. */
$account = function (string $type = 'admin') use ($small, $may): array {
    static $n = 0;
    $n++;
    $merchant = User::forceCreate([
        'name' => "M{$n}", 'email' => "m{$n}@example.test", 'type' => $type, 'password' => 'x', 'created_by' => $type === 'admin' ? 1 : 0, 'is_active' => 1,
        'email_verified_at' => now(), 'plan_id' => $small->id, 'plan_expire_date' => now()->addDays(3)->toDateString(), 'requested_plan' => 0,
    ]);
    $store = Store::forceCreate([
        'name' => "S{$n}", 'slug' => "s{$n}", 'email' => "s{$n}@example.test", 'created_by' => $merchant->id, 'theme_id' => 'stylique', 'is_active' => 1, 'default_language' => 'en',
    ]);
    $merchant->forceFill(['current_store' => $store->id])->save();
    $role = fn (string $name): Role => Role::forceCreate(['name' => $name . $n, 'display_name' => $name, 'guard_name' => 'web', 'created_by' => $merchant->id, 'store_id' => $store->id]);
    $owner = $role('owner');
    array_map(fn (Permission $permission) => $owner->givePermission($permission), $may);
    $merchant->addRole($owner);
    $cashier = $role('cashier');
    User::forceCreate(['name' => 'First', 'email' => "first{$n}@example.test", 'type' => $cashier->name, 'password' => 'x', 'created_by' => $merchant->id, 'is_active' => 1]);

    foreach ([
        'defult_currancy' => 'USD', 'CURRENCY_NAME' => 'USD', 'defult_currancy_symbol' => '$', 'CURRENCY' => '$',
        'stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]',
    ] as $name => $value) {
        DB::table('settings')->insert(['name' => $name, 'value' => $value, 'created_by' => $merchant->id, 'store_id' => $store->id]);
    }

    return [$merchant, $store, $cashier];
};
[$operator] = $account('super admin');

$form = fn (User $user, string $uri, array $send): array => ['user' => $user->id, 'door' => $uri, 'send' => $send];
$phone = fn (User $user, Store $store, string $uri, array $send): array => [
    'token' => $user->createToken('t')->plainTextToken, 'door' => "/api/admin/{$uri}?store_id={$store->id}", 'send' => $send,
];
/** Half of the seats use the panel, and the other half the merchant's app. */
$both = fn (array $panel, array $app): array => array_map(fn (int $i): array => $i % 2 ? $app : $panel, range(0, SEATS - 1));
$count = fn (string $table, array $where): int => DB::table($table)->where($where)->count();
$is = fn (mixed $found, mixed $right, string $what): string => $found == $right ? '' : "{$what}: {$found} instead of {$right}";

$rounds = (int) (getenv('DOUBLECLICK_ROUNDS') ?: 4);
// A raw curl, should a seat ever make one, goes to a closed port of this machine.
$race->seat(SEATS, array_fill_keys(['HTTPS_PROXY', 'HTTP_PROXY', 'https_proxy', 'http_proxy', 'ALL_PROXY', 'all_proxy'], 'http://127.0.0.1:9'));

// -------------------------------------------------------------------------------------------------
//  A click that arrives several times
// -------------------------------------------------------------------------------------------------

/* Without a control: one transaction, even with no lock in it, reads the currency and the prices of one moment, and eight of
   them write the same figures. The code before had none, and clicks 60 ms apart converted 10 stores of 10 twice. */
$race->prove('a store changes its currency once', $rounds, function () use (&$store, $account, $form, $phone, $both): array {
    [$merchant, $store] = $account();
    $row = ['store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()];
    foreach (['USD' => 1, 'SYP' => 13000] as $code => $rate) {
        DB::table('currency_rates')->insert($row + ['currency_code' => $code, 'currency_name' => $code, 'symbol' => $code, 'rate_per_usd' => $rate, 'is_active' => 1]);
    }
    DB::table('store_wallets')->insert($row + ['currency_code' => 'USD', 'available_balance' => 100, 'total_income' => 100]);
    DB::table('products')->insert($row + [
        'name' => 'P', 'slug' => 'p', 'price' => 10, 'sale_price' => 10, 'cost_price' => 5, 'product_stock' => 5, 'track_stock' => 1, 'variant_product' => 0,
        'status' => 1, 'created_by' => $merchant->id,
    ]);

    $jobs = $both(
        $form($merchant, '/currency-settings', ['defult_currancy' => 'SP-SYP']),
        $phone($merchant, $store, 'updateCurrencyApi', ['defult_currancy' => 'SYP', 'defult_currancy_symbol' => 'SP']),
    );

    return array_map(fn (array $job, int $i): array => ['after' => $i * 0.03] + $job, $jobs, array_keys($jobs));
}, function () use (&$store, $is): string {
    return $is(DB::table('products')->where('store_id', $store->id)->value('price'), 130000, 'price')
        . $is(DB::table('store_wallets')->where('store_id', $store->id)->value('available_balance'), 1300000, 'wallet');
}, control: false);

$race->prove('an order earns its driver one commission', $rounds, function () use (&$order, $account, $form, $phone, $both): array {
    [$merchant, $store] = $account();
    $row = ['store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()];
    DB::statement('SET FOREIGN_KEY_CHECKS=0'); // the shipping zone wants a country and a region, which nobody reads here
    $method = DB::table('shipping_methods')->insertGetId($row + ['method_name' => 'Local pickup', 'method_type' => 'local_pickup', 'zone_id' => 1, 'cost' => 20]);
    DB::statement('SET FOREIGN_KEY_CHECKS=1');
    $driver = DB::table('delivery_boys')->insertGetId($row + [
        'name' => 'D', 'email' => "d{$store->id}@example.test", 'password' => 'x', 'contact' => '1', 'created_by' => $merchant->id, 'is_commission_enabled' => 1, 'commission_percentage' => 10,
    ]);
    $order = DB::table('orders')->insertGetId($row + [
        'product_order_id' => 'D-' . bin2hex(random_bytes(6)), 'order_date' => now(), 'customer_id' => 0, 'is_guest' => 0, 'delivered_status' => 0, 'return_status' => 0,
        'payment_type' => 'cod', 'payment_status' => 'Unpaid', 'product_id' => '1', 'product_json' => '[]', 'product_price' => 100, 'delivery_price' => 20, 'tax_price' => 0,
        'coupon_price' => 0, 'final_price' => 120, 'currency_code' => 'USD', 'delivery_id' => $method,
    ]);
    $send = ['order_id' => $order, 'delivery_boy' => $driver];

    return $both($form($merchant, '/order-assign', $send), $phone($merchant, $store, 'assignOrders', $send));
}, function () use (&$order, $count, $is): string {
    return $is($count('delivery_earnings', ['order_id' => $order]), 1, 'commissions');
});

$row = fn (User $merchant): array => ['user_id' => $merchant->id, 'plan_id' => $gold->id, 'created_at' => now(), 'updated_at' => now()];

$race->prove('a plan request is accepted once', $rounds, function () use (&$merchant, $account, $form, $operator, $row): array {
    [$merchant] = $account();
    $request = DB::table('plan_requests')->insertGetId($row($merchant) + ['duration' => 'Month']);

    return array_fill(0, SEATS, ['method' => 'GET'] + $form($operator, "/request-response/{$request}/1", []));
}, function () use (&$merchant, $count, $is): string {
    return $is($count('plan_orders', ['user_id' => $merchant->id]), 1, 'paid orders');
});

$race->prove('a bank transfer is approved or rejected, and once', $rounds, function () use (&$transfer, $account, $form, $operator, $row, $gold): array {
    $transfer = DB::table('plan_orders')->insertGetId($row($account()[0]) + [
        'order_id' => 'B' . bin2hex(random_bytes(8)), 'plan_name' => $gold->name, 'price' => 30, 'price_currency' => 'USD', 'txn_id' => '',
        'payment_status' => 'Pending', 'payment_type' => 'Bank Transfer',
    ]);

    return array_map(fn (int $i): array => $form($operator, ($i % 4 ? '/order_approve/' : '/order_reject/') . $transfer, []), range(0, SEATS - 1));
}, function () use (&$transfer, $is, $gold): string {
    $order = DB::table('plan_orders')->find($transfer);
    $plan = (int) DB::table('users')->where('id', $order->user_id)->value('plan_id');

    // Each answer writes one line. A transfer may be approved after it was rejected, and not the other way round.
    return $is(DB::table('audit_logs')->where('action', 'plan_order_approved')->where('subject_id', $transfer)->count(), $order->payment_status === 'Approved' ? 1 : 0, 'approvals')
        . ($order->payment_status === 'Approved' ? $is($plan, $gold->id, 'plan') : '');
});

// -------------------------------------------------------------------------------------------------
//  One place left, and several who want it
// -------------------------------------------------------------------------------------------------

$race->prove('a plan for two stores has two', $rounds, function () use (&$merchant, $account, $form, $phone): array {
    [$merchant, $store] = $account();

    return array_map(fn (int $i): array => $i % 2
        ? $phone($merchant, $store, 'createStoreApi', ['storename' => "More {$merchant->id} {$i}"])
        : $form($merchant, '/stores', ['storename' => "More {$merchant->id} {$i}"]), range(0, SEATS - 1));
}, function () use (&$merchant, $count, $is): string {
    return $is($count('stores', ['created_by' => $merchant->id, 'is_active' => 1]), 2, 'stores');
});

$race->prove('a plan for two staff accounts has two', $rounds, function () use (&$merchant, $account, $form): array {
    [$merchant, , $cashier] = $account();

    return array_map(fn (int $i): array => $form($merchant, '/users', [
        'name' => "U{$i}", 'email' => "u{$merchant->id}-{$i}@example.test", 'password' => 'Secret-123', 'role' => $cashier->id,
    ]), range(0, SEATS - 1));
}, function () use (&$merchant, $count, $is): string {
    return $is($count('users', ['created_by' => $merchant->id, 'is_active' => 1]), 2, 'staff accounts');
});

$race->prove('a plan coupon with one use gives one plan', $rounds, function () use (&$coupon, $account, $form, $gold): array {
    $code = 'FREE' . bin2hex(random_bytes(4));
    $coupon = PlanCoupon::forceCreate(['name' => $code, 'code' => $code, 'discount' => 100, 'limit' => 1, 'is_active' => 1])->id;

    return array_map(fn (int $i): array => $form($account()[0], $i % 2 ? '/plan-stripe-payment' : '/plan-pay-with-paytm', [
        'plan_id' => Crypt::encrypt($gold->id), 'coupon' => $code,
    ]), range(0, SEATS - 1));
}, function (array $jobs) use (&$coupon, $count, $gold, $is): string {
    return $is(DB::table('users')->whereIn('id', array_column($jobs, 'user'))->where('plan_id', $gold->id)->count(), 1, 'plans')
        . $is($count('plan_user_coupons', ['coupon_id' => $coupon]), 1, 'uses');
});

DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'S', 'created_at' => now(), 'updated_at' => now()]);
DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'D', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'D', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

$race->prove('a coupon of a shop with one use discounts one order', $rounds, function () use (&$store, $account): array {
    [$merchant, $store] = $account();
    $product = Product::forceCreate([
        'name' => 'p', 'slug' => 'p', 'product_stock' => 5000, 'track_stock' => 0, 'variant_product' => 0, 'price' => 100, 'sale_price' => 100,
        'status' => 1, 'stock_status' => 'in_stock', 'store_id' => $store->id, 'created_by' => $merchant->id,
    ]);
    DB::table('coupons')->insert([
        'coupon_name' => 'ONCE', 'coupon_code' => 'ONCE', 'coupon_type' => 'flat', 'discount_amount' => 50, 'coupon_limit' => 1, 'coupon_limit_user' => 1,
        'coupon_expiry_date' => now()->addYear()->toDateString(), 'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return array_map(function (int $i) use ($store, $product): array {
        $shopper = Customer::forceCreate([
            'first_name' => 'A', 'last_name' => 'B', 'email' => "c{$store->id}-{$i}@example.test", 'mobile' => "5550{$store->id}{$i}", 'password' => 'x',
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
        Cart::forceCreate(['customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1, 'price' => 100, 'store_id' => $store->id]);

        return ['shopper' => $shopper->id, 'door' => "/{$store->slug}/process-order", 'send' => [
            'slug' => $store->slug, 'store_id' => $store->id, 'customer_id' => $shopper->id, 'payment_type' => 'cod', 'coupon_code' => 'ONCE',
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => $shopper->email, 'billing_user_telephone' => '123', 'billing_company_name' => '',
                'billing_address' => 'x', 'billing_postecode' => '1', 'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
                'delivery_address' => 'x', 'delivery_postcode' => '1', 'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ]];
    }, range(0, SEATS - 1));
}, function () use (&$store, $is): string {
    return $is(DB::table('orders')->where('store_id', $store->id)->where('coupon_price', '>', 0)->count(), 1, 'discounted orders');
});

$race->finish();
