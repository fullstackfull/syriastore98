<?php

/**
 * POINTS AND COMMISSIONS AT THE SAME INSTANT, ON A REAL MySQL OR MariaDB SERVER.
 * =================================================================================================
 *
 * WHAT WENT WRONG. A shopper's points, and the commission of the person who sent them, were read, judged and
 * written back. Eight clicks on "turn my points into a discount" turned 20 balances into 58 coupons. One payment
 * confirmed twice could earn two commissions, and an order given up twice could take them back twice, out of what
 * the referrer had earned with other orders.
 *
 * WHY THIS IS NOT IN THE SUITE. SQLite, which the suite runs on, has one writer at a time and no row locks.
 * `tests/Feature/Commerce/LostTransactionTest.php` shows there which rows are locked, and when; what the locks are
 * good for shows only here.
 *
 * WHAT IT DOES. Eight processes, each a booted application with its own connection, wait for the same instant and
 * then pay, cancel, return or spend. After every round the tables are read. Each race is first played with the
 * words `for update` taken out of every statement, until a round goes wrong.
 *
 * USAGE (it also runs from `run-mysql-verifications.sh`, and takes about a minute)
 *   REWARDS_MYSQL_SOCKET=/run/mysqld/mysqld.sock REWARDS_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-reward-concurrency-on-mysql.php
 *
 *   Over TCP: REWARDS_MYSQL_HOST, _PORT and _PASSWORD. REWARDS_ROUNDS plays more rounds.
 *
 * It creates and drops its own database and refuses a name without `verify` in it. NEVER point it at a development
 * or production server. No mail and no request leaves this machine.
 */

use App\Models\Order;
use App\Models\Permission;
use App\Models\Store;
use App\Models\User;
use App\Support\Loyalty\LoyaltyBalance;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Security\MysqlRace;

const SEATS = 8;

require __DIR__ . '/../../../../vendor/autoload.php';

$race = new MysqlRace('REWARDS');
$app = $race->boot();

if ($race->isSeat) {
    Mail::fake();
    Http::preventStrayRequests();

    // As the merchant's button does it: read the order, set the word, save. The rewards hang on that save.
    $pay = function (array $f, string $state): string {
        $order = Order::find($f['order']);
        $order->payment_status = $state;

        return '200 ' . json_encode($order->save());
    };
    $doors = [
        'paid' => fn (array $f) => $pay($f, 'Paid'),
        'marked as paid in the merchant app' => fn (array $f) => MysqlRace::post('/api/admin/orders/update-status',
            ['product_order_id' => $f['number'], 'payment_status' => 'Paid'], ['HTTP_AUTHORIZATION' => "Bearer {$f['token']}"]),
        'not paid' => fn (array $f) => $pay($f, 'Unpaid'),
        'cancelled' => fn (array $f) => '200 ' . json_encode(Order::order_status_change(['order_id' => $f['order'], 'order_status' => 'cancel'])),
        'first line returned' => fn (array $f) => '200 ' . json_encode(Order::product_return(['order_id' => $f['order'], 'product_id' => $f['products'][0], 'variant_id' => 0])),
        'second line returned' => fn (array $f) => '200 ' . json_encode(Order::product_return(['order_id' => $f['order'], 'product_id' => $f['products'][1], 'variant_id' => 0])),
        'points spent' => fn (array $f) => '200 ' . (LoyaltyProgramme::forStore($f['store'])->redeemFor($f['buyer']) ?? 'refused'),
    ];

    $race->serve(fn (array $job): string => $doors[$job['door']]($job['fixture']));
}

// =================================================================================================
//  A shop that gives points and commissions
// =================================================================================================

$race->check('the real migrations build the database', $app->make(Kernel::class)->call('migrate', ['--force' => true]) === 0);

$owner = User::forceCreate(['name' => 'Merchant', 'email' => 'merchant@example.test', 'password' => 'x', 'type' => 'admin', 'created_by' => 1]);
$store = (int) Store::forceCreate([
    'name' => 'Raced store', 'slug' => 'raced-store', 'email' => 'store@example.test', 'created_by' => $owner->id, 'theme_id' => 'stylique',
])->id;
$owner->forceFill(['current_store' => $store, 'email_verified_at' => now()])->save();
$token = $owner->createToken('t')->plainTextToken;
$owner->givePermission(Permission::firstOrCreate(['name' => 'Manage Order', 'guard_name' => 'web'], ['display_name' => 'Manage Order', 'module' => 'Base', 'created_by' => 1]));
$now = ['created_at' => now(), 'updated_at' => now()];

