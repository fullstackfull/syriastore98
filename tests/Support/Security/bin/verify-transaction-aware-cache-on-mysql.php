<?php

/**
 * THE MODEL CACHE AND OPEN TRANSACTIONS, ON A REAL MySQL OR MariaDB SERVER.
 * =================================================================================================
 *
 * WHAT WENT WRONG. Most models are `Cachable`, and production keeps that cache in a table. Reading a
 * model inserts a row there and saving one empties the table, also inside a transaction, where both
 * keep their locks until it ends. So the server rolled back transactions that had nothing in common:
 * of eight checkouts in eight different shops, about one in ten. And whoever read a row that was just
 * being changed waited, and then stored the old one, for good.
 *
 * WHAT IT DOES. Eight processes, each a booted application with its own connection, do the same things
 * twice: first with Laravel's own `database` store, then with the one that `AppServiceProvider`
 * registers, `App\Support\Cache\TransactionAwareDatabaseStore`. The first is the CONTROL and must keep
 * going wrong. The part on claims has none: there the two must answer alike.
 *
 * WHY THIS IS NOT IN THE SUITE. SQLite has one writer at a time, so nobody ever waits for anybody.
 * `tests/Feature/Cache/TransactionAwareDatabaseStoreTest.php` has everything that one process can show.
 *
 * USAGE (it also runs from `run-mysql-verifications.sh`, and takes about half a minute)
 *   TXCACHE_MYSQL_SOCKET=/run/mysqld/mysqld.sock TXCACHE_MYSQL_USERNAME=root \
 *   php tests/Support/Security/bin/verify-transaction-aware-cache-on-mysql.php
 *
 *   Over TCP: TXCACHE_MYSQL_HOST, _PORT and _PASSWORD.
 *
 * It creates and drops its own database and refuses a name without `verify` in it. NEVER point it at a
 * development or production server.
 */

use App\Support\Cache\TransactionAwareDatabaseStore;
use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Security\MysqlRace;

const SEATS = 8;

require __DIR__ . '/../../../../vendor/autoload.php';

/** A product as any other: read through the cache, and emptying it when it is saved. */
class Priced extends Model
{
    use Cachable;

    protected $table = 'priced';

    public $timestamps = false;
}

$race = new MysqlRace('TXCACHE');
$app = $race->boot();

/* The cache on a connection of its own: what F194's runbook offers, and `DB_CACHE_CONNECTION` does. */
config([
    'database.connections.apart' => config('database.connections.mysql'),
    'cache.stores.apart' => ['connection' => 'apart'] + config('cache.stores.database'),
]);

// =================================================================================================
//  A SEAT: one process that does what the parent tells it, at the instant the parent names
// =================================================================================================

