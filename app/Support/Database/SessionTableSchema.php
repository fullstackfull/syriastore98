<?php

namespace App\Support\Database;

/**
 * `GAP-367` — THE MEASURED STRUCTURE OF `sessions`, AND THE GUARD THAT ENFORCES IT.
 * =================================================================================================
 *
 * `.env.example` ships `SESSION_DRIVER=database` and `config/session.php` defaults `'driver'` to
 * `database` and `'table'` to `sessions`, and until `2026_12_17_000100_create_sessions_table` **no
 * migration in this repository or in any of the 70 vendored modules created that table** — the only
 * `create('sessions')` in the tree was Laravel's unpublished stub. So a deployment taken from the
 * shipped configuration had a broken session store from its first request. The migration's header
 * carries the rest of the measurement and what it deliberately does not touch.
 *
 * -------------------------------------------------------------------------------------------------
 *  NOT A 16TH ENTRY IN `GateFProductionSchema`, AND THE DIFFERENCE IS NOT A TECHNICALITY HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `GateFProductionSchema` holds a MEASUREMENT OF PRODUCTION: its 15 tables exist on the live server
 * with live data, so on any disagreement *the production structure is the authority*. This holds a
 * measurement of WHAT THIS REPOSITORY'S OWN MIGRATION PRODUCES, and `sessions` occurs **zero** times
 * in that class, which is itself evidence: the live server's measured DDL does not contain this
 * table.
 *
 * **THE ASYMMETRY MATTERS MORE FOR THIS TABLE THAN FOR ITS SIBLINGS, AND IS WORTH SAYING PLAINLY.**
 * `product_stock_holds` and `order_fulfilment_stages` exist in no production database at all. This
 * one MIGHT: an operator running `SESSION_DRIVER=database` must have created a `sessions` table by
 * hand or by running `php artisan session:table` themselves, and that table will have come from the
 * same framework stub as this one. If it has, this guard answers *compatible* and the migration is a
 * true no-op. If it does NOT match — a `text` `payload`, a missing `last_activity` index — the guard
 * **refuses and names the disagreement**, which is the only safe answer, because the two faults that
 * shape would cause do not announce themselves (see {@see RECONCILE}).
 *
 * -------------------------------------------------------------------------------------------------
 *  WHERE THE DDL CAME FROM
 * -------------------------------------------------------------------------------------------------
 *
 * {@see MEASURED} is the verbatim `SHOW CREATE TABLE sessions` of a throwaway MariaDB **10.11.14**
 * database on 2026-12-17, after running exactly the `Schema::create()` closure the migration holds —
 * not a transcription of that closure. CLAUDE.md: *the migrations are not the schema, and a
 * migration's WORDING is not its column.* Two readings it settles that the closure does not state:
 * `string('id')->primary()` emits `varchar(255)` with no length cap of its own, and
 * `foreignId(...)->nullable()` emits `bigint(20) unsigned DEFAULT NULL` with **no FOREIGN KEY** —
 * the stub asks for none and none appears.
 *
 * Charset and collation are substituted from the live connection's configuration by
 * {@see MeasuredTableGuard::expectedDdl()}, because `config/database.php` reads them from
 * `DB_CHARSET` / `DB_COLLATION` and Laravel writes the CONFIGURED value rather than the database
 * default. `ENGINE` is compared and not tokenised: a `MyISAM` sessions table would silently have no
 * transactions, and session writes race on every concurrent request a browser makes.
 */
final class SessionTableSchema
{
    public const TABLE = 'sessions';

    /**
     * Verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14, 2026-12-17, on a throwaway database that
     * had just run this migration's own `Schema::create()` closure. Do not edit by hand: re-measure.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `sessions` (
  `id` varchar(255) NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `payload` longtext NOT NULL,
  `last_activity` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /**
     * WHAT A HUMAN MUST DO when the live table disagrees, in the words of this table's own risk.
     *
     * **NEITHER OF THE TWO LIKELY DISAGREEMENTS ANNOUNCES ITSELF, which is why this refuses instead
     * of repairing.** A `text` `payload` does not error — MySQL truncates at 64 KiB and the session
     * is then unreadable, so the person is signed out at an unpredictable moment with nothing in any
     * log naming a column. A missing `sessions_last_activity_index` does not error either: the
     * garbage collector simply table-scans every time its lottery fires, which on a busy store is a
     * slow site and not a failure. Both are therefore reported as *"the application behaves oddly"*
     * rather than as a schema fault, and a guard that quietly accepted the table would make them
     * permanent AND invisible.
     */
    public const RECONCILE = 'these rows are live sessions: every person currently signed in, '
        . 'merchant, shopper and driver. Do NOT drop the table to make this guard pass -- that signs '
        . 'all of them out at once, mid-task, and nothing restores them. Add the missing objects by '
        . 'hand instead and migrate again. The two disagreements most likely to appear are a `text` '
        . 'rather than `longtext` `payload`, which TRUNCATES a session at 64 KiB and signs the person '
        . 'out with nothing in any log naming a column, and a missing '
        . '`sessions_last_activity_index`, which leaves the garbage collector table-scanning on every '
        . 'request that fires it. If the table is genuinely empty and unused -- the deployment runs '
        . '`file` or `redis` -- dropping it is safe, but confirm WHICH driver is running first, '
        . 'because `GAP-367` records that this repository does not contain the `.env` that answers '
        . 'it. Two GATE F drafts dropped a column *because* it existed and a rollback destroyed 45 '
        . 'real `cost_price` values; this guard refuses rather than repeat it.';

    /**
     * REFUSE TO CONTINUE unless an existing `sessions` is the one this repository creates.
     *
     * @throws \RuntimeException naming every disagreement
     */
    public static function assertCompatible(?string $connection = null): void
    {
        MeasuredTableGuard::assertCompatible('GAP-367', self::TABLE, self::MEASURED, self::RECONCILE, $connection);
    }

    /**
     * Every disagreement, without throwing. Empty when compatible AND when the table is absent —
     * {@see MeasuredTableGuard::notes()} says which.
     *
     * @return list<string>
     */
    public static function differences(?string $connection = null): array
    {
        return MeasuredTableGuard::differences(self::TABLE, self::MEASURED, $connection);
    }

    /** The expected `CREATE TABLE` for a connection, with its configured charset and collation. */
    public static function expectedDdl(?string $connection = null): string
    {
        return MeasuredTableGuard::expectedDdl(self::MEASURED, $connection);
    }
}