DB::table('store_wallets')->insert(['store_id' => $store] + $now);
DB::table('affiliate_settings')->insert([
    'percentage' => 10, 'minimum_threshold_amount' => 0, 'is_enable' => 1, 'store_id' => $store, 'created_by' => $owner->id,
]);
LoyaltyProgramme::saveFor($store, 1, true, 1.0, 0.01, 100, 50, 90); // a point for every unit paid, 100 points at least to spend them

$race->seat(SEATS);

$customer = fn (array $columns): int => (int) DB::table('customers')->insertGetId($columns + [
    'first_name' => 'A', 'last_name' => 'B', 'email' => bin2hex(random_bytes(8)) . '@example.test', 'mobile' => '0999000111',
    'password' => 'x', 'store_id' => $store, 'status' => 1, 'register_type' => 'email', 'commission_amount' => 0,
] + $now);

$code = 100000;
/** Somebody who sends shoppers, and has 100 from other orders. */
$referrer = function () use (&$code, $customer): array {
    return ['referrer' => $customer(['affiliate_code' => ++$code, 'commission_amount' => 100]), 'code' => $code];
};
/** A shopper sent by them, with these points from other orders. */
$buyer = function (array $f, int $points = 0) use (&$code, $customer, $store): array {
    $f['buyer'] = $customer(['affiliate_code' => ++$code, 'used_affiliate_code' => $f['code']]);

    if ($points > 0) {
        LoyaltyLedger::record(storeId: $store, customerId: $f['buyer'], kind: LoyaltyLedger::EARN, delta: $points, balanceBefore: 0,
            balanceAfter: $points, source: LoyaltyProgramme::SOURCE, reason: 'other orders');
    }

    return $f + ['store' => $store];
};
/** Two scarves for 300: 30 for the referrer, 300 points for the shopper, both once the order is paid. */
$order = function (array $f, bool $paid = true, int $delivered = 0) use ($store, $owner, $now, $token): array {
    $f += ['token' => $token, 'number' => bin2hex(random_bytes(8))];
    $product = fn (): int => (int) DB::table('products')->insertGetId([
        'name' => 'Scarf', 'slug' => bin2hex(random_bytes(8)), 'price' => 150, 'sale_price' => 150, 'product_stock' => 5, 'track_stock' => 1,
        'variant_product' => 0, 'status' => 1, 'store_id' => $store, 'created_by' => $owner->id,
    ] + $now);
    $f['products'] = [$product(), $product()];
    $f['order'] = (int) DB::table('orders')->insertGetId([
        'product_order_id' => $f['number'], 'order_date' => now(), 'store_id' => $store, 'customer_id' => $f['buyer'], 'is_guest' => 0,
        'delivered_status' => $delivered, 'return_status' => 0, 'payment_type' => 'bank_transfer', 'payment_status' => 'Unpaid',
        'product_price' => 300, 'delivery_price' => 0, 'tax_price' => 0, 'coupon_price' => 0, 'final_price' => 300, 'currency_code' => 'USD',
        'product_id' => implode(',', $f['products']),
        'product_json' => json_encode(array_map(fn (int $id): array => [
            'product_id' => $id, 'variant_id' => 0, 'name' => 'Scarf', 'qty' => 1, 'price' => 150, 'orignal_price' => 150, 'final_price' => 150, 'return' => 0,
        ], $f['products'])),
    ] + $now);

    $paid && Order::find($f['order'])->update(['payment_status' => 'Paid']);

    return $f;
};

// =================================================================================================
//  The races
// =================================================================================================

$commission = fn (array $f): float => round((float) DB::table('customers')->where('id', $f['referrer'])->value('commission_amount'), 2);
$points = fn (array $f): float => round((float) DB::table('loyalty_point_transactions')->where('customer_id', $f['buyer'])->sum('points_delta'), 2);
$clubPoints = fn (array $f): float => round((float) DB::table('customers')->where('id', $f['buyer'])->value(LoyaltyBalance::COLUMN), 2);
$entries = fn (string $kind): callable => fn (array $f): int => DB::table('loyalty_point_transactions')->where('customer_id', $f['buyer'])->where('kind', $kind)->count();

/** Every seat does something with one order; $doors takes turns if there are fewer than seats. */
$together = fn (array $doors, array $f): array => array_map(
    fn (int $seat): array => ['door' => $doors[$seat % count($doors)], 'fixture' => $f],
    range(0, SEATS - 1)
);
/** Every seat does the same thing with an order of its own. */
$each = fn (string $door, array $orders): array => array_map(fn (array $f): array => ['door' => $door, 'fixture' => $f], $orders);
/** What must be in the tables afterwards: each figure and what it has to be. */
$expect = fn (array $figures): callable => function (array $jobs) use ($figures): string {
    $found = array_map(fn (array $figure) => $figure[0]($jobs[0]['fixture']), $figures);
    $wanted = array_map(fn (array $figure) => $figure[1], $figures);

    return $found === $wanted ? '' : json_encode($found) . ' instead of ' . json_encode($wanted);
};

