<?php

namespace Tests\Unit\Commerce;

use App\Services\CodCollectionService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `J57` — THE PURE RULES OF A VERIFIED COLLECTION EVENT, AND THE ONE THE ENGINE HIDES.
 * =================================================================================================
 *
 * {@see \App\Services\CodCollectionService::rejectionReason()} is the owner's 2026-10-24 wording in
 * code and takes no database, so it is measurable here rather than through the door. This file
 * holds the cases that do not need one, and the subject of the first group is a defect the SUITE
 * STRUCTURALLY CANNOT SEE.
 *
 * -------------------------------------------------------------------------------------------------
 *  `collected_at` HAD A FORMAT BOUND AND NO RANGE BOUND
 * -------------------------------------------------------------------------------------------------
 * The draft column is a MySQL `timestamp`, i.e. **1970-01-01 00:00:01 .. 2038-01-19 03:14:07 UTC**.
 * `strtotime('1900-01-01')` answers `-2208988800` — not `false` — so the format check admitted it,
 * `record()` wrote `1900-01-01 00:00:00`, and production's `strict => false` connection COERCES
 * that to a zero date instead of refusing it. A collection that happened at no time, in the one
 * field `CodCollectionService`'s own comment says reconciliation keys on. A far-future value does
 * the same at the other end.
 *
 * **SQLite HAS NO SUCH RANGE**, so a Feature test writes `1900-01-01 00:00:00` and reads it back
 * unharmed — the `P01-SEC-13` class exactly, which is why the engine half of the evidence is
 * `tests/Support/Security/bin/verify-cod-collected-at-range-on-mysql.php` and not a test here. What
 * IS measurable here, on any engine, is that the rule refuses the value before any insert — and
 * that is the half that closes the defect.
 *
 * @see \App\Services\CodCollectionService::rejectionReason()
 * @see \Tests\Feature\Commerce\CodSettlementWorkflowTest  the same rules through the real door
 */
final class CodCollectionEventRulesTest extends TestCase
{
    private function service(): CodCollectionService
    {
        return new CodCollectionService();
    }

    /** The four approved fields, all valid, so one override isolates one rule. */
    private function event(array $overrides = []): array
    {
        return array_merge([
            'collector_type' => 'courier',
            'collector_id' => 7,
            'amount' => 250.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'signed delivery note 4471',
            /*
             * `J270`, owner ruling 2026-12-03: the recorder's KIND is a REQUIRED field, so a
             * control event without it is refused and every case here would have passed for the
             * wrong reason. `'deliveryboy'` because this fixture's collector is a courier and the
             * courier surface is the door that writes such an event -- see
             * `CodCollectionService::RECORDER_TYPES` for why the kind cannot be derived from
             * `recorded_by`, and `CodCollectorAuthorityTest` for what it then permits.
             */
            'recorded_by_type' => 'deliveryboy',
            /*
             * AND THE RECORDER'S ID, REQUIRED SINCE 2026-12-04 -- the same class of fixture repair
             * `GAP-1406` records, found the same way: the premise case failed and the five refusal
             * cases below would otherwise have been passing on a MISSING FIELD rather than on the
             * bound each one names. `7` matches this fixture's `collector_id`, which is what the
             * courier door really writes (the courier is both collector and recorder there).
             */
            'recorded_by' => 7,
        ], $overrides);
    }

