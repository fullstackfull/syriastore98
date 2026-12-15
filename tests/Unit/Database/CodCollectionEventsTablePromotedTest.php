<?php

namespace Tests\Unit\Database;

use App\Support\Database\CodCollectionEventSchema;
use PHPUnit\Framework\TestCase;

/**
 * `P04-COD-01` / `GAP-1409` — THE COD COLLECTION-EVIDENCE TABLE IS PROMOTED, AND WHAT THAT TURNED ON.
 * =================================================================================================
 *
 * **INVERTED ON 2026-12-04. THIS FILE WAS `CodCollectionEventsStillAbsentTest` AND ASSERTED THE
 * OPPOSITE OF EVERY CLAIM BELOW.** It existed so that creating this table could not be a side
 * effect: *"Creating this table is a DELIBERATE decision with a settlement consequence, and it must
 * fail here first so that somebody reads this docblock before making it."* It did fail, the docblock
 * was read, and this is the decision it asked for:
 *
 *     "Development and test preparation of the COD collection-evidence table and surface is
 *      authorized. No production execution is authorized."   -- owner, 2026-12-04
 *
 * **PRODUCTION EXECUTION REMAINS UNAUTHORISED AND HAS NOT HAPPENED**, and no test can prove that
 * either way: what changed is this migration's standing in the DEVELOPMENT AND TEST sequence, which
 * is what the authorisation names.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THE OLD FILE SAID, AND WHICH PARTS OF IT WERE RIGHT
 * -------------------------------------------------------------------------------------------------
 *
 * It gave three reasons for the absence and they are worth keeping, because two of them are now
 * SATISFIED rather than overridden:
 *
 *   1. *"`CodCollectionService` guards on its own `TABLE` constant and logs `critical` when the table
 *      is missing, so no collection event can be recorded."* Still true, and now it is the
 *      fallback rather than the normal state. The guard stays —
 *      `test_both_services_still_gate_on_the_tables_existence()` below is unchanged, because an
 *      environment that has not run this migration must still refuse rather than raise a SQL error.
 *   2. *"`codMayBeSettled()` therefore returns false with no event."* Still true per ORDER. What
 *      changed is that an event can now EXIST, so the refusal became a thing a merchant can clear
 *      by recording the collection — which is the whole point. `GAP-1409` recorded the previous
 *      state in terms: *"deploying this candidate HOLDS the wallet credit on every cash-on-delivery
 *      order, and nothing in the deploy can release it."*
 *   3. *"the open Phase 01 item R2 — 17 COD orders recorded paid with no collection evidence, which
 *      CANNOT exist while this table does not."* **This is the one that needed care, and it is
 *      unharmed.** Those orders keep their status and acquire no invented event: the migration
 *      creates a table and back-fills nothing, so R2's population is now expressible and still
 *      measures exactly what it did — seventeen orders asserted paid with no evidence. Manufacturing
 *      evidence for them would be the retrospective financial adjustment the owner's standing
 *      instructions forbid. `GateFReconciliation` reads the table when it is there and says so.
 *
 * -------------------------------------------------------------------------------------------------
 *  AND THE DRAFT IS STILL PARKED, WHICH IS NOT A LEFTOVER
 * -------------------------------------------------------------------------------------------------
 *
 * The authorisation says *"Do not blindly promote the historical GATE F draft"*, and the migration
 * is not that draft: four of its decisions are resolved differently and the migration's header
 * names each. So the draft stays as the RECORD of what the definition looked like before the rules
 * that read it were written — the same reason the other eight stay — and
 * `test_the_draft_is_still_parked_as_the_record()` keeps it there.
 *
 * A PURE FILESYSTEM AND STATIC-SOURCE TEST: no application, no database, no connection. The
 * structural half, which needs a real engine, is
 * `tests/Support/Security/bin/verify-cod-collection-events-migration-on-mysql.php`; the behavioural
 * half is `Tests\Feature\Commerce\CodSettlementWorkflowTest`.
 */
class CodCollectionEventsTablePromotedTest extends TestCase
{
    use \Tests\Support\StripsSourceComments;

    private const TABLE = 'cod_collection_events';

    private const MIGRATION = 'database/migrations/2026_12_04_000100_create_cod_collection_events_table.php';

    private const DRAFT = 'database/migrations/_gate_f_pending/'
        . '0009_draft_create_cod_collection_events_table.php.draft';

