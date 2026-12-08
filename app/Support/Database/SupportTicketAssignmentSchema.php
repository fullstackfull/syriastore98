<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * `SUPPORT-001` — THE MEASURED STRUCTURE OF `support_ticket_assignments`, AND THE GUARD.
 * =================================================================================================
 *
 * Nothing in this file runs a migration anywhere. It answers one question: whether a table that is
 * already there is the one `2026_12_05_000300_create_support_ticket_assignments_table` creates.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS NOT AN ENTRY IN `GateFProductionSchema`
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderShipmentSchema` and `OrderFulfilmentStageSchema` set out the distinction and it holds
 * verbatim here: `GateFProductionSchema` holds a **MEASUREMENT OF PRODUCTION**, where the live
 * structure is the authority and the migration must be a no-op; this holds a **MEASUREMENT OF WHAT
 * THIS REPOSITORY'S OWN MIGRATION PRODUCES**, where the migration is the authority because the
 * table exists in no production database and must not until an owner decides. Adding it to that
 * class would break `GateFProductionSchemaFidelityTest`'s verbatim ratchet against
 * `docs/GATE-F-VERIFIED-SCHEMA.md` AND misrepresent where the DDL came from.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE COMPARISON IS BORROWED WHOLE, AND THAT IS THE POINT
 * -------------------------------------------------------------------------------------------------
 *
 * {@see GateFSchemaGuard::differencesFrom()} does the work. Both sides go through the SAME parser,
 * so the diff is structural rather than textual and no server-version quirk reads as a difference —
 * integer display widths, `current_timestamp()` versus `CURRENT_TIMESTAMP`, a column collation
 * printed only when it differs from the table's.
 *
 * **NO SECOND COPY OF THE KEY WALK.** `OrderShipmentSchema` carries a private
 * `compareWhatThisDriverCanAnswer()` that compares nullability and every index on SQLite as well.
 * It is better off MySQL, and it is also ~90 lines of index arithmetic that would become a THIRD
 * copy if transcribed here — which is the hazard CLAUDE.md measures directly: *"a second copy of a
 * brace walk is the same hazard as a second copy of a figure, and the second copy was wrong AND
 * passing"*. So this class takes the shared comparator and is **explicit about what that costs**:
 *
 *   - off MySQL/MariaDB the comparison is **COLUMN NAMES ONLY**, which {@see notes()} states rather
 *     than implies;
 *   - so the UNIQUE KEY'S PRESENCE is not checked on SQLite by this guard — instead its EFFECT is,
 *     by `TicketAssignmentAndSlaTest::test_the_engine_refuses_a_second_assignment_row_for_one_ticket`,
 *     which inserts a second row for one ticket and requires the engine to refuse it. A behavioural
 *     assertion on the driver the suite runs on is stronger evidence than a guard reading an index
 *     name, not weaker;
 *   - and the full structure — types, unsignedness, defaults, the engine, every key — is measured on
 *     a real MariaDB 10.11.14 by
 *     `tests/Support/Security/bin/verify-support001-assignment-sla-on-mysql.php`.
 *
 * If `OrderShipmentSchema`'s deeper SQLite comparison is ever lifted into `GateFSchemaGuard` as a
 * shared method, this class should call it. It is deliberately not lifted here: that would edit a
 * guard another slice's tests pin byte-identical, for a table those tests are not about.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHERE THE DDL CAME FROM
 * -------------------------------------------------------------------------------------------------
 *
 * {@see MEASURED} is the verbatim `SHOW CREATE TABLE` of a throwaway **MariaDB 10.11.14** database
 * on which this migration had just been run, on 2026-12-05, by the harness named above. It is a
 * MEASUREMENT, not a transcription of the migration: CLAUDE.md records that *the migrations are not
 * the schema, and a migration's WORDING is not its column*.
 *
 * The table's CHARSET and COLLATION are substituted from the connection's own configuration, because
 * those two are **DEPLOYER CONFIGURATION AND NOT STRUCTURE** — `config/database.php` reads them from
 * `DB_CHARSET` / `DB_COLLATION` and Laravel emits whatever is configured, so a literal would make
 * this guard refuse a correctly built table in any environment that sets either. `ENGINE` is NOT
 * substituted and IS compared: a `MyISAM` table would silently have no transactions.
 */
final class SupportTicketAssignmentSchema
{
    public const TABLE = 'support_ticket_assignments';

    /**
     * Verbatim `SHOW CREATE TABLE support_ticket_assignments` from MariaDB 10.11.14, 2026-12-05, on
     * a database this migration had just built. Do not edit by hand: re-measure with the harness.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `support_ticket_assignments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned DEFAULT NULL,
  `support_ticket_id` bigint(20) unsigned NOT NULL,
  `assigned_to` bigint(20) unsigned NOT NULL,
  `assigned_by` bigint(20) unsigned DEFAULT NULL,
  `response_due_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `support_ticket_assignments_ticket_unique` (`support_ticket_id`),
  KEY `support_ticket_assignments_store_assignee_index` (`store_id`,`assigned_to`),
  KEY `support_ticket_assignments_store_due_index` (`store_id`,`response_due_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /** @var list<string> what the last comparison covered, and what it deliberately did not */
    private static array $notes = [];

    /**
     * REFUSE TO CONTINUE unless an existing table is the one this repository creates.
     *
     * Call it from the migration's `up()` INSTEAD of returning early on `Schema::hasTable()` alone,
     * and again after the `Schema::create()` so that a server which mangled the shape becomes a
     * refusal naming the column.
     *
     * THROWING IS THE SAFE OUTCOME: nothing is created, altered or dropped, the migration is NOT
     * recorded, and `migrate` stops with a field-by-field account. It never "repairs" the table —
     * the two GATE F drafts that dropped a column *because* it existed destroyed 45 real
     * `cost_price` values on rollback.
     *
     * @throws RuntimeException naming every disagreement
     */
    public static function assertCompatible(?string $connection = null): void
    {
        $differences = self::differences($connection);

        if ($differences === []) {
            return;
        }

        throw new RuntimeException(self::refusal($differences, self::$notes));
    }

    /**
     * Every disagreement between the live table and the measured structure. Empty when compatible,
     * and empty when the table is ABSENT — there is then nothing to check and the caller is about
     * to create it.
     *
     * @return list<string>
     */
    public static function differences(?string $connection = null): array
    {
        self::$notes = [];

        if (! Schema::connection($connection)->hasTable(self::TABLE)) {
            self::$notes[] = 'the table does not exist, so there was nothing to compare: the caller '
                . 'is about to create it';

            return [];
        }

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

        $driver = Schema::connection($connection)->getConnection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            self::$notes[] = "driver is '{$driver}', not mysql/mariadb: this is a COLUMN NAME "
                . 'comparison only. The unique key is not read here -- its EFFECT is asserted by '
                . 'TicketAssignmentAndSlaTest, and the full structure by '
                . 'verify-support001-assignment-sla-on-mysql.php';
        }

        return $differences;
    }

    /** @return list<string> */
    public static function notes(): array
    {
        return self::$notes;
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

    /**
     * The measured text with the two deployer-configured values substituted.
     *
     * SUBSTITUTED RATHER THAN HELD AS A SECOND TEMPLATE CONSTANT — `OrderShipmentSchema`'s choice
     * and its reasoning: two near-identical heredocs are a duplicated structure, and an edit to one
     * is an edit nobody made to the other.
     */
    public static function render(string $charset, string $collation): string
    {
        return preg_replace(
            '/DEFAULT CHARSET=\S+ COLLATE=\S+$/',
            'DEFAULT CHARSET=' . $charset . ' COLLATE=' . $collation,
            self::MEASURED
        ) ?? self::MEASURED;
    }

    /**
     * @param  list<string>  $differences
     * @param  list<string>  $notes
     */
    private static function refusal(array $differences, array $notes): string
    {
        $lines = [];
        $lines[] = sprintf(
            'SUPPORT-001 STOPPED: `%s` already exists but it is NOT the table this migration creates.',
            self::TABLE
        );
        $lines[] = '';
        $lines[] = 'Nothing was created, altered or dropped, and this migration was NOT recorded -- so '
            . '`migrate:status` keeps telling the truth and the table can still be reconciled.';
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

        $lines[] = '';
        $lines[] = 'HOW TO RECONCILE IT. This table holds the OWNER AND THE RESPONSE DEADLINE of every '
            . 'open support ticket and nothing else derives them -- `support_tickets` has no such '
            . 'column, which is the whole of SUPPORT-001 gap (a). A MISSING '
            . '`support_ticket_assignments_ticket_unique` is the most dangerous disagreement: one '
            . 'ticket can then hold two assignments and the desk shows whichever the engine returns '
            . 'first, with no way for the merchant to tell. So read the rows FIRST, add the missing '
            . 'objects by hand, and migrate again. Only drop the table if it holds nothing.';

        return implode("\n", $lines);
    }
}
