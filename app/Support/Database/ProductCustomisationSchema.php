<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\Schema;

/**
 * `PRD-003` — THE MEASURED STRUCTURE OF THE TWO PER-PRODUCT CUSTOMISATION TABLES.
 *
 * Authority: `2026_12_05_000200_create_product_customisation_tables`, not production. See
 * {@see RepositoryTableSchema} for why that distinction has its own class, and for what the
 * comparison does and does not cover on a driver without `SHOW CREATE TABLE`.
 *
 * **BOTH CURRENT TEMPLATES NOW CARRY A `surcharge` COLUMN, AND THE WAY IT GOT HERE IS THE POINT.**
 * Until 2026-12-15 this docblock said the opposite — *"neither template carries a price column, and
 * that is load-bearing rather than incidental"* — and named the refusal as the wanted outcome:
 * whoever added one would have to re-measure these heredocs **in the same change**, so the offer's
 * structure and the guard could not drift apart silently. `PRICE-003` is that change, and the
 * mechanism did exactly its job: `2026_12_15_000300_add_surcharge_to_product_customisations` could
 * not be written without editing this file.
 *
 * So the refusal is still live, pointed one step further out: a SECOND price column, or a rename of
 * this one, refuses again. What is NOT asserted here is the money's MEANING — that the amount is per
 * unit, is added after the discount stack resolves, and is never itself discounted. That lives in
 * {@see \App\Support\Catalogue\CustomisationSurcharge} and in the cart readers' own comments,
 * because a column type cannot carry it.
 *
 * **THE MIGRATION'S WORD IS `surcharge` AND `ProductCustomisationController`'s DOCBLOCK SAID
 * `price`.** The create migration's header prescribed the whole shape this slice built — a
 * per-option amount in the `options` JSON needing no migration, a per-field amount as one nullable
 * decimal here, and the RECORD as one nullable decimal on the answers table *"written by the same
 * code that already writes `label_snapshot` and `type_snapshot` beside it"* — and it called the
 * thing a surcharge throughout. The controller called it a price. The migration's word won, as the
 * document that prescribed the structure; the disagreement is recorded in the ALTER's header so the
 * next reader does not have to re-derive which to believe.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO ACCEPTED SHAPES, AND THE REASON IS A RE-ENTRY THE CREATE MIGRATION REALLY HAS
 * -------------------------------------------------------------------------------------------------
 *
 * {@see acceptedTemplates()} names both, each with the reason it is accepted. The create migration
 * (`2026_12_05_000200`) calls `assertCompatible()` **above** its own `Schema::hasTable()` early
 * return, so it re-asserts against whatever is there — and between it and the ALTER the correct
 * structure is the one WITHOUT the column. A single forward-only template would make that migration
 * throw on a database holding the pre-surcharge tables, which is the exact state
 * `verify-prd-catalogue-migrations-on-mysql.php` builds when it runs the create migration alone.
 * The price-list guard needed the same thing hours earlier for the same reason, and
 * {@see PriceListSchema::acceptedTemplates()} is the pattern this follows.
 *
 * Each heredoc is a verbatim `SHOW CREATE TABLE` from MariaDB 10.11.14 on a database `php artisan
 * migrate` had just built from zero. **Do not edit by hand: re-measure** with
 * `tests/Support/Security/bin/verify-prd-catalogue-migrations-on-mysql.php`.
 */
final class ProductCustomisationSchema extends RepositoryTableSchema
{
    /**
     * Which accepted shape {@see templates()} currently describes. Set only by {@see differences()}
     * while it tries each in turn, and always restored to the current structure afterwards — so
     * every OTHER caller (`expectedDdl()`, `render()`, the MySQL harness) sees the fully-migrated
     * tables, which is what a reader repairing a database needs to be told to repair toward.
     */
    private static string $shape = 'with-surcharge';

    public static function templates(): array
    {
        if (self::$shape === 'pre-surcharge') {
            return [
                'product_customisations' => self::DEFINITIONS_PRE_SURCHARGE,
                'product_customisation_values' => self::ANSWERS_PRE_SURCHARGE,
            ];
        }

        return [
            'product_customisations' => self::DEFINITIONS,
            'product_customisation_values' => self::ANSWERS,
        ];
    }

    /**
     * The structures this guard accepts, each with the reason. Order is the order they are tried.
     *
     * @return array<string, string>
     */
    public static function acceptedTemplates(): array
    {
        return [
            'with-surcharge' => 'the current structure, PRICE-003\'s per-field and recorded '
                . 'surcharge included (2026_12_15_000300 has run)',
            'pre-surcharge' => 'the structure before the surcharge, which is still correct between '
                . '2026_12_05_000200 and 2026_12_15_000300 on a fresh migrate',
        ];
    }