    /**
     * PREMISE: the fully-valid event is accepted, so every refusal below is attributable to its
     * own override and not to the fixture.
     */
    /**
     * THE RECORDER KIND IS REQUIRED AT THE WRITE DOOR, ASSERTED HERE BECAUSE NOTHING ELSE COULD.
     *
     * F1 of the 2026-12-03 review: the fixture below supplies `recorded_by_type` and its comment
     * claims *"a control event without it is refused"* — which nothing measured. It cannot be a
     * door-level case either, because BOTH writers set the field as a literal and neither takes it
     * from a caller (that is `J410`'s whole lesson), so the service is the only level at which the
     * requirement is observable at all.
     *
     * AND IT MATTERS MORE THAN A MISSING-FIELD CASE USUALLY DOES. `cod_collection_events` carries
     * `unique('order_id')`, so ONE event per order: an event written without a recorder kind can
     * never settle ({@see \App\Services\CodSettlementRule::REASON_RECORDER_UNKNOWN}) and
     * permanently occupies the only slot the real collection could have used. Refusing the write is
     * what keeps that slot free.
     */
    #[Test]
    public function test_an_event_that_does_not_say_what_kind_of_principal_entered_it_is_refused(): void
    {
        $event = $this->event();
        unset($event['recorded_by_type']);

        $reason = $this->service()->rejectionReason($event);

        $this->assertNotNull($reason, 'an event with no recorder kind was accepted for writing. It '
            . 'could never settle, and the table\'s unique index on `order_id` means it would take '
            . 'the only slot the real collection needs.');

        $this->assertStringContainsString('recorded_by_type', (string) $reason,
            'the refusal does not name the field, so a caller cannot act on it. Measured reason: '
            . (string) $reason);
    }

    /**
     * AND THE RECORDER'S *ID* IS REQUIRED, WHICH THE KIND DOES NOT CARRY. Added 2026-12-04 with the
     * table's promotion.
     *
     * THE GAP WAS IN THE MERCHANT ARM ONLY, and it took reading two rules together to see.
     * `CodSettlementRule::collectorAuthorityRefusal()` requires `recorded_by > 0` on the COURIER arm
     * -- it compares the id, because a courier confirmation is that courier confirming their own
     * collection. The merchant arm asks only whether a PANEL principal entered the event, i.e. the
     * KIND. So `recorded_by_type = 'user'` with no id satisfied every rule and settled with
     * **nobody named**, in the collector-liability trail the 2026-10-24 decision exists to keep.
     *
     * LATENT, NOT LIVE, and said so rather than left for a reader to assume: both shipped doors are
     * behind `auth` and write a real id. What could produce it is `record()`'s own fallback from a
     * context with no web session.
     *
     * THE PROMOTED COLUMN IS `NOT NULL` AS WELL, and the two are not redundant. Under production's
     * `strict => false` connection a NULL is coerced rather than refused, so the engine alone would
     * write `0`; and a refusal at the write door is the only shape that tells the caller which field
     * is missing while the order's one slot is still free.
     */
    #[Test]
    public function test_an_event_that_names_no_recorder_is_refused(): void
    {
        foreach ([null, 0, '', '0', -1, 'nobody'] as $recordedBy) {
            $event = $this->event();

            if ($recordedBy === null) {
                unset($event['recorded_by']);
            } else {
                $event['recorded_by'] = $recordedBy;
            }

            $reason = $this->service()->rejectionReason($event);

            $this->assertNotNull($reason, sprintf(
                'an event whose recorder is %s was accepted for writing, so a collection can be '
                . 'settled with nobody named -- and the unique index means it holds the order\'s '
                . 'only slot while doing it.',
                $recordedBy === null ? 'ABSENT' : var_export($recordedBy, true)
            ));

            $this->assertStringContainsString('recorded_by', (string) $reason, sprintf(
                'the refusal for %s does not name the field, so a caller cannot act on it. '
                . 'Measured reason: %s',
                $recordedBy === null ? 'an absent recorder' : var_export($recordedBy, true),
                (string) $reason
            ));
        }

        /*
         * AND THE CONTROL, without which every assertion above would pass against a rule that
         * refused everything: a real id is accepted. The fixture carries one, so this also pins
         * that the requirement is satisfiable by what the doors really write.
         */
        $this->assertNull($this->service()->rejectionReason($this->event(['recorded_by' => 7])),
            'a complete event with a real recorder id was refused, which would close the recording '
            . 'workflow entirely.');
    }

