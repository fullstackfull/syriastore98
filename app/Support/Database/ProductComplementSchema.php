<?php

namespace App\Support\Database;

/**
 * `PRD-005` — THE MEASURED STRUCTURE OF THE COMPLEMENTARY-PRODUCTS TABLE.
 *
 * Authority: `2026_12_05_000300_create_product_complements_table`, not production. See
 * {@see RepositoryTableSchema} for why that distinction has its own class, and for what the
 * comparison does and does not cover on a driver without `SHOW CREATE TABLE`.
 *
 * **THERE IS NO PRICE COLUMN AND NO QUANTITY COLUMN, AND THAT IS LOAD-BEARING RATHER THAN
 * INCIDENTAL.** A complementary product is a SUGGESTION — the shopper reaches it through the
 * ordinary product card and buys it as an ordinary line at its ordinary price. A price or a
 * quantity here would make it a bundle member, and both bundle pricing (`PRICE-003`) and what a
 * *flexible* bundle even is are reserved to the owner on `PRD-005`'s own matrix row. If either
 * column ever appears, this guard REFUSES the migration naming it — which is the outcome wanted:
 * whoever adds it re-measures this heredoc in the same change, and the two decisions cannot drift
 * apart silently.
 *
 * The heredoc is a verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14 on a database `php artisan
 * migrate` had just built from zero. **Do not edit by hand: re-measure** with
 * `tests/Support/Security/bin/verify-prd005-complements-migration-on-mysql.php`.
 */
final class ProductComplementSchema extends RepositoryTableSchema
{
    public static function templates(): array
    {
        return ['product_complements' => self::COMPLEMENTS];
    }

    protected static function whatTheRowsAre(string $table): string
    {
        return 'This table holds A MERCHANT\'S OWN STATEMENT ABOUT THEIR CATALOGUE -- which of '
            . 'their products go with which. It exists in no other table, and the category-based '
            . 'carousel it replaces is random rather than a record of anything, so nothing '
            . 'reconstructs it.';
    }

    private const COMPLEMENTS = <<<'SQL'
CREATE TABLE `product_complements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `complement_product_id` bigint(20) unsigned NOT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_complements_pair_unique` (`product_id`,`complement_product_id`),
  KEY `product_complements_store_product_index` (`store_id`,`product_id`,`position`),
  KEY `pc_store_complement_index` (`store_id`,`complement_product_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;
}
