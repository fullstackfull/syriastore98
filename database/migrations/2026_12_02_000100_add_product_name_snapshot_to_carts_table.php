<?php

use App\Support\Commerce\CartProductSnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OWNER DECISION `J8` (`P04-P1-06`, `GAP-288`) — `carts.product_name_snapshot`.
 * =================================================================================================
 *
 * The ruling, verbatim: *"Authorize an appropriate cart product-name snapshot where necessary to
 * identify delisted products. Preserve tenant isolation and authoritative checkout validation.
 * A snapshot is not permission to purchase an unavailable product."*
 *
 * `GAP-288` is the row this closes, and it is explicit that the blocker was a schema one:
 *
 * > *"**OWNER.** Decide whether `carts` should carry a denormalised product name, or the basket a
 * > snapshot, so a delisted product can be named. A new column on a live table is a persistent
 * > migration, which `CLAUDE.md` §2 reserves."*
 *
 * -------------------------------------------------------------------------------------------------
 * SCOPE: DEVELOPMENT AND TEST ONLY. PRODUCTION EXECUTION IS NOT AUTHORISED.
 *
 * This is the same posture `ORD-008`'s promotion carries, and the application is built for it:
 * `App\Support\Commerce\CartProductSnapshot::available()` asks the LIVE schema and every writer and
 * reader checks it first, so with this migration unrun the basket behaves exactly as it did before
 * — the nameless message `GAP-281` shipped.
 * `CartDelistedProductSnapshotTest::test_everything_still_works_with_the_column_absent` drops the
 * column and drives both arms to prove that, rather than asserting it here.
 *
 * -------------------------------------------------------------------------------------------------
 * `up()` DOES NOT TRUST `hasColumn()`, AND `down()` IS A DOCUMENTED NO-OP.
 *
 * Both rules come from GATE F's measured experience, which CLAUDE.md records:
 *
 *   * *"Each migration calls `GateFSchemaGuard::assertCompatible()` rather than trusting
 *     `hasTable()` and **throws** naming every disagreement"* — a blind early return records the
 *     migration as Ran against a structure nobody verified. So if the column is already present,
 *     this checks that it is the column this file would have created and throws naming the
 *     disagreement otherwise.
 *   * *"every `down()` is a documented no-op — two drafts dropped a column *because* it existed and
 *     a rollback destroyed 45 `cost_price` values."* A rollback here would destroy every stored
 *     snapshot, and nothing can reconstruct them: the whole point of the column is that it outlives
 *     the product row it was copied from. So `down()` drops nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STRUCTURE, AND WHY NOT A MEASUREMENT.
 *
 * `App\Support\Database\OrderFulfilmentStageSchema` carries a verbatim `SHOW CREATE TABLE` from a
 * real MariaDB, because CLAUDE.md records that *the migrations are not the schema*. That is the
 * right instrument for a new TABLE. It is not available here and is not the right instrument
 * anyway:
 *
 *   * **Not available:** re-measured in this container on 2026-12-02 — no `mysqld`, `mariadbd`,
 *     `mysql` or `mysqladmin` on `PATH` or in `/usr/sbin`, no `/var/lib/mysql`. So no real-engine
 *     structure could be measured for this column, and this file does not pretend one was.
 *   * **Not the right instrument:** `carts` is a LIVE production table with 11 columns of its own.
 *     A measured-structure guard would compare the whole table and fail on any production drift
 *     that has nothing to do with this column — a guard that cries wolf and then gets suppressed.
 *     So the check below is scoped to the ONE column this file owns, and says so.
 *
 * The residual is therefore explicit: the column's real-engine structure is unverified, and a
 * MySQL harness for it belongs with the next real engine. Nothing in the application depends on the
 * column's type beyond "it holds a string of at least 191 characters or it is absent".
 */
return new class extends Migration
{
    /**
     * `VARCHAR(191)` — the length this project's utf8mb4 indexes are built for, and the bound
     * {@see CartProductSnapshot::MAX_LENGTH} cuts to. NULLABLE with no default, so every existing
     * row reads NULL and takes the nameless fallback; a non-null default would claim a name for
     * baskets written before this column existed.
     */
    private const LENGTH = 191;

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

        if (Schema::hasColumn('carts', CartProductSnapshot::COLUMN)) {
            $this->assertCompatible();

            return;
        }

        Schema::table('carts', function (Blueprint $table) {
            $table->string(CartProductSnapshot::COLUMN, self::LENGTH)
                ->nullable()
                ->after('price');
        });

        CartProductSnapshot::forget();
    }

    /**
     * A DOCUMENTED NO-OP.
     *
     * Dropping the column would destroy every stored snapshot, and a snapshot is unreconstructable
     * by construction: it is a copy of a name that may no longer exist anywhere else. That is the
     * exact failure two GATE F drafts produced — a rollback that destroyed 45 `cost_price` values
     * because the column *existed*.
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
     * `Schema::getColumns()` is used rather than a raw `SHOW CREATE TABLE` because this has to
     * answer on SQLite as well, where the suite runs — and the only two properties anything
     * depends on are nullability and a length of at least 191, both of which it reports portably.
     * A `TEXT` column is ACCEPTED: it holds more than 191 characters, which is the only requirement,
     * and refusing it would break an environment that is functionally correct.
     */
    private function assertCompatible(): void
    {
        $found = null;

        foreach (Schema::getColumns('carts') as $column) {
            if (($column['name'] ?? null) === CartProductSnapshot::COLUMN) {
                $found = $column;
                break;
            }
        }

        if ($found === null) {
            // hasColumn() said yes and getColumns() does not list it. Nothing sane produces this,
            // so it is reported rather than swallowed.
            throw new RuntimeException(
                'carts.' . CartProductSnapshot::COLUMN . ' is reported by hasColumn() but is not in '
                . 'getColumns(). The schema reader and the schema disagree; nothing was changed.'
            );
        }

        $disagreements = [];

        if (($found['nullable'] ?? null) === false) {
            $disagreements[] = 'it is NOT NULL, so every basket row written before this column '
                . 'existed would have had to be given a name nobody recorded';
        }

        $type = strtolower((string) ($found['type'] ?? ''));

        if (preg_match('~^(var)?char\((\d+)\)~', $type, $m) === 1 && (int) $m[2] < self::LENGTH) {
            $disagreements[] = 'it is ' . $type . ', shorter than the ' . self::LENGTH
                . ' characters CartProductSnapshot::MAX_LENGTH cuts to, so a long product name '
                . 'would be truncated by the ENGINE — silently, or with an error, depending on '
                . 'the server\'s strict mode';
        }

        if ($disagreements !== []) {
            throw new RuntimeException(
                'carts.' . CartProductSnapshot::COLUMN . ' already exists and is not the column '
                . 'this migration creates: ' . implode('; ', $disagreements)
                . '. Nothing was changed. Reconcile it deliberately — this migration will not '
                . 'alter a column it did not create, because a basket name cannot be reconstructed.'
            );
        }
    }
};
