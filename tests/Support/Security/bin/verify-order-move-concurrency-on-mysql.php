<?php

/**
 * SEVERAL REQUESTS ON ONE ORDER AT THE SAME INSTANT, ON A REAL MySQL OR MariaDB SERVER.
 * =================================================================================================
 *
 * WHAT WENT WRONG. Every door that moves an order read it, decided, and wrote. Two cancels of one
 * pending order both read "pending", so both put the goods back and the stock came back twice. A
 * "shipped" that was judged before a cancel landed brought the cancelled order back to life, with its
 * goods already on the shelf. The refund request had the same shape: accepted and rejected at once,
 * or paid out and rejected at once.
 *
 * WHY THIS IS NOT IN THE SUITE. The suite runs on SQLite, which has one writer at a time and where
 * `lockForUpdate()` compiles to nothing. `tests/Feature/Commerce/TwoRequestsOnOneOrderTest.php`
 * shows what each door does when somebody else's change landed in between. Only a real server can
 * show that the row lock lets nothing in between.
 *
 * WHAT IT DOES. Eight processes, each a booted application with its own connection, wait at a
 * barrier and then go through the REAL doors with the same order: the shipped merchant app's routes
 * and the courier's webhook over the HTTP kernel, the panel's controllers, the refund screen, the
 * exchange. The cache store is `database`, as in production. After every round the TABLES are read:
 * the goods credited once, a cancelled order still cancelled, the money paid out once.
 *
 * THE CONTROL ARM, AND IT MUST KEEP FAILING. The same rounds are first played with one thing
 * changed: the words `for update` are taken out of every statement, and a `Cache::lock()` is given to
 * everybody. Then the same doors do credit
 * the goods twice. If a control ever comes out right, the processes no longer meet each other, and
 * the rounds with the lock prove nothing either.
 *
 * USAGE (it also runs from `run-mysql-verifications.sh`, and takes about a minute)
 *   ORDERMOVE_MYSQL_SOCKET=/run/mysqld/mysqld.sock ORDERMOVE_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-order-move-concurrency-on-mysql.php
 *
 *   Over TCP: ORDERMOVE_MYSQL_HOST, _PORT and _PASSWORD. ORDERMOVE_ROUNDS plays more rounds.
 *
 * It creates and drops its own database and refuses a name without `verify` in it. NEVER point it at
 * a development or production server. No mail and no request leaves this machine.
 */

use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderExchange;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Security\MysqlRace;

const SEATS = 8;
const COURIER_SECRET = 'courier-secret-for-this-run';

require __DIR__ . '/../../../../vendor/autoload.php';

$race = new MysqlRace('ORDERMOVE');
$app = $race->boot();

// =================================================================================================
//  A SEAT: one process that does what the parent tells it, at the instant the parent names
// =================================================================================================

