#!/usr/bin/env php
<?php

/**
 * `ORD-008` — PRINT THE PAYLOAD A SHIPPED FLUTTER CLIENT RECEIVES FOR A PACKED ORDER.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS A SCRIPT AND NOT ONLY A TEST
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `Tests\Contract\Ord008StagedOrderIsUnchangedForOldClientsContractTest` ASSERTS this, which is
 * what keeps it true. This script SHOWS it, which is what a human reviewing the owner's condition
 * — *"Prove compatibility with existing Flutter clients"* — actually wants: the three fields the
 * decision names, printed, beside what the shipped client does with each of them.
 *
 * It is the pattern `tests/Support/Security/bin/` exists for: evidence that is read rather than
 * ratcheted, stating its own preconditions, outside the declared test-outcome set.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * PRECONDITIONS, STATED
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   - run from the repository root: `php tests/Support/Security/bin/show-ord008-staged-order-payload.php`
 *   - it boots the application with the TESTING environment and an in-memory SQLite database, runs
 *     the migrations, and builds its own merchant, store, order and token. It touches no real data
 *     and needs no server.
 *   - `order_fulfilment_stages` must exist, which the migrations provide here. In PRODUCTION it
 *     does not until an owner authorises the migration, and `OrderFulfilment::available()` then
 *     answers false — the payload keeps the three keys with `not_started`, and nothing else moves.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';

putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';

$app->loadEnvironmentFrom('.env.testing');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array',
]);

Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);

use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderFulfilment;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Illuminate\Support\Facades\DB;

$line = static fn (string $t = '') => print($t . "\n");

$merchant = new User();
$merchant->forceFill([
    'name' => 'ORD-008 merchant',
    'email' => 'ord008-evidence@example.test',
    'type' => 'admin',
    'password' => bcrypt('secret'),
    'created_by' => null,
]);
$merchant->save();

/* The same attributes `SecurityTestCase::makeStore()` uses -- `email` is NOT NULL and `theme_id`
   (not `theme_dir`) is the column, both of which this script got wrong first and the engine said so. */
$store = Store::create([
    'name' => 'ORD-008 store',
    'email' => 'ord008-store@example.test',
    'theme_id' => 'stylique',
    'slug' => 'ord008-store',
    'created_by' => $merchant->id,
    'is_active' => 1,
]);

$merchant->current_store = $store->id;
$merchant->save();

DB::table('roles')->insert([
    'id' => 90, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
    'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
]);
DB::table('permissions')->insert([
    'id' => 90, 'name' => 'Manage Order', 'display_name' => 'Manage Order',
    'created_at' => now(), 'updated_at' => now(),
]);
DB::table('permission_role')->insert(['permission_id' => 90, 'role_id' => 90]);
DB::table('role_user')->insert(['role_id' => 90, 'user_id' => $merchant->id, 'user_type' => User::class]);

$product = Product::forceCreate([
    'name' => 'Desk lamp', 'slug' => 'desk-lamp-ord008',
    'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
    'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
    'status' => 1, 'store_id' => $store->id, 'created_by' => $merchant->id,
]);

$order = Order::create([
    'product_order_id' => 'ORD-EVIDENCE-008',
    'order_date' => now(),
    'customer_id' => 0,
    'is_guest' => 1,
    'product_json' => json_encode([[
        'product_id' => $product->id, 'name' => $product->name,
        'quantity' => 1, 'price' => 100, 'variant_id' => 0,
    ]]),
    'product_id' => (string) $product->id,
    'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
    'tax_price' => 0, 'final_price' => 100,
    'payment_type' => 'cod', 'payment_status' => 'paid',
    'delivered_status' => FulfilmentStateMachine::STATE_CONFIRMED,
    'store_id' => $store->id, 'created_by' => $merchant->id,
]);

$token = $merchant->createToken('evidence')->plainTextToken;

$call = static function (string $uri) use ($app, $token): array {
    $request = Illuminate\Http\Request::create($uri, 'GET');
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $request->headers->set('Accept', 'application/json');

    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);

    return [
        'status' => $response->getStatusCode(),
        'body' => json_decode((string) $response->getContent(), true),
    ];
};

$uri = '/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id;

$line('ORD-008 — the payload a shipped Flutter admin client receives');
$line('=============================================================');
$line('GET ' . $uri);
$line();

$fields = ['order_status', 'order_status_text', 'order_status_key', 'order_status_label',
    'fulfilment_stage', 'fulfilment_stage_label', 'fulfilment_picked_at', 'fulfilment_packed_at'];

$report = static function (string $heading) use ($call, $uri, $fields, $line, $order) {
    $answer = $call($uri);
    $data = (array) ($answer['body']['data'] ?? []);

    $line($heading);
    $line(str_repeat('-', strlen($heading)));
    $line(sprintf('  HTTP %d, status=%s', $answer['status'], var_export($answer['body']['status'] ?? null, true)));

    foreach ($fields as $field) {
        $line(sprintf('  %-24s %s', $field, var_export($data[$field] ?? null, true)));
    }

    $line(sprintf(
        '  %-24s %s   (the column itself, read raw)',
        'orders.delivered_status',
        var_export(DB::table('orders')->where('id', $order->id)->value('delivered_status'), true)
    ));
    $line();

    return $data;
};

$before = $report('BEFORE any fulfilment stage is recorded');

$fulfilment = $app->make(OrderFulfilment::class);
$fulfilment->record($store->id, $order->id, FulfilmentStage::PICKED, $merchant->id);
$picked = $report('AFTER the merchant records PICKED');

$fulfilment->record($store->id, $order->id, FulfilmentStage::PACKED, $merchant->id);
$after = $report('AFTER the merchant records PACKED');

$line('WHAT CHANGED FOR AN OLD CLIENT');
$line('------------------------------');

$added = ['fulfilment_stage', 'fulfilment_stage_label', 'fulfilment_picked_at', 'fulfilment_packed_at'];
$moved = [];

foreach ($before as $key => $value) {
    if (in_array($key, $added, true)) {
        continue;
    }

    if (($after[$key] ?? null) !== $value) {
        $moved[] = $key;
    }
}

$line('  keys an existing consumer reads that MOVED: ' . ($moved === [] ? 'NONE' : implode(', ', $moved)));
$line('  keys added:                                 ' . implode(', ', $added));
$line();

$line('WHAT THE SHIPPED CLIENT DOES WITH `order_status` = ' . var_export($after['order_status'] ?? null, true));
$line('---------------------------------------------------');
$line("  order_status_badge.dart  getOrderLabel(4)       -> 'confirmed'.tr");
$line('  order_status_badge.dart  getOrderConfig(4)      -> the amber Confirmed badge');
$line("  order_status_badge.dart  getOrderDescription(4) -> 'order_desc_confirmed'.tr");
$line();
$line('  and for a value it does NOT know, which this change deliberately never emits:');
$line("  order_status_badge.dart  getOrderLabel(9)       -> 'status_unrecognised'.tr");
$line('  order_status_badge.dart  getOrderConfig(9)      -> the neutral grey Icons.info_outline badge');
$line();
$line('  The client does not read `order_status_key` at all (zero hits across lib/), and its own');
$line('  status picker is [0, 1, 2, 3, 4, 5, 6] -- so it can neither render nor set a tenth value.');
$line('  Pinned by tests/Unit/ApiContract/FlutterOrderStatusHandlingTest against the committed');
$line('  artifact tests/Support/ApiContract/manifests/flutter-order-status-handling.json.');
