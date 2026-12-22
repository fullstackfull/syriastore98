<?php

namespace App\Support\Database;

use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes that belong together, done again from the start when MySQL ended the transaction.
 *
 * Two requests that lock the same rows in a different order block each other. MySQL ends one of them: everything
 * its transaction had written is gone, and it is right to run it once more. The rows are read again then, but the
 * PHP models still hold what the lost attempt put on them, so they are put back first.
 *
 * Inside somebody else's transaction there is nothing to repeat here: the error goes to them.
 */
final class RetriedTransaction
{
    private const ATTEMPTS = 3;

    /** Whether the transaction that is open now is one of these, so that a failure in it repeats all of it. */
    private static bool $repeats = false;

    /**
     * Every attempt starts with $models as they are now. What $writes changes outside the database and outside
     * $models (a counter taken by reference, a mail) it has to undo or avoid itself.
     *
     * @template T
     * @param callable(): T $writes
     * @return T
     */
    public static function run(callable $writes, Model ...$models): mixed
    {
        $before = array_map(
            fn (Model $model) => [$model->getRawOriginal(), $model->getAttributes(), $model->exists, $model->wasRecentlyCreated],
            $models
        );

        return self::repeat(function () use ($writes, $models, $before) {
            foreach ($models as $i => $model) {
                [$stored, $now, $model->exists, $model->wasRecentlyCreated] = $before[$i];
                $model->setRawAttributes($stored, true);
                $model->setRawAttributes($now);
            }

            return $writes();
        });
    }

    /**
     * One request at a time per order, for $writes that first look up what was already written for it: a second
     * request waits here until the first one is saved, and then finds it.
     *
     * @template T
     * @param callable(): T $writes
     * @return T
     */
    public static function forOrder(int $orderId, callable $writes): mixed
    {
        return self::repeat(function () use ($orderId, $writes) {
            DB::table('orders')->where('id', $orderId)->lockForUpdate()->value('id');

            return $writes();
        });
    }

    /**
     * For a catch block that logs an error and goes on. After a deadlock there is no transaction left to go on in:
     * the next statements would be saved one by one and the commit would fail.
     *
     * When a lock was only waited for too long, the transaction still stands, without the statement that failed and
     * possibly with half of what belongs to it. One that is repeated as a whole is repeated then too. Any other one
     * goes on as its catch block says: a checkout does not throw away a paid order over its bookkeeping.
     */
    public static function rethrowIfLost(Throwable $e): void
    {
        if (DB::transactionLevel() === 0 || ! app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($e)) {
            return;
        }

        if (self::$repeats || ! str_contains($e->getMessage(), 'Lock wait timeout exceeded')) {
            throw $e;
        }
    }

    private static function repeat(callable $writes): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($writes);
        }

        self::$repeats = true;

        try {
            return DB::transaction($writes, self::ATTEMPTS);
        } finally {
            self::$repeats = false;
        }
    }
}
