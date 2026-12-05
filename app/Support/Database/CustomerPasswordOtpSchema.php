<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `P01-SEC-13` — WHAT `customers.password_otp` MUST LOOK LIKE BEFORE AND AFTER THE PREPARED
 * WIDENING, AND THE GUARD THAT REFUSES ANYTHING ELSE.
 * =================================================================================================
 *
 * The prepared migration lives at
 * `database/migrations/_sec13_pending/0001_draft_widen_customers_password_otp.php.draft` and is
 * **not applied anywhere**: it is parked under the owner's authorisation for this package —
 * *"You may prepare a migration and tests on the isolated branch, but do not apply a migration to
 * the development server."* Nothing in this file runs a migration. It only answers two questions
 * the migration must not assume:
 *
 *   before  {@see assertAlterIsSafe()}  is the live column the shape this change was measured
 *                                       against, so that altering it is the right move?
 *   after   {@see assertWidened()}      did the alter actually produce a column that can hold what
 *                                       the web reset writes?
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `Schema::hasColumn()` WAS NOT ENOUGH, WHICH IS THIS CLASS'S WHOLE REASON TO EXIST
 * -------------------------------------------------------------------------------------------------
 *
 * {@see GateFSchemaGuard}'s opening paragraph states the rule this repository learned the hard way:
 * a name check *"is therefore proof that a `CREATE` would fail, not proof that skipping it is
 * safe"*. The draft's `up()` guarded on `hasTable()` and `hasColumn()` and then issued its
 * `->change()` unconditionally — so on a server whose `password_otp` had been replaced out of band
 * by something this package never measured, the migration would alter it anyway, record itself as
 * **Ran**, and the disagreement would become permanent AND invisible. Refusing instead stops
 * `migrate` before anything is altered and before the row is written, and prints the shape it
 * disagreed with.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS ACCEPTED, AND WHY THE WIDE CASE IS A PASS RATHER THAN A REFUSAL
 * -------------------------------------------------------------------------------------------------
 *
 *   an integer family column   the measured state. `create_customers_table` declares
 *                              `$table->integer('password_otp')->nullable()`, which emits `int(11)`
 *                              on MariaDB 10.11 — measured by
 *                              `tests/Support/Security/bin/verify-sec13-migration-on-mysql.php`,
 *                              not inferred from the Blueprint call. This is the column the
 *                              widening exists for.
 *   a string column already
 *   at least {@see MINIMUM_WIDTH}
 *                              the draft's own precondition 1: *"a server provisioned outside these
 *                              migrations may already be VARCHAR, in which case this is a no-op"*.
 *                              Accepted, because a no-op is the correct outcome there — and because
 *                              a REFUSAL would be worse than useless: it would stop `migrate` on a
 *                              server that is already correct.
 *
 * Anything else is refused by name: a `date`, a `blob`, an `enum`, a `json`, or a string column too
 * narrow to hold a hash. None of those is a shape this package has measured, and each would mean the
 * live schema is not the one the draft's docblock argues about.
 *
 * -------------------------------------------------------------------------------------------------
 * ON A DRIVER WITH TYPE AFFINITY, IT SAYS WHAT IT DID NOT CHECK
 * -------------------------------------------------------------------------------------------------
 *
 * `P01-SEC-13` is the canonical case of SQLite hiding a real MySQL defect (`CLAUDE.md` §3), so a
 * class that pretended to verify a column width on SQLite would be the same error one level up. On
 * `mysql`/`mariadb` this reads `information_schema.COLUMNS` for the real `DATA_TYPE`,
 * `CHARACTER_MAXIMUM_LENGTH` and `IS_NULLABLE`. On any other driver it compares the only thing that
 * driver can honestly answer — Laravel's own column type — and records in {@see notes()} that the
 * width and nullability were NOT checked. It never claims to have verified a type on an engine that
 * cannot hold one.
 *
 * @see \Tests\Feature\Security\CustomerPasswordOtpColumnMigrationTest
 * @see tests/Support/Security/bin/verify-sec13-migration-on-mysql.php
 */
final class CustomerPasswordOtpSchema
{
    public const TABLE = 'customers';

