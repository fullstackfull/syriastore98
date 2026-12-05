<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `INV-008` — SPLIT FULFILMENT AND PARTIAL SHIPMENTS. THE OPEN DECISION IS `H4`.
 *
 * READ THIS FIRST, BECAUSE THE TITLE USED TO SAY "PREPARED, NOT APPLIED" AND THAT IS NOW HALF
 * WRONG: the shipment RECORD was built on 2026-12-05 as `order_shipments` /
 * `order_shipment_lines`. What is still prepared-and-not-applied is `stock_movements.warehouse_id`,
 * and what is still open is `H4` itself. This file asserts the CURRENT state, including that the
 * superseded draft is marked as such — see
 * `test_the_readme_records_that_the_shipment_entity_was_superseded()`.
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
     * The two tables DRAFT 0001 would create, and the column the second draft would add.
     *
     * NOT THE NAMES THE SHIPMENT ENTITY WAS EVENTUALLY BUILT UNDER, and the distinction is the
     * whole subject of `test_the_readme_records_that_the_shipment_entity_was_superseded()`: the
     * record of what left the building now exists as `order_shipments` / `order_shipment_lines`,
     * built on 2026-12-05 to a different shape. These two names are therefore the names of
     * something that must NEVER come to exist -- a second shipment entity alongside the real one --
     * which is a sharper claim than "not yet created", not a weaker one.
     */
    private const TABLES = ['shipments', 'shipment_lines'];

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

        $this->assertCount(2, $drafts,
            'premise: the two drafts are there, so neither assertion above passes vacuously. '
            . 'INV-008 needs both -- the shipment entity AND the warehouse on a stock movement -- '
            . 'and a directory holding one of them would be a half-prepared row reported as whole.');
    }

    // =============================================================================================
    //  2. NOTHING HAS COME TO DEPEND ON IT
    // =============================================================================================

    /**
     * THE TABLES AND THE COLUMN ARE ABSENT FROM THE SUITE'S SCHEMA, which is the schema `migrate`
     * builds from the real migration directory. So this is not a claim about a draft; it is a
     * measurement that the forward step has NOT been taken.
     */
    public function test_neither_table_nor_the_column_exists_today(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table),
                "`{$table}` exists, so the INV-008 migration has run somewhere and this row is no "
                . 'longer prepared-not-executed');
        }

        $this->assertTrue(Schema::hasTable('stock_movements'),
            'premise: the table the second draft would alter is really there, so the absence '
            . 'asserted next is the absence of the COLUMN and not of the table');

        $this->assertFalse(Schema::hasColumn('stock_movements', 'warehouse_id'),
            '`stock_movements.warehouse_id` exists, so the second draft has been applied');
    }

    /**
     * AND NO FIRST-PARTY CODE READS THEM. A reader written ahead of the migration would answer
     * against a missing table in production and in no test — and, worse here, it would settle in
     * code the question `H4` leaves open.
     *
     * `app/` ONLY, deliberately: `packages/workdo/` is vendored and must not be edited, and this
     * file's claim is about what THIS repository's own code depends on.
     */
    public function test_no_first_party_code_reads_the_unbuilt_tables(): void
    {
        $dependencies = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = str_replace(base_path() . '/', '', $file);

            /*
             * COMMENT-STRIPPED, and this file would have been the eighth instance of the trap
             * CLAUDE.md records if it were not. The hazard is specific here rather than
             * theoretical: `INV-008` is a row people WRITE ABOUT -- `WarehouseStockSourcingTest`'s
             * own prose already explains that a restock cannot return units to the warehouse they
             * came from -- so the first `app/` docblock to mention a `'shipments'` table while
             * explaining that there is none would turn this census red against correct code.
             */
            $source = $this->sourceWithoutComments($relative);

            foreach (self::TABLES as $table) {
                foreach ($this->unsafeOccurrencesOf($table, $source) as $snippet) {
                    $dependencies[] = $relative . ' -> ' . $table . '   at: ' . $snippet;
                }
            }
        }

        $this->assertSame([], $dependencies,
            "These sites depend on a table INV-008 has not created:\n  "
            . implode("\n  ", $dependencies)
            . "\n\nA reader written ahead of the migration answers against a missing table in "
            . 'production, and choosing who reads what IS the decision `H4` asks.');
    }

    /**
     * AND THE NAME IS NOT HIDDEN IN A CONSTANT, which is the hole the assertion above cannot see.
     *
     * NOT HYPOTHETICAL -- IT IS HOW THE REAL SERVICE IS WRITTEN. `App\Services\OrderShipments`
     * names its tables `DB::table(self::TABLE)` with `const TABLE = 'order_shipments'`, so a
     * literal-position census over query sites would find NOTHING in the one file that does all the
     * querying. A reader of an unbuilt table written in that same house style would have been
     * invisible to this census in its entire original form.
     */
    public function test_no_constant_in_first_party_code_holds_an_unbuilt_table_name(): void
    {
        $holders = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = str_replace(base_path() . '/', '', $file);
            $source = $this->sourceWithoutComments($relative);

            preg_match_all(
                '/\b(?:const\s+[A-Za-z_][A-Za-z0-9_]*|\$table)\s*=\s*([\'"])([a-z0-9_]+)\1/',
                $source,
                $matches,
                PREG_SET_ORDER
            );

            foreach ($matches as $match) {
                if (in_array($match[2], self::TABLES, true)) {
                    $holders[] = $relative . ' -> ' . $match[2];
                }
            }
        }

        $this->assertSame([], $holders,
            "These declarations name an unbuilt table, which a query-position census cannot see:\n  "
            . implode("\n  ", $holders));
    }

    /**
     * THE RECOGNISER IS PROVED IN BOTH DIRECTIONS ON A FIXTURE, and it is here because the first
     * version of this census was WRONG IN BOTH OF THEM.
     *
     * It asked whether the quoted name appears anywhere in the file, and on 2026-12-05 it reported
     * three dependencies where there are none: `ShipmentPayload`'s `'shipments'` and
     * `'shipment_lines'` are JSON RESPONSE KEYS on the order read, and `OrderShipmentController`'s
     * is a `$request->input('shipment_lines')` FIELD NAME. All three are about the entity that WAS
     * built (`order_shipments`), none of them touches the unbuilt one, and the census had no way to
     * tell a payload key from a table.
     *
     * SO THE SAFE SET IS ENUMERATED AND NOT THE DANGEROUS ONE, which is CLAUDE.md §3's rule after a
     * concatenation census keyed on dangerous spellings reported one dynamic raw-SQL site where
     * there were fifteen. An occurrence is safe only in one of the shapes below; anything else --
     * including a shape nobody has thought of -- is a dependency by default, so the failure
     * direction is a false RED that a human reads, never a silent miss.
     */
    public function test_the_recogniser_tells_a_payload_key_from_a_table_read(): void
    {
        $safe = [
            "an array key" => "return ['shipments' => \$parcels];",
            "a second array key" => "return ['shipment_lines' => array_values(\$lines)];",
            "a request field" => "foreach ((array) \$request->input('shipment_lines', []) as \$k => \$v) {",
            "an array index" => "\$rows = \$answer['shipments'] ?? [];",
            "a translation key" => "\$label = __('shipments');",
            "a key with no space before the arrow" => "return ['shipments'=> 1];",
        ];

        foreach ($safe as $what => $line) {
            foreach (self::TABLES as $table) {
                $this->assertSame([], $this->unsafeOccurrencesOf($table, $line),
                    "the recogniser counts {$what} as a dependency on `{$table}`, which is how it "
                    . 'reported three false readings on 2026-12-05: ' . $line);
            }
        }

        $dangerous = [
            'a builder read' => "\$rows = DB::table('shipments')->get();",
            'a join' => "->join('shipment_lines', 'l.shipment_id', '=', 's.id')",
            'a from' => "->from('shipments')",
            'a schema check' => "if (Schema::hasTable('shipments')) {",
            'a model table property' => "protected \$table = 'shipments';",
            'a raw statement' => "DB::statement('delete from shipments where id = 1');",
            'an insert' => "DB::table('shipment_lines')->insert(\$rows);",
        ];

        foreach ($dangerous as $what => $line) {
            $found = [];

            foreach (self::TABLES as $table) {
                $found = array_merge($found, $this->unsafeOccurrencesOf($table, $line));
            }

            $this->assertNotEmpty($found,
                "the recogniser does NOT see {$what} as a dependency, so a real reader of an "
                . 'unbuilt table would pass this census: ' . $line);
        }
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
     * AND IT DOES NOT ANSWER IT. The failure mode is a document drifting from "here is the
     * question" to "here is what we are doing", which would be an engineering report standing in
     * for an owner decision -- forbidden by `CLAUDE.md` §4.1 in those words.
     */
    public function test_the_readme_does_not_resolve_the_decision_itself(): void
    {
        $readme = (string) file_get_contents(base_path(self::PENDING . '/README.md'));

        foreach ([
            'the owner approved',
            'the owner decided',
            'owner decision: derive',
            'we have decided',
            'DECISION: ',
        ] as $claim) {
            $this->assertStringNotContainsStringIgnoringCase($claim, $readme,
                "the README claims the decision has been made (`{$claim}`). `H4` is open; a "
                . 'prepared migration may not represent itself as an authorised one, and an '
                . 'engineering report is not an owner decision.');
        }

        $this->assertStringNotContainsStringIgnoringCase('migration has been applied', $readme);
        $this->assertStringNotContainsStringIgnoringCase('migration was executed', $readme);
    }

    /**
     * AND IT RECORDS THAT HALF OF IT HAS BEEN SUPERSEDED.
     *
     * THE STATE THIS FILE ORIGINALLY ASSERTED IS NO LONGER THE STATE OF THE REPOSITORY, and nothing
     * said so for most of a day. On 2026-12-05 the shipment RECORD was built -- `order_shipments`
     * and `order_shipment_lines`, real migrations, a schema class, a single writer and an over-ship
     * bound -- while this directory went on presenting its own `shipments` draft as "what `INV-008`
     * needs and nothing more". Two things followed, and the second is why this test exists rather
     * than a documentation edit:
     *
     *   1. The census above reported three false dependencies, because the built entity's JSON
     *      response keys are spelled `'shipments'` and `'shipment_lines'`.
     *   2. PROMOTING DRAFT 0001 WOULD NOW CREATE A SECOND SHIPMENT ENTITY. `migrate` would build a
     *      `shipments` table beside `order_shipments`, additively and silently, and nothing would
     *      read it. The pending directory's own guards are all about a draft running by ACCIDENT;
     *      none of them covers a draft running ON PURPOSE after it has stopped being wanted.
     *
     * So the warning is asserted, not merely written. `H4` is untouched by this: what was built is
     * the record, and whether `orders.delivered_status` becomes derived from it is still the
     * owner's question -- the rows above and below this one assert that the README keeps posing it
     * and does not answer it.
     */
    public function test_the_readme_records_that_the_shipment_entity_was_superseded(): void
    {
        foreach (['order_shipments', 'order_shipment_lines'] as $built) {
            $this->assertTrue(Schema::hasTable($built),
                "premise: `{$built}` is in the suite's schema. If the shipment record has been "
                . 'withdrawn, draft 0001 is wanted again and this whole test should go -- but the '
                . 'README must then stop calling it superseded, so the two cannot drift apart.');
        }

        $readme = (string) file_get_contents(base_path(self::PENDING . '/README.md'));

        $this->assertStringContainsString('SUPERSEDED', $readme,
            'the README does not record that draft 0001 has been superseded, so a reader who opens '
            . 'this directory meets a draft that looks wanted and is not');

        $this->assertStringContainsString('DO NOT PROMOTE', $readme,
            'the README does not say plainly that draft 0001 must not be promoted');

        $this->assertStringContainsString('order_shipments', $readme,
            'the README does not name what superseded the draft, so a reader cannot check the '
            . 'claim -- which is the stale-citation failure this project treats as worse than a '
            . 'wrong one');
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

    /**
     * EVERY OCCURRENCE OF A QUOTED TABLE NAME THAT IS NOT ONE OF THE SAFE SHAPES.
     *
     * The safe shapes, each measured against a real site in this repository rather than imagined:
     *
     *   `'x' =>`        an array key -- `ShipmentPayload`'s response keys
     *   `['x']`         an array index -- reading a key back out
     *   `input('x'`     a request field name -- `OrderShipmentController`'s posted lines
     *   `__('x')`       a translation key
     *
     * Returned as SNIPPETS and not as a boolean, because the file name alone sent a reader of the
     * 2026-12-05 red to three sites that were all fine and told them nothing about which position
     * had been counted.
     *
     * @return list<string>
     */
    private function unsafeOccurrencesOf(string $table, string $source): array
    {
        $unsafe = [];

        foreach (["'", '"'] as $quote) {
            $needle = $quote . $table . $quote;
            $at = 0;

            while (($at = strpos($source, $needle, $at)) !== false) {
                $before = substr($source, max(0, $at - 24), min(24, $at));
                $after = substr($source, $at + strlen($needle), 8);

                $isArrayKey = (bool) preg_match('/^\s*=>/', $after);
                $isArrayIndex = (bool) preg_match('/\[\s*$/', $before)
                    && (bool) preg_match('/^\s*\]/', $after);
                $isRequestField = (bool) preg_match('/(?:input|query|post|has|filled|get)\(\s*$/', $before);
                $isTranslationKey = (bool) preg_match('/(?:__|trans|trans_choice)\(\s*$/', $before);

                if (! $isArrayKey && ! $isArrayIndex && ! $isRequestField && ! $isTranslationKey) {
                    $unsafe[] = trim(preg_replace('/\s+/', ' ',
                        substr($source, max(0, $at - 24), 24 + strlen($needle) + 8)
                    ) ?? '');
                }

                $at += strlen($needle);
            }
        }

        /*
         * AND THE NAME INSIDE A LONGER STRING, which the quoted search above cannot reach and which
         * THIS FILE'S OWN FIXTURE CAUGHT: in `DB::statement('delete from shipments where id = 1')`
         * the table is not quoted on its own, so `'shipments'` never appears and the whole raw-SQL
         * class was invisible. That is the fixture earning its place -- the gap was in the
         * recogniser I had just written to replace a recogniser with the opposite gap.
         *
         * A DANGEROUS-SPELLING LIST IS ACCEPTABLE HERE AND NOWHERE ELSE IN THIS METHOD, because SQL
         * grammar bounds it: a table reference in SQL follows `from`, `join`, `into`, `update` or
         * `table`, and there is no sixth position for one to hide in.
         */
        if (preg_match_all(
            '/\b(?:from|join|into|update|table)\s+`?' . preg_quote($table, '/') . '`?\b/i',
            $source,
            $sql,
            PREG_OFFSET_CAPTURE
        )) {
            foreach ($sql[0] as $hit) {
                $unsafe[] = trim(preg_replace('/\s+/', ' ',
                    substr($source, max(0, (int) $hit[1] - 12), 12 + strlen((string) $hit[0]) + 12)
                ) ?? '');
            }
        }

        return $unsafe;
    }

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
