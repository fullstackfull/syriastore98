<?php

namespace Tests\Feature\Cache;

use App\Models\Coupon;
use App\Support\Cache\TransactionAwareDatabaseStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use PDOException;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/**
 * What a transaction does to the `database` cache store: production runs on it, and the rest of the suite does not.
 *
 * SQLite has one writer, so the deadlocks themselves cannot happen here. They are measured on a real server by
 * `tests/Support/Security/bin/verify-transaction-aware-cache-on-mysql.php`.
 */
class TransactionAwareDatabaseStoreTest extends TestCase
{
    use RefreshDatabase;

    private const EMPTYING = '/^delete from "cache" where \("expiration" <= /';

    private int $coupon;

    /** @var list<string> the statements that emptied the table */
    private array $emptied = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'database']);

        $this->coupon = DB::table('coupons')->insertGetId([
            'coupon_name' => 'Ten', 'coupon_code' => 'TEN', 'coupon_type' => 'flat', 'discount_amount' => 10,
            'coupon_limit' => 100, 'coupon_limit_user' => 1, 'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::listen(function ($query) {
            if (preg_match(self::EMPTYING, $query->sql)) {
                $this->emptied[] = $query->sql;
            }
        });
    }

    private function discount(): int
    {
        return (int) Coupon::find($this->coupon)->discount_amount;
    }

    private function save(int $discount): void
    {
        $coupon = Coupon::find($this->coupon);
        $coupon->discount_amount = $discount;
        $this->assertTrue($coupon->save());
    }

    private function rolledBack(callable $work): void
    {
        try {
            DB::transaction(function () use ($work) {
                $work();

                throw new RuntimeException('as planned');
            });
        } catch (RuntimeException $planned) {
            $this->assertSame('as planned', $planned->getMessage());
        }
    }

    /** The next emptyings fail with this SQLSTATE before they reach the table. */
    private function emptyingFails(int $times, string $state): void
    {
        DB::connection()->beforeExecuting(function ($sql) use (&$times, $state) {
            if (preg_match(self::EMPTYING, $sql) && $times-- > 0) {
                $this->failsWith($state);
            }
        });
    }

    private function failsWith(string $state): never
    {
        $error = new PDOException("SQLSTATE[{$state}]: as planned");
        (new ReflectionProperty($error, 'code'))->setValue($error, $state);

        throw $error;
    }

    public function test_every_database_store_is_this_one_and_otherwise_as_laravel_builds_it(): void
    {
        $manager = app('cache');
        $laravels = (fn (array $config) => $this->createDatabaseDriver($config)->getStore())->bindTo($manager, $manager);

        $stores = array_filter(config('cache.stores'), fn ($config) => $config['driver'] === 'database');
        $this->assertArrayHasKey('database', $stores);
        $this->assertArrayHasKey('model_cache', $stores);

        $stores['all of it set'] = [
            'driver' => 'database', 'connection' => null, 'table' => 'rows', 'prefix' => 'p_', 'lock_connection' => null,
            'lock_table' => 'locks', 'lock_lottery' => [1, 3], 'lock_timeout' => 5,
        ];

        foreach ($stores as $name => $config) {
            $ours = $manager->build($config)->getStore();
            $this->assertInstanceOf(TransactionAwareDatabaseStore::class, $ours, $name);

            foreach ((new ReflectionClass(DatabaseStore::class))->getProperties() as $property) {
                $this->assertSame($property->getValue($laravels($config)), $property->getValue($ours), "{$name}: {$property->name}");
            }
        }

        $this->assertInstanceOf(TransactionAwareDatabaseStore::class, Cache::store()->getStore());
    }

    public function test_in_a_transaction_a_model_is_read_from_its_own_table_and_not_stored(): void
    {
        $this->assertSame(10, $this->discount());
        DB::table('coupons')->where('id', $this->coupon)->update(['discount_amount' => 20]);
        $this->assertSame(10, $this->discount(), 'The premise: outside a transaction the stored row answers.');
        $stored = DB::table('cache')->pluck('key')->all();
        $this->assertNotSame([], $stored);

        DB::transaction(function () {
            $this->assertSame(20, $this->discount());
            $this->assertSame(1, Coupon::where('discount_amount', 20)->count());
            $this->assertCount(1, Coupon::all());
        });

        $this->assertSame($stored, DB::table('cache')->pluck('key')->all(), 'Nothing that a transaction reads may be stored.');
        $this->assertSame([], $this->emptied, 'Nothing was saved, so there was nothing to empty.');
    }

    public function test_the_table_is_emptied_once_and_not_before_the_commit(): void
    {
        $this->discount();
        Cache::put('mine', 1, 600);

        DB::transaction(function () {
            DB::transaction(fn () => $this->save(20));
            $this->save(30);

            $this->assertSame(30, $this->discount(), 'A transaction must see its own change.');
            $this->assertSame([], $this->emptied, 'Emptying inside the transaction holds the whole table until the commit.');
        });

        $this->assertCount(1, $this->emptied);
        $this->assertSame(0, DB::table('cache')->count());
        $this->assertSame(30, $this->discount());

        $this->save(40);
        $this->assertSame(0, DB::table('cache')->count(), 'Without a transaction a save empties the table at once.');
        $this->assertSame(40, $this->discount());
    }

    public function test_after_a_rollback_nothing_is_emptied_and_the_abandoned_value_is_not_served(): void
    {
        $this->discount();
        Cache::put('mine', 1, 600);

        $this->rolledBack(function () {
            $this->save(20);
            $this->assertSame(20, $this->discount());
            Cache::put('answer', 'placed', 600);
        });

        $this->assertSame(10, $this->discount());
        $this->assertSame(1, Cache::get('mine'));
        $this->assertNull(Cache::get('answer'));
        $this->assertSame([], $this->emptied);
    }

    public function test_the_applications_own_keys_are_as_if_the_save_had_emptied_the_table(): void
    {
        Cache::put('long before', 1, 600);

        DB::transaction(function () {
            Cache::put('just before', 1, 600);
            $this->save(20);

            $this->assertNull(Cache::get('long before'));
            $this->assertNull(Cache::get('just before'));

            $this->assertTrue(Cache::add('claim', 'writing', 600));
            $this->assertFalse(Cache::add('claim', 'writing', 600));
            $this->assertSame('writing', Cache::get('claim'));
            Cache::put('claim', 'placed', 600);

            Cache::forever('counted', 1);
            Cache::increment('counted');
            $this->assertSame('anew', Cache::remember('long before', 600, fn () => 'anew'));
        });

        $this->assertCount(1, $this->emptied);
        $this->assertSame('placed', Cache::get('claim'), 'The answer of an order that was just placed must outlive its commit.');
        $this->assertSame(2, Cache::get('counted'));
        $this->assertSame('anew', Cache::get('long before'));
        $this->assertNull(Cache::get('just before'));

        DB::transaction(function () {
            $this->save(30);
            Cache::put('claim', 'placed', 600);
            $this->save(40);
            Cache::put('last', 1, 600);
        });

        $this->assertNull(Cache::get('claim'), 'A later save takes it, as it always did.');
        $this->assertSame(1, Cache::get('last'));
    }

    public function test_a_part_that_is_rolled_back_changes_nothing_for_the_rest(): void
    {
        Cache::put('price', 'old', 600);

        DB::transaction(function () {
            $this->save(20);
            Cache::put('claim', 'placed', 600);

            $this->rolledBack(function () {
                Cache::put('price', 'abandoned', 600);
                $this->save(30);
                $this->assertNull(Cache::get('claim'));
            });

            $this->assertSame('placed', Cache::get('claim'));
            $this->assertNull(Cache::get('price'));
            $this->assertSame(20, $this->discount());
        });

        $this->assertSame('placed', Cache::get('claim'));
        $this->assertNull(Cache::get('price'), 'The old row came back with the rollback, and the first save had taken it.');
        $this->assertSame(20, $this->discount());
    }

    public function test_a_save_that_was_rolled_back_empties_nothing(): void
    {
        $this->discount();
        Cache::put('claim', 'held', 600);

        DB::transaction(function () {
            $this->rolledBack(fn () => $this->save(20));
            $this->rolledBack(fn () => DB::transaction(fn () => $this->save(30)));

            $this->assertSame('held', Cache::get('claim'));
        });

        $this->assertSame([], $this->emptied);
        $this->assertSame('held', Cache::get('claim'));
        $this->assertSame(10, $this->discount());
    }

    public function test_another_callback_of_the_same_commit_already_finds_it_emptied(): void
    {
        $this->discount();
        $seen = null;

        DB::transaction(function () use (&$seen) {
            DB::afterCommit(function () use (&$seen) {
                $seen = $this->discount();
                Cache::put('told', 1, 600);
            });

            $this->save(20);
        });

        $this->assertSame(20, $seen);
        $this->assertSame(1, Cache::get('told'));
        $this->assertCount(1, $this->emptied);
    }

    public function test_an_emptying_that_meets_a_deadlock_is_tried_again(): void
    {
        $this->discount();
        $this->emptyingFails(2, '40001');

        DB::transaction(fn () => $this->save(20));

        $this->assertCount(1, $this->emptied);
        $this->assertSame(20, $this->discount());
    }

    /** The counter of a request limit is the first thing a request writes: without this it ended in an error 500. */
    public function test_a_key_that_meets_a_deadlock_is_written_after_all(): void
    {
        $times = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$times) {
            if ($times > 0 && str_contains($sql, '"cache"')) {
                $times--;
                $this->failsWith('40001');
            }
        });

        foreach ([
            'add' => fn () => Cache::add('added', 1, 600),
            'put' => fn () => Cache::put('put', 1, 600),
            'get' => fn () => Cache::get('put') === 1,
            'forget' => fn () => Cache::forget('put'),
        ] as $name => $ask) {
            $times = 2;
            $this->assertTrue($ask(), $name);
            $this->assertSame(0, $times, $name);
        }

        $this->assertSame([1, null], [Cache::get('added'), Cache::get('put')]);
    }

    /** The server has undone the whole transaction, so to go on would save its second half only. */
    public function test_in_a_transaction_a_deadlock_is_left_to_the_transaction(): void
    {
        $asked = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$asked) {
            if (str_starts_with($sql, 'insert') && str_contains($sql, '"cache"')) {
                $asked++;
                $this->failsWith('40001');
            }
        });

        try {
            DB::transaction(fn () => Cache::put('put', 1, 600));
            $this->fail('The deadlock was kept from the transaction.');
        } catch (PDOException) {
            $this->assertSame(1, $asked);
        }
    }

    public function test_an_emptying_that_fails_does_not_stop_the_request_and_is_tried_again_at_its_end(): void
    {
        Exceptions::fake();
        $this->discount();
        Cache::put('long before', 1, 600);
        $this->emptyingFails(1, 'HY000');

        DB::transaction(fn () => $this->save(20));

        Exceptions::assertReported(fn (PDOException $error) => $error->getCode() === 'HY000');
        $this->assertSame(20, $this->discount(), 'The old row is still in the table, and must not answer.');
        $this->assertSame(20, $this->discount());
        $this->assertNull(Cache::get('long before'));
        Cache::put('told', 1, 600);
        $this->assertSame(1, Cache::get('told'));
        $this->assertSame([], $this->emptied, 'Each try can wait for the whole lock timeout, so a read does not start another one.');

        $this->app->terminate();

        $this->assertCount(1, $this->emptied);
        $this->assertFalse(Cache::has('long before'));
        $this->assertSame(1, Cache::get('told'));
    }

    public function test_an_emptying_that_fails_twice_is_given_up(): void
    {
        Exceptions::fake();
        $this->discount();
        $this->emptyingFails(2, 'HY000');

        DB::transaction(fn () => $this->save(20));
        $this->app->terminate();

        Exceptions::assertReportedCount(2);
        $this->assertSame([], $this->emptied);
        $this->assertSame(20, $this->discount());

        $this->save(30);
        $this->assertSame(0, DB::table('cache')->count(), 'The next save empties the table, as always.');
        $this->assertSame(30, $this->discount());
    }

    /** What only the cache knows: whether a payment already became an order, and which code was mailed to a shopper. */
    public function test_a_save_does_not_take_the_claims_and_the_reset_codes(): void
    {
        foreach (TransactionAwareDatabaseStore::KEPT as $start) {
            Cache::put($start.'1', 'mine', 600);
            Cache::put($start.'old', 'mine', 600);
        }
        DB::table('cache')->where('key', 'like', '%old')->update(['expiration' => time() - 1]);
        Cache::put('answer', 1, 600);

        $this->save(20);
        DB::transaction(function () {
            $this->save(30);
            foreach (TransactionAwareDatabaseStore::KEPT as $start) {
                $this->assertFalse(Cache::add($start.'1', 'theirs', 600), $start);
            }
        });

        foreach (TransactionAwareDatabaseStore::KEPT as $start) {
            $this->assertSame('mine', Cache::get($start.'1'), $start);
        }
        $this->assertNull(Cache::get('answer'));
        $this->assertSame(0, DB::table('cache')->where('key', 'like', '%old')->count(), 'An expired one does not stay for ever.');
    }

    public function test_a_key_from_before_the_save_can_be_claimed_and_is_not_counted_on(): void
    {
        Cache::put('claim', 'an old one', 600);
        Cache::put('count', 7, 600);

        DB::transaction(function () {
            $this->save(20);

            $this->assertFalse(Cache::increment('count'));
            $this->assertFalse(Cache::decrement('count'));
            $this->assertTrue(Cache::add('claim', 'mine', 600));
            $this->assertSame('mine', Cache::get('claim'));
        });

        $this->assertSame('mine', Cache::get('claim'));
        $this->assertNull(Cache::get('count'));
    }

    public function test_a_transaction_that_was_lost_holds_nothing_back(): void
    {
        $this->discount();

        /* A commit that fails leaves its record with the manager, although no transaction is open any more. */
        app('db.transactions')->begin(DB::connection()->getName(), 7);

        $this->save(20);

        $this->assertNotSame([], $this->emptied);
        $this->assertSame(0, DB::table('cache')->count());
        $this->assertSame(20, $this->discount());
        $this->assertNotSame(0, DB::table('cache')->count(), 'Reads must be stored again as well.');
    }

    public function test_the_isolated_model_cache_store_follows_the_same_rule(): void
    {
        config(['laravel-model-caching.store' => 'model_cache']);

        $this->discount();
        Cache::put('claim', 'held', 600);
        $stored = DB::table('model_cache')->count();
        $this->assertNotSame(0, $stored);

        $this->rolledBack(function () {
            $this->save(20);
            $this->assertSame(20, $this->discount());
        });
        $this->assertSame($stored, DB::table('model_cache')->count());
        $this->assertSame(10, $this->discount());

        DB::transaction(function () use ($stored) {
            $this->save(30);
            $this->assertSame($stored, DB::table('model_cache')->count());
        });
        $this->assertSame(0, DB::table('model_cache')->count());
        $this->assertSame(30, $this->discount());
        $this->assertSame('held', Cache::get('claim'));
        $this->assertSame([], $this->emptied, 'The table with the application\'s own keys is not touched at all.');
    }
}
