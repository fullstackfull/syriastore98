<?php

namespace App\Support\Referrals;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `GAP-962` — THE REFERRAL MONEY COLUMNS, THEIR CORRECT TYPES, AND THE GUARD THAT REFUSES TO NARROW.
 * =================================================================================================
 *
 * The owner's authorisation, 2026-12-04: *"Authorize development and test implementation of correct
 * decimal precision for referral reward rates and monetary balances. Preserve legitimate fractional
 * rewards. Do not round a 2.5% configured rate into 3%. Do not lose fractional recoveries. Maintain
 * consistent semantics between host and vendored-module consumers. Do not introduce unauthorized
 * vendor modifications. Prepare the correct migration and compatibility approach. **Preserve
 * historical financial evidence.** Do not invent historical compensation amounts."*
 *
 * WHY THIS IS A CLASS AND NOT CODE INSIDE THE MIGRATION. Two reasons, both of them lessons this
 * repository has already paid for. A migration's body is an anonymous class, so the guard below
 * could never be *driven* by a test — and `_gate_f_pending`'s two drafts are the standing record of
 * what an untested migration body costs (they dropped a column *because* it existed, and a rollback
 * destroyed 45 `cost_price` values). Second, the real-engine harness
 * `verify-referral-decimal-precision-on-mysql.php` needs the same table of targets, and a second
 * copy of a figure is only safe when something checks it (`CLAUDE.md` §4). One table, two readers.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE DEFECT IS. MEASURED ON A REAL ENGINE, NOT PREDICTED
 * -------------------------------------------------------------------------------------------------
 *
 * Four columns carry referral money or a referral rate, and all four are `$table->integer(...)` —
 * the vendored type, copied verbatim by the host's `2026_12_02_000{1,2,4}00_*` migrations for the
 * compatibility reason those files set out. `verify-referral-money-integer-columns-on-mysql.php`
 * measured the consequence on MariaDB 10.11:
 *
 *     a 2.50 commission balance   -> 3        the merchant loses 0.50
 *     a 2.49 commission balance   -> 2        the referrer loses 0.49
 *     a 0.01 commission balance   -> 0        the smallest real payout vanishes entirely
 *     a 2.5% configured RATE      -> 3%       applied to every future order
 *     a 10.50 payout minimum      -> 11
 *
 * The engine ROUNDS rather than truncating, so the error has no direction: a balance can move either
 * way, and neither is a convention anybody chose. Strict mode changes nothing — that was measured
 * too, after the opposite hypothesis was written down and found false.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY TARGET TYPE IS DERIVED FROM A COLUMN IT IS ALREADY COMBINED WITH. NOTHING IS INVENTED
 * -------------------------------------------------------------------------------------------------
 *
 * `J37` forbids inventing monetary values, and a precision is one. So each target is the type of a
 * column the value is arithmetically compared or combined with, which also answers the owner's
 * *"maintain consistent semantics between host and vendored-module consumers"*:
 *
 *   - **`customers.commission_amount` -> `decimal(15,2)`** because the vendored module's own payout
 *     table is `$table->decimal('req_amount', 15, 2)`
 *     (`packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033309_create_transaction_orders_table.php`)
 *     and `ProductAffiliateController::requestedAmount()` computes
 *     `$user->commission_amount - $paidAmount` from the two. **THE MODULE'S OWN AUTHOR USED
 *     `decimal(15,2)` FOR THIS MONEY AND AN `integer` FOR THE BALANCE IT IS DRAWN AGAINST**, so this
 *     is not a host column diverging from the module — it is the removal of a divergence that was
 *     already there, and it is the strongest compatibility argument available.
 *   - **`affiliate_settings.minimum_threshold_amount` -> `decimal(15,2)`** because
 *     `requestedAmount()` compares it directly against `req_amount` (`$transaction->req_amount <=
 *     $minAmount`).
 *   - **`affiliate_settings.percentage` -> `decimal(5,2)`** because `delivery_boys.commission_percentage`
 *     and `delivery_earnings.commission_percentage` are `decimal(5,2)` in
 *     {@see \App\Support\Database\GateFProductionSchema} — which is `docs/GATE-F-VERIFIED-SCHEMA.md`
 *     read off a **restored production dump**, so it is this product's own measured type for a
 *     commission rate.
 *   - **`affiliate_transactions.commission` -> `decimal(5,2)`**, the SAME type as `percentage`,
 *     because the column holds a snapshot of exactly that value and
 *     {@see ReferralRewards::reverse()} recomputes the granted commission from it. Two different
 *     scales there would be the fractional-recovery defect by another route.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE GUARD, WHICH IS THE HALF THE OWNER'S "PRESERVE HISTORICAL FINANCIAL EVIDENCE" DEMANDS
 * -------------------------------------------------------------------------------------------------
 *
 * `integer` -> `decimal(15,2)` is a pure widening: MySQL's `int` reaches 2,147,483,647 and that
 * decimal reaches 9,999,999,999,999.99, so no stored balance can fail to fit. **`integer` ->
 * `decimal(5,2)` is NOT**, and saying so is the point: an `int` percentage column accepts 5,000 and
 * `decimal(5,2)` stops at 999.99. Under production's `'strict' => false` the engine would CLAMP such
 * a row to 999.99 and warn — silently rewriting a merchant's stored configuration, which is exactly
 * the *"preserve historical financial evidence"* the authorisation reserves.
 *
 * So {@see self::assertNoRowWouldLoseItsValue()} asks the table first and **throws naming the
 * column, the limit, the measured maximum and the row count** rather than changing anything. That is
 * Gate F's rule — *"each migration calls `assertCompatible()` rather than trusting `hasTable()` and
 * throws naming every disagreement"* — applied to a narrowing instead of a mismatch. A merchant with
 * a 5,000% referral rate is a conversation, not a clamp.
 *
 * DEVELOPMENT AND TEST ONLY. Nothing here has been run against any production database.
 */