    private function basePath(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array<int, string> */
    private function discoverableMigrationFiles(): array
    {
        $base = $this->basePath();

        $files = glob($base . '/database/migrations/*.php') ?: [];

        foreach (glob($base . '/packages/workdo/*/src/database/migrations/*.php') ?: [] as $packageFile) {
            $files[] = $packageFile;
        }

        return $files;
    }

    public function test_the_scan_is_not_vacuous(): void
    {
        $this->assertGreaterThan(
            100,
            count(glob($this->basePath() . '/database/migrations/*.php') ?: []),
            'The root migration glob found almost nothing, so the assertions below would pass while '
            . 'checking nothing at all.'
        );
        $this->assertGreaterThan(
            200,
            count($this->discoverableMigrationFiles()),
            'The combined migration scan found too few files to be the real tree.'
        );
    }

    /**
     * EXACTLY ONE DISCOVERABLE MIGRATION CREATES THE TABLE.
     *
     * **ONE, not "at least one"**, and the upper bound is the half that matters: Laravel's discovery
     * is a flat `glob`, so a second `Schema::create('cod_collection_events', ...)` anywhere in either
     * tree would run after this one and throw — or, if it were guarded on `hasTable()`, would record
     * itself as Ran against a structure nobody verified, which is the blind-early-return defect this
     * table's own migration exists to avoid.
     */
    public function test_exactly_one_discoverable_migration_creates_the_table(): void
    {
        $creators = [];

        $pattern = '/Schema::\s*(?:connection\s*\([^)]*\)\s*->\s*)?create(?:IfNotExists)?\s*\(\s*[\'"]'
            . preg_quote(self::TABLE, '/')
            . '[\'"]/i';

        foreach ($this->discoverableMigrationFiles() as $file) {
            if (preg_match($pattern, (string) file_get_contents($file))) {
                $creators[] = str_replace($this->basePath() . '/', '', $file);
            }
        }

        $this->assertSame(
            [self::MIGRATION],
            $creators,
            "`" . self::TABLE . "` is created by:\n  " . implode("\n  ", $creators)
            . "\n\nIt must be created by exactly one discoverable migration, and by THAT one. If the "
            . 'file was renamed, re-point this case. If a SECOND creator arrived, that is a defect: '
            . 'the later one either throws on an existing table or returns early on the NAME alone, '
            . 'recording itself as Ran against a structure nobody verified. If the creator is GONE, '
            . 'COD wallet credit is held on every cash-on-delivery order again with no in-product '
            . 'way to release it, which is GAP-1409 reappearing.'
        );
    }

    /**
     * THE MIGRATION VERIFIES ITS OWN RESULT, which is one step further than `hasTable()`.
     *
     * Two claims, both on the source because neither is observable without a MySQL server. The
     * early return must go through the guard rather than the name — a bare
     * `if (hasTable()) return;` records the migration as Ran against a structure nobody checked —
     * and the CREATE must be followed by the same guard, because `collected_at` is the first
     * `timestamp NOT NULL` column and a server with `explicit_defaults_for_timestamp` OFF promotes
     * exactly that column to `ON UPDATE CURRENT_TIMESTAMP`, so any later UPDATE of the row would
     * rewrite the time the cash changed hands.
     */
    public function test_the_migration_asserts_the_measured_structure_on_both_paths(): void
    {
        /*
         * COMMENTS STRIPPED, and the first draft of this case did not strip them and was WRONG --
         * measured, not anticipated. The migration's own docblock carries
         * `{@see CodCollectionEventSchema::assertCompatible()}` while explaining why both calls are
         * there, so a raw read counts THREE and the case failed against correct code. That is the
         * census-reads-comments trap CLAUDE.md records, arriving in the paragraph that asserts the
         * thing the comment describes.
         */
        $source = $this->sourceWithoutComments(self::MIGRATION);

        $this->assertSame(
            2,
            preg_match_all('/CodCollectionEventSchema::assertCompatible\(\)/', $source),
            'the migration does not assert the measured structure on BOTH paths. It needs one call '
            . 'on the already-exists path (so the early return is not blind to the shape) and one '
            . 'after Schema::create() (so a server that mangles `collected_at` into an ON UPDATE '
            . 'column is reported rather than migrated).'
        );

        $this->assertStringNotContainsString(
            'dropIfExists',
            $source,
            'the migration can now drop the table. These rows are evidence that cash was collected, '
            . 'and dropping the table also re-closes the gate: `mechanismIsAvailable()` answers '
            . 'false again, so every COD merchant\'s wallet credit is held once more with no '
            . 'in-product way to release it -- GAP-1409 as the result of a routine rollback.'
        );
    }

    /**
     * THE MEASURED STRUCTURE STILL CARRIES THE THREE GUARANTEES THE RULES ABOVE IT DEPEND ON.
     *
     * Read off `CodCollectionEventSchema::MEASURED`, which is a verbatim `SHOW CREATE TABLE` and not
     * a transcription of the migration — so this asks what the server really built.
     */
    public function test_the_measured_structure_keeps_the_three_load_bearing_guarantees(): void
    {
        $ddl = CodCollectionEventSchema::MEASURED;

        $this->assertStringContainsString('UNIQUE KEY `cod_collection_events_order_id_unique` (`order_id`)', $ddl,
            'the replay and duplicate-collection guard is gone. It is the owner ruling\'s own '
            . '"prevent replay, duplicate collection", it is what makes a second collection a '
            . 'refused write rather than a second full settlement, and `CodCollectionService::'
            . 'record()` relies on the write FAILING to report it.');

        $this->assertStringContainsString('`amount` decimal(15,2) NOT NULL', $ddl,
            'the money scale changed. `PaymentVerificationService::codMayBeSettled()` compares this '
            . 'against `orders.final_price` with a 0.005 tolerance, and decimal(15,2) is the scale '
            . 'production uses across store_wallets, store_wallet_transactions and '
            . 'store_order_financials. A mismatch here is a settlement that silently refuses.');

        $this->assertStringContainsString('`collected_at` timestamp NOT NULL', $ddl,
            'the collection time is no longer a NOT NULL timestamp. If it gained an ON UPDATE it '
            . 'rewrites itself on any edit; if it was widened, `CodCollectionService::'
            . 'COLLECTED_AT_EARLIEST` and `::COLLECTED_AT_LATEST` now refuse values the column '
            . 'could hold and must move with it, as one change.');

        $this->assertStringNotContainsString('on update', strtolower($ddl),
            '`collected_at` carries an ON UPDATE clause, so any UPDATE of the row rewrites the time '
            . 'the cash changed hands -- the one field reconciliation keys on, falsified silently. '
            . 'That is `explicit_defaults_for_timestamp` OFF on the server this was measured on; '
            . 'turn the setting ON and re-measure rather than changing the column.');

        foreach (['recorded_by` bigint(20) unsigned NOT NULL', 'recorded_by_type` varchar(20) NOT NULL'] as $attribution) {
            $this->assertStringContainsString($attribution, $ddl,
                'the attribution columns are no longer NOT NULL. Both were nullable in the parked '
                . 'draft and the migration\'s header gives the measurement that changed each: an '
                . 'event attributable to nobody still satisfied the MERCHANT settlement arm, which '
                . 'asks for the recorder KIND and not the id. Missing: ' . $attribution);
        }
    }

    /**
     * Its draft stays parked and stays a draft — as the RECORD, not as the authority.
     *
     * The other eight drafts are superseded by promoted migrations whose structure was measured
     * against production. This one is superseded by a migration whose structure was measured
     * against ITSELF, and it is the only place the column-by-column argument of 2026-10-24 is set
     * out in full. The authorisation's *"do not blindly promote the historical GATE F draft"* is why
     * the two texts differ, and the migration's header reconciles all four disagreements by name.
     */
    public function test_the_draft_is_still_parked_as_the_record(): void
    {
        $draft = $this->basePath() . '/' . self::DRAFT;

        $this->assertFileExists(
            $draft,
            'The cod_collection_events draft is gone. It is not superseded in the way the other '
            . 'eight are -- there is no production object to measure against -- so it is the only '
            . 'written record of what the definition looked like before the rules that read it '
            . 'were written, and of the 2026-10-24 argument for each column.'
        );

        $this->assertStringEndsWith(
            '.php.draft',
            $draft,
            'The draft must keep the .php.draft suffix so it cannot match Laravel\'s *_*.php '
            . 'migration glob even if that directory were ever registered as a migration path. '
            . 'There is now a real migration, so a second creator would be the defect '
            . 'test_exactly_one_discoverable_migration_creates_the_table() describes.'
        );
    }

    /**
     * The two services that gate on the table's existence must keep doing so.
     *
     * **UNCHANGED BY THE PROMOTION, AND THAT IS THE POINT.** An environment that has not run this
     * migration -- an older install, a partial deploy, a test that drops the table -- must still get
     * the designed refusal rather than a SQL error, and the `critical` log that records the attempt
     * must still happen. Promoting the migration removes the normal reason for the guard; it does
     * not remove the guard.
     */
    public function test_both_services_still_gate_on_the_tables_existence(): void
    {
        $service = (string) file_get_contents($this->basePath() . '/app/Services/CodCollectionService.php');

        $this->assertStringContainsString(
            "const TABLE = '" . self::TABLE . "'",
            $service,
            'CodCollectionService no longer names the table in one place, so the guard and the '
            . 'writes can drift apart.'
        );

        $this->assertMatchesRegularExpression(
            '/hasTable\s*\(\s*(?:self::TABLE|[\'"]' . preg_quote(self::TABLE, '/') . '[\'"])\s*\)/',
            $service,
            'CodCollectionService no longer checks whether the table exists before writing to it. '
            . 'Without that check an environment that has not migrated gets a SQL error instead of '
            . 'the designed refusal, and the critical log that records the attempt disappears.'
        );

        $verification = (string) file_get_contents($this->basePath() . '/app/Services/PaymentVerificationService.php');

        $this->assertStringContainsString(
            'codMayBeSettled',
            $verification,
            'PaymentVerificationService::codMayBeSettled() is gone. It is what makes a missing '
            . 'table, or an order with no event, a refusal to settle rather than an unchecked path.'
        );
    }
}