if ($race->isSeat) {
    $manager = $app->make('cache');
    $builders = [
        'laravel' => function ($app, array $config) {
            return $this->createDatabaseDriver($config);
        },
        'ours' => (fn () => $this->customCreators['database'])->call($manager),
    ];

    $change = function (int $row, int $price): void {
        DB::transaction(function () use ($row, $price) {
            $priced = Priced::find($row);
            $priced->price = $price;
            $priced->save();
            Priced::where('price', '<', 0)->count(); // every real door goes on reading after it has saved
        });
    };

    $doors = [
        'which store' => fn () => '200 ' . get_class(Cache::store()->getStore()),
        'change' => function (array $job) use ($change) {
            $change($job['row'], $job['price']);

            return '200';
        },
        'read' => fn (array $job) => '200 ' . Priced::find($job['row'])->price . ' ' . microtime(true),
        /* Changes the row, takes the claim, stays a while, writes the answer into the claim, and ends. */
        'hold' => function (array $job) {
            DB::beginTransaction();
            $priced = Priced::find($job['row']);
            $priced->price = $job['price'];
            $priced->save();
            $mine = Cache::add('claim', 'being written', 600);
            $sees = Priced::find($job['row'])->price;
            usleep(500000);
            Cache::put('claim', 'written', 600);
            $end = microtime(true);
            $job['commits'] ? DB::commit() : DB::rollBack();

            return "200 {$sees} {$end} " . ($mine ? 'mine' : 'taken');
        },
        'claim' => fn () => '200 ' . (Cache::add('claim', 'being written', 600) ? 'mine' : 'taken: ' . Cache::get('claim')),
        'traffic' => function (array $job) use ($change) {
            $done = 0;
            $broke = [];

            for ($until = microtime(true) + $job['seconds']; microtime(true) < $until; $done++) {
                $row = random_int(1, SEATS);

                try {
                    random_int(0, 1) ? $change($row, random_int(1, 9999)) : Priced::find($row);
                    Cache::put("own key {$row}", $done, 600);
                } catch (Throwable $e) {
                    $broke[] = $e->getMessage();
                }
            }

            return "200 {$done} " . count($broke) . ' ' . ($broke[0] ?? '');
        },
    ];

    $race->serve(function (array $job) use ($manager, $builders, $doors): string {
        $store = ($job['apart'] ?? false) ? 'apart' : 'database';
        config(['cache.default' => $store]);
        $manager->extend('database', $builders[$job['store']]);
        $manager->purge('database');
        $manager->purge('apart');

        return $doors[$job['does']]($job);
    });
}

// =================================================================================================
//  THE PARENT
// =================================================================================================

$migrated = $app->make(Illuminate\Contracts\Console\Kernel::class)->call('migrate', [
    '--force' => true, '--path' => 'database/migrations/0001_01_01_000001_create_cache_table.php',
]);
$race->check("the application's own migration makes the cache table", $migrated === 0 && Schema::hasTable('cache'));

Schema::create('priced', function ($table) {
    $table->id();
    $table->integer('price');
});
DB::table('priced')->insert(array_map(fn (int $id): array => ['id' => $id, 'price' => 100], range(1, SEATS)));

$race->seat(SEATS);

/** @param  array<int, array>  $jobs  what each seat that takes part does; @return array<int, list<string>> the words of its answer */
$play = fn (string $store, array $jobs): array => array_map(
    fn (string $answer): array => explode(' ', $answer),
    $race->play(array_map(fn (array $job): array => ['store' => $store] + $job, $jobs))
);
$price = fn (int $row): string => (string) DB::table('priced')->where('id', $row)->value('price');
$said = fn (array $words): string => implode(' ', $words);