    /**
     * AND A RECORDER KIND THAT IS NOT ONE OF THE TWO PRINCIPALS IS REFUSED TOO — the safe-set
     * direction. A value nobody enumerated settles nothing downstream, so admitting it at the write
     * door would again spend the order's one slot on an event that can never complete.
     */
    #[Test]
    public function test_an_unrecognised_recorder_kind_is_refused(): void
    {
        // Each value is really unrecognised: `rejectionReason()` lowercases and trims, so a
        // mixed-case or padded spelling of a VALID kind is accepted on purpose and does not belong
        // here. `'delivery boy'` carries an interior space, which trimming cannot remove.
        foreach (['customer', 'merchant', 'admin', 'delivery boy', '', 'user; drop'] as $kind) {
            $reason = $this->service()->rejectionReason(
                $this->event(['recorded_by_type' => $kind])
            );

            $this->assertNotNull($reason, sprintf(
                'the recorder kind "%s" was accepted for writing. Only %s can attest a collection, '
                . 'and anything else is refused at the rule — so writing it spends the order\'s one '
                . 'event slot on something that can never settle.',
                $kind, implode(' and ', CodCollectionService::RECORDER_TYPES)
            ));
        }
    }

    #[Test]
    public function test_premise_a_complete_event_is_accepted(): void
    {
        $this->assertNull($this->service()->rejectionReason($this->event()),
            'the control event is refused, so every case in this file would pass for the wrong '
            . 'reason: a refusal assertion holds whatever the rule under test does.');
    }

    /**
     * THE BOUNDARY STRINGS ARE BUILT FROM THE CONSTANTS, AND A FIXED LITERAL WAS A DATE-DEPENDENT
     * HARNESS OF THE KIND `CLAUDE.md` §3 RECORDS.
     * =============================================================================================
     *
     * `rejectionReason()` judges `strtotime($collected_at)` against {@see
     * CodCollectionService::COLLECTED_AT_EARLIEST} and `::COLLECTED_AT_LATEST`, and `strtotime()`
     * parses a bare wall-clock string in **the application's timezone** — `config('app.timezone')`
     * is `env('APP_TIMEZONE', 'UTC')`, i.e. a SETTING whose default happens to be UTC. A literal
     * `'1970-01-01 00:00:01'` is therefore the first representable second only while that setting
     * is UTC. MEASURED on this tree against the literals that stood here, same commit, three
     * timezones (counts deliberately not quoted -- this file's own case count moved in the same
     * change):
     *
     *     APP_TIMEZONE=UTC               every case green
     *     APP_TIMEZONE=Asia/Damascus     the first-second case REFUSED  (strtotime -> -7199)
     *     APP_TIMEZONE=America/New_York  the last-second case REFUSED, and the epoch-second case
     *                                    ACCEPTED (strtotime -> +18000, i.e. inside the range)
     *
     * — three red assertions against *correct* behaviour, which is exactly the shape of
     * `verify-ana005-sales-collection-on-mysql`'s 22 checks / 4 failed on the 1st of the month.
     * Rendering each boundary with `date()` closes it: `date()` and `strtotime()` read the SAME
     * timezone, so the pair round-trips to the constant whatever that timezone is, and the premise
     * below asserts the round-trip rather than assuming it.
     *
     * The three values that are not boundary-adjacent keep their literals on purpose: 1900, 2039
     * and 9999 are outside the range by years, so no offset can move them across it, and a derived
     * value there would say less than the literal does.
     */
    #[Test]
    public function test_premise_the_boundary_strings_round_trip_through_the_apps_timezone(): void
    {
        foreach ([
            'COLLECTED_AT_EARLIEST' => CodCollectionService::COLLECTED_AT_EARLIEST,
            'COLLECTED_AT_LATEST' => CodCollectionService::COLLECTED_AT_LATEST,
        ] as $name => $timestamp) {
            $rendered = date('Y-m-d H:i:s', $timestamp);

            $this->assertSame($timestamp, strtotime($rendered), sprintf(
                '`date()` and `strtotime()` disagree about %s ("%s") under timezone "%s", so every '
                . 'boundary case below is measuring the round-trip rather than the rule. That is '
                . 'the premise to fix first; it is not a defect in `rejectionReason()`.',
                $name, $rendered, date_default_timezone_get()
            ));
        }
    }