final class ReferralPrecisionSchema
{
    /**
     * THE FOUR COLUMNS, their target types, and the default each must keep.
     *
     * `default` MATTERS AND IS EASY TO LOSE. Laravel's `change()` replaces the whole column
     * definition, so a modifier that is not restated is DROPPED. `customers.commission_amount` is
     * declared `->default(0)` by both the host and the vendored migration; losing that default would
     * make an insert that omits the column fail on a NOT NULL column, which is every
     * `Customer::create()` in the product. `null` here means the column has no default to keep.
     *
     * @var list<array{table: string, column: string, precision: int, scale: int, default: float|null, kind: string}>
     */
    public const TARGETS = [
        [
            'table' => 'affiliate_settings',
            'column' => 'percentage',
            'precision' => 5,
            'scale' => 2,
            'default' => null,
            'kind' => 'the merchant\'s configured reward RATE',
        ],
        [
            'table' => 'affiliate_settings',
            'column' => 'minimum_threshold_amount',
            'precision' => 15,
            'scale' => 2,
            'default' => null,
            'kind' => 'the merchant\'s configured payout minimum',
        ],
        [
            'table' => 'affiliate_transactions',
            'column' => 'commission',
            'precision' => 5,
            'scale' => 2,
            'default' => null,
            'kind' => 'the RATE recorded on a rewarded order, which the reversal recomputes from',
        ],
        [
            'table' => 'customers',
            'column' => 'commission_amount',
            'precision' => 15,
            'scale' => 2,
            'default' => 0.0,
            'kind' => 'a referrer\'s earned balance',
        ],
    ];

    private function __construct()
    {
    }

    /**
     * The largest magnitude a `decimal(p, s)` column can hold: `10^(p-s) - 10^-s`.
     *
     * Computed rather than written down, so the two rate columns and the two money columns cannot
     * carry four hand-maintained limits that drift.
     */
    public static function limitFor(int $precision, int $scale): float
    {
        return (float) (10 ** ($precision - $scale)) - (10 ** -$scale);
    }