    public const COLUMN = 'password_otp';

    /**
     * WHAT THE WIDENING TARGETS. 255 is the draft's figure and its reason is carried here rather
     * than restated: bcrypt's 60 characters with room for argon2id's ~97 should the hashing driver
     * ever change.
     */
    public const TARGET_WIDTH = 255;

    /**
     * THE NARROWEST COLUMN THAT IS STILL CORRECT, which is not the same number as the target.
     * `Hash::make()` emits 60 characters under bcrypt — asserted in the Feature test against the
     * live hashing driver rather than hard-coded here as a belief about it — so a server already
     * holding `varchar(64)` needs no change, while `varchar(32)` would truncate and is refused.
     */
    public const MINIMUM_WIDTH = 60;

    /** Live types this migration was measured against and may widen. */
    private const INTEGER_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'];

    /** Live types that can already hold a hash, given enough width. */
    private const STRING_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

    /** @var list<string> set by the last comparison */
    private static array $notes = [];

    /** @return list<string> */
    public static function notes(): array
    {
        return self::$notes;
    }

    /**
     * Refuse to alter the column unless its live shape is one this package has measured.
     *
     * Called from the prepared migration's `up()` once the table and column are known to exist,
     * INSTEAD of proceeding on the name alone.
     *
     * @throws RuntimeException naming the live shape it disagreed with; alters nothing
     */
    public static function assertAlterIsSafe(?string $connection = null): void
    {
        $differences = self::differences($connection);

        if ($differences === []) {
            return;
        }

        throw new RuntimeException(self::refusal(
            'P01-SEC-13 STOPPED BEFORE ALTERING ANYTHING',
            $differences,
            self::$notes
        ));
    }

    /**
     * Assert the RESULT, which is one step further than a `hasColumn()` guard can reach.
     *
     * `CodCollectionEventSchema`'s migration makes the same move and states the general reason: a
     * server can produce a column that is not the one the Blueprint described. Here the specific
     * risk is the one this whole finding is about — a column that silently cannot hold the value
     * the product writes to it — so the migration asserts it rather than reporting success.
     *
     * @throws RuntimeException when the column still cannot hold what the web reset writes
     */
    public static function assertWidened(?string $connection = null): void
    {
        $live = self::live($connection);

        if ($live === null) {
            throw new RuntimeException(self::refusal(
                'P01-SEC-13 COULD NOT READ THE COLUMN IT HAD JUST ALTERED',
                [sprintf('`%s.%s` is not present after the alter', self::TABLE, self::COLUMN)],
                self::$notes
            ));
        }

        $differences = [];

        if (! in_array($live['type'], self::STRING_TYPES, true)) {
            $differences[] = sprintf(
                'after the alter `%s.%s` is `%s`, not a string type -- it still cannot hold a hash',
                self::TABLE,
                self::COLUMN,
                $live['type']
            );
        } elseif ($live['width'] !== null && $live['width'] < self::MINIMUM_WIDTH) {
            $differences[] = sprintf(
                'after the alter `%s.%s` is `%s(%d)`, narrower than the %d characters bcrypt emits '
                    . '-- the hash would be truncated',
                self::TABLE,
                self::COLUMN,
                $live['type'],
                $live['width'],
                self::MINIMUM_WIDTH
            );
        }

        if ($live['nullable'] === false) {
            $differences[] = sprintf(
                'after the alter `%s.%s` is NOT NULL; every writer in the product clears it to NULL '
                    . '(CustomerLoginController and Api\AuthController both do), so a NOT NULL '
                    . 'column would make clearing a spent code fail',
                self::TABLE,
                self::COLUMN
            );
        }

        if ($differences !== []) {
            throw new RuntimeException(self::refusal(
                'P01-SEC-13 ALTERED THE COLUMN AND THE RESULT IS NOT USABLE',
                $differences,
                self::$notes
            ));
        }
    }

