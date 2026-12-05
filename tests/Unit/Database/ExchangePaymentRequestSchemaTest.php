<?php

namespace Tests\Unit\Database;

use App\Support\Database\ExchangePaymentRequestSchema;
use PHPUnit\Framework\TestCase;

/**
 * `J330` — THE MEASURED STRUCTURE OF `exchange_payment_requests`, AND WHAT RESTS ON IT.
 * =================================================================================================
 *
 * The owner's Decision 1 of 2026-12-05 authorised building the collection rail for an exchange
 * difference and said, in terms: *"Prevent duplicate collection and cross-tenant payment
 * attribution."* Two UNIQUE keys on this table are what make those two sentences true at the
 * ENGINE rather than by the service's discipline — and a service rule is only as good as its
 * concurrency, which is the half a unique key covers and a `SELECT` then `INSERT` does not.
 *
 * **SO THE RISK THIS FILE EXISTS FOR IS A KEY QUIETLY LEAVING.** A rename, a "tidy-up" of what
 * looks like a redundant index on a nullable column, or a future migration re-declaring the table
 * would each leave every rule above it reading as though it worked:
 * `ExchangeDifferenceCollection::request()` would still do its own read, still find no live
 * request, and two concurrent requests would both be written. Nothing else in the suite would fail.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THESE CLAIMS ARE ON THE SOURCE AND THE SCHEMA CONSTANT
 * -------------------------------------------------------------------------------------------------
 *
 * The suite runs on SQLite `:memory:`, where a column TYPE is an affinity and `decimal(15,2)` is
 * not observable at all. The engine-level facts are driven on a real server by
 * `tests/Support/Security/bin/verify-exchange-payment-requests-migration-on-mysql.php`, which is on
 * the roster in `run-mysql-verifications.sh`. What is checkable HERE, and checked, is that the
 * measurement and the declaration cannot drift apart from each other — so a column added to the
 * migration and not re-measured fails in CI rather than on somebody's server.
 */
class ExchangePaymentRequestSchemaTest extends TestCase
{
    use \Tests\Support\StripsSourceComments;

    private const MIGRATION = 'database/migrations/'
        . '2026_12_05_000400_create_exchange_payment_requests_table.php';

    /**
     * THE MEASUREMENT AND THE DECLARED COLUMN LIST ARE THE SAME COLUMNS, IN THE SAME ORDER.
     *
     * `COLUMNS` is what the guard reports on a driver with type affinity; `MEASURED` is what it
     * compares deeply on MySQL. Two lists of the same thing are the duplicated-figure hazard
     * `CLAUDE.md` records eleven stale docblocks for, so this is the something that checks them.
     */
    public function test_the_measured_ddl_declares_exactly_the_columns_the_guard_lists(): void
    {
        $measured = [];

        foreach (explode("\n", ExchangePaymentRequestSchema::MEASURED) as $line) {
            if (preg_match('/^\s{2}`([a-z_]+)`\s/', $line, $m) === 1) {
                $measured[] = $m[1];
            }
        }

        $this->assertNotEmpty($measured, 'premise: the column lines must be parseable at all');

        $this->assertSame(
            ExchangePaymentRequestSchema::COLUMNS,
            $measured,
            'ExchangePaymentRequestSchema::COLUMNS and ::MEASURED name different columns, or name '
            . 'them in a different order. One of them is stale: re-measure with '
            . 'tests/Support/Security/bin/verify-exchange-payment-requests-migration-on-mysql.php '
            . 'rather than editing either by hand.'
        );
    }

    /**
     * BOTH UNIQUE KEYS ARE IN THE MEASUREMENT, OVER THE COLUMNS THE GUARD DECLARES.
     *
     * Keyed on the key's own text rather than on a count, because a count is satisfied by any two
     * keys and what matters is which column each one covers: `blocking_exchange_id` stops a second
     * live request for one exchange, and `provider_reference` stops one capture paying two stores.
     */
    public function test_the_measured_ddl_carries_both_integrity_keys(): void
    {
        foreach (ExchangePaymentRequestSchema::UNIQUE_KEYS as $name => $key) {
            $expected = 'UNIQUE KEY `' . $name . '` (`' . implode('`,`', $key['columns']) . '`)';

            $this->assertStringContainsString(
                $expected,
                ExchangePaymentRequestSchema::MEASURED,
                'The measured structure does not carry ' . $expected . ', which guards '
                . $key['guards']
            );
        }

        $this->assertCount(
            2,
            ExchangePaymentRequestSchema::UNIQUE_KEYS,
            'A third unique key on this table would be a new integrity claim and needs its own '
            . 'prose in UNIQUE_KEYS[...][guards] and its own case in the MySQL harness.'
        );
    }