    /**
     * THE SAME LIMIT AS AN EXACT DECIMAL STRING, BECAUSE A FLOAT CAST CANNOT SAY `decimal(15,2)`.
     *
     * `(string) limitFor(15, 2)` is **not** `9999999999999.99`. That value needs 16 significant
     * digits and PHP's default `precision` is 14, so the cast renders `10000000000000` — one cent
     * ABOVE what the column holds. {@see \App\Http\Middleware\AffiliateRateRangeGuard} built its
     * `max:` rule that way and therefore admitted a value the engine would then clamp under
     * `'strict' => false`: the very rewrite the guard exists to prevent, arriving through the
     * guard (`F-3`, found by an independent authorization review). `limitFor(5, 2)` -> `999.99` is
     * five digits and was never affected, which is why every rate case passed over it.
     *
     * This reuses {@see self::numericLiteral()} rather than adding a third spelling of the same
     * `number_format()` — the raw predicate already needed an exact rendering for exactly this
     * reason, and two renderings of one number is the duplicated-figure hazard in miniature.
     */
    public static function limitLiteralFor(int $precision, int $scale): string
    {
        return self::numericLiteral(self::limitFor($precision, $scale), $scale);
    }

    /**
     * IS THIS TARGET'S COLUMN ACTUALLY THERE? Asked per column, never per table.
     *
     * The vendored `customers` migration guards on `hasColumn('affiliate_code')` and then adds all
     * three columns, so a table carrying only the first — what a partial earlier run leaves — is
     * skipped entirely. The host's own `2026_12_02_000400` migration records that trap and asks per
     * column for the same reason; so does this.
     *
     * @param  array{table: string, column: string, precision: int, scale: int, default: float|null, kind: string}  $target
     */
    public static function isPresent(array $target, ?string $connection = null): bool
    {
        $schema = $connection === null ? Schema::getFacadeRoot() : Schema::connection($connection);

        return $schema->hasTable($target['table'])
            && $schema->hasColumn($target['table'], $target['column']);
    }

