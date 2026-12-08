<?php

namespace App\Support\Database;

/**
 * `INV-002` — THE MEASURED STRUCTURE OF `product_stock_holds`, AND THE GUARD.
 * =================================================================================================
 *
 * The coordinator's instruction of 2026-12-06 authorises a development-and-test migration in those
 * words and forbids a backfill. **Nothing in this file runs a migration anywhere.** It answers one
 * question: whether a table that is already there is the one
 * `2026_12_06_000100_create_product_stock_holds_table` creates.
 *
 * {@see MeasuredTableGuard} does the comparing, so this class holds only what is specific to this
 * table: the measurement, and what a human must do when the two disagree. That split is the point —
 * three predecessor guards each carry a private copy of the comparison, and CLAUDE.md records what a
 * second copy of a structural walk costs: *the second copy was wrong AND passing*.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHERE THE DDL CAME FROM
 * -------------------------------------------------------------------------------------------------
 *
 * {@see MEASURED} is the verbatim `SHOW CREATE TABLE` of a throwaway **MariaDB 10.11.14** database on
 * which this migration had just been run, on 2026-12-06, by
 * `tests/Support/Security/bin/verify-inv002-stock-holds-on-mysql.php`. It is a MEASUREMENT, not a
 * transcription of the migration: CLAUDE.md records that *the migrations are not the schema, and a
 * migration's WORDING is not its column* — the claim that `delivery_boys` lacked both commission
 * columns was written from a migration and refuted by a dump.
 *
 * Do not edit it by hand. Re-measure with the harness.
 */
final class ProductStockHoldSchema
{
    public const TABLE = 'product_stock_holds';

    /**
     * Verbatim `SHOW CREATE TABLE product_stock_holds` from MariaDB 10.11.14, 2026-12-06.
     *
     * The charset and collation clause is substituted at comparison time by
     * {@see MeasuredTableGuard::expectedDdl()}, because those two are deployer configuration and
     * not structure.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `product_stock_holds` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `variant_id` bigint(20) unsigned DEFAULT NULL,
  `line_key` varchar(64) NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `holder_type` varchar(32) NOT NULL,
  `holder_id` varchar(64) NOT NULL,
  `held_by` bigint(20) unsigned DEFAULT NULL,
  `note` varchar(191) DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `released_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_stock_holds_holder_line_unique` (`store_id`,`holder_type`,`holder_id`,`line_key`),
  KEY `product_stock_holds_store_line_index` (`store_id`,`line_key`),
  KEY `product_stock_holds_store_live_index` (`store_id`,`released_at`,`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /**
     * WHAT A HUMAN MUST DO when the live table disagrees, in the words of this table's own risk.
     *
     * The MISSING UNIQUE KEY is the dangerous one and it is named first on purpose: without
     * `product_stock_holds_holder_line_unique` one justification can hold the same line twice, so a
     * retried checkout or a redelivered webhook doubles the held quantity — and held units are units
     * the shop will not sell. The failure is therefore a shop that refuses orders for stock it
     * physically has, which is the hardest kind for a merchant to diagnose because nothing is
     * missing anywhere.
     */
    public const RECONCILE = 'these rows are the merchant\'s own record of which units are promised '
        . 'to whom, and nothing reconstructs it -- the design deliberately never writes '
        . '`products.product_stock`. A MISSING UNIQUE KEY is the most dangerous disagreement of all: '
        . 'without `product_stock_holds_holder_line_unique` one justification can hold the same line '
        . 'twice, so a retried checkout doubles the held quantity and the shop then refuses orders '
        . 'for stock it physically has -- a fault with nothing missing anywhere to find. So: read the '
        . 'rows FIRST, add the missing objects by hand, and migrate again. Only drop the table if it '
        . 'holds nothing, and know that dropping it makes every held unit sellable at the same '
        . 'instant with no record that it was ever promised. Two GATE F drafts dropped a column '
        . '*because* it existed and a rollback destroyed 45 real `cost_price` values; this guard '
        . 'refuses rather than repeat it.';

    /**
     * REFUSE TO CONTINUE unless an existing `product_stock_holds` is the one this repository creates.
     *
     * @throws \RuntimeException naming every disagreement
     */
    public static function assertCompatible(?string $connection = null): void
    {
        MeasuredTableGuard::assertCompatible('INV-002', self::TABLE, self::MEASURED, self::RECONCILE, $connection);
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
