<?php

namespace App\Support\Database;

/**
 * `PRD-006` — THE MEASURED STRUCTURE OF THE THREE PRODUCT-COLLECTION TABLES.
 *
 * The authority here is {@see \Illuminate\Database\Migrations\Migration} `2026_12_05_000100_create_product_collection_tables`,
 * not production: these tables do not exist in production and must not until an owner decides.
 * {@see RepositoryTableSchema} holds the comparison and explains why that distinction has its own
 * class rather than a 16th entry in `GateFProductionSchema`.
 *
 * Each heredoc is a verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14 on a database `php artisan
 * migrate` had just built from zero, with the table charset and collation tokenised because those
 * two are deployer configuration rather than structure. **Do not edit by hand: re-measure** with
 * `tests/Support/Security/bin/verify-prd-catalogue-migrations-on-mysql.php`.
 */
final class ProductCollectionSchema extends RepositoryTableSchema
{
    public static function templates(): array
    {
        return [
            'product_collections' => self::COLLECTIONS,
            'product_collection_products' => self::MEMBERSHIP,
            'product_collection_placements' => self::PLACEMENTS,
        ];
    }

    protected static function whatTheRowsAre(string $table): string
    {
        return match ($table) {
            'product_collections' => 'This table holds a MERCHANT\'S OWN CURATION -- the groups they '
                . 'named and, for a smart collection, the rules they wrote. Nothing reconstructs it.',
            'product_collection_products' => 'This table holds WHICH PRODUCTS a merchant chose to put '
                . 'in each manual collection, and in what order. That membership exists in no other '
                . 'table.',
            default => 'This table holds WHERE ON THEIR SHOP FRONT a merchant placed each collection. '
                . 'Dropping it un-places every collection in every theme.',
        };
    }

    private const COLLECTIONS = <<<'SQL'
CREATE TABLE `product_collections` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `name` varchar(191) NOT NULL,
  `slug` varchar(191) NOT NULL,
  `kind` varchar(16) NOT NULL,
  `description` text DEFAULT NULL,
  `status` tinyint(4) NOT NULL DEFAULT 1,
  `rule_match` varchar(8) NOT NULL DEFAULT 'all',
  `rules` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`rules`)),
  `product_sort` varchar(24) NOT NULL DEFAULT 'manual',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_collections_store_slug_unique` (`store_id`,`slug`),
  KEY `product_collections_store_status_index` (`store_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    private const MEMBERSHIP = <<<'SQL'
CREATE TABLE `product_collection_products` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `collection_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_collection_products_unique` (`collection_id`,`product_id`),
  KEY `pcp_store_product_index` (`store_id`,`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;

    private const PLACEMENTS = <<<'SQL'
CREATE TABLE `product_collection_placements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` bigint(20) unsigned NOT NULL,
  `collection_id` bigint(20) unsigned NOT NULL,
  `theme_id` varchar(191) NOT NULL,
  `slot` varchar(64) NOT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `status` tinyint(4) NOT NULL DEFAULT 1,
  `heading` varchar(191) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_collection_placements_unique` (`store_id`,`theme_id`,`slot`,`collection_id`),
  KEY `pcpl_store_collection_index` (`store_id`,`collection_id`)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collation}
SQL;
}