if ($race->isSeat) {
    Mail::fake();
    Http::preventStrayRequests();

    $merchantId = (int) getenv('ORDERMOVE_MERCHANT');
    $token = (string) getenv('ORDERMOVE_TOKEN');

    $signedIn = function () use ($merchantId): User {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $merchant = User::find($merchantId);
        Auth::guard('web')->setUser($merchant);

        return $merchant;
    };

    $panel = function (string $controller, string $method, array $input, int $id) use ($app, $signedIn): string {
        $signedIn();
        $request = Request::create('/', 'POST', $input, [], [], [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json',
        ]);
        $request->setLaravelSession($app->make('session.store'));
        $route = (new Route('POST', '/', []))->bind($request);
        $route->setParameter('id', $id);
        $request->setRouteResolver(fn () => $route);
        $app->instance('request', $request);
        Facade::clearResolvedInstance('request');

        $response = (new $controller())->{$method}($request, $id);

        return $response->getStatusCode() . ' ' . $response->getContent();
    };

    $app98 = fn (string $uri, array $body): string => MysqlRace::post("/api/admin/{$uri}", $body, ['HTTP_AUTHORIZATION' => "Bearer {$token}"]);
    $courier = fn (array $body): string => MysqlRace::post('/api/delivery-syria/orders/update-status', $body, [
        'HTTP_X_PLATFORM' => 'deliverysyria', 'HTTP_AUTHORIZATION' => 'Bearer ' . COURIER_SECRET,
    ]);
    $refund = fn (string $method, array $input, int $order): string => $panel(OrderRefundController::class, $method, $input, $order);

    $doors = [
        'app cancel' => fn ($f) => $app98('orders/update-status', ['product_order_id' => $f['ref'], 'delivered_status' => 2]),
        'app confirm' => fn ($f) => $app98('orders/update-status', ['product_order_id' => $f['ref'], 'delivered_status' => 4]),
        'app ship' => fn ($f) => $app98('orders/update-status', ['product_order_id' => $f['ref'], 'delivered_status' => 6]),
        'app cancel button' => fn ($f) => $app98('order-cancel', ['order_id' => $f['order']]),
        'courier cancel' => fn ($f) => $courier(['product_order_id' => $f['ref'], 'status' => 2]),
        'courier ship' => fn ($f) => $courier(['product_order_id' => $f['ref'], 'status' => 6]),
        'panel cancel' => fn ($f) => $panel(OrderController::class, 'order_status_change', ['delivered' => 'cancel'], $f['order']),
        'panel confirm' => fn ($f) => $panel(OrderController::class, 'order_status_change', ['delivered' => 'confirmed'], $f['order']),
        'panel delivered' => fn ($f) => $panel(OrderController::class, 'updateStatus', [], $f['order']),
        'return approved' => fn ($f) => $panel(OrderController::class, 'order_return_request', ['id' => $f['order'], 'status' => 2], $f['order']),
        'line returned' => function ($f) use ($signedIn) {
            $signedIn();

            return '200 ' . json_encode(Order::product_return(['product_id' => $f['product'], 'variant_id' => 0, 'order_id' => $f['order']]));
        },
        'refund accepted' => fn ($f) => $refund('updateRefundStatus', ['refund_id' => $f['refund']], $f['order']),
        'refund rejected' => fn ($f) => $refund('CancelRefundStatus', ['refund_id' => $f['refund'], 'subtotal' => 200], $f['order']),
        'refund restocked' => fn ($f) => $refund('RefundStock', ['refundId' => $f['refund']], $f['order']),
        'refund paid' => fn ($f) => $refund('RefundAmonut', ['refundId' => $f['refund'], 'refund_amount' => $f['asks'], 'isTrendingChecked' => 'false'], $f['order']),
        'other refund paid' => fn ($f) => $refund('RefundAmonut', ['refundId' => $f['other'], 'refund_amount' => $f['asks'], 'isTrendingChecked' => 'false'], $f['order']),
        'exchanged' => function ($f) use ($signedIn) {
            $merchant = $signedIn();
            [$state, , $reason] = OrderExchange::record(Order::find($f['order']), [
                'product_id' => $f['product'], 'variant_id' => 0, 'replacement_product_id' => $f['replacement'],
                'replacement_variant_id' => 0, 'replacement_price' => '130.00', 'units' => 1,
            ], $merchant);

            return "200 {$state}: {$reason}";
        },
    ];

    $race->serve(fn (array $job): string => $doors[$job['door']]($job['fixture']));
}

// =================================================================================================
//  THE PARENT
// =================================================================================================

$exit = $app->make(Illuminate\Contracts\Console\Kernel::class)->call('migrate', ['--force' => true]);
$race->check('the real migrations build the database', $exit === 0);

// -------------------------------------------------------------------------------------------------
//  One merchant, one store
// -------------------------------------------------------------------------------------------------

$merchant = User::forceCreate([
    'name' => 'Merchant', 'email' => 'merchant@example.test', 'password' => 'x', 'type' => 'admin',
    'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(), 'deliverysyria_secret' => COURIER_SECRET,
]);
$store = Store::forceCreate([
    'name' => 'Raced store', 'email' => 'store@example.test', 'theme_id' => 'stylique', 'slug' => 'raced-store',
    'default_language' => 'en', 'created_by' => $merchant->id, 'is_active' => 1,
]);
$merchant->forceFill(['current_store' => $store->id])->save();

$role = Role::forceCreate([
    'name' => 'raced-role', 'display_name' => 'Role', 'guard_name' => 'web', 'created_by' => $merchant->id, 'store_id' => $store->id,
]);

foreach (['Manage Order', 'Manage Order Refund Request'] as $name) {
    $role->givePermission(Permission::firstOrCreate(['name' => $name], ['display_name' => $name]));
}

$merchant->addRole($role);