    /**
     * A TIME THE COLUMN CANNOT HOLD IS NOT A TIME. Both ends, and the refusal names the field.
     */
    #[Test]
    public function test_a_collected_at_outside_the_timestamp_columns_range_is_refused(): void
    {
        foreach ([
            'before the epoch' => '1900-01-01 00:00:00',
            'one second before the first the column can hold'
                => date('Y-m-d H:i:s', CodCollectionService::COLLECTED_AT_EARLIEST - 1),
            'one second after the last the column can hold'
                => date('Y-m-d H:i:s', CodCollectionService::COLLECTED_AT_LATEST + 1),
            'after 2038' => '2039-06-01 12:00:00',
            'absurdly far future' => '9999-01-01 00:00:00',
        ] as $label => $value) {
            $reason = $this->service()->rejectionReason($this->event(['collected_at' => $value]));

            $this->assertNotNull($reason, sprintf(
                'a `collected_at` of %s (%s) was accepted. The draft column is a MySQL `timestamp`, '
                . 'so under production\'s `strict => false` connection this does not fail the '
                . 'insert -- it COERCES, and a zero date is a collection that happened at no time.',
                $value, $label
            ));

            $this->assertStringContainsString('collected_at', $reason, sprintf(
                'the refusal for %s does not name the field, so a merchant cannot tell which of '
                . 'the four approved fields the event is missing -- and nor can a mutant that '
                . 'changes WHICH rule refuses rather than whether.', $label
            ));
        }
    }

    /**
     * AND THE BOUNDARY IS NOT CLOSED TOO FAR. A collection today, one in the recent past and one
     * at each end of the column's real range are all accepted.
     *
     * This is the direction that would make the workflow inert, and inertness is the
     * closure-by-disablement `J57` refused in terms. A range bound that refuses every real value
     * looks exactly like the gate working.
     */
    #[Test]
    public function test_a_collected_at_inside_the_columns_range_is_accepted(): void
    {
        foreach ([
            'the first second the column can hold'
                => date('Y-m-d H:i:s', CodCollectionService::COLLECTED_AT_EARLIEST),
            'a historical but representable collection' => '2019-03-04 17:45:00',
            'the last second the column can hold'
                => date('Y-m-d H:i:s', CodCollectionService::COLLECTED_AT_LATEST),
        ] as $label => $value) {
            $this->assertNull(
                $this->service()->rejectionReason($this->event(['collected_at' => $value])),
                sprintf('a `collected_at` of %s (%s) was refused. The range bound must refuse '
                    . 'what the column cannot hold and nothing else.', $value, $label)
            );
        }
    }

    /**
     * THE FORMAT BOUND IS STILL THERE AND STILL NAMES ITS OWN REASON, so the range bound has not
     * replaced it. An unreadable string and an out-of-range one are different faults.
     */
    #[Test]
    public function test_an_unreadable_collected_at_is_still_refused_for_being_unreadable(): void
    {
        $reason = $this->service()->rejectionReason($this->event(['collected_at' => 'last Tuesdayish']));

        $this->assertNotNull($reason, 'an unparseable `collected_at` was accepted.');
        $this->assertStringContainsString('collected_at', $reason);
        $this->assertStringContainsString('cannot', $reason,
            'the unreadable-value refusal has lost its own wording, so it can no longer be told '
            . 'apart from the range refusal.');
    }

    /**
     * AND THE IDENTIFIER PARSE IS STRICT, which is the rule the door's `(int)` cast defeated.
     *
     * Kept here as the SERVICE-level control for
     * `CodSettlementWorkflowTest::test_a_posted_collector_id_is_judged_and_not_coerced`: the rule
     * was always right, and the finding was that the handler cast the value before handing it over.
     * Both halves are needed, because a test of either alone cannot tell which one is broken.
     */
    #[Test]
    public function test_the_collector_id_parse_refuses_what_a_cast_would_coerce(): void
    {
        foreach ([
            'a posted array' => ['99'],
            'trailing garbage' => '7abc',
            'a decimal' => '7.5',
            'empty' => '',
            'null' => null,
            'zero' => 0,
            'negative' => -3,
        ] as $label => $value) {
            $reason = $this->service()->rejectionReason($this->event(['collector_id' => $value]));

            $this->assertNotNull($reason, sprintf(
                'a `collector_id` of %s was accepted by the rule itself.', $label
            ));
            $this->assertStringContainsString('collector_id', $reason);
        }
    }
}
