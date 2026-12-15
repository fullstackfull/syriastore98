<?php

namespace App\Support\Database;

/**
 * `INV-003` — THE MEASURED STRUCTURE OF `stock_corrections`, AND THE GUARD.
 * =================================================================================================
 *
 * **Nothing in this file runs a migration anywhere.** It answers one question: whether a table that
 * is already there is the one `2026_12_06_000300_create_stock_corrections_table` creates.
 *
 * {@see MeasuredTableGuard} does the comparing, so this class holds only what is specific to this
 * table: the measurement, and what a human must do when the two disagree. CLAUDE.md records what a
 * second copy of a structural walk costs -- *the second copy was wrong AND passing* -- so the walk
 * is not copied here.
 *
 * {@see MEASURED} is the verbatim `SHOW CREATE TABLE` of a throwaway **MariaDB 10.11.14** database
 * on which this migration had just been run, on 2026-12-06, by
 * `tests/Support/Security/bin/verify-inv003-stock-corrections-on-mysql.php`. It is a MEASUREMENT and
 * not a transcription of the migration: CLAUDE.md records that *the migrations are not the schema,
 * and a migration's WORDING is not its column*. Do not edit it by hand -- re-measure with the
 * harness.
 */
final class StockCorrectionSchema
{
    public const TABLE = 'stock_corrections';

    /**
     * Verbatim `SHOW CREATE TABLE stock_corrections` from MariaDB 10.11.14, 2026-12-06.
     *
     * The charset and collation clause is substituted at comparison time by
     * {@see MeasuredTableGuard::expectedDdl()}, because those two are deployer configuration and
     * not structure.
     */
    public const MEASURED = <<<'SQL'
CREATE TABLE `stock_corrections` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `variant_id` bigint(20) unsigned DEFAULT NULL,
  `quantity_before` int(11) DEFAULT NULL,
  `quantity_after` int(11) NOT NULL,
  `source` varchar(32) NOT NULL,
  `event` varchar(32) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `note` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stock_corrections_line_index` (`store_id`,`product_id`,`variant_id`),
  KEY `stock_corrections_store_recent_index` (`store_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    /**
     * WHAT A HUMAN MUST DO when the live table disagrees, in the words of this table's own risk.
     *
     * The risk here is the opposite shape from `product_stock_holds`', and saying so is the point:
     * nothing reads this table to decide a sale, so a disagreement cannot refuse an order or mint
     * availability. What it can do is make the merchant's only answer to *"why is this 7 and not
     * 9"* wrong -- and a stock history that is confidently wrong is worse than one that is absent,
     * because an absent one sends them to look elsewhere.
     */
    public const RECONCILE = 'these rows are the only record of who SET a stock figure and to what, '
        . 'and nothing reconstructs them -- the figures themselves live in `products.product_stock` '
        . 'and `product_variants.stock`, which carry no history. Nothing reads this table to decide '
        . 'a sale, so a disagreement cannot refuse an order; what it can do is make a merchant\'s '
        . 'stock history wrong, which is worse than an absent one because they will believe it. So: '
        . 'read the rows FIRST, add the missing objects by hand, and migrate again. A MISSING '
        . '`quantity_before` OR `quantity_after` IS THE DANGEROUS DISAGREEMENT: without the pair, a '
        . 'correction states no figure and the row becomes a timestamp with nothing in it. Only drop '
        . 'the table if it holds nothing. Two GATE F drafts dropped a column *because* it existed '
        . 'and a rollback destroyed 45 real `cost_price` values; this guard refuses rather than '
        . 'repeat it.';

    /**
     * REFUSE TO CONTINUE unless an existing `stock_corrections` is the one this repository creates.
     *
     * @throws \RuntimeException naming every disagreement
     */
    public static function assertCompatible(?string $connection = null): void
    {
        MeasuredTableGuard::assertCompatible('INV-003', self::TABLE, self::MEASURED, self::RECONCILE, $connection);
    }

    /**
     * Every disagreement, without throwing. Empty when compatible AND when the table is absent --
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