$wallet = (int) DB::table('store_wallets')->insertGetId(['store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()]);

DB::table('order_refund_settings')->insert([
    'name' => 'manage_stock', 'is_active' => 1, 'user_id' => $merchant->id, 'store_id' => $store->id,
    'created_at' => now(), 'updated_at' => now(),
]);

$token = $merchant->createToken('auth_token')->plainTextToken;

$race->seat(SEATS, ['ORDERMOVE_MERCHANT' => (string) $merchant->id, 'ORDERMOVE_TOKEN' => $token]);

// -------------------------------------------------------------------------------------------------
//  What is raced
// -------------------------------------------------------------------------------------------------

$product = fn (int $stock): int => (int) DB::table('products')->insertGetId([
    'name' => 'Scarf', 'slug' => 'scarf-' . bin2hex(random_bytes(6)), 'price' => 100, 'sale_price' => 100,
    'product_stock' => $stock, 'track_stock' => 1, 'variant_product' => 0, 'status' => 1,
    'store_id' => $store->id, 'created_by' => $merchant->id, 'created_at' => now(), 'updated_at' => now(),
]);

/** An order of three scarves that have left the shelf, where seven are left. */
$sold = function (int $status, array $line = [], array $columns = []) use ($product, $store): array {
    $scarf = $product(7);
    $ref = 'RACE-' . bin2hex(random_bytes(6));
    $order = (int) DB::table('orders')->insertGetId(array_merge([
        'product_order_id' => $ref, 'order_date' => now(), 'store_id' => $store->id, 'customer_id' => 0, 'is_guest' => 0,
        'delivered_status' => $status, 'return_status' => 0, 'payment_type' => 'cod', 'payment_status' => 'Unpaid',
        'product_id' => (string) $scarf, 'product_price' => 300, 'delivery_price' => 0, 'tax_price' => 0,
        'coupon_price' => 0, 'final_price' => 300, 'currency_code' => 'USD',
        'product_json' => json_encode([array_merge([
            'product_id' => $scarf, 'variant_id' => 0, 'name' => 'Scarf', 'qty' => 3, 'price' => 100,
            'orignal_price' => 100, 'final_price' => 300, 'return' => 0,
        ], $line)]),
        'created_at' => now(), 'updated_at' => now(),
    ], $columns));

    return ['order' => $order, 'ref' => $ref, 'product' => $scarf];
};

/** A paid, delivered order whose shopper asked to give some of the scarves back. As the shop's own
    form does it, the units have left the line, and the total waits for the refund to be paid out. */
$requested = function (string $state, int $units = 1) use ($sold, $product, $store, $wallet): array {
    $f = $sold(1, ['qty' => 3 - $units, 'final_price' => 300 - 100 * $units, 'refunded_qty' => $units, 'refunded_value' => 100 * $units], [
        'payment_status' => 'Paid',
    ]);
    DB::table('store_order_financials')->insert([
        'order_id' => $f['order'], 'store_id' => $store->id, 'wallet_id' => $wallet, 'paid_amount' => 300, 'payment_status' => 'paid',
    ]);
    $request = fn (): int => (int) DB::table('order_refunds')->insertGetId([
        'order_id' => $f['order'], 'store_id' => $store->id, 'refund_status' => $state, 'refund_reason' => 'Other',
        'product_refund_id' => json_encode([['product_refund_id' => $f['product'], 'return_price' => (string) (100 * $units), 'quantity' => $units]]),
        'product_refund_price' => 100 * $units, 'refund_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $f + ['asks' => 100 * $units, 'refund' => $request(), 'other' => $request(), 'replacement' => $product(5)];
};

$status = fn (array $f): int => (int) DB::table('orders')->where('id', $f['order'])->value('delivered_status');
$stock = fn (array $f): int => (int) DB::table('products')->where('id', $f['product'])->value('product_stock');
$line = fn (array $f): array => json_decode((string) DB::table('orders')->where('id', $f['order'])->value('product_json'), true)[0];
$state = fn (array $f): string => (string) DB::table('order_refunds')->where('id', $f['refund'])->value('refund_status');

/** Does the order say what the request's state says? One scarf of three was asked back. */
$agrees = function (array $f) use ($state, $line): bool {
    $units = (int) $line($f)['qty'];
    $price = (float) DB::table('orders')->where('id', $f['order'])->value('final_price');
    $paid = (float) DB::table('order_refunds')->where('id', $f['refund'])->value('refund_amount');

    return match ($state($f)) {
        'Cancel' => [$units, $price, $paid] === [3, 300.0, 0.0],
        'Refunded' => [$units, $price, $paid] === [2, 200.0, 100.0],
        default => [$units, $price, $paid] === [2, 300.0, 0.0],
    };
};

$describe = fn (array $f): string => json_encode([
    'status' => $status($f), 'stock' => $stock($f), 'units on the order' => $line($f)['qty'],
    'requests' => DB::table('order_refunds')->where('order_id', $f['order'])->pluck('refund_amount', 'refund_status'),
    'exchanges' => DB::table('order_exchanges')->where('original_order_id', $f['order'])->count(),
]);

/* Each race: what it is called, who takes part, on what, and when the tables are right. */
$races = [
    [
        'eight cancels of one order put its goods back once',
        ['app cancel', 'app cancel button', 'panel cancel', 'courier cancel', 'app cancel', 'app cancel button', 'panel cancel', 'courier cancel'],
        fn () => $sold(0),
        fn ($f) => $status($f) === 2 && $stock($f) === 10,
    ],
    [
        'an order that was cancelled while others moved it on is cancelled with its goods back, or neither',
        ['app cancel', 'app ship', 'app cancel button', 'app confirm', 'panel cancel', 'courier ship', 'panel delivered', 'panel confirm'],
        fn () => $sold(0),
        fn ($f) => $status($f) !== 0 && ($status($f) === 2) === ($stock($f) === 10) && in_array($stock($f), [7, 10], true),
    ],
    [
        'a return approved for the order and for its line at once puts the goods back once',
        ['return approved', 'line returned', 'return approved', 'line returned', 'return approved', 'line returned', 'return approved', 'line returned'],
        fn () => $sold(1, [], ['return_status' => 1]),
        fn ($f) => $stock($f) === 10,
    ],
    [
        'a request accepted and rejected at once has one answer, and the order agrees with it',
        ['refund accepted', 'refund rejected', 'refund accepted', 'refund rejected', 'refund accepted', 'refund rejected', 'refund accepted', 'refund rejected'],
        fn () => $requested('Processing'),
        fn ($f) => $state($f) !== 'Processing' && $agrees($f),
    ],
    [
        'a request paid out, rejected and restocked at once is paid or rejected, never both',
        ['refund paid', 'refund rejected', 'refund restocked', 'refund paid', 'refund rejected', 'refund restocked', 'refund paid', 'refund rejected'],
        fn () => $requested('Accept'),
        fn ($f) => $state($f) !== 'Accept' && $agrees($f) && in_array($stock($f), [7, 8], true),
    ],
    [
        'two requests for a whole order, paid out at once, give back what was paid and no more',
        ['refund paid', 'other refund paid', 'refund paid', 'other refund paid', 'refund paid', 'other refund paid', 'refund paid', 'other refund paid'],
        fn () => $requested('Accept', 3),
        fn ($f) => (float) DB::table('order_refunds')->where('order_id', $f['order'])->where('refund_status', 'Refunded')->sum('refund_amount') === 300.0,
    ],
    [
        'goods exchanged while their refund is accepted or rejected are settled one way only',
        ['exchanged', 'refund accepted', 'exchanged', 'refund rejected', 'exchanged', 'refund accepted', 'exchanged', 'refund rejected'],
        fn () => $requested('Processing'),
        fn ($f) => $agrees($f)
            && DB::table('order_exchanges')->where('original_order_id', $f['order'])->count() === ($state($f) === 'Processing' ? 1 : 0),
    ],
];

// -------------------------------------------------------------------------------------------------
//  The race itself
// -------------------------------------------------------------------------------------------------

$rounds = max(1, (int) (getenv('ORDERMOVE_ROUNDS') ?: 12));

foreach ($races as [$claim, $doors, $fixture, $right]) {
    $race->prove(
        $claim,
        $rounds,
        function () use ($doors, $fixture): array {
            $f = $fixture();

            return array_map(fn (string $door): array => ['door' => $door, 'fixture' => $f], $doors);
        },
        fn (array $jobs): string => $right($jobs[0]['fixture']) ? '' : $describe($jobs[0]['fixture'])
    );
}

/* Different orders for the same goods, their lines in opposite order. Nothing to decide here, but
   the doors now hold an order while they reach for the stock, so they could wait for each other. */
$race->prove(
    'eight orders for the same goods, cancelled at once, all put them back',
    $rounds,
    function () use ($product, $sold): array {
        $goods = [$product(0), $product(0)];
        $jobs = [];

        foreach (['app cancel', 'app cancel button', 'panel cancel', 'courier cancel', 'app cancel button', 'app cancel', 'courier cancel', 'panel cancel'] as $i => $door) {
            $lines = array_map(fn (int $id): array => ['product_id' => $id, 'variant_id' => 0, 'name' => 'Scarf', 'qty' => 1, 'price' => 100, 'final_price' => 100, 'return' => 0],
                $i % 2 === 0 ? $goods : array_reverse($goods));
            $jobs[] = ['door' => $door, 'goods' => $goods, 'fixture' => $sold(0, [], ['product_json' => json_encode($lines)])];
        }

        return $jobs;
    },
    function (array $jobs) use ($status): string {
        $back = DB::table('products')->whereIn('id', $jobs[0]['goods'])->pluck('product_stock')->map(fn ($n) => (int) $n)->all();
        $statuses = array_map(fn (array $job): int => $status($job['fixture']), $jobs);

        return $back === [SEATS, SEATS] && array_unique($statuses) === [2] ? '' : json_encode(['stock' => $back, 'statuses' => $statuses]);
    },
    control: false
);

$race->finish();
