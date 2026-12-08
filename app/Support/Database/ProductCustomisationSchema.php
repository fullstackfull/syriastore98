<?php

namespace App\Support\Database;

/**
 * `PRD-003` — THE MEASURED STRUCTURE OF THE TWO PER-PRODUCT CUSTOMISATION TABLES.
 *
 * Authority: `2026_12_05_000200_create_product_customisation_tables`, not production. See
 * {@see RepositoryTableSchema} for why that distinction has its own class, and for what the
 * comparison does and does not cover on a driver without `SHOW CREATE TABLE`.
 *
 * **NEITHER TEMPLATE CARRIES A PRICE COLUMN, AND THAT IS LOAD-BEARING RATHER THAN INCIDENTAL.**
 * `PRD-004` (the customisation's price, in the order record) is `PRICE-003`'s object and is owned by
 * another workstream. If a price column appears on either table, this guard REFUSES the migration
 * naming it — which is the outcome wanted: whoever adds it re-measures these heredocs in the same
 * change, and the two decisions cannot drift apart silently.
 *
 * Each heredoc is a verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14 on a database `php artisan
 * migrate` had just built from zero. **Do not edit by hand: re-measure** with
 * `tests/Support/Security/bin/verify-prd-catalogue-migrations-on-mysql.php`.
 */
final class ProductCustomisationSchema extends RepositoryTableSchema
{
    public static function templates(): array
    {
        return [
            'product_customisations' => self::DEFINITIONS,
            'product_customisation_values' => self::ANSWERS,
        ];
    }

    protected static function whatTheRowsAre(string $table): string
    {
        return match ($table) {
            'product_customisations' => 'This table holds WHAT EACH PRODUCT MAY BE CUSTOMISED WITH -- '
                . 'the merchant\'s own field definitions. Dropping it leaves every stored answer '
                . 'pointing at a field that no longer exists.',
            default => 'This table holds WHAT A SHOPPER ASKED FOR ON AN ORDER THEY PAID FOR -- the name '
                . 'engraved on a gift, the artwork uploaded for a print. It is the only record of what '
                . 'the merchant has to make, and nothing reconstructs it.',
        };
    }

    private const DEFINITIONS = <<<'SQL'
CREATE TABLE `product_customisations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `type` varchar(16) NOT NULL,
  `label` varchar(191) NOT NULL,
  `help_text` varchar(255) DEFAULT NULL,
  `required` tinyint(1) NOT NULL DEFAULT 0,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `status` tinyint(4) NOT NULL DEFAULT 1,
  `max_length` int(10) unsigned DEFAULT NULL,
  `options` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`options`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_customisations_store_product_index` (`store_id`,`product_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    private const ANSWERS = <<<'SQL'
CREATE TABLE `product_customisation_values` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `customisation_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `cart_id` bigint(20) unsigned DEFAULT NULL,
  `label_snapshot` varchar(191) NOT NULL,
  `type_snapshot` varchar(16) NOT NULL,
  `value` text DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pcv_cart_customisation_unique` (`cart_id`,`customisation_id`),
  KEY `pcv_store_order_index` (`store_id`,`order_id`),
  KEY `pcv_store_cart_index` (`store_id`,`cart_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;
}
