#!/usr/bin/env php
<?php

/**
 * HOW MANY STORED COUPONS CARRY AN AMBIGUOUS MAXIMUM SPEND? A READ-ONLY COUNT.  OWNER RULING `J181`.
 * =================================================================================================
 *
 * WHY THIS EXISTS. The owner ruled on 2026-12-03 (`J181`, option B) that a blank or absent
 * `coupons.maximum_spend` means **no maximum** and that **zero must never mean unlimited**. Until
 * that ruling a stored `0` WAS unlimited at eligibility: the shipped condition was
 * `$coupon->maximum_spend == null`, and `0 == null` is TRUE in PHP.
 *
 * The same ruling says historical values must **not be reinterpreted silently**, and the engineering
 * instruction for this slice says that if stored `0`s exist whose intent is ambiguous, the question
 * goes to the owner rather than being answered by a migration. **So no migration rewrites a stored
 * value, and this script is the count the owner asked for.**
 *
 * WHAT THE CODE NOW DOES WITH SUCH A ROW, so that the number below can be read: the coupon is
 * refused, with its own reason, by `App\Support\Commerce\CouponSpendRule::spendRangeRefusal()` --
 * which `Api\ApiController::couponSpendRefusal()` and
 * `App\Services\Commerce\CouponBasketAllocator::spendIsOutOfRange()` both ask. The refusal is
 * logged (`docs/security/P01-OBSERVABILITY-INVENTORY.md`, *"Coupon refused: its stored maximum
 * spend is not a usable limit"*). It is NOT read as "a ceiling of zero", because both readings
 * refuse exactly the same baskets and refusing declines to decide what the merchant meant.
 *
 * SO EVERY ROW THIS SCRIPT COUNTS IS A COUPON THAT USED TO APPLY AND NOW DOES NOT. That is the
 * whole cost of the ruling against existing data, and it is why the number matters.
 *
 * WHY A SCRIPT AND NOT A TEST. It has to run against a REAL database to mean anything: on the
 * suite's SQLite `:memory:` the answer is always 0, because `RefreshDatabase` has just built the
 * schema. CLAUDE.md §3 records that a conditionally skipped test would break the declared outcome
 * set, so evidence of this kind lives here.
 *
 * PRECONDITIONS, stated so a run that proves nothing is recognisable as one:
 *   - a `.env` pointing at the database you mean to inspect;
 *   - read access to `coupons`;
 *   - nothing else. It takes no arguments and needs no write permission.
 *
 * USAGE
 *     php tests/Support/Security/bin/report-ambiguous-coupon-maximum-spend.php
 *
 * EXIT CODE: 0 when it ran, whatever it found -- the count is the output, not the verdict, and a
 * non-zero exit would make it look like a gate. 1 only when it could not look.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Commerce\CouponSpendRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function line(string $text = ''): void
{
    fwrite(STDOUT, $text . PHP_EOL);
}

/** ONE REFUSAL, USED BY EVERY READ -- the pattern `count-cross-tenant-review-rows.php` records. */
function cannotLook(\Throwable $e): void
{
    line('COULD NOT LOOK: the database could not be read.');
    line('  ' . $e->getMessage());
    line();
    line('Point `.env` at the database you mean to inspect. This script needs READ access to the');
    line('`coupons` table, including `maximum_spend`, `minimum_spend` and `store_id`, and nothing');
    line('else.');
    exit(1);
}

line('J181 -- coupons whose stored maximum spend is not a usable ceiling');
line('=================================================================');
line('Connection: ' . config('database.default')
    . '   Database: ' . (string) config('database.connections.' . config('database.default') . '.database'));
line();

try {
    if (! Schema::hasTable('coupons')) {
        line('COULD NOT LOOK: the `coupons` table does not exist on this connection.');
        exit(1);
    }

    foreach (['maximum_spend', 'minimum_spend'] as $column) {
        if (! Schema::hasColumn('coupons', $column)) {
            line("COULD NOT LOOK: `coupons`.`{$column}` does not exist on this connection.");
            exit(1);
        }
    }
} catch (\Throwable $e) {
    cannotLook($e);
}