    /**
     * REFUSE THE CHANGE IF ANY STORED ROW WOULD BE REWRITTEN BY IT.
     *
     * Throws naming the column, the limit, the measured maximum and how many rows exceed it. It does
     * NOT clamp, round, delete or "fix" anything: the owner's authorisation says *"preserve
     * historical financial evidence"*, and a column change that silently rewrites a merchant's
     * configured rate is the opposite of that.
     *
     * `MAX(ABS(col))` AND A COUNT, not a row dump: a migration's exception message is written to a
     * log and must not carry a table's worth of data. The count tells a reader how big the
     * conversation is; the maximum tells them which limit to discuss.
     *
     * A WIDENING IS NOT CHECKED AT ALL and that is deliberate rather than an omission:
     * `decimal(15,2)` holds every value an `int` column can, so a query there would be a cost with
     * no possible finding. {@see self::narrows()} answers which is which.
     *
     * @param  array{table: string, column: string, precision: int, scale: int, default: float|null, kind: string}  $target
     *
     * @throws RuntimeException
     */
    public static function assertNoRowWouldLoseItsValue(array $target, ?string $connection = null): void
    {
        if (! self::isPresent($target, $connection)) {
            return;
        }

        if (! self::narrows($target)) {
            return;
        }

        $limit = self::limitFor($target['precision'], $target['scale']);

        $query = $connection === null
            ? DB::table($target['table'])
            : DB::connection($connection)->table($target['table']);

        /*
         * THE IDENTIFIER IS WRAPPED BY THE CONNECTION'S OWN GRAMMAR, which is not a style choice:
         * the first form wrote `"column"` by hand and that is ANSI/SQLite quoting. MySQL reads a
         * double-quoted token as a STRING LITERAL unless `ANSI_QUOTES` is set, so `ABS("commission")`
         * would have evaluated `ABS('commission')` = 0 there -- a predicate that matches nothing, in
         * a guard whose whole job is to refuse. It would have read as "no row exceeds the limit" on
         * the only engine where the clamp can actually happen.
         */
        $column = $query->getGrammar()->wrap(self::plainColumnName($target['column']));

        /*
         * THE MAGNITUDE IS COMPARED IN **PHP**, AND THAT IS A MEASURED CORRECTION, NOT CAUTION.
         * =========================================================================================
         *
         * The first form asked the engine: `whereRaw('ABS(' . $column . ') > ?', [$limit])`. That is
         * the obvious shape and it is **silently wrong on SQLite**, which is the engine the whole
         * test suite runs on. Laravel binds a PHP float as `PDO::PARAM_STR`, and SQLite's comparison
         * rules put every INTEGER and REAL value *before* every TEXT value regardless of content --
         * so `5000 > '999.99'` is **FALSE**. Measured, in one run, on the same table:
         *
         *     ... WHERE ABS(percentage) > ?          bound 999.99  ->  0 rows
         *     ... WHERE ABS(percentage) > 999.99     literal       ->  2 rows
         *
         * THE DANGEROUS PART IS WHICH INSTRUMENT SAW IT. MySQL coerces the string to a number, so
         * the real-engine harness `verify-referral-decimal-precision-on-mysql.php` §7 passed with
         * this bug in place -- a guard that refused correctly on MySQL and admitted everything on
         * SQLite. `ReferralPrecisionSchemaGuardTest` is what found it, which is the argument for
         * having both instruments rather than either: CLAUDE.md's standing lesson is that SQLite
         * hides real MySQL defects, and this is the same hazard running the other way.
         *
         * So the engine is asked only for `MAX(ABS(col))` -- an aggregate with no comparison in it
         * -- and the decision is PHP's, where a numeric string compares numerically on every
         * engine. The row COUNT below does need a predicate, and it takes a validated numeric
         * LITERAL rather than a binding for the same reason.
         */
        $largest = (clone $query)
            ->whereNotNull($target['column'])
            ->selectRaw('MAX(ABS(' . $column . ')) AS referral_precision_magnitude')
            ->value('referral_precision_magnitude');

        if ($largest === null || (float) $largest <= $limit) {
            return;
        }

        $offending = (clone $query)
            ->whereNotNull($target['column'])
            ->whereRaw('ABS(' . $column . ') > ' . self::numericLiteral($limit, $target['scale']))
            ->count();

        throw new RuntimeException(sprintf(
            "GAP-962: refusing to change `%s`.`%s` to decimal(%d,%d).\n\n"
            . "%d row(s) hold a value larger than that type can represent (|value| > %s); the "
            . "largest is %s. This column is %s.\n\n"
            . "NOTHING HAS BEEN CHANGED. The owner's authorisation for this work says \"preserve "
            . "historical financial evidence\", and under this project's `'strict' => false` "
            . "connection MySQL would CLAMP each of those rows to %s with only a warning -- "
            . "silently rewriting stored configuration or a stored balance.\n\n"
            . "What to do: read those rows. A referral rate above %s%% is almost certainly a data "
            . "defect rather than a policy, and correcting it is an owner decision, not a migration. "
            . "If the values are genuine, the target precision is the thing to widen -- in "
            . "App\\Support\\Referrals\\ReferralPrecisionSchema::TARGETS, in one place, which both "
            . "this migration and its MySQL verification script read.",
            $target['table'],
            $target['column'],
            $target['precision'],
            $target['scale'],
            $offending,
            self::show($limit),
            self::show((float) $largest),
            $target['kind'],
            self::show($limit),
            self::show($limit)
        ));
    }

    /**
     * DOES THIS TARGET NARROW THE RANGE OF WHAT THE COLUMN CAN HOLD?
     *
     * Compared against MySQL's signed `int` range, which is what all four columns are today. The
     * answer is false for the two `decimal(15,2)` money columns and true for the two `decimal(5,2)`
     * rate columns, so only the rates are queried.
     *
     * @param  array{table: string, column: string, precision: int, scale: int, default: float|null, kind: string}  $target
     */
    public static function narrows(array $target): bool
    {
        return self::limitFor($target['precision'], $target['scale']) < 2147483647.0;
    }