    /**
     * Every disagreement between the live table and the NEAREST accepted structure; `[]` when it
     * matches either, and `[]` when the table is absent.
     *
     * The parent does the comparing — driver detection, `SHOW CREATE TABLE` on MySQL, the
     * name/nullability/index walk on SQLite — and this only chooses which template it compares
     * against. WHEN NEITHER MATCHES the report is taken against the CURRENT structure rather than
     * the closest one, which is a deliberate difference from {@see PriceListSchema::differences()}:
     * there the two shapes differ by one column and "closest" is informative, and here the honest
     * instruction to a human reading a refusal is always "make it the shape a migrated tree has".
     * It also keeps the parent's `notes()` describing the same template the differences are from,
     * which a closest-of-two report cannot guarantee.
     *
     * @return list<string>
     */
    public static function differences(string $table, ?string $connection = null): array
    {
        try {
            foreach (array_keys(self::acceptedTemplates()) as $shape) {
                self::$shape = $shape;

                if (parent::differences($table, $connection) === []) {
                    return [];
                }
            }

            self::$shape = 'with-surcharge';

            return parent::differences($table, $connection);
        } finally {
            self::$shape = 'with-surcharge';
        }
    }

    /** Memoised {@see surchargeColumnExists()}; `null` until asked once. */
    private static ?bool $surchargeColumn = null;

    /**
     * Whether the ANSWER table can record what was charged — i.e. whether
     * `2026_12_15_000300_add_surcharge_to_product_customisations` has run on this connection.
     *
     * **WHY A READ OF THE SCHEMA RATHER THAN A CONSTANT, AND WHY IT IS THE *ANSWER* TABLE.** The two
     * columns arrive in one ALTER, so either both exist or neither does; this asks about the answers
     * table because that is the one the WRITE path needs — `ProductCustomisations::put()` records
     * the amount beside `label_snapshot`, and a write naming a column the table does not have is a
     * hard SQL error at the moment a shopper adds a line to their basket. The offer side degrades
     * instead of failing: a field-level amount reads as absent, and the per-OPTION amount lives in
     * the `options` JSON and needs no column at all, so a tree one migration behind still offers and
     * charges priced CHOICES correctly and loses only the flat per-field kind.
     *
     * **THE OPERATIONAL CONSEQUENCE, WHICH IS THE ONE `PriceListSchema::marketColumnExists()`
     * CARRIES AND IS WORTH READING TWICE.** The answer is memoised for the life of the process, so a
     * long-lived FPM worker, an Octane worker or a queue worker that answered `false` before the
     * ALTER keeps answering `false` after it. Reload them once the migration has run, or the record
     * column stays unwritten on exactly the requests those workers serve — silently, because the
     * degraded path is a correct path and emits nothing. Nothing in a test can observe this: a
     * `RefreshDatabase` tree always has the column and the memo is fresh in every process.
     */
    public static function surchargeColumnExists(?string $connection = null): bool
    {
        if (self::$surchargeColumn === null) {
            /*
             * BOTH TABLES, AND THE REASON IS THE SAME ONE `available()` GIVES. This answer gates the
             * write of `product_customisations.surcharge` as well as the answer row's, and it asked
             * only about the ANSWER table until the independent review of this slice, 2026-12-16.
             * The two columns do arrive in one `up()`, but that `up()` is not transactional, so a
             * half-applied ALTER would leave the probe answering true and the merchant's amount
             * dropped behind a success flash. Asking both costs one more `hasColumn()` once per
             * process.
             */
            self::$surchargeColumn = Schema::connection($connection)
                    ->hasColumn('product_customisations', 'surcharge')
                && Schema::connection($connection)
                    ->hasColumn('product_customisation_values', 'surcharge');
        }

        return self::$surchargeColumn;
    }

    /** Forget the memoised answer. For a test that drops or adds the column mid-process. */
    public static function forgetSurchargeColumn(): void
    {
        self::$surchargeColumn = null;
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

    /**
     * THE STRUCTURE BEFORE `PRICE-003`, kept verbatim. See {@see acceptedTemplates()} for the state
     * in which it is the correct one. Byte-identical to `DEFINITIONS` apart from the one column.
     */
    private const DEFINITIONS_PRE_SURCHARGE = <<<'SQL'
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

    /** THE ANSWER STRUCTURE BEFORE `PRICE-003`, kept verbatim. @see DEFINITIONS_PRE_SURCHARGE */
    private const ANSWERS_PRE_SURCHARGE = <<<'SQL'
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
  `surcharge` decimal(15,2) DEFAULT NULL,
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
  `surcharge` decimal(15,2) DEFAULT NULL,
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
