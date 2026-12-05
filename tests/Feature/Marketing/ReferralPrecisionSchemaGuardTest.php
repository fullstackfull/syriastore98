<?php

namespace Tests\Feature\Marketing;

use App\Support\Referrals\ReferralPrecisionSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * `GAP-962` — «PRESERVE HISTORICAL FINANCIAL EVIDENCE». THE GUARD THAT REFUSES TO NARROW A COLUMN.
 * =================================================================================================
 *
 * The owner's authorisation of 2026-12-04 permits the precision change and reserves one thing:
 * *"**Preserve historical financial evidence.** Do not invent historical compensation amounts."*
 *
 * `integer` -> `decimal(15,2)` is a pure widening — MySQL's `int` reaches 2,147,483,647 and that
 * decimal reaches 9,999,999,999,999.99 — so the two money columns cannot lose a stored value.
 * **`integer` -> `decimal(5,2)` is not**, and that is the whole reason this guard exists: an `int`
 * percentage column accepts 5,000 and `decimal(5,2)` stops at 999.99. Under production's
 * `'strict' => false` connection the engine would **CLAMP** such a row to 999.99 and emit a warning
 * — silently rewriting a merchant's stored configuration during a migration that was about
 * precision. That is exactly what the authorisation reserves, and
 * `verify-referral-money-integer-columns-on-mysql.php` §C already measured that strict mode is no
 * protection here, after the opposite hypothesis had been written down and found false.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THESE CASES EXIST AT ALL, GIVEN THAT THE MIGRATION IS VERIFIED ON A REAL ENGINE
 * -------------------------------------------------------------------------------------------------
 *
 * `verify-referral-decimal-precision-on-mysql.php` §7 drives the guard through the real migration on
 * MariaDB, in both directions. **That script is not run by CI**, and a guard exercised only by a
 * roster somebody runs by hand is one upstream change away from being dead code that still reports
 * success. The guard is pure PHP over a query, so it runs here too — and it was extracted from the
 * migration body into {@see ReferralPrecisionSchema} precisely so that it could be, because a
 * migration's body is an anonymous class and cannot be driven by a test at all. `_gate_f_pending`'s
 * two drafts are this project's standing record of what an untested migration body costs: they
 * dropped a column *because* it existed, and a rollback destroyed 45 `cost_price` values.
 *
 * THE ENGINE DIFFERENCE IS STATED RATHER THAN IGNORED. SQLite will not clamp the planted row, so
 * these cases measure **the guard's decision**, not the engine's behaviour; the clamp itself is
 * MySQL's and is measured where MySQL is. Both halves are needed and neither substitutes.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THAT IS NOT HYPOTHETICAL: THIS FILE FOUND A BUG THE REAL-ENGINE HARNESS COULD NOT SEE
 * -------------------------------------------------------------------------------------------------
 *
 * The guard's first form asked the engine `WHERE ABS(col) > ?` with the limit BOUND. Laravel binds a
 * PHP float as `PDO::PARAM_STR`, and SQLite orders every number before every text value whatever it
 * contains — so `5000 > '999.99'` is **false** and the predicate matched nothing. MySQL coerces the
 * string, so `verify-referral-decimal-precision-on-mysql.php` §7 passed with the bug in place: a
 * guard that refused correctly on the production engine and **admitted everything on the engine the
 * entire test suite runs on**. {@see self::test_a_rate_the_target_type_cannot_hold_refuses_the_change_and_names_the_row}
 * is what caught it. CLAUDE.md's standing lesson is that SQLite hides real MySQL defects; this is
 * the same hazard running the other way, and it is why the magnitude is now compared in PHP.
 */
final class ReferralPrecisionSchemaGuardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{table: string, column: string, precision: int, scale: int, default: float|null, kind: string}
     */
    private function target(string $table, string $column): array
    {
        foreach (ReferralPrecisionSchema::TARGETS as $target) {
            if ($target['table'] === $table && $target['column'] === $column) {
                return $target;
            }
        }

        $this->fail("[{$table}].[{$column}] is no longer in ReferralPrecisionSchema::TARGETS, so "
            . 'this case measures nothing — read the targets table rather than this test');
    }

    /** THE PREMISE: the substrate is there, so a guard that finds nothing means nothing is there. */
    public function test_the_premise_the_substrate_is_present(): void
    {
        foreach (ReferralPrecisionSchema::TARGETS as $target) {
            $this->assertTrue(
                Schema::hasTable($target['table']),
                "[{$target['table']}] is absent, so every case below would be skipped by the "
                . 'guard\'s own presence check and pass vacuously'
            );

            $this->assertTrue(
                Schema::hasColumn($target['table'], $target['column']),
                "[{$target['table']}].[{$target['column']}] is absent"
            );
        }
    }

    /**
     * WHICH TARGETS NARROW, measured from the table rather than restated.
     *
     * This is the switch that decides whether the guard queries at all, so getting it wrong in
     * either direction is a defect: a money column wrongly marked narrowing is a pointless query on
     * `customers`, and a rate column wrongly marked widening is the silent clamp.
     */
    public function test_only_the_rate_columns_narrow_the_range(): void
    {
        $narrowing = [];
        $widening = [];

        foreach (ReferralPrecisionSchema::TARGETS as $target) {
            $key = $target['table'] . '.' . $target['column'];
            ReferralPrecisionSchema::narrows($target) ? $narrowing[] = $key : $widening[] = $key;
        }

        sort($narrowing);
        sort($widening);

        $this->assertSame(
            ['affiliate_settings.percentage', 'affiliate_transactions.commission'],
            $narrowing,
            'the set of columns whose target type can hold LESS than an `int` has changed. Those '
            . 'are the only ones the historical-evidence guard queries, so this set is the guard\'s '
            . 'whole scope.'
        );

        $this->assertSame(
            ['affiliate_settings.minimum_threshold_amount', 'customers.commission_amount'],
            $widening,
            'a money column has stopped being a pure widening, which means a stored balance could '
            . 'now be clamped by the migration'
        );
    }

    /** The limit is computed from the precision, so four hand-written limits cannot drift. */
    public function test_the_limit_is_derived_from_the_precision(): void
    {
        $this->assertSame(999.99, ReferralPrecisionSchema::limitFor(5, 2));
        $this->assertSame(9999999999999.99, ReferralPrecisionSchema::limitFor(15, 2));
    }

    /** NOTHING TO FIND, NOTHING TO SAY. An empty table must not refuse the migration. */
    public function test_an_empty_table_is_not_refused(): void
    {
        ReferralPrecisionSchema::assertNoRowWouldLoseItsValue($this->target('affiliate_settings', 'percentage'));

        $this->assertSame(0, DB::table('affiliate_settings')->count(), 'premise: the table is empty');
    }

    /** AND A ROW THAT FITS IS NOT REFUSED EITHER, which is the control for the refusal below. */
    public function test_a_rate_the_target_type_can_hold_is_not_refused(): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => 2.5, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
            'store_id' => 7701, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        ReferralPrecisionSchema::assertNoRowWouldLoseItsValue($this->target('affiliate_settings', 'percentage'));

        $this->assertSame(
            2.5,
            (float) DB::table('affiliate_settings')->where('store_id', 7701)->value('percentage'),
            'and the row is untouched: the guard reads, it does not write'
        );
    }

    /**
     * THE REFUSAL. A 5,000% stored rate stops the change and names itself.
     *
     * KEYED ON THE REASON AND NOT ON THE EXCEPTION TYPE. The project skill's failure mode 14 is *"a
     * refusal asserted without its reason"*: a `RuntimeException` is also what a missing table, a
     * bad column name or a connection fault produce, so a test that asserts only "it threw" passes
     * when the guard is doing something else entirely. The message must carry the value, the limit,
     * the column and the reservation it is protecting, because a reader gets the message and not
     * this test.
     */
    public function test_a_rate_the_target_type_cannot_hold_refuses_the_change_and_names_the_row(): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => 5000, 'minimum_threshold_amount' => 0, 'is_enable' => 0,
            'store_id' => 7702, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        /*
         * THE EXCEPTION IS CAPTURED AND THE ASSERTIONS RUN *OUTSIDE* THE `catch`, and the first form
         * of this case got that wrong in a way worth recording. It called `$this->fail(...)` inside
         * the `try` -- and `PHPUnit\Framework\AssertionFailedError` descends from `RuntimeException`,
         * so the `catch (RuntimeException)` beside it swallowed PHPUnit's own failure and then ran the
         * needle assertions against the FAIL MESSAGE. The reported failure was *"the refusal does not
         * name [5000]"* -- which is true of a message that is not a refusal at all -- instead of
         * "the guard admitted the row". A test that cannot report its own primary failure is the
         * project skill's failure mode 14 arriving in a case written for it.
         */
        $thrown = null;

        try {
            ReferralPrecisionSchema::assertNoRowWouldLoseItsValue($this->target('affiliate_settings', 'percentage'));
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull(
            $thrown,
            'the guard ADMITTED a stored rate that decimal(5,2) cannot hold. Under production\'s '
            . 'non-strict connection MySQL would clamp that row to 999.99 with only a warning, '
            . 'silently rewriting a merchant\'s stored configuration.'
        );

        foreach ([
            '5000' => 'the value it found, so a reader knows which row to go and look at',
            '999.99' => 'the limit, so a reader knows which precision is under discussion',
            'percentage' => 'the column',
            'affiliate_settings' => 'the table',
            'preserve historical financial evidence' => 'the reservation it is protecting',
            'ReferralPrecisionSchema::TARGETS' => 'where to widen the target if the values are genuine',
        ] as $needle => $why) {
            $this->assertStringContainsStringIgnoringCase(
                $needle,
                $thrown->getMessage(),
                "the refusal does not name [{$needle}] — {$why}"
            );
        }

        $this->assertSame(
            '5000',
            (string) (int) DB::table('affiliate_settings')->where('store_id', 7702)->value('percentage'),
            'AND THE ROW IS UNCHANGED. The guard refuses; it does not clamp, round or delete. '
            . '«Do not invent historical compensation amounts» cuts both ways: correcting a stored '
            . 'rate is an owner decision, not a migration.'
        );
    }

    /** A NEGATIVE OUT-OF-RANGE RATE TOO, because the guard compares magnitude and not value. */
    public function test_a_negative_rate_out_of_range_is_also_refused(): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => -5000, 'minimum_threshold_amount' => 0, 'is_enable' => 0,
            'store_id' => 7703, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);

        ReferralPrecisionSchema::assertNoRowWouldLoseItsValue($this->target('affiliate_settings', 'percentage'));
    }

    /**
     * A BALANCE LARGER THAN ANY `decimal(5,2)` IS **NOT** REFUSED, because its target is `(15,2)`.
     *
     * The case that would catch a copy-paste of the wrong precision onto a money column: 5,000.00 is
     * a perfectly ordinary referrer balance and a migration that refused it would be unusable.
     */
    public function test_a_large_balance_is_not_refused_because_its_target_is_wide(): void
    {
        DB::table('customers')->insert([
            'email' => 'rich@example.test', 'password' => 'x', 'store_id' => 7704,
            'created_by' => 1, 'commission_amount' => 5000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        ReferralPrecisionSchema::assertNoRowWouldLoseItsValue($this->target('customers', 'commission_amount'));

        $this->assertSame(
            5000.0,
            (float) DB::table('customers')->where('store_id', 7704)->value('commission_amount'),
            'a 5,000.00 referrer balance is ordinary and must not be refused by a precision change'
        );
    }

    /** AN ABSENT COLUMN IS NOT AN ERROR: the referral substrate is vendored and may not be there. */
    public function test_an_absent_target_is_skipped_rather_than_refused(): void
    {
        $absent = [
            'table' => 'affiliate_settings',
            'column' => 'a_column_no_migration_creates',
            'precision' => 5,
            'scale' => 2,
            'default' => null,
            'kind' => 'a column that does not exist',
        ];

        $this->assertFalse(ReferralPrecisionSchema::isPresent($absent));

        ReferralPrecisionSchema::assertNoRowWouldLoseItsValue($absent);

        $this->addToAssertionCount(1);
    }

    // =============================================================================================
    //  `F-4` — THE ORDER THE FOUR `ALTER TABLE`s ARE ISSUED IN, WHICH IS THE ONLY CONTROL LEFT
    // =============================================================================================

    /**
     * WHY THERE IS AN ORDER AT ALL, AND WHY IT IS A CONTROL RATHER THAN A TIDINESS.
     *
     * The migration's two passes make it all-or-nothing **with respect to the guard's refusal**: no
     * column is altered until every present target has been asked. An independent authorization
     * review (`F-4`) pointed at what that leaves: pass 2 still issues four `ALTER TABLE`s across
     * three tables with **no transaction** — MySQL's and SQLite's schema grammars inherit
     * `protected $transactions = false`, as the migration's own docblock sets out — so a lock-wait
     * timeout, a privilege error, a dropped connection or a `Ctrl-C` between statements still
     * leaves a half-applied schema, and a thrown `up()` is never recorded, so the next `migrate`
     * starts again from a state nothing rolls back.
     *
     * What CAN be controlled is which half-states are reachable. `TARGETS` orders
     * `affiliate_settings.percentage` **first** and `affiliate_transactions.commission` **third**,
     * so an interruption after the first statement produced exactly the one half-state the
     * migration's own comment calls *"the one shape of this schema that loses a referrer money"*: a
     * merchant can then configure 2.5%, {@see \App\Support\Referrals\ReferralRewards::grant()}
     * credits 25.00 on a 1,000.00 basket while the `int` log column rounds the rate to 3, and
     * `reverse()` recomputes 30.00 against a 25.00 grant.
     *
     * Applying the two `decimal(5,2)` rate columns LAST, and the configurable one last of all,
     * makes every PREFIX of the sequence a safe state. That is the claim these cases measure, and
     * they measure it over prefixes rather than over the final list, because the final list is the
     * same set whatever order it is in.
     */
    public function test_no_prefix_of_the_apply_order_can_configure_a_rate_the_log_column_cannot_hold(): void
    {
        $applied = [];

        foreach (ReferralPrecisionSchema::applyOrder(ReferralPrecisionSchema::TARGETS) as $target) {
            $applied[] = $target['table'] . '.' . $target['column'];

            $configurable = in_array('affiliate_settings.percentage', $applied, true);
            $recordable = in_array('affiliate_transactions.commission', $applied, true);

            $this->assertFalse($configurable && ! $recordable,
                'after applying [' . implode(', ', $applied) . '] the merchant can configure a '
                . 'fractional rate that affiliate_transactions.commission still rounds -- the '
                . 'half state in which reverse() debits more than grant() credited');
        }

        $this->assertContains('affiliate_settings.percentage', $applied,
            'the apply order dropped the rate column, which would leave it an integer for good');
    }

    /** AND THE TWO WIDENINGS GO FIRST: a column that cannot lose a value is the safest statement to spend first. */
    public function test_the_two_money_widenings_are_applied_before_either_narrowing(): void
    {
        $ranks = [];

        foreach (ReferralPrecisionSchema::applyOrder(ReferralPrecisionSchema::TARGETS) as $position => $target) {
            $ranks[$target['table'] . '.' . $target['column']] = $position;
        }

        foreach (ReferralPrecisionSchema::TARGETS as $target) {
            $key = $target['table'] . '.' . $target['column'];

            if (ReferralPrecisionSchema::narrows($target)) {
                continue;
            }

            $this->assertLessThan(
                $ranks['affiliate_transactions.commission'],
                $ranks[$key],
                "[{$key}] widens and cannot fail the guard, so it must be altered before either rate column"
            );
        }

        $this->assertLessThan(
            $ranks['affiliate_settings.percentage'],
            $ranks['affiliate_transactions.commission'],
            'the column a merchant CONFIGURES must be the last one altered, after the column that '
            . 'has to be able to record what they configure'
        );
    }

    /**
     * NOTHING IS DROPPED OR DUPLICATED, which a comparator can do silently.
     *
     * A sort that lost a target would leave that column an `integer` for ever and the migration
     * would still report success -- the worst possible failure of a reordering, and invisible to
     * every case above, all of which read the order rather than the set.
     */
    public function test_the_apply_order_is_a_permutation_of_what_it_was_given(): void
    {
        $given = ReferralPrecisionSchema::TARGETS;
        $ordered = ReferralPrecisionSchema::applyOrder($given);

        $this->assertCount(count($given), $ordered);

        foreach ($given as $target) {
            $this->assertContains($target, $ordered,
                "[{$target['table']}].[{$target['column']}] was dropped by the apply order");
        }
    }

    /**
     * AND A PARTIAL SUBSTRATE KEEPS THE SAME RELATIVE ORDER.
     *
     * The migration applies only the targets that are PRESENT -- the referral substrate is vendored
     * and a table may simply not be there -- so the ordering has to hold for a subset too, not only
     * for the full four.
     */
    public function test_a_subset_is_ordered_by_the_same_rule(): void
    {
        $subset = [];

        foreach (ReferralPrecisionSchema::TARGETS as $target) {
            if ($target['column'] !== 'minimum_threshold_amount') {
                $subset[] = $target;
            }
        }

        $ordered = array_map(
            static fn (array $t): string => $t['table'] . '.' . $t['column'],
            ReferralPrecisionSchema::applyOrder($subset)
        );

        $this->assertSame([
            'customers.commission_amount',
            'affiliate_transactions.commission',
            'affiliate_settings.percentage',
        ], $ordered);
    }

    /**
     * THE MIGRATION ACTUALLY USES IT. Without this, every case above measures a method nothing calls.
     *
     * Keyed on the statement rather than on a line number: this project records seven inventories
     * broken by an insertion above a cited line, and a migration docblock is edited often.
     */
    public function test_the_migrations_second_pass_applies_in_that_order(): void
    {
        $migration = (string) file_get_contents(base_path(
            'database/migrations/2026_12_04_000100_widen_referral_money_columns_to_decimal.php'
        ));

        $this->assertStringContainsString(
            'foreach (ReferralPrecisionSchema::applyOrder($present) as $target) {',
            $migration,
            'the migration applies its targets in TARGETS order again, so an interruption after '
            . 'the first ALTER leaves the half state that over-debits a referrer'
        );
    }
}