    /**
     * EVERY TIMESTAMP IS NULLABLE IN THE MEASUREMENT, WHICH IS THE WHOLE DEFENCE.
     *
     * A `timestamp NOT NULL` with no explicit default, first in its table, is promoted by MySQL to
     * `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` when
     * `explicit_defaults_for_timestamp` is OFF — and `cod_collection_events.collected_at` is the
     * sibling column where that mattered. A request row here is UPDATED three times over its life
     * (asked, accepted, settled), so a promoted `requested_at` would be silently rewritten by the
     * acceptance and the record of when the customer was asked would be gone.
     */
    public function test_no_timestamp_in_the_measurement_can_be_promoted(): void
    {
        $timestamps = [];

        foreach (explode("\n", ExchangePaymentRequestSchema::MEASURED) as $line) {
            if (preg_match('/^\s{2}`([a-z_]+)` timestamp(.*)$/', $line, $m) === 1) {
                $timestamps[$m[1]] = trim(rtrim($m[2], ','));
            }
        }

        $this->assertSame(
            ['requested_at', 'accepted_at', 'settled_at', 'closed_at', 'created_at', 'updated_at'],
            array_keys($timestamps),
            'premise: the six timestamps must be found, or the assertion below is vacuous'
        );

        foreach ($timestamps as $column => $rest) {
            $this->assertSame(
                'NULL DEFAULT NULL',
                $rest,
                "`{$column}` is not `timestamp NULL DEFAULT NULL` in the measurement. A NOT NULL "
                . 'timestamp with no default is promoted to ON UPDATE CURRENT_TIMESTAMP on a '
                . 'server with explicit_defaults_for_timestamp OFF, and this table records WHEN '
                . 'each step of a payment obligation happened.'
            );
        }
    }

    /**
     * THE MIGRATION GOES THROUGH THE GUARD ON BOTH PATHS, AND ITS `down()` DROPS NOTHING.
     *
     * Both halves are source claims because neither is observable from a suite that never runs the
     * migration against a server whose table already exists. `CLAUDE.md`: two GATE F drafts dropped
     * a column *because* it existed and a rollback destroyed 45 real `cost_price` values. The rows
     * behind this table are payment evidence, and dropping them would re-open every obligation that
     * had been settled.
     */
    public function test_the_migration_asserts_the_structure_on_both_paths_and_drops_nothing(): void
    {
        $source = $this->sourceWithoutComments(dirname(__DIR__, 3) . '/' . self::MIGRATION);

        $this->assertSame(
            2,
            substr_count($source, 'ExchangePaymentRequestSchema::assertCompatible()'),
            'The migration must call assertCompatible() TWICE: once on the early return, where a '
            . 'bare hasTable() would accept any table of that name, and once after Schema::create() '
            . 'so a server that shaped the table differently says so at the migration rather than '
            . 'at the first payment.'
        );

        foreach (['dropIfExists', 'drop(', '->dropColumn', 'truncate'] as $destructive) {
            $this->assertStringNotContainsString(
                $destructive,
                $source,
                "The migration contains `{$destructive}`. Every down() on this family is a "
                . 'documented no-op: these rows are the evidence that an exchange difference was '
                . 'paid, and dropping them re-opens every closed obligation.'
            );
        }
    }

    /** THE WHOLE RAIL IS STILL GATED ON THE TABLE EXISTING, so an un-migrated environment is inert. */
    public function test_the_service_still_gates_on_the_tables_existence(): void
    {
        $source = $this->sourceWithoutComments(
            dirname(__DIR__, 3) . '/app/Services/ExchangeDifferenceCollection.php'
        );

        $this->assertStringContainsString(
            'Schema::hasTable(self::TABLE)',
            $source,
            'ExchangeDifferenceCollection must answer "unavailable" rather than raise a SQL error '
            . 'where the migration has not run -- production execution of it is NOT authorised, so '
            . 'that is the state every live environment is in.'
        );
    }
}