    /**
     * THE ORDER THE COLUMNS MAY SAFELY BE ALTERED IN, ONE UNTRANSACTED STATEMENT AT A TIME.
     * =============================================================================================
     *
     * `F-4`, from the independent authorization review of this slice. The migration's two passes
     * make it all-or-nothing **with respect to the guard's refusal** — nothing is altered until
     * every present target has been asked — and that is all they make it. Pass 2 then issues one
     * `ALTER TABLE` per target across three tables with **no transaction**, because MySQL's and
     * SQLite's schema grammars inherit `protected $transactions = false`, so a lock-wait timeout, a
     * privilege error, a dropped connection or a `Ctrl-C` between two statements still leaves a
     * half-applied schema that nothing rolls back.
     *
     * The order is therefore the only control left, and it is a real one: it decides WHICH half
     * states are reachable. {@see self::TARGETS} declares `affiliate_settings.percentage` first and
     * `affiliate_transactions.commission` third, so an interruption after the first statement
     * produced precisely the half state the migration calls the one that loses a referrer money —
     * a merchant can configure 2.5%, {@see ReferralRewards::grant()} credits 25.00 on a 1,000.00
     * basket while the `int` log column rounds the rate to 3, and `reverse()` recomputes 30.00
     * against that 25.00 grant.
     *
     * Three ranks, so that EVERY PREFIX of the result is a safe state:
     *
     *   0. a target that does not narrow ({@see self::narrows()}) — `decimal(15,2)` holds every
     *      value an `int` holds, so altering it alone cannot make any reader wrong.
     *   1. a narrowing column that only RECORDS a rate somebody else configured.
     *   2. the column a merchant CONFIGURES. Last, because until it is `decimal` no fractional rate
     *      can exist for an un-widened log column to round.
     *
     * The sort is stable (PHP 8), so targets of equal rank keep their `TARGETS` order and the
     * harness's *"target 1 / target 3"* prose keeps meaning what it says. `TARGETS` itself is NOT
     * reordered: it is the declaration, read by the migration, by the real-engine harness and by
     * the tests, and this is a statement about one loop in one of those readers.
     *
     * @param  list<array{table: string, column: string, precision: int, scale: int, default: float|null, kind: string}>  $targets
     * @return list<array{table: string, column: string, precision: int, scale: int, default: float|null, kind: string}>
     */
    public static function applyOrder(array $targets): array
    {
        $ordered = array_values($targets);

        usort($ordered, static fn (array $a, array $b): int => self::applyRank($a) <=> self::applyRank($b));

        return $ordered;
    }

    /**
     * 0 = a pure widening, 1 = a rate column that only records, 2 = the rate a merchant configures.
     *
     * @param  array{table: string, column: string, precision: int, scale: int, default: float|null, kind: string}  $target
     */
    private static function applyRank(array $target): int
    {
        if (! self::narrows($target)) {
            return 0;
        }

        return $target['table'] === 'affiliate_settings' && $target['column'] === 'percentage' ? 2 : 1;
    }

    /**
     * A PLAIN COLUMN NAME, OR NOTHING.
     *
     * The names come from {@see self::TARGETS}, a constant, so no request byte can reach the raw
     * fragment above. Checked anyway: `CLAUDE.md` records a live cross-tenant injection found among
     * fifteen dynamic raw-SQL sites that a census keyed on dangerous spellings had reported as one,
     * and the rule it drew is to whitelist the STATIC shape rather than hunt for the dynamic one.
     * This is that whitelist, for one identifier.
     */
    private static function plainColumnName(string $column): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) !== 1) {
            throw new RuntimeException("GAP-962: [{$column}] is not a plain column name.");
        }

        return $column;
    }

    /**
     * A BARE DECIMAL NUMERAL FOR A RAW PREDICATE, whitelisted by SHAPE.
     *
     * The value is {@see self::limitFor()} over two integers from {@see self::TARGETS}, a constant,
     * so nothing a caller supplies can reach it. It is validated anyway and the rule is the project's
     * own: *"when a census hunts for something dangerous, enumerate the safe set instead"* — this
     * accepts digits, one dot and an optional leading minus, and refuses anything else rather than
     * looking for characters that would be a problem. A locale that renders a float with a comma, or
     * an exponent form like `1.0E+13`, would both be refused here rather than reaching the engine.
     */
    private static function numericLiteral(float $value, int $scale): string
    {
        $literal = number_format($value, $scale, '.', '');

        if (preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $literal) !== 1) {
            throw new RuntimeException("GAP-962: [{$literal}] is not a bare decimal numeral.");
        }

        return $literal;
    }

    /** Trailing zeroes removed, so `999.99` reads as itself and `9999999999999.99` is not in `1.0E+13`. */
    private static function show(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
