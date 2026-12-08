<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `J330` — THE DECLARED STRUCTURE OF `exchange_payment_requests`, AND ITS GUARD.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 authorised building the collection rail for an exchange
 * difference the customer owes. This file answers one question and changes nothing: **is the table
 * that is already there the one `2026_12_05_000400_create_exchange_payment_requests_table` creates?**
 *
 * -------------------------------------------------------------------------------------------------
 *  {@see MEASURED} IS A MEASUREMENT, AND THIS CLASS SHIPPED FOR AN HOUR WITHOUT ONE
 * -------------------------------------------------------------------------------------------------
 *
 * The first draft of this file carried **no** `SHOW CREATE TABLE` constant, compared column NAMES
 * and the two unique keys only, and named the measurement as a residual — because it was written
 * believing the container had no MySQL server. It had one. `CLAUDE.md` §3 is explicit that this
 * premise *"has now been wrong in both directions"* and must be re-measured rather than believed
 * or dismissed, and re-measuring took one command: MariaDB 10.11.14 was running on
 * `/run/mysqld/mysqld.sock` the whole time. **So the honest-but-shallow guard was not a
 * constraint, it was an unchecked assumption**, and it is recorded here because the next person to
 * write one of these will be tempted by the same reasoning.
 *
 * {@see MEASURED} is now the verbatim `SHOW CREATE TABLE exchange_payment_requests` of a throwaway
 * MariaDB database on which this migration's own `up()` had just run. It is **not** a transcription
 * of the migration: `CLAUDE.md` §1 records that *the migrations are not the schema, and a
 * migration's WORDING is not its column* — `$table->float()` emits a `double`, and a paraphrase
 * that looks like a measurement is how a caveat got attached to the wrong column and withdrawn.
 * `verify-exchange-payment-requests-migration-on-mysql.php` asserts the live DDL is
 * **BYTE-IDENTICAL** to this constant, which is the only check that can tell a measurement from a
 * paraphrase; every other comparison here would be circular without it.
 *
 * {@see TEMPLATE} is that text with the table's charset and collation as tokens, because those two
 * are deployer-configured (`DB_CHARSET` / `DB_COLLATION`) and Laravel writes the CONFIGURED value
 * rather than the server default — the same reason `CodCollectionEventSchema` tokenises its own.
 *
 * **ONE COMPARATOR, NOT TWO.** The deep comparison goes through
 * {@see GateFSchemaGuard::differencesFrom()}, which is public for exactly this. A second brace-walk
 * over DDL re-learns every server-version quirk, wrongly, once per quirk — and this repository has
 * measured the cost of a second copy of a scanner twice (`Tests\Support\ScansPhpMethods` exists
 * because the second copy was wrong AND passing).
 *
 * **WHAT IS STILL CHECKED SEPARATELY, AND WHY.** `differencesFrom()` stops at column names on a
 * driver with type affinity, which is honest — a deep type comparison on SQLite proves nothing. But
 * **both unique keys are integrity guarantees rather than optimisations**, and both are checked on
 * every driver:
 *
 *   * `exchange_payment_requests_blocking_unique` is the duplicate-collection guard. Without it two
 *     concurrent requests both pass the service's own read and one exchange difference can be
 *     collected twice.
 *   * `exchange_payment_requests_provider_reference_unique` is the cross-tenant
 *     payment-attribution guard. Without it store B can present store A's capture as payment for
 *     B's own exchange.
 *
 * A table built without either would leave **every rule above it reading as though it worked**.
 * `getIndexes()` reports unique keys on SQLite — measured — so the claim is checkable on both
 * engines, and a dozen lines for two named claims is not a second comparator.
 *
 * **AND THE `ON UPDATE` EXPRESSION OF EVERY COLUMN, on mysql/mariadb**, read from
 * `information_schema` rather than parsed out of DDL. That is the one promotion which silently
 * falsifies this table's audit trail: a `timestamp NOT NULL` with no default, first in its table,
 * is promoted to `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` on a server with
 * `explicit_defaults_for_timestamp` OFF, and a request row IS updated three times over its life —
 * so a promoted `requested_at` would be rewritten by the acceptance and the record of when the
 * customer was asked would be gone. Every timestamp here is declared `->nullable()` precisely so
 * the promotion cannot apply. **The server this was measured on has that setting ON**, so the
 * measurement alone does not prove the check works; the harness introduces the promotion with an
 * `ALTER` and asserts that this guard catches it and names the column.
 *
 * -------------------------------------------------------------------------------------------------
 *  IT CHANGES NOTHING, EVER
 * -------------------------------------------------------------------------------------------------
 *
 * No `ALTER`, no `DROP`, no "repair". Two of the original GATE F drafts dropped a column *because*
 * it existed and a rollback destroyed 45 real `products.cost_price` values — and the rows behind
 * this guard are payment evidence. It throws, naming every disagreement, and the operator decides.
 *
 * @see \App\Services\ExchangeDifferenceCollection  the only writer and the only reader
 * @see \Tests\Unit\Database\ExchangePaymentRequestSchemaTest
 */
