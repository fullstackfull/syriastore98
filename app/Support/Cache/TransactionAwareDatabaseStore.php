<?php

namespace App\Support\Cache;

use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/**
 * The `database` cache store, with the model cache kept out of open transactions.
 *
 * Most models are `Cachable`: reading one inserts a row into `cache`, and saving one empties the whole
 * table. Inside a transaction those statements hold their locks until it ends, and that did two things:
 *
 *  - two transactions with nothing in common, such as two checkouts in two shops, each held a row that the
 *    other one's `DELETE FROM cache` was waiting for, and the server rolled one of them back;
 *  - somebody who read a row that was just being changed had to wait with storing it until the change was
 *    committed, and then stored the OLD row, which stayed until the next time that anybody saved anything.
 *
 * So inside a transaction a model is read from its own table and not stored, and the emptying that a save
 * asks for is done once, right after the commit. After a rollback nothing is emptied.
 *
 * AND SOME KEYS ARE NOT EMPTIED AT ALL (`KEPT`). They are not copies of something that can be read again: they
 * are the only record that a payment was already turned into an order, that a form was already sent, or which
 * code was mailed to a shopper. Any save by anybody, in any shop, took them, and the reset code did not even
 * survive its own request, which saves the customer after storing it. `cache:clear` keeps them as well; each
 * of them expires by itself.
 *
 * Nothing else is different. For the code in the transaction the table is empty from the save on, except for
 * what it writes afterwards, and that is still there after the commit. How much one emptying takes with it
 * is a separate matter: see F194 and `MODEL_CACHE_STORE`.
 *
 * What it does not do:
 *
 *  - A key that the code itself writes inside a transaction is still locked until the commit, for all shops.
 *    Ask before the transaction: `module_is_active()` alone writes one row for every module.
 *  - Between the commit and the end of the emptying, others are still answered with the old row. Whoever has
 *    to see another request's commit reads in a transaction, or past the cache.
 *
 * The suite runs on the `array` store. `TransactionAwareDatabaseStoreTest` uses this one, and
 * `verify-transaction-aware-cache-on-mysql.php` compares it with Laravel's own on a real server.
 */
final class TransactionAwareDatabaseStore extends DatabaseStore
{
    /** How every key of the model cache begins, before it is hashed. */
    private const MODEL_CACHE = 'genealabs:laravel-model-caching:';

    /** How the keys begin that outlive an emptying: claims, pending payments and password resets. */
    public const KEPT = [
        'gateway-return-claim:', 'paymera_pending_', 'paymera_claim_', 'ss_order_intake_v2:', 'storefront_intake:', 'pos_sale:',
        'wallet_change:', 'pwreset:',
    ];

    /** Null, or a save asked for an empty table that is still owed, and these keys were written since. */
    private ?array $writtenSince = null;

    /** The emptying failed. It waited long enough: this request does without the old rows, and tries again at its end. */
    private bool $failed = false;

    /** @var WeakMap<DatabaseTransactionRecord, true> the transactions that `$writtenSince` follows */
    private WeakMap $followed;

    public function __construct(...$arguments)
    {
        parent::__construct(...$arguments);

        $this->followed = new WeakMap;
    }

    /** The store that `CacheManager::createDatabaseDriver()` builds from the same lines of `config/cache.php`. */
    public static function fromConfig(Application $app, array $config): self
    {
        $store = new self(
            $app['db']->connection($config['connection'] ?? null),
            $config['table'],
            $config['prefix'] ?? $app['config']['cache.prefix'],
            $config['lock_table'] ?? 'cache_locks',
            $config['lock_lottery'] ?? [2, 100],
            $config['lock_timeout'] ?? 86400,
            $app['config']['cache.serializable_classes'] ?? null,
        );

        return $store->setLockConnection($app['db']->connection($config['lock_connection'] ?? $config['connection'] ?? null));
    }

    public function many(array $keys)
    {
        $transaction = $this->openTransaction();
        $found = $this->sent(fn () => parent::many($keys));

        foreach ($found as $key => $value) {
            if ($this->isTaken($key) || ($transaction !== null && $this->isModelRead($key, $value))) {
                $found[$key] = null;
            }
        }

        return $found;
    }

    public function putMany(array $values, $seconds)
    {
        $transaction = $this->openTransaction();
        $written = $this->sent(fn () => parent::putMany($values, $seconds));
        $this->keep(array_keys($values), $transaction);

        return $written;
    }