/*
 * THE CLASSIFICATION IS THE APPLICATION'S OWN, NOT A SECOND COPY OF IT.
 *
 * Every row is handed to `CouponSpendRule::maximumState()`, the same function the two cart readers
 * and the save path ask. A `WHERE maximum_spend = 0` would be a THIRD expression of the rule and
 * would also be wrong in a way SQL hides: the column is a nullable integer, but MySQL's own
 * coercion and SQLite's type affinity can leave text in it, and `= 0` matches some of that and not
 * the rest. Reading every row in PHP is slower and is the only way the number means what it says.
 *
 * `select` ONLY THE FOUR COLUMNS NEEDED. A coupon row carries the code, which is a secret of sorts;
 * this script prints ids and counts, never a code.
 */
try {
    $total = 0;
    $byState = [
        CouponSpendRule::MAXIMUM_NONE => 0,
        CouponSpendRule::MAXIMUM_CEILING => 0,
        CouponSpendRule::MAXIMUM_NOT_A_CEILING => 0,
    ];
    $ambiguous = [];

    DB::table('coupons')
        ->select(['id', 'store_id', 'status', 'maximum_spend'])
        ->orderBy('id')
        ->chunk(500, function ($rows) use (&$total, &$byState, &$ambiguous) {
            foreach ($rows as $row) {
                $total++;
                $state = CouponSpendRule::maximumState($row->maximum_spend);
                $byState[$state] = ($byState[$state] ?? 0) + 1;

                if ($state === CouponSpendRule::MAXIMUM_NOT_A_CEILING) {
                    $ambiguous[] = $row;
                }
            }
        });
} catch (\Throwable $e) {
    cannotLook($e);
}

line('coupons rows, total ...................................... ' . $total);
line('  maximum spend ABSENT (null or empty) -> no ceiling ..... ' . $byState[CouponSpendRule::MAXIMUM_NONE]);
line('  maximum spend POSITIVE -> the configured ceiling ....... ' . $byState[CouponSpendRule::MAXIMUM_CEILING]);
line('  maximum spend NOT A USABLE CEILING -> refused .......... ' . $byState[CouponSpendRule::MAXIMUM_NOT_A_CEILING]);
line();

if ($ambiguous === []) {
    line('NOTHING TO DECIDE. No stored coupon carries a maximum spend that is not a usable ceiling,');
    line('so the ruling reinterprets no existing row on this database.');
    exit(0);
}

/*
 * THE BREAKDOWN THE OWNER NEEDS TO ANSWER THE QUESTION: which stores, how many ACTIVE, and the
 * distinct stored values -- because "all of them are exactly 0" and "some are negative" are
 * different questions, and only the first is the one `J181` describes.
 */
$byStore = [];
$active = 0;
$values = [];

foreach ($ambiguous as $row) {
    $store = $row->store_id === null ? '(null)' : (string) $row->store_id;
    $byStore[$store] = ($byStore[$store] ?? 0) + 1;

    if ((int) $row->status === 1) {
        $active++;
    }

    $values[var_export($row->maximum_spend, true)] = ($values[var_export($row->maximum_spend, true)] ?? 0) + 1;
}

line('AMBIGUOUS ROWS -- each one is a coupon that used to apply and now does not.');
line('  rows ................... ' . count($ambiguous));
line('  of those, status = 1 ... ' . $active . '   (the ones a merchant believes are live)');
line('  stores affected ........ ' . count($byStore));
line();

line('distinct stored values:');
ksort($values);
foreach ($values as $value => $count) {
    line('  ' . str_pad($value, 20) . ' x ' . $count);
}
line();

line('per store (store_id => rows):');
ksort($byStore);
foreach ($byStore as $store => $count) {
    line('  ' . str_pad($store, 12) . ' ' . $count);
}
line();

line('coupon ids (no codes are printed):');
line('  ' . implode(', ', array_map(static fn ($r) => (string) $r->id, $ambiguous)));
line();

line('THE DECISION IS THE OWNER\'S, NOT ENGINEERING\'S. `J181` says a historical value must not be');
line('reinterpreted silently and that an ambiguous zero is to be reported rather than guessed at.');
line('The three things only the owner can say are: whether such a row meant "no maximum" (in which');
line('case the column should be cleared to NULL), whether it meant a real ceiling that was lost, or');
line('whether the coupons should simply be corrected by their merchants. Nothing here writes.');

exit(0);
