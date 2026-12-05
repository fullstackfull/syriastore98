<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `INV-008` — SPLIT FULFILMENT AND PARTIAL SHIPMENTS: PREPARED, NOT APPLIED. THE DECISION IS `H4`.
 * =================================================================================================
 *
 * THE REQUIREMENT, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-B «المخزون والمستودعات»:
 *
 *     «توزيع التنفيذ على عدة مستودعات وشحنات جزئية.»
 *     SPLIT FULFILMENT ACROSS SEVERAL WAREHOUSES, AND PARTIAL SHIPMENTS.
 *
 * MY BRIEF'S INSTRUCTION FOR THIS ROW, verbatim: *"`INV-008` needs a `shipments` entity and changes
 * what `orders.delivered_status` means — that is owner decision `H4`, so **prepare and test, do not
 * execute, and name the decision**."* This file is the "and test" half: it asserts that what was
 * prepared is BOTH complete enough to execute and incapable of executing by accident, and that the
 * document beside it names the question rather than answering it.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY A TEST AT ALL FOR SOMETHING THAT DELIBERATELY DOES NOTHING
 * -------------------------------------------------------------------------------------------------
 *
 * Three ways a prepared migration goes wrong silently, each measured in this repository:
 *
 *   1. IT RUNS. A draft that matches Laravel's `glob($path . '/*_*.php')` is discovered and
 *      executed by `migrate` like any other. GATE F records what that costs: a provisional
 *      definition with a guessed column type creates the table, and the later CORRECT migration
 *      no-ops behind its own `hasTable()` guard, freezing the guess in place permanently and
 *      invisibly. Two independent properties keep that from happening and BOTH are asserted,
 *      because one is a convention and the other is mechanical.
 *
 *   2. SOMETHING COMES TO DEPEND ON IT. A reader written "ready for when the migration lands"
 *      answers against a table that is not there — in production, not in the suite. So this file
 *      asserts that no first-party code reads either table, which is also what keeps the decision
 *      the owner's: writing a reader now would choose, in code, the answer the document says is
 *      open.
 *
 *   3. THE DOCUMENT QUIETLY ANSWERS THE QUESTION. `CLAUDE.md` §4.1: *"every deferral grounded in an
 *      actual owner decision; an engineering report deferring something is not one"*. A README that
 *      drifted into *"we decided to record shipments alongside"* would be an engineering report
 *      standing in for an owner decision, and nothing else in the tree would notice.
 */
class Inv008ShipmentEntityIsPreparedTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const PENDING = 'database/migrations/_inv008_pending';

    /**
     * THE REMAINING PENDING ARTEFACT: one column on one table.
     *
     * THIS WAS `['shipments', 'shipment_lines']` UNTIL 2026-12-05 AND BOTH HALVES OF THAT WERE
     * WRONG BY THEN -- the first because the work landed, the second because the detector could
     * not tell a table from an array key. Both are recorded here because each cost something.
     *
     * (a) THE WORK LANDED. The owner's instruction of 2026-12-05 settles the shipment half of
     *     `H4` in its own words -- *"`INV-008` (proper recorded shipments with an independent
     *     shipment data model, dev/test migrations authorized, no parallel order engine, no
     *     production migration)"* -- and `claude/m-e-ship` delivered it at `5150473fd` as
     *     `order_shipments` and `order_shipment_lines`. So this file's own premise test was
     *     asserting that a shipment entity does not exist while two migrations created one, and
     *     passing, because the delivered tables are named differently from the draft's.
     *
     * (b) THE CENSUS REPORTED THREE READERS WHERE THERE ARE ZERO, which is the census hazard
     *     `CLAUDE.md` §3 records arriving on a money-adjacent row. It keyed on the quoted string
     *     `'shipments'` anywhere in `app/`, and the three hits it found were an API RESPONSE KEY
     *     and a REQUEST INPUT KEY:
     *
     *         app/Support/Api/ShipmentPayload.php         'shipments' => array_values(...)
     *         app/Support/Api/ShipmentPayload.php         'shipment_lines' => array_values(...)
     *         app/Http/Controllers/OrderShipmentController 'shipment_lines' in $request->input(...)
     *
     *     None of them is a table name; the delivered tables are `order_shipments` and
     *     `order_shipment_lines`, which the detector does NOT match (the opening quote sits before
     *     `order`). So a gate whose whole purpose was "nothing depends on an unbuilt table"
     *     reported a dependency on a table that exists, by a spelling that is not a table at all,
     *     and sat red in the REQUIRED Feature gate. Fixed by naming the artefact and the table
     *     together below rather than hunting a bare word.
     *
     * The shipment drafts are deleted, not kept beside the real migrations: GATE F records what
     * happens when a provisional definition creates the table and the correct migration then
     * no-ops behind its own `hasTable()` guard.
     */
    private const PENDING_TABLE = 'stock_movements';

    private const PENDING_COLUMN = 'warehouse_id';

    /** The tables the DELIVERED shipment record really uses, asserted as a premise below. */
    private const DELIVERED_TABLES = ['order_shipments', 'order_shipment_lines'];

    /**
     * THE ONE FIRST-PARTY FILE THAT ADDRESSES THE PENDING TABLE, measured 2026-12-05 and asserted
     * to still be the only one. It is the safe set the census below enumerates.
     */
    private const TABLE_OWNER = 'app/Services/StockMovement.php';

    // =============================================================================================
    //  1. IT CANNOT RUN BY ACCIDENT
    // =============================================================================================

    /**
     * PROPERTY 1 — LARAVEL'S OWN LOOKUP DOES NOT REACH IT. The framework discovers migrations with
     * a NON-RECURSIVE glob over the registered paths, so a subdirectory is not a migration source.
     * Asserted against the real glob rather than against prose about it.
     */
    public function test_the_drafts_are_not_discoverable_by_laravels_migration_glob(): void
    {
        $discovered = glob(base_path('database/migrations/*_*.php')) ?: [];

        $this->assertNotEmpty($discovered,
            'premise: the glob finds the real migrations, so an empty result below would not be '
            . 'this property holding -- it would be the instrument measuring nothing');

        foreach ($discovered as $file) {
            $this->assertStringNotContainsString('_inv008_pending', $file,
                'an INV-008 draft is discoverable by Laravel\'s migration glob, so `migrate` would '
                . 'create a `shipments` table nobody authorised and the decision `H4` asks would '
                . 'have been made by a file');
        }
    }

    /**
     * PROPERTY 2 — THE EXTENSION. Independent of property 1 on purpose: it still holds if somebody
     * later registers this directory as a migration path, which is exactly the change that would
     * silently un-hold property 1.
     */
    public function test_no_draft_is_named_so_that_it_could_ever_match_the_glob(): void
    {
        $runnable = glob(base_path(self::PENDING . '/*.php')) ?: [];

        $this->assertSame([], array_map('basename', $runnable),
            'an INV-008 draft is named *.php. Drafts must be *.php.draft so they cannot match the '
            . '`*_*.php` migration glob even if this directory is registered as a migration path.');

        $drafts = glob(base_path(self::PENDING . '/*.php.draft')) ?: [];

        $this->assertCount(1, $drafts,
            'premise: the one remaining draft is there, so neither assertion above passes '
            . 'vacuously. THIS EXPECTED **TWO** UNTIL 2026-12-05, when the shipment half of '
            . 'INV-008 was delivered -- the owner settled it as decision 8 and `claude/m-e-ship` '
            . 'landed `order_shipments` and `order_shipment_lines` at `5150473fd` -- and '
            . '`0001_draft_create_shipments_table.php.draft` was deleted rather than left beside '
            . 'the real migrations. A count of 2 here now means a superseded draft has come back; '
            . 'a count of 0 means the warehouse-attribution half has been lost.');
    }

    // =============================================================================================
    //  2. NOTHING HAS COME TO DEPEND ON IT
    // =============================================================================================

    /**
     * THE TABLES AND THE COLUMN ARE ABSENT FROM THE SUITE'S SCHEMA, which is the schema `migrate`
     * builds from the real migration directory. So this is not a claim about a draft; it is a
     * measurement that the forward step has NOT been taken.
     */
    public function test_the_shipment_record_is_built_and_only_the_column_is_still_pending(): void
    {
        /*
         * THE DELIVERED HALF, ASSERTED IN THE POSITIVE. This is what stops the file from
         * re-acquiring the defect it just lost: while its premise read "no shipment table
         * exists", the file could not notice that one did, and the owner's decision 8 and a
         * merged lane were both invisible to it. Now a regression in either direction speaks.
         */
        foreach (self::DELIVERED_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table),
                "`{$table}` is gone, so the shipment record the owner authorised (decision 8, "
                . '2026-12-05) and `claude/m-e-ship` delivered has been lost');
        }

        $this->assertTrue(Schema::hasTable(self::PENDING_TABLE),
            'premise: the table the remaining draft would alter is really there, so the absence '
            . 'asserted next is the absence of the COLUMN and not of the table');

        $this->assertFalse(Schema::hasColumn(self::PENDING_TABLE, self::PENDING_COLUMN),
            '`' . self::PENDING_TABLE . '.' . self::PENDING_COLUMN . '` exists, so the remaining '
            . 'draft has been applied and the question in the README has been answered by a file');
    }

    /**
     * AND NO FIRST-PARTY CODE READS THE PENDING COLUMN -- ESTABLISHED BY ENUMERATING THE ONE CLASS
     * THAT OWNS THE TABLE, NOT BY HUNTING A WORD ACROSS `app/`.
     *
     * TWO KEYS WERE TRIED BEFORE THIS ONE AND BOTH REPORTED VIOLATIONS THAT DO NOT EXIST, which is
     * why the instrument is shaped this way rather than the obvious way:
     *
     *   1. the bare word `'shipments'` -- three hits, all of them an API response key or a
     *      request input key (see `PENDING_COLUMN`'s note). ZERO were table reads.
     *   2. the PAIR, a file naming the table AND the column -- one hit,
     *      `app/Services/ProductStockService.php`, which names `warehouse_id` only for `INV-007`'s
     *      override evidence and for the warehouse PLAN's lines (`warehouse_inventories`), and
     *      composes its stock-movement rows through `App\Services\StockMovement` with
     *      `direction`, never a warehouse. ALSO ZERO.
     *
     * `CLAUDE.md` §3's rule is the one that works here: **enumerate the SAFE set.** Exactly one
     * file in `app/` addresses the `stock_movements` table, and it is asserted to be exactly one,
     * so the narrow check below cannot quietly stop covering the code -- a second writer appearing
     * reddens this test instead of slipping past it. That single owner is then asserted not to
     * name the column at all.
     *
     * Comment-stripped, which is not optional: `INV-008` is a row people write about, and this
     * class's own prose names both words in one paragraph.
     *
     * `app/` ONLY, deliberately: `packages/workdo/` is vendored and must not be edited, and this
     * file's claim is about what THIS repository's own code depends on.
     */
    public function test_no_first_party_code_reads_the_pending_column(): void
    {
        $addressers = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = str_replace(base_path() . '/', '', $file);
            $source = $this->sourceWithoutComments($relative);

            if (str_contains($source, "'" . self::PENDING_TABLE . "'")
                || str_contains($source, '"' . self::PENDING_TABLE . '"')) {
                $addressers[] = $relative;
            }
        }

        sort($addressers);

        $this->assertSame([self::TABLE_OWNER], $addressers,
            'the set of first-party files addressing the `' . self::PENDING_TABLE . '` table has '
            . "changed, so the narrow check below no longer covers the code that writes it:\n  "
            . implode("\n  ", $addressers)
            . "\n\nRe-read the new file before anything else: if it reads `"
            . self::PENDING_COLUMN . '`, that is the defect this row exists to prevent.');

        $owner = $this->sourceWithoutComments(self::TABLE_OWNER);

        $this->assertStringNotContainsString("'" . self::PENDING_COLUMN . "'", $owner,
            self::TABLE_OWNER . ' names `' . self::PENDING_COLUMN . '`, so the one class that '
            . 'composes a `' . self::PENDING_TABLE . '` row is reading or writing a column '
            . 'INV-008 has not created. It answers against a missing column in production, and '
            . 'choosing what a restock does with an unknown warehouse IS the question the README '
            . 'leaves to the owner.');
        $this->assertStringNotContainsString('"' . self::PENDING_COLUMN . '"', $owner,
            'the same, written with double quotes');
    }

    /**
     * AND THE CHECK ABOVE CAN STILL SEE SOMETHING -- the half that makes it an instrument rather
     * than a formality, measured against a fixture rather than argued.
     *
     * A check narrowed twice is one step from a check that matches nothing ever, and the whole
     * reason this file was red is that its predecessor had stopped measuring what it claimed. So
     * the owner's source is run past the same predicate with the column spliced in, and must be
     * caught.
     */
    public function test_the_pending_column_check_catches_a_reader_in_the_class_that_owns_the_table(): void
    {
        $owner = $this->sourceWithoutComments(self::TABLE_OWNER);

        $this->assertStringContainsString("'direction'", $owner,
            'premise: the owner class really does compose a stock-movement row by column name, so '
            . 'splicing a column into it below is a faithful mutation and not a nonsense one');

        $mutated = str_replace("'direction'", "'" . self::PENDING_COLUMN . "'", $owner);

        $this->assertStringContainsString("'" . self::PENDING_COLUMN . "'", $mutated,
            'the check above would not notice the one class that owns the table starting to name '
            . 'the pending column, so its silence means nothing');
    }

    // =============================================================================================
    //  3. THE GAP IS THE RECORD, NOT THE PLAN  (so the row is not reported wider than it is)
    // =============================================================================================

    /**
     * THE SPLIT ENGINE ALREADY EXISTS, and saying so is part of being honest about this row. The
     * half of `INV-008` that plans a split across warehouses is built and driven:
     * `WarehouseSelector::planFor()` answers which warehouse gives up how many units for one line
     * (a single source where one can cover it, else a greedy fill) and `ProductStockService`
     * applies it. What is missing is the RECORD of what it decided — which is the two drafts.
     *
     * Asserted so that a future reader cannot conclude from the pending directory that none of
     * `INV-008` exists, and cannot build a second copy of the selector.
     */
    public function test_the_warehouse_split_is_already_planned_and_applied(): void
    {
        $this->assertTrue(
            method_exists(\App\Support\Commerce\WarehouseSelector::class, 'planFor'),
            'the split planner is gone, so INV-008 lost a half it had'
        );

        $applier = (string) file_get_contents(base_path('app/Services/ProductStockService.php'));

        $this->assertStringContainsString('WarehouseInventory::', $applier,
            'nothing applies the plan any more, so a split is computed and discarded');
    }

    // =============================================================================================
    //  4. THE DOCUMENT NAMES THE DECISION RATHER THAN MAKING IT
    // =============================================================================================

    public function test_the_readme_names_the_owner_decision_and_poses_the_question(): void
    {
        $readme = (string) file_get_contents(base_path(self::PENDING . '/README.md'));

        $this->assertNotSame('', $readme, 'premise: there is a README to read');

        /*
         * THE TITLE, NOT ANYWHERE. Measured as a bite-test survivor: `assertStringContainsString`
         * over the whole file was satisfied by the id appearing in a LATER section (the one
         * recording that `H4` names two different questions), so deleting it from the heading
         * changed nothing the test could see. A reader opening this directory must meet the
         * decision in the first line; an id buried on page two is not "naming the decision".
         */
        $title = strtok($readme, "\n");

        $this->assertStringContainsString('H4', (string) $title,
            'the README\'s title does not name the decision id, so the row reads as '
            . 'engineering\'s to close');
        $this->assertStringContainsStringIgnoringCase('owner', (string) $title,
            'the title does not say whose decision it is');
        $this->assertStringContainsString('THE EXACT QUESTION', $readme,
            'the README does not pose the question in one sentence, which is what my brief asked '
            . 'for -- "name the decision" means state what is being asked, not cite a label');
        $this->assertStringContainsString('delivered_status', $readme,
            'the README does not say WHICH existing meaning changes, which is the whole reason '
            . 'this is the owner\'s and not engineering\'s');
    }

    /**
     * AND IT DOES NOT ANSWER THE QUESTION THAT IS STILL OPEN.
     *
     * THIS TEST BANNED THE PHRASE `the owner decided` ANYWHERE IN THE FILE, AND THAT BECAME WRONG
     * ON 2026-12-05, which is worth recording because it is the failure mode of a blanket ban. The
     * owner really did decide the shipment half -- decision 8 of the account-transfer instruction,
     * *"proper recorded shipments with an independent shipment data model, dev/test migrations
     * authorized, no parallel order engine, no production migration"* -- and `claude/m-e-ship`
     * delivered it. A README that records that decision is reporting a fact; the old assertion
     * would have refused it and pushed the document into pretending the question was still open,
     * which is the same dishonesty in the opposite direction.
     *
     * `CLAUDE.md` §4.1's rule is *"every deferral grounded in an actual owner decision; an
     * engineering report deferring something is not one"* -- and its converse holds too: an
     * engineering report may not INVENT one. So the ban is now scoped to the question that remains,
     * and the decision that was really made must be quoted and dated rather than paraphrased.
     */
    public function test_the_readme_records_the_real_decision_and_resolves_no_other(): void
    {
        $readme = (string) file_get_contents(base_path(self::PENDING . '/README.md'));

        /*
         * THE ONE DECISION IT MAY RECORD, HELD TO THE OWNER'S OWN WORDS AND A DATE. A paraphrase
         * is what an engineering report standing in for a decision looks like, so the test asks
         * for the quote.
         */
        $this->assertStringContainsString('2026-12-05', $readme,
            'the README records a decision without dating it, so a reader cannot tell an owner '
            . 'instruction from an engineering summary of one');
        $this->assertStringContainsString('dev/test migrations', $readme,
            'the README does not quote the owner\'s decision 8, so the authorisation it relies on '
            . 'is a paraphrase -- which CLAUDE.md §4.1 says is not an owner decision');
        $this->assertStringContainsString('no production migration', $readme,
            'the README drops the LIMIT the owner put on decision 8, which is the half that keeps '
            . 'the authorisation from reading wider than it is');

        /*
         * AND IT STILL POSES THE REMAINING ONE AS OPEN. Asserted positively as well as negatively:
         * a document can stop claiming a resolution by simply deleting the question.
         */
        $this->assertStringContainsString('not settled', $readme,
            'the README no longer says that the remaining question is unsettled, so the row reads '
            . 'as engineering\'s to close');
        $this->assertStringContainsString('No retrospective rewrite', $readme,
            'the README no longer rules out rewriting the `' . self::PENDING_TABLE . '` rows that '
            . 'already exist, which is the destructive half of the open question');

        /*
         * WHAT IT MAY NOT CLAIM: that the REMAINING draft is authorised or applied. Keyed on the
         * pending artefact rather than on the word "decision", so recording a real decision about
         * something else cannot trip it.
         */
        foreach ([
            self::PENDING_COLUMN . ' has been applied',
            self::PENDING_COLUMN . ' was applied',
            self::PENDING_COLUMN . ' is authorised',
            self::PENDING_COLUMN . ' is authorized',
            'the owner approved the column',
            'the owner decided the column',
            'the remaining draft is authorised',
            'the remaining draft is authorized',
            'migration has been applied',
            'migration was executed',
        ] as $claim) {
            $this->assertStringNotContainsStringIgnoringCase($claim, $readme,
                "the README claims the REMAINING half has been settled (`{$claim}`). It has not; "
                . 'a prepared migration may not represent itself as an authorised one, and an '
                . 'engineering report is not an owner decision.');
        }
    }

    // =============================================================================================
    //  5. EVERY `down()` IS A NO-OP, which is this repository's measured rule
    // =============================================================================================

    /**
     * Two GATE F drafts dropped a column *because* it existed, and a rollback destroyed 45
     * `cost_price` values. A `shipments` table that has been written to holds the only record of
     * what left the building, and `stock_movements.warehouse_id` the only record of which depot
     * gave up the units; dropping either is a data-destroying operation that belongs to whoever
     * authorised the forward step.
     */
    public function test_every_draft_rolls_back_to_nothing(): void
    {
        $drafts = glob(base_path(self::PENDING . '/*.php.draft')) ?: [];

        $this->assertNotEmpty($drafts, 'premise: there are drafts to read');

        foreach ($drafts as $draft) {
            $source = (string) file_get_contents($draft);
            $at = strpos($source, 'public function down()');

            $this->assertNotFalse($at, basename($draft) . ' declares no down(), so `migrate:rollback` '
                . 'would fail rather than do nothing -- state the no-op, do not omit the method');

            $body = substr($source, $at);

            foreach (['Schema::drop', 'dropIfExists', 'dropColumn', 'DB::statement', 'delete('] as $destructive) {
                $this->assertStringNotContainsString($destructive, $body,
                    basename($draft) . "'s down() calls `{$destructive}`. Every down() here is a "
                    . 'DOCUMENTED no-op: a rollback that drops a written table destroys the only '
                    . 'record of what shipped.');
            }
        }
    }

    /**
     * NO DRAFT TRUSTS A NAME. This is the GATE F lesson in one assertion: a migration that returns
     * early because `hasTable()`/`hasColumn()` answered true records itself as **Ran** against a
     * structure nobody checked -- so a wrong type, or a NOT NULL where NULL is the whole point,
     * becomes permanent and invisible. The promoted `ORD-008` migration replaced exactly such a
     * guard, and the script that proved it shows the pre-promotion revision ACCEPTING four
     * corrupted tables.
     *
     * The rule asserted is narrow and mechanical: a draft whose `up()` contains an existence check
     * must also contain a `throw` in `up()`. A draft with no existence check at all (`Schema::create`
     * throws by itself) is unaffected.
     */
    public function test_no_draft_records_itself_as_run_on_the_strength_of_a_name(): void
    {
        foreach (glob(base_path(self::PENDING . '/*.php.draft')) ?: [] as $draft) {
            $source = (string) file_get_contents($draft);

            $upAt = strpos($source, 'public function up()');
            $downAt = strpos($source, 'public function down()');

            $this->assertNotFalse($upAt, basename($draft) . ' declares no up()');

            $up = $downAt === false || $downAt < $upAt
                ? substr($source, (int) $upAt)
                : substr($source, (int) $upAt, $downAt - (int) $upAt);

            $checksExistence = str_contains($up, 'hasTable(') || str_contains($up, 'hasColumn(');

            if (! $checksExistence) {
                continue;
            }

            $this->assertStringContainsString('throw ', $up,
                basename($draft) . "'s up() returns early on an existence check and throws on "
                . 'nothing, so it would record itself as Ran against a structure it never read. '
                . 'Assert what the structure must be and throw naming the disagreement.');
        }
    }

    // =============================================================================================
    //  HELPERS
    // =============================================================================================

    /** @return list<string> */
    private function phpFilesUnder(string $root): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        $this->assertNotEmpty($files, 'premise: the census read some files');

        return $files;
    }
}