    /**
     * Every disagreement between the live column and a shape this migration may act on.
     *
     * @return list<string> empty when it is safe to proceed
     */
    public static function differences(?string $connection = null): array
    {
        $live = self::live($connection);

        if ($live === null) {
            return [sprintf('`%s.%s` does not exist on this connection', self::TABLE, self::COLUMN)];
        }

        if (in_array($live['type'], self::INTEGER_TYPES, true)) {
            return [];
        }

        if (in_array($live['type'], self::STRING_TYPES, true)) {
            // Precondition 1's server. Already correct, so this is a no-op and not a refusal.
            if ($live['width'] === null || $live['width'] >= self::MINIMUM_WIDTH) {
                return [];
            }

            return [sprintf(
                '`%s.%s` is `%s(%d)`, a string column too narrow for the %d characters bcrypt '
                    . 'emits. Widening it is probably right, but this package measured an integer '
                    . 'column and has never measured this one -- decide it deliberately rather '
                    . 'than letting a migration written for `int` act on it.',
                self::TABLE,
                self::COLUMN,
                $live['type'],
                $live['width'],
                self::MINIMUM_WIDTH
            )];
        }

        return [sprintf(
            '`%s.%s` is `%s`. This migration was measured against an integer column '
                . '(`create_customers_table` declares `integer(\'%s\')->nullable()`), and `%s` is '
                . 'neither that nor a string column already able to hold a hash. The live schema is '
                . 'not the one this change was written for.',
            self::TABLE,
            self::COLUMN,
            $live['type'],
            self::COLUMN,
            $live['type']
        )];
    }

    /**
     * The live column, as deeply as this driver can honestly answer.
     *
     * @return array{type: string, width: int|null, nullable: bool|null}|null
     */
    private static function live(?string $connection = null): ?array
    {
        self::$notes = [];

        if (! Schema::connection($connection)->hasTable(self::TABLE)
            || ! Schema::connection($connection)->hasColumn(self::TABLE, self::COLUMN)) {
            return null;
        }

        $driver = DB::connection($connection)->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            self::$notes[] = "driver is '{$driver}', not mysql/mariadb: Laravel's own column TYPE "
                . 'was compared and the column WIDTH and nullability were NOT -- on an engine with '
                . 'type affinity a width check would prove nothing, and P01-SEC-13 is itself the '
                . 'defect that affinity hid';

            $type = (string) Schema::connection($connection)
                ->getColumnType(self::TABLE, self::COLUMN);

            return ['type' => strtolower($type), 'width' => null, 'nullable' => null];
        }

        self::$notes[] = 'deep comparison against information_schema.COLUMNS: DATA_TYPE, '
            . 'CHARACTER_MAXIMUM_LENGTH and IS_NULLABLE';

        $row = DB::connection($connection)->selectOne(
            'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [self::TABLE, self::COLUMN]
        );

        if ($row === null) {
            return null;
        }

        $row = (array) $row;
        $width = $row['CHARACTER_MAXIMUM_LENGTH'] ?? $row['character_maximum_length'] ?? null;

        return [
            'type' => strtolower((string) ($row['DATA_TYPE'] ?? $row['data_type'] ?? '')),
            'width' => $width === null ? null : (int) $width,
            'nullable' => strtoupper((string) ($row['IS_NULLABLE'] ?? $row['is_nullable'] ?? '')) === 'YES',
        ];
    }

    /**
     * @param  list<string>  $differences
     * @param  list<string>  $notes
     */
    private static function refusal(string $headline, array $differences, array $notes): string
    {
        $lines = [$headline . '.', ''];
        $lines[] = 'Nothing was altered and this migration was NOT recorded, so `migrate:status` '
            . 'keeps telling the truth rather than claiming the column is managed when it is not.';
        $lines[] = '';
        $lines[] = sprintf('%d disagreement%s:', count($differences), count($differences) === 1 ? '' : 's');

        foreach ($differences as $i => $difference) {
            $lines[] = sprintf('  %2d. %s', $i + 1, $difference);
        }

        if ($notes !== []) {
            $lines[] = '';
            $lines[] = 'What the comparison did and did not cover:';
            foreach ($notes as $note) {
                $lines[] = '  - ' . $note;
            }
        }

        return implode(PHP_EOL, $lines);
    }
}