    public function add($key, $value, $seconds)
    {
        $transaction = $this->openTransaction();

        if ($this->isTaken($key)) {
            parent::forget($key);
        }
        if ($added = $this->sent(fn () => parent::add($key, $value, $seconds))) {
            $this->keep([$key], $transaction);
        }

        return $added;
    }

    public function forever($key, $value)
    {
        return ($this->isModelRead($key, $value) && $this->openTransaction() !== null) || parent::forever($key, $value);
    }

    protected function incrementOrDecrement($key, $value, Closure $callback)
    {
        $this->openTransaction();

        return $this->isTaken($key) ? false : $this->sent(fn () => parent::incrementOrDecrement($key, $value, $callback));
    }

    protected function forgetMany(array $keys)
    {
        return $this->sent(fn () => parent::forgetMany($keys));
    }

    public function flush()
    {
        $transaction = $this->openTransaction();

        if ($transaction === null) {
            $this->writtenSince = null;

            return $this->emptyNow();
        }

        $this->follow($transaction);
        $this->writtenSince = [];

        return true;
    }

    /** Did a save take this key? Its row may still stand in the table. */
    private function isTaken(int|string $key): bool
    {
        return $this->writtenSince !== null && ! isset($this->writtenSince[$key]) && ! Str::startsWith((string) $key, self::KEPT);
    }

    private function keep(array $keys, ?DatabaseTransactionRecord $transaction): void
    {
        if ($this->writtenSince !== null) {
            if ($transaction !== null) {
                $this->follow($transaction);
            }
            $this->writtenSince += array_fill_keys($keys, true);
        }
    }

    /** From here on: empty the table once this transaction is committed, and know nothing of it after a rollback. */
    private function follow(DatabaseTransactionRecord $transaction): void
    {
        $before = $this->writtenSince;

        for ($around = $transaction; $around !== null && ! isset($this->followed[$around]); $around = $around->parent) {
            $this->followed[$around] = true;
            $around->addCallback(fn () => $this->settle());
            $around->addCallbackForRollback(function () use ($before) {
                $this->writtenSince = $before;
            });
        }
    }

    /** The change is saved, so a failure is reported and the request goes on. */
    private function settle(): void
    {
        if ($this->writtenSince === null || $this->failed) {
            return;
        }

        try {
            $this->emptyNow();
        } catch (Throwable $error) {
            $this->failed = true;
            app()->terminating(fn () => rescue(fn () => $this->failed && $this->emptyNow()));
            report($error);
        }
    }

    private function emptyNow(): bool
    {
        $this->deleteAllBut(array_keys($this->writtenSince ?? []));
        $this->writtenSince = null;
        $this->failed = false;

        return true;
    }

    private function deleteAllBut(array $keys): void
    {
        $rows = $this->table();

        // An expired one goes with the rest, or they would only ever become more.
        $rows->where(fn ($row) => $row->where('expiration', '<=', $this->currentTime())->orWhere(function ($row) {
            foreach (self::KEPT as $start) {
                $row->whereNotLike('key', $this->prefix.$start.'%');
            }
        }));
        if ($keys !== []) {
            $rows->whereNotIn('key', array_map(fn ($key) => $this->prefix.$key, $keys));
        }

        $this->sent(fn () => $rows->delete());
    }

    /**
     * 40001: a deadlock with somebody else who is writing to the table. The statement did nothing, so it is sent
     * again. In a transaction it is not: the server has undone all of it, and only its owner can begin again.
     */
    private function sent(Closure $statement): mixed
    {
        $alone = $this->innermostTransaction() === null;

        return retry([20, 100, 300], $statement, when: fn ($error) => $alone && (string) $error->getCode() === '40001');
    }

    private function isModelRead(int|string $key, mixed $value): bool
    {
        $name = is_array($value) && is_string($value['key'] ?? null) ? $value['key'] : (string) $key;

        return str_starts_with($name, self::MODEL_CACHE);
    }

    /**
     * The innermost open transaction. The one around a test does not count, as everywhere in Laravel. Without
     * one the emptying that is still owed comes first: another callback of the same commit may be asking.
     */
    private function openTransaction(): ?DatabaseTransactionRecord
    {
        $transaction = $this->innermostTransaction();

        if ($transaction === null) {
            $this->settle();
        }

        return $transaction;
    }

    private function innermostTransaction(): ?DatabaseTransactionRecord
    {
        return app('db.transactions')->callbackApplicableTransactions()->last(
            fn ($record) => DB::connection($record->connection)->transactionLevel() >= $record->level
        );
    }
}