final class ExchangePaymentRequestSchema
{
    public const TABLE = 'exchange_payment_requests';

    /**
     * Verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14, 2026-12-05, on a throwaway database this
     * migration's `up()` had just run against. Do not edit by hand: re-measure with
     * `tests/Support/Security/bin/verify-exchange-payment-requests-migration-on-mysql.php`, which
     * asserts the live DDL is BYTE-IDENTICAL to this text.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `exchange_payment_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_exchange_id` bigint(20) unsigned NOT NULL,
  `blocking_exchange_id` bigint(20) unsigned DEFAULT NULL,
  `store_id` bigint(20) unsigned NOT NULL,
  `original_order_id` bigint(20) unsigned NOT NULL,
  `customer_id` bigint(20) unsigned NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `currency_code` varchar(8) DEFAULT NULL,
  `state` varchar(32) NOT NULL,
  `requested_by` bigint(20) unsigned NOT NULL,
  `requested_at` timestamp NULL DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `closed_reason` varchar(64) DEFAULT NULL,
  `provider` varchar(64) DEFAULT NULL,
  `provider_reference` varchar(191) DEFAULT NULL,
  `settled_amount` decimal(15,2) DEFAULT NULL,
  `settled_currency_code` varchar(8) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `exchange_payment_requests_blocking_unique` (`blocking_exchange_id`),
  UNIQUE KEY `exchange_payment_requests_provider_reference_unique` (`provider_reference`),
  KEY `exchange_payment_requests_store_order_index` (`store_id`,`original_order_id`),
  KEY `exchange_payment_requests_store_customer_index` (`store_id`,`customer_id`,`state`),
  KEY `exchange_payment_requests_exchange_index` (`order_exchange_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** {@see MEASURED} with the two deployer-configured values as tokens. See the class docblock. */
    private const TEMPLATE = <<<'SQL'
CREATE TABLE `exchange_payment_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_exchange_id` bigint(20) unsigned NOT NULL,
  `blocking_exchange_id` bigint(20) unsigned DEFAULT NULL,
  `store_id` bigint(20) unsigned NOT NULL,
  `original_order_id` bigint(20) unsigned NOT NULL,
  `customer_id` bigint(20) unsigned NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `currency_code` varchar(8) DEFAULT NULL,
  `state` varchar(32) NOT NULL,
  `requested_by` bigint(20) unsigned NOT NULL,
  `requested_at` timestamp NULL DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `closed_reason` varchar(64) DEFAULT NULL,
  `provider` varchar(64) DEFAULT NULL,
  `provider_reference` varchar(191) DEFAULT NULL,
  `settled_amount` decimal(15,2) DEFAULT NULL,
  `settled_currency_code` varchar(8) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `exchange_payment_requests_blocking_unique` (`blocking_exchange_id`),
  UNIQUE KEY `exchange_payment_requests_provider_reference_unique` (`provider_reference`),
  KEY `exchange_payment_requests_store_order_index` (`store_id`,`original_order_id`),
  KEY `exchange_payment_requests_store_customer_index` (`store_id`,`customer_id`,`state`),
  KEY `exchange_payment_requests_exchange_index` (`order_exchange_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    /** Every column the migration declares, in declaration order. */
    public const COLUMNS = [
        'id',
        'order_exchange_id',
        'blocking_exchange_id',
        'store_id',
        'original_order_id',
        'customer_id',
        'amount',
        'currency_code',
        'state',
        'requested_by',
        'requested_at',
        'accepted_at',
        'settled_at',
        'closed_at',
        'closed_reason',
        'provider',
        'provider_reference',
        'settled_amount',
        'settled_currency_code',
        'created_at',
        'updated_at',
    ];

    /**
     * The two unique keys, by name, and what each one guards.
     *
     * Both are integrity guarantees rather than optimisations — see the class docblock — so both are
     * compared on every driver, including the ones where a type comparison would prove nothing.
     *
     * @var array<string, array{columns: list<string>, guards: string}>
     */
    public const UNIQUE_KEYS = [
        'exchange_payment_requests_blocking_unique' => [
            'columns' => ['blocking_exchange_id'],
            'guards' => 'one live-or-paid payment request per exchange. Without it two concurrent '
                . 'requests both pass the service\'s own check and one exchange difference can be '
                . 'collected twice',
        ],
        'exchange_payment_requests_provider_reference_unique' => [
            'columns' => ['provider_reference'],
            'guards' => 'one use of a provider capture, platform-wide. Without it store B can '
                . 'present store A\'s capture as payment for B\'s own exchange, which is the '
                . 'cross-tenant payment attribution the ruling names',
        ],
    ];

    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /**
     * Refuse to continue unless the live table is the one this migration creates.
     *
     * @throws RuntimeException naming every disagreement
     */
    public static function assertCompatible(?string $connection = null): void
    {
        $differences = self::differences($connection);

        if ($differences === []) {
            return;
        }

        throw new RuntimeException(
            'The live `' . self::TABLE . '` is not the table '
            . '2026_12_05_000400_create_exchange_payment_requests_table creates. NOTHING WAS '
            . "CHANGED. Disagreements:\n  - " . implode("\n  - ", $differences)
            . "\n\nWhat this comparison covered:\n  - " . implode("\n  - ", self::$notes)
        );
    }

    /**
     * Every disagreement between the live table and the declared structure.
     *
     * Empty when compatible, and empty when the table is absent — there is then nothing to compare
     * and the caller is about to create it. That distinction is the same one
     * `CodCollectionEventSchema` draws and it is deliberate: "the table is not there" is a complete
     * answer, not a failure to read.
     *
     * @return list<string>
     */
    public static function differences(?string $connection = null): array
    {
        self::$notes = [];

        $schema = Schema::connection($connection);

        if (! $schema->hasTable(self::TABLE)) {
            self::$notes[] = 'the table does not exist, so there was nothing to compare: the '
                . 'caller is about to create it';

            return [];
        }

        /*
         * ONE CALL, BOTH DRIVERS. `differencesFrom()` compares the whole DDL deeply on
         * mysql/mariadb and falls back to COLUMN NAMES on any other driver, saying so in its own
         * notes. Nothing here re-implements either half -- see the class docblock.
         */
        $differences = GateFSchemaGuard::differencesFrom(
            self::expectedDdl($connection),
            self::TABLE,
            $connection,
            'this migration'
        );

        self::$notes = GateFSchemaGuard::notes();
        self::$notes[] = 'table CHARSET and COLLATION were taken from this connection\'s own '
            . 'configuration (DB_CHARSET / DB_COLLATION), because Laravel writes the configured '
            . 'value rather than the database default';

        /* ───────────────────────────────────────────────────── 2. THE TWO UNIQUE KEYS */

        self::$notes[] = 'both UNIQUE keys were compared by name and by column list, because each '
            . 'is an integrity guarantee rather than an optimisation and a table without one '
            . 'leaves every rule above it reading as though it worked';

        $uniques = [];

        foreach ($schema->getIndexes(self::TABLE) as $index) {
            if (! $index['unique'] || $index['primary']) {
                continue;
            }

            $uniques[(string) $index['name']] = array_values(array_map(
                'strval',
                (array) $index['columns']
            ));
        }

        foreach (self::UNIQUE_KEYS as $name => $key) {
            if (! isset($uniques[$name])) {
                $differences[] = "UNIQUE KEY `{$name}` (" . implode(', ', $key['columns'])
                    . ') is MISSING from the live table -- it guards ' . $key['guards'];

                continue;
            }

            if ($uniques[$name] !== $key['columns']) {
                $differences[] = "UNIQUE KEY `{$name}` covers (" . implode(', ', $uniques[$name])
                    . ') on the live table and (' . implode(', ', $key['columns'])
                    . ') in this migration -- it guards ' . $key['guards'];
            }
        }

        /* ──────────────────────────────── 3. THE TIMESTAMP PROMOTION, WHERE IT CAN HAPPEN */

        $driver = $schema->getConnection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            /*
             * `differencesFrom()` has already said, in its own notes, that it stopped at column
             * names on this driver. The two unique keys above were compared anyway, because they
             * are the integrity guarantees the ruling names rather than optimisations.
             */
            return array_values($differences);
        }

        self::$notes[] = 'the ON UPDATE expression of every column was compared, because a '
            . '`timestamp NOT NULL` with no default is promoted to ON UPDATE CURRENT_TIMESTAMP on '
            . 'a server with explicit_defaults_for_timestamp OFF, and this table\'s rows are '
            . 'updated three times over their life';

        foreach (self::onUpdateExpressions($schema->getConnection(), $connection) as $column => $expression) {
            $differences[] = "column `{$column}` carries `ON UPDATE {$expression}` on the live "
                . 'table. This migration declares no such column: the server has promoted a '
                . 'timestamp, so an unrelated UPDATE of a request row will silently rewrite it. '
                . 'The remedy is the server setting explicit_defaults_for_timestamp, not a column '
                . 'change';
        }

        return array_values($differences);
    }

    /** The expected `CREATE TABLE` for a connection, with its configured charset and collation. */
    public static function expectedDdl(?string $connection = null): string
    {
        $name = $connection ?? (string) config('database.default');
        $config = (array) config('database.connections.' . $name, []);

        return self::render(
            (string) ($config['charset'] ?? 'utf8mb4'),
            (string) ($config['collation'] ?? 'utf8mb4_unicode_ci')
        );
    }

    /** {@see TEMPLATE} with both tokens filled in. */
    public static function render(string $charset, string $collation): string
    {
        return str_replace(['{charset}', '{collation}'], [$charset, $collation], self::TEMPLATE);
    }

    /** What the last comparison covered, and what it did not. @return list<string> */
    public static function notes(): array
    {
        return self::$notes;
    }

    /**
     * Columns the LIVE table auto-updates, keyed by column name.
     *
     * Read from `information_schema` rather than parsed out of a `SHOW CREATE TABLE`, because that
     * is the catalogue the server itself answers from and it needs no DDL text to compare against.
     *
     * @return array<string, string>
     */
    private static function onUpdateExpressions($liveConnection, ?string $connection): array
    {
        $promoted = [];

        try {
            $rows = $liveConnection->select(
                'select COLUMN_NAME as column_name, EXTRA as extra from information_schema.COLUMNS '
                . 'where TABLE_SCHEMA = database() and TABLE_NAME = ?',
                [self::TABLE]
            );
        } catch (\Throwable $theCatalogueIsUnreadable) {
            /*
             * A CONNECTION THAT CANNOT ANSWER IS NOT A DISAGREEMENT. Reporting one here would make
             * the migration refuse on a server whose `information_schema` is restricted, which is a
             * lockout dressed as caution -- the direction `FinancePermission` is on record for
             * getting wrong. The note says the check did not happen, which is the honest answer.
             */
            self::$notes[] = 'the ON UPDATE check could NOT be performed: information_schema was '
                . 'unreadable on this connection (' . $theCatalogueIsUnreadable->getMessage() . ')';

            return [];
        }

        foreach ($rows as $row) {
            $extra = strtolower((string) ($row->extra ?? ''));

            if (str_contains($extra, 'on update')) {
                $promoted[(string) $row->column_name] = trim(
                    substr($extra, strpos($extra, 'on update') + strlen('on update'))
                );
            }
        }

        return $promoted;
    }
}