foreach (['laravel' => DatabaseStore::class, 'ours' => TransactionAwareDatabaseStore::class] as $store => $class) {
    $control = $store === 'laravel';
    echo "\n  {$class}\n";

    $race->check('is the store that the processes use', $play($store, [['does' => 'which store']]) === [['200', $class]]);

    // ---------------------------------------------------------------------------------------------
    //  Eight rows that have nothing in common, changed at the same instant
    // ---------------------------------------------------------------------------------------------
    $broke = [];
    $stale = 0;

    for ($round = 1; $round <= 25; $round++) {
        $answers = $play($store, array_map(fn (int $row): array => ['does' => 'change', 'row' => $row, 'price' => 1000 * $round + $row], range(1, SEATS)));
        $broke = array_merge($broke, array_filter($answers, fn (array $words): bool => $words !== ['200']));

        /* Each seat reads what its neighbour has just changed. */
        foreach ($play($store, array_map(fn (int $i): array => ['does' => 'read', 'row' => 1 + ($i + 1) % SEATS], range(0, SEATS - 1))) as $i => $words) {
            $stale += $words[1] === $price(1 + ($i + 1) % SEATS) ? 0 : 1;
        }
    }

    $first = $broke === [] ? '' : $said(reset($broke));
    $race->check($control
        ? 'CONTROL: of 200 changes to eight unrelated rows, ' . count($broke) . ' were rolled back by the server'
        : 'none of 200 changes to eight unrelated rows is rolled back', $control === str_contains($first, '1213'), count($broke) . " broke down, the first: {$first}");
    $race->check('    and afterwards everybody reads the price that is in the table', $stale === 0, "{$stale} of 200 reads were stale");

    // ---------------------------------------------------------------------------------------------
    //  A row that somebody reads while it is being changed
    // ---------------------------------------------------------------------------------------------
    DB::table('cache')->delete();
    DB::table('priced')->update(['price' => 100]);
    [$writer, $reader] = $play($store, [
        ['does' => 'hold', 'row' => 1, 'price' => 200, 'commits' => true, 'after' => 0],
        ['does' => 'read', 'row' => 1, 'after' => 0.2],
    ]);
    [$later] = $play($store, [['does' => 'read', 'row' => 1]]);
    $waited = (float) $reader[2] > (float) $writer[2];

    $race->check('somebody who reads a row while it is being changed gets the old price', $reader[1] === '100' && $price(1) === '200');
    $race->check($control
        ? 'CONTROL: but has to wait for the commit, and the old price stays'
        : '    without waiting for the commit, and after it everybody gets the new one',
        [$waited, $later[1]] === ($control ? [true, '100'] : [false, '200']), 'waited: ' . json_encode($waited) . ", read after the commit: {$later[1]}");

    // ---------------------------------------------------------------------------------------------
    //  A claim that is taken in a transaction, after something was saved. The two stores answer alike.
    // ---------------------------------------------------------------------------------------------
    foreach ([true, false] as $commits) {
        DB::table('cache')->delete();
        [$holder, $other] = $play($store, [
            ['does' => 'hold', 'row' => 2, 'price' => 300, 'commits' => $commits, 'after' => 0],
            ['does' => 'claim', 'after' => 0.2],
        ]);
        [$next] = $play($store, [['does' => 'claim']]);

        $race->check($commits
            ? 'a claim taken in a transaction is not given to anybody else, and its answer is there after the commit'
            : 'a claim whose transaction is rolled back is free again',
            $holder[3] === 'mine' && [$said($other), $said($next)] === ($commits
                ? ['200 taken: written', '200 taken: written']
                : ['200 mine', '200 taken: being written']),
            json_encode([$holder, $other, $next]));
    }

    // ---------------------------------------------------------------------------------------------
    //  A change that is rolled back, with the cache on a connection of its own
    // ---------------------------------------------------------------------------------------------
    DB::table('cache')->delete();
    [$writer] = $play($store, [['does' => 'hold', 'row' => 3, 'price' => 400, 'commits' => false, 'apart' => true]]);
    [$later] = $play($store, [['does' => 'read', 'row' => 3, 'apart' => true]]);

    $race->check('a transaction reads its own change', $writer[1] === '400');
    $race->check($control
        ? 'CONTROL: with the cache on a connection of its own, a change that was rolled back is still served'
        : '    and once it is rolled back nobody else does, also with the cache on a connection of its own',
        $price(3) === '100' && $later[1] === ($control ? '400' : '100'), "in the table: {$price(3)}, served: {$later[1]}");

    // ---------------------------------------------------------------------------------------------
    //  Everything at once, for three seconds
    // ---------------------------------------------------------------------------------------------
    $answers = $play($store, array_fill(0, SEATS, ['does' => 'traffic', 'seconds' => 3]));
    $done = array_sum(array_column($answers, 1));
    $broke = array_sum(array_column($answers, 2));
    $first = $said(array_slice(current(array_filter($answers, fn (array $words): bool => $words[2] !== '0')) ?: [], 3));

    $race->check($control
        ? "CONTROL: of {$done} reads and changes in three seconds, {$broke} broke down"
        : "none of {$done} reads and changes in three seconds breaks down", $done > 100 && $control === ($broke > 0), "{$broke} broke down, the first: {$first}");
}

$race->finish();
