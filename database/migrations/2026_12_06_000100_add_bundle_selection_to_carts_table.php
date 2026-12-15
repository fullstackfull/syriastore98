<?php

use App\Support\Commerce\CartBundleSelection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OWNER DIRECTIVE `J62` / `PRD-005` CLAUSE (ii) — `carts.bundle_selection`.
 * =================================================================================================
 *
 * The directive, verbatim: *"Immediately complete the remaining PRD-005 functionality, including
 * the shopper-facing flexible selector and its actual checkout integration. Use the existing
 * ProductBundle architecture and refusalForSelection contract, including storefront themes, cart
 * behaviour, pricing, inventory and order integration."*
 *
 * `PHASE-04-J62-PRODUCT-BUNDLES.md` §3.3 is the row this closes, and it is explicit that the
 * blocker was a schema one:
 *
 * > *"**A bundle cannot be one cart line.** `carts` has no bundle grouping column and the engine
 * > prices lines."*
 *
 * This column does NOT make a bundle one cart line, and that distinction is the whole design — see
 * {@see CartBundleSelection}'s docblock. A bundle is still bought as its member lines, each priced
 * by the engine that already exists and each decrementing stock through the service that already
 * exists. What the column adds is the GROUPING and the shopper's INTENT: which lines came from
 * which bundle and what was chosen, so the basket can show a bundle, remove one, and re-validate
 * one against a definition the merchant may since have changed.
 *
 * -------------------------------------------------------------------------------------------------
 * SCOPE: DEVELOPMENT AND TEST ONLY. PRODUCTION EXECUTION IS NOT AUTHORISED.
 *
 * The same posture as `2026_12_02_000100_add_product_name_snapshot_to_carts_table` and `ORD-008`,
 * and the application is built for it: `CartBundleSelection::available()` asks the LIVE schema and
 * every writer, reader and door checks it first, so with this migration unrun the storefront
 * behaves exactly as it did before this feature existed — no selector on the product page, no
 * bundle note in the basket, no bundle key on an order line.
 * `ShopperBundleSelectorTest::test_everything_still_works_with_the_column_absent` drops the column
 * and drives the product page, the add door and the basket read to prove that, rather than
 * asserting it here.
 *
 * -------------------------------------------------------------------------------------------------
 * `up()` DOES NOT TRUST `hasColumn()`, AND `down()` IS A DOCUMENTED NO-OP.
 *
 * Both rules come from GATE F's measured experience, which `CLAUDE.md` records:
 *
 *   * *"Each migration calls `GateFSchemaGuard::assertCompatible()` rather than trusting
 *     `hasTable()` and **throws** naming every disagreement"* — a blind early return records the
 *     migration as Ran against a structure nobody verified. So if the column is already present,
 *     this checks that it is the column this file would have created and throws naming the
 *     disagreement otherwise.
 *   * *"every `down()` is a documented no-op — two drafts dropped a column *because* it existed and
 *     a rollback destroyed 45 `cost_price` values."* A rollback here would destroy the grouping of
 *     every live bundle in every basket, and nothing can reconstruct it: the member lines are
 *     ordinary rows and the group token exists nowhere else. So `down()` drops nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * `TEXT` AND NOT `VARCHAR(191)`, WHICH IS THE ONE PLACE THIS DIFFERS FROM THE SNAPSHOT COLUMN.
 *
 * The stored document repeats the whole selection on every line of a group (see
 * {@see CartBundleSelection}), and a flexible bundle may name any number of eligible products. A
 * selection of eight members is already around 220 characters, so 191 would truncate it — and a
 * truncated JSON document does not degrade, it stops parsing, which would silently turn every line
 * of that bundle back into a loose line. `TEXT` has no useful upper bound for this content and is
 * not indexed, which is correct: nothing queries this column, it is read off a row the basket has
 * already selected.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RESIDUAL, STATED. The column's real-engine structure is UNVERIFIED.
 *
 * `App\Support\Database\OrderFulfilmentStageSchema` carries a verbatim `SHOW CREATE TABLE` from a
 * real MariaDB because `CLAUDE.md` records that *the migrations are not the schema*. That is the
 * right instrument for a new TABLE and it is not the right one here, for the reason the snapshot
 * migration gives: `carts` is a LIVE production table and a measured-structure guard would compare
 * the whole table and fail on any production drift that has nothing to do with this column — a
 * guard that cries wolf and then gets suppressed. The check below is scoped to the ONE column this
 * file owns and says so. Nothing in the application depends on the column's type beyond "it holds
 * a JSON document of a few hundred characters, or it is absent".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('carts')) {
            /*
             * NOT an error. `carts` is created by 2024_01_18_103138_create_carts_table, which runs
             * long before this; a tree where it is missing is mid-rebuild, and throwing here would
             * turn that into a failed migration run rather than letting the earlier file do its
             * job. Nothing reads the column until it exists.
             */
            return;
        }

        if (Schema::hasColumn('carts', CartBundleSelection::COLUMN)) {
            $this->assertCompatible();

            return;
        }

        Schema::table('carts', function (Blueprint $table) {
            /*
             * `after('price')` is deliberately NOT used, unlike the snapshot column's.
             * `product_name_snapshot` was placed after `price` and this file cannot know whether
             * that migration has run in the environment it lands in -- a column ordering that
             * depends on another optional migration is a disagreement waiting to happen, and
             * nothing reads a column by position. Appended, which is always legal.
             */
            $table->text(CartBundleSelection::COLUMN)->nullable();
        });

        CartBundleSelection::forget();
    }

    /**
     * A DOCUMENTED NO-OP.
     *
     * Dropping the column would destroy the grouping of every bundle in every live basket, and that
     * grouping is unreconstructable: the member lines are ordinary `carts` rows and the group token
     * exists nowhere else. The shopper's basket would keep every item and lose every statement
     * about what those items were FOR — so the bundle could not be shown, removed as a unit, or
     * re-validated, which is the entire feature.
     *
     * That is the exact failure two GATE F drafts produced — a rollback that destroyed 45
     * `cost_price` values because the column *existed*.
     *
     * A deployment that needs the column gone removes it deliberately, with the owner's decision in
     * hand, not through `migrate:rollback`. The application works with it absent either way.
     */
    public function down(): void
    {
        // Intentionally empty. See the docblock above.
    }

    /**
     * THE COLUMN THAT IS ALREADY THERE IS THE ONE THIS FILE WOULD HAVE CREATED — or this throws
     * naming the disagreement.
     *
     * Scoped to this one column on purpose (see the file docblock): the question is never "is
     * `carts` the table this repository builds", which would fail on unrelated production drift.
     *
     * `Schema::getColumns()` rather than a raw `SHOW CREATE TABLE`, because this has to answer on
     * SQLite as well, where the suite runs. Two properties are checked and they are the only two
     * anything depends on: it must be NULLABLE (every basket row written before this column existed
     * reads NULL and must take the "ordinary line" path), and it must hold more than a couple of
     * hundred characters. A `VARCHAR` of 512 or more is ACCEPTED — refusing an environment that is
     * functionally correct would be a guard that cries wolf.
     */
    private function assertCompatible(): void
    {
        $found = null;

        foreach (Schema::getColumns('carts') as $column) {
            if (($column['name'] ?? null) === CartBundleSelection::COLUMN) {
                $found = $column;
                break;
            }
        }

        if ($found === null) {
            // hasColumn() said yes and getColumns() does not list it. Nothing sane produces this,
            // so it is reported rather than swallowed.
            throw new RuntimeException(
                'carts.' . CartBundleSelection::COLUMN . ' is reported by hasColumn() but is not in '
                . 'getColumns(). The schema reader and the schema disagree; nothing was changed.'
            );
        }

        $disagreements = [];

        if (($found['nullable'] ?? null) === false) {
            $disagreements[] = 'it is NOT NULL, so every basket row written before this column '
                . 'existed would have had to carry a bundle document nobody recorded';
        }

        $type = strtolower((string) ($found['type'] ?? ''));

        if (preg_match('~^(var)?char\((\d+)\)~', $type, $m) === 1 && (int) $m[2] < 512) {
            $disagreements[] = 'it is ' . $type . ', too short for a selection document of a '
                . 'many-member flexible bundle — and a truncated JSON document does not degrade, '
                . 'it stops parsing, which would silently turn every line of that bundle back '
                . 'into a loose line';
        }

        if ($disagreements !== []) {
            throw new RuntimeException(
                'carts.' . CartBundleSelection::COLUMN . ' already exists and is not the column '
                . 'this migration creates: ' . implode('; ', $disagreements)
                . '. Nothing was changed. Reconcile it deliberately — this migration will not '
                . 'alter a column it did not create, because a live basket\'s bundle grouping '
                . 'cannot be reconstructed.'
            );
        }
    }
};