$rounds = max(1, (int) (getenv('REWARDS_ROUNDS') ?: 12));

$race->prove('eight clicks turn one balance into one coupon', $rounds,
    fn () => $together(['points spent'], $buyer($referrer(), 500)),
    $expect(['coupons' => [$entries(LoyaltyLedger::REDEEM), 1], 'points' => [$points, 0.0]]));

$race->prove('one payment, confirmed eight times, earns one commission and its points once', $rounds,
    fn () => $together(['paid'], $order($buyer($referrer()), paid: false)),
    $expect(['commission' => [$commission, 130.0], 'points' => [$points, 300.0]]));

$race->prove('eight orders of one shopper, paid at once, earn one commission between them', $rounds,
    function () use ($each, $order, $buyer, $referrer) {
        $shopper = $buyer($referrer());

        return $each('paid', array_map(fn () => $order($shopper, paid: false), range(1, SEATS)));
    },
    $expect(['commission' => [$commission, 130.0], 'points' => [$points, 300.0 * SEATS]]));

// This door marks the order inside a transaction of its own, which does not see what the others saved after it began.
$race->prove('eight orders of one shopper, marked as paid at once in the merchant app, earn one commission between them', $rounds,
    function () use ($each, $order, $buyer, $referrer) {
        $shopper = $buyer($referrer());

        return $each('marked as paid in the merchant app', array_map(fn () => $order($shopper, paid: false), range(1, SEATS)));
    },
    $expect(['commission' => [$commission, 130.0], 'points' => [$points, 300.0 * SEATS]]));

$race->prove('an order that is cancelled while it is paid keeps nothing', $rounds,
    fn () => $together(['paid', 'cancelled'], $order($buyer($referrer()), paid: false)),
    $expect(['commission' => [$commission, 100.0], 'points' => [$points, 0.0]]));

$race->prove('an order that is cancelled and marked as not paid gives its rewards back once', $rounds,
    fn () => $together(['cancelled', 'not paid'], $order($buyer($referrer(), 500))),
    $expect(['commission' => [$commission, 100.0], 'points' => [$points, 500.0]]));

$race->prove('an order whose two lines are returned gives its commission back once', $rounds,
    fn () => $together(['first line returned', 'second line returned'], $order($buyer($referrer()), delivered: 1)),
    $expect(['commission' => [$commission, 100.0]]));

$race->prove('eight cancelled orders take back no more than their referrer still has', $rounds,
    function () use ($each, $order, $buyer, $referrer, $store, $now) {
        $sender = $referrer();
        $orders = array_map(fn () => $order($buyer($sender)), range(1, SEATS));
        // 100 and eight times 30 were earned; 300 of it was paid out.
        DB::table('transaction_orders')->insert(['req_amount' => 300, 'req_user_id' => $sender['referrer'], 'status' => 2, 'store_id' => $store] + $now);

        return $each('cancelled', $orders);
    },
    $expect(['commission' => [$commission, 300.0]]));

$race->prove('points that are spent while their order is cancelled are gone once', $rounds,
    fn () => $together(['points spent', 'cancelled'], $order($buyer($referrer()))),
    $expect(['points' => [$points, 0.0]]));

// From here on the shop has the vendored module's points, which take the place of the ones above.
foreach (glob(base_path('packages/workdo/RewardClubPoint/src/database/migrations/2024_04_17_10*.php')) as $migration) {
    (require $migration)->up();
}

/** 40 club points for this order, and 60 from others. */
$withClubPoints = function (array $f) use ($store): array {
    DB::table('reward_club_points')->insert(['customer_id' => $f['buyer'], 'order_id' => $f['order'], 'points' => 40, 'store_id' => $store]);
    DB::table('customers')->where('id', $f['buyer'])->update([LoyaltyBalance::COLUMN => 60 + DB::table('reward_club_points')->where('customer_id', $f['buyer'])->sum('points')]);

    return $f;
};

$race->prove('an order that is cancelled and marked as not paid gives its club points back once', $rounds,
    fn () => $together(['cancelled', 'not paid'], $withClubPoints($order($buyer($referrer())))),
    // Two at once would both write 60, and only the history would show it.
    $expect(['club points' => [$clubPoints, 60.0], 'entries in the history' => [$entries(LoyaltyLedger::REVERSE), 1]]));

$race->prove('eight orders of one shopper, cancelled at once, all give their club points back', $rounds,
    function () use ($each, $order, $buyer, $referrer, $withClubPoints) {
        $shopper = $buyer($referrer());

        return $each('cancelled', array_map(fn () => $withClubPoints($order($shopper)), range(1, SEATS)));
    },
    $expect(['club points' => [$clubPoints, 60.0]]));

$race->finish();
