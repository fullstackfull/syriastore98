<?php

use App\Support\Shipping\ShippingMethodKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `GAP-262` / `P04-P8-02` — A SHIPPING METHOD'S IDENTITY, SO THAT ITS NAME CAN BE A NAME.
 * =================================================================================================
 *
 * **DEVELOPMENT AND TEST ONLY**, as every migration added since Phase 04 is, and for the same
 * reason: who may run a migration against production is the owner's decision and is not a property
 * of this file. Nothing here has been run against production.
 *
 * -------------------------------------------------------------------------------------------------
 * IT ADDS. IT DOES NOT BACKFILL, AND IT DOES NOT READ OR WRITE ONE EXISTING ROW.
 * -------------------------------------------------------------------------------------------------
 *
 * Every shipping handler decides what to charge by comparing `method_name` — free text from the
 * merchant's own form — against hardcoded English literals, so a method named in Arabic ships free
 * and the merchant absorbs the carrier's cost (`GAP-262`, measured on one row with the name as the
 * only variable: `'Local pickup'` -> 25.00, `'استلام من المتجر'` -> 0.00).
 *
 * This column is the stable, non-display identity that replaces that comparison. It is **NULLABLE
 * with no default** and is left NULL for every row that exists, which is what keeps this migration
 * price-neutral: `App\Support\Shipping\ShippingMethodKind::of()` resolves a NULL identity through a
 * deterministic read-time map over the four names the platform itself has ever written, so an
 * existing row reaches exactly the arm it reaches today.
 *
 * A backfill — `UPDATE shipping_methods SET method_type = …` — was considered and **rejected**: it
 * is a write to merchants' live commercial configuration, it is unnecessary (the read-time map
 * answers the same question), and it cannot be undone for a row whose name was ambiguous. The
 * identity is written only when a merchant or the platform CREATES a method and says which kind it
 * is.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS COLUMN DOES *NOT* DECIDE.
 * -------------------------------------------------------------------------------------------------
 *
 * It does not decide what an UNRECOGNISED method costs. Starting to charge for a method that ships
 * free today is a live, shopper-visible price change — **owner decision I13**
 * (`docs/development/OWNER-DECISION-PACKAGE.md`), unanswered — and both pricing doors keep their
 * present default arm untouched. See `ShippingMethodKind`'s own docblock.
 *
 * -------------------------------------------------------------------------------------------------
 * `VARCHAR(32)`, NOT AN ENUM.
 * -------------------------------------------------------------------------------------------------
 *
 * An enum would have to be altered for every new carrier kind, on a table every checkout reads. The
 * known values are 13 characters at most (`delivery_syria`) and are named in
 * {@see ShippingMethodKind}, which validates what it reads: a value naming no known kind resolves
 * as UNKNOWN rather than being trusted, so the database is not the place the vocabulary is
 * enforced.
 *
 * Not indexed: nothing queries BY the kind. It is read off a row already resolved by primary key.
 */
return new class extends Migration
{
    private const LENGTH = 32;

    public function up(): void
    {
        if (! Schema::hasTable('shipping_methods')) {
            /*
             * NOT an error. `shipping_methods` is created by
             * 2023_12_19_061038_create_shipping_methods_table, which runs long before this; a tree
             * where it is missing is mid-rebuild, and throwing here would turn that into a failed
             * migration run. Nothing reads the column until it exists.
             */
            return;
        }

        if (Schema::hasColumn('shipping_methods', ShippingMethodKind::COLUMN)) {
            $this->assertCompatible();

            return;
        }

        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->string(ShippingMethodKind::COLUMN, self::LENGTH)
                ->nullable()
                ->after('method_name');
        });

        ShippingMethodKind::forget();
    }

    /**
     * A DOCUMENTED NO-OP.
     *
     * Dropping the column destroys every declared identity and silently returns those rows to being
     * priced by the words in their name — which is the defect, re-introduced by a rollback and
     * recorded nowhere. That is the exact failure two GATE F drafts produced: a rollback that
     * destroyed 45 `cost_price` values *because* the column existed.
     *
     * A deployment that needs the column gone removes it deliberately, with the owner's decision in
     * hand. The application works with it absent either way — {@see ShippingMethodKind::available()}
     * asks the live schema.
     */
    public function down(): void
    {
        // Intentionally empty. See the docblock above.
    }

    /**
     * THE COLUMN THAT IS ALREADY THERE MUST BE ABLE TO HOLD WHAT THIS FILE WOULD HAVE CREATED — or
     * this throws, naming the disagreement, rather than leaving a silent mismatch behind a
     * `hasColumn()` guard (CLAUDE.md §1, GATE F).
     *
     * Scoped to this ONE column on purpose: the question is never "is `shipping_methods` the table
     * this repository builds", which would fail on unrelated production drift and then get
     * suppressed.
     *
     * `Schema::getColumns()` rather than `SHOW CREATE TABLE`, because this has to answer on SQLite
     * too. The only property anything depends on is that the column holds a short string and is
     * nullable; a wider string type or a `TEXT` is ACCEPTED, since refusing an environment that is
     * functionally correct is the guard crying wolf.
     */
    private function assertCompatible(): void
    {
        $found = null;

        foreach (Schema::getColumns('shipping_methods') as $column) {
            if (($column['name'] ?? null) === ShippingMethodKind::COLUMN) {
                $found = $column;
                break;
            }
        }

        if ($found === null) {
            // hasColumn() said yes and the listing says no: do not guess which is right.
            throw new RuntimeException(sprintf(
                'shipping_methods.%s is reported present but absent from the column listing; '
                . 'resolve the schema disagreement before migrating.',
                ShippingMethodKind::COLUMN
            ));
        }

        if (($found['nullable'] ?? true) !== true) {
            throw new RuntimeException(sprintf(
                'shipping_methods.%s exists but is NOT NULL. Every row that predates this column '
                . 'must read NULL, which is what keeps GAP-262 price-neutral; a NOT NULL column '
                . 'means something has already written an identity for rows nobody declared one '
                . 'for. Reconcile it before migrating.',
                ShippingMethodKind::COLUMN
            ));
        }
    }
};
